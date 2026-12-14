import assert from 'node:assert/strict';
import test from 'node:test';
import { getPreviewSrc } from '../../src/try-wordpress/app/preview-url.ts';

test( 'preview links preserve the scoped path, query and fragment', () => {
	for ( const host of [
		'wpsandbox.wordpress.net',
		'playground.wordpress.net',
	] ) {
		const url = `https://${ host }/scope:0.42/?p=5&preview=true#content`;
		assert.equal(
			getPreviewSrc( '?url=' + encodeURIComponent( url ) ),
			url
		);
	}
} );

test( 'missing, malformed, unscoped and unrelated preview addresses are rejected', () => {
	for ( const url of [
		'',
		'invalid',
		'https://example.org/scope:0.42/',
		'https://wpsandbox.wordpress.net/',
		'https://wpsandbox.wordpress.net/scope:/',
		'http://wpsandbox.wordpress.net/scope:0.42/',
	] ) {
		assert.equal(
			getPreviewSrc( '?url=' + encodeURIComponent( url ) ),
			null
		);
	}
} );
