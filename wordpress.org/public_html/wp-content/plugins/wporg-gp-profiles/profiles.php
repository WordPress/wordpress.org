<?php
/**
 * Plugin name: GlotPress: Profiles Activity Notifier
 * Description: Adds activity to profiles.wordpress.org when contributors do noteworthy things.
 * Author:      WordPress.org
 * License:     GPLv2 or later
 */

namespace WordPressdotorg\GlotPress\Profiles;

use WordPressdotorg\Profiles as Profiles_API;
use GP, GP_Translation, GP_Project, GP_Locale, GP_Translation_Set;

defined( 'WPINC' ) || die();

/*
 * Requests will always fail when in local environments, unless the dev is proxied. Proxied devs could test
 * locally if they're careful (especially with user IDs), but it's better to test on w.org sandboxes with
 * test accounts. That prevents real profiles from having test data accidentally added to them.
 */
if ( 'local' === wp_get_environment_type() ) {
	return;
}

add_action( 'plugins_loaded', __NAMESPACE__ . '\register_callbacks' );

function register_callbacks() : void {
	// Ignore programmatic actions, only notify for user-initiated actions.
	if ( empty( $_POST ) || ! is_user_logged_in() || ! wp_using_themes() ) {
		return;
	}

	add_action( 'gp_translation_created', __NAMESPACE__ . '\add_single_translation_activity' );
	add_action( 'gp_translation_saved', __NAMESPACE__ . '\add_single_translation_activity', 10, 2 );
	add_action( 'gp_translation_set_bulk_action_post', __NAMESPACE__ . '\add_bulk_translation_activity', 10, 4 );
	add_action( 'gp_translations_imported', __NAMESPACE__ . '\add_import_activity', 10, 3 );
}

/**
 * Add a activity when strings are suggested and approved.
 */
function add_single_translation_activity( GP_Translation $new_translation, ?GP_Translation $previous_translation = null ) : void {
	if ( ! should_notify( $new_translation->user_id ) ) {
		return;
	}

	$current_user_is_editor = GP::$permission->current_user_can(
		'approve',
		'translation-set',
		$new_translation->translation_set_id
	);

	$activities            = array();
	$review_status         = gp_post( 'status' );
	$valid_review_statuses = array( 'current', 'rejected', 'fuzzy' );
	$is_reviewing          = $current_user_is_editor && get_current_user_id() !== $new_translation->user_id &&
	                         $review_status && in_array( $review_status, $valid_review_statuses, true );

	/*
	 * Regular user is suggesting a string.
	 *
	 * `GP_Route_Translation::translations_post` saves the translation as `waiting` for all users. Then, if the
	 * user is an editor, it saves it a second time to update the status to `current`. We can ignore the first save,
	 * to avoid two notifications for a single action.
	 *
	 * For everyone else, `GP_Translation::set_status( 'waiting' )` saves the new translation again, which fires
	 * `gp_translation_saved` from `waiting` to `waiting` right after `gp_translation_created`. Skip that save, or
	 * each suggestion is counted twice. Every suggestion creates a new translation, since identical current, waiting,
	 * fuzzy and rejected ones are refused, so it's still counted once. This also skips other saves from `waiting` to
	 * `waiting`, like the translator discarding a warning on their own suggestion, which aren't new suggestions.
	 */
	$is_waiting_resave = isset( $previous_translation->status ) && 'waiting' === $previous_translation->status;

	if ( 'waiting' === $new_translation->status && ! $current_user_is_editor && ! $is_waiting_resave ) {
		$activities[] = array(
			'component' => 'glotpress',
			'type'      => 'glotpress_translation_suggested',
			'user_id'   => $new_translation->user_id,
		);

	// Editor is approving a suggested string.
	// Avoid sending a notification when a `current` post is re-saved, like when dismissing warnings.
	} elseif ( 'current' === $new_translation->status && isset( $previous_translation->status ) && 'current' !== $previous_translation->status ) {
		$activities[] = array(
			'component' => 'glotpress',
			'type'      => 'glotpress_translation_approved',
			'user_id'   => $new_translation->user_id,
		);
	}

	if ( $is_reviewing ) {
		$activities[] = array(
			'component' => 'glotpress',
			'type'      => 'glotpress_translation_reviewed',
			'user_id'   => get_current_user_id(),
		);
	}

	if ( empty( $activities ) ) {
		return;
	}

	$translation_set = GP::$translation_set->get( $new_translation->translation_set_id );

	$request_body = array(
		'action'    => 'wporg_handle_activity',
		'component' => 'glotpress',
		'activities' => add_project_details( $activities, $translation_set ),
	);

	Profiles_API\queue( $request_body );
}

