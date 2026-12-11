<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Follows the plugin's file naming, like the other files in inc/.
/**
 * Profile activity handling.
 *
 * @package WordPressdotorg\Photo_Directory
 */

namespace WordPressdotorg\Photo_Directory;

use WP_Post;
use function WordPressdotorg\Profiles\{ add_activity, queue };

/**
 * Sends moderation activity to WordPress.org profiles.
 *
 * A photo is reviewed when a moderator approves (publishes) or rejects it.
 * The moderator gets a daily "Reviewed N photos" digest, and, when the
 * photo is approved, its contributor gets a "Published photo" entry.
 *
 * Moderation is detected through the plugin's own approval and rejection
 * actions rather than `transition_post_status`. Those fire on `post_updated`,
 * after the status that was actually saved is known, so a publication that
 * is reverted (e.g. for missing taxonomies) or prevented (e.g. for an already
 * rejected photo) isn't mistaken for a review.
 *
 * Activity is sent only the first time a photo is moderated. A photo that is
 * unpublished and published again isn't reviewed again, and its contributor
 * already has an entry for it.
 */
class Activity {

	/**
	 * Meta key recording when a photo's moderation activity was sent.
	 *
	 * @var string
	 */
	const META_KEY_RECORDED = 'photo_profile_activity_recorded';

	/**
	 * Initializes component.
	 */
	public static function init() {
		if ( ! function_exists( 'WordPressdotorg\Profiles\add_activity' ) ) {
			return;
		}

		add_action( 'wporg_photos_approve_post', [ __CLASS__, 'record_approval' ] );
		add_action( 'wporg_photos_reject_post', [ __CLASS__, 'record_rejection' ], 10, 2 );
	}

	/**
	 * Sends profile activity when a photo is approved.
	 *
	 * Credits the moderator with a review, and adds a published-photo entry to
	 * the contributor's profile.
	 *
	 * @param WP_Post $post Post object.
	 */
	public static function record_approval( $post ) {
		if ( ! self::claim_activity( $post ) ) {
			return;
		}

		self::record_review( $post );

		if ( (int) $post->post_author > 0 ) {
			add_activity( 'photos', 'photos_photo_published', (int) $post->post_author, self::get_published_args( $post ) );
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
	 * Claims the sending of a photo's moderation activity.
	 *
	 * The marker is set whether or not a moderator is credited with the review
	 * (e.g. one's own photo, or no current user), since the photo has still
	 * been moderated. It's added before any activity is sent, so that only one
	 * of two overlapping saves of the photo sends it.
	 *
	 * @param WP_Post $post Post object.
	 * @return bool True if this request should send the activity, false if it has already been sent.
	 */
	protected static function claim_activity( $post ) {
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
	 * The digest is kept by the `photos` source of the Profiles handler.
	 *
	 * @param WP_Post $post Post object.
	 */
	protected static function record_review( $post ) {
		$reviewer_id = self::get_reviewer_id( $post, get_current_user_id() );

		if ( ! $reviewer_id ) {
			return;
		}

		queue(
			[
				'action'    => 'wporg_handle_activity',
				'source'    => 'photos',
				'component' => 'photos',
				'type'      => 'photos_photo_reviewed',
				'user_id'   => $reviewer_id,
			]
		);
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
	 * Returns the activity args for a published photo, for the contributor's profile.
	 *
	 * The photo is named by the start of its description, since its title is a
	 * generated hash. The theme names it the same way, but only on the front end.
	 *
	 * @param WP_Post $post Post object.
	 * @return array The args for `add_activity()`.
	 */
	public static function get_published_args( $post ) {
		$permalink = get_permalink( $post );
		$excerpt   = Photo::get_description_excerpt( $post );

		if ( $excerpt ) {
			// The excerpt is already HTML; `esc_html()` leaves its entities as they are.
			$message = sprintf(
				'Published photo <a href="%1$s">&#8220;%2$s&#8221;</a> in the <a href="%3$s">WordPress Photo Directory</a>.',
				esc_url( $permalink ),
				esc_html( $excerpt ),
				'https://wordpress.org/photos/'
			);
		} else {
			$message = sprintf(
				'Published <a href="%1$s">a photo</a> in the <a href="%2$s">WordPress Photo Directory</a>.',
				esc_url( $permalink ),
				'https://wordpress.org/photos/'
			);
		}

		return [
			'item_id'      => $post->ID,
			'primary_link' => $permalink,
			'message'      => $message,
		];
	}
}

add_action( 'plugins_loaded', [ __NAMESPACE__ . '\Activity', 'init' ] );
