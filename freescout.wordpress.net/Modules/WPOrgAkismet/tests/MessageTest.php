<?php
/**
 * Tests for what Akismet is told about an email.
 *
 * @package WordPressdotorg\FreeScout\WPOrgAkismet
 */

declare( strict_types = 1 );

namespace Modules\WPOrgAkismet\Tests;

use App\Thread;
use Modules\WPOrgAkismet\Providers\WPOrgAkismetServiceProvider;
use Modules\WPOrgAkismet\Services\Message;
use WordPressdotorg\FreeScout\Tests\TestCase;

/**
 * Covers finding the sender's IP address, and the fields sent.
 */
final class MessageTest extends TestCase {

	/**
	 * Registers the module, for its list of WordPress.org's relays.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->app->register( WPOrgAkismetServiceProvider::class );
	}

	/**
	 * The sender's server is the one that handed the email to WordPress.org's servers.
	 *
	 * Older hops are written by the sender, so they can't be trusted; newer ones are WordPress.org's own.
	 *
	 * @return void
	 */
	public function test_sender_ip_is_the_server_before_wordpress_org(): void {
		$headers = "Received: from relay1.wordpress.org (relay1.wordpress.org [198.143.164.252])\r\n"
			. "\tby imap.wordpress.org with ESMTP id 1; Wed, 1 Oct 2026 10:00:03 +0000\r\n"
			. "Received: from mx.wordpress.org (mx.wordpress.org [10.0.0.5])\r\n"
			. "\tby relay1.wordpress.org with ESMTP id 2; Wed, 1 Oct 2026 10:00:02 +0000\r\n"
			. "Received: from mail-sor-f41.google.com (mail-sor-f41.google.com. [209.85.220.41])\r\n"
			. "\tby mx.wordpress.org (93.184.216.34) with ESMTPS id 3; Wed, 1 Oct 2026 10:00:01 +0000\r\n"
			. "Received: from clean.example.org (clean.example.org [93.184.216.34])\r\n"
			. "\tby mail-sor-f41.google.com with ESMTP id 4; Wed, 1 Oct 2026 10:00:00 +0000\r\n"
			. "Subject: Hello\r\n";

		$this->assertSame( '209.85.220.41', Message::sender_ip( $headers ) );
	}

	/**
	 * Only what the receiving server recorded counts, not the name the sender announced.
	 *
	 * @return void
	 */
	public function test_sender_ip_ignores_what_the_sender_announced(): void {
		// Postfix: the HELO comes first, the address it saw in parentheses.
		$this->assertSame( '93.184.216.34', Message::sender_ip( "Received: from [8.8.8.8] (unknown [93.184.216.34]) by mx.wordpress.org\r\n" ) );

		// A HELO claiming to be WordPress.org doesn't make a server one of its relays.
		$this->assertSame( '93.184.216.34', Message::sender_ip( "Received: from mx.wordpress.org (unknown [93.184.216.34]) by mx.wordpress.org\r\n" ) );

		// Sendmail without reverse DNS: the name is the HELO.
		$this->assertSame( '93.184.216.34', Message::sender_ip( "Received: from mx.wordpress.org ([93.184.216.34]) by mx.wordpress.org\r\n" ) );

		// Exim: the HELO is inside the parentheses.
		$this->assertSame( '93.184.216.34', Message::sender_ip( "Received: from [93.184.216.34] (helo=[8.8.8.8]) by mx.wordpress.org\r\n" ) );

		// An envelope sender's address naming LMTP doesn't make the newest hop local delivery.
		$headers = "Received: from sender.example (sender.example [203.0.113.50]) by smtp1.dca.wordpress.org (Postfix) with ESMTPS id 1 (envelope-from <\"a with LMTP\"@sender.example>)\r\n"
			. "Received: from forged.example.org (forged.example.org [93.184.216.34]) by sender.example\r\n";

		$this->assertSame( '203.0.113.50', Message::sender_ip( $headers ) );
	}

	/**
	 * A sending server that can't be read stops the search, since the sender may have written the headers below it.
	 *
	 * @return void
	 */
	public function test_unreadable_sending_server_stops_the_search(): void {
		$headers = "Received: from mx.wordpress.org by imap.wordpress.org with SMTP id 1\r\n"
			. "Received: from forged.example.org (forged.example.org [93.184.216.34]) by mx.wordpress.org\r\n";

		$this->assertNull( Message::sender_ip( $headers ) );

		// A HELO that claims LMTP below the topmost hop doesn't make it local delivery.
		$headers = "Received: from x by y with LMTP (sender.example [203.0.113.5]) by smtp1.dca.wordpress.org (Postfix) with ESMTPS id 1\r\n"
			. "Received: from forged.example.org (forged.example.org [93.184.216.34]) by evil.example.org\r\n";

		$this->assertNull( Message::sender_ip( "Received: from imap.wordpress.org by imap.wordpress.org with LMTP\r\n" . $headers ) );
	}

