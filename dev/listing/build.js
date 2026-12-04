#!/usr/bin/env node
/**
 * Draw the WordPress.org listing's pictures from the pages beside this file.
 *
 *     node dev/listing/build.js [banner] [icon] [cards] [screens]
 *
 * With no argument: banner, icon and cards. It writes to .wordpress-org/:
 *
 *     banner     banner-1544x500.png and banner-772x250.png, from banner.html
 *     icon       icon-256x256.gif and icon-128x128.gif, frames of icon.html
 *     cards      screenshot-1.gif to screenshot-5: cards.html, recorded as it
 *                plays or taken once
 *     screens    screens/setup.png and screens/activity.png, from the
 *                development store at http://localhost:8090 (admin / admin)
 *                after `stage.php seed`; cards 3 and 4 frame them
 *
 * It needs Playwright with its Chromium (PLAYWRIGHT=<path to the module> when it
 * is not installed here), ImageMagick's `magick`, and the two typefaces beside
 * the pages: hanken.woff2 and newsreader.woff2.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const http = require( 'http' );
const { execFileSync } = require( 'child_process' );
const { chromium } = require( process.env.PLAYWRIGHT || 'playwright' );

const here = __dirname;
const out = path.join( here, '..', '..', '.wordpress-org' );
const tmp = fs.mkdtempSync( path.join( require( 'os' ).tmpdir(), 'send4wc-listing-' ) );
const want = process.argv.slice( 2 );
const wanted = ( name ) => ( want.length ? want.includes( name ) : name !== 'screens' );
const STORE = process.env.STORE || 'http://localhost:8090';

const TYPES = { '.html': 'text/html', '.png': 'image/png', '.svg': 'image/svg+xml', '.woff2': 'font/woff2' };
const server = http.createServer( ( request, response ) => {
	const file = path.join( here, decodeURIComponent( request.url.split( '?' )[ 0 ] ) );

	if ( ! file.startsWith( here ) || ! fs.existsSync( file ) ) {
		response.writeHead( 404 ).end();
		return;
	}

	response.writeHead( 200, { 'Content-Type': TYPES[ path.extname( file ) ] || 'application/octet-stream' } );
	fs.createReadStream( file ).pipe( response );
} );

/**
 * Join frames into a GIF. A frame that repeats the one before is one frame held.
 *
 * A GIF frame holds 256 colours, and a frame left to choose its own can lose
 * white to the mint around it: the colours it merges are the ones nearest each
 * other, and what a frame paints stays until something is drawn over it. Given
 * the card at rest, every frame is drawn in the 255 colours that card uses
 * most, its flat colours exactly and the commonest shades at the edges of its
 * letters, which leaves one for "as the frame before".
 *
 * Such a GIF is also optimised in two steps. `-layers Optimize` is the same
 * two in one, and it writes each frame in about a third of its colours.
 *
 * @param {{file: string, ms: number}[]} frames  The frames and how long each is shown.
 * @param {string}                       target  The GIF to write.
 * @param {string[]}                     [scale] Arguments that resize each frame.
 * @param {string[]}                     [rest]  Frames of the card at rest, whose colours every frame is drawn in.
 */
