<?php
/**
 * Tests tag remapping when a photo is saved in wp-admin.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use WordPressdotorg\Photo_Directory\Registrations;
use WordPressdotorg\Photo_Directory\Tags;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/** Tests the tags a photo has after its edit form is submitted. */
class Tags_Test extends WP_UnitTestCase {

	/**
	 * Merged tags resolve to the tag they were merged into, and keep the tags entered with them.
	 *
	 * @param string   $submitted Submitted tags.
	 * @param string[] $expected  Expected tag slugs.
	 */
	#[DataProvider( 'submitted_tags' )]
	public function test_submitted_tags_are_remapped( string $submitted, array $expected ): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';

		$taxonomy  = Registrations::get_taxonomy( 'tags' );
		$photo_id  = Helpers::create_photo( [], [ 'tags' => [ 'before' ] ] );
		$moderator = self::factory()->user->create( [ 'role' => 'editor' ] );
		get_user_by( 'id', $moderator )->add_cap( 'edit_photos' );
		get_user_by( 'id', $moderator )->add_cap( 'edit_others_photos' );

		self::factory()->term->create(
			[
				'taxonomy' => $taxonomy,
				'name'     => 'cats',
			]
		);
		update_option( Tags::REMAP_OPTION_NAME, [ $taxonomy => [ 'kittens' => 'cats' ] ] );

		wp_set_current_user( $moderator );
		edit_post(
			[
				'post_ID'   => $photo_id,
				'post_type' => Registrations::get_post_type(),
				'tax_input' => [ $taxonomy => $submitted ],
			]
		);

		$this->assertSame( $expected, wp_get_object_terms( $photo_id, $taxonomy, [ 'fields' => 'slugs' ] ) );
		$this->assertFalse( get_term_by( 'slug', 'kittens', $taxonomy ) );
	}

	/**
	 * Provides submitted tags and the tag slugs expected on the photo.
	 *
	 * @return array
	 */
	public static function submitted_tags(): array {
		return [
			'merged tag'                      => [ 'kittens, fluffy', [ 'cats', 'fluffy' ] ],
			'merged tag in another case'      => [ 'Kittens, fluffy', [ 'cats', 'fluffy' ] ],
			'merged tag and the existing tag' => [ 'cats, kittens', [ 'cats' ] ],
			'no merged tag'                   => [ 'fluffy, Brand New', [ 'brand-new', 'fluffy' ] ],
			'no tags'                         => [ '', [] ],
		];
	}
}
