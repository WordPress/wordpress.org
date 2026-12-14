import { useCallback, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { DEFAULT_VERSIONS, getRequestedVersions } from './blueprint';
import { getBrowserSupport } from './browser-support';
import { PlaygroundFrame, type BootStatus } from './PlaygroundFrame';
import { UnsupportedNotice } from './UnsupportedNotice';

export function TryWordPress() {
	const [ session, setSession ] = useState( 0 );
	// Whether this browser can run Playground.
	const [ support ] = useState( getBrowserSupport );
	const [ ready, setReady ] = useState( false );
	const [ status, setStatus ] = useState< BootStatus >( {
		progress: 0,
		caption: __( 'Starting WordPress', 'wporg' ),
	} );
	// Why the boot failed, and the WordPress version asked for with ?wp= (null for the default).
	const [ error, setError ] = useState< {
		message: string;
		wp: string | null;
	} | null >( null );
	const boot = useCallback( () => {
		setReady( false );
		setError( null );
		setStatus( {
			progress: 0,
			caption: __( 'Starting a fresh site', 'wporg' ),
		} );
		setSession( ( current ) => current + 1 );
	}, [] );
	/** Drops ?wp= from the URL and boots the latest release instead. */
	const bootLatest = useCallback( () => {
		const url = new URL( window.location.href );
		url.searchParams.delete( 'wp' );
		window.history.replaceState( null, '', url );
		boot();
	}, [ boot ] );

	const onReady = useCallback( () => {
		setReady( true );
		// A boot that was given up on and then finished after all.
		setError( null );
	}, [] );

	const onError = useCallback( ( e: unknown ) => {
		// eslint-disable-next-line no-console -- The page shows a short message; this is the detail.
		console.error( e );
		// ?wp= accepts any release number, so a version that doesn't exist fails here.
		const { wp } = getRequestedVersions( window.location.search );
		setError(
			wp === DEFAULT_VERSIONS.wp
				? {
						message: __(
							"WordPress couldn't start in this browser.",
							'wporg'
						),
						wp: null,
					}
				: {
						message: sprintf(
							/* translators: %s: WordPress version number, like 6.8. */
							__(
								"WordPress %s couldn't start. It may not be a version that can run here.",
								'wporg'
							),
							wp
						),
						wp,
					}
		);
	}, [] );

	// An in-app browser would sit on the loader forever; say so, and offer a way out.
	if ( support !== 'ok' ) {
		return <UnsupportedNotice support={ support } />;
	}

	let announcement = '';
	if ( ! error ) {
		announcement = ready
			? __( 'Your WordPress playground is ready.', 'wporg' )
			: __( 'Setting up your WordPress playground.', 'wporg' );
	}

	return (
		<div className="try">
			<h1 className="screen-reader-text">
				{ __( 'Try WordPress', 'wporg' ) }
			</h1>

			{ /* Tells screen readers when a fresh site starts loading and when it's ready; the loader is for the eyes. */ }
			<p className="screen-reader-text" role="status">
				{ announcement }
			</p>

			<main className="try-stage">
				<PlaygroundFrame
					key={ session }
					covered={ ! ready }
					onProgress={ setStatus }
					onReady={ onReady }
					onError={ onError }
				/>
				{ ! ready && (
					<div className="try-loader">
						{ error ? (
							<>
								<p className="try-loader__title" role="alert">
									{ error.message }
								</p>
								<div className="wp-block-buttons">
									{ error.wp && (
										<div className="wp-block-button">
											<button
												type="button"
												className="wp-block-button__link wp-element-button"
												onClick={ bootLatest }
											>
												{ __(
													'Use the latest version',
													'wporg'
												) }
											</button>
										</div>
									) }
									<div
										className={ `wp-block-button${ error.wp ? ' is-style-outline' : '' }` }
									>
										<button
											type="button"
											className="wp-block-button__link wp-element-button"
											onClick={ boot }
										>
											{ __( 'Try again', 'wporg' ) }
										</button>
									</div>
								</div>
							</>
						) : (
							<>
								<p
									id="try-loader-title"
									className="try-loader__title"
								>
									{ __(
										'Setting up your WordPress playground',
										'wporg'
									) }
								</p>
								<div
									className="try-loader__bar"
									role="progressbar"
									aria-labelledby="try-loader-title"
									aria-valuetext={ status.caption }
									aria-valuemin={ 0 }
									aria-valuemax={ 100 }
									aria-valuenow={ Math.round(
										status.progress
									) }
								>
									<span
										style={ {
											width: `${ Math.max( status.progress, 3 ) }%`,
										} }
									/>
								</div>
								<p className="try-loader__caption">
									{ status.caption }
								</p>
							</>
						) }
					</div>
				) }
			</main>
		</div>
	);
}
