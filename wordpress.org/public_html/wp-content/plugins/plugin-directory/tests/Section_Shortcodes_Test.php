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
	private $previous_post;

	/**
	 * Creates a plugin without screenshots, so its gallery renders as nothing.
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
	}

	/**
	 * Removes the plugin and restores the global post.
	 */
	protected function tearDown(): void {
		$GLOBALS['post'] = $this->previous_post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the value setUp() replaced.

		wp_delete_post( $this->plugin->ID, true );

		parent::tearDown();
	}

	/**
	 * A directory shortcode is expanded where the directory placed it, and is text in a readme section.
	 *
	 * @dataProvider data_sections
	 *
	 * @param string|null $section  The section being rendered, or null for page content.
	 * @param string      $expected The rendered content.
	 */
	#[DataProvider( 'data_sections' )]
	public function test_directory_shortcode_in_section( ?string $section, string $expected ): void {
		$content = apply_filters( 'the_content', '[wporg-plugins-screenshots]', $section ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		$this->assertSame( $expected, trim( $content ) );
	}

	/**
	 * Sections, and what the screenshots shortcode becomes in each.
	 *
	 * @return array<string, array{0: ?string, 1: string}>
	 */
	public static function data_sections(): array {
		return array(
			'a readme section'          => array( 'description', '[wporg-plugins-screenshots]' ),
			'the section it renders'    => array( 'screenshots', '' ),
			'another directory section' => array( 'reviews', '[wporg-plugins-screenshots]' ),
			'page content'              => array( null, '' ),
		);
	}
}
