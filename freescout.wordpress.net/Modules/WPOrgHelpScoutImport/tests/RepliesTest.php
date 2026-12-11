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
	 * A reply to a HelpScout email sent after the import lands after the conversation's last email.
	 *
	 * @return void
	 */
	public function test_files_a_reply_in_the_imported_conversation(): void {
		$thread = Replies::prev_thread(
			$this->mailbox,
			'Author@Example.org',
			'reply-83653-3523254804-10829878055-1797006394-1601247001@helpscout.net',
			array( '<reply-83653-3523254804-10766221349-1795453292-1189958982@helpscout.net>' )
		);

		$this->assertSame( $this->review->id, $thread?->id );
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
