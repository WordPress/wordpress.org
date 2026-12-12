<?php
/**
 * Tests for the to-do state in the Posts screen.
 *
 * @package wp-i18n-teams
 */

use WordPressdotorg\I18nTeams\Posts_List;

defined( 'ABSPATH' ) || die();

/**
 * Covers the to-do state after each title on the Polyglots site's Posts screen.
 */
class WPorg_I18n_Teams_Posts_List_Test extends WP_UnitTestCase {

	/**
	 * When the test post was marked done: 4 November 2026, 08:46:48 UTC.
	 */
	const DONE_AT = 1793782008;

	/**
	 * Works on a site at the Polyglots address, with o2's to-do taxonomy registered as o2 does.
	 */
	public function set_up(): void {
		parent::set_up();

		$polyglots = $this->factory()->blog->create(
			[
				'domain' => 'make.wordpress.org',
				'path'   => '/polyglots/',
			]
		);
		switch_to_blog( $polyglots );

		register_taxonomy(
			Posts_List\TAXONOMY,
			'post',
			[
				'public'    => true,
				'label'     => 'o2 To Do',
				'query_var' => 'resolved',
				'rewrite'   => false,
				'show_ui'   => false,
			]
		);
	}

	/**
	 * Leaves the Polyglots site and puts back what the test changed.
	 */
	public function tear_down(): void {
		unregister_taxonomy( Posts_List\TAXONOMY );

		while ( ms_is_switched() ) {
			restore_current_blog();
		}

		parent::tear_down();
	}

	/**
	 * Creates a post with a state and log entries, stored the way o2 stores them.
	 *
	 * @param string $state   The term o2 stores, or an empty string for none.
	 * @param array  $entries Log entries.
	 * @param string $type    Post type.
	 * @return int The post ID.
	 */
	protected function create_post( string $state, array $entries = [], string $type = 'post' ): int {
		$post_id = $this->factory()->post->create( [ 'post_type' => $type ] );

		if ( $state ) {
			wp_set_post_terms( $post_id, $state, Posts_List\TAXONOMY );
		}

		foreach ( $entries as $entry ) {
			add_post_meta( $post_id, Posts_List\LOG_META_KEY, $entry );
		}

		return $post_id;
	}

	/**
	 * Gets what the Posts screen shows after a post's title, besides WordPress's own states.
	 *
	 * The Posts screen has loaded, unless the test says otherwise.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	protected function get_state_html( int $post_id ): string {
		do_action( 'load-edit.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's hook.

		return implode( '', apply_filters( 'display_post_states', [], get_post( $post_id ) ) );
	}

	/**
	 * A post to do says so.
	 */
	public function test_to_do_post_shows_to_do(): void {
		$this->assertSame(
			'<span class="wporg-todo-state is-unresolved">To-do</span>',
			$this->get_state_html( $this->create_post( 'unresolved' ) )
		);
	}

	/**
	 * A post without a state shows nothing.
	 *
	 * @dataProvider data_no_state
	 *
	 * @param string $state The term o2 stores.
	 */
	public function test_post_without_state_shows_nothing( string $state ): void {
		$this->assertSame( '', $this->get_state_html( $this->create_post( $state ) ) );
	}

	/**
	 * Terms that mean no state.
	 *
	 * @return array[]
	 */
	public static function data_no_state(): array {
		return [
			'no term'      => [ '' ],
			// What o2 stores when a to-do is cleared.
			'cleared'      => [ 'normal' ],
			'unknown term' => [ 'later' ],
		];
	}

