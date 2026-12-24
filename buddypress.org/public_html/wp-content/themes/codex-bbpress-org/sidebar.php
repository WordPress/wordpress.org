<?php
/**
 * The sidebar for the bbPress Codex.
 *
 * @package codex-bbpress-org
 */

?>
</div>
<div class="sidebar">

	<?php
	if ( get_post() && ( is_page() || is_front_page() ) ) :

		$toc = Codex_Loader::create_page_toc();

		if ( !empty( $toc ) ) : ?>

		<div class="widget table-of-contents-widget listified">
			<?php echo wp_kses_post( $toc ); ?>
		</div>

		<?php endif;

		global $post;

		$show_related = true;

		if ( !empty( $post->post_parent ) ) {
			$children = wp_list_pages('title_li=&echo=0&child_of=' . $post->post_parent );
			$rel      = '<ul>' . $children . '</ul>';
			echo '<div class="related-content-widget widget listified"><h2 class="widgettitle">Similar</h2>' . wp_kses_post( $rel ) . '</div>';
			$show_related = false;
		} else {
			$children = wp_list_pages('title_li=&echo=0&child_of=' . $post->ID );
			if ( !empty( $children ) ) {
				$rel = '<ul>' . $children . '</ul>';
				echo '<div class="related-content-widget widget listified"><h2 class="widgettitle">Subpages</h2>' . wp_kses_post( $rel ) . '</div>';
				$show_related = false;
			}
		}

		if ( ! is_page( 'home' ) && !empty( $show_related ) ) {
			$rel      = '';
			$cat      = get_the_category();
			$incat    = ! empty( $cat[0]->term_id ) ? '&cat=' . $cat[0]->term_id : '';
			$relateds = get_posts( 'nopaging=1&post_type=page&post_parent=0&orderby=title&order=ASC&exclude=' . $post->ID . $incat );
			if ( $relateds ) {
				foreach ( $relateds as $related ) {
					$title = apply_filters( 'the_title', $related->post_title );
					$rel  .= '<li><a href="' . esc_url( get_permalink( $related->ID ) ) . '" title="' . esc_attr( wp_strip_all_tags( $title ) ) . '">' . $title . '</a></li>';
				}
				$rel = '<ul>' . $rel . '</ul>';
				echo '<div class="related-content-widget widget listified"><h2 class="widgettitle">Related</h2>' . wp_kses_post( $rel ) . '</div>';
			}
		} ?>

	<?php endif; ?>

	<div class="search-widget">
		<form method="get" id="searchform" action="<?php bloginfo( 'url' ); ?>/">
			<input type="text" value="<?php the_search_query(); ?>" name="s" id="s" placeholder="Search" />
		</form>
	</div>

	<div class="user-widget">
		<ul>
			<?php if ( current_user_can( 'edit_pages' ) ) : ?>
				<li><a href="<?php bloginfo( 'url' ); ?>/wp-admin/post-new.php?post_type=page">Create New Page</a></li>
			<?php endif; ?>
			<?php if ( is_user_logged_in() ) : ?>
				<li><?php edit_post_link( esc_html__( 'Edit This Page', 'bborg' ) ); ?></li>
			<?php endif; ?>
			<?php if ( ! is_user_logged_in() ) : ?>
				<li><a href="<?php echo esc_url( wp_login_url() ); ?>">Log In</a></li>
				<li><a href="<?php echo esc_url( wp_registration_url() ); ?>">Register</a></li>
			<?php endif; ?>
		</ul>
	</div>
</div>
