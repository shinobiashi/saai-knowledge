<?php
/**
 * Tests for the Glossary_Term service (DefinedTerm JSON-LD and the
 * saai_glossary_after_definition insertion point).
 *
 * @package SAAI\Knowledge
 */

use SAAI\Knowledge\Glossary_Term;

/**
 * Class Test_Glossary_Term.
 */
class Test_Glossary_Term extends WP_UnitTestCase {

	/**
	 * Service under test.
	 *
	 * @var Glossary_Term
	 */
	private $glossary_term;

	/**
	 * Sets up the service under test.
	 */
	public function set_up() {
		parent::set_up();

		$this->glossary_term = new Glossary_Term();
		Glossary_Term::reset_state();
	}

	/**
	 * Creates a published glossary entry.
	 *
	 * @param array<string, mixed> $args Overrides for the post factory.
	 * @return \WP_Post
	 */
	private function create_term( array $args = array() ): \WP_Post {
		return self::factory()->post->create_and_get(
			array_merge(
				array(
					'post_type'   => 'saai_glossary',
					'post_status' => 'publish',
				),
				$args
			)
		);
	}

	/**
	 * The DefinedTerm schema should carry the term's name, description, URL,
	 * and the glossary archive as inDefinedTermSet.
	 */
	public function test_json_ld_builds_defined_term_schema() {
		$post = $this->create_term(
			array(
				'post_title'   => 'API',
				'post_excerpt' => 'Application Programming Interface.',
			)
		);

		$schema = $this->glossary_term->json_ld( $post );

		$this->assertSame( 'https://schema.org', $schema['@context'] );
		$this->assertSame( 'DefinedTerm', $schema['@type'] );
		$this->assertSame( 'API', $schema['name'] );
		$this->assertSame( 'Application Programming Interface.', $schema['description'] );
		$this->assertSame( get_permalink( $post ), $schema['url'] );
		$this->assertSame( get_post_type_archive_link( 'saai_glossary' ), $schema['inDefinedTermSet'] );
	}

	/**
	 * Without an excerpt, the description should fall back to the trimmed,
	 * tag-stripped definition body.
	 */
	public function test_json_ld_description_falls_back_to_trimmed_content() {
		$post = $this->create_term(
			array(
				'post_title'   => 'Widget',
				// The post factory fills in a default excerpt unless told
				// otherwise; this test exercises the no-excerpt fallback.
				'post_excerpt' => '',
				'post_content' => '<p>A small reusable UI component.</p>',
			)
		);

		$schema = $this->glossary_term->json_ld( $post );

		$this->assertSame( 'A small reusable UI component.', $schema['description'] );
	}

	/**
	 * Where the site language counts characters, as `ja` does, the
	 * description still keeps whole English words rather than core's 55
	 * characters (Issue #56; the trimming itself is covered in
	 * test-plain-excerpt.php).
	 */
	public function test_json_ld_description_keeps_whole_words_when_the_locale_counts_characters() {
		global $wp_locale;

		$sentence = 'A second verification step, in addition to your password, that confirms it is really you signing in.';
		$post     = $this->create_term(
			array(
				'post_title'   => 'Two-factor authentication',
				'post_excerpt' => '',
				'post_content' => '<p>' . $sentence . '</p>',
			)
		);

		$previous                   = $wp_locale->word_count_type;
		$wp_locale->word_count_type = 'characters_including_spaces';

		try {
			$schema = $this->glossary_term->json_ld( $post );
		} finally {
			$wp_locale->word_count_type = $previous;
		}

		$this->assertSame( $sentence, $schema['description'] );
	}

	/**
	 * HTML character references produced by the_title filters (& → &#038;)
	 * should be decoded to plain text in the name — JSON-LD contents are
	 * never HTML-entity-decoded by consumers.
	 */
	public function test_json_ld_decodes_html_entities_in_name() {
		$post = $this->create_term( array( 'post_title' => 'Q & A' ) );

		$schema = $this->glossary_term->json_ld( $post );

		$this->assertSame( 'Q & A', $schema['name'] );
	}

	/**
	 * The saai_structured_data filter should receive the defined-term type
	 * and be able to replace the schema; a non-array return should be
	 * ignored.
	 */
	public function test_json_ld_applies_structured_data_filter() {
		$post = $this->create_term( array( 'post_title' => 'Term' ) );

		$received_type = null;
		$filter        = function ( $schema, $schema_type ) use ( &$received_type ) {
			$received_type     = $schema_type;
			$schema['@custom'] = true;

			return $schema;
		};

		add_filter( 'saai_structured_data', $filter, 10, 2 );

		try {
			$schema = $this->glossary_term->json_ld( $post );
		} finally {
			remove_filter( 'saai_structured_data', $filter, 10 );
		}

		$this->assertSame( 'defined-term', $received_type );
		$this->assertTrue( $schema['@custom'] );

		add_filter( 'saai_structured_data', '__return_false' );

		try {
			$schema = $this->glossary_term->json_ld( $post );
		} finally {
			remove_filter( 'saai_structured_data', '__return_false' );
		}

		$this->assertSame( 'DefinedTerm', $schema['@type'] );
	}

