<?php
/**
 * Tests for posting messages to the Slack webhook.
 *
 * @package WordPressdotorg\Slack
 */

declare( strict_types = 1 );

require_once dirname( dirname( dirname( __DIR__ ) ) ) . '/slack/autoload.php';

use Dotorg\Slack\Send;

/**
 * Tests for Dotorg\Slack\Send.
 */
class Test_Slack_Send extends \PHPUnit\Framework\TestCase {

	/**
	 * Sends a message with the given webhook responses.
	 *
	 * @param array[] $responses Return values of Send::post().
	 * @return array The return value, the logged warnings, and the number of unused responses.
	 */
	private function send( array $responses ): array {
		$send = new class( 'https://example.com/webhook' ) extends Send {
			/**
			 * Responses left to return.
			 *
			 * @var array[]
			 */
			public $responses = array();

			/**
			 * Returns the next response instead of posting to the webhook.
			 *
			 * @param resource $context Stream context of the request.
			 * @return array
			 */
			protected function post( $context ) {
				return array_shift( $this->responses );
			}
		};

		$send->responses         = $responses;
		list( $result, $logged ) = $this->capture( $send );

		return array( $result, $logged, count( $send->responses ) );
	}

	/**
	 * Sends a message, and captures the warnings.
	 *
	 * @param Send $send Sender.
	 * @return array The return value and the logged warnings.
	 */
	private function capture( Send $send ): array {
		$logged = array();

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Captures the warnings.
		set_error_handler(
			static function ( $severity, $message ) use ( &$logged ) {
				$logged[] = $message;
				return true;
			}
		);

		try {
			$result = $send->send( '#testing' );
		} finally {
			restore_error_handler();
		}

		return array( $result, $logged );
	}

	/**
	 * A delivered message returns Slack's response.
	 */
	public function test_success(): void {
		$this->assertSame( array( 'ok', array(), 0 ), $this->send( array( array( 200, 'ok', 0 ) ) ) );
	}

	/**
	 * A rate limited message is sent again.
	 */
	public function test_rate_limit_is_retried(): void {
		$this->assertSame( array( 'ok', array(), 0 ), $this->send( array( array( 429, '', 1 ), array( 200, 'ok', 0 ) ) ) );
	}

	/**
	 * A message that fails is logged with its channel and status.
	 */
	public function test_failure_is_logged(): void {
		$this->assertSame(
			array( false, array( 'Slack message to #testing failed: HTTP 404' ), 0 ),
			$this->send( array( array( 404, 'no_service', 0 ) ) )
		);
	}

	/**
	 * A connection error is logged once, with its channel.
	 */
	public function test_connection_error_is_logged(): void {
		// Nothing listens on port 1.
		$this->assertSame(
			array( false, array( 'Slack message to #testing failed: no response' ) ),
			$this->capture( new Send( 'http://127.0.0.1:1/webhook' ) )
		);
	}
}
