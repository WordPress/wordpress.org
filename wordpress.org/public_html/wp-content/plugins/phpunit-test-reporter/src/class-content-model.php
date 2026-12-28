<?php
namespace PTR;
class Content_Model {

	/**
	 * Create custom post type to store the directories we need to process.
	 *
	 * @since 1.0.0
	 * @return  null
	 */
	public static function action_init_register_post_type() {
		register_post_type(
			'result',
			array(
				'labels'       => array(
					'name'          => __( 'Test Results', 'ptr' ),
					'singular_name' => __( 'Test Result', 'ptr' ),
				),
				'public'       => true,
				'has_archive'  => false,
				'show_in_rest' => true,
				'hierarchical' => true,
				'rewrite'      => array(
					'slug' => 'test-results',
				),
				'supports'     => array(
					'title',
					'editor',
					'author',
					'custom-fields',
					'page-attributes',
				),
				'map_meta_cap' => true,
				'capabilities' => array(
					'edit_post'          => 'edit_result',
					'edit_posts'         => 'edit_results',
					'edit_others_posts'  => 'edit_others_results',
					'publish_posts'      => 'publish_results',
					'read_post'          => 'read_result',
					'read_private_posts' => 'read_private_results',
					'delete_post'        => 'delete_result',
				),
			)
		);

		register_post_type(
			'rtc-perf-result',
			array(
				'labels'             => array(
					'name'          => __( 'RTC Performance Results', 'ptr' ),
					'singular_name' => __( 'RTC Performance Result', 'ptr' ),
				),
				'public'             => false,
				'show_ui'            => true,
				'show_in_rest'       => true,
				'hierarchical'       => false,
				'map_meta_cap'       => true,
				'capabilities'       => array(
					'edit_post'          => 'edit_rtc_perf_result',
					'edit_posts'         => 'edit_rtc_perf_results',
					'edit_others_posts'  => 'edit_others_rtc_perf_results',
					'publish_posts'      => 'publish_rtc_perf_results',
					'read_post'          => 'read_rtc_perf_result',
					'read_private_posts' => 'read_private_rtc_perf_results',
					'delete_post'        => 'delete_rtc_perf_result',
				),
				'supports'           => array(
					'title',
					'author',
					'custom-fields',
				),
			)
		);

		register_taxonomy(
			'php-version',
			array( 'result', 'rtc-perf-result' ),
			array(
				'labels'       => array(
					'name'          => __( 'PHP Versions', 'ptr' ),
					'singular_name' => __( 'PHP Version', 'ptr' ),
				),
				'hierarchical'               => false,
				'public'                     => false,
				'show_ui'                    => true,
				'show_admin_column'          => true,
				'show_in_nav_menus'          => false,
				'show_tagcloud'              => false,
				'show_in_rest'               => true,
			)
		);

		register_taxonomy(
			'db-version',
			array( 'result', 'rtc-perf-result' ),
			array(
				'labels'       => array(
					'name'          => __( 'Database Versions', 'ptr' ),
					'singular_name' => __( 'Database Version', 'ptr' ),
				),
				'hierarchical'               => false,
				'public'                     => false,
				'show_ui'                    => true,
				'show_admin_column'          => true,
				'show_in_nav_menus'          => false,
				'show_tagcloud'              => false,
				'show_in_rest'               => true,
			)
		);

		register_taxonomy(
			'report-result',
			array( 'result' ),
			array(
				'labels'       => array(
					'name'          => __( 'Result Status', 'ptr' ),
					'singular_name' => __( 'Result Status', 'ptr' ),
				),
				'hierarchical'               => false,
				'public'                     => false,
				'show_ui'                    => true,
				'show_admin_column'          => true,
				'show_in_nav_menus'          => false,
				'show_tagcloud'              => false,
				'show_in_rest'               => true,
			)
		);

	}

	/**
	 * Create a custom role to manage ability to create results
	 */
	public static function action_init_register_role() {
		if ( ! get_role( 'test-reporter' ) ) {
			add_role(
				'test-reporter',
				__( 'Test Reporter', 'ptr' ),
				array(
					'read' => true,
				)
			);
		}
		$reporter_caps = array(
			'edit_results',
			'publish_results',
			'edit_rtc_perf_results',
			'publish_rtc_perf_results',
		);
		$role          = get_role( 'test-reporter' );
		if ( $role ) {
			foreach ( $reporter_caps as $cap ) {
				if ( ! $role->has_cap( $cap ) ) {
					$role->add_cap( $cap );
				}
			}
		}
		$admin_caps    = array(
			'edit_results',
			'edit_others_results',
			'publish_results',
			'read_private_results',
			'edit_rtc_perf_results',
			'edit_others_rtc_perf_results',
			'publish_rtc_perf_results',
			'read_private_rtc_perf_results',
		);
		$role          = get_role( 'administrator' );
		if ( $role ) {
			foreach ( $admin_caps as $cap ) {
				if ( ! $role->has_cap( $cap ) ) {
					$role->add_cap( $cap );
				}
			}
		}
	}

}
