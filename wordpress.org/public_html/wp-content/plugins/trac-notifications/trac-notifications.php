<?php
/* Plugin Name: Trac Notifications
 * Description: Adds notifications endpoints for Trac, as well as notification and component management.
 * Author: Nacin
 * Version: 1.1
 */

require __DIR__ . '/autoload.php';

class wporg_trac_notifications {

	protected $trac;
	protected $api;
	protected $components;

	protected $tracs_supported = array( 'core', 'meta', /* 'themes', 'plugins' */ );
	protected $tracs_supported_extra = array( /* 'bbpress', 'buddypress', 'gsoc', 'glotpress' */ );

	function __construct() {
		$make_site = explode( '/', home_url( '' ) );
		$trac      = $make_site[3] ?? '';
		if ( $make_site[2] !== 'make.wordpress.org' || ! in_array( $trac, $this->tracs_supported ) ) {
			return;
		}
		if ( 'core' === $trac && in_array( sanitize_key( $_GET['trac'] ?? '' ), $this->tracs_supported_extra, true ) ) {
			$trac = sanitize_key( $_GET['trac'] );
		}

		$this->trac = $trac;
		$this->api  = new Trac_Notifications_HTTP_Client( $this->trac_url() . '/wpapi', TRAC_NOTIFICATIONS_API_KEY );

		if ( 'core' === $trac || 'meta' === $trac ) {
			require __DIR__ . '/trac-components.php';
			$this->components = new Make_Core_Trac_Components( $this->api );
		}

		add_filter( 'allowed_http_origins', array( $this, 'filter_allowed_http_origins' ) );
		add_action( 'template_redirect', array( $this, 'action_template_redirect' ) );
		add_shortcode( 'trac-notifications', array( $this, 'notification_settings_page' ) );
	}

	function trac_url() {
		return 'https://' . $this->trac . '.trac.wordpress.org';
	}

	function trac_name() {
		return ucfirst( $this->trac );
	}

	function trac_api() {
		if ( ! $this->trac || ! $this->api ) {
			return false;
		}

		return $this->api;
	}

	function filter_allowed_http_origins( $origins ) {
		$origins[] = $this->trac_url();
		return $origins;
	}

	function ticket_link( $ticket ) {
		$ticket = (object) $ticket;
		$status_res = $ticket->status;
		if ( $ticket->resolution ) {
			$status_res .= ': ' . $ticket->resolution;
		}
		return sprintf(
			'<a href="%s" class="%s ticket" title="%s">#%d</a>',
			esc_url( $this->trac_url() . '/ticket/' . (int) $ticket->id ),
			esc_attr( $ticket->status ),
			esc_attr( sprintf( "%s: %s (%s)", $ticket->type, $ticket->summary, $status_res ) ),
			(int) $ticket->id
		);
	}

	function action_template_redirect() {
		if ( isset( $_POST['trac-ticket-sub'] ) ) {
			$this->trac_notifications_box_actions();
			exit;
		} elseif ( isset( $_POST['trac-ticket-subs'] ) ) {
			$this->trac_notifications_query_tickets();
			exit;
		} elseif ( isset( $_GET['trac-notifications'] ) ) {
			$this->trac_notifications_box_render();
			exit;
		}
	}

	function get_trac_focuses() {
		if ( 'core' === $this->trac ) {
			return array(
				'accessibility',
				'administration',
				'coding-standards',
				'css',
				'docs',
				'javascript',
				'multisite',
				'performance',
				'php-compatibility',
				'privacy',
				'rest-api',
				'rtl',
				'sustainability',
				'template',
				'tests',
				'ui',
				'ui-copy',
			);
		}
		return array();
	}

	function make_components_tree( $components ) {
		$tree = array();
		$subcomponents = array(
			'Comments'          => array( 'Notes', 'Pings/Trackbacks' ),
			'Editor'            => array( 'Autosave', 'Quick/Bulk Edit', 'TinyMCE' ),
			'Formatting'        => array( 'Charset', 'Shortcodes' ),
			'Media'             => array( 'Embeds', 'Gallery', 'Upload' ),
			'Permalinks'        => array( 'Canonical', 'Rewrite Rules' ),
			'Posts, Post Types' => array( 'Post Formats', 'Post Thumbnails', 'Revisions' ),
			'Themes'            => array( 'Appearance', 'Widgets', 'Menus' ),
			'Users'             => array( 'Role/Capability', 'Login and Registration' )
		);
		foreach ( $components as $component ) {
			if ( isset( $tree[ $component ] ) && false === $tree[ $component ] ) {
				continue;
			} elseif ( isset( $subcomponents[ $component ] ) ) {
				$tree[ $component ] = $subcomponents[ $component ];
				foreach ( $subcomponents[ $component ] as $subcomponent ) {
					$tree[ $subcomponent ] = false;
				}
			} else {
				$tree[ $component ] = true;
			}
		}
		$tree = array_filter( $tree );
		return $tree;
	}

