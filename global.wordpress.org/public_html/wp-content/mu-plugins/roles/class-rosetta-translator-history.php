<?php
/**
 * Translator History page.
 *
 * @package Rosetta
 */

/**
 * Lists every translation one user added in the site's locale, per project.
 */
class Rosetta_Translator_History {

	/**
	 * Slug of the admin page.
	 */
	const PAGE_SLUG = 'translator-history';

	/**
	 * Translation statuses the page counts. 'old' are translations replaced by a newer one.
	 */
	const STATUSES = array( 'waiting', 'changesrequested', 'fuzzy', 'current', 'rejected', 'old' );

	/**
	 * GlotPress locale of the current site.
	 *
	 * @var GP_Locale
	 */
	private $gp_locale;

	/**
	 * The user whose history is shown.
	 *
	 * @var WP_User|false
	 */
	private $user = false;

	/**
	 * Translation sets the user added translations to.
	 *
	 * @var object[]
	 */
	private $history = array();

	/**
	 * All-time suggested and approved counts of the user in the site's locale.
	 *
	 * @var object|null
	 */
	private $all_time = null;

	/**
	 * List table of the user's translation sets.
	 *
	 * @var Rosetta_Translator_History_List_Table|null
	 */
	private $list_table = null;

	/**
	 * Constructor.
	 *
	 * @param GP_Locale $gp_locale GlotPress locale of the current site.
	 */
	public function __construct( $gp_locale ) {
		$this->gp_locale = $gp_locale;
	}

	/**
	 * Registers the page below Translation Editors.
	 */
	public function register_page() {
		$page_hook = add_submenu_page(
			'translation-editors',
			__( 'Translator History', 'rosetta' ),
			__( 'Translator History', 'rosetta' ),
			Rosetta_Roles::MANAGE_TRANSLATION_EDITORS_CAP,
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);

		add_action( 'load-' . $page_hook, array( $this, 'load_page' ) );
	}

	/**
	 * Returns the URL of a user's history.
	 *
	 * @param WP_User $user The user.
	 * @return string URL of the page.
	 */
	public static function get_url( $user ) {
		return add_query_arg( 'user_id', $user->ID, menu_page_url( self::PAGE_SLUG, false ) );
	}

