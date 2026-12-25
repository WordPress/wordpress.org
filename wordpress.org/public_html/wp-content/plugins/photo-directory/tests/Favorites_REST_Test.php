<?php
/**
 * Tests the arguments accepted by the favorites REST API routes.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use WordPressdotorg\Photo_Directory\Favorites;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/**
 * Tests for the `photos/v1` favorites routes.
 *
 * @group photo-directory
 */
#[Group( 'photo-directory' )]
class Favorites_REST_Test extends WP_UnitTestCase {

	/**
	 * Favoriting works the same whichever way the value is encoded.
	 *
	 * @param array $params        Request parameters.
	 * @param bool  $as_json       Whether to send the parameters as JSON.
	 * @param bool  $was_favorited Whether the photo is a favorite before the request.
	 * @param bool  $is_favorited  Whether the photo should be a favorite after the request.
	 * @param int   $status        Expected response status.
	 */
	#[DataProvider( 'data_favorite_requests' )]
	public function test_favorite_request( array $params, bool $as_json, bool $was_favorited, bool $is_favorited, int $status = 200 ): void {
		$user_id = self::factory()->user->create();
		$post_id = Helpers::create_photo( [ 'post_status' => 'publish' ] );

		if ( $was_favorited ) {
			Favorites::favorite_photo( $post_id, $user_id );
		}

		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( 'POST', '/photos/v1/photo/' . get_post_field( 'post_name', $post_id ) . '/favorite' );
		if ( $as_json ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $params ) );
		} else {
			$request->set_query_params( $params );
		}

		// The route sends a `Location` header, which PHPUnit's own output prevents.
		$response = @rest_do_request( $request ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( $is_favorited, Favorites::is_favorited_photo( $post_id, $user_id ) );
	}

	/**
	 * Provides favorite and unfavorite requests.
	 *
	 * @return array[]
	 */
	public static function data_favorite_requests(): array {
		return [
			'favorite link'          => [ [ 'favorite' => '1' ], false, false, true ],
			'unfavorite link'        => [ [ 'unfavorite' => '1' ], false, true, false ],
			'favorite JSON number'   => [ [ 'favorite' => 1 ], true, true, true ],
			'favorite JSON boolean'  => [ [ 'favorite' => true ], true, false, true ],
			'unfavorite JSON number' => [ [ 'unfavorite' => 1 ], true, true, false ],
			'unfavorite JSON false'  => [ [ 'unfavorite' => false ], true, true, true ],
			'unfavorite zero'        => [ [ 'unfavorite' => '0' ], false, true, true ],
			'favorite zero'          => [ [ 'favorite' => '0' ], false, true, false ],
			'favorite invalid'       => [ [ 'favorite' => '2' ], false, true, true, 400 ],
		];
	}

	/**
	 * The public list of a user's favorites can't be requested without a limit.
	 *
	 * @param string $query  Query string.
	 * @param int    $status Expected response status.
	 */
	#[DataProvider( 'data_list_requests' )]
	public function test_list_request( string $query, int $status ): void {
		$user    = self::factory()->user->create_and_get();
		$request = new WP_REST_Request( 'GET', '/photos/v1/user/' . $user->user_nicename . '/favorites' );
		$request->set_query_params( wp_parse_args( $query ) );

		$this->assertSame( $status, rest_do_request( $request )->get_status() );
	}

	/**
	 * Provides list requests and their expected response status.
	 *
	 * @return array[]
	 */
	public static function data_list_requests(): array {
		return [
			'defaults'      => [ '', 200 ],
			'largest page'  => [ 'posts_per_page=100&page=2', 200 ],
			'unlimited'     => [ 'posts_per_page=-1', 400 ],
			'over maximum'  => [ 'posts_per_page=101', 400 ], // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Rejected by the route.
			'zero per page' => [ 'posts_per_page=0', 400 ],
			'negative page' => [ 'page=-1', 400 ],
			'not a number'  => [ 'posts_per_page=all', 400 ],
		];
	}
}
