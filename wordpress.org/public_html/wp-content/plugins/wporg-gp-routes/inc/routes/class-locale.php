<?php

namespace WordPressdotorg\GlotPress\Routes\Routes;

use GP;
use GP_Locales;
use GP_Project;
use GP_Route;
use stdClass;
use WordPressdotorg\GlotPress\Rosetta_Roles\Plugin as Rosetta_Roles;
use WordPressdotorg\GlotPress\Routes\Plugin;

/**
 * Locale Route Class.
 *
 * Provides the route for translate.wordpress.org/locale/$locale.
 */
class Locale extends GP_Route {

	private $cache_group = 'wporg-translate';

	/**
	 * Adapter for the rosetta roles plugin.
	 *
	 * @var null|Rosetta_Roles
	 */
	private $roles_adapter = null;

	/**
	 * In-memory cache for projects by ID per instance.
	 *
	 * @var array
	 */
	private $projects_cache = [];

	/**
	 * In-memory cache for active sub projects per instance.
	 *
	 * @var array
	 */
	private $sub_projects_cache = [];

	/**
	 * In-memory cache for single-project statuses per instance.
	 *
	 * @var array
	 */
	private $project_status_cache = [];

	/**
	 * In-memory cache for user favorites per instance.
	 *
	 * @var array
	 */
	private $user_favorites_cache = [];

	public function __construct() {
		parent::__construct();

		if ( method_exists( Rosetta_Roles::class, 'get_instance' ) ) {
			$this->roles_adapter = Rosetta_Roles::get_instance();
		}
	}

	/**
	 * Prints projects/translation sets of a top level project.
	 *
	 * @param string      $locale_slug  Slug of the locale.
	 * @param string      $set_slug     Slug of the translation set.
	 * @param bool|string $project_path Path of a project.
	 */
	public function get_locale_projects( $locale_slug, $set_slug = 'default', $project_path = false ) {
		$per_page = 24;
		$page = (int) gp_get( 'page', 1 );
		$search = gp_get( 's', '' );
		$filter = gp_get( 'filter', false );
		$without_editors = (bool) gp_get( 'without-editors', false );

		if ( $search && ! is_string( $search ) ) {
			$search = '';
		}
		if ( $filter && ! is_string( $filter ) ) {
			$filter = false;
		}

		$locale = GP_Locales::by_slug( $locale_slug );
		if ( ! $locale ) {
			return $this->die_with_404();
		}

		$variants = $this->get_locale_variants( $locale_slug );
		if ( ! in_array( $set_slug, $variants, true ) ) {
			return $this->die_with_404();
		}

		// Grab the top level projects to show in the menu first, so as to be able to handle the default Waiting / WP tab selection
		$top_level_projects = $this->get_active_top_level_projects();

		// Default to the Waiting or WordPress tabs
		$default_project_tab = 'waiting';
		$user_id = get_current_user_id();
		if (
			! is_user_logged_in() ||
			! $this->roles_adapter || // Rosetta Roles plugin is not enabled
			! (
				$this->roles_adapter->is_global_administrator( $user_id ) || // Not a global admin
				$this->roles_adapter->is_approver_for_locale( $user_id, $locale_slug ) // Doesn't have project-level access either
			)
			// Add check to see if there are any waiting translations for this locale?
		) {
			$default_project_tab = 'wp';
		}

		// Filter out the Waiting Tab if the current user cannot validate strings
		if ( 'waiting' !== $default_project_tab ) {
			foreach ( $top_level_projects as $i => $tl_project ) {
				if ( 'waiting' === $tl_project->slug ) {
					unset( $top_level_projects[ $i ] );
					break;
				}
			}
		}

		$project_path = $project_path ?: $default_project_tab;

		// Load and cache project; render 404 if not found.
		$project = $this->get_project_by_path( $project_path );
		if ( ! $project ) {
			return;
		}

		$paged_sub_projects = $this->get_paged_active_sub_projects(
			$project,
			array(
				'page' => $page,
				'per_page' => $per_page,
				'search' => $search,
				'filter' => $filter,
				'without_editors' => $without_editors,
				'set_slug' => $set_slug,
				'locale' => $locale_slug,
			)
		);

		/**
		 * Filters the sub-projects listed on a locale's project tab.
		 *
		 * @param array $data {
		 *     @type GP_Project   $project      The project whose sub-projects are listed.
		 *     @type GP_Project[] $sub_projects Sub-projects on the current page, keyed by project ID.
		 *     @type array        $pages {
		 *         @type int $pages    Total number of pages.
		 *         @type int $page     Current page.
		 *         @type int $per_page Sub-projects per page.
		 *         @type int $results  Total number of sub-projects.
		 *     }
		 *     @type string       $locale       Slug of the locale.
		 *     @type string       $set_slug     Slug of the translation set.
		 *     @type string|bool  $filter       The filter to apply, or false.
		 *     @type string       $search       The search string.
		 * }
		 */
		$data = apply_filters(
			'gp_subprojects',
			array(
				'project'      => $project,
				'sub_projects' => $paged_sub_projects['projects'],
				'pages'        => $paged_sub_projects['pages'],
				'locale'       => $locale_slug,
				'set_slug'     => $set_slug,
				'filter'       => $paged_sub_projects['filter'],
				'search'       => $search,
			)
		);

		$sub_projects = $data['sub_projects'];
		$pages        = $data['pages'];
		$filter       = $paged_sub_projects['filter'];
		unset( $paged_sub_projects );

		if ( $page > 1 && empty( $sub_projects ) ) {
			return $this->die_with_404();
		}

		$project_status = array();
		foreach ( $sub_projects as $sub_project ) {
			$project_status[ $sub_project->id ] = $this->get_project_status( $sub_project, $locale_slug, $set_slug );
		}
		$project_icons = $this->get_project_icons( $project, $sub_projects );

		$contributors_count = Plugin::get_contributors_count();

		$can_create_locale_glossary = GP::$permission->current_user_can( 'admin' );

		[
			'translation_set' => $locale_glossary_translation_set,
			'glossary'        => $locale_glossary,
		] = $this->get_locale_glossary_details( $locale_slug, $set_slug );

		$this->tmpl( 'locale-projects', get_defined_vars() );
	}

