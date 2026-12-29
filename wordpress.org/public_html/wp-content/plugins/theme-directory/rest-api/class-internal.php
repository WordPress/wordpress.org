<?php
namespace WordPressdotorg\Theme_Directory\Rest_API;
use WP_REST_Server;
use WP_Error;
use WP_Http;

class Internal {

	function __construct() {
		register_rest_route( 'themes/v1', 'update-stats', array(
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => array( $this, 'bulk_update_stats' ),
			'permission_callback' => array( $this, 'permission_check_bearer' ),
		) );

		register_rest_route( 'themes/v1', 'svn-auth', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'svn_auth' ),
			'permission_callback' => function( $request ) {
				return $this->permission_check_bearer( $request, 'THEME_SVN_AUTH_BEARER_TOKEN' );
			}
		) );
	}

	/**
	 * A Permission Check callback which validates the request with a Bearer token.
	 *
	 * @param \WP_REST_Request $request  The Rest API Request.
	 * @param string           $constant The constant to check.
	 * @return bool|\WP_Error True if the token exists, WP_Error upon failure.
	 */
	function permission_check_bearer( $request, $constant = 'THEME_API_INTERNAL_BEARER_TOKEN' ) {
		$authorization_header = $request->get_header( 'authorization' );
		$authorization_header = trim( str_ireplace( 'bearer', '', $authorization_header ) );

		if (
			! $authorization_header ||
			! defined( $constant ) ||
			! hash_equals( constant( $constant ), $authorization_header )
		) {
			return new WP_Error(
				'not_authorized',
				__( 'Sorry! You cannot do that.', 'wporg-themes' ),
				array( 'status' => \WP_Http::UNAUTHORIZED )
			);
		}

		return true;
	}

	/**
	 * Generates a SVN auth file.
	 *
	 * The SVN auth file is printed directly to the output, designed to be consumed by a cron task.
	 */
	function svn_auth() {
		global $wpdb;

		header( 'Content-Type: text/plain' );

		// Raw SQL to avoid loading every WP_Post / WP_User object causing OOM errors.
		$themes = $wpdb->get_results(
			"SELECT p.post_name as slug, u.user_login as user
			FROM {$wpdb->posts} p
			JOIN {$wpdb->users} u ON p.post_author = u.ID
			WHERE p.post_type = 'repopackage' AND p.post_status IN( 'publish', 'delist' )
			ORDER BY p.post_name ASC"
		);

		// Some users need write access to all themes, such as the dropbox user.
		$all_access_users   = get_option( 'svn_all_access', array() );
		$all_access_users[] = 'themedropbox';
		echo "[/]\n";
		echo "* = r\n";
		foreach ( array_unique( $all_access_users ) as $u ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generates SVN authz config text, not HTML.
			echo "{$u} = rw\n";
		}
		echo "\n";

		// Theme Authors.
		foreach ( $themes as $r ) {
			if ( ! $r->slug ) {
				// This should never occur, but just to ensure this never produces [/].
				continue;
			}

			printf(
				"[%s]\n%s = rw\n\n",
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generates SVN authz config text, not HTML.
				'/' . $r->slug,
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generates SVN authz config text, not HTML.
				$r->user
			);

		}

		exit();		
	}

	/**
	 * Endpoint to update a whitelisted set of postmeta fields for a bunch of theme slugs.
	 *
	 * Data is in the format of
	 * themes: {
	 *    theme-slug: {
	 *      active_installs: 1000
	 *    },
	 *    theme-slug-2: {
	 *       active_instals: 1000000
	 *    }
	 * }
	 *
	 * @param \WP_REST_Request $request The Rest API Request.
	 * @return bool true
	 */
	function bulk_update_stats( $request ) {
		$data      = $request['themes'];
		$slugs     = array_keys( (array) $data );
		$count     = 0;
		$theme_ids = array();

		foreach ( $data as $theme_slug => $stats ) {
			if ( 0 === $count % 100 ) {
				$theme_ids = $this->get_theme_ids( array_slice( $slugs, $count, 100 ) );
			}
			++$count;

			// Look anything that was not found with the rest up individually.
			$theme_id = $theme_ids[ $theme_slug ] ?? 0;
			if ( ! $theme_id ) {
				$theme = get_posts(
					array(
						'name'             => $theme_slug,
						'posts_per_page'   => 1,
						'post_type'        => 'repopackage',
						'post_status'      => array( 'publish', 'pending', 'draft', 'future', 'trash', 'suspend' ),
						'suppress_filters' => false,
					)
				);
				if ( ! $theme ) {
					continue;
				}
				$theme_id = current( $theme )->ID;
			}

			foreach ( $stats as $stat_name => $value ) {
				$stat_name = sanitize_key( (string) $stat_name );

				if ( 'active_installs' === $stat_name ) {
					$value    = $this->sanitize_active_installs( $value );
					$meta_key = '_active_installs';
				} elseif ( $stat_name ) {
					$value    = (float) $value;
					$meta_key = '_' . $stat_name;
				} else {
					continue;
				}

				$this->update_stat( $theme_id, $meta_key, $value );
			}
		}

		return true;
	}

	/**
	 * Gets the post IDs for a batch of theme slugs, and loads the posts and their meta into the object cache.
	 *
	 * This queries the database directly, as wporg_themes_pre_get_posts() limits queries for several themes to recently updated ones.
	 * It also adds delisted themes to queries for a single theme, so they're included here.
	 *
	 * @param array $slugs The theme slugs.
	 * @return int[] Post IDs, keyed by slug. Slugs that were not found are left out.
	 */
	private function get_theme_ids( $slugs ) {
		global $wpdb;

		$slugs = array_filter( array_map( 'sanitize_title_for_query', $slugs ) );
		if ( ! $slugs ) {
			return array();
		}

		$themes = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_name
				FROM {$wpdb->posts}
				WHERE post_type = 'repopackage'
					AND post_status IN ( 'publish', 'pending', 'draft', 'future', 'trash', 'suspend', 'delist' )
					AND post_name IN ( " . implode( ', ', array_fill( 0, count( $slugs ), '%s' ) ) . ' )
				ORDER BY post_date DESC',
				$slugs
			)
		);

		$theme_ids = array();
		foreach ( $themes as $theme ) {
			$theme_ids[ $theme->post_name ] ??= (int) $theme->ID;
		}

		_prime_post_caches( $theme_ids, false );

		// A failed query caches every theme as having no meta. Let each be loaded again instead.
		if ( $wpdb->last_error ) {
			wp_cache_delete_multiple( $theme_ids, 'post_meta' );
		}

		return $theme_ids;
	}

	/**
	 * Updates a stat, unless it's a number that is already stored.
	 *
	 * Meta is stored as strings, and update_post_meta() compares strictly, so given a number it never sees that nothing changed.
	 * The whole list of values is compared, so that missing and duplicate rows are still written.
	 *
	 * @param int    $post_id  The post ID.
	 * @param string $meta_key The meta key.
	 * @param mixed  $value    The new value.
	 */
	private function update_stat( $post_id, $meta_key, $value ) {
		if (
			( is_int( $value ) || is_float( $value ) ) &&
			get_metadata_raw( 'post', $post_id, $meta_key, false ) === array( (string) $value )
		) {
			return;
		}

		update_post_meta( $post_id, $meta_key, wp_slash( $value ) );
	}

	/**
	 * Sanitizes the Active Install count number to a rounded display value.
	 *
	 * @param int $active_installs The raw active install number.
	 * @return int The sanitized version for display.
	 */
	protected function sanitize_active_installs( $active_installs ) {
		if ( $active_installs > 1000000 ) {
			// 1 million +;
			return 1000000;
		} elseif ( $active_installs > 100000 ) {
			$round = 100000;
		} elseif ( $active_installs > 10000 ) {
			$round = 10000;
		} elseif ( $active_installs > 1000 ) {
			$round = 1000;
		} elseif ( $active_installs > 100 ) {
			$round = 100;
		} else {
			// Rounded to ten, else 0
			$round = 10;
		}

		return floor( $active_installs / $round ) * $round;
	}

}
new Internal();
