<?php
namespace WordPressdotorg\Plugin_Directory\Jobs;
use WordPressdotorg\Plugin_Directory\Admin\Tools\Related_Submissions;
use WordPressdotorg\Plugin_Directory\Plugin_Check\Batched_Check;
use WordPressdotorg\Plugin_Directory\Tools;
use const \WP_CLI;

/**
 * Manager to wrap up all the logic for Cron tasks.
 *
 * @package WordPressdotorg\Plugin_Directory\Jobs
 */
class Manager {

	/**
	 * The cron tasks that are triggered by a colon-based hook.
	 *
	 * @see Manager::register_colon_based_hook_handlers()
	 * @static
	 * @var array
	 */
	public static $wildcard_cron_tasks = array(
		'import_plugin'         => array( __NAMESPACE__ . '\Plugin_Import', 'cron_trigger' ),
		'import_plugin_i18n'    => array( __NAMESPACE__ . '\Plugin_i18n_Import', 'cron_trigger' ),
		'import_zip'            => array( __NAMESPACE__ . '\Plugin_ZIP_Import', 'cron_trigger' ),
		'scan_plugin'           => array( __NAMESPACE__ . '\Plugin_Scan', 'cron_trigger' ),
		'create_svn_repo'       => array( __NAMESPACE__ . '\SVN_Repo_Creation', 'cron_trigger' ),
		'release_to_update_api' => array( __NAMESPACE__ . '\API_Update_Updater', 'cron_trigger_release' ),
	);

	/**
	 * Add all the actions for cron tasks and schedules.
	 */
	public function __construct() {
		// Register all the cron task handlers.
		add_action( 'admin_init', array( $this, 'register_cron_tasks' ) );
		add_filter( 'cron_schedules', array( $this, 'register_schedules' ) );

		// The actual cron hooks.
		add_action( 'plugin_directory_meta_sync', array( __NAMESPACE__ . '\Meta_Sync', 'cron_trigger' ) );
		add_action( 'plugin_directory_plugin_support_resolved', array( __NAMESPACE__ . '\Plugin_Support_Resolved', 'cron_trigger' ) );
		add_action( 'plugin_directory_svn_sync', array( __NAMESPACE__ . '\SVN_Watcher', 'cron_trigger' ) );
		add_action( 'plugin_directory_update_api_check', array( __NAMESPACE__ . '\API_Update_Updater', 'cron_trigger' ) );
		add_action( 'plugin_directory_translation_sync', array( __NAMESPACE__ . '\Translation_Sync', 'cron_trigger' ) );
		add_action( 'plugin_directory_zip_cleanup', array( __NAMESPACE__ . '\Zip_Cleanup', 'cron_trigger' ) );
		add_action( 'plugin_directory_daily_post_checks', array( __NAMESPACE__ . '\Daily_Post_Checks', 'cron_trigger' ) );
		add_action( 'plugin_directory_related_submissions', array( Related_Submissions::class, 'cron_trigger' ) );

		// Hook into the plugin import process to queue a scan job, and share PHPCS runs between the scan's Plugin Check checks.
		add_action( 'wporg_plugins_imported', array( __NAMESPACE__ . '\Plugin_Scan', 'wporg_plugins_imported' ), 10, 6 );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			add_filter( 'wp_plugin_check_checks', array( Batched_Check::class, 'wrap_checks' ), 1000 );
		}

		// A cronjob to check cronjobs
		add_action( 'plugin_directory_check_cronjobs', array( $this, 'register_cron_tasks' ) );

