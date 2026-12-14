<?php
/**
 * Avatar for the temporary Playground site.
 *
 * @package wporg
 */

defined( 'ABSPATH' ) || exit;

// Added by Try WordPress: a Wapuu as the Administrator account's picture.
add_filter(
	'pre_get_avatar_data',
	function ( $args, $id_or_email ) {
		$user = false;
		if ( is_numeric( $id_or_email ) ) {
			$user = get_user_by( 'id', (int) $id_or_email );
		} elseif ( $id_or_email instanceof WP_User ) {
			$user = $id_or_email;
		} elseif ( $id_or_email instanceof WP_Post ) {
			$user = get_user_by( 'id', (int) $id_or_email->post_author );
		} elseif ( $id_or_email instanceof WP_Comment ) {
			$user = $id_or_email->user_id ? get_user_by( 'id', (int) $id_or_email->user_id ) : get_user_by( 'email', $id_or_email->comment_author_email );
		} elseif ( is_string( $id_or_email ) ) {
			$user = get_user_by( 'email', $id_or_email );
		}
		if ( $user && 'admin' === $user->user_login ) {
			$args['url']          = WPMU_PLUGIN_URL . '/trywp-wapuu-avatar.png';
			$args['found_avatar'] = true;
		}
		return $args;
	},
	10,
	2
);
