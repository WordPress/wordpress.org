<?php
/**
 * Search for the people who are open to work.
 *
 * The profiles API can only be paged through, so a copy of the full list is kept here and searched.
 *
 * @package jobswp
 */

defined( 'ABSPATH' ) || exit;

/**
 * How many people are stored per transient, to stay under the object cache's item size limit.
 */
const JOBSWP_CANDIDATE_CHUNK_SIZE = 1000;

/**
 * How long the index lives. Short, so people who turn "Open to Work" off do not stay listed if refreshing fails.
 */
const JOBSWP_CANDIDATE_INDEX_TTL = 2 * HOUR_IN_SECONDS;

/**
 * The most API pages one refresh will fetch.
 */
const JOBSWP_CANDIDATE_MAX_PAGES = 200;

add_action( 'init', 'jobswp_schedule_candidate_refresh' );
add_action( 'jobswp_refresh_candidates', 'jobswp_refresh_candidate_index' );
register_deactivation_hook( __DIR__ . '/jobswp.php', 'jobswp_unschedule_candidate_refresh' );

/**
 * Schedules the hourly refresh of the candidate index.
 */
function jobswp_schedule_candidate_refresh() {
	if ( ! wp_next_scheduled( 'jobswp_refresh_candidates' ) && ! wp_installing() ) {
		wp_schedule_event( time(), 'hourly', 'jobswp_refresh_candidates' );
	}
}

/**
 * Removes the scheduled refresh.
 */
function jobswp_unschedule_candidate_refresh() {
	wp_clear_scheduled_hook( 'jobswp_refresh_candidates' );
}

/**
 * Fetches every page of the profiles API and stores the result.
 *
 * The index is only replaced once all pages arrive and are stored, so a partial list never replaces a full one.
 *
 * @return bool Whether the index was rebuilt.
 */
function jobswp_refresh_candidate_index() {
	$people = array();
	$page   = 1;

	do {
		$response = wp_remote_get(
			add_query_arg(
				array(
					'page'     => $page,
					'per_page' => 100,
				),
				'https://profiles.wordpress.org/wp-json/wporg-profiles/v1/jobs/open-to-work'
			),
			array( 'timeout' => 10 )
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ) );
		if ( ! is_array( $data ) ) {
			return false;
		}

		foreach ( $data as $person ) {
			if ( ! empty( $person->user_login ) && ! empty( $person->profile_url ) ) {
				// Keyed by login, as the list can shift between two requests.
				$people[ $person->user_login ] = jobswp_prepare_candidate( $person );
			}
		}

		$pages = (int) wp_remote_retrieve_header( $response, 'x-wp-totalpages' );
		if ( $pages > JOBSWP_CANDIDATE_MAX_PAGES ) {
			// Too long to fetch in full, and part of the list is not stored.
			return false;
		}
		++$page;
	} while ( $page <= $pages );

	// An empty list only counts when the API says nobody is listed.
	if ( ! $people && '0' !== (string) wp_remote_retrieve_header( $response, 'x-wp-total' ) ) {
		return false;
	}

	// New keys every time. The old chunks expire on their own, as a search may still be reading them.
	$generation = wp_generate_password( 8, false );
	$chunks     = array_chunk( array_values( $people ), JOBSWP_CANDIDATE_CHUNK_SIZE );
	foreach ( $chunks as $i => $chunk ) {
		if ( ! set_transient( jobswp_candidate_chunk_key( $generation, $i ), $chunk, JOBSWP_CANDIDATE_INDEX_TTL ) ) {
			return false;
		}
	}

	return set_transient(
		'jobswp_candidates_chunks',
		array(
			'generation' => $generation,
			'chunks'     => count( $chunks ),
		),
		JOBSWP_CANDIDATE_INDEX_TTL
	);
}

/**
 * Returns the transient name of one chunk of the index.
 *
 * @param string $generation Which refresh stored it.
 * @param int    $i          Chunk number.
 * @return string
 */
function jobswp_candidate_chunk_key( $generation, $i ) {
	return "jobswp_candidates_{$generation}_{$i}";
}

/**
 * Returns the transient name that marks a refresh as broken.
 *
 * @param string $generation Which refresh stored the index.
 * @return string
 */
function jobswp_candidate_broken_key( $generation ) {
	return "jobswp_candidates_broken_{$generation}";
}

