<?php
namespace WordPressdotorg\Plugin_Directory;

use WordPressdotorg\Plugin_Directory\Admin\Customizations;
use WordPressdotorg\Plugin_Directory\Tools;
use WordPressdotorg\Plugin_Directory\Admin\Tools\{ Author_Cards, Elasticsearch_Status, Related_Submissions, Stats_Report, Upload_Token };
use WordPressdotorg\Plugin_Directory\Tools\Helpdesk_Emails;

/**
 * The main Plugin Directory class, it handles most of the bootstrap and basic operations of the plugin.
 *
 * @package WordPressdotorg\Plugin_Directory
 */
class Plugin_Directory {

	/**
	 * The plugin page sections the directory supplies, and the shortcode that renders each.
	 *
	 * @var array
	 */
	const SECTION_SHORTCODES = array(
		'screenshots' => 'wporg-plugins-screenshots',
		'developers'  => 'wporg-plugins-developers',
		'reviews'     => 'wporg-plugins-reviews',
	);

	/**
	 * How many plugins to load the 'tested' value of at once, for the sitemap.
	 */
	const SITEMAP_BATCH_SIZE = 1000;

	/**
	 * The loaded 'tested' values for the sitemap, by plugin ID.
	 *
	 * @var string[]
	 */
	private $sitemap_tested = array();

	/**
	 * ID of the last plugin checked for the sitemap.
	 *
	 * @var int
	 */
	private $sitemap_last_id = 0;

	/**
	 * Fetch the instance of the Plugin_Directory class.
	 *
	 * @static
	 */
	public static function instance() {
		static $instance = null;

		return ! is_null( $instance ) ? $instance : $instance = new Plugin_Directory();
	}

	/**
	 * Plugin_Directory constructor.
	 *
	 * @access private
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'init' ) );
		add_action( 'init', array( $this, 'register_shortcodes' ) );
		add_action( 'init', array( $this, 'remove_other_shortcodes' ), 999 );
		add_action( 'widgets_init', array( $this, 'register_widgets' ) );
		add_filter( 'post_type_link', array( $this, 'filter_post_type_link' ), 10, 2 );
		add_filter( 'term_link', array( $this, 'filter_term_link' ), 10, 2 );
		add_action( 'pre_get_posts', array( $this, 'pre_get_posts' ) );
		add_filter( 'found_posts', array( $this, 'filter_found_posts' ), 10, 2 );
		add_filter( 'rest_api_allowed_post_types', array( $this, 'filter_allowed_post_types' ) );
		add_filter( 'pre_update_option_jetpack_options', array( $this, 'filter_jetpack_options' ) );
		add_filter( 'jetpack_sitemap_post_types', array( $this, 'jetpack_sitemap_post_types' ) );
		add_filter( 'jetpack_sitemap_skip_post', array( $this, 'jetpack_sitemap_skip_post' ), 10, 2 );
		add_action( 'template_redirect', array( $this, 'prevent_canonical_for_plugins' ), 9 );
		add_filter( 'redirect_canonical', array( $this, 'keep_feed_like_term_slugs' ) );
		add_action( 'template_redirect', array( $this, 'custom_redirects' ), 1 );
		add_action( 'template_redirect', array( $this, 'geopattern_icon_route' ), 0 );
		add_filter( 'query_vars', array( $this, 'filter_query_vars' ), 1 );
		add_filter( 'single_term_title', array( $this, 'filter_single_term_title' ) );
		add_filter( 'get_the_archive_title_prefix', array( $this, 'filter_get_the_archive_title_prefix' ) );
		add_filter( 'the_content', array( $this, 'filter_rel_nofollow_ugc' ) );
		add_action( 'wp_head', array( Template::class, 'json_ld_schema' ), 1 );
		add_action( 'wp_head', array( Template::class, 'hreflang_link_attributes' ), 2 );
		add_filter( 'allowed_redirect_hosts', array( $this, 'filter_redirect_hosts' ) );
		add_filter( 'wp_get_attachment_url', array( $this, 'add_info_to_zip_url' ), 100, 2 );
		add_action( 'post_updated', [ Helpdesk_Emails::class, 'post_updated' ], 10, 3 );

		add_filter( 'wp_resource_hints', array( $this, 'wp_resource_hints' ), 10, 2 );

		// Add no-index headers where appropriate.
		add_filter( 'wporg_noindex_request', [ Template::class, 'should_noindex_request' ] );

		// Fix the Canonical link when needed.
		add_action( 'wporg_canonical_url', [ Template::class, 'wporg_canonical_url' ] );

		// Cron tasks.
		new Jobs\Manager();

		// Search
		Plugin_Search::instance();

		// Add upload size limit to limit plugin ZIP file uploads to 10M
		add_filter( 'upload_size_limit', function( $size ) {
			return 10 * MB_IN_BYTES;
		} );

		// oEmbed whitlisting.
		add_filter( 'embed_oembed_discover', '__return_false' );
		add_filter( 'oembed_providers', array( $this, 'oembed_whitelist' ) );

		// Capability mapping
		add_filter( 'map_meta_cap', array( __NAMESPACE__ . '\Capabilities', 'map_meta_cap' ), 10, 4 );

		// Load the API routes.
		add_action( 'rest_api_init', array( __NAMESPACE__ . '\API\Base', 'init' ) );

		// Allow post_modified not to be modified when we don't specifically bump it, and slugs for pending plugins.
		add_filter( 'wp_insert_post_data', array( $this, 'filter_wp_insert_post_data' ), 10, 2 );

		// Keep the plugin owner in the contributors list, which author queries search.
		add_action( 'post_updated', array( $this, 'update_owner_contributor' ), 10, 3 );

		add_filter( 'jetpack_active_modules', function( $modules ) {
			// Enable Jetpack Search
			#$modules[] = 'search';

			// Disable Jetpack Sitemaps on Rosetta sites.
			if ( !empty( $GLOBALS['rosetta'] ) ) {
				if ( false !== ( $i = array_search( 'sitemaps', $modules ) ) ) {
					unset( $modules[$i] );
				}
			}

			return array_unique( $modules );
		} );

		// Fix login URLs in admin bar
		add_filter( 'login_url', array( $this, 'fix_login_url' ), 10, 3 );

		/*
		 * Load all Admin-specific items.
		 * Cannot be included on `admin_init` to allow access to menu hooks.
		 */
		if ( defined( 'WP_ADMIN' ) && WP_ADMIN ) {
			Customizations::instance();
			Author_Cards::instance();
			Elasticsearch_Status::instance();
			Related_Submissions::instance();
			Stats_Report::instance();
			Upload_Token::instance();

			add_action( 'wp_insert_post_data', array( __NAMESPACE__ . '\Admin\Status_Transitions', 'can_change_post_status' ), 10, 2 );
			add_action( 'transition_post_status', array( __NAMESPACE__ . '\Admin\Status_Transitions', 'instance' ) );
		}

