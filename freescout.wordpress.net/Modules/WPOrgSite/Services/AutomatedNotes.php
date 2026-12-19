<?php
/**
 * Notes of the users that run automated actions, which agents may delete.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Services;

use App\Conversation;
use App\Thread;
use App\User;

/**
 * Core lets agents delete only their own notes. Those of the users that run automated actions,
 * PinnedNote::AUTOMATED_USERS, are information an agent may not need, so any agent who can see the conversation may
 * delete them too.
 */
final class AutomatedNotes {

	/**
	 * Whether a thread is a note by one of the users that run automated actions. Not the conversation's first thread,
	 * which core's thread menu doesn't offer to delete either.
	 *
	 * @param Thread $thread Thread.
	 * @return bool Whether it is.
	 */
	public static function is_automated( Thread $thread ): bool {
		return $thread->isNote()
			&& ! $thread->first
			&& in_array( (int) $thread->created_by_user_id, PinnedNote::AUTOMATED_USERS, true );
	}

	/**
	 * Whether an agent may delete a note of the users that run automated actions: if they can see its conversation. As
	 * core asks of agents deleting their own notes, that takes access to its mailbox, which isn't archived, and, for
	 * agents who only see the conversations assigned to them, that it's assigned to them. Admins see them all.
	 *
	 * @param User   $user   Agent.
	 * @param Thread $thread Thread.
	 * @return bool Whether they may.
	 */
	public static function can_delete( User $user, Thread $thread ): bool {
		if ( ! self::is_automated( $thread ) ) {
			return false;
		}

		$conversation = $thread->conversation;

		return $conversation instanceof Conversation && $user->can( 'view', $conversation );
	}
}
