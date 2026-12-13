const {
	test,
	expect,
	RequestUtils,
} = require( '@wordpress/e2e-test-utils-playwright' );

/**
 * The "SAAI Knowledge" admin menu, by role.
 *
 * - "Categories" and "Tags": core adds no taxonomy submenu for a post type
 *   nested under another menu, so these entries come from
 *   Taxonomies::register_menu(). Whether core then marks them current depends
 *   on Taxonomies' parent_file / submenu_file filters matching its own
 *   strings exactly, which only a real admin page shows.
 * - The FAQ / KB / Glossary lists: core checks access to a nested list
 *   against the top-level entry's capability, so editors and authors were
 *   refused them while that was `manage_options`. The settings page must
 *   still refuse them.
 */

const MENU = '#toplevel_page_saai-knowledge-settings';

const NOT_ALLOWED = 'Sorry, you are not allowed to access this page.';

// WordPress 7.1's admin turns on cross-document view transitions unless the
// user prefers reduced motion (wp-admin/css/view-transitions.css). In headless
// Chromium a page.goto() after a link click can then stop rendering frames:
// timers still run, but requestAnimationFrame never fires, so the next click
// waits forever for the element to be "stable" and screenshots time out.
const REDUCED_MOTION = 'reduce';

/**
 * The menu link's href for a taxonomy's term list.
 *
 * @param {string} taxonomy Taxonomy name.
 * @return {string} The href, as the browser decodes the attribute.
 */
const termListHref = ( taxonomy ) =>
	`edit-tags.php?taxonomy=${ taxonomy }&post_type=saai_kb`;

/**
 * Asserts the "SAAI Knowledge" menu is open with exactly the given entry
 * current.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {string}                          href The current entry's href.
 */
async function expectCurrent( page, href ) {
	await expect( page.locator( MENU ) ).toHaveClass(
		/\bwp-has-current-submenu\b/
	);
	await expect(
		page.locator( `${ MENU } .wp-submenu li.current > a[href="${ href }"]` )
	).toHaveCount( 1 );
	await expect(
		page.locator( `${ MENU } .wp-submenu li.current` )
	).toHaveCount( 1 );
}

/**
 * Opens each post type list and asserts it isn't refused.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function expectPostTypeListsOpen( page ) {
	for ( const postType of [ 'saai_faq', 'saai_kb', 'saai_glossary' ] ) {
		const href = `edit.php?post_type=${ postType }`;

		await page.goto( `/wp-admin/${ href }` );
		await expect( page.getByText( NOT_ALLOWED ) ).toHaveCount( 0 );
		await expectCurrent( page, href );
	}
}

/**
 * Asserts the settings and RAG Export pages refuse the current user.
 *
 * @param {import('@playwright/test').Page} page The page.
 */
async function expectAdminOnlyPagesRefused( page ) {
	for ( const slug of [
		'saai-knowledge-settings',
		'saai-knowledge-export',
	] ) {
		await page.goto( `/wp-admin/admin.php?page=${ slug }` );
		await expect( page.getByText( NOT_ALLOWED ) ).toBeVisible();
	}
}

/**
 * Runs a callback in a browser context logged in as a new user with the role,
 * then removes the user. Logs in through a request context rather than the
 * login form (see .claude/rules/testing.md).
 *
 * @param {Object}   fixtures              Playwright fixtures.
 * @param {Object}   fixtures.browser      The browser.
 * @param {Object}   fixtures.requestUtils The admin request utils.
 * @param {string}   role                  Role name.
 * @param {Function} callback              Receives the page.
 */
