<?php
/**
 * Shows each post's o2 to-do state in the Posts screen of the Polyglots site.
 *
 * The state is a term of o2's `p2_resolved` taxonomy, which o2 registers without
 * any wp-admin UI, and every change is logged in post meta. The front end of the
 * site shows the state, but the Posts screen in wp-admin shows nothing of it.
 *
 * @package WordPressdotorg\I18nTeams
 */

namespace WordPressdotorg\I18nTeams\Posts_List;

use function WordPressdotorg\I18nTeams\Editor_Requests\is_polyglots_site;

/**
 * The taxonomy o2 keeps the to-do state in. Its query var is `resolved`.
 */
const TAXONOMY = 'p2_resolved';

/**
 * The post meta o2 logs state changes in, one entry per change.
 */
const LOG_META_KEY = 'p2_resolved_log';

/**
 * The column's key in the Posts list table.
 */
const COLUMN = 'o2_todo';

/**
 * The value of the `resolved` filter for posts that have no state.
 *
 * That is what o2 calls this state too. It stores no term for it.
 */
const NO_STATE = 'normal';

/**
 * Inits the hooks.
 */
function bootstrap(): void {
	add_filter( 'manage_post_posts_columns', __NAMESPACE__ . '\add_column' );
	add_action( 'manage_post_posts_custom_column', __NAMESPACE__ . '\render_column', 10, 2 );
	add_action( 'restrict_manage_posts', __NAMESPACE__ . '\render_filter' );
	add_action( 'pre_get_posts', __NAMESPACE__ . '\query_posts_without_state' );
	add_action( 'admin_head-edit.php', __NAMESPACE__ . '\print_styles' );
}

/**
 * Whether the current site keeps o2 to-do states that the Posts screen should show.
 *
 * The taxonomy is only registered where o2's to-do feature is turned on.
 *
 * @return bool
 */
function is_enabled(): bool {
	return is_polyglots_site() && taxonomy_exists( TAXONOMY );
}

/**
 * Gets the labels of the states, by the slugs o2 uses for them.
 *
 * @return string[]
 */
function get_state_labels(): array {
	return [
		'unresolved' => __( 'To-do', 'wporg' ),
		'resolved'   => __( 'Done', 'wporg' ),
		NO_STATE     => __( 'No status', 'wporg' ),
	];
}

/**
 * Gets a post's state.
 *
 * Reads the terms the Posts screen query has already cached for its posts, and
 * like o2, goes by the term's name.
 *
 * @param int $post_id Post ID.
 * @return string `unresolved`, `resolved`, or `normal` when the post has no state.
 */
function get_state( int $post_id ): string {
	$terms = get_the_terms( $post_id, TAXONOMY );
	if ( ! $terms || is_wp_error( $terms ) ) {
		return NO_STATE;
	}

	$name = $terms[0]->name;

	return in_array( $name, [ 'unresolved', 'resolved' ], true ) ? $name : NO_STATE;
}

/**
 * Gets the latest entry of a post's log, when it is the one that marked the post as done.
 *
 * A post can be done without a matching entry, for example when a script set its state.
 * An entry that doesn't name a user or a time, as o2 writes them, is not used.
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
 * Adds the column after the title.
 *
 * @param string[] $columns Column labels, by key.
 * @return string[]
 */
function add_column( $columns ) {
	if ( ! is_enabled() ) {
		return $columns;
	}

	$with_column = [];
	foreach ( $columns as $key => $label ) {
		$with_column[ $key ] = $label;

		if ( 'title' === $key ) {
			$with_column[ COLUMN ] = __( 'To-do', 'wporg' );
		}
	}

	// Keep the column if a plugin has taken the title column away.
	if ( ! isset( $with_column[ COLUMN ] ) ) {
		$with_column[ COLUMN ] = __( 'To-do', 'wporg' );
	}

	return $with_column;
}

/**
 * Shows a post's state, and for a done post, who marked it done and when.
 *
 * @param string $column  Column key.
 * @param int    $post_id Post ID.
 */
