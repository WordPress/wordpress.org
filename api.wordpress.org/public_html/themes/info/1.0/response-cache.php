<?php
/**
 * Response cache for the Themes API.
 *
 * Decides which requests can be answered from the object cache without loading WordPress.
 * Declares functions and constants only, and runs before WordPress is loaded.
 *
 * phpcs:disable WordPress.Security.NonceVerification -- Stateless public API endpoint.
 *
 * @package WordPressdotorg\API\Themes
 */

namespace WordPressdotorg\API\Themes\Info;

const CACHE_GROUP     = 'theme_api_info';
const CACHE_EXPIRY    = 300; // 5 minutes. The longest that a cached response can be out of date.
const CACHE_MAX_BYTES = 524288; // 512 KB. Well below the 1 MB Memcached item limit.

/**
 * The `fields` that `Themes_API::fill_theme()` reads. A test keeps this in sync.
 */
const KNOWN_FIELDS = array(
	'active_installs',
	'creation_time',
	'description',
	'downloaded',
	'downloadlink',
	'extended_author',
	'external_repository_url',
	'external_support_url',
	'homepage',
	'is_commercial',
	'is_community',
	'last_updated',
	'parent',
	'photon_screenshots',
	'rating',
	'ratings',
	'requires',
	'requires_php',
	'reviews_url',
	'screenshot_count',
	'screenshot_url',
	'screenshots',
	'sections',
	'tags',
	'template',
	'theme_url',
	'trac_tickets',
	'upload_date',
	'versions',
);

/**
 * The `fields` that WordPress sends, but that do not change the response.
 */
const IGNORED_FIELDS = array( 'num_ratings', 'tested' );

/**
 * Returns the cache key for a request, or an empty string if the request must not be cached.
 *
 * Only the requests that WordPress sends all the time are cached. Everything the response depends on has
 * to be part of the key, so a request with any parameter that is not known here is not cached. That covers
 * searches, tags, authors, bulk lookups, and favorites.
 *
 * @param string $api_version The API version.
 * @param string $action      The API action.
 * @param mixed  $request     The request, before `Themes_API` changes it.
 * @param string $format      The response format, 'json' or 'php'.
 * @return string The cache key, or an empty string.
 */
