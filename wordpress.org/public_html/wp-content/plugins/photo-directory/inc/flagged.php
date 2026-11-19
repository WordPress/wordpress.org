<?php
/**
 * Flagged photo (aka potentially sensitive content) functionality.
 *
 * @package WordPressdotorg\Photo_Directory
 */

namespace WordPressdotorg\Photo_Directory;

class Flagged {

	/**
	 * The meta key name for recording the user ID of the user who unflagged a photo.
	 *
	 * @var string
	 */
	const META_KEY_UNFLAGGER = 'photo_unflagger';

	/**
	 * The meta key name for recording the user ID of the user who flagged a photo.
	 *
	 * @var string
	 */
	const META_KEY_FLAGGER = 'photo_flagger';

	/**
	 * Initializer.
	 */
	public static function init() {
		$post_type = Registrations::get_post_type();

		// Register post statuses.
		add_action( 'init',                                  [ __CLASS__, 'register_post_statuses' ] );

		// Change submission status to flagged if Vision analysis suggests potential concern.
		add_action( 'wporg_photos_photo_analysis_complete',  [ __CLASS__, 'flag_controversial_photos' ], 20 );

		// Restrict access to the listing of flagged photos.
		add_action( 'current_screen',                        [ __CLASS__, 'restrict_photo_listing' ] );

		// Restrict access to edit a flagged post.
		add_action( 'current_screen',                        [ __CLASS__, 'restrict_photo_editing' ] );

		// Add 'Flagged' admin menu link under 'Photos'.
		add_action( 'admin_menu',                            [ __CLASS__, 'modify_admin_menu_links' ] );

		// Add post state indicator.
		add_filter( 'display_post_states',                   [ __CLASS__, 'display_post_states' ], 10, 2 );

		// Output count of user's flagged photos in author column.
		add_filter( 'photo_author_column_data_end',          [ __CLASS__, 'output_flagged_photos_count_to_author' ] );

		// Add support to the post edit page.
		add_action( 'admin_footer-post.php',                 [ __CLASS__, 'output_js_for_post_edit_support' ] );

		// Add an unlinked 'Flagged (n)' label alongside the table view links.
		add_filter( "views_edit-{$post_type}",                 [ __CLASS__, 'add_unlinked_flagged_status' ] );

		// Add support to quick edit and bulk edit.
		add_filter( 'quick_edit_dropdown_pages_args',        [ __CLASS__, 'add_custom_status_to_quick_edit' ] );
		add_action( 'admin_footer',                          [ __CLASS__, 'add_flagged_quick_edit_javascript' ] );

		// Allow Photo metabox to be shown for flagged photos.
		add_filter( 'wporg_photos_post_statuses_with_photo', [ __CLASS__, 'amend_with_post_status' ] );

		// Treat flagged photos as pending.
		add_filter( 'wporg_photos_pending_post_statuses',    [ __CLASS__, 'amend_with_post_status' ] );

		// Record flagging changes using the status observed immediately before the update.
		add_action( 'post_updated', [ __CLASS__, 'record_flagging_transition' ], 5, 3 );
	}

	/**
	 * Returns the flagged post status.
	 *
	 * @return string
	 */
	public static function get_post_status() {
		return 'flagged';
	}

	/**
	 * Returns the capability required to manage flagged photos.
	 *
	 * @return string
	 */
	public static function get_capability() {
		return 'manage_flagged_photos';
	}

	/**
	 * Registers post statuses.
	 */
	public static function register_post_statuses() {
		$is_user_allowed = current_user_can( self::get_capability() );

		register_post_status( 'flagged', [
			'label'                     => _x( 'Flagged', 'photo status', 'wporg-photos' ),
			'label_count'               => _n_noop( 'Flagged <span class="count">(%s)</span>', 'Flagged <span class="count">(%s)</span>', 'wporg-photos' ),
			'protected'                 => true,
			'public'                    => false,
			'show_in_admin_all_list'    => $is_user_allowed,
			'show_in_admin_status_list' => $is_user_allowed,
		] );
	}

