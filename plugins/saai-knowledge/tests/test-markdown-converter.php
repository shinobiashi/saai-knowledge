<?php
/**
 * Tests for Markdown_Converter's HTML-to-Markdown conversion.
 *
 * @package SAAI\Knowledge
 */

use SAAI\Knowledge\Markdown_Converter;

/**
 * Class Test_Markdown_Converter.
 */
class Test_Markdown_Converter extends WP_UnitTestCase {

	/**
	 * Empty input converts to an empty string.
	 */
	public function test_empty_input_returns_empty_string() {
		$this->assertSame( '', Markdown_Converter::convert( '' ) );
		$this->assertSame( '', Markdown_Converter::convert( '   ' ) );
	}

	/**
	 * Paragraphs become plain text blocks separated by a blank line.
	 */
	public function test_paragraphs_are_separated_by_blank_line() {
		$markdown = Markdown_Converter::convert( '<p>First.</p><p>Second.</p>' );

		$this->assertSame( "First.\n\nSecond.\n", $markdown );
	}

	/**
	 * Headings map to the matching number of '#' characters.
	 */
	public function test_headings_map_to_hash_prefixes() {
		$markdown = Markdown_Converter::convert( '<h2>Section</h2><h3>Subsection</h3>' );

		$this->assertStringContainsString( "## Section\n", $markdown );
		$this->assertStringContainsString( "### Subsection\n", $markdown );
	}

	/**
	 * Bold/italic and links use standard Markdown emphasis/link syntax.
	 */
	public function test_emphasis_and_links() {
		$markdown = Markdown_Converter::convert( '<p><strong>bold</strong> <em>italic</em> <a href="https://example.com">a link</a></p>' );

		$this->assertStringContainsString( '**bold**', $markdown );
		$this->assertStringContainsString( '_italic_', $markdown );
		$this->assertStringContainsString( '[a link](<https://example.com>)', $markdown );
	}

	/**
	 * An unordered list becomes '- ' bullet lines.
	 */
	public function test_unordered_list() {
		$markdown = Markdown_Converter::convert( '<ul><li>One</li><li>Two</li></ul>' );

		$this->assertStringContainsString( "- One\n", $markdown );
		$this->assertStringContainsString( "- Two\n", $markdown );
	}

	/**
	 * An ordered list is numbered, and a nested list under one item is
	 * indented beneath it.
	 */
	public function test_ordered_list_with_nested_sublist_is_indented() {
		$markdown = Markdown_Converter::convert( '<ol><li>Parent<ul><li>Child</li></ul></li><li>Second</li></ol>' );

		$this->assertStringContainsString( "1. Parent\n", $markdown );
		// 3 spaces: the width of the parent's own "1. " marker, not a flat
		// 2-space-per-level indent (see test_nested_list_indent_matches_two_digit_marker_width()).
		$this->assertStringContainsString( "   - Child\n", $markdown );
		$this->assertStringContainsString( "2. Second\n", $markdown );
	}

	/**
	 * A blockquote's lines are each prefixed with '> '.
	 */
	public function test_blockquote_is_prefixed() {
		$markdown = Markdown_Converter::convert( '<blockquote><p>Quoted text.</p></blockquote>' );

		$this->assertStringContainsString( '> Quoted text.', $markdown );
	}

	/**
	 * A <pre><code> block becomes a fenced code block, and its contents are
	 * not otherwise re-processed as Markdown (e.g. asterisks stay literal).
	 */
	public function test_pre_code_becomes_fenced_block() {
		$markdown = Markdown_Converter::convert( '<pre><code>$x = 1 * 2;</code></pre>' );

		$this->assertStringContainsString( "```\n\$x = 1 * 2;\n```", $markdown );
	}

	/**
	 * An inline <code> (not inside <pre>) is wrapped in backticks.
	 */
	public function test_inline_code_uses_backticks() {
		$markdown = Markdown_Converter::convert( '<p>Run <code>wp cli</code> now.</p>' );

		$this->assertStringContainsString( '`wp cli`', $markdown );
	}

	/**
	 * Inline code containing its own backtick uses a longer delimiter (with
	 * padding spaces, per CommonMark, since the code starts/ends with a
	 * backtick) instead of a fixed single backtick that would close the
	 * span early (Codex review).
	 */
	public function test_inline_code_with_backtick_uses_longer_padded_delimiter() {
		$markdown = Markdown_Converter::convert( '<p><code>a`b</code></p>' );

		$this->assertStringContainsString( '``a`b``', $markdown );
	}

	/**
	 * A table becomes a pipe table with a header separator row, and a pipe
	 * character inside a cell is escaped so it can't be mistaken for a
	 * column boundary.
	 */
	public function test_table_becomes_pipe_table_with_escaped_pipes() {
		$markdown = Markdown_Converter::convert( '<table><tr><th>A</th><th>B</th></tr><tr><td>1</td><td>x | y</td></tr></table>' );

		$this->assertStringContainsString( "| A | B |\n", $markdown );
		$this->assertStringContainsString( "| --- | --- |\n", $markdown );
		$this->assertStringContainsString( '| 1 | x \\| y |', $markdown );
	}

	/**
	 * An image becomes a Markdown image reference using its alt text.
	 */
	public function test_image_uses_alt_text() {
		$markdown = Markdown_Converter::convert( '<img src="https://example.com/a.png" alt="A description">' );

		$this->assertStringContainsString( '![A description](<https://example.com/a.png>)', $markdown );
	}

	/**
	 * An unescaped ']'/'[' in alt text would close the image's label early
	 * and start a second, unintended image/link (Codex review).
	 */
	public function test_image_alt_text_is_escaped() {
		$markdown = Markdown_Converter::convert( '<img src="https://example.com/a.png" alt="x](/other) [y">' );

		$this->assertStringContainsString( '![x\\](/other) \\[y](<https://example.com/a.png>)', $markdown );
	}

