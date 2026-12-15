<?php
/**
 * Tests which plugin or theme a topic is treated as belonging to.
 *
 * @package support-forums
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use WordPressdotorg\Forums\Plugin;
use WordPressdotorg\Forums\Ratings_Compat;

/**
 * A topic belongs to the plugin or theme it is filed under, not to one the request names.
 */
class Topic_Directory_Context_Test extends WP_UnitTestCase {

	/**
	 * State of the shared plugin and theme compat instances before the test.
	 *
	 * @var array[]
	 */
	private $old_state = array();

	/**
	 * Views registered with bbPress before the test.
	 *
	 * @var array
	 */
	private $old_views;

	/**
	 * Previous POST data.
	 *
	 * @var array
	 */
	private $old_post;

	/** Remember the request and the shared compat instances. */
	public function setUp(): void {
		parent::setUp();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test fixture preserves the incoming request.
		$this->old_post  = $_POST;
		$this->old_views = bbpress()->views;

		foreach ( array( 'plugins', 'themes' ) as $property ) {
			$this->old_state[ $property ] = get_object_vars( Plugin::get_instance()->$property );
		}
	}

	/** Restore the request and the shared compat instances. */
	public function tearDown(): void {
		$_POST           = $this->old_post;
		bbpress()->views = $this->old_views;

		foreach ( $this->old_state as $property => $state ) {
			foreach ( $state as $name => $value ) {
				Plugin::get_instance()->$property->$name = $value;
			}
		}

		parent::tearDown();
	}

	/**
	 * Keep Core's annotation lookup compatible with PHPUnit 11.
	 *
	 * This class uses attributes and has no annotation-based expectations.
	 *
	 * @return array Empty annotation groups expected by Core's test framework.
	 */
	public function getAnnotations(): array {
		return array(
			'class'  => array(),
			'method' => array(),
		);
	}

	/**
	 * Put a directory record and its people where the compat classes look them up.
	 *
	 * The directory tables are not part of this suite, so the records go into the object cache
	 * the lookups read first.
	 *
	 * @param string $type   Either 'plugin' or 'theme'.
	 * @param string $slug   Slug of the plugin or theme.
	 * @param string $person Nicename of its author, contributor and support rep.
	 * @return void
	 */
	private function add_directory_record( string $type, string $slug, string $person ): void {
		wp_cache_set(
			$slug,
			(object) array(
				'ID'          => 1,
				'post_name'   => $slug,
				'post_title'  => $slug,
				'post_status' => 'publish',
			),
			$type . '-objects'
		);

		foreach ( array( 'authors', 'contributors', 'support-reps' ) as $role ) {
			wp_cache_set( $slug, array( $person ), "{$type}-{$role}-slugs" );
		}
	}

	/**
	 * The people of one plugin are not reported for another while the first one is loaded.
	 *
	 * @param string $getter Lookup under test.
	 * @return void
	 */
	#[DataProvider( 'data_people_getters' )]
	public function test_people_are_looked_up_for_the_plugin_asked_about( string $getter ): void {
		$this->add_directory_record( 'plugin', 'plugin-a', 'alice' );
		$this->add_directory_record( 'plugin', 'plugin-b', 'bob' );

		$compat = Plugin::get_instance()->plugins;
		$compat->for_slug( 'plugin-a' );

		$this->assertSame( array( 'bob' ), $compat->$getter( 'plugin-b' ) );
	}

	/**
	 * The lookups that user badges are built from.
	 *
	 * @return array[]
	 */
	public static function data_people_getters(): array {
		return array(
			'authors'      => array( 'get_authors' ),
			'contributors' => array( 'get_contributors' ),
			'support reps' => array( 'get_support_reps' ),
		);
	}

	/**
	 * Visit a URL with directory records in place.
	 *
	 * @param string   $url   URL to visit.
	 * @param string   $type  Either 'plugin' or 'theme'.
	 * @param string[] $slugs Slugs of the plugins or themes that exist.
	 * @return void
	 */
	private function go_to_with_directory_records( string $url, string $type, array $slugs ): void {
		// go_to() flushes the object cache, so the records are added once the request is underway.
		$add_records = function () use ( $type, $slugs ): void {
			foreach ( $slugs as $slug ) {
				$this->add_directory_record( $type, $slug, 'alice' );
			}
		};

		add_action( 'parse_request', $add_records );
		$this->go_to( $url );
		remove_action( 'parse_request', $add_records );
	}

