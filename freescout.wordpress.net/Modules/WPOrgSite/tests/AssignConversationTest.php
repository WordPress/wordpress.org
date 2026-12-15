<?php
/**
 * Tests for assigning conversations through the API.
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
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Modules\WPOrgSite\Http\Controllers\ApiAssignController;
use Modules\WPOrgSite\Services\AssignConversation;
use WordPressdotorg\FreeScout\Tests\TestCase;

/**
 * Covers `POST /api/conversations/{conversationId}/assign`.
 *
 * The API & Webhooks module isn't in the test environment, so the controller is called as its API key
 * middleware would leave the request: with the personal key in the `user_api_key` attribute, or without it
 * for the global key. Neither is the Teams module: a team is added to the mailbox's assignee list the way it adds
 * them.
 */
final class AssignConversationTest extends TestCase {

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
	 * A team of the mailbox, stored as the Teams module stores them: a deleted robot user.
	 *
	 * @var User
	 */
	private $team;

	/**
	 * A security report sent to the mailbox.
	 *
	 * @var Conversation
	 */
	private $report;

	/**
	 * Creates the mailbox, its agent and team, and a conversation in it.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->mailbox = $this->create_mailbox( 'Plugins', 'plugins@wordpress.test' );
		$this->agent   = $this->create_user( User::ROLE_USER );
		$this->mailbox->users()->attach( $this->agent->id );

		$this->team = factory( User::class )->create(
			array(
				'first_name' => 'Plugin Reports',
				'last_name'  => 'Team',
				'email'      => 'fsteam-' . random_int( 1, PHP_INT_MAX ) . '@example.org',
				'status'     => User::STATUS_DELETED,
				'type'       => User::TYPE_ROBOT,
			)
		);
		$this->mailbox->users()->attach( $this->team->id );

		// What the Teams module does: core's assignee list leaves deleted users out, and it adds the mailbox's teams back.
		$team = $this->team;
		\Eventy::addFilter(
			'mailbox.users_assignable',
			static function ( Collection $users, Mailbox $mailbox ) use ( $team ): Collection {
				return $mailbox->users()->where( 'users.id', $team->id )->exists() ? $users->push( $team ) : $users;
			},
			20,
			3
		);

		$this->report = $this->create_conversation( $this->mailbox, $this->create_sender( 'researcher@example.org' ) );
		$this->report->update( array( 'user_id' => null ) );
	}

	/**
	 * Forgets the filter, which outlives the test otherwise.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		\Eventy::removeAllFilters( 'mailbox.users_assignable' );

		parent::tearDown();
	}

	/**
	 * A team is assigned once, with the line item the web interface adds, and sending it again changes nothing.
	 *
	 * @return void
	 */
	public function test_assigns_a_team(): void {
		$response = $this->assign( $this->report->id, $this->team->id, $this->personal_key( $this->agent ) );

		$this->assertSame( 200, $response->getStatusCode() );
		$this->assertSame(
			array(
				'conversationId' => (int) $this->report->id,
				'assignTo'       => (int) $this->team->id,
			),
			$response->getData( true )
		);
		$this->assertSame( (int) $this->team->id, (int) $this->report->fresh()->user_id );
		$this->assertSame( 1, $this->assigned_line_items() );
		$this->assertSame( (int) $this->agent->id, (int) Thread::where( 'conversation_id', $this->report->id )->where( 'action_type', Thread::ACTION_TYPE_USER_CHANGED )->value( 'created_by_user_id' ) );

		$this->assertSame( 200, $this->assign( $this->report->id, $this->team->id, $this->personal_key( $this->agent ) )->getStatusCode() );
		$this->assertSame( 1, $this->assigned_line_items() );
	}

	/**
	 * An agent of the mailbox can be assigned too.
	 *
	 * @return void
	 */
	public function test_assigns_an_agent(): void {
		$this->assertSame( 200, $this->assign( $this->report->id, (string) $this->agent->id, $this->personal_key( $this->agent ) )->getStatusCode() );
		$this->assertSame( (int) $this->agent->id, (int) $this->report->fresh()->user_id );
	}

