<?php
/**
 * Tests for Import::find_connectors_in_file() and Import::filter_connectors().
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\CLI\Import;

/**
 * @group import
 */
#[Group( 'import' )]
class Import_Connectors_Test extends TestCase {

	private array $files = array();

	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			unlink( $file );
		}
		$this->files = array();
	}

	private function temp_file( string $extension, string $contents ): string {
		$base = tempnam( sys_get_temp_dir(), 'connector' );
		unlink( $base );
		$file = $base . '.' . $extension;
		file_put_contents( $file, $contents );
		$this->files[] = $file;

		return $file;
	}

	private function find( string $php ): array {
		$file = $this->temp_file( 'php', "<?php\n" . $php );

		return Import::find_connectors_in_file( $file );
	}

	private function connectors( string $php, string $slug = 'my-plugin' ): array {
		return Import::filter_connectors( array( $this->find( $php ) ), $slug );
	}

	public function test_registered_connector_is_found() {
		$php = <<<'PHP'
add_action( 'wp_connectors_init', function ( WP_Connector_Registry $registry ) {
	$registry->register(
		'acme',
		array(
			'name'           => __( 'Acme', 'my-plugin' ),
			'type'           => 'spam_filtering',
			'authentication' => array(
				'method'          => 'api_key',
				'credentials_url' => 'https://example.com/keys',
			),
			'plugin'         => array( 'file' => 'my-plugin/my-plugin.php' ),
		)
	);
} );
PHP;

		$this->assertSame(
			array(
				array(
					'id'             => 'acme',
					'type'           => 'spam_filtering',
					'authentication' => 'api_key',
				),
			),
			$this->connectors( $php )
		);
	}

	public function test_register_without_connectors_hook_is_ignored() {
		$php = "\$registry->register( 'acme', array( 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );";

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	public function test_hook_and_registration_in_different_files() {
		$hook     = $this->find( "add_action( 'wp_connectors_init', array( 'Acme_Connector', 'register' ) );" );
		$register = $this->find( "class Acme_Connector {\n\tpublic static function register( \$registry ) {\n\t\t\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'api_key' ) ) );\n\t}\n}" );

		$this->assertSame(
			array(
				array(
					'id'             => 'acme',
					'type'           => 'x',
					'authentication' => 'api_key',
				),
			),
			Import::filter_connectors( array( $hook, $register ), 'my-plugin' )
		);
	}

	/**
	 * Registrations whose args aren't inline are listed by ID only, and still honor the ID skip rules.
	 */
	public function test_registration_with_args_in_variable_is_found() {
		$php = "add_action( 'wp_connectors_init', 'cb' );\n"
			. "\$args = array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) );\n"
			. "\$registry->register( 'acme', \$args );\n"
			. "\$registry->register( 'openai', \$args );\n"
			. '$registry->register( $id, $args );';

		$this->assertSame(
			array(
				array(
					'id'             => 'acme',
					'type'           => null,
					'authentication' => null,
				),
			),
			$this->connectors( $php )
		);
	}

	public function test_unrelated_register_calls_are_ignored() {
		$php = "add_action( 'wp_connectors_init', 'cb' );\n"
			. "\$this->register( 'thing', array( 'label' => 'Thing' ) );\n"
			. "\$this->register( \$id, array( 'type' => 'x', 'authentication' => array() ) );";

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	public function test_core_connector_ids_are_ignored() {
		$php = "add_action( 'wp_connectors_init', 'cb' );\n"
			. "\$registry->register( 'openai', array( 'name' => 'OpenAI', 'type' => 'ai_provider', 'authentication' => array( 'method' => 'api_key' ) ) );";

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	public function test_replaced_connectors_are_ignored() {
		$php = "add_action( 'wp_connectors_init', 'cb' );\n"
			. "\$registry->unregister( 'acme' );\n"
			. "\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );";

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	public function test_unregister_in_another_file_is_respected() {
		$register   = $this->find( "add_action( 'wp_connectors_init', 'cb' );\n\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );" );
		$unregister = $this->find( "add_action( 'wp_connectors_init', 'cb' );\n\$registry->unregister( 'acme' );" );

		$this->assertSame( array(), Import::filter_connectors( array( $register, $unregister ), 'my-plugin' ) );
	}

	public function test_connector_for_another_plugin_is_ignored() {
		$php = "add_action( 'wp_connectors_init', 'cb' );\n"
			. "\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ), 'plugin' => array( 'file' => 'other-plugin/other.php' ) ) );";

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	public function test_connector_without_plugin_file_is_kept() {
		$php = "add_action( 'wp_connectors_init', 'cb' );\n"
			. "\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );";

		$this->assertSame(
			array(
				array(
					'id'             => 'acme',
					'type'           => 'x',
					'authentication' => 'none',
				),
			),
			$this->connectors( $php )
		);
	}

	public function test_duplicate_registrations_are_listed_once() {
		$php = "add_action( 'wp_connectors_init', 'cb' );\n"
			. "\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );\n"
			. "\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );";

		$this->assertCount( 1, $this->connectors( $php ) );
	}

	public function test_numeric_id_does_not_replace_ai_provider() {
		$provider = $this->find( "use WordPress\\AiClient\\AiClient;\nAiClient::defaultRegistry()->registerProvider( Acme_Provider::class );" );
		$register = $this->find( "add_action( 'wp_connectors_init', 'cb' );\n\$registry->register( '0', array( 'name' => 'Zero', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );" );

		$this->assertSame(
			array( 'ai_provider', 'x' ),
			array_column( Import::filter_connectors( array( $provider, $register ), 'my-plugin' ), 'type' )
		);
	}

	public function test_ai_provider_is_found() {
		$php = "use WordPress\\AiClient\\AiClient;\n"
			. "AiClient::defaultRegistry()->registerProvider( Acme_Provider::class );";

		$this->assertSame(
			array(
				array(
					'id'             => null,
					'type'           => 'ai_provider',
					'authentication' => null,
				),
			),
			$this->connectors( $php )
		);
	}

	public function test_register_provider_without_ai_client_is_ignored() {
		$this->assertSame( array(), $this->connectors( "\$container->registerProvider( Foo::class );" ) );
	}

	public function test_non_php_files_are_ignored() {
		$file = $this->temp_file( 'js', "wp_connectors_init; registry->register( 'acme', {} );" );

		$this->assertSame(
			array(
				'uses_hook'    => false,
				'registered'   => array(),
				'unregistered' => array(),
			),
			Import::find_connectors_in_file( $file )
		);
	}
}
