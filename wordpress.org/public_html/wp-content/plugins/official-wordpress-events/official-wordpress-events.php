<?php

/*
Plugin Name: Official WordPress Events
Description: Retrieves data on official WordPress events
Version:     0.1
Author:      WordPress.org Meta Team
*/

use WordPressdotOrg\MU_Plugins\Utilities\{ API_Client, Meetup_Client };

class Official_WordPress_Events {
	const EVENTS_TABLE          = 'wporg_events';
	const WORDCAMP_API_BASE_URL = 'https://central.wordcamp.org/wp-json/';
	const MEETUP_API_BASE_URL   = 'https://api.meetup.com/';
	const MEETUP_MEMBER_ID      = 72560962;
	const CACHEBUSTER           = 3;

	/*
	 * Events organized on WordPress Groups, the GatherPress-based group sites under events.wordpress.org/group/.
	 * See `mu-plugins/groups/events-feed.php` in the WordCamp.org repository for what the feed contains.
	 */
	const GATHERPRESS_FEED_URL   = 'https://events.wordpress.org/group/?rest_route=/wporg-groups/v1/events';
	const GATHERPRESS_URL_PREFIX = 'https://events.wordpress.org/group/';

	// `wporg_events` is unique on the first 255 characters of `url`, so a longer URL could overwrite another event's row.
	const GATHERPRESS_URL_MAX_LENGTH = 255;

	// A runaway-loop guard. Each page holds a fixed number of group sites, so this allows for thousands of groups.
	const GATHERPRESS_MAX_PAGES = 500;

	/*
	 * How close a Meetup.com event must be to a GatherPress event to be its copy, posted in both places while a
	 * group moves off Meetup.com; see `find_gatherpress_original()`. The distance is generous because a Meetup.com
	 * event without a venue carries its group's coordinates, which are usually the city center.
	 */
	const DUPLICATE_MAX_MINUTES = 30;
	const DUPLICATE_MAX_KM      = 25;

	// Shortest normalized title that may match by containment rather than equality.
	const DUPLICATE_MIN_TITLE_LENGTH = 10;

	public $log = [];

	/**
	 * The result of the last full read of the GatherPress feed, or null when it hasn't been read during this run.
	 *
	 * @var array|null {
	 *     @type bool     $complete   Whether every page, and every group site on it, was read successfully.
	 *     @type string[] $source_ids The source IDs of the events this run stores. An event the feed lists but this
	 *                                can't store, e.g. because it lost its venue, is left out, so its old row is
	 *                                marked deleted rather than left up with stale details.
	 * }
	 */
	protected $gatherpress_feed = null;

	/**
	 * What the Meetup.com import recorded for each GatherPress event in this run, keyed by source ID.
	 *
	 * @var array[] {
	 *     @type string $meetup_id      The Meetup.com event it was imported from, or empty.
	 *     @type string $meetup_urlname The Meetup.com group its group site was imported from, or empty.
	 * }
	 */
	protected $gatherpress_links = array();

	/*
	 * @todo
	 *
	 * Database
	 * ==============
	 * Can/should probably remove calls to geocode API in favor of using meetup v2/group or some other endpoint that returns detailed location breakdown
	 * Look at meetup-stats.php and see if any differences are relevant, or if there's anything else that'd be helpful in general
	 * Check non-latin characters, accents etc to make sure stored properly in db
	 * Store wordcamp dates in UTC, and also store timezone? Would need to start collecting timezone for wordcamps and then back-fill old records
	 *
	 *
	 * Shortcode
	 * ==============
	 * Ability to feature a camp in a hero area
	 * Add a "load more" button that retrieves more events via AJAX and updates the DOM. Have each click load the next month of events?
	 */


	/**
	 * Constructor
	 */
	public function __construct() {
		add_action( 'wp_enqueue_scripts',               array( $this, 'enqueue_scripts'       ) );
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_action( 'init', array( $this, 'schedule_cron_jobs' ) );
		}
		add_action( 'owpe_prime_events_cache',          array( $this, 'prime_events_cache'    ) );
		add_action( 'owpe_mark_deleted_meetups',        array( $this, 'mark_deleted_meetups'  ) );
		add_action( 'owpe_mark_postponed_wordcamps',    array( $this, 'mark_postponed_wordcamps' ) );
		add_action( 'api_client_handle_error_response', array( $this, 'handle_error_response' ), 10, 3 );

