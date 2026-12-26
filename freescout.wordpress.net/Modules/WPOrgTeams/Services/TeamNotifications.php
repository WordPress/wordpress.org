<?php
/**
 * Notifications about conversations assigned to the subscriber's teams.
 *
 * @package WordPressdotorg\FreeScout\WPOrgTeams
 */

declare( strict_types = 1 );

namespace Modules\WPOrgTeams\Services;

use App\Conversation;
use App\Subscription;
use App\User;
use Illuminate\Support\Collection;

/**
 * Lets users choose separately how their own and their teams' conversations notify them.
 *
 * The Teams module makes every member an assignee of their team's conversations, so the "my" notifications, about
 * conversations assigned to the user, cover all of them. A row of its own in the notifications table takes their
 * place for team conversations, by medium.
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
	public const ASSIGNED_EVENTS = array(
		Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME,
		Subscription::EVENT_CUSTOMER_REPLIED_TO_MY,
		Subscription::EVENT_USER_REPLIED_TO_MY,
	);

	/**
	 * Notifies the members of a conversation's team through their team row instead of their "my" rows.
	 *
	 * @param Collection   $subscriptions The subscriptions to notify.
	 * @param Conversation $conversation  The conversation the notification is about.
	 * @param int[]        $events        The events that happened.
	 * @return Collection
	 */
	public static function subscriptions( Collection $subscriptions, Conversation $conversation, array $events ): Collection {
		$event    = current( array_intersect( self::ASSIGNED_EVENTS, array_map( 'intval', $events ) ) );
		$assignee = $conversation->user;
		if ( false === $event || ! $assignee instanceof User || ! Teams::is_team( $assignee ) ) {
			return $subscriptions;
		}

		$member_ids = array_intersect( Teams::member_ids( $assignee ), array_map( 'intval', $conversation->mailbox->userIdsHavingAccess() ) );

		// Standing in for the "my" event that happened, so core treats them as the assignee's.
		$team_rows = Subscription::whereIn( 'user_id', $member_ids )
			->where( 'event', self::EVENT )
			->get()
			->each(
				static function ( Subscription $subscription ) use ( $event ): void {
					$subscription->event = $event;
				}
			);

		return $subscriptions
			->reject( static fn ( Subscription $subscription ): bool => in_array( (int) $subscription->event, self::ASSIGNED_EVENTS, true ) )
			->merge( $team_rows );
	}
}
