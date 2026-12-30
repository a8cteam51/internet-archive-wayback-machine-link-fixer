const { test, expect } = require( '@playwright/test' );
const { execSync } = require( 'child_process' );
const path = require( 'path' );

/**
 * Link data that an author writes in post content must change no link.
 *
 * The front end script once read its link data from a span in the post
 * content. A Contributor could write that span, and point any link on the page
 * at a javascript: URL that ran when an administrator clicked the link.
 *
 * The seeder saves a post as a Contributor with a forged span that targets the
 * site home link and one outbound link. The same post holds a broken link with
 * a real snapshot. The spec waits for the script to replace that link, which
 * proves the script ran, then asserts the forged targets are unchanged.
 */

const PLUGIN_DIR = 'wp-content/plugins/internet-archive-wayback-machine-link-fixer';
const REPO_ROOT = path.join( __dirname, '../..' );

function wpCli( command ) {
	return execSync(
		`npx wp-env run cli --env-cwd='${ PLUGIN_DIR }' -- ${ command }`,
		{ cwd: REPO_ROOT, encoding: 'utf8' }
	);
}

function seed() {
	const output = wpCli( 'wp eval-file e2e/fixtures/seed-forged-link-data.php' );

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
		archiveTargetUrl: parse( 'ARCHIVE_TARGET_URL' ),
		pages: {
			'the preview of a pending post': parse( 'PREVIEW_URL' ),
			'a published post': parse( 'PUBLISHED_URL' ),
		},
	};
}

test.describe( 'forged link data in post content', () => {
	let seeded;

	test.beforeAll( () => {
		seeded = seed();
	} );

	test.afterAll( () => {
		wpCli( 'wp eval-file e2e/fixtures/clean-forged-link-data.php' );
	} );

	for ( const label of [
		'the preview of a pending post',
		'a published post',
	] ) {
		test( `a forged span changes no link on ${ label }`, async ( {
			page,
		} ) => {
			let dialogs = 0;
			page.on( 'dialog', async ( dialog ) => {
				dialogs++;
				await dialog.dismiss();
			} );

			await page.goto( seeded.pages[ label ] );

			// kses kept the forged span, so the case under test is exercised.
			await expect(
				page.locator( '.__iawmlf-post-loop-links[data-iawmlf-links]' )
			).toHaveCount( 1 );

			// The script ran, and still replaces a link from the data the server prints.
			const sentinel = page.locator( 'a', {
				hasText: 'forged data sentinel',
			} );
			await expect( sentinel ).toHaveClass( /iawmlf-broken-link/ );
			await expect( sentinel ).toHaveAttribute(
				'href',
				/archive\.org\/web/
			);

			const homeTarget = page.locator( 'a', {
				hasText: 'forged data home target',
			} );
			await expect( homeTarget ).toHaveAttribute(
				'href',
				seeded.homeUrl
			);
			await expect( homeTarget ).not.toHaveClass( /iawmlf-broken-link/ );

			const archiveTarget = page.locator( 'a', {
				hasText: 'forged data archive target',
			} );
			await expect( archiveTarget ).toHaveAttribute(
				'href',
				seeded.archiveTargetUrl
			);
			await expect( archiveTarget ).not.toHaveClass(
				/iawmlf-broken-link/
			);

			// The forged span also targets every theme link to the site home.
			await expect(
				page.locator( 'a[href^="javascript:" i]' )
			).toHaveCount( 0 );
			await expect( page.locator( 'a.iawmlf-broken-link' ) ).toHaveCount(
				1
			);

			await homeTarget.click();
			await page.waitForURL( seeded.homeUrl );
			expect( dialogs ).toBe( 0 );
		} );
	}
} );
