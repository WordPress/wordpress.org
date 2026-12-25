<?php
/**
 * Tests which uploaded ZIPs the daily cleanup job deletes.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Jobs\ZIP_Cleanup;

/**
 * The job deletes files that can't be restored, so each status a plugin can have is covered.
 *
 * @group jobs
 */
#[Group( 'jobs' )]
class Zip_Cleanup_Test extends TestCase {

	/**
	 * IDs of the posts a test created.
	 *
	 * @var int[]
	 */
	private array $post_ids = array();

	/**
	 * Callback a test hooked to the deletion of an attachment.
	 *
	 * @var callable|null
	 */
	private $on_delete = null;

	/**
	 * Removes everything the test created.
	 */
	protected function tearDown(): void {
		if ( $this->on_delete ) {
			remove_action( 'delete_attachment', $this->on_delete );
			$this->on_delete = null;
		}

		wp_cache_flush();
		foreach ( $this->post_ids as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$this->post_ids = array();

		parent::tearDown();
	}

	/**
	 * Creates a post without running the plugin status transitions, which would record today's date.
	 *
	 * @param array $data Post fields.
	 * @param array $meta Post meta.
	 * @return int The post ID.
	 */
	private function create_post( array $data, array $meta = array() ): int {
		global $wpdb;

		$wpdb->insert( $wpdb->posts, $data );
		$post_id          = (int) $wpdb->insert_id;
		$this->post_ids[] = $post_id;

		foreach ( $meta as $key => $value ) {
			add_post_meta( $post_id, $key, $value );
		}

		return $post_id;
	}

	/**
	 * Creates a plugin.
	 *
	 * @param string $status The plugin's status.
	 * @param array  $dates  How many days ago each date was recorded, by meta key.
	 * @return int The post ID.
	 */
	private function create_plugin( string $status, array $dates = array() ): int {
		$meta = array( '_submitted_zip_size' => 100 );
		foreach ( $dates as $key => $days ) {
			$time         = time() - $days * DAY_IN_SECONDS;
			$meta[ $key ] = 'plugin_closed_date' === $key ? gmdate( 'Y-m-d H:i:s', $time ) : $time;
		}

		return $this->create_post(
			array(
				'post_type'   => 'plugin',
				'post_status' => $status,
			),
			$meta
		);
	}

	/**
	 * Creates a ZIP attachment.
	 *
	 * @param int $parent_id The post it is attached to.
	 * @param int $days      How many days ago it was uploaded.
	 * @return int The post ID.
	 */
	private function create_zip( int $parent_id, int $days = 500 ): int {
		$date = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		return $this->create_post(
			array(
				'post_type'         => 'attachment',
				'post_status'       => 'inherit',
				'post_mime_type'    => 'application/zip',
				'post_parent'       => $parent_id,
				'post_date'         => $date,
				'post_date_gmt'     => $date,
				'post_modified'     => $date,
				'post_modified_gmt' => $date,
			)
		);
	}

	/**
	 * Whether a post is still in the database.
	 *
	 * @param int $post_id The post ID.
	 * @return bool
	 */
	private function exists( int $post_id ): bool {
		global $wpdb;

		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE ID = %d", $post_id ) );
	}

	/**
	 * A ZIP is deleted only when the plugin's status and dates allow it.
	 *
	 * @dataProvider data_plugins
	 *
	 * @param string $status  The plugin's status.
	 * @param array  $dates   How many days ago each date was recorded, by meta key.
	 * @param bool   $deleted Whether the ZIP should be deleted.
	 */
	#[DataProvider( 'data_plugins' )]
	public function test_deletes_only_expired_zips( string $status, array $dates, bool $deleted ): void {
		$plugin_id = $this->create_plugin( $status, $dates );
		$zip_ids   = array( $this->create_zip( $plugin_id ), $this->create_zip( $plugin_id ) );
		$recent_id = $this->create_zip( $plugin_id, 5 );

		wp_cache_flush();
		ZIP_Cleanup::cron_trigger();

		foreach ( $zip_ids as $zip_id ) {
			$this->assertSame( ! $deleted, $this->exists( $zip_id ) );
		}
		$this->assertTrue( $this->exists( $recent_id ), 'A recent upload is always kept.' );
		$this->assertSame( $deleted ? '' : '100', get_post_meta( $plugin_id, '_submitted_zip_size', true ) );
	}

	/**
	 * Plugins by status and dates.
	 *
	 * @return array
	 */
	public static function data_plugins(): array {
		return array(
			'new'                         => array( 'new', array(), false ),
			'pending, once approved'      => array( 'pending', array( '_approved' => 800 ), false ),
			'draft, once rejected'        => array( 'draft', array( '_rejected' => 800 ), false ),
			'approved, waiting'           => array( 'approved', array( '_approved' => 200 ), false ),
			'approved, abandoned'         => array( 'approved', array( '_approved' => 400 ), true ),
			'published recently'          => array(
				'publish',
				array(
					'_approved' => 200,
					'_publish'  => 50,
				),
				false,
			),
			'published long ago'          => array(
				'publish',
				array(
					'_approved' => 200,
					'_publish'  => 100,
				),
				true,
			),
			'published without a date'    => array( 'publish', array(), false ),
			'published before the cutoff' => array( 'publish', array( '_publish' => 3650 ), false ),
			'closed recently'             => array(
				'closed',
				array(
					'_publish'           => 400,
					'plugin_closed_date' => 10,
				),
				false,
			),
			'closed long ago'             => array(
				'closed',
				array(
					'_publish'           => 400,
					'plugin_closed_date' => 100,
				),
				true,
			),
			'reopened recently'           => array(
				'publish',
				array(
					'_approved' => 400,
					'_publish'  => 10,
				),
				false,
			),
			'rejected recently'           => array( 'rejected', array( '_rejected' => 10 ), false ),
			'rejected long ago'           => array( 'rejected', array( '_rejected' => 100 ), true ),
		);
	}

	/**
	 * ZIPs that don't belong to a plugin are not the job's to delete.
	 */
	public function test_keeps_zips_without_a_plugin(): void {
		$page_id = $this->create_post(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			),
			array( '_publish' => time() - 400 * DAY_IN_SECONDS )
		);

		$zip_ids = array( $this->create_zip( 0 ), $this->create_zip( $page_id ), $this->create_zip( 999999999 ) );

		wp_cache_flush();
		ZIP_Cleanup::cron_trigger();

		foreach ( $zip_ids as $zip_id ) {
			$this->assertTrue( $this->exists( $zip_id ) );
		}
	}

