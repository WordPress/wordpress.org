<?php
/**
 * Tests for agents deleting the notes of the users that run automated actions.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Tests;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use App\User;
use Modules\WPOrgSite\Providers\WPOrgSiteServiceProvider;
use Modules\WPOrgSite\Services\PinnedNote;
use WordPressdotorg\FreeScout\Tests\TestCase;

/**
 * Covers who may delete which notes, and deleting them from the conversation.
 */
final class AutomatedNotesTest extends TestCase {

	/**
	 * A conversation the agent can see.
	 *
	 * @var Conversation
	 */
	private Conversation $conversation;

	/**
	 * An agent, not an admin, with access to the conversation's mailbox.
	 *
	 * @var User
	 */
	private User $agent;

	/**
	 * Registers the module, and creates the conversation and the agent.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->app->register( WPOrgSiteServiceProvider::class );

		$mailbox            = $this->create_mailbox();
		$this->conversation = $this->create_conversation( $mailbox, $this->create_sender() );
		$this->agent        = $this->create_user( User::ROLE_USER );
		$this->agent->mailboxes()->attach( $mailbox->id );

		$this->create_thread( $this->conversation, Thread::TYPE_CUSTOMER, 'Question', null, '2026-10-01 10:00:00' );
	}

	/**
	 * Agents may delete the notes of each of the automated users, and their own as in core, but not other agents'.
	 *
	 * @return void
	 */
	public function test_agents_may_delete_automated_notes(): void {
		foreach ( PinnedNote::AUTOMATED_USERS as $id ) {
			$this->assertTrue( $this->agent->can( 'delete', $this->note( self::automated_user( $id ) ) ), 'Note of user ' . $id );
		}

		$this->assertTrue( $this->agent->can( 'delete', $this->note( $this->agent ) ) );
		$this->assertFalse( $this->agent->can( 'delete', $this->note( $this->create_user( User::ROLE_USER ) ) ) );
	}

	/**
	 * Only notes: not the automated users' replies, nor a note that starts the conversation.
	 *
	 * @return void
	 */
	public function test_only_notes(): void {
		$automated = self::automated_user( PinnedNote::AUTOMATED_USERS[0] );
		$reply     = $this->create_thread( $this->conversation, Thread::TYPE_MESSAGE, 'Reply', $automated, '2026-10-01 11:00:00' );
		$first     = $this->note( $automated );

		$first->first = true;
		$first->save();

		$this->assertFalse( $this->agent->can( 'delete', $reply ) );
		$this->assertFalse( $this->agent->can( 'delete', $first ) );
	}

	/**
	 * Agents who can't see the conversation can't delete them: without access to its mailbox, or once it's archived.
	 * Admins see every conversation.
	 *
	 * @return void
	 */
	public function test_needs_to_see_the_conversation(): void {
		$automated = self::automated_user( PinnedNote::AUTOMATED_USERS[0] );
		$note      = $this->note( $automated );

		$this->assertFalse( $this->create_user( User::ROLE_USER )->can( 'delete', $note ) );
		$this->assertTrue( $this->create_user()->can( 'delete', $note ) );

		$archived        = $this->create_mailbox( 'Archived' );
		$archived->state = Mailbox::STATE_ARCHIVED;
		$archived->save();
		$this->agent->mailboxes()->attach( $archived->id );

		$conversation = $this->create_conversation( $archived, $this->create_sender() );
		$note         = $this->create_thread( $conversation, Thread::TYPE_NOTE, 'Note', $automated, '2026-10-01 12:00:00' );

		$this->assertFalse( $this->agent->can( 'delete', $note ) );
		$this->assertTrue( $this->create_user()->can( 'delete', $note ) );
	}

	/**
	 * In the conversation, the automated note's menu offers to delete it, and deleting it does; other agents' notes
	 * still can't be deleted.
	 *
	 * @return void
	 */
	public function test_deletes_from_the_conversation(): void {
		$note  = $this->note( self::automated_user( PinnedNote::AUTOMATED_USERS[0] ) );
		$other = $this->note( $this->create_user( User::ROLE_USER ) );
		$this->actingAs( $this->agent );

		// Core redirects to the conversation in its folder.
		$page = (string) $this->followingRedirects()->get( route( 'conversations.view', array( 'id' => $this->conversation->id ) ) )->assertStatus( 200 )->getContent();
		$this->assertSame( 1, substr_count( $page, 'class="thread-delete-trigger"' ) );

		$this->assertSame( 'Not enough permissions', $this->delete_thread( $other )['msg'] );
		$this->assertNotNull( Thread::find( $other->id ) );

		$this->assertSame( 'success', $this->delete_thread( $note )['status'] );
		$this->assertNull( Thread::find( $note->id ) );
	}

	/**
	 * A note in the conversation.
	 *
	 * @param User $user Its author.
	 * @return Thread
	 */
	private function note( User $user ): Thread {
		return $this->create_thread( $this->conversation, Thread::TYPE_NOTE, 'Note', $user, '2026-10-01 12:00:00' );
	}

	/**
	 * Deletes a thread through core's action, as the thread's menu does.
	 *
	 * @param Thread $thread Thread.
	 * @return array<string, mixed> Core's answer.
	 */
	private function delete_thread( Thread $thread ): array {
		return (array) $this->post(
			route( 'conversations.ajax' ),
			array(
				'_token'    => csrf_token(),
				'action'    => 'delete_thread',
				'thread_id' => $thread->id,
			)
		)->json();
	}

	/**
	 * One of the users that run automated actions, created with their production ID if the test database lacks them.
	 *
	 * @param int $id User ID.
	 * @return User
	 */
	private static function automated_user( int $id ): User {
		return User::find( $id ) ?? factory( User::class )->create(
			array(
				'id'   => $id,
				'role' => User::ROLE_USER,
			)
		);
	}
}
