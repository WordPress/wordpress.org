<?php
/**
 * Plugin Name: Allow more HTML in comments on P2 and o2 blogs
 * Description: Forces comments to go through the more liberal post HTML filters, rather than the restrictive comment filters. Also tidies code titles and caption labels in posts and comments.
 * Version:     1.0
 * Author:      WordPress.org
 * Author URI:  https://wordpress.org/
 * License:     GPLv2 or later
 *
 * @package WordPressdotorg\AllowMoreHtmlInComments
 */

namespace WordPressdotorg\AllowMoreHtmlInComments;

/**
 * Registers actions if p2 or p2-breathe is active.
 */
function init() {
	$template = get_template();
	if ( 'p2' !== $template && 'p2-breathe' !== $template ) {
		return;
	}

	// kses_init() runs just prior, on the same priority.
	add_action( 'init', __NAMESPACE__ . '\p2_kses_init' );
	add_action( 'set_current_user', __NAMESPACE__ . '\p2_kses_init' );

	add_filter( 'force_filtered_html_on_import', __NAMESPACE__ . '\force_filtered_html_on_import', 10000 );

	add_filter( 'wp_kses_allowed_html', __NAMESPACE__ . '\wp_kses_allowed_html' );

	// After everything that adds to the content, but before o2 copies it into its JSON at 999999.
	add_filter( 'the_content', __NAMESPACE__ . '\tidy_display_attributes', 999998 );
	add_filter( 'the_excerpt', __NAMESPACE__ . '\tidy_display_attributes', 999998 );
	add_filter( 'comment_text', __NAMESPACE__ . '\tidy_display_attributes', 999998 );
	// o2 skips the_content for cross-posts.
	add_filter( 'o2_filtered_content', __NAMESPACE__ . '\tidy_display_attributes', 999998 );
}
add_action( 'setup_theme', __NAMESPACE__ . '\init' );

/**
 * Initializes custom kses filters if current user can't post unfiltered HTML.
 */
function p2_kses_init() {
	if ( ! current_user_can( 'unfiltered_html' ) ) {
		p2_kses_init_filters();
	}
}

/**
 * Replaces kses filter for comment content.
 */
function p2_kses_init_filters() {
	remove_filter( 'pre_comment_content', 'wp_filter_kses' );
	add_filter( 'pre_comment_content', __NAMESPACE__ . '\\filter_comment_content' );
}

/**
 * Applies the post HTML filters to comment content, then drops o2's own classes.
 *
 * Mirrors wp_filter_post_kses(), which is what this used to hook directly, apart
 * from the narrower tag list.
 *
 * @param string $data Slashed comment content.
 * @return string Slashed comment content.
 */
function filter_comment_content( $data ) {
	return addslashes( strip_o2_control_classes( wp_kses( stripslashes( $data ), comment_allowed_html() ) ) );
}

/**
 * Builds the list of HTML allowed in a comment.
 *
 * The post list, minus the form controls. A comment is prose, so a field the
 * reader can type into or a button they can press is out of place in one, and
 * o2 reads meaning into both. Same reasoning as the <title> removal below.
 *
 * Data attributes are left out too: they are settings for plugins, not prose.
 * So are video and audio tags, as comments link to media.
 *
 * @return array[] Allowed HTML tags and attributes.
 */
function comment_allowed_html() {
	$tags = \wp_kses_allowed_html( 'post' );

	unset( $tags['textarea'], $tags['button'], $tags['video'], $tags['audio'], $tags['track'] );

	foreach ( $tags as $tag => $attributes ) {
		if ( is_array( $attributes ) ) {
			unset( $tags[ $tag ]['data-*'] );
		}
	}

	return $tags;
}

/**
 * Removes o2's control classes from comment HTML.
 *
 * These classes are how o2 binds its post actions, and the lookup that picks an
 * editor to read, across the whole post article rather than to the controls it
 * rendered itself. Comments live in that article and their HTML comes from the
 * commenter, so it must not be able to present itself as one of those controls.
 *
 * @param string $html Unslashed comment HTML.
 * @return string
 */
function strip_o2_control_classes( $html ) {
	$tags = new \WP_HTML_Tag_Processor( $html );

	while ( $tags->next_tag() ) {
		$remove = array();

		foreach ( $tags->class_list() as $class ) {
			if ( str_starts_with( strtolower( $class ), 'o2-' ) ) {
				$remove[] = $class;
			}
		}

		foreach ( $remove as $class ) {
			$tags->remove_class( $class );
		}
	}

	return $tags->get_updated_html();
}

