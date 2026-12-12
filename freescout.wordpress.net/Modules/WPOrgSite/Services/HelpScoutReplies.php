<?php
/**
 * Replies to HelpScout's emails.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Services;

use App\Conversation;
use App\Email;
use App\Mailbox;
use App\Thread;

/**
 * Finds the conversation a reply to one of HelpScout's emails belongs in, from the HelpScout IDs in its Message-IDs.
 *
 * HelpScout doesn't give out the Message-IDs of the emails its agents sent, so the importer couldn't keep them. But
 * HelpScout names the conversation in them, `reply-<mailbox>-<conversation>-<thread>-<time>-<random>@helpscout.net`,
 * and replies quote them, so HelpScoutLinks' IDs find the conversation it was imported as.
 */
final class HelpScoutReplies {

	/**
	 * One of HelpScout's Message-IDs, with its conversation's ID.
	 *
	 * @var string
	 */
	private const MESSAGE_ID = '/reply-\d+-(\d+)-\d+-[\w.-]*@helpscout\.net/i';

	/**
	 * The latest email of the imported conversation a sender's reply to one of HelpScout's emails belongs in.
	 *
	 * Message-IDs aren't secret, so like core, only a participant of the conversation can reply into it.
	 *
	 * @param Mailbox $mailbox Mailbox the reply came to.
	 * @param string  $from    Sender's email.
	 * @param mixed   ...$ids  The reply's In-Reply-To and References, as strings or lists of them.
	 * @return Thread|null Null when it doesn't reply to an imported conversation in the mailbox.
	 */
	public static function prev_thread( Mailbox $mailbox, string $from, mixed ...$ids ): ?Thread {
		preg_match_all( self::MESSAGE_ID, implode( ' ', self::strings( $ids ) ), $matches );

		foreach ( array_unique( $matches[1] ) as $helpscout_id ) {
			$conversation_id = (int) \DB::table( HelpScoutLinks::TABLE )->where( 'helpscout_id', (int) $helpscout_id )->value( 'conversation_id' );
			$conversation    = $conversation_id ? Conversation::find( $conversation_id ) : null;

			if ( ! $conversation || (int) $conversation->mailbox_id !== (int) $mailbox->id || ! self::participates( $conversation, $from ) ) {
				continue;
			}

			// A conversation merged into another has no emails left, and the reply starts a conversation.
			$thread = Thread::query()
				->where( 'conversation_id', $conversation->id )
				->whereIn( 'type', array( Thread::TYPE_MESSAGE, Thread::TYPE_CUSTOMER ) )
				->where( 'state', Thread::STATE_PUBLISHED )
				->orderByDesc( 'id' )
				->first();

			if ( $thread ) {
				return $thread;
			}
		}

		return null;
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
