<?php

defined( 'ABSPATH' ) or die();

class WPorg_Handbook_Admin_Notices_Test extends WPorg_Handbook_TestCase {

	public function setUp(): void {
		parent::setUp();

		WPorg_Handbook_Init::init();
	}

	public function tearDown(): void {
		parent::tearDown();

		WPorg_Handbook_Init::reset( true );
	}

	//
	//
	// TESTS
	//
	//


	public function test_class_exists() {
		$this->assertTrue( class_exists( 'WPorg_Handbook_Admin_Notices' ) );
	}

	public function test_hooks_after_setup_theme_to_initialize() {
		$this->assertEquals( 10, has_action( 'plugins_loaded', [ 'WPorg_Handbook_Admin_Notices', 'init' ] ) );
	}

	public function test_registers_default_hooks() {
		$this->assertEquals( 10, has_action( 'admin_notices', [ 'WPorg_Handbook_Admin_Notices' , 'show_new_handbook_message' ] ) );
	}

	/*
	 * show_new_handbook_message()
	 */

	public function test_show_new_handbook_message_shows_nothing_by_default() {
		$this->expectOutputRegex( '~^$~', WPorg_Handbook_Admin_Notices::show_new_handbook_message() );
	}

	public function test_show_new_handbook_message_shows_nothing_on_random_admin_page() {
		set_current_screen( 'tools' );
		$screen = get_current_screen();
		$screen->post_type = 'handbook';

		$this->expectOutputRegex( '~^$~', WPorg_Handbook_Admin_Notices::show_new_handbook_message() );
	}

	public function test_show_new_handbook_message_shows_nothing_on_handbook_listing_for_unhandled_post_status() {
		set_current_screen( 'edit' );
		$screen = get_current_screen();
		$screen->post_type = 'handbook';
		$GLOBALS['wp_query']->query_vars['post_status'] = 'draft';

		$this->expectOutputRegex( '~^$~', WPorg_Handbook_Admin_Notices::show_new_handbook_message() );
	}

	public function test_show_new_handbook_message_shows_nothing_on_handbook_listing_with_posts() {
		$this->factory->post->create( [ 'post_type' => 'handbook', 'post_status' => 'publish' ] );
		set_current_screen( 'edit' );
		$screen = get_current_screen();
		$screen->post_type = 'handbook';
		$GLOBALS['wp_query']->query( [ 'post_type' => 'handbook' ] );

		$this->expectOutputRegex( '~^$~', WPorg_Handbook_Admin_Notices::show_new_handbook_message() );
	}

	public function test_show_new_handbook_message_shows_nothing_on_non_handbook_listing() {
		set_current_screen( 'edit' );
		$screen = get_current_screen();
		$screen->post_type = 'post';

		$this->expectOutputRegex( '~^$~', WPorg_Handbook_Admin_Notices::show_new_handbook_message() );
	}

	public function test_show_new_handbook_message_shows_for_handbook_listing_viewing_all() {
		set_current_screen( 'edit' );
		$screen = get_current_screen();
		$screen->post_type = 'handbook';

		$expected = '<div class="notice notice-success"><p><strong>Welcome to your new handbook!</strong>.+</p></div>' . "\n";

		$this->expectOutputRegex( "~^{$expected}$~", WPorg_Handbook_Admin_Notices::show_new_handbook_message() );
	}

	public function test_show_new_handbook_message_shows_for_handbook_listing_viewing_publish() {
		set_current_screen( 'edit' );
		$screen = get_current_screen();
		$screen->post_type = 'handbook';
		$GLOBALS['wp_query']->query( [ 'post_type' => 'handbook', 'post_status' => 'publish' ] );

		$expected = '<div class="notice notice-success"><p><strong>Welcome to your new handbook!</strong>.+</p></div>' . "\n";

		$this->expectOutputRegex( "~^{$expected}$~", WPorg_Handbook_Admin_Notices::show_new_handbook_message() );
	}

	public function test_show_new_handbook_message_takes_into_account_handbook_post_type_in_message() {
		set_current_screen( 'edit' );
		$screen = get_current_screen();
		$screen->post_type = 'handbook';

		$expected = 'one of the following slugs: <code>handbook</code>, <code>welcome</code>\.';

		$this->expectOutputRegex( "~{$expected}~", WPorg_Handbook_Admin_Notices::show_new_handbook_message() );
	}

