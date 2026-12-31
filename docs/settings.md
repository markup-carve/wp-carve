# Settings

All options live in a single `wpcarve_settings` option (see
`WpCarve\Settings`). Defaults are typed; the stored array is merged over them, so
reads always get a fully-populated value. Configure under **Settings → Carve
Markup**.

## Rendering surfaces

| Key | Default | What it does |
| --- | --- | --- |
| `enable_posts` | `true` | Allow the per-post "Render as Carve" toggle on posts. |
| `enable_pages` | `true` | Allow the toggle on pages. |
| `enable_comments` | `false` | Render comments as Carve (using the comment profile) and show the comment toolbar. |
| `enable_shortcode` | `true` | Register the `[carve]…[/carve]` shortcode. |
| `enable_excerpts` | `true` | Render `get_the_excerpt()` from Carve source for Carve posts. |
| `split_page_breaks` | `false` | Split whole-post Carve posts into web pages at top-level `{.page-break}` thematic breaks. |

## Page breaks in whole-post Carve mode

`{.page-break}` on the line above `***` inserts a print or PDF page break. With **Split pages at `{.page-break}`** enabled, a top-level break also starts a new WordPress page and is omitted from the web render. The setting is off by default, so the break renders as `<hr class="page-break">` on one web page. Breaks inside code fences, quotes, lists, divs, and comments do not paginate.

`<!--nextpage-->` starts a new WordPress page regardless of this setting. It does not work as a Carve page break outside WordPress; the linter gives a hint on its line. Both markers can occur in one post. WordPress page links work with either marker. A leading marker does not make an empty first page; a trailing marker leaves an empty last page.

Each web page is rendered as its own Carve document, as with `<!--nextpage-->` today. Link definitions, footnotes, and document abbreviations need to be on the page that uses them. Site-wide abbreviations configured below apply to every page. Feeds and excerpts still render the whole post: feeds retain print breaks, and both omit `<!--nextpage-->`.

## Engine