	/**
	 * A link/image destination containing an unbalanced ')' would otherwise
	 * close the Markdown link/image early — CommonMark's `<...>`
	 * angle-bracket destination form tolerates parentheses freely (Copilot
	 * review).
	 */
	public function test_link_and_image_destinations_with_parentheses_are_wrapped_in_angle_brackets() {
		$link_markdown = Markdown_Converter::convert( '<a href="https://example.com/wiki/Foo_(bar)">link</a>' );
		$this->assertStringContainsString( '[link](<https://example.com/wiki/Foo_(bar)>)', $link_markdown );

		$image_markdown = Markdown_Converter::convert( '<img src="https://example.com/a_(1).png" alt="alt">' );
		$this->assertStringContainsString( '![alt](<https://example.com/a_(1).png>)', $image_markdown );
	}

	/**
	 * A line ending in inline code becomes a space, so the code span stays on
	 * one line: a blank line in it ended the paragraph before the span
	 * closed, and a newline in a heading ended the heading, so the code's
	 * `<img onerror>` rendered as raw HTML in every renderer (Issue #84).
	 */
	public function test_inline_code_line_endings_become_spaces() {
		$paragraph = Markdown_Converter::convert( "<p>Run <code>a\n\n&lt;img src=x onerror=alert(1)&gt;</code> now.</p>" );
		$this->assertSame( "Run `a  <img src=x onerror=alert(1)>` now.\n", $paragraph );

		$heading = Markdown_Converter::convert( "<h2>Install <code>a\r\n&lt;img src=x onerror=alert(1)&gt;</code></h2>" );
		$this->assertSame( "## Install `a <img src=x onerror=alert(1)>`\n", $heading );
	}

	/**
	 * ASCII tabs and newlines are removed from a link/image destination: the
	 * `<...>` form can't contain a line ending, so the link went unparsed and
	 * CommonMark read the destination as a raw `<img onerror>` tag (Issue
	 * #84). Browsers remove them from a URL too, so the target is the same.
	 */
	public function test_link_destination_drops_ascii_tabs_and_newlines() {
		$markdown = Markdown_Converter::convert( '<p><a href="img&#10;src=x&#10;onerror=alert(1)">t</a></p>' );
		$this->assertSame( "[t](<imgsrc=xonerror=alert(1)>)\n", $markdown );

		$this->assertSame( '<https://example.com/a/b/c>', Markdown_Converter::markdown_link_destination( "https://example.com/a\t/b\r\n/c" ) );
	}

	/**
	 * A lone "\r" in a code block stays inside a quote and a table cell:
	 * renderers also end a line at "\r", so the rest of the line left the
	 * quote's fence or split the row, and its `<img onerror>` rendered as
	 * raw HTML (Issue #84 review R1-1). Both now hold the code as a code
	 * span on one line, with a space for each line ending (Issue #94).
	 */
	public function test_code_block_carriage_returns_stay_inside_a_quote_and_a_table_cell() {
		$code = 'a&#13;&lt;img src=x onerror=alert(1)&gt;&#13;&#10;b';

		$this->assertSame(
			"> `a <img src=x onerror=alert(1)> b`\n",
			Markdown_Converter::convert( '<blockquote class="wp-block-quote"><pre><code>' . $code . '</code></pre></blockquote>' )
		);

		$table = Markdown_Converter::convert( '<table><tr><th>A</th></tr><tr><td><pre>' . $code . '</pre></td></tr></table>' );

		$this->assertStringContainsString( "| ``` a <img src=x onerror=alert(1)> b ``` |\n", $table );
		$this->assertStringNotContainsString( "\r", $table );
	}

	/**
	 * Whitespace runs in alt text collapse to one space, as in a text run:
	 * an alt of "x⏎~~~" opened a fence on its second line that a `~~~` line
	 * in the code sample after it closed, so the rest of that sample's
	 * `<script>` rendered as raw HTML (Issue #84).
	 */
	public function test_image_alt_text_whitespace_is_collapsed() {
		$markdown = Markdown_Converter::convert( '<img src="https://example.com/a.png" alt="x&#10;~~~&#9; y">' );

		$this->assertStringContainsString( '![x ~~~ y](<https://example.com/a.png>)', $markdown );
	}

	/**
	 * <script>/<style> contents are dropped entirely, not leaked as text.
	 */
	public function test_script_and_style_are_stripped() {
		$markdown = Markdown_Converter::convert( '<p>Visible</p><script>alert(1)</script><style>.a{color:red}</style>' );

		$this->assertStringContainsString( 'Visible', $markdown );
		$this->assertStringNotContainsString( 'alert', $markdown );
		$this->assertStringNotContainsString( 'color:red', $markdown );
	}

	/**
	 * A <pre><code> block's own leading indentation (e.g. an indented
	 * Python/YAML snippet) survives conversion — only the wrapping
	 * newline(s) around the block are trimmed, not whitespace that's part
	 * of the code itself (Codex review).
	 */
	public function test_pre_code_preserves_leading_indentation_on_first_line() {
		$markdown = Markdown_Converter::convert( "<pre><code>    def foo():\n        return 1</code></pre>" );

		$this->assertStringContainsString( "```\n    def foo():\n        return 1\n```", $markdown );
	}

	/**
	 * The newlines the_content puts between blocks don't indent the next
	 * block: Python-Markdown (even with fenced_code) only recognizes a
	 * fence or an ATX heading at column 0, so " ```" left the code's
	 * <script> to render as a raw element there (Issue #81).
	 */
	public function test_block_separating_whitespace_does_not_indent_the_next_block() {
		$html = "<p>Intro</p>\n\n<pre class=\"wp-block-code\"><code>&lt;script&gt;alert(1)&lt;/script&gt;</code></pre>\n\n<h2>Next</h2>\n\n<p>After</p>";

		$this->assertSame( "Intro\n\n```\n<script>alert(1)</script>\n```\n\n## Next\n\nAfter\n", Markdown_Converter::convert( $html ) );
	}

	/**
	 * Whitespace that is the first child of a container (core/group's
	 * <div>, core/details) doesn't indent the container's first block
	 * either, even though nothing precedes it in the container's own output
	 * (Issue #81).
	 */
	public function test_whitespace_at_the_start_of_a_container_does_not_indent_its_first_block() {
		$code = '<pre><code>&lt;b&gt;x&lt;/b&gt;</code></pre>';

		$this->assertSame(
			"Intro\n\n```\n<b>x</b>\n```\n\nAfter\n",
			Markdown_Converter::convert( "<p>Intro</p>\n\n<div class=\"wp-block-group\">\n" . $code . "\n</div>\n\n<p>After</p>" )
		);
		$this->assertSame(
			"**Q**\n\n```\n<b>x</b>\n```\n",
			Markdown_Converter::convert( "<details><summary>Q</summary>\n" . $code . "\n</details>" )
		);
	}