	public function test_show_new_handbook_message_takes_into_account_custom_handbook_post_type_in_message() {
		reinit_handbooks( ['plugin-handbook', 'theme-handbook'], 'post_types' );

		set_current_screen( 'edit' );
		$screen = get_current_screen();
		$screen->post_type = 'plugin-handbook';

		$expected = 'one of the following slugs: <code>plugin</code>, <code>welcome</code>, <code>plugin-handbook</code>, <code>handbook</code>\.';

		$this->expectOutputRegex( "~{$expected}~", WPorg_Handbook_Admin_Notices::show_new_handbook_message() );
	}

	//
	// Tests for published status change warning.
	//

	/**
	 * Tests that published status change warning hook is registered.
	 */
	public function test_registers_published_status_change_warning_hooks() {
		$this->assertEquals( 10, has_action( 'enqueue_block_editor_assets', [ 'WPorg_Handbook_Admin_Notices', 'enqueue_published_status_change_warning' ] ) );
	}

	/**
	 * Tests that a block editor warning is enqueued when a user without publish capability edits a published handbook page.
	 */
	public function test_enqueue_published_status_change_warning_for_user_without_publish_cap() {
		$user_id = $this->factory->user->create( [ 'role' => 'contributor' ] );
		$user    = get_userdata( $user_id );
		$user->add_cap( 'edit_handbook_pages' );
		$user->add_cap( 'edit_others_handbook_pages' );
		$user->add_cap( 'edit_published_handbook_pages' );
		wp_set_current_user( $user_id );

		$post_id = $this->factory->post->create(
			[
				'post_type'   => 'handbook',
				'post_status' => 'publish',
			]
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Set global post context for admin screen test.
		$GLOBALS['post'] = get_post( $post_id );

		set_current_screen( 'post' );
		$screen            = get_current_screen();
		$screen->post_type = 'handbook';

		if ( ! wp_script_is( 'wp-edit-post', 'registered' ) ) {
			wp_register_script( 'wp-edit-post', '' );
		}
		wp_scripts()->add_data( 'wp-edit-post', 'after', [] );

		WPorg_Handbook_Admin_Notices::enqueue_published_status_change_warning();

		$after = wp_scripts()->get_data( 'wp-edit-post', 'after' );
		$this->assertIsArray( $after );
		$this->assertStringContainsString( 'Warning: You do not have permission to publish handbook pages.', implode( "\n", $after ) );
	}

	/**
	 * Tests that no warning is enqueued when a user with publish capability edits a published handbook page.
	 */
	public function test_enqueue_published_status_change_warning_shows_nothing_for_user_with_publish_cap() {
		$user_id = $this->factory->user->create( [ 'role' => 'administrator' ] );
		$user    = get_userdata( $user_id );
		$user->add_cap( 'publish_handbook_pages' );
		wp_set_current_user( $user_id );

		$post_id = $this->factory->post->create(
			[
				'post_type'   => 'handbook',
				'post_status' => 'publish',
			]
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Set global post context for admin screen test.
		$GLOBALS['post'] = get_post( $post_id );

		set_current_screen( 'post' );
		$screen            = get_current_screen();
		$screen->post_type = 'handbook';

		if ( ! wp_script_is( 'wp-edit-post', 'registered' ) ) {
			wp_register_script( 'wp-edit-post', '' );
		}
		wp_scripts()->add_data( 'wp-edit-post', 'after', [] );

		WPorg_Handbook_Admin_Notices::enqueue_published_status_change_warning();

		$this->assertEmpty( wp_scripts()->get_data( 'wp-edit-post', 'after' ) );
	}

	/**
	 * Tests that no warning is enqueued when editing a draft handbook page.
	 */
	public function test_enqueue_published_status_change_warning_shows_nothing_for_draft_page() {
		$user_id = $this->factory->user->create( [ 'role' => 'contributor' ] );
		$user    = get_userdata( $user_id );
		$user->add_cap( 'edit_handbook_pages' );
		$user->add_cap( 'edit_published_handbook_pages' );
		wp_set_current_user( $user_id );

		$post_id = $this->factory->post->create(
			[
				'post_type'   => 'handbook',
				'post_status' => 'draft',
			]
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Set global post context for admin screen test.
		$GLOBALS['post'] = get_post( $post_id );

		set_current_screen( 'post' );
		$screen            = get_current_screen();
		$screen->post_type = 'handbook';

		if ( ! wp_script_is( 'wp-edit-post', 'registered' ) ) {
			wp_register_script( 'wp-edit-post', '' );
		}
		wp_scripts()->add_data( 'wp-edit-post', 'after', [] );

		WPorg_Handbook_Admin_Notices::enqueue_published_status_change_warning();

		$this->assertEmpty( wp_scripts()->get_data( 'wp-edit-post', 'after' ) );
	}

}