	/**
	 * Local delivery hands the email from a server to itself, and is skipped.
	 *
	 * @dataProvider data_local_delivery
	 *
	 * @param string $headers Raw email headers.
	 * @param string $ip      The sender's IP address.
	 * @return void
	 */
	public function test_local_delivery_is_skipped( string $headers, string $ip ): void {
		$this->assertSame( $ip, Message::sender_ip( $headers ) );
	}

	/**
	 * Local delivery with and without a "from" part.
	 *
	 * @return array
	 */
	public static function data_local_delivery(): array {
		return array(
			'without a sending server'       => array(
				"Received: by imap.wordpress.org with LMTP id 1; Wed, 1 Oct 2026 10:00:01 +0000\r\n"
					. "Received: from example.org (example.org [93.184.216.34]) by mx.wordpress.org\r\n",
				'93.184.216.34',
			),
			// Production's headers: Dovecot names the host itself, without an address.
			'naming itself, as Dovecot does' => array(
				"Delivered-To: dpo-at-wordpress-dot-org@freescout.wordpress.org\r\n"
					. "Received: from freescout.dca.wordpress.org\r\n"
					. "\tby freescout.dca.wordpress.org with LMTP\r\n"
					. "\tid DFSwNH3tDmsO+C0A8PBmkw\r\n"
					. "\t(envelope-from <bounce@email-forward.wordpress.org>)\r\n"
					. "\tfor <dpo-at-wordpress-dot-org@freescout.wordpress.org>; Tue, 01 Dec 2026 15:53:33 +0000\r\n"
					. "Received: from smtp1.dca.wordpress.org (smtp1.dca.wordpress.org [66.6.42.146])\r\n"
					. "\tby freescout.dca.wordpress.org (Postfix) with ESMTP id D20E25808FF\r\n"
					. "\tfor <dpo-at-wordpress-dot-org@freescout.wordpress.org>; Tue, 01 Dec 2026 15:53:33 +0000 (UTC)\r\n"
					. "Received: from sender-145.psu3.zcsend.net (sender-145.psu3.zcsend.net [135.84.81.145])\r\n"
					. "\t(using TLSv1.3 with cipher TLS_AES_256_GCM_SHA384 (256/256 bits)\r\n"
					. "\t key-exchange x25519 server-signature RSA-PSS (2048 bits) server-digest SHA256)\r\n"
					. "\t(No client certificate requested)\r\n"
					. "\tby smtp1.dca.wordpress.org (Postfix) with ESMTPS id 4jf55j1jp9z5wY8\r\n"
					. "\tfor <dpo@wordpress.org>; Tue, 01 Dec 2026 15:53:33 +0000\r\n",
				'135.84.81.145',
			),
		);
	}

	/**
	 * Servers write the sending address in different ways.
	 *
	 * @return void
	 */
	public function test_sender_ip_formats(): void {
		$this->assertSame( '93.184.216.34', Message::sender_ip( "Received: from [93.184.216.34] (helo=example.org)\r\n\tby mx.wordpress.org\r\n" ) );
		$this->assertSame( '93.184.216.34', Message::sender_ip( "Received: from example.org ([93.184.216.34] helo=example.org) by mx.wordpress.org\r\n" ) );

		// Exim's reverse DNS name identifies WordPress.org's relays.
		$this->assertSame( '93.184.216.34', Message::sender_ip( "Received: from relay1.wordpress.org ([198.143.164.252] helo=relay1) by imap.wordpress.org\r\nReceived: from example.org (example.org [93.184.216.34]) by relay1.wordpress.org\r\n" ) );
		$this->assertSame( '93.184.216.34', Message::sender_ip( "Received: from example.org (93.184.216.34) by mx.wordpress.org\r\n" ) );
		$this->assertSame( '2a00:1450:4864:20::22b', Message::sender_ip( "Received: from example.org (example.org [IPv6:2a00:1450:4864:20::22b]) by mx.wordpress.org\r\n" ) );
	}

	/**
	 * Without a public address, there's nothing to send.
	 *
	 * @return void
	 */
	public function test_no_sender_ip_without_a_public_address(): void {
		$this->assertNull( Message::sender_ip( "Received: from greenmail (greenmail [172.18.0.4]) by greenmail\r\nSubject: Hi\r\n" ) );
		$this->assertNull( Message::sender_ip( '' ) );
	}