	/**
	 * A code block after a list, or inside a blockquote, starts at the
	 * start of its line (after the "> " prefix in a blockquote) (Issue #81).
	 * In a blockquote it's a code span (Issue #94).
	 */
	public function test_code_after_a_list_or_inside_a_quote_starts_at_the_line_start() {
		$code = '<pre><code>&lt;b&gt;x&lt;/b&gt;</code></pre>';

		$this->assertSame(
			"- a\n- b\n\n```\n<b>x</b>\n```\n",
			Markdown_Converter::convert( "<ul><li>a</li><li>b</li></ul>\n\n" . $code )
		);
		$this->assertSame(
			"> q\n> \n> `<b>x</b>`\n",
			Markdown_Converter::convert( "<blockquote class=\"wp-block-quote\">\n<p>q</p>\n" . $code . "\n</blockquote>" )
		);
	}

	/**
	 * A code block anywhere inside a quote is a code span on a line of its
	 * own, its line endings spaces: Python-Markdown reads no fence inside a
	 * quote even with its fenced_code or extra extension, so a sample with
	 * a blank line rendered its `<script>` as a raw element (Issue #94).
	 * The delimiter is longer than any backtick run in the code, the code
	 * stays apart from the text around it, and a list before it in the same
	 * quote (after which an indented code block would continue the item)
	 * changes nothing.
	 */
	public function test_code_block_inside_a_quote_is_a_code_span() {
		$code = "<pre><code>a\n\n&lt;script&gt;y&lt;/script&gt;</code></pre>";

		$this->assertSame(
			"> q\n> \n> `a  <script>y</script>`\n> \n> after\n",
			Markdown_Converter::convert( '<blockquote class="wp-block-quote"><p>q</p>' . $code . '<p>after</p></blockquote>' )
		);
		$this->assertSame(
			"> ```a``b```\n",
			Markdown_Converter::convert( '<blockquote><pre>a``b</pre></blockquote>' )
		);
		$this->assertSame(
			"> `` `a` ``\n",
			Markdown_Converter::convert( '<blockquote><pre>`a`</pre></blockquote>' )
		);
		$this->assertSame(
			"> `a  <script>y</script>`\n",
			Markdown_Converter::convert( '<blockquote><div class="wp-block-group">' . $code . '</div></blockquote>' )
		);
		$this->assertSame(
			"> \\- i\n> \n> `a  <script>y</script>`\n",
			Markdown_Converter::convert( '<blockquote><ul><li>i</li></ul>' . $code . '</blockquote>' )
		);
		$this->assertStringEndsWith(
			"\\> `a  <script>y</script>`\n",
			Markdown_Converter::convert( '<blockquote><p>outer</p><blockquote><p>inner</p>' . $code . '</blockquote></blockquote>' )
		);
		$this->assertSame( "> q\n", Markdown_Converter::convert( '<blockquote><p>q</p><pre></pre><pre> </pre></blockquote>' ) );
		$this->assertSame( "> a\n> \n> b\n", Markdown_Converter::convert( "<blockquote><p>a</p><pre>\n</pre><p>b</p></blockquote>" ) );
	}

	/**
	 * A quote's code span stays one when the quote is joined into a line —
	 * in a list item, a table cell or a link — or holds a list item or a
	 * link itself. An empty <pre> in such a quote writes nothing: its "``"
	 * paired with the "``" in the next code sample and ended that span
	 * early, so the sample's `<script>` rendered as raw HTML in every
	 * renderer (Issue #94 review).
	 */
	public function test_quoted_code_joined_into_a_line_stays_a_code_span() {
		$code = "<pre><code>a\n\n&lt;script&gt;y&lt;/script&gt;</code></pre>";
		$tick = "<pre>a`` \n\n&lt;script&gt;y&lt;/script&gt;</pre>";

		$this->assertSame(
			"- \\> ```a`` <script>y</script>```\n",
			Markdown_Converter::convert( '<ul><li><blockquote><pre></pre>' . $tick . '</blockquote></li></ul>' )
		);
		$this->assertSame(
			"| H |\n| --- |\n| > ```a``   <script>y</script>``` |\n",
			Markdown_Converter::convert( '<table><tr><th>H</th></tr><tr><td><blockquote><pre> </pre>' . $tick . '</blockquote></td></tr></table>' )
		);
		$this->assertSame(
			"- \\> `a <script>y</script>`\n",
			Markdown_Converter::convert( '<ul><li><blockquote>' . $code . '</blockquote></li></ul>' )
		);
		$this->assertSame(
			"> \\- i`a <script>y</script>`\n",
			Markdown_Converter::convert( '<blockquote><ul><li>i' . $code . '</li></ul></blockquote>' )
		);
		$this->assertSame(
			"> [t `a <script>y</script>`](<https://example.com/>)\n",
			Markdown_Converter::convert( '<blockquote><p><a href="https://example.com/">t' . $code . '</a></p></blockquote>' )
		);
		$this->assertSame(
			"[> `a <script>y</script>`](<https://example.com/>)\n",
			Markdown_Converter::convert( '<p><a href="https://example.com/"><blockquote>' . $code . '</blockquote></a></p>' )
		);
	}

	/**
	 * An empty inline <code> writes nothing: "``" isn't a code span but a
	 * run of two backticks, which paired with the "``" in a later code span
	 * of the same paragraph, so the rest of that span's code rendered as raw
	 * HTML (Issue #94 review).
	 */
	public function test_empty_inline_code_writes_nothing() {
		$this->assertSame(
			"and ```a`` <script>y</script>```\n",
			Markdown_Converter::convert( '<p><code></code> and <code>a`` &lt;script&gt;y&lt;/script&gt;</code></p>' )
		);
	}

