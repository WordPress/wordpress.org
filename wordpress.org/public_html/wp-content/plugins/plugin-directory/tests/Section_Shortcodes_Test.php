<?php
/**
 * Tests which shortcodes are expanded in a plugin's sections.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;

/**
 * A plugin page is put together from readme sections and sections the directory
 * supplies as its own shortcodes, all rendered through `the_content` with the
 * section's name as the second argument.
 *
 * @group shortcodes
 */
#[Group( 'shortcodes' )]
class Section_Shortcodes_Test extends TestCase {

	/**
	 * The plugin whose sections are rendered.
	 *
	 * @var \WP_Post
	 */
	private \WP_Post $plugin;

	/**
	 * The plugin's author, whom the plugin API reads.
	 *
	 * @var int
	 */
	private int $author_id;

	/**
	 * The global post to put back.
	 *
	 * @var mixed
	 */
	private mixed $previous_post = null;

	/**
	 * Creates a plugin without screenshots, so its gallery renders as nothing.
	 *
	 * Registers `youtube` and `vimeo` with a callback of the test's own, in place of
	 * Jetpack's embed handlers, which this suite doesn't load.
	 */
	protected function setUp(): void {
		parent::setUp();

		$author_id = wp_create_user( 'section-shortcodes-author', wp_generate_password(), 'section-shortcodes-author@example.com' );
		$this->assertIsInt( $author_id );
		$this->author_id = $author_id;

		$plugin = Plugin_Directory::create_plugin_post(
			array(
				'post_name'   => 'section-shortcodes-test',
				'post_title'  => 'Section Shortcodes Test',
				'post_status' => 'publish',
				'post_author' => $author_id,
			)
		);

		$this->assertInstanceOf( \WP_Post::class, $plugin );
		$this->plugin = $plugin;

		$this->previous_post = $GLOBALS['post'] ?? null;
		$GLOBALS['post']     = $plugin; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The shortcode reads the global post.

		add_shortcode( 'youtube', array( self::class, 'render_video' ) );
		add_shortcode( 'vimeo', array( self::class, 'render_video' ) );
	}

	/**
	 * Removes the video shortcodes, the plugin and its author, and restores the global post.
	 */
	protected function tearDown(): void {
		remove_shortcode( 'youtube' );
		remove_shortcode( 'vimeo' );

		$GLOBALS['post'] = $this->previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the value setUp() replaced.

		wp_delete_post( $this->plugin->ID, true );
		wp_delete_user( $this->author_id );

		parent::tearDown();
	}

	/**
	 * Stands in for a video embed.
	 *
	 * @param array|string $atts    The shortcode's attributes.
	 * @param string|null  $content The shortcode's content.
	 * @param string       $tag     The shortcode's tag.
	 * @return string
	 */
	public static function render_video( array|string $atts, ?string $content, string $tag ): string {
		return "{$tag} video";
	}

	/**
	 * A directory shortcode is expanded where the directory placed it, and a readme section expands the video embeds only.
	 *
	 * @dataProvider data_sections
	 *
	 * @param string      $content  The content to render.
	 * @param string|null $section  The section being rendered, or null for page content.
	 * @param string      $expected The rendered content.
	 */
	#[DataProvider( 'data_sections' )]
	public function test_shortcode_in_section( string $content, ?string $section, string $expected ): void {
		$content = apply_filters( 'the_content', $content, $section ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		$this->assertSame( $expected, trim( $content ) );
	}

	/**
	 * The plugin API returns readme sections, and no stored text under the name of a section the directory supplies.
	 */
	public function test_api_leaves_out_stored_directory_sections(): void {
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $this->plugin->ID,
					'post_content' => "<!--section=description-->\nAbout.\n\n<!--section=developers-->\nStored [wporg-plugins-developers]",
				)
			)
		);

		$response = rest_do_request( new \WP_REST_Request( 'GET', '/plugins/v1/plugin/section-shortcodes-test' ) );

		$this->assertSame(
			array(
				'description' => "<p>About.</p>\n",
				'reviews'     => '',
			),
			$response->get_data()['sections']
		);
	}

	/**
	 * Content, the section it is in, and what it becomes there.
	 *
	 * @return array<string, array{0: string, 1: ?string, 2: string}>
	 */
	public static function data_sections(): array {
		return array(
			'a readme section'          => array( '[wporg-plugins-screenshots]', 'description', '[wporg-plugins-screenshots]' ),
			'the section it renders'    => array( '[wporg-plugins-screenshots]', 'screenshots', '' ),
			'another directory section' => array( '[wporg-plugins-screenshots]', 'reviews', '[wporg-plugins-screenshots]' ),
			'page content'              => array( '[wporg-plugins-screenshots]', null, '' ),
			'YouTube in a readme'       => array( '[youtube]', 'description', 'youtube video' ),
			'Vimeo in a readme'         => array( '[vimeo]', 'description', 'vimeo video' ),
			'a block in a readme'       => array( 'Text<!-- wp:site-title /-->', 'description', '<p>Text</p>' ),
		);
	}
}