	/**
	 * Returns the number of total flagged photos.
	 *
	 * @return int The number of total flagged photos.
	 */
	public static function count() {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = %s AND post_status = %s",
			Registrations::get_post_type(),
			self::get_post_status()
		) );
	}

	/**
	 * Is a given post flagged?
	 *
	 * @param int|WP_Post $post The post or post ID.
	 * @return bool True if post is flagged, else false.
	 */
	public static function is_post_flagged( $post ) {
		$post = get_post( $post );
		if ( $post && self::get_post_status() === get_post_status( $post ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Amends an array with the flagged post status.
	 *
	 * @param string[] $post_statuses Array of post statuses.
	 * @return string[]
	 */
	public static function amend_with_post_status( $post_statuses ) {
		$post_statuses[] = self::get_post_status();
		return $post_statuses;
	}

	/**
	 * Flags submission if Vision analysis suggests potential concerns.
	 *
	 * @param int  $image_id The ID of the attachment that is the photo.
	 */
	public static function flag_controversial_photos( $image_id ) {
		$post_id = wp_get_post_parent_id( $image_id );

		if ( ! $post_id ) {
			return;
		}

		if ( Photo::get_filtered_moderation_assessment( $post_id ) ) {
			wp_update_post( [
				'ID'          => $post_id,
				'post_status' => self::get_post_status(),
			] );
		}
	}

	/**
	 * Restrict access to the listing of flagged photos.
	 *
	 * @param WP_Screen $current_screen Current WP_Screen object.
	 */
	public static function restrict_photo_listing( $screen ) {
		// Bail if not in admin.
		if ( ! is_admin() ) {
			return;
		}

		// Bail if not listing photos.
		if ( 'edit-' . Registrations::get_post_type() !== $screen->id ) {
			return;
		}

		// Bail if post status is not explicitly requested.
		if ( empty( $_GET['post_status'] ) ) {
			return;
		}

		// Bail if post status isn't 'flagged'.
		if ( self::get_post_status() !== $_GET['post_status'] ) {
			return;
		}

		// Bail if user has capability.
		if ( current_user_can( self::get_capability() ) ) {
			return;
		}

		// Fall back to as if 'All' view was requested.
		$_GET['post_status'] = 'all';
	}

	/**
	 * Restricts access to edit a flagged post.
	 *
	 * @param WP_Screen $current_screen Current WP_Screen object.
	 */
	public static function restrict_photo_editing( $screen ) {
		$post_id = absint( $_GET['post'] ?? 0 );
		if ( $post_id && $screen && Registrations::get_post_type() === $screen->id ) {
			$post = get_post( $post_id );
			if (
				$post
			&&
				// Post is a photo.
				Registrations::get_post_type() === get_post_type( $post )
			&&
				// Photo is flagged.
				self::get_post_status() === get_post_status( $post )
			&&
				// User can't manage flagged photos.
				! current_user_can( self::get_capability() )
			) {
				wp_die( esc_html__( 'Sorry, you are not allowed to edit this post.', 'wporg-photos' ) );
			}
		}
	}

	/**
	 * Adds 'Flagged' to admin menu for photos.
	 */
	public static function modify_admin_menu_links() {
		$path = 'edit.php?post_type=' . Registrations::get_post_type();

		$flagged_count = self::count();
		$count_indicator = $flagged_count
			? "<span class=\"update-plugins count-{$flagged_count}\"><span class=\"plugin-count\">{$flagged_count}</span></span>"
			: '';

		// Add 'Flagged' link if user can read flagged photos.
		add_submenu_page(
			$path,
			__( 'Flagged Photos', 'wporg-photos' ),
			/* translators: %s: Markup for the count indicator. */
			sprintf( __( 'Flagged %s', 'wporg-photos' ), $count_indicator ),
			self::get_capability(),
			esc_url( add_query_arg( [ 'post_status' => self::get_post_status() ], $path ) ),
			'',
			2
		);
	}

	/**
	 * Adds 'Flagged' post state indicator when appropriate.
	 */
	public static function display_post_states( $post_states, $post ) {
		if ( Registrations::get_post_type() === get_post_type( $post ) && self::get_post_status() === get_post_status( $post ) ) {
			$post_states[] = __( 'Flagged', 'wporg-photos' );
		}
		return $post_states;
	}

	/**
	 * Outputs the count of the flagged photos for the post's author.
	 *
	 * @param WP_Post $post Post object.
	 */
	public static function output_flagged_photos_count_to_author( $post ) {
		$author_id = (int) get_post_field( 'post_author', $post );
		$output = '';

		// Show number of flagged photos.
		$flagged_count = User::count_flagged_photos( $author_id );
		$flagged_link = '';
		if ( $flagged_count ) {
			if ( current_user_can( self::get_capability() ) ) {
				$flagged_link = add_query_arg( [
					'post_type'   => Registrations::get_post_type(),
					'post_status' => self::get_post_status(),
					'author'      => $author_id,
				], 'edit.php' );
			}
			$output .= '<div class="user-flagged-count">'
				. sprintf(
					/* translators: %s: Count of user's flagged photos possibly linked to listing of their flagged photos. */
					_n( 'Flagged: <strong>%s</strong>', 'Flagged: <strong>%s</strong>', $flagged_count, 'wporg-photos' ),
					$flagged_link ? sprintf( '<a href="%s">%d</a>', esc_url( $flagged_link ), $flagged_count ) : $flagged_count
				)
				. "</div>\n";
		}

		if ( $output ) {
			echo wp_kses_post( $output );
		}
	}

	/**
	 * Outputs JS to the post edit page of photos to support flagged photos.
	 */
	public static function output_js_for_post_edit_support() {
		$post = get_post();
		$complete = '';
		$label = '';
		if ( Registrations::get_post_type() === get_post_type( $post ) ) {
			$post_status = self::get_post_status();
			$is_flagged = get_post_status( $post ) === $post_status;
			$label_text = __( 'Flagged', 'wporg-photos' );
			?>
			<script>
			document.addEventListener('DOMContentLoaded', function() {
				const select = document.querySelector('select#post_status');
				const option = document.createElement('option');
				const labelText = <?php echo wp_json_encode( $label_text, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
				option.value = <?php echo wp_json_encode( $post_status, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
				option.textContent = labelText;
				option.selected = <?php echo wp_json_encode( $is_flagged ); ?>;
				select.appendChild(option);

				if (option.selected) {
					const label = document.querySelector('.misc-pub-section label');
					const status = document.createElement('span');
					status.id = 'post-status-display';
					status.textContent = labelText;
					label.appendChild(status);
					document.getElementById('post-status-display').textContent = labelText;
				}
			});
			</script>
			<?php
		}
	}

	/**
	 * Adds an unlinked 'Flagged (n)' status and count to the view links for a
	 * photos post listing for non-Photo Admins.
	 *
	 * Photo Admins automatically see a linked version of the link because they
	 * have access to the listing. Since Moderators don't have that access, this
	 * at least shows them that the current number of flagged photos.
	 *
	 * @param string[] $views An array of available list table views.
	 * @return string[]
	 */
	public static function add_unlinked_flagged_status( $views ) {
		$flagged_count = self::count();
		if ( ! $flagged_count ) {
			return $views;
		}

		$flagged_status = self::get_post_status();
		if ( filter_input( INPUT_GET, 'post_type' ) === Registrations::get_post_type() ) {
			if ( empty( $views[ $flagged_status ] ) ) {
				$views[ $flagged_status ] = sprintf(
					_n( 'Flagged <span class="count">(%s)</span>', 'Flagged <span class="count">(%s)</span>', $flagged_count, 'wporg-photos' ),
					number_format_i18n( $flagged_count )
				);
			}
		}

		return $views;
	}

	/**
	 * Adds custom post statuses to the Quick Edit panel.
	 *
	 * @param array $args
	 * @return array
	 */
	public static function add_custom_status_to_quick_edit( $args ) {
		$args['include'] = array_merge( $args['include'] ?? [], [ self::get_post_status() ] );
		return $args;
	}

	/**
	 * Outputs the JavaScript to allow assignment of flagged status via Quick Edit and Bulk Edit.
	 */
	public static function add_flagged_quick_edit_javascript() {
		$current_screen = get_current_screen();
		$post_type = Registrations::get_post_type();

		if ( ( "edit-{$post_type}" !== $current_screen->id ) || ( $post_type !== $current_screen->post_type ) ) {
			return;
		}
		?>
		<script>
			document.addEventListener('DOMContentLoaded', function () {
				// Function to add the new status
				function addNewStatus(target) {
					const select = target.querySelector('select[name="_status"]');
					const post_status = <?php echo wp_json_encode( self::get_post_status(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;

					if (select) {
						const optionExists = Array.from(select.options).some(opt => opt.value === post_status);
						if (!optionExists) {
							const newOption = new Option( <?php echo wp_json_encode( __( 'Flagged', 'wporg-photos' ) ); ?>, post_status);
							select.add(newOption);
						}
					}
				}

				// Function to check if a new node is the Quick Edit or Bulk Edit form
				function checkNewNode(target) {
					if (target instanceof HTMLElement && (target.classList.contains(<?php echo wp_json_encode( 'inline-edit-' . Registrations::get_post_type(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>) || target.id === 'bulk-edit')) {
						addNewStatus(target);
					}
				}

				// MutationObserver setup
				const observer = new MutationObserver((mutations) => {
					mutations.forEach((mutation) => {
						if (mutation.addedNodes) {
							mutation.addedNodes.forEach(checkNewNode);
						}
					});
				});

				observer.observe(document.getElementById('the-list'), { childList: true, subtree: true });
			}, false);
		</script>
		<?php
	}

	/**
	 * Dispatches audit writes from the actual status pair rather than Core's cached transition.
	 *
	 * @param int     $post_id     Post ID.
	 * @param WP_Post $post_after  Post after the update.
	 * @param WP_Post $post_before Post before the update.
	 */
	public static function record_flagging_transition( $post_id, $post_after, $post_before ) {
		if ( Registrations::get_post_type() !== $post_after->post_type ) {
			return;
		}

		$old_status = Rejection::get_status_before_update( $post_before );
		$new_status = $post_after->post_status;
		if ( 'pending' === $old_status && self::get_post_status() === $new_status ) {
			self::record_flagging( $post_after );
		} elseif ( self::get_post_status() === $old_status && 'pending' === $new_status ) {
			self::record_unflagging( $post_after );
		}
	}

	/**
	 * Determines if a photo post was unflagged.
	 *
	 * @param int|WP_Post $post Post object.
	 * @return bool True if the post was unflagged, else false.
	 */
	public static function was_unflagged( $post ) {
		return (bool) self::get_unflagger( $post );
	}

	/**
	 * Records the ID of the user who unflagged a post.
	 *
	 * @param int|WP_Post $post Post object.
	 * @return int|false The ID of the user who unflagged the post, else false.
	 */
	public static function get_unflagger( $post ) {
		$user_id = false;
		$post = get_post( $post );
		if ( $post ) {
			$user_id = get_post_meta( $post->ID, self::META_KEY_UNFLAGGER, true ) ?? false;
		}
		return $user_id;
	}

	/**
	 * Records the ID of the user who unflagged a post.
	 *
	 * @param int|WP_Post $post Post object.
	 */
	public static function record_unflagging( $post ) {
		if ( Registrations::get_post_type() === get_post_type( $post ) ) {
			update_post_meta( $post->ID, self::META_KEY_UNFLAGGER, get_current_user_id() );
		}
	}

	/**
	 * Determines if a photo post was manually flagged.
	 *
	 * Note: A post may have been automatically flagged based on the Vision API
	 * analysis, for which this function would return false since no actual user
	 * flagged the post. Simply check the post's post status to see if it flagged.
	 *
	 * @param int|WP_Post $post Post object.
	 * @return bool True if the post was unflagged, else false.
	 */
	public static function was_flagged( $post ) {
		return (bool) self::get_flagger( $post );
	}

	/**
	 * Records the ID of the user who flagged a post.
	 *
	 * @param int|WP_Post $post Post object.
	 * @return int|false The ID of the user who unflagged the post, else false.
	 */
	public static function get_flagger( $post ) {
		$user_id = false;
		$post = get_post( $post );
		if ( $post ) {
			$user_id = get_post_meta( $post->ID, self::META_KEY_FLAGGER, true ) ?? false;
		}
		return $user_id;
	}

	/**
	 * Records the ID of the user who flagged a post.
	 *
	 * @param int|WP_Post $post Post object.
	 */
	public static function record_flagging( $post ) {
		if ( Registrations::get_post_type() === get_post_type( $post ) ) {
			update_post_meta( $post->ID, self::META_KEY_FLAGGER, get_current_user_id() );
		}
	}

}

add_action( 'plugins_loaded', [ __NAMESPACE__ . '\Flagged', 'init' ] );