	/**
	 * Prints projects/translation sets of a sub project.
	 *
	 * @param string $locale_slug      Slug of the locale.
	 * @param string $set_slug         Slug of the translation set.
	 * @param string $project_path     Path of a project.
	 * @param string $sub_project_path Path of a sub project.
	 */
	public function get_locale_project( $locale_slug, $set_slug, $project_path, $sub_project_path ) {
		$locale = GP_Locales::by_slug( $locale_slug );
		if ( ! $locale ) {
			return $this->die_with_404();
		}

		$variants = $this->get_locale_variants( $locale_slug );
		if ( ! in_array( $set_slug, $variants, true ) ) {
			return $this->die_with_404();
		}

		// Load and cache project; render 404 if not found.
		$project = $this->get_project_by_path( $project_path );
		if ( ! $project ) {
			return;
		}

		// Load and cache sub-project; render 404 if not found.
		$sub_project = $this->get_project_by_path( $project_path . '/' . $sub_project_path );
		if ( ! $sub_project ) {
			return;
		}

		$project_status = $this->get_project_status( $sub_project, $locale_slug, $set_slug );
		$sub_project_status = $this->get_project_status( $sub_project, $locale_slug, $set_slug, false );

		$project_icon = $this->get_project_icon( $project, $sub_project, 64 );

		$contributors_count = Plugin::get_contributors_count();

		$sub_project_statuses = array();
		$sub_project_slugs    = array();
		$sub_projects         = $this->get_active_sub_projects( $sub_project, true );
		if ( $sub_projects ) {
			foreach ( $sub_projects as $key => $_sub_project ) {
				$sub_project_statuses[ $_sub_project->id ] = $this->get_project_status(
					$_sub_project,
					$locale_slug,
					$set_slug,
					false
				);

				if ( (int) $_sub_project->parent_project_id === (int) $sub_project->id ) {
					$sub_project_slugs[ $_sub_project->slug ] = $_sub_project->id;
				}
			}
		}

		$locale_contributors = $this->get_locale_contributors( $sub_project, $locale_slug, $set_slug );

		$can_create_locale_glossary = GP::$permission->current_user_can( 'admin' );

		[
			'translation_set' => $locale_glossary_translation_set,
			'glossary'        => $locale_glossary,
		] = $this->get_locale_glossary_details( $locale_slug, $set_slug );

		$this->tmpl( 'locale-project', get_defined_vars() );
	}

	/**
	 * Generates HTML markup for a Dashicon inside a wrapper.
	 *
	 * @param string $dashicon      The Dashicon name (without the 'dashicons-' prefix).
	 * @param string $wrapper_class Optional. CSS class for the wrapper div. Default 'default-icon'.
	 * @return string HTML markup of the icon.
	 */
	private function render_dashicon( string $dashicon, string $wrapper_class = 'default-icon' ): string {
		return sprintf(
			'<div class="%s"><span class="dashicons dashicons-%s"></span></div>',
			esc_attr( $wrapper_class ),
			esc_attr( $dashicon )
		);
	}

	/**
	 * Returns markup for project icons, batching plugin directory lookups into one switch_to_blog().
	 *
	 * @param object   $project      A GlotPress project.
	 * @param object[] $sub_projects List of sub-projects.
	 * @param int      $size         Size of icon.
	 * @return array HTML markup of icons, keyed by sub-project ID.
	 */
	private function get_project_icons( $project, array $sub_projects, int $size = 128 ): array {
		$icons                 = [];
		$plugin_post_ids       = [];
		$can_load_plugin_icons = class_exists( 'WordPressdotorg\Plugin_Directory\Template' );
		$meta_dashicons        = [
			'forums'            => 'format-chat',
			'rosetta'           => 'admin-site',
			'plugins'           => 'admin-plugins',
			'plugins-v3'        => 'admin-plugins',
			'themes'            => 'admin-appearance',
			'wordcamp'          => 'tickets',
			'pattern-directory' => 'art',
		];

		foreach ( $sub_projects as $sub_project ) {
			$icon_project     = $project;
			$icon_sub_project = $sub_project;

			// The Waiting tab will have $sub_project's which are not sub-projects of $project
			if ( $icon_sub_project->parent_project_id && (int) $icon_sub_project->parent_project_id !== (int) $icon_project->id ) {
				$parent = $this->get_project_by_id( (int) $icon_sub_project->parent_project_id );
				if ( $parent ) {
					$icon_project = $parent;

					// In the case of Plugins, we may need to go up another level yet.
					if ( ! empty( $parent->parent_project_id ) ) {
						$grand_parent = $this->get_project_by_id( (int) $parent->parent_project_id );
						if ( $grand_parent ) {
							$icon_sub_project = $parent;
							$icon_project     = $grand_parent;
						}
					}
				}
			}

			switch ( $icon_project->slug ) {
				case 'wp':
					$icons[ $sub_project->id ] = $this->render_dashicon( 'wordpress-alt', 'wordpress-icon' );
					break;

				case 'meta':
					if ( isset( $meta_dashicons[ $icon_sub_project->slug ] ) ) {
						$icons[ $sub_project->id ] = $this->render_dashicon( $meta_dashicons[ $icon_sub_project->slug ] );
					} elseif ( in_array( $icon_sub_project->slug, [ 'browsehappy', 'openverse' ], true ) ) {
						$image_url                 = plugins_url(
							sprintf( 'templates/images/%s.png', $icon_sub_project->slug ),
							'wporg-gp-customizations/wporg-gp-customizations.php'
						);
						$icons[ $sub_project->id ] = sprintf(
							'<div class="icon"><img src="%s" width="%d" height="%d" decoding="async"></div>',
							esc_url( $image_url ),
							$size,
							$size
						);
					} else {
						$icons[ $sub_project->id ] = $this->render_dashicon( 'networking' );
					}
					break;

				case 'wp-themes':
					$screenshot = gp_get_meta( 'wp-themes', $icon_sub_project->id, 'screenshot' );
					if ( $screenshot ) {
						$icons[ $sub_project->id ] = sprintf(
							'<div class="theme icon"><img src="%s" width="%d" height="%d" decoding="async"></div>',
							esc_url( 'https://i0.wp.com/' . $screenshot . '?w=' . ( $size * 2 ) . '&strip=all' ),
							$size,
							$size
						);
					} else {
						$icons[ $sub_project->id ] = $this->render_dashicon( 'admin-appearance' );
					}
					break;

				case 'wp-plugins':
					$icons[ $sub_project->id ] = $this->render_dashicon( 'admin-plugins' );

					if ( $can_load_plugin_icons ) {
						$directory_post_id = (int) gp_get_meta( 'wp-plugins', $icon_sub_project->id, 'directory-post-id' );
						if ( $directory_post_id ) {
							$plugin_post_ids[ $sub_project->id ] = $directory_post_id;
						}
					}
					break;

				case 'apps':
					$icons[ $sub_project->id ] = $this->render_dashicon( 'smartphone' );
					break;

				case 'patterns':
					$icons[ $sub_project->id ] = $this->render_dashicon( 'art' );
					break;

				default:
					$icons[ $sub_project->id ] = $this->render_dashicon( 'translation' );
					break;
			}
		}

		if ( $plugin_post_ids ) {
			$unique_post_ids = array_values( array_unique( $plugin_post_ids ) );
			$plugin_icons    = [];

			switch_to_blog( WPORG_PLUGIN_DIRECTORY_BLOGID );

			if ( count( $unique_post_ids ) > 1 ) {
				wp_cache_get_multiple( $unique_post_ids, 'posts' );
				update_postmeta_cache( $unique_post_ids );
			}

			foreach ( $unique_post_ids as $post_id ) {
				$plugin_icons[ $post_id ] = \WordPressdotorg\Plugin_Directory\Template::get_plugin_icon( $post_id, 'html' );
			}

			restore_current_blog();

			foreach ( $plugin_post_ids as $sub_project_id => $post_id ) {
				if ( ! empty( $plugin_icons[ $post_id ] ) ) {
					$icons[ $sub_project_id ] = $plugin_icons[ $post_id ];
				}
			}
		}

		return $icons;
	}

