<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Bootstrap file with stubs.
/**
 * PHPUnit bootstrap file. The tests need neither WordPress nor GlotPress, only the few parts stubbed here.
 *
 * @package wporg-gp-customizations
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Universal.Files.SeparateFunctionsFromOO.Mixed, WordPress.PHP.DiscouragedPHPFunctions, WordPress.WP.AlternativeFunctions -- Stubs.

define( 'POT_SVN_USER', 'user' );
define( 'POT_SVN_PASS', 'pass' );

/**
 * Stub of the WP-CLI base class for commands.
 */
class WP_CLI_Command {}

/**
 * Stub of WP-CLI which records the output.
 */
class WP_CLI {

	/**
	 * The output, as pairs of type and message.
	 *
	 * @var array
	 */
	public static $output = [];

	/**
	 * Records output of any type.
	 *
	 * @param string $type      Name of the method.
	 * @param array  $arguments Arguments of the method.
	 */
	public static function __callStatic( $type, $arguments ) {
		self::$output[] = [ $type, $arguments[0] ];
	}
}

/**
 * Stub of the WordPress error class.
 */
class WP_Error {

	/**
	 * Data of the error.
	 *
	 * @var mixed
	 */
	private $data;

	/**
	 * Constructor.
	 *
	 * @param string|int $code    Error code.
	 * @param string     $message Error message.
	 * @param mixed      $data    Error data.
	 */
	public function __construct( $code, $message, $data ) {
		$this->data = $data;
	}

	/**
	 * Retrieves the data of the error.
	 *
	 * @return mixed Error data.
	 */
	public function get_error_data() {
		return $this->data;
	}
}

/**
 * Stub of the WordPress function.
 *
 * @param string $directory The directory to create.
 * @return bool Whether it exists.
 */
function wp_mkdir_p( $directory ) {
	return is_dir( $directory ) || mkdir( $directory, 0777, true );
}

/**
 * Stub of the WordPress function.
 *
 * @param mixed $thing The variable to check.
 * @return bool Whether it is an error.
 */
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

// Put the stand-in for SVN first in the path, and make sure that it is what runs, so that no test reaches a server.
$bin_directory = sys_get_temp_dir() . '/' . uniqid( 'fake-svn-', true );
mkdir( $bin_directory );
copy( __DIR__ . '/fake-svn.sh', "{$bin_directory}/svn" );
chmod( "{$bin_directory}/svn", 0755 );
putenv( "PATH={$bin_directory}:" . getenv( 'PATH' ) );

if ( "{$bin_directory}/svn" !== exec( 'command -v svn' ) ) {
	echo "The stand-in for SVN can't be used.\n";
	exit( 1 );
}

register_shutdown_function( fn() => exec( 'rm -rf ' . escapeshellarg( $bin_directory ) ) );

require_once dirname( __DIR__ ) . '/inc/cli/class-language-pack.php';
