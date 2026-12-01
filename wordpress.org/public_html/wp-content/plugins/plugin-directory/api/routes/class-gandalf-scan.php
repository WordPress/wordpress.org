<?php
/**
 * Gandalf scan callback REST route.
 *
 * @package WordPressdotorg_Plugin_Directory
 */

namespace WordPressdotorg\Plugin_Directory\API\Routes;

use WordPressdotorg\Plugin_Directory\API\Base;
use WordPressdotorg\Plugin_Directory\Jobs\Plugin_Scan_Gandalf;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;
use WP_Error;
use WP_Http;

/**
 * Callback endpoint for security scan results.
 *
 * @package WordPressdotorg_Plugin_Directory
 */
class Gandalf_Scan extends Base {

	/**
	 * Registers the callback route.
	 *
	 * The args carry the callback body schema, shared with the other directories.
	 */
	public function __construct() {
		register_rest_route(
			'plugins/v1',
			'/plugin/(?P<plugin_slug>[^/]+)/gandalf-scan',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'scan_callback' ],
				'permission_callback' => function ( $request ) {
					return $this->permission_check_api_bearer( $request, Plugin_Scan_Gandalf::SECRET_CONSTANT );
				},
				'args'                => array_merge(
					[
						'plugin_slug' => [
							'validate_callback' => [ $this, 'validate_plugin_slug_callback' ],
						],
					],
					Plugin_Scan_Gandalf::callback_args()
				),
			]
		);
	}

	/**
	 * Receive a security scan callback.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array|WP_Error Callback response, or an error.
	 */
	public function scan_callback( $request ) {
		// JSON body params outrank URL params in get_param(); the URL segment is the routed identity.
		$plugin = Plugin_Directory::get_plugin_post( $request->get_url_params()['plugin_slug'] );
		if ( ! $plugin ) {
			return new WP_Error(
				'plugin_not_found',
				__( 'Plugin not found.', 'wporg-plugins' ),
				[ 'status' => WP_Http::NOT_FOUND ]
			);
		}

		$data = $request->get_json_params();
		if ( ! is_array( $data ) ) {
			$error = new WP_Error(
				'invalid_gandalf_scan_callback',
				__( 'Invalid Gandalf scan callback.', 'wporg-plugins' ),
				[ 'status' => WP_Http::BAD_REQUEST ]
			);

			Plugin_Scan_Gandalf::record_invalid_callback( $plugin, $error );
			return $error;
		}

		// The payload must assert the same plugin the callback was routed to.
		if ( ( $data['slug'] ?? '' ) !== $plugin->post_name ) {
			$error = new WP_Error( 'invalid_gandalf_scan', 'Security scan callback slug does not match the plugin.', [ 'status' => WP_Http::BAD_REQUEST ] );
			Plugin_Scan_Gandalf::record_invalid_callback( $plugin, $error, sanitize_text_field( (string) ( $data['scan_id'] ?? '' ) ) );
			return $error;
		}

		$result = Plugin_Scan_Gandalf::handle_callback( $plugin, $data );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return [
			'success' => true,
		];
	}
}
