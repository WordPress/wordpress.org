<?php
/**
 * Tests for the handbook table of contents.
 *
 * @package handbook
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || die();

/**
 * Tests that the table of contents nests its lists according to heading levels.
 */
class WPorg_Handbook_TOC_Test extends WPorg_Handbook_TestCase {

	/**
	 * Heading levels, and the list depth expected for each.
	 *
	 * @return array<string, array{int[], int[]}>
	 */
	public static function data_heading_levels(): array {
		return array(
			'one level at a time'                => array( array( 2, 3, 2 ), array( 1, 2, 1 ) ),
			'back up two levels'                 => array( array( 2, 3, 4, 2 ), array( 1, 2, 3, 1 ) ),
			'ends in a nested list'              => array( array( 2, 3, 4 ), array( 1, 2, 3 ) ),
			'skips a level on the way down'      => array( array( 2, 4, 2 ), array( 1, 2, 1 ) ),
			'returns to a skipped level'         => array( array( 2, 4, 3, 2 ), array( 1, 2, 2, 1 ) ),
			'goes above the first heading level' => array( array( 3, 2, 3 ), array( 1, 1, 2 ) ),
		);
	}

	/**
	 * Tests the list depth of each entry, and that no list is left open.
	 *
	 * @dataProvider data_heading_levels
	 *
	 * @param int[] $levels Heading levels, in document order.
	 * @param int[] $depths Expected list depth of each table of contents entry.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'data_heading_levels' )]
	public function test_list_nesting( array $levels, array $depths ): void {
		global $wp_query;

		$content = '';
		foreach ( $levels as $i => $level ) {
			$content .= "<h{$level}>Heading {$i}</h{$level}>\n";
		}

		$wp_query->in_the_loop = true;
		$output                = ( new WPorg_Handbook_TOC( array( 'handbook' ) ) )->add_toc( $content );
		$wp_query->in_the_loop = false;

		$toc = substr( $output, 0, strpos( $output, '</div>' ) );
		preg_match_all( '#<ul[^>]*>|</ul>|<a href="\#heading-\d+">#', $toc, $matches );

		$depth  = 0;
		$actual = array();
		foreach ( $matches[0] as $tag ) {
			if ( str_starts_with( $tag, '<ul' ) ) {
				++$depth;
			} elseif ( '</ul>' === $tag ) {
				--$depth;
			} else {
				$actual[] = $depth;
			}
		}

		$this->assertSame( $depths, $actual );
		$this->assertSame( 0, $depth, 'Every list should be closed.' );
	}
}
