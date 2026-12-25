<?php
namespace WordPressdotorg\Plugin_Directory\API\Routes;

use WordPressdotorg\Plugin_Directory\Plugin_Directory;
use WordPressdotorg\Plugin_Directory\API\Base;

/**
 * SVN is a fascinating system, plugins.svn.wordpress.org is a fascinating implementation of it.
 *
 * We need to generate the SVN access file from the database, so that the SVN server knows who has permission.
 *
 * This API is not designed for public usage.
 *
 * @package WordPressdotorg_Plugin_Directory
 */
class SVN_Access extends Base {

	protected $svn_access_table;

	public function __construct() {
		$this->svn_access_table = PLUGINS_TABLE_PREFIX . 'svn_access';

		register_rest_route( 'plugins/v1', '/svn-access', array(
			'methods'             => \WP_REST_Server::READABLE,
			'callback'            => array( $this, 'generate_svn_access' ),
			'permission_callback' => array( $this, 'permission_check_internal_api_bearer' ),
		) );
	}

	/**
	 * Generates and prints the SVN access file for plugins.svn.
	 *
	 * Rather than returning a value, the file is echo'd directly to STDOUT, so it can be piped
	 * directly into a file. It exit()'s immediately.
	 *
	 * @param \WP_REST_Request $request The Rest API Request.
	 *
	 * @return bool false This method will return false if the SVN access file couldn't be generated.
	 */
	public function generate_svn_access( $request ) {
		global $wpdb;

		$access_data = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT path, user, access FROM %i ORDER BY CAST( path AS BINARY )',
				$this->svn_access_table
			),
			ARRAY_N
		);

		if ( empty( $access_data ) ) {
			return false;
		}

		$current_path  = null;
		$current_users = array();

		foreach ( $access_data as $datum ) {
			list( $path, $user, $access ) = $datum;

			if ( null !== $current_path && $path !== $current_path ) {
				$this->output_path_access( $current_path, $current_users );
				$current_users = array();
			}

			$current_path           = $path;
			$current_users[ $user ] = $access;
		}

		if ( null !== $current_path ) {
			$this->output_path_access( $current_path, $current_users );
		}

		exit();
	}

	/**
	 * Outputs the SVN access rules for a single repository path.
	 *
	 * @access private
	 *
	 * @param string $path  Repository path.
	 * @param array  $users Map of username to access level.
	 */
	private function output_path_access( $path, $users ) {
		$slug = ltrim( $path, '/' );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generates SVN authz config text, not HTML.
		echo "\n[/$slug]\n";

		foreach ( $users as $user => $access ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generates SVN authz config text, not HTML.
			echo "$user = $access\n";
		}
	}
}
