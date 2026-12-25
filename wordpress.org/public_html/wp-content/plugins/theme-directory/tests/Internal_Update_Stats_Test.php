<?php
/**
 * Tests for the internal endpoint that updates theme stats.
 *
 * @package theme-directory
 */

use WordPressdotorg\Theme_Directory\Rest_API\Internal;

/**
 * Tests that the endpoint stores the right stats, and only writes the ones that changed.
 *
 * @group rest-api
 */
class Internal_Update_Stats_Test extends WP_UnitTestCase {

	/**
	 * The meta writes seen during the last update_stats() call, as "post ID:meta key".
	 *
	 * @var string[]
	 */
	private $writes = array();

	/**
	 * Load the REST routes, and log the meta writes.
	 */
	public function set_up() {
		parent::set_up();

		rest_get_server();

		$log = function ( $meta_id, $post_id, $meta_key ) {
			$this->writes[] = "$post_id:$meta_key";
		};
		add_action( 'added_post_meta', $log, 10, 3 );
		add_action( 'updated_post_meta', $log, 10, 3 );
	}

	/**
	 * Stats are created when missing, zeros included, and sending them again does nothing.
	 */
	public function test_creates_missing_stats_then_leaves_them_alone() {
		$popular = $this->create_theme( 'popular' );
		$unused  = $this->create_theme( 'unused' );

		$stats = array(
			'popular' => array(
				'active_installs' => 1234,
				'popularity'      => 0.1234567891,
				'Some Stat'       => '4.50',
			),
			'unused'  => array(
				'active_installs' => 0,
				'popularity'      => 0,
			),
		);

		$this->assertCount( 5, $this->update_stats( $stats ) );
		$this->assertSame( array( '1000' ), get_post_meta( $popular, '_active_installs', false ) );
		$this->assertSame( array( '0.1234567891' ), get_post_meta( $popular, '_popularity', false ) );
		$this->assertSame( array( '4.5' ), get_post_meta( $popular, '_somestat', false ) );
		$this->assertSame( array( '0' ), get_post_meta( $unused, '_active_installs', false ) );
		$this->assertSame( array( '0' ), get_post_meta( $unused, '_popularity', false ) );

		$attempts = 0;
		$count    = function () use ( &$attempts ) {
			++$attempts;
		};
		add_action( 'update_post_meta', $count );

		$this->assertSame( array(), $this->update_stats( $stats ) );
		$this->assertSame( 0, $attempts );
	}

	/**
	 * Only the stats that changed are written.
	 */
	public function test_writes_only_what_changed() {
		$theme = $this->create_theme( 'changed' );
		$this->update_stats(
			array(
				'changed' => array(
					'active_installs' => 1234,
					'popularity'      => 1.5,
				),
			)
		);

		$this->assertSame(
			array( "$theme:_popularity" ),
			$this->update_stats(
				array(
					'changed'     => array(
						'active_installs' => 1235,
						'popularity'      => 1.6,
					),
					'not-a-theme' => array( 'active_installs' => 5 ),
				)
			)
		);
		$this->assertSame( '1.6', get_post_meta( $theme, '_popularity', true ) );
	}

	/**
	 * Themes that are not public, or were not updated for years, are found in one go too.
	 */
	public function test_updates_delisted_suspended_and_old_themes() {
		global $wpdb;

		$themes = array(
			$this->create_theme( 'delisted-theme', 'delist' ),
			$this->create_theme( 'suspended-theme', 'suspend' ),
			$this->create_theme( 'old-theme' ),
		);
		$wpdb->update( $wpdb->posts, array( 'post_modified' => '2015-01-01 00:00:00' ), array( 'ID' => $themes[2] ) );

		$stats = array_fill_keys( array( 'delisted-theme', 'suspended-theme', 'old-theme' ), array( 'active_installs' => 50 ) );
		$this->update_stats( $stats );
		foreach ( $themes as $theme ) {
			$this->assertSame( '50', get_post_meta( $theme, '_active_installs', true ) );
		}

		$queries = $wpdb->num_queries;
		$this->update_stats( $stats );
		$this->assertSame( 3, $wpdb->num_queries - $queries );
	}

