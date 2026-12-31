# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.2.5] - 2026-12-30

### Breaking

- Generated ids of footnotes, tabs and code groups start with the post id and a hash of the source, for example `p42-a3f9c1d2-fn1`, and ids in comments start with `comment-<id>-`. Update links that point to a single footnote such as `#fn1`. Heading ids in posts and ids you wrote keep their names (#300).
- In a whole Carve post, the source in a `[carve]` shortcode is read as written. Posts migrated with an older version may hold extra backslashes there, such as `[carve]\*b*[/carve]`. Remove them (#307).
- One post reads at most 1,000 includes, refused ones counted too. Later ones stay as written, and `include-budget` reports them. Split a post that needs more (#308).
- The plugin needs the PHP extensions `ctype` and `mbstring`. Enable them before you update (#308).

### Fixes

**Posts and the block editor**

- Opening a post in the block editor no longer drops the blocks between two Carve blocks. Carve blocks inside groups and columns keep their saved HTML, so they stay visible when the plugin is inactive. A Carve Document that shows block comments in a code sample is saved as written (#290).
- A post over the length limit of its content profile shows its text with reduced formatting, and its editor opens again. Before, every view ended in the critical error page. `/carve/v1/render` answers such a source with HTTP 413 (#296).
- Citations in a whole Carve post are numbered and linked to their entries, as in the preview. Before, the page showed the bare key (#299).
- Footnotes, tabs and code groups in separate blocks, slides, shortcodes, posts and comments on one page no longer share ids, so footnote links and tab switches reach the right one (#300).
- With smart typography off, WordPress no longer curls the quotes of Carve posts, blocks, comments and slides, block themes included (#293, #306).
- Rendering a Carve post no longer turns off `wpautop` for the posts after it. Saving with the render cache off removes the stored HTML, so an old version cannot come back. Site abbreviations no longer turn frontmatter into visible text (#293).
- Content tabs show one panel at a time, follow dark mode and work with the arrow keys (#294).
- Code groups in separate blocks of the editor preview switch independently (#306).
- The Carve Slides block opens in the editor again. Before, it only said that the block has an error (#311).
- The plugin asks WordPress for its higher memory limit when a post has more than 50 KB of source or uses includes (#311).

**`[carve]` shortcode**

- Tags in code samples stay, two paragraphs stay two paragraphs, and the scripts for diagrams, math and code load for posts with the shortcode. In classic posts a tag typed outside a code sample now shows as text (#306).
- In a whole Carve post the shortcode is a document of its own, so its footnotes and link definitions no longer mix with the text around it (#307).

**Migration and WP-CLI**

- `wp carve migrate` leaves `[carve]` shortcodes as written and keeps the paragraphs and line breaks of classic posts. Markdown tasks and reference links no longer count as unknown shortcodes, and a post over the import limits is reported instead of ending the run (#307).
- `wp carve migrate` skips posts that are Carve Documents already, `--force` included. A migration or `wp carve upgrade --write` whose save or backup fails leaves the post alone and is reported as failed (#291).
- `wp carve lint` and the block health panel no longer report the closing `[/carve]` tag as unclosed emphasis (#309).

**Comments**

- Editing a comment in the admin, over REST or with WP-CLI updates the comment on the page. The edit form shows the original Carve source (#306).
- Block themes show comments as formatted Carve instead of the source text (#311).
- Submitted comments keep their backslashes, and the preview keeps tags in code samples and percent escapes in URLs (#292).

**Editors**

- The toolbars, shortcuts, menus and the syntax sheet insert the Carve 0.2 forms for underline, strike, highlight, dividers and citations. Before, some inserted 0.1 markup that shows as plain text (#295, #297).
- Bold and Italic work on part of a word and between two marked words. A second click restores the text, and a button that cannot apply says why (#298, #306, #307).
- The workbench finds citation keys in the parsed document, so it no longer warns about valid citations. Linting a document with thousands of findings is several times faster (#295).

**Uninstall and highlighting**

- Uninstalling removes all plugin data except the copies of original sources (#294).
- With Torchlight on, a code fence keeps its `id`, `style` and other attributes (#306).
- A `chart` fence of type pie, doughnut or polar area gives each slice its own color (#308).
- The embed button of the visual editor also works directly behind a word. It puts a space in front of the embed there (#308).

### Improvements

- With Chart.js charts turned on, `{chart=bar}`, `{chart=line}` or `{chart=pie}` above a table draws a chart from it. The table stays below the chart (#308).
- Posts and comments use carve-php 0.2.4, editor previews use carve-js 0.2.5, and syntax highlighting uses carve-grammars 0.2.11 (#308).
- The visual editor uses Tiptap 3.35.3, and imports use league/commonmark 2.12.2 (#307).

## [0.2.4] - 2026-12-19

### Fixes

- The block's Visual tab loads every time. Before, the editor area could stay blank on the first switch until you went back to Write and tried again (#283).
- The Visual toolbar (Inline math, Link, Image) no longer copies hidden comment, raw-block or frontmatter text into the post (#282).
- The visual editor keeps figures, tables and pasted content intact in more edits, from the carve-grammars 0.2.6 to 0.2.9 editor kit fixes (#282, #285).
- `wp carve lint` works in the plugin from WordPress.org and the release zip. In 0.2.3 it reported `lint threw` for every post there, because the build for older PHP versions broke the linter's lookup keys (#288).

### Improvements

- Posts, comments and previews use carve-php 0.2.3 and carve-js 0.2.3, and syntax highlighting uses Carve grammars 0.2.9. Fence and div openers accept a trailing attribute block. The eight style lint checks, such as `heading-marker-mixed` and `table-column-arity`, are now off by default, so `wp carve lint` and the block health panel report fewer findings (#285).
- New `lint_rules` setting (Settings > Carve Markup > Advanced > Linting) turns lint checks on or off for `wp carve lint` and the block health panel, one `rule-id: on|off` per line. `wp carve lint --rules=id:on,id:off` overrides it for one run, and the `wpcarve_lint_rules` filter adjusts it in code (#286).

## [0.2.3] - 2026-12-15

### Fixes

- The visual editor can insert and reopen inline and captioned images from the WordPress media picker with the updated editor kit (#280).
- Selecting text in the visual editor leaves the post unchanged, even when it ends in a block quote (#280).

### Improvements

- Post and comment rendering is built on carve-php 0.2.2. Editor previews use carve-js 0.2.2, and syntax highlighting uses Carve grammars 0.2.5 (#278, #280).

## [0.2.2] - 2026-12-13

### Fixes

- Posts, comments, previews, and editor conversions use the published Carve PHP and JavaScript 0.2.1 engines. Extension hooks, typed AST 3.0 data, lint findings, and plain-text excerpts follow their current APIs (#273).
- The visual editor and preview keep heading IDs, tables, symbols, and highlighted code consistent with the server renderer after the engine update (#273).
- Mermaid and WaveDrom diagrams appear in the Split and Preview modes of the Carve block, and Mermaid follows color scheme changes there (#274, #276).

### Improvements

- Update the syntax grammars to the published 0.2.3 release for correct smart typography highlighting, including arrows after operator characters (#277), and media embeds to 0.2.1 (#273).
- Settings help uses the Carve 0.2 wiki link syntax, and the README directs readers to the license file (#269, #272).

## [0.2.1] - 2026-12-05

### Fixes

- An `excerpt` in the frontmatter of a whole-post Carve post is its excerpt when it has no hand-written one and Frontmatter to meta is on. The plugin stored it on save but never showed it, so archives and feeds used the first 55 words instead (#265).
- `_wpcarve_frontmatter` keeps the JSON escapes of its values. A quote or backslash in a frontmatter value used to leave the stored JSON unreadable (#266).
- `wp carve upgrade` keeps private post and comment source in owner-only temporary files, rejects fractional or exponent-form post IDs, and can resume a release after its ZIP was uploaded (#266).
- Split mode in the Carve block keeps the syntax highlighting inside the source box. The highlight layer used to grow to the preview's height and paint text below the input, and the two panes now end at the same height (#262).
- The block editor no longer reports "Block contains unexpected or invalid content" for Carve blocks that carry saved fallback HTML. The editor now loads them without it; the next save writes it back (#261).
- Posts, comments and the preview render curly quotes, dashes and ellipses again with default settings, as they did in 0.1. The new Settings > Content > Typography > Smart typography toggle (`smart_typography`, on by default) turns them off; `smart_quotes` now only adds the locale quote style on top (#257).

- Settings help shows the Carve 0.2 `:wiki[Page Title]` syntax and points to `wp carve upgrade` for stored 0.1 posts (#268).

### Improvements

- Update carve-grammars to 0.2.1 for more reliable first Shiki highlighting.
- Add `wp carve upgrade` to preview and write Carve 0.1 source upgrades in stored posts, blocks and comments (#258).

## [0.2.0] - 2026-12-04

The plugin moves to Carve 0.2: the server renderer runs carve-php 0.2, and the preview and editors run carve-js 0.2 with carve-grammars 0.2. Source written for 0.1 needs the 0.2 upgrade tool (`carve upgrade`); see the Carve spec's `UPGRADING.md`.

### Breaking

- Posts, comments, previews and the visual editor render Carve 0.2: headings are written `= Title`, underline, strike and highlight are braced only (`{_u_}`, `{~s~}`, `{=m=}`), wiki links are `:wiki[Page]` and citations `:cite[key]` (#220).
- The `wpcarve_converter` action is gone; register carve-php 0.2 extension definitions through the new `wpcarve_extensions` filter (#220).
- BBCode paste and import convert in the block editor through carve-js; the server answers BBCode with 422 and `browser: true` (#227).
- The heading level shift reaches the engine as its `headingShift` option, and a heading shifted past level 6 renders as `<div role="heading" aria-level="7">` (#236).

### Improvements

- Whole-post Carve posts can opt into WordPress pagination at top-level `{.page-break}` thematic breaks. `<!--nextpage-->` still paginates, and lint now gives a portability hint for it (#251).
- The visual editor runs on the carve-grammars 0.2 Tiptap kit: it loads and writes Carve directly, and its admonition, details, spoiler and embed toolbar commands insert real Carve (#222).
- Markdown and Djot paste, file import and bulk migration import through carve-php 0.2; Markdown reads GitHub Flavored Markdown (#223).
- Details, spoilers, list tables, heading numbers and citations with an external bibliography render through the 0.2 engine (#223).
- A new Settings > Content > Extensions group toggles tabs, details, spoiler, code group, list table, image fence and semantic span by name, on the server and in the preview alike (#227).
- The soft-break, smart-quote locale and tab width settings take effect again, Torchlight highlights through the engine's code block renderer, and excerpts use the engine's plain writer (#227).
- `:youtube[...]`, `:vimeo[...]` and `:media[...]` embeds render and lint again when media embeds are on (#228).
- Table of contents, `::: toc`, heading permalinks, external link attributes and wiki links are rebuilt on the 0.2 engine (#220).
- Headings shifted past h6 get heading styles on the front end and in the editor previews, and muted editor headings stay readable on the dark preview (#237).
- A `::youtube[ID]` line renders as a block embed (#247).
- Code blocks can highlight selected lines, including captioned blocks (#243).

## [0.1.14] - 2026-11-28

A security and pagination fix for whole-post Carve posts.

### Fixes

- A password-protected whole-post Carve post shows WordPress's password form again; before, the Carve render replaced it with the post text, so anyone could read it.
- A whole-post Carve post split with `<!--nextpage-->` shows one page at a time, and block themes keep the page links; before, every page showed the whole post with the marker as text. Feeds and excerpts keep the whole post and drop the marker.

## [0.1.13] - 2026-11-12

Carve blocks retain rendered content when the plugin is unavailable, and deactivation can convert them to standard WordPress blocks. Rendering untrusted content now has configurable budgets. The server renderer, preview and editors move to the carve 0.1.14 engines: carve-php 0.1.17, carve 0.1.17, carve-grammars 0.1.24 and carve-php-media-embed 0.1.7.

### Breaking

- A `---` on the first line with no closer is frontmatter to the end of the post; write `***` for a thematic break (markup-carve/carve#5016).
- A letter or roman marker with a dot needs two spaces (`a.  item`), so `J. R. R. Tolkien` stays prose; Enter no longer continues such a line as a list (markup-carve/carve#4811, #209, #212).
- Lint rule ids `fence-delimiter-indentation`, `raw-block-syntax` and the alias `a11y/heading-jump` are gone (use `heading-level-skip`); migration and paste import no longer read `data-djot-*` carriers (markup-carve/carve#5735, #212).

### Fixes

- Carve blocks save fallback HTML so published content remains visible when the plugin is inactive (#198).
- Captioned `{.diff}` fences get diff rows, with and without Torchlight; the class sits on the figure (#207).
- Editor highlighting colors the caption marker and caption text with the shared palette's caption roles (#207).

### Improvements

- Deactivation offers to convert Carve blocks to standard WordPress blocks, with a WP-CLI command for the same conversion (#199).
- The profile guide shows measured capabilities for each content profile (#200).
- Untrusted Carve renders have configurable budgets on the Advanced settings tab (#201, #202).
- Editor highlighting, published code fences and Torchlight use the shared Carve light and dark syntax palette (#203).
- The Divider button and toolbar insert `***`, and the workbench keeps the engine's lint severity (#208).
- Rendering, preview and the visual editor follow the carve 0.1.14 spec: braced table cell alignment (`|={>}`), the one `+` attach rule and the block layout rulings (#206, #212).
- Editor highlighting follows the 0.1.14 grammars, including braced cell alignment and an unclosed first-line `---` (markup-carve/carve-grammars#828, #212); the grammars come from the published carve-grammars 0.1.24, so paths and snake_case words such as `/usr/local/` and `_my_var_` are no longer emphasis (#215, #216).
- `wp carve lint` honors `%% carve-lint-disable` suppression comments and reports the new carve-php lint rules (#212).
- CSV and TSV table includes select records and columns with the `rows` and `cols` include options (#212).
- Markdown migration turns GitHub alerts into admonitions and HTML comments into Carve comments (#212).

**Full Changelog**: https://github.com/markup-carve/wp-carve/compare/0.1.12...0.1.13

## [0.1.12] - 2026-10-26

Carve source is highlighted wherever you write it, task states are styled, each block remembers its tab, and revisions show readable Carve diffs.

### Fixes

- Task checkbox labels survive WordPress sanitization, and nested task boxes keep their own state (#189).
- A Carve block keeps its open tab when it moves, including into a container, and a new empty block starts in Write (#190).

### Improvements

- Carve source is highlighted in Documents, Gutenberg blocks, Slides, focused blocks and comment Write fields, and Enter, Tab and Shift+Tab continue, nest and outdent list items in every source field (#188).
- Progress, blocked and the other task states are styled in published content and the visual editor (#189).
- Each Carve block reopens on its last tab (Write, Split, Preview or Visual) after an editor reload (#189, #190).
- The revisions screen shows Carve source as a line diff and keeps unchanged blocks aligned (#191).

**Full Changelog**: https://github.com/markup-carve/wp-carve/compare/0.1.11...0.1.12

## [0.1.11] - 2026-10-26

Task lists keep progress, blocked, and open alias states across the source and visual editors, and Torchlight highlighting handles adjacent code blocks and CSV or TSV fences. The browser preview and server renderer use the published Carve engines.

### Fixes

- Adjacent highlighted code fences keep their original lines inside sections, with each block ending on its own line (#174, #175).

### Improvements

- Progress `[/]`, blocked `[!]`, and open alias `[_]` task markers remain intact when editing and saving (#183, #184).
- CSV and TSV fences color separators and quoted fields, including a CSV fence inside a Carve fence (#175).
- Preview and rendered content follow the current Carve engine and grammar behavior (#182, #184).

**Full Changelog**: https://github.com/markup-carve/wp-carve/compare/0.1.10...0.1.11

## [0.1.10] - 2026-10-23

### Fixes

- Code fences placed back to back keep their code text as written. With Torchlight highlighting on, the second and later blocks gained indentation inside a section, a container, a details block or a spoiler (#169, #170).
- Highlighted `carve` fences color a `+` as a continuation marker only where Carve attaches it, so `>+` and `>>+` read as text. The visual editor opens a document that holds an empty line block (#173).

### Improvements

- The server renderer moves to carve-php `dev-main` at a320ec67d82e (after 0.1.14, with markup-carve/carve-php#3760), and the browser preview and visual editor to carve 0.1.13 with carve-grammars 0.1.18. Media embeds use carve-php-media-embed 0.1.6 (#169, #170, #173).
- Includes can insert a source file, or one named region of it, as a code block (`{{ file.php @code:php }}`) (#169).
- Continuation markers, quote prefixes and description columns follow the Carve 0.1.11 rules, so some documents render differently (#169).
- `wp carve lint` runs carve-php's document linter on every Carve source and lists each finding by line, column and rule. With media embeds on, it also reports a media directive that renders no embed. A post with findings reports `WARN` (#172, #173).

## [0.1.9] - 2026-10-14

### Fixes

- The classic and block editors hold the previous preview while the cursor sits on an unfinished list marker (#164).
- Tab nests a list item at its parent's content column (#162).
- A compare block counts every Carve pair, not one per block (#158).
- A table continuation line joins its cell with one space in the visual editor, and the cell text survives a round trip (#166).

### Improvements

- Enter continues a list item in both source editors. Tab and Shift+Tab nest and un-nest items in the block and CodeMirror editors (#160, #162).
- Markdown with preserved headings, lists and bold text can now pass the migration safety check (#165).
- The browser renderer uses carve 0.1.11 with carve-grammars 0.1.15, and the server renderer uses carve-php 0.1.12 (#165, #166).

## [0.1.8] - 2026-10-08

### Fixes

- The block editor's live preview and the published page agree on a
  cross-reference whose target differs only in case. The shipped browser bundle
  was a build of carve-js 0.1.9, which still resolved `</#getting-started>`
  against a heading id of `Getting-Started`, while the server engine renders it
  as literal text - so an author saw a working link in the preview and published
  escaped source. A test now renders the shipped bundle and the pinned engine
  side by side, so a bundle built from a different release fails the build
  (#152).

### Changed

- The engines move to carve-php 0.1.11 and carve-js 0.1.10. The frozen corpus
  the shipped PHP engine is measured against moves with it, to the spec revision
  carve-php 0.1.11 itself pins: 0 of 2225 documents render differently (#152).

## [0.1.7] - 2026-10-01

### Fixes

- Code-fence title and language chrome stays inside Split and Preview blocks
  instead of escaping the block it belongs to. A rendered diagram block is left
  alone (#126).
- Fence language badges and title bars are muted in dark mode, and the editor's
  language picker matches. Both the OS setting and the site theme toggle apply
  it; an explicit light theme keeps the light colors (#127).
- A `{.diff}` fence gets syntax highlighting and diff rows at once instead of
  one or the other, keeps the line number ahead of the marker when the gutter is
  on, and keeps its add and remove wash in dark mode under both the OS setting
  and the site theme toggle (#134, #135, #145).
- An img fence's sanitized SVG renders again. Its `data:` URI did not survive
  `wp_kses`, so every img fence on every surface showed a broken image (#139).
- A `::: toc` directive renders its contents list instead of an empty bordered
  box (#138).
- `@name` and `#tag` render as their literal source text when the mentions
  setting is off, in posts, in comments and on the public comment-preview
  endpoint (#143).
- An image the engine promotes out of its paragraph renders as a block, with one
  line of rhythm before whatever follows it, instead of sitting inline beside
  the next image (#140, #141).
- A second toolbar click removes an inline mark instead of doubling its
  delimiters, in the block source editor, the classic source editor and the
  comment toolbar (#142).
- Toolbar buttons in the classic source editor leave the caret and selection
  where the author expects: Heading 2 carries the selection along with the
  prefix, and an inserted block template lands the caret on its empty body line
  instead of selecting the whole template (#144).
- The in-browser preview renders img fences, list tables and the colon spelling
  of a semantic span, which previously rendered only on the front end (#146).
- A cached post re-renders after the bundled engine moves. The render cache
  signature now carries the engine version, so an engine upgrade inside the
  Composer caret range no longer serves HTML an older engine produced (#136).
- A highlight keeps its own ink, so `=highlight=` stays readable on a dark
  theme. It inherited the theme's prose color over a fixed light wash, which
  computed 1.01:1 under both the OS setting and the site theme toggle. A nested
  link, insertion or deletion inside a highlight inherits that ink too (#149).

### Improvements

- The Image control in all three editors opens the WordPress media library
  instead of prompting for a URL. The insert carries the attachment's
  `wp-image-N` class, so core adds width, height, srcset and sizes after Carve
  has rendered, and alt text and caption are read from the library once on
  insert (#137).
- A quoted fence title renders as a filename bar from the standard `title`
  attribute, and the plain renderer carries the title into the front-end code
  wrapper (#126).
- The editor toolbar keeps the selection. Link, image and media controls open a
  URL input with the selected text intact, a fence or inline construct wraps
  what was selected, and a footnote lands after its anchor text. Table, math and
  highlight output is corrected, and an existing escape in a URL is handled
  (#128).
- Bundled engines move to the `markup-carve/carve-php` 0.1.10 and
  `markup-carve/carve-grammars` v0.1.11 releases, from 0.1.9 and v0.1.9, and the
  in-browser engine to carve 0.1.9 and carve-grammars 0.1.11 from 0.1.7 and
  0.1.9. An engine release can change rendered output, so documents can render
  differently, and more correctly, than under the previous pin (#130).

## [0.1.6] - 2026-09-22

### Added

- Include directives expand behind the `unfiltered_html` capability. A post
  expands them only when the user who last saved it held that capability,
  re-evaluated on every save, and a preview of a saved post follows the post's
  stored trust bit rather than the requester's own. A new `include_root` setting
  names the containment root; a relative or missing root expands nothing.
  Refusals surface as render warnings and after a save, and the render cache
  tracks every dependency so a changed, new, or removed target invalidates it.
- Import and paste conversions now retain version 2 fidelity reports. The block
  editor shows findings after conversion, imported posts keep an audit report,
  and bulk migration requires review for non-lossless results.
- A `{.diff}` code fence renders as a diff overlay instead of ordinary
  highlighted code, which is what Carve core's `<pre class="diff">` output asks
  the host to do.
- The visual editor supports the structured inline editors from
  `carve-grammars`, so comment, literal, and raw-inline payloads are editable in
  place, with styling for anchored inline and embed controls.

### Changed

- Bulk and CLI migration now require `--force` for unverified Markdown as well
  as degraded/dropped results, and show the findings before that decision.
- Updated the bundled engines to the `markup-carve/carve-php` 0.1.9 and
  `markup-carve/carve-grammars` 0.1.9 releases, from 0.1.7 and v0.1.6. Those two
  engine releases add the include expansion and the version 2 fidelity reports
  this release surfaces, change how the Markdown target spells emphasis and
  strike in several shapes, change several shapes the Carve writer emits, and
  fix mention and tag reporting. Documents using those constructs can render
  differently, and more correctly, than under the previous pin.

## [0.1.5] - 2026-09-09

### Changed

- Improved Carve split editing and switched the editor to native browser
  fullscreen.
- Updated the bundled `markup-carve/carve-php` engine to the 0.1.7 release
  commit, and `markup-carve/carve-grammars` to v0.1.6. The engine's 0.1.7 is
  mostly a parser-correctness pass on how nested containers own the blocks
  written beneath them: a definition, comment, or other block opener written at
  or past a list item's, description body's, or footnote body's content column
  now goes to the right owner, and a container body keeps its own indented
  content. Documents mixing quotes, lists, description bodies, and footnote
  bodies can therefore render differently, and more correctly, than they did
  under the previous pin.

### Added

- Native block-editor blocks for admonitions, code groups, and tables with
  spans, each retaining copyable Carve source and a server-rendered preview.
- Carve excerpts, source viewing, and `.crv` exports now include focused native
  blocks and slide blocks, including those nested inside Groups or Columns.

### Fixed

- Visual editing no longer overwrites a newer block value after Undo, a
  revision restore, or another editor changes the source during the session.

### Security

- Bound authenticated REST rendering to one megabyte by default. Sites can
  adjust the limit with `wpcarve_render_max_bytes`.

## [0.1.4] - 2026-08-28

### Changed

- Updated the bundled `markup-carve/carve-php` engine to the latest `dev-main`
  revision for the upcoming release, including the upstream fix that omits an
  external link's `target` attribute when opening links in a new tab is disabled.
- Removed wp-carve's temporary post-render cleanup for the empty external-link
  target now that the engine handles that configuration directly.

### Added

- Carve Documents: a source-first post mode (Posts -> Add Carve Document) that
  stores the whole post body as raw `.crv`, with Write/Split/Preview views, a
  formatting toolbar, `.crv` download, and lossless conversion to and from a
  Gutenberg Carve block (#83).
- Added an opt-in “Written with Carve” article footer plus independent inline
  viewing and lossless `.crv` download of the original public post source, with
  site defaults and per-post overrides (#82).
- `attribution_plugin_link` (default `true`) controls whether that footer also
  links to the Carve Markup WordPress plugin listing (#83).

## [0.1.3] - 2026-08-18

### Added

- Added the AST-aware Carve Workbench to the block inspector: live document
  diagnostics with source jumps, a heading navigator, searchable construct
  commands, and semantic changes against the last saved post.
- Added per-block CSL-JSON bibliography management with numbered or author-date
  citations, unresolved-key diagnostics, generated references, and backlinks.
- Documented the security and conflict boundaries for a future Git-backed
  publishing adapter.

### Changed

- Updated runtime and development dependencies before release, including
  `markup-carve/carve-php-media-embed` 0.1.2 and Phiki 2.2.1.
- Removed wp-carve's local Phiki capture-offset patch now that Phiki 2.2.1
  includes the fix upstream.

### Security

- **Bundles carve-php 0.1.5, which probes every candidate in a list-valued URL
  attribute** instead of trusting the value's leading scheme.
  `srcset="safe.png 1x, javascript:alert(1) 2x"` passed the probe on its second
  entry. The plugin ships its `vendor/` to WordPress.org, so the engine users
  run is the one locked here.
- **The first release whose shipped tree is actually downgraded.** The rector
  step that lowers bundled 8.1/8.2 syntax for WordPress.org fataled on every run
  through 0.1.0, 0.1.1 and 0.1.2 behind a `|| true`, so all three shipped
  un-downgraded. The step now fails loudly and a CI lint parses the staged tree
  on a real older interpreter, which is the only thing that can tell a
  downgraded tree from an untouched one.

### Changed

- Excerpts now use Carve's plain-text renderer, preserving readable spacing and omitting footnote definitions.
- An image inside a heading now stays on the heading's line in plain-text and ANSI output instead of splitting it, so excerpts of posts whose headings carry an image read as one line. This comes from moving `markup-carve/carve-php` onto the published 0.1.4 release; the previous commit pin was one commit short of that tag while still calling itself 0.1.4.
- A list-table header cell renders as `<th scope="col">` rather than a bare
  `<th>`, which is what a screen reader needs to associate the column.
- Replaced the pre-release carve-grammars git pin with the published exact
  `@markup-carve/carve-grammars` 0.1.3 package, including the final Tiptap
  footnote-priority fix, and rebuilt the shipped editor bundle from it.
- Synced the PHP, JavaScript, and grammar engines to reproducible revisions
  from their current main branches; Composer pins are now covered by the drift
  monitor as well as npm pins.
- Moved the visual editor to the lossless Carve AST bridge, keeping
  untouched source exact and localizing unsupported constructs.
- Updated the grammar bridge so 58 more corpus documents retain equivalent
  rendered output through a real mounted Tiptap editor (729/892 total).
- Updated vulnerable build dependencies to patched releases and added archive
  attributes for clean source exports.

### Changed

- **Every Carve dependency is now a released version or a pinned revision.**
  `markup-carve/carve-php` and `markup-carve/carve-grammars` were `dev-main`,
  and `@markup-carve/carve` was a git dependency on `#main` with
  `package-lock.json` gitignored - so the JS engine was whatever carve-js `main`
  held at build time, with nothing recording which. The composer lock did pin
  its two, but at a carve-php commit **187 behind** and a carve-grammars commit
  **35 behind**, because `dev-main` only moves when someone runs
  `composer update`.

  The development build now pins the current `main` revisions of carve-php,
  carve-grammars, and carve-js exactly (with the media extension on `^0.1.1`).
  The plugin ships its `vendor/` to WordPress.org, so what resolved at build
  time is what users get; scheduled drift checks report when any pin falls
  behind or leaves its upstream main branch.

### Added

- The `` ```img `` SVG fence renders an inline SVG as a **sanitized,
  browser-sandboxed image** on the front end (a `data:image/svg+xml` `<img>`).
  Inline mode (a live `<svg>` in the page DOM) is deliberately **not** enabled,
  so user-submitted SVG stays isolated. The visual editor keeps the raw
  `` ```img `` source, so it round-trips.

### Changed

- Superscript and subscript follow the Carve spec change: only the braced forms
  `{^sup^}` and `{,sub,}` exist - a bare `^` or `,` is literal text. The editor
  shortcuts (Ctrl/Cmd + . and Ctrl/Cmd + ,) now insert the braced delimiters,
  "clear formatting" strips them, and the syntax cheat sheet and docs list them.

### Fixed

- Mermaid re-renders no longer produce "Syntax error in text": the source
  stash raced mermaid's own DOMContentLoaded auto-run and could capture an
  already-rendered SVG; diagrams are now stashed and parked before the vendor
  scripts run (data-processed blocks the auto-run) and unparked by the
  scheme-aware renderer.
- Mermaid diagrams follow the effective color scheme: the initial render
  picks the mermaid theme from the site toggle (or OS preference) instead of
  always rendering light, and diagrams re-render on scheme changes alongside
  charts.
- All plugin dark-mode surface styles (admonitions, tabs, code groups, TOC
  boxes, comment tabs) now honor a site-level `<html data-theme="dark|light">`
  toggle in both directions, instead of only the OS color-scheme preference -
  matching the behavior the code blocks already had.
- Pasting Carve into the block no longer offers a bogus "convert from
  Markdown" prompt: the sniff triggered on any `[`, `**`, or `# ` - all
  ordinary Carve syntax. Carve-distinctive structure (`:::` fences, `|=`
  table headers, `{.class}` attribute lines) now suppresses the offer, and
  only signals a Carve document cannot contain (HTML tags, BBCode,
  double-delimiter emphasis, setext underlines, `* ` bullets) trigger it.
- Excerpts for carve/markup block posts: they previously fell through to
  core, which drops the dynamic block (empty excerpt) - or, when the block
  comment is malformed (an unescaped `-->` inside the attribute JSON ends
  the comment early), leaks the raw serialized block markup into archive
  pages. The excerpt now renders from the carve source, salvaging the
  attribute JSON even from malformed comments.
- Carve code fences no longer paint GitHub-light token colors onto dark base
  themes: the carve-tuned overlay now ships a dark palette and picks it by the
  base theme's background luminance (the normalized theme `type` field is
  unreliable).
- Closing inline delimiters (`*bold*`, `/italic/`, `~strike~`, ...) keep their
  color: the vendored phiki recovers capture offsets with a first-occurrence
  search, so a closing delimiter identical to the opening one lost its scope.
  `scripts/patch-phiki-offsets.php` patches the vendored copy (Composer hooks
  + the dist build) until the upstream fix ships.
- Underlined text inside carve fences is styled again (the overlay targeted
  `markup.underline.carve` while the grammar emits `markup.underline.text.carve`).
- Dark-mode code highlighting no longer leaves parts of a token in its light
  color: the phiki dark rules now recolor every `span` in a highlighted block,
  not only spans carrying a `.token` class (phiki emits some without it).
- Code-group tab strips (`::: code-group`) now follow the active theme in dark
  mode instead of staying hardcoded light, matching the OS preference and the
  site theme toggle in both directions.
- The phiki offset patcher (`scripts/patch-phiki-offsets.php`) now fails loudly
  (writes to STDERR and exits non-zero) when it cannot read or write the target
  file, instead of reporting success after a silent I/O failure.
- The front-end `diagrams.js` and the local `carve.js` engine bundle are now
  cache-busted by file mtime like the other local assets, so a rebuild is picked
  up without a plugin version bump.
- The conditional front-end stylesheet also loads when a post references a
  synced/reusable block (`core/block`), which may contain Carve the block and
  shortcode sniff cannot see in the stored content.
- Fence-title quote straightening handles CRLF content: the code-fence closing
  regex tolerates a trailing carriage return, so a fenced block in
  Windows-newline `[carve]` content closes instead of running to the end.

### Added

- Optional dark-mode code theme (`torchlight_theme_dark` setting): when set,
  code blocks render both palettes in one markup (phiki dual-theme custom
  properties) and switch by the visitor's `prefers-color-scheme`. A site-level
  toggle wins over the OS preference in both directions via the de-facto
  `<html data-theme="dark|light">` convention.
- The carve overlay now covers every language construct: bold-italic, math,
  mentions, tags, attribute lines, captions, inner fence markers and language
  words, admonition fences, headings, footnote references, images, and
  sub/superscript delimiters - previously these fell back to the base theme
  (often unstyled).

## [0.1.2] - 2026-07-13

### Added

- Diagram export (opt-in via the `diagram_export` setting, off by default):
  hovering a rendered diagram on the front end reveals a **Download** control
  (and **Copy SVG** for the SVG renderers - Mermaid, Graphviz, WaveDrom, ABC).
  SVG diagrams save as `.svg`; canvas renderers (Chart.js, Vega-Lite) save as
  `.png`.
- Bulk migration without WP-CLI: a **Tools → Carve Migrate** screen runs the
  same analysis and conversion as `wp carve migrate`. The post list is the
  dry-run preview (detected source per post, flagged posts explained), eligible
  posts are pre-checked, and an optional Force converts block-editor/shortcode
  posts too. Guarded by nonce and the `edit_others_posts` capability.

### Security

- The paste-ingest endpoint (`POST /carve/v1/ingest`) now rejects input over
  512 KB with a `413`, bounding the conversion work an authenticated editor can
  trigger.
- The public comment-preview REST endpoint (`POST /carve/v1/preview-comment`)
  now refuses when Carve comment rendering is disabled and throttles anonymous
  callers with a per-IP fixed-window rate limit (default 30/minute, filterable
  via `wpcarve_preview_rate_limit` / `wpcarve_preview_rate_window`), so the
  unauthenticated renderer can no longer be abused as a CPU-amplification
  vector. Users who can edit posts are exempt.

### Fixed

- `window.wpCarveDiagrams.rerenderCharts` is no longer dropped: the object was
  reassigned wholesale when `run` was attached, removing the chart theme
  re-render helper set earlier.
- An admonition with a custom title (`::: tip "Pro tip"`) keeps its per-type
  icon: the icon now renders on the title line itself; previously the whole
  icon-plus-label pseudo-element was suppressed together with the auto label.
- `[carve]` shortcode content is now excluded from `wptexturize` (which runs
  before shortcodes on `the_content`), so a fence title like
  `::: tab "Overview"` keeps its straight quotes and parses as a fence instead
  of degrading to a literal paragraph. As a second line of defense, typographic
  quotes on `:::` opener lines are straightened back before parsing (they can
  still arrive pre-curled from widgets or word-processor paste); quotes in
  ordinary prose are left untouched.
- The render cache now invalidates when a render-affecting setting changes (TOC,
  smart quotes, torchlight theme, diagram toggles, ...), not only on a
  plugin/engine upgrade. Previously such a change left every already-saved post
  serving its stale cached HTML until re-saved.

### Changed

- Minimum WordPress raised to **6.3** (from 6.0): the blocks use Block API v3,
  which requires 6.3, so the previous floor was inaccurate.
- The front-end stylesheet loads only on views that actually render Carve (a
  Carve post/block, a `[carve]` shortcode in the queried content, or a comment
  surface) instead of on every page. The new `wpcarve_enqueue_styles` filter
  forces it on or off for surfaces the detection cannot see.

## [0.1.1] - 2026-07-08

### Added

- Collapsible table of contents: the generated TOC renders as a
  `<details>`/`<summary>` disclosure, closed by default and opened on click,
  via carve-php's new opt-in `collapsible` option.

### Changed

- The block's live in-browser preview now renders tabs, details, spoilers and
  code groups as interactive widgets, matching the published front-end output
  (previously they showed as raw `<div>`s).

### Fixed

- Content tabs and code groups now switch correctly: added the missing tab
  styles and allowed the radio group `name` through sanitization, so exactly
  one panel shows at a time.
- Inline code now has a background so it reads as code, and images are
  constrained to their container width (`max-width: 100%`).

## [0.1.0] - 2026-07-02

Initial release.

### Added

- Render Carve markup in posts, pages and comments, powered by
  `markup-carve/carve-php`. Per-post "Render as Carve" opt-in, a `[carve]`
  shortcode, and `carve/markup` + `carve/slides` Gutenberg blocks.
- Visual (WYSIWYG) editor for the Carve block, built on the shared
  `carve-grammars` Tiptap core: Write / Split / Visual / Preview tabs, a unified
  block toolbar, an in-block code-language picker, and keyboard shortcuts. Every
  edit serializes back to canonical Carve; a render-aware guard only warns when
  visual editing would actually change the rendered output.
- Import and export: paste or upload Markdown / Djot / BBCode / HTML and convert
  to Carve, and export any post as a `.crv` file.
- Live in-browser preview using the Carve JS engine (no server round-trip).
- Multi-format paste: convert Markdown, Djot, BBCode or HTML to Carve in place.
- Frontmatter-to-meta mapping (yaml/json/toml) for excerpt, SEO and post meta.
- Content profiles (`full` / `article` / `comment` / `minimal` / `none`) and a
  safe mode that is always on for comments (normative XSS hardening).
- Table of contents, heading permalinks, locale-aware smart quotes, and a set
  of diagram renderers (Mermaid, Chart.js, Vega-Lite, Graphviz, WaveDrom, ABC).
- Media embeds via `markup-carve/carve-php-media-embed`: `:youtube[ID]`,
  `:vimeo[ID]` and `:media[URL]`, opt-in through the `media_embed_enabled`
  setting (renders a safe link under safe mode).
- Bundled server-side syntax highlighting via `torchlight/engine` (offline
  TextMate grammars, no API token), with `[tl! highlight|++|--|focus]`
  annotations and a per-block `{theme=...}` override.
- Render caching at save time and a REST endpoint for headless WordPress.
- WP-CLI migration command.

[Unreleased]: https://github.com/markup-carve/wp-carve/compare/0.2.4...HEAD
[0.2.5]: https://github.com/markup-carve/wp-carve/compare/0.2.4...0.2.5
[0.2.4]: https://github.com/markup-carve/wp-carve/compare/0.2.3...0.2.4
[0.2.3]: https://github.com/markup-carve/wp-carve/compare/0.2.2...0.2.3
[0.2.2]: https://github.com/markup-carve/wp-carve/compare/0.2.1...0.2.2
[0.2.1]: https://github.com/markup-carve/wp-carve/compare/0.2.0...0.2.1
[0.1.13]: https://github.com/markup-carve/wp-carve/compare/0.1.12...0.1.13
[0.1.12]: https://github.com/markup-carve/wp-carve/compare/0.1.11...0.1.12
[0.1.11]: https://github.com/markup-carve/wp-carve/compare/0.1.10...0.1.11
[0.1.10]: https://github.com/markup-carve/wp-carve/compare/0.1.9...0.1.10
[0.1.9]: https://github.com/markup-carve/wp-carve/compare/0.1.8...0.1.9
[0.1.8]: https://github.com/markup-carve/wp-carve/compare/0.1.7...0.1.8
[0.1.7]: https://github.com/markup-carve/wp-carve/compare/0.1.6...0.1.7
[0.1.6]: https://github.com/markup-carve/wp-carve/compare/0.1.5...0.1.6
[0.1.5]: https://github.com/markup-carve/wp-carve/compare/0.1.4...0.1.5
[0.1.4]: https://github.com/markup-carve/wp-carve/compare/0.1.3...0.1.4
[0.1.3]: https://github.com/markup-carve/wp-carve/compare/0.1.2...0.1.3
[0.1.2]: https://github.com/markup-carve/wp-carve/compare/0.1.1...0.1.2
[0.1.1]: https://github.com/markup-carve/wp-carve/compare/0.1.0...0.1.1
[0.1.0]: https://github.com/markup-carve/wp-carve/releases/tag/0.1.0