	/**
	 * A code span that starts a line at column 0 with three or more
	 * backticks gets `&#32;` before it: Python-Markdown's fenced_code read
	 * such a line ending in `}` or `"` as an opening fence with an attribute
	 * list or hl_lines, closed it at the next real fence, and parsed the code
	 * block after that as Markdown, so its `<script>` rendered as raw HTML
	 * (Issue #107).
	 */
	public function test_code_span_starting_a_line_with_three_backticks_gets_a_leading_space_reference() {
		$code = "<pre><code>a\n\n&lt;script&gt;y&lt;/script&gt;</code></pre>";

		$this->assertSame(
			"&#32;``` {`` ```\\}\n\n```\na\n\n<script>y</script>\n```\n",
			Markdown_Converter::convert( '<p><code>{``</code>}</p>' . $code )
		);
		$this->assertSame(
			"&#32;``` a hl_lines=\"`` ```\"\n",
			Markdown_Converter::convert( '<p><code>a hl_lines="``</code>"</p>' )
		);
		$this->assertSame(
			"&#32;``` a hl_lines='`` ```'\n",
			Markdown_Converter::convert( "<p><code>a hl_lines='``</code>'</p>" )
		);
		$this->assertSame(
			"![i](<i.png>)\n\n&#32;``` {`` ```\\}\n",
			Markdown_Converter::convert( '<figure><img src="i.png" alt="i"><figcaption><code>{``</code>}</figcaption></figure>' )
		);

		// Inline content that convert_children() places at the start of a
		// line: after a <br>, after a block, and through a wrapper.
		$this->assertSame(
			"x  \n&#32;``` {`` ```\\}\n",
			Markdown_Converter::convert( '<div>x<br><code>{``</code>}</div>' )
		);
		$this->assertSame(
			"x\n\n&#32;``` {`` ```\\}\n",
			Markdown_Converter::convert( '<div><p>x</p><span><code>{``</code>}</span></div>' )
		);
		$this->assertSame(
			"x  \n&#32;``` {`` ```\\}\n",
			Markdown_Converter::convert( '<p>x<br><a name="n"><code>{``</code></a>}</p>' )
		);

		// A wrapper whose content starts with a space: the space is trimmed
		// before the escape, or the code span would still start the line.
		$this->assertSame(
			"&#32;``` {`` ```\\}\n",
			Markdown_Converter::convert( '<div><span> <code>{``</code></span>}</div>' )
		);
	}

	/**
	 * U+0002 and U+0003, which Python-Markdown deletes before parsing, are
	 * removed from text and code: left in, one at the start of a line hid a
	 * "~~~" or a long code span from the line-start escapes once it was gone,
	 * and one between backticks joined two runs, so a code delimiter or
	 * fence was no longer longer than the code's own backticks, and a code
	 * sample's `<script>` rendered as raw HTML (Issue #107 review). libxml2
	 * 2.13 already drops them while parsing the HTML, so the functions that
	 * handle text and code are called directly.
	 */
	public function test_characters_python_markdown_deletes_are_removed() {
		$this->assertSame( '~~~ \\{', Markdown_Converter::escape_text( "\u{2}~~~ \u{3}{" ) );

		$inline = new \ReflectionMethod( Markdown_Converter::class, 'render_inline_code' );
		$inline->setAccessible( true );
		$this->assertSame( '````` ```` <script>y</script> `````', $inline->invoke( null, "```\u{2}` <script>y</script>" ) );

		$fence = new \ReflectionMethod( Markdown_Converter::class, 'render_code_fence' );
		$fence->setAccessible( true );
		$this->assertSame( "`````\n````\n\n<script>y</script>\n`````", $fence->invoke( null, "```\u{3}`\n\n<script>y</script>" ) );

		// Whether libxml2 keeps the character or drops it, the line-start
		// escapes see the line's real start.
		$this->assertSame( "&#126;~~\n", Markdown_Converter::convert( '<p>&#2;~~~</p>' ) );
		$this->assertSame( "&#32;``` {`` ```\\}\n", Markdown_Converter::convert( '<p>&#3;<code>{``</code>}</p>' ) );
	}

	/**
	 * Only a code span at column 0 with a delimiter of three or more
	 * backticks is touched (Issue #107): not a shorter one, not one in the
	 * middle of a line, not a fence (whose backticks end their line), and not
	 * a code block that became a code span in a list item or a quote, whose
	 * line starts with the item's or quote's marker.
	 */
	public function test_other_lines_starting_with_backticks_are_left_alone() {
		$code = "<pre><code>a\n\n&lt;script&gt;y&lt;/script&gt;</code></pre>";

		$this->assertSame( "`` {` ``\\}\n", Markdown_Converter::convert( '<p><code>{`</code>}</p>' ) );
		$this->assertSame( "`{x`\\}\n", Markdown_Converter::convert( '<p><code>{x</code>}</p>' ) );
		$this->assertSame( "x ``` {`` ```\\}\n", Markdown_Converter::convert( '<p>x <code>{``</code>}</p>' ) );
		$this->assertSame(
			"x\n\n```\na\n\n<script>y</script>\n```\n",
			Markdown_Converter::convert( '<p>x<span>' . $code . '</span></p>' )
		);
		$this->assertSame( "- ``` a <script>y</script> ```\n", Markdown_Converter::convert( '<ul><li>' . $code . '</li></ul>' ) );
		$this->assertSame( "> ```{``}```\n", Markdown_Converter::convert( '<blockquote><pre>{``}</pre></blockquote>' ) );
	}