		// Register the wildcard cron hook tasks.
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			// This must be run after plugins_loaded, as that's when Cavalcade hooks in.
			add_action( 'init', array( $this, 'register_colon_based_hook_handlers' ) );
		}
	}

	/**
	 * Register any cron schedules needed.
	 */
	public function register_schedules( $schedules ) {
		$schedules['every_30s']   = array(
			'interval' => 30,
			'display'  => 'Every 30 seconds',
		);
		$schedules['every_120s']  = array(
			'interval' => 120,
			'display'  => 'Every 120 seconds',
		);
		$schedules['half_hourly'] = array(
			'interval' => 30 * MINUTE_IN_SECONDS,
			'display'  => 'Half Hourly',
		);

		return $schedules;
	}

	/**
	 * Returns the latest time that the scheduled hook will run.
	 *
	 * @param string $hook The hook to look for.
	 * @param string $when 'last' or 'next' for when the hook runs.
	 * @return bool|int False on failure, The timestamp on success.
	 */
	public static function get_scheduled_time( $hook, $when = 'last' ) {

		// Flush the Cavalcade jobs cache, we need fresh data from the database
		wp_cache_delete( 'jobs', 'cavalcade-jobs' );

		$timestamps = array();

		foreach ( _get_cron_array() as $timestamp => $cron ) {
			foreach ( $cron[ $hook ] ?? [] as $cron_item ) {
				if ( 'waiting' === ( $cron_item['_job']->status ?? '' ) ) {
					$timestamps[] = $timestamp;
					break;
				}
			}
		}

		if ( ! $timestamps ) {
			return false;
		}

		return 'last' === $when ? max( $timestamps ) : min( $timestamps );
	}

	/**
	 * Determines whether any job for a given hook is currently running.
	 *
	 * @param string $hook The hook to check.
	 * @return bool True if a job for this hook is currently running.
	 */
	public static function is_event_running( $hook ) {
		// Flush the Cavalcade jobs cache, we need fresh data from the database.
		wp_cache_delete( 'jobs', 'cavalcade-jobs' );

		foreach ( _get_cron_array() as $cron ) {
			foreach ( $cron[ $hook ] ?? [] as $cron_item ) {
				if ( 'running' === ( $cron_item['_job']->status ?? '' ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Returns the current scheduled events of a hook.
	 *
	 * @param string   $hook           The hook to look for.
	 * @param int|bool $next_timestamp Optional. Returns events for a specific timestamp.
	 * @return array Scheduled events.
	 */
	public static function get_scheduled_events( $hook, $next_timestamp = false ) {

		// Flush the Cavalcade jobs cache, we need fresh data from the database.
		wp_cache_delete( 'jobs', 'cavalcade-jobs' );

		$crons = _get_cron_array();
		if ( empty( $crons ) ) {
			return [];
		}

		$events = [];

		foreach ( $crons as $timestamp => $cron ) {
			if ( isset( $cron[ $hook ] ) ) {
				foreach ( $cron[ $hook ] as $key => $cron_item ) {
					// Cavalcade should present this field, if not, bail.
					if ( empty( $cron_item['_job'] ) ) {
						continue;
					}

					if ( 'waiting' !== $cron_item['_job']->status ) {
						continue;
					}

					if ( ! $next_timestamp || $next_timestamp === $timestamp ) {
						$events[] = [
							'hook'    => $cron_item['_job']->hook,
							'args'    => $cron_item['_job']->args,
							'nextrun' => $timestamp,
						];
					}
				}
			}
		}

		return $events;
	}

	/**
	 * Updates a cavalcade job.
	 *
	 * This requires the usage of Cavalcade, and will fail without it.
	 *
	 * @param string $hook           The hook to update.
	 * @param int    $next_timestamp The time of the schedule to update.
	 * @param array  $data           The data to update.
	 * @return bool True on success, false on error.
	 */
	public static function update_scheduled_event( $hook, $next_timestamp, $data ) {
		// Flush the Cavalcade jobs cache, we need fresh data from the database
		wp_cache_delete( 'jobs', 'cavalcade-jobs' );

		$crons = _get_cron_array();
		foreach ( $crons as $timestamp => $cron ) {
			if ( $next_timestamp !== $timestamp ) {
				continue;
			}

			if ( isset( $cron[ $hook ] ) ) {
				foreach ( $cron[ $hook ] as $key => $event ) {
					// Cavalcade should present this field, if not, bail.
					if ( empty( $event['_job'] ) ) {
						return false;
					}

					if ( 'waiting' !== $event['_job']->status ) {
						return false;
					}

					$event['_job']->args    = $data['args'];
					$event['_job']->nextrun = $data['nextrun'];
					$event['_job']->save();

					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Reschedules a cavalcade job.
	 * This requires the usage of Cavalcade, and will fail without it.
	 *
	 * @param string   $hook          The hook to reschedule.
	 * @param int|bool $new_timestamp The time to reschedule it to.
	 * @param int|bool $old_timestamp The specific job to schedule. Optional, will affect first job otherwise.
	 * @return bool True on success, false on error.
	 */
	public static function reschedule_event( $hook, $new_timestamp = false, $old_timestamp = false ) {
		$new_timestamp = $new_timestamp ?: time();

		// Flush the Cavalcade jobs cache, we need fresh data from the database
		wp_cache_delete( 'jobs', 'cavalcade-jobs' );

		$crons = _get_cron_array();
		foreach ( $crons as $timestamp => $cron ) {
			if ( $old_timestamp && $old_timestamp != $timestamp ) {
				continue;
			}

			if ( isset( $cron[ $hook ] ) ) {
				foreach ( $cron[ $hook ] as $key => $event ) {
					// Cavalcade should present this field, if not, bail.
					if ( empty( $event['_job'] ) ) {
						return false;
					}

					if ( 'waiting' !== $event['_job']->status ) {
						return false;
					}

					$event['_job']->nextrun = $new_timestamp;
					$event['_job']->save();

					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Queue all of our cron tasks.
	 *
	 * The jobs are queued for 1 minutes time to avoid recurring job failures from repeating too soon.
	 *
	 * This method is called on wp-admin pageviews and on a two-minutely cron task.
	 */
	public function register_cron_tasks() {
		if ( ! wp_next_scheduled( 'plugin_directory_meta_sync' ) ) {
			wp_schedule_event( time() + 60, 'half_hourly', 'plugin_directory_meta_sync' );
		}
		if ( ! wp_next_scheduled( 'plugin_directory_plugin_support_resolved' ) ) {
			wp_schedule_event( time() + 60, 'half_hourly', 'plugin_directory_plugin_support_resolved' );
		}
		if ( ! wp_next_scheduled( 'plugin_directory_svn_sync' ) ) {
			wp_schedule_event( time() + 60, 'every_30s', 'plugin_directory_svn_sync' );
		}
		if ( ! wp_next_scheduled( 'plugin_directory_update_api_check' ) ) {
			wp_schedule_event( time() + 60, 'hourly', 'plugin_directory_update_api_check' );
		}
		if ( ! wp_next_scheduled( 'plugin_directory_check_cronjobs' ) ) {
			// This function
			wp_schedule_event( time() + 60, 'every_120s', 'plugin_directory_check_cronjobs' );
		}
		if ( ! wp_next_scheduled ( 'plugin_directory_translation_sync' ) ) {
			wp_schedule_event( time() + 60, 'daily', 'plugin_directory_translation_sync' );
		}
		if ( ! wp_next_scheduled ( 'plugin_directory_zip_cleanup' ) ) {
			wp_schedule_event( time() + 60, 'daily', 'plugin_directory_zip_cleanup' );
		}
		if ( ! wp_next_scheduled ( 'plugin_directory_daily_post_checks' ) ) {
			wp_schedule_event( time() + 60, 'daily', 'plugin_directory_daily_post_checks' );
		}
		if ( ! wp_next_scheduled( 'plugin_directory_related_submissions' ) ) {
			wp_schedule_event( time() + 60, 'half_hourly', 'plugin_directory_related_submissions' );
		}

		// Check to see if `WP_CORE_LATEST_RELEASE` has changed since we last ran.
		if ( defined( 'WP_CORE_LATEST_RELEASE' ) && get_option( 'plugins_last_core_release_seen' ) !== WP_CORE_LATEST_RELEASE ) {
			update_option( 'plugins_last_core_release_seen', WP_CORE_LATEST_RELEASE, false );

			// If the next "Meta Sync" is more than 5 minutes away, perform one ASAP.
			if ( wp_next_scheduled( 'plugin_directory_meta_sync' ) > ( time() + 5 * MINUTE_IN_SECONDS ) ) {
				wp_schedule_single_event( time() + 10, 'plugin_directory_meta_sync' );
			}
		}
	}

	/**
	 * The WordPress Cron implementation isn't great at determining if a job is already enqueued,
	 * as a result, we use a "fake" hook to encode the plugin slug into the job name to allow us to
	 * detect if a cron task for that plugin has already been registered.
	 *
	 * These cron tasks are in the form of 'import_plugin:$slug', this maps them to their expected handlers.
	 */
	public function register_colon_based_hook_handlers() {
		global $wpdb;

		// Add the wildcard cron task above to the specified colon-based hook.
		$add_callback = static function( $hook ) {
			if ( ! str_contains( $hook, ':' ) ) {
				return;
			}

			$partial_hook = explode( ':', $hook )[0];
			$callback     = self::$wildcard_cron_tasks[ $partial_hook ] ?? false;

			if ( ! $callback ) {
				return;
			}

			if ( ! has_action( $hook, $callback ) ) {
				add_action( $hook, $callback, 10, PHP_INT_MAX );
			}
		};

		// Flush the Cavalcade jobs cache, we need fresh data from the database
		wp_cache_delete( 'jobs', 'cavalcade-jobs' );

		foreach ( _get_cron_array() as $timestamp => $handlers ) {
			if ( ! is_numeric( $timestamp ) ) {
				continue;
			}

			foreach ( $handlers as $hook => $jobs ) {
				$add_callback( $hook );
			}
		}

		/*
		 * When jobs are run manually or after-the-fact, we need to find the current job first.
		 *
		 * The `CAVALCADE_JOB_ID` constant exists inside Cavalcade, which WordPress.org uses for cron,
		 * but the constant is only set just before the cron task fires, and is not available at the
		 * time that this code executes.
		 *
		 * We can get the job hook via the job id, either through `$job_id` global that our loader sets,
		 * or through the WP CLI arguments.
		 */
		if (
			class_exists( '\HM\Cavalcade\Plugin\Job' ) &&
			( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) )
		) {
			// The WordPress.org cavalcade loader sets the $job_id variable, check there first.
			$job_id = $GLOBALS['job_id'] ?? false;

			// Try to get it from the CLI args. `wp cavalcade run 12345`
			if ( ! $job_id && in_array( 'run', $GLOBALS['argv'] ) ) {
				$job_id = $GLOBALS['argv'][ array_search( 'run', $GLOBALS['argv'] ) + 1 ] ?? false;
			}

			if ( $job_id && is_numeric( $job_id ) ) {
				$job = \HM\Cavalcade\Plugin\Job::get( $job_id );

				// This shouldn't occur, but if it does and we're using HyperDB, retry against a master DB server.
				if (
					! $job &&
					isset( $wpdb->srtm ) &&
					is_callable( [ $wpdb, 'send_reads_to_masters' ] )
				) {
					$srtm = $wpdb->srtm;
					$wpdb->send_reads_to_masters();
					$job = \HM\Cavalcade\Plugin\Job::get( $job_id );
					$wpdb->srtm = $srtm;
				}

				// If we're running a job, add the callback for the job if it hasn't already been done.
				if ( $job ) {
					$add_callback( $job->hook );
				}
			}
		}
	}

	/**
	 * Clear caches for memory management.
	 *
	 * @static
	 * @see Tools::clear_memory_heavy_variables();
	 */
	public static function clear_memory_heavy_variables() {
		Tools::clear_memory_heavy_variables();
	}

	/**
	 * Fetch all the cron jobs for a plugin.
	 *
	 * @static
	 *
	 * @param \WP_Post $plugin    The plugin post object.
	 * @param array    $args      Additional arguments to filter the jobs. See \HM\Cavalcade\Plugin\Job::get_jobs_by_query() for more details.
	 * @param bool     $with_logs Whether to fetch logs for the jobs.
	 * @return array
	 */
	public static function get_plugin_cron_jobs( \WP_Post $plugin, $args = [], $with_logs = false ) {
		global $wpdb;

		if ( ! class_exists( '\HM\Cavalcade\Plugin\Job' ) ) {
			return [];
		}

		$args['statuses'] ??= [ 'waiting', 'running', 'completed', 'failed', 'cancelled' ];
		$args['limit']    ??= 20;
		$args['args']     ??= null; // All jobs, regardless of args.

		$jobs = [];
		foreach ( self::$wildcard_cron_tasks as $job_prefix => $callback ) {
			$args['hook'] = $job_prefix . ':' . $plugin->post_name;
			$jobs = array_merge(
				$jobs,
				\HM\Cavalcade\Plugin\Job::get_jobs_by_query( $args )
			);
		}

		// Convert to stdClass to avoid dynamic property deprecation on Job objects.
		$jobs = array_map( static fn( $job ) => (object) (array) $job, $jobs );

		// Fetch logs for the tasks.
		if ( $with_logs ) {
			$log_table = str_replace( 'jobs', 'logs', \HM\Cavalcade\Plugin\Job::get_table() );
			foreach ( $jobs as $job ) {
				$job->logs = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT status, timestamp, content FROM %i WHERE job = %d ORDER BY id DESC LIMIT 20",
						$log_table,
						$job->id
					)
				);
				// Decode the JSON content.
				array_walk( $job->logs, static function( &$log ) {
					$log->content = json_decode( $log->content, true ) ?: $log->content;
				} );
			}
		}

		// Sort jobs based on last run.
		usort( $jobs, static function( $a, $b ) {
			$a_last = max( $a->start, ! empty( $a->logs ) ? max( array_map( 'strtotime', wp_list_pluck( $a->logs, 'timestamp' ) ) ) : 0 );
			$b_last = max( $b->start, ! empty( $b->logs ) ? max( array_map( 'strtotime', wp_list_pluck( $b->logs, 'timestamp' ) ) ) : 0 );

			return $a_last <=> $b_last;
		} );

		return $jobs;
	}
}

