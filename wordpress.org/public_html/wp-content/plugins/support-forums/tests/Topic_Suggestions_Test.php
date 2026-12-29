<?php
/**
 * Tests the topic suggestions in wp-admin.
 *
 * @package support-forums
 */

declare( strict_types = 1 );

/**
 * Suggestions stop at the number bbPress asks for.
 */
class Topic_Suggestions_Test extends WP_UnitTestCase {

	/** Load the bbPress admin class, which bbPress only does in wp-admin. */
	public function set_up(): void {
		parent::set_up();

		require_once bbpress()->includes_dir . 'admin/classes/class-bbp-admin.php';
		$admin = ( new ReflectionClass( 'BBP_Admin' ) )->newInstanceWithoutConstructor();
		add_action( 'wp_ajax_bbp_suggest_topic', array( $admin, 'suggest_topic' ) );

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', array( $this, 'get_wp_die_handler' ) );

		$moderator_id = self::factory()->user->create();
		get_userdata( $moderator_id )->set_role( bbp_get_moderator_role() );
		wp_set_current_user( $moderator_id );
	}

	/** Clear the request. */
	public function tear_down(): void {
		unset( $_REQUEST['q'], $_REQUEST['_ajax_nonce'] );

		parent::tear_down();
	}

	/**
	 * Create topics, oldest first.
	 *
	 * @param int $count Number of topics.
	 * @return void
	 */
	private function create_topics( int $count ): void {
		$forum_id = bbp_insert_forum( array( 'post_title' => 'Support' ) );
		for ( $i = 1; $i <= $count; $i++ ) {
			self::factory()->post->create(
				array(
					'post_type'   => bbp_get_topic_post_type(),
					'post_parent' => $forum_id,
					'post_title'  => "Printer $i",
					'post_date'   => gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-01' ) + $i * MINUTE_IN_SECONDS ),
				)
			);
		}
	}

	/**
	 * Request suggestions.
	 *
	 * @param string $search Search terms.
	 * @return string[] Suggested titles.
	 */
	private function suggest( string $search ): array {
		$_REQUEST['q']           = $search;
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'bbp_suggest_topic_nonce' );

		ob_start();
		try {
			do_action( 'wp_ajax_bbp_suggest_topic' );
		} catch ( WPDieException $e ) {
			unset( $e ); // Every response ends this way.
		}
		$output = trim( ob_get_clean() );

		return $output ? preg_replace( '/^\d+ - /', '', explode( "\n", $output ) ) : array();
	}

	/** The 10 newest matching topics are suggested. */
	public function test_suggestions_are_limited(): void {
		$this->create_topics( 12 );
		self::factory()->post->create(
			array(
				'post_type'    => bbp_get_topic_post_type(),
				'post_title'   => 'Scanner',
				'post_content' => 'Something else.',
			)
		);

		$expected = array();
		for ( $i = 12; $i > 2; $i-- ) {
			$expected[] = "Printer $i";
		}

		$this->assertSame( $expected, $this->suggest( 'Printer' ) );
		$this->assertSame( array(), $this->suggest( 'Keyboard' ) );
	}

	/** The number bbPress lets plugins change still applies, including no limit. */
	public function test_number_can_be_filtered(): void {
		$this->create_topics( 12 );

		add_filter( 'bbp_suggest_topic_count', fn() => 3 );
		$this->assertSame( array( 'Printer 12', 'Printer 11', 'Printer 10' ), $this->suggest( 'Printer' ) );

		add_filter( 'bbp_suggest_topic_count', fn() => -1, 11 );
		$this->assertCount( 12, $this->suggest( 'Printer' ) );
	}

	/** Other queries can still turn off the limit. */
	public function test_other_queries_are_not_limited(): void {
		$this->create_topics( 12 );

		$this->assertCount(
			12,
			get_posts(
				array(
					'post_type'      => bbp_get_topic_post_type(),
					'posts_per_page' => 10,
					'nopaging'       => true,
				)
			)
		);
	}
}
