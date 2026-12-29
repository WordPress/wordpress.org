<?php
/**
 * Tests that subscribers are loaded together before they're notified.
 *
 * @package support-forums
 */

declare( strict_types = 1 );

use WordPressdotorg\Forums\Term_Subscription\Plugin as Term_Subscription;

/**
 * The number of user queries a notification runs must not depend on the number of subscribers.
 */
class Subscriber_Cache_Test extends WP_UnitTestCase {

	/**
	 * Author of the topics and replies.
	 *
	 * @var int
	 */
	private $author_id = 0;

	/**
	 * Forum the topics are in.
	 *
	 * @var int
	 */
	private $forum_id = 0;

	/**
	 * Addresses mailed, in order.
	 *
	 * @var string[]
	 */
	private $recipients = array();

	/**
	 * Restore the PHPUnit 9 API that Core's expectDeprecated() relies on.
	 *
	 * Core's test framework predates PHPUnit 10 and falls back to other
	 * PHPUnit 9 APIs when this method is missing. None of these tests use
	 * annotation-based expectations, so an empty set is equivalent.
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
	 * Create a forum and an author, and record emails instead of sending them.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->recipients = array();
		$this->author_id  = self::factory()->user->create();
		$this->forum_id   = bbp_insert_forum( array( 'post_title' => 'Fixing WordPress' ) );

		// After the support forums split the email up per recipient.
		add_filter( 'pre_wp_mail', array( $this, 'record_mail' ), 20, 2 );
	}

	/**
	 * Stop recording emails.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'pre_wp_mail', array( $this, 'record_mail' ), 20 );

		parent::tear_down();
	}

	/**
	 * Records the recipient of an email.
	 *
	 * @param null|bool $result Short-circuit value.
	 * @param array     $atts   Email arguments.
	 * @return bool
	 */
	public function record_mail( $result, $atts ): bool {
		// The split up email itself passes through here once more, with its result.
		if ( null === $result ) {
			$this->recipients[] = $atts['to'];
		}

		return true;
	}

	/**
	 * Subscribers of a tag are loaded together for a reply.
	 */
	public function test_reply_loads_term_subscribers_together(): void {
		list( $few_queries, $few )   = $this->notify_term_subscribers( 'bbp_new_reply', 3 );
		list( $many_queries, $many ) = $this->notify_term_subscribers( 'bbp_new_reply', 30 );

		$this->assertCount( 3, $few );
		$this->assertCount( 30, $many );
		$this->assertSame( $few_queries, $many_queries );
	}

	/**
	 * Subscribers of a tag are loaded together for a topic.
	 */
	public function test_topic_loads_term_subscribers_together(): void {
		list( $few_queries, $few )   = $this->notify_term_subscribers( 'bbp_new_topic', 3 );
		list( $many_queries, $many ) = $this->notify_term_subscribers( 'bbp_new_topic', 30 );

		$this->assertCount( 3, $few );
		$this->assertCount( 30, $many );
		$this->assertSame( $few_queries, $many_queries );
	}

	/**
	 * Subscribers of a topic are loaded together for a reply.
	 */
	public function test_reply_loads_topic_subscribers_together(): void {
		list( $few_queries, $few )   = $this->notify_topic_subscribers( 3 );
		list( $many_queries, $many ) = $this->notify_topic_subscribers( 30 );

		$this->assertCount( 3, $few );
		$this->assertCount( 30, $many );
		$this->assertSame( $few_queries, $many_queries );
	}

	/**
	 * Subscribers of a topic aren't loaded for a held reply.
	 */
	public function test_held_reply_does_not_load_topic_subscribers(): void {
		$user_ids = $this->create_subscribers( 2 );
		$topic_id = $this->create_topic();
		foreach ( $user_ids as $user_id ) {
			add_post_meta( $topic_id, '_bbp_subscription', $user_id );
		}
		$reply_id = $this->create_reply( $topic_id, bbp_get_pending_status_id() );

		$this->run_action( 'bbp_new_reply', $user_ids, $reply_id, $topic_id );

		$this->assertSame( array(), $this->recipients );
		$this->assertFalse( wp_cache_get( $user_ids[0], 'users' ) );
	}

	/**
	 * Deleted users, users without access and the author are left out, and the order is kept.
	 */
	public function test_term_recipients_and_order_are_kept(): void {
		$user_ids = $this->create_subscribers( 5 );
		$term_id  = $this->create_term();
		$expected = array();

		// Subscribed in reverse, so that the order differs from the order of the user IDs.
		foreach ( array_reverse( $user_ids ) as $user_id ) {
			Term_Subscription::add_user_subscription( $user_id, $term_id );
		}
		Term_Subscription::add_user_subscription( $this->author_id, $term_id );
		Term_Subscription::add_user_subscription( 999999, $term_id );

		get_userdata( $user_ids[1] )->set_role( bbp_get_blocked_role() );

		$notified = array();
		$record   = static function ( $reply_id, $topic_id, $ids ) use ( &$notified ) {
			$notified = array_map( 'intval', array_values( $ids ) );
		};
		add_action( 'bbp_pre_notify_subscribers', $record, 10, 3 );

		$topic_id = $this->create_topic();
		wp_set_object_terms( $topic_id, $term_id, bbp_get_topic_tag_tax_id() );
		$reply_id = $this->create_reply( $topic_id );
		$this->run_action( 'bbp_new_reply', $user_ids, $reply_id, $topic_id );

		remove_action( 'bbp_pre_notify_subscribers', $record );

		$this->assertSame( array( $user_ids[4], $user_ids[3], $user_ids[2], $user_ids[0] ), $notified );
		$this->assertCount( 4, $this->recipients );
	}

