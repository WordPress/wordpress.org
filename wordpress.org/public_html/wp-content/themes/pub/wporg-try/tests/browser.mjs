import assert from 'node:assert/strict';
import test from 'node:test';
import { chromium } from 'playwright';

const home = process.env.TRY_URL || 'http://localhost:8888/';

test( 'recover from a failed Ipsum download on a short screen', async ( t ) => {
	const browser = await chromium.launch( {
		channel: process.env.CHROME_CHANNEL,
		args: [ '--host-resolver-rules=MAP localhost 127.0.0.1' ],
	} );
	t.after( () => browser.close() );
	const page = await browser.newPage( {
		viewport: { width: 320, height: 180 },
	} );
	const url = new URL( home );
	url.searchParams.set( 'wp', '7.2' );
	const exportPattern = '**/assets/demo/ipsum/content.xml*';
	await page.route( exportPattern, ( route ) => route.abort() );
	await page.goto( url.href );
	const alert = page.getByRole( 'alert' );
	await alert.waitFor( { timeout: 60000 } );
	assert.equal( await alert.innerText(), 'WordPress couldn’t start.' );
	assert.ok( ( await alert.boundingBox() ).y >= 0 );

	for ( const name of [ 'Use the latest version', 'Try again' ] ) {
		const button = page.getByRole( 'button', { name } );
		await button.scrollIntoViewIfNeeded();
		const { y, height } = await button.boundingBox();
		assert.ok( y >= 0 && y + height <= 180, name );
	}

	await page.unroute( exportPattern );
	await page.getByRole( 'button', { name: 'Try again' } ).click();
	const site = page.frameLocator( 'iframe' ).frameLocator( '#wp' );
	await site
		.getByRole( 'menuitem', { name: 'Ipsum', exact: true } )
		.waitFor( { timeout: 60000 } );
	assert.equal( new URL( page.url() ).searchParams.get( 'wp' ), '7.2' );
	assert.equal( await alert.count(), 0 );
} );
