<?php
/**
 * Plugin Name: Rosetta Page Sync
 * Description: Copies WordPress.org’s static pages to the Rosetta sites, and release pages as soon as they change.
 *
 * Loaded on WordPress.org only, by its site-specific mu-plugin. Originally written for https://meta.trac.wordpress.org/ticket/3046.
 *
 * @package WordPressdotorg\MU_Plugins\Rosetta_Page_Sync
 */

declare( strict_types = 1 );

namespace WordPressdotorg\MU_Plugins\Rosetta_Page_Sync;

/**
 * Pages to sync, by path without a trailing slash. Parents must come before their children.
 */
const PAGES = array(
	'/about',
	'/about/logos',
	'/about/domains',
	'/about/etiquette',
	'/about/features',
	'/about/history',
	'/about/license',
	'/about/philosophy',
	'/about/privacy',
	'/about/privacy/cookies',
	'/about/requirements',
	'/about/roadmap',
	'/about/security',
	'/about/stats',
	'/about/accessibility',
	'/blocks',
	'/download',
	'/download/beta-nightly',
	'/download/counter',
	'/download/releases', // The individual release pages come from CHILDREN_OF.
	'/download/source',
	'/education',
	'/education/campus-connect',
	'/education/credits',
	'/education/student-clubs',
	'/40-percent-of-web',
	'/remembers',
	'/cli',
);

/**
 * Parents whose published and scheduled children are synced too, if their slug matches the pattern.
 */
const CHILDREN_OF = array(
	'/download/releases' => '/^\d+-\d+$/', // Release pages, eg. 7-1.
);

/**
 * Synced pages to remove from the Rosetta sites, by path without a trailing slash.
 */
const PAGES_TO_DELETE = array(
	'/about/gpl', // This was included in the original test.wordpress.org content, but wasn't supposed to.
	'/about/swag',
	'/about/testimonials',
);

/**
 * Whether a path is a child page that's synced through CHILDREN_OF.
 *
 * @param string $path Page path, without a trailing slash.
 * @return bool
 */
function is_synced_child( string $path ): bool {
	$parent = dirname( $path );

	return isset( CHILDREN_OF[ $parent ] ) && preg_match( CHILDREN_OF[ $parent ], basename( $path ) );
}

/**
 * Get the published or scheduled page at a path on the source site.
 *
 * Unlike get_page_by_path(), drafts that share the slug don't hide the page.
 *
 * @param string $path Page path, without a trailing slash.
 * @return \WP_Post|null
 */
function get_source_page( string $path ): ?\WP_Post {
	$candidates = get_posts(
		array(
			'post_type'   => 'page',
			'name'        => basename( $path ),
			'post_status' => array( 'publish', 'future' ),
			'numberposts' => -1,
		)
	);

	foreach ( $candidates as $candidate ) {
		if ( '/' . get_page_uri( $candidate ) === $path ) {
			return $candidate;
		}
	}

	return null;
}

/**
 * Get every page to sync from the source site, with each parent before its children.
 *
 * @return string[]|\WP_Error Page paths.
 */
function get_pages_to_sync(): array|\WP_Error {
	$pages = array();

	foreach ( PAGES as $path ) {
		$pages[] = $path;

		if ( ! isset( CHILDREN_OF[ $path ] ) ) {
			continue;
		}

		$parent = get_source_page( $path );
		if ( ! $parent ) {
			return new \WP_Error( 'missing_page', "Could not find {$path} on the source site." );
		}

		$children = get_posts(
			array(
				'post_type'   => 'page',
				'post_parent' => $parent->ID,
				'post_status' => array( 'publish', 'future' ),
				'numberposts' => -1,
				'orderby'     => 'ID',
				'order'       => 'ASC',
			)
		);

		foreach ( $children as $child ) {
			if ( preg_match( CHILDREN_OF[ $path ], $child->post_name ) ) {
				$pages[] = $path . '/' . $child->post_name;
			}
		}
	}

	return $pages;
}

