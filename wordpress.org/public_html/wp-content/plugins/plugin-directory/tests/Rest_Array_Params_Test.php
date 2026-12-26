<?php
/**
 * Tests that public routes reject array values for their string parameters.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;

/**
 * Covers the `query-plugins` and `blueprint.json` routes.
 *
 * @group api
 */
#[Group( 'api' )]
class Rest_Array_Params_Test extends TestCase {

	/**
	 * The plugin post under test.
	 *
	 * @var WP_Post|null
	 */
	private ?WP_Post $plugin = null;

	/**
	 * Creates a fresh REST server, which registers the routes.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		global $wp_rest_server;

		parent::setUp();

		$wp_rest_server = null;
		rest_get_server();
	}

	/**
	 * Removes the plugin fixture.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		global $wp_rest_server;

		if ( $this->plugin ) {
			wp_delete_post( $this->plugin->ID, true );
			$this->plugin = null;
		}

		$wp_rest_server = null;

		parent::tearDown();
	}

	/**
	 * String parameters of the `query-plugins` route.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_query_plugins_params(): array {
		return array(
			'browse'         => array( 'browse' ),
			'favorites_user' => array( 'favorites_user' ),
			's'              => array( 's' ),
			'author_name'    => array( 'author_name' ),
			'locale'         => array( 'locale' ),
			'block'          => array( 'block' ),
		);
	}

	/**
	 * An array is a bad request.
	 *
	 * @param string $param The parameter to send as an array.
	 * @return void
	 */
	#[DataProvider( 'data_query_plugins_params' )]
	public function test_query_plugins_rejects_array( string $param ): void {
		$response = $this->get( '/plugins/v1/query-plugins', array( $param => array( 'x' ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
	}

	/**
	 * The Plugins Info API passes scalars of any type, and a list of installed plugins.
	 *
	 * @return void
	 */
	public function test_query_plugins_accepts_plugins_api_params(): void {
		$response = $this->get(
			'/plugins/v1/query-plugins',
			array(
				's'      => 2048,
				'locale' => 'en_US',
			)
		);
		$this->assertSame( 200, $response->get_status() );

		$response = $this->get(
			'/plugins/v1/query-plugins',
			array(
				'browse'            => 'popular',
				'installed_plugins' => array( 'hello-dolly' ),
			)
		);
		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * String parameters of the `blueprint.json` route.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function data_blueprint_params(): array {
		return array(
			'lang'     => array( 'lang' ),
			'zip_hash' => array( 'zip_hash' ),
			'url_hash' => array( 'url_hash' ),
		);
	}

	/**
	 * An array is a bad request, and a string still works.
	 *
	 * @param string $param The parameter to send.
	 * @return void
	 */
	#[DataProvider( 'data_blueprint_params' )]
	public function test_blueprint_rejects_array( string $param ): void {
		$this->plugin = Plugin_Directory::create_plugin_post(
			array(
				'post_name'   => 'rest-array-params-' . str_replace( '_', '-', $param ),
				'post_title'  => 'REST Array Params Test Plugin',
				'post_status' => 'publish',
			)
		);
		$this->assertInstanceOf( WP_Post::class, $this->plugin );

		update_post_meta(
			$this->plugin->ID,
			'assets_blueprints',
			array( 'blueprint.json' => array( 'contents' => '{"landingPage":"/"}' ) )
		);

		$route = '/plugins/v1/plugin/' . $this->plugin->post_name . '/blueprint.json';

		$this->assertSame( 400, $this->get( $route, array( $param => array( 'x' ) ) )->get_status() );
		$this->assertSame( 200, $this->get( $route, array( $param => 'fr_FR' ) )->get_status() );
	}

	/**
	 * Dispatches a GET request.
	 *
	 * @param string $route  The route.
	 * @param array  $params The query parameters.
	 * @return WP_REST_Response The response.
	 */
	private function get( string $route, array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $params );

		return rest_do_request( $request );
	}
}
