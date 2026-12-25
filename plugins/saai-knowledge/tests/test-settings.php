<?php
/**
 * Tests for the saai_knowledge_settings option, its Settings API screen, and
 * the effects it has on Post_Types and the auto-link engine.
 *
 * @package SAAI\Knowledge
 */

/**
 * Class Test_Settings.
 */
class Test_Settings extends WP_UnitTestCase {

	/**
	 * The service under test.
	 *
	 * @var \SAAI\Knowledge\Settings
	 */
	private $settings;

	/**
	 * Fresh instance for each test.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->settings = new \SAAI\Knowledge\Settings();
	}

	/**
	 * An empty submission should fall back to the built-in default for every
	 * scalar field, and to an empty (auto-linking disabled) list for the
	 * post types checkboxes — matching how an "all boxes unchecked" form
	 * submission arrives.
	 */
	public function test_sanitize_falls_back_to_defaults_for_empty_submission() {
		$sanitized = $this->settings->sanitize( array() );

		$this->assertSame( 'kb', $sanitized['slug_kb'] );
		$this->assertSame( 'faq', $sanitized['slug_faq'] );
		$this->assertSame( 'glossary', $sanitized['slug_glossary'] );
		$this->assertSame( array(), $sanitized['autolink_post_types'] );
		$this->assertSame( 20, $sanitized['autolink_max_links'] );
		$this->assertFalse( $sanitized['structured_data'] );
		$this->assertFalse( $sanitized['delete_data_on_uninstall'] );
	}

	/**
	 * Unknown post type values must be dropped, in the field's declared
	 * `options` order. `saai_glossary` must be dropped too — it's not one of
	 * the field's offered choices (Autolinker::process() always bails out
	 * for a saai_glossary post itself, so offering it would be a no-op
	 * checkbox).
	 */
	public function test_sanitize_filters_unknown_post_types() {
		$sanitized = $this->settings->sanitize(
			array( 'autolink_post_types' => array( 'saai_faq', 'not-a-real-post-type', 'post', 'saai_glossary' ) )
		);

		$this->assertSame( array( 'post', 'saai_faq' ), $sanitized['autolink_post_types'] );
	}

	/**
	 * A non-numeric or zero max-links value must fall back to the default
	 * rather than disabling auto-linking outright.
	 */
	public function test_sanitize_falls_back_to_default_max_links_for_invalid_input() {
		$sanitized = $this->settings->sanitize( array( 'autolink_max_links' => 'not-a-number' ) );

		$this->assertSame( 20, $sanitized['autolink_max_links'] );

		$sanitized = $this->settings->sanitize( array( 'autolink_max_links' => '5' ) );

		$this->assertSame( 5, $sanitized['autolink_max_links'] );
	}

	/**
	 * Duplicate slugs must be rejected in favor of the previously stored
	 * values, with a settings error recorded for the admin.
	 */
	public function test_sanitize_rejects_duplicate_slugs() {
		$sanitized = $this->settings->sanitize(
			array(
				'slug_kb'  => 'same-slug',
				'slug_faq' => 'same-slug',
			)
		);

		$this->assertSame( 'kb', $sanitized['slug_kb'] );
		$this->assertSame( 'faq', $sanitized['slug_faq'] );

		$errors = get_settings_errors( \SAAI\Knowledge\Settings::OPTION_KEY );
		$this->assertNotEmpty( $errors );
	}

	/**
	 * A real slug change must flag a deferred rewrite flush; an unrelated
	 * field change must not.
	 */
	public function test_sanitize_flags_deferred_flush_only_on_slug_change() {
		$this->settings->sanitize( array( 'structured_data' => '1' ) );
		$this->assertFalse( get_option( 'saai_flush_rewrite_rules' ) );

		$this->settings->sanitize( array( 'slug_kb' => 'articles' ) );
		$this->assertNotFalse( get_option( 'saai_flush_rewrite_rules' ) );
	}

	/**
	 * A slug_glossary change must bump saai_dict_generation, invalidating
	 * Autolinker's cached dictionary (its entries embed get_permalink(),
	 * which changes when the slug does). An unrelated slug change must not.
	 */
	public function test_sanitize_bumps_dictionary_generation_only_on_glossary_slug_change() {
		update_option( 'saai_dict_generation', 5 );

		$this->settings->sanitize( array( 'slug_kb' => 'articles' ) );
		$this->assertSame( 5, (int) get_option( 'saai_dict_generation' ) );

		$this->settings->sanitize( array( 'slug_glossary' => 'dictionary' ) );
		$this->assertSame( 6, (int) get_option( 'saai_dict_generation' ) );
	}

