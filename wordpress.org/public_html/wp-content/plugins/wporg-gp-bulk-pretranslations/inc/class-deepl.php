<?php
/**
 * This file contains the Deepl pre-translation class.
 *
 * @package    WordPressdotorg\GlotPress\Bulk_Pretranslations
 * @author     WordPress.org
 * @license    http://www.gnu.org/licenses/gpl-2.0.html GNU General Public License
 * @link       https://wordpress.org/
 */

namespace WordPressdotorg\GlotPress\Bulk_Pretranslations;

use Generator;
use GP_Locale;
use GP_Translation_Set;
use WP_Error;

/**
 * Deepl pre-translation class.
 */
class Deepl extends Pretranslation {

	/**
	 * The maximum number of strings to send in one request.
	 */
	private const MAX_BATCH_STRINGS = 50;

	/**
	 * The maximum size of the JSON encoded strings in one request, in bytes.
	 *
	 * DeepL accepts 128 KiB. This is lower so that a batch of long strings can finish within the request timeout.
	 */
	private const MAX_BATCH_BYTES = 32 * KB_IN_BYTES;

	/**
	 * The number of consecutive failed requests after which DeepL is considered unavailable.
	 */
	private const MAX_CONSECUTIVE_FAILURES = 4;

	/**
	 * Gets the suggestion for the translation from Deepl.
	 *
	 * Only works for strings with no plural forms.
	 *
	 * @param int                $original_id     The original ID.
	 * @param GP_Locale          $locale          The locale.
	 * @param GP_Translation_Set $translation_set The translation set.
	 *
	 * @return false|string
	 */
	public function get_suggestion_0( int $original_id, GP_Locale $locale, GP_Translation_Set $translation_set ) {
		if ( ! $this->should_pretranslate( $original_id, $translation_set ) ) {
			return false;
		}
		$translations = $this->translate( array( $this->original->singular ), $locale, $translation_set );

		return is_wp_error( $translations ) ? false : $translations[0];
	}

	/**
	 * Gets the suggestions for several originals from Deepl, with as few requests as possible.
	 *
	 * Yields the suggestions of each request before sending the next one, so the caller can store them.
	 * Stops when DeepL refuses the user or stays unavailable, instead of trying every string.
	 *
	 * @param int[]              $original_ids    The original IDs.
	 * @param GP_Locale          $locale          The locale.
	 * @param GP_Translation_Set $translation_set The translation set.
	 *
	 * @return Generator<int, string> The suggestions, keyed by original ID. Originals without a suggestion are left out.
	 */
	public function get_suggestions( array $original_ids, GP_Locale $locale, GP_Translation_Set $translation_set ): Generator {
		$one_by_one   = false;
		$failures     = 0;
		$max_failures = min( self::MAX_CONSECUTIVE_FAILURES, count( $original_ids ) );

		foreach ( array_chunk( $original_ids, self::MAX_BATCH_STRINGS ) as $chunk ) {
			$strings = array();
			$chars   = 0;
			foreach ( $chunk as $original_id ) {
				if ( $this->should_pretranslate( $original_id, $translation_set ) ) {
					$strings[ $original_id ] = $this->original->singular;
				}
				$chars += mb_strlen( $this->original->singular ?? '' );
			}
			$this->update_deepl_chars_used( $chars );

			while ( $strings ) {
				$batch        = $one_by_one ? array_slice( $strings, 0, 1, true ) : $this->get_next_batch( $strings );
				$translations = $this->translate( array_values( $batch ), $locale, $translation_set );

				if ( ! is_wp_error( $translations ) ) {
					$failures = 0;
					$strings  = array_diff_key( $strings, $batch );
					foreach ( array_combine( array_keys( $batch ), $translations ) as $original_id => $translation ) {
						// Someone may have translated the string during the request.
						if ( $this->should_pretranslate( $original_id, $translation_set ) ) {
							yield $original_id => $translation;
						}
					}
					continue;
				}

				$error = $translations->get_error_code();
				if ( 'deepl_refused' === $error && 1 === count( $batch ) ) {
					return;
				}
				if ( 'deepl_busy' === $error || 'deepl_no_response' === $error ) {
					++$failures;
					if ( $failures >= $max_failures ) {
						return;
					}
				}
				if ( 'deepl_busy' === $error ) {
					// Retry the same strings after 1, 2 and 4 seconds.
					sleep( 2 ** ( $failures - 1 ) );
					continue;
				}

				// The batch may be too large, too slow or over the quota, or have a bad string. One by one, the others can succeed.
				$one_by_one = true;
				if ( 1 === count( $batch ) ) {
					$strings = array_diff_key( $strings, $batch );
				}
			}
		}
	}