/**
 * Determine if a notification should be sent for the current `gp_translation_{created|saved}` action.
 *
 * This isn't needed for `gp_translation_set_bulk_action_post` callbacks, since that only gets triggered by the
 * normal UI flow.
 *
 * @param mixed $user_id Accept mixed so that callers don't have to check the type. `get_userdata()` will do that.
 */
function should_notify( $user_id ) : bool {
	$notify = true;

	/*
	 * `GP_Route_Translation::translations_post()` runs at `template_redirect:10`, and processes user-initiated
	 * actions. After that point, other code -- like
	 * `WordPressdotorg\GlotPress\Plugin_Directory\Sync\Translation_Sync\sync_translations` -- may create
	 * translations programmatically.
	 */
	if ( did_action( 'get_header' ) || did_action( 'shutdown' ) ) {
		$notify = false;
	}

	$bulk_request   = gp_post( 'bulk', null );
	$import_request = isset( $_FILES['import-file'] );

	// Bulk actions are handled by `add_bulk_translation_activity()`, and imports by `add_import_activity()`.
	if ( $bulk_request || $import_request ) {
		$notify = false;
	}

	if ( ! get_userdata( $user_id ) ) {
		$notify = false;
	}

	return $notify;
}

/**
 * Add activity when bulk actions are performed.
 */
function add_bulk_translation_activity( GP_Project $project, GP_Locale $locale, GP_Translation_Set $translation_set, array $bulk ) : void {
	if ( ! in_array( $bulk['action'], array( 'approve', 'reject', 'fuzzy' ) ) ) {
		return;
	}

	$activities      = array();
	$translation_ids = array();

	foreach ( $bulk['row-ids'] as $row_id ) {
		$parts             = explode( '-', $row_id );
		$translation_ids[] = intval( $parts[1] ?? 0 );
	}

	// Untranslated rows have no translation, so a selection of only those has nothing to report.
	$translation_ids = array_filter( $translation_ids );
	if ( ! $translation_ids ) {
		return;
	}

	$translations = GP::$translation->find_many(
		sprintf( 'id IN ( %s )', implode( ',', $translation_ids ) )
	);

	if ( 'approve' === $bulk['action'] ) {
		$activities = get_bulk_approve_activities( $translations );
	}

	$activities[] = array(
		'component' => 'glotpress',
		'type'      => 'glotpress_translation_reviewed',
		'user_id'   => get_current_user_id(),
		'bump'      => count( $translations ),
	);

	$request_body = array(
		'action'     => 'wporg_handle_activity',
		'component'  => 'glotpress',
		'activities' => add_project_details( $activities, $translation_set ),
	);

	Profiles_API\queue( $request_body );
}

/**
 * Add activity when a translation file is imported.
 *
 * Imports skip the activity for each string (see `should_notify()`), so they're counted here, in one request.
 *
 * GlotPress passes the created translations since 4.1.0, and the waiting translations an import approves since
 * 4.2.0. With older versions there's nothing to count, as before.
 *
 * @param int   $translation_set_id       The ID of the translation set the file was imported into.
 * @param int[] $created_translation_ids  The IDs of the translations the import created.
 * @param int[] $approved_translation_ids The IDs of the waiting translations the import approved.
 */
