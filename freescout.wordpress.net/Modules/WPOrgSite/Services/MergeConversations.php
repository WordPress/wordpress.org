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

/**
 * Merges one conversation into another for a user, with the checks core's web interface makes before it merges.
 *
 * The plugins team's tools use it for a sender's reply that arrived as a conversation of its own, like a reply
 * sent from an address other than the conversation's sender's, which core opens a new conversation for.
 */
final class MergeConversations {

	/**
	 * Why the user may not merge one conversation into the other.
	 *
	 * The web interface merges published conversations the user can view. They must be in the same mailbox
	 * too: a merge moves the threads, and with them who can read them.
	 *
	 * @param Conversation|null $into   Conversation the other one is merged into, which keeps its status.
	 * @param Conversation|null $merged Conversation merged into it, which goes to Deleted.
	 * @param User              $user   User merging them.
	 * @return array{0: int, 1: string}|null HTTP status and message, or null if they may be merged.
	 */
	public static function refusal( ?Conversation $into, ?Conversation $merged, User $user ): ?array {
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

	/**
	 * Merges a conversation into another, as core does: every thread moves, both get a "merged" line item,
	 * the merged one goes to Deleted, and the status of the other one stays as it is.
	 *
	 * @param Conversation $into   Conversation the other one is merged into.
	 * @param Conversation $merged Conversation merged into it.
	 * @param User         $user   User merging them, checked with refusal() first.
	 * @return bool Whether core merged them.
	 */
	public static function merge( Conversation $into, Conversation $merged, User $user ): bool {
		return (bool) $into->mergeConversations( $merged, $user );
	}
}