/**
 * Narrow the pages to sync and delete down to the requested ones.
 *
 * @param string[] $requested Paths or URLs.
 * @param string[] $pages     Every page to sync.
 * @return array|\WP_Error Pages to sync and pages to delete, each in sync order.
 */
function filter_requested( array $requested, array $pages ): array|\WP_Error {
	$paths = array();

	foreach ( $requested as $request ) {
		$path = trim( $request );

		// Accept a pasted URL as readily as a path.
		if ( preg_match( '#^https?://#i', $path ) ) {
			$path = (string) wp_parse_url( $path, PHP_URL_PATH );
		}

		$path    = '/' . trim( $path, '/' );
		$paths[] = $path;

		if ( in_array( $path, $pages, true ) || in_array( $path, PAGES_TO_DELETE, true ) ) {
			continue;
		}

		// Any child of a synced page can be requested; get_source_fields() checks that it exists.
		$parent = dirname( $path );
		if ( ! in_array( $parent, $pages, true ) ) {
			return new \WP_Error( 'not_synced', "Refusing to sync {$path}: it isn’t listed, and its parent {$parent} isn’t synced either." );
		}

		if ( isset( CHILDREN_OF[ $parent ] ) && ! preg_match( CHILDREN_OF[ $parent ], basename( $path ) ) ) {
			return new \WP_Error( 'not_synced', "Refusing to sync {$path}: it doesn’t match the pattern expected below {$parent}." );
		}

		// Right after its parent, which has to exist on the Rosetta sites first.
		array_splice( $pages, array_search( $parent, $pages, true ) + 1, 0, array( $path ) );
	}

	return array(
		array_values( array_intersect( $pages, $paths ) ),
		array_values( array_intersect( PAGES_TO_DELETE, $paths ) ),
	);
}

/**
 * Get the fields to copy for a page on the source site.
 *
 * @param string $path      Page path.
 * @param int    $author_id User the copies are attributed to.
 * @return array|\WP_Error Post fields, for wp_insert_post().
 */
function get_source_fields( string $path, int $author_id ): array|\WP_Error {
	$post = get_source_page( $path );

	if ( ! $post ) {
		return new \WP_Error( 'missing_page', "The page {$path} could not be found on the source site." );
	}

	$fields = array(
		'post_author'    => $author_id,
		// Without it, wp_insert_post() would keep the copy's current template.
		'page_template'  => $post->page_template ? $post->page_template : 'default',
		'post_name'      => $post->post_name,
		'post_title'     => $post->post_title,
		'post_content'   => $post->post_content,
		'post_type'      => $post->post_type,
		'post_status'    => $post->post_status,
		'comment_status' => $post->comment_status,
		'ping_status'    => $post->ping_status,
		// Each site derives its local post_date from this, in its own timezone.
		'post_date_gmt'  => $post->post_date_gmt,
	);

	return $fields;
}

/**
 * Get the sites to copy the pages to: main-test first, then the active locale sites.
 *
 * @return int[] Site IDs.
 */
function get_target_site_ids(): array {
	$site_ids = get_sites(
		array(
			'network_id'   => WPORG_GLOBAL_NETWORK_ID,
			'path'         => '/',
			'lang__not_in' => array( 0 ), // Locale sites have one; global.wordpress.org and translate.wordpress.org don't.
			'archived'     => 0,
			'deleted'      => 0,
			'spam'         => 0,
			'fields'       => 'ids',
			'number'       => 0,
		)
	);

	$site_ids = array_map( 'intval', $site_ids );

	// Not a Rosetta site, but synced first. get_site_by_path() falls back to the closest match.
	$main_test = get_site_by_path( get_site()->domain, '/main-test/' );
	if ( $main_test && '/main-test/' === $main_test->path ) {
		array_unshift( $site_ids, (int) $main_test->blog_id );
	}

	return array_values( $site_ids );
}

