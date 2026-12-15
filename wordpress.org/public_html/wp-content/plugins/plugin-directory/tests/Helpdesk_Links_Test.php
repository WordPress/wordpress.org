<?php
/**
 * Tests the links to the helpdesk the plugins team emails authors from.
 *
 * @package plugin-directory
 */

declare( strict_types = 1 );

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use WordPressdotorg\Plugin_Directory\Tools\Helpdesk;

/**
 * Tests for `Helpdesk`.
 *
 * @group plugin-directory
 */
#[Group( 'plugin-directory' )]
class Helpdesk_Links_Test extends TestCase {

	/**
	 * Filter that sets FreeScout's Plugins mailbox, while it's added.
	 *
	 * @var Closure|null
	 */
	protected ?Closure $mailbox_filter = null;

	/**
	 * Removes the mailbox filter.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ( $this->mailbox_filter ) {
			remove_filter( 'wporg_plugins_freescout_mailbox_id', $this->mailbox_filter );
			$this->mailbox_filter = null;
		}

		parent::tearDown();
	}

	/**
	 * Links search FreeScout's mailbox, and open a new conversation in it with every committer; Help Scout's old conversations keep their links.
	 *
	 * @return void
	 */
	public function test_links_to_freescout(): void {
		$this->mailbox_filter = static function (): int {
			return 3;
		};
		add_filter( 'wporg_plugins_freescout_mailbox_id', $this->mailbox_filter );

		$this->assertTrue( Helpdesk::is_freescout() );
		$this->assertSame( 'FreeScout', Helpdesk::name() );
		$this->assertSame( 'https://freescout.wordpress.net/search?q=jane%40example.org&f%5Bmailbox%5D=3', Helpdesk::search_url( 'jane@example.org' ) );
		$this->assertSame( 'https://freescout.wordpress.net/conversation/42', Helpdesk::conversation_url( 42, 12345, true ) );
		$this->assertSame( 'https://secure.helpscout.net/conversation/1000000028/12345', Helpdesk::conversation_url( 1000000028, 12345, false ) );
		$this->assertSame(
			'https://freescout.wordpress.net/mailbox/3/new-ticket?to=jane%40example.org%2Cbob%40example.org&subject=Review+in+Progress%3A+My+Plugin',
			Helpdesk::new_conversation_url( $this->author(), array( 'bob@example.org' ), 'Review in Progress: My Plugin' )
		);
	}

	/**
	 * A plugin author.
	 *
	 * @return WP_User
	 */
	protected function author(): WP_User {
		$author               = new WP_User();
		$author->display_name = 'Jane Author';
		$author->user_email   = 'jane@example.org';

		return $author;
	}
}
