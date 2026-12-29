<?php
/**
 * Tests the activity shown in the Photo Moderators dashboard widget.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use WordPressdotorg\Photo_Directory\Moderation;
use WordPressdotorg\Photo_Directory\Registrations;
use WordPressdotorg\Photo_Directory\User;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/** The combined query must agree with the per-user functions. */
class Moderators_Activity_Test extends WP_UnitTestCase {

	/**
	 * Creates a photo with the given moderation meta.
	 *
	 * @param string $status    Post status.
	 * @param string $date      Post date.
	 * @param int    $moderator Optional. ID of the user recorded as the moderator. Default 0, for none.
	 * @param int    $rejector  Optional. ID of the user recorded as the rejector. Default 0, for none.
	 * @return int Post ID.
	 */
	private function photo( string $status, string $date, int $moderator = 0, int $rejector = 0 ): int {
		$id = Helpers::create_photo(
			[
				'post_status'   => $status,
				'post_date'     => $date,
				'post_date_gmt' => $date, // Without it, publishing resets the date.
			]
		);

		delete_post_meta( $id, Registrations::get_meta_key( 'moderator' ) );
		delete_post_meta( $id, 'rejected_by' );
		if ( $moderator ) {
			update_post_meta( $id, Registrations::get_meta_key( 'moderator' ), $moderator );
		}
		if ( $rejector ) {
			update_post_meta( $id, 'rejected_by', $rejector );
		}

		return $id;
	}

	/**
	 * Asserts that the activity of the users is what the per-user functions return.
	 *
	 * @param int[] $user_ids User IDs.
	 */
	private function assert_matches_per_user_functions( array $user_ids ): void {
		$expected = [];
		foreach ( $user_ids as $user_id ) {
			$last                 = User::get_last_moderated( $user_id, true );
			$expected[ $user_id ] = [
				'approved'       => User::count_photos_moderated( $user_id ),
				'rejected'       => User::count_photos_rejected_as_moderator( $user_id ),
				'moderated'      => User::count_photos_moderated( $user_id, true ),
				'last_moderated' => $last ? $last->ID : 0,
			];
		}

		$this->assertSame( $expected, User::get_moderators_activity( $user_ids ) );
	}

	/** Counts and last photos match for every combination of status and meta. */
	public function test_matches_per_user_functions(): void {
		$users = self::factory()->user->create_many( 7 );
		sort( $users );
		[ $approver, $rejector, $both, $overruled, $odd, $idle, $duplicate ] = $users;

		$this->photo( 'publish', '2024-01-01 00:00:00', $approver );
		$this->photo( 'publish', '2024-03-01 00:00:00', $approver );
		$this->photo( 'publish', '2024-02-01 00:00:00', $approver );
		$this->photo( 'reject', '2024-01-05 00:00:00', 0, $rejector );
		$this->photo( 'publish', '2024-01-06 00:00:00', $both );
		$this->photo( 'reject', '2024-01-07 00:00:00', 0, $both );
		$this->photo( 'reject', '2024-01-08 00:00:00', $both, $both );

		// Approved by one moderator and later rejected by another.
		$this->photo( 'publish', '2024-01-09 00:00:00', $overruled );
		$later = $this->photo( 'reject', '2024-01-10 00:00:00', $overruled, $rejector );

		// Neither counted as approved nor as rejected.
		$this->photo( 'publish', '2024-01-11 00:00:00', 0, $odd );
		$this->photo( 'pending', '2024-01-12 00:00:00', $idle, $idle );

		// The same meta stored twice is still one photo.
		$id = $this->photo( 'publish', '2024-01-13 00:00:00', $duplicate );
		add_post_meta( $id, Registrations::get_meta_key( 'moderator' ), $duplicate );

		// Not a photo.
		$post = self::factory()->post->create();
		add_post_meta( $post, Registrations::get_meta_key( 'moderator' ), $idle );

		$this->assert_matches_per_user_functions( $users );

		$activity = User::get_moderators_activity( $users );
		$this->assertSame( 3, $activity[ $approver ]['approved'] );
		$this->assertSame( 2, $activity[ $rejector ]['rejected'] );
		$this->assertSame( 3, $activity[ $both ]['moderated'] );
		$this->assertSame( 1, $activity[ $duplicate ]['approved'] );
		$this->assertSame( $later, $activity[ $overruled ]['last_moderated'] );
		$this->assertSame(
			[
				'approved'       => 0,
				'rejected'       => 0,
				'moderated'      => 0,
				'last_moderated' => 0,
			],
			$activity[ $idle ]
		);
	}

