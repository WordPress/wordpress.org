<?php
/**
 * Tests for importing Trac timeline feeds.
 *
 * @package wporg-trac-watcher
 */

declare( strict_types = 1 );

use function WordPressdotorg\Trac\Watcher\Trac\import_trac_feed;

/**
 * Covers import_trac_feed().
 */
class WPorg_Trac_Watcher_Feed_Import_Test extends WPorg_Trac_Watcher_TestCase {

	/**
	 * The timeline, newest first, as Trac would serve it.
	 *
	 * @var array
	 */
	protected array $timeline = array();

	/**
	 * The `max` of each feed request, in order.
	 *
	 * @var int[]
	 */
	protected array $requests = array();

	/**
	 * Limits whose request fails.
	 *
	 * @var int[]
	 */
	protected array $failing = array();

	/**
	 * Revisions committed just before the request with that limit, as [ from, to ] keyed by limit.
	 *
	 * @var array
	 */
	protected array $arrivals = array();

	/**
	 * Empties the Trac table and serves the fake timeline in place of Trac.
	 */
	public function setUp(): void {
		global $wpdb;

		parent::setUp();

		// The table can already hold a site's own import, which the tests would take as theirs. The rollback restores it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		$wpdb->query( "DELETE FROM {$this->svn['trac_table']}" );

		$this->timeline = array();
		$this->requests = array();
		$this->failing  = array();
		$this->arrivals = array();

		add_filter( 'pre_http_request', array( $this, 'serve_feed' ), 10, 3 );
	}

	/**
	 * Answers a timeline feed request.
	 *
	 * @param false|array $preempt Whether to preempt the request.
	 * @param array       $args    Request arguments.
	 * @param string      $url     Request URL.
	 * @return array
	 */
	public function serve_feed( $preempt, $args, $url ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$max              = (int) $query['max'];
		$this->requests[] = $max;

		if ( isset( $this->arrivals[ $max ] ) ) {
			$this->commit( ...$this->arrivals[ $max ] );
		}

		if ( in_array( $max, $this->failing, true ) ) {
			return array(
				'headers'  => array(),
				'body'     => 'Timeout',
				'response' => array(
					'code'    => 504,
					'message' => 'Gateway Timeout',
				),
				'cookies'  => array(),
			);
		}

		$items = '';
		foreach ( array_slice( $this->timeline, 0, $max ) as $revision ) {
			$items .= sprintf(
				'<item><dc:creator>committer</dc:creator><pubDate>%1$s</pubDate><title>Changeset %2$d</title><link>https://core.trac.wordpress.org/changeset/%2$d</link><description>Commit %2$d.</description><category>changeset</category></item>',
				gmdate( 'D, d M Y H:i:s \G\M\T', 1765000000 + $revision ),
				$revision
			);
		}

		return array(
			'headers'  => array(),
			'body'     => '<?xml version="1.0"?><rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><title>Timeline</title>' . $items . '</channel></rss>',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Puts revisions on the timeline, newest first.
	 *
	 * @param int $from Oldest revision.
	 * @param int $to   Newest revision.
	 */
	protected function commit( int $from, int $to ): void {
		$this->timeline = array_merge( range( $to, $from ), $this->timeline );
	}

	/**
	 * Returns the imported revisions, in insertion order.
	 *
	 * @return int[]
	 */
	protected function imported(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The plugin's own table.
		$titles = $wpdb->get_col( "SELECT title FROM {$this->svn['trac_table']} ORDER BY id ASC" );

		return array_map(
			static fn( $title ) => (int) substr( $title, strlen( 'Changeset ' ) ),
			$titles
		);
	}

	/**
	 * A burst of more than 50 items between polls is imported in full.
	 */
	public function test_imports_burst_larger_than_first_request(): void {
		$this->commit( 1, 10 );
		import_trac_feed( $this->svn );
		$this->assertSame( array( 50 ), $this->requests );

		$this->requests = array();
		$this->commit( 11, 130 );
		import_trac_feed( $this->svn );

		$this->assertSame( array( 50, 250 ), $this->requests );
		$this->assertSame( range( 1, 130 ), $this->imported() );
	}

	/**
	 * A failed larger request keeps what the smaller one found.
	 */
	public function test_failed_larger_request_keeps_first_page(): void {
		$this->commit( 1, 10 );
		import_trac_feed( $this->svn );

		$this->failing = array( 250 );
		$this->commit( 11, 130 );
		import_trac_feed( $this->svn );

		$this->assertSame( array_merge( range( 1, 10 ), range( 81, 130 ) ), $this->imported() );
	}

	/**
	 * Items that land between two requests of one poll are imported oldest first.
	 */
	public function test_items_arriving_between_requests_are_imported_in_order(): void {
		$this->commit( 1, 10 );
		import_trac_feed( $this->svn );

		$this->commit( 11, 130 );
		$this->arrivals = array( 250 => array( 131, 140 ) );
		import_trac_feed( $this->svn );

		$this->assertSame( range( 1, 140 ), $this->imported() );
	}

	/**
	 * A failed first request imports nothing.
	 */
	public function test_failed_first_request_imports_nothing(): void {
		$this->failing = array( 50 );
		$this->commit( 1, 10 );
		import_trac_feed( $this->svn );

		$this->assertSame( array(), $this->imported() );
	}

	/**
	 * A poll with nothing new stops after the first request.
	 */
	public function test_stops_at_known_entry(): void {
		$this->commit( 1, 60 );
		import_trac_feed( $this->svn );

		$this->requests = array();
		import_trac_feed( $this->svn );

		$this->assertSame( array( 50 ), $this->requests );
		$this->assertSame( range( 1, 60 ), $this->imported() );
	}

	/**
	 * The cron event runs the named import function.
	 */
	public function test_cron_hook_runs_import_trac_feeds(): void {
		$this->assertSame( 10, has_action( 'import_trac_feeds', 'WordPressdotorg\\Trac\\Watcher\\Trac\\import_trac_feeds' ) );
	}

	/**
	 * An SVN without a Trac table is skipped without a request.
	 */
	public function test_skips_svn_without_trac_table(): void {
		$this->commit( 1, 10 );
		import_trac_feed( array_merge( $this->svn, array( 'trac_table' => false ) ) );

		$this->assertSame( array(), $this->requests );
	}
}
