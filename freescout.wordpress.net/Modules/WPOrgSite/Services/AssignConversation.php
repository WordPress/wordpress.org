<?php
/**
 * Assigns conversations for the API.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Services;

use App\Conversation;
use App\User;
use Illuminate\Database\QueryException;

/**
 * Assigns a conversation for a user to whoever the web interface lists as an assignee, with its checks.
 *
 * The API & Webhooks module's own `assignTo` refuses the Teams module's teams, which are users with the deleted
 * status, while the web interface lists them: core's assignee list leaves deleted users out, and the Teams module
 * adds the mailbox's teams back to it. The plugins team's tools assign conversations to teams.
 */
final class AssignConversation {

	use LockedTransaction;

	/**
	 * Assigns a conversation, as the web interface does: an "assigned" line item, and the events that run workflows.
	 *
	 * Assigning it to whoever it's already assigned to changes nothing, so a request can be sent again.
	 *
	 * The conversation is locked and read again before the checks, in one transaction with the assignment, so the
	 * new assignee and the line item are saved together or not at all. A change made before, like a move to another
	 * mailbox or another request assigning it, is seen by the checks; one made meanwhile waits for the assignment to
	 * commit, and the assignment is refused if it can't have the lock.
	 *
	 * @param int           $conversation_id Conversation.
	 * @param int           $assignee_id     User or team it's assigned to.
	 * @param User          $user            User assigning it.
	 * @param callable|null $allowed         Caller's own check of the conversation, made first, like the API key's
	 *                                       mailboxes: gets it, and returns a refusal or null.
	 * @return array{0: int, 1: string, 2?: string}|null Why it wasn't assigned: HTTP status, message, and the
	 *                                                  parameter at fault, if any. Null once assigned.
	 * @throws QueryException When the database fails for another reason than the lock.
	 */
	public static function assign( int $conversation_id, int $assignee_id, User $user, ?callable $allowed = null ): ?array {
		return self::in_locked_transaction(
			static function () use ( $conversation_id, $assignee_id, $user, $allowed ): ?array {
				$conversation = Conversation::query()->whereKey( $conversation_id )->lockForUpdate()->first();

				if ( ! $conversation ) {
					return array( 404, 'Conversation not found' );
				}

				$refusal = ( null !== $allowed ? $allowed( $conversation ) : null ) ?? self::refusal( $conversation, $assignee_id, $user );
				if ( null !== $refusal ) {
					return $refusal;
				}

				if ( (int) $conversation->user_id !== $assignee_id ) {
					$conversation->changeUser( $assignee_id, $user );
				}

				return null;
			},
			'The conversation is being changed by another request: try again'
		);
	}

	/**
	 * Why the user may not assign the conversation to that assignee.
	 *
	 * The web interface lets users who can update a conversation assign it to anyone of its mailbox's assignee
	 * list, which with the Teams module includes the teams that have the mailbox.
	 *
	 * @param Conversation $conversation Conversation.
	 * @param int          $assignee_id  User or team it would be assigned to.
	 * @param User         $user         User assigning it.
	 * @return array{0: int, 1: string, 2?: string}|null HTTP status, message and parameter, or null if it may be assigned.
	 */
	private static function refusal( Conversation $conversation, int $assignee_id, User $user ): ?array {
		if ( ! $user->can( 'update', $conversation ) ) {
			return array( 403, 'Not enough permissions' );
		}

		$mailbox = $conversation->mailbox;

		if ( ! $mailbox || ! $mailbox->usersAssignable( false )->contains( 'id', $assignee_id ) ) {
			return array( 422, 'This user or team can not be assigned conversations of this mailbox', 'assignTo' );
		}

		return null;
	}
}
