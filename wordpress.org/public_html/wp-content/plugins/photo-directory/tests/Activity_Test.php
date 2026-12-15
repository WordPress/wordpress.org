<?php
/**
 * Tests the profile activity sent when a photo is moderated.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Photo_Directory\Activity;
use WordPressdotorg\Photo_Directory\Registrations;
use WordPressdotorg\Photo_Directory\Rejection;
use WordPressdotorg\Photo_Directory\Retraction;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/**
 * Tests for the `Activity` class.
 *
 * @group photo-directory
 */
#[Group( 'photo-directory' )]
class Activity_Test extends TestCase {

	/**
	 * The contributor of the photo.
	 *
	 * @var int
	 */
	private int $author_id = 0;

	/**
	 * The moderator of the photo.
	 *
	 * @var int
	 */
	private int $moderator_id = 0;

	/**
	 * The photo post.
	 *
	 * @var WP_Post
	 */
	private WP_Post $photo;

	/**
	 * Activity submissions seen during a test.
	 *
	 * Each item is the function name and the argument array passed to it.
	 * Profile HTTP requests are recorded here too, when the real Profiles API is loaded.
	 *
	 * @var array<int, array{0: string, 1: array}>
	 */
	public static array $activity_log = array();

	/**
	 * Whether this test registered the moderation hooks.
	 *
	 * @var bool
	 */
	private bool $remove_activity_hooks = false;

	/**
	 * Creates a contributor, a moderator and a photo awaiting moderation.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->author_id    = $this->create_user( 'activity-author' );
		$this->moderator_id = $this->create_user( 'activity-moderator' );

		$post_id = wp_insert_post(
			array(
				'post_type'   => Registrations::get_post_type(),
				'post_status' => 'pending',
				'post_title'  => '6766ab68f5',
				'post_author' => $this->author_id,
			)
		);
		$this->assertIsInt( $post_id );

		$this->photo = get_post( $post_id );

		$this->track_activity();
	}

	/**
	 * Removes what the test created.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';

		remove_filter( 'pre_http_request', array( $this, 'capture_profiles_request' ) );
		if ( $this->remove_activity_hooks ) {
			remove_action( 'wporg_photos_approve_post', array( Activity::class, 'record_approval' ) );
			remove_action( 'wporg_photos_reject_post', array( Activity::class, 'record_rejection' ) );
		}
		self::$activity_log = array();
		wp_set_current_user( 0 );

		wp_delete_post( $this->photo->ID, true );
		wp_delete_user( $this->author_id );
		wp_delete_user( $this->moderator_id );

		parent::tearDown();
	}

	/**
	 * Approving a photo credits the moderator with a review and adds a published-photo entry for the contributor.
	 *
	 * @return void
	 */
	public function test_approval_records_review_and_published_photo(): void {
		$this->assign_terms();
		wp_set_current_user( $this->moderator_id );

		$this->set_status( 'publish' );

		$this->assertSame( 'publish', get_post_status( $this->photo->ID ) );
		$this->assertSame( array( 'photos_photo_reviewed', 'photos_photo_published' ), $this->logged_types() );
		$this->assertSame( $this->moderator_id, self::$activity_log[0][1]['user_id'] );
		$this->assertSame( $this->author_id, self::$activity_log[1][1]['user_id'] );
	}

	/**
	 * Publishing without a required taxonomy is reverted, and that attempt records no profile activity.
	 *
	 * @return void
	 */
	public function test_reverted_publish_records_no_activity(): void {
		wp_set_current_user( $this->moderator_id );

		$this->set_status( 'publish' );

		$this->assertSame( 'pending', get_post_status( $this->photo->ID ) );
		$this->assertSame( array(), self::$activity_log );
	}

