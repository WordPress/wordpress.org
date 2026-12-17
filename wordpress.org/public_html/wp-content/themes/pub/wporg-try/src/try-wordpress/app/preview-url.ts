// Playground serves scoped sites from its sandbox or, on older versions, its main host.
const PLAYGROUND_SITE_HOSTS = [
	'wpsandbox.wordpress.net',
	'playground.wordpress.net',
];

/**
 * Only URLs inside a Playground site may be shown on the preview page, and only in
 * a tab one of the demo's sites opened (see `openedByDemo` in TryPreview.tsx).
 * Playground's hosts serve nothing at these addresses themselves: a page comes from
 * a site running in the visitor's own browser.
 */
export function getPreviewSrc( search: string ): string | null {
	const url = new URLSearchParams( search ).get( 'url' );
	if ( ! url ) {
		return null;
	}
	try {
		const parsed = new URL( url );
		if (
			parsed.protocol !== 'https:' ||
			parsed.port ||
			parsed.username ||
			parsed.password
		) {
			return null;
		}
		if (
			! PLAYGROUND_SITE_HOSTS.includes( parsed.hostname ) ||
			! /^\/scope:[^/]+/.test( parsed.pathname )
		) {
			return null;
		}
		return parsed.href;
	} catch {
		return null;
	}
}
