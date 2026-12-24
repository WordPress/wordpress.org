<?php
/**
 * Tests for the order of the suggestions from translation memory.
 *
 * @package wporg-gp-translation-suggestions
 */

namespace WordPressdotorg\GlotPress\TranslationSuggestions\Tests;

use GP_UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use WordPressdotorg\GlotPress\TranslationSuggestions\Translation_Memory_Client;

/**
 * Queries translation memory with a mocked API response.
 */
class Translation_Memory_Client_Test extends GP_UnitTestCase {
	/**
	 * The matches the mocked API returns.
	 *
	 * @var array[]
	 */
	private $matches = array();

	/**
	 * Mocks the API.
	 */
	public function setUp(): void {
		parent::setUp();

		add_filter( 'pre_http_request', array( $this, 'mock_api_response' ), 10, 3 );
	}

	/**
	 * Restore the PHPUnit 9 API that Core's expectDeprecated() relies on.
	 *
	 * @return array[]
	 */
	public function getAnnotations(): array {
		return array(
			'class'  => array(),
			'method' => array(),
		);
	}

	/**
	 * Responds to translation memory requests with the test's matches.
	 *
	 * @param false|array $response The response.
	 * @param array       $args     The request arguments.
	 * @param string      $url      The request URL.
	 *
	 * @return false|array
	 */
	public function mock_api_response( $response, $args, $url ) {
		if ( ! str_starts_with( $url, Translation_Memory_Client::API_ENDPOINT ) ) {
			return $response;
		}

		return array(
			'response' => array( 'code' => 200 ),
			'body'     => wp_json_encode( array( 'matches' => $this->matches ) ),
		);
	}

	/**
	 * A translation in use goes before an identical match that nothing uses anymore.
	 */
	public function test_current_translation_is_listed_first() {
		$this->create_translation( 'All Categories', 'Alle categorieën' );
		$this->mock_exact_matches( 'All Categories', 'Alle Categorieën', 'Alle categorieën' );

		$this->assertSame( array( 'Alle categorieën', 'Alle Categorieën' ), $this->query( 'All Categories' ) );
	}

	/**
	 * Matches keep the order of the API when none or all of them are in use.
	 */
	public function test_api_order_is_kept_between_equal_matches() {
		$this->mock_exact_matches( 'All Categories', 'Zulu', 'Alfa', 'Mike' );
		$this->assertSame( array( 'Zulu', 'Alfa', 'Mike' ), $this->query( 'All Categories' ) );

		foreach ( array( 'Alfa', 'Mike', 'Zulu' ) as $translation ) {
			$this->create_translation( 'All Categories', $translation );
		}
		$this->assertSame( array( 'Zulu', 'Alfa', 'Mike' ), $this->query( 'All Categories' ) );
	}

