<?php
/**
 * Tests for the Themes API response cache.
 *
 * phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress is not loaded, these are stand-ins.
 *
 * @package WordPressdotorg\API\Themes
 */

declare( strict_types = 1 );

namespace WordPressdotorg\API\Themes\Info\Tests;

use PHPUnit\Framework\TestCase;
use function WordPressdotorg\API\Themes\Info\cache_response;
use function WordPressdotorg\API\Themes\Info\get_response_cache_key;
use function WordPressdotorg\API\Themes\Info\send_cached_response;
use const WordPressdotorg\API\Themes\Info\CACHE_GROUP;
use const WordPressdotorg\API\Themes\Info\CACHE_MAX_BYTES;
use const WordPressdotorg\API\Themes\Info\KNOWN_FIELDS;

/**
 * Tests which requests and responses are cached.
 *
 * @group themes-api
 */
class Response_Cache_Test extends TestCase {

	/**
	 * Starts every test with an anonymous request, and with an object cache that has seen a theme change.
	 */
	protected function setUp(): void {
		parent::setUp();

		$_GET    = array();
		$_POST   = array();
		$_COOKIE = array();

		$_SERVER['HTTPS'] = 'on';

		$GLOBALS['test_is_ssl']        = true;
		$GLOBALS['test_cache_remote']  = array();
		$GLOBALS['wpdb']               = (object) array( 'last_error' => '' );
		$GLOBALS['EZSQL_ERROR']        = null;
		$GLOBALS['test_cache']         = array( 'posts' => array( 'last_changed' => '0.1 1' ) );
		$GLOBALS['test_headers']       = array();
		$GLOBALS['test_response_code'] = 200;
	}

	/**
	 * Returns the cache key for a request.
	 *
	 * @param string $action  The API action.
	 * @param array  $request The request.
	 * @param string $version The API version.
	 * @param string $format  The response format.
	 * @return string The cache key.
	 */
	private function key( $action, $request = array(), $version = '1.2', $format = 'json' ) {
		return get_response_cache_key( $version, $action, (object) $request, $format );
	}

	/**
	 * The requests that WordPress sends are cached.
	 *
	 * @dataProvider data_cacheable
	 *
	 * @param string $action  The API action.
	 * @param array  $request The request.
	 */
	public function test_cacheable( $action, $request ) {
		$this->assertStringStartsWith( "$action:", $this->key( $action, $request ) );
	}

	/**
	 * Requests that are cached.
	 *
	 * @return array[]
	 */
	public function data_cacheable() {
		return array(
			'theme'        => array(
				'theme_information',
				array(
					'slug'       => 'astra',
					'locale'     => 'de_DE',
					'wp_version' => '7.1',
					'fields'     => array( 'sections' => '1' ),
				),
			),
			'listing'      => array(
				'query_themes',
				array(
					'browse'   => 'popular',
					'page'     => '2',
					'per_page' => '100',
					'fields'   => 'tags,rating',
				),
			),
			'integers'     => array(
				'query_themes',
				array(
					'browse'   => 'new',
					'page'     => 1,
					'per_page' => 24,
				),
			),
			'tags'         => array( 'hot_tags', array( 'number' => '10' ) ),
			'feature list' => array( 'feature_list', array( 'wp_version' => '7.1' ) ),
			'no request'   => array( 'feature_list', array() ),
		);
	}

	/**
	 * Requests that are personal, open-ended, or not understood go to WordPress.
	 *
	 * @dataProvider data_not_cacheable
	 *
	 * @param string $action  The API action.
	 * @param array  $request The request.
	 */
	public function test_not_cacheable( $action, $request ) {
		$this->assertSame( '', $this->key( $action, $request ) );
	}