	/**
	 * Akismet gets the sender and text of the email that started the conversation, whoever wrote last.
	 *
	 * @return void
	 */
	public function test_fields(): void {
		$conversation    = $this->create_conversation( $this->create_mailbox( 'Themes' ), $this->create_sender( 'jane@example.org' ) );
		$thread          = $this->create_thread( $conversation, Thread::TYPE_CUSTOMER, '<p>Please <b>review</b> it.</p>', null, '2026-10-01 10:00:00' );
		$thread->from    = 'jane@example.org';
		$thread->headers = "Received: from example.org (example.org [93.184.216.34]) by mx.wordpress.org\r\n";

		// FreeScout makes whoever replied last the conversation's sender.
		$conversation->customer_email = 'cc@example.org';

		// Notifications leave the app in the last agent's language.
		app()->setLocale( 'de' );

		$fields = Message::fields( $thread, 'My theme' );

		$this->assertSame( '93.184.216.34', $fields['user_ip'] );
		$this->assertSame( 'contact-form', $fields['comment_type'] );
		$this->assertSame( 'Jane Sender', $fields['comment_author'] );
		$this->assertSame( 'jane@example.org', $fields['comment_author_email'] );
		$this->assertSame( 'Please REVIEW it.', $fields['comment_content'] );
		$this->assertSame( 'My theme', $fields['contact_form_subject'] );
		$this->assertSame( '2026-10-01T10:00:00+00:00', $fields['comment_date_gmt'] );
		$this->assertSame( (string) config( 'app.url' ), $fields['blog'] );
		$this->assertSame( 'en', $fields['blog_lang'] );
	}

	/**
	 * Akismet gets the headers that tell mass mailings apart, as WordPress.org's servers last saw them.
	 *
	 * @return void
	 */
	public function test_header_fields(): void {
		$conversation    = $this->create_conversation( $this->create_mailbox( 'Themes' ), $this->create_sender( 'jane@example.org' ) );
		$thread          = $this->create_thread( $conversation, Thread::TYPE_CUSTOMER, 'Hi', null, '2026-10-01 10:00:00' );
		$thread->headers = "ARC-Authentication-Results: i=2; smtp1.dca.wordpress.org;\r\n\tdkim=pass header.d=example.org; spf=pass\r\n"
			. "Received: from example.org (example.org [93.184.216.34]) by smtp1.dca.wordpress.org\r\n"
			. "ARC-Authentication-Results: i=1; mx.example.org; spf=fail\r\n"
			. "X-Mailer: Mass Mailer 2.0\r\n"
			. "List-Unsubscribe: <https://example.org/unsubscribe>\r\n"
			. "Message-ID: <abc@example.org>\r\n";

		$fields = Message::fields( $thread, 'Hi' );

		$this->assertSame( 'i=2; smtp1.dca.wordpress.org; dkim=pass header.d=example.org; spf=pass', $fields['HTTP_ARC_AUTHENTICATION_RESULTS'] );
		$this->assertSame( 'Mass Mailer 2.0', $fields['user_agent'] );
		$this->assertSame( '<https://example.org/unsubscribe>', $fields['HTTP_LIST_UNSUBSCRIBE'] );
		$this->assertSame( '<abc@example.org>', $fields['HTTP_MESSAGE_ID'] );
		$this->assertArrayNotHasKey( 'HTTP_REPLY_TO', $fields );

		$thread->headers = "User-Agent: Thunderbird 140.0\r\n" . $thread->headers;

		$this->assertSame( 'Thunderbird 140.0', Message::fields( $thread, 'Hi' )['user_agent'] );

		// A sender's own results, on top when WordPress.org's servers added none, aren't passed on as theirs.
		$thread->headers = "ARC-Authentication-Results: i=3; mx.example.org; dkim=pass; spf=pass\r\n" . $thread->headers;

		$this->assertArrayNotHasKey( 'HTTP_ARC_AUTHENTICATION_RESULTS', Message::fields( $thread, 'Hi' ) );
	}

	/**
	 * Akismet requires an IP address.
	 *
	 * @return void
	 */
	public function test_no_fields_without_sender_ip(): void {
		$conversation = $this->create_conversation( $this->create_mailbox( 'Themes' ), $this->create_sender() );
		$thread       = $this->create_thread( $conversation, Thread::TYPE_CUSTOMER, 'Hi', null, '2026-10-01 10:00:00' );

		$this->assertNull( Message::fields( $thread, 'Hi' ) );
	}
}
