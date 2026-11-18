<?php
/**
 * WP-CLI commands.
 *
 * @package WordPressdotorg\Photo_Directory
 */

namespace WordPressdotorg\Photo_Directory;

use WP_CLI;

class CLI extends \WP_CLI_Command {

	/**
	 * Initializes the state of the site.
	 *
	 * Creates:
	 * - Pages (c, color, submit)
	 * - Taxonomy terms (categories, colors, orientations)
	 *
	 * ## OPTIONS
	 *
	 * [--force]
	 * : Start initialize without prompting for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     # Initialize site.
	 *     $ wp photos init
	 *
	 * @when after_wp_load
	 */
	public function init( $args, $assoc_args ) {
		$force = $assoc_args['force'] ?? false;

		if ( ! $force ) {
			WP_CLI::confirm( 'Continue with site initialization (to include creation of pages, taxonomy terms, and more)?' );
		}

		// Create pages.
		$pages_to_create = [
			'c' => [
				'post_title' => __( 'Categories', 'wporg-photos' ),
			],
			'color' => [
				'post_title' => __( 'Colors', 'wporg-photos' ),
			],
			'faq' => [
				'post_title' => __( 'Frequently Asked Questions', 'wporg-photos' ),
			],
			'guidelines' => [
				'post_title' => __( 'Guidelines', 'wporg-photos' ),
			],
			'license' => [
				'post_title' => __( 'License', 'wporg-photos' ),
			],
			'orientation' => [
				'post_title' => __( 'Orientations', 'wporg-photos' ),
			],
			'submit' => [
				'post_title' => __( 'Submit Your Photo', 'wporg-photos' ),
			],
		];
		$post_type =  'page';

		WP_CLI::log( "Creating pages..." );

		foreach ( $pages_to_create as $path => $data ) {
			$exists =  get_page_by_path( $path, OBJECT, $post_type );
			if ( $exists ) {
				WP_CLI::log( "\tPage '{$path}' already exists." );
			} else {
				WP_CLI::log( "\tCreating page '{$path}'..." );
				$slug_parts = explode( '/', $path );
				$slug = array_pop( $slug_parts );
				$default_attributes = [
					'post_name'   => str_replace( '-', ' & ', $slug ),
					'post_status' => 'publish',
					'post_type'   => $post_type,
				];
				$attribs = wp_parse_args( $data, $default_attributes );

				// Set title if not explicitly set.
				if ( empty( $attribs['post_title'] ) ) {
					$attribs['post_title'] = ucwords( $slug );
				}

				// Determine post parent if necessary.
				if ( $slug_parts || isset( $attribs['post_parent'] ) ) {
					if ( isset( $attribs['post_parent'] ) ) {
						$parent = get_post( [ 'post_name' => $attribs['post_parent'], 'post_type' => $post_type ] );
						$parent = $parent ? $parent[0] : [];
					} else {
						$parent_path = implode( '/', $slug_parts );
						$parent = get_page_by_path( $parent_path, OBJECT, $post_type );
					}
					if ( $parent ) {
						$attribs['post_parent'] = $parent->ID;
					}
				}

				$attribs_str = '';
				foreach ( $attribs as $key => $val ) {
					$attribs_str .= "--{$key}='{$val}' ";
				}

				WP_CLI::runcommand( 'post create ' . trim( $attribs_str ) );
			}
		}

		// Create categories.
		$tax_cats = Registrations::get_taxonomy( 'categories' );
		$cats = array_keys( Photo::TAGS_TO_CATEGORY );

		WP_CLI::log( "Creating category terms for taxonomy {$tax_cats}..." );

		foreach ( $cats as $cat ) {
			$exists = get_term_by( 'slug', $cat, $tax_cats );
			if ( $exists ) {
				WP_CLI::log( "\tTerm '{$cat}' already exists." );
			} else {
				WP_CLI::log( "\tCreating category '{$cat}'..." );
				WP_CLI::runcommand( "term create {$tax_cats} {$cat}" );
			}
		}

		// Create colors.
		$tax_colors = Registrations::get_taxonomy( 'colors' );
		$colors = array_keys( ColorUtils::COLORS );

		WP_CLI::log( "Creating color terms for taxonomy {$tax_colors}..." );

		foreach ( $colors as $color ) {
			$exists = get_term_by( 'slug', $color, $tax_colors );
			if ( $exists ) {
				WP_CLI::log( "\tTerm '{$color}' already exists." );
			} else {
				WP_CLI::log( "\tCreating color '{$color}'..." );
				WP_CLI::runcommand( "term create {$tax_colors} {$color}" );
			}
		}

		// Create orientations.
		$tax_orientation = Registrations::get_taxonomy( 'orientations' );
		$orientations = [ 'landscape', 'portrait', 'square' ];

		WP_CLI::log( "Creating orientation terms for taxonomy {$tax_orientation}..." );

		foreach ( $orientations as $orientation ) {
			$exists = get_term_by( 'slug', $orientation, $tax_orientation );
			if ( $exists ) {
				WP_CLI::log( "\tTerm '{$orientation}' already exists." );
			} else {
				WP_CLI::log( "\tCreating orientation '{$orientation}'..." );
				WP_CLI::runcommand( "term create {$tax_orientation} {$orientation}" );
			}
		}
	}

