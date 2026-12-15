<?php
/**
 * Changes to teams a request makes, applied once it's done with them.
 *
 * @package WordPressdotorg\FreeScout\WPOrgTeams
 */

declare( strict_types = 1 );

namespace Modules\WPOrgTeams\Services;

use App\User;
use Modules\WPOrgTeams\Jobs\ApplyAccess;

/**
 * Collects whose access to update while teams are saved, and what the forms asked for.
 *
 * The Teams module saves a team first and its mailboxes after, so members' access is updated once the request is done
 * with the team, not as it's saved. One per request.
 */
final class Pending {

	/**
	 * IDs of the users whose access to update.
	 *
	 * @var int[]
	 */
	private $user_ids = array();

	/**
	 * Permissions the team form asked for, for the team it saves; null if it didn't show them.
	 *
	 * @var array|null
	 */
	public $team_permissions = null;

	/**
	 * Teams the create user form asked for, for the user it creates; null if it didn't show them.
	 *
	 * @var int[]|null
	 */
	public $new_user_team_ids = null;

	/**
	 * Updates these users' access once the request is done with teams.
	 *
	 * @param int[] $user_ids User IDs.
	 * @return void
	 */
	public function add( array $user_ids ): void {
		$this->user_ids = array_values( array_unique( array_merge( $this->user_ids, array_map( 'intval', $user_ids ) ) ) );
	}

	/**
	 * Updates the access of the users collected so far; those it fails for are queued, to be tried until it works, or else kept.
	 *
	 * @return int[] IDs of the users whose access couldn't be updated.
	 */
	public function flush(): array {
		$user_ids       = $this->user_ids;
		$this->user_ids = array();

		if ( ! $user_ids ) {
			return array();
		}

		$failed = array();
		foreach ( User::query()->whereKey( $user_ids )->get() as $user ) {
			try {
				Access::apply( $user );
			} catch ( \Throwable $e ) {
				$failed[] = (int) $user->id;
				\Log::error( '[WPOrgTeams] Could not update the access of user ' . $user->id . ', queued it: ' . $e->getMessage() );
			}
		}

		// The queue outlives the request, so access a team no longer grants is still taken away.
		foreach ( $failed as $user_id ) {
			try {
				ApplyAccess::dispatch( $user_id );
			} catch ( \Throwable $e ) {
				// Kept for the flush at the end of the request, the last try.
				$this->add( array( $user_id ) );
				\Log::error( '[WPOrgTeams] Could not queue the access update of user ' . $user_id . ': ' . $e->getMessage() );
			}
		}

		return $failed;
	}
}
