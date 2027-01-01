# Report: scripts and styles per page kind, front matter

Base: `origin/main` at 8ae05fc. Branch: `cloud/b20-wp`, one commit per point and this report.

## What changed

### 1 and 3. One rule loads the scripts and styles for the markup a page shows

Reproduced on the base in a real WordPress 6.8 and in unit tests. Only diagrams in post content looked at the rendered markup. Everything else looked at the source of the single post.

| Asset | Condition on the base | Where the markup was shown without it |
| --- | --- | --- |
| `wpcarve-katex`, `wpcarve-katex-auto`, KaTeX style | single post whose source holds `` $` `` | archive, search, query loop on a page, widget area, block template, shortcode outside the post, include |
| `wpcarve-code` | single Carve post whose source holds a fence | the same places, and Carve comments below a post that is not Carve |
| `wpcarve-permalink` | single Carve post, setting on | the same places |
| `wpcarve-slides` | single post with a slides block | archive, search, query loop, widget area, block template |
| diagram libraries, `wpcarve-diagrams` | single post by its source, or rendered post content | widget area, block template, shortcode outside the post |
| `wpcarve` style | queried posts that hold Carve, comments | query loop on a page, shortcode in a widget, detached post |
| comment toolbar, source highlight | single post with open comments | no gap: the form is only there |
| editor scripts | editor screens | no gap |

`Plugin::loadAssets()` replaces `loadDiagramScripts()`. It runs on the finished post content, on each Carve block, on each shortcode and on each comment, and looks only inside `.wpcarve` elements. The source checks for math, code, heading links and slides are gone, so a single post follows the same rule. Attribute order does not matter. Feeds, excerpts and the admin load nothing. The `wpcarve_enqueue_styles` filter still turns the style off.

As a result a single post also stops loading what it does not show: KaTeX for a `` $` `` inside a code sample, the code script for the password form, the heading link script without a heading.

### 2. Front matter without a full parse

Reproduced. A closed block that starts on line 1 ends at the first closing line (C2-B-161, C2-B-162, C2-B-164), and no later line can change it. Only that block now goes to the parser. Any other content is parsed whole as before.

| 128 KB document, median of 5 | before | after |
| --- | --- | --- |
| ordinary, front matter on top | 106.7 ms | 0.03 ms |
| ordinary, bare `---` opener | 109.5 ms | 0.02 ms |
| front matter repeated | 22.0 ms | 0.02 ms |
| no front matter | 0.00 ms | 0.00 ms |
| unclosed block | 5.4 ms | 5.5 ms |
| no front matter, `---` within the first 64 bytes | 116.3 ms | 104.8 ms (same path, noise) |

Same result as the full parse: 2341 inputs (all 1322 `.crv` and `.md` files of the specification and every conformance string with `---`), 872 with front matter, 733 shortened, 0 different. 4416 shortened random inputs: 0 different.

## Changelog lines

- Fixed: math, code blocks, heading links, slide decks and the Carve stylesheet now load wherever their markup shows: archives, search results, query loops, widget areas, block templates, comments and included files.
- Fixed: diagrams in widget areas, in block templates and in shortcodes outside the post content load their scripts.
- Changed: a single post no longer loads the math, code, heading link or slides script when its rendered page shows no such markup.
- Improved: reading the front matter of a long post no longer parses the whole post.

## Tests

- PHPUnit: 549 tests, 1401 assertions, all pass (base: 493 tests). New: 34 in `tests/FrontendAssetsTest.php`, 22 in `tests/FrontmatterMetaTest.php`.
- Before the change, 30 of the 34 asset tests fail. For that run the base got a `registerAssets()` and a `loadAssets()` that only forward to its old filters. The 4 that pass guard against loading too much (excerpt, feed and admin; style filter; math set up once) or cover one heading on a single post.
- Before the change, the front matter memory test fails (10446256 bytes against a limit of 132018). The 21 shape tests pass before and after, which is their purpose.
- PHPStan: no errors. Coding standard: 15 of 15 files clean.
- JS tests: 623, 614 pass, 0 fail, 9 skipped. `npm run build` leaves the committed bundles unchanged.
- Conformance job at the pinned spec commit: documents=522, wrong=0, threw=0.
- PHP floor check: passes. Distribution: stages, downgrades, and the smoke test passes.
- Integration scripts (`checks.php`, `fallback.php`, `detach.php`) on WordPress 6.8 with SQLite and PHP 8.3: all pass. `checks.php` has two new checks, which fail on the base.
- Browser (Chromium) with a minimal classic theme and with Twenty Twenty-Five: math, copy button and deck work on archives and in a query loop, no page errors. The widget diagram was checked in the classic theme only, since the block theme has no widget area.

