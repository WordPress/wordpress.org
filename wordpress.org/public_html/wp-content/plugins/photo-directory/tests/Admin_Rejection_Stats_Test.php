<?php
/**
 * Tests rejection statistics and their admin lists.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use WordPressdotorg\Photo_Directory\Admin;
use WordPressdotorg\Photo_Directory\Registrations;
use WordPressdotorg\Photo_Directory\Retraction;
use WordPressdotorg\Photo_Directory\User;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/** Rejection counts and linked lists must describe the same photos. */
class Admin_Rejection_Stats_Test extends WP_UnitTestCase {

	/** Loads and registers the admin query filters. */
	public function set_up(): void {
		parent::set_up();
		require_once dirname( __DIR__ ) . '/inc/admin.php';
		set_current_screen( 'edit-photo' );
		Admin::init();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/** Restores the frontend context. */
	public function tear_down(): void {
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Creates rejected photos of several reasons and dates, plus a published photo.
	 *
	 * @return array
	 */
	private function fixtures(): array {
		$author    = self::factory()->user->create();
		$other     = self::factory()->user->create();
		$today     = current_time( 'mysql' );
		$yesterday = ( new DateTimeImmutable( 'yesterday', wp_timezone() ) )->format( 'Y-m-d H:i:s' );
		$ids       = [];
		foreach ( [
			'ordinary'         => 'faces',
			'older'            => 'faces',
			'retracted'        => Retraction::REJECTION_REASON,
			'submission_error' => 'submission-error',
			'missing_reason'   => '',
			'other_author'     => 'faces',
		] as $name => $reason ) {
			$id = Helpers::create_photo(
				[
					'post_status' => 'reject',
					'post_author' => 'other_author' === $name ? $other : $author,
					'post_date'   => 'older' === $name ? $yesterday : $today,
				]
			);
			if ( $reason ) {
				update_post_meta( $id, 'rejected_reason', $reason );
			}
			$ids[ $name ] = $id;
		}
		$ids['published'] = Helpers::create_photo(
			[
				'post_status' => 'publish',
				'post_author' => $author,
			]
		);
		// Published counts must not acquire rejection-reason filtering.
		update_post_meta( $ids['published'], 'rejected_reason', Retraction::REJECTION_REASON );
		return [ $author, $ids ];
	}

	/** Daily counts use the same exclusions while published counts remain unaffected. */
	public function test_daily_rejection_count_matches_reason_exclusions(): void {
		[ $author ] = $this->fixtures();
		$this->assertSame( 2, User::count_rejected_photos( $author ) );
		$this->assertSame( 4, User::count_rejected_photos( $author, false ) );
		$this->assertSame( 1, User::count_photos_for_today( 'reject', $author ) );
		$this->assertSame( 1, User::count_photos_for_today( [ 'reject' ], $author ) );
		$this->assertSame( 1, User::count_photos_for_today( 'publish', $author ) );
	}

	/**
	 * Runs an admin list query with the indicated main-query context.
	 *
	 * @param array $args Query arguments.
	 * @param bool  $main Whether to make this the main query.
	 * @return int[]
	 */
	private function run_list( array $args, bool $main = true ): array {
		$previous = $GLOBALS['wp_the_query'];
		$query    = new WP_Query();
		if ( $main ) {
			$GLOBALS['wp_the_query'] = $query;
		}
		try {
			return $query->query(
				$args + [
					'fields'         => 'ids',
					'posts_per_page' => -1,
				]
			);
		} finally {
			$GLOBALS['wp_the_query'] = $previous;
		}
	}

	/**
	 * Extracts a link's query parameters from rendered HTML.
	 *
	 * @param string $html Rendered HTML.
	 * @param string $pattern Pattern selecting the intended link.
	 * @return array
	 */
	private function link_args( string $html, string $pattern ): array {
		$this->assertSame( 1, preg_match( $pattern, $html, $matches ) );
		parse_str( wp_parse_url( html_entity_decode( $matches[1], ENT_QUOTES, 'UTF-8' ), PHP_URL_QUERY ), $args );
		return $args;
	}

	/** Author-column and contributor-metabox links must match their displayed counts. */
	public function test_rendered_rejection_links_match_counts(): void {
		[ $author, $ids ]      = $this->fixtures();
		$old_author            = $GLOBALS['authordata'] ?? null;
		$old_post              = $GLOBALS['post'] ?? null;
		$GLOBALS['authordata'] = get_user_by( 'id', $author );
		$GLOBALS['post']       = get_post( $ids['ordinary'] );
		try {
			$html  = Admin::get_author_submission_stats( $author );
			$total = $this->link_args( $html, '/class="user-rejected-count".*?href="([^"]+)"/s' );
			$daily = $this->link_args( $html, '/class="user-rejected-today-count".*?href="([^"]+)"/s' );
			$this->assertSame( '1', $total['counted_rejections'] ?? '' );
			$this->assertSame( '1', $daily['counted_rejections'] ?? '' );
			$this->assertSame( current_time( 'Ymd' ), $daily['m'] ?? '' );
			$this->assertEqualSets( [ $ids['ordinary'], $ids['older'] ], $this->run_list( $total ) );
			$this->assertSame( [ $ids['ordinary'] ], $this->run_list( $daily ) );

			ob_start();
			try {
				Admin::add_photo_contributor_metabox( $GLOBALS['post'], [] );
				$metabox = ob_get_contents();
			} finally {
				ob_end_clean();
			}
			$args = $this->link_args( $metabox, '/Rejected photos:.*?href="([^"]+)"/s' );
			$this->assertSame( '1', $args['counted_rejections'] ?? '' );
			$this->assertEqualSets( [ $ids['ordinary'], $ids['older'] ], $this->run_list( $args ) );
			$this->assertContains( 'counted_rejections', apply_filters( 'query_vars', [] ) );
		} finally {
			$GLOBALS['authordata'] = $old_author;
			$GLOBALS['post']       = $old_post;
		}
	}

	/** Opt-in exclusions must not alter general views, other statuses, or secondary queries. */
	public function test_rejection_list_filter_is_scoped_and_preserves_other_filters(): void {
		[ $author, $ids ] = $this->fixtures();
		$args             = [
			'post_type'   => Registrations::get_post_type(),
			'post_status' => 'reject',
			'author'      => $author,
		];
		$this->assertCount( 5, $this->run_list( $args ) );
		$args['counted_rejections'] = 1;
		$this->assertCount( 5, $this->run_list( $args, false ) );
		$args['meta_query'] = [
			[
				'key'   => 'test_subset',
				'value' => 'yes',
			],
		];
		update_post_meta( $ids['ordinary'], 'test_subset', 'yes' );
		$this->assertSame( [ $ids['ordinary'] ], $this->run_list( $args ) );
		unset( $args['meta_query'] );
		$args['post_status'] = 'publish';
		$this->assertSame( [ $ids['published'] ], $this->run_list( $args ) );
		$args['post_status'] = 'reject';
		set_current_screen( 'front' );
		$this->assertCount( 5, $this->run_list( $args ) );
	}

	/** Searching or filtering a selected list must keep it selected, without selecting general lists. */
	public function test_list_form_preserves_selected_rejection_list(): void {
		$field = '<input type="hidden" name="counted_rejections" value="1" />';
		$base  = [
			'post_type'   => Registrations::get_post_type(),
			'post_status' => 'reject',
		];
		$this->assertStringContainsString( $field, $this->list_form_fields( $base + [ 'counted_rejections' => 1 ] ) );
		$this->assertStringNotContainsString( 'counted_rejections', $this->list_form_fields( $base ) );
		$this->assertStringNotContainsString( 'counted_rejections', $this->list_form_fields( [ 'post_status' => 'publish' ] + $base + [ 'counted_rejections' => 1 ] ) );
	}

	/**
	 * Renders the list form's extra fields for a main admin query.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	private function list_form_fields( array $args ): string {
		$previous = [ $GLOBALS['wp_the_query'], $GLOBALS['wp_query'] ];
		$query    = new WP_Query();

		$GLOBALS['wp_the_query'] = $query;
		$GLOBALS['wp_query']     = $query;
		try {
			$query->query( $args + [ 'fields' => 'ids' ] );
			ob_start();
			do_action( 'restrict_manage_posts', Registrations::get_post_type(), 'top' );
			return (string) ob_get_clean();
		} finally {
			[ $GLOBALS['wp_the_query'], $GLOBALS['wp_query'] ] = $previous;
		}
	}
}
