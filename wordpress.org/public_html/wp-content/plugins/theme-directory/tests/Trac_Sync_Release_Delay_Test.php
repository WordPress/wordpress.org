<?php
/**
 * Tests when an approved theme update is released from the cooldown.
 *
 * The release delay runs from the theme's latest upload, so activity on the
 * Trac ticket, such as a comment, neither extends nor shortens it.
 *
 * @package theme-directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;
use WordPressdotorg\Theme_Directory\Jobs\Trac_Sync;

/**
 * Covers Trac_Sync::release_to_live().
 *
 * @group trac-sync
 */
class Trac_Sync_Release_Delay_Test extends TestCase {

	/**
	 * The Trac ticket the fixture theme's update is on.
	 *
	 * @var int
	 */
	const TICKET_ID = 302500;

	/**
	 * ID of the theme post created during a test.
	 *
	 * @var int
	 */
	protected $post_id = 0;

	/**
	 * The cooldown filter callback, kept so it can be removed again.
	 *
	 * @var callable|null
	 */
	protected $cooldown_callback = null;

	/**
	 * Pins the release cooldown to six hours.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		require_once ABSPATH . WPINC . '/class-IXR.php';

		$this->cooldown_callback = static function (): int {
			return 6 * HOUR_IN_SECONDS;
		};
		add_filter( 'wporg_themes_release_cooldown_delay', $this->cooldown_callback );
	}

	/**
	 * Removes the filter and the theme post the test created.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		remove_filter( 'wporg_themes_release_cooldown_delay', $this->cooldown_callback );
		$this->cooldown_callback = null;

		// The plugin prevents repopackages from being deleted; detach that specific guard while cleaning up.
		remove_filter( 'before_delete_post', 'wporg_theme_no_delete_repopackage' );
		wp_delete_post( $this->post_id, true );
		add_filter( 'before_delete_post', 'wporg_theme_no_delete_repopackage' );

		parent::tearDown();
	}

	/**
	 * Builds a stand-in for `Trac`, the XML-RPC client for themes.trac.wordpress.org.
	 *
	 * It reports one approved ticket and records the tickets that get updated.
	 *
	 * @param int $changed Unix timestamp the ticket last changed at.
	 * @return object
	 */
	protected function create_trac_double( int $changed ): object {
		// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- The double mirrors Trac's signatures.
		return new class( self::TICKET_ID, $changed ) {

			/**
			 * The ticket id and workflow action of every `ticket_update()` call.
			 *
			 * @var array
			 */
			public $updates = array();

			/**
			 * The one ticket Trac knows about.
			 *
			 * @var int
			 */
			protected $ticket_id;

			/**
			 * Unix timestamp the ticket last changed at.
			 *
			 * @var int
			 */
			protected $changed;

			/**
			 * Constructor.
			 *
			 * @param int $ticket_id The one ticket Trac knows about.
			 * @param int $changed   Unix timestamp the ticket last changed at.
			 */
			public function __construct( int $ticket_id, int $changed ) {
				$this->ticket_id = $ticket_id;
				$this->changed   = $changed;
			}

			/**
			 * Returns the approved ticket for any query.
			 *
			 * @param string $search Trac search query.
			 * @return int[]
			 */
			public function ticket_query( string $search ): array {
				return array( $this->ticket_id );
			}

			/**
			 * Returns the ticket in the shape of Trac::ticket_get().
			 *
			 * @param int $id Trac ticket id.
			 * @return array
			 */
			public function ticket_get( int $id ): array {
				return array(
					0        => $id,
					1        => new IXR_Date( $this->changed - DAY_IN_SECONDS ),
					2        => new IXR_Date( $this->changed ),
					3        => array(
						'status' => 'approved',
						'_ts'    => '2026-12-01 12:00:00.000000+00:00',
					),
					'id'     => $id,
					'status' => 'approved',
					'_ts'    => '2026-12-01 12:00:00.000000+00:00',
				);
			}

			/**
			 * Records the update.
			 *
			 * @param int    $id      Ticket number.
			 * @param string $comment Comment.
			 * @param array  $attr    Ticket attributes.
			 * @param bool   $notify  Whether to notify.
			 * @return bool
			 */
			public function ticket_update( int $id, string $comment, array $attr = array(), bool $notify = false ): bool {
				$this->updates[] = array( $id, $attr['action'] ?? '' );

				return true;
			}
		};
		// phpcs:enable Generic.CodeAnalysis.UnusedFunctionParameter
	}

	/**
	 * Creates the theme the approved ticket belongs to.
	 *
	 * @param int[] $upload_ages How many hours ago each of the theme's versions was uploaded, oldest first.
	 * @return void
	 */
	protected function create_theme( array $upload_ages ): void {
		$this->post_id = wp_insert_post(
			array(
				'post_type'   => 'repopackage',
				'post_status' => 'publish',
				'post_title'  => 'Fixture Release Delay',
				'post_name'   => 'fixture-release-delay',
				'post_author' => 1,
			)
		);

		// The sync finds a ticket's theme through this per-version meta.
		add_post_meta( $this->post_id, '_trac_ticket_11', self::TICKET_ID );

		$upload_dates = array();
		foreach ( $upload_ages as $index => $hours ) {
			// Stored in the site's timezone, as current_time( 'mysql' ) writes it on upload.
			$upload_dates[ '1.' . $index ] = wp_date( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS );
		}

		if ( $upload_dates ) {
			update_post_meta( $this->post_id, '_upload_date', $upload_dates );
		}
	}

	/**
	 * The release delay runs from the theme's latest upload.
	 *
	 * @dataProvider data_release_delay
	 *
	 * @param int[] $upload_ages How many hours ago each version was uploaded, oldest first.
	 * @param int   $changed_age How many hours ago the ticket last changed.
	 * @param bool  $released    Whether the update should be released.
	 * @return void
	 */
	public function test_release_delay_runs_from_the_latest_upload( array $upload_ages, int $changed_age, bool $released ): void {
		$this->create_theme( $upload_ages );
		$trac = $this->create_trac_double( time() - $changed_age * HOUR_IN_SECONDS );

		Trac_Sync::release_to_live( $trac );

		$expected = $released ? array( array( self::TICKET_ID, 'new_no_review' ) ) : array();

		$this->assertSame( $expected, $trac->updates );
	}

	/**
	 * Data provider for test_release_delay_runs_from_the_latest_upload().
	 *
	 * @return array<string, array{0: int[], 1: int, 2: bool}>
	 */
	public static function data_release_delay(): array {
		return array(
			'ticket activity after the upload does not extend the delay' => array(
				array( 720, 7 ),
				0,
				true,
			),
			'a newer upload restarts the delay' => array(
				array( 7, 1 ),
				7,
				false,
			),
			'a theme with no upload date falls back to the ticket' => array(
				array(),
				7,
				true,
			),
		);
	}
}
