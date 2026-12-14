<?php
/**
 * Tests the notice committers get when one of them closes their plugin.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\API\Base;

/**
 * Covers the email sent by the `plugins/v1/plugin/<slug>/self-close` route.
 *
 * @group api
 * @group email
 */
#[Group( 'api' )]
#[Group( 'email' )]
class Plugin_Self_Close_Notice_Test extends TestCase {

	/**
	 * Slug of the plugin under test.
	 *
	 * @var string
	 */
	const PLUGIN_SLUG = 'self-close-notice-fixture';

	/**
	 * ID of the plugin under test.
	 *
	 * @var int
	 */
	protected int $plugin_id = 0;

	/**
	 * User IDs created by the running test, removed on tear down.
	 *
	 * @var int[]
	 */
	protected array $user_ids = array();

	/**
	 * Creates a published plugin with three committers and empties the test mailer.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		global $wpdb;

		parent::setUp();

		$this->plugin_id = (int) wp_insert_post(
			array(
				'post_type'         => 'plugin',
				'post_title'        => 'Self Close Notice Fixture',
				'post_name'         => self::PLUGIN_SLUG,
				'post_status'       => 'publish',
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', 1 ),
			)
		);

		foreach ( array( 'close-notice-one', 'close-notice-two', 'close-notice-three' ) as $user_login ) {
			$this->user_ids[] = (int) wp_insert_user(
				array(
					'user_login' => $user_login,
					'user_pass'  => wp_generate_password( 24 ),
					'user_email' => $user_login . '@example.invalid',
					'role'       => 'subscriber',
				)
			);

			$wpdb->insert(
				PLUGINS_TABLE_PREFIX . 'svn_access',
				array(
					'path'   => '/' . self::PLUGIN_SLUG,
					'user'   => $user_login,
					'access' => 'rw',
				)
			);
		}
		wp_cache_delete( self::PLUGIN_SLUG, 'plugin-committers' );

		reset_phpmailer_instance();
	}

	/**
	 * Removes every fixture the test created.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		global $wpdb;

		wp_set_current_user( 0 );

		foreach ( $this->user_ids as $user_id ) {
			wp_delete_user( $user_id );
		}
		$this->user_ids = array();

		wp_delete_post( $this->plugin_id, true );
		$this->plugin_id = 0;

		$wpdb->delete( PLUGINS_TABLE_PREFIX . 'svn_access', array( 'path' => '/' . self::PLUGIN_SLUG ) );
		wp_cache_delete( self::PLUGIN_SLUG, 'plugin-committers' );

		reset_phpmailer_instance();

		parent::tearDown();
	}

	/**
	 * Every committer gets the notice in a message addressed to them alone.
	 *
	 * @return void
	 */
	public function test_closing_a_plugin_sends_each_committer_their_own_notice(): void {
		wp_set_current_user( $this->user_ids[0] );

		$request = new WP_REST_Request( 'POST', '/plugins/v1/plugin/' . self::PLUGIN_SLUG . '/self-close' );
		$request->set_param( Base::ACTION_NONCE_PARAM, Base::action_nonce( 'self_close', self::PLUGIN_SLUG ) );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- The route sends a Location header, which PHP refuses once PHPUnit has printed.
		set_error_handler(
			static fn ( int $errno, string $errstr ): bool => str_starts_with( $errstr, 'Cannot modify header information' ),
			E_WARNING
		);
		try {
			$response = rest_do_request( $request );
		} finally {
			restore_error_handler();
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'closed', get_post_status( $this->plugin_id ) );

		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertInstanceOf( MockPHPMailer::class, $mailer, 'The test mailer is not in place.' );

		$recipients = array();
		foreach ( $mailer->mock_sent as $message ) {
			$recipients[] = array_merge(
				array_column( $message['to'], 0 ),
				array_column( $message['cc'], 0 ),
				array_column( $message['bcc'], 0 )
			);
		}
		sort( $recipients );

		$this->assertSame(
			array(
				array( 'close-notice-one@example.invalid' ),
				array( 'close-notice-three@example.invalid' ),
				array( 'close-notice-two@example.invalid' ),
			),
			$recipients
		);
	}
}
