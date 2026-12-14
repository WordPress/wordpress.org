<?php
/**
 * Leaves notifications about their teams' conversations off for new users.
 *
 * @package WordPressdotorg\FreeScout\WPOrgTeams
 */

declare( strict_types = 1 );

use App\Option;
use App\Subscription;
use Illuminate\Database\Migrations\Migration;
use Modules\WPOrgTeams\Services\TeamNotifications;

/**
 * Unchecks the team row in the defaults for new users, so joining a team doesn't flood a new agent's inbox. Existing
 * users keep theirs.
 */
class LeaveTeamNotificationsOffForNewUsers extends Migration {

	/**
	 * Runs the migration.
	 *
	 * @return void
	 */
	public function up(): void {
		$defaults = array_map(
			static fn ( array $events ): array => array_values( array_filter( $events, static fn ( mixed $event ): bool => TeamNotifications::EVENT !== (int) $event ) ),
			Subscription::getDefaultSubscriptions()
		);

		Option::set( 'subscription_defaults', $defaults );
	}

	/**
	 * Reverses the migration.
	 *
	 * @return void
	 */
	public function down(): void {
	}
}
