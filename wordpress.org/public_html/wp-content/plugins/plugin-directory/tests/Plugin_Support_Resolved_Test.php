<?php
/**
 * Tests for the support thread stats job.
 *
 * @package WordPressdotorg\Plugin_Directory\Tests
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use WordPressdotorg\Plugin_Directory\Jobs\Plugin_Support_Resolved;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;

/*
 * Defined in the namespace of the job, not globally: other code checks for the global constant
 * to decide whether the forums exist, and would call switch_to_blog() on this single site.
 */
foreach ( array( 'WPORG_SUPPORT_FORUMS_BLOGID', 'WPORG_PLUGIN_DIRECTORY_BLOGID' ) as $wporg_blog_id_constant ) {
	if ( ! defined( 'WordPressdotorg\Plugin_Directory\Jobs\\' . $wporg_blog_id_constant ) ) {
		define( 'WordPressdotorg\Plugin_Directory\Jobs\\' . $wporg_blog_id_constant, 1 );
	}
}
unset( $wporg_blog_id_constant );

/**
 * Tests that the job stores the right stats, and only writes the ones that changed.
 *
 * The forum topics live in the same site as the plugins here.
 *
 * @group jobs
 */
#[Group( 'jobs' )]
class Plugin_Support_Resolved_Test extends WP_UnitTestCase {

	/** The meta keys the job maintains. */
	private const META_KEYS = array( 'support_threads', 'support_threads_resolved', '_last_support_thread' );

	/**
	 * The ID of the plugins forum.
	 *
	 * @var int
	 */
	private int $forum_id;

	/**
	 * The meta writes seen during the last run_job() call, as "post ID:meta key".
	 *
	 * @var string[]
	 */
	private array $writes = array();

	/**
	 * Create the plugins forum.
	 */
	public function set_up(): void {
		parent::set_up();

		register_taxonomy( 'topic-plugin', 'topic' );

		$this->forum_id = self::factory()->post->create(
			array(
				'post_type' => 'forum',
				'post_name' => 'plugins-and-hacks',
			)
		);

		$log = function ( $meta_id, $post_id, $meta_key ) {
			if ( in_array( $meta_key, self::META_KEYS, true ) ) {
				$this->writes[] = "$post_id:$meta_key";
			}
		};
		add_action( 'added_post_meta', $log, 10, 3 );
		add_action( 'updated_post_meta', $log, 10, 3 );
	}

	/**
	 * Remove the taxonomy.
	 */
	public function tear_down(): void {
		unregister_taxonomy( 'topic-plugin' );

		parent::tear_down();
	}

	/**
	 * Every stat is created on the first run, zeros included, and an unchanged run writes nothing.
	 */
	public function test_creates_missing_stats_then_leaves_them_alone(): void {
		$answered   = $this->create_plugin( 'answered' );
		$unanswered = $this->create_plugin( 'unanswered' );
		$no_support = $this->create_plugin( 'no-support' );

		$this->create_topic( 'answered', 'yes', '-3 days' );
		$latest = $this->create_topic( 'answered', 'no', '-1 day' );
		$muted  = $this->create_topic( 'unanswered', 'mu', '-2 days' );

		$this->assertCount( 6, $this->run_job() );
		$this->assertSame( array( '2', '1', $latest ), $this->get_stats( $answered ) );
		$this->assertSame( array( '0', '0', $muted ), $this->get_stats( $unanswered ) );
		$this->assertSame( array( false, false, false ), $this->get_stats( $no_support ) );

		$this->assertSame( array(), $this->run_job() );
	}

	/**
	 * Only the stats that changed are written.
	 */
	public function test_writes_only_what_changed(): void {
		$changed = $this->create_plugin( 'changed' );
		$this->create_plugin( 'unchanged' );

		$this->create_topic( 'changed', 'no', '-3 days' );
		$this->create_topic( 'unchanged', 'no', '-3 days' );
		$this->run_job();

		$latest = $this->create_topic( 'changed', 'no', '-1 day' );

		$this->assertSame(
			array( "$changed:support_threads", "$changed:_last_support_thread" ),
			$this->run_job()
		);
		$this->assertSame( array( '2', '0', $latest ), $this->get_stats( $changed ) );
	}

