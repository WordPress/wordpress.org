<?php
/**
 * Tests which plugins an author can upload another ZIP to.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Shortcodes\Upload_Handler;

/**
 * Covers `Upload_Handler::process_upload()` for a plugin that already exists.
 *
 * @group plugin-directory
 */
#[Group( 'plugin-directory' )]
class Upload_Existing_Plugin_Status_Test extends TestCase {

	/**
	 * Slug of the plugin under test.
	 *
	 * @var string
	 */
	const PLUGIN_SLUG = 'upload-status-fixture';

	/**
	 * ID of the plugin under test.
	 *
	 * @var int
	 */
	protected int $plugin_id = 0;

	/**
	 * ID of the plugin's author.
	 *
	 * @var int
	 */
	protected int $author_id = 0;

	/**
	 * Path of the ZIP the author uploads.
	 *
	 * @var string
	 */
	protected string $zip_file = '';

	/**
	 * Lets the handler take a file that didn't arrive in this request, as the submit-plugin ability does.
	 *
	 * @var Closure|null
	 */
	protected ?Closure $sideload = null;

	/**
	 * Request globals as they were before the test.
	 *
	 * @var array[]
	 */
	protected array $saved_globals = array();

	/**
	 * Creates the author and version 2.0 of their plugin as a ZIP.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		require_once ABSPATH . 'wp-admin/includes/admin.php';

		$this->author_id = (int) wp_insert_user(
			array(
				'user_login' => 'upload-status-author',
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => 'upload-status-author@example.invalid',
				'role'       => 'subscriber',
			)
		);
		wp_set_current_user( $this->author_id );

		$this->zip_file = (string) wp_tempnam( self::PLUGIN_SLUG . '.zip' );
		$zip            = new ZipArchive();
		$zip->open( $this->zip_file, ZipArchive::OVERWRITE );
		$zip->addFromString(
			self::PLUGIN_SLUG . '/' . self::PLUGIN_SLUG . '.php',
			"<?php\n/**\n * Plugin Name: Upload Status Fixture\n * Description: A plugin for the upload tests.\n * Version: 2.0\n * License: GPLv2 or later\n */\n"
		);
		$zip->addFromString(
			self::PLUGIN_SLUG . '/readme.txt',
			"=== Upload Status Fixture ===\nContributors: upload-status-author\nTags: fixture\nRequires at least: 6.0\nTested up to: 6.9\n" .
			"Stable tag: 2.0\nLicense: GPLv2 or later\n\nA plugin for the upload tests.\n\n== Description ==\n\nA plugin for the upload tests.\n"
		);
		$zip->close();

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Set up for the handler, which reads the request itself.
		$this->saved_globals = array( $_FILES, $_POST );
		$_FILES['zip_file']  = array(
			'name'     => self::PLUGIN_SLUG . '.zip',
			'type'     => 'application/zip',
			'tmp_name' => $this->zip_file,
			'error'    => UPLOAD_ERR_OK,
			'size'     => filesize( $this->zip_file ),
		);
		$_POST['comment']    = '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$this->sideload = static fn ( array $overrides ): array => array( 'action' => 'wp_handle_sideload' ) + $overrides;
		add_filter( 'wporg_plugin_upload_overrides', $this->sideload );
	}

	/**
	 * Removes every fixture the test created.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		remove_filter( 'wporg_plugin_upload_overrides', $this->sideload );

		list( $_FILES, $_POST ) = $this->saved_globals;

		if ( file_exists( $this->zip_file ) ) {
			wp_delete_file( $this->zip_file );
		}

		foreach ( get_attached_media( 'application/zip', $this->plugin_id ) as $attachment ) {
			wp_delete_attachment( $attachment->ID, true );
		}
		wp_delete_post( $this->plugin_id, true );
		$this->plugin_id = 0;

		wp_set_current_user( 0 );
		wp_delete_user( $this->author_id );

		parent::tearDown();
	}

	/**
	 * An author's ZIP replaces the submitted version only while the plugin is in review.
	 *
	 * Afterwards the listing comes from the plugin's repository, and an upload would overwrite it.
	 *
	 * @dataProvider data_statuses
	 *
	 * @param string      $status The plugin's status.
	 * @param string|null $error  Code of the error the upload ends in, or null when it is accepted.
	 * @return void
	 */
	#[DataProvider( 'data_statuses' )]
	public function test_an_author_can_only_upload_to_a_plugin_in_review( string $status, ?string $error ): void {
		$this->plugin_id = (int) wp_insert_post(
			array(
				'post_type'         => 'plugin',
				'post_name'         => self::PLUGIN_SLUG,
				'post_title'        => 'Upload Status Fixture',
				'post_status'       => $status,
				'post_author'       => $this->author_id,
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', 1 ),
				'meta_input'        => array(
					'version'    => '1.0',
					'stable_tag' => '1.0',
				),
			)
		);

		$result = ( new Upload_Handler() )->process_upload( $this->plugin_id );

		$this->assertSame( $error, is_wp_error( $result ) ? $result->get_error_code() : null );
		$this->assertSame( $error ? '1.0' : '2.0', get_post_meta( $this->plugin_id, 'version', true ) );
		$this->assertCount( $error ? 0 : 1, get_attached_media( 'application/zip', $this->plugin_id ) );
	}

	/**
	 * Data provider for test_an_author_can_only_upload_to_a_plugin_in_review().
	 *
	 * @return array<string, array{string, string|null}>
	 */
	public static function data_statuses(): array {
		return array(
			'awaiting review'          => array( 'new', null ),
			'in review'                => array( 'pending', null ),
			'approved, not yet in use' => array( 'approved', 'already_submitted' ),
			'published'                => array( 'publish', 'already_submitted' ),
			'closed'                   => array( 'closed', 'already_submitted' ),
		);
	}
}
