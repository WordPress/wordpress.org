<?php
/**
 * Tests the counts of forums, topics and users after a topic is merged or split, or a reply is moved.
 *
 * @package support-forums
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use WordPressdotorg\Forums\Dropin;

/**
 * The counts end up the same as bbPress stores, with one recount per forum in the background.
 */
class Topic_Merge_Forum_Recount_Test extends WP_UnitTestCase {

	private const FORUM_META = array(
		'_bbp_topic_count',
		'_bbp_total_topic_count',
		'_bbp_topic_count_hidden',
		'_bbp_total_topic_count_hidden',
		'_bbp_reply_count',
		'_bbp_total_reply_count',
		'_bbp_reply_count_hidden',
		'_bbp_total_reply_count_hidden',
	);

	private const TOPIC_META = array( '_bbp_reply_count', '_bbp_reply_count_hidden', '_bbp_voice_count' );

	/**
	 * The number of posts created, used to date each one a minute after the previous.
	 *
	 * @var int
	 */
	private $clock = 0;

	/**
	 * Forum, topic, reply and user IDs by name.
	 *
	 * @var int[]
	 */
	private $ids = array();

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

	/** Keep the form handlers from exiting. */
	public function set_up(): void {
		parent::set_up();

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
	 * Create a reply or topic by one of five authors.
	 *
	 * @param string $name     Name of the post.
	 * @param int    $forum_id Forum ID.
	 * @param int    $topic_id Topic ID for a reply, 0 for a topic.
	 * @param string $status   Post status.
	 * @return void
	 */
	private function add_post( string $name, int $forum_id, int $topic_id = 0, string $status = 'publish' ): void {
		$post = array(
			'post_parent'  => $topic_id ? $topic_id : $forum_id,
			'post_author'  => $this->ids[ 'author ' . $this->clock % 5 ],
			'post_title'   => $name,
			'post_content' => 'Content',
			'post_status'  => $status,
			'post_date'    => gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-01' ) + ( ++$this->clock ) * MINUTE_IN_SECONDS ),
		);

		$this->ids[ $name ] = $topic_id
			? bbp_insert_reply(
				$post,
				array(
					'forum_id' => $forum_id,
					'topic_id' => $topic_id,
				)
			)
			: bbp_insert_topic( $post, array( 'forum_id' => $forum_id ) );
	}

	/** Create a forum with a subforum, another forum, and topics with replies of every status. */
	private function create_forums(): void {
		$this->clock = 0;
		$this->ids   = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->ids[ "author $i" ] = self::factory()->user->create();
		}

		$this->ids['parent'] = bbp_insert_forum( array( 'post_title' => 'Parent' ) );
		$this->ids['child']  = bbp_insert_forum(
			array(
				'post_title'  => 'Child',
				'post_parent' => $this->ids['parent'],
			)
		);
		$this->ids['other']  = bbp_insert_forum( array( 'post_title' => 'Other' ) );

		foreach ( array( 'parent', 'child', 'other' ) as $forum ) {
			foreach ( array( 'a', 'b' ) as $topic ) {
				$name = "$forum $topic";
				$this->add_post( $name, $this->ids[ $forum ] );
				foreach ( array( 'publish', 'pending', 'spam', 'publish' ) as $i => $status ) {
					$this->add_post( "$name reply $i", $this->ids[ $forum ], $this->ids[ $name ], $status );
				}
				$this->add_post( "$name archived", $this->ids[ $forum ], $this->ids[ $name ] );
				WordPressdotorg\Forums\Plugin::get_instance()->moderators->archive_post( $this->ids[ "$name archived" ] );
			}
			$this->add_post( "$forum pending", $this->ids[ $forum ], 0, 'pending' );
			$this->add_post( "$forum pending reply", $this->ids[ $forum ], $this->ids[ "$forum pending" ] );
		}

		// Archiving a topic and adding topics to a subforum leave some counts wrong.
		$this->recount_all_forums();

		$moderator_id = self::factory()->user->create();
		get_userdata( $moderator_id )->set_role( bbp_get_keymaster_role() );
		wp_set_current_user( $moderator_id );
	}

	/** Count all posts again, subforums before their parents. */
	private function recount_all_forums(): void {
		foreach ( array( 'child', 'parent', 'other' ) as $forum ) {
			bbp_update_forum_topic_count( $this->ids[ $forum ] );
			bbp_update_forum_topic_count_hidden( $this->ids[ $forum ] );
			bbp_update_forum_reply_count( $this->ids[ $forum ] );
			bbp_update_forum_reply_count_hidden( $this->ids[ $forum ] );
		}
	}

