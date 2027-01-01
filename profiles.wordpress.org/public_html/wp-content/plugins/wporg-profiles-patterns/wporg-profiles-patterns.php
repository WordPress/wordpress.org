<?php
/**
 * Plugin Name: WordPress.org Profiles Patterns
 * Plugin URI: https://wordpress.org/
 * License: GPL2
 * Version: 1.0
 * Description: Shows the patterns a user has published in the Pattern Directory on their profile.
 *
 * The Profiles theme places the output by firing two actions, each with the user's nicename and whether
 * the tab is the selected one:
 *
 *     do_action( 'wporg_profiles_patterns_tab', $nicename, $is_active );   // After the Photos tab.
 *     do_action( 'wporg_profiles_patterns_panel', $nicename, $is_active ); // After the Photos panel.
 *
 * @package WordPressdotorg\Profiles
 */

namespace WordPressdotorg\Profiles\Patterns;

defined( 'ABSPATH' ) || die();

const API_URL  = 'https://wordpress.org/patterns/wp-json/wp/v2/wporg-pattern';
const PER_PAGE = 6;

add_action( 'wporg_profiles_patterns_tab', __NAMESPACE__ . '\render_tab', 10, 2 );
add_action( 'wporg_profiles_patterns_panel', __NAMESPACE__ . '\render_panel', 10, 2 );

/**
 * Get a user's published patterns, newest first.
 *
 * @param string $nicename The user's nicename.
 * @return array {
 *     @type int   $total    Number of published patterns.
 *     @type array $patterns The latest patterns, as returned by the REST API.
 * }
 */
function get_patterns( $nicename ) {
	$cache_key = 'wporg_profiles_patterns_' . md5( $nicename );
	$data      = get_transient( $cache_key );

	if ( is_array( $data ) ) {
		return $data;
	}

	$data = array(
		'total'    => 0,
		'patterns' => array(),
	);

	$url = add_query_arg(
		array(
			'author_name' => rawurlencode( $nicename ),
			// Each translation is a pattern of its own, by the same author. Only list the originals.
			'locale'      => 'en_US',
			'orderby'     => 'date',
			'per_page'    => PER_PAGE,
			'_fields'     => 'title,link,meta',
		),
		API_URL
	);

	$response = wp_remote_get( $url );
	$patterns = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( 200 !== wp_remote_retrieve_response_code( $response ) || ! is_array( $patterns ) ) {
		// Try again soon, without sending a request on every page view in the meantime.
		set_transient( $cache_key, $data, MINUTE_IN_SECONDS );

		return $data;
	}

	$data['total']    = (int) wp_remote_retrieve_header( $response, 'x-wp-total' );
	$data['patterns'] = $patterns;

	set_transient( $cache_key, $data, HOUR_IN_SECONDS );

	return $data;
}

/**
 * Get the URL of a pattern's preview image.
 *
 * Matches the `wporg/pattern-thumbnail` block in the Pattern Directory theme.
 *
 * @param array $pattern A pattern, as returned by the REST API.
 * @return string
 */
function get_preview_image_url( $pattern ) {
	$viewport_width = absint( $pattern['meta']['wpop_viewport_width'] ?? 0 );

	$view_url = add_query_arg(
		array(
			'view' => 1,
			'v'    => '20240223',
		),
		$pattern['link']
	);

	return add_query_arg(
		array(
			'scale'         => 2,
			'w'             => 800,
			'vpw'           => $viewport_width ? $viewport_width : 1200,
			'vph'           => 300,
			'screen_height' => 3600,
		),
		'https://s0.wp.com/mshots/v1/' . rawurlencode( $view_url )
	);
}

/**
 * Output the Patterns tab, if the user has published patterns.
 *
 * @param string $nicename  The user's nicename.
 * @param bool   $is_active Whether this is the selected tab.
 */
function render_tab( $nicename, $is_active = false ) {
	$data = get_patterns( $nicename );

	if ( ! $data['total'] ) {
		return;
	}

	?>
	<li class="<?php echo $is_active ? 'active' : 'inactive'; ?>">
		<a href="#content-patterns"<?php echo $is_active ? ' aria-current="page"' : ''; ?>>
			<?php esc_html_e( 'Patterns', 'wporg' ); ?>
			<span class="ct"><?php echo esc_html( number_format_i18n( $data['total'] ) ); ?></span>
		</a>
	</li>
	<?php
}

/**
 * Output the Patterns panel, if the user has published patterns.
 *
 * @param string $nicename  The user's nicename.
 * @param bool   $is_active Whether this is the selected tab.
 */
function render_panel( $nicename, $is_active = false ) {
	$data = get_patterns( $nicename );

	if ( ! $data['total'] ) {
		return;
	}

	$count = number_format_i18n( $data['total'] );

	?>
	<div id="content-patterns" class="info-group pp-panel <?php echo $is_active ? 'active' : 'inactive'; ?>">
		<div class="pp-card">
			<div class="pp-group">
				<div class="pp-group-head">
					<h3><?php esc_html_e( 'Patterns', 'wporg' ); ?></h3>
					<span class="pp-gct">
						<?php
						/* translators: %s: Number of patterns. */
						echo esc_html( sprintf( _n( '%s pattern', '%s patterns', $data['total'], 'wporg' ), $count ) );
						?>
					</span>
				</div>
				<ul class="pp-theme-grid pp-pattern-grid">
					<?php foreach ( $data['patterns'] as $pattern ) : ?>
						<li>
							<a href="<?php echo esc_url( $pattern['link'] ); ?>" aria-hidden="true" tabindex="-1">
								<img
									loading="lazy"
									src="<?php echo esc_url( get_preview_image_url( $pattern ) ); ?>"
									alt=""
									style="display: block; width: 100%; aspect-ratio: 4 / 3; object-fit: cover; object-position: top;"
								>
							</a>
							<div class="pp-theme-body">
								<h4><a href="<?php echo esc_url( $pattern['link'] ); ?>"><?php echo wp_kses( $pattern['title']['rendered'], array() ); ?></a></h4>
							</div>
						</li>
					<?php endforeach; ?>
				</ul>
				<p class="pp-foot">
					<a class="pp-btn-ghost" href="<?php echo esc_url( 'https://wordpress.org/patterns/author/' . rawurlencode( $nicename ) . '/' ); ?>">
						<?php
						/* translators: %s: Number of patterns. */
						echo esc_html( sprintf( _n( 'View %s pattern in the Pattern Directory', 'View all %s patterns in the Pattern Directory', $data['total'], 'wporg' ), $count ) );
						?>
					</a>
				</p>
			</div>
		</div>
	</div>
	<?php
}
