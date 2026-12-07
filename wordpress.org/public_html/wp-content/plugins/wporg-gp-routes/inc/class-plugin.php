<?php

namespace WordPressdotorg\GlotPress\Routes;

use GP;
use GP_Locales;
use WP_CLI;

class Plugin {

	public const CACHE_GROUP = 'wporg-translate';

	/**
	 * @var Plugin The singleton instance.
	 */
	private static $instance;

	/**
	 * Returns always the same instance of this plugin.
	 *
	 * @return Plugin
	 */
	public static function get_instance() {
		if ( ! ( self::$instance instanceof Plugin ) ) {
			self::$instance = new Plugin();
		}
		return self::$instance;
	}

	/**
	 * Instantiates a new Plugin object.
	 */
	private function __construct() {
		add_action( 'plugins_loaded', [ $this, 'plugins_loaded' ] );
	}

	/**
	 * Initializes the plugin.
	 */
	public function plugins_loaded() {
		if ( defined( 'WPORGPATH' ) && file_exists( WPORGPATH . 'wp-content/plugins/plugin-directory/class-template.php' ) ) {
			include_once WPORGPATH . 'wp-content/plugins/plugin-directory/class-template.php';
		}

		add_action( 'template_redirect', [ $this, 'register_routes' ], 5 );
		add_filter( 'gp_locale_glossary_path_prefix', [ $this, 'set_locale_glossary_path_prefix' ] );

		add_action( 'init', [ $this, 'respect_robots_txt' ], 9 );
	}

	/**
	 * The GlotPress match-all route is prepended early before a lot of rules, including the robots.txt rules.
	 *
	 * gp_rewrite_rules() is called from gp_init() on init at priority 10, we need to insert before that.
	 */
	function respect_robots_txt() {
		// ?robots=1 is here to trigger `is_robots()`, which prevents canonical.
		// ?gp_route=robots.txt is here, as GlotPress ultimately is the router for the request.
		add_rewrite_rule( '^robots\.txt$', 'index.php?robots=1&gp_route=robots.txt', 'top' );
	}

	/**
	 * Changes the path prefix for a locale glossary to '/locale'.
	 *
	 * @return string '/locale'
	 */
	public function set_locale_glossary_path_prefix() {
		return '/locale';
	}

	/**
	 * Builds the locale regex patterns for removing Core routes and registering custom routes.
	 *
	 * @return array{core: string, safe: string} Regex patterns for Core route keys and safe custom routes.
	 */
	private function get_locale_patterns() {
		$slugs = array_map(
			static function ( $locale ) {
				return (string) $locale->slug;
			},
			GP_Locales::locales()
		);

		$core_pattern = '(' . implode( '|', $slugs ) . ')';

		$safe_slugs = array_values( preg_grep( '/^[a-z0-9_-]+$/i', $slugs ) );

		usort(
			$safe_slugs,
			static function ( $a, $b ) {
				return strlen( $b ) <=> strlen( $a );
			}
		);

		$safe_pattern = empty( $safe_slugs ) ? '(?!)' : '(' . implode( '|', $safe_slugs ) . ')';

		return [
			'core' => $core_pattern,
			'safe' => $safe_pattern,
		];
	}

