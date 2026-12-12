<?php
/**
 * Tests for Import::parse_connectors_json().
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\CLI\Import;

/**
 * Tests reading a plugin's connectors.json during import.
 *
 * @group import
 */
#[Group( 'import' )]
class Import_Connectors_Test extends TestCase {

	/**
	 * Each connector is stored with its ID, name, type and authentication method.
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
					'authentication' => array( 'method' => 'none' ),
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
					'authentication' => 'none',
				),
			),
			Import::parse_connectors_json( $json )
		);
	}

	/**
	 * A numeric ID is valid for core, so it must not be dropped when PHP turns it into an integer key.
	 */
	public function test_keeps_numeric_ids(): void {
		$connectors = Import::parse_connectors_json( '{"123":{"name":"Numeric","type":"ai_provider","authentication":{"method":"none"}}}' );

		$this->assertSame( array( '123' ), array_column( $connectors, 'id' ) );
	}

	/**
	 * Entries core would reject, and files that aren't a JSON object, add no connectors.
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
				'bad-method' => array(
					'name'           => 'Bad Method',
					'type'           => 'ai_provider',
					'authentication' => array( 'method' => 'oauth' ),
				),
				'not-object' => 'ai_provider',
			)
		);

		$this->assertSame( array(), Import::parse_connectors_json( $json ) );
		$this->assertSame( array(), Import::parse_connectors_json( 'not json' ) );
		$this->assertSame( array(), Import::parse_connectors_json( '"ai_provider"' ) );
	}
}
