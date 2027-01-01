<?php
/**
 * Tests for the editor sidebar panel's asset gating.
 *
 * @package SAAI\KnowledgeWoo
 */

use SAAI\KnowledgeWoo\Content_Editor;
use SAAI\KnowledgeWoo\Link_Resolver;
use SAAI\KnowledgeWoo\Post_Meta;

/**
 * Class Test_Woo_Content_Editor.
 */
class Test_Woo_Content_Editor extends WP_UnitTestCase {

	/**
	 * Service under test.
	 *
	 * @var Content_Editor
	 */
	private $editor;

	/**
	 * Whether this test registered the stand-in product post type.
	 *
	 * @var bool
	 */
	private $registered_post_type = false;

	/**
	 * The global REST server as it was before the test.
	 *
	 * @var WP_REST_Server|null
	 */
	private $original_wp_rest_server;

	/**
	 * Sets up the service under test.
	 */
	public function set_up() {
		parent::set_up();

		$this->original_wp_rest_server = $GLOBALS['wp_rest_server'] ?? null;

		$this->editor = new Content_Editor();
	}

	/**
	 * Leaves the script registry and the current screen as they were found.
	 *
	 * Neither is reset between tests by the core test framework, so an
	 * enqueued handle would otherwise be visible to every test that runs
	 * afterwards in this process.
	 */
	public function tear_down() {
		wp_dequeue_script( Content_Editor::HANDLE );
		wp_deregister_script( Content_Editor::HANDLE );
		wp_dequeue_style( Content_Editor::HANDLE );
		wp_deregister_style( Content_Editor::HANDLE );
		set_current_screen( 'front' );

		// Not kept: PHPUnit holds on to every test case until the run ends.
		$GLOBALS['wp_rest_server']     = $this->original_wp_rest_server;
		$this->original_wp_rest_server = null;

		if ( $this->registered_post_type ) {
			unregister_post_type( Link_Resolver::PRODUCT_POST_TYPE );
			$this->registered_post_type = false;
		}

		parent::tear_down();
	}

	/**
	 * Points get_current_screen() at a post edit screen for a post type.
	 *
	 * @param string $post_type Post type slug.
	 */
	private function set_edit_screen( string $post_type ): void {
		set_current_screen( 'post' );

		$screen            = get_current_screen();
		$screen->base      = 'post';
		$screen->post_type = $post_type;
	}

	/**
	 * The panel script loads on each of the three content types.
	 *
	 * @dataProvider data_content_post_types
	 *
	 * @param string $post_type Post type slug.
	 */
	public function test_script_is_enqueued_for_content_types( string $post_type ) {
		$this->set_edit_screen( $post_type );

		$this->editor->enqueue_panel_script();

		$this->assertTrue( wp_script_is( Content_Editor::HANDLE, 'enqueued' ), $post_type );
	}

	/**
	 * Data provider: the post types that carry linking meta.
	 *
	 * @return array<int, string[]>
	 */
	public function data_content_post_types(): array {
		return array_map(
			static function ( $post_type ) {
				return array( $post_type );
			},
			Post_Meta::POST_TYPES
		);
	}

	/**
	 * The panel ships its own stylesheet.
	 *
	 * The markup uses saai-woo-linked* class names, which do nothing without it.
	 */
	public function test_stylesheet_is_enqueued_with_the_script() {
		$this->set_edit_screen( 'saai_kb' );

		$this->editor->enqueue_panel_script();

		$this->assertTrue( wp_style_is( Content_Editor::HANDLE, 'enqueued' ) );
	}

	/**
	 * The panel script stays off unrelated edit screens.
	 */
	public function test_script_is_not_enqueued_for_other_post_types() {
		$this->set_edit_screen( 'post' );

		$this->editor->enqueue_panel_script();

		$this->assertFalse( wp_script_is( Content_Editor::HANDLE, 'enqueued' ) );
	}

	/**
	 * With no screen at all (a REST or front-end request that still reached
	 * the hook) nothing is enqueued.
	 */
	public function test_script_is_not_enqueued_without_a_screen() {
		unset( $GLOBALS['current_screen'] );

		$this->editor->enqueue_panel_script();

		$this->assertFalse( wp_script_is( Content_Editor::HANDLE, 'enqueued' ) );
	}

