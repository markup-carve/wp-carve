# Upgrading a site from Carve 0.1 to 0.2

Plugin version 0.2 renders Carve 0.2. Content written for 0.1 is not converted
when you update the plugin: from the first request after the update, stored 0.1
source renders with the 0.2 engine, and some of it renders differently (tables,
comments, some inline markup). `wp carve upgrade` converts the stored source.
Run it right after the update, so the window in which 0.1 source renders as
0.2 stays short.

## Before the update

- **Node.js and the carve CLI.** The upgrade command calls the carve-js
  `carve upgrade` tool. Install it globally with `npm i -g @markup-carve/carve`,
  or into a folder of its own (`npm i --prefix /opt/carve-cli
  @markup-carve/carve`) and pass `--carve=/opt/carve-cli/node_modules/.bin/carve`.
  The command runs as the WP-CLI user, so that user needs to be able to run it.
- **WP-CLI.** The upgrade runs as a `wp` command only.
- **A database backup.** For example `wp db export - | gzip > pre-0.2.sql.gz`.
- **Optional dry run on a copy.** Run the steps below on a staging copy first
  to see which posts need manual work.

## Update and convert

1. Update the plugin, from **Plugins** or with `wp plugin update carve-markup`.
   Note the time (UTC).
2. Preview the conversion:

   ```bash
   wp carve upgrade --comments --since="2026-12-05 17:02:39"
   ```

   Use the time from step 1 for `--since`. The command skips content saved
   after that moment because it is written in 0.2 already. Without
   `--since`, the cutoff is the time the plugin first ran on 0.2, capped at
   the 0.2.0 release date; on a site that skipped 0.2.0 that cap is too
   early and recently edited posts would be skipped.
3. Write the result:

   ```bash
   wp carve upgrade --comments --write --since="2026-12-05 17:02:39"
   ```

   Only sources whose check is `pass` or `explained` are written. The summary
   line counts written, failed, skipped and needing review.

To keep the window between steps 1 and 3 as short as possible, chain them:
`wp plugin update carve-markup && wp carve upgrade --comments --write --since="$(date -u '+%F %T')"`.
Skip the separate preview only if you already did a dry run on a copy.

## Sources that need review

A `mismatch` means the converted source would not render the same HTML in 0.2
as the original did in 0.1, so the command leaves it untouched. Run the
preview with `--verbose` to see the records for each one. Common causes:

- A construct with no upgrade rule yet. Edit the 0.1 source by hand so it
  means the same in both versions, then run
  `wp carve upgrade --post=<id> --write` for that post.
- Content that was broken in 0.1 already, such as an unclosed fence. Repair it
  first.

Re-running the command is safe: it skips sources it wrote before and picks up
the rest.

## After the upgrade

- Check a few posts on the front end, and open one in the block editor.
- Comments that render Carve are converted only with `--comments` (approved)
  or `--all-comments`.
- Posts that are about Carve itself may show 0.1 syntax inside code examples.
  The upgrade never changes code blocks, so review those posts by hand.

## Rolling back

- Each written post keeps its original content in the
  `_wpcarve_pre02_content` meta key and has a normal revision from the
  upgrade. Comments keep their original source in `_wpcarve_raw_pre02`.
- To go back completely, reinstall the previous plugin version and restore the
  database backup.

See [WP-CLI](wp-cli.md#wp-carve-upgrade) for every option of the command and
the exact skip rules, and the Carve spec's
[UPGRADING.md](https://github.com/markup-carve/carve/blob/main/spec/0.2/UPGRADING.md)
for the syntax changes themselves.
