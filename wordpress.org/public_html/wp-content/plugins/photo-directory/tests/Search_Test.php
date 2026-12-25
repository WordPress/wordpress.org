<?php
/**
 * Tests frontend photo searches.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use WordPressdotorg\Photo_Directory\Registrations;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/**
 * Tests how `Search::limit_partial_matching()` treats search terms.
 *
 * @group photo-directory
 */
#[Group( 'photo-directory' )]
class Search_Test extends WP_UnitTestCase {

	/**
	 * Search terms match the start of words, whatever punctuation they contain.
	 *
	 * @param string $search  The search string.
	 * @param bool   $matches Whether the photo should be found.
	 */
	#[DataProvider( 'data_searches' )]
	public function test_search( string $search, bool $matches ): void {
		global $wpdb;

		$post_id = Helpers::create_photo(
			[
				'post_status'  => 'publish',
				'post_content' => 'A calm sunset (golden hour) over the fisherman\'s hut near house_no 5.5, नमस्ते.',
			]
		);

		// An invalid regular expression fails the query, which looks the same as no matches.
		$suppress = $wpdb->suppress_errors();
		$this->go_to( home_url( '/?s=' . rawurlencode( $search ) ) );
		$error = $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( '', $error );
		$this->assertSame( $matches ? [ $post_id ] : [], wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
	}

	/**
	 * A tag without any letters or numbers can be searched for.
	 */
	public function test_search_for_punctuation_only_tag(): void {
		$post_id = Helpers::create_photo( [ 'post_status' => 'publish' ], [ Registrations::get_taxonomy( 'tags' ) => [ '#' ] ] );

		$this->go_to( home_url( '/?s=%23' ) );

		$this->assertSame( [ $post_id ], wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
	}

	/**
	 * Provides search strings and whether they match the photo.
	 *
	 * @return array[]
	 */
	public static function data_searches(): array {
		return [
			'whole word'                  => [ 'sunset', true ],
			'start of a word'             => [ 'suns', true ],
			'end of a word'               => [ 'unset', false ],
			'opening parenthesis'         => [ '(sunset', true ],
			'closing parenthesis'         => [ 'sunset)', true ],
			'parenthesis in a later term' => [ 'calm (golden', true ],
			'opening bracket'             => [ '[sunset', true ],
			'leading asterisk'            => [ '*sunset', true ],
			'opening brace'               => [ '{sunset', true ],
			'closing brace'               => [ 'sunset}', true ],
			'leading percent sign'        => [ '%sunset', true ],
			'percent is not a wildcard'   => [ 'sun%set', false ],
			'end of a word after a brace' => [ '{unset', false ],
			'trailing question mark'      => [ 'sunset?', true ],
			'dot is not a wildcard'       => [ 'su.set', false ],
			'literal dot'                 => [ '5.5', true ],
			'pipe is not an alternation'  => [ 'sunset|sunrise', false ],
			'apostrophe'                  => [ 'fisherman\'s', true ],
			'underscore'                  => [ 'house_no', true ],
			'combining marks'             => [ 'नमस्ते', true ],
			'only punctuation'            => [ '(', true ],
			'only punctuation, no match'  => [ '[', false ],
		];
	}
}
