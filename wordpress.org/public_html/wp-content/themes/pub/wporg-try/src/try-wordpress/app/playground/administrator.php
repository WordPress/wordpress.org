<?php
/**
 * Administrator for the temporary Playground site.
 *
 * @package wporg
 */

defined( 'ABSPATH' ) || exit;

$user = get_user_by( 'login', 'admin' );
if ( $user ) {
	wp_update_user(
		[
			'ID'           => $user->ID,
			'display_name' => 'Administrator',
			'nickname'     => 'Administrator',
		]
	);
}
