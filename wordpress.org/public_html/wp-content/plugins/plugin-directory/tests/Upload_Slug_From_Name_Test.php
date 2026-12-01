<?php
/**
 * Tests the slug an upload derives from the plugin's name.
 *
 * The slug becomes the plugin's `post_name` and its directory name, so it has to read
 * the same as a stored value and inside a URL.
 *
 * @package plugin-directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Shortcodes\Upload_Handler;

/**
 * Tests for `Upload_Handler::generate_plugin_slug()`.
 *
 * @group plugin-directory
 */
#[Group( 'plugin-directory' )]
class Upload_Slug_From_Name_Test extends TestCase {

	/**
	 * A plugin name becomes a slug of lowercase letters, digits and dashes.
	 *
	 * @dataProvider data_plugin_names
	 *
	 * @param string $name     The plugin name.
	 * @param string $expected The slug it should get.
	 * @return void
	 */
	#[DataProvider( 'data_plugin_names' )]
	public function test_slug_from_name( string $name, string $expected ): void {
		$upload_handler = new Upload_Handler();

		$this->assertSame( $expected, $upload_handler->generate_plugin_slug( $name ) );
	}

	/**
	 * Plugin names and the slugs they should get.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function data_plugin_names(): array {
		return array(
			'ordinary name'                 => array( 'Fixture Sample: The_Plugin', 'fixture-sample-the-plugin' ),
			'dashes around two hex digits'  => array( 'Fixture---41---Sample', 'fixture41sample' ),
			'underscores around hex digits' => array( 'Fixture___41___Sample', 'fixture41sample' ),
		);
	}
}
