<?php
/**
 * Tests flagging audit attribution.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use WordPressdotorg\Photo_Directory\Flagged;
use WordPressdotorg\Photo_Directory\Rejection;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/** Tests flagging audit records against fresh database state. */
class Flagged_Test extends WP_UnitTestCase {

	/**
	 * A stale snapshot must neither invent nor hide a flagging transition.
	 *
	 * @param string $before Initial database status.
	 * @param string $after Requested status.
	 * @param bool   $already_changed Whether another moderator already made the change.
	 */
	#[DataProvider( 'flagging_transitions' )]
	public function test_audit_uses_actual_transition( string $before, string $after, bool $already_changed ): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$first       = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$second      = self::factory()->user->create( [ 'role' => 'administrator' ] );
		$post_id     = Helpers::create_photo(
			[
				'post_author' => $contributor,
				'post_status' => $before,
			]
		);
		$this->assertSame( $before, get_post_status( $post_id ) );
		$stale = get_post( $post_id );
		$key   = 'flagged' === $after ? Flagged::META_KEY_FLAGGER : Flagged::META_KEY_UNFLAGGER;

		if ( $already_changed ) {
			wp_set_current_user( $first );
			$this->assertNotWPError(
				wp_update_post(
					[
						'ID'          => $post_id,
						'post_status' => $after,
					],
					true
				)
			);
			$this->assertSame( $after, get_post_status( $post_id ) );
			$this->assertSame( $first, (int) get_post_meta( $post_id, $key, true ) );
		} else {
			// Core sees no transition, but the database still contains the initial status.
			$stale->post_status = $after;
		}

		wp_cache_set( $post_id, $stale, 'posts' );
		wp_set_current_user( $second );
		$this->assertNotWPError(
			wp_update_post(
				[
					'ID'          => $post_id,
					'post_status' => $after,
				],
				true
			)
		);
		$this->assertFalse( Rejection::was_status_change_prevented( $post_id ) );
		$this->assertSame( $after, get_post_status( $post_id ) );
		$this->assertSame( $already_changed ? $first : $second, (int) get_post_meta( $post_id, $key, true ) );
	}

	/**
	 * Provides duplicate and hidden real transitions in both directions.
	 *
	 * @return array
	 */
	public static function flagging_transitions(): array {
		return [
			'duplicate flagging'   => [ 'pending', 'flagged', true ],
			'duplicate unflagging' => [ 'flagged', 'pending', true ],
			'hidden flagging'      => [ 'pending', 'flagged', false ],
			'hidden unflagging'    => [ 'flagged', 'pending', false ],
		];
	}
}
