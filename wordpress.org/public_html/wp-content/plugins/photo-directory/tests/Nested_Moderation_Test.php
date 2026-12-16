<?php
/**
 * Tests moderation during reentrant core saves.
 *
 * @package WordPressdotorg\Photo_Directory
 */

use PHPUnit\Framework\Attributes\DataProvider;
use WordPressdotorg\Photo_Directory\Flagged;
use WordPressdotorg\Photo_Directory\Media_Cleanup;
use WordPressdotorg\Photo_Directory\Registrations;
use WordPressdotorg\Photo_Directory\Rejection;
use WordPressdotorg\Photo_Directory\Retraction;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/** Exercises nested writes through WordPress's real save hooks. */
class Nested_Moderation_Test extends WP_UnitTestCase {
	/**
	 * Creates a photo and identifies its moderator.
	 *
	 * @param string $status Initial status.
	 * @return int
	 */
	private function photo( string $status ): int {
		$author    = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$moderator = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( $moderator );
		$id = Helpers::create_photo(
			[
				'post_status' => $status,
				'post_author' => $author,
			]
		);
		reset_phpmailer_instance();
		return $id;
	}

	/**
	 * A nested edit, even one failing after the guard, must not suppress the outer transition.
	 *
	 * @param string $status Original status.
	 * @param string $hook Hook performing the nested save.
	 * @param bool   $fail Whether the nested database write fails.
	 * @param bool   $retract Whether this is a retraction rather than an ordinary rejection.
	 */
	#[DataProvider( 'nested_retractions' )]
	public function test_retraction_survives_nested_save( string $status, string $hook, bool $fail, bool $retract = true ): void {
		global $wpdb;
		$id       = $this->photo( $status );
		$ran      = false;
		$emails   = 0;
		$count    = static function () use ( &$emails ) {
			++$emails;
		};
		$nested   = function ( $post_or_id ) use ( $id, $fail, &$ran, $wpdb ) {
			$post_id = $post_or_id instanceof WP_Post ? $post_or_id->ID : $post_or_id;
			if ( $id !== $post_id || $ran ) {
				return;
			}
			$ran    = true;
			$refuse = static function ( $query ) use ( $wpdb, $fail ) {
				if ( $fail && str_starts_with( $query, "UPDATE `{$wpdb->posts}`" ) && str_contains( $query, 'Nested caption' ) ) {
					return "UPDATE {$wpdb->posts} SET nonexistent_test_column = 1 WHERE ID = 0";
				}
				return $query;
			};
			add_filter( 'query', $refuse );
			$suppress = $wpdb->suppress_errors();
			try {
				// Exercise the supported path that omits wp_after_insert_post as well.
				$result = wp_update_post(
					[
						'ID'         => $id,
						'post_title' => 'Nested caption',
					],
					true,
					false
				);
			} finally {
				$wpdb->suppress_errors( $suppress );
				remove_filter( 'query', $refuse );
			}
			if ( $fail ) {
				$this->assertWPError( $result );
				$this->assertSame( 'db_update_error', $result->get_error_code() );
			} else {
				$this->assertSame( $id, $result );
			}
		};
		$hook     = 'edit_post' === $hook ? 'edit_post_' . Registrations::get_post_type() : $hook;
		$priority = 'wporg_photos_reject_post' === $hook ? -1 : 1;
		add_action( $hook, $nested, $priority );
		add_action( 'wporg_photos_moderation_email_sent', $count );
		try {
			if ( $retract ) {
				$this->assertTrue( Retraction::retract( $id ) );
			} else {
				update_post_meta( $id, 'rejected_reason', 'faces' );
				$this->assertSame(
					$id,
					wp_update_post(
						[
							'ID'          => $id,
							'post_status' => 'reject',
						],
						true
					)
				);
			}
		} finally {
			remove_action( $hook, $nested, $priority );
			remove_action( 'wporg_photos_moderation_email_sent', $count );
		}
		$this->assertTrue( $ran );
		$this->assertSame( $retract ? $status : '', Retraction::get_retracted_from( $id ) );
		$this->assertTrue( Media_Cleanup::is_complete( $id ) );
		$this->assertSame( $retract ? 1 : 0, Retraction::count_retractions( (int) get_post_field( 'post_author', $id ), $status ) );
		$this->assertSame( 1, $emails );
		$this->assertFalse( Rejection::was_status_change_prevented( $id ), 'The nested retraction guard must not overwrite the outer result.' );
	}

	/** Supplies status, hook placement, and failed nested writes. */
	public static function nested_retractions(): array {
		return [
			'pending editor save'       => [ 'pending', 'edit_post', false ],
			'published editor save'     => [ 'publish', 'edit_post', false ],
			'early post_updated'        => [ 'publish', 'post_updated', false ],
			'nested rejection callback' => [ 'publish', 'wporg_photos_reject_post', false ],
			'ordinary rejection'        => [ 'pending', 'edit_post', false, false ],
			'failed nested write'       => [ 'publish', 'edit_post', true ],
		];
	}

	/** Nested updates must not erase flagging or unflagging audit attribution. */
	public function test_nested_edits_preserve_both_flagging_transitions(): void {
		$id      = $this->photo( 'pending' );
		$running = false;
		$hook    = 'edit_post_' . Registrations::get_post_type();
		$nested  = static function ( $post_id ) use ( $id, &$running ) {
			if ( $id === $post_id && ! $running ) {
				$running = true;
				wp_update_post(
					[
						'ID'         => $id,
						'post_title' => 'Nested edit',
					],
					true
				);
				$running = false;
			}
		};
		add_action( $hook, $nested, 1 );
		try {
			foreach ( [
				'flagged' => Flagged::META_KEY_FLAGGER,
				'pending' => Flagged::META_KEY_UNFLAGGER,
			] as $status => $key ) {
				$this->assertSame(
					$id,
					wp_update_post(
						[
							'ID'          => $id,
							'post_status' => $status,
						],
						true
					)
				);
				$this->assertSame( get_current_user_id(), (int) get_post_meta( $id, $key, true ) );
			}
		} finally {
			remove_action( $hook, $nested, 1 );
		}
	}

	/** A nested permitted edit cannot clear the outer refused publication notice. */
	public function test_nested_edit_preserves_outer_refusal(): void {
		$id = $this->photo( 'pending' );
		$this->assertTrue( Retraction::retract( $id, [ 'send_email' => false ] ) );
		$ran    = false;
		$hook   = 'edit_post_' . Registrations::get_post_type();
		$nested = static function ( $post_id ) use ( $id, &$ran ) {
			if ( $id === $post_id && ! $ran ) {
				$ran = true;
				wp_update_post(
					[
						'ID'         => $id,
						'post_title' => 'Nested edit',
					],
					true
				);
			}
		};
		add_action( $hook, $nested, 1 );
		try {
			wp_update_post(
				[
					'ID'          => $id,
					'post_status' => 'publish',
				],
				true
			);
		} finally {
			remove_action( $hook, $nested, 1 );
		}
		$this->assertTrue( $ran );
		$this->assertSame( 'reject', get_post_status( $id ) );
		$this->assertTrue( Rejection::was_status_change_prevented( $id ) );
		$this->assertStringContainsString( 'photo-status-change-prevented=1', Rejection::status_change_redirect( 'https://example.org/wp-admin/post.php?message=1', $id ) );
	}
}
