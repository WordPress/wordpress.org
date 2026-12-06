<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Maintain file naming consistent with the other files in inc/.
/**
 * Photo retraction functionality.
 *
 * A retraction is the removal of a photo at the request of its contributor. It
 * is handled as a rejection using a dedicated rejection reason. Contributors
 * can retract their own submissions while they await moderation (subject to a
 * rate limit), and moderators can retract pending or published photos on a
 * contributor's behalf.
 *
 * @package WordPressdotorg\Photo_Directory
 */

namespace WordPressdotorg\Photo_Directory;

/**
 * Photo retraction functionality.
 */
class Retraction {

	/**
	 * The rejection reason used for retractions.
	 *
	 * @var string
	 */
	const REJECTION_REASON = 'user-request';

	/**
	 * Maximum number of pending submissions a user can have retracted within
	 * the retraction limit period before self-service retraction is disabled.
	 *
	 * Retractions performed by moderators on the user's behalf count towards
	 * this limit, but moderators are never prevented from performing them.
	 *
	 * @see `get_retraction_limit()` for the actual (filterable) value.
	 * @var int
	 */
	const MAX_RECENT_RETRACTIONS = 5;

	/**
	 * The length of the rolling window, in seconds, used for the retraction limit.
	 *
	 * @see `get_retraction_limit_period()` for the actual (filterable) value.
	 * @var int
	 */
	const RETRACTION_LIMIT_PERIOD = WEEK_IN_SECONDS;

	/**
	 * Post meta key for the state of the photo ('pending' or 'publish') when it was retracted.
	 *
	 * @var string
	 */
	const META_KEY_RETRACTED_FROM = 'retracted_from';

	/**
	 * Post meta key for the ID of the user who performed the retraction.
	 *
	 * @var string
	 */
	const META_KEY_RETRACTED_BY = 'retracted_by';

	/**
	 * Durable context for retrying attribution and quota writes without repeating deletion.
	 *
	 * @var string
	 */
	const META_KEY_RECORD = '_wporg_photos_retraction_record';

	/**
	 * User meta key for the log of the user's photos retracted while pending.
	 *
	 * Each retraction is stored as a separate meta entry.
	 *
	 * @var string
	 */
	const USER_META_PENDING_RETRACTIONS = 'wporg_photos_pending_retractions';

	/**
	 * Temporary reservations, separate from the completed-retraction logs.
	 *
	 * @var string
	 */
	const USER_META_RETRACTION_RESERVATIONS = 'wporg_photos_retraction_reservations';

	/**
	 * User meta key for the log of the user's photos retracted after being published.
	 *
	 * Each retraction is stored as a separate meta entry.
	 *
	 * @var string
	 */
	const USER_META_PUBLISHED_RETRACTIONS = 'wporg_photos_published_retractions';

	/**
	 * Name of the form field submitting the ID of the photo to retract.
	 *
	 * @var string
	 */
	const FORM_ACTION = 'wporg_photos_retract';

	/**
	 * Query var for the ID of the photo whose retraction is to be confirmed.
	 *
	 * @var string
	 */
	const QUERY_VAR_CONFIRM = 'retract';

	/**
	 * Query var for the result of a retraction request.
	 *
	 * @var string
	 */
	const QUERY_VAR_RESULT = 'retraction';

	/**
	 * HTML ID of the container for retraction notices on the submit page.
	 *
	 * @var string
	 */
	const NOTICE_ID = 'wporg-photos-retraction';

	/**
	 * Post statuses of photos being updated, as they were prior to the update.
	 *
	 * @var string[]
	 */
	protected static $status_before_update = [];

	/**
	 * Whether the email to the contributor about a retraction should be suppressed.
	 *
	 * @var bool
	 */
	protected static $suppress_email = false;

	/**
	 * IDs of photos whose rejection has been handled as a retraction during this request.
	 *
	 * @var bool[] Keyed by post ID.
	 */
	protected static $retracted_post_ids = [];

	/**
	 * Constraints for retractions currently being written, keyed by post ID.
	 *
	 * @var array[]
	 */
	protected static $active_retractions = [];

	/**
	 * Bookkeeping failures encountered during this request, keyed by post ID.
	 *
	 * @var \WP_Error[]
	 */
	protected static $bookkeeping_errors = [];

	/**
	 * Initializes component.
	 */
	public static function init() {
		// Register post meta.
		add_action( 'init', [ __CLASS__, 'register_meta' ] );
		add_filter( 'is_protected_meta', [ __CLASS__, 'is_protected_meta' ], 10, 2 );

		// Record retractions, regardless of how they were initiated.
		add_action( 'post_updated', [ __CLASS__, 'record_status_before_update' ], 4, 3 );
		add_action( 'wporg_photos_reject_post', [ __CLASS__, 'handle_rejection' ], 0 );

		// Handle self-service retractions on the submit page.
		add_action( 'template_redirect', [ __CLASS__, 'handle_retraction_request' ] );
		add_filter( 'wporg_photos_pre_upload_form', [ __CLASS__, 'output_retraction_notices' ], 5 );

		// Alert moderators when a contributor has reached the retraction limit.
		add_action( 'admin_notices', [ __CLASS__, 'add_notice_if_author_at_retraction_limit' ] );
		add_action( 'admin_notices', [ __CLASS__, 'bookkeeping_notice' ] );
		add_filter( 'pre_delete_post', [ __CLASS__, 'preserve_incomplete_record' ], 10, 2 );
	}

	/**
	 * Registers the post meta fields.
	 */
	public static function register_meta() {
		$post_type = Registrations::get_post_type();

		register_post_meta(
			$post_type,
			self::META_KEY_RETRACTED_FROM,
			[
				'type'              => 'string',
				'description'       => __( 'The state of the photo when it was retracted, either "pending" or "publish".', 'wporg-photos' ),
				'single'            => true,
				'sanitize_callback' => 'sanitize_key',
				'auth_callback'     => [ Rejection::class, 'current_user_can_delete_photos' ],
				'show_in_rest'      => false,
			]
		);

		register_post_meta(
			$post_type,
			self::META_KEY_RETRACTED_BY,
			[
				'type'              => 'integer',
				'description'       => __( 'The user who retracted the photo', 'wporg-photos' ),
				'single'            => true,
				'sanitize_callback' => 'absint',
				'auth_callback'     => [ Rejection::class, 'current_user_can_delete_photos' ],
				'show_in_rest'      => false,
			]
		);

		register_post_meta(
			$post_type,
			self::META_KEY_RECORD,
			[
				'type'          => 'object',
				'single'        => true,
				'show_in_rest'  => false,
				'auth_callback' => [ Rejection::class, 'current_user_can_delete_photos' ],
			]
		);
	}

