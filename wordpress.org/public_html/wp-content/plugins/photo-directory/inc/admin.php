<?php
/**
 * Admin customizations.
 *
 * @package WordPressdotorg\Photo_Directory
 */

namespace WordPressdotorg\Photo_Directory;

class Admin {

	const COL_NAME_AUTHOR = 'wporg-photo-author';
	const COL_NAME_FLAG  = 'wporg-flags';
	const COL_NAME_PHOTO = 'wporg-photo';
	const COL_NAME_CONTRIBUTOR_IP = 'wporg-contributor-ip';

	/**
	 * Initializes the admin functionality.
	 */
	public static function init() {
		if ( ! is_admin() ) {
			return;
		}

		$post_type = Registrations::get_post_type();

		add_action( 'admin_init',                              [ __CLASS__, 'remove_menu_pages' ] );
		add_filter( 'is_protected_meta',                       [ __CLASS__, 'is_protected_meta' ], 10, 2 );
		add_action( 'add_meta_boxes',                          [ __CLASS__, 'add_photos_meta_boxes' ], 10, 2 );
		add_action( "add_meta_boxes_{$post_type}",             [ __CLASS__, 'remove_metaboxes' ], 15 );
		add_action( 'load-edit.php',                           [ __CLASS__, 'add_admin_css' ] );
		add_action( 'load-post.php',                           [ __CLASS__, 'add_admin_css' ] );
		add_filter( "manage_{$post_type}_posts_columns",       [ __CLASS__, 'add_author_column' ] );
		add_action( "manage_{$post_type}_posts_custom_column", [ __CLASS__, 'handle_author_column_data' ], 10, 2 );
		add_filter( "manage_{$post_type}_posts_columns",       [ __CLASS__, 'add_photo_column' ] );
		add_action( "manage_{$post_type}_posts_custom_column", [ __CLASS__, 'handle_photo_column_data' ], 10, 2 );
		add_filter( "manage_{$post_type}_posts_columns",       [ __CLASS__, 'add_flags_column' ] );
		add_action( "manage_{$post_type}_posts_custom_column", [ __CLASS__, 'handle_flags_column_data' ], 10, 2 );
		add_filter( "manage_edit-{$post_type}_columns",        [ __CLASS__, 'remove_columns_from_pending_photos' ] );
		add_filter( 'post_row_actions',                        [ __CLASS__, 'add_post_action_photo_links' ], 10, 2 );
		add_filter( 'use_block_editor_for_post_type',          [ __CLASS__, 'disable_block_editor' ], 10, 2 );
		add_action( 'admin_notices',                           [ __CLASS__, 'add_notice_to_photo_media_if_pending' ] );
		add_filter( 'add_menu_classes',                        [ __CLASS__, 'add_admin_menu_pending_indicator' ] );
		add_filter( "manage_taxonomies_for_{$post_type}_columns", [ __CLASS__, 'remove_orientations_column' ], 10, 2 );

		// Record and display photo contributor IP address.
		add_action( 'transition_post_status',                  [ __CLASS__, 'record_contributor_ip' ], 10, 3 );
		add_filter( "manage_{$post_type}_posts_columns",       [ __CLASS__, 'add_contributor_ip_column' ] );
		add_action( "manage_{$post_type}_posts_custom_column", [ __CLASS__, 'handle_contributor_ip_column_data' ], 10, 2 );

		// Record and display moderator.
		add_action( 'transition_post_status',                  [ __CLASS__, 'record_moderator' ], 10, 3 );
		add_action( 'post_submitbox_misc_actions',             [ __CLASS__, 'show_moderator' ] );
		add_action( 'attachment_submitbox_misc_actions',       [ __CLASS__, 'attachment_submitbox_additions' ], 11 );

		// Show user card for photo contributor.
		add_action( 'do_meta_boxes',                           [ __CLASS__, 'register_photo_contributor_metabox' ], 1, 3 );

		// Admin notice if killswitch enabled.
		add_action( 'admin_notices',                           [ __CLASS__, 'add_notice_if_killswitch_enabled' ] );

		// Admin notice related to flagging/unflagging.
		add_action( 'admin_notices',                           [ __CLASS__, 'add_notice_if_flagged_or_unflagged' ] );

		// Admin notice related to failed publication due to missing taxonomy values.
		add_action( 'admin_notices',                           [ __CLASS__, 'add_notice_if_publish_failed_due_to_missing_taxonomies' ] );

		// Modify admin menu links for photo posts.
		add_action( 'admin_menu',                              [ __CLASS__, 'modify_admin_menu_links' ] );

		// Restrict Media Library access.
		add_action( 'admin_init',                              [ __CLASS__, 'restrict_media_library_access' ] );
		add_action( 'admin_menu',                              [ __CLASS__, 'disable_media_library' ] );

		// Navigate to next post after moderation.
		add_action( 'edit_form_top',                           [ __CLASS__, 'show_moderation_message' ] );
		add_filter( 'redirect_post_location',                  [ __CLASS__, 'redirect_to_next_post_after_moderation' ], 5, 2 );

		// Add class(es) to body tag.
		add_filter( 'admin_body_class',                        [ __CLASS__, 'add_body_class' ] );

		// Disable visual editor.
			// Prevent the visual editor from being loaded.
			add_filter( 'user_can_richedit',                   [ __CLASS__, 'disable_rich_editing' ] );
			// Force the default editor to be the HTML editor.
			add_filter( 'wp_default_editor',                   [ __CLASS__, 'force_text_editor' ], 99 );

		// Randomize the queue.
		add_filter( 'query_vars',                              [ __CLASS__, 'add_query_var_for_random' ] );
		add_action( 'pre_get_posts',                           [ __CLASS__, 'randomize_the_queue' ] );

		// Match rejection-statistic links to the exclusions used for their counts.
		add_filter( 'query_vars', [ __CLASS__, 'add_counted_rejections_query_var' ] );
		add_action( 'pre_get_posts', [ __CLASS__, 'filter_counted_rejections' ] );
		add_action( 'restrict_manage_posts', [ __CLASS__, 'preserve_counted_rejections_in_list_form' ] );

		// Add button to skip current photo in the queue.
		add_action( "add_meta_boxes_{$post_type}",             [ __CLASS__, 'add_skip_queued_photo_meta_box' ], 10, 2 );
		add_action( 'admin_init',                              [ __CLASS__, 'admin_redirect_to_next_photo' ] );

		// Shrink height of content editor.
		add_filter( 'wp_editor_settings',                      [ __CLASS__, 'shrink_editor_height' ], 10, 2 );
		// Prevent editor expand from restoring the default textarea height.
		add_filter( 'wp_editor_expand', [ __CLASS__, 'disable_editor_expand' ], 10, 2 );
	}

	/**
	 * Outputs admin notice if submissions are currently disabled due to the killswitch.
	 */
	public static function add_notice_if_killswitch_enabled() {
		if ( ! Settings::is_killswitch_enabled() ) {
			return;
		}

		printf(
			'<div id="message" class="notice notice-warning"><p>%s</p></div>' . "\n",
			/* translators: %s: URL to settings page for enabling/disabling photo uploads. */
			sprintf(
				/* translators: %s: Media settings URL. */
				wp_kses_post( __( '<strong>Photo uploads are currently disabled for all users!</strong> Uncheck <a href="%s">the setting</a> to re-enable uploading.', 'wporg-photos' ) ),
				esc_url( admin_url( 'options-media.php' ) . '#' . Settings::KILLSWITCH_OPTION_NAME )
			)
		);
	}

	/**
	 * Outputs admin notice indicating if a photo post is flagged or has been unflagged.
	 */
	public static function add_notice_if_flagged_or_unflagged() {
		$screen = get_current_screen();

		// Only add notice when editing single photo.
		$post_type = Registrations::get_post_type();
		if ( ! $screen || $post_type !== $screen->id || $post_type !== $screen->post_type ) {
			return;
		}

		$notice = $user = $user_id = '';
		$notice_type = 'warning';

		$post = get_post();
		if ( ! $post ) {
			return;
		}

		// Don't need to report flagging/unflagging for published posts.
		if ( 'publish' === $post->post_status ) {
			return;
		}

		// Note: Not reporting who flagged a post once it has been unflagged.
		if ( $user_id = Flagged::get_unflagger( $post ) ) {
			/* translators: 1: URL to the profile of the user who unflagged the photo, 2: The name of the user who unflagged the photo. */
			$notice = __( '<strong>This photo was unflagged by <a href="%1$s">%2$s</a> and is safe to moderate.</strong>', 'wporg-photos' );
			$notice_type = 'success';
		}
		elseif ( $user_id = Flagged::get_flagger( $post ) ) {
			// A user can't actually flag their own submission. This results from auto-flagging.
			if ( $user_id === $post->post_author ) {
				$notice = __( '<strong>This photo was automatically flagged due to potential concerns after image analysis.</strong>', 'wporg-photos' );
			} else {
				/* translators: 1: URL to the profile of the user who flagged the photo, 2: The name of the user who flagged the photo. */
				$notice = __( '<strong>This photo was flagged by <a href="%1$s">%2$s</a>.</strong>', 'wporg-photos' );
			}
		}

		if ( $user_id ) {
			$user = new \WP_User( $user_id );
		}

		if ( ! $user  || ! $notice ) {
			return;
		}

		printf(
			'<div id="message" class="notice notice-%s"><p>%s</p></div>' . "\n",
			esc_attr( $notice_type ),
			sprintf(
				wp_kses_post( $notice ),
				esc_url( 'https://profiles.wordpress.org/' . $user->user_nicename . '/' ),
				esc_html( $user->display_name )
			)
		);
	}

