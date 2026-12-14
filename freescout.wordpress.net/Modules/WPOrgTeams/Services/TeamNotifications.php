<?php
/**
 * Notifications about conversations assigned to the subscriber's teams.
 *
 * @package WordPressdotorg\FreeScout\WPOrgTeams
 */

declare( strict_types = 1 );

namespace Modules\WPOrgTeams\Services;

use App\Subscription;
use App\Thread;
use App\User;

/**
 * Lets users choose whether conversations assigned to their teams notify them like their own.
 *
 * The Teams module makes every member an assignee of their team's conversations, so the "my" notifications, about
 * conversations assigned to the user, cover all of them. A row of its own in the notifications table gates those
 * for team conversations, by medium.
 */
final class TeamNotifications {

	/**
	 * Subscription event of the "A conversation is assigned to one of my teams" row.
	 *
	 * Core's events go up to 15, which it keeps for teams, and the Mentions module's is 14. Core's table stores it
	 * in an unsigned tiny integer.
	 *
	 * @var int
	 */
	public const EVENT = 100;

	/**
	 * Core's events about conversations assigned to the subscriber.
	 *
	 * @var int[]
	 */
	private const ASSIGNED_EVENTS = array(
		Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME,
		Subscription::EVENT_CUSTOMER_REPLIED_TO_MY,
		Subscription::EVENT_USER_REPLIED_TO_MY,
	);

	/**
	 * Leaves out a "my" notification about a team's conversation, unless the subscriber's team row has its medium.
	 *
	 * @param bool         $filter_out   Whether an earlier filter already leaves it out.
	 * @param Subscription $subscription The subscription to notify.
	 * @param Thread       $thread       The thread the notification is about.
	 * @return bool
	 */
	public static function filter_out( bool $filter_out, Subscription $subscription, Thread $thread ): bool {
		if ( $filter_out || ! in_array( (int) $subscription->event, self::ASSIGNED_EVENTS, true ) ) {
			return $filter_out;
		}

		$assignee = $thread->conversation->user;
		if ( ! $assignee instanceof User || ! Teams::is_team( $assignee ) ) {
			return false;
		}

		return ! Subscription::where( 'user_id', $subscription->user_id )
			->where( 'medium', $subscription->medium )
			->where( 'event', self::EVENT )
			->exists();
	}
}
