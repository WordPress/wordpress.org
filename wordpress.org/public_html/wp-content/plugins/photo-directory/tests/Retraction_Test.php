<?php
/**
 * Tests photo retraction.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use WordPressdotorg\Photo_Directory\Tests\Helpers;
use WordPressdotorg\Photo_Directory\Flagged;
use WordPressdotorg\Photo_Directory\Photo;
use WordPressdotorg\Photo_Directory\Posts;
use WordPressdotorg\Photo_Directory\Registrations;
use WordPressdotorg\Photo_Directory\Rejection;
use WordPressdotorg\Photo_Directory\Retraction;
use WordPressdotorg\Photo_Directory\User;

/**
 * Tests for `Retraction`.
 *
 * @group photo-directory
 */
#[Group( 'photo-directory' )]
class Retraction_Test extends WP_UnitTestCase {

	/**
	 * The contributor.
	 *
	 * @var int
	 */
	protected static $contributor;

	/**
	 * A moderator.
	 *
	 * @var int
	 */
	protected static $moderator;

	/**
	 * A user who is neither the contributor nor a moderator.
	 *
	 * @var int
	 */
	protected static $other_user;

	/**
	 * Creates shared fixtures.
	 *
	 * @param WP_UnitTest_Factory $factory Factory.
	 * @return void
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$contributor = $factory->user->create( array( 'role' => 'contributor' ) );
		self::$moderator   = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$other_user  = $factory->user->create( array( 'role' => 'contributor' ) );
	}

	/**
	 * Resets the mailer before each test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		reset_phpmailer_instance();
	}

	/**
	 * Saving an editable private note must preserve disabled fields, including stale submissions.
	 *
	 * @param string $initial_status Original photo status.
	 * @param string $action Retraction, ordinary rejection, or no transition.
	 * @param bool   $stale_form Whether an older form submits the disabled fields.
	 */
	#[DataProvider( 'private_note_save_scenarios' )]
	public function test_private_note_save_preserves_omitted_fields( string $initial_status, string $action, bool $stale_form = false ): void {
		get_user_by( 'id', self::$moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( self::$moderator );
		$post_id = $this->create_photo( $initial_status );
		if ( 'retract' === $action ) {
			$this->assertTrue( Retraction::retract( $post_id, [ 'send_email' => false ] ) );
		} elseif ( 'reject' === $action ) {
			update_post_meta( $post_id, 'rejected_reason', 'faces' );
			$this->assertNotWPError(
				wp_update_post(
					[
						'ID'          => $post_id,
						'post_status' => 'reject',
					],
					true
				)
			);
		}
		update_post_meta( $post_id, 'moderator_note_to_user', 'Original rejection note' );
		update_post_meta( $post_id, 'moderator_note_to_user_on_publish', 'Original approval note' );
		update_post_meta( $post_id, 'moderator_private_note', 'Earlier private note' );
		$reason         = Rejection::get_rejection_reason( $post_id );
		$retracted_from = Retraction::get_retracted_from( $post_id );
		$before         = get_post_meta( $post_id );
		unset( $before['moderator_private_note'] );
		reset_phpmailer_instance();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve the test request; the handler verifies its nonce.
		$original_post = $_POST;
		try {
			foreach ( [ 'Updated private note', '' ] as $private_note ) {
				$_POST = [
					'photo-rejection-nonce'  => wp_create_nonce( 'photo-rejection-post-save-' . $post_id ),
					'moderator_private_note' => $private_note,
				];
				if ( $stale_form ) {
					$_POST['rejected_reason']                   = 'general';
					$_POST['moderator_note_to_user']            = 'Stale rejection note';
					$_POST['moderator_note_to_user_on_publish'] = 'Stale approval note';
				}
				$this->assertNotWPError(
					wp_update_post(
						[
							'ID'           => $post_id,
							'post_content' => 'Updated caption',
						],
						true
					)
				);
				$this->assertSame( $private_note, get_post_meta( $post_id, 'moderator_private_note', true ) );
				$this->assertSame( $reason, Rejection::get_rejection_reason( $post_id ) );
				$this->assertSame( $retracted_from, Retraction::get_retracted_from( $post_id ) );
				$after = get_post_meta( $post_id );
				unset( $after['moderator_private_note'] );
				$this->assertEquals( $before, $after );
				$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
			}
		} finally {
			$_POST = $original_post;
		}
	}

	/**
	 * Provides retracted, rejected, and published photos with disabled fields.
	 *
	 * @return array
	 */
	public static function private_note_save_scenarios(): array {
		return [
			'retracted pending photo'         => [ 'pending', 'retract' ],
			'retracted published photo'       => [ 'publish', 'retract' ],
			'ordinary rejection'              => [ 'pending', 'reject' ],
			'published photo'                 => [ 'publish', 'none' ],
			'stale pending retraction form'   => [ 'pending', 'retract', true ],
			'stale published retraction form' => [ 'publish', 'retract', true ],
			'stale ordinary rejection form'   => [ 'pending', 'reject', true ],
		];
	}

	/** Initial rejection still saves the submitted reason and notes before sending email. */
	public function test_initial_rejection_saves_submitted_fields(): void {
		get_user_by( 'id', self::$moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( self::$moderator );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve the test request; the handler verifies its nonce.
		$original_post = $_POST;
		try {
			foreach ( [ 'pending', 'publish' ] as $status ) {
				$post_id = $this->create_photo( $status );
				$fields  = [
					'rejected_reason'                   => 'faces',
					'moderator_note_to_user'            => 'Please avoid recognizable faces.',
					'moderator_note_to_user_on_publish' => 'Approval note',
					'moderator_private_note'            => 'Private note',
				];
				$_POST   = $fields + [ 'photo-rejection-nonce' => wp_create_nonce( 'photo-rejection-post-save-' . $post_id ) ];
				$this->assertSame(
					$post_id,
					wp_update_post(
						[
							'ID'          => $post_id,
							'post_status' => 'reject',
						],
						true
					)
				);
				$this->assertSame( 'reject', get_post_status( $post_id ) );
				foreach ( $fields as $key => $value ) {
					$this->assertSame( $value, get_post_meta( $post_id, $key, true ) );
				}
				$this->assertStringContainsString( 'Please avoid recognizable faces.', tests_retrieve_phpmailer_instance()->get_sent()->body );
				$_POST = [];
			}
		} finally {
			$_POST = $original_post;
		}
	}

	/** Explicitly empty submitted fields still clear previously saved values. */
	public function test_explicit_empty_rejection_fields_are_cleared(): void {
		get_user_by( 'id', self::$moderator )->add_cap( 'delete_photos' );
		wp_set_current_user( self::$moderator );
		$post_id = $this->create_photo();
		$keys    = [ 'rejected_reason', 'moderator_note_to_user', 'moderator_note_to_user_on_publish', 'moderator_private_note' ];
		foreach ( $keys as $key ) {
			update_post_meta( $post_id, $key, 'Previous value' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Preserve the test request; the handler verifies its nonce.
		$original_post = $_POST;
		try {
			$_POST                          = array_fill_keys( $keys, '' );
			$_POST['photo-rejection-nonce'] = wp_create_nonce( 'photo-rejection-post-save-' . $post_id );
			$this->assertNotWPError(
				wp_update_post(
					[
						'ID'           => $post_id,
						'post_content' => 'Updated caption',
					],
					true
				)
			);
			foreach ( $keys as $key ) {
				$this->assertFalse( metadata_exists( 'post', $post_id, $key ) );
			}
		} finally {
			$_POST = $original_post;
		}
	}

	/**
	 * Creates a photo post.
	 *
	 * @param string $status Post status.
	 * @param array  $terms  Optional. Terms to set on the post. See Helpers::create_photo().
	 * @param string $hash   Optional. File hash.
	 * @return int Post ID.
	 */
	protected function create_photo( string $status = 'pending', array $terms = [], string $hash = '' ): int {
		$post_id = Helpers::create_photo(
			[
				'post_status' => $status,
				'post_author' => self::$contributor,
			],
			$terms,
			hash: $hash
		);

		if ( 'publish' === $status ) {
			reset_phpmailer_instance();
		}

		return $post_id;
	}

	/**
	 * Stores a log of pending retractions at the given ages for the contributor.
	 *
	 * @param int[] $ages_in_seconds Ages of the retractions.
	 * @return int[] Timestamps of the retractions, in the order of their ages.
	 */
	protected function set_pending_retraction_ages( array $ages_in_seconds ): array {
		$now   = time();
		$times = array();
		delete_user_meta( self::$contributor, Retraction::USER_META_PENDING_RETRACTIONS );
		foreach ( $ages_in_seconds as $i => $age ) {
			$times[] = $now - $age;
			add_user_meta(
				self::$contributor,
				Retraction::USER_META_PENDING_RETRACTIONS,
				array(
					'post_id' => 1000 + $i,
					'time'    => $now - $age,
				)
			);
		}

		return $times;
	}

	/**
	 * A contributor retracting their own pending photo.
	 *
	 * @return void
	 */
	public function test_self_retraction_of_pending_photo(): void {
		$hash    = md5( 'self-retraction' );
		$post_id = $this->create_photo( 'pending', hash: $hash );
		wp_set_current_user( self::$contributor );

		$this->assertTrue( Retraction::can_user_retract( $post_id ) );
		$this->assertTrue( Retraction::retract( $post_id ) );

		$this->assertTrue( Rejection::is_post_rejected( $post_id ) );
		$this->assertSame( Retraction::REJECTION_REASON, Rejection::get_rejection_reason( $post_id ) );
		$this->assertSame( 'pending', Retraction::get_retracted_from( $post_id ) );
		$this->assertTrue( Retraction::is_self_retraction( $post_id ) );
		$this->assertSame( '', get_post_meta( $post_id, 'rejected_by', true ), 'Contributor must not be recorded as the rejecting moderator.' );
		$this->assertFalse( Photo::hash_exists( $hash ), 'Retracted pending photo must be resubmittable.' );
		$this->assertSame( 1, Retraction::count_retractions( self::$contributor, 'pending' ) );
		$this->assertSame( 0, Retraction::count_retractions( self::$contributor, 'publish' ) );
		$this->assertSame( 0, User::count_rejected_photos( self::$contributor ), 'Retractions must not count as rejections.' );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent(), 'No email is sent for self-retractions.' );
	}

	/**
	 * A moderator retracting a published photo on the contributor's behalf.
	 *
	 * @return void
	 */
	public function test_moderator_retraction_of_published_photo(): void {
		$hash    = md5( 'published-retraction' );
		$post_id = $this->create_photo( 'publish', hash: $hash );
		wp_set_current_user( self::$moderator );

		$this->assertTrue( Retraction::retract( $post_id, array( 'note' => 'Removed as discussed.' ) ) );

		$this->assertSame( 'publish', Retraction::get_retracted_from( $post_id ) );
		$this->assertFalse( Retraction::is_self_retraction( $post_id ) );
		$this->assertSame( self::$moderator, (int) get_post_meta( $post_id, 'rejected_by', true ) );
		$this->assertTrue( Photo::hash_exists( $hash ), 'Retracted published photo must remain blocked from resubmission.' );
		$this->assertSame( 1, Retraction::count_retractions( self::$contributor, 'publish' ) );
		$this->assertSame( 0, Retraction::count_retractions( self::$contributor, 'pending' ) );

		$email = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertNotEmpty( $email );
		$this->assertStringContainsString( 'removed at your request', $email->subject );
		$this->assertStringContainsString( 'CC0', $email->body );
		$this->assertStringContainsString( 'Removed as discussed.', $email->body );
	}

	/**
	 * Unslashed moderator notes must survive storage and the email built from that storage.
	 *
	 * @param string $note Moderator note.
	 */
	#[DataProvider( 'moderator_notes' )]
	public function test_moderator_note_round_trips_through_storage_and_email( string $note ): void {
		$post_id = $this->create_photo();
		wp_set_current_user( self::$moderator );
		$this->assertTrue( Retraction::retract( $post_id, [ 'note' => $note ] ) );
		$this->assertSame( $note, get_post_meta( $post_id, 'moderator_note_to_user', true ) );
		$this->assertSame( $note, Rejection::get_moderator_note_to_user( $post_id, 'reject' ) );
		$email = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertNotEmpty( $email );
		$this->assertStringContainsString( $note, $email->body );
	}

	/**
	 * Provides ordinary notes and literal backslashes with quotation marks.
	 *
	 * @return array
	 */
	public static function moderator_notes(): array {
		return [
			'plain'                  => [ 'Removed as discussed.' ],
			'backslashes and quotes' => [ "Keep A\\B and C:\\photos\\original.jpg; \"quoted\" and O'Reilly." ],
		];
	}

	/**
	 * Failed summary emails can be retried after trashing without losing the original photo status.
	 */
	public function test_retraction_email_retry_after_trashing(): void {
		foreach ( [ 'pending', 'publish' ] as $status ) {
			$post_id = $this->create_photo( $status );
			wp_set_current_user( self::$moderator );
			reset_phpmailer_instance();
			add_filter( 'pre_wp_mail', '__return_false' );
			$this->assertTrue( Retraction::retract( $post_id ) );
			remove_filter( 'pre_wp_mail', '__return_false' );

			$this->assertNotFalse( wp_trash_post( $post_id ) );
			$this->assertSame( 'trash', get_post_status( $post_id ) );
			$this->assertSame( Rejection::get_post_status(), get_post_meta( $post_id, '_wp_trash_meta_status', true ) );
			// This helper also determines eligibility for the CLI's --email-only option.
			$this->assertSame( $status, Retraction::get_retracted_from( $post_id ) );
			$this->assertTrue( Retraction::send_email( get_user_by( 'id', self::$contributor ), [ get_post( $post_id ) ] ) );
			$email = tests_retrieve_phpmailer_instance()->get_sent();
			$this->assertStringContainsString( 'Status when removed: ' . Retraction::get_retracted_from_label( $status ), $email->body );
			if ( 'publish' === $status ) {
				$this->assertStringContainsString( 'CC0', $email->body );
				$this->assertStringNotContainsString( 'may be submitted again', $email->body );
			} else {
				$this->assertStringContainsString( 'may be submitted again', $email->body );
				$this->assertStringNotContainsString( 'CC0', $email->body );
			}
			$this->assertSame( 'trash', get_post_status( $post_id ) );
			$this->assertSame( 1, Retraction::count_retractions( self::$contributor, $status ) );
		}
	}

	/**
	 * Trash alone, an unrelated prior status, or invalid metadata cannot establish a retraction.
	 */
	public function test_trashed_photo_requires_rejected_prior_status_and_retraction_metadata(): void {
		$post_id = $this->create_photo();
		update_post_meta( $post_id, Retraction::META_KEY_RETRACTED_FROM, 'publish' );
		$this->assertSame( '', Retraction::get_retracted_from( $post_id ) );
		wp_trash_post( $post_id );
		$this->assertSame( '', Retraction::get_retracted_from( $post_id ) );

		delete_post_meta( $post_id, '_wp_trash_meta_status' );
		$this->assertSame( '', Retraction::get_retracted_from( $post_id ) );
		update_post_meta( $post_id, '_wp_trash_meta_status', Rejection::get_post_status() );
		delete_post_meta( $post_id, Retraction::META_KEY_RETRACTED_FROM );
		$this->assertSame( '', Retraction::get_retracted_from( $post_id ) );
		update_post_meta( $post_id, Retraction::META_KEY_RETRACTED_FROM, 'draft' );
		$this->assertSame( '', Retraction::get_retracted_from( $post_id ) );
	}

	/**
	 * Each retraction is logged as a separate meta entry, and duplicates are ignored.
	 *
	 * @return void
	 */
	public function test_retractions_are_logged_as_separate_entries(): void {
		$first_id  = $this->create_photo( 'pending' );
		$second_id = $this->create_photo( 'pending' );
		wp_set_current_user( self::$moderator );

		Retraction::retract( $first_id );
		Retraction::retract( $second_id );
		$this->assertCount( 2, get_user_meta( self::$contributor, Retraction::USER_META_PENDING_RETRACTIONS, false ) );

		// As if a concurrent request also logged the retraction.
		add_user_meta(
			self::$contributor,
			Retraction::USER_META_PENDING_RETRACTIONS,
			array(
				'post_id' => $first_id,
				'time'    => time(),
			)
		);
		$this->assertSame( 2, Retraction::count_retractions( self::$contributor, 'pending' ) );
	}

	/**
	 * Retraction emails can be suppressed, e.g. for bulk retractions.
	 *
	 * @return void
	 */
	public function test_retraction_email_can_be_suppressed(): void {
		$post_id = $this->create_photo( 'pending' );
		wp_set_current_user( self::$moderator );

		$this->assertTrue( Retraction::retract( $post_id, array( 'send_email' => false ) ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
	}

	/**
	 * A photo is not recorded as emailed if the retraction email fails to send.
	 *
	 * @return void
	 */
	public function test_failed_retraction_email_is_not_recorded_as_sent(): void {
		$post_id = $this->create_photo( 'pending' );
		wp_set_current_user( self::$moderator );
		add_filter( 'pre_wp_mail', '__return_false' );

		$this->assertTrue( Retraction::retract( $post_id ) );
		$this->assertSame( '', get_post_meta( $post_id, 'emailed_user', true ) );
	}

	/**
	 * Only recent pending retractions count towards the limit.
	 *
	 * @return void
	 */
	public function test_retraction_limit_uses_rolling_window(): void {
		$period = Retraction::get_retraction_limit_period();

		$this->set_pending_retraction_ages( array( HOUR_IN_SECONDS, DAY_IN_SECONDS, 2 * DAY_IN_SECONDS, 3 * DAY_IN_SECONDS, $period + HOUR_IN_SECONDS ) );
		$this->assertSame( 4, Retraction::count_recent_retractions( self::$contributor ) );
		$this->assertFalse( Retraction::has_reached_retraction_limit( self::$contributor ) );
		$this->assertSame( 0, Retraction::get_next_retraction_time( self::$contributor ) );

		$times = $this->set_pending_retraction_ages( array( HOUR_IN_SECONDS, DAY_IN_SECONDS, 2 * DAY_IN_SECONDS, 3 * DAY_IN_SECONDS, 4 * DAY_IN_SECONDS ) );
		$this->assertTrue( Retraction::has_reached_retraction_limit( self::$contributor ) );

		// Retracting becomes possible once the oldest recent retraction ages out.
		$this->assertSame( min( $times ) + $period, Retraction::get_next_retraction_time( self::$contributor ) );
	}

	/**
	 * A limit of zero disables self-service retraction without promising a date when it resumes.
	 *
	 * @return void
	 */
	public function test_zero_retraction_limit_has_no_next_retraction_time(): void {
		add_filter( 'wporg_photos_max_recent_retractions', '__return_zero' );
		$this->set_pending_retraction_ages( array( HOUR_IN_SECONDS ) );

		$this->assertTrue( Retraction::has_reached_retraction_limit( self::$contributor ) );
		$this->assertSame( 0, Retraction::get_next_retraction_time( self::$contributor ) );
		$this->assertStringNotContainsString( 'again after', Retraction::get_limit_reached_message( self::$contributor ) );
	}

	/**
	 * The limit notice shown after a refused retraction reflects the current limit.
	 *
	 * @return void
	 */
	public function test_limit_reached_notice_reflects_current_limit(): void {
		wp_set_current_user( self::$contributor );
		$_GET[ Retraction::QUERY_VAR_RESULT ] = 'limit_reached';

		$this->set_pending_retraction_ages( array_fill( 0, Retraction::MAX_RECENT_RETRACTIONS, HOUR_IN_SECONDS ) );
		$this->assertStringContainsString( 'again after', Retraction::output_retraction_notices( '' ) );

		$this->set_pending_retraction_ages( array() );
		$notice = Retraction::output_retraction_notices( '' );
		$this->assertStringContainsString( 'Please try again', $notice );
		$this->assertStringNotContainsString( 'again after', $notice );

		unset( $_GET[ Retraction::QUERY_VAR_RESULT ] );
	}

	/**
	 * Only as many retractions as remain within the limit can be reserved.
	 *
	 * @return void
	 */
	public function test_retraction_reservations_respect_limit(): void {
		$reserve = new ReflectionMethod( Retraction::class, 'reserve_retraction' );
		$release = new ReflectionMethod( Retraction::class, 'release_retraction' );
		$this->set_pending_retraction_ages( array_fill( 0, Retraction::MAX_RECENT_RETRACTIONS - 1, HOUR_IN_SECONDS ) );

		$first_id  = $this->create_photo( 'pending' );
		$second_id = $this->create_photo( 'pending' );

		$reservation = $reserve->invoke( null, $first_id, self::$contributor );
		$this->assertIsInt( $reservation );
		$this->assertSame( Retraction::MAX_RECENT_RETRACTIONS - 1, Retraction::count_retractions( self::$contributor ) );
		$refused = $reserve->invoke( null, $second_id, self::$contributor );
		$this->assertWPError( $refused, 'The last place within the limit must only be reserved once.' );
		$this->assertSame( 'limit_reached', $refused->get_error_code() );
		$this->assertSame( Retraction::MAX_RECENT_RETRACTIONS, Retraction::count_recent_retractions( self::$contributor ) );

		$release->invoke( null, $reservation );
		$this->assertSame( Retraction::MAX_RECENT_RETRACTIONS - 1, Retraction::count_recent_retractions( self::$contributor ) );

		// Completion is logged separately and must not double-count the still-held reservation.
		$reservation = $reserve->invoke( null, $second_id, self::$contributor );
		$this->assertIsInt( $reservation );
		wp_set_current_user( self::$contributor );
		$this->assertTrue( Retraction::retract( $second_id ) );
		$this->assertCount( Retraction::MAX_RECENT_RETRACTIONS, get_user_meta( self::$contributor, Retraction::USER_META_PENDING_RETRACTIONS, false ) );
		$this->assertSame( Retraction::MAX_RECENT_RETRACTIONS, Retraction::count_recent_retractions( self::$contributor ) );
		$release->invoke( null, $reservation );
		$this->assertSame( Retraction::MAX_RECENT_RETRACTIONS, Retraction::count_recent_retractions( self::$contributor ) );
	}

	/** Abandoned reservations expire without ever entering the completed log. */
	public function test_abandoned_reservations_do_not_affect_lifetime_totals(): void {
		$reserve     = new ReflectionMethod( Retraction::class, 'reserve_retraction' );
		$post_id     = $this->create_photo();
		$reservation = $reserve->invoke( null, $post_id, self::$contributor );
		$this->assertIsInt( $reservation );
		$this->assertSame( 0, Retraction::count_retractions( self::$contributor ) );
		$this->assertSame( 1, Retraction::count_recent_retractions( self::$contributor ) );
		$expired = [
			'post_id' => $post_id,
			'time'    => time() - Retraction::get_retraction_limit_period() - 1,
		];
		$this->assertTrue( update_metadata_by_mid( 'user', $reservation, $expired ) );
		$this->assertSame( 0, Retraction::count_recent_retractions( self::$contributor ) );
		$this->assertSame( 0, Retraction::count_retractions( self::$contributor ) );
		$this->assertFalse( get_metadata_by_mid( 'user', $reservation ) );
		$this->assertSame( 'pending', get_post_status( $post_id ) );

		// The reservation path must also discard expired entries without a prior count call.
		$expired_id = add_user_meta( self::$contributor, Retraction::USER_META_RETRACTION_RESERVATIONS, $expired );
		$this->assertIsInt( $reserve->invoke( null, $post_id, self::$contributor ) );
		$this->assertFalse( get_metadata_by_mid( 'user', $expired_id ) );
		$this->assertSame( 0, Retraction::count_retractions( self::$contributor ) );
	}

	/** Invalid reservation values must not cause valid reservations to be cleared. */
	public function test_invalid_reservations_do_not_release_active_slots(): void {
		$this->assertSame( 0, Retraction::count_recent_retractions( 0 ) );
		$reserve     = new ReflectionMethod( Retraction::class, 'reserve_retraction' );
		$reservation = $reserve->invoke( null, $this->create_photo(), self::$contributor );
		$this->assertIsInt( $reservation );
		add_user_meta( self::$contributor, Retraction::USER_META_RETRACTION_RESERVATIONS, [] );
		$this->assertSame( 1, Retraction::count_recent_retractions( self::$contributor ) );
		$this->assertNotFalse( get_metadata_by_mid( 'user', $reservation ) );
	}

	/** Completion after a competing reservation was inserted must not free an extra slot. */
	public function test_reservation_counts_later_completion_after_release(): void {
		$reserve = new ReflectionMethod( Retraction::class, 'reserve_retraction' );
		$release = new ReflectionMethod( Retraction::class, 'release_retraction' );
		$this->set_pending_retraction_ages( array_fill( 0, Retraction::MAX_RECENT_RETRACTIONS - 1, HOUR_IN_SECONDS ) );
		$first_id          = $this->create_photo();
		$second_id         = $this->create_photo();
		$first_reservation = $reserve->invoke( null, $first_id, self::$contributor );
		$this->assertIsInt( $first_reservation );
		wp_set_current_user( self::$contributor );
		$complete = function ( $meta_id, $user_id, $key, $value ) use ( $first_id, $second_id, $first_reservation, $release ) {
			if ( Retraction::USER_META_RETRACTION_RESERVATIONS === $key && ( $value['post_id'] ?? 0 ) === $second_id ) {
				$this->assertTrue( Retraction::retract( $first_id ) );
				$release->invoke( null, $first_reservation );
			}
		};
		add_action( 'added_user_meta', $complete, 10, 4 );
		try {
			$result = $reserve->invoke( null, $second_id, self::$contributor );
		} finally {
			remove_action( 'added_user_meta', $complete, 10 );
		}
		$this->assertWPError( $result );
		$this->assertSame( 'limit_reached', $result->get_error_code() );
		$this->assertSame( Retraction::MAX_RECENT_RETRACTIONS, Retraction::count_retractions( self::$contributor ) );
		$this->assertSame( Retraction::MAX_RECENT_RETRACTIONS, Retraction::count_recent_retractions( self::$contributor ) );
		$this->assertSame( [], get_user_meta( self::$contributor, Retraction::USER_META_RETRACTION_RESERVATIONS, false ) );
	}

	/**
	 * A repeated request to retract a photo is reported as in progress rather than as reaching the limit.
	 *
	 * @return void
	 */
	public function test_repeated_retraction_reservation_is_in_progress(): void {
		$reserve = new ReflectionMethod( Retraction::class, 'reserve_retraction' );
		$this->set_pending_retraction_ages( array() );
		$post_id = $this->create_photo( 'pending' );

		$this->assertIsInt( $reserve->invoke( null, $post_id, self::$contributor ) );

		$repeated = $reserve->invoke( null, $post_id, self::$contributor );
		$this->assertWPError( $repeated );
		$this->assertSame( 'in_progress', $repeated->get_error_code() );
		$this->assertCount( 1, get_user_meta( self::$contributor, Retraction::USER_META_RETRACTION_RESERVATIONS, false ), 'The repeated reservation must be removed.' );

		wp_set_current_user( self::$contributor );
		$_GET[ Retraction::QUERY_VAR_RESULT ] = 'in_progress';
		$this->assertStringContainsString( 'already being retracted', Retraction::output_retraction_notices( '' ) );
		unset( $_GET[ Retraction::QUERY_VAR_RESULT ] );
	}

	/**
	 * Self-service retraction is refused in the expected cases.
	 *
	 * @return void
	 */
	public function test_can_user_retract_refusals(): void {
		$post_id = $this->create_photo( 'pending' );

		$this->assertSame( 'invalid', Retraction::can_user_retract( $post_id, self::$other_user )->get_error_code() );

		$flagged_id = $this->create_photo( Flagged::get_post_status() );
		$this->assertSame( 'not_pending', Retraction::can_user_retract( $flagged_id, self::$contributor )->get_error_code() );

		$published_id = $this->create_photo( 'publish' );
		$this->assertSame( 'not_pending', Retraction::can_user_retract( $published_id, self::$contributor )->get_error_code() );

		$this->set_pending_retraction_ages( array_fill( 0, Retraction::MAX_RECENT_RETRACTIONS, HOUR_IN_SECONDS ) );
		$this->assertSame( 'limit_reached', Retraction::can_user_retract( $post_id, self::$contributor )->get_error_code() );
	}

	/**
	 * Retractions on behalf of a contributor require a moderator other than the contributor.
	 *
	 * @return void
	 */
	public function test_can_current_user_retract_for(): void {
		$this->assertSame( 'no_user', Retraction::can_current_user_retract_for( self::$contributor )->get_error_code() );

		wp_set_current_user( self::$other_user );
		$this->assertSame( 'not_moderator', Retraction::can_current_user_retract_for( self::$contributor )->get_error_code() );

		( new WP_User( self::$moderator ) )->add_cap( 'delete_photos' );
		wp_set_current_user( self::$moderator );
		$this->assertTrue( Retraction::can_current_user_retract_for( self::$contributor ) );
		$this->assertSame( 'is_contributor', Retraction::can_current_user_retract_for( self::$moderator )->get_error_code() );
	}

	/**
	 * Retractions by moderators count towards the limit without being blocked by it.
	 *
	 * @return void
	 */
	public function test_moderator_retraction_counts_towards_limit_but_is_not_blocked(): void {
		$this->set_pending_retraction_ages( array_fill( 0, Retraction::MAX_RECENT_RETRACTIONS, HOUR_IN_SECONDS ) );
		$post_id = $this->create_photo( 'pending' );
		wp_set_current_user( self::$moderator );

		$this->assertTrue( Retraction::retract( $post_id ) );
		$this->assertSame( Retraction::MAX_RECENT_RETRACTIONS + 1, Retraction::count_recent_retractions( self::$contributor ) );
	}

	/**
	 * Rejecting with a different reason is not a retraction.
	 *
	 * @return void
	 */
	public function test_other_rejections_are_not_retractions(): void {
		$post_id = $this->create_photo( 'pending' );
		wp_set_current_user( self::$moderator );

		update_post_meta( $post_id, 'rejected_reason', 'faces' );
		wp_update_post(
			[
				'ID'          => $post_id,
				'post_status' => Rejection::get_post_status(),
			]
		);

		$this->assertSame( '', Retraction::get_retracted_from( $post_id ) );
		$this->assertSame( 0, Retraction::count_retractions( self::$contributor, 'pending' ) );
		$this->assertSame( 1, User::count_rejected_photos( self::$contributor ) );
	}

	/**
	 * A photo is not rejected if the retraction reason can't be stored.
	 *
	 * @return void
	 */
	public function test_retraction_fails_if_reason_is_not_stored(): void {
		$hash    = md5( 'unstored-reason' );
		$post_id = $this->create_photo( 'pending', hash: $hash );
		wp_set_current_user( self::$moderator );

		add_filter(
			'update_post_metadata',
			function ( $check, $object_id, $meta_key ) {
				return 'rejected_reason' === $meta_key ? false : $check;
			},
			10,
			3
		);

		$this->assertWPError( Retraction::retract( $post_id ) );
		$this->assertSame( 'pending', get_post_status( $post_id ) );
		$this->assertTrue( Photo::hash_exists( $hash ) );
	}

	/**
	 * Moderation meta is restored to its prior state if the photo can't be rejected.
	 *
	 * @return void
	 */
	public function test_failed_retraction_restores_prior_meta(): void {
		$post_id = $this->create_photo( 'pending' );
		update_post_meta( $post_id, 'moderator_note_to_user', wp_slash( 'Earlier note with a \\ backslash.' ) );
		wp_set_current_user( self::$moderator );
		add_filter( 'wp_insert_post_empty_content', '__return_true' );

		$this->assertWPError( Retraction::retract( $post_id, array( 'note' => 'Replacement note.' ) ) );
		$this->assertSame( 'Earlier note with a \\ backslash.', get_post_meta( $post_id, 'moderator_note_to_user', true ) );
		$this->assertFalse( metadata_exists( 'post', $post_id, 'rejected_reason' ) );
	}

	/**
	 * Rollback must not overwrite or recreate another request's moderation metadata.
	 *
	 * @param bool        $prior_exists Whether metadata existed before the retraction.
	 * @param string      $submitted_note Note supplied by this retraction.
	 * @param string|null $concurrent_note A competing note, or null for deletion.
	 */
	#[DataProvider( 'concurrent_rollback_scenarios' )]
	public function test_failed_retraction_preserves_concurrent_meta( bool $prior_exists, string $submitted_note, ?string $concurrent_note ): void {
		$post_id = $this->create_photo();
		wp_set_current_user( self::$moderator );
		if ( $prior_exists ) {
			update_post_meta( $post_id, 'rejected_reason', 'general' );
			update_post_meta( $post_id, 'moderator_note_to_user', 'Earlier note' );
		}
		$competing_edit = static function ( $is_empty, $postarr ) use ( $post_id, $concurrent_note ) {
			if ( (int) ( $postarr['ID'] ?? 0 ) === $post_id ) {
				update_post_meta( $post_id, 'rejected_reason', 'faces' );
				if ( null === $concurrent_note ) {
					delete_post_meta( $post_id, 'moderator_note_to_user' );
				} else {
					update_post_meta( $post_id, 'moderator_note_to_user', wp_slash( $concurrent_note ) );
				}
				return true;
			}
			return $is_empty;
		};
		add_filter( 'wp_insert_post_empty_content', $competing_edit, 10, 2 );
		try {
			$this->assertWPError( Retraction::retract( $post_id, [ 'note' => $submitted_note ] ) );
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $competing_edit, 10 );
		}
		$this->assertSame( 'faces', get_post_meta( $post_id, 'rejected_reason', true ) );
		$this->assertSame( $concurrent_note ?? '', get_post_meta( $post_id, 'moderator_note_to_user', true ) );
		$this->assertSame( null !== $concurrent_note, metadata_exists( 'post', $post_id, 'moderator_note_to_user' ) );
		$this->assertSame( 0, Retraction::count_retractions( self::$contributor ) );
	}

	/**
	 * A competing transition can adopt identical values just before rollback executes.
	 *
	 * @param string $initial_status Status when the losing attempt started.
	 * @param string $committed_status Status committed by the other request.
	 * @param bool   $prior_exists Whether rollback would restore or delete metadata.
	 */
	#[DataProvider( 'committed_retraction_rollback_scenarios' )]
	public function test_rollback_preserves_values_adopted_by_committed_retraction( string $initial_status, string $committed_status, bool $prior_exists ): void {
		global $wpdb;
		$post_id = $this->create_photo( $initial_status );
		wp_set_current_user( self::$moderator );
		if ( $prior_exists ) {
			update_post_meta( $post_id, 'rejected_reason', 'general' );
			update_post_meta( $post_id, 'moderator_note_to_user', 'Earlier note' );
		}
		$committed = false;
		$compete   = static function ( $query ) use ( $wpdb, $post_id, $committed_status, &$committed ) {
			// Simulate another connection committing after any preliminary reads, immediately
			// before the losing request's first metadata rollback statement reaches the database.
			if ( ! $committed && str_contains( $query, $wpdb->postmeta )
				&& str_contains( $query, 'BINARY' ) && str_contains( $query, 'rejected_reason' )
				&& preg_match( '/^(DELETE|UPDATE) /', $query )
			) {
				$committed = true;
				$wpdb->update( $wpdb->posts, [ 'post_status' => $committed_status ], [ 'ID' => $post_id ] );
				// Deliberately leave the object cache stale and attribution unwritten: the
				// committed status must protect values even before the winner's hooks finish.
			}
			return $query;
		};
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		add_filter( 'query', $compete );
		try {
			$this->assertWPError( Retraction::retract( $post_id, [ 'note' => 'Shared note' ] ) );
		} finally {
			remove_filter( 'query', $compete );
			remove_filter( 'wp_insert_post_empty_content', '__return_true' );
		}
		$this->assertTrue( $committed );
		clean_post_cache( $post_id );
		$this->assertSame( $committed_status, get_post_status( $post_id ) );
		$this->assertSame( Retraction::REJECTION_REASON, Rejection::get_rejection_reason( $post_id ) );
		$this->assertSame( 'Shared note', get_post_meta( $post_id, 'moderator_note_to_user', true ) );
	}

	/** Supplies both rollback operations and both finalized statuses. */
	public static function committed_retraction_rollback_scenarios(): array {
		$cases = [];
		foreach ( [ 'pending', 'publish' ] as $initial_status ) {
			foreach ( [ 'reject', 'trash' ] as $committed_status ) {
				foreach ( [ false, true ] as $prior_exists ) {
					$cases[] = [ $initial_status, $committed_status, $prior_exists ];
				}
			}
		}
		return $cases;
	}

	/**
	 * Provides competing updates, deletions, and untouched fields.
	 *
	 * @return array
	 */
	public static function concurrent_rollback_scenarios(): array {
		return [
			'previously absent'     => [ false, 'Replacement note', 'Moderator note' ],
			'previously present'    => [ true, 'Replacement note', 'Moderator note with A\\B' ],
			'no submitted note'     => [ true, '', 'Moderator note' ],
			'concurrent deletion'   => [ true, 'Replacement note', null ],
			'concurrent empty note' => [ true, 'Replacement note', '' ],
			'case-only edit'        => [ true, 'Replacement note', 'replacement note' ],
		];
	}

	/**
	 * A photo whose reason is already the retraction reason can still be retracted.
	 *
	 * @return void
	 */
	public function test_retraction_succeeds_if_reason_is_already_stored(): void {
		$post_id = $this->create_photo( 'pending' );
		update_post_meta( $post_id, 'rejected_reason', Retraction::REJECTION_REASON );
		wp_set_current_user( self::$moderator );

		$this->assertTrue( Retraction::retract( $post_id ) );
	}

	/**
	 * Retraction checks the photo's current state rather than that of a stale copy.
	 *
	 * @return void
	 */
	public function test_retraction_rechecks_stale_photo(): void {
		$post_id = $this->create_photo( 'pending' );
		$stale   = get_post( $post_id );
		wp_set_current_user( self::$moderator );

		update_post_meta( $post_id, 'rejected_reason', 'faces' );
		wp_update_post(
			[
				'ID'          => $post_id,
				'post_status' => Rejection::get_post_status(),
			]
		);

		$this->assertWPError( Retraction::retract( $stale ) );
		$this->assertSame( 'faces', get_post_meta( $post_id, 'rejected_reason', true ) );
		$this->assertSame( 0, Retraction::count_retractions( self::$contributor, 'pending' ) );
	}

	/**
	 * Retraction can be restricted to photos by a given contributor with given statuses.
	 *
	 * @return void
	 */
	public function test_retraction_constraints(): void {
		$published_id = $this->create_photo( 'publish' );
		wp_set_current_user( self::$contributor );

		$this->assertWPError( Retraction::retract( $published_id, array( 'statuses' => array( 'pending' ) ) ) );
		$this->assertSame( 'publish', get_post_status( $published_id ) );

		$pending_id = $this->create_photo( 'pending' );
		$this->assertWPError( Retraction::retract( $pending_id, array( 'author' => self::$other_user ) ) );
		$this->assertSame( 'pending', get_post_status( $pending_id ) );

		$this->assertTrue(
			Retraction::retract(
				$pending_id,
				array(
					'author'   => self::$contributor,
					'statuses' => array( 'pending' ),
				)
			)
		);
	}

	/**
	 * The retract link names the photo so repeated links can be told apart.
	 *
	 * The filename is visually hidden; sighted users still see "Retract".
	 *
	 * @return void
	 */
	public function test_retract_link_names_the_file_for_screen_readers(): void {
		$post_id = $this->create_photo();
		wp_set_current_user( self::$contributor );
		$post = get_post( $post_id );

		$link = Retraction::get_retract_link( $post, self::$contributor );

		$this->assertMatchesRegularExpression(
			'/^<a href="[^"]+">Retract <span class="screen-reader-text">photo-' . $post_id . '\.jpg<\/span><\/a>$/',
			$link
		);

		delete_post_meta( $post_id, Registrations::get_meta_key( 'original_filename' ) );

		$this->assertStringContainsString(
			'Retract <span class="screen-reader-text">(unknown)</span>',
			Retraction::get_retract_link( $post, self::$contributor )
		);
	}

	/**
	 * Photos that are already rejected can't be retracted.
	 *
	 * @return void
	 */
	public function test_rejected_photo_is_not_retractable(): void {
		$post_id = $this->create_photo( 'pending' );
		wp_set_current_user( self::$moderator );
		Retraction::retract( $post_id );

		$this->assertWPError( Retraction::retract( $post_id ) );
		$this->assertSame( 1, Retraction::count_retractions( self::$contributor, 'pending' ) );
	}

	/**
	 * A moderator's stale publication cannot undo a retraction or repeat its side effects.
	 */
	public function test_stale_publication_preserves_concurrent_retraction(): void {
		$post_id = $this->create_photo();
		$stale   = get_post( $post_id );
		wp_set_current_user( self::$moderator );

		$did_retract = false;
		$retract     = function ( $data, $postarr ) use ( $post_id, $stale, &$did_retract ) {
			if ( ! $did_retract && (int) ( $postarr['ID'] ?? 0 ) === $post_id ) {
				$did_retract = true;
				wp_set_current_user( self::$contributor );
				$this->assertTrue( Retraction::retract( $post_id ) );
				wp_set_current_user( self::$moderator );
				// Simulate the moderator request retaining its own cached copy.
				wp_cache_set( $post_id, $stale, 'posts' );
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $retract, 20, 2 );

		wp_update_post(
			[
				'ID'          => $post_id,
				'post_status' => 'publish',
			]
		);

		remove_filter( 'wp_insert_post_data', $retract, 20 );

		$this->assertSame( Rejection::get_post_status(), get_post_status( $post_id ) );
		$this->assertSame( 'pending', Retraction::get_retracted_from( $post_id ) );
		$this->assertTrue( Retraction::is_self_retraction( $post_id ) );
		$this->assertSame( '', get_post_meta( $post_id, 'rejected_by', true ) );
		$this->assertSame( 1, Retraction::count_retractions( self::$contributor ) );
		$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );

		$redirect = Rejection::status_change_redirect( 'https://example.org/wp-admin/post.php?message=6', $post_id );
		$this->assertStringContainsString( 'photo-status-change-prevented=1', $redirect );
		$this->assertStringNotContainsString( 'message=', $redirect );

		// The stale form must not clear the reason already recorded by the retraction.
		$_POST['photo-rejection-nonce'] = wp_create_nonce( 'photo-rejection-post-save-' . $post_id );
		Rejection::save_post_meta( $post_id, get_post( $post_id ) );
		unset( $_POST['photo-rejection-nonce'] );
		$this->assertSame( Retraction::REJECTION_REASON, Rejection::get_rejection_reason( $post_id ) );
	}

	/**
	 * A late flagging or publication prevents self-retraction without deleting media or sending mail.
	 */
	public function test_self_retraction_rechecks_status_immediately_before_write(): void {
		global $wpdb;

		foreach ( [ Flagged::get_post_status(), 'publish' ] as $status ) {
			$post_id       = Helpers::create_photo( [ 'post_author' => self::$contributor ], term_defaults: true );
			$attachment_id = self::factory()->post->create(
				[
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
					'post_parent' => $post_id,
				]
			);
			wp_set_current_user( self::$contributor );
			reset_phpmailer_instance();

			$change_status = function ( $data, $postarr ) use ( $wpdb, $post_id, $status ) {
				if ( (int) ( $postarr['ID'] ?? 0 ) === $post_id ) {
					// Deliberately leave the cached photo unchanged, as in a concurrent request.
					$wpdb->update( $wpdb->posts, [ 'post_status' => $status ], [ 'ID' => $post_id ] );
					if ( Flagged::get_post_status() === $status ) {
						update_post_meta( $post_id, Flagged::META_KEY_FLAGGER, self::$moderator );
					}
				}
				return $data;
			};
			add_filter( 'wp_insert_post_data', $change_status, 20, 2 );
			$result = Retraction::retract(
				$post_id,
				[
					'author'   => self::$contributor,
					'statuses' => [ 'pending' ],
				]
			);
			remove_filter( 'wp_insert_post_data', $change_status, 20 );

			$this->assertWPError( $result );
			$this->assertSame( $status, get_post_status( $post_id ) );
			if ( Flagged::get_post_status() === $status ) {
				$this->assertSame( self::$moderator, (int) get_post_meta( $post_id, Flagged::META_KEY_FLAGGER, true ) );
			}
			$this->assertNotNull( get_post( $attachment_id ) );
			$this->assertFalse( metadata_exists( 'post', $post_id, 'rejected_reason' ) );
			$this->assertSame( 0, Retraction::count_retractions( self::$contributor ) );
			$this->assertEmpty( tests_retrieve_phpmailer_instance()->get_sent() );
		}
	}

	/**
	 * A late ownership change must not be overwritten by self-retraction.
	 */
	public function test_self_retraction_rechecks_author_immediately_before_write(): void {
		global $wpdb;
		$post_id = $this->create_photo();
		wp_set_current_user( self::$contributor );

		$change_author = function ( $data, $postarr ) use ( $wpdb, $post_id ) {
			if ( (int) ( $postarr['ID'] ?? 0 ) === $post_id ) {
				$wpdb->update( $wpdb->posts, [ 'post_author' => self::$other_user ], [ 'ID' => $post_id ] );
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $change_author, 20, 2 );
		$result = Retraction::retract(
			$post_id,
			[
				'author'   => self::$contributor,
				'statuses' => [ 'pending' ],
			]
		);
		remove_filter( 'wp_insert_post_data', $change_author, 20 );

		$this->assertWPError( $result );
		$this->assertSame( 'pending', get_post_status( $post_id ) );
		$this->assertSame( self::$other_user, (int) get_post_field( 'post_author', $post_id ) );
		$this->assertSame( 0, Retraction::count_retractions( self::$contributor ) );

		// The constraints must not leak into a subsequent moderator operation in the same request.
		wp_set_current_user( self::$moderator );
		$this->assertTrue( Retraction::retract( $post_id ) );
	}
}
