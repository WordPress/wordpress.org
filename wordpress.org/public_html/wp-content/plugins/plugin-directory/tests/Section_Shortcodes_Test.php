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

		$plugin = Plugin_Directory::create_plugin_post(
			array(
				'post_name'   => 'section-shortcodes-test',
				'post_title'  => 'Section Shortcodes Test',
				'post_status' => 'publish',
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
	 * Removes the video shortcodes and the plugin, and restores the global post.
	 */
	protected function tearDown(): void {
		remove_shortcode( 'youtube' );
		remove_shortcode( 'vimeo' );

		$GLOBALS['post'] = $this->previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the value setUp() replaced.

		wp_delete_post( $this->plugin->ID, true );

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
