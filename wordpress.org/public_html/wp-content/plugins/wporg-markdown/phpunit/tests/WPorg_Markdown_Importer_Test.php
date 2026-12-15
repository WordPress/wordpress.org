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

	/**
	 * Post type the test importer manages.
	 */
	private const POST_TYPE = 'markdown-handbook';

	/**
	 * Meta key the importer stores a page's Markdown source in.
	 */
	private const META_KEY = 'wporg_markdown_source';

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
	 * Whether the edit button style was hooked before the editor was set up.
	 *
	 * @var bool
	 */
	private static bool $had_edit_button_style;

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

		/**
		 * Importer that exposes the manifest and source steps to the tests.
		 */
		self::$importer = new class() extends Importer {

			/**
			 * Returns the base URL of the imported pages.
			 *
			 * @return string
			 */
			protected function get_base(): string {
				return home_url( '/markdown-handbook/' );
			}

			/**
			 * Returns the manifest URL.
			 *
			 * @return string
			 */
			protected function get_manifest_url(): string {
				return 'https://raw.githubusercontent.com/WordPress/example/trunk/docs/manifest.json';
			}

			/**
			 * Returns the post type pages are imported as.
			 *
			 * @return string
			 */
			public function get_post_type(): string {
				return 'markdown-handbook';
			}

			/**
			 * Creates a page from a manifest entry.
			 *
			 * @param array $doc Manifest entry.
			 * @return WP_Post|false The created page, or false if the entry was skipped.
			 */
			public function create_page( array $doc ): WP_Post|false {
				return $this->create_post_from_manifest_doc( $doc );
			}

			/**
			 * Imports a page from its stored source.
			 *
			 * @param int $post_id Page to import.
			 * @return bool|WP_Error
			 */
			public function import_page( int $post_id ): bool|WP_Error {
				return $this->update_post_from_markdown_source( $post_id );
			}

			/**
			 * Updates an existing page from a manifest entry.
			 *
			 * @param int   $post_id Page to update.
			 * @param array $doc     Manifest entry.
			 * @return bool Whether the stored source changed.
			 */
			public function update_page( int $post_id, array $doc ): bool {
				return $this->update_post_from_manifest_doc( $post_id, $doc );
			}
		};

		self::$had_edit_button_style = false !== has_action( 'wp_head', array( Editor::class, 'render_edit_button_style' ) );

		self::$editor = new Editor( self::$importer );
		self::$editor->init();
	}

	/**
	 * Removes what the editor set up, so later test classes start without it.
	 */
	public static function tearDownAfterClass(): void {
		remove_filter( 'the_title', array( self::$editor, 'filter_the_title_edit_link' ), 10 );
		remove_filter( 'get_edit_post_link', array( self::$editor, 'redirect_edit_link_to_github' ), 10 );
		remove_filter( 'o2_filter_post_actions', array( self::$editor, 'redirect_o2_edit_link_to_github' ), 11 );
		remove_action( 'edit_form_top', array( self::$editor, 'render_editor_warning' ) );
		remove_filter( 'syntaxhighlighter_pre_getcodeformat', array( self::$editor, 'filter_syntaxhighlighter_code_format' ), 10 );
		if ( ! self::$had_edit_button_style ) {
			remove_action( 'wp_head', array( Editor::class, 'render_edit_button_style' ) );
		}
		unregister_post_meta( self::POST_TYPE, self::META_KEY );

		parent::tearDownAfterClass();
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
			'plain http'               => array( 'http://github.com/WordPress/example/blob/trunk/docs/page.md', 'http://github.com/WordPress/example/blob/trunk/docs/page.md' ),
			'another host'             => array( 'https://example.org/docs/page.md', null ),
		);
	}

	/**
	 * A manifest update only replaces the stored source and entry with allowed ones.
	 *
	 * A refused source would be blanked by the meta check, leaving the page with no source at all,
	 * and a stored entry would still apply its title and parent on the next import.
	 *
	 * @param string $markdown_source Source as written in the manifest.
	 * @param bool   $updated         Whether the update is reported.
	 * @param string $expected        Stored source afterwards.
	 */
	#[DataProvider( 'data_manifest_updates' )]
	public function test_manifest_update_keeps_the_stored_source_unless_allowed( string $markdown_source, bool $updated, string $expected ): void {
		$post_id = $this->create_page();
		update_post_meta( $post_id, self::META_KEY, 'https://github.com/WordPress/example/blob/trunk/docs/page.md' );

		$doc = array(
			'slug'            => 'page',
			'markdown_source' => $markdown_source,
		);

		$result = self::$importer->update_page( $post_id, $doc );

		$this->assertSame( $updated, $result );
		$this->assertSame( $expected, get_post_meta( $post_id, self::META_KEY, true ) );
		$this->assertSame( $updated ? $doc : '', get_post_meta( $post_id, 'wporg_markdown_manifest_entry', true ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{string, bool, string}>
	 */
	public static function data_manifest_updates(): array {
		return array(
			'allowed source' => array( 'moved.md', true, 'https://raw.githubusercontent.com/WordPress/example/trunk/docs/moved.md' ),
			'refused source' => array( 'https://example.org/docs/page.md', false, 'https://github.com/WordPress/example/blob/trunk/docs/page.md' ),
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
	 * Edit links go to GitHub's editor, and never to a source stored before the check.
	 *
	 * @param string      $markdown_source Stored source.
	 * @param string|null $expected        Edit link, or null when there is none.
	 */
	#[DataProvider( 'data_edit_links' )]
	public function test_edit_link_only_points_at_an_allowed_source( string $markdown_source, ?string $expected ): void {
		$post_id = $this->create_page();
		$this->store_legacy_source( $post_id, $markdown_source );

		$actions = self::$editor->redirect_o2_edit_link_to_github( array(), $post_id );

		$this->assertSame( $expected, $actions[30]['href'] ?? null );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{string, string|null}>
	 */
	public static function data_edit_links(): array {
		$edit = 'https://github.com/WordPress/example/edit/trunk/docs/page.md';

		return array(
			'blob URL'        => array( 'https://github.com/WordPress/example/blob/trunk/docs/page.md', $edit ),
			'mixed case host' => array( 'https://GitHub.com/WordPress/example/blob/trunk/docs/page.md', $edit ),
			'another host'    => array( 'https://example.org/docs/page.md', null ),
		);
	}
}