	/**
	 * WordPress's own states stay, and the to-do state follows them.
	 */
	public function test_keeps_other_states(): void {
		do_action( 'load-edit.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's hook.

		$states = apply_filters( 'display_post_states', [ 'draft' => 'Draft' ], get_post( $this->create_post( 'unresolved' ) ) );

		$this->assertSame( [ 'draft', 'o2_todo' ], array_keys( $states ) );
	}

	/**
	 * A done post shows who marked it done, and when on hover, from o2's log.
	 */
	public function test_done_post_shows_who_marked_it_and_when(): void {
		$this->factory()->user->create(
			[
				'user_login'    => 'jdoe',
				'user_nicename' => 'jane-doe',
				'display_name'  => 'Jane Doe',
			]
		);
		$post_id = $this->create_post(
			'resolved',
			[
				[
					'user_login' => 'jdoe',
					'new_state'  => 'resolved',
					'timestamp'  => self::DONE_AT,
				],
			]
		);

		$this->assertSame(
			'<span class="wporg-todo-state is-resolved" title="Marked done by Jane Doe on November 4, 2026 at 8:46 am">Done by @jane-doe</span>',
			$this->get_state_html( $post_id )
		);
	}

	/**
	 * When a post was marked done again, the latest entry is shown.
	 */
	public function test_done_post_shows_the_latest_entry(): void {
		$this->factory()->user->create( [ 'user_login' => 'first' ] );
		$this->factory()->user->create( [ 'user_login' => 'second' ] );
		$post_id = $this->create_post(
			'resolved',
			[
				[
					'user_login' => 'first',
					'new_state'  => 'resolved',
					'timestamp'  => self::DONE_AT - DAY_IN_SECONDS,
				],
				[
					'user_login' => 'first',
					'new_state'  => '',
					'timestamp'  => self::DONE_AT - HOUR_IN_SECONDS,
				],
				[
					'user_login' => 'second',
					'new_state'  => 'resolved',
					'timestamp'  => self::DONE_AT,
				],
			]
		);

		$this->assertStringEndsWith( '>Done by @second</span>', $this->get_state_html( $post_id ) );
	}

	/**
	 * A done post names no one when its log does not end with marking it done.
	 *
	 * @dataProvider data_done_without_matching_entry
	 *
	 * @param array $entries Log entries.
	 */
	public function test_done_post_without_matching_entry_shows_done( array $entries ): void {
		$this->assertSame(
			'<span class="wporg-todo-state is-resolved">Done</span>',
			$this->get_state_html( $this->create_post( 'resolved', $entries ) )
		);
	}

	/**
	 * Logs that do not say who marked the post done.
	 *
	 * @return array[]
	 */
	public static function data_done_without_matching_entry(): array {
		return [
			'no log'                      => [ [] ],
			'last entry is another state' => [
				[
					[
						'user_login' => 'someone',
						'new_state'  => 'unresolved',
						'timestamp'  => self::DONE_AT,
					],
				],
			],
			'entry without a user'        => [
				[
					[
						'user_login' => '',
						'new_state'  => 'resolved',
						'timestamp'  => self::DONE_AT,
					],
				],
			],
			'entry without a time'        => [
				[
					[
						'user_login' => 'someone',
						'new_state'  => 'resolved',
					],
				],
			],
			'entry that is not an array'  => [ [ 'resolved' ] ],
			'username that is not text'   => [
				[
					[
						'user_login' => [ 'someone' ],
						'new_state'  => 'resolved',
						'timestamp'  => self::DONE_AT,
					],
				],
			],
			'time that is a list'         => [
				[
					[
						'user_login' => 'someone',
						'new_state'  => 'resolved',
						'timestamp'  => [ self::DONE_AT ],
					],
				],
			],
			'time that is not a number'   => [
				[
					[
						'user_login' => 'someone',
						'new_state'  => 'resolved',
						'timestamp'  => 'yesterday',
					],
				],
			],
		];
	}

	/**
	 * A deleted account is shown by the username in the log, escaped.
	 */
	public function test_done_post_by_a_removed_user_shows_the_logged_username_escaped(): void {
		$post_id = $this->create_post(
			'resolved',
			[
				[
					'user_login' => 'gone<b>',
					'new_state'  => 'resolved',
					'timestamp'  => self::DONE_AT,
				],
			]
		);

		$output = $this->get_state_html( $post_id );

		$this->assertStringContainsString( '>Done by @gone&lt;b&gt;</span>', $output );
		$this->assertStringNotContainsString( '<b>', $output );
	}

	/**
	 * A display name with markup or quotes stays text in the hover line.
	 */
	public function test_done_post_escapes_the_display_name(): void {
		$this->factory()->user->create(
			[
				'user_login'   => 'quoter',
				'display_name' => 'Jane "JD" <i>Doe</i>',
			]
		);
		$post_id = $this->create_post(
			'resolved',
			[
				[
					'user_login' => 'quoter',
					'new_state'  => 'resolved',
					'timestamp'  => self::DONE_AT,
				],
			]
		);

		$output = $this->get_state_html( $post_id );

		$this->assertStringNotContainsString( '<i>', $output );
		$this->assertMatchesRegularExpression( '/title="Marked done by Jane &quot;JD&quot; (&lt;i&gt;)?Doe(&lt;\/i&gt;)? on November 4, 2026 at 8:46 am"/', $output );
	}

	/**
	 * Quick Edit draws the row again, with the state.
	 */
	public function test_quick_edit_keeps_the_state(): void {
		do_action( 'wp_ajax_inline-save' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core's hook.

		$this->assertSame(
			[ 'o2_todo' => '<span class="wporg-todo-state is-unresolved">To-do</span>' ],
			apply_filters( 'display_post_states', [], get_post( $this->create_post( 'unresolved' ) ) )
		);
	}

	/**
	 * Other screens, like the menu editor, list post states without it.
	 */
	public function test_nothing_is_added_on_other_screens(): void {
		$this->assertSame( [], apply_filters( 'display_post_states', [], get_post( $this->create_post( 'unresolved' ) ) ) );
	}

	/**
	 * Nothing is added for pages, or on other sites.
	 */
	public function test_nothing_is_added_for_pages_or_other_sites(): void {
		$this->assertSame( '', $this->get_state_html( $this->create_post( 'unresolved', [], 'page' ) ), 'Pages' );

		switch_to_blog(
			$this->factory()->blog->create(
				[
					'domain' => 'make.wordpress.org',
					'path'   => '/meta/',
				]
			)
		);
		$this->assertSame( '', $this->get_state_html( $this->create_post( 'unresolved' ) ), 'Another site' );
	}
}
