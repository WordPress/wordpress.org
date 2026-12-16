<?php
/**
 * Tests the status a theme version lands in when it is imported from SVN.
 *
 * A version committed to SVN takes the same path as an uploaded one: an update to
 * a live theme is approved automatically and waits out the release cooldown, and
 * anything else waits for review.
 *
 * @package theme-directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\TestCase;

// The import only talks to Trac when a password for it is configured.
if ( ! defined( 'THEME_TRACBOT_PASSWORD' ) ) {
	define( 'THEME_TRACBOT_PASSWORD', 'tests' );
}

/**
 * Covers WPORG_Themes_Upload::process_update_from_svn().
 *
 * @group upload
 */
class Svn_Import_Version_Status_Test extends TestCase {

	/**
	 * Slug of the fixture theme.
	 *
	 * @var string
	 */
	const SLUG = 'fixture-svn-status';

	/**
	 * The upload created during a test, cleaned up again on teardown.
	 *
	 * @var WPORG_Themes_Upload|null
	 */
	protected $upload = null;

	/**
	 * ID of the theme post created during a test.
	 *
	 * @var int
	 */
	protected $post_id = 0;

	/**
	 * ID of the theme author created during a test.
	 *
	 * @var int
	 */
	protected $user_id = 0;

	/**
	 * The cooldown filter callback, kept so it can be removed again.
	 *
	 * @var callable|null
	 */
	protected $cooldown_callback = null;

	/**
	 * Pins the release cooldown, which decides where an approved update lands.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->cooldown_callback = static function (): int {
			return 6 * HOUR_IN_SECONDS;
		};
		add_filter( 'wporg_themes_release_cooldown_delay', $this->cooldown_callback );
	}

	/**
	 * Removes the hooks, files, post and user the test created.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		remove_filter( 'wporg_themes_release_cooldown_delay', $this->cooldown_callback );
		$this->cooldown_callback = null;

		wp_unschedule_hook( 'theme_directory_release_scan' );

		if ( $this->upload ) {
			remove_filter( 'override_load_textdomain', array( $this->upload, 'block_upload_textdomain' ), 10 );
			remove_action( 'shutdown', array( $this->upload, 'remove_files' ), 10 );

			if ( $this->upload->tmp_dir ) {
				$this->remove_fixture( $this->upload->tmp_dir );
			}
		}
		$this->upload = null;

		// The plugin prevents repopackages from being deleted; detach that specific guard while cleaning up.
		remove_filter( 'before_delete_post', 'wporg_theme_no_delete_repopackage' );
		wp_delete_post( $this->post_id, true );
		add_filter( 'before_delete_post', 'wporg_theme_no_delete_repopackage' );

		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $this->user_id );

		wp_set_current_user( 0 );

		parent::tearDown();
	}

	/**
	 * Recursively removes a fixture directory.
	 *
	 * @param string $path Absolute path to remove.
	 * @return void
	 */
	protected function remove_fixture( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}

