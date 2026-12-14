<?php
/**
 * Space on the disk FreeScout stores attachments on.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Services;

/**
 * Reads how much of a disk is free and used, for Manage » System » Status.
 */
final class DiskSpace {

	/**
	 * Free, used, and total bytes of the disk a path is on.
	 *
	 * @param string $path Path on the disk.
	 * @return array{free: float, used: float, total: float}|null Null if the disk can't be read, like outside `open_basedir`.
	 */
	public static function of( string $path ): ?array {
		try {
			$free  = disk_free_space( $path );
			$total = disk_total_space( $path );
		} catch ( \Throwable $e ) {
			return null;
		}

		if ( false === $free || false === $total || $total <= 0 ) {
			return null;
		}

		return array(
			'free'  => $free,
			'used'  => $total - $free,
			'total' => $total,
		);
	}
}
