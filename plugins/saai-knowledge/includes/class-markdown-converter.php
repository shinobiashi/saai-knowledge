<?php
/**
 * Converts rendered block HTML into plain Markdown for the AI-readability
 * features (docs/DESIGN.md section 7.3: ?format=markdown; section 7.4: the
 * planned RAG export's content_markdown field reuses this too).
 *
 * @package SAAI\Knowledge
 */

namespace SAAI\Knowledge;

defined( 'ABSPATH' ) || exit;

/**
 * A small, dependency-free HTML-to-Markdown converter scoped to the tags
 * core blocks (and typical hand-written HTML) actually produce — headings,
 * paragraphs, lists, links, emphasis, images, tables, blockquotes, and code.
 * It is not a general-purpose CommonMark serializer: uncommon markup simply
 * falls through to its text content (see the `default` case in
 * convert_node()).
 *
 * DOMDocument is a near-universal PHP extension, but not a guaranteed one;
 * when it's missing (or given HTML it can't parse), convert() degrades to a
 * plain-text stripped result rather than fataling — the same fallback
 * philosophy DESIGN.md documents for Normalizer's mbstring/intl handling.
 */
final class Markdown_Converter {

	/**
	 * Elements whose Markdown starts on a line of its own: the block
	 * elements convert_node() emits as Markdown blocks, and the containers
	 * that hold them. Used by convert_children() to start each one on a new
	 * block and by is_line_start_whitespace(). Elements not listed (inline
	 * ones such as <span>, or unknown ones) are treated as inline.
	 *
	 * @var string[]
	 */
	private const BLOCK_ELEMENTS = array(
		'address',
		'article',
		'aside',
		'blockquote',
		'body',
		'dd',
		'details',
		'div',
		'dl',
		'dt',
		'fieldset',
		'figcaption',
		'figure',
		'footer',
		'form',
		'h1',
		'h2',
		'h3',
		'h4',
		'h5',
		'h6',
		'header',
		'hgroup',
		'hr',
		'li',
		'main',
		'nav',
		'ol',
		'p',
		'pre',
		'section',
		'summary',
		'table',
		'ul',
	);

	/**
	 * Inline elements convert_node() wraps in Markdown syntax on both sides
	 * (`[…](…)`, `**…**`, `_…_`; an <a> only when it has an href, see
	 * writes_inline_syntax()). Their content is joined into one line when it
	 * holds a code block (see inline_text()), so starts_new_block() doesn't
	 * start a new block for them.
	 *
	 * @var string[]
	 */
	private const INLINE_SYNTAX_ELEMENTS = array(
		'a',
		'b',
		'em',
		'i',
		'strong',
	);

	/**
	 * Converts an HTML fragment (as produced by `the_content`) to Markdown.
	 *
	 * @param string $html Rendered HTML.
	 * @return string
	 */
	public static function convert( string $html ): string {
		if ( '' === trim( $html ) ) {
			return '';
		}

		if ( ! class_exists( '\DOMDocument' ) ) {
			return self::fallback_plain_text( $html );
		}

		$dom             = new \DOMDocument();
		$previous_errors = libxml_use_internal_errors( true );

		$loaded = $dom->loadHTML(
			'<?xml encoding="UTF-8"?><!DOCTYPE html><html><body>' . $html . '</body></html>',
			LIBXML_NOERROR | LIBXML_NOWARNING
		);

		libxml_clear_errors();
		libxml_use_internal_errors( $previous_errors );

		if ( ! $loaded ) {
			return self::fallback_plain_text( $html );
		}

		$body = $dom->getElementsByTagName( 'body' )->item( 0 );

		if ( ! $body instanceof \DOMElement ) {
			return self::fallback_plain_text( $html );
		}

		$markdown = self::convert_children( $body, '' );

		// Collapse the blank-line runs that naturally accumulate from
		// block-level elements each emitting their own trailing "\n\n".
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", $markdown ) ) . "\n";
	}

	/**
	 * The no-DOMDocument (or unparsable-HTML) fallback: strips tags without
	 * losing block-boundary separation. A bare wp_strip_all_tags() call
	 * concatenates adjacent block elements with nothing between them (e.g.
	 * `<p>First</p><p>Second</p>` becomes "FirstSecond"), so a newline is
	 * inserted after each common block-level closing tag (and for `<br>`)
	 * before stripping.
	 *
	 * HTML character references (`&amp;`, `&#8217;`, ...) are deliberately
	 * left as they are, unlike to_plain_text(): this is convert()'s output,
	 * i.e. Markdown, and CommonMark already reads a character reference in
	 * text as the character it stands for — `AT&amp;T` is correct Markdown
	 * for "AT&T". Decoding here would instead turn an article's literal
	 * `&lt;tag&gt;` text into raw HTML inside the Markdown, which a consumer
	 * rendering that Markdown to HTML would treat as markup.
	 *
	 * @param string $html Rendered HTML.
	 * @return string
	 */
	private static function fallback_plain_text( string $html ): string {
		return self::strip_with_block_breaks( $html );
	}

