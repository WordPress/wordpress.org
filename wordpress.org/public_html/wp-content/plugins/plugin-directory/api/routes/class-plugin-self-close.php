<?php
namespace WordPressdotorg\Plugin_Directory\API\Routes;

use WordPressdotorg\Plugin_Directory\Plugin_Directory;
use WordPressdotorg\Plugin_Directory\Admin\Status_Transitions;
use WordPressdotorg\Plugin_Directory\API\Base;
use WordPressdotorg\Plugin_Directory\Email\Plugin_Closed as Plugin_Closed_Email;
use WordPressdotorg\Plugin_Directory\Tools;

/**
 * An API endpoint for closing a particular plugin.
 *
 * @package WordPressdotorg_Plugin_Directory
 */
class Plugin_Self_Close extends Base {

	public function __construct() {
		register_rest_route( 'plugins/v1', '/plugin/(?P<plugin_slug>[^/]+)/self-close', [
			'methods'             => \WP_REST_Server::CREATABLE,
			'callback'            => [ $this, 'self_close' ],
			'args'                => [
				'plugin_slug' => [
					'validate_callback' => [ $this, 'validate_plugin_slug_callback' ],
				],
			],
			'permission_callback' => [ $this, 'permission_check_action' ],
			'wporg_capability'    => 'plugin_self_close',
			'wporg_action'        => 'self_close',
		] );

		add_filter( 'rest_pre_echo_response', [ $this, 'override_cookie_expired_message' ], 10, 3 );
	}

	/**
	 * Redirect back to the plugins page when this endpoint is accessed with an invalid nonce.
	 */
	function override_cookie_expired_message( $result, $obj, $request ) {
		if (
			is_array( $result ) && isset( $result['code'] ) &&
			preg_match( '!^/plugins/v1/plugin/([^/]+)/self-close$!', $request->get_route(), $m )
		) {
			if ( 'rest_cookie_invalid_nonce' == $result['code'] ) {
				wp_die( 'The link you have followed has expired.' );
			} elseif ( 'rest_forbidden' === $result['code'] || 'rest_cross_origin_write' === $result['code'] ) {
				wp_die( "Sorry, You can't do that." );
			}
		}

		return $result;
	}

	/**
	 * Endpoint to self-close a plugin.
	 *
	 * @param \WP_REST_Request $request The Rest API Request.
	 * @return bool True if the favoriting was successful.
	 */
	public function self_close( $request ) {
		$plugin = Plugin_Directory::get_plugin_post( $request['plugin_slug'] );
		$result = [
			'location' => wp_get_referer() ?: get_permalink( $plugin ),
		];
		header( 'Location: ' . $result['location'] );

		// Close the plugin.
		$plugin->post_status = 'closed';
		wp_update_post( $plugin );

		// Update the Metadata
		update_post_meta( $plugin->ID, '_closed', time() );
		update_post_meta( $plugin->ID, '_close_reason', 'author-request' );
		update_post_meta( $plugin->ID, 'plugin_closed_date', current_time( 'mysql' ) );

		// Add an audit-log entry as to why this has happened.
		Tools::audit_log(
			sprintf( 'Plugin closed. Reason: Author Self-close Request from %s', sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ) ),
			$plugin
		);

		// Archive translation project.
		Status_Transitions::set_translation_status( $plugin, 'inactive' );

		// Email all Plugin Committers.
		// Resolve by login, as the email class reads a numeric login as a user ID.
		$committers = array_filter(
			array_map(
				static fn ( $user_login ) => get_user_by( 'login', $user_login ),
				Tools::get_plugin_committers( $plugin->post_name )
			)
		);

		$email = new Plugin_Closed_Email( $plugin, $committers );
		$email->send();

		$result['closed'] = true;

		return $result;
	}
}
