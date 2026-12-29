<?php
/**
 * Tests for the language pack command.
 *
 * @package wporg-gp-customizations
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- The tests run without WordPress.

use PHPUnit\Framework\TestCase;
use WordPressdotorg\GlotPress\Customizations\CLI\Language_Pack;

/**
 * Tests how the PO files of language packs get committed to SVN.
 *
 * @covers \WordPressdotorg\GlotPress\Customizations\CLI\Language_Pack
 */
class Test_Language_Pack extends TestCase {

	/**
	 * Directory of the test, with the fake repository.
	 *
	 * @var string
	 */
	private $directory;

	/**
	 * Command under test.
	 *
	 * @var Language_Pack
	 */
	private $command;

	/**
	 * Data of the run.
	 *
	 * @var object
	 */
	private $data;

	/**
	 * Creates an empty repository and a checkout.
	 */
	protected function setUp(): void {
		$this->directory = sys_get_temp_dir() . '/' . uniqid( 'language-pack-', true );
		mkdir( "{$this->directory}/repo", 0777, true );
		mkdir( "{$this->directory}/po" );
		putenv( "FAKE_SVN={$this->directory}" );

		WP_CLI::$output = [];

		$this->command = new Language_Pack();
		$this->data    = (object) [
			'type'             => 'plugin',
			'domain'           => 'hello',
			'version'          => '1.0',
			'svn_checkout'     => "{$this->directory}/checkout",
			'waiting_po_files' => [],
			'single_po_files'  => [],
		];

		exec( 'svn checkout url ' . escapeshellarg( $this->data->svn_checkout ) );
	}

	/**
	 * Removes the directory.
	 */
	protected function tearDown(): void {
		Language_Pack::remove_temp_directory( $this->directory );
	}

	/**
	 * Calls a private method of the command.
	 *
	 * @param string $method  Name of the method.
	 * @param mixed  ...$args Arguments of the method.
	 * @return mixed The return value.
	 */
	private function call( $method, ...$args ) {
		return ( new ReflectionMethod( $this->command, $method ) )->invoke( $this->command, ...$args );
	}

	/**
	 * Commits a PO file for each locale, the way build_language_packs() does.
	 *
	 * @param string[] $locales WordPress locales.
	 * @param string   $content Content of the files, followed by the locale.
	 */
	private function run_locales( $locales, $content = 'new' ) {
		foreach ( $locales as $locale ) {
			$file = "{$this->directory}/po/hello-{$locale}.po";
			file_put_contents( $file, "{$content} {$locale}" );
			$this->data->waiting_po_files[ $locale ] = $file;

			if ( count( $this->data->waiting_po_files ) >= Language_Pack::SVN_BATCH_SIZE ) {
				$this->call( 'commit_waiting_po_files', $this->data );
			}
		}

		$this->call( 'commit_waiting_po_files', $this->data, true );
	}

	/**
	 * Retrieves what is in the repository.
	 *
	 * @return array Content of the PO files, keyed by locale.
	 */
	private function committed() {
		$files = [];
		foreach ( glob( "{$this->directory}/repo/hello/1.0/*/*.po" ) as $file ) {
			$files[ basename( dirname( $file ) ) ] = file_get_contents( $file );
		}

		return $files;
	}

	/**
	 * Retrieves the SVN commands that ran.
	 *
	 * @param string $command Subcommand.
	 * @return string[] The matching lines of the log.
	 */
	private function svn_log( $command ) {
		return array_values( preg_grep( "/^{$command}/", file( "{$this->directory}/log", FILE_IGNORE_NEW_LINES ) ) );
	}

	/**
	 * Retrieves the output of a type.
	 *
	 * @param string $type Name of the WP-CLI method.
	 * @return array The messages.
	 */
	private function output( $type ) {
		return array_column( array_filter( WP_CLI::$output, fn( $line ) => $type === $line[0] ), 1 );
	}

	/**
	 * Names some locales.
	 *
	 * @param int $count How many.
	 * @return string[] The locales.
	 */
	private function locales( $count ) {
		return array_map( fn( $number ) => sprintf( 'l%02d', $number ), range( 1, $count ) );
	}

