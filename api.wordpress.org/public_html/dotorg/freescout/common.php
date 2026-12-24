<?php
/**
 * Shared helpers for the FreeScout helpdesk endpoints.
 *
 * Requests come from the freescout.wordpress.net modules; see WPOrgSidebar and WPOrgWebhooks for the payloads.
 *
 * @package WordPressdotorg\API\FreeScout
 */

declare( strict_types = 1 );

namespace WordPressdotorg\API\FreeScout;

/**
 * Loads WordPress for the given host.
 *
 * @param string $wp_init_host Site to load, e.g. https://wordpress.org/plugins/.
 * @return void
 */
function load_wordpress( string $wp_init_host = '' ): void {
	if ( ! $wp_init_host ) {
		$wp_init_host = 'https://api.wordpress.org/';
	}

	$base_dir = dirname( __DIR__, 2 );
	require $base_dir . '/wp-init.php';
}

// Always load WordPress, if WordPress is not loaded.
if ( ! defined( 'ABSPATH' ) ) {
	load_wordpress( $wp_init_host ?? '' );
}

/**
 * How long a request stays valid after it was sent, in seconds.
 *
 * @var int
 */
const MAX_REQUEST_AGE = 300; // 5 minutes.

/**
 * How far ahead of this server's clock FreeScout's may be, in seconds.
 *
 * @var int
 */
const MAX_CLOCK_SKEW = 10;

/**
 * Retrieves the incoming payload, and verifies FreeScout signed it for this endpoint.
 *
 * Ends the request with a 403 if it isn't a POST, or verify_request() refuses it.
 *
 * @param string $endpoint File name of the endpoint, e.g. profile.php.
 * @return object
 */
function get_request( string $endpoint ): object {
	static $request = null;

	if ( null !== $request ) {
		return $request;
	}

	$method    = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) );
	$body      = (string) file_get_contents( 'php://input' );
	$signature = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FREESCOUT_SIGNATURE'] ?? '' ) );
	$payload   = 'POST' === $method ? verify_request( $body, $signature, $endpoint ) : null;

	if ( ! $payload ) {
		status_header( 403 );
		exit;
	}

	$request = $payload;

	return $request;
}

/**
 * Decodes a request body, if FreeScout signed it for this endpoint, recently, and it wasn't used before.
 *
 * @param string $body      Raw request body.
 * @param string $signature Hex-encoded HMAC-SHA256 of the body.
 * @param string $endpoint  File name of the endpoint, e.g. profile.php.
 * @return object|null The payload, or null if it's refused.
 */
function verify_request( string $body, string $signature, string $endpoint ): ?object {
	$payload = json_decode( $body );

	if ( ! is_object( $payload ) || ! is_valid_signature( $body, $signature ) || ! is_fresh( $payload ) ) {
		return null;
	}

	// Signed with the body, so it can't be sent to another endpoint.
	if ( ( $payload->endpoint ?? '' ) !== $endpoint ) {
		return null;
	}

	// Last, so only signed requests reach the cache.
	if ( ! is_unused_nonce( (string) ( $payload->nonce ?? '' ) ) ) {
		return null;
	}

	return $payload;
}

/**
 * Whether a signature matches the request body.
 *
 * @param string $body      Raw request body.
 * @param string $signature Hex-encoded HMAC-SHA256 of the body.
 * @return bool
 */
function is_valid_signature( string $body, string $signature ): bool {
	if ( ! defined( 'FREESCOUT_SECRET' ) || ! FREESCOUT_SECRET ) {
		return false;
	}

	return hash_equals( hash_hmac( 'sha256', $body, FREESCOUT_SECRET ), $signature );
}

/**
 * Whether a payload was sent recently.
 *
 * @param object $payload Decoded request payload.
 * @return bool
 */
function is_fresh( object $payload ): bool {
	$age = time() - (int) ( $payload->sent_at ?? 0 );

	// Any further ahead would outlive its nonce.
	return $age >= -MAX_CLOCK_SKEW && $age <= MAX_REQUEST_AGE;
}