	/**
	 * A field a `saai_settings_sections` consumer (e.g. the paid add-on)
	 * declares must actually be persisted — including its own `sanitize`
	 * callable — and must survive a later save that doesn't include it in
	 * $value, instead of being dropped by a fixed, built-in-only key list.
	 */
	public function test_sanitize_persists_third_party_section_fields() {
		$add_default = static function ( array $defaults ): array {
			$defaults['saai_test_field'] = 'built-in default';
			return $defaults;
		};
		$add_section = static function ( array $sections ): array {
			$sections['test'] = array(
				'title'  => 'Test',
				'fields' => array(
					'saai_test_field' => array(
						'type'     => 'text',
						'label'    => 'Test field',
						'sanitize' => static function ( $raw, $fallback ) {
							return is_string( $raw ) ? 'sanitized:' . $raw : $fallback;
						},
					),
				),
			);
			return $sections;
		};

		add_filter( 'saai_default_settings', $add_default );
		add_filter( 'saai_settings_sections', $add_section );

		try {
			$sanitized = $this->settings->sanitize( array( 'saai_test_field' => 'raw value' ) );
			$this->assertSame( 'sanitized:raw value', $sanitized['saai_test_field'] );

			update_option( 'saai_knowledge_settings', $sanitized );

			// A later save that doesn't include this field at all (e.g. a
			// separate submission of just the built-in fields) must not
			// reset it back to the default.
			$sanitized_again = $this->settings->sanitize( array( 'structured_data' => '1' ) );
			$this->assertSame( 'sanitized:raw value', $sanitized_again['saai_test_field'] );
		} finally {
			remove_filter( 'saai_default_settings', $add_default );
			remove_filter( 'saai_settings_sections', $add_section );
		}
	}

	/**
	 * Docs/DESIGN-HOOKS-API.md section 3.5 documents the
	 * `saai_settings_sections` field shape as a numerically indexed list
	 * (`'fields' => field[]`) where each field carries its own `id` — not
	 * the associative `'field_id' => array(...)` form this class's own
	 * built-in fields use. A field declared that way must be resolved by
	 * its `id` and persisted, not skipped because the list index (0) isn't
	 * a usable option key.
	 */
	public function test_sanitize_persists_list_shaped_fields_with_an_id_key() {
		$add_section = static function ( array $sections ): array {
			$sections['woo'] = array(
				'title'  => 'WooCommerce',
				'fields' => array(
					array(
						'id'       => 'wc_insert',
						'type'     => 'checkbox',
						'label'    => 'Insert into product pages',
						'sanitize' => static function ( $raw ) {
							return ! empty( $raw );
						},
					),
				),
			);
			return $sections;
		};

		add_filter( 'saai_settings_sections', $add_section );

		try {
			$sanitized = $this->settings->sanitize( array( 'wc_insert' => '1' ) );
			$this->assertArrayHasKey( 'wc_insert', $sanitized );
			$this->assertTrue( $sanitized['wc_insert'] );
		} finally {
			remove_filter( 'saai_settings_sections', $add_section );
		}
	}

	/**
	 * A field's own `default` (per the documented field shape) must be
	 * reflected in the rendered current value even when the consumer didn't
	 * also duplicate it via `saai_default_settings` — and even when nothing
	 * has been saved yet. render_field() takes the field definition directly
	 * from its $args (as add_settings_field() would pass it), so this needs
	 * no `saai_settings_sections` filter to exercise the code path.
	 */
	public function test_render_field_uses_the_fields_own_default() {
		ob_start();
		$this->settings->render_field(
			array(
				'field_id' => 'wc_insert',
				'field'    => array(
					'type'           => 'checkbox',
					'checkbox_label' => 'Enabled',
					'default'        => true,
				),
			)
		);
		$html = ob_get_clean();

		$this->assertStringContainsString( 'checked=', $html );
	}

