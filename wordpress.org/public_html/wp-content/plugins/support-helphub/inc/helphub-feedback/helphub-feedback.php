<?php
/**
 * Keeps article feedback between its author and the people who edit articles.
 *
 * Feedback is stored as approved comments, which WordPress and Jetpack publish wherever comments are read.
 *
 * @package HelpHub
 */

declare( strict_types = 1 );

namespace WordPressdotorg\HelpHub\Feedback;

/**
 * Leaves feedback out of comment queries.
 *
 * @param \WP_Comment_Query $query The comment query.
 */
function exclude_from_queries( \WP_Comment_Query $query ): void {
	if ( current_user_can( 'edit_posts' ) ) {
		return;
	}

	$post_types = wp_parse_list( $query->query_vars['post_type'] );
	if ( ! $post_types || in_array( 'any', $post_types, true ) ) {
		$post_types = get_post_types();
	}
	$post_types = array_diff( $post_types, array( 'helphub_article' ) );

	// An empty list would lift the restriction.
	$query->query_vars['post_type'] = $post_types ? $post_types : array( 'none' );
}
add_action( 'pre_get_comments', __NAMESPACE__ . '\exclude_from_queries' );

/**
 * Leaves feedback out of comment feeds.
 *
 * @param string $where The WHERE clause of the feed's comment query.
 * @return string The clause, without comments on articles.
 */
function exclude_from_feeds( string $where ): string {
	global $wpdb;

	return $where . " AND {$wpdb->comments}.comment_post_ID NOT IN ( SELECT ID FROM {$wpdb->posts} WHERE post_type = 'helphub_article' )";
}
add_filter( 'comment_feed_where', __NAMESPACE__ . '\exclude_from_feeds' );

/**
 * Refuses to return a single piece of feedback through the REST API.
 *
 * @param \WP_REST_Response|\WP_Error $response The response.
 * @param \WP_Comment                 $comment  The comment.
 * @param \WP_REST_Request            $request  The request.
 * @return \WP_REST_Response|\WP_Error The response, or an error for feedback the user may not read.
 */
function restrict_rest_response( \WP_REST_Response|\WP_Error $response, \WP_Comment $comment, \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
	if ( 'helphub_article' !== get_post_type( (int) $comment->comment_post_ID ) || current_user_can( 'edit_posts' ) ) {
		return $response;
	}

	// Creating a comment fails on an error here, and only echoes what its author just wrote.
	if ( $request->is_method( 'POST' ) ) {
		return $response;
	}

	return new \WP_Error(
		'rest_cannot_read',
		__( 'Sorry, you are not allowed to read this comment.', 'wporg-forums' ),
		array( 'status' => rest_authorization_required_code() )
	);
}
add_filter( 'rest_prepare_comment', __NAMESPACE__ . '\restrict_rest_response', 10, 3 );

/**
 * Keeps comments out of the WordPress.com API, whose single comment endpoint can't be filtered by post type.
 *
 * @param string[] $types The comment types the API returns.
 * @return string[] The types, or none for users who may not read feedback.
 */
function restrict_wpcom_api( array $types ): array {
	return current_user_can( 'edit_posts' ) ? $types : array();
}
add_filter( 'jetpack_json_api_comment_types', __NAMESPACE__ . '\restrict_wpcom_api' );

/**
 * Keeps a feedback author's name out of the form title when a URL asks to reply to their feedback.
 *
 * @param array $defaults The comment form arguments.
 * @return array The arguments, with the same title whether or not the form replies to a comment.
 */
function anonymize_reply_title( array $defaults ): array {
	if ( 'helphub_article' === get_post_type() ) {
		$defaults['title_reply_to'] = $defaults['title_reply'];
	}

	return $defaults;
}
add_filter( 'comment_form_defaults', __NAMESPACE__ . '\anonymize_reply_title', 20 );
