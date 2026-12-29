<?php

class Make_Core_Trac_Components {
	const last_x_days = 7;

	const POST_TYPE_NAME = 'component';

	protected $trac;
	public $api;

	protected $tracs_supported = array( 'core', 'meta' );

	/**
	 * Open ticket counts per component and type, memoized by generate_component_breakdowns().
	 *
	 * @var array|null
	 */
	public $breakdown_component_type;

	/**
	 * Open ticket counts per component, milestone, and type, memoized by generate_component_breakdowns().
	 *
	 * @var array|null
	 */
	public $breakdown_component_milestone_type;

	/**
	 * IDs of unreplied tickets per component, memoized by generate_component_breakdowns().
	 * False when the Trac API call failed.
	 *
	 * @var array|false|null
	 */
	public $breakdown_component_unreplied;

	/**
	 * Ticket histories per component, memoized by get_component_row_history().
	 * False when the Trac API call failed.
	 *
	 * @var array|false|null
	 */
	public $component_histories;

	/**
	 * Whether Trac failed to answer, in which case the component table stops asking it.
	 *
	 * @var bool
	 */
	public $trac_failed = false;

	function __construct( $api ) {
		$make_site = explode( '/', home_url( '' ) );
		$trac = $make_site[3];
		if ( $make_site[2] !== 'make.wordpress.org' || ! in_array( $trac, $this->tracs_supported ) ) {
			return;
		}

		$this->trac = $trac;
		$this->api  = $api;

		add_action( 'init', array( $this, 'init' ) );
		add_action( 'pre_get_posts', array( $this, 'pre_get_posts' ) );
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		// Append the generated block after the shortcode pass so it is not processed a
		// second time. do_shortcode runs at 11; 99 also clears later shortcode filters.
		add_action( 'the_content', array( $this, 'the_content' ), 99 );
		add_action( 'save_post_component', array( $this, 'save_post' ), 10, 2 );
		add_action( 'wp_head', array( $this, 'wp_head' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'wp_enqueue_scripts' ) );
		add_action( 'component_table_row', array( $this, 'component_table_row' ) );
		add_filter( 'trac_components_page_cache_time', array( $this, 'component_table_cache_time' ) );
		add_filter( 'manage_component_posts_columns', array( $this, 'manage_posts_columns' ) );
		add_action( 'manage_component_posts_custom_column', array( $this, 'manage_posts_custom_column' ), 10, 2 );
		add_filter( 'wp_nav_menu_objects', array( $this, 'highlight_menu_component_link' ) );
		add_filter( 'map_meta_cap', [ $this, 'map_meta_cap' ], 10, 4 );
		add_action( 'load-post.php', [ $this, 'load_post_screen' ] );
		add_filter( 'wp_insert_post_data', [ $this, 'keep_component_author' ], 10, 2 );
	}

	function trac_url() {
		return 'https://' . $this->trac . '.trac.wordpress.org';
	}

	function get_component_url( $component ) {
		if ( 'core' === $this->trac ) {
			// Core has a rewrite for /component/(.+) to a report.
			return $this->trac_url() . '/component/' . rawurlencode( $component );
		} elseif ( 'meta' === $this->trac ) {
			// Meta has the same report, but with no rewrite
			return $this->trac_url() . '/report/19?COMPONENT=' . rawurlencode( $component );
		} else {
			// Otherwise, just query for open tickets.
			return $this->trac_url() . '/query?status=!closed&component=' . rawurlencode( $component );
		}
	}

	function trac_name() {
		return ucfirst( $this->trac );
	}

	/**
	 * Returns the URL of a Slack channel in the WordPress workspace.
	 *
	 * @param string $channel_id Slack channel ID.
	 * @return string
	 */
	public function slack_channel_url( $channel_id ) {
		return 'https://wordpress.slack.com/archives/' . rawurlencode( $channel_id );
	}

	function init() {
		add_shortcode( 'trac-select', array( $this, 'shortcode_select' ) );
		add_shortcode( 'logged-in', array( $this, 'shortcode_logged_in' ) );
		add_shortcode( 'logged-out', array( $this, 'shortcode_logged_in' ) );

		$labels = array(
			'name' => 'Component Pages',
			'menu_name' => 'Components',
			'singular_name' => 'Component Page',
			'add_new' => 'Add New Page',
			'add_new_item' => 'Add New Page',
			'edit_item' => 'Edit Component',
			'new_item' => 'New Page',
			'view_item' => 'View Component Page',
			'search_items' => 'Search Components',
			'not_found' => 'No components found.',
			'not_found_in_trash' => 'No components found in trash.',
			'parent_item_colon' => 'Parent Component:',
			'all_items' => 'All Components',
		);

		register_post_type( self::POST_TYPE_NAME, array(
			'public' => true,
			'show_ui' => true,
			'labels' => $labels,
			'capabilities' => array(
				'create_posts'           => 'edit_others_posts',
				'delete_published_posts' => 'manage_options',
			),
			'menu_icon' => 'dashicons-admin-generic',
			'menu_position' => 19,
			'capability_type' => 'post',
			'map_meta_cap' => true,
			'hierarchical' => true,
			'supports' => array( 'title', 'editor', 'page-attributes', 'revisions', 'author' ),
			'register_meta_box_cb' => array( $this, 'register_meta_box_cb' ),
			'has_archive' => true,
			'rewrite' => array(
				'slug' => 'components',
				'with_front' => false,
				'feeds' => true,
				'pages' => true,
			),
			'delete_with_user' => false,
		) );
	}