const gif = ( frames, target, scale = [], rest = [] ) => {
	const held = [];
	const colours = [];
	const layers = rest.length ? [ '-layers', 'OptimizeFrame', '-layers', 'OptimizeTransparency' ] : [ '-layers', 'Optimize' ];

	if ( rest.length ) {
		const counted = execFileSync( 'magick', [ ...rest, '+append', '-format', '%c', 'histogram:info:' ], { maxBuffer: 64 * 1024 * 1024 } ).toString();
		const most = [ ...counted.matchAll( /^\s*(\d+):\s*\(\s*(\d+),\s*(\d+),\s*(\d+)/gm ) ]
			.map( ( found ) => found.slice( 1 ).map( Number ) )
			.sort( ( a, b ) => b[ 0 ] - a[ 0 ] )
			.slice( 0, 255 );
		const palette = path.join( tmp, `${ path.basename( target ) }-palette.ppm` );

		// A picture one pixel high, a pixel for each colour.
		fs.writeFileSync( palette, `P3\n${ most.length } 1\n255\n${ most.map( ( colour ) => colour.slice( 1 ).join( ' ' ) ).join( '\n' ) }\n` );
		colours.push( '-dither', 'None', '-remap', palette );
	}

	for ( const frame of frames ) {
		const last = held[ held.length - 1 ];

		if ( last && fs.readFileSync( last.file ).equals( fs.readFileSync( frame.file ) ) ) {
			last.ms += frame.ms;
		} else {
			held.push( { ...frame } );
		}
	}

	const args = [];

	for ( const frame of held ) {
		args.push( '-delay', String( Math.max( 2, Math.round( frame.ms / 10 ) ) ), frame.file );
	}

	execFileSync( 'magick', [ ...args, ...scale, ...colours, '-loop', '0', ...layers, target ] );
	console.log( path.basename( target ), held.length, 'frames' );
};

( async () => {
	await new Promise( ( done ) => server.listen( 0, '127.0.0.1', done ) );
	const base = `http://127.0.0.1:${ server.address().port }`;
	const browser = await chromium.launch();
	const open = async ( address, width, height, scale = 1 ) => {
		const page = await browser.newPage( { viewport: { width, height }, deviceScaleFactor: scale } );

		await page.goto( address );
		await page.waitForLoadState( 'networkidle' );
		await page.evaluate( () => document.fonts.ready );

		return page;
	};

	fs.mkdirSync( out, { recursive: true } );

	if ( wanted( 'screens' ) ) {
		const page = await browser.newPage( { viewport: { width: 920, height: 710 }, deviceScaleFactor: 2 } );

		await page.goto( `${ STORE }/wp-login.php` );
		await page.fill( '#user_login', 'admin' );
		await page.fill( '#user_pass', 'admin' );
		await page.click( '#wp-submit' );
		await page.waitForLoadState( 'networkidle' );
		await page.goto( `${ STORE }/wp-admin/admin.php?page=send4wc` );
		await page.waitForLoadState( 'networkidle' );
		fs.mkdirSync( path.join( here, 'screens' ), { recursive: true } );
		await page.screenshot( { path: path.join( here, 'screens', 'setup.png' ) } );
		await page.evaluate( () => [ ...document.querySelectorAll( '.send4wc-card' ) ].find( ( el ) => /Order events/.test( el.textContent ) && ! el.querySelector( '.send4wc-step' ) ).scrollIntoView( { block: 'start' } ) );
		// Clear of the admin bar, which stays at the top of the screen.
		await page.evaluate( () => window.scrollBy( 0, -48 ) );
		await page.screenshot( { path: path.join( here, 'screens', 'activity.png' ) } );
		await page.close();
		console.log( 'screens/setup.png screens/activity.png' );
	}

	if ( wanted( 'banner' ) ) {
		const page = await open( `${ base }/banner.html`, 1544, 500 );

		await page.screenshot( { path: path.join( out, 'banner-1544x500.png' ) } );
		await page.close();
		execFileSync( 'magick', [ path.join( out, 'banner-1544x500.png' ), '-resize', '772x250', path.join( out, 'banner-772x250.png' ) ] );
		console.log( 'banner-1544x500.png banner-772x250.png' );
	}

	if ( wanted( 'icon' ) ) {
		const page = await open( `${ base }/icon.html?p=0`, 512, 512 );
		const count = 128;
		const loop = 6400;
		const frames = [];

		for ( let i = 0; i < count; i++ ) {
			await page.evaluate( ( p ) => window.frame( p ), i / count );
			const file = path.join( tmp, `icon-${ String( i ).padStart( 3, '0' ) }.png` );

			await page.screenshot( { path: file, omitBackground: true } );
			frames.push( { file, ms: loop / count } );
		}

		await page.close();
		gif( frames, path.join( out, 'icon-256x256.gif' ), [ '-resize', '256x256' ] );
		gif( frames, path.join( out, 'icon-128x128.gif' ), [ '-resize', '128x128' ] );
	}

	if ( wanted( 'cards' ) ) {
		const plays = { 1: true, 2: true, 5: true };

		for ( const card of [ 1, 2, 3, 4, 5 ] ) {
			const page = await open( `${ base }/cards.html?card=${ card }`, 1600, 900 );

			if ( ! plays[ card ] ) {
				await page.screenshot( { path: path.join( out, `screenshot-${ card }.png` ) } );
				await page.close();
				console.log( `screenshot-${ card }.png` );
				continue;
			}

			// A frame as often as a screenshot can be taken, each shown until the next was taken.
			const frames = [];
			let done = false;
			const playing = page.evaluate( () => window.play() ).then( () => {
				done = true;
			} );
			let before = Date.now();

			for ( let i = 0; ! done; i++ ) {
				const file = path.join( tmp, `card-${ card }-${ String( i ).padStart( 4, '0' ) }.png` );

				await page.screenshot( { path: file } );

				const now = Date.now();

				frames.push( { file, ms: now - before } );
				before = now;
			}

			await playing;
			await page.waitForTimeout( 800 );

			const last = path.join( tmp, `card-${ card }-end.png` );

			await page.screenshot( { path: last } );
			// The finished card stays for a while before the loop starts again.
			frames.push( { file: last, ms: 3200 } );
			await page.close();
			// At rest twice: before anything has happened, and when all of it has.
			gif( frames, path.join( out, `screenshot-${ card }.gif` ), [], [ frames[ 0 ].file, last ] );
		}
	}

	await browser.close();
	server.close();
	fs.rmSync( tmp, { recursive: true, force: true } );
} )().catch( ( error ) => {
	console.error( error );
	process.exit( 1 );
} );
