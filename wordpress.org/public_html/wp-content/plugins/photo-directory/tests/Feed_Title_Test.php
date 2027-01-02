<?php
/**
 * Tests the titles of photo feeds.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Photo_Directory\Posts;
use WordPressdotorg\Photo_Directory\Registrations;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/**
 * Tests that feeds are titled after what they contain.
 *
 * @group photo-directory
 */
#[Group( 'photo-directory' )]
class Feed_Title_Test extends TestCase {

	/**
	 * The contributor whose photos are in the feeds.
	 *
	 * @var int
	 */
	private int $user_id = 0;

	/**
	 * Photos created for the test.
	 *
	 * @var int[]
	 */
	private array $post_ids = array();

	/**
	 * Creates a photo by a contributor, and one by somebody else.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->user_id = wp_insert_user(
			array(
				'user_login'   => 'feed-contributor',
				'user_pass'    => wp_generate_password(),
				'display_name' => 'Feed Contributor',
			)
		);

		$this->post_ids[] = Helpers::create_photo(
			array(
				'post_status' => 'publish',
				'post_author' => $this->user_id,
			),
			array( 'tags' => array( 'robin' ) )
		);

		$this->post_ids[] = Helpers::create_photo(
			array(
				'post_status'  => 'publish',
				'post_content' => 'A lighthouse on a cliff.',
			),
			array(
				'tags'       => array( 'coast' ),
				'categories' => array( 'architecture' ),
			)
		);
	}

	/**
	 * Removes what the test created.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';

		foreach ( $this->post_ids as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		wp_delete_user( $this->user_id );

		$GLOBALS['wp_the_query'] = new WP_Query();
		$GLOBALS['wp_query']     = $GLOBALS['wp_the_query'];

		parent::tearDown();
	}

	/**
	 * A feed has the title of what was requested, and only has those photos.
	 *
	 * @dataProvider data_feeds
	 *
	 * @param array  $query_vars Query variables of the request, besides the feed.
	 * @param string $title      The expected title, without the name of the site.
	 * @param int[]  $photos     Indexes of the expected photos.
	 * @param bool   $is_archive Whether the feed is that of an archive.
	 * @return void
	 */
	#[DataProvider( 'data_feeds' )]
	public function test_feed_title( array $query_vars, string $title, array $photos, bool $is_archive ): void {
		$GLOBALS['wp_the_query'] = new WP_Query();
		$GLOBALS['wp_query']     = $GLOBALS['wp_the_query'];

		$query_vars = Posts::make_primary_feed_all_photos( array( 'feed' => 'feed' ) + $query_vars );
		$post_ids   = wp_list_pluck( $GLOBALS['wp_query']->query( $query_vars ), 'ID' );

		$expected = array_values( array_intersect_key( $this->post_ids, array_flip( $photos ) ) );
		sort( $expected );
		sort( $post_ids );

		$this->assertSame( $expected, $post_ids );
		$this->assertStringStartsWith( $title . ' ', html_entity_decode( get_wp_title_rss(), ENT_QUOTES, 'UTF-8' ) );
		$this->assertSame( $is_archive, $GLOBALS['wp_query']->is_archive() );
	}

	/**
	 * Provides feeds.
	 *
	 * @return array[]
	 */
	public static function data_feeds(): array {
		return array(
			'all photos'  => array( array(), 'Photos', array( 0, 1 ), true ),
			'tag'         => array( array( 'photo_tag' => 'robin' ), 'robin', array( 0 ), true ),
			'category'    => array( array( 'photo_category' => 'architecture' ), 'architecture', array( 1 ), true ),
			'contributor' => array( array( 'author_name' => 'feed-contributor' ), 'Feed Contributor', array( 0 ), true ),
			'search'      => array( array( 's' => 'lighthouse' ), 'Search Results for “lighthouse”', array( 1 ), false ),
		);
	}

	/**
	 * Requests that aren't for a feed keep being recognized as the archive of all photos.
	 *
	 * @return void
	 */
	public function test_post_type_archive_page_is_unchanged(): void {
		$GLOBALS['wp_the_query'] = new WP_Query();
		$GLOBALS['wp_query']     = $GLOBALS['wp_the_query'];

		$GLOBALS['wp_query']->query(
			array(
				'post_type' => Registrations::get_post_type(),
				's'         => 'lighthouse',
			)
		);

		$this->assertTrue( $GLOBALS['wp_query']->is_post_type_archive() );
	}
}
