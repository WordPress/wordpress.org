<?php
/**
 * Gandalf scan integration for plugin updates.
 *
 * @package WordPressdotorg\Plugin_Directory\Jobs
 */

namespace WordPressdotorg\Plugin_Directory\Jobs;

use WordPressdotorg\Plugin_Directory\Email\Security_Scan_Findings;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;
use WordPressdotorg\Plugin_Directory\Template;
use WordPressdotorg\Plugin_Directory\Tools;
use WordPressdotorg\Release_Scan\Scan;

require_once WPMU_PLUGIN_DIR . '/pub/release-scan/class-scan.php';

/**
 * Sends plugin updates to the scanner for security scans and acts on the results.
 *
 * Completed scans whose maximum risk score reaches the block threshold hold
 * the scanned release out of the update API — the previously served version
 * keeps being served.
 *
 * @package WordPressdotorg\Plugin_Directory\Jobs
 */
class Plugin_Scan_Gandalf extends Scan {

	/** Pending scans keyed by scan_id, used to recognize callbacks. */
	const PENDING_META_KEY = '_gandalf_scan_pending';

	/** Verdict hashes already sent to Slack, to avoid duplicate alerts. */
	const NOTIFIED_META_KEY = '_gandalf_scan_notified';

	/** Last dispatch or callback error for quick operator debugging. */
	const LAST_ERROR_META_KEY = '_gandalf_scan_last_error';

	/** Consumed callbacks keyed by scan_id, to acknowledge retries without repeating effects. */
	const CONSUMED_META_KEY = '_gandalf_scan_consumed';

	/** Verdict hashes already emailed to the plugin committers, to avoid duplicate emails. */
	const EMAILED_META_KEY = '_gandalf_scan_emailed';

	/** Completed scans with a max risk score at or above this have their release blocked. */
	const BLOCK_RISK_SCORE = 8.0;

	/** Completed scans with a max risk score at or above this have their committers emailed. */
	const NOTIFY_RISK_SCORE = self::BLOCK_RISK_SCORE;

	/** The kind of release scanned, as the scanner names it. */
	const SUBJECT_TYPE = 'plugin';

	/** User agent of the dispatch request. */
	const USER_AGENT = 'WordPress.org Plugin Directory Gandalf Scan';

	/** Cache key prefix of the per-plugin callback lock. */
	const LOCK_KEY_PREFIX = 'gandalf-scan-callback-';

	/** Cache group of the per-plugin callback lock. */
	const LOCK_GROUP = 'plugin-scans';

	/** Suffix of the error codes for callbacks that match no pending scan. */
	const ERROR_SLUG = 'gandalf_scan';

