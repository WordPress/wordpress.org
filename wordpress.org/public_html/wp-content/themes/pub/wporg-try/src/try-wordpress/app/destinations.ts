import { __ } from '@wordpress/i18n';
import type { IconName } from './icons';

/**
 * `icon` is the `@wordpress/icons` glyph; `dashicon` is the Dashicon wp-admin's admin
 * bar and menu use for the same screen (see USE_DASHICONS in ControlIcon.tsx).
 */
export type Destination = {
	label: string;
	path: string;
	icon: IconName;
	dashicon: string;
	primary?: boolean;
};

/** WordPress screens the controls offer as one-step destinations. */
export const destinations: Destination[] = [
	{
		label: __( 'Homepage', 'wporg' ),
		path: '/',
		icon: 'home',
		dashicon: 'admin-home',
		primary: true,
	},
	{
		label: __( 'Dashboard', 'wporg' ),
		path: '/wp-admin/',
		icon: 'dashboard',
		dashicon: 'dashboard',
		primary: true,
	},
	{
		label: __( 'Edit Site', 'wporg' ),
		path: '/wp-admin/site-editor.php',
		icon: 'layout',
		dashicon: 'admin-appearance',
		primary: true,
	},
	{
		label: __( 'Plugins', 'wporg' ),
		path: '/wp-admin/plugins.php',
		icon: 'plugins',
		dashicon: 'admin-plugins',
	},
	{
		label: __( 'Themes', 'wporg' ),
		path: '/wp-admin/themes.php',
		icon: 'brush',
		dashicon: 'admin-appearance',
	},
];

/**
 * The destination with the longest matching path prefix ("/" matches the whole front end).
 */
export function getActivePath( currentUrl: string ): string | undefined {
	const pathname = currentUrl.split( /[?#]/ )[ 0 ];
	if ( ! pathname ) {
		return undefined;
	}
	return destinations
		.map( ( d ) => d.path )
		.filter( ( p ) =>
			p === '/'
				? // Not "/wp-admin-guide/", a page a site could have.
					! /^\/wp-admin(\/|$)/.test( pathname )
				: pathname.startsWith( p )
		)
		.sort( ( a, b ) => b.length - a.length )[ 0 ];
}

/** What the controls need from the Try page. */
export type TryControls = {
	ready: boolean;
	activePath?: string;
	goTo: ( path: string ) => void;
	reset: () => void;
	/** Opens the list of sites to switch to. */
	switchSite: () => void;
	showWelcome: () => void;
};