	/**
	 * A view takes its plugin or theme from the request, whatever else the URL carries.
	 *
	 * @param string $type      Either 'plugin' or 'theme'.
	 * @param string $property  Property of the forums plugin holding that compat instance.
	 * @param string $query_var Query var that selects a plugin or theme view.
	 * @return void
	 */
	#[DataProvider( 'data_compat_types' )]
	public function test_view_takes_its_directory_context_from_the_request( string $type, string $property, string $query_var ): void {
		$url = add_query_arg(
			array(
				bbp_get_view_rewrite_id() => $type,
				$query_var                => 'another-one',
				'post_type'               => bbp_get_topic_post_type(),
			),
			home_url( '/' )
		);

		$this->go_to_with_directory_records( $url, $type, array( 'another-one' ) );

		$this->assertSame( 'another-one', Plugin::get_instance()->$property->slug() );
	}

	/**
	 * A page outside the forums takes its plugin or theme from the request, as it has no topic of its own.
	 *
	 * @param string $type      Either 'plugin' or 'theme'.
	 * @param string $property  Property of the forums plugin holding that compat instance.
	 * @param string $query_var Query var that selects a plugin or theme view.
	 * @return void
	 */
	#[DataProvider( 'data_compat_types' )]
	public function test_page_takes_its_directory_context_from_the_request( string $type, string $property, string $query_var ): void {
		$page_id = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$url     = add_query_arg( $query_var, 'another-one', get_permalink( $page_id ) );

		$this->go_to_with_directory_records( $url, $type, array( 'another-one' ) );

		$this->assertTrue( is_page( $page_id ) );
		$this->assertSame( 'another-one', Plugin::get_instance()->$property->slug() );
	}

	/**
	 * A single topic takes its plugin or theme from the term it is filed under, not from the request.
	 *
	 * @param string $type      Either 'plugin' or 'theme'.
	 * @param string $property  Property of the forums plugin holding that compat instance.
	 * @param string $query_var Query var that selects a plugin or theme view.
	 * @return void
	 */
	#[DataProvider( 'data_compat_types' )]
	public function test_single_topic_keeps_its_own_directory_context( string $type, string $property, string $query_var ): void {
		$this->add_directory_record( $type, 'own-one', 'alice' );

		$forum_id = bbp_insert_forum( array( 'post_title' => 'Support' ) );
		$topic_id = bbp_insert_topic(
			array(
				'post_parent'  => $forum_id,
				'post_title'   => 'Topic',
				'post_content' => 'Topic content.',
			),
			array( 'forum_id' => $forum_id )
		);
		wp_set_object_terms( $topic_id, 'own-one', 'topic-' . $type );

		$url = add_query_arg( $query_var, 'another-one', get_permalink( $topic_id ) );
		$this->go_to_with_directory_records( $url, $type, array( 'own-one', 'another-one' ) );

		$this->assertTrue( bbp_is_single_topic() );
		$this->assertSame( 'own-one', Plugin::get_instance()->$property->slug() );
	}

	/**
	 * The two directories with their compat instance and query var.
	 *
	 * @return array[]
	 */
	public static function data_compat_types(): array {
		return array(
			'plugin' => array( 'plugin', 'plugins', 'wporg_plugin' ),
			'theme'  => array( 'theme', 'themes', 'wporg_theme' ),
		);
	}

	/**
	 * Saving a review while another plugin is loaded does not rate that other plugin.
	 *
	 * @return void
	 */
	public function test_review_does_not_rate_a_plugin_it_is_not_filed_under(): void {
		$this->add_directory_record( 'plugin', 'plugin-a', 'alice' );

		$author_id = self::factory()->user->create();
		bbp_set_user_role( $author_id, bbp_get_participant_role() );

		$forum_id = wp_insert_post(
			array(
				'import_id'   => Plugin::REVIEWS_FORUM_ID,
				'post_type'   => bbp_get_forum_post_type(),
				'post_status' => bbp_get_public_status_id(),
				'post_title'  => 'Reviews',
			)
		);
		$this->assertSame( Plugin::REVIEWS_FORUM_ID, $forum_id );

		$review_id = bbp_insert_topic(
			array(
				'post_parent'  => $forum_id,
				'post_author'  => $author_id,
				'post_title'   => 'Review',
				'post_content' => 'Review of plugin A.',
			),
			array( 'forum_id' => $forum_id )
		);
		wp_set_object_terms( $review_id, 'plugin-a', 'topic-plugin' );

		wp_set_current_user( $author_id );
		$_POST['rating'] = '1';

		// Built the way Directory_Compat builds it for a request about plugin B.
		$ratings           = new Ratings_Compat( array() );
		$ratings->compat   = 'plugin';
		$ratings->slug     = 'plugin-b';
		$ratings->taxonomy = 'topic-plugin';

		$ratings->topic_post_extras( $review_id );

		$this->assertSame( '', get_post_meta( $review_id, 'rating', true ) );
	}
}
