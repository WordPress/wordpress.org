<?php
/**
 * Media links for the temporary Playground site.
 *
 * @package wporg
 */

defined( 'ABSPATH' ) || exit;

// The import points a post's pictures at the copies it made, but not its sound or video. Point those too.

global $wpdb;
$copies = [];
foreach ( get_posts(
	[
		'post_type'   => 'attachment',
		'post_status' => 'any',
		'numberposts' => -1,
		'fields'      => 'ids',
	]
) as $attachment_id ) {
	$copies[ 'https://media.try-wordpress.invalid/' . wp_basename( get_attached_file( $attachment_id ) ) ] = wp_get_attachment_url( $attachment_id );
}
$like = '%' . $wpdb->esc_like( 'https://media.try-wordpress.invalid/' ) . '%';
foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_content FROM $wpdb->posts WHERE post_content LIKE %s", $like ) ) as $demo_post ) {
	$wpdb->update( $wpdb->posts, [ 'post_content' => strtr( $demo_post->post_content, $copies ) ], [ 'ID' => $demo_post->ID ] );
	clean_post_cache( $demo_post->ID );
}
foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM $wpdb->postmeta WHERE meta_key = 'enclosure' AND meta_value LIKE %s", $like ) ) as $meta ) {
	$wpdb->update( $wpdb->postmeta, [ 'meta_value' => strtr( $meta->meta_value, $copies ) ], [ 'meta_id' => $meta->meta_id ] );
}
wp_cache_flush();