/**
 * Whether a request's nonce is well-formed and wasn't seen before; records it.
 *
 * Without a persistent object cache, or while it's down, every nonce looks unused, and only the age check remains.
 *
 * @param string $nonce Hex-encoded random nonce.
 * @return bool
 */
function is_unused_nonce( string $nonce ): bool {
	if ( ! preg_match( '/^[0-9a-f]{32}$/', $nonce ) ) {
		return false;
	}

	// Global, as endpoints load different sites.
	wp_cache_add_global_groups( array( 'freescout-nonces' ) );

	// As long as a request with it could be fresh.
	if ( wp_cache_add( $nonce, 1, 'freescout-nonces', MAX_REQUEST_AGE + MAX_CLOCK_SKEW ) ) {
		return true;
	}

	// add() also fails while the cache is down; only a stored nonce counts as used.
	wp_cache_get( $nonce, 'freescout-nonces', false, $found );

	return ! $found;
}

/**
 * Sends a sidebar panel to FreeScout and ends the request.
 *
 * Content, not markup: WPOrgSidebar's sidebar.js builds the panel from these blocks.
 *
 * @param array $blocks Panel blocks.
 * @param array $extra  Other data for WPOrgSidebar, e.g. the sender's avatar.
 * @return never
 */
function send_panel( array $blocks, array $extra = array() ): never {
	header( 'Content-Type: application/json; charset=utf-8' );
	echo wp_json_encode( array_merge( $extra, array( 'blocks' => array_values( $blocks ) ) ) );
	exit;
}

/**
 * A plugin's or theme's security scans; %1$s is plugin or theme, and %2$s its slug.
 *
 * @var string
 */
const SCANS_URL = 'https://gandalf.wordpress.org/admin/subjects/%1$s/%2$s?tab=runs';

/**
 * Whether a plugin has been released: its code is in SVN, so it can be checked out and scanned.
 *
 * An approved plugin isn't in SVN until its author commits it.
 *
 * @param \WP_Post $post Plugin.
 * @return bool
 */
function is_plugin_released( \WP_Post $post ): bool {
	return ! in_array( $post->post_status, array( 'new', 'pending', 'approved', 'rejected' ), true );
}

/**
 * The ZIP of a plugin: the latest uploaded for review until it's released, and the latest release otherwise.
 *
 * A plugin in review, or approved but not yet committed to SVN, hasn't been released, so its uploads are only for
 * reviewers; for them, the URL carries the plugin's review info, which the review tools read. Rejected plugins have
 * none.
 *
 * @param \WP_Post $post   Plugin.
 * @param bool     $review Whether it's for a reviewer.
 * @return string Empty if there's no ZIP to download.
 */
function get_plugin_download_url( \WP_Post $post, bool $review ): string {
	if ( 'rejected' === $post->post_status ) {
		return '';
	}

	$url = "https://downloads.wordpress.org/plugin/{$post->post_name}.latest-stable.zip";

	if ( in_array( $post->post_status, array( 'new', 'pending', 'approved' ), true ) ) {
		$attachments = $review ? get_posts(
			array(
				'post_parent'    => $post->ID,
				'post_type'      => 'attachment',
				'orderby'        => 'post_date',
				'order'          => 'DESC',
				'posts_per_page' => 1,
			)
		) : array();
		$url         = $attachments ? (string) wp_get_attachment_url( $attachments[0]->ID ) : '';
	}

	if ( $url && $review && class_exists( '\WordPressdotorg\Plugin_Directory\API\Routes\Plugin_Review' ) ) {
		$url = \WordPressdotorg\Plugin_Directory\API\Routes\Plugin_Review::append_plugin_review_info_url( $url, $post );
	}

	return $url;
}

/**
 * Who's reviewing a plugin: only a review in progress has someone on it, as the assignment stays after it's done.
 *
 * @param \WP_Post $post Plugin.
 * @return string Their name, empty if no one is.
 */
function get_assigned_reviewer( \WP_Post $post ): string {
	if ( ! $post->assigned_reviewer || ! in_array( $post->post_status, array( 'new', 'pending' ), true ) ) {
		return '';
	}

	$reviewer = get_user_by( 'id', (int) $post->assigned_reviewer );
	if ( ! $reviewer ) {
		return '';
	}

	return $reviewer->display_name ? $reviewer->display_name : $reviewer->user_login;
}

