<?php
/**
 * Contribution metrics for the team-pledges directory (Page 1 of the
 * Five for the Future redesign).
 *
 * Returns per-user-id real counts of high-weight, medium-weight and
 * low-weight contributions in a rolling window, aggregated from:
 *
 *   - trac_<team>_props      (release credits — high weight)
 *   - trac_<team>_revisions  (committed work — medium weight, when author maps)
 *   - wporg_github_activity  (PRs, pushes, issues — tiered by category)
 *   - bpmain_wporg_activity  (profile activity, e.g. Photo Directory, translate.wordpress.org, events — high weight)
 *
 * Weight tiers per spec:
 *   weighted_volume = 3 * high_count + 1 * medium_count + 0 * low_count
 *
 * Bulk-queries the database (one query per signal source, GROUP BY user_id)
 * and caches the result for an hour.
 *
 * @package WordPressdotorg\Make\Breathe_2024
 */

namespace WordPressdotorg\Make\Breathe_2024\ContributionMetrics;

defined( 'WPINC' ) || die();

const WINDOW_DAYS_DEFAULT = 30;
const WINDOW_DAYS_ALLOWED = array( 30, 90, 180 );
const CACHE_GROUP         = '5ftf';
const CACHE_PREFIX        = '5ftf_contrib_metrics_v1_';

/**
 * Teams that currently have wired-up contribution tracking. Other teams render
 * an invitation/guide page (page-pledges.php branches on this).
 *
 * To enable a new team:
 *   1. Define what counts as a verified contribution with the team.
 *   2. Wire the data source into get_team_contribution_metrics().
 *   3. Add the team's post_name slug to this list.
 */
const TEAMS_WITH_DATA = array(
	'community',
	'core',
	'core-ai',
	'flow', // https://make.wordpress.org/test.
	'meta',
	'photos',
	'polyglots',
);

/**
 * Teams whose profile activity counts one contribution per daily digest,
 * rather than one per action in it.
 */
const PROFILE_ACTIVITY_COUNTED_BY_DAY = array(
	'polyglots',
);

/**
 * Whether the given team has wired-up contribution tracking.
 */
function team_has_tracking_data( string $slug ): bool {
	return in_array( $slug, TEAMS_WITH_DATA, true );
}

/**
 * Resolve a user-provided window-days value to one of the allowed buckets.
 * Falls back to WINDOW_DAYS_DEFAULT on anything else.
 */
function resolve_window_days( $raw ): int {
	$n = (int) $raw;
	return in_array( $n, WINDOW_DAYS_ALLOWED, true ) ? $n : WINDOW_DAYS_DEFAULT;
}

/**
 * Map a team slug (post_name of the make_site) to the internal "trac" key
 * used by the trac_*_props / trac_*_revisions tables.
 *
 * Returns an empty string when the team has no Trac data source.
 */
function team_to_trac( string $slug ): string {
	$map = array(
		'core'       => 'core',
		'meta'       => 'meta',
		'bbpress'    => 'bbpress',
		'buddypress' => 'buddypress',
	);
	return isset( $map[ $slug ] ) ? $map[ $slug ] : '';
}

/**
 * Map a team slug to the GitHub repos whose activity counts toward that team's
 * weighted_volume.
 *
 * The wporg_github_activity table collects events across every WordPress/* repo
 * into a single global table. Without scoping, a contributor's PRs to unrelated
 * repos (e.g. openverse, plugins) would inflate weighted_volume on every team
 * page they appear on, and the "in <repo>" card summary would surface non-team
 * repos as evidence of team contribution.
 *
 * Returns an empty array when the team has no mapped repos — the GitHub branch
 * of get_team_contribution_metrics() is skipped in that case.
 *
 * Repo slugs match the value stored in wporg_github_activity.repo (typically
 * 'owner/name' as reported by the GitHub webhook ingest).
 *
 * @return string[]
 */
