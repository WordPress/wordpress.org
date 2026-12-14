import { __ } from '@wordpress/i18n';
import type { StepDefinition } from '@wp-playground/client';
import { WP_GET_URL } from './lib/wordpress';

export function adminBarStep(): StepDefinition {
	const label = __( 'Get WordPress', 'wporg' );
	const hint = __( '(opens in a new tab)', 'wporg' );
	const strings = JSON.stringify( [ label, hint, WP_GET_URL ] )
		.replaceAll( '\\', '\\\\' )
		.replaceAll( "'", "\\'" );

	return {
		step: 'writeFile',
		path: '/wordpress/wp-content/mu-plugins/trywp-admin-bar.php',
		data: `<?php
// Place the download link immediately before the account menu.
add_action( 'admin_bar_menu', function ( $bar ) {
    list( $label, $hint, $url ) = json_decode( '${ strings }' );
    $bar->add_node( array(
        'id'     => 'try-get-wordpress',
        'parent' => 'top-secondary',
        'href'   => esc_url( $url ),
        'title'  => '<span class="try-label">' . esc_html( $label ) . '</span> <span aria-hidden="true">↗</span><span class="screen-reader-text"> ' . esc_html( $hint ) . '</span>',
        'meta'   => array( 'target' => '_blank', 'rel' => 'noopener noreferrer' ),
    ) );
}, 9990 );

add_action( 'admin_bar_init', function () {
    wp_add_inline_style( 'admin-bar', '
        #wpadminbar #wp-admin-bar-try-get-wordpress > a.ab-item {
            background: #3858e9;
            border-radius: 0;
            color: #fff;
            padding-inline: 12px;
            font-weight: 500;
        }
        #wpadminbar #wp-admin-bar-try-get-wordpress > a.ab-item:hover,
        #wpadminbar #wp-admin-bar-try-get-wordpress > a.ab-item:focus {
            background: #2145e6;
            color: #fff;
        }
        #wpadminbar #wp-admin-bar-try-get-wordpress > a.ab-item:focus-visible {
            outline: 2px solid #fff;
            outline-offset: -4px;
        }
        @media (max-width: 782px) {
            #wpadminbar #wp-admin-bar-try-get-wordpress { display: block; }
            #wpadminbar #wp-admin-bar-try-get-wordpress > a.ab-item {
                display: flex; align-items: center; justify-content: center;
                padding: 0; width: 44px; height: 46px; font-size: 22px;
            }
            #wpadminbar #wp-admin-bar-try-get-wordpress .try-label {
                position: absolute; clip-path: inset(50%); width: 1px; height: 1px; overflow: hidden;
            }
        }
    ' );
} );
`,
	};
}