	/**
	 * Whoever the web interface doesn't list as an assignee, and what the web interface refuses.
	 *
	 * @return void
	 */
	public function test_refuses_what_cant_be_assigned(): void {
		$key = $this->personal_key( $this->agent );

		// A deleted user who isn't a team, though the mailbox is still theirs.
		$deleted = $this->create_user( User::ROLE_USER );
		$this->mailbox->users()->attach( $deleted->id );
		$deleted->update( array( 'status' => User::STATUS_DELETED ) );
		$this->assert_refused( 422, $this->assign( $this->report->id, $deleted->id, $key ), 'assignTo' );

		// An agent of another mailbox, and a team that doesn't have this one.
		$elsewhere = $this->create_mailbox( 'Themes' );
		$outsider  = $this->create_user( User::ROLE_USER );
		$elsewhere->users()->attach( $outsider->id );
		$this->assert_refused( 422, $this->assign( $this->report->id, $outsider->id, $key ), 'assignTo' );
		$this->mailbox->users()->detach( $this->team->id );
		$this->assert_refused( 422, $this->assign( $this->report->id, $this->team->id, $key ), 'assignTo' );
		$this->mailbox->users()->attach( $this->team->id );

		$this->assert_refused( 422, $this->assign( $this->report->id, 999999, $key ), 'assignTo' );
		$this->assert_refused( 422, $this->assign( $this->report->id, 'abc', $key ), 'assignTo' );
		$this->assert_refused( 422, $this->assign( $this->report->id, -1, $key ), 'assignTo' );
		$this->assert_refused( 422, $this->assign( $this->report->id, null, $key ), 'assignTo' );
		$this->assert_refused( 404, $this->assign( 999999, $this->team->id, $key ) );

		// An agent without access to the mailbox can't update its conversations.
		$this->assert_refused( 403, $this->assign( $this->report->id, $this->team->id, $this->personal_key( $outsider ) ) );

		// A key limited to other mailboxes.
		$this->assert_refused( 403, $this->assign( $this->report->id, $this->team->id, $this->personal_key( $this->agent, false ) ) );

		$this->assertNull( $this->report->fresh()->user_id );
		$this->assertSame( 0, $this->assigned_line_items() );
	}

	/**
	 * A personal key acts as its owner, and the global key as the user it names.
	 *
	 * @return void
	 */
	public function test_acts_as_the_right_user(): void {
		$admin = $this->create_user();

		$this->assert_refused( 403, $this->assign( $this->report->id, $this->team->id, $this->personal_key( $this->agent ), $admin->id ) );
		$this->assert_refused( 422, $this->assign( $this->report->id, $this->team->id, null ), 'byUser' );
		$this->assert_refused( 422, $this->assign( $this->report->id, $this->team->id, null, 999999 ), 'byUser' );
		$this->assertSame( 0, $this->assigned_line_items() );

		$this->assertSame( 200, $this->assign( $this->report->id, $this->team->id, null, $admin->id )->getStatusCode() );
		$this->assertSame( (int) $admin->id, (int) Thread::where( 'conversation_id', $this->report->id )->where( 'action_type', Thread::ACTION_TYPE_USER_CHANGED )->value( 'created_by_user_id' ) );
	}