	/**
	 * Filter_default_option() — registered unconditionally in register(),
	 * unlike register_option() (admin-only; see its docblock) — must make a
	 * plain get_option() reflect a `saai_default_settings` customization
	 * even when nothing has ever been saved, not just the admin settings
	 * form's pre-fill. Without it, every front-end consumer
	 * (Post_Types::slug(), Breadcrumbs, Faq_List, ...) calling get_option()
	 * directly would ignore the filtered default until an admin saved the
	 * page once.
	 */
	public function test_filter_default_option_reflects_filtered_defaults() {
		$override        = static function ( array $defaults ): array {
			$defaults['structured_data'] = false;
			return $defaults;
		};
		$filter_callback = array( $this->settings, 'filter_default_option' );

		add_filter( 'saai_default_settings', $override );
		// register() normally adds this; added directly here to test it in
		// isolation without exercising the rest of register()'s admin-only
		// side effects.
		add_filter( 'default_option_saai_knowledge_settings', $filter_callback, 10, 3 );
		delete_option( 'saai_knowledge_settings' );

		try {
			$value = get_option( 'saai_knowledge_settings' );
			$this->assertIsArray( $value );
			$this->assertFalse( $value['structured_data'] );
		} finally {
			remove_filter( 'saai_default_settings', $override );
			remove_filter( 'default_option_saai_knowledge_settings', $filter_callback, 10 );
		}
	}

	/**
	 * A caller that passes its own explicit fallback to get_option() must
	 * get it back unchanged when the option is unset — matching how
	 * WordPress's own register_setting() default handling behaves — rather
	 * than always being overridden by this plugin's defaults.
	 */
	public function test_filter_default_option_respects_an_explicit_caller_default() {
		$filter_callback = array( $this->settings, 'filter_default_option' );

		add_filter( 'default_option_saai_knowledge_settings', $filter_callback, 10, 3 );
		delete_option( 'saai_knowledge_settings' );

		try {
			$sentinel = 'caller-supplied-default';
			$this->assertSame( $sentinel, get_option( 'saai_knowledge_settings', $sentinel ) );
		} finally {
			remove_filter( 'default_option_saai_knowledge_settings', $filter_callback, 10 );
		}
	}

	/**
	 * A field's `sanitize` callable declared per the "Settings API
	 * compliant" wording in docs/DESIGN-HOOKS-API.md may be a plain
	 * 1-argument callback — including a PHP built-in like `boolval` — which
	 * would fatal with ArgumentCountError if always called with the 2
	 * arguments this class's own built-in fields use.
	 */
	public function test_sanitize_supports_a_one_argument_settings_api_sanitizer() {
		$add_section = static function ( array $sections ): array {
			$sections['woo'] = array(
				'title'  => 'WooCommerce',
				'fields' => array(
					'wc_insert' => array(
						'type'     => 'checkbox',
						'label'    => 'Insert into product pages',
						'sanitize' => 'boolval',
					),
				),
			);
			return $sections;
		};

		add_filter( 'saai_settings_sections', $add_section );

		try {
			$sanitized = $this->settings->sanitize( array( 'wc_insert' => '1' ) );
			$this->assertTrue( $sanitized['wc_insert'] );
		} finally {
			remove_filter( 'saai_settings_sections', $add_section );
		}
	}

	/**
	 * The maybe_flush_rewrite_rules() flag should be consumed exactly once.
	 */
	public function test_maybe_flush_rewrite_rules_clears_the_flag() {
		update_option( 'saai_flush_rewrite_rules', 1 );

		$this->settings->maybe_flush_rewrite_rules();

		$this->assertFalse( get_option( 'saai_flush_rewrite_rules' ) );
	}

	/**
	 * With no value ever explicitly saved, get_option() itself now always
	 * resolves to Settings' defaults (filter_default_option(), the thread-2
	 * fix — see its test), so the saai_autolink_post_types filter no longer
	 * "passes through" the incoming value unmodified: it returns Settings'
	 * own 'autolink_post_types' default, which (absent a
	 * saai_default_settings customization) happens to be identical to
	 * Autolinker's own hardcoded default.
	 */
	public function test_filter_autolink_post_types_returns_the_default_when_unset() {
		$result = $this->settings->filter_autolink_post_types( array( 'unrelated-marker' ) );

		$this->assertSame( array( 'post', 'page', 'saai_kb', 'saai_faq' ), $result );
	}

