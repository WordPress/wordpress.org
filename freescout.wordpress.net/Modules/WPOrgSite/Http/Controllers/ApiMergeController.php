<?php
/**
 * Merges conversations through the API.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Http\Controllers;

use App\Conversation;
use App\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\WPOrgSite\Services\MergeConversations;

/**
 * `POST /api/conversations/{conversationId}/merge`, which the API & Webhooks module doesn't have.
 *
 * Authenticated by that module's API keys, which its routes' middleware checks. A personal key acts as its
 * owner, and the global key as the user `byUser` names.
 */
final class ApiMergeController extends Controller {

	/**
	 * Merges the conversation `mergeConversationId` into the conversation of the route.
	 *
	 * @param Request $request        Request.
	 * @param string  $conversation_id Conversation the other one is merged into: the route's `conversationId`.
	 * @return JsonResponse
	 */
	public function mergeConversations( Request $request, string $conversation_id ): JsonResponse {
		$api_key = $request->attributes->get( 'user_api_key' );
		$by_user = $request->input( 'byUser' );

		if ( is_object( $api_key ) && $api_key->user instanceof User ) {
			if ( ! empty( $by_user ) && (int) $by_user !== (int) $api_key->user->id ) {
				return self::error( 403, 'Personal API key can act only as its owner' );
			}

			$user = $api_key->user;
		} else {
			if ( empty( $by_user ) ) {
				return self::error( 422, 'byUser parameter is required.', 'byUser' );
			}

			$user = self::is_id( $by_user ) ? User::find( (int) $by_user ) : null;

			if ( ! $user ) {
				return self::error( 422, 'User not found.', 'byUser' );
			}
		}

		$merged_id = $request->input( 'mergeConversationId' );

		if ( ! self::is_id( $merged_id ) || ! self::is_id( $conversation_id ) ) {
			return self::error( 422, 'mergeConversationId parameter is required: the ID of the conversation to merge.', 'mergeConversationId' );
		}

		$into   = Conversation::find( (int) $conversation_id );
		$merged = Conversation::find( (int) $merged_id );

		// Keys can be limited to some mailboxes.
		if ( is_object( $api_key ) && method_exists( $api_key, 'isMailboxAllowed' ) ) {
			foreach ( array( $into, $merged ) as $conversation ) {
				if ( $conversation && ! $api_key->isMailboxAllowed( $conversation->mailbox_id ) ) {
					return self::error( 403, 'This API key may not access this mailbox' );
				}
			}
		}

		$refusal = MergeConversations::refusal( $into, $merged, $user );

		if ( null !== $refusal ) {
			return self::error( $refusal[0], $refusal[1] );
		}

		if ( ! MergeConversations::merge( $into, $merged, $user ) ) {
			return self::error( 422, 'The conversations could not be merged' );
		}

		return response()->json(
			array(
				'conversationId'       => (int) $into->id,
				'mergedConversationId' => (int) $merged->id,
			)
		);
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