	/**
	 * Rejecting a photo awaiting moderation credits the moderator with a review.
	 *
	 * @return void
	 */
	public function test_rejection_records_review(): void {
		wp_set_current_user( $this->moderator_id );

		$this->set_status( Rejection::get_post_status() );

		$this->assertSame( Rejection::get_post_status(), get_post_status( $this->photo->ID ) );
		$this->assertSame( array( 'photos_photo_reviewed' ), $this->logged_types() );
		$this->assertSame( $this->moderator_id, self::$activity_log[0][1]['user_id'] );
	}

	/**
	 * Rejecting a published photo isn't a review: it was reviewed when it was approved.
	 *
	 * @return void
	 */
	public function test_rejecting_published_photo_records_no_review(): void {
		$this->assign_terms();
		wp_set_current_user( $this->moderator_id );
		$this->set_status( 'publish' );
		self::$activity_log = array();

		$this->set_status( Rejection::get_post_status() );

		$this->assertSame( Rejection::get_post_status(), get_post_status( $this->photo->ID ) );
		$this->assertSame( array(), self::$activity_log );
	}

	/**
	 * Retracting a photo on its contributor's behalf isn't a review.
	 *
	 * @return void
	 */
	public function test_retraction_records_no_review(): void {
		wp_set_current_user( $this->moderator_id );

		$this->assertTrue( Retraction::retract( $this->photo->ID, array( 'send_email' => false ) ) );

		$this->assertSame( Rejection::get_post_status(), get_post_status( $this->photo->ID ) );
		$this->assertSame( array(), self::$activity_log );
	}

	/**
	 * Restoring a rejected photo from the trash isn't a review.
	 *
	 * @return void
	 */
	public function test_untrashing_rejected_photo_records_no_review(): void {
		wp_set_current_user( $this->moderator_id );
		$this->set_status( Rejection::get_post_status() );
		$this->assertNotFalse( wp_trash_post( $this->photo->ID ) );
		self::$activity_log = array();

		$this->assertNotFalse( wp_untrash_post( $this->photo->ID ) );

		$this->assertSame( Rejection::get_post_status(), get_post_status( $this->photo->ID ) );
		$this->assertSame( array(), self::$activity_log );
	}

	/**
	 * Publishing one's own photo adds a published-photo entry, but isn't credited as a review.
	 *
	 * @return void
	 */
	public function test_own_photo_is_not_credited_as_review(): void {
		$this->assign_terms();
		wp_set_current_user( $this->author_id );

		$this->set_status( 'publish' );

		$this->assertSame( array( 'photos_photo_published' ), $this->logged_types() );
		$this->assertSame( 0, Activity::get_reviewer_id( $this->photo, $this->author_id ) );
	}

	/**
	 * A photo published without a current user, like from WP-CLI, adds a published-photo entry, but no one is credited with the review.
	 *
	 * @return void
	 */
	public function test_approval_without_moderator(): void {
		$this->assign_terms();

		$this->set_status( 'publish' );

		$this->assertSame( array( 'photos_photo_published' ), $this->logged_types() );
		$this->assertSame( 0, Activity::get_reviewer_id( $this->photo, 0 ) );
	}

	/**
	 * A photo that is unpublished and approved again records no further activity.
	 *
	 * @return void
	 */
	public function test_republished_photo_records_activity_once(): void {
		$this->assign_terms();
		wp_set_current_user( $this->moderator_id );
		$this->set_status( 'publish' );
		$this->assertSame( array( 'photos_photo_reviewed', 'photos_photo_published' ), $this->logged_types() );
		$this->assertTrue( Activity::has_recorded_activity( $this->photo ) );

		$this->set_status( 'pending' );
		self::$activity_log = array();
		$this->set_status( 'publish' );

		$this->assertSame( 'publish', get_post_status( $this->photo->ID ) );
		$this->assertSame( array(), self::$activity_log );
	}

	/**
	 * A photo first approved with no one credited doesn't credit whoever approves it again.
	 *
	 * @return void
	 */
	public function test_uncredited_approval_is_not_credited_on_republish(): void {
		$this->assign_terms();
		$this->set_status( 'publish' );
		$this->assertSame( array( 'photos_photo_published' ), $this->logged_types() );

		wp_set_current_user( $this->moderator_id );
		$this->set_status( 'pending' );
		self::$activity_log = array();
		$this->set_status( 'publish' );

		$this->assertSame( array(), self::$activity_log );
	}

