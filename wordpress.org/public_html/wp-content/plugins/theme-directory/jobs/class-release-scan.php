<?php
/**
 * Scans of theme updates.
 *
 * @package WordPressdotorg\Theme_Directory\Jobs
 */

declare( strict_types = 1 );

namespace WordPressdotorg\Theme_Directory\Jobs;

use WordPressdotorg\Release_Scan\Scan;

require_once WPMU_PLUGIN_DIR . '/pub/release-scan/class-scan.php';

/**
 * Sends theme updates that were approved without a human review to the scanner, and alerts reviewers to findings.
 *
 * @package WordPressdotorg\Theme_Directory\Jobs
 */
class Release_Scan extends Scan {

	/** The kind of release scanned, as the scanner names it. */
	const SUBJECT_TYPE = 'theme';

	/** User agent of the dispatch request. */
	const USER_AGENT = 'WordPress.org Theme Directory Release Scan';

	/** Post meta key that holds the theme's active install count. */
	const ACTIVE_INSTALLS_META_KEY = '_active_installs';

	/**
	 * Queue a scan of an uploaded version that was approved without a human review.
	 *
	 * @param \WP_Theme $theme The uploaded theme.
	 * @param \WP_Post  $post  The theme post.
	 */
	public static function queue( \WP_Theme $theme, \WP_Post $post ): void {
		$version = (string) $theme->get( 'Version' );

		if ( in_array( wporg_themes_get_version_status( $post->ID, $version ), array( 'approved', 'live' ), true ) ) {
			wp_schedule_single_event( time(), 'theme_directory_release_scan', array( $post->ID, $version ) );
		}
	}

	/**
	 * Send a queued version to the scanner, to be compared against the version it replaces.
	 *
	 * @param int    $post_id The theme post ID.
	 * @param string $version The version to scan.
	 * @return bool Whether the request was accepted.
	 */
	public static function cron_trigger( int $post_id, string $version ): bool {
		$post     = get_post( $post_id );
		$zip_url  = 'https://downloads.wordpress.org/theme/%s.%s.zip';
		$previous = (string) get_post_meta( $post_id, '_live_version', true );

		// Once the scanned version is live itself, the version it replaced is the baseline.
		if ( $previous === $version ) {
			$previous = (string) get_post_meta( $post_id, '_last_live_version', true );
		}

		return self::dispatch(
			$post,
			array(
				'scan_id'              => wp_generate_uuid4(),
				'subject_type'         => self::SUBJECT_TYPE,
				'slug'                 => $post->post_name,
				'version'              => $version,
				'release_ref'          => $version,
				'current_zip_url'      => sprintf( $zip_url, $post->post_name, $version ),
				'previous_version'     => $previous ? $previous : null,
				'previous_release_ref' => $previous ? $previous : null,
				'previous_zip_url'     => $previous ? sprintf( $zip_url, $post->post_name, $previous ) : null,
				'callback_url'         => rest_url( 'themes/v1/theme/' . $post->post_name . '/release-scan' ),
				'requested_at'         => time(),
			)
		);
	}

	/**
	 * Alert reviewers to a completed scan's findings.
	 *
	 * @param \WP_Post $post   The theme post.
	 * @param array    $record The completed scan record.
	 */
	protected static function act_on_verdict( \WP_Post $post, array $record ): void {
		if ( $record['findings_count'] > 0 ) {
			self::notify_slack( $post, $record );
		}
	}

	/**
	 * Return the Slack channels a completed scan is announced in.
	 *
	 * @param array $record The completed scan record.
	 * @return array The channels to notify.
	 */
	protected static function alert_channels( array $record ): array {
		return defined( 'THEME_REVIEW_ALERT_SLACK_CHANNEL' ) && THEME_REVIEW_ALERT_SLACK_CHANNEL ? array( THEME_REVIEW_ALERT_SLACK_CHANNEL ) : array();
	}

	/**
	 * Return the Slack-formatted links shown under a scan alert.
	 *
	 * @param \WP_Post $post The theme post.
	 * @return string The links, in Slack mrkdwn.
	 */
	protected static function slack_links( \WP_Post $post ): string {
		return sprintf(
			'<https://wordpress.org/themes/wp-admin/post.php?post=%d&action=edit|wp-admin> · <https://wordpress.org/themes/%s/|Theme page>',
			$post->ID,
			$post->post_name
		);
	}

	/**
	 * Return the URL of a version's root in the themes Trac browser.
	 *
	 * @param \WP_Post $post        The theme post.
	 * @param string   $release_ref The scanned version.
	 * @return string The URL, without a trailing slash.
	 */
	protected static function source_url( \WP_Post $post, string $release_ref ): string {
		return sprintf( 'https://themes.trac.wordpress.org/browser/%s/%s', $post->post_name, rawurlencode( $release_ref ) );
	}
}
