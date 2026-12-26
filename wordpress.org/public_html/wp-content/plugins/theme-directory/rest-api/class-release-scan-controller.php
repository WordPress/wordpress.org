<?php
/**
 * REST endpoint the scanner reports the results of theme scans to.
 *
 * @package WordPressdotorg\Theme_Directory\Rest_API
 */

declare( strict_types = 1 );

namespace WordPressdotorg\Theme_Directory\Rest_API;

use WordPressdotorg\Release_Scan\Callback_Controller;
use WordPressdotorg\Theme_Directory\Jobs\Release_Scan;

require_once WPMU_PLUGIN_DIR . '/pub/release-scan/class-callback-controller.php';

/**
 * Receives the results of theme scans.
 *
 * @package WordPressdotorg\Theme_Directory\Rest_API
 */
class Release_Scan_Controller extends Callback_Controller {

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->namespace    = 'themes/v1';
		$this->package_base = 'theme';
		$this->rest_base    = 'release-scan';
		$this->scan         = Release_Scan::class;

		$this->register_routes();
	}

	/**
	 * Return the post of a theme in the directory.
	 *
	 * @param string $slug The theme slug.
	 * @return \WP_Post|null The theme post, or null when the directory has no such theme.
	 */
	protected function get_package( string $slug ): ?\WP_Post {
		$themes = get_posts(
			array(
				'name'           => $slug,
				'post_type'      => 'repopackage',
				'post_status'    => array( 'publish', 'pending', 'draft', 'future', 'trash', 'suspend', 'delist' ),
				'posts_per_page' => 1,
			)
		);

		return $themes ? $themes[0] : null;
	}
}

new Release_Scan_Controller();
