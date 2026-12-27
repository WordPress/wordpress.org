<?php
namespace WordPressdotorg\Plugin_Directory\Jobs;

use WordPressdotorg\Plugin_Directory\Plugin_Directory;
use WordPressdotorg\Plugin_Directory\Standalone\Plugins_Info_API;
use WordPressdotorg\Plugin_Directory\Template;
use WordPressdotorg\Plugin_Directory\Tools;

/**
 * Handles interfacing with the api.WordPress.org/plugin/update-check/ API.
 *
 * @package WordPressdotorg\Plugin_Directory\Jobs
 */
class API_Update_Updater {

	/**
	 * The cron job to ensure all plugins in the `update_source` table are up-to-date.
	 * This cron is a backup in the event that the import doesn't trigger it correctly.
	 */
	public static function cron_trigger() {
		$out_of_date_plugins = self::get_out_of_date_plugins();

		if ( ! $out_of_date_plugins ) {
			return;
		}

		foreach ( $out_of_date_plugins as $plugin_slug ) {
			if ( ! self::update_single_plugin( $plugin_slug ) ) {
				// If the update failed, but yet we know the DB data differs, clear cached data and try again.
				$post = Plugin_Directory::get_plugin_post( $plugin_slug );
				clean_post_cache( $post->ID );
				self::update_single_plugin( $plugin_slug );
			}
		}
	}

