<?php
/**
 * Tests for the yearly translation numbers of the stats command.
 *
 * @package wporg-gp-customizations
 */

use PHPUnit\Framework\TestCase;
use WordPressdotorg\GlotPress\Customizations\CLI\Stats;

/**
 * Tests the tables with the translations by year and with the most active translators.
 *
 * @covers \WordPressdotorg\GlotPress\Customizations\CLI\Stats
 */
class Test_Yearly_Totals extends TestCase {

	/**
	 * Name of the option with the stored totals.
	 */
	private const OPTION = 'wporg_translate_yearly_totals';

	/**
	 * The current year.
	 *
	 * @var int
	 */
	private $year;

	/**
	 * Adds translations to the current year and to three years before it. The oldest year starts in February.
	 */
	protected function setUp(): void {
		$this->year = (int) gmdate( 'Y' );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- There is no WordPress here.
		$GLOBALS['wpdb']               = new Stats_Test_DB();
		$GLOBALS['stats_test_options'] = array();

		$this->add( $this->year - 3, '02-17', array( 1, 1, 2 ) );
		$this->add( $this->year - 2, '01-01', array( 1, 2, 2, 2, null, null, 0 ) );
		$this->add( $this->year - 1, '01-01', array( 3 ) );
		$this->add( $this->year - 1, '12-31', array( 3, 4, 99, 99, 99 ) );
		$this->add( $this->year, '01-01', array( 5, 5 ) );
	}

	/**
	 * Adds translations.
	 *
	 * @param int    $year  Year.
	 * @param string $day   Month and day.
	 * @param array  $users The user of each translation.
	 */
	private function add( int $year, string $day, array $users ): void {
		$insert = $GLOBALS['wpdb']->pdo->prepare( 'INSERT INTO translations ( user_id, date_added ) VALUES ( ?, ? )' );
		foreach ( $users as $user ) {
			$insert->execute( array( $user, "{$year}-{$day} 10:00:00" ) );
		}
	}

	/**
	 * Runs both sections as a new process would.
	 *
	 * @return array The rows of the first table by year, and the rows of the second one.
	 */
	private function run_stats(): array {
		$GLOBALS['wpdb']->queries = array();

		$stats = new Stats();
		$class = new ReflectionClass( $stats );
		$class->getProperty( 'number_of_years' )->setValue( $stats, 4 );
		$class->getMethod( 'print_total_translations_translators_by_year' )->invoke( $stats );
		$class->getMethod( 'print_most_active_translators' )->invoke( $stats );

		preg_match_all( '/^(\d{4}) \t\t +([\d,]+) \t\t\t +([\d,]+) \t +([\d,]+)$/m', $class->getProperty( 'translations_translators_by_year' )->getValue( $stats ), $totals, PREG_SET_ORDER );
		preg_match_all( '/^(\d{4}) \t  ([\d,]+)  \t (\w+)$/m', $class->getProperty( 'most_active_translators' )->getValue( $stats ), $active, PREG_SET_ORDER );

		return array(
			array_column( array_map( fn( $row ) => array( $row[1], "$row[2] $row[3] $row[4]" ), $totals ), 1, 0 ),
			array_map( fn( $row ) => "$row[1] $row[2] $row[3]", $active ),
		);
	}

	/**
	 * Lists the years whose translations were counted in the last run, by the first ID of the range.
	 *
	 * @return int[] First IDs.
	 */
	private function counted_ranges(): array {
		$ranges = array();
		foreach ( $GLOBALS['wpdb']->queries as $query ) {
			if ( preg_match( '/id BETWEEN (\d+) AND/', $query, $match ) ) {
				$ranges[] = (int) $match[1];
			}
		}
		sort( $ranges );

		return $ranges;
	}

	/**
	 * Every year has its own numbers, not only the current one.
	 */
	public function test_every_year_is_counted(): void {
		list( $totals, $active ) = $this->run_stats();

		$this->assertSame(
			array(
				$this->year     => '2 1 1',
				$this->year - 1 => '6 3 2',
				$this->year - 2 => '7 3 1',
				$this->year - 3 => '3 2 1',
			),
			$totals
		);

		// Translations without a user and with a deleted user are left out.
		$this->assertSame(
			array(
				"{$this->year} 2 user5",
				( $this->year - 1 ) . ' 2 user3',
				( $this->year - 1 ) . ' 1 user4',
				( $this->year - 2 ) . ' 3 user2',
				( $this->year - 2 ) . ' 1 user1',
				( $this->year - 3 ) . ' 2 user1',
				( $this->year - 3 ) . ' 1 user2',
			),
			$active
		);
	}