		add_shortcode( 'official_wordpress_events', array( $this, 'render_events'      ) );
	}

	/**
	 * Schedule cron jobs.
	 *
	 * This runs on `init` (once Cavalcade is loaded), restricted to admin, cron, and WP-CLI requests
	 * to avoid checking scheduled events on every frontend request.
	 *
	 * @see https://dotorg.trac.wordpress.org/changeset/15351/
	 */
	public function schedule_cron_jobs() {
		if ( ! wp_next_scheduled( 'owpe_prime_events_cache' ) ) {
			wp_schedule_event( time(), 'hourly', 'owpe_prime_events_cache' );
		}

		if ( ! wp_next_scheduled( 'owpe_mark_postponed_wordcamps' ) ) {
			wp_schedule_event( time(), 'hourly', 'owpe_mark_postponed_wordcamps' );
		}

		if ( ! wp_next_scheduled( 'owpe_mark_deleted_meetups' ) ) {
			wp_schedule_event( time(), 'hourly', 'owpe_mark_deleted_meetups' );
		}
	}

	/**
	 * Get an instance of the generic API Client, loading files first as necessary.
	 *
	 * @return API_Client
	 */
	protected function get_api_client() {
		require_once WPMU_PLUGIN_DIR . '/pub-sync/utilities/class-api-client.php';

		return new API_Client();
	}

	/**
	 * Get an instance of the Meetup Client, loading files first as necessary.
	 *
	 * @return Meetup_Client
	 */
	protected function get_meetup_client() {
		require_once WPMU_PLUGIN_DIR . '/pub-sync/utilities/class-api-client.php';
		require_once WPMU_PLUGIN_DIR . '/pub-sync/utilities/class-meetup-client.php';
		require_once WPMU_PLUGIN_DIR . '/pub-sync/utilities/class-meetup-oauth2-client.php';

		return new Meetup_Client();
	}

	/**
	 * Prime the cache of WordPress events
	 *
	 * WARNING: The database table is used by api.wordpress.org/events/1.0 (and possibly by future versions), so
	 * be careful to maintain consistency when making any changes to this.
	 */
	public function prime_events_cache() {
		global $wpdb;

		$this->log( 'started call #' . did_action( 'owpe_prime_events_cache' ) );

		if ( did_action( 'owpe_prime_events_cache' ) > 1 ) {
			$this->log( 'Successive call detected, returning early' );
			return;
		}

		$events = $this->fetch_upcoming_events();

		$this->log( sprintf( 'looping through %d events', count( $events ) ) );

		foreach ( $events as $event ) {
			$row_values = array(
				'type'            => $event->type,
				'source_id'       => $event->source_id,
				'status'          => $event->status,
				'title'           => $event->title,
				'url'             => $event->url,
				'description'     => $event->description,
				'attendees'       => $event->num_attendees,
				'meetup'          => $event->meetup_name,
				'meetup_url'      => $event->meetup_url,
				'date_utc'        => gmdate( 'Y-m-d H:i:s', $event->start_timestamp ),
				'end_date'        => gmdate( 'Y-m-d H:i:s', $event->end_timestamp ),
				'date_utc_offset' => $event->utc_offset,
				'location'        => $event->location,
				'country'         => $event->country_code,
				'latitude'        => $event->latitude,
				'longitude'       => $event->longitude,
				'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			);

			// Latitude and longitude are required by the database, so skip events that don't have one.
			if ( ! $this->has_coordinates( $event ) ) {
				continue;
			}

			$keys_not_to_update = array(
				'created_at',
			);

			$this->insert_on_duplicate_key_update(
				self::EVENTS_TABLE,
				$row_values,
				array_diff( array_keys( $row_values ), $keys_not_to_update )
			);
		}

		$this->mark_deleted_gatherpress_events();

		$this->log( "finished job\n\n" );
	}

	/**
	 * INSERT INTO ... ON DUPLICATE KEY UPDATE ... helper
	 *
	 * @param string $table       The table to insert into.
	 * @param array  $data        Associative array of field => value pairs to insert.
	 * @param array  $update_keys Array of field names to update on duplicate key.
	 */
	protected function insert_on_duplicate_key_update( string $table, array $data, array $update_keys ) {
		global $wpdb;

		$field_placeholders = [];
		$value_placeholders = [];
		$duplicate_sets     = [];
		$field_args         = [];
		$values_args        = [];
		$duplicate_args     = [];
		foreach ( $data as $field => $value ) {
			$field_placeholders[] = '%i';
			$value_placeholders[] = '%s';

			$field_args[]  = $field;
			$values_args[] = $value;

			if ( $update_keys && in_array( $field, $update_keys, true ) ) {
				$duplicate_sets[] = '%i = VALUES(%i)';
				$duplicate_args[] = $field;
				$duplicate_args[] = $field;
			}
		}

		$field_placeholders = implode( ', ', $field_placeholders );
		$value_placeholders = implode( ', ', $value_placeholders );
		$duplicate_sets     = implode( ', ', $duplicate_sets );

		return $wpdb->query( $wpdb->prepare(
			"INSERT INTO %i ( {$field_placeholders} ) VALUES ( {$value_placeholders} ) ON DUPLICATE KEY UPDATE {$duplicate_sets}",
			$table,
			...$field_args,
			...$values_args,
			...$duplicate_args
		) );
	}

	/**
	 * Enqueue scripts and styles
	 */
	public function enqueue_scripts() {
		global $post;

		wp_register_style(
			'official-wordpress-events',
			plugins_url( 'official-wordpress-events.css', __FILE__ ),
			array(),
			self::CACHEBUSTER
		);

		if ( is_a( $post, 'WP_Post' ) && has_shortcode( $post->post_content, 'official_wordpress_events' ) ) {
			wp_enqueue_style( 'official-wordpress-events' );
		}
	}

	/**
	 * Gather the events data and render the events template with it
	 */
	public function render_events() {
		$output = '';
		$events = $this->group_events_by_date( $this->get_cached_events() );

		if ( $events ) {
			ob_start();
			require_once( __DIR__ . '/template-events.php' );
			$output = ob_get_clean();
		}

		return $output;
	}

	/**
	 * Get cached events from the local database
	 *
	 * @return array
	 */
	protected function get_cached_events() {
		global $wpdb;

		$cached_events = array();

		// Include yesterday's events because server timezone may be ahead of user's timezone
		$raw_events = $wpdb->get_results( "
			SELECT *
			FROM `". self::EVENTS_TABLE ."`
			WHERE
				date_utc >= SUBDATE( CURRENT_DATE(), 1 ) AND
				status    = 'scheduled'
			ORDER BY date_utc ASC
			LIMIT 300"
		);

		foreach ( $raw_events as $event ) {
			$cached_events[] = new Official_WordPress_Event( array(
				'id'              => $event->id,
				'type'            => $event->type,
				'source_id'       => $event->source_id,
				'title'           => $event->title,
				'url'             => $event->url,
				'description'     => $event->description,
				'num_attendees'   => $event->attendees,
				'meetup_name'     => $event->meetup,
				'meetup_url'      => $event->meetup_url,
				'start_timestamp' => strtotime( $event->date_utc ),
				'end_timestamp'   => strtotime( $event->end_date ),
				'location'        => $event->location,
				'country_code'    => $event->country,
				'latitude'        => $event->latitude,
				'longitude'       => $event->longitude,
			) );
		}

		return $cached_events;
	}

	/**
	 * Fetch all upcoming official events from various external APIs
	 *
	 * @return array
	 */
	protected function fetch_upcoming_events() {
		$wordcamp_events    = $this->get_wordcamp_events();
		$meetup_events      = $this->get_meetup_events();
		$gatherpress_events = $this->get_gatherpress_events();

		$meetup_events = $this->hide_duplicate_meetups( $meetup_events, $gatherpress_events );

		$events = array_merge( $wordcamp_events, $meetup_events, $gatherpress_events );

		return $events;
	}

	/**
	 * Group a list of events by the date
	 *
	 * @param array $events
	 *
	 * @return array
	 */
	protected function group_events_by_date( $events ) {
		$grouped_events = array();

		foreach ( $events as $event ) {
			$grouped_events[ date( 'Y-m-d', (int) $event->start_timestamp ) ][] = $event;
		}

		// todo if event spans multiple days then it should appear on all dates

		return $grouped_events;
	}

	/**
	 * Retrieve events fromm the WordCamp.org API
	 *
	 * @return array
	 */
	protected function get_wordcamp_events() {
		$api_client = $this->get_api_client();

		// Note: With the number of WordCamps per year growing fast, we may need to batch requests in the near future, like we do for meetups.
		$request_url = add_query_arg( array(
			'status'   => array( 'wcpt-scheduled', 'wcpt-cancelled' ),
			'per_page' => 100,
			'orderby'  => 'modified',
		), self::WORDCAMP_API_BASE_URL . 'wp/v2/wordcamps' );

		$response = $api_client->tenacious_remote_get( $request_url );

		$api_client->handle_error_response( $response, $request_url );

		$events = $this->parse_wordcamp_events( $response );

		$this->log( sprintf( 'returning %d WordCamp events', count( $events ) ) );

		return $events;
	}

	/**
	 * Parse an event response from the WordCamp.org API.
	 *
	 * @param array $response
	 *
	 * @return array
	 */
	protected function parse_wordcamp_events( $response ) {
		$events    = array();
		$wordcamps = json_decode( wp_remote_retrieve_body( $response ) );

		if ( $wordcamps ) {
			foreach ( $wordcamps as $wordcamp ) {
				$event = array(
					'source_id'   => $wordcamp->id,
					'status'      => str_replace( 'wcpt-', '', $wordcamp->status ),
					'type'        => 'wordcamp',
					'title'       => $wordcamp->title->rendered,
					'description' => $wordcamp->content->rendered,
					'utc_offset'  => self::get_wordcamp_offset( $wordcamp ),
				);

				foreach ( $wordcamp as $field => $value ) {
					switch ( $field ) {
						// This is the local time, not a true Unix timestamp.
						case 'Start Date (YYYY-mm-dd)':
							$value = absint( $value );
							// If scheduled, but either in the past or undated, don't sync.
							if ( ( 'wcpt-scheduled' === $wordcamp->status ) &&
								( empty( $value ) || $value < strtotime( '-1 day' ) )
							) {
								continue 3;
							}

							$event['start_timestamp'] = $this->get_wordcamp_start_time(
								$value,
								absint( $wordcamp->session_start_time ),
								$event['utc_offset']
							);

							break;

						// This is the local time, not a true Unix timestamp.
						case 'End Date (YYYY-mm-dd)':
							$event['end_timestamp'] = absint( $value );
							break;

						case 'URL':
							$url = esc_url_raw( $value );
							if ( empty( $url ) ) {
								continue 3;
							} else {
								$event['url'] = $url;
							}
							break;

						case 'Number of Anticipated Attendees':
							$event['num_attendees'] = $value;
							break;

						case 'Location':
							if ( rest_sanitize_boolean( $wordcamp->{'Virtual event only'} ) ) {
								/*
								 * This gives the `wporg_events` table a way to distinguish online events from
								 * in-person, and also standardizes how the "location" is displayed in the Events
								 * Widget.
								 */
								$event['location'] = 'online';
							} else {
								$event['location'] = $value;
							}
							break;

						case '_venue_coordinates':
						case '_host_coordinates':
							if ( isset( $value->latitude, $value->longitude ) ) {
								$event['latitude']  = $value->latitude;
								$event['longitude'] = $value->longitude;
							}
							break;

						case '_venue_country_code':
						case '_host_country_code':
							if ( ! empty( $value ) ) {
								$event['country_code'] = strtoupper( $value );
							}
							break;

						case 'Hide from Event Feeds':
							if ( $value ) {
								$event['status'] = 'hidden';
							}
							break;
					}
				}

				// Correct any WordCamp events that have an invalid location specified.
				if ( $event['location'] != 'online' && ! str_contains( $event['location'], ',' ) ) {
					$geocoded_location = implode(
						', ',
						array_filter(
							array(
								$wordcamp->{'_venue_city'} ?: $event['location'],
								$wordcamp->{'_venue_country_name'} ?: $wordcamp->{'_host_country_name'},
							)
						)
					);

					if ( str_contains( $geocoded_location, ',' ) ) {
						$this->log( "Using $geocoded_location instead of {$event['location']} for WordCamp {$wordcamp->id}" );

						$event['location'] = $geocoded_location;
					}
				}

				// Ensure end timestamp is never before start timestamp.
				if ( $event['start_timestamp'] ) {
					if ( empty( $event['end_timestamp'] ) || $event['end_timestamp'] < $event['start_timestamp'] ) {
						$event['end_timestamp'] = $event['start_timestamp'];
					}
				}

				$events[] = new Official_WordPress_Event( $event );
			}
		}

		return $events;
	}

	/**
	 * Get a WordCamp's UTC offset in seconds.
	 *
	 * @param object $wordcamp
	 *
	 * @return int
	 * @throws Exception
	 */
	static function get_wordcamp_offset( $wordcamp ) {
		if ( ! $wordcamp->{'Event Timezone'} || ! $wordcamp->{'Start Date (YYYY-mm-dd)'} ) {
			return 0;
		}

		$wordcamp_timezone = new DateTimeZone( $wordcamp->{'Event Timezone'} );

		$wordcamp_datetime = new DateTime(
			'@' . $wordcamp->{'Start Date (YYYY-mm-dd)'},
			$wordcamp_timezone
		);

		return $wordcamp_timezone->getOffset( $wordcamp_datetime );
	}

	/**
	 * Determine the best start time for a WordCamp.
	 *
	 * The WP timestamp from the WordCamp post type only tell us the date that the camp is on, not what time it starts.
	 * The earliest session Unix timestamp can be used to get the time that the camp starts, but it's likely to be inaccurate
	 * if it doesn't match the date from the WordCamp post. One common cause of that is when an event is
	 * postponed, but the organizers haven't gone through and updated all of the sessions yet.
	 *
	 * @param string $start_date               _WP_ timestamp.
	 * @param string $first_session_start_time _Unix_ timestamp.
	 * @param int    $utc_offset               The event's UTC offset in seconds.
	 *
	 * @return string Returns a _WP_ timestamp.
	 */
	protected function get_wordcamp_start_time( $start_date, $first_session_start_time, $utc_offset ) {
		if ( ! $utc_offset ) {
			return $start_date;
		}

		// Convert the Unix timestamp to a WP timestamp, so we can compare apples to apples.
		$first_session_wp         = (int) $first_session_start_time + $utc_offset;
		$session_time_is_same_day = date( 'Ymd', $start_date ) === date( 'Ymd', $first_session_wp );

		return $session_time_is_same_day ? $first_session_wp : $start_date;
	}

	/**
	 * Mark WordCamp events as deleted in our database when they're postponed/cancelled/etc.
	 *
	 * Sometimes camps are added to the Scheduled calendar, but then moved back to an earlier status. When that
	 * happens, they're no longer in the Central API, so `wporg_events` doesn't get updated, and is stuck at the
	 * old status, which is no longer accurate.
	 *
	 * We could make all the statuses available via the Central API, and update the local status to that, but it's
	 * simpler to just do what we do for meetups, and mark them as `postponed` if they stop appearing in the API
	 * w/ the `scheduled` status.
	 */
	public function mark_postponed_wordcamps() {
		global $wpdb;

		/*
		 * Not using `get_wordcamp_events()`, because it removes some some of the entries before returning the
		 * results (via `parse_wordcamp_events()`. We also only want `wcpt-scheduled` here; cancelled camps will
		 * already get updated during `prime_events_cache()`.
		 */
		$request_url = add_query_arg(
			array(
				'status'   => 'wcpt-scheduled',
				'per_page' => 99,
				'_fields'  => array( 'id' ),
			),
			self::WORDCAMP_API_BASE_URL . 'wp/v2/wordcamps'
		);

		$response            = wp_remote_get( $request_url );
		$remote_events       = json_decode( wp_remote_retrieve_body( $response ) );
		$remote_source_ids   = wp_list_pluck( $remote_events, 'id' );
		$successful_response = ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response );
		$body_is_valid       = is_int( $remote_events[0]->id ?? 'error' ) && ! empty( $remote_source_ids );

		if ( ! $successful_response || ! $body_is_valid ) {
			trigger_error(
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Written to the error log, not rendered.
				"This function had to abort because the request failed. If it didn't, it would mark scheduled events as postponed. Failed response: " . var_export( $response, true ),
				E_USER_WARNING
			);

			return;
		}

		if ( wp_remote_retrieve_header( $response, 'X-WP-Total' ) > 99 ) {
			trigger_error(
				"This function had to abort, and will not run successfully until this request is paginated -- like `Meetup_Client::send_paginated_request()` -- or the limit is increased -- like #45140-core. If this continued, it would mark scheduled events as postponed because they weren't in the first page of the results.",
				E_USER_WARNING
			);

			return;
		}

		// Don't include anything before tomorrow, because time zone differences could result in past events being flagged.
		$local_events = $wpdb->get_results( "
			SELECT source_id, title
			FROM `". self::EVENTS_TABLE ."`
			WHERE
				type      = 'wordcamp'  AND
				status    = 'scheduled' AND
				date_utc >= DATE_ADD( NOW(), INTERVAL 24 HOUR )
			LIMIT 5000
		" );

		foreach ( $local_events as $local_event ) {
			// Events that are still in the Central API are still scheduled.
			if ( in_array( (int) $local_event->source_id, $remote_source_ids, true ) ) {
				continue;
			}

			// The event is missing from a valid response, so assume that it's been postponed.
			$wpdb->update(
				self::EVENTS_TABLE,
				array( 'status'    => 'postponed' ),
				array( 'source_id' => (string) $local_event->source_id )
			);

			$this->log( "Marked {$local_event->title} ({$local_event->source_id}) as postponed." );
		}

		if ( 'cli' === php_sapi_name() ) {
			echo "\n\n";
		}
	}

	/**
	 * Get events from WordPress Groups.
	 *
	 * They're stored as `meetup` events, because `api.wordpress.org/events/1.0` and the Events Widget only know the
	 * `meetup` and `wordcamp` types, and these are meetups; they're just organized on WordPress.org rather than on
	 * Meetup.com. Their `gp-` source IDs keep them apart from Meetup.com's.
	 *
	 * @return Official_WordPress_Event[]
	 */
	protected function get_gatherpress_events() {
		$feed   = $this->fetch_gatherpress_feed();
		$events = $this->parse_gatherpress_events( $feed['events'] );
		$stored = array_filter(
			$events,
			function ( $event ) {
				return $this->has_coordinates( $event );
			}
		);

		$this->gatherpress_feed = array(
			'complete'   => $feed['complete'],
			'source_ids' => wp_list_pluck( $stored, 'source_id' ),
		);

		$this->log(
			sprintf(
				'returning %d GatherPress events (%s)',
				count( $events ),
				$feed['complete'] ? 'complete' : 'incomplete'
			)
		);

		return $events;
	}

	/**
	 * Read every page of the GatherPress feed.
	 *
	 * The feed pages by group site ID: each page names the cursor for the next, and the last has none. The read is
	 * incomplete if any page fails, if the feed reports a group site it couldn't read, or if the cursors don't move
	 * forward. Whatever was read is still returned, so those events stay up to date, but nothing may be marked
	 * deleted from an incomplete read; see `mark_deleted_gatherpress_events()`.
	 *
	 * @return array {
	 *     @type array[] $events   Raw events from the feed.
	 *     @type bool    $complete Whether the whole feed was read.
	 * }
	 */
	protected function fetch_gatherpress_feed() {
		$api_client = $this->get_api_client();
		$events     = array();
		$complete   = true;
		$after      = 0;

		for ( $page = 0; $page < self::GATHERPRESS_MAX_PAGES; $page++ ) {
			$request_url  = add_query_arg( 'after', $after, self::GATHERPRESS_FEED_URL );
			$request_args = array(
				// The feed never redirects. A redirect means it isn't being served, e.g., before it was deployed,
				// so don't follow it to an HTML page.
				'redirection' => 0,
			);

			$response = $api_client->tenacious_remote_get( $request_url, $request_args );
			$body     = json_decode( wp_remote_retrieve_body( $response ), true );

			$body_is_valid = is_array( $body )
				&& isset( $body['events'], $body['complete'] )
				&& is_array( $body['events'] )
				&& is_bool( $body['complete'] )
				&& array_key_exists( 'next', $body )
				&& ( null === $body['next'] || ( is_int( $body['next'] ) && $body['next'] > $after ) );

			if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) || ! $body_is_valid ) {
				$api_client->handle_error_response( $response, $request_url, $request_args );
				$this->log( 'GatherPress feed request failed: ' . $request_url, true );

				return array(
					'events'   => $events,
					'complete' => false,
				);
			}

			$events = array_merge( $events, array_values( array_filter( $body['events'], 'is_array' ) ) );

			if ( ! $body['complete'] ) {
				$complete = false;
				$this->log( 'GatherPress feed page was incomplete: ' . $request_url, true );
			}

			if ( null === $body['next'] ) {
				return compact( 'events', 'complete' );
			}

			$after = $body['next'];
		}

		$this->log( 'GatherPress feed had more than ' . self::GATHERPRESS_MAX_PAGES . ' pages; stopped reading.', true );

		return array(
			'events'   => $events,
			'complete' => false,
		);
	}

	/**
	 * Parse events from the GatherPress feed.
	 *
	 * The feed is ours, but it's still treated as untrusted input, since what's in it was typed by group organizers:
	 * anything malformed is skipped rather than stored, every URL must point at a group site, and the text fields are
	 * stored as plain text.
	 *
	 * @param array[] $raw_events Events as decoded from the feed.
	 *
	 * @return Official_WordPress_Event[]
	 */
	protected function parse_gatherpress_events( $raw_events ) {
		$events = array();

		$this->gatherpress_links = array();

		foreach ( $raw_events as $raw_event ) {
			$event = $this->parse_gatherpress_event( $raw_event );

			if ( $event ) {
				$events[] = $event;

				$this->gatherpress_links[ $event->source_id ] = array(
					'meetup_id'      => $this->meetup_id( $raw_event['meetup_id'] ?? '' ),
					'meetup_urlname' => $this->meetup_urlname( $raw_event['group']['meetup_urlname'] ?? '' ),
				);
			} else {
				$this->log( 'Skipped malformed GatherPress event: ' . wp_json_encode( $raw_event['source_id'] ?? null ) );
			}
		}

		return $events;
	}

	/**
	 * Parse one event from the GatherPress feed.
	 *
	 * @param array $raw_event An event as decoded from the feed.
	 *
	 * @return Official_WordPress_Event|null Null when the event is malformed.
	 */
	protected function parse_gatherpress_event( $raw_event ) {
		$source_id = (string) ( $raw_event['source_id'] ?? '' );
		$url       = esc_url_raw( (string) ( $raw_event['url'] ?? '' ), array( 'https' ) );
		$group_url = esc_url_raw( (string) ( $raw_event['group']['url'] ?? '' ), array( 'https' ) );
		$status    = $raw_event['status'] ?? '';
		$offset    = $raw_event['utc_offset'] ?? null;
		$start     = $this->parse_gmt_datetime( $raw_event['start_gmt'] ?? '' );
		$end       = $this->parse_gmt_datetime( $raw_event['end_gmt'] ?? '' );
		$title     = $this->plain_text( $raw_event['title'] ?? '' );

		if (
			! preg_match( '/^gp-[0-9a-z]+-[0-9a-z]+(?:-[0-9]{8}(?:T[0-9]{6})?)?$/', $source_id ) ||
			strlen( $source_id ) > 32 ||
			! str_starts_with( $url, self::GATHERPRESS_URL_PREFIX ) ||
			strlen( $url ) > self::GATHERPRESS_URL_MAX_LENGTH ||
			! str_starts_with( $group_url, self::GATHERPRESS_URL_PREFIX ) ||
			! in_array( $status, array( 'scheduled', 'cancelled' ), true ) ||
			! is_int( $offset ) || abs( $offset ) > 14 * HOUR_IN_SECONDS ||
			! $start || ! $end ||
			'' === $title
		) {
			return null;
		}

		$venue        = is_array( $raw_event['venue'] ?? null ) ? $raw_event['venue'] : array();
		$latitude     = $venue['latitude'] ?? null;
		$longitude    = $venue['longitude'] ?? null;
		$has_point    = is_numeric( $latitude ) && is_numeric( $longitude ) && abs( $latitude ) <= 90 && abs( $longitude ) <= 180;
		$is_online    = true === ( $raw_event['online'] ?? false );
		$country_code = $this->country_code( $venue['country_code'] ?? '' );
		$location     = '';

		if ( $has_point ) {
			// Formatted like the Meetup.com events that have no `localized_location`, for consistency in the widget.
			$location_parts = $this->parse_reverse_geocode_address( $this->reverse_geocode( (float) $latitude, (float) $longitude ) );
			$location       = implode(
				', ',
				array_filter(
					array(
						$location_parts['city'] ?? $this->plain_text( $venue['city'] ?? '' ),
						$location_parts['state'] ?? '',
						$location_parts['country_name'] ?? '',
					)
				)
			);

			$country_code = $country_code ?: $this->country_code( $location_parts['country_code'] ?? '' );
		} elseif ( $is_online ) {
			/*
			 * An online event with no venue is placed at its group's city, the way Meetup.com events are placed at
			 * their group's city and online WordCamps at their host's. The table requires a point, and the Events API
			 * finds events by it. `location` marks it online wherever it's shown, as online WordCamps do.
			 *
			 * A group with no city has nowhere to place it, so its online events are skipped by `prime_events_cache()`.
			 */
			$location   = 'online';
			$group_city = $this->geocode_group_city( $raw_event['group']['location'] ?? null );

			if ( $group_city ) {
				$latitude  = $group_city['latitude'];
				$longitude = $group_city['longitude'];
				$has_point = true;
			}
		}

		if ( ! $country_code ) {
			$country_code = $this->country_code( $raw_event['group']['location']['country_code'] ?? '' );
		}

		// `date_utc` is misnamed; like Meetup.com events, these are stored in the event's local time.
		$start_timestamp = $start + $offset;
		$end_timestamp   = max( $start_timestamp, $end + $offset );

		return new Official_WordPress_Event(
			array(
				'type'            => 'meetup',
				'source_id'       => $source_id,
				'status'          => $status,
				'title'           => mb_substr( $title, 0, 255 ),
				'url'             => $url,
				'meetup_name'     => mb_substr( $this->plain_text( $raw_event['group']['name'] ?? '' ), 0, 255 ),
				'meetup_url'      => $group_url,
				'description'     => $this->plain_text( $raw_event['description'] ?? '' ),
				'num_attendees'   => max( 0, (int) ( $raw_event['attending'] ?? 0 ) ),
				'start_timestamp' => $start_timestamp,
				'end_timestamp'   => $end_timestamp,
				'utc_offset'      => $offset,
				'location'        => $location,
				'country_code'    => $country_code,
				'latitude'        => $has_point ? (float) $latitude : null,
				'longitude'       => $has_point ? (float) $longitude : null,
			)
		);
	}

	/**
	 * Parse a `Y-m-d H:i:s` GMT datetime into a Unix timestamp.
	 *
	 * @param mixed $datetime The value from the feed.
	 *
	 * @return int|null
	 */
	protected function parse_gmt_datetime( $datetime ) {
		if ( ! is_string( $datetime ) ) {
			return null;
		}

		$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $datetime, new DateTimeZone( 'UTC' ) );

		return $parsed && $parsed->format( 'Y-m-d H:i:s' ) === $datetime ? $parsed->getTimestamp() : null;
	}

	/**
	 * Reduce a feed value to plain text.
	 *
	 * Organizers write these, so markup is stripped rather than trusted to every place that displays the table.
	 *
	 * @param mixed $text The value from the feed.
	 *
	 * @return string
	 */
	protected function plain_text( $text ) {
		return is_string( $text ) ? trim( wp_strip_all_tags( $text ) ) : '';
	}

	/**
	 * Normalize a two-letter country code.
	 *
	 * @param mixed $country_code The value from the feed or the geocoder.
	 *
	 * @return string An uppercase code, or empty when invalid.
	 */
	protected function country_code( $country_code ) {
		return is_string( $country_code ) && preg_match( '/^[a-z]{2}$/i', $country_code ) ? strtoupper( $country_code ) : '';
	}

	/**
	 * Normalize a Meetup.com event ID, as `source_id` stores Meetup.com events.
	 *
	 * @param mixed $meetup_id The value from the feed.
	 *
	 * @return string The ID, or empty when invalid.
	 */
	protected function meetup_id( $meetup_id ) {
		return is_string( $meetup_id ) && preg_match( '/^[0-9a-z]{1,32}$/i', $meetup_id ) ? $meetup_id : '';
	}

	/**
	 * Normalize a Meetup.com group URL name.
	 *
	 * @param mixed $urlname The value from the feed, or a Meetup.com group URL's path.
	 *
	 * @return string The lowercase name, or empty when invalid.
	 */
	protected function meetup_urlname( $urlname ) {
		return is_string( $urlname ) && preg_match( '/^[0-9a-z_-]{1,100}$/i', $urlname ) ? strtolower( $urlname ) : '';
	}

	/**
	 * Geocode a group's city, to place the group's online events.
	 *
	 * Groups record a city and a country, not coordinates. Found cities are cached like `reverse_geocode()`'s results.
	 * A city that can't be found is cached for a day, so it isn't looked up again on every run.
	 *
	 * @param mixed $group_location The group's `location` from the feed, with `city` and `country_code`, or null.
	 *
	 * @return float[]|null `latitude` and `longitude`, or null when the group has no city or it can't be found.
	 */
	protected function geocode_group_city( $group_location ) {
		if ( ! is_array( $group_location ) ) {
			return null;
		}

		$city         = $this->plain_text( $group_location['city'] ?? '' );
		$country_code = $this->country_code( $group_location['country_code'] ?? '' );

		if ( '' === $city || '' === $country_code ) {
			return null;
		}

		$cache_key = 'geocode_city_' . md5( mb_strtolower( $city ) . ',' . $country_code );
		$cached    = wp_cache_get( $cache_key, 'events' );

		if ( false !== $cached ) {
			return $cached ?: null;
		}

		// Rough attempt at avoiding rate limit.
		usleep( 75000 );

		$api_client  = $this->get_api_client();
		$request_url = sprintf(
			'https://maps.googleapis.com/maps/api/geocode/json?address=%s&components=%s&key=%s',
			rawurlencode( $city ),
			rawurlencode( 'country:' . $country_code ),
			OFFICIAL_WP_EVENTS_GOOGLE_MAPS_API_KEY
		);

		$response = $api_client->tenacious_remote_get( $request_url );
		$body     = json_decode( wp_remote_retrieve_body( $response ) );
		$status   = $body->status ?? '';

		if ( is_wp_error( $response ) || ! in_array( $status, array( 'OK', 'ZERO_RESULTS' ), true ) ) {
			$api_client->handle_error_response( $response, $request_url );
			$this->log( "Group city geocode failed for {$city}, {$country_code}: " . ( $status ? $status : 'no response' ) );

			return null;
		}

		$latitude  = $body->results[0]->geometry->location->lat ?? null;
		$longitude = $body->results[0]->geometry->location->lng ?? null;

		if ( ! is_numeric( $latitude ) || ! is_numeric( $longitude ) ) {
			wp_cache_set( $cache_key, array(), 'events', DAY_IN_SECONDS );
			$this->log( "Group city not found: {$city}, {$country_code}" );

			return null;
		}

		$point = array(
			'latitude'  => (float) $latitude,
			'longitude' => (float) $longitude,
		);

		wp_cache_set( $cache_key, $point, 'events', 0 );

		return $point;
	}

	/**
	 * Whether an event has the coordinates the `wporg_events` table requires.
	 *
	 * @param Official_WordPress_Event $event The event.
	 *
	 * @return bool
	 */
	protected function has_coordinates( $event ) {
		return ! empty( $event->latitude ) && ! empty( $event->longitude );
	}

	/**
	 * Hide Meetup.com events that are also posted on WordPress Groups.
	 *
	 * While a group moves to WordPress Groups, it may post the same event in both places. The GatherPress copy wins,
	 * as long as it's one this run stores. The Meetup.com copy is kept with the `hidden` status rather than dropped,
	 * because dropping it would leave its existing row `scheduled`; and if the GatherPress event goes away, the next
	 * complete run shows the Meetup.com one again.
	 *
	 * After an incomplete read of the feed, a Meetup.com event that's already hidden stays hidden: its GatherPress copy
	 * may be on a page that failed to load, and showing it would list the event twice until the next complete read.
	 *
	 * @param Official_WordPress_Event[] $meetup_events      Events from Meetup.com.
	 * @param Official_WordPress_Event[] $gatherpress_events Events from WordPress Groups.
	 *
	 * @return Official_WordPress_Event[]
	 */
	protected function hide_duplicate_meetups( $meetup_events, $gatherpress_events ) {
		$candidates = array_filter(
			$gatherpress_events,
			function ( $event ) {
				return 'scheduled' === $event->status && $this->has_coordinates( $event );
			}
		);

		$still_hidden = empty( $this->gatherpress_feed['complete'] ) ? $this->get_hidden_meetup_source_ids() : array();

		foreach ( $meetup_events as $meetup_event ) {
			if ( 'scheduled' !== $meetup_event->status ) {
				continue;
			}

			$original = $this->find_gatherpress_original( $meetup_event, $candidates );

			if ( $original ) {
				$meetup_event->status = 'hidden';
				$this->log( "Hid Meetup.com event {$meetup_event->source_id} as a duplicate of {$original->source_id}." );
			} elseif ( isset( $still_hidden[ (string) $meetup_event->source_id ] ) ) {
				$meetup_event->status = 'hidden';
				$this->log( "Kept Meetup.com event {$meetup_event->source_id} hidden, because the GatherPress feed was not read completely." );
			}
		}

		return $meetup_events;
	}

	/**
	 * Find the GatherPress event that a Meetup.com event is a copy of.
	 *
	 * In order of certainty:
	 *
	 * 1. The GatherPress event was imported from this Meetup.com event.
	 * 2. Its group site was imported from this Meetup.com group, and it starts within `DUPLICATE_MAX_MINUTES`. A group
	 *    site imported from another Meetup.com group never matches by time and place: that's another group's event.
	 * 3. Its group site records no Meetup.com group, and it starts within `DUPLICATE_MAX_MINUTES`, is within
	 *    `DUPLICATE_MAX_KM`, and has the same title. Time and place alone also match another group's event across
	 *    town, and group names can't be compared, because organizers name the two groups however they like.
	 *
	 * @param Official_WordPress_Event   $meetup_event A scheduled Meetup.com event.
	 * @param Official_WordPress_Event[] $candidates   The scheduled GatherPress events this run stores.
	 *
	 * @return Official_WordPress_Event|null
	 */
	protected function find_gatherpress_original( $meetup_event, $candidates ) {
		$meetup_id      = (string) $meetup_event->source_id;
		$meetup_urlname = preg_match( '#^https://www\.meetup\.com/([^/]+)/?$#i', (string) $meetup_event->meetup_url, $matches )
			? $this->meetup_urlname( $matches[1] )
			: '';

		foreach ( $candidates as $candidate ) {
			$imported_from = $this->gatherpress_links[ $candidate->source_id ]['meetup_id'] ?? '';

			if ( '' !== $meetup_id && $imported_from === $meetup_id ) {
				return $candidate;
			}
		}

		foreach ( $candidates as $candidate ) {
			$minutes_apart = abs( $meetup_event->start_timestamp - $meetup_event->utc_offset - ( $candidate->start_timestamp - $candidate->utc_offset ) ) / MINUTE_IN_SECONDS;

			if ( $minutes_apart > self::DUPLICATE_MAX_MINUTES ) {
				continue;
			}

			$group_urlname = $this->gatherpress_links[ $candidate->source_id ]['meetup_urlname'] ?? '';

			if ( '' !== $group_urlname ) {
				if ( $group_urlname === $meetup_urlname ) {
					return $candidate;
				}

				continue;
			}

			if (
				! empty( $meetup_event->latitude ) && ! empty( $meetup_event->longitude ) &&
				$this->distance_km( $meetup_event->latitude, $meetup_event->longitude, $candidate->latitude, $candidate->longitude ) <= self::DUPLICATE_MAX_KM &&
				$this->titles_match( $meetup_event->title, $candidate->title )
			) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * Whether two titles name the same event.
	 *
	 * They match when they're equal once case, spaces and punctuation are ignored, or when one contains the other and
	 * is long enough not to be a generic word like "Meetup".
	 *
	 * @param string $title1 A title.
	 * @param string $title2 Another title.
	 *
	 * @return bool
	 */
	protected function titles_match( $title1, $title2 ) {
		$normalize = function ( $title ) {
			$title = html_entity_decode( wp_strip_all_tags( (string) $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

			return mb_strtolower( (string) preg_replace( '/[^\p{L}\p{N}]+/u', '', $title ) );
		};

		$title1 = $normalize( $title1 );
		$title2 = $normalize( $title2 );

		if ( '' === $title1 || '' === $title2 ) {
			return false;
		}

		if ( $title1 === $title2 ) {
			return true;
		}

		$shorter = mb_strlen( $title1 ) <= mb_strlen( $title2 ) ? $title1 : $title2;
		$longer  = $shorter === $title1 ? $title2 : $title1;

		return mb_strlen( $shorter ) >= self::DUPLICATE_MIN_TITLE_LENGTH && str_contains( $longer, $shorter );
	}

	/**
	 * The Meetup.com events that are currently hidden as copies of GatherPress events.
	 *
	 * @return true[] Keyed by source ID.
	 */
	protected function get_hidden_meetup_source_ids() {
		global $wpdb;

		$source_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT source_id
				FROM %i
				WHERE
					type          = 'meetup'   AND
					status        = 'hidden'   AND
					source_id NOT LIKE %s      AND
					date_utc     >= DATE_SUB( NOW(), INTERVAL 2 DAY )
				LIMIT 5000",
				self::EVENTS_TABLE,
				$wpdb->esc_like( 'gp-' ) . '%'
			)
		);

		return array_fill_keys( $source_ids, true );
	}

	/**
	 * The great-circle distance between two points.
	 *
	 * @param float $latitude1  Latitude of the first point.
	 * @param float $longitude1 Longitude of the first point.
	 * @param float $latitude2  Latitude of the second point.
	 * @param float $longitude2 Longitude of the second point.
	 *
	 * @return float Kilometers.
	 */
	protected function distance_km( $latitude1, $longitude1, $latitude2, $longitude2 ) {
		$delta_latitude  = deg2rad( $latitude2 - $latitude1 );
		$delta_longitude = deg2rad( $longitude2 - $longitude1 );

		$a = sin( $delta_latitude / 2 ) ** 2
			+ cos( deg2rad( $latitude1 ) ) * cos( deg2rad( $latitude2 ) ) * sin( $delta_longitude / 2 ) ** 2;

		return 6371 * 2 * atan2( sqrt( $a ), sqrt( 1 - $a ) );
	}

	/**
	 * Mark GatherPress events as deleted when they're no longer in the feed, or can no longer be stored.
	 *
	 * Organizers unpublish or delete events, and recurring series drop occurrences, so those events stop appearing
	 * in the feed rather than changing status. An event that loses its coordinates, e.g. by moving online in a group
	 * with no city, stays in the feed but is skipped, so its old row would otherwise stay up at the old venue.
	 *
	 * This only acts on a complete read of the feed: from an incomplete one, a missing event could just be on a page or
	 * a group site that failed to load, and marking it deleted would hide a real event.
	 *
	 * It covers every row that hasn't ended, so an event unpublished hours before it starts comes down too. That's
	 * safe: the feed lists every event that ended less than a day ago, and `end_date` is in the event's local time,
	 * never more than 14 hours from UTC, so a published event that ends after now is always in the feed.
	 */
	protected function mark_deleted_gatherpress_events() {
		global $wpdb;

		if ( empty( $this->gatherpress_feed['complete'] ) ) {
			$this->log( 'Not marking GatherPress events deleted, because the feed was not read completely.' );
			return;
		}

		$feed_source_ids = array_flip( $this->gatherpress_feed['source_ids'] );

		$local_events = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, source_id, title
				FROM %i
				WHERE
					type       = 'meetup'                     AND
					source_id LIKE %s                         AND
					status    IN ( 'scheduled', 'cancelled' ) AND
					end_date  >= NOW()
				LIMIT 5000",
				self::EVENTS_TABLE,
				$wpdb->esc_like( 'gp-' ) . '%'
			)
		);

		foreach ( $local_events as $local_event ) {
			if ( isset( $feed_source_ids[ $local_event->source_id ] ) ) {
				continue;
			}

			$wpdb->update(
				self::EVENTS_TABLE,
				array( 'status' => 'deleted' ),
				array( 'id' => $local_event->id )
			);

			$this->log( "Marked {$local_event->title} ({$local_event->source_id}) as deleted." );
		}
	}

	/**
	 * Get WordPress meetups from the Meetup.com API
	 *
	 * @return array
	 */
	protected function get_meetup_events() {
		$events = array();

		$meetup_client = $this->get_meetup_client();
		if ( ! empty( $meetup_client->error->errors ) ) {
			$this->log( 'Failed to instantiate meetup client: ' . wp_json_encode( $meetup_client->error ), true );
			return $events;
		}

		$meetups = $meetup_client->get_network_events(
			array(
				// We want cancelled events too so they will be updated in our database table.
				'status'         => false, // We want PAST, UPCOMING, CANCELLED. We'll let the below date cutoff take care of the PAST events.
				// We don't want cancelled events in the past, but need some leeway here for timezones.
				'min_event_date' => strtotime( '-1 day' ),
				// We don't need to cache events happening more than a year from now.
				'max_event_date' => strtotime( '+1 year' ),
			)
		);
		if ( ! empty( $meetup_client->error->errors ) ) {
			$this->log( 'Failed to fetch meetups: ' . wp_json_encode( $meetup_client->error ), true );
			return $events;
		}

		$events = $this->parse_meetup_events( $meetups );

		$this->log( sprintf( 'returning %d meetup events', count( $events ) ) );

		return $events;
	}

	/**
	 * Parse meetup events out of a response from the Meetup API.
	 *
	 * @param array $meetups
	 *
	 * @return array
	 */
	protected function parse_meetup_events( $meetups ) {
		$events = array();

		foreach ( $meetups as $meetup ) {
			if ( empty( $meetup['id'] ) || empty( $meetup['name'] ) ) {
				$this->log( 'Malformed meetup: ' . wp_json_encode( $meetup ) );
				continue;
			}

			// Events that are "Needs a date and time" do not have the time/utc fields. Treat them as 1970-01-01 for now.
			if ( ! isset( $meetup['time'] ) ) {
				$meetup['time']       = 0;
				$meetup['utc_offset'] = 0;
			}

			/*
			 * Convert to local time, because the `date_utc` column in `wporg_events` is misnomed and actually
			 * expects the _local_ time.
			 */
			$start_timestamp = $meetup['time'] + $meetup['utc_offset'];
			$latitude        = ! empty( $meetup['venue']['lat'] ) ? $meetup['venue']['lat'] : $meetup['group']['lat'];
			$longitude       = ! empty( $meetup['venue']['lon'] ) ? $meetup['venue']['lon'] : $meetup['group']['lon'];

			if ( ! empty( $meetup['venue']['localized_location'] ) ) {
				$location       = $meetup['venue']['localized_location'];
				$location_parts = [];
			} else {
				$geocoded_location = $this->reverse_geocode( $latitude, $longitude );
				$location_parts    = $this->parse_reverse_geocode_address( $geocoded_location );
				$location          = sprintf(
					'%s%s%s',
					$location_parts['city'] ?? '',
					empty( $location_parts['state'] )        ? '' : ', ' . $location_parts['state'],
					empty( $location_parts['country_name'] ) ? '' : ', ' . $location_parts['country_name']
				);
				$location          = trim( $location, ", \t\n\r\0\x0B" );
			}

			if ( ! empty( $meetup['venue']['country'] ) ) {
				$country_code = $meetup['venue']['country'];

			} elseif ( ! empty( $meetup['group']['country'] ) ) {
				$country_code = strtoupper( $meetup['group']['country'] );

			} elseif ( ! empty( $location_parts['country_code'] ) ) {
				$country_code = $location_parts['country_code'];
			} else {
				$country_code = '';
			}

			$events[] = new Official_WordPress_Event( array(
				'type'            => 'meetup',
				'source_id'       => $meetup['id'],
				'status'          => 'upcoming' === $meetup['status'] ? 'scheduled' : 'cancelled',
				'title'           => $meetup['name'],
				'url'             => esc_url_raw( $meetup['link'] ),
				'meetup_name'     => $meetup['group']['name'],
				'meetup_url'      => sprintf( 'https://www.meetup.com/%s/', $meetup['group']['urlname'] ),
				'description'     => $meetup['description'] ?? '',
				'num_attendees'   => $meetup['yes_rsvp_count'],
				'start_timestamp' => $start_timestamp,
				'end_timestamp'   => ( empty( $meetup['duration'] ) ? $start_timestamp : $start_timestamp + ( $meetup['duration'] ) ),
				'utc_offset'      => $meetup['utc_offset'],
				'location'        => $location,
				'country_code'    => $country_code,
				'latitude'        => $latitude,
				'longitude'       => $longitude,
			) );
		}

		return $events;
	}

	/**
	 * Reverse-geocodes a set of coordinates
	 *
	 * @param string $latitude
	 * @param string $longitude
	 *
	 * @return false | array
	 */
	protected function reverse_geocode( $latitude, $longitude ) {
		$address  = false;
		$cache_key       = 'geocode_' . md5( $latitude . ',' . $longitude );
		$cached_response = wp_cache_get( $cache_key, 'events' );

		if ( false !== $cached_response ) {
			return $cached_response;
		}

		// Rough attempt at avoiding rate limit.
		usleep( 75000 );

		$api_client  = $this->get_api_client();
		$request_url = sprintf(
			'https://maps.googleapis.com/maps/api/geocode/json?latlng=%s,%s&sensor=false&key=%s',
			$latitude,
			$longitude,
			OFFICIAL_WP_EVENTS_GOOGLE_MAPS_API_KEY
		);

		$response = $api_client->tenacious_remote_get( $request_url );
		$body     = json_decode( wp_remote_retrieve_body( $response ) );

		if ( ! is_wp_error( $response ) && isset( $body->results ) && empty( $body->error_message ) ) {
			$this->log( 'geocode successful' );

			if ( isset( $body->results[0]->address_components ) ) {
				$address = $body->results[0]->address_components;
				wp_cache_set( $cache_key, $address, 'events', 0 );
			}
		}
		else {
			$api_client->handle_error_response( $response, $request_url );
			$this->log( 'geocode failed: ' . wp_json_encode( $response ) );
		}

		return $address;
	}

	/**
	 * Parses an address returned from Google's reverse-geocode API
	 *
	 * @param array $address_components
	 *
	 * @return array
	 */
	protected function parse_reverse_geocode_address( $address_components ) {
		$address = array();

		if ( empty( $address_components ) ) {
			return $address;
		}

		foreach ( $address_components as $component ) {
			if ( empty( $component->types[0] ) ) {
				continue;
			}

			if ( 'locality' == $component->types[0] ) {
				$address['city'] = $component->short_name;

			} elseif ( 'administrative_area_level_1' == $component->types[0] ) {
				$address['state'] = $component->short_name;

			} elseif ( 'country' == $component->types[0] ) {
				$address['country_code'] = strtoupper( $component->short_name );
				$address['country_name'] = $component->long_name;
			}
		}

		return $address;
	}

	/**
	 * Mark Meetup events as deleted in our database when they're deleted from Meetup.com.
	 *
	 * Meetup.com allows organizers to either cancel or delete events. If the event is cancelled, then the status
	 * in our database will be updated the next time `prime_events_cache` runs. If the event is deleted, though,
	 * it is removed from their API results, so `prime_events_cache` won't see it, and the status will remain
	 * `scheduled`.
	 *
	 * This checks all the upcoming Meetup.com events to see if any of them are missing. If they are, it assumes
	 * that they were deleted, and updates their status.
	 *
	 * Events from WordPress Groups are stored as `meetup` too, but Meetup.com doesn't know them, so they're left out
	 * here. `mark_deleted_gatherpress_events()` handles them instead.
	 */
	public function mark_deleted_meetups() {
		global $wpdb;

		$meetup_client = $this->get_meetup_client();
		if ( ! empty( $meetup_client->error->errors ) ) {
			$this->log( 'Failed to instantiate meetup client: ' . wp_json_encode( $meetup_client->error ), true );
			return;
		}

		$raw_events = $wpdb->get_results( "
			SELECT id, source_id
			FROM `". self::EVENTS_TABLE ."`
			WHERE
				type      = 'meetup'    AND
				status    = 'scheduled' AND
				source_id NOT LIKE 'gp-%' AND
				date_utc >= NOW()
			LIMIT 5000
		", ARRAY_A );

		$events         = array_column( $raw_events, 'source_id', 'id' ); // [ id, source ], [ id, source ] => [ id => source, id => source ]
		$event_statuses = $meetup_client->get_events_status( $events );

		foreach ( $event_statuses as $id => $status ) {
			if ( ! $status ) {
				$wpdb->update(
					self::EVENTS_TABLE,
					array( 'status' => 'deleted' ),
					array( 'id' => $id )
				);
				$this->log( "Event missing. Marked DB ID {$id} as deleted." );
			}
		}
	}

	/**
	 * Error logging and notification.
	 *
	 * Hooked to `api_client_handle_error_response`.
	 *
	 * @param array|WP_Error $response
	 *
	 * @return void
	 */
	public function handle_error_response( $response, $request_url, $request_args ) {
		$error = null;

		$response_code    = wp_remote_retrieve_response_code( $response );
		$response_message = wp_remote_retrieve_response_message( $response );
		$response_body    = wp_remote_retrieve_body( $response );

		if ( is_wp_error( $response ) ) {
			$error_messages = implode( ', ', $response->get_error_messages() );

			if ( false === strpos( $error_messages, 'Operation timed out' ) ) {
				$error = sprintf(
					'Received WP_Error message: %s; Request was to %s; Arguments were: %s',
					$error_messages,
					$request_url,
					print_r( $request_args, true )
				);
			}
		} elseif ( 200 !== $response_code ) {
			// trigger_error() has a message limit of 1024 bytes, so we truncate $response['body'] to make sure that $body doesn't get truncated.
			$error = sprintf(
				"HTTP Code: %d\nMessage: %s\nBody: %s\nRequest URL: %s\nArgs: %s",
				$response_code,
				sanitize_text_field( $response_message ),
				substr( sanitize_text_field( $response_body ), 0, 500 ),
				$request_url,
				print_r( $request_args, true )
			);
		}

		if ( $error ) {
			$error = preg_replace( '/&key=[a-z0-9]+/i', '&key=[redacted]', $error );

			$this->log( sanitize_text_field( $error ), true );

			trigger_error( sprintf(
				'%s error for %s: %s',
				__METHOD__,
				esc_html( parse_url( site_url(), PHP_URL_HOST ) ),
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Written to the error log, not rendered.
				sanitize_text_field( $error )
			), E_USER_WARNING );

			$to = apply_filters( 'owe_error_email_addresses', array() );

			if ( $to && ( ! defined( 'WPORG_SANDBOXED_REQUEST' ) || ! WPORG_SANDBOXED_REQUEST ) ) {
				wp_mail(
					$to,
					sprintf(
						'%s error for %s',
						__METHOD__,
						parse_url( site_url(), PHP_URL_HOST )
					),
					sanitize_text_field( $error )
				);
			}
		}
	}

	/**
	 * Log messages to the database
	 *
	 * To avoid storing too much data, the log is reset during each run, and only $limit rows are stored
	 *
	 * @todo Remove this when the stuck cron job bug is fixed
	 *
	 * @param string $message
	 * @param bool   $write_to_disk If true, writes the message to the standard error log in addition to the
	 *                              `owpe_log` option.
	 */
	protected function log( $message, $write_to_disk = false ) {
		$limit = 500;
		$api_keys = array( OFFICIAL_WP_EVENTS_GOOGLE_MAPS_API_KEY );

		if ( 'cli' === php_sapi_name() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI console output; the guard above restricts this to php_sapi_name() === 'cli'.
			echo "\n" . $message;
		}

		if ( $write_to_disk ) {
			error_log( sprintf(
				/*
				 * Use the folder name as a prefix so that Slack searches/highlights will match this and log
				 * entries generated by PHP itself.
				 */
				'official-wordpress-events: %s',
				str_replace( $api_keys, '[redacted]', $message )
			) );
		}

		if ( ! isset( $this->log ) ) {
			$this->log = array();
		}

		if ( count( $this->log ) > $limit ) {
			return;
		}

		$backtrace = debug_backtrace( DEBUG_BACKTRACE_PROVIDE_OBJECT, 2 );

		$this->log[] = sprintf(
			'%s - %s MB - %s - %s',
			microtime( true ),
			number_format( memory_get_usage( true ) / 1024 / 2014, 2 ),
			$backtrace[1]['function'],
			$message
		);

		if ( $limit === count( $this->log ) ) {
			$this->log[] = array( 'Reached log limit, assuming some kind of infinite loop. Will not log any more messages.' );
		}

		update_option( 'owpe_log', $this->log, false );
	}

	/**
	 * Prune an HTTP response so the relevant data can be logged for troubleshooting
	 *
	 * @todo Remove this when the stuck cron job bug is fixed
	 *
	 * @param WP_HTTP_Response $response
	 *
	 * @return array
	 */
	protected function prune_response_for_log( $response ) {
		$pruned_response = (array) $response;

		if ( isset( $pruned_response['body'] ) ) {
			$pruned_response['original_body_meta'] = sprintf(
				'type: %s / length: %s',
				gettype( $pruned_response['body'] ),
				is_string( $pruned_response['body'] ) ? strlen( $pruned_response['body'] ) : 'not a string'
			);
			$pruned_response['body'] = (array) json_decode( $pruned_response['body'] );

			if ( isset( $pruned_response['body']['results'] ) ) {
				$pruned_response['body']['results'] = 'pruned';
			}
		}

		if ( isset( $pruned_response['http_response'] ) ) {
			unset( $pruned_response['http_response'] );
		}

		if ( isset( $pruned_response['cookies'] ) ) {
			unset( $pruned_response['cookies'] );
		}

		if ( isset( $pruned_response['filename'] ) ) {
			unset( $pruned_response['filename'] );
		}

		return $pruned_response;
	}
}

require_once( __DIR__ . DIRECTORY_SEPARATOR . 'official-wordpress-event.php' );
require_once( __DIR__ . DIRECTORY_SEPARATOR . 'official-events-online.php' );
$GLOBALS['Official_WordPress_Events'] = new Official_WordPress_Events();
