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

/**
 * Records a generic activity entry.
 *
 * @param string     $component Activity component.
 * @param string     $type      Activity type.
 * @param int|string $user      User ID, login, or slug.
 * @param array      $args      Activity arguments.
 * @return bool
 */
function add_activity( string $component, string $type, $user, array $args ): bool {
	\Activity_Test::record_activity(
		'add_activity',
		array(
			'component' => $component,
			'type'      => $type,
			'user'      => $user,
		) + $args
	);

	return true;
}