	/**
	 * Requests that are not cached.
	 *
	 * @return array[]
	 */
	public function data_not_cacheable() {
		return array(
			'favorites'       => array(
				'query_themes',
				array(
					'browse' => 'favorites',
					'user'   => 'matt',
				),
			),
			'user'            => array(
				'query_themes',
				array(
					'browse' => 'popular',
					'user'   => 'matt',
				),
			),
			'search'          => array( 'query_themes', array( 'search' => 'blog' ) ),
			'browse + search' => array(
				'query_themes',
				array(
					'browse' => 'popular',
					'search' => 'blog',
				),
			),
			'tag'             => array( 'query_themes', array( 'tag' => array( 'blog' ) ) ),
			'author'          => array( 'query_themes', array( 'author' => 'automattic' ) ),
			'no browse'       => array( 'query_themes', array() ),
			'array browse'    => array( 'query_themes', array( 'browse' => array( 'popular' ) ) ),
			'large page'      => array(
				'query_themes',
				array(
					'browse'   => 'popular',
					'per_page' => '999',
				),
			),
			'negative page'   => array(
				'query_themes',
				array(
					'browse' => 'popular',
					'page'   => '-1',
				),
			),
			'array page'      => array(
				'query_themes',
				array(
					'browse' => 'popular',
					'page'   => array( 1 ),
				),
			),
			'bulk'            => array( 'theme_information', array( 'slugs' => 'astra,neve' ) ),
			'unknown field'   => array(
				'theme_information',
				array(
					'slug' => 'astra',
					'foo'  => 'bar',
				),
			),
			'array locale'    => array(
				'theme_information',
				array(
					'slug'   => 'astra',
					'locale' => array( 'de_DE' ),
				),
			),
			'made-up locale'  => array(
				'theme_information',
				array(
					'slug'   => 'astra',
					'locale' => 'de_DE_foo',
				),
			),
			'long version'    => array( 'feature_list', array( 'wp_version' => '7.1-foo' ) ),
			'page zero'       => array(
				'query_themes',
				array(
					'browse' => 'popular',
					'page'   => '00',
				),
			),
			'signed page'     => array(
				'query_themes',
				array(
					'browse' => 'popular',
					'page'   => '+1',
				),
			),
			'bad locale'      => array(
				'theme_information',
				array(
					'slug'   => 'astra',
					'locale' => 'de/DE',
				),
			),
			'shops'           => array( 'get_commercial_shops', array( 'cache_buster' => '1' ) ),
		);
	}

	/**
	 * Older feature lists depend on the user agent, which is not in the key.
	 */
	public function test_feature_list_is_not_cached_for_older_versions() {
		$this->assertSame( '', $this->key( 'feature_list', array(), '1.0', 'php' ) );
		$this->assertSame( '', $this->key( 'feature_list', array(), '1.1' ) );
	}

	/**
	 * Visitors with cookies and requests with other parameters go to WordPress.
	 */
	public function test_cookies_and_unknown_parameters_are_not_cached() {
		$_GET = array(
			'action'   => 'hot_tags',
			'callback' => 'cb',
		);
		$this->assertNotSame( '', $this->key( 'hot_tags' ) );

		$_GET['foo'] = 'bar';
		$this->assertSame( '', $this->key( 'hot_tags' ) );

		$_GET    = array();
		$_COOKIE = array( 'wordpress_logged_in' => 'x' );
		$this->assertSame( '', $this->key( 'hot_tags' ) );
	}

	/**
	 * Everything that changes the response changes the key.
	 */
	public function test_key_covers_what_the_response_depends_on() {
		$request = array(
			'slug'   => 'astra',
			'locale' => 'de_DE',
		);

		$keys = array(
			$this->key( 'theme_information', $request ),
			$this->key( 'theme_information', array( 'locale' => 'fr_FR' ) + $request ),
			$this->key( 'theme_information', array( 'slug' => 'neve' ) + $request ),
			$this->key( 'theme_information', $request + array( 'fields' => 'versions' ) ),
			$this->key( 'theme_information', $request, '1.1' ),
			$this->key( 'theme_information', $request, '1.0', 'php' ),
			$this->key( 'feature_list', array( 'wp_version' => '5.0' ) ),
			$this->key( 'feature_list', array( 'wp_version' => '7.1' ) ),
		);

		$this->assertSame( $keys, array_unique( $keys ) );
	}