| Key | Default | What it does |
| --- | --- | --- |
| `post_profile` | `article` | Content profile for posts: `full` / `article` / `comment` / `minimal` / `none`. Only `full` permits raw HTML (still sanitized via `wp_kses`); the others escape it. |
| `comment_profile` | `comment` | Content profile for comments. |
| `untrusted_max_bytes` | `65536` | Maximum source bytes for comments and shortcodes. Larger input appears as escaped text. |
| `untrusted_max_nesting` | `4` | Maximum block container nesting (quotes, lists, divs, admonitions, description lists) for comments and shortcodes. Deeper input appears as escaped text. |
| `post_soft_break` | `newline` | How a single newline in a paragraph renders in posts: `newline` / `space` / `br` (the engine's `softBreak` option). |
| `comment_soft_break` | `newline` | Same for comments (set to `br` so commenters' line breaks show). |
| `abbreviations` | `''` | Site-wide abbreviations, one `KEY: expansion` per line; matching words get an `<abbr>` tooltip everywhere. |

See [Profiles & rendering](profiles.md) for what each profile means.

## Extensions

| Key | Default | What it does |
| --- | --- | --- |
| `heading_shift` | `0` | Shift all heading levels down by N, 0 to 5 (e.g. `1` turns `#` into `<h2>`). Posts and pages only; comments and the editor keep authored levels. A level above 6 renders as `<div role="heading" aria-level="N">`. |
| `toc_enabled` | `false` | Insert a table of contents. |
| `toc_position` | `top` | `top` / `bottom` / `none` (manual marker). |
| `toc_min_level` | `2` | Lowest heading level included. |
| `toc_max_level` | `4` | Highest heading level included. |
| `toc_list_type` | `ul` | `ul` (bulleted) or `ol` (numbered) TOC. |
| `permalinks_enabled` | `false` | Add click-to-copy heading anchors. |
| `heading_numbers` | `false` | Prefix each heading with its section number (1, 1.1, 1.2). Front end only - it is generated markup, so it never reaches the visual editor. |
| `external_links` | `false` | Add `rel="noopener noreferrer"` to links pointing off this site. The site's own host comes from `home_url()`; add others with the `wpcarve_internal_hosts` filter. |
| `external_links_new_tab` | `false` | Also add `target="_blank"`. Separate from the above because marking a link external and forcing a new tab are different decisions. |
| `external_links_nofollow` | `false` | Also add `nofollow` to the `rel`. |
| `mentions_enabled` | `false` | Turn `@name` into an author-archive link and `#tag` into a tag-archive link. Off, both stay literal source text. Templates come from `home_url()`; override with `wpcarve_mention_url` / `wpcarve_tag_url` if your author base or permalinks differ. |
| `wikilinks_enabled` | `false` | Turn `:wiki[Page Title]` into a link to the matching post or page. Unresolved links become `href="#"` and keep their `wikilink` class, so a theme can style `a.wikilink[href="#"]` as a broken link. Override resolution with `wpcarve_wikilink_url`. |
| `smart_typography` | `true` | Curly quotes, dashes and ellipses in posts, comments and the preview (the 0.2 `smartTypography` option). Turn it off to keep the characters as typed. |
| `smart_quotes` | `false` | Locale-specific quote marks in posts, on top of smart typography. |
| `smart_quotes_locale` | `en` | Locale for quote glyphs (e.g. `en`, `de`, `fr`, `de-CH`), through the `carve.smartQuotes` extension. |
| `mermaid_enabled` | `false` | Render ` ```mermaid ` fenced blocks as diagrams. |
| `chart_enabled` | `false` | Render ` ```chart ` blocks and tables with `{chart=bar}` with Chart.js. |
| `vega_enabled` | `false` | Render ` ```vega-lite ` blocks with Vega-Lite. |
| `graphviz_enabled` | `false` | Render ` ```graphviz ` (DOT) blocks. |
| `wavedrom_enabled` | `false` | Render ` ```wavedrom ` timing diagrams. |
| `abc_enabled` | `false` | Render ` ```abc ` music notation. |
| `plantuml_enabled` | `false` | Render ` ```plantuml ` / ` ```puml ` blocks via the Kroki service (external request). |
| `diagram_export` | `false` | Show hover **Copy SVG** / **Download** controls on rendered diagrams (front end). |
| `media_embed_enabled` | `false` | Render `:youtube[ID]` / `:vimeo[ID]` / `:media[URL]`, inline or as a leaf extension line such as `::youtube[ID]`, as responsive embeds (falls back to a sanitized `<a>` link). Feeds get the link. When off, the oEmbed fallback runs. |
| `torchlight_enabled` | `false` | Server-side syntax highlighting (bundled `torchlight/engine`; just toggle on), through the engine's `codeBlockRenderer` option. |
| `torchlight_theme` | `github-light` | Default Torchlight theme name (override per block with a `{theme=...}` attribute line). |
| `torchlight_theme_dark` | `''` | Second theme for visitors who prefer a dark color scheme. Empty uses one theme. |
| `torchlight_line_numbers` | `false` | Show Torchlight line numbers for every highlighted code block. |
| `normalize_tabs` | `false` | Replace each tab in code blocks and code spans with spaces (the engine's tab-normalize transform). The visual-editor seed keeps the tabs. |
| `tab_width` | `2` | Spaces per tab when normalizing, `0` to `16`. |

Each diagram renderer is off by default; its JavaScript loads only on pages that both enable and use it. Custom renderers (registered via `wpcarve_diagram_renderers`) add their own `{name}_enabled` key automatically. See [hooks.md](hooks.md).

**PlantUML** has no browser library, so it renders differently from the others: the `plantuml`/`puml` source is POSTed to the [Kroki](https://kroki.io) service, which returns an SVG that is embedded inline. This is the one renderer that makes an **external request** at view time.

> ⚠️ **Privacy / GDPR:** the default `https://kroki.io` is a **third-party service outside your domain**, so enabling PlantUML sends the diagram source there on render. For confidential content, or under a strict privacy/GDPR posture, point the `wpcarve_kroki_server` filter (see [hooks.md](hooks.md)) at a **self-hosted or localhost Kroki** so no data leaves your site, and disclose the external call in your privacy policy where required.

With `diagram_export` enabled (off by default), hovering a rendered diagram on the front end reveals a **Download** control (and, for the SVG renderers - Mermaid, Graphviz, WaveDrom, ABC, PlantUML - a **Copy SVG**). SVG diagrams export as `.svg`; canvas renderers (Chart.js, Vega-Lite) export as `.png`. The block-editor preview stays chrome-free.

## Innovations

| Key | Default | What it does |
| --- | --- | --- |
| `live_preview` | `true` | In-browser instant block preview (needs the bundled `assets/js/vendor/carve.js`). |
| `visual_editor_mode` | `disabled` | Tiptap "Visual" tab in the Carve block: `disabled` / `enabled` / `enabled_default` (open in Visual). See [Visual editor](visual-editor.md). |
| `paste_ingest` | `true` | Offer to convert pasted Markdown, Djot, HTML or BBCode to Carve. The server converts Markdown, Djot and HTML; BBCode converts in the browser with carve-js. |
| `frontmatter_meta` | `true` | Map `---` frontmatter to excerpt / SEO / meta. |
| `render_cache` | `true` | Cache rendered HTML in post meta on save. |
| `include_root` | `''` | Absolute directory that `{{ file.crv }}` include directives read from. Empty disables includes. |
| `lint_rules` | `''` | Lint rule states, one `rule-id: on` or `rule-id: off` per line. See [Lint rules](#lint-rules). |

## Lint rules

`wp carve lint` and the block's health panel run the engine linter with its
default rule states. Since Carve 0.2.3 the style checks are off by default:
`block-opener-overindented`, `fence-closer-indented`,
`figure-group-single-panel`, `heading-marker-mixed`,
`list-item-block-overindented`, `plus-attach`, `slash-emphasis-across-lines`
and `table-column-arity`. **Settings > Carve Markup > Advanced > Linting**
turns them on, or turns a default check off, for the whole site:

```text
# Style checks this site wants
heading-marker-mixed: on
table-column-arity: on
# Raw HTML is allowed here
bare-html-tag: off
```

A bare `rule-id` means `on`, `#` starts a comment, and a later line for the
same rule wins. Saving reports lines with an unknown rule or a state other than
`on`/`off`, and the linter ignores them. The `platform-` rules are not
available here: they also need the engine's `platforms` option. The setting changes findings only,
never the rendered HTML, so it does not invalidate the render cache. The
`wpcarve_lint_rules` filter adjusts the states in code, and `wp carve lint
--rules` replaces them for one run.

## Include directives

With `include_root` set, a post expands `{{ chapter.crv }}` only if the user
who last saved it holds `unfiltered_html`. Every save re-checks that, so a post
stops expanding once someone without the capability saves it. The flag lives in
the `_wpcarve_include_trusted` post meta and is written by the save alone; REST,
`meta_input` and custom-field writes to it are refused.

`{{ sample.php @code:php }}` inserts a source file as one code block, and
`{{ sample.php @region:demo @code:php }}` inserts only the lines between its
`#region demo` and `#endregion demo` markers.

A `{table}` line above a CSV or TSV include renders the data as a table.
`@rows:N-M` selects parsed records, the header being record 1, and
`@cols:"Name,Other"` keeps the named columns in that order:

```text
{table}
{{ plans.csv @code:csv @rows:1-5 @cols:"Plan,Seats" }}
```

One render reads at most 1,000 includes, refused ones counted too. The includes
past that stay literal and `include-budget` reports them, so split a post that
needs more.

The root is used exactly as stored. A relative or missing root expands nothing
and reports `include-root-refused`. Targets outside the root, through `..` or a
symlink, are refused by carve-php.

Expansion applies to Carve posts, Carve blocks the post itself saved, and the
editor preview. The preview of a saved post follows that post's stored flag, so
an administrator previewing a post last saved by an author sees the directives
literal until the administrator saves it. A user without `unfiltered_html`
previewing a trusted post sees expansion only for source the post already
saved. A new post or auto-draft previews with the capability of the user
editing it.
Comments, shortcodes, slides and excerpts leave directives literal. Refused
directives stay literal and are reported by rule and message, never with a
server path: in the `include_warnings` field of `POST /carve/v1/render`, and in
`_wpcarve_include_warnings` after a save. The render cache is invalidated when
any include target changes, appears or disappears.

## Attribution and original source

| Key | Default | What it does |
| --- | --- | --- |
| `attribution_enabled` | `false` | Append “Written with Carve” and link to the Carve project on public, singular Carve posts. |
| `attribution_plugin_link` | `true` | Include a link to the official Carve Markup WordPress plugin when attribution is shown. |
| `source_access` | `none` | Publish the stored `.crv` source as `none`, inline `view`, `download`, or `both`. |

The two settings are independent: crediting Carve never publishes source by
itself. Each post can inherit or override both choices in its **Carve** editor
panel. Drafts, password-protected posts, feeds, excerpts, archives, and
non-Carve posts expose neither footer nor source. The download endpoint checks
the post and its effective source setting again on every request.

Source access is deliberately explicit because original markup can contain
comments, frontmatter, reference definitions, or other material omitted from
the rendered page. Whole-post mode returns `post_content` byte-for-byte; a post
made from Carve blocks returns the blocks' Carve attributes without Gutenberg's
serialization comments.
