<?php
/**
 * Tests for which plugins the hourly update API check brings up to date.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Jobs\API_Update_Updater;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;

/**
 * Tests that API_Update_Updater::cron_trigger() updates every plugin with a missing or outdated
 * `update_source` row, and leaves the others alone.
 *
 * @group jobs
 */
#[Group( 'jobs' )]
class API_Update_Check_Test extends TestCase {

	/** Row value that an update always replaces, as the plugins under test have no author header. */
	private const UNTOUCHED = 'untouched';

	/**
	 * Counter to give every test plugin a unique slug.
	 *
	 * @var int
	 */
	private static int $plugin_count = 0;

	/**
	 * The plugins created by the test.
	 *
	 * @var int[]
	 */
	private array $plugin_ids = array();

	/**
	 * Remove the plugins and their rows, as the `update_source` table survives across runs.
	 */
	protected function tearDown(): void {
		global $wpdb;

		foreach ( $this->plugin_ids as $plugin_id ) {
			$wpdb->delete( $wpdb->prefix . 'update_source', array( 'plugin_id' => $plugin_id ) );
			wp_delete_post( $plugin_id, true );
		}

		parent::tearDown();
	}

	/**
	 * Create a plugin and an `update_source` row that matches it.
	 *
	 * @param string $status The post status.
	 * @param array  $row    Row values that differ from the plugin.
	 * @param array  $meta   Post meta, as lists of values by key.
	 * @param string $slug   Optional. The start of the slug.
	 * @return \WP_Post The plugin.
	 */
	private function create_plugin( string $status = 'publish', array $row = array(), array $meta = array(), string $slug = 'update-check-test-' ): \WP_Post {
		global $wpdb;

		$plugin = Plugin_Directory::create_plugin_post(
			array(
				'post_name'   => $slug . ( ++self::$plugin_count ),
				'post_title'  => 'Update Check Test Plugin',
				'post_status' => $status,
			)
		);

		$this->assertInstanceOf( \WP_Post::class, $plugin );
		$this->plugin_ids[] = $plugin->ID;

		$meta += array(
			'version'    => array( '1.0' ),
			'stable_tag' => array( '1.0' ),
		);

		foreach ( $meta as $key => $values ) {
			delete_post_meta( $plugin->ID, $key );

			// Not add_post_meta(), which cannot store NULL.
			foreach ( $values as $value ) {
				$wpdb->insert(
					$wpdb->postmeta,
					array(
						'post_id'    => $plugin->ID,
						'meta_key'   => $key,
						'meta_value' => $value,
					)
				);
			}
		}
		wp_cache_delete( $plugin->ID, 'post_meta' );

		// Leftovers of an earlier run can hold the same ID or slug.
		$wpdb->delete( $wpdb->prefix . 'update_source', array( 'plugin_id' => $plugin->ID ) );
		$wpdb->delete( $wpdb->prefix . 'update_source', array( 'plugin_slug' => $plugin->post_name ) );

		$wpdb->insert(
			$wpdb->prefix . 'update_source',
			$row + array(
				'plugin_id'     => $plugin->ID,
				'plugin_slug'   => $plugin->post_name,
				'available'     => (int) in_array( $status, array( 'publish', 'disabled' ), true ),
				'version'       => '1.0',
				'stable_tag'    => '1.0',
				'plugin_author' => self::UNTOUCHED,
				'meta'          => '',
				'last_updated'  => $plugin->post_modified,
			)
		);

		return $plugin;
	}

