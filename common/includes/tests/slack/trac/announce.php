<?php
/**
 * Tests for who can notify a Slack channel.
 *
 * @package WordPressdotorg\Slack\Announce
 */

declare( strict_types = 1 );

require_once dirname( __DIR__, 3 ) . '/slack/announce/lib.php';

use function Dotorg\Slack\Announce\is_user_whitelisted;

/**
 * Tests for Dotorg\Slack\Announce\is_user_whitelisted().
 */
class Test_Slack_Announce extends \PHPUnit\Framework\TestCase {

	/**
	 * AI team maintainers can notify #core-ai, but do not gain access to #core.
	 */
	public function test_ai_maintainer_can_announce_in_core_ai_only() {
		$this->assertTrue( is_user_whitelisted( 'dkotter', 'core-ai' ) );
		$this->assertFalse( is_user_whitelisted( 'dkotter', 'core' ) );
	}
}
