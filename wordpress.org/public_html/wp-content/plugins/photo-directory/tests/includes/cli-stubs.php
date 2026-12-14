<?php
/**
 * Minimal WP-CLI test doubles, loaded only in isolated CLI tests.
 *
 * @package WordPressdotorg\Photo_Directory
 */

// These isolated doubles mirror WP-CLI's classes and functions in one fixture.
// phpcs:disable Universal.Namespaces, Generic.Files.OneObjectStructurePerFile, Universal.Files.SeparateFunctionsFromOO
// Unused parameters preserve the WP-CLI interfaces exercised by the command.
// phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter

namespace {
	/** Base class for commands. */
	class WP_CLI_Command {}

	/** Replaces terminal interaction while leaving command behavior intact. */
	class WP_CLI {
		/**
		 * Callback run when confirmation is requested.
		 *
		 * @var callable
		 */
		public static $on_confirm;

		/**
		 * Preview rows.
		 *
		 * @var array
		 */
		public static $preview = [];

		/**
		 * Reported warnings.
		 *
		 * @var string[]
		 */
		public static $warnings = [];

		/**
		 * Success messages.
		 *
		 * @var string[]
		 */
		public static $successes = [];

		/**
		 * Informational messages.
		 *
		 * @var string[]
		 */
		public static $logs = [];

		/**
		 * Registers no commands in the unit test process.
		 *
		 * @param string $name Command name.
		 * @param string $command_class Command class.
		 */
		public static function add_command( $name, $command_class ) {}

		/**
		 * Captures informational terminal output.
		 *
		 * @param string $message Message.
		 */
		public static function log( $message ) {
			self::$logs[] = $message;
		}

		/**
		 * Simulates confirmation after any concurrent edit.
		 *
		 * @param string $question Confirmation prompt.
		 * @param array  $args Command flags.
		 */
		public static function confirm( $question, $args ) {
			call_user_func( self::$on_confirm );
		}

		/**
		 * Captures warnings.
		 *
		 * @param string $message Warning.
		 */
		public static function warning( $message ) {
			self::$warnings[] = $message;
		}

		/**
		 * Captures success messages.
		 *
		 * @param string $message Success message.
		 */
		public static function success( $message ) {
			self::$successes[] = $message;
		}

		/**
		 * Stops execution without exiting PHPUnit.
		 *
		 * @param string $message Error message.
		 * @throws \RuntimeException When the command fails.
		 */
		public static function error( $message ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Captured terminal output, not HTML.
			throw new \RuntimeException( $message );
		}
	}
}

namespace WP_CLI\Fetchers {
	/** Resolves a real WordPress user for the command. */
	class User {
		/**
		 * Retrieves the user by ID.
		 *
		 * @param string $id User ID.
		 * @return \WP_User|false
		 */
		public function get_check( $id ) {
			return get_user_by( 'id', $id );
		}
	}
}

namespace WP_CLI\Utils {
	/**
	 * Reads a command flag.
	 *
	 * @param array  $args Command flags.
	 * @param string $name Flag name.
	 * @param mixed  $fallback Default value.
	 * @return mixed
	 */
	function get_flag_value( $args, $name, $fallback ) {
		return $args[ $name ] ?? $fallback;
	}

	/**
	 * Captures the preview instead of printing a table.
	 *
	 * @param string $format Output format.
	 * @param array  $items Preview rows.
	 * @param array  $fields Column names.
	 */
	function format_items( $format, $items, $fields ) {
		\WP_CLI::$preview = $items;
	}
}
