<?php

/**
 * The WordPress.org Themes API.
 *
 * Class Themes_API
 */
class Themes_API {

	/**
	 * Array of request parameters.
	 *
	 * @var array
	 */
	public $request = array();

	/**
	 * Array of parameters for WP_Query.
	 *
	 * @var array
	 */
	public $query = array();

	/**
	 * Holds the result of a WP_Query query.
	 *
	 * @var array
	 */
	public $result = array();

	/**
	 * API response.
	 *
	 * @var null|array|object
	 */
	public $response = null;

	/**
	 * Field defaults, overridden by individual sections.
	 *
	 * @var array
	 */
	public $fields = array(
		'description'             => false,
		'downloaded'              => false,
		'downloadlink'            => false,
		'last_updated'            => false,
		'creation_time'           => false,
		'parent'                  => false,
		'rating'                  => false,
		'ratings'                 => false,
		'reviews_url'             => false,
		'screenshot_count'        => false,
		'screenshot_url'          => true,
		'screenshots'             => false,
		'sections'                => false,
		'tags'                    => false,
		'template'                => false,
		'versions'                => false,
		'theme_url'               => false,
		'homepage'                => false,
		'extended_author'         => false,
		'photon_screenshots'      => false,
		'active_installs'         => false,
		'requires'                => false,
		'requires_php'            => false,
		'trac_tickets'            => false,
		'is_commercial'           => false,
		'is_community'            => false,
		'external_repository_url' => false,
		'external_support_url'    => false,
		'upload_date'             => false,
		'is_closed'               => false,
		'closed'                  => false,
		'closed_date'             => false,
		'reason'                  => false,
		'reason_text'             => false,
		'status'                  => false,
		'is_suspended'            => false,
		'is_outdated'             => false,
		'outdated_notice'         => false,
	);

	/**
	 * Name of the cache group.
	 *
	 * @var string
	 */
	private $cache_group = 'theme-info';

	/**
	 * The amount of time to keep information cached.
	 *
	 * @var int
	 */
	private $cache_life = 600; // 10 minutes.

	/**
	 * Flag the input as having been malformed.
	 * 
	 * @var bool
	 */
	public $bad_input = false;

	/**
	 * Constructor.
	 *
	 * @param string $action
	 * @param array $request
	 */
	public function __construct( $action = '', $request = array() ) {
		$this->request = (object) $request;

		// Filter out bad inputs.
		$scalar_only_fields = [
			'author',
			'browse',
			'user',
			'locale',
			'per_page',
			'slug',
			'search',
			'theme',
			'wp_version',
		];
		foreach ( $scalar_only_fields as $field ) {
			if ( isset( $this->request->$field ) && ! is_scalar( $this->request->$field ) ) {
				unset( $this->request->$field );
				$this->bad_input = true;
			}
		}

		// Malformed locales fall back to the site default.
		if (
			isset( $this->request->locale ) &&
			(
				! is_string( $this->request->locale ) ||
				sanitize_locale_name( $this->request->locale ) !== $this->request->locale
			)
		) {
			unset( $this->request->locale );
		}

		// Favorites requests require a user to fetch favorites for.
		if ( isset( $this->request->browse ) && 'favorites' === $this->request->browse && ! isset( $this->request->user ) ) {
			$this->request->user = '';
			$this->bad_input = true;
		}

		$array_of_string_fields = [
			'fields',
			'slugs',
			'tag',
		];
		foreach ( $array_of_string_fields as $field ) {
			if ( isset( $this->request->$field ) ) {
				$this->request->$field = $this->array_of_strings( $this->request->$field );

				// If the resulting field is invalid, ignore it entirely.
				if ( ! $this->request->$field ) {
					unset( $this->request->$field );
					$this->bad_input = true;
				}
			}
		}

		// Standardise the 'fields' parameter.
		if ( ! isset( $this->request->fields ) ) {
			$this->request->fields = [];
		} elseif ( wp_is_numeric_array( $this->request->fields ) ) {
			// [ 'field1', 'field2' ] => [ 'field1' => true, 'field2' => true ]
			$this->request->fields = array_combine( $this->request->fields, array_fill( 0, count( $this->request->fields ), true ) );
		} else {
			// [ 'field1' => 1, 'field2' => 'false'] => [ 'field1' => true, 'field2' => false ]
			$this->request->fields = array_map( 'wp_validate_boolean', $this->request->fields );
		}

		// The locale we should use is specified by the request
		add_filter( 'locale', array( $this, 'filter_locale' ) );

		/*
		 * Supported actions:
		 * query_themes, theme_information, hot_tags, feature_list.
		 */
		$valid_actions = array( 'query_themes', 'theme_information', 'hot_tags', 'feature_list', 'get_commercial_shops' );
		if ( in_array( $action, $valid_actions, true ) && method_exists( $this, $action ) ) {
			$this->$action();
		} else {
			// Assume a friendly wp hacker :)
			if ( 'POST' != strtoupper( $_SERVER['REQUEST_METHOD'] ) ) {
				wp_die( 'Action not implemented. <a href="https://codex.wordpress.org/WordPress.org_API">API Docs</a>' );
			} else {
				$this->response = (object) array( 'error' => 'Action not implemented' );
			}
		}
	}

