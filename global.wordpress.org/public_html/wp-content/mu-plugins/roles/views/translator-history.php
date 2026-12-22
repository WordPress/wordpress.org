<?php
/**
 * Admin view for the Translator History page.
 *
 * @package Rosetta
 *
 * @var WP_User|false                              $user          The user whose history is shown.
 * @var Rosetta_Translator_History_List_Table|null $list_table    The list table.
 * @var int[]                                      $totals        Number of translations per status.
 * @var int                                        $self_approved Number of current translations the user approved themselves.
 * @var object|null                                $all_time      All-time suggested and approved counts, and the first date.
 * @var GP_Locale                                  $gp_locale     GlotPress locale of the current site.
 * @var string[]                                   $role_names    Names of the user's roles on this site.
 */

?>
<div class="wrap">
	<h1><?php esc_html_e( 'Translator History', 'rosetta' ); ?></h1>

	<?php if ( isset( $_GET['error'] ) && 'no-user-found' === $_GET['error'] ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
		<div class="notice notice-error"><p><?php esc_html_e( 'No user was found.', 'rosetta' ); ?></p></div>
	<?php endif; ?>

	<form method="post">
		<p>
			<label for="translator-history-user"><?php esc_html_e( 'Username, user ID or profile slug', 'rosetta' ); ?></label>
			<input type="text" class="regular-text" name="user" id="translator-history-user" value="<?php echo $user ? esc_attr( $user->user_login ) : ''; ?>" autocomplete="off" spellcheck="false" required>
			<?php wp_nonce_field( 'translator-history', '_nonce_translator-history' ); ?>
			<?php submit_button( __( 'Look up', 'rosetta' ), 'primary', '', false ); ?>
		</p>
	</form>

	<?php if ( $user ) : ?>
		<p>
			<strong><a href="<?php echo esc_url( 'https://profiles.wordpress.org/' . $user->user_nicename . '/' ); ?>"><?php echo esc_html( $user->user_login ); ?></a></strong>
			&middot; <?php echo $role_names ? esc_html( implode( ', ', $role_names ) ) : esc_html__( 'No role on this site', 'rosetta' ); ?>
		</p>
		<p>
			<?php
			printf(
				/* translators: 1: Waiting, 2: Changes requested, 3: Fuzzy, 4: Current, 5: Rejected, 6: Replaced; all are numbers of translations. */
				esc_html__( 'Waiting: %1$s, Changes requested: %2$s, Fuzzy: %3$s, Current: %4$s, Rejected: %5$s, Replaced: %6$s', 'rosetta' ),
				esc_html( number_format_i18n( $totals['waiting'] ) ),
				esc_html( number_format_i18n( $totals['changesrequested'] ) ),
				esc_html( number_format_i18n( $totals['fuzzy'] ) ),
				esc_html( number_format_i18n( $totals['current'] ) ),
				esc_html( number_format_i18n( $totals['rejected'] ) ),
				esc_html( number_format_i18n( $totals['old'] ) )
			);
			?>
		</p>
		<?php if ( $self_approved ) : ?>
			<p>
				<?php
				printf(
					/* translators: %s: Number of translations. */
					esc_html( _n( '%s of the current translations was approved by the user.', '%s of the current translations were approved by the user.', $self_approved, 'rosetta' ) ),
					esc_html( number_format_i18n( $self_approved ) )
				);
				?>
			</p>
		<?php endif; ?>
		<?php if ( $all_time ) : ?>
			<p>
				<?php
				if ( $all_time->since ) {
					printf(
						/* translators: 1: Language name, 2: Number of suggested translations, 3: Number of approved translations, 4: Date. */
						esc_html__( 'All time in %1$s: %2$s suggested, %3$s approved, since %4$s. These include replaced translations and removed strings.', 'rosetta' ),
						esc_html( $gp_locale->native_name ),
						esc_html( number_format_i18n( $all_time->suggested ) ),
						esc_html( number_format_i18n( $all_time->accepted ) ),
						esc_html( mysql2date( get_option( 'date_format' ), $all_time->since ) )
					);
				} else {
					printf(
						/* translators: 1: Language name, 2: Number of suggested translations, 3: Number of approved translations. */
						esc_html__( 'All time in %1$s: %2$s suggested, %3$s approved. These include replaced translations and removed strings.', 'rosetta' ),
						esc_html( $gp_locale->native_name ),
						esc_html( number_format_i18n( $all_time->suggested ) ),
						esc_html( number_format_i18n( $all_time->accepted ) )
					);
				}
				?>
			</p>
		<?php endif; ?>

		<form method="get">
			<input type="hidden" name="page" value="<?php echo esc_attr( Rosetta_Translator_History::PAGE_SLUG ); ?>">
			<input type="hidden" name="user_id" value="<?php echo esc_attr( $user->ID ); ?>">
			<?php $list_table->display(); ?>
		</form>
	<?php endif; ?>
</div>