/**
 * A status badge; WPOrgSidebar's stylesheet colors it by tone.
 *
 * @param string $label Badge text.
 * @param string $tone  One of success, warning, error, or neutral.
 * @return array
 */
function badge( string $label, string $tone = 'neutral' ): array {
	return array(
		'label' => $label,
		'tone'  => $tone,
	);
}

/**
 * A link in a panel.
 *
 * @param string $text Link text.
 * @param string $url  URL.
 * @return array
 */
function panel_link( string $text, string $url ): array {
	return array(
		'text' => $text,
		'url'  => $url,
	);
}

/**
 * Gets the time between two timestamps as a number and a unit letter, e.g. 3d, for the narrow sidebar.
 *
 * Rounded in the largest unit that fits, like human_time_diff(), or up to the next one when it rounds to a whole one.
 *
 * @param int $from Unix timestamp.
 * @param int $to   Unix timestamp.
 * @return string
 */
function short_time_diff( int $from, int $to ): string {
	$diff  = abs( $to - $from );
	$units = array(
		'y'  => YEAR_IN_SECONDS,
		'mo' => MONTH_IN_SECONDS,
		'w'  => WEEK_IN_SECONDS,
		'd'  => DAY_IN_SECONDS,
		'h'  => HOUR_IN_SECONDS,
		'm'  => MINUTE_IN_SECONDS,
	);

	$larger = null;
	foreach ( $units as $unit => $seconds ) {
		if ( $diff >= $seconds ) {
			$count = (int) round( $diff / $seconds );
			if ( $larger && $count >= round( $units[ $larger ] / $seconds ) ) {
				return '1' . $larger;
			}

			return $count . $unit;
		}

		$larger = $unit;
	}

	return max( 1, $diff ) . 's';
}

/**
 * Icons of the reasons plugins are closed or disabled for, by reason; the plugin directory names them.
 *
 * @var string[]
 */
const CLOSE_REASON_ICONS = array(
	'security-issue'                => '🛡️',
	'author-request'                => '👤',
	'guideline-violation'           => '📜',
	'licensing-trademark-violation' => '™️',
	'merged-into-core'              => '🧩',
	'unused'                        => '💤',
);

/**
 * Icons, text, and tones of the statuses of plugins and themes in the sidebar, by status; published ones have no status line.
 *
 * Tones follow the author card on the plugin edit screen.
 *
 * @var array[]
 */
const ITEM_STATUSES = array(
	// Plugins.
	'new'       => array( '⏳', 'Pending initial review', 'requested' ),
	'pending'   => array( '🔍', 'In review', 'requested' ),
	'approved'  => array( '✅', 'Approved', 'approved' ),
	'closed'    => array( '🔒', 'Closed', 'closed' ),
	'disabled'  => array( '🔒', 'Disabled', 'closed' ),
	'rejected'  => array( '🚫', 'Rejected', 'rejected' ),

	// Themes.
	'draft'     => array( '⏳', 'In review or rejected', 'requested' ),
	'suspend'   => array( '⛔', 'Suspended', 'closed' ),
	'suspended' => array( '⛔', 'Suspended', 'closed' ),
	'delist'    => array( '', 'Delisted', 'inactive' ),
	'delisted'  => array( '', 'Delisted', 'inactive' ),
);

/**
 * Gets a reason a plugin was closed, disabled, or rejected for, in the plugin directory's words.
 *
 * @param string $reasons_method The plugin directory's method that lists them: get_close_reasons or get_rejection_reasons.
 * @param string $reason         Reason, e.g. security-issue.
 * @return string
 */
function get_plugin_reason( string $reasons_method, string $reason ): string {
	$template = '\WordPressdotorg\Plugin_Directory\Template';
	$reasons  = class_exists( $template ) ? $template::$reasons_method() : array();

	return $reasons[ $reason ] ?? ucfirst( str_replace( '-', ' ', $reason ) );
}