	function trac_notifications_box_actions() {
		send_origin_headers();

		if ( ! is_user_logged_in() ) {
			wp_send_json_error();
		}

		if ( empty( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'manage_ticket_notifications' ) ) {
			wp_send_json_error();
		}

		$username = wp_get_current_user()->user_login;

		$ticket = absint( $_POST['trac-ticket-sub'] ?? 0 );
		if ( ! $ticket ) {
			wp_send_json_error();
		}

		if ( ! $this->api->get_trac_ticket( $ticket ) ) {
			wp_send_json_error();
		}

		$action = sanitize_key( $_POST['action'] ?? '' );
		if ( ! $action ) {
			wp_send_json_error();
		}

		switch ( $action ) {
			case 'subscribe' :
			case 'block' :
				$status = $action === 'subscribe' ? 1 : 0;
				$result = $this->api->update_subscription( $username, $ticket, $status );
				break;

			case 'unsubscribe' :
			case 'unblock' :
				$status = $action === 'unsubscribe' ? 1 : 0;
				$result = $this->api->delete_subscription( $username, $ticket, $status );
				break;
		}

		if ( $result ) {
			wp_send_json_success();
		}

		wp_send_json_error();
	}

	function trac_notifications_query_tickets() {
		send_origin_headers();

		if ( ! is_user_logged_in() ) {
			exit;
		}
		$username = wp_get_current_user()->user_login;

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read-only: returns which of the submitted tickets the current user is already subscribed to, and mints the nonce the write endpoint requires.
		$queried_tickets = array_map( 'absint', (array) ( $_POST['tickets'] ?? array() ) );
		if ( count( $queried_tickets ) > 100 ) {
			wp_send_json_error();
		}

		$subscribed_tickets = $this->api->get_trac_ticket_subscriptions_for_user( $username );
		if ( ! is_array( $subscribed_tickets ) ) {
			wp_send_json_error();
		}
		$tickets = array_intersect( $queried_tickets, $subscribed_tickets );
		$tickets = array_map( 'intval', array_values( $tickets ) );
		wp_send_json_success( array(
			'tickets' => $tickets,
			'nonce' => wp_create_nonce( 'manage_ticket_notifications' )
		) );
	}