/**
 * Shows code titles and caption labels as written, such as a title of `<head>`.
 *
 * Tooltip and video player settings come from the plugins, so saved ones are dropped.
 * Media addresses and image details keep only what the player and carousel expect.
 *
 * @param string $html Rendered post or comment HTML.
 * @return string
 */
function tidy_display_attributes( $html ) {
	if ( ! is_string( $html ) || ! preg_match( '/data-|<(?:pre|img|video|audio|source|track)/i', $html ) ) {
		return $html;
	}

	// An invisible word joiner keeps `<` from starting a tag, wherever the text is printed.
	$text = static fn( $value ) => preg_replace( '~<(?=[a-z/!?])~i', "<\u{2060}", $value );
	$word = static fn( $value ) => preg_replace( '/[^a-z0-9_-]/i', '', $value );
	$size = static fn( $value ) => preg_replace( '/[^a-z0-9.%]/i', '', $value );
	$url  = static fn( $value ) => preg_replace( '/["<>]/', '', $value );
	$kind = static fn( $value ) => in_array( strtolower( $value ), array( 'subtitles', 'captions' ), true ) ? $value : 'metadata';
	// The carousel changes quotes, so its captions can't keep attributes.
	$markup = static fn( $value ) => wp_kses( $value, array_fill_keys( array( 'p', 'br', 'strong', 'em', 'b', 'i', 'code' ), array() ) );

	// Each cleans the value of one attribute. Null drops the attribute.
	$any_tag = array(
		'data-dependencies'      => '__return_null',
		'data-image-caption'     => $markup,
		'data-image-description' => $markup,
		'data-image-meta'        => __NAMESPACE__ . '\tidy_image_meta',
		'data-original-width'    => $size,
		'data-original-height'   => $size,
		'width'                  => $size,
		'height'                 => $size,
	);

	$media = array(
		'poster' => $url,
		'src'    => $url,
		'type'   => $url,
	);

	$by_tag = array(
		'PRE'    => array( 'title' => $text ),
		'VIDEO'  => $media,
		'AUDIO'  => $media,
		'SOURCE' => $media,
		'TRACK'  => array(
			'label'   => $text,
			'kind'    => $kind,
			'srclang' => $word,
			'src'     => __NAMESPACE__ . '\tidy_caption_url',
		),
	);

	$tags = new \WP_HTML_Tag_Processor( $html );

	while ( $tags->next_tag() ) {
		foreach ( array( 'data-tippy', 'data-mejs' ) as $prefix ) {
			foreach ( $tags->get_attribute_names_with_prefix( $prefix ) ?? array() as $name ) {
				$tags->remove_attribute( $name );
			}
		}

		foreach ( $any_tag + ( $by_tag[ $tags->get_tag() ] ?? array() ) as $name => $clean ) {
			$value = $tags->get_attribute( $name );

			if ( ! is_string( $value ) ) {
				continue;
			}

			$cleaned = $clean( $value );

			// Setting an address fails if it isn't valid.
			if ( null === $cleaned || ( $cleaned !== $value && ! $tags->set_attribute( $name, $cleaned ) ) ) {
				$tags->remove_attribute( $name );
			}
		}
	}

	return $tags->get_updated_html();
}

/**
 * Keeps the camera details of an image to plain text.
 *
 * @param string $value JSON from the image.
 * @return string|null
 */
function tidy_image_meta( $value ) {
	$meta = json_decode( $value, true );

	return is_array( $meta ) ? wp_json_encode( map_deep( $meta, 'wp_strip_all_tags' ) ) : null;
}

/**
 * Keeps the address of a caption file if it is on this site.
 *
 * @param string $value Address.
 * @return string|null
 */
function tidy_caption_url( $value ) {
	preg_match( '~^https?://[^/]+/~i', home_url( '/' ), $site );

	return preg_match( '~^/\w~', $value ) || ( $site && str_starts_with( $value, $site[0] ) ) ? $value : null;
}

/**
 * Sets custom kses filters for imported data.
 *
 * @param bool $force Whether to force data to be filtered through kses.
 * @return bool
 */
function force_filtered_html_on_import( $force ) {
	if ( $force ) {
		kses_init_filters();
		p2_kses_init();

		// Don't have core fire kses_init_filters(), we already did.
		return false;
	}

	return $force;
}

/**
 * Remove <title> as a valid post tag, this should never actually be used and breaks o2.
 */
function wp_kses_allowed_html( $tags ) {
	if ( is_array( $tags ) ) {
		unset( $tags['title'] );
	}

	return $tags;
}
