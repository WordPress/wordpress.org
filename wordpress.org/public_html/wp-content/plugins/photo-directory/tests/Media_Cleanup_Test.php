<?php
/**
 * Tests recoverable media cleanup.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use WordPressdotorg\Photo_Directory\Tests\Helpers;
use WordPressdotorg\Photo_Directory\Media_Cleanup;
use WordPressdotorg\Photo_Directory\GoogleCloudStorage;
use WordPressdotorg\Photo_Directory\Registrations;
use WordPressdotorg\Photo_Directory\Rejection;
use WordPressdotorg\Photo_Directory\Retraction;

/**
 * Exercises deletion with actual files and recoverable failures.
 */
#[Group( 'photo-directory' )]
class Media_Cleanup_Test extends WP_UnitTestCase {
	/**
	 * Local files created by a test.
	 *
	 * @var string[]
	 */
	private $files = [];

	/**
	 * Removes any files deliberately retained by a failure test.
	 */
	public function tear_down(): void {
		foreach ( $this->files as $file ) {
			if ( file_exists( $file ) || is_link( $file ) ) {
				wp_delete_file( $file );
			}
		}
		parent::tear_down();
	}

	/**
	 * Creates a pending photo with an original, generated size, and backup.
	 *
	 * @return array Photo ID, attachment ID, paths, and owner ID.
	 */
	private function photo_with_media(): array {
		$owner  = self::factory()->user->create();
		$id     = Helpers::create_photo( [ 'post_author' => $owner ] );
		$upload = wp_upload_bits( wp_unique_id( 'cleanup-' ) . '.jpg', null, 'image fixture' );
		$this->assertFalse( $upload['error'] );
		$file   = $upload['file'];
		$size   = substr( $file, 0, -4 ) . '-small.jpg';
		$backup = substr( $file, 0, -4 ) . '-original.jpg';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local test fixture.
		file_put_contents( $size, 'small fixture' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local test fixture.
		file_put_contents( $backup, 'backup fixture' );
		$this->files   = array_merge( $this->files, [ $file, $size, $backup ] );
		$attachment_id = wp_insert_attachment(
			[
				'post_mime_type' => 'image/jpeg',
				'post_title'     => 'Cleanup fixture',
			],
			$file,
			$id
		);
		wp_update_attachment_metadata(
			$attachment_id,
			[
				'file'  => get_post_meta( $attachment_id, '_wp_attached_file', true ),
				'sizes' => [ 'small' => [ 'file' => basename( $size ) ] ],
			]
		);
		update_post_meta( $attachment_id, '_wp_attachment_backup_sizes', [ 'full-orig' => [ 'file' => basename( $backup ) ] ] );
		wp_set_current_user( $owner );
		reset_phpmailer_instance();
		return [ $id, $attachment_id, [ $file, $size, $backup ], $owner ];
	}

	/**
	 * Successful retraction verifies all image variants and keeps the photo audit record.
	 */
	public function test_cleanup_verifies_original_sizes_and_backups(): void {
		[ $id, $attachment_id, $files, $owner ] = $this->photo_with_media();
		$this->assertTrue( Retraction::retract( $id ) );
		$this->assertTrue( Media_Cleanup::is_complete( $id ) );
		$this->assertNull( get_post( $attachment_id ) );
		foreach ( $files as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
		$this->assertSame( Rejection::get_post_status(), get_post_status( $id ) );
		$this->assertSame( 1, Retraction::count_retractions( $owner ) );
		$this->assertTrue( Media_Cleanup::run( $id ), 'A completed cleanup is idempotent.' );
		$this->assertSame( 1, Retraction::count_retractions( $owner ) );
	}

	/**
	 * A refused attachment deletion preserves state and can be retried without new moderation.
	 */
	public function test_refused_attachment_deletion_can_be_retried(): void {
		[ $id, $attachment_id, $files, $owner ] = $this->photo_with_media();
		add_filter( 'pre_delete_attachment', '__return_false' );
		$this->assertTrue( Retraction::retract( $id ) );
		remove_filter( 'pre_delete_attachment', '__return_false' );
		$this->assertTrue( Media_Cleanup::is_pending( $id ) );
		$this->assertNotNull( get_post( $attachment_id ) );
		$this->assertFileExists( $files[0] );
		$this->assertFalse( wp_delete_post( $id, true ), 'Keep the recovery record until cleanup finishes.' );
		$this->assertSame( Retraction::REJECTION_REASON, Rejection::get_rejection_reason( $id ) );

		$this->assertTrue( Media_Cleanup::run( $id ) );
		$this->assertTrue( Media_Cleanup::is_complete( $id ) );
		$this->assertSame( 1, Retraction::count_retractions( $owner ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * Retracts a photo while forcing attachment row deletion to fail after metadata removal.
	 *
	 * @param int      $post_id Photo ID.
	 * @param int      $attachment_id Attachment ID.
	 * @param string[] $surviving_keys Metadata fields whose deletion also fails.
	 */
	private function retract_with_failed_attachment_delete( int $post_id, int $attachment_id, array $surviving_keys = [] ): void {
		global $wpdb;
		$failed               = false;
		$fail_delete          = static function ( $query ) use ( $wpdb, $attachment_id, &$failed ) {
			if ( str_starts_with( $query, "DELETE FROM `{$wpdb->posts}`" )
				&& preg_match( '/`ID`\s*=\s*' . $attachment_id . '\b/', $query ) ) {
				$failed = true;
				return "SELECT photo_cleanup_missing_column FROM {$wpdb->posts}";
			}
			return $query;
		};
		$keep_metadata        = static function ( $check, $meta_id ) use ( $attachment_id, $surviving_keys ) {
			$meta = get_metadata_by_mid( 'post', $meta_id );
			return $meta && (int) $meta->post_id === $attachment_id && in_array( $meta->meta_key, $surviving_keys, true ) ? false : $check;
		};
		$previous_suppression = $wpdb->suppress_errors();
		add_filter( 'delete_post_metadata_by_mid', $keep_metadata, 10, 2 );
		add_filter( 'query', $fail_delete );
		try {
			$this->assertTrue( Retraction::retract( $post_id ) );
			$this->assertTrue( $failed );
		} finally {
			remove_filter( 'query', $fail_delete );
			remove_filter( 'delete_post_metadata_by_mid', $keep_metadata, 10 );
			$wpdb->suppress_errors( $previous_suppression );
		}
		$this->assertNotNull( get_post( $attachment_id ) );
		$this->assertEqualsCanonicalizing( $surviving_keys, array_keys( get_post_meta( $attachment_id ) ) );
		$this->assertTrue( Media_Cleanup::is_pending( $post_id ) );
	}

	/** A checkpoint permits retry when core removed metadata but not the attachment row. */
	public function test_retry_after_attachment_row_deletion_failure(): void {
		[ $id, $attachment_id, $files, $owner ] = $this->photo_with_media();
		$this->retract_with_failed_attachment_delete( $id, $attachment_id );
		foreach ( $files as $file ) {
			$this->assertFileExists( $file );
		}
		$this->assertTrue( Media_Cleanup::run( $id ) );
		$this->assertTrue( Media_Cleanup::is_complete( $id ) );
		$this->assertNull( get_post( $attachment_id ) );
		foreach ( $files as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
		$this->assertSame( 1, Retraction::count_retractions( $owner ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * Recover a strict subset without core deriving paths from the remaining fields.
	 *
	 * @param string[] $surviving_keys File metadata that survived the first deletion.
	 */
	#[DataProvider( 'partial_metadata_subsets' )]
	public function test_retry_recovers_partial_file_metadata( array $surviving_keys ): void {
		[ $id, $attachment_id, $files, $owner ] = $this->photo_with_media();
		$this->retract_with_failed_attachment_delete( $id, $attachment_id, $surviving_keys );
		$attempted = [];
		$track     = static function ( $file ) use ( &$attempted ) {
			$attempted[] = $file;
			return $file;
		};
		add_filter( 'wp_delete_file', $track );
		try {
			$this->assertTrue( Media_Cleanup::run( $id ) );
		} finally {
			remove_filter( 'wp_delete_file', $track );
		}
		$this->assertEqualsCanonicalizing( $files, $attempted, 'Only inventory paths may be deleted, exactly once each.' );
		$this->assertNull( get_post( $attachment_id ) );
		foreach ( $files as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
		$this->assertTrue( Media_Cleanup::is_complete( $id ) );
		$this->assertSame( 1, Retraction::count_retractions( $owner ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/** All nonempty proper subsets of the three file metadata fields. */
	public static function partial_metadata_subsets(): array {
		$file   = '_wp_attached_file';
		$meta   = '_wp_attachment_metadata';
		$backup = '_wp_attachment_backup_sizes';
		return [
			'file only'        => [ [ $file ] ],
			'metadata only'    => [ [ $meta ] ],
			'backups only'     => [ [ $backup ] ],
			'file and sizes'   => [ [ $file, $meta ] ],
			'file and backup'  => [ [ $file, $backup ] ],
			'sizes and backup' => [ [ $meta, $backup ] ],
		];
	}

	/**
	 * The temporary file-metadata filter must not affect other attachments or leak after failure.
	 *
	 * @param bool $throws Whether a deletion hook throws instead of refusing deletion.
	 */
	#[DataProvider( 'partial_retry_failures' )]
	public function test_partial_retry_restores_metadata_filter_after_failure( bool $throws ): void {
		[ $id, $attachment_id, $files ] = $this->photo_with_media();
		$this->retract_with_failed_attachment_delete( $id, $attachment_id, [ '_wp_attachment_backup_sizes' ] );
		$before = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true );
		$other  = self::factory()->post->create( [ 'post_type' => 'attachment' ] );
		update_post_meta( $other, '_wp_attached_file', 'unrelated.jpg' );
		// run() catches all Throwables, so record observations here and assert them after it returns.
		$observed = null;
		$refuse   = function ( $delete, $post ) use ( $attachment_id, $other, $throws, &$observed ) {
			if ( $post->ID !== $attachment_id ) {
				return $delete;
			}
			$observed = [
				'target' => get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ),
				'other'  => get_post_meta( $other, '_wp_attached_file', true ),
			];
			if ( $throws ) {
				throw new RuntimeException( 'Deletion hook failed.' );
			}
			return false;
		};
		add_filter( 'pre_delete_attachment', $refuse, 10, 2 );
		try {
			$result = Media_Cleanup::run( $id );
		} finally {
			remove_filter( 'pre_delete_attachment', $refuse, 10 );
		}
		$this->assertWPError( $result );
		if ( $throws ) {
			$this->assertSame( 'cleanup_exception', $result->get_error_code() );
			$this->assertSame( 'Deletion hook failed.', $result->get_error_message() );
		} else {
			$this->assertSame( 'cleanup_attachment_failed', $result->get_error_code() );
		}
		$this->assertNotNull( $observed, 'The deletion hook must run for the target attachment.' );
		$this->assertSame( '', $observed['target'], 'The target attachment\'s file metadata must be hidden during deletion.' );
		$this->assertSame( 'unrelated.jpg', $observed['other'], 'Other attachments\' file metadata must be unaffected.' );
		$this->assertSame( $before, get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) );
		foreach ( $files as $file ) {
			$this->assertFileExists( $file );
		}
		$this->assertTrue( Media_Cleanup::run( $id ) );
		$this->assertTrue( Media_Cleanup::is_complete( $id ) );
		$this->assertNotNull( get_post( $other ) );
	}

	/** Provides refused deletions and throwing callbacks. */
	public static function partial_retry_failures(): array {
		return [
			'refused'   => [ false ],
			'exception' => [ true ],
		];
	}

	/**
	 * A deletion checkpoint must not authorize changed attachments or undocumented partial deletions.
	 *
	 * @param string $change Change made before retry.
	 */
	#[DataProvider( 'partial_deletion_changes' )]
	public function test_partial_deletion_retry_refuses_changed_attachment( string $change ): void {
		[ $id, $attachment_id, $files ] = $this->photo_with_media();
		$this->retract_with_failed_attachment_delete( $id, $attachment_id, [ '_wp_attachment_backup_sizes' ] );
		if ( 'parent' === $change ) {
			wp_update_post(
				[
					'ID'          => $attachment_id,
					'post_parent' => Helpers::create_photo(),
				]
			);
		} elseif ( 'checkpoint' === $change ) {
			$record = get_post_meta( $id, Media_Cleanup::META_KEY, true );
			unset( $record['deleting'] );
			update_post_meta( $id, Media_Cleanup::META_KEY, $record );
		} elseif ( 'duplicate_backup' === $change ) {
			add_post_meta( $attachment_id, '_wp_attachment_backup_sizes', get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) );
		} else {
			update_post_meta( $attachment_id, $change, 'changed file metadata' );
		}
		$result = Media_Cleanup::run( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'cleanup_attachment_changed', $result->get_error_code() );
		$this->assertNotNull( get_post( $attachment_id ) );
		foreach ( $files as $file ) {
			$this->assertFileExists( $file );
		}
	}

	/**
	 * Provides ownership and inventory changes that must still block recovery.
	 *
	 * @return array
	 */
	public static function partial_deletion_changes(): array {
		return [
			'new parent'           => [ 'parent' ],
			'no checkpoint'        => [ 'checkpoint' ],
			'new main file'        => [ '_wp_attached_file' ],
			'new size metadata'    => [ '_wp_attachment_metadata' ],
			'new backups'          => [ '_wp_attachment_backup_sizes' ],
			'duplicate backup row' => [ 'duplicate_backup' ],
		];
	}

	/** No destructive operation may begin unless its deletion checkpoint is durable. */
	public function test_deletion_checkpoint_must_be_saved(): void {
		[ $id, $attachment_id, $files ] = $this->photo_with_media();
		$metadata                       = get_post_meta( $attachment_id );
		$refuse                         = static function ( $check, $object_id, $key, $value ) use ( $id ) {
			return $id === $object_id && Media_Cleanup::META_KEY === $key && ! empty( $value['deleting'] ) ? false : $check;
		};
		add_filter( 'update_post_metadata', $refuse, 10, 4 );
		try {
			$this->assertTrue( Retraction::retract( $id ) );
		} finally {
			remove_filter( 'update_post_metadata', $refuse, 10 );
		}
		$this->assertTrue( Media_Cleanup::is_pending( $id ) );
		$this->assertNotNull( get_post( $attachment_id ) );
		$this->assertSame( $metadata, get_post_meta( $attachment_id ) );
		foreach ( $files as $file ) {
			$this->assertFileExists( $file );
		}
		$this->assertTrue( Media_Cleanup::run( $id ) );
		$this->assertTrue( Media_Cleanup::is_complete( $id ) );
	}

	/**
	 * A file can survive core's successful attachment deletion and still be recovered.
	 */
	public function test_orphaned_file_retry_uses_saved_inventory(): void {
		[ $id, $attachment_id, $files, $owner ] = $this->photo_with_media();
		$skip                                   = static function ( $file ) use ( $files ) {
			return $file === $files[1] ? '' : $file;
		};
		add_filter( 'wp_delete_file', $skip );
		$this->assertTrue( Retraction::retract( $id ) );
		remove_filter( 'wp_delete_file', $skip );
		$this->assertNull( get_post( $attachment_id ) );
		$this->assertFileExists( $files[1] );
		$this->assertFileDoesNotExist( $files[0] );
		$this->assertTrue( Media_Cleanup::is_pending( $id ) );
		$record = get_post_meta( $id, Media_Cleanup::META_KEY, true );
		$this->assertSame( [ $files[1] ], $record['attachments'][ $attachment_id ], 'Only unverified files remain in the retry inventory.' );

		$this->assertTrue( Retraction::send_email( get_user_by( 'id', $owner ), [ get_post( $id ) ] ) );
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertStringContainsString( 'not yet complete', $mail->body );
		$this->assertStringNotContainsString( 'has been deleted from our servers', $mail->body );
		reset_phpmailer_instance();
		$this->assertTrue( Media_Cleanup::run( $id ) );
		$this->assertFileDoesNotExist( $files[1] );
		$this->assertTrue( Media_Cleanup::is_complete( $id ) );
		$this->assertSame( 1, Retraction::count_retractions( $owner ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * A failed recovery-record write prevents destructive cleanup.
	 */
	public function test_inventory_must_be_saved_before_deletion(): void {
		[ $id, $attachment_id, $files ] = $this->photo_with_media();
		$refuse                         = static function ( $check, $object_id, $key ) {
			return Media_Cleanup::META_KEY === $key ? false : $check;
		};
		add_filter( 'update_post_metadata', $refuse, 10, 3 );
		$this->assertTrue( Retraction::retract( $id ) );
		remove_filter( 'update_post_metadata', $refuse, 10 );
		$this->assertFalse( Media_Cleanup::is_complete( $id ) );
		$this->assertNotNull( get_post( $attachment_id ) );
		$this->assertFileExists( $files[0] );
	}

	/** A failed attachment read must preserve media and remain retryable. */
	public function test_failed_attachment_query_does_not_complete_cleanup(): void {
		global $wpdb;
		[ $id, $attachment_id, $files, $owner ] = $this->photo_with_media();
		$failed_queries                         = 0;
		$fail_query                             = static function ( $query ) use ( $wpdb, $id, &$failed_queries ) {
			if ( str_starts_with( ltrim( $query ), 'SELECT' )
				&& str_contains( $query, $wpdb->posts )
				&& str_contains( $query, "'attachment'" )
				&& preg_match( '/post_parent\s*=\s*' . $id . '\b/', $query ) ) {
				++$failed_queries;
				return "SELECT photo_cleanup_missing_column FROM {$wpdb->posts}";
			}
			return $query;
		};
		$previous_suppression                   = $wpdb->suppress_errors();
		add_filter( 'query', $fail_query );
		try {
			$this->assertTrue( Retraction::retract( $id ) );
			$this->assertGreaterThan( 0, $failed_queries );
			$this->assertFalse( Media_Cleanup::is_complete( $id ) );
			$this->assertTrue( Media_Cleanup::is_pending( $id ) );
			$record = get_post_meta( $id, Media_Cleanup::META_KEY, true );
			$this->assertFalse( $record['prepared'] );
			$result = Media_Cleanup::run( $id );
			$this->assertWPError( $result );
			$this->assertSame( 'cleanup_attachment_query_failed', $result->get_error_code() );
			$this->assertNotNull( get_post( $attachment_id ) );
			foreach ( $files as $file ) {
				$this->assertFileExists( $file );
			}
		} finally {
			remove_filter( 'query', $fail_query );
			$wpdb->suppress_errors( $previous_suppression );
		}

		$this->assertTrue( Media_Cleanup::run( $id ) );
		$this->assertTrue( Media_Cleanup::is_complete( $id ) );
		$this->assertNull( get_post( $attachment_id ) );
		foreach ( $files as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
		$this->assertSame( 1, Retraction::count_retractions( $owner ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/** A successful empty inventory read can complete cleanup. */
	public function test_successful_empty_attachment_query_completes_cleanup(): void {
		$owner = self::factory()->user->create();
		$id    = Helpers::create_photo( [ 'post_author' => $owner ] );
		wp_set_current_user( $owner );
		$this->assertTrue( Retraction::retract( $id ) );
		$this->assertTrue( Media_Cleanup::is_complete( $id ) );
		$this->assertTrue( Media_Cleanup::run( $id ) );
	}

	/**
	 * Cleanup never deletes a pending photo's media or a reparented attachment.
	 */
	public function test_cleanup_refuses_live_photos_and_changed_attachments(): void {
		[ $id, $attachment_id, $files ] = $this->photo_with_media();
		$this->assertWPError( Media_Cleanup::run( $id ) );
		add_filter( 'pre_delete_attachment', '__return_false' );
		Retraction::retract( $id );
		remove_filter( 'pre_delete_attachment', '__return_false' );
		$other = Helpers::create_photo();
		wp_update_post(
			[
				'ID'          => $attachment_id,
				'post_parent' => $other,
			]
		);
		$this->assertWPError( Media_Cleanup::run( $id ) );
		$this->assertFileExists( $files[0] );
		$this->assertNotNull( get_post( $attachment_id ) );
	}

	/** A checkpoint callback can reparent media without invalidating this request's cache. */
	public function test_cleanup_rechecks_parent_after_checkpoint(): void {
		global $wpdb;
		[ $id, $attachment_id, $files ] = $this->photo_with_media();
		$other                          = Helpers::create_photo();
		$moved                          = false;
		$move                           = static function ( $meta_id, $post_id, $key, $value ) use ( $wpdb, $id, $attachment_id, $other, &$moved ) {
			if ( ! $moved && $id === $post_id && Media_Cleanup::META_KEY === $key && isset( $value['deleting'][ $attachment_id ] ) ) {
				$moved = true;
				// Model a competing request: this request still has the original attachment cached.
				$wpdb->update( $wpdb->posts, [ 'post_parent' => $other ], [ 'ID' => $attachment_id ] );
			}
		};
		add_action( 'updated_post_meta', $move, 10, 4 );
		try {
			$this->assertTrue( Retraction::retract( $id ) );
		} finally {
			remove_action( 'updated_post_meta', $move, 10 );
		}
		$this->assertTrue( $moved );
		$this->assertFalse( Media_Cleanup::is_complete( $id ) );
		clean_post_cache( $attachment_id );
		$this->assertSame( $other, (int) get_post_field( 'post_parent', $attachment_id ) );
		foreach ( $files as $file ) {
			$this->assertFileExists( $file );
		}
		$this->assertWPError( Media_Cleanup::run( $id ), 'Retry must also refuse the new owner.' );
	}

	/** A failed final ownership query must preserve the attachment and allow a later retry. */
	public function test_cleanup_stops_if_final_parent_check_fails(): void {
		global $wpdb;
		[ $id, $attachment_id, $files ] = $this->photo_with_media();
		$queried                        = false;
		$fail                           = static function ( $query ) use ( $wpdb, &$queried ) {
			if ( str_starts_with( $query, "SELECT ID, post_parent, post_type FROM {$wpdb->posts}" ) ) {
				$queried = true;
				return "SELECT nonexistent_test_column FROM {$wpdb->posts}";
			}
			return $query;
		};
		add_filter( 'query', $fail );
		$suppress = $wpdb->suppress_errors();
		try {
			$this->assertTrue( Retraction::retract( $id ) );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $fail );
		}
		$this->assertTrue( $queried );
		$this->assertFalse( Media_Cleanup::is_complete( $id ) );
		$this->assertNotNull( get_post( $attachment_id ) );
		foreach ( $files as $file ) {
			$this->assertFileExists( $file );
		}
		$this->assertTrue( Media_Cleanup::run( $id ) );
		$this->assertTrue( Media_Cleanup::is_complete( $id ) );
	}

	/**
	 * Unsafe metadata cannot direct core or a retry outside the upload directory.
	 */
	public function test_cleanup_refuses_traversal_and_symlinks(): void {
		[ $id, $attachment_id, $files ] = $this->photo_with_media();
		$meta                           = wp_get_attachment_metadata( $attachment_id );
		$meta['sizes']['small']['file'] = '../outside.jpg';
		wp_update_attachment_metadata( $attachment_id, $meta );
		$this->assertTrue( Retraction::retract( $id ) );
		$this->assertTrue( Media_Cleanup::is_pending( $id ) );
		$this->assertFileExists( $files[0] );
		$this->assertNotNull( get_post( $attachment_id ) );
		$this->assertWPError( Media_Cleanup::validate_file( dirname( $files[0] ) . '/../outside.jpg' ) );
		$this->assertWPError( Media_Cleanup::validate_file( '/tmp/outside.jpg' ) );
		$this->assertWPError( Media_Cleanup::validate_file( dirname( $files[0] ) . '/' ) );
		$link = $files[0] . '.link';
		symlink( $files[0], $link );
		$this->files[] = $link;
		$this->assertWPError( Media_Cleanup::validate_file( $link ) );
	}

	/**
	 * Ordinary rejection uses the same recoverable cleanup path.
	 */
	public function test_ordinary_rejection_tracks_cleanup(): void {
		[ $id, $attachment_id ] = $this->photo_with_media();
		update_post_meta( $id, 'rejected_reason', 'faces' );
		add_filter( 'pre_delete_attachment', '__return_false' );
		wp_update_post(
			[
				'ID'          => $id,
				'post_status' => Rejection::get_post_status(),
			]
		);
		remove_filter( 'pre_delete_attachment', '__return_false' );
		$this->assertTrue( Media_Cleanup::is_pending( $id ) );
		$this->assertTrue( Media_Cleanup::run( $id ) );
		$this->assertNull( get_post( $attachment_id ) );
		$this->assertSame( 'faces', Rejection::get_rejection_reason( $id ) );
	}

	/**
	 * Shared legacy thumbnails and files claimed by another attachment require manual review.
	 */
	public function test_shared_files_are_never_deleted_by_cleanup(): void {
		[ $id, $attachment_id, $files ] = $this->photo_with_media();
		$other                          = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg' ], $files[0] );
		$this->assertTrue( Retraction::retract( $id ) );
		$this->assertTrue( Media_Cleanup::is_pending( $id ) );
		$this->assertFileExists( $files[0] );
		$this->assertNotNull( get_post( $attachment_id ) );
		$this->assertNotNull( get_post( $other ) );
	}

	/**
	 * A newly claimed orphan path cannot be deleted by a retry.
	 */
	public function test_retry_refuses_a_file_claimed_by_another_attachment(): void {
		[ $id, $attachment_id, $files ] = $this->photo_with_media();
		$skip                           = static function ( $file ) use ( $files ) {
			return $file === $files[1] ? '' : $file;
		};
		add_filter( 'wp_delete_file', $skip );
		Retraction::retract( $id );
		remove_filter( 'wp_delete_file', $skip );
		$this->assertNull( get_post( $attachment_id ) );
		$other = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg' ], $files[1] );
		$this->assertWPError( Media_Cleanup::run( $id ) );
		$this->assertFileExists( $files[1] );
		$this->assertNotNull( get_post( $other ) );
	}

	/**
	 * Other attachments' generated sizes and backups protect inventory files from deletion.
	 *
	 * @param string $stage When the other attachment claims the file.
	 * @param string $metadata_key Metadata store containing the other attachment's claim.
	 */
	#[DataProvider( 'shared_variant_scenarios' )]
	public function test_cleanup_refuses_variants_claimed_by_other_attachments( string $stage, string $metadata_key ): void {
		[ $id, $attachment_id, $files ] = $this->photo_with_media();
		if ( 'retry_with_attachment' === $stage ) {
			add_filter( 'pre_delete_attachment', '__return_false' );
			try {
				$this->assertTrue( Retraction::retract( $id ) );
			} finally {
				remove_filter( 'pre_delete_attachment', '__return_false' );
			}
		} elseif ( 'retry_orphan' === $stage ) {
			$skip = static fn( $file ) => $files[1] === $file ? '' : $file;
			add_filter( 'wp_delete_file', $skip );
			try {
				$this->assertTrue( Retraction::retract( $id ) );
			} finally {
				remove_filter( 'wp_delete_file', $skip );
			}
			$this->assertNull( get_post( $attachment_id ) );
		}

		$other_file = dirname( $files[1] ) . '/other-original.jpg';
		$other      = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg' ], $other_file );
		$variant    = [ 'file' => basename( $files[1] ) ];
		$metadata   = '_wp_attachment_metadata' === $metadata_key
			? [
				'file'  => get_post_meta( $other, '_wp_attached_file', true ),
				'sizes' => [ 'small' => $variant ],
			]
			: [ 'full-orig' => $variant ];
		update_post_meta( $other, $metadata_key, $metadata );
		$other_before = get_post_meta( $other );

		if ( 'initial' === $stage ) {
			$this->assertTrue( Retraction::retract( $id ) );
		}
		$record = get_post_meta( $id, Media_Cleanup::META_KEY, true );
		$result = Media_Cleanup::run( $id );
		$this->assertWPError( $result );
		$this->assertSame( 'cleanup_file_ownership', $result->get_error_code() );
		$this->assertTrue( Media_Cleanup::is_pending( $id ) );
		$this->assertFileExists( $files[1] );
		$this->assertNotNull( get_post( $other ) );
		$this->assertSame( $other_before, get_post_meta( $other ) );
		$this->assertSame( $record['attachments'], get_post_meta( $id, Media_Cleanup::META_KEY, true )['attachments'] );
		if ( 'retry_orphan' !== $stage ) {
			$this->assertNotNull( get_post( $attachment_id ) );
			foreach ( $files as $file ) {
				$this->assertFileExists( $file );
			}
		}
	}

	/**
	 * Provides both metadata stores at initial deletion and retry stages.
	 *
	 * @return array
	 */
	public static function shared_variant_scenarios(): array {
		$cases = [];
		foreach ( [ 'initial', 'retry_with_attachment', 'retry_orphan' ] as $stage ) {
			foreach ( [ '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ] as $key ) {
				$cases[ $stage . ' ' . $key ] = [ $stage, $key ];
			}
		}
		return $cases;
	}

	/**
	 * Runs the ownership check for files that need not exist.
	 *
	 * @param string[] $names Filenames recorded for the attachment being cleaned up.
	 * @return true|WP_Error
	 */
	private function check_ownership( array $names ) {
		$directory = wp_upload_dir()['path'];
		$files     = array_map( static fn( $name ) => $directory . '/' . $name, $names );
		return ( new ReflectionMethod( Media_Cleanup::class, 'check_file_ownership' ) )->invoke( null, PHP_INT_MAX, $files );
	}

	/**
	 * The ownership check finds every name that the database's collation considers equal.
	 *
	 * @param string[] $names   Filenames recorded for the attachment being cleaned up.
	 * @param array    $claim   Metadata of another attachment.
	 * @param bool     $blocked Whether the claim must block deletion.
	 * @param string   $key     Metadata key holding the claim.
	 */
	#[DataProvider( 'ownership_claims' )]
	public function test_ownership_check_finds_all_claims( array $names, array $claim, bool $blocked, string $key = '_wp_attachment_metadata' ): void {
		$other = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg' ], 'unrelated.jpg' );
		update_post_meta( $other, $key, $claim );
		$result = $this->check_ownership( $names );
		if ( $blocked ) {
			$this->assertWPError( $result );
			$this->assertSame( 'cleanup_file_ownership', $result->get_error_code() );
		} else {
			$this->assertTrue( $result );
		}
	}

	/**
	 * Provides filenames and another attachment's metadata.
	 *
	 * @return array
	 */
	public static function ownership_claims(): array {
		$name   = '1166b2cf729b5a066.78943241';
		$names  = [ "$name-scaled.jpg", "$name-300x200.jpg", "$name.jpg", "$name-e1700000000-150x150.jpg" ];
		$size   = static fn( $file ) => [ 'sizes' => [ 'medium' => [ 'file' => $file ] ] ];
		$legacy = [ 'lake.jpg', 'lake-300x200.jpg', 'Other.jpg' ];
		return [
			'size'                      => [ $names, $size( "$name-300x200.jpg" ), true ],
			'original image'            => [ $names, [ 'original_image' => "$name.jpg" ], true ],
			'backup'                    => [ $names, [ 'full-orig' => [ 'file' => "$name-scaled.jpg" ] ], true, '_wp_attachment_backup_sizes' ],
			'edited size'               => [ $names, $size( "$name-e1700000000-150x150.jpg" ), true ],
			'different case'            => [ $names, $size( strtoupper( "$name-300x200.jpg" ) ), true ],
			'accented letter'           => [ $names, $size( '1166b2çf729b5a066.78943241-300x200.jpg' ), true ],
			'full-width digit'          => [ $names, $size( '1166b2cf729b5a066.７8943241-300x200.jpg' ), true ],
			'accent elsewhere'          => [ $names, $size( "$name.jpg" ) + [ 'image_meta' => [ 'credit' => 'Zoë' ] ], true ],
			'same digits, other name'   => [ $names, $size( '2266b2cf729b5a066.78943241-300x200.jpg' ), false ],
			'other digits'              => [ $names, $size( '1166b2cf729b5a066.78943242-300x200.jpg' ), false ],
			'other size'                => [ $names, $size( "$name-301x200.jpg" ), false ],
			'other name with accents'   => [ $names, $size( 'été.jpg' ), false ],
			'no digits'                 => [ $legacy, $size( 'lake-300x200.jpg' ), true ],
			'no digits, different case' => [ $legacy, $size( 'LAKE.jpg' ), true ],
			'no digits, no common stem' => [ $legacy, $size( 'other.jpg' ), true ],
			'digits not in every name'  => [ [ "$name.jpg", 'lake.jpg' ], $size( 'lake.jpg' ), true ],
			'LIKE wildcards'            => [ [ 'a_%20250101.jpg' ], $size( 'a_%20250101.jpg' ), true ],
			'LIKE wildcards, no match'  => [ [ 'a_%20250101.jpg' ], $size( 'abc20250101.jpg' ), false ],
			'quotes'                    => [ [ "it's\"20250101.jpg" ], $size( "it's\"20250101.jpg" ), true ],
		];
	}

	/** A failed search of other attachments' metadata must not look like exclusive ownership. */
	public function test_ownership_check_blocks_on_query_error(): void {
		global $wpdb;
		$failed = false;
		$fail   = static function ( $query ) use ( &$failed ) {
			if ( str_contains( $query, "IN ('_wp_attachment_metadata', '_wp_attachment_backup_sizes')" ) ) {
				$failed = true;
				return 'SELECT nonexistent_test_column';
			}
			return $query;
		};
		add_filter( 'query', $fail );
		$suppress = $wpdb->suppress_errors();
		try {
			$result = $this->check_ownership( [ '1166b2cf729b5a066.78943241.jpg' ] );
		} finally {
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $fail );
		}
		$this->assertTrue( $failed );
		$this->assertWPError( $result );
		$this->assertSame( 'cleanup_file_ownership', $result->get_error_code() );
	}

	/**
	 * The recovery record remains usable if moderators trash the rejected photo.
	 */
	public function test_pending_cleanup_survives_trash(): void {
		[ $id, $attachment_id ] = $this->photo_with_media();
		add_filter( 'pre_delete_attachment', '__return_false' );
		Retraction::retract( $id );
		remove_filter( 'pre_delete_attachment', '__return_false' );
		wp_trash_post( $id );
		$this->assertSame( 'trash', get_post_status( $id ) );
		$this->assertFalse( wp_delete_post( $id, true ) );
		$this->assertTrue( Media_Cleanup::run( $id ) );
		$this->assertNull( get_post( $attachment_id ) );
		$this->assertNotNull( wp_delete_post( $id, true ) );
	}

	/**
	 * Lost historical inventories cannot be reconstructed from an empty attachment list.
	 */
	public function test_historical_cleanup_without_inventory_cannot_claim_success(): void {
		$id = Helpers::create_photo( [ 'post_status' => Rejection::get_post_status() ] );
		$this->assertWPError( Media_Cleanup::run( $id ) );
		$this->assertFalse( Media_Cleanup::is_complete( $id ) );
	}

	/**
	 * Cloud errors cannot masquerade as successful deletion; an explicit missing object can.
	 */
	public function test_cloud_verification_distinguishes_failure_from_absence(): void {
		$client_property = new ReflectionProperty( GoogleCloudStorage::class, 'gs_client' );
		$bucket_property = new ReflectionProperty( GoogleCloudStorage::class, 'cloud_bucket_name' );
		$previous_client = $client_property->getValue();
		$previous_bucket = $bucket_property->getValue();
		try {
			$client = $this->createMock( Google\Cloud\Storage\StorageClient::class );
			$bucket = $this->createMock( Google\Cloud\Storage\Bucket::class );
			$object = $this->createMock( Google\Cloud\Storage\StorageObject::class );
			$client->method( 'bucket' )->with( 'cleanup-test' )->willReturn( $bucket );
			$bucket->method( 'object' )->with( 'photo.jpg' )->willReturn( $object );
			$client_property->setValue( null, $client );
			$bucket_property->setValue( null, 'cleanup-test' );
			$object->expects( $this->once() )->method( 'delete' );
			$calls = 0;
			$object->method( 'exists' )->willReturnCallback(
				static function () use ( &$calls ) {
					if ( 0 === $calls++ ) {
						throw new RuntimeException( 'Storage access denied' );
					}
					return false;
				}
			);
			$this->assertWPError( GoogleCloudStorage::cleanup_file( 'gs://cleanup-test/photo.jpg' ) );
			$this->assertWPError( GoogleCloudStorage::cleanup_file( 'gs://other-bucket/photo.jpg', true ) );
			$this->assertTrue( GoogleCloudStorage::cleanup_file( 'gs://cleanup-test/photo.jpg', true ) );
		} finally {
			$client_property->setValue( null, $previous_client );
			$bucket_property->setValue( null, $previous_bucket );
		}
	}
}
