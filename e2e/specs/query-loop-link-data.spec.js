const { test, expect } = require( '@playwright/test' );
const { execSync } = require( 'child_process' );
const path = require( 'path' );

/**
 * The front-end script must get the link data of every post shown in a query loop.
 *
 * `iawmlfArchivedLinks` only holds the CURRENT post's links, so every other
 * post in a loop depends on `iawmlfLoopLinks`, which the server prints in the
 * footer. This guards that: three seeded posts, two distinct broken links
 * each, all six URLs different.
 *
 * The spec asserts the page data lists all six links, and that the script
 * replaces all six on the page.
 */

const PLUGIN_DIR = 'wp-content/plugins/internet-archive-wayback-machine-link-fixer';
const REPO_ROOT = path.join( __dirname, '../..' );

// Must match iawmlf_e2e_query_loop_posts() in query-loop-shared.php.
const EXPECTED = {
	A: [
		'https://example.com/iawmlf-e2e-loop-alpha-one',
		'https://example.com/iawmlf-e2e-loop-alpha-two',
	],
	B: [
		'https://example.com/iawmlf-e2e-loop-bravo-one',
		'https://example.com/iawmlf-e2e-loop-bravo-two',
	],
	C: [
		'https://example.com/iawmlf-e2e-loop-charlie-one',
		'https://example.com/iawmlf-e2e-loop-charlie-two',
	],
};

function wpCli( command ) {
	return execSync(
		`npx wp-env run cli --env-cwd='${ PLUGIN_DIR }' -- ${ command }`,
		{ cwd: REPO_ROOT, encoding: 'utf8' }
	);
}

function seed() {
	const output = wpCli( 'wp eval-file e2e/fixtures/seed-query-loop-links.php' );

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
		homeUrl: parse( 'HOME_URL' ),
		ids: {
			A: parse( 'POST_A_ID' ),
			B: parse( 'POST_B_ID' ),
			C: parse( 'POST_C_ID' ),
		},
	};
}

/**
 * The hrefs of the link data the server printed for the front-end script.
 *
 * @param {import('@playwright/test').Page} page The page.
 *
 * @return {Promise<Array<string>>} The hrefs.
 */
async function hrefsInPageData( page ) {
	return page.evaluate( () =>
		[
			...JSON.parse( window.iawmlfArchivedLinks.links ),
			...( window.iawmlfLoopLinks || [] ),
		].map( ( link ) => link.href )
	);
}

test.describe( 'query loop link data', () => {
	let seeded;

	test.beforeAll( () => {
		seeded = seed();
	} );

	test.afterAll( () => {
		wpCli( 'wp eval-file e2e/fixtures/clean-query-loop-links.php' );
	} );

	test( 'the script gets the links of every post in the loop, and replaces them', async ( {
		page,
	} ) => {
		await page.goto( seeded.homeUrl );

		// The link data must not travel in the content, where an author can forge it.
		await expect( page.locator( '[data-iawmlf-links]' ) ).toHaveCount( 0 );

		const hrefs = await hrefsInPageData( page );

		for ( const label of Object.keys( EXPECTED ) ) {
			for ( const [ index, url ] of EXPECTED[ label ].entries() ) {
				expect(
					hrefs,
					`the page data should list ${ url }`
				).toContain( url );

				const link = page.locator( `.post-${ seeded.ids[ label ] } a`, {
					hasText: `loop link ${ label } ${ index + 1 }`,
				} );

				// The script only handles a link once it is in the viewport.
				await link.scrollIntoViewIfNeeded();

				await expect( link ).toHaveClass( /iawmlf-broken-link/ );
				await expect( link ).toHaveAttribute(
					'href',
					/archive\.org\/web/
				);
			}
		}
	} );
} );
