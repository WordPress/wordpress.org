<?php
/**
 * Style variation card previews.
 *
 * @package WordPressdotorg\Theme_Preview\Style_Variations
 */

namespace WordPressdotorg\Theme_Preview\Style_Variations\Global_Style_Page;

/**
 * Bypass the template loader to show the "card view" when query string is present.
 *
 * @param string $template The path of the template to include.
 *
 * @return string Updated template path.
 */
function inject_style_card_view( $template ) {
	if ( ! isset( $_GET['card_view'] ) ) {
		return $template;
	}

	return dirname( __DIR__ ) . '/views/card.php';
}

add_action( 'template_include', __NAMESPACE__ . '\inject_style_card_view', 100 );

/**
 * Chooses the two swatches shown by the Site Editor's useStylesPreviewColors().
 *
 * @param array $palette Color presets grouped by origin.
 * @param array $styles  Global styles with preset variables resolved.
 * @return string[] Up to two highlighted colors, in display order.
 */
function get_highlighted_colors( $palette, $styles ) {
	$colors = array_column(
		array_merge( $palette['theme'] ?? [], $palette['custom'] ?? [], $palette['core'] ?? [] ),
		'color'
	);
	$colors = array_filter( $colors, 'is_string' );

	// Global styles can also reference another style, e.g. a button using styles.color.text.
	$resolve_color = static function ( $value, $fallback ) use ( $styles ) {
		if ( isset( $value['ref'] ) && is_string( $value['ref'] ) ) {
			$path  = explode( '.', $value['ref'] );
			$value = [ 'styles' => $styles ];
			foreach ( $path as $key ) {
				$value = $value[ $key ] ?? null;
			}
		}

		return is_string( $value ) ? $value : $fallback;
	};

	$background = $resolve_color( $styles['color']['background'] ?? null, 'white' );
	$text       = $resolve_color( $styles['color']['text'] ?? null, 'black' );
	$heading    = $resolve_color( $styles['elements']['h1']['color']['text'] ?? null, $text );
	$link       = $resolve_color( $styles['elements']['link']['color']['text'] ?? null, $heading );
	$button     = $resolve_color( $styles['elements']['button']['color']['background'] ?? null, $link );

	// Match the editor even when text and button use the same preset.
	$highlights = array_merge(
		array_intersect( $colors, [ $text ] ),
		array_intersect( $colors, [ $button ] ),
		$colors
	);

	return array_slice( array_diff( $highlights, [ $background ] ), 0, 2 );
}
