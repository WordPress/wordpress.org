<?php

namespace WordPressdotorg\GlotPress\Plugin_Directory\Sync;

use GP;
use GP_Locales;
use GP_Translation;
use Translation_Entry;
use WordPressdotorg\GlotPress\Plugin_Directory\Plugin;

class Translation_Sync {

	private $queue = [];

	public $project_mapping = [
		'dev'           => 'stable',
		'stable'        => 'dev',
		'dev-readme'    => 'stable-readme',
		'stable-readme' => 'dev-readme',
	];

	public function register_events() {
		add_action( 'gp_translation_created', [ $this, 'queue_translation_for_sync' ], 5 );
		add_action( 'gp_translation_saved', [ $this, 'queue_translation_for_sync' ], 5 );
		add_action( 'gp_originals_imported', [ $this, 'trigger_translation_sync_on_originals_import' ], 5, 5 );

		add_action( 'wporg_translate_sync_plugin_translations', [ $this, 'sync_plugin_translations_on_commit' ] );

		add_action( 'shutdown', [ $this, 'sync_translations' ] );
	}

	/**
	 * Triggers a translation sync from dev to stable when originals get imported.
	 *
	 * @param string $project_id          Project ID the import was made to.
	 * @param int    $originals_added     Number or total originals added.
	 * @param int    $originals_existing  Number of existing originals updated.
	 * @param int    $originals_obsoleted Number of originals that were marked as obsolete.
	 * @param int    $originals_fuzzied   Number of originals that were close matches of old ones and thus marked as fuzzy.
	 */
	public function trigger_translation_sync_on_originals_import( $project_id, $originals_added, $originals_existing, $originals_obsoleted, $originals_fuzzied ) {
		if ( ! $originals_added && ! $originals_existing && ! $originals_fuzzied && ! $originals_obsoleted ) {
			return;
		}

		$project = GP::$project->get( $project_id );
		if ( ! $project || ! Plugin::project_is_plugin( $project->path ) ) {
			return;
		}

		// Sync translations only if the stable project was updated.
		if ( str_ends_with( $project->path, '/dev' ) || str_ends_with( $project->path, '/dev-readme' ) ) {
			return;
		}

		$project_parts  = explode( '/', $project->path ); // wp-plugins/$plugin_slug/$branch
		$plugin_slug    = $project_parts[1];
		$plugin_project = $project_parts[1] . '/' . $this->project_mapping[ $project_parts[2] ];

		wp_schedule_single_event( time() + 5, 'wporg_translate_sync_plugin_translations', [
			[
				'plugin'     => $plugin_slug,
				'gp_project' => $plugin_project,
			],
		] );
	}

