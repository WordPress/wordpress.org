<?php
/**
 * Tests for the internal endpoint that updates plugin stats.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use WordPressdotorg\Plugin_Directory\API\Routes\Internal_Stats;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;

/**
 * Tests that the endpoint stores the right stats, and only writes the ones that changed.
 *
 * @group api
 */
#[Group( 'api' )]
class Internal_Stats_Test extends WP_UnitTestCase {

	/**
	 * The meta writes seen during the last update_stats() call, as "post ID:meta key".
	 *
	 * @var string[]
	 */
	private array $writes = array();

	/**
	 * Log the meta writes.
	 */
	public function set_up(): void {
		parent::set_up();

		$log = function ( $meta_id, $post_id, $meta_key ) {
			$this->writes[] = "$post_id:$meta_key";
		};
		add_action( 'added_post_meta', $log, 10, 3 );
		add_action( 'updated_post_meta', $log, 10, 3 );
	}

	/**
	 * Stats are created when missing, zeros included, and sending them again does nothing.
	 */
	public function test_creates_missing_stats_then_leaves_them_alone(): void {
		$popular = $this->create_plugin( 'popular' );
		$unused  = $this->create_plugin( 'unused' );

		$stats = array(
			'popular' => array(
				'active_installs'          => 1234,
				'usage'                    => array( '0.0' => 10 ),
				'support_threads'          => 3,
				'support_threads_resolved' => '2',
				'unknown'                  => 5,
			),
			'unused'  => array(
				'active_installs' => 0,
				'support_threads' => 0,
			),
		);

		$this->assertCount( 8, $this->update_stats( $stats ) );
		$this->assertSame( array( '1234' ), get_post_meta( $popular, '_active_installs', false ) );
		$this->assertSame( array( '1000' ), get_post_meta( $popular, 'active_installs', false ) );
		$this->assertSame( array( array( '0.0' => 100.0 ) ), get_post_meta( $popular, 'usage', false ) );
		$this->assertSame( array( '3' ), get_post_meta( $popular, 'support_threads', false ) );
		$this->assertSame( array( '2' ), get_post_meta( $popular, 'support_threads_resolved', false ) );
		$this->assertSame( array(), get_post_meta( $popular, 'unknown', false ) );
		$this->assertSame( array( '0' ), get_post_meta( $unused, '_active_installs', false ) );
		$this->assertSame( array( '0' ), get_post_meta( $unused, 'active_installs', false ) );
		$this->assertSame( array( '0' ), get_post_meta( $unused, 'support_threads', false ) );

		$attempts = 0;
		$count    = function () use ( &$attempts ) {
			++$attempts;
		};
		add_action( 'update_post_meta', $count );

		$this->assertSame( array(), $this->update_stats( $stats ) );
		$this->assertSame( 0, $attempts );
	}

	/**
	 * Only the stats that changed are written, whatever the status of the plugin.
	 */
	public function test_writes_only_what_changed(): void {
		$plugin = $this->create_plugin( 'changed' );
		$closed = $this->create_plugin( 'closed-plugin', 'closed' );
		$this->update_stats(
			array(
				'changed'       => array( 'active_installs' => 1234 ),
				'closed-plugin' => array( 'active_installs' => 1234 ),
			)
		);

		$this->assertSame(
			array( "$plugin:_active_installs", "$closed:_active_installs", "$closed:active_installs" ),
			$this->update_stats(
				array(
					'changed'       => array( 'active_installs' => 1235 ),
					'closed-plugin' => array( 'active_installs' => 2000 ),
					'not-a-plugin'  => array( 'active_installs' => 5 ),
				)
			)
		);
		$this->assertSame( '1235', get_post_meta( $plugin, '_active_installs', true ) );
		$this->assertSame( '2000', get_post_meta( $closed, 'active_installs', true ) );
	}

	/**
	 * Duplicate meta rows are brought in line, even when the first one is right.
	 */
	public function test_corrects_duplicate_rows(): void {
		$plugin = $this->create_plugin( 'duplicate-meta' );
		add_post_meta( $plugin, 'support_threads', 1 );
		add_post_meta( $plugin, 'support_threads', 5 );

		$this->update_stats( array( 'duplicate-meta' => array( 'support_threads' => 1 ) ) );

		$this->assertSame( array( '1', '1' ), get_post_meta( $plugin, 'support_threads', false ) );
	}

