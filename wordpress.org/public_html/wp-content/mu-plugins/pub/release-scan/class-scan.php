<?php
/**
 * Scans of the releases a directory serves.
 *
 * @package WordPressdotorg\Release_Scan
 */

declare( strict_types = 1 );

namespace WordPressdotorg\Release_Scan;

/**
 * Sends releases to the scanner, consumes its callbacks, and alerts reviewers in Slack.
 *
 * What a completed scan means for a release is each directory's own decision,
 * made in act_on_verdict().
 *
 * @package WordPressdotorg\Release_Scan
 */
abstract class Scan {

	/** Pending scans keyed by scan_id, used to recognize callbacks. */
	const PENDING_META_KEY = '_release_scan_pending';

	/** Verdict hashes already sent to Slack, to avoid duplicate alerts. */
	const NOTIFIED_META_KEY = '_release_scan_notified';

	/** Last dispatch or callback error for quick operator debugging. */
	const LAST_ERROR_META_KEY = '_release_scan_last_error';

	/** Consumed callbacks keyed by scan_id, to acknowledge retries without repeating effects. */
	const CONSUMED_META_KEY = '_release_scan_consumed';

	/** The scanner's endpoint. */
	const ENDPOINT = 'https://gandalf.wordpress.org/scan';

	/** Name of the constant that holds the secret shared with the scanner. */
	const SECRET_CONSTANT = 'WP_GANDALF_SCAN_SHARED_SECRET';

	/** The scanner's name in logs, stored errors, and Slack. */
	const SCANNER_NAME = 'Gandalf';

	/** The kind of release a directory scans, as the scanner names it: `plugin` or `theme`. */
	const SUBJECT_TYPE = '';

	/** User agent of the dispatch request. */
	const USER_AGENT = 'WordPress.org Release Scan';

	/** Cache key prefix of the per-post callback lock. */
	const LOCK_KEY_PREFIX = 'release-scan-callback-';

	/** Cache group of the per-post callback lock. */
	const LOCK_GROUP = 'release-scan';

	/** Suffix of the error codes for callbacks that match no pending scan. */
	const ERROR_SLUG = 'release_scan';

	/** Post meta key that holds the release's active install count. */
	const ACTIVE_INSTALLS_META_KEY = 'active_installs';

	/**
	 * Act on a completed scan: hold the release if it calls for that, and notify whoever needs to know.
	 *
	 * @param \WP_Post $post   The scanned release's post.
	 * @param array    $record The completed scan record; its `action` is `advisory` until the release is held.
	 */
	abstract protected static function act_on_verdict( \WP_Post $post, array $record ): void;

	/**
	 * Return the Slack channels a completed scan is announced in.
	 *
	 * @param array $record The completed scan record.
	 * @return array The channels to notify.
	 */
	abstract protected static function alert_channels( array $record ): array;

	/**
	 * Return the Slack-formatted links shown under a scan alert.
	 *
	 * @param \WP_Post $post The scanned release's post.
	 * @return string The links, in Slack mrkdwn.
	 */
	abstract protected static function slack_links( \WP_Post $post ): string;

	/**
	 * Return a Slack link to a finding's file in the directory's source browser.
	 *
	 * @param \WP_Post $post        The scanned release's post.
	 * @param string   $release_ref The scanned release ref.
	 * @param string   $file_path   The file path, relative to the release root.
	 * @param int      $line        The line number, or 0 for none.
	 * @return string The Slack-formatted link.
	 */
	abstract protected static function file_link( \WP_Post $post, string $release_ref, string $file_path, int $line ): string;

	/**
	 * Return the secret shared with the scanner.
	 *
	 * @return string The secret, or an empty string when none is configured.
	 */
	protected static function shared_secret(): string {
		return defined( static::SECRET_CONSTANT ) ? (string) constant( static::SECRET_CONSTANT ) : '';
	}

