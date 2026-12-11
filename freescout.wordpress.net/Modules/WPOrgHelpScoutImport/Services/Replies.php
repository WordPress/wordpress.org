<?php
/**
 * Finds the imported conversation a reply to one of HelpScout's emails belongs in.
 *
 * @package WordPressdotorg\FreeScout\WPOrgHelpScoutImport
 */

declare( strict_types = 1 );

namespace Modules\WPOrgHelpScoutImport\Services;

use App\Conversation;
use App\Email;
use App\Mailbox;
use App\Thread;
use Modules\WPOrgHelpScoutImport\Entities\ImportedConversation;
use Modules\WPOrgHelpScoutImport\Entities\ImportedThread;

/**
 * HelpScout's API doesn't give the Message-IDs of the emails its agents sent, but HelpScout names the conversation and
 * thread in them, `reply-<mailbox>-<conversation>-<thread>-<time>-<random>@helpscout.net`, and replies quote them.
 */
final class Replies {

	/**
	 * One of HelpScout's Message-IDs: its conversation's ID, then its thread's.
	 *
	 * @var string
	 */
	private const MESSAGE_ID = '/reply-\d+-(\d+)-(\d+)-[\w.-]*@helpscout\.net/i';

	/**
	 * The thread a sender's reply to one of HelpScout's emails follows, in the conversation it was imported as.
	 *
	 * Message-IDs aren't secret, so like core, only a participant of the conversation can reply into it.
	 *
	 * @param Mailbox $mailbox Mailbox the reply came to.
	 * @param string  $from    Sender's email.
	 * @param mixed   ...$ids  The reply's In-Reply-To and References, as strings or lists of them.
	 * @return Thread|null Null when it doesn't reply to an imported conversation in the mailbox.
	 */
	public static function prev_thread( Mailbox $mailbox, string $from, mixed ...$ids ): ?Thread {
		preg_match_all( self::MESSAGE_ID, implode( ' ', self::strings( $ids ) ), $matches, PREG_SET_ORDER );

		foreach ( $matches as $match ) {
			$thread = self::thread( (int) $match[1], (int) $match[2] );

			if ( $thread && (int) $thread->conversation->mailbox_id === (int) $mailbox->id && self::participates( $thread->conversation, $from ) ) {
				return $thread;
			}
		}

		return null;
	}

	/**
	 * The imported thread, or else the latest email of the imported conversation, which HelpScout's later ones aren't in.
	 *
	 * @param int $conversation_id HelpScout conversation ID.
	 * @param int $thread_id       HelpScout thread ID.
	 * @return Thread|null
	 */
	private static function thread( int $conversation_id, int $thread_id ): ?Thread {
		// The thread finds its conversation even after a merge, which deletes the one imported.
		$id     = ImportedThread::query()->where( 'helpscout_id', $thread_id )->value( 'thread_id' );
		$thread = $id ? Thread::find( $id ) : null;
		if ( $thread && $thread->conversation ) {
			return $thread;
		}

		$id = ImportedConversation::query()->where( 'helpscout_id', $conversation_id )->value( 'conversation_id' );

		return $id ? Thread::query()
			->where( 'conversation_id', $id )
			->whereIn( 'type', array( Thread::TYPE_MESSAGE, Thread::TYPE_CUSTOMER ) )
			->orderByDesc( 'id' )
			->first() : null;
	}

	/**
	 * Whether the email is the sender's, or was on one of the conversation's emails.
	 *
	 * @param Conversation $conversation Conversation.
	 * @param string       $email        Email.
	 * @return bool
	 */
	private static function participates( Conversation $conversation, string $email ): bool {
		$email = Email::sanitizeEmail( $email );
		if ( ! $email ) {
			return false;
		}

		$emails = array_merge( array( $conversation->customer_email ), $conversation->getCcArray(), $conversation->getBccArray() );

		$threads = Thread::query()
			->where( 'conversation_id', $conversation->id )
			->whereIn( 'type', array( Thread::TYPE_MESSAGE, Thread::TYPE_CUSTOMER ) )
			->where( 'state', Thread::STATE_PUBLISHED )
			->get( array( 'id', 'from', 'to', 'cc', 'bcc' ) );

		foreach ( $threads as $thread ) {
			$emails = array_merge( $emails, array( $thread->from ), $thread->getToArray(), $thread->getCcArray(), $thread->getBccArray() );
		}

		foreach ( $emails as $participant ) {
			if ( $participant && Email::sanitizeEmail( (string) $participant ) === $email ) {
				return true;
			}
		}

		return $conversation->customer_id && Email::query()->where( 'customer_id', $conversation->customer_id )->where( 'email', $email )->exists();
	}

	/**
	 * Flattens header values, which the IMAP library gives as strings, lists, or objects that are strings.
	 *
	 * @param array $values Values.
	 * @return string[]
	 */
	private static function strings( array $values ): array {
		$strings = array();

		foreach ( $values as $value ) {
			if ( is_array( $value ) ) {
				$strings = array_merge( $strings, self::strings( $value ) );
			} elseif ( is_scalar( $value ) || $value instanceof \Stringable ) {
				$strings[] = (string) $value;
			}
		}

		return $strings;
	}
}
