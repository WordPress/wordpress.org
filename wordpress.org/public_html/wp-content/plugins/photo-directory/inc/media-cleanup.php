<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Match the plugin's file naming convention.
/**
 * Recoverable cleanup of rejected photos' media.
 *
 * @package WordPressdotorg\Photo_Directory
 */

namespace WordPressdotorg\Photo_Directory;

/**
 * Keeps the file inventory until deletion has been verified.
 */
class Media_Cleanup {
	/**
	 * Protected cleanup record on the retained photo post.
	 *
	 * @var string
	 */
	const META_KEY = '_wporg_photos_media_cleanup';

	/**
	 * Initializes cleanup metadata and moderator notices.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register_meta' ] );
		add_action( 'admin_notices', [ __CLASS__, 'admin_notice' ] );
		add_filter( 'pre_delete_post', [ __CLASS__, 'preserve_pending_record' ], 10, 2 );
	}

	/**
	 * Registers private, moderator-only metadata.
	 */
	public static function register_meta() {
		register_post_meta(
			Registrations::get_post_type(),
			self::META_KEY,
			[
				'type'          => 'object',
				'single'        => true,
				'show_in_rest'  => false,
				'auth_callback' => [ Rejection::class, 'current_user_can_delete_photos' ],
			]
		);
	}

	/**
	 * Determines whether cleanup was positively verified.
	 *
	 * @param int $post_id Photo ID.
	 * @return bool
	 */
	public static function is_complete( $post_id ) {
		$record = get_post_meta( $post_id, self::META_KEY, true );
		return is_array( $record ) && 'complete' === ( $record['state'] ?? '' );
	}

	/**
	 * Determines whether a photo has outstanding cleanup work.
	 *
	 * @param int $post_id Photo ID.
	 * @return bool
	 */
	public static function is_pending( $post_id ) {
		$record = get_post_meta( $post_id, self::META_KEY, true );
		return ( is_array( $record ) && 'pending' === ( $record['state'] ?? '' ) )
			|| ( ! $record
				&& ( Rejection::is_post_rejected( $post_id )
					|| ( 'trash' === get_post_status( $post_id ) && Rejection::get_post_status() === get_post_meta( $post_id, '_wp_trash_meta_status', true ) ) )
				&& get_attached_media( '', $post_id ) );
	}

	/**
	 * Retains the recovery record until all cleanup has finished.
	 *
	 * @param bool|null $delete Whether deletion is already short-circuited.
	 * @param WP_Post   $post   Post being deleted.
	 * @return bool|null
	 */
	public static function preserve_pending_record( $delete, $post ) {
		return self::is_pending( $post->ID ) ? false : $delete;
	}

	/**
	 * Saves a record before any destructive operation is attempted.
	 *
	 * @param int   $post_id Photo ID.
	 * @param array $record Cleanup record.
	 * @return bool
	 */
	protected static function save_record( $post_id, $record ) {
		return update_post_meta( $post_id, self::META_KEY, wp_slash( $record ) )
			|| get_post_meta( $post_id, self::META_KEY, true ) === $record;
	}

	/**
	 * Validates an exact file path against the current upload root, including local symlinks.
	 *
	 * @param string $file File path.
	 * @return true|\WP_Error
	 */
	public static function validate_file( $file ) {
		$root = untrailingslashit( wp_get_upload_dir()['basedir'] );
		if ( ! is_string( $file ) || ! $root || ! str_starts_with( $file, $root . '/' ) ) {
			return new \WP_Error( 'unsafe_cleanup_path', 'File is outside the configured upload directory or bucket.' );
		}
		$relative = substr( $file, strlen( $root ) + 1 );
		if ( ! $relative || preg_match( '~[\\\\\x00-\x1f\x7f]|(^|/)(\.|\.\.|)(/|$)~', $relative ) ) {
			return new \WP_Error( 'unsafe_cleanup_path', 'Cleanup requires an exact file path without traversal or empty segments.' );
		}
		if ( str_starts_with( $root, 'gs://' ) ) {
			return true;
		}
		if ( wp_is_stream( $file ) ) {
			return new \WP_Error( 'unsafe_cleanup_path', 'Unsupported storage scheme.' );
		}

		$real_root = realpath( $root );
		$parent    = $root;
		$segments  = explode( '/', $relative );
		array_pop( $segments );
		foreach ( $segments as $segment ) {
			$parent .= '/' . $segment;
			if ( is_link( $parent ) ) {
				return new \WP_Error( 'unsafe_cleanup_path', 'Cleanup cannot traverse symbolic links.' );
			}
		}
		// An inaccessible or missing directory is not proof that the image was deleted.
		$real_parent = realpath( $parent );
		if ( ! $real_root || ! $real_parent || ! is_readable( $parent ) || ! is_executable( $parent )
			|| ( $real_parent !== $real_root && ! str_starts_with( $real_parent, $real_root . DIRECTORY_SEPARATOR ) )
			|| is_link( $file ) || is_dir( $file ) ) {
			return new \WP_Error( 'unsafe_cleanup_path', 'Cannot safely inspect this file or its containing directory.' );
		}
		return true;
	}

