<?php
namespace WordPressdotorg\Plugin_Directory\Bin\BulkSecurityEmails;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;
use WordPressdotorg\Plugin_Directory\Tools;

use WordPressdotorg\MU_Plugins\Utilities\FreeScout;
use WordPressdotorg\Plugin_Directory\Tools\Helpdesk;

/**
 * This script will process a given CSV and close/email plugin authors.
 *
 * The emails are sent from FreeScout's Plugins mailbox, as new conversations, so replies thread there.
 * Their texts are the mailbox's saved replies, which the WPOrgApi module hands over.
 *
 * The CSV should contain multiple fields.
 *  - At least one must be the 'slug', this is the plugin it will be looking for.
 *  - Additional fields MUST be specified, these will be included in the email to the author as the details of the vulnerability.
 *
 * Plugins with 10k or over installs, will be given a 30day grace period. Followupthen is used to remind us.
 * Plugins with less than 10k installs are closed immediately and informed.
 *
 * The --only-warn parameter can be passed to only email plugin authors, and not close the plugin.
 * This may be useful if the plugin has been updated recently.
 * NOTE: The template will reference 'standing in the community and the size of your user base' which may be incorrect.
 */

// This script should only be called in a CLI environment.
if ( 'cli' != php_sapi_name() ) {
	die();
}

// Comment out once you're sure you know what you're doing :)
die( 'Please check the source, and validate this will work as you anticipate.' );
// phpcs:disable Squiz.PHP.NonExecutableCode.Unreachable

$opts = getopt( '', array( 'url:', 'abspath:', 'csv:', 'only-warn', 'doit', 'assign:' ) );

if ( empty( $opts['url'] ) ) {
	$opts['url'] = 'https://wordpress.org/plugins/';
}
if ( empty( $opts['abspath'] ) && false !== strpos( __DIR__, 'wp-content' ) ) {
	$opts['abspath'] = substr( __DIR__, 0, strpos( __DIR__, 'wp-content' ) );
}

// Dry-run or live mode?
define( __NAMESPACE__ . '\OPERATION_MODE', isset( $opts['doit'] ) ? 'live' : 'dry-run' );

// Bootstrap WordPress
$_SERVER['HTTP_HOST']   = parse_url( $opts['url'], PHP_URL_HOST );
$_SERVER['REQUEST_URI'] = parse_url( $opts['url'], PHP_URL_PATH );

require rtrim( $opts['abspath'], '/' ) . '/wp-load.php';

if ( ! class_exists( '\WordPressdotorg\Plugin_Directory\Plugin_Directory' ) ) {
	fwrite( STDERR, "Error! This site doesn't have the Plugin Directory plugin enabled.\n" );
	if ( defined( 'WPORG_PLUGIN_DIRECTORY_BLOGID' ) ) {
		fwrite( STDERR, "Run the following command instead:\n" );
		fwrite( STDERR, "\tphp " . implode( ' ', $argv ) . ' --url ' . get_site_url( WPORG_PLUGIN_DIRECTORY_BLOGID, '/' ) . "\n" );
	}
	die();
}

if ( empty( $opts['csv'] ) ) {
	die( "Need a --csv param." );
}

if ( ! Helpdesk::freescout_mailbox_id() || ! defined( 'FREESCOUT_API_KEY' ) ) {
	die( "Define FREESCOUT_PLUGINS_MAILBOX_ID and FREESCOUT_API_KEY first.\n" );
}

if ( 'live' == OPERATION_MODE ) {
	echo "Running in live mode. Changes will be made.\nProceeding in 10s...\n";
	sleep( 10 );

} else {
	echo "Running in dry-run mode. No changes will be made. Pass --doit parameter to make changes.\n";
}

// Set a user to run as.
wp_set_current_user( get_user_by( 'slug', 'wordpressdotorg' )->ID );

if ( isset( $opts['assign'] ) && ! ctype_digit( (string) $opts['assign'] ) ) {
	die( "--assign must be a numeric FreeScout ID.\n" );
}

