<?php
/**
 * Tests for copying download counts to plugin meta.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Jobs\Meta_Sync;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;

/**
 * Tests that Meta_Sync::sync_downloads() stores the count of plugins that have none yet, or whose
 * stored count is more than 10 behind.
 *
 * @group jobs
 */
#[Group( 'jobs' )]
class Meta_Sync_Downloads_Test extends TestCase {

	/**
	 * Counter to give every test plugin a unique slug.
	 *
	 * @var int
	 */
	private static int $plugin_count = 0;

	/**
	 * The plugins created by the test.
	 *
	 * @var \WP_Post[]
	 */
	private array $plugins = array();

	/**
	 * Remove the plugins and their counts, as the `download_counts` table survives across runs.
	 */
	protected function tearDown(): void {
		global $wpdb;

		foreach ( $this->plugins as $plugin ) {
			$wpdb->delete( PLUGINS_TABLE_PREFIX . 'download_counts', array( 'plugin_slug' => $plugin->post_name ) );
			wp_delete_post( $plugin->ID, true );
		}

		parent::tearDown();
	}

	/**
	 * Create a plugin.
	 *
	 * @param int|null $downloads The current download count. Null for a plugin that was never counted.
	 * @param array    $stored    The `downloads` meta values.
	 * @param string   $slug      Optional. The start of the slug.
	 * @return \WP_Post The plugin.
	 */
	private function create_plugin( ?int $downloads, array $stored, string $slug = 'downloads-test-' ): \WP_Post {
		global $wpdb;

		$plugin = Plugin_Directory::create_plugin_post(
			array(
				'post_name'   => $slug . ( ++self::$plugin_count ),
				'post_title'  => 'Downloads Test Plugin',
				'post_status' => 'publish',
			)
		);

		$this->assertInstanceOf( \WP_Post::class, $plugin );
		$this->plugins[] = $plugin;

		delete_post_meta( $plugin->ID, 'downloads' );

		// Not add_post_meta(), which cannot store NULL.
		foreach ( $stored as $value ) {
			$wpdb->insert(
				$wpdb->postmeta,
				array(
					'post_id'    => $plugin->ID,
					'meta_key'   => 'downloads',
					'meta_value' => $value,
				)
			);
		}
		wp_cache_delete( $plugin->ID, 'post_meta' );

		if ( null !== $downloads ) {
			$wpdb->replace(
				PLUGINS_TABLE_PREFIX . 'download_counts',
				array(
					'plugin_slug' => $plugin->post_name,
					'downloads'   => $downloads,
				)
			);
		}

		return $plugin;
	}

	/**
	 * Run the sync and fetch the `downloads` meta values of a plugin.
	 *
	 * @param \WP_Post $plugin The plugin.
	 * @return array The stored values.
	 */
	private function sync( \WP_Post $plugin ): array {
		global $wpdb;

		( new Meta_Sync() )->sync_downloads();

		// Not get_col(), which returns an empty string as NULL.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = 'downloads' ORDER BY meta_id", $plugin->ID )
		);

		return array_column( $rows, 'meta_value' );
	}

	/**
	 * The stored count is only replaced when it is missing or more than 10 behind.
	 *
	 * @param array    $expected  The stored values after the sync.
	 * @param int|null $downloads The current download count.
	 * @param array    $stored    The stored values before the sync.
	 */
	#[DataProvider( 'data_downloads' )]
	public function test_sync_downloads( array $expected, ?int $downloads, array $stored ): void {
		$this->assertSame( $expected, $this->sync( $this->create_plugin( $downloads, $stored ) ) );
	}

	/**
	 * Data provider for test_sync_downloads().
	 *
	 * @return array[]
	 */
	public static function data_downloads(): array {
		return array(
			'nothing stored'                   => array( array( '100' ), 100, array() ),
			'nothing stored, no downloads'     => array( array( '0' ), 0, array() ),
			'never counted'                    => array( array(), null, array() ),
			'never counted, but stored'        => array( array( '5' ), null, array( '5' ) ),
			'the same'                         => array( array( '100' ), 100, array( '100' ) ),
			'10 behind'                        => array( array( '90' ), 100, array( '90' ) ),
			'11 behind'                        => array( array( '100' ), 100, array( '89' ) ),
			'count went down'                  => array( array( '500' ), 100, array( '500' ) ),
			'empty'                            => array( array( '100' ), 100, array( '' ) ),
			'empty, up to 10 downloads'        => array( array( '' ), 10, array( '' ) ),
			'not a number'                     => array( array( '100' ), 100, array( 'many' ) ),
			'NULL'                             => array( array( null ), 100, array( null ) ),
			'duplicates, none behind'          => array( array( '100', '95' ), 100, array( '100', '95' ) ),
			'duplicates, the last one behind'  => array( array( '100', '100' ), 100, array( '100', '5' ) ),
			'duplicates, NULL and behind'      => array( array( '100', '100' ), 100, array( null, '5' ) ),
			'duplicates, not compared as text' => array( array( '1000', '1000' ), 1000, array( '1000', '9' ) ),
		);
	}

	/**
	 * A slug with encoded characters is matched with its count.
	 */
	public function test_non_latin_slug(): void {
		$plugin = $this->create_plugin( 100, array( '5' ), '插件-' );

		$this->assertStringStartsWith( '%e6', $plugin->post_name );
		$this->assertSame( array( '100' ), $this->sync( $plugin ) );
	}
}
