<?php
/**
 * Empty trash for the temporary Playground site.
 *
 * @package wporg
 */

defined( 'ABSPATH' ) || exit;

$trashed = get_posts(
	[
		'post_type'   => get_post_types(),
		'post_status' => 'trash',
		'numberposts' => -1,
		'fields'      => 'ids',
	]
);
foreach ( $trashed as $trashed_id ) {
	wp_delete_post( $trashed_id, true );
}
