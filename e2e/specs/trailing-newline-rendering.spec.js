const { test, expect } = require( '@playwright/test' );
const { execSync } = require( 'child_process' );
const path = require( 'path' );

/**
 * Issue #346: the plugin must not change how the post content is formatted.
 *
 * The plugin used to append a link data span inside the block content, before
 * wpautop ran. wpautop then saw the content's trailing newline as no longer
 * trailing and turned it into a visible <br />. The plugin now prints the link
 * data in the footer and adds nothing to the content.
 *
 * Only Classic Editor content can show this: do_blocks() unhooks wpautop for
 * anything containing block delimiters.
 */

const PLUGIN_DIR = 'wp-content/plugins/internet-archive-wayback-machine-link-fixer';
const REPO_ROOT = path.join( __dirname, '../..' );

const SPAN = '[data-iawmlf-links]';
const LINK = 'https://example.com/iawmlf-e2e-346';

function wpCli( command ) {
	return execSync(
		`npx wp-env run cli --env-cwd='${ PLUGIN_DIR }' -- ${ command }`,
		{ cwd: REPO_ROOT, encoding: 'utf8' }
	);
}

function seed() {
	const output = wpCli(
		'wp eval-file e2e/fixtures/seed-trailing-newline.php'
	);

	const parse = ( key ) => {
		const m = output.match( new RegExp( `^${ key }=(.+)$`, 'm' ) );
		if ( ! m ) {
			throw new Error(
				`Seeder did not print ${ key }. Output was:\n${ output }`
			);
		}
		return m[ 1 ].trim();
	};

	return {
		trailingNewline: {
			url: parse( 'TRAILING_NEWLINE_URL' ),
			marker: parse( 'TRAILING_NEWLINE_MARKER' ),
		},
		blankLines: {
			url: parse( 'BLANK_LINES_URL' ),
			marker: parse( 'BLANK_LINES_MARKER' ),
		},
		blockLevel: {
			url: parse( 'BLOCK_LEVEL_URL' ),
			marker: parse( 'BLOCK_LEVEL_MARKER' ),
		},
		authoredBreak: {
			url: parse( 'AUTHORED_BREAK_URL' ),
			marker: parse( 'AUTHORED_BREAK_MARKER' ),
		},
	};
}

/**
 * Asserts the plugin handed the post's link to the front-end script, and added nothing to the content.
 *
 * @param {import('@playwright/test').Page} page The page.
 *
 * @return {Promise<void>}
 */
async function expectLinkDataOutsideTheContent( page ) {
	const hrefs = await page.evaluate( () =>
		[
			...JSON.parse( window.iawmlfArchivedLinks.links ),
			...( window.iawmlfLoopLinks || [] ),
		].map( ( link ) => link.href )
	);

	// The post has link data, so the case under test is actually exercised.
	expect( hrefs ).toContain( LINK );

	await expect( page.locator( SPAN ) ).toHaveCount( 0 );
}

/**
 * The rendered HTML of the element that holds the post's final marker word.
 *
 * Locating by the marker rather than by a theme class keeps this independent of
 * whichever theme wp-env is running.
 *
 * @param {import('@playwright/test').Page} page     The page.
 * @param {string}                          marker   The marker word.
 * @param {string}                          selector The tag holding the marker.
 *
 * @return {Promise<string>} The element's inner HTML.
 */
async function markerElementHtml( page, marker, selector = 'p' ) {
	const element = page
		.locator( selector )
		.filter( { hasText: marker } )
		.last();

	await expect( element ).toBeVisible();

	return element.innerHTML();
}

test.describe( 'trailing newline rendering (#346)', () => {
	let seeded;

	test.beforeAll( () => {
		seeded = seed();
	} );

	test.afterAll( () => {
		wpCli( 'wp eval-file e2e/fixtures/clean-trailing-newline.php' );
	} );

	test( 'content ending in a newline does not gain a line break', async ( {
		page,
	} ) => {
		await page.goto( seeded.trailingNewline.url );

		await expectLinkDataOutsideTheContent( page );

		const html = await markerElementHtml(
			page,
			seeded.trailingNewline.marker
		);
		expect( html ).not.toContain( '<br>' );
	} );

	test( 'content ending in blank lines does not gain a line break', async ( {
		page,
	} ) => {
		await page.goto( seeded.blankLines.url );

		await expectLinkDataOutsideTheContent( page );

		const html = await markerElementHtml( page, seeded.blankLines.marker );
		expect( html ).not.toContain( '<br>' );
	} );

	test( 'content ending in a block level element does not gain a line break', async ( {
		page,
	} ) => {
		await page.goto( seeded.blockLevel.url );

		await expectLinkDataOutsideTheContent( page );

		// This shape's marker is the last list item, not a paragraph.
		const html = await markerElementHtml(
			page,
			seeded.blockLevel.marker,
			'li'
		);
		expect( html ).not.toContain( '<br>' );
	} );

	test( "a line break the author wrote is still rendered", async ( {
		page,
	} ) => {
		await page.goto( seeded.authoredBreak.url );

		await expectLinkDataOutsideTheContent( page );

		// The paragraph holds both lines, so read the marker's parent.
		const paragraph = page
			.locator( 'p' )
			.filter( { hasText: seeded.authoredBreak.marker } )
			.last();

		await expect( paragraph ).toHaveCount( 1 );
		expect( await paragraph.innerHTML() ).toContain( '<br>' );
	} );
} );