	/**
	 * A saai_structured_data callback gets the description that
	 * saai_glossary_excerpt returned, and has the last word. An emptied
	 * description keeps its key, so such a callback can read it.
	 */
	public function test_json_ld_description_goes_through_the_excerpt_filter_first() {
		$post = $this->create_term( array( 'post_excerpt' => 'Stored.' ) );
		$seen = array();

		add_filter(
			'saai_structured_data',
			static function ( $schema ) use ( &$seen ) {
				$seen[]                = $schema['description'];
				$schema['description'] = 'Final.';

				return $schema;
			}
		);

		foreach ( array( 'Teaser.', '' ) as $answer ) {
			$callback = static function () use ( $answer ) {
				return $answer;
			};

			add_filter( 'saai_glossary_excerpt', $callback );
			$schema = ( new \SAAI\Knowledge\Glossary_Term() )->json_ld( $post );
			remove_filter( 'saai_glossary_excerpt', $callback );

			$this->assertSame( 'Final.', $schema['description'] );
		}

		$this->assertSame( array( 'Teaser.', '' ), $seen );
	}

	/**
	 * Structured data output should default to enabled and honor the
	 * settings option.
	 */
	public function test_structured_data_enabled_reads_settings() {
		$this->assertTrue( $this->glossary_term->structured_data_enabled() );

		update_option( 'saai_knowledge_settings', array( 'structured_data' => false ) );
		$this->assertFalse( $this->glossary_term->structured_data_enabled() );

		update_option( 'saai_knowledge_settings', array( 'structured_data' => true ) );
		$this->assertTrue( $this->glossary_term->structured_data_enabled() );
	}

	/**
	 * Renders a term's content through the real Loop (the_post()/the_content())
	 * so append_after_definition_hook()'s in_the_loop()/queried-post guards
	 * run exactly as they would on the front end.
	 *
	 * @return string The rendered content.
	 */
	private function render_content_in_the_loop(): string {
		$content = '';

		while ( have_posts() ) {
			the_post();
			$content .= get_the_content();
			// get_the_content() alone doesn't run the_content filters; apply()
			// them the same way the_content() would, through the real Loop.
			$content = apply_filters( 'the_content', $content );
		}

		return $content;
	}

	/**
	 * Viewing a glossary term should fire saai_glossary_after_definition
	 * exactly once, after the definition body, with the term post.
	 */
	public function test_append_after_definition_hook_fires_once_on_singular_view() {
		$post = $this->create_term(
			array(
				'post_title'   => 'Term',
				'post_content' => 'Definition body.',
			)
		);

		$this->go_to( get_permalink( $post ) );

		$received = array();
		$callback = function ( $hooked_post ) use ( &$received ) {
			$received[] = $hooked_post;
		};
		add_action( 'saai_glossary_after_definition', $callback );

		try {
			$content = $this->render_content_in_the_loop();
		} finally {
			remove_action( 'saai_glossary_after_definition', $callback );
		}

		$this->assertCount( 1, $received );
		$this->assertSame( $post->ID, $received[0]->ID );
		$this->assertStringContainsString( 'Definition body.', $content );
	}

	/**
	 * A definition saved as "&lt;!--&lt;script&gt;" (what the block editor
	 * stores for the typed text) reaches the description decoded, and must
	 * not leave the script tag unclosed (Issue #90; see the Faq_Question
	 * test of the same name).
	 */
	public function test_output_structured_data_escapes_angle_brackets() {
		$post = $this->create_term(
			array(
				'post_title'   => 'Comment',
				'post_excerpt' => 'Starts with &lt;!--&lt;script&gt; here.',
			)
		);

		$this->go_to( get_permalink( $post ) );

		ob_start();
		$this->glossary_term->output_structured_data();
		$output = ob_get_clean();

		$this->assertSame( 1, preg_match( '#<script type="application/ld\+json">(.*)</script>#s', $output, $matches ) );
		$this->assertStringNotContainsString( '<', $matches[1] );
		$this->assertStringNotContainsString( '>', $matches[1] );

		$schema = json_decode( $matches[1], true );
		$this->assertSame( 'Starts with <!--<script> here.', $schema['description'] );
	}

