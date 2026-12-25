<?php
/**
 * Tests the controls and plugin order of the [release-confirmation] listing.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Shortcodes\Release_Confirmation;

require_once __DIR__ . '/fixtures/two-factor-revalidation-stub.php';

/**
 * The release data is checked before the user's capabilities, as a long release
 * history would otherwise need two capability checks per row. These tests cover
 * which users are given which controls, and that settled releases need no checks.
 *
 * @group release-confirmation
 */
#[Group( 'release-confirmation' )]
class Release_Confirmation_Listing_Test extends TestCase {

	/**
	 * Prefix of the plugin slugs under test.
	 *
	 * @var string
	 */
	const PLUGIN_SLUG = 'release-listing-fixture';

	/**
	 * Plugin posts created by the running test.
	 *
	 * @var int[]
	 */
	private array $plugin_ids = array();

	/**
	 * User IDs created by the running test, keyed by role in the test.
	 *
	 * @var int[]
	 */
	private array $user_ids = array();

	/**
	 * Number of plugin_manage_releases checks made.
	 *
	 * @var int
	 */
	private int $cap_checks = 0;

	/**
	 * Creates the users shared by each test.
	 */
	protected function setUp(): void {
		parent::setUp();

		wp_cache_flush();

		foreach ( array( 'committer', 'other_committer', 'support_rep', 'reviewer', 'stranger' ) as $name ) {
			$user_id = wp_insert_user(
				array(
					'user_login' => "listing-{$name}",
					'user_pass'  => wp_generate_password( 24 ),
					'user_email' => "listing-{$name}@example.invalid",
					'role'       => 'subscriber',
				)
			);
			$this->assertIsInt( $user_id );
			$this->user_ids[ $name ] = $user_id;
		}
		get_user_by( 'id', $this->user_ids['reviewer'] )->add_cap( 'plugin_review' );

		add_filter( 'map_meta_cap', array( $this, 'count_cap_checks' ), 10, 2 );
	}

	/**
	 * Removes every fixture the test created.
	 */
	protected function tearDown(): void {
		global $wpdb;

		remove_filter( 'map_meta_cap', array( $this, 'count_cap_checks' ), 10 );
		wp_set_current_user( 0 );

		foreach ( $this->plugin_ids as $plugin_id ) {
			$wpdb->delete( PLUGINS_TABLE_PREFIX . 'svn_access', array( 'path' => '/' . get_post( $plugin_id )->post_name ) );
			wp_delete_post( $plugin_id, true );
		}
		array_map( 'wp_delete_user', $this->user_ids );
		wp_cache_flush();

		parent::tearDown();
	}

	/**
	 * Counts the release management capability checks.
	 *
	 * @param string[] $caps Primitive capabilities.
	 * @param string   $cap  Capability being checked.
	 * @return string[]
	 */
	public function count_cap_checks( $caps, $cap ) {
		if ( 'plugin_manage_releases' === $cap ) {
			++$this->cap_checks;
		}

		return $caps;
	}

	/**
	 * Creates a published plugin with both committers and the support rep assigned.
	 *
	 * @param string $suffix       Slug suffix.
	 * @param array  $releases     Release rows.
	 * @param string $last_updated Date the plugin was last updated.
	 * @return \WP_Post
	 */
	private function create_plugin( string $suffix, array $releases = array(), string $last_updated = '2020-01-01 00:00:00' ): \WP_Post {
		global $wpdb;

		$slug      = self::PLUGIN_SLUG . "-{$suffix}";
		$plugin_id = wp_insert_post(
			array(
				'post_type'         => 'plugin',
				'post_title'        => $slug,
				'post_name'         => $slug,
				'post_status'       => 'publish',
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', 1 ),
			),
			true
		);
		$this->assertIsInt( $plugin_id );
		$this->plugin_ids[] = $plugin_id;

		update_post_meta( $plugin_id, 'releases', $releases );
		update_post_meta( $plugin_id, 'last_updated', $last_updated );

		foreach ( array( 'listing-committer', 'listing-other_committer' ) as $login ) {
			$wpdb->insert(
				PLUGINS_TABLE_PREFIX . 'svn_access',
				array(
					'path'   => "/{$slug}",
					'user'   => $login,
					'access' => 'rw',
				)
			);
		}
		wp_add_object_terms( $plugin_id, get_user_by( 'login', 'listing-support_rep' )->user_nicename, 'plugin_support_reps' );

		return get_post( $plugin_id );
	}

	/**
	 * Builds a release row that awaits two confirmations.
	 *
	 * @param array $data Values to override.
	 * @return array
	 */
	private static function release( array $data = array() ): array {
		return $data + array(
			'date'                   => 1577836800,
			'tag'                    => '1.0',
			'version'                => '1.0',
			'committer'              => array( 'listing-committer' ),
			'zips_built'             => false,
			'confirmations'          => array(),
			'confirmed'              => false,
			'confirmations_required' => 2,
		);
	}

