<?php
/**
 * The theme for wordpress.org/try/. Its two templates hold only the Try WordPress
 * block: the front page runs the demo, and the page with the slug `preview` shows
 * previews from it.
 *
 * @package wporg
 */

namespace WordPressdotorg\Theme\Try_WordPress;

// Blocks.
require_once __DIR__ . '/src/try-wordpress/index.php';

add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\enqueue_assets' );

// The demo's WordPress has an admin bar of its own; a second one would sit on top of it.
add_filter( 'show_admin_bar', '__return_false' );

/**
 * Enqueue scripts and styles.
 */
function enqueue_assets() {
	// The parent style is registered as `wporg-parent-2021-style`, and will be loaded unless
	// explicitly unregistered. We can load any child-theme overrides by declaring the parent
	// stylesheet as a dependency.
	wp_enqueue_style(
		'wporg-try-style',
		get_stylesheet_directory_uri() . '/style.css',
		array( 'wporg-parent-2021-style' ),
		filemtime( __DIR__ . '/style.css' )
	);
}
