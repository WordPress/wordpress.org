<?php
/**
 * Tests for the bulk pre-translation with DeepL.
 *
 * @package wporg-gp-bulk-pretranslations
 */

namespace WordPressdotorg\GlotPress\Bulk_Pretranslations\Tests;

use GP;
use GP_UnitTestCase;
use WordPressdotorg\GlotPress\Bulk_Pretranslations\Deepl;
use WordPressdotorg\GlotPress\Bulk_Pretranslations\Plugin;
use WP_Error;

/**
 * Runs the bulk action against a mocked DeepL and checks the requests and what is stored.
 */
class Deepl_Bulk_Test extends GP_UnitTestCase {
	/**
	 * The translation set the strings are translated in.
	 *
	 * @var \GP_Translation_Set
	 */
	private $set;

	/**
	 * The strings of each request sent to DeepL.
	 *
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * The arguments and URL of the last request sent to DeepL.
	 *
	 * @var array
	 */
	private $last_request = array();

	/**
	 * The last notice.
	 *
	 * @var string
	 */
	private $notice = '';

	/**
	 * Returns the response for a request, given its strings and its position. Defaults to translating them.
	 *
	 * @var callable|null
	 */
	private $respond = null;

	/**
	 * Sets up an approver with a DeepL key, and the DeepL mock.
	 */
	public function setUp(): void {
		parent::setUp();

		$GLOBALS['wporg_gp_bulk_pretranslations_waits'] = array();

		$this->factory->locale->create( array( 'slug' => 'de' ) );
		$this->factory->locale->create( array( 'slug' => 'mk' ) );
		$this->set = $this->factory->translation_set->create_with_project( array( 'locale' => 'de' ) );

		$this->set_admin_user_as_current();
		update_user_option( get_current_user_id(), 'gp_default_sort', array( 'deepl_api_key' => 'key' ) );
		$_SERVER['REQUEST_URI'] = '/projects/p/de/default/-bulk/';

		update_user_option( get_current_user_id(), 'gp_external_translations', array( 'deepl_chars_used' => 0 ) );
		add_filter( 'pre_http_request', array( $this, 'mock_deepl' ), 10, 3 );
		add_filter(
			'gp_set_cookie',
			function ( $args ) {
				$this->notice = $args[1];
				return false;
			}
		);
	}

	/**
	 * Restore the PHPUnit 9 API that Core's expectDeprecated() relies on.
	 *
	 * @return array[]
	 */
	public function getAnnotations(): array {
		return array(
			'class'  => array(),
			'method' => array(),
		);
	}

	/**
	 * Answers the requests to DeepL.
	 *
	 * @param mixed  $response The response.
	 * @param array  $args     The request arguments.
	 * @param string $url      The URL.
	 *
	 * @return array|WP_Error
	 */
	public function mock_deepl( $response, $args, $url ) {
		$strings            = json_decode( $args['body'], true )['text'];
		$this->last_request = $args + array( 'url' => $url );
		$this->requests[]   = $strings;

		return $this->respond ? ( $this->respond )( $strings, count( $this->requests ) ) : $this->translated( $strings );
	}

	/**
	 * Builds a successful DeepL response.
	 *
	 * @param string[] $strings The strings.
	 *
	 * @return array
	 */
	private function translated( array $strings ): array {
		$translations = array();
		foreach ( $strings as $string ) {
			$translations[] = array( 'text' => "de: $string" );
		}

		return $this->response( 200, array( 'translations' => $translations ) );
	}

	/**
	 * Builds a DeepL response.
	 *
	 * @param int   $code The status code.
	 * @param mixed $body The body, to be JSON encoded.
	 *
	 * @return array
	 */
	private function response( int $code, $body = array() ): array {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( $body ),
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Creates originals.
	 *
	 * @param int    $count  The number of originals.
	 * @param string $suffix Text to add to each of them.
	 *
	 * @return string[] The singulars, keyed by original ID.
	 */
	private function create_originals( int $count, string $suffix = '' ): array {
		$originals = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$original                   = $this->factory->original->create(
				array(
					'project_id' => $this->set->project_id,
					'singular'   => "Größe <b>%$i\$s</b> \"$i\"$suffix",
				)
			);
			$originals[ $original->id ] = $original->singular;
		}

		return $originals;
	}

