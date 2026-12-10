<?php
/**
 * Tests photo functionality.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use WordPressdotorg\Photo_Directory\Photo;
use WordPressdotorg\Photo_Directory\Tests\Helpers;

/** Tests photo functionality. */
class Photo_Test extends WP_UnitTestCase {
	public function test_get_description_excerpt() {
		$post = Helpers::create_photo();
		$this->assertSame( 'A red bird sitting on a snowy branch&hellip;', Photo::get_description_excerpt( $post ) );
	}

	public function test_get_description_excerpt_with_more_words() {
		$post = Helpers::create_photo();
		$this->assertSame( 'A red bird sitting on a snowy branch in the&hellip;', Photo::get_description_excerpt( $post, 10 ) );
	}

	public function test_get_description_excerpt_preserves_html() {
		$post = Helpers::create_photo( [ 'post_content' => 'This is a <strong class="test">test</strong> post.' ] );
		$this->assertSame( 'This is a &lt;strong class="test"&gt;test&lt;/strong&gt; post.', Photo::get_description_excerpt( $post ) );
	}
}
