<?php
/**
 * Assigns conversations through the API.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Http\Controllers;

use App\Conversation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\WPOrgSite\Services\AssignConversation;

/**
 * `POST /api/conversations/{conversationId}/assign`, which takes the teams the API & Webhooks module's `assignTo`
 * refuses.
 *
 * Authenticated by that module's API keys, which its routes' middleware checks. A personal key acts as its
 * owner, and the global key as the user `byUser` names.
 */
final class ApiAssignController extends Controller {

	use ApiRequests;

	/**
	 * Assigns the conversation of the route to `assignTo`.
	 *
	 * @param Request $request         Request.
	 * @param string  $conversation_id Conversation to assign: the route's `conversationId`.
	 * @return JsonResponse
	 */
	public function assignConversation( Request $request, string $conversation_id ): JsonResponse {
		$api_key = $request->attributes->get( 'user_api_key' );
		$user    = self::acting_user( $request );

		if ( $user instanceof JsonResponse ) {
			return $user;
		}

		$assignee_id = $request->input( 'assignTo' );

		if ( ! self::is_id( $assignee_id ) || ! self::is_id( $conversation_id ) ) {
			return self::error( 422, 'assignTo parameter is required: the ID of the user or team to assign the conversation to.', 'assignTo' );
		}

		// Keys can be limited to some mailboxes.
		$key_allows = null;
		if ( is_object( $api_key ) && method_exists( $api_key, 'isMailboxAllowed' ) ) {
			$key_allows = static function ( Conversation $conversation ) use ( $api_key ): ?array {
				return $api_key->isMailboxAllowed( $conversation->mailbox_id ) ? null : array( 403, 'This API key may not access this mailbox' );
			};
		}

		$refusal = AssignConversation::assign( (int) $conversation_id, (int) $assignee_id, $user, $key_allows );

		if ( null !== $refusal ) {
			return self::error( $refusal[0], $refusal[1], $refusal[2] ?? '' );
		}

		return response()->json(
			array(
				'conversationId' => (int) $conversation_id,
				'assignTo'       => (int) $assignee_id,
			)
		);
	}
}