	/**
	 * Filter get_locale() to use the locale which is specified in the request.
	 */
	function filter_locale( $locale ) {
		if ( ! empty( $this->request->locale ) ) {
			$locale = (string) $this->request->locale;
		}

		return $locale;
	}

	/**
	 * Prepares result.
	 *
	 * @return string|void
	 */
	public function get_result( $format = 'raw' ) {
		$response = $this->response;

		// Back-compat behaviour for the 1.0/1.1 API's
		if ( defined( 'THEMES_API_VERSION' ) && THEMES_API_VERSION < 1.2 ) {
			if ( isset( $this->response->error ) && in_array( $this->response->error, array( 'Theme not found', 'closed' ), true ) ) {
				$response = false;
			}
		}

		if ( 'json' === $format ) {
			return wp_json_encode( $response );
		} elseif ( 'php' === $format ) {
			return serialize( $response );
		} elseif ( 'api_object' === $format ) {
			return $this;
		} else { // 'raw' === $format, or anything else.
			return $response;
		}
	}

	/**
	 * Set the Status header for an API response.
	 */
	public function set_status_header() {
		if ( ! empty( $this->bad_input ) ) {
			status_header( 400 );
		} elseif (
			isset( $this->response->error ) &&
			in_array( $this->response->error, array( 'Theme not found', 'closed' ), true )
		) {
			status_header( 404 );
		} else {
			status_header( 200 );
		}
	}

	/* Action functions */

	/**
	 * Gets theme tags, ordered by how popular they are.
	 */
	public function hot_tags() {
		$tags = get_tags( array(
			'orderby'    => 'count',
			'order'      => 'DESC',
			'hide_empty' => false,
		) );

		// Format in the API representation.
		foreach ( $tags as $tag ) {
			$this->response[ $tag->slug ] = array(
				'name'  => $tag->name,
				'slug'  => $tag->slug,
				'count' => $tag->count,
			);
		}

		if ( ! empty( $this->request->number ) ) {
			$this->response = array_slice( $this->response, 0, (int) $this->request->number );
		}
	}