function team_to_github_repos( string $slug ): array {
	$map = array(
		'core'    => array( 'WordPress/gutenberg', 'WordPress/wordpress-develop' ),
		'core-ai' => array( // Core AI team, at make.wordpress.org/ai/.
			'WordPress/abilities',
			'WordPress/abilities-api',
			'WordPress/agent-skills',
			'WordPress/ai',
			'WordPress/ai-provider-for-anthropic',
			'WordPress/ai-provider-for-google',
			'WordPress/ai-provider-for-ollama',
			'WordPress/ai-provider-for-openai',
			'WordPress/mcp-adapter',
			'WordPress/php-ai-client',
			'WordPress/php-mcp-schema',
			'WordPress/wp-ai-client',
			'WordPress/wp-bench',
		),
		'meta'    => array(
			'WordPress/five-for-the-future',
			'WordPress/meeting-calendar',
			'WordPress/pattern-directory',
			'WordPress/props-bot-action',
			'WordPress/wordcamp.org',
			'WordPress/wordpress.org',
			'WordPress/wporg-developer',
			'WordPress/wporg-developer-blog',
			'WordPress/wporg-documentation-2022',
			'WordPress/wporg-gutenberg',
			'WordPress/wporg-main-2022',
			'WordPress/wporg-make',
			'WordPress/wporg-mu-plugins',
			'WordPress/wporg-news-2021',
			'WordPress/wporg-parent-2021',
			'WordPress/wporg-photo-directory',
			'WordPress/wporg-repo-tools',
			'WordPress/wporg-showcase-2022',
			'WordPress/wporg-theme-directory',
			'WordPress/wporg-two-factor',
		),
		'flow'    => array( 'WordPress/test-handbook' ), // Test team, formerly Flow.
	);
	return isset( $map[ $slug ] ) ? $map[ $slug ] : array();
}

/**
 * Map a team slug to the WordPress.org profile activity types that count toward
 * that team's weighted_volume, all as high-weight contributions.
 *
 * Most of these activities are daily digests: one row per user, type and day, with
 * the number of actions in its `digest_count` meta. Each action counts, unless the
 * team is in PROFILE_ACTIVITY_COUNTED_BY_DAY, where each digest counts once.
 * Event activities have no `digest_count`, so each row counts as one action.
 *
 * Returns an empty array when the team has no mapped activity types — the
 * profile activity branch of get_team_contribution_metrics() is skipped in that
 * case.
 *
 * @param string $slug The team's post_name (e.g. "photos").
 *
 * @return string[]
 */
function team_to_profile_activity_types( string $slug ): array {
	$map = array(
		'community' => array(
			'group_host_add',
			'group_speaker_add',
			'wordcamp_mentor_assign',
			'wordcamp_organizer_add',
			'wordcamp_speaker_add',
		),
		'photos'    => array( 'photos_photo_published', 'photos_photo_reviewed' ),
		'polyglots' => array( 'glotpress_translation_approved', 'glotpress_translation_reviewed' ),
	);
	return isset( $map[ $slug ] ) ? $map[ $slug ] : array();
}

/**
 * Categorise a wporg_github_activity row's `category` field into a weight tier.
 *
 * High tier   — merged PRs (pr_merge / pr_merged).
 * Medium tier — pushes (commits), opened/closed PRs, closed issues (triage action).
 * Low tier    — opened issues, reopened PRs, anything else.
 *
 * @return string 'high' | 'medium' | 'low'
 */
function github_category_to_tier( string $category ): string {
	switch ( $category ) {
		case 'pr_merge':
		case 'pr_merged':
			return 'high';

		case 'push':
		case 'pr_opened':
		case 'pr_closed':
		case 'issue_closed':
			return 'medium';

		default:
			return 'low';
	}
}

/**
 * Default empty metrics shape for a single user.
 */
function empty_metrics(): array {
	return array(
		'high_count'      => 0,
		'medium_count'    => 0,
		'low_count'       => 0,
		'weighted_volume' => 0,
		'last_activity'   => null,
		'top_repos'       => array(),
	);
}

/**
 * Fetch contribution metrics for a list of contributor user_ids on a given team.
 *
 * @param int[]  $user_ids  WP.org user IDs.
 * @param string $team_slug The team's post_name (e.g. "core", "meta").
 *
 * @return array<int, array> Keyed by user_id. Each entry contains:
 *   - high_count
 *   - medium_count
 *   - low_count
 *   - weighted_volume (3 * high + 1 * medium)
 *   - last_activity (unix ts or null)
 *   - top_repos (array of [repo => count] sorted desc)
 */