	/**
	 * Handles the lookup form, then loads the history of the requested user.
	 */
	public function load_page() {
		if ( ! empty( $_POST['user'] ) ) {
			check_admin_referer( 'translator-history', '_nonce_translator-history' );

			$user_input = sanitize_text_field( wp_unslash( $_POST['user'] ) );
			$user       = get_user_by( 'login', $user_input );

			if ( ! $user && is_numeric( $user_input ) ) {
				$user = get_user_by( 'id', (int) $user_input );
			}

			if ( ! $user ) {
				$user = get_user_by( 'slug', $user_input );
			}

			if ( $user ) {
				wp_safe_redirect( self::get_url( $user ) );
			} else {
				wp_safe_redirect( add_query_arg( 'error', 'no-user-found', menu_page_url( self::PAGE_SLUG, false ) ) );
			}
			exit;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view.
		$this->user = empty( $_GET['user_id'] ) ? false : get_user_by( 'id', absint( $_GET['user_id'] ) );
		if ( ! $this->user ) {
			return;
		}

		// Paging reuses the sets of the first page for a few minutes, so every page has the same order.
		$cache_key = $this->user->ID . ':' . $this->gp_locale->slug;
		$history   = false;
		if ( ! empty( $_GET['paged'] ) && absint( $_GET['paged'] ) > 1 ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$history = wp_cache_get( $cache_key, 'rosetta-translator-history' );
		}
		if ( false === $history ) {
			$history = $this->get_history( $this->user->ID );
			wp_cache_set( $cache_key, $history, 'rosetta-translator-history', 5 * MINUTE_IN_SECONDS );
		}
		$this->history  = $history;
		$this->all_time = $this->get_all_time( $this->user->ID );

		// Created before the admin header, which reads the screen's columns.
		require_once __DIR__ . '/class-rosetta-translator-history-list-table.php';
		$this->list_table = new Rosetta_Translator_History_List_Table(
			array(
				'items'     => $this->history,
				'user'      => $this->user,
				'gp_locale' => $this->gp_locale,
			)
		);
	}

	/**
	 * Renders the page.
	 */
	public function render_page() {
		$user          = $this->user;
		$list_table    = $this->list_table;
		$all_time      = $this->all_time;
		$gp_locale     = $this->gp_locale;
		$totals        = array_fill_keys( self::STATUSES, 0 );
		$self_approved = 0;
		$role_names    = array();

		if ( $user ) {
			$list_table->prepare_items();

			foreach ( $this->history as $set ) {
				foreach ( self::STATUSES as $status ) {
					$totals[ $status ] += (int) $set->$status;
				}
				$self_approved += (int) $set->self_approved;
			}

			foreach ( $user->roles as $user_role ) {
				if ( isset( wp_roles()->role_names[ $user_role ] ) ) {
					$role_names[] = translate_user_role( wp_roles()->role_names[ $user_role ] );
				}
			}
		}

		require __DIR__ . '/views/translator-history.php';
	}

	/**
	 * Returns the translation sets of the site's locale that a user added translations to,
	 * with a count per status, most waiting first. Like translate.wordpress.org, it only counts active originals.
	 * Replaced translations are counted as 'old'.
	 *
	 * @global wpdb $wpdb WordPress database abstraction object.
	 *
	 * @param int $user_id User ID.
	 * @return object[] Translation sets.
	 */
	private function get_history( $user_id ) {
		global $wpdb;

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					ts.id, ts.slug AS set_slug,
					p.path, p.name, parent.name AS parent_name,
					SUM( t.status = 'waiting' ) AS waiting,
					SUM( t.status = 'changesrequested' ) AS changesrequested,
					SUM( t.status = 'fuzzy' ) AS fuzzy,
					SUM( t.status = 'current' ) AS current,
					SUM( t.status = 'rejected' ) AS rejected,
					SUM( t.status = 'old' ) AS old,
					SUM( t.status = 'current' AND t.user_id_last_modified = t.user_id ) AS self_approved,
					MAX( t.date_added ) AS last_added
				FROM translate_translations AS t
				INNER JOIN translate_translation_sets AS ts ON ts.id = t.translation_set_id
				INNER JOIN translate_originals AS o ON o.id = t.original_id
				INNER JOIN translate_projects AS p ON p.id = ts.project_id
				LEFT JOIN translate_projects AS parent ON parent.id = p.parent_project_id
				WHERE t.user_id = %d
					AND ts.locale = %s
					AND o.status = '+active'
				GROUP BY ts.id, ts.slug, p.id, p.path, p.name, parent.id, parent.name
				ORDER BY waiting DESC, last_added DESC, ts.id",
				$user_id,
				$this->gp_locale->slug
			)
		);
	}

	/**
	 * Returns the user's all-time suggested and approved counts in the site's locale, kept by wporg-gp-custom-stats.
	 * Unlike the history, these include translations that were later replaced and strings that were removed.
	 *
	 * @global wpdb $wpdb WordPress database abstraction object.
	 *
	 * @param int $user_id User ID.
	 * @return object|null Counts and the first date (null for rows without a valid date), or null when nothing was counted.
	 */
	private function get_all_time( $user_id ) {
		global $wpdb;

		$all_time = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT SUM( suggested ) AS suggested, SUM( accepted ) AS accepted, MIN( IF( date_added > '1000-01-01', date_added, NULL ) ) AS since
				FROM translate_user_translations_count
				WHERE user_id = %d AND locale = %s",
				$user_id,
				$this->gp_locale->slug
			)
		);

		return ( $all_time && null !== $all_time->suggested ) ? $all_time : null;
	}
}