	/**
	 * Dispatch a Gandalf scan from the importer context carried through cron.
	 *
	 * @param \WP_Post $plugin         The plugin post.
	 * @param array    $import_context The importer context.
	 * @return bool Whether the request was accepted.
	 */
	public static function dispatch_from_import_context( $plugin, $import_context ) {
		if ( ! defined( 'WP_GANDALF_SCAN_SHARED_SECRET' ) || ! WP_GANDALF_SCAN_SHARED_SECRET ) {
			return false;
		}

		if (
			! isset( $import_context['stable_tag'], $import_context['old_stable_tag'], $import_context['changed_svn_tags'] ) ||
			! is_string( $import_context['stable_tag'] ) ||
			! is_string( $import_context['old_stable_tag'] ) ||
			! is_array( $import_context['changed_svn_tags'] )
		) {
			return false;
		}

		$stable_tag       = $import_context['stable_tag'];
		$old_stable_tag   = $import_context['old_stable_tag'];
		$changed_svn_tags = array_map( 'strval', $import_context['changed_svn_tags'] );
		$release_ref      = trim( $stable_tag ) ?: 'trunk';

		// Trunk-only commits should not rescan a tag-based stable ZIP that was not rebuilt.
		if ( $stable_tag === $old_stable_tag && ! in_array( $release_ref, $changed_svn_tags, true ) ) {
			return false;
		}

		// Version is post-import state; without it, the ZIP identity is not reliable.
		$version = get_post_meta( $plugin->ID, 'version', true );
		if ( ! $version ) {
			return false;
		}

		$previous_release_ref = get_post_meta( $plugin->ID, 'last_stable_tag', true ) ?: null;
		$previous_version     = get_post_meta( $plugin->ID, 'last_version', true ) ?: null;
		$previous_zip_url     = null;

		// A blocked or cooling-down release never reaches `update_source`, so diffing against the served release keeps a re-tagged payload from becoming its own baseline.
		$served = API_Update_Updater::get_served_release( $plugin->post_name );
		if ( $served && substr( $version, 0, 128 ) !== $served->version ) {
			$previous_release_ref = $served->stable_tag ?: null;
			$previous_version     = $served->version ?: null;
		}

		// A blocked release must not be the baseline either way — dropping it makes the scanner run a full scan.
		if ( $previous_release_ref && API_Update_Updater::is_release_blocked( Plugin_Directory::get_release( $plugin, $previous_release_ref ) ) ) {
			$previous_release_ref = null;
			$previous_version     = null;
		}

		if ( $previous_release_ref && $previous_release_ref !== $release_ref && 'trunk' !== $previous_release_ref ) {
			$previous_zip_url = Template::download_link( $plugin, $previous_release_ref );
		}

		return self::dispatch(
			$plugin,
			[
				'scan_id'              => wp_generate_uuid4(),
				'subject_type'         => 'plugin',
				'slug'                 => $plugin->post_name,
				'version'              => $version,
				'release_ref'          => $release_ref,
				'current_zip_url'      => Template::download_link( $plugin, $release_ref ),
				'previous_version'     => $previous_zip_url ? $previous_version : null,
				'previous_release_ref' => $previous_zip_url ? $previous_release_ref : null,
				'previous_zip_url'     => $previous_zip_url,
				'callback_url'         => rest_url( 'plugins/v1/plugin/' . $plugin->post_name . '/gandalf-scan' ),
				'requested_at'         => time(),
			]
		);
	}

	/**
	 * Block the release when the verdict calls for it, and notify reviewers and committers.
	 *
	 * @param \WP_Post $plugin The plugin post.
	 * @param array    $record The completed scan record.
	 */
	protected static function act_on_verdict( $plugin, $record ): void {
		/**
		 * Filters the risk score at which a completed security scan blocks the release.
		 *
		 * @param float    $threshold The block threshold, from 0 to 10.
		 * @param \WP_Post $plugin    The plugin post.
		 */
		$threshold = (float) apply_filters( 'wporg_plugins_security_scan_block_risk_score', self::BLOCK_RISK_SCORE, $plugin );

		if ( $record['max_risk_score'] >= $threshold && self::block_release( $plugin, $record ) ) {
			$record['action']           = 'blocked';
			$record['block_risk_score'] = $threshold;

			self::record_review_note( $plugin, $record );
		}

		if ( $record['findings_count'] > 0 || 'advisory' !== $record['action'] ) {
			self::notify_slack( $plugin, $record );
		}

		self::notify_committers( $plugin, $record );
	}

	/**
	 * Return the title of a scan alert in Slack.
	 *
	 * @param \WP_Post $plugin The plugin post.
	 * @return string The title, as plain text.
	 */
	protected static function slack_title( $plugin ): string {
		$title = parent::slack_title( $plugin );
		if ( 'closed' === $plugin->post_status ) {
			$title .= ' (closed)';
		}

		return $title;
	}

	/**
	 * Return the Slack-formatted links shown under a scan alert.
	 *
	 * @param \WP_Post $plugin The plugin post.
	 * @return string The links, in Slack mrkdwn.
	 */
	protected static function slack_links( $plugin ): string {
		return sprintf(
			'<https://wordpress.org/plugins/wp-admin/post.php?post=%d&action=edit|wp-admin> · <https://wordpress.org/plugins/%s/|Plugin page>',
			$plugin->ID,
			$plugin->post_name
		);
	}

