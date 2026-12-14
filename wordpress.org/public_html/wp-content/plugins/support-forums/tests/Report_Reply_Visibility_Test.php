<?php
/**
 * Tests who gets to see a moderator's reply to a topic report.
 *
 * @package support-forums
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use WordPressdotorg\Forums\Plugin;

/**
 * Replies to reports are shown with their report, and not by comment feeds or comment queries.
 */
class Report_Reply_Visibility_Test extends WP_UnitTestCase {

	/**
	 * User who reported the topic.
	 *
	 * @var int
	 */
	private int $reporter_id;

	/**
	 * User who replied to the report.
	 *
	 * @var int
	 */
	private int $moderator_id;

	/**
	 * The report.
	 *
	 * @var int
	 */
	private int $report_id;

	/**
	 * The moderator's reply to the report.
	 *
	 * @var int
	 */
	private int $reply_id;

	/**
	 * A blog post with a comment.
	 *
	 * @var int
	 */
	private int $post_id;

	/**
	 * The comment on the blog post.
	 *
	 * @var int
	 */
	private int $comment_id;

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
	 * Creates a report with a reply, stored the way the reply form stores it, and a commented blog post.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->reporter_id  = self::factory()->user->create();
		$this->moderator_id = self::factory()->user->create();
		get_userdata( $this->moderator_id )->set_role( bbp_get_moderator_role() );

		$forum_id = bbp_insert_forum( array( 'post_title' => 'Support' ) );
		$topic_id = bbp_insert_topic(
			array(
				'post_parent'  => $forum_id,
				'post_title'   => 'Reported topic',
				'post_content' => 'Topic content.',
			),
			array( 'forum_id' => $forum_id )
		);

		wp_set_current_user( $this->reporter_id );
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		Plugin::get_instance()->report_topic->add_modlook_history( $topic_id, 'Reason for the report.' );

		$reports = get_posts(
			array(
				'post_type'   => 'reported_topics',
				'post_parent' => $topic_id,
			)
		);

		$this->report_id = $reports[0]->ID;
		$this->reply_id  = (int) wp_insert_comment(
			array(
				'comment_content' => 'Answer to the reporter.',
				'comment_post_ID' => $this->report_id,
				'user_id'         => $this->moderator_id,
			)
		);

		$this->post_id    = self::factory()->post->create();
		$this->comment_id = self::factory()->comment->create( array( 'comment_post_ID' => $this->post_id ) );

		wp_set_current_user( 0 );
	}

	/**
	 * The site's comment feeds list neither the reply nor the report it belongs to.
	 *
	 * @return void
	 */
	public function test_comment_feed_lists_neither_the_reply_nor_its_report(): void {
		$feed = new WP_Query( array( 'feed' => 'comments-rss2' ) );

		$this->assertSame( array( $this->comment_id ), array_map( 'intval', wp_list_pluck( $feed->comments, 'comment_ID' ) ) );
		$this->assertSame( array( $this->post_id ), wp_list_pluck( $feed->posts, 'ID' ) );
	}

	/**
	 * Comment queries only return the reply to moderators, even when asked for comments on reports.
	 *
	 * @param bool  $is_moderator Whether a moderator is asking.
	 * @param array $query        Comment query arguments.
	 * @param array $expected     Which of 'reply' and 'comment' are returned.
	 * @return void
	 */
	#[DataProvider( 'data_comment_queries' )]
	public function test_comment_queries_only_return_the_reply_to_moderators( bool $is_moderator, array $query, array $expected ): void {
		wp_set_current_user( $is_moderator ? $this->moderator_id : 0 );

		$ids = array(
			'reply'   => $this->reply_id,
			'comment' => $this->comment_id,
		);

		$found = get_comments(
			$query + array(
				'fields'  => 'ids',
				'orderby' => 'comment_ID',
				'order'   => 'ASC',
			)
		);

		$this->assertSame( array_values( array_intersect_key( $ids, array_flip( $expected ) ) ), array_map( 'intval', $found ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{bool, array, array}>
	 */
	public static function data_comment_queries(): array {
		return array(
			'visitor, all comments'        => array( false, array(), array( 'comment' ) ),
			'visitor, comments on reports' => array( false, array( 'post_type' => 'reported_topics' ), array() ),
			'moderator, all comments'      => array( true, array(), array( 'reply', 'comment' ) ),
		);
	}

	/**
	 * The reporter still reads the reply on their report.
	 *
	 * @return void
	 */
	public function test_reporter_reads_the_reply_on_their_report(): void {
		wp_set_current_user( $this->reporter_id );

		$GLOBALS['post'] = get_post( $this->report_id );
		setup_postdata( $GLOBALS['post'] );

		$content = apply_filters( 'bbp_get_reply_content', get_post_field( 'post_content', $this->report_id ) );

		wp_reset_postdata();

		$this->assertStringContainsString( '<div class="topic-report-reply">Answer to the reporter.', $content );
	}
}