	function trac_notifications_box_render() {
		send_origin_headers();

		if ( ! is_user_logged_in() ) {
			exit;
		}
		$username = wp_get_current_user()->user_login;

		$ticket_id = absint( $_GET['trac-notifications'] ?? 0 );
		if ( ! $ticket_id ) {
			exit;
		}

		$meta = $this->api->get_trac_notifications_info( $ticket_id, $username );
		if ( ! $meta ) {
			exit;
		}

		$ticket               = $meta['get_trac_ticket'];
		$focuses              = $meta['get_trac_ticket_focuses'] ?? '';
		$notifications        = $meta['get_trac_notifications_for_user'];
		$ticket_sub           = $meta['get_trac_ticket_subscription_status_for_user'];
		$ticket_subscriptions = $meta['get_trac_ticket_subscriptions'];
		$participants         = $meta['get_trac_ticket_participants'];

		$focuses = explode( ', ', $focuses );
		$stars = $ticket_subscriptions['starred'];
		$star_count = count( $stars );

		$unblocked_participants = array_diff( $participants, $ticket_subscriptions['blocked'] );
		$all_receiving_notifications = array_unique( array_merge( $stars, $unblocked_participants ) );
		natcasesort( $all_receiving_notifications );

		$reasons = array();

		if ( $username == $ticket['reporter'] ) {
			$reasons['reporter'] = 'you reported this ticket';
		}
		if ( $username == $ticket['owner'] ) {
			$reasons['owner'] = 'you own this ticket';
		}
		if ( in_array( $username, $participants ) ) {
			$reasons['participant'] = 'you have commented';
		}

		$intersected_focuses = array();
		foreach ( $focuses as $focus ) {
			if ( ! empty( $notifications['focus'][ $focus ] ) ) {
				$intersected_focuses[] = $focus;
			}
		}
		if ( $intersected_focuses ) {
			if ( count( $intersected_focuses ) === 1 ) {
				$reasons['focus'] = sprintf( 'you have subscribed to the %s focus', $intersected_focuses[0] );
			} else {
				$reasons['focus'] = 'you have subscribed to the ' . wp_sprintf( '%l focuses', $intersected_focuses );
			}
		}

		if ( ! empty( $notifications['component'][ $ticket['component'] ] ) ) {
			$reasons['component'] = sprintf( 'you have subscribed to the %s component', $ticket['component'] );
		}
		if ( ! empty( $notifications['milestone'][ $ticket['milestone'] ] ) ) {
			$reasons['milestone'] = sprintf( 'you have subscribed to the %s milestone', $ticket['milestone'] );
		}

		if ( 1 === $ticket_sub ) {
			$class = 'subscribed';
		} else {
			if ( null === $ticket_sub && $reasons ) {
				$class = 'block';
			} elseif ( 0 === $ticket_sub ) {
				$class = 'blocked';
			} else {
				$class = '';
			}
		}
		if ( $reasons ) {
			$class .= ' receiving';
		}

		if ( $star_count === 0 || $star_count === 1 ) {
			$class .= ' count-' . $star_count;
		}
		if ( ! empty( $_COOKIE['wp_trac_ngrid'] ) ) {
			$class .= ' show-usernames';
		}

		ob_start();
		?>
	<div id="notifications" class="<?php echo esc_attr( $class ); ?>">
		<fieldset>
			<legend>Notifications</legend>
				<p class="star-this-ticket">
					<a href="#" class="button button-large watching-ticket"><span class="dashicons dashicons-star-filled"></span> Watching ticket</a>
					<a href="#" class="button button-large watch-this-ticket"><span class="dashicons dashicons-star-empty"></span> Watch this ticket</a>
					<span class="num-stars"><span class="count"><?php echo (int) $star_count; ?></span> <span class="count-1">star</span> <span class="count-many">stars</span></span>
					<div class="star-list">
				<?php

					natcasesort( $stars ); foreach ( $stars as $follower ) :
					// foreach ( $all_receiving_notifications as $follower ) :
						if ( $username === $follower ) {
							continue;
						}

						$follower_obj = get_user_by( 'login', $follower );
						if ( ! $follower_obj ) {
							continue;
						}

					?>
						<a title="<?php echo esc_attr( $follower ); ?>" href="<?php echo esc_url( 'https://profiles.wordpress.org/' . $follower . '/' ); ?>">
							<?php echo get_avatar( $follower_obj->user_email, 36, 'retro' ); ?>
							<span class="username"><?php echo esc_html( $follower ); ?></span>
						</a>
					<?php endforeach; ?>
					<a title="you" class="star-you" href="https://profiles.wordpress.org/<?php echo esc_attr( $username ); ?>/">
						<?php echo get_avatar( wp_get_current_user()->user_email, 36, 'retro' ); ?>
						<span class="username"><?php echo esc_html( $username ); ?></span>
					</a>
					</div>
				</p>
				<p class="receiving-notifications">You are receiving notifications.</p>
			<?php if ( $reasons ) : ?>
				<p class="receiving-notifications-because">You are receiving notifications because <?php echo esc_html( current( $reasons ) ); ?>. <a href="#" class="button button-small block-notifications">Block notifications</a></p>
			<?php endif ?>
				<p class="not-receiving-notifications">You do not receive notifications because you have blocked this ticket. <a href="#" class="button button-small unblock-notifications">Unblock</a></p>
				<span class="preferences"><span class="grid-toggle"><a href="#" class="grid dashicons dashicons-screenoptions"></a> <a href="#" class="names dashicons dashicons-exerpt-view dashicons-excerpt-view"></a></span> <a href="<?php echo esc_url( home_url( 'notifications/' ) ); ?>">Preferences</a></span>
		</fieldset>
	</div>
	<?php
		$this->ticket_notes( $ticket, $username, $meta );
		$send = array(
			'notifications-box' => ob_get_clean(),
			'nonce' => wp_create_nonce( 'manage_ticket_notifications' )
		);

		$followers = array();
		natcasesort( $stars );
		foreach ( $stars as $follower ) {
			$follower_obj = get_user_by( 'login', $follower );
			if ( $username === $follower || ! $follower_obj ) {
				continue;
			}

			$followers[] = array(
				'login'  => $follower,
				'url'    => esc_url_raw( 'https://profiles.wordpress.org/' . $follower . '/' ),
				'avatar' => $this->avatar_attributes( $follower_obj->user_email ),
			);
		}

		// The script builds the box from this; 'notifications-box' stays for copies of it that browsers have cached.
		$send['notifications'] = array(
			'class'       => $class,
			'stars'       => $star_count,
			'followers'   => $followers,
			'you'         => array(
				'login'  => $username,
				'url'    => esc_url_raw( 'https://profiles.wordpress.org/' . $username . '/' ),
				'avatar' => $this->avatar_attributes( wp_get_current_user()->user_email ),
			),
			'reason'      => (string) current( $reasons ),
			'preferences' => home_url( 'notifications/' ),
			'note'        => $this->get_ticket_note( $ticket, $username, $meta ),
		);

		if ( isset( $this->components ) ) {
			$send['maintainers'] = $this->components->get_component_maintainers( $ticket['component'] );
		}
		wp_send_json_success( $send );
		exit;
	}