	function pre_get_posts( $query ) {
		if ( $query->is_main_query() && $query->is_post_type_archive( self::POST_TYPE_NAME ) ) {
			$query->set( 'posts_per_page', -1 );
			$query->set( 'orderby', 'title' );
			$query->set( 'order', 'asc' );
			$query->set( 'order_components', true );
			add_action( 'the_posts', array( $this, 'order_components_into_tree' ), 10, 2 );
		}
	}

	function order_components_into_tree( $posts, $query ) {
		if ( ! $query->get( 'order_components' ) ) {
			return $posts;
		}
		// Poor man's hierarchy sort
		$parents = array_filter( wp_list_pluck( $posts, 'post_parent' ) );
		$new_ordering = array();
		foreach ( $posts as $post ) {
			if ( $post->post_parent ) {
				continue;
			}
			$new_ordering[] = $post;
			if ( in_array( $post->ID, $parents ) ) {
				foreach ( wp_list_filter( $posts, array( 'post_parent' => $post->ID ) ) as $child ) {
					$new_ordering[] = $child;
				}
			}
		}
		return $new_ordering;
		return $posts;
	}

	function page_is_component( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return false;
		}
		if ( $post->post_type != self::POST_TYPE_NAME ) {
			return false;
		}
		if ( $post->post_parent == 0 ) {
			return true;
		}
		if ( get_post_meta( $post->ID, '_page_is_subcomponent', true ) ) {
			return true;
		}
		return false;
	}

	function register_meta_box_cb( $post ) {
		if ( $post->post_status !== 'auto-draft' ) {
			add_meta_box( 'component-settings', 'Settings', array( $this, 'meta_box_cb' ) );
		}
	}

	function meta_box_cb( $post ) {
		wp_nonce_field( 'component-settings_' . $post->ID, 'component-settings-nonce', false );
		if ( $post->post_parent != 0 ) {
			echo '<p><label for="page-is-subcomponent"><input type="checkbox"' . checked( (bool) get_post_meta( $post->ID, '_page_is_subcomponent', true ), true, false ) . ' name="page-is-subcomponent" id="page-is-subcomponent" /> This page is a subcomponent</label></p>';
		}
		if ( ! $this->page_is_component( $post ) ) {
			return;
		}
		$value = get_post_meta( $post->ID, '_active_maintainers', true );
		if ( $this->can_edit_maintainers() ) {
			echo '<p><label for="active-maintainers">Active maintainers (WP.org usernames, comma-separated)</label> <input type="text" class="large-text" id="active-maintainers" name="active-maintainers" value="' . esc_attr( $value ) . '" /></p>';
		} else {
			echo '<p>Active maintainers: ' . ( $value ? esc_html( $value ) : 'none' ) . '</p>';
		}

		$slack_channel = get_post_meta( $post->ID, '_slack_channel', true );
		echo '<p><label for="slack-channel">Slack channel ID</label> <input type="text" class="large-text" id="slack-channel" name="slack-channel" value="' . esc_attr( $slack_channel ) . '" aria-describedby="slack-channel-description" /></p>';
		echo '<p class="description" id="slack-channel-description">The ID at the bottom of a public channel’s details in Slack, like C02RQBWTW. Anything else is ignored.</p>';
	}

	function save_post( $post_id, $post ) {
		if ( ! isset( $_POST['component-settings-nonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( $_POST['component-settings-nonce'], 'component-settings_' . $post->ID ) ) {
			return;
		}

		if ( $post->post_parent != 0 ) {
			update_post_meta( $post->ID, '_page_is_subcomponent', isset( $_POST['page-is-subcomponent'] ) );
		}

		if ( isset( $_POST['active-maintainers'] ) && $this->can_edit_maintainers() ) {
			update_post_meta( $post->ID, '_active_maintainers', sanitize_text_field( wp_unslash( $_POST['active-maintainers'] ) ) );
		}

		if ( isset( $_POST['slack-channel'] ) ) {
			$slack_channel = strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['slack-channel'] ) ) ) );
			// Only public channels, whose IDs start with C.
			if ( '' === $slack_channel || preg_match( '/^C[A-Z0-9]{8,}$/', $slack_channel ) ) {
				update_post_meta( $post->ID, '_slack_channel', $slack_channel );
			}
		}
	}

	function admin_menu() {
		remove_submenu_page( 'edit.php?post_type=component', 'post-new.php?post_type=component' );
	}

	function manage_posts_columns( $columns ) {
		return array_merge(
			array_slice( $columns, 0, 2 ),
			array( 'maintainers' => 'Maintainers' ),
			array_slice( $columns, 2 )
		);
	}

	function manage_posts_custom_column( $column_name, $post_id ) {
		switch ( $column_name ) {
			case 'maintainers' :
				echo esc_html( get_post_meta( $post_id, '_active_maintainers', true ) );
				break;
		}
	}

	/**
	 * Highlights a menu link to the components home page when on any constituent
	 * component page.
	 *
	 * @see WPorg_Handbook::highlight_menu_handbook_link()
	 *
	 * @param array $menu_items Array of sorted menu items.
	 * @return array
	 */
	public function highlight_menu_component_link( $menu_items ) {
		// Must be on a component archive or page.
		if ( ! is_post_type_archive( self::POST_TYPE_NAME ) && ! is_singular( self::POST_TYPE_NAME ) ) {
			return $menu_items;
		}

		// Menu must not have an item that is already noted as being current.
		$current_menu_item = wp_filter_object_list( $menu_items, array( 'current' => true ) );
		if ( $current_menu_item ) {
			return $menu_items;
		}

		$post_type_data = get_post_type_object( self::POST_TYPE_NAME );
		$post_type_slug = $post_type_data->rewrite['slug'];

		$page = get_page_by_path( $post_type_slug );
		if ( ! $page ) {
			return $menu_items;
		}

		$components_menu_item = wp_filter_object_list( $menu_items, array( 'object_id' => $page->ID ) );
		if ( ! $components_menu_item ) {
			return $menu_items;
		}

		// Add current-menu-item class to the components menu item.
		reset( $components_menu_item );
		$components_item_index = key( $components_menu_item );
		$menu_items[ $components_item_index ]->classes[] = 'current-menu-item';

		return $menu_items;
	}

	/**
	 * Allows component maintainers to edit their components if they are at least a Contributor.
	 *
	 * Only the per-post capabilities are mapped, and only against the post that
	 * was passed in. The plural `edit_others_posts` has no post to map against
	 * and is left alone; see load_post_screen() for how the edit form gets by
	 * without it.
	 *
	 * @param array  $required_caps The user's actual capabilities.
	 * @param string $cap           Capability name.
	 * @param int    $user_id       The user ID.
	 * @param array  $context       Context to the cap. Typically the object ID.
	 * @return array Primitive caps.
	 */
	public function map_meta_cap( $required_caps, $cap, $user_id, $context ) {
		if ( ! in_array( $cap, [ 'edit_post', 'publish_post' ], true ) ) {
			return $required_caps;
		}

		$post = isset( $context[0] ) ? get_post( $context[0] ) : null;
		if ( ! $post || self::POST_TYPE_NAME !== $post->post_type ) {
			return $required_caps;
		}

		if ( ! $this->is_maintainer( $user_id, $post->ID ) ) {
			return $required_caps;
		}

		return [ 'edit_posts' ];
	}

	/**
	 * Lets a maintainer save a component page they did not author.
	 *
	 * The edit form submits the page's existing author in a hidden field, and
	 * because it differs from the current user, core then requires the plural
	 * `edit_others_posts` before it saves. For a verified save or preview of a
	 * component the current user maintains, that field is dropped instead: core
	 * fills in the current user, asks for nothing more, and
	 * keep_component_author() puts the stored author back on the way in.
	 */
	public function load_post_screen() {
		// Nothing to work around: core accepts whatever author they submit.
		if ( current_user_can( 'edit_others_posts' ) ) {
			return;
		}

		if ( ! in_array( $_POST['action'] ?? '', [ 'editpost', 'preview' ], true ) ) {
			return;
		}

		$post_id = isset( $_POST['post_ID'] ) ? absint( $_POST['post_ID'] ) : 0;
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || self::POST_TYPE_NAME !== $post->post_type ) {
			return;
		}

		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'update-post_' . $post_id ) ) {
			return;
		}

		if ( ! $this->is_maintainer( get_current_user_id(), $post_id ) ) {
			return;
		}

		// Changing the author is not part of maintaining the page.
		$author = isset( $_POST['post_author'] ) ? (int) $_POST['post_author'] : 0;
		if ( ! empty( $_POST['post_author_override'] ) || $author !== (int) $post->post_author ) {
			return;
		}

		unset( $_POST['post_author'] );
	}

	/**
	 * Keeps a component page's author when someone editing by delegation saves it.
	 *
	 * Core only asks for `edit_others_posts` when a different author is submitted.
	 * A save that leaves the field out, such as Quick Edit or a maintainer's save
	 * from the edit form (see load_post_screen()), gets the current user as
	 * author instead, and a maintainer would take the page over without meaning
	 * to.
	 *
	 * @param array $data    Slashed, sanitized post data.
	 * @param array $postarr Slashed, sanitized, and processed post data, as passed to wp_insert_post().
	 * @return array Post data.
	 */
	public function keep_component_author( $data, $postarr ) {
		if ( self::POST_TYPE_NAME !== ( $data['post_type'] ?? '' ) || empty( $postarr['ID'] ) || ! is_user_logged_in() ) {
			return $data;
		}

		$existing = get_post( $postarr['ID'] );
		if ( ! $existing || (int) $data['post_author'] === (int) $existing->post_author ) {
			return $data;
		}

		if ( current_user_can( 'edit_others_posts' ) ) {
			return $data;
		}

		$data['post_author'] = $existing->post_author;

		return $data;
	}

	/**
	 * Whether a user is listed as an active maintainer of a component page.
	 *
	 * Logins are compared case-insensitively, as get_user_by() resolves them.
	 *
	 * @param int $user_id The user ID.
	 * @param int $post_id The component page ID.
	 * @return bool
	 */
	public function is_maintainer( $user_id, $post_id ) {
		$user = $user_id ? get_user_by( 'id', $user_id ) : false;
		if ( ! $user ) {
			return false;
		}

		foreach ( $this->get_component_maintainers_by_post( $post_id ) as $maintainer ) {
			if ( 0 === strcasecmp( $maintainer, $user->user_login ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the current user may change who maintains a component.
	 *
	 * Maintainers edit their page; who maintains it is decided by someone who can
	 * already edit every component page.
	 *
	 * @return bool
	 */
	public function can_edit_maintainers() {
		return current_user_can( 'edit_others_posts' );
	}

	function wp_enqueue_scripts() {
		wp_enqueue_style( 'make-core-trac', plugins_url( '/make-core.css', __FILE__ ), array(), 5 );
	}

	function wp_head() {
		if ( ! is_singular( self::POST_TYPE_NAME ) && ! is_post_type_archive( self::POST_TYPE_NAME ) ) {
			return;
		}
?>
<style>
.component-info .compact { display: none }
.postcontent { padding-left: 0; }
.component-info .meta .actions { display: none }
.component-info h3 { color: #333; font-size: 20px; margin: 30px 0 15px; font-weight: normal; }
.trac-summary { border-collapse: collapse; }
.trac-summary .count { text-align: right; width: auto; font-variant-numeric: tabular-nums; }
/* The theme drops the bottom border of every table's last row. */
.trac-summary tr:last-of-type td { border-bottom: 1px solid var(--wp--custom--color--border); }
.trac-summary .zero { color: var(--wp--preset--color--charcoal-4); }
.trac-summary tfoot td { font-weight: 700; }
#main ul.maintainers, #main ul.followers { list-style: none; padding: 0; margin: 0 }
ul.maintainers li, ul.followers li { display: inline-block; line-height: 36px; margin-right: 20px; margin-bottom: 10px }
ul.maintainers img, ul.followers img { float: left; margin-right: 10px; }
#main ul.ticket-list { list-style: none; margin: 0; padding: 0 }
ul.ticket-list li { margin-bottom: 4px }
ul.ticket-list .focus { display: inline-block; border-radius: 3px; background: #eee; padding: 2px 6px; margin-right: 4px }
.history.growing:before, .history.shrinking:before { font: 20px/1 dashicons; vertical-align: text-bottom; }
.history.growing:before { content: "\f142"; color: red }
.history.shrinking:before { content: "\f140"; color: green }
td.right, th.right { text-align: right; }
body.post-type-archive-component table th,
body.post-type-archive-component table td { vertical-align: middle; padding: 4px 8px; border-bottom: 1px solid #eee; }
body.post-type-archive-component table tr:last-child td { border-bottom: none; }
td.maintainers { padding-top: 4px; padding-bottom: 4px; height: 26px; }
td.maintainers img.avatar { margin-right: 5px; }
.component-tickets-header { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; column-gap: 1em; }
.component-info a[href^="https://wordpress.slack.com"] { word-break: normal; }
.post-type-archive-component table .component-slack { width: 1em; padding-left: 0; padding-right: 0; }
.component-slack a::before { vertical-align: -0.125em; margin-inline-end: 0; }
.post-type-archive-component table .right { white-space: nowrap; }
/* Trim the glyph's side bearings, and lift the down caret onto the digits' center. */
.post-type-archive-component td .history:before { margin-left: -7px; margin-right: -5px; }
.post-type-archive-component td .history.shrinking:before { position: relative; top: -1px; }
@media (max-width: 599px) {
	.post-type-archive-component table .component-slack { display: none; }
}
</style>
		<?php
	}

	function the_content( $content ) {
		global $wpdb;

		$post = get_post();
		if ( ! $this->page_is_component( $post ) || ! in_the_loop() || doing_action( 'wp_head' ) || ! did_action( 'wp_head' ) ) {
			return $content;
		}

		$component = str_replace( '&amp;', '&', $post->post_title );

		ob_start();

		if ( ! is_singular() ) {
			$this->ticket_table( $component );
			return ob_get_clean();
		}

		if ( $post->post_parent ) {
			$top_level = '<h4>This is a subcomponent of the <a href="' . esc_url( get_permalink( $post->post_parent ) ) . '">' . esc_html( get_post( $post->post_parent )->post_title ) . '</a> component.</h4>';
			$content = $top_level . "\n\n" . $content;
		}

		$subcomponents_query = new WP_Query( array(
			'post_type' => self::POST_TYPE_NAME,
			'post_status' => 'publish',
			'post_parent' => $post->ID,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => false,
			'meta_key' => '_page_is_subcomponent',
			'meta_value' => '1',
		) );

		$subcomponents = array();
		if ( $subcomponents_query->have_posts() ) {
			foreach ( $subcomponents_query->posts as $subcomponent ) {
				$subcomponents[ $subcomponent->ID ] = '<a href="' . esc_url( get_permalink( $subcomponent ) ) . '">' . esc_html( $subcomponent->post_title ) . '</a>';
			}
			echo wp_kses_post( wp_sprintf( '<h4>Subcomponents: %l.</h4>', $subcomponents ) );
		}

		$recent_posts = new WP_Query( array(
			'post_type' => 'post',
			'post_status' => 'publish',
			'posts_per_page' => 5,
			'tag_slug__in' => $post->post_name
		) );
		if ( $recent_posts->have_posts() ) {
			echo '<h3>Recent posts on the make/' . esc_html( $this->trac ) . " blog</h3>\n<ul>";
			while ( $recent_posts->have_posts() ) {
				$recent_posts->the_post();
				echo '<li><a href="' . esc_url( get_permalink() ) . '">' . esc_html( get_the_title() ) . '</a> (' . esc_html( get_the_date() ) . ")</li>\n";
			}
			echo '</ul>';
			echo '<p>View all posts tagged <a href="' . esc_url( get_term_link( $post->post_name, 'post_tag' ) ) . '">' . esc_html( $post->post_name ) . '</a>.</p>';
			wp_reset_postdata();
		}

		switch_to_blog( 34 ); // Blog ID of make/test
		$flow_posts = new WP_Query( array(
			'post_type' => 'post',
			'post_status' => 'publish',
			'posts_per_page' => 5,
			'tag_slug__in' => $post->post_name
		) );
		if ( $flow_posts->have_posts() ) {
			echo "<h3>Recent posts on the make/test blog</h3>\n<ul>";
			while ( $flow_posts->have_posts() ) {
				$flow_posts->the_post();
				echo '<li><a href="' . esc_url( get_permalink() ) . '">' . esc_html( get_the_title() ) . '</a> (' . esc_html( get_the_date() ) . ")</li>\n";
			}
			echo '</ul>';
			echo '<p>View all posts tagged <a href="' . esc_url( get_term_link( $post->post_name, 'post_tag' ) ) . '">' . esc_html( $post->post_name ) . '</a>.</p>';
			wp_reset_postdata();
		}
		restore_current_blog();

		$sub_pages = wp_list_pages( array( 'child_of' => $post->ID, 'post_type' => self::POST_TYPE_NAME, 'echo' => false, 'title_li' => false, 'exclude' => implode( ',', array_keys( $subcomponents ) ) ) );
		if ( $sub_pages ) {
			echo '<h3>Pages under ' . esc_html( get_the_title() ) . "</h3>\n";
			echo '<ul>' . wp_kses_post( $sub_pages ) . '</ul>';
			echo "\n\n";
		}

		$this->ticket_table( $component );

		$this->trac_content( $component );

		echo '<h3>Component maintainers</h3>';

		$maintainers = array();
		foreach ( $this->get_component_maintainers_by_post( $post->ID ) as $login ) {
			$maintainer = get_user_by( 'login', $login );
			if ( $maintainer ) {
				$maintainers[] = $maintainer;
			}
		}

		if ( $maintainers ) {
			echo '<p>Component maintainers:</p>';
			echo '<ul class="maintainers">';
			foreach ( $maintainers as $maintainer ) {
				printf( '<li><a href="//profiles.wordpress.org/%s/">%s %s</a></li>',
					esc_attr( $maintainer->user_nicename ),
					get_avatar( $maintainer->user_email, 36 ),
					esc_html( $maintainer->display_name ?: $maintainer->user_login )
				);
			}
			echo "</ul>\n\n";
		} else {
			echo '<p><strong>There are currently no maintainers of this component.</strong></p>';
		}

		echo '<p>Component maintainers are vital to keeping WordPress development running as smoothly as possible. They triage new tickets, look after existing ones, spearhead or mentor tasks, pitch new ideas, curate roadmaps, and provide feedback to other contributors. Longtime maintainers with a deep understanding of particular areas of ' . esc_html( $this->trac_name() ) . ' are always seeking to mentor others to impart their knowledge. Many contributors help maintain one or more components.</p>';

		echo '<h3>Help maintain this component</h3>';

		echo '<p>Want to help maintain this component? There are several ways to get involved.</p>';

		echo '<ul>';

		echo '<li><a href="' . esc_url( $this->get_component_url( $component ) ) . '">Find some open tickets to work on in Trac.</a></li>';

		$slack_channel = get_post_meta( $post->ID, '_slack_channel', true );
		if ( ! empty( $slack_channel ) ) {
			echo '<li><a href="' . esc_url( $this->slack_channel_url( $slack_channel ) ) . '">Join the discussion in the component’s Slack channel.</a></li>';
		}

		echo '<li>Start following this component by <a href="' . esc_url( "/{$this->trac}/notifications/" ) . '">adjusting your notifications</a>.</li>';

		echo "</ul>\n\n";

		$followers = $this->api->get_component_followers( $component );
		if ( $followers ) {
			$followers = "'" . implode( "', '", esc_sql( $followers ) ) . "'";
			$followers = $wpdb->get_results( "SELECT user_login, user_nicename, user_email FROM $wpdb->users WHERE user_login IN ($followers)" );
		}
		if ( $followers ) {
			echo '<p>Contributors following this component:</p>';
			echo '<ul class="followers">';
			foreach ( $followers as $follower ) {
				echo '<li><a title="' . esc_attr( $follower->user_login ) . '" href="//profiles.wordpress.org/' . esc_attr( $follower->user_nicename ) . '/">';
				echo get_avatar( $follower->user_email, 36 ) . '</a></li>';
			}
			echo '</ul>';
		}

		$content .= "\n\n" . '<div class="component-info">' . ob_get_clean() . '</div>';
		return $content;
	}


	function generate_component_breakdowns() {
		if ( isset( $this->breakdown_component_type, $this->breakdown_component_milestone_type, $this->breakdown_component_unreplied ) ) {
			return true;
		}

		$type_filled = array_fill_keys( array( 'defect (bug)', 'enhancement', 'feature request', 'task (blessed)' ), 0 );
		$rows = wp_cache_get( 'trac_tickets_by_component_type_milestone' );
		if ( ! $rows ) {
			if ( $this->trac_failed ) {
				return false;
			}
			$rows = $this->api->get_tickets_by_component_type_milestone();
			if ( ! $rows ) {
				$this->trac_failed = true;
				return false; // API error.
			}
			wp_cache_add( 'trac_tickets_by_component_type_milestone', $rows, '', 300 );
		}

		foreach ( $rows as $row ) {
			$row = (object) $row;
			if ( empty( $component_type[ $row->component ] ) ) {
				$component_type[ $row->component ] = $type_filled;
			}
			$component_type[ $row->component ][ $row->type ] += $row->count;

			if ( empty( $component_milestone_type[ $row->component ][ $row->milestone ] ) ) {
				$component_milestone_type[ $row->component ][ $row->milestone ] = $type_filled;
			}
			$component_milestone_type[ $row->component ][ $row->milestone ][ $row->type ] += $row->count;
		}

		$component_unreplied = wp_cache_get( 'trac_tickets_by_component_unreplied' );
		if ( ! $component_unreplied ) {
			$component_unreplied = $this->api->get_unreplied_ticket_counts_by_component() ?? false;
			wp_cache_add( 'trac_tickets_by_component_unreplied', $component_unreplied, '', 300 );
		}

		$this->breakdown_component_type = $component_type;
		$this->breakdown_component_milestone_type = $component_milestone_type;
		$this->breakdown_component_unreplied = $component_unreplied;

		return true;
	}

	function ticket_table( $component ) {
		$result = $this->generate_component_breakdowns();
		if ( ! $result ) {
			return;
		}

		$component_type = $this->breakdown_component_type;
		$component_milestone_type = $this->breakdown_component_milestone_type;
		$component_count = isset( $component_type[ $component ] ) ? array_sum( $component_type[ $component ] ) : 0;

		if ( is_singular() ) {
			$heading = 'No open tickets!';
			if ( $component_count ) {
				$heading = sprintf(
					/* translators: 1: Number of tickets. 2: Component name. */
					_n( '%1$s open ticket in the %2$s component', '%1$s open tickets in the %2$s component', $component_count ),
					(int) $component_count,
					$component
				);
			}

			echo '<div class="component-tickets-header"><h3>' . esc_html( $heading ) . '</h3>';
			echo '<a class="create-new-ticket button button-large button-primary" href="' . esc_url( 'https://login.wordpress.org/?redirect_to=' . urlencode( $this->trac_url() . '/newticket?component=' . urlencode( $component ) ) ) . '" rel="nofollow">Create a new ticket</a></div>';
		}

		if ( ! $component_count ) {
			return;
		}

		$history = $this->api->get_component_history( $component, self::last_x_days );
		if ( ! $history ) {
			$history = array( 'change' => 0 ); // Incorrect, but allows full page render.
		}

		$direction = '';
		if ( $history['change'] > 0 ) {
			$direction = ' growing';
		} elseif ( $history['change'] < 0 ) {
			$direction = ' shrinking';
		}
		$history_line = array();
		foreach ( $history as $action => $count ) {
			if ( ! $count || 'change' == $action ) {
				continue;
			}
			$history_line[] = $count . ' ' . $action;
		}

		$num_open_tickets_string = sprintf( _n( '%s open ticket', '%s open tickets', $component_count ), $component_count );

		$last_x = "<strong class='compact'>" . $num_open_tickets_string . ".</strong> Last " . self::last_x_days . " days: <span title='" . wp_sprintf( '%l', $history_line ) . "'>";
		$last_x .= '<span class="history' . $direction . '"></span>';
		$last_x .= sprintf( '%+d', $history['change'] ) . ' ' . _n( 'ticket', 'tickets', abs( $history['change'] ) ) . "</span>\n\n";

		if ( ! is_singular() ) {
			echo wp_kses_post( $last_x );
		}
		$milestones = $component_milestone_type[ $component ];
		// Most in need of triage first, then releases from the furthest out to the soonest.
		$triage_order = array_flip( array( '', 'WordPress.org', 'Awaiting Review', 'Future Release' ) );
		uksort(
			$milestones,
			static function ( $a, $b ) use ( $triage_order ) {
				$a = (string) $a;
				$b = (string) $b;

				return ( $triage_order[ $a ] ?? PHP_INT_MAX ) <=> ( $triage_order[ $b ] ?? PHP_INT_MAX ) ?: strnatcasecmp( $b, $a );
			}
		);

		echo '<table class="trac-summary">';
		echo '<thead><tr><th scope="col">Milestone</th>';
		foreach ( $component_type[ $component ] as $type => $count ) {
			if ( $count ) {
				echo '<th scope="col" class="count">' . esc_html( $type ) . '</th>';
			}
		}
		echo '</tr></thead><tbody>';
		foreach ( $milestones as $milestone => $type_count ) {
			echo '<tr><th scope="row">' . wp_kses_post(
				$this->trac_query_link(
					'' === (string) $milestone ? 'No milestone' : $milestone,
					array(
						'component' => $component,
						'milestone' => $milestone,
						'group'     => 'type',
					)
				)
			) . '</th>';
			foreach ( $type_count as $type => $count ) {
				if ( $component_type[ $component ][ $type ] ) {
					if ( $count ) {
						echo '<td class="count">' . wp_kses_post( $this->trac_query_link( $count, compact( 'component', 'milestone', 'type' ) ) ) . '</td>';
					} else {
						echo '<td class="count zero">0</td>';
					}
				}
			}
			echo '</tr>';
		}
		echo '</tbody><tfoot><tr><th scope="row">' . wp_kses_post( $this->trac_query_link( 'Total', array( 'component' => $component ) ) ) . '</th>';
		foreach ( $component_type[ $component ] as $type => $count ) {
			if ( $count ) {
				echo '<td class="count">' . wp_kses_post(
					$this->trac_query_link(
						$count,
						array(
							'component' => $component,
							'type'      => $type,
							'group'     => 'milestone',
						)
					)
				) . '</td>';
			}
		}
		echo "</tr></tfoot></table>\n\n";
		if ( is_singular() ) {
			echo wp_kses_post( $last_x );
		}
	}

	function trac_content( $component ) {
		$unreplied_tickets = $this->api->get_unreplied_tickets_by_component( $component );

		if ( $unreplied_tickets ) {
			$count = count( $unreplied_tickets );
			/* translators: %d: Number of tickets. */
			echo '<h3>' . sprintf( esc_html( _n( '%d ticket that has no replies', '%d tickets that have no replies', $count ) ), (int) $count ) . '</h3>';
			echo '<a href="' . esc_url(
				$this->trac_query(
					array(
						'component' => $component,
						'id'        => implode( ',', wp_list_pluck( $unreplied_tickets, 'id' ) ),
					)
				)
			) . '">View list on Trac</a>';
			$this->render_tickets( $unreplied_tickets );
		}

		$next_milestone = $this->api->get_tickets_in_next_milestone( $component );

		if ( $next_milestone ) {
			$count = count( $next_milestone );
			$next_milestone_object = (object) $next_milestone[0];
			echo '<h3>' . sprintf(
				/* translators: 1: Number of tickets, 2: Milestone name. */
				esc_html( _n( '%1$s ticket slated for %2$s', '%1$s tickets slated for %2$s', $count ) ),
				(int) $count,
				esc_html( $next_milestone_object->milestone )
			) . '</h3>';
			echo wp_kses_post(
				$this->trac_query_link(
					'View list in Trac',
					array(
						'component' => $component,
						'milestone' => $next_milestone_object->milestone,
					)
				)
			);
			$this->render_tickets( $next_milestone );
		}
	}

	function trac_query_link( $text, $args ) {
		return '<a href="' . esc_url( $this->trac_query( $args ) ) . '">' . esc_html( $text ) . '</a>';
	}

	function trac_query( $args ) {
		$args = array_map( 'urlencode', $args );
		if ( ! isset( $args['status'] ) ) {
			$args['status'] = '!closed';
		}
		return add_query_arg( $args, $this->trac_url() . '/query' );
	}

	function render_tickets( $tickets ) {
		echo '<ul class="ticket-list">';
		foreach ( $tickets as $ticket ) {
			$ticket = (object) $ticket;
			echo '<li><a href="' . esc_url( $this->trac_url() . '/ticket/' . $ticket->id ) . '">#' . (int) $ticket->id . '</a> &nbsp;' . esc_html( $ticket->summary );
			if ( ! empty( $ticket->focuses ) ) {
				echo ' <span class="focus">' . wp_kses_post( implode( '</span> <span class="focus">', array_map( 'esc_html', explode( ', ', $ticket->focuses ) ) ) ) . '</span>';
			}
			echo "</li>\n";
		}
		echo '</ul>';
	}

	function shortcode_logged_in( $attr, $content, $tag ) {
		if ( is_user_logged_in() == ( $tag == 'logged-in' ) ) {
			return $content;
		}
		return '';
	}

	function shortcode_select( $attr ) {
		ob_start();

		$topics = explode( ' ', $attr[0] );
		$both = in_array( 'focus', $topics ) && in_array( 'component', $topics );

		echo '<select class="tickets-by-topic" data-location="' . esc_url( $this->trac_url() . '/' ) . '">';
		if ( $both ) {
			$default = 'Select a focus or component';
		} elseif ( in_array( 'focus', $topics ) ) {
			$default = 'Select a focus';
		} else {
			$default = 'Select a component';
		}
		echo '<option value="" selected="selected">' . esc_html( $default ) . '</option>';
		if ( in_array( 'focus', $topics ) ) {
			$focuses = array( 'accessibility', 'admin', 'coding-standards', 'css', 'docs', 'javascript', 'multisite', 'performance', 'php-compatibility', 'privacy', 'rest-api', 'rtl', 'sustainability', 'template', 'ui', 'ui-copy' );
			
			foreach ( $focuses as $focus ) {
				echo '<option value="focus/' . esc_attr( rawurlencode( $focus ) ) . '">' . esc_html( $focus ) . ( $both ? ' (focus)' : '' ) . '</option>';
			}
		}
		if ( $both ) {
			echo '<option></option>';
		}
		if ( in_array( 'component', $topics ) ) {
			$components = $this->api->get_components();
			if ( $components ) {
				foreach ( $components as $component ) {
					echo '<option value="component/' . esc_attr( rawurlencode( $component ) ) . '">' . esc_html( $component ) . "</option>";
				}
			}
		}
		echo '</select>';
		return ob_get_clean();
	}

	/**
	 * Returns the last week's ticket history of a component, for its row in the component table.
	 *
	 * The first row fetches the histories of all components. Trac's side of the API is deployed
	 * separately: until it knows that call, each row asks for its own history.
	 *
	 * @param string $component Component name.
	 * @return array
	 */
	protected function get_component_row_history( $component ) {
		if ( ! isset( $this->component_histories ) ) {
			$histories                 = $this->api->get_component_histories( self::last_x_days );
			$this->component_histories = is_array( $histories ) ? $histories : false;
		}

		$no_history = array( 'change' => 0 );
		if ( is_array( $this->component_histories ) ) {
			return $this->component_histories[ $component ] ?? $no_history;
		}

		if ( ! $this->trac_failed ) {
			$history = $this->api->get_component_history( $component, self::last_x_days );
			if ( $history ) {
				return $history;
			}
			$this->trac_failed = true;
		}

		return $no_history; // Incorrect, but allows full table render.
	}

	/**
	 * Shortens how long the component table is cached when Trac data is missing from it.
	 *
	 * @param int $seconds Cache time in seconds.
	 * @return int
	 */
	public function component_table_cache_time( $seconds ) {
		if ( $this->trac_failed || false === $this->breakdown_component_unreplied ) {
			return min( $seconds, 60 );
		}

		return $seconds;
	}

	function component_table_row( $post ) {
		$result = $this->generate_component_breakdowns();
		if ( ! $result ) {
			return;
		}

		$component = str_replace( '&amp;', '&', $post->post_title );

		$history = $this->get_component_row_history( $component );

		static $once = true;
		if ( $once ) {
			$once = false;
			echo '<thead><tr><th>Component</th><th class="component-slack"><span class="screen-reader-text">Slack</span></th><th class="right">Tickets</th><th class="right">7 Days</th><th class="right">0&nbsp;Replies</th><th>Maintainers</th></tr></thead>';
		}

		$arrow = '';
		if ( $history['change'] ) {
			$direction = $history['change'] > 0 ? 'growing' : 'shrinking';
			$arrow = '<span class="history ' . $direction . '"></span>';
		}

		echo '<tr>';
		echo '<td>';
		if ( $post->post_parent ) {
			echo '&mdash;&nbsp;<a href="' . esc_url( get_permalink() ) . '">' . esc_html( $post->post_title ) . '</a>';
		} else {
			echo '<a href="' . esc_url( get_permalink() ) . '"><strong>' . esc_html( $post->post_title ) . '</strong></a>';
		}
		echo '</td>';

		echo '<td class="component-slack">';
		$slack_channel = get_post_meta( $post->ID, '_slack_channel', true );
		if ( ! empty( $slack_channel ) ) {
			echo '<a href="' . esc_url( $this->slack_channel_url( $slack_channel ) ) . '"><span class="screen-reader-text">Join the ' . esc_html( $component ) . ' Slack channel</span></a>';
		}
		echo '</td>';

		$open_tickets = 0;
		if ( ! empty( $this->breakdown_component_type[ $component ] ) ) {
			$open_tickets = array_sum( $this->breakdown_component_type[ $component ] );
		}
		echo '<td class="right"><a href="' . esc_url( $this->get_component_url( $component ) ) . '">' . (int) $open_tickets . '</a></td>';
		if ( $history['change'] ) {
			$count = sprintf( "%+d", $history['change'] );
			if ( $history['change'] > 0 ) {
				$count = $this->trac_query_link( $count, ['component' => $component, 'time' => date( 'm/d/y', strtotime( '-7 days' ) ) ] );
			}
			echo '<td class="right">' . wp_kses_post( $arrow ) . ' ' . wp_kses_post( $count ) . '</td>';
		} else {
			echo '<td></td>';
		}

		if ( isset( $this->breakdown_component_unreplied[ $component ] ) ) {
			$unreplied = $this->breakdown_component_unreplied[ $component ];
			echo '<td class="right">' . wp_kses_post(
				$this->trac_query_link(
					count( $unreplied ),
					array(
						'component' => $component,
						'id'        => implode( ',', $unreplied ),
					)
				)
			);
			echo ' <span style="color: red; font-weight: bold">!!</span></td>';
		} else {
			echo '<td></td>';
		}

		$maintainers = $this->get_component_maintainers_by_post( $post->ID );
		echo '<td class="no-grav maintainers">';
		foreach ( $maintainers as $maintainer ) {
			$maintainer = get_user_by( 'login', $maintainer );
			if ( ! $maintainer ) {
				continue;
			}

			echo '<a href="//profiles.wordpress.org/' . esc_attr( $maintainer->user_nicename ) . '/" title="' . esc_attr( $maintainer->display_name ) . '">' . get_avatar( $maintainer->user_email, 24 ) . "</a>";
		}
		echo '</td>';
		echo '</tr>';
	}

	function get_component_maintainers_by_post( $post_id ) {
		return array_filter( array_map( 'trim', explode( ',', get_post_meta( $post_id, '_active_maintainers', true ) ) ) );
	}

	function get_component_maintainers( $component ) {
		$component_page = get_page_by_title( $component, OBJECT, self::POST_TYPE_NAME );
		if ( $component_page ) {
			return $this->get_component_maintainers_by_post( $component_page->ID );
		} else {
			return array();
		}
	}
}