Not run: the CI matrix in Docker (WordPress 6.3, latest, Gutenberg), Plugin Check and `lint-dist-floor.sh`, which all need a Docker daemon. PHP 8.2, 8.4 and 8.5: the container has 8.3.

## Repro

`vendor/bin/phpunit tests/FrontendAssetsTest.php tests/FrontmatterMetaTest.php`

```
PHPUnit 11.5.56 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.3.6
Configuration: /home/user/wp-carve/phpunit.xml.dist

...............................................................   63 / 63 (100%)

Time: 00:00.118, Memory: 30.00 MB

OK (63 tests, 126 assertions)
```

Scripts per page over HTTP, classic theme, before and after (`css` is the Carve style, which WordPress itself loads on every page of a classic theme because it is a block style):

```
BEFORE
archive doc                css
archive block              css
archive short              css
archive plain              css
archive deck               css
archive doc, excerpts      css
search doc                 css
feed doc                   -
single doc                 code-js css katex-auto-js katex-css katex-js permalink-js
single block               code-js css katex-auto-js katex-css katex-js permalink-js
single short               code-js css katex-auto-js katex-css katex-js permalink-js
single plain               css
single deck                css permalink-js slides-js
page with query loop       css
widget on plain archive    css

AFTER
archive doc                code-js css katex-auto-js katex-css katex-js permalink-js
archive block              code-js css katex-auto-js katex-css katex-js permalink-js
archive short              code-js css katex-auto-js katex-css katex-js permalink-js
archive plain              css
archive deck               css slides-js
archive doc, excerpts      css
search doc                 code-js css katex-auto-js katex-css katex-js permalink-js
feed doc                   -
single doc                 code-js css katex-auto-js katex-css katex-js permalink-js
single block               code-js css katex-auto-js katex-css katex-js permalink-js
single short               code-js css katex-auto-js katex-css katex-js permalink-js
single plain               code-js css
single deck                css slides-js
page with query loop       code-js css katex-auto-js katex-css katex-js permalink-js
widget on plain archive    css diagram-mermaid-0-js diagrams-js katex-auto-js katex-css katex-js
```

## Output and time

- HTML, plain text, lint report, front matter and formatted source of 1321 `.crv` and `.md` files of the specification: identical before and after. One file below `.github` was left out of this comparison.
- Time of the rule on rendered content (source 128 KB): ordinary 0.28 to 0.68 ms, prose 0.03 to 0.23 ms, 8000 divs 0.58 to 1.17 ms. Rendering the same post takes over 100 ms.

## Points that did not match the task

- The task names no single cases or comments to check, so there is no list of cases already fixed.
- `tests/PluginTest.php` calls `loadAssets()` where it called `loadDiagramScripts()`. No expectation changed.
- An existing test wants the memory limit raised for a long post with front matter. The code still does that, although the short path does not need it.
- Excerpts in the block theme: the archive template of Twenty Twenty-Five shows full posts, so the excerpt case was checked in the classic theme.

## Still open

- On a single post, diagram libraries still also load from a look at the source. A post with the word `mermaid` in its text and no diagram loads Mermaid when that type is on. Existing tests require this look at the source (`testAChartTableLoadsTheChartLibrary`, `testAnIncludeLoadsTheChartLibraryOnlyWhereItExpands`), so it stays. Removing it needs a decision to change those tests. The new rule alone would cover all page kinds.
- The Carve stylesheet still loads in the head when a queried post holds Carve, even if the archive shows only excerpts. In a classic theme the head is printed before the content, and a late style would flash.
- A chart table on an archive still shows only its table, as an existing test requires. In a widget area it keeps its chart.
- A post without front matter but with `---` in its first 64 bytes is still parsed whole. So is a block that stands below a blank line, attribute lines or a byte order mark.

DONE