	/**
	 * A plugin that is closed while the job runs keeps its ZIP, even if it was loaded before that.
	 */
	public function test_keeps_zip_of_plugin_closed_during_the_run(): void {
		$zips = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$plugin_id          = $this->create_plugin( 'publish', array( '_publish' => 400 ) );
			$zips[ $plugin_id ] = $this->create_zip( $plugin_id );
		}

		// Written straight to the database, as another process would: this one's runtime cache isn't told.
		$closed_id       = 0;
		$this->on_delete = static function ( $attachment_id ) use ( $zips, &$closed_id ) {
			global $wpdb;

			if ( $closed_id ) {
				return;
			}

			$closed_id = array_key_first( array_diff( $zips, array( $attachment_id ) ) );
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $closed_id,
					'meta_key'   => 'plugin_closed_date', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => gmdate( 'Y-m-d H:i:s' ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
		};
		add_action( 'delete_attachment', $this->on_delete );

		wp_cache_flush();
		ZIP_Cleanup::cron_trigger();

		$this->assertNotSame( 0, $closed_id );
		foreach ( $zips as $plugin_id => $zip_id ) {
			$this->assertSame( $plugin_id === $closed_id, $this->exists( $zip_id ) );
		}
	}

	/**
	 * Skipping ZIPs doesn't take queries for each of them.
	 */
	public function test_skipped_zips_are_checked_in_batches(): void {
		global $wpdb;

		for ( $i = 0; $i < 30; $i++ ) {
			$this->create_zip( $this->create_plugin( 'publish', array( '_publish' => 10 ) ) );
		}

		wp_cache_flush();
		wp_load_alloptions();
		$before = $wpdb->num_queries;
		ZIP_Cleanup::cron_trigger();

		$this->assertLessThan( 10, $wpdb->num_queries - $before );
	}
}
