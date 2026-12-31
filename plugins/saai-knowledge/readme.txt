=== SAAI Knowledge ===
Contributors:      shinobiashi
Tags:               faq, knowledge-base, glossary, search, structured-data
Requires at least:  6.9
Tested up to:       7.2
Stable tag:         1.2.0
Requires PHP:       8.2
License:            GPLv2 or later
License URI:        https://www.gnu.org/licenses/gpl-2.0.html

FAQ, Knowledge Base, and Glossary content types with a two-column layout, term auto-linking, live search, and AI-ready Markdown/RAG export.

== Description ==

SAAI Knowledge adds three purpose-built content types to WordPress — FAQ, Knowledge Base, and Glossary — with the structure, navigation, and structured data that both readers and AI crawlers expect.

= Knowledge Base =

* Two-column layout: category sidebar + article, with automatic ancestor-term navigation
* Table of contents generated from your article's headings, with scroll-spy highlighting
* Breadcrumbs with `BreadcrumbList` structured data
* Works with block themes and classic themes alike

= FAQ =

* Accordion display built on the core Accordion block — no extra JavaScript framework
* Each question gets its own page (question as heading, answer directly below) with `QAPage` structured data; the archive gets `FAQPage` structured data
* Server-rendered content: the answer is always present in the initial HTML, so JavaScript-averse crawlers see it too

= Glossary =

* A–Z / Japanese (五十音) index block, sorted by reading
* Automatic term linking across your site's content, with a tooltip preview on hover/tap
* `DefinedTerm` structured data on each term's page

= Live search =

* A single search block that queries FAQ, Knowledge Base, and Glossary content and groups results by type as you type

= Built for AI / RAG pipelines =

* Every FAQ/KB/Glossary page is available as clean Markdown via `?format=markdown`
* A Markdown index of your whole knowledge base, published for AI crawlers
* If you run Yoast SEO, Rank Math, or All in One SEO, SAAI Knowledge fills in their llms.txt descriptions for these pages automatically
* A REST export endpoint with incremental sync (`modified_after`) and cursor paging, plus a full-dump JSONL/CSV download from the admin screen — ideal for feeding a support chatbot or RAG index
* A second REST endpoint lists the content that is no longer public (trashed, deleted, unpublished, or password-protected), so an incremental sync can remove it from your index too
* The Markdown output, llms.txt index, and SEO-plugin integration are controlled by a single setting; the REST export endpoint and admin download aren't affected by it and are always available (the REST endpoint only ever returns already-public content; the admin download requires the same capability as the rest of Settings)

= Extensible =

Every automatic behavior (auto-linking, structured data, and the Markdown/llms.txt output) is controlled from Settings, and the plugin exposes `saai_*` actions/filters so other plugins and themes can customize or extend it.

= Source code and build process =

SAAI Knowledge is developed in the open. The complete, human-readable source — including the un-minified JavaScript and SCSS under `src/` that the compiled files under `build/` are generated from — is maintained at:

https://github.com/shinobiashi/saai-knowledge

The free plugin is the `plugins/saai-knowledge/` directory of that repository.

