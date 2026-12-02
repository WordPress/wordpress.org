<?php
/**
 * Tests for the Markdown source handling in WordPressdotorg\Markdown\Importer.
 *
 * @package wporg-markdown
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || die();

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Markdown\Editor;
use WordPressdotorg\Markdown\Importer;

/**
 * Covers which Markdown sources a page may be imported from and linked to.
 */
class WPorg_Markdown_Importer_Test extends TestCase {

	private const POST_TYPE = 'markdown-handbook';
	private const META_KEY  = 'wporg_markdown_source';

	/**
	 * Importer under test.
	 *
	 * @var Importer
	 */
	private static Importer $importer;

	/**
	 * Editor integration for the importer.
	 *
	 * @var Editor
	 */
	private static Editor $editor;

	/**
	 * Post IDs created by a test, deleted afterwards.
	 *
	 * @var int[]
	 */
	private array $posts = array();

	/**
	 * Sets up an importer the way a site does, once for the whole class.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		self::$importer = new class() extends Importer {

			/**
			 * Returns the base URL of the imported pages.
			 *
			 * @return string
			 */
			protected function get_base() {
				return home_url( '/markdown-handbook/' );
			}

			/**
			 * Returns the manifest URL.
			 *
			 * @return string
			 */
			protected function get_manifest_url() {
				return 'https://raw.githubusercontent.com/WordPress/example/trunk/docs/manifest.json';
			}

			/**
			 * Returns the post type pages are imported as.
			 *
			 * @return string
			 */
			public function get_post_type() {
				return 'markdown-handbook';
			}

			/**
			 * Creates a page from a manifest entry.
			 *
			 * @param array $doc Manifest entry.
			 * @return WP_Post|false The created page, or false if the entry was skipped.
			 */
			public function create_page( array $doc ) {
				return $this->create_post_from_manifest_doc( $doc );
			}

			/**
			 * Imports a page from its stored source.
			 *
			 * @param int $post_id Page to import.
			 * @return bool|WP_Error
			 */
			public function import_page( int $post_id ) {
				return $this->update_post_from_markdown_source( $post_id );
			}
		};

		self::$editor = new Editor( self::$importer );
		self::$editor->init();
	}

	/**
	 * Removes the pages a test created.
	 */
	public function tearDown(): void {
		foreach ( $this->posts as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		$this->posts = array();

		parent::tearDown();
	}

	/**
	 * Creates a published page of the imported post type.
	 *
	 * @return int Post ID.
	 */
	private function create_page(): int {
		$post_id = (int) wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'publish',
				'post_title'  => 'Handbook page',
			)
		);

		$this->posts[] = $post_id;

		return $post_id;
	}

	/**
	 * Stores a source the way one was stored before writes were checked.
	 *
	 * @param int    $post_id         Page to store the source on.
	 * @param string $markdown_source Source to store.
	 */
	private function store_legacy_source( int $post_id, string $markdown_source ): void {
		$filter   = 'sanitize_post_meta_' . self::META_KEY . '_for_' . self::POST_TYPE;
		$callback = array( self::$importer, 'validate_markdown_source' );

		// Whatever was registered is put back, so a missing check is not hidden from later tests.
		$priority = has_filter( $filter, $callback );
		if ( false !== $priority ) {
			remove_filter( $filter, $callback, $priority );
		}

		update_post_meta( $post_id, self::META_KEY, wp_slash( $markdown_source ) );

		if ( false !== $priority ) {
			add_filter( $filter, $callback, $priority, 4 );
		}
	}

	/**
	 * A source is only stored when it is on a host pages are imported from.
	 *
	 * The key is editable through the custom fields metabox, so the check has to
	 * apply to the meta itself and not only to what the manifest import writes.
	 *
	 * @param string $url      URL to store.
	 * @param string $expected Stored value.
	 */
	#[DataProvider( 'data_sources' )]
	public function test_source_is_checked_when_written( string $url, string $expected ): void {
		$post_id = $this->create_page();

		update_post_meta( $post_id, self::META_KEY, $url );

		$this->assertSame( $expected, get_post_meta( $post_id, self::META_KEY, true ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function data_sources(): array {
		$blob = 'https://github.com/WordPress/example/blob/trunk/docs/page.md';
		$raw  = 'https://raw.githubusercontent.com/WordPress/example/trunk/docs/page.md';

		return array(
			'blob URL'          => array( $blob, $blob ),
			'raw host'          => array( $raw, $raw ),
			'another host'      => array( 'https://example.org/docs/page.md', '' ),
			'lookalike host'    => array( 'https://github.com.example.org/docs/page.md', '' ),
			'another scheme'    => array( 'ftp://github.com/WordPress/example/blob/trunk/docs/page.md', '' ),
			'protocol relative' => array( '//github.com/WordPress/example/blob/trunk/docs/page.md', '' ),
		);
	}

	/**
	 * A manifest entry becomes a page only when its source is on an allowed host.
	 *
	 * @param string      $markdown_source Source as written in the manifest.
	 * @param string|null $expected        Stored source, or null when no page is created.
	 */
	#[DataProvider( 'data_manifest_sources' )]
	public function test_manifest_entry_is_created_from_an_allowed_source( string $markdown_source, ?string $expected ): void {
		$post = self::$importer->create_page(
			array(
				'slug'            => 'manifest-page',
				'markdown_source' => $markdown_source,
			)
		);

		if ( $post instanceof WP_Post ) {
			$this->posts[] = $post->ID;
		}

		if ( null === $expected ) {
			$this->assertFalse( $post );
			$this->assertNull( get_page_by_path( 'manifest-page', OBJECT, self::POST_TYPE ) );
			return;
		}

		$this->assertInstanceOf( WP_Post::class, $post );
		$this->assertSame( $expected, get_post_meta( $post->ID, self::META_KEY, true ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{string, string|null}>
	 */
	public static function data_manifest_sources(): array {
		$blob = 'https://github.com/WordPress/example/blob/trunk/docs/page.md';

		return array(
			'relative to the manifest' => array( 'page.md', 'https://raw.githubusercontent.com/WordPress/example/trunk/docs/page.md' ),
			'blob URL'                 => array( $blob, $blob ),
			'another host'             => array( 'https://example.org/docs/page.md', null ),
		);
	}

	/**
	 * A source stored before writes were checked is not requested by the import.
	 *
	 * The reserved .invalid domain never resolves, so a missing check fails here without reaching a server.
	 */
	public function test_import_refuses_a_source_stored_before_the_check(): void {
		$post_id = $this->create_page();
		$this->store_legacy_source( $post_id, 'https://markdown-source.invalid/docs/page.md' );

		$result = self::$importer->import_page( $post_id );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid-markdown-source', $result->get_error_code() );
	}

	/**
	 * The notice on the edit screen prints a stored source as a URL, not as markup.
	 */
	public function test_edit_notice_escapes_a_source_stored_before_the_check(): void {
		$post_id = $this->create_page();
		$this->store_legacy_source( $post_id, 'https://example.org/docs/?page="one"&section=<two>' );

		ob_start();
		self::$editor->render_editor_warning( get_post( $post_id ) );
		$notice = ob_get_clean();

		$this->assertStringContainsString( '<a href="https://example.org/docs/?page=one&#038;section=two">Edit on GitHub</a>', $notice );
	}
}
