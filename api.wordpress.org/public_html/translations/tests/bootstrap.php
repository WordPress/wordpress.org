<?php
/**
 * Bootstrap the standalone translations API tests.
 *
 * @package WordPressdotorg
 */

define( 'GLOTPRESS_LOCALES_PATH', __DIR__ . '/class-gp-locales.php' );

/**
 * Stub the registration of global cache groups.
 *
 * @param string|string[] $groups Global cache groups.
 */
function wp_cache_add_global_groups( $groups ) {}

/**
 * Look up a value in the test cache.
 *
 * @param string $key   Cache key.
 * @param string $group Cache group.
 * @return mixed The cached value or false on a miss.
 */
function wp_cache_get( $key, $group ) {
	return $GLOBALS['translations_test_cache'][ $group ][ $key ] ?? false;
}

/**
 * Add a value to the test cache if the key is absent.
 *
 * @param string $key   Cache key.
 * @param mixed  $value Value to cache.
 * @param string $group Cache group.
 */
function wp_cache_add( $key, $value, $group ) {
	$GLOBALS['translations_test_cache'][ $group ][ $key ] ??= $value;
}

/**
 * Use HTTPS for package URLs during tests.
 *
 * @return bool Whether the request uses HTTPS.
 */
function is_ssl() {
	return true;
}

require_once __DIR__ . '/class-installer-translations-test-db.php';
require_once dirname( __DIR__ ) . '/lib.php';
