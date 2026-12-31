const {
	test,
	expect,
	RequestUtils,
} = require( '@wordpress/e2e-test-utils-playwright' );
const { collectConsoleErrors } = require( './fixtures' );

/**
 * The "SAAI Knowledge" meta box on the product edit screen, operated by a
 * shop manager who didn't write the content. That is the usual split on a
 * store, and the search used to offer people only what they had written
 * themselves, administrators included (Issue #149).
 */
test.describe( 'SAAI Knowledge meta box', () => {
	test( 'lets a shop manager search, link, and unlink content written by someone else', async ( {
		browser,
		requestUtils,
	} ) => {
		// Log in and load the product edit screen three times: a long flow on
		// a slow CI runner.
		test.setTimeout( 120000 );

		const unique = `${ Date.now() }`;
		const username = `e2e-shop-manager-${ unique }`;
		const password = `e2e-${ Math.random().toString( 36 ).slice( 2 ) }`;
		const title = `E2E Metabox FAQ ${ unique }`;
		let user;
		let product;
		let faq;
		let context;

		try {
			user = await requestUtils.createUser( {
				username,
				email: `${ username }@example.com`,
				password,
				roles: [ 'shop_manager' ],
			} );
			product = await requestUtils.rest( {
				method: 'POST',
				path: '/wc/v3/products',
				data: {
					name: `E2E Metabox Product ${ unique }`,
					type: 'simple',
					regular_price: '10',
					status: 'publish',
				},
			} );
			// Created by the administrator requestUtils is logged in as.
			faq = await requestUtils.rest( {
				method: 'POST',
				path: '/wp/v2/saai_faq',
				data: {
					title,
					status: 'publish',
					content:
						'<!-- wp:paragraph --><p>Answer for the meta box E2E.</p><!-- /wp:paragraph -->',
				},
			} );
			expect( faq.author ).not.toBe( user.id );

			// Logged in through a request context rather than the login form,
			// as in linked-products-panel.spec.js.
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
				// The admin's view transitions can stall rendering in headless
				// Chromium (see .claude/rules/testing.md).
				reducedMotion: 'reduce',
			} );

			const page = await context.newPage();
			const consoleErrors = collectConsoleErrors( page );
			const editUrl = `/wp-admin/post.php?post=${ product.id }&action=edit`;
			const box = page.locator( '#saai-knowledge-links' );
			const linked = box.getByRole( 'link', { name: title } );
			const nothingLinked = box.getByText(
				'Nothing linked directly to this product yet.'
			);

			await page.goto( editUrl );
			await expect( nothingLinked ).toBeVisible();

			// Search and link.
			await box
				.getByRole( 'combobox', {
					name: 'Link content to this product',
				} )
				.fill( title );
			const option = page.getByRole( 'option', { name: title } );
			// Asserted before the click so that a search coming back empty
			// fails here, instead of as a click waiting out the test timeout.
			await expect( option ).toBeVisible();
			await option.click();
			await expect( linked ).toBeVisible();

			// Stored at once, without saving the product.
			await page.goto( editUrl );
			await expect( linked ).toBeVisible();

			// Unlink.
			await box
				.getByRole( 'button', { name: `Unlink ${ title }` } )
				.click();
			await expect( nothingLinked ).toBeVisible();

			await page.goto( editUrl );
			await expect( nothingLinked ).toBeVisible();
			await expect( linked ).toHaveCount( 0 );

			expect( consoleErrors ).toEqual( [] );
		} finally {
			await context?.close();

			if ( faq ) {
				await requestUtils.rest( {
					method: 'DELETE',
					path: `/wp/v2/saai_faq/${ faq.id }`,
					params: { force: true },
				} );
			}

			if ( product ) {
				await requestUtils.rest( {
					method: 'DELETE',
					path: `/wc/v3/products/${ product.id }`,
					params: { force: true },
				} );
			}

			if ( user ) {
				await requestUtils.rest( {
					method: 'DELETE',
					path: `/wp/v2/users/${ user.id }`,
					params: { force: true, reassign: false },
				} );
			}
		}
	} );
} );
