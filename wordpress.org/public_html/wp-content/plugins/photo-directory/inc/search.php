<?php
/**
 * Search functionality.
 *
 * @package WordPressdotorg\Photo_Directory
 */

namespace WordPressdotorg\Photo_Directory;

class Search {

	/**
	 * Initializes component.
	 */
	public static function init() {
		add_action( 'pre_get_posts',        [ __CLASS__, 'default_search_to_only_photos' ] );
		add_filter( 'posts_join',           [ __CLASS__, 'tag_join_for_search' ], 10, 2 );
		add_filter( 'posts_search',         [ __CLASS__, 'limit_partial_matching' ], 9, 2 );
		add_filter( 'posts_search',         [ __CLASS__, 'tag_where_for_search' ], 10, 2 );
		add_filter( 'posts_groupby',        [ __CLASS__, 'tag_groupby_for_search' ], 10, 2 );
		add_filter( 'posts_search_orderby', [ __CLASS__, 'tag_orderby_for_search' ], 10, 2 );

		// Disable ElasticSearch so that the search customization can take effect.
		add_filter( 'jetpack_search_should_handle_query', '__return_false' );
	}

	/**
	 * Determines if the request is for a frontend search.
	 *
	 * @param WP_Query $query The WP_Query object.
	 * @return bool True if request is for a frontend search, else false.
	 */
	public static function is_search( $query ) {
		return ! is_admin() && $query->is_search() && $query->is_main_query();
	}

	/**
	 * Determines if the search query matches the username of a contributor.
	 *
	 * The search must be solely for the user's nicename and a found user must
	 * also have a published photo.
	 *
	 * @param string $search The search string.
	 * @return WP_User|false The user if the search matches a contributor, else false.
	 */
	public static function query_matches_username( $search ) {
		$matches = false;

		if ( preg_match( '/^[a-zA-Z0-9_]{3,}$/', $search ) ) {
			$user = get_user_by( 'slug', $search );
			if ( $user && User::count_published_photos( $user->ID ) ) {
				$matches = $user;
			}
		}

		return $matches;
	}

	/**
	 * Changes default search to search only photos.
	 *
	 * @param WP_Query $query The WP_Query object.
	 */
	public static function default_search_to_only_photos( $query ) {
		if ( self::is_search( $query ) ) {
			$query->set( 'post_type', Registrations::get_post_type() );
			$query->set( 'post_status', [ 'publish' ] );
		}
	}

	/**
	 * Customizes the JOIN clause for frontend searches.
	 *
	 * Searches should also check for tags, so join those tables.
	 *
	 *
	 * @param string   $join  The JOIN clause of the query.
	 * @param WP_Query $query The WP_Query object.
	 * @return string
	 */
	public static function tag_join_for_search( $join, $query ) {
		global $wpdb;

		if ( self::is_search( $query ) ) {
			$join .= "
				LEFT JOIN
					{$wpdb->term_relationships} AS tr_search ON {$wpdb->posts}.ID = tr_search.object_id
				LEFT JOIN
					{$wpdb->term_taxonomy} AS tt_search ON tt_search.term_taxonomy_id = tr_search.term_taxonomy_id
				LEFT JOIN
					{$wpdb->terms} AS t_search ON t_search.term_id = tt_search.term_id
			  ";
		}

		return $join;
	}

	/**
	 * Limits partial matching of search terms to at least being at the start of
	 * a matching term.
	 *
	 * @param string   $where Search SQL for WHERE clause.
	 * @param WP_Query $query The current WP_Query object.
	 * @return string
	 */
	public static function limit_partial_matching( $where, $query ) {
		global $wpdb;

		if ( self::is_search( $query ) ) {
			// Until the query runs, wpdb replaces each `%` with a placeholder.
			$wildcard = preg_quote( $wpdb->placeholder_escape(), '/' );
			$where    = preg_replace_callback(
				"/LIKE '{$wildcard}((?:[^'\\\\]|\\\\.)+){$wildcard}'/s",
				[ __CLASS__, 'convert_like_to_word_start_match' ],
				$where
			);
		}

		return $where;
	}

	/**
	 * Converts a LIKE comparison into a REGEXP that matches the start of a word.
	 *
	 * Punctuation around the search term is ignored, and any within it is matched
	 * literally instead of being treated as regular expression syntax.
	 *
	 * @param string[] $matches The LIKE comparison, and its escaped search term at index 1.
	 * @return string
	 */
	protected static function convert_like_to_word_start_match( $matches ) {
		global $wpdb;

		// Undo the escaping for SQL strings, then the escaping for LIKE.
		$term = stripslashes( stripslashes( $wpdb->remove_placeholder_escape( $matches[1] ) ) );
		$term = preg_replace( '/^[^\p{L}\p{M}\p{N}]+|[^\p{L}\p{M}\p{N}]+$/u', '', $term );

		// Without a letter or number there is no word to match the start of.
		if ( null === $term || '' === $term ) {
			return $matches[0];
		}

		return "REGEXP '" . esc_sql( '\\b' . preg_quote( $term, '/' ) ) . "'";
	}

	/**
	 * Customizes the WHERE clause for frontend searches.
	 *
	 * Searches should also check for tags, so also search there.
	 *
	 * @param string   $where Search SQL for WHERE clause.
	 * @param WP_Query $query The WP_Query object.
	 * @return string
	 */
	public static function tag_where_for_search( $where, $query ) {
		global $wpdb;

		if ( self::is_search( $query ) ) {
			$insert_at = strpos( $where, 'OR (' . $wpdb->prefix . 'posts.post_content ' );
			if ( $insert_at ) {
				$or_tag = $wpdb->prepare( "OR
					(
						tt_search.taxonomy = %s
						AND
						t_search.name = %s
					) ",
					Registrations::get_taxonomy( 'tags' ),
					get_query_var('s')
				);
				$where = substr_replace( $where, $or_tag, $insert_at, 0 );
			}
		}

		return $where;
	}

	/**
	 * Customizes the GROUP BY clause for frontend searches.
	 *
	 * Groups posts by ID to avoid duplicates due to the join.
	 *
	 * @param string   $groupby The GROUP BY clause of the query.
	 * @param WP_Query $query   The WP_Query object.
	 * @return string
	 */
	public static function tag_groupby_for_search( $groupby, $query ) {
		global $wpdb;

		if ( self::is_search( $query ) ) {
			$groupby = "{$wpdb->posts}.ID";
		}

		return $groupby;
	}

	/**
	 * Customizes ORDER BY clause for frontend searches to prevent ordering by
	 * post title.
	 *
	 * Unsets the search orderby since results should not be sorted by the
	 * default of post_title since post titles are meaningless. Results will
	 * fall back to being sorted DESC by post_date.
	 *
	 * @param string   $orderby The ORDER BY clause.
	 * @param WP_Query $query   The WP_Query object.
	 * @return string
	 */
	public static function tag_orderby_for_search( $orderby, $query ) {
		if ( self::is_search( $query ) ) {
			$orderby = "";
		}

		return $orderby;
	}

}

add_action( 'plugins_loaded', [ __NAMESPACE__ . '\Search', 'init' ] );
