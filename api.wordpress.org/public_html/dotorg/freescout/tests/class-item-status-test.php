<?php
/**
 * Tests for the status lines of plugins and themes in the sidebar.
 *
 * @package WordPressdotorg\API\FreeScout
 */

declare( strict_types = 1 );

namespace WordPressdotorg\API\FreeScout;

use PHPUnit\Framework\TestCase;

/**
 * Tests for get_item_status().
 */
class Item_Status_Test extends TestCase {

	/**
	 * Published plugins and themes have no status line, and are open until two years without an update.
	 *
	 * @return void
	 */
	public function test_published_has_no_status(): void {
		$this->assertSame( array( 'tone' => 'open' ), get_item_status( 'publish' ) );
		$this->assertSame( array( 'tone' => 'open' ), get_item_status( 'publish', '', '', '', time() - YEAR_IN_SECONDS ) );
		$this->assertSame( array( 'tone' => 'inactive' ), get_item_status( 'publish', '', '', '', time() - 3 * YEAR_IN_SECONDS ) );
	}

	/**
	 * Only published items go gray when not updated in two years.
	 *
	 * @return void
	 */
	public function test_old_unpublished_keeps_its_tone(): void {
		$this->assertSame( 'requested', get_item_status( 'pending', '', '', '', time() - 3 * YEAR_IN_SECONDS )['tone'] );
	}

	/**
	 * Unknown statuses have neither a tone nor a status line.
	 *
	 * @return void
	 */
	public function test_unknown_status(): void {
		$this->assertSame( array(), get_item_status( 'future' ) );
	}

	/**
	 * Each status has words, a tone, and but for delisted themes, an icon.
	 *
	 * @dataProvider data_statuses
	 *
	 * @param string $post_status Post status.
	 * @param string $icon        Icon.
	 * @param string $text        Text.
	 * @param string $tone        Tone.
	 * @return void
	 */
	public function test_status( string $post_status, string $icon, string $text, string $tone ): void {
		$this->assertSame(
			array(
				'tone'   => $tone,
				'status' => array_filter(
					array(
						'icon' => $icon,
						'text' => $text,
					)
				),
			),
			get_item_status( $post_status )
		);
	}

	/**
	 * Data provider.
	 *
	 * @return array
	 */
	public static function data_statuses(): array {
		return array(
			'new'       => array( 'new', '⏳', 'Pending initial review', 'requested' ),
			'pending'   => array( 'pending', '🔍', 'In review', 'requested' ),
			'approved'  => array( 'approved', '✅', 'Approved', 'approved' ),
			'closed'    => array( 'closed', '🔒', 'Closed', 'closed' ),
			'disabled'  => array( 'disabled', '🔒', 'Disabled', 'closed' ),
			'rejected'  => array( 'rejected', '🚫', 'Rejected', 'rejected' ),
			'draft'     => array( 'draft', '⏳', 'In review or rejected', 'requested' ),
			'suspended' => array( 'suspend', '⛔', 'Suspended', 'closed' ),
			'delisted'  => array( 'delist', '', 'Delisted', 'inactive' ),
		);
	}

	/**
	 * A closed or disabled plugin's reason picks its icon.
	 *
	 * @return void
	 */
	public function test_close_reason(): void {
		$this->assertSame(
			array(
				'icon' => '🛡️',
				'text' => 'Closed: Security issue',
			),
			get_item_status( 'closed', '', 'security-issue' )['status']
		);

		$this->assertSame(
			array(
				'icon' => '™️',
				'text' => 'Disabled: Licensing trademark violation',
			),
			get_item_status( 'disabled', '', 'licensing-trademark-violation' )['status']
		);
	}

	/**
	 * A reason without an icon is still named.
	 *
	 * @return void
	 */
	public function test_unknown_close_reason(): void {
		$this->assertSame(
			array(
				'icon' => '🔒',
				'text' => 'Closed: Some new reason',
			),
			get_item_status( 'closed', '', 'some-new-reason' )['status']
		);
	}

	/**
	 * The reviewer of a plugin in review follows its status.
	 *
	 * @return void
	 */
	public function test_reviewer(): void {
		$this->assertSame( 'In review · Assigned to Priya Shah', get_item_status( 'pending', 'Priya Shah' )['status']['text'] );
		$this->assertSame( 'Pending initial review · Assigned to Priya Shah', get_item_status( 'new', 'Priya Shah' )['status']['text'] );
	}

	/**
	 * Why a plugin was rejected is in the tooltip.
	 *
	 * @return void
	 */
	public function test_rejection_reason(): void {
		$this->assertSame( 'Duplicate (copy) of another Plugin', get_item_status( 'rejected', '', '', 'Duplicate (copy) of another Plugin' )['status']['tooltip'] );
	}
}
