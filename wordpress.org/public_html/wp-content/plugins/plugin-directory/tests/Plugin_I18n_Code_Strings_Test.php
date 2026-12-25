<?php
/**
 * Tests that a string from a plugin's code project translates whole or not at all.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Plugin_I18n;

/**
 * Tests for `Plugin_I18n::translate()` with `code_i18n`.
 *
 * @group i18n
 */
#[Group( 'i18n' )]
class Plugin_I18n_Code_Strings_Test extends TestCase {

	/**
	 * IDs of posts created during a test, deleted again on teardown.
	 *
	 * @var int[]
	 */
	protected $post_ids = array();

	/**
	 * Removes the posts the test created.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( $this->post_ids as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$this->post_ids = array();

		parent::tearDown();
	}

	/**
	 * Data provider for {@see test_code_string_translates_whole_or_not_at_all()}.
	 *
	 * @return array<string, array{0: array<int, string>, 1: string}>
	 */
	public static function translations_provider(): array {
		return array(
			'whole string translated'    => array(
				array(
					1 => 'Formulaire',
					2 => 'Formulaire de contact',
				),
				'Formulaire de contact',
			),
			'only a fragment translated' => array(
				array( 1 => 'Formulaire' ),
				'Contact Form',
			),
		);
	}

	/**
	 * A block title is one original in the code project, never a sentence built from several.
	 *
	 * @param array<int, string> $translations GlotPress translations, keyed by original ID.
	 * @param string             $expected     The title the block list may display.
	 * @return void
	 */
	#[DataProvider( 'translations_provider' )]
	public function test_code_string_translates_whole_or_not_at_all( array $translations, string $expected ): void {
		$originals = array(
			1 => 'Form',
			2 => 'Contact Form',
		);

		$this->assertSame( $expected, $this->translate_code_string( 'Contact Form', $originals, $translations ) );
	}

	/**
	 * Data provider for {@see test_code_string_matches_exact_originals_only()}.
	 *
	 * @return array<string, array{0: mixed, 1: array<int, string>, 2: array<int, string>, 3: string}>
	 */
	public static function exact_match_provider(): array {
		return array(
			'no originals'                       => array( 'Form', array(), array(), 'Form' ),
			'no matching original'               => array( 'Form', array( 1 => 'Forms' ), array( 1 => 'Formulaires' ), 'Form' ),
			'case differs'                       => array( 'Form', array( 1 => 'form' ), array( 1 => 'formulaire' ), 'Form' ),
			'whitespace differs'                 => array( 'Form', array( 1 => 'Form ' ), array( 1 => 'Formulaire' ), 'Form' ),
			'entity encoding differs'            => array( 'A & B', array( 1 => 'A &amp; B' ), array( 1 => 'A et B' ), 'A & B' ),
			'numeric strings equal by value'     => array( '10', array( 1 => '1e1' ), array( 1 => 'Dix' ), '10' ),
			'number declared in the block'       => array( 10, array( 1 => '10' ), array( 1 => 'Dix' ), 'Dix' ),
			'duplicates, only second translated' => array(
				'Form',
				array(
					1 => 'Form',
					2 => 'Other',
					3 => 'Form',
				),
				array( 3 => 'Formulaire' ),
				'Formulaire',
			),
			'duplicates, first translation wins' => array(
				'Form',
				array(
					3 => 'Form',
					1 => 'Form',
				),
				array(
					1 => 'Fiche',
					3 => 'Formulaire',
				),
				'Formulaire',
			),
			'very long string'                   => array(
				str_repeat( 'Contact Form ', 20000 ) . '.',
				array( 1 => str_repeat( 'Contact Form ', 20000 ) . '.' ),
				array( 1 => 'Formulaire' ),
				'Formulaire',
			),
		);
	}

	/**
	 * Only originals identical to the block string count, and every identical one does.
	 *
	 * @param mixed              $content      The string the block declares.
	 * @param array<int, string> $originals    GlotPress originals, keyed by ID.
	 * @param array<int, string> $translations GlotPress translations, keyed by original ID.
	 * @param string             $expected     The title the block list may display.
	 * @return void
	 */
	#[DataProvider( 'exact_match_provider' )]
	public function test_code_string_matches_exact_originals_only( $content, array $originals, array $translations, string $expected ): void {
		$this->assertSame( $expected, $this->translate_code_string( $content, $originals, $translations ) );
	}

	/**
	 * Translates a block title of a new plugin whose code project holds the given strings.
	 *
	 * @param mixed              $content      The string the block declares.
	 * @param array<int, string> $originals    GlotPress originals, keyed by ID.
	 * @param array<int, string> $translations GlotPress translations, keyed by original ID.
	 * @return mixed
	 */
	protected function translate_code_string( $content, array $originals, array $translations ) {
		$slug      = 'fixture-' . strtolower( wp_generate_password( 8, false ) );
		$plugin_id = wp_insert_post(
			array(
				'post_type'         => 'plugin',
				'post_title'        => $slug,
				'post_name'         => $slug,
				'post_status'       => 'publish',
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', 1 ),
			),
			true
		);

		$this->assertIsInt( $plugin_id );
		$this->post_ids[] = $plugin_id;
		update_post_meta( $plugin_id, 'stable_tag', '1.0' );

		// The code project as GlotPress would return it, seeded where translate() looks first.
		$i18n = Plugin_I18n::instance();
		$i18n->cache_set( $slug, 'stable', 10, 'branch_id' );
		$i18n->cache_set(
			$slug,
			'stable',
			$originals,
			'originals'
		);
		$i18n->cache_set( $slug, 'stable', 20, 'fr:translation_set_id' );
		$i18n->cache_set( $slug, 'stable', $translations, 'translations:20' );

		return $i18n->translate(
			'block_title:' . md5( (string) $content ),
			$content,
			array(
				'post_id'   => $plugin_id,
				'locale'    => 'fr_FR',
				'code_i18n' => true,
			)
		);
	}
}