	/**
	 * A single locale keeps its commit message.
	 */
	public function test_single_locale() {
		$this->run_locales( [ 'de_DE' ] );

		$this->assertSame( [ 'de_DE' => 'new de_DE' ], $this->committed() );
		$this->assertSame( [ 'commit Update PO file for plugin hello 1.0 de_DE.' ], $this->svn_log( 'commit' ) );
		$this->assertSame( [ 'Language pack for de_DE generated.' ], $this->output( 'success' ) );
	}

	/**
	 * Many locales are committed in batches, with the message of a single one for each of them.
	 */
	public function test_batches() {
		$locales = $this->locales( 11 );
		$this->run_locales( $locales );

		$this->assertSame( $locales, array_keys( $this->committed() ) );
		$this->assertCount( 3, $this->svn_log( 'commit' ) );
		$this->assertStringStartsWith(
			'commit Update PO file for plugin hello 1.0 l01. | Update PO file for plugin hello 1.0 l02. | ',
			$this->svn_log( 'commit' )[0]
		);
		$this->assertCount( 11, $this->output( 'success' ) );
		$this->assertCount( 11, WP_CLI::$output );
	}

	/**
	 * A file which another run committed in the meantime isn't overwritten, and doesn't affect other locales.
	 */
	public function test_other_run() {
		mkdir( "{$this->directory}/repo/hello/1.0/l02", 0777, true );
		file_put_contents( "{$this->directory}/repo/hello/1.0/l02/hello-l02.po", 'other run' );
		file_put_contents( "{$this->directory}/reject", 'l02' );

		$this->run_locales( $this->locales( 6 ) );

		$committed = $this->committed();
		$this->assertCount( 6, $committed );
		$this->assertSame( 'other run', $committed['l02'] );
		$this->assertSame( [ 'SVN commit for l02 failed.' ], $this->output( 'warning' ) );
		$this->assertStringContainsString( 'Another run committed', $this->output( 'error_multi_line' )[0][0] );
	}

	/**
	 * A PO file which is missing doesn't affect other locales, and is reported.
	 */
	public function test_missing_file() {
		$locales = $this->locales( 4 );
		foreach ( $locales as $locale ) {
			$this->data->waiting_po_files[ $locale ] = "{$this->directory}/po/hello-{$locale}.po";
			if ( 'l03' !== $locale ) {
				file_put_contents( $this->data->waiting_po_files[ $locale ], $locale );
			}
		}

		$this->call( 'commit_waiting_po_files', $this->data, true );

		$this->assertSame( [ 'l01', 'l02', 'l04' ], array_keys( $this->committed() ) );
		$this->assertSame( [ 'SVN commit for l03 failed.' ], $this->output( 'warning' ) );
	}

	/**
	 * A locale which can't be committed doesn't affect the others.
	 */
	public function test_rejected_locale() {
		file_put_contents( "{$this->directory}/reject", 'l03' );

		$locales = $this->locales( 7 );
		$this->run_locales( $locales );

		$this->assertSame( array_values( array_diff( $locales, [ 'l03' ] ) ), array_keys( $this->committed() ) );
		$this->assertSame( [ 'SVN commit for l03 failed.' ], $this->output( 'warning' ) );
		$this->assertCount( 6, $this->output( 'success' ) );
	}

	/**
	 * Every locale gets committed when the server comes back during the run.
	 */
	public function test_server_comes_back() {
		file_put_contents( "{$this->directory}/failures", '4' );

		$locales = $this->locales( 13 );
		$this->run_locales( $locales );

		$this->assertSame( $locales, array_keys( $this->committed() ) );
		$this->assertSame( [], $this->output( 'warning' ) );
		$this->assertCount( 13, $this->output( 'success' ) );
	}

	/**
	 * Every locale is reported when the server stays down.
	 */
	public function test_server_stays_down() {
		file_put_contents( "{$this->directory}/failures", '1000' );

		$this->run_locales( $this->locales( 12 ) );

		$this->assertSame( [], $this->committed() );
		$this->assertCount( 12, $this->output( 'warning' ) );
		$this->assertSame( [], $this->output( 'success' ) );
	}
}
