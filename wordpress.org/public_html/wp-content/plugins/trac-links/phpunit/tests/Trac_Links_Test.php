<?php
/**
 * Tests for the ticket and changeset links added to posts and comments.
 *
 * @package trac-links
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || die();

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers which parts of the content get linked.
 */
class Trac_Links_Test extends TestCase {

	/**
	 * References are linked in text, and left alone inside tags and code.
	 *
	 * @param string $content  Content as stored.
	 * @param string $expected Content with its references linked.
	 */
	#[DataProvider( 'data_content' )]
	public function test_links_references_in_text_only( string $content, string $expected ): void {
		$this->assertSame( $expected, markup_wporg_links( $content ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function data_content(): array {
		$ticket = '<a href="https://core.trac.wordpress.org/ticket/12345">#12345</a>';

		return array(
			'text'                => array(
				'See #12345 and [54321].',
				"See $ticket and <a href=\"https://core.trac.wordpress.org/changeset/54321\">[54321]</a>.",
			),
			'tag spanning lines'  => array(
				"Hover <span title=\"First line\n#12345 second line\">here</span> for #12345",
				"Hover <span title=\"First line\n#12345 second line\">here</span> for $ticket",
			),
			'inside code element' => array(
				'<code>#12345</code> fixes #12345',
				"<code>#12345</code> fixes $ticket",
			),
		);
	}
}
