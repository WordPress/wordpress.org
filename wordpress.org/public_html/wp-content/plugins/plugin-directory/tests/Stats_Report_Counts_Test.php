<?php
/**
 * Tests the stats report's counts of pending plugins and close reasons.
 *
 * @package plugin-directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Admin\Tools\Stats_Report;

/**
 * Tests for the counts `Stats_Report::get_stats()` reads through joins.
 *
 * @group plugin-directory
 */
#[Group( 'plugin-directory' )]
class Stats_Report_Counts_Test extends TestCase {

	/**
	 * A made-up ID; each test's conversations count up from it.
	 *
	 * @var int
	 */
	const FIRST_CONVERSATION_ID = 987650000;

	/**
	 * Conversations created during a test.
	 *
	 * @var int
	 */
	protected int $conversations = 0;

	/**
	 * IDs of posts created during a test.
	 *
	 * @var int[]
	 */
	protected array $posts = array();

	/**
	 * Keeps the report from asking FreeScout.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		add_filter( 'pre_http_request', array( $this, 'block_request' ) );
	}

	/**
	 * Removes what the test added.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		global $wpdb;

		remove_filter( 'pre_http_request', array( $this, 'block_request' ) );

		foreach ( $this->posts as $post_id ) {
			$wpdb->delete( $wpdb->posts, array( 'ID' => $post_id ) );
			$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $post_id ) );
			clean_post_cache( $post_id );
		}
		for ( $id = self::FIRST_CONVERSATION_ID; $id < self::FIRST_CONVERSATION_ID + $this->conversations; $id++ ) {
			$wpdb->delete( "{$wpdb->base_prefix}helpscout", array( 'id' => $id ) );
			$wpdb->delete( "{$wpdb->base_prefix}helpscout_meta", array( 'helpscout_id' => $id ) );
		}

		parent::tearDown();
	}

	/**
	 * Fails a request.
	 *
	 * @return WP_Error
	 */
	public function block_request(): WP_Error {
		return new WP_Error( 'blocked', 'Blocked.' );
	}

	/**
	 * Without pending plugins, each count is zero.
	 *
	 * @return void
	 */
	public function test_counts_nothing_without_pending_plugins(): void {
		$this->assertSame( $this->why( 0, 0, 0 ), $this->get_why() );
	}

	/**
	 * Each pending plugin is counted once, by its conversations' statuses.
	 *
	 * @return void
	 */
	public function test_counts_each_pending_plugin_once(): void {
		$this->create_post( 'counts-closed' );
		$this->create_conversation( 'closed', array( 'counts-closed' ) );

		$this->create_post( 'counts-both' );
		$this->create_conversation( 'closed', array( 'counts-both' ) );
		$this->create_conversation( 'closed', array( 'counts-both' ) );
		$this->create_conversation( 'active', array( 'counts-both' ) );

		// One conversation about two plugins.
		$this->create_post( 'counts-shared-a' );
		$this->create_post( 'counts-shared-b' );
		$this->create_conversation( 'active', array( 'counts-shared-a', 'counts-shared-b' ) );

		$this->create_post( 'counts-none' );
		$this->create_post( 'counts-spam' );
		$this->create_conversation( 'spam', array( 'counts-spam' ) );

		// Not pending, or about something other than plugins.
		$this->create_post( 'counts-published', 'publish' );
		$this->create_conversation( 'active', array( 'counts-published' ) );
		$this->create_conversation( 'active', array( 'counts-none' ), 'themes' );

		$this->assertSame( $this->why( 1, 3, 2 ), $this->get_why() );
	}

	/**
	 * Slugs match as the database compares them, and posts that share one, or have none, are counted apart.
	 *
	 * @return void
	 */
	public function test_matches_slugs_as_the_database_does(): void {
		$this->create_post( '%d0%bf%d0%bb%d0%b0%d0%b3%d0%b8%d0%bd' );
		$this->create_conversation( 'closed', array( '%d0%bf%d0%bb%d0%b0%d0%b3%d0%b8%d0%bd' ) );

		$this->create_post( 'counts-case' );
		$this->create_conversation( 'closed', array( 'Counts-CASE' ) );

		$this->create_post( 'counts-twice' );
		$this->create_post( 'counts-twice' );
		$this->create_conversation( 'active', array( 'counts-twice' ) );

		$this->create_post( '' );
		$this->create_post( '' );

		// A prefix isn't a match.
		$this->create_post( 'counts-prefix' );
		$this->create_conversation( 'active', array( 'counts-prefix-2' ) );

		$this->assertSame( $this->why( 2, 2, 3 ), $this->get_why() );
	}

