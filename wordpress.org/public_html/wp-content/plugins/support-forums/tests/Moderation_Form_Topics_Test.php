<?php
/**
 * Tests the topics offered on the forms to merge or split a topic, or move a reply.
 *
 * @package support-forums
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The forms offer up to 100 topics, without loading or counting all topics of the forum.
 */
class Moderation_Form_Topics_Test extends WP_UnitTestCase {

	/**
	 * The number of topics created, used to date each one a minute after the previous.
	 *
	 * @var int
	 */
	private $clock = 0;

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

	/** Forget the topic query and the form. */
	public function tear_down(): void {
		bbpress()->topic_query = new stdClass();
		unset( $_GET['action'] );

		parent::tear_down();
	}

	/**
	 * Create topics in a forum, with titles in another order than their age.
	 *
	 * @param int    $forum_id Forum ID.
	 * @param int    $count    Number of topics.
	 * @param string $status   Post status.
	 * @return int[] Topic IDs, oldest first.
	 */
	private function create_topics( int $forum_id, int $count, string $status = 'publish' ): array {
		$topic_ids = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$topic_ids[] = self::factory()->post->create(
				array(
					'post_type'   => bbp_get_topic_post_type(),
					'post_parent' => $forum_id,
					'post_status' => $status,
					'post_title'  => 'Topic ' . strrev( (string) ( 1000 + $i ) ),
					'post_date'   => gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-01' ) + ( ++$this->clock ) * MINUTE_IN_SECONDS ),
				)
			);
		}

		return $topic_ids;
	}

	/**
	 * Open a form.
	 *
	 * @param string $action The form: merge, split or move.
	 * @return void
	 */
	private function open_form( string $action ): void {
		global $wp_query;

		$wp_query->bbp_is_topic_edit = 'move' !== $action;
		$wp_query->bbp_is_reply_edit = 'move' === $action;
		$_GET['action']              = $action;
	}

	/**
	 * Get the dropdown of a form, with the arguments its template uses.
	 *
	 * @param string $action   The form: merge, split or move.
	 * @param int    $forum_id Forum ID.
	 * @param int    $topic_id The topic the form is for.
	 * @return string HTML.
	 */
	private function dropdown( string $action, int $forum_id, int $topic_id ): string {
		$args = array(
			'post_type'   => bbp_get_topic_post_type(),
			'post_parent' => $forum_id,
			'selected'    => -1,
			'exclude'     => $topic_id,
			'select_id'   => 'bbp_destination_topic',
		);

		if ( 'move' !== $action ) {
			$args += array(
				'post_status' => array( bbp_get_public_status_id(), bbp_get_closed_status_id() ),
				'numberposts' => 100,
				'orderby'     => 'date',
			);
		}
		if ( 'merge' === $action ) {
			$args['order'] = 'DESC';
		}

		return bbp_get_dropdown( $args );
	}

	/**
	 * Get the topics of a dropdown.
	 *
	 * @param string $html HTML of the dropdown.
	 * @return int[] Topic IDs in the order they are offered.
	 */
	private function offered( string $html ): array {
		preg_match_all( '/<option[^>]* value="(\d+)"/', $html, $matches );

		return array_map( 'intval', $matches[1] );
	}

	/**
	 * The forms.
	 *
	 * @return array[]
	 */
	public static function data_forms(): array {
		return array(
			'merge a topic' => array( 'merge' ),
			'split a topic' => array( 'split' ),
			'move a reply'  => array( 'move' ),
		);
	}

	/**
	 * Up to 100 topics, the form is the same as without the limit.
	 *
	 * @param string $action The form.
	 * @return void
	 */
	#[DataProvider( 'data_forms' )]
	public function test_small_forum_offers_every_topic( string $action ): void {
		$forum_id = self::factory()->post->create( array( 'post_type' => bbp_get_forum_post_type() ) );
		$topics   = $this->create_topics( $forum_id, 7 );
		$this->create_topics( $forum_id, 2, bbp_get_closed_status_id() );
		$this->create_topics( $forum_id, 1, bbp_get_pending_status_id() );

		$without = $this->dropdown( $action, $forum_id, $topics[3] );
		$this->open_form( $action );

		$this->assertSame( $without, $this->dropdown( $action, $forum_id, $topics[3] ) );
		$this->assertCount( 'move' === $action ? 6 : 8, $this->offered( $without ) );
	}

	/**
	 * In a larger forum, the merge and split forms offer the same topics as without the limit.
	 *
	 * @param string $action The form.
	 * @return void
	 */
	#[TestWith( array( 'merge' ) )]
	#[TestWith( array( 'split' ) )]
	public function test_large_forum_offers_the_same_topics( string $action ): void {
		$forum_id = self::factory()->post->create( array( 'post_type' => bbp_get_forum_post_type() ) );
		$topics   = $this->create_topics( $forum_id, 104 );

		$without = $this->dropdown( $action, $forum_id, $topics[2] );
		$this->open_form( $action );

		$this->assertSame( $without, $this->dropdown( $action, $forum_id, $topics[2] ) );
		$this->assertCount( 100, $this->offered( $without ) );
	}

	/** In a larger forum, the form to move a reply offers the 100 newest topics by title. */
	public function test_large_forum_offers_the_newest_topics_to_move_to(): void {
		$forum_id = self::factory()->post->create( array( 'post_type' => bbp_get_forum_post_type() ) );
		$topics   = $this->create_topics( $forum_id, 104 );

		$this->open_form( 'move' );
		$offered = $this->offered( $this->dropdown( 'move', $forum_id, $topics[103] ) );
		$titles  = array_map( 'get_the_title', $offered );
		$sorted  = $titles;
		sort( $sorted );

		$this->assertEqualsCanonicalizing( array_slice( $topics, 3, 100 ), $offered );
		$this->assertSame( $sorted, $titles );
	}

	/** The form checks for another topic without counting them all. */
	public function test_other_topics_are_not_counted(): void {
		$forum_id = self::factory()->post->create( array( 'post_type' => bbp_get_forum_post_type() ) );
		$topics   = $this->create_topics( $forum_id, 1 );
		$args     = array(
			'show_stickies' => false,
			'post_parent'   => $forum_id,
			'post__not_in'  => $topics,
		);

		$this->open_form( 'merge' );
		$this->assertFalse( bbp_has_topics( $args ) );

		$this->create_topics( $forum_id, 2 );
		$this->assertTrue( bbp_has_topics( $args ) );
		$this->assertSame( 1, bbpress()->topic_query->post_count );
		$this->assertTrue( bbpress()->topic_query->get( 'no_found_rows' ) );

		unset( $_GET['action'] );
		$this->assertTrue( bbp_has_topics( $args ) );
		$this->assertSame( 2, bbpress()->topic_query->post_count );
	}

	/** Other dropdowns on these pages keep their arguments. */
	public function test_other_dropdowns_are_not_changed(): void {
		$forums = self::factory()->post->create_many( 3, array( 'post_type' => bbp_get_forum_post_type() ) );

		$this->open_form( 'move' );

		$this->assertCount( 3, $forums );
		$this->assertCount( 3, $this->offered( bbp_get_dropdown( array( 'numberposts' => 3 ) ) ) );
	}
}
