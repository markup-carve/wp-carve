=== Carve Markup ===
Contributors: markmarkmark
Tags: carve, markup, markdown, djot, editor
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.2.5
License: MIT
License URI: https://opensource.org/licenses/MIT

Write posts, pages and comments in Carve markup: a visual editor, live preview, multi-format paste, frontmatter-to-meta and a REST API.

== Description ==

Carve is a lightweight markup language for documents and the web. This plugin renders Carve to HTML in WordPress, powered by the markup-carve/carve-php engine.

Watch the WordPress demo:

https://www.youtube.com/watch?v=FT_IMW8ABng

Features: per-post "Render as Carve" mode, a [carve] shortcode, a Gutenberg block with a visual (WYSIWYG) editor, comment support, content profiles, table of contents, heading permalinks, smart quotes, Mermaid, and WP-CLI migration.

Beyond a typical markup plugin:

* Visual editor with Write / Split / Visual / Preview tabs. Edit visually or in source; every change round-trips to canonical Carve, and you are only warned when visual editing would change the rendered output.
* Instant in-browser preview using the Carve JS engine (no server round-trip).
* Paste or import Markdown, Djot, BBCode or HTML and convert to Carve in place; export any post as a .crv file.
* Map typed frontmatter (yaml/json/toml) to excerpt, SEO and post meta.
* Cache rendered HTML at save time; render via REST for headless WordPress.

== Installation ==

Requires the PHP extensions `ctype` and `mbstring`.

1. In your dashboard go to Plugins -> Add New, search for "Carve Markup", then install and activate. Or upload the plugin ZIP under Plugins -> Add New -> Upload Plugin.
2. Configure under Settings -> Carve Markup.

In whole-post Carve mode, `<!--nextpage-->` splits WordPress pages. `{.page-break}` above `***` makes a print or PDF break. The off-by-default "Split pages at {.page-break}" setting also splits WordPress pages at top-level print breaks. Each page resolves its own link definitions, footnotes and document abbreviations; site-wide abbreviations apply throughout.

Installing from source (GitHub) instead? Run `composer install --no-dev`, optionally `npm install && npm run build` (Node.js 20.19 or newer) for the in-browser preview, then activate.

== Screenshots ==

1. Editing a Carve block in the visual (WYSIWYG) editor, with the block toolbar.
2. Split view: Carve source on the left, live preview on the right.
3. The rendered post on the front end.
4. The Carve Markup settings screen.

== Changelog ==

= 0.2.5 =
* Fixed: opening a post no longer drops blocks between two Carve blocks.
* Fixed: a post over its length limit shows its text instead of the critical error page.
* Fixed: editing a comment updates the comment on the page.
* Fixed: block themes show comments as formatted Carve.
* Fixed: the Carve Slides block opens in the editor again.
* Fixed: the toolbars and shortcuts insert Carve 0.2 markup, also inside words.
* Fixed: migration keeps `[carve]` shortcodes, paragraphs and line breaks of classic posts.
* Fixed: content tabs show one panel at a time and work with the keyboard.
* Changed: generated footnote and tab ids are unique per page. Links to `#fn1` stop working; heading links stay the same.
* Changed: citations in a whole Carve post are numbered and linked to their entries.
* Posts and comments use carve-php 0.2.4, editor previews use carve-js 0.2.5.

= 0.2.4 =
* Fixed: the block's Visual tab loads every time instead of sometimes staying blank on the first switch.
* Fixed: `wp carve lint` no longer reports "lint threw" for every post.
* Posts, comments, and previews use Carve 0.2.3. Syntax highlighting uses Carve grammars 0.2.9. Style lint checks are off by default.
* New Lint rules setting and `wp carve lint --rules` turn lint checks on or off.

= 0.2.3 =
* The visual editor supports inline and captioned images from the media picker. Selecting text leaves the post unchanged.
* Posts, comments, and previews use Carve 0.2.2. Syntax highlighting uses Carve grammars 0.2.5.

= 0.2.2 =
* Fixed: update the PHP and browser integrations for the Carve 0.2.1 engine APIs.
* Fixed: show Mermaid and WaveDrom diagrams in the block editor preview; Mermaid follows color scheme changes.