The build uses [@wordpress/scripts](https://www.npmjs.com/package/@wordpress/scripts) (webpack + Babel) and needs Node.js and npm; the project's CI builds with Node.js 24. To reproduce the compiled files from source:

1. `git clone https://github.com/shinobiashi/saai-knowledge.git`
2. `cd saai-knowledge`
3. `npm install`
4. `npm run build`

`npm run build` compiles `plugins/saai-knowledge/src/**` into `plugins/saai-knowledge/build/**`. No third-party JavaScript library is bundled: the only module the front-end scripts import is `@wordpress/interactivity`, which WordPress itself provides at runtime.

= Looking for WooCommerce integration? =

SAAI Knowledge for WooCommerce, a companion add-on that links FAQ/KB/Glossary content to products and product categories and displays it on product pages, is planned as a separately sold, optional purchase — it isn't available yet and is not required to use this plugin.

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/saai-knowledge` directory, or install through the WordPress Plugins screen.
2. Activate the plugin through the 'Plugins' screen in WordPress.
3. Go to Settings > SAAI Knowledge to configure URL slugs, auto-linking, structured data, and AI readability options.
4. Create your first FAQ, Knowledge Base article, or Glossary term from the admin menu, and add the matching blocks (KB Sidebar, KB Table of Contents, FAQ List, Glossary Index, Knowledge Search) to your templates or pages.

== Frequently Asked Questions ==

= Does this work with my theme? =

Yes. Both block themes and classic themes are supported. Block-theme users get dedicated templates for the Knowledge Base hub, category archives, and individual articles; classic-theme users get the same layout through the classic template hierarchy.

= Do the accordions and folded content work without JavaScript? =

Yes. FAQ answers and other collapsible content are always present in the page's initial HTML; JavaScript only controls the open/close interaction. Search engines and AI crawlers that don't execute JavaScript still see the full content.

= Can I turn off the Markdown/llms.txt output? =

Yes. A single "Markdown & llms.txt" setting controls the `?format=markdown` output, the llms.txt index, and the SEO-plugin description integration together. The REST export endpoint and the admin-side JSONL/CSV download aren't affected by this setting — the REST endpoint only ever returns already-public content, and the admin download requires the same capability as the rest of Settings.

= Does it work with membership plugins that hide content? =

Partly. Many membership and age-check plugins replace the text of a restricted post when WordPress displays it (with the `the_content` filter). Three parts of this plugin read the stored text instead, so they don't follow that restriction:

* **Glossary terms**: a term with no manual excerpt shows the beginning of its definition in tooltips and in the structured data (JSON-LD) of its page. Fill in the term's Excerpt field with text that anyone may read, and that is used instead. Developers can also change or empty the text in both places with the `saai_glossary_excerpt` filter, and give each visitor a different answer: the text for members, for example, and a teaser for everyone else.
* **FAQ lists**: a list shows the full answers of its FAQs, also in its structured data. Leave restricted FAQs out of the list: set a WordPress password on them, or exclude them with the `saai_faq_query_args` filter.
* **Table of contents**: it lists the headings of the article. Developers can change or empty it with the `saai_kb_toc_items` filter.

= Does this include a WooCommerce integration? =

SAAI Knowledge for WooCommerce, a companion add-on that links FAQ/KB/Glossary content to products and product categories and displays it on product pages, is planned as a separately sold, optional purchase — it isn't available yet and is not required to use this plugin.

= Is my content sent to any external service? =

No. SAAI Knowledge does not call any external API or service; all processing happens on your own site.

== Screenshots ==

1. Knowledge Base article with category sidebar and table of contents.
2. FAQ accordion list, expanded.
3. Glossary A–Z index.
4. Live search results grouped by content type.
5. Settings screen — auto-linking, structured data, and AI readability options.
6. Term auto-linking tooltip shown on hover.

== Changelog ==

= 1.2.0 =
* Added: a `saai_glossary_excerpt` filter that changes or empties the short definition of a glossary term, both in auto-link tooltips and in the structured data (JSON-LD) of the term's page. If a membership or age-check plugin restricts your terms, developers can use it to show a teaser, or nothing, to visitors who may not read them. Until now that took two different filters. The filter runs each time a page is generated, so the answer can depend on who is viewing; if you use a page cache, make sure it keeps those visitors apart.
* Fixed: with Polylang, when the language is a directory in the URL, the llms.txt index of every language now opens at its own address, such as `/ja/kb/llms.txt`. Outside the default address (`/kb/llms.txt`, which hasn't changed) it was a "page not found" error. Knowledge Base articles have to be translatable in the Polylang settings.

= 1.1.1 =
* Fixed: the Markdown version of a page (`?format=markdown`) that contains a synced pattern now has the pattern's current content. After the pattern was edited, crawlers and other clients that send no cookies could keep getting the old text for up to a day.
* Fixed: on a multilingual site, the llms.txt index and the Knowledge Base category sidebar now list the titles and links of the language being viewed. Whichever language was opened first was shown in the other languages too, for up to an hour. The glossary index was already separate for each language, but a term you changed could stay outdated in the other languages for up to an hour; changes now appear in every language right away.
* Fixed: the excerpts in live search results now follow restrictions that check which post is being shown, as many membership and age-check plugins do when they replace a restricted post's text (with the `the_content` filter). The search built the excerpt without telling those plugins which post it was for, so the beginning of a restricted post's text could appear in the results. The descriptions this plugin fills in for the llms.txt of Yoast SEO and Rank Math are now built the same way.

= 1.1.0 =
* Added: the RAG export REST endpoint can now be paged with a `cursor`. Each response has a `next_cursor` (with `format=jsonl`, the `X-SAAI-Next-Cursor` header): pass it back as `cursor` for the next page, until there is none. With `page`, content that was updated while a sync was running could make the next page skip an item that hadn't been exported yet, and incremental sync didn't pick it up later either. `page` still works, but use `cursor` for any sync of more than one page. Content that becomes public while a sync by `cursor` is running (a scheduled post, for example) comes at the end of that sync, after everything else, so the last records of a sync are not in `updated_at` order and an item can come twice. For the next incremental sync, set `modified_after` to a few minutes before the time the previous one started, and de-duplicate by `id`.
* Added: a REST endpoint that lists the content that is no longer public, so an incremental sync of the RAG export can remove it: `GET /wp-json/saai-knowledge/v1/export/deleted`. It takes the same `types`, `modified_after`, `cursor`, `per_page`, and `format` parameters as the export, and returns the ID, type, and time of each FAQ, Knowledge Base article, or glossary term that was trashed, deleted, unpublished, or password-protected. Until now such content just stopped appearing in the export, which a client couldn't tell from "not changed", so a chatbot could keep giving an answer you had withdrawn. The list goes back 90 days at most: each response has a `complete_since` time (with `format=jsonl`, the `X-SAAI-Complete-Since` header), and when your `modified_after` is earlier than that, run one full export instead. The times of this endpoint are in UTC and end in `Z`. It starts when you update to this version, so run one full export after updating. The plugin keeps this list in a database table of its own, which is removed with the rest of the data when "Delete data on uninstall" is on.
* Changed: in the RAG export, `updated_at` now ends with `Z` (`2026-12-23T04:05:06Z`, was `2026-12-23T04:05:06`), in the REST endpoint and in the JSONL and CSV downloads. It was UTC before and is the same time now, written the way the new list of removed content writes its times, so that it is not read as local time. If your client reads `updated_at` with a fixed format, update it. `modified_after` takes either form, as before.
* Fixed: the RAG export's incremental sync (`modified_after`) now includes content that became public without a new modified date: a scheduled post published at its time, and a post created with an earlier date (by an import, for example). A client that had synced in the meantime never received them. They keep their own `updated_at`.
* Fixed: on a site whose timezone has daylight saving time, the RAG export's `updated_at` was an hour late for content last modified during one hour a year: the UTC hour that has the clock time the site skips when daylight saving time begins.
* Fixed: with `format=jsonl`, the RAG export now sends its CORS headers when a web page on another site requests it. They were left out because the records were sent first, so the browser blocked the response.
* Fixed: when the database query fails, the RAG export now returns an error instead of an empty result, which looked like there was nothing to export.
* Fixed: the RAG export's JSONL and CSV downloads on the admin screen no longer need more memory the more content there is, which could make them fail on a site with thousands of items. The file is now put together in the server's temporary directory, 200 items at a time, and sent once it is complete. Its content is the same.

= 1.0.5 =
* Fixed: in the Markdown versions of your content (`?format=markdown` and the RAG export's `content_markdown`), inline code that directly follows other inline code, or a code block that directly follows inline code in a list item, is now separated from it by a space. Their backticks ran together, so none of them closed, and HTML in the code, such as `<script>`, was rendered as HTML. Inline code that contains two or more backticks in a row and starts a line is now preceded by a space written as the character reference `&#32;`, which isn't displayed: Python-Markdown's fenced_code extension could read such a line, for example one ending in `}`, as the start of a code block, so HTML in the code block that followed was rendered as HTML. The control characters U+0002 and U+0003 (for example, written in a post as `&#2;`) are now removed from text and code, because Python-Markdown deletes them before reading the Markdown: placed at the start of a line or between backticks, they got around the escaping above and the escaping of lines such as ~~~ (1.0.3). Run one full export to refresh records you have already imported; cached Markdown pages update on their own within a day.

= 1.0.4 =
* Fixed: in the Markdown versions of your content (`?format=markdown` and the RAG export's `content_markdown`), a code block inside a quote, a link, bold or italic text, the summary of a Details block, or a heading is now written as inline code on one line. Python-Markdown doesn't read a fenced code block inside a quote even with its fenced_code or extra extension; inside a link or emphasized text, the rest of the link or emphasis kept the code block from closing; and at the very start of a link or a heading, no Markdown library read it as a code block. Either way, HTML in a code sample with a blank line, such as `<script>`, was rendered as HTML. Line breaks in such code now show as spaces, as they already did in a list item or a table cell. Run one full export to refresh records you have already imported; cached Markdown pages update on their own within a day.
* Fixed: Editors, Authors, and Contributors can now open the FAQ, Knowledge Base, and Glossary lists in the admin. They got "Sorry, you are not allowed to access this page." there, because WordPress checked those lists against the permission of the SAAI Knowledge menu itself, which only Administrators had. The Settings and RAG Export screens are still for Administrators only.
* Fixed: the Categories and Tags screens are now in the SAAI Knowledge admin menu, for Administrators and Editors. They were missing from it, so the only way to reach them, and to set a category's display order, was to type their address.

= 1.0.3 =
* Fixed: Authors and Contributors can now choose a category in the FAQ List block's settings. The list of categories was requested in a way that requires permission to manage categories, so for these roles it silently showed only "All categories".
* Fixed: the `content_plain` field of the RAG export (the REST endpoint and the admin download) now contains the characters themselves instead of HTML character references such as `&amp;` or `&#8217;`. Records you have already imported through incremental sync (`modified_after`) keep the old text until their post is updated, so run one full export to refresh them. Text such as `<script>` written in a post now appears as those characters, so escape `content_plain` (as you already would `title`) before inserting it into HTML.
* Fixed: in the Markdown versions of your content (`?format=markdown`, the llms.txt index, and the RAG export's `content_markdown`), text such as `<script>` or `&copy;` written in a post's text or its title is now written as character references (`&lt;script&gt;`, `&amp;copy;`), so a Markdown renderer shows those characters instead of reading them as HTML or as a character reference. As with `content_plain` above, run one full export to refresh records you have already imported. Cached Markdown pages and the llms.txt index update on their own within a day.
* Fixed: in the same Markdown, a code block or heading that isn't inside a link or other inline element now always starts at the beginning of its own line. One that followed another block started with a stray space, which Python-Markdown doesn't accept even with its fenced_code or extra extension, and one that directly followed inline content, such as text in a Custom HTML block, started in the middle of a line, which no Markdown library accepts. Either way, HTML in a code sample, such as `<script>`, was rendered as HTML, and a heading was shown as plain text. Text at the start of a line is now escaped wherever it appears, so a line such as ~~~ or # in a Custom HTML block can't open a code block or become a heading. Code blocks are written as fenced code blocks, so if you render this Markdown to HTML with a library that doesn't fully support them, sanitize the resulting HTML: Python-Markdown, for example, doesn't read them without one of those extensions, or inside a quote even with one. The full export mentioned above refreshes records you have already imported.
* Fixed: in the same Markdown, curly braces in a post's text or its title are now escaped (`\{`, `\}`), so Python-Markdown's attr_list extension (part of its extra extension) and similar extensions, such as markdown-it-attrs, no longer read text such as `{: onclick=... }` at the end of a heading or right after a link or emphasized text as HTML attributes of that element. The full export mentioned above refreshes records you have already imported.
* Fixed: in the same Markdown, a line break inside inline code, in the address of a link or image, in an image's alt text, in a category name, or in a heading of the RAG export's `sections` no longer splits the Markdown it's in, and neither does a carriage return in a code block inside a quote or a table. The next line could start Markdown of its own or fall outside the quote or table, or a blank line could leave inline code unclosed, so text such as `<img onerror=...>` in inline code or in such a code block, or a `<script>` in a code sample after such an image, category or heading, was rendered as HTML. Inline code now has a space where the line break was, which is how Markdown already displays it, and a link or image address drops line breaks and tabs, as browsers already do. The full export mentioned above refreshes records you have already imported.
* Fixed: when a glossary term has no excerpt, its auto-link tooltip and the description in its structured data are now cut after the first 55 words of its definition whatever the site language is, counting each character of Japanese or Chinese text as a word. On a site in Japanese, an English definition was cut after 55 characters, in the middle of a word; on a site in English, a Japanese definition wasn't shortened at all. Tooltips pick up the change on their own after you update.
* Fixed: auto-link tooltips no longer show the definition or excerpt of a password-protected glossary term, which any visitor could read in the page source without the password. Such a term is still linked through its synonyms, without a tooltip. Tooltips saved by an earlier version are rebuilt when you update; if your site uses a page cache, clear it so that pages saved with the old tooltips aren't served.
* Fixed: the names in the breadcrumbs' structured data (BreadcrumbList) now contain the characters themselves instead of HTML character references, such as `&#8217;` for an apostrophe in an article title or `&amp;` for an ampersand in a category name, as the structured data of FAQs and glossary terms already did.
* Fixed: text such as `<!--<script>` in a glossary term's definition, or in inline code in an FAQ's answer, no longer hides the rest of the page. The page's structured data (JSON-LD) contained that text as written, which kept the browser from finding where the structured data ended, so it treated everything after it as part of it: a glossary term's page was blank, and on an FAQ's page, the scripts at the end of the page were lost. `<` and `>` in the structured data are now written as the JSON escapes `\u003C` and `\u003E`, which search engines read as the same characters.
* Changed: for developers, the `title` of an item added through the `saai_llms_index_items` filter is now treated as plain text, like the plugin's own titles, so a character reference in it, such as the `&#038;` that `get_the_title()` returns for an ampersand, appears in the llms.txt index as written instead of as the character. Pass the title as plain text, for example decoded with `html_entity_decode()`.

= 1.0.2 =
* Fixed: an FAQ list (the `[saai_faq]` shortcode or the FAQ List block) in a WooCommerce product description no longer breaks the rest of the product page. Rendering the FAQ answers cleared the product that WooCommerce had set up for the page, so, depending on the theme, the Reviews tab could fail with a fatal error, or the Reviews tab and related products could silently disappear.

= 1.0.1 =
* Translations are now delivered as language packs from translate.wordpress.org instead of being bundled with the plugin; the `languages/` directory and the `Domain Path` header have been removed accordingly.
* Documented the public source repository and the steps to rebuild the compiled files under `build/` from the un-minified sources under `src/`.
* Clarified that the SAAI Knowledge for WooCommerce add-on is not available yet.
* No functional or behavioral changes.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.2.0 =
With Polylang, if the language is a directory in the URL and Knowledge Base articles are translatable, llms.txt now opens in every language. For developers: a new filter, saai_glossary_excerpt, can change or empty a term's short definition in tooltips and structured data for each visitor.

= 1.1.1 =
Recommended if you use a membership or age-check plugin, or more than one language. Live search excerpts now follow restrictions that check which post is being shown. llms.txt and the Knowledge Base sidebar list the language being viewed. Markdown pages show the current text of synced patterns.

= 1.1.0 =
If you use the RAG export, run one full export after updating, and page with the new cursor parameter: with page, content updated during a sync can make it skip other items. If your client reads updated_at with a fixed format, update it: it now ends with Z. New: a list of content no longer public.

= 1.0.5 =
Code samples no longer render as HTML in the Markdown and RAG export when inline code directly follows other inline code, a code block directly follows inline code in a list item, or inline code with two or more backticks in a row starts a line. If you use the RAG export, run one full export.

= 1.0.4 =
Editors, Authors, and Contributors can now open the FAQ, Knowledge Base, and Glossary lists, and Categories and Tags are now in the SAAI Knowledge menu. Code blocks in quotes, links, or headings no longer render as HTML in the Markdown and RAG export. If you use the RAG export, run one full export.

= 1.0.3 =
Security and reliability fixes: tooltips no longer reveal password-protected glossary terms, a glossary definition can no longer blank the page, and the Markdown and RAG export output no longer renders post text as HTML. Recommended for all sites. If you use the RAG export, run one full export.

= 1.0.2 =
Fixes WooCommerce product pages whose description contains an FAQ list: the Reviews tab could fail with a fatal error or disappear. Recommended for all WooCommerce sites.

= 1.0.1 =
Housekeeping release. Translations now come from translate.wordpress.org language packs rather than files bundled with the plugin, and the readme documents the public source repository and build process. No functional changes.

= 1.0.0 =
Initial release.
