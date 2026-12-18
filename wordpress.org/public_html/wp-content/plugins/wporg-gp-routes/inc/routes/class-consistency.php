<?php

namespace WordPressdotorg\GlotPress\Routes\Routes;

use GP;
use GP_Locales;
use GP_Route;

/**
 * Consistency Route Class.
 *
 * Provides the route for translate.wordpress.org/consistency.
 */
class Consistency extends GP_Route {

	/**
	 * Cache group used for WordPress.org Translate.
	 *
	 * @var string
	 */
	private $cache_group = 'wporg-translate';

	/**
	 * Top-level projects for consistency search.
	 *
	 * @var array
	 */
	const PROJECTS = array(
		1      => 'WordPress',
		523    => 'Themes',
		17     => 'Plugins',
		487    => 'Meta',
		281    => 'Apps',
		473698 => 'Patterns',
	);

	/**
	 * Value of the bulk update select that leaves a translation untouched.
	 *
	 * @var string
	 */
	const DO_NOT_UPDATE = '';

	/**
	 * Original comments whose translations can't be bulk updated, with the reason shown to the user.
	 *
	 * @var array
	 */
	const PROTECTED_COMMENTS = array(
		'Plugin Name of the plugin' => 'A translation cannot be updated because it is the name of the plugin.',
		'Author of the plugin'      => 'A translation cannot be updated because it is the author of the plugin.',
		'Theme Name of the theme'   => 'A translation cannot be updated because it is the name of the theme.',
		'Author of the theme'       => 'A translation cannot be updated because it is the author of the theme.',
	);

	/**
	 * The ID of the #polyglots-consistency-bulk-updates Slack channel.
	 *
	 * @var string
	 */
	private string $polyglots_logs_channel_id = 'C0CQWKZ59UK';

	/**
	 * Notice about the plugin projects whose translations are synced with a counterpart project.
	 *
	 * @var string
	 */
	const PLUGIN_SYNC_NOTICE = 'Plugin translations are synced between the Development and Stable projects (and their Readme projects), so updating a plugin translation can also update the same string in its counterpart project, even if it isn&#8217;t listed here.';

	/**
	 * Prefix of the transients that carry the result of a bulk update through the redirect.
	 *
	 * @var string
	 */
	const BULK_UPDATE_RESULT_TRANSIENT = 'wporg_consistency_bulk_update_';