	function ticket_notes( $ticket, $username, $meta ) {
		if ( $username == $ticket['reporter'] ) {
			return;
		}

		$activity = $meta['get_reporter_last_activity'];

		if ( count( $activity['tickets'] ) < 1 || count( $activity['tickets'] ) >= 5 ) {
			return;
		}

		$reporter = get_user_by( 'login', $ticket['reporter'] );
		if ( ! $reporter ) {
			return;
		}

		// Name the account the reporter resolved to, not the string the note was handed.
		$reporter_login = esc_html( $reporter->user_login );

		if ( 1 == count( $activity['tickets'] ) ) {
			$output = sprintf( '<strong>Make sure %s receives a warm welcome.</strong><br/>', $reporter_login );

			if ( ! empty( $activity['comments'] ) ) {
				$output .= 'They&#8217;ve commented before, but it&#8217;s their first ticket!';
			} else {
				$output .= 'It&#8217;s their first ticket!';
			}
		} else {
			$mapping = array( 2 => 'second', 3 => 'third', 4 => 'fourth' );

			$output = sprintf(
				'<strong>This is only %s&#8217;s %s ticket!</strong><br/>Previously:',
				$reporter_login,
				$mapping[ count( $activity['tickets'] ) ]
			);

				foreach ( $activity['tickets'] as $t ) {
					if ( $t['id'] != $ticket['id'] ) {
						$output .= ' ' . $this->ticket_link( $t );
					}
				}
				$output .= '.';
		}

		echo '<p class="ticket-note note-new-reporter">';
		echo get_avatar( $reporter->user_email, 36, 'retro' );
		echo '<span class="note">' . wp_kses_post( $output ) . '</span>';
		echo '<span class="dashicons dashicons-welcome-learn-more"></span>';
	}

	/**
	 * Returns the note about a ticket's new reporter, for the script to build it from.
	 *
	 * @param array  $ticket   The ticket being viewed.
	 * @param string $username The viewer's login.
	 * @param array  $meta     What the Trac API returned for the ticket.
	 * @return array|null The note's avatar, text and previous tickets, or null when the ticket gets no note.
	 */
	public function get_ticket_note( $ticket, $username, $meta ) {
		if ( $username === $ticket['reporter'] ) {
			return null;
		}

		$activity     = $meta['get_reporter_last_activity'];
		$ticket_count = count( $activity['tickets'] );
		if ( $ticket_count < 1 || $ticket_count >= 5 ) {
			return null;
		}

		$reporter = get_user_by( 'login', $ticket['reporter'] );
		if ( ! $reporter ) {
			return null;
		}

		$note = array(
			'avatar'  => $this->avatar_attributes( $reporter->user_email ),
			'heading' => sprintf( 'Make sure %s receives a warm welcome.', $reporter->user_login ),
			'text'    => empty( $activity['comments'] ) ? 'It’s their first ticket!' : 'They’ve commented before, but it’s their first ticket!',
			'tickets' => array(),
		);

		if ( $ticket_count > 1 ) {
			$mapping = array(
				2 => 'second',
				3 => 'third',
				4 => 'fourth',
			);

			$note['heading'] = sprintf( 'This is only %s’s %s ticket!', $reporter->user_login, $mapping[ $ticket_count ] );
			$note['text']    = 'Previously:';

			foreach ( $activity['tickets'] as $t ) {
				if ( (int) $t['id'] === (int) $ticket['id'] ) {
					continue;
				}

				$status = $t['status'];
				if ( $t['resolution'] ) {
					$status .= ': ' . $t['resolution'];
				}

				$note['tickets'][] = array(
					'id'     => (int) $t['id'],
					'url'    => $this->trac_url() . '/ticket/' . (int) $t['id'],
					'status' => $t['status'],
					'title'  => sprintf( '%s: %s (%s)', $t['type'], $t['summary'], $status ),
				);
			}
		}

		return $note;
	}

