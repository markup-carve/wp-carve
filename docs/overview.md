# Plugin overview

Carve Markup renders Carve in posts and pages through a per-post toggle, in comments, and through the `[carve]` shortcode. The general Carve block handles complete documents. Focused blocks cover admonitions, code groups, and tables with spans. [Carve Documents](carve-documents.md) keep portable source in `post_content`.

The block editor has source, preview, and optional Tiptap visual modes. A built browser bundle provides an instant preview; otherwise the editor uses the REST render route. The visual editor keeps untouched source intact and checks for content changes before a lossy edit. See [Blocks](blocks.md) and [Visual editor](visual-editor.md).

[Settings](settings.md) control content profiles, raw HTML, tables of contents, heading links and numbers, external links, wiki links, typography, soft breaks, tab normalization, Torchlight highlighting, and diagram fences. Raw HTML is limited by the profile and all rendered output passes through `wp_kses`. Tabs, details, spoilers, code groups, list tables, SVG image fences, and semantic spans have separate extension toggles. Media directives support YouTube, Vimeo, and other URLs, with a WordPress oEmbed fallback when the media extension is off. See [Profiles](profiles.md) and [Extensions](extensions.md).

Paste or import Markdown, Djot, and HTML as Carve. The browser also converts BBCode paste. **Tools → Carve Import** creates a draft from a file, and **Export Carve** downloads `.crv` source. YAML, JSON, or TOML frontmatter can fill an empty excerpt, SEO description, and canonical URL, and is stored in `_wpcarve_frontmatter`. Rendered HTML is cached on save. See [REST API](rest-api.md).

**Tools → Carve Migrate** or `wp carve migrate` converts existing posts, with a preview or `--dry-run` before changes. `wp carve lint` reports render issues and visual editor round-trip caveats. See [WP-CLI](wp-cli.md). [Before you deactivate](blocks.md#before-you-deactivate) explains the saved HTML fallback, source downloads, `wp carve detach`, and `wp carve backfill`.

Interactive controls for individual tabs and code groups and fully lossless HTML-to-Carve editing remain future work.
