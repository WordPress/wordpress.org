<?php
/**
 * Looks up a plugin's conversations in WordPress.org's copy of the helpdesk.
 *
 * @package WordPressdotorg\Plugin_Directory
 */

namespace WordPressdotorg\Plugin_Directory\Tools;

use WordPressdotorg\Plugin_Directory\Admin\Status_Transitions;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;

/**
 * Looks up a plugin's conversations in the copy of the helpdesk that WordPress.org keeps.
 */
class Helpdesk_Emails {

	/**
	 * Fetch the slug a post's emails may also be recorded against.
	 *
	 * A rejected plugin's slug is wrapped to free up the original slug, so emails for
	 * it may still be recorded against the unwrapped one. That's only true for as long
	 * as no other plugin holds the unwrapped slug.
	 *
	 * @param string $post_name The post slug.
	 * @param int    $post_id   The post ID.
	 * @return string The unwrapped slug, or $post_name if it isn't this post's to claim.
	 */
	protected static function get_unwrapped_slug( $post_name, $post_id ) {
		$unwrapped = preg_replace( Status_Transitions::REJECTED_SLUG_REGEX, '$1', $post_name );
		if ( ! $unwrapped || $unwrapped === $post_name ) {
			return $post_name;
		}

		$owner = Plugin_Directory::get_plugin_post( $unwrapped );
		if ( $owner && (int) $owner->ID !== (int) $post_id ) {
			return $post_name;
		}

		return $unwrapped;
	}

	/**
	 * Fetch the list of known helpdesk emails for a given post.
	 *
	 * These are the conversations that mention the plugin, in their subject or any message, whoever wrote it. That
	 * doesn't make them the plugin's: use get_review_emails() for anything shown or sent to its author.
	 *
	 * @param \WP_Post $post    The post to fetch emails for.
	 * @param array    $filters Optional. A `limit`, a `user_id`, and columns to match with LIKE.
	 * @return array|object|false The conversations; with a limit of 1, the newest, or false.
	 */
	public static function get_emails( $post, $filters = array() ) {
		global $wpdb;

		$limit = 999;
		if ( isset( $filters['limit'] ) ) {
			$limit = absint( $filters['limit'] );
			unset( $filters['limit'] );
		}

		// Trim off the rejected prefix/suffix.
		$slug   = self::get_unwrapped_slug( $post->post_name, $post->ID );
		$wheres = '';

		foreach ( $filters as $key => $value ) {
			$wheres .= 'user_id' === $key
				? $wpdb->prepare( 'AND emails.user_id = %d ', $value )
				: $wpdb->prepare( 'AND emails.%i LIKE %s ', $key, '%' . $value . '%' );
		}

		/*
		 * Newest first. An imported conversation shares `created` with its lingering HelpScout copy, so FreeScout's comes
		 * first, then the higher ID.
		 */
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Its own table; each condition in $wheres is prepared.
		$emails = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT emails.*,
						EXISTS( SELECT 1 FROM %i helpdesk WHERE helpdesk.helpscout_id = emails.id AND helpdesk.meta_key = 'helpdesk' AND helpdesk.meta_value = 'freescout' ) AS freescout
					FROM %i emails
						JOIN %i meta ON emails.id = meta.helpscout_id
					WHERE meta.meta_key = 'plugins' AND meta.meta_value IN( %s, %s )
						$wheres
					ORDER BY emails.`created` DESC, `freescout` DESC, emails.`id` DESC
					LIMIT %d",
				"{$wpdb->base_prefix}helpscout_meta",
				"{$wpdb->base_prefix}helpscout",
				"{$wpdb->base_prefix}helpscout_meta",
				$slug,
				$post->post_name,
				$limit
			)
		);
		// phpcs:enable

		foreach ( $emails as &$email ) {
			$email->freescout = (bool) $email->freescout;
			$email->url       = Helpdesk::conversation_url( (int) $email->id, (int) $email->number, $email->freescout );
		}

		if ( 1 === $limit ) {
			return reset( $emails );
		}

		return $emails;
	}

	/**
	 * Fetch a plugin's review conversations: the "Review in Progress" ones with its author, newest first.
	 *
	 * @param \WP_Post $post    The plugin post.
	 * @param array    $filters Further filters, as for get_emails(); the subject and the author can't be changed.
	 * @return array|object|false The conversations; with a limit of 1, the newest, or false.
	 */
	public static function get_review_emails( $post, $filters = array() ) {
		// Conversations whose sender has no account are recorded with a user ID of 0.
		if ( ! (int) $post->post_author ) {
			return 1 === absint( $filters['limit'] ?? 999 ) ? false : array();
		}

		return self::get_emails(
			$post,
			array(
				'subject' => 'Review in Progress:',
				'user_id' => (int) $post->post_author,
			) + $filters
		);
	}

	/**
	 * Monitors post updates for a slug change, and updates the associated helpdesk email meta to match the new slug.
	 *
	 * @param int      $post_id     The ID of the post being updated.
	 * @param \WP_Post $post_after  The post object after the update.
	 * @param \WP_Post $post_before The post object before the update.
	 */
	public static function post_updated( $post_id, $post_after, $post_before ) {
		global $wpdb;
		if (
			'plugin' !== $post_after->post_type ||
			$post_after->post_name === $post_before->post_name
		) {
			return;
		}

		$new_slug = $post_after->post_name;
		$old_slug = self::get_unwrapped_slug( $post_before->post_name, $post_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress.org's copy of the helpdesk is its own table.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i meta
					SET meta.meta_value = %s
					WHERE meta.meta_key = 'plugins' AND meta.meta_value IN( %s, %s )",
				"{$wpdb->base_prefix}helpscout_meta",
				$new_slug,
				$old_slug,
				$post_before->post_name
			)
		);
	}

	/**
	 * Display the helpdesk emails in the admin metabox.
	 */
	public static function admin_metabox_display() {
		$post = get_post();

		// If the slug is not set, we can't look up its emails.
		if ( ! $post->post_name ) {
			echo 'Invalid Slug, cannot query emails.';
			return;
		}

		$emails = self::get_emails( $post );

		echo '<table class="widefat striped helpdesk-emails">';
		echo '<thead>
			<tr>
				<th>Subject</th>
				<th>Last Modified</th>
				<th>Status</th>
				<th>Who</th>
			</tr>
		</thead>';

		if ( ! $emails ) {
			echo '<tr><td colspan="4" class="no-items">No emails found.</td></tr>';
		}

		foreach ( $emails as $email ) {
			$subject = trim( str_ireplace( '[WordPress Plugin Directory]', '', $email->subject ) );

			printf(
				"<tr>
					<td>%s</td>
					<td>%s</td>
					<td>%s</td>
					<td>%s</td>
				</tr>\n",
				sprintf(
					'<a href="%s" title="%s">%s</a>',
					esc_url( $email->url ),
					esc_attr( $email->preview ),
					esc_html( $subject )
				),
				sprintf(
					'<span title="%s">%s ago</span>',
					esc_attr(
						sprintf(
							'Created %s, Last Modified %s',
							$email->created,
							$email->modified
						)
					),
					esc_html( human_time_diff( max( strtotime( $email->created ), strtotime( $email->modified ) ) ) )
				),
				esc_html( ucwords( $email->status ) ),
				esc_html( explode( '<', $email->email )[0] ),
			);
		}

		echo '</table>';
	}
}
