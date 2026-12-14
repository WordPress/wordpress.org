import { useEffect, useState } from 'react';
import { __ } from '@wordpress/i18n';
import { getTryConfig } from './config';
import { emphasize } from './emphasize';
import { Icon } from './icons';
import { getPreviewSrc } from './preview-tabs';

/** How long an empty tab waits for WordPress to send its preview before giving up. */
const PREVIEW_WAIT_MS = 15_000;

/** What to say when there's no preview to show. The heading's `<em>` is set in its italic. */
const notices = {
	/** Someone came here directly, not from WordPress. */
	direct: {
		heading: __(
			"Howdy! There's nothing to preview <em>yet</em>",
			'wporg'
		),
		body: __(
			"This page shows previews from a WordPress site running in your browser. Start one and you'll have a real site to explore in a few seconds, with nothing to sign up for or install.",
			'wporg'
		),
		action: __( 'Try WordPress', 'wporg' ),
	},
	/** WordPress opened the tab but its preview never arrived. */
	lost: {
		heading: __( 'This preview got <em>lost</em>', 'wporg' ),
		body: __(
			'It never arrived from your site. Go back to the tab your site is running in and try the preview again, or start a fresh site here.',
			'wporg'
		),
		action: __( 'Start a fresh site', 'wporg' ),
	},
	/** The address isn't a page of a Playground site. */
	unavailable: {
		heading: __( "This preview isn't <em>available</em>", 'wporg' ),
		body: __(
			"Previews only work for a WordPress site running in your browser, and this link doesn't lead to one. You can start a site of your own in a few seconds.",
			'wporg'
		),
		action: __( 'Try WordPress', 'wporg' ),
	},
	/** The address is fine, but the tab wasn't opened by the visitor's site. */
	elsewhere: {
		heading: __( "This preview can't open <em>here</em>", 'wporg' ),
		body: __(
			'A preview only opens from the tab your WordPress site is running in. Go back to that tab and open it again, or start a fresh site here.',
			'wporg'
		),
		action: __( 'Start a fresh site', 'wporg' ),
	},
};

/**
 * Whether this tab was opened by a site running in the demo: by a frame inside a page
 * of this website. The preview fills this page with whatever its address names, so
 * a link made somewhere else mustn't be able to put a page of its choosing here, under
 * this site's name. (A browser lets a page read its opener's top page only when
 * that's on the same website, and stops it otherwise.)
 */
function openedByDemo(): boolean {
	try {
		const { opener } = window;
		return (
			!! opener &&
			// A frame, not a page: a page of this website isn't the demo's site.
			opener !== opener.top &&
			opener.top.location.origin === window.location.origin
		);
	} catch {
		return false;
	}
}

/**
 * A new tab for a page of the visitor's Playground site (see preview-tabs.ts). Opens
 * empty while the editor saves its preview, then WordPress points it at `?url=…`.
 * Without a preview to show, it sends the visitor to the demo instead.
 */
export function TryPreview() {
	const search = window.location.search;
	// A tab WordPress opened has an opener; one the visitor came to directly doesn't.
	const opened = window.opener !== null;
	const hasUrl = new URLSearchParams( search ).has( 'url' );
	const fromDemo = openedByDemo();
	const src = fromDemo ? getPreviewSrc( search ) : null;
	// WordPress opened the tab and hasn't pointed it at its preview yet.
	const waiting = ! hasUrl && opened;

	const [ gaveUp, setGaveUp ] = useState( false );
	useEffect( () => {
		if ( ! waiting ) {
			return;
		}
		const timer = setTimeout( () => setGaveUp( true ), PREVIEW_WAIT_MS );
		return () => clearTimeout( timer );
	}, [ waiting ] );

	let notice: ( typeof notices )[ keyof typeof notices ] | null = null;
	if ( ! src ) {
		if ( hasUrl ) {
			notice =
				fromDemo || ! getPreviewSrc( search )
					? notices.unavailable
					: notices.elsewhere;
		} else if ( ! opened ) {
			notice = notices.direct;
		} else if ( gaveUp ) {
			notice = notices.lost;
		}
	}

	let stage;
	if ( src ) {
		stage = (
			<iframe
				title={ __( 'WordPress preview', 'wporg' ) }
				className="try-frame__iframe"
				src={ src }
			/>
		);
	} else if ( notice ) {
		stage = (
			<main className="try-notice">
				<div className="try-notice__card">
					<span className="try-notice__logo">
						<Icon name="wordpress" size={ 40 } />
					</span>
					<h1 className="try-heading">
						{ emphasize( notice.heading ) }
					</h1>
					<p className="try-body">{ notice.body }</p>
					<a className="try-btn" href={ getTryConfig().homeUrl }>
						{ notice.action }
					</a>
				</div>
			</main>
		);
	} else {
		// Still waiting for WordPress to send the preview.
		stage = (
			<div className="try-loader" role="status" aria-live="polite">
				<p className="try-loader__title">
					{ __( 'Generating preview', 'wporg' ) }
				</p>
			</div>
		);
	}

	return (
		<div className="try">
			<div className="try-stage">{ stage }</div>
		</div>
	);
}