/**
 * Copy one page to the current site.
 *
 * @param string $path   Page path.
 * @param array  $fields Post fields from the source site.
 * @return string|\WP_Error What was done, for the log.
 */
function sync_page( string $path, array $fields ): string|\WP_Error {
	// wp_insert_post() would reject the template only after writing the post, skipping its status hooks.
	$template = $fields['page_template'];
	if ( 'default' !== $template && ! isset( wp_get_theme()->get_page_templates( null, 'page' )[ $template ] ) ) {
		return new \WP_Error( 'invalid_page_template', "Skipped {$path} on " . home_url() . ": the {$template} template isn’t available there." );
	}

	$parent_path = dirname( $path );

	if ( '/' === $parent_path ) {
		$fields['post_parent'] = 0;
	} else {
		$parent = get_page_by_path( $parent_path );
		if ( ! $parent ) {
			return new \WP_Error( 'missing_parent', "Could not find the parent of {$path} on " . home_url() );
		}
		$fields['post_parent'] = $parent->ID;
	}

	$existing = get_page_by_path( $path );
	$log      = '';

	if ( $existing && (int) $existing->post_author === $fields['post_author'] ) {
		$fields['ID'] = $existing->ID;
	} elseif ( $existing ) {
		// A page the locale made at the same path gets out of the way.
		$existing->post_status = 'draft';
		$existing->post_name  .= '-old-content';

		$moved = wp_update_post( $existing, true );
		if ( is_wp_error( $moved ) ) {
			return $moved;
		}

		$log = "Moved the locale’s page {$path} to draft {$existing->post_name}, then ";
	}

	$post_id = wp_insert_post( wp_slash( $fields ), true );
	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}

	return $log . ( isset( $fields['ID'] ) ? 'Updated ' : 'Created ' ) . home_url( "{$path}/" );
}

/**
 * Remove a synced page from the current site, if it's there.
 *
 * @param string $path      Page path.
 * @param int    $author_id User the copies are attributed to.
 * @return string Log line, or an empty string if there was nothing to remove.
 */
function delete_page( string $path, int $author_id ): string {
	$existing = get_page_by_path( $path );

	// Only synced pages, not ones the locale created at the same path.
	if ( ! $existing || (int) $existing->post_author !== $author_id ) {
		return '';
	}

	wp_delete_post( $existing->ID, false );

	return 'Removed ' . home_url( "{$path}/" );
}

/**
 * Turn a synced copy on the current site back into a draft, if it's live or scheduled.
 *
 * @param string $path      Page path.
 * @param int    $author_id User the copies are attributed to.
 * @return string|\WP_Error Log line, or an empty string if there was nothing to unpublish.
 */
function unpublish_page( string $path, int $author_id ): string|\WP_Error {
	$existing = get_page_by_path( $path );

	// Only synced pages, not ones the locale created at the same path.
	if ( ! $existing || (int) $existing->post_author !== $author_id || ! in_array( $existing->post_status, array( 'publish', 'future' ), true ) ) {
		return '';
	}

	$result = wp_update_post(
		array(
			'ID'          => $existing->ID,
			'post_status' => 'draft',
		),
		true
	);
	if ( is_wp_error( $result ) ) {
		return $result;
	}

	return 'Unpublished ' . home_url( "{$path}/" );
}

/**
 * Unpublish the copies of a release page that's no longer published on WordPress.org.
 *
 * @param string        $path Page path.
 * @param callable|null $log  Receives a line for each site.
 * @return \WP_Error|null Errors, or null if every copy was unpublished.
 */