	/**
	 * Once saved, the configured list (including an intentionally empty one
	 * that turns auto-linking off) must override the incoming default.
	 */
	public function test_filter_autolink_post_types_uses_the_saved_value() {
		update_option( 'saai_knowledge_settings', array( 'autolink_post_types' => array( 'saai_kb' ) ) );

		$this->assertSame( array( 'saai_kb' ), $this->settings->filter_autolink_post_types( array( 'post', 'page' ) ) );

		update_option( 'saai_knowledge_settings', array( 'autolink_post_types' => array() ) );

		$this->assertSame( array(), $this->settings->filter_autolink_post_types( array( 'post', 'page' ) ) );
	}

	/**
	 * Post_Types::register_post_types() must read the configured slug for
	 * saai_kb, falling back to "kb" when unset (covered implicitly by every
	 * other test file that registers the post types with no option saved).
	 */
	public function test_post_type_rewrite_slug_reads_the_settings_option() {
		update_option( 'saai_knowledge_settings', array( 'slug_kb' => 'articles' ) );

		try {
			( new \SAAI\Knowledge\Post_Types() )->register_post_types();

			$object = get_post_type_object( 'saai_kb' );
			$this->assertSame( 'articles', $object->rewrite['slug'] );
		} finally {
			// Restore the default registration for the rest of this test run,
			// even on assertion failure: register_post_type()'s effect is a
			// process-global PHP registry, not DB state, so it survives past
			// this test's transaction rollback and would otherwise leak into
			// every later test in the same PHPUnit process.
			delete_option( 'saai_knowledge_settings' );
			( new \SAAI\Knowledge\Post_Types() )->register_post_types();
		}
	}

	/**
	 * Docs/DESIGN.md section 5 consolidates the 3 CPTs under the "SAAI
	 * Knowledge" top-level settings menu rather than each getting its own.
	 */
	public function test_post_types_nest_under_the_settings_menu() {
		foreach ( array( 'saai_faq', 'saai_kb', 'saai_glossary' ) as $post_type ) {
			$object = get_post_type_object( $post_type );
			$this->assertSame( \SAAI\Knowledge\Settings::PAGE_SLUG, $object->show_in_menu );
		}
	}

