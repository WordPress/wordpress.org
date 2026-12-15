<?php
/**
 * Records profile activity calls when the Profiles mu-plugin is not loaded.
 *
 * @package WordPressdotorg\Photo_Directory
 */

declare( strict_types = 1 );

namespace WordPressdotorg\Profiles;

/**
 * Records a queued activity request.
 *
 * @param array $args Request arguments.
 * @return bool
 */
function queue( array $args ): bool {
	\Activity_Test::record_activity( 'queue', $args );

	return true;
}