	/**
	 * Returns markup for a single project icon.
	 *
	 * @param object $project     A GlotPress project.
	 * @param object $sub_project A sub project of a GlotPress project.
	 * @param int    $size        Size of icon.
	 * @return string HTML markup of an icon.
	 */
	private function get_project_icon( $project, $sub_project, $size = 128 ) {
		return $this->get_project_icons( $project, [ $sub_project ], (int) $size )[ $sub_project->id ]
			?? $this->render_dashicon( 'translation' );
	}

	/**
	 * Retrieves all slugs of translation sets for a locale.
	 *
	 * For performance reasons, this checks the wp/dev project which is the canonical
	 * source for all available and active locales.
	 *
	 * @param string $locale Slug of a GlotPress locale.
	 * @return array List of translation set slugs.
	 */
	private function get_locale_variants( string $locale ): array {
		global $wpdb;

		return $wpdb->get_col( $wpdb->prepare(
			"SELECT slug FROM {$wpdb->gp_translation_sets} WHERE locale = %s AND project_id = %d",
			$locale,
			2 // wp/dev
		) );
	}

	/**
	 * Retrieves the locale glossary and its translation set for a given locale and set.
	 *
	 * @param string $locale_slug Slug of the locale.
	 * @param string $set_slug    Slug of the translation set.
	 * @return array {
	 *     @type GP_Translation_Set|false $translation_set The root translation set, if found.
	 *     @type GP_Glossary|false        $glossary        The glossary instance, if found.
	 * }
	 */
	private function get_locale_glossary_details( string $locale_slug, string $set_slug ): array {
		$translation_set = GP::$translation_set->by_project_id_slug_and_locale( 0, $set_slug, $locale_slug );
		$glossary        = false;

		if ( $translation_set ) {
			$glossary = GP::$glossary->by_set_id( $translation_set->id );
		}

		return [
			'translation_set' => $translation_set,
			'glossary'        => $glossary,
		];
	}