	/**
	 * Pending posts of other types are counted too.
	 *
	 * @return void
	 */
	public function test_counts_pending_posts_of_other_types(): void {
		$this->create_post( 'counts-page', 'pending', 'page' );
		$this->create_post( 'counts-plugin' );

		$this->assertSame( $this->why( 0, 0, 2 ), $this->get_why() );
	}

	/**
	 * Close reasons are those of the plugins closed in the interval; plugins without one are left out.
	 *
	 * @return void
	 */
	public function test_counts_close_reasons_in_the_interval(): void {
		$closed = array(
			array( '2001-02-05', array( 'security-issue' ) ),
			array( '2001-02-06', array( 'security-issue' ) ),
			array( '2001-02-07', array( 'author-request' ) ),
			array( '2001-02-07', array( 'author-request', 'unused' ) ),
			array( '2001-02-07', array( '' ) ),
			array( '2001-02-07', array() ),
			array( '2001-01-01', array( 'guideline-violation' ) ),
			array( '2001-02-20', array( 'guideline-violation' ) ),
		);
		foreach ( $closed as $i => list( $date, $reasons ) ) {
			$post_id = $this->create_post( "counts-closed-{$i}", 'closed' );
			add_post_meta( $post_id, 'plugin_closed_date', "{$date} 10:00:00" );
			foreach ( $reasons as $reason ) {
				add_post_meta( $post_id, '_close_reason', $reason );
			}
		}

		$stats = Stats_Report::instance()->get_stats(
			array(
				'date'     => '2001-02-10',
				'num_days' => 7,
			)
		);
		ksort( $stats['plugin_delist_reasons'] );

		$this->assertSame(
			array(
				''               => 1,
				'author-request' => 2,
				'security-issue' => 2,
				'unused'         => 1,
			),
			$stats['plugin_delist_reasons']
		);

		$stats = Stats_Report::instance()->get_stats( array( 'date' => '1999-01-01' ) );
		$this->assertSame( array(), $stats['plugin_delist_reasons'] );
	}

	/**
	 * Gets the breakdown of the pending plugins.
	 *
	 * @return int[]
	 */
	protected function get_why(): array {
		return Stats_Report::instance()->get_stats()['in_queue_pending_why'];
	}

	/**
	 * Builds an expected breakdown.
	 *
	 * @param int $author   Plugins waiting on their author.
	 * @param int $reviewer Plugins waiting on a reviewer.
	 * @param int $noemail  Plugins without a conversation that is open or closed.
	 * @return int[]
	 */
	protected function why( int $author, int $reviewer, int $noemail ): array {
		return compact( 'author', 'reviewer', 'noemail' );
	}

	/**
	 * Creates a post as is: wp_insert_post() would change some of these slugs.
	 *
	 * @param string $slug   Slug.
	 * @param string $status Optional. Status. Default 'pending'.
	 * @param string $type   Optional. Post type. Default 'plugin'.
	 * @return int Post ID.
	 */
	protected function create_post( string $slug, string $status = 'pending', string $type = 'plugin' ): int {
		global $wpdb;

		$wpdb->insert(
			$wpdb->posts,
			array(
				'post_type'             => $type,
				'post_name'             => $slug,
				'post_status'           => $status,
				'post_title'            => 'Stats Report Counts',
				'post_content'          => '',
				'post_excerpt'          => '',
				'to_ping'               => '',
				'pinged'                => '',
				'post_content_filtered' => '',
			)
		);
		$this->posts[] = $wpdb->insert_id;

		return $wpdb->insert_id;
	}

	/**
	 * Creates a conversation in WordPress.org's copy of the helpdesk.
	 *
	 * @param string   $status Status.
	 * @param string[] $slugs  Slugs it mentions.
	 * @param string   $type   Optional. What the slugs are of, 'plugins' or 'themes'. Default 'plugins'.
	 * @return void
	 */
	protected function create_conversation( string $status, array $slugs, string $type = 'plugins' ): void {
		global $wpdb;

		$id = self::FIRST_CONVERSATION_ID + $this->conversations++;
		$wpdb->insert(
			"{$wpdb->base_prefix}helpscout",
			array(
				'id'     => $id,
				'status' => $status,
			)
		);
		foreach ( $slugs as $slug ) {
			$wpdb->insert(
				"{$wpdb->base_prefix}helpscout_meta",
				array(
					'helpscout_id' => $id,
					'meta_key'     => $type, // phpcs:ignore WordPress.DB.SlowDBQuery -- Test fixture.
					'meta_value'   => $slug, // phpcs:ignore WordPress.DB.SlowDBQuery -- Test fixture.
				)
			);
		}
	}
}
