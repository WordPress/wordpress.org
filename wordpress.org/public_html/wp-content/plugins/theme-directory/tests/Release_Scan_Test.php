<?php
/**
 * Tests the scan of a theme update, from its dispatch to the scanner's result.
 *
 * @package theme-directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;
use WordPressdotorg\Theme_Directory\Jobs\Release_Scan;

// A scan is only dispatched when a secret is shared with the scanner.
if ( ! defined( 'WP_GANDALF_SCAN_SHARED_SECRET' ) ) {
	define( 'WP_GANDALF_SCAN_SHARED_SECRET', 'tests' );
}

/**
 * Covers Release_Scan::cron_trigger() and the route the scanner reports to.
 *
 * @group release-scan
 */
class Release_Scan_Test extends TestCase {

	/**
	 * ID of the theme post created during a test.
	 *
	 * @var int
	 */
	protected $post_id = 0;

	/**
	 * The scan request the scanner received, decoded.
	 *
	 * @var array
	 */
	protected $scan_request = array();

	/**
	 * The pre_http_request callback, kept so it can be removed again.
	 *
	 * @var callable|null
	 */
	protected $http_callback = null;

	/**
	 * Creates a theme whose update to 1.1 waits out the cooldown, and answers for the scanner.
	 *
	 * The pre_http_request filter replaces the POST to the scanner's endpoint; the
	 * answer has the shape of the scanner's acknowledgment of a queued scan.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->post_id = wp_insert_post(
			array(
				'post_type'   => 'repopackage',
				'post_status' => 'publish',
				'post_title'  => 'Fixture Release Scan',
				'post_name'   => 'fixture-release-scan',
			)
		);
		update_post_meta(
			$this->post_id,
			'_status',
			array(
				'1.0' => 'live',
				'1.1' => 'approved',
			)
		);
		update_post_meta( $this->post_id, '_live_version', '1.0' );

		$this->scan_request  = array();
		$this->http_callback = function ( mixed $preempt, array $parsed_args, string $url ): array {
			$this->assertSame( Release_Scan::ENDPOINT, $url );
			$this->scan_request = json_decode( $parsed_args['body'], true );

			return array(
				'headers'  => array(),
				'body'     => wp_json_encode(
					array(
						'scan_id'     => $this->scan_request['scan_id'],
						'accepted_at' => 1764547200,
					)
				),
				'response' => array(
					'code'    => 202,
					'message' => 'Accepted',
				),
			);
		};
		add_filter( 'pre_http_request', $this->http_callback, 10, 3 );

		// Creating the server fires rest_api_init, which registers the route once per process.
		rest_get_server();
	}

	/**
	 * Removes the filter and the theme post the test created.
	 */
	protected function tearDown(): void {
		remove_filter( 'pre_http_request', $this->http_callback, 10 );
		$this->http_callback = null;

		// The plugin prevents repopackages from being deleted; detach that specific guard while cleaning up.
		remove_filter( 'before_delete_post', 'wporg_theme_no_delete_repopackage' );
		wp_delete_post( $this->post_id, true );
		add_filter( 'before_delete_post', 'wporg_theme_no_delete_repopackage' );

		parent::tearDown();
	}

	/**
	 * Sends version 1.1 of the fixture theme to the scanner.
	 *
	 * @return array The scan request the scanner received.
	 */
	protected function dispatch_scan(): array {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- A successful dispatch logs an E_USER_NOTICE; keep it out of the test output.
		set_error_handler( static fn (): bool => true, E_USER_NOTICE );

		try {
			$dispatched = Release_Scan::cron_trigger( $this->post_id, '1.1' );
		} finally {
			restore_error_handler();
		}

		$this->assertTrue( $dispatched );

		return $this->scan_request;
	}

	/**
	 * Reports one finding for a dispatched scan to the callback URL the scanner was given.
	 *
	 * @param array $scan The scan request the scanner received.
	 */
	protected function report_finding( array $scan ): void {
		$request = new \WP_REST_Request( 'POST', substr( $scan['callback_url'], strlen( rest_url() ) - 1 ) );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Authorization', 'Bearer ' . WP_GANDALF_SCAN_SHARED_SECRET );
		$request->set_body(
			(string) wp_json_encode(
				array(
					'status'          => 'completed',
					'scan_id'         => $scan['scan_id'],
					'subject_type'    => 'theme',
					'slug'            => 'fixture-release-scan',
					'version'         => '1.1',
					'release_ref'     => '1.1',
					'completed_at'    => 1764550800,
					'verdict_hash'    => '18c5a24a9bfd7b3245ed2c23e49a0c88',
					'findings_count'  => 1,
					'findings'        => array(
						array(
							'id'         => 'f1f1f1f1-1111-5111-a111-111111111111',
							'ref'        => 'prompt-security.remote_code.remote_include',
							'title'      => 'The theme includes a PHP file fetched from a remote host.',
							'severity'   => 'error',
							'file_path'  => 'inc/updater.php',
							'line'       => 41,
							'risk_score' => 8.5,
						),
					),
					'max_risk_score'  => 8.5,
					'severity_counts' => array( 'error' => 1 ),
					'scanner_version' => '0.3.0',
					'report_url'      => 'https://gandalf.wordpress.org/admin/runs/' . $scan['scan_id'],
				)
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array(), get_post_meta( $this->post_id, Release_Scan::PENDING_META_KEY, true ) );
	}

	/**
	 * An update is compared against the live version, and its findings are announced once the scanner reports them.
	 */
	public function test_update_is_scanned_against_the_live_version_and_its_findings_announced(): void {
		$scan = $this->dispatch_scan();

		$this->assertSame( 'theme', $scan['subject_type'] );
		$this->assertSame( 'https://downloads.wordpress.org/theme/fixture-release-scan.1.1.zip', $scan['current_zip_url'] );
		$this->assertSame( '1.0', $scan['previous_version'] );
		$this->assertSame( 'https://downloads.wordpress.org/theme/fixture-release-scan.1.0.zip', $scan['previous_zip_url'] );

		$this->report_finding( $scan );

		$this->assertArrayHasKey( '18c5a24a9bfd7b3245ed2c23e49a0c88', get_post_meta( $this->post_id, Release_Scan::NOTIFIED_META_KEY, true ) );
	}

	/**
	 * A theme that was never live is scanned as a whole, and its findings are recorded without an announcement.
	 */
	public function test_new_theme_is_scanned_whole_and_its_findings_not_announced(): void {
		update_post_meta( $this->post_id, '_status', array( '1.1' => 'new' ) );
		delete_post_meta( $this->post_id, '_live_version' );

		$scan = $this->dispatch_scan();

		$this->assertNull( $scan['previous_version'] );
		$this->assertNull( $scan['previous_zip_url'] );

		$this->report_finding( $scan );

		$this->assertSame( '', get_post_meta( $this->post_id, Release_Scan::NOTIFIED_META_KEY, true ) );
	}

	/**
	 * A version that is live by the time it is scanned is compared against the version it replaced.
	 */
	public function test_live_version_is_scanned_against_the_version_it_replaced(): void {
		update_post_meta( $this->post_id, '_last_live_version', '1.0' );
		update_post_meta( $this->post_id, '_live_version', '1.1' );

		$scan = $this->dispatch_scan();

		$this->assertSame( '1.0', $scan['previous_version'] );
		$this->assertSame( 'https://downloads.wordpress.org/theme/fixture-release-scan.1.0.zip', $scan['previous_zip_url'] );
	}
}
