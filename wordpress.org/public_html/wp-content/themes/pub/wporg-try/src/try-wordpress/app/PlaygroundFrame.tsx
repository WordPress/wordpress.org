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
}: Props ) {
	const containerRef = useRef< HTMLDivElement >( null );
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
			const [ { startPlaygroundWeb }, { ProgressTracker } ] =
				await Promise.all( [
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