	/**
	 * Input without usable slugs is accepted, and changes nothing.
	 */
	public function test_ignores_input_without_slugs(): void {
		$this->create_plugin( 'bystander' );

		foreach ( array( array(), array( '' => array( 'active_installs' => 5 ) ) ) as $input ) {
			$this->assertSame( array(), $this->update_stats( $input ) );
		}
	}

	/**
	 * When loading a batch fails, plugins are looked up individually, and keep their usage stats.
	 */
	public function test_failed_batch_queries_lose_nothing(): void {
		global $wpdb;

		$plugins = array( $this->create_plugin( 'first' ), $this->create_plugin( 'second' ) );
		foreach ( $plugins as $plugin ) {
			update_post_meta( $plugin, 'version', '1.5' );
		}

		// The lookup of the plugins fails, then that of their meta.
		foreach ( array( "post_name IN ('first'", 'post_id IN (' . implode( ',', $plugins ) ) as $i => $needle ) {
			$failed = 0;
			$break  = function ( $query ) use ( $needle, &$failed ) {
				if ( ! str_contains( $query, $needle ) ) {
					return $query;
				}

				++$failed;
				return 'SELECT broken FROM';
			};
			add_filter( 'query', $break );

			$suppress = $wpdb->suppress_errors();
			$this->update_stats(
				array_fill_keys(
					array( 'first', 'second' ),
					array(
						'support_threads' => 7 + $i,
						'usage'           => array( '1.5' => 10 ),
					)
				)
			);
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );

			$this->assertSame( 1, $failed, "Failed: $needle" );
			foreach ( $plugins as $plugin ) {
				$this->assertSame( array( (string) ( 7 + $i ) ), get_post_meta( $plugin, 'support_threads', false ) );
				$this->assertSame( array( '1.5' => 100.0 ), get_post_meta( $plugin, 'usage', true ) );
			}
		}
	}

	/**
	 * Plugins past the first batch of 100 are updated, without queries for each.
	 */
	public function test_loads_plugins_in_batches(): void {
		global $wpdb;

		$plugins = array();
		$stats   = array();
		for ( $i = 0; $i < 101; $i++ ) {
			$plugins[]             = $this->create_plugin( "batched-$i" );
			$stats[ "batched-$i" ] = array( 'active_installs' => 100 + $i );
		}
		$this->update_stats( $stats );

		foreach ( $plugins as $i => $plugin ) {
			$this->assertSame( (string) ( 100 + $i ), get_post_meta( $plugin, '_active_installs', true ) );
		}

		$queries = $wpdb->num_queries;
		$this->assertSame( array(), $this->update_stats( $stats ) );
		$this->assertLessThan( 10, $wpdb->num_queries - $queries );
	}

	/**
	 * Send stats to the endpoint, with a cold cache.
	 *
	 * @param array $plugins The stats, keyed by plugin slug.
	 * @return string[] The meta writes it made, as "post ID:meta key".
	 */
	private function update_stats( array $plugins ): array {
		wp_cache_flush();
		$this->writes = array();

		$request = new WP_REST_Request( 'POST', '/plugins/v1/update-stats' );
		$request->set_body_params( array( 'plugins' => $plugins ) );

		// The constructor registers the routes, which is only allowed while the REST API loads.
		$endpoint = ( new ReflectionClass( Internal_Stats::class ) )->newInstanceWithoutConstructor();
		$this->assertTrue( $endpoint->bulk_update_stats( $request ) );

		return $this->writes;
	}

	/**
	 * Create a plugin.
	 *
	 * @param string $slug   The plugin slug.
	 * @param string $status The post status.
	 * @return int The post ID.
	 */
	private function create_plugin( string $slug, string $status = 'publish' ): int {
		$plugin = Plugin_Directory::create_plugin_post(
			array(
				'post_name'   => $slug,
				'post_status' => $status,
			)
		);
		$this->assertInstanceOf( WP_Post::class, $plugin );

		return $plugin->ID;
	}
}
