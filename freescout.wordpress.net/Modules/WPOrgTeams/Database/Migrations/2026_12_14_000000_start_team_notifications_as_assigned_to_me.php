<?php
/**
 * Starts everyone's notifications about their teams' conversations as their "assigned to me" ones.
 *
 * @package WordPressdotorg\FreeScout\WPOrgTeams
 */

declare( strict_types = 1 );

use App\Option;
use App\Subscription;
use Illuminate\Database\Migrations\Migration;
use Modules\WPOrgTeams\Services\TeamNotifications;

/**
 * Checks the team row wherever "A conversation is assigned to me" is checked, for each user and in the defaults for
 * new users, so nobody's notifications change when the row comes. After that, the two rows are independent.
 */
class StartTeamNotificationsAsAssignedToMe extends Migration {

	/**
	 * Runs the migration.
	 *
	 * @return void
	 */
	public function up(): void {
		$subscriptions = Subscription::query()
			->whereIn( 'event', array( Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME, TeamNotifications::EVENT ) )
			->get( array( 'user_id', 'medium', 'event' ) );

		// Rows that are there already would break the table's unique key.
		$chosen = $subscriptions->where( 'event', TeamNotifications::EVENT )
			->map( static fn ( Subscription $subscription ): string => $subscription->user_id . ':' . $subscription->medium )
			->all();

		$rows = $subscriptions->where( 'event', Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME )
			->reject( static fn ( Subscription $subscription ): bool => in_array( $subscription->user_id . ':' . $subscription->medium, $chosen, true ) )
			->map(
				static fn ( Subscription $subscription ): array => array(
					'user_id' => $subscription->user_id,
					'medium'  => $subscription->medium,
					'event'   => TeamNotifications::EVENT,
				)
			)
			->values()
			->all();

		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			Subscription::insert( $chunk );
		}

		$defaults = Subscription::getDefaultSubscriptions();
		foreach ( $defaults as $medium => $events ) {
			$events = array_map( 'intval', $events );
			if ( in_array( Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME, $events, true ) && ! in_array( TeamNotifications::EVENT, $events, true ) ) {
				$defaults[ $medium ][] = TeamNotifications::EVENT;
			}
		}
		Option::set( 'subscription_defaults', $defaults );
	}

	/**
	 * Reverts the migration: the rows do nothing without the module.
	 *
	 * @return void
	 */
	public function down(): void {
	}
}
