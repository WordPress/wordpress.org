<?php
/**
 * Tests what SVN::export() leaves on disk.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Tools\Filesystem;
use WordPressdotorg\Plugin_Directory\Tools\SVN;

/**
 * Exports from a local repository, so the client decides what lands on disk.
 *
 * @group svn
 */
class SVN_Export_Test extends TestCase {

	/**
	 * Directory holding the repository, the export and the symlink target.
	 *
	 * @var string
	 */
	protected string $dir = '';

	/**
	 * URL of the fixture repository.
	 *
	 * @var string
	 */
	protected string $url = '';

	// phpcs:disable WordPress.WP.AlternativeFunctions -- WP_Filesystem cannot create the symlinks this fixture is made of.

	/**
	 * Imports a tag holding a symlink, a tag that is itself a symlink, and a file next to them.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->dir = sys_get_temp_dir() . '/' . uniqid( 'svn-export-', true );
		mkdir( "{$this->dir}/outside", 0777, true );
		mkdir( "{$this->dir}/tree/tags/1.0", 0777, true );

		$this->assertNotFalse( file_put_contents( "{$this->dir}/tree/tags/1.0/plugin.php", '<?php' ) );
		$this->assertNotFalse( file_put_contents( "{$this->dir}/tree/tags/.9", 'file' ) );
		$this->assertTrue( symlink( "{$this->dir}/outside", "{$this->dir}/tree/tags/1.0/linked" ) );
		$this->assertTrue( symlink( "{$this->dir}/outside", "{$this->dir}/tree/tags/0.9" ) );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- The SVN helper cannot create a repository.
		exec( 'svnadmin create ' . escapeshellarg( "{$this->dir}/repo" ) . ' 2>&1', $output, $status );
		$this->assertSame( 0, $status, implode( "\n", $output ) );

		$this->url = "file://{$this->dir}/repo";
		$import    = SVN::import( "{$this->dir}/tree", $this->url, 'Fixture', array( 'username' => 'fixture' ) );
		$this->assertTrue( $import['result'], wp_json_encode( $import['errors'] ) );
	}

	// phpcs:enable WordPress.WP.AlternativeFunctions

	/**
	 * Removes the fixture.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		Filesystem::rmdir( $this->dir );

		parent::tearDown();
	}

	/**
	 * Lists a directory without its dot entries.
	 *
	 * @param string $dir Directory to list.
	 * @return string[] Entry names.
	 */
	protected function entries( string $dir ): array {
		return array_values( array_diff( scandir( $dir ), array( '.', '..' ) ) );
	}

	/**
	 * A directory export keeps its regular files and drops the symlink.
	 *
	 * @return void
	 */
	public function test_directory_export_keeps_only_regular_files(): void {
		$export = SVN::export( "{$this->url}/tags/1.0/", "{$this->dir}/export/" );

		$this->assertTrue( $export['result'] );
		$this->assertSame( array( 'plugin.php' ), $this->entries( "{$this->dir}/export" ) );
	}

	/**
	 * Exporting a path that is not a directory fails and leaves no destination for a retry to land in.
	 *
	 * The second export is the ZIP builder's fallback from `tags/0.x` to `tags/.x`.
	 *
	 * @return void
	 */
	public function test_file_export_leaves_nothing_behind(): void {
		$first  = SVN::export( "{$this->url}/tags/0.9/", "{$this->dir}/export/" );
		$second = SVN::export( "{$this->url}/tags/.9/", "{$this->dir}/export/" );

		$this->assertFalse( $first['result'] );
		$this->assertFalse( $second['result'] );
		$this->assertSame( array( 'outside', 'repo', 'tree' ), $this->entries( $this->dir ) );
		$this->assertSame( array(), $this->entries( "{$this->dir}/outside" ) );
	}
}
