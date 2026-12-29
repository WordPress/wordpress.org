<?php
/**
 * Tests that Filesystem never hands a symlink to its callers.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Tools\Filesystem;

/**
 * Symlinks reach the plugin directory through `svn export`, which materialises `svn:special`
 * entries as real symlinks. `isFile()` and `isDir()` stat the target, so without an explicit
 * check a symlink is listed as whatever it points at and is then read by the caller.
 *
 * @group filesystem
 */
#[Group( 'filesystem' )]
class Filesystem_Symlink_Test extends TestCase {

	/**
	 * Directory holding the tree under test.
	 *
	 * @var string
	 */
	protected string $dir = '';

	/**
	 * Directory outside the tree, holding the targets of the symlinks.
	 *
	 * @var string
	 */
	protected string $outside = '';

	// phpcs:disable WordPress.WP.AlternativeFunctions -- WP_Filesystem cannot create the symlinks this fixture is made of.

	/**
	 * Builds a tree containing one real file, one real directory, and a symlink to each.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->outside = sys_get_temp_dir() . '/' . uniqid( 'fs-outside-', true );
		mkdir( $this->outside );

		// A missing target would leave a dangling symlink, which `isFile()` rejects even without the guard under test.
		$this->assertNotFalse( file_put_contents( $this->outside . '/secret.txt', 'secret' ) );

		$this->dir = sys_get_temp_dir() . '/' . uniqid( 'fs-tree-', true );
		mkdir( $this->dir );
		mkdir( $this->dir . '/real-dir' );
		$this->assertNotFalse( file_put_contents( $this->dir . '/real.txt', 'real' ) );

		// Without these the fixture holds only real entries and every assertion below passes vacuously.
		$this->assertTrue( symlink( $this->outside . '/secret.txt', $this->dir . '/readme.txt' ) );
		$this->assertTrue( symlink( $this->outside, $this->dir . '/linked-dir' ) );
	}

	// phpcs:enable WordPress.WP.AlternativeFunctions

	/**
	 * Removes both fixture roots.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		// `Filesystem::rmdir()` no-ops on the empty string an aborted `setUp()` leaves behind.
		Filesystem::rmdir( $this->dir );
		Filesystem::rmdir( $this->outside );

		parent::tearDown();
	}

	/**
	 * A symlink to a regular file must not be listed as a file.
	 *
	 * @return void
	 */
	public function test_symlinked_file_is_not_listed(): void {
		$files = array_map( 'basename', Filesystem::list_files( $this->dir ) );

		$this->assertContains( 'real.txt', $files );
		$this->assertNotContains( 'readme.txt', $files );
	}

	/**
	 * A symlink matching the caller's pattern must not be returned either — this is the
	 * lookup `Import::find_readme_file()` performs on the SVN export.
	 *
	 * @return void
	 */
	public function test_symlinked_file_is_not_matched_by_pattern(): void {
		$files = Filesystem::list_files( $this->dir, false, '!(?:^|/)readme\.(txt|md)$!i' );

		$this->assertSame( array(), $files );
	}

	/**
	 * A symlink to a directory must not be listed as a directory.
	 *
	 * @return void
	 */
	public function test_symlinked_directory_is_not_listed(): void {
		$dirs = array_map( 'basename', Filesystem::list( $this->dir, 'directories' ) );

		$this->assertContains( 'real-dir', $dirs );
		$this->assertNotContains( 'linked-dir', $dirs );
	}

	/**
	 * Neither symlink survives an unfiltered listing.
	 *
	 * @return void
	 */
	public function test_symlinks_are_absent_from_full_listing(): void {
		$all = array_map( 'basename', Filesystem::list( $this->dir ) );

		sort( $all );
		$this->assertSame( array( 'real-dir', 'real.txt' ), $all );
	}

	/**
	 * An extracted archive holds only its files and directories, with their permissions reset.
	 *
	 * @return void
	 */
	public function test_unzip_keeps_only_files_and_directories(): void {
		$zip_file = $this->outside . '/plugin.zip';

		$zip = new ZipArchive();
		$this->assertTrue( $zip->open( $zip_file, ZipArchive::CREATE ) );
		$zip->addFromString( 'plugin/plugin.php', '<?php' );
		$zip->addFromString( 'plugin/readme.txt', $this->outside . '/secret.txt' );
		$zip->setExternalAttributesName( 'plugin/readme.txt', ZipArchive::OPSYS_UNIX, 0120777 << 16 );
		$zip->addEmptyDir( 'plugin/read-only' );
		$zip->setExternalAttributesName( 'plugin/read-only/', ZipArchive::OPSYS_UNIX, 040555 << 16 );
		$zip->addFromString( 'plugin/read-only/real.txt', 'real' );
		$zip->addFromString( 'plugin/read-only/linked-dir', $this->outside );
		$zip->setExternalAttributesName( 'plugin/read-only/linked-dir', ZipArchive::OPSYS_UNIX, 0120777 << 16 );
		$this->assertTrue( $zip->close() );

		$extracted = Filesystem::unzip( $zip_file, $this->dir . '/extracted' );

		$modes    = array();
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $extracted, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $iterator as $path => $file ) {
			$modes[ substr( $path, strlen( $extracted ) + 1 ) ] = decoct( lstat( $path )['mode'] );
		}
		ksort( $modes );

		$this->assertSame(
			array(
				'plugin'                    => '40755',
				'plugin/plugin.php'         => '100644',
				'plugin/read-only'          => '40755',
				'plugin/read-only/real.txt' => '100644',
			),
			$modes
		);
	}

	/**
	 * Permissions are reset whatever the files are called.
	 *
	 * @return void
	 */
	public function test_unzip_resets_permissions_of_unusual_file_names(): void {
		$names = array( '-rf', '100%.txt', 'a b.txt', 'it\'s "quoted".txt', '{}', '$(id);.txt' );
		$zip   = new ZipArchive();
		$this->assertTrue( $zip->open( $this->outside . '/names.zip', ZipArchive::CREATE ) );
		foreach ( $names as $name ) {
			$zip->addFromString( $name, 'real' );
			$zip->setExternalAttributesName( $name, ZipArchive::OPSYS_UNIX, 0100777 << 16 );
		}
		$this->assertTrue( $zip->close() );

		$extracted = Filesystem::unzip( $this->outside . '/names.zip', $this->dir . '/extracted' );

		foreach ( $names as $name ) {
			$this->assertSame( '100644', decoct( lstat( "{$extracted}/{$name}" )['mode'] ), $name );
		}
	}
}
