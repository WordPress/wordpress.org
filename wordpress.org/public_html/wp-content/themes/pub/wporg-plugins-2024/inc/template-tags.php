<?php
/**
 * Custom template tags for this theme.
 *
 * Eventually, some of the functionality here could be replaced by core features.
 *
 * @package WordPressdotorg\Plugin_Directory\Theme
 */

namespace WordPressdotorg\Plugin_Directory\Theme;

use WordPressdotorg\Plugin_Directory\Guideline_Labels;
use WordPressdotorg\Plugin_Directory\Plugin_Directory;
use WordPressdotorg\Plugin_Directory\Readme\Validator as Readme_Validator;
use WordPressdotorg\Plugin_Directory\Template;
use WordPressdotorg\Plugin_Directory\Tools;
use WordPressdotorg\Plugin_Directory\Shortcodes\Release_Confirmation;

/**
 * Returns a list of authors.
 *
 * @return string
 */
function wporg_plugins_template_authors() {
	$contributors = get_post_meta( get_the_id(), 'contributors', true );

	$authors = array();
	foreach ( $contributors as $contributor ) {
		$user = get_user_by( 'login', $contributor );
		if ( $user ) {
			$authors[] = $user;
		}
	}

	if ( ! $authors ) {
		$authors[] = new \WP_User( get_post()->post_author );
	}

	$author_links = array();
	$and_more     = false;
	foreach ( $authors as $user ) {
		$author_links[] = sprintf( '<a href="%s">%s</a>', 'https://profiles.wordpress.org/' . $user->user_nicename . '/', $user->display_name );
		if ( count( $author_links ) > 5 ) {
			$and_more = true;
			break;
		}
	}

	if ( $and_more ) {
		return sprintf( '<cite> By: %s, and others.</cite>', implode( ', ', $author_links ) );
	} else {
		return sprintf( '<cite> By: %s</cite>', implode( ', ', $author_links ) );
	}
}

/**
 * Displays a plugin banner.
 *
 * @param int|\WP_Post|null $post Optional. Post ID or post object. Defaults to global $post.
 */
