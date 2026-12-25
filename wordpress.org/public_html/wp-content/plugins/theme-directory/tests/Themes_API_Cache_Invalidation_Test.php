<?php
/**
 * Tests that saving a theme invalidates the cached Themes API responses.
 *
 * The API endpoint in api.wordpress.org/public_html/themes/info/1.0/response-cache.php serves cached
 * responses for as long as the `last_changed` time of the posts stays the same.
 *
 * @package theme-directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

/**
 * Covers the writes that change an API response.
 *
 * @group themes-api
 */
class Themes_API_Cache_Invalidation_Test extends TestCase {

	/**
	 * The ID of the package.
	 *
	 * @var int
	 */
	protected int $post_id;

	/**
	 * Creates a package with a live version.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->post_id = wp_insert_post(
			array(
				'post_type'   => 'repopackage',
				'post_status' => 'publish',
				'post_title'  => 'Test Theme',
				'post_name'   => 'test-theme-' . uniqid(),
				'post_author' => 1,
			)
		);

		add_post_meta( $this->post_id, '_status', array( '1.0' => 'live' ) );
		add_post_meta( $this->post_id, '_screenshot', array( '1.0' => 'screenshot.png' ) );

		// Approving a version talks to other servers and emails the author.
		remove_action( 'wporg_themes_update_version_live', 'wporg_themes_approve_version', 10 );
		remove_action( 'wporg_themes_update_version_live', 'wporg_themes_glotpress_import', 100 );
	}

	/**
	 * Removes the package and restores the hooks.
	 */
	protected function tearDown(): void {
		add_action( 'wporg_themes_update_version_live', 'wporg_themes_approve_version', 10, 3 );
		add_action( 'wporg_themes_update_version_live', 'wporg_themes_glotpress_import', 100, 2 );

		remove_filter( 'before_delete_post', 'wporg_theme_no_delete_repopackage' );
		wp_delete_post( $this->post_id, true );
		add_filter( 'before_delete_post', 'wporg_theme_no_delete_repopackage' );

		parent::tearDown();
	}

	/**
	 * Changing only metadata, without saving the post, counts as a change.
	 *
	 * @dataProvider data_meta
	 *
	 * @param string $key   The meta key.
	 * @param mixed  $value The new value.
	 */
	public function test_metadata_change_updates_last_changed( $key, $value ): void {
		$before = wp_cache_get_last_changed( 'posts' );

		update_post_meta( $this->post_id, $key, $value );

		$this->assertNotSame( $before, wp_cache_get_last_changed( 'posts' ) );
	}

	/**
	 * Metadata that changes an API response.
	 *
	 * @return array[]
	 */
	public static function data_meta(): array {
		return array(
			'status'          => array( '_status', array( '1.0' => 'old' ) ),
			'active installs' => array( '_active_installs', 1000 ),
			'popularity'      => array( '_popularity', 1.5 ),
			'requires'        => array( '_requires', array( '1.0' => '6.0' ) ),
		);
	}

	/**
	 * The status is written after the actions have run. A response that is cached in between has the
	 * old version, so the time has to change again once the status is written.
	 */
	public function test_status_is_covered_when_a_response_is_cached_before_it_is_written(): void {
		$during  = null;
		$version = null;
		$capture = function () use ( &$during, &$version ) {
			// Approving a version saves the post at this point.
			wp_update_post(
				array(
					'ID'           => $this->post_id,
					'post_content' => 'New description',
				)
			);

			$during  = wp_cache_get_last_changed( 'posts' );
			$version = wporg_themes_query_api(
				'theme_information',
				array(
					'slug'   => get_post( $this->post_id )->post_name,
					'fields' => array( 'downloaded' => false ), // The table with the download counts is not in the test database.
				)
			)->version;
		};

		add_action( 'wporg_themes_update_version_live', $capture );
		wporg_themes_update_version_status( $this->post_id, '2.0', 'live' );
		remove_action( 'wporg_themes_update_version_live', $capture );

		$this->assertSame( '1.0', (string) $version );
		$this->assertNotSame( $during, wp_cache_get_last_changed( 'posts' ) );
		$this->assertSame( '2.0', (string) ( new WPORG_Themes_Repo_Package( $this->post_id ) )->latest_version() );
	}
}