async function asRole( { browser, requestUtils }, role, callback ) {
	const username = `e2e-menu-${ role }-${ Date.now() }`;
	const password = `e2e-${ Math.random().toString( 36 ).slice( 2 ) }`;
	let user;
	let context;

	try {
		user = await requestUtils.createUser( {
			username,
			email: `${ username }@example.com`,
			password,
			roles: [ role ],
		} );

		const userRequest = await RequestUtils.setup( {
			user: { username, password },
			baseURL: process.env.WP_BASE_URL,
		} );
		await userRequest.login();
		const storageState = await userRequest.request.storageState();
		await userRequest.request.dispose();

		context = await browser.newContext( {
			baseURL: process.env.WP_BASE_URL,
			storageState,
			reducedMotion: REDUCED_MOTION,
		} );

		await callback( await context.newPage() );
	} finally {
		await context?.close();

		if ( user ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/users/${ user.id }`,
				params: { force: true, reassign: false },
			} );
		}
	}
}

test.describe( 'SAAI Knowledge admin menu', () => {
	// Not `reducedMotion` itself: that isn't a test option, only a context one.
	test.use( { contextOptions: { reducedMotion: REDUCED_MOTION } } );

	/** @type {Object} */
	let term;

	test.beforeAll( async ( { requestUtils } ) => {
		const unique = Math.random().toString( 36 ).slice( 2, 8 );

		term = await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/saai_category',
			data: { name: `E2E Menu Category ${ unique }` },
		} );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		if ( term ) {
			await requestUtils.rest( {
				method: 'DELETE',
				path: `/wp/v2/saai_category/${ term.id }`,
				params: { force: true },
			} );
		}
	} );

	test( 'administrator reaches Categories and Tags, and sees them current', async ( {
		page,
	} ) => {
		// Several admin page loads on a slow CI runner.
		test.setTimeout( 120000 );

		await page.goto( '/wp-admin/edit.php?post_type=saai_kb' );

		// After the glossary and before RAG Export.
		const order = [
			'edit.php?post_type=saai_glossary',
			termListHref( 'saai_category' ),
			termListHref( 'saai_tag' ),
			'admin.php?page=saai-knowledge-export',
		];
		const hrefs = await page
			.locator( `${ MENU } .wp-submenu a` )
			.evaluateAll( ( links ) =>
				links.map( ( link ) => link.getAttribute( 'href' ) )
			);
		expect( hrefs.filter( ( href ) => order.includes( href ) ) ).toEqual(
			order
		);

		await page
			.locator(
				`${ MENU } a[href="${ termListHref( 'saai_category' ) }"]`
			)
			.click();
		await expect( page ).toHaveURL(
			/\/wp-admin\/edit-tags\.php\?taxonomy=saai_category&post_type=saai_kb$/
		);
		await expectCurrent( page, termListHref( 'saai_category' ) );

		await page.goto(
			`/wp-admin/term.php?taxonomy=saai_category&tag_ID=${ term.id }&post_type=saai_kb`
		);
		await expectCurrent( page, termListHref( 'saai_category' ) );

		await page
			.locator( `${ MENU } a[href="${ termListHref( 'saai_tag' ) }"]` )
			.click();
		await expect( page ).toHaveURL(
			/\/wp-admin\/edit-tags\.php\?taxonomy=saai_tag&post_type=saai_kb$/
		);
		await expectCurrent( page, termListHref( 'saai_tag' ) );

		// Without a post type, core would open the Posts menu instead.
		await page.goto( '/wp-admin/edit-tags.php?taxonomy=saai_category' );
		await expectCurrent( page, termListHref( 'saai_category' ) );
	} );

	test( 'editor opens the lists, Categories and Tags, but not the settings', async ( {
		browser,
		requestUtils,
	} ) => {
		test.setTimeout( 120000 );

		await asRole( { browser, requestUtils }, 'editor', async ( page ) => {
			await expectPostTypeListsOpen( page );

			await expect(
				page.locator(
					`${ MENU } a[href="${ termListHref( 'saai_tag' ) }"]`
				)
			).toHaveCount( 1 );

			await page
				.locator(
					`${ MENU } a[href="${ termListHref( 'saai_category' ) }"]`
				)
				.click();
			await expect( page ).toHaveURL(
				/\/wp-admin\/edit-tags\.php\?taxonomy=saai_category&post_type=saai_kb$/
			);
			await expectCurrent( page, termListHref( 'saai_category' ) );

			await page.goto(
				`/wp-admin/term.php?taxonomy=saai_category&tag_ID=${ term.id }&post_type=saai_kb`
			);
			await expectCurrent( page, termListHref( 'saai_category' ) );

			await expectAdminOnlyPagesRefused( page );
		} );
	} );

	// Both have edit_posts but not manage_categories (nor manage_options).
	for ( const role of [ 'author', 'contributor' ] ) {
		test( `${ role } opens the lists, but neither Categories and Tags nor the settings`, async ( {
			browser,
			requestUtils,
		} ) => {
			test.setTimeout( 120000 );

			await asRole( { browser, requestUtils }, role, async ( page ) => {
				await expectPostTypeListsOpen( page );

				await expect(
					page.locator( `${ MENU } a[href^="edit-tags.php"]` )
				).toHaveCount( 0 );

				await expectAdminOnlyPagesRefused( page );
			} );
		} );
	}
} );