	/**
	 * Retrieves translation editors of a project.
	 *
	 * Also includes cross-locale editors and editors of parent projects.
	 *
	 * @param GP_Project $project     A GlotPress project.
	 * @param string     $locale_slug Slug of the locale.
	 * @return array List of user IDs.
	 */
	private function get_translation_editors( GP_Project $project, string $locale_slug ): array {
		global $wpdb;

		$editors = [
			'project'   => [],
			'inherited' => [],
		];

		$project_id        = (int) $project->id;
		$project_ids       = [ $project_id ];
		$parent_project_id = (int) $project->parent_project_id;

		// Collect parent project IDs.
		while ( $parent_project_id && ! in_array( $parent_project_id, $project_ids, true ) ) {
			$parent_project = $this->get_project_by_id( $parent_project_id );

			if ( ! $parent_project ) {
				break;
			}

			$project_ids[]     = $parent_project_id;
			$parent_project_id = (int) $parent_project->parent_project_id;
		}

		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					`project_id`,
					`user_id`
				FROM {$wpdb->wporg_translation_editors}
				WHERE
					( `project_id` IN ( " . implode( ', ', array_fill( 0, count( $project_ids ), '%d' ) ) . " ) AND `locale` IN ( %s, 'all-locales' ) )
					OR ( `project_id` = 0 AND `locale` = %s )",
				array_merge( $project_ids, [ $locale_slug, $locale_slug ] )
			)
		);

		foreach ( (array) $results as $row ) {
			if ( (int) $row->project_id === $project_id ) {
				$editors['project'][] = $row->user_id;
			} else {
				$editors['inherited'][] = $row->user_id;
			}
		}

		return $editors;
	}

	/**
	 * Retrieves contributors of a project.
	 *
	 * @param GP_Project $project     A GlotPress project.
	 * @param string     $locale_slug Slug of the locale.
	 * @param string     $set_slug    Slug of the translation set.
	 * @return array Contributors.
	 */
	private function get_locale_contributors( GP_Project $project, string $locale_slug, string $set_slug ): array {
		global $wpdb;

		$locale_contributors = [
			'editors'           => [
				'project'   => [],
				'inherited' => [],
			],
			'contributors'      => [],
			'contributors_past' => [],
		];

		// Get the translation editors of the project.
		$editors = $this->get_translation_editors( $project, $locale_slug );

		// Deduplicate editor IDs before processing to avoid redundant iterations.
		$editors['project']   = array_unique( array_map( 'intval', $editors['project'] ) );
		$editors['inherited'] = array_unique( array_map( 'intval', $editors['inherited'] ) );

		// Collect project IDs: parent project, active sub-projects, and sub-sub-projects (e.g. wp/dev/admin/network).
		$sub_projects = $this->get_active_sub_projects( $project, true );
		$projects     = [ (int) $project->id => $project ];

		foreach ( $sub_projects as $sub_project ) {
			$projects[ (int) $sub_project->id ] = $sub_project;
		}

		// Batch-fetch all matching translation set IDs in a single query.
		$project_ids = array_values( array_filter( array_map( 'intval', array_keys( $projects ) ) ) );

		$translation_set_ids = [];
		if ( ! empty( $project_ids ) ) {
			$translation_set_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT id
					FROM {$wpdb->gp_translation_sets}
					WHERE
						project_id IN ( " . implode( ', ', array_fill( 0, count( $project_ids ), '%d' ) ) . ' )
						AND slug = %s
						AND locale = %s',
					array_merge( $project_ids, [ $set_slug, $locale_slug ] )
				)
			);
		}

		// Batch-fetch contributors across all translation sets.
		$contributors = [];
		if ( ! empty( $translation_set_ids ) ) {
			$contributors = $this->get_locale_contributors_by_translation_set( $translation_set_ids );
		}

		// Collect and deduplicate all user IDs to prime user caches in a single request.
		$user_ids = array_merge(
			$editors['project'],
			$editors['inherited'],
			wp_list_pluck( $contributors, 'user_id' )
		);
		$user_ids = array_unique( array_filter( array_map( 'intval', $user_ids ) ) );

		if ( ! empty( $user_ids ) ) {
			// Check which users are already in the object cache using the public Cache API.
			$uncached_user_ids = array_keys(
				array_filter(
					wp_cache_get_multiple( $user_ids, 'users' ),
					static fn( $user ) => empty( $user )
				)
			);

			// Batch-load missing users from wp_users without touching usermeta.
			if ( ! empty( $uncached_user_ids ) ) {
				$users = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT * FROM {$wpdb->users} WHERE ID IN ( " . implode( ', ', array_fill( 0, count( $uncached_user_ids ), '%d' ) ) . ' )',
						...$uncached_user_ids
					)
				);
				foreach ( (array) $users as $user ) {
					update_user_caches( $user );
				}
			}
		}
		unset( $user_ids, $uncached_user_ids, $users );

		// Sorts special characters as well.
		$collator   = class_exists( 'Collator' ) ? Collator::create( $locale_slug ) : null;
		$editor_ids = [];

		// WP_User::get_data_by() rather than get_user_by(), which would also load wp_usermeta.
		foreach ( [ 'project', 'inherited' ] as $editor_source ) {
			foreach ( $editors[ $editor_source ] as $editor_id ) {
				$user = \WP_User::get_data_by( 'id', $editor_id );
				if ( ! $user ) {
					continue;
				}

				$locale_contributors['editors'][ $editor_source ][ $editor_id ] = (object) array(
					'nicename'     => $user->user_nicename,
					'display_name' => $user->display_name ?: $user->user_nicename,
					'email'        => $user->user_email,
				);

				// Store editor IDs.
				$editor_ids[ (int) $editor_id ] = true;
			}

			uasort(
				$locale_contributors['editors'][ $editor_source ],
				static fn( $a, $b ) => strcasecmp( $a->display_name, $b->display_name )
			);
		}

		unset( $editors );

		// Aggregate contributors and detailed counts.
		foreach ( $contributors as $contributor ) {
			$user_id    = (int) $contributor->user_id;
			$project_id = (int) $contributor->project_id;

			if ( ! isset( $projects[ $project_id ] ) ) {
				$projects[ $project_id ] = $this->get_project_by_id( $project_id );
			}

			$detail = (object) [
				'total_count'   => (int) $contributor->total_count,
				'current_count' => (int) $contributor->current_count,
				'waiting_count' => (int) $contributor->waiting_count,
				'fuzzy_count'   => (int) $contributor->fuzzy_count,
				'project'       => $projects[ $project_id ],
			];

			if ( ! isset( $locale_contributors['contributors'][ $user_id ] ) ) {
				$user = \WP_User::get_data_by( 'id', $user_id );
				if ( ! $user ) {
					continue;
				}

				$locale_contributors['contributors'][ $user_id ] = (object) array(
					'login'         => $user->user_login,
					'nicename'      => $user->user_nicename,
					'display_name'  => $user->display_name ?: $user->user_nicename,
					'email'         => $user->user_email,
					'last_update'   => $contributor->last_update,
					'total_count'   => (int) $contributor->total_count,
					'current_count' => (int) $contributor->current_count,
					'waiting_count' => (int) $contributor->waiting_count,
					'fuzzy_count'   => (int) $contributor->fuzzy_count,
					'detailed'      => [
						$project_id => $detail,
					],
					'is_editor'     => isset( $editor_ids[ $user_id ] ),
				);
			} else {
				$entry                          = $locale_contributors['contributors'][ $user_id ];
				$entry->last_update             = max( $entry->last_update, $contributor->last_update );
				$entry->total_count            += (int) $contributor->total_count;
				$entry->current_count          += (int) $contributor->current_count;
				$entry->waiting_count          += (int) $contributor->waiting_count;
				$entry->fuzzy_count            += (int) $contributor->fuzzy_count;
				$entry->detailed[ $project_id ] = $detail;
			}
		}
		unset( $contributors, $editor_ids );

		uasort(
			$locale_contributors['contributors'],
			static fn( $a, $b ) => $b->total_count <=> $a->total_count
		);

		// Same one-year cutoff as the Current/Past Translation Contributors on the Polyglots teams page.
		$active_cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-365 days' ) );
		foreach ( $locale_contributors['contributors'] as $user_id => $contributor ) {
			if ( $contributor->last_update < $active_cutoff ) {
				$locale_contributors['contributors_past'][ $user_id ] = $contributor;
				unset( $locale_contributors['contributors'][ $user_id ] );
			}
		}

		return $locale_contributors;
	}

	/**
	 * Retrieves contributors of translation sets.
	 *
	 * Aggregates user contributions across multiple translation sets in a single query.
	 *
	 * @param array $set_ids List of translation set IDs.
	 * @return array List of contributor aggregated rows.
	 */
	private function get_locale_contributors_by_translation_set( array $set_ids ): array {
		global $wpdb;

		$set_ids = array_values( array_filter( array_map( 'intval', $set_ids ) ) );

		if ( empty( $set_ids ) ) {
			return [];
		}

		$contributors = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT
					`t`.`user_id` AS `user_id`,
					`o`.`project_id` AS `project_id`,
					MAX( `t`.`date_added` ) AS `last_update`,
					COUNT( * ) AS `total_count`,
					COUNT( CASE WHEN `t`.`status` = 'current' THEN `t`.`status` END ) AS `current_count`,
					COUNT( CASE WHEN `t`.`status` = 'waiting' THEN `t`.`status` END ) AS `waiting_count`,
					COUNT( CASE WHEN `t`.`status` = 'fuzzy' THEN `t`.`status` END ) AS `fuzzy_count`
				FROM `{$wpdb->gp_translations}` AS `t`
				JOIN `{$wpdb->gp_originals}` AS `o`
					ON `t`.`original_id` = `o`.`id` AND `o`.`status` = '+active'
				WHERE
					`t`.`translation_set_id` IN ( " . implode( ', ', array_fill( 0, count( $set_ids ), '%d' ) ) . " )
					AND `t`.`user_id` IS NOT NULL AND `t`.`user_id` != 0
					AND `t`.`status` IN ( 'current', 'waiting', 'fuzzy' )
				GROUP BY `t`.`user_id`, `o`.`project_id`",
				...$set_ids
			)
		);

		return (array) $contributors;
	}

	/**
	 * Sanitizes an array of values into a comma-separated list of integers for direct SQL interpolation.
	 *
	 * @param array $ids List of numeric IDs.
	 * @return string Comma-separated string of sanitized integers.
	 */
	private function prepare_in_int_list( array $ids ) {
		$sanitized = array_filter( array_map( 'intval', $ids ) );

		return implode( ', ', $sanitized );
	}

	/**
	 * Calculates the completion percentage with asymmetric rounding.
	 *
	 * > 50% rounds down so that a project with all strings except 1 translated shows 99% instead of 100%.
	 * < 50% rounds up so that a project with just a few strings shows 1% instead of 0%.
	 *
	 * @param int $current Translated strings count.
	 * @param int $all     Total strings count.
	 * @return int Percentage complete (0–100).
	 */
	private function calculate_percent_complete( $current, $all ) {
		if ( ! $all ) {
			return 0;
		}

		$percent = ( $current / $all ) * 100;

		return (int) ( ( $percent > 50 ) ? floor( $percent ) : ceil( $percent ) );
	}

	/**
	 * Calculates the status of a project.
	 *
	 * @param object $project           The GlotPress project.
	 * @param string $locale            Slug of GlotPress locale.
	 * @param string $set_slug          Slug of the translation set.
	 * @param bool   $calc_sub_projects Whether sub projects should be calculated too.
	 *                                  Default true.
	 * @return stdClass The status of a project.
	 */
	private function get_project_status( object $project, string $locale, string $set_slug, bool $calc_sub_projects = true ): stdClass {
		// Virtual Patterns projects use their pattern slug as ID, so the key can't cast it to int.
		$cache_key = $project->parent_project_id . ':' . $project->id . ':' . $locale . ':' . $set_slug;

		if ( ! isset( $this->project_status_cache[ $cache_key ] ) ) {
			$single_status = new stdClass();

			$single_status->sub_projects_count     = 0;
			$single_status->waiting_count          = 0;
			$single_status->current_count          = 0;
			$single_status->fuzzy_count            = 0;
			$single_status->untranslated_count     = 0;
			$single_status->changesrequested_count = 0;
			$single_status->all_count              = 0;
			$single_status->percent_complete       = 0;

			$single_status = apply_filters( 'gp_get_project_status', $single_status, $project, $locale, $set_slug );
			if ( empty( $single_status->is_pattern ) ) {
				$set = GP::$translation_set->by_project_id_slug_and_locale(
					$project->id,
					$set_slug,
					$locale
				);

				if ( $set ) {
					$single_status->sub_projects_count     += 1;
					$single_status->waiting_count          += (int) $set->waiting_count();
					$single_status->current_count          += (int) $set->current_count();
					$single_status->fuzzy_count            += (int) $set->fuzzy_count();
					$single_status->untranslated_count     += (int) $set->untranslated_count();
					$single_status->changesrequested_count += (int) $set->changesrequested_count();
					$single_status->all_count              += (int) $set->all_count();

					$single_status->percent_complete = $this->calculate_percent_complete(
						$single_status->current_count,
						$single_status->all_count
					);
				}
			}

			$this->project_status_cache[ $cache_key ] = $single_status;
		}

		$status = clone $this->project_status_cache[ $cache_key ];

		if ( isset( $status->is_pattern ) && $status->is_pattern ) {
			return $status;
		}

		if ( $calc_sub_projects ) {
			$sub_projects = $this->get_active_sub_projects( $project, true );
			if ( $sub_projects ) {
				foreach ( $sub_projects as $sub_project ) {
					$sub_status = $this->get_project_status( $sub_project, $locale, $set_slug, false );

					$status->sub_projects_count     += $sub_status->sub_projects_count;
					$status->waiting_count          += $sub_status->waiting_count;
					$status->current_count          += $sub_status->current_count;
					$status->fuzzy_count            += $sub_status->fuzzy_count;
					$status->untranslated_count     += $sub_status->untranslated_count;
					$status->changesrequested_count += $sub_status->changesrequested_count;
					$status->all_count              += $sub_status->all_count;
				}

				$status->percent_complete = $this->calculate_percent_complete(
					$status->current_count,
					$status->all_count
				);
			}
		}

		return $status;
	}

	/**
	 * Retrieves a project by path with 404 handling and in-memory caching.
	 *
	 * @param string $path Project path.
	 * @return GP_Project|false The project object, or false on 404.
	 */
	private function get_project_by_path( string $path ): GP_Project|false {
		$project = GP::$project->by_path( $path );
		if ( ! $project ) {
			$this->die_with_404();
			return false;
		}

		$this->projects_cache[ (int) $project->id ] = $project;

		return $project;
	}

	/**
	 * Retrieves a project by ID with in-memory caching.
	 *
	 * @param int $project_id The project ID.
	 * @return GP_Project|false The project object, or false if not found.
	 */
	private function get_project_by_id( int $project_id ): GP_Project|false {
		if ( ! $project_id ) {
			return false;
		}

		if ( ! array_key_exists( $project_id, $this->projects_cache ) ) {
			$this->projects_cache[ $project_id ] = GP::$project->get( $project_id );
		}

		return $this->projects_cache[ $project_id ];
	}

	/**
	 * Retrieves active sub projects.
	 *
	 * @param  GP_Project $project           The parent project.
	 * @param  bool       $with_sub_projects Whether sub projects should be fetched too.
	 *                                       Default false.
	 * @return array List of sub projects.
	 */
	private function get_active_sub_projects( GP_Project $project, bool $with_sub_projects = false ): array {
		global $wpdb;

		$cache_key = (int) $project->id . ':' . (int) $with_sub_projects;
		if ( isset( $this->sub_projects_cache[ $cache_key ] ) ) {
			return $this->sub_projects_cache[ $cache_key ];
		}

		$projects_sql = "
			SELECT *
			FROM {$wpdb->gp_projects}
			WHERE
				parent_project_id = %d
				AND active = 1
			ORDER BY id ASC
		";

		$_projects = $project->many( $projects_sql, $project->id );

		$children_by_parent = array();

		if ( $with_sub_projects && ! empty( $_projects ) ) {
			// Batch fetch all nested child projects in a single query.
			$parent_ids = array_values( array_filter( array_map( 'intval', wp_list_pluck( $_projects, 'id' ) ) ) );

			$sub_sub_projects = [];
			if ( ! empty( $parent_ids ) ) {
				$placeholders         = implode( ', ', array_fill( 0, count( $parent_ids ), '%d' ) );
				$sub_sub_projects_sql = "
					SELECT *
					FROM {$wpdb->gp_projects}
					WHERE
						parent_project_id IN ( {$placeholders} )
						AND active = 1
					ORDER BY id ASC
				";

				$sub_sub_projects = $project->many( $sub_sub_projects_sql, ...$parent_ids );
			}

			// Group child projects by parent.
			foreach ( $sub_sub_projects as $child ) {
				$children_by_parent[ (int) $child->parent_project_id ][] = $child;
			}
			unset( $sub_sub_projects );
		}

		$projects = array();
		foreach ( $_projects as $sub_project ) {
			$sub_id              = (int) $sub_project->id;
			$projects[ $sub_id ] = $sub_project;

			foreach ( $children_by_parent[ $sub_id ] ?? array() as $child ) {
				$projects[ (int) $child->id ] = $child;
			}
		}
		unset( $_projects, $children_by_parent );

		// Skip $projects_cache as child projects are not re-fetched via get_project_by_id().
		$this->sub_projects_cache[ $cache_key ] = $projects;

		return $projects;
	}

	/**
	 * Retrieves active sub projects with paging.
	 *
	 * @param GP_Project $project           The parent project.
	 * @param array $args {
	 *     @type int         $per_page        Number of items per page. Default 20.
	 *     @type int         $page            The page of results to view. Default 1.
	 *     @type string      $search          The search string. Default ''.
	 *     @type string      $set_slug        The translation set to view.
	 *     @type string      $locale          The locale of the translation set to view.
	 *     @type string|bool $filter          The filter to apply, or false. Default false.
	 *     @type bool        $without_editors Whether to exclude projects with editors. Default false.
	 * }
	 * @return array List of sub projects.
	 */
	private function get_paged_active_sub_projects( $project, $args = array() ) {
		global $wpdb;

		$defaults = array(
			'per_page'        => 20,
			'page'            => 1,
			'search'          => '',
			'set_slug'        => '',
			'locale'          => '',
			'filter'          => false,
			'without_editors' => false,
		);

		[
			'per_page'        => $per_page,
			'page'            => $page,
			'search'          => $search,
			'set_slug'        => $set_slug,
			'locale'          => $locale,
			'filter'          => $filter,
			'without_editors' => $without_editors,
		] = wp_parse_args( $args, $defaults );

		$page     = max( 1, (int) $page );
		$per_page = (int) $per_page;

		$offset    = 0;
		$limit_sql = '';
		if ( $per_page > 0 ) {
			if ( $page > intdiv( PHP_INT_MAX, $per_page ) ) {
				return [
					'pages'    => [
						'pages'    => 0,
						'page'     => $page,
						'per_page' => $per_page,
						'results'  => 0,
					],
					'projects' => [],
					'filter'   => $filter,
				];
			}

			$offset    = ( $page - 1 ) * $per_page;
			$limit_sql = sprintf( 'LIMIT %d, %d', $offset, $per_page );
		}

		/*
		 * Conditions and bound parameters are split by clause ($stats_where,
		 * $tp_where, $filter_order_by). When $stats_where is non-empty, the
		 * stats lookup is wrapped in a derived table so the join is driven from
		 * the qualifying stats set; otherwise we LEFT JOIN stats directly so
		 * projects with no status row still appear.
		 */
		$stats_where  = '';
		$stats_params = array( $locale, $set_slug );
		$tp_where     = ' AND tp.parent_project_id = %d';
		$tp_params    = array( (int) $project->id );
		$order_params = array();

		// Special Waiting Project Tab
		// This removes the parent_project_id restriction and replaces it with all-translation-editor-projects
		if ( 'waiting' === $project->slug && is_user_logged_in() && $this->roles_adapter ) {
			$tp_params = array();

			if ( ! $filter ) {
				$filter = 'strings-waiting-and-fuzzy';
			}

			$user_id = get_current_user_id();

			// Global Admin or Locale-specific admin
			$can_approve_for_all = $this->roles_adapter->is_global_administrator( $user_id );

			// Limit to only showing base-level projects.
			$base_level_project_sql = '';
			$base_level_project_ids = wp_list_pluck( $this->get_active_top_level_projects(), 'id' );
			if ( $base_level_project_ids ) {
				$ids = $this->prepare_in_int_list( $base_level_project_ids );
				if ( ! empty( $ids ) ) {
					$base_level_project_sql = " AND tp.parent_project_id IN( $ids )";
				}
			}

			// Check to see if they have any special approval permissions.
			$allowed_projects = array();
			$allowed_base_level_projects = array();
			if ( ! $can_approve_for_all && $role = $this->roles_adapter->is_approver_for_locale( $user_id, $locale ) ) {
				$allowed_projects = $this->roles_adapter->get_project_id_access_list( $user_id, $locale );

				$allowed_base_level_projects = array_intersect( $allowed_projects, $base_level_project_ids );
				$allowed_projects = array_diff( $allowed_projects, $base_level_project_ids );

				// Check to see if they can approve for all projects in this locale.
				if ( Rosetta_Roles::LOCALE_MANAGER_ROLE === $role || in_array( 'all', $allowed_projects, true ) ) {
					$can_approve_for_all = true;
					$allowed_projects = array();
				}
			}

			if ( $can_approve_for_all ) {
				// The current user can approve for all projects, so just grab all with any waiting strings.
				$stats_where = ' AND stats.has_pending = 1';
				$tp_where    = $base_level_project_sql;
			} elseif ( $allowed_projects || $allowed_base_level_projects ) {
				$stats_where = ' AND stats.has_pending = 1';
				$tp_where    = ' AND ( (';

				/*
				 * The current user can approve for a small set of projects.
				 * We only need to check against tp.id and not tp_sub.id in this case as we've overriding the parent_project_id check.
				 */
				$ids = '';
				if ( $allowed_projects ) {
					$ids = $this->prepare_in_int_list( $allowed_projects );
				}

				if ( $ids ) {
					$tp_where .= "tp.id IN( $ids )" . $base_level_project_sql;
				} else {
					$tp_where .= '0=1';
				}

				$tp_where .= ') OR (';

				/*
				 * The current user can approve all sub-projects of a base level project.
				 */
				$ids = '';
				if ( $allowed_base_level_projects ) {
					$ids = $this->prepare_in_int_list( $allowed_base_level_projects );
				}

				if ( $ids ) {
					$tp_where .= "tp.parent_project_id IN( $ids )";
				} else {
					$tp_where .= '0=1';
				}

				$tp_where .= ') )';

			} else {
				// The current user can't approve for any locale projects, or is logged out.
				$tp_where = ' AND 0=1';
			}

			// Exclude projects which have an assigned editor.
			if ( $without_editors ) {
				$project_ids_with_editor = $wpdb->get_col( $wpdb->prepare(
					"SELECT DISTINCT(project_id) FROM {$wpdb->wporg_translation_editors} WHERE (locale = %s OR locale = 'all-locales') AND project_id != 0 AND user_id != %d",
					$locale,
					$user_id
				) );
				if ( $project_ids_with_editor ) {
					$ids = $this->prepare_in_int_list( $project_ids_with_editor );
					if ( ! empty( $ids ) ) {
						$tp_where .= " AND tp.id NOT IN( $ids )";
					}
					unset( $project_ids_with_editor, $ids );
				}
			}
		}

		if ( '' !== $search ) {
			$tp_where    .= ' AND ( tp.name LIKE %s OR tp.slug LIKE %s )';
			$search_param = '%' . $wpdb->esc_like( $search ) . '%';
			$tp_params[]  = $search_param;
			$tp_params[]  = $search_param;
		}

		$filter_order_by = '';
		$sort_order = 'DESC';
		$filter_name = $filter;
		if ( $filter && str_ends_with( $filter, '-asc' ) ) {
			$sort_order = 'ASC';
			$filter_name = substr( $filter, 0, -4 );
		}
		switch ( $filter_name ) {
			default:
				if ( ! is_user_logged_in() || ! in_array( $project->slug, array( 'waiting', 'wp-themes', 'wp-plugins' ), true ) ) {
					if ( 'wp' === $project->slug ) {
						$filter_order_by = 'stats.untranslated > 0 DESC, stats.untranslated DESC, tp.name DESC';
					} else {
						$filter_order_by = 'stats.untranslated > 0 DESC, stats.untranslated DESC, tp.name ASC';
					}
					break;
				}
				// Fall through.
			case 'special':
				$user_fav_projects = $this->get_user_favorites( $project->slug );

				// Float Favorites to the start, float fully translated to the bottom, order the rest by name
				if ( ! empty( $user_fav_projects ) ) {
					$fav_placeholders = implode( ', ', array_fill( 0, count( $user_fav_projects ), '%s' ) );
					$order_params     = array_merge( $order_params, $user_fav_projects );
					$filter_order_by  = "tp.path IN( {$fav_placeholders} ) AND stats.untranslated > 0 DESC, stats.untranslated > 0 DESC, stats.untranslated DESC, tp.name ASC";
				} else {
					$filter_order_by = 'stats.untranslated > 0 DESC, stats.untranslated DESC, tp.name ASC';
				}
				break;

			case 'favorites':
				// Only list favorites
				$user_fav_projects = $this->get_user_favorites( $project->slug );

				if ( ! empty( $user_fav_projects ) ) {
					$tp_where .= ' AND tp.path IN( ' . implode( ', ', array_fill( 0, count( $user_fav_projects ), '%s' ) ) . ' )';
					$tp_params = array_merge( $tp_params, $user_fav_projects );
				} else {
					$tp_where .= ' AND 0=1';
				}
				$filter_order_by = 'stats.untranslated > 0 DESC, tp.name ASC';
				break;

			case 'strings-remaining':
				$stats_where    .= ' AND stats.untranslated > 0';
				$filter_order_by = "stats.untranslated $sort_order, tp.name ASC";
				break;

			case 'strings-waiting-and-fuzzy':
				$stats_where     = ' AND stats.has_pending = 1';
				$filter_order_by = "tp.path LIKE 'wp/%%' DESC, (stats.fuzzy + stats.waiting) $sort_order, tp.name ASC";
				break;

			case 'strings-waiting-and-fuzzy-by-modified-date':
				$stats_where     = ' AND stats.has_pending = 1 AND stats.date_modified > "0000-00-00 00:00:00"';
				$filter_order_by = "stats.date_modified $sort_order, tp.name ASC";
				break;

			case 'percent-completed':
				$stats_where    .= ' AND stats.untranslated > 0';
				$filter_order_by = "( stats.current / stats.all ) $sort_order, tp.name ASC";
				break;

			case 'completed':
				$stats_where    .= ' AND stats.all > 0 AND stats.current = stats.all';
				$filter_order_by = "tp.name $sort_order";
				break;

		}

		/*
		 * Find all child projects with translation sets that match the current locale/slug.
		 *
		 * Two dedicated queries are used instead of the deprecated SQL_CALC_FOUND_ROWS:
		 * 1. Data query: Fetches current page records with ORDER BY and LIMIT.
		 * 2. Count query: Fetches the total matching rows using COUNT(*) without ORDER BY
		 *    or LIMIT, avoiding expensive filesorts and full table scans.
		 *
		 * When the filter requires a stats row (waiting/fuzzy/untranslated/etc.), the
		 * stats lookup is wrapped in a derived table that pre-filters by locale +
		 * condition. The optimizer then drives the join from that small set and
		 * eq_refs into tp, instead of scanning every project to LEFT JOIN stats.
		 *
		 * Without a stats filter, fall back to the original LEFT JOIN so projects
		 * with no status row for this locale still appear (ordered last by NULL).
		 */
		if ( $stats_where ) {
			$from_where = "
				FROM (
					SELECT project_id, `all`, `current`, waiting, fuzzy, untranslated, date_modified
					FROM {$wpdb->project_translation_status} stats
					WHERE stats.locale = %s AND stats.locale_slug = %s
						$stats_where
				) stats
				INNER JOIN {$wpdb->gp_projects} tp ON tp.id = stats.project_id
				WHERE tp.active = 1
					$tp_where
			";
		} else {
			$from_where = "
				FROM {$wpdb->gp_projects} tp
					LEFT JOIN {$wpdb->project_translation_status} stats ON stats.project_id = tp.id AND stats.locale = %s AND stats.locale_slug = %s
				WHERE tp.active = 1
					$tp_where
			";
		}

		// Fetch records for the current page.
		$sql           = "SELECT tp.* $from_where ORDER BY $filter_order_by $limit_sql";
		$sql_params    = array_merge( $stats_params, $tp_params, $order_params );
		$_projects     = $project->many( $sql, ...$sql_params );
		$fetched_count = count( $_projects );

		if ( $fetched_count < $per_page && ( 1 === $page || $fetched_count > 0 ) ) {
			$results = $offset + $fetched_count;
		} else {
			if ( $stats_where ) {
				$count_sql    = "SELECT COUNT(*) $from_where";
				$count_params = array_merge( $stats_params, $tp_params );
			} else {
				// The LEFT JOIN is on stats' unique (project_id, locale, locale_slug) key, so it can't change the count.
				$count_sql    = "SELECT COUNT(*) FROM {$wpdb->gp_projects} tp WHERE tp.active = 1 $tp_where";
				$count_params = $tp_params;
			}

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $count_sql is dynamically constructed for pagination and safely bound via $count_params.
			$results = (int) $wpdb->get_var( $count_params ? $wpdb->prepare( $count_sql, ...$count_params ) : $count_sql );

			if ( $fetched_count > 0 ) {
				$results = max( $results, $offset + $fetched_count );
			}
		}

		$pages = (int) ceil( $results / $per_page );

		// Skip $projects_cache as get_project_icon() only looks up top-level parent projects.
		$projects = array();
		foreach ( $_projects as $sub_project ) {
			$projects[ $sub_project->id ] = $sub_project;
		}

		return [
			'pages'    => [
				'pages'    => $pages,
				'page'     => $page,
				'per_page' => $per_page,
				'results'  => $results,
			],
			'projects' => $projects,
			'filter'   => $filter,
		];
	}

	/**
	 * Helper to fetch and format user favorites by meta key and prefix.
	 *
	 * @param int    $user_id  The user ID.
	 * @param string $meta_key Usermeta key name.
	 * @param string $prefix   GlotPress path prefix (e.g. 'wp-themes').
	 * @return array Formatted favorite slugs.
	 */
	private function get_favorites_for_meta( int $user_id, string $meta_key, string $prefix ): array {
		return array_values(
			array_map(
				static fn( $slug ) => "{$prefix}/{$slug}",
				array_filter( (array) get_user_meta( $user_id, $meta_key, true ) )
			)
		);
	}

	/**
	 * Retrieves a list of projects which the current user has favorited.
	 *
	 * @param string|false $project_slug Project slug to filter by, or false for all.
	 * @return array List of favorited items, eg [ 'wp-themes/twentyten', 'wp-themes/twentyeleven' ]
	 */
	public function get_user_favorites( string|false $project_slug = false ): array {
		if ( ! is_user_logged_in() ) {
			return array();
		}

		$user_id   = get_current_user_id();
		$cache_key = (int) $user_id . ':' . (string) $project_slug;

		if ( isset( $this->user_favorites_cache[ $cache_key ] ) ) {
			return $this->user_favorites_cache[ $cache_key ];
		}

		$favorites = match ( $project_slug ) {
			'wp-themes'  => $this->get_favorites_for_meta( $user_id, 'theme_favorites', 'wp-themes' ),
			'wp-plugins' => $this->get_favorites_for_meta( $user_id, 'plugin_favorites', 'wp-plugins' ),
			default      => array_merge(
				$this->get_favorites_for_meta( $user_id, 'theme_favorites', 'wp-themes' ),
				$this->get_favorites_for_meta( $user_id, 'plugin_favorites', 'wp-plugins' )
			),
		};

		$this->user_favorites_cache[ $cache_key ] = $favorites;

		return $favorites;
	}

	/**
	 * Retrieves active top level projects.
	 *
	 * @return array List of top level projects.
	 */
	public function get_active_top_level_projects(): array {
		$last_updated = get_option( 'wporg_projects_last_updated', 0 );
		$cache_key    = 'active_top_level_projects:' . $last_updated;
		$projects     = wp_cache_get( $cache_key, $this->cache_group );

		if ( false === $projects ) {
			global $wpdb;

			$projects_sql = "
				SELECT *
				FROM {$wpdb->gp_projects}
				WHERE
					parent_project_id IS NULL
					AND active = 1
				ORDER BY FIELD( slug, 'waiting', 'wp', 'wp-themes', 'wp-plugins', 'patterns', 'meta', 'apps' )
			";

			$projects = GP::$project->many( $projects_sql );

			if ( ! empty( $projects ) ) {
				wp_cache_set( $cache_key, $projects, $this->cache_group, DAY_IN_SECONDS );
			}
		}

		foreach ( $projects as $project ) {
			$this->projects_cache[ (int) $project->id ] = $project;
		}

		return $projects;
	}
}