	/**
	 * Finds the plugins whose `update_source` row is missing or no longer matches the plugin.
	 *
	 * @return string[] The plugin slugs.
	 */
	protected static function get_out_of_date_plugins(): array {
		global $wpdb;

		/*
		 * Each postmeta key is compared in its own query, starting from the `meta_key` index. A single query
		 * joining postmeta to every plugin has to read all of the metadata of each plugin, once per key.
		 * The joins keep it that way when table statistics are out of date: with IFNULL(), which also skips
		 * plugins without a row, the LEFT JOIN cannot become an inner join, which could scan all of `update_source`.
		 *
		 * `left( pm.meta_value, 128 )` is due to the short `version` field length and some plugins with absurdly long version strings.
		 *
		 * The post ID is selected so that UNION only merges a plugin with itself, not with one that has a similar slug.
		 */
		return $wpdb->get_col(
			"SELECT p.ID, p.post_name
			FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->prefix}update_source u ON p.ID = u.plugin_id
			WHERE
				p.post_type = 'plugin'
				AND (
					p.post_status IN( 'publish', 'disabled', 'closed' ) OR
					u.plugin_id IS NOT NULL
				)
				AND (
					u.plugin_id IS NULL OR
					u.last_updated != p.post_modified OR
					( u.available = 1 AND p.post_status NOT IN( 'publish', 'disabled' ) ) OR
					( u.available = 0 AND p.post_status IN( 'publish', 'disabled' ) )
				)

			UNION

			SELECT p.ID, p.post_name
			FROM {$wpdb->postmeta} pm
				LEFT JOIN {$wpdb->prefix}update_source u ON u.plugin_id = pm.post_id
				STRAIGHT_JOIN {$wpdb->posts} p FORCE INDEX (PRIMARY) ON p.ID = pm.post_id
			WHERE
				pm.meta_key = 'version'
				AND p.post_type = 'plugin'
				AND IFNULL( u.version != pm.meta_value AND u.version != left( pm.meta_value, 128 ), 0 )

			UNION

			SELECT p.ID, p.post_name
			FROM {$wpdb->postmeta} pm
				LEFT JOIN {$wpdb->prefix}update_source u ON u.plugin_id = pm.post_id
				STRAIGHT_JOIN {$wpdb->posts} p FORCE INDEX (PRIMARY) ON p.ID = pm.post_id
			WHERE
				pm.meta_key = 'stable_tag'
				AND p.post_type = 'plugin'
				AND IFNULL( u.stable_tag != pm.meta_value AND u.stable_tag != left( pm.meta_value, 128 ), 0 )

			UNION

			SELECT p.ID, p.post_name
			FROM {$wpdb->postmeta} pm
				LEFT JOIN {$wpdb->prefix}update_source u ON u.plugin_id = pm.post_id
				STRAIGHT_JOIN {$wpdb->posts} p FORCE INDEX (PRIMARY) ON p.ID = pm.post_id
			WHERE
				pm.meta_key = 'plugin_closed_date'
				AND p.post_type = 'plugin'
				AND pm.meta_value IS NOT NULL
				AND IFNULL(
					u.meta NOT LIKE '%closed_at%' OR
					(
						u.meta NOT LIKE '%closed_reason%' AND
						DATE_ADD( pm.meta_value, INTERVAL 60 DAY ) <= NOW()
					),
					0
				)",
			1
		);
	}

	/**
	 * Updates a single plugins `update_source` data.
	 *
	 * @param string $plugin_slug The plugin slug.
	 * @return bool
	 */
	public static function update_single_plugin( $plugin_slug ) {
		global $wpdb;
		$post = Plugin_Directory::get_plugin_post( $plugin_slug );

		if ( ! $post || ! in_array( $post->post_status, array( 'publish', 'disabled', 'closed' ) ) ) {
			$wpdb->delete( $wpdb->prefix . 'update_source', compact( 'plugin_slug' ) );
			wp_clear_scheduled_hook( "release_to_update_api:{$plugin_slug}" );
			return true;
		}

		$version          = get_post_meta( $post->ID, 'version', true );
		$requires_plugins = get_post_meta( $post->ID, 'requires_plugins', true );
		$release          = self::get_current_release( $post );
		$release_time     = self::compute_release_time( $post, $release );
		$existing_row     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT version, stable_tag, meta FROM {$wpdb->prefix}update_source WHERE plugin_slug = %s",
				$post->post_name
			)
		);

		$release_delay = (int) ( $release['release_delay'] ?? 0 );

		// Never judged by the Version header: an author can keep the served version's label on a new tag.
		$is_new_release = ! $existing_row || ! self::is_current_ref_served( $post, $existing_row );

		/*
		 * Hold a blocked release out of the row: the previous version keeps being
		 * served, the deferred serve is cancelled, and status changes still reach
		 * the row. Gated on the block alone — block_release() refuses served
		 * releases, so a held release is never already in the row.
		 */
		if ( self::is_release_blocked( $release ) ) {
			wp_clear_scheduled_hook( "release_to_update_api:{$post->post_name}" );

			if ( $existing_row ) {
				self::update_row_availability( $post, $existing_row->meta );
			}

			return true;
		}

		/*
		 * Defer the write for new versions still inside the cooldown window. While
		 * deferred, the existing `update_source` row (carrying the previous version)
		 * continues to be served by the update API. Reviewers force-release by setting
		 * `release_delay = 0` on the release meta.
		 *
		 * The deferred cron fires at exactly $cooldown_until, so by definition this
		 * gate is false when called from cron_trigger_release() and no explicit bypass
		 * is needed.
		 *
		 * Only the version bump waits for the cooldown: a status change made
		 * mid-cooldown (a closure, a reopen) reaches the existing row right away,
		 * while it keeps serving the previous release's data. Until the cooldown
		 * expires, cron_trigger() keeps re-selecting the plugin and this write
		 * repeats as a no-op.
		 */
		if ( $release_delay && $is_new_release ) {
			$cooldown_until = $release_time + $release_delay;
			if ( $cooldown_until > time() ) {
				self::queue_release_to_update_api( $post->post_name, $cooldown_until );

				if ( $existing_row ) {
					self::update_row_availability( $post, $existing_row->meta );
				}

				return true;
			}
		}

		// When publishing a new version under an active cooldown, anchor `release_time`
		// to now — that's the moment the version is actually available to sites. Keeps
		// phased_rollout()'s `manual-updates-24hr` window measuring from public availability,
		// even if the commit/confirmation was long ago because the cooldown deferred the write.
		if ( $release_delay && $is_new_release ) {
			$release_time = time();
		}

		$meta = array(
			'release_time'    => $release_time,
			'last_version'    => $post->last_version ?? '',
			'last_stable_tag' => $post->last_stable_tag ?? '',
		);

		$meta = array_merge( $meta, self::get_close_meta( $post ) );

		// Add phased rollout strategy data if needed.
		if ( $release && ! empty( $release['rollout_strategy'] ) ) {
			$meta['rollout'] = array(
				'strategy' => $release['rollout_strategy'],
			);
		}

		// The deferred event (if any) has either fired or been pre-empted by a force-release
		// or status change. Clear any leftover schedule so the cron table doesn't grow.
		wp_clear_scheduled_hook( "release_to_update_api:{$post->post_name}" );

		$data = array(
			'plugin_id'        => $post->ID,
			'plugin_slug'      => $post->post_name,
			'available'        => (int) self::is_available( $post ),
			'version'          => $version,
			'stable_tag'       => get_post_meta( $post->ID, 'stable_tag', true ),
			'plugin_name'      => strip_tags( get_post_meta( $post->ID, 'header_name', true ) ),
			'plugin_name_san'  => sanitize_title_with_dashes( strip_tags( get_post_meta( $post->ID, 'header_name', true ) ) ),
			'plugin_author'    => strip_tags( get_post_meta( $post->ID, 'header_author', true ) ),
			'tested'           => get_post_meta( $post->ID, 'tested', true ),
			'requires'         => get_post_meta( $post->ID, 'requires', true ),
			'requires_php'     => get_post_meta( $post->ID, 'requires_php', true ),
			'requires_plugins' => $requires_plugins ? serialize( $requires_plugins ) : '',
			'upgrade_notice'   => get_post_meta( $post->ID, 'upgrade_notice', true )[ $version ] ?? '',
			'assets'           => serialize( self::get_plugin_assets( $post ) ),
			'meta'             => $meta ? serialize( $meta ) : '',
			'last_updated'     => $post->post_modified,
		);

		if (
			! $wpdb->update( $wpdb->prefix . 'update_source', $data, array( 'plugin_slug' => $post->post_name ) ) &&
			! $wpdb->get_var( $wpdb->prepare( "SELECT `plugin_slug` FROM `{$wpdb->prefix}update_source` WHERE `plugin_slug` = %s", $post->post_name ) )
		) {
			if ( ! $wpdb->insert( $wpdb->prefix . 'update_source', $data ) ) {
				return false;
			}
		}

		self::clear_plugin_caches( $plugin_slug );

		// Sync the latest version to Stats.
		if ( function_exists( '\WordPressdotorg\Stats\sync_latest_version' ) ) {
			\WordPressdotorg\Stats\sync_latest_version(
				'plugin',
				array(
					$plugin_slug => $version,
				)
			);
		}

		return true;
	}

	/**
	 * The release currently served from `update_source`.
	 *
	 * @param string $plugin_slug The plugin slug.
	 * @return object|null Row with `version` and `stable_tag`, or null when the plugin isn't in `update_source`.
	 */
	public static function get_served_release( $plugin_slug ) {
		global $wpdb;

		return $wpdb->get_row(
			$wpdb->prepare(
				"SELECT version, stable_tag FROM {$wpdb->prefix}update_source WHERE plugin_slug = %s",
				$plugin_slug
			)
		);
	}

	/**
	 * The ref a plugin's current version is served from: its stable tag, or
	 * `trunk@{version}` for trunk-stable plugins, as release rows are keyed.
	 *
	 * @param \WP_Post $post The plugin post.
	 * @return string The ref.
	 */
	public static function get_current_ref( $post ) {
		return self::build_ref(
			get_post_meta( $post->ID, 'stable_tag', true ),
			get_post_meta( $post->ID, 'version', true )
		);
	}

	/**
	 * Whether a plugin's current ref is the one its `update_source` row serves.
	 *
	 * Compared by ref rather than by the release the ref resolves to: a
	 * fallback-resolved release keeps its own tag, and the Version header alone
	 * can be kept at the served label on a new tag. The row's columns are
	 * varchar(128), so the meta is truncated to match before the refs are built.
	 *
	 * @param \WP_Post $post   The plugin post.
	 * @param object   $served The `update_source` row, with `version` and `stable_tag`.
	 * @return bool
	 */
	public static function is_current_ref_served( $post, $served ) {
		$current_ref = self::build_ref(
			substr( (string) get_post_meta( $post->ID, 'stable_tag', true ), 0, 128 ),
			substr( (string) get_post_meta( $post->ID, 'version', true ), 0, 128 )
		);

		return self::build_ref( $served->stable_tag, $served->version ) === $current_ref;
	}

	/**
	 * Build the ref a stable tag and version are served from.
	 *
	 * @param string $stable_tag The stable tag; empty or 'trunk' for trunk-stable plugins.
	 * @param string $version    The version, keying trunk-stable refs.
	 * @return string The ref.
	 */
	protected static function build_ref( $stable_tag, $version ) {
		return ( ! $stable_tag || 'trunk' === $stable_tag )
			? 'trunk@' . $version
			: (string) $stable_tag;
	}

	/**
	 * The release being served or held for a plugin's current version.
	 *
	 * Resolved strictly by the stable tag — the source of the served package —
	 * so a Version header that disagrees with its tag cannot redirect a hold
	 * onto a different release. Trunk-stable plugins resolve by their
	 * `trunk@{version}` key instead; their identity is the header version.
	 * Strict matching, unlike Plugin_Directory::get_release()'s loose lookup
	 * (`'1.4' == '1.40'`), which could land on the wrong release.
	 *
	 * When the ref has no release row (a stable tag flipped to trunk at an
	 * unchanged version creates none), the version-named — then version-
	 * carrying — release is a fallback: a miss would fail the block and
	 * cooldown gates open, and the fallback never overrides a ref-resolved
	 * hold.
	 *
	 * @param \WP_Post $post The plugin post.
	 * @return array|false The matching release row, or false when none exists.
	 */
	public static function get_current_release( $post ) {
		$target   = self::get_current_ref( $post );
		$releases = (array) Plugin_Directory::get_releases( $post );

		foreach ( $releases as $release ) {
			if ( isset( $release['tag'] ) && (string) $release['tag'] === (string) $target ) {
				return $release;
			}
		}

		$version = (string) get_post_meta( $post->ID, 'version', true );
		if ( '' === $version ) {
			return false;
		}

		$carrying = false;
		foreach ( $releases as $release ) {
			if ( (string) ( $release['tag'] ?? '' ) === $version ) {
				return $release;
			}
			if ( ! $carrying && (string) ( $release['version'] ?? '' ) === $version ) {
				$carrying = $release;
			}
		}

		return $carrying;
	}

	/**
	 * Whether a release is being held out of `update_source` by a block.
	 *
	 * Blocks are recorded on the release meta as `release_block`, and cleared by
	 * Plugin_Directory::add_release() with `unblock => true`.
	 *
	 * @param array|bool $release The release row from Plugin_Directory::get_release(), or false.
	 * @return bool True when the release is being held out of `update_source`.
	 */
	public static function is_release_blocked( $release ) {
		return is_array( $release ) && ! empty( $release['release_block'] );
	}

	/**
	 * Hold a plugin's current version out of `update_source` until it's force-released.
	 *
	 * The block is scoped to this one release: a later version escapes the hold,
	 * so an author can ship a fix without reviewer intervention, while the held
	 * version itself stays blocked until a reviewer force-releases it.
	 *
	 * The counterpart to force_release(). It refuses when the version cannot be
	 * held: no plugin, no release, or the release already being served. Blocking
	 * an already-held release is a no-op success that preserves the existing
	 * block. Capability checks and audit logging are the caller's.
	 *
	 * @param string $plugin_slug The plugin slug.
	 * @param array  $block       The block to record; 'blocked_at' is added here.
	 * @return bool Whether the version is held as a result.
	 */
	public static function block_release( $plugin_slug, array $block ) {
		$post = Plugin_Directory::get_plugin_post( $plugin_slug );
		if ( ! $post ) {
			return false;
		}

		$release = self::get_current_release( $post );
		if ( ! $release ) {
			return false;
		}

		// Already live: a block can't un-ship a served release.
		$served = self::get_served_release( $plugin_slug );
		if ( $served && self::is_current_ref_served( $post, $served ) ) {
			return false;
		}

		// Already held; recording a second block would merge it into the first.
		if ( self::is_release_blocked( $release ) ) {
			return true;
		}

		$block['blocked_at'] = time();

		$recorded = Plugin_Directory::add_release(
			$post,
			array(
				'tag'           => $release['tag'],
				'release_block' => $block,
			)
		);
		if ( ! $recorded ) {
			return false;
		}

		// Cancel a serve scheduled for cooldown-end; the row keeps the previous version.
		self::update_single_plugin( $plugin_slug );

		return true;
	}

	/**
	 * Sync the status-dependent `update_source` fields for a plugin whose
	 * version bump is deferred by a release cooldown.
	 *
	 * The row keeps serving the previous release's data; only its availability
	 * and closure meta follow the plugin's current status. `version` and
	 * `last_updated` are deliberately left untouched: the stale freshness
	 * marker keeps the plugin matching cron_trigger()'s out-of-date query, so
	 * the backup recovery path survives even when the version clauses are
	 * blinded by their 128-character truncation allowance.
	 *
	 * @param \WP_Post    $post     The plugin post.
	 * @param string|null $row_meta The row's current `meta` column value.
	 * @return bool Whether the row changed.
	 */
	protected static function update_row_availability( $post, $row_meta ) {
		global $wpdb;

		$meta = maybe_unserialize( $row_meta );
		$meta = is_array( $meta ) ? $meta : array();
		unset( $meta['closed_at'], $meta['closed_reason'] );
		$meta = array_merge( $meta, self::get_close_meta( $post ) );

		$updated = $wpdb->update(
			$wpdb->prefix . 'update_source',
			array(
				'available' => (int) self::is_available( $post ),
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Matches the update_source meta format.
				'meta'      => $meta ? serialize( $meta ) : '',
			),
			array( 'plugin_slug' => $post->post_name )
		);

		if ( $updated ) {
			self::clear_plugin_caches( $post->post_name );
		}

		return (bool) $updated;
	}

	/**
	 * Whether a plugin's `update_source` row should be marked available.
	 *
	 * @param \WP_Post $post The plugin post.
	 * @return bool
	 */
	protected static function is_available( $post ) {
		return in_array( $post->post_status, array( 'publish', 'disabled' ), true );
	}

	/**
	 * Return the closure fields for a plugin's `update_source` meta.
	 *
	 * @param \WP_Post $post The plugin post.
	 * @return array Empty for plugins that are not disabled or closed.
	 */
	protected static function get_close_meta( $post ) {
		$meta = array();

		if ( in_array( $post->post_status, array( 'disabled', 'closed' ), true ) ) {
			$closed_data = Template::get_close_data( $post );
			if ( $closed_data ) {
				// Close date is sometimes unknown, only include the Day of closure.
				$meta['closed_at'] = $closed_data['date'] ? gmdate( 'Y-m-d', strtotime( $closed_data['date'] ) ) : false;
				if ( $closed_data['public'] ) {
					$meta['closed_reason'] = $closed_data['reason'] ? $closed_data['reason'] : 'unknown';
				}
			}
		}

		return $meta;
	}

	/**
	 * Clear the update-check and plugin information caches for a plugin.
	 *
	 * @param string $plugin_slug The plugin slug.
	 */
	protected static function clear_plugin_caches( $plugin_slug ) {
		// ~34char prefix, Memcache limit of 255char per key.
		$plugin_details_cache_key = 'plugin_details:' . ( strlen( $plugin_slug ) > 200 ? 'md5:' . md5( $plugin_slug ) : $plugin_slug );
		wp_cache_delete( $plugin_details_cache_key, 'update-check-3' );

		// Clear plugin info caches also.
		Plugins_Info_API::flush_plugin_information_cache( $plugin_slug );
	}

	/**
	 * Determine the release timestamp for a plugin version.
	 *
	 * Anchored on the later of the version's commit time (`version_date`) and the
	 * release row's own date — a new tag at an unchanged version, or a re-opened
	 * release, moves only the latter, and unlike post_modified neither slides on
	 * unrelated post edits — and replaced by the latest committer-confirmation
	 * time when release confirmations are required (the version isn't really
	 * "released" until the last confirmation lands).
	 *
	 * @param \WP_Post   $post    The plugin post.
	 * @param array|bool $release The release row from Plugin_Directory::get_release(), or false.
	 * @return int Unix timestamp.
	 */
	public static function compute_release_time( $post, $release ) {
		$release_time = max(
			$post->version_date ? (int) strtotime( $post->version_date ) : 0,
			(int) ( $release['date'] ?? 0 )
		);
		if ( ! $release_time ) {
			$release_time = strtotime( $post->post_modified );
		}

		if (
			$release &&
			$release['confirmations_required'] &&
			$release['confirmations']
		) {
			$release_time = max( $release['confirmations'] );
		}

		return $release_time;
	}

	/**
	 * Schedule a deferred release-to-update-api cron event for a plugin, replacing
	 * any earlier event so a follow-up commit fully resets the cooldown window.
	 *
	 * @param string $plugin_slug    The plugin slug.
	 * @param int    $cooldown_until Unix timestamp when the deferred event should fire.
	 */
	public static function queue_release_to_update_api( $plugin_slug, $cooldown_until ) {
		wp_clear_scheduled_hook( "release_to_update_api:{$plugin_slug}" );
		wp_schedule_single_event( $cooldown_until, "release_to_update_api:{$plugin_slug}" );
	}

	/**
	 * Cron handler for `release_to_update_api:{slug}`. Fires when the cooldown
	 * expires; writes the new version to `update_source` immediately. The slug
	 * is recovered from the dynamic hook name so no args need flow through cron.
	 */
	public static function cron_trigger_release() {
		list( , $plugin_slug ) = explode( ':', current_filter(), 2 );
		self::update_single_plugin( $plugin_slug );
	}

	/**
	 * Reviewer force-release: lift any release block — this is the only way to
	 * clear one — and the cooldown for a plugin's current version, then write it
	 * to `update_source` immediately. Logs the action with the supplied reason.
	 *
	 * Capability checks must be performed by the caller.
	 *
	 * @param string   $plugin_slug The plugin slug.
	 * @param string   $reason      Free-text reason recorded in the audit log.
	 * @param \WP_User $user        The acting user. Defaults to the current user.
	 * @return bool True on success.
	 */
	public static function force_release( $plugin_slug, $reason, $user = null ) {
		if ( ! $user ) {
			$user = wp_get_current_user();
		}

		$post = Plugin_Directory::get_plugin_post( $plugin_slug );
		if ( ! $post ) {
			return false;
		}

		$release = self::get_current_release( $post );

		if ( ! $release ) {
			return false;
		}

		$version = $release['version'];

		// Log only what is actually lifted: a deleted block's only trace, and the cooldown only while it still runs.
		$was_blocked   = self::is_release_blocked( $release );
		$release_delay = (int) ( $release['release_delay'] ?? 0 );
		$in_cooldown   = $release_delay && self::compute_release_time( $post, $release ) + $release_delay > time();

		$lifted = array();
		if ( $was_blocked ) {
			$lifted[] = 'lifting the release block';
		}
		if ( $in_cooldown ) {
			$lifted[] = sprintf( 'bypassing the %d-hour release cooldown', $release_delay / HOUR_IN_SECONDS );
		}

		Tools::audit_log(
			sprintf(
				'Force-released version %s%s. Reason: %s',
				$version,
				$lifted ? ', ' . implode( ' and ', $lifted ) : '',
				$reason
			),
			$post
		);

		Plugin_Directory::add_release(
			$post,
			array(
				'tag'           => $release['tag'],
				'release_delay' => 0,
				'unblock'       => true,
			)
		);

		// Track what the force-release skipped: a readable reason total, and a per-plugin breakdown (groups display values, not a sum).
		if ( function_exists( 'bump_stats_extra' ) && 'production' === wp_get_environment_type() ) {
			if ( $was_blocked ) {
				bump_stats_extra( 'plugin-force-release', 'block' );
				bump_stats_extra( 'plugin-force-release-block', $post->post_name );
			}
			if ( $in_cooldown ) {
				bump_stats_extra( 'plugin-force-release', 'cooldown' );
				bump_stats_extra( 'plugin-force-release-cooldown', $post->post_name );
			}
		}

		return self::update_single_plugin( $plugin_slug );
	}

	static function get_plugin_assets( $post ) {
		$icons = $banners = $banners_rtl = array();

		$raw_icons   = Template::get_plugin_icon( $post, 'raw' );
		$raw_banners = Template::get_plugin_banner( $post, 'raw_with_rtl' );

		// Banners
		if ( !empty( $raw_banners['banner_2x'] ) ) {
			$banners['2x'] = $raw_banners['banner_2x'];
		}
		if ( !empty( $raw_banners['banner'] ) ) {
			$banners['1x'] = $raw_banners['banner'];
		}

		// RTL Banners (get_plugin_banner 'raw_with_rtl' returns these)
		if ( !empty( $raw_banners['banner_2x_rtl'] ) ) {
			$banners_rtl['2x'] = $raw_banners['banner_2x_rtl'];
		}
		if ( !empty( $raw_banners['banner_rtl'] ) ) {
			$banners_rtl['1x'] = $raw_banners['banner_rtl'];
		}

		// Icons.
		if ( !empty( $raw_icons['icon_2x'] ) ) {
			$icons['2x'] = $raw_icons['icon_2x'];
		}
		if ( !empty( $raw_icons['icon'] ) ) {
			$icons['1x'] = $raw_icons['icon'];
		}
		if ( !empty( $raw_icons['svg'] ) ) {
			$icons['svg'] = $raw_icons['svg'];
		}
		if ( !empty( $raw_icons['generated'] ) ) {
			// Geopattern SVG will be in 'icon':
			$icons['default'] = $raw_icons['icon'];

			// Don't set the `1x` field when it's a geopattern icon
			unset( $icons['1x'] );
		}

		return (object) compact( 'icons', 'banners', 'banners_rtl' );
	}

}