/**
 * Gets the status of a plugin or theme in words.
 *
 * @param string $post_status  Post status.
 * @param string $close_reason Why a plugin was closed or disabled, e.g. security-issue.
 * @return string
 */
function get_item_status_label( string $post_status, string $close_reason = '' ): string {
	if ( ! isset( ITEM_STATUSES[ $post_status ] ) ) {
		return 'publish' === $post_status ? 'Published' : ucfirst( $post_status );
	}

	$label = ITEM_STATUSES[ $post_status ][1];
	if ( $close_reason && in_array( $post_status, array( 'closed', 'disabled' ), true ) ) {
		$label .= ': ' . get_plugin_reason( 'get_close_reasons', $close_reason );
	}

	return $label;
}

/**
 * Gets the status line of a plugin or theme in the sidebar, which published ones don't have.
 *
 * Reasons and reviewers are the plugins team's, so only reviews pass them.
 *
 * @param string $post_status  Post status.
 * @param string $reviewer     Reviewer assigned to a plugin in review, see get_assigned_reviewer().
 * @param string $close_reason Why a plugin was closed or disabled, e.g. security-issue.
 * @param string $rejection    Why a plugin was rejected, in words.
 * @param int    $last_updated When the item was last updated, as a timestamp.
 * @return array The item's tone, and its status: icon, text, and tooltip. Only a tone if published.
 */
function get_item_status( string $post_status, string $reviewer = '', string $close_reason = '', string $rejection = '', int $last_updated = 0 ): array {
	if ( 'publish' === $post_status ) {
		return array(
			// Gray after two years without an update, like the author card.
			'tone' => ( $last_updated && $last_updated < time() - 2 * YEAR_IN_SECONDS ) ? 'inactive' : 'open',
		);
	}

	if ( ! isset( ITEM_STATUSES[ $post_status ] ) ) {
		return array();
	}

	list( $icon, , $tone ) = ITEM_STATUSES[ $post_status ];
	if ( in_array( $post_status, array( 'closed', 'disabled' ), true ) ) {
		$icon = CLOSE_REASON_ICONS[ $close_reason ] ?? $icon;
	}

	$text = get_item_status_label( $post_status, $close_reason );
	if ( $reviewer ) {
		$text .= ' · Assigned to ' . $reviewer;
	}

	return array(
		'tone'   => $tone,
		// Without an icon or tooltip where there's none.
		'status' => array_filter(
			array(
				'icon'    => $icon,
				'text'    => $text,
				'tooltip' => 'rejected' === $post_status ? $rejection : '',
			)
		),
	);
}

/**
 * Determines the mailbox slug, e.g. "Plugins" => plugins.
 *
 * @param object $request Request payload.
 * @return string
 */
function get_mailbox_slug( object $request ): string {
	return sanitize_title( (string) ( $request->mailbox->name ?? '' ) );
}

/**
 * Gets the plain text of a thread body.
 *
 * @param string $body Thread body HTML.
 * @return string
 */
function get_thread_text( string $body ): string {
	return wp_strip_all_tags( str_replace( '<br>', "\n", $body ) );
}

/**
 * Gets the email address of the WordPress.org user a conversation is about.
 *
 * Usually that's the sender, but bounces and Slack notifications are about someone else. Who that is comes from what
 * the sender wrote, so it's only used once an agent asks for it, with `related` in the payload.
 *
 * @param object $request Request payload.
 * @return string The user's email address, or the sender's if no user was found.
 */
function get_user_email_for_email( object $request ): string {
	$user = ! empty( $request->related ) ? get_related_user( $request ) : false;
	if ( ! $user ) {
		$user = get_sender_user( $request );
	}

	return $user ? $user->user_email : (string) ( $request->sender->email ?? '' );
}

/**
 * Gets the sender's WordPress.org user, by any of their addresses.
 *
 * @param object $request Request payload.
 * @return \WP_User|false
 */
function get_sender_user( object $request ): \WP_User|false {
	$sender = $request->sender ?? null;
	$email  = (string) ( $sender->email ?? '' );
	$user   = $email ? get_user_by( 'email', $email ) : false;

	if ( ! $user && ! empty( $sender->emails ) ) {
		$user = get_user_from_emails( array_map( 'strval', (array) $sender->emails ) );
	}

	return $user;
}

