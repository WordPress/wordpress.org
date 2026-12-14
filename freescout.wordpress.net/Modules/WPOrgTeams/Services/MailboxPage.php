<?php
/**
 * A mailbox's Permissions page, by team.
 *
 * @package WordPressdotorg\FreeScout\WPOrgTeams
 */

declare( strict_types = 1 );

namespace Modules\WPOrgTeams\Services;

use App\Mailbox;
use App\User;
use Illuminate\Support\Collection;

/**
 * What a mailbox's Permissions page shows: its teams with their members and access settings, who else has access, and
 * the administrators, who can be hidden from its Assign list.
 */
final class MailboxPage {

	/**
	 * The Teams module's icon for a team without one.
	 *
	 * @var string
	 */
	public const DEFAULT_ICON = 'th-large';

	/**
	 * The teams that have a mailbox, by name.
	 *
	 * @param Mailbox $mailbox Mailbox.
	 * @return Collection Teams.
	 */
	public static function teams( Mailbox $mailbox ): Collection {
		return Teams::all()->filter( static fn ( User $team ): bool => in_array( (int) $mailbox->id, Teams::mailbox_ids( $team ), true ) )->values();
	}

	/**
	 * The page's data.
	 *
	 * @param Mailbox $mailbox Mailbox.
	 * @param User    $viewer  Who's looking.
	 * @return array{mailbox: Mailbox, teams: array, outside: string[], admins: array}
	 */
	public static function data( Mailbox $mailbox, User $viewer ): array {
		$teams      = self::teams( $mailbox );
		$member_ids = $teams->flatMap( static fn ( User $team ): array => Teams::member_ids( $team ) )->unique()->all();
		$users      = User::nonDeleted()->whereKey( $member_ids )->get()->keyBy( 'id' );

		$rows = array();
		foreach ( $teams as $team ) {
			$members = User::sortUsers( $users->only( Teams::member_ids( $team ) )->values() );
			$icon    = (string) $team->photo_url;

			$rows[] = array(
				'id'       => (int) $team->id,
				'name'     => (string) $team->first_name,
				'icon'     => 1 === preg_match( '/^[a-z-]+$/', $icon ) ? $icon : self::DEFAULT_ICON,
				'members'  => $members->map( static fn ( User $member ): string => $member->getFullName() )->all(),
				'access'   => Teams::mailbox_access( $team )[ (int) $mailbox->id ] ?? array(),
				// Like core, which doesn't let them change their own settings.
				'editable' => $viewer->isAdmin() || ! in_array( (int) $viewer->id, Teams::member_ids( $team ), true ),
			);
		}

		// Robots, and users in no team yet who had access before.
		$outside = User::nonDeleted()
			->where( 'role', '!=', User::ROLE_ADMIN )
			->whereKeyNot( $member_ids )
			->whereIn( 'id', \DB::table( 'mailbox_user' )->where( 'mailbox_id', $mailbox->id )->select( 'user_id' ) )
			->get();

		$hidden = \DB::table( 'mailbox_user' )->where( 'mailbox_id', $mailbox->id )->where( 'hide', true )->pluck( 'user_id' )->map( 'intval' )->all();
		$admins = User::sortUsers( User::nonDeleted()->where( 'role', User::ROLE_ADMIN )->get() );

		return array(
			'mailbox' => $mailbox,
			'teams'   => $rows,
			'outside' => User::sortUsers( $outside )->map( static fn ( User $user ): string => $user->getFullName() )->all(),
			'admins'  => $admins->map(
				static fn ( User $admin ): array => array(
					'id'     => (int) $admin->id,
					'name'   => $admin->getFullName(),
					'hidden' => in_array( (int) $admin->id, $hidden, true ),
				)
			)->all(),
		);
	}

	/**
	 * Keeps the access settings of a team someone is in as they are when they save the page, unless they're an
	 * administrator: the page doesn't let them change those.
	 *
	 * @param Mailbox $mailbox  Mailbox.
	 * @param User    $by       Who saves.
	 * @param array   $managers The page's `managers` field.
	 * @return array The field, with their teams' current settings.
	 */
	public static function keep_own_teams( Mailbox $mailbox, User $by, array $managers ): array {
		if ( $by->isAdmin() ) {
			return $managers;
		}

		foreach ( self::teams( $mailbox ) as $team ) {
			if ( in_array( (int) $by->id, Teams::member_ids( $team ), true ) ) {
				$access                      = Teams::mailbox_access( $team )[ (int) $mailbox->id ] ?? array();
				$managers[ (int) $team->id ] = array( 'access' => array_combine( $access, $access ) );
			}
		}

		return $managers;
	}

	/**
	 * Keeps the access settings and hiding of the users the page doesn't list, which core would clear: robots, users
	 * in no team, and members, whose access settings come from their teams afterwards.
	 *
	 * @param Mailbox $mailbox  Mailbox.
	 * @param array   $managers The page's `managers` field.
	 * @return array The field, with those users' current settings.
	 */
	public static function keep_unlisted( Mailbox $mailbox, array $managers ): array {
		$rows = \DB::table( 'mailbox_user' )->where( 'mailbox_id', $mailbox->id )->get()->keyBy( 'user_id' );
		foreach ( User::query()->whereKey( $rows->keys()->all() )->where( 'role', '!=', User::ROLE_ADMIN )->get() as $user ) {
			if ( ! Teams::is_team( $user ) ) {
				$access                      = Teams::access_from_json( $rows[ $user->id ]->access );
				$managers[ (int) $user->id ] = array(
					'access' => array_combine( $access, $access ),
					'hide'   => (int) $rows[ $user->id ]->hide,
				);
			}
		}

		return $managers;
	}
}
