<?php

/**
 * This plugin stores the Translation Count Status into a DB table for querying purposes.
 *
 * The data is pulled from GP_Translation_Set stat functions and updated in the DB whenever
 * a new translation is submitted, or new originals are imported.
 * The datbase update is delayed until shutdown to bulk-update the database during imports.
 *
 * NOTE: The counts includes all sub-projects in the count, as that's more useful for querying (top-level projects excluded)
 * for example, wp-plugins/akismet will include wp-plugins/akismet/stable and wp-plugins/akismet/stable-readme
 * wp-plugins and wp-themes are special top-level projects which are included here, where their string counts are updated
 * on a twice-daily cron task.
 *
 * @author dd32
 */
class WPorg_GP_Project_Stats {

	/**
	 * The number of originals, times the number of locales, to count with a single query.
	 */
	const STRINGS_PER_QUERY = 50000;

	public $projects_to_update = array();

	function __construct() {
		global $wpdb, $gp_table_prefix;

		add_action( 'gp_translation_created', array( $this, 'translation_edited' ) );
		add_action( 'gp_translation_saved', array( $this, 'translation_edited' ) );
		add_action( 'gp_translation_deleted', array( $this, 'translation_edited' ) );
		add_action( 'gp_originals_imported', array( $this, 'originals_imported' ), 10, 5 );

		// DB Writes are delayed until shutdown to bulk-update the stats during imports
		add_action( 'shutdown', array( $this, 'shutdown' ) );

		// Cron task to cache the wp-themes/wp-plugins string counts.
		if ( ! wp_next_scheduled ( 'wporg_gp_stats_cache_waiting_strings' ) ) {
			wp_schedule_event( time(), 'twicedaily', 'wporg_gp_stats_cache_waiting_strings' );
		}
		add_action( 'wporg_gp_stats_cache_waiting_strings', [ $this, 'cache_wp_themes_wp_plugins_strings' ] );

		$wpdb->project_translation_status = $gp_table_prefix . 'project_translation_status';
	}

	function translation_edited( $translation ) {
		$set = GP::$translation_set->get( $translation->translation_set_id );
		$this->projects_to_update[ $set->project_id ][ $set->locale . '/' . $set->slug ] = true;
	}

	function originals_imported( $project_id, $originals_added, $originals_existing, $originals_obsoleted, $originals_fuzzied ) {
		if ( $originals_added || $originals_existing || $originals_obsoleted || $originals_fuzzied ) {
			$this->projects_to_update[ $project_id ] = true;
		}
	}

	/**
	 * Count up all the strings of a project, including its active sub projects.
	 *
	 * @param int    $project_id  The project ID.
	 * @param string $locale      The locale.
	 * @param string $locale_slug The translation set slug.
	 * @return int[] The number of strings by status.
	 */
	public function get_project_translation_counts( $project_id, $locale, $locale_slug ) {
		$project_ids = $this->get_active_project_ids( GP::$project->get( $project_id ) );
		$sets        = $this->get_translation_sets( $project_ids, array( "$locale/$locale_slug" ) );

		return $this->sum_translation_set_counts( $sets[ "$locale/$locale_slug" ] ?? array() );
	}

	/**
	 * Adds up the counts of translation sets.
	 *
	 * @param GP_Translation_Set[] $sets The translation sets.
	 * @return int[] The number of strings by status.
	 */
	private function sum_translation_set_counts( $sets ) {
		$counts = array_fill_keys( array( 'all', 'current', 'waiting', 'fuzzy', 'warnings', 'untranslated' ), 0 );

		foreach ( $sets as $set ) {
			$counts['all']          += $set->all_count();
			$counts['current']      += $set->current_count();
			$counts['waiting']      += $set->waiting_count();
			$counts['fuzzy']        += $set->fuzzy_count();
			$counts['warnings']     += $set->warnings_count();
			$counts['untranslated'] += $set->untranslated_count();
		}

		return $counts;
	}

	/**
	 * Retrieves the IDs of a project and its active sub projects, at any depth.
	 *
	 * @param GP_Project $project The project.
	 * @return int[] The project IDs.
	 */
	private function get_active_project_ids( $project ) {
		$project_ids = array( (int) $project->id );

		foreach ( $project->sub_projects() as $sub_project ) {
			if ( $sub_project->active ) {
				$project_ids = array_merge( $project_ids, $this->get_active_project_ids( $sub_project ) );
			}
		}

		return $project_ids;
	}

