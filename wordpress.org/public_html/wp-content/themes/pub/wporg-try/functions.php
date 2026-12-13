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
add_filter( 'wp_robots', __NAMESPACE__ . '\keep_preview_out_of_search' );
add_filter( 'jetpack_open_graph_tags', __NAMESPACE__ . '\open_graph_tags' );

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

/**
 * Keep the preview page out of search results: it only has something to show in a
 * tab the demo opened.
 *
 * @param array $robots The robots meta tag's directives.
 *
 * @return array
 */
function keep_preview_out_of_search( $robots ) {
	return is_page( 'preview' ) ? wp_robots_no_robots( $robots ) : $robots;
}

/**
 * Describe the demo where its link is shared. The front page has no content of its
 * own to take a description from.
 *
 * @param array $tags Optional. Open Graph tags.
 *
 * @return array Filtered Open Graph tags.
 */
function open_graph_tags( $tags = array() ) {
	if ( ! is_front_page() ) {
		return $tags;
	}

	// Use `name=""` for description, as the other WordPress.org themes do.
	add_filter(
		'jetpack_open_graph_output',
		function ( $html ) {
			return str_replace( '<meta property="description"', '<meta name="description"', $html );
		}
	);

	$title = get_bloginfo( 'name' );
	$desc  = __( 'Explore a live WordPress site right in your browser. No sign-up, no hosting.', 'wporg' );

	$tags['og:type']             = 'website';
	$tags['og:title']            = $title;
	$tags['og:description']      = $desc;
	$tags['og:url']              = home_url( '/' );
	$tags['description']         = $desc;
	$tags['twitter:text:title']  = $title;
	$tags['twitter:description'] = $desc;

	return $tags;
}
