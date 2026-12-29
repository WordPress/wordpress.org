<?php
/**
 * Tests for searching the people who are open to work.
 *
 * @package jobswp
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the candidate index and `jobswp_search_open_to_work_candidates()`.
 */
#[Group( 'jobswp' )]
class Candidate_Search_Test extends TestCase {

	/**
	 * Pages the fake profiles API serves, each a list of people.
	 *
	 * @var array[]
	 */
	private array $pages = array();

	/**
	 * Page number the fake profiles API fails on. 0 for none.
	 *
	 * @var int
	 */
	private int $failing_page = 0;

	/**
	 * Page count the fake profiles API reports. 0 for the real one.
	 *
	 * @var int
	 */
	private int $total_pages = 0;

	/**
	 * Fakes the profiles API.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		jobswp_delete_candidate_index();
		$this->pages        = array(
			array(
				$this->person( 'jane', 'Jane Doe', 'WordPress Developer', 'Acme' ),
				$this->person( 'jose', 'José García', 'UX Designer', '' ),
			),
			array(
				$this->person(
					'sam',
					'Sam Lee',
					'',
					'',
					array(
						array(
							'role'    => 'Content Writer',
							'company' => 'Inkwell',
						),
					)
				),
				$this->person( 'kim', 'Kim Park', '', '' ),
			),
		);
		$this->failing_page = 0;
		$this->total_pages  = 0;

		add_filter( 'pre_http_request', array( $this, 'respond' ), 10, 3 );
	}

	/**
	 * Removes the fake API and the index.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'respond' ) );
		jobswp_delete_candidate_index();

		parent::tearDown();
	}

	/**
	 * Builds a person in the shape the profiles API sends.
	 *
	 * @param string $login     Username.
	 * @param string $name      Display name.
	 * @param string $role      Current role.
	 * @param string $company   Current company.
	 * @param array  $positions Past and present positions.
	 * @return array
	 */
	private function person( string $login, string $name, string $role, string $company, array $positions = array() ): array {
		return array(
			'user_login'      => $login,
			'display_name'    => $name,
			'profile_url'     => "https://profiles.wordpress.org/$login/",
			'current_role'    => $role,
			'current_company' => $company,
			'positions'       => $positions,
			'show_badge'      => true,
		);
	}

