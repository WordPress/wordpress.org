<?php

namespace WordPressdotorg\GlotPress\TranslationSuggestions;

use GP;
use Text_Diff;
use WP_Error;
use WP_Http;
use WP_Text_Diff_Renderer_inline;

require_once ABSPATH . '/wp-includes/wp-diff.php';

class Translation_Memory_Client {

	const API_ENDPOINT      = 'https://translate.wordpress.com/api/tm/';
	const API_BULK_ENDPOINT = 'https://translate.wordpress.com/api/tm/-bulk';
	const BATCH_SIZE        = 100;
	const DRAIN_TIME_LIMIT  = 30;

	/**
	 * Processes the persistent queue in batches, oldest first.
	 *
	 * Runs every minute and keeps claiming batches until the queue is empty,
	 * the lock can't be acquired, a request fails, or the time limit is hit.
	 * The limit is checked before each batch, so it leaves room for the last
	 * batch (up to a 10s request) to finish within the minute.
	 */
	public static function drain() {
		$start = time();

		while ( time() - $start < self::DRAIN_TIME_LIMIT ) {
			$batch = Plugin::with_lock( 'queue_lock', function () {
				// Drop this process's cached copy so appends made by other
				// requests since the previous batch are included.
				wp_cache_delete( Plugin::TM_QUEUE_OPTION, 'options' );

				$queue = Plugin::read_queue();
				if ( ! $queue ) {
					return array();
				}

				$batch = array_slice( $queue, 0, self::BATCH_SIZE, true );
				Plugin::write_queue( array_slice( $queue, count( $batch ), null, true ) );
				return array_keys( $batch );
			}, 3 );

			if ( false === $batch ) {
				echo "Translation Memory: queue lock busy, stopping.\n";
				return;
			}

			if ( ! $batch ) {
				return;
			}

			$result = self::update( $batch );
			if ( is_wp_error( $result ) && 'no_translations' !== $result->get_error_code() ) {
				printf( "Translation Memory: request failed (%s), stopping.\n", $result->get_error_code() );
				return;
			}
		}

		echo "Translation Memory: time limit reached.\n";
	}

	/**
	 * Updates translation memory for the given translation_ids.
	 *
	 * Legacy payloads were keyed by original_id, so array_values handles both
	 * shapes. Events without args are a no-op; the recurring drain processes
	 * the persistent queue.
	 *
	 * @param array|null $translations  Optional translation_ids to process.
	 * @return true|\WP_Error
	 */
	public static function update( $translations = null ) {
		if ( ! $translations ) {
			return true;
		}

		$translations = array_values( (array) $translations );

		if ( wp_doing_cron() ) {
			printf( "Translation Memory: processing %d translation(s).\n", count( $translations ) );
		}

		return self::send_batch( $translations );
	}

	/**
	 * Sends a single batch of translations to the TM bulk endpoint.
	 *
	 * @param array $translation_ids
	 * @return true|\WP_Error
	 */
	protected static function send_batch( array $translation_ids ) {
		$requests = [];

		foreach ( $translation_ids as $translation_id ) {
			$translation = GP::$translation->get( (int) $translation_id );

			// Check again in case the translation was changed.
			if ( ! $translation || 'current' !== $translation->status ) {
				continue;
			}

			$original        = GP::$original->get( $translation->original_id );
			$translation_set = GP::$translation_set->get( $translation->translation_set_id );

			// TM matches are served to every translator, so hidden originals must not be indexed.
			if ( ! $original || ! $translation_set || (int) $original->priority <= -2 ) {
				continue;
			}

			$locale = $translation_set->locale;
			if ( 'default' !== $translation_set->slug ) {
				$locale .= '_' . $translation_set->slug;
			}

			$requests[] = [
				'source'       => $original->fields(),
				'translations' => [
					[
						'singular' => $translation->translation_0,
						'plural'   => $translation->translation_1,
						'locale'   => $locale,
					],
				],
			];
		}

		if ( ! $requests ) {
			return new WP_Error( 'no_translations' );
		}

		$body = wp_json_encode( [
			'token'    => WPCOM_TM_TOKEN,
			'requests' => $requests,
		] );

		$request = wp_remote_post(
			self::API_BULK_ENDPOINT,
			[
				'timeout'    => 10,
				'user-agent' => 'WordPress.org Translate',
				'body'       => $body,
			]
		);

		if ( is_wp_error( $request ) ) {
			return $request;
		}

		if ( WP_Http::OK !== wp_remote_retrieve_response_code( $request ) ) {
			return new WP_Error( 'response_code_not_ok' );
		}

		$body   = wp_remote_retrieve_body( $request );
		$result = json_decode( $body, true );

		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_Error( 'json_parse_error' );
		}