	/**
	 * The script declares the wp-* packages it reads off the global `wp`
	 * object.
	 *
	 * Without a build step nothing derives these automatically, so a missing
	 * entry would only show up as a runtime error in the editor.
	 */
	public function test_script_declares_its_wp_package_dependencies() {
		$this->set_edit_screen( 'saai_faq' );

		$this->editor->enqueue_panel_script();

		$script = wp_scripts()->registered[ Content_Editor::HANDLE ];

		foreach ( array( 'wp-components', 'wp-compose', 'wp-core-data', 'wp-data', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-html-entities', 'wp-i18n', 'wp-plugins' ) as $dependency ) {
			$this->assertContains( $dependency, $script->deps, $dependency );
		}
	}

	/**
	 * Registers a stand-in for WooCommerce's product post type, with its own
	 * capabilities as WooCommerce has (`capability_type` is `product`).
	 */
	private function register_product_post_type(): void {
		$this->assertFalse( post_type_exists( Link_Resolver::PRODUCT_POST_TYPE ), 'WooCommerce is not loaded in this suite.' );

		register_post_type(
			Link_Resolver::PRODUCT_POST_TYPE,
			array(
				'public'          => true,
				'show_in_rest'    => true,
				'capability_type' => 'product',
				'map_meta_cap'    => true,
			)
		);
		$this->registered_post_type = true;
	}

	/**
	 * A REST server built after the stand-in post type, so that it has core's
	 * route for it. tear_down() puts the previous one back.
	 */
	private function rest_server_with_products(): WP_REST_Server {
		$GLOBALS['wp_rest_server'] = null;

		return rest_get_server();
	}

	/**
	 * Logs in as a user with a role, plus capabilities of their own.
	 *
	 * @param string   $role Role slug.
	 * @param string[] $caps Extra capabilities.
	 */
	private function login_as( string $role, array $caps = array() ): void {
		$user = self::factory()->user->create_and_get( array( 'role' => $role ) );

		foreach ( $caps as $cap ) {
			$user->add_cap( $cap );
		}

		wp_set_current_user( $user->ID );
	}

	/**
	 * The inline script printed before the panel script.
	 */
	private function inline_script(): string {
		$this->set_edit_screen( 'saai_faq' );
		$this->editor->enqueue_panel_script();

		return implode( "\n", array_filter( (array) wp_scripts()->get_data( Content_Editor::HANDLE, 'before' ) ) );
	}

	/**
	 * The configuration the panel script is given, decoded.
	 *
	 * @param string|null $inline Inline script, when the test has it already.
	 * @return array<string, mixed>
	 */
	private function script_config( ?string $inline = null ): array {
		$inline = $inline ?? $this->inline_script();

		$this->assertSame( 1, preg_match( '/^window\.saaiKnowledgeWooLinkedProducts = (.+);$/', $inline, $matches ), $inline );

		return json_decode( $matches[1], true );
	}

	/**
	 * Only a user core lets ask for unpublished products is told to: for
	 * anyone else the parameter turns the whole request into an error.
	 *
	 * @dataProvider data_unpublished_product_access
	 *
	 * @param string   $role     Role slug.
	 * @param string[] $caps     Extra capabilities.
	 * @param bool     $expected Whether the panel may send a status.
	 */
	public function test_unpublished_products_are_queried_only_with_the_product_capability( string $role, array $caps, bool $expected ) {
		$this->register_product_post_type();
		$this->login_as( $role, $caps );

		$this->assertSame( $expected, $this->script_config()['canQueryUnpublishedProducts'] );

		// Core has to agree when the panel sends the request.
		$request = new WP_REST_Request( 'GET', '/wp/v2/product' );
		$request->set_query_params(
			array(
				'context' => 'view',
				'status'  => 'any',
			)
		);

		$this->assertSame( $expected ? 200 : 400, $this->rest_server_with_products()->dispatch( $request )->get_status() );
	}

	/**
	 * Data provider: who can ask for unpublished products.
	 *
	 * @return array<string, array{string, string[], bool}>
	 */
	public function data_unpublished_product_access(): array {
		return array(
			'an editor, who can edit others\' posts but no products' => array( 'editor', array(), false ),
			'a user who can edit products' => array( 'editor', array( 'edit_products' ), true ),
		);
	}

	/**
	 * With WooCommerce gone there is no product post type to ask about.
	 */
	public function test_unpublished_products_are_not_queried_without_the_product_post_type() {
		$this->assertFalse( post_type_exists( Link_Resolver::PRODUCT_POST_TYPE ), 'WooCommerce is not loaded in this suite.' );
		$this->login_as( 'administrator', array( 'edit_products' ) );

		$this->assertFalse( $this->script_config()['canQueryUnpublishedProducts'] );
	}

	/**
	 * The statuses a linked product can be in are named with core's labels.
	 */
	public function test_script_is_given_the_status_labels() {
		$labels = $this->script_config()['statusLabels'];

		$this->assertSame( array( 'draft', 'pending', 'future', 'private' ), array_keys( $labels ) );

		foreach ( $labels as $status => $label ) {
			$this->assertSame( get_post_status_object( $status )->label, $label );
		}
	}

	/**
	 * A translated label can't open a tag inside the script element: after
	 * `<!--<script>` its closing tag would no longer close it.
	 */
	public function test_status_labels_cannot_break_out_of_the_script_element() {
		$status   = get_post_status_object( 'draft' );
		$original = $status->label;

		$status->label = '<!--<script>';

		try {
			$inline = $this->inline_script();
		} finally {
			$status->label = $original;
		}

		$this->assertStringNotContainsString( '<', $inline );
		$this->assertSame( '<!--<script>', $this->script_config( $inline )['statusLabels']['draft'] );
	}
}
