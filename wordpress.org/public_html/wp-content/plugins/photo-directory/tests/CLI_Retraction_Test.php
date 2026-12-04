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