// FreeScout agent the emails come from: wordpressdotorg, as FreeScout lets the API key act only as its owner.
const ATTRIBUTE_TO_USER = Helpdesk::FREESCOUT_USER_ID;
// FreeScout user or team to assign the conversations to; unassigned by default.
define( __NAMESPACE__ . '\ASSIGN_TO_USER', (int) ( $opts['assign'] ?? 0 ) );
const WARN_THRESHOLD = 10000;  // active installs to go from instant close => warn w/ 30days.
const TIMEOUT        = 30;     // seconds a request to FreeScout may take.

// The saved replies the emails are written from: one for plugins given 30 days, one for plugins closed now.
const WARN_TEMPLATE  = 'SN1A - Security Notice Bug Reported, NOT closed.';
const CLOSE_TEMPLATE = 'SN1B - Security Notice, Vulnerable Plugin CLOSED';

/**
 * The saved replies' placeholders, `[PLUGIN_LINK / see attached file]` and `[ REPORT / see attached file ]`, whole.
 */
const PLACEHOLDERS = [
	'plugin link' => '#\[\s*PLUGIN_LINK\b[^\]]*\]#',
	'details'     => '#\[\s*REPORT\b[^\]]*\]#',
];

/**
 * Fetch the email template, a saved reply of FreeScout's Plugins mailbox.
 *
 * @param string $name The saved reply's name.
 * @return string Its HTML; dies if it couldn't be read.
 */
function get_email_template( $name ) {
	static $cache = [];

	$cache[ $name ] ??= get_saved_reply( $name );
	if ( null === $cache[ $name ] ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		die( "Couldn't fetch the saved reply \"$name\" from FreeScout.\n" );
	}

	return $cache[ $name ];
}

/**
 * Fills a saved reply's placeholders with the plugin's link and the vulnerability details.
 *
 * @param string   $template  The saved reply's HTML.
 * @param \WP_Post $plugin    The plugin.
 * @param string   $vuln_desc The details, escaped.
 * @return string
 */
function fill_email_template( $template, $plugin, $vuln_desc ) {
	$link = esc_url( get_permalink( $plugin ) );

	// Callbacks, as the details may hold a "$1".
	$body = preg_replace_callback( PLACEHOLDERS['plugin link'], fn() => '<a href="' . $link . '">' . $link . '</a>', $template );

	return preg_replace_callback( PLACEHOLDERS['details'], fn() => '<pre>' . $vuln_desc . '</pre>', $body );
}

/**
 * A saved reply of the Plugins mailbox, by name, from FreeScout's WPOrgApi module, as the API has none.
 *
 * @param string $name The saved reply's name.
 * @return string|null Its HTML; null if there's no such reply, or it couldn't be read.
 */
function get_saved_reply( $name ) {
	if ( ! defined( 'FREESCOUT_SECRET' ) || '' === (string) FREESCOUT_SECRET ) {
		return null;
	}

	$body = (string) wp_json_encode(
		[
			'mailbox_id' => Helpdesk::freescout_mailbox_id(),
			'name'       => $name,
			'endpoint'   => 'saved-reply',
			'sent_at'    => time(),
		]
	);

	$response = wp_remote_post(
		FreeScout::URL . '/wporgapi/saved-reply',
		[
			'timeout' => TIMEOUT,
			'headers' => [
				'Accept'            => 'application/json',
				'Content-Type'      => 'application/json',
				'X-WPOrg-Signature' => hash_hmac( 'sha256', $body, (string) FREESCOUT_SECRET ),
			],
			'body'    => $body,
		]
	);

	$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! isset( $data['text'] ) ) {
		return null;
	}

	return (string) $data['text'];
}

function fetch_all_from_csv() {
	global $opts;

	$csv = fopen( $opts['csv'], 'r' );
	$headers = fgetcsv( $csv );

	// Expect a slug field.
	$slug_pos = array_search( 'slug', array_map( 'strtolower', $headers ) );

	if ( false === $slug_pos ) {
		die( 'Unable to find a "Slug" field in the CSV.' );
	}

	$data = [];
	while ( ! feof( $csv ) ) {
		$raw = fgetcsv( $csv );

		$row = array_combine( $headers, $raw );

		$slug = $raw[ $slug_pos ];

		$data[ $slug ] ??= [];
		$data[ $slug ][] = $row;
	}

	return $data;
}

