<?php
/**
 * Tests which Trac ticket a pull request is linked to.
 *
 * @package trac-pr
 */

declare( strict_types = 1 );

namespace WordPressdotorg\API\Trac\GithubPRs;

use PHPUnit\Framework\TestCase;

/**
 * Tests for the ticket detection of the GitHub to Trac syncer.
 */
class Trac_Determine_Ticket_Test extends TestCase {

	/**
	 * A ticket mentioned in code is not the pull request's ticket.
	 *
	 * @dataProvider data_bodies
	 *
	 * @param string      $body   A pull request body.
	 * @param array|false $expect The Trac and ticket it must link to, or false for none.
	 * @return void
	 */
	public function test_code_is_not_a_ticket_reference( string $body, array|false $expect ): void {
		$pr = (object) array(
			'title' => 'Trac: Build the notifications box from data',
			'body'  => $body,
			'base'  => (object) array( 'repo' => (object) array( 'full_name' => 'WordPress/wordpress.org' ) ),
			'head'  => (object) array(
				'label' => 'someone:update/notifications-box',
				'ref'   => 'update/notifications-box',
			),
		);

		$this->assertSame( $expect, determine_trac_ticket( $pr ) );
	}

	/**
	 * Supplies bodies with tickets in and out of code.
	 *
	 * @return array Bodies and the ticket each must link to.
	 */
	public function data_bodies(): array {
		$example = "The endpoint returns:\r\n\r\n```json\r\n{ \"url\": \"https://core.trac.wordpress.org/ticket/48\" }\r\n```\r\n";

		return array(
			'only in a fenced block'         => array( $example, false ),
			'only in a code span'            => array( 'Links look like `https://core.trac.wordpress.org/ticket/48`.', false ),
			'in a fenced block and outside'  => array( "Fixes https://meta.trac.wordpress.org/ticket/8123\r\n\r\n" . $example, array( 'meta', '8123' ) ),
			'after a backtick left unpaired' => array( "Use a ` here.\n\nFixes https://meta.trac.wordpress.org/ticket/8123 and `this`.", array( 'meta', '8123' ) ),
			'after a longer closing fence'   => array( "```\ncode\n````\nFixes https://meta.trac.wordpress.org/ticket/8123 and `this`.", array( 'meta', '8123' ) ),
			'after a one-line triple span'   => array( "```npm run build``` fails.\n\nFixes https://meta.trac.wordpress.org/ticket/8123", array( 'meta', '8123' ) ),
		);
	}
}
