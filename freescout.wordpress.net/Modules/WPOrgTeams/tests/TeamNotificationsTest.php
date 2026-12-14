<?php
/**
 * Tests for notifications about conversations assigned to the user's teams.
 *
 * @package WordPressdotorg\FreeScout\WPOrgTeams
 */

declare( strict_types = 1 );

namespace Modules\WPOrgTeams\Tests;

use App\Option;
use App\Subscription;
use App\Thread;
use App\User;
use Modules\WPOrgTeams\Providers\WPOrgTeamsServiceProvider;
use Modules\WPOrgTeams\Services\TeamNotifications;
use Modules\WPOrgTeams\Services\Teams;
use WordPressdotorg\FreeScout\Tests\TestCase;

require_once dirname( __DIR__ ) . '/Database/Migrations/2026_12_14_000000_start_team_notifications.php';
require_once dirname( __DIR__ ) . '/Database/Migrations/2026_12_15_000000_leave_team_notifications_off_for_new_users.php';
require_once dirname( __DIR__ ) . '/Database/Migrations/2026_12_15_000001_limit_team_notifications_to_what_users_got.php';

/**
 * Covers the team row's filter and the migrations that start it.
 */
final class TeamNotificationsTest extends TestCase {

	/**
	 * Registers the module.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->app->register( WPOrgTeamsServiceProvider::class );
	}

	/**
	 * A team's conversation notifies its members through their team row, and their own conversations through their
	 * "my" rows, each regardless of the other.
	 *
	 * @dataProvider data_notifications
	 *
	 * @param string $assignee Who the conversation is assigned to: 'team' or 'user'.
	 * @param int[]  $events   The events that happened.
	 * @param string $expected The subscriptions notified, as "medium:event".
	 * @return void
	 */
	public function test_team_row_decides_team_conversations( string $assignee, array $events, string $expected ): void {
		$mailbox = $this->create_mailbox();
		$user    = $this->create_user( User::ROLE_USER );
		$user->mailboxes()->sync( array( $mailbox->id ) );
		Subscription::saveFromArray(
			array(
				Subscription::MEDIUM_EMAIL   => array( Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME, Subscription::EVENT_CUSTOMER_REPLIED_TO_MY, Subscription::EVENT_FOLLOWED_CONVERSATION_UPDATED ),
				Subscription::MEDIUM_BROWSER => array( TeamNotifications::EVENT ),
			),
			$user->id
		);

		$team = factory( User::class )->create(
			array(
				'last_name' => Teams::LAST_NAME,
				'email'     => Teams::EMAIL_PREFIX . '1@example.org',
				'status'    => User::STATUS_DELETED,
				'type'      => User::TYPE_ROBOT,
			)
		);
		Teams::set_member_ids( $team, array( $user->id ) );
		$team->save();

		$conversation          = $this->create_conversation( $mailbox, $this->create_sender() );
		$conversation->user_id = 'team' === $assignee ? $team->id : $user->id;
		$conversation->save();
		$thread = $this->create_thread( $conversation, Thread::TYPE_CUSTOMER, 'Hello', null, '2026-12-15 10:00:00' );

		// As core finds them, before the module's filters.
		$subscriptions = Subscription::where( 'user_id', $user->id )->whereIn( 'event', $events )->get();

		$notified = \Eventy::filter( 'subscription.subscriptions', $subscriptions, $conversation, $events, $thread )
			->map( static fn ( Subscription $subscription ): string => $subscription->medium . ':' . $subscription->event )
			->sort()
			->implode( ' ' );
		$this->assertSame( $expected, $notified );
	}

	/**
	 * Conversations and events, with the subscriptions notified for a user whose "my" rows have email only and whose
	 * team row has browser only.
	 *
	 * @return array
	 */
	public function data_notifications(): array {
		return array(
			'team conversation assigned'           => array( 'team', array( Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME, Subscription::EVENT_CONVERSATION_ASSIGNED ), '2:2' ),
			'customer reply, followed by the user' => array( 'team', array( Subscription::EVENT_FOLLOWED_CONVERSATION_UPDATED, Subscription::EVENT_CUSTOMER_REPLIED_TO_MY, Subscription::EVENT_CUSTOMER_REPLIED_TO_ASSIGNED ), '1:13 2:3' ),
			'the user’s own conversation'          => array( 'user', array( Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME, Subscription::EVENT_CONVERSATION_ASSIGNED ), '1:2' ),
		);
	}

