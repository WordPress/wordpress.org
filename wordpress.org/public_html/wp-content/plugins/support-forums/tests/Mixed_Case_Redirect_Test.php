<?php
/**
 * Tests the redirect of mixed-case forum URLs.
 *
 * @package support-forums
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\DataProvider;
use WordPressdotorg\Forums\Plugin;

/**
 * Covers Hooks::redirect_mixed_case_urls().
 */
class Mixed_Case_Redirect_Test extends WP_UnitTestCase {

	/**
	 * The request URI before the test changed it.
	 *
	 * @var string|null
	 */
	protected ?string $request_uri = null;

	/**
	 * Keep Core's annotation lookup compatible with PHPUnit 11.
	 *
	 * This class uses attributes and has no annotation-based expectations.
	 *
	 * @return array Empty annotation groups expected by Core's test framework.
	 */
	public function getAnnotations(): array {
		return array(
			'class'  => array(),
			'method' => array(),
		);
	}

	/**
	 * Save the request URI and stop redirects before they exit.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->request_uri = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Saved to restore it unchanged.
		add_filter( 'wp_redirect', array( $this, 'throw_redirect' ) );
	}

	/**
	 * Restore the request URI.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'wp_redirect', array( $this, 'throw_redirect' ) );
		$_SERVER['REQUEST_URI'] = $this->request_uri;

		parent::tear_down();
	}

	/**
	 * Turn a redirect into an exception, so the code under test does not exit.
	 *
	 * @param string $location The redirect target.
	 * @return never
	 * @throws RuntimeException Always.
	 */
	public function throw_redirect( $location ): never {
		throw new RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test signal, not output.
	}

	/**
	 * Mixed-case ASCII is lowercased, and percent-encoded characters keep their stored form.
	 *
	 * @param string      $request_uri The requested URI.
	 * @param string|null $expected    The redirect target, or null for no redirect.
	 * @return void
	 */
	#[DataProvider( 'data_redirect_mixed_case_urls' )]
	public function test_redirect_mixed_case_urls( string $request_uri, ?string $expected ): void {
		$_SERVER['REQUEST_URI'] = $request_uri;
		set_query_var( bbp_get_topic_post_type(), 'topic' );

		try {
			Plugin::get_instance()->hooks->redirect_mixed_case_urls();
			$location = null;
		} catch ( RuntimeException $e ) {
			$location = $e->getMessage();
		}

		$this->assertSame( $expected, $location );
	}

	/**
	 * Requested URIs, with where they should redirect.
	 *
	 * @return array[]
	 */
	public static function data_redirect_mixed_case_urls(): array {
		return array(
			'mixed-case ASCII'                => array( '/support/topic/No-Longer-Works/?replies=Y', '/support/topic/no-longer-works/?replies=Y' ),
			'lowercase ASCII'                 => array( '/support/topic/no-longer-works/', null ),
			'legacy encoded uppercase letter' => array( '/support/topic/%d0%9c%d0%b5%d0%bd/', null ),
			'legacy slug sub-path'            => array( '/support/topic/%d0%9c%d0%b5%d0%bd/embed/', null ),
			'uppercase hex'                   => array( '/support/topic/%D0%BC%D0%B5%D0%BD/', null ),
			'mixed-case ASCII and encoded'    => array( '/support/topic/WP-%d0%9c%d0%b5/', '/support/topic/wp-%d0%9c%d0%b5/' ),
		);
	}
}
