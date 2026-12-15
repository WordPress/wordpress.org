<?php
/**
 * Merges conversations for the API.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Services;

use App\Conversation;
use App\User;
use Illuminate\Database\QueryException;

/**
 * Merges one conversation into another for a user, with the checks core's web interface makes before it merges.
 *
 * The plugins team's tools use it for a sender's reply that arrived as a conversation of its own, like a reply
 * sent from an address other than the conversation's sender's, which core opens a new conversation for.
 */
final class MergeConversations {

	/**
	 * MySQL's errors for a lock that couldn't be had: lock wait timeout, deadlock.
	 */
	private const LOCK_ERRORS = array( 1205, 1213 );

	/**
	 * Merges a conversation into another, as core does: every thread moves, both get a "merged" line item, and the
	 * merged one goes to Deleted. Core decides the other one's status: FreeScout after 1.8.255 makes it active when
	 * the merged one was active, and keeps its status otherwise.
	 *
	 * Both conversations are locked and read again before the checks, in one transaction with the merge. A change
	 * made before, like a move to another mailbox or another request merging the same conversation, is seen by the
	 * checks; one made meanwhile waits for the merge to commit, and the merge is refused if it can't have the locks.
	 * A failure halfway rolls the whole merge back.
	 *
	 * @param int           $into_id   Conversation the other one is merged into.
	 * @param int           $merged_id Conversation merged into it, which goes to Deleted.
	 * @param User          $user      User merging them.
	 * @param callable|null $allowed   Caller's own check of the locked conversations, made first, like the API key's
	 *                                 mailboxes: gets both, either of them null when not found, and returns a refusal
	 *                                 or null.
	 * @return array{0: int, 1: string}|null Why they weren't merged: HTTP status and message. Null once merged.
	 * @throws QueryException When the database fails for another reason than the locks.
	 */
	public static function merge( int $into_id, int $merged_id, User $user, ?callable $allowed = null ): ?array {
		try {
			return \DB::transaction(
				static function () use ( $into_id, $merged_id, $user, $allowed ): ?array {
					// In the order of their IDs, so two requests merging the same pair wait for each other instead of deadlocking.
					$locked = Conversation::query()
						->whereIn( 'id', array( $into_id, $merged_id ) )
						->orderBy( 'id' )
						->lockForUpdate()
						->get()
						->keyBy( 'id' );
					$into   = $locked->get( $into_id );
					$merged = $locked->get( $merged_id );

					$refusal = ( null !== $allowed ? $allowed( $into, $merged ) : null ) ?? self::refusal( $into, $merged, $user );
					if ( null !== $refusal ) {
						return $refusal;
					}

					if ( ! $into->mergeConversations( $merged, $user ) ) {
						return array( 422, 'The conversations could not be merged' );
					}

					return null;
				}
			);
		} catch ( QueryException $e ) {
			$driver_code = (int) ( $e->errorInfo[1] ?? 0 ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PDO's own property.
			if ( in_array( $driver_code, self::LOCK_ERRORS, true ) ) {
				return array( 409, 'The conversations are being changed by another request: try again' );
			}

			throw $e;
		}
	}

	/**
	 * Why the user may not merge one conversation into the other.
	 *
	 * The web interface merges published conversations the user can view. They must be in the same mailbox
	 * too: a merge moves the threads, and with them who can read them.
	 *
	 * @param Conversation|null $into   Conversation the other one is merged into.
	 * @param Conversation|null $merged Conversation merged into it.
	 * @param User              $user   User merging them.
	 * @return array{0: int, 1: string}|null HTTP status and message, or null if they may be merged.
	 */
	private static function refusal( ?Conversation $into, ?Conversation $merged, User $user ): ?array {
		if ( ! $into || ! $merged ) {
			return array( 404, 'Conversation not found' );
		}

		if ( (int) $into->id === (int) $merged->id ) {
			return array( 422, 'A conversation can not be merged into itself' );
		}

		if ( ! $user->can( 'view', $into ) || ! $user->can( 'view', $merged ) ) {
			return array( 403, 'Not enough permissions' );
		}

		// Drafts aren't published either: threads moved into a draft are destroyed when it's discarded.
		if ( ! $into->isPublished() || ! $merged->isPublished() ) {
			return array( 422, 'Only published conversations can be merged' );
		}

		if ( (int) $into->mailbox_id !== (int) $merged->mailbox_id ) {
			return array( 422, 'Only conversations of the same mailbox can be merged' );
		}

		return null;
	}
}