	/**
	 * Gets a list of valid "features" aka theme tags.
	 */
	public function feature_list() {
		$tags = array(
			__( 'Colors' )   => array(
				'black'  => __( 'Black' ),
				'blue'   => __( 'Blue' ),
				'brown'  => __( 'Brown' ),
				'gray'   => __( 'Gray' ),
				'green'  => __( 'Green' ),
				'orange' => __( 'Orange' ),
				'pink'   => __( 'Pink' ),
				'purple' => __( 'Purple' ),
				'red'    => __( 'Red' ),
				'silver' => __( 'Silver' ),
				'tan'    => __( 'Tan' ),
				'white'  => __( 'White' ),
				'yellow' => __( 'Yellow' ),
				'dark'   => __( 'Dark' ),
				'light'  => __( 'Light' ),
			),
			__( 'Columns' )  => array(
				'one-column'    => __( 'One Column' ),
				'two-columns'   => __( 'Two Columns' ),
				'three-columns' => __( 'Three Columns' ),
				'four-columns'  => __( 'Four Columns' ),
				'left-sidebar'  => __( 'Left Sidebar' ),
				'right-sidebar' => __( 'Right Sidebar' ),
			),
			__( 'Layout' )   => array(
				'fixed-layout'      => __( 'Fixed Layout' ),
				'fluid-layout'      => __( 'Fluid Layout' ),
				'responsive-layout' => __( 'Responsive Layout' ),
			),
			__( 'Features' ) => array(
				'accessibility-ready'   => __( 'Accessibility Ready' ),
				'blavatar'              => __( 'Blavatar' ),
				'buddypress'            => __( 'BuddyPress' ),
				'custom-background'     => __( 'Custom Background' ),
				'custom-colors'         => __( 'Custom Colors' ),
				'custom-header'         => __( 'Custom Header' ),
				'custom-menu'           => __( 'Custom Menu' ),
				'editor-style'          => __( 'Editor Style' ),
				'featured-image-header' => __( 'Featured Image Header' ),
				'featured-images'       => __( 'Featured Images' ),
				'flexible-header'       => __( 'Flexible Header' ),
				'front-page-post-form'  => __( 'Front Page Posting' ),
				'full-width-template'   => __( 'Full Width Template' ),
				'microformats'          => __( 'Microformats' ),
				'post-formats'          => __( 'Post Formats' ),
				'rtl-language-support'  => __( 'RTL Language Support' ),
				'sticky-post'           => __( 'Sticky Post' ),
				'theme-options'         => __( 'Theme Options' ),
				'threaded-comments'     => __( 'Threaded Comments' ),
				'translation-ready'     => __( 'Translation Ready' ),
			),
			__( 'Subject' )  => array(
				'holiday'       => __( 'Holiday' ),
				'photoblogging' => __( 'Photoblogging' ),
				'seasonal'      => __( 'Seasonal' ),
			)
		);

		// The 1.2+ api expects a `wp_version` field to be sent and does not use the UA.
		if ( defined( 'THEMES_API_VERSION' ) && THEMES_API_VERSION >= 1.2 ) {
			if ( ! empty( $this->request->wp_version ) ) {
				$wp_version = (string) $this->request->wp_version;
			}
		} elseif ( preg_match( '|WordPress/([^;]+)|', $_SERVER['HTTP_USER_AGENT'], $matches ) ) {
			// Get version from user agent since it's not explicitly sent to feature_list requests in older API branches.
			$wp_version = $matches[1];
		}

		// Pre 3.8 installs get width tags instead of layout tags.
		if ( isset( $wp_version ) && version_compare( $wp_version, '3.7.999', '<' ) ) {
			unset( $tags[ __( 'Layout' ) ] );
			$tags[ __( 'Width' ) ] = array(
				'fixed-width'    => __( 'Fixed Width' ),
				'flexible-width' => __( 'Flexible Width' ),
			);

			if ( array_key_exists( 'accessibility-ready', $tags[ __( 'Features' ) ] ) ) {
				unset( $tags[ __( 'Features' ) ]['accessibility-ready'] );
			}
		}

		if ( ! isset( $wp_version ) || version_compare( $wp_version, '3.9-beta', '>' ) ) {
			$tags[ __( 'Layout' ) ] = array_merge( $tags[ __( 'Layout' ) ], $tags[ __( 'Columns' ) ] );
			unset( $tags[ __( 'Columns' ) ] );
		}

		// See https://core.trac.wordpress.org/ticket/33407.
		if ( ! isset( $wp_version ) || version_compare( $wp_version, '4.6-alpha', '>' ) ) {
			unset( $tags[ __( 'Colors' ) ] );
			$tags[ __( 'Layout' ) ] = array(
				'grid-layout'   => __( 'Grid Layout' ),
				'one-column'    => __( 'One Column' ),
				'two-columns'   => __( 'Two Columns' ),
				'three-columns' => __( 'Three Columns' ),
				'four-columns'  => __( 'Four Columns' ),
				'left-sidebar'  => __( 'Left Sidebar' ),
				'right-sidebar' => __( 'Right Sidebar' ),
			);

			unset( $tags[ __( 'Features' ) ]['blavatar'] );
			$tags[ __( 'Features' ) ]['footer-widgets'] = __( 'Footer Widgets' );
			$tags[ __( 'Features' ) ]['custom-logo']    = __( 'Custom Logo' );
			asort( $tags[ __( 'Features' ) ] ); // To move footer-widgets to the right place.

			$tags[ __( 'Subject' ) ] = array(
				'blog'           => __( 'Blog' ),
				'e-commerce'     => __( 'E-Commerce' ),
				'education'      => __( 'Education' ),
				'entertainment'  => __( 'Entertainment' ),
				'food-and-drink' => __( 'Food & Drink' ),
				'holiday'        => __( 'Holiday' ),
				'news'           => __( 'News' ),
				'photography'    => __( 'Photography' ),
				'portfolio'      => __( 'Portfolio' ),
			);
		}

		// See https://core.trac.wordpress.org/ticket/46272.
		if ( ! isset( $wp_version ) || version_compare( $wp_version, '5.2-alpha', '>=' ) ) {
			$tags[ __( 'Layout' ) ]['wide-blocks']    = __( 'Wide Blocks' );
			$tags[ __( 'Features' ) ]['block-styles'] = __( 'Block Editor Styles' );
			asort( $tags[ __( 'Features' ) ] ); // To move block-styles to the right place.
		}

		// See https://core.trac.wordpress.org/ticket/50164.
		if ( ! isset( $wp_version ) || version_compare( $wp_version, '5.5-alpha', '>=' ) ) {
			$tags[ __( 'Features' ) ]['block-patterns']    = __( 'Block Editor Patterns' );
			$tags[ __( 'Features' ) ]['full-site-editing'] = __( 'Full Site Editing' );
			asort( $tags[ __( 'Features' ) ] );
		}

		// See https://core.trac.wordpress.org/ticket/53556.
		if ( ! isset( $wp_version ) || version_compare( $wp_version, '5.8.1-alpha', '>=' ) ) {
			$tags[ __( 'Features' ) ]['template-editing'] = __( 'Template Editing' );
			asort( $tags[ __( 'Features' ) ] );
		}

		// See https://core.trac.wordpress.org/ticket/56869.
		if ( ! isset( $wp_version ) || version_compare( $wp_version, '6.0-alpha', '>=' ) ) {
			$tags[ __( 'Features' ) ]['style-variations'] = __( 'Style Variations' );
			asort( $tags[ __( 'Features' ) ] );
		}

		// Only return tag slugs, to stay compatible with bbpress-version of Themes API.
		foreach ( $tags as $title => $group ) {
			$tags[ $title ] = array_keys( $group );
		}

		$this->response = $tags;
	}

