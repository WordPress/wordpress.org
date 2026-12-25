<?php
/**
 * PHPUnit bootstrap file.
 *
 * @package WordPressdotorg\API\Themes
 */

declare( strict_types = 1 );

namespace WordPressdotorg\API\Themes\Info;

// Load the project's composer autoloader (PHPUnit, yoast/phpunit-polyfills).
require_once dirname( __DIR__, 6 ) . '/vendor/autoload.php';

// Declares functions only, so it loads without the API's WordPress bootstrap.
require_once dirname( __DIR__ ) . '/response-cache.php';

/**
 * Reads from the test cache.
 *
 * @param string $key   The cache key.
 * @param string $group The cache group.
 * @param bool   $force Whether to skip the copy in memory, which can have an older value.
 * @return mixed The cached value, or false.
 */
function wp_cache_get( $key, $group, $force = false ) {
	if ( $force && isset( $GLOBALS['test_cache_remote'][ $group ][ $key ] ) ) {
		return $GLOBALS['test_cache_remote'][ $group ][ $key ];
	}

	return $GLOBALS['test_cache'][ $group ][ $key ] ?? false;
}

/**
 * Writes to the test cache.
 *
 * @param string $key   The cache key.
 * @param mixed  $value The value.
 * @param string $group The cache group.
 */
function wp_cache_set( $key, $value, $group ) {
	$GLOBALS['test_cache'][ $group ][ $key ] = $value;
}

/**
 * Records a header instead of sending it.
 *
 * @param string $header  The header.
 * @param bool   $replace Whether to replace an earlier header of the same name.
 */
function header( $header, $replace = true ) {
	$GLOBALS['test_headers'][] = array( $header, $replace );
}

/**
 * Returns the response code that the test set.
 *
 * @return int The response code.
 */
function http_response_code() {
	return $GLOBALS['test_response_code'];
}

/**
 * Returns what `is_ssl()` says once WordPress is loaded.
 *
 * @return bool The value that the test set.
 */
function is_ssl() {
	return $GLOBALS['test_is_ssl'];
}
