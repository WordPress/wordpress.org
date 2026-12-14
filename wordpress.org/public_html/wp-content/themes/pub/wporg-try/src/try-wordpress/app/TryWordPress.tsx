import { useCallback, useEffect, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import type { PlaygroundClient } from '@wp-playground/client';
import {
	DEFAULT_BLUEPRINT_ID,
	DEFAULT_VERSIONS,
	getBlueprint,
	getRequestedBlueprintId,
	getRequestedVersions,
	isPlainWordPress,
	tryBlueprints,
} from './blueprint';
import { getBrowserSupport } from './browser-support';
import { asset } from './config';
import { FloatingDock } from './controls/FloatingDock';
import { MOVE_HINT_ID } from './controls/useDockPosition';
import { getActivePath, type TryControls } from './destinations';
import { PlaygroundFrame, type BootStatus } from './PlaygroundFrame';
import { SitesModal } from './SitesModal';
import { ResetModal } from './ResetModal';
import { UnsupportedNotice } from './UnsupportedNotice';
import { WelcomeModal } from './WelcomeModal';

/** How long the welcome waits to learn the version it names. */
const VERSION_READ_MS = 5000;

/**
 * The running WordPress's version ("7.1.2"), read from wp-includes/version.php.
 */
async function getWordPressVersion(
	client: PlaygroundClient
): Promise< string | null > {
	const source = await client.readFileAsText(
		'/wordpress/wp-includes/version.php'
	);
	return source.match( /\$wp_version\s*=\s*'([^']+)'/ )?.[ 1 ] ?? null;
}

