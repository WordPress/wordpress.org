<?php
/**
 * Block Name: Try WordPress
 * Description: A live WordPress site in the visitor's browser, powered by WordPress Playground.
 *
 * @package wporg
 */

namespace WordPressdotorg\Theme\Try_WordPress\Block;

add_action( 'init', __NAMESPACE__ . '\init' );

/**
 * Registers the block using the metadata loaded from the `block.json` file.
 */
function init() {
	register_block_type(
		dirname( __DIR__, 2 ) . '/build/try-wordpress',
		array(
			'render_callback' => __NAMESPACE__ . '\render',
		)
	);
}

/**
 * Render the element the view script starts in, and tell it where things are.
 *
 * The demo runs on the front page or on a page of its own, and shows previews on a
 * page below it whose slug is `preview`. That one's block has `{"view":"preview"}`.
 *
 * @param array $attributes Block attributes.
 *
 * @return string Returns the block markup.
 */
function render( $attributes ) {
	$is_preview = 'preview' === ( $attributes['view'] ?? 'try' );

	if ( $is_preview ) {
		$parent      = wp_get_post_parent_id( get_the_ID() );
		$home_url    = $parent ? get_permalink( $parent ) : home_url( '/' );
		$preview_url = get_permalink();
	} else {
		$home_url    = is_front_page() ? home_url( '/' ) : get_permalink();
		$preview_url = trailingslashit( $home_url ) . 'preview/';
	}

	$wrapper_attributes = get_block_wrapper_attributes(
		array(
			'data-view'        => $is_preview ? 'preview' : 'try',
			'data-assets-url'  => esc_url( get_theme_file_uri( 'assets' ) ),
			'data-preview-url' => esc_url( $preview_url ),
			'data-home-url'    => esc_url( $home_url ),
			// The demo's WordPress runs in this site's language.
			'data-locale'      => esc_attr( get_locale() ),
		)
	);

	return sprintf(
		'<div %1$s><noscript>%2$s</noscript></div>',
		$wrapper_attributes,
		esc_html__( 'Try WordPress runs in your browser, and needs JavaScript to do it.', 'wporg' )
	);
}
