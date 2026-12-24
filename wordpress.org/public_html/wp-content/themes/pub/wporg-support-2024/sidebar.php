
<div class="entry-meta sidebar">

	<?php if ( is_user_logged_in() ) : ?>

		<div class="my-account">
			<ul>
				<li><?php
					printf(
						/* translators: %s: Current user's profile link. */
						esc_html__( 'Howdy, %s', 'wporg-forums' ),
						'<a href="' . esc_url( bbp_get_user_profile_url( bbp_get_current_user_id() ) ) . '">' . esc_html( bbp_get_current_user_name() ) . '</a>'
					);
				?></li>
				<li><a href="<?php echo esc_url( wp_logout_url() ); ?>"><?php esc_html_e( 'Log Out', 'wporg-forums' ); ?></a></li>
			</ul>
		</div>

	<?php endif; ?>

	<?php if ( function_exists( 'is_bbpress' ) && ( is_bbpress() ) || is_page() ) : ?>

		<?php $has_forum_feeds = bbp_is_single_forum() || ( bb_is_intl_forum() && bb_base_topic_search_query( false ) ); ?>

		<?php if ( $has_forum_feeds ) : ?>

			<?php
				// Always run: this also unhooks the `view=all` argument from forum permalinks, including the feed links below.
				ob_start();
				bb_base_single_forum_description();
				$forum_info = trim( ob_get_clean() );

				$forum_subscription_link = is_user_logged_in() ? bbp_get_forum_subscription_link() : '';
			?>

			<?php if ( $forum_info || $forum_subscription_link ) : ?>

				<div>
					<ul class="forum-info">
						<?php
						// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Captured template output, escaped where it is built.
						echo $forum_info;
						?>
						<?php if ( $forum_subscription_link ) : ?>
							<li class="forum-subscribe"><?php echo wp_kses_post( $forum_subscription_link ); ?></li>
						<?php endif; ?>
					</ul>
				</div>

			<?php endif; ?>

		<?php elseif ( wporg_support_is_compat_view() ) : ?>

			<?php do_action( 'wporg_compat_view_sidebar' ); ?>

		<?php elseif ( bbp_is_single_topic() || bbp_is_topic_edit() || bbp_is_single_reply() || bbp_is_reply_edit() ) : ?>

			<?php do_action( 'wporg_compat_single_topic_sidebar_pre' ); ?>

			<div>
				<?php bbp_topic_tag_list( 0, array(
					'before' => '<h2>' . __( 'Tags', 'wporg-forums' ) . '</h2><ul class="topic-tags"><li class="tag">',
					'after'  => '</li></ul>',
					'sep'    => '</li><li class="tag">',
				) ); ?>
			</div>

			<div>
				<ul class="topic-info">
					<?php bb_base_single_topic_description(); ?>
				</ul>
			</div>

			<?php if ( current_user_can( 'moderate', bbp_get_topic_id() ) || wporg_support_current_user_can_stick( bbp_get_topic_id() ) ) : ?>

				<div>
					<?php bbp_topic_admin_links( array (
						'id'     => bbp_get_topic_id(),
						'before' => '<h2>' . __( 'Admin', 'wporg-forums' ) . '</h2><ul class="topic-admin-links"><li>',
						'after'  => '</li></ul>',
						'sep'    => '</li><li>',
						'links'  => array()
					) ); ?>
				</div>

			<?php endif; ?>

		<?php elseif ( is_tax( 'topic-tag' ) ) : ?>

			<?php
				$term_subscription = '';
				if ( function_exists( 'WordPressdotorg\Forums\Term_Subscription\get_subscription_link' ) ) {
					$term_subscription = WordPressdotorg\Forums\Term_Subscription\get_subscription_link( get_queried_object()->term_id );
				}
				if ( $term_subscription ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Subscription renderer escapes fields and includes a confirmation handler.
					echo '<div>' . $term_subscription . "</div>\n";
				}
			?>

		<?php endif; ?>

		<?php if ( ! bbp_is_single_user() && ! ( wporg_support_is_compat_forum() ) ) : ?>

			<div>
				<h2><?php esc_html_e( 'Topics', 'wporg-forums' ); ?></h2>

				<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- do_blocks() renders the block markup defined here; escaping it would print the markup.
				echo do_blocks(
					sprintf(
						'<!-- wp:group {"style":{"spacing":{"blockGap":"var:preset|spacing|10"}},"className":"topic-views is-style-cards-grid","layout":{"type":"grid"},"fontSize":"small"} -->
						<div class="topic-views wp-block-group is-style-cards-grid">%s</div>
						<!-- /wp:group -->',
						wporg_support_get_sidebar_topics()
					)
				); ?>
			</div>

		<?php endif; ?>

		<?php if ( $has_forum_feeds || ( bbp_is_single_view() && ! wporg_support_is_compat_view() ) || is_tax( 'topic-tag' ) ) : ?>

			<div>
				<h2><?php esc_html_e( 'Feeds', 'wporg-forums' ); ?></h2>
				<ul class="forum-feeds">
					<?php if ( $has_forum_feeds ) : ?>
						<li><a class="feed" href="<?php bbp_forum_permalink(); ?>feed/"><?php esc_html_e( 'RSS Recent Posts', 'wporg-forums' ); ?></a></li>
						<li><a class="feed" href="<?php bbp_forum_permalink(); ?>feed/?type=topic"><?php esc_html_e( 'RSS Recent Topics', 'wporg-forums' ); ?></a></li>
					<?php else : ?>
						<li><a class="feed" href="<?php bbp_forums_url(); ?>feed/"><?php esc_html_e( 'RSS Recent Posts', 'wporg-forums' ); ?></a></li>
						<li><a class="feed" href="<?php bbp_topics_url(); ?>feed/"><?php esc_html_e( 'RSS Recent Topics', 'wporg-forums' ); ?></a></li>
					<?php endif; ?>
				</ul>
			</div>

		<?php endif; ?>

	<?php endif; ?>

</div>
