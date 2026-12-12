<?php
/**
 * Shows each post's o2 to-do state after its title in the Posts screen of the Polyglots site.
 *
 * The state is a term of o2's `p2_resolved` taxonomy, which o2 registers without
 * any wp-admin UI, and every change is logged in post meta.
 *
 * @package WordPressdotorg\I18nTeams
 */

namespace WordPressdotorg\I18nTeams\Posts_List;

use function WordPressdotorg\I18nTeams\Editor_Requests\is_polyglots_site;

/**
 * The taxonomy o2 keeps the to-do state in.
 */
const TAXONOMY = 'p2_resolved';

/**
 * The post meta o2 logs state changes in, one entry per change.
 */
const LOG_META_KEY = 'p2_resolved_log';

/**
 * Inits the hooks.
 */
function bootstrap(): void {
	// Only in the Posts screen and in its Quick Edit, which draws the row again.
	// Menus also list post states, and use them in place of the post type's name.
	add_action( 'load-edit.php', __NAMESPACE__ . '\show_post_states' );
	add_action( 'wp_ajax_inline-save', __NAMESPACE__ . '\show_post_states', 0 );
	add_action( 'admin_head-edit.php', __NAMESPACE__ . '\print_styles' );
}

/**
 * Starts adding the state to the posts' states.
 */
function show_post_states(): void {
	add_filter( 'display_post_states', __NAMESPACE__ . '\add_post_state', 10, 2 );
}

/**
 * Gets a post's state.
 *
 * Like o2, goes by the term's name. Clearing a to-do stores a `normal` term, which is no state.
 *
 * @param int $post_id Post ID.
 * @return string `unresolved`, `resolved`, or an empty string.
 */
function get_state( int $post_id ): string {
	$terms = get_the_terms( $post_id, TAXONOMY );
	if ( ! $terms || is_wp_error( $terms ) ) {
		return '';
	}

	$name = $terms[0]->name;

	return in_array( $name, [ 'unresolved', 'resolved' ], true ) ? $name : '';
}

/**
 * Gets the latest entry of a post's log, when it is the one that marked the post as done.
 *
 * A post can be done without a matching entry, for example when a script set its state.
 *
 * @param int $post_id Post ID.
 * @return array|null The entry, with `user_login` and `timestamp`, or null.
 */
function get_done_entry( int $post_id ): ?array {
	$log   = get_post_meta( $post_id, LOG_META_KEY, false );
	$entry = $log ? end( $log ) : null;

	if ( ! is_array( $entry ) || 'resolved' !== ( $entry['new_state'] ?? '' ) ) {
		return null;
	}

	$login     = $entry['user_login'] ?? '';
	$timestamp = $entry['timestamp'] ?? 0;
	if ( ! is_string( $login ) || '' === $login || ! is_numeric( $timestamp ) || (int) $timestamp <= 0 ) {
		return null;
	}

	return $entry;
}

/**
 * Adds the state after the title, the way WordPress adds Draft or Pending.
 *
 * A done post also names who marked it done; hovering gives the date and time.
 *
 * @param string[] $post_states Post states, by key.
 * @param \WP_Post $post        The post.
 * @return string[]
 */
function add_post_state( $post_states, $post ) {
	if ( 'post' !== $post->post_type || ! is_polyglots_site() ) {
		return $post_states;
	}

	$state = get_state( $post->ID );
	if ( ! $state ) {
		return $post_states;
	}

	$label = 'resolved' === $state ? __( 'Done', 'wporg' ) : __( 'To-do', 'wporg' );
	$title = '';

	$entry = 'resolved' === $state ? get_done_entry( $post->ID ) : null;
	if ( $entry ) {
		$user      = get_user_by( 'login', $entry['user_login'] );
		$timestamp = (int) $entry['timestamp'];

		/* translators: %s: Username of the person who marked the post as done. */
		$label = sprintf( __( 'Done by @%s', 'wporg' ), $user ? $user->user_nicename : $entry['user_login'] );
		$title = sprintf(
			/* translators: 1: Name of the person who marked the post as done. 2: Date. 3: Time. */
			__( 'Marked done by %1$s on %2$s at %3$s', 'wporg' ),
			$user ? $user->display_name : $entry['user_login'],
			wp_date( get_option( 'date_format' ), $timestamp ),
			wp_date( get_option( 'time_format' ), $timestamp )
		);
	}

	$post_states['o2_todo'] = sprintf(
		'<span class="wporg-todo-state is-%1$s"%2$s>%3$s</span>',
		esc_attr( $state ),
		$title ? ' title="' . esc_attr( $title ) . '"' : '',
		esc_html( $label )
	);

	return $post_states;
}

/**
 * Colors the state.
 */
function print_styles(): void {
	global $typenow;

	if ( 'post' !== $typenow || ! is_polyglots_site() ) {
		return;
	}
	?>
	<style>
		.wporg-todo-state { display: inline-block; padding: 0 8px; border-radius: 10px; font-size: 12px; font-weight: 400; line-height: 20px; overflow-wrap: anywhere; }
		.wporg-todo-state.is-unresolved { background: #fcf0e3; color: #8a4d00; }
		.wporg-todo-state.is-resolved { background: #e6f4ea; color: #1e6b34; }
	</style>
	<?php
}