	/**
	 * An unauthenticated visitor to a password-protected term must not be
	 * able to read its definition out of the page source via JSON-LD.
	 */
	public function test_output_structured_data_skips_password_protected_terms() {
		$post = $this->create_term(
			array(
				'post_title'    => 'Secret',
				'post_excerpt'  => 'Secret definition.',
				'post_password' => 'secret',
			)
		);

		$this->go_to( get_permalink( $post ) );

		ob_start();
		$this->glossary_term->output_structured_data();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * A definition can contain other terms' excerpts (the add-on's
	 * product-glossary block), and a saai_glossary_excerpt callback may run
	 * those terms' bodies through `the_content`. That inner pass must not
	 * use up the page's one firing.
	 */
	public function test_append_after_definition_hook_ignores_a_glossary_excerpt_callback_applying_the_content() {
		$other = $this->create_term( array( 'post_content' => 'The other body.' ) );
		$post  = $this->create_term( array( 'post_content' => 'Definition with [saai_test_excerpt].' ) );

		add_shortcode(
			'saai_test_excerpt',
			static function () use ( $other ) {
				return '(' . apply_filters( 'saai_glossary_excerpt', '', $other ) . ')';
			}
		);
		add_filter(
			'saai_glossary_excerpt',
			static function ( $excerpt, $term ) {
				return trim( wp_strip_all_tags( apply_filters( 'the_content', $term->post_content ) ) );
			},
			10,
			2
		);
		add_action(
			'saai_glossary_after_definition',
			static function () {
				echo '[AFTER]';
			}
		);

		$this->go_to( get_permalink( $post ) );

		try {
			$content = $this->render_content_in_the_loop();
		} finally {
			remove_shortcode( 'saai_test_excerpt' );
		}

		$this->assertStringContainsString( 'Definition with (The other body.).', $content );
		$this->assertStringEndsWith( '[AFTER]', $content );
	}

	/**
	 * The hook must not fire for a password-protected term either — an
	 * add-on's callback (e.g. echoing linked products) must not print right
	 * after the password form for an unauthenticated visitor.
	 */
	public function test_append_after_definition_hook_does_not_fire_for_password_protected_terms() {
		$post = $this->create_term(
			array(
				'post_title'    => 'Secret',
				'post_content'  => 'Definition body.',
				'post_password' => 'secret',
			)
		);

		$this->go_to( get_permalink( $post ) );

		$fired    = false;
		$callback = function () use ( &$fired ) {
			$fired = true;
		};
		add_action( 'saai_glossary_after_definition', $callback );

		try {
			$content = $this->render_content_in_the_loop();
		} finally {
			remove_action( 'saai_glossary_after_definition', $callback );
		}

		$this->assertFalse( $fired );
		$this->assertStringNotContainsString( 'Definition body.', $content );
	}

