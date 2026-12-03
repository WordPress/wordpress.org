<?php
/**
 * The notice committers get when one of them closes their plugin.
 *
 * @package WordPressdotorg\Plugin_Directory\Email
 */

declare( strict_types = 1 );

namespace WordPressdotorg\Plugin_Directory\Email;

/**
 * Tells a committer that the plugin was closed at a committer's request.
 */
class Plugin_Closed extends Base {

	/**
	 * The subject, without the directory's prefix.
	 *
	 * @return string
	 */
	public function subject(): string {
		return sprintf(
			/* translators: %s: Plugin Name */
			__( '%s has been closed', 'wporg-plugins' ),
			$this->plugin_title()
		);
	}

	/**
	 * The message, without the directory's signature.
	 *
	 * @return string
	 */
	public function body(): string {
		/* translators: 1: Author name 2: Date, 3: Plugin Name 4: Plugin team email address. */
		$email_text = __(
			'As requested by %1$s on %2$s, %3$s has been closed in the WordPress Plugin Directory.

Closing your plugin is intended to be a permanent action. You will not be able to reopen it without contacting the plugins team.

If you believe this closure to be in error, please email %4$s and explain why you feel your plugin should be re-opened.',
			'wporg-plugins'
		);

		return sprintf(
			$email_text,
			$this->user_text( $this->who ),
			gmdate( 'Y-m-d H:i:s \G\M\T' ),
			$this->plugin_title(),
			PLUGIN_TEAM_EMAIL
		);
	}
}