	/**
	 * Converts an HTML fragment (as produced by `the_content`) to
	 * block-separated plain text — no Markdown syntax at all, unlike
	 * convert(). Used for the RAG export's `content_plain` field
	 * (docs/DESIGN.md section 7.4), which is meant for full-text
	 * search/embedding rather than display, so Markdown's own punctuation
	 * would just be noise there.
	 *
	 * Reuses the exact same block-boundary/`<br>` handling as
	 * fallback_plain_text() (the DOMDocument-based convert() path has no
	 * equivalent need for it, since it walks the tree structurally instead
	 * of relying on regexing tag boundaries in a flat string) — both wrap
	 * strip_with_block_breaks().
	 *
	 * Unlike fallback_plain_text(), it also decodes HTML character
	 * references: `the_content` output is full of them (wptexturize alone
	 * turns every `'`/`"` into `&#8217;`/`&#8220;`...), and in text that is
	 * not Markdown nothing downstream would ever decode `AT&amp;T` back to
	 * "AT&T" for search/embedding.
	 *
	 * @param string $html Rendered HTML.
	 * @return string
	 */
	public static function to_plain_text( string $html ): string {
		return self::strip_with_block_breaks( $html, true );
	}

	/**
	 * Shared implementation for fallback_plain_text() and to_plain_text():
	 * strips tags without losing block-boundary separation. A bare
	 * wp_strip_all_tags() call concatenates adjacent block elements with
	 * nothing between them (e.g. `<p>First</p><p>Second</p>` becomes
	 * "FirstSecond"), so a newline is inserted after each common block-level
	 * closing tag (and for `<br>`) before stripping. `<td>`/`<th>` get a
	 * space rather than a newline: they are not block-level breaks on their
	 * own (only their containing `<tr>` is), but without *some* separator a
	 * core/table row like `<tr><td>Name</td><td>$9.99</td></tr>` would still
	 * collapse into the single run-on word "Name$9.99" once stripped — two
	 * genuinely distinct cell values corrupted into one for full-text
	 * search/embedding purposes (Codex review).
	 *
	 * Character references are decoded only after the tags are stripped:
	 * decoding first would turn an article's literal `&lt;br&gt;` text into
	 * a real tag, which the break insertion and stripping would then act on.
	 *
	 * @param string $html            Rendered HTML.
	 * @param bool   $decode_entities Whether to decode HTML character references.
	 * @return string
	 */
	private static function strip_with_block_breaks( string $html, bool $decode_entities = false ): string {
		$with_breaks = (string) preg_replace( '#</(?:p|div|h[1-6]|li|blockquote|pre|tr|table|ul|ol)>#i', "$0\n\n", $html );
		$with_breaks = (string) preg_replace( '#</(?:td|th)>#i', '$0 ', $with_breaks );
		$with_breaks = (string) preg_replace( '#<br\s*/?>#i', "\n", $with_breaks );

		$plain = wp_strip_all_tags( $with_breaks );

		if ( $decode_entities ) {
			$plain = html_entity_decode( $plain, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
		}

		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", $plain ) );
	}

	/**
	 * Converts every child of a node, in document order.
	 *
	 * @param \DOMNode $node   Parent node.
	 * @param string   $indent Current nested-list indentation prefix (see convert_list()).
	 * @return string
	 */
	private static function convert_children( \DOMNode $node, string $indent ): string {
		$out = '';

		foreach ( $node->childNodes as $child ) {
			if ( self::is_line_start_whitespace( $child, $node, $out ) ) {
				continue;
			}

			if ( self::starts_new_block( $child, $node ) ) {
				$out = self::end_block( $out );
			}

			$markdown = self::convert_node( $child, $indent );

			// Inline content that starts a line can start Markdown syntax
			// there, which only the <p>/<li>/<blockquote> branches escaped:
			// text directly in a <div> after inline content became
			// "prefix\n\n# literal" once end_block() separated them — a
			// heading (Codex review G2-1) — and the same text wrapped in a
			// <span> after a block did too (G3-1).
			if ( self::is_inline_content( $child ) && self::at_line_start( $node, $out ) ) {
				$markdown = self::escape_code_span_line_start( self::escape_line_start( ltrim( $markdown, ' ' ) ) );
			}

			$out .= self::backtick_separator( $out, $markdown ) . $markdown;
		}

		return $out;
	}

	/**
	 * The separator to put between two pieces of Markdown output: a space
	 * when the first ends with a backtick and the second starts with one,
	 * nothing otherwise.
	 *
	 * A code span's (or fence's) backticks that run straight into the next
	 * one's make a single longer run, which closes neither: inline code
	 * next to inline code (`<code>a</code><code>b``…</code>` became
	 * "`a````b``…```"), or followed by a code block in a list item, whose
	 * children end_block() doesn't separate ("`x```` a … ```"), left the
	 * rest of that code, `<script>` included, to render as raw HTML (Issue
	 * #107). A space keeps each run its own length.
	 *
	 * Judged from the output, so it also works through a <span> and across
	 * a node that writes nothing. A literal backtick ("\`") followed by
	 * inline code gets the space too, although it needs none: the output
	 * can't tell it from code ending in a backslash ("`a\`"), whose closing
	 * backtick does run into the next code span's.
	 *
	 * @param string $out      Output so far.
	 * @param string $markdown Output about to be appended.
	 * @return string
	 */
	private static function backtick_separator( string $out, string $markdown ): string {
		return ( '`' === substr( $out, -1 ) && '`' === substr( $markdown, 0, 1 ) ) ? ' ' : '';
	}

	/**
	 * Whether a node is inline content whose output escape_line_start()
	 * applies to when it starts a line: text, or an element that isn't a
	 * block. A <br> is left alone — its output is the "  " that marks the
	 * hard break, which ltrim() would remove.
	 *
	 * @param \DOMNode $node Node to check.
	 * @return bool
	 */
	private static function is_inline_content( \DOMNode $node ): bool {
		if ( $node instanceof \DOMText ) {
			return true;
		}

		return $node instanceof \DOMElement && ! self::is_block_element( $node ) && 'br' !== strtolower( $node->tagName );
	}

	/**
	 * Whether the next output of a parent lands at the start of a Markdown
	 * line: its output so far ends with a newline, or it has none yet and
	 * is a block element (so its own output starts a line).
	 *
	 * Judged from the output rather than the previous sibling, so a node
	 * that outputs nothing (a comment, <script>) in between doesn't hide the
	 * line start.
	 *
	 * @param \DOMNode $container The parent.
	 * @param string   $out       Its output so far.
	 * @return bool
	 */
	private static function at_line_start( \DOMNode $container, string $out ): bool {
		if ( '' === $out ) {
			return self::is_block_element( $container );
		}

		return "\n" === substr( $out, -1 );
	}

	/**
	 * Whether a node is one of BLOCK_ELEMENTS.
	 *
	 * @param \DOMNode $node Node to check.
	 * @return bool
	 */
	private static function is_block_element( \DOMNode $node ): bool {
		return $node instanceof \DOMElement && in_array( strtolower( $node->tagName ), self::BLOCK_ELEMENTS, true );
	}

	/**
	 * Whether a child must start a new Markdown block (see end_block()).
	 *
	 * Any element that is or holds a code block does — an inline one too:
	 * otherwise `prefix<ins><div><pre>…` (an inline wrapper between the text
	 * and the block, where the inner convert_children() call has no output
	 * of its own to end) still produced "prefix```" (Codex review G1-2).
	 *
	 * Except an element that wraps its content in inline syntax (a link,
	 * <strong>, <em>, ...; writes_inline_syntax()): its content is joined
	 * into one line, where the code block becomes a code span between that
	 * syntax (inline_text()), so a blank line before it would only split the
	 * sentence it's in (Issue #94).
	 *
	 * Any other block element does when its parent is a block too, but not
	 * inside an inline element (<a>, <strong>, <span>, ...), where a blank
	 * line would split the Markdown construct around it: a Custom HTML card
	 * `<a href="…"><div>Title</div><div>Desc</div></a>` would become
	 * "[Title", a new paragraph, "Desc](…)" (review R2-1). Those blocks run
	 * on as before.
	 *
	 * @param \DOMNode $child     Child about to be converted.
	 * @param \DOMNode $container Its parent.
	 * @return bool
	 */
	private static function starts_new_block( \DOMNode $child, \DOMNode $container ): bool {
		if ( ! $child instanceof \DOMElement ) {
			return false;
		}

		if ( self::is_block_element( $child ) && self::is_block_element( $container ) ) {
			return true;
		}

		if ( self::writes_inline_syntax( $child ) ) {
			return false;
		}

		return 'pre' === strtolower( $child->tagName ) || $child->getElementsByTagName( 'pre' )->length > 0;
	}

	/**
	 * Whether convert_node() wraps an element's content in inline Markdown
	 * syntax: it's one of INLINE_SYNTAX_ELEMENTS, and an <a> has an href (an
	 * anchor without one passes its content through, see convert_node()).
	 *
	 * @param \DOMElement $node Element to check.
	 * @return bool
	 */
	private static function writes_inline_syntax( \DOMElement $node ): bool {
		$tag = strtolower( $node->tagName );

		if ( 'a' === $tag ) {
			return '' !== self::link_href( $node );
		}

		return in_array( $tag, self::INLINE_SYNTAX_ELEMENTS, true );
	}

	/**
	 * An <a>'s href attribute, trimmed ('' when it has none).
	 *
	 * @param \DOMElement $node The <a> element.
	 * @return string
	 */
	private static function link_href( \DOMElement $node ): string {
		return trim( (string) $node->getAttribute( 'href' ) );
	}

	/**
	 * Ends the output so far with a blank line, so the block element about
	 * to be appended starts a new Markdown block. Block elements only end
	 * their own output with one; inline content right before one (a stray
	 * <span> or text next to a <pre> in a Custom HTML block, a linked image
	 * before its <figcaption>) would otherwise run into it, e.g. "stray ```"
	 * — a fence that doesn't start its line, so every renderer, CommonMark
	 * included, reads the code sample after it as Markdown and its
	 * `<script>` as a raw element (Issue #81).
	 *
	 * @param string $out Output so far.
	 * @return string
	 */
	private static function end_block( string $out ): string {
		$out = rtrim( $out, ' ' );

		if ( '' === $out || "\n\n" === substr( $out, -2 ) ) {
			return $out;
		}

		return $out . ( "\n" === substr( $out, -1 ) ? "\n" : "\n\n" );
	}

	/**
	 * Whether a child is a whitespace-only text node whose output would land
	 * at the start of a Markdown line — the newlines `the_content` puts
	 * between blocks (e.g. "<p>…</p>\n\n<pre>…</pre>", or the first and
	 * last child of a core/group <div>), which convert_node() would turn
	 * into a ' ' prefixed to the next block's first line.
	 *
	 * CommonMark allows up to three spaces of indentation there, but
	 * Python-Markdown — even with its fenced_code/extra extension — only
	 * recognizes a fence or an ATX heading at column 0: an indented fence
	 * leaves the code to be parsed as Markdown, so a code sample's
	 * `<script>` renders as a raw element there (Issue #81). Such
	 * whitespace isn't displayed in HTML either, so it's dropped. Whitespace
	 * in the middle of a line (`<em>a</em> <em>b</em>`) is kept.
	 *
	 * @param \DOMNode $child     Child about to be converted.
	 * @param \DOMNode $container Its parent.
	 * @param string   $out       The parent's output so far.
	 * @return bool
	 */
	private static function is_line_start_whitespace( \DOMNode $child, \DOMNode $container, string $out ): bool {
		return $child instanceof \DOMText
			&& '' === trim( $child->wholeText, " \t\n\r\f" )
			&& self::at_line_start( $container, $out );
	}

	/**
	 * Converts the content of an element whose Markdown syntax must stay on
	 * one line — a link, emphasis, a heading, a <summary> — joining it into
	 * one line when it holds a code block, as convert_list() does for a list
	 * item.
	 *
	 * A fence there didn't work: the syntax after it ("```](…)", "```**")
	 * kept the closing fence from closing, so Python-Markdown parsed the
	 * code as Markdown, and a fence at the very start ("[```", "## ```")
	 * didn't open one, so CommonMark did too; a code sample with a blank
	 * line rendered its `<script>` as a raw element (Issue #94). Joined
	 * into one line, the fence becomes a code span, which every renderer
	 * reads there (its delimiter is longer than any backtick run in the
	 * code, see render_code_fence()). The element's own syntax keeps the
	 * span from starting a line or touching backticks outside it, which is
	 * why an <a> without an href, which writes none, doesn't use this.
	 *
	 * @param \DOMElement $node   The element.
	 * @param string      $indent Current nested-list indentation prefix (see convert_list()).
	 * @return string
	 */
	private static function inline_text( \DOMElement $node, string $indent ): string {
		$text = trim( self::convert_children( $node, $indent ) );

		if ( $node->getElementsByTagName( 'pre' )->length > 0 ) {
			$text = (string) preg_replace( '/\s+/', ' ', $text );
		}

		return $text;
	}

	/**
	 * Whether a node has an ancestor element with the given tag name.
	 *
	 * @param \DOMNode $node Node to check.
	 * @param string   $tag  Lowercase tag name.
	 * @return bool
	 */
	private static function has_ancestor( \DOMNode $node, string $tag ): bool {
		for ( $ancestor = $node->parentNode; $ancestor instanceof \DOMElement; $ancestor = $ancestor->parentNode ) {
			if ( strtolower( $ancestor->tagName ) === $tag ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Converts one node to its Markdown representation.
	 *
	 * @param \DOMNode $node   Node to convert.
	 * @param string   $indent Current nested-list indentation prefix (see convert_list()).
	 * @return string
	 */
	private static function convert_node( \DOMNode $node, string $indent ): string {
		if ( $node instanceof \DOMText ) {
			return self::escape_text( (string) preg_replace( '/\s+/', ' ', $node->wholeText ) );
		}

		if ( ! $node instanceof \DOMElement ) {
			return '';
		}

		$tag = strtolower( $node->tagName );

		switch ( $tag ) {
			case 'script':
			case 'style':
				return '';

			case 'br':
				return "  \n";

			case 'hr':
				return "\n---\n\n";

			case 'p':
			case 'figcaption':
				$text = self::escape_line_start( trim( self::convert_children( $node, $indent ) ) );
				return '' === $text ? '' : $text . "\n\n";

			case 'h1':
			case 'h2':
			case 'h3':
			case 'h4':
			case 'h5':
			case 'h6':
				$level = (int) substr( $tag, 1 );
				return str_repeat( '#', $level ) . ' ' . self::inline_text( $node, $indent ) . "\n\n";

			case 'strong':
			case 'b':
				$text = self::inline_text( $node, $indent );
				return '' === $text ? '' : '**' . $text . '**';

			case 'em':
			case 'i':
				$text = self::inline_text( $node, $indent );
				return '' === $text ? '' : '_' . $text . '_';

			case 'code':
				// A <code> inside <pre> is handled entirely by the 'pre' case
				// below (as a fenced block, or a code span in a quote); only a
				// standalone inline <code> gets backticks here.
				if ( $node->parentNode instanceof \DOMElement && 'pre' === strtolower( $node->parentNode->tagName ) ) {
					return self::convert_children( $node, $indent );
				}
				return self::render_inline_code( $node->textContent );

			case 'pre':
				// Python-Markdown reads no fence inside a quote, even with its
				// fenced_code or extra extension: the code was parsed as
				// Markdown there, and a sample with a blank line rendered its
				// `<script>` as a raw element (Issue #94). A code span is read
				// everywhere; its line endings become spaces, as in a list
				// item or a table cell.
				if ( self::has_ancestor( $node, 'blockquote' ) ) {
					$span = self::render_inline_code( $node->textContent );
					return '' === $span ? '' : $span . "\n\n";
				}
				return self::render_code_fence( $node->textContent ) . "\n\n";

			case 'summary':
				// core/details' <summary> has no separator of its own before
				// the InnerBlocks content that follows it; without one,
				// "<summary>What?</summary><p>Answer.</p>" concatenates into
				// "What?Answer." with the question/answer boundary lost.
				$text = self::inline_text( $node, $indent );
				return '' === $text ? '' : '**' . $text . '**' . "\n\n";

			case 'a':
				$href = self::link_href( $node );

				// An <a> without an href (an anchor) writes no Markdown syntax,
				// so it passes its content through as a <span> does. Joined
				// into one line by inline_text(), a code block in it became a
				// bare code span whose backticks ran into those of inline code
				// beside it, or a line that Python-Markdown's fenced_code read
				// as an opening fence ("``` { ```}"), and a code sample's
				// `<script>` rendered as a raw element (Issue #94 review).
				if ( '' === $href ) {
					return self::convert_children( $node, $indent );
				}

				$text = self::inline_text( $node, $indent );

				return '' === $text ? '' : '[' . $text . '](' . self::markdown_link_destination( $href ) . ')';

			case 'img':
				$src = trim( (string) $node->getAttribute( 'src' ) );

				if ( '' === $src ) {
					return '';
				}

				// alt is an arbitrary editable string, same as any DOMText
				// run — without escaping, an alt like "x](/other) [y" would
				// close this image's label early and start a second,
				// unintended image/link (Codex review). Its whitespace runs
				// are collapsed the way a DOMText run's are: a newline in it
				// split the label over two lines, and an alt of "x⏎~~~"
				// opened a fence there that a `~~~` line in a code sample
				// after it closed, leaving the rest of that sample's
				// `<script>` outside any fence (Issue #84).
				$alt = self::escape_text( trim( (string) preg_replace( '/\s+/', ' ', $node->getAttribute( 'alt' ) ) ) );
				return '![' . $alt . '](' . self::markdown_link_destination( $src ) . ")\n\n";

			case 'blockquote':
				$inner = trim( self::convert_children( $node, $indent ) );

				if ( '' === $inner ) {
					return '';
				}

				$quoted = implode(
					"\n",
					array_map(
						static function ( $line ) {
							return '> ' . self::escape_line_start( $line );
						},
						explode( "\n", $inner )
					)
				);
				return $quoted . "\n\n";

			case 'ul':
			case 'ol':
				return self::convert_list( $node, $tag, $indent ) . "\n";

			case 'table':
				return self::convert_table( $node ) . "\n";

			default:
				return self::convert_children( $node, $indent );
		}
	}

	/**
	 * Escapes characters in a plain-text run that would otherwise be
	 * (mis)read as Markdown syntax once this text sits next to the syntax
	 * this converter itself emits — e.g. literal text containing
	 * `[literal](not-a-link)` must not become an actual link. Only applied
	 * to DOMText nodes: text that this converter itself wraps in syntax
	 * (inline `<code>`/`<pre>` content, link/image targets) bypasses this
	 * text-node branch entirely and is emitted as-is.
	 *
	 * Public: Markdown_Output and Llms_Index reuse this same escaping for
	 * post titles they place inside their own Markdown (an H1 heading and a
	 * `[title](url)` link label, respectively) — the same class of
	 * "arbitrary editable string next to syntax this plugin emits" problem,
	 * just outside an HTML document this class is parsing.
	 *
	 * The text is plain text, i.e. already decoded (a DOMText value, or a
	 * title/term name passed through html_entity_decode()): a literal `<`,
	 * `>` or `&` here is a character the article actually contains, so it
	 * must not reach the Markdown as raw HTML or a character reference
	 * (Issue #79). Callers must not pass HTML-escaped text — `&amp;` would
	 * come out as the literal text "&amp;".
	 *
	 * `<`/`>` become `&lt;`/`&gt;`, and `&` becomes `&amp;` only where it
	 * starts a character reference (`&name;`, `&#123;`, `&#x1F;`), leaving
	 * the far more common "Q&A"/"AT&T" readable. Character references
	 * rather than backslash escapes: `\<`/`\&` are escapes only in
	 * CommonMark — Markdown.pl, PHP Markdown and Python-Markdown leave
	 * `\<script>` a raw <script> element — while every Markdown dialect
	 * renders a character reference as its character. `<` is escaped
	 * unconditionally because what follows it can't be checked per text
	 * node: `&lt;<em></em>script&gt;` is the two runs "<" and "script>",
	 * which only become `<script>` once concatenated. A reference split
	 * across two text nodes (`&<span>copy;</span>`) is missed, but a
	 * reference only ever renders as a character, never as markup.
	 *
	 * `{`/`}` are backslash-escaped too: Python-Markdown's attr_list (part
	 * of its extra extension) reads a `{: ... }` at the end of a heading or
	 * right after an inline element as that element's attributes, so a
	 * literal `{: onclick=alert(1) }` became an event handler (Issue #82).
	 * Unlike `\<`, `\{` is an escape in every dialect: CommonMark escapes
	 * any ASCII punctuation, and Markdown.pl, PHP Markdown and
	 * Python-Markdown all list `{`/`}` among their escapable characters.
	 *
	 * The control characters Python-Markdown deletes before parsing are
	 * removed first (see strip_parser_markers()).
	 *
	 * @param string $text Plain text.
	 * @return string
	 */
	public static function escape_text( string $text ): string {
		$escaped = str_replace(
			array( '\\', '`', '*', '_', '[', ']', '{', '}' ),
			array( '\\\\', '\\`', '\\*', '\\_', '\\[', '\\]', '\\{', '\\}' ),
			self::strip_parser_markers( $text )
		);

		// Before `<`/`>` are replaced, so the `&` of the `&lt;`/`&gt;` added
		// below isn't itself escaped.
		$escaped = (string) preg_replace( '/&(?=[A-Za-z][A-Za-z0-9]*;|#[0-9]{1,7};|#[xX][0-9a-fA-F]{1,6};)/', '&amp;', $escaped );

		return str_replace( array( '<', '>' ), array( '&lt;', '&gt;' ), $escaped );
	}

	/**
	 * Removes U+0002 and U+0003 (STX/ETX), which Python-Markdown deletes from
	 * its input before parsing it (it uses them as placeholders of its own).
	 *
	 * Left in, they made what this converter wrote differ from what
	 * Python-Markdown read once they were gone: one at the start of a line
	 * hid a "~~~" or a long code span after it from escape_line_start() and
	 * escape_code_span_line_start(), and one between backticks joined two
	 * runs — two code spans, or a run inside code that render_inline_code()
	 * or render_code_fence() measured as two shorter ones — so a code
	 * sample's `<script>` rendered as a raw element in Python-Markdown
	 * (Issue #107 review). They're removed from each piece of text and code
	 * before it's measured and joined, not from the output at the end, where
	 * removing them would itself join backtick runs. A `&#2;` in a post
	 * survives kses and the_content; whether it reaches here depends on the
	 * libxml2 version (2.13 drops it while parsing the HTML, 2.15 keeps it).
	 *
	 * @param string $text Text or code.
	 * @return string
	 */
	private static function strip_parser_markers( string $text ): string {
		return str_replace( array( "\u{2}", "\u{3}" ), '', $text );
	}

	/**
	 * Wraps a link/image destination in CommonMark's `<...>` angle-bracket
	 * form instead of emitting it bare inside `(...)`. A bare destination
	 * containing an unbalanced `)` — a real possibility in an arbitrary
	 * `href`/`src` — closes the Markdown link/image early, corrupting it;
	 * the angle-bracket form tolerates parentheses freely and only needs
	 * its own literal `<`/`>` escaped (Copilot review).
	 *
	 * Public: Llms_Index reuses this for the `url`/`markdown_url` values a
	 * `saai_llms_index_items` callback supplies — a public filter can't be
	 * trusted to hand back a value free of the same characters (Copilot
	 * review).
	 *
	 * ASCII tabs and newlines are removed first: the `<...>` form can't
	 * contain a line ending, so an href of "img⏎src=x⏎onerror=alert(1)"
	 * left the link unparsed and CommonMark read the destination as a raw
	 * `<img onerror>` tag instead (Issue #84). Removing them doesn't change
	 * where the link goes — the WHATWG URL parser, which browsers use,
	 * removes every ASCII tab and newline from a URL before parsing it.
	 *
	 * @param string $url The href/src attribute value.
	 * @return string
	 */
	public static function markdown_link_destination( string $url ): string {
		$url = str_replace( array( "\t", "\n", "\r" ), '', $url );

		return '<' . str_replace( array( '\\', '<', '>' ), array( '\\\\', '\\<', '\\>' ), $url ) . '>';
	}

	/**
	 * Escapes a leading block-syntax marker at the very start of an
	 * assembled line — a heading `#`, blockquote `>`, list `-`/`+`, thematic
	 * break `---` (a `-` followed by another), code fence `~~~`, or
	 * ordered-list `1.`/`1)` — so literal text that happens to start with
	 * one (e.g. a paragraph that is itself just the sentence "- reminder:
	 * ...") isn't misread as that construct once emitted. escape_text()
	 * can't do this itself: it runs per DOMText node, with no notion of
	 * whether its text ends up at the start of the final rendered line —
	 * this instead runs once on each fully assembled paragraph/list-item/
	 * blockquote line, in convert_node()/convert_list(), and on the inline
	 * content convert_children() places at the start of a line (text or an
	 * inline element directly in a <div>, or after a block or a <br>).
	 *
	 * Asterisk/underscore-based markers aren't handled here because
	 * escape_text() already escapes every literal `*`/`_`, unconditionally
	 * and everywhere, which already prevents them from being read as a
	 * list marker or emphasis.
	 *
	 * A tilde fence `~~~` gets its first `~` as a character reference
	 * instead: Python-Markdown doesn't treat `\~` as an escape. Text that
	 * opened a fence would otherwise take the converter's own code block
	 * that follows into it, and a `~~~` line in that code sample would
	 * close it and put the rest of the sample — its `<script>` — outside
	 * any fence (Codex review G3-2). Backtick fences need nothing here:
	 * escape_text() already escapes every literal backtick (a code span that
	 * starts a line at column 0 is escape_code_span_line_start()'s job).
	 *
	 * An ordered-list marker gets its `.`/`)` escaped ("1\. "), not the
	 * digits: a backslash only escapes punctuation, so "\1. " showed the
	 * backslash — now also on the "1. Install" lines after a <br> that
	 * convert_children() escapes (Codex review G2-1).
	 *
	 * @param string $line One fully assembled line of output.
	 * @return string
	 */
	private static function escape_line_start( string $line ): string {
		$line = (string) preg_replace( '/^(#{1,6}(?=\s|$)|>|\+(?=\s|$)|-(?=[\s-]|$))/', '\\\\$1', $line );
		$line = (string) preg_replace( '/^~(?=~~)/', '&#126;', $line );

		return (string) preg_replace( '/^(\d+)([.)])(?=\s|$)/', '$1\\\\$2', $line );
	}

	/**
	 * Puts `&#32;` before a code span that starts a line at column 0 with a
	 * delimiter of three or more backticks (inline code that itself holds
	 * "``").
	 *
	 * Python-Markdown's fenced_code reads such a line as an opening fence
	 * with an attribute list or hl_lines (```` ``` {attrs} ```` /
	 * ```` ``` hl_lines="…" ````) when it ends with `}`, or when a `"` or `'`
	 * closes the hl_lines value there or on a later line: the code span's
	 * own closing backticks fit inside either. The next real fence then
	 * closed it, and the code block after that fence was parsed as Markdown,
	 * so a code sample's `<script>` rendered as a raw element (Issue #107).
	 * CommonMark isn't affected: a backtick fence's info string can't
	 * contain a backtick.
	 *
	 * Only a code span is touched: in its line, the backticks are followed
	 * by its code, while a fence from render_code_fence() ends its line
	 * there. A literal backtick can't start the line either, as escape_text()
	 * writes it as "\`". The delimiter can't become a character reference
	 * itself (the span would no longer close), and a plain space at the
	 * start would be trimmed away; `&#32;` renders as the space that HTML
	 * doesn't display at the start of a paragraph or after a line break —
	 * the same approach as escape_line_start()'s `&#126;~~`.
	 *
	 * Applied only to the inline content convert_children() places at the
	 * start of a line, which includes a paragraph's first line (only inline
	 * code writes a code span outside a list item, quote or one-line
	 * construct), not on every line escape_line_start() handles: a list
	 * item's or quote's line starts with its marker, and a code block there
	 * becomes a code span starting with "```" (convert_list(), the `pre`
	 * case) that needs no escaping. Inline content at the start of a block
	 * element (a paragraph, heading, <summary>, quote, <div>, ...) still
	 * gets one inside a list item, quote or table cell, where it isn't at
	 * column 0, as convert_children() sees that start as a line start; it
	 * isn't displayed. Inline content directly in an <li> or a table cell
	 * gets none: convert_list() converts an item's children without
	 * convert_children(), and a cell isn't one of BLOCK_ELEMENTS.
	 *
	 * @param string $line One fully assembled line of output.
	 * @return string
	 */
	private static function escape_code_span_line_start( string $line ): string {
		return (string) preg_replace( '/^(?=`{3,}[^`\n])/', '&#32;', $line );
	}

	/**
	 * Builds a fenced code block whose fence is longer than the longest run
	 * of backticks already present in the code — a fixed ` ``` ` fence
	 * would otherwise be closed early by a code sample that itself contains
	 * a triple-backtick sequence (e.g. an article about Markdown syntax
	 * demonstrating a fenced code block), silently turning the remainder of
	 * that code into ordinary Markdown and starting a stray new block at
	 * the original closing fence.
	 *
	 * Line endings are normalized to "\n" first: the fence's lines are still
	 * handled as "\n"-separated afterwards (a table cell turns each into a
	 * space), but every renderer also ends a line at a lone "\r", so code
	 * containing one (`&#13;` survives kses and the_content) split the table
	 * row or, back when a quote held fences, left the rest of that line
	 * outside the quote's fence, and its `<img onerror>` rendered as raw HTML
	 * (Issue #84 review R1-1).
	 *
	 * Used for a code block outside a quote. Inside one, and inside a link,
	 * emphasis, a heading, a list item or a table cell, the code ends up as a
	 * code span on one line instead (convert_node()'s `pre` case,
	 * inline_text(), convert_list(), escape_table_cell()) — Issue #94.
	 *
	 * @param string $code Raw <pre> text content.
	 * @return string
	 */
	private static function render_code_fence( string $code ): string {
		$code = trim( (string) preg_replace( '/\r\n?/', "\n", self::strip_parser_markers( $code ) ), "\n" );

		$fence = str_repeat( '`', max( 3, self::longest_backtick_run( $code ) + 1 ) );

		return $fence . "\n" . $code . "\n" . $fence;
	}

	/**
	 * Wraps inline code in a backtick delimiter longer than the longest run
	 * of backticks already present in it — a fixed single backtick would
	 * otherwise be closed early by code containing its own backtick (e.g.
	 * `<code>a`b</code>`, which a fixed `` `a`b` `` delimiter would split at
	 * the first one), the same class of problem render_code_fence() solves
	 * for fenced blocks. Per CommonMark, code that starts or ends with a
	 * backtick additionally needs a padding space on that side so the
	 * delimiter itself isn't misread as touching the code's own backtick.
	 *
	 * Each line ending in the code becomes a space, so the span stays on one
	 * line: a newline let the line after it start Markdown syntax of its
	 * own (in a heading, it ended the heading there), and a blank line
	 * ended the paragraph, so the span never closed and its `<img onerror>`
	 * rendered as raw HTML in every renderer, CommonMark included (Issue
	 * #84). CommonMark itself shows a line ending in a code span as a space,
	 * so this doesn't change what the code looks like.
	 *
	 * Also used for a <pre> inside a quote, where Python-Markdown reads no
	 * fence (Issue #94).
	 *
	 * Empty (or whitespace-only) code writes nothing: "``" isn't a code span
	 * but a run of two backticks, which paired with a "``" in a later code
	 * span on the same line — an empty <pre> in a quote inside a list item,
	 * or an empty inline <code> — ending that span early and leaving the
	 * rest of its code, `<script>` included, to render as raw HTML (Issue
	 * #94 review).
	 *
	 * @param string $code Raw text content of an inline <code>, or of a <pre> in a quote.
	 * @return string
	 */
	private static function render_inline_code( string $code ): string {
		$code = (string) preg_replace( '/\r\n?|\n/', ' ', trim( self::strip_parser_markers( $code ) ) );

		if ( '' === $code ) {
			return '';
		}

		$delimiter = str_repeat( '`', max( 1, self::longest_backtick_run( $code ) + 1 ) );
		$padding   = ( '' !== $code && ( '`' === $code[0] || '`' === substr( $code, -1 ) ) ) ? ' ' : '';

		return $delimiter . $padding . $code . $padding . $delimiter;
	}

	/**
	 * The length of the longest run of consecutive backticks in a string.
	 *
	 * @param string $text Text to scan.
	 * @return int
	 */
	private static function longest_backtick_run( string $text ): int {
		$longest_run = 0;

		if ( preg_match_all( '/`+/', $text, $matches ) ) {
			foreach ( $matches[0] as $run ) {
				$longest_run = max( $longest_run, strlen( $run ) );
			}
		}

		return $longest_run;
	}

	/**
	 * Converts a <ul>/<ol>, recursing into nested lists so they render
	 * indented beneath their parent item.
	 *
	 * A nested list is indented to align with the first character *after*
	 * its parent item's own marker and separating space (`$indent` already
	 * carries that from the caller) — not a flat 2 spaces per level. Per
	 * CommonMark, an ordered list's marker width varies ("1. " is 3
	 * columns, "10. " is 4), so a flat indent under-indents a nested list
	 * enough that some parsers read it as a new top-level list instead of
	 * a child of the item above it.
	 *
	 * @param \DOMElement $list_node The <ul> or <ol> element.
	 * @param string      $tag       'ul' or 'ol'.
	 * @param string      $indent    This list's own indentation prefix (empty at the top level).
	 * @return string
	 */
	private static function convert_list( \DOMElement $list_node, string $tag, string $indent ): string {
		$out   = '';
		$index = self::list_start( $list_node, $tag );

		foreach ( $list_node->childNodes as $child ) {
			if ( ! $child instanceof \DOMElement || 'li' !== strtolower( $child->tagName ) ) {
				continue;
			}

			$marker       = 'ol' === $tag ? $index . '.' : '-';
			$child_indent = $indent . str_repeat( ' ', strlen( $marker ) + 1 );
			$nested       = '';
			$text         = '';

			foreach ( $child->childNodes as $li_child ) {
				if ( $li_child instanceof \DOMElement && in_array( strtolower( $li_child->tagName ), array( 'ul', 'ol' ), true ) ) {
					$nested .= self::convert_list( $li_child, strtolower( $li_child->tagName ), $child_indent );
				} else {
					$markdown = self::convert_node( $li_child, $child_indent );
					$text    .= self::backtick_separator( $text, $markdown ) . $markdown;
				}
			}

			$line = self::escape_line_start( trim( (string) preg_replace( '/\s+/', ' ', $text ) ) );

			if ( '' !== $line || '' !== $nested ) {
				$out .= $indent . $marker . ' ' . $line . "\n";
			}

			$out .= $nested;
			++$index;
		}

		return $out;
	}

	/**
	 * Resolves an <ol>'s starting number from its `start` attribute
	 * (defaulting to 1, same as the browser/HTML default, and for <ul>,
	 * which has no such attribute).
	 *
	 * @param \DOMElement $list_node The <ul> or <ol> element.
	 * @param string      $tag       'ul' or 'ol'.
	 * @return int
	 */
	private static function list_start( \DOMElement $list_node, string $tag ): int {
		if ( 'ol' !== $tag || ! $list_node->hasAttribute( 'start' ) ) {
			return 1;
		}

		$start = filter_var( $list_node->getAttribute( 'start' ), FILTER_VALIDATE_INT );

		return false !== $start ? $start : 1;
	}

	/**
	 * Converts a <table> to a Markdown pipe table using its first row as the
	 * header (Markdown tables have no concept of a bodyless header, so a
	 * <table> without any rows simply produces no output).
	 *
	 * @param \DOMElement $table The <table> element.
	 * @return string
	 */
	private static function convert_table( \DOMElement $table ): string {
		$rows = array();

		foreach ( $table->getElementsByTagName( 'tr' ) as $row ) {
			$cells = array();

			foreach ( $row->childNodes as $cell ) {
				if ( $cell instanceof \DOMElement && in_array( strtolower( $cell->tagName ), array( 'td', 'th' ), true ) ) {
					$cells[] = self::escape_table_cell( trim( self::convert_children( $cell, '' ) ) );
				}
			}

			if ( $cells ) {
				$rows[] = $cells;
			}
		}

		if ( ! $rows ) {
			return '';
		}

		$header = array_shift( $rows );
		$out    = '| ' . implode( ' | ', $header ) . " |\n";
		$out   .= '| ' . implode( ' | ', array_fill( 0, count( $header ), '---' ) ) . " |\n";

		foreach ( $rows as $row ) {
			$out .= '| ' . implode( ' | ', $row ) . " |\n";
		}

		return $out;
	}

	/**
	 * Escapes characters that would otherwise break a Markdown table cell's
	 * `|`-delimited structure. A "\r" ends the row's line just as "\n" does
	 * (Issue #84 review R1-1).
	 *
	 * @param string $text Cell text.
	 * @return string
	 */
	private static function escape_table_cell( string $text ): string {
		return str_replace( array( "\r", "\n", '|' ), array( ' ', ' ', '\\|' ), $text );
	}
}
