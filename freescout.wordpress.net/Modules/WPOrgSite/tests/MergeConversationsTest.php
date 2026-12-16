<?php
/**
 * Tests for merging conversations through the API.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Tests;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\WPOrgSite\Http\Controllers\ApiMergeController;
use WordPressdotorg\FreeScout\Tests\TestCase;

/**
 * Covers `POST /api/conversations/{conversationId}/merge`.
 *
 * The API & Webhooks module isn't in the test environment, so the controller is called as its API key
 * middleware would leave the request: with the personal key in the `user_api_key` attribute, or without it
 * for the global key.
 */
final class MergeConversationsTest extends TestCase {

	/**
	 * The plugins team's mailbox.
	 *
	 * @var Mailbox
	 */
	private $mailbox;

	/**
	 * Agent of that mailbox, who isn't an administrator, like the plugins team's tools.
	 *
	 * @var User
	 */
	private $agent;

	/**
	 * The review, which the team started.
	 *
	 * @var Conversation
	 */
	private $review;

	/**
	 * The author's reply to it, which arrived as a conversation of its own.
	 *
	 * @var Conversation
	 */
	private $reply;

	/**
	 * Creates a review and a reply to it in a conversation of its own.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->mailbox = $this->create_mailbox( 'Plugins', 'plugins@wordpress.test' );
		$this->agent   = $this->create_user( User::ROLE_USER );
		$this->mailbox->users()->attach( $this->agent->id );

		$this->review = $this->create_conversation( $this->mailbox, $this->create_sender( 'author@example.org' ) );
		$this->review->update( array( 'status' => Conversation::STATUS_CLOSED ) );
		$this->create_thread( $this->review, Thread::TYPE_MESSAGE, '<p>Review ID: P0TDX42HGN</p>', $this->create_user(), '2026-12-11 10:00:00' );

		$this->reply = $this->create_conversation( $this->mailbox, $this->create_sender( 'author@example.net' ) );
		$this->create_thread( $this->reply, Thread::TYPE_CUSTOMER, '<p>Fixed it.</p><blockquote>Review ID: P0TDX42HGN</blockquote>', null, '2026-12-11 12:00:00' );
	}

	/**
	 * The reply's threads move to the review, the reply goes to Deleted, and the review gets the status core's merge
	 * gives it.
	 *
	 * @return void
	 */
	public function test_merges_a_conversation_into_another(): void {
		$response = $this->merge( $this->review->id, $this->reply->id, $this->personal_key( $this->agent ) );

		$this->assertSame( 200, $response->getStatusCode() );
		$this->assertSame(
			array(
				'conversationId'       => (int) $this->review->id,
				'mergedConversationId' => (int) $this->reply->id,
			),
			$response->getData( true )
		);

		$this->assertSame( 1, Thread::where( 'conversation_id', $this->review->id )->where( 'type', Thread::TYPE_CUSTOMER )->count() );
		$this->assertSame( 1, Thread::where( 'conversation_id', $this->review->id )->where( 'action_type', Thread::ACTION_TYPE_MERGED )->count() );
		$this->assertSame( Conversation::STATE_DELETED, (int) $this->reply->fresh()->state );
		$this->assertSame( self::merged_status(), (int) $this->review->fresh()->status );

		// It's gone: merging it again is refused.
		$this->assertSame( 422, $this->merge( $this->review->id, $this->reply->id, $this->personal_key( $this->agent ) )->getStatusCode() );
	}

	/**
	 * What the web interface refuses to merge, and conversations of different mailboxes.
	 *
	 * @return void
	 */
	public function test_refuses_what_cant_be_merged(): void {
		$key = $this->personal_key( $this->agent );

		$this->assertSame( 404, $this->merge( $this->review->id, 999999, $key )->getStatusCode() );
		$this->assertSame( 404, $this->merge( 999999, $this->reply->id, $key )->getStatusCode() );
		$this->assertSame( 422, $this->merge( $this->review->id, $this->review->id, $key )->getStatusCode() );
		$this->assertSame( 422, $this->merge( $this->review->id, 'abc', $key )->getStatusCode() );
		$this->assertSame( 422, $this->merge( $this->review->id, null, $key )->getStatusCode() );

		$elsewhere = $this->create_mailbox( 'Themes' );
		$elsewhere->users()->attach( $this->agent->id );
		$other = $this->create_conversation( $elsewhere, $this->create_sender() );
		$this->assertSame( 422, $this->merge( $this->review->id, $other->id, $key )->getStatusCode() );

		$draft = $this->create_conversation( $this->mailbox, $this->create_sender() );
		$draft->update( array( 'state' => Conversation::STATE_DRAFT ) );
		$this->assertSame( 422, $this->merge( $this->review->id, $draft->id, $key )->getStatusCode() );

		// An agent without access to the mailbox can't see either conversation.
		$this->assertSame( 403, $this->merge( $this->review->id, $this->reply->id, $this->personal_key( $this->create_user( User::ROLE_USER ) ) )->getStatusCode() );

		// A key limited to other mailboxes.
		$this->assertSame( 403, $this->merge( $this->review->id, $this->reply->id, $this->personal_key( $this->agent, false ) )->getStatusCode() );

		$this->assertSame( 0, Thread::where( 'conversation_id', $this->review->id )->where( 'type', Thread::TYPE_CUSTOMER )->count() );
		$this->assertSame( Conversation::STATE_PUBLISHED, (int) $this->reply->fresh()->state );
	}