function unpublish( string $path, ?callable $log = null ): ?\WP_Error {
	$author = get_user_by( 'login', 'wordpressdotorg' );
	if ( ! $author ) {
		return new \WP_Error( 'missing_user', 'Could not find the wordpressdotorg user.' );
	}

	$errors = new \WP_Error();
	$emails = pause_change_emails();
	$i      = 0;

	foreach ( get_target_site_ids() as $site_id ) {
		switch_to_blog( $site_id );

		$result = unpublish_page( $path, $author->ID );
		if ( is_wp_error( $result ) ) {
			$errors->add( $result->get_error_code(), $result->get_error_message() );
		} elseif ( $result && $log ) {
			$log( $result );
		}

		restore_current_blog();

		++$i;
		if ( 0 === $i % 20 ) {
			$GLOBALS['wpdb']->queries = array();
			wp_cache_flush_runtime();
		}
	}

	resume_change_emails( $emails );

	return $errors->has_errors() ? $errors : null;
}

/**
 * Unhook Email Post Changes, which would mail a diff of each copy to WordPress.org's admin email.
 *
 * @return array|null The callback to hook back up with resume_change_emails(), if it was hooked.
 */
function pause_change_emails(): ?array {
	if ( ! class_exists( 'Email_Post_Changes' ) ) {
		return null;
	}

	$callback = array( \Email_Post_Changes::init(), 'post_updated' );

	return remove_action( 'post_updated', $callback ) ? $callback : null;
}

/**
 * Hook Email Post Changes back up after pause_change_emails().
 *
 * @param array|null $callback What pause_change_emails() returned.
 */
function resume_change_emails( ?array $callback ): void {
	if ( $callback ) {
		add_action( 'post_updated', $callback, 10, 3 );
	}
}

/**
 * Sync pages from WordPress.org to main-test and the Rosetta sites.
 *
 * @param string[]      $requested Paths or URLs to sync. All pages if empty.
 * @param callable|null $log       Receives a line for each page and site.
 * @return \WP_Error|null Errors, or null if everything synced.
 */
function sync( array $requested = array(), ?callable $log = null ): ?\WP_Error {
	$author = get_user_by( 'login', 'wordpressdotorg' );
	if ( ! $author ) {
		return new \WP_Error( 'missing_user', 'Could not find the wordpressdotorg user.' );
	}

	$pages = get_pages_to_sync();
	if ( is_wp_error( $pages ) ) {
		return $pages;
	}

	$to_delete = PAGES_TO_DELETE;

	if ( $requested ) {
		$filtered = filter_requested( $requested, $pages );
		if ( is_wp_error( $filtered ) ) {
			return $filtered;
		}
		list( $pages, $to_delete ) = $filtered;
	}

	$fields = array();
	foreach ( $pages as $path ) {
		$fields[ $path ] = get_source_fields( $path, $author->ID );
		if ( is_wp_error( $fields[ $path ] ) ) {
			return $fields[ $path ];
		}
	}

	$errors   = new \WP_Error();
	$site_ids = get_target_site_ids();
	$total    = count( $site_ids ) * count( $fields );
	$done     = 0;
	$emails   = pause_change_emails();

	foreach ( $site_ids as $i => $site_id ) {
		switch_to_blog( $site_id );

		foreach ( $fields as $path => $page_fields ) {
			++$done;
			$result = sync_page( $path, $page_fields );

			if ( is_wp_error( $result ) ) {
				$errors->add( $result->get_error_code(), $result->get_error_message() );
			} elseif ( $log ) {
				$log( "{$done}/{$total} {$result}" );
			}
		}

		foreach ( $to_delete as $path ) {
			$result = delete_page( $path, $author->ID );
			if ( $result && $log ) {
				$log( $result );
			}
		}

		restore_current_blog();

		if ( 0 === ( $i + 1 ) % 20 ) {
			$GLOBALS['wpdb']->queries = array();
			wp_cache_flush_runtime();
		}
	}

	resume_change_emails( $emails );

	return $errors->has_errors() ? $errors : null;
}

/**
 * Queue a sync for a release page that changed.
 *
 * The copies the sync saves on the Rosetta sites, while switched to them, are left alone.
 *
 * @param \WP_Post $post Page that changed.
 */
