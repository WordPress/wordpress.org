<?php
/**
 * Themes API 1.2 endpoint: GET-only wrapper with flat request support.
 *
 * This is a stateless public API endpoint, so there is no session or nonce infrastructure.
 * The request is also read before the 1.0 endpoint loads WordPress, which means request
 * data has not been slashed at that point.
 *
 * phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
 *
 * @package WordPressdotorg\API\Themes
 */

// Version 1.2+ only accepts GET requests
if ( isset( $_SERVER['REQUEST_METHOD'] ) && ! in_array( $_SERVER['REQUEST_METHOD'], array( 'GET', 'HEAD', 'OPTIONS' ), true ) ) {
	$protocol = filter_var(
		$_SERVER['SERVER_PROTOCOL'] ?? '',
		FILTER_VALIDATE_REGEXP,
		array(
			'options' => array(
				'regexp'  => '#^HTTP/[0-9]+(\.[0-9]+)?\z#',
				'default' => 'HTTP/1.0',
			),
		)
	);

	header( $protocol . ' 405 Method not allowed' );
	header( 'Allow: GET, HEAD, OPTIONS' );
	header( 'Content-Type: text/plain' );

	die( 'This API only serves GET requests.' );
}

if ( ! defined( 'THEMES_API_VERSION' ) ) {
	define( 'THEMES_API_VERSION', '1.2' );
}

// Support "flat" requests, ie. no '?request[slug]=..` needed, just '?slug=...'
if ( ! isset( $_GET['request'] ) ) {
	$_GET = $_REQUEST = array(
		'action'  => $_GET['action'] ?? '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The 1.0 endpoint validates it.
		'request' => array_diff_key( $_GET, [ 'action' => false, 'callback' => false ] ),
	);
}

require dirname( __DIR__ ) . '/1.1/index.php';