function format_vulns_for_email( $vulns, $plugin ) {
	$message = '';
	foreach ( $vulns as $vuln ) {
		$message .= "Plugin: " . get_permalink( $plugin ) . "\n";
		foreach ( $vuln as $field => $value ) {
			if ( 'slug' === strtolower( $field ) || 'plugin' === strtolower( $field ) ) {
				continue;
			}

			$message .= "$field: $value\n";
		}
		$message .= "\n\n"; // There might be multiple issues per email.
	}

	return esc_html( trim( $message ) );
}

/**
 * Send an email, as a new conversation in FreeScout's Plugins mailbox, which sends it.
 */
function send_email( $args ) {
	global $opts;

	$payload = [
		'type'      => 'email',
		'mailboxId' => Helpdesk::freescout_mailbox_id(),
		'status'    => 'closed',
		'customer'  => array_filter( [
			'email'     => $args['to'] ?? '',
			'firstName' => explode( ' ', $args['name'] ?? '', 2 )[0] ?? '',
			'lastName'  => explode( ' ', $args['name'] ?? '', 2 )[1] ?? '',
		] ),
		'subject'   => $args['subject'] ?? '',
		// The API takes threads newest first.
		'threads'   => [
			[
				'type' => 'note',
				// FreeScout replaces the conversation's CC with every new thread's, notes included.
				'cc'   => (array) ( $args['cc'] ?? [] ),
				'text' => 'This was automated by <code>bin/email-bulk-security-vulnerabilities.php</code> processing a CSV file: <code>' . esc_html( $opts['csv'] ?? '' ) . '</code>',
				'user' => ATTRIBUTE_TO_USER,
			],
			[
				'type' => 'message',
				'cc'   => (array) ( $args['cc'] ?? [] ),
				'bcc'  => (array) ( $args['bcc'] ?? [] ),
				'text' => $args['body'] ?? '',
				'user' => ATTRIBUTE_TO_USER,
			],
		],
	];

	if ( ASSIGN_TO_USER ) {
		$payload['assignTo'] = ASSIGN_TO_USER;
	}

	// The shared FreeScout client can't BCC, or add the note.
	$response = wp_remote_post(
		FreeScout::URL . '/api/conversations',
		[
			'timeout' => TIMEOUT,
			'headers' => [
				'Accept'              => 'application/json',
				'Content-Type'        => 'application/json',
				'X-FreeScout-API-Key' => FREESCOUT_API_KEY,
			],
			'body'    => wp_json_encode( $payload ),
		]
	);

	$response_code = (int) wp_remote_retrieve_response_code( $response );
	$result        = is_wp_error( $response ) ? $response->get_error_message() : json_decode( wp_remote_retrieve_body( $response ), true );
	if ( is_wp_error( $response ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		echo "ERROR: FreeScout didn't respond, but may have sent the email; check the mailbox before running this again: $result\n";
	} elseif ( 201 !== $response_code ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		echo "ERROR: FreeScout didn't create the conversation: $response_code " . wp_json_encode( $result ) . "\n";
	}

	return 201 === $response_code;
}

$stats = [
	'processed' => 0,
	'closed'    => 0,
	'warned'    => 0,
	'error'     => 0,
];

$all_csv_vulns = fetch_all_from_csv();

/*
$all_csv_vulns = [
	'plugin-slug' => [
		[
			'Slug'        => 'plugin-slug',
			'Link'        => 'https://example.org',
			'Version'     => 'Verified in 1.0.0',
			'Description' => 'Plugin is vulnerable to a XSS attack.',
		]
	]
];
*/

$only_warn = isset( $opts['only-warn'] );

// Before anything is sent, so a rerun doesn't email the same authors again.
foreach ( [ WARN_TEMPLATE, CLOSE_TEMPLATE ] as $template_name ) {
	// FreeScout fills variables only when an agent inserts the reply, not through the API.
	if ( str_contains( get_email_template( $template_name ), '{%' ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		die( "The saved reply \"$template_name\" has a {%…%} variable, which FreeScout's API doesn't fill.\n" );
	}

	foreach ( PLACEHOLDERS as $placeholder_name => $placeholder ) {
		if ( ! preg_match( $placeholder, get_email_template( $template_name ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
			die( "The saved reply \"$template_name\" has no placeholder for the $placeholder_name.\n" );
		}
	}
}

foreach ( $all_csv_vulns as $plugin_slug => $vulns ) {
	$plugin = Plugin_Directory::get_plugin_post( $plugin_slug );
	if ( ! $plugin ) {
		$stats['error']++;
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		echo "ERROR: Plugin not found: $plugin_slug\n\n";
		continue;
	}

	if ( 'publish' != $plugin->post_status ) {
		$stats['error']++;
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		echo "ERROR: Plugin not published: $plugin_slug\n\n";
		continue;
	}

	$stats['processed']++;

	$author = get_user_by( 'id', $plugin->post_author );
	$to     = $author->user_email;
	$name   = $author->display_name ?: $author->user_login;

	$committers = Tools::get_plugin_committers( $plugin );
	$committers = array_map( function ( $user_login ) {
		return get_user_by( 'login', $user_login );
	}, $committers );

	$cc = wp_list_pluck( $committers, 'user_email' );
	$cc = array_values( array_diff( $cc, array( $author->user_email ) ) );
	$cc_list = implode( ', ', $cc );

	$active_installs = (int) $plugin->active_installs;
	$vuln_desc       = format_vulns_for_email( $vulns, $plugin );

	// Decoded for plain-text use, as in `Email\Base::plugin_title()`.
	$plugin_title = html_entity_decode( $plugin->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

	if ( $active_installs >= WARN_THRESHOLD || $only_warn ) {
		// WARN, with a 30day followup.
		$email_template = get_email_template( WARN_TEMPLATE );
		$subject        = '[WordPress Plugin Directory] Security Notice: ' . $plugin_title;
		$bcc            = '30days@followupthen.com';

		$body = fill_email_template( $email_template, $plugin, $vuln_desc );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		echo "Subject: $subject\n\n";
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		echo "To: $to\n";
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		echo "CC: $cc_list\n";
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		echo str_replace( "<br />", "\n", $body );

		if ( 'live' != OPERATION_MODE ) {
			continue;
		}

		if ( ! send_email( compact( 'subject', 'to', 'name', 'cc', 'bcc', 'body' ) ) ) {
			++$stats['error'];
			continue;
		}

		$stats['warned']++;

		// TODO: Add a 30day warning in plugin notes? 

	} else {
		// Close

		$email_template = get_email_template( CLOSE_TEMPLATE );
		$subject        = '[WordPress Plugin Directory] Closure Notice - Security: ' . $plugin_title;
		$bcc            = [];

		$body = fill_email_template( $email_template, $plugin, $vuln_desc );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		echo "Subject: $subject\n\n";
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		echo "To: $to\n";
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		echo "CC: $cc_list\n";
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI script; the php_sapi_name() guard above exits for web requests and this is console output.
		echo str_replace( "<br />", "\n", $body );

		if ( 'live' != OPERATION_MODE ) {
			continue;
		}

		// Don't close a plugin without telling its author.
		if ( ! send_email( compact( 'subject', 'to', 'cc', 'bcc', 'body' ) ) ) {
			++$stats['error'];
			continue;
		}

		// Record why it's closed
		update_post_meta( $plugin->ID, '_close_reason', 'security-issue' );
		update_post_meta( $plugin->ID, 'plugin_closed_date', current_time( 'mysql' ) );

		// Change status.
		wp_update_post( [
			'ID'          => $plugin->ID,
			'post_status' => 'closed',
		] );

		Tools::audit_log(
			'Plugin closed. Reason: security-issue. <em>Automated by <code>bin/email-bulk-security-vulnerabilities.php</code></em><br>' . $vuln_desc,
			$plugin
		);

		$stats['closed']++;
	}

	echo "\n\n\n";
}

echo "All Done! Stats: ";

var_dump( $stats );