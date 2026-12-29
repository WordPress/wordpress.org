<?php
namespace WordPressdotorg\Plugin_Directory\Shortcodes;

use WordPressdotorg\Plugin_Directory\Plugin_I18n;
use WordPressdotorg\Plugin_Directory\Tools;

use const WordPressdotorg\Plugin_Directory\PLUGIN_DIR;
use const WordPressdotorg\Plugin_Directory\PLUGIN_FILE;

/**
 * The [wporg-plugins-developers] shortcode handler to display developer information.
 *
 * @package WordPressdotorg\Plugin_Directory\Shortcodes
 */
class Developers {

	/**
	 * @return string
	 */
	static function display() {
		$post  = get_post();
		$slug  = $post->post_name;
		$title = get_the_title( $post );

		$output = '<div class="plugin-contributors">';

		$output .= '<p>' . sprintf(
			/* translators: %s: plugin name */
			__( '&#8220;%s&#8221; is open source software. The following people have contributed to this plugin.', 'wporg-plugins' ),
			esc_html( $title )
		) . '</p>';

		ob_start();
		the_widget( 'WordPressdotorg\Plugin_Directory\Widgets\Contributors', array(), array(
			'before_title'  => '<span class="screen-reader-text">',
			'after_title'   => '</span>',
			'before_widget' => '',
			'after_widget'  => '',
		) );

		$output .= ob_get_clean();
		$output .= '</div>';

		$output .= '<div class="plugin-development">';

		$locales = Plugin_I18n::instance()->get_translations( $slug );
		if ( ! empty( $locales ) ) {
			$output .= '<p>';

			$wp_locales    = wp_list_pluck( $locales, 'wp_locale' );
			$locales_count = get_sites( [
				'network_id' => WPORG_GLOBAL_NETWORK_ID,
				'public'     => 1,
				'path'       => '/',
				'locale__in' => $wp_locales,
				'number'     => '',
				'count'      => true,
			] );

			if ( $locales_count ) {
				$output .= sprintf(
					/* translators: 1: plugin name, 2: number of locales */
					_n(
						'&#8220;%1$s&#8221; has been translated into %2$d locale.',
						'&#8220;%1$s&#8221; has been translated into %2$d locales.',
						$locales_count,
						'wporg-plugins'
					),
					esc_html( $title ),
					number_format_i18n( $locales_count )
				) . ' ';

				$output .= sprintf(
					/* translators: URL to translator view */
					__( 'Thank you to <a href="%s">the translators</a> for their contributions.', 'wporg-plugins' ),
					esc_url( "https://translate.wordpress.org/projects/wp-plugins/{$slug}/contributors" )
				);
				$output .= '</p>';
			}
		}

		// Plugins that are not prepared for localization have no code project on translate.wordpress.org.
		$plugin_i18n     = Plugin_I18n::instance();
		$is_translatable = $plugin_i18n->get_gp_branch_id( $slug, 'stable' ) || $plugin_i18n->get_gp_branch_id( $slug, 'dev' );

		if ( $is_translatable ) {
			$output .= '<p>' . sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( 'https://translate.wordpress.org/projects/wp-plugins/' . $slug ),
				sprintf(
					/* translators: %s: plugin name */
					__( 'Translate &#8220;%s&#8221; into your language.', 'wporg-plugins' ),
					esc_html( $title )
				)
			) . '</p>';
		}

		$output .= '<h3>' . __( 'Interested in development?', 'wporg-plugins' ) . '</h3>';

		$output .= '<p>' . sprintf(
			/* translators: 1: Trac URL, 2: SVN repository URL, 3: development log URL, 4: RSS URL */
			__( '<a href="%1$s">Browse the code</a>, check out the <a href="%2$s">SVN repository</a>, or subscribe to the <a href="%3$s">development log</a> by <a href="%4$s">RSS</a>.', 'wporg-plugins' ),
			esc_url( "https://plugins.trac.wordpress.org/browser/{$slug}/" ),
			esc_url( "https://plugins.svn.wordpress.org/{$slug}/" ),
			esc_url( "https://plugins.trac.wordpress.org/log/{$slug}/" ),
			esc_url( "https://plugins.trac.wordpress.org/log/{$slug}/?limit=100&mode=stop_on_copy&format=rss" )
		) . '</p>';

		if ( is_user_logged_in() ) {
			$subscribed = Tools::subscribed_to_plugin_commits( $post, get_current_user_id() );
			$email_url  = esc_url( add_query_arg( array(
				'_wpnonce' => wp_create_nonce( 'wp_rest' ),
				( $subscribed ? 'unsubscribe' : 'subscribe' ) => '1',
			), home_url( "wp-json/plugins/v1/plugin/{$slug}/commit-subscription" ) ) );

			if ( $subscribed ) {
				$output .= '<div class="notice notice-info notice-alt"><p>' . sprintf(
					/* translators: 1: email subscription URL */
					__( 'You are currently receiving emails for each plugin commit <a href="%1$s">unsubscribe by clicking here</a>.', 'wporg-plugins' ),
					$email_url
				) . '</p></div>';
			} else {
				wp_enqueue_script(
					'wporg-plugins-commit-subscription',
					plugins_url( 'js/commit-subscription.js', PLUGIN_FILE ),
					array(),
					(string) filemtime( PLUGIN_DIR . '/js/commit-subscription.js' ),
					true
				);

				$output .= '<p>' . sprintf(
					/* translators: 1: email subscription URL, 2: Confirm of subscribe-by-email */
					__( 'You can also subscribe to emails for each plugin commit by <a href="%1$s" class="plugin-commit-subscribe" data-confirm="%2$s">clicking here</a>.', 'wporg-plugins' ),
					$email_url,
					esc_attr( sprintf(
						/* translators: %s: plugin name */
						__( 'Are you sure you want to subscribe to email notifications for each commit to %s?', 'wporg-plugins' ),
						$title
					) )
				) . '</p>';
			}
		}

		$output .= '</div>';

		return $output;
	}
}
