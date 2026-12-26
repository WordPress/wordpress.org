<?php
namespace WordPressdotorg\Plugin_Directory\Jobs;

use WPORG_Ratings;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;
use WordPressdotorg\Plugin_Directory\Standalone\Plugins_Info_API;

/**
 * Sync various meta elements from other locations on WordPress.org to the plugin directory meta.
 *
 * @package WordPressdotorg\Plugin_Directory\Jobs
 */
class Meta_Sync {

	/**
	 * A static method for the cron trigger to fire.
	 */
	public static function cron_trigger() {
		$class = new Meta_Sync();
		$class->sync();
	}

	/**
	 * Process all sync actions.
	 */
	function sync() {
		$this->sync_downloads();
		Manager::clear_memory_heavy_variables();

		$this->sync_ratings();
		Manager::clear_memory_heavy_variables();

		$this->update_tested_up_to();
		Manager::clear_memory_heavy_variables();

		$this->cleanup_empty_terms();
		Manager::clear_memory_heavy_variables();
	}

	/**
	 * Sync any changed download counts to plugin meta.
	 */
	function sync_downloads() {
		global $wpdb;

		$download_count_table = PLUGINS_TABLE_PREFIX . 'download_counts';

		/*
		 * The stored counts are read first, through the `meta_key` index. Joining postmeta directly
		 * reads all of the metadata of every plugin to find this one key.
		 *
		 * A plugin with several `downloads` rows is updated if any of them is behind, hence the MIN().
		 */
		$changed_download_counts = $wpdb->get_results(
			"SELECT p.ID AS post_id, c.downloads
			FROM `{$wpdb->posts}` p
				JOIN `{$download_count_table}` c ON p.post_name = c.plugin_slug
				LEFT JOIN (
					SELECT post_id, MIN( meta_value + 0 ) AS downloads
					FROM `{$wpdb->postmeta}`
					WHERE meta_key = 'downloads'
					GROUP BY post_id
				) pm ON p.ID = pm.post_id
			WHERE
				pm.post_id IS NULL
				OR
				c.downloads - pm.downloads > 10
			"
		);

		foreach ( $changed_download_counts as $i => $row ) {
			update_post_meta( $row->post_id, 'downloads', $row->downloads );

			if ( 0 === $i % 100 ) {
				Manager::clear_memory_heavy_variables();
			}
		}
	}

	/**
	 * Sync new/updated ratings to postmeta.
	 */
	function sync_ratings() {
		global $wpdb;
		if ( ! class_exists( '\WPORG_Ratings' ) ) {
			return;
		}

		// Sync new (and updated) ratings to postmeta
		$last_review_time    = get_option( 'plugin_last_review_sync' );
		$current_review_time = $wpdb->get_var( 'SELECT MAX(`date`) FROM `ratings`' );

		if ( strtotime( $last_review_time ) >= strtotime( $current_review_time ) ) {
			return;
		}

		// Get the plugin slugs for whom extra reviews have been made, or ratings changed.
		$slugs = $wpdb->get_col( $wpdb->prepare(
			"SELECT distinct object_slug FROM `ratings` WHERE object_type = 'plugin' AND `date` >= %s AND `date` < %s",
			$last_review_time,
			$current_review_time
		) );

		foreach ( $slugs as $i => $plugin_slug ) {
			if ( 0 === $i % 100 ) {
				Manager::clear_memory_heavy_variables();
			}

			$post = Plugin_Directory::get_plugin_post( $plugin_slug );
			if ( ! $post ) {
				continue;
			}

			update_post_meta(
				$post->ID,
				'rating',
				WPORG_Ratings::get_avg_rating( 'plugin', $post->post_name )
			);
			update_post_meta(
				$post->ID,
				'ratings',
				WPORG_Ratings::get_rating_counts( 'plugin', $post->post_name )
			);
			update_post_meta(
				$post->ID,
				'num_ratings',
				WPORG_Ratings::get_rating_count( 'plugin', $post->post_name )
			);

			$author_block_query = new \WP_Query( array(
				'author' => $post->post_author,
				'post_status' => 'publish',
				'tax_query' => array(
					array(
						'taxonomy' => 'plugin_section',
						'field' => 'slug',
						'terms' => 'block',
					)
				),
				'posts_per_page' => 10,
			) );

			$author_block_count = $author_block_query->found_posts;

			$author_block_slugs = wp_list_pluck( $author_block_query->posts, 'post_name' );

			update_post_meta(
				$post->ID,
				'author_block_count',
				$author_block_count
			);

			if ( count( $author_block_slugs ) > 0 ) {

				// Grab the ratings and counts for each separate block plugin, and use that to calculate the author's average rating
				$author_rating_total = $author_rating_count = 0;
				foreach ( $author_block_slugs as $block_slug ) {
					$block_ratings = \WPORG_Ratings::get_rating_counts( 'plugin', $block_slug );
					if ( $block_ratings ) {
						foreach ( $block_ratings as $rating => $rating_count ) {
							$author_rating_total += ( $rating * $rating_count );
							$author_rating_count += $rating_count;
						}
					};
				}

				if ( $author_rating_count ) {
					$avg_block_rating = $author_rating_total / $author_rating_count;
					update_post_meta(
						$post->ID,
						'author_block_rating',
						$avg_block_rating
					);
				}

			}
		}

		update_option( 'plugin_last_review_sync', $current_review_time, 'no' );
	}

