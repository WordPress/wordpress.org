import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { emphasize } from './emphasize';
import { Icon } from './icons';
import type { BrowserSupport } from './browser-support';

/** What a notice says. The heading's `<em>` is set in its italic. */
type Notice = { heading: string; body: string };

const inApp: Notice = {
	heading: __( 'Open this in your <em>browser</em>', 'wporg' ),
	body: __(
		"This page runs a real WordPress site right on your device, and the browser inside this app can't do that. Open it in Safari or another browser and you'll have a site to explore in a few seconds.",
		'wporg'
	),
};

const notices: Record< Exclude< BrowserSupport, 'ok' >, Notice > = {
	'in-app': inApp,
	'x-app': inApp,
	unsupported: {
		heading: __( "This browser can't run <em>WordPress</em>", 'wporg' ),
		body: __(
			"This page runs a real WordPress site right on your device, which needs a feature this browser doesn't have or has turned off. Try another browser, or a regular window if this one is private.",
			'wporg'
		),
	},
};

/**
 * Shown instead of the demo where it can't run (see browser-support.ts), with a way
 * to take the page somewhere it can: Safari, the share sheet, or a copied link.
 */
export function UnsupportedNotice( {
	support,
}: {
	support: Exclude< BrowserSupport, 'ok' >;
} ) {
	const notice = notices[ support ];
	const [ copied, setCopied ] = useState( false );
	/** The browser wouldn't copy the link, so the page shows it to copy by hand. */
	const [ manual, setManual ] = useState( false );

	const copy = () => {
		const written =
			navigator.clipboard?.writeText( window.location.href ) ??
			Promise.reject();
		written.then(
			() => {
				setCopied( true );
				setTimeout( () => setCopied( false ), 2000 );
			},
			() => setManual( true )
		);
	};
	// The share sheet offers "Open in Safari" where the app itself won't.
	const share = () =>
		void navigator
			.share?.( { url: window.location.href } )
			.catch( () => {} );

	return (
		<div className="try">
			<div className="try-stage">
				<main className="try-notice">
					<div className="try-notice__card">
						<span className="try-notice__logo">
							<Icon name="wordpress" size={ 40 } />
						</span>
						<h1 className="try-heading">
							{ emphasize( notice.heading ) }
						</h1>
						<p className="try-body">{ notice.body }</p>
						<div className="try-notice__actions">
							{ support === 'in-app' && (
								// iOS hands this scheme to Safari. Tested by Playground in LinkedIn's browser.
								<a
									className="try-btn"
									href={ window.location.href.replace(
										/^https?:\/\//,
										'x-safari-https://'
									) }
								>
									{ __( 'Open in Safari', 'wporg' ) }
								</a>
							) }
							{ support === 'x-app' && 'share' in navigator && (
								<button
									type="button"
									className="try-btn"
									onClick={ share }
								>
									{ __( 'Share link', 'wporg' ) }
								</button>
							) }
							<button
								type="button"
								className={ `try-btn${ support === 'unsupported' ? '' : ' try-btn--text' }` }
								onClick={ copy }
							>
								<span aria-live="polite">
									{ copied
										? __( 'Copied', 'wporg' )
										: __( 'Copy link', 'wporg' ) }
								</span>
							</button>
						</div>
						<div role="status">
							{ manual && (
								<>
									<p className="try-body">
										{ __(
											"The link couldn't be copied. Select it here instead:",
											'wporg'
										) }
									</p>
									<p className="try-notice__url">
										{ window.location.href }
									</p>
								</>
							) }
						</div>
					</div>
				</main>
			</div>
		</div>
	);
}