	/**
	 * A rejection credited as a review marks the photo's activity as sent.
	 *
	 * @return void
	 */
	public function test_rejection_marks_activity_recorded(): void {
		wp_set_current_user( $this->moderator_id );

		$this->set_status( Rejection::get_post_status() );

		$this->assertTrue( Activity::has_recorded_activity( $this->photo ) );
	}

	/**
	 * A retraction isn't moderation, so it doesn't mark the photo's activity as sent.
	 *
	 * @return void
	 */
	public function test_retraction_does_not_mark_activity_recorded(): void {
		wp_set_current_user( $this->moderator_id );

		$this->assertTrue( Retraction::retract( $this->photo->ID, array( 'send_email' => false ) ) );

		$this->assertFalse( Activity::has_recorded_activity( $this->photo ) );
	}

	/**
	 * While an overlapping save holds the claim lock, an approval neither sends activity nor marks it as sent.
	 *
	 * @return void
	 */
	public function test_held_claim_lock_records_no_activity(): void {
		$lock_key = Activity::get_claim_lock_key( $this->photo );
		$this->assertTrue( wp_cache_add( $lock_key, time(), Activity::CLAIM_LOCK_GROUP, MINUTE_IN_SECONDS ) );
		$this->assign_terms();
		wp_set_current_user( $this->moderator_id );

		try {
			$this->set_status( 'publish' );
		} finally {
			wp_cache_delete( $lock_key, Activity::CLAIM_LOCK_GROUP );
		}

		$this->assertSame( 'publish', get_post_status( $this->photo->ID ) );
		$this->assertSame( array(), self::$activity_log );
		$this->assertFalse( Activity::has_recorded_activity( $this->photo ) );
	}

	/**
	 * A photo already marked as having had its activity sent, like by an earlier approval, records nothing more.
	 *
	 * @return void
	 */
	public function test_marked_photo_records_no_activity(): void {
		$this->assertNotFalse( add_post_meta( $this->photo->ID, Activity::META_KEY_RECORDED, time(), true ) );
		$this->assign_terms();
		wp_set_current_user( $this->moderator_id );

		$this->set_status( 'publish' );

		$this->assertSame( 'publish', get_post_status( $this->photo->ID ) );
		$this->assertSame( array(), self::$activity_log );
	}

	/**
	 * Publishing other post types records no activity.
	 *
	 * @return void
	 */
	public function test_other_post_types_record_no_activity(): void {
		wp_set_current_user( $this->moderator_id );

		$post_id = wp_insert_post(
			array(
				'post_type'   => 'post',
				'post_status' => 'draft',
				'post_title'  => 'Not a photo',
				'post_author' => $this->author_id,
			)
		);
		$this->assertIsInt( $post_id );

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
		wp_delete_post( $post_id, true );

		$this->assertSame( array(), self::$activity_log );
	}

	/**
	 * The contributor is credited with the published photo in the `photos` digest, linked to their photo archive.
	 *
	 * @return void
	 */
	public function test_published_request(): void {
		$request = Activity::get_published_request( $this->publish_photo() );

		$this->assertSame( 'wporg_handle_activity', $request['action'] );
		$this->assertSame( 'photos', $request['source'] );
		$this->assertSame( 'photos', $request['component'] );
		$this->assertSame( 'photos_photo_published', $request['type'] );
		$this->assertSame( $this->author_id, $request['user_id'] );
		$this->assertSame( get_author_posts_url( $this->author_id ), $request['primary_link'] );
	}