	/**
	 * Outputs admin notice if a photo post publication failed due to any custom
	 * taxonomy not having a value assigned.
	 */
	public static function add_notice_if_publish_failed_due_to_missing_taxonomies() {
		global $post;

		$meta_key = Posts::META_KEY_MISSING_TAXONOMIES;

		if ( isset( $post->ID ) ) {
			$missing_taxonomies = get_post_meta( $post->ID, $meta_key, true );

			if ( $missing_taxonomies ) {
				echo '<div class="notice notice-error is-dismissible notice-missing-taxonomies"><p>';
				printf(
					/* translators: %s: Missing taxonomy names. */
					wp_kses_post( __( '<strong>Error:</strong> Photo was not published because the following taxonomies are missing terms: %s', 'wporg-photos' ) ),
					'<strong>' . implode( '</strong>, <strong>', array_map( 'esc_html', $missing_taxonomies ) ) . '</strong>'
				);

				echo '</p></div>' . "\n";
				delete_post_meta( $post->ID, $meta_key );
			}
		}
	}

	/**
	 * Removes menu pages added by Frontend Uploader.
	 */
	public static function remove_menu_pages() {
		$post_type = Registrations::get_post_type();

		remove_submenu_page( "edit.php?post_type={$post_type}", "manage_frontend_uploader_{$post_type}s" );
		remove_submenu_page( 'upload.php', 'manage_frontend_uploader' );
	}

	/**
	 * Removes certain metaboxes.
	 *
	 * This only hides the metaboxes themselves. CSS must be added in order to
	 * also hide the checkboxes associated with the metaboxes in the Screen
	 * Options panel.
	 *
	 * Removes these metaboxes:
	 * - Custom Fields
	 * - Likes (from Jetpack)
	 * - Slug
	 * - Featured Image
	 */
	public static function remove_metaboxes() {
		$post_type = Registrations::get_post_type();

		$hide = [
			'likes_meta' => 'side',
			'postcustom' => 'normal',
			'postimagediv' => 'side',
			'slugdiv'    => 'normal',
		];

		foreach ( $hide as $mb => $context ) {
			remove_meta_box( $mb, $post_type, $context );
		}
	}

	/**
	 * Hides the meta key from the custom field dropdown.
	 *
	 * @param  bool   $protected Is the meta key protected?
	 * @param  string $meta_key  The meta key.
	 * @return bool True if meta key is protected, else false.
	 */
	public static function is_protected_meta( $protected, $meta_key ) {
		// If not already protected, check if meta key is one registered for photos.
		if ( ! $protected ) {
			$protected = in_array( $meta_key, Registrations::get_meta_key() );
		}

		// If not already protected, check if meta key is used by photos.
		if ( ! $protected ) {
			$protected_meta_keys = [
				'emailed_user',
				'post_content', // From Frontend Uploader
				'post_title',
				'photo_flagger',
				'photo_unflagger',
				'vision_colors',
				'vision_faces',
				'vision_labels',
				'vision_safe_search',
				'vision_raw_annotation',
				'vision_raw_colors',
				'vision_raw_search',
			];

			$protected = in_array( $meta_key, $protected_meta_keys );
		}

		// If not already protected, check if meta key is one dynamically generated by Frontend Uploader.
		if ( ! $protected ) {
			$protected = str_starts_with( $meta_key, 'fu_form' );
		}

		return $protected;
	}

