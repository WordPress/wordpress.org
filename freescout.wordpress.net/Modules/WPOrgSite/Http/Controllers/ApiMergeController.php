<?php
/**
 * Merges conversations through the API.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Http\Controllers;

use App\Conversation;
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

	use ApiRequests;

	/**
	 * Merges the conversation `mergeConversationId` into the conversation of the route.
	 *
	 * @param Request $request        Request.
	 * @param string  $conversation_id Conversation the other one is merged into: the route's `conversationId`.
	 * @return JsonResponse
	 */
	public function mergeConversations( Request $request, string $conversation_id ): JsonResponse {
		$api_key = $request->attributes->get( 'user_api_key' );
		$user    = self::acting_user( $request );

		if ( $user instanceof JsonResponse ) {
			return $user;
		}

		$merged_id = $request->input( 'mergeConversationId' );

		if ( ! self::is_id( $merged_id ) || ! self::is_id( $conversation_id ) ) {
			return self::error( 422, 'mergeConversationId parameter is required: the ID of the conversation to merge.', 'mergeConversationId' );
		}

		// Keys can be limited to some mailboxes. Checked on the conversations as the merge locked them, like the rest.
		$key_allows = null;
		if ( is_object( $api_key ) && method_exists( $api_key, 'isMailboxAllowed' ) ) {
			$key_allows = static function ( ?Conversation $into, ?Conversation $merged ) use ( $api_key ): ?array {
				foreach ( array( $into, $merged ) as $conversation ) {
					if ( $conversation && ! $api_key->isMailboxAllowed( $conversation->mailbox_id ) ) {
						return array( 403, 'This API key may not access this mailbox' );
					}
				}

				return null;
			};
		}

		$refusal = MergeConversations::merge( (int) $conversation_id, (int) $merged_id, $user, $key_allows );

		if ( null !== $refusal ) {
			return self::error( $refusal[0], $refusal[1] );
		}

		return response()->json(
			array(
				'conversationId'       => (int) $conversation_id,
				'mergedConversationId' => (int) $merged_id,
			)
		);
	}
}
