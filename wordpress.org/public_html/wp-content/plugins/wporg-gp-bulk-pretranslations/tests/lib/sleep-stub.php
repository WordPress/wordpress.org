<?php
/**
 * Replaces sleep() for the plugin, so that the tests don't wait.
 *
 * @package wporg-gp-bulk-pretranslations
 */

namespace WordPressdotorg\GlotPress\Bulk_Pretranslations;

/**
 * Records the wait.
 *
 * @param int $seconds The number of seconds.
 *
 * @return int
 */
function sleep( int $seconds ): int {
	$GLOBALS['wporg_gp_bulk_pretranslations_waits'][] = $seconds;

	return 0;
}
