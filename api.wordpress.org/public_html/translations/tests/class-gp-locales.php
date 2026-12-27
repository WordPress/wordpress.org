<?php
/**
 * GlotPress locale fixture for the translations API tests.
 *
 * @package WordPressdotorg
 */

/**
 * Provide the test locale without bootstrapping GlotPress.
 */
class GP_Locales {
	/**
	 * Look up the German locale by its WordPress locale code.
	 *
	 * @param string $field Locale property to match.
	 * @param string $value Value to look up.
	 * @return object|null Locale data or null when the locale is unknown.
	 */
	public static function by_field( $field, $value ) {
		if ( 'wp_locale' !== $field || 'de_DE' !== $value ) {
			return null;
		}

		return (object) [
			'slug'                => 'de',
			'lang_code_iso_639_1' => 'de',
			'lang_code_iso_639_2' => 'deu',
			'lang_code_iso_639_3' => 'deu',
			'english_name'        => 'German',
			'native_name'         => 'Deutsch',
		];
	}
}