		register_activation_hook( PLUGIN_FILE, array( $this, 'activate' ) );
		register_deactivation_hook( PLUGIN_FILE, array( $this, 'deactivate' ) );
	}

	/**
	 * Filters `wp_insert_post()` to respect the presented data.
	 *
	 * This function overrides `wp_insert_post()`s constant updating of
	 * the post_modified fields, and allows for pending posts to have a slug.
	 *
	 * @param array $data    The data to be inserted into the database.
	 * @param array $postarr The raw data passed to `wp_insert_post()`.
	 *
	 * @return array The data to insert into the database.
	 */
	public function filter_wp_insert_post_data( $data, $postarr ) {
		if ( 'plugin' !== $postarr['post_type'] ) {
			return $data;
		}

		// Allow setting post_modified fields.
		$data['post_modified']     = $postarr['post_modified'];
		$data['post_modified_gmt'] = $postarr['post_modified_gmt'];

		/*
		 * wp_insert_post() does not allow `pending` posts to have a slug, unless the user can publish it.
		 *
		 * Inherit the previous slug, never allowing it to go to empty for this case.
		 *
		 * There's an edgecase here, where we might be inserting a post as pending for the first time,
		 * in that case we just do our best to respect the data provided..
		 */
		if (
			'pending' === $data['post_status'] &&
			empty( $data['post_name'] )
		) {
			if ( ! empty( $postarr['ID'] ) ) {
				// Updating an existing post.
				$data['post_name'] = get_post_field( 'post_name', $postarr['ID'] );
			} else {
				// New insert, we'll just hope that it was specified.
				$data['post_name'] = $postarr['post_name'] ?? '';
			}
		}

		return $data;
	}

	/**
	 * Moves the plugin owner's contributor term to the new owner when ownership changes.
	 *
	 * A new owner who isn't a contributor yet is listed first, like in the Contributors widget.
	 * The import adds the owner to the contributors listed in the readme, and
	 * restores the previous owner on the next run if the readme lists them.
	 *
	 * @param int      $post_id     Post ID.
	 * @param \WP_Post $post_after  Post object following the update.
	 * @param \WP_Post $post_before Post object before the update.
	 */
	public function update_owner_contributor( $post_id, $post_after, $post_before ) {
		if ( 'plugin' !== $post_after->post_type || $post_after->post_author === $post_before->post_author ) {
			return;
		}

		$contributors = wp_get_object_terms(
			$post_id,
			'plugin_contributors',
			array(
				'orderby' => 'term_order',
				'fields'  => 'names',
			)
		);
		if ( is_wp_error( $contributors ) ) {
			return;
		}

		$previous_owner = get_user_by( 'id', $post_before->post_author );
		if ( $previous_owner ) {
			$contributors = array_diff( $contributors, array( $previous_owner->user_nicename ) );
		}

		$new_owner = get_user_by( 'id', $post_after->post_author );
		if ( $new_owner && ! in_array( $new_owner->user_nicename, $contributors, true ) ) {
			array_unshift( $contributors, $new_owner->user_nicename );
		}

		wp_set_object_terms( $post_id, $contributors, 'plugin_contributors' );

		Standalone\Plugins_Info_API::flush_plugin_information_cache( $post_after->post_name );
	}

	/**
	 * Set up the Plugin Directory.
	 *
	 * NOTE: The order of the taxonomy register calls defines which one will be
	 *       returned by get_queried_object() for a multi-taxonomy query.
	 */
	public function init() {
		load_plugin_textdomain( 'wporg-plugins' );

		wp_cache_add_global_groups( 'wporg-plugins' );

		register_post_type( 'plugin', array(
			'labels'       => array(
				'name'               => __( 'Repo Plugins', 'wporg-plugins' ),
				'singular_name'      => __( 'Repo Plugin', 'wporg-plugins' ),
				'menu_name'          => __( 'Repo Plugins', 'wporg-plugins' ),
				'add_new'            => __( 'Add New', 'wporg-plugins' ),
				'add_new_item'       => __( 'Add New Plugin', 'wporg-plugins' ),
				'new_item'           => __( 'New Plugin', 'wporg-plugins' ),
				'view_item'          => __( 'View Plugin', 'wporg-plugins' ),
				'search_items'       => __( 'Search Plugins', 'wporg-plugins' ),
				'not_found'          => __( 'No plugins found', 'wporg-plugins' ),
				'not_found_in_trash' => __( 'No plugins found in Trash', 'wporg-plugins' ),

				// Context only available in admin, not in toolbar.
				'edit_item'          => is_admin() ? __( 'Editing Plugin:', 'wporg-plugins' ) : __( 'Edit Plugin', 'wporg-plugins' ),
			),
			'description'  => __( 'A Repo Plugin', 'wporg-plugins' ),
			'supports'     => array( 'comments', 'author', 'custom-fields', 'media' ),
			'public'       => true,
			'show_ui'      => true,
			'show_in_rest' => true,
			'has_archive'  => true,
			'rewrite'      => false,
			'menu_icon'    => 'dashicons-admin-plugins',
			'capabilities' => array(
				'edit_post'          => 'plugin_edit',
				'read_post'          => 'plugin_admin_view',
				'edit_posts'         => 'plugin_dashboard_access',
				'edit_others_posts'  => 'plugin_edit_others',
				'publish_posts'      => 'plugin_approve',
				'read_private_posts' => 'do_not_allow',
				'delete_posts'       => is_super_admin() ? 'manage_options' : 'do_not_allow',
				'create_posts'       => 'do_not_allow',
			),
		) );

		register_taxonomy( 'plugin_section', 'plugin', array(
			'hierarchical'      => true,
			'query_var'         => 'browse',
			'rewrite'           => false,
			'public'            => true,
			'show_ui'           => true,
			'show_in_rest'      => true,
			'show_admin_column' => false,
			'capabilities'      => array(
				'assign_terms' => 'plugin_set_section',
			),
			'labels'            => array(
				'name' => __( 'Browse', 'wporg-plugins' ),
			),
		) );

		/*
		 * Register before other taxonomies.
		 * This ensures that it'll be returned by get_queried_object() in a multi-tax query.
		 */
		register_taxonomy( 'plugin_tags', array( 'plugin', 'force-count-to-include-all-post_status' ), array(
			'hierarchical'      => false,
			'query_var'         => 'plugin_tags',
			'rewrite'           => array(
				'hierarchical' => false,
				'slug'         => 'tags',
				'with_front'   => false,
				'ep_mask'      => EP_TAGS,
			),
			'labels'            => array(
				'name'          => __( 'Plugin Tags', 'wporg-plugins' ),
				'singular_name' => __( 'Plugin Tag', 'wporg-plugins' ),
				'edit_item'     => __( 'Edit Tag', 'wporg-plugins' ),
				'update_item'   => __( 'Update Tag', 'wporg-plugins' ),
				'add_new_item'  => __( 'Add New Tag', 'wporg-plugins' ),
				'new_item_name' => __( 'New Tag Name', 'wporg-plugins' ),
				'search_items'  => __( 'Search Tags', 'wporg-plugins' ),
			),
			'public'            => true,
			'show_ui'           => true,
			'show_in_rest'      => true,
			'show_admin_column' => true,
			'meta_box_cb'       => false,
			'capabilities'      => array(
				'assign_terms' => 'do_not_allow',
			),
		) );

		register_taxonomy( 'plugin_category', 'plugin', array(
			'hierarchical'      => true, /* for tax_input[] handling on post saves. */
			'query_var'         => 'plugin_category',
			'rewrite'           => array(
				'hierarchical' => false,
				'slug'         => 'category',
				'with_front'   => false,
				'ep_mask'      => EP_TAGS,
			),
			'labels'            => array(
				'name'          => __( 'Plugin Categories', 'wporg-plugins' ),
				'singular_name' => __( 'Plugin Category', 'wporg-plugins' ),
				'edit_item'     => __( 'Edit Category', 'wporg-plugins' ),
				'update_item'   => __( 'Update Category', 'wporg-plugins' ),
				'add_new_item'  => __( 'Add New Category', 'wporg-plugins' ),
				'new_item_name' => __( 'New Category Name', 'wporg-plugins' ),
				'search_items'  => __( 'Search Categories', 'wporg-plugins' ),
			),
			'public'            => true,
			'show_ui'           => true,
			'show_in_rest'      => true,
			'show_admin_column' => false,
			'capabilities'      => array(
				'assign_terms' => 'plugin_set_category',
			),
		) );

		// Next, Contributors as this is the taxonomy used for `/author/xxxxxx/`
		register_taxonomy( 'plugin_contributors', array( 'plugin', 'force-count-to-include-all-post_status' ), array(
			'hierarchical'      => false,
			'query_var'         => 'plugin_contributor',
			'sort'              => true,
			'rewrite'           => false,
			'labels'            => array(
				'name'          => __( 'Contributors', 'wporg-plugins' ),
				'singular_name' => __( 'Contributor', 'wporg-plugins' ),
			),
			'public'            => true,
			'show_ui'           => true,
			'show_in_rest'      => true,
			'show_admin_column' => true,
			'capabilities'      => array(
				'assign_terms' => 'do_not_allow',
			),
		) );

		// Meta-data taxonomies can follow, these will always end up being used as query parameters in URLs.
		register_taxonomy( 'plugin_built_for', 'plugin', array(
			'hierarchical'      => true, /* for tax_input[] handling on post saves. */
			'query_var'         => 'plugin_built_for',
			'rewrite'           => false,
			'labels'            => array(
				'name' => __( 'Built For', 'wporg-plugins' ),
			),
			'public'            => true,
			'show_ui'           => false,
			'show_admin_column' => false,
			'meta_box_cb'       => false,
			'capabilities'      => array(
				'assign_terms' => 'plugin_set_category',
			),
		) );

		register_taxonomy( 'plugin_business_model', 'plugin', array(
			'hierarchical'      => true, /* for tax_input[] handling on post saves. */
			'query_var'         => 'plugin_business_model',
			'rewrite'           => false,
			'labels'            => array(
				'name' => __( 'Business Model', 'wporg-plugins' ),
			),
			'public'            => true,
			'show_ui'           => true,
			'show_in_rest'      => true,
			'show_admin_column' => false,
			'capabilities'      => array(
				'assign_terms' => 'plugin_set_category',
			),
		) );

		// Public for the search index only; written through Guideline_Labels, which keeps the post meta in sync.
		register_taxonomy(
			Guideline_Labels::TAXONOMY,
			'plugin',
			array(
				'hierarchical'       => false,
				'rewrite'            => false,
				'labels'             => array(
					'name'          => __( 'Guideline Labels', 'wporg-plugins' ),
					'singular_name' => __( 'Guideline Label', 'wporg-plugins' ),
				),
				'public'             => true,
				'publicly_queryable' => false, // Keeps the query var for the admin list filter, without a front-end archive.
				'show_ui'            => false,
				'show_admin_column'  => false,
				'meta_box_cb'        => false,
				'capabilities'       => array(
					'assign_terms' => 'plugin_label',
				),
			)
		);

		register_taxonomy( 'plugin_committers', array( 'plugin', 'force-count-to-include-all-post_status' ), array(
			'hierarchical'      => false,
			'query_var'         => false,
			'rewrite'           => false,
			'labels'            => array(
				'name'          => __( 'Committers', 'wporg-plugins' ),
				'singular_name' => __( 'Committer', 'wporg-plugins' ),
			),
			'public'            => true,
			'show_ui'           => true,
			'show_admin_column' => true,
			'capabilities'      => array(
				'assign_terms' => 'do_not_allow',
			),
		) );

		register_taxonomy( 'plugin_support_reps', array( 'plugin', 'force-count-to-include-all-post_status' ), array(
			'hierarchical'      => false,
			'query_var'         => false,
			'rewrite'           => false,
			'labels'            => array(
				'name'          => __( 'Support Reps', 'wporg-plugins' ),
				'singular_name' => __( 'Support Rep', 'wporg-plugins' ),
			),
			'public'            => true,
			'show_ui'           => true,
			'show_admin_column' => true,
			'capabilities'      => array(
				'assign_terms' => 'do_not_allow',
			),
		) );

		register_post_status( 'new', array(
			'label'                     => _x( 'Pending Initial Review', 'plugin status', 'wporg-plugins' ),
			'public'                    => false,
			'show_in_admin_status_list' => current_user_can( 'plugin_review' ),
			'label_count'               => _n_noop( 'Pending Initial Review <span class="count">(%s)</span>', 'Pending Initial Review <span class="count">(%s)</span>', 'wporg-plugins' ),
		) );
		register_post_status( 'pending', array(
			'label'                     => _x( 'Pending', 'plugin status', 'wporg-plugins' ),
			'public'                    => false,
			'show_in_admin_status_list' => current_user_can( 'plugin_review' ),
			'label_count'               => _n_noop( 'Pending <span class="count">(%s)</span>', 'Pending <span class="count">(%s)</span>', 'wporg-plugins' ),
		) );
		register_post_status( 'disabled', array(
			'label'                     => _x( 'Disabled', 'plugin status', 'wporg-plugins' ),
			'public'                    => true,
			'show_in_admin_status_list' => current_user_can( 'plugin_disable' ),
			'label_count'               => _n_noop( 'Disabled <span class="count">(%s)</span>', 'Disabled <span class="count">(%s)</span>', 'wporg-plugins' ),
		) );
		register_post_status( 'approved', array(
			'label'                     => _x( 'Approved', 'plugin status', 'wporg-plugins' ),
			'public'                    => false,
			'show_in_admin_status_list' => current_user_can( 'plugin_approve' ),
			'label_count'               => _n_noop( 'Approved <span class="count">(%s)</span>', 'Approved <span class="count">(%s)</span>', 'wporg-plugins' ),
		) );
		register_post_status( 'closed', array(
			'label'                     => _x( 'Closed', 'plugin status', 'wporg-plugins' ),
			'public'                    => true,
			'show_in_admin_status_list' => current_user_can( 'plugin_close' ),
			'label_count'               => _n_noop( 'Closed <span class="count">(%s)</span>', 'Closed <span class="count">(%s)</span>', 'wporg-plugins' ),
		) );
		register_post_status( 'rejected', array(
			'label'                     => _x( 'Rejected', 'plugin status', 'wporg-plugins' ),
			'public'                    => false,
			'show_in_admin_status_list' => current_user_can( 'plugin_reject' ),
			'label_count'               => _n_noop( 'Rejected <span class="count">(%s)</span>', 'Rejected <span class="count">(%s)</span>', 'wporg-plugins' ),
		) );

		API\Plugin_Fields::register();

		// Add the browse/* views.
		add_rewrite_tag( '%browse%', '(featured|popular|beta|blocks|block|new|favorites|adopt-me|updated|preview|dashboard-widgets)' );
		add_permastruct( 'browse', 'browse/%browse%' );

		// Create an archive for a users favorites too.
		add_rewrite_rule( '^browse/favorites/([^/]+)$', 'index.php?browse=favorites&favorites_user=$matches[1]', 'top' );

		// Add duplicate search rule which will be hit before the following old-plugin tab rules
		add_rewrite_rule( '^search/([^/]+)/?$', 'index.php?s=$matches[1]', 'top' );
		
		// Add additional tags endpoint, to avoid being caught in old-plugins tab rules. See: https://meta.trac.wordpress.org/ticket/6819.
		add_rewrite_rule( '^tags/([^/]+)/?$', 'index.php?plugin_tags=$matches[1]', 'top' );

		// Add a rule for generated plugin icons. geopattern-icon/demo.svg | geopattern-icon/demo_abc123.svg
		add_rewrite_rule( '^geopattern-icon/([^/_]+)(_([a-f0-9]{6}))?\.svg$', 'index.php?name=$matches[1]&geopattern_icon=$matches[3]', 'top' );

		// Handle plugin admin requests
		add_rewrite_rule( '^([^/]+)/advanced/?$', 'index.php?name=$matches[1]&plugin_advanced=1', 'top' );

		// Handle the old plugin tabs URLs.
		add_rewrite_rule( '^([^/]+)/(installation|faq|screenshots|changelog|stats|developers|other_notes)/?$', 'index.php?redirect_plugin=$matches[1]&redirect_plugin_tab=$matches[2]', 'top' );

		// Handle content for broken clients that send #'s to the server
		add_rewrite_rule( '^([^/]+)/\#(.*)/?$', 'index.php?name=$matches[1]', 'top' );

		// If changing capabilities around, uncomment this.
		// Capabilities::add_roles();

		// Remove the /admin$ redirect to wp-admin
		remove_action( 'template_redirect', 'wp_redirect_admin_locations', 1000 );

		// Disable feeds
		remove_action( 'wp_head', 'feed_links', 2 );
		remove_action( 'wp_head', 'feed_links_extra', 3 );

		add_filter( 'get_term', array( __NAMESPACE__ . '\I18n', 'translate_term' ) );
		add_filter( 'the_content', array( $this, 'translate_post_content' ), 1, 2 );
		add_filter( 'the_content', array( $this, 'strip_section_comments' ), 8, 2 );
		remove_filter( 'the_content', 'do_shortcode', 11 );
		add_filter( 'the_content', array( $this, 'do_shortcodes' ), 11, 2 );
		add_filter( 'the_title', array( $this, 'translate_post_title' ), 1, 2 );
		add_filter( 'single_post_title', array( $this, 'translate_post_title' ), 1, 2 );
		add_filter( 'get_the_excerpt', array( $this, 'translate_post_excerpt' ), 1, 2 );

	}

	/**
	 * Register the Shortcodes used within the content.
	 */
	public function register_shortcodes() {
		add_shortcode( 'wporg-plugins-developers', array( __NAMESPACE__ . '\Shortcodes\Developers', 'display' ) );
		add_shortcode( 'wporg-plugin-upload', array( __NAMESPACE__ . '\Shortcodes\Upload', 'display' ) );
		add_shortcode( 'wporg-plugins-screenshots', array( __NAMESPACE__ . '\Shortcodes\Screenshots', 'display' ) );
		add_shortcode( 'wporg-plugins-reviews', array( __NAMESPACE__ . '\Shortcodes\Reviews', 'display' ) );
		add_shortcode( 'readme-validator', array( __NAMESPACE__ . '\Shortcodes\Readme_Validator', 'display' ) );
		add_shortcode( 'block-validator', array( __NAMESPACE__ . '\Shortcodes\Block_Validator', 'display' ) );

		add_shortcode( Shortcodes\Release_Confirmation::SHORTCODE, array( __NAMESPACE__ . '\Shortcodes\Release_Confirmation', 'display' ) );
		add_action( 'template_redirect', array( __NAMESPACE__ . '\Shortcodes\Release_Confirmation', 'template_redirect' ) );

		add_filter( 'wp_resource_hints', array( __NAMESPACE__ . '\Shortcodes\Screenshots', 'add_resource_hints' ), 10, 2 );
	}

	/**
	 * deregister any shortcodes which we haven't explicitly allowed.
	 */
	public function remove_other_shortcodes() {
		global $shortcode_tags;
		$allowed_shortcodes = array(
			'youtube',
			'vimeo',
			'wporg-plugins-developers',
			'wporg-plugin-upload',
			'wporg-plugins-screenshots',
			'wporg-plugins-reviews',
			'readme-validator',
			'block-validator',
			'release-confirmation',
		);

		$not_allowed_shortcodes = array_diff( array_keys( $shortcode_tags ), $allowed_shortcodes );
		foreach ( $not_allowed_shortcodes as $tag ) {
			remove_shortcode( $tag );
		}

		// remove special embed shortcode handling
		remove_filter( 'the_content', array( $GLOBALS['wp_embed'], 'run_shortcode' ), 8 );
	}

	/**
	 *  Register the Widgets used plugin detail pages.
	 */
	public function register_widgets() {
		register_widget( __NAMESPACE__ . '\Widgets\Donate' );
		register_widget( __NAMESPACE__ . '\Widgets\Meta' );
		register_widget( __NAMESPACE__ . '\Widgets\Support' );
		register_widget( __NAMESPACE__ . '\Widgets\Committers' );
		register_widget( __NAMESPACE__ . '\Widgets\Contributors' );
		register_widget( __NAMESPACE__ . '\Widgets\Support_Reps' );
		register_widget( __NAMESPACE__ . '\Widgets\Adopt_Me' );
		register_widget( __NAMESPACE__ . '\Widgets\Categorization' );
	}

	/**
	 * Upon plugin activation, set up the current site for acting
	 * as the plugin directory.
	 *
	 * Setting up the site requires setting up the theme and proper
	 * rewrite permastructs.
	 *
	 * @global \WP_Rewrite $wp_rewrite WordPress rewrite component.
	 */
	public function activate() {
		global $wp_rewrite;

		// Setup the environment.
		$this->init();

		// %postname% is required.
		$wp_rewrite->set_permalink_structure( '/%postname%/' );

		// /tags/ & /category/ shouldn't conflict
		$wp_rewrite->set_tag_base( '/post-tags' );
		$wp_rewrite->set_category_base( '/post-categories' );

		// Add our custom capabilitie and roles.
		Capabilities::add_roles();

		// We require the WordPress.org Ratings plugin also be active.
		if ( ! is_plugin_active( 'wporg-ratings/wporg-ratings.php' ) ) {
			activate_plugin( 'wporg-ratings/wporg-ratings.php' );
		}

		/**
		 * Enable the WordPress.org Plugin Repo Theme.
		 *
		 * @var \WP_Theme $theme
		 */
		foreach ( wp_get_themes() as $theme ) {
			if ( $theme->get( 'Name' ) === 'WordPress.org Plugins 2024' ) {
				switch_theme( $theme->get_stylesheet() );
				break;
			}
		}

		flush_rewrite_rules();

		do_action( 'wporg_plugins_activation' );
	}

	/**
	 * Clean up options & rewrite rules after plugin deactivation.
	 */
	public function deactivate() {
		flush_rewrite_rules();

		do_action( 'wporg_plugins_deactivation' );
	}

	/**
	 * Filter the permalink for the Plugins to be /plugin-name/.
	 *
	 * @param string   $link The generated permalink.
	 * @param \WP_Post $post The Plugin post object.
	 * @return string
	 */
	public function filter_post_type_link( $link, $post ) {
		if ( 'plugin' !== $post->post_type ) {
			return $link;
		}

		return trailingslashit( home_url( $post->post_name ) );
	}

	/**
	 * Filter the permalink for terms to be more useful.
	 *
	 * @param string   $term_link The generated term link.
	 * @param \WP_Term $term      The term the link is for.
	 * @return string|false
	 */
	public function filter_term_link( $term_link, $term ) {
		if ( 'plugin_business_model' == $term->taxonomy ) {
			return false;
		}

		if ( 'plugin_built_for' == $term->taxonomy ) {
			// Term slug = Post Slug = /%postname%/
			return trailingslashit( home_url( $term->slug ) );
		}

		// browse/%
		if ( 'plugin_section' == $term->taxonomy && 'favorites' == $term->slug ) {
			return trailingslashit( home_url( 'browse/favorites/' . get_query_var( 'favorites_user' ) ) );
		} elseif ( 'plugin_section' == $term->taxonomy ) {
			return trailingslashit( home_url( 'browse/' . $term->slug ) );
		}

		// author/%
		if ( 'plugin_contributors' == $term->taxonomy ) {
			return trailingslashit( home_url( 'author/' . $term->slug ) );
		}

		return $term_link;
	}

	/**
	 * Filter content to make links rel="nofollow ugc" on plugin pages only
	 *
	 * @param string $content    The content.
	 * @return string
	 */
	public function filter_rel_nofollow_ugc( $content ) {
		if ( get_post_type() == 'plugin' ) {
			// regex copied from wp_rel_ugc(). Not calling that function because it messes with slashes.
			$content = preg_replace_callback(
				'|<a (.+?)>|i',
				function( $matches ) {
						return wp_rel_callback( $matches, 'nofollow ugc' );
				},
				$content
			);
		}

		return $content;
	}

	/**
	 * @param \WP_Query $wp_query The WordPress Query object.
	 */
	public function pre_get_posts( $wp_query ) {
		if ( is_admin() ) {
			return;
		}

		// Unless otherwise specified, we start off by querying for publish'd plugins.
		if ( empty( $wp_query->query_vars['pagename'] ) && ( empty( $wp_query->query_vars['post_type'] ) || 'post' == $wp_query->query_vars['post_type'] ) ) {
			$wp_query->query_vars['post_type']   = array( 'plugin' );
			$wp_query->query_vars['post_status'] = array( 'publish' );

			// Support queries for `?p=...` for pages, as it's used as the shortlink.
			if ( ! empty( $wp_query->query_vars['p'] ) ) {
				$wp_query->query_vars['post_type'][] = 'page';
			}
		}

		// If it's a query explicitely for non-plugin-related content, bail.
		if (
			! empty( $wp_query->query_vars['post_type'] ) &&
			'plugin' !== $wp_query->query_vars['post_type'] &&
			! in_array( 'plugin', (array) $wp_query->query_vars['post_type'], true )
		) {
			return;
		}

		// By default, if no query is made, we're querying /browse/featured/
		if ( empty( $wp_query->query ) ) {
			$wp_query->query_vars['browse'] = 'featured';
		}

		// For any invalid values passed to browse, set it to featured instead
		if (
			! empty ( $wp_query->query['browse'] ) &&
			! in_array( $wp_query->query['browse'], array( 'featured', 'popular', 'beta', 'blocks', 'block', 'new', 'favorites', 'adopt-me', 'updated', 'preview', 'dashboard-widgets' ) )
		) {
			 $wp_query->query['browse']      = 'featured';
			 $wp_query->query_vars['browse'] = 'featured';
		}

		// Set up custom queries for the /browse/ URLs
		switch ( $wp_query->get( 'browse' ) ) {
			case 'featured':
				$wp_query->query_vars['orderby'] ??= 'RAND(' . gmdate( 'Ymd' ) . ')';
				break;

			case 'beta':
				$wp_query->query_vars['orderby'] ??= 'last_updated';

				// Limit the Beta tab to plugins updated within 12 months.
				$meta_query                = $wp_query->get( 'meta_query' ) ?: [];
				$meta_query['updated-12m'] = [
					'key'     => 'last_updated',
					'value'   => gmdate( 'Y-m-d H:i:s', time() - YEAR_IN_SECONDS ),
					'compare' => '>',
				];
				$wp_query->set( 'meta_query', $meta_query );

				break;

			case 'preview':
				$wp_query->query_vars['orderby'] ??= 'last_updated';

				// Limit the Beta tab to plugins updated within 12 months.
				$meta_query                = $wp_query->get( 'meta_query' ) ?: [];
				$meta_query['live-preview'] = [
					'key'     => '_public_preview',
					'value'   => '1',
					'compare' => '=',
				];
				$wp_query->set( 'meta_query', $meta_query );

				break;

			case 'favorites':
				$favorites_user = wp_get_current_user();
				if ( ! empty( $wp_query->query_vars['favorites_user'] ) ) {
					$favorites_user = $wp_query->query_vars['favorites_user'];
				} elseif ( ! empty( $_GET['favorites_user'] ) ) {
					$favorites_user = $_GET['favorites_user'];
				}

				if ( ! $favorites_user instanceof \WP_User ) {
					$favorites_user = get_user_by( 'slug', $favorites_user );
				}

				if ( $favorites_user ) {
					$wp_query->query_vars['favorites_user'] = $favorites_user->user_nicename;
					$wp_query->query_vars['post_name__in']  = get_user_meta( $favorites_user->ID, 'plugin_favorites', true );

					$wp_query->query_vars['orderby'] ??= 'post_title';
					$wp_query->query_vars['order']   ??= 'ASC';
				}

				if ( ! $favorites_user || ! $wp_query->query_vars['post_name__in'] ) {
					$wp_query->query_vars['p'] = -1;
				}
				break;

			case 'updated':
				$wp_query->query_vars['orderby'] ??= 'last_updated';
				break;

			case 'block':
			case 'new':
				$wp_query->query_vars['orderby'] ??= 'post_date';
				break;
		}

		// For /browse/ requests, we conditionally need to avoid querying the taxonomy for most views (as it's handled in code above)
		if ( isset( $wp_query->query['browse'] ) && ! in_array( $wp_query->query['browse'], array( 'beta', 'blocks', 'block', 'featured', 'adopt-me' ) ) ) {
			unset( $wp_query->query_vars['browse'] );

			add_filter( 'the_posts', function( $posts, $wp_query ) {

				// Fix the queried object for the archive view.
				if ( ! $wp_query->queried_object && isset( $wp_query->query['browse'] ) ) {
					$wp_query->query_vars['browse'] = $wp_query->query['browse'];
					$wp_query->queried_object       = get_term_by( 'slug', $wp_query->query['browse'], 'plugin_section' );
				}

				return $posts;
			}, 10, 2 );
		}

		// Holds a truthful value when viewing an author archive for the current user, or a plugin reviewer viewing an author archive
		$viewing_own_author_archive = false;

		// Author Archives need to be created
		if ( $wp_query->is_main_query() && $wp_query->is_author() ) {
			$user = false;
			if ( isset( $wp_query->query['author_name'] ) ) {
				$user = $wp_query->query['author_name'];
			} elseif ( ! empty( $wp_query->query['author'] ) ) {
				$user = get_user_by( 'id', $wp_query->query['author'] );
				if ( $user ) {
					$user = $user->user_nicename;
				}
			}

			$viewing_own_author_archive = is_user_logged_in() && $user && ( current_user_can( 'plugin_review' ) || 0 === strcasecmp( $user, wp_get_current_user()->user_nicename ) );

			// Author archives by default list plugins you're a contributor on.
			$wp_query->query_vars['tax_query']['author'] = array(
				array(
					'taxonomy' => 'plugin_contributors',
					'field'    => 'slug',
					'terms'    => $user,
				),
				'relation' => 'OR',
			);

			// Author archives for self include plugins you're a committer on, not just publically a contributor
			// Plugin Reviewers also see plugins you're a committer on here.
			if ( $viewing_own_author_archive ) {
				$wp_query->query_vars['tax_query']['author'][] = array(
					'taxonomy' => 'plugin_committers',
					'field'    => 'slug',
					'terms'    => $user,
				);
			}

			$wp_query->query_vars['orderby'] ??= 'post_title';
			$wp_query->query_vars['order']   ??= 'ASC';

			// Treat it as a taxonomy query now, not the author archive.
			$wp_query->is_author = false;
			$wp_query->is_tax    = true;

			unset( $wp_query->query_vars['author_name'], $wp_query->query_vars['author'] );
		}

		// For singular requests, or self-author profile requests allow restricted post_status items to show on the front-end.
		if ( $wp_query->is_main_query() && ( $viewing_own_author_archive || is_user_logged_in() && ! empty( $wp_query->query_vars['name'] ) ) ) {

			$wp_query->query_vars['post_status'] = array( 'approved', 'publish', 'closed', 'disabled' );

			add_filter( 'posts_results', function( $posts, $this_wp_query ) use ( $wp_query ) {
				if ( $this_wp_query != $wp_query ) {
					return $posts;
				}

				// Published, closed, or disabled plugins shouldn't be affected by cap checks.
				$restricted_access_statii = array_diff( $wp_query->query_vars['post_status'], array( 'publish', 'closed', 'disabled' ) );

				foreach ( $posts as $i => $post ) {
					// If the plugin is not in the restricted statuses list, show it
					if ( 'plugin' != $post->post_type || ! in_array( $post->post_status, $restricted_access_statii, true ) ) {
						continue;
					}

					// If the current user can view the plugin admin, show it
					if ( current_user_can( 'plugin_admin_view', $post ) ) {
						continue;
					}

					// Else hide it.
					unset( $posts[ $i ] );
				}

				return $posts;
			}, 10, 2 );
		}

		// Allow anyone to view a closed plugin directly from its page. It won't show in search results or lists.
		if ( $wp_query->is_main_query() && ! empty( $wp_query->query_vars['name'] ) && ! empty( $wp_query->query_vars['post_status'] ) ) {
			$wp_query->query_vars['post_status']   = (array) $wp_query->query_vars['post_status'];
			$wp_query->query_vars['post_status'][] = 'closed';
			$wp_query->query_vars['post_status'][] = 'disabled';
			$wp_query->query_vars['post_status']   = array_unique( $wp_query->query_vars['post_status'] );
		}

		// Sanitize / cleanup the search query a little bit.
		if ( $wp_query->is_search() ) {
			$s = wp_unslash( $wp_query->get( 's' ) );
			$s = urldecode( $s );

			// If a URL-like request comes in, reduce to a slug
			if ( preg_match( '!^http.+/plugins/([^/]+)(/|$)!i', $s, $m ) ) {
				$s = $m[1];
			}

			// Jetpack Search has a limit, limit to 200char. This is intentionally using ASCII length + Multibyte substr.
			if ( strlen( $s ) > 200 ) {
				$s = mb_substr( $s, 0, 200 );
			}

			// Trim whitespace
			$s = trim( $s );

			// If we're searching for a phrase, only trim non-quotey+wordy characters.
			if ( str_starts_with( $s, '"' ) || str_starts_with( $s, "'" ) ) {
				$s = preg_replace( '!(\s*[^\'"\w]+)$!iu', '', $s );
			} else {
				// If we're searching for a word, trim all non-wordy characters.
				$s = preg_replace( '!(\s*\W+)$!iu', '', $s );
			}

			$wp_query->set( 's', wp_slash( $s ) );

			// If the search is in the block directory, require that.
			if ( $wp_query->get( 'block_search' ) ) {
				$wp_query->query_vars['tax_query']['plugin_section'][] = array(
					'taxonomy' => 'plugin_section',
					'field'    => 'slug',
					'terms'    => 'block',
				);
			}
		}

		// By default, all archives are sorted by active installs
		if ( $wp_query->is_archive() && ! $wp_query->is_search() && empty( $wp_query->query_vars['orderby'] ) ) {
			$wp_query->query_vars['orderby']  = 'active_installs';
		}

		// Adjust the rules for other sorts.
		// Support orderby={orderby}_{order}
		if ( isset( $wp_query->query_vars['orderby'] ) && is_string( $wp_query->query_vars['orderby'] ) ) {
			$orderby = $wp_query->query_vars['orderby'];
			if ( str_ends_with( $orderby, '_desc' ) ) {
				$wp_query->query_vars['order']   = 'DESC';
				$wp_query->query_vars['orderby'] = substr( $orderby, 0, -5 );
			} elseif ( str_ends_with( $orderby, '_asc' ) ) {
				$wp_query->query_vars['order']   = 'ASC';
				$wp_query->query_vars['orderby'] = substr( $orderby, 0, -4 );
			}
		}

		// The custom sorts.
		$orderby = $wp_query->query_vars['orderby'] ?? '';
		$order   = $wp_query->query_vars['order'] ?? 'DESC';
		switch( $orderby ) {
			case 'rating':
				// TODO: Round out the rating to be based on half-stars. A 4.95 rating vs a 5.00 appears the same, but sorts differently.
				$wp_query->query_vars['meta_query']['rating'] ??= [
					'key'     => 'rating',
					'type'    => 'DECIMAL(3,2)',
					'compare' => 'EXISTS',
				];
				$wp_query->query_vars['meta_query']['num_ratings'] ??= [
					'key'     => 'num_ratings',
					'type'    => 'UNSIGNED',
					'compare' => '>',
					'value'   => 0,
				];

				// Should be a multisort, with an additional `num_ratings`.
				$wp_query->query_vars['orderby']  = array(
					'rating'      => $order,
					'num_ratings' => $order,
				);

				break;

			case 'ratings':
				$wp_query->query_vars['orderby'] = 'num_ratings';
				// Fall through.
			case 'num_ratings':
				$wp_query->query_vars['meta_query']['num_ratings'] ??= [
					'key'     => 'num_ratings',
					'type'    => 'UNSIGNED',
					'compare' => '>',
					'value'   => 0,
				];
				break;

			case '_active_installs':
				$wp_query->query_vars['orderby']  = 'active_installs';
				// Fall through.
			case 'active_installs':
				$wp_query->query_vars['meta_query']['active_installs'] ??= [
					'key'     => '_active_installs',
					'type'    => 'UNSIGNED',
					'compare' => 'EXISTS'
				];
				break;

			case 'last_updated':
				$wp_query->query_vars['meta_query']['last_updated'] ??= [
					'key'     => 'last_updated',
					'type'    => 'DATETIME',
					'compare' => 'EXISTS',
				];
				break;

			case 'tested':
				$wp_query->query_vars['meta_query']['tested'] ??= [
					'key'     => 'tested',
					'type'    => 'DECIMAL(2,1)',
					'compare' => 'EXISTS',
				];
				break;

			case 'downloads':
				$wp_query->query_vars['meta_query']['downloads'] ??= [
					'key'     => 'downloads',
					'type'    => 'UNSIGNED',
					'compare' => 'EXISTS',
				];
				break;
		}
	}

	/**
	 * Filter to limit the total number of found posts in browse queries.
	 * Stops search crawlers from paginating through the entire DB.
	 */
	public function filter_found_posts( $found_posts, $wp_query ) {
		if ( isset( $wp_query->query['browse'] ) && is_array( $wp_query->query_vars['post_type'] ) && in_array( 'plugin', $wp_query->query_vars['post_type'] ) ) {
			return min( $found_posts, 99 * $wp_query->query_vars['posts_per_page'] ); // 99 pages
		}

		return $found_posts;
	}

	/**
	 * Adjust the login URL to point back to whatever part of the plugin directory we're
	 * currently looking at. This allows the redirect to come back to the same place
	 * instead of the main /support URL by default.
	 */
	public function fix_login_url( $login_url, $redirect, $force_reauth ) {
		// modify the redirect_to for the plugin directory to point to the current page
		if ( 0 === strpos( $_SERVER['REQUEST_URI'], '/plugins' ) ) {
			// Note that this is not normal because of the code in /mu-plugins/wporg-sso/class-wporg-sso.php.
			// The login_url function there expects the redirect_to as the first parameter passed into it instead of the second
			// Since we're changing this with a filter on login_url, then we have to change the login_url to the
			// place we want to redirect instead, and then let the SSO plugin do the rest.
			//
			// If the SSO code gets fixed, this will need to be modified.
			//
			// parse_url is used here to remove any additional query args from the REQUEST_URI before redirection
			// The SSO code handles the urlencoding of the redirect_to parameter
			$url_parts       = parse_url( set_url_scheme( 'https://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI'] ) );
			$constructed_url = $url_parts['scheme'] . '://' . $url_parts['host'] . ( isset( $url_parts['path'] ) ? $url_parts['path'] : '' );

			if ( class_exists( 'WPOrg_SSO' ) ) {
				$login_url = $constructed_url;
			} else {
				$login_url = add_query_arg( 'redirect_to', urlencode( $constructed_url ), $login_url );
			}
		}
		return $login_url;
	}

	/**
	 * Returns the requested page's content, translated.
	 *
	 * @param string $content Post content.
	 * @param string $section Optional. Which readme section to translate.
	 * @param int    $post_id Optional. Post ID. Default: 0.
	 * @return string
	 */
	public function translate_post_content( $content, $section = null, $post_id = 0 ) {
		if ( is_null( $section ) ) {
			return $content;
		}

		$post = get_post( $post_id );

		// Only translate Plugin post objects.
		if ( $post && 'plugin' === $post->post_type ) {
			return Plugin_I18n::instance()->translate( $section, $content, [ 'post_id' => $post_id ] );
		}

		return $content;
	}

	/**
	 * Drops HTML comments from a readme section, as the readme parser does, before blocks are parsed.
	 *
	 * @param string $content Post content.
	 * @param string $section Optional. Which readme section is being rendered.
	 * @return string
	 */
	public function strip_section_comments( $content, $section = null ) {
		if ( is_null( $section ) ) {
			return $content;
		}

		// Scanned, as a pattern fails on a very long comment.
		$kept  = '';
		$from  = 0;
		$start = strpos( $content, '<!--' );

		while ( false !== $start ) {
			$kept .= substr( $content, $from, $start - $from );
			$end   = strpos( $content, '-->', $start + 4 );
			$from  = false === $end ? strlen( $content ) : $end + 3;
			$start = strpos( $content, '<!--', $from );
		}

		// The text around a removed comment can form one, which stays as text.
		return str_replace( '<!--', '&lt;!--', $kept . substr( $content, $from ) );
	}

	/**
	 * Expands shortcodes, which in a readme section are only the video embeds.
	 *
	 * @param string $content Post content.
	 * @param string $section Optional. Which readme section is being rendered.
	 * @return string
	 */
	public function do_shortcodes( $content, $section = null ) {
		if ( is_null( $section ) ) {
			return do_shortcode( $content );
		}

		// A section the directory supplies also gets the shortcode that renders it.
		$allowed = array( 'youtube', 'vimeo', self::SECTION_SHORTCODES[ $section ] ?? '' );

		$keep_as_text = static function ( $output, $tag, $attr, $m ) use ( $allowed ) {
			return in_array( $tag, $allowed, true ) ? $output : $m[0];
		};

		add_filter( 'pre_do_shortcode_tag', $keep_as_text, 10, 4 );
		try {
			return do_shortcode( $content );
		} finally {
			remove_filter( 'pre_do_shortcode_tag', $keep_as_text );
		}
	}

	/**
	 * Returns the requested page's title, translated.
	 *
	 * @param string $title
	 * @param int    $post_id
	 * @return string
	 */
	public function translate_post_title( $title, $post_id = null ) {
		$post = get_post( $post_id );

		// Only translate Plugin post objects.
		if ( $post && $post->post_type === 'plugin' ) {
			return Plugin_I18n::instance()->translate( 'title', $title, [ 'post_id' => $post ] );
		}

		return $title;
	}

	/**
	 * Returns the requested page's excerpt, translated.
	 *
	 * @param string       $excerpt
	 * @param int|\WP_Post $post
	 * @return string
	 */
	public function translate_post_excerpt( $excerpt, $post ) {
		$post = get_post( $post );

		// Only translate Plugin post objects.
		if ( $post && $post->post_type === 'plugin' ) {
			return Plugin_I18n::instance()->translate( 'excerpt', $excerpt, [ 'post_id' => $post ] );
		}

		return $excerpt;
	}

	/**
	 * Fetch all translated content for a given post, and push it into postmeta.
	 *
	 * @param int|string|WP_Post $plugin Plugin to update.
	 * @param int $min_translated Translations below this % threshold will not be synced to meta, to save space.
	 * @return array
	 */
	public function sync_all_translations_to_meta( $plugin, $min_translated = 40, $skip_pfx = array( 'en_' ) ) {

		$locales_to_sync = array();
		$post            = self::get_plugin_post( $plugin );
		if ( $post ) {
			$project = 'stable-readme';
			if ( ! $post->stable_tag || 'trunk' === $post->stable_tag ) {
				$project = 'dev-readme';
			}

			$translations = Plugin_I18n::instance()->find_all_translations_for_plugin( $post->post_name, $project, $min_translated ); // at least $min_translated % translated
			if ( $translations ) {
				// Eliminate translations that start with unwanted prefixes, so we don't waste space on near-duplicates like en_AU, en_CA etc.
				foreach ( $translations as $i => $_locale ) {
					foreach ( $skip_pfx as $pfx ) {
						if ( substr( $_locale, 0, strlen( $pfx ) ) === $pfx ) {
							unset( $translations[ $i ] );
						}
					}
				}
				$locales_to_sync = array_unique( $translations );
			}
		}

		if ( count( $locales_to_sync ) > 0 ) {
			foreach ( $locales_to_sync as $locale ) {
				$this->sync_translation_to_meta( $post->ID, $locale );
			}
		}

		return $locales_to_sync;
	}

	/**
	 * Fetch translated content for a given post and locale, and push it into postmeta.
	 *
	 * @param int    $post_id    Post ID to update.
	 * @param string $locale  Locale to translate.
	 */
	public function sync_translation_to_meta( $post_id, $locale ) {
		// Keep track of the original untranslated strings
		$orig_title   = get_the_title( $post_id );
		$orig_excerpt = get_the_excerpt( $post_id );
		$orig_content = get_post_field( 'post_content', $post_id );

		// Update postmeta values for the translated title, excerpt, and content, if they are available and different from the originals.
		// There is a bug here, in that no attempt is made to remove old meta values for translations that do not have new translations.
		$the_title = Plugin_I18n::instance()->translate( 'title', $orig_title, [ 'post_id' => $post_id, 'locale' => $locale ] );
		if ( $the_title && $the_title != $orig_title ) {
			update_post_meta( $post_id, 'title_' . $locale, $the_title );
		}

		$the_excerpt =  Plugin_I18n::instance()->translate( 'excerpt', $orig_excerpt, [ 'post_id' => $post_id, 'locale' => $locale ] );
		if ( $the_excerpt && $the_excerpt != $orig_excerpt ) {
			update_post_meta( $post_id, 'excerpt_' . $locale, $the_excerpt );
		}

		// Split up the content to translate it in sections.
		$the_content = array();
		$sections    = $this->split_post_content_into_pages( $orig_content );
		foreach ( $sections as $section => $section_content ) {
			$translated_section = Plugin_I18n::instance()->translate( $section, $section_content, [ 'post_id' => $post_id, 'locale' => $locale ] );
			if ( $translated_section && $translated_section != $section_content ) {
				// ES expects the section delimiters to still be present
				$the_content[ $section ] = "<!--section={$section}-->\n" . $translated_section;
			}
		}

		if ( ! empty( $the_content ) ) {
			update_post_meta( $post_id, 'content_' . $locale, implode( $the_content ) );
		}

		// Translate Block Titles. A bit more complicated as there's multiple postmeta values.
		$existing_translated_titles = array_unique( get_post_meta( $post_id, 'block_title_' . $locale ) );
		foreach ( array_unique( get_post_meta( $post_id, 'block_title' ) ) as $block_title ) {
			$translated_title = Plugin_I18n::instance()->translate( 'block_title:' . md5( $block_title ), $block_title, [ 'post_id' => $post_id, 'locale' => $locale ] );

			if ( $translated_title == $block_title ) {
				continue;
			}

			if ( false !== ( $pos = array_search( $translated_title, $existing_translated_titles, true ) ) ) {
				// If translation is meta'd, skip
				unset( $existing_translated_titles[ $pos ] );
			} else {
				// If tranlation is unknown, add it.
				add_post_meta( $post_id, 'block_title_' . $locale, $translated_title );
			}
		}
		// Delete any unknown translations.
		foreach ( $existing_translated_titles as $block_title ) {
			delete_post_meta( $post_id, 'block_title_' . $locale, $block_title );
		}
	}

	/**
	 * Filter for rest_api_allowed_post_types to enable JP syncing of the CPT
	 *
	 * @param array $allowed_post_types
	 * @return array
	 */
	public function filter_allowed_post_types( $allowed_post_types ) {
		$allowed_post_types[] = 'plugin';

		return $allowed_post_types;
	}

	/**
	 * Filters the available public query vars to add our custom parameters.
	 *
	 * @param array $vars Public query vars.
	 * @return array
	 */
	public function filter_query_vars( $vars ) {
		$vars[] = 'favorites_user';
		$vars[] = 'redirect_plugin';
		$vars[] = 'redirect_plugin_tab';
		$vars[] = 'plugin_advanced';
		$vars[] = 'geopattern_icon';
		$vars[] = 'block_search';

		// Remove support for any query vars the Plugin Directory doesn't support/need on the front-end.
		if ( ! is_admin() ) {
			$not_needed = [
				'm', 'w', 'year', 'monthnum', 'day', 'hour', 'minute', 'second',
				'posts', 'withcomments', 'withoutcomments', 'favicon', 'cpage',
				'search', 'exact', 'sentence', 'calendar', 'more', 'tb', 'pb',
				'attachment_id', 'subpost', 'subpost_id', 'preview',
				'post_format', 'cat', 'category_name', 'tag', // We use custom cats/tags.
			];

			$vars = array_diff( $vars, $not_needed );
		}

		return $vars;
	}

	/**
	 * Filters the term names for archive headers to be more useful.
	 *
	 * @param string $name The Term Name.
	 * @return string The Term Name.
	 */
	public function filter_single_term_title( $name ) {
		$term = get_queried_object();
		if ( ! $term || ! isset( $term->taxonomy ) ) {
			return $name;
		}

		switch ( $term->taxonomy ) {
			case 'plugin_section':
				if ( 'favorites' == $term->slug ) {
					$user = get_query_var( 'favorites_user' ) ?? $_GET['favorites_user'];
					$user = get_user_by( 'slug', $user );
					if ( $user && $user != wp_get_current_user() ) {
						$name = sprintf(
							__( 'Favorites: %s', 'wporg-plugins' ),
							esc_html( $user->display_name )
						);
					}
				}
				break;
			case 'plugin_contributors':
			case 'plugin_committers':
				$user = get_user_by( 'slug', $term->name );
				$name = $user ? $user->display_name : $name;
				break;
		}

		return $name;
	}

	/**
	 * Remove the prefix for the browse sections.
	 * These should display "Term" rather than "Browse: Term".
	 *
	 * @param string $prefix the prefix for the archive.
	 * @return string
	 */
	function filter_get_the_archive_title_prefix( $prefix ) {
		if ( is_tax( 'plugin_section' ) ) {
			$prefix = '';
		}

		return $prefix;
	}

	/**
	 * Filter for pre_update_option_jetpack_options to ensure CPT posts are seen as public and searchable by TP
	 *
	 * @param mixed $new_value
	 * @return mixed
	 */
	public function filter_jetpack_options( $new_value ) {
		if ( is_array( $new_value ) && array_key_exists( 'public', $new_value ) ) {
			$new_value['public'] = 1;
		}

		return $new_value;
	}

	/**
	 * Prevents Canonical redirecting to other plugins on 404's.
	 */
	function prevent_canonical_for_plugins() {
		if ( is_404() ) {
			remove_action( 'template_redirect', 'redirect_canonical' );
		}
	}

	/**
	 * Keeps Canonical from stripping a term slug that looks like a feed endpoint.
	 *
	 * On paginated archives, Core removes a trailing `feed`, `rss`, `rss2`, `rdf` or `atom`
	 * segment as if it were a feed, so `/tags/feed/page/2/` redirects to `/tags/page/2/`.
	 *
	 * @see https://core.trac.wordpress.org/ticket/46061
	 *
	 * @param string|false $redirect_url The redirect URL.
	 * @return string|false The redirect URL, or false to stay on the requested URL.
	 */
	public function keep_feed_like_term_slugs( $redirect_url ) {
		$term = get_queried_object();

		if (
			! $redirect_url ||
			! is_tax( 'plugin_tags' ) ||
			! ( $term instanceof \WP_Term ) ||
			! in_array( $term->slug, array( 'feed', 'rss', 'rss2', 'rdf', 'atom' ), true )
		) {
			return $redirect_url;
		}

		$term_link = get_term_link( $term );
		if ( is_wp_error( $term_link ) ) {
			return $redirect_url;
		}

		// Canonical keeps the request's scheme, which can differ from the home URL's.
		$term_link = set_url_scheme( $term_link, wp_parse_url( $redirect_url, PHP_URL_SCHEME ) );
		if ( str_starts_with( $redirect_url, $term_link ) ) {
			return $redirect_url;
		}

		// Only cancel the redirect that dropped the slug, e.g. to `/tags/page/2/`.
		$tag_base = trailingslashit( dirname( untrailingslashit( $term_link ) ) );
		if ( ! str_starts_with( $redirect_url, $tag_base ) ) {
			return $redirect_url;
		}

		return false;
	}

	/**
	 * Handles all the custom redirects needed in the Plugin Directory.
	 */
	function custom_redirects() {
		global $wp_query;

		// Handle a redirect for /$plugin/$tab_name/ to /$plugin/#$tab_name.
		if ( get_query_var( 'redirect_plugin' ) && get_query_var( 'redirect_plugin_tab' ) ) {
			// The old developer FAQ at /about/faq/ matches the plugin tab rule.
			if ( 'about' === get_query_var( 'redirect_plugin' ) && 'faq' === get_query_var( 'redirect_plugin_tab' ) ) {
				wp_safe_redirect( 'https://developer.wordpress.org/plugins/wordpress-org/plugin-developer-faq/', 301 );
				die();
			}

			wp_safe_redirect( site_url( get_query_var( 'redirect_plugin' ) . '/#' . get_query_var( 'redirect_plugin_tab' ) ), 301 );
			die();
		}

		// We've disabled WordPress's default 404 redirects, so we'll handle them ourselves.
		if ( is_404() ) {

			$path_prefix = wp_parse_url( home_url('/'), PHP_URL_PATH );
			$path        = substr( $_SERVER['REQUEST_URI'], strlen( $path_prefix ) );
			// [0] => example-plugin-name [1..] => random().
			$path        = explode( '/', trailingslashit( explode( '?', $path )[0] ) );
			$path_base   = $path[0];

			if ( 'tags' === $path_base ) {
				if ( isset( $path[1] ) && ! empty( $path[1] ) ) {
					wp_safe_redirect( home_url( '/search/' . urlencode( $path[1] ) . '/' ), 301 );
					die();
				} else {
					wp_safe_redirect( home_url( '/' ), 301 );
					die();
				}
			}

			// The about page is now over at /developers/.
			if ( 'about' === $path_base ) {
				if ( isset( $path[1] ) && 'add' == $path[1] ) {
					wp_safe_redirect( home_url( '/developers/add/' ), 301 );
				} elseif ( isset( $path[1] ) && 'validator' == $path[1] ) {
					wp_safe_redirect( home_url( '/developers/readme-validator/' ), 301 );
				} elseif ( isset( $path[1] ) && 'readme.txt' === $path[1] ) {
					wp_safe_redirect( home_url( '/readme.txt' ), 301 );
				} elseif ( isset( $path[1] ) && 'svn' === $path[1] ) {
					wp_safe_redirect( 'https://developer.wordpress.org/plugins/wordpress-org/how-to-use-subversion/', 301 );
				} else {
					wp_safe_redirect( home_url( '/developers/' ), 301 );
				}
				die();
			}

			// Browse 404s.
			if ( 'browse' === $path_base ) {
				wp_safe_redirect( home_url( '/' ), 301 );
				die();
			}

			// The readme.txt page.
			if ( 'readme.txt' === $path_base ) {
				status_header( 200 );
				header( 'Content-type: text/plain' );
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated markup: a text/plain readme and GeoPattern SVG, neither of which survives escaping.
				echo file_get_contents( __DIR__ . '/readme/readme.txt' );
				die();
			}

			// Handle any plugin redirects.
			if ( $path_base && ( $plugin = self::get_plugin_post( $path_base ) ) ) {
				$permalink = get_permalink( $plugin->ID );
				if ( parse_url( $permalink, PHP_URL_PATH ) != $_SERVER['REQUEST_URI'] ) {
					wp_safe_redirect( $permalink, 301 );
					die();
				}
			}

			// Otherwise, let's redirect to the search page.
			if ( isset( $path_base ) && ! empty( $path_base ) ) {
				wp_safe_redirect( home_url( '/search/' . urlencode( $path_base ) . '/' ), 301 );
				die();
			}
		}

		// Redirect mixed-case plugin names to the canonical location.
		if (
			get_query_var( 'name' ) && // A sanitized lowercase value is here
			is_singular() &&
			! empty( $wp_query->query['name'] ) && // The raw value is available here.
			get_query_var( 'name' ) != $wp_query->query['name']
		) {
			$url = get_permalink();
			if ( get_query_var( 'plugin_advanced' ) ) {
				$url .= 'advanced/';
			}

			wp_safe_redirect( $url, 301 );
			die();
		}

		// If it's an old search query, handle that too.
		if ( 'search.php' == get_query_var( 'name' ) && isset( $_GET['q'] ) ) {
			wp_safe_redirect( site_url( '/search/' . urlencode( wp_unslash( $_GET['q'] ) ) . '/' ), 301 );
			die();
		}

		// New-style search links.
		if ( get_query_var( 's' ) && isset( $_GET['s'] ) ) {
			$url        = site_url( '/search/' . urlencode( get_query_var( 's' ) ) . '/' );
			$query_vars = array_filter( $wp_query->query );

			// Don't need the search..
			unset( $query_vars['s'] );

			// Temporary: Disable sorts for search.
			unset( $query_vars['order'], $query_vars['orderby'] );

			if ( ! empty( $query_vars ) ) {
				$url = add_query_arg( $query_vars, $url );
			}

			wp_safe_redirect( $url, 301 );
			die();
		}

		// Empty search query.
		// This may occur due to WordPress's 1600 character search limit.
		if (
			'search' === get_query_var( 'name' ) ||
			( isset( $_GET['s'] ) && ! get_query_var( 's' ) ) ||
			( is_search() && 0 === strlen( get_query_var( 's' ) ) )
		) {
			wp_safe_redirect( site_url( '/' ), 301 );
			die();
		}

		// Paginated front page.
		if ( is_front_page() && is_paged() ) {
			$GLOBALS['wp_query']->set_404();
			status_header( 404 );
			return;
		}

		// Favorites should be a 200 response, even with no plugins.
		if ( 'favorites' === get_query_var( 'browse' ) ) {
			status_header( 200 );
		}

		// Disable feeds
		if ( is_feed() ) {
			if ( isset( $_GET['feed'] ) ) {
				wp_safe_redirect( esc_url_raw( remove_query_arg( 'feed' ) ), 301 );
				die();
			}

			set_query_var( 'feed', '' );

			if ( ! redirect_canonical() ) {
				// There exists no canonical location for this request according to `redirect_canonical()`.
				if ( get_query_var( 's' ) ) {
					wp_safe_redirect( home_url( '/search/' . get_query_var('s')  . '/' ), 301 );
				} else {
					// If all else fails, homepage.
					wp_safe_redirect( home_url( '/' ) );
				}
			}

			die();
		}

		if ( is_single() && isset( $_GET['preview'] ) && ( Template::is_preview_available() || Template::is_preview_available( null, 'edit' ) ) ) {
			if ( $preview_url = Template::preview_link() ) {
				wp_safe_redirect( $preview_url, 302 );
				die;
			}
		}

		if ( is_comment_feed() ) {
			wp_safe_redirect( 'https://wordpress.org/plugins/', 301 );
			die();
		}

	}

	/**
	 * Filter allowed_redirect_hosts to allow safe redirect to trusted hosts.
	 * @param array $hosts
	 */
	function filter_redirect_hosts( $hosts ) {
		$hosts[] = 'playground.wordpress.net';
		$hosts[] = 'developer.wordpress.org';

		return $hosts;
	}

	/**
	 * Output a SVG Geopattern for a given plugin.
	 */
	function geopattern_icon_route() {
		global $wp;

		if ( ! isset( $wp->query_vars['name'], $wp->query_vars['geopattern_icon'] ) ) {
			return;
		}

		$slug  = get_query_var( 'name' );
		$color = get_query_var( 'geopattern_icon' );

		$icon = new Plugin_Geopattern();
		$icon->setString( $slug );
		if ( strlen( $color ) === 6 && strspn( $color, 'abcdef0123456789' ) === 6 ) {
			$icon->setColor( '#' . $color );
		}

		status_header( 200 );
		header( 'Content-Type: image/svg+xml' );
		header( 'Cache-Control: public, max-age=' . YEAR_IN_SECONDS );
		header( 'Expires: ' . gmdate( 'D, d M Y H:i:s \G\M\T', time() + YEAR_IN_SECONDS ) );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated markup: a text/plain readme and GeoPattern SVG, neither of which survives escaping.
		echo $icon->toSVG();
		die();
	}

	/**
	 * The array of post types to be included in the sitemap.
	 *
	 * @param array $post_types List of included post types.
	 * @return array
	 */
	public function jetpack_sitemap_post_types( $post_types ) {
		$post_types[] = 'plugin';

		return $post_types;
	}

	/**
	 * Skip outdated plugins in Jetpack Sitemaps.
	 *
	 * @param bool $skip If this post should be excluded from Sitemaps.
	 * @param object $plugin_db_row A row from the wp_posts table.
	 * @return bool
	 */
	public function jetpack_sitemap_skip_post( $skip, $plugin_db_row ) {
		static $calls = 0;
		if ( $calls++ >= self::SITEMAP_BATCH_SIZE ) {
			// Clear some memory caches.
			$calls = 0;
			Tools::clear_memory_heavy_variables();
		}

		$this->load_sitemap_tested_values( $plugin_db_row );

		// Passing the row, and not its ID, saves loading the post again.
		add_filter( 'get_post_metadata', array( $this, 'sitemap_tested_value' ), 10, 3 );
		if ( Template::is_plugin_outdated( $plugin_db_row ) ) {
			$skip = true;
		}
		remove_filter( 'get_post_metadata', array( $this, 'sitemap_tested_value' ) );

		return $skip;
	}

	/**
	 * Load the 'tested' values of the next plugins, once the sitemap gets past the loaded ones.
	 *
	 * Jetpack goes through the plugins by ascending ID, so a lower ID means a new sitemap.
	 *
	 * @param object $plugin_db_row A row from the wp_posts table.
	 */
	private function load_sitemap_tested_values( $plugin_db_row ) {
		global $wpdb;

		if ( 'plugin' !== $plugin_db_row->post_type ) {
			return;
		}

		$id        = (int) $plugin_db_row->ID;
		$is_loaded = $id > $this->sitemap_last_id && $id <= array_key_last( $this->sitemap_tested );

		$this->sitemap_last_id = $id;
		if ( $is_loaded ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Loads one value for many plugins, get_post_meta() would load all of their meta.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, pm.meta_value
				FROM (
					SELECT ID FROM $wpdb->posts
					WHERE post_type = 'plugin' AND post_status = 'publish' AND ID >= %d
					ORDER BY ID
					LIMIT %d
				) p
				LEFT JOIN $wpdb->postmeta pm ON pm.post_id = p.ID AND pm.meta_key = 'tested'
				ORDER BY p.ID, pm.meta_id",
				$id,
				self::SITEMAP_BATCH_SIZE
			)
		);

		$this->sitemap_tested = array();
		foreach ( $rows as $row ) {
			// Like get_post_meta(), use the first value.
			$this->sitemap_tested[ (int) $row->ID ] ??= (string) $row->meta_value;
		}
	}

	/**
	 * Return the 'tested' value loaded for the sitemap, if there is one.
	 *
	 * @param mixed  $value    The value to return instead of the post's meta, null to look it up.
	 * @param int    $post_id  Post ID.
	 * @param string $meta_key Meta key.
	 * @return mixed
	 */
	public function sitemap_tested_value( $value, $post_id, $meta_key ) {
		if ( 'tested' === $meta_key && isset( $this->sitemap_tested[ $post_id ] ) ) {
			return $this->sitemap_tested[ $post_id ];
		}

		return $value;
	}

	/**
	 * Whitelists the oembed providers whitelist.
	 *
	 * Limited to providers that add video support to plugin readme files.
	 *
	 * @param array $providers An array of popular oEmbed providers.
	 * @return array
	 */
	public function oembed_whitelist( $providers ) {
		return array_filter( $providers, function ( $provider ) {
			$whitelist = array(
				'youtube.com',
				'vimeo.com',
				'wordpress.com',
				'wordpress.tv',
				'vine.co',
				'soundcloud.com',
				'instagram.com',
				'mixcloud.com',
				'cloudup.com',
			);

			foreach ( $whitelist as $url ) {
				if ( false !== strpos( $provider[0], $url ) ) {
					return true;
				}
			}

			return false;
		} );
	}

	/**
	 * Returns an array of pages based on section comments in the content.
	 *
	 * @param string $content
	 * @return array
	 */
	public function split_post_content_into_pages( $content ) {
		$_pages        = preg_split( '#<!--section=(.+?)-->#', ltrim( $content ), - 1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$content_pages = array_map(
			static function ( $shortcode ) {
				return "[{$shortcode}]";
			},
			self::SECTION_SHORTCODES
		);

		for ( $i = 0; $i < count( $_pages ); $i += 2 ) {

			// Don't overwrite existing tabs.
			if ( ! isset( $content_pages[ $_pages[ $i ] ] ) ) {
				$content_pages[ $_pages[ $i ] ] = $_pages[ $i + 1 ] ?? '';
			}
		}

		return $content_pages;
	}

	/**
	 * Get a list of all Plugin Releases.
	 */
	public static function get_releases( $plugin ) {
		$plugin   = self::get_plugin_post( $plugin );
		$releases = get_post_meta( $plugin->ID, 'releases', true );

		// Data doesn't exist yet? Lets fill it out.
		if ( false === $releases || ! is_array( $releases ) ) {
			$releases = self::prefill_releases_meta( $plugin );
		}

		/**
		 * If confirmations weren't required, claim that the ZIPs were built.
		 *
		 * This is needed for data pre-[12816].
		 * @see https://meta.trac.wordpress.org/changeset/12816
		 */
		foreach ( $releases as &$release ) {
			if ( ! $release['confirmations_required'] && ! $release['zips_built'] ) {
				$release['zips_built'] = true;
			}
		}

		return $releases;
	}

	/**
	 * Prefill the releases meta items for a plugin.
	 *
	 * @param \WP_Post $plugin Plugin post object.
	 * @return array
	 */
	public static function prefill_releases_meta( $plugin ) {
		if ( ! $plugin->releases ) {
			update_post_meta( $plugin->ID, 'releases', [] );
		}

		$tags = get_post_meta( $plugin->ID, 'tags', true );
		if ( $tags ) {
			foreach ( $tags as $tag_version => $tag ) {
				self::add_release( $plugin, [
					'date'                   => strtotime( $tag['date'] ),
					'tag'                    => $tag['tag'],
					'version'                => $tag_version,
					'committer'              => [ $tag['author'] ],
					'zips_built'             => true, // Old release, assume they were built.
					'confirmations_required' => 0,    // Old release, assume it's released.
				] );
			}
		} else {
			// Pull from SVN directly.
			$svn_tags = Tools\SVN::ls( "https://plugins.svn.wordpress.org/{$plugin->post_name}/tags/", true ) ?: [];
			foreach ( $svn_tags as $entry ) {
				// Discard files
				if ( 'dir' !== $entry['kind'] ) {
					continue;
				}

				$tag = $entry['filename'];

				// Prefix the 0 for plugin versions like 0.1
				if ( '.' == substr( $tag, 0, 1 ) ) {
					$tag = "0{$tag}";
				}

				self::add_release( $plugin, [
					'date'                   => strtotime( $entry['date'] ),
					'tag'                    => $entry['filename'],
					'version'                => $tag,
					'committer'              => [ $entry['author'] ],
					'zips_built'             => true, // Old release, assume they were built.
					'confirmations_required' => 0,    // Old release, assume it's released.
				] );
			}
		}

		return get_post_meta( $plugin->ID, 'releases', true ) ?: [];
	}

	/**
	 * Fetch a specific release of the plugin, by tag.
	 *
	 * @param string $plugin Plugin slug.
	 * @param string $tag    Plugin version / Release tag.
	 * @return array|bool
	 */
	public static function get_release( $plugin, $tag ) {
		$releases = self::get_releases( $plugin );

		// Match the exact tag; '1.4' and '1.40' are distinct releases, not a numeric match.
		foreach ( $releases as $release ) {
			if ( isset( $release['tag'] ) && (string) $release['tag'] === (string) $tag ) {
				return $release;
			}
		}

		// Look for the tag as a trunk version.
		$filtered = wp_list_filter( $releases, [ 'tag' => "trunk@{$tag}", 'version' => $tag ] );
		if ( $filtered ) {
			return array_shift( $filtered );
		}

		return false;
	}

	/**
	 * Add a Plugin Release to the internal storage.
	 *
	 * @param string $plugin Plugin slug.
	 * @param array  $data   Release data.
	 * @return bool
	 */
	public static function add_release( $plugin, $data ) {
		if ( ! isset( $data['tag'] ) ) {
			return false;
		}

		// PHP coerces numeric-string array keys to integers; release tags are strings.
		$data['tag'] = (string) $data['tag'];

		$plugin = self::get_plugin_post( $plugin );

		$releases = self::get_releases( $plugin );

		// Strict match only: get_release()'s loose lookup ('1.4' == '1.40') could merge onto the wrong release. Only one release can exist in any given tag.
		$release = false;
		foreach ( $releases as $i => $r ) {
			if ( isset( $r['tag'] ) && (string) $r['tag'] === $data['tag'] ) {
				$release = $release ?: $r;
				unset( $releases[ $i ] );
			}
		}

		// Unconfirmed-state defaults, shared by fresh releases and resets so the two can't drift apart.
		$confirmation_defaults = [
			// Assume zips built if no release confirmation.
			'zips_built'               => ! $plugin->release_confirmation,
			'zips_built_from_revision' => 0,
			'confirmations'            => [],
			// Confirmed by default if no release confirmation.
			'confirmed'                => ! $plugin->release_confirmation,
			'confirmations_required'   => (int) $plugin->release_confirmation,
		];

		$release = $release ?: $confirmation_defaults + [
			'date'          => time(),
			'tag'           => '',
			'version'       => '',
			'committer'     => [],
			'revision'      => [],
			// Captures the release cooldown active at creation time so future filter/constant
			// changes don't retroactively affect in-flight releases. Reviewers force-release
			// by overriding this to 0 — see API_Update_Updater::force_release().
			'release_delay' => get_release_cooldown_delay( $plugin->post_name ),
		];

		// Fill the $release with the newish data. This could/should use wp_parse_args()?
		foreach ( $data as $k => $v ) {
			if ( isset( $release[ $k ] ) && is_array( $release[ $k ] ) ) {
				$release[ $k ] = array_unique( array_merge( $release[ $k ], $v ) );
			} else {
				$release[ $k ] = $v;
			}
		}

		// Re-open a served release for fresh approval, clearing the old confirmation set the merge above can't. See Import::import_from_svn().
		if ( ! empty( $data['reset_confirmation'] ) ) {
			$release = array_merge( $release, $confirmation_defaults );

			// Re-opened code is new: re-arm the cooldown (dropping any force-release bypass) and resurface by date.
			$release['release_delay'] = get_release_cooldown_delay( $plugin->post_name );
			$release['date']          = time();

			// A prior discard is stale once the code changes: fully re-open so it can be confirmed.
			unset( $release['discarded'] );
		}
		unset( $release['reset_confirmation'] );

		// A discard voids approvals; clear them so undo_discard_release() can't restore stale confirmations.
		if ( ! empty( $data['discarded'] ) ) {
			$release['confirmations'] = [];
		}

		/*
		 * Allow a discarded release to be reset.
		 * See API\Routes\Plugin_Release_Confirmation::undo_discard_release()
		 */
		if ( isset( $data['undo-discard'] ) && ! empty( $release['discarded'] ) && empty( $data['discarded'] ) ) {
			unset( $release['discarded'] );
		}

		/*
		 * Clear a release block so the release can be served.
		 * See Jobs\API_Update_Updater::force_release().
		 */
		if ( ! empty( $data['unblock'] ) ) {
			unset( $release['release_block'] );
		}
		unset( $release['unblock'] );

		// Add this release in
		$releases[] = $release;

		// Sort releases most recent first.
		uasort( $releases, function( $a, $b ) {
			return $b['date'] <=> $a['date'];
		} );

		return update_post_meta( $plugin->ID, 'releases', $releases );
	}

	/**
	 * Mark built ZIPs as such on their release records.
	 *
	 * @param string|\WP_Post $plugin         Plugin slug or post object.
	 * @param array|false     $built_versions Map of built version => SVN revision, as returned by Zip\Builder::build().
	 * @return void
	 */
	public static function mark_zips_built( $plugin, $built_versions ) {
		if ( ! is_array( $built_versions ) ) {
			return;
		}

		foreach ( $built_versions as $tag => $revision ) {
			// Trunk has no release record.
			if ( 'trunk' === $tag ) {
				continue;
			}

			self::add_release(
				$plugin,
				[
					'tag'                      => $tag,
					'zips_built'               => true,
					'zips_built_from_revision' => $revision,
				]
			);
		}
	}

	/**
	 * Remove a Plugin Release from the internal storage.
	 *
	 * @param string $plugin Plugin slug.
	 * @param string $tag    Release tag.
	 * @return bool
	 */
	public static function remove_release( $plugin, $tag ) {
		$result   = false;
		$plugin   = self::get_plugin_post( $plugin );
		$releases = self::get_releases( $plugin );

		// Remove the release in question.
		foreach ( $releases as $i => $r ) {
			if ( $r['tag'] === $tag && ! $r['confirmed'] ) {
				unset( $releases[ $i ] );

				$result = update_post_meta( $plugin->ID, 'releases', $releases );
			}
		}

		return $result;
	}

	/**
	 * Add additional context to ZIP urls.
	 *
	 * The ZIP URL will have URL suffixed which is a rest api URL to information about the plugin.
	 *
	 * @param string $url           The URL to the ZIP file.
	 * @param int    $attachment_id The attachment ID, or post ID.
	 * @return string The URL to the ZIP file.
	 */
	public function add_info_to_zip_url( $url, $attachment_id ) {
		$post = get_post( $attachment_id );
		if ( $post && 'attachment' === $post->post_type && $post->post_parent ) {
			$post = get_post( $post->post_parent );
		}

		if ( ! $url || ! $post || 'plugin' !== $post->post_type || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $url;
		}

		// Append with a anchor, such that CLI environments don't require special handling.
		return API\Routes\Plugin_Review::append_plugin_review_info_url( $url, $post );
	}

	/**
	 * Add a dns-prefetch for the CDNs we use.
	 */
	function wp_resource_hints( $uris, $type ) {
		if ( 'dns-prefetch' === $type ) {
			$uris[] = '//s.w.org';
			$uris[] = '//ps.w.org';
		}

		return $uris;
	}

	/**
	 * Retrieve the WP_Post object representing a given plugin.
	 *
	 * @static
	 * @global \WP_Post $post WordPress post object.
	 *
	 * @param int|string|\WP_Post $plugin_slug The slug of the plugin to retrieve.
	 * @return \WP_Post|bool
	 */
	public static function get_plugin_post( $plugin_slug = null ) {
		if ( $plugin_slug instanceof \WP_Post ) {
			return $plugin_slug;
		}

		// Handle int $plugin_slug being passed. NOT numeric slugs
		if (
			is_int( $plugin_slug ) &&
			( $post = get_post( $plugin_slug ) ) &&
			( $post->ID === $plugin_slug )
		) {
			return $post;
		}

		// Use the global $post object when appropriate
		if (
			! empty( $GLOBALS['post']->post_type ) &&
			'plugin' === $GLOBALS['post']->post_type
		) {
			// Default to the global object.
			if ( is_null( $plugin_slug ) || 0 === $plugin_slug ) {
				return get_post( $GLOBALS['post']->ID );
			}

			// Avoid hitting the database if it matches.
			if ( $plugin_slug == $GLOBALS['post']->post_name ) {
				return get_post( $GLOBALS['post']->ID );
			}
		}

		$plugin_slug = sanitize_title_for_query( $plugin_slug );
		if ( ! $plugin_slug ) {
			return false;
		}

		$post    = false;
		$post_id = wp_cache_get( $plugin_slug, 'plugin-slugs' );
		if ( 0 === $post_id ) {
			// Unknown plugin slug.
			return false;
		} else if ( $post_id ) {
			$post = get_post( $post_id );
		}

		if ( ! $post ) {
			// get_post_by_slug();
			$posts = get_posts( array(
				'post_type'   => 'plugin',
				'name'        => $plugin_slug,
				'post_status' => array( 'publish', 'pending', 'disabled', 'closed', 'new', 'draft', 'approved', 'rejected' ),
			) );

			if ( ! $posts ) {
				$post = false;
				wp_cache_add( 0, $plugin_slug, 'plugin-slugs' );
			} else {
				$post = reset( $posts );
				wp_cache_add( $post->ID, $plugin_slug, 'plugin-slugs' );
			}
		}

		return $post;
	}

	/**
	 * Create (or update) a new post entry for a given plugin slug.
	 *
	 * @static
	 *
	 * @param array $args {
	 *     An array of elements that make up a post to insert.
	 *
	 *     @type int    $ID                    The post ID. If equal to something other than 0,
	 *                                         the post with that ID will be updated. Default 0.
	 *     @type int    $post_author           The ID of the user who added the post. Default is
	 *                                         the current user ID.
	 *     @type string $post_date             The date of the post. Default is the current time.
	 *     @type string $post_date_gmt         The date of the post in the GMT timezone. Default is
	 *                                         the value of `$post_date`.
	 *     @type mixed  $post_content          The post content. Default empty.
	 *     @type string $post_content_filtered The filtered post content. Default empty.
	 *     @type string $post_title            The post title. Default empty.
	 *     @type string $post_excerpt          The post excerpt. Default empty.
	 *     @type string $post_status           The post status. Default 'new'.
	 *     @type string $post_type             The post type. Default 'post'.
	 *     @type string $comment_status        Whether the post can accept comments. Accepts 'open' or 'closed'.
	 *                                         Default is the value of 'default_comment_status' option.
	 *     @type string $ping_status           Whether the post can accept pings. Accepts 'open' or 'closed'.
	 *                                         Default is the value of 'default_ping_status' option.
	 *     @type string $post_password         The password to access the post. Default empty.
	 *     @type string $post_name             The post name. Default is the sanitized post title
	 *                                         when creating a new post.
	 *     @type string $to_ping               Space or carriage return-separated list of URLs to ping.
	 *                                         Default empty.
	 *     @type string $pinged                Space or carriage return-separated list of URLs that have
	 *                                         been pinged. Default empty.
	 *     @type string $post_modified         The date when the post was last modified. Default is
	 *                                         the current time.
	 *     @type string $post_modified_gmt     The date when the post was last modified in the GMT
	 *                                         timezone. Default is the current time.
	 *     @type int    $post_parent           Set this for the post it belongs to, if any. Default 0.
	 *     @type int    $menu_order            The order the post should be displayed in. Default 0.
	 *     @type string $post_mime_type        The mime type of the post. Default empty.
	 *     @type string $guid                  Global Unique ID for referencing the post. Default empty.
	 *     @type array  $post_category         Array of category names, slugs, or IDs.
	 *                                         Defaults to value of the 'default_category' option.
	 *     @type array  $tax_input             Array of taxonomy terms keyed by their taxonomy name. Default empty.
	 *     @type array  $meta_input            Array of post meta values keyed by their post meta key. Default empty.
	 * }
	 * @return \WP_Post|\WP_Error
	 */
	public static function create_plugin_post( array $args ) {
		$title = ( $args['post_title'] ?? '' ) ?: $args['post_name'];
		$slug  = ( $args['post_name'] ?? '' ) ?: sanitize_title( $title );

		// Remove null items (date-related fields) to fallback to the defaults below.
		$args = array_filter(
			$args,
			function( $item ) {
				return ! is_null( $item );
			}
		);

		$post_date     = current_time( 'mysql' );
		$post_date_gmt = current_time( 'mysql', 1 );

		$args = wp_parse_args( $args, array(
			'post_title'        => $title,
			'post_name'         => $slug,
			'post_type'         => 'plugin',
			'post_date'         => $post_date,
			'post_date_gmt'     => $post_date_gmt,
			'post_modified'     => $post_date,
			'post_modified_gmt' => $post_date_gmt,
		) );

		$result = wp_insert_post( $args, true );

		if ( ! is_wp_error( $result ) ) {
			wp_cache_set( $result, $slug, 'plugin-slugs' );

			$result = get_post( $result );
		}

		return $result;
	}

}