	/**
	 * A code span or fence whose backticks would run straight into the next
	 * one's is separated from it by a space: joined, they made one longer
	 * run that closed neither, and the rest of the code, `<script>`
	 * included, rendered as raw HTML — inline code next to inline code
	 * anywhere, and inline code followed by a code block in a list item,
	 * whose children aren't separated into blocks (Issue #107).
	 */
	public function test_backticks_of_adjacent_code_are_separated() {
		$code   = "<pre><code>a\n\n&lt;script&gt;y&lt;/script&gt;</code></pre>";
		$inline = '<code>b`` &lt;script&gt;y&lt;/script&gt;</code>';

		$this->assertSame( "`a` ```b`` <script>y</script>```\n", Markdown_Converter::convert( '<p><code>a</code>' . $inline . '</p>' ) );
		$this->assertSame( "`a` ```b`` <script>y</script>```\n", Markdown_Converter::convert( '<p><span><code>a</code></span>' . $inline . '</p>' ) );
		$this->assertSame( "`a` ```b`` <script>y</script>```\n", Markdown_Converter::convert( '<p><code>a</code><!-- c -->' . $inline . '</p>' ) );
		$this->assertSame( "- `a` ```b`` <script>y</script>```\n", Markdown_Converter::convert( '<ul><li><code>a</code>' . $inline . '</li></ul>' ) );
		$this->assertSame(
			"| `a` ```b`` <script>y</script>``` |\n| --- |\n",
			Markdown_Converter::convert( '<table><tr><td><code>a</code>' . $inline . '</td></tr></table>' )
		);
		$this->assertSame( "- `x` ``` a <script>y</script> ```\n", Markdown_Converter::convert( '<ul><li><code>x</code>' . $code . '</li></ul>' ) );
		$this->assertSame( "- `x` ``` a <script>y</script> ```\n", Markdown_Converter::convert( '<ul><li><code>x</code><div>' . $code . '</div></li></ul>' ) );

		// Code ending in a backslash: its closing backtick is still a
		// delimiter (backslash escapes don't work in a code span).
		$this->assertSame( "`a\\` ```b`` <script>y</script>```\n", Markdown_Converter::convert( '<p><code>a\\</code>' . $inline . '</p>' ) );

		// Whitespace already between them isn't doubled.
		$this->assertSame( "`a` `b`\n", Markdown_Converter::convert( '<p><code>a</code> <code>b</code></p>' ) );
	}

	/**
	 * An <a> without an href writes no Markdown syntax, so it passes its
	 * content through as a <span> does: a code block in it is a fence on
	 * lines of its own. Joined into one line, its bare code span ran into
	 * the backticks of inline code beside it, or Python-Markdown read the
	 * line ("``` { ```\}") as an opening fence, and the code's `<script>`
	 * rendered as raw HTML (Issue #94 review). Its whitespace is kept, as a
	 * <span>'s is.
	 */
	public function test_anchor_without_href_passes_its_content_through() {
		$code = "<pre><code>a\n\n&lt;script&gt;y&lt;/script&gt;</code></pre>";

		$this->assertSame(
			"`x`\n\n```\na\n\n<script>y</script>\n```\n",
			Markdown_Converter::convert( '<p><code>x</code><a name="n">' . $code . '</a></p>' )
		);
		$this->assertSame(
			"```\na\n\n<script>y</script>\n```\n\n`z`\n",
			Markdown_Converter::convert( '<p><a name="n">' . $code . '</a><code>z</code></p>' )
		);
		$this->assertSame(
			"```\n{\n```\n\n\\}\n\n```\nb\n```\n",
			Markdown_Converter::convert( '<div><a name="x"><pre>{</pre></a>}</div><pre>b</pre>' )
		);
		$this->assertSame( "a b c\n", Markdown_Converter::convert( '<p>a<a id="n"> b </a>c</p>' ) );
	}

	/**
	 * A code block inside a link, emphasis, a <summary> or a heading is
	 * joined into one line with the rest of that element's content, as in a
	 * list item, so its fence becomes a code span: the syntax after a fence
	 * ("```](…)", "```**") kept it from closing, so Python-Markdown parsed
	 * the code as Markdown, and a fence at the very start ("[```",
	 * "## ```") didn't open one, so CommonMark did too; a sample with a
	 * blank line rendered its `<script>` as a raw element (Issue #94).
	 */
	public function test_code_block_inside_inline_syntax_or_a_heading_is_one_line() {
		$code = "<pre><code>a\n\n&lt;script&gt;y&lt;/script&gt;</code></pre>";

		$this->assertSame(
			"[text ``` a <script>y</script> ```](<https://example.com/>)\n",
			Markdown_Converter::convert( '<p><a href="https://example.com/">text' . $code . '</a></p>' )
		);
		$this->assertSame(
			"[``` a <script>y</script> ```](<https://example.com/>)\n",
			Markdown_Converter::convert( '<p><a href="https://example.com/">' . $code . '</a></p>' )
		);
		$this->assertSame(
			"**B ``` a <script>y</script> ``` tail**\n",
			Markdown_Converter::convert( '<p><strong>B' . $code . 'tail</strong></p>' )
		);
		$this->assertSame(
			"_E ``` a <script>y</script> ```_\n",
			Markdown_Converter::convert( '<p><em>E' . $code . '</em></p>' )
		);
		$this->assertSame(
			"_I ``` a <script>y</script> ```_\n",
			Markdown_Converter::convert( '<p><i>I' . $code . '</i></p>' )
		);
		$this->assertSame(
			"**Q ``` a <script>y</script> ```**\n\nA\n",
			Markdown_Converter::convert( '<details><summary>Q' . $code . '</summary><p>A</p></details>' )
		);
		$this->assertSame(
			"## ``` a <script>y</script> ```\n\nafter\n",
			Markdown_Converter::convert( '<h2>' . $code . '</h2><p>after</p>' )
		);
		$this->assertSame(
			"## T ``` a <script>y</script> ```\n",
			Markdown_Converter::convert( '<h2>T' . $code . '</h2>' )
		);
		$this->assertSame(
			"**[x ``` a <script>y</script> ```](<https://example.com/>)**\n",
			Markdown_Converter::convert( '<p><strong><a href="https://example.com/">x<span>' . $code . '</span></a></strong></p>' )
		);
	}

	/**
	 * A link or emphasis holding a code block no longer starts a new block:
	 * the code is a code span on the link's line, so the sentence around it
	 * stays one paragraph (Issue #94). Any other inline element holding one
	 * still does, and the content of a link without code isn't joined.
	 */
	public function test_inline_syntax_holding_code_stays_in_its_sentence() {
		$this->assertSame(
			"See [this ``` x y ```](<https://example.com/>) here\n",
			Markdown_Converter::convert( "<p>See <a href=\"https://example.com/\">this<pre>x\ny</pre></a> here</p>" )
		);
		$this->assertSame(
			"See **bold ``` x ```** here\n",
			Markdown_Converter::convert( '<div>See <b>bold<pre>x</pre></b> here</div>' )
		);
		$this->assertSame(
			"prefix\n\n```\nx\n```\n",
			Markdown_Converter::convert( '<div>prefix<ins><pre>x</pre></ins></div>' )
		);
		$this->assertSame(
			"[a  \nb](<https://example.com/>)\n",
			Markdown_Converter::convert( '<p><a href="https://example.com/">a<br>b</a></p>' )
		);
	}