function get_team_contribution_metrics( array $user_ids, string $team_slug, int $window_days = WINDOW_DAYS_DEFAULT ): array {
	$user_ids    = array_values( array_unique( array_map( 'absint', $user_ids ) ) );
	$window_days = resolve_window_days( $window_days );
	if ( empty( $user_ids ) ) {
		return array();
	}

	// Sort so the cache key is order-independent: same user set hits the same key
	// even if the upstream contributor list re-orders.
	$cache_user_ids = $user_ids;
	sort( $cache_user_ids );
	$cache_key = CACHE_PREFIX . $team_slug . '_w' . $window_days . '_' . md5( implode( ',', $cache_user_ids ) );
	$cached    = wp_cache_get( $cache_key, CACHE_GROUP );
	if ( false !== $cached ) {
		return $cached;
	}

	global $wpdb;

	$placeholders = implode( ',', array_fill( 0, count( $user_ids ), '%d' ) );
	$args         = array_merge( $user_ids, array( $window_days ) );

	$metrics = array();
	foreach ( $user_ids as $uid ) {
		$metrics[ $uid ] = empty_metrics();
	}

	// ------------------------------------------------------------------
	// 1. Trac props (release credits) — high weight.
	// ------------------------------------------------------------------
	$trac = team_to_trac( $team_slug );
	if ( $trac ) {
		// $trac is a value from a hardcoded whitelist (team_to_trac); $placeholders is "%d,%d,...".
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT p.user_id, COUNT(*) AS n, MAX(r.date) AS last_ts
			 FROM trac_{$trac}_props p
			 INNER JOIN trac_{$trac}_revisions r ON r.id = p.revision
			 WHERE p.user_id IN ($placeholders)
			   AND r.date >= DATE_SUB(NOW(), INTERVAL %d DAY)
			 GROUP BY p.user_id",
			$args
		) );
		// phpcs:enable

		foreach ( $rows as $r ) {
			$uid = (int) $r->user_id;
			if ( ! isset( $metrics[ $uid ] ) ) {
				continue;
			}
			$metrics[ $uid ]['high_count'] += (int) $r->n;
			$ts = $r->last_ts ? strtotime( $r->last_ts ) : 0;
			if ( $ts > (int) $metrics[ $uid ]['last_activity'] ) {
				$metrics[ $uid ]['last_activity'] = $ts;
			}
		}
	}

	// ------------------------------------------------------------------
	// 2. GitHub activity — tiered by category. Scoped to the team's repo
	// allowlist so cross-team work doesn't leak into the directory.
	// ------------------------------------------------------------------
	$github_repos = team_to_github_repos( $team_slug );
	$rows         = array();
	if ( ! empty( $github_repos ) ) {
		$repo_placeholders = implode( ',', array_fill( 0, count( $github_repos ), '%s' ) );
		$github_args       = array_merge( $user_ids, array( $window_days ), $github_repos );

		// $placeholders / $repo_placeholders are built from internal counts only
		// (user_id count and the hardcoded repo allowlist size).
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT user_id, category, repo, COUNT(*) AS n, MAX(ts) AS last_ts
			 FROM wporg_github_activity
			 WHERE user_id IN ($placeholders)
			   AND ts >= DATE_SUB(NOW(), INTERVAL %d DAY)
			   AND repo IN ($repo_placeholders)
			 GROUP BY user_id, category, repo",
			$github_args
		) );
		// phpcs:enable
	}

	foreach ( $rows as $r ) {
		$uid = (int) $r->user_id;
		if ( ! isset( $metrics[ $uid ] ) ) {
			continue;
		}
		$n    = (int) $r->n;
		$tier = github_category_to_tier( (string) $r->category );

		$metrics[ $uid ][ $tier . '_count' ] += $n;

		if ( ! empty( $r->repo ) ) {
			if ( ! isset( $metrics[ $uid ]['top_repos'][ $r->repo ] ) ) {
				$metrics[ $uid ]['top_repos'][ $r->repo ] = 0;
			}
			$metrics[ $uid ]['top_repos'][ $r->repo ] += $n;
		}

		// Per spec, the active-X-ago bucket is keyed off non-low recency only.
		// Low-tier signals (opened issues, reopened PRs) don't count toward
		// weighted_volume, so they shouldn't make a card render "active today"
		// while its body says "no verified contributions in the last N days".
		if ( 'low' !== $tier ) {
			$ts = $r->last_ts ? strtotime( $r->last_ts ) : 0;
			if ( $ts > (int) $metrics[ $uid ]['last_activity'] ) {
				$metrics[ $uid ]['last_activity'] = $ts;
			}
		}
	}

	/*
	 * 3. Profile activity — high weight. A digest row is one day's worth, so
	 * its number of actions is its digest_count. Other rows are one action.
	 * Removed activities are marked as spam, so they don't count.
	 */
	$activity_types = team_to_profile_activity_types( $team_slug );
	if ( ! empty( $activity_types ) ) {
		$count_by_day      = in_array( $team_slug, PROFILE_ACTIVITY_COUNTED_BY_DAY, true );
		$type_placeholders = implode( ',', array_fill( 0, count( $activity_types ), '%s' ) );
		$activity_args     = array_merge( $user_ids, $activity_types, array( $window_days ) );

		/*
		 * $placeholders / $type_placeholders are built from internal counts only
		 * (user_id count and the hardcoded activity type allowlist size).
		 */
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.user_id, SUM(COALESCE(m.meta_value, 1)) AS actions, COUNT(*) AS days, MAX(a.date_recorded) AS last_ts
				 FROM bpmain_wporg_activity a
				 LEFT JOIN bpmain_wporg_activity_meta m ON m.activity_id = a.id AND m.meta_key = 'digest_count'
				 WHERE a.user_id IN ($placeholders)
				   AND a.type IN ($type_placeholders)
				   AND a.is_spam = 0
				   AND a.date_recorded >= DATE_SUB(NOW(), INTERVAL %d DAY)
				 GROUP BY a.user_id",
				$activity_args
			)
		);
		// phpcs:enable

		foreach ( $rows as $r ) {
			$uid = (int) $r->user_id;
			if ( ! isset( $metrics[ $uid ] ) ) {
				continue;
			}

			$metrics[ $uid ]['high_count'] += $count_by_day ? (int) $r->days : (int) $r->actions;

			$ts = $r->last_ts ? strtotime( $r->last_ts ) : 0;
			if ( $ts > (int) $metrics[ $uid ]['last_activity'] ) {
				$metrics[ $uid ]['last_activity'] = $ts;
			}
		}
	}

	// ------------------------------------------------------------------
	// Final shape: weighted_volume + sorted top_repos.
	// ------------------------------------------------------------------
	foreach ( $metrics as $uid => &$m ) {
		$m['weighted_volume'] = ( 3 * $m['high_count'] ) + ( 1 * $m['medium_count'] );
		arsort( $m['top_repos'] );
	}
	unset( $m );

	wp_cache_set( $cache_key, $metrics, CACHE_GROUP, HOUR_IN_SECONDS );
	return $metrics;
}