	/**
	 * Runs the bulk action.
	 *
	 * @param array $row_ids The selected rows.
	 */
	private function run_bulk_action( array $row_ids ): void {
		$project = GP::$project->get( $this->set->project_id );
		$bulk    = array(
			'action'  => 'bulk-pretranslation-deepl',
			'row-ids' => array_map( 'strval', $row_ids ),
		);
		Plugin::get_instance()->store_pretanslations( $project, \GP_Locales::by_slug( $this->set->locale ), $this->set, $bulk );
	}

	/**
	 * Gets the stored translations.
	 *
	 * @return string[] The translations, keyed by original ID.
	 */
	private function get_stored(): array {
		$stored = array();
		foreach ( GP::$translation->find_many( array( 'translation_set_id' => $this->set->id ), 'original_id ASC' ) as $translation ) {
			$this->assertSame( 'waiting', $translation->status );
			$this->assertSame( get_current_user_id(), (int) $translation->user_id );
			$stored[ $translation->original_id ] = $translation->translation_0;
		}

		return $stored;
	}

	/**
	 * Gets what should be stored for some originals.
	 *
	 * @param string[] $originals The singulars, keyed by original ID.
	 *
	 * @return string[]
	 */
	private function get_expected( array $originals ): array {
		return array_map( fn( $singular ) => "de: $singular", $originals );
	}

	/**
	 * Checks the character counter of the user.
	 *
	 * @param string[] $strings The strings that should have been counted.
	 */
	private function assert_chars_used( array $strings ): void {
		$this->assertSame( mb_strlen( implode( '', $strings ) ), get_user_option( 'gp_external_translations' )['deepl_chars_used'] );
	}

	/**
	 * Strings are sent 50 at a time, and each one gets its own translation.
	 */
	public function test_strings_are_sent_in_batches() {
		$originals = $this->create_originals( 51 );
		$this->run_bulk_action( array_keys( $originals ) );

		$this->assertSame( array_chunk( array_values( $originals ), 50 ), $this->requests );
		$this->assertSame( $this->get_expected( $originals ), $this->get_stored() );
		$this->assert_chars_used( $originals );
		$this->assertStringContainsString( '51 pretranslations were added.', $this->notice );
	}

	/**
	 * The request has the same URL, key, language and formality as the one for a single string.
	 */
	public function test_request_arguments() {
		update_user_option(
			get_current_user_id(),
			'gp_default_sort',
			array(
				'deepl_api_key'     => 'key',
				'deepl_use_api_pro' => true,
			)
		);
		$originals = $this->create_originals( 2 );

		$this->run_bulk_action( array_keys( $originals ) );
		$batch = $this->last_request;
		GP::$translation->delete_many( array( 'translation_set_id' => $this->set->id ) );
		$id         = array_key_first( $originals );
		$suggestion = ( new Deepl() )->get_suggestion_0( $id, \GP_Locales::by_slug( 'de' ), $this->set );
		$single     = $this->last_request;

		$this->assertSame( "de: $originals[$id]", $suggestion );
		$this->assertSame( 'https://api.deepl.com/v2/translate', $batch['url'] );
		$this->assertSame( 'DeepL-Auth-Key key', $batch['headers']['Authorization'] );
		$this->assertSame(
			array(
				'text'        => array_values( $originals ),
				'target_lang' => 'DE',
				'formality'   => 'prefer_less',
			),
			json_decode( $batch['body'], true )
		);
		$this->assertSame( $single['url'], $batch['url'] );
		$this->assertSame( $single['headers'], $batch['headers'] );
	}

	/**
	 * Plurals, translated strings, repeated rows and rows with a translation are not sent. Rows without a translation are counted.
	 */
	public function test_skipped_strings() {
		$originals  = $this->create_originals( 3 );
		$ids        = array_keys( $originals );
		$plural     = $this->factory->original->create(
			array(
				'project_id' => $this->set->project_id,
				'singular'   => 'One',
				'plural'     => 'Many',
			)
		);
		$translated = $this->factory->translation->create(
			array(
				'original_id'        => $ids[1],
				'translation_set_id' => $this->set->id,
				'translation_0'      => 'Existing',
				'status'             => 'waiting',
				'user_id'            => get_current_user_id(),
			)
		);
		$this->run_bulk_action( array( $ids[0], $plural->id, $ids[1], "$ids[1]-$translated->id", $ids[2], $ids[0] ) );

		$this->assertSame( array( array( $originals[ $ids[0] ], $originals[ $ids[2] ] ) ), $this->requests );
		$expected            = $this->get_expected( $originals );
		$expected[ $ids[1] ] = 'Existing';
		$this->assertSame( $expected, $this->get_stored() );
		$this->assert_chars_used( array( ...$originals, 'One', $originals[ $ids[0] ] ) );
	}