	/**
	 * Captures originals, generated sizes, and image-editor backups before core removes metadata.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string[]|\WP_Error
	 */
	protected static function attachment_files( $attachment_id ) {
		global $wpdb;

		$file = get_attached_file( $attachment_id );
		if ( ! $file ) {
			return new \WP_Error( 'missing_cleanup_path', 'Attachment has no recorded file path.' );
		}
		$meta    = wp_get_attachment_metadata( $attachment_id ) ?: [];
		$backups = get_post_meta( $attachment_id, '_wp_attachment_backup_sizes', true ) ?: [];
		if ( ! empty( $meta['file'] ) && wp_get_upload_dir()['basedir'] . '/' . $meta['file'] !== $file ) {
			return new \WP_Error( 'cleanup_metadata_mismatch', 'Attachment and image metadata disagree about the original file path.' );
		}
		if ( ! empty( $meta['thumb'] ) ) {
			// Core deliberately retains legacy thumbnails shared by other attachments. Never delete them on retry.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$shared = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attachment_metadata' AND post_id <> %d AND meta_value LIKE %s LIMIT 1", $attachment_id, '%' . $wpdb->esc_like( $meta['thumb'] ) . '%' ) );
			if ( $shared ) {
				return new \WP_Error( 'cleanup_shared_file', 'A legacy thumbnail is shared with another attachment; manual review is required.' );
			}
		}
		$names = array_column( array_merge( $meta['sizes'] ?? [], $backups ), 'file' );
		foreach ( [ 'thumb', 'original_image', 'source_image', 'animated_video', 'animated_video_poster' ] as $key ) {
			if ( ! empty( $meta[ $key ] ) ) {
				$names[] = $meta[ $key ];
			}
		}
		$files = [ $file ];
		foreach ( $names as $name ) {
			if ( ! is_string( $name ) || basename( $name ) !== $name ) {
				return new \WP_Error( 'unsafe_cleanup_path', 'An attachment filename contains a directory.' );
			}
			$files[] = dirname( $file ) . '/' . $name;
		}
		$files = array_values( array_unique( $files ) );
		foreach ( $files as $path ) {
			$valid = self::validate_file( $path );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
		}
		return $files;
	}

