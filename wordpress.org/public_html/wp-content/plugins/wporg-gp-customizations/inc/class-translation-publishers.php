<?php
/**
 * Translation Publishers.
 *
 * @package WordPressdotorg\GlotPress\Customizations
 */

namespace WordPressdotorg\GlotPress\Customizations;

use GP;

/**
 * Translation Publishers.
 *
 * A Translation Publisher is a plugin or theme committer whose own waiting
 * translations for that plugin or theme ship in its language packs wherever
 * no approved translation exists. Their strings stay waiting, so translation
 * editors can still approve, improve or reject them, and they never reach
 * the Translation Memory, which only indexes current translations.
 *
 * Publishers are assigned manually by global administrators and stored as
 * project meta on the top-level plugin or theme project.
 *
 * @see https://meta.trac.wordpress.org/ticket/8491
 */
class Translation_Publishers {

	/**
	 * Meta key on the top-level project holding the publishers' user IDs.
	 */
	const META_KEY = 'translation_publishers';

	/**
	 * Meta key on the top-level project holding when its publishers last changed.
	 */
	const DATE_META_KEY = 'translation_publishers_modified';

	/**
	 * Admin page slug.
	 */
	const PAGE_SLUG = 'translation-publishers';

	/**
	 * Returns the path of the top-level plugin or theme project.
	 *
	 * @param string $path Path of a project, like wp-plugins/akismet/stable.
	 * @return string|false Path like wp-plugins/akismet, false for other projects.
	 */
	public static function get_root_path( $path ) {
		$parts = explode( '/', trim( (string) $path, '/' ) );

		if ( count( $parts ) < 2 || ! in_array( $parts[0], array( 'wp-plugins', 'wp-themes' ), true ) || '' === $parts[1] ) {
			return false;
		}

		return $parts[0] . '/' . $parts[1];
	}

	/**
	 * Returns the top-level plugin or theme project of a project.
	 *
	 * @param \GP_Project $project Any project of a plugin or theme.
	 * @return \GP_Project|false The top-level project, false for other projects.
	 */
	public static function get_root_project( $project ) {
		$root_path = $project ? self::get_root_path( $project->path ) : false;
		if ( ! $root_path ) {
			return false;
		}

		if ( $root_path === $project->path ) {
			return $project;
		}

		return GP::$project->by_path( $root_path );
	}

	/**
	 * Returns the user IDs of the publishers of a plugin or theme.
	 *
	 * @param \GP_Project $project Any project of a plugin or theme.
	 * @return int[] User IDs.
	 */
	public static function get_user_ids( $project ) {
		$root = self::get_root_project( $project );
		if ( ! $root ) {
			return array();
		}

		$user_ids = gp_get_meta( 'project', $root->id, self::META_KEY );

		return is_array( $user_ids ) ? array_values( array_map( 'intval', $user_ids ) ) : array();
	}

	/**
	 * Whether a user is a publisher of a plugin or theme.
	 *
	 * @param int         $user_id User ID.
	 * @param \GP_Project $project Any project of a plugin or theme.
	 * @return bool
	 */
	public static function is_publisher( $user_id, $project ) {
		return $user_id && in_array( (int) $user_id, self::get_user_ids( $project ), true );
	}

	/**
	 * Adds or removes a publisher.
	 *
	 * @param \GP_Project $root    Top-level plugin or theme project.
	 * @param int         $user_id User ID.
	 * @param bool        $add     True to add, false to remove.
	 */
	public static function update( $root, $user_id, $add ) {
		$user_ids = array_diff( self::get_user_ids( $root ), array( (int) $user_id ) );
		if ( $add ) {
			$user_ids[] = (int) $user_id;
		}

		if ( $user_ids ) {
			gp_update_meta( $root->id, self::META_KEY, array_values( $user_ids ), 'project' );
		} else {
			gp_delete_meta( $root->id, self::META_KEY, null, 'project' );
		}

		gp_update_meta( $root->id, self::DATE_META_KEY, gmdate( 'Y-m-d H:i:s' ), 'project' );

		/**
		 * Fires after the Translation Publishers of a plugin or theme changed.
		 *
		 * @param \GP_Project $root Top-level plugin or theme project.
		 */
		do_action( 'wporg_translate_translation_publishers_updated', $root );
	}

	/**
	 * Returns when the publishers of a plugin or theme last changed.
	 *
	 * @param \GP_Project $project Any project of a plugin or theme.
	 * @return string|false Date in MySQL format, false if they never changed.
	 */
	public static function get_date_modified( $project ) {
		$root = self::get_root_project( $project );

		return $root ? gp_get_meta( 'project', $root->id, self::DATE_META_KEY ) : false;
	}

