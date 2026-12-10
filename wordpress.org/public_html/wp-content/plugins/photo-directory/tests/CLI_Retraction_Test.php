<?php
/**
 * Tests CLI retraction input validation and the confirmation boundary.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use WordPressdotorg\Photo_Directory\CLI;
use WordPressdotorg\Photo_Directory\Media_Cleanup;
use WordPressdotorg\Photo_Directory\Retraction;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/** Tests the real command with isolated terminal interaction doubles. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
class CLI_Retraction_Test extends WP_UnitTestCase {

	/** Loads the command without bootstrapping a WP-CLI runner. */
	public function set_up(): void {
		parent::set_up();
		require_once __DIR__ . '/includes/cli-stubs.php';
		require_once dirname( __DIR__ ) . '/inc/cli.php';
	}

	/** The command reports partial bookkeeping and offers repair without deleting again. */
	public function test_bookkeeping_failure_and_repair_command(): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$moderator   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( $moderator );
		$id = Helpers::create_photo(
			[
				'post_author' => $contributor,
				'post_status' => 'publish',
			]
		);
		reset_phpmailer_instance();
		WP_CLI::$on_confirm = static function () {};
		$refuse             = static function ( $check, $object_id, $key ) {
			return Retraction::META_KEY_RETRACTED_FROM === $key ? false : $check;
		};
		add_filter( 'update_post_metadata', $refuse, 10, 3 );
		$error = null;
		try {
			( new CLI() )->retract( [ (string) $contributor, (string) $id ], [] );
		} catch ( RuntimeException $exception ) {
			$error = $exception->getMessage();
		} finally {
			remove_filter( 'update_post_metadata', $refuse, 10 );
		}
		$this->assertNotNull( $error );
		$this->assertEmpty( WP_CLI::$successes );
		$this->assertStringContainsString( 'photo was withdrawn', implode( ' ', WP_CLI::$warnings ) );
		$this->assertStringContainsString( 'repair-retraction', implode( ' ', WP_CLI::$warnings ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
		$cleanup = get_post_meta( $id, Media_Cleanup::META_KEY, true );

		// The contributor cannot invoke the moderator's repair command.
		wp_set_current_user( $contributor );
		try {
			( new CLI() )->repair_retraction( [ (string) $id ], [] );
			$this->fail( 'Contributor repair should be refused.' );
		} catch ( RuntimeException $exception ) {
			$this->assertStringContainsString( '--user=<moderator>', $exception->getMessage() );
		}
		$this->assertSame( '', Retraction::get_retracted_from( $id ) );
		wp_set_current_user( $moderator );
		( new CLI() )->repair_retraction( [ (string) $id ], [] );
		$this->assertSame( 'publish', Retraction::get_retracted_from( $id ) );
		$this->assertSame( $cleanup, get_post_meta( $id, Media_Cleanup::META_KEY, true ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
		$this->assertContains( 'Retraction bookkeeping repaired.', WP_CLI::$successes );
		( new CLI() )->retract( [ (string) $contributor, (string) $id ], [ 'email-only' => true ] );
		$this->assertStringContainsString( 'CC0', tests_retrieve_phpmailer_instance()->get_sent()->body );
	}

	/**
	 * Cleanup discovery includes missing inventories without changing any media or records.
	 *
	 * @param bool $trashed Whether rejected photos have been moved to Trash.
	 */
	#[DataProvider( 'cleanup_list_statuses' )]
	public function test_cleanup_list_includes_missing_inventory( bool $trashed ): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$moderator   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( $moderator );
		$missing_id   = Helpers::create_photo( [ 'post_author' => $contributor ] );
		$saved_id     = Helpers::create_photo( [ 'post_author' => $contributor ] );
		$complete_id  = Helpers::create_photo( [ 'post_author' => $contributor ] );
		$empty_id     = Helpers::create_photo( [ 'post_author' => $contributor ] );
		$pending_id   = Helpers::create_photo( [ 'post_author' => $contributor ] );
		$unrelated_id = Helpers::create_photo( [ 'post_author' => $contributor ] );
		$upload       = wp_upload_bits( "cli-list-{$missing_id}.jpg", null, 'Test image' );
		$this->assertFalse( $upload['error'] );
		$attachment_id = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg' ], $upload['file'], $missing_id, true );
		$this->assertNotWPError( $attachment_id );
		// Missing file metadata leaves a saved but unprepared cleanup record.
		self::factory()->post->create(
			[
				'post_type'   => 'attachment',
				'post_parent' => $saved_id,
			]
		);
		self::factory()->post->create(
			[
				'post_type'   => 'attachment',
				'post_parent' => $unrelated_id,
			]
		);
		$refuse_record = static function ( $check, $object_id, $key ) use ( $missing_id ) {
			return $missing_id === $object_id && Media_Cleanup::META_KEY === $key ? false : $check;
		};
		add_filter( 'update_post_metadata', $refuse_record, 10, 3 );
		try {
			foreach ( [ $missing_id, $saved_id, $complete_id, $empty_id ] as $id ) {
				$this->assertTrue( Retraction::retract( $id, [ 'send_email' => false ] ) );
				if ( $trashed ) {
					$this->assertNotFalse( wp_trash_post( $id ) );
				}
			}
			remove_filter( 'update_post_metadata', $refuse_record, 10 );
			delete_post_meta( $empty_id, Media_Cleanup::META_KEY );
			$this->assertNotFalse( wp_trash_post( $unrelated_id ) );
			$ids    = [ $missing_id, $saved_id, $complete_id, $empty_id, $pending_id, $unrelated_id, $attachment_id ];
			$before = array_map( 'get_post_meta', $ids );
			reset_phpmailer_instance();
			WP_CLI::$on_confirm = function () {
				$this->fail( 'Listing cleanup must not request deletion confirmation.' );
			};

			( new CLI() )->cleanup_media( [], [ 'list' => true ] );

			$rows = array_column( WP_CLI::$preview, null, 'ID' );
			$this->assertCount( 2, $rows );
			$this->assertArrayHasKey( $missing_id, $rows );
			$this->assertSame( 'manual review required', $rows[ $missing_id ]['cleanup'] );
			$this->assertSame( 'No recovery inventory exists.', $rows[ $missing_id ]['error'] );
			$this->assertArrayHasKey( $saved_id, $rows );
			$this->assertSame( 'pending', $rows[ $saved_id ]['cleanup'] );
			$this->assertSame( $before, array_map( 'get_post_meta', $ids ) );
			$this->assertNotNull( get_post( $attachment_id ) );
			$this->assertFileExists( $upload['file'] );
			$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
			$this->assertSame( [ 'No files or records were changed.' ], WP_CLI::$successes );
		} finally {
			remove_filter( 'update_post_metadata', $refuse_record, 10 );
			wp_delete_file( $upload['file'] );
		}
	}

	/**
	 * Provides retained and trashed rejected photos.
	 *
	 * @return array
	 */
	public static function cleanup_list_statuses(): array {
		return [
			'rejected' => [ false ],
			'trashed'  => [ true ],
		];
	}

	/**
	 * Recovery advice must distinguish a missing inventory from saved retry information.
	 *
	 * @param bool $save_record Whether the initial recovery record can be saved.
	 */
	#[DataProvider( 'cleanup_record_states' )]
	public function test_cleanup_failure_reports_available_recovery( bool $save_record ): void {
		// wp-env fixes WP_HOME, so simulate the selected site's URL through its filter.
		add_filter( 'home_url', static fn() => 'https://example.org/photos/' );
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$moderator   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( $moderator );
		$post_id = Helpers::create_photo( [ 'post_author' => $contributor ] );
		$upload  = wp_upload_bits( "cli-cleanup-{$post_id}.jpg", null, 'Test image' );
		$this->assertFalse( $upload['error'] );
		$attachment_id = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg' ], $upload['file'], $post_id, true );
		$this->assertNotWPError( $attachment_id );
		reset_phpmailer_instance();

		$refuse_record = static function ( $check, $object_id, $key ) use ( $save_record, $post_id ) {
			return ! $save_record && $post_id === $object_id && Media_Cleanup::META_KEY === $key ? false : $check;
		};
		add_filter( 'update_post_metadata', $refuse_record, 10, 3 );
		add_filter( 'pre_delete_attachment', '__return_false' );
		WP_CLI::$on_confirm = static function () {};

		try {
			$error = null;
			try {
				( new CLI() )->retract( [ (string) $contributor, (string) $post_id ], [ 'skip-email' => true ] );
			} catch ( RuntimeException $exception ) {
				$error = $exception->getMessage();
			}
			$this->assertSame( 'Retracted 1 photo(s), but image cleanup is incomplete for 1 photo(s).', $error );
			$this->assertSame( 'reject', get_post_status( $post_id ) );
			$this->assertSame( $save_record, is_array( get_post_meta( $post_id, Media_Cleanup::META_KEY, true ) ) );
			$this->assertNotNull( get_post( $attachment_id ) );
			$this->assertFileExists( $upload['file'] );
			$this->assertCount( 1, WP_CLI::$warnings );
			if ( $save_record ) {
				$this->assertStringContainsString( "wp photos cleanup-media {$post_id}", WP_CLI::$warnings[0] );
				$this->assertStringContainsString( "--url='https://example.org/photos/'", WP_CLI::$warnings[0] );
				$this->assertStringContainsString( '--user=<moderator>', WP_CLI::$warnings[0] );
			} else {
				$this->assertStringContainsString( 'manual review is required', WP_CLI::$warnings[0] );
				$this->assertStringNotContainsString( 'wp photos cleanup-media', WP_CLI::$warnings[0] );
			}

			// Writes recover, but a retry must still report the missing inventory honestly.
			remove_filter( 'update_post_metadata', $refuse_record, 10 );
			WP_CLI::$warnings = [];
			$error            = null;
			try {
				( new CLI() )->cleanup_media( [ (string) $post_id ], [] );
			} catch ( RuntimeException $exception ) {
				$error = $exception->getMessage();
			}
			$this->assertSame( 'Cleanup remains incomplete for 1 photo(s). Any saved recovery records have been retained.', $error );
			$this->assertCount( 1, WP_CLI::$warnings );
			if ( ! $save_record ) {
				$this->assertStringContainsString( 'No recovery inventory exists.', WP_CLI::$warnings[0] );
				$this->assertStringContainsString( 'manual review is required', WP_CLI::$warnings[0] );
			}
			$this->assertSame( $save_record, is_array( get_post_meta( $post_id, Media_Cleanup::META_KEY, true ) ) );
			$this->assertNotNull( get_post( $attachment_id ) );
			$this->assertFileExists( $upload['file'] );
			$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
		} finally {
			remove_filter( 'update_post_metadata', $refuse_record, 10 );
			remove_filter( 'pre_delete_attachment', '__return_false' );
			wp_delete_file( $upload['file'] );
		}
	}

	/**
	 * Provides initial cleanup record outcomes.
	 *
	 * @return array
	 */
	public static function cleanup_record_states(): array {
		return [
			'initial record write fails' => [ false ],
			'saved inventory remains'    => [ true ],
		];
	}

	/** Incomplete bookkeeping must not hide incomplete media cleanup, which repair does not retry. */
	public function test_bookkeeping_failure_still_reports_incomplete_cleanup(): void {
		add_filter( 'home_url', static fn() => 'https://example.org/photos/' );
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$moderator   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( $moderator );
		$post_id = Helpers::create_photo( [ 'post_author' => $contributor ] );
		$upload  = wp_upload_bits( "cli-bookkeeping-cleanup-{$post_id}.jpg", null, 'Test image' );
		$this->assertFalse( $upload['error'] );
		$attachment_id = wp_insert_attachment( [ 'post_mime_type' => 'image/jpeg' ], $upload['file'], $post_id, true );
		$this->assertNotWPError( $attachment_id );
		reset_phpmailer_instance();

		// The recovery record saves, so cleanup starts, but the quota log write fails.
		$refuse_log = static function ( $check, $object_id, $key ) {
			return Retraction::USER_META_PENDING_RETRACTIONS === $key ? false : $check;
		};
		add_filter( 'add_user_metadata', $refuse_log, 10, 3 );
		add_filter( 'pre_delete_attachment', '__return_false' );
		WP_CLI::$on_confirm = static function () {};

		try {
			$error = null;
			try {
				( new CLI() )->retract( [ (string) $contributor, (string) $post_id ], [] );
			} catch ( RuntimeException $exception ) {
				$error = $exception->getMessage();
			}
			$this->assertSame(
				'Retracted 1 photo(s), but bookkeeping is incomplete for 1 withdrawn photo(s); those photos were omitted from the email and image cleanup is incomplete for 1 photo(s).',
				$error
			);
			$warnings = implode( "\n", WP_CLI::$warnings );
			$this->assertStringContainsString( 'repair-retraction', $warnings );
			$this->assertStringContainsString( "wp photos cleanup-media {$post_id} --url='https://example.org/photos/' --user=<moderator>", $warnings );
			$this->assertSame( 'reject', get_post_status( $post_id ) );
			$this->assertIsArray( get_post_meta( $post_id, Media_Cleanup::META_KEY, true ) );
			$this->assertNotNull( get_post( $attachment_id ) );
			$this->assertFileExists( $upload['file'] );
			$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
		} finally {
			remove_filter( 'add_user_metadata', $refuse_log, 10 );
			remove_filter( 'pre_delete_attachment', '__return_false' );
			wp_delete_file( $upload['file'] );
		}
	}

	/**
	 * Email retry commands retain the site, selected photos, and shell-quoted note.
	 *
	 * @param string $note Moderator note.
	 */
	#[DataProvider( 'email_retry_notes' )]
	public function test_email_retry_command_preserves_site_and_arguments( string $note ): void {
		// wp-env fixes WP_HOME, so simulate the selected site's URL through its filter.
		add_filter( 'home_url', static fn() => 'https://example.org/photos/' );
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$moderator   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( $moderator );
		$first_id           = Helpers::create_photo( [ 'post_author' => $contributor ] );
		$second_id          = Helpers::create_photo( [ 'post_author' => $contributor ] );
		WP_CLI::$on_confirm = static function () {};
		add_filter( 'pre_wp_mail', '__return_false' );
		$error = null;
		try {
			( new CLI() )->retract( [ (string) $contributor, (string) $first_id, (string) $second_id ], [ 'note' => $note ] );
		} catch ( RuntimeException $exception ) {
			$error = $exception->getMessage();
		} finally {
			remove_filter( 'pre_wp_mail', '__return_false' );
		}

		$this->assertSame( 'Retracted 2 photo(s), but the contributor was not emailed.', $error );
		$this->assertSame( $note, get_post_meta( $first_id, 'moderator_note_to_user', true ) );
		$this->assertSame( $note, get_post_meta( $second_id, 'moderator_note_to_user', true ) );
		$this->assertSame( 'reject', get_post_status( $first_id ) );
		$this->assertSame( 'reject', get_post_status( $second_id ) );
		$commands = array_values( array_filter( WP_CLI::$logs, static fn( $message ) => str_contains( $message, 'wp photos retract ' ) ) );
		$this->assertCount( 1, $commands );
		$this->assertSame(
			"    wp photos retract {$contributor} {$first_id} {$second_id} --email-only --url='https://example.org/photos/'" . ( $note ? ' --note=' . escapeshellarg( $note ) : '' ),
			$commands[0]
		);
	}

	/**
	 * Provides absent notes and notes containing shell metacharacters.
	 *
	 * @return array
	 */
	public static function email_retry_notes(): array {
		return [
			'backslashes' => [ 'Keep A\\B and C:\\photos\\original.jpg.' ],
			'no note'     => [ '' ],
			'quoted note' => [ "Contributor's request; keep \"quotes\" & \$variables literal." ],
		];
	}

	/**
	 * Invalid IDs abort the whole command before even valid photos are processed.
	 *
	 * @param string $invalid_id Invalid photo ID argument.
	 */
	#[DataProvider( 'invalid_photo_ids' )]
	public function test_invalid_photo_ids_abort_before_retraction( string $invalid_id ): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$moderator   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( $moderator );
		$post_id  = Helpers::create_photo( [ 'post_author' => $contributor ] );
		$metadata = get_post_meta( $post_id );
		reset_phpmailer_instance();

		WP_CLI::$on_confirm = function () {
			$this->fail( 'Invalid IDs must be rejected before confirmation.' );
		};

		$error = null;
		try {
			( new CLI() )->retract(
				[ (string) $contributor, (string) $post_id, $invalid_id ],
				[ 'skip-email' => true ]
			);
		} catch ( RuntimeException $exception ) {
			$error = $exception->getMessage();
		}

		$this->assertSame( 'Invalid photo ID(s): ' . $invalid_id, $error );
		$this->assertSame( [], WP_CLI::$preview );
		$this->assertSame( [], WP_CLI::$warnings );
		$this->assertSame( [], WP_CLI::$successes );
		$this->assertSame( 'pending', get_post_status( $post_id ) );
		$this->assertSame( $metadata, get_post_meta( $post_id ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * Provides malformed IDs and decimal integers beyond the platform limit.
	 *
	 * @return array
	 */
	public static function invalid_photo_ids(): array {
		return [
			// PHP_INT_MAX ends in 7 on both 32-bit and 64-bit platforms; avoid float conversion.
			'one above maximum'   => [ substr( (string) PHP_INT_MAX, 0, -1 ) . '8' ],
			'very large integer'  => [ str_repeat( '9', 100 ) ],
			'zero'                => [ '0' ],
			'negative'            => [ '-1' ],
			'explicit plus'       => [ '+1' ],
			'leading zero'        => [ '01' ],
			'fraction'            => [ '1.5' ],
			'scientific notation' => [ '1e3' ],
			'leading whitespace'  => [ ' 1' ],
			'trailing whitespace' => [ '1 ' ],
			'alphanumeric'        => [ '123abc' ],
			'empty'               => [ '' ],
		];
	}

	/** Valid decimal IDs, including PHP_INT_MAX, pass input validation. */
	public function test_valid_photo_ids_reach_preview(): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$moderator   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( $moderator );
		$post_id = Helpers::create_photo( [ 'post_author' => $contributor ] );
		$this->assertNull( get_post( PHP_INT_MAX ) );

		( new CLI() )->retract(
			[ (string) $contributor, (string) $post_id, (string) PHP_INT_MAX ],
			[ 'dry-run' => true ]
		);

		$this->assertSame( [ $post_id ], array_column( WP_CLI::$preview, 'ID' ) );
		// An in-range but nonexistent ID is skipped, rather than rejected as invalid input.
		$this->assertSame( [ 'Skipping ' . PHP_INT_MAX . ': not a photo.' ], WP_CLI::$warnings );
		$this->assertSame( [ 'Dry run: no photos were retracted.' ], WP_CLI::$successes );
		$this->assertSame( 'pending', get_post_status( $post_id ) );
	}

	/**
	 * Status changes must not silently alter what the moderator confirmed.
	 *
	 * @param string $preview_status Status shown in the preview.
	 * @param string $current_status Status when the moderator confirms.
	 */
	#[DataProvider( 'confirmation_statuses' )]
	public function test_retraction_requires_previewed_status( string $preview_status, string $current_status ): void {
		$contributor = self::factory()->user->create( [ 'role' => 'contributor' ] );
		$moderator   = self::factory()->user->create( [ 'role' => 'administrator' ] );
		get_user_by( 'id', $moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( $moderator );

		$post_id = Helpers::create_photo(
			[
				'post_author' => $contributor,
				'post_status' => $preview_status,
			],
			term_defaults: true
		);
		$this->assertSame( $preview_status, get_post_status( $post_id ) );
		update_post_meta( $post_id, 'moderator_note_to_user', 'Existing note' );

		$upload = wp_upload_bits( "cli-retraction-{$post_id}.jpg", null, 'Test image' );
		$this->assertFalse( $upload['error'] );
		$attachment_id = wp_insert_attachment(
			[ 'post_mime_type' => 'image/jpeg' ],
			$upload['file'],
			$post_id,
			true
		);
		$this->assertNotWPError( $attachment_id );

		$metadata           = [];
		WP_CLI::$on_confirm = function () use ( $post_id, $preview_status, $current_status, &$metadata ) {
			$this->assertSame( $preview_status, WP_CLI::$preview[0]['status'] );
			$this->assertSame( $post_id, WP_CLI::$preview[0]['ID'] );
			if ( $preview_status !== $current_status ) {
				$this->assertNotWPError(
					wp_update_post(
						[
							'ID'          => $post_id,
							'post_status' => $current_status,
						],
						true
					)
				);
			}
			$this->assertSame( $current_status, get_post_status( $post_id ) );
			$metadata = get_post_meta( $post_id );
			reset_phpmailer_instance();
		};

		$error = null;
		try {
			try {
				( new CLI() )->retract(
					[ (string) $contributor, (string) $post_id ],
					[
						'skip-email' => true,
						'note'       => 'Replacement note',
					]
				);
			} catch ( RuntimeException $exception ) {
				$error = $exception->getMessage();
			}

			if ( $preview_status !== $current_status ) {
				$this->assertSame( 'Retracted 0 photo(s), but 1 failed.', $error );
				$this->assertSame( $current_status, get_post_status( $post_id ) );
				$this->assertSame( $metadata, get_post_meta( $post_id ) );
				$this->assertNotNull( get_post( $attachment_id ) );
				$this->assertFileExists( $upload['file'] );
				$this->assertCount( 1, WP_CLI::$warnings );
				$this->assertSame( [], WP_CLI::$successes );
			} else {
				$this->assertNull( $error );
				$this->assertSame( 'reject', get_post_status( $post_id ) );
				$this->assertSame( $preview_status, Retraction::get_retracted_from( $post_id ) );
				$this->assertNull( get_post( $attachment_id ) );
				$this->assertFileDoesNotExist( $upload['file'] );
				$this->assertSame( [], WP_CLI::$warnings );
				$this->assertSame( [ 'Retracted 1 photo(s).' ], WP_CLI::$successes );
			}
			$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
		} finally {
			wp_delete_file( $upload['file'] );
		}
	}

	/**
	 * Provides changed and unchanged statuses across confirmation.
	 *
	 * @return array
	 */
	public static function confirmation_statuses(): array {
		return [
			'pending becomes published' => [ 'pending', 'publish' ],
			'pending becomes flagged'   => [ 'pending', 'flagged' ],
			'published becomes pending' => [ 'publish', 'pending' ],
			'pending stays pending'     => [ 'pending', 'pending' ],
			'published stays published' => [ 'publish', 'publish' ],
		];
	}
}