	/**
	 * Wp-admin/menu-header.php always points the top-level menu link at
	 * `$submenu[ $parent_slug ][0]`. wp-admin/menu.php inserts the CPT
	 * submenu items (see test_post_types_nest_under_the_settings_menu())
	 * *before* the `admin_menu` action — and thus before register_menu()
	 * itself — runs, so register_menu() must reorder $submenu after adding
	 * its own entry, not just append it, or the top-level "SAAI Knowledge"
	 * link would silently become "All FAQs" instead of the settings page.
	 */
	public function test_register_menu_places_settings_first_in_submenu() {
		global $submenu;

		$slug          = \SAAI\Knowledge\Settings::PAGE_SLUG;
		$previous_sub  = $submenu[ $slug ] ?? null;
		$previous_user = get_current_user_id();

		// add_menu_page()/add_submenu_page() both no-op (returning false)
		// for a user lacking the target capability, so this needs a real
		// administrator, not the CLI test runner's default logged-out user.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		// Simulate wp-admin/menu.php having already inserted a CPT's entry
		// ahead of this method running.
		$submenu[ $slug ] = array(
			array( 'All FAQs', 'edit_posts', 'edit.php?post_type=saai_faq', 'FAQs' ),
		);

		try {
			$this->settings->register_menu();

			$this->assertSame( $slug, $submenu[ $slug ][0][2] );
		} finally {
			if ( null === $previous_sub ) {
				unset( $submenu[ $slug ] );
			} else {
				$submenu[ $slug ] = $previous_sub;
			}

			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * Core checks access to the nested post type lists (`edit.php?post_type=…`)
	 * against the top-level entry's capability, so that entry needs
	 * `edit_posts`, or editors and authors are refused every list. The
	 * settings page itself stays `manage_options`: an editor gets it recorded
	 * as inaccessible, which makes core refuse admin.php?page=<slug>, and
	 * render_page() is hooked only for administrators — a callback on the
	 * top-level entry would hook it for editors too, and core would then
	 * load it for them through edit.php?page=<slug>.
	 */
	public function test_register_menu_gates_only_the_settings_page_on_manage_options() {
		global $menu, $submenu, $_wp_submenu_nopriv;

		$slug          = \SAAI\Knowledge\Settings::PAGE_SLUG;
		$previous_menu = $menu;
		$previous_sub  = $submenu;
		$previous_priv = $_wp_submenu_nopriv;
		$previous_user = get_current_user_id();
		$page_hook     = 'toplevel_page_' . $slug;
		// A clone: remove_all_actions() empties the WP_Hook object in place.
		$previous_hook  = isset( $GLOBALS['wp_filter'][ $page_hook ] ) ? clone $GLOBALS['wp_filter'][ $page_hook ] : null;
		$render_page    = array( $this->settings, 'render_page' );
		$top_level_caps = static function () use ( $slug ) {
			$caps = array();

			foreach ( (array) $GLOBALS['menu'] as $item ) {
				if ( $slug === $item[2] ) {
					$caps[] = $item[1];
				}
			}

			return $caps;
		};

		try {
			wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
			$menu    = array();
			$submenu = array();
			remove_all_actions( $page_hook );

			$this->settings->register_menu();

			$this->assertSame( array( 'edit_posts' ), $top_level_caps() );
			$this->assertSame( $slug, $submenu[ $slug ][0][2] );
			$this->assertSame( 'manage_options', $submenu[ $slug ][0][1] );
			$this->assertSame( 10, has_action( $page_hook, $render_page ) );

			wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
			$menu               = array();
			$submenu            = array();
			$_wp_submenu_nopriv = array();
			remove_all_actions( $page_hook );

			$this->settings->register_menu();

			$this->assertSame( array( 'edit_posts' ), $top_level_caps() );
			$this->assertArrayNotHasKey( $slug, $submenu );
			$this->assertTrue( $_wp_submenu_nopriv[ $slug ][ $slug ] );
			$this->assertFalse( has_action( $page_hook ) );
		} finally {
			$menu               = $previous_menu;
			$submenu            = $previous_sub;
			$_wp_submenu_nopriv = $previous_priv;

			if ( null === $previous_hook ) {
				unset( $GLOBALS['wp_filter'][ $page_hook ] );
			} else {
				$GLOBALS['wp_filter'][ $page_hook ] = $previous_hook;
			}

			wp_set_current_user( $previous_user );
		}
	}

	/**
	 * The uninstall script must leave all data in place when the setting is off.
	 */
	public function test_uninstall_leaves_data_when_disabled() {
		$faq_id = self::factory()->post->create( array( 'post_type' => 'saai_faq' ) );

		update_option( 'saai_knowledge_settings', array( 'delete_data_on_uninstall' => false ) );

		$this->run_uninstall();

		$this->assertInstanceOf( \WP_Post::class, get_post( $faq_id ) );
	}

	/**
	 * The uninstall script must delete content post types, saai_category/
	 * saai_tag terms, and the plugin's options when the setting is on.
	 */
	public function test_uninstall_deletes_data_when_enabled() {
		$faq_id  = self::factory()->post->create( array( 'post_type' => 'saai_faq' ) );
		$kb_id   = self::factory()->post->create( array( 'post_type' => 'saai_kb' ) );
		$term_id = self::factory()->term->create( array( 'taxonomy' => 'saai_category' ) );

		update_option( 'saai_knowledge_settings', array( 'delete_data_on_uninstall' => true ) );
		// Plugin::maybe_flush_rewrite_rules_on_upgrade() creates this row on
		// its own, outside of the settings screen — uninstall must not leave
		// it behind either (Codex review).
		update_option( 'saai_knowledge_version', SAAI_KNOWLEDGE_VERSION );

		// Written by Locale_Cache each time one of the cached lists changes.
		$generation_options = array( 'saai_llms_index_generation', 'saai_glossary_index_generation', 'saai_kb_sidebar_tree_generation' );

		( new \SAAI\Knowledge\Llms_Index() )->flush_cache();
		( new \SAAI\Knowledge\Glossary_Index() )->flush_cache();
		( new \SAAI\Knowledge\Sidebar_Tree() )->flush_cache();

		foreach ( $generation_options as $option ) {
			$this->assertNotEmpty( get_option( $option ), "setup: $option" );
		}

		$this->run_uninstall();

		$this->assertNull( get_post( $faq_id ) );
		$this->assertNull( get_post( $kb_id ) );
		$this->assertNull( get_term( $term_id, 'saai_category' ) );

		// A plain get_option() can't tell "row deleted" apart from "row never
		// existed" once filter_default_option() is active (it always resolves
		// to Settings' defaults() rather than false) — pass an explicit
		// sentinel default instead, which filter_default_option() returns
		// unchanged (see test_filter_default_option_respects_an_explicit_caller_default()).
		$sentinel = 'saai-option-should-not-exist';
		$this->assertSame( $sentinel, get_option( 'saai_knowledge_settings', $sentinel ) );
		$this->assertSame( $sentinel, get_option( 'saai_knowledge_version', $sentinel ) );

		foreach ( $generation_options as $option ) {
			$this->assertSame( $sentinel, get_option( $option, $sentinel ), $option );
		}
	}

	/**
	 * `post_status => 'any'` excludes 'trash' (WordPress core registers it
	 * exclude_from_search), so a trashed FAQ must still be deleted.
	 */
	public function test_uninstall_deletes_trashed_posts_when_enabled() {
		$faq_id = self::factory()->post->create( array( 'post_type' => 'saai_faq' ) );
		wp_trash_post( $faq_id );
		$this->assertSame( 'trash', get_post_status( $faq_id ) );

		update_option( 'saai_knowledge_settings', array( 'delete_data_on_uninstall' => true ) );

		$this->run_uninstall();

		$this->assertNull( get_post( $faq_id ) );
	}

	/**
	 * The export log's table and its two options go with the rest of the
	 * data. The table name is written out in uninstall.php, which runs
	 * without the plugin's classes: this is what ties it to Export_Log.
	 */
	public function test_uninstall_drops_the_export_log_when_enabled() {
		update_option( 'saai_knowledge_settings', array( 'delete_data_on_uninstall' => true ) );
		update_option( \SAAI\Knowledge\Export_Log::SCHEMA_OPTION, '1' );
		update_option( \SAAI\Knowledge\Export_Log::SINCE_OPTION, '2026-01-01 00:00:00' );

		$drops = $this->drops_during_uninstall();

		$this->assertSame( array( 'DROP TABLE IF EXISTS `' . \SAAI\Knowledge\Export_Log::table_name() . '`' ), $drops );
		$this->assertFalse( get_option( \SAAI\Knowledge\Export_Log::SCHEMA_OPTION ) );
		$this->assertFalse( get_option( \SAAI\Knowledge\Export_Log::SINCE_OPTION ) );
	}

	/**
	 * With the setting off, the log stays like everything else.
	 */
	public function test_uninstall_keeps_the_export_log_when_disabled() {
		update_option( 'saai_knowledge_settings', array( 'delete_data_on_uninstall' => false ) );
		update_option( \SAAI\Knowledge\Export_Log::SCHEMA_OPTION, '1' );
		update_option( \SAAI\Knowledge\Export_Log::SINCE_OPTION, '2026-01-01 00:00:00' );

		$this->assertSame( array(), $this->drops_during_uninstall() );
		$this->assertSame( '1', get_option( \SAAI\Knowledge\Export_Log::SCHEMA_OPTION ) );
		$this->assertSame( '2026-01-01 00:00:00', get_option( \SAAI\Knowledge\Export_Log::SINCE_OPTION ) );
	}

	/**
	 * Runs the uninstall script and returns the DROP statements it issued,
	 * as written: WP_UnitTestCase rewrites them to DROP TEMPORARY TABLE
	 * afterwards, so the real table is still there for the next test.
	 *
	 * @return string[]
	 */
	private function drops_during_uninstall(): array {
		$drops   = array();
		$capture = static function ( $sql ) use ( &$drops ) {
			if ( 0 === stripos( ltrim( (string) $sql ), 'DROP' ) ) {
				$drops[] = trim( (string) $sql );
			}

			return $sql;
		};

		// Before the test case's own callback on this filter (priority 10).
		add_filter( 'query', $capture, 1 );

		try {
			$this->run_uninstall();
		} finally {
			remove_filter( 'query', $capture, 1 );
		}

		return $drops;
	}

	/**
	 * Requires uninstall.php the way WordPress's own uninstall handler does.
	 */
	private function run_uninstall(): void {
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', true );
		}

		require dirname( __DIR__ ) . '/uninstall.php';
	}
}
