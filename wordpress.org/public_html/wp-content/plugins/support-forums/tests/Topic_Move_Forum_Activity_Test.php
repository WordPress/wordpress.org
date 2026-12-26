<?php
/**
 * Tests the last activity of forums after a topic is moved between them.
 *
 * @package support-forums
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Covers Dropin::set_forum_last_activity().
 */
class Topic_Move_Forum_Activity_Test extends WP_UnitTestCase {

	private const ACTIVITY_META = array( '_bbp_last_topic_id', '_bbp_last_reply_id', '_bbp_last_active_id', '_bbp_last_active_time' );

	/**
	 * The number of posts created, used to date each one a minute after the previous.
	 *
	 * @var int
	 */
	private $clock = 0;

	/**
	 * Queries that sort the topics of a forum by their last active time.
	 *
	 * @var string[]
	 */
	private $sorts = array();

	/**
	 * Keep Core's annotation lookup compatible with PHPUnit 11.
	 *
	 * @return array[]
	 */
	public function getAnnotations(): array {
		return array(
			'class'  => array(),
			'method' => array(),
		);
	}

	/** Set up a moderator and record the queries this change is meant to avoid. */
	public function set_up(): void {
		parent::set_up();

		$moderator_id = self::factory()->user->create();
		get_userdata( $moderator_id )->set_role( bbp_get_moderator_role() );
		wp_set_current_user( $moderator_id );

		add_filter( 'query', array( $this, 'record_sort' ) );
		add_filter( 'wp_redirect', array( $this, 'throw_redirect' ) );
	}

	/** Clear the submitted form. */
	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();

		bbpress()->errors = new WP_Error();