	/**
	 * Retrieve specific information about multiple theme.
	 */
	public function theme_information_multiple() {
		if ( empty( $this->request->slugs ) ) {
			$this->response = (object) array( 'error' => 'Slugs not provided' );
			return;
		}

		$slugs = (array) $this->request->slugs;

		if ( count( $slugs ) > 100 ) {
			$this->response = (object) array( 'error' => 'A maximum of 100 themes can be queried at once.' );
			return;
		}

		$response = array();
		unset( $this->request->slugs ); // So it doesn't affect caching.
		foreach ( $slugs as $slug ) {
			$this->request->slug = $slug;
			$this->theme_information();
			$response[ $slug ] = $this->response;
		}

		$this->response = $response;
	}

	/**
	 * Retrieve specific information about a theme.
	 */
	public function theme_information() {
		global $post, $wpdb;

		// Support the 'slugs' parameter to fetch multiple themes at once.
		if ( ! empty( $this->request->slugs ) ) {
			$this->theme_information_multiple();
			return;
		}

		// Theme slug to identify theme.
		if ( empty( $this->request->slug ) || ! trim( $this->request->slug ) ) {
			$this->response = (object) array( 'error' => 'Slug not provided' );
			return;
		}

		$this->request->slug = trim( $this->request->slug );

		// Set which fields wanted by default:
		$defaults = array(
			'sections'     => true,
			'rating'       => true,
			'downloaded'   => true,
			'downloadlink' => true,
			'last_updated' => true,
			'homepage'     => true,
			'tags'         => true,
			'template'     => true,
		);
		if ( defined( 'THEMES_API_VERSION' ) && THEMES_API_VERSION >= 1.2 ) {
			$defaults['extended_author'] = true;
			$defaults['num_ratings'] = true;
			$defaults['reviews_url'] = true;
			$defaults['parent'] = true;
			$defaults['requires'] = true;
			$defaults['requires_php'] = true;
			$defaults['creation_time'] = true;
			$defaults['is_commercial'] = true;
			$defaults['is_community'] = true;
			$defaults['external_repository_url'] = true;
			$defaults['external_support_url']    = true;
			$defaults['is_closed']               = true;
			$defaults['closed']                  = true;
			$defaults['closed_date']             = true;
			$defaults['reason']                  = true;
			$defaults['reason_text']             = true;
			$defaults['status']                  = true;
			$defaults['is_suspended']            = true;
			$defaults['is_outdated']             = true;
			$defaults['outdated_notice']         = true;
		}

		$this->fields = array_merge( $this->fields, $defaults, (array) $this->request->fields );

		if ( !empty( $post ) && 'repopackage' == $post->post_type && $this->request->slug === $post->post_name ) {
			$this->response = $this->fill_theme( $post );
		} else {
			// get_post_by_slug()
			$themes = get_posts( array(
				'name'        => $this->request->slug,
				'post_type'   => 'repopackage',
				'post_status' => 'publish', // delist will be added by query-modifications.
			) );

			$published_lookup_error = ! empty( $wpdb->last_error ) ? $wpdb->last_error : '';

			if ( $themes ) {
				$this->response = $this->fill_theme( $themes[0] );
			} else {
				// Check for suspended theme.
				$suspended_query = array(
					'name'        => $this->request->slug,
					'post_type'   => 'repopackage',
					'post_status' => 'suspend',
				);
				$suspended       = get_posts( $suspended_query );

				if ( $suspended ) {
					$theme      = $suspended[0];
					$reason     = (string) get_post_meta( $theme->ID, '_close_reason', true ) ?: 'security-issue';
					$close_date = get_post_meta( $theme->ID, 'theme_closed_date', true );
					if ( ! $close_date ) {
						$close_date = get_post_modified_time( 'Y-m-d', true, $theme->ID, true );
					} else {
						$close_date = gmdate( 'Y-m-d', strtotime( $close_date ) );
					}

					$this->response = (object) array(
						'error'           => 'closed',
						'name'            => $theme->post_title,
						'slug'            => $theme->post_name,
						'description'     => __( 'This theme has been suspended and is not available for download.', 'wporg-themes' ),
						'status'          => 'suspend',
						'closed'          => true,
						'is_closed'       => true,
						'is_suspended'    => true,
						'closed_date'     => $close_date,
						'reason'          => $reason,
						'reason_text'     => ( 'security-issue' === $reason ) ? __( 'Security Issue', 'wporg-themes' ) : __( 'Suspended', 'wporg-themes' ),
						'is_outdated'     => false,
						'outdated_notice' => '',
					);
				} else {
					$this->response = (object) array( 'error' => 'Theme not found' ); // Check get_result() if changing this string.
				}

				if ( $published_lookup_error && empty( $wpdb->last_error ) ) {
					$wpdb->last_error = $published_lookup_error;
				}
			}
		}
	}

