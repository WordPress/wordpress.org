<?php
/**
 * What the module's API endpoints share.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Http\Controllers;

use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The user an API request acts as, its IDs, and its errors, the way the API & Webhooks module has them.
 */
trait ApiRequests {

	/**
	 * The user a request acts as: a personal key's owner, or the user `byUser` names for the global key.
	 *
	 * A personal key may only send `byUser` with its owner's ID.
	 *
	 * @param Request $request Request.
	 * @return User|JsonResponse The user, or the error to answer.
	 */
	private static function acting_user( Request $request ): User|JsonResponse {
		$api_key = $request->attributes->get( 'user_api_key' );
		$by_user = $request->input( 'byUser' );

		if ( is_object( $api_key ) && $api_key->user instanceof User ) {
			if ( ! empty( $by_user ) && (int) $by_user !== (int) $api_key->user->id ) {
				return self::error( 403, 'Personal API key can act only as its owner' );
			}

			return $api_key->user;
		}

		if ( empty( $by_user ) ) {
			return self::error( 422, 'byUser parameter is required.', 'byUser' );
		}

		$user = self::is_id( $by_user ) ? User::find( (int) $by_user ) : null;

		return $user ?? self::error( 422, 'User not found.', 'byUser' );
	}

	/**
	 * Whether a value is a conversation's or a user's ID: a plain positive integer.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	private static function is_id( mixed $value ): bool {
		return ( is_int( $value ) && $value > 0 ) || ( is_string( $value ) && ctype_digit( $value ) && (int) $value > 0 );
	}

	/**
	 * An error, in the shape of the API & Webhooks module's.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $message Message.
	 * @param string $path    Parameter the error is about, if any.
	 * @return JsonResponse
	 */
	private static function error( int $status, string $message, string $path = '' ): JsonResponse {
		$errors = '' === $path ? array() : array(
			array(
				'path'    => $path,
				'message' => $message,
			),
		);

		return response()->json(
			array(
				'message'   => $message,
				'_embedded' => array( 'errors' => $errors ),
			),
			$status
		);
	}
}
