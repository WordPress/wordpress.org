<?php
/**
 * Tests for Import::find_connectors_in_file() and Import::filter_connectors().
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\CLI\Import;

/**
 * Tests connector detection during plugin import.
 *
 * @group import
 */
#[Group( 'import' )]
class Import_Connectors_Test extends TestCase {

	/**
	 * Temporary files created by the test.
	 *
	 * @var string[]
	 */
	private array $files = array();

	/**
	 * Removes the temporary files.
	 */
	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			wp_delete_file( $file );
		}
		$this->files = array();
	}

	/**
	 * Writes a temporary file with the given extension.
	 *
	 * @param string $extension File extension.
	 * @param string $contents  File contents.
	 * @return string Path of the file.
	 */
	private function temp_file( string $extension, string $contents ): string {
		$base = tempnam( sys_get_temp_dir(), 'connector' );
		wp_delete_file( $base );
		$file = $base . '.' . $extension;
		file_put_contents( $file, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture.
		$this->files[] = $file;

		return $file;
	}

	/**
	 * Scans PHP source for connectors.
	 *
	 * @param string $php PHP source without the opening tag.
	 * @return array Result of Import::find_connectors_in_file().
	 */
	private function find( string $php ): array {
		$file = $this->temp_file( 'php', "<?php\n" . $php );

		return Import::find_connectors_in_file( $file );
	}

	/**
	 * Wraps PHP in a named function hooked to wp_connectors_init.
	 *
	 * @param string $body Body of the callback, which receives the registry as `$registry`.
	 * @return string PHP source without the opening tag.
	 */
	private function hooked( string $body ): string {
		return "add_action( 'wp_connectors_init', 'my_plugin_connectors' );\n"
			. "function my_plugin_connectors( WP_Connector_Registry \$registry ) {\n"
			. $body . "\n}";
	}

	/**
	 * Scans PHP source and filters the result like an import of a single-file plugin.
	 *
	 * @param string $php  PHP source without the opening tag.
	 * @param string $slug Plugin slug.
	 * @return array[] Connectors the plugin provides.
	 */
	private function connectors( string $php, string $slug = 'my-plugin' ): array {
		return Import::filter_connectors( array( $this->find( $php ) ), $slug );
	}

	/**
	 * A registration inside the hook callback is found with its details.
	 */
	public function test_registered_connector_is_found(): void {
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

	/**
	 * A registration is ignored when the plugin never hooks wp_connectors_init.
	 */
	public function test_register_without_connectors_hook_is_ignored(): void {
		$php = "\$registry->register( 'acme', array( 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );";

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	/**
	 * The hook in one file validates a registration in another.
	 */
	public function test_hook_and_registration_in_different_files(): void {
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
	public function test_registration_with_args_in_variable_is_found(): void {
		$php = $this->hooked(
			"\$args = array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) );\n"
			. "\$registry->register( 'acme', \$args );\n"
			. "\$registry->register( 'openai', \$args );\n"
			. '$registry->register( $id, $args );'
		);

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

	/**
	 * Other registries' register( $name, $args ) calls outside the hook's file are not connectors.
	 */
	public function test_args_in_variable_outside_hook_file_are_ignored(): void {
		$hook     = $this->find( "add_action( 'wp_connectors_init', 'cb' );" );
		$patterns = $this->find( "// Requires authentication.\nWP_Block_Patterns_Registry::get_instance()->register( 'acme/hero', \$pattern );" );

		$this->assertSame( array(), Import::filter_connectors( array( $hook, $patterns ), 'my-plugin' ) );
	}

	/**
	 * Register calls without connector arguments are ignored.
	 */
	public function test_unrelated_register_calls_are_ignored(): void {
		$php = $this->hooked(
			"\$this->register( 'thing', array( 'label' => 'Thing' ) );\n"
			. "\$this->register( \$id, array( 'type' => 'x', 'authentication' => array() ) );"
		);

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	/**
	 * Connectors core registers itself are not listed.
	 */
	public function test_core_connector_ids_are_ignored(): void {
		$php = $this->hooked(
			"\$registry->register( 'openai', array( 'name' => 'OpenAI', 'type' => 'ai_provider', 'authentication' => array( 'method' => 'api_key' ) ) );"
		);

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	/**
	 * A connector the plugin unregisters first is a replacement, not a new one.
	 */
	public function test_replaced_connectors_are_ignored(): void {
		$php = $this->hooked(
			"\$registry->unregister( 'acme' );\n"
			. "\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );"
		);

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	/**
	 * An unregister call in another file, made by a callback hooked by name, still marks the connector as replaced.
	 */
	public function test_unregister_in_another_file_is_respected(): void {
		$register   = $this->find(
			$this->hooked( "\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );" )
			. "\nadd_action( 'wp_connectors_init', array( 'Acme_Swap', 'swap' ) );"
		);
		$unregister = $this->find( "class Acme_Swap {\n\tpublic static function swap( \$registry ) {\n\t\t\$registry->unregister( 'acme' );\n\t}\n}" );

		$this->assertSame( array(), Import::filter_connectors( array( $register, $unregister ), 'my-plugin' ) );
	}

	/**
	 * A connector whose plugin file belongs to another plugin is ignored.
	 */
	public function test_connector_for_another_plugin_is_ignored(): void {
		$php = $this->hooked(
			"\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ), 'plugin' => array( 'file' => 'other-plugin/other.php' ) ) );"
		);

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	/**
	 * A connector without a plugin file is kept.
	 */
	public function test_connector_without_plugin_file_is_kept(): void {
		$php = $this->hooked(
			"\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );"
		);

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

	/**
	 * The same ID registered twice is listed once.
	 */
	public function test_duplicate_registrations_are_listed_once(): void {
		$php = $this->hooked(
			"\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );\n"
			. "\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );"
		);

		$this->assertCount( 1, $this->connectors( $php ) );
	}

	/**
	 * A numeric connector ID does not overwrite an AI provider entry.
	 */
	public function test_numeric_id_does_not_replace_ai_provider(): void {
		$provider = $this->find( "use WordPress\\AiClient\\AiClient;\nAiClient::defaultRegistry()->registerProvider( Acme_Provider::class );" );
		$register = $this->find( $this->hooked( "\$registry->register( '0', array( 'name' => 'Zero', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );" ) );

		$this->assertSame(
			array( 'ai_provider', 'x' ),
			array_column( Import::filter_connectors( array( $provider, $register ), 'my-plugin' ), 'type' )
		);
	}

	/**
	 * AI Client providers count as connectors without the hook.
	 */
	public function test_ai_provider_is_found(): void {
		$php = "use WordPress\\AiClient\\AiClient;\n"
			. 'AiClient::defaultRegistry()->registerProvider( Acme_Provider::class );';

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

	/**
	 * A registerProvider() call on something other than the AI Client is ignored.
	 */
	public function test_register_provider_without_ai_client_is_ignored(): void {
		$this->assertSame( array(), $this->connectors( '$container->registerProvider( Foo::class );' ) );
	}

	/**
	 * Only PHP files are scanned.
	 */
	public function test_non_php_files_are_ignored(): void {
		$file = $this->temp_file( 'js', "wp_connectors_init; registry->register( 'acme', {} );" );

		$this->assertSame(
			array(
				'callbacks'    => array(),
				'hooked'       => array(),
				'functions'    => array(),
				'ai_providers' => 0,
			),
			Import::find_connectors_in_file( $file )
		);
	}

	/**
	 * Mentioning the hook, for example in a comment, is not hooking it.
	 */
	public function test_hook_mentioned_in_comment_is_ignored(): void {
		$php = "// Connectors are registered on wp_connectors_init.\n"
			. "function my_plugin_connectors( \$registry ) {\n"
			. "\t\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );\n"
			. '}';

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	/**
	 * A function that registers connectors only counts when it is the hooked callback.
	 */
	public function test_function_not_hooked_is_ignored(): void {
		$php = "add_action( 'wp_connectors_init', 'something_else' );\n"
			. "function my_plugin_connectors( \$registry ) {\n"
			. "\t\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );\n"
			. '}';

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	/**
	 * Inside the callback, only calls on the registry parameter count.
	 */
	public function test_register_on_another_object_is_ignored(): void {
		$php = $this->hooked( "\$container->register( 'acme', array( 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );" );

		$this->assertSame( array(), $this->connectors( $php ) );
	}

	/**
	 * The registry parameter may have any name.
	 */
	public function test_registry_parameter_name_is_followed(): void {
		$php = "add_action( 'wp_connectors_init', static function ( \$r ) use ( \$plugin ) {\n"
			. "\t\$r->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );\n"
			. '} );';

		$this->assertSame( array( 'acme' ), array_column( $this->connectors( $php ), 'id' ) );
	}

	/**
	 * Arrow functions are read like closures.
	 */
	public function test_arrow_function_callback(): void {
		$php = "add_action( 'wp_connectors_init', fn( WP_Connector_Registry \$r ) => \$r->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) ) );";

		$this->assertSame( array( 'acme' ), array_column( $this->connectors( $php ), 'id' ) );
	}

	/**
	 * Methods hooked as an array, a 'Class::method' string or a first-class callable are followed.
	 *
	 * @dataProvider data_callable_forms
	 *
	 * @param string $callback The callback argument passed to add_action().
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'data_callable_forms' )]
	public function test_callable_forms( string $callback ): void {
		$php = "class Acme {\n"
			. "\tpublic function init() {\n"
			. "\t\tadd_action( 'wp_connectors_init', {$callback} );\n"
			. "\t}\n"
			. "\tpublic function connectors( \$registry ) {\n"
			. "\t\t\$registry->register( 'acme', array( 'name' => 'Acme', 'type' => 'x', 'authentication' => array( 'method' => 'none' ) ) );\n"
			. "\t}\n"
			. '}';

		$this->assertSame( array( 'acme' ), array_column( $this->connectors( $php ), 'id' ) );
	}

	/**
	 * Callback arguments for test_callable_forms().
	 *
	 * @return array[]
	 */
	public static function data_callable_forms(): array {
		return array(
			'array with object'     => array( "array( \$this, 'connectors' )" ),
			'short array with self' => array( "[ self::class, 'connectors' ]" ),
			'static method string'  => array( "'Acme::connectors'" ),
			'first-class callable'  => array( '$this->connectors( ... )' ),
		);
	}
}
