<?php
/**
 * Settings FreeScout keeps in `.env`.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Services;

use App\Http\Controllers\SettingsController;

/**
 * Finds the settings that FreeScout saves to `.env` rather than to its options.
 *
 * The server's `.env` is read-only, so saving one fails the whole section. They're shown read-only, and not saved.
 */
final class EnvSettings {

	/**
	 * The settings of a Manage » Settings section that FreeScout saves to `.env`, core's and modules'.
	 *
	 * @param string $section Section, like `general`.
	 * @return string[] Their names, like `timezone`.
	 */
	public static function keys( string $section ): array {
		return array_keys( self::params( $section ) );
	}

	/**
	 * The values of a section's `.env` settings, as its form would send them.
	 *
	 * @param string $section Section, like `ai-integration`.
	 * @return array<string, mixed> Values by setting name, an empty string for those without one.
	 */
	public static function values( string $section ): array {
		$values = array();
		foreach ( self::params( $section ) as $key => $param ) {
			$value          = config( $key ) ?? '';
			$values[ $key ] = empty( $param['env_encode'] ) ? $value : base64_decode( (string) $value );
		}

		return $values;
	}

	/**
	 * The parameters of a section's `.env` settings.
	 *
	 * @param string $section Section, like `general`.
	 * @return array<string, array<string, mixed>> Parameters by setting name.
	 */
	private static function params( string $section ): array {
		$params = app( SettingsController::class )->getSectionParams( $section, 'settings' );
		if ( ! is_array( $params ) ) {
			return array();
		}

		return array_filter( $params, static fn( mixed $param ): bool => is_array( $param ) && ! empty( $param['env'] ) );
	}
}
