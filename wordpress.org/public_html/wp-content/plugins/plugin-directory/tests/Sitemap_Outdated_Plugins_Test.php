<?php
/**
 * Tests which plugins the sitemap leaves out for being outdated.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;
use WordPressdotorg\Plugin_Directory\Template;

/**
 * The sitemap follows Template::is_plugin_outdated(), with the values loaded in batches.
 */
class Sitemap_Outdated_Plugins_Test extends TestCase {

	/**
	 * Removes the plugins of a test.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Removes the rows the test inserted.
		$wpdb->query( "DELETE pm FROM $wpdb->postmeta pm JOIN $wpdb->posts p ON p.ID = pm.post_id WHERE p.post_name LIKE 'sitemap-test-%'" );
		$wpdb->query( "DELETE FROM $wpdb->posts WHERE post_name LIKE 'sitemap-test-%'" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		wp_cache_flush();

		parent::tearDown();
	}

	/**
	 * Creates a published plugin.
	 *
	 * @param string|null $tested The 'tested' value, null for none.
	 * @return int Plugin ID.
	 */
	private function create_plugin( ?string $tested ): int {
		$id = wp_insert_post(
			array(
				'post_type'         => 'plugin',
				'post_status'       => 'publish',
				'post_title'        => 'Sitemap Test',
				'post_name'         => 'sitemap-test-' . wp_rand(),
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', true ),
			)
		);
		if ( null !== $tested ) {
			update_post_meta( $id, 'tested', $tested );
		}

		return $id;
	}

	/**
	 * Runs the sitemap's check over all test plugins from an ID on, the way Jetpack does.
	 *
	 * @param int $from_id First ID.
	 * @return bool[] Whether each plugin is skipped, by plugin ID.
	 */
	private function get_skipped( int $from_id = 0 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Jetpack passes plain rows from a query like this.
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE post_name LIKE %s AND ID >= %d ORDER BY ID", 'sitemap-test-%', $from_id ) );
		$skipped = array();
		foreach ( $rows as $row ) {
			$skipped[ (int) $row->ID ] = Plugin_Directory::instance()->jetpack_sitemap_skip_post( false, $row );
		}

		return $skipped;
	}

	/**
	 * Current plugins are kept, outdated ones and those without a value are left out.
	 *
	 * @return void
	 */
	public function test_skips_outdated_plugins(): void {
		$current  = $this->create_plugin( (string) Template::get_current_major_wp_version() );
		$outdated = $this->create_plugin( '4.0' );
		$missing  = $this->create_plugin( null );
		$first    = $this->create_plugin( '4.0' );
		add_post_meta( $first, 'tested', (string) Template::get_current_major_wp_version() );

		$this->assertSame(
			array(
				$current  => false,
				$outdated => true,
				$missing  => true,
				$first    => true,
			),
			$this->get_skipped()
		);
	}

	/**
	 * Every plugin gets the same answer as from Template::is_plugin_outdated(), also at the end of a batch.
	 *
	 * @return void
	 */
	public function test_more_than_one_batch(): void {
		global $wpdb;

		$version = (string) Template::get_current_major_wp_version();
		$first   = $this->create_plugin( $version );
		$now     = current_time( 'mysql' );
		$total   = Plugin_Directory::SITEMAP_BATCH_SIZE + 1;
		$posts   = array();
		$meta    = array();
		for ( $i = 1; $i < $total; $i++ ) {
			// Two IDs for each plugin, for gaps.
			$id      = $first + 2 * $i;
			$posts[] = $wpdb->prepare( "( %d, 'plugin', 'publish', %s, 'Sitemap Test', '', '', '', '', '', %s, %s, %s, %s )", $id, "sitemap-test-$i", $now, $now, $now, $now );
			$meta[]  = $wpdb->prepare( "( %d, 'tested', %s )", $id, $i % 3 ? $version : '4.0' );
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above, a post at a time would be slow.
		$wpdb->query( "INSERT INTO $wpdb->posts ( ID, post_type, post_status, post_name, post_title, post_content, post_excerpt, to_ping, pinged, post_content_filtered, post_date, post_date_gmt, post_modified, post_modified_gmt ) VALUES " . implode( ',', $posts ) );
		$wpdb->query( "INSERT INTO $wpdb->postmeta ( post_id, meta_key, meta_value ) VALUES " . implode( ',', $meta ) );
		// phpcs:enable

		$queries = $wpdb->num_queries;
		$skipped = $this->get_skipped( $first );
		$this->assertLessThan( 20, $wpdb->num_queries - $queries );

		$this->assertCount( $total, $skipped );
		foreach ( $skipped as $id => $skip ) {
			$this->assertSame( Template::is_plugin_outdated( $id ), $skip, "Plugin $id" );
		}
	}

	/**
	 * A plugin published while the sitemap is built, and a value changed before the next sitemap, are seen.
	 *
	 * @return void
	 */
	public function test_changes_between_plugins_and_sitemaps(): void {
		$version = (string) Template::get_current_major_wp_version();
		$first   = $this->create_plugin( $version );
		$added   = $this->create_plugin( $version );
		$last    = $this->create_plugin( $version );
		wp_update_post(
			array(
				'ID'          => $added,
				'post_status' => 'draft',
			)
		);

		$check = fn( $id ) => Plugin_Directory::instance()->jetpack_sitemap_skip_post( false, (object) get_post( $id )->to_array() );
		$this->assertFalse( $check( $first ) );
		wp_update_post(
			array(
				'ID'          => $added,
				'post_status' => 'publish',
			)
		);
		$this->assertFalse( $check( $added ) );
		$this->assertFalse( $check( $last ) );

		update_post_meta( $first, 'tested', '4.0' );
		$this->assertTrue( $check( $first ) );

		// The next sitemap starts at the plugin the last one ended with.
		update_post_meta( $first, 'tested', $version );
		$this->assertFalse( $check( $first ) );
	}
}