/** Full-screen "Try WordPress" experience: a live Playground with floating controls on top. */
export function TryWordPress() {
	// Which blueprint is running, and a counter that remounts Playground for a fresh boot.
	const [ run, setRun ] = useState( () => ( {
		// The site asked for with ?site=.
		blueprintId: getRequestedBlueprintId( window.location.search ),
		session: 0,
	} ) );
	// Whether this browser can run Playground.
	const [ support ] = useState( getBrowserSupport );
	const [ client, setClient ] = useState< PlaygroundClient | null >( null );
	const [ status, setStatus ] = useState< BootStatus >( {
		progress: 0,
		caption: __( 'Starting WordPress', 'wporg' ),
	} );
	const [ path, setPath ] = useState( '' );
	// Why the boot failed, and the WordPress version asked for with ?wp= (null for the default).
	const [ error, setError ] = useState< {
		message: string;
		wp: string | null;
	} | null >( null );
	const [ welcome, setWelcome ] = useState< 'pending' | 'open' | 'seen' >(
		'pending'
	);
	const [ confirmingReset, setConfirmingReset ] = useState( false );
	const [ choosingSite, setChoosingSite ] = useState( false );
	const [ wpVersion, setWpVersion ] = useState< string | null >( null );
	/** Counts the sites started, so one that was replaced can't report in late. */
	const session = useRef( 0 );

	// Fetch and decode the site switcher's pictures up front, so they're there the moment it opens.
	useEffect( () => {
		const pictures = tryBlueprints.map( ( site ) => {
			const picture = new Image();
			picture.src = asset( site.preview );
			picture.decode().catch( () => {} );
			return picture;
		} );
		// Holding on to them keeps them decoded until the page goes away.
		return () => void pictures.splice( 0 );
	}, [] );

	/** Boots a fresh site from `blueprintId`, or from the current blueprint when omitted. */
	const boot = useCallback( ( blueprintId?: string ) => {
		session.current += 1;
		setClient( null );
		setPath( '' );
		setError( null );
		setStatus( {
			progress: 0,
			caption: __( 'Starting a fresh site', 'wporg' ),
		} );
		setRun( ( r ) => ( {
			blueprintId: blueprintId ?? r.blueprintId,
			session: r.session + 1,
		} ) );
	}, [] );
	const reset = useCallback( () => boot(), [ boot ] );
	/** Drops ?wp= from the URL and boots the latest release instead. */
	const bootLatest = useCallback( () => {
		const url = new URL( window.location.href );
		url.searchParams.delete( 'wp' );
		window.history.replaceState( null, '', url );
		boot();
	}, [ boot ] );

	const onReady = useCallback( ( c: PlaygroundClient ) => {
		// Read the version the welcome shows (a quick file read) before marking the site
		// ready, so the dock can't open another dialog before the welcome appears.
		// The welcome does without the version if reading it fails or takes too long.
		const started = session.current;
		Promise.race( [
			getWordPressVersion( c ),
			new Promise< null >( ( resolve ) =>
				setTimeout( () => resolve( null ), VERSION_READ_MS )
			),
		] )
			.catch( () => null )
			.then( ( version ) => {
				// "Try again" started another site while this one was still answering.
				if ( session.current !== started ) {
					return;
				}
				setWpVersion( version );
				// The client is a callable Comlink proxy; wrap it so React doesn't treat it as an updater.
				setClient( () => c );
				// A boot that was given up on and then finished after all.
				setError( null );
				setWelcome( ( w ) => ( w === 'pending' ? 'open' : w ) );
			} );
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

	const closeWelcome = useCallback( () => setWelcome( 'seen' ), [] );
	const pickSiteFromWelcome = useCallback( () => {
		setWelcome( 'seen' );
		setChoosingSite( true );
	}, [] );
	const cancelReset = useCallback( () => setConfirmingReset( false ), [] );
	const confirmReset = useCallback( () => {
		setConfirmingReset( false );
		reset();
	}, [ reset ] );
	const cancelSwitch = useCallback( () => setChoosingSite( false ), [] );
	/** Boots another site, and keeps it in the URL (as ?site=) so a reload or a shared link lands in it. */
	const switchSite = useCallback(
		( blueprintId: string ) => {
			setChoosingSite( false );
			const url = new URL( window.location.href );
			if ( blueprintId === DEFAULT_BLUEPRINT_ID ) {
				url.searchParams.delete( 'site' );
			} else {
				url.searchParams.set( 'site', blueprintId );
			}
			window.history.replaceState( null, '', url );
			boot( blueprintId );
		},
		[ boot ]
	);
	const goTo = useCallback(
		( p: string ) => void client?.goTo( p ),
		[ client ]
	);

	const controls: TryControls = {
		ready: !! client,
		activePath: getActivePath( path ),
		goTo,
		// The dock asks first; "Try again" after a failed boot resets straight away.
		reset: () => setConfirmingReset( true ),
		switchSite: () => setChoosingSite( true ),
		showWelcome: () => setWelcome( 'open' ),
	};

	// An in-app browser would sit on the loader forever; say so, and offer a way out.
	if ( support !== 'ok' ) {
		return <UnsupportedNotice support={ support } />;
	}

	let announcement = '';
	if ( ! error ) {
		announcement = client
			? __( 'Your WordPress playground is ready.', 'wporg' )
			: __( 'Setting up your WordPress playground.', 'wporg' );
	}

	return (
		<div className="try">
			<h1 className="screen-reader-text">
				{ __( 'Try WordPress', 'wporg' ) }
			</h1>
			{ /* One element whichever dock is showing, for a dialog to put out of reach (see TryModal.tsx). */ }
			<div className="try-controls">
				<FloatingDock { ...controls } />
			</div>
			<p id={ MOVE_HINT_ID } hidden>
				{ __(
					'Hold Shift and press an arrow key to move these controls.',
					'wporg'
				) }
			</p>

			{ /* Tells screen readers when a fresh site starts loading and when it's ready; the loader is for the eyes. */ }
			<p className="screen-reader-text" role="status">
				{ announcement }
			</p>

			<main className="try-stage">
				<PlaygroundFrame
					key={ `${ run.blueprintId }:${ run.session }` }
					blueprintId={ run.blueprintId }
					covered={ ! client }
					onProgress={ setStatus }
					onReady={ onReady }
					onNavigate={ setPath }
					onError={ onError }
				/>
				{ ! client && (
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
											onClick={ reset }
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

			<WelcomeModal
				open={ welcome === 'open' && !! client }
				onClose={ closeWelcome }
				version={ wpVersion }
				// A release too old for the theme has no demo to name.
				running={
					client &&
					! isPlainWordPress(
						run.blueprintId,
						getRequestedVersions( window.location.search )
					)
						? getBlueprint( run.blueprintId ).running
						: null
				}
				onPickSite={ pickSiteFromWelcome }
			/>
			<SitesModal
				open={ choosingSite }
				currentId={ run.blueprintId }
				onCancel={ cancelSwitch }
				onSwitch={ switchSite }
			/>
			<ResetModal
				open={ confirmingReset }
				onCancel={ cancelReset }
				onConfirm={ confirmReset }
			/>
		</div>
	);
}
