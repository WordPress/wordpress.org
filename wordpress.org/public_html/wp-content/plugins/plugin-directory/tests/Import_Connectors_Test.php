<?php
/**
 * Tests for Import::parse_connector_json().
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\CLI\Import;

/**
 * Tests reading a plugin's connector.json during import.
 *
 * @group import
 */
#[Group( 'import' )]
class Import_Connectors_Test extends TestCase {

	/**
	 * Each connector is stored with its ID, name, type and authentication method, even a method core doesn't know yet.
	 */
	public function test_reads_connectors(): void {
		$json = wp_json_encode(
			array(
				'my-service' => array(
					'name'           => 'My Service',
					'description'    => 'Connects to My Service.',
					'type'           => 'ai_provider',
					'authentication' => array(
						'method'          => 'api_key',
						'credentials_url' => 'https://example.com/keys',
					),
				),
				'other'      => array(
					'name'           => 'Other',
					'type'           => 'storage',
					'authentication' => array( 'method' => 'oauth' ),
				),
			)
		);

		$this->assertSame(
			array(
				array(
					'id'             => 'my-service',
					'name'           => 'My Service',
					'type'           => 'ai_provider',
					'authentication' => 'api_key',
				),
				array(
					'id'             => 'other',
					'name'           => 'Other',
					'type'           => 'storage',
					'authentication' => 'oauth',
				),
			),
			Import::parse_connector_json( $json )
		);
	}

	/**
	 * A numeric ID is valid for core, so it must not be dropped when PHP turns it into an integer key.
	 */
	public function test_keeps_numeric_ids(): void {
		$connectors = Import::parse_connector_json( '{"123":{"name":"Numeric","type":"ai_provider","authentication":{"method":"none"}}}' );

		$this->assertSame( array( '123' ), array_column( $connectors, 'id' ) );
	}

	/**
	 * An object keyed by "0" is valid, but a JSON list must not have its indexes read as IDs.
	 */
	public function test_rejects_json_lists(): void {
		$entry = '{"name":"Zero","type":"ai_provider","authentication":{"method":"none"}}';

		$this->assertSame( array( '0' ), array_column( Import::parse_connector_json( '{"0":' . $entry . '}' ), 'id' ) );
		$this->assertSame( array(), Import::parse_connector_json( '[' . $entry . ']' ) );
		$this->assertSame( array(), Import::parse_connector_json( '[]' ) );
	}

	/**
	 * An ID with a trailing newline is not a valid ID.
	 */
	public function test_rejects_ids_with_trailing_newline(): void {
		$json = '{"abc\\n":{"name":"Newline","type":"ai_provider","authentication":{"method":"none"}}}';

		$this->assertSame( array(), Import::parse_connector_json( $json ) );
	}

	/**
	 * Entries missing a valid ID, name, type or authentication method, and files that aren't a JSON object, add no connectors.
	 */
	public function test_skips_invalid_entries(): void {
		$auth = array( 'method' => 'api_key' );
		$json = wp_json_encode(
			array(
				'Bad ID'     => array(
					'name'           => 'Bad ID',
					'type'           => 'ai_provider',
					'authentication' => $auth,
				),
				'no-name'    => array(
					'type'           => 'ai_provider',
					'authentication' => $auth,
				),
				'no-type'    => array(
					'name'           => 'No Type',
					'authentication' => $auth,
				),
				'no-auth'    => array(
					'name' => 'No Auth',
					'type' => 'ai_provider',
				),
				'not-object' => 'ai_provider',
			)
		);

		$this->assertSame( array(), Import::parse_connector_json( $json ) );
		$this->assertSame( array(), Import::parse_connector_json( 'not json' ) );
		$this->assertSame( array(), Import::parse_connector_json( '"ai_provider"' ) );
	}
}
