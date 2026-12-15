<?php
/**
 * Remove default content for the temporary Playground site.
 *
 * @package wporg
 */

defined( 'ABSPATH' ) || exit;

foreach ( [ [ 'hello-world', 'post' ], [ 'sample-page', 'page' ], [ 'privacy-policy', 'page' ] ] as [ $slug, $post_type_name ] ) {
	$default_post = get_page_by_path( $slug, OBJECT, $post_type_name );
	if ( $default_post ) {
		wp_delete_post( $default_post->ID, true );
	}
}
update_option( 'wp_page_for_privacy_policy', 0 );
