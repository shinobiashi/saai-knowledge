<?php
/**
 * Tests for the "Categories" / "Tags" entries Taxonomies adds to the
 * "SAAI Knowledge" admin menu, and the menu highlighting on their screens.
 *
 * @package SAAI\Knowledge
 */

/**
 * Class Test_Taxonomy_Admin_Menu.
 */
class Test_Taxonomy_Admin_Menu extends WP_UnitTestCase {

	/**
	 * Admin menu globals the methods under test read or write, restored after
	 * each test: they're process-global, not rolled back with the database.
	 *
	 * @var string[]
	 */
	private const MENU_GLOBALS = array(
		'menu',
		'submenu',
		'_wp_submenu_nopriv',
		'_wp_real_parent_file',
		'_registered_pages',
		'_parent_pages',
		'admin_page_hooks',
		'hook_suffix',
		'current_screen',
		'taxnow',
		'typenow',
	);

	/**
	 * The service under test. Its register() is not called (Plugin::boot()
	 * already registered one instance), except in the test of register().
	 *
	 * @var \SAAI\Knowledge\Taxonomies
	 */
	private $taxonomies;

	/**
	 * Values of MENU_GLOBALS before the test; absent keys weren't set.
	 *
	 * @var array<string, mixed>
	 */
	private $saved_globals = array();

	/**
	 * $_REQUEST before the test (the screen tests set taxonomy / post_type).
	 *
	 * @var array<string, mixed>
	 */
	private $saved_request = array();

	/**
	 * Fresh instance and a snapshot of the globals for each test.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->taxonomies = new \SAAI\Knowledge\Taxonomies();

		foreach ( self::MENU_GLOBALS as $name ) {
			if ( array_key_exists( $name, $GLOBALS ) ) {
				$this->saved_globals[ $name ] = $GLOBALS[ $name ];
			}
		}

		$this->saved_request = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Snapshot for tear_down(), not form processing.
	}

	/**
	 * Restores the globals, even when an assertion failed.
	 */
	public function tear_down(): void {
		foreach ( self::MENU_GLOBALS as $name ) {
			if ( array_key_exists( $name, $this->saved_globals ) ) {
				$GLOBALS[ $name ] = $this->saved_globals[ $name ];
			} else {
				unset( $GLOBALS[ $name ] );
			}
		}

		$_REQUEST = $this->saved_request;

		parent::tear_down();
	}

	/**
	 * The menu slug of a taxonomy, as core writes it into $submenu_file on
	 * edit-tags.php / term.php (wp-admin/menu-header.php compares strictly).
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return string
	 */
	private static function expected_slug( string $taxonomy ): string {
		return 'edit-tags.php?taxonomy=' . $taxonomy . '&amp;post_type=saai_kb';
	}

	/**
	 * Logs in a new user with the given role.
	 *
	 * @param string $role Role name.
	 */
	private function log_in_as( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}

	/**
	 * The submenu as wp-admin/menu.php leaves it before `admin_menu` runs the
	 * plugin's callbacks: only Post_Types' "All …" entries.
	 */
	private function seed_post_type_entries(): void {
		$GLOBALS['submenu'] = array(
			\SAAI\Knowledge\Settings::PAGE_SLUG => array(
				array( 'All FAQs', 'edit_posts', 'edit.php?post_type=saai_faq', 'FAQs' ),
				array( 'All KB Articles', 'edit_posts', 'edit.php?post_type=saai_kb', 'Knowledge Base' ),
				array( 'All Terms', 'edit_posts', 'edit.php?post_type=saai_glossary', 'Glossary' ),
			),
		);
	}

	/**
	 * Menu slugs under "SAAI Knowledge", in order.
	 *
	 * @return string[]
	 */
	private function submenu_slugs(): array {
		return array_values(
			array_map(
				static function ( $item ) {
					return $item[2];
				},
				$GLOBALS['submenu'][ \SAAI\Knowledge\Settings::PAGE_SLUG ] ?? array()
			)
		);
	}

