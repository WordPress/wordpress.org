<?php
/**
 * Mailbox access and user permissions from teams.
 *
 * @package WordPressdotorg\FreeScout\WPOrgTeams
 */

declare( strict_types = 1 );

namespace Modules\WPOrgTeams\Services;

use App\Mailbox;
use App\User;

/**
 * Gives users exactly the mailboxes, mailbox access settings, and user permissions their teams have.
 *
 * Core checks them on the user (`mailbox_user` rows and the `permissions` column) without a hook, so they're written
 * there. A member gets an access setting of a mailbox, like editing it, if any of their teams has it there. Permissions a team doesn't grant are left unset, so Manage » Settings' defaults for all users still apply.
 * "Can see only assigned conversations" isn't a team permission, and stays as it is.
 */
final class Access {

	/**
	 * Whether a user's access comes from their teams: everyone but administrators, robots, and deleted users.
	 *
	 * @param User $user User.
	 * @return bool
	 */
	public static function is_managed( User $user ): bool {
		return ! $user->isAdmin() && ! $user->isDeleted() && User::TYPE_ROBOT !== (int) $user->type;
	}

	/**
	 * What a user's teams grant.
	 *
	 * @param int $user_id User ID.
	 * @return array{mailbox_ids: int[], permissions: array, access: array<int, string[]>} Mailbox IDs, user permissions, and access settings by mailbox.
	 */
	public static function granted( int $user_id ): array {
		$permissions = array();
		$access      = array();
		foreach ( Teams::of_user( $user_id ) as $team ) {
			$permissions = array_merge( $permissions, Teams::permissions( $team ) );
			foreach ( Teams::mailbox_access( $team ) as $mailbox_id => $settings ) {
				$access[ $mailbox_id ] = array_merge( $access[ $mailbox_id ] ?? array(), $settings );
			}
		}

		ksort( $access );
		foreach ( $access as $mailbox_id => $settings ) {
			$access[ $mailbox_id ] = array_values( array_intersect( Mailbox::$access_permissions, $settings ) );
		}

		return array(
			'mailbox_ids' => array_keys( $access ),
			'permissions' => array_values( array_unique( $permissions, SORT_REGULAR ) ),
			'access'      => $access,
		);
	}

	/**
	 * Gives a user what their teams grant, and takes away what they don't.
	 *
	 * @param User $user User.
	 * @return void
	 */
	public static function apply( User $user ): void {
		// Locked, so a request that read the teams earlier can't write back access they no longer grant.
		\DB::transaction(
			static function () use ( $user ): void {
				$locked = User::query()->whereKey( $user->id )->lockForUpdate()->first();
				if ( $locked ) {
					self::update( $locked );
				}
			}
		);
	}

	/**
	 * Gives a user what their teams grant.
	 *
	 * @param User $user User, locked.
	 * @return void
	 */
	private static function update( User $user ): void {
		if ( ! self::is_managed( $user ) ) {
			return;
		}

		$granted = self::granted( (int) $user->id );
		$current = array_map( 'intval', $user->mailboxes()->pluck( 'mailboxes.id' )->all() );
		sort( $current );

		if ( $current !== $granted['mailbox_ids'] ) {
			// IDs only, so the settings of the mailboxes they keep, like muting one, stay.
			$user->mailboxes()->sync( $granted['mailbox_ids'] );
			$user->syncPersonalFolders( $granted['mailbox_ids'] );
			$user->clearWebsiteNotificationsCache();
		}

		$rows = \DB::table( 'mailbox_user' )->where( 'user_id', $user->id )->pluck( 'access', 'mailbox_id' );
		foreach ( $granted['access'] as $mailbox_id => $settings ) {
			if ( Teams::access_from_json( $rows[ $mailbox_id ] ?? null ) !== $settings ) {
				\DB::table( 'mailbox_user' )->where( 'user_id', $user->id )->where( 'mailbox_id', $mailbox_id )->update( array( 'access' => json_encode( $settings ) ) );
			}
		}

		$own         = is_array( $user->permissions ) ? $user->permissions : array();
		$permissions = $own;
		foreach ( User::getUserPermissionsList() as $permission ) {
			unset( $permissions[ $permission ] );
			if ( in_array( $permission, $granted['permissions'], true ) ) {
				$permissions[ $permission ] = 1;
			}
		}

		ksort( $own );
		ksort( $permissions );
		if ( $permissions !== $own ) {
			$user->permissions = $permissions;
			$user->save();
		}
	}

	/**
	 * The users with access to a mailbox, for its Permissions page: its teams and their members, instead of who was checked.
	 *
	 * @param int[] $user_ids   IDs the page sent, plus its teams, which the Teams module adds.
	 * @param int   $mailbox_id Mailbox ID.
	 * @return int[]
	 */
	public static function mailbox_user_ids( array $user_ids, int $mailbox_id ): array {
		$team_ids = array();
		$members  = array();
		$in_teams = array();
		foreach ( Teams::all() as $team ) {
			$in_teams = array_merge( $in_teams, Teams::member_ids( $team ) );
			if ( in_array( $mailbox_id, Teams::mailbox_ids( $team ), true ) ) {
				$team_ids[] = (int) $team->id;
				$members    = array_merge( $members, Teams::member_ids( $team ) );
			}
		}

		// The page lists no users, so robots and users in no team yet keep the access the mailbox gives them.
		$ids = User::nonDeleted()
			->whereIn( 'id', \DB::table( 'mailbox_user' )->where( 'mailbox_id', $mailbox_id )->select( 'user_id' ) )
			->get()
			->filter( static fn ( User $user ): bool => User::TYPE_ROBOT === (int) $user->type || ( self::is_managed( $user ) && ! in_array( (int) $user->id, $in_teams, true ) ) )
			->map( static fn ( User $user ): int => (int) $user->id )
			->values()
			->all();

		foreach ( User::query()->whereKey( array_map( 'intval', $user_ids ) )->get() as $user ) {
			if ( ! self::is_managed( $user ) ) {
				$ids[] = (int) $user->id;
			}
		}
		foreach ( User::query()->whereKey( array_unique( $members ) )->get() as $member ) {
			if ( self::is_managed( $member ) ) {
				$ids[] = (int) $member->id;
			}
		}

		return array_values( array_unique( array_merge( $ids, $team_ids ) ) );
	}
}