	/**
	 * Starts the sync of plugin translations between two projects.
	 *
	 * Gets triggered by the cron API and the hook `wporg_translate_sync_plugin_translations`.
	 *
	 * @param array $args Arguments from the job. Should include the path
	 *                    of the GP project.
	 * @return bool False on failure, true on success.
	 */
	public function sync_plugin_translations_on_commit( $args ) {
		$project = GP::$project->by_path( Plugin::GP_MASTER_PROJECT . '/' . $args['gp_project'] );
		if ( ! $project ) {
			return false;
		}

		$translation_sets = GP::$translation_set->by_project_id( $project->id );
		if ( ! $translation_sets ) {
			return false;
		}

		$timestamp        = time();
		$message          = '';
		$project_dest     = $this->get_dev_or_stable_project( $project->path );
		$source_originals = null;
		$dest_originals   = null;
		$is_check_enabled = (bool) $project_dest;
		$is_check_proven  = false;
		$not_in_sync      = 0;

		foreach ( $translation_sets as $translation_set ) {
			// Starting a process is slow, don't do it for a locale which has nothing to sync.
			$is_in_sync = false;
			if ( $is_check_enabled ) {
				$source_originals ??= $this->get_active_originals( $project->id );
				$dest_originals   ??= $this->get_active_originals( $project_dest->id );

				$is_in_sync = $this->is_translation_set_in_sync( $translation_set, $source_originals, $project_dest, $dest_originals );
				if ( $is_in_sync && $is_check_proven ) {
					$not_in_sync = 0;
					continue;
				}
			}

			if ( 0 == $translation_set->current_count() ) {
				continue;
			}

			// Originals may change while the process below runs, so load them again for the next locale.
			$source_originals = null;
			$dest_originals   = null;

			// Sync translations in a separate process.
			$cmd        = WPORGTRANSLATE_WPCLI . ' wporg-translate sync-plugin-translations ' . escapeshellarg( $args['gp_project'] ) . ' ' . escapeshellarg( $translation_set->locale ) . ' --set=' . escapeshellarg( $translation_set->slug ) . ' 2>&1';
			$output     = [];
			$return_var = 0;
			exec( $cmd, $output, $return_var );
			$output = array_filter( $output, fn( $line ) => ! str_starts_with( $line, '0 translations' ) );
			if ( $return_var ) {
				$message .= 'Failure: ' . implode( "\n", $output ) . "\n";
			} elseif ( $output ) {
				$message .= implode( "\n", $output ) . "\n";
			}

			if ( $is_in_sync ) {
				// The first time, the command has to agree. If it doesn't, GlotPress imports differently than the check expects.
				$is_check_proven  = ! $return_var && ! $output;
				$is_check_enabled = $is_check_proven;
				$not_in_sync      = 0;
			} elseif ( ++$not_in_sync >= 10 ) {
				// Most likely all locales have something to sync, so don't spend time on checking the rest.
				$is_check_enabled = false;
			}
		}

		$message = trim( $message );
		if ( ! $message ) {
			$message = 'No translations are available to sync.';
		}

		$type = str_ends_with( $project->path, '/dev-readme' ) ? 'readme' : 'code';

		$attachment = [
			'title'      => "Translation sync for {$type} of {$args['plugin']}",
			'title_link' => "https://translate.wordpress.org/projects/wp-plugins/{$args['plugin']}",
			'text'       => $message,
			'fallback'   => "Translations for {$type} of {$args['plugin']} were synced.",
			'color'      => '#00a0d2',
			'mrkdwn_in'  => [ 'text' ],
			'ts'         => $timestamp,
		];
		$this->slack( $attachment );

		return true;
	}

	/**
	 * Whether syncing a translation set would leave the counterpart project unchanged.
	 *
	 * Follows what `wporg-translate sync-plugin-translations` does through GP_Translation_Set::import(): strings are
	 * matched by the key of their Translation_Entry, and only a translation which differs gets imported. Returns false
	 * whenever that can't be told for sure, including after a failed query, so that the command decides.
	 *
	 * @param \GP_Translation_Set $translation_set  The translation set to sync from.
	 * @param array               $source_originals Originals of the source project, see get_active_originals().
	 * @param \GP_Project         $project_dest     The project to sync to.
	 * @param array               $dest_originals   Originals of the destination project, see get_active_originals().
	 * @return bool True if there is nothing to sync, false if there is or might be.
	 */
	private function is_translation_set_in_sync( $translation_set, $source_originals, $project_dest, $dest_originals ) {
		// Without any originals the query has failed or the project is empty.
		if ( ! $source_originals['keys'] || ! $dest_originals['keys'] ) {
			return false;
		}

		// Whether the command sees hidden strings depends on the user, so there has to be another one.
		$hidden_keys         = array_flip( $source_originals['hidden'] );
		$source_translations = [];
		$has_visible         = false;
		foreach ( $this->get_comparable_translations( $translation_set->id ) as $row ) {
			$key = $source_originals['keys'][ $row['original_id'] ] ?? null;
			if ( null !== $key && 'current' === $row['status'] ) {
				$source_translations[] = [ $key, array_slice( $row, 2 ) ];
				$has_visible           = $has_visible || ! isset( $hidden_keys[ $key ] );
			}
		}

		if ( ! $has_visible ) {
			return false;
		}

		$translation_set_dest = GP::$translation_set->by_project_id_slug_and_locale( $project_dest->id, $translation_set->slug, $translation_set->locale );
		if ( ! $translation_set_dest || ! GP_Locales::by_slug( $translation_set->locale ) ) {
			return false;
		}

		// False marks strings for which the outcome is unclear.
		$dest_translations = array_fill_keys( $dest_originals['hidden'], false );
		foreach ( $this->get_comparable_translations( $translation_set_dest->id ) as $row ) {
			$key = $dest_originals['keys'][ $row['original_id'] ] ?? null;
			if ( null === $key ) {
				continue;
			}

			// A translation with warnings or errors gets compared to waiting and fuzzy ones too, not only to the current one.
			$translation = 'current' === $row['status'] ? array_slice( $row, 2 ) : false;
			if ( isset( $dest_translations[ $key ] ) && $dest_translations[ $key ] !== $translation ) {
				$translation = false;
			}

			$dest_translations[ $key ] = $translation;
		}

		// Strings which don't exist in the destination project aren't imported.
		$dest_keys    = array_flip( $dest_originals['keys'] );
		$has_compared = false;
		foreach ( $source_translations as [ $key, $translation ] ) {
			if ( ! isset( $dest_keys[ $key ] ) ) {
				continue;
			}

			if ( ( $dest_translations[ $key ] ?? false ) !== $translation ) {
				return false;
			}

			$has_compared = true;
		}

		if ( ! $has_compared ) {
			return false;
		}

		// The import does this even if nothing was imported.
		gp_clean_translation_set_cache( $translation_set_dest->id );

		return true;
	}