/*
CREATE TABLE `{$prefix}_update_source` (
  `plugin_id` bigint(20) unsigned NOT NULL,
  `plugin_slug` varchar(255) NOT NULL DEFAULT '',
  `available` tinyint(4) NOT NULL,
  `version` varchar(128) NOT NULL DEFAULT '0.0',
  `stable_tag` varchar(128) NOT NULL DEFAULT 'trunk',
  `plugin_name` varchar(255) NOT NULL DEFAULT '',
  `plugin_name_san` varchar(255) NOT NULL DEFAULT '',
  `plugin_author` varchar(255) NOT NULL DEFAULT '',
  `tested` varchar(128) NOT NULL DEFAULT '',
  `requires` varchar(128) NOT NULL DEFAULT '',
  `requires_php` varchar(128) NOT NULL DEFAULT '',
  `requires_plugins` text NOT NULL DEFAULT '',
  `upgrade_notice` text,
  `assets` text DEFAULT NULL,
  `meta` text DEFAULT NULL,
  `last_updated` datetime NOT NULL,
  PRIMARY KEY (`plugin_id`),
  UNIQUE KEY `plugin_slug` (`plugin_slug`),
  KEY `plugin_name` (`plugin_name`),
  KEY `plugin_name_san` (`plugin_name_san`)
) ENGINE=InnoDB DEFAULT CHARSET=latin1;
*/
