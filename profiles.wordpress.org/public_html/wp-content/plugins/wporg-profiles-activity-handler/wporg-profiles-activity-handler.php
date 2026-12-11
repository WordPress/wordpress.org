<?php
/*
Plugin Name: WordPress.org Profiles Activity Handler
Plugin URI: http://wordpress.org
Author: Mert Yazicioglu, Scott Reilly
Author URI: http://www.mertyazicioglu.com
License: GPL2
Version: 1.1
Description: Handles the activities sent from other services in the .org ecosystem (bbPress, WP, Trac).
*/

/*  Copyright 2013  Mert Yazicioglu  (email : mert@mertyazicioglu.com)

    This program is free software; you can redistribute it and/or modify
    it under the terms of the GNU General Public License, version 2, as
    published by the Free Software Foundation.

    This program is distributed in the hope that it will be useful,
    but WITHOUT ANY WARRANTY; without even the implied warranty of
    MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
    GNU General Public License for more details.

    You should have received a copy of the GNU General Public License
    along with this program; if not, write to the Free Software
    Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA  02110-1301  USA
*/

defined( 'ABSPATH' ) or die();

if ( ! class_exists( 'WPOrg_Profiles_Activity_Handler' ) ) {

	class WPOrg_Profiles_Activity_Handler {

		/**
		 * @var WPOrg_Profiles_Activity_Handler|null
		 */
		protected static $instance = null;

		/**
		 * Returns the shared instance, constructing it on first call.
		 *
		 * Used by both the bootstrap at the bottom of this file and by the
		 * CLI queue processor to avoid duplicate hook registration.
		 */
		public static function get_instance() {
			return self::$instance ??= new self();
		}

		/**
		 * Constructor.
		 */
		public function __construct() {
			add_filter( 'bp_activity_global_tables', array( $this, 'change_global_table_names' ) );
			add_filter( 'bp_activity_meta_tables',   array( $this, 'change_meta_table_names' ) );
			add_filter( 'bp_active_components',      array( $this, 'activate_activity_component' ) );
			add_action( 'bp_setup_cache_groups',     array( $this, 'bp_setup_cache_groups' ), 11 );
			add_action( 'plugins_loaded',            array( $this, 'plugins_loaded' ) );

			// Disable default BP activity features
			add_filter( 'bp_activity_can_comment', '__return_false' );
			add_filter( 'bp_activity_do_mentions', '__return_false' );
			add_filter( 'bp_activity_use_akismet', '__return_false' );

		}

		/**
		 * Gets a user by either login, slug, or id.
		 *
		 * @param string|int $username The user's login, slug, or id.
		 *
		 * @return WP_User|false WP_User object on success, false on failure.
		 */
		protected static function get_user( $username ) {
			if ( empty( $username ) ) {
				return false;
			}

			$user = false;

			// Only positive whole numbers that fit an integer are IDs; "123e0" is numeric too, but is a login.
			if ( ( is_int( $username ) && $username > 0 ) || ( is_string( $username ) && ctype_digit( $username ) && ltrim( $username, '0' ) === (string) (int) $username ) ) {
				$user = get_user_by( 'id', $username );
			}
		   
			if ( ! $user ) {
				$user = get_user_by( 'login', $username );
			}

			if ( ! $user ) {
				$user = get_user_by( 'slug', strtolower( $username ) );
			}

			return $user;
		}

		/**
		 * Actions to run on the 'plugins_loaded' filter.
		 */
		public function plugins_loaded() {
			add_action( 'wp_ajax_nopriv_wporg_handle_activity', array( $this, 'ajax_handle_activity' ) );
		}

		/**
		 * Changes the table names to use custom wporg activity tables rather
		 * than the ones for BuddyPress.org.
		 *
		 * @param array $tables The default tables.
		 *
		 * @return array
		 */
		public function change_global_table_names( $tables ) {
			global $bp;

			$tables['table_name']      = $bp->table_prefix . 'wporg_activity';
			$tables['table_name_meta'] = $bp->table_prefix . 'wporg_activity_meta';

			return $tables;
		}

		/**
		 * Changes the meta table name to use custom wporg activity meta tables rather
		 * than the ones for BuddyPress.org.
		 *
		 * @param array $tables The default meta table.
		 *
		 * @return array
		 */
		public function change_meta_table_names( $tables ) {
			global $bp;

			$tables['activity'] = $bp->table_prefix . 'wporg_activity_meta';

			return $tables;
		}

		/**
		 * Make the cache-group localised to the profile site.
		 *
		 * See https://core.trac.wordpress.org/ticket/54303 for remove_global_group.
		 */
		public function bp_setup_cache_groups() {
			global $wp_object_cache;

			if ( ! is_object( $wp_object_cache ) || 'WPORG_Object_Cache' !== get_class( $wp_object_cache ) ) {
				return;
			}

			$wp_object_cache->global_groups = array_diff(
				$wp_object_cache->global_groups,
				[
					'bp_activity',
					'bp_activity_comments',
					'activity_meta'
				]
			);
		}

		/**
		 * Ensures that the activity component is activated.
		 *
		 * @param array $activated Array of activated components.
		 *
		 * @return array
		 */
		public function activate_activity_component( $activated ) {
			if ( ! isset( $activated['activity'] ) || '1' != $activated['activity'] ) {
				$activated['activity'] = '1';
			}

			return $activated;
		}

		/**
		 * Checks that required arguments are defined and have a value.
		 *
		 * @param array $args The array of required argument names.
		 * @param array $data The request data to check against.
		 * @return true|WP_Error True if all arguments are present, WP_Error listing the missing ones otherwise.
		 */
		protected function require_args( $args, array $data ) {
			$missing = array();

			foreach ( $args as $arg ) {
				if ( empty( $data[ $arg ] ) ) {
					$missing[] = $arg;
				}
			}

			if ( $missing ) {
				return new WP_Error( 'missing_args', 'Required argument(s) are missing: ' . implode( ', ', $missing ), array( 'status' => 400 ) );
			}

			return true;
		}

		/**
		 * AJAX wrapper for handle_activity().
		 *
		 * Validates the request, delegates to handle_activity(), and dies with the result.
		 */
		public function ajax_handle_activity() {
			// Failure messages echo request data, so keep the response non-scriptable.
			header( 'Content-Type: text/plain; charset=utf-8' );

			try {
				do_action( 'wporg_profiles_before_handle_activity' );

				if ( true !== apply_filters( 'wporg_is_valid_activity_request', false ) ) {
					status_header( 400 );
					die( '-1 Not a valid activity request' );
				}

				$result = $this->handle_activity( wp_unslash( $_POST ) );

				if ( is_wp_error( $result ) ) {
					$status = $result->get_error_data()['status'] ?? 500;
					status_header( $status );
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text API response, or written to the error log.
					trigger_error( $result->get_error_message(), E_USER_WARNING );
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text API response, or written to the error log.
					die( '-1 ' . $result->get_error_message() );
				}

				die( '1' );
			} catch ( Exception $exception ) {
				status_header( 500 );
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text API response, or written to the error log.
				trigger_error( $exception->getMessage(), E_USER_WARNING );
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text API response, or written to the error log.
				die( '-1 ' . $exception->getMessage() );
			}
		}

		/**
		 * Primary handler for activity requests.
		 *
		 * Funnels incoming requests to appropriate sub-handler based on
		 * $data['source'] value.
		 *
		 * @param array $data The request data.
		 * @return true|WP_Error
		 */
		public function handle_activity( array $data ) {
			if ( ! bp_is_active( 'activity' ) ) {
				return new WP_Error( 'activity_inactive', 'Activity component not activated', [ 'status' => 500 ] );
			}

			$source = sanitize_text_field( $data['source'] ?? $data['component'] );

			// The original `action` was the `admin-ajax.php` action, which is no longer needed.
			// Renaming this allows simple handlers to pass the sanitized data directly to `bp_activity_add()`.
			$data['action'] = $data['message'] ?? '';

			// Slack and GlotPress sometimes include user IDs in a different location, and they always use
			// `sanitize_activity()`, which checks for a valid user ID. Checking here too adds complexity and
			// is unnecessary.
			if ( ! in_array( $source, array( 'slack', 'glotpress' ), true ) ) {
				if ( empty( $data['user'] ) && empty( $data['user_id'] ) ) {
					return new WP_Error( 'no_user', 'No user specified.', [ 'status' => 400 ] );
				}
			}

			// Disable default BP moderation
			remove_action( 'bp_activity_before_save', 'bp_activity_check_moderation_keys', 2 );
			remove_action( 'bp_activity_before_save', 'bp_activity_check_blacklist_keys',  2 );

			// Disable requirement that user have a display_name set
			remove_filter( 'bp_activity_before_save', 'bporg_activity_requires_display_name' );

			// If an activity doesn't require special logic, then `add_activity()` can be called directly. Compare
			// Learn and Slack to see the difference.
			switch ( $source ) {
				case 'forum':
					$activity_id = $this->handle_forum_activity( $data );
					break;
				case 'generic':
				case 'learn':
					$activity_id = bp_activity_add( $this->sanitize_activity( $data ) );
					break;
				case 'glotpress':
					$activity_id = $this->handle_glotpress_activity( $data );
					break;
				case 'photos':
					$activity_id = $this->handle_photos_activity( $data );
					break;
				case 'plugin':
					$activity_id = $this->handle_plugin_activity( $data );
					break;
				case 'theme':
					$activity_id = $this->handle_theme_activity( $data );
					break;
				case 'trac':
					$activity_id = $this->handle_trac_activity( $data );
					break;
				case 'wordcamp':
					$activity_id = $this->handle_wordcamp_activity( $data );
					break;
				case 'groups':
					$activity_id = $this->handle_groups_activity( $data );
					break;
				case 'wordpress':
					$activity_id = $this->handle_wordpress_activity( $data );
					break;
				case 'slack':
					$activity_id = $this->handle_slack_activity( $data );
					break;
				default:
					return new WP_Error( 'unknown_source', 'Unrecognized activity source', [ 'status' => 400 ] );
			}

			if ( is_wp_error( $activity_id ) ) {
				// Keep the handler's status, so client errors aren't reported as 500s.
				return new WP_Error(
					'activity_failed',
					'Unable to save activity: ' . $activity_id->get_error_message(),
					[ 'status' => $activity_id->get_error_data()['status'] ?? 500 ]
				);
			} elseif ( is_string( $activity_id ) && str_starts_with( $activity_id, '-1' ) ) {
				return new WP_Error( 'activity_failed', $activity_id, [ 'status' => 500 ] );
			} elseif ( false === $activity_id || intval( $activity_id ) <= 0 ) {
				return new WP_Error( 'activity_failed', 'Unable to save activity', [ 'status' => 500 ] );
			}

			// Organizers add event speakers and hosts, so a groups activity says nothing about when the user was last active.
			if ( 'groups' !== $source ) {
				$this->maybe_update_last_activity( $data );
			}

			return true;
		}

		/**
		 *
		 * Adds/Updates user meta to track last activity.
		 *
		 */
		public static function maybe_update_last_activity( array $data = array() ) {

			$user = self::get_user( $data['user'] ?? ( $data['user_id'] ?? 0 ) );
			if ( ! $user ) {
				return;
			}

			$user_activity_cache_key = 'wporg-user-activity-logger-' . $user->ID;

			// Adds some caching to avoid unnecessary updates since we only store day.
			$user_activity_cache = wp_cache_get( $user_activity_cache_key );

			if ( $user_activity_cache ) {
				return;
			}

			// Only store date since we aim to cache for a day.
			update_user_meta( $user->ID, 'last_activity_tracker', date( 'Y-m-d 00:00:00' ) ); 
			wp_cache_set( $user_activity_cache_key, '1', '', DAY_IN_SECONDS );

			return;

		}

		/**
		 * Sanitize request args intended for `bp_activity_add()`.
		 *
		 * @throws Exception
		 */
		public static function sanitize_activity( array $activity ) : array {
			$defaults = array(
				// These items are intentionally left out as a precaution.
				// `id`, `recorded_time`, `is_spam`, `hide_sitewide`.

				// These are safe for clients to override.
				'action'            => '',
				'content'           => '',
				'component'         => false,
				'type'              => false,
				'primary_link'      => '',
				'user_id'           => false,
				'item_id'           => false,
				'secondary_item_id' => false,
			);

			$activity = array_intersect_key( $activity, $defaults );
			$activity = array_merge( $defaults, $activity );

			// Escaping `content` keeps it from being reinterpreted as block markup after BuddyPress unslashes it on output.
			$filters = array(
				'wp_kses_data'        => array( 'action' ),
				'esc_html'            => array( 'content' ),
				'sanitize_text_field' => array( 'component', 'type' ),
				'intval'              => array( 'user_id', 'item_id', 'secondary_item_id' ),
				'sanitize_url'        => array( 'primary_link' ),
			);

			foreach ( $filters as $filter => $keys ) {
				foreach ( $keys as $key ) {
					$activity[ $key ] = call_user_func( $filter, $activity[ $key ] );
				}
			}

			$user = self::get_user( $activity['user_id'] );

			if ( ! $user ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text API response; the interpolated user ID is intval()'d above.
				throw new Exception( '-1 Activity reported for unrecognized user ID: ' . $activity['user_id'] );
			}

			// Standardize on a WP_Error so that the rest of the file can assume it, rather than handling both.
			$activity['error_type'] = 'wp_error';

			return $activity;
		}

		/**
		 * Handles incoming activities for a forum.
		 *
		 * Recognized activities:
		 *  - Creating new topic
		 *  - Replying to a topic
		 *  - Editing a topic or reply
		 *  - Removing a topic
		 *  - Removing a topic reply
		 */
		private function handle_forum_activity( array $data ) {
			$user = self::get_user( $data['user'] );
			$type = '';

			// Check for valid user.
			if ( ! $user ) {
				return new WP_Error( 'unknown_user', 'Activity reported for unrecognized user : ' . sanitize_text_field( $data['user'] ), array( 'status' => 400 ) );
			}

			// Check for valid forum activities.
			$activities = array(
				'create-topic' => 'forum_topic_create',
				'update-topic' => 'forum_topic_update',
				'remove-topic' => 'forum_topic_remove',
				'create-reply' => 'forum_reply_create',
				'update-reply' => 'forum_reply_update',
				'remove-reply' => 'forum_reply_remove',
			);
			if ( ! empty( $data['activity'] ) && ! empty( $activities[ $data['activity'] ] ) ) {
				$type = $activities[ $data['activity'] ];
			} else {
				return new WP_Error( 'unknown_activity', 'Unrecognized forum activity.', array( 'status' => 400 ) );
			}

			// Check for required args.
			$required_args = array( 'forum_id' );
			if ( in_array( $type, array( 'forum_topic_create', 'forum_topic_update', 'forum_reply_create', 'forum_reply_update' ) ) ) {
				$required_args = array_merge( $required_args, array( 'title', 'site', 'url' ) );
			}
			if ( in_array( $type, array( 'forum_topic_create', 'forum_topic_update', 'forum_topic_remove' ) ) ) {
				$required_args[] = 'topic_id';
			} else {
				$required_args[] = 'post_id';
			}

			$has_required_args = $this->require_args( $required_args, $data );
			if ( is_wp_error( $has_required_args ) ) {
				return $has_required_args;
			}

			// Determine 'item_id' value based on context.
			$item_id = in_array( $type, array( 'forum_topic_create', 'forum_topic_update', 'forum_topic_remove' ) ) ?
				intval( $data['topic_id'] ) :
				intval( $data['post_id'] );

			// Find an existing activity uniquely identified by the reported criteria.
			// For a creation, this prevents duplication and permits a previously
			// trashed/spammed/unapproved activity to be restored.
			// For an edit, this is the activity whose excerpt gets refreshed.
			// For a removal, this is used to find the activity to mark it as spam.
			// Note: It's unlikely, but possible, that this is a non-unique request.
			$args = array(
				'user_id'           => $user->ID,
				'component'         => 'forums',
				'type'              => str_replace( array( 'update', 'remove' ), 'create', $type ),
				'item_id'           => $item_id,
				'secondary_item_id' => intval( $data['forum_id'] ),
			);
			$activity_id  = bp_activity_get_activity_id( $args );
			$activity_obj = $activity_id ? new BP_Activity_Activity( $activity_id ) : false;

			// Record the creation or edit of a topic or reply.
			if ( in_array( $type, array( 'forum_topic_create', 'forum_topic_update', 'forum_reply_create', 'forum_reply_update' ) ) ) {
				// Action message for topic creation.
				if ( in_array( $type, array( 'forum_topic_create', 'forum_topic_update' ) ) ) {
					$action = sprintf(
						'Created a topic, <i><a href="%s">%s</a></i>, on the site %s',
						esc_url( $data['url'] ),
						esc_html( $data['title'] ),
						esc_html( $data['site'] )
					);

				} else {
					 // Action message for reply creation.
					$action = sprintf(
						'Posted a <a href="%s">reply</a> to <i>%s</i>, on the site %s',
						esc_url( $data['url'] ),
						esc_html( $data['title'] ),
						esc_html( $data['site'] )
					);
				}

				if ( $activity_obj ) {
					if ( in_array( $type, array( 'forum_topic_create', 'forum_reply_create' ) ) ) {
						bp_activity_mark_as_ham( $activity_obj, 'by_source' );
					}

					// Keep the excerpt in sync with the post's current content.
					$activity_obj->action  = $action;
					$activity_obj->content = esc_html( $data['message'] ?? '' );

					return $activity_obj->save();
				}

				// Edits never add an activity, nor do topics and replies without an excerpt, such as quote-only ones.
				if ( in_array( $type, array( 'forum_topic_update', 'forum_reply_update' ) ) || empty( $data['message'] ) ) {
					return true;
				}

				$args = array(
					'user_id'           => $user->ID,
					'action'            => $action,
					'content'           => esc_html( $data['message'] ),
					'primary_link'      => esc_url( $data['url'] ),
					'component'         => 'forums',
					'type'              => $type,
					'item_id'           => $item_id,
					'secondary_item_id' => intval( $data['forum_id'] ),
					'hide_sitewide'     => false,
				);

				return bp_activity_add( $args );

			} elseif ( in_array( $type, array( 'forum_topic_remove', 'forum_reply_remove' ) ) ) {
				// Remove activity related to a topic or reply.
				if ( ! $activity_obj ) {
					// Verbose error on development environments.
					if ( 'production' != wp_get_environment_type() ) {
						return new WP_Error( 'unknown_activity_item', 'Activity not previously reported.', array( 'status' => 404 ) );
					}

					// Don't need to worry about this on production.
					return true;
				}

				bp_activity_mark_as_spam( $activity_obj, 'by_source' );
				$activity_obj->save();

				return true;
			}
		}

		/**
		 * Handles incoming activities for the Plugins Directory.
		 *
		 * Recognized activities:
		 *  - Creating new plugin
		 */
		private function handle_plugin_activity( array $data ) {
			$user = self::get_user( $data['user'] );

			if ( ! $user ) {
				return '-1 Activity reported for unrecognized user : ' . sanitize_text_field( $data['user'] );
			}

			$args = array(
				'user_id'           => $user->ID,
				'action'            => sprintf(
					'Released a new plugin, <a href="%s">%s</a>',
					esc_url( $data['url'] ),
					esc_html( $data['title'] )
				),
				'content'           => '',
				'primary_link'      => sanitize_url( $data['url'] ),
				'component'         => 'plugins',
				'type'              => 'plugin_create',
				'item_id'           => intval( $data['plugin_id'] ),
				'secondary_item_id' => false,
				'hide_sitewide'     => false,
			);

			return bp_activity_add( $args );
		}

		/**
		 * Handles incoming activities for the Themes Directory.
		 *
		 * Recognized activities:
		 *  - Creating new theme
		 */
		private function handle_theme_activity( array $data ) {
			$user = self::get_user( $data['user'] );

			if ( ! $user ) {
				return '-1 Activity reported for unrecognized user : ' . sanitize_text_field( $data['user'] );
			}

			$args = array(
				'user_id'           => $user->ID,
				'action'            => sprintf(
					'Released a new theme, <a href="%s">%s</a>',
					esc_url( $data['url'] ),
					esc_html( $data['title'] )
				),
				'content'           => '',
				'primary_link'      => sanitize_url( $data['url'] ),
				'component'         => 'themes',
				'type'              => 'theme_create',
				'item_id'           => intval( $data['theme_id'] ),
				'secondary_item_id' => false,
				'hide_sitewide'     => false,
			);

			return bp_activity_add( $args );
		}

		/**
		 * Handles incoming activities for a Trac install.
		 *
		 * Recognized activities:
		 *  - Creating new ticket
		 *  - Commenting on a ticket
		 *  - Making a commit
		 *  - Receiving props on a commit
		 */
		private function handle_trac_activity( array $data ) {
			$user = self::get_user( $data['user'] );

			if ( ! $user ) {
				return '-1 Activity reported for unrecognized user : ' . sanitize_text_field( $data['user'] );
			}

			if ( ! empty( $data['description'] ) ) {

				$args = array(
					'user_id'           => $user->ID,
					'action'            => sprintf( 'Created a new ticket in %s Trac', esc_html( $data['trac'] ) ),
					'content'           => esc_html( $data['title'] ),
					'component'         => 'tracs',
					'type'              => 'trac_ticket_create',
					'item_id'           => intval( $data['id'] ),
					'secondary_item_id' => false,
					'hide_sitewide'     => false,
				);

				return bp_activity_add( $args );

			} elseif ( ! empty( $data['comment'] ) ) {

				$args = array(
					'user_id'           => $user->ID,
					'action'            => sprintf( 'Posted a reply to <i>%s</i> in %s Trac', esc_html( $data['title'] ), esc_html( $data['trac'] ) ),
					'content'           => esc_html( $data['comment'] ),
					'component'         => 'tracs',
					'type'              => 'trac_comment_create',
					'item_id'           => intval( $data['id'] ),
					'secondary_item_id' => false,
					'hide_sitewide'     => false,
				);

				return bp_activity_add( $args );

			} else {

				// Record commit to committer's activity stream
				$args = array(
					'user_id'           => $user->ID,
					'action'            => sprintf( 'Committed [%s] to %s Trac', esc_html( $data['changeset'] ), esc_html( $data['trac'] ) ),
					'content'           => esc_html( $data['message'] ),
					'component'         => 'tracs',
					'type'              => 'trac_commit_create',
					'item_id'           => intval( $data['changeset'] ),
					'secondary_item_id' => false,
					'hide_sitewide'     => false,
				);

				$activity_id = bp_activity_add( $args );

				// Record props for each listed user
				$regex = '/props\s+((?:(?:\w+\b(?<!\bfixes))(?:[,][ ]*)?)+)/i';
				preg_match_all( $regex, $data['message'], $matches );
				$usernames = explode( ',', $matches[1][0] );
				$usernames = array_map( 'trim', $usernames );
				$usernames = array_filter( $usernames );
				foreach ( $usernames as $username ) {
					$user = self::get_user( $username );
					if ( empty( $user ) ) {
						continue;
					}
					$args = array(
						'user_id'           => $user->ID,
						'action'            => sprintf( 'Received props in %s', esc_html( $data['trac'] ) ),
						'content'           => esc_html( $data['message'] ),
						'component'         => 'tracs',
						'type'              => 'trac_props_mention',
						'item_id'           => intval( $data['changeset'] ),
						'secondary_item_id' => false,
						'hide_sitewide'     => false,
					);
					bp_activity_add( $args );
				}

				return $activity_id;
			}
		}

		/**
		 * Handles incoming activities for WordCamp.
		 */
		private function handle_wordcamp_activity( array $data ) {
			$user = self::get_user( $data['user'] );
			$type = '';

			if ( ! $user ) {
				return '-1 Activity reported for unrecognized user : ' . sanitize_text_field( $data['user'] );
			}

			if ( isset( $data['speaker_id'] ) && ! empty( $data['speaker_id'] ) ) {
				$type    = 'wordcamp_speaker_add';
				$item_id = $data['speaker_id'];

				$action = sprintf(
					'Confirmed as a speaker for <a href="%s">%s</a>',
					esc_url( $data['url'] ),
					esc_html( $data['wordcamp_name'] )
				);

			} elseif ( isset( $data['organizer_id'] ) && ! empty( $data['organizer_id'] ) ) {
				$type    = 'wordcamp_organizer_add';
				$item_id = $data['organizer_id'];

				$action = sprintf(
					'Joined the organizing team for <a href="%s">%s</a>',
					esc_url( $data['url'] ),
					esc_html( $data['wordcamp_name'] )
				);

			} elseif ( isset( $data['type'] ) && 'mentor_assign' === $data['type'] ) {
				$type          = 'wordcamp_mentor_assign';
				$item_id       = absint( $data['wordcamp_id'] );
				$wordcamp_name = sanitize_text_field( $data['wordcamp_name'] );

				if ( empty( $data['url'] ) ) {
					$action = 'Started mentoring ' . $wordcamp_name;
				} else {
					$action = sprintf(
						'Started mentoring <a href="%s">%s</a>',
						sanitize_url( $data['url'] ),
						$wordcamp_name
					);
				}

			} elseif ( isset( $data['attendee_id'] ) && ! empty( $data['attendee_id'] ) ) {
				$item_id = $data['attendee_id'];

				if ( 'attendee_registered' == $data['activity_type'] ) {
					$type = 'wordcamp_attendee_add';

					$action = sprintf(
						'Registered to attend <a href="%s">%s</a>',
						esc_url( $data['url'] ),
						esc_html( $data['wordcamp_name'] )
					);

				} elseif ( 'attendee_checked_in' == $data['activity_type'] ) {
					$type  = 'wordcamp_attendee_checked_in';
					$order = absint( $data['checked_in_count'] );

					$action = sprintf(
						'Is the %s person to arrive at <a href="%s">%s</a>',
						$this->append_ordinal_suffix( $order ),
						esc_url( $data['url'] ),
						esc_html( $data['wordcamp_name'] )
					);
				}
			}

			if ( empty( $type ) ) {
				return "-1 Unrecognized WordCamp activity.";
			}

			$args = array(
				'user_id'           => $user->ID,
				'action'            => $action,
				'content'           => '',
				'primary_link'      => sanitize_url( $data['url'] ?? '' ),
				'component'         => 'wordcamp',
				'type'              => $type,
				'item_id'           => intval( $item_id ),
				'secondary_item_id' => intval( $data['wordcamp_id'] ),
				'hide_sitewide'     => false,
			);

			$ret = bp_activity_add( $args );
			if ( ! $ret ) {
				$ret = "-1 Unable to save activity: \n";
				foreach ( $args as $k => $v ) {
					$ret .= "\t$k => $v\n";
				}
			}

			return $ret;
		}

		/*
		 * Append an ordinal suffix to the given number
		 *
		 * Based on https://stackoverflow.com/questions/3109978/php-display-number-with-ordinal-suffix
		 *
		 * @param int $number
		 *
		 * @return string
		 */
		private function append_ordinal_suffix( $number ) {
			$ends = array( 'th', 'st', 'nd', 'rd', 'th', 'th', 'th', 'th', 'th', 'th' );

			if ( ( $number % 100 ) >= 11 && ( $number % 100 ) <= 13 ) {
				$suffix = $ends[0];
			} else {
				$suffix = $ends[ $number % 10 ];
			}

			return $number . $suffix;
		}

		/**
		 * Handles incoming activities for WordPress Groups events on events.wordpress.org.
		 *
		 * One activity is kept per user, role, event and group. `add` creates it, or refreshes
		 * and restores an existing one. `remove` marks it as spam, so a later `add` can restore it.
		 *
		 * Speakers and hosts are sent once the event has ended, so the activity is dated after it.
		 * A restored activity is dated when it's restored, the same as a new one. A recurring
		 * series sends its speakers and hosts once, after its first date.
		 *
		 * Recognized roles:
		 *  - speaker
		 *  - host
		 *
		 * @param array $data The request data.
		 * @return int|bool|WP_Error The activity ID or true on success.
		 */
		private function handle_groups_activity( array $data ) {
			// Volunteers are reserved for later.
			$types = array(
				'speaker' => 'group_speaker_add',
				'host'    => 'group_host_add',
			);

			// Names the role, not an action, so it doesn't claim the event happened.
			$labels = array(
				'speaker' => array( 'Speaker at', 'Speaker at the recurring event' ),
				'host'    => array( 'Host of', 'Host of the recurring event' ),
			);

			foreach ( array( 'user', 'command', 'role', 'event_id', 'group_id', 'event_title', 'group_name', 'url', 'group_url', 'recurring' ) as $key ) {
				if ( isset( $data[ $key ] ) && ! is_scalar( $data[ $key ] ) ) {
					return new WP_Error( 'invalid_arg', 'Invalid argument: ' . $key, array( 'status' => 400 ) );
				}
			}

			$user = self::get_user( $data['user'] ?? '' );
			if ( ! $user ) {
				return new WP_Error( 'unknown_user', 'Activity reported for unrecognized user: ' . sanitize_text_field( $data['user'] ?? '' ), array( 'status' => 400 ) );
			}

			$command = $data['command'] ?? '';
			if ( ! in_array( $command, array( 'add', 'remove' ), true ) ) {
				return new WP_Error( 'unknown_command', 'Unrecognized groups command.', array( 'status' => 400 ) );
			}

			$role = (string) ( $data['role'] ?? '' );
			if ( ! isset( $types[ $role ] ) ) {
				return new WP_Error( 'unknown_role', 'Unrecognized groups role.', array( 'status' => 400 ) );
			}

			$required_args = array( 'event_id', 'group_id' );
			if ( 'add' === $command ) {
				$required_args = array_merge( $required_args, array( 'event_title', 'group_name', 'url', 'group_url' ) );
			}

			$has_required_args = $this->require_args( $required_args, $data );
			if ( is_wp_error( $has_required_args ) ) {
				return $has_required_args;
			}

			$event_id = absint( $data['event_id'] );
			$group_id = absint( $data['group_id'] );
			if ( ! $event_id || ! $group_id ) {
				return new WP_Error( 'invalid_ids', 'The event and group IDs must be positive integers.', array( 'status' => 400 ) );
			}

			// The type, event and group identify the activity, so a removed one can be found and restored.
			$args = array(
				'user_id'           => $user->ID,
				'component'         => 'community-events',
				'type'              => $types[ $role ],
				'item_id'           => $event_id,
				'secondary_item_id' => $group_id,
			);

			$activity_id  = bp_activity_get_activity_id( $args );
			$activity_obj = $activity_id ? new BP_Activity_Activity( $activity_id ) : false;

			if ( 'remove' === $command ) {
				// Nothing to remove. The sender retries errors, so this isn't one.
				if ( ! $activity_obj ) {
					return true;
				}

				bp_activity_mark_as_spam( $activity_obj, 'by_source' );

				return $activity_obj->save();
			}

			$url       = sanitize_url( $data['url'] );
			$group_url = sanitize_url( $data['group_url'] );

			foreach ( array( $url, $group_url ) as $link ) {
				$scheme = wp_parse_url( $link, PHP_URL_SCHEME );
				$host   = wp_parse_url( $link, PHP_URL_HOST );

				if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || 'events.wordpress.org' !== strtolower( (string) $host ) ) {
					return new WP_Error( 'invalid_url', 'Groups URLs must be on events.wordpress.org.', array( 'status' => 400 ) );
				}
			}

			$action = sprintf(
				'%s <a href="%s">%s</a> with <a href="%s">%s</a>',
				$labels[ $role ][ empty( $data['recurring'] ) ? 0 : 1 ],
				esc_url( $url ),
				esc_html( $data['event_title'] ),
				esc_url( $group_url ),
				esc_html( $data['group_name'] )
			);

			if ( $activity_obj ) {
				$was_removed = (bool) $activity_obj->is_spam;

				bp_activity_mark_as_ham( $activity_obj, 'by_source' );

				if ( $was_removed ) {
					$activity_obj->date_recorded = bp_core_current_time();
				}

				// The event or group may have been renamed or moved since the activity was recorded.
				$activity_obj->action       = $action;
				$activity_obj->primary_link = $url;

				return $activity_obj->save();
			}

			return bp_activity_add(
				array_merge(
					$args,
					array(
						'action'        => $action,
						'content'       => '',
						'primary_link'  => $url,
						'hide_sitewide' => false,
						'error_type'    => 'wp_error',
					)
				)
			);
		}

		/**
		 * Handles incoming activities for a WordPress install.
		 */
		private function handle_wordpress_activity( array $data ) {
			$user = self::get_user( $data['user'] );
			$content      = esc_html( $data['content'] );
			$primary_link = sanitize_url( $data['url'] );

			if ( ! $user ) {
				return '-1 Activity reported for unrecognized user : ' . sanitize_text_field( $data['user'] );
			}

			if ( isset( $data['comment_id'] ) && ! empty( $data['comment_id'] ) ) {
				$type    = 'blog_comment_create';
				$item_id = $data['comment_id'];
				$action  = sprintf(
					'Wrote a <a href="%s">comment</a> on the post <i>%s</i>, on the site %s',
					esc_url( $data['url'] ),
					esc_html( $data['title'] ),
					esc_html( $data['blog'] )
				);
			} elseif ( isset( $data['type'] ) && 'new' === $data['type'] ) {
				$type    = 'blog_post_create';
				$item_id = $data['post_id'];

				switch ( $data['post_type'] ) {
					case 'wporg_workshop':
						$post_type = 'workshop';
						break;

					case 'lesson-plan':
						$post_type = 'lesson plan';
						break;

					case 'course':
						$post_type = 'course';
						break;

					case 'handbook':
					case str_contains( $data['post_type'], '-handbook' ):
						$post_type = 'handbook page';
						break;

					default:
						$post_type = 'post';
				}

				$action = sprintf(
					'Wrote a new %s, <i><a href="%s">%s</a></i>, on the site %s',
					$post_type,
					esc_url( $data['url'] ),
					esc_html( $data['title'] ),
					esc_html( $data['blog'] )
				);
			} elseif ( isset( $data['type'] ) && 'update' === $data['type'] ) {
				// Handbooks are currently the only post type that send notifications of updates.
				$type    = 'blog_handbook_update';
				$item_id = $data['post_id'];
				$action  = ''; // Will be set by `digest_bump()`
				$content = false;
				$primary_link = sanitize_url( $data['blog_url'] ); // To group digest entries by site.

				if ( ! empty( $data['url'] ) && ! empty( $data['title'] ) ) {
					// Link the page itself while the digest holds a single update (#8228).
					$singular = sprintf(
						'Updated the handbook page <i><a href="%s">%s</a></i> on <a href="%s">%s</a>.',
						esc_url( $data['url'] ),
						sanitize_text_field( $data['title'] ),
						sanitize_url( $data['blog_url'] ),
						sanitize_text_field( $data['blog'] )
					);
					// `digest_bump()` runs this through sprintf(); escape literal
					// percent signs from encoded URLs or titles.
					$singular = str_replace( '%', '%%', $singular );
				} else {
					$singular = sprintf(
						'Updated a handbook page on <a href="%s">%s</a>.',
						sanitize_url( $data['blog_url'] ),
						sanitize_text_field( $data['blog'] )
					);
				}

				$plural = sprintf(
					'Made %s updates to handbook pages on <a href="%s">%s</a>.',
					'%s',
					sanitize_url( $data['blog_url'] ),
					sanitize_text_field( $data['blog'] )
				);
			}

			$args = array(
				'user_id'           => $user->ID,
				'action'            => $action,
				'content'           => $content,
				'primary_link'      => $primary_link,
				'component'         => 'blogs',
				'type'              => $type,
				'item_id'           => intval( $item_id ),
				'secondary_item_id' => false,
				'hide_sitewide'     => false,
			);

			if ( 'blog_handbook_update' === $type ) {
				$activity_id = $this->digest_bump( $args, 1, $singular, $plural, true );
			} else {
				$activity_id = bp_activity_add( $args );
			}

			return $activity_id;
		}

		/**
		 * Process activity stream requests from wordpress.slack.com (via api.wordpress.org).
		 *
		 * The giver/recipient IDs have already been validated by `api.w.org/.../props`, so we can assume they're
		 * valid.
		 *
		 * @return bool|string `true` if all activities are added, string error message if any of them fail.
		 */
		protected function handle_slack_activity( array $data ) {
			$activity_type  = sanitize_text_field( $data['activity'] );
			$user_case_args = array();
			$errors         = '';

			$default_args = array(
				'component'  => 'slack',
				'type'       => "slack_$activity_type",
				'error_type' => 'wp_error',
			);

			switch ( $activity_type ) {
				case 'props_given':
					$user_case_args = $this->handle_props_given( $data );
					break;

				default:
					$errors .= "-1 Unrecognized Slack activity. ";
			}

			if ( ! $errors ) {
				foreach ( $user_case_args as $case_args ) {
					$new_activity_args = array_merge( $default_args, $case_args );
					$activity_id       = bp_activity_add( $new_activity_args );

					if ( ! is_int( $activity_id ) ) {
						$errors .= sprintf(
							'-1 Unable to save activity for %d: %s. ',
							$case_args['user_id'],
							$activity_id->get_error_message()
						);
					}
				}
			}

			return $errors ?: true;
		}

		protected function handle_props_given( $post_unsafe ) {
			$giver_id       = (int) $post_unsafe['giver_user']['id'];
			$giver_username = sanitize_text_field( $post_unsafe['giver_user']['user_login'] );
			$recipient_ids  = array_map( 'intval', $post_unsafe['recipient_ids'] );
			$url            = wp_http_validate_url( $post_unsafe['url'] );
			$message        = sanitize_text_field( $post_unsafe['message'] );
			$message_id     = sanitize_text_field( $post_unsafe['message_id'] ); // {channel}-{timestamp}

			$action_given = sprintf(
				'<a href="%s">Gave props</a> in <a href="https://make.wordpress.org/chat/">Slack</a>',
				esc_url_raw( $url ),
			);

			$action_received = sprintf(
				'<a href="%1$s">Received props</a> from <a href="%2$s">@%3$s</a> in <a href="https://make.wordpress.org/chat/">Slack</a>',
				esc_url_raw( $url ),
				esc_url( 'https://profiles.wordpress.org/' . rawurlencode( $giver_username ) . '/' ),
				esc_html( $giver_username ),
			);

			$user_case_args[] = array(
				'user_id'      => $giver_id,
				'item_id'      => $message_id,
				'primary_link' => $url,
				'action'       => $action_given,
				'content'      => wp_kses_data( $message ),
			);

			foreach ( $recipient_ids as $recipient_id ) {
				$user_case_args[] = array(
					'user_id'      => $recipient_id,
					'item_id'      => $message_id,
					'primary_link' => $url,
					'action'       => $action_received,
					'content'      => wp_kses_data( $message ),
				);
			}

			return $user_case_args;
		}

		/**
		 * Process activity from translate.w.org (via api.wordpress.org).
		 *
		 * @return bool|string `true` if all activities are added, string error message if any of them fail.
		 * @throws Exception
		 */
		protected function handle_glotpress_activity( $post_unsafe ) {
			$activities = array();
			$errors     = '';

			// The client may send multiple activities in a single request.
			if ( isset( $post_unsafe['activities'] ) ) {
				$activities = $post_unsafe['activities'];
			} else {
				$activities[] = $post_unsafe;
			}

			foreach ( $activities as $activity ) {
				$bump        = intval( $activity['bump'] ?? 1 );
				$project  = $this->get_glotpress_project( $activity );
				$activity = $this->sanitize_activity( $activity );

				switch ( $activity['type'] ) {
					case 'glotpress_translation_suggested':
						$action = 'Suggested';
						break;

					case 'glotpress_translation_approved':
						$action = 'Translated';
						break;

					case 'glotpress_translation_reviewed':
						$action = 'Reviewed';
						break;
				}

				// Keep the projects from earlier today, so the digest can list all of them.
				$digest_id = $this->get_digest_id( $activity );
				$projects  = $digest_id ? ( bp_activity_get_meta( $digest_id, 'digest_projects', true ) ?: array() ) : array();

				// Sub-projects of one project can link to different pages, so group them by the project and keep the first link.
				if ( $project ) {
					$projects[ $project['key'] ?: $project['url'] ] ??= $project;
				}

				// `digest_bump()` runs this through sprintf(); escape literal percent signs from names or URLs.
				$where = $projects ? str_replace( '%', '%%', ' for ' . $this->format_glotpress_projects( $projects ) ) : '';

				$singular    = $action . ' %s string' . $where . ' on <a href="https://translate.wordpress.org">translate.wordpress.org</a>.';
				$plural      = $action . ' %s strings' . $where . ' on <a href="https://translate.wordpress.org">translate.wordpress.org</a>.';
				$activity_id = $this->digest_bump( $activity, $bump, $singular, $plural );

				if ( is_wp_error( $activity_id ) ) {
					$errors .= sprintf(
						'-1 Unable to save activity for %d: %s. ',
						$activity['user_id'],
						$activity_id->get_error_message()
					);
				} elseif ( $project && $activity_id ) {
					bp_activity_update_meta( $activity_id, 'digest_projects', $projects );
				}
			}

			return $errors ?: true;
		}

		/**
		 * Get the project of a translation activity, before `sanitize_activity()` drops its fields.
		 *
		 * @param array $activity The activity from translate.w.org.
		 * @return array Empty if the activity has no project.
		 */
		protected function get_glotpress_project( array $activity ): array {
			$project = array(
				'name'   => sanitize_text_field( $activity['project_name'] ?? '' ),
				'key'    => sanitize_text_field( $activity['project_key'] ?? '' ),
				'url'    => sanitize_url( $activity['project_url'] ?? '' ),
				'locale' => sanitize_text_field( $activity['project_locale'] ?? '' ),
			);

			return $project['name'] && $project['url'] ? $project : array();
		}

		/**
		 * List the projects of a translation digest, like "A, B, C, and 2 more".
		 *
		 * @param array $projects Each with a `name`, `url` and `locale`.
		 * @return string The linked project names.
		 */
		protected function format_glotpress_projects( array $projects ): string {
			// Name the locale only when the projects span more than one, like formal and informal German.
			$show_locale = count( array_unique( array_column( $projects, 'locale' ) ) ) > 1;
			$links       = array();

			foreach ( array_slice( $projects, 0, 3 ) as $project ) {
				$name    = $show_locale && $project['locale'] ? $project['name'] . ' in ' . $project['locale'] : $project['name'];
				$links[] = sprintf( '<a href="%s">%s</a>', esc_url( $project['url'] ), esc_html( $name ) );
			}

			if ( count( $projects ) > 3 ) {
				$links[] = ( count( $projects ) - 3 ) . ' more';
			}

			$last = array_pop( $links );

			if ( ! $links ) {
				return $last;
			}

			return implode( ', ', $links ) . ( count( $links ) > 1 ? ',' : '' ) . ' and ' . $last;
		}

		/**
		 * Process activity from the Photo Directory (wordpress.org/photos/).
		 *
		 * Recognized activities, each kept as a daily digest per user:
		 *  - Reviewing a photo: approving or rejecting it, by a moderator.
		 *  - Having a photo published, for its contributor. The `primary_link` is the contributor's photo archive.
		 *
		 * @param array $data The request data.
		 * @return int|WP_Error The activity ID.
		 * @throws Exception When the user ID is not recognized.
		 */
		protected function handle_photos_activity( array $data ) {
			$activity  = $this->sanitize_activity( $data );
			$directory = '<a href="https://wordpress.org/photos/">WordPress Photo Directory</a>';

			$activity['component'] = 'photos';

			switch ( $activity['type'] ) {
				case 'photos_photo_reviewed':
					$activity['primary_link'] = 'https://wordpress.org/photos/';

					$singular = 'Reviewed %s photo in the ' . $directory . '.';
					$plural   = 'Reviewed %s photos in the ' . $directory . '.';
					break;

				case 'photos_photo_published':
					if ( ! $activity['primary_link'] ) {
						$activity['primary_link'] = 'https://wordpress.org/photos/';
					}

					// `digest_bump()` runs this through sprintf(); escape literal percent signs in the URL.
					$archive = str_replace( '%', '%%', esc_url( $activity['primary_link'] ) );

					$singular = 'Published <a href="' . $archive . '">a photo</a> to the ' . $directory . '.';
					$plural   = 'Published <a href="' . $archive . '">%s photos</a> to the ' . $directory . '.';
					break;

				default:
					return new WP_Error( 'unknown_type', 'Unrecognized Photo Directory activity.', [ 'status' => 400 ] );
			}

			return $this->digest_bump( $activity, 1, $singular, $plural );
		}

		/**
		 * Bump the count for an activity digest.
		 *
		 * Many contributions happen too frequently to show each one on a profile, because they would quickly fill
		 * it, and crowd out all of the person's other activities. This creates a rolling digest, so that only 1
		 * entry per day is created. That single entry gets updated each time a new action occurs, so the latest
		 * count is always displayed.
		 *
		 * @param bool $group_by_site If `true`, a separate digest entry is created for each site; otherwise a
		 *                            single entry is shared across all sites. If `true`,
		 *                            `$new_activity['primary_link']` must be the _site_ URL, rather than the
		 *                            _post_ URL.
		 *
		 * @return WP_Error|int
		 */
		protected function digest_bump(
			array $new_activity, int $bump, string $action_singular, string $action_plural,
			bool $group_by_site = false
		) {
			// Standardize on this to reduce the number of paths in error handling code.
			// Also done in `sanitize_activity()`, but callers aren't guaranteed to use that.
			$new_activity['error_type'] = 'wp_error';

			$stored_activity_id = $this->get_digest_id( $new_activity, $group_by_site );
			$current_count      = (int) bp_activity_get_meta( $stored_activity_id, 'digest_count', true );
			$new_total          = $current_count + $bump;

			$new_action = sprintf(
				_n( $action_singular, $action_plural, $new_total ),
				number_format_i18n( $new_total )
			);

			if ( $stored_activity_id ) {
				$activity_object         = new BP_Activity_Activity( $stored_activity_id );
				$activity_object->action = $new_action;
				$saved                   = $activity_object->save();
				$activity_id             = is_wp_error( $saved ) ? $saved : $stored_activity_id;

				// Increase this even if couldn't update action, to preserve accurate count.
				bp_activity_update_meta( $stored_activity_id, 'digest_count', $new_total );

			} else {
				$new_activity['action'] = $new_action;
				$activity_id            = bp_activity_add( $new_activity );

				bp_activity_update_meta( $activity_id, 'digest_count', $bump );
			}

			return $activity_id;
		}

		/**
		 * Get today's digest entry for an activity.
		 *
		 * @param array $new_activity  The activity.
		 * @param bool  $group_by_site See `digest_bump()`.
		 * @return int|false The activity ID, or false if there's no entry yet.
		 */
		protected function get_digest_id( array $new_activity, bool $group_by_site = false ) {
			$columns = array( 'component', 'type', 'user_id' );

			if ( $group_by_site ) {
				$columns[] = 'primary_link';
			}

			$filter_query = array();

			foreach ( $columns as $column ) {
				$filter_query[] = array(
					'column'   => $column,
					'value'    => $new_activity[ $column ],
					'relation' => 'AND',
				);
			}

			$digest = bp_activity_get(
				array(
					'fields'       => 'ids',
					'per_page'     => 1,
					'date_query'   => array(
						array(
							'after' => gmdate( 'Y-m-d H:i:s', strtotime( 'today midnight' ) ),
						),
					),
					'filter_query' => $filter_query,
				)
			);

			return $digest['activities'][0] ?? false;
		}
	} /* /class WPOrg_Profiles_Activity_Handler */
} /* if class_exists */

if ( class_exists( 'WPOrg_Profiles_Activity_Handler' ) ) {
	WPOrg_Profiles_Activity_Handler::get_instance();
}