function add_import_activity( $translation_set_id, $created_translation_ids = array(), $approved_translation_ids = array() ): void {
	// Only count files that someone uploaded, not translations imported by scripts during the request.
	// The import route has already checked the nonce, and the file isn't read here.
	if ( ! isset( $_FILES['import-file'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
		return;
	}

	$translation_ids = array_filter( array_map( 'intval', array_merge( (array) $created_translation_ids, (array) $approved_translation_ids ) ) );

	if ( empty( $translation_ids ) ) {
		return;
	}

	$translations = GP::$translation->find_many(
		sprintf( 'id IN ( %s )', implode( ',', array_unique( $translation_ids ) ) )
	);

	$activities = get_import_activities( $translations, get_current_user_id() );

	if ( empty( $activities ) ) {
		return;
	}

	$request_body = array(
		'action'     => 'wporg_handle_activity',
		'component'  => 'glotpress',
		'activities' => add_project_details( $activities, GP::$translation_set->get( $translation_set_id ) ),
	);

	Profiles_API\queue( $request_body );
}

/**
 * Generate the activities payload for an import.
 *
 * Counted the same way as the editor counts each string:
 *  - The importer's current translations are translated (approved) strings, like a validator saving them one by one.
 *  - The importer's waiting translations are suggestions.
 *  - Someone else's waiting translation that the import approved is translated for them, and reviewed for the importer.
 *
 * Fuzzy translations, like those with errors, aren't counted, as the editor doesn't count them either.
 *
 * @param GP_Translation[] $translations The translations the import created or approved.
 * @param int              $importer_id  The user who imported the file.
 * @return array[] The activities.
 */
function get_import_activities( array $translations, int $importer_id ): array {
	$counts = array();

	foreach ( $translations as $translation ) {
		$user_id = (int) $translation->user_id;

		if ( ! get_userdata( $user_id ) ) {
			continue;
		}

		if ( 'current' === $translation->status ) {
			$counts[ $user_id ]['glotpress_translation_approved'] = ( $counts[ $user_id ]['glotpress_translation_approved'] ?? 0 ) + 1;

			if ( $user_id !== $importer_id ) {
				$counts[ $importer_id ]['glotpress_translation_reviewed'] = ( $counts[ $importer_id ]['glotpress_translation_reviewed'] ?? 0 ) + 1;
			}
		} elseif ( 'waiting' === $translation->status && $user_id === $importer_id ) {
			$counts[ $user_id ]['glotpress_translation_suggested'] = ( $counts[ $user_id ]['glotpress_translation_suggested'] ?? 0 ) + 1;
		}
	}

	$activities = array();

	foreach ( $counts as $user_id => $types ) {
		foreach ( $types as $type => $count ) {
			$activities[] = array(
				'component' => 'glotpress',
				'type'      => $type,
				'user_id'   => $user_id,
				'bump'      => $count,
			);
		}
	}

	return $activities;
}

/**
 * Generate the activities payload for bulk approval actions.
 */
function get_bulk_approve_activities( array $translations ) : array {
	$type             = 'glotpress_translation_approved';
	$user_type_counts = array();
	$activities       = array();

	foreach ( $translations as $translation ) {
		// `GP_Route_Translation::_bulk_approve()` tracks which `set_status()` calls succeed, but that information
		// isn't passed to this callback. Check this just in case any of them failed.
		if ( 'current' !== $translation->status ) {
			continue;
		}

		$user_id = $translation->user_id;

		if ( ! get_userdata( $user_id ) ) {
			continue;
		}

		if ( isset( $user_type_counts[ $user_id ][ $type ] ) ) {
			$user_type_counts[ $user_id ][ $type ]++;
		} else {
			$user_type_counts[ $user_id ][ $type ] = 1;
		}
	}

	foreach ( $user_type_counts as $user_id => $types ) {
		foreach ( $types as $type => $count ) {
			$activities[] = array(
				'component' => 'glotpress',
				'type'      => $type,
				'user_id'   => $user_id,
				'bump'      => $count,
			);
		}
	}

	return $activities;
}

/**
 * Add the project and locale to each activity, so the profile can name and link them.
 *
 * @param array                    $activities      The activities to send.
 * @param GP_Translation_Set|false $translation_set The translation set of the strings.
 * @return array The activities.
 */
function add_project_details( array $activities, $translation_set ): array {
	$details = get_project_details( $translation_set );

	if ( ! $details ) {
		return $activities;
	}

	foreach ( $activities as $key => $activity ) {
		$activities[ $key ] = array_merge( $activity, $details );

		// Reviewing doesn't add someone to the project's contributors, so only translators get a link to their row.
		if ( 'glotpress_translation_reviewed' !== $activity['type'] ) {
			$user = get_userdata( $activity['user_id'] );

			if ( $user ) {
				$activities[ $key ]['project_url'] .= '#contributor-' . $user->user_nicename;
			}
		}
	}

	return $activities;
}

/**
 * Get the project a translation set belongs to, the same way the Translations section on profiles lists it.
 *
 * @param GP_Translation_Set|false $translation_set The translation set of the strings.
 * @return array Empty if the project isn't found.
 */
function get_project_details( $translation_set ): array {
	if ( empty( $translation_set->project_id ) ) {
		return array();
	}

	$project = GP::$project->get( $translation_set->project_id );

	if ( ! $project ) {
		return array();
	}

	// Use the parent project, like wp-plugins/akismet instead of wp-plugins/akismet/stable.
	$root_path = implode( '/', array_slice( explode( '/', $project->path ), 0, 2 ) );

	// A locale page lists the contributors of its project and its direct sub-projects, so link a sub-project's parent.
	$link_path = $root_path === $project->path ? $root_path : dirname( $project->path );

	if ( $root_path !== $project->path ) {
		$project = GP::$project->by_path( $root_path );

		if ( ! $project ) {
			return array();
		}
	}

	$name = $project->name;

	// Core projects are named after the branch, like "7.1.x - Development".
	if ( str_starts_with( $project->path, 'wp/' ) ) {
		$name = 'WordPress ' . $name;
	}

	return array(
		'project_name'   => $name,
		'project_key'    => $root_path . '/' . $translation_set->locale . '/' . $translation_set->slug,
		'project_url'    => gp_url_join( gp_url_public_root(), 'locale', $translation_set->locale, $translation_set->slug, $link_path ),
		'project_locale' => $translation_set->name,
	);
}
