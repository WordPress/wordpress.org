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
	 * @return array The number of strings by status.
	 */
	public function get_project_translation_counts( $project_id, $locale, $locale_slug ) {
		$locale_set  = $locale . '/' . $locale_slug;
		$project_ids = $this->get_active_project_trees( array( $project_id ) )[ $project_id ] ?? array( $project_id );
		$counts      = $this->get_translation_set_counts( $project_ids, array( $locale_set ) );

		return $this->sum_translation_set_counts( $counts ?? array(), $project_ids, $locale_set );
	}

	/**
	 * Runs a SELECT query, telling a failed query apart from an empty result.
	 *
	 * @param string $query The prepared query.
	 * @return array|null The rows, null if the query failed.
	 */
	private function get_rows( $query ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the callers.
		return false === $wpdb->query( $query ) ? null : (array) $wpdb->last_result;
	}

	/**
	 * Finds the projects whose strings count towards each of the given projects.
	 *
	 * That is the project itself, and its active sub projects at any depth.
	 *
	 * @param int[] $project_ids The project IDs.
	 * @return array|null Lists of project IDs, keyed by the given project IDs. Null if a query failed.
	 */
	private function get_active_project_trees( $project_ids ) {
		global $wpdb;

		$children = array_fill_keys( $project_ids, array() );
		$parents  = $project_ids;

		while ( $parents ) {
			$rows = $this->get_rows(
				"SELECT id, parent_project_id FROM {$wpdb->gp_projects}
				WHERE active = 1 AND parent_project_id IN (" . implode( ',', array_map( 'intval', $parents ) ) . ')'
			);
			if ( null === $rows ) {
				return null;
			}

			$parents = array();
			foreach ( $rows as $row ) {
				$children[ $row->parent_project_id ][] = (int) $row->id;
				if ( ! isset( $children[ $row->id ] ) ) {
					$children[ $row->id ] = array();
					$parents[]            = (int) $row->id;
				}
			}
		}

		$trees = array();
		foreach ( $project_ids as $project_id ) {
			$tree  = array();
			$queue = array( (int) $project_id );
			while ( $queue ) {
				$id          = array_pop( $queue );
				$tree[ $id ] = $id;
				$queue       = array_merge( $queue, array_diff( $children[ $id ], $tree ) );
			}
			$trees[ $project_id ] = array_values( $tree );
		}

		return $trees;
	}

	/**
	 * Counts the active originals of projects.
	 *
	 * @param int[] $project_ids The project IDs.
	 * @return array|null Objects with the total and hidden counts, keyed by project ID. Null if the query failed.
	 */
	private function get_original_counts( $project_ids ) {
		global $wpdb;

		$project_ids = implode( ',', array_map( 'intval', $project_ids ) );
		$rows        = $this->get_rows(
			"SELECT project_id, COUNT(*) AS total, COUNT( CASE WHEN priority = -2 THEN 1 END ) AS hidden
			FROM {$wpdb->gp_originals}
			WHERE status = '+active' AND project_id IN ($project_ids)
			GROUP BY project_id"
		);

		return null === $rows ? null : array_column( $rows, null, 'project_id' );
	}

	/**
	 * Counts the strings of many translation sets at once.
	 *
	 * The counts are those of GP_Translation_Set::update_status_breakdown(), which needs several queries for each set.
	 * As there, hidden strings are only included if the current user can write to the project.
	 *
	 * @param int[]    $project_ids     The project IDs.
	 * @param string[] $locale_sets     The translation sets to count in each project, as `locale/slug`.
	 * @param bool[]   $can_view_hidden Whether the current user can view hidden strings, keyed by project ID.
	 *                                  Filled as needed, pass the same array again to not repeat the lookups.
	 * @return array|null The counts by status, keyed by project ID and `locale/slug`. Null if a query failed.
	 */
	private function get_translation_set_counts( $project_ids, $locale_sets, &$can_view_hidden = array() ) {
		global $wpdb;

		$locales = array();
		foreach ( $locale_sets as $locale_set ) {
			$locales[] = explode( '/', $locale_set )[0];
		}
		$locales = array_values( array_unique( $locales ) );

		$rows = $this->get_rows(
			$wpdb->prepare(
				"SELECT id, project_id, locale, slug FROM {$wpdb->gp_translation_sets}
				WHERE project_id IN (" . implode( ',', array_fill( 0, count( $project_ids ), '%d' ) ) . ')
				AND locale IN (' . implode( ',', array_fill( 0, count( $locales ), '%s' ) ) . ')',
				array_merge( $project_ids, $locales )
			)
		);
		if ( null === $rows ) {
			return null;
		}

		// Not all projects have translation sets.
		$sets        = array();
		$locale_sets = array_flip( $locale_sets );
		foreach ( $rows as $row ) {
			if ( isset( $locale_sets[ $row->locale . '/' . $row->slug ] ) ) {
				$sets[ $row->id ] = $row;
			}
		}
		if ( ! $sets ) {
			return array();
		}

		$conditions = array();
		foreach ( GP::$translation->get_static( 'statuses' ) as $status ) {
			$conditions[ $status ] = "t.status='$status'";
		}
		$conditions['warnings'] = "t.status IN ('current','waiting') AND t.warnings<>''";

		/*
		 * The columns are read by position, without aliases, to keep the table names near the start of the query.
		 * Database drop-ins such as HyperDB only look there for tables that were just written to.
		 *
		 * The join order is fixed, as MySQL can prefer to scan all translations when counting many sets.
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

		$rows = $this->get_rows(
			'SELECT s.id, ' . implode( ', ', $columns ) . "
			FROM {$wpdb->gp_translation_sets} AS s
			STRAIGHT_JOIN {$wpdb->gp_translations} AS t ON t.translation_set_id = s.id
			STRAIGHT_JOIN {$wpdb->gp_originals} AS o ON o.id = t.original_id
			WHERE o.status = '+active' AND s.id IN (" . implode( ',', array_map( 'intval', array_keys( $sets ) ) ) . ')
			GROUP BY s.id'
		);
		if ( null === $rows ) {
			return null;
		}

		$breakdowns = array();
		foreach ( $rows as $row ) {
			$row                               = array_map( 'intval', array_values( get_object_vars( $row ) ) );
			$breakdowns[ array_shift( $row ) ] = array_chunk( $row, 2 );
		}

		$originals = $this->get_original_counts( array_unique( array_column( $sets, 'project_id' ) ) );
		if ( null === $originals ) {
			return null;
		}

		$names           = array_merge( array_keys( $conditions ), array( 'untranslated' ) );
		$no_translations = array_fill( 0, count( $names ), array( 0, 0 ) );
		$counts          = array();
		$cache           = array();

		foreach ( $sets as $set ) {
			$project_id = $set->project_id;
			$all        = array( (int) ( $originals[ $project_id ]->total ?? 0 ), (int) ( $originals[ $project_id ]->hidden ?? 0 ) );
			$breakdown  = array_combine( $names, $breakdowns[ $set->id ] ?? $no_translations );

			// The last pair of columns counts the translated originals.
			foreach ( $all as $i => $count ) {
				$breakdown['untranslated'][ $i ] = max( 0, $count - $breakdown['untranslated'][ $i ] );
			}

			foreach ( $breakdown as $status => list( $total, $hidden ) ) {
				$cache[ $set->id ][] = (object) array(
					'translation_status' => $status,
					'total'              => $total,
					'hidden'             => $hidden,
					'public'             => $total - $hidden,
				);
			}
			$cache[ $set->id ]['_version'] = '3.0';

			// The permission only matters, and is only looked up, if there are hidden strings.
			$breakdown['all'] = $all;
			if ( ! isset( $can_view_hidden[ $project_id ] ) && array_filter( array_column( $breakdown, 1 ) ) ) {
				$can_view_hidden[ $project_id ] = GP::$permission->current_user_can( 'write', 'project', $project_id );
			}

			foreach ( $breakdown as $status => list( $total, $hidden ) ) {
				$counts[ $project_id ][ $set->locale . '/' . $set->slug ][ $status ] = $total - ( empty( $can_view_hidden[ $project_id ] ) ? $hidden : 0 );
			}
		}

		// Refresh the counts GlotPress caches for each translation set, if it still uses the format above.
		if ( '3.0' === GP_CACHE_VERSION ) {
			wp_cache_set_multiple( $cache, 'translation_set_status_breakdown' );
		} else {
			wp_cache_delete_multiple( array_keys( $cache ), 'translation_set_status_breakdown' );
		}

		return $counts;
	}

	/**
	 * Adds up the counts of a translation set over several projects.
	 *
	 * @param array  $counts      The counts from get_translation_set_counts().
	 * @param int[]  $project_ids The project IDs.
	 * @param string $locale_set  The translation set, as `locale/slug`.
	 * @return array The number of strings by status.
	 */
	private function sum_translation_set_counts( $counts, $project_ids, $locale_set ) {
		$sum = array_fill_keys( array( 'all', 'current', 'waiting', 'fuzzy', 'warnings', 'untranslated' ), 0 );

		foreach ( $project_ids as $project_id ) {
			foreach ( $sum as $status => $count ) {
				$sum[ $status ] += $counts[ $project_id ][ $locale_set ][ $status ] ?? 0;
			}
		}

		return $sum;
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

		$query = "INSERT INTO {$wpdb->project_translation_status}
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
			`date_modified` = VALUES(`date_modified`)';

		// Concurrent updates of the same rows can deadlock, in which case the query has to be repeated.
		$attempts = 3;
		do {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Each row in $values is individually escaped using $wpdb->prepare().
			$result = $wpdb->query( $query );
		} while ( false === $result && --$attempts && str_contains( $wpdb->last_error, 'Deadlock' ) );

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
		$families = array();
		foreach ( $this->projects_to_update as $project_id => $data ) {
			$project = GP::$project->get( $project_id );
			if ( ! $project ) {
				continue;
			}

			$family = array( $project_id );
			while ( $project && $project->parent_project_id ) {
				$project = GP::$project->get( $project->parent_project_id );
				if ( $project && $project->parent_project_id ) {
					$family[] = $project->id;
				}
			}

			// Projects below the same top-most project are counted together, as they share sub projects.
			$top_project_id = end( $family );
			foreach ( $family as $family_project_id ) {
				$families[ $top_project_id ][ $family_project_id ] = $data + ( $families[ $top_project_id ][ $family_project_id ] ?? array() );
			}
		}

		$now = current_time( 'mysql', 1 );

		foreach ( $families as $projects ) {
			$trees = $this->get_active_project_trees( array_keys( $projects ) );
			if ( null === $trees ) {
				continue;
			}

			// Write the rows in the order of the unique key, so that concurrent updates lock them in the same order.
			ksort( $projects );
			$project_ids = array_values( array_unique( array_merge( ...array_values( $trees ) ) ) );
			$locale_sets = array_keys( array_merge( ...array_values( $projects ) ) );
			sort( $locale_sets );

			$can_view_hidden = array();

			// Count and store a limited number of strings at a time, to keep the queries short and the counts fresh.
			$batch_size = 1;
			if ( count( $locale_sets ) > 1 ) {
				$strings    = array_sum( array_column( $this->get_original_counts( $project_ids ) ?? array(), 'total' ) );
				$batch_size = (int) min( 100, max( 1, floor( self::STRINGS_PER_QUERY / max( 1, $strings ) ) ) );
			}

			foreach ( array_chunk( $locale_sets, $batch_size ) as $batch ) {
				$set_counts = $this->get_translation_set_counts( $project_ids, $batch, $can_view_hidden );

				// Keep the existing rows if the strings couldn't be counted.
				if ( null === $set_counts ) {
					continue;
				}

				foreach ( $projects as $project_id => $project_locale_sets ) {
					foreach ( $batch as $locale_set ) {
						if ( ! isset( $project_locale_sets[ $locale_set ] ) ) {
							continue;
						}

						list( $locale, $locale_slug ) = explode( '/', $locale_set );
						$counts                       = $this->sum_translation_set_counts( $set_counts, $trees[ $project_id ], $locale_set );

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
		$this->projects_to_update = array();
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

