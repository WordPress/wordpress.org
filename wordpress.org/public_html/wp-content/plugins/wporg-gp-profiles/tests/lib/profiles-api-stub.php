<?php
/**
 * Records the activities the plugin queues for profiles.wordpress.org, instead of sending them.
 *
 * @package wporg-gp-profiles
 */

namespace WordPressdotorg\Profiles;

/**
 * Stands in for `queue()` from `mu-plugins/pub/profile-helpers.php`, which isn't loaded in the test environment.
 * If that file is ever loaded there, this stub has to go, or PHP fails on the redeclared function.
 *
 * @param array $args The request body.
 * @return bool Always true.
 */
function queue( array $args ): bool {
	$GLOBALS['wporg_gp_profiles_queued'][] = $args;

	return true;
}
