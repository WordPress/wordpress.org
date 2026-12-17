<?php
/**
 * Starts everyone's notifications about their teams' conversations as they are now.
 *
 * @package WordPressdotorg\FreeScout\WPOrgTeams
 */

declare( strict_types = 1 );

use App\Option;
use App\Subscription;
use Illuminate\Database\Migrations\Migration;
use Modules\WPOrgTeams\Services\TeamNotifications;

/**
 * Checks the team row in each medium where any of the notifications it gates is checked, for each user and in the
 * defaults for new users, so nobody's notifications change when the row comes.
 */
class StartTeamNotifications extends Migration {

	/**
	 * Runs the migration.
	 *
	 * @return void
	 */
	public function up(): void {
		$key = static fn ( Subscription $subscription ): string => $subscription->user_id . ':' . $subscription->medium;

		$subscriptions = Subscription::query()
			->whereIn( 'event', array_merge( TeamNotifications::ASSIGNED_EVENTS, array( TeamNotifications::EVENT ) ) )
			->get( array( 'user_id', 'medium', 'event' ) );

		// Rows that are there already would break the table's unique key.
		$chosen = $subscriptions->where( 'event', TeamNotifications::EVENT )->map( $key )->all();

		// A plain collection: Eloquent's except() takes model IDs.
		$rows = $subscriptions->toBase()
			->whereIn( 'event', TeamNotifications::ASSIGNED_EVENTS )
			->keyBy( $key )
			->except( $chosen )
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
			if ( array_intersect( TeamNotifications::ASSIGNED_EVENTS, $events ) && ! in_array( TeamNotifications::EVENT, $events, true ) ) {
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
