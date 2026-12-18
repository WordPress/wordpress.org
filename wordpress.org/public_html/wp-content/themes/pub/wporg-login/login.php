<?php
/**
 * The login form Template
 *
 * @package wporg-login
 */

get_header();

// Prefill the username if possible.
$username = $_REQUEST['user'] ?? ( wp_parse_auth_cookie()['username'] ?? '' );
if ( ! is_string( $username ) ) {
	$username = '';
}

// Redirect is validated at redirect time, just pass through whatever we can.
if ( ! empty( $_REQUEST['redirect_to'] ) && is_string( $_REQUEST['redirect_to'] ) ) {
	$redirect = wp_unslash( $_REQUEST['redirect_to'] );
} elseif ( $referer = wp_get_referer() ) {
	$redirect = $referer;
} else {
	$redirect = 'https://profiles.wordpress.org/';
}
?>

<form name="loginform" id="loginform" action="<?php echo esc_url( site_url( 'wp-login.php', 'login_post' ) ); ?>" method="post">
	<p class="intro"><?php echo wp_kses_post( wporg_login_wporg_is_starpress() ); ?></p>
	<p class="login-username">
		<label for="user_login"><?php esc_html_e( 'Username or Email Address', 'wporg' ); ?></label>
		<input type="text" name="log" id="user_login" class="input" value="<?php echo esc_attr( $username ); ?>" size="20" autocomplete="username webauthn" />
	</p>
	<p class="login-password">
		<label for="user_pass"><?php esc_html_e( 'Password', 'wporg' ); ?></label>
		<span class="wp-pwd" style="display:block;">
			<input type="password" name="pwd" id="user_pass" class="input password-input" value="" size="20" autocomplete="current-password webauthn" />
			<button type="button" id="wp-hide-pw" class="button button-secondary wp-hide-pw hide-if-no-js" aria-label="<?php esc_attr_e( 'Show password', 'wporg' ); ?>">
				<span class="dashicons dashicons-visibility" aria-hidden="true"></span>
			</button>
		</span>
	</p>
	<?php do_action( 'login_form' ); ?>
	<p class="login-remember"><label><input name="rememberme" type="checkbox" id="rememberme" value="forever" /> <?php esc_html_e( 'Remember me', 'wporg' ); ?></label></p>
	<p class="login-submit">
		<input type="submit" name="wp-submit" id="wp-submit" class="button button-primary" value="<?php esc_attr_e( 'Log In', 'wporg' ); ?>" />
		<input type="hidden" name="redirect_to" value="<?php echo esc_url( $redirect ); ?>" />
	</p>
</form>

<?php
/**
 * Fires below the login form, for other ways to log in.
 *
 * The Two Factor plugin for WordPress.org prints the passkey button here. The `webauthn` autofill tokens of
 * the fields above are for the same: they let a browser offer passkeys, and do nothing until a script asks.
 */
do_action( 'wporg_login_after_form' );
?>

<p id="nav">
	<a href="<?php echo esc_url( wp_lostpassword_url() ); ?>" title="<?php esc_attr_e( 'Lost your password?', 'wporg' ); ?>"><?php esc_html_e( 'Lost your password?', 'wporg' ); ?></a> &nbsp; • &nbsp;
	<a href="<?php echo esc_url( wp_registration_url() ); ?>" title="<?php esc_attr_e( 'Create an account', 'wporg' ); ?>"><?php esc_html_e( 'Create an account', 'wporg' ); ?></a>
</p>

<?php
wp_print_inline_script_tag(
	sprintf(
		<<<'JS'
setTimeout( function() {
	try {
		var d = document.getElementById( 'user_login' );
		if ( d.value ) {
			d = document.getElementById( 'user_pass' );
		}
		d.focus();
		d.select();

		var h = document.getElementById( 'wp-hide-pw' );
		h.onclick = function() {
			var p = document.getElementById( 'user_pass' );
			if ( p.type === 'password' ) {
				p.type = 'text';
				h.ariaLabel = %s;
				h.children[0].className = 'dashicons dashicons-hidden';
			} else {
				p.type = 'password';
				h.ariaLabel = %s;
				h.children[0].className = 'dashicons dashicons-visibility';
			}
		}
	} catch( e ){}
}, 200 );
JS,
		wp_json_encode( __( 'Hide password', 'wporg' ) ),
		wp_json_encode( __( 'Show password', 'wporg' ) )
	)
);
?>


<?php get_footer(); ?>