function get_response_cache_key( $api_version, $action, $request, $format ) {
	// Skip visitors with cookies, and anything unexpected that code loaded with WordPress could react to.
	if ( $_COOKIE || array_diff_key( $_GET + $_POST, array_flip( array( 'action', 'request', 'callback' ) ) ) ) {
		return '';
	}

	// Download links use the scheme of the request. Only HTTPS is cached, so that neither scheme gets the links of the other.
	if ( ! is_https_request() ) {
		return '';
	}

	$args = $request ? (array) $request : array();

	// `Themes_API` treats null like a parameter that was not sent.
	$args = array_filter(
		$args,
		static function ( $value ) {
			return null !== $value;
		}
	);

	switch ( $action ) {
		case 'theme_information':
			$allowed = array( 'slug', 'fields' );
			break;

		case 'query_themes':
			$allowed = array( 'browse', 'page', 'per_page', 'fields' );

			// Browse listings only, up to the page size that WordPress asks for. Favorites belong to a user.
			if (
				! in_array( $args['browse'] ?? '', array( 'popular', 'new', 'updated', 'featured' ), true ) ||
				! is_int_between( $args['page'] ?? 1, 1, 100 ) ||
				! is_int_between( $args['per_page'] ?? 1, 1, 100 )
			) {
				return '';
			}
			break;

		case 'hot_tags':
			$allowed = array( 'number' );

			if ( ! is_int_between( $args['number'] ?? 1, 1, 1000 ) ) {
				return '';
			}
			break;

		case 'feature_list':
			// Older versions of the API read the WordPress version from the user agent.
			if ( version_compare( $api_version, '1.2', '<' ) ) {
				return '';
			}

			$allowed = array();
			break;

		default:
			return '';
	}

	$allowed[] = 'locale';
	$allowed[] = 'wp_version';

	if ( array_diff_key( $args, array_flip( $allowed ) ) ) {
		return '';
	}

	// The format of a WordPress locale, such as `de`, `de_DE`, or `de_DE_formal`.
	if (
		isset( $args['locale'] ) &&
		( ! is_string( $args['locale'] ) || ! preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?(_(ao90|formal|informal|latin|valencia|xemoji|xpirate))?\z/', $args['locale'] ) )
	) {
		return '';
	}

	// WordPress sends the first three characters of its version.
	if ( isset( $args['wp_version'] ) && ( ! is_string( $args['wp_version'] ) || ! preg_match( '/^\d{1,2}\.\d?\z/', $args['wp_version'] ) ) ) {
		return '';
	}

	// Only the feature list depends on the WordPress version.
	if ( 'feature_list' !== $action ) {
		unset( $args['wp_version'] );
	}

	// The same number can be sent as `1`, `'1'` or `'01'`.
	foreach ( array( 'page', 'per_page', 'number' ) as $field ) {
		if ( isset( $args[ $field ] ) ) {
			$args[ $field ] = (int) $args[ $field ];
		}
	}

	if ( isset( $args['fields'] ) ) {
		$args['fields'] = normalize_fields( $args['fields'] );

		if ( null === $args['fields'] ) {
			return '';
		}

		// Nothing left that changes the response, which is the same as not sending any.
		if ( ! $args['fields'] ) {
			unset( $args['fields'] );
		}
	}

	$last_changed = get_last_changed_hash();
	if ( ! $last_changed ) {
		return '';
	}

	ksort( $args );

	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only hashed. Keeps the types apart, unlike JSON.
	return $action . ':' . md5( serialize( array( (string) $api_version, $format, $args ) ) ) . ':' . $last_changed;
}

/**
 * Checks whether this is an HTTPS request, with the same rules as `is_ssl()`, which needs WordPress.
 *
 * @return bool Whether this is an HTTPS request.
 */
function is_https_request() {
	if ( isset( $_SERVER['HTTPS'] ) ) {
		return in_array( strtolower( (string) $_SERVER['HTTPS'] ), array( 'on', '1' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared.
	}

	return isset( $_SERVER['SERVER_PORT'] ) && 443 === (int) $_SERVER['SERVER_PORT'];
}

/**
 * Returns a hash of the time that the posts of the theme directory last changed.
 *
 * WordPress updates the time when a post is saved, and through `added_post_meta`, `updated_post_meta` and
 * `deleted_post_meta` when metadata is. That covers versions and their status, suspensions, and active installs.
 * Ratings, download counts, authors, terms and translations are stored elsewhere, and wait for the expiry.
 *
 * @param bool $force Whether to skip the copy that this request may already have in memory.
 * @return string The hash, or an empty string if the time is not known.
 */
function get_last_changed_hash( $force = false ) {
	$last_changed = wp_cache_get( 'last_changed', 'posts', $force );

	return $last_changed ? md5( (string) $last_changed ) : '';
}

/**
 * Normalizes the `fields` parameter the way that `Themes_API::__construct()` does.
 *
 * WordPress is not loaded yet, so `wp_is_numeric_array()` and `wp_validate_boolean()` are not available.
 * The order of the fields does not change the response, because `Themes_API::fill_theme()` has its own.
 *
 * @param mixed $fields The fields: a comma-separated string, a list of names, or a map of names to booleans.
 * @return bool[]|null The fields that change the response, sorted by name. Null if the request must not be cached.
 */
function normalize_fields( $fields ) {
	if ( is_string( $fields ) ) {
		$fields = explode( ',', $fields, 51 );
	}

	if ( ! $fields || ! is_array( $fields ) || count( $fields ) > 50 ) {
		return null;
	}

	$is_list    = ! array_filter( array_keys( $fields ), 'is_string' );
	$normalized = array();

	foreach ( $fields as $name => $value ) {
		if ( is_string( $value ) ) {
			$value = trim( $value );
		}

		if ( $is_list ) {
			$name  = $value;
			$value = true;
		} elseif ( in_array( is_string( $value ) ? strtolower( $value ) : $value, array( true, 1, '1', 'true' ), true ) ) {
			$value = true;
		} elseif ( in_array( is_string( $value ) ? strtolower( $value ) : $value, array( false, 0, '0', '', 'false' ), true ) ) {
			$value = false;
		} else {
			return null;
		}

		if ( in_array( $name, KNOWN_FIELDS, true ) ) {
			$normalized[ $name ] = $value;
		} elseif ( ! in_array( $name, IGNORED_FIELDS, true ) ) {
			return null;
		}
	}

	ksort( $normalized );

	return $normalized;
}

/**
 * Checks for a whole number within a range, either as an integer or as a string of digits.
 *
 * @param mixed $value The value.
 * @param int   $min   The lowest number allowed.
 * @param int   $max   The highest number allowed.
 * @return bool Whether the value is a whole number within the range.
 */
function is_int_between( $value, $min, $max ) {
	return ( is_int( $value ) || ( is_string( $value ) && ctype_digit( $value ) ) ) && $value >= $min && $value <= $max;
}

/**
 * Sends a cached response.
 *
 * @param string $cache_key The cache key. Empty if the request must not be cached.
 * @return bool Whether a response was sent.
 */
function send_cached_response( $cache_key ) {
	$cached = $cache_key ? wp_cache_get( $cache_key, CACHE_GROUP ) : false;

	if ( ! is_array( $cached ) || ! isset( $cached['headers'], $cached['body'] ) ) {
		return false;
	}

	foreach ( $cached['headers'] as $header ) {
		header( $header, false );
	}

	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Themes API response body in the requested format; escaping would corrupt it.
	echo $cached['body'];

	return true;
}

/**
 * Caches a response, unless it is an error, empty, incomplete, or too large.
 *
 * @param string      $cache_key The cache key. Empty if the request must not be cached.
 * @param \Themes_API $api      The API object that made the response.
 * @param string      $body      The response body.
 * @param string[]    $headers   The headers that were added while making the response.
 */
function cache_response( $cache_key, $api, $body, $headers ) {
	global $wpdb, $EZSQL_ERROR; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Core global.

	if (
		! $cache_key ||
		200 !== http_response_code() ||
		// Listings without themes and themes that were not found are not worth keeping either.
		empty( $api->response ) ||
		isset( $api->response->error ) ||
		( isset( $api->response->themes ) && ! $api->response->themes ) ||
		// `last_error` only covers the last query, `$EZSQL_ERROR` has all of them.
		! empty( $wpdb->last_error ) ||
		! empty( $EZSQL_ERROR ) || // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Core global.
		! is_string( $body ) ||
		strlen( $body ) > CACHE_MAX_BYTES ||
		// These are meant for one visitor.
		preg_grep( '/^(Set-Cookie|Access-Control-[\w-]+|Location):/i', $headers ) ||
		// WordPress has the final say on the scheme.
		! is_ssl() ||
		// Either a theme was saved in the meantime, or the key was made with the time of another site.
		! str_ends_with( $cache_key, ':' . get_last_changed_hash( true ) )
	) {
		return;
	}

	wp_cache_set( $cache_key, compact( 'headers', 'body' ), CACHE_GROUP, CACHE_EXPIRY );
}