	/**
	 * Get a list of themes.
	 *
	 *  Object:
	 *      info (array)
	 *          page (int)
	 *          pages (int)
	 *          results (int)
	 *      themes (array)
	 *          name
	 *          slug
	 *          version
	 *          author
	 *          rating
	 *          num_ratings
	 *          homepage
	 *          description
	 *          preview_url
	 *          download_url
	 */
	public function query_themes() {
		// Set which fields wanted by default:
		$defaults = array(
			'description' => true,
			'rating'      => true,
			'homepage'    => true,
			'template'    => true,
		);
		if ( defined( 'THEMES_API_VERSION' ) && THEMES_API_VERSION >= 1.2 ) {
			$defaults['extended_author'] = true;
			$defaults['num_ratings'] = true;
			$defaults['parent'] = true;
			$defaults['requires'] = true;
			$defaults['requires_php'] = true;
			$defaults['is_commercial'] = true;
			$defaults['is_community'] = true;
			$defaults['external_repository_url'] = true;
			$defaults['external_support_url'] = true;
		}

		$this->fields = array_merge( $this->fields, $defaults, $this->request->fields );

		$this->result = $this->perform_wp_query();

		// Basic information about the request.
		$this->response = (object) array(
			'info'   => array(),
			'themes' => array(),
		);

		// Basic information about the request.
		$this->response->info = array(
			'page'    => max( 1, $this->result->query_vars['paged'] ),
			'pages'   => max( 1, $this->result->max_num_pages ),
			'results' => (int) $this->result->found_posts,
		);

		// Fill up the themes lists.
		foreach ( (array) $this->result->posts as $theme ) {
			$this->response->themes[] = $this->fill_theme( $theme );
		}
	}

	public function perform_wp_query() {
		$this->query = array(
			'post_type'   => 'repopackage',
			'post_status' => 'publish',
		);
		if ( isset( $this->request->page ) ) {
			$this->query['paged'] = (int) $this->request->page;
		}
		if ( isset( $this->request->per_page ) ) {
			// Maximum of 999 themes per page, and a minimum of 1.
			$this->query['posts_per_page'] = min( (int) $this->request->per_page, 999 );
			if ( $this->query['posts_per_page'] < 1 ) {
				unset( $this->query['posts_per_page'] );
			}
		}

		// Views
		if ( ! empty( $this->request->browse ) ) {
			$this->query['browse'] = (string) $this->request->browse;

			if ( 'featured' == $this->request->browse ) {
				$this->cache_life = HOUR_IN_SECONDS;
			} elseif ( 'favorites' == $this->request->browse ) {
				$this->query['favorites_user'] = $this->request->user;
			}

		}

		// Tags
		if ( ! empty( $this->request->tag ) ) {
			$this->request->tag = (array) $this->request->tag;

			// Replace updated tags.
			$updated_tags = array(
				'fixed-width'    => 'fixed-layout',
				'flexible-width' => 'fluid-layout',
			);
			foreach ( $updated_tags as $old => $new ) {
				$key = array_search( $old, $this->request->tag, true );
				if ( false !== $key ) {
					$this->request->tag[ $key ] = $new;
				}
			}

			$this->query['tax_query'] = array(
				array(
					'taxonomy' => 'post_tag',
					'field'    => 'slug',
					'terms'    => $this->request->tag,
					'operator' => 'AND',
				),
			);
		}

		// Search
		if ( ! empty( $this->request->search ) ) {
			$this->query['s'] = (string) $this->request->search;
		}

		// Direct theme
		if ( ! empty( $this->request->theme ) ) {
			$this->query['name'] = (string) $this->request->theme;

			add_filter( 'parse_query', array( $this, 'direct_theme_query' ) );
		}

		// Author
		if ( ! empty( $this->request->author ) ) {
			$this->query['author_name'] = (string) $this->request->author;
		}

		// Query
		return new WP_Query( $this->query );
	}

	/**
	 * Get a list of commercial theme shops.
	 *
	 *  Object:
	 *      shops (array)
	 *          (object)
	 *              shop (string)
	 *              slug (string)
	 *              haiku (string)
	 *              image (string)
	 *              url (string)
	 */
	function get_commercial_shops() {
		if ( false !== ( $this->response = wp_cache_get( 'commercial_theme_shops', $this->cache_group ) ) && empty( $this->request->cache_buster ) ) {
			return;
		}

		$this->response = (object) array(
			'shops' => array()
		);

		$theme_shops = new WP_Query( array(
			'post_type'      => 'theme_shop',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			// NOTE: This rand() disables WP_Query caching.
			'orderby'        => 'rand(' . gmdate('YmdH') . ')',
		) );

		while ( $theme_shops->have_posts() ) {
			$theme_shops->the_post();

			$this->response->shops[] = (object) array(
				'shop'  => get_the_title(),
				'slug'  => sanitize_title( get_the_title() ),
				'haiku' => get_the_content(),
				'image' => post_custom( 'image_url' ) ?: sprintf( '//s0.wp.com/mshots/v1/%s?w=572', urlencode( post_custom( 'url' ) ) ),
				'url'   => post_custom( 'url' ),
			);
		}

		wp_cache_set( 'commercial_theme_shops', $this->response, $this->cache_group, 15 * 60 );
	}

