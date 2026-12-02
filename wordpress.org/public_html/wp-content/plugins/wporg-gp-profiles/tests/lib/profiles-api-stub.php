<?php
/**
 * Records the activities the plugin queues for profiles.wordpress.org, instead of sending them.
 *
 * @package wporg-gp-profiles
 */

namespace WordPressdotorg\Profiles;

/**
 * Stands in for `queue()` from `mu-plugins/pub/profile-helpers.php`, which isn't loaded in the test environment.
 *
 * @param array $args The request body.
 * @return bool Always true.
 */
function queue( array $args ): bool {
	$GLOBALS['wporg_gp_profiles_queued'][] = $args;

	return true;
}