	/**
	 * Retracts photos at the request of their contributor.
	 *
	 * Rejects the photos with the "By user request" reason, which irrevocably
	 * deletes their image files. Photos that were awaiting moderation may be
	 * submitted again in the future; published photos remain blocked from
	 * resubmission. Unless --skip-email is used, the contributor is sent a
	 * single email summarizing all of the retracted photos.
	 *
	 * Requires --user=<moderator> so the retractions are attributed to the
	 * moderator performing them, unless --dry-run or --email-only is used. The
	 * moderator cannot be the contributor.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : The contributor, as a user ID, login, or email address.
	 *
	 * [<photo-id>...]
	 * : IDs of the photos to retract. Required unless --all is used.
	 *
	 * [--all]
	 * : Retract all of the contributor's published and pending photos.
	 *
	 * [--note=<note>]
	 * : Message from the moderator to include in the email to the contributor.
	 *
	 * [--skip-email]
	 * : Don't email the contributor.
	 *
	 * [--email-only]
	 * : Only send the summary email for the specified photos, which must already
	 * have been retracted. Useful for retrying an email that failed to send.
	 *
	 * [--dry-run]
	 * : Report what would be retracted without changing anything.
	 *
	 * [--yes]
	 * : Skip the confirmation prompt.
	 *
	 * ## EXAMPLES
	 *
	 *     # Preview the retraction of all of a contributor's photos.
	 *     $ wp photos retract someuser --all --dry-run --user=moderator
	 *
	 *     # Retract specific photos.
	 *     $ wp photos retract someuser 1234 5678 --user=moderator
	 *
	 *     # Resend the summary email for photos that were already retracted.
	 *     $ wp photos retract someuser 1234 5678 --email-only
	 *
	 * @when after_wp_load
	 * @param array $args The command arguments.
	 * @param array $assoc_args The command associative arguments.
	 */
	public function retract( $args, $assoc_args ) {
		$user       = ( new \WP_CLI\Fetchers\User() )->get_check( array_shift( $args ) );
		$all        = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false );
		$dry_run    = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$skip_email = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'skip-email', false );
		$email_only = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'email-only', false );
		$note       = (string) WP_CLI\Utils\get_flag_value( $assoc_args, 'note', '' );

		if ( $all && $args ) {
			WP_CLI::error( 'Specify either photo IDs or --all, not both.' );
		}

		if ( $email_only && ( $all || $skip_email ) ) {
			WP_CLI::error( '--email-only requires photo IDs and cannot be used with --all or --skip-email.' );
		}

		if ( ! $all && ! $args ) {
			WP_CLI::error( 'Specify the IDs of the photos to retract, or use --all.' );
		}

		if ( ! $email_only ) {
			$can_retract = Retraction::can_current_user_retract_for( $user->ID );
			if ( is_wp_error( $can_retract ) ) {
				$message = $can_retract->get_error_message() . ' Use --user=<moderator> to specify the moderator.';
				if ( ! $dry_run ) {
					WP_CLI::error( $message );
				}
				WP_CLI::warning( $message );
			}
		}

		if ( $all ) {
			$post_ids = get_posts(
				[
					'author'         => $user->ID,
					'fields'         => 'ids',
					'order'          => 'ASC',
					'orderby'        => 'ID',
					'post_status'    => array_merge( Photo::get_pending_post_statuses(), [ 'publish' ] ),
					'post_type'      => Registrations::get_post_type(),
					'posts_per_page' => -1,
				]
			);
		} else {
			$invalid_ids = array_filter(
				$args,
				function ( $arg ) {
					return ! preg_match( '/^[1-9][0-9]*$/', $arg ) || false === filter_var( $arg, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] );
				}
			);
			if ( $invalid_ids ) {
				WP_CLI::error( 'Invalid photo ID(s): ' . implode( ', ', $invalid_ids ) );
			}

			$post_ids = array_unique( array_map( 'intval', $args ) );
		}

		$photos = [];
		foreach ( $post_ids as $post_id ) {
			$post = get_post( $post_id );

			if ( ! $post || Registrations::get_post_type() !== $post->post_type ) {
				WP_CLI::warning( "Skipping {$post_id}: not a photo." );
			} elseif ( (int) $post->post_author !== (int) $user->ID ) {
				WP_CLI::warning( "Skipping {$post_id}: not submitted by {$user->user_login}." );
			} elseif ( $email_only && ! Retraction::get_retracted_from( $post ) ) {
				WP_CLI::warning( "Skipping {$post_id}: not retracted." );
			} elseif ( ! $email_only && ! Retraction::is_retractable( $post ) ) {
				WP_CLI::warning( "Skipping {$post_id}: photos with status '{$post->post_status}' cannot be retracted." );
			} else {
				$photos[] = $post;
			}
		}

		if ( ! $photos ) {
			WP_CLI::error( $email_only ? 'No retracted photos to email about.' : 'No photos to retract.' );
		}

		if ( $email_only ) {
			if ( $dry_run ) {
				WP_CLI::success( sprintf( 'Dry run: no email was sent to %s about %d photo(s).', $user->user_email, count( $photos ) ) );
				return;
			}

			if ( ! Retraction::send_email( $user, $photos, $note ) ) {
				WP_CLI::error( "Failed to email {$user->user_email}." );
			}

			WP_CLI::success( sprintf( 'Emailed %s about %d photo(s).', $user->user_email, count( $photos ) ) );
			return;
		}

		WP_CLI\Utils\format_items(
			'table',
			array_map(
				function ( $post ) {
					return [
						'ID'       => $post->ID,
						'status'   => $post->post_status,
						'date'     => get_the_date( 'Y-m-d', $post ),
						'filename' => get_post_meta( $post->ID, Registrations::get_meta_key( 'original_filename' ), true ),
						'caption'  => wp_html_excerpt( html_entity_decode( $post->post_content, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 50, '...' ),
					];
				},
				$photos
			),
			[ 'ID', 'status', 'date', 'filename', 'caption' ]
		);

		$published_count = count(
			array_filter(
				$photos,
				function ( $post ) {
					return 'publish' === $post->post_status;
				}
			)
		);

		WP_CLI::log(
			sprintf(
				'%d photo(s) by %s (ID %d): %d published, %d awaiting moderation.',
				count( $photos ),
				$user->user_login,
				$user->ID,
				$published_count,
				count( $photos ) - $published_count
			)
		);
		WP_CLI::log( 'Photos awaiting moderation will be resubmittable; published photos will remain blocked from resubmission.' );
		WP_CLI::log( $skip_email ? 'The contributor will not be emailed.' : "A summary email will be sent to {$user->user_email}." );

		if ( $dry_run ) {
			WP_CLI::success( 'Dry run: no photos were retracted.' );
			return;
		}

		WP_CLI::confirm(
			sprintf( 'Retract these %d photo(s)? Their image files will be IRREVOCABLY DELETED.', count( $photos ) ),
			$assoc_args
		);

		$retracted           = [];
		$cleanup_pending     = [];
		$bookkeeping_pending = [];
		$site_url            = escapeshellarg( home_url( '/' ) );
		foreach ( $photos as $post ) {
			// Recheck the expected contributor and previewed status in case the photo changed while awaiting confirmation.
			$result = Retraction::retract(
				$post->ID,
				[
					'author'     => $user->ID,
					'statuses'   => [ $post->post_status ],
					'note'       => $note,
					'send_email' => false,
				]
			);

			$withdrawn = ! is_wp_error( $result ) || 'bookkeeping_incomplete' === $result->get_error_code();
			if ( is_wp_error( $result ) ) {
				if ( $withdrawn ) {
					$bookkeeping_pending[] = $post->ID;
					WP_CLI::warning( "Retraction {$post->ID}: " . $result->get_error_message() );
				} else {
					WP_CLI::warning( "Failed to retract {$post->ID}: " . $result->get_error_message() );
				}
			} else {
				WP_CLI::log( "Retracted {$post->ID}." );
				$retracted[] = get_post( $post->ID );
			}

			// Bookkeeping repair does not delete media, so report cleanup for every withdrawn photo.
			if ( $withdrawn && ! Media_Cleanup::is_complete( $post->ID ) ) {
				$cleanup_pending[] = $post->ID;
				if ( get_post_meta( $post->ID, Media_Cleanup::META_KEY, true ) ) {
					WP_CLI::warning( "Image cleanup for {$post->ID} is incomplete. Retry with wp photos cleanup-media {$post->ID} --url={$site_url} --user=<moderator>." );
				} else {
					WP_CLI::warning( "Image cleanup for {$post->ID} is incomplete. No recovery inventory was saved; manual review is required." );
				}
			}
		}

		$email_failed = false;
		if ( $retracted && ! $skip_email ) {
			if ( Retraction::send_email( $user, $retracted, $note ) ) {
				WP_CLI::log( "Emailed {$user->user_email}." );
			} else {
				$email_failed = true;
				WP_CLI::warning( "Failed to email {$user->user_email}. To retry sending the email, run:" );
				WP_CLI::log(
					sprintf(
						'    wp photos retract %d %s --email-only --url=%s%s',
						$user->ID,
						implode( ' ', wp_list_pluck( $retracted, 'ID' ) ),
						$site_url,
						$note ? ' --note=' . escapeshellarg( $note ) : ''
					)
				);
			}
		}

		$problems     = [];
		$failed_count = count( $photos ) - count( $retracted ) - count( $bookkeeping_pending );
		if ( $failed_count ) {
			$problems[] = sprintf( '%d failed', $failed_count );
		}
		if ( $bookkeeping_pending ) {
			$problems[] = sprintf( 'bookkeeping is incomplete for %d withdrawn photo(s); those photos were omitted from the email', count( $bookkeeping_pending ) );
		}
		if ( $cleanup_pending ) {
			$problems[] = sprintf( 'image cleanup is incomplete for %d photo(s)', count( $cleanup_pending ) );
		}
		if ( $email_failed ) {
			$problems[] = 'the contributor was not emailed';
		}
		if ( $problems ) {
			WP_CLI::error( sprintf( 'Retracted %d photo(s), but %s.', count( $retracted ) + count( $bookkeeping_pending ), implode( ' and ', $problems ) ) );
		}

		WP_CLI::success( sprintf( 'Retracted %d photo(s).', count( $retracted ) ) );
	}

	/**
	 * Repairs saved retraction attribution and quota bookkeeping.
	 *
	 * Does not delete media or send email. After repair, use cleanup-media for
	 * incomplete file deletion and retract --email-only if an email is needed.
	 *
	 * ## OPTIONS
	 *
	 * <photo-id>...
	 * : Photo IDs whose saved retraction bookkeeping should be retried.
	 *
	 * ## EXAMPLES
	 *
	 *     wp photos repair-retraction 1234 --user=moderator
	 *
	 * @subcommand repair-retraction
	 * @when after_wp_load
	 * @param array $args       Photo IDs.
	 * @param array $assoc_args Command options.
	 */
	public function repair_retraction( $args, $assoc_args ) {
		if ( ! Rejection::current_user_can_delete_photos() ) {
			WP_CLI::error( 'Use --user=<moderator> to identify a moderator authorized to repair retractions.' );
		}
		if ( ! $args ) {
			WP_CLI::error( 'Specify photo IDs to repair.' );
		}
		foreach ( $args as $id ) {
			if ( ! preg_match( '/^[1-9][0-9]*$/', $id ) || false === filter_var( $id, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] ) ) {
				WP_CLI::error( 'Invalid photo ID: ' . $id );
			}
		}
		$failed = false;
		foreach ( array_unique( array_map( 'intval', $args ) ) as $id ) {
			$result = Retraction::repair_bookkeeping( $id );
			if ( is_wp_error( $result ) ) {
				$failed = true;
				WP_CLI::warning( "Could not repair {$id}: " . $result->get_error_message() );
			} else {
				WP_CLI::log( "Repaired retraction bookkeeping for {$id}. No media deletion or email was performed." );
			}
		}
		if ( $failed ) {
			WP_CLI::error( 'Some retraction records could not be repaired.' );
		}
		WP_CLI::success( 'Retraction bookkeeping repaired.' );
	}

	/**
	 * Retries image cleanup for rejected photos, without repeating moderation or emails.
	 *
	 * Requires --user=<moderator>. Only exact files in the saved attachment inventory
	 * are retried. Photo records with incomplete cleanup cannot be permanently deleted.
	 *
	 * ## OPTIONS
	 *
	 * [<photo-id>...]
	 * : Rejected photo IDs to clean up. Required unless --list is used.
	 *
	 * [--list]
	 * : List photos with pending cleanup without changing anything.
	 *
	 * [--dry-run]
	 * : Report cleanup status without deleting files or changing records.
	 *
	 * [--yes]
	 * : Skip the deletion confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp photos cleanup-media --list --user=moderator
	 *     wp photos cleanup-media 1234 --dry-run --user=moderator
	 *     wp photos cleanup-media 1234 --user=moderator
	 *
	 * @subcommand cleanup-media
	 * @when after_wp_load
	 * @param array $args       Photo IDs.
	 * @param array $assoc_args Command options.
	 */
	public function cleanup_media( $args, $assoc_args ) {
		if ( ! Rejection::current_user_can_delete_photos() ) {
			WP_CLI::error( 'Use --user=<moderator> to identify a moderator authorized to delete photos.' );
		}
		$list    = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'list', false );
		$dry_run = (bool) WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		if ( $list && $args ) {
			WP_CLI::error( 'Use either --list or explicit photo IDs.' );
		}
		if ( $list ) {
			// Include photos whose initial recovery-record write failed.
			$args = get_posts(
				[
					'post_type'      => Registrations::get_post_type(),
					'post_status'    => [ Rejection::get_post_status(), 'trash' ],
					'posts_per_page' => -1,
					'fields'         => 'ids',
				]
			);
			$args = array_filter( $args, [ Media_Cleanup::class, 'is_pending' ] );
		} elseif ( ! $args ) {
			WP_CLI::error( 'Specify rejected photo IDs, or use --list.' );
		}
		$ids  = [];
		$rows = [];
		foreach ( $args as $arg ) {
			if ( ! preg_match( '/^[1-9][0-9]*$/', (string) $arg ) || false === filter_var( $arg, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 1 ] ] ) ) {
				WP_CLI::error( 'Invalid photo ID: ' . $arg );
			}
			$id   = (int) $arg;
			$post = get_post( $id );
			if ( ! $post || Registrations::get_post_type() !== $post->post_type || ! ( Rejection::is_post_rejected( $post ) || ( 'trash' === $post->post_status && Rejection::get_post_status() === get_post_meta( $id, '_wp_trash_meta_status', true ) ) ) ) {
				WP_CLI::error( "{$id} is not a rejected photo." );
			}
			$record     = get_post_meta( $id, Media_Cleanup::META_KEY, true );
			$ids[ $id ] = $id;
			$rows[]     = [
				'ID'      => $id,
				'cleanup' => $record['state'] ?? 'manual review required',
				'error'   => $record ? ( $record['error'] ?? '' ) : 'No recovery inventory exists.',
			];
		}
		WP_CLI\Utils\format_items( 'table', $rows, [ 'ID', 'cleanup', 'error' ] );
		if ( $list || $dry_run ) {
			WP_CLI::success( 'No files or records were changed.' );
			return;
		}
		WP_CLI::confirm( 'Retry permanent deletion of these rejected photos’ recorded image files?', $assoc_args );
		$failed = 0;
		foreach ( $ids as $id ) {
			$result = Media_Cleanup::run( $id );
			if ( is_wp_error( $result ) ) {
				++$failed;
				WP_CLI::warning( "Cleanup for {$id} remains incomplete: " . $result->get_error_message() );
			} else {
				WP_CLI::log( "Image cleanup verified for {$id}." );
			}
		}
		if ( $failed ) {
			WP_CLI::error( "Cleanup remains incomplete for {$failed} photo(s). Any saved recovery records have been retained." );
		}
		WP_CLI::success( 'Image cleanup complete. No moderation actions or emails were repeated.' );
	}

	/**
	 * Recalculates the cached favorites count of every favorited photo.
	 *
	 * Favoriting and unfavoriting keep the count in sync, so this is only
	 * needed for favorites made before the count existed.
	 *
	 * ## EXAMPLES
	 *
	 *     # Recalculate the favorites counts.
	 *     $ wp photos update-favorites-count
	 *
	 * @subcommand update-favorites-count
	 * @when after_wp_load
	 *
	 * @param array $args       Positional arguments. Unused.
	 * @param array $assoc_args Associative arguments. Unused.
	 */
	public function update_favorites_count( $args, $assoc_args ) {
		global $wpdb;

		// Photos with favorites, plus any whose stale count needs removing.
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT tr.object_id FROM {$wpdb->term_relationships} AS tr
				INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tt.taxonomy = %s
				UNION
				SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s",
				Favorites::FAVORITES_TAXONOMY,
				Favorites::META_KEY_FAVORITES_COUNT
			)
		);

		$failed = 0;

		foreach ( $post_ids as $post_id ) {
			$count = Favorites::update_photo_favorites_count( (int) $post_id );

			if ( false === $count ) {
				++$failed;
				WP_CLI::warning( "Photo {$post_id}: could not count its favorites." );
				continue;
			}

			WP_CLI::log( "\tPhoto {$post_id}: {$count}" );
		}

		if ( $failed ) {
			WP_CLI::error( sprintf( 'Could not update the favorites count of %d of %d photos.', $failed, count( $post_ids ) ) );
		}

		WP_CLI::success( sprintf( 'Updated the favorites count of %d photos.', count( $post_ids ) ) );
	}

}

WP_CLI::add_command( 'photos', 'WordPressdotorg\Photo_Directory\CLI' );
