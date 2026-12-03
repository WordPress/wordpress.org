<?php
/**
 * Gandalf scan callback REST route.
 *
 * @package WordPressdotorg_Plugin_Directory
 */

namespace WordPressdotorg\Plugin_Directory\API\Routes;

use WordPressdotorg\Plugin_Directory\Jobs\Plugin_Scan_Gandalf;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;
use WordPressdotorg\Release_Scan\Callback_Controller;

require_once WPMU_PLUGIN_DIR . '/pub/release-scan/class-callback-controller.php';

/**
 * Callback endpoint for security scan results.
 *
 * @package WordPressdotorg_Plugin_Directory
 */
class Gandalf_Scan extends Callback_Controller {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->namespace    = 'plugins/v1';
		$this->package_base = 'plugin';
		$this->rest_base    = 'gandalf-scan';
		$this->scan         = Plugin_Scan_Gandalf::class;

		$this->register_routes();
	}

	/**
	 * Return the plugin post with the given slug.
	 *
	 * @param string $slug The plugin slug.
	 * @return \WP_Post|null The plugin post, or null when there is none.
	 */
	protected function get_package( string $slug ): ?\WP_Post {
		$plugin = Plugin_Directory::get_plugin_post( $slug );

		return $plugin instanceof \WP_Post ? $plugin : null;
	}
}
