<?php
/**
 * Tests durable retraction bookkeeping and recovery.
 *
 * @package WordPressdotorg\Photo_Directory
 */

use PHPUnit\Framework\Attributes\DataProvider;
use WordPressdotorg\Photo_Directory\Media_Cleanup;
use WordPressdotorg\Photo_Directory\Registrations;
use WordPressdotorg\Photo_Directory\Rejection;
use WordPressdotorg\Photo_Directory\Retraction;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/** Exercises real transition hooks with failed metadata writes. */
class Retraction_Bookkeeping_Test extends WP_UnitTestCase {
	/**
	 * Creates a photo and identifies the acting moderator.
	 *
	 * @param string $status Initial photo status.
	 * @return int
	 */
	private function photo( string $status = 'pending' ): int {
		$author    = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$moderator = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( $moderator );
		$id = Helpers::create_photo(
			[
				'post_author' => $author,
				'post_status' => $status,
			]
		);
		reset_phpmailer_instance();
		return $id;
	}

	/**
	 * Partial writes are reported, recoverable, and cannot produce misleading email.
	 *
	 * @param string $status Original photo status.
	 * @param string $failure Failed bookkeeping field.
	 */
	#[DataProvider( 'write_failures' )]
	public function test_failed_writes_can_be_repaired( string $status, string $failure ): void {
		$id     = $this->photo( $status );
		$author = (int) get_post_field( 'post_author', $id );
		$actor  = get_current_user_id();
		$key    = 'log' === $failure
			? ( 'publish' === $status ? Retraction::USER_META_PUBLISHED_RETRACTIONS : Retraction::USER_META_PENDING_RETRACTIONS )
			: $failure;
		$hook   = 'log' === $failure ? 'add_user_metadata' : 'update_post_metadata';
		$refuse = static function ( $check, $object_id, $meta_key ) use ( $key ) {
			return $key === $meta_key ? false : $check;
		};
		add_filter( $hook, $refuse, 10, 3 );
		try {
			$result = Retraction::retract( $id );
		} finally {
			remove_filter( $hook, $refuse, 10 );
		}
		$this->assertWPError( $result );
		$this->assertSame( 'bookkeeping_incomplete', $result->get_error_code() );
		$this->assertSame( 'reject', get_post_status( $id ) );
		$this->assertSame( Retraction::REJECTION_REASON, Rejection::get_rejection_reason( $id ), 'Partial completion must not roll back the reason.' );
		$this->assertTrue( Media_Cleanup::is_complete( $id ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
		$this->assertFalse( Retraction::is_bookkeeping_complete( $id ) );
		$this->assertFalse( Retraction::send_email( get_user_by( 'id', $author ), [ get_post( $id ) ] ) );
		$this->assertFalse( wp_delete_post( $id, true ), 'Keep the recovery record until bookkeeping is repaired.' );
		$record  = get_post_meta( $id, Retraction::META_KEY_RECORD, true );
		$cleanup = get_post_meta( $id, Media_Cleanup::META_KEY, true );
		$this->assertSame( $status, $record['from'] );
		$this->assertSame( $actor, $record['by'] );

		// A different operator must preserve the original actor and timestamp, including after Trash.
		$this->assertNotFalse( wp_trash_post( $id ) );
		wp_set_current_user( $author );
		$this->assertTrue( Retraction::repair_bookkeeping( $id ) );
		$this->assertTrue( Retraction::repair_bookkeeping( $id ), 'Repair must be idempotent.' );
		$this->assertTrue( Retraction::is_bookkeeping_complete( $id ) );
		$this->assertSame( $actor, (int) get_post_meta( $id, Retraction::META_KEY_RETRACTED_BY, true ) );
		$this->assertSame( $status, Retraction::get_retracted_from( $id ) );
		$logs = Retraction::get_retractions( $author, $status );
		$this->assertCount( 1, $logs );
		$this->assertSame( $record['time'], $logs[0]['time'] );
		// get_retractions() deduplicates by photo, so check that repeated repair did not store another row.
		$log_key = 'publish' === $status ? Retraction::USER_META_PUBLISHED_RETRACTIONS : Retraction::USER_META_PENDING_RETRACTIONS;
		$this->assertCount( 1, get_user_meta( $author, $log_key, false ), 'Repeated repair must not log the retraction again.' );
		$this->assertSame( $cleanup, get_post_meta( $id, Media_Cleanup::META_KEY, true ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
		$this->assertTrue( Retraction::send_email( get_user_by( 'id', $author ), [ get_post( $id ) ] ) );
		$mail = tests_retrieve_phpmailer_instance()->get_sent()->body;
		if ( 'publish' === $status ) {
			$this->assertStringContainsString( 'CC0', $mail );
			$this->assertStringNotContainsString( 'may be submitted again', $mail );
		}
	}

	/** Supplies failures for both pending and published retractions. */
	public static function write_failures(): array {
		$cases = [];
		foreach ( [ 'pending', 'publish' ] as $status ) {
			foreach ( [ Retraction::META_KEY_RETRACTED_FROM, Retraction::META_KEY_RETRACTED_BY, 'log' ] as $key ) {
				$cases[ "$status $key" ] = [ $status, $key ];
			}
		}
		return $cases;
	}

	/** A failed recovery record must stop destructive cleanup. */
	public function test_failed_recovery_record_preserves_media(): void {
		$id     = $this->photo( 'publish' );
		$upload = wp_upload_bits( 'bookkeeping.jpg', null, 'Image data' );
		$this->assertFalse( $upload['error'] );
		$attachment = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg' ], $upload['file'], $id, true );
		$this->assertNotWPError( $attachment );
		$refuse = static function ( $check, $object_id, $key ) {
			return Retraction::META_KEY_RECORD === $key ? false : $check;
		};
		add_filter( 'update_post_metadata', $refuse, 10, 3 );
		try {
			$this->assertWPError( Retraction::retract( $id ) );
		} finally {
			remove_filter( 'update_post_metadata', $refuse, 10 );
		}
		$this->assertNotNull( get_post( $attachment ) );
		$this->assertFileExists( $upload['file'] );
		$this->assertFalse( Media_Cleanup::is_complete( $id ) );
		$this->assertWPError( Retraction::repair_bookkeeping( $id ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/** A pending photo whose hash survives must not be reported as resubmittable. */
	public function test_failed_hash_removal_keeps_bookkeeping_incomplete(): void {
		$id       = $this->photo();
		$author   = get_user_by( 'id', (int) get_post_field( 'post_author', $id ) );
		$hash_key = Registrations::get_meta_key( 'file_hash' );
		$refuse   = static function ( $check, $object_id, $meta_key ) use ( $hash_key ) {
			return $hash_key === $meta_key ? false : $check;
		};
		add_filter( 'delete_post_metadata', $refuse, 10, 3 );
		try {
			$result = Retraction::retract( $id );
			$this->assertWPError( $result );
			$this->assertSame( 'bookkeeping_incomplete', $result->get_error_code() );
			$this->assertSame( 'reject', get_post_status( $id ) );
			$this->assertTrue( metadata_exists( 'post', $id, $hash_key ) );
			$this->assertFalse( Retraction::is_bookkeeping_complete( $id ) );
			$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
			$this->assertFalse( Retraction::send_email( $author, [ get_post( $id ) ] ) );
			$this->assertWPError( Retraction::repair_bookkeeping( $id ) );
		} finally {
			remove_filter( 'delete_post_metadata', $refuse, 10 );
		}

		$this->assertTrue( Retraction::repair_bookkeeping( $id ) );
		$this->assertFalse( metadata_exists( 'post', $id, $hash_key ) );
		$this->assertTrue( Retraction::is_bookkeeping_complete( $id ) );
		$this->assertTrue( Retraction::repair_bookkeeping( $id ), 'An already-absent hash is success.' );
		$this->assertTrue( Retraction::send_email( $author, [ get_post( $id ) ] ) );
	}

	/** A failed log keeps its quota slot until repaired, even if the original reservation has aged out. */
	public function test_failed_log_retains_reservation(): void {
		$id      = $this->photo();
		$author  = (int) get_post_field( 'post_author', $id );
		$reserve = new ReflectionMethod( Retraction::class, 'reserve_retraction' );
		$release = new ReflectionMethod( Retraction::class, 'release_retraction' );
		wp_set_current_user( $author );
		$slot = $reserve->invoke( null, $id, $author );
		$this->assertIsInt( $slot );
		$refuse = static function ( $check, $object_id, $key ) {
			return Retraction::USER_META_PENDING_RETRACTIONS === $key ? false : $check;
		};
		add_filter( 'add_user_metadata', $refuse, 10, 3 );
		try {
			$this->assertWPError( Retraction::retract( $id ) );
		} finally {
			remove_filter( 'add_user_metadata', $refuse, 10 );
		}
		$release->invoke( null, $slot, $id );
		$this->assertNotFalse( get_metadata_by_mid( 'user', $slot ) );
		$this->assertTrue(
			update_metadata_by_mid(
				'user',
				$slot,
				[
					'post_id' => $id,
					'time'    => time() - WEEK_IN_SECONDS - 10,
				]
			)
		);
		$this->assertSame( 0, Retraction::count_retractions( $author ) );
		$this->assertSame( 1, Retraction::count_recent_retractions( $author ) );
		$second_id = Helpers::create_photo( [ 'post_author' => $author ] );
		$limit     = static fn() => 1;
		add_filter( 'wporg_photos_max_recent_retractions', $limit );
		try {
			$blocked = $reserve->invoke( null, $second_id, $author );
			$this->assertWPError( $blocked );
			$this->assertSame( 'limit_reached', $blocked->get_error_code() );
		} finally {
			remove_filter( 'wporg_photos_max_recent_retractions', $limit );
		}
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
		$this->assertTrue( Retraction::repair_bookkeeping( $id ) );
		$release->invoke( null, $slot, $id );
		$this->assertFalse( get_metadata_by_mid( 'user', $slot ) );
		$this->assertSame( 1, Retraction::count_recent_retractions( $author ) );
	}

	/** The quota event exists before cleanup and does not acquire a later completion timestamp. */
	public function test_quota_is_recorded_before_cleanup(): void {
		$id     = $this->photo();
		$author = (int) get_post_field( 'post_author', $id );
		$check  = function ( $post ) use ( $id, $author ) {
			if ( $id !== $post->ID ) {
				return;
			}
			$this->assertSame( 1, Retraction::count_retractions( $author ) );
			$this->assertFalse( Media_Cleanup::is_complete( $id ) );
			// Simulate the event aging out while slow cleanup is still running.
			$logs            = get_user_meta( $author, Retraction::USER_META_PENDING_RETRACTIONS, false );
			$old             = $logs[0];
			$logs[0]['time'] = time() - WEEK_IN_SECONDS - 10;
			update_user_meta( $author, Retraction::USER_META_PENDING_RETRACTIONS, $logs[0], $old );
		};
		add_action( 'wporg_photos_reject_post', $check, 0 );
		try {
			$this->assertTrue( Retraction::retract( $id ) );
		} finally {
			remove_action( 'wporg_photos_reject_post', $check, 0 );
		}
		$this->assertSame( 0, Retraction::count_recent_retractions( $author ), 'Cleanup completion must not refresh the event timestamp.' );
		$this->assertSame( 1, Retraction::count_retractions( $author ) );
	}
}