function maybe_schedule_sync( \WP_Post $post ): void {
	if ( ms_is_switched() || 'page' !== $post->post_type || ! in_array( $post->post_status, array( 'publish', 'future' ), true ) ) {
		return;
	}

	schedule_sync( '/' . get_page_uri( $post ) );
}

/**
 * Queue a sync of a release page, which publishes or unpublishes its copies to match WordPress.org.
 *
 * @param string $path Page path.
 */
function schedule_sync( string $path ): void {
	if ( ! is_synced_child( $path ) ) {
		return;
	}

	$args = array( $path );
	// The delay lets a burst of saves sync once.
	if ( ! wp_next_scheduled( 'wporg_rosetta_page_sync', $args ) ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'wporg_rosetta_page_sync', $args );
	}
}

/**
 * Queue a sync of a release page's old path when it's unpublished, trashed or moved, so its copies come down.
 *
 * @param int      $post_id     Post ID.
 * @param \WP_Post $post_after  Page after the update.
 * @param \WP_Post $post_before Page before the update.
 */
function on_page_leaves_path( int $post_id, \WP_Post $post_after, \WP_Post $post_before ): void {
	$live = array( 'publish', 'future' );

	if ( ms_is_switched() || 'page' !== $post_before->post_type || ! in_array( $post_before->post_status, $live, true ) ) {
		return;
	}

	$old_path = '/' . get_page_uri( $post_before );

	if ( ! in_array( $post_after->post_status, $live, true ) || '/' . get_page_uri( $post_after ) !== $old_path ) {
		schedule_sync( $old_path );
	}
}
add_action( 'post_updated', __NAMESPACE__ . '\on_page_leaves_path', 10, 3 );

/**
 * Queue a sync of a live release page that's deleted outright, skipping the trash, so its copies come down.
 *
 * @param int      $post_id Post ID.
 * @param \WP_Post $post    Page being deleted.
 */
function on_page_deleted( int $post_id, \WP_Post $post ): void {
	if ( ms_is_switched() || 'page' !== $post->post_type || ! in_array( $post->post_status, array( 'publish', 'future' ), true ) ) {
		return;
	}

	schedule_sync( '/' . get_page_uri( $post ) );
}
add_action( 'before_delete_post', __NAMESPACE__ . '\on_page_deleted', 10, 2 );

/**
 * Queue a sync when a release page is saved.
 *
 * @param int      $post_id Post ID.
 * @param \WP_Post $post    Post object.
 */
function on_save_page( int $post_id, \WP_Post $post ): void {
	maybe_schedule_sync( $post );
}
add_action( 'save_post_page', __NAMESPACE__ . '\on_save_page', 10, 2 );

/**
 * Queue a sync when a release page switches templates, which is how it launches.
 *
 * @param int    $meta_id   Meta ID.
 * @param int    $object_id Post ID.
 * @param string $meta_key  Meta key.
 */
function on_template_change( int $meta_id, int $object_id, string $meta_key ): void {
	if ( '_wp_page_template' !== $meta_key ) {
		return;
	}

	$post = get_post( $object_id );
	if ( $post ) {
		maybe_schedule_sync( $post );
	}
}
add_action( 'added_post_meta', __NAMESPACE__ . '\on_template_change', 10, 3 );
add_action( 'updated_post_meta', __NAMESPACE__ . '\on_template_change', 10, 3 );

/**
 * Sync a page from the cron queue, or unpublish its copies if it's no longer published on WordPress.org.
 *
 * @param string $path Page path.
 */
function run_scheduled_sync( string $path ): void {
	$error = get_source_page( $path ) ? sync( array( $path ) ) : unpublish( $path );

	if ( $error ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error, WordPress.Security.EscapeOutput.OutputNotEscaped -- Cron has nowhere else to report, and the log is plain text.
		trigger_error( "Rosetta page sync of {$path} failed: " . implode( ' ', $error->get_error_messages() ), E_USER_WARNING );
	}
}
add_action( 'wporg_rosetta_page_sync', __NAMESPACE__ . '\run_scheduled_sync' );