	/**
	 * Submit a form.
	 *
	 * @param string $action The form: merge, split or move.
	 * @param string $from   Name of the topic to merge, or of the reply to split at or move.
	 * @param string $to     Name of the destination topic, empty for a new topic.
	 * @return void
	 */
	private function submit( string $action, string $from, string $to = '' ): void {
		$id    = $this->ids[ $from ];
		$to_id = $to ? $this->ids[ $to ] : 0;
		if ( 'merge' === $action ) {
			$_POST = array(
				'bbp_topic_id' => $id,
				'_wpnonce'     => wp_create_nonce( 'bbp-merge-topic_' . $id ),
			);
		} elseif ( 'split' === $action ) {
			$_POST = array(
				'bbp_reply_id'                      => $id,
				'bbp_topic_split_option'            => $to ? 'existing' : 'reply',
				'bbp_topic_split_destination_title' => 'New topic',
				'_wpnonce'                          => wp_create_nonce( 'bbp-split-topic_' . wp_get_post_parent_id( $id ) ),
			);
		} else {
			$_POST = array(
				'bbp_reply_id'                     => $id,
				'bbp_reply_move_option'            => $to ? 'existing' : 'topic',
				'bbp_reply_move_destination_title' => 'New topic',
				'_wpnonce'                         => wp_create_nonce( 'bbp-move-reply_' . $id ),
			);
		}
		$_POST['bbp_destination_topic'] = $to_id;
		$_REQUEST                       = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The form handlers under test check the nonce.

		$handler = array(
			'merge' => array( 'bbp_merge_topic_handler', 'bbp-merge-topic' ),
			'split' => array( 'bbp_split_topic_handler', 'bbp-split-topic' ),
			'move'  => array( 'bbp_move_reply_handler', 'bbp-move-reply' ),
		)[ $action ];

		try {
			$handler[0]( $handler[1] );
			$this->fail( 'The form was not saved: ' . implode( ', ', bbpress()->errors->get_error_codes() ) );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( 'topic', $e->getMessage() );
		}
	}

	/** Let bbPress recount the forums while the form is saved, as without this plugin. */
	private function use_bbpress_counts(): void {
		remove_all_actions( 'bbp_merged_topic', 1 );
		remove_all_actions( 'bbp_post_split_topic', 1 );
		remove_all_actions( 'bbp_post_move_reply', 1 );
		add_action( 'bbp_merged_topic', 'bbp_merge_topic_count', 1, 3 );
		add_action( 'bbp_post_split_topic', 'bbp_split_topic_count', 1, 3 );
		add_action( 'bbp_post_move_reply', 'bbp_move_reply_count', 1, 3 );
	}