		return $result ?: new WP_Error( 'unknown_error' );
	}

	/**
	 * Queries translation memory for a string.
	 *
	 * @param string $text          Text to search translations for.
	 * @param string $target_locale Locale to search in.
	 * @return array|\WP_Error      List of suggestions on success, WP_Error on failure.
	 */
	public static function query( string $text, string $target_locale ) {
		if ( ! defined( 'WPCOM_TM_TOKEN' ) ) {
			return new WP_Error( 'no_token' );
		}

		$url = add_query_arg( urlencode_deep( [
			'text'   => $text,
			'target' => $target_locale,
			'token'  => WPCOM_TM_TOKEN,
			'ts'     => time(),
		] ), self::API_ENDPOINT );


		$request = wp_remote_get(
			$url,
			[
				'timeout'    => 4,
				'user-agent' => 'WordPress.org Translate',
			]
		);

		if ( is_wp_error( $request ) ) {
			return $request;
		}

		if ( WP_Http::OK !== wp_remote_retrieve_response_code( $request ) ) {
			return new WP_Error( 'response_code_not_ok' );
		}

		$body   = wp_remote_retrieve_body( $request );
		$result = json_decode( $body, true );

		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return new WP_Error( 'json_parse_error' );
		}

		if ( empty( $result['matches'] ) ) {
			return [];
		}

		$suggestions = [];
		foreach ( $result['matches'] as $match ) {
			$suggestions[] = [
				'similarity_score' => $match['score'],
				'source'           => $match['source'],
				'translation'      => $match['text'],
				'diff'             => ( 1 === $match['score'] ) ? null : self::diff( $text, $match['source'] ),
			];
		}

		return self::rank_suggestions( $suggestions, $text, $target_locale );
	}

	/**
	 * Puts the exact matches that are a current translation first, and merges identical translations.
	 *
	 * Translation memory can also have translations that were replaced or rejected since they were
	 * added. They stay in the list, because a translation that isn't current here can still be valid.
	 *
	 * @param array  $suggestions   List of suggestions.
	 * @param string $text          Text the suggestions are for.
	 * @param string $target_locale Locale of the suggestions.
	 * @return array List of suggestions, in the order of the API within each group.
	 */
	protected static function rank_suggestions( array $suggestions, string $text, string $target_locale ): array {
		$exact = [];
		foreach ( $suggestions as $suggestion ) {
			if ( 1.0 === (float) $suggestion['similarity_score'] ) {
				$exact[] = $suggestion['translation'];
			}
		}
		$exact = array_values( array_unique( $exact ) );

		// The lookup can only change the order of two or more translations.
		$current = count( $exact ) > 1 ? self::get_current_translations( $exact, $text, $target_locale ) : [];

		$groups = [
			'current' => [],
			'exact'   => [],
			'partial' => [],
		];
		foreach ( $suggestions as $suggestion ) {
			$group = 'partial';
			if ( 1.0 === (float) $suggestion['similarity_score'] ) {
				$group = in_array( $suggestion['translation'], $current, true ) ? 'current' : 'exact';
			}
			$groups[ $group ][] = $suggestion;
		}

		// A duplicate keeps the place of the first one, with the best score: the API doesn't promise to sort by score.
		$ranked = [];
		foreach ( array_merge( ...array_values( $groups ) ) as $suggestion ) {
			$key = $suggestion['translation'];
			if ( ! isset( $ranked[ $key ] ) || $suggestion['similarity_score'] > $ranked[ $key ]['similarity_score'] ) {
				$ranked[ $key ] = $suggestion;
			}
		}

		return array_values( $ranked );
	}

	/**
	 * Finds which translations are a current translation of a string, in any active project.
	 *
	 * Hidden originals don't count, as they aren't sent to translation memory either.
	 *
	 * @param array  $translations  Translations to look for.
	 * @param string $text          The original string.
	 * @param string $target_locale Locale slug, followed by an underscore and the set slug if it isn't the default set.
	 * @return array The translations that are current.
	 */
	protected static function get_current_translations( array $translations, string $text, string $target_locale ): array {
		global $wpdb;

		list( $locale, $set_slug ) = array_pad( explode( '_', $target_locale, 2 ), 2, 'default' );

		$placeholders = implode( ', ', array_fill( 0, count( $translations ), '%s' ) );

		// Compared as binary because the collation ignores case and accents. The plain comparison of the singular uses the index.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- $placeholders only has placeholders.
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT CAST( t.translation_0 AS BINARY )
				FROM {$wpdb->gp_originals} AS o
				JOIN {$wpdb->gp_projects} AS p ON p.id = o.project_id
				JOIN {$wpdb->gp_translation_sets} AS ts ON ts.project_id = o.project_id
				JOIN {$wpdb->gp_translations} AS t ON t.original_id = o.id AND t.translation_set_id = ts.id
				WHERE o.singular = %s
					AND CAST( o.singular AS BINARY ) = CAST( %s AS BINARY )
					AND o.status = '+active'
					AND o.priority > -2
					AND p.active = 1
					AND ts.locale = %s
					AND ts.slug = %s
					AND t.status = 'current'
					AND CAST( t.translation_0 AS BINARY ) IN ( {$placeholders} )",
				$text,
				$text,
				$locale,
				$set_slug,
				...$translations
			)
		);
		// phpcs:enable
	}

	/**
	 * Generates the differences between two sequences of strings.
	 *
	 * @param string $previous_text Previous text.
	 * @param string $text          New text.
	 * @return string HTML markup for the differences between the two texts.
	 */
	protected static function diff( $previous_text, $text ) {
		$diff     = new  Text_Diff( 'auto', [ [ $text ], [ $previous_text ] ] );
		$renderer = new WP_Text_Diff_Renderer_inline();

		return $renderer->render( $diff );
	}
}
