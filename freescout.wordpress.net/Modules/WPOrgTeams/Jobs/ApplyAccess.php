<?php
/**
 * Queued retry of a user's access that couldn't be updated.
 *
 * @package WordPressdotorg\FreeScout\WPOrgTeams
 */

declare( strict_types = 1 );

namespace Modules\WPOrgTeams\Jobs;

use App\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Modules\WPOrgTeams\Providers\WPOrgTeamsServiceProvider;
use Modules\WPOrgTeams\Services\Access;
use Modules\WPOrgTeams\Services\Teams;

/**
 * Gives a user what their teams grant now, until it works.
 *
 * On the queue, so the update outlives the request that failed it; once out of tries, it's in core's failed jobs, on
 * Manage » System » Status.
 */
final class ApplyAccess implements ShouldQueue {
	use Dispatchable;
	use InteractsWithQueue;
	use Queueable;

	/**
	 * Seconds before a failed update is tried again, multiplied by the attempts so far.
	 *
	 * @var int
	 */
	private const RETRY_DELAY = 300;

	/**
	 * How many times the update is tried, over about a day; FreeScout's worker tries a job only once unless the job says
	 * otherwise.
	 *
	 * @var int
	 */
	public $tries = 24;

	/**
	 * User ID.
	 *
	 * @var int
	 */
	public $user_id;

	/**
	 * Constructor.
	 *
	 * @param int $user_id User ID.
	 */
	public function __construct( int $user_id ) {
		$this->user_id = $user_id;
	}

	/**
	 * Updates the user's access from their teams as they are when it runs.
	 *
	 * @return void
	 */
	public function handle(): void {
		// Switched off since it was queued: access is set by hand again, and the leftover teams no longer grant it.
		if ( ! Teams::active() || ! \App\Module::isActive( WPOrgTeamsServiceProvider::ALIAS ) ) {
			return;
		}

		$user = User::find( $this->user_id );
		if ( ! $user ) {
			return;
		}

		try {
			Access::apply( $user );
		} catch ( \Throwable $e ) {
			\Log::error( '[WPOrgTeams] Could not update the access of user ' . $this->user_id . ', attempt ' . $this->attempts() . ' of ' . $this->tries . ': ' . $e->getMessage() );

			if ( $this->attempts() < $this->tries ) {
				$this->release( self::RETRY_DELAY * $this->attempts() );

				return;
			}

			$this->fail( $e );
		}
	}
}