	/**
	 * Returns the attributes of an account's avatar image, for the script to build the image from.
	 *
	 * @param string $email The account's email address.
	 * @return array|null The values of the attributes get_avatar() prints, or null when there is no avatar.
	 */
	protected function avatar_attributes( $email ) {
		$avatar = new WP_HTML_Tag_Processor( (string) get_avatar( $email, 36, 'retro' ) );
		if ( ! $avatar->next_tag( 'img' ) ) {
			return null;
		}

		// The script sets these and no others; keep its list in step with this one.
		$attributes = array();
		foreach ( array( 'alt', 'src', 'srcset', 'class', 'height', 'width', 'loading', 'fetchpriority', 'decoding' ) as $name ) {
			$value = $avatar->get_attribute( $name );
			if ( null !== $value ) {
				$attributes[ $name ] = $value;
			}
		}

		return $attributes;
	}

	function notification_settings_page() {
		if ( ! is_user_logged_in() ) {
			$current_url = esc_url_raw( 'https://' . sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) ) . wp_strip_all_tags( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ) );
			return 'Please <a href="' . esc_url( add_query_arg( 'redirect_to', $current_url, 'https://login.wordpress.org/' ) ) . '">log in</a> to save your notification preferences.';
		}

		ob_start();
		$components = $this->api->get_components();
		$milestones = $this->api->get_milestones();
		$focuses = $this->get_trac_focuses();

		$username = wp_get_current_user()->user_login;
		$notifications = $this->api->get_trac_notifications_for_user( $username );

		if ( $_POST && isset( $_POST['trac-nonce'] ) ) {
			check_admin_referer( 'save-trac-notifications', 'trac-nonce' );

			$changes = array();

			foreach ( array( 'milestone', 'component', 'focus' ) as $type ) {
				$submitted = array();

				if ( ! empty( $_POST['notifications'][ $type ] ) ) {
					// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The submitted values are this array's keys, sanitized on the same line.
					$submitted = array_map( 'sanitize_text_field', array_keys( (array) wp_unslash( $_POST['notifications'][ $type ] ) ) );

					foreach ( $submitted as $value ) {
						if ( empty( $notifications[ $type ][ $value ] ) ) {
							$changes['insert'][] = compact( 'username', 'type', 'value' );
							$notifications[ $type ][ $value ] = true;
						}
					}
				}

				/*
				 * Compared against the same sanitized list the insert loop used. Re-reading
				 * $_POST here would mean a value the sanitizer altered gets inserted above
				 * and deleted again in the one request. Keys that look numeric arrive as
				 * ints, hence the cast.
				 */
				foreach ( $notifications[ $type ] as $value => $on ) {
					if ( ! in_array( (string) $value, $submitted, true ) ) {
						$changes['delete'][] = compact( 'username', 'type', 'value' );
						unset( $notifications[ $type ][ $value ] );
					}
				}
			}
			if ( empty( $_POST['notifications']['newticket'] ) && ! empty( $notifications['newticket'] ) ) {
				$changes['delete'][] = array( 'username' => $username, 'type' => 'newticket' );
				$notifications['newticket'] = false;
			} elseif ( ! empty( $_POST['notifications']['newticket'] ) && empty( $notifications['newticket'] ) ) {
				$changes['insert'][] = array( 'username' => $username, 'type' => 'newticket', 'value' => '1' );
				$notifications['newticket'] = true;
			}
			$this->api->update_notifications( $changes );
		}

		?>

		<style>
		#focuses, #components, #milestones, p.save-changes {
			clear: both;
		}
		#focuses ul {
			margin: 0;
		}
		#focuses li {
			display: inline-block !important;
			list-style: none;
			width: 24%;
			margin: 0;
		}
		#components > ul {
			margin: 0;
			padding: 0;
		}
		.make-core #components > ul {
			width: 24%;
			float: left;
		}
		#components > ul > li {
			list-style: none;
		}
		#milestones ul {
			margin: 0;
		}
		#milestones > ul > li {
			float: left;
			width: 24%;
			list-style: none;
		}
		#milestones, p.save-changes {
			padding-top: 1em;
		}
		#milestones #show-completed {
			width: 100%;
		}
		.completed-milestone {
			display: none !important;
		}
		.completed-milestone.checked,
		#milestones.show-completed-milestones .completed-milestone {
			display: list-item !important;
		}
		@media screen and (max-width: 450px) {
			.make-core #components > ul,
			#focuses li {
				width: 100%;
			}
			#milestones > ul > li {
				width: 49%;
			}
		}
		</style>
		<?php
		wp_print_inline_script_tag(
			<<<'JS'
		jQuery(document).ready( function($) {
			$('#show-completed').on('click', 'a', function() {
				$('#show-completed').hide();
				$('#milestones').addClass( 'show-completed-milestones' );
				return false;
			});
			$('p.select-all').on('click', 'a', function() {
				$('#components').find('input[type=checkbox]').prop('checked', $(this).data('action') === 'select-all');
				return false;
			});
		});
		JS
		);
		echo '<form method="post" action="">';
		wp_nonce_field( 'save-trac-notifications', 'trac-nonce', false );
		echo '<h3>New Tickets</h3>';
		echo '<ul style="margin-left: 1% !important"><li style="list-style:none"><label><input type="checkbox" ' . checked( $notifications['newticket'], true, false ) . 'name="notifications[newticket]" /> Receive a notification when new tickets are created.</label></li></ul>';

		if ( $focuses ) {
			echo '<div id="focuses">';
			echo '<h3>Focuses</h3>';
			echo '<ul>';
			foreach ( $focuses as $focus ) {
				echo '<li><label><input type="checkbox" ' . checked( ! empty( $notifications['focus'][ $focus ] ), true, false ) . 'name="notifications[focus][' . esc_attr( $focus ) . ']" /> ' . esc_html( $focus ) . '</label></li>';
			}
			echo '</ul>';
			echo '</div>';
		}

		if ( $components ) {
			echo '<div id="components">';
			echo '<h3>Components</h3>';
			echo '<p class="select-all"><a href="#" data-action="select-all">select all</a> &bull; <a href="#" data-action="clear-all">clear all</a></p>';
			echo "<ul>\n";
			$components_tree = $this->make_components_tree( $components );
			$breakpoints = array( 'Export', 'Media', 'Script Loader' );
			foreach ( $components_tree as $component => $subcomponents ) {
				if ( in_array( $component, $breakpoints ) ) {
					echo '</ul><ul>';
				}
				echo '<li><label><input type="checkbox" ' . checked( ! empty( $notifications['component'][ $component ] ), true, false ) . 'name="notifications[component][' . esc_attr( $component ) . ']" /> ' . esc_html( $component ) . "</label>\n";
				if ( is_array( $subcomponents ) ) {
					echo "<ul>\n";
					foreach ( $subcomponents as $subcomponent ) {
						echo '<li><label><input type="checkbox" ' . checked( ! empty( $notifications['component'][ $subcomponent ] ), true, false ) . 'name="notifications[component][' . esc_attr( $subcomponent ) . ']" /> ' . esc_html( $subcomponent ) . "</label></li>\n";
					}
					echo "</ul>\n";
				}
				echo "</li>\n";
			}
			echo '</ul>';
			echo '</div>';
		}

		if ( $milestones ) {
			echo '<div id="milestones">';
			echo '<h3>Milestones</h3>';
			echo '<ul>';
			foreach ( $milestones as $milestone ) {
				$checked = ! empty( $notifications['milestone'][ $milestone['name'] ] );
				$class = '';
				if ( ! empty( $milestone['completed'] ) ) {
					$class = 'completed-milestone';
					if ( $checked ) {
						$class .= ' checked';
					}
				}
				echo '<li class="' . esc_attr( $class ) . '"><label><input type="checkbox" ' . checked( $checked, true, false ) . 'name="notifications[milestone][' . esc_attr( $milestone['name'] ) . ']" /> ' . esc_html( $milestone['name'] ) . '</label></li>';
			}
			echo '<li id="show-completed"><a href="#">Show recently completed&hellip;</a></li>';
			echo '</ul>';
			echo '</div>';
		}

		echo '<p class="save-changes"><input type="submit" value="Save Changes" /></p>';
		echo '</form>';
		return ob_get_clean();
	}
}
$wporg_trac_notifications = new wporg_trac_notifications;