	/**
	 * New users start with the team row unchecked; existing users keep theirs.
	 *
	 * @return void
	 */
	public function test_new_users_start_without_team_notifications(): void {
		$user = $this->create_user( User::ROLE_USER );
		Subscription::saveFromArray( array( Subscription::MEDIUM_EMAIL => array( TeamNotifications::EVENT ) ), $user->id );
		Option::set(
			'subscription_defaults',
			array(
				'1' => array( '2', '13', TeamNotifications::EVENT ),
				'2' => array( '3', TeamNotifications::EVENT ),
			)
		);
		Option::$cache = array();

		( new \LeaveTeamNotificationsOffForNewUsers() )->up();

		$this->assertEquals(
			array(
				1 => array( '2', '13' ),
				2 => array( '3' ),
			),
			Option::get( 'subscription_defaults', false, true, false )
		);
		$this->assertTrue( Subscription::where( 'user_id', $user->id )->where( 'event', TeamNotifications::EVENT )->exists() );
	}

	/**
	 * Existing users keep the team row only in mediums where all of the "my" rows are checked.
	 *
	 * @return void
	 */
	public function test_team_notifications_stay_within_what_users_got(): void {
		$user = $this->create_user( User::ROLE_USER );
		Subscription::saveFromArray(
			array(
				Subscription::MEDIUM_EMAIL   => array_merge( TeamNotifications::ASSIGNED_EVENTS, array( TeamNotifications::EVENT ) ),
				Subscription::MEDIUM_BROWSER => array( Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME, TeamNotifications::EVENT ),
			),
			$user->id
		);

		( new \LimitTeamNotificationsToWhatUsersGot() )->up();

		$this->assertSame(
			array( Subscription::MEDIUM_EMAIL ),
			Subscription::where( 'user_id', $user->id )->where( 'event', TeamNotifications::EVENT )->pluck( 'medium' )->map( 'intval' )->all()
		);
		$this->assertSame( 4, Subscription::where( 'user_id', $user->id )->where( 'medium', Subscription::MEDIUM_EMAIL )->count() );
	}

	/**
	 * The migration checks the team row in each medium where a notification it gates is checked, for users and the
	 * defaults for new users.
	 *
	 * @return void
	 */
	public function test_migration_keeps_team_notifications_as_they_are(): void {
		$both    = $this->create_user( User::ROLE_USER );
		$already = $this->create_user( User::ROLE_USER );
		$neither = $this->create_user( User::ROLE_USER );
		Subscription::saveFromArray(
			array(
				Subscription::MEDIUM_EMAIL   => array( Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME, Subscription::EVENT_USER_REPLIED_TO_MY ),
				Subscription::MEDIUM_BROWSER => array( Subscription::EVENT_CUSTOMER_REPLIED_TO_MY ),
			),
			$both->id
		);
		Subscription::saveFromArray( array( Subscription::MEDIUM_EMAIL => array( Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME, TeamNotifications::EVENT ) ), $already->id );
		Subscription::saveFromArray( array( Subscription::MEDIUM_EMAIL => array( Subscription::EVENT_FOLLOWED_CONVERSATION_UPDATED ) ), $neither->id );
		// As Manage » Settings » Alerts saves them.
		Option::set(
			'subscription_defaults',
			array(
				'1' => array( '2', '13' ),
				'2' => array( '3' ),
				'3' => array( '13' ),
			)
		);
		// Saving leaves core's cache of earlier reads as it was; a deploy runs the migration in a process of its own.
		Option::$cache = array();

		( new \StartTeamNotifications() )->up();

		$team_rows = Subscription::where( 'event', TeamNotifications::EVENT )
			->whereIn( 'user_id', array( $both->id, $already->id, $neither->id ) )
			->orderBy( 'user_id' )
			->orderBy( 'medium' )
			->get()
			->map( static fn ( Subscription $subscription ): string => $subscription->user_id . ':' . $subscription->medium )
			->all();
		$this->assertSame( array( $both->id . ':1', $both->id . ':2', $already->id . ':1' ), $team_rows );
		$this->assertEquals(
			array(
				1 => array( '2', '13', TeamNotifications::EVENT ),
				2 => array( '3', TeamNotifications::EVENT ),
				3 => array( '13' ),
			),
			Option::get( 'subscription_defaults', false, true, false )
		);
	}
}
