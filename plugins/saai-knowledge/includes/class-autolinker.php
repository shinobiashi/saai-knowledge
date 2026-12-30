<?php
/**
 * Auto-links glossary terms found in post content to their glossary page,
 * per docs/DESIGN-AUTOLINK.md.
 *
 * @package SAAI\Knowledge
 */

namespace SAAI\Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * Detects glossary term mentions in rendered post content and replaces the
 * first occurrence of each with a tooltip-carrying link to the term's
 * glossary page.
 *
 * The public entry point is process(): it is the service docs/DESIGN-HOOKS-API.md
 * section 5 exposes as `$plugin->autolinker()->process()` for the paid add-on
 * to run against non-post content (e.g. a WooCommerce product description).
 * process_content() is the `the_content` callback used for the free version's
 * own post types.
 */
final class Autolinker {

	/**
	 * Option holding the built dictionary, keyed by the revision it was
	 * built for (see dictionary_revision()):
	 * [ 'revision' => string, 'entries' => array ]. autoload: no.
	 *
	 * @var string
	 */
	private const DICTIONARY_OPTION = 'saai_autolink_dict';

	/**
	 * Option holding the dictionary generation number. Bumped whenever a
	 * glossary term is saved, trashed, untrashed, or permanently deleted.
	 *
	 * @var string
	 */
	private const GENERATION_OPTION = 'saai_dict_generation';

	/**
	 * Option flagging that the last dictionary build had to truncate
	 * patterns past the MAX_PATTERNS cap, so an admin notice can be shown.
	 *
	 * @var string
	 */
	private const TRUNCATED_OPTION = 'saai_autolink_dict_truncated';

	/**
	 * Object cache group for the built dictionary and processed content.
	 *
	 * @var string
	 */
	private const CACHE_GROUP = 'saai_autolink';

	/**
	 * Bumped whenever the shape of the value cache_key() is used for
	 * (currently `[ 'html' => string, 'excerpts' => array<int, string> ]`,
	 * see fill_excerpts()) changes.
	 * Folded into the key itself rather than just handled by the is_array()
	 * check in process() so a rolling deploy/rollback behind a shared
	 * persistent object cache can't have old- and new-code requests
	 * fighting over the same key with two different value shapes — each
	 * version simply reads/writes its own key namespace and self-heals
	 * once the deploy finishes, instead of every request in the mixed
	 * window missing the cache.
	 *
	 * @var string
	 */
	private const CACHE_SCHEMA_VERSION = '3';

	/**
	 * Maximum number of match patterns (title + synonyms, across all terms)
	 * the dictionary keeps. Longest patterns win when the cap is exceeded.
	 *
	 * @var int
	 */
	private const MAX_PATTERNS = 2000;

	/**
	 * Default per-post cap on the number of auto-links inserted, used until
	 * the M4 settings screen exists to override it.
	 *
	 * @var int
	 */
	private const DEFAULT_MAX_LINKS = 20;

	/**
	 * Default post types eligible for auto-linking; see docs/DESIGN.md section 4.3.
	 *
	 * @var string[]
	 */
	private const DEFAULT_POST_TYPES = array( 'post', 'page', 'saai_kb', 'saai_faq' );

	/**
	 * Tag names whose rendered text content is never auto-linked: headings
	 * (a term shouldn't link inside its own section title), existing links
	 * (no links inside links), code-ish elements, and interactive controls.
	 * script/style/comment bodies are handled separately, by stashing them
	 * out before the tag/text walk even starts (see stash_raw_blocks()).
	 *
	 * @var string[]
	 */
	private const EXCLUDED_ELEMENTS = array( 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'a', 'code', 'pre', 'kbd', 'samp', 'button' );

	/**
	 * Per-instance memo of normalize_char() results, keyed by the raw
	 * (un-normalized) character. Built lazily; a single request's content
	 * repeats common hiragana/kanji heavily, so this cuts normalizer calls
	 * substantially without needing to persist across requests.
	 *
	 * @var array<string, string>
	 */
	private $char_normalization_cache = array();

	/**
	 * Per-instance memo of compile_groups() results, keyed by a fingerprint
	 * of the dictionary's entry post IDs (see compiled_groups_for()).
	 * Different contexts (e.g. a paid add-on's per-product dictionary) can
	 * be compiled more than once per request, but the same dictionary is
	 * compiled only once.
	 *
	 * @var array<string, array<string, array{regex: string, entry_map: array<string, int>}>>
	 */
	private $compiled_cache = array();

	/**
	 * Whether process() has returned HTML containing at least one term link
	 * during the current request, checked by Tooltip::render() to decide
	 * whether the singleton tooltip element and its script module are
	 * needed. Set from the terms replace_in_html() really linked, collected
	 * on a fresh build and stored alongside the cached HTML for a cache hit —
	 * never derived by inspecting rendered HTML text, so it can't be fooled
	 * by content that merely quotes the anchor markup (e.g. a documentation
	 * example).
	 *
	 * @var bool
	 */
	private $has_rendered_links = false;

	/**
	 * Guards get_cached_dictionary_entries() against reentrant rebuilds.
	 * build_dictionary_entries() calls entry_excerpt(), which calls
	 * get_the_excerpt() for a term with a manual excerpt — and process() is
	 * documented (docs/DESIGN-HOOKS-API.md section 5) as a generic public
	 * entry point third-party code (a `get_the_excerpt` callback, e.g. the
	 * paid add-on) can apply from ANY filter. If it does, that reentrant
	 * process() call reaches dictionary_for_context() while the ORIGINAL
	 * build is still running and hasn't cached/persisted anything yet,
	 * triggering a second full build — which hits the same term again and
	 * recurses without end, exhausting memory. Set for the duration of one
	 * real build; a reentrant call sees it true and returns an empty
	 * dictionary instead of rebuilding, safely short-circuiting the cycle
	 * (that reentrant process() call then has nothing to link against, per
	 * the `! $entries` check below it).
	 *
	 * @var bool
	 */
	private $building_dictionary = false;

	/**
	 * Hooks the auto-link engine into WordPress.
	 */
	public function register(): void {
		add_filter( 'the_content', array( $this, 'process_content' ), 50 );
		add_action( 'save_post_saai_glossary', array( $this, 'handle_glossary_saved' ) );
		add_action( 'deleted_post', array( $this, 'handle_post_deleted' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'render_dictionary_truncated_notice' ) );
	}