	/**
	 * Sites share an entry whatever their WordPress version and the order of their parameters.
	 */
	public function test_key_ignores_what_the_response_does_not_depend_on() {
		$this->assertSame(
			$this->key(
				'theme_information',
				array(
					'slug'       => 'astra',
					'locale'     => 'de_DE',
					'wp_version' => '7.1',
				)
			),
			$this->key(
				'theme_information',
				array(
					'wp_version' => '6.9',
					'locale'     => 'de_DE',
					'slug'       => 'astra',
				)
			)
		);
	}

	/**
	 * Requests that get the same response share an entry.
	 *
	 * @dataProvider data_equivalent_requests
	 *
	 * @param array $request_a A request.
	 * @param array $request_b A request that gets the same response.
	 */
	public function test_equivalent_requests_share_a_key( $request_a, $request_b ) {
		$browse = array( 'browse' => 'popular' );
		$key    = $this->key( 'query_themes', $request_a + $browse );

		$this->assertNotSame( '', $key );
		$this->assertSame( $key, $this->key( 'query_themes', $request_b + $browse ) );
	}

	/**
	 * Pairs of requests that get the same response.
	 *
	 * @return array[]
	 */
	public function data_equivalent_requests() {
		$list = array( 'fields' => array( 'tags', 'rating' ) );

		return array(
			'page'               => array( array( 'page' => 1 ), array( 'page' => '1' ) ),
			'page, zeros'        => array( array( 'page' => 10 ), array( 'page' => '010' ) ),
			'per page, zeros'    => array( array( 'per_page' => '24' ), array( 'per_page' => '0024' ) ),
			'null'               => array( array(), array( 'page' => null ) ),
			'list order'         => array( $list, array( 'fields' => array( 'rating', 'tags' ) ) ),
			'list keys'          => array(
				$list,
				array(
					'fields' => array(
						5 => 'tags',
						9 => 'rating',
					),
				),
			),
			'duplicates'         => array( $list, array( 'fields' => 'tags,rating,tags' ) ),
			'string'             => array( $list, array( 'fields' => ' tags , rating' ) ),
			'map of strings'     => array( $list, $this->fields( '1', 'TRUE' ) ),
			'map of integers'    => array( $list, $this->fields( 1, 1 ) ),
			'map of booleans'    => array( $list, $this->fields( true, true ) ),
			'false'              => array( $this->fields( false, 0 ), $this->fields( ' False ', '' ) ),
			'zero'               => array( $this->fields( false, false ), $this->fields( '0', '0' ) ),
			'fields without use' => array( array(), array( 'fields' => array( 'tested', 'num_ratings' ) ) ),
		);
	}

	/**
	 * Returns a request with a map of two fields.
	 *
	 * @param mixed $tags   The value for the tags.
	 * @param mixed $rating The value for the rating.
	 * @return array The request.
	 */
	private function fields( $tags, $rating ) {
		return array(
			'fields' => array(
				'tags'   => $tags,
				'rating' => $rating,
			),
		);
	}

	/**
	 * Turning a field off is not the same as leaving it out or turning it on.
	 */
	public function test_field_values_change_the_key() {
		$keys = array(
			$this->key( 'theme_information', array( 'slug' => 'astra' ) ),
			$this->key( 'theme_information', array( 'slug' => 'astra' ) + $this->fields( true, true ) ),
			$this->key( 'theme_information', array( 'slug' => 'astra' ) + $this->fields( true, false ) ),
			$this->key( 'theme_information', array( 'slug' => 'astra' ) + $this->fields( false, true ) ),
		);

		$this->assertSame( $keys, array_unique( $keys ) );
	}

