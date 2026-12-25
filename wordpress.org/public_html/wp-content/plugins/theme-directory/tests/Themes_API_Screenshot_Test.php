<?php
/**
 * Tests for the screenshot URLs in the themes API.
 *
 * @package theme-directory
 */

/**
 * The theme browsers in WordPress get resized screenshots, everything else gets what it always did.
 *
 * @group themes-api
 */
class Themes_API_Screenshot_Test extends WP_UnitTestCase {

	/**
	 * The fields that the Add Themes screen and the Customizer send, the way they arrive in the query string.
	 */
	const BROWSER_FIELDS = array( 'reviews_url' => '1' );

	const ORIGINAL = '//ts.w.org/wp-content/themes/example/screenshot.png?ver=1.2';
	const RESIZED  = 'https://i0.wp.com/themes.svn.wordpress.org/example/1.2/screenshot.png?w=900&quality=80&strip=all&ver=1.2';
	const PHOTON   = 'https://i0.wp.com/themes.svn.wordpress.org/example/1.2/screenshot.png';

	/**
	 * Creates a theme with a live version.
	 *
	 * @param array $screenshots The screenshot file name of each version.
	 */
	private function create_theme( $screenshots = array( '1.2' => 'screenshot.png' ) ) {
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'repopackage',
				'post_name'   => 'example',
				'post_author' => self::factory()->user->create(),
			)
		);

		update_post_meta( $post_id, '_status', array( '1.2' => 'live' ) );
		update_post_meta( $post_id, '_screenshot', $screenshots );

		// The table with the download counts does not exist here.
		wp_cache_set( 'theme-down:example', 0, 'theme-info' );
	}

	/**
	 * Returns the screenshot URL of the theme in an API response.
	 *
	 * @param array  $fields The requested fields.
	 * @param string $action Optional. The API action. Default 'query_themes'.
	 * @return string|null The URL, or null if there is none.
	 */
	private function get_screenshot_url( $fields, $action = 'query_themes' ) {
		$request = array_filter(
			array(
				'slug'   => 'theme_information' === $action ? 'example' : '',
				'fields' => $fields,
			)
		);

		$api = new Themes_API( $action, $request );
		remove_filter( 'locale', array( $api, 'filter_locale' ) );

		$theme = 'query_themes' === $action ? $api->response->themes[0] : $api->response;

		return $theme->screenshot_url ?? null;
	}

	/**
	 * Only lists for a theme browser in WordPress get resized screenshots.
	 */
	public function test_only_theme_browsers_get_resized_screenshots() {
		$this->create_theme();

		$browser = self::BROWSER_FIELDS;

		$this->assertSame( self::RESIZED, $this->get_screenshot_url( $browser ), 'Theme browser.' );
		$this->assertSame( self::RESIZED, $this->get_screenshot_url( $browser + array( 'tags' => '1' ) ), 'Theme browser with another field.' );

		$this->assertSame( self::ORIGINAL, $this->get_screenshot_url( array() ), 'No fields.' );
		$this->assertSame( self::ORIGINAL, $this->get_screenshot_url( array( 'reviews_url' => '0' ) ), 'No reviews URL.' );
		$this->assertSame( self::ORIGINAL, $this->get_screenshot_url( $browser + array( 'screenshot_url' => '1' ) ), 'Asks for the screenshot.' );
		$this->assertSame( self::ORIGINAL, $this->get_screenshot_url( $browser + array( 'photon_screenshots' => '0' ) ), 'Opts out.' );
		$this->assertSame( self::PHOTON, $this->get_screenshot_url( $browser + array( 'photon_screenshots' => '1' ) ), 'Theme directory.' );
		$this->assertNull( $this->get_screenshot_url( $browser + array( 'screenshot_url' => '0' ) ), 'No screenshot.' );
		$this->assertSame( self::ORIGINAL, $this->get_screenshot_url( $browser, 'theme_information' ), 'Single theme.' );
	}

	/**
	 * The file name is encoded, and a version without a screenshot keeps the URL that it had.
	 */
	public function test_unusual_file_names() {
		$this->create_theme( array( '1.2' => 'my screenshot#1.png' ) );
		$this->assertSame(
			'https://i0.wp.com/themes.svn.wordpress.org/example/1.2/my%20screenshot%231.png?w=900&quality=80&strip=all&ver=1.2',
			$this->get_screenshot_url( self::BROWSER_FIELDS )
		);

		update_post_meta( get_page_by_path( 'example', OBJECT, 'repopackage' )->ID, '_screenshot', array( '1.2' => '' ) );
		$this->assertSame( '//ts.w.org/wp-content/themes/example/?ver=1.2', $this->get_screenshot_url( self::BROWSER_FIELDS ) );
	}
}
