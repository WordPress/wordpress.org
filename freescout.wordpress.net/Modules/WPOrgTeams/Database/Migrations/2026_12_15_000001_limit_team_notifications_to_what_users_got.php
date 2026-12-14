<?php
/**
 * Limits users' notifications about their teams' conversations to what they got before.
 *
 * @package WordPressdotorg\FreeScout\WPOrgTeams
 */

declare( strict_types = 1 );

use App\Subscription;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Migrations\Migration;
use Modules\WPOrgTeams\Services\TeamNotifications;

/**
 * Unchecks the team row in each medium where any of the "my" rows is unchecked: the team row now sends all of their
 * events for team conversations, so nobody gets notifications they had turned off.
 */
class LimitTeamNotificationsToWhatUsersGot extends Migration {

	/**
	 * Runs the migration.
	 *
	 * @return void
	 */
	public function up(): void {
		$ids = Subscription::query()
			->whereIn( 'event', array_merge( TeamNotifications::ASSIGNED_EVENTS, array( TeamNotifications::EVENT ) ) )
			->get( array( 'id', 'user_id', 'medium', 'event' ) )
			->groupBy( static fn ( Subscription $subscription ): string => $subscription->user_id . ':' . $subscription->medium )
			->reject( static fn ( Collection $rows ): bool => count( TeamNotifications::ASSIGNED_EVENTS ) + 1 === $rows->count() )
			->flatten()
			->where( 'event', TeamNotifications::EVENT )
			->pluck( 'id' )
			->all();

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			Subscription::whereIn( 'id', $chunk )->delete();
		}
	}

	/**
	 * Reverses the migration.
	 *
	 * @return void
	 */
	public function down(): void {
	}
}