= 0.2.1 =
* Fixed: an `excerpt` in a whole-post Carve post's frontmatter is used as its excerpt when it has no hand-written one.
* Fixed: posts, comments and the preview render curly quotes, dashes and ellipses again with default settings; Settings > Content > Typography > Smart typography turns them off.
* Fixed: the block editor no longer reports invalid content for Carve blocks with saved fallback HTML.
* Fixed: split mode keeps the syntax highlighting inside the source box.
* New: `wp carve upgrade` previews and writes Carve 0.1 source upgrades in stored posts, blocks and comments.
* carve-grammars 0.2.1 makes the first editor highlight more reliable.

= 0.2.0 =
* Breaking: posts, comments, previews and the visual editor render Carve 0.2. Run the 0.2 upgrade tool (`carve upgrade`) on content written for 0.1.
* Breaking: the `wpcarve_converter` action is gone; register extensions through the `wpcarve_extensions` filter.
* Breaking: BBCode paste and import convert in the block editor instead of on the server.
* The visual editor loads and writes Carve directly through the carve-grammars 0.2 Tiptap kit.
* Markdown, Djot, BBCode and HTML paste, import and migration work on Carve 0.2.
* Settings > Content > Extensions toggles tabs, details, spoiler, code group, list table, image fence and semantic span.
* Soft breaks, the smart-quote locale, tab width, Torchlight, heading numbers, citations and media embeds work on the 0.2 engine.
* Code blocks highlight selected lines, including captioned blocks.
* Whole-post Carve posts can paginate at top-level `{.page-break}` thematic breaks when the setting is enabled.

= 0.1.14 =
* Security: a password-protected post written in whole-post Carve mode shows the password form again instead of its text.
* Fixed: a Carve post split with `<!--nextpage-->` shows one page at a time and keeps its page links; feeds and excerpts no longer show the marker.

= 0.1.13 =
* Breaking: a `---` on the first line with no closer is frontmatter to the end of the post; write `***` for a thematic break.
* Breaking: letter and roman list markers with a dot need two spaces (`a.  item`), so initials such as `J. R. R.` stay prose.
* Breaking: migration reads only `data-carve-*` carriers, and lint suppression accepts only `heading-level-skip`, not `a11y/heading-jump`.
* Changed: the server renderer, preview and editors use the carve 0.1.14 engines (carve-php 0.1.17, carve 0.1.17, carve-grammars 0.1.24), so some documents render differently.
* Rendering, preview, highlighting and the visual editor follow the carve 0.1.14 spec, including braced table cell alignment (`|={>}`).
* `wp carve lint` honors `%% carve-lint-disable` suppression comments.
* CSV and TSV table includes can select rows and columns, and Markdown migration turns GitHub alerts into admonitions.
* The Divider button inserts `***`.
* Captioned diff fences get diff rows, and editor highlighting colors captions.
* Carve blocks save fallback HTML, keeping published content visible when the plugin is inactive.
* Deactivation can convert Carve blocks to standard WordPress blocks; WP-CLI can run the same conversion.
* The profile guide lists measured capabilities for each content profile.
* Untrusted Carve renders have configurable budgets on the Advanced settings tab.
* The editor, published code fences and Torchlight share one light and dark Carve color palette.

= 0.1.12 =
* Carve source is highlighted in every Carve editor field, and Enter, Tab and Shift+Tab continue, nest and outdent list items.
* Task states are styled in published content and the visual editor, and task checkbox labels survive sanitization.
* Each Carve block reopens on its last tab after a reload and keeps it when moved.
* The revisions screen shows Carve source as a line diff.

= 0.1.11 =
* Progress, blocked, and open alias task markers remain intact in source and visual editing.
* Preview and rendered content use current published Carve engines.
* Fixed: with Torchlight highlighting on, a code fence right after another one inside a section keeps its code lines unindented.
* New: with Torchlight highlighting on, csv and tsv fences show their separators and quoted fields.

= 0.1.10 =
* Fixed: with Torchlight highlighting on, code fences placed back to back keep their code text as written instead of gaining indentation.
* Fixed: highlighted carve fences color a `+` as a continuation marker only where Carve attaches it, and the visual editor opens a document holding an empty line block.
* New: `wp carve lint` reports every carve-php linter finding by line, column and rule, plus media directives that render no embed.
* Changed: bundled carve-php main at a320ec67d82e (after 0.1.14) and, in the browser, carve 0.1.13 with carve-grammars 0.1.18, plus carve-php-media-embed 0.1.6; this adds code-block includes and the newer continuation-marker and description rules, so some documents render differently and more correctly.