	/**
	 * Inline content right before a block element (a stray <span> in a
	 * Custom HTML block, a <dt> before a <dd>'s code, a linked image before
	 * its caption, text before an <hr>) ends with a blank line, so the block
	 * still starts its own line: "stray ```" isn't a fence in any renderer,
	 * and CommonMark too then rendered the code's <script> as a raw element
	 * (Issue #81, review R1-2).
	 */
	public function test_block_after_inline_content_starts_a_new_block() {
		$this->assertSame(
			"Intro\n\nstray\n\n```\n<script>alert(1)</script>\n```\n",
			Markdown_Converter::convert( "<p>Intro</p>\n<span>stray</span>\n<pre><code>&lt;script&gt;alert(1)&lt;/script&gt;</code></pre>" )
		);
		$this->assertSame( "T\n\n```\nx\n```\n", Markdown_Converter::convert( '<dl><dt>T</dt><dd><pre><code>x</code></pre></dd></dl>' ) );
		$this->assertSame(
			"[![C](<https://example.com/a.png>)](<https://example.com/>)\n\ncap\n",
			Markdown_Converter::convert( '<figure><a href="https://example.com/"><img src="https://example.com/a.png" alt="C"></a><figcaption>cap</figcaption></figure>' )
		);
		$this->assertSame( "stray\n\n---\n\nafter\n", Markdown_Converter::convert( '<div>stray<hr>after</div>' ) );
	}

	/**
	 * Inside an inline element, only a block that is or holds a code block
	 * starts a new Markdown block: a Custom HTML card's <div>s inside an <a>
	 * stay one link instead of splitting it with a blank line (review R2-1),
	 * while code still gets its fence on a line of its own.
	 */
	public function test_inside_inline_element_only_code_starts_a_new_block() {
		$this->assertSame(
			"[TitleDesc](<https://example.com/>)\n",
			Markdown_Converter::convert( '<a href="https://example.com/"><div>Title</div><div>Desc</div></a>' )
		);
		$this->assertSame( "s\n\n```\nx\n```\n", Markdown_Converter::convert( '<span>s<pre><code>x</code></pre></span>' ) );
		$this->assertSame( "s\n\n```\nx\n```\n", Markdown_Converter::convert( '<span>s<div><pre><code>x</code></pre></div></span>' ) );
	}

	/**
	 * An inline element between text and a code block (an <ins> or custom
	 * element in a Custom HTML block) still gets the blank line before it:
	 * inside it there's no output of its own to end, so "prefix```" came
	 * out and the code's <script> rendered as a raw element (Codex review
	 * G1-2).
	 */
	public function test_inline_wrapper_holding_code_starts_a_new_block() {
		$this->assertSame(
			"prefix\n\n```\n<script>x</script>\n```\n",
			Markdown_Converter::convert( '<div>prefix<ins><div><pre><code>&lt;script&gt;x&lt;/script&gt;</code></pre></div></ins></div>' )
		);
	}

	/**
	 * Text that ends up at the start of a line gets its block markers
	 * escaped like a paragraph's first line, wherever it sits: directly in
	 * a <div> that end_block() now separates from the inline content before
	 * it (Codex review G2-1), or after a block, possibly indented.
	 */
	public function test_text_at_the_start_of_a_line_escapes_block_markers() {
		$this->assertSame( "prefix\n\n\\# literal\n", Markdown_Converter::convert( '<div>prefix<div># literal</div></div>' ) );
		$this->assertSame( "prefix\n\n\\- item\n", Markdown_Converter::convert( '<div>prefix<div>- item</div></div>' ) );
		$this->assertSame( "prefix\n\n\\---\n", Markdown_Converter::convert( '<div>prefix<div>---</div></div>' ) );
		$this->assertSame( "a\n\n\\# x\n", Markdown_Converter::convert( "<div><p>a</p>\n  # x</div>" ) );
		$this->assertSame( "Steps:  \n1\\. Install  \n2\\. Run\n", Markdown_Converter::convert( '<p>Steps:<br>1. Install<br>2. Run</p>' ) );
	}

	/**
	 * Inline elements that start a line get the same escaping as text
	 * (a <span> after a block, Codex review G3-1), and a `~~~` that starts
	 * a line becomes "&#126;~~": a fence opened by text would take the
	 * code block after it in, and a "~~~" line in that code would close it
	 * and leave the code's <script> outside any fence, a raw element even
	 * in CommonMark (G3-2). A <br> keeps its hard-break spaces.
	 */
	public function test_inline_content_at_the_start_of_a_line_escapes_markers_and_tilde_fences() {
		$this->assertSame( "a\n\n\\# literal\n", Markdown_Converter::convert( '<div><p>a</p><span># literal</span></div>' ) );
		$this->assertSame( "intro\n\n&#126;~~\n\nhidden\n", Markdown_Converter::convert( '<div>intro<div>~~~</div><div>hidden</div></div>' ) );
		$this->assertSame(
			"&#126;~~\n\n```\n~~~\n<script>alert(1)</script>\n```\n",
			Markdown_Converter::convert( "<p>~~~</p>\n<pre><code>~~~\n&lt;script&gt;alert(1)&lt;/script&gt;</code></pre>" )
		);
		$this->assertSame( "a  \n  \nb\n", Markdown_Converter::convert( '<p>a<br><br>b</p>' ) );
	}

	/**
	 * Only whitespace at the start of a line is dropped: whitespace between
	 * inline elements stays a space, including directly inside a block
	 * container and inside an inline element with nothing before it.
	 */
	public function test_whitespace_in_the_middle_of_a_line_is_kept() {
		$this->assertSame( "a _b_ **c** _d_ e\n", Markdown_Converter::convert( "<p>a <em>b</em> <strong>c</strong>\n<em>d</em><span> </span>e</p>" ) );
		$this->assertSame( "_a_ _b_\n", Markdown_Converter::convert( '<div><em>a</em> <em>b</em></div>' ) );
	}

