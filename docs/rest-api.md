# REST API

The plugin provides two routes for editors and headless WordPress clients. Both require the `edit_posts` capability.

| Route | Request body | Response fields |
| --- | --- | --- |
| `POST /wp-json/carve/v1/render` | `carve`, `context` | `html`, `include_warnings` |
| `POST /wp-json/carve/v1/ingest` | `source`, `from` | `carve`, `from`, `report` |

The render route also accepts `profile`, `post_id`, `bibliography`, `citation_mode`, and `block_id`. A client that shows several renders on one page sends a different `block_id` (letters, digits and hyphens) for each, so that their tabs and footnotes do not share ids. The `context` value can be `post`, `comment`, or `editor`. The response includes warnings for unresolved include directives. The rendered HTML is sanitized with `wp_kses`. A source over the request limit or over the length limit of its [profile](profiles.md#budgets) returns HTTP 413 with a `message`.

For ingest, `from` is `markdown`, `djot`, `html`, or `auto`. The server cannot import BBCode. A BBCode request returns HTTP 422 with `browser: true`; the block editor converts BBCode with carve-js in the browser.