	/**
	 * Displays a search form and the search results for a consistency view.
	 *
	 * @return void
	 */
	public function get_search_form() {
		$messages = array();

		// The result of a bulk update is stored server side; the request only carries its token.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only, and the result belongs to the current user.
		$token = isset( $_GET['bulk_update'] ) && is_string( $_GET['bulk_update'] ) ? sanitize_key( wp_unslash( $_GET['bulk_update'] ) ) : '';
		if ( $token ) {
			$result = get_transient( self::BULK_UPDATE_RESULT_TRANSIENT . $token );
			if ( is_array( $result ) && get_current_user_id() === (int) $result['user_id'] ) {
				delete_transient( self::BULK_UPDATE_RESULT_TRANSIENT . $token );
				$messages['notice_message'] = $result['notice_message'];
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search form.
		$this->tmpl( 'consistency', $this->prepare_consistency_data( $_REQUEST, $messages ) );
	}

	/**
	 * Bulk updates the translations of the searched original, for the GTEs of the locale.
	 *
	 * @return void
	 */
	public function bulk_update() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The nonce is verified below, and prepare_consistency_data() unslashes and validates the values.
		$request               = array(
			'search'                => isset( $_POST['search'] ) && is_string( $_POST['search'] ) ? $_POST['search'] : '',
			'set'                   => isset( $_POST['set'] ) && is_string( $_POST['set'] ) ? $_POST['set'] : '',
			'search_case_sensitive' => ! empty( $_POST['search_case_sensitive'] ),
			'project'               => isset( $_POST['project'] ) && is_string( $_POST['project'] ) ? $_POST['project'] : '',
		);
		$selected_replacements = isset( $_POST['translation'] ) && is_array( $_POST['translation'] ) ? wp_unslash( $_POST['translation'] ) : array();
		$nonce                 = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? wp_unslash( $_POST['nonce'] ) : '';
		$reviewed_ids          = isset( $_POST['reviewed_translation_ids'] ) && is_string( $_POST['reviewed_translation_ids'] ) ? wp_parse_id_list( $_POST['reviewed_translation_ids'] ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$errors = array();

		if ( ! wp_verify_nonce( $nonce, 'bulk-update-consistency' ) ) {
			$errors[] = 'Your "nonce" is incorrect.';
		}

		$consistency_data = $this->prepare_consistency_data( $request );

		if ( ! $consistency_data['set'] || '' === $consistency_data['search'] ) {
			$errors[] = 'The set and/or search items are missing.';
		} elseif ( ! $consistency_data['is_current_user_gte_for_locale'] ) {
			$errors[] = "You don't have permission to update translations for this locale.";
		}

		// Map each translation to the one replacing it. The form uses hashes because translations aren't safe as keys.
		$replacements = array();
		if ( ! $errors ) {
			$translations_by_hash = array();
			foreach ( $consistency_data['translations_unique'] as $translation ) {
				$translations_by_hash[ md5( $translation ) ] = $translation;
			}

			foreach ( $selected_replacements as $from_hash => $to_hash ) {
				if ( ! is_string( $to_hash ) || self::DO_NOT_UPDATE === $to_hash ) {
					continue;
				}

				if ( ! isset( $translations_by_hash[ $from_hash ], $translations_by_hash[ $to_hash ] ) || $from_hash === $to_hash ) {
					$errors[] = 'The selected translation was not found. The translations may have changed, please try again.';
					break;
				}

				$replacements[ $translations_by_hash[ $from_hash ] ] = $translations_by_hash[ $to_hash ];
			}

			if ( ! $errors && ! $replacements ) {
				$errors[] = 'Select the translation to use as replacement for at least one translation.';
			}
		}

		// The search runs again here. Any difference with the rows the GTE reviewed stops the whole update.
		if ( ! $errors ) {
			$current_ids = array_map( 'intval', wp_list_pluck( $consistency_data['results'], 'translation_id' ) );
			sort( $current_ids );
			sort( $reviewed_ids );
			if ( $current_ids !== $reviewed_ids ) {
				$errors[] = 'The translations have changed since the page was loaded. Please, review them again before updating.';
			}
		}

		if ( $errors ) {
			$this->tmpl( 'consistency', $this->prepare_consistency_data( $request, array( 'error_message' => $errors ) ) );
			return;
		}

		// The plural forms are copied too, so the source of each replacement is a result with the same original plural.
		$source_results = array();
		foreach ( $consistency_data['results'] as $result ) {
			$plural_key = (string) $result->original_plural;
			if ( ! isset( $source_results[ $result->translation ][ $plural_key ] ) ) {
				$source_results[ $result->translation ][ $plural_key ] = $result;
			}
		}

		// Check every row before writing, so a translation changed after the search stops the whole update.
		$planned_updates = array();
		$gp_locale       = GP_Locales::by_slug( $consistency_data['locale'] );
		foreach ( $consistency_data['results'] as $result ) {
			if ( ! isset( $replacements[ $result->translation ] ) ) {
				continue;
			}

			$new_translation_text = $replacements[ $result->translation ];
			$source_result        = $source_results[ $new_translation_text ][ (string) $result->original_plural ] ?? null;
			$exception            = $this->get_bulk_update_exception( $result, $source_result );
			$current_translation  = null;
			$source_translation   = null;

			if ( ! $exception ) {
				$current_translation = GP::$translation->get( $result->translation_id );
				$source_translation  = GP::$translation->get( $source_result->translation_id );

				$is_current_unchanged = $current_translation && 'current' === $current_translation->status && $current_translation->translation_0 === $result->translation;
				$is_source_unchanged  = $source_translation && 'current' === $source_translation->status && $source_translation->translation_0 === $new_translation_text;

				if ( ! $is_current_unchanged || ! $is_source_unchanged ) {
					$this->tmpl( 'consistency', $this->prepare_consistency_data( $request, array( 'error_message' => array( 'The translations have changed since the page was loaded. Please, review them again before updating.' ) ) ) );
					return;
				}

				$exception = $this->get_validation_exception( (int) $current_translation->original_id, $source_translation, $gp_locale );
			}

			$planned_updates[] = compact( 'result', 'new_translation_text', 'exception', 'current_translation', 'source_translation' );
		}

		$current_user              = wp_get_current_user();
		$updated_translation_count = 0;
		$modified_elements         = array();

		foreach ( $planned_updates as $planned_update ) {
			$result               = $planned_update['result'];
			$new_translation_text = $planned_update['new_translation_text'];
			$exception            = $planned_update['exception'];
			$current_translation  = $planned_update['current_translation'];
			$source_translation   = $planned_update['source_translation'];
			$new_id               = (int) $result->translation_id;

			// Check again right before writing, so a translation approved by someone else meanwhile isn't moved to "old".
			if ( ! $exception ) {
				$latest_translation = GP::$translation->get( $current_translation->id );
				if ( ! $latest_translation || 'current' !== $latest_translation->status ) {
					$exception = 'The translation has changed since the search was made.';
				}
			}

			if ( ! $exception ) {
				$new_translation = GP::$translation->create(
					array(
						'original_id'           => $current_translation->original_id,
						'translation_set_id'    => $current_translation->translation_set_id,
						'translation_0'         => $source_translation->translation_0,
						'translation_1'         => $source_translation->translation_1,
						'translation_2'         => $source_translation->translation_2,
						'translation_3'         => $source_translation->translation_3,
						'translation_4'         => $source_translation->translation_4,
						'translation_5'         => $source_translation->translation_5,
						'user_id'               => $current_user->ID,
						'user_id_last_modified' => $current_user->ID,
						'status'                => 'waiting',
					)
				);

				// set_status() checks the approve permission and moves the previous translations to "old".
				if ( ! $new_translation || ! $new_translation->set_status( 'current' ) ) {
					if ( $new_translation ) {
						$new_translation->delete();
					}
					$exception = 'The translation could not be updated.';
				} else {
					$new_id = (int) $new_translation->id;
					++$updated_translation_count;
				}
			}

			$modified_elements[] = array(
				'exception'          => $exception,
				'old_translation'    => $result->translation,
				'new_translation'    => $new_translation_text,
				'new_translation_id' => $new_id,
				'project_path'       => $result->project_path,
				'original_id'        => (int) $result->original_id,
			);
		}

		$notice_message = sprintf(
			/* translators: %s: number of translations updated */
			esc_html( _n( '%s translation updated.', '%s translations updated.', $updated_translation_count, 'wporg' ) ),
			number_format_i18n( $updated_translation_count )
		);
		$slack_message = $notice_message;

		$skipped_translation_count = count( $modified_elements ) - $updated_translation_count;
		if ( $skipped_translation_count > 0 ) {
			$slack_message .= sprintf(
				' %s %s to be updated manually.',
				number_format_i18n( $skipped_translation_count ),
				_n( 'translation was not updated and needs', 'translations were not updated and need', $skipped_translation_count, 'wporg' )
			);
		}

		$updated_project_paths = wp_list_pluck(
			array_filter(
				$modified_elements,
				function ( $modified_element ) {
					return '' === $modified_element['exception'];
				}
			),
			'project_path'
		);
		if ( $this->has_synced_plugin_projects( $updated_project_paths ) ) {
			$notice_message .= ' ' . self::PLUGIN_SYNC_NOTICE;
		}

		if ( $modified_elements ) {
			$notice_message            .= '<ul>';
			$processed_old_translations = array();
			$total_elements             = count( $modified_elements );

			foreach ( $modified_elements as $index => $modified_element ) {
				$old_translation = $modified_element['old_translation'];
				$url             = sprintf(
					'https://translate.wordpress.org/projects/%s/%s/?filters[status]=either&filters[original_id]=%d&filters[translation_id]=%d',
					$modified_element['project_path'],
					$consistency_data['set'],
					$modified_element['original_id'],
					$modified_element['new_translation_id']
				);

				if ( '' !== $modified_element['exception'] ) {
					$notice_message .= sprintf(
						'<li>%s Please, update this translation manually at <a href="%s" target="_blank">%s</a>.</li>',
						esc_html( $modified_element['exception'] ),
						esc_url( $url ),
						esc_html( $url )
					);
					continue;
				}

				if ( ! isset( $processed_old_translations[ $old_translation ] ) ) {
					$processed_old_translations[ $old_translation ] = true;
					$slack_message                                 .= sprintf(
						"\n- Old: %s → New: %s. ",
						esc_html( $old_translation ),
						esc_html( $modified_element['new_translation'] )
					);
				}

				$notice_message .= sprintf(
					'<li>Old: "%s" → New: "%s"<ul><li><a href="%s" target="_blank">%s</a> <span class="dashicons dashicons-external"></span></li></ul></li>',
					esc_html( $old_translation ),
					esc_html( $modified_element['new_translation'] ),
					esc_url( $url ),
					esc_html( $url )
				);

				$is_last_occurrence = ( $index === $total_elements - 1 ) || ( $modified_elements[ $index + 1 ]['old_translation'] !== $old_translation );
				$slack_message     .= sprintf(
					'<%s|%s> ',
					esc_url_raw( $url ),
					$is_last_occurrence ? 'Link.' : 'Link,'
				);
			}

			$notice_message .= '</ul>';
		}

		// Log every attempted bulk update, also when no translation could be saved.
		if ( $modified_elements ) {
			$this->notify_to_slack( $slack_message, $current_user, $consistency_data['set'] );
		}

		// Redirect to the search, so reloading the page doesn't repeat the update, and show the result there.
		$token = wp_generate_uuid4();
		set_transient(
			self::BULK_UPDATE_RESULT_TRANSIENT . $token,
			array(
				'user_id'        => $current_user->ID,
				'notice_message' => $notice_message,
			),
			10 * MINUTE_IN_SECONDS
		);

		$search_args = array(
			'search'      => $consistency_data['search'],
			'set'         => $consistency_data['set'],
			'project'     => $consistency_data['project'],
			'bulk_update' => $token,
		);
		if ( $consistency_data['search_case_sensitive'] ) {
			$search_args['search_case_sensitive'] = '1';
		}

		$this->redirect( add_query_arg( array_map( 'rawurlencode', array_map( 'strval', $search_args ) ), gp_url( '/consistency' ) ) );
	}

	/**
	 * Prepares the data for the consistency view and for the bulk update.
	 *
	 * @param array $request  Raw (slashed) request data.
	 * @param array $messages {
	 *     Optional. Messages generated by the bulk update. Never read them from the request.
	 *
	 *     @type string   $notice_message Escaped HTML.
	 *     @type string[] $error_message  Plain text errors.
	 * }
	 * @return array Variables for the consistency template.
	 */
	private function prepare_consistency_data( array $request, array $messages = array() ): array {
		$sets = $this->get_translation_sets();

		$search                = '';
		$set                   = '';
		$project               = '';
		$search_case_sensitive = false;
		$notice_message        = $messages['notice_message'] ?? '';
		$error_message         = $messages['error_message'] ?? array();

		if ( isset( $request['search'] ) && is_string( $request['search'] ) && '' !== $request['search'] ) {
			$search = wp_unslash( $request['search'] );
		}

		if ( isset( $request['set'] ) && is_string( $request['set'] ) ) {
			$raw_set = wp_unslash( $request['set'] );
			if ( isset( $sets[ $raw_set ] ) ) {
				$set = $raw_set;
			}
		}

		if ( ! empty( $request['search_case_sensitive'] ) ) {
			$search_case_sensitive = true;
		}

		if ( ! empty( $request['project'] ) && is_scalar( $request['project'] ) && isset( self::PROJECTS[ (int) $request['project'] ] ) ) {
			$project = (int) $request['project'];
		}

		$locale        = '';
		$set_slug      = '';
		$locale_is_rtl = false;

		// Valid sets always consist of "locale/slug" (e.g. "de/default", "de/formal").
		if ( $set && str_contains( $set, '/' ) ) {
			list( $locale, $set_slug ) = explode( '/', $set, 2 );
			$gp_locale                 = GP_Locales::by_slug( $locale );
			$locale_is_rtl             = $gp_locale && 'rtl' === $gp_locale->text_direction;
		}

		$is_current_user_gte_for_locale = $this->is_user_gte_for_locale( get_current_user_id(), $locale );

		$results                    = [];
		$performed_search           = false;
		$translations               = [];
		$translations_unique        = [];
		$translations_unique_counts = [];

		if ( '' !== $search && $locale && $set_slug ) {
			$performed_search = true;
			$results          = $this->query(
				[
					'search'         => $search,
					'locale'         => $locale,
					'set_slug'       => $set_slug,
					'case_sensitive' => $search_case_sensitive,
					'project'        => $project,
				]
			);

			$translations               = wp_list_pluck( $results, 'translation' );
			$translations_unique_counts = array_count_values( $translations );

			arsort( $translations_unique_counts );
			$translations_unique = array_map( 'strval', array_keys( $translations_unique_counts ) );
		}

		$has_synced_plugin_projects = $this->has_synced_plugin_projects( wp_list_pluck( $results, 'project_path' ) );
		$plugin_sync_notice         = self::PLUGIN_SYNC_NOTICE;

		$projects = self::PROJECTS;

		unset( $request, $messages, $raw_set, $gp_locale );

		return get_defined_vars();
	}

	/**
	 * Retrieves a list of unique translation sets.
	 *
	 * Every locale and variant gets a set on wp/dev, so its sets stand in for
	 * the whole table, which is too large to group on a page load.
	 *
	 * @return array Array of translation sets keyed by 'locale/slug'.
	 */
	private function get_translation_sets() {
		$sets = wp_cache_get( 'translation-sets-v2', $this->cache_group );

		if ( empty( $sets ) ) {
			$wp_dev = GP::$project->by_path( 'wp/dev' );
			$_sets  = $wp_dev ? GP::$translation_set->by_project_id( $wp_dev->id ) : array();

			$sets = array();
			foreach ( $_sets as $set ) {
				if ( ! GP_Locales::exists( $set->locale ) ) {
					continue;
				}

				$key = "{$set->locale}/{$set->slug}";

				// Hide duplicate entries with more than one slash (e.g. nl/formal/default).
				if ( substr_count( $key, '/' ) > 1 ) {
					continue;
				}

				$sets[ $key ] = $set->name;
			}

			if ( $sets ) {
				wp_cache_set( 'translation-sets-v2', $sets, $this->cache_group, DAY_IN_SECONDS );
			}
		}

		return $sets;
	}

	/**
	 * Performs the search query.
	 *
	 * @param array $args {
	 *     Query arguments.
	 *
	 *     @type string $search         The exact original string to search for.
	 *     @type string $locale         The locale slug.
	 *     @type string $set_slug       The translation set slug.
	 *     @type bool   $case_sensitive Whether to perform a case-sensitive search.
	 *     @type int    $project        Optional. Project ID to limit results to.
	 * }
	 * @return array Array of query result objects.
	 */
	private function query( $args ) {
		global $wpdb;

		$case_sensitive_where = '';
		$project_where        = '';
		$query_params         = [ $args['search'] ];

		if ( $args['case_sensitive'] ) {
			$case_sensitive_where = 'AND CAST( o.singular AS CHAR CHARACTER SET binary ) = CAST( %s AS CHAR CHARACTER SET binary )';
			$query_params[]       = $args['search'];
		}

		$query_params[] = $args['locale'];
		$query_params[] = $args['set_slug'];

		// Hidden originals are for project writers only; results span projects, so only admins see them here.
		$priority_where = GP::$permission->current_user_can( 'admin' ) ? '' : 'AND o.priority > -2';

		if ( ! empty( $args['project'] ) ) {
			$project = GP::$project->get( (int) $args['project'] );
			if ( ! $project || empty( $project->path ) ) {
				return [];
			}

			// Some projects, like patterns/core, hold their strings themselves rather than in sub-projects.
			$project_where  = 'AND ( p.path = %s OR p.path LIKE %s )';
			$query_params[] = $project->path;
			$query_params[] = $wpdb->esc_like( $project->path ) . '/%';
		}

		$query = "
			SELECT
				p.name AS project_name,
				p.id AS project_id,
				p.path AS project_path,
				p.parent_project_id AS project_parent_id,
				o.singular AS original_singular,
				o.plural AS original_plural,
				o.context AS original_context,
				o.comment AS original_comment,
				o.id AS original_id,
				t.translation_0 AS translation,
				t.date_added AS translation_added,
				t.id AS translation_id
			FROM {$wpdb->gp_originals} AS o
			JOIN
				{$wpdb->gp_projects} AS p ON p.id = o.project_id
			JOIN
				{$wpdb->gp_translations} AS t ON o.id = t.original_id
			JOIN
				{$wpdb->gp_translation_sets} AS ts ON ts.id = t.translation_set_id AND ts.project_id = o.project_id
			WHERE
				p.active = 1
				AND t.status = 'current'
				AND o.status = '+active'
				AND o.singular = %s
				{$case_sensitive_where}
				AND ts.locale = %s
				AND ts.slug = %s
				{$priority_where}
				{$project_where}
			LIMIT 0, 500
		";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query string with dynamic clauses is safely prepared using $wpdb->prepare().
		$results = $wpdb->get_results( $wpdb->prepare( $query, $query_params ) );

		if ( ! $results ) {
			return [];
		}

		// Group by translation and project path. Done in PHP because it's faster than in MySQL.
		usort( $results, [ $this, '_sort_callback' ] );

		return $results;
	}

	/**
	 * Natural order sort callback.
	 *
	 * Compares items hierarchically by translation string, original context,
	 * and project path.
	 *
	 * @param object $a First object to compare.
	 * @param object $b Second object to compare.
	 * @return int Less than 0 if $a is less than $b, 0 if equal, greater than 0 otherwise.
	 */
	public function _sort_callback( $a, $b ) {
		$sort = strnatcmp( (string) $a->translation, (string) $b->translation );

		if ( 0 === $sort ) {
			$sort = strnatcmp( (string) $a->original_context, (string) $b->original_context );
		}
		if ( 0 === $sort ) {
			$sort = strnatcmp( (string) $a->project_path, (string) $b->project_path );
		}

		return $sort;
	}

	/**
	 * Returns why a result can't be bulk updated, if it can't.
	 *
	 * @param object      $result        The search result to update.
	 * @param object|null $source_result The search result whose translation is used as replacement, if any has the same original plural.
	 * @return string The reason, or an empty string when the result can be updated.
	 */
	private function get_bulk_update_exception( $result, $source_result ): string {
		$comment = (string) $result->original_comment;

		if ( '' !== $comment ) {
			foreach ( self::PROTECTED_COMMENTS as $protected_comment => $reason ) {
				if ( false !== stripos( $comment, $protected_comment ) ) {
					return $reason;
				}
			}
		}

		// The plural forms are copied too, so they only fit originals with the same plural.
		if ( ! $source_result ) {
			return 'A translation cannot be updated because no translation with the selected text belongs to an original with the same plural form.';
		}

		return '';
	}

	/**
	 * Gets the reason why a replacement doesn't pass the GlotPress validation for an original, if any.
	 *
	 * The replacement comes from another original. With a case-insensitive search, that original
	 * can differ in case, for example in placeholders or HTML tags, so the replacement is checked
	 * against the original it's copied to.
	 *
	 * @param int             $original_id        ID of the original the replacement is copied to.
	 * @param \GP_Translation $source_translation The translation used as replacement.
	 * @param \GP_Locale|null $gp_locale          Locale of the translation set.
	 * @return string The reason, or an empty string when the replacement passes the validation.
	 */
	private function get_validation_exception( int $original_id, $source_translation, $gp_locale ): string {
		$original = GP::$original->get( $original_id );
		if ( ! $original || ! $gp_locale ) {
			return 'The replacement could not be checked against the original of this translation.';
		}

		$translations = array();
		foreach ( range( 0, GP::$translation->get_static( 'number_of_plural_translations' ) - 1 ) as $index ) {
			$translations[ $index ] = $source_translation->{"translation_$index"};
		}

		if ( isset( GP::$translation_errors ) && GP::$translation_errors->check( $original, $translations, $gp_locale ) ) {
			return 'The replacement has errors for the original of this translation.';
		}

		if ( GP::$translation_warnings->check( $original->singular, $original->plural, $translations, $gp_locale ) ) {
			return 'The replacement has warnings for the original of this translation.';
		}

		return '';
	}

	/**
	 * Determines if some project paths belong to plugin projects that are synced with a counterpart.
	 *
	 * The plugin directory syncs the translations of dev with stable and of dev-readme with
	 * stable-readme, in both directions, when a translation is saved.
	 *
	 * @param string[] $project_paths Project paths.
	 * @return bool
	 */
	private function has_synced_plugin_projects( array $project_paths ): bool {
		foreach ( $project_paths as $project_path ) {
			if ( preg_match( '#^wp-plugins/[^/]+/(dev|stable)(-readme)?$#', (string) $project_path ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Determines if a user is a General Translation Editor (GTE) for a locale.
	 *
	 * @param int    $user_id     User ID.
	 * @param string $locale_slug GlotPress locale slug.
	 * @return bool
	 */
	private function is_user_gte_for_locale( int $user_id, string $locale_slug ): bool {
		if ( ! $user_id || '' === $locale_slug ) {
			return false;
		}

		$locale = GP_Locales::by_slug( $locale_slug );
		if ( ! $locale ) {
			return false;
		}

		$sites   = get_sites(
			array(
				'locale'     => $locale->wp_locale,
				'network_id' => WPORG_GLOBAL_NETWORK_ID,
				'path'       => '/',
				'archived'   => 0,
				'deleted'    => 0,
				'fields'     => 'ids',
				'number'     => 1,
			)
		);
		$site_id = array_shift( $sites );
		if ( ! $site_id ) {
			return false;
		}

		$users = get_users(
			array(
				'blog_id'     => $site_id,
				'role'        => 'general_translation_editor',
				'include'     => array( $user_id ),
				'fields'      => 'ID',
				'count_total' => false,
			)
		);

		return ! empty( $users );
	}

	/**
	 * Notifies the bulk update to the Polyglots logs channel in Slack.
	 *
	 * @param string   $message Message with the updates.
	 * @param \WP_User $user    User that made the bulk update.
	 * @param string   $set     Translation set, as "locale/slug".
	 * @return void
	 */
	private function notify_to_slack( string $message, \WP_User $user, string $set ) {
		if ( ! function_exists( 'slack_dm' ) ) {
			return;
		}

		$message = "<https://profiles.wordpress.org/{$user->user_nicename}|{$user->display_name}> has made some bulk updates in *{$set}*. " . $message;
		slack_dm( $message, $this->polyglots_logs_channel_id );
	}
}
