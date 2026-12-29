<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Bootstrap file with stubs.
/**
 * PHPUnit bootstrap file. The tests run without WordPress. The queries run on an SQLite database in memory.
 *
 * @package wporg-gp-customizations
 */

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.DB.RestrictedClasses -- Stubs.

define( 'WP_PLUGIN_DIR', __DIR__ . '/plugins' );
define( 'ARRAY_A', 'ARRAY_A' );

/**
 * Stand-in for the WordPress database class.
 */
class Stats_Test_DB {

	/**
	 * Name of the translations table.
	 *
	 * @var string
	 */
	public $gp_translations = 'translations';

	/**
	 * Error of the last query.
	 *
	 * @var string
	 */
	public $last_error = '';

	/**
	 * The queries so far.
	 *
	 * @var string[]
	 */
	public $queries = array();

	/**
	 * Queries which contain this text fail.
	 *
	 * @var string
	 */
	public $fail_on = '';

	/**
	 * The database.
	 *
	 * @var PDO
	 */
	public $pdo;

	/**
	 * Creates the table.
	 */
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:', null, null, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$this->pdo->exec( 'CREATE TABLE translations ( id INTEGER PRIMARY KEY, user_id INTEGER, date_added TEXT )' );
	}

	/**
	 * Fills in the placeholders of a query.
	 *
	 * @param string $query   Query with placeholders.
	 * @param mixed  ...$args Values.
	 * @return string Query.
	 */
	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
	}

	/**
	 * Runs a query.
	 *
	 * @param string $query The query.
	 * @return array[] Rows. Empty if the query fails, as in WordPress.
	 */
	public function get_results( $query ) {
		$this->queries[]  = $query;
		$this->last_error = '';

		if ( '' !== $this->fail_on && str_contains( $query, $this->fail_on ) ) {
			$this->last_error = 'Query execution was interrupted';
			return array();
		}

		return $this->pdo->query( $query )->fetchAll( PDO::FETCH_ASSOC );
	}

	/**
	 * Runs a query for a single value.
	 *
	 * @param string $query The query.
	 * @return mixed Value, or null.
	 */
	public function get_var( $query ) {
		$rows = $this->get_results( $query );

		return $rows ? reset( $rows[0] ) : null;
	}
}

/**
 * Stub of the WordPress function.
 *
 * @param string $option Name of the option.
 * @return mixed Value, or false.
 */
function get_option( $option ) {
	return $GLOBALS['stats_test_options'][ $option ] ?? false;
}

/**
 * Stub of the WordPress function.
 *
 * @param string $option Name of the option.
 * @param mixed  $value  Value.
 */
function update_option( $option, $value ) {
	$GLOBALS['stats_test_options'][ $option ] = $value;
}

/**
 * Stub of the WordPress function.
 *
 * @param float $number The number.
 * @return string Formatted number.
 */
function number_format_i18n( $number ) {
	return number_format( (float) $number );
}

/**
 * Stub of the WordPress function. User 99 doesn't exist.
 *
 * @param string $field The field.
 * @param int    $id    ID of the user.
 * @return object|false User, or false.
 */
function get_user_by( $field, $id ) {
	return 99 === (int) $id ? false : (object) array( 'user_login' => "user{$id}" );
}

require_once dirname( __DIR__, 2 ) . '/inc/cli/class-stats.php';
