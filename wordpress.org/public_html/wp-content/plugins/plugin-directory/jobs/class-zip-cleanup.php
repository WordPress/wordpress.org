<?php
namespace WordPressdotorg\Plugin_Directory\Jobs;

/**
 * Remove no-longer-needed ZIP files.
 *
 * @package WordPressdotorg\Plugin_Directory\Jobs
 */
class ZIP_Cleanup {

	/**
	 * The number of days post rejection/publish to keep a ZIP file.
	 *
	 * @var int
	 */
	const KEEP_DAYS = 90;

	/**
	 * The number of days post-approval to keep a ZIP file while waiting for publish.
	 *
	 * @var int
	 */
	const KEEP_DAYS_PAST_APPROVAL = 365;

	/**
	 * The cron trigger for the zip cleanup process.
	 */
	public static function cron_trigger() {

		$attachments = get_posts( [
			'fields'         => 'id=>parent',
			'post_type'      => 'attachment',
			'post_mime_type' => 'application/zip',
			'posts_per_page' => -1,
			'date_query'     => [
				// Only query for attachments uploaded more than KEEP_DAYS ago
				[
					'column' => 'post_modified_gmt',
					'before' => self::KEEP_DAYS . ' days ago',
				]
			],

			// Don't prime caches, helps with some memory when we're not really using any of it.
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		] );

		foreach ( array_chunk( $attachments, 100, true ) as $batch ) {
			// Most attachments are skipped, load the plugins and their meta for the whole batch at once to find those.
			_prime_post_caches( array_unique( array_filter( $batch ) ), false );
			$batch = array_filter( $batch, [ __CLASS__, 'is_zip_expired' ] );

			// Avoid running out of memory, and make sure the plugins below are not read from what was loaded above.
			Manager::clear_memory_heavy_variables();

			foreach ( $batch as $attachment_id => $plugin_id ) {
				// The plugin might've changed since the batch was loaded, don't delete anything without checking again.
				if ( ! self::is_zip_expired( $plugin_id ) ) {
					continue;
				}

				// Cleanup ZIP-related metadata.
				delete_post_meta( $plugin_id, '_submitted_zip_size' );
				delete_post_meta( $plugin_id, '_submitted_zip_loc' );

				// Delete the file hash from the post.
				$file_on_disk = get_attached_file( $attachment_id );
				if ( $file_on_disk && file_exists( $file_on_disk ) ) {
					$file_hash = sha1_file( $file_on_disk );
					if ( $file_hash ) {
						delete_post_meta( $plugin_id, 'uploaded_zip_hash', $file_hash );
					}
				}

				wp_delete_attachment( $attachment_id, true );
			}
		}
	}

	/**
	 * Whether the ZIPs uploaded for a plugin are no longer needed.
	 *
	 * @param int $plugin_id The post ID of the plugin the ZIP is attached to.
	 * @return bool
	 */
	protected static function is_zip_expired( $plugin_id ) {
		$plugin = get_post( $plugin_id );

		// If not a plugin upload, or something drastically is wrong..
		if ( ! $plugin_id || ! $plugin || 'plugin' !== $plugin->post_type ) {
			return false;
		}

		// If the plugin is still pending review, skip.
		if ( in_array( $plugin->post_status, [ 'draft', 'pending', 'new' ], true ) ) {
			return false;
		}

		/*
		 * Determine the 'latest' date that should be used for the purpose of removing ZIPs.
		 *
		 * The post_status is stored as `_{status}` upon transition.
		 * We want to compare to the Approval, Publish (approval -> import -> publish), and rejected dates.
		 * If a plugin is however closed between publish and now, the time to keep the initial ZIP should restart.
		 */
		$plugin_last_touched_date = 0;
		foreach ( [ 'plugin_closed_date', '_approved', '_publish', '_rejected' ] as $meta_field ) {
			$meta_value = get_post_meta( $plugin_id, $meta_field, true );
			if ( ! $meta_value ) {
				continue;
			}

			$meta_value               = is_numeric( $meta_value ) ? (int) $meta_value : strtotime( $meta_value );
			$plugin_last_touched_date = max( $plugin_last_touched_date, $meta_value );
		}

		// Something is wrong. Either the plugin is not yet approved, or post_meta is broken.
		if ( ! $plugin_last_touched_date || $plugin_last_touched_date < 1660000000 /* random round date, 2022-08-08 */ ) {
			return false;
		}

		$days_to_keep    = ( 'approved' === $plugin->post_status ) ? self::KEEP_DAYS_PAST_APPROVAL : self::KEEP_DAYS;
		$should_keep_zip = ( $plugin_last_touched_date > ( time() - $days_to_keep * DAY_IN_SECONDS ) );

		return ! $should_keep_zip;
	}

}
