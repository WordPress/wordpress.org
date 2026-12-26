<?php
/**
 * Tests the tag counts when a moderator merges topic tags.
 *
 * @package support-forums
 */

declare( strict_types = 1 );

/**
 * Tags are counted once after a merge, and counting always continues as usual after it.
 */
class Topic_Tag_Merge_Test extends WP_UnitTestCase {

	/**
	 * Number of times the tag that is merged into was counted.
	 *
	 * @var int
	 */
	private $counted = 0;

	/** Set up a user who can edit tags, and keep the form handler from exiting. */
	public function set_up(): void {
		parent::set_up();

		$user_id = self::factory()->user->create();
		get_userdata( $user_id )->set_role( bbp_get_keymaster_role() );
		wp_set_current_user( $user_id );

		add_filter( 'wp_redirect', array( $this, 'throw_redirect' ) );
	}

	/** Clear the submitted form. */
	public function tear_down(): void {
		wp_defer_term_counting( false );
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
	 * Create topics with tags.
	 *
	 * @param int      $count  Number of topics.
	 * @param string[] $tags   Tag names.
	 * @param string   $status Post status.
	 * @return int[] Topic IDs.
	 */
	private function create_topics( int $count, array $tags, string $status = 'publish' ): array {
		$topic_ids = self::factory()->post->create_many(
			$count,
			array(
				'post_type'   => bbp_get_topic_post_type(),
				'post_status' => $status,
			)
		);
		foreach ( $topic_ids as $topic_id ) {
			wp_set_object_terms( $topic_id, $tags, bbp_get_topic_tag_tax_id() );
		}

		return $topic_ids;
	}

	/**
	 * Submit the form to merge a tag into another.
	 *
	 * @param string $from  Slug of the tag to merge.
	 * @param string $into  Name of the tag to merge into.
	 * @param string $nonce Nonce action, if not the right one.
	 * @return string The redirect target, empty if the tags were not merged.
	 */
	private function merge( string $from, string $into, string $nonce = '' ): string {
		$tag_id   = get_term_by( 'slug', $from, bbp_get_topic_tag_tax_id() )->term_id;
		$_POST    = array(
			'tag-id'            => $tag_id,
			'tag-existing-name' => $into,
			'_wpnonce'          => wp_create_nonce( $nonce ? $nonce : 'merge-tag_' . $tag_id ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The form handler under test checks the nonce.

		try {
			do_action( 'bbp_post_request', 'bbp-merge-topic-tag' );
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}

		return '';
	}

	/** After a merge the counts are right, and the tag was counted once. */
	public function test_merge_counts_the_topics_once(): void {
		$both = $this->create_topics( 2, array( 'photo', 'photos' ) );
		$from = $this->create_topics( 3, array( 'photo', 'media' ) );
		$this->create_topics( 1, array( 'photo' ), bbp_get_spam_status_id() );
		$into = $this->create_topics( 1, array( 'photos' ) );

		$tag = get_term_by( 'slug', 'photos', bbp_get_topic_tag_tax_id() );
		add_action(
			'edited_term_taxonomy',
			function ( $tt_id ) use ( $tag ) {
				$this->counted += (int) ( (int) $tt_id === $tag->term_taxonomy_id );
			}
		);

		$this->assertNotSame( '', $this->merge( 'photo', 'photos' ) );

		$this->assertFalse( get_term_by( 'slug', 'photo', bbp_get_topic_tag_tax_id() ) );
		$this->assertSame( 6, get_term( $tag->term_id )->count );
		$this->assertSame( 3, get_term_by( 'slug', 'media', bbp_get_topic_tag_tax_id() )->count );
		$this->assertSame( 1, $this->counted );
		foreach ( array_merge( $both, $from, $into ) as $topic_id ) {
			$this->assertTrue( has_term( 'photos', bbp_get_topic_tag_tax_id(), $topic_id ) );
		}
		$this->assertFalse( wp_defer_term_counting() );
	}

	/** Counting continues as usual after a merge that is refused. */
	public function test_counting_continues_after_an_error(): void {
		$this->create_topics( 1, array( 'photo' ) );
		$this->create_topics( 1, array( 'photos' ) );

		$this->assertSame( '', $this->merge( 'photo', 'photos', 'wrong' ) );
		$this->assertTrue( bbp_has_errors() );
		$this->assertFalse( wp_defer_term_counting() );

		$this->create_topics( 1, array( 'photo' ) );
		$this->assertSame( 2, get_term_by( 'slug', 'photo', bbp_get_topic_tag_tax_id() )->count );
	}

	/** Topics moved before a merge was stopped are counted at the end of the request. */
	public function test_counts_are_updated_when_a_merge_is_stopped(): void {
		$this->create_topics( 3, array( 'photo' ) );
		$this->create_topics( 1, array( 'photos' ) );

		$moved = 0;
		add_action(
			'set_object_terms',
			function () use ( &$moved ) {
				if ( 2 === ++$moved ) {
					throw new RuntimeException( 'stopped' );
				}
			}
		);
		$this->assertSame( 'stopped', $this->merge( 'photo', 'photos' ) );
		$this->assertSame( 1, get_term_by( 'slug', 'photos', bbp_get_topic_tag_tax_id() )->count );

		// Core's own shutdown callbacks would end the output buffers of the test runner.
		remove_all_actions( 'shutdown', 1 );
		do_action( 'shutdown' );

		$this->assertSame( 3, get_term_by( 'slug', 'photos', bbp_get_topic_tag_tax_id() )->count );
		$this->assertFalse( wp_defer_term_counting() );
	}

	/** Other actions count as usual. */
	public function test_other_actions_are_not_deferred(): void {
		$deferred = null;
		add_action(
			'bbp_post_request',
			function () use ( &$deferred ) {
				$deferred = wp_defer_term_counting();
			},
			1
		);
		do_action( 'bbp_post_request', 'bbp-new-topic' );

		$this->assertFalse( $deferred );
	}
}
