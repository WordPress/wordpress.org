<?php
/**
 * Preview tabs for the temporary Playground site.
 *
 * @package wporg
 */

defined( 'ABSPATH' ) || exit;

/**
 * Route new tabs back through the preview template.
 */
function trywp_preview_tabs_script() {
	$script = <<<'JS'
__TRY_SCRIPT__
JS;
	if ( function_exists( 'wp_print_inline_script_tag' ) ) {
		wp_print_inline_script_tag( $script );
	} else {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static script bundled with the theme for WordPress before 5.7.
		echo '<script>' . $script . '</script>';
	}
}
add_action( 'wp_head', 'trywp_preview_tabs_script', 0 );
add_action( 'admin_head', 'trywp_preview_tabs_script', 0 );