/**
 * Gets the WordPress.org user a bounce or Slack notification is about, if that's someone other than the sender.
 *
 * Goes by the sender's address, the subject, and the body, which the sender writes: it can name anyone.
 *
 * @param object $request Request payload.
 * @return \WP_User|false
 */
function get_related_user( object $request ): \WP_User|false {
	$subject = (string) ( $request->conversation->subject ?? '' );
	$email   = (string) ( $request->sender->email ?? '' );
	$sender  = get_sender_user( $request );
	$user    = false;

	// A Slack notification about a member.
	if (
		false !== stripos( $email, 'slack' ) &&
		preg_match( '/(\S+)@chat.wordpress.org/i', $subject, $m )
	) {
		$user = get_user_by( 'slug', $m[1] );
	} elseif (
		// @wordpress.org "users" send notifications, which may bounce.
		( ! $sender || str_ends_with( $sender->user_email, '@wordpress.org' ) ) &&
		$email &&
		is_bounce( $request )
	) {
		$user = get_user_from_bounce( $request );
	}

	// Neither someone at WordPress.org, nor the sender after all.
	if ( ! $user || str_ends_with( $user->user_email, '@wordpress.org' ) || ( $sender && $sender->ID === $user->ID ) ) {
		return false;
	}

	return $user;
}

/**
 * Whether a conversation looks like a bounce notification.
 *
 * @param object $request Request payload.
 * @return bool
 */
