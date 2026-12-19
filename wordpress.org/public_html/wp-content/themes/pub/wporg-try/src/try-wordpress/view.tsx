/**
 * Starts Try WordPress in the block's element: the demo, or the page that shows its
 * previews (`data-view="preview"`). The element's other data attributes say where the
 * hosting page keeps things (see ./app/config.ts).
 */
import { createRoot } from '@wordpress/element';
import { setTryConfig } from './app/config';
import { TryPreview } from './app/TryPreview';
import { TryWordPress } from './app/TryWordPress';
import './app/try.css';

function start() {
	const element = document.querySelector< HTMLElement >(
		'.wp-block-wporg-try-wordpress'
	);
	if ( ! element ) {
		return;
	}
	const { view, assetsUrl, previewUrl, homeUrl, locale } = element.dataset;
	setTryConfig( { assetsUrl, previewUrl, homeUrl, locale } );
	createRoot( element ).render(
		view === 'preview' ? <TryPreview /> : <TryWordPress />
	);
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', start );
} else {
	start();
}