	/**
	 * Without a key or for a locale that DeepL doesn't have, nothing is sent.
	 */
	public function test_nothing_is_sent_without_key_or_locale() {
		$originals = $this->create_originals( 3 );

		update_user_option( get_current_user_id(), 'gp_default_sort', array( 'deepl_api_key' => ' ' ) );
		$this->run_bulk_action( array_keys( $originals ) );

		update_user_option( get_current_user_id(), 'gp_default_sort', array( 'deepl_api_key' => 'key' ) );
		$this->set->locale = 'mk';
		$this->run_bulk_action( array_keys( $originals ) );

		$this->assertSame( array(), $this->requests );
		$this->assertSame( array(), $this->get_stored() );
	}

	/**
	 * Requests stay well below the size DeepL accepts, and a string over the limit is sent alone.
	 */
	public function test_long_strings_are_split_by_size() {
		$originals = $this->create_originals( 10, str_repeat( ' é', 1000 ) );
		$originals = $originals + $this->create_originals( 1, str_repeat( 'x', 40 * KB_IN_BYTES ) );
		$this->run_bulk_action( array_keys( $originals ) );

		$this->assertSame( array( 4, 4, 2, 1 ), array_map( 'count', $this->requests ) );
		$this->assertSame( $this->get_expected( $originals ), $this->get_stored() );
	}

	/**
	 * A batch that fails for its own reasons is sent again string by string, so only the bad string is lost.
	 *
	 * @dataProvider data_rejected_batches
	 *
	 * @param callable $reject Returns the response for a batch.
	 */
	public function test_rejected_batch_falls_back_to_single_strings( callable $reject ) {
		$originals     = $this->create_originals( 60 );
		$bad           = array_slice( $originals, 1, 2, true );
		$this->respond = fn( $strings ) => array_intersect( $strings, $bad ) ? $reject( $this, $strings ) : $this->translated( $strings );
		$this->run_bulk_action( array_keys( $originals ) );

		// One failed batch, then one request per string.
		$this->assertCount( 61, $this->requests );
		$this->assertSame( $this->get_expected( array_diff_key( $originals, $bad ) ), $this->get_stored() );
		$this->assert_chars_used( $originals );
	}

	/**
	 * Responses that are about the request and not about the service.
	 *
	 * @return array[]
	 */
	public static function data_rejected_batches(): array {
		return array(
			'bad request'      => array( fn( $test ) => $test->response( 400 ) ),
			'too large'        => array( fn( $test ) => $test->response( 413 ) ),
			'not JSON'         => array( fn( $test ) => array( 'body' => '<html>' ) + $test->response( 200 ) ),
			'no translations'  => array( fn( $test ) => $test->response( 200, array( 'translations' => null ) ) ),
			'one too few'      => array( fn( $test, $strings ) => $test->translated( array_slice( $strings, 1 ) ) ),
			'one too many'     => array( fn( $test, $strings ) => $test->translated( array( ...$strings, 'x' ) ) ),
			'one without text' => array(
				fn( $test, $strings ) => $test->response( 200, array( 'translations' => array_fill( 0, count( $strings ), array() ) ) ),
			),
		);
	}

	/**
	 * When DeepL stays unavailable or refuses to serve the user, the action stops and later rows are not counted.
	 *
	 * @dataProvider data_unavailable
	 *
	 * @param int   $code     The status code, or 0 for a connection error.
	 * @param int[] $requests The number of strings in each request.
	 * @param int[] $waits    The seconds waited between requests.
	 */
	public function test_stops_when_deepl_is_unavailable( int $code, array $requests, array $waits ) {
		$originals     = $this->create_originals( 160 );
		$this->respond = fn( $strings, $position ) => 1 === $position
			? $this->translated( $strings )
			: ( $code ? $this->response( $code ) : new WP_Error( 'http_request_failed' ) );
		$this->run_bulk_action( array_keys( $originals ) );

		$this->assertSame( $requests, array_map( 'count', $this->requests ) );
		$this->assertSame( $waits, $GLOBALS['wporg_gp_bulk_pretranslations_waits'] );
		$this->assertSame( $this->get_expected( array_slice( $originals, 0, 50, true ) ), $this->get_stored() );
		$this->assert_chars_used( array_slice( $originals, 0, 100 ) );
	}

