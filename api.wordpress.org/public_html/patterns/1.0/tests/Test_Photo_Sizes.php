<?php
/**
 * Offline tests for the photo URLs in the Patterns API's responses.
 *
 * @package WordPressdotorg\API\Patterns\Tests
 */

namespace WordPressdotorg\API\Patterns\Tests;

use PHPUnit\Framework\TestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- WordPress isn't loaded, and the endpoint has to run in its own process.

/**
 * Runs the real `index.php` in a separate process, with a stub in place of `wp-init.php`.
 *
 * @group patterns
 */
class Test_Photo_Sizes extends TestCase {
	const ORIGINAL = 'https://pd.w.org/2022/07/87262c92d42acd1c3.73206444.jpg';
	const SMALLER  = 'https://pd.w.org/2022/07/87262c92d42acd1c3.73206444-1365x2048.jpg';

	/**
	 * Temporary copy of the endpoint's directory tree.
	 *
	 * @var string
	 */
	private $root;

	/**
	 * Copies the endpoint next to a stub that prints a prepared response.
	 */
	protected function setUp(): void {
		$this->root = sys_get_temp_dir() . '/patterns-api-' . uniqid( '', true );

		mkdir( $this->root . '/patterns/1.0', 0700, true );
		copy( dirname( __DIR__ ) . '/index.php', $this->root . '/patterns/1.0/index.php' );
		file_put_contents( $this->root . '/wp-init.php', '<?php echo file_get_contents( __DIR__ . "/response.json" );' );
	}

	/**
	 * Removes the temporary copy.
	 */
	protected function tearDown(): void {
		array_map( 'unlink', array_filter( array_merge( glob( $this->root . '/*' ), glob( $this->root . '/patterns/1.0/*' ) ), 'is_file' ) );
		rmdir( $this->root . '/patterns/1.0' );
		rmdir( $this->root . '/patterns' );
		rmdir( $this->root );
	}

	/**
	 * Get what the endpoint prints when WordPress responds with the given body.
	 *
	 * @param string $body Response body from WordPress.
	 * @return string
	 */
	private function get_output( string $body ): string {
		file_put_contents( $this->root . '/response.json', $body );

		$process = proc_open(
			array( PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', $this->root . '/patterns/1.0/index.php' ),
			array( 1 => array( 'pipe', 'w' ) ),
			$pipes,
			null,
			array( 'QUERY_STRING' => 'pattern-keywords=11&locale=en_US' )
		);
		$output  = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		$this->assertSame( 0, proc_close( $process ) );

		return $output;
	}

	/**
	 * Build a response with a cover block, which names its photo in both the block comment and the markup.
	 *
	 * @param string $url Photo URL.
	 * @return string
	 */
	private function get_cover_response( string $url ): string {
		$content = '<!-- wp:cover {"url":"' . $url . '","focalPoint":{"x":0.5,"y":0},"align":"full"} -->' . "\n"
			. '<div class="wp-block-cover alignfull"><img class="wp-block-cover__image-background" alt="" src="' . $url . '" style="object-position:50% 0%"/></div>' . "\n"
			. '<!-- /wp:cover -->';

		return json_encode(
			array(
				array(
					'id'              => 309925,
					'title'           => array( 'rendered' => 'Überschrift 見出し' ),
					'content'         => array( 'rendered' => '<img src="' . $url . '" />' ),
					'pattern_content' => $content,
				),
			)
		);
	}

	/**
	 * Every mention has to change together, or the editor reports the block as invalid.
	 *
	 * @covers ::use_smaller_photos()
	 */
	public function test_every_mention_of_a_listed_photo_is_replaced(): void {
		$this->assertSame(
			$this->get_cover_response( self::SMALLER ),
			$this->get_output( $this->get_cover_response( self::ORIGINAL ) )
		);
	}

	/**
	 * Anything that isn't a listed photo has to come through byte for byte.
	 *
	 * @covers ::use_smaller_photos()
	 *
	 * @dataProvider data_unchanged_responses
	 *
	 * @param string $body Response body from WordPress.
	 */
	public function test_other_responses_are_unchanged( string $body ): void {
		$this->assertSame( $body, $this->get_output( $body ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array
	 */
	public function data_unchanged_responses(): array {
		return array(
			'already smaller'        => array( $this->get_cover_response( self::SMALLER ) ),
			'another size'           => array( $this->get_cover_response( str_replace( '1365x2048', '1024x1536', self::SMALLER ) ) ),
			'photo not listed'       => array( $this->get_cover_response( 'https://pd.w.org/2030/01/1234567890.12345678.jpg' ) ),
			'same name, other host'  => array( $this->get_cover_response( str_replace( 'pd.w.org', 'example.org', self::ORIGINAL ) ) ),
			'same name, other month' => array( $this->get_cover_response( str_replace( '2022/07', '2022/08', self::ORIGINAL ) ) ),
			'categories'             => array( '[{"id":2,"name":"Buttons","slug":"buttons"}]' ),
			'no patterns'            => array( '[]' ),
			'empty body'             => array( '' ),
			'error'                  => array( '{"code":"rest_invalid_param","message":"Invalid parameter(s): page","data":{"status":400}}' ),
			'not JSON'               => array( "<html>\xff\xfe Service unavailable</html>" ),
		);
	}
}