	/**
	 * Return the title of a scan alert in Slack.
	 *
	 * @param \WP_Post $post The scanned release's post.
	 * @return string The title, as plain text.
	 */
	protected static function slack_title( \WP_Post $post ): string {
		// Post titles are stored entity-encoded; the header block is plain text, so only decode.
		return html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * POST a queued scan request to the scanner.
	 *
	 * @param \WP_Post $post         The scanned release's post.
	 * @param array    $request_data The scan request data.
	 * @return bool Whether the request was accepted.
	 */
	public static function dispatch( \WP_Post $post, array $request_data ): bool {
		$secret = static::shared_secret();
		if ( ! $secret ) {
			return false;
		}

		$pending = static::meta_array( $post, static::PENDING_META_KEY );
		foreach ( $pending as $scan_id => $record ) {
			if ( ! is_array( $record ) || ( $record['requested_at'] ?? 0 ) < time() - DAY_IN_SECONDS ) {
				unset( $pending[ $scan_id ] );
			}
		}

		$pending[ $request_data['scan_id'] ] = array(
			'version'      => $request_data['version'],
			'release_ref'  => $request_data['release_ref'],
			'requested_at' => $request_data['requested_at'],
		);
		update_post_meta( $post->ID, static::PENDING_META_KEY, $pending );

		$response = wp_safe_remote_post(
			static::ENDPOINT,
			array(
				'timeout'    => 15,
				'user-agent' => static::USER_AGENT,
				'headers'    => array(
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $secret,
					'Content-Type'  => 'application/json',
				),
				'body'       => wp_json_encode( $request_data ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return static::dispatch_failed( $post, $request_data, $response->get_error_message(), 'dispatch_wp_error' );
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		if ( $response_code < 200 || $response_code >= 300 ) {
			return static::dispatch_failed( $post, $request_data, sprintf( '%s returned HTTP %d.', static::SCANNER_NAME, $response_code ), 'dispatch_http_error' );
		}

		$response_data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $response_data ) || ( $response_data['scan_id'] ?? '' ) !== $request_data['scan_id'] ) {
			return static::dispatch_failed( $post, $request_data, static::SCANNER_NAME . ' accepted the scan with an invalid response body.', 'dispatch_ack_invalid' );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- Operator log via E_USER_NOTICE; raw is fine.
		trigger_error( sprintf( 'Dispatched %s scan %s for %s.', static::SCANNER_NAME, $request_data['scan_id'], $post->post_name ), E_USER_NOTICE );
		return true;
	}

	/**
	 * Handle a completed or failed scan callback.
	 *
	 * @param \WP_Post $post The scanned release's post.
	 * @param array    $data The security scan callback data, validated by the route.
	 * @return true|\WP_Error True on success, or an error when the callback is invalid.
	 */
	public static function handle_callback( \WP_Post $post, array $data ): true|\WP_Error {
		// Serialize per post: callbacks read-modify-write shared per-post meta.
		if ( ! wp_cache_add( static::LOCK_KEY_PREFIX . $post->ID, 1, static::LOCK_GROUP, 5 * MINUTE_IN_SECONDS ) ) {
			return new \WP_Error( 'security_scan_locked', sprintf( 'A security scan callback for this %s is already being processed.', static::SUBJECT_TYPE ), array( 'status' => \WP_Http::CONFLICT ) );
		}

		try {
			return static::consume_callback( $post, $data );
		} finally {
			wp_cache_delete( static::LOCK_KEY_PREFIX . $post->ID, static::LOCK_GROUP );
		}
	}

	/**
	 * Consume a validated callback exactly once.
	 *
	 * Runs under the per-post lock taken by handle_callback().
	 *
	 * @param \WP_Post $post The scanned release's post.
	 * @param array    $data The validated security scan callback data.
	 * @return true|\WP_Error True on success, or an error when the callback is invalid.
	 */
	protected static function consume_callback( \WP_Post $post, array $data ): true|\WP_Error {
		$scan_id  = (string) ( $data['scan_id'] ?? '' );
		$digest   = static::callback_digest( $data );
		$consumed = static::meta_array( $post, static::CONSUMED_META_KEY );
		foreach ( $consumed as $consumed_scan_id => $consumed_record ) {
			if ( ! is_array( $consumed_record ) || ( $consumed_record['time'] ?? 0 ) < time() - WEEK_IN_SECONDS ) {
				unset( $consumed[ $consumed_scan_id ] );
			}
		}

		if ( isset( $consumed[ $scan_id ] ) ) {
			// Identical retry of a consumed callback: acknowledge without repeating effects.
			if ( hash_equals( $consumed[ $scan_id ]['digest'], $digest ) ) {
				return true;
			}

			// Only a completed verdict may supersede a consumed failure report for the same scan.
			if ( 'completed' !== $data['status'] || 'failed' !== ( $consumed[ $scan_id ]['status'] ?? '' ) ) {
				$error = new \WP_Error( 'security_scan_conflict', 'A different security scan callback was already consumed for this scan.', array( 'status' => \WP_Http::CONFLICT ) );
				static::record_invalid_callback( $post, $error, $scan_id );
				return $error;
			}
		}

		$pending = static::meta_array( $post, static::PENDING_META_KEY );

		if ( empty( $pending[ $scan_id ] ) ) {
			$error = new \WP_Error( 'unknown_' . static::ERROR_SLUG, 'Unknown security scan.', array( 'status' => \WP_Http::BAD_REQUEST ) );
			static::record_invalid_callback( $post, $error, $scan_id );
			return $error;
		}

		$pending_record = $pending[ $scan_id ];

		if ( $data['version'] !== $pending_record['version'] || $data['release_ref'] !== $pending_record['release_ref'] ) {
			$error = new \WP_Error( 'invalid_' . static::ERROR_SLUG, 'Security scan callback does not match the pending scan.', array( 'status' => \WP_Http::BAD_REQUEST ) );
			static::record_invalid_callback( $post, $error, $scan_id );
			return $error;
		}

		if ( 'completed' === $data['status'] ) {
			$record = array(
				'scan_id'         => $scan_id,
				'version'         => $pending_record['version'],
				'release_ref'     => $pending_record['release_ref'],
				'completed_at'    => $data['completed_at'] ?? time(),
				'verdict_hash'    => $data['verdict_hash'],
				'findings_count'  => $data['findings_count'],
				'severity_counts' => $data['severity_counts'],
				'max_risk_score'  => (float) $data['max_risk_score'],
				'report_url'      => $data['report_url'],
				'action'          => 'advisory',
				'findings'        => $data['findings'],
			);

			static::act_on_verdict( $post, $record );
		} else {
			static::record_last_error( $post, (string) $data['error']['kind'], (string) $data['error']['message'], $scan_id );
		}

		// Recorded after the effects, so a crashed delivery is retried, not acknowledged.
		$consumed[ $scan_id ] = array(
			'digest' => $digest,
			'status' => $data['status'],
			'time'   => time(),
		);
		update_post_meta( $post->ID, static::CONSUMED_META_KEY, $consumed );

		// A failed report keeps the pending entry for a completed verdict that may still arrive.
		if ( 'completed' === $data['status'] ) {
			// Read again: a scan dispatched while this callback ran must keep its pending entry.
			$pending = static::meta_array( $post, static::PENDING_META_KEY );
			unset( $pending[ $scan_id ] );
			update_post_meta( $post->ID, static::PENDING_META_KEY, $pending );
		}

		return true;
	}

	/**
	 * Return a canonical digest of a callback body.
	 *
	 * Keys are sorted recursively so a scanner retry that re-marshals the same
	 * data with a different key order still matches its consumed record.
	 *
	 * @param array $data The validated security scan callback data.
	 * @return string A sha256 hex digest.
	 */
	protected static function callback_digest( array $data ): string {
		static::ksort_deep( $data );
		return hash( 'sha256', (string) wp_json_encode( $data ) );
	}

	/**
	 * Recursively sort an array by key. Sequential lists are unaffected.
	 *
	 * @param array $data The array to sort, by reference.
	 */
	protected static function ksort_deep( array &$data ): void {
		ksort( $data );
		foreach ( $data as &$value ) {
			if ( is_array( $value ) ) {
				static::ksort_deep( $value );
			}
		}
		unset( $value );
	}

	/**
	 * Record a valid-secret callback that failed validation.
	 *
	 * @param \WP_Post  $post    The scanned release's post.
	 * @param \WP_Error $error   The validation error.
	 * @param string    $scan_id Optional scan ID.
	 */
	public static function record_invalid_callback( \WP_Post $post, \WP_Error $error, string $scan_id = '' ): void {
		static::record_last_error( $post, $error->get_error_code(), $error->get_error_message(), $scan_id );
	}

	/**
	 * Record and report a failed dispatch.
	 *
	 * @param \WP_Post $post         The scanned release's post.
	 * @param array    $request_data The scan request data.
	 * @param string   $message      The failure message.
	 * @param string   $kind         The failure kind.
	 * @return false Always false.
	 */
	protected static function dispatch_failed( \WP_Post $post, array $request_data, string $message, string $kind ): false {
		$scan_id = sanitize_text_field( $request_data['scan_id'] );

		static::record_last_error( $post, $kind, $message, $scan_id );

		$pending = static::meta_array( $post, static::PENDING_META_KEY );
		unset( $pending[ $scan_id ] );
		update_post_meta( $post->ID, static::PENDING_META_KEY, $pending );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- Operator log via E_USER_NOTICE; raw is fine.
		trigger_error( sprintf( 'Failed to dispatch %s scan for %s: %s', static::SCANNER_NAME, $post->post_name, $message ), E_USER_NOTICE );
		return false;
	}

	/**
	 * Notify Slack about a scan with findings.
	 *
	 * @param \WP_Post $post   The scanned release's post.
	 * @param array    $record The completed scan record.
	 */
	protected static function notify_slack( \WP_Post $post, array $record ): void {
		if ( empty( $record['verdict_hash'] ) ) {
			return;
		}

		$already_notified = static::meta_array( $post, static::NOTIFIED_META_KEY );
		foreach ( $already_notified as $hash => $time ) {
			if ( $time < time() - MONTH_IN_SECONDS ) {
				unset( $already_notified[ $hash ] );
			}
		}

		// Release blocks always alert; only advisory results deduplicate.
		if ( 'advisory' === $record['action'] && isset( $already_notified[ $record['verdict_hash'] ] ) ) {
			update_post_meta( $post->ID, static::NOTIFIED_META_KEY, $already_notified );
			return;
		}

		$already_notified[ $record['verdict_hash'] ] = time();
		update_post_meta( $post->ID, static::NOTIFIED_META_KEY, $already_notified );

		$channels = static::alert_channels( $record );
		if ( ! $channels || ! function_exists( 'slack_dm' ) ) {
			return;
		}

		$active_installs = (int) get_post_meta( $post->ID, static::ACTIVE_INSTALLS_META_KEY, true );
		$install_text    = sprintf( '%s+ active installs', number_format_i18n( $active_installs ) );
		if ( $active_installs >= 10000 ) {
			$install_text = "*{$install_text}*";
		}

		$title = static::slack_title( $post );

		$findings_count = (int) $record['findings_count'];
		$top_findings   = static::top_findings( $record['findings'], 5 );

		$meta_links = static::slack_links( $post );
		if ( $record['release_ref'] !== $record['version'] ) {
			// Escaping &, <, and > neutralizes Slack control sequences like <!channel> in untrusted strings.
			$meta_links .= ' · ' . htmlspecialchars( $record['release_ref'], ENT_NOQUOTES );
		}

		$summary_text = sprintf( '%s · %s', 1 === $findings_count ? '*1 finding*' : "*{$findings_count} findings*", $install_text );
		if ( isset( $record['max_risk_score'] ) ) {
			$summary_text .= sprintf( ' · max risk %s', number_format( (float) $record['max_risk_score'], 1 ) );
		}

		$summary = array(
			'type' => 'section',
			'text' => array(
				'type' => 'mrkdwn',
				'text' => $summary_text,
			),
		);

		$report_url = esc_url_raw( $record['report_url'] ?? '' );
		if ( $report_url ) {
			$summary['accessory'] = array(
				'type'  => 'button',
				'text'  => array(
					'type' => 'plain_text',
					'text' => 'View report',
				),
				'url'   => $report_url,
				'style' => 'primary',
			);
		}

		$blocks = array(
			array(
				'type' => 'header',
				'text' => array(
					'type' => 'plain_text',
					'text' => static::excerpt( trim( $title . ' ' . $record['version'] ), 150 ),
				),
			),
		);

		if ( 'blocked' === $record['action'] ) {
			$blocks[] = array(
				'type' => 'section',
				'text' => array(
					'type' => 'mrkdwn',
					'text' => ':rotating_light: *Automatically blocked from release.*',
				),
			);
		}

		$blocks[] = $summary;
		$blocks[] = array(
			'type'     => 'context',
			'elements' => array(
				array(
					'type' => 'mrkdwn',
					'text' => $meta_links,
				),
			),
		);

		$attachments = array();
		foreach ( $top_findings as $finding ) {
			$risk_score = (float) ( $finding['risk_score'] ?? 0 );

			$attachment = array(
				'color'  => static::risk_color( $risk_score ),
				'blocks' => array(
					array(
						'type' => 'section',
						'text' => array(
							'type' => 'mrkdwn',
							'text' => sprintf(
								'*%s* — %s',
								number_format( $risk_score, 1 ),
								htmlspecialchars( static::excerpt( $finding['title'] ?? '', 150 ), ENT_NOQUOTES )
							),
						),
					),
				),
			);

			if ( ! empty( $finding['file_path'] ) ) {
				$attachment['blocks'][] = array(
					'type'     => 'context',
					'elements' => array(
						array(
							'type' => 'mrkdwn',
							'text' => 'File: ' . static::file_link( $post, $record['release_ref'], (string) $finding['file_path'], (int) ( $finding['line'] ?? 0 ) ),
						),
					),
				);
			}

			$attachments[] = $attachment;
		}

		if ( 'blocked' === $record['action'] ) {
			$fallback = sprintf(
				'Security scan automatically blocked %s %s from release',
				htmlspecialchars( $title, ENT_NOQUOTES ),
				htmlspecialchars( $record['version'], ENT_NOQUOTES )
			);
		} else {
			$fallback = sprintf(
				'Security scan found %s in %s %s',
				1 === $findings_count ? '1 finding' : "{$findings_count} findings",
				htmlspecialchars( $title, ENT_NOQUOTES ),
				htmlspecialchars( $record['version'], ENT_NOQUOTES )
			);
		}
		if ( isset( $record['max_risk_score'] ) ) {
			$fallback .= sprintf( ' (max risk %s)', number_format( (float) $record['max_risk_score'], 1 ) );
		}

		$payload = array(
			'text'        => $fallback,
			'username'    => static::SCANNER_NAME,
			'blocks'      => $blocks,
			'attachments' => $attachments,
		);

		foreach ( $channels as $channel ) {
			slack_dm( $payload, $channel, true );
		}
	}

	/**
	 * Return the attachment bar color for a risk score.
	 *
	 * @param float $risk_score The finding's risk score, 0-10.
	 * @return string A hex color.
	 */
	protected static function risk_color( float $risk_score ): string {
		if ( $risk_score >= 9 ) {
			return '#D0342C';
		}

		if ( $risk_score >= 6 ) {
			return '#E8912D';
		}

		if ( $risk_score >= 4 ) {
			return '#ECB22E';
		}

		return '#808080';
	}

	/**
	 * Return the highest-risk findings first, bounded for display.
	 *
	 * @param array $findings The scan findings.
	 * @param int   $limit    Maximum number of findings to return.
	 * @return array The highest-risk findings.
	 */
	protected static function top_findings( array $findings, int $limit ): array {
		usort(
			$findings,
			static function ( array $a, array $b ): int {
				return $b['risk_score'] <=> $a['risk_score'];
			}
		);

		return array_slice( $findings, 0, $limit );
	}

	/**
	 * Collapse untrusted text onto a single bounded line.
	 *
	 * @param mixed $text   The text to excerpt.
	 * @param int   $length Maximum length in characters.
	 * @return string The excerpted text.
	 */
	protected static function excerpt( mixed $text, int $length ): string {
		return mb_strimwidth( (string) preg_replace( '/\s+/u', ' ', trim( (string) $text ) ), 0, $length, '…' );
	}

	/**
	 * Return a post meta value that holds an array, or an empty array when it is not set.
	 *
	 * @param \WP_Post $post The scanned release's post.
	 * @param string   $key  The post meta key.
	 * @return array
	 */
	protected static function meta_array( \WP_Post $post, string $key ): array {
		$value = get_post_meta( $post->ID, $key, true );

		return is_array( $value ) ? $value : array();
	}

	/**
	 * Store the last scan integration error on the post.
	 *
	 * @param \WP_Post $post    The scanned release's post.
	 * @param string   $kind    The error kind.
	 * @param string   $message The error message.
	 * @param string   $scan_id Optional scan ID.
	 */
	protected static function record_last_error( \WP_Post $post, string $kind, string $message, string $scan_id = '' ): void {
		update_post_meta(
			$post->ID,
			static::LAST_ERROR_META_KEY,
			array(
				'kind'        => sanitize_key( $kind ),
				'message'     => sanitize_text_field( $message ),
				'scan_id'     => sanitize_text_field( $scan_id ),
				'recorded_at' => time(),
			)
		);
	}

	/**
	 * Return the REST args that describe a callback body, per the integration contract.
	 *
	 * The schema is strict only about what a directory acts on: the REST
	 * server rejects violations before the callback runs, so anything
	 * stricter — length caps, unknown-field rejection, display-only enums —
	 * would void whole deliveries when the scanner evolves.
	 *
	 * @return array The args, for register_rest_route().
	 */
	public static function callback_args(): array {
		return array(
			'status'          => array(
				'type'              => 'string',
				'enum'              => array( 'completed', 'failed' ),
				'required'          => true,
				'validate_callback' => array( static::class, 'validate_callback_status' ),
			),
			'scan_id'         => array(
				'type'      => 'string',
				'required'  => true,
				'minLength' => 1,
			),
			'subject_type'    => array(
				'type'     => 'string',
				'enum'     => array( static::SUBJECT_TYPE ),
				'required' => true,
			),
			'slug'            => array(
				'type'      => 'string',
				'required'  => true,
				'minLength' => 1,
			),
			'version'         => array(
				'type'      => 'string',
				'required'  => true,
				'minLength' => 1,
			),
			'release_ref'     => array(
				'type'      => 'string',
				'required'  => true,
				'minLength' => 1,
			),
			'completed_at'    => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'verdict_hash'    => array(
				'type'      => 'string',
				'minLength' => 1,
			),
			'findings_count'  => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'max_risk_score'  => array(
				'type' => 'number',
			),
			'findings'        => array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					// Only the score is acted on; descriptive fields are read defensively.
					'required'   => array( 'risk_score' ),
					'properties' => array(
						'id'            => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'ref'           => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'title'         => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'severity'      => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'file_path'     => array(
							'type'      => 'string',
							'minLength' => 1,
						),
						'line'          => array(
							'type' => 'integer',
						),
						'code_snippet'  => array(
							'type' => 'string',
						),
						'explanation'   => array(
							'type' => 'string',
						),
						'risk_score'    => array(
							'type' => 'number',
						),
						'investigation' => array(
							'type'       => 'object',
							'properties' => array(
								'status'  => array(
									'type'      => 'string',
									'minLength' => 1,
								),
								'result'  => array(
									'type'      => 'string',
									'minLength' => 1,
								),
								'summary' => array(
									'type'      => 'string',
									'minLength' => 1,
								),
							),
						),
					),
				),
			),
			'severity_counts' => array(
				'type'                 => 'object',
				'additionalProperties' => array(
					'type'    => 'integer',
					'minimum' => 0,
				),
			),
			'scanner_version' => array(
				'type' => 'string',
			),
			'report_url'      => array(
				'type'      => 'string',
				'format'    => 'uri',
				'minLength' => 1,
			),
			'error'           => array(
				'type'       => 'object',
				'required'   => array( 'kind', 'message' ),
				'properties' => array(
					'kind'    => array(
						'type'      => 'string',
						'minLength' => 1,
					),
					'message' => array(
						'type'      => 'string',
						'minLength' => 1,
					),
				),
			),
		);
	}

	/**
	 * Validate that a callback body carries the fields its status implies.
	 *
	 * The contract has two halves — a completed scan reports a verdict, a
	 * failed one reports an error — and `required` cannot express either,
	 * being unconditional. Enforcing it here keeps the whole body schema in
	 * the route, so the callback runs only on a payload it can read directly.
	 *
	 * @param mixed            $value   The status value.
	 * @param \WP_REST_Request $request The request.
	 * @param string           $param   The parameter name.
	 * @return true|\WP_Error True when the body matches its status.
	 */
	public static function validate_callback_status( mixed $value, \WP_REST_Request $request, string $param ): true|\WP_Error {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$required = 'completed' === $value
			? array( 'verdict_hash', 'findings_count', 'severity_counts', 'max_risk_score', 'findings', 'report_url' )
			: array( 'error' );

		foreach ( $required as $field ) {
			if ( null === $request->get_param( $field ) ) {
				return new \WP_Error(
					'rest_missing_callback_param',
					/* translators: 1: Field name, 2: Callback status. */
					sprintf( __( '%1$s is required for a %2$s security scan callback.', 'wporg' ), $field, $value ),
					array( 'status' => \WP_Http::BAD_REQUEST )
				);
			}
		}

		return true;
	}
}