		foreach ( (array) glob( $path . '/*' ) as $item ) {
			if ( is_dir( $item ) ) {
				$this->remove_fixture( $item );
			} else {
				wp_delete_file( $item );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Test fixture in a temporary directory.
		rmdir( $path );
	}

	/**
	 * Builds a stand-in for `Trac`, which is an XML-RPC client for themes.trac.wordpress.org.
	 *
	 * @param bool $ticket_open Whether the previous version's ticket is still open.
	 * @return object
	 */
	protected function create_trac_double( bool $ticket_open ): object {
		// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter -- The double mirrors Trac's signatures.
		return new class( $ticket_open ) {

			/**
			 * Whether `ticket_get()` reports an open ticket.
			 *
			 * @var bool
			 */
			protected $ticket_open;

			/**
			 * Constructor.
			 *
			 * @param bool $ticket_open Whether `ticket_get()` reports an open ticket.
			 */
			public function __construct( bool $ticket_open ) {
				$this->ticket_open = $ticket_open;
			}

			/**
			 * Returns a reopened ticket in the shape of Trac's `ticket.get`, or false for none.
			 *
			 * @param int $id Trac ticket id.
			 * @return array|false
			 */
			public function ticket_get( int $id ): array|false {
				if ( ! $this->ticket_open ) {
					return false;
				}

				return array(
					$id,
					1764547200,
					1764547200,
					array(
						'status'     => 'reopened',
						'resolution' => '',
					),
				);
			}

			/**
			 * Reports a created ticket.
			 *
			 * @param string $subj Ticket subject line.
			 * @param string $desc Ticket description.
			 * @param array  $attr Ticket attributes.
			 * @return int
			 */
			public function ticket_create( string $subj, string $desc, array $attr = array() ): int {
				return 302500;
			}

			/**
			 * Reports a successful update.
			 *
			 * @param int    $id      Ticket number.
			 * @param string $comment Comment.
			 * @param array  $attr    Ticket attributes.
			 * @param bool   $notify  Whether to notify.
			 * @return bool
			 */
			public function ticket_update( int $id, string $comment, array $attr = array(), bool $notify = false ): bool {
				return true;
			}
		};
		// phpcs:enable Generic.CodeAnalysis.UnusedFunctionParameter
	}

	/**
	 * Imports a version of the fixture theme the way a commit to SVN does.
	 *
	 * @param array<string, string> $status      The theme's existing versions and their statuses.
	 * @param bool                  $ticket_open Whether the previous version's ticket is still open.
	 * @param string                $version     The version committed to SVN.
	 * @return string|false The status the committed version landed in.
	 */
	protected function import_from_svn( array $status, bool $ticket_open, string $version ): string|false {
		$login         = 'svn_status_' . strtolower( wp_generate_password( 8, false ) );
		$this->user_id = wp_create_user( $login, wp_generate_password(), "{$login}@example.org" );

		$this->post_id = wp_insert_post(
			array(
				'post_type'   => 'repopackage',
				'post_status' => 'publish',
				'post_title'  => 'Fixture SVN Status',
				'post_name'   => self::SLUG,
				'post_author' => $this->user_id,
			)
		);
		update_post_meta( $this->post_id, '_status', $status );
		update_post_meta( $this->post_id, '_ticket_id', array( array_key_last( $status ) => 302499 ) );

		$this->upload = new class() extends WPORG_Themes_Upload {

			/**
			 * Writes the committed version in place of an SVN export from themes.svn.wordpress.org.
			 *
			 * @param string $url         The SVN URL to export, ending in the version.
			 * @param string $destination The local directory to export into.
			 * @return bool
			 */
			protected function svn_export( $url, $destination ): bool {
				$version = basename( untrailingslashit( $url ) );

				// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Test fixture in a temporary directory.
				file_put_contents( $destination . '/style.css', "/*\nTheme Name: Fixture SVN Status\nDescription: A fixture.\nAuthor: Fixture Author\nVersion: {$version}\nTags: blog\n*/\n" );
				file_put_contents( $destination . '/screenshot.png', '' );
				// phpcs:enable

				return true;
			}
		};

		$this->upload->trac = $this->create_trac_double( $ticket_open );

		// The import prints the Theme Check results.
		ob_start();
		try {
			$result = $this->upload->process_update_from_svn( self::SLUG, $version, 1234, $login, 'Fixture commit' );
		} finally {
			ob_end_clean();
		}

		$this->assertTrue( $result );

		return wporg_themes_get_version_status( $this->post_id, $version );
	}

	/**
	 * A version committed to SVN lands in the status an upload of it would.
	 *
	 * @dataProvider data_svn_import_status
	 *
	 * @param array<string, string> $status      The theme's existing versions and their statuses.
	 * @param bool                  $ticket_open Whether the previous version's ticket is still open.
	 * @param string                $version     The version committed to SVN.
	 * @param string                $expected    The status the committed version should land in.
	 * @return void
	 */
	public function test_svn_import_lands_in_the_upload_status( array $status, bool $ticket_open, string $version, string $expected ): void {
		$this->assertSame( $expected, $this->import_from_svn( $status, $ticket_open, $version ) );

		// Only a version approved without a human review is queued for a scan.
		$this->assertSame( 'approved' === $expected, (bool) wp_next_scheduled( 'theme_directory_release_scan', array( $this->post_id, $version ) ) );
	}

	/**
	 * Data provider for test_svn_import_lands_in_the_upload_status().
	 *
	 * @return array<string, array{0: array<string, string>, 1: bool, 2: string, 3: string}>
	 */
	public static function data_svn_import_status(): array {
		return array(
			'update to a live version'           => array(
				array( '1.0' => 'live' ),
				false,
				'1.1',
				'approved',
			),
			'previous version was not approved'  => array(
				array(
					'1.0' => 'live',
					'1.1' => 'old',
				),
				false,
				'1.2',
				'new',
			),
			'previous version is back in review' => array(
				array(
					'1.0' => 'live',
					'1.1' => 'new',
				),
				true,
				'1.2',
				'new',
			),
		);
	}
}
