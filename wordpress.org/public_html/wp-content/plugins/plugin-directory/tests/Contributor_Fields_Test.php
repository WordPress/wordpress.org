<?php
/**
 * Tests for the user data of plugin contributors.
 *
 * @package WordPressdotorg_Plugin_Directory
 */

/**
 * Tests the contributor fields in the REST API.
 *
 * @group rest-api
 */
class Contributor_Fields_Test extends WP_UnitTestCase {
	/**
	 * The contributor fields work with any `_fields`, for contributors with and without an account.
	 */
	public function test_fields_without_slug_and_name() {
		self::factory()->user->create(
			[
				'user_login'    => 'realuser',
				'user_nicename' => 'realuser',
				'display_name'  => 'Real User',
			]
		);
		$real = self::factory()->term->create(
			[
				'taxonomy' => 'plugin_contributors',
				'name'     => 'realuser',
				'slug'     => 'realuser',
			]
		);
		$gone = self::factory()->term->create(
			[
				'taxonomy' => 'plugin_contributors',
				'name'     => 'gone-user',
				'slug'     => 'gone-user',
			]
		);

		$this->assertSame( [ 'display_name' => 'Real User' ], $this->get_contributor( $real, 'display_name' ) );
		$this->assertSame( [ 'display_name' => 'gone-user' ], $this->get_contributor( $gone, 'display_name' ) );
		$this->assertSame(
			[
				'slug'    => 'gone-user',
				'avatar'  => '',
				'profile' => 'https://profiles.wordpress.org/gone-user/',
			],
			$this->get_contributor( $gone, 'slug,avatar,profile' )
		);

		$all = $this->get_contributor( $real );
		$this->assertSame( [ 'realuser', 'Real User' ], [ $all['name'], $all['display_name'] ] );
		$this->assertNotEmpty( $all['avatar'] );
	}

	/**
	 * Request a contributor.
	 *
	 * @param int    $term_id The contributor.
	 * @param string $fields  The `_fields` parameter.
	 * @return array
	 */
	private function get_contributor( $term_id, $fields = '' ) {
		$request = new WP_REST_Request( 'GET', '/wp/v2/plugin_contributors/' . $term_id );
		if ( $fields ) {
			$request->set_param( '_fields', $fields );
		}

		return rest_filter_response_fields( rest_do_request( $request ), rest_get_server(), $request )->get_data();
	}
}
