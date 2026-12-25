<?php

/**
 * Sits on the Trac server and responds to calls from Trac_Notifications_HTTP_Client.
 */
class Trac_Notifications_HTTP_Server {
	public $db;
	public $secret;

	function __construct( Trac_Notifications_DB $db, $secret ) {
		$this->db     = $db;
		$this->secret = $secret;
	}

	function serve_request() {
		// This runs on the Trac server without WordPress, so there is nothing to unslash. The values are only compared or decoded.
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification
		$method    = $_GET['call'] ?? '';
		$secret    = $_GET['secret'] ?? '';
		$arguments = json_decode( $_POST['arguments'] ?? '', true );
		// phpcs:enable

		$this->serve( $method, $secret, $arguments );
	}

	function serve( $method, $secret, $arguments ) {
		if ( ! method_exists( 'Trac_Notifications_DB', $method ) || $method[0] === '_' ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Set by the web server, outside WordPress.
			header( ( $_SERVER['SERVER_PROTOCOL'] ?: 'HTTP/1.0' ) . ' 404 Method Not Found', true, 404 );
			exit;
		}

		if ( ! hash_equals( $this->secret, $secret ) ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Set by the web server, outside WordPress.
			header( ( $_SERVER['SERVER_PROTOCOL'] ?: 'HTTP/1.0' ) . ' 403 Forbidden', true, 403 );
			exit;
		}

		if ( $arguments ) {
			$result = call_user_func_array( array( $this->db, $method ), $arguments );
		} else {
			$result = call_user_func( array( $this->db, $method ) );
		}

		echo json_encode( $result );
		exit;
	}
}