	/**
	 * Retrieves the translation sets of projects, with fresh counts.
	 *
	 * @param int[]    $project_ids The project IDs.
	 * @param string[] $locale_sets The translation sets to retrieve for each project, as `locale/slug`.
	 * @return array[] GP_Translation_Set objects, keyed by `locale/slug` and project ID. Not all projects have all of them.
	 */
	private function get_translation_sets( $project_ids, $locale_sets ) {
		global $wpdb;

		$locales = array();
		foreach ( $locale_sets as $locale_set ) {
			$locales[] = strtok( $locale_set, '/' );
		}

		$sets = GP::$translation_set->many(
			"SELECT * FROM {$wpdb->gp_translation_sets}
			WHERE project_id IN (" . implode( ',', array_fill( 0, count( $project_ids ), '%d' ) ) . ')
			AND locale IN (' . implode( ',', array_fill( 0, count( $locales ), '%s' ) ) . ')',
			...$project_ids,
			...$locales
		);

		$sets_by_locale = array_fill_keys( $locale_sets, array() );
		$sets_by_id     = array();
		foreach ( $sets as $set ) {
			$locale_set = $set->locale . '/' . $set->slug;
			if ( isset( $sets_by_locale[ $locale_set ] ) ) {
				$sets_by_locale[ $locale_set ][ $set->project_id ] = $set;
				$sets_by_id[ $set->id ]                            = $set;
			}
		}

		if ( $sets_by_id ) {
			$this->refresh_translation_set_counts( $sets_by_id );
		}

		return $sets_by_locale;
	}

	/**
	 * Refreshes the counts GlotPress caches for translation sets.
	 *
	 * GP_Translation_Set::update_status_breakdown() needs several queries for each translation set. This stores the same
	 * counts for all of them with two queries. If that isn't possible, GlotPress counts the strings once they are needed.
	 *
	 * @param GP_Translation_Set[] $sets The translation sets, keyed by ID.
	 */
	private function refresh_translation_set_counts( $sets ) {
		global $wpdb;

		foreach ( $sets as $set ) {
			wp_cache_delete( $set->id, 'translation_set_status_breakdown' );
		}

		// The format of the cached counts is only known for this version.
		if ( '3.0' !== GP_CACHE_VERSION ) {
			return;
		}

		$conditions = array();
		foreach ( GP::$translation->get_static( 'statuses' ) as $status ) {
			$conditions[ $status ] = "t.status='$status'";
		}
		$conditions['warnings'] = "t.status IN ('current','waiting') AND t.warnings<>''";

		/*
		 * The columns are read by position, without aliases, to keep the table names near the start of the query.
		 * Database drop-ins such as HyperDB only look there for tables that were just written to.
		 */
		$columns = array();
		foreach ( $conditions as $condition ) {
			$columns[] = "SUM($condition)";
			$columns[] = "SUM($condition AND o.priority=-2)";
		}

		// An original can have several translations, but is only translated once.
		$translated = "t.status NOT IN ('rejected','old') AND o.project_id=s.project_id";
		$columns[]  = "COUNT(DISTINCT IF($translated, o.id, NULL))";
		$columns[]  = "COUNT(DISTINCT IF($translated AND o.priority=-2, o.id, NULL))";

		$columns     = implode( ', ', $columns );
		$set_ids     = implode( ',', array_map( 'intval', array_keys( $sets ) ) );
		$project_ids = implode( ',', array_unique( array_map( 'intval', array_column( $sets, 'project_id' ) ) ) );

		// The join order is fixed, as MySQL can prefer to scan all translations when counting many sets.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The IDs are integers, the columns are static.
		$rows = $wpdb->get_results(
			"SELECT s.id, $columns
			FROM {$wpdb->gp_translation_sets} AS s
			STRAIGHT_JOIN {$wpdb->gp_translations} AS t ON t.translation_set_id = s.id
			STRAIGHT_JOIN {$wpdb->gp_originals} AS o ON o.id = t.original_id
			WHERE o.status = '+active' AND s.id IN ($set_ids)
			GROUP BY s.id",
			ARRAY_N
		);
		if ( $wpdb->last_error ) {
			return;
		}

		$originals = $wpdb->get_results(
			"SELECT project_id, COUNT(*), COUNT( CASE WHEN priority = -2 THEN 1 END )
			FROM {$wpdb->gp_originals}
			WHERE status = '+active' AND project_id IN ($project_ids)
			GROUP BY project_id",
			ARRAY_N
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $originals ) {
			return;
		}

		$rows      = array_column( $rows, null, 0 );
		$originals = array_column( $originals, null, 0 );
		$statuses  = array_merge( array_keys( $conditions ), array( 'untranslated' ) );

		foreach ( $sets as $set ) {
			$row = $rows[ $set->id ] ?? array_fill( 0, 2 * count( $statuses ) + 1, 0 );
			$all = $originals[ $set->project_id ] ?? array( 0, 0, 0 );

			// The last two columns are the translated originals.
			$hidden = (int) array_pop( $row );
			$total  = (int) array_pop( $row );
			array_push( $row, max( 0, $all[1] - $total ), max( 0, $all[2] - $hidden ) );

			$counts = array( '_version' => GP_CACHE_VERSION );
			foreach ( $statuses as $i => $status ) {
				$total    = (int) $row[ 2 * $i + 1 ];
				$hidden   = (int) $row[ 2 * $i + 2 ];
				$counts[] = (object) array(
					'translation_status' => $status,
					'total'              => $total,
					'hidden'             => $hidden,
					'public'             => $total - $hidden,
				);
			}

			wp_cache_set( $set->id, $counts, 'translation_set_status_breakdown' );
		}
	}

	/**
	 * Commits buffered project translation statistics to the database.
	 *
	 * Performs a bulk insert or update query for the provided rows and empties
	 * the buffer array afterwards.
	 *
	 * @global wpdb $wpdb WordPress database abstraction object.
	 *
	 * @param array $values Reference to the array of prepared SQL value strings. Will be emptied.
	 */
	private function commit_project_stats_values( array &$values ) {
		if ( empty( $values ) ) {
			return;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Each row in $values is individually escaped using $wpdb->prepare().
		$result = $wpdb->query(
			"INSERT INTO {$wpdb->project_translation_status}
				( `project_id`, `locale`, `locale_slug`,
				  `all`, `current`, `waiting`, `fuzzy`, `warnings`, `untranslated`, `has_pending`,
				  `date_added`, `date_modified` )
			 VALUES " . implode( ', ', $values ) . '
			 ON DUPLICATE KEY UPDATE
				`all`           = VALUES(`all`),
				`current`       = VALUES(`current`),
				`waiting`       = VALUES(`waiting`),
				`fuzzy`         = VALUES(`fuzzy`),
				`warnings`      = VALUES(`warnings`),
				`untranslated`  = VALUES(`untranslated`),
				`has_pending`   = VALUES(`has_pending`),
				`date_modified` = VALUES(`date_modified`)'
		);

		// Concurrent updates of the same rows can deadlock, in which case the query has to be repeated.
		if ( false === $result && str_contains( $wpdb->last_error, 'Deadlock' ) ) {
			$wpdb->query( $wpdb->last_query );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		$values = array();
	}

	/**
	 * Cron task to cache the string counts for the wp-themes and wp-plugins parent categories.
	 *
	 * These don't have any translation sets, but we need to be able to query the waiting strings for them.
	 */
	public function cache_wp_themes_wp_plugins_strings() {
		global $wpdb;

		$cached_projects = [
			GP::$project->by_path( 'wp-plugins' ),
			GP::$project->by_path( 'wp-themes' ),
		];

		// Store the counts for these parent projects as the sum of their children.
		$sql = "INSERT INTO {$wpdb->project_translation_status} ( `project_id`, `locale`, `locale_slug`, `all`, `current`, `waiting`, `fuzzy`, `warnings`, `untranslated`, `has_pending`, `date_added`, `date_modified`)
		SELECT
			p.parent_project_id as project_id,
			locale, locale_slug,
			SUM( stats.all ) as `all`, SUM( stats.current ) as `current`, SUM( stats.waiting ) as `waiting`,
			SUM( stats.fuzzy ) as `fuzzy`, SUM( stats.warnings ) as `warnings`, SUM( stats.untranslated ) as `untranslated`,
			( SUM( stats.waiting ) > 0 OR SUM( stats.fuzzy ) > 0 ) as `has_pending`,
			UTC_TIMESTAMP() as `date_added`, UTC_TIMESTAMP() as `date_modified`
		FROM {$wpdb->project_translation_status} stats
			LEFT JOIN {$wpdb->gp_projects} p ON stats.project_id = p.id
		WHERE
			p.parent_project_id = %d
			AND p.active = 1
		GROUP BY locale, locale_slug
		ON DUPLICATE KEY UPDATE
			`all` = VALUES(`all`), `current` = VALUES(`current`),
			`waiting` = VALUES(`waiting`), `fuzzy` = VALUES(`fuzzy`),
			`warnings` = VALUES(`warnings`), `untranslated` = VALUES(`untranslated`),
			`has_pending` = VALUES(`has_pending`),
			`date_modified` = VALUES(`date_modified`);
		";

		foreach ( $cached_projects as $project ) {
			$wpdb->query( $wpdb->prepare( $sql, $project->id ) );
		}

	}

	function shutdown() {
		global $wpdb;
		$values = array();

		// If a project is `true` then we need to fetch all translation sets for it.
		foreach ( $this->projects_to_update as $project_id => $set_data ) {
			if ( true === $set_data ) {
				$this->projects_to_update[ $project_id ] = array();
				foreach ( GP::$translation_set->by_project_id( $project_id ) as $set ) {
					$this->projects_to_update[ $project_id ][ $set->locale . '/' . $set->slug ] = true;
				}
			}

		}

		// Update all parent projects as well.
		// This does NOT update a root parent (ie. ! $parent_project_id) as we use those as grouping categories.
		$projects = $this->projects_to_update;
		foreach ( $projects as $project_id => $data ) {
			// Do all parents
			$project = GP::$project->get( $project_id );
			while ( $project ) {
				$project = GP::$project->get( $project->parent_project_id );
				if ( $project->parent_project_id ) {
					$projects[ $project->id ] = $data + ( $projects[ $project->id ] ?? array() );
				} else {
					break;
				}
			}
		}
		$this->projects_to_update = array();
		if ( ! $projects ) {
			return;
		}

		$now = current_time( 'mysql', 1 );

		// Write the rows in the order of the unique key, so that concurrent updates lock them in the same order.
		ksort( $projects );
		$locale_sets = array_keys( array_merge( ...array_values( $projects ) ) );
		sort( $locale_sets );

		$project_ids = array();
		foreach ( $projects as $project_id => $data ) {
			$project_ids[ $project_id ] = $this->get_active_project_ids( GP::$project->get( $project_id ) );
		}
		$all_ids = array_values( array_unique( array_merge( ...array_values( $project_ids ) ) ) );

		// Count and store a limited number of strings at a time, to keep the queries short and the counts fresh.
		$strings    = array_sum( array_map( array( GP::$original, 'count_by_project_id' ), $all_ids ) );
		$batch_size = (int) min( 100, max( 1, floor( self::STRINGS_PER_QUERY / max( 1, $strings ) ) ) );

		foreach ( array_chunk( $locale_sets, $batch_size ) as $batch ) {
			$sets = $this->get_translation_sets( $all_ids, $batch );

			foreach ( $projects as $project_id => $data ) {
				foreach ( array_intersect( $batch, array_keys( $data ) ) as $locale_set ) {
					list( $locale, $locale_slug ) = explode( '/', $locale_set );

					$project_sets = array_intersect_key( $sets[ $locale_set ], array_flip( $project_ids[ $project_id ] ) );
					$counts       = $this->sum_translation_set_counts( $project_sets );

					$values[] = $wpdb->prepare(
						'(%d, %s, %s, %d, %d, %d, %d, %d, %d, %d, %s, %s)',
						$project_id,
						$locale,
						$locale_slug,
						$counts['all'],
						$counts['current'],
						$counts['waiting'],
						$counts['fuzzy'],
						$counts['warnings'],
						$counts['untranslated'],
						( $counts['waiting'] > 0 || $counts['fuzzy'] > 0 ) ? 1 : 0,
						$now,
						$now
					);

					// If we're processing a large batch, add them as we go to avoid query lengths & memory limits.
					if ( count( $values ) > 50 ) {
						$this->commit_project_stats_values( $values );
					}
				}
			}

			$this->commit_project_stats_values( $values );
		}
	}
}

/*
Table:

CREATE TABLE `gp_project_translation_status` (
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
  UNIQUE KEY `project_locale` (`project_id`,`locale`,`locale_slug`),
  KEY `locale` (`locale`,`locale_slug`,`has_pending`),
  KEY `date_added` (`date_added`),
  KEY `date_modified` (`date_modified`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;

*/

