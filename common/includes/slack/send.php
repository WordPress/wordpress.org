<?php

namespace Dotorg\Slack;

class Send {

	/**
	 * The constant overrides the property,
	 * which is set with the testing() method.
	 */
	const testing = false;
	protected $testing;

	protected $webhook;
	protected $user;
	protected $icon;
	protected $username;
	protected $text = '';
	protected $attachments = array();
	protected $link_names = 0;

	function __construct( $webhook ) {
		$this->webhook = $webhook;
	}

	function set_user( User $user ) {
		$this->user = $user;
	}

	function set_icon( $icon ) {
		$this->icon = $icon;
	}

	function get_icon() {
		if ( $this->icon ) {
			return $this->icon;
		} elseif ( $this->user ) {
			return $this->user->get_icon();
		}
		return ':wordpress:';
	}

	function set_username( $username ) {
		$this->username = $username;
	}

	function get_username() {
		if ( $this->username ) {
			return $this->username;
		} elseif ( $this->user ) {
			return $this->user->get_name();
		}
		return 'Bot';
	}

	function get_text() {
		return $this->text;
	}

	function set_text( $text ) {
		$this->text = $text;
	}

	function add_attachment( $attachment ) {
		$this->attachments[] = $attachment;
	}

	function get_attachments() {
		return $this->attachments;
	}

	function set_link_names( $bool = false ) {
		$this->link_names = (int) $bool;
	}

	function get_payload() {
		$icon = $this->get_icon();
		$icon_type = ':' === substr( $icon, 0, 1 ) ? 'icon_emoji' : 'icon_url';

		$payload = array(
			$icon_type    => $icon,
			'username'    => $this->get_username(),
			'attachments' => $this->get_attachments(),
			'link_names'  => $this->link_names,
		);

		if ( $text = $this->get_text() ) {
			$payload['text'] = $text;
		}
		return $payload;
	}

	function testing( $enabled = null ) {
		if ( null === $enabled ) {
			// If the constant is true, it overrides a public testing(false) call.
			if ( self::testing ) {
				return true;
			}
			// testing(true)
			if ( isset( $this->testing ) ) {
				return $this->testing;
			}
			return false;
		}
		$this->testing = (bool) $enabled;
	}

	function send( $channel, $thread = false ) {
		if ( $this->testing() ) {
			$this->set_text( "[$channel] " . $this->get_text() );
			$channel = '#testing-slack';
		}

		$payload = $this->get_payload();
		$payload['channel'] = $channel;

		if ( $thread ) {
			$payload['thread_ts'] = $thread;

			// Setting this to true will broacast a threaded reply to the channel too.
			// Since outgoing webhooks don't send the broadcast status, this is skipped for now.
			// $payload['reply_broadcast'] = true;
		}

		# error_log( print_r( $payload, true ) );
		$payload = json_encode( $payload );
		$content = http_build_query( compact( 'payload' ) );

		$context = stream_context_create( array(
			'http' => array(
				'method'        => 'POST',
				'header'        => 'Content-Type: application/x-www-form-urlencoded' . PHP_EOL,
				'content'       => $content,
				// Return error responses too, so the status can be checked.
				'ignore_errors' => true,
			),
		) );

		list( $status, $response, $retry_after ) = $this->post( $context );

		// Slack allows about one message per second. Only wait where there's no visitor waiting too.
		if ( 429 === $status && 'cli' === PHP_SAPI ) {
			sleep( min( max( 1, $retry_after ), 30 ) );
			list( $status, $response ) = $this->post( $context );
		}

		if ( 200 !== $status ) {
			$reason = $status ? "HTTP {$status}" : 'no response';

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.PHP.DevelopmentFunctions.error_log_trigger_error -- Routed to the error log via E_USER_WARNING; raw is fine.
			trigger_error( "Slack message to {$channel} failed: {$reason}", E_USER_WARNING );
			return false;
		}

		return $response;
	}

	/**
	 * Posts to the webhook.
	 *
	 * @param resource $context Stream context of the request.
	 * @return array {
	 *     @type int          $0 HTTP status, 0 if there was no response.
	 *     @type string|false $1 Response body.
	 *     @type int          $2 Seconds Slack asked to wait, 0 if it didn't.
	 * }
	 */
	protected function post( $context ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- send() logs the failure.
		set_error_handler( static fn() => true );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- This library runs without WordPress.
		$stream = fopen( $this->webhook, 'r', false, $context );
		restore_error_handler();

		if ( ! $stream ) {
			return array( 0, false, 0 );
		}

		$status      = 0;
		$retry_after = 0;
		foreach ( stream_get_meta_data( $stream )['wrapper_data'] ?? array() as $header ) {
			if ( preg_match( '!^HTTP/\S+ (\d+)!i', $header, $m ) ) {
				$status = (int) $m[1];
			} elseif ( preg_match( '!^Retry-After:\s*(\d+)!i', $header, $m ) ) {
				$retry_after = (int) $m[1];
			}
		}

		$response = stream_get_contents( $stream );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- This library runs without WordPress.

		return array( $status, $response, $retry_after );
	}
}