/**
 * Convert a unix timestamp to a coarse "active X ago" bucket and CSS class.
 *
 * Buckets keyed off non-low contribution recency, per spec:
 *   today      — < 24h
 *   N days     — within last 7d
 *   N weeks    — 8d to 30d
 *   N months   — 31d to 180d
 *   over 6 months ago — older / unknown
 *
 * @return array { bucket: string, class: string }
 */
function format_active_bucket( $last_activity_ts ): array {
	if ( ! $last_activity_ts ) {
		return array(
			'bucket' => __( 'active over 6 months ago', 'wporg-5ftf' ),
			'class'  => 'active-stale',
		);
	}

	$days_since = max( 0, (int) floor( ( time() - (int) $last_activity_ts ) / DAY_IN_SECONDS ) );

	if ( $days_since <= 1 ) {
		return array(
			'bucket' => __( 'active today', 'wporg-5ftf' ),
			'class'  => 'active-recent',
		);
	}

	if ( $days_since <= 7 ) {
		// translators: %d: number of days
		$bucket = sprintf( _n( 'active %d day ago', 'active %d days ago', $days_since, 'wporg-5ftf' ), $days_since );
		return array(
			'bucket' => $bucket,
			'class'  => 'active-recent',
		);
	}

	if ( $days_since <= 30 ) {
		$weeks = max( 1, (int) round( $days_since / 7 ) );
		// translators: %d: number of weeks
		$bucket = sprintf( _n( 'active %d week ago', 'active %d weeks ago', $weeks, 'wporg-5ftf' ), $weeks );
		return array(
			'bucket' => $bucket,
			'class'  => 'active-month',
		);
	}

	if ( $days_since <= 180 ) {
		$months = max( 1, (int) round( $days_since / 30 ) );
		// translators: %d: number of months
		$bucket = sprintf( _n( 'active %d month ago', 'active %d months ago', $months, 'wporg-5ftf' ), $months );
		return array(
			'bucket' => $bucket,
			'class'  => 'active-quarter',
		);
	}

	return array(
		'bucket' => __( 'active over 6 months ago', 'wporg-5ftf' ),
		'class'  => 'active-stale',
	);
}
