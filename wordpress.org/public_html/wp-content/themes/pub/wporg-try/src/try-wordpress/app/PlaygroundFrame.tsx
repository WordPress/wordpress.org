import { useEffect, useRef } from 'react';
import { __ } from '@wordpress/i18n';
import type {
	PlaygroundClient,
	StartPlaygroundWebOptions,
} from '@wp-playground/client';
import {
	PLAYGROUND_REMOTE_URL,
	getRequestedVersions,
	getTryBlueprint,
} from './blueprint';
import { getTryConfig } from './config';

export type BootStatus = { progress: number; caption: string };

/**
 * How long the boot may go without getting any further before the page says it
 * couldn't start. Playground never answers at all where its address is blocked.
 */
const STALL_MS = 60_000;

type Props = {
	/** Which of `tryBlueprints` to boot. */
	blueprintId: string;
	onProgress: ( status: BootStatus ) => void;
	onReady: ( client: PlaygroundClient ) => void;
	onNavigate: ( url: string ) => void;
	onError: ( error: unknown ) => void;
	/** Whether the loader is over the site. */
	covered: boolean;
};

/**
 * Boots WordPress Playground into an iframe it owns. Each mount creates a fresh
 * iframe (and a fresh WordPress), so remounting with a new `key` resets the site.
 */
export function PlaygroundFrame( {
	blueprintId,
	onProgress,
	onReady,
	onNavigate,
	onError,
	covered,
}: Props ) {
	const containerRef = useRef< HTMLDivElement >( null );
	// The loader hides the site while it starts; Tab mustn't reach into it either.
	useEffect( () => {
		containerRef.current!.inert = covered;
	}, [ covered ] );
	// Keep callbacks current without re-booting Playground when they change.
	const callbacks = useRef( { onProgress, onReady, onNavigate, onError } );
	useEffect( () => {
		callbacks.current = { onProgress, onReady, onNavigate, onError };
	} );

	useEffect( () => {
		const container = containerRef.current!;
		const iframe = document.createElement( 'iframe' );
		iframe.title = __( 'WordPress Playground', 'wporg' );
		iframe.className = 'try-frame__iframe';
		container.appendChild( iframe );
		let cancelled = false;

		// Restarted each time the boot gets further. A boot that finishes late still counts.
		let stall = 0;
		let furthest = -1;
		const watch = () => {
			window.clearTimeout( stall );
			stall = window.setTimeout( () => {
				if ( ! cancelled ) {
					callbacks.current.onError(
						new Error( 'Playground stopped responding.' )
					);
				}
			}, STALL_MS );
		};
		watch();

		( async () => {
			const [
				{ startPlaygroundWeb, setSiteLanguage },
				{ ProgressTracker },
			] = await Promise.all( [
				import( '@wp-playground/client' ),
				import( '@php-wasm/progress' ),
			] );
			const tracker = new ProgressTracker();
			tracker.addEventListener( 'progress', ( e: Event ) => {
				const { progress, caption } = ( e as CustomEvent< BootStatus > )
					.detail;
				if ( cancelled ) {
					return;
				}
				if ( progress > furthest ) {
					furthest = progress;
					watch();
				}
				callbacks.current.onProgress( { progress, caption } );
			} );

			const client = await startPlaygroundWeb( {
				iframe,
				remoteUrl: PLAYGROUND_REMOTE_URL,
				blueprint: getTryBlueprint(
					blueprintId,
					getTryConfig(),
					getRequestedVersions( window.location.search )
				),
				// Same class, but a separately bundled copy, so the nominal types differ.
				progressTracker:
					tracker as unknown as StartPlaygroundWebOptions[ 'progressTracker' ],
				disableProgressBar: true,
			} );
			if ( cancelled ) {
				return;
			}
			await client.onNavigation(
				( url ) => ! cancelled && callbacks.current.onNavigate( url )
			);

			// The site in the page's language. It stays in English when WordPress has no
			// translation for this release, or the download fails.
			const { locale } = getTryConfig();
			if ( locale !== 'en_US' ) {
				watch();
				callbacks.current.onProgress( {
					progress: 100,
					caption: __( 'Translating WordPress', 'wporg' ),
				} );
				try {
					await setSiteLanguage( client, { language: locale } );
					// The page it opened on was made before the language changed.
					await client.goTo( await client.getCurrentURL() );
				} catch ( error ) {
					// eslint-disable-next-line no-console
					console.warn( error );
					// The language is set before its translation is fetched, so set it back.
					// WordPress only takes an empty value for English.
					try {
						await setSiteLanguage( client, { language: 'en_US' } );
						await client.run( {
							code: `<?php require '${ await client.documentRoot }/wp-load.php'; update_option( 'WPLANG', '' );`,
						} );
					} catch {}
				}
				if ( cancelled ) {
					return;
				}
			}

			const url = await client.getCurrentURL();
			window.clearTimeout( stall );
			if ( cancelled ) {
				return;
			}
			callbacks.current.onNavigate( url );
			callbacks.current.onReady( client );
		} )().catch( ( error ) => {
			window.clearTimeout( stall );
			if ( ! cancelled ) {
				callbacks.current.onError( error );
			}
		} );

		return () => {
			cancelled = true;
			window.clearTimeout( stall );
			iframe.remove();
		};
	}, [ blueprintId ] );

	return <div ref={ containerRef } className="try-frame" />;
}
