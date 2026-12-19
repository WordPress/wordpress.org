<?php
/**
 * Global Style template: Front card preview.
 *
 * @package WordPressdotorg\Theme_Preview\Style_Variations
 */

namespace WordPressdotorg\Theme_Preview\Style_Variations;

use function WordPressdotorg\Theme_Preview\Style_Variations\Global_Style_Page\get_highlighted_colors;

$palette            = wp_get_global_settings( [ 'color', 'palette' ] );
$global_styles      = wp_get_global_styles( [], [ 'transforms' => [ 'resolve-variables' ] ] );
$highlighted_colors = get_highlighted_colors( $palette, $global_styles );
$has_set_background = isset( $global_styles['color']['background'] );

$classes = 'wporg-global-style-container';

// If the background is not set via theme.json's color.background setting, the background might be set on
// a wrapper element in the template. This will try to find the first child element of the template with
// a background color, and pull out those classes to use on the global style container.
// For example, it should add `has-first-background-color`, or  `has-custom-main-gradiant-gradient-background`.
if ( ! $has_set_background ) {
	$template_html = get_the_block_template_html();

	$tags = new \WP_HTML_Tag_Processor( $template_html );
	if ( $tags->next_tag( [ 'class_name' => 'has-background' ] ) ) {
		$classes .= ' ' . $tags->get_attribute( 'class' );
	}
}

?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>" />
	<?php wp_head(); ?>

	<style>
		.wporg-global-style-container {
			height: 100vh;
			display: flex;
			align-items: center;
			justify-content: center;
		}

		.wporg-global-style-container > div {
			display: flex;
			align-items: center;
			justify-content: center;
		}

		.wporg-global-style-container > div > div:first-child {
			margin-right: 90px;
		}

		.wporg-global-style-container > div > div:last-child {
			margin-left: 90px;
		}

		.wporg-global-style-container h1 {
			margin: 0;
			font-size: 300px;
		}

		#wporg-global-style-circles > div {
			display: block;
			height: 140px;
			width: 140px;
			border-radius: 50%;
			margin: 4vw 0;
		}

		#wporg-global-style-circles > div:first-child {
			margin-bottom: 60px;
		}

		#wporg-global-style-circles > div:last-child {
			margin-top: 60px;
		}

	</style>

</head>

<body <?php body_class(); ?>>

<div class="<?php echo esc_attr( $classes ); ?>">
	<div>
		<div><h1 id="wporg-global-style-heading">Aa</h1></div>
		<div id="wporg-global-style-circles">
			<?php foreach ( $highlighted_colors as $color ) : ?>
				<div style="<?php echo esc_attr( safecss_filter_attr( 'background-color: ' . $color ) ); ?>"></div>
			<?php endforeach; ?>
		</div>
	</div>
</div>
<?php wp_footer(); ?>
</body>
</html>