	/**
	 * Literal Markdown syntax characters in ordinary text (not text this
	 * converter itself wraps in syntax) are escaped so they can't be
	 * misread as real Markdown once emitted (Codex review).
	 */
	public function test_plain_text_special_characters_are_escaped() {
		$markdown = Markdown_Converter::convert( '<p>See [literal](not-a-link) and *not bold* here.</p>' );

		$this->assertStringContainsString( '\\[literal\\](not-a-link)', $markdown );
		$this->assertStringContainsString( '\\*not bold\\*', $markdown );
	}

	/**
	 * Markup an article shows as text (`&lt;script&gt;` in the HTML) comes
	 * out as character references, so a Markdown renderer that allows raw
	 * HTML shows it as text instead of running it as markup — in every
	 * dialect, unlike a `\<` backslash escape, which only CommonMark honors
	 * (Issue #79).
	 */
	public function test_literal_angle_brackets_are_escaped() {
		$markdown = Markdown_Converter::convert( '<p>Use &lt;script&gt;alert(1)&lt;/script&gt; and &lt;div&gt; and a &lt; b here</p>' );

		$this->assertSame( "Use &lt;script&gt;alert(1)&lt;/script&gt; and &lt;div&gt; and a &lt; b here\n", $markdown );
	}

	/**
	 * `<` is escaped even with nothing after it in its own text node: an
	 * empty inline element splits `&lt;script&gt;` into the runs "<" and
	 * "script>", which only form a tag once concatenated (Issue #79).
	 */
	public function test_literal_angle_bracket_split_across_text_nodes_is_escaped() {
		$markdown = Markdown_Converter::convert( '<p>&lt;<em></em>script&gt;alert(1)</p>' );

		$this->assertSame( "&lt;script&gt;alert(1)\n", $markdown );
	}

	/**
	 * A literal `<https://...>` would otherwise become an autolink, with its
	 * angle brackets disappearing from the rendered text (Issue #79).
	 */
	public function test_literal_autolink_is_escaped() {
		$markdown = Markdown_Converter::convert( '<p>See &lt;https://example.com&gt;</p>' );

		$this->assertSame( "See &lt;https://example.com&gt;\n", $markdown );
	}

	/**
	 * An `&` that would start a character reference is escaped, so a literal
	 * "&copy;" isn't rendered as "©"; any other `&` (by far the common case:
	 * "Q&A", "AT&T", "a & b") is left readable (Issue #79).
	 */
	public function test_ampersand_is_escaped_only_where_it_starts_a_character_reference() {
		$markdown = Markdown_Converter::convert( '<p>Write &amp;copy; &amp;#169; &amp;#x00A9; for Q&amp;A, AT&amp;T &amp; R&amp;D;</p>' );

		$this->assertSame( "Write &amp;copy; &amp;#169; &amp;#x00A9; for Q&A, AT&T & R&amp;D;\n", $markdown );
	}

	/**
	 * Image alt text and the titles/names other classes pass straight to
	 * escape_text() get the same `<`/`>`/`&` escaping as body text, and the
	 * `&` of a `&lt;` escape_text() adds isn't itself escaped again (Issue
	 * #79).
	 */
	public function test_escape_text_escapes_angle_brackets_and_character_references() {
		$this->assertSame( 'a &lt;b&gt; &amp;amp; Q&A \\\\', Markdown_Converter::escape_text( 'a <b> &amp; Q&A \\' ) );

		$markdown = Markdown_Converter::convert( '<img src="https://example.com/a.png" alt="&lt;b&gt;bold&lt;/b&gt; &amp;amp;">' );
		$this->assertStringContainsString( '![&lt;b&gt;bold&lt;/b&gt; &amp;amp;](<https://example.com/a.png>)', $markdown );
	}

	/**
	 * Code is emitted as-is: CommonMark reads neither raw HTML nor character
	 * references inside a code span or fenced block, so escaping there
	 * would show up as literal `&lt;`/`&amp;` text (Issue #79).
	 */
	public function test_code_keeps_angle_brackets_and_ampersands_unescaped() {
		$markdown = Markdown_Converter::convert( '<p><code>&lt;div&gt; &amp;amp;</code></p><pre><code>&lt;?php echo "&amp;copy;";</code></pre>' );

		$this->assertStringContainsString( '`<div> &amp;`', $markdown );
		$this->assertStringContainsString( "```\n<?php echo \"&copy;\";\n```", $markdown );
	}

	/**
	 * A literal `{: ... }` at the end of a heading or right after an inline
	 * element comes out as `\{: ... \}`, so Python-Markdown's attr_list
	 * (part of its extra extension) can't read it as an attribute list and
	 * put an onclick on the <h2>/<em> (Issue #82).
	 */
	public function test_curly_braces_are_escaped_so_attr_list_cannot_add_attributes() {
		$markdown = Markdown_Converter::convert( '<h2>Title {: onclick=alert(1) }</h2><p>Some <em>text</em>{: onclick=alert(2)} here</p>' );

		$this->assertSame( "## Title \\{: onclick=alert(1) \\}\n\nSome _text_\\{: onclick=alert(2)\\} here\n", $markdown );

		$this->assertSame( 'pic \\{#x onclick=alert(3)\\}', Markdown_Converter::escape_text( 'pic {#x onclick=alert(3)}' ) );
	}

	/**
	 * Braces in code are emitted as-is, like the rest of the code: a
	 * backslash there would show up as a literal `\` (Issue #82).
	 */
	public function test_code_keeps_curly_braces_unescaped() {
		$markdown = Markdown_Converter::convert( '<p><code>{a}</code></p><pre><code>function () {}</code></pre>' );

		$this->assertStringContainsString( '`{a}`', $markdown );
		$this->assertStringContainsString( "```\nfunction () {}\n```", $markdown );
	}

	/**
	 * An <ol start="N"> begins numbering at N instead of always at 1
	 * (Codex review).
	 */
	public function test_ordered_list_honors_start_attribute() {
		$markdown = Markdown_Converter::convert( '<ol start="5"><li>Fifth</li><li>Sixth</li></ol>' );

		$this->assertStringContainsString( "5. Fifth\n", $markdown );
		$this->assertStringContainsString( "6. Sixth\n", $markdown );
	}