	/**
	 * The conversation is locked in the assignment's own transaction before it's checked, so a change made
	 * meanwhile, like another request assigning it, waits; and the new assignee and the line item are saved in it.
	 *
	 * @return void
	 */
	public function test_locks_the_conversation_before_assigning(): void {
		$queries = array();
		\DB::listen(
			static function ( QueryExecuted $query ) use ( &$queries ): void {
				$queries[] = array(
					'sql'      => strtolower( $query->sql ),
					'bindings' => $query->bindings,
					'level'    => \DB::transactionLevel(),
				);
			}
		);
		$level = \DB::transactionLevel();

		$this->assertSame( 200, $this->assign( $this->report->id, $this->team->id, $this->personal_key( $this->agent ) )->getStatusCode() );

		$locks = array_keys(
			array_filter(
				$queries,
				static fn( array $query ): bool => str_contains( $query['sql'], 'from `conversations`' ) && str_ends_with( $query['sql'], 'for update' )
			)
		);
		$this->assertCount( 1, $locks );
		$lock = $queries[ $locks[0] ];
		$this->assertSame( array( (int) $this->report->id ), array_map( 'intval', $lock['bindings'] ) );
		$this->assertGreaterThan( $level, $lock['level'] );

		foreach ( array( 'update `conversations`', 'insert into `threads`' ) as $change ) {
			$changes = array_keys(
				array_filter(
					$queries,
					static fn( array $query ): bool => str_starts_with( $query['sql'], $change )
				)
			);
			$this->assertNotEmpty( $changes, $change );
			$this->assertGreaterThan( $locks[0], $changes[0], $change );
			$this->assertSame( $lock['level'], $queries[ $changes[0] ]['level'], $change );
		}
	}

	/**
	 * A lock that can't be had is a 409, which can be retried, and nothing changes; other database errors aren't.
	 *
	 * @return void
	 */
	public function test_answers_409_when_the_lock_cant_be_had(): void {
		foreach ( array( 1205, 1213 ) as $code ) {
			$refusal = AssignConversation::assign(
				(int) $this->report->id,
				(int) $this->team->id,
				$this->agent,
				static function () use ( $code ): never {
					throw self::query_exception( $code );
				}
			);

			$this->assertSame( 409, $refusal[0] ?? null, (string) $code );
		}
		$this->assertNull( $this->report->fresh()->user_id );
		$this->assertSame( 0, $this->assigned_line_items() );

		$this->expectException( QueryException::class );
		AssignConversation::assign(
			(int) $this->report->id,
			(int) $this->team->id,
			$this->agent,
			static function (): never {
				throw self::query_exception( 1146 );
			}
		);
	}

	/**
	 * A database error, as Laravel throws it.
	 *
	 * @param int $code MySQL's error code.
	 * @return QueryException
	 */
	private static function query_exception( int $code ): QueryException {
		$pdo            = new \PDOException( 'SQLSTATE[HY000]: General error: ' . $code );
		$pdo->errorInfo = array( 'HY000', $code, 'General error' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PDO's own property.

		return new QueryException( 'select 1', array(), $pdo );
	}

	/**
	 * Checks a refusal, in the API's own error shape.
	 *
	 * @param int          $status   Expected HTTP status.
	 * @param JsonResponse $response Response.
	 * @param string       $path     Parameter the error should be about, if any.
	 * @return void
	 */
	private function assert_refused( int $status, JsonResponse $response, string $path = '' ): void {
		$this->assertSame( $status, $response->getStatusCode() );

		$data = $response->getData( true );
		$this->assertNotEmpty( $data['message'] ?? '' );
		$this->assertSame( $path, $data['_embedded']['errors'][0]['path'] ?? '' );
	}

	/**
	 * How many "assigned" line items the conversation has.
	 *
	 * @return int
	 */
	private function assigned_line_items(): int {
		return Thread::where( 'conversation_id', $this->report->id )->where( 'action_type', Thread::ACTION_TYPE_USER_CHANGED )->count();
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
	 * @param mixed       $conversation The route's conversation ID.
	 * @param mixed       $assign_to    `assignTo`; null leaves it out.
	 * @param object|null $api_key      Personal key, or null for the global key.
	 * @param mixed       $by_user      `byUser`; null leaves it out.
	 * @return JsonResponse
	 */
	private function assign( mixed $conversation, mixed $assign_to, ?object $api_key, mixed $by_user = null ): JsonResponse {
		$parameters = array_filter(
			array(
				'assignTo' => $assign_to,
				'byUser'   => $by_user,
			),
			static fn( mixed $value ): bool => null !== $value
		);
		$request    = Request::create( '/api/conversations/' . $conversation . '/assign', 'POST', $parameters );
		if ( $api_key ) {
			$request->attributes->set( 'user_api_key', $api_key );
		}

		return ( new ApiAssignController() )->assignConversation( $request, (string) $conversation );
	}
}