	/**
	 * Gets the first strings that fit in one request. It always returns at least one string.
	 *
	 * @param string[] $strings The strings, keyed by original ID.
	 *
	 * @return string[]
	 */
	private function get_next_batch( array $strings ): array {
		$batch = array();
		$bytes = 0;
		foreach ( $strings as $original_id => $string ) {
			$bytes += strlen( wp_json_encode( $string ) ) + 1;
			if ( $batch && $bytes > self::MAX_BATCH_BYTES ) {
				break;
			}
			$batch[ $original_id ] = $string;
		}

		return $batch;
	}

	/**
	 * Translates one or more strings with a single request to Deepl.
	 *
	 * Deepl translates each string independently and returns them in the same order.
	 * See https://developers.deepl.com/api-reference/translate.
	 *
	 * @param string[]           $strings         The strings to translate, as a list.
	 * @param GP_Locale          $locale          The locale.
	 * @param GP_Translation_Set $translation_set The translation set.
	 *
	 * @return string[]|WP_Error The translations, in the same order. The error codes are "deepl_refused" (key, locale
	 *                           or quota), "deepl_no_response", "deepl_rejected" (this request) and "deepl_busy".
	 */
	private function translate( array $strings, GP_Locale $locale, GP_Translation_Set $translation_set ) {
		$gp_default_sort = get_user_option( 'gp_default_sort' );
		$deepl_api_key   = gp_array_get( $gp_default_sort, 'deepl_api_key' );
		$deepl_url_free  = 'https://api-free.deepl.com/v2/translate';
		$deepl_url_pro   = 'https://api.deepl.com/v2/translate';
		$deepl_url       = gp_array_get( $gp_default_sort, 'deepl_use_api_pro', false ) ? $deepl_url_pro : $deepl_url_free;
		if ( empty( trim( $deepl_api_key ) ) ) {
			return new WP_Error( 'deepl_refused' );
		}
		$target_lang = $this->get_deepl_locale( $locale->slug );
		if ( empty( $target_lang ) ) {
			return new WP_Error( 'deepl_refused' );
		}

		$options = array(
			'timeout' => 20,
			'headers' => array(
				'Content-Type'  => 'application/json',
				'Authorization' => 'DeepL-Auth-Key ' . $deepl_api_key,
			),
			'body' => wp_json_encode( array(
				'text'        => $strings,
				'target_lang' => $target_lang,
				'formality'   => $this->get_language_formality( $target_lang, $translation_set->slug ),
			)),
		);
		$deepl_response = wp_remote_post(
			$deepl_url,
			$options
		);
		if ( is_wp_error( $deepl_response ) ) {
			return new WP_Error( 'deepl_no_response' );
		}
		$response_status = wp_remote_retrieve_response_code( $deepl_response );
		if ( 200 !== $response_status ) {
			if ( 403 === $response_status || 456 === $response_status ) {
				return new WP_Error( 'deepl_refused' );
			}
			return new WP_Error( 429 === $response_status || $response_status >= 500 ? 'deepl_busy' : 'deepl_rejected' );
		}

		$body         = json_decode( wp_remote_retrieve_body( $deepl_response ), true );
		$translations = array_column( (array) ( $body['translations'] ?? array() ), 'text' );

		// Without one translation per string, there is no way to know which string each one belongs to.
		return count( $strings ) === count( $translations ) ? $translations : new WP_Error( 'deepl_rejected' );
	}

