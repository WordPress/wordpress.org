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
	wp_print_inline_script_tag( $script );
}
add_action( 'wp_head', 'trywp_preview_tabs_script', 0 );
add_action( 'admin_head', 'trywp_preview_tabs_script', 0 );
