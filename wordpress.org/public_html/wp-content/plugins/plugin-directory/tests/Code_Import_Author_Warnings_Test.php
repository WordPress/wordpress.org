<?php
/**
 * Tests for Code_Import::save_author_warnings().
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\CLI\I18N\Code_Import;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;

/**
 * Covers keeping the translation import problems shown to plugin authors per GlotPress branch.
 *
 * Extends the plain PHPUnit TestCase: WP_UnitTestCase is not compatible with
 * the PHPUnit 11 runner used by this suite.
 *
 * @group cli
 */
#[Group( 'cli' )]
class Code_Import_Author_Warnings_Test extends TestCase {

	/**
	 * Counter to give every test plugin a unique slug.
	 *
	 * @var int
	 */
	private static int $count = 0;

	/**
	 * The plugin post under test.
	 *
	 * @var WP_Post
	 */
	private WP_Post $plugin;

	/**
	 * Creates a published plugin.
	 */
	protected function setUp(): void {
		parent::setUp();

		++self::$count;
		$plugin = Plugin_Directory::create_plugin_post(
			array(
				'post_name'   => 'i18n-warnings-test-' . self::$count,
				'post_title'  => 'I18N Warnings Test Plugin',
				'post_status' => 'publish',
			)
		);
		$this->assertInstanceOf( WP_Post::class, $plugin );
		$this->plugin = $plugin;
	}

	/**
	 * Removes the plugin.
	 */
	protected function tearDown(): void {
		wp_delete_post( $this->plugin->ID, true );

		parent::tearDown();
	}

	/**
	 * A branch's import replaces only that branch's problems, and a successful one clears them.
	 */
	public function test_branch_problems_are_replaced_and_cleared_independently(): void {
		$stable = array(
			'missing_load_plugin_textdomain' => array(
				'branch'   => 'stable',
				'requires' => '3.0.1',
			),
		);
		$dev    = array(
			'non_utf8_strings' => array(
				'branch' => 'dev',
				'count'  => 1,
				'files'  => array( 'plugin.php' ),
			),
		);

		Code_Import::save_author_warnings( $this->plugin->ID, 'stable', $stable );
		Code_Import::save_author_warnings( $this->plugin->ID, 'dev', $dev );

		$this->assertSame(
			array(
				'stable' => $stable,
				'dev'    => $dev,
			),
			get_post_meta( $this->plugin->ID, '_i18n_import_warnings', true )
		);

		Code_Import::save_author_warnings( $this->plugin->ID, 'stable', array() );

		$this->assertSame( array( 'dev' => $dev ), get_post_meta( $this->plugin->ID, '_i18n_import_warnings', true ) );
	}

	/**
	 * The meta is deleted once no branch has problems left, so successful imports don't leave rows behind.
	 */
	public function test_meta_is_deleted_when_no_problems_are_left(): void {
		Code_Import::save_author_warnings(
			$this->plugin->ID,
			'dev',
			array(
				'missing_textdomain' => array(
					'branch'   => 'dev',
					'requires' => '',
				),
			)
		);
		Code_Import::save_author_warnings( $this->plugin->ID, 'dev', array() );

		$this->assertFalse( metadata_exists( 'post', $this->plugin->ID, '_i18n_import_warnings' ) );
	}
}