	/**
	 * Picks the translations that go into a language pack.
	 *
	 * Keeps the current translation of each original. For originals without one,
	 * keeps the newest waiting translation without warnings by a publisher.
	 *
	 * @param \Translation_Entry[] $entries       Current and waiting translations, as returned by `GP_Translation::for_export()`.
	 * @param int[]                $publisher_ids User IDs of the publishers.
	 * @return \Translation_Entry[] At most one translation per original, in the order given.
	 */
	public static function pick_for_language_pack( $entries, $publisher_ids ) {
		$picked = array();

		foreach ( $entries as $entry ) {
			$original_id = (int) $entry->original_id;

			if ( 'current' === $entry->translation_status ) {
				$picked[ $original_id ] = $entry;
				continue;
			}

			if (
				'waiting' !== $entry->translation_status ||
				! empty( $entry->warnings ) ||
				! in_array( (int) $entry->user_id, $publisher_ids, true )
			) {
				continue;
			}

			$other = $picked[ $original_id ] ?? null;
			if ( ! $other || ( 'current' !== $other->translation_status && $entry->date_modified > $other->date_modified ) ) {
				$picked[ $original_id ] = $entry;
			}
		}

		return array_values(
			array_filter(
				$entries,
				function ( $entry ) use ( $picked ) {
					return ( $picked[ (int) $entry->original_id ] ?? null ) === $entry;
				}
			)
		);
	}

	/**
	 * Registers the admin page for global administrators.
	 */
	public static function register_admin_page() {
		if ( ! GP::$permission->current_user_can( 'admin' ) ) {
			return;
		}

		$hook = add_menu_page(
			'Translation Publishers',
			'Translation Publishers',
			'read',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_admin_page' ),
			'dashicons-translation',
			72
		);

		add_action( 'load-' . $hook, array( __CLASS__, 'handle_admin_form' ) );
	}

	/**
	 * Adds or removes a publisher from the admin page.
	 */
	public static function handle_admin_form() {
		if ( ! isset( $_POST['project'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below.
			return;
		}

		check_admin_referer( self::PAGE_SLUG );

		if ( ! GP::$permission->current_user_can( 'admin' ) ) {
			wp_die( 'Sorry, you are not allowed to assign Translation Publishers.' );
		}

		$add       = isset( $_POST['add'] );
		$root_path = self::get_root_path( sanitize_text_field( wp_unslash( $_POST['project'] ?? '' ) ) );
		$root      = $root_path ? GP::$project->by_path( $root_path ) : false;
		$user      = get_user_by( 'login', sanitize_user( wp_unslash( $_POST['user'] ?? '' ) ) );

		if ( ! $root || ! $user ) {
			$message = 'not-found';
		} else {
			self::update( $root, $user->ID, $add );
			$message = $add ? 'added' : 'removed';
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::PAGE_SLUG,
					'message' => $message,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Renders the admin page.
	 */
	public static function render_admin_page() {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.path, m.meta_value FROM {$wpdb->gp_meta} AS m JOIN {$wpdb->gp_projects} AS p ON p.id = m.object_id WHERE m.object_type = 'project' AND m.meta_key = %s ORDER BY p.path",
				self::META_KEY
			)
		);

		$messages = array(
			'added'     => 'Translation Publisher added.',
			'removed'   => 'Translation Publisher removed.',
			'not-found' => 'Project or user not found. Use a path like wp-plugins/akismet and a WordPress.org username.',
		);
		$message  = sanitize_key( $_GET['message'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		?>
		<div class="wrap">
			<h1>Translation Publishers</h1>
			<p>A Translation Publisher&#8217;s own waiting translations ship in the language packs of their plugin or theme, in every locale, wherever no approved translation exists. Only assign plugin or theme committers.</p>

			<?php if ( isset( $messages[ $message ] ) ) : ?>
				<div class="notice notice-info"><p><?php echo esc_html( $messages[ $message ] ); ?></p></div>
			<?php endif; ?>

			<form method="post">
				<?php wp_nonce_field( self::PAGE_SLUG ); ?>
				<input type="text" name="project" placeholder="wp-plugins/slug" required />
				<input type="text" name="user" placeholder="WordPress.org username" required />
				<?php submit_button( 'Add', 'primary', 'add', false ); ?>
			</form>

			<table class="widefat striped" style="margin-top: 1em;">
				<thead><tr><th>Project</th><th>Publisher</th><th></th></tr></thead>
				<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<?php foreach ( (array) maybe_unserialize( $row->meta_value ) as $user_id ) : ?>
						<?php $user = get_user_by( 'id', $user_id ); ?>
						<tr>
							<td><?php echo esc_html( $row->path ); ?></td>
							<td><?php echo esc_html( $user ? $user->user_login : "#$user_id" ); ?></td>
							<td>
								<?php if ( $user ) : ?>
								<form method="post">
									<?php wp_nonce_field( self::PAGE_SLUG ); ?>
									<input type="hidden" name="project" value="<?php echo esc_attr( $row->path ); ?>" />
									<input type="hidden" name="user" value="<?php echo esc_attr( $user->user_login ); ?>" />
									<?php submit_button( 'Remove', 'delete small', 'remove', false ); ?>
								</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}
}