	/**
	 * Checks saved attribution and quota data before reporting a complete retraction.
	 *
	 * @param int $post_id Photo ID.
	 * @return bool
	 */
	public static function is_bookkeeping_complete( $post_id ) {
		$from = self::get_retracted_from( $post_id );
		if ( ! $from || ! metadata_exists( 'post', $post_id, self::META_KEY_RETRACTED_BY ) ) {
			return false;
		}
		$record = get_post_meta( $post_id, self::META_KEY_RECORD, true );
		if ( ! $record ) {
			return true; // Retractions recorded before recovery records were introduced.
		}
		$author = (int) get_post_field( 'post_author', $post_id );
		return is_array( $record ) && ( $record['from'] ?? '' ) === $from
			&& isset( $record['by'], $record['author'] )
			&& (int) get_post_meta( $post_id, self::META_KEY_RETRACTED_BY, true ) === (int) $record['by']
			&& $author === (int) $record['author']
			&& ( ! $author || in_array( (int) $post_id, array_column( self::get_retractions( $author, $from ), 'post_id' ), true ) );
	}

	/**
	 * Retains the recovery context while bookkeeping is incomplete.
	 *
	 * @param bool|null $delete Whether deletion is already short-circuited.
	 * @param WP_Post   $post Post being deleted.
	 * @return bool|null
	 */
	public static function preserve_incomplete_record( $delete, $post ) {
		return get_post_meta( $post->ID, self::META_KEY_RECORD, true ) && ! self::is_bookkeeping_complete( $post->ID ) ? false : $delete;
	}

