<?php
/**
 * Stubs the wporg-two-factor helper that wraps the release confirmation links.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

namespace WordPressdotorg\Two_Factor\Revalidation;

if ( ! function_exists( __NAMESPACE__ . '\get_js_url' ) ) {
	/**
	 * Returns the given URL unchanged.
	 *
	 * @param string $redirect_to URL to visit after revalidating.
	 * @return string
	 */
	function get_js_url( $redirect_to = '' ) {
		return $redirect_to;
	}
}