	/**
	 * Failures of the service.
	 *
	 * @return array[]
	 */
	public static function data_unavailable(): array {
		return array(
			'connection error'  => array( 0, array( 50, 50, 1, 1, 1 ), array() ),
			'wrong key'         => array( 403, array( 50, 50, 1 ), array() ),
			'too many requests' => array( 429, array( 50, 50, 50, 50, 50 ), array( 1, 2, 4 ) ),
			'quota exceeded'    => array( 456, array( 50, 50, 1 ), array() ),
			'server error'      => array( 500, array( 50, 50, 50, 50, 50 ), array( 1, 2, 4 ) ),
		);
	}

	/**
	 * A short outage or rate limit loses no strings, and the next strings are sent in batches again.
	 */
	public function test_temporary_failure() {
		$originals     = $this->create_originals( 60 );
		$this->respond = fn( $strings, $position ) => $position <= 3 ? $this->response( 429 ) : $this->translated( $strings );
		$this->run_bulk_action( array_keys( $originals ) );

		$this->assertSame( array( 50, 50, 50, 50, 10 ), array_map( 'count', $this->requests ) );
		$this->assertSame( array( 1, 2, 4 ), $GLOBALS['wporg_gp_bulk_pretranslations_waits'] );
		$this->assertSame( $this->get_expected( $originals ), $this->get_stored() );
		$this->assert_chars_used( $originals );
	}

	/**
	 * A failure never costs more requests than there are rows.
	 */
	public function test_requests_are_limited_to_the_number_of_rows() {
		$this->respond = fn() => new WP_Error( 'http_request_failed' );
		$this->run_bulk_action( array_keys( $this->create_originals( 1 ) ) );
		$this->assertCount( 1, $this->requests );

		$this->run_bulk_action( array_keys( $this->create_originals( 2 ) ) );
		$this->assertCount( 3, $this->requests );
	}

	/**
	 * After a batch without a response, the strings that work one by one are stored.
	 */
	public function test_slow_batch_falls_back_to_single_strings() {
		$originals     = $this->create_originals( 5 );
		$this->respond = fn( $strings ) => count( $strings ) > 1 ? new WP_Error( 'http_request_failed' ) : $this->translated( $strings );
		$this->run_bulk_action( array_keys( $originals ) );

		$this->assertSame( array( 5, 1, 1, 1, 1, 1 ), array_map( 'count', $this->requests ) );
		$this->assertSame( $this->get_expected( $originals ), $this->get_stored() );
	}

	/**
	 * With room for some strings in the quota, those are stored.
	 */
	public function test_quota_with_room_for_some_strings() {
		$originals     = $this->create_originals( 10 );
		$this->respond = fn( $strings, $position ) => count( $strings ) > 1 || $position > 4 ? $this->response( 456 ) : $this->translated( $strings );
		$this->run_bulk_action( array_keys( $originals ) );

		$this->assertSame( array( 10, 1, 1, 1, 1 ), array_map( 'count', $this->requests ) );
		$this->assertSame( $this->get_expected( array_slice( $originals, 0, 3, true ) ), $this->get_stored() );
	}

	/**
	 * A string that someone translates during the request doesn't get another translation.
	 */
	public function test_string_translated_during_the_request() {
		$originals     = $this->create_originals( 3 );
		$translated    = array_keys( $originals )[1];
		$this->respond = function ( $strings ) use ( $translated ) {
			$this->factory->translation->create(
				array(
					'original_id'        => $translated,
					'translation_set_id' => $this->set->id,
					'translation_0'      => 'Someone else',
					'status'             => 'waiting',
					'user_id'            => get_current_user_id(),
				)
			);
			return $this->translated( $strings );
		};
		$this->run_bulk_action( array_keys( $originals ) );

		$this->assertSame( 3, count( GP::$translation->find_many( array( 'translation_set_id' => $this->set->id ) ) ) );
		$this->assertSame( array_replace( $this->get_expected( $originals ), array( $translated => 'Someone else' ) ), $this->get_stored() );
	}

	/**
	 * The strings of a batch are stored before the next batch is requested.
	 */
	public function test_batches_are_stored_as_they_arrive() {
		$originals     = $this->create_originals( 60 );
		$stored        = array();
		$this->respond = function ( $strings ) use ( &$stored ) {
			$stored[] = count( $this->get_stored() );
			return $this->translated( $strings );
		};
		$this->run_bulk_action( array_keys( $originals ) );

		$this->assertSame( array( 0, 50 ), $stored );
	}
}
