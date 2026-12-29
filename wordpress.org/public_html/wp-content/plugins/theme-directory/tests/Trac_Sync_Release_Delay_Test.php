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
 * Covers Trac_Sync::release_to_live() and the theme lookup it uses.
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
	 * The ticket an earlier, already live version of the fixture theme was on.
	 *
	 * @var int
	 */
	const OLD_TICKET_ID = 302400;

	/**
	 * ID of the theme post created during a test.
	 *
	 * @var int
	 */
	protected $post_id = 0;

	/**
	 * IDs of further theme posts created during a test.
	 *
	 * @var int[]
	 */
	protected $extra_post_ids = array();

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
		foreach ( array_filter( array( $this->post_id, ...$this->extra_post_ids ) ) as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$this->post_id        = 0;
		$this->extra_post_ids = array();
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

		/**
		 * Trac client double that serves one approved ticket.
		 */
		return new class( self::TICKET_ID, $changed ) {

			/**
			 * The ticket id and workflow action of every `ticket_update()` call.
			 *
			 * @var array
			 */
			public $updates = array();

			/**
			 * The ticket id of every `ticket_get()` call.
			 *
			 * @var int[]
			 */
			public $gets = array();

			/**
			 * The status the ticket is reported to have.
			 *
			 * @var string
			 */
			public $status = 'approved';

			/**
			 * Runs while the ticket is being fetched, if set.
			 *
			 * @var callable|null
			 */
			public $during_get = null;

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
				$this->gets[] = $id;

				if ( $this->during_get ) {
					call_user_func( $this->during_get );
				}

				return array(
					0        => $id,
					1        => new IXR_Date( $this->changed - DAY_IN_SECONDS ),
					2        => new IXR_Date( $this->changed ),
					3        => array(
						'status' => $this->status,
						'_ts'    => '2026-12-01 12:00:00.000000+00:00',
					),
					'id'     => $id,
					'status' => $this->status,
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
	 * @param array[] $uploads Hours since upload and ticket (0 for none) of each version, oldest first.
	 * @return void
	 */
	protected function create_theme( array $uploads ): void {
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
		$ticket_ids   = array();
		foreach ( $uploads as $index => list( $hours, $ticket_id ) ) {
			// Stored in the site's timezone, as current_time( 'mysql' ) writes it on upload.
			$upload_dates[ '1.' . $index ] = wp_date( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS );

			// A failed Trac update leaves the upload date behind but records no ticket.
			if ( $ticket_id ) {
				$ticket_ids[ '1.' . $index ] = $ticket_id;
			}
		}

		if ( $upload_dates ) {
			update_post_meta( $this->post_id, '_upload_date', $upload_dates );
			update_post_meta( $this->post_id, '_ticket_id', $ticket_ids );
		}
	}

	/**
	 * The release delay runs from the latest upload on the ticket.
	 *
	 * @dataProvider data_release_delay
	 *
	 * @param array[] $uploads     Hours since upload and ticket (0 for none) of each version, oldest first.
	 * @param int     $changed_age How many hours ago the ticket last changed.
	 * @param bool    $released    Whether the update should be released.
	 * @return void
	 */
	public function test_release_delay_runs_from_the_latest_upload( array $uploads, int $changed_age, bool $released ): void {
		$this->create_theme( $uploads );
		$trac = $this->create_trac_double( time() - $changed_age * HOUR_IN_SECONDS );

		Trac_Sync::release_to_live( $trac );

		$expected = $released ? array( array( self::TICKET_ID, 'new_no_review' ) ) : array();

		$this->assertSame( $expected, $trac->updates );
	}

	/**
	 * Data provider for test_release_delay_runs_from_the_latest_upload().
	 *
	 * @return array<string, array{0: array[], 1: int, 2: bool}>
	 */
	public static function data_release_delay(): array {
		return array(
			'ticket activity after the upload does not extend the delay' => array(
				array( array( 720, self::OLD_TICKET_ID ), array( 7, self::TICKET_ID ) ),
				0,
				true,
			),
			'a newer upload restarts the delay' => array(
				array( array( 7, self::TICKET_ID ), array( 1, self::TICKET_ID ) ),
				7,
				false,
			),
			'an upload that never reached the ticket does not restart the delay' => array(
				array( array( 7, self::TICKET_ID ), array( 1, 0 ) ),
				7,
				true,
			),
			'a theme with no upload date falls back to the ticket' => array(
				array(),
				7,
				true,
			),
		);
	}

	/**
	 * A ticket still inside the delay is skipped without asking Trac about it.
	 *
	 * @return void
	 */
	public function test_ticket_inside_the_delay_is_not_fetched(): void {
		$this->create_theme( array( array( 1, self::TICKET_ID ) ) );
		$trac = $this->create_trac_double( time() - 7 * HOUR_IN_SECONDS );

		Trac_Sync::release_to_live( $trac );

		$this->assertSame( array(), $trac->gets );
		$this->assertSame( array(), $trac->updates );
	}

	/**
	 * A ticket that was force-released or reopened since the query is left alone.
	 *
	 * @return void
	 */
	public function test_ticket_no_longer_approved_is_not_released(): void {
		$this->create_theme( array( array( 7, self::TICKET_ID ) ) );
		$trac         = $this->create_trac_double( time() );
		$trac->status = 'reopened';

		Trac_Sync::release_to_live( $trac );

		$this->assertSame( array( self::TICKET_ID ), $trac->gets );
		$this->assertSame( array(), $trac->updates );
	}

	/**
	 * A version uploaded by another request while waiting on Trac restarts the delay.
	 *
	 * @return void
	 */
	public function test_upload_while_fetching_the_ticket_restarts_the_delay(): void {
		global $wpdb;

		$this->create_theme( array( array( 7, self::TICKET_ID ) ) );
		$trac             = $this->create_trac_double( time() );
		$trac->during_get = function () use ( $wpdb ): void {
			$dates   = get_post_meta( $this->post_id, '_upload_date', true );
			$tickets = get_post_meta( $this->post_id, '_ticket_id', true );

			$dates['1.1']   = wp_date( 'Y-m-d H:i:s' );
			$tickets['1.1'] = self::TICKET_ID;

			// Written straight to the database, so this request's cached meta stays outdated.
			foreach ( array(
				'_upload_date' => $dates,
				'_ticket_id'   => $tickets,
			) as $key => $value ) {
				$wpdb->update(
					$wpdb->postmeta,
					array( 'meta_value' => maybe_serialize( $value ) ),
					array(
						'post_id'  => $this->post_id,
						'meta_key' => $key,
					)
				);
			}
		};

		Trac_Sync::release_to_live( $trac );

		$this->assertSame( array( self::TICKET_ID ), $trac->gets );
		$this->assertSame( array(), $trac->updates );
	}

	/**
	 * Creates a theme that is only found through its ticket meta.
	 *
	 * @param int    $ticket_id Trac ticket number.
	 * @param string $status    Post status.
	 * @param string $date      Post date.
	 * @return int The post ID.
	 */
	protected function create_theme_with_ticket( int $ticket_id, string $status, string $date ): int {
		$post_id = wp_insert_post(
			array(
				'post_type'   => 'repopackage',
				'post_status' => $status,
				'post_title'  => 'Fixture Ticket ' . $ticket_id . ' ' . $status . ' ' . $date,
				'post_author' => 1,
				'post_date'   => $date,
			)
		);
		add_post_meta( $post_id, '_trac_ticket_10', $ticket_id );
		$this->extra_post_ids[] = $post_id;

		return $post_id;
	}

	/**
	 * Every post status is searched, and the newest theme with the ticket is used.
	 *
	 * @return void
	 */
	public function test_get_theme_ids_uses_the_newest_theme_of_any_status(): void {
		$expected = array();
		foreach ( array( 'publish', 'pending', 'draft', 'trash', 'suspend', 'delist' ) as $index => $status ) {
			$ticket_id = self::TICKET_ID + $index;

			$this->create_theme_with_ticket( $ticket_id, 'publish', '2020-01-01 00:00:00' );
			$expected[ $ticket_id ] = $this->create_theme_with_ticket( $ticket_id, $status, '2021-01-01 00:00:00' );
			$this->create_theme_with_ticket( $ticket_id, 'publish', '2019-01-01 00:00:00' );
		}

		$theme_ids = Trac_Sync::get_theme_ids( array_merge( array_keys( $expected ), array( 999999 ) ) );
		ksort( $theme_ids );
		$this->assertSame( $expected, $theme_ids );

		foreach ( $expected as $ticket_id => $theme_id ) {
			$this->assertSame( $theme_id, Trac_Sync::get_theme_id( $ticket_id ) );
		}
		$this->assertSame( 0, Trac_Sync::get_theme_id( 999999 ) );
	}

	/**
	 * A long list is looked up in full, in a few queries rather than one or more per ticket.
	 *
	 * @return void
	 */
	public function test_get_theme_ids_batches_a_long_list(): void {
		global $wpdb;

		$first = $this->create_theme_with_ticket( self::TICKET_ID, 'publish', '2020-01-01 00:00:00' );
		$last  = $this->create_theme_with_ticket( self::TICKET_ID + 249, 'publish', '2020-01-01 00:00:00' );

		$queries   = $wpdb->num_queries;
		$theme_ids = Trac_Sync::get_theme_ids( range( self::TICKET_ID, self::TICKET_ID + 249 ) );

		$this->assertSame(
			array(
				self::TICKET_ID       => $first,
				self::TICKET_ID + 249 => $last,
			),
			$theme_ids
		);
		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $queries );
	}

	/**
	 * An empty queue, or the `false` a failed Trac query returns, looks nothing up.
	 *
	 * @return void
	 */
	public function test_get_theme_ids_ignores_empty_values(): void {
		global $wpdb;

		$queries = $wpdb->num_queries;

		$this->assertSame( array(), Trac_Sync::get_theme_ids( array() ) );
		$this->assertSame( array(), Trac_Sync::get_theme_ids( array( false ) ) );
		$this->assertSame( $queries, $wpdb->num_queries );
	}
}