	/**
	 * Refuses recorded files claimed by another attachment as an original, size, or backup.
	 *
	 * @param int      $attachment_id Original attachment ID.
	 * @param string[] $files         Recorded file paths.
	 * @return true|\WP_Error
	 */
	protected static function check_file_ownership( $attachment_id, $files ) {
		global $wpdb;
		$paths = $files;
		$root  = trailingslashit( wp_get_upload_dir()['basedir'] );
		foreach ( $files as $file ) {
			$valid = self::validate_file( $file );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$paths[] = substr( $file, strlen( $root ) );
		}
		if ( ! $paths ) {
			return true;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $paths ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only generated placeholders are interpolated.
		$other = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND post_id <> %d AND meta_value IN ($placeholders) LIMIT 1", array_merge( [ $attachment_id ], $paths ) ) );
		if ( $wpdb->last_error || $other ) {
			return new \WP_Error( 'cleanup_file_ownership', 'Could not confirm exclusive attachment ownership of the recorded files.' );
		}

		// Sizes, original-image references, and editor backups store basenames in serialized metadata.
		// Conservatively require manual review for matching names, even across upload directories.
		$names     = array_map( 'basename', $files );
		$filenames = [];
		foreach ( $names as $name ) {
			$filenames[] = '%' . $wpdb->esc_like( '"' . $name . '"' ) . '%';
		}
		$conditions = implode( ' OR ', array_fill( 0, count( $filenames ), 'meta_value LIKE %s' ) );
		$prefilter  = '';
		$digits     = self::shared_digits( $names );
		if ( $digits ) {
			// Every pattern below contains these digits, so any row that matches one also matches this. Testing it
			// first, with the same collation, rules out nearly all rows after one slow text search instead of one per file.
			$prefilter = 'AND meta_value LIKE %s';
			array_unshift( $filenames, '%' . $digits . '%' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Only generated conditions with placeholders are interpolated.
		$other = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ('_wp_attachment_metadata', '_wp_attachment_backup_sizes') AND post_id <> %d $prefilter AND ($conditions) LIMIT 1", array_merge( [ $attachment_id ], $filenames ) ) );
		if ( $wpdb->last_error || $other ) {
			return new \WP_Error( 'cleanup_file_ownership', 'Could not confirm exclusive attachment ownership of the recorded files.' );
		}
		return true;
	}

	/**
	 * Finds the longest run of digits contained in every filename.
	 *
	 * Uploads are renamed to end in eight digits, which their sizes and backups keep.
	 *
	 * @param string[] $names Filenames.
	 * @return string Digits, or an empty string if no run is long enough to be distinctive.
	 */
	protected static function shared_digits( $names ) {
		$digits = '';
		preg_match_all( '/[0-9]{6,}/', reset( $names ), $runs );
		foreach ( $runs[0] as $run ) {
			if ( strlen( $run ) <= strlen( $digits ) ) {
				continue;
			}
			foreach ( $names as $name ) {
				if ( ! str_contains( $name, $run ) ) {
					continue 2;
				}
			}
			$digits = $run;
		}
		return $digits;
	}

	/**
	 * Verifies absence, optionally retrying deletion of a recorded file.
	 *
	 * @param string $file   Exact recorded file path.
	 * @param bool   $delete Whether to attempt deletion.
	 * @return true|\WP_Error
	 */
	protected static function clean_file( $file, $delete ) {
		$valid = self::validate_file( $file );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		if ( str_starts_with( $file, 'gs://' ) ) {
			return GoogleCloudStorage::cleanup_file( $file, $delete );
		}
		clearstatcache( true, $file );
		if ( $delete && file_exists( $file ) ) {
			wp_delete_file( $file );
			clearstatcache( true, $file );
		}
		return file_exists( $file ) ? new \WP_Error( 'cleanup_incomplete', 'An image file still exists.' ) : true;
	}

	/**
	 * Deletes an attachment row without deriving file paths from incomplete metadata.
	 *
	 * Core still runs its normal deletion hooks and removes the metadata. The
	 * caller subsequently deletes and verifies only the saved inventory's paths.
	 * The temporary filter applies only to this attachment, even in nested hooks.
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $partial_metadata Whether only part of the checkpoint's metadata remains.
	 * @return WP_Post|false|null Core's deletion result.
	 */
	protected static function delete_attachment( $attachment_id, $partial_metadata ) {
		if ( ! $partial_metadata ) {
			return wp_delete_attachment( $attachment_id, true );
		}
		$hide_file_meta = static function ( $value, $object_id, $meta_key, $single ) use ( $attachment_id ) {
			if ( (int) $attachment_id === (int) $object_id
				&& in_array( $meta_key, [ '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ], true )
			) {
				return $single ? '' : [];
			}
			return $value;
		};
		add_filter( 'get_post_metadata', $hide_file_meta, PHP_INT_MAX, 4 );
		try {
			return wp_delete_attachment( $attachment_id, true );
		} finally {
			remove_filter( 'get_post_metadata', $hide_file_meta, PHP_INT_MAX );
		}
	}

	/**
	 * Cleans a rejected photo without repeating moderation, counting, or notifications.
	 *
	 * Authorization belongs to callers; this is also invoked by authorized self-retraction.
	 *
	 * @param int  $post_id         Photo ID.
	 * @param bool $initial_cleanup Whether this is the initial rejection, before any media deletion.
	 * @return true|\WP_Error
	 */
	public static function run( $post_id, $initial_cleanup = false ) {
		global $wpdb;

		clean_post_cache( $post_id );
		$post = get_post( $post_id );
		if ( ! $post || Registrations::get_post_type() !== $post->post_type
			|| ( ! Rejection::is_post_rejected( $post ) && ! ( 'trash' === $post->post_status && Rejection::get_post_status() === get_post_meta( $post_id, '_wp_trash_meta_status', true ) ) ) ) {
			return new \WP_Error( 'not_rejected', 'Cleanup is only permitted for rejected photos.' );
		}
		if ( self::is_complete( $post_id ) ) {
			return true;
		}
		$record = get_post_meta( $post_id, self::META_KEY, true );
		if ( ! $record && ! $initial_cleanup ) {
			return new \WP_Error( 'cleanup_inventory_missing', 'No recovery inventory exists. Historical orphaned files cannot be verified automatically; manual review is required.' );
		}
		if ( ! is_array( $record ) || empty( $record['prepared'] ) ) {
			$record = [
				'state'       => 'pending',
				'prepared'    => false,
				'attachments' => [],
			];
			if ( ! self::save_record( $post_id, $record ) ) {
				return new \WP_Error( 'cleanup_record_failed', 'Could not save the cleanup recovery record. No media was deleted.' );
			}
			// Read all child attachments directly so a query failure cannot look like an empty inventory.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$attachment_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'attachment' ORDER BY ID", $post_id ) );
			if ( $wpdb->last_error ) {
				return self::record_error( $post_id, $record, new \WP_Error( 'cleanup_attachment_query_failed', 'Could not read the attachment inventory. No media was deleted.' ) );
			}
			foreach ( $attachment_ids as $attachment_id ) {
				$files = self::attachment_files( $attachment_id );
				if ( is_wp_error( $files ) ) {
					return self::record_error( $post_id, $record, $files );
				}
				$record['attachments'][ $attachment_id ] = $files;
			}
			$record['prepared'] = true;
			if ( ! self::save_record( $post_id, $record ) ) {
				return new \WP_Error( 'cleanup_record_failed', 'Could not save the file inventory. No media was deleted.' );
			}
		}

		// Prevent attachment deletion from also deleting the photo and its recovery record.
		remove_action( 'delete_attachment', [ Posts::class, 'delete_photo_post' ], 10 );
		$error = null;
		try {
			foreach ( $record['attachments'] as $attachment_id => $files ) {
				$ownership = self::check_file_ownership( $attachment_id, $files );
				if ( is_wp_error( $ownership ) ) {
					return self::record_error( $post_id, $record, $ownership );
				}
				$attachment        = get_post( $attachment_id );
				$deletion_meta     = $record['deleting'][ $attachment_id ] ?? null;
				$resuming_deletion = is_array( $deletion_meta );
				if ( $attachment ) {
					$file_meta = array_intersect_key(
						get_post_meta( $attachment_id ),
						array_flip( [ '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes' ] )
					);
					if ( $resuming_deletion ) {
						// Core may remove only some metadata before its row deletion fails.
						// Missing fields are recoverable; changed or additional values are not.
						$inventory_matches = true;
						foreach ( $file_meta as $key => $values ) {
							if ( ! isset( $deletion_meta[ $key ] ) || $values !== $deletion_meta[ $key ] ) {
								$inventory_matches = false;
								break;
							}
						}
					} else {
						$inventory_matches = self::attachment_files( $attachment_id ) === $files;
					}
					if ( 'attachment' !== $attachment->post_type || (int) $attachment->post_parent !== (int) $post_id || ! $inventory_matches ) {
						return self::record_error( $post_id, $record, new \WP_Error( 'cleanup_attachment_changed', 'Attachment ownership or file inventory has changed; manual review is required.' ) );
					}
					if ( ! $resuming_deletion ) {
						$record['deleting'][ $attachment_id ] = $file_meta;
						if ( ! self::save_record( $post_id, $record ) ) {
							return new \WP_Error( 'cleanup_record_failed', 'Could not checkpoint attachment deletion. This attachment was not deleted.' );
						}
					}
					// Check again after checkpoint callbacks, bypassing potentially stale object cache.
					// This is not atomic with core's deletion: reparenting after this read remains
					// possible unless both deletion and competing ownership writes are serialized.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$current = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_parent, post_type FROM {$wpdb->posts} WHERE ID = %d", $attachment_id ) );
					if ( $wpdb->last_error ) {
						return self::record_error( $post_id, $record, new \WP_Error( 'cleanup_attachment_query_failed', 'Could not verify attachment ownership. This attachment was not deleted.' ) );
					}
					if ( ! $current || 'attachment' !== $current->post_type || (int) $current->post_parent !== (int) $post_id ) {
						return self::record_error( $post_id, $record, new \WP_Error( 'cleanup_attachment_changed', 'Attachment ownership has changed; manual review is required.' ) );
					}
					$partial_metadata = $resuming_deletion && $file_meta && $file_meta !== $deletion_meta;
					if ( ! self::delete_attachment( $attachment_id, $partial_metadata ) || get_post( $attachment_id ) ) {
						return self::record_error( $post_id, $record, new \WP_Error( 'cleanup_attachment_failed', 'WordPress could not delete the attachment.' ) );
					}
				}
				foreach ( $files as $index => $file ) {
					// A resumed deletion may lack the metadata core needs to delete files itself.
					$result = self::clean_file( $file, ! $attachment || $resuming_deletion );
					if ( is_wp_error( $result ) ) {
						$error = $result;
					} else {
						unset( $record['attachments'][ $attachment_id ][ $index ] );
					}
				}
				$record['attachments'][ $attachment_id ] = array_values( $record['attachments'][ $attachment_id ] );
				if ( ! $record['attachments'][ $attachment_id ] ) {
					unset( $record['attachments'][ $attachment_id ] );
					unset( $record['deleting'][ $attachment_id ] );
				}
				// Do not revisit verified files during a later retry, when their names could have been reused.
				if ( ! self::save_record( $post_id, $record ) ) {
					return new \WP_Error( 'cleanup_record_failed', 'Could not checkpoint media cleanup; recovery information has been retained.' );
				}
			}
		} catch ( \Throwable $error ) {
			return self::record_error( $post_id, $record, new \WP_Error( 'cleanup_exception', $error->getMessage() ) );
		} finally {
			add_action( 'delete_attachment', [ Posts::class, 'delete_photo_post' ], 10, 2 );
		}

		if ( $error ) {
			return self::record_error( $post_id, $record, $error );
		}
		if ( ! self::save_record(
			$post_id,
			[
				'state' => 'complete',
				'time'  => time(),
			]
		) ) {
			return new \WP_Error( 'cleanup_record_failed', 'Could not record completion; the recovery record has been retained.' );
		}
		return true;
	}

	/**
	 * Leaves an actionable error on the retained recovery record.
	 *
	 * @param int       $post_id Photo ID.
	 * @param array     $record  Recovery record.
	 * @param \WP_Error $error   Cleanup error.
	 * @return \WP_Error
	 */
	protected static function record_error( $post_id, $record, $error ) {
		$record['error'] = $error->get_error_message();
		self::save_record( $post_id, $record );
		return $error;
	}

	/**
	 * Shows outstanding cleanup work to moderators editing a photo.
	 */
	public static function admin_notice() {
		$screen = get_current_screen();
		$post   = get_post();
		if ( ! $screen || 'post' !== $screen->base || ! $post || ! self::is_pending( $post->ID ) || ! Rejection::current_user_can_delete_photos() ) {
			return;
		}
		$record = get_post_meta( $post->ID, self::META_KEY, true );
		printf(
			'<div class="notice notice-warning"><p>%s</p><p>%s</p></div>',
			esc_html__( 'This photo is rejected, but deletion of its image files is incomplete. A moderator must retry media cleanup before the photo record can be permanently deleted.', 'wporg-photos' ),
			esc_html( $record['error'] ?? '' )
		);
	}
}

add_action( 'plugins_loaded', [ __NAMESPACE__ . '\\Media_Cleanup', 'init' ] );
