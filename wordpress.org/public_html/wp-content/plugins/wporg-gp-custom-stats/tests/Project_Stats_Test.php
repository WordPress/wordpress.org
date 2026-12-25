<?php
/**
 * Tests for the project translation counts stored for translate.wordpress.org.
 *
 * @package wporg-gp-custom-stats
 */

/**
 * Compares the stored counts with those of GP_Translation_Set, which counts one translation set at a time.
 */
class Project_Stats_Test extends GP_UnitTestCase {
	/**
	 * The instance under test.
	 *
	 * @var WPorg_GP_Project_Stats
	 */
	private $stats;

	/**
	 * The projects, keyed by path.
	 *
	 * @var GP_Project[]
	 */
	private $projects = array();

	/**
	 * Creates the table, and projects shaped like those of WordPress and plugins.
	 */
	public function setUp(): void {
		parent::setUp();

		global $wpdb;

		$this->stats = wporg_gp_custom_stats()->project;

		// This is a temporary table, as WP_UnitTestCase rewrites the query.
		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS {$wpdb->project_translation_status} (
				`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				`project_id` int(10) unsigned NOT NULL,
				`locale` varchar(10) NOT NULL,
				`locale_slug` varchar(255) NOT NULL,
				`all` int(10) unsigned NOT NULL DEFAULT '0',
				`current` int(10) unsigned NOT NULL DEFAULT '0',
				`waiting` int(10) unsigned NOT NULL DEFAULT '0',
				`fuzzy` int(10) unsigned NOT NULL DEFAULT '0',
				`warnings` int(10) unsigned NOT NULL DEFAULT '0',
				`untranslated` int(10) unsigned NOT NULL DEFAULT '0',
				`has_pending` tinyint(1) NOT NULL DEFAULT 0,
				`date_added` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				`date_modified` datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
				PRIMARY KEY (`id`),
				UNIQUE KEY `project_locale` (`project_id`,`locale`,`locale_slug`)
			)"
		);

		$this->create_project( 'wp' );
		$this->create_project( 'wp/dev', array( 'de/default', 'de/formal', 'nl/default' ) );
		$this->create_project( 'wp/dev/admin', array( 'de/default', 'de/formal', 'nl/default' ) );
		$this->create_project( 'wp/dev/admin/network', array( 'de/default', 'fr/default' ) );
		$this->create_project( 'wp/dev/old', array( 'de/default', 'nl/default' ), 0 );
		$this->create_project( 'plugins' );
		$this->create_project( 'plugins/foo' );
		$this->create_project( 'plugins/foo/dev', array( 'de/default', 'nl/default' ) );
		$this->create_project( 'plugins/foo/stable', array( 'de/default', 'fr/default' ) );

		$this->stats->projects_to_update = array();
	}

	/**
	 * Removes the pending updates, so that they don't run on shutdown.
	 */
	public function tearDown(): void {
		$this->stats->projects_to_update = array();

		parent::tearDown();
	}

	/**
	 * Restore the PHPUnit 9 API that Core's expectDeprecated() relies on.
	 *
	 * @return array[]
	 */
	public function getAnnotations(): array {
		return array(
			'class'  => array(),
			'method' => array(),
		);
	}

	/**
	 * An import updates all locales of the project and its parents, except for the top-level one.
	 */
	public function test_import_updates_project_and_parents() {
		$this->import( 'wp/dev/admin/network' );
		$this->stats->shutdown();

		$this->assert_rows(
			array(
				'wp/dev de/default',
				'wp/dev fr/default',
				'wp/dev/admin de/default',
				'wp/dev/admin fr/default',
				'wp/dev/admin/network de/default',
				'wp/dev/admin/network fr/default',
			)
		);
	}

	/**
	 * A project with translation sets of its own also includes its active sub projects, but not the inactive ones.
	 */
	public function test_import_of_parent_includes_active_sub_projects() {
		$this->import( 'wp/dev' );
		$this->stats->shutdown();

		$this->assert_rows( array( 'wp/dev de/default', 'wp/dev de/formal', 'wp/dev nl/default' ) );
	}

	/**
	 * An inactive project is counted itself, but not as a part of its parent.
	 */
	public function test_import_of_inactive_project() {
		$this->import( 'wp/dev/old' );
		$this->stats->shutdown();

		$this->assert_rows( array( 'wp/dev de/default', 'wp/dev nl/default', 'wp/dev/old de/default', 'wp/dev/old nl/default' ) );
	}

	/**
	 * A parent is updated for the locales of all of its changed sub projects.
	 */
	public function test_parent_includes_locales_of_all_changed_sub_projects() {
		$this->import( 'plugins/foo/dev' );
		$this->import( 'plugins/foo/stable' );
		$this->stats->shutdown();

		$this->assert_rows(
			array(
				'plugins/foo de/default',
				'plugins/foo fr/default',
				'plugins/foo nl/default',
				'plugins/foo/dev de/default',
				'plugins/foo/dev nl/default',
				'plugins/foo/stable de/default',
				'plugins/foo/stable fr/default',
			)
		);
	}

	/**
	 * Saving and deleting a translation only updates its own locale and variant.
	 */
	public function test_saved_and_deleted_translation() {
		$set         = $this->get_set( 'wp/dev/admin', 'de/formal' );
		$original    = $this->factory->original->create( array( 'project_id' => $set->project_id ) );
		$translation = $this->factory->translation->create(
			array(
				'translation_set_id' => $set->id,
				'original_id'        => $original->id,
				'status'             => 'waiting',
			)
		);
		$this->stats->shutdown();

		$rows = $this->assert_rows( array( 'wp/dev de/formal', 'wp/dev/admin de/formal' ) );
		$this->assertSame( '1', $rows['wp/dev de/formal']['has_pending'] );
		$waiting = (int) $rows['wp/dev de/formal']['waiting'];

		$translation->delete();
		$this->stats->shutdown();

		$rows = $this->assert_rows( array( 'wp/dev de/formal', 'wp/dev/admin de/formal' ) );
		$this->assertSame( $waiting - 1, (int) $rows['wp/dev de/formal']['waiting'] );
	}

	/**
	 * Hidden strings only count for users who can write to the project.
	 */
	public function test_hidden_strings() {
		$this->set_normal_user_as_current();
		$this->import( 'plugins/foo/dev' );
		$this->stats->shutdown();
		$rows   = $this->assert_rows( array( 'plugins/foo de/default', 'plugins/foo nl/default', 'plugins/foo/dev de/default', 'plugins/foo/dev nl/default' ) );
		$public = (int) $rows['plugins/foo/dev de/default']['all'];

		$this->set_admin_user_as_current();
		$this->import( 'plugins/foo/dev' );
		$this->stats->shutdown();
		$rows = $this->assert_rows( array( 'plugins/foo de/default', 'plugins/foo nl/default', 'plugins/foo/dev de/default', 'plugins/foo/dev nl/default' ) );
		$this->assertSame( $public + 1, (int) $rows['plugins/foo/dev de/default']['all'] );
	}

	/**
	 * The counts GlotPress caches for each translation set are replaced with the new ones.
	 */
	public function test_glotpress_cache_is_refreshed() {
		$set = $this->get_set( 'plugins/foo/dev', 'de/default' );
		wp_cache_set( $set->id, array( '_version' => GP_CACHE_VERSION ), 'translation_set_status_breakdown' );

		$this->import( 'plugins/foo/dev' );
		$this->stats->shutdown();

		$statuses = array_merge( GP::$translation->get_static( 'statuses' ), array( 'warnings', 'untranslated', 'all' ) );
		$this->assertIsArray( wp_cache_get( $set->id, 'translation_set_status_breakdown' ) );
		$cached = $this->get_glotpress_counts( $set, $statuses );

		wp_cache_delete( $set->id, 'translation_set_status_breakdown' );
		$this->assertSame( $this->get_glotpress_counts( $set, $statuses ), $cached );
		$this->assertGreaterThan( 0, $cached['rejected'] );
		$this->assertGreaterThan( 0, $cached['changesrequested'] );
	}

	/**
	 * The number of queries doesn't depend on the number of locales.
	 */
	public function test_number_of_queries() {
		global $wpdb;

		// The Rosetta Roles plugin decides on these permissions without queries.
		add_filter( 'gp_pre_can_user', '__return_false' );

		$project_id = $this->projects['plugins/foo/dev']->id;

		// GlotPress caches the number of originals the first time.
		$this->import( 'plugins/foo/dev' );
		$this->stats->shutdown();

		$this->import( 'plugins/foo/dev' );
		$before = $wpdb->num_queries;
		$this->stats->shutdown();
		$queries = $wpdb->num_queries - $before;

		foreach ( array( 'es', 'it', 'pt', 'sv', 'ja', 'ru' ) as $locale ) {
			$this->factory->translation_set->create(
				array(
					'project_id' => $project_id,
					'locale'     => $locale,
				)
			);
		}

		$this->import( 'plugins/foo/dev' );
		$before = $wpdb->num_queries;
		$this->stats->shutdown();
		$this->assertSame( $queries, $wpdb->num_queries - $before );
	}

	/**
	 * GlotPress counts the strings itself if they can't be counted all at once.
	 *
	 * @dataProvider data_failing_queries
	 *
	 * @param string $pattern Matches the query to fail.
	 */
	public function test_failed_query_falls_back_to_glotpress( $pattern ) {
		global $wpdb;

		$failed = 0;
		$fail   = function ( $query ) use ( $pattern, &$failed ) {
			if ( ! preg_match( $pattern, $query ) ) {
				return $query;
			}
			++$failed;
			return 'SELECT failing query';
		};
		add_filter( 'query', $fail );
		$suppress = $wpdb->suppress_errors();

		$this->import( 'plugins/foo/dev' );
		$this->stats->shutdown();

		$wpdb->suppress_errors( $suppress );
		remove_filter( 'query', $fail );

		$this->assertSame( 1, $failed );
		$this->assert_rows( array( 'plugins/foo de/default', 'plugins/foo nl/default', 'plugins/foo/dev de/default', 'plugins/foo/dev nl/default' ) );
	}

	/**
	 * Data provider.
	 *
	 * @return array[]
	 */
	public static function data_failing_queries() {
		return array(
			'translations' => array( '/COUNT\(DISTINCT/' ),
			'originals'    => array( '/SELECT project_id, COUNT/' ),
		);
	}

	/**
	 * The public method used by the environment scripts returns the same counts.
	 */
	public function test_get_project_translation_counts() {
		$this->assertSame( $this->get_expected_counts( 'wp/dev', 'de/default' ), $this->stats->get_project_translation_counts( $this->projects['wp/dev']->id, 'de', 'default' ) );
	}

	/**
	 * The tables that are counted are named within the part of the query HyperDB looks at.
	 */
	public function test_tables_are_near_the_start_of_the_query() {
		global $wpdb;

		$queries = array();
		$log     = function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $log );
		$this->import( 'plugins/foo/dev' );
		$this->stats->shutdown();
		remove_filter( 'query', $log );

		$queries = array_values( preg_grep( '/COUNT\(DISTINCT/', $queries ) );
		$this->assertCount( 1, $queries );
		$this->assertStringContainsString( $wpdb->gp_translations, substr( $queries[0], 0, 1000 ) );
		$this->assertStringContainsString( $wpdb->gp_originals, substr( $queries[0], 0, 1000 ) );
	}

	/**
	 * Creates a project, with strings in every status.
	 *
	 * @param string   $path        The project path.
	 * @param string[] $locale_sets The translation sets to create, as `locale/slug`.
	 * @param int      $active      Whether the project is active.
	 */
	private function create_project( $path, $locale_sets = array(), $active = 1 ) {
		$parent  = $this->projects[ dirname( $path ) ] ?? null;
		$project = $this->factory->project->create(
			array(
				'name'              => basename( $path ),
				'slug'              => basename( $path ),
				'path'              => $path,
				'parent_project_id' => $parent ? $parent->id : 0,
				'active'            => $active,
			)
		);

		$this->projects[ $path ] = $project;
		if ( ! $locale_sets ) {
			return;
		}

		$originals = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$originals[] = $this->factory->original->create(
				array(
					'project_id' => $project->id,
					'status'     => 9 === $i ? '-obsolete' : '+active',
					'priority'   => 0 === $i ? -2 : 0,
				)
			);
		}

		foreach ( $locale_sets as $n => $locale_set ) {
			list( $locale, $slug ) = explode( '/', $locale_set );

			$set = $this->factory->translation_set->create(
				array(
					'project_id' => $project->id,
					'locale'     => $locale,
					'slug'       => $slug,
				)
			);

			// The first and last are a hidden and an obsolete string, the second has several translations.
			$translations = array(
				array( 0, 'current' ),
				array( 1, 'current' ),
				array( 1, 'waiting' ),
				array( 1, 'old' ),
				array( 2, 'waiting', 'a:1:{i:0;a:1:{s:4:"tags";s:4:"Tags";}}' ),
				array( 3, 'fuzzy' ),
				array( 4, 'rejected' ),
				array( 5, 'old' ),
				array( 6, 'changesrequested' ),
				array( 9, 'current' ),
			);
			// Make the counts of each translation set different.
			$translations = array_slice( $translations, 0, count( $translations ) - $n );

			foreach ( $translations as $translation ) {
				$this->factory->translation->create(
					array(
						'translation_set_id' => $set->id,
						'original_id'        => $originals[ $translation[0] ]->id,
						'status'             => $translation[1],
						'warnings'           => $translation[2] ?? null,
					)
				);
			}
		}
	}

	/**
	 * Signals that originals were imported to a project.
	 *
	 * @param string $path The project path.
	 */
	private function import( $path ) {
		do_action( 'gp_originals_imported', $this->projects[ $path ]->id, 1, 0, 0, 0, 0 );
	}

	/**
	 * Finds a translation set.
	 *
	 * @param string $path       The project path.
	 * @param string $locale_set The translation set, as `locale/slug`.
	 * @return GP_Translation_Set|false
	 */
	private function get_set( $path, $locale_set ) {
		list( $locale, $slug ) = explode( '/', $locale_set );

		return GP::$translation_set->by_project_id_slug_and_locale( $this->projects[ $path ]->id, $slug, $locale );
	}

	/**
	 * Retrieves the counts of a translation set from GlotPress.
	 *
	 * @param GP_Translation_Set $set      The translation set.
	 * @param string[]           $statuses The statuses to count.
	 * @return int[]
	 */
	private function get_glotpress_counts( $set, $statuses ) {
		$set->update_status_breakdown();

		$counts = array();
		foreach ( $statuses as $status ) {
			$counts[ $status ] = $set->{$status . '_count'};
		}

		return $counts;
	}

	/**
	 * Adds up the counts from GlotPress for a project and its active sub projects.
	 *
	 * @param string $path       The project path.
	 * @param string $locale_set The translation set, as `locale/slug`.
	 * @return int[]
	 */
	private function get_expected_counts( $path, $locale_set ) {
		$counts = array_fill_keys( array( 'all', 'current', 'waiting', 'fuzzy', 'warnings', 'untranslated' ), 0 );

		foreach ( $this->projects as $project_path => $project ) {
			if ( $project_path !== $path && ( ! $project->active || ! str_starts_with( $project_path, "$path/" ) ) ) {
				continue;
			}

			$set = $this->get_set( $project_path, $locale_set );
			if ( $set ) {
				wp_cache_delete( $set->id, 'translation_set_status_breakdown' );
				foreach ( $this->get_glotpress_counts( $set, array_keys( $counts ) ) as $status => $count ) {
					$counts[ $status ] += $count;
				}
			}
		}

		return $counts;
	}

	/**
	 * Retrieves the stored rows, keyed by the project path and translation set.
	 *
	 * @return array[]
	 */
	private function get_rows() {
		global $wpdb;

		$rows = array();
		foreach ( $wpdb->get_results( "SELECT * FROM {$wpdb->project_translation_status}", ARRAY_A ) as $row ) {
			$path = GP::$project->get( $row['project_id'] )->path;

			$rows[ "$path {$row['locale']}/{$row['locale_slug']}" ] = $row;
		}
		ksort( $rows );

		return $rows;
	}

	/**
	 * Asserts which rows are stored, and that their counts match those of GlotPress.
	 *
	 * @param string[] $expected The project paths and translation sets.
	 * @return array[] The rows.
	 */
	private function assert_rows( $expected ) {
		$rows = $this->get_rows();
		$this->assertSame( $expected, array_keys( $rows ) );

		foreach ( $rows as $key => $row ) {
			list( $path, $locale_set ) = explode( ' ', $key );

			$counts = $this->get_expected_counts( $path, $locale_set );
			$this->assertSame( $counts, array_map( 'intval', array_intersect_key( $row, $counts ) ), $key );
			$this->assertSame( $counts['waiting'] + $counts['fuzzy'] > 0, (bool) $row['has_pending'], $key );
		}

		return $rows;
	}
}
