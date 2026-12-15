<?php
/**
 * Links to the helpdesk the plugins team emails authors from.
 *
 * @package WordPressdotorg\Plugin_Directory
 */

declare( strict_types = 1 );

namespace WordPressdotorg\Plugin_Directory\Tools;

use WP_User;

/**
 * Links to FreeScout's Plugins mailbox, `FREESCOUT_PLUGINS_MAILBOX_ID`.
 */
class Helpdesk {

	/**
	 * FreeScout's address, unless `FREESCOUT_URL` says otherwise.
	 *
	 * @var string
	 */
	const FREESCOUT_URL = 'https://freescout.wordpress.net/';

	/**
	 * The FreeScout agent the plugin directory writes as: wordpressdotorg's, which contributor stats don't credit.
	 *
	 * @var int
	 */
	const FREESCOUT_USER_ID = 81;

	/**
	 * The ID of FreeScout's Plugins mailbox.
	 *
	 * @return int 0 if it isn't configured.
	 */
	public static function freescout_mailbox_id(): int {
		$mailbox_id = defined( 'FREESCOUT_PLUGINS_MAILBOX_ID' ) ? (int) FREESCOUT_PLUGINS_MAILBOX_ID : 0;

		/**
		 * Filters the ID of FreeScout's Plugins mailbox.
		 *
		 * @param int $mailbox_id Mailbox ID.
		 */
		return (int) apply_filters( 'wporg_plugins_freescout_mailbox_id', $mailbox_id );
	}

	/**
	 * Whether FreeScout's Plugins mailbox is configured.
	 *
	 * @return bool
	 */
	public static function is_freescout(): bool {
		return self::freescout_mailbox_id() > 0;
	}

	/**
	 * The helpdesk's name.
	 *
	 * @return string
	 */
	public static function name(): string {
		return 'FreeScout';
	}

	/**
	 * A search of the Plugins mailbox.
	 *
	 * @param string $term What to search for.
	 * @return string URL.
	 */
	public static function search_url( string $term ): string {
		return self::freescout_url() . 'search?' . http_build_query(
			array(
				'q' => $term,
				'f' => array( 'mailbox' => self::freescout_mailbox_id() ),
			)
		);
	}

	/**
	 * The form for a new conversation with a plugin's author, from the Plugins mailbox.
	 *
	 * FreeScout's form can't be given a name, or copies, so the committers are recipients after the author, whom
	 * FreeScout copies on the conversation.
	 *
	 * @param WP_User  $author    The author.
	 * @param string[] $cc_emails The other committers' email addresses.
	 * @param string   $subject   Subject.
	 * @return string URL.
	 */
	public static function new_conversation_url( WP_User $author, array $cc_emails, string $subject ): string {
		return self::freescout_url() . 'mailbox/' . self::freescout_mailbox_id() . '/new-ticket?' . http_build_query(
			array(
				'to'      => implode( ',', array_merge( array( $author->user_email ), $cc_emails ) ),
				'subject' => $subject,
			)
		);
	}

	/**
	 * A conversation from WordPress.org's copy, in the helpdesk it's in: Help Scout's were never imported.
	 *
	 * @param int  $id        Conversation ID.
	 * @param int  $number    Conversation number, which HelpScout's links carry.
	 * @param bool $freescout Whether it's FreeScout's.
	 * @return string URL.
	 */
	public static function conversation_url( int $id, int $number, bool $freescout ): string {
		if ( ! $freescout ) {
			return 'https://secure.helpscout.net/conversation/' . $id . '/' . $number;
		}

		return self::freescout_url() . 'conversation/' . $id;
	}

	/**
	 * FreeScout's address, with a trailing slash.
	 *
	 * @return string
	 */
	public static function freescout_url(): string {
		return trailingslashit( defined( 'FREESCOUT_URL' ) && FREESCOUT_URL ? FREESCOUT_URL : self::FREESCOUT_URL );
	}
}