	/**
	 * The hook must not fire for singular views of unrelated post types.
	 */
	public function test_append_after_definition_hook_does_not_fire_for_other_post_types() {
		$page_id = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => 'Just a page.',
			)
		);

		$this->go_to( get_permalink( $page_id ) );

		$fired    = false;
		$callback = function () use ( &$fired ) {
			$fired = true;
		};
		add_action( 'saai_glossary_after_definition', $callback );

		try {
			$this->render_content_in_the_loop();
		} finally {
			remove_action( 'saai_glossary_after_definition', $callback );
		}

		$this->assertFalse( $fired );
	}

	/**
	 * A second, unrelated the_content() call outside the main query's Loop
	 * (e.g. an SEO plugin deriving a meta description ahead of the template)
	 * must not consume the one-shot hook before the real render.
	 */
	public function test_append_after_definition_hook_ignores_calls_outside_the_loop() {
		$post = $this->create_term(
			array(
				'post_title'   => 'Term',
				'post_content' => 'Definition body.',
			)
		);

		$this->go_to( get_permalink( $post ) );

		$received = array();
		$callback = function ( $hooked_post ) use ( &$received ) {
			$received[] = $hooked_post;
		};
		add_action( 'saai_glossary_after_definition', $callback );

		try {
			// Simulates a speculative the_content() call before the Loop starts.
			apply_filters( 'the_content', get_post_field( 'post_content', $post ) );

			$this->render_content_in_the_loop();
		} finally {
			remove_action( 'saai_glossary_after_definition', $callback );
		}

		$this->assertCount( 1, $received );
	}

	/**
	 * A block theme's core/post-content render never calls WP_Query::the_post(),
	 * so in_the_loop() stays false throughout and append_after_definition_hook()
	 * alone never fires there — fire_after_definition_hook_for_block_theme()
	 * must cover it instead.
	 */
	public function test_after_definition_hook_fires_for_a_block_theme_rendering_post_content() {
		$post = $this->create_term(
			array(
				'post_title'   => 'Term',
				'post_content' => 'Definition body.',
			)
		);

		$this->go_to( get_permalink( $post ) );
		// render_block()'s postId/postType context comes from the global
		// $post, which real requests only get from the block template
		// canvas's the_post() call before it renders the template content;
		// go_to() alone doesn't set it, so core/post-content would render as
		// the wrong (or no) post without this — same setup as
		// Template_Loader's equivalent KB article test.
		the_post();

		// Glossary_Term::register() is already hooked from the plugin's own
		// normal bootstrap (it's an active plugin for the whole test suite,
		// not something instantiated per-test) — adding a second
		// registration here via a fresh instance would double-fire the
		// hooks, same reasoning as Template_Loader's equivalent KB test.
		$received = array();
		$callback = function ( $hooked_post ) use ( &$received ) {
			$received[] = $hooked_post;
		};
		add_action( 'saai_glossary_after_definition', $callback );

		try {
			$output = do_blocks( '<!-- wp:post-content /-->' );
		} finally {
			remove_action( 'saai_glossary_after_definition', $callback );
		}

		$this->assertCount( 1, $received );
		$this->assertSame( $post->ID, $received[0]->ID );
		$this->assertStringContainsString( 'Definition body.', $output );
	}

	/**
	 * A term's body can hold a Post Content block. When a
	 * saai_glossary_excerpt callback runs that body through `the_content` on
	 * the term's own page, as for the structured data, the block is the
	 * outermost one of the page's own post, but it isn't the page's
	 * definition: the action's output would end up in the description.
	 */
	public function test_after_definition_hook_ignores_post_content_in_a_glossary_excerpt_callback() {
		$post = $this->create_term( array( 'post_content' => 'Definition body.<!-- wp:post-content /-->' ) );

		add_filter(
			'saai_glossary_excerpt',
			static function ( $excerpt, $term ) {
				return trim( wp_strip_all_tags( apply_filters( 'the_content', $term->post_content ) ) );
			},
			10,
			2
		);
		add_action(
			'saai_glossary_after_definition',
			static function () {
				echo '[AFTER]';
			}
		);

		$this->go_to( get_permalink( $post ) );
		the_post();

		$fired = did_action( 'saai_glossary_after_definition' );

		$this->assertStringNotContainsString( '[AFTER]', $this->glossary_term->json_ld( $post )['description'] );
		$this->assertSame( $fired, did_action( 'saai_glossary_after_definition' ) );
		$this->assertStringEndsWith( '[AFTER]', do_blocks( '<!-- wp:post-content /-->' ) );
	}

	/**
	 * The block-theme path must not print an add-on's output right after a
	 * protected term's rendered password form either — same reasoning as
	 * test_append_after_definition_hook_does_not_fire_for_password_protected_terms().
	 */
	public function test_after_definition_hook_does_not_fire_for_password_protected_terms_in_a_block_theme() {
		$post = $this->create_term(
			array(
				'post_title'    => 'Secret',
				'post_content'  => 'Definition body.',
				'post_password' => 'secret',
			)
		);

		$this->go_to( get_permalink( $post ) );
		the_post();

		$fired    = false;
		$callback = function () use ( &$fired ) {
			$fired = true;
		};
		add_action( 'saai_glossary_after_definition', $callback );

		try {
			$output = do_blocks( '<!-- wp:post-content /-->' );
		} finally {
			remove_action( 'saai_glossary_after_definition', $callback );
		}

		$this->assertFalse( $fired );
		$this->assertStringNotContainsString( 'Definition body.', $output );
	}

	/**
	 * A theme or SEO plugin can render a term's core/post-content
	 * speculatively (excerpt generation, metadata analysis) ahead of the
	 * real, visible template pass, and WordPress offers no way to tell the
	 * two apart. That discarded speculative render must not permanently
	 * consume claim_block_definition_slot() and suppress the action for the
	 * actual, visible render that follows — see that method's docblock.
	 */
	public function test_after_definition_hook_for_block_theme_fires_again_after_a_speculative_render() {
		$post = $this->create_term(
			array(
				'post_title'   => 'Term',
				'post_content' => 'Definition body.',
			)
		);

		$this->go_to( get_permalink( $post ) );
		the_post();

		$received = array();
		$callback = function ( $hooked_post ) use ( &$received ) {
			$received[] = $hooked_post;
		};
		add_action( 'saai_glossary_after_definition', $callback );

		try {
			// Simulates a discarded speculative render of the same term
			// (e.g. an SEO plugin deriving an excerpt) ahead of the real,
			// visible template pass.
			do_blocks( '<!-- wp:post-content /-->' );

			$output = do_blocks( '<!-- wp:post-content /-->' );
		} finally {
			remove_action( 'saai_glossary_after_definition', $callback );
		}

		$this->assertCount( 2, $received );
		$this->assertSame( $post->ID, $received[0]->ID );
		$this->assertSame( $post->ID, $received[1]->ID );
		$this->assertStringContainsString( 'Definition body.', $output );
	}
}
