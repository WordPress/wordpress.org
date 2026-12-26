import adminBar from './playground/admin-bar.php';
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
		data: adminBar.replace( '__TRY_STRINGS__', () => strings ),
	};
}