	/**
	 * Fill it up with information.
	 *
	 * @param  WP_Theme $theme
	 *
	 * @return object
	 */
	public function fill_theme( $theme ) {
		global $wpdb;

		$phil = (object) array(
			'name' => $theme->post_title,
			'slug' => $theme->post_name,
		);

		$repo_package      = new WPORG_Themes_Repo_Package( $theme->ID );
		$phil->version     = $repo_package->latest_version();
		$phil->preview_url = $repo_package->preview_url();

		$author = get_user_by( 'id', $theme->post_author );

		if ( $this->fields['extended_author'] ) {
			$phil->author = (object) array(
				// WordPress.org user details.
				'user_nicename' => $author->user_nicename,
				'profile'       => 'https://profiles.wordpress.org/' . $author->user_nicename . '/',
				'avatar'        => 'https://secure.gravatar.com/avatar/' . hash( 'sha256', $author->user_email ) . '?s=96&d=monsterid&r=g',
				'display_name'  => $author->display_name ?: $author->user_nicename,

				// Theme headers details.
				'author'        => wporg_themes_get_version_meta( $theme->ID, '_author', $phil->version ),
				'author_url'    => wporg_themes_get_version_meta( $theme->ID, '_author_url', $phil->version ),
			);
		} else {
			$phil->author = $author->user_nicename;
		}

		if ( $this->fields['screenshot_url'] || $this->fields['screenshot_count'] || $this->fields['screenshots'] ) {

			// TODO this whole thing will need refactoring for multiple screenshots, if and when.
			$screenshot_base = "https://wp-themes.com/wp-content/themes/{$theme->post_name}/screenshot";
			if ( $this->fields['screenshot_url'] ) {
				$screenshots = get_post_meta( $theme->ID, '_screenshot', true );

				if ( $this->fields['photon_screenshots'] ) {
					$phil->screenshot_url = sprintf( 'https://i0.wp.com/themes.svn.wordpress.org/%1$s/%2$s/%3$s', $phil->slug, $phil->version, $screenshots[ $phil->version ] );
				} else {
					$phil->screenshot_url = sprintf( '//ts.w.org/wp-content/themes/%1$s/%2$s?ver=%3$s', $phil->slug, $screenshots[ $phil->version ], $phil->version );
				}
			}

			if ( $this->fields['screenshot_count'] || $this->fields['screenshots'] ) {
				$screenshot_count = 1; // TODO
				if ( $screenshot_count < 1 ) {
					$screenshot_count = 1;
				}

				if ( $this->fields['screenshot_count'] ) {
					$phil->screenshot_count = $screenshot_count;
				}

				if ( $this->fields['screenshots'] ) {
					$phil->screenshots = array( $screenshot_base . '.png' );
					for ( $i = 2; $i <= $screenshot_count; $i ++ ) {
						$phil->screenshots[] = $screenshot_count . '-' . $i . '.png';
					}
				}
			}
		}

		if ( $this->fields['theme_url'] ) {
			$phil->theme_url = wporg_themes_get_version_meta( $theme->ID, '_theme_url', $phil->version );
		}

		if ( $this->fields['ratings'] ) {
			// Amount of reviews for each rating level.
			$phil->ratings = class_exists( 'WPORG_Ratings' ) ? WPORG_Ratings::get_rating_counts( 'theme', $theme->post_name ) : 0;
		}

		if ( $this->fields['rating'] ) {
			// Return a % rating; Rating range: 0~5.
			$phil->rating      = class_exists( 'WPORG_Ratings' ) ? WPORG_Ratings::get_avg_rating( 'theme', $theme->post_name ) * 20 : 0;
			$phil->num_ratings = class_exists( 'WPORG_Ratings' ) ? WPORG_Ratings::get_rating_count( 'theme', $theme->post_name ) : 0;
		}

		if ( $this->fields['reviews_url'] ) {
			$phil->reviews_url = 'https://wordpress.org/support/theme/' . $theme->post_name . '/reviews/';
		}

		if ( $this->fields['downloaded'] ) {
			$key = "theme-down:$theme->post_name";

			if ( false === ( $phil->downloaded = wp_cache_get( $key, $this->cache_group ) ) ) {
				$phil->downloaded = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM( downloads ) FROM bb_themes_stats WHERE slug = %s", $theme->post_name ) );
				wp_cache_set( $key, $phil->downloaded, $this->cache_group, $this->cache_life );
			}
		}

		if ( $this->fields['active_installs'] ) {
			$phil->active_installs = (int) get_post_meta( $theme->ID, '_active_installs', true );

			// 0, 1m+, rounded to nearest significant digit
			if ( $phil->active_installs < 10 ) {
				$phil->active_installs = 0;
			} elseif ( $phil->active_installs >= 3000000 ) {
				$phil->active_installs = 3000000;
			} else {
				$phil->active_installs = strval( $phil->active_installs )[0] * pow( 10, floor( log10( $phil->active_installs ) ) );
			}
		}

		if ( $this->fields['last_updated'] ) {
			$phil->last_updated      = get_post_modified_time( 'Y-m-d', true, $theme->ID, true );
			$phil->last_updated_time = get_post_modified_time( 'Y-m-d H:i:s', true, $theme->ID, true );
		}

		if ( $this->fields['creation_time'] ) {
			$phil->creation_time = get_post_time( 'Y-m-d H:i:s', true, $theme->ID, true );
		}

		if ( $this->fields['upload_date'] ) {
			$phil->upload_date = get_post_meta( $theme->ID, '_upload_date', true );
		}

		if ( $this->fields['homepage'] ) {
			$phil->homepage = "https://wordpress.org/themes/{$theme->post_name}/";
		}

		if ( $this->fields['description'] || $this->fields['sections'] ) {
			if ( $this->fields['sections'] ) {
				// Client wants Sections.
				$phil->sections = array();
				if ( preg_match_all( '|--theme-data-(.+?)-->(.*?)<!|ims', $theme->post_content, $pieces ) ) {
					for ( $i = 0; $i < count( $pieces[1] ); $i ++ ) {
						$phil->sections[ $pieces[1][ $i ] ] = trim( $pieces[2][ $i ] );
					}
				} else {
					// Doesn't have any sections:
					$phil->sections['description'] = $this->fix_mangled_description( trim( $theme->post_content ) );
				}
			} else {
				// No sections, Ok, Just return the Description (First field?)
				if ( strpos( $theme->post_content, '<!--' ) ) {
					$phil->description = trim( substr( $theme->post_content, 0, strpos( $theme->post_content, '<!--' ) ) );
				} else {
					$phil->description = trim( $theme->post_content );
				}
				$phil->description = $this->fix_mangled_description( $phil->description );
			}
		}

		if ( $this->fields['downloadlink'] ) {
			$phil->download_link = $repo_package->download_url( $phil->version );
		}

		if ( $this->fields['tags'] ) {
			$phil->tags = array();
			foreach ( wp_get_post_tags( $theme->ID ) as $tag ) {
				$phil->tags[ $tag->slug ] = $tag->name;
			}
		}

		if ( $theme->post_parent && ( $this->fields['template'] || $this->fields['parent'] ) ) {
			$parent = get_post( $theme->post_parent );

			if ( $parent ) {
				if ( $this->fields['template'] ) {
					$phil->template = $parent->post_name;
				}

				if ( $this->fields['parent'] ) {
					$phil->parent = array(
						'slug'     => $parent->post_name,
						'name'     => $parent->post_title,
						'homepage' => "https://wordpress.org/themes/{$parent->post_name}/",
					);
				}
			}
		}

		if ( $this->fields['versions'] ) {
			$phil->versions = array();

			$status   = get_post_meta( $theme->ID, '_status', true );
			$versions = is_array( $status ) ? array_keys( $status ) : array();
			foreach ( $versions as $version ) {
				$phil->versions[ $version ] = $repo_package->download_url( $version );
			}
		}

		if ( $this->fields['requires'] ) {
			$phil->requires = wporg_themes_get_version_meta( $theme->ID, '_requires', $phil->version );
		}

		if ( $this->fields['requires_php'] ) {
			$phil->requires_php = wporg_themes_get_version_meta( $theme->ID, '_requires_php', $phil->version );
		}

		if ( $this->fields['trac_tickets'] ) {
			$phil->trac_tickets = get_post_meta( $theme->ID, '_ticket_id', true );
		}

		if ( $this->fields['is_commercial'] ) {
			$phil->is_commercial = has_term( 'commercial', 'theme_business_model', $theme );
		}

		if ( $this->fields['external_support_url'] ) {
			// Only return external_support_url value if theme is commercial.
			if ( ! empty( $phil->is_commercial ) ) {
				$phil->external_support_url = get_post_meta( $theme->ID, 'external_support_url', true );
			} else {
				$phil->external_support_url = false;
			}
		}

		if ( $this->fields['is_community'] ) {
			$phil->is_community = has_term( 'community', 'theme_business_model', $theme );
		}

		if ( $this->fields['external_repository_url'] ) {
			// Only return external_repository_url value if theme is community.
			if ( ! empty( $phil->is_community ) ) {
				$phil->external_repository_url = get_post_meta( $theme->ID, 'external_repository_url', true );
			} else {
				$phil->external_repository_url = '';
			}
		}

		$is_delisted        = ( 'delist' === $theme->post_status );
		$last_modified_time = get_post_modified_time( 'U', true, $theme->ID, true );
		$is_outdated        = ( $last_modified_time && ( time() - $last_modified_time ) > ( 2 * YEAR_IN_SECONDS ) );

		if ( $this->fields['status'] ) {
			$phil->status = $theme->post_status;
		}

		if ( $this->fields['closed'] || $this->fields['is_closed'] ) {
			$phil->closed    = $is_delisted;
			$phil->is_closed = $is_delisted;
		}

		if ( $this->fields['is_suspended'] ) {
			$phil->is_suspended = false;
		}

		if ( $this->fields['is_outdated'] ) {
			$phil->is_outdated = (bool) $is_outdated;
		}

		if ( $this->fields['outdated_notice'] ) {
			$phil->outdated_notice = $is_outdated ? __( 'This theme has not been updated in over 2 years. It may no longer be maintained or supported and may have compatibility issues when used with more recent versions of WordPress.', 'wporg-themes' ) : '';
		}

		if ( $this->fields['closed_date'] ) {
			$phil->closed_date = $is_delisted ? get_post_modified_time( 'Y-m-d', true, $theme->ID, true ) : false;
		}

		if ( $this->fields['reason'] ) {
			$phil->reason = $is_delisted ? ( (string) get_post_meta( $theme->ID, '_close_reason', true ) ?: 'delisted' ) : false;
		}

		if ( $this->fields['reason_text'] ) {
			$phil->reason_text = $is_delisted ? __( 'Delisted', 'wporg-themes' ) : false;
		}

		if ( class_exists( 'GlotPress_Translate_Bridge' ) ) {
			$glotpress_project = "wp-themes/{$phil->slug}";

			$phil->name = self::translate_header( $phil->name, $glotpress_project );

			if ( isset( $phil->description ) ) {
				$phil->description = self::translate_header( $phil->description, $glotpress_project );
			}

			if ( isset( $phil->sections['description'] ) ) {
				$phil->sections['description'] = self::translate_header( $phil->sections['description'], $glotpress_project );
			}

		}

		return $phil;
	}