	/**
	 * Run the check and report what it did to the row of a plugin.
	 *
	 * A row that was written has to match the plugin, so that a lost or half written row does not pass for an update.
	 *
	 * @param \WP_Post $plugin The plugin.
	 * @return string Either 'untouched', 'updated' or 'removed'.
	 */
	private function run_check( \WP_Post $plugin ): string {
		global $wpdb;

		API_Update_Updater::cron_trigger();

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT plugin_slug, available, version, stable_tag, plugin_author, last_updated, meta FROM {$wpdb->prefix}update_source WHERE plugin_id = %d",
				$plugin->ID
			),
			ARRAY_A
		);

		if ( ! $row ) {
			return 'removed';
		}

		if ( self::UNTOUCHED === $row['plugin_author'] ) {
			return 'untouched';
		}

		if ( 'closed' === $plugin->post_status ) {
			$this->assertStringContainsString( 'closed_at', $row['meta'] );
		}
		unset( $row['meta'] );

		$this->assertSame(
			array(
				'plugin_slug'   => $plugin->post_name,
				'available'     => in_array( $plugin->post_status, array( 'publish', 'disabled' ), true ) ? '1' : '0',
				'version'       => (string) get_post_meta( $plugin->ID, 'version', true ),
				'stable_tag'    => (string) get_post_meta( $plugin->ID, 'stable_tag', true ),
				'plugin_author' => '',
				'last_updated'  => $plugin->post_modified,
			),
			$row
		);

		return 'updated';
	}

	/**
	 * The stored version and stable tag are compared with every value the plugin has for them.
	 *
	 * @param string $expected What should happen to the row.
	 * @param string $served   The value in the row.
	 * @param array  $values   The post meta values.
	 */
	#[DataProvider( 'data_versions' )]
	public function test_version_and_stable_tag( string $expected, string $served, array $values ): void {
		foreach ( array( 'version', 'stable_tag' ) as $key ) {
			$plugin = $this->create_plugin( 'publish', array( $key => $served ), array( $key => $values ) );

			$this->assertSame( $expected, $this->run_check( $plugin ), $key );
		}
	}

	/**
	 * Data provider for test_version_and_stable_tag().
	 *
	 * @return array[]
	 */
	public static function data_versions(): array {
		return array(
			'same'                      => array( 'untouched', '1.0', array( '1.0' ) ),
			'different'                 => array( 'updated', '1.0', array( '1.1' ) ),
			'no meta'                   => array( 'untouched', '1.0', array() ),
			'NULL meta'                 => array( 'untouched', '1.0', array( null ) ),
			'empty meta'                => array( 'updated', '1.0', array( '' ) ),
			'both empty'                => array( 'untouched', '', array( '' ) ),
			'duplicates, all the same'  => array( 'untouched', '1.0', array( '1.0', '1.0' ) ),
			'duplicates, one different' => array( 'updated', '1.0', array( '1.0', '1.1' ) ),
			'other case'                => array( 'untouched', '1.0-Beta', array( '1.0-beta' ) ),
		);
	}

	/**
	 * A value over 128 characters is compared by the part that fits in the row.
	 *
	 * The wpdb class refuses to write such a value, so this looks at the selected plugins and not at the row.
	 */
	public function test_long_version_and_stable_tag(): void {
		$long   = str_repeat( '7', 128 );
		$method = new \ReflectionMethod( API_Update_Updater::class, 'get_out_of_date_plugins' );

		foreach ( array( 'version', 'stable_tag' ) as $key ) {
			$same    = $this->create_plugin( 'publish', array( $key => $long ), array( $key => array( $long . '.1' ) ) );
			$changed = $this->create_plugin( 'publish', array( $key => $long ), array( $key => array( '8' . $long ) ) );
			$slugs   = $method->invoke( null );

			$this->assertNotContains( $same->post_name, $slugs, $key );
			$this->assertContains( $changed->post_name, $slugs, $key );
		}
	}

	/**
	 * A closed plugin needs its closing date in the row, and the reason once it can be shown.
	 *
	 * @param string      $expected What should happen to the row.
	 * @param string|null $days_ago When the plugin was closed. Null for no value, an empty string for no date.
	 * @param string      $row_meta The meta in the row.
	 */
	#[DataProvider( 'data_closed' )]
	public function test_closed_plugin( string $expected, ?string $days_ago, string $row_meta ): void {
		$closed = $days_ago ? gmdate( 'Y-m-d H:i:s', time() - (int) ( (float) $days_ago * DAY_IN_SECONDS ) ) : $days_ago;
		$plugin = $this->create_plugin(
			'closed',
			array( 'meta' => $row_meta ),
			array( 'plugin_closed_date' => array( $closed ) )
		);

		$this->assertSame( $expected, $this->run_check( $plugin ) );
	}

	/**
	 * Data provider for test_closed_plugin().
	 *
	 * @return array[]
	 */
	public static function data_closed(): array {
		return array(
			'no date in the row'                => array( 'updated', '5', '' ),
			'NULL date, no date in the row'     => array( 'untouched', null, '' ),
			'empty date, no date in the row'    => array( 'updated', '', '' ),
			'too recent to need a reason'       => array( 'untouched', '58', 'closed_at' ),
			'old enough to need a reason'       => array( 'updated', '62', 'closed_at' ),
			'old enough, reason already in row' => array( 'untouched', '62', 'closed_at closed_reason' ),
		);
	}

	/**
	 * A row that does not fit the status of the plugin is updated or removed.
	 *
	 * @param string $expected  What should happen to the row.
	 * @param string $status    The post status.
	 * @param int    $available Whether the row says the plugin is available.
	 */
	#[DataProvider( 'data_statuses' )]
	public function test_status( string $expected, string $status, int $available ): void {
		$plugin = $this->create_plugin( $status, array( 'available' => $available ) );

		$this->assertSame( $expected, $this->run_check( $plugin ) );
	}

	/**
	 * Data provider for test_status().
	 *
	 * @return array[]
	 */
	public static function data_statuses(): array {
		return array(
			'published, available'     => array( 'untouched', 'publish', 1 ),
			'published, not available' => array( 'updated', 'publish', 0 ),
			'disabled, available'      => array( 'untouched', 'disabled', 1 ),
			'disabled, not available'  => array( 'updated', 'disabled', 0 ),
			'closed, available'        => array( 'updated', 'closed', 1 ),
			'closed, not available'    => array( 'untouched', 'closed', 0 ),
			'approved, available'      => array( 'removed', 'approved', 1 ),
			'approved, not available'  => array( 'untouched', 'approved', 0 ),
		);
	}

	/**
	 * Only public and closed plugins get a new row.
	 */
	public function test_missing_row(): void {
		global $wpdb;

		foreach ( array(
			'publish'  => 1,
			'disabled' => 1,
			'closed'   => 1,
			'approved' => 0,
			'rejected' => 0,
		) as $status => $expected ) {
			$plugin = $this->create_plugin( $status );
			$wpdb->delete( $wpdb->prefix . 'update_source', array( 'plugin_id' => $plugin->ID ) );

			API_Update_Updater::cron_trigger();

			$rows = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}update_source WHERE plugin_id = %d", $plugin->ID ) );
			$this->assertSame( $expected, (int) $rows, $status );
		}
	}

	/**
	 * A plugin modified after its row was written is updated.
	 */
	public function test_modified_plugin(): void {
		$plugin = $this->create_plugin( 'publish', array( 'last_updated' => '2020-01-01 00:00:00' ) );

		$this->assertSame( 'updated', $this->run_check( $plugin ) );
	}

	/**
	 * A slug with encoded characters is found and updated like any other.
	 */
	public function test_non_latin_slug(): void {
		$plugin = $this->create_plugin( 'publish', array(), array( 'version' => array( '1.1' ) ), '插件-' );

		$this->assertStringStartsWith( '%e6', $plugin->post_name );
		$this->assertSame( 'updated', $this->run_check( $plugin ) );
	}
}