	/**
	 * Only current translations of visible, active strings, in the same locale and set, count as in use.
	 *
	 * @param array $args Arguments for `create_translation()`.
	 */
	#[DataProvider( 'data_translations_not_in_use' )]
	public function test_translation_not_in_use_is_not_moved_up( array $args ) {
		$this->create_translation( $args['singular'] ?? 'All Categories', 'Second', $args );
		$this->mock_exact_matches( 'All Categories', 'First', 'Second' );

		$this->assertSame( array( 'First', 'Second' ), $this->query( 'All Categories' ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public static function data_translations_not_in_use(): array {
		return array(
			'replaced translation'   => array( array( 'status' => 'old' ) ),
			'rejected translation'   => array( array( 'status' => 'rejected' ) ),
			'waiting translation'    => array( array( 'status' => 'waiting' ) ),
			'obsolete string'        => array( array( 'original_status' => '-obsolete' ) ),
			'hidden string'          => array( array( 'priority' => -2 ) ),
			'inactive project'       => array( array( 'active' => 0 ) ),
			'other locale'           => array( array( 'locale' => 'de' ) ),
			'other translation set'  => array( array( 'slug' => 'formal' ) ),
			'string in another case' => array( array( 'singular' => 'All categories' ) ),
		);
	}

	/**
	 * The target locale of a non-default set includes the set's slug.
	 */
	public function test_non_default_translation_set() {
		$this->create_translation( 'All Categories', 'Second', array( 'slug' => 'formal' ) );
		$this->mock_exact_matches( 'All Categories', 'First', 'Second' );

		$this->assertSame( array( 'Second', 'First' ), $this->query( 'All Categories', 'nl_formal' ) );
	}

	/**
	 * Partial matches stay below the exact ones, even if their translation is in use for this string.
	 */
	public function test_partial_match_is_not_moved_above_exact_matches() {
		$this->create_translation( 'All Categories', 'Partial' );
		$this->mock_exact_matches( 'All Categories', 'First', 'Second' );
		$this->matches[] = array(
			'score'  => 0.9,
			'source' => 'All Category',
			'text'   => 'Partial',
		);

		$this->assertSame( array( 'First', 'Second', 'Partial' ), $this->query( 'All Categories' ) );
	}

	/**
	 * The same translation is listed once, with its best score.
	 */
	public function test_duplicate_translations_are_merged() {
		$this->matches = array(
			array(
				'score'  => 0.9,
				'source' => 'All Category',
				'text'   => 'Alle categorieën',
			),
			array(
				'score'  => 1,
				'source' => 'All Categories',
				'text'   => 'Alle categorieën',
			),
			array(
				'score'  => 1,
				'source' => 'All Categories',
				'text'   => 'Alle categorieën',
			),
		);

		$suggestions = Translation_Memory_Client::query( 'All Categories', 'nl' );

		$this->assertCount( 1, $suggestions );
		$this->assertSame( 1, $suggestions[0]['similarity_score'] );
		$this->assertNull( $suggestions[0]['diff'] );
	}

	/**
	 * Partial matches of the same translation are listed once, with the best score, wherever the API puts it.
	 */
	public function test_duplicate_partial_matches_keep_the_best_score() {
		$this->matches = array(
			array(
				'score'  => 0.8,
				'source' => 'Al Category',
				'text'   => 'Alle categorie',
			),
			array(
				'score'  => 0.7,
				'source' => 'All Posts',
				'text'   => 'Alle berichten',
			),
			array(
				'score'  => 0.9,
				'source' => 'All Category',
				'text'   => 'Alle categorie',
			),
		);

		$suggestions = Translation_Memory_Client::query( 'All Categories', 'nl' );

		$this->assertSame( array( 'Alle categorie', 'Alle berichten' ), wp_list_pluck( $suggestions, 'translation' ) );
		$this->assertSame( 0.9, $suggestions[0]['similarity_score'] );
		$this->assertSame( 'All Category', $suggestions[0]['source'] );
	}

	/**
	 * Nothing can be reordered with a single exact match, so the current translations aren't looked up.
	 */
	public function test_single_exact_match_does_not_look_up_current_translations() {
		global $wpdb;

		$lookups = 0;
		$counter = function ( $query ) use ( &$lookups, $wpdb ) {
			$lookups += (int) str_contains( $query, $wpdb->gp_translations );
			return $query;
		};
		add_filter( 'query', $counter );

		$this->mock_exact_matches( 'All Categories', 'First', 'First' );
		$this->query( 'All Categories' );
		$this->assertSame( 0, $lookups );

		$this->mock_exact_matches( 'All Categories', 'First', 'Second' );
		$this->query( 'All Categories' );
		$this->assertSame( 1, $lookups );

		remove_filter( 'query', $counter );
	}

	/**
	 * Queries translation memory and returns the suggested translations.
	 *
	 * @param string $text   Text to search translations for.
	 * @param string $locale Locale to search in.
	 *
	 * @return string[]
	 */
	private function query( string $text, string $locale = 'nl' ): array {
		return wp_list_pluck( Translation_Memory_Client::query( $text, $locale ), 'translation' );
	}

	/**
	 * Makes the API return 100% matches.
	 *
	 * @param string $source          The source string.
	 * @param string ...$translations The translations, in the order of the API.
	 */
	private function mock_exact_matches( string $source, string ...$translations ) {
		$this->matches = array();
		foreach ( $translations as $translation ) {
			$this->matches[] = array(
				'score'  => 1,
				'source' => $source,
				'text'   => $translation,
			);
		}
	}

	/**
	 * Creates a translation in a project of its own.
	 *
	 * @param string $singular    The original string.
	 * @param string $translation The translation.
	 * @param array  $args        Optional. The translation's status, and the status of the things it belongs to.
	 */
	private function create_translation( string $singular, string $translation, array $args = array() ) {
		$project  = $this->factory->project->create( array( 'active' => $args['active'] ?? 1 ) );
		$set      = $this->factory->translation_set->create(
			array(
				'project_id' => $project->id,
				'locale'     => $args['locale'] ?? 'nl',
				'slug'       => $args['slug'] ?? 'default',
			)
		);
		$original = $this->factory->original->create(
			array(
				'project_id' => $project->id,
				'singular'   => $singular,
				'status'     => $args['original_status'] ?? '+active',
				'priority'   => $args['priority'] ?? 0,
			)
		);

		$this->factory->translation->create(
			array(
				'original_id'        => $original->id,
				'translation_set_id' => $set->id,
				'translation_0'      => $translation,
				'status'             => $args['status'] ?? 'current',
			)
		);
	}
}