	/**
	 * Makes the given admin page the current screen the way wp-admin/admin.php
	 * does: from $hook_suffix and the request.
	 *
	 * @param string               $page    Admin file, e.g. `edit-tags.php`.
	 * @param array<string,string> $request Request vars (taxonomy, post_type).
	 */
	private function go_to_screen( string $page, array $request ): void {
		$_REQUEST               = array_merge( $_REQUEST, $request ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test fixture: the request WP_Screen reads.
		$GLOBALS['hook_suffix'] = $page;
		set_current_screen();
	}

	/**
	 * An administrator gets "Categories" and "Tags" after the post types'
	 * entries, linking to the term lists, gated on the taxonomy's
	 * manage_terms capability — and "Settings" still comes first once
	 * Settings::register_menu() has run (it runs after this one).
	 */
	public function test_register_menu_adds_taxonomy_entries_for_an_administrator() {
		$this->log_in_as( 'administrator' );
		$this->seed_post_type_entries();

		$this->taxonomies->register_menu();
		( new \SAAI\Knowledge\Settings() )->register_menu();

		$this->assertSame(
			array(
				\SAAI\Knowledge\Settings::PAGE_SLUG,
				'edit.php?post_type=saai_faq',
				'edit.php?post_type=saai_kb',
				'edit.php?post_type=saai_glossary',
				self::expected_slug( 'saai_category' ),
				self::expected_slug( 'saai_tag' ),
			),
			$this->submenu_slugs()
		);

		$entries = array_values( $GLOBALS['submenu'][ \SAAI\Knowledge\Settings::PAGE_SLUG ] );

		foreach ( array(
			4 => 'saai_category',
			5 => 'saai_tag',
		) as $index => $name ) {
			$taxonomy = get_taxonomy( $name );

			$this->assertSame( $taxonomy->labels->menu_name, $entries[ $index ][0] );
			$this->assertSame( 'manage_categories', $entries[ $index ][1] );
			$this->assertSame( $taxonomy->cap->manage_terms, $entries[ $index ][1] );
			$this->assertSame( $taxonomy->labels->name, $entries[ $index ][3] );
		}
	}

	/**
	 * An editor can manage categories but not options: "Categories" and "Tags"
	 * show up, "Settings" doesn't.
	 */
	public function test_register_menu_adds_taxonomy_entries_for_an_editor() {
		$this->log_in_as( 'editor' );
		$this->seed_post_type_entries();

		$this->taxonomies->register_menu();
		( new \SAAI\Knowledge\Settings() )->register_menu();

		$slugs = $this->submenu_slugs();

		$this->assertContains( self::expected_slug( 'saai_category' ), $slugs );
		$this->assertContains( self::expected_slug( 'saai_tag' ), $slugs );
		$this->assertNotContains( \SAAI\Knowledge\Settings::PAGE_SLUG, $slugs );
	}

	/**
	 * An author can't manage terms, so neither entry is added — core records
	 * them as inaccessible instead, as it does for "Posts > Categories".
	 */
	public function test_register_menu_skips_taxonomy_entries_for_an_author() {
		$this->log_in_as( 'author' );
		$this->seed_post_type_entries();

		$this->taxonomies->register_menu();

		$slugs = $this->submenu_slugs();

		$this->assertNotContains( self::expected_slug( 'saai_category' ), $slugs );
		$this->assertNotContains( self::expected_slug( 'saai_tag' ), $slugs );
		$this->assertTrue( $GLOBALS['_wp_submenu_nopriv'][ \SAAI\Knowledge\Settings::PAGE_SLUG ][ self::expected_slug( 'saai_category' ) ] );
	}

	/**
	 * A taxonomy whose screen the site hid (`show_ui` or `show_in_menu`
	 * false, e.g. through `register_taxonomy_args`) gets no entry, as core
	 * does for its own taxonomy submenus — rather than one that leads to
	 * "Sorry, you are not allowed to edit terms in this taxonomy."
	 */
	public function test_register_menu_skips_a_taxonomy_hidden_from_the_menu() {
		$this->log_in_as( 'administrator' );
		$this->seed_post_type_entries();

		$tag      = get_taxonomy( 'saai_tag' );
		$category = get_taxonomy( 'saai_category' );
		$show_ui  = $tag->show_ui;
		$in_menu  = $category->show_in_menu;

		try {
			$tag->show_ui           = false;
			$category->show_in_menu = false;

			$this->taxonomies->register_menu();

			$slugs = $this->submenu_slugs();

			$this->assertNotContains( self::expected_slug( 'saai_tag' ), $slugs );
			$this->assertNotContains( self::expected_slug( 'saai_category' ), $slugs );
		} finally {
			$tag->show_ui           = $show_ui;
			$category->show_in_menu = $in_menu;
		}
	}

	/**
	 * On the term list and the term edit screen of either taxonomy, the
	 * "SAAI Knowledge" menu is the parent — not core's
	 * `edit.php?post_type=…`, which isn't a top-level menu here.
	 */
	public function test_filter_parent_file_opens_the_menu_on_term_screens() {
		$this->go_to_screen(
			'edit-tags.php',
			array(
				'taxonomy'  => 'saai_category',
				'post_type' => 'saai_kb',
			)
		);
		$this->assertSame( 'edit-tags', get_current_screen()->base );
		$this->assertSame( \SAAI\Knowledge\Settings::PAGE_SLUG, $this->taxonomies->filter_parent_file( 'edit.php?post_type=saai_kb' ) );

		$this->go_to_screen(
			'term.php',
			array(
				'taxonomy'  => 'saai_tag',
				'post_type' => 'saai_kb',
			)
		);
		$this->assertSame( 'term', get_current_screen()->base );
		$this->assertSame( \SAAI\Knowledge\Settings::PAGE_SLUG, $this->taxonomies->filter_parent_file( 'edit.php?post_type=saai_kb' ) );
	}

	/**
	 * If core re-parented the top-level menu, the parent is the new slug.
	 */
	public function test_filter_parent_file_follows_a_reparented_menu() {
		$GLOBALS['_wp_real_parent_file'][ \SAAI\Knowledge\Settings::PAGE_SLUG ] = 'edit.php?post_type=saai_faq';

		$this->go_to_screen(
			'edit-tags.php',
			array(
				'taxonomy'  => 'saai_category',
				'post_type' => 'saai_kb',
			)
		);

		$this->assertSame( 'edit.php?post_type=saai_faq', $this->taxonomies->filter_parent_file( 'edit.php?post_type=saai_kb' ) );
	}

	/**
	 * Any other screen keeps its parent, null included.
	 */
	public function test_filter_parent_file_leaves_other_screens_alone() {
		$this->go_to_screen( 'edit-tags.php', array( 'taxonomy' => 'category' ) );
		$this->assertSame( 'edit.php', $this->taxonomies->filter_parent_file( 'edit.php' ) );

		$this->go_to_screen( 'edit.php', array( 'post_type' => 'saai_kb' ) );
		$this->assertSame( 'edit.php?post_type=saai_kb', $this->taxonomies->filter_parent_file( 'edit.php?post_type=saai_kb' ) );
		$this->assertNull( $this->taxonomies->filter_parent_file( null ) );
	}

	/**
	 * The taxonomy's own entry is highlighted whatever post type the request
	 * names — core's value only matches the menu slug for saai_kb.
	 */
	public function test_filter_submenu_file_highlights_the_taxonomy_entry() {
		$this->go_to_screen(
			'edit-tags.php',
			array(
				'taxonomy'  => 'saai_category',
				'post_type' => 'saai_faq',
			)
		);
		$this->assertSame(
			self::expected_slug( 'saai_category' ),
			$this->taxonomies->filter_submenu_file( 'edit-tags.php?taxonomy=saai_category&amp;post_type=saai_faq' )
		);

		$this->go_to_screen( 'term.php', array( 'taxonomy' => 'saai_tag' ) );
		$this->assertSame(
			self::expected_slug( 'saai_tag' ),
			$this->taxonomies->filter_submenu_file( 'edit-tags.php?taxonomy=saai_tag' )
		);
	}

	/**
	 * Any other screen keeps its submenu file — null stays null, since core
	 * tells "not set" apart with isset() and an empty string would unset the
	 * highlight on every other screen.
	 */
	public function test_filter_submenu_file_leaves_other_screens_alone() {
		$this->go_to_screen( 'edit-tags.php', array( 'taxonomy' => 'post_tag' ) );
		$this->assertSame( 'edit-tags.php?taxonomy=post_tag', $this->taxonomies->filter_submenu_file( 'edit-tags.php?taxonomy=post_tag' ) );
		$this->assertNull( $this->taxonomies->filter_submenu_file( null ) );

		$this->go_to_screen( 'edit.php', array( 'post_type' => 'saai_kb' ) );
		$this->assertNull( $this->taxonomies->filter_submenu_file( null ) );
	}

	/**
	 * Register() hooks the menu and both filters in the admin.
	 */
	public function test_register_hooks_the_menu_in_the_admin() {
		set_current_screen( 'dashboard' );

		$taxonomies = new \SAAI\Knowledge\Taxonomies();
		$taxonomies->register();

		try {
			$this->assertSame( 10, has_action( 'admin_menu', array( $taxonomies, 'register_menu' ) ) );
			$this->assertSame( 10, has_filter( 'parent_file', array( $taxonomies, 'filter_parent_file' ) ) );
			$this->assertSame( 10, has_filter( 'submenu_file', array( $taxonomies, 'filter_submenu_file' ) ) );
		} finally {
			remove_action( 'init', array( $taxonomies, 'register_taxonomies' ) );
			remove_action( 'admin_menu', array( $taxonomies, 'register_menu' ) );
			remove_filter( 'parent_file', array( $taxonomies, 'filter_parent_file' ) );
			remove_filter( 'submenu_file', array( $taxonomies, 'filter_submenu_file' ) );
		}
	}
}