	/**
	 * Run the scheduled recounts, as WP-Cron does.
	 *
	 * @return int Number of recounts.
	 */
	private function run_recounts(): int {
		$count = 0;
		foreach ( _get_cron_array() as $timestamp => $hooks ) {
			foreach ( $hooks[ Dropin::RECOUNT_FORUM_HOOK ] ?? array() as $event ) {
				wp_unschedule_event( $timestamp, Dropin::RECOUNT_FORUM_HOOK, $event['args'] );
				do_action_ref_array( Dropin::RECOUNT_FORUM_HOOK, $event['args'] );
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Get the stored counts of all forums, topics and users.
	 *
	 * @return array[] Counts by name.
	 */
	private function counts(): array {
		$counts = array();
		foreach ( $this->ids as $name => $id ) {
			if ( str_starts_with( $name, 'author ' ) ) {
				$counts[ $name ] = array( bbp_get_user_topic_count( $id, true ), bbp_get_user_reply_count( $id, true ) );
			} elseif ( bbp_is_forum( $id ) || bbp_is_topic( $id ) ) {
				foreach ( bbp_is_forum( $id ) ? self::FORUM_META : self::TOPIC_META as $key ) {
					$counts[ $name ][ $key ] = (int) get_post_meta( $id, $key, true );
				}
			}
		}

		return $counts;
	}

	/**
	 * After the background recounts, everything is counted as by bbPress.
	 *
	 * @param array[] $actions Forms to submit: action, source and destination.
	 * @param int     $forums  Number of forums that are recounted.
	 * @return void
	 */
	#[DataProvider( 'data_actions' )]
	public function test_counts_are_the_same_as_bbpress( array $actions, int $forums ): void {
		$this->create_forums();
		foreach ( $actions as $action ) {
			$this->submit( ...$action );
		}
		$this->assertSame( $forums, $this->run_recounts() );
		$counts = $this->counts();

		$this->recount_all_forums();
		$this->assertSame( $this->counts(), $counts, 'A full recount changes nothing.' );

		// The same actions on the same posts, counted by bbPress.
		$this->create_forums();
		$this->use_bbpress_counts();
		foreach ( $actions as $action ) {
			$this->submit( ...$action );
		}
		$this->assertSame( 0, $this->run_recounts() );

		$this->assertSame( $this->counts(), $counts );
	}

	/**
	 * Forms to submit, and the number of forums involved.
	 *
	 * @return array[]
	 */
	public static function data_actions(): array {
		return array(
			'merge in one forum'              => array( array( array( 'merge', 'child a', 'child b' ) ), 1 ),
			'merge into another forum'        => array( array( array( 'merge', 'child a', 'other b' ) ), 2 ),
			'merge into the parent forum'     => array( array( array( 'merge', 'child a', 'parent b' ) ), 2 ),
			'merge a pending topic'           => array( array( array( 'merge', 'child pending', 'child b' ) ), 1 ),
			'merge into a pending topic'      => array( array( array( 'merge', 'child a', 'other pending' ) ), 2 ),
			'split into a new topic'          => array( array( array( 'split', 'child a reply 0' ) ), 1 ),
			'split at a pending reply'        => array( array( array( 'split', 'child a reply 1' ) ), 1 ),
			'split into an existing topic'    => array( array( array( 'split', 'child a reply 0', 'other b' ) ), 2 ),
			'move into a new topic'           => array( array( array( 'move', 'child a reply 3' ) ), 1 ),
			'move a spam reply'               => array( array( array( 'move', 'child a reply 2', 'parent a' ) ), 2 ),
			'move an archived reply'          => array( array( array( 'move', 'child a archived', 'other a' ) ), 2 ),
			'move into an existing topic'     => array( array( array( 'move', 'child a reply 0', 'child b' ) ), 1 ),
			'several actions share a recount' => array(
				array(
					array( 'split', 'child a reply 3' ),
					array( 'merge', 'child a reply 3', 'child b' ),
					array( 'move', 'child b reply 0' ),
					array( 'merge', 'child a', 'other a' ),
					array( 'move', 'child b reply 3', 'other b' ),
				),
				2,
			),
		);
	}

	/** Topics and authors are counted right away, the page the moderator returns to shows them. */
	public function test_topics_and_authors_do_not_wait_for_the_recount(): void {
		$this->create_forums();
		$author_id = bbp_get_topic_author_id( $this->ids['child a'] );
		$topics    = bbp_get_user_topic_count( $author_id, true );
		$replies   = bbp_get_user_reply_count( $author_id, true );

		$this->submit( 'merge', 'child a', 'child b' );

		$this->assertSame( 5, bbp_get_topic_reply_count( $this->ids['child b'], true ) );
		$this->assertSame( $topics - 1, bbp_get_user_topic_count( $author_id, true ) );
		$this->assertSame( $replies + 1, bbp_get_user_reply_count( $author_id, true ) );
	}

	/** Wrong or missing counts are repaired by the recount, and a forum that is gone is skipped. */
	public function test_recount_repairs_the_counts(): void {
		$this->create_forums();
		$this->submit( 'move', 'child a reply 0', 'other a' );
		$this->run_recounts();
		$counts = $this->counts();

		delete_post_meta( $this->ids['child'], '_bbp_reply_count' );
		update_post_meta( $this->ids['other'], '_bbp_topic_count', 99 );
		do_action( Dropin::RECOUNT_FORUM_HOOK, $this->ids['child'] );
		do_action( Dropin::RECOUNT_FORUM_HOOK, $this->ids['other'] );
		do_action( Dropin::RECOUNT_FORUM_HOOK, $this->ids['child a'] );
		do_action( Dropin::RECOUNT_FORUM_HOOK, PHP_INT_MAX );

		$this->assertSame( $counts, $this->counts() );
	}

	/** Plugins can still act after the counts are updated. */
	public function test_bbpress_actions_still_run(): void {
		$this->create_forums();
		$this->submit( 'merge', 'child a', 'child b' );
		$this->submit( 'split', 'other a reply 0' );
		$this->submit( 'move', 'other b reply 0' );

		$this->assertSame( 1, did_action( 'bbp_merge_topic_count' ) );
		$this->assertSame( 1, did_action( 'bbp_split_topic_count' ) );
		$this->assertSame( 1, did_action( 'bbp_move_reply_count' ) );
	}
}
