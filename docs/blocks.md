# Carve blocks

The plugin registers two blocks under the **Text** category.

## Carve (`carve/markup`)

Writes raw Carve and renders it server-side. The editor has four modes, switched
with the tab bar at the top of the block:

- **Write** - the Carve source with syntax highlighting.
- **Split** - source and a live preview side by side.
- **Visual** - a Tiptap WYSIWYG editor (only shown when `visual_editor_mode` is
  enabled; see [Visual editor](visual-editor.md)).
- **Preview** - the rendered result only.

The preview uses the in-browser Carve engine when the JS bundle is built
(instant, no request), otherwise the REST render endpoint. Either way it renders
the same constructs the published post does: the extensions enabled under
**Settings → Carve Markup → Content → Extensions** (tabs, details, spoilers, code
groups, list tables, the SVG image fence, semantic spans), soft breaks, smart
quotes with their locale and tab normalization. Extensions that need the
server (table of contents, heading permalinks, heading shift, heading numbers,
Torchlight) appear in the published post rather than in the instant preview.

While you type a new list item, the Split preview keeps its last render as long
as the line under the cursor holds only a list marker (`-`, `*`, `1.`, `a)`,
`iv.`, a bare `.`, optionally with a task box such as `[ ]`). A marker with
nothing after it is paragraph text in Carve, so rendering it would fold it into
the item above for one keystroke. The preview catches up as soon as the line
gets content, the cursor leaves the line, or the source loses focus. Markers
inside a code fence or a `%%%` comment do not hold the preview, and `+` never
does. Only the preview waits: the saved source and the published output are
unchanged.

### Toolbar

When the block is selected in Write/Split mode, the block toolbar offers:

- Heading (H1-H6), Strong (`*`), Emphasis (`/`), Underline (`{_ _}`), inline code
  (`` ` ``), link, image (opens the media library - see [Images](images.md))
- Lists (bullet / ordered / task), blockquote, table (rows x columns), code
  block, admonition (note / tip / info / warning / danger / success / example /
  quote), media embed (YouTube / Vimeo / auto URL), divider
- Footnote (`^[…]`), math (inline `` $`…` `` / display `` $$`…` ``), citation
  (`:cite[key]`), definition list (`:: term` / `:  definition`)
- **Import & convert** - paste Markdown, Djot, HTML or BBCode and convert it to
  Carve, inserted at the cursor. BBCode converts in the browser with carve-js;
  the other formats go through the server

Keyboard shortcuts in the source editor: `Ctrl/Cmd+B` strong, `Ctrl/Cmd+I`
emphasis, `Ctrl/Cmd+U` underline, `Ctrl/Cmd+K` link.

Enter at the end of a list item starts the next one with the same indent and
spacing: `- ` and `* ` repeat, `1.`, `a)` and `ii.` count on, a bare-dot `. `
item repeats, and a task item continues as an open `[ ]` box. Enter on an item
that holds only its marker removes the marker and ends the list. `+` is the
continuation marker, not a bullet, so a `+ ` line is not continued. Shift+Enter
always inserts a plain newline. The Carve Document editor does the same.

Tab on a list item nests it under the item above: the marker moves to that
item's content column, which is three columns under `1. `, four under `10. `
and two under `- `, so the new sublist really nests instead of folding into
the parent's text. Shift+Tab moves the item back to its parent's marker column.
The item's continuation lines and child items move with it. A numbered item
that becomes the first child restarts at `1.`, `a.` or `i.` in its own style,
one that joins an existing child list takes the next number there, and one
that moves out takes the number after its parent. Bullets and task boxes are
kept. This works on a bare marker right after Enter, so Enter, Tab, type gives
a nested item. With several lines selected, each selected item moves once. The
first item of a list has nothing to nest under and a top-level item has
nowhere to go, so there Tab and Shift+Tab shift the line by two spaces, as
they do on any line that is not a list item.

The inline marks toggle. Clicking Strong on an already strong selection, or
pressing its shortcut again, removes the delimiters instead of adding a second
pair, and the selection stays on the text. This covers strong, emphasis,
underline, inline code, strike, highlight, superscript and subscript, in the
toolbar and through the keymap, and matches what the visual editor already did.
A doubled delimiter is literal text in Carve (`**text**` renders as five
characters, not as a mark), so the toggle leaves a longer run alone rather than
stripping a pair from it. With no selection, the caret inside a mark removes it
and the caret anywhere else inserts a wrapped placeholder. Next to a letter or
digit a bare `*` or `/` is text, so inside a word the buttons insert the braced
form, as in `un{*believ*}able`. A selection that cuts across an existing mark of
the same kind, or covers several paragraphs, stays as it is, because no wrap
around it would render. The editor then shows a short message that says so.

> [!NOTE]
> Carve inline syntax differs from Markdown/Djot: `*strong*`, `/emphasis/`
> (italic), `{_underline_}`, `{~strike~}` and `{=highlight=}`.

The block inspector adds a word count, an Import shortcut, a Clear action and a
short syntax cheat sheet. It also includes the AST-aware [Carve Workbench](workbench.md):
document health, heading navigation, a command palette, semantic changes since
the last save, and a CSL-JSON citation library. Pasting another format into the source editor also
offers a one-click "Convert to Carve".

## Carve Slides (`carve/slides`)

A Carve deck rendered as a progressively-enhanced slide presentation; slides are
separated by a standalone `---` line. Theme (signal / paper / night) and layout
(standard / wide / compact) are set in the block inspector.
The slide source field highlights Carve syntax as you edit.

The focused Admonition, Code Group, and Table with Spans blocks also highlight
their Carve source while showing a rendered preview below it. Their source
fields use the same Enter, Tab, and Shift+Tab list behavior as the main block.

## Ids and links

A page can hold several Carve parts: blocks, slides, shortcodes, or whole posts
in a list. Each is rendered on its own, so ids that Carve generates for
footnotes, tabs, code groups, admonition titles and citations start with the
post id and a short hash of the source, for example `p42-a3f9c1d2-fn1`. They
change when the source changes, so do not link to a single footnote from
outside.

Heading ids and ids you write yourself (`{#setup}`) have no prefix, and links to
them keep working. Give headings with the same text in two blocks different ids
if you link to them. In comments every id gets a prefix, such as
`comment-7-Setup`, because a comment must not take over an id of the page. A
`#` link in a comment therefore only reaches targets in the same comment.

## Before you deactivate

Each Carve block stores its source in the `carve` attribute and rendered HTML
inside the block. WordPress displays that HTML when the plugin is inactive.
Existing posts without saved HTML can be updated with `wp carve backfill`.

To keep editing without Carve, use **Tools → Before you deactivate** or
`wp carve detach` while the plugin is active. The tool replaces each Carve block
with a core HTML block and keeps a private copy of each source. Download the
`.crv` files from the tool page before removing the plugin. Carve Documents
are the portable, source-first mode: their source stays in `post_content`.
Comments retain their source in `comment_content`.