	/**
	 * Duplicate meta rows are brought in line, even when the first one is right.
	 */
	public function test_corrects_duplicate_rows(): void {
		$plugin = $this->create_plugin( 'duplicate-meta' );
		$this->create_topic( 'duplicate-meta', 'yes', '-1 day' );

		add_post_meta( $plugin, 'support_threads', 1 );
		add_post_meta( $plugin, 'support_threads', 5 );
		$this->run_job();

		$this->assertSame( array( '1', '1' ), get_post_meta( $plugin, 'support_threads', false ) );
	}

	/**
	 * A numeric slug is a slug, not the ID of some other plugin.
	 */
	public function test_numeric_slug_is_not_a_post_id(): void {
		$bystander = $this->create_plugin( 'bystander' );
		$numeric   = $this->create_plugin( (string) $bystander );
		$latest    = $this->create_topic( (string) $bystander, 'yes', '-1 day' );

		$this->run_job();

		$this->assertSame( array( '1', '1', $latest ), $this->get_stats( $numeric ) );
		$this->assertSame( array( false, false, false ), $this->get_stats( $bystander ) );
	}

	/**
	 * Only published plugins get stats, whatever else has the slug.
	 */
	public function test_skips_unpublished_and_unknown_plugins(): void {
		$closed    = $this->create_plugin( 'closed-plugin', 'closed' );
		$published = $this->create_plugin( 'published-plugin' );
		$trashed   = $this->create_plugin( 'trashed-copy' );
		$page      = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'published-plugin',
			)
		);

		// Bypass wp_unique_post_slug() and the __trashed suffix.
		global $wpdb;
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_name'   => 'published-plugin',
				'post_status' => 'trash',
			),
			array( 'ID' => $trashed )
		);
		clean_post_cache( $trashed );

		$this->create_topic( 'closed-plugin', 'yes', '-1 day' );
		$this->create_topic( 'published-plugin', 'yes', '-1 day' );
		$this->create_topic( 'not-a-plugin', 'yes', '-1 day' );

		$this->run_job();

		$this->assertSame( '1', $this->get_stats( $published )[0] );
		foreach ( array( $closed, $trashed, $page ) as $post_id ) {
			$this->assertSame( array( false, false, false ), $this->get_stats( $post_id ) );
		}
	}

	/**
	 * A plugin with no recent threads is reset to zero, and keeps the date of its last thread.
	 */
	public function test_resets_plugins_without_recent_threads(): void {
		$plugin = $this->create_plugin( 'gone-quiet' );
		$last   = (string) strtotime( '-3 months' );

		update_post_meta( $plugin, 'support_threads', 4 );
		update_post_meta( $plugin, 'support_threads_resolved', 2 );
		update_post_meta( $plugin, '_last_support_thread', $last );
		$this->run_job();

		$this->assertSame( array( '0', '0', $last ), $this->get_stats( $plugin ) );
		$this->assertSame( array(), $this->run_job() );
	}

	/**
	 * A failed forum query must not reset the stats of plugins with recent threads.
	 */
	public function test_failed_forum_query_keeps_stats(): void {
		global $wpdb;

		$plugin = $this->create_plugin( 'kept' );
		$this->create_topic( 'kept', 'yes', '-1 day' );
		$this->run_job();
		$stats = $this->get_stats( $plugin );

		$break = fn( $query ) => str_contains( $query, 'topic_resolved' ) ? 'SELECT broken FROM' : $query;
		add_filter( 'query', $break );

		$suppress = $wpdb->suppress_errors();
		$writes   = $this->run_job();
		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $break );

		$this->assertSame( array(), $writes );
		$this->assertSame( $stats, $this->get_stats( $plugin ) );
	}

	/**
	 * A plugin whose stored thread is old, but which has a new one, keeps its stats when a query fails.
	 */
	public function test_failed_query_does_not_reset_a_plugin_with_a_new_thread(): void {
		global $wpdb;

		$plugin = $this->create_plugin( 'new-thread' );
		$quiet  = $this->create_plugin( 'no-new-thread' );
		$last   = (string) strtotime( '-3 months' );
		$latest = $this->create_topic( 'new-thread', 'no', '-1 day' );

		foreach ( array( $plugin, $quiet ) as $post_id ) {
			update_post_meta( $post_id, 'support_threads', 4 );
			update_post_meta( $post_id, 'support_threads_resolved', 2 );
			update_post_meta( $post_id, '_last_support_thread', $last );
		}

		// The forum query fails, then the plugin lookup.
		foreach ( array( 'topic_resolved', "{$wpdb->posts}.post_name" ) as $needle ) {
			$break = fn( $query ) => str_contains( $query, $needle ) ? 'SELECT broken FROM' : $query;
			add_filter( 'query', $break );

			$suppress = $wpdb->suppress_errors();
			$this->run_job();
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $break );

			$this->assertSame( array( '4', '2', $last ), $this->get_stats( $plugin ), "Failed: $needle" );
		}

		// The lookup failing does not stop the reset of other plugins.
		$this->assertSame( array( '0', '0', $last ), $this->get_stats( $quiet ) );

		$this->run_job();
		$this->assertSame( array( '1', '0', $latest ), $this->get_stats( $plugin ) );
	}

	/**
	 * Plugins past the first chunk of 100 are updated, without a lookup for each.
	 */
	public function test_looks_plugins_up_in_chunks(): void {
		global $wpdb;

		$plugins = array();
		for ( $i = 0; $i < 101; $i++ ) {
			$plugins[] = $this->create_plugin( "chunked-$i" );
			$this->create_topic( "chunked-$i", 'no', '-1 day' );
		}
		$this->run_job();

		foreach ( $plugins as $plugin ) {
			$this->assertSame( '1', $this->get_stats( $plugin )[0] );
		}

		$queries = $wpdb->num_queries;
		$this->assertSame( array(), $this->run_job() );
		$this->assertLessThan( 20, $wpdb->num_queries - $queries );
	}

	/**
	 * Run the job with a cold cache.
	 *
	 * @return string[] The meta writes it made, as "post ID:meta key".
	 */
	private function run_job(): array {
		wp_cache_flush();
		$this->writes = array();

		Plugin_Support_Resolved::cron_trigger();

		return $this->writes;
	}

	/**
	 * Create a plugin.
	 *
	 * @param string $slug   The plugin slug.
	 * @param string $status The post status.
	 * @return int The post ID.
	 */
	private function create_plugin( string $slug, string $status = 'publish' ): int {
		$plugin = Plugin_Directory::create_plugin_post(
			array(
				'post_name'   => $slug,
				'post_status' => $status,
			)
		);
		$this->assertInstanceOf( WP_Post::class, $plugin );

		return $plugin->ID;
	}

	/**
	 * Create a support topic for a plugin.
	 *
	 * @param string $slug     The plugin slug.
	 * @param string $resolved The resolution: yes, no, or mu.
	 * @param string $date     The relative date of the topic.
	 * @return string The timestamp of the topic, as stored in meta.
	 */
	private function create_topic( string $slug, string $resolved, string $date ): string {
		$timestamp = strtotime( $date );
		$topic_id  = self::factory()->post->create(
			array(
				'post_type'   => 'topic',
				'post_parent' => $this->forum_id,
				'post_date'   => gmdate( 'Y-m-d H:i:s', $timestamp ),
			)
		);
		update_post_meta( $topic_id, 'topic_resolved', $resolved );

		$term = get_term_by( 'slug', $slug, 'topic-plugin' );
		if ( ! $term ) {
			$term = get_term( wp_insert_term( "Plugin $slug", 'topic-plugin', array( 'slug' => $slug ) )['term_id'] );
		}
		wp_set_object_terms( $topic_id, $term->term_id, 'topic-plugin' );

		return (string) $timestamp;
	}

	/**
	 * Get the stored stats of a plugin.
	 *
	 * @param int $post_id The post ID.
	 * @return array The support_threads, support_threads_resolved and _last_support_thread values, false when missing.
	 */
	private function get_stats( int $post_id ): array {
		return array_map(
			fn( $key ) => metadata_exists( 'post', $post_id, $key ) ? get_post_meta( $post_id, $key, true ) : false,
			self::META_KEYS
		);
	}
}