	/**
	 * After WordPress is released, update the 'tested' meta keys to the latest version as
	 * specified by `wporg_get_version_equivalents()`.
	 */
	function update_tested_up_to() {
		global $wpdb;
		if ( ! function_exists( 'wporg_get_version_equivalents' ) ) {
			return;
		}

		$equivs = wporg_get_version_equivalents();

		$latest_equiv = array();
		foreach ( $equivs as $latest_compatible_version => $compatible_with ) {
			foreach ( $compatible_with as $version ) {
				if ( $version != $latest_compatible_version ) {
					$latest_equiv[ $version ] = $latest_compatible_version;
				}
			}
		}

		$tested_meta_value_esc_sql = '"' . implode( '", "', array_map( 'esc_sql', array_keys( $latest_equiv ) ) ) . '"';
		$tested_values             = $wpdb->get_results( "SELECT post_id, post_name, meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON pm.post_id = p.ID WHERE meta_key = 'tested' AND meta_value IN( {$tested_meta_value_esc_sql} )" );

		foreach ( $tested_values as $i => $row ) {
			update_post_meta(
				$row->post_id,
				'tested',
				$latest_equiv[ $row->meta_value ]
			);

			// Update the API endpoints with the new data
			API_Update_Updater::update_single_plugin( $row->post_name );
			Plugins_Info_API::flush_plugin_information_cache( $row->post_name );

			if ( $i % 100 === 0 ) {
				Manager::clear_memory_heavy_variables();
			}
		}
	}

	/**
	 * Remove old plugin tags that are no longer in use.
	 */
	public function cleanup_empty_terms() {
		global $wpdb;

		$taxonomies = [
			'plugin_tags',
			'plugin_contributors',
			'plugin_committers',
			'plugin_support_reps'
		];
		foreach ( $taxonomies as $taxonomy ) {
			$term_ids = $wpdb->get_col( $wpdb->prepare(
				"SELECT term_id FROM $wpdb->term_taxonomy WHERE taxonomy = %s AND count = 0",
				$taxonomy
			) );
			if ( ! $term_ids ) {
				continue;
			}

			$terms = get_terms( array(
				'taxonomy'   => $taxonomy,
				'include'    => $term_ids,
				'hide_empty' => false,
				'count'      => true,
			) );

			$terms = array_filter( $terms, function( $term ) {
				return $term->count === 0;
			} );

			foreach ( $terms as $term ) {
				wp_delete_term( $term->term_id, $term->taxonomy );
			}
		}
	}
}