	/**
	 * Approval sends the published-photo request to the `photos` source, not as a separate entry.
	 *
	 * @return void
	 */
	public function test_approval_sends_published_photo_to_photos_source(): void {
		wp_set_current_user( $this->moderator_id );

		$this->publish_photo();

		$this->assertSame( 'photos', self::$activity_log[1][1]['source'] );
		$this->assertSame( Activity::get_published_request( get_post( $this->photo->ID ) ), self::$activity_log[1][1] );
	}

	/**
	 * Publishes the photo, with the terms that publication requires.
	 *
	 * @return WP_Post The published photo.
	 */
	private function publish_photo(): WP_Post {
		$this->assign_terms();
		$this->set_status( 'publish' );

		$photo = get_post( $this->photo->ID );
		$this->assertSame( 'publish', $photo->post_status );

		return $photo;
	}

	/**
	 * Records a Profiles request made while activity is under test.
	 *
	 * @param mixed  $preempt Response to return, or false to perform the request.
	 * @param array  $args    Request arguments.
	 * @param string $url     Request URL.
	 * @return mixed Unchanged preempt value.
	 */
	public function capture_profiles_request( $preempt, $args, $url ) {
		$body = is_array( $args ) ? ( $args['body'] ?? array() ) : array();
		if ( is_string( $url ) && str_contains( $url, 'profiles.wordpress.org' ) && is_array( $body ) ) {
			self::record_activity( 'http', $body );
		}

		return $preempt;
	}

	/**
	 * Remembers one activity submission.
	 *
	 * @param string $called Function that submitted it.
	 * @param array  $args   Arguments that describe the activity.
	 * @return void
	 */
	public static function record_activity( string $called, array $args ): void {
		self::$activity_log[] = array( $called, $args );
	}

	/**
	 * Creates a user.
	 *
	 * @param string $login User login.
	 * @return int User ID.
	 */
	private function create_user( string $login ): int {
		$user_id = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => wp_generate_password(),
				'user_email' => $login . '@example.org',
			)
		);
		$this->assertIsInt( $user_id );

		return $user_id;
	}

	/**
	 * Assigns the photo the terms that publication requires.
	 *
	 * @return void
	 */
	private function assign_terms(): void {
		foreach ( Helpers::get_default_terms() as $taxonomy => $slugs ) {
			$term_ids = wp_set_object_terms( $this->photo->ID, $slugs, $taxonomy );
			$this->assertIsArray( $term_ids, $taxonomy );
			$this->assertNotEmpty( $term_ids, $taxonomy );
		}
	}

	/**
	 * Changes the photo's status as the current user.
	 *
	 * @param string $status New post status.
	 * @return void
	 */
	private function set_status( string $status ): void {
		$result = wp_update_post(
			array(
				'ID'          => $this->photo->ID,
				'post_status' => $status,
			),
			true
		);

		$this->assertSame( $this->photo->ID, $result );
	}

	/**
	 * Returns the types of the activity submitted so far.
	 *
	 * @return string[]
	 */
	private function logged_types(): array {
		return array_map(
			static function ( array $entry ): string {
				return $entry[1]['type'] ?? '';
			},
			self::$activity_log
		);
	}

	/**
	 * Watches profile activity and registers the moderation hooks when the test suite has no Profiles API.
	 *
	 * @return void
	 */
	private function track_activity(): void {
		self::$activity_log = array();

		if ( ! function_exists( 'WordPressdotorg\\Profiles\\queue' ) ) {
			require_once __DIR__ . '/includes/profiles-activity-stub.php';
		}

		if ( false === has_action( 'wporg_photos_approve_post', array( Activity::class, 'record_approval' ) ) ) {
			Activity::init();
			$this->remove_activity_hooks = true;
		}

		$this->assertNotFalse( has_action( 'wporg_photos_approve_post', array( Activity::class, 'record_approval' ) ) );
		$this->assertNotFalse( has_action( 'wporg_photos_reject_post', array( Activity::class, 'record_rejection' ) ) );
		add_filter( 'pre_http_request', array( $this, 'capture_profiles_request' ), 10, 3 );
	}
}
