<?php
/**
 * WordPress.org Block Pattern Directory API endpoint.
 *
 * The request is read here, before `main()` loads WordPress, so it has not been slashed.
 *
 * phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash
 *
 * @package WordPressdotorg\API\Patterns
 */

namespace WordPressdotorg\API\Patterns;

/*
 * Supply Block Pattern Directory data to the block editor.
 *
 * This is cached by nginx, so we don't have to worry about the performance costs of loading WP, and don't need to
 * do any any object caching.
 */
main( filter_var( $_SERVER['QUERY_STRING'] ?? '', FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW ) );

/**
 * Last minute rewrite of headers, to correct URLs set by the internal API endpoint, and of photo URLs in the body.
 *
 * @param string $buffer
 * @return string
 */
function flush_handler( $buffer ) {
	$old_headers = headers_list();

	// Remove CORS header added by REST API.
	header_remove( 'access-control-allow-headers' );
	header_remove( 'access-control-expose-headers' );

	$replace = true;

	foreach ( headers_list() as $header ) {
		if (
			str_starts_with( $header, 'Link: ' ) &&
			str_contains( $header, 'wp-json' )
		) {
			$new_header = str_replace( 'https://wordpress.org/patterns/wp-json/wp/v2/wporg-pattern', 'https://api.wordpress.org/patterns/1.0', $header );
			$new_header = str_replace( 'https://wordpress.org/patterns/wp-json/',                    'https://api.wordpress.org/patterns/1.0/', $new_header );
			if ( $new_header !== $header ) {
				header( $new_header, $replace );
				$replace = false; // Only replace the first time.
			}
		}
	}

	return use_smaller_photos( $buffer );
}

/**
 * Point the full-size photos used by Core's patterns at the 2048px files the Photo Directory already has.
 *
 * The originals are 2 to 11 MB each, and a site that inserts the pattern hotlinks whichever file is named here.
 *
 * This is a list, not a rule, because the size in the file name depends on the photo's dimensions, which aren't known
 * here, and a wrong guess is a broken image. Photos that aren't listed are left alone. To add one, copy the name of its
 * `2048x2048` size from the Photo Directory and check that the file exists.
 *
 * @param string $json Response body, with slashes escaped by `wp_json_encode()`.
 * @return string
 */
function use_smaller_photos( $json ) {
	$sizes = array(
		'pd.w.org/2021/12/12261b91fba359867.64939140.jpg'  => '2048x1366',
		'pd.w.org/2022/01/21261f60ba46147b0.97888240.jpg'  => '1366x2048',
		'pd.w.org/2022/01/26061d763eca13bb6.11341561.jpg'  => '2048x1366',
		'pd.w.org/2022/01/2661f82cd1ba9172.16386413.jpg'   => '2048x1365',
		'pd.w.org/2022/01/84661f60659149cc8.02053291.jpg'  => '1366x2048',
		'pd.w.org/2022/01/95161f850d22f0c06.37817431.jpg'  => '2048x1536',
		'pd.w.org/2022/03/3866241b433db4ee2.96648572.jpeg' => '2048x2048',
		'pd.w.org/2022/07/87262c92d42acd1c3.73206444.jpg'  => '1365x2048',
		'pd.w.org/2023/07/44364b18862589f06.53436652.jpg'  => '1366x2048',
	);

	$replacements = array();
	foreach ( $sizes as $original => $size ) {
		$smaller = preg_replace( '/\.\w+$/', "-$size$0", $original );

		$replacements[ str_replace( '/', '\/', $original ) ] = str_replace( '/', '\/', $smaller );
	}

	return strtr( $json, $replacements );
}

/**
 * Proxy w.org/patterns API endpoints for reliability.
 *
 * Core clients need to send requests to api.w.org, because it has more resources and better caching than w.org.
 *
 * @param string $query_string
 */
function main( $query_string ) {
	$api_url_base  = 'https://wordpress.org/patterns/wp-json';
	$wp_init_query = true;

	/*
	 * Core clients should pass params for the desired action:
	 *
	 * @example Browse all patterns:         `/patterns/1.0/`
	 * @example Browse patterns by category: `/patterns/1.0/?pattern-categories={id}`
	 * @example Search patterns:             `/patterns/1.0/?search={query}`
	 *
	 * @example Browse all categories:       `/patterns/1.0/?categories`
	 *
	 * Other query args will be passed on to the w.org endpoint.
	 */
	parse_str( $query_string, $query_args );

	if ( isset( $query_args['categories'] ) ) { // Return categories.
		$endpoint              = '/wp/v2/pattern-categories';
		$query_args['_fields'] = 'id,name,slug';

	} else { // Return patterns.
		$endpoint               = '/wp/v2/wporg-pattern';
		$query_args['_fields']  = 'id,title,content,meta,category_slugs,keyword_slugs,pattern_content';
		$query_args['per_page'] = $query_args['per_page'] ?? 100;
	}

	// Mimic browser request, so that `wp_is_json_request()` is accurate.
	$_SERVER['HTTP_ACCEPT'] = 'application/json';

	$wp_init_host = $api_url_base . $endpoint . '?' . urldecode( http_build_query( $query_args ) );

	ob_start( __NAMESPACE__ . '\flush_handler' );

	// Load WordPress to process the request and output the response.
	require_once dirname( dirname( __DIR__ ) ) . '/wp-init.php';
}
