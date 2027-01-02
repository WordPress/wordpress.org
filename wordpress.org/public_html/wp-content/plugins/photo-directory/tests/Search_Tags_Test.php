<?php
/**
 * Tests that a search finds photos by their tags.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Photo_Directory\Registrations;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/**
 * Tests for the tag matching of frontend searches.
 *
 * @group photo-directory
 */
#[Group( 'photo-directory' )]
class Search_Tags_Test extends TestCase {

	/**
	 * Photos created for the test, keyed by name.
	 *
	 * @var int[]
	 */
	private array $photos = array();

	/**
	 * Creates photos that match a search by their tag, their description, or not at all.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$photos = array(
			'tagged'               => array( 'The Singapore Flyer at night.', array( 'ferris wheel', 'singapore' ) ),
			'described'            => array( 'A ferris wheel next to the wheel of a cart.', array( 'fair' ) ),
			'tagged and described' => array( 'A tall ferris wheel in a park.', array( 'ferris wheel' ) ),
			'first word only'      => array( 'A ferris of some kind.', array( 'fair' ) ),
			'second word only'     => array( 'A wheel of cheese on a table.', array( 'cheese' ) ),
			'similar tag'          => array( 'People waiting in a line.', array( 'ferris wheel queue' ) ),
		);

		foreach ( $photos as $name => list( $description, $tags ) ) {
			$this->photos[ $name ] = Helpers::create_photo(
				array(
					'post_status'  => 'publish',
					'post_content' => $description,
				),
				array( 'tags' => $tags )
			);
		}

		$this->photos['pending'] = Helpers::create_photo(
			array( 'post_content' => 'The London Eye.' ),
			array( 'tags' => array( 'ferris wheel' ) )
		);
	}

	/**
	 * Removes what the test created.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( $this->photos as $post_id ) {
			wp_delete_post( $post_id, true );
		}

		$GLOBALS['wp_the_query'] = new WP_Query();
		$GLOBALS['wp_query']     = $GLOBALS['wp_the_query'];

		parent::tearDown();
	}

	/**
	 * A search finds photos with a tag of that name, and photos with all of the words in their description.
	 *
	 * @dataProvider data_searches
	 *
	 * @param string   $search   The search.
	 * @param string[] $expected Names of the photos that should be found.
	 * @return void
	 */
	#[DataProvider( 'data_searches' )]
	public function test_search_finds_photos( string $search, array $expected ): void {
		$GLOBALS['wp_the_query'] = new WP_Query();
		$GLOBALS['wp_query']     = $GLOBALS['wp_the_query'];

		$post_ids = wp_list_pluck( $GLOBALS['wp_query']->query( array( 's' => $search ) ), 'ID' );

		$found = array_keys( array_intersect( $this->photos, $post_ids ) );
		sort( $found );
		sort( $expected );

		$this->assertSame( $expected, $found );
		$this->assertSame( count( $expected ), (int) $GLOBALS['wp_query']->found_posts, 'Each photo should be counted once.' );
	}

	/**
	 * Conditions that were added to the search before are kept.
	 *
	 * @return void
	 */
	public function test_search_keeps_earlier_conditions(): void {
		$exclude_photo = function ( string $where ): string {
			return sprintf( ' AND ( %s.ID <> %d )', $GLOBALS['wpdb']->posts, $this->photos['tagged and described'] ) . $where;
		};

		add_filter( 'posts_search', $exclude_photo, 1 );

		try {
			$this->test_search_finds_photos( 'ferris wheel', array( 'tagged', 'described' ) );
		} finally {
			remove_filter( 'posts_search', $exclude_photo, 1 );
		}
	}

	/**
	 * Provides searches.
	 *
	 * @return array[]
	 */
	public static function data_searches(): array {
		return array(
			'tag of two words'         => array( 'ferris wheel', array( 'tagged', 'described', 'tagged and described' ) ),
			'tag in another case'      => array( 'Ferris Wheel', array( 'tagged', 'described', 'tagged and described' ) ),
			'tag of three words'       => array( 'ferris wheel queue', array( 'similar tag' ) ),
			'tag of one word'          => array( 'singapore', array( 'tagged' ) ),
			'tag not in a description' => array( 'fair', array( 'described', 'first word only' ) ),
			'words of a description'   => array( 'cheese table', array( 'second word only' ) ),
			'words in neither'         => array( 'ferris boat', array() ),
		);
	}
}
