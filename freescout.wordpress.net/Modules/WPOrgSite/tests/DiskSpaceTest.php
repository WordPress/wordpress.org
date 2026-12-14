<?php
/**
 * Tests for the disk space on Manage » System » Status.
 *
 * @package WordPressdotorg\FreeScout\WPOrgSite
 */

declare( strict_types = 1 );

namespace Modules\WPOrgSite\Tests;

use Modules\WPOrgSite\Providers\WPOrgSiteServiceProvider;
use Modules\WPOrgSite\Services\DiskSpace;
use WordPressdotorg\FreeScout\Tests\TestCase;

/**
 * Covers the row after Info that says how much of the attachments' disk is free and used.
 */
final class DiskSpaceTest extends TestCase {

	/**
	 * Registers the module.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->app->register( WPOrgSiteServiceProvider::class );
	}

	/**
	 * The status page shows the free, used, and total space of the disk that holds storage/app.
	 *
	 * @return void
	 */
	public function test_status_page_shows_disk_space(): void {
		ob_start();
		\Eventy::action( 'system.status.after_info_table' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Attachments (' . storage_path( 'app' ) . ')', $html );
		$this->assertMatchesRegularExpression( '/[\d,]+\.\d\dGB free, [\d,]+\.\d\dGB used \(\d+%\), of [\d,]+\.\d\dGB/', $html );
	}

	/**
	 * A disk PHP can't read is reported as such rather than breaking the page.
	 *
	 * @return void
	 */
	public function test_unreadable_disk_is_null(): void {
		$this->assertNull( DiskSpace::of( '/nonexistent/wporgsite-disk-space' ) );
	}
}