	/**
	 * Registers custom routes and removes default routes.
	 *
	 * Removes:
	 *  - API: /languages
	 *  - API: /languages/$locale
	 *  - /languages/$locale
	 *  - /languages/$locale
	 *  - /languages/$locale/$path
	 *  - (/languages)/$locale/$dir/glossary
	 *  - (/languages)/$locale/$dir/glossary/-new
	 *  - (/languages)/$locale/$dir/glossary/-delete
	 *  - (/languages)/$locale/$dir/glossary/-export
	 *  - (/languages)/$locale/$dir/glossary/-import
	 *  - /profile/$path
	 *  - /projects/wp-plugins/?
	 *  - /projects/wp-themes/?
	 *
	 * Adds:
	 *  - /
	 *  - /robots.txt
	 *  - /locale/$locale
	 *  - /locale/$locale/$path
	 *  - /locale/$locale/$path/$path
	 *  - /locale/$locale/$path/$path/$path
	 *  - (/locale)/$locale/$dir/glossary
	 *  - (/locale)/$locale/$dir/glossary/-new
	 *  - (/locale)/$locale/$dir/glossary/-delete
	 *  - (/locale)/$locale/$dir/glossary/-export
	 *  - (/locale)/$locale/$dir/glossary/-import
	 *  - /locale/$locale/$dir/stats(?:/(plugins|themes))?s
	 *  - /stats/?
	 *  - /projects/wp-plugins/$project
	 *  - /projects/wp-plugins/$project/contributors
	 *  - /projects/wp-plugins/$project/language-packs
	 *  - /projects/wp-themes/$project
	 *  - /projects/wp-themes/$project/contributors
	 *  - /projects/wp-themes/$project/language-packs
	 */
	public function register_routes() {
		$request_uri = GP::$router->request_uri();
		$path        = '(.+?)';
		$dir         = '([^_/][^/]*)';
		$project     = '([^/]+)';
		$sets        = '(default|formal|informal|ao90|valencia|latin)';

		$locale_patterns = $this->get_locale_patterns();
		$core_locale     = $locale_patterns['core'];
		$locale          = $locale_patterns['safe'];

		if ( gp_startswith( $request_uri, '/' . GP::$router->api_prefix . '/' ) ) { // API requests.
			// Delete default routes.
			GP::$router->remove( '/languages' );
			GP::$router->remove( "/languages/$core_locale" );
			GP::$router->remove( '/profile' );
		} else {
			// Delete default routes.
			GP::$router->remove( "/languages/$core_locale" );
			GP::$router->remove( "/languages/$core_locale/$path" );
			GP::$router->remove( "(/languages)/$core_locale/$dir/glossary" );
			GP::$router->remove( "(/languages)/$core_locale/$dir/glossary", 'post' );
			GP::$router->remove( "(/languages)/$core_locale/$dir/glossary/-new", 'post' );
			GP::$router->remove( "(/languages)/$core_locale/$dir/glossary/-delete", 'post' );
			GP::$router->remove( "(/languages)/$core_locale/$dir/glossary/-export" );
			GP::$router->remove( "(/languages)/$core_locale/$dir/glossary/-import" );
			GP::$router->remove( "(/languages)/$core_locale/$dir/glossary/-import", 'post' );

			GP::$router->remove( '/profile' );
			GP::$router->remove( "/profile/$path" );

			// Redirect routes.
			GP::$router->prepend( '/languages', [ __NAMESPACE__ . '\Routes\Redirector', 'redirect_languages' ] );
			GP::$router->prepend( "/languages/$path", [ __NAMESPACE__ . '\Routes\Redirector', 'redirect_languages' ] );
			GP::$router->prepend( '/projects/wp-plugins/?', [ __NAMESPACE__ . '\Routes\Redirector', 'redirect_index' ] );
			GP::$router->prepend( '/projects/wp-themes/?', [ __NAMESPACE__ . '\Routes\Redirector', 'redirect_index' ] );
			GP::$router->prepend( "/projects/wp/$path/$locale/$dir/glossary", [ __NAMESPACE__ . '\Routes\Redirector', 'redirect_old_glossary' ] );

			// Register custom routes.
			GP::$router->prepend( '/', [ __NAMESPACE__ . '\Routes\Index', 'get_locales' ] );
			GP::$router->prepend( "/locale/$locale", [ __NAMESPACE__ . '\Routes\Locale', 'get_locale_projects' ] );
			GP::$router->prepend( "/locale/$locale/$sets", [ __NAMESPACE__ . '\Routes\Locale', 'get_locale_projects' ] );
			GP::$router->prepend( "/locale/$locale/$sets/$path", [ __NAMESPACE__ . '\Routes\Locale', 'get_locale_projects' ] );
			GP::$router->prepend( "/locale/$locale/$sets/$path/$path", [ __NAMESPACE__ . '\Routes\Locale', 'get_locale_project' ] );
			GP::$router->prepend( "(/locale)/$locale/$sets/glossary", [ 'GP_Route_Glossary_Entry', 'glossary_entries_get' ] );
			GP::$router->prepend( "(/locale)/$locale/$sets/glossary", [ 'GP_Route_Glossary_Entry', 'glossary_entries_post' ], 'post' );
			GP::$router->prepend( "(/locale)/$locale/$sets/glossary/-new", [ 'GP_Route_Glossary_Entry', 'glossary_entry_add_post' ], 'post' );
			GP::$router->prepend( "(/locale)/$locale/$sets/glossary/-delete", [ 'GP_Route_Glossary_Entry', 'glossary_entry_delete_post' ], 'post' );
			GP::$router->prepend( "(/locale)/$locale/$sets/glossary/-export", [ 'GP_Route_Glossary_Entry', 'export_glossary_entries_get' ] );
			GP::$router->prepend( "(/locale)/$locale/$sets/glossary/-import", [ 'GP_Route_Glossary_Entry', 'import_glossary_entries_get' ] );
			GP::$router->prepend( "(/locale)/$locale/$sets/glossary/-import", [ 'GP_Route_Glossary_Entry', 'import_glossary_entries_post' ], 'post' );
			GP::$router->prepend( "/locale/$locale/$sets/stats(?:/(plugins|themes))?", [ __NAMESPACE__ . '\Routes\Stats', 'get_stats_plugin_theme_overview' ] );
			GP::$router->prepend( '/stats', [ __NAMESPACE__ . '\Routes\Stats', 'get_stats_overview' ] );
			GP::$router->prepend( '/consistency', [ __NAMESPACE__ . '\Routes\Consistency', 'get_search_form' ] );

			// Project routes.
			GP::$router->prepend( "/projects/wp-plugins/$project/?", [ __NAMESPACE__ . '\Routes\WP_Plugins', 'get_plugin_projects' ] );
			GP::$router->prepend( "/projects/wp-plugins/$project/contributors/?", [ __NAMESPACE__ . '\Routes\WP_Plugins', 'get_plugin_contributors' ] );
			GP::$router->prepend( "/projects/wp-plugins/$project/language-packs/?", [ __NAMESPACE__ . '\Routes\WP_Plugins', 'get_plugin_language_packs' ] );
			GP::$router->prepend( "/projects/wp-themes/$project/?", [ __NAMESPACE__ . '\Routes\WP_Themes', 'get_theme_projects' ] );
			GP::$router->prepend( "/projects/wp-themes/$project/contributors/?", [ __NAMESPACE__ . '\Routes\WP_Themes', 'get_theme_contributors' ] );
			GP::$router->prepend( "/projects/wp-themes/$project/language-packs/?", [ __NAMESPACE__ . '\Routes\WP_Themes', 'get_theme_language_packs' ] );

			// Add Robots.txt support.
			GP::$router->prepend( '/robots\.txt', 'do_robots' );

			if ( defined( 'TRANSLATE_MAINTENANCE_ACTIVE' ) && TRANSLATE_MAINTENANCE_ACTIVE ) {
				GP::$router->prepend( '.*', array( __NAMESPACE__ . '\Routes\Maintenance', 'show_maintenance_message' ) );
			}
		}
	}

