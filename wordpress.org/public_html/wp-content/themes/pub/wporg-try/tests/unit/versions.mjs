import assert from 'node:assert/strict';
import test from 'node:test';
import {
	DEFAULT_VERSIONS,
	getRequestedVersions,
	isOlderThan,
} from '../../src/try-wordpress/app/versions.ts';

test( 'use defaults for missing or unsupported parameters', () => {
	assert.deepEqual( getRequestedVersions( '' ), DEFAULT_VERSIONS );
	assert.deepEqual(
		getRequestedVersions( '?wp=invalid&php=1.0' ),
		DEFAULT_VERSIONS
	);
} );

test( 'WordPress and PHP versions can be selected independently', () => {
	assert.deepEqual( getRequestedVersions( '?wp=7.1&php=8.4' ), {
		wp: '7.1',
		php: '8.4',
	} );
	assert.equal( getRequestedVersions( '?wp=BETA' ).wp, 'beta' );
} );

test( 'Ipsum is bundled starting with WordPress 7.2', () => {
	for ( const wp of [ '6.9', '7.1' ] ) {
		assert.equal( isOlderThan( wp, '7.2' ), true );
	}
	for ( const wp of [ '7.2', '7.10', 'latest', 'nightly' ] ) {
		assert.equal( isOlderThan( wp, '7.2' ), false );
	}
} );
