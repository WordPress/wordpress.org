<?php
/**
 * Helpers for tests.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

namespace WordPressdotorg\Photo_Directory\Tests;

use RuntimeException;
use WordPressdotorg\Photo_Directory\ColorUtils;
use WordPressdotorg\Photo_Directory\Photo;
use WordPressdotorg\Photo_Directory\Registrations;

/**
 * Helper functions for tests.
 */
class Helpers {

	/**
	 * Creates a photo post.
	 *
	 * A published photo must be created as unpublished, given a term in each photo
	 * taxonomy (without which it can't be published), and then published, which
	 * runs the approval hooks (including sending the approval email).
	 *
	 * @throws RuntimeException If the post cannot be created or its requested publication fails.
	 *
	 * @param array     $args          Optional. Arguments for wp_insert_post().
	 * @param array     $terms         Optional. Terms to set on the post, keyed by taxonomy.
	 *                                 See normalize_terms(). Default empty array.
	 * @param bool|null $term_defaults Optional. Whether taxonomies not specified in
	 *                                 $terms get their default terms. Default null,
	 *                                 for only when the photo is being published.
	 * @param string    $hash          Optional. File hash. Default md5() of the post ID.
	 * @return int Post ID.
	 */
	public static function create_photo( array $args = [], array $terms = [], ?bool $term_defaults = null, string $hash = '' ): int {
		$args = wp_parse_args(
			$args,
			[
				'post_status'  => 'pending',
				'post_title'   => 'Photo',
				'post_content' => 'A red bird sitting on a snowy branch in the early morning light.',
			]
		);

		$args['post_type'] = Registrations::get_post_type();

		$publish = 'publish' === $args['post_status'];
		if ( $publish ) {
			$args['post_status'] = 'pending';
		}

		$post_id = wp_insert_post( $args, true );
		if ( is_wp_error( $post_id ) ) {
			throw new RuntimeException( esc_html( $post_id->get_error_message() ) );
		}

		$terms = self::normalize_terms( $terms, $term_defaults ?? $publish );

		foreach ( $terms as $taxonomy => $taxonomy_terms ) {
			if ( $taxonomy_terms ) {
				wp_set_object_terms( $post_id, $taxonomy_terms, $taxonomy );
			}
		}

		if ( $publish ) {
			$result = wp_update_post(
				[
					'ID'          => $post_id,
					'post_status' => 'publish',
				],
				true
			);
			if ( is_wp_error( $result ) ) {
				throw new RuntimeException( esc_html( $result->get_error_message() ) );
			}
			if ( 'publish' !== get_post_status( $post_id ) ) {
				throw new RuntimeException( esc_html( sprintf( 'Photo fixture %d did not publish (status: %s).', $post_id, get_post_status( $post_id ) ) ) );
			}
		}

		update_post_meta( $post_id, Registrations::get_meta_key( 'file_hash' ), $hash ?: md5( (string) $post_id ) );
		update_post_meta( $post_id, Registrations::get_meta_key( 'original_filename' ), "photo-{$post_id}.jpg" );

		return $post_id;
	}

	/**
	 * Returns the default terms for each photo taxonomy, matching the default
	 * post content of create_photo().
	 *
	 * @return array Associative array of taxonomy names and their default terms.
	 */
	public static function get_default_terms(): array {
		return [
			Registrations::get_taxonomy( 'categories' )   => [ 'animals' ],
			Registrations::get_taxonomy( 'colors' )       => [ 'red', 'white' ],
			Registrations::get_taxonomy( 'orientations' ) => [ 'landscape' ],
			Registrations::get_taxonomy( 'tags' )         => [ 'bird', 'snow' ],
		];
	}

	/**
	 * Normalizes and validates terms for the photo taxonomies.
	 *
	 * Taxonomies may be keyed by their full name (e.g. 'photo_color') or by any
	 * name accepted by Registrations::get_taxonomy() (e.g. 'color', 'colors').
	 * Values may be a single term slug or an array of them, except orientation,
	 * which only accepts a single slug. Tags may be anything; terms for the other
	 * taxonomies must be one of their predefined slugs, with invalid ones ignored.
	 * A value of true gives the taxonomy its default terms.
	 *
	 * Taxonomies specified without any valid terms get none.
	 *
	 * @param array $terms         Terms keyed by taxonomy.
	 * @param bool  $with_defaults Optional. Whether taxonomies not specified get
	 *                             their default terms. Default false.
	 * @return array Associative array of taxonomy names and arrays of term slugs.
	 */
	public static function normalize_terms( array $terms, bool $with_defaults = false ): array {
		$taxonomies  = Registrations::get_taxonomy( 'all' );
		$orientation = Registrations::get_taxonomy( 'orientations' );
		$valid_terms = [
			Registrations::get_taxonomy( 'categories' ) => array_keys( Photo::TAGS_TO_CATEGORY ),
			Registrations::get_taxonomy( 'colors' )     => array_keys( ColorUtils::COLORS ),
			$orientation                                => Photo::get_orientations(),
		];

		$defaults   = self::get_default_terms();
		$normalized = $with_defaults ? $defaults : [];

		foreach ( $terms as $key => $values ) {
			$taxonomy = in_array( $key, $taxonomies, true ) ? $key : Registrations::get_taxonomy( $key );
			if ( ! is_string( $taxonomy ) ) {
				continue;
			}

			if ( true === $values ) {
				$normalized[ $taxonomy ] = $defaults[ $taxonomy ];
				continue;
			}

			if ( $taxonomy === $orientation && ! is_string( $values ) ) {
				$values = [];
			}

			$values = array_map( 'trim', array_filter( (array) $values, 'is_string' ) );
			$values = array_filter( $values, fn( $value ) => '' !== $value );

			if ( isset( $valid_terms[ $taxonomy ] ) ) {
				$values = array_intersect( array_map( 'strtolower', $values ), $valid_terms[ $taxonomy ] );
			}

			$normalized[ $taxonomy ] = array_values( array_unique( $values ) );
		}

		return $normalized;
	}
}