= 0.1.9 =
* Fixed: the classic and block editors hold the previous preview while an unfinished list marker is under the cursor.
* Fixed: a continued table cell joins its lines with one space in the visual editor and keeps its text through visual editing.
* Fixed: Tab nests a list item at its parent's content column, and a compare block counts every Carve pair.
* New: Enter continues lists in both source editors; Tab and Shift+Tab nest items in the block and CodeMirror editors.
* Changed: the browser and server engines move to carve 0.1.11, carve-grammars 0.1.15 and carve-php 0.1.12, and safe Markdown migrations now include preserved headings and lists.

= 0.1.8 =
* Changed: bundled the carve-php 0.1.11 and in-browser carve-js 0.1.10 engines; an engine release can change rendered output, so documents can render differently and more correctly.
* Fixed: the block editor's live preview and the published page agree on a cross-reference whose target differs from the heading id only in case; the shipped browser bundle showed a working link where the server rendered literal source.

= 0.1.7 =
* New: the Image control in all three editors opens the WordPress media library instead of prompting for a URL; the insert carries the attachment's `wp-image-N` class so core adds width, height, srcset and sizes, and alt text and caption come from the library once on insert.
* Changed: a quoted fence title renders as a filename bar from the standard `title` attribute, and the plain renderer carries the title into the front-end code wrapper.
* Changed: the editor toolbar keeps the selection - link, image and media controls open a URL input with the selected text intact, a fence or inline construct wraps what was selected, and a footnote lands after its anchor text.
* Changed: bundled the carve-php 0.1.10 and carve-grammars v0.1.11 engines (from 0.1.9 and v0.1.9), and the in-browser engine carve 0.1.9 and carve-grammars 0.1.11; an engine release can change rendered output, so documents can render differently and more correctly.
* Fixed: code-fence title and language chrome stays inside Split and Preview blocks instead of escaping the block it belongs to.
* Fixed: fence language badges and title bars are muted in dark mode, and the editor's language picker matches; an explicit light theme keeps the light colors.
* Fixed: a `{.diff}` fence gets syntax highlighting and diff rows at once, keeps the line number ahead of the marker when the gutter is on, and keeps its add and remove wash in dark mode.
* Fixed: an img fence's sanitized SVG renders again - its `data:` URI did not survive wp_kses, so every img fence showed a broken image.
* Fixed: a `::: toc` directive renders its contents list instead of an empty bordered box.
* Fixed: `@name` and `#tag` render as literal text when the mentions setting is off, in posts, in comments and on the public comment-preview endpoint.
* Fixed: an image the engine promotes out of its paragraph renders as a block, with one line of rhythm before whatever follows it.
* Fixed: a second toolbar click removes an inline mark instead of doubling its delimiters, on all three source toolbars.
* Fixed: toolbar buttons in the classic source editor leave the caret and selection where the author expects.
* Fixed: the in-browser preview renders img fences, list tables and the colon spelling of a semantic span, which previously rendered only on the front end.
* Fixed: a cached post re-renders after the bundled engine moves, because the render cache signature now carries the engine version.
* Fixed: a highlight keeps its own ink, so `=highlight=` stays readable on a dark theme - it inherited the theme's prose color over a fixed light wash and computed 1.01:1; a nested link, insertion or deletion inherits that ink too.

= 0.1.6 =
* New: include directives expand behind the `unfiltered_html` capability - a post expands them only if the user who last saved it held it, a preview of a saved post follows the post's stored trust bit, and a new `include_root` setting names the containment root.
* New: import and paste conversions retain version 2 fidelity reports; the block editor shows findings, imported posts keep an audit report, and bulk migration requires review for non-lossless results.
* New: a `{.diff}` code fence renders as a diff overlay instead of ordinary highlighted code.
* New: the visual editor supports the structured inline editors from carve-grammars, so comment, literal, and raw-inline payloads are editable in place.
* Changed: bulk and CLI migration require `--force` for unverified Markdown as well as degraded or dropped results, and show the findings first.
* Changed: bundled the carve-php 0.1.9 and carve-grammars 0.1.9 engines (from 0.1.7 and v0.1.6), which add include expansion and the version 2 fidelity reports, change how the Markdown target spells emphasis and strike, and change several shapes the Carve writer emits; documents using those constructs can render differently and more correctly.