	/** Shows incomplete bookkeeping on the moderator's edit screen. */
	public static function bookkeeping_notice() {
		global $post;
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || ! $post || ! Rejection::current_user_can_delete_photos()
			|| ! Rejection::is_post_rejected( $post ) || self::REJECTION_REASON !== Rejection::get_rejection_reason( $post )
			|| self::is_bookkeeping_complete( $post->ID )
		) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Retraction bookkeeping is incomplete. Use wp photos repair-retraction with this photo ID to retry saved bookkeeping. If no recovery record exists, manual review is required.', 'wporg-photos' ) . '</p></div>';
	}

	/**
	 * Hides meta keys from the custom field dropdown.
	 *
	 * @param bool   $is_protected If the meta key is protected.
	 * @param string $meta_key     The meta key.
	 * @return bool True if meta key is protected, else false.
	 */
	public static function is_protected_meta( $is_protected, $meta_key ) {
		return in_array( $meta_key, [ self::META_KEY_RETRACTED_FROM, self::META_KEY_RETRACTED_BY, self::META_KEY_RECORD ], true ) ? true : $is_protected;
	}

	/**
	 * Returns the maximum number of pending submissions a user can have
	 * retracted within the retraction limit period.
	 *
	 * @param int $user_id The user ID.
	 * @return int
	 */
	public static function get_retraction_limit( $user_id ) {
		return (int) apply_filters( 'wporg_photos_max_recent_retractions', self::MAX_RECENT_RETRACTIONS, $user_id );
	}

	/**
	 * Returns the length of the rolling window, in seconds, used for the retraction limit.
	 *
	 * @return int
	 */
	public static function get_retraction_limit_period() {
		return (int) apply_filters( 'wporg_photos_retraction_limit_period', self::RETRACTION_LIMIT_PERIOD );
	}

	/**
	 * Returns the log of a user's retractions.
	 *
	 * @param int    $user_id The user ID.
	 * @param string $type    Optional. The state of the photos when retracted. Either
	 *                        'pending' or 'publish'. Default 'pending'.
	 * @return array[] Array of retractions, each an associative array with the
	 *                 keys 'post_id' and 'time' (a Unix timestamp).
	 */
	public static function get_retractions( $user_id, $type = 'pending' ) {
		if ( ! $user_id ) {
			return [];
		}

		$meta_key    = ( 'publish' === $type ) ? self::USER_META_PUBLISHED_RETRACTIONS : self::USER_META_PENDING_RETRACTIONS;
		$retractions = array_filter( get_user_meta( $user_id, $meta_key, false ), 'is_array' );

		// Concurrent retractions of the same photo could each have logged it.
		return array_values( array_column( $retractions, null, 'post_id' ) );
	}

	/**
	 * Returns the lifetime count of a user's retractions.
	 *
	 * @param int    $user_id The user ID.
	 * @param string $type    Optional. The state of the photos when retracted. Either
	 *                        'pending' or 'publish'. Default 'pending'.
	 * @return int
	 */
	public static function count_retractions( $user_id, $type = 'pending' ) {
		return count( self::get_retractions( $user_id, $type ) );
	}

	/**
	 * Returns the timestamps of a user's completed or reserved pending retractions within
	 * the retraction limit period, oldest first.
	 *
	 * @param int $user_id The user ID.
	 * @return int[]
	 */
	protected static function get_recent_retraction_times( $user_id ) {
		if ( ! $user_id ) {
			return [];
		}

		$since        = time() - self::get_retraction_limit_period();
		$reservations = [];
		foreach ( get_user_meta( $user_id, self::USER_META_RETRACTION_RESERVATIONS, false ) as $reservation ) {
			if ( ! is_array( $reservation ) || ! $reservation ) {
				continue;
			}
			$reservation_time = self::get_reservation_time( $reservation );
			if ( $reservation_time <= $since ) {
				delete_user_meta( $user_id, self::USER_META_RETRACTION_RESERVATIONS, $reservation );
			} else {
				$reservation['time'] = $reservation_time;
				$reservations[]      = $reservation;
			}
		}
		// A completed retraction replaces its reservation for counting, even before it is released.
		$retractions = array_column( array_merge( $reservations, self::get_retractions( $user_id, 'pending' ) ), null, 'post_id' );

		$times = array_map(
			function ( $retraction ) {
				return (int) ( $retraction['time'] ?? 0 );
			},
			$retractions
		);

		$times = array_values(
			array_filter(
				$times,
				function ( $time ) use ( $since ) {
					return $time > $since;
				},
			)
		);
		sort( $times );

		return $times;
	}

	/**
	 * Returns the number of completed or reserved pending retractions within the limit period.
	 *
	 * @param int $user_id The user ID.
	 * @return int
	 */
	public static function count_recent_retractions( $user_id ) {
		return count( self::get_recent_retraction_times( $user_id ) );
	}

	/**
	 * Determines if a user has reached the retraction limit.
	 *
	 * @param int $user_id The user ID.
	 * @return bool True if the user can no longer retract their own submissions, else false.
	 */
	public static function has_reached_retraction_limit( $user_id ) {
		if ( ! $user_id ) {
			return false;
		}

		return self::count_recent_retractions( $user_id ) >= self::get_retraction_limit( $user_id );
	}

	/**
	 * Returns when a user at the retraction limit will be able to retract again.
	 *
	 * @param int $user_id The user ID.
	 * @return int Unix timestamp, or 0 if the user is not at the retraction limit
	 *             or the limit leaves them unable to ever retract.
	 */
	public static function get_next_retraction_time( $user_id ) {
		$times = self::get_recent_retraction_times( $user_id );
		$limit = self::get_retraction_limit( $user_id );

		if ( $limit <= 0 || count( $times ) < $limit ) {
			return 0;
		}

		// Enough of the recent retractions must age out to drop below the limit.
		return $times[ count( $times ) - $limit ] + self::get_retraction_limit_period();
	}

	/**
	 * Reserves a place within a user's retraction limit for the retraction of one of their pending photos.
	 *
	 * Reservations are separate from completed retractions and expire after the
	 * retraction limit period. Completed retractions and earlier reservations
	 * take precedence, so concurrent requests cannot together exceed the limit.
	 *
	 * @param int $post_id The ID of the photo to be retracted.
	 * @param int $user_id The user ID.
	 * @return int|\WP_Error ID of the reservation, else an error whose code is
	 *                       suitable for use as a retraction result: 'limit_reached'
	 *                       if the user is at the retraction limit, or 'in_progress'
	 *                       if the photo has already been reserved for retraction.
	 */
	protected static function reserve_retraction( $post_id, $user_id ) {
		global $wpdb;

		$limit_reached = new \WP_Error( 'limit_reached' );

		$limit = self::get_retraction_limit( $user_id );
		if ( $limit <= 0 ) {
			return $limit_reached;
		}

		$meta_id = add_user_meta(
			$user_id,
			self::USER_META_RETRACTION_RESERVATIONS,
			[
				'post_id' => $post_id,
				'time'    => time(),
			]
		);
		if ( ! $meta_id ) {
			return $limit_reached;
		}

		// Query directly, bypassing the cache, for the meta IDs that determine the order of the entries.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT umeta_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key IN (%s, %s) ORDER BY umeta_id",
				$user_id,
				self::USER_META_PENDING_RETRACTIONS,
				self::USER_META_RETRACTION_RESERVATIONS
			)
		);

		if ( $wpdb->last_error ) {
			self::release_retraction( $meta_id );
			return $limit_reached;
		}

		$since        = time() - self::get_retraction_limit_period();
		$post_ids     = [];
		$reservations = [];
		$position     = null;
		foreach ( $rows as $row ) {
			$retraction = maybe_unserialize( $row->meta_value );
			if ( is_array( $retraction ) && self::USER_META_RETRACTION_RESERVATIONS === $row->meta_key ) {
				$retraction['time'] = self::get_reservation_time( $retraction );
			}
			if ( ! is_array( $retraction ) || (int) ( $retraction['time'] ?? 0 ) <= $since ) {
				if ( self::USER_META_RETRACTION_RESERVATIONS === $row->meta_key ) {
					self::release_retraction( $row->umeta_id );
				}
				continue;
			}
			if ( self::USER_META_PENDING_RETRACTIONS === $row->meta_key ) {
				// Include completed entries even when their meta IDs follow our reservation.
				$post_ids[ $retraction['post_id'] ?? 0 ] = true;
			} else {
				$reservations[ $row->umeta_id ] = $retraction;
			}
		}

		foreach ( $reservations as $reservation_id => $retraction ) {
			$is_reservation = (int) $reservation_id === (int) $meta_id;
			if ( isset( $post_ids[ $retraction['post_id'] ?? 0 ] ) ) {
				if ( $is_reservation ) {
					self::release_retraction( $meta_id );
					return new \WP_Error( 'in_progress' );
				}
				continue;
			}
			$post_ids[ $retraction['post_id'] ?? 0 ] = true;
			if ( $is_reservation ) {
				$position = count( $post_ids ) - 1;
				break;
			}
		}

		if ( null === $position || $position >= $limit ) {
			delete_metadata_by_mid( 'user', $meta_id );
			return $limit_reached;
		}

		return $meta_id;
	}

	/**
	 * Uses the committed transition time while a completion log is awaiting repair.
	 *
	 * @param array $reservation Reserved photo and request time.
	 * @return int
	 */
	protected static function get_reservation_time( $reservation ) {
		$post_id = (int) ( $reservation['post_id'] ?? 0 );
		$record  = get_post_meta( $post_id, self::META_KEY_RECORD, true );
		if ( is_array( $record ) && 'pending' === ( $record['from'] ?? '' )
			&& self::REJECTION_REASON === Rejection::get_rejection_reason( $post_id )
			&& in_array( get_post_status( $post_id ), [ Rejection::get_post_status(), 'trash' ], true )
		) {
			return (int) ( $record['time'] ?? 0 );
		}
		return (int) ( $reservation['time'] ?? 0 );
	}

	/**
	 * Releases a reservation after a completed or failed retraction attempt.
	 *
	 * @param int $reservation_id ID of the reservation.
	 * @param int $post_id Optional photo ID; retain its slot if completed bookkeeping is missing.
	 */
	protected static function release_retraction( $reservation_id, $post_id = 0 ) {
		if ( $post_id && self::REJECTION_REASON === Rejection::get_rejection_reason( $post_id )
			&& in_array( get_post_status( $post_id ), [ Rejection::get_post_status(), 'trash' ], true )
			&& ! in_array( (int) $post_id, array_column( self::get_retractions( (int) get_post_field( 'post_author', $post_id ) ), 'post_id' ), true )
		) {
			return;
		}
		delete_metadata_by_mid( 'user', $reservation_id );
	}

	/**
	 * Determines if a photo is in a state that permits it to be retracted.
	 *
	 * @param int|WP_Post $post The post or post ID.
	 * @return bool
	 */
	public static function is_retractable( $post ) {
		$post = get_post( $post );

		if ( ! $post || Registrations::get_post_type() !== $post->post_type ) {
			return false;
		}

		$statuses   = Photo::get_pending_post_statuses();
		$statuses[] = 'publish';

		return in_array( $post->post_status, $statuses, true );
	}

	/**
	 * Determines if a user can retract one of their own photos.
	 *
	 * @param int|WP_Post $post    The post or post ID.
	 * @param int         $user_id Optional. The user ID. Default current user.
	 * @return true|\WP_Error True if the user can retract the photo, else an error
	 *                        whose code is suitable for use as a retraction result.
	 */
	public static function can_user_retract( $post, $user_id = 0 ) {
		$user_id = $user_id ?: get_current_user_id();
		$post    = get_post( $post );

		if (
			! $user_id
			|| ! $post
			|| Registrations::get_post_type() !== $post->post_type
			|| (int) $post->post_author !== (int) $user_id
		) {
			return new \WP_Error( 'invalid', __( 'That submission could not be found.', 'wporg-photos' ) );
		}

		// Flagged photos also count as pending, but are under review by admins
		// and must not be removable by their contributor.
		if ( 'pending' !== $post->post_status ) {
			return new \WP_Error( 'not_pending', __( 'That submission can no longer be retracted.', 'wporg-photos' ) );
		}

		if ( self::has_reached_retraction_limit( $user_id ) ) {
			return new \WP_Error( 'limit_reached', self::get_limit_reached_message( $user_id ) );
		}

		return true;
	}

	/**
	 * Determines if the current user can retract photos on behalf of a contributor.
	 *
	 * Retractions on a contributor's behalf must be attributable to a moderator
	 * other than the contributor, else they would be recorded as unattributed or
	 * as self-retractions.
	 *
	 * @param int $contributor_id The ID of the contributor whose photos are to be retracted.
	 * @return true|\WP_Error True if the current user can retract the photos, else an error.
	 */
	public static function can_current_user_retract_for( $contributor_id ) {
		$user_id = get_current_user_id();

		if ( ! $user_id ) {
			return new \WP_Error( 'no_user', __( 'Retractions on behalf of a contributor must be performed by a moderator.', 'wporg-photos' ) );
		}

		if ( (int) $contributor_id === $user_id ) {
			return new \WP_Error( 'is_contributor', __( 'The moderator cannot be the contributor whose photos are being retracted.', 'wporg-photos' ) );
		}

		if ( ! Rejection::current_user_can_delete_photos() ) {
			return new \WP_Error( 'not_moderator', __( 'Only moderators can retract photos on behalf of a contributor.', 'wporg-photos' ) );
		}

		return true;
	}

	/**
	 * Revalidates an active retraction against the database state immediately before writing.
	 *
	 * @param object $post Current photo ID, status, author, and type from the database.
	 * @return bool Whether the update may proceed as a retraction.
	 */
	public static function validate_active_retraction( $post ) {
		$args = self::$active_retractions[ $post->ID ] ?? null;
		if ( null === $args ) {
			return true;
		}

		$statuses = array_merge( Photo::get_pending_post_statuses(), [ 'publish' ] );
		return Registrations::get_post_type() === $post->post_type
			&& in_array( $post->post_status, $statuses, true )
			&& ( ! $args['author'] || (int) $post->post_author === (int) $args['author'] )
			&& ( ! $args['statuses'] || in_array( $post->post_status, (array) $args['statuses'], true ) );
	}

	/**
	 * Retracts a photo.
	 *
	 * Does not check whether the current user is permitted to do so.
	 *
	 * @param int|WP_Post $post The post or post ID.
	 * @param array       $args {
	 *     Optional. Retraction arguments.
	 *
	 *     @type string $note       Note to include in the email to the contributor. Default ''.
	 *     @type bool     $send_email Whether to email the contributor. The email is
	 *                                never sent for retractions by the contributor
	 *                                themselves. Default true.
	 *     @type int      $author     ID of the user the photo must have been submitted
	 *                                by. Default 0, for any user.
	 *     @type string[] $statuses   Post statuses the photo must currently have. Default
	 *                                empty, for any retractable status.
	 * }
	 * @return true|\WP_Error True on success, else an error.
	 */
	public static function retract( $post, $args = [] ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			[
				'note'       => '',
				'send_email' => true,
				'author'     => 0,
				'statuses'   => [],
			]
		);

		// Check the photo's current state rather than that of a previously obtained, possibly stale, copy.
		$post_id = ( $post instanceof \WP_Post ) ? $post->ID : (int) $post;
		clean_post_cache( $post_id );
		$post = get_post( $post_id );

		if (
			! self::is_retractable( $post )
			|| ( $args['author'] && (int) $post->post_author !== (int) $args['author'] )
			|| ( $args['statuses'] && ! in_array( $post->post_status, (array) $args['statuses'], true ) )
		) {
			return new \WP_Error( 'not_retractable', __( 'This photo cannot be retracted.', 'wporg-photos' ) );
		}

		// Null values denote meta that didn't exist.
		$prior_meta = [];
		foreach ( [ 'rejected_reason', 'moderator_note_to_user' ] as $meta_key ) {
			$prior_meta[ $meta_key ] = metadata_exists( 'post', $post->ID, $meta_key ) ? get_post_meta( $post->ID, $meta_key, true ) : null;
		}

		// The rejection handlers rely on the reason to treat the rejection as a retraction.
		$written_meta = [];
		$reason_saved = update_post_meta( $post->ID, 'rejected_reason', self::REJECTION_REASON );
		if (
			! $reason_saved
			&& self::REJECTION_REASON !== get_post_meta( $post->ID, 'rejected_reason', true )
		) {
			return new \WP_Error( 'retraction_failed', __( 'The photo could not be retracted.', 'wporg-photos' ) );
		}
		if ( $reason_saved ) {
			$written_meta['rejected_reason'] = self::REJECTION_REASON;
		}

		if ( $args['note'] && update_post_meta( $post->ID, 'moderator_note_to_user', wp_slash( $args['note'] ) ) ) {
			$written_meta['moderator_note_to_user'] = $args['note'];
		}

		self::$suppress_email = ! $args['send_email'];
		unset( self::$retracted_post_ids[ $post->ID ], self::$bookkeeping_errors[ $post->ID ] );

		self::$active_retractions[ $post->ID ] = $args;
		try {
			$result = wp_update_post(
				[
					'ID'          => $post->ID,
					'post_status' => Rejection::get_post_status(),
					// Preserve the submission date, which would otherwise be reset for pending posts.
					'edit_date'   => true,
				],
				true
			);
		} finally {
			unset( self::$active_retractions[ $post->ID ] );
			self::$suppress_email = false;
		}

		// The photo may have been rejected without the transition being handled as a retraction,
		// e.g. if it was concurrently rejected for another reason.
		if ( ! is_wp_error( $result ) && empty( self::$retracted_post_ids[ $post->ID ] ) ) {
			$result = new \WP_Error( 'retraction_failed', __( 'The photo could not be retracted.', 'wporg-photos' ) );
		}

		if ( is_wp_error( $result ) ) {
			// Compare at the write, not through the cache: another request may have replaced or deleted our values.
			// Identical values may have been adopted by a competing retraction. Join the post in
			// the rollback statement so a committed rejection protects its metadata, even
			// before attribution hooks finish. This does not serialize still-pending attempts.
			// Binary comparison preserves even case-only edits. Direct updates cannot recreate a deleted row.
			foreach ( $written_meta as $meta_key => $written_value ) {
				$meta_value = $prior_meta[ $meta_key ];
				if ( null === $meta_value ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional rollback; metadata cache is cleared below.
					$wpdb->query( $wpdb->prepare( "DELETE pm FROM {$wpdb->postmeta} AS pm INNER JOIN {$wpdb->posts} AS p ON p.ID = pm.post_id WHERE pm.post_id = %d AND p.post_status NOT IN (%s, %s) AND pm.meta_key = %s AND BINARY pm.meta_value = %s", $post->ID, Rejection::get_post_status(), 'trash', $meta_key, maybe_serialize( $written_value ) ) );
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional rollback; metadata cache is cleared below.
					$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} AS pm INNER JOIN {$wpdb->posts} AS p ON p.ID = pm.post_id SET pm.meta_value = %s WHERE pm.post_id = %d AND p.post_status NOT IN (%s, %s) AND pm.meta_key = %s AND BINARY pm.meta_value = %s", maybe_serialize( $meta_value ), $post->ID, Rejection::get_post_status(), 'trash', $meta_key, maybe_serialize( $written_value ) ) );
				}
			}
			wp_cache_delete( $post->ID, 'post_meta' );
			return $result;
		}

		return self::$bookkeeping_errors[ $post->ID ] ?? true;
	}

	/**
	 * Records the post status of a photo prior to its update.
	 *
	 * @param int     $post_id     Post ID.
	 * @param WP_Post $post_after  Post object following the update.
	 * @param WP_Post $post_before Post object before the update.
	 */
	public static function record_status_before_update( $post_id, $post_after, $post_before ) {
		if ( Registrations::get_post_type() === $post_before->post_type ) {
			self::$status_before_update[ $post_id ] = Rejection::get_status_before_update( $post_before );
		}
	}

	/**
	 * Records a rejection as a retraction if it was done for the retraction reason.
	 *
	 * @param WP_Post $post Post object.
	 */
	public static function handle_rejection( $post ) {
		if ( self::REJECTION_REASON !== Rejection::get_rejection_reason( $post ) ) {
			return;
		}

		// Record the transition before any slow or destructive cleanup callbacks run.
		self::$retracted_post_ids[ $post->ID ] = true;

		$record = [
			'from'   => ( 'publish' === ( self::$status_before_update[ $post->ID ] ?? '' ) ) ? 'publish' : 'pending',
			'by'     => get_current_user_id(),
			'author' => (int) $post->post_author,
			'time'   => time(),
		];
		update_post_meta( $post->ID, self::META_KEY_RECORD, $record );
		if ( get_post_meta( $post->ID, self::META_KEY_RECORD, true ) !== $record ) {
			self::$bookkeeping_errors[ $post->ID ] = new \WP_Error(
				'bookkeeping_incomplete',
				__( 'The photo was withdrawn, but its recovery record could not be saved. Media deletion was not started; manual review is required.', 'wporg-photos' ),
				[ 'recovery_missing' => true ]
			);
			return;
		}

		$result = self::repair_bookkeeping( $post->ID );
		if ( is_wp_error( $result ) ) {
			self::$bookkeeping_errors[ $post->ID ] = $result;
		}
	}

	/**
	 * Whether a new retraction has enough durable context to permit media deletion.
	 *
	 * @param int $post_id Photo ID.
	 * @return bool
	 */
	public static function has_recovery_context( $post_id ) {
		return empty( self::$bookkeeping_errors[ $post_id ] ) || empty( self::$bookkeeping_errors[ $post_id ]->get_error_data()['recovery_missing'] );
	}

	/**
	 * Repairs bookkeeping only; does not repeat the transition, delete media, or send email.
	 *
	 * Callers must authorize the moderator performing the repair.
	 *
	 * @param int $post_id Photo ID.
	 * @return true|\WP_Error
	 */
	public static function repair_bookkeeping( $post_id ) {
		$post   = get_post( $post_id );
		$record = get_post_meta( $post_id, self::META_KEY_RECORD, true );
		if ( ! $post || Registrations::get_post_type() !== $post->post_type
			|| ! ( Rejection::is_post_rejected( $post ) || ( 'trash' === $post->post_status && Rejection::get_post_status() === get_post_meta( $post_id, '_wp_trash_meta_status', true ) ) )
			|| self::REJECTION_REASON !== Rejection::get_rejection_reason( $post )
			|| ! is_array( $record ) || ! in_array( $record['from'] ?? '', [ 'pending', 'publish' ], true )
			|| empty( $record['time'] ) || ! isset( $record['by'], $record['author'] )
			|| (int) $record['author'] !== (int) $post->post_author
		) {
			return new \WP_Error( 'invalid_record', __( 'No valid retraction recovery record is available. Manual review is required.', 'wporg-photos' ) );
		}

		update_post_meta( $post_id, self::META_KEY_RETRACTED_FROM, $record['from'] );
		update_post_meta( $post_id, self::META_KEY_RETRACTED_BY, $record['by'] );
		$attributed = get_post_meta( $post_id, self::META_KEY_RETRACTED_FROM, true ) === $record['from']
			&& metadata_exists( 'post', $post_id, self::META_KEY_RETRACTED_BY )
			&& (int) get_post_meta( $post_id, self::META_KEY_RETRACTED_BY, true ) === (int) $record['by'];
		// Attempt quota logging even if an attribution write failed.
		$logged = self::log_retraction( $post, $record['from'], $record['time'] );
		if ( ! $attributed || ! $logged ) {
			return new \WP_Error(
				'bookkeeping_incomplete',
				__( 'The photo was withdrawn, but retraction bookkeeping is incomplete. Retry with wp photos repair-retraction <photo-id> --url=<site-url> --user=<moderator>.', 'wporg-photos' )
			);
		}

		if ( 'pending' === $record['from'] ) {
			delete_post_meta( $post_id, Registrations::get_meta_key( 'file_hash' ) );
		}
		unset( self::$bookkeeping_errors[ $post_id ] );
		return true;
	}

	/**
	 * Adds a retraction to the contributor's log using its original transition time.
	 *
	 * @param WP_Post $post Post object.
	 * @param string  $type State when retracted, either 'pending' or 'publish'.
	 * @param int     $time Transition timestamp.
	 * @return bool Whether the completed entry exists.
	 */
	protected static function log_retraction( $post, $type, $time ) {
		$user_id = (int) $post->post_author;
		if ( ! $user_id ) {
			return true;
		}

		if ( in_array( $post->ID, array_column( self::get_retractions( $user_id, $type ), 'post_id' ), true ) ) {
			return true;
		}

		// Separate entries prevent concurrent retractions of different photos overwriting each other.
		$meta_key = ( 'publish' === $type ) ? self::USER_META_PUBLISHED_RETRACTIONS : self::USER_META_PENDING_RETRACTIONS;
		return (bool) add_user_meta(
			$user_id,
			$meta_key,
			[
				'post_id' => $post->ID,
				'time'    => $time,
			]
		);
	}

	/**
	 * Returns the state of a photo when it was retracted.
	 *
	 * Retains this information after a rejected photo is moved to Trash, including
	 * when retrying a retraction email that could not previously be sent.
	 *
	 * @param int|WP_Post $post The post or post ID.
	 * @return string Either 'pending' or 'publish', or an empty string if the photo was not retracted.
	 */
	public static function get_retracted_from( $post ) {
		$post = get_post( $post );

		if ( ! $post || ( ! Rejection::is_post_rejected( $post ) && ! (
			'trash' === $post->post_status
			&& Rejection::get_post_status() === get_post_meta( $post->ID, '_wp_trash_meta_status', true )
		) ) ) {
			return '';
		}

		$retracted_from = get_post_meta( $post->ID, self::META_KEY_RETRACTED_FROM, true );

		return in_array( $retracted_from, [ 'pending', 'publish' ], true ) ? $retracted_from : '';
	}

	/**
	 * Returns a label for the state of a photo when it was retracted.
	 *
	 * @param string $retracted_from Either 'pending' or 'publish'.
	 * @return string
	 */
	public static function get_retracted_from_label( $retracted_from ) {
		return ( 'publish' === $retracted_from )
			? __( 'Published', 'wporg-photos' )
			: __( 'Awaiting moderation', 'wporg-photos' );
	}

	/**
	 * Determines if a photo was retracted by its contributor.
	 *
	 * @param int|WP_Post $post The post or post ID.
	 * @return bool
	 */
	public static function is_self_retraction( $post ) {
		$post = get_post( $post );

		if ( ! $post || ! self::get_retracted_from( $post ) ) {
			return false;
		}

		return (int) get_post_meta( $post->ID, self::META_KEY_RETRACTED_BY, true ) === (int) $post->post_author;
	}

	/**
	 * Returns the message explaining that a user has reached the retraction limit.
	 *
	 * @param int $user_id The user ID.
	 * @return string
	 */
	public static function get_limit_reached_message( $user_id ) {
		$next_time = self::get_next_retraction_time( $user_id );

		if ( ! $next_time ) {
			return __( 'You are currently unable to retract submissions. Please contact the moderators if you need a submission removed.', 'wporg-photos' );
		}

		return sprintf(
			/* translators: 1: Maximum number of retractions, 2: Number of days, 3: Date and time when retractions are next possible. */
			__( 'You have reached the limit of %1$d retracted submissions within %2$d days. You will be able to retract submissions again after %3$s. Until then, please contact the moderators if you need a submission removed.', 'wporg-photos' ),
			self::get_retraction_limit( $user_id ),
			(int) round( self::get_retraction_limit_period() / DAY_IN_SECONDS ),
			wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next_time )
		);
	}

	/**
	 * Returns the URL for the photo submission page.
	 *
	 * @return string
	 */
	protected static function get_submit_page_url() {
		$page = get_page_by_path( Uploads::SUBMIT_PAGE_SLUG );

		return $page ? get_permalink( $page ) : home_url( '/' . Uploads::SUBMIT_PAGE_SLUG . '/' );
	}

	/**
	 * Returns markup for contacting the moderators.
	 *
	 * @return string
	 */
	protected static function get_contact_moderators_markup() {
		return sprintf(
			/* translators: 1: Email address for the moderators, 2: Link to the #photos channel in Making WordPress Slack. */
			__( 'by email at %1$s or in the %2$s channel on Making WordPress Slack', 'wporg-photos' ),
			sprintf( '<a href="mailto:%1$s">%1$s</a>', esc_attr( Moderation::WPORG_PHOTO_DIRECTORY_ADMIN_EMAIL ) ),
			'<a href="https://make.wordpress.org/chat/">#photos</a>'
		);
	}

	/**
	 * Returns markup for a front-end notice.
	 *
	 * @param string $message Notice message. Can contain markup.
	 * @param string $type    Notice type, one of 'tip', 'info', 'alert', or 'warning'.
	 * @return string
	 */
	protected static function get_notice_markup( $message, $type ) {
		return do_blocks(
			sprintf(
				'<!-- wp:wporg/notice {"type":"%1$s"} -->
				<div class="wp-block-wporg-notice is-%1$s-notice">
					<div class="wp-block-wporg-notice__icon"></div>
					<div class="wp-block-wporg-notice__content">%2$s</div>
				</div>
				<!-- /wp:wporg/notice -->',
				esc_attr( $type ),
				$message
			)
		);
	}

	/**
	 * Returns the content for the retraction cell of a row in the table of a
	 * user's pending submissions.
	 *
	 * @param WP_Post $post    The photo post.
	 * @param int     $user_id The user ID.
	 * @return string
	 */
	public static function get_retract_link( $post, $user_id ) {
		if ( true !== self::can_user_retract( $post, $user_id ) ) {
			return '&mdash;<span class="screen-reader-text">' . esc_html__( 'Not available', 'wporg-photos' ) . '</span>';
		}

		$filename = get_post_meta( $post->ID, Registrations::get_meta_key( 'original_filename' ), true ) ?: __( '(unknown)', 'wporg-photos' );

		return sprintf(
			'<a href="%1$s">%2$s</a>',
			esc_url( add_query_arg( self::QUERY_VAR_CONFIRM, $post->ID, self::get_submit_page_url() ) . '#' . self::NOTICE_ID ),
			sprintf(
				/* translators: %s: Original filename of the photo. */
				esc_html__( 'Retract %s', 'wporg-photos' ),
				'<span class="screen-reader-text">' . esc_html( $filename ) . '</span>'
			)
		);
	}

	/**
	 * Returns guidance on retractions for display with a user's pending submissions.
	 *
	 * @param int $user_id The user ID.
	 * @return string
	 */
	public static function get_pending_submissions_guidance( $user_id ) {
		$output = '<p class="photo-retraction-guidance">' . sprintf(
			/* translators: %s: Ways to contact the moderators. */
			__( 'Submitted a photo by mistake? You can retract a submission while it awaits moderation. To change the description of a submission instead, please contact the moderators %s.', 'wporg-photos' ),
			self::get_contact_moderators_markup()
		) . "</p>\n";

		if ( self::has_reached_retraction_limit( $user_id ) ) {
			$output .= '<p class="photo-retraction-limit">' . esc_html( self::get_limit_reached_message( $user_id ) ) . "</p>\n";
		}

		return $output;
	}

	/**
	 * Handles the submission of a retraction confirmation from the submit page.
	 */
	public static function handle_retraction_request() {
		if ( empty( $_POST[ self::FORM_ACTION ] ) || ! is_page( Uploads::SUBMIT_PAGE_SLUG ) ) {
			return;
		}

		$post_id = absint( $_POST[ self::FORM_ACTION ] );
		$result  = 'invalid';

		if (
			is_user_logged_in()
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ?? '' ) ), self::FORM_ACTION . '-' . $post_id )
		) {
			$can_retract = self::can_user_retract( $post_id );

			$reservation = is_wp_error( $can_retract ) ? $can_retract : self::reserve_retraction( $post_id, get_current_user_id() );

			if ( is_wp_error( $reservation ) ) {
				$result = $reservation->get_error_code();
			} else {
				// Reassert the requirements for self-service retraction in case the photo has since changed.
				$retracted = self::retract(
					$post_id,
					[
						'author'   => get_current_user_id(),
						'statuses' => [ 'pending' ],
					]
				);

				// Successful retractions have already been added to the completed log.
				self::release_retraction( $reservation, $post_id );
				if ( is_wp_error( $retracted ) ) {
					$result = 'bookkeeping_incomplete' === $retracted->get_error_code() ? 'bookkeeping_incomplete' : 'failed';
				} else {
					$result = Media_Cleanup::is_complete( $post_id ) ? 'retracted' : 'cleanup_pending';
				}
			}
		}

		wp_safe_redirect( add_query_arg( self::QUERY_VAR_RESULT, $result, self::get_submit_page_url() ) . '#' . self::NOTICE_ID );
		exit;
	}

	/**
	 * Outputs the result of a retraction request, or the confirmation form for one.
	 *
	 * @param string $content Content preceding the upload form.
	 * @return string
	 */
	public static function output_retraction_notices( $content ) {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return $content;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display of the result of a nonce-protected retraction.
		$result = isset( $_GET[ self::QUERY_VAR_RESULT ] ) ? sanitize_key( wp_unslash( $_GET[ self::QUERY_VAR_RESULT ] ) ) : '';

		if ( $result ) {
			switch ( $result ) {
				case 'retracted':
					$type    = 'tip';
					$message = esc_html__( 'Your submission has been retracted and the photo has been deleted.', 'wporg-photos' );
					break;
				case 'bookkeeping_incomplete':
					$type    = 'warning';
					$message = esc_html__( 'Your submission was withdrawn, but its retraction records could not be completed. Please contact the moderators for assistance.', 'wporg-photos' );
					break;
				case 'cleanup_pending':
					$type    = 'warning';
					$message = esc_html__( 'Your submission has been withdrawn from moderation, but deletion of its image files is not yet complete. Please contact the moderators if you need assistance.', 'wporg-photos' );
					break;
				case 'limit_reached':
					if ( self::has_reached_retraction_limit( $user_id ) ) {
						$type    = 'alert';
						$message = esc_html( self::get_limit_reached_message( $user_id ) );
					} else {
						$type    = 'info';
						$message = esc_html__( 'Your submission was not retracted because you had reached the limit of retracted submissions, but you are now able to retract submissions again. Please try again.', 'wporg-photos' );
					}
					break;
				case 'in_progress':
					$type    = 'info';
					$message = esc_html__( 'That submission is already being retracted. Please check your pending submissions to confirm it has been removed.', 'wporg-photos' );
					break;
				default:
					$type    = 'alert';
					$message = sprintf(
						/* translators: %s: Ways to contact the moderators. */
						__( 'That submission could not be retracted. If you need it removed, please contact the moderators %s.', 'wporg-photos' ),
						self::get_contact_moderators_markup()
					);
			}

			return $content . '<div id="' . esc_attr( self::NOTICE_ID ) . '">' . self::get_notice_markup( '<p>' . $message . '</p>', $type ) . "</div>\n";
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Shows the confirmation form; the retraction itself is a nonce-protected POST.
		$post_id = isset( $_GET[ self::QUERY_VAR_CONFIRM ] ) ? absint( wp_unslash( $_GET[ self::QUERY_VAR_CONFIRM ] ) ) : 0;

		if ( ! $post_id ) {
			return $content;
		}

		$can_retract = self::can_user_retract( $post_id, $user_id );
		if ( is_wp_error( $can_retract ) ) {
			return $content . '<div id="' . esc_attr( self::NOTICE_ID ) . '">' . self::get_notice_markup( '<p>' . esc_html( $can_retract->get_error_message() ) . '</p>', 'alert' ) . "</div>\n";
		}

		$post = get_post( $post_id );

		$message  = '<p><strong>' . esc_html__( 'Retract this submission?', 'wporg-photos' ) . "</strong></p>\n";
		$message .= '<ul>';
		$message .= '<li>' . sprintf(
			/* translators: %s: Original filename of the photo. */
			esc_html__( 'File: %s', 'wporg-photos' ),
			'<strong>' . esc_html( get_post_meta( $post->ID, Registrations::get_meta_key( 'original_filename' ), true ) ?: __( '(unknown)', 'wporg-photos' ) ) . '</strong>'
		) . '</li>';
		$message .= '<li>' . sprintf(
			/* translators: %s: Date the photo was submitted. */
			esc_html__( 'Submitted: %s', 'wporg-photos' ),
			esc_html( get_the_date( 'Y-m-d', $post ) )
		) . '</li>';
		$message .= '<li>' . sprintf(
			/* translators: %s: Caption of the photo. */
			esc_html__( 'Caption: %s', 'wporg-photos' ),
			esc_html( get_the_content( null, false, $post ) ?: __( '(none provided)', 'wporg-photos' ) )
		) . '</li>';
		$message .= "</ul>\n";
		$message .= '<p>' . esc_html__( 'Your submission will be withdrawn from moderation and the photo will be permanently deleted from our servers. This cannot be undone.', 'wporg-photos' ) . "</p>\n";
		$message .= '<p>' . esc_html__( 'Retracting the photo will not prevent you from submitting it again in the future.', 'wporg-photos' ) . "</p>\n";
		$message .= '<p>' . sprintf(
			/* translators: %s: Ways to contact the moderators. */
			__( 'If you only want to change the description of the photo, do not retract it. Instead, contact the moderators %s.', 'wporg-photos' ),
			self::get_contact_moderators_markup()
		) . "</p>\n";
		$message .= sprintf(
			'<form method="post" action="%1$s">%2$s<input type="hidden" name="%3$s" value="%4$d" />'
			. '<button type="submit" class="wp-block-button__link wp-element-button">%5$s</button> <a href="%1$s">%6$s</a></form>' . "\n",
			esc_url( self::get_submit_page_url() ),
			wp_nonce_field( self::FORM_ACTION . '-' . $post->ID, '_wpnonce', false, false ),
			esc_attr( self::FORM_ACTION ),
			$post->ID,
			esc_html__( 'Retract and delete photo', 'wporg-photos' ),
			esc_html__( 'Cancel', 'wporg-photos' )
		);

		return $content . '<div id="' . esc_attr( self::NOTICE_ID ) . '">' . self::get_notice_markup( $message, 'warning' ) . "</div>\n";
	}

	/**
	 * Outputs an admin notice when editing a photo if its contributor has
	 * reached the retraction limit.
	 */
	public static function add_notice_if_author_at_retraction_limit() {
		$screen    = get_current_screen();
		$post_type = Registrations::get_post_type();

		if ( ! $screen || 'post' !== $screen->base || $post_type !== $screen->post_type ) {
			return;
		}

		$post = get_post();
		if ( ! $post || Rejection::is_post_rejected( $post ) || 'trash' === $post->post_status ) {
			return;
		}

		if ( ! self::has_reached_retraction_limit( $post->post_author ) ) {
			return;
		}

		$next_time = self::get_next_retraction_time( $post->post_author );

		if ( $next_time ) {
			$message = sprintf(
				/* translators: 1: Maximum number of retractions, 2: Number of days, 3: Date and time when the contributor can next retract. */
				esc_html__( 'This contributor has reached the retraction limit (%1$d retracted submissions within %2$d days) and cannot retract their own submissions until %3$s. You can still remove photos at their request.', 'wporg-photos' ),
				(int) self::get_retraction_limit( $post->post_author ),
				(int) round( self::get_retraction_limit_period() / DAY_IN_SECONDS ),
				esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next_time ) )
			);
		} else {
			$message = esc_html__( 'This contributor is currently unable to retract their own submissions. You can still remove photos at their request.', 'wporg-photos' );
		}

		printf( '<div class="notice notice-warning"><p>%s</p></div>' . "\n", $message ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
	}

	/**
	 * Sends the email to the contributor about the retraction of a photo.
	 *
	 * Not sent if the contributor retracted the photo themselves or if emails
	 * are being suppressed (e.g. for bulk retractions that send a summary).
	 *
	 * @param WP_Post $post Post object.
	 */
	public static function send_retraction_email( $post ) {
		$post = get_post( $post );
		if ( ! $post || self::$suppress_email || self::is_self_retraction( $post ) ) {
			return;
		}

		$user = get_user_by( 'id', $post->post_author );
		if ( ! $user ) {
			return;
		}

		if ( self::send_email( $user, [ $post ], Rejection::get_moderator_note_to_user( $post, 'reject' ) ) ) {
			do_action( 'wporg_photos_moderation_email_sent', $post, 'retraction', $user );
		}
	}

	/**
	 * Sends an email to a contributor about the retraction of one or more of their photos.
	 *
	 * @param WP_User   $user  The contributor.
	 * @param WP_Post[] $posts The retracted photo posts.
	 * @param string    $note  Optional. Note from the moderator. Default ''.
	 * @return bool Whether the email was sent successfully.
	 */
	public static function send_email( $user, $posts, $note = '' ) {
		$photo_details = '';
		$had_pending   = false;
		$had_published = false;

		foreach ( $posts as $post ) {
			$retracted_from = self::get_retracted_from( $post );
			if ( ! self::is_bookkeeping_complete( $post->ID ) || ! empty( self::$bookkeeping_errors[ $post->ID ] ) ) {
				return false;
			}
			if ( 'publish' === $retracted_from ) {
				$had_published = true;
			} else {
				$had_pending = true;
			}

			$photo_details .= sprintf(
				/* translators: 1: submission date, 2: original filename of photo, 3: image caption, 4: state of the photo when removed */
				__( "Submission date: %1\$s\nOriginal filename: %2\$s\nCaption: %3\$s\nStatus when removed: %4\$s", 'wporg-photos' ),
				get_the_date( 'Y-m-d', $post ),
				get_post_meta( $post->ID, Registrations::get_meta_key( 'original_filename' ), true ) ?: '(unknown)',
				html_entity_decode( get_the_content( null, false, $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ?: __( '(none provided)', 'wporg-photos' ),
				self::get_retracted_from_label( $retracted_from )
			) . "\n";
			$photo_details .= Media_Cleanup::is_complete( $post->ID )
				? __( 'Image file deletion: complete.', 'wporg-photos' )
				: __( 'Image file deletion: not yet complete; moderator attention is required.', 'wporg-photos' );
			$photo_details .= "\n\n";
		}

		$notes = '';
		if ( $had_pending ) {
			$notes .= __( 'Photos that were still awaiting moderation may be submitted again in the future.', 'wporg-photos' ) . "\n";
		}
		if ( $had_published ) {
			$notes .= __( 'Photos that had been published were made available under the CC0 license, so copies obtained by others while they were published may continue to be used.', 'wporg-photos' ) . "\n";
		}
		if ( $note ) {
			$notes .= "\n" . __( 'Message from the moderator:', 'wporg-photos' ) . "\n" . $note . "\n";
		}

		$subject = sprintf(
			'[%s] %s',
			__( 'WordPress Photo Directory', 'wporg-photos' ),
			_n( 'Photo removed at your request', 'Photos removed at your request', count( $posts ), 'wporg-photos' )
		);
		$content = sprintf(
			/* translators: 1: user's display name, 2: sentence stating the photo(s) were removed, 3: details of each removed photo, 4: additional notes */
			__(
				'Hello %1$s,

%2$s

%3$s%4$s
--
The WordPress Photo Directory Team
https://wordpress.org/photos/
',
				'wporg-photos'
			),
			$user->display_name,
			_n(
				'As you requested, the following photo has been removed from the WordPress Photo Directory. Its image file deletion status is listed below.',
				'As you requested, the following photos have been removed from the WordPress Photo Directory. Their image file deletion status is listed below.',
				count( $posts ),
				'wporg-photos'
			),
			$photo_details,
			$notes
		);

		return wp_mail( $user->user_email, $subject, $content, 'From: ' . Moderation::WPORG_PHOTO_DIRECTORY_ADMIN_EMAIL );
	}
}

add_action( 'plugins_loaded', [ __NAMESPACE__ . '\Retraction', 'init' ] );
