<?php
namespace WordPressdotorg\Plugin_Directory\CLI\I18N;

use Exception;
use WP_Error;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;
use WordPressdotorg\Plugin_Directory\CLI\Import;
use WordPressdotorg\Plugin_Directory\Readme\Parser;
use WordPressdotorg\Plugin_Directory\Tools\Filesystem;
use WordPressdotorg\Plugin_Directory\Tools\SVN;

/**
 * Class to handle plugin code imports GlotPress.
 *
 * @package WordPressdotorg\Plugin_Directory\CLI\I18N
 */
class Code_Import extends I18n_Import {

	/**
	 * POT entries removed from the last import because they weren't valid UTF-8.
	 *
	 * @var array
	 */
	private $non_utf8_entries = [
		'count' => 0,
		'files' => [],
	];

	/**
	 * Imports the readme of a specific tag to GlotPress.
	 *
	 * @param string $tag SVN tag of the readme.
	 *
	 * @throws Exception
	 */
	public function import_from_tag( $tag ) {
		if ( ! defined( 'WPORGTRANSLATE_WPCLI' ) ) {
			throw new Exception( 'Missing configuration for WPORGTRANSLATE_WPCLI.' );
		}

		$svn_url = $this->get_plugin_svn_url( $tag );

		$files = SVN::ls( $svn_url );
		if ( ! $files ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI context, callers write the message to STDERR.
			throw new Exception( "Plugin has no files in {$tag}." );
		}

		$tmp_directory    = Filesystem::temp_directory( $this->plugin . '-code-' . $tag );
		$export_directory = $tmp_directory . '/export';
		$branch           = ( 'trunk' === $tag ) ? 'dev' : 'stable';
		$plugin_post      = Plugin_Directory::get_plugin_post( $this->plugin );

		// With trunk as the stable tag, the stable branch isn't imported anymore, so its problems would never clear.
		if ( 'trunk' === $plugin_post->stable_tag ) {
			self::save_author_warnings( $plugin_post->ID, 'stable', array() );
		}

		$res = SVN::export( $svn_url, $export_directory, [ 'ignore-externals' ] );
		if ( ! $res['result'] ) {
			throw new Exception( 'Plugin export failed.' );
		}

		$valid = $this->is_plugin_valid( $export_directory );
		if ( is_wp_error( $valid ) ) {
			$warnings = array();
			foreach ( $valid->get_error_codes() as $code ) {
				$warnings[ $code ] = array(
					'branch'   => $branch,
					'tag'      => $tag,
					'requires' => $valid->get_error_data( $code ),
				);
			}
			self::save_author_warnings( $plugin_post->ID, $branch, $warnings );

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI context, callers write the message to STDERR.
			throw new Exception( 'Plugin is not compatible with language packs: ' . $valid->get_error_message() );
		}

		$pot_file = "{$tmp_directory}/{$this->plugin}-code.pot";

		$cmd = sprintf(
			'%s i18n make-pot %s %s --slug=%s --ignore-domain --skip-audit',
			WPORGTRANSLATE_WPCLI,
			escapeshellarg( $export_directory ),
			escapeshellarg( $pot_file ),
			escapeshellarg( $this->plugin )
		);

		exec( $cmd, $output, $return_code );

		if ( 0 !== $return_code || ! file_exists( $pot_file ) ) {
			throw new Exception( "POT file couldn't be created." );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local temp file.
		$pot = file_get_contents( $pot_file );
		if ( false === $pot ) {
			throw new Exception( "POT file couldn't be read." );
		}

		$stripped = self::strip_non_utf8_entries( $pot );
		if ( $stripped['pot'] !== $pot ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local temp file.
			$written = file_put_contents( $pot_file, $stripped['pot'] );
			if ( strlen( $stripped['pot'] ) !== $written ) {
				throw new Exception( "POT file couldn't be written." );
			}
		}

		$this->non_utf8_entries = [
			'count' => $stripped['count'],
			'files' => $stripped['files'],
		];

		$result = $this->set_glotpress_for_plugin( $this->plugin, 'code' );
		if ( is_wp_error( $result ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- CLI context, callers write the message to STDERR.
			throw new Exception( $result->get_error_message() );
		}

		$this->import_pot_to_glotpress_project( $this->plugin, $branch, $pot_file );

		$warnings = array();
		if ( $stripped['count'] ) {
			$warnings['non_utf8_strings'] = array(
				'branch' => $branch,
				'tag'    => $tag,
				'count'  => $stripped['count'],
				'files'  => $stripped['files'],
			);
		}
		self::save_author_warnings( $plugin_post->ID, $branch, $warnings );

		// Import translations on initial import.
		if ( 'created' === $result ) {
			$plugin_owner_user_id = Plugin_Directory::get_plugin_post( $this->plugin )->post_author ?? 0;

			$this->import_translations_to_glotpress_project( $export_directory, $this->plugin, $branch, $plugin_owner_user_id );
		}
	}

	/**
	 * Returns the POT entries removed from the last import because they weren't valid UTF-8.
	 *
	 * @return array {
	 *     @type int      $count Number of entries removed.
	 *     @type string[] $files Source files the removed entries came from.
	 * }
	 */
	public function get_non_utf8_entries(): array {
		return $this->non_utf8_entries;
	}

	/**
	 * Stores the problems with a branch's code import that the plugin author can fix, replacing that branch's previous ones.
	 *
	 * They're kept apart from the import warnings, which every plugin import overwrites,
	 * so they stay on the plugin page until an import of the same branch succeeds.
	 *
	 * @param int    $post_id  Plugin post ID.
	 * @param string $branch   GlotPress branch, stable or dev.
	 * @param array  $warnings Problems found, as error code => error data. Empty when the import succeeded.
	 */
	public static function save_author_warnings( int $post_id, string $branch, array $warnings ): void {
		$all_warnings = get_post_meta( $post_id, '_i18n_import_warnings', true );
		if ( ! $all_warnings ) {
			$all_warnings = array();
		}

		$all_warnings[ $branch ] = $warnings;
		$all_warnings            = array_filter( $all_warnings );

		if ( $all_warnings ) {
			update_post_meta( $post_id, '_i18n_import_warnings', $all_warnings );
		} else {
			delete_post_meta( $post_id, '_i18n_import_warnings' );
		}
	}

	/**
	 * Removes the strings that aren't valid UTF-8 from make-pot output, and the comment lines that aren't.
	 *
	 * GlotPress can't import either. Strings aren't converted, because converted originals
	 * wouldn't match the strings the plugin looks up at runtime. The header is always kept.
	 *
	 * @param string $pot POT file contents, with entries separated by blank lines.
	 * @return array {
	 *     @type string   $pot   POT file contents without the invalid entries and comment lines.
	 *     @type int      $count Number of entries removed.
	 *     @type string[] $files Source files the removed entries came from.
	 * }
	 */
	public static function strip_non_utf8_entries( string $pot ): array {
		if ( mb_check_encoding( $pot, 'UTF-8' ) ) {
			return [
				'pot'   => $pot,
				'count' => 0,
				'files' => [],
			];
		}

		$entries = explode( "\n\n", rtrim( $pot, "\n" ) );
		$kept    = [ array_shift( $entries ) ];
		$count   = 0;
		$files   = [];

		foreach ( $entries as $entry ) {
			if ( mb_check_encoding( $entry, 'UTF-8' ) ) {
				$kept[] = $entry;
				continue;
			}

			$lines = explode( "\n", $entry );
			$valid = array_filter( $lines, static fn( string $line ): bool => mb_check_encoding( $line, 'UTF-8' ) );

			// Only comment lines are invalid: keep the string without them.
			if ( ! preg_grep( '/^[^#]/', array_diff_key( $lines, $valid ) ) ) {
				$kept[] = implode( "\n", $valid );
				continue;
			}

			++$count;

			preg_match_all( '/^#: (.+)$/m', $entry, $references );
			foreach ( $references[1] as $line ) {
				foreach ( explode( ' ', $line ) as $reference ) {
					$files[] = preg_replace( '/:\d+$/', '', $reference );
				}
			}
		}

		return [
			'pot'   => implode( "\n\n", $kept ) . "\n",
			'count' => $count,
			'files' => array_values( array_unique( $files ) ),
		];
	}

	/**
	 * Checks if a plugin has the correct text domain declarations.
	 *
	 * @todo This can be removed/changed if WordPress 4.6 is released.
	 *
	 * @param string $export_directory
	 * @return true|\WP_Error True if valid, WP_Error in case of failures.
	 */
	private function is_plugin_valid( $export_directory ) {
		$readme   = new Parser( Import::find_readme_file( $export_directory ) );
		$requires = $readme->requires;

		// Prefer requires field from the plugin headers if set.
		$headers = Import::find_plugin_headers( $export_directory );
		if ( ! empty( $headers->RequiresWP ) && preg_match( '!^[\d.]{3,}$!', $headers->RequiresWP ) ) {
			$requires = $headers->RequiresWP;
		}

		// Whether plugin files should be checked for valid text domain setup.
		if ( empty( $requires ) || version_compare( $requires, '4.6', '<' ) ) {
			$error                = new WP_Error();
			$esc_export_directory = escapeshellarg( $export_directory );

			// Check for a plugin text domain declaration and loading, grep recursively, not necessarily in plugin.php.
			$has_textdomain_header      = shell_exec( 'grep -r -i --include "*.php" "Text Domain:" ' . $esc_export_directory );
			$has_load_plugin_textdomain = shell_exec( 'grep -r --include "*.php" "\bload_plugin_textdomain\b" ' . $esc_export_directory );

			if ( $has_textdomain_header ) {
				$has_slug_as_textdomain_header = shell_exec( 'grep -r -i --include "*.php" "Text Domain:[[:blank:]]*' . trim( escapeshellarg( $this->plugin ), '\'' ) . '" ' . $esc_export_directory );

				if ( ! $has_slug_as_textdomain_header ) {
					$error->add( 'wrong_textdomain', 'Requires WordPress ' . ( $requires ? $requires : 'n/a' ) . '; wrong text domain in header, expected `' . $this->plugin . '`.', $requires );
				}
			} else {
				$error->add( 'missing_textdomain', 'Requires WordPress ' . ( $requires ? $requires : 'n/a' ) . '; missing text domain in header.', $requires );
			}

			if ( ! $has_load_plugin_textdomain ) {
				$error->add( 'missing_load_plugin_textdomain', 'Requires WordPress ' . ( $requires ? $requires : 'n/a' ) . '; missing load_plugin_textdomain() call.', $requires );
			}

			if ( $error->get_error_codes() ) {
				return $error;
			}
		}

		return true;
	}
}
