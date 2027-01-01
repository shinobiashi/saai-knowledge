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
 *
 * A change the server couldn't store has to say so and leave the list as it
 * is (Issue #152). The failing response is made up here; that the route
 * answers this way is covered by PHPUnit.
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
			const notice = box.locator( '.components-notice.is-error' );

			// Every request that changes the links; apiFetch sends DELETE as
			// a POST with an override header.
			const isLinkChange = ( url ) =>
				decodeURIComponent( url.href ).includes(
					`/saai-knowledge-woo/v1/products/${ product.id }/linked-content`
				);
			const failLinkChanges = ( message ) =>
				page.route( isLinkChange, ( route ) =>
					'GET' === route.request().method()
						? route.continue()
						: route.fulfill( {
								status: 500,
								json: {
									code: 'e2e_failure',
									message,
									data: { status: 500 },
								},
						  } )
				);
			const searchAndChoose = async () => {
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
			};
			const unlink = () =>
				box
					.getByRole( 'button', { name: `Unlink ${ title }` } )
					.click();

			await page.goto( editUrl );
			await expect( nothingLinked ).toBeVisible();

			// A link that couldn't be saved.
			await failLinkChanges( 'E2E: not saved.' );
			await searchAndChoose();
			await expect( notice ).toContainText( 'E2E: not saved.' );
			await expect( nothingLinked ).toBeVisible();
			await page.unroute( isLinkChange );

			// Search and link. The error goes away.
			await searchAndChoose();
			await expect( linked ).toBeVisible();
			await expect( notice ).toHaveCount( 0 );

			// Stored at once, without saving the product.
			await page.goto( editUrl );
			await expect( linked ).toBeVisible();

			// A link that couldn't be removed.
			await failLinkChanges( 'E2E: not removed.' );
			await unlink();
			await expect( notice ).toContainText( 'E2E: not removed.' );
			await expect( linked ).toBeVisible();
			await page.unroute( isLinkChange );

			// Unlink.
			await unlink();
			await expect( nothingLinked ).toBeVisible();
			await expect( notice ).toHaveCount( 0 );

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