	/** Of photos with the same date, the last one is that with the highest ID. */
	public function test_equal_dates_use_the_highest_id(): void {
		$user   = self::factory()->user->create();
		$first  = $this->photo( 'publish', '2024-01-01 00:00:00', $user );
		$second = $this->photo( 'reject', '2024-01-01 00:00:00', 0, $user );

		$this->assertGreaterThan( $first, $second );
		$this->assertSame( $second, User::get_moderators_activity( [ $user ] )[ $user ]['last_moderated'] );
	}

	/** Results are reused until a photo or its meta changes. */
	public function test_cache_follows_photo_changes(): void {
		global $wpdb;

		$user = self::factory()->user->create();
		$id   = $this->photo( 'publish', '2024-01-01 00:00:00', $user );
		$this->assertSame( 1, User::get_moderators_activity( [ $user ] )[ $user ]['approved'] );

		$queries = $wpdb->num_queries;
		$this->assertSame( 1, User::get_moderators_activity( [ $user ] )[ $user ]['approved'] );
		$this->assertSame( $queries, $wpdb->num_queries );

		$other = $this->photo( 'publish', '2024-01-02 00:00:00', $user );
		$this->assertSame( 2, User::get_moderators_activity( [ $user ] )[ $user ]['approved'] );

		delete_post_meta( $other, Registrations::get_meta_key( 'moderator' ) );
		$this->assertSame( 1, User::get_moderators_activity( [ $user ] )[ $user ]['approved'] );
		$this->assertSame( $id, User::get_moderators_activity( [ $user ] )[ $user ]['last_moderated'] );
	}

	/** The Users screen queries once for all of the listed users. */
	public function test_users_column(): void {
		global $wpdb, $wp_list_table;

		$users = self::factory()->user->create_many( 3 );
		$this->photo( 'publish', '2024-01-01 00:00:00', $users[0] );
		$this->photo( 'reject', '2024-01-02 00:00:00', $users[0], $users[0] );
		$this->photo( 'reject', '2024-01-03 00:00:00', 0, $users[1] );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Stands in for the Users screen.
		$wp_list_table = (object) [ 'items' => array_map( 'get_userdata', $users ) ];
		try {
			$queries = $wpdb->num_queries;
			$output  = [];
			foreach ( $users as $user ) {
				$output[] = Moderation::handle_moderated_count_column_data( '', 'moderated_count', $user );
			}
			$this->assertSame( [ '2', '1', '0' ], $output );
			$this->assertSame( 1, $wpdb->num_queries - $queries );
		} finally {
			unset( $GLOBALS['wp_list_table'] );
		}

		// Without a list, and for another column.
		$this->assertSame( '1', Moderation::handle_moderated_count_column_data( '', 'moderated_count', $users[1] ) );
		$this->assertSame( 'x', Moderation::handle_moderated_count_column_data( 'x', 'other', $users[1] ) );
	}

	/** No users means no query. */
	public function test_no_users(): void {
		global $wpdb;

		$queries = $wpdb->num_queries;
		$this->assertSame( [], User::get_moderators_activity( [] ) );
		$this->assertSame( $queries, $wpdb->num_queries );
	}

	/** The widget lists only the users who moderated, with a number of queries independent of theirs. */
	public function test_widget_output(): void {
		global $wpdb;

		Moderation::add_roles();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$render = static function () use ( $wpdb ): array {
			wp_cache_flush();
			wp_get_current_user()->has_cap( 'edit_photos' );
			$queries = $wpdb->num_queries;
			ob_start();
			Moderation::dashboard_photo_moderators();
			return [ ob_get_clean(), $wpdb->num_queries - $queries ];
		};

		$moderators = self::factory()->user->create_many( 6, [ 'role' => 'photos_moderator' ] );
		$idle       = array_pop( $moderators );
		foreach ( $moderators as $i => $moderator ) {
			$this->photo( 'publish', "2024-01-1{$i} 00:00:00", $moderator );
			if ( 0 === $i ) {
				[ , $queries_for_one ] = $render();
			}
		}
		[ $html, $queries ] = $render();

		foreach ( $moderators as $moderator ) {
			$this->assertStringContainsString( '@' . get_userdata( $moderator )->user_nicename . '</a>', $html );
		}
		$this->assertStringNotContainsString( '@' . get_userdata( $idle )->user_nicename . '</a>', $html );
		$this->assertStringContainsString( '2024-01-14', $html );
		$this->assertSame( $queries_for_one, $queries );
	}
}
