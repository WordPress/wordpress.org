<?php
/**
 * Tests filing replies to HelpScout's emails in the conversations they were imported as.
 *
 * @package WordPressdotorg\FreeScout\WPOrgHelpScoutImport
 */

declare( strict_types = 1 );

namespace Modules\WPOrgHelpScoutImport\Tests;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use Modules\WPOrgHelpScoutImport\Entities\ImportedConversation;
use Modules\WPOrgHelpScoutImport\Providers\WPOrgHelpScoutImportServiceProvider;
use Modules\WPOrgHelpScoutImport\Services\Replies;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Message;
use WordPressdotorg\FreeScout\Tests\TestCase;

/**
 * Tests for Replies.
 */
final class RepliesTest extends TestCase {

	/**
	 * The mailbox the conversation was imported into.
	 *
	 * @var Mailbox
	 */
	private $mailbox;

	/**
	 * The imported conversation, HelpScout's 3523254804.
	 *
	 * @var Conversation
	 */
	private $conversation;

	/**
	 * The review email of the imported conversation, the last it has.
	 *
	 * @var Thread
	 */
	private $review;

	/**
	 * Registers the module, and imports a review conversation sent to author@example.org.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->app->register( WPOrgHelpScoutImportServiceProvider::class );

		$this->mailbox      = $this->create_mailbox();
		$this->conversation = $this->create_conversation( $this->mailbox, $this->create_sender( 'author@example.org' ) );
		$this->review       = $this->create_thread( $this->conversation, Thread::TYPE_MESSAGE, 'Review in Progress', $this->create_user(), '2026-11-23 17:00:05' );

		ImportedConversation::query()->create(
			array(
				'helpscout_id'     => 3523254804,
				'helpscout_number' => 1162135,
				'conversation_id'  => $this->conversation->id,
			)
		);
	}

	/**
	 * A fetched reply to a HelpScout email sent after the import lands after the conversation's last email, without the
	 * emails it quotes.
	 *
	 * @return void
	 */
	public function test_files_a_fetched_reply_in_the_imported_conversation(): void {
		// The IMAP library reads its configuration from the manager, which core creates before parsing an email.
		new ClientManager();

		$message = Message::fromString(
			implode(
				"\r\n",
				array(
					'From: Author <Author@Example.org>',
					'To: plugins@wordpress.org',
					'Subject: Re: [WordPress Plugin Directory] Review in Progress: NoPos',
					'Message-ID: <reply-1@example.org>',
					'In-Reply-To: <reply-83653-3523254804-10829878055-1797006394-1601247001@helpscout.net>',
					'References: <reply-83653-3523254804-10766221349-1795453292-1189958982@helpscout.net>',
					' <reply-83653-3523254804-10829878055-1797006394-1601247001@helpscout.net>',
					'Content-Type: text/plain',
					'',
					'Fixed.',
				)
			)
		);

		$data = \Eventy::filter(
			'fetch_emails.data_to_save',
			array(
				'mailbox'               => $this->mailbox,
				'prev_thread'           => null,
				'from'                  => 'author@example.org',
				'body'                  => '<div>Fixed.</div><div class="gmail_quote"><div>On Thu, Dec 11, 2026, Plugins wrote:</div><blockquote>Review in Progress</blockquote></div>',
				'message'               => $message,
				'message_from_customer' => true,
			)
		);

		$this->assertSame( $this->review->id, $data['prev_thread']?->id );
		$this->assertStringNotContainsString( 'Review in Progress', $data['body'] );
	}

	/**
	 * Message-IDs aren't secret, so a stranger quoting one, or a reply to another mailbox, starts a conversation.
	 *
	 * @return void
	 */
	public function test_leaves_replies_of_strangers_and_other_mailboxes_alone(): void {
		$message_id = 'reply-83653-3523254804-10829878055-1797006394-1601247001@helpscout.net';

		$this->assertNull( Replies::prev_thread( $this->mailbox, 'stranger@example.org', $message_id ) );
		$this->assertNull( Replies::prev_thread( $this->create_mailbox( 'Themes' ), 'author@example.org', $message_id ) );
	}
}
