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

/**
 * Covers the team row's filter and the migration that starts it.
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
	 * A "my" notification about a team's conversation goes out only in the media of the subscriber's team row.
	 *
	 * @dataProvider data_notifications
	 *
	 * @param string $assignee   Who the conversation is assigned to: 'team' or 'user'.
	 * @param int    $event      The subscription's event.
	 * @param int    $medium     The subscription's medium.
	 * @param bool   $filter_out Whether the notification is left out.
	 * @return void
	 */
	public function test_team_row_gates_team_conversations( string $assignee, int $event, int $medium, bool $filter_out ): void {
		$user = $this->create_user( User::ROLE_USER );
		Subscription::saveFromArray( array( Subscription::MEDIUM_EMAIL => array( TeamNotifications::EVENT ) ), $user->id );

		$team = factory( User::class )->create(
			array(
				'last_name' => Teams::LAST_NAME,
				'email'     => Teams::EMAIL_PREFIX . '1@example.org',
				'status'    => User::STATUS_DELETED,
				'type'      => User::TYPE_ROBOT,
			)
		);

		$conversation          = $this->create_conversation( $this->create_mailbox(), $this->create_sender() );
		$conversation->user_id = 'team' === $assignee ? $team->id : $user->id;
		$conversation->save();
		$thread = $this->create_thread( $conversation, Thread::TYPE_CUSTOMER, 'Hello', null, '2026-12-14 10:00:00' );

		$subscription = new Subscription(
			array(
				'user_id' => $user->id,
				'medium'  => $medium,
				'event'   => $event,
			)
		);

		$this->assertSame( $filter_out, \Eventy::filter( 'subscription.filter_out', false, $subscription, $thread ) );
	}

	/**
	 * Notifications, with whether they're left out, for a user whose team row has email only.
	 *
	 * @return array
	 */
	public function data_notifications(): array {
		return array(
			'team conversation, in the team row'      => array( 'team', Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME, Subscription::MEDIUM_EMAIL, false ),
			'reply to a team conversation, not in it' => array( 'team', Subscription::EVENT_CUSTOMER_REPLIED_TO_MY, Subscription::MEDIUM_BROWSER, true ),
			'the user’s own conversation'             => array( 'user', Subscription::EVENT_CONVERSATION_ASSIGNED_TO_ME, Subscription::MEDIUM_BROWSER, false ),
			'followed team conversation'              => array( 'team', Subscription::EVENT_FOLLOWED_CONVERSATION_UPDATED, Subscription::MEDIUM_BROWSER, false ),
		);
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