	/**
	 * Callers cannot fill the cache with fields that they made up.
	 *
	 * @dataProvider data_unknown_fields
	 *
	 * @param mixed $fields The fields.
	 */
	public function test_unknown_fields_are_not_cached( $fields ) {
		$this->assertSame(
			'',
			$this->key(
				'theme_information',
				array(
					'slug'   => 'astra',
					'fields' => $fields,
				)
			)
		);
	}

	/**
	 * Fields that are not cached.
	 *
	 * @return array[]
	 */
	public function data_unknown_fields() {
		return array(
			'empty string'  => array( '' ),
			'empty list'    => array( array() ),
			'number'        => array( 1 ),
			'object'        => array( (object) array( 'tags' => true ) ),
			'unknown name'  => array( 'tags,foo' ),
			'unknown key'   => array( array( 'foo' => '1' ) ),
			'other case'    => array( 'Tags' ),
			'mixed keys'    => array( array( 'tags' => '1', 0 => 'rating' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			'other value'   => array( array( 'tags' => 'yes' ) ),
			'other number'  => array( array( 'tags' => 2 ) ),
			'null value'    => array( array( 'tags' => null ) ),
			'nested map'    => array( array( 'tags' => array( '1' ) ) ),
			'nested list'   => array( array( array( 'tags' ) ) ),
			'list of bools' => array( array( true, false ) ),
			'too many'      => array( array_fill( 0, 51, 'tags' ) ),
			'long string'   => array( str_repeat( 'tags,', 60 ) . 'tags' ),
		);
	}

	/**
	 * The known fields are the ones that the API reads.
	 */
	public function test_known_fields_match_the_api() {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file.
		$source = file_get_contents( dirname( __DIR__, 6 ) . '/wordpress.org/public_html/wp-content/plugins/theme-directory/class-themes-api.php' );

		preg_match_all( '/\$this->fields\[\s*\'(\w+)\'\s*\]/', $source, $matches );
		$fields = array_values( array_unique( $matches[1] ) );
		sort( $fields );

		$this->assertSame( $fields, KNOWN_FIELDS );
	}

	/**
	 * Saving a theme changes the key. Without a last change to go by, nothing is cached.
	 */
	public function test_key_changes_when_a_theme_is_saved() {
		$before = $this->key( 'hot_tags' );

		$GLOBALS['test_cache']['posts']['last_changed'] = '0.2 2';
		$this->assertNotSame( $before, $this->key( 'hot_tags' ) );

		$GLOBALS['test_cache'] = array();
		$this->assertSame( '', $this->key( 'hot_tags' ) );
	}

	/**
	 * Download links depend on the scheme, so only HTTPS requests are cached.
	 *
	 * @dataProvider data_schemes
	 *
	 * @param array $server    The server variables.
	 * @param bool  $cacheable Whether the request is cached.
	 */
	public function test_only_https_is_cached( $server, $cacheable ) {
		unset( $_SERVER['HTTPS'], $_SERVER['SERVER_PORT'], $_SERVER['HTTP_X_FORWARDED_PROTO'] );
		$_SERVER = $server + $_SERVER;

		$this->assertSame( $cacheable, '' !== $this->key( 'theme_information', array( 'slug' => 'astra' ) ) );
	}

	/**
	 * Server variables, and whether `is_ssl()` returns true for them.
	 *
	 * @return array[]
	 */
	public function data_schemes() {
		return array(
			'on'                => array( array( 'HTTPS' => 'on' ), true ),
			'upper case'        => array( array( 'HTTPS' => 'ON' ), true ),
			'one'               => array( array( 'HTTPS' => '1' ), true ),
			'port 443'          => array( array( 'SERVER_PORT' => '443' ), true ),
			'off'               => array( array( 'HTTPS' => 'off' ), false ),
			'empty'             => array( array( 'HTTPS' => '' ), false ),
			'off on port 443'   => array( array( 'HTTPS' => 'off', 'SERVER_PORT' => '443' ), false ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
			'port 80'           => array( array( 'SERVER_PORT' => '80' ), false ),
			'nothing'           => array( array(), false ),
			'header from proxy' => array( array( 'HTTP_X_FORWARDED_PROTO' => 'https' ), false ),
		);
	}

	/**
	 * Stores a response under a key.
	 *
	 * @param string   $key     The cache key.
	 * @param string[] $headers The headers that were added while making the response.
	 */
	private function store( $key, $headers = array() ) {
		cache_response( $key, (object) array( 'response' => array( 'a' ) ), '["a"]', $headers );
	}

	/**
	 * A response is not stored if WordPress does not see an HTTPS request.
	 */
	public function test_response_is_not_stored_if_wordpress_disagrees_on_the_scheme() {
		$GLOBALS['test_is_ssl'] = false;

		$this->store( $this->key( 'hot_tags' ) );
		$this->assertArrayNotHasKey( CACHE_GROUP, $GLOBALS['test_cache'] );
	}

	/**
	 * A response is not stored if a theme was saved while it was made, or if the key was made with
	 * the time of another site because the cache prefix was wrong.
	 */
	public function test_response_is_not_stored_if_the_last_change_differs() {
		$key = $this->key( 'hot_tags' );

		$GLOBALS['test_cache_remote']['posts']['last_changed'] = '0.2 2';

		$this->store( $key );
		$this->assertArrayNotHasKey( CACHE_GROUP, $GLOBALS['test_cache'] );
	}

	/**
	 * A cached response comes back with its body and headers.
	 */
	public function test_response_is_sent_from_the_cache() {
		$key = $this->key( 'hot_tags' );
		$this->assertFalse( send_cached_response( $key ) );

		$this->store( $key, array( 'Vary: accept' ) );

		$this->expectOutputString( '["a"]' );
		$this->assertTrue( send_cached_response( $key ) );
		$this->assertSame( array( array( 'Vary: accept', false ) ), $GLOBALS['test_headers'] );
	}

	/**
	 * Errors, empty results, database errors, large bodies, and cookies are not cached.
	 */
	public function test_responses_that_are_not_cached() {
		$api = (object) array( 'response' => array( 'a' ) );
		$key = $this->key( 'hot_tags' );

		cache_response( '', $api, 'body', array() );
		cache_response( $key, (object) array( 'response' => null ), 'null', array() );
		cache_response( $key, (object) array( 'response' => (object) array( 'error' => 'Theme not found' ) ), 'false', array() );

		$GLOBALS['test_response_code'] = 404;
		cache_response( $key, (object) array( 'response' => (object) array( 'error' => 'Theme not found' ) ), 'false', array() );
		$GLOBALS['test_response_code'] = 200;

		cache_response( $key, (object) array( 'response' => (object) array( 'themes' => array() ) ), '{}', array() );
		cache_response( $key, $api, false, array() );
		cache_response( $key, $api, str_repeat( 'a', CACHE_MAX_BYTES + 1 ), array() );
		cache_response( $key, $api, 'body', array( 'Set-Cookie: a=b' ) );
		cache_response( $key, $api, 'body', array( 'Access-Control-Allow-Origin: https://example.org' ) );

		$GLOBALS['test_response_code'] = 400;
		cache_response( $key, $api, 'body', array() );
		$GLOBALS['test_response_code'] = 200;

		$GLOBALS['wpdb']->last_error = 'Lost connection';
		cache_response( $key, $api, 'body', array() );
		$GLOBALS['wpdb']->last_error = '';

		// An earlier query failed, and a later one worked.
		$GLOBALS['EZSQL_ERROR'] = array( array( 'error_str' => 'Lost connection' ) );
		cache_response( $key, $api, 'body', array() );
		$GLOBALS['EZSQL_ERROR'] = null;

		$this->assertArrayNotHasKey( CACHE_GROUP, $GLOBALS['test_cache'] );

		cache_response( $key, $api, 'body', array() );
		$this->assertArrayHasKey( $key, $GLOBALS['test_cache'][ CACHE_GROUP ] );
	}
}