		parent::tear_down();
	}

	/**
	 * Record a query that sorts topics by their last active time.
	 *
	 * @param string $query The SQL.
	 * @return string The unchanged SQL.
	 */
	public function record_sort( string $query ): string {
		if ( preg_match( '/ORDER BY CAST\(\S+meta_value AS DATETIME\)/', $query ) ) {
			$this->sorts[] = $query;
		}

		return $query;
	}

	/**
	 * Turn a redirect into an exception, so the form handler does not exit.
	 *
	 * @param string $location The redirect target.
	 * @return never
	 * @throws RuntimeException Always.
	 */
	public function throw_redirect( $location ): never {
		throw new RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test signal, not output.
	}

	/**
	 * Create a forum.
	 *
	 * @param int $parent_id Parent forum.
	 * @return int Forum ID.
	 */
	private function forum( int $parent_id = 0 ): int {
		return bbp_insert_forum(
			array(
				'post_title'  => 'Forum',
				'post_parent' => $parent_id,
			)
		);
	}

	/**
	 * Create a topic with replies, each post a minute newer than the last.
	 *
	 * @param int $forum_id Forum to post in.
	 * @param int $replies  Number of replies.
	 * @return int Topic ID.
	 */
	private function topic( int $forum_id, int $replies = 0 ): int {
		$topic_id = bbp_insert_topic(
			array(
				'post_parent'  => $forum_id,
				'post_title'   => 'Topic',
				'post_content' => 'Content',
				'post_date'    => $this->next_date(),
			),
			array( 'forum_id' => $forum_id )
		);

		for ( $i = 0; $i < $replies; $i++ ) {
			$this->reply( $topic_id, $forum_id );
		}

		return $topic_id;
	}

	/**
	 * Reply to a topic.
	 *
	 * @param int $topic_id Topic ID.
	 * @param int $forum_id Forum ID.
	 * @return int Reply ID.
	 */
	private function reply( int $topic_id, int $forum_id ): int {
		return bbp_insert_reply(
			array(
				'post_parent'  => $topic_id,
				'post_content' => 'Reply',
				'post_date'    => $this->next_date(),
			),
			array(
				'forum_id' => $forum_id,
				'topic_id' => $topic_id,
			)
		);
	}

	/**
	 * Get a date a minute after the previous one.
	 *
	 * @return string MySQL date.
	 */
	private function next_date(): string {
		return gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-01 00:00:00 +' . ( ++$this->clock ) . ' minutes' ) );
	}

	/**
	 * Submit the topic edit form with another forum selected.
	 *
	 * @param int $topic_id Topic ID.
	 * @param int $forum_id New forum.
	 * @return void
	 */
	private function move( int $topic_id, int $forum_id ): void {
		$this->sorts = array();

		$_POST    = array(
			'bbp_topic_id'      => $topic_id,
			'bbp_forum_id'      => $forum_id,
			'bbp_topic_title'   => 'Topic',
			'bbp_topic_content' => 'Content',
			'_wpnonce'          => wp_create_nonce( 'bbp-edit-topic_' . $topic_id ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The form handler under test checks the nonce.

		try {
			bbp_edit_topic_handler( 'bbp-edit-topic' );
			$this->fail( 'The topic was not saved: ' . implode( ', ', bbpress()->errors->get_error_codes() ) );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'topic', $e->getMessage() );
		}

		$this->assertSame( $forum_id, wp_get_post_parent_id( $topic_id ) );
		$this->assertSame( $forum_id, bbp_get_topic_forum_id( $topic_id ) );
	}

	/**
	 * Get the stored last activity of forums.
	 *
	 * @param int[] $forum_ids Forum IDs.
	 * @return array[] Meta values by forum and key.
	 */
	private function activity( array $forum_ids ): array {
		$activity = array();
		foreach ( $forum_ids as $forum_id ) {
			foreach ( self::ACTIVITY_META as $key ) {
				$activity[ $forum_id ][ $key ] = (string) get_post_meta( $forum_id, $key, true );
			}
		}

		return $activity;
	}

	/**
	 * After a move, both forums hold what bbPress would have stored, without the sort.
	 *
	 * @param int[] $old_topics Replies of each topic in the old forum. The last topic is the newest.
	 * @param int[] $new_topics Replies of each topic in the new forum, all older than the old forum's.
	 * @param int   $moved      Index of the moved topic.
	 * @return void
	 */
	#[DataProvider( 'data_moves' )]
	public function test_move_stores_the_same_activity_as_bbpress( array $old_topics, array $new_topics, int $moved ): void {
		$old    = $this->forum();
		$new    = $this->forum();
		$topics = array();
		foreach ( $new_topics as $replies ) {
			$this->topic( $new, $replies );
		}
		foreach ( $old_topics as $replies ) {
			$topics[] = $this->topic( $old, $replies );
		}

		$this->move( $topics[ $moved ], $new );
		$this->assertLessThanOrEqual( count( $old_topics ) > 1 ? 0 : 1, count( $this->sorts ), 'Only an empty forum may be sorted.' );
		$after_move = $this->activity( array( $old, $new ) );

		// Nothing is left behind that changes a full recount, as done by the repair tools.
		$this->sorts = array();
		bbp_update_forum( array( 'forum_id' => $old ) );
		bbp_update_forum( array( 'forum_id' => $new ) );
		$this->assertCount( 2, $this->sorts );

		$this->assertSame( $this->activity( array( $old, $new ) ), $after_move );
	}

	/**
	 * Moves between two forums.
	 *
	 * @return array[] Topics in the old forum, topics in the new forum, and the moved topic.
	 */
	public static function data_moves(): array {
		return array(
			'the newest topic'                 => array( array( 1, 2, 1 ), array( 1, 0 ), 2 ),
			'the newest topic, no replies'     => array( array( 0, 0, 0 ), array( 0 ), 2 ),
			'an older topic'                   => array( array( 1, 2, 1 ), array( 1, 0 ), 0 ),
			'into an empty forum'              => array( array( 1, 2 ), array(), 1 ),
			'the only topic'                   => array( array( 2 ), array( 1 ), 0 ),
			'the only topic to an empty forum' => array( array( 0 ), array(), 0 ),
		);
	}

	/** A move into a forum with newer activity keeps that activity. */
	public function test_move_into_a_forum_with_newer_activity(): void {
		$old   = $this->forum();
		$new   = $this->forum();
		$topic = $this->topic( $old, 1 );
		$this->topic( $old );
		$newer = $this->topic( $new );
		$this->topic( $new );
		$reply = $this->reply( $newer, $new );

		$this->move( $topic, $new );

		$this->assertCount( 0, $this->sorts );
		$this->assertSame( $newer, bbp_get_forum_last_topic_id( $new ), 'An older topic with a newer reply is the last topic.' );
		$this->assertSame( $reply, bbp_get_forum_last_active_id( $new ) );
	}

	/** Forums with subforums are still updated by bbPress, as it also updates the subforums. */
	public function test_nested_forums_are_left_to_bbpress(): void {
		$parent = $this->forum();
		$child  = $this->forum( $parent );
		$other  = $this->forum( $parent );
		$this->topic( $parent, 1 );
		$this->topic( $other );
		$this->topic( $child, 1 );
		$topic = $this->topic( $child, 2 );

		$this->move( $topic, $other );
		$after_move = $this->activity( array( $parent, $child, $other ) );

		bbp_update_forum( array( 'forum_id' => $child ) );
		bbp_update_forum( array( 'forum_id' => $other ) );
		bbp_update_forum( array( 'forum_id' => $parent ) );

		$this->assertSame( $this->activity( array( $parent, $child, $other ) ), $after_move );
		$this->assertSame( $topic, bbp_get_forum_last_topic_id( $parent ) );
	}
}