	/**
	 * The no-DOMDocument/unparsable-HTML fallback path (fallback_plain_text(),
	 * exercised directly via reflection since DOMDocument is present in this
	 * test environment) inserts block-boundary separation instead of
	 * concatenating adjacent block elements with nothing between them
	 * (Codex review).
	 */
	public function test_fallback_plain_text_preserves_block_separation() {
		$method = new \ReflectionMethod( Markdown_Converter::class, 'fallback_plain_text' );
		$method->setAccessible( true );

		$result = $method->invoke( null, '<p>First</p><p>Second</p>' );

		$this->assertSame( "First\n\nSecond", $result );
	}

	/**
	 * Adjacent table cells must not collapse into one run-on word:
	 * `<td>`/`<th>` are not block-level breaks on their own (only their
	 * containing `<tr>` is), so without inserting *some* separator at each
	 * cell boundary, "Name"/"$9.99" in separate cells would strip down to
	 * the single word "Name$9.99" — corrupting two distinct values into one
	 * for the RAG export's content_plain field (Codex review).
	 */
	public function test_to_plain_text_separates_adjacent_table_cells() {
		$result = Markdown_Converter::to_plain_text( '<table><tr><th>Name</th><th>Price</th></tr><tr><td>Widget</td><td>$9.99</td></tr></table>' );

		$this->assertStringNotContainsString( 'NamePrice', $result );
		$this->assertStringNotContainsString( 'Widget$9.99', $result );
		$this->assertStringContainsString( 'Name', $result );
		$this->assertStringContainsString( 'Price', $result );
		$this->assertStringContainsString( 'Widget', $result );
		$this->assertStringContainsString( '$9.99', $result );
	}

	/**
	 * The RAG export's content_plain is plain text, not Markdown, so the
	 * character references `the_content` is full of (wptexturize's curly
	 * quotes, an escaped "&", a non-breaking space) must come out as the
	 * characters themselves (Issue #49).
	 */
	public function test_to_plain_text_decodes_html_character_references() {
		$result = Markdown_Converter::to_plain_text( '<p>AT&amp;T&#8217;s &#8220;plan&#8221; a&nbsp;b</p>' );

		$this->assertSame( "AT&T\u{2019}s \u{201C}plan\u{201D} a\u{00A0}b", $result );
	}

	/**
	 * Decoding happens after the tags are stripped: an article's literal
	 * `&lt;br&gt;` text stays the text "<br>" rather than becoming a real
	 * tag that is stripped or turned into a line break, and a double-encoded
	 * `&amp;lt;` is decoded exactly once.
	 */
	public function test_to_plain_text_keeps_escaped_markup_as_literal_text() {
		$result = Markdown_Converter::to_plain_text( '<p>Use &lt;br&gt; here</p><p>Write &amp;lt; for &lt;</p>' );

		$this->assertSame( "Use <br> here\n\nWrite &lt; for <", $result );
	}

	/**
	 * The DOMDocument-less fallback of convert() returns Markdown, where a
	 * character reference already stands for its character (CommonMark), so
	 * it keeps them: decoding would turn an escaped `&lt;tag&gt;` into raw
	 * HTML inside the Markdown.
	 */
	public function test_fallback_plain_text_keeps_html_character_references() {
		$method = new \ReflectionMethod( Markdown_Converter::class, 'fallback_plain_text' );
		$method->setAccessible( true );

		$this->assertSame( 'AT&amp;T &lt;b&gt;', $method->invoke( null, '<p>AT&amp;T &lt;b&gt;</p>' ) );
	}

	/**
	 * A code sample that itself contains a triple-backtick line (e.g. an
	 * article demonstrating Markdown syntax) gets a fence longer than any
	 * backtick run inside it, so that run can't close the block early
	 * (Codex review).
	 */
	public function test_pre_code_with_triple_backtick_content_uses_a_longer_fence() {
		$markdown = Markdown_Converter::convert( "<pre><code>Example:\n```\ncode\n```</code></pre>" );

		$this->assertStringContainsString( "````\nExample:\n```\ncode\n```\n````", $markdown );
	}

	/**
	 * A paragraph whose literal text happens to start with a heading '#',
	 * blockquote '>', or list '-'/'+'/'1.' marker is escaped so it isn't
	 * misread as that block construct (Codex review).
	 */
	public function test_paragraph_starting_with_block_marker_is_escaped() {
		$this->assertStringContainsString( '\\# literal', Markdown_Converter::convert( '<p># literal</p>' ) );
		$this->assertStringContainsString( '&gt; literal', Markdown_Converter::convert( '<p>&gt; literal</p>' ) );
		$this->assertStringContainsString( '\\- literal', Markdown_Converter::convert( '<p>- literal</p>' ) );
		$this->assertStringContainsString( '1\\. literal', Markdown_Converter::convert( '<p>1. literal</p>' ) );
		$this->assertStringContainsString( '2026\\) literal', Markdown_Converter::convert( '<p>2026) literal</p>' ) );
	}

	/**
	 * A `<details><summary>` pair (core/details) separates the summary from
	 * the content that follows it, instead of concatenating them with no
	 * boundary (Codex review).
	 */
	public function test_details_summary_is_separated_from_content() {
		$markdown = Markdown_Converter::convert( '<details><summary>What?</summary><p>Answer.</p></details>' );

		$this->assertStringContainsString( "**What?**\n\nAnswer.", $markdown );
	}

	/**
	 * A nested list under a two-digit ordered marker (e.g. item 10) is
	 * indented to that marker's own width ("10. " = 4 columns), not a flat
	 * 2 spaces — otherwise CommonMark reads the nested list as a new
	 * top-level list rather than a child of item 10 (Codex review).
	 */
	public function test_nested_list_indent_matches_two_digit_marker_width() {
		$markdown = Markdown_Converter::convert( '<ol start="10"><li>Tenth<ul><li>Child</li></ul></li></ol>' );

		$this->assertStringContainsString( "10. Tenth\n", $markdown );
		$this->assertStringContainsString( "    - Child\n", $markdown );
	}
}
