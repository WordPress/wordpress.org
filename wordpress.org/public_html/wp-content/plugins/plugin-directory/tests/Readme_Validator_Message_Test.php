<?php
/**
 * Tests for Validator::translate_code_to_message().
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Readme\Validator;

/**
 * Covers the escaping of caller-supplied values quoted in validation messages.
 *
 * The `[readme-validator]` shortcode prints these messages without escaping them again, and the
 * plugin name they quote comes from a readme, so the escaping has to happen here.
 *
 * @group readme
 */
#[Group( 'readme' )]
class Readme_Validator_Message_Test extends TestCase {

	/**
	 * The trademark message quotes the plugin name without leaving markup in it.
	 *
	 * @dataProvider trademark_context_provider
	 *
	 * @param string $context  The plugin name supplied by the caller.
	 * @param string $expected The value the message is expected to quote.
	 * @return void
	 */
	#[DataProvider( 'trademark_context_provider' )]
	public function test_trademark_message_escapes_the_plugin_name( string $context, string $expected ): void {
		$message = Validator::instance()->translate_code_to_message(
			'trademarked_name',
			array(
				'trademark' => array( 'wordpress' ),
				'context'   => $context,
			)
		);

		preg_match( '!<code>(.*?)</code>!', $message, $matches );

		$this->assertSame( $expected, $matches[1] ?? '' );
	}

	/**
	 * Supplies plugin names and the value each should be quoted as.
	 *
	 * Callers differ: the readme parser escapes the name before it reaches this method, while the
	 * plugin upload handler passes the raw `Plugin Name` header straight through. Neither may end
	 * up double-escaped or unescaped.
	 *
	 * @return array<string, array<int, string>>
	 */
	public static function trademark_context_provider(): array {
		return array(
			// Format: name supplied, value expected in the message.
			'plain'              => array( 'WordPress Toolkit', 'WordPress Toolkit' ),
			'pre-escaped entity' => array( 'WordPress &amp; Friends', 'WordPress &amp; Friends' ),
			'pre-escaped quote'  => array( 'WordPress&#039;s Helper', 'WordPress&#039;s Helper' ),
			'raw ampersand'      => array( 'WordPress & Friends', 'WordPress &amp; Friends' ),
			'raw script tag'     => array( 'WordPress <script>alert(1)</script>', 'WordPress &lt;script&gt;alert(1)&lt;/script&gt;' ),
			'raw event handler'  => array( 'WordPress <img src=x onerror=alert(1)>', 'WordPress &lt;img src=x onerror=alert(1)&gt;' ),
			'raw double quote'   => array( 'WordPress" onmouseover="x', 'WordPress&quot; onmouseover=&quot;x' ),
		);
	}

	/**
	 * Translation import problems name the affected branch and the fix the author can make.
	 *
	 * @dataProvider i18n_import_warning_provider
	 *
	 * @param string $error_code The error code stored by the code import.
	 * @param array  $data       The error data stored by the code import.
	 * @param string $expected   The expected message.
	 * @return void
	 */
	#[DataProvider( 'i18n_import_warning_provider' )]
	public function test_i18n_import_warning_message( string $error_code, array $data, string $expected ): void {
		$this->assertSame( $expected, Validator::instance()->translate_code_to_message( $error_code, $data ) );
	}

	/**
	 * Supplies translation import problems and the message each should produce.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function i18n_import_warning_provider(): array {
		return array(
			'stable, requires set'      => array(
				'missing_load_plugin_textdomain',
				array(
					'branch'   => 'stable',
					'requires' => '3.0.1',
				),
				'The stable version of your plugin can’t be imported for translation. Its <code>Requires at least</code> version is <code>3.0.1</code>, and plugins that support WordPress versions before 4.6 have to load their own translations. It doesn’t call <code>load_plugin_textdomain()</code>. Add the call, or raise <code>Requires at least</code> to 4.6 or higher in the main plugin file header and the readme. The change has to be in the stable tag, not only in trunk.',
			),
			'dev, requires not set'     => array(
				'missing_textdomain',
				array(
					'branch'   => 'dev',
					'requires' => null,
				),
				'The development version (trunk) of your plugin can’t be imported for translation. It doesn’t set a <code>Requires at least</code> version, and plugins that support WordPress versions before 4.6 have to load their own translations. Its <code>Text Domain</code> header is missing. Add one, or raise <code>Requires at least</code> to 4.6 or higher in the main plugin file header and the readme.',
			),
			'stable, non-UTF-8 strings' => array(
				'non_utf8_strings',
				array(
					'branch' => 'stable',
					'count'  => 3,
					'files'  => array( 'states/states-01.php', 'inc/<b>.php' ),
				),
				'3 strings in the stable version of your plugin weren’t imported for translation, because they aren’t valid UTF-8. Save the files they come from as UTF-8: <code>states/states-01.php</code>, <code>inc/&lt;b&gt;.php</code>. The change has to be in the stable tag, not only in trunk.',
			),
			'dev, one non-UTF-8 string' => array(
				'non_utf8_strings',
				array(
					'branch' => 'dev',
					'count'  => 1,
					'files'  => array( 'plugin.php' ),
				),
				'1 string in the development version (trunk) of your plugin wasn’t imported for translation, because it isn’t valid UTF-8. Save the files it comes from as UTF-8: <code>plugin.php</code>.',
			),
		);
	}
}
