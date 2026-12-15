import { useState } from 'react';
import { __ } from '@wordpress/i18n';
import { emphasize } from './emphasize';
import { WordPressIcon } from './WordPressIcon';

export function UnsupportedNotice() {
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
	return (
		<div className="try">
			<div className="try-stage">
				<main className="try-notice">
					<div className="try-notice__card">
						<span className="try-notice__logo">
							<WordPressIcon />
						</span>
						<h1 className="try-heading">
							{ emphasize(
								__(
									'Open this in another <em>browser</em>',
									'wporg'
								)
							) }
						</h1>
						<p className="try-body">
							{ __(
								'This browser can’t run WordPress Playground. Copy the link and open it in another browser or a regular window.',
								'wporg'
							) }
						</p>
						<button
							type="button"
							className="try-btn"
							onClick={ copy }
						>
							<span aria-live="polite">
								{ copied
									? __( 'Copied', 'wporg' )
									: __( 'Copy link', 'wporg' ) }
							</span>
						</button>
						<div role="status">
							{ manual && (
								<>
									<p className="try-body">
										{ __(
											'The link couldn’t be copied. Select it here instead:',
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