	/**
	 * Calculates the translation status of the WordPress project per locale.
	 */
	public static function get_translation_status() {
		global $wpdb;

		if ( ! isset( $wpdb->project_translation_status ) ) {
			return;
		}

		$cached = wp_cache_get( 'translation-status', self::CACHE_GROUP );
		if ( false !== $cached ) {
			return $cached;
		}

		$translation_status = $wpdb->get_results( $wpdb->prepare(
			"SELECT `locale`, `all` AS `all_count`, `waiting` AS `waiting_count`, `current` AS `current_count`, `fuzzy` AS `fuzzy_count`
			FROM {$wpdb->project_translation_status}
			WHERE `project_id` = %d AND `locale_slug` = %s",
			2, // 2 = wp/dev
			'default'
		), OBJECT_K );

		wp_cache_set( 'translation-status', $translation_status, 'wporg-translate', 15 * MINUTE_IN_SECONDS );

		return $translation_status;
	}

	/**
	 * Updates contributors count per locale.
	 */
	public static function get_contributors_count() {
		global $wpdb;

		$cached = wp_cache_get( 'contributors-count', self::CACHE_GROUP );
		if ( false !== $cached ) {
			return $cached;
		}

		if ( ! isset( $wpdb->user_translations_count ) ) {
			return [];
		}

		$locales   = self::get_existing_locales();
		$db_counts = $wpdb->get_results(
			"SELECT `locale`, COUNT( DISTINCT user_id ) as `count` FROM {$wpdb->user_translations_count} WHERE `accepted` > 0 GROUP BY `locale`",
			OBJECT_K
		);

		$counts = array();
		foreach ( $locales as $locale ) {
			if ( isset( $db_counts[ $locale ] ) ) {
				$counts[ $locale ] = (int) $db_counts[ $locale ]->count;
			} else {
				$counts[ $locale ] = 0;
			}
		}

		wp_cache_set( 'contributors-count', $counts, self::CACHE_GROUP, 15 * MINUTE_IN_SECONDS );

		return $counts;
	}

	/**
	 * Retrieves existing locales of the main wp/dev project.
	 *
	 * Much faster alternative to `GP::$translation_set->existing_locales();` since it avoids
	 * the expensive DISTINCT.
	 *
	 * @return array List of GlotPress locales.
	 */
	public static function get_existing_locales() {
		global $wpdb;

		$cached = wp_cache_get( 'existing-locales', self::CACHE_GROUP );
		if ( false !== $cached ) {
			return $cached;
		}

		$existing_locales = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT locale FROM {$wpdb->gp_translation_sets} WHERE `project_id` = %d and slug = %s",
				2, // 2 = wp/dev
				'default'
			)
		);

		wp_cache_set( 'existing-locales', $existing_locales, self::CACHE_GROUP, HOUR_IN_SECONDS );

		return $existing_locales;
	}
}
