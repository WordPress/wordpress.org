<?php
/**
 * Updates stats on resolved and unresolved support requests.
 *
 * @package WordPressdotorg\Plugin_Directory\Jobs
 */

namespace WordPressdotorg\Plugin_Directory\Jobs;

/**
 * Class Plugin_Support_Resolved
 *
 * @package WordPressdotorg\Plugin_Directory\Jobs
 */
class Plugin_Support_Resolved {

	/**
	 * The cron trigger for the update job.
	 *
	 * @static
	 * @global wpdb $wpdb WordPress database class.
	 */
	public static function cron_trigger() {
		global $wpdb;

		// Support resolutions are on a 2 month rolling period.
		$time_limit   = date( 'Y-m-d 00:00:00', strtotime( '-2 months' ) );
		$plugin_stats = [];

		$wpdb->set_blog_id( WPORG_SUPPORT_FORUMS_BLOGID );
		// phpcs:ignore WordPress.VIP.DirectDatabaseQuery
		$results = $wpdb->get_results( $wpdb->prepare(
			"SELECT t.slug as plugin_slug, meta_value as resolved, count(*) as topic_count, max(p.post_date) AS most_recent_thread
			FROM {$wpdb->posts} p
				JOIN {$wpdb->postmeta} pm ON (p.ID = pm.post_id AND pm.meta_key = 'topic_resolved')
				JOIN {$wpdb->term_relationships} tr ON (p.ID = tr.object_id)
				JOIN {$wpdb->term_taxonomy} tt ON (tr.term_taxonomy_id = tt.term_taxonomy_id AND tt.taxonomy = 'topic-plugin')
				JOIN {$wpdb->terms} t ON (tt.term_id = t.term_id)
			WHERE
				post_type = 'topic' AND
				post_status = 'publish' AND
				post_parent = (SELECT ID FROM {$wpdb->posts} WHERE post_type = 'forum' AND post_name = 'plugins-and-hacks') AND
				post_date >= %s
			
			GROUP BY t.slug, meta_value",
			$time_limit
		) );
		$wpdb->set_blog_id( WPORG_PLUGIN_DIRECTORY_BLOGID );

		// Without the recent threads, there's no telling which plugins have none.
		if ( $wpdb->last_error ) {
			return;
		}

		foreach ( $results as $result ) {
			$plugin_stats[ $result->plugin_slug ] ??= [
				'yes'                => 0,
				'no'                 => 0,
				'mu'                 => 0,
				'most_recent_thread' => 0,
			];

			$plugin_stats[ $result->plugin_slug ][ $result->resolved ]  = (int) $result->topic_count;
			$plugin_stats[ $result->plugin_slug ]['most_recent_thread'] = max(
				strtotime( $result->most_recent_thread ),
				$plugin_stats[ $result->plugin_slug ]['most_recent_thread']
			);
		}

		foreach ( array_chunk( $plugin_stats, 100, true ) as $plugin_stats_chunk ) {
			// Numeric slugs are integers as array keys. post_name__in matches them as slugs, never as post IDs.
			$plugins = get_posts(
				[
					'post_type'              => 'plugin',
					'post_status'            => 'publish',
					'post_name__in'          => array_keys( $plugin_stats_chunk ),
					'posts_per_page'         => -1,
					'update_post_term_cache' => false,
				]
			);

			foreach ( $plugins as $plugin ) {
				$stats = $plugin_stats_chunk[ $plugin->post_name ] ?? false;
				if ( ! $stats ) {
					continue;
				}

				self::update_meta( $plugin->ID, 'support_threads', $stats['yes'] + $stats['no'] );
				self::update_meta( $plugin->ID, 'support_threads_resolved', $stats['yes'] );
				self::update_meta( $plugin->ID, '_last_support_thread', $stats['most_recent_thread'] );
			}

			Manager::clear_memory_heavy_variables();
		}

		// Find any plugin whose last support thread was before the above time cutoff and mark it as having no threads.
		$plugins = get_posts( [
			'post_type'      => 'plugin',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => [
				[
					[
						'key'     => '_last_support_thread',
						'compare' => '<',
						'value'   => strtotime( $time_limit ),
					],
					'relation' => 'OR',
					[
						'key'     => '_last_support_thread',
						'compare' => 'NOT EXISTS',
					],
				],
				[
					'key'     => 'support_threads',
					'compare' => '>',
					'value'   => 0,
				],
			],
		] );

		foreach ( $plugins as $plugin_id ) {
			// It has recent threads, so its lookup above failed. The next run updates it.
			if ( isset( $plugin_stats[ get_post_field( 'post_name', $plugin_id ) ] ) ) {
				continue;
			}

			update_post_meta( $plugin_id, 'support_threads', 0 );
			update_post_meta( $plugin_id, 'support_threads_resolved', 0 );
		}
	}

	/**
	 * Updates a numeric meta value, only when it differs from what is stored.
	 *
	 * Meta is stored as strings, and update_post_meta() compares strictly, so given an integer it never sees that nothing changed.
	 * The whole list of values is compared, so that missing and duplicate rows are still written.
	 *
	 * @param int    $post_id The post ID.
	 * @param string $key     The meta key.
	 * @param int    $value   The new value.
	 */
	private static function update_meta( $post_id, $key, $value ) {
		if ( get_post_meta( $post_id, $key, false ) !== [ (string) $value ] ) {
			update_post_meta( $post_id, $key, $value );
		}
	}

}
