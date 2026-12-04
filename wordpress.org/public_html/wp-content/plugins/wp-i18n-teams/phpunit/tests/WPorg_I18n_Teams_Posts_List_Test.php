<?php
/**
 * Tests for the to-do state in the Posts screen.
 *
 * @package wp-i18n-teams
 */

use WordPressdotorg\I18nTeams\Posts_List;

defined( 'ABSPATH' ) || die();

/**
 * Covers the To-do column and filter on the Polyglots site's Posts screen.
 */
class WPorg_I18n_Teams_Posts_List_Test extends WP_UnitTestCase {

	/**
	 * When the test post was marked done: 4 November 2026, 08:46:48 UTC.
	 */
	const DONE_AT = 1793782008;

	/**
	 * The main query before the test replaced it.
	 *
	 * @var WP_Query|null
	 */
	protected $saved_main_query;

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

		$this->register_o2_taxonomy();

		$this->saved_main_query = $GLOBALS['wp_the_query'] ?? null;
	}

	/**
	 * Leaves the Polyglots site and puts back what the test changed.
	 */
	public function tear_down(): void {
		unset( $_GET['resolved'], $GLOBALS['typenow'], $GLOBALS['current_screen'] );
		$GLOBALS['wp_the_query'] = $this->saved_main_query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts back the main query the test replaced.

		unregister_taxonomy( Posts_List\TAXONOMY );

		while ( ms_is_switched() ) {
			restore_current_blog();
		}

		parent::tear_down();
	}

	/**
	 * Registers the taxonomy with the arguments o2's to-do module uses.
	 */
	protected function register_o2_taxonomy(): void {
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
	 * Creates a post with a state and log entries, stored the way o2 stores them.
	 *
	 * @param string $state   `unresolved`, `resolved`, or an empty string for no state.
	 * @param array  $entries Log entries.
	 * @return int The post ID.
	 */
	protected function create_post( string $state, array $entries = [] ): int {
		$post_id = $this->factory()->post->create();

		if ( $state ) {
			wp_set_post_terms( $post_id, $state, Posts_List\TAXONOMY );
		}

		foreach ( $entries as $entry ) {
			add_post_meta( $post_id, Posts_List\LOG_META_KEY, $entry );
		}

		return $post_id;
	}

	/**
	 * Gets what the column shows for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	protected function render_column( int $post_id ): string {
		ob_start();
		Posts_List\render_column( Posts_List\COLUMN, $post_id );

		return ob_get_clean();
	}

	/**
	 * Gets the filter dropdown.
	 *
	 * @param string $post_type Post type of the screen.
	 * @return string
	 */
	protected function render_filter( string $post_type = 'post' ): string {
		ob_start();
		Posts_List\render_filter( $post_type );

		return ob_get_clean();
	}

	/**
	 * Makes the request one for the Posts screen in wp-admin.
	 */
	protected function enter_posts_screen(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		set_current_screen( 'edit-post' );
	}

	/**
	 * Runs a query as the Posts screen's main query.
	 *
	 * @param string $state Value of the `resolved` filter.
	 * @return int[] Post IDs.
	 */
	protected function query_posts_screen( string $state ): array {
		$this->enter_posts_screen();

		$query                   = new WP_Query();
		$GLOBALS['wp_the_query'] = $query; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The query stands in for the Posts screen's main query.

		return array_map(
			'intval',
			$query->query(
				[
					'post_type'      => 'post',
					'resolved'       => $state,
					'fields'         => 'ids',
					'posts_per_page' => -1,
					'orderby'        => 'ID',
					'order'          => 'ASC',
				]
			)
		);
	}

	/**
	 * The column comes right after the title.
	 */
	public function test_column_is_added_after_the_title(): void {
		$columns = Posts_List\add_column(
			[
				'cb'     => '<input type="checkbox" />',
				'title'  => 'Title',
				'author' => 'Author',
			]
		);

		$this->assertSame( [ 'cb', 'title', Posts_List\COLUMN, 'author' ], array_keys( $columns ) );
		$this->assertSame( 'To-do', $columns[ Posts_List\COLUMN ] );
	}

	/**
	 * Other sites keep their Posts screen as it is, even with o2 to-dos turned on.
	 */
	public function test_nothing_changes_on_other_sites(): void {
		$post_id = $this->create_post( 'resolved' );
		$other   = $this->factory()->blog->create(
			[
				'domain' => 'make.wordpress.org',
				'path'   => '/meta/',
			]
		);
		switch_to_blog( $other );

		$columns = [ 'title' => 'Title' ];

		$this->assertSame( $columns, Posts_List\add_column( $columns ) );
		$this->assertSame( '', $this->render_column( $post_id ) );
		$this->assertSame( '', $this->render_filter() );

		// The site's own posts, none with a state: the query still looks for a "normal" term, and finds none.
		$this->assertSame( [], $this->query_posts_screen( Posts_List\NO_STATE ) );
	}

	/**
	 * The Polyglots site keeps its Posts screen as it is when o2's to-dos are turned off.
	 */
	public function test_nothing_changes_without_o2_todos(): void {
		unregister_taxonomy( Posts_List\TAXONOMY );

		$columns = [ 'title' => 'Title' ];

		$this->assertSame( $columns, Posts_List\add_column( $columns ) );
		$this->assertSame( '', $this->render_filter() );
	}

	/**
	 * Each post shows its state.
	 *
	 * @dataProvider data_states
	 *
	 * @param string $state What o2 stores.
	 * @param string $label What the column shows.
	 * @param string $slug  The state's slug in the class name.
	 */
	public function test_column_shows_the_state( string $state, string $label, string $slug ): void {
		$output = $this->render_column( $this->create_post( $state ) );

		$this->assertSame( sprintf( '<span class="wporg-todo-state is-%s">%s</span>', $slug, $label ), $output );
	}

	/**
	 * States o2 stores, and how the column shows them.
	 *
	 * @return array[]
	 */
	public static function data_states(): array {
		return [
			'to-do'        => [ 'unresolved', 'To-do', 'unresolved' ],
			'no status'    => [ '', 'No status', 'normal' ],
			// o2 itself reads a term it doesn't know as no state.
			'unknown term' => [ 'later', 'No status', 'normal' ],
		];
	}

	/**
	 * A done post shows who marked it done and when, from o2's log.
	 */
	public function test_done_post_shows_who_marked_it_and_when(): void {
		$user_id = $this->factory()->user->create(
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
			'<span class="wporg-todo-state is-resolved">Done</span>'
			. '<span class="wporg-todo-done-by" title="Marked done by Jane Doe on November 4, 2026 at 8:46 am">by @jane-doe <span class="wporg-todo-done-on">2026/11/04</span></span>',
			$this->render_column( $post_id )
		);
		$this->assertNotEmpty( $user_id );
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

		$output = $this->render_column( $post_id );

		$this->assertStringContainsString( 'by @second <span class="wporg-todo-done-on">2026/11/04</span>', $output );
		$this->assertStringNotContainsString( '@first', $output );
	}

	/**
	 * A done post shows no name when its log does not end with marking it done.
	 *
	 * @dataProvider data_done_without_matching_entry
	 *
	 * @param array $entries Log entries.
	 */
	public function test_done_post_without_matching_entry_shows_no_name( array $entries ): void {
		$output = $this->render_column( $this->create_post( 'resolved', $entries ) );

		$this->assertSame( '<span class="wporg-todo-state is-resolved">Done</span>', $output );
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

		$output = $this->render_column( $post_id );

		$this->assertStringContainsString( 'by @gone&lt;b&gt; <span class="wporg-todo-done-on">2026/11/04</span>', $output );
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

		$output = $this->render_column( $post_id );

		$this->assertStringNotContainsString( '<i>', $output );
		$this->assertMatchesRegularExpression( '/title="Marked done by Jane &quot;JD&quot; (&lt;i&gt;)?Doe(&lt;\/i&gt;)? on November 4, 2026 at 8:46 am"/', $output );
	}

	/**
	 * The filter offers every state and keeps the one in use selected.
	 */
	public function test_filter_offers_each_state(): void {
		$_GET['resolved'] = 'resolved';

		$output = $this->render_filter();

		$this->assertStringContainsString( '<select name="resolved" id="filter-by-todo-state">', $output );
		$this->assertStringContainsString( '<option value="">All to-do states</option>', $output );
		$this->assertStringContainsString( '<option value="unresolved">To-do</option>', $output );
		$this->assertStringContainsString( "<option value=\"resolved\" selected='selected'>Done</option>", $output );
		$this->assertStringContainsString( '<option value="normal">No status</option>', $output );
	}

	/**
	 * The filter is only on the Posts screen.
	 */
	public function test_filter_is_only_on_the_posts_screen(): void {
		$this->assertSame( '', $this->render_filter( 'page' ) );
	}

	/**
	 * Filtering by No status lists the posts that have no state.
	 */
	public function test_no_status_filter_lists_posts_without_a_state(): void {
		// A new site starts with a "Hello world!" post, which has no state either.
		$existing_posts = get_posts(
			[
				'fields'         => 'ids',
				'post_status'    => 'any',
				'posts_per_page' => -1,
			]
		);
		foreach ( $existing_posts as $existing ) {
			wp_delete_post( $existing, true );
		}

		$todo  = $this->create_post( 'unresolved' );
		$done  = $this->create_post( 'resolved' );
		$plain = $this->create_post( '' );

		$this->assertSame( [ $plain ], $this->query_posts_screen( Posts_List\NO_STATE ) );

		// To-do and Done go through o2's own query var.
		$this->assertSame( [ $todo ], $this->query_posts_screen( 'unresolved' ) );
		$this->assertSame( [ $done ], $this->query_posts_screen( 'resolved' ) );
	}

	/**
	 * Queries other than the Posts screen's own are left alone.
	 */
	public function test_no_status_filter_leaves_other_queries_alone(): void {
		$this->create_post( '' );
		$this->enter_posts_screen();

		$query = new WP_Query();
		$posts = $query->query(
			[
				'post_type' => 'post',
				'resolved'  => Posts_List\NO_STATE,
				'fields'    => 'ids',
			]
		);

		$this->assertSame( [], $posts, 'A secondary query looks for the "normal" term, which does not exist.' );
	}

	/**
	 * The styles keep the state visible on phones, without repeating the column's name, on the Posts screen only.
	 */
	public function test_styles_are_only_printed_for_posts(): void {
		$GLOBALS['typenow'] = 'post'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp-admin sets it for the screen's post type.
		ob_start();
		Posts_List\print_styles();
		$posts = ob_get_clean();

		$GLOBALS['typenow'] = 'page'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp-admin sets it for the screen's post type.
		ob_start();
		Posts_List\print_styles();
		$pages = ob_get_clean();

		// A share of the table like core's Author column, so the title keeps room on narrow screens.
		$this->assertStringContainsString( '.fixed .column-o2_todo { width: 10%; }', $posts );
		// The title is a `th` in current WordPress and a `td` before, so the rules name neither.
		$this->assertStringContainsString( ':not(.no-items) .column-primary ~ td.column-o2_todo:not(.hidden) { display: block; padding-inline-start: 48px; }', $posts );
		$this->assertStringContainsString( ':not(.no-items) .column-primary ~ td.column-o2_todo::before { content: none; }', $posts );
		$this->assertStringContainsString( 'overflow-wrap: anywhere;', $posts );
		$this->assertSame( '', $pages );
	}
}
