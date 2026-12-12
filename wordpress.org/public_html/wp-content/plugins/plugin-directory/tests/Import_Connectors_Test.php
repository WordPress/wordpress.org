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
					'type' => 'storage',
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
					'name'           => '',
					'type'           => 'storage',
					'authentication' => null,
				),
			),
			Import::parse_connectors_json( $json )
		);
	}

	/**
	 * A numeric ID is valid for core, so it must not be dropped when PHP turns it into an integer key.
	 */
	public function test_keeps_numeric_ids(): void {
		$connectors = Import::parse_connectors_json( '{"123":{"type":"ai_provider"}}' );

		$this->assertSame( array( '123' ), array_column( $connectors, 'id' ) );
	}

	/**
	 * Entries core would reject, and files that aren't a JSON object, add no connectors.
	 */
	public function test_skips_invalid_entries(): void {
		$json = wp_json_encode(
			array(
				'Bad ID'     => array( 'type' => 'ai_provider' ),
				'no-type'    => array( 'name' => 'No Type' ),
				'not-object' => 'ai_provider',
			)
		);

		$this->assertSame( array(), Import::parse_connectors_json( $json ) );
		$this->assertSame( array(), Import::parse_connectors_json( 'not json' ) );
		$this->assertSame( array(), Import::parse_connectors_json( '"ai_provider"' ) );
	}
}