	/**
	 * Release states, with the controls that each user should be given.
	 *
	 * Users that are not listed must be given no controls at all.
	 *
	 * @return array[]
	 */
	public static function data_controls(): array {
		$confirm = array( 'approve-release', 'discard-release' );
		$rollout = array( 'rollout_strategy' );
		$all     = array_merge( $confirm, $rollout );

		return array(
			'no confirmation required'      => array(
				array(
					'confirmations_required' => 0,
					'confirmed'              => true,
				),
				array(),
			),
			'no confirmation, strategy set' => array(
				array(
					'confirmations_required' => 0,
					'confirmed'              => true,
					'rollout_strategy'       => 'manual-updates-24hr',
				),
				array(),
			),
			'pending'                       => array(
				array(),
				array(
					'committer'       => $all,
					'other_committer' => $all,
					'reviewer'        => $all,
				),
			),
			'pending, one confirmation'     => array(
				array( 'confirmations' => array( 'listing-committer' => 1577836800 ) ),
				array(
					'committer'       => $rollout,
					'other_committer' => $all,
					'reviewer'        => $all,
				),
			),
			'confirmed, no strategy'        => array(
				array( 'confirmed' => true ),
				array(),
			),
			'confirmed, strategy set'       => array(
				array(
					'confirmed'        => true,
					'rollout_strategy' => 'manual-updates-24hr',
				),
				array(
					'committer'       => $rollout,
					'other_committer' => $rollout,
					'reviewer'        => $rollout,
				),
			),
			'discarded an hour ago'         => array(
				array(
					'discarded' => array(
						'user' => 'listing-committer',
						'time' => time() - HOUR_IN_SECONDS,
					),
				),
				array( 'reviewer' => array( 'undo-discard' ) ),
			),
			'discarded three days ago'      => array(
				array(
					'discarded' => array(
						'user' => 'listing-committer',
						'time' => time() - 3 * DAY_IN_SECONDS,
					),
				),
				array(),
			),
		);
	}

	/**
	 * Each user is only given the controls they may use.
	 *
	 * @dataProvider data_controls
	 *
	 * @param array $data     Release data.
	 * @param array $expected Expected controls, keyed by user.
	 */
	#[DataProvider( 'data_controls' )]
	public function test_controls_per_user( array $data, array $expected ): void {
		$plugin  = $this->create_plugin( 'controls' );
		$release = self::release( $data );

		foreach ( array( 'logged_out' => 0 ) + $this->user_ids as $name => $user_id ) {
			wp_set_current_user( $user_id );

			$html = Release_Confirmation::get_actions( $plugin, $release ) . Release_Confirmation::get_rollout_strategy( $plugin, $release );

			$controls = array_values(
				array_filter(
					array( 'approve-release', 'discard-release', 'undo-discard', 'rollout_strategy' ),
					function ( $control ) use ( $html ) {
						return str_contains( $html, $control );
					}
				)
			);

			$this->assertSame( $expected[ $name ] ?? array(), $controls, "Controls for {$name}." );

			if ( ! $controls ) {
				$this->assertSame( '', $html, "Output for {$name}." );
			}
		}
	}

	/**
	 * Releases that can have no controls don't need a capability check.
	 */
	public function test_settled_releases_need_no_capability_checks(): void {
		$plugin = $this->create_plugin( 'settled' );
		wp_set_current_user( $this->user_ids['committer'] );

		foreach ( array( 0, 2 ) as $confirmations_required ) {
			$release = self::release(
				array(
					'confirmations_required' => $confirmations_required,
					'confirmed'              => true,
				)
			);

			$this->assertSame( '', Release_Confirmation::get_actions( $plugin, $release ) );
			$this->assertSame( '', Release_Confirmation::get_rollout_strategy( $plugin, $release ) );
		}
		$this->assertSame( 0, $this->cap_checks );

		Release_Confirmation::get_actions( $plugin, self::release() );
		$this->assertSame( 1, $this->cap_checks, 'A pending release has to be checked.' );

		Release_Confirmation::get_rollout_strategy( $plugin, self::release() );
		$this->assertSame( 2, $this->cap_checks, 'A pending release has to be checked.' );
	}

	/**
	 * Old release rows without the confirmation keys have no controls, and raise no warnings.
	 */
	public function test_missing_keys(): void {
		$plugin = $this->create_plugin( 'missing' );
		wp_set_current_user( $this->user_ids['committer'] );

		$warnings = array();
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Restored below.
		set_error_handler(
			function ( $errno, $message ) use ( &$warnings ) {
				$warnings[] = $message;
				return true;
			}
		);

		$release = array(
			'date'    => 1577836800,
			'tag'     => '1.0',
			'version' => '1.0',
		);
		$output  = Release_Confirmation::get_actions( $plugin, $release ) . Release_Confirmation::get_rollout_strategy( $plugin, $release );

		restore_error_handler();

		$this->assertSame( '', $output );
		$this->assertSame( array(), $warnings );
	}

	/**
	 * Plugins are listed by their latest release or update, and ties keep their order.
	 */
	public function test_plugin_order(): void {
		$release = self::release(
			array(
				'confirmed'              => true,
				'confirmations_required' => 0,
			)
		);

		$this->create_plugin( 'a-tie', array( $release ) );
		$this->create_plugin( 'b-none' );
		$this->create_plugin( 'c-old', array( array( 'date' => 1262304000 ) + $release ), '2010-01-01 00:00:00' );
		// The latest release is not always the first one listed.
		$this->create_plugin( 'd-release', array( $release, array( 'date' => 1735689600 ) + $release ) );
		$this->create_plugin( 'e-updated', array( $release ), '2024-01-01 00:00:00' );
		$this->create_plugin( 'f-tie', array( $release ) );

		wp_set_current_user( $this->user_ids['committer'] );
		$html = Release_Confirmation::display();

		preg_match_all( '/<h2 id="releases-' . self::PLUGIN_SLUG . '-([^"]+)"/', $html, $matches );
		$this->assertSame( array( 'd-release', 'e-updated', 'a-tie', 'b-none', 'f-tie', 'c-old' ), $matches[1] );
		$this->assertSame( 0, $this->cap_checks );
	}
}
