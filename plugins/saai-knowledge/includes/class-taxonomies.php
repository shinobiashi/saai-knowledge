<?php
/**
 * Registers the plugin's taxonomies.
 *
 * @package SAAI\Knowledge
 */

namespace SAAI\Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * Registers saai_category and saai_tag, shared by saai_faq and saai_kb, and
 * links their admin screens from the "SAAI Knowledge" menu.
 */
final class Taxonomies {

	/**
	 * Post types the taxonomies are attached to.
	 *
	 * @var string[]
	 */
	private const OBJECT_TYPES = array( 'saai_faq', 'saai_kb' );

	/**
	 * Taxonomies linked from the "SAAI Knowledge" admin menu, in menu order.
	 *
	 * @var string[]
	 */
	private const MENU_TAXONOMIES = array( 'saai_category', 'saai_tag' );

	/**
	 * Post type the menu links open the term screens for. It decides where
	 * the list table's Count column links to; without one, core assumes
	 * `post` and links to the Posts list instead.
	 *
	 * @var string
	 */
	private const MENU_POST_TYPE = 'saai_kb';

	/**
	 * Hooks taxonomy registration into WordPress, plus the admin menu entries
	 * for the term screens.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_taxonomies' ) );

		if ( is_admin() ) {
			add_action( 'admin_menu', array( $this, 'register_menu' ) );
			add_filter( 'parent_file', array( $this, 'filter_parent_file' ) );
			add_filter( 'submenu_file', array( $this, 'filter_submenu_file' ) );
		}
	}

	/**
	 * Adds "Categories" and "Tags" under the "SAAI Knowledge" menu.
	 *
	 * Core only adds a taxonomy's submenu under a post type whose
	 * `show_in_menu` is `true` (wp-admin/menu.php). Post_Types nests all three
	 * post types under Settings::PAGE_SLUG instead, which leaves core adding
	 * nothing but each "All …" entry (_add_post_type_submenus()), so without
	 * this the term screens — the only place a category's display order is
	 * set (Term_Order) — had no menu entry at all.
	 *
	 * Post_Types' entries are already in place by now; Settings::register_menu()
	 * runs after this (Plugin::register_services() registers Taxonomies first)
	 * and moves "Settings" to the top, and Export appends "RAG Export" last.
	 */
	public function register_menu(): void {
		foreach ( self::MENU_TAXONOMIES as $name ) {
			$taxonomy = get_taxonomy( $name );

			// Same check as core's own taxonomy submenus (wp-admin/menu.php):
			// a site hiding the screen through `register_taxonomy_args` gets
			// no entry rather than one that leads to a refusal.
			if ( ! $taxonomy instanceof \WP_Taxonomy || ! $taxonomy->show_ui || ! $taxonomy->show_in_menu ) {
				continue;
			}

			add_submenu_page(
				Settings::PAGE_SLUG,
				$taxonomy->labels->name,
				$taxonomy->labels->menu_name,
				$taxonomy->cap->manage_terms,
				self::menu_slug( $name )
			);
		}
	}

	/**
	 * Opens the "SAAI Knowledge" menu on the term list and term edit screens.
	 *
	 * Core sets the parent to `edit.php?post_type=<type>` there, which isn't a
	 * top-level menu here. get_admin_page_parent() follows core's re-parenting
	 * ($_wp_real_parent_file) in case the top-level slug was swapped.
	 *
	 * Left untyped: other callbacks on this core filter may pass anything.
	 *
	 * @param mixed $parent_file The parent menu slug.
	 * @return mixed
	 */
	public function filter_parent_file( $parent_file ) {
		if ( null === $this->current_menu_taxonomy() ) {
			return $parent_file;
		}

		return get_admin_page_parent( Settings::PAGE_SLUG );
	}

	/**
	 * Highlights the taxonomy's own menu entry on its term screens.
	 *
	 * Core already sets the same slug when the request's `post_type` is
	 * MENU_POST_TYPE; this also covers a request with another post type (or
	 * none), which would otherwise highlight no entry. Any other screen's
	 * value — often null, which core tells apart with isset() — passes
	 * through unchanged.
	 *
	 * @param mixed $submenu_file The submenu slug.
	 * @return mixed
	 */
	public function filter_submenu_file( $submenu_file ) {
		$taxonomy = $this->current_menu_taxonomy();

		if ( null === $taxonomy ) {
			return $submenu_file;
		}

		return self::menu_slug( $taxonomy );
	}

	/**
	 * The submenu slug for a taxonomy's term list.
	 *
	 * Written exactly as core's edit-tags.php / term.php set $submenu_file
	 * (`&amp;` included), since wp-admin/menu-header.php compares the two
	 * strictly — and prints the slug into the href as is, as it does for
	 * core's own taxonomy menus.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return string
	 */
	public static function menu_slug( string $taxonomy ): string {
		return 'edit-tags.php?taxonomy=' . $taxonomy . '&amp;post_type=' . self::MENU_POST_TYPE;
	}

	/**
	 * The menu taxonomy whose term list or term edit screen is current, if any.
	 *
	 * @return string|null
	 */
	private function current_menu_taxonomy(): ?string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen instanceof \WP_Screen
			|| ! in_array( $screen->base, array( 'edit-tags', 'term' ), true )
			|| ! in_array( $screen->taxonomy, self::MENU_TAXONOMIES, true )
		) {
			return null;
		}

		return $screen->taxonomy;
	}

	/**
	 * Registers the taxonomies.
	 */
	public function register_taxonomies(): void {
		register_taxonomy(
			'saai_category',
			self::OBJECT_TYPES,
			array(
				'hierarchical'      => true,
				'public'            => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'labels'            => array(
					'name'          => __( 'Categories', 'saai-knowledge' ),
					'singular_name' => __( 'Category', 'saai-knowledge' ),
					'search_items'  => __( 'Search Categories', 'saai-knowledge' ),
					'all_items'     => __( 'All Categories', 'saai-knowledge' ),
					'edit_item'     => __( 'Edit Category', 'saai-knowledge' ),
					'update_item'   => __( 'Update Category', 'saai-knowledge' ),
					'add_new_item'  => __( 'Add New Category', 'saai-knowledge' ),
					'new_item_name' => __( 'New Category Name', 'saai-knowledge' ),
				),
				'rewrite'           => array(
					'slug'       => 'knowledge-category',
					'with_front' => false,
				),
			)
		);

		register_taxonomy(
			'saai_tag',
			self::OBJECT_TYPES,
			array(
				'hierarchical'      => false,
				'public'            => true,
				'show_in_rest'      => true,
				'show_admin_column' => true,
				'labels'            => array(
					'name'          => __( 'Tags', 'saai-knowledge' ),
					'singular_name' => __( 'Tag', 'saai-knowledge' ),
					'search_items'  => __( 'Search Tags', 'saai-knowledge' ),
					'all_items'     => __( 'All Tags', 'saai-knowledge' ),
					'edit_item'     => __( 'Edit Tag', 'saai-knowledge' ),
					'update_item'   => __( 'Update Tag', 'saai-knowledge' ),
					'add_new_item'  => __( 'Add New Tag', 'saai-knowledge' ),
					'new_item_name' => __( 'New Tag Name', 'saai-knowledge' ),
				),
			)
		);
	}
}
