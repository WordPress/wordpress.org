<?php
/**
 * Regression tests for the Core installer strings in the translations API.
 *
 * @package WordPressdotorg
 */

use PHPUnit\Framework\TestCase;

/**
 * Exercise the API with a cold cache and controlled database rows.
 */
class Installer_Translations_Test extends TestCase {
	/**
	 * Reset the database stub and cache before each test.
	 */
	protected function setUp(): void {
		$GLOBALS['translations_test_cache'] = [];
		$GLOBALS['wpdb']                    = new Installer_Translations_Test_DB();
	}

	/**
	 * Remove test globals.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['translations_test_cache'], $GLOBALS['wpdb'] );
	}

	/**
	 * A missing installer translation must not hide an available language pack.
	 */
	public function test_language_pack_is_returned_on_cold_cache_without_installer_strings(): void {
		$packs = find_all_translations_for_core( '6.9' );

		$this->assertCount( 1, $packs );
		$this->assertSame( 'de_DE', $packs[0]->language );
		$this->assertSame(
			[
				'continue'           => '',
				'language_chooser'   => '',
				'installation_title' => '',
			],
			(array) $packs[0]->strings
		);
	}

	/**
	 * A fuzzy row must not replace the approved installer translation.
	 */
	public function test_only_current_installer_translation_is_returned(): void {
		$GLOBALS['wpdb']->installer_rows = [
			(object) [
				'slug'        => 'de',
				'string_key'  => 'language_chooser',
				'translation' => 'Sprache auswählen',
				'status'      => 'current',
			],
			(object) [
				'slug'        => 'de',
				'string_key'  => 'language_chooser',
				'translation' => 'Fuzzy translation',
				'status'      => 'fuzzy',
			],
		];

		$packs = find_all_translations_for_core( '6.9' );

		$this->assertCount( 1, $packs );
		$this->assertSame( 'Sprache auswählen', $packs[0]->strings->language_chooser );
	}
}