function the_plugin_banner( $post = null ) {
	echo Template::get_plugin_banner( $post, 'html' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
}

/**
 * Displays a button to favorite or unfavorite a plugin.
 *
 * @param int|\WP_Post|null $post Optional. Post ID or post object. Defaults to global $post.
 */
function the_plugin_favorite_button( $post = null ) {
	if ( ! is_user_logged_in() ) {
		return;
	}

	$is_favorited = Tools::favorited_plugin( get_post( $post ) );
	?>
	<div class="plugin-favorite">
		<a href="<?php echo esc_url( Template::get_favorite_link() ); ?>" class="plugin-favorite-heart<?php echo $is_favorited ? ' favorited' : ''; ?>">
		<span class="screen-reader-text">
			<?php
			if ( $is_favorited ) {
				/* translators: %s: plugin name */
				printf( esc_html__( 'Unfavorite %s', 'wporg-plugins' ), esc_html( get_the_title() ) );
			} else {
				/* translators: %s: plugin name */
				printf( esc_html__( 'Favorite %s', 'wporg-plugins' ), esc_html( get_the_title() ) );
			}
			?>
		</span>
		</a>
	</div>
	<?php
}

/**
 * Displays the byline for a plugin author.
 *
 * @param int|\WP_Post|null $post Optional. Post ID or post object. Defaults to global $post.
 */
function the_author_byline( $post = null ) {
	$post = get_post( $post );

	// Anonymize the author byline if closed permanently (includes no committers).
	if ( Template::get_close_data( $post )['permanent'] ?? false ) {
		return;
	}

	$url    = get_author_posts_url( $post->post_author ); 
	$author = strip_tags( get_the_author_meta( 'display_name', $post->post_author ) ) ?: get_the_author();

	$author = $url ? '<a class="url fn n" href="' . esc_url( $url ) . '">' . $author . '</a>' : $author;

	/* translators: post author. */
	printf( esc_html_x( 'By %s', 'post author', 'wporg-plugins' ), '<span class="author vcard">' . wp_kses_post( $author ) . '</span>' );
}

/**
 * Displays a descriptive status notice for active plugins.
 *
 * @param int|\WP_Post|null $post Optional. Post ID or post object. Defaults to global $post.
 */
function the_active_plugin_notice( $post = null ) {
	if ( ! in_array( get_post_status( $post ), [ 'rejected', 'closed' ], true ) ) {
		echo wp_kses_post( get_plugin_status_notice( $post ) );
	}
}

/**
 * Displays a descriptive status notice for inactive plugins.
 *
 * @param int|\WP_Post|null $post Optional. Post ID or post object. Defaults to global $post.
 */
function the_closed_plugin_notice( $post = null ) {
	echo wp_kses_post( get_closed_plugin_notice( $post ) );
}

/**
 * Returns a descriptive status notice for inactive plugins.
 *
 * @param int|\WP_Post|null $post Optional. Post ID or post object. Defaults to global $post.
 * @return string Message markup.
 */
function get_closed_plugin_notice( $post = null ) {
	$post   = get_post( $post );
	$notice = '';

	if ( in_array( get_post_status( $post ), [ 'rejected', 'closed' ], true ) ) {
		$notice = get_plugin_status_notice( $post );

		if ( get_current_user_id() === (int) $post->post_author ) {
			$info_notice = '<div class="plugin-notice notice notice-info notice-alt"><p>%s</p></div><!-- .plugin-notice -->';
			$message     = sprintf(
				/* translators: 1: plugins@wordpress.org */
				__( 'If you did not request this change, please contact <a href="mailto:%1$s">%1$s</a> for a status. All developers with commit access are contacted when a plugin is closed, with the reasons why, so check your spam email too.', 'wporgplugins' ),
				'plugins@wordpress.org'
			);

			$notice .= sprintf( $info_notice, $message );
		}
	};

	return $notice;
}

/**
 * Return a descriptive status notice based on the plugin's current post_status.
 *
 * @param int|\WP_Post|null $post Optional. Post ID or post object. Defaults to global $post.
 * @return string Message markup.
 */
function get_plugin_status_notice( $post = null ) {
	$post           = get_post( $post );
	$post_status    = get_post_status( $post );
	$info_notice    = '<div class="plugin-notice notice notice-info notice-alt"><p>%s</p></div><!-- .plugin-notice -->';
	$error_notice   = '<div class="plugin-notice notice notice-error notice-alt"><p>%s</p></div><!-- .plugin-notice -->';
	$warning_notice = '<div class="plugin-notice notice notice-warning notice-alt"><p>%s</p></div><!-- .plugin-notice -->';

	$message = '';

	switch ( $post_status ) {
		case 'publish':
			if ( Template::is_plugin_obsolete( $post ) ) {
				$message = sprintf(
					$warning_notice,
					__( '<strong>This plugin is obsolete.</strong> It has not been maintained in many years, and should not be used on a new site. It is available here for archival and historical reasons.', 'wporg-plugins' )
				);
			} elseif ( Template::is_plugin_outdated( $post ) ) {
				$message = sprintf(
					$warning_notice,
					__( 'This plugin <strong>hasn&#146;t been tested with the latest 3 major releases of WordPress</strong>. It may no longer be maintained or supported and may have compatibility issues when used with more recent versions of WordPress.', 'wporg-plugins' )
				);
			}
			break;

		case 'draft':
		case 'pending':
			$message = sprintf(
				$info_notice,
				__( 'This plugin is requested and not visible to the public yet. Please be patient as your plugin gets reviewed.', 'wporg-plugins' )
			);
			break;

		case 'approved':
			$message = sprintf(
				$info_notice,
				__( 'This plugin is approved and awaiting data upload but not visible to the public yet. Once you make your first commit, the plugin will become public.', 'wporg-plugins' )
			);
			break;

		case 'rejected':
			$message = sprintf(
				$error_notice,
				__( 'This plugin has been rejected and is not visible to the public.', 'wporg-plugins' )
			);
			break;

		case 'disabled':
		case 'closed':
			$close_data = Template::get_close_data( $post );

			if ( $close_data['date'] ) {
				if ( 'disabled' === $post_status && current_user_can( 'plugin_approve' ) ) {
					$message = sprintf(
						/* translators: %s: plugin closing date */
						__( 'This plugin has been disabled as of %s -- this means it is closed, but actively serving updates.', 'wporg-plugins' ),
						mysql2date( get_option( 'date_format' ), $close_data['date'] )
					);
				} else {
					$message = sprintf(
						/* translators: %s: plugin closing date */
						__( 'This plugin has been closed as of %s and is not available for download.', 'wporg-plugins' ),
						mysql2date( get_option( 'date_format' ), $close_data['date'] )
					);
				}

				// If we're closed, it may be permanent.
				if ( $close_data['permanent'] ) {
					$message .= ' ' . __( 'This closure is permanent.', 'wporg-plugins' );
				} elseif ( ! $close_data['public'] ) {
					$message .= ' ' . __( 'This closure is temporary, pending a full review.', 'wporg-plugins' );
				}

				// Display close reason if it's now publicly known.
				if ( $close_data['public'] && $close_data['reason'] ) {
					/* translators: %s: plugin close/disable reason */
					$message .= ' ' . sprintf( __( 'Reason: %s.', 'wporg-plugins' ), $close_data['label'] );
				}
			} else {
				$message = __( 'This plugin has been closed and is no longer available for download.', 'wporg-plugins' );
			}

			$message = sprintf( $error_notice, $message );
			break;

		// Fall through.
		default:
			$message = sprintf(
				$error_notice,
				__( 'This plugin has been closed and is no longer available for download.', 'wporg-plugins' )
			);
			break;
	}

	return $message;
}

function the_unconfirmed_releases_notice() {
	return Release_Confirmation::frontend_unconfirmed_releases_notice();
}

/**
 * Render the in-cooldown release notice for committers on a plugin's public page.
 */
function the_release_cooldown_notice() {
	return Release_Confirmation::frontend_cooldown_notice();
}

function the_no_self_management_notice() {
	$post = get_post();

	$is_beta     = is_object_in_term( $post->ID, 'plugin_section', 'beta' );
	$is_featured = is_object_in_term( $post->ID, 'plugin_section', 'featured' );

	// Check if the plugin is in a section with limited self-management, and the user can manage it.
	if (
		! ( $is_beta || $is_featured ) ||
		! (
			current_user_can( 'plugin_admin_edit', $post ) ||
			current_user_can( 'plugin_review' )
		)
	) {
		return;
	}

	$section = $is_beta ? __( 'Beta', 'wporg-plugins' ) : __( 'Featured', 'wporg-plugins' );
	$is_owner = get_current_user_id() == $post->post_author;

	if ( $is_owner ) {
		$message = sprintf(
			/* translators: 1: section name (Beta/Featured), 2: plugins team email address */
			__( 'This plugin is listed in the %1$s section. Some management features have been limited for security reasons. Please contact the <a href="mailto:%2$s">plugins team (%2$s)</a> for assistance with closing or transferring this plugin.', 'wporg-plugins' ),
			$section,
			'plugins@wordpress.org'
		);
	} else {
		$owner = get_user_by( 'ID', $post->post_author );
		$message = sprintf(
			/* translators: 1: section name (Beta/Featured), 2: plugin owner display name, 3: plugins team email address */
			__( 'This plugin is listed in the %1$s section. Some management features have been limited for security reasons. Only the plugin owner (%2$s) can manage committers. Please contact the <a href="mailto:%3$s">plugins team (%3$s)</a> for assistance with closing or transferring this plugin.', 'wporg-plugins' ),
			$section,
			esc_html( $owner->display_name ),
			'plugins@wordpress.org'
		);
	}

	printf(
		'<div class="plugin-notice notice notice-warning notice-alt"><p>%s</p></div>',
		wp_kses_post( $message )
	);
}

/**
 * Display the ADVANCED Zone.
 */
function the_plugin_advanced_zone() {
	$post = get_post();

	// If the post is closed, this all goes away.
	if ( 'publish' !== $post->post_status ) {
		return;
	}

	echo '<hr>';

	echo '<h2 id="plugin-advanced-options">' . esc_html__( 'Advanced Options', 'wporg-plugins' ) . '</h2>';

	echo '<p>' . esc_html__( 'This section is intended for advanced users and developers only. They are presented here for testing and educational purposes.', 'wporg-plugins' ) . '</p>';

	// Output previous version download.
	the_previous_version_download();

}

/**
 * Displays a select element with links to previous plugin version to download.
 *
 * @param int|\WP_Post|null $post Optional. Post ID or post object. Defaults to global $post.
 */
function the_previous_version_download( $post = null ) {
	$post = get_post( $post );

	if ( 'publish' !== $post->post_status ) {
		return;
	}

	$tags = (array) get_post_meta( $post->ID, 'tagged_versions', true );
	// Sort the versions by version.
	usort( $tags, 'version_compare' );
	// We'll want to add a Development Version if it exists.
	$tags[] = 'trunk';
	// Remove the current version, this may be trunk.
	$tags = array_diff( $tags, array( get_post_meta( $post->ID, 'stable_tag', true ) ) );

	if ( empty( $tags ) ) {
		return;
	}

	// List Trunk, followed by the most recent non-stable release.
	$tags = array_reverse( $tags );

	echo '<h4>' . esc_html__( 'Previous Versions', 'wporg-plugins' ) . '</h4>';

	echo '<div class="plugin-notice notice notice-info notice-alt"><p>' . esc_html__( 'Previous versions of plugins may not be secure or stable. They are not recommended for use on production websites.', 'wporg-plugins' ) . '</p></div>';

	echo '<p>' . esc_html__( 'Please select a specific version to download.', 'wporg-plugins' ) . '</p>';

	echo '<select class="previous-versions" onchange="getElementById(\'download-previous-link\').href=this.value;">';
	foreach ( $tags as $version ) {
		// Check the tag against the confirmed releases.
		$release = Plugin_Directory::get_release( $post, $version );
		if ( $release && ! $release['zips_built'] ) {
			continue;
		}

		$text = $version;
		if ( 'trunk' === $version ) {
			$text = __( 'Development Version', 'wporg-plugins' );
		}

		printf(
			'<option value="%s">%s</option>',
			esc_attr( Template::download_link( $post, $version ) ),
			esc_html( $text )
		);
	}
	echo '</select> ';

	printf(
		'<span class="wp-block-button is-small"><a href="%s" id="download-previous-link" class="wp-block-button__link">%s</a></span>',
		esc_url( Template::download_link( $post, reset( $tags ) ) ),
		esc_html__( 'Download', 'wporg-plugins' )
	);
}

/**
 * Display the Community Zone.
 *
 * Only shown if current user can edit the plugin and the plugin is tagged as
 * 'community' in the plugin_business_model taxonomy.
 */
function the_plugin_community_zone() {
	$post = get_post();
	$field_name = 'external_repository_url';

	if ( 'publish' !== $post->post_status ) {
		return;
	}

	if ( ! current_user_can( 'plugin_admin_edit', $post ) ) {
		return;
	}

	if ( ! has_term( 'community', 'plugin_business_model', $post ) ) {
		return;
	}

	echo '<hr>';

	echo '<h2 id="plugin-community-options">' . esc_html__( 'Community Options', 'wporg-plugins' ) . '</h2>';

	echo '<p>' . esc_html__( 'This plugin is developed and supported by a community.', 'wporg-plugins' ) . '</p>';

	echo '<form id="community" class="categorization" method="POST">';
	echo '<p>';
	echo sprintf( '<label for="%s">', esc_attr( $field_name ) ) . esc_attr__( 'Development repository URL', 'wporg-plugins' ) . '</label>';
	$value = get_post_meta( $post->ID, $field_name, true );
	printf(
		'<input id="%s" type="text" name="%s" value="%s" data-original-value="%s">',
		esc_attr( $field_name ),
		esc_attr( $field_name ),
		esc_url( $value ),
		esc_url( $value )
	);
	echo '<span class="help">' . esc_attr__( 'Optional. The URL where development happens, such as at github.com.', 'wporg-plugins' ) . '</span>';
	echo '</p>';
	echo '<p class="wp-block-button is-small">';
	echo '<button class="wp-block-button__link" type="submit">' . esc_html__( 'Save', 'wporg-plugins' ) . '</button>';
	echo '<span class="success-msg">' . esc_html__( 'Saved!', 'wporg-plugins' ) . '</span>';
	echo '</p>';
	echo '</form>';
}

/**
 * Display the Commercial Zone.
 *
 * Only shown if current user can edit the plugin and the plugin is tagged as
 * 'commercial' in the plugin_business_model taxonomy.
 */
function the_plugin_commercial_zone() {
	$post = get_post();
	$field_name = 'external_support_url';

	if ( ! current_user_can( 'plugin_admin_edit', $post ) ) {
		return;
	}

	if ( ! has_term( 'commercial', 'plugin_business_model', $post ) ) {
		return;
	}

	$can_edit = 'publish' === $post->post_status;

	echo '<hr>';

	echo '<h2 id="plugin-commercial-options">' . esc_html__( 'Commercial Options', 'wporg-plugins' ) . '</h2>';

	echo '<p>' . esc_html__( 'This plugin is free but offers paid upgrades, support, and/or add-ons.', 'wporg-plugins' ) . '</p>';

	echo '<form id="commercial" class="categorization" method="POST">';
	echo '<p>';
	echo sprintf( '<label for="%s">', esc_attr( $field_name ) ) . esc_attr__( 'Commercial support URL', 'wporg-plugins' ) . '</label>';
	$value = get_post_meta( $post->ID, $field_name, true );
	printf(
		'<input id="%s" type="text" name="%s" value="%s" data-original-value="%s">',
		esc_attr( $field_name ),
		esc_attr( $field_name ),
		esc_url( $value ),
		esc_url( $value )
	);
	echo '<span class="help">' . esc_attr__( 'Optional. The URL for plugin support, other than its support forum on wordpress.org.', 'wporg-plugins' ) . '</span>';
	echo '</p>';
	echo '<p class="wp-block-button is-small">';
	echo '<button class="wp-block-button__link" type="submit">' . esc_attr__( 'Save', 'wporg-plugins' ) . '</button>';
	echo '<span class="success-msg">' . esc_html__( 'Saved!', 'wporg-plugins' ) . '</span>';
	echo '</p>';
	echo '</form>';
}

/**
 * Display the Danger Zone.
 */
function the_plugin_danger_zone() {
	$post = get_post();

	if ( ! current_user_can( 'plugin_admin_edit', $post ) ) {
		return;
	}

	echo '<hr>';

	echo '<div class="plugin-danger-zone">';

	echo '<h2 id="plugin-danger-zone">' . esc_html__( 'The Danger Zone', 'wporg-plugins' ) . '</h2>';

	echo '<p>' . esc_html__( 'The following features are restricted to plugin committers only. They exist to allow plugin developers more control over their work.', 'wporg-plugins' ) . '</p>';

	echo '<div class="plugin-notice notice notice-error notice-alt"><p>' . esc_html__( 'These features often cannot be undone without intervention. Please do not attempt to use them unless you are absolutely certain. When in doubt, contact the plugins team for assistance.', 'wporg-plugins' ) . '</p></div>';

	// Output the Release Confirmation form.
	the_plugin_release_confirmation_form();

	if ( 'publish' != $post->post_status ) {
		// A reminder of the closed status.
		the_active_plugin_notice();
	} else {
		// Output the transfer form.
		the_plugin_self_transfer_form();

		// Output the self close button.
		the_plugin_self_close_button();

		// Output the toggle preview button.
		the_plugin_self_toggle_preview_button();
	}

	echo '</div>';

}

/**
 * Displays a form for plugin committers to self-close a plugin. Permanently.
 * It is disabled for plugins with 20,000+ users.
 */
function the_plugin_self_close_button() {
	$post            = get_post();
	$active_installs = (int) get_post_meta( $post->ID, 'active_installs', true );
	$close_link      = false;

	if ( ! current_user_can( 'plugin_self_close', $post ) ) {
		return;
	}

	echo '<h4>' . esc_html__( 'Close This Plugin', 'wporg-plugins' ) . '</h4>';
	echo '<p>' . esc_html__( 'This plugin is currently open. All developers have the ability to close their own plugins at any time.', 'wporg-plugins' ) . '</p>';

	echo '<div class="plugin-notice notice notice-warning notice-alt"><p>';
	if ( $active_installs >= 20000 ) {
		// Translators: %s is the plugin team email address.
		printf( wp_kses_post( __( '<strong>Notice:</strong> Due to the high volume of users for this plugin it cannot be closed without speaking directly to the plugins team. Please contact <a href="mailto:%1$s">%1$s</a> with a link to the plugin and explanation as to why it should be closed.', 'wporg-plugins' ) ), 'plugins@wordpress.org' );
	} else {
		$close_link = Template::get_self_close_link( $post );
		echo wp_kses_post( __( '<strong>Warning:</strong> Closing a plugin is intended to be a <em>permanent</em> action. There is no way to reopen a plugin without contacting the plugins team.', 'wporg-plugins' ) );
	}
	echo '</p></div>';

	if ( ! $close_link ) {
		return;
	}

	// Translators: %s is the plugin name, as defined by the plugin itself.
	$close_button_text = sprintf( __( 'I understand, please close %s.', 'wporg-plugins' ), get_the_title() );
	?>
	<div class="wp-block-button is-small"><button class="show-dialog wp-block-button__link" onclick="this.parentNode.nextElementSibling.showModal()"><?php echo esc_html( $close_button_text ); ?></button></div>
	<dialog>
		<a onclick="this.parentNode.close()" class="close dashicons dashicons-no-alt"></a>
		<strong><?php esc_html_e( 'Close your plugin?', 'wporg-plugins' ); ?></strong>
		<div class="notice notice-warning notice-alt"><p>
			<?php echo wp_kses_post( __( '<strong>Warning:</strong> Closing a plugin is intended to be a <em>permanent</em> action. There is no way to reopen a plugin without contacting the plugins team.', 'wporg-plugins' ) ); ?>
		</p></div>

		<form method="POST" action="<?php echo esc_url( $close_link ); ?>">
			<p>
				<label>
					<input type="checkbox" name="confirm" required />
					<?php printf(
						/* translators: %s: The plugin name. */
						esc_html__( 'Yes, I wish to close %s.', 'wporg-plugins' ),
						'<code>' . esc_html( get_the_title() ) . '</code>'
					); ?>
				</label>
			</p>
			<p>
				<label>
					<input type="checkbox" name="confirm" required />
					<?php esc_html_e( 'Yes, I understand that this is permanent.', 'wporg-plugins' ); ?>
				</label>
			</p>
			<p>
				<label>
					<input type="checkbox" name="confirm" required />
					<?php esc_html_e( 'I am not working on a newer version to submit to the plugin directory.', 'wporg-plugins' ); ?>
				</label>
			</p>
			<p>
				<label>
					<?php printf(
						/* translators: %s: The plugin slug. */
						esc_html__( 'Please enter the plugin slug %s below.', 'wporg-plugins' ),
						'<code>' . esc_html( $post->post_name ) . '</code>'
					); ?><br>
					<input type="text" name="confirm" pattern="<?php echo esc_attr( $post->post_name ); ?>" required class="has-large-font-size" />
				</label>
			</p>
			<p>
				<?php /* translators: %1$s: Plugins team email address. */ ?>
				<?php printf( wp_kses_post( __( 'If you have any questions, please contact <a href="mailto:%1$s">%1$s</a> before proceeding with a link to your plugin and your questions.', 'wporg-plugins' ) ), 'plugins@wordpress.org' ); ?>
			<p class="wp-block-button is-small">
				<button class="wp-block-button__link" type="submit"><?php echo esc_html( $close_button_text ); ?></button>
			</p>
		</form>
	</dialog>
	<?php
}

/**
 * Displays a form for plugin committers to toggle the Live Preview button.
 */
function the_plugin_self_toggle_preview_button() {
	$post            = get_post();
	$toggle_link     = Template::get_self_toggle_preview_link( $post );

	if ( ! current_user_can( 'plugin_toggle_public_preview', $post ) ) {
		return;
	}

	echo '<h4>' . esc_html__( 'Toggle Live Preview', 'wporg-plugins' ) . '</h4>';
	$preview_status = get_post_meta( $post->ID, '_public_preview', true ) ? 'enabled' : 'disabled';
	if ( 'enabled' === $preview_status ) {
		echo '<p>' . esc_html__( 'The Live Preview link to Playground is currently enabled. Use the toggle button to disable it.', 'wporg-plugins' ) . '</p>';
	} else {
		echo '<p>' . esc_html__( 'The Live Preview link to Playground is currently disabled. Use the toggle button to enable it.', 'wporg-plugins' ) . '</p>';
	}

	$blueprints = get_post_meta( $post->ID, 'assets_blueprints', true );

	if ( !isset( $blueprints[ 'blueprint.json' ] ) ) {
		echo '<div class="plugin-notice notice notice-error notice-alt"><p>';
		echo wp_kses_post( __( '<strong>Note:</strong> Missing or invalid blueprint.json file.', 'wporg-plugins' ) );
		echo '</p></div>';
	} elseif ( $toggle_link ) {

		echo '<div class="plugin-notice notice notice-warning notice-alt"><p>';
		if ( 'enabled' === $preview_status ) {
			esc_html_e( 'This will disable the Preview button for public users.', 'wporg-plugins' );
		} else {
			esc_html_e( 'This will enable the Preview button for public users.', 'wporg-plugins' );
		}

		echo '</p></div>';

		echo '<form method="POST" action="' . esc_url( $toggle_link ) . '" onsubmit="return confirm( jQuery(this).prev(\'.notice\').text() );">';
		// Translators: %s is the plugin name, as defined by the plugin itself.
		echo '<p class="wp-block-button is-small"><button class="wp-block-button__link" type="submit">' . esc_html( sprintf( __( 'Please toggle the Live Preview link for %s', 'wporg-plugins' ), get_the_title() ) ) . '</button></p>';
		echo '</form>';
	}
}

/**
 * Display a form to allow a plugin owner to transfer the ownership of a plugin to someone else.
 * This does NOT remove their commit ability.
 */
function the_plugin_self_transfer_form() {
	$post = get_post();

	if ( ! current_user_can( 'plugin_admin_edit', $post ) ) {
		return;
	}

	echo '<h4>' . esc_html__( 'Transfer This Plugin', 'wporg-plugins' ) . '</h4>';

	if ( ! current_user_can( 'plugin_self_transfer', $post ) ) {
		$owner = get_user_by( 'id', $post->post_author );
		/* translators: %s: Name of plugin owner */
		echo '<p>' . esc_html( sprintf(
			__( 'This plugin is currently owned by %s, they can choose to transfer ownership rights of the plugin to you.', 'wporg-plugins' ),
			$owner->display_name
		) ) . '</p>';
		return;
	}

	echo '<p>' . esc_html__( 'You are the current owner of this plugin. You may transfer those rights to another person at any time, provided they have commit access to this plugin.', 'wporg-plugins' ) . '</p>';

	echo '<div class="plugin-notice notice notice-warning notice-alt"><p>' . wp_kses_post( __( '<strong>Warning:</strong> Transferring a plugin is intended to be <em>permanent</em>. There is no way to get plugin ownership back without contacting the plugin team.', 'wporg-plugins' ) ) . '</p></div>';

	$disabled_users = [];
	$users          = [];
	foreach ( Tools::get_plugin_committers( $post->post_name ) as $user_login ) {
		$user = get_user_by( 'login', $user_login );
		if ( $user->ID != get_current_user_id() ) {
			$users[] = $user;

			// Mark users as disabled if they don't have 2FA enabled, as plugins can't be transferred to users without 2FA.
			if ( class_exists( 'Two_Factor_Core' ) && ! \Two_Factor_Core::is_user_using_two_factor( $user->ID ) ) {
				$disabled_users[ $user->ID ] = true;
			}
		}
	}
	if ( ! $users ) {
		echo '<div class="plugin-notice notice notice-error notice-alt"><p>' . esc_html__( 'To transfer a plugin, you must first add the new owner as a committer.', 'wporg-plugins' ) . '</p></div>';
		return;
	}

	// Users must have 2FA enabled to be able to transfer a plugin.
	if ( $disabled_users ) {
		echo '<div class="plugin-notice notice notice-info notice-alt"><p>' . esc_html__( 'Only users with Two-Factor authentication enabled can be selected.', 'wporg-plugins' ) . '</p></div>';
	}

	echo '<form method="POST" action="' . esc_url( Template::get_self_transfer_link() ) . '" onsubmit="return ( 0 != document.getElementById(\'transfer-new-owner\').value ) && confirm( jQuery(this).prev(\'.notice\').text() );">';
	echo '<p><label for="new_owner">' . esc_html__( 'New Owner', 'wporg-plugins' ) . '</label><br>';
	echo '<select id="transfer-new-owner" name="new_owner">';
	echo '<option value="0">---</option>';
	foreach ( $users as $user ) {
		printf(
			'<option value="%d" %s>%s</option>' . "\n",
			esc_attr( $user->ID ),
			disabled( isset( $disabled_users[ $user->ID ] ), true, false ),
			esc_html( $user->display_name . ' (' . $user->user_login . ')' )
		);
	}
	echo '</select></p>';

	// Translators: %s is the plugin name, as defined by the plugin itself.
	echo '<p class="wp-block-button is-small"><button class="wp-block-button__link" type="submit">' . esc_html( sprintf( __( 'Please transfer %s.', 'wporg-plugins' ), get_the_title() ) ) . '</button></p>';
	echo '</form>';

}

function the_plugin_release_confirmation_form() {
	$post = get_post();

	if ( ! current_user_can( 'plugin_manage_releases', $post ) ) {
		return;
	}

	$confirmations_required = $post->release_confirmation;

	echo '<h4>' . esc_html__( 'Release Confirmation', 'wporg-plugins' ) . '</h4>';
	if ( $confirmations_required ) {
		echo '<p>' . wp_kses_post( __( 'Release confirmations for this plugin are <strong>enabled</strong>.', 'wporg-plugins' ) ) . '</p>';
	} else {
		echo '<p>' . wp_kses_post( __( 'Release confirmations for this plugin are <strong>disabled</strong>', 'wporg-plugins' ) ) . '</p>';
	}
	echo '<p>' . esc_html__( 'All future releases will require email confirmation before being made available. This increases security and ensures that plugin releases are only made when intended.', 'wporg-plugins' ) . '</p>';

	if ( ! $confirmations_required && 'trunk' === $post->stable_tag ) {
		echo '<div class="plugin-notice notice notice-warning notice-alt"><p>';
			esc_html_e( 'Release confirmations currently require tagged releases, as you&#8217;re releasing from trunk they cannot be enabled.', 'wporg-plugins' );
		echo '</p></div>';

	} else if ( ! $confirmations_required ) {
		echo '<div class="plugin-notice notice notice-warning notice-alt"><p>';
			echo wp_kses_post( __( '<strong>Warning:</strong> Enabling release confirmations is intended to be a <em>permanent</em> action. There is no way to disable this without contacting the plugins team.', 'wporg-plugins' ) );
		echo '</p></div>';

		echo '<form method="POST" action="' . esc_url( Template::get_enable_release_confirmation_link() ) . '" onsubmit="return confirm( jQuery(this).prev(\'.notice\').text() );">';
		echo '<p class="wp-block-button is-small"><button class="wp-block-button__link" type="submit">' . esc_html__( 'I understand, please enable release confirmations.', 'wporg-plugins' ) . '</button></p>';
		echo '</form>';

	} else {
		/* translators: 1: plugins@wordpress.org */
		echo '<p>' . sprintf( esc_html__( 'To disable release confirmations, please contact the plugins team by emailing %s.', 'wporg-plugins' ), 'plugins@wordpress.org' ) . '</p>';
	}
}

/**
 * Displays a persistent notice to the plugin author.
 */
function the_author_notice( $post = null ) {
	$post = get_post( $post );

	if ( ! current_user_can( 'plugin_admin_edit', $post->ID ) ) {
		return;
	}

	$notice = get_post_meta( $post->ID, '_author_notice', true );

	if ( $notice && $notice['type'] && $notice['html'] ) {
		printf(
			'<div class="notice notice-alt notice-%s">%s</div>',
			esc_attr( $notice['type'] ),
			'<p><strong>' . esc_html__( 'A note from the Plugins Team, visible only to the plugin author &amp; committers.', 'wporg-plugins' ) . '</strong></p>' .
			wp_kses_post( $notice['html'] ) // Should have wrapping <p> tags.
		);
	}

	$import_warnings = get_post_meta( $post->ID, '_import_warnings', true );
	if ( $import_warnings ) {

		if ( ! wp_is_numeric_array( $import_warnings ) ) {
			// error_code => error_data, convert to error_code => human_readable_error

			foreach ( $import_warnings as $error_code => $error_data ) {
				$import_warnings[ $error_code ] = Readme_Validator::instance()->translate_code_to_message( $error_code, $error_data );
			}
		} else {
			// back-compat; previously this was an array of numeric indexed human-readable strings.
		}
	} else {
		$import_warnings = array();
	}

	// Kept apart from the import warnings, so they stay until a translation import of the same branch succeeds.
	$i18n_import_warnings = get_post_meta( $post->ID, '_i18n_import_warnings', true );
	if ( $i18n_import_warnings ) {
		foreach ( $i18n_import_warnings as $branch_warnings ) {
			foreach ( $branch_warnings as $error_code => $error_data ) {
				// A new stable tag isn't always imported, so problems found in an earlier one can be stale.
				if ( 'stable' === $error_data['branch'] && $error_data['tag'] !== $post->stable_tag ) {
					continue;
				}

				$import_warnings[] = Readme_Validator::instance()->translate_code_to_message( $error_code, $error_data );
			}
		}
	}

	if ( $import_warnings ) {
		$import_warnings = '<ul><li><p>' . implode( '</p></li><li><p>', $import_warnings ) . '</p></li></ul>';
		printf(
			'<div class="notice notice-error notice-alt">%s</div>',
			'<p><strong>' . esc_html__( 'During the last import of your plugin the following warnings were encountered. This message is visible only to the plugin authors &amp; committers.', 'wporg-plugins' ) . '</strong></p>' .
			wp_kses_post( $import_warnings )
		);
	}
}

/**
 * Displays a notice naming the guidelines the plugin doesn't currently meet.
 *
 * @param int|\WP_Post|null $post Optional. Post ID or post object. Defaults to global $post.
 */
function the_guideline_label_notice( $post = null ) {
	$post   = get_post( $post );
	$labels = $post && ! in_array( $post->post_status, array( 'closed', 'disabled' ), true ) ? Guideline_Labels::get( $post ) : array();

	if ( ! $labels ) {
		return;
	}

	$reasons = array();
	foreach ( $labels as $label ) {
		$reasons[] = sprintf(
			/* translators: 1: Link to the guideline, e.g. "Guideline 8". 2: Description of the issue. */
			__( '%1$s: %2$s', 'wporg-plugins' ),
			sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $label['url'] ),
				/* translators: %d: Guideline number. */
				esc_html( sprintf( __( 'Guideline %d', 'wporg-plugins' ), $label['guideline'] ) )
			),
			esc_html( trim( $label['message'] . ' ' . $label['detail'] ) )
		);
	}

	$flagged = sprintf(
		/* translators: %s: Month and year the plugin was labeled. */
		__( 'Flagged %s.', 'wporg-plugins' ),
		wp_date( _x( 'F Y', 'guideline label date format', 'wporg-plugins' ), min( wp_list_pluck( $labels, 'labeled_at' ) ) )
	);

	if ( 1 === count( $reasons ) ) {
		$body = '<p>' . $reasons[0] . ' ' . esc_html( $flagged ) . '</p>';
	} else {
		$body = '<ul><li>' . implode( '</li><li>', $reasons ) . '</li></ul><p>' . esc_html( $flagged ) . '</p>';
	}

	printf(
		'<div class="notice notice-warning notice-alt"><p><strong>%1$s</strong></p>%2$s</div>',
		esc_html__( 'This plugin doesn’t currently meet the Plugin Directory guidelines.', 'wporg-plugins' ),
		wp_kses_post( $body )
	);
}

/**
 * Returns the current plugin's excerpt as plain text, for the card and the embed.
 *
 * Excerpts are plain text by construction (the readme parser strips them), but
 * excerpts imported from a plugin file header can still carry markup. Line
 * breaks become spaces so the words on either side stay apart, then the tags
 * go. Texturize runs first so that text inside <code> keeps its literal
 * quotes, matching what the_excerpt() printed. The result is unescaped text:
 * callers wrap it in esc_html().
 *
 * @return string The excerpt as plain text.
 */
function get_plugin_excerpt_text() {
	$excerpt = wptexturize( get_the_excerpt() );
	$excerpt = preg_replace( '#<br\b[^>]*>#i', ' ', $excerpt );

	return wp_strip_all_tags( $excerpt, true );
}
