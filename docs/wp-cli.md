# WP-CLI

The plugin registers `wp carve migrate` (`WpCarve\CLI\MigrateCommand`, backed by
`WpCarve\Migration\Migrator`) and `wp carve lint` (`WpCarve\CLI\LintCommand`).

## `wp carve upgrade`

Upgrade stored Carve 0.1 source to Carve 0.2. Install Node.js and the CLI with
`npm i -g @markup-carve/carve`, or pass `--carve=<path>` to use another
executable. Run `wp carve upgrade` first to preview changes. Add `--write` to
save sources that the CLI marks `pass` or `explained`.

The command scans Carve blocks and whole-post Carve content in every post type
that stores content, synced patterns and templates included. Use `--post=<id>`
or `--post_type=<type>` to narrow the scan. Add `--comments` for approved
comments, or `--all-comments` to include unapproved comments; with `--post` or
`--post_type` only comments on those posts are included. `--verbose` prints
individual rewrite records. Sources are sent to the CLI in batches of 100.

The CLI reads every source as Carve 0.1, so the command skips content that is
0.2 already:

- Sources it wrote before. It stores a hash of each written source in
  `_wpcarve_02_upgraded`, so a later run still picks up blocks that needed
  review the first time.
- Posts modified and comments written since the site moved to 0.2. The plugin
  stores that time in the `wpcarve_syntax_02_since` option the first time it
  runs, and never later than the 0.2.0 release (2026-12-04 18:12:11 UTC),
  because 0.2.0 did not record it. Pass `--since="Y-m-d H:i:s"` (UTC) when you
  know when the site really updated.

Skipped sources are listed with the reason. To upgrade a post edited since then
that still holds 0.1 source, name it with `--post=<id>`. That upgrades every
Carve source in the post, so check first that none of it was written in 0.2. Its
comments keep the date check. A post that changes while the command runs is
left alone and reported as failed.

Before the first post write, the command saves its original content in
`_wpcarve_pre02_content`. If that copy cannot be saved, the post is left alone
and reported as failed. Each write goes through `wp_update_post`, so it adds a
revision and updates the post's modified date. The save skips kses, since
only Carve source changes, and keeps the post's include trust as it was.
For comments, it saves the original source in `_wpcarve_raw_pre02`. A `mismatch`
needs manual review and is never written.

## Deactivation commands

`wp carve backfill` refreshes the saved HTML in existing Carve blocks. Use
`--post=<id>` to update one post. The plugin must be active.

`wp carve detach` converts Carve blocks to core HTML blocks and keeps a private
copy of each source. It prints a `wp carve source` command for each copy. Run
that command with output redirected to a `.crv` file, for example
`wp carve source --post=123 --index=0 > source.crv`. Use `--post=<id>` to
convert one post. Download the copies before deactivating the plugin.

## `wp carve migrate`

Convert existing post content into Carve and flag those posts to render as
Carve. Each post is **analyzed first** for safety before any change.

```bash
# Dry-run every post (analysis only, no writes):
wp carve migrate --dry-run

# Migrate all posts of a type:
wp carve migrate --post_type=post

# Migrate a single post:
wp carve migrate --post=123

# Convert even posts the analysis would skip:
wp carve migrate --post=123 --force
```

### Options

| Option | Default | Meaning |
| --- | --- | --- |
| `--post=<id>` | — | Migrate just this post (otherwise all of `--post_type`). |
| `--post_type=<type>` | `post` | Post type to scan when `--post` is not given. |
| `--dry-run` | off | Report what would happen; write nothing. |
| `--force` | off | Convert posts the analysis flags as unsafe to auto-migrate. |

### Analysis

For each post `analyze()` reports a `source` and whether it can be
auto-migrated:

| `source` | Auto-migrate? | Reason |
| --- | --- | --- |
| `none` | no | Missing or empty content. |
| `carve` | no | Already a Carve Document. `--force` does not convert it either. |
| `blocks` | no | Uses the block editor; convert manually (or `--force`). |
| `shortcodes` | no | Contains non-Carve shortcodes; convert manually (or `--force`). |
| `markdown` | yes | Markdown-looking source; converted with the Carve 0.2 Markdown (GFM) importer. |
| `html` | yes | HTML source; converted with the Carve 0.2 HTML importer (`Carve::importDocument()`). |

