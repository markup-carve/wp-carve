# wp-carve documentation

Reference docs for the Carve Markup WordPress plugin. Start with the project
[README](../README.md) for installation and basic usage.

[Watch the WordPress demo](https://www.youtube.com/watch?v=FT_IMW8ABng).

- [Plugin overview](overview.md): writing surfaces, editing, import, and migration.
- [Settings](settings.md) — every option on **Settings → Carve Markup** and the matching settings key.
- [Blocks](blocks.md) — the Carve and Carve Slides Gutenberg blocks (modes, toolbar, import).
- [Before you deactivate](blocks.md#before-you-deactivate): HTML conversion and `.crv` source downloads.
- [Carve Documents](carve-documents.md) — source-first whole-post editing, creation, import, preview, and export.
- [Images](images.md) — inserting from the media library, and the attachment class that makes images responsive.
- [Profiles & rendering](profiles.md) — content profiles, sanitization, extensions.
- [Hooks](hooks.md) — filters and actions, and how to register your own carve-php extension.
- [REST API](rest-api.md): authenticated rendering and import routes.
- [Engine extensions](extensions.md) — which carve-php extensions are on by default, why each of the others is not, and how to turn one on.
- [WP-CLI](wp-cli.md) — the `wp carve migrate` command (analysis + safe conversion).
- [Visual editor](visual-editor.md) — the optional Tiptap WYSIWYG editor and its lossless AST bridge.
- [Carve Workbench](workbench.md) — diagnostics, navigation, semantic changes, commands, and citations.
- [Git-backed publishing exploration](git-publishing-exploration.md) — a safe architecture for a future repository adapter.
- [Carve syntax](syntax.md) — a quick reference for the markup itself.
- [Releasing](releasing.md) — how releases deploy to WordPress.org, and the submission checklist.