	/* Filter */

	/**
	 * Marks queries for single themes as archive queries.
	 *
	 * When themes are queried directly, namely the `name` parameter is set, WordPress assumes this is a singular view.
	 * If a theme is not published and the user doing the request is not logged in, the query returns empty. In case
	 * the requested theme has a version that is awaiting approval, that would not be a desired outcome.
	 *
	 * @param WP_Query $query
	 *
	 * @return WP_Query
	 */
	public function direct_theme_query( $query ) {
		$query->is_single   = false;
		$query->is_singular = false;

		$query->is_post_type_archive = true;
		$query->is_archive           = true;

		return $query;
	}

	/* Helper functions */

	/**
	 * Replaces a header with its translation, reduced to what the header may hold.
	 *
	 * The bridge answers with the value it was given when there is no translation,
	 * which is every value in English, so the stored one is handed back untouched.
	 *
	 * @param string $value             The stored header.
	 * @param string $glotpress_project The theme's GlotPress project.
	 *
	 * @return string The translation, or the stored header.
	 */
	private static function translate_header( $value, $glotpress_project ) {
		$translation = GlotPress_Translate_Bridge::translate( $value, $glotpress_project );

		return $translation === $value ? $value : self::sanitize_translation( $translation );
	}

	/**
	 * Reduces a translated header to the value the header may hold.
	 *
	 * The Name and Description are returned as plain text, and the import makes
	 * the shortcode delimiters inert. A translation replaces those values for
	 * every consumer, so it passes both boundaries rather than inherit them.
	 *
	 * @param string $value The translation as GlotPress stored it.
	 *
	 * @return string The translation, reduced to what the header may hold.
	 */
	public static function sanitize_translation( $value ) {
		return str_replace(
			array( '[', ']' ),
			array( '&#91;', '&#93;' ),
			wp_strip_all_tags( $value )
		);
	}

	/**
	 * Fixes mangled descriptions.
	 *
	 * @param string $description
	 *
	 * @return string
	 */
	private function fix_mangled_description( $description ) {
		$description = str_replace( '&quot;"', '"', $description );
		$description = str_replace( 'href="//', 'href="http://', $description );
		$description = strip_tags( $description );

		return $description;
	}

	/**
	 * Helper method to return an array of trimmed strings.
	 */
	protected function array_of_strings( $input ) {
		if ( is_string( $input ) ) {
			$input = explode( ',', $input );
		}

		if ( ! $input || ! is_array( $input ) ) {
			return [];
		}

		foreach ( $input as $k => $v ) {
			if ( ! is_scalar( $v ) ) {
				unset( $input[ $k ] );
			} elseif ( is_string( $v ) ) {
				// Don't affect non-strings such as int's and bools.
				$input[ $k ] = trim( $v );
			}
		}

		// Only unique if it's a non-associative array.
		if ( wp_is_numeric_array( $input ) ) {
			$input = array_unique( $input );
		}

		return $input;
	}
}