	/**
	 * Gets the Deepl locale.
	 *
	 * List of available languages https://developers.deepl.com/docs/resources/supported-languages#target-languages
	 *
	 * @param string $locale The WordPress locale.
	 *
	 * @return string
	 */
	public function get_deepl_locale( string $locale ): string {
		$available_locales = array(
			'ar'    => 'AR',
			'bg'    => 'BG',
			'cs'    => 'CS',
			'da'    => 'DA',
			'de'    => 'DE',
			'de-ch' => 'DE-CH',
			'el'    => 'EL',
			'el-po' => '', // DeepL only writes monotonic Greek.
			'en-gb' => 'EN-GB',
			'es'    => 'ES',
			'es-ar' => 'ES-419',
			'es-cl' => 'ES-419',
			'es-co' => 'ES-419',
			'es-cr' => 'ES-419',
			'es-do' => 'ES-419',
			'es-ec' => 'ES-419',
			'es-gt' => 'ES-419',
			'es-hn' => 'ES-419',
			'es-mx' => 'ES-419',
			'es-pa' => 'ES-419',
			'es-pe' => 'ES-419',
			'es-pr' => 'ES-419',
			'es-us' => 'ES-419',
			'es-uy' => 'ES-419',
			'es-ve' => 'ES-419',
			'et'    => 'ET',
			'fi'    => 'FI',
			'fr'    => 'FR',
			'fr-ca' => 'FR-CA',
			'hu'    => 'HU',
			'id'    => 'ID',
			'it'    => 'IT',
			'ja'    => 'JA',
			'ko'    => 'KO',
			'lt'    => 'LT',
			'lv'    => 'LV',
			'nb'    => 'NB',
			'nl'    => 'NL',
			'pl'    => 'PL',
			'pt'    => 'PT-PT',
			'pt-br' => 'PT-BR',
			'ro'    => 'RO',
			'ru'    => 'RU',
			'sk'    => 'SK',
			'sl'    => 'SL',
			'sv'    => 'SV',
			'tr'    => 'TR',
			'uk'    => 'UK',
			'zh-cn' => 'ZH',
			'zh-hk' => 'ZH-HANT',
			'zh-sg' => 'ZH',
			'zh-tw' => 'ZH-HANT',
		);
		if ( array_key_exists( $locale, $available_locales ) ) {
			return $available_locales[ $locale ];
		}

		// Other regional variants use their base language, e.g. de-at gets DE.
		$base_locale = explode( '-', $locale )[0];
		if ( array_key_exists( $base_locale, $available_locales ) ) {
			return $available_locales[ $base_locale ];
		}

		return '';
	}

	/**
	 * Gets the formality of the language.
	 *
	 * @param string $locale   The locale.
	 * @param string $set_slug The set slug.
	 *
	 * @return string
	 */
	private function get_language_formality( string $locale, string $set_slug ): string {
		$lang_informality = array(
			'BG'    => 'prefer_more',
			'CS'    => 'prefer_less',
			'DA'    => 'prefer_less',
			'DE'    => 'prefer_less',
			'DE-CH' => 'prefer_more',
			'EL'    => 'prefer_more',
			'EN-GB' => 'prefer_less',
			'ES'    => 'prefer_less',
			'ET'    => 'prefer_less',
			'FI'    => 'prefer_less',
			'FR'    => 'prefer_more',
			'HU'    => 'prefer_more',
			'ID'    => 'prefer_more',
			'IT'    => 'prefer_less',
			'JA'    => 'prefer_more',
			'KO'    => 'prefer_less',
			'LT'    => 'prefer_more',
			'LV'    => 'prefer_less',
			'NB'    => 'prefer_less',
			'NL'    => 'prefer_less',
			'PL'    => 'prefer_less',
			'PT-BR' => 'prefer_less',
			'PT-PT' => 'prefer_more',
			'RO'    => 'prefer_less',
			'RU'    => 'prefer_more',
			'SK'    => 'prefer_less',
			'SL'    => 'prefer_less',
			'SV'    => 'prefer_less',
			'TR'    => 'prefer_less',
			'UK'    => 'prefer_more',
			'ZH'    => 'prefer_more',
		);

		if ( ( 'DE' === $locale || 'NL' === $locale ) && 'formal' === $set_slug ) {
			return 'prefer_more';
		}
		if ( 'DE-CH' === $locale && 'informal' === $set_slug ) {
			return 'prefer_less';
		}
		if ( array_key_exists( $locale, $lang_informality ) ) {
			return $lang_informality[ $locale ];
		}

		// Regional targets like ES-419 and FR-CA share their base language's register.
		$base_locale = explode( '-', $locale )[0];
		if ( array_key_exists( $base_locale, $lang_informality ) ) {
			return $lang_informality[ $base_locale ];
		}

		return 'default';
	}

	/**
	 * Updates the number of characters used by DeepL.
	 *
	 * @param int $chars The number of characters to add.
	 */
	private function update_deepl_chars_used( int $chars ) {
		$gp_external_translations = get_user_option( 'gp_external_translations' );
		$deepl_chars_used         = gp_array_get( $gp_external_translations, 'deepl_chars_used', 0 );
		if ( ! is_int( $deepl_chars_used ) || $deepl_chars_used < 0 ) {
			$deepl_chars_used = 0;
		}
		$deepl_chars_used                            += $chars;
		$gp_external_translations['deepl_chars_used'] = $deepl_chars_used;
		update_user_option( get_current_user_id(), 'gp_external_translations', $gp_external_translations );
	}

}