	/**
	 * Notifies the subscribers of a new tag of a topic or reply.
	 *
	 * @param string $action The action that sends the notifications.
	 * @param int    $count  Number of subscribers.
	 * @return array Number of user queries, and the recipients.
	 */
	private function notify_term_subscribers( string $action, int $count ): array {
		$user_ids = $this->create_subscribers( $count );
		$term_id  = $this->create_term();
		foreach ( $user_ids as $user_id ) {
			Term_Subscription::add_user_subscription( $user_id, $term_id );
		}

		$topic_id = $this->create_topic();
		wp_set_object_terms( $topic_id, $term_id, bbp_get_topic_tag_tax_id() );

		if ( 'bbp_new_topic' === $action ) {
			return $this->run_action( $action, $user_ids, $topic_id, $this->forum_id );
		}

		return $this->run_action( $action, $user_ids, $this->create_reply( $topic_id ), $topic_id );
	}

	/**
	 * Notifies the subscribers of a new topic of a reply.
	 *
	 * @param int $count Number of subscribers.
	 * @return array Number of user queries, and the recipients.
	 */
	private function notify_topic_subscribers( int $count ): array {
		$user_ids = $this->create_subscribers( $count );
		$topic_id = $this->create_topic();
		foreach ( $user_ids as $user_id ) {
			add_post_meta( $topic_id, '_bbp_subscription', $user_id );
		}

		return $this->run_action( 'bbp_new_reply', $user_ids, $this->create_reply( $topic_id ), $topic_id );
	}

	/**
	 * Runs a bbPress action with none of the subscribers loaded.
	 *
	 * @param string $action    Action name.
	 * @param int[]  $user_ids  Subscribers.
	 * @param int    $object_id Topic or reply ID.
	 * @param int    $parent_id Forum or topic ID.
	 * @return array Number of user queries, and the recipients.
	 */
	private function run_action( string $action, array $user_ids, int $object_id, int $parent_id ): array {
		foreach ( $user_ids as $user_id ) {
			clean_user_cache( $user_id );
			wp_cache_delete( $user_id, 'user_meta' );
		}
		cache_users( array( $this->author_id ) );

		$this->recipients = array();
		$user_queries     = 0;
		$count_queries    = static function ( $query ) use ( &$user_queries ) {
			global $wpdb;

			if ( preg_match( "/FROM ({$wpdb->users}|{$wpdb->usermeta}) /", $query ) ) {
				++$user_queries;
			}

			return $query;
		};

		add_filter( 'query', $count_queries );
		do_action( $action, $object_id, $parent_id, $this->forum_id, array(), $this->author_id );
		remove_filter( 'query', $count_queries );

		return array( $user_queries, $this->recipients );
	}

	/**
	 * Creates users that can read the forums.
	 *
	 * @param int $count Number of users.
	 * @return int[] User IDs.
	 */
	private function create_subscribers( int $count ): array {
		$user_ids = self::factory()->user->create_many( $count );
		foreach ( $user_ids as $user_id ) {
			bbp_set_user_role( $user_id, bbp_get_participant_role() );
		}

		return $user_ids;
	}

	/**
	 * Creates a topic tag.
	 *
	 * @return int Term ID.
	 */
	private function create_term(): int {
		return self::factory()->term->create( array( 'taxonomy' => bbp_get_topic_tag_tax_id() ) );
	}

	/**
	 * Creates a topic.
	 *
	 * @return int Topic ID.
	 */
	private function create_topic(): int {
		return bbp_insert_topic(
			array(
				'post_parent'  => $this->forum_id,
				'post_author'  => $this->author_id,
				'post_title'   => 'Cannot log in',
				'post_content' => 'The login form reloads without an error.',
			),
			array( 'forum_id' => $this->forum_id )
		);
	}

	/**
	 * Creates a reply.
	 *
	 * @param int    $topic_id Topic ID.
	 * @param string $status   Optional. Post status.
	 * @return int Reply ID.
	 */
	private function create_reply( int $topic_id, string $status = 'publish' ): int {
		return bbp_insert_reply(
			array(
				'post_parent'  => $topic_id,
				'post_status'  => $status,
				'post_author'  => $this->author_id,
				'post_content' => 'Clear your cookies.',
			),
			array(
				'forum_id' => $this->forum_id,
				'topic_id' => $topic_id,
			)
		);
	}
}
