<?php
/**
 * Template for component pages, for make/core.
 */

$trac_name = 'Core';
if ( isset( $wporg_trac_notifications ) ) {
	$trac_name = $wporg_trac_notifications->trac_name();
}
?>
<?php get_header(); ?>

	<div id="primary" class="content-area">
		<div role="main">
		<h1><?php printf( 'WordPress %s Components', esc_html( $trac_name ) ); ?></h1>

<?php
	if ( $cached = get_transient( 'trac_components_page' ) ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Component page content plus the table the component_table_row action renders.
		echo $cached;
	} else {
		ob_start();
		$post = get_page_by_path( 'components' );
		setup_postdata( $post );

		the_content();
		if ( have_posts() ) :
			echo '<table>';
			while ( have_posts() ) : the_post();
				do_action( 'component_table_row', get_post() );
			endwhile;
			echo '</table>';
		endif;

		$cache = ob_get_clean();
		set_transient( 'trac_components_page', $cache, apply_filters( 'trac_components_page_cache_time', 300 ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Component page content plus the table the component_table_row action renders.
		echo $cache;
	}
?>

		</div>

	</div><!-- #primary -->
	<div id="primary-modal"></div>

	<!-- A fake o2 content area, so that it doesn't overwrite the table -->
	<div style="display: none;"><div id="content"></div></div>
<?php get_sidebar(); ?>
<?php get_footer(); ?>
