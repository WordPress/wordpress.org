<?php
/**
 * Transactions of the API's endpoints that lock conversations.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Services;

use Illuminate\Database\QueryException;

/**
 * Runs a change in one transaction, and answers 409 when the locks it takes can't be had.
 */
trait LockedTransaction {

	/**
	 * Runs a change that locks the rows it reads, in one transaction: a failure halfway rolls it all back.
	 *
	 * When the locks can't be had in time (a lock wait timeout or a deadlock), nothing changes and it answers 409,
	 * which can be retried.
	 *
	 * @param \Closure $change Locks, checks and changes: returns a refusal, or null once done.
	 * @param string   $busy   Message of the 409.
	 * @return array{0: int, 1: string, 2?: string}|null The change's refusal, or the 409. Null once done.
	 * @throws QueryException When the database fails for another reason than the locks.
	 */
	private static function in_locked_transaction( \Closure $change, string $busy ): ?array {
		try {
			return \DB::transaction( $change );
		} catch ( QueryException $e ) {
			// MySQL's errors for a lock that couldn't be had: lock wait timeout, deadlock.
			$driver_code = (int) ( $e->errorInfo[1] ?? 0 ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PDO's own property.
			if ( in_array( $driver_code, array( 1205, 1213 ), true ) ) {
				return array( 409, $busy );
			}

			throw $e;
		}
	}
}