	/**
	 * Retrieves the keys of the active originals of a project.
	 *
	 * @param int $project_id Project ID.
	 * @return array {
	 *     @type string[] $keys   Keys of all active originals, indexed by original ID.
	 *     @type string[] $hidden Keys of the originals which are hidden from users without write access.
	 * }
	 */
	private function get_active_originals( $project_id ) {
		global $wpdb;

		$originals = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, singular, context, priority FROM {$wpdb->gp_originals} WHERE project_id = %d AND status = '+active'",
				$project_id
			)
		);

		$keys   = [];
		$hidden = [];
		foreach ( (array) $originals as $original ) {
			$entry = new Translation_Entry(
				[
					'singular' => $original->singular,
					'context'  => $original->context,
				]
			);

			$keys[ $original->id ] = $entry->key();
			if ( $original->priority <= -2 ) {
				$hidden[] = $entry->key();
			}
		}

		return compact( 'keys', 'hidden' );
	}

	/**
	 * Retrieves the translations of a translation set which the import may compare with.
	 *
	 * @param int $translation_set_id Translation set ID.
	 * @return array[] Rows with the original ID and the status, followed by all plural forms.
	 */
	private function get_comparable_translations( $translation_set_id ) {
		global $wpdb;

		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT original_id, status, translation_0, translation_1, translation_2, translation_3, translation_4, translation_5
				FROM {$wpdb->gp_translations}
				WHERE translation_set_id = %d AND status IN ( 'current', 'waiting', 'fuzzy' )",
				$translation_set_id
			),
			ARRAY_A
		);
	}

	/**
	 * Adds a translation to a cache purge queue when a translation was created
	 * or updated.
	 *
	 * @param \GP_Translation $translation Created/updated translation.
	 */
	public function queue_translation_for_sync( $translation ) {
		global $wpdb;

		// Only statuses GlotPress gates on `approve`; one a user can set without it must not cross projects.
		$allowed_statuses = array( 'current', 'rejected', 'changesrequested' );
		
		// Do not propagate waiting translations and other translations with warnings.
		if ( ! in_array( $translation->status, $allowed_statuses ) || ! empty( $translation->warnings ) ) {
			return;
		}

		$project = GP::$project->one(
			"SELECT p.* FROM {$wpdb->gp_projects} AS p JOIN {$wpdb->gp_originals} AS o ON o.project_id = p.id WHERE o.id = %d",
			$translation->original_id
		);

		if ( ! $project ) {
			return;
		}

		if ( ! Plugin::project_is_plugin( $project->path ) ) {
			return;
		}

		$this->queue[ $project->path ][ $translation->id ] = $translation;
	}

	/**
	 * Syncs translations between two plugin projects.
	 */
	public function sync_translations() {
		if ( empty( $this->queue ) ) {
			return;
		}

		// Avoid recursion.
		remove_action( 'gp_translation_created', [ $this, 'queue_translation_for_sync' ], 5 );
		remove_action( 'gp_translation_saved', [ $this, 'queue_translation_for_sync' ], 5 );

		foreach ( $this->queue as $project_path => $translations ) {
			$project = $this->get_dev_or_stable_project( $project_path );
			if ( ! $project ) {
				continue;
			}

			foreach ( $translations as $translation ) {
				$original = GP::$original->get( $translation->original_id );
				if ( ! $original ) {
					continue;
				}

				$translation_set = GP::$translation_set->get( $translation->translation_set_id );
				if ( ! $translation_set ) {
					continue;
				}

				$original_counterpart = GP::$original->by_project_id_and_entry(
					$project->id,
					$original,
					'+active'
				);

				if ( ! $original_counterpart ) {
					continue;
				}

				$translation_set_counterpart = GP::$translation_set->by_project_id_slug_and_locale(
					$project->id,
					$translation_set->slug,
					$translation_set->locale
				);

				if ( ! $translation_set_counterpart ) {
					continue;
				}

				$this->copy_translation_into_set( $translation, $translation_set_counterpart, $original_counterpart );
			}
		}
	}

	/**
	 * Duplicates a translation to another translation set.
	 *
	 * @param \GP_Translation     $translation         The translation which should be duplicated.
	 * @param \GP_Translation_Set $new_translation_set The new translation set.
	 * @param \GP_Original        $new_original        The new original.
	 * @return bool False on failure, true on success.
	 */
	private function copy_translation_into_set( $translation, $new_translation_set, $new_original ) {
		// Only propagate what the acting user could do in the destination; cron and CLI aren't acting for anyone.
		$is_system_run = ( defined( 'WP_CLI' ) && WP_CLI ) || wp_doing_cron();
		if ( ! $is_system_run && ! GP::$permission->current_user_can( 'approve', 'translation-set', $new_translation_set->id ) ) {
			return true;
		}

		$locale = GP_Locales::by_slug( $new_translation_set->locale );
		$new_translation = [];

		for ( $i = 0; $i < $locale->nplurals; $i++ ) {
			$new_translation[] = $translation->{"translation_{$i}"};
		}

		// Check if the translation already exists.
		$existing_translations = GP::$translation->find( [
			'translation_set_id' => $new_translation_set->id,
			'original_id'        => $new_original->id,
			'status'             => [ 'current', 'waiting', 'fuzzy', 'changesrequested' ],
		] );

		foreach ( $existing_translations as $_existing_translation ) {
			$existing_translation = [];
			for ( $i = 0; $i < $locale->nplurals; $i++ ) {
				$existing_translation[] = $_existing_translation->{"translation_{$i}"};
			}

			if ( $existing_translation === $new_translation ) {
				// Translations are only synced if they have no warnings.
				// If the existing translation still has warnings discard them automatically.
				if ( $_existing_translation->warnings ) {
					$_existing_translation->warnings = null;
					$_existing_translation->save();
				}

				if ( 'current' == $translation->status ) {
					$_existing_translation->set_as_current();

				} elseif ( 'changesrequested' == $translation->status ) {
					$_existing_translation->set_as_changesrequested();

				} else {
					$_existing_translation->set_status( $translation->status );
				}

				gp_clean_translation_set_cache( $new_translation_set->id );

				return true;
			}
		}

		// Do not create a new translation if it is not current
		if ( 'current' !== $translation->status ) {
			return true;
		}

		// Create a new translation.
		$copy = new GP_Translation( $translation->fields() );
		$copy->original_id = $new_original->id;
		$copy->translation_set_id = $new_translation_set->id;
		$copy->status = $translation->status;

		$translation = GP::$translation->create( $copy );
		if ( ! $translation ) {
			return false;
		}

		do_action( 'wporg_translate_translation_synced', $copy, $translation );

		$translation->set_status($copy->status);
		gp_clean_translation_set_cache( $new_translation_set->id );

		return true;
	}

	/**
	 * Retrieves the counterpart of a plugin project.
	 *
	 * @param string $project_path The path of a plugin project.
	 * @return \GP_Project|null A project on success, null on failure.
	 */
	public function get_dev_or_stable_project( $project_path ) {
		static $project_cache;

		if ( null === $project_cache ) {
			$project_cache = [];
		}

		if ( isset( $project_cache[ $project_path ] ) ) {
			return $project_cache[ $project_path ];
		}

		$project = basename( $project_path );
		$counterpart = $this->project_mapping[ $project ];
		$new_project_path = preg_replace( "#/{$project}$#", "/$counterpart", $project_path, 1 );

		$project = GP::$project->by_path( $new_project_path );
		$project_cache[ $project_path ] = $project;

		return $project;
	}

	/**
	 * Sends a notifcation to the Slack channel.
	 *
	 * @param array $attachment The attachment of a notification.
	 */
	private function slack( $attachment ) {
		if ( ! defined( 'GLOTPRESS_SLACK_WEBHOOK' ) ) {
			return;
		}

		require_once API_WPORGPATH . 'includes/slack-config.php';
		$send = new \Dotorg\Slack\Send( GLOTPRESS_SLACK_WEBHOOK );
		$send->add_attachment( $attachment );
		$send->set_username( 'Plugin Translation Sync' );
		$send->set_icon( ':repeat:' );
		$send->send( '#meta-language-packs' );
	}
}