	/**
	 * Whether core's wp_trim_excerpt() is presently, actually executing
	 * somewhere in the current call stack. See process()'s own docblock for
	 * why filter-name/priority signals (doing_filter(), current_filter(),
	 * or bracketing `get_the_excerpt` callbacks at priorities either side of
	 * core's own priority-10 one) can't reliably answer this: any of them
	 * can also be true for an entirely different callback that merely
	 * happens to run while `get_the_excerpt`'s filter chain is still in
	 * progress, or at the same priority as wp_trim_excerpt() itself.
	 * Checking for the function BY NAME sidesteps all of that — it can only
	 * be true while wp_trim_excerpt()'s own stack frame genuinely hasn't
	 * returned yet, regardless of what priority anything is registered at or
	 * what order callbacks ran in.
	 *
	 * Only called from behind a `doing_filter( 'get_the_excerpt' )` check
	 * (process()'s own guard): debug_backtrace() isn't free, but the
	 * overwhelming majority of process()/process_content() calls — a normal
	 * page's own `the_content` rendering, with no excerpt anywhere on the
	 * stack — never reach this at all.
	 *
	 * @return bool
	 */
	private function is_inside_wp_trim_excerpt(): bool {
		// DEBUG_BACKTRACE_IGNORE_ARGS: this only needs function names, not
		// the arguments each frame was called with (which can include whole
		// WP_Post objects/large content strings — needless copies here). No
		// depth limit: process()/process_content() are NOT always a fixed,
		// small number of frames below wp_trim_excerpt()'s own
		// apply_filters( 'the_content', ... ) call — a dynamic block deep
		// inside that pass reaches process() through WP_Block::render()'s
		// own recursion for each level of nested inner blocks, which has no
		// fixed depth. A bounded limit here would silently stop "seeing"
		// wp_trim_excerpt() past that depth, letting a discardable excerpt
		// pass get auto-linked (and has_rendered_links() wrongly flip true)
		// exactly like the bug this whole guard exists to prevent.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Not leftover debug code: used at runtime to detect wp_trim_excerpt() on the call stack, see this method's own docblock.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			if ( 'wp_trim_excerpt' === $frame['function'] && ! isset( $frame['class'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The `the_content` callback: auto-links the current post's own content.
	 *
	 * The `wp_trim_excerpt()`-in-progress guard that used to live here (see
	 * process()'s own docblock for what it does and why) now lives in
	 * process() itself instead, since process() is the documented public
	 * entry point (docs/DESIGN-HOOKS-API.md §5) other callers — including a
	 * paid add-on — invoke directly without going through this method, and
	 * they need the same protection this hook's own the_content pass gets.
	 *
	 * @param string $content Rendered post content.
	 * @return string
	 */
	public function process_content( string $content ): string {
		if ( is_admin() || is_feed() || $this->is_rest_request() ) {
			return $content;
		}

		$post = get_post();

		if ( ! $post instanceof \WP_Post ) {
			return $content;
		}

		if ( ! in_array( $post->post_type, $this->target_post_types(), true ) ) {
			return $content;
		}

		return $this->process(
			$content,
			array(
				'post_id'   => $post->ID,
				'post_type' => $post->post_type,
			)
		);
	}

	/**
	 * Runs the auto-link engine against arbitrary HTML.
	 *
	 * Public per docs/DESIGN-HOOKS-API.md section 5 — the paid add-on's only
	 * supported way to apply auto-linking outside the free version's own
	 * post types (e.g. a WooCommerce product description filter).
	 *
	 * Skipped specifically while `wp_trim_excerpt()`'s own internal,
	 * discardable `the_content` pass is running — not any time
	 * `get_the_excerpt()` merely happens to be somewhere on the call stack.
	 * Core hooks wp_trim_excerpt() onto the `get_the_excerpt` filter; when
	 * the post has no manual excerpt, that function applies `the_content` to
	 * the full post content internally just to strip shortcodes/blocks
	 * before `wp_trim_words()` discards all tags, including any term link
	 * this service would insert. Auto-linking that content would set
	 * has_rendered_links() true from links nothing ever renders, causing
	 * Tooltip::render() to needlessly enqueue its module/style/singleton
	 * element on archive/listing pages whose only auto-linkable content is
	 * an automatic excerpt.
	 *
	 * `doing_filter( 'get_the_excerpt' )` alone is NOT a reliable proxy for
	 * that specific pass: get_the_excerpt() also carries a post's MANUAL
	 * excerpt through the same filter, and wp_trim_excerpt() never touches
	 * `the_content` at all when the excerpt is non-empty (it returns the raw
	 * excerpt text as-is, just word-trimmed) — so any OTHER caller invoking
	 * this public entry point on real, displayed manual-excerpt HTML (e.g.
	 * a future `get_the_excerpt` callback, or the paid add-on's own
	 * excerpt-style rendering) while get_the_excerpt() happens to still be
	 * executing further up the call stack would have its genuine autolinking
	 * silently suppressed by a bare `doing_filter( 'get_the_excerpt' )`
	 * check. Nor can `current_filter()`, `doing_filter( 'the_content' )`, or
	 * bracketing `get_the_excerpt` callbacks at priorities either side of
	 * core's own priority-10 wp_trim_excerpt() reliably narrow this further:
	 * every one of those infers wp_trim_excerpt()'s execution from filter
	 * NAMES and PRIORITIES on a stack shared with arbitrary other code, and
	 * each can also be satisfied by some entirely different callback that
	 * merely happens to run while `get_the_excerpt`'s filter chain is still
	 * in progress overall — including another callback registered at the
	 * very same priority 10, since `WP_Hook::apply_filters()` runs
	 * same-priority callbacks in registration order, not just one at a time.
	 *
	 * is_inside_wp_trim_excerpt() sidesteps all of that by checking for
	 * wp_trim_excerpt() BY NAME on the actual call stack instead — see its
	 * own docblock.
	 *
	 * A reentrant call while building_dictionary is true (see its own
	 * comment) is short-circuited HERE, before anything else runs, rather
	 * than only inside get_cached_dictionary_entries() returning an empty
	 * base dictionary: dictionary_for_context() applies the public
	 * `saai_autolink_dictionary` filter to whatever get_cached_dictionary_entries()
	 * returns, and a callback on that filter can replace an empty array
	 * with its own non-empty entries regardless of input. Left unguarded
	 * here, the reentrant call would then genuinely call replace_in_html()
	 * against that filtered dictionary — flipping has_rendered_links() true
	 * from a link that never survives past entry_excerpt()'s own
	 * wp_strip_all_tags() call, causing Tooltip::render() to needlessly
	 * enqueue its module/style/singleton element on a page with no term
	 * link actually rendered anywhere. Skipping process() entirely here
	 * guarantees a reentrant call has zero side effects, independent of
	 * whatever any downstream filter chooses to do.
	 *
	 * Skipped for the same reason inside a saai_glossary_excerpt callback,
	 * whoever applies that filter. A callback that runs a term's body through
	 * `the_content`, to pick up a membership plugin's teaser, gets here with
	 * the page's own post as the current one. The links would be lost, as an
	 * excerpt is plain text, and their excerpts would go through the same
	 * callback: two terms that mention each other would never end.
	 *
	 * @param string               $html    HTML to auto-link.
	 * @param array<string, mixed> $context Context: `post_id` (int, optional) and
	 *                                      `post_type` (string, optional). Passed through
	 *                                      to the saai_autolink_dictionary filter.
	 * @return string
	 */
	public function process( string $html, array $context = array() ): string {
		if (
			'' === $html ||
			$this->building_dictionary ||
			doing_filter( 'saai_glossary_excerpt' ) ||
			( doing_filter( 'get_the_excerpt' ) && $this->is_inside_wp_trim_excerpt() )
		) {
			return $html;
		}

		$post_id = isset( $context['post_id'] ) ? (int) $context['post_id'] : 0;
		$post    = $post_id > 0 ? get_post( $post_id ) : null;

		if ( $post instanceof \WP_Post ) {
			/**
			 * Filters whether auto-linking runs for a given post.
			 *
			 * @since 0.1.0
			 *
			 * @param bool     $enabled Whether auto-linking should run. Default true.
			 * @param \WP_Post $post    The post being rendered.
			 */
			$enabled = apply_filters( 'saai_autolink_enabled', true, $post );

			if ( ! $enabled ) {
				return $html;
			}

			// A term's own glossary page never auto-links to other terms;
			// keeping definitions readable takes priority.
			if ( 'saai_glossary' === $post->post_type ) {
				return $html;
			}

			if ( (bool) get_post_meta( $post->ID, Post_Meta::NO_AUTOLINK, true ) ) {
				return $html;
			}
		}

		// The dictionary is resolved (and the empty-dictionary case returned)
		// BEFORE the render-result cache is even consulted — not reordered
		// to check the cache first, even though that could skip
		// dictionary_for_context() (a get_cached_dictionary_entries() read
		// plus a full sanitize_dictionary_entries() pass) on a hit. That
		// reorder was tried and reverted: saai_autolink_dictionary is a
		// public filter (docs/DESIGN-HOOKS-API.md section 5) documented to
		// vary its returned entries by $context, but it can just as
		// legitimately vary by ANY other request state (is_user_logged_in(),
		// a WooCommerce cart, ...) that a $context-only cache key can never
		// capture. Checking the cache first means whichever request/context
		// happened to populate it first silently wins for every later
		// request/context sharing the same html/post — including one whose
		// own (correctly re-evaluated) dictionary is empty, which must
		// return $html unmodified rather than another call's cached linked
		// result (Codex review, two rounds: folding $context into
		// cache_key() closed the context-only case but not this one, so the
		// ordering itself has to stay dictionary-first).
		$entries = $this->dictionary_for_context( $context );

		if ( $post instanceof \WP_Post ) {
			$current_post_id = $post->ID;
			$entries         = array_values(
				array_filter(
					$entries,
					static function ( array $entry ) use ( $current_post_id ): bool {
						return $entry['post_id'] !== $current_post_id;
					}
				)
			);
		}

		if ( ! $entries ) {
			return $html;
		}

		// $context is still folded into cache_key() (see its own docblock):
		// two calls can share identical $html/$post but legitimately resolve
		// to different non-empty $entries for different $context values,
		// and must not share a cache entry either.
		$cache_key = $this->cache_key( $html, $post, $context );
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( is_array( $cached ) && isset( $cached['html'], $cached['excerpts'] ) && is_string( $cached['html'] ) && is_array( $cached['excerpts'] ) ) {
			$result   = $cached['html'];
			$excerpts = $cached['excerpts'];
		} else {
			$excerpts = array();
			$result   = $this->replace_in_html( $html, $entries, $excerpts );

			wp_cache_set(
				$cache_key,
				array(
					'html'     => $result,
					'excerpts' => $excerpts,
				),
				self::CACHE_GROUP,
				HOUR_IN_SECONDS
			);
		}

		// Single assignment site for both the cache-hit and cache-miss paths
		// above, rather than duplicating the `= true` write in each branch.
		// Never flips a true back to false: has_rendered_links() only needs
		// to know whether ANY call this request produced a link.
		$this->has_rendered_links = $this->has_rendered_links || array() !== $excerpts;

		return $this->fill_excerpts( $result, $excerpts );
	}

	/**
	 * Puts the linked terms' excerpts into the anchors build_anchor() left an
	 * excerpt_token() in.
	 *
	 * Done on every call, after the render-result cache, because the public
	 * saai_glossary_excerpt filter may answer differently per visitor (a
	 * membership plugin showing a teaser to everyone else, say). Neither that
	 * cache nor the dictionary may hold its result: both are shared by every
	 * visitor, and the dictionary has no expiry, so a callback added later
	 * would have no effect until a term is saved.
	 *
	 * @param string             $html     HTML from replace_in_html(), fresh or cached.
	 * @param array<int, string> $excerpts Linked term post ID => its unfiltered plain-text excerpt.
	 * @return string
	 */
	private function fill_excerpts( string $html, array $excerpts ): string {
		if ( ! $excerpts ) {
			return $html;
		}

		// Without a callback there's no need to load the terms' posts.
		if ( has_filter( 'saai_glossary_excerpt' ) ) {
			$excerpts = $this->filter_excerpts( $excerpts );
		}

		$replacements = array();

		foreach ( $excerpts as $post_id => $excerpt ) {
			$replacements[ $this->excerpt_token( $post_id ) ] = esc_attr( $excerpt );
		}

		return strtr( $html, $replacements );
	}

	/**
	 * Applies the saai_glossary_excerpt filter to the linked terms' excerpts.
	 *
	 * Two kinds of entries keep what they have, without the filter being
	 * called. A password-protected term's excerpt is empty (see
	 * entry_excerpt()), and a callback that builds a teaser from the term's
	 * body would bring back what the password protects. And an entry a
	 * saai_autolink_dictionary callback injected may not point to a glossary
	 * term at all, which the filter promises its callbacks.
	 *
	 * @param array<int, string> $excerpts Term post ID => plain-text excerpt.
	 * @return array<int, string>
	 */
	private function filter_excerpts( array $excerpts ): array {
		// One query for all of them rather than one per get_post() below.
		_prime_post_caches( array_keys( $excerpts ), false, false );

		foreach ( $excerpts as $post_id => $excerpt ) {
			$term = get_post( $post_id );

			if ( $term instanceof \WP_Post && 'saai_glossary' === $term->post_type && '' === $term->post_password ) {
				$excerpts[ $post_id ] = Plain_Excerpt::filter( $excerpt, $term );
			}
		}

		return $excerpts;
	}

	/**
	 * The placeholder standing in for a linked term's excerpt until
	 * fill_excerpts() replaces it. Delimited like stash_raw_blocks()'s
	 * placeholders, but never equal to one: those have a digit after "SAAI".
	 *
	 * @param int $post_id The term's post ID.
	 * @return string
	 */
	private function excerpt_token( int $post_id ): string {
		return "\x01SAAIT" . $post_id . "\x02";
	}

	/**
	 * Whether process() has produced at least one term link so far during
	 * the current request. Read by Tooltip::render() to skip the singleton
	 * tooltip element and script module on pages with no auto-links.
	 *
	 * @return bool
	 */
	public function has_rendered_links(): bool {
		return $this->has_rendered_links;
	}

	/**
	 * Bumps the dictionary generation when a glossary term is saved
	 * (created, updated, published, trashed, or untrashed).
	 *
	 * @param int $post_id The saved post's ID.
	 */
	public function handle_glossary_saved( int $post_id ): void {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$this->bump_generation();
	}

	/**
	 * Bumps the dictionary generation when a glossary term is permanently deleted.
	 *
	 * Save_post_saai_glossary (handle_glossary_saved()) covers trash/untrash,
	 * since both route through wp_insert_post(); a hard delete via
	 * wp_delete_post() does not, so it needs this separate hook.
	 *
	 * @param int      $post_id Unused; kept to match the deleted_post hook signature.
	 * @param \WP_Post $post    The deleted post.
	 */
	public function handle_post_deleted( int $post_id, \WP_Post $post ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $post_id must precede $post to match the deleted_post hook signature.
		if ( 'saai_glossary' === $post->post_type ) {
			$this->bump_generation();
		}
	}

	/**
	 * Shows an admin notice on the glossary list screen when the dictionary
	 * had to drop patterns past the MAX_PATTERNS cap.
	 */
	public function render_dictionary_truncated_notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! get_option( self::TRUNCATED_OPTION ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen instanceof \WP_Screen || 'edit-saai_glossary' !== $screen->id ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %d: maximum auto-link dictionary pattern count. */
					__( 'The auto-link dictionary has more than %d term/synonym patterns; the shortest patterns were dropped from auto-linking. Consider trimming synonyms or splitting terms.', 'saai-knowledge' ),
					self::MAX_PATTERNS
				)
			)
		);
	}

	/**
	 * The post types eligible for auto-linking.
	 *
	 * @return string[]
	 */
	private function target_post_types(): array {
		/**
		 * Filters the post types eligible for auto-linking.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $post_types Post type slugs. Default: post, page, saai_kb, saai_faq.
		 */
		$post_types = apply_filters( 'saai_autolink_post_types', self::DEFAULT_POST_TYPES );

		if ( ! is_array( $post_types ) ) {
			return self::DEFAULT_POST_TYPES;
		}

		return array_values( array_filter( $post_types, 'is_string' ) );
	}

	/**
	 * Resolves the dictionary for a given context: the cached built
	 * dictionary, run through the public saai_autolink_dictionary filter.
	 *
	 * @param array<string, mixed> $context Context passed through to the filter.
	 * @return array<int, array<string, mixed>>
	 */
	private function dictionary_for_context( array $context ): array {
		$entries = $this->get_cached_dictionary_entries();

		/**
		 * Filters the auto-link dictionary.
		 *
		 * Entry shape: [ 'post_id', 'url', 'label', 'patterns' => string[], 'excerpt' ].
		 * See docs/DESIGN-AUTOLINK.md section 2.1.
		 *
		 * @since 0.1.0
		 *
		 * @param array<int, array<string, mixed>> $entries Dictionary entries.
		 * @param array<string, mixed>             $context [ 'post_id' => int, 'post_type' => string ].
		 */
		$filtered = apply_filters( 'saai_autolink_dictionary', $entries, $context );

		// @phpstan-ignore ternary.elseUnreachable (PHPStan trusts the docblock @param type above, but a third-party saai_autolink_dictionary callback can violate it at runtime.)
		return $this->sanitize_dictionary_entries( is_array( $filtered ) ? $filtered : $entries );
	}

	/**
	 * Validates/normalizes dictionary entries after the public
	 * saai_autolink_dictionary filter has run.
	 *
	 * A third-party callback can return entries with a missing/wrong-typed
	 * key (e.g. `patterns` not an array), which would otherwise reach
	 * compile_groups()/build_anchor() and trigger a warning or TypeError —
	 * undermining the preg-failure fail-safe with a different kind of
	 * failure. Malformed entries are dropped entirely rather than partially
	 * repaired, so a bad entry never silently links to the wrong place.
	 *
	 * @param array<int, mixed> $entries Filter output, of unknown-if-conforming shape.
	 * @return array<int, array<string, mixed>>
	 */
	private function sanitize_dictionary_entries( array $entries ): array {
		$sanitized = array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$post_id  = $entry['post_id'] ?? null;
			$url      = $entry['url'] ?? null;
			$patterns = $entry['patterns'] ?? null;

			// Sanitize before testing: esc_url_raw() reduces a value carrying a
			// disallowed protocol (javascript:, data:, ...) to an empty string,
			// which must not pass this presence check only to reach
			// build_anchor()'s esc_url() and silently become href="".
			$url = is_string( $url ) ? esc_url_raw( $url ) : '';

			if ( ! is_int( $post_id ) || $post_id <= 0 || '' === $url || ! is_array( $patterns ) ) {
				continue;
			}

			$patterns = array_values(
				array_filter(
					$patterns,
					static function ( $pattern ): bool {
						return is_string( $pattern ) && '' !== $pattern;
					}
				)
			);

			if ( ! $patterns ) {
				continue;
			}

			$sanitized[] = array(
				'post_id'  => $post_id,
				'url'      => $url,
				'label'    => is_string( $entry['label'] ?? null ) ? $entry['label'] : '',
				'patterns' => $patterns,
				'excerpt'  => is_string( $entry['excerpt'] ?? null ) ? $entry['excerpt'] : '',
			);
		}

		return $sanitized;
	}

	/**
	 * Reads the dictionary for the current revision, rebuilding it if the
	 * cached/persisted copy is stale or missing.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function get_cached_dictionary_entries(): array {
		$revision  = $this->dictionary_revision();
		$cache_key = 'saai_autolink_dict_' . $revision;
		$cached    = wp_cache_get( $cache_key, self::CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$stored = get_option( self::DICTIONARY_OPTION );

		if ( is_array( $stored ) && ( $stored['revision'] ?? null ) === $revision && isset( $stored['entries'] ) && is_array( $stored['entries'] ) ) {
			wp_cache_set( $cache_key, $stored['entries'], self::CACHE_GROUP );

			return $stored['entries'];
		}

		// See building_dictionary's own comment for why this reentrancy can
		// happen at all and why returning empty here (rather than rebuilding)
		// is the safe way to break the cycle.
		if ( $this->building_dictionary ) {
			return array();
		}

		$this->building_dictionary = true;

		try {
			$entries = $this->build_dictionary_entries();
		} finally {
			$this->building_dictionary = false;
		}

		update_option(
			self::DICTIONARY_OPTION,
			array(
				'revision' => $revision,
				'entries'  => $entries,
			),
			false
		);
		wp_cache_set( $cache_key, $entries, self::CACHE_GROUP );

		return $entries;
	}

	/**
	 * Builds the dictionary from every published glossary term.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function build_dictionary_entries(): array {
		$query = new \WP_Query(
			array(
				'post_type'      => 'saai_glossary',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		$entries = array();

		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			$label    = get_the_title( $post );
			$patterns = $this->entry_patterns( $post, $label );

			if ( ! $patterns ) {
				continue;
			}

			$url = get_permalink( $post );

			if ( ! is_string( $url ) || '' === $url ) {
				continue;
			}

			$entries[] = array(
				'post_id'  => $post->ID,
				'url'      => $url,
				'label'    => html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' ),
				'patterns' => $patterns,
				'excerpt'  => $this->entry_excerpt( $post ),
			);
		}

		return $this->cap_dictionary_patterns( $entries );
	}

	/**
	 * The match patterns for one glossary term: its title plus each
	 * newline-separated synonym, trimmed and de-duplicated. Entity-encoded
	 * as WordPress itself renders titles/content (the_title runs
	 * wptexturize()), so patterns compare like-for-like against rendered
	 * HTML text nodes.
	 *
	 * @param \WP_Post $post  The glossary term.
	 * @param string   $label The term's rendered title (already computed by the caller).
	 * @return string[]
	 */
	private function entry_patterns( \WP_Post $post, string $label ): array {
		$raw = array( $label );

		$synonyms_raw = (string) get_post_meta( $post->ID, Post_Meta::SYNONYMS, true );

		if ( '' !== $synonyms_raw ) {
			$lines = preg_split( '/\r\n|\r|\n/', $synonyms_raw );
			$raw   = array_merge( $raw, false === $lines ? array() : $lines );
		}

		$patterns = array();
		$seen     = array();

		foreach ( $raw as $pattern ) {
			$pattern = trim( $pattern );

			if ( '' === $pattern || isset( $seen[ $pattern ] ) ) {
				continue;
			}

			$seen[ $pattern ] = true;
			$patterns[]       = $pattern;
		}

		return $patterns;
	}

	/**
	 * A plain-text tooltip excerpt for a term: its excerpt if set, otherwise
	 * the first words of its definition body. Shared with
	 * Glossary_Term::description() through Plain_Excerpt. Not yet run through
	 * the saai_glossary_excerpt filter: see fill_excerpts().
	 *
	 * Empty for a password-protected term, whether or not the visitor whose
	 * request builds the dictionary has entered the password: the dictionary
	 * is built once and served to every visitor, so it can't hold anything
	 * only some of them may read. Glossary_Term gates its JSON-LD with
	 * post_password_required() instead, because that is built per request.
	 * An empty excerpt shows no tooltip; a link to the term's page, which
	 * asks for the password, is still made through its synonyms (on the
	 * front end its title carries core's "Protected: " prefix, so the title
	 * itself rarely matches).
	 *
	 * @param \WP_Post $post The glossary term.
	 * @return string
	 */
	private function entry_excerpt( \WP_Post $post ): string {
		if ( '' !== $post->post_password ) {
			return '';
		}

		return Plain_Excerpt::for_post( $post );
	}

	/**
	 * Caps the dictionary at MAX_PATTERNS total patterns, dropping the
	 * shortest patterns first (across the whole dictionary, not per entry).
	 * An entry that loses all of its patterns is dropped entirely.
	 *
	 * @param array<int, array<string, mixed>> $entries Dictionary entries.
	 * @return array<int, array<string, mixed>>
	 */
	private function cap_dictionary_patterns( array $entries ): array {
		$total = 0;

		foreach ( $entries as $entry ) {
			$total += count( $entry['patterns'] );
		}

		if ( $total <= self::MAX_PATTERNS ) {
			if ( get_option( self::TRUNCATED_OPTION ) ) {
				delete_option( self::TRUNCATED_OPTION );
			}

			return $entries;
		}

		$flat = array();

		foreach ( $entries as $entry_index => $entry ) {
			foreach ( $entry['patterns'] as $pattern ) {
				$flat[] = array(
					'entry_index' => $entry_index,
					'pattern'     => $pattern,
				);
			}
		}

		usort(
			$flat,
			function ( array $a, array $b ): int {
				return $this->char_length( $b['pattern'] ) <=> $this->char_length( $a['pattern'] );
			}
		);

		$kept = array_slice( $flat, 0, self::MAX_PATTERNS );

		$surviving_patterns = array();

		foreach ( $kept as $item ) {
			$surviving_patterns[ $item['entry_index'] ][] = $item['pattern'];
		}

		$capped = array();

		foreach ( $entries as $entry_index => $entry ) {
			if ( empty( $surviving_patterns[ $entry_index ] ) ) {
				continue;
			}

			$entry['patterns'] = $surviving_patterns[ $entry_index ];
			$capped[]          = $entry;
		}

		update_option( self::TRUNCATED_OPTION, true, false );

		return $capped;
	}

	/**
	 * Increments the dictionary generation number, invalidating the built
	 * dictionary. The dictionary itself is rebuilt lazily, on next read.
	 */
	private function bump_generation(): void {
		$generation = (int) get_option( self::GENERATION_OPTION, 1 );

		update_option( self::GENERATION_OPTION, $generation + 1, false );
	}

	/**
	 * Identifies the dictionary a cached/persisted copy must have been built
	 * for: the plugin version plus the generation number.
	 *
	 * The generation alone only changes when glossary terms change, but the
	 * persisted dictionary never expires — so after an update that changes
	 * how entries are built (1.0.3's excerpts, Issue #56), every site would
	 * keep serving the old entries until someone edited a term. Folding the
	 * version in rebuilds the dictionary once per update, at the cost of
	 * saving one term. A dictionary persisted before this existed has no
	 * `revision` at all, so it's rebuilt too.
	 *
	 * @return string
	 */
	private function dictionary_revision(): string {
		return SAAI_KNOWLEDGE_VERSION . '-' . (int) get_option( self::GENERATION_OPTION, 1 );
	}

	/**
	 * The maximum number of auto-links to insert per post.
	 *
	 * Reads the `autolink_max_links` key of the `saai_knowledge_settings`
	 * option (docs/DESIGN.md section 3.4); defaults since the settings
	 * screen (M4) doesn't exist yet to have written a value. Same read
	 * pattern as Faq_List::structured_data_enabled().
	 *
	 * @return int
	 */
	private function max_links(): int {
		$settings = get_option( 'saai_knowledge_settings' );

		if ( is_array( $settings ) && array_key_exists( 'autolink_max_links', $settings ) ) {
			$value = (int) $settings['autolink_max_links'];

			if ( $value > 0 ) {
				return $value;
			}
		}

		return self::DEFAULT_MAX_LINKS;
	}

	/**
	 * Builds the object-cache key for a processed HTML string.
	 *
	 * Per docs/DESIGN-AUTOLINK.md section 2.3: keyed off the dictionary
	 * revision (dictionary_revision()), the settings that affect output, the
	 * post's modified time (when a post is known), and always a content
	 * hash. The content hash is not optional even when a post is known:
	 * process() is a public service
	 * (docs/DESIGN-HOOKS-API.md section 5) an add-on can call more than once
	 * for the *same* post_id with different HTML in one request — e.g. a
	 * WooCommerce product's short description and full description both tied
	 * to one product post — and post_id + post_modified_gmt alone can't tell
	 * those two calls apart.
	 *
	 * $context is folded in too, for the same reason: two calls sharing the
	 * same $html/$post can still legitimately want different dictionaries —
	 * saai_autolink_dictionary is documented to receive and may key off
	 * $context — so two such calls must never share a cache entry (Codex
	 * review; see process()'s docblock at the cache-lookup call site).
	 *
	 * @param string               $html    Input HTML, hashed into the key.
	 * @param \WP_Post|null        $post    The post being processed, if any.
	 * @param array<string, mixed> $context Context passed to process(), see its docblock.
	 * @return string
	 */
	private function cache_key( string $html, ?\WP_Post $post, array $context ): string {
		$identity = $post instanceof \WP_Post
			? $post->ID . '|' . $post->post_modified_gmt . '|' . md5( $html )
			: 'raw|' . md5( $html );

		return 'saai_al_' . self::CACHE_SCHEMA_VERSION . '_' . md5( $this->dictionary_revision() . '|' . $this->max_links() . '|' . $identity . '|' . $this->context_identity( $context ) );
	}

	/**
	 * A deterministic string identity for a process() $context array, for
	 * folding into cache_key(). Same wp_json_encode()-with-serialize()-fallback
	 * pattern as Faq_List::structured_data_signature() — $context can
	 * theoretically fail to encode (invalid UTF-8 from a caller-supplied
	 * value), and collapsing every such failure to the same identity would
	 * let unrelated contexts share a cache entry again.
	 *
	 * @param array<string, mixed> $context Context passed to process().
	 * @return string
	 */
	private function context_identity( array $context ): string {
		$encoded = wp_json_encode( $context );

		if ( is_string( $encoded ) ) {
			return $encoded;
		}

		return serialize( $context ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- deterministic, binary-safe fallback cache-key input; never unserialized or output.
	}

	/**
	 * Whether the current request is a REST API request.
	 *
	 * @return bool
	 */
	private function is_rest_request(): bool {
		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	/**
	 * Runs the matching engine against HTML and replaces accepted matches
	 * with term links. Fails safe: any preg error at any stage discards the
	 * partial result and returns the original, untouched HTML.
	 *
	 * @param string                           $html     HTML to auto-link.
	 * @param array<int, array<string, mixed>> $entries  Dictionary entries.
	 * @param array<int, string>               $excerpts Out param: set to the excerpt of each
	 *                                                   term actually linked, by post ID (empty
	 *                                                   on any early/fail-safe return, since
	 *                                                   those return $html untouched). Lets
	 *                                                   process() learn whether a link was
	 *                                                   produced without re-scanning the
	 *                                                   returned HTML for a marker string.
	 * @return string The HTML, with an excerpt_token() in each link: pass it to fill_excerpts().
	 */
	private function replace_in_html( string $html, array $entries, array &$excerpts ): string {
		$excerpts = array();
		$compiled = $this->compiled_groups_for( $entries );

		if ( ! $compiled ) {
			return $html;
		}

		$stashed = array();
		$working = $this->stash_raw_blocks( $html, $stashed );

		if ( PREG_NO_ERROR !== preg_last_error() ) {
			$this->log_preg_error();

			return $html;
		}

		// Quote-aware: a bare `[^>]*+` would treat a `>` inside a quoted
		// attribute value (e.g. `<span title="x > API">`) as the tag's own
		// end, splitting the rest of that attribute value out as a "text"
		// segment — matching a term inside it and inserting a link into the
		// middle of an attribute, corrupting the markup. Each alternative
		// only consumes what it recognizes (plain non-quote/non-`>` chars,
		// or a fully-quoted string), so there's no ambiguity between them
		// for backtracking to explore — safe against catastrophic
		// backtracking despite not being a single flat character class.
		$segments = preg_split( '/(<(?:[^"\'>]++|"[^"]*+"|\'[^\']*+\')*+>)/u', $working, -1, PREG_SPLIT_DELIM_CAPTURE );

		// @phpstan-ignore notIdentical.alwaysFalse (PHPStan's preg_last_error() stub always returns literal 0 here; the check is a real fail-safe against pathological input at runtime — docs/DESIGN-AUTOLINK.md section 5.)
		if ( false === $segments || PREG_NO_ERROR !== preg_last_error() ) {
			$this->log_preg_error();

			return $html;
		}

		$depth_stack = array();
		$link_state  = array(
			'used'  => array(),
			'count' => 0,
		);
		$max_links   = $this->max_links();

		$output = '';

		foreach ( $segments as $segment ) {
			if ( '' === $segment ) {
				continue;
			}

			if ( '<' === $segment[0] ) {
				$output .= $segment;
				$this->update_depth_stack( $segment, $depth_stack );
				continue;
			}

			if ( $depth_stack || $link_state['count'] >= $max_links ) {
				$output .= $segment;
				continue;
			}

			$output .= $this->process_text_segment( $segment, $compiled, $entries, $link_state, $max_links );
		}

		// @phpstan-ignore notIdentical.alwaysFalse (see the identical suppression above; a preg_match_all() failure inside process_text_segment() during the loop above is what this actually guards against at runtime.)
		if ( PREG_NO_ERROR !== preg_last_error() ) {
			$this->log_preg_error();

			return $html;
		}

		$excerpts = $link_state['used'];

		return $this->unstash( $output, $stashed );
	}

	/**
	 * Resolves compiled match-group regexes for a dictionary, memoized per
	 * request so a repeatedly-used dictionary is only compiled once.
	 *
	 * The fingerprint includes each entry's patterns, not just its post_id:
	 * saai_autolink_dictionary can return the same post_id set with a
	 * different patterns list per context (e.g. a paid add-on narrowing
	 * synonyms per product) in the same request, and post_id alone would
	 * wrongly reuse a stale compiled regex built from the other context's
	 * patterns.
	 *
	 * @param array<int, array<string, mixed>> $entries Dictionary entries.
	 * @return array<string, array{regex: string, entry_map: array<string, int>}>
	 */
	private function compiled_groups_for( array $entries ): array {
		$fingerprint = md5(
			implode(
				';',
				array_map(
					static function ( array $entry ): string {
						return $entry['post_id'] . ':' . implode( ',', $entry['patterns'] );
					},
					$entries
				)
			)
		);

		if ( isset( $this->compiled_cache[ $fingerprint ] ) ) {
			return $this->compiled_cache[ $fingerprint ];
		}

		$compiled                             = $this->compile_groups( $entries );
		$this->compiled_cache[ $fingerprint ] = $compiled;

		return $compiled;
	}

	/**
	 * Compiles one alternation regex per script-class group (see
	 * char_class()), grouped by each pattern's normalized leading
	 * character. Patterns within a group are ordered longest-first so
	 * "WooCommerce Subscriptions" wins over "WooCommerce" at the same
	 * starting position. Only the latin group is case-insensitive.
	 *
	 * @param array<int, array<string, mixed>> $entries Dictionary entries.
	 * @return array<string, array{regex: string, entry_map: array<string, int>}>
	 */
	private function compile_groups( array $entries ): array {
		$groups = array(
			'latin'    => array(),
			'kanji'    => array(),
			'katakana' => array(),
			'hiragana' => array(),
			'other'    => array(),
		);

		foreach ( $entries as $entry_index => $entry ) {
			foreach ( $entry['patterns'] as $pattern ) {
				$normalized = Normalizer::normalize( $pattern );

				if ( '' === $normalized ) {
					continue;
				}

				$group = $this->pattern_group( $normalized );

				foreach ( $this->pattern_variants( $normalized ) as $variant ) {
					if ( '' === $variant ) {
						continue;
					}

					// The latin group matches case-insensitively, but the actual
					// matched substring from content (e.g. "api") can differ in
					// case from the stored pattern (e.g. "API"); fold both to the
					// same key here and in process_text_segment()'s entry_map
					// lookup so a case-variant match still resolves to its entry.
					$key = 'latin' === $group ? $this->latin_fold( $variant ) : $variant;

					if ( isset( $groups[ $group ][ $key ] ) ) {
						continue;
					}

					$groups[ $group ][ $key ] = $entry_index;
				}
			}
		}

		$compiled = array();

		foreach ( $groups as $group => $pattern_map ) {
			if ( ! $pattern_map ) {
				continue;
			}

			$patterns = array_keys( $pattern_map );

			usort(
				$patterns,
				function ( string $a, string $b ): int {
					return $this->char_length( $b ) <=> $this->char_length( $a );
				}
			);

			$quoted             = array_map(
				static function ( string $pattern ): string {
					return preg_quote( $pattern, '/' );
				},
				$patterns
			);
			$flags              = 'u' . ( 'latin' === $group ? 'i' : '' );
			$compiled[ $group ] = array(
				'regex'     => '/(?:' . implode( '|', $quoted ) . ')/' . $flags,
				'entry_map' => $pattern_map,
			);
		}

		return $compiled;
	}

	/**
	 * Case-folds a latin-group pattern/match for entry_map key comparison.
	 * The regex itself already matches case-insensitively via PCRE's Unicode
	 * case folding (the 'i' + 'u' flags together); this only needs to be
	 * consistent between compile_groups() and process_text_segment(), not a
	 * full Unicode-correct fold, so a missing mbstring extension degrades to
	 * ASCII-only folding rather than failing.
	 *
	 * @param string $text Text to fold.
	 * @return string
	 */
	private function latin_fold( string $text ): string {
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $text, 'UTF-8' ) : strtoupper( $text );
	}

	/**
	 * The script-class group a normalized pattern belongs to, based on its
	 * first character (see char_class()).
	 *
	 * @param string $normalized_pattern A Normalizer::normalize()'d pattern.
	 * @return string One of 'latin', 'kanji', 'katakana', 'hiragana', 'other'.
	 */
	private function pattern_group( string $normalized_pattern ): string {
		$chars = preg_split( '//u', $normalized_pattern, -1, PREG_SPLIT_NO_EMPTY );
		$first = false === $chars || ! $chars ? '' : $chars[0];

		return $this->char_class( $first ) ?? 'other';
	}

	/**
	 * Additional literal variants of a pattern to also match against raw
	 * HTML text nodes, which carry HTML entities as-is (e.g. a WordPress
	 * text node spells an ampersand "&amp;", not "&"). Only the ampersand is
	 * handled: the tag/text tokenizer already isolates plain text nodes, so
	 * "<" / ">" can't appear literally inside one, and quotes only need
	 * escaping inside attribute values, which text nodes aren't.
	 *
	 * @param string $normalized_pattern A Normalizer::normalize()'d pattern.
	 * @return string[]
	 */
	private function pattern_variants( string $normalized_pattern ): array {
		$variants = array( $normalized_pattern );

		if ( str_contains( $normalized_pattern, '&' ) ) {
			$variants[] = str_replace( '&', '&amp;', $normalized_pattern );
		}

		return array_unique( $variants );
	}

	/**
	 * Classifies a single character's script, for the \b-substitute
	 * boundary heuristic in docs/DESIGN-AUTOLINK.md section 3.1.
	 *
	 * @param string $char A single character (not necessarily 1 byte).
	 * @return string|null One of 'latin', 'kanji', 'katakana', 'hiragana', or null (no known class).
	 */
	private function char_class( string $char ): ?string {
		if ( '' === $char ) {
			return null;
		}

		if ( 1 === preg_match( '/[\p{Latin}\p{N}_]/u', $char ) ) {
			return 'latin';
		}

		// Script=Han/Hiragana/Katakana (rather than the bare \p{Han} etc.
		// aliases) deliberately: PCRE resolves the bare alias against each
		// character's Script_Extensions, not its primary Script, and CJK
		// punctuation shared across scripts (e.g. "。" U+3002) carries Han,
		// Hiragana, AND Katakana in its Script_Extensions — so the bare form
		// misclassifies punctuation as a letter, corrupting the boundary
		// heuristic in is_rejected_by_boundary() (verified empirically: bare
		// \p{Han} matches "。").
		if ( 1 === preg_match( '/\p{Script=Han}/u', $char ) ) {
			return 'kanji';
		}

		if ( 1 === preg_match( '/[\p{Script=Katakana}ー]/u', $char ) ) {
			return 'katakana';
		}

		if ( 1 === preg_match( '/\p{Script=Hiragana}/u', $char ) ) {
			return 'hiragana';
		}

		return null;
	}

	/**
	 * Updates the excluded-element depth stack for one tag segment.
	 *
	 * Pops leniently: a closing tag removes the most recently opened tag of
	 * the same name, tolerating mismatched/malformed nesting rather than
	 * corrupting the whole stack over one bad tag.
	 *
	 * @param string   $tag   A single `<...>` tag segment.
	 * @param string[] $stack Depth stack of open excluded element names, passed by reference.
	 */
	private function update_depth_stack( string $tag, array &$stack ): void {
		if ( 1 !== preg_match( '/^<\s*(\/?)\s*([a-zA-Z][a-zA-Z0-9-]*)/', $tag, $matches ) ) {
			return;
		}

		$name = strtolower( $matches[2] );

		if ( ! in_array( $name, self::EXCLUDED_ELEMENTS, true ) ) {
			return;
		}

		if ( '/' === $matches[1] ) {
			for ( $i = count( $stack ) - 1; $i >= 0; $i-- ) {
				if ( $stack[ $i ] === $name ) {
					array_splice( $stack, $i, 1 );
					break;
				}
			}

			return;
		}

		if ( '/' === substr( rtrim( $tag, '>' ), -1 ) ) {
			return; // Self-closing (e.g. malformed "<code/>"): never opens.
		}

		$stack[] = $name;
	}

	/**
	 * Finds and replaces accepted term matches within one text segment
	 * (guaranteed by the caller to be outside any excluded element).
	 *
	 * @param string                                                             $segment    Plain-text segment.
	 * @param array<string, array{regex: string, entry_map: array<string, int>}> $compiled   Compiled match groups.
	 * @param array<int, array<string, mixed>>                                   $entries    Dictionary entries.
	 * @param array{used: array<int, string>, count: int}                        $link_state Cross-segment first-occurrence/max-link state, passed by reference. `used` holds each linked term's excerpt by post ID.
	 * @param int                                                                $max_links  Maximum links per post.
	 * @return string
	 */
	private function process_text_segment( string $segment, array $compiled, array $entries, array &$link_state, int $max_links ): string {
		$original_chars = preg_split( '//u', $segment, -1, PREG_SPLIT_NO_EMPTY );

		if ( false === $original_chars || ! $original_chars ) {
			return $segment;
		}

		$normalization        = $this->build_normalized_text( $original_chars );
		$normalized_text      = $normalization['text'];
		$origin_index         = $normalization['origin_index'];
		$norm_index_at_offset = $this->offset_index_map( $normalization['chars'] );
		$orig_offset_at_index = $this->char_byte_offsets( $original_chars );

		$candidates = array();

		foreach ( $compiled as $group_name => $group ) {
			$match_count = preg_match_all( $group['regex'], $normalized_text, $matches, PREG_OFFSET_CAPTURE );

			if ( false === $match_count || 0 === $match_count ) {
				continue;
			}

			foreach ( $matches[0] as $match ) {
				$matched_text = $match[0];
				$byte_offset  = (int) $match[1];
				$byte_end     = $byte_offset + strlen( $matched_text );

				if ( ! isset( $norm_index_at_offset[ $byte_offset ], $norm_index_at_offset[ $byte_end ] ) ) {
					continue;
				}

				$start_norm_index = $norm_index_at_offset[ $byte_offset ];
				$end_norm_index   = $norm_index_at_offset[ $byte_end ];

				if ( $end_norm_index <= $start_norm_index ) {
					continue;
				}

				$orig_start_index = $origin_index[ $start_norm_index ] ?? null;
				$orig_end_index   = $origin_index[ $end_norm_index - 1 ] ?? null;
				$lookup_key       = 'latin' === $group_name ? $this->latin_fold( $matched_text ) : $matched_text;
				$entry_index      = $group['entry_map'][ $lookup_key ] ?? null;

				if ( null === $orig_start_index || null === $orig_end_index || null === $entry_index || ! isset( $entries[ $entry_index ] ) ) {
					continue;
				}

				$candidates[] = array(
					'start'   => $orig_start_index,
					'end'     => $orig_end_index + 1,
					'entry'   => $entry_index,
					'pattern' => $matched_text,
				);
			}
		}

		if ( ! $candidates ) {
			return $segment;
		}

		usort(
			$candidates,
			static function ( array $a, array $b ): int {
				$length_a = $a['end'] - $a['start'];
				$length_b = $b['end'] - $b['start'];

				return $length_a === $length_b ? $a['start'] <=> $b['start'] : $length_b <=> $length_a;
			}
		);

		$claimed  = array();
		$accepted = array();

		foreach ( $candidates as $candidate ) {
			if ( $this->overlaps_claimed( $candidate['start'], $candidate['end'], $claimed ) ) {
				continue;
			}

			$entry             = $entries[ $candidate['entry'] ];
			$boundary_rejected = $this->is_rejected_by_boundary( $original_chars, $candidate['start'], $candidate['end'] );

			/**
			 * Filters the script-boundary heuristic's accept/reject decision for one match.
			 *
			 * @since 0.1.0
			 *
			 * @param bool                 $rejected Whether the boundary heuristic rejected this match.
			 * @param array<string, mixed> $match    [ 'pattern', 'text', 'offset', 'before_char', 'after_char' ].
			 */
			$rejected = apply_filters(
				'saai_autolink_match_rejected',
				$boundary_rejected,
				array(
					'pattern'     => $candidate['pattern'],
					'text'        => implode( '', array_slice( $original_chars, $candidate['start'], $candidate['end'] - $candidate['start'] ) ),
					'offset'      => $orig_offset_at_index[ $candidate['start'] ] ?? 0,
					'before_char' => $candidate['start'] > 0 ? ( $original_chars[ $candidate['start'] - 1 ] ?? '' ) : '',
					'after_char'  => $original_chars[ $candidate['end'] ] ?? '',
				)
			);

			if ( $rejected ) {
				continue;
			}

			if ( isset( $link_state['used'][ $entry['post_id'] ] ) ) {
				continue;
			}

			if ( $link_state['count'] >= $max_links ) {
				break;
			}

			$claimed[]  = array(
				'start' => $candidate['start'],
				'end'   => $candidate['end'],
			);
			$accepted[] = array(
				'start' => $candidate['start'],
				'end'   => $candidate['end'],
				'entry' => $entry,
			);

			$link_state['used'][ $entry['post_id'] ] = $entry['excerpt'];
			++$link_state['count'];
		}

		if ( ! $accepted ) {
			return $segment;
		}

		usort(
			$accepted,
			static function ( array $a, array $b ): int {
				return $b['start'] <=> $a['start'];
			}
		);

		$result = $segment;

		foreach ( $accepted as $match ) {
			$byte_start   = $orig_offset_at_index[ $match['start'] ];
			$byte_end     = $orig_offset_at_index[ $match['end'] ] ?? strlen( $segment );
			$matched_text = implode( '', array_slice( $original_chars, $match['start'], $match['end'] - $match['start'] ) );
			$anchor       = $this->build_anchor( $match['entry'], $matched_text );
			$result       = substr_replace( $result, $anchor, $byte_start, $byte_end - $byte_start );
		}

		return $result;
	}

	/**
	 * Whether a candidate match's character range overlaps one already
	 * claimed by an accepted match in the same segment.
	 *
	 * @param int                                     $start   Start char index (inclusive).
	 * @param int                                     $end     End char index (exclusive).
	 * @param array<int, array{start: int, end: int}> $claimed Already-claimed ranges.
	 * @return bool
	 */
	private function overlaps_claimed( int $start, int $end, array $claimed ): bool {
		foreach ( $claimed as $range ) {
			if ( $start < $range['end'] && $end > $range['start'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Applies the script-boundary heuristic (docs/DESIGN-AUTOLINK.md section 3.1)
	 * to both edges of a candidate match.
	 *
	 * @param string[] $chars       The segment's characters.
	 * @param int      $start_index Match start char index (inclusive).
	 * @param int      $end_index   Match end char index (exclusive).
	 * @return bool
	 */
	private function is_rejected_by_boundary( array $chars, int $start_index, int $end_index ): bool {
		$first  = $chars[ $start_index ] ?? null;
		$last   = $chars[ $end_index - 1 ] ?? null;
		$before = $start_index > 0 ? ( $chars[ $start_index - 1 ] ?? null ) : null;
		$after  = $chars[ $end_index ] ?? null;

		return $this->edge_rejected( $first, $before ) || $this->edge_rejected( $last, $after );
	}

	/**
	 * Whether one edge of a match is rejected: its own character and the
	 * character just outside the match share the same script class, and
	 * that class isn't hiragana (hiragana edges are never rejected — see
	 * docs/DESIGN-AUTOLINK.md section 3.1, rule 4).
	 *
	 * @param string|null $edge_char The match's own edge character.
	 * @param string|null $neighbor  The character immediately outside the match, if any.
	 * @return bool
	 */
	private function edge_rejected( ?string $edge_char, ?string $neighbor ): bool {
		if ( null === $edge_char || null === $neighbor ) {
			return false;
		}

		$edge_class = $this->char_class( $edge_char );

		if ( null === $edge_class || 'hiragana' === $edge_class ) {
			return false;
		}

		return $this->char_class( $neighbor ) === $edge_class;
	}

	/**
	 * Builds the auto-link anchor markup for one accepted match.
	 *
	 * The tooltip is rendered by the saai-knowledge/tooltip Interactivity API
	 * store (M3-4): the excerpt travels in data-saai-tooltip so the
	 * singleton tooltip element can be populated without a JSON script tag.
	 * data-wp-on--touchstart marks the anchor as mid-tap before the
	 * synthesized click arrives (some mobile browsers fire mouseenter/focus
	 * for the same tap, which would otherwise make the tooltip look already
	 * shown by the time data-wp-on--click runs); data-wp-on--click uses that
	 * mark to intercept only a touch device's first tap (revealing the
	 * tooltip instead of navigating) and lets a second tap navigate
	 * normally, while mouse/keyboard clicks (no preceding touchstart) always
	 * navigate immediately. data-wp-init attaches the store's single
	 * document-level Escape-to-close listener the first time any term link
	 * on the page hydrates.
	 *
	 * The data-wp-interactive store id and aria-describedby value below are
	 * Tooltip::MODULE_ID and Tooltip::ELEMENT_ID (class-tooltip.php), not
	 * separate literals — both constants are public specifically so this
	 * method can reuse them rather than duplicating the strings. view.js's
	 * own store() call and TOOLTIP_ID constant still have to match them by
	 * hand (a JS build can't reference a PHP const); nothing keeps those in
	 * sync if either changes. has_rendered_links() is tracked separately
	 * from the terms replace_in_html() really linked — see process().
	 *
	 * aria-expanded="false" is the anchor's baseline: view.js's show()/
	 * hideTooltip() flip it to "true"/remove it at runtime, but without a
	 * baseline here a screen reader has no expanded/collapsed state to
	 * announce for an anchor tabbed to before it's ever been hovered/tapped.
	 *
	 * data-saai-tooltip gets a placeholder here, not the excerpt itself: the
	 * returned markup is cached, and the excerpt may not be. See
	 * fill_excerpts(), which also escapes it.
	 *
	 * @param array<string, mixed> $entry        The matched dictionary entry.
	 * @param string               $matched_text The original text to keep as the link's visible text.
	 * @return string
	 */
	private function build_anchor( array $entry, string $matched_text ): string {
		return sprintf(
			'<a href="%1$s" class="saai-term" data-wp-interactive="%5$s" data-wp-init="callbacks.initTooltipListeners" data-wp-on--mouseenter="actions.show" data-wp-on--focus="actions.show" data-wp-on--mouseleave="actions.hide" data-wp-on--blur="actions.hide" data-wp-on--touchstart="actions.handleTouchStart" data-wp-on--click="actions.handleClick" data-saai-term-id="%2$d" data-saai-tooltip="%3$s" aria-describedby="%6$s" aria-expanded="false">%4$s</a>',
			esc_url( $entry['url'] ),
			(int) $entry['post_id'],
			$this->excerpt_token( (int) $entry['post_id'] ),
			$matched_text,
			Tooltip::MODULE_ID,
			esc_attr( Tooltip::ELEMENT_ID )
		);
	}

	/**
	 * Replaces `<script>`, `<style>`, and comment blocks with single-token
	 * placeholders before the tag/text walk, so their raw contents are never
	 * treated as scannable text or split by the tag-boundary regex.
	 *
	 * @param string                $html    HTML to stash.
	 * @param array<string, string> $stashed Placeholder token => original text, passed by reference.
	 * @return string
	 */
	private function stash_raw_blocks( string $html, array &$stashed ): string {
		$result = preg_replace_callback(
			'/<script\b[^>]*>.*?<\/script\s*>|<style\b[^>]*>.*?<\/style\s*>|<!--.*?-->/uis',
			static function ( array $matches ) use ( &$stashed ): string {
				$token = "\x01SAAI" . count( $stashed ) . "\x02";

				$stashed[ $token ] = $matches[0];

				return $token;
			},
			$html
		);

		return null === $result ? $html : $result;
	}

	/**
	 * Restores stash_raw_blocks() placeholders.
	 *
	 * @param string                $html    HTML containing placeholder tokens.
	 * @param array<string, string> $stashed Placeholder token => original text.
	 * @return string
	 */
	private function unstash( string $html, array $stashed ): string {
		return $stashed ? strtr( $html, $stashed ) : $html;
	}

	/**
	 * Builds a normalized copy of a segment's characters for matching,
	 * along with a map back to the original character each normalized
	 * character came from.
	 *
	 * Normalizing character-by-character (rather than the whole segment at
	 * once) guarantees this origin map stays correct even when
	 * Normalizer::normalize() expands one input character into more than
	 * one output character (e.g. some compatibility ideographs decompose
	 * under NFKC) — every output character it produces for input character
	 * N is recorded as coming from N, however many there are.
	 *
	 * @param string[] $original_chars The segment's original characters.
	 * @return array{text: string, chars: string[], origin_index: array<int, int>}
	 */
	private function build_normalized_text( array $original_chars ): array {
		$normalized_chars = array();
		$origin_index     = array();

		foreach ( $original_chars as $i => $char ) {
			$normalized = $this->normalize_char( $char );
			$pieces     = '' === $normalized ? array( $char ) : preg_split( '//u', $normalized, -1, PREG_SPLIT_NO_EMPTY );

			if ( false === $pieces || ! $pieces ) {
				$pieces = array( $char );
			}

			foreach ( $pieces as $piece ) {
				$normalized_chars[] = $piece;
				$origin_index[]     = $i;
			}
		}

		return array(
			'text'         => implode( '', $normalized_chars ),
			'chars'        => $normalized_chars,
			'origin_index' => $origin_index,
		);
	}

	/**
	 * Normalizer::normalize() for a single character, memoized per instance.
	 *
	 * @param string $char A single character.
	 * @return string
	 */
	private function normalize_char( string $char ): string {
		if ( isset( $this->char_normalization_cache[ $char ] ) ) {
			return $this->char_normalization_cache[ $char ];
		}

		$normalized = Normalizer::normalize( $char );

		$this->char_normalization_cache[ $char ] = $normalized;

		return $normalized;
	}

	/**
	 * Byte offset of each character in an ordered character list, plus a
	 * sentinel entry (at the array's character count) for the offset just
	 * past the last character.
	 *
	 * @param string[] $chars Ordered characters.
	 * @return array<int, int>
	 */
	private function char_byte_offsets( array $chars ): array {
		$offsets = array();
		$offset  = 0;

		foreach ( $chars as $i => $char ) {
			$offsets[ $i ] = $offset;
			$offset       += strlen( $char );
		}

		$offsets[ count( $chars ) ] = $offset;

		return $offsets;
	}

	/**
	 * Reverse of char_byte_offsets(): character index at each byte offset,
	 * plus a sentinel for the offset just past the last character.
	 *
	 * @param string[] $chars Ordered characters.
	 * @return array<int, int>
	 */
	private function offset_index_map( array $chars ): array {
		$map    = array();
		$offset = 0;

		foreach ( $chars as $i => $char ) {
			$map[ $offset ] = $i;
			$offset        += strlen( $char );
		}

		$map[ $offset ] = count( $chars );

		return $map;
	}

	/**
	 * Character count of a string (not byte length).
	 *
	 * @param string $text Text to measure.
	 * @return int
	 */
	private function char_length( string $text ): int {
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );

		return false === $chars ? strlen( $text ) : count( $chars );
	}

	/**
	 * Logs a preg failure that triggered the fail-safe original-content
	 * return (docs/DESIGN-AUTOLINK.md section 5).
	 */
	private function log_preg_error(): void {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate diagnostic for the documented preg fail-safe path; content is never lost, only unlinked.
		error_log( sprintf( '[saai-knowledge] Autolinker preg failure (code %d); original content returned unchanged.', preg_last_error() ) );
	}
}