	/**
	 * Block the scanned release, once the verdict is known to still apply to it.
	 *
	 * A verdict for a release that is no longer the plugin's current one, or
	 * that is already being served, can't un-ship anything — blocking is
	 * refused and the result stays advisory.
	 *
	 * @param \WP_Post $plugin The plugin post.
	 * @param array    $record The completed scan record.
	 * @return bool Whether the release was blocked.
	 */
	protected static function block_release( $plugin, $record ) {
		// Whether the verdict still applies turns on the scanned tag, never the version header an author can rename inside it.
		$current     = API_Update_Updater::get_current_release( $plugin );
		$scanned_tag = 'trunk' === $record['release_ref'] ? 'trunk@' . $record['version'] : $record['release_ref'];

		if ( ! $current || (string) ( $current['tag'] ?? '' ) !== (string) $scanned_tag ) {
			return false;
		}

		return API_Update_Updater::block_release(
			$plugin->post_name,
			[
				'scan_id'    => $record['scan_id'],
				'risk_score' => $record['max_risk_score'],
			]
		);
	}

	/**
	 * Leave an internal note with the scan findings for the plugin review team.
	 *
	 * @param \WP_Post $plugin The plugin post.
	 * @param array    $record The completed scan record.
	 */
	protected static function record_review_note( $plugin, $record ) {
		$note = sprintf(
			'Automatically blocked version %s (%s) from being served: security scan %s reported a maximum risk score of %s. Force-release to serve it.',
			esc_html( $record['version'] ),
			esc_html( $record['release_ref'] ),
			esc_html( $record['scan_id'] ),
			esc_html( number_format( (float) $record['max_risk_score'], 1 ) )
		);

		$note .= '<br><br>Findings:';
		foreach ( self::top_findings( $record['findings'], 10 ) as $finding ) {
			$note .= sprintf(
				'<br>&#8226; <strong>%s</strong> &mdash; %s',
				esc_html( number_format( (float) $finding['risk_score'], 1 ) ),
				esc_html( self::excerpt( $finding['title'] ?? '', 200 ) )
			);

			if ( ! empty( $finding['file_path'] ) ) {
				$note .= sprintf(
					'<br>&nbsp;&nbsp;%s%s',
					esc_html( $finding['file_path'] ),
					empty( $finding['line'] ) ? '' : ':' . (int) $finding['line']
				);
			}

			// The contract only requires a finding's risk_score; read the rest defensively.
			$investigation = $finding['investigation'] ?? [];
			if ( 'completed' === ( $investigation['status'] ?? '' ) && in_array( $investigation['result'] ?? '', [ 'reproduced', 'conditional' ], true ) ) {
				$note .= sprintf(
					'<br>&nbsp;&nbsp;Investigation (%s): %s',
					esc_html( $investigation['result'] ),
					esc_html( self::excerpt( $investigation['summary'] ?? '', 200 ) )
				);
			}
		}

		$note .= '<br><br>Report: ' . esc_url( $record['report_url'] );

		$wordpressdotorg = get_user_by( 'slug', 'wordpressdotorg' );

		// wp_insert_comment() unslashes; slash so backslashes in finding strings survive.
		Tools::audit_log( wp_slash( $note ), $plugin, $wordpressdotorg ? $wordpressdotorg : false );
	}

