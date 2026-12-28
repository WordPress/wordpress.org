<?php
/**
 * Tests reading a theme's headers from SVN when the request fails.
 *
 * @package theme-directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

/**
 * Tests for `wporg_themes_get_header_data()` with a remote file.
 */
class Theme_Header_Fetch_Test extends TestCase {

	/**
	 * Failed responses to the request for `style.css`.
	 *
	 * @return array
	 */
	public static function data_failed_responses(): array {
		return array(
			'connection error' => array( new WP_Error( 'http_request_failed', 'Connection timed out' ), 'Connection timed out' ),
			'gateway error'    => array( array( 'response' => array( 'code' => 504 ) ), 'HTTP 504' ),
		);
	}

	/**
	 * A failed request returns false and is logged, rather than fataling or returning empty headers.
	 *
	 * @dataProvider data_failed_responses
	 *
	 * @param array|WP_Error $response Response to the request.
	 * @param string         $expected Reason that should be logged.
	 * @return void
	 */
	public function test_failed_request_returns_false( $response, string $expected ): void {
		$respond = static function ( $preempt, $args ) use ( $response ) {
			// `stream` saves the body of an error page too.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture in a temporary directory.
			file_put_contents( $args['filename'], '<h1>Gateway Time-out</h1>' );

			return is_wp_error( $response ) ? $response : $response + array( 'filename' => $args['filename'] );
		};
		$logged  = array();

		add_filter( 'pre_http_request', $respond, 10, 2 );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Captures the warning.
		set_error_handler(
			static function ( $severity, $message ) use ( &$logged ) {
				$logged[] = $message;
				return true;
			},
			E_USER_WARNING
		);

		try {
			$headers = wporg_themes_get_header_data( 'https://themes.svn.wordpress.org/fixture/1.0/style.css' );
		} finally {
			restore_error_handler();
			remove_filter( 'pre_http_request', $respond, 10 );
		}

		$this->assertFalse( $headers );
		$this->assertCount( 1, $logged );
		$this->assertStringContainsString( $expected, $logged[0] );
	}
}