	/**
	 * Answers requests to the profiles API.
	 *
	 * @param mixed  $response Short-circuit value.
	 * @param array  $args     Request arguments.
	 * @param string $url      Request URL.
	 * @return array
	 */
	public function respond( $response, $args, $url ): array {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$page = (int) ( $query['page'] ?? 1 );

		return array(
			'headers'  => array(
				'x-wp-total'      => array_sum( array_map( 'count', $this->pages ) ),
				'x-wp-totalpages' => $this->total_pages ? $this->total_pages : count( $this->pages ),
			),
			'body'     => wp_json_encode( $this->pages[ $page - 1 ] ?? array() ),
			'response' => array( 'code' => $page === $this->failing_page ? 500 : 200 ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Returns the usernames a search finds.
	 *
	 * @param string $search Search term.
	 * @return string[]
	 */
	private function logins( string $search ): array {
		$result = jobswp_search_open_to_work_candidates( $search );

		return wp_list_pluck( $result['candidates'], 'user_login' );
	}

	/**
	 * Search is unavailable until the index has been built.
	 *
	 * @return void
	 */
	public function test_search_returns_null_without_an_index(): void {
		$this->assertFalse( jobswp_has_candidate_index() );
		$this->assertNull( jobswp_search_open_to_work_candidates( 'developer' ) );
	}

	/**
	 * Every API page ends up in the index.
	 *
	 * @return void
	 */
	public function test_search_covers_every_api_page(): void {
		$this->assertTrue( jobswp_refresh_candidate_index() );

		$this->assertSame( array( 'jane' ), $this->logins( 'developer' ) );
		$this->assertSame( array( 'sam' ), $this->logins( 'writer' ) );
	}

	/**
	 * Name, username and company are searched, ignoring case and accents.
	 *
	 * @return void
	 */
	public function test_search_matches_name_username_and_company_ignoring_case_and_accents(): void {
		jobswp_refresh_candidate_index();

		$this->assertSame( array( 'jose' ), $this->logins( 'jose garcia' ) );
		$this->assertSame( array( 'kim' ), $this->logins( 'KIM' ) );
		$this->assertSame( array( 'jane' ), $this->logins( 'acme' ) );
	}

	/**
	 * All words have to match.
	 *
	 * @return void
	 */
	public function test_search_requires_every_word(): void {
		jobswp_refresh_candidate_index();

		$this->assertSame( array( 'jane' ), $this->logins( 'developer acme' ) );
		$this->assertSame( array(), $this->logins( 'designer acme' ) );
	}

	/**
	 * Results are paginated, and a page past the end shows the last one.
	 *
	 * @return void
	 */
	public function test_search_paginates_results(): void {
		jobswp_refresh_candidate_index();

		$result = jobswp_search_open_to_work_candidates( 'e', 2, 1 );
		$this->assertSame( 2, $result['page'] );
		$this->assertSame( $result['total'], $result['pages'] );
		$this->assertCount( 1, $result['candidates'] );

		$last = jobswp_search_open_to_work_candidates( 'e', 99, 1 );
		$this->assertSame( $last['pages'], $last['page'] );
		$this->assertCount( 1, $last['candidates'] );
	}

	/**
	 * A failed API page leaves the previous index alone.
	 *
	 * @return void
	 */
	public function test_failed_refresh_keeps_the_previous_index(): void {
		jobswp_refresh_candidate_index();

		$this->pages        = array(
			array( $this->person( 'new', 'New Person', 'Developer', '' ) ),
			array( $this->person( 'other', 'Other Person', 'Developer', '' ) ),
		);
		$this->failing_page = 2;

		$this->assertFalse( jobswp_refresh_candidate_index() );
		$this->assertSame( array( 'jane' ), $this->logins( 'developer' ) );
	}

	/**
	 * When nobody is open to work any more, the old people are dropped.
	 *
	 * @return void
	 */
	public function test_empty_directory_clears_the_index(): void {
		jobswp_refresh_candidate_index();

		$this->pages = array( array() );

		$this->assertTrue( jobswp_refresh_candidate_index() );
		$this->assertSame( array(), $this->logins( 'developer' ) );
	}

	/**
	 * A refresh that cannot store every chunk leaves the previous index alone.
	 *
	 * @return void
	 */
	public function test_failed_write_keeps_the_previous_index(): void {
		jobswp_refresh_candidate_index();

		$this->pages = array( array( $this->person( 'new', 'New Person', 'Developer', '' ) ) );

		// An empty query makes the insert of the first chunk fail.
		$fail = static function ( $query ) {
			return preg_match( "/^\s*INSERT .*'_transient_jobswp_candidates_[a-z0-9]+_0'/is", $query ) ? '' : $query;
		};
		add_filter( 'query', $fail );
		$stored = jobswp_refresh_candidate_index();
		remove_filter( 'query', $fail );

		$this->assertFalse( $stored );
		$this->assertSame( array( 'jane' ), $this->logins( 'developer' ) );
	}

	/**
	 * A refresh does not overwrite the chunks a search may still be reading.
	 *
	 * @return void
	 */
	public function test_refresh_leaves_the_previous_chunks_in_place(): void {
		jobswp_refresh_candidate_index();
		$old = get_transient( 'jobswp_candidates_chunks' );

		$this->pages = array( array( $this->person( 'new', 'New Person', 'Developer', '' ) ) );
		jobswp_refresh_candidate_index();

		$chunk = get_transient( jobswp_candidate_chunk_key( $old['generation'], 0 ) );
		$this->assertSame( 'jane', $chunk[0]->user_login );
		$this->assertSame( array( 'new' ), $this->logins( 'developer' ) );
	}

	/**
	 * An index with a missing chunk stops being offered.
	 *
	 * @return void
	 */
	public function test_missing_chunk_withdraws_the_index(): void {
		jobswp_refresh_candidate_index();
		$index = get_transient( 'jobswp_candidates_chunks' );
		delete_transient( jobswp_candidate_chunk_key( $index['generation'], 0 ) );

		$this->assertNull( jobswp_search_open_to_work_candidates( 'developer' ) );
		$this->assertFalse( jobswp_has_candidate_index() );
	}

	/**
	 * A search that loses an old chunk does not withdraw the index a refresh just published.
	 *
	 * @return void
	 */
	public function test_missing_old_chunk_keeps_the_newer_index(): void {
		jobswp_refresh_candidate_index();
		$old  = get_transient( 'jobswp_candidates_chunks' );
		$hook = 'pre_transient_' . jobswp_candidate_chunk_key( $old['generation'], 0 );

		// A refresh finishes while the search is reading, and the old chunk is gone.
		$refresh = function () {
			$this->pages = array( array( $this->person( 'new', 'New Person', 'Developer', '' ) ) );
			jobswp_refresh_candidate_index();

			return false;
		};
		delete_transient( jobswp_candidate_chunk_key( $old['generation'], 0 ) );
		add_filter( $hook, $refresh );
		$result = jobswp_search_open_to_work_candidates( 'developer' );
		remove_filter( $hook, $refresh );

		$this->assertNull( $result );
		$this->assertTrue( jobswp_has_candidate_index() );
		$this->assertSame( array( 'new' ), $this->logins( 'developer' ) );
	}

	/**
	 * A late failure of an old index does not bring back a newer one that is also broken.
	 *
	 * @return void
	 */
	public function test_late_old_failure_keeps_the_newer_index_withdrawn(): void {
		jobswp_refresh_candidate_index();
		$old  = get_transient( 'jobswp_candidates_chunks' );
		$hook = 'pre_transient_' . jobswp_candidate_chunk_key( $old['generation'], 0 );

		// While the search is reading, a refresh finishes and another search finds its chunk gone.
		$refresh = function () {
			jobswp_refresh_candidate_index();
			$new = get_transient( 'jobswp_candidates_chunks' );
			delete_transient( jobswp_candidate_chunk_key( $new['generation'], 0 ) );
			jobswp_search_open_to_work_candidates( 'developer' );

			return false;
		};
		delete_transient( jobswp_candidate_chunk_key( $old['generation'], 0 ) );
		add_filter( $hook, $refresh );
		jobswp_search_open_to_work_candidates( 'developer' );
		remove_filter( $hook, $refresh );

		$this->assertFalse( jobswp_has_candidate_index() );
	}

	/**
	 * A list too long to fetch in full is not indexed in part.
	 *
	 * @return void
	 */
	public function test_too_many_pages_keeps_the_previous_index(): void {
		jobswp_refresh_candidate_index();

		$this->pages       = array( array( $this->person( 'new', 'New Person', 'Developer', '' ) ) );
		$this->total_pages = 201;

		$this->assertFalse( jobswp_refresh_candidate_index() );
		$this->assertSame( array( 'jane' ), $this->logins( 'developer' ) );
	}

	/**
	 * The index is refreshed by an hourly cron event.
	 *
	 * @return void
	 */
	public function test_refresh_is_scheduled_hourly(): void {
		jobswp_schedule_candidate_refresh();

		$this->assertSame( 'hourly', wp_get_schedule( 'jobswp_refresh_candidates' ) );
		$this->assertNotFalse( has_action( 'jobswp_refresh_candidates', 'jobswp_refresh_candidate_index' ) );
	}
}