= 0.1.5 =
* New: native block-editor blocks for admonitions, code groups, and tables with spans, each retaining copyable Carve source and a server-rendered preview.
* New: Carve excerpts, source viewing, and `.crv` exports now include focused native blocks and slide blocks, including those nested inside Groups or Columns.
* Changed: improved Carve split editing and switched the editor to native browser fullscreen.
* Changed: bundled the carve-php 0.1.7 engine (and carve-grammars v0.1.6), a parser-correctness pass on how nested containers own the blocks written beneath them; documents mixing quotes, lists, description bodies, and footnote bodies can render differently and more correctly.
* Fixed: visual editing no longer overwrites a newer block value after Undo, a revision restore, or another editor changing the source during the session.
* Security: bound authenticated REST rendering to one megabyte by default, adjustable with the `wpcarve_render_max_bytes` filter.

= 0.1.4 =
* New: source-first Carve Documents (Posts -> Add Carve Document) store the whole post body as raw `.crv`, with Write / Split / Preview views, a formatting toolbar, `.crv` download, and lossless conversion to and from a Gutenberg Carve block.
* New: opt-in "Written with Carve" article footer, plus independent inline viewing and lossless `.crv` download of the original public post source, with site defaults and per-post overrides.
* Changed: bundled the latest carve-php development engine for the upcoming release, including correct omission of an external link target when new-tab behavior is disabled.

= 0.1.3 =
* New: Carve Workbench document health diagnostics, heading navigation, searchable commands, and semantic changes since the last save.
* New: per-block CSL-JSON bibliographies with numbered or author-date citations, unresolved-key diagnostics, references, and backlinks.
* Changed: refreshed release dependencies and removed the local Phiki offset patch now that Phiki 2.2.1 contains the fix upstream.
* New: optional dark-mode code theme (the `torchlight_theme_dark` setting) - code blocks render both palettes and switch by the visitor's color scheme, with a site theme toggle winning over the OS in both directions.
* Fixed: Mermaid diagrams render in the effective color scheme and re-render on scheme changes, without the "Syntax error in text" a race with the vendor auto-run could cause.
* Fixed: all dark-mode surface styles (admonitions, tabs, code groups, TOC boxes, comment tabs) follow a site theme toggle in both directions, not only the OS preference.
* Fixed: carve code-fence highlighting ships dark palettes (no light-theme colors on dark backgrounds), closing inline delimiters keep their color, underlined text is styled again, and the overlay now covers every construct.
* Fixed: pasting Carve no longer offers a bogus "convert from Markdown" prompt, and the block excerpt renders from the Carve source instead of leaking raw block markup onto archive pages.
* Fixed: code-group tab strips follow the theme in dark mode; the phiki offset patcher fails loudly on read/write errors; local assets cache-bust by file mtime.

= 0.1.2 =
* New: bulk migration screen (Tools -> Carve Migrate) converts existing posts to Carve without WP-CLI; the list is a dry-run preview.
* New: opt-in diagram export - hover a rendered diagram to Copy SVG or Download it (SVG, or PNG for Chart.js/Vega-Lite). Enable under Settings -> Code & diagrams.
* Security: the public comment-preview endpoint is now gated and per-IP rate-limited; the paste-ingest endpoint rejects oversized input.
* Fixed: changing a rendering setting (table of contents, smart quotes, theme, diagram toggles) now refreshes cached posts instead of serving stale HTML.
* Fixed: [carve] shortcode fence titles such as ::: tab "Overview" keep their quotes and parse correctly.
* Fixed: admonitions with a custom title keep their per-type icon.
* Fixed: the Write-mode source field no longer grows past the viewport, keeping the mode tabs reachable.
* Changed: the front-end stylesheet loads only on pages that actually render Carve.
* Changed: minimum WordPress raised to 6.3 (blocks use Block API v3).

= 0.1.1 =
* Fixed content tabs and code groups: added the missing tab styles and preserved the radio group name through sanitization, so panels switch correctly.
* Inline code now has a background and images are constrained to their container width.
* The table of contents renders as a collapsible disclosure (closed by default, opens on click).
* The block's live preview now renders tabs, details, spoilers and code groups as interactive widgets, matching the published output.

= 0.1.0 =
* Initial release: render Carve in posts, pages and comments; [carve] shortcode and carve/markup + carve/slides blocks.
* Visual (WYSIWYG) editor with Write / Split / Visual / Preview tabs, a unified toolbar, an in-block code-language picker and keyboard shortcuts.
* Import Markdown / Djot / BBCode / HTML and export posts as .crv.
* Live in-browser preview, frontmatter-to-meta, content profiles, table of contents, heading permalinks, smart quotes, diagram renderers, media embeds, bundled syntax highlighting, render caching and a REST endpoint.
