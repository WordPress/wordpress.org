<?php
/**
 * Tests for release lookups in the previous versions list.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

namespace WordPressdotorg\Plugin_Directory\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;

use function WordPressdotorg\Plugin_Directory\Theme\the_previous_version_download;

/**
 * Tests that the previous versions list hides unbuilt releases, and loads the release list only once.
 *
 * @group plugin-directory
 */
#[Group( 'plugin-directory' )]
class Previous_Version_Download_Test extends TestCase {

	/**
	 * Counter to give every test plugin a unique slug.
	 *
	 * @var int
	 */
	private static int $plugin_count = 0;

	/**
	 * Load the theme's template tags.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		require_once WP_CONTENT_DIR . '/themes/wporg-plugins-2024/inc/template-tags.php';
	}

	/**
	 * Build a stored release.
	 *
	 * @param string|int $tag     The release tag.
	 * @param string     $version The release version.
	 * @param bool       $built   Whether the ZIPs are built.
	 * @return array The release.
	 */
	private function release( $tag, string $version, bool $built = true ): array {
		return array(
			'tag'                    => $tag,
			'version'                => $version,
			'zips_built'             => $built,
			'confirmations_required' => 1,
		);
	}

	/**
	 * Only the exact tag, or its trunk@ release, is found.
	 */
	public function test_find_release(): void {
		$releases = array(
			$this->release( 'trunk@1.4', '1.4' ),
			$this->release( '1.40', '1.40' ),
			$this->release( '1.4', 'first' ),
			$this->release( '1.4', 'second' ),
			$this->release( 5, '5' ),
			$this->release( 'trunk@2.0', '2.0' ),
			$this->release( 'trunk@3.0', '3.1' ),
		);

		$this->assertSame( 'first', Plugin_Directory::find_release( $releases, '1.4' )['version'] );
		$this->assertSame( '1.40', Plugin_Directory::find_release( $releases, '1.40' )['tag'] );
		$this->assertSame( 5, Plugin_Directory::find_release( $releases, '5' )['tag'] );
		$this->assertSame( 'trunk@2.0', Plugin_Directory::find_release( $releases, '2.0' )['tag'] );
		$this->assertFalse( Plugin_Directory::find_release( $releases, '2.00' ) );
		$this->assertFalse( Plugin_Directory::find_release( $releases, '3.0' ) );
		$this->assertFalse( Plugin_Directory::find_release( array(), '1.4' ) );
	}

	/**
	 * Unbuilt releases are left out, and the release list is read once however many tags there are.
	 */
	public function test_list_reads_releases_once(): void {
		$plugin = Plugin_Directory::create_plugin_post(
			array(
				'post_name'   => 'previous-versions-test-' . ( ++self::$plugin_count ),
				'post_title'  => 'Previous Versions Test Plugin',
				'post_status' => 'publish',
			)
		);
		$this->assertInstanceOf( \WP_Post::class, $plugin );

		update_post_meta( $plugin->ID, 'stable_tag', '3.0' );
		update_post_meta( $plugin->ID, 'tagged_versions', array( '1.0', '1.00', '2.0', '2.1', '2.2', '3.0' ) );
		update_post_meta(
			$plugin->ID,
			'releases',
			array(
				$this->release( '3.0', '3.0' ),
				$this->release( 'trunk@2.1', '2.1', false ),
				$this->release( '2.0', '2.0' ),
				$this->release( '1.00', '1.00', false ),
				$this->release( '1.0', '1.0' ),
			)
		);

		$reads = 0;
		$count = static function ( $value, $post_id, $meta_key ) use ( &$reads ) {
			$reads += (int) ( 'releases' === $meta_key );
			return $value;
		};

		add_filter( 'get_post_metadata', $count, 10, 3 );
		ob_start();
		try {
			the_previous_version_download( $plugin );
		} finally {
			$output = ob_get_clean();
			remove_filter( 'get_post_metadata', $count, 10 );
		}

		preg_match_all( '#<option value="[^"]*">([^<]*)</option>#', $output, $matches );

		$this->assertSame( array( 'Development Version', '2.2', '2.0', '1.0' ), $matches[1] );
		$this->assertSame( 1, $reads );
	}
}