function is_bounce( object $request ): bool {
	$sender  = $request->sender ?? null;
	$from    = strtolower( implode( ' ', array_filter( array( $sender->email ?? '', $sender->first_name ?? '', $sender->last_name ?? '' ) ) ) );
	$subject = strtolower( (string) ( $request->conversation->subject ?? '' ) );

	foreach ( array( 'mail delivery', 'postmaster', 'mailer-daemon', 'noreply' ) as $needle ) {
		if ( str_contains( $from, $needle ) ) {
			return true;
		}
	}

	$subjects = array(
		'undeliverable',
		'undelivered mail',
		'returned mail',
		'returned to sender',
		'delivery status',
		'delivery report',
		'mail delivery failed',
		'mail delivery failure',
	);
	foreach ( $subjects as $needle ) {
		if ( str_contains( $subject, $needle ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Finds the WordPress.org user an email bounced for.
 *
 * @param object $request Request payload.
 * @return \WP_User|false
 */
function get_user_from_bounce( object $request ): \WP_User|false {
	$attachments = array();

	foreach ( $request->threads ?? array() as $thread ) {
		if ( 'customer' !== ( $thread->type ?? '' ) ) {
			continue;
		}

		// Extract emails from the mailer-daemon.
		$user = get_user_from_emails( extract_emails_from_text( get_thread_text( (string) ( $thread->body ?? '' ) ) ) );
		if ( $user ) {
			return $user;
		}

		// The address in the body may be a final forwarding destination; the attached original has the real one.
		foreach ( $thread->attachments ?? array() as $attachment ) {
			$mime_type = (string) ( $attachment->mime_type ?? '' );

			if (
				isset( $attachment->content ) &&
				(int) ( $attachment->size ?? 0 ) <= 100 * KB_IN_BYTES &&
				(
					str_contains( $mime_type, 'message' ) ||
					str_contains( $mime_type, 'text' ) ||
					str_contains( $mime_type, 'rfc' )
				)
			) {
				$attachments[] = (string) $attachment->content;
			}
		}
	}

	foreach ( $attachments as $content ) {
		$user = get_user_from_emails( extract_emails_from_text( $content ) );
		if ( $user ) {
			return $user;
		}
	}

	return false;
}

/**
 * Extracts email-like strings from a string.
 *
 * @param string $text The text to look in.
 * @return array
 */
function extract_emails_from_text( string $text ): array {
	// Extract `To:`, `X-Orig-To:`, and fallback to all emails.
	$emails = array();
	if ( preg_match_all( '!^(x-orig-to:|to:|(Final|Original)-Recipient:(\s*rfc\d+;)?)\s*(?P<email>.+@.+)$!im', $text, $m ) ) {
		$emails = $m['email'];
	} elseif (
		// Ugly regex for emails, but it's good for mailer-daemon emails.
		preg_match_all( '![^\s;"]+@[^\s;&"]+\.[^\s;&"]+[a-z]!', $text, $m )
	) {
		$emails = $m[0];
	}

	$emails = array_map(
		static function ( string $email ): string {
			$email = str_replace( array( '&lt;', '&gt;' ), array( '<', '>' ), $email );

			// Headers can carry a name: `John Doe <john@example.org>`.
			if ( preg_match( '!<(?P<address>[^<>\s]+@[^<>\s]+)>!', $email, $m ) ) {
				return $m['address'];
			}

			return trim( $email, '<> ' );
		},
		$emails
	);

	// Remove any internal emails.
	return array_values(
		array_filter(
			array_unique( $emails ),
			static function ( string $email ): bool {
				return ! str_ends_with( $email, '@wordpress.org' );
			}
		)
	);
}

/**
 * Given a list of emails, finds the first user that matches.
 *
 * @param array $emails The list of emails to check.
 * @return \WP_User|false
 */
function get_user_from_emails( array $emails ): \WP_User|false {
	foreach ( $emails as $maybe_email ) {
		$user = get_user_by( 'email', $maybe_email );
		if ( $user ) {
			return $user;
		}

		// If the email is a plus address, try without. This is common with auto-responders it seems.
		$stripped = strip_plus_address( $maybe_email );
		if ( $stripped !== $maybe_email ) {
			$user = get_user_by( 'email', $stripped );
			if ( $user ) {
				return $user;
			}
		}
	}

	return false;
}

/**
 * Removes the sub-address from a plus address, e.g. `jane+wporg@example.org` => `jane@example.org`.
 *
 * @param string $email Email address.
 * @return string The address without its sub-address, or unchanged if it has none.
 */
function strip_plus_address( string $email ): string {
	return (string) preg_replace( '!^([^+@]+)[+][^@]*@(.+)$!', '$1@$2', $email );
}

/**
 * Gets the possible plugins or themes a conversation is about.
 *
 * @param object $request Request payload.
 * @return array Slugs, keyed by 'plugins' and 'themes'; types without slugs are omitted.
 */
function get_plugin_or_theme_from_email( object $request ): array {
	$subject = (string) ( $request->conversation->subject ?? '' );

	$possible = array(
		'themes'  => array(),
		'plugins' => array(),
	);

	// Reported themes, shortcut, assume the slug is the title.. since it always is..
	if ( str_starts_with( $subject, 'Reported Theme:' ) ) {
		$possible['themes'][] = sanitize_title_with_dashes( trim( explode( ':', $subject )[1] ) );
	}

	/*
	 * Plugin reviews, match the format of either:
	 *
	 * "[WordPress Plugin Directory] {Type Of Email}: {Plugin Title}"
	 * "[WordPress Plugin Directory] {Type Of Email} - {Plugin Title}"
	 * "[Translated WordPress Plugin Directory] {Translated Type} - {Plugin Title}
	 *
	 * Because of translations, we can't be sure of the exact wording, so we'll just hope that it matches the general format.
	 * NOTE: \p{Pd} is Regex for a dash-like character, which includes hyphens and ndashes.
	 */
	if (
		(
			'plugins' === get_mailbox_slug( $request ) &&
			(
				preg_match( '!\[[^]]+\][^:]+: (?P<title>.+)$!i', $subject, $m ) ||
				preg_match( '!\[[^]]+\].+? \p{Pd} (?P<title>.+)$!iu', $subject, $m )
			)
		) || (
			// Same as above, but in non-plugins mailboxes using the English strings only.
			preg_match( '!\[WordPress Plugin Directory\][^:]+: (?P<title>.+)$!i', $subject, $m ) ||
			preg_match( '!\[WordPress Plugin Directory\].+? \p{Pd} (?P<title>.+)$!iu', $subject, $m )
		)
	) {
		$possible['plugins'] = array_merge( $possible['plugins'], get_plugin_slugs_by_title( trim( $m['title'] ) ) );
	}

	$regexes = array(
		'!/([^/]+\.)?wordpress.org/(?<type>plugins|themes)/(?P<slug>[a-z0-9-]+)/?!im',
		'!(?P<type>Plugin|Theme):\s*(?P<slug>[a-z0-9-]+)$!im',
		'!(?P<type>plugins|themes)\.(trac|svn)\.wordpress\.org/(browser/)?(?P<slug>[a-z0-9-]+)!im',
	);

	foreach ( $request->threads ?? array() as $thread ) {
		$body = (string) ( $thread->body ?? '' );
		if ( ! $body ) {
			continue;
		}

		$email_text = get_thread_text( $body );

		foreach ( $regexes as $regex ) {
			if (
				// Check the email text only.
				! preg_match_all( $regex, $email_text, $m ) &&
				// ..and the full email body, which may be HTML.
				! preg_match_all( $regex, $body, $m )
			) {
				continue;
			}

			foreach ( $m[0] as $i => $match ) {
				// Sometimes it picks up the references to devhub or make in threads we don't want.
				if ( str_contains( $match, 'developer.wordpress.org' ) || str_contains( $match, 'make.wordpress.org' ) ) {
					continue;
				}

				$type = strtolower( $m['type'][ $i ] );
				if ( ! str_ends_with( $type, 's' ) ) {
					$type .= 's';
				}

				$possible[ $type ][] = strtolower( $m['slug'][ $i ] );
			}
		}

		// If we have an edit url.. fetch that too. This is usually in a note from a reviewer.
		if ( preg_match( '!WordPress\.org/(?P<type>(plugins|themes))/wp-admin/post.php\?post=(?P<id>\d+)!i', $email_text . $body, $m ) ) {
			$type = strtolower( $m['type'] );
			switch_to_blog( 'plugins' === $type ? WPORG_PLUGIN_DIRECTORY_BLOGID : WPORG_THEME_DIRECTORY_BLOGID );
			$post = get_post( (int) $m['id'] );
			if ( $post ) {
				$possible[ $type ][] = $post->post_name;
			}
			restore_current_blog();
		}
	}

	// Often a slug is mentioned in the title, so let's try to extract that if we didn't find a better item.
	if ( preg_match_all( '!\b(?P<slug>[a-z0-9\-]{10,})\b!', $subject, $m ) ) {
		if ( ! $possible['plugins'] ) {
			$possible['plugins'] = $m['slug'];
		}

		if ( ! $possible['themes'] ) {
			$possible['themes'] = $m['slug'];
		}
	}

	$possible['themes']  = array_values( array_unique( $possible['themes'] ) );
	$possible['plugins'] = array_values( array_unique( $possible['plugins'] ) );

	return array_filter( $possible );
}

/**
 * Finds plugins by title, including former titles.
 *
 * @param string $title Plugin title.
 * @return array Plugin slugs; several plugins may share a title.
 */
function get_plugin_slugs_by_title( string $title ): array {
	switch_to_blog( WPORG_PLUGIN_DIRECTORY_BLOGID );

	// Post titles are always escaped.
	$plugins = get_posts(
		array(
			'title'       => esc_html( $title ),
			'post_type'   => 'plugin',
			'post_status' => 'any',
		)
	);

	// Although the above should always catch it, let's try again with the unescaped title.
	if ( ! $plugins ) {
		$plugins = get_posts(
			array(
				'title'       => $title,
				'post_type'   => 'plugin',
				'post_status' => 'any',
			)
		);
	}

	// If that really didn't work, check the plugin_name_history.
	if ( ! $plugins ) {
		$plugins = get_posts(
			array(
				'post_type'   => 'plugin',
				'post_status' => 'any',
				'meta_query'  => array(
					array(
						'key'     => 'plugin_name_history',
						'compare' => 'LIKE',
						'value'   => '"' . $title . '"',
					),
				),
			)
		);
	}

	restore_current_blog();

	return wp_list_pluck( $plugins, 'post_name' );
}