	/**
	 * Both sections share the queries, and later runs count the current year and one past year.
	 */
	public function test_later_runs_count_the_current_year_and_the_oldest_count(): void {
		$first = $this->run_stats();
		$this->assertSame( array( 1, 4, 11, 17 ), $this->counted_ranges() );

		$GLOBALS['stats_test_options'][ self::OPTION ]['counted_at'][ $this->year - 2 ] = 1000;

		$this->assertSame( $first, $this->run_stats() );
		$this->assertSame( array( 4, 17 ), $this->counted_ranges() );
	}

	/**
	 * Translations deleted from past years show up once each year had its turn.
	 */
	public function test_changes_in_past_years_show_up(): void {
		$this->run_stats();
		foreach ( array( 3, 2, 1 ) as $age ) {
			$GLOBALS['stats_test_options'][ self::OPTION ]['counted_at'][ $this->year - $age ] = 1000 - $age;
		}
		$GLOBALS['wpdb']->pdo->exec( 'DELETE FROM translations WHERE id IN ( 1, 16 )' );

		$this->assertSame( '2 2 0', $this->run_stats()[0][ $this->year - 3 ] );
		$this->assertSame( '6 3 2', $this->run_stats()[0][ $this->year - 1 ] );
		$this->assertSame( '5 3 2', $this->run_stats()[0][ $this->year - 1 ] );
	}

	/**
	 * Missing years are counted, and data from another version is ignored.
	 */
	public function test_partial_and_outdated_data(): void {
		$expected = $this->run_stats();

		unset( $GLOBALS['stats_test_options'][ self::OPTION ]['years'][ $this->year - 1 ] );
		$this->assertSame( $expected, $this->run_stats() );
		$this->assertSame( array( 11, 17 ), $this->counted_ranges() );

		$GLOBALS['stats_test_options'][ self::OPTION ]['version'] = 0;
		$GLOBALS['stats_test_options'][ self::OPTION ]['years']   = array( $this->year - 1 => 'other' );
		$this->assertSame( $expected, $this->run_stats() );
		$this->assertSame( array( 1, 4, 11, 17 ), $this->counted_ranges() );
	}

	/**
	 * A failed query neither replaces stored numbers nor gets stored as zero.
	 *
	 * @dataProvider data_failing_queries
	 *
	 * @param string $query Part of the queries that fail.
	 */
	public function test_failed_queries_are_not_stored( string $query ): void {
		$GLOBALS['wpdb']->fail_on = $query;
		$this->assertSame( '0 0 0', $this->run_stats()[0][ $this->year - 1 ] );
		$this->assertArrayNotHasKey( $this->year - 1, $GLOBALS['stats_test_options'][ self::OPTION ]['years'] ?? array() );

		$GLOBALS['wpdb']->fail_on = '';
		$expected                 = $this->run_stats();
		$stored                   = $GLOBALS['stats_test_options'];

		$GLOBALS['wpdb']->fail_on = $query;
		$this->assertSame( $expected[0][ $this->year - 1 ], $this->run_stats()[0][ $this->year - 1 ] );
		$this->assertSame( $stored, $GLOBALS['stats_test_options'] );
	}

	/**
	 * Data for test_failed_queries_are_not_stored().
	 *
	 * @return array[]
	 */
	public function data_failing_queries(): array {
		return array(
			'first ID' => array( 'MIN(id)' ),
			'count'    => array( 'GROUP BY user_id' ),
		);
	}

	/**
	 * Early on January 1st there may be no translation yet. The past year then ends with the last translation.
	 */
	public function test_current_year_without_translations(): void {
		$GLOBALS['wpdb']->pdo->exec( "DELETE FROM translations WHERE date_added >= '{$this->year}'" );

		$totals = $this->run_stats()[0];
		$this->assertSame( '0 0 0', $totals[ $this->year ] );
		$this->assertSame( '6 3 2', $totals[ $this->year - 1 ] );
	}
}
