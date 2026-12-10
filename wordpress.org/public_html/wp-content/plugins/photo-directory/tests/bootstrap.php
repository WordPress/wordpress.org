<?php
/**
 * PHPUnit bootstrap file.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

namespace WordPressdotorg\Photo_Directory\Tests;

if ( 'cli' !== php_sapi_name() ) {
	return;
}

$_tests_dir = getenv( 'WP_TESTS_DIR' );
$temp_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';

// wp-env's test directory, else one of the conventional temporary directory layouts.
if ( ! $_tests_dir && file_exists( '/wordpress-phpunit/includes/functions.php' ) ) {
	$_tests_dir = '/wordpress-phpunit';
} elseif ( ! $_tests_dir && file_exists( $temp_tests_dir . '/includes/functions.php' ) ) {
	$_tests_dir = $temp_tests_dir;
} elseif ( ! $_tests_dir ) {
	$_tests_dir = $temp_tests_dir . '/tests/phpunit';
}
$_tests_dir = rtrim( $_tests_dir, '/\\' );

if ( ! file_exists( $_tests_dir . '/includes/functions.php' ) ) {
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Test harness console output, not HTML.
	echo "Could not find $_tests_dir/includes/functions.php\n";
	exit( 1 );
}

if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) && file_exists( $_tests_dir . '/vendor/yoast/phpunit-polyfills' ) ) {
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $_tests_dir . '/vendor/yoast/phpunit-polyfills' );
}

require_once $_tests_dir . '/includes/functions.php';

/**
 * Loads the plugin classes being tested.
 *
 * @return void
 */
function manually_load_plugin(): void {
	if ( ! defined( 'WPORG_PHOTO_DIRECTORY_DIRECTORY' ) ) {
		define( 'WPORG_PHOTO_DIRECTORY_DIRECTORY', dirname( __DIR__ ) );
	}
	require_once dirname( __DIR__ ) . '/inc/activity.php';
	require_once dirname( __DIR__ ) . '/inc/registrations.php';
	require_once dirname( __DIR__ ) . '/inc/rejection.php';
	require_once dirname( __DIR__ ) . '/inc/photo.php';
	require_once dirname( __DIR__ ) . '/inc/favorites.php';
	require_once dirname( __DIR__ ) . '/inc/user.php';
	require_once dirname( __DIR__ ) . '/inc/uploads.php';
	require_once dirname( __DIR__ ) . '/inc/google-vision-api.php';
	require_once dirname( __DIR__ ) . '/inc/flagged.php';
	require_once dirname( __DIR__ ) . '/inc/moderation.php';
	require_once dirname( __DIR__ ) . '/inc/posts.php';
	require_once dirname( __DIR__ ) . '/inc/media-cleanup.php';
	require_once dirname( __DIR__ ) . '/inc/google-cloud-storage.php';
	require_once dirname( __DIR__ ) . '/inc/rejection.php';
	require_once dirname( __DIR__ ) . '/inc/retraction.php';
}
tests_add_filter( 'muplugins_loaded', __NAMESPACE__ . '\manually_load_plugin' );

require_once __DIR__ . '/includes/Helpers.php';
require $_tests_dir . '/includes/bootstrap.php';