function render_column( $column, $post_id ): void {
	if ( COLUMN !== $column || ! is_enabled() ) {
		return;
	}

	$state = get_state( (int) $post_id );

	printf(
		'<span class="wporg-todo-state is-%1$s">%2$s</span>',
		esc_attr( $state ),
		esc_html( get_state_labels()[ $state ] )
	);

	if ( 'resolved' !== $state ) {
		return;
	}

	$entry = get_done_entry( (int) $post_id );
	if ( ! $entry ) {
		return;
	}

	$user      = get_user_by( 'login', $entry['user_login'] );
	$handle    = $user ? $user->user_nicename : $entry['user_login'];
	$name      = $user ? $user->display_name : $entry['user_login'];
	$timestamp = (int) $entry['timestamp'];

	// Two short lines, so the column stays narrow. The date is in the Date column's format; hovering gives the rest.
	printf(
		'<span class="wporg-todo-done-by" title="%1$s">%2$s <span class="wporg-todo-done-on">%3$s</span></span>',
		esc_attr(
			sprintf(
				/* translators: 1: Name of the person who marked the post as done. 2: Date. 3: Time. */
				__( 'Marked done by %1$s on %2$s at %3$s', 'wporg' ),
				$name,
				wp_date( get_option( 'date_format' ), $timestamp ),
				wp_date( get_option( 'time_format' ), $timestamp )
			)
		),
		esc_html(
			sprintf(
				/* translators: %s: Username of the person who marked the post as done. */
				__( 'by @%s', 'wporg' ),
				$handle
			)
		),
		/* translators: Date format for the date a post was marked as done, the same as in the Date column. See https://www.php.net/manual/datetime.format.php */
		esc_html( wp_date( __( 'Y/m/d', 'wporg' ), $timestamp ) )
	);
}

/**
 * Adds a dropdown to filter the posts by state.
 *
 * It uses o2's own `resolved` query var, so To-do and Done need no query changes.
 *
 * @param string $post_type Post type of the screen.
 */
function render_filter( $post_type ): void {
	if ( 'post' !== $post_type || ! is_enabled() ) {
		return;
	}

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Filtering a list, nothing is saved.
	$current = isset( $_GET['resolved'] ) && is_string( $_GET['resolved'] ) ? sanitize_key( $_GET['resolved'] ) : '';

	printf( '<label class="screen-reader-text" for="filter-by-todo-state">%s</label>', esc_html__( 'Filter by to-do state', 'wporg' ) );
	echo '<select name="resolved" id="filter-by-todo-state">';
	printf( '<option value="">%s</option>', esc_html__( 'All to-do states', 'wporg' ) );
	foreach ( get_state_labels() as $slug => $label ) {
		printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $slug ), selected( $current, $slug, false ), esc_html( $label ) );
	}
	echo '</select>';
}

/**
 * Lists the posts that have no state, when the filter asks for them.
 *
 * Those posts have no term to match, so the query asks for posts without one.
 *
 * @param \WP_Query $query The query.
 */
function query_posts_without_state( $query ): void {
	if ( ! is_admin() || ! $query->is_main_query() || NO_STATE !== $query->get( 'resolved' ) || ! is_enabled() ) {
		return;
	}

	$query->set( 'resolved', '' );

	$tax_query   = $query->get( 'tax_query' ) ?: [];
	$tax_query[] = [
		'taxonomy' => TAXONOMY,
		'operator' => 'NOT EXISTS',
	];
	$query->set( 'tax_query', $tax_query );
}

/**
 * Styles the column.
 *
 * On phones the list shows only the title until a row is opened, so the state stays visible there too,
 * lined up with the title: 38px for the checkbox column (2.5em at 14px, and 3px of padding) and the title's 10px,
 * on the side the text starts from, so right-to-left screens line up too.
 * The pill already names the state, so core's column label is left out there.
 * The title is a `th` in current WordPress and a `td` before, so the rules match either.
 */
function print_styles(): void {
	global $typenow;

	if ( 'post' !== $typenow || ! is_enabled() ) {
		return;
	}
	?>
	<style>
		.fixed .column-o2_todo { width: 10%; }
		.wporg-todo-state { display: inline-block; padding: 0 8px; border-radius: 10px; font-size: 12px; line-height: 20px; }
		.wporg-todo-state.is-unresolved { background: #fcf0e3; color: #8a4d00; }
		.wporg-todo-state.is-resolved { background: #e6f4ea; color: #1e6b34; }
		.wporg-todo-state.is-normal { padding-inline-start: 0; color: #646970; }
		.wporg-todo-done-by { display: block; margin-top: 2px; color: #646970; overflow-wrap: anywhere; }
		.wporg-todo-done-on { display: block; }
		@media screen and (max-width: 782px) {
			.wp-list-table tr:not(.inline-edit-row):not(.no-items) .column-primary ~ td.column-o2_todo:not(.hidden) { display: block; padding-inline-start: 48px; }
			.wp-list-table tr:not(.inline-edit-row):not(.no-items) .column-primary ~ td.column-o2_todo::before { content: none; }
		}
	</style>
	<?php
}