The HTML importer reads only `data-carve-*` carrier attributes; the older
`data-djot-*` prefix is treated as an ordinary `data-*` attribute.

The plugin's own `[carve]` shortcode does **not** count as a blocking
shortcode. Its tags stay in the post and the Carve source between them is not
converted; a source of several lines gets blank lines around it. A shortcode in
a place without room for that, such as a table cell, is flagged for review.

The blank lines of a classic post are its paragraphs, and single line breaks
become hard breaks, as WordPress shows them. Migrated posts get `_wpcarve_enabled = 1` so the `the_content`
filter renders them as Carve.

### Bulk migrate without WP-CLI (Tools → Carve Migrate)

For sites without shell access, **Tools → Carve Migrate** runs the same
migration through the admin. It lists posts per type with the analysis above -
the listing is the dry-run preview: each row shows the detected `source` and,
for flagged posts, why it is skipped. Tick the posts to convert (eligible ones
are pre-checked) and choose **Migrate selected posts**. A **Force** checkbox
converts flagged posts too (same as `--force`; back up first).

The screen requires the `edit_others_posts` capability, and each post is
re-checked with `edit_post` before it is touched. Posts already rendering as
Carve are omitted from the list.

## `wp carve lint`

Read-only health check for Carve content. Renders every Carve-enabled post (the
"Render as Carve" toggle or a `carve/markup` block) and reports render errors,
every finding of the bundled carve-php linter, and the features the **Visual
editor simplifies** relative to the front end.

```bash
# Lint every Carve post:
wp carve lint

# Lint one post, or one post type:
wp carve lint --post=123
wp carve lint --post_type=page

# Turn a style check on and a default check off for this run:
wp carve lint --rules=heading-marker-mixed:on,bare-html-tag:off
```

`--rules` takes a comma-separated list of `rule-id:on` or `rule-id:off` (a bare
id means `on`) and replaces the [`lint_rules` setting](settings.md#lint-rules)
for the run. An unknown rule or state stops the command.

Each line is `OK` / `WARN` / `ERROR` with the post ID, title, and any caveats.
Linter findings follow on their own lines as `line:column rule message`,
prefixed with `source N` when a post holds more than one Carve source:

```
OK     #6  Carve TOC demo  [visual editor simplifies: table of contents]
WARN   #9  Release notes  [visual editor simplifies: -]
       3:9 markdown-strong-double-star `**bold**` renders as literal asterisks, not bold. Carve writes strong as *bold*.
```

### What it reports

| Column | Meaning |
| --- | --- |
| `ERROR` | The source threw during render, or rendered empty (broken Carve). |
| `WARN` | carve-php's document linter reported at least one finding. It runs the engine's default rules plus the states from the `lint_rules` setting or `--rules`, with the extensions the front end renders with, and line numbers refer to the stored source. With media embeds on, it also reports `media-embed-unresolved` and `media-embed-provider-not-allowed` for a `:youtube[...]` or `:media[...]` directive that renders no embed. |
| visual editor simplifies | Generated markup present on the front end but intentionally omitted from the visual-editor seed - a table of contents, heading permalinks, diagrams, or abbreviations. These are render-time output, not part of the source, so the Visual editor shows the plain source instead (it never freezes into the post). Not a problem - just so you know what differs. |

A finding can be silenced in the source with a Carve lint comment:
`%% carve-lint-disable-next-line <rule>` for the next line,
`%% carve-lint-disable-line <rule>` for its own line, or a `%% carve-lint-disable <rule>` … `%% carve-lint-enable <rule>` range.
Rule names are the canonical ids; the retired alias `a11y/heading-jump` no
longer matches `heading-level-skip`.

It writes nothing; use it before or after a migration to spot content that fails
to render.