/**
 * Trims a person from the API down to what is shown and searched.
 *
 * @param object $person Person as sent by the profiles API.
 * @return object
 */
function jobswp_prepare_candidate( $person ) {
	$role    = trim( (string) ( $person->current_role ?? '' ) );
	$company = trim( (string) ( $person->current_company ?? '' ) );

	if ( '' === $role && '' === $company && ! empty( $person->positions[0] ) ) {
		$role    = trim( (string) ( $person->positions[0]->role ?? '' ) );
		$company = trim( (string) ( $person->positions[0]->company ?? '' ) );
	}

	$candidate = (object) array(
		'user_login'      => (string) $person->user_login,
		'display_name'    => (string) ( $person->display_name ?? $person->user_login ),
		'profile_url'     => (string) $person->profile_url,
		'current_role'    => $role,
		'current_company' => $company,
		'show_badge'      => ! empty( $person->show_badge ),
	);

	$candidate->search_text = jobswp_normalize_search_text(
		implode( ' ', array( $candidate->display_name, $candidate->user_login, $role, $company ) )
	);

	return $candidate;
}

/**
 * Lowercases text and strips accents, so both sides of a search compare equally.
 *
 * @param string $text Text.
 * @return string
 */
function jobswp_normalize_search_text( $text ) {
	return mb_strtolower( remove_accents( $text ) );
}

/**
 * Whether the candidate index is there to be searched.
 *
 * @return bool
 */
function jobswp_has_candidate_index() {
	$index = get_transient( 'jobswp_candidates_chunks' );

	return false !== $index && false === get_transient( jobswp_candidate_broken_key( $index['generation'] ) );
}

/**
 * Deletes the candidate index.
 */
function jobswp_delete_candidate_index() {
	$index = get_transient( 'jobswp_candidates_chunks' );
	for ( $i = 0; $i < ( $index['chunks'] ?? 0 ); $i++ ) {
		delete_transient( jobswp_candidate_chunk_key( $index['generation'], $i ) );
	}
	if ( isset( $index['generation'] ) ) {
		delete_transient( jobswp_candidate_broken_key( $index['generation'] ) );
	}
	delete_transient( 'jobswp_candidates_chunks' );
}

/**
 * Searches the people who are open to work by name, username, role and company.
 *
 * Every word of the search term has to match.
 *
 * @param string $search   Search term.
 * @param int    $page     Page number (1-based). A page past the end returns the last one.
 * @param int    $per_page Number of results per page.
 * @return array|null Null when there is no index to search, else:
 *     @type array $candidates Array of candidate objects.
 *     @type int   $total      Total number of matches.
 *     @type int   $pages      Total number of pages.
 *     @type int   $page       Page returned.
 */
function jobswp_search_open_to_work_candidates( $search, $page = 1, $per_page = 10 ) {
	$index = get_transient( 'jobswp_candidates_chunks' );
	if ( false === $index ) {
		return null;
	}

	$words   = preg_split( '/\s+/', jobswp_normalize_search_text( $search ), -1, PREG_SPLIT_NO_EMPTY );
	$matches = array();

	for ( $i = 0; $i < $index['chunks']; $i++ ) {
		$chunk = get_transient( jobswp_candidate_chunk_key( $index['generation'], $i ) );
		if ( false === $chunk ) {
			// Part of this index is gone, so stop offering search until the next refresh.
			// Each refresh has its own mark, so a late search of an old one leaves the newer marks alone.
			set_transient( jobswp_candidate_broken_key( $index['generation'] ), 1, JOBSWP_CANDIDATE_INDEX_TTL );
			return null;
		}

		foreach ( $chunk as $person ) {
			foreach ( $words as $word ) {
				if ( ! str_contains( $person->search_text, $word ) ) {
					continue 2;
				}
			}
			$matches[] = $person;
		}
	}

	$per_page = max( 1, (int) $per_page );
	$pages    = (int) ceil( count( $matches ) / $per_page );
	$page     = max( 1, min( (int) $page, $pages ) );

	return array(
		'candidates' => array_slice( $matches, ( $page - 1 ) * $per_page, $per_page ),
		'total'      => count( $matches ),
		'pages'      => $pages,
		'page'       => $page,
	);
}