	/**
	 * Adds hook to outputs CSS.
	 */
	public static function add_admin_css() {
		if ( ! self::should_include_photo_column() ) {
			return;
		}

		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'admin_enqueue_scripts_and_styles' ] );
	}

	/**
	 * Enqueues admin scripts and styles.
	 */
	public static function admin_enqueue_scripts_and_styles() {
		wp_enqueue_script( 'wporg-photos', plugins_url( 'assets/js/admin.js', dirname( __FILE__ ) ), [], filemtime( WPORG_PHOTO_DIRECTORY_DIRECTORY . '/assets/js/admin.js' ), true );
		wp_enqueue_style( 'wporg_photos_admin', plugins_url( 'assets/css/admin.css', WPORG_PHOTO_DIRECTORY_MAIN_FILE ), [], filemtime( WPORG_PHOTO_DIRECTORY_DIRECTORY . '/assets/css/admin.css' ) );
	}

	/**
	 * Determines if the 'Photo' column should be added to a post listing table.
	 *
	 * @param bool $include_rejected Optional. Include the 'reject' post status? Default false.
	 * @return bool True if the 'Photo' column should be added; else false.
	 */
	public static function should_include_photo_column( $include_rejected = false ) {
		$screen = get_current_screen();
		$post_type = Registrations::get_post_type();

		$pertinent_screen_ids = [
			$post_type,
			'edit-' . $post_type,
			'attachment'
		];

		$post_statuses = Photo::get_post_statuses_with_photo();
		if ( $include_rejected ) {
			$post_statuses[] = Rejection::get_post_status();
		}

		return (
			// Screen is known.
			! empty( $screen->id )
		&&
			// Screen is one that could show the photo column.
			in_array( $screen->id, $pertinent_screen_ids )
		&&
			// No post status is explicitly requested OR the post status is one that supports photos.
			( empty( $_GET['post_status'] ) || in_array( $_GET['post_status'], $post_statuses ) )
		);
	}

	/**
	 * Replaces default 'Author' column with a custom 'Author' column that shows
	 * typical author column data as well as additional data.
	 *
	 * As of WP 6.8, it no longer easy to modify the existing 'Author' column to
	 * add more data, so this adds a custom column to replace the 'Author' column.
	 *
	 * @param  array $posts_columns Array of post column titles.
	 * @return array The $posts_columns array with the photo author column added.
	 */
	public static function add_author_column( $posts_columns ) {
		if ( ! self::should_include_photo_column() ) {
			return $posts_columns;
		}

		// Position after existing 'Author' column.
		$pos = array_search( 'author', array_keys( $posts_columns ) );

		if ( ! $pos ) {
			// Else, position the column after the 'Title' column (where 'Author' is normally located).
			$pos = array_search( 'title', array_keys( $posts_columns ) );
		}

		if ( $pos ) {
			$pos++;
			$posts_columns = array_slice( $posts_columns, 0, $pos, true )
				+ [ self::COL_NAME_AUTHOR => __( 'Author', 'wporg-photos' ) ]
				+ array_slice( $posts_columns, $pos, count( $posts_columns ) - 1, true );
		} else {
			$posts_columns[ self::COL_NAME_AUTHOR ] = __( 'Author', 'wporg-photos' );
		}

		// Remove the existing 'Author' column.
		unset( $posts_columns['author'] );

		return $posts_columns;
	}

	/**
	 * Outputs the photo author column content for the post.
	 *
	 * @param string $column_name The name of the column.
	 * @param int    $post_id     The id of the post being displayed.
	 */
	public static function handle_author_column_data( $column_name, $post_id ) {
		if ( self::COL_NAME_AUTHOR !== $column_name ) {
			return;
		}

		$post = get_post( $post_id );

		// Get the same 'Author' column content as generated by core.
		$list_table = _get_list_table( 'WP_Posts_List_Table' );

		/**
		 * Fires before any photo author column content is output.
		 *
		 * @param WP_Post The post object.
		 */
		do_action( 'photo_author_column_data_start', $post );

		$list_table->column_author( $post );

		/**
		 * Fires after the default author column content is output.
		 *
		 * @param WP_Post The post object.
		 */
		do_action( 'photo_author_column_data_after_author', $post );

		// Output author submission counts.
		echo wp_kses_post( self::get_author_submission_stats( (int) get_post_field( 'post_author', $post_id ) ) );

		/**
		 * Fires at the end of the photo author column content.
		 *
		 * @param WP_Post The post object.
		 */
		do_action( 'photo_author_column_data_end', $post );
	}

	/**
	 * Adds a column to show the featured photo.
	 *
	 * @param  array $posts_columns Array of post column titles.
	 * @return array The $posts_columns array with the photo column added.
	 */
	public static function add_photo_column( $posts_columns ) {
		if ( ! self::should_include_photo_column() ) {
			return $posts_columns;
		}

		return array_slice( $posts_columns, 0, 1 )
			+ [ self::COL_NAME_PHOTO => __( 'Photo', 'wporg-photos' ) ]
			+ array_slice( $posts_columns, 1 );
	}

	/**
	 * Outputs the featured photo for the post.
	 *
	 * @since 1.0
	 *
	 * @param string $column_name The name of the column.
	 * @param int    $post_id     The id of the post being displayed.
	 */
	public static function handle_photo_column_data( $column_name, $post_id ) {
		if ( self::COL_NAME_PHOTO !== $column_name ) {
			return;
		}

		$post = get_post( $post_id );

		// Mimic standard posts by adding a prefix if post is pending.
		$prefixed_format = '%s';
		if ( isset( $post->post_status ) && in_array( $post->post_status, Photo::get_pending_post_statuses() ) ) {
			// See if a rejection reason has been set.
			$reason = Rejection::get_rejection_reason( $post );
			if ( $reason ) {
				/* translators: %s: Reason for pending rejection. */
				$prefixed_format = '<span class="pending-rejection">' . sprintf( __( 'Pending rejection - %s:' , 'wporg-photos' ), $reason  ) . '%s<span>';
			}
			elseif ( Flagged::is_post_flagged( $post ) ) {
				/* translators: %s: Pending post title. */
				$prefixed_format = __( 'Flagged: %s', 'wporg-photos' );
			}
			// Else, it is still awaiting moderation.
			else {
				/* translators: %s: Pending post title. */
				$prefixed_format = __( 'Pending: %s', 'wporg-photos' );
			}
		}

		$image_id = get_post_thumbnail_id( $post );
		$classes = '';
		if ( Photo::is_controversial( $post ) ) {
			$classes .= ' blurred';
		}

		$can_edit_post = current_user_can( 'edit_post', $post->ID );

		if ( $can_edit_post && 'trash' !== $post->post_status ) {
			printf(
				wp_kses_post( $prefixed_format ),
				sprintf(
					'<div><a class="photos-photo-link row-title" href="%s" aria-label="%s">%s</a></div>',
					esc_url( (string) get_edit_post_link( $post_id ) ),
					/* translators: %s: Post title. */
					esc_attr( sprintf( __( 'Edit photo associated with post &#8220;%s&#8221;', 'wporg-photos' ), $post->post_title ) ),
					wp_get_attachment_image( $image_id, 'thumbnail', false, [ 'class' => trim( $classes ) ] )
				)
			);
		} else {
			printf(
				'<div>%s</div>',
				sprintf( wp_kses_post( $prefixed_format ), wp_get_attachment_image( $image_id, 'thumbnail', false, [ 'class' => trim( $classes ) ] ) )
			);
		}

		/**
		 * Fires at the end of the photo column content.
		 *
		 * @param WP_Post The post object.
		 */
		do_action( 'photo_column_data_end', $post );
	}

	/**
	 * Adds a column to show flags pertaining to the photo and its submitter.
	 *
	 * @param  array $posts_columns Array of post column titles.
	 * @return array The $posts_columns array with the photo column added.
	 */
	public static function add_flags_column( $posts_columns ) {
		if ( in_array( filter_input( INPUT_GET, 'post_status' ), Photo::get_pending_post_statuses() ) ) {
			$posts_columns[ self::COL_NAME_FLAG ] = __( 'Flags', 'wporg-photos' );
		}

		return $posts_columns;
	}

	/**
	 * Outputs the content for the flags column for the post.
	 *
	 * @param string $column_name The name of the column.
	 * @param int    $post_id     The id of the post being displayed.
	 */
	public static function handle_flags_column_data( $column_name, $post_id ) {
		if ( self::COL_NAME_FLAG !== $column_name ) {
			return;
		}

		$post = get_post( $post_id );

		do_action( 'wporg_photos_flag_column_data', $post );
	}

	/**
	 * Removes certain columns from the listing of pending photos.
	 *
	 * Removes these columns:
	 * - The colors column. (Currently colors aren't auto-assigned, so rarely
	 *   is there anything to show.)
	 * - The number of likes, as provided by Jetpack.
	 *
	 * @param  array $columns Array of post column titles.
	 * @return array
	 */
	public static function remove_columns_from_pending_photos( $columns ) {
		if (
			filter_input( INPUT_GET, 'post_type' ) === Registrations::get_post_type()
		&&
			in_array( filter_input( INPUT_GET, 'post_status' ), Photo::get_pending_post_statuses() )
		) {
			unset( $columns[ 'taxonomy-' . Registrations::get_taxonomy( 'colors' ) ] );
			unset( $columns['likes'] );
			unset( $columns['stats'] );
		}

		return $columns;
	}

	/**
	 * Adds photo media-related links to post row actions for photo posts.
	 *
	 * @param string[] $actions An array of row action links.
	 * @param WP_Post  $post    The post object.
	 * @return string[]
	 */
	public static function add_post_action_photo_links( $actions, $post ) {
		// Bail if not a photo post.
		if ( ! self::should_include_photo_column() ) {
			return $actions;
		}

		// Bail if no associated image.
		$image_id = get_post_thumbnail_id( $post );
		if ( ! $image_id ) {
			return $actions;
		}

		// Add 'Edit Photo' link to edit photo media if user can edit the media.
		if ( current_user_can( 'edit_post', $image_id ) ) {
			$actions[] = sprintf(
				'<a href="%s" aria-label="%s">%s</a>',
				get_edit_post_link( $image_id ),
				/* translators: %s: Post title. */
				esc_attr( sprintf( __( 'Edit photo associated with post &#8220;%s&#8221;', 'wporg-photos' ), $post->post_title ) ),
				__( 'Edit Photo', 'wporg-photos' )
			);
		}

		// Add 'View Photo' link, which links directly to photo.
		$actions[] = sprintf(
			'<a href="%s">%s</a>',
			wp_get_attachment_url( $image_id ),
			__( 'View Photo', 'wporg-photos' )
		);

		return $actions;
	}

	/**
	 * Adds the metaboxes.
	 *
	 * @since 2.2
	 *
	 * @param string  $post_type Post type.
	 * @param WP_Post $post      Post object.
	 */
	public static function add_photos_meta_boxes( $post_type, $post ) {
		// Certain metaboxes shouldn't be shown unless in contexts where a photo is expected.
		$show = true;
		if ( ! in_array( get_post_status( $post ), Photo::get_post_statuses_with_photo() ) ) {
			$show = false;
		}

		if ( 'attachment' === $post_type  ) {
			$parent_id = wp_get_post_parent_id( $post );
			if ( ! $parent_id || Registrations::get_post_type() !== get_post_type( $parent_id ) ) {
				return;
			}
		} elseif ( Registrations::get_post_type() === get_post_type( $post->ID ) ) {
			if ( $show ) {
				add_meta_box( 'photos_photo', __( 'Photo', 'wporg-photos' ), [ __CLASS__, 'meta_box_photo' ], $post_type, 'normal' );
				add_meta_box( 'photos_by_contributor', __( 'Other Recent Photo Submissions by Contributor', 'wporg-photos' ), [ __CLASS__, 'meta_box_photos_by_contributor' ], $post_type, 'normal' );
			}
			add_meta_box( 'photos_info', __( 'Photo Info', 'wporg-photos' ), [ __CLASS__, 'meta_box_info' ], $post_type, 'side' );
		} else {
			return;
		}

		add_meta_box( 'photos_mod_flags', 'Moderation Flags', [ __CLASS__, 'meta_box_moderation_flags' ], $post_type, 'side' );

		if ( $show ) {
			add_meta_box( 'photos_exif', 'EXIF Data', [ __CLASS__, 'meta_box_exif' ], $post_type, 'side' );
		}
	}

	/**
	 * Outputs the contents for the Moderation Flag metabox.
	 *
	 * Note: Presumes that the metabox is being shown in the proper context and
	 * that 'parent_id' is included as a callback arg.
	 *
	 * @param WP_Post $post Post object.
	 * @param array   $args Associative array of additional data.
	 */
	public static function meta_box_moderation_flags( $post, $args ) {
		$parent_id = 'attachment' === $post->post_type ? wp_get_post_parent_id( $post ) : $post->ID;

		if ( ! $parent_id ) {
			return;
		}

		$flags = Photo::get_filtered_moderation_assessment( $parent_id, [] );

		if ( ! $flags ) {
			return;
		}

		echo '<dl class="photos-flagged">';
		foreach ( $flags as $flag => $class ) {
			echo '<dt>' . esc_html( ucfirst( $flag ) ) . ':</dt>';
			echo '<dd>' . esc_html( ucwords( str_replace( '_', ' ', $class ) ) ) . '</dd>';
		}
		echo "</dl>\n";

		Moderation::show_flags( $post );
	}

	/**
	 * Outputs the contents for the EXIF Data metabox.
	 *
	 * @param WP_Post $post Post object.
	 * @param array   $args Associative array of additional data.
	 */
	public static function meta_box_exif( $post, $args ) {
		$parent_id = 'attachment' === $post->post_type ? wp_get_post_parent_id( $post ) : $post->ID;

		if ( ! $parent_id ) {
			return;
		}

		$exif = Photo::get_exif( $parent_id );

		if ( ! $exif ) {
			echo '<p class="no-exif">' . esc_html__( 'No EXIF data was found.', 'wporg-photos' ) . "</p>\n";
			return;
		}

		echo '<dl>';
		foreach ( $exif as $key => $data ) {
			echo '<dt>' . esc_html( $data['label'] ) . "</dt>\n";
			echo '<dd>' . esc_html( $data['value'] ) . "</dd>\n";
		}
		echo "</dl>\n";

		// Show ALL EXIF data.
		$all_exif = Photo::get_all_exif( $parent_id );
		if ( $all_exif ) {
			ksort( $all_exif );

			echo '<div class="photo-all-exif-container">';
			echo '<button id="photo-all-exif-toggle" class="button-link hide-if-no-js" type="button" aria-expanded="true">' . esc_html__( 'Toggle all raw EXIF data', 'wporg-photos' ) . '</button>';
			echo '<dl class="photo-all-exif">';

			foreach ( $all_exif as $key => $value ) {
				if ( '' === $value ) {
					continue;
				}

				echo '<dt>' . esc_html( $key ) . "</dt>\n";
				if ( is_array( $value ) ) {
					$value = '[' . implode( ', ', $value ) . ']';
				}
				echo '<dd>' . esc_html( $value ) . "</dd>\n";
			}

			echo "</dl></div>\n";
		}
	}

	/**
	 * Outputs the contents for the Photo Info metabox.
	 *
	 * @param WP_Post $post Post object.
	 * @param array   $args Associative array of additional data.
	 */
	public static function meta_box_info( $post, $args ) {
		if ( Registrations::get_post_type() !== get_post_type( $post ) ) {
			return;
		}

		$photo_id = get_post_thumbnail_id();
		$photo    = get_post( $photo_id );

		$uploaded_on = sprintf(
			/* translators: Publish box date string. 1: Date, 2: Time. See https://www.php.net/manual/datetime.format.php */
			__( '%1$s at %2$s' ),
			/* translators: Publish box date format, see https://www.php.net/manual/datetime.format.php */
			date_i18n( _x( 'M j, Y', 'publish box date format', 'wporg-photos' ), strtotime( $photo->post_date ) ),
			/* translators: Publish box time format, see https://www.php.net/manual/datetime.format.php */
			date_i18n( _x( 'H:i', 'publish box time format', 'wporg-photos' ), strtotime( $photo->post_date ) )
		);

		$info = [];

		// Certain fields shouldn't be shown unless in contexts where a photo is expected.
		if ( $photo_id ) {
			$photo_file = get_attached_file( $photo_id );
			$meta       = wp_get_attachment_metadata( $photo_id );

			$file_size = false;

			if ( isset( $meta['filesize'] ) ) {
				$file_size = $meta['filesize'];
			} elseif ( file_exists( $photo_file ) ) {
				$file_size = filesize( $photo_file );
			}

			if ( isset( $meta['width'], $meta['height'] ) ) {
				$file_dims = "<span id='media-dims-$photo_id'>{$meta['width']}&nbsp;&times;&nbsp;{$meta['height']}</span> ";
			} else {
				$file_dims = __( 'unknown', 'wporg-photos' );
			}

			$orientation = Photo::get_orientation( $post->ID );

			$info = [
				'dimensions' => [
					'label' => __( 'Dimensions', 'wporg-photos' ),
					'value' => $file_dims,
				],
				'orientation'   => [
					'label' => __( 'Orientation', 'wporg-photos' ),
					'value' => $orientation ? esc_html( $orientation->name ) : sprintf( '<em>%s</em>', __( 'unknown', 'wporg-photos' ) ),
				],
				'filesize' => [
					'label' => __( 'File size', 'wporg-photos' ),
					'value' => $file_size ? size_format( $file_size ) : __( 'unknown', 'wporg-photos' ),
				],
				'filetype' => [
					'label' => __( 'File type', 'wporg-photos' ),
					'value' => get_post_mime_type( $photo_id ),
				],
				'filename' => [
					'label' => __( 'File name', 'wporg-photos' ),
					'value' => sprintf(
						'<a href="%s">%s</a>',
						esc_url( wp_get_original_image_url( $photo_id ) ),
						esc_html( wp_basename( $photo_file ) )
					),
				],
			];
		}

		$info = array_merge( $info, [
			'orig-filename' => [
				'label' => __( 'Original file name', 'wporg-photos' ),
				'value' => esc_html( get_post_meta( $post->ID, Registrations::get_meta_key( 'original_filename' ), true ) ),
			],
			'orig-caption'  => [
				'label' => __( 'Original caption', 'wporg-photos' ),
				'value' => esc_html( get_post_meta( $post->ID, 'post_content', true ) ),
			],
			'uploaded-at' => [
				'label' => __( 'Uploaded on', 'wporg-photos' ),
				'value' => $uploaded_on,
			],
		] );

		echo '<dl>';
		foreach ( $info as $key => $data ) {
			echo '<dt>' . esc_html( $data['label'] ) . '</dt>' . "\n";
			echo '<dd>' . wp_kses_post( $data['value'] ) . '</dd>' . "\n";
		}
		echo "</dl>\n";
	}

	/**
	 * Outputs the contents for the Photo metabox.
	 *
	 * @param WP_Post $post Post object.
	 * @param array   $args Associative array of additional data.
	 */
	public static function meta_box_photo( $post, $args ) {
		echo wp_kses_post( Template_Tags\get_photo_as_grid_item( $post, [ 900, 450 ], 'image' ) );
	}

	/**
	 * Outputs the contents for the Recent Photo Submissions by Contributor metabox.
	 *
	 * @param WP_Post $post Post object.
	 * @param array   $args Associative array of additional data.
	 */
	public static function meta_box_photos_by_contributor( $post, $args ) {
		$photos_in_grid = 24;

		// Request one more photo than is intended to be shown to determine if the contributor
		// has more photos than will be shown. Also, as the current photo will be excluded from
		// the grid, this also allows for its slot in the grid to be replaced without coming up
		// short or making an additional query.
		$recent_subs = User::get_recent_photos( $post->post_author, $photos_in_grid + 1, true );

		// Front-load all pending photos.
		usort( $recent_subs, function ( $a, $b ) {
			$a_status = $a->post_status ?? '';
			$b_status = $b->post_status ?? '';

			if ( $a_status === $b_status ) {
				return ( ( $a->post_date ?? '' ) > ( $b->post_date ?? '' ) ) ? -1 : 1;
			} elseif ( 'publish' === $a_status ) {
				return 1;
			} else {
				return -1;
			}
		} );

		echo '<div class="photos-grid">' . "\n";

		$shown_photos = 0;
		foreach ( $recent_subs as $photo ) {
			// Don't show more photos than intended.
			// An extra photo was requested to determine if the contributor has even more photos.
			if ( $shown_photos >= $photos_in_grid ) {
				break;
			}

			// Don't show the current photo in the grid.
			if ( $photo->ID === $post->ID ) {
				continue;
			}

			// Show the photo.
			echo wp_kses_post( Template_Tags\get_photo_as_grid_item( $photo, 'medium', 'edit' ) );

			$shown_photos++;
		}

		if ( ! $shown_photos ) {
			echo '<p>' . esc_html__( 'This contributor does not have any other submitted photos.', 'wporg-photos' ) . "</p>\n";
		}

		echo '</div>' . "\n";

		if ( count( $recent_subs ) > $photos_in_grid ) {
			echo '<div class="view-all-contributor-photos">';
			$link = add_query_arg( [
				'post_type'   => Registrations::get_post_type(),
				'author'      => $post->post_author,
			], 'edit.php' );
			printf(
				'<a href="%s">%s</a>',
				esc_url( $link ),
				esc_html__( 'View all photos from this contributor &rarr;', 'wporg-photos' )
			);
			echo '</div>' . "\n";
		}
	}

	/**
	 * Returns hyperlinked statistics on the author's submission counts (published,
	 * pending, rejected, etc) intended to be shown to moderators.
	 *
	 * @param int $author_id Author ID.
	 * @return string
	 */
	public static function get_author_submission_stats( $author_id ) {
		$post_type     = Registrations::get_post_type();
		$reject_status = Rejection::get_post_status();
		$stats_display = '';

		// Show number of approved photos.
		$approved_link = add_query_arg( [
			'post_type'   => $post_type,
			'post_status' => 'publish',
			'author'      => $author_id,
		], 'edit.php' );
		$stats_display .= '<div class="user-approved-count">'
		. sprintf(
			__( 'Approved: <strong>%s</strong>', 'wporg-photos' ),
			sprintf( '<a href="%s">%d</a>', $approved_link, User::count_published_photos() )
		)
		. "</div>\n";

		// Show number of photos approved on this calendar day.
		$approved_today_count = User::count_photos_for_today( 'publish' );
		if ( $approved_today_count ) {
			$approved_today_link = add_query_arg( [
				'post_type'   => $post_type,
				'post_status' => 'publish',
				'author'      => $author_id,
			], 'edit.php' );
			$stats_display .= '<div class="user-approved-today-count">'
				. sprintf(
					__( '&#x21AA; (today): %s', 'wporg-photos' ),
					sprintf( '<strong><a href="%s">%d</a></strong>', $approved_today_link, $approved_today_count )
				)
				. "</div>\n";
		}

		// Show number of pending photos if there are any.
		$pending_count = User::count_pending_photos();
		if ( $pending_count ) {
			$pending_link = add_query_arg( [
				'post_type'   => $post_type,
				'post_status' => 'pending',
				'author'      => $author_id,
			], 'edit.php' );

			$stats_display .= '<div class="user-pending-count">'
				. sprintf(
					__( 'Pending: <strong>%s</strong>', 'wporg-photos' ),
					sprintf( '<a href="%s">%d</a>', $pending_link, $pending_count )
				)
				. "</div>\n";
		}

		// Show number of rejected photos.
		$rejection_count = User::count_rejected_photos( $author_id );
		if ( $rejection_count ) {
			$rejected_link = add_query_arg( [
				'post_type'          => $post_type,
				'post_status'        => $reject_status,
				'author'             => $author_id,
				'counted_rejections' => 1,
			], 'edit.php' );
			$stats_display .= '<div class="user-rejected-count">'
				. sprintf(
					/* translators: %s: Count of user rejections linked to listing of their rejections. */
					_n( 'Rejected: <strong>%s</strong>', 'Rejected: <strong>%s</strong>', $rejection_count, 'wporg-photos' ),
					sprintf( '<a href="%s">%d</a>', $rejected_link, $rejection_count )
				)
				. "</div>\n";
		}

		// Show number of photos rejected on this calendar day.
		$rejected_today_count = User::count_photos_for_today( $reject_status, $author_id );
		if ( $rejected_today_count ) {
			$rejected_today_link = add_query_arg( [
				'post_type'          => $post_type,
				'post_status'        => $reject_status,
				'author'             => $author_id,
				'counted_rejections' => 1,
				'm'                  => current_time( 'Ymd' ),
			], 'edit.php' );
			$stats_display .= '<div class="user-rejected-today-count">'
				. sprintf(
					__( '&#x21AA; (today): %s', 'wporg-photos' ),
					sprintf( '<strong><a href="%s">%d</a></strong>', $rejected_today_link, $rejected_today_count )
				)
				. "</div>\n";
		}

		return $stats_display;
	}

	/**
	 * Registers the selector used by rejection-statistic links.
	 *
	 * @param string[] $vars Query variable names.
	 * @return string[]
	 */
	public static function add_counted_rejections_query_var( $vars ) {
		$vars[] = 'counted_rejections';
		return $vars;
	}

	/**
	 * Determines whether a query is an admin list selected by a rejection-statistic link.
	 *
	 * @param \WP_Query $query Query to check.
	 * @return bool
	 */
	protected static function is_counted_rejections_query( $query ) {
		return is_admin() && $query->is_main_query() && $query->get( 'counted_rejections' )
			&& Registrations::get_post_type() === $query->get( 'post_type' )
			&& Rejection::get_post_status() === $query->get( 'post_status' );
	}

	/**
	 * Keeps a selected rejection-statistic list selected when its search or filter form is submitted.
	 *
	 * The list form is submitted by GET and does not otherwise carry this selector.
	 */
	public static function preserve_counted_rejections_in_list_form() {
		global $wp_query;
		if ( $wp_query instanceof \WP_Query && self::is_counted_rejections_query( $wp_query ) ) {
			echo '<input type="hidden" name="counted_rejections" value="1" />';
		}
	}

	/**
	 * Applies count exclusions only to explicitly selected rejected-photo admin lists.
	 *
	 * @param \WP_Query $query Query being prepared.
	 */
	public static function filter_counted_rejections( $query ) {
		if ( ! self::is_counted_rejections_query( $query ) ) {
			return;
		}

		$exclusions = User::get_rejected_photos_meta_query();
		$existing   = $query->get( 'meta_query' );
		if ( $existing ) {
			$exclusions = [
				'relation' => 'AND',
				$existing,
				$exclusions,
			];
		}
		$query->set( 'meta_query', $exclusions );
	}

	/**
	 * Disables the block editor for photo posts.
	 *
	 * @param bool   $use_block_editor Whether the block editor should be used
	 *                                 when editing the post type or not.
	 * @param string $post_type        The post type being checked.
	 * @return bool
	 */
	public static function disable_block_editor( $use_block_editor, $post_type ) {
		if ( Registrations::get_post_type() === $post_type ) {
			$use_block_editor = false;
		}

		return $use_block_editor;
	}

	/**
	 * Outputs admin notices.
	 */
	public static function add_notice_to_photo_media_if_pending() {
		$screen = get_current_screen();
		$post_type = Registrations::get_post_type();
		$msg = '';
		$notice_type = 'info';

		if ( empty( $_GET['post' ] ) ) {
			return;
		}

		if ( 'attachment' === $screen->id ) {
			$post_id = wp_get_post_parent_id( absint( $_GET['post'] ?? 0 ) );
			if ( ! $post_id ) {
				return;
			}

			if ( get_post_type( $post_id ) !== $post_type ) {
				return;
			}

			$post = get_post( $post_id );

			if ( in_array( $post->post_status, Photo::get_pending_post_statuses() ) ) {
				$msg = sprintf(
					__( 'This photo is private (though technically directly available should its obfuscated path be known) until officially published to the site. To do so, moderate its <a href="%s">associated post</a>.', 'wporg-photos' ),
					get_edit_post_link( $post_id )
				);
				$notice_type = 'warning';
			} else {
				$msg = sprintf(
					__( 'View the photo\'s <a href="%s">associated post</a> for more information and to moderate.', 'wporg-photos' ),
					get_edit_post_link( $post_id )
				);
			}
		}

		if ( $msg ) {
			printf( '<div id="message" class="notice notice-%s"><p>%s</p></div>' . "\n", esc_attr( $notice_type ), wp_kses_post( $msg ) );
		}
	}

	/**
	 * Amends photo post type admin menu name with indicator count for pending
	 * posts.
	 *
	 * @param array $menu Associative array of administration menu items.
	 * @return array
	 */
	public static function add_admin_menu_pending_indicator( $menu ) {
		$post_type = Registrations::get_post_type();
		$menu_path = 'edit.php?post_type=' . $post_type;

		foreach ( $menu as $menu_key => $menu_data ) {
			if ( $menu_data[2] !== $menu_path ) {
				continue;
			}

			$post_counts = wp_count_posts( $post_type, 'readable' );
			$pending_count = 0;
			if ( ! empty( $post_counts->pending ) ) {
				$pending_count = $post_counts->pending;
			}

			if ( $pending_count ) {
				$indicator = sprintf(
					'<span class="update-plugins count-%s"><span class="plugin-count">%s</span></span>',
					$pending_count,
					number_format_i18n( $pending_count )
				);

				/* translators: %s: Markup indicator denoting number of pending photos. */
				$menu[ $menu_key ][0] = sprintf( __( 'Photos %s', 'wporg-photos' ), $indicator );
			}

			break;
		}

		return $menu;
	}

	/**
	 * Records the moderator of the post.
	 *
	 * @param string $new_status New post status.
	 * @param string $old_status Old post status.
	 */
	public static function record_moderator( $new_status, $old_status, $post ) {
		// Only concerned with photo post type.
		if ( Registrations::get_post_type() !== get_post_type( $post ) ) {
			return;
		}

		// Only concerned with posts changing post status
		if ( $new_status === $old_status ) {
			return;
		}

		// Only concerned with posts being published
		if ( ! in_array( $new_status, [ 'publish', 'trash' ] ) ) {
			return;
		}

		// Can only save moderating user ID if one can be obtained
		if ( $current_user_id = get_current_user_id() ) {
			update_post_meta( $post->ID, Registrations::get_meta_key( 'moderator' ), $current_user_id );
		}
	}

	/**
	 * Displays the moderator of the post in the publish metabox.
	 */
	public static function show_moderator() {
		global $post;

		if ( ! $post ) {
			return;
		}

		$moderator_link = Photo::get_moderator_link( $post );
		if ( $moderator_link ) {
			echo '<div class="misc-pub-section curtime misc-pub-curtime">';
			/* translators: %s: Link to the moderator's profile. */
			echo wp_kses_post( sprintf( __( 'Moderated by: %s', 'wporg-photos' ), $moderator_link ) );
			echo '</div>';
		}
	}

	/**
	 * Registers photo contributor meta box.
	 *
	 * @param string  $post_type The post type.
	 * @param string  $type      The mode for the meta box (normal, advanced, or side).
	 * @param WP_Post $post      The post.
	 */
	public static function register_photo_contributor_metabox( $post_type, $type, $post ) {
		// If attachment, check if it is attached to photo post type.
		if ( 'attachment' === $post_type ) {
			$parent = get_post_parent( $post );
			if ( ! $parent || Registrations::get_post_type() !== get_post_type( $parent ) ) {
				return;
			}
		}
		// Otherwise only concerned with photo post type.
		elseif ( Registrations::get_post_type() !== $post_type ) {
			return;
		}

		add_meta_box(
			'photo_contributor_card',
			__( 'Photo Contributor', 'wporg-photos' ),
			[ __CLASS__, 'add_photo_contributor_metabox' ],
			$post_type,
			'side',
			'high'
		);
	}

	/**
	 * Adds the content for the photo contributor metabox.
	 *
	 * @param object $object
	 * @param array  $box
	 */
	public static function add_photo_contributor_metabox( $object, $box ) {
		$post = $GLOBALS['post'];

		if ( 'attachment' === get_post_type( $post ) ) {
			$post = get_post_parent( $post );
		}

		$author = get_user_by( 'id', $post->post_author );
		$published_count = User::count_published_photos( $author->ID );
		$account_created = explode( ' ', $author->user_registered )[0];
		?>
		<style>
			.photo-contributor-card {
				display: flex;
				flex-flow: row wrap;
				gap: 10px;
			}
			.photo-contributor-card .avatar,
			.photo-contributor-info {
				flex: 0 1 auto;
			}
			.photo-contributor-url:after {
				font-family: 'dashicons';
				content: " \f504";
			}
		</style>
		<div class="photo-contributor-card">
			<?php echo get_avatar( $author->ID, 48 ); ?>
			<div class="photo-contributor-info">
				<strong>
					<?php if ( $author->user_url ) { ?><a class="photo-contributor-url" rel="noopener noreferrer" href="<?php echo esc_url( $author->user_url ); ?>"><?php } ?>
					<?php echo esc_html( $author->display_name ); ?>
					<?php if ( $author->user_url ) { ?></a><?php } ?>
					<div class="photo-contributor-profile"><a href="<?php echo esc_url( 'https://profiles.wordpress.org/' . $author->user_nicename . '/' ); ?>">@<?php echo esc_html( $author->user_nicename ); ?></a></div>
				</strong>
				<ul>
					<li><?php
						/* translators: %s: Linked number of photos submitted by user. */
						printf(
							/* translators: %s: Number of published photos, possibly linked. */
							wp_kses_post( __( 'Published photos: <strong>%s</strong>', 'wporg-photos' ) ),
							( 0 === $published_count )
								? (int) $published_count
								: sprintf( '<a href="%s">%s</a>', esc_url( get_author_posts_url( $author->ID ) ), (int) $published_count )
						);
					?></li>
					<li><?php
						$rejected_count = User::count_rejected_photos( $author->ID );
						$link_args = [
							'post_type'          => Registrations::get_post_type(),
							'post_status'        => Rejection::get_post_status(),
							'author'             => $author->ID,
							'counted_rejections' => 1,
						];
						/* translators: %s: Linked number of photos submitted by user that have been rejected. */
						printf(
							/* translators: %s: Number of rejected photos, possibly linked. */
							wp_kses_post( __( 'Rejected photos: <strong>%s</strong>', 'wporg-photos' ) ),
							( 0 === $rejected_count )
								? (int) $rejected_count
								: sprintf( '<a href="%s">%d</a>', esc_url( add_query_arg( $link_args, 'edit.php' ) ), (int) $rejected_count )
						);
					?></li>
					<li><?php
						$flagged_count = User::count_flagged_photos( $author->ID );
						$flagged_link = '';
						if ( $flagged_count && current_user_can( Flagged::get_capability() )) {
							$link_args = [
								'post_type'   => Registrations::get_post_type(),
								'post_status' => Flagged::get_post_status(),
								'author'      => $author->ID,
							];
							$flagged_link = add_query_arg( $link_args, 'edit.php' );
						}
						printf(
							/* translators: %s: Count of user's flagged photos possibly linked to listing of their flagged photos. */
							wp_kses_post( _n( 'Flagged photos: <strong>%s</strong>', 'Flagged photos: <strong>%s</strong>', $flagged_count, 'wporg-photos' ) ),
							$flagged_link ? sprintf( '<a href="%s">%d</a>', esc_url( $flagged_link ), (int) $flagged_count ) : (int) $flagged_count
						);
					?></li>
					<li>
					<?php
						$pending_count = User::count_pending_photos( $author->ID );
						$link_args = [
							'post_type'   => Registrations::get_post_type(),
							'post_status' => 'pending',
							'author'      => $author->ID,
						];
						printf(
							/* translators: %s: Number of pending photos, possibly linked. */
							wp_kses_post( __( 'Pending photos: <strong>%s</strong>', 'wporg-photos' ) ),
							( 0 === $pending_count )
								? (int) $pending_count
								: sprintf( '<a href="%s">%d</a>', esc_url( add_query_arg( $link_args, 'edit.php' ) ), (int) $pending_count )
						);
					?>
					</li>
					<?php
					$pending_retractions_count = Retraction::count_retractions( $author->ID, 'pending' );
					if ( $pending_retractions_count ) :
						?>
					<li>
						<?php
						printf(
							/* translators: %s: Number of pending submissions retracted at the user's request. */
							wp_kses_post( __( 'Retracted while pending: <strong>%s</strong>', 'wporg-photos' ) ),
							(int) $pending_retractions_count
						);
						?>
					</li>
					<?php endif; ?>
					<?php
					$published_retractions_count = Retraction::count_retractions( $author->ID, 'publish' );
					if ( $published_retractions_count ) :
						?>
					<li>
						<?php
						printf(
							/* translators: %s: Number of published photos removed at the user's request. */
							wp_kses_post( __( 'Retracted after publication: <strong>%s</strong>', 'wporg-photos' ) ),
							(int) $published_retractions_count
						);
						?>
					</li>
					<?php endif; ?>
					<?php if ( Retraction::has_reached_retraction_limit( $author->ID ) ) : ?>
					<li class="photo-contributor-retraction-limit"><strong><?php esc_html_e( 'At retraction limit', 'wporg-photos' ); ?></strong></li>
					<?php endif; ?>
					<li><?php
						/* translators: %s: Date user account was created. */
						printf( wp_kses_post( __( 'Created: <strong>%s</strong>', 'wporg-photos' ) ), esc_html( $account_created ) );
					?>
						</li>
				</ul>
			</div>
			<div class="photo-contributor-more-info">
			<?php
				// Output photo contributor IP address.
				if ( $contrib_ip = Photo::get_contributor_ip( $post->ID ) ) {
					// Set a class based on the IP address type.
					$ip_class = strpos( $contrib_ip, ':' ) === false ? 'ipv4' : 'ipv6';
					printf(
						/* translators: 1: Class for IP address type, 2: IP address for contributor. */
						wp_kses_post( __( 'Contributor IP address: <strong class="%1$s">%2$s</strong>', 'wporg-photos' ) ),
						esc_attr( $ip_class ),
						esc_html( $contrib_ip )
					);
				}
			?>
			</div>

			<?php if ( $rejected_count ) : ?>
			<div class="photo-contributor-rejection-stats">
				<h4><?php esc_html_e( 'Rejection stats:', 'wporg-photos' ); ?></h4>
				<?php
					$rejection_reasons = Rejection::get_user_rejection_reasons( $author->ID );
					$submission_errors_key = 'submission-error';
					$submission_errors_count = 0;

					// Omit submission errors since they don't count as rejections, but do note the count.
					if ( ! empty( $rejection_reasons[ $submission_errors_key ] ) ) {
						$submission_errors_count = $rejection_reasons[ $submission_errors_key ];
						unset( $rejection_reasons[ $submission_errors_key ] );
					}

					// Omit retractions since they don't count as rejections and are reported above.
					unset( $rejection_reasons[ Retraction::REJECTION_REASON ] );

					$total_rejections = array_reduce( array_values( $rejection_reasons ), function ( $total, $i ) { return $total += $i; }, 0 );
					$all_reasons = Rejection::get_rejection_reasons();

					if ( $rejection_reasons ) {
						echo '<table>';
						echo '<tr><th>' . esc_html__( 'Reason', 'wporg-photos' ) . '</th><th>' . esc_html__( 'Total', 'wporg-photos' ) . '</th><th>%</th></tr>';
					}
					foreach ( $rejection_reasons as $reason => $count ) {
						echo '<tr>';
						echo '<td title="' . esc_attr( $all_reasons[ $reason ]['label'] ?? '' ) . '">' . esc_html( $reason ) . '</td>';
						echo '<td>' . esc_html( number_format_i18n( $count ) ) . '</td>';
						echo '<td>' . esc_html( number_format_i18n( ( $count / $total_rejections ) * 100, 2 ) ) . '%</td>';
						echo "</tr>\n";
					}
					if ( $rejection_reasons ) {
						echo "</table>\n";
					}

					echo '<p>';
					$total_count = $published_count + $total_rejections;
					$rejection_rate = $total_count
						? round( ( $total_rejections / $total_count ) * 100, 2 )
						: 0;

					printf(
						/* translators: %s: Rejection rate as a percentage. */
						esc_html__( 'Total rejection rate: %s', 'wporg-photos' ),
						'<strong>' . esc_html( $rejection_rate ) . '%</strong>'
					);
					echo "</p>\n";

					if ( $submission_errors_count ) {
						echo '<p>';
						/* translators: %s: The number of submission errors. */
						printf( esc_html__( 'Submission errors (which aren&#8217;t counted as submissions): %s', 'wporg-photos' ), (int) $submission_errors_count );
						echo "</p>\n";
					}
				?>
			</div>
			<?php endif; ?>

		</div>

		<?php
	}

	/**
	 * Outputs additional metadata to attachment submitbox.
	 *
	 * @param WP_Post $post Attachment post ID.
	 */
	public static function attachment_submitbox_additions( $post ) {
		$post_id = wp_get_post_parent_id( $post->ID );

		if ( ! $post_id ) {
			return;
		}

		$format = '<div class="misc-pub-section misc-pub-%s">%s: <strong>%s</strong></div>';

		// Output file hash.
		if ( $file_hash = get_post_meta( $post_id, Registrations::get_meta_key( 'file_hash' ), true ) ) {
			echo wp_kses_post( sprintf( $format, 'file-hash', esc_html__( 'File hash', 'wporg-photos' ), esc_html( $file_hash ) ) );
		}

		// Output original filename.
		if ( $orig_filename = get_post_meta( $post_id, Registrations::get_meta_key( 'original_filename' ), true ) ) {
			echo wp_kses_post( sprintf( $format, 'original-filename', esc_html__( 'Original file name', 'wporg-photos' ), esc_html( $orig_filename ) ) );
		}

		// Output moderator.
		if ( $mod_link = Photo::get_moderator_link( $post_id ) ) {
			echo wp_kses_post( sprintf( $format, 'moderator', __( 'Moderator', 'wporg-photos' ), $mod_link ) );
		}
	}

	/**
	 * Records the IP address of the photo contributor.
	 *
	 * @param string  $new_status New post status.
	 * @param string  $old_status Old post status.
	 * @param WP_Post $post       Post object.
	 */
	public static function record_contributor_ip( $new_status, $old_status, $post ) {
		// Only concerned with photo post type.
		if ( Registrations::get_post_type() !== get_post_type( $post ) ) {
			return;
		}

		// Only concerned with posts on creation.
		if ( 'new' !== $old_status || 'revision' === get_post_type( $post ) ) {
			return;
		}

		$photo_contrib_ip = filter_var( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ), FILTER_VALIDATE_IP );
		if ( $photo_contrib_ip ) {
			update_post_meta( $post->ID, Registrations::get_meta_key( 'contributor_ip' ), $photo_contrib_ip );
		}
	}

	/**
	 * Adds a column to show the IP address of the photo contributor.
	 *
	 * Inserts the columns immediately after the Author column. If that's not
	 * present, then appends to end of the columns.
	 *
	 * @param array $posts_columns Array of post column titles.
	 * @return array
	 */
	public static function add_contributor_ip_column( $posts_columns ) {
		$pos = array_search( self::COL_NAME_AUTHOR, array_keys( $posts_columns ) );

		if ( $pos ) {
			$pos++;
			$posts_columns = array_slice( $posts_columns, 0, $pos, true )
				+ [ self::COL_NAME_CONTRIBUTOR_IP => __( 'Contributor IP', 'wporg-photos' ) ]
				+ array_slice( $posts_columns, $pos, count( $posts_columns ) - 1, true );
		} else {
			$posts_columns[ self::COL_NAME_CONTRIBUTOR_IP ] = __( 'Contributor IP', 'wporg-photos' );
		}

		return $posts_columns;
	}

	/**
	 * Outputs the IP address of the photo contributor.
	 *
	 * @param string $column_name The name of the column.
	 * @param int    $post_id     The id of the post being displayed.
	 */
	public static function handle_contributor_ip_column_data( $column_name, $post_id ) {
		if ( self::COL_NAME_CONTRIBUTOR_IP !== $column_name ) {
			return;
		}

		$photo_contrib_ip = Photo::get_contributor_ip( $post_id );

		if ( $photo_contrib_ip ) {
			echo '<span>' . esc_html( sanitize_text_field( $photo_contrib_ip ) ) . '</span>';
		}
	}

	/**
	 * Restricts direct access to the Media Library by moderators.
	 */
	public static function restrict_media_library_access() {
		global $pagenow;
		if (
			'upload.php' === $pagenow
		&&
			! current_user_can( get_post_type_object( 'post' )->cap->create_posts )
		) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access the media library.', 'wporg-photos' ) );
		}
	}

	/**
	 * Removes "Media Library" from the admin menu for moderators.
	 */
	public static function disable_media_library() {
		if ( ! current_user_can( get_post_type_object( 'post' )->cap->create_posts ) ) {
			remove_menu_page( 'upload.php' );
		}
	}

	/**
	 * Modifies admin menu links for photo posts.
	 *
	 * - Adds 'Queue' link to link to posts in moderation/pending
	 * - Remove 'Add New' link
	 */
	public static function modify_admin_menu_links() {
		$post_type = Registrations::get_post_type();
		$path      = 'edit.php?post_type=' . $post_type;

		// Remove 'Add New' link.
		remove_submenu_page( $path, 'post-new.php?post_type=' . $post_type );

		// Add 'Queue' link.
		$post_type_obj = get_post_type_object( $post_type );
		add_submenu_page(
			$path,
			__( 'Photos In Moderation', 'wporg-photos' ),
			__( 'Queue', 'wporg-photos' ),
			$post_type_obj->cap->edit_posts,
			esc_url( add_query_arg( [ 'post_status' => 'pending' ], $path ) ),
			'',
			1
		);
	}

	/**
	 * Outputs an admin notice when a photo post has been moderated and the
	 * moderator has been redirected to the next photo in the queue.
	 *
	 * @param WP_Post $post Post object.
	 */
	public static function show_moderation_message( $post ) {
		if (
			empty( $_GET['photomoderated'] )
		||
			empty( $_GET['photoaction'] )
		||
			Registrations::get_post_type() !== get_post_type( $post )
		) {
			return;
		}

		$moderated_post = get_post( (int) $_GET['photomoderated'] );

		if ( ! $moderated_post ) {
			return;
		}

		$message = '';
		$edit_link = get_edit_post_link( $moderated_post );

		switch ( $_GET['photoaction'] ) {
			case 'approval':
				$message = sprintf(
					/* translators: 1: Link markup to view photo post, 2: Link markup to edit photo post. */
					__( 'Photo post approved. %1$s &mdash; %2$s', 'wporg-photos' ),
					sprintf(
						' <a href="%s">%s</a>',
						esc_url( get_post_permalink( $moderated_post ) ),
						__( 'View photo post', 'wporg-photos' )
					),
					sprintf(
						' <a href="%s">%s</a>',
						esc_url( $edit_link ),
						__( 'Edit photo post', 'wporg-photos' )
					)
				);
				break;
			case 'rejection':
				$message = sprintf(
					/* translators: %s: Link markup to view photo post. */
					__( 'Photo post rejected. %s', 'wporg-photos' ),
					sprintf(
						' <a href="%s">%s</a>',
						esc_url( $edit_link ),
						__( 'Edit photo post', 'wporg-photos' )
					)
				);
				break;
			default:
				$message = '';
		}

		if ( $message ) {
			printf(
				'<div id="message" class="updated notice notice-success is-dismissible"><p>%s</p></div>',
				wp_kses_post( $message )
			);
		}
	}

	/**
	 * Overrides the redirect after moderating a post to load the next post in
	 * the queue.
	 *
	 * Only redirects if a photo post is initially published or rejected.
	 *
	 * @param string $location The destination URL.
	 * @param int    $post_id  The post ID.
	 * @return string
	 */
	public static function redirect_to_next_post_after_moderation( $location, $post_id ) {
		$is_rejection = isset( $_POST[ Rejection::$action ] );

		if (
			( isset( $_POST['publish'] ) || $is_rejection )
		&&
			Registrations::get_post_type() === get_post_type( $post_id )
		) {
			$action = $is_rejection ? 'rejection' : 'approval';
			$next_post = Posts::get_next_post_in_queue();
			if ( $next_post ) {
				$location = add_query_arg( 'photomoderated', $post_id, get_edit_post_link( $next_post, 'url' ) );
				$location = add_query_arg( 'photoaction', $action, $location );
			}
		}

		return $location;
	}

	/**
	 * Removes the 'Orientations' column from post listings.
	 *
	 * The column doesn't represent information that needs to be gleaned from a
	 * post listing overview.
	 *
	 * @param string[] $taxonomies Array of taxonomy names to show columns for.
	 * @param string   $post_type  The post type.
	 * @return string[]
	 */
	public static function remove_orientations_column( $taxonomies, $post_type ) {
		if ( Registrations::get_post_type() === $post_type ) {
			unset( $taxonomies[ Registrations::get_taxonomy( 'orientations' ) ] );
		}

		return $taxonomies;
	}

	/**
	 * Amends body tag with additional classes.
	 *
	 * @param string $classes Body classes.
	 * @return string
	 */
	public static function add_body_class( $classes ) {
		$post_type = Registrations::get_post_type();
		if (
			// Post listing of photos.
			filter_input(INPUT_GET, 'post_type') === $post_type
		||
			// Editing a photo post.
			( ( $post_id = filter_input(INPUT_GET, 'post', FILTER_SANITIZE_NUMBER_INT) ) && get_post_type( $post_id ) === $post_type )
		) {
			$classes .= ' post-type-photo';
		}

		return $classes;
	}

	/**
	 * Disables rich editor for photo posts.
	 *
	 * @param bool $user_can Can the user rich edit?
	 * @return bool
	 */
	public static function disable_rich_editing( $user_can ) {
		$post = get_post();
		if ( $user_can && $post && get_post_type( $post ) === Registrations::get_post_type() ) {
			$user_can = false;
		}

		return $user_can;
	}

	/**
	 * Forces use of the text editor for photo posts.
	 *
	 * @param string $default The default editor as chosen by user or defaulted by WP.
	 * @return string 'html'
	 */
	public static function force_text_editor( $default ) {
		$post = get_post();
		if ( $post && get_post_type( $post ) === Registrations::get_post_type() ) {
			$default = 'html';
		}

		return $default;
	}

	/**
	 * Registers meta box used for the 'skip' button to load another photo.
	 *
	 * @param WP_Post $post Post object.
	 */
	public static function add_skip_queued_photo_meta_box( $post ) {
		if ( ! $post ) {
			return;
		}

		if ( 'pending' === $post->post_status ) {
			add_meta_box(
				'photoskip',
				__( 'Skip Photo', 'wporg-photos' ),
				[ __CLASS__, 'output_skip_queued_photo_meta_box' ],
				$post->post_type,
				'side',
				'core'
			);
		}

	}

	/**
	 * Outputs the metabox for the skip button.
	 *
	 * @param WP_Post $post Current post object.
	 */
	public static function output_skip_queued_photo_meta_box( $post ) {
		printf(
			'<a href="%s" id="photo-dir-skip-photo" class="page-title-action" title="%s">%s</a>',
			esc_url( add_query_arg( 'skipphoto', '1' ) ),
			esc_attr__( 'Skip this photo and load another.', 'wporg-photos' ),
			esc_html__( 'Skip Photo', 'wporg-photos' )
		);
	}

	/**
	 * Redirects to the next photo in the queue when the current one is being skipped.
	 */
	public static function admin_redirect_to_next_photo() {
		$post_type = Registrations::get_post_type();

		// If a random photo is being requested, then redirect to one.
		if (
			'1' === sanitize_key( $_GET['skipphoto'] ?? '' )
		&&
			'edit' === sanitize_key( $_GET['action'] ?? '' )
		&&
			! empty( $_GET['post'] )
		) {
			$exclude_photos = [ absint( $_GET['post'] ) ];

			$next_photo = Posts::get_next_post_in_queue( 'rand', '', $exclude_photos );

			if ( $next_photo ) {
				wp_safe_redirect( get_edit_post_link( $next_photo->ID, 'url' ), 302 );
				exit;
			}
		}
	}

	/**
	 * Adds 'random' as a custom query variable for photo queue listings.
	 *
	 * @param string[] $vars The array of allowed query variable names.
	 * @return string[]
	 */
	public static function add_query_var_for_random( $vars ) {
		if (
			is_admin()
		&&
			is_main_query()
		&&
			Registrations::get_post_type() === sanitize_key( $_GET['post_type'] ?? '' )
		&&
			'pending' === sanitize_key( $_GET['post_status'] ?? '' )
		) {
			$vars[] = 'random';
		}

		return $vars;
	}

	/**
	 * Randomizes the list of posts in the queue.
	 *
	 * Note: Can be disabled if explicitly sorting via a post field or via query string: ?random=0
	 */
	public static function randomize_the_queue( $query ) {
		if ( ! is_admin() ) {
			return;
		}

		// Bail if disabled via query parameter.
		if ( '0' === $query->get( 'random' ) ) {
			return;
		}

		// Bail if already explicitly sorting by a post field.
		if ( ! empty( $_GET['orderby'] ) && 'random' !== $_GET['orderby'] ) {
			return;
		}

		// Ensure the request is the main query and just for the photo queue.
		if (
			$query->is_main_query()
		&&
			Registrations::get_post_type() === $query->get( 'post_type' )
		&&
			'pending' === $query->get( 'post_status' )
		) {
			$query->set( 'orderby', 'rand' );
		}
	}

	/**
	 * Shrinks the height of the content editor when editing photo posts.
	 *
	 * @param array  $settings  Array of editor arguments.
	 * @param string $editor_id Unique editor identifier.
	 * @return array
	 */
	public static function shrink_editor_height( $settings, $editor_id ) {
		global $post_type;

		if ( Registrations::get_post_type() === $post_type && 'content' === $editor_id ) {
			$settings['editor_height'] = 80;

			if ( ! isset( $settings['tinymce'] ) || ! is_array( $settings['tinymce'] ) ) {
				$settings['tinymce'] = [];
			}

			// Stops the ed_size cookie from replacing editor_height.
			$settings['tinymce']['wp_autoresize_on'] = true;
		}

		return $settings;
	}

	/**
	 * Disables editor expand for photo posts so the text editor keeps its initial height.
	 *
	 * Core's editor-expand script floors the textarea at 300px whenever the content
	 * gets shorter, which undoes the shorter editor height.
	 *
	 * @param bool   $expand    Whether to enable the expand functionality.
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function disable_editor_expand( $expand, $post_type ) {
		if ( Registrations::get_post_type() === $post_type ) {
			return false;
		}

		return $expand;
	}
}

add_action( 'plugins_loaded', [ __NAMESPACE__ . '\Admin', 'init' ] );
