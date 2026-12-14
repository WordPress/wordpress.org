<?php
/**
 * Tests photo fixture creation failures.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use WordPressdotorg\Photo_Directory\Tests\Helpers;

/** Ensures published fixtures cannot silently remain pending. */
class Helpers_Test extends WP_UnitTestCase {

	/** A successful insert followed by a failed update must fail fixture creation. */
	public function test_publish_update_error_fails_fixture_creation(): void {
		$fail_publish = static function ( $is_empty, $postarr ) {
			return ! empty( $postarr['ID'] ) && 'publish' === $postarr['post_status'] ? true : $is_empty;
		};
		add_filter( 'wp_insert_post_empty_content', $fail_publish, 10, 2 );
		$this->expectException( RuntimeException::class );
		try {
			Helpers::create_photo( [ 'post_status' => 'publish' ] );
		} finally {
			remove_filter( 'wp_insert_post_empty_content', $fail_publish, 10 );
		}
	}

	/** A status filter can prevent publication without returning a WP_Error. */
	public function test_prevented_publication_fails_fixture_creation(): void {
		$prevent_publish = static function ( $data ) {
			if ( 'publish' === $data['post_status'] ) {
				$data['post_status'] = 'pending';
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $prevent_publish, PHP_INT_MAX );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'did not publish' );
		try {
			Helpers::create_photo( [ 'post_status' => 'publish' ] );
		} finally {
			remove_filter( 'wp_insert_post_data', $prevent_publish, PHP_INT_MAX );
		}
	}
}
