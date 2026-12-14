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
	// Old version links should still open the current Ipsum demo.
	url.searchParams.set( 'wp', '7.1' );
	const exportPattern = '**/assets/demo/ipsum/content.xml*';
	await page.route( exportPattern, ( route ) => route.abort() );
	await page.goto( url.href );
	const alert = page.getByRole( 'alert' );
	await alert.waitFor( { timeout: 60000 } );
	assert.equal( await alert.innerText(), 'WordPress couldn’t start.' );
	assert.ok( ( await alert.boundingBox() ).y >= 0 );

	const retry = page.getByRole( 'button', { name: 'Try again' } );
	assert.equal( await page.getByRole( 'button' ).count(), 1 );
	await retry.scrollIntoViewIfNeeded();
	const { y, height } = await retry.boundingBox();
	assert.ok( y >= 0 && y + height <= 180 );

	await page.unroute( exportPattern );
	await retry.click();
	const site = page.frameLocator( 'iframe' ).frameLocator( '#wp' );
	await site
		.getByRole( 'menuitem', { name: 'Ipsum', exact: true } )
		.waitFor( { timeout: 60000 } );
	assert.equal( await alert.count(), 0 );
} );