	/**
	 * A numeric slug is a slug, not the ID of some other theme.
	 */
	public function test_numeric_slug_is_not_a_post_id() {
		$bystander = $this->create_theme( 'bystander' );
		$numeric   = $this->create_theme( (string) $bystander );

		$this->update_stats( array( $bystander => array( 'active_installs' => 50 ) ) );

		$this->assertSame( array( '50' ), get_post_meta( $numeric, '_active_installs', false ) );
		$this->assertSame( array(), get_post_meta( $bystander, '_active_installs', false ) );
	}

	/**
	 * Duplicate meta rows are brought in line, even when the first one is right.
	 */
	public function test_corrects_duplicate_rows() {
		$theme = $this->create_theme( 'duplicate-meta' );
		add_post_meta( $theme, '_popularity', 1 );
		add_post_meta( $theme, '_popularity', 5 );

		$this->update_stats( array( 'duplicate-meta' => array( 'popularity' => 1 ) ) );

		$this->assertSame( array( '1', '1' ), get_post_meta( $theme, '_popularity', false ) );
	}

	/**
	 * When loading a batch fails, themes are looked up individually.
	 */
	public function test_failed_batch_queries_lose_nothing() {
		global $wpdb;

		$themes = array( $this->create_theme( 'first' ), $this->create_theme( 'second' ) );

		// The lookup of the themes fails, then that of their meta.
		foreach ( array( "post_name IN ( 'first'", 'post_id IN (' ) as $i => $needle ) {
			$failed = 0;
			$break  = function ( $query ) use ( $needle, &$failed ) {
				if ( $failed || ! str_contains( $query, $needle ) ) {
					return $query;
				}

				++$failed;
				return 'SELECT broken FROM';
			};
			add_filter( 'query', $break );

			$suppress = $wpdb->suppress_errors();
			$this->update_stats( array_fill_keys( array( 'first', 'second' ), array( 'popularity' => 7 + $i ) ) );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );

			$this->assertSame( 1, $failed, "Failed: $needle" );
			foreach ( $themes as $theme ) {
				$this->assertSame( array( (string) ( 7 + $i ) ), get_post_meta( $theme, '_popularity', false ) );
			}
		}
	}

	/**
	 * Themes past the first batch of 100 are updated, without queries for each.
	 */
	public function test_loads_themes_in_batches() {
		global $wpdb;

		$themes = array();
		$stats  = array();
		for ( $i = 0; $i < 101; $i++ ) {
			$themes[]              = $this->create_theme( "batched-$i" );
			$stats[ "batched-$i" ] = array( 'popularity' => 100 + $i );
		}
		$this->update_stats( $stats );

		foreach ( $themes as $i => $theme ) {
			$this->assertSame( (string) ( 100 + $i ), get_post_meta( $theme, '_popularity', true ) );
		}

		$queries = $wpdb->num_queries;
		$this->assertSame( array(), $this->update_stats( $stats ) );
		$this->assertLessThan( 10, $wpdb->num_queries - $queries );
	}

	/**
	 * Send stats to the endpoint, with a cold cache.
	 *
	 * @param mixed $themes The stats, keyed by theme slug.
	 * @return string[] The meta writes it made, as "post ID:meta key".
	 */
	private function update_stats( $themes ) {
		wp_cache_flush();
		$this->writes = array();

		$request = new WP_REST_Request( 'POST', '/themes/v1/update-stats' );
		$request->set_body_params( array( 'themes' => $themes ) );

		// The constructor registers the routes, which is only allowed while the REST API loads.
		$endpoint = ( new ReflectionClass( Internal::class ) )->newInstanceWithoutConstructor();
		$this->assertTrue( $endpoint->bulk_update_stats( $request ) );

		return $this->writes;
	}

	/**
	 * Create a theme.
	 *
	 * @param string $slug   The theme slug.
	 * @param string $status The post status.
	 * @return int The post ID.
	 */
	private function create_theme( $slug, $status = 'publish' ) {
		return self::factory()->post->create(
			array(
				'post_type'   => 'repopackage',
				'post_name'   => $slug,
				'post_status' => $status,
			)
		);
	}
}