	/**
	 * Return the Slack channels a completed scan is announced in.
	 *
	 * Blocked releases go to a dedicated channel as well, so the block log
	 * stays readable next to the general findings feed.
	 *
	 * @param array $record The completed scan record.
	 * @return array The channels to notify.
	 */
	protected static function alert_channels( $record ): array {
		$channels = [];

		if ( defined( 'PLUGIN_REVIEW_ALERT_SLACK_CHANNEL' ) && PLUGIN_REVIEW_ALERT_SLACK_CHANNEL ) {
			$channels[] = PLUGIN_REVIEW_ALERT_SLACK_CHANNEL;
		}

		if ( 'blocked' === $record['action'] && defined( 'PLUGIN_REVIEW_BLOCKED_SLACK_CHANNEL' ) && PLUGIN_REVIEW_BLOCKED_SLACK_CHANNEL ) {
			$channels[] = PLUGIN_REVIEW_BLOCKED_SLACK_CHANNEL;
		}

		return array_unique( $channels );
	}

	/**
	 * Email the plugin committers about a completed scan's findings.
	 *
	 * @param \WP_Post $plugin The plugin post.
	 * @param array    $record The completed scan record.
	 */
	protected static function notify_committers( $plugin, $record ) {
		if ( empty( $record['verdict_hash'] ) ) {
			return;
		}

		/**
		 * Filters the risk score at which a completed security scan emails the plugin committers.
		 *
		 * @param float    $threshold The notification threshold, from 0 to 10. Above 10 disables the emails.
		 * @param \WP_Post $plugin    The plugin post.
		 */
		$threshold = (float) apply_filters( 'wporg_plugins_security_scan_notify_risk_score', self::NOTIFY_RISK_SCORE, $plugin );

		if ( $record['max_risk_score'] < $threshold ) {
			return;
		}

		$already_emailed = get_post_meta( $plugin->ID, self::EMAILED_META_KEY, true ) ?: [];
		foreach ( $already_emailed as $hash => $time ) {
			if ( $time < time() - MONTH_IN_SECONDS ) {
				unset( $already_emailed[ $hash ] );
			}
		}

		// Release blocks always email; only advisory results deduplicate.
		if ( 'advisory' === $record['action'] && isset( $already_emailed[ $record['verdict_hash'] ] ) ) {
			update_post_meta( $plugin->ID, self::EMAILED_META_KEY, $already_emailed );
			return;
		}

		$committers = array_diff(
			Tools::get_plugin_committers( $plugin ),
			$GLOBALS['bot_accounts'] ?? [],
			$GLOBALS['nologin_accounts'] ?? []
		);
		if ( ! $committers ) {
			return;
		}

		$already_emailed[ $record['verdict_hash'] ] = time();
		update_post_meta( $plugin->ID, self::EMAILED_META_KEY, $already_emailed );

		$record['findings'] = self::top_findings( $record['findings'], 10 );

		$email = new Security_Scan_Findings(
			$plugin,
			$committers,
			[
				'record' => $record,
				'who'    => 'WordPress.org',
			]
		);
		$email->send();
	}

	/**
	 * Return a Slack link to the finding's file in the plugins Trac browser.
	 *
	 * @param \WP_Post $plugin      The plugin post.
	 * @param string   $release_ref The scanned release ref.
	 * @param string   $file_path   The file path, relative to the plugin root.
	 * @param int      $line        The line number, or 0 for none.
	 * @return string The Slack-formatted link.
	 */
	protected static function file_link( $plugin, $release_ref, $file_path, $line ): string {
		$file_path = ltrim( (string) $file_path, '/' );

		// URL-encoding the untrusted path segments also keeps | and > from breaking the link syntax.
		$url = sprintf(
			'https://plugins.trac.wordpress.org/browser/%s/%s/%s',
			$plugin->post_name,
			'trunk' === $release_ref ? 'trunk' : 'tags/' . rawurlencode( $release_ref ),
			implode( '/', array_map( 'rawurlencode', explode( '/', $file_path ) ) )
		);

		$label = $file_path;
		if ( $line ) {
			$url   .= '#L' . $line;
			$label .= ':' . $line;
		}

		return sprintf( '<%s|%s>', $url, htmlspecialchars( $label, ENT_NOQUOTES ) );
	}
}
