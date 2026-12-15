<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Follows the plugin's file naming, like the other files in inc/.
/**
 * Profile activity handling.
 *
 * @package WordPressdotorg\Photo_Directory
 */

namespace WordPressdotorg\Photo_Directory;

use WP_Post;
use function WordPressdotorg\Profiles\queue;

/**
 * Sends moderation activity to WordPress.org profiles.
 *
 * A photo is reviewed when a moderator approves (publishes) or rejects it.
 * The moderator gets a daily "Reviewed N photos" digest, and, when the
 * photo is approved, its contributor gets a daily "Published N photos"
 * digest. Both digests are kept by the `photos` source of the Profiles
 * activity handler.
 *
 * Moderation is detected through the plugin's own approval and rejection
 * actions rather than `transition_post_status`. Those fire on `post_updated`,
 * after the status that was actually saved is known, so a publication that
 * is reverted (e.g. for missing taxonomies) or prevented (e.g. for an already
 * rejected photo) isn't mistaken for a review.
 *
 * Activity is sent only the first time a photo is moderated. A photo that is
 * unpublished and published again isn't reviewed again, and its contributor
 * has already been credited with it.
 */
class Activity {

	/**
	 * Meta key recording when a photo's moderation activity was sent.
	 *
	 * @var string
	 */
	const META_KEY_RECORDED = 'photo_profile_activity_recorded';

	/**
	 * Object cache group of the lock taken while claiming a photo's moderation activity.
	 *
	 * @var string
	 */
	const CLAIM_LOCK_GROUP = 'wporg-photos';

	/**
	 * Initializes component.
	 */
	public static function init() {
		if ( ! function_exists( 'WordPressdotorg\Profiles\queue' ) ) {
			return;
		}

		add_action( 'wporg_photos_approve_post', [ __CLASS__, 'record_approval' ] );
		add_action( 'wporg_photos_reject_post', [ __CLASS__, 'record_rejection' ], 10, 2 );
	}

	/**
	 * Sends profile activity when a photo is approved.
	 *
	 * Credits the moderator with a review, and the contributor with a published
	 * photo.
	 *
	 * @param WP_Post $post Post object.
	 */
	public static function record_approval( $post ) {
		if ( ! self::claim_activity( $post ) ) {
			return;
		}

		self::record_review( $post );

		if ( (int) $post->post_author > 0 ) {
			queue( self::get_published_request( $post ) );
		}
	}

	/**
	 * Sends profile activity when a photo is rejected.
	 *
	 * @param WP_Post $post       Post object.
	 * @param string  $old_status Post status before the rejection.
	 */
	public static function record_rejection( $post, $old_status = '' ) {
		if ( ! self::is_rejection_review( $post, $old_status ) || ! self::claim_activity( $post ) ) {
			return;
		}

		self::record_review( $post );
	}

	/**
	 * Determines if a photo's moderation activity has been sent.
	 *
	 * @param WP_Post $post Post object.
	 * @return bool
	 */
	public static function has_recorded_activity( $post ) {
		return metadata_exists( 'post', $post->ID, self::META_KEY_RECORDED );
	}

	/**
	 * Returns the object cache key of the lock taken while claiming a photo's moderation activity.
	 *
	 * The key is in the `CLAIM_LOCK_GROUP` cache group.
	 *
	 * @param WP_Post $post Post object.
	 * @return string
	 */
	public static function get_claim_lock_key( $post ) {
		return 'activity-claim-' . $post->ID;
	}

	/**
	 * Claims the sending of a photo's moderation activity.
	 *
	 * The marker is set whether or not a moderator is credited with the review
	 * (e.g. one's own photo, or no current user), since the photo has still
	 * been moderated. It's added before any activity is sent.
	 *
	 * Adding unique post meta checks for the key and then inserts it, so two
	 * overlapping saves of the photo could both add it. Adding to the object
	 * cache is atomic, so a lock taken there first lets only one of them claim
	 * the activity. The lock isn't released: it expires, and by then the marker
	 * prevents any later claim anyway. Leaving it also means an overlapping save
	 * never relies on seeing the marker just written by the other.
	 *
	 * @param WP_Post $post Post object.
	 * @return bool True if this request should send the activity, false if it has already been sent.
	 */
	protected static function claim_activity( $post ) {
		if ( ! wp_cache_add( self::get_claim_lock_key( $post ), time(), self::CLAIM_LOCK_GROUP, MINUTE_IN_SECONDS ) ) {
			return false;
		}

		return (bool) add_post_meta( $post->ID, self::META_KEY_RECORDED, time(), true );
	}

	/**
	 * Determines if a rejection is a review of the photo.
	 *
	 * A published photo was already reviewed when it was approved, and a
	 * retraction is made at the contributor's request rather than as a review.
	 *
	 * @param WP_Post $post       Post object.
	 * @param string  $old_status Post status before the rejection.
	 * @return bool
	 */
	public static function is_rejection_review( $post, $old_status ) {
		if ( 'publish' === $old_status ) {
			return false;
		}

		return Retraction::REJECTION_REASON !== Rejection::get_rejection_reason( $post );
	}

	/**
	 * Credits the current user with reviewing a photo, in their daily digest.
	 *
	 * @param WP_Post $post Post object.
	 */
	protected static function record_review( $post ) {
		$reviewer_id = self::get_reviewer_id( $post, get_current_user_id() );

		if ( ! $reviewer_id ) {
			return;
		}

		queue( self::get_request( 'photos_photo_reviewed', $reviewer_id ) );
	}

	/**
	 * Returns the user to credit with reviewing a photo.
	 *
	 * Reviewing one's own photo, or changing its status with no current user (like from WP-CLI), isn't credited.
	 *
	 * @param WP_Post $post         Post object.
	 * @param int     $moderator_id ID of the user moderating the photo, 0 if none.
	 * @return int The user ID, or 0 if no one is credited.
	 */
	public static function get_reviewer_id( $post, $moderator_id ) {
		$moderator_id = (int) $moderator_id;

		if ( ! $moderator_id || (int) $post->post_author === $moderator_id ) {
			return 0;
		}

		return $moderator_id;
	}

	/**
	 * Returns the Profiles request crediting a contributor with a published photo, in their daily digest.
	 *
	 * The digest links to the contributor's archive of photos.
	 *
	 * @param WP_Post $post Post object.
	 * @return array The request for `queue()`.
	 */
	public static function get_published_request( $post ) {
		$author_id = (int) $post->post_author;

		return self::get_request(
			'photos_photo_published',
			$author_id,
			[ 'primary_link' => get_author_posts_url( $author_id ) ]
		);
	}

	/**
	 * Returns a Profiles request for activity kept by the `photos` source of the handler.
	 *
	 * @param string $type    Activity type.
	 * @param int    $user_id ID of the user the activity is for.
	 * @param array  $args    Optional. Other activity fields. Default empty array.
	 * @return array The request for `queue()`.
	 */
	protected static function get_request( $type, $user_id, $args = [] ) {
		return array_merge(
			$args,
			[
				'action'    => 'wporg_handle_activity',
				'source'    => 'photos',
				'component' => 'photos',
				'type'      => $type,
				'user_id'   => $user_id,
			]
		);
	}
}

add_action( 'plugins_loaded', [ __NAMESPACE__ . '\Activity', 'init' ] );