	/**
	 * A personal key acts as its owner, and the global key as the user it names.
	 *
	 * @return void
	 */
	public function test_acts_as_the_right_user(): void {
		$admin = $this->create_user();

		$this->assertSame( 403, $this->merge( $this->review->id, $this->reply->id, $this->personal_key( $this->agent ), $admin->id )->getStatusCode() );
		$this->assertSame( 422, $this->merge( $this->review->id, $this->reply->id, null )->getStatusCode() );
		$this->assertSame( 422, $this->merge( $this->review->id, $this->reply->id, null, 999999 )->getStatusCode() );
		$this->assertSame( 0, Thread::where( 'conversation_id', $this->review->id )->where( 'type', Thread::TYPE_CUSTOMER )->count() );

		$this->assertSame( 200, $this->merge( $this->review->id, $this->reply->id, null, $admin->id )->getStatusCode() );
		$this->assertSame( $admin->id, Thread::where( 'conversation_id', $this->review->id )->where( 'action_type', Thread::ACTION_TYPE_MERGED )->value( 'created_by_user_id' ) );
	}

	/**
	 * Both conversations are locked, in the order of their IDs and in the merge's own transaction, before they're
	 * checked, so a change made meanwhile, like a move to another mailbox, waits for the merge.
	 *
	 * @return void
	 */
	public function test_locks_both_conversations_before_merging(): void {
		$queries = array();
		\DB::listen(
			static function ( QueryExecuted $query ) use ( &$queries ): void {
				$queries[] = array(
					'sql'      => strtolower( $query->sql ),
					'bindings' => array_map( 'intval', $query->bindings ),
					'level'    => \DB::transactionLevel(),
				);
			}
		);
		$level = \DB::transactionLevel();

		$this->assertSame( 200, $this->merge( $this->review->id, $this->reply->id, $this->personal_key( $this->agent ) )->getStatusCode() );

		$locks = array_keys(
			array_filter(
				$queries,
				static fn( array $query ): bool => str_contains( $query['sql'], 'from `conversations`' ) && str_ends_with( $query['sql'], 'for update' )
			)
		);
		$this->assertCount( 1, $locks );
		$lock = $queries[ $locks[0] ];
		$this->assertStringContainsString( 'order by `id` asc', $lock['sql'] );
		$this->assertSame( array( (int) $this->review->id, (int) $this->reply->id ), $lock['bindings'] );
		$this->assertGreaterThan( $level, $lock['level'] );

		$moves = array_keys(
			array_filter(
				$queries,
				static fn( array $query ): bool => str_starts_with( $query['sql'], 'update `threads`' )
			)
		);
		$this->assertNotEmpty( $moves );
		$this->assertGreaterThan( $locks[0], $moves[0] );
		$this->assertSame( $lock['level'], $queries[ $moves[0] ]['level'] );
	}

	/**
	 * The review's status after the active reply is merged into it, which is core's to decide.
	 *
	 * FreeScout after 1.8.255 makes it active, so the reply doesn't stay hidden in Closed
	 * (`Conversation::takeOverMergedState()`); before, it stayed closed.
	 *
	 * @return int
	 */
	private static function merged_status(): int {
		return method_exists( Conversation::class, 'takeOverMergedState' ) ? Conversation::STATUS_ACTIVE : Conversation::STATUS_CLOSED;
	}

	/**
	 * A personal API key, as the API & Webhooks module's middleware leaves it in the request.
	 *
	 * @param User $owner           Key's owner.
	 * @param bool $mailbox_allowed Whether the key may access the mailboxes.
	 * @return object
	 */
	private function personal_key( User $owner, bool $mailbox_allowed = true ): object {
		return new class( $owner, $mailbox_allowed ) {

			/**
			 * Key's owner.
			 *
			 * @var User
			 */
			public $user;

			/**
			 * Whether the key may access the mailboxes.
			 *
			 * @var bool
			 */
			private $mailbox_allowed;

			/**
			 * Creates the key.
			 *
			 * @param User $user            Key's owner.
			 * @param bool $mailbox_allowed Whether the key may access the mailboxes.
			 */
			public function __construct( User $user, bool $mailbox_allowed ) {
				$this->user            = $user;
				$this->mailbox_allowed = $mailbox_allowed;
			}

			/**
			 * Whether the key may access a mailbox.
			 *
			 * @param mixed $mailbox_id Mailbox ID.
			 * @return bool
			 */
			public function isMailboxAllowed( mixed $mailbox_id ): bool { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- The module's method.
				return $this->mailbox_allowed;
			}
		};
	}

	/**
	 * Calls the endpoint.
	 *
	 * @param mixed       $into    The route's conversation ID.
	 * @param mixed       $merged  `mergeConversationId`; null leaves it out.
	 * @param object|null $api_key Personal key, or null for the global key.
	 * @param mixed       $by_user `byUser`; null leaves it out.
	 * @return JsonResponse
	 */
	private function merge( mixed $into, mixed $merged, ?object $api_key, mixed $by_user = null ): JsonResponse {
		$parameters = array_filter(
			array(
				'mergeConversationId' => $merged,
				'byUser'              => $by_user,
			),
			static fn( mixed $value ): bool => null !== $value
		);
		$request    = Request::create( '/api/conversations/' . $into . '/merge', 'POST', $parameters );
		if ( $api_key ) {
			$request->attributes->set( 'user_api_key', $api_key );
		}

		return ( new ApiMergeController() )->mergeConversations( $request, (string) $into );
	}
}
