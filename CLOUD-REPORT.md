# Cloud report: points for the next patch release

Base: `origin/main` at 94e4d5d. One commit per cause, this file last.

## What changed

| Point | Result | Commit |
| --- | --- | --- |
| 1 memory and time of a render | fixed | perf: render a post with one parse when its extensions have nothing to do |
| 2 PHP 8.4 notices | plugin source was clean already; fixed in the shipped files | fix: ship no implicitly nullable parameters |
| 3 braces in a slides block load Chart.js | fixed | fix: load no chart library for an include directive that stays text |
| 4 chart fences on archives | fixed | fix: load diagram scripts for the diagrams a page shows |
| 5 diagram fences in included files | fixed, same cause as 4, so same commit | (as 4) |
| 6 phpcs indentation | fixed | style: indent an array entry in a test |

### 1. Memory and time

Reproduced and worse than described on a repeated document: 7 times the time and 13 times the memory of the library.
Causes, measured on 128 KB (`steps` = one process per step, memory = peak above the start):

- Parse plus render of the parsed tree, needed for the id prefix: 585 ms, 142 MB. The default extension
  `semanticSpan` makes the engine refuse its fast renderer for a parsed tree; it then copies the whole tree. Without
  that registration: 201 ms, 23 MB, same output.
- Citations registered on every post: a source render goes from 219 ms, 30 MB to 673 ms, 110 MB. Its document
  transform runs, and the engine builds a second view, also when nothing is cited.
- Table charts (only with Chart.js on): the same kind of document transform.
- Reading the ids to keep: 45 ms, 1 MB. The regular expressions on the HTML: about 1 ms. Left alone.

Fix (`src/IdleExtensions.php`): such an extension is left out when the source shows no use of it. Everything stays
registered when an include may expand or when the `wpcarve_extensions` filter changed the list. When a span key is
used, the source is rendered instead of the parsed tree: the engine's copy costs more than the second parse.

Render of a stored post, 128 KB, default settings, median of 3 (time, peak memory). Output identical in every row:

| Document | Library | Before | After |
| --- | --- | --- | --- |
| ordinary prose (spec docs) | 53 ms, 6 MB | 219 ms, 46 MB | 161 ms, 8 MB |
| one section repeated | 159 ms, 16 MB | 1114 ms, 210 MB | 249 ms, 22 MB |
| repeated, with a `{kbd}` span | - | 1126 ms, 210 MB | 420 ms, 32 MB |
| repeated, with a citation list | - | 1805 ms, 314 MB | 1502 ms, 213 MB |

Repeated section, one setting turned on, single runs: wiki links 1415 to 349 ms, tab normalization 1607 to 361 ms,
charts 2061 to 248 ms, heading numbers 2476 to 1277 ms, Torchlight 2950 to 1598 ms.

### 2. PHP 8.4 notices

Did not reproduce in the source: `php -l` of PHP 8.4.29 reports nothing for `src`, `carve-markup.php` and
`uninstall.php` (a control file with the fault is reported), and the test suite on 8.4 shows no deprecation.
It does reproduce in the shipped files: `scripts/downgrade-dist.sh` turns `Foo $foo = new Foo()` of carve-php into
`Foo $foo = null`, in `SvgSanitizer::sanitize()` and `RepairPlannerRules5::settlesKinds()`. The script now writes
`?Foo`. `scripts/smoke-dist.php`, which CI runs, fails on such a parameter: 2 before, 0 after.
Rector's own rule does nothing here, because it is skipped for a target below PHP 8.4.

### 3. to 5. Scripts

- 3: only a whole-post source and Carve blocks other than slides count as holding an include directive.
- 4: an archive that showed a post in full loaded no diagram script at all, so a chart fence stayed an empty box.
  A new `the_content` filter (priority 100) loads the scripts for the diagrams in the rendered HTML. It does nothing
  in feeds, in the admin and while WordPress makes an excerpt.
- 5: only charts were considered for included files. Mermaid, Graphviz, Vega-Lite and the others now load through the
  same filter, and only the type that is shown.
- `diagrams.js` draws as soon as it runs, so the libraries are now its dependencies. Checked with the `WP_Scripts`
  class of WordPress 6.8: a library found while the content renders is printed before `diagrams.js`.
- The filter costs 0.5 to 0.8 ms on a 128 KB document.

## Tests

- PHPUnit: 492 tests, 1285 assertions, green on PHP 8.2.37, 8.3.6 and 8.4.29 (base: 469 tests, 1249 assertions).
- New: `tests/RenderCostTest.php` (19; the 4 memory tests fail on the base, the others guard the features) and 4 in
  `tests/PluginTest.php`. The slides test was run and failed before its fix. The 3 tests for points 4 and 5 call the
  new method, so they cannot pass on the base.
- No existing test, fixture or gate changed, apart from the indentation of point 6. `tests/bootstrap.php` got a stub
  for `wp_scripts()`.
- PHPStan: no errors. `composer cs-check`: clean. `phpcs tests/UntrustedBudgetTest.php`: 1 error before, 0 after.
- Conformance script of CI at the pinned spec commit: documents=522 wrong=0 threw=0.
- `npm run test:js`: 623 tests, 614 pass, 0 fail, 9 skipped. `npm run build` leaves the committed bundles unchanged.
- PHP floor check, build, downgrade, floor lint and smoke test of the staged tree: pass. Every PHP file of the staged
  tree passes `php -l` on PHP 8.4 without a notice.

Output before and after on the spec repository (main): all 1322 `.crv` and `.md` files in 20 variants (default and
all-on settings; post, full profile, feed, slide, without bibliography, with includes, comment, text, editor, lint),
plus the code examples in them and the conformance sources: 82582 outputs, **0 different**. With Torchlight on, a
quarter of the code examples under 4 KB: 9948 outputs, 0 different. The plugin writes no formatted source, so there
was none to compare. `wp_kses` does not run in this setup; its input is the same.

## Repro

Run from the repository root with `php repro.php`:

```php
<?php
require getcwd() . '/tests/bootstrap.php';
ini_set('memory_limit', '-1');
$u = "# Head %d\n\nSome *bold* and /italic/ text with `code` and [a link](https://example.com/) here. It goes on -- \"quoted\" -- for a while.\n\n- one\n- two\n- three\n\n| a | b |\n|---|---|\n| 1 | 2 |\n\n> A quote.\n\n```php\necho 1;\n```\n\n";
for ($s = '', $i = 0; strlen($s) < 131072; $i++) { $s .= sprintf($u, $i); }
$c = new WpCarve\Converter(WpCarve\Settings::defaults());
$runs = ['library' => fn () => MarkupCarve\Carve\Carve::render($s), 'plugin' => fn () => $c->toStoredHtml($s, 'post', null, true, [], idPrefix: 'p1-')];
foreach ($runs as $run) { $run(); }
foreach ($runs as $name => $run) { gc_collect_cycles(); memory_reset_peak_usage(); $m = memory_get_usage(); $t = hrtime(true); $h = $run();
printf("%-8s %5.0f ms %6.1f MB %s\n", $name, (hrtime(true) - $t) / 1e6, (memory_get_peak_usage() - $m) / 1048576, md5($h)); }
```

Before (origin/main):

```
library    169 ms   14.3 MB 02140c4c50162542aca0b8660e507492
plugin    1278 ms  206.2 MB 20add0710af31c917f8d19f3738e05eb
```

After:

```
library    167 ms   14.0 MB 02140c4c50162542aca0b8660e507492
plugin     268 ms   19.6 MB 20add0710af31c917f8d19f3738e05eb
```

## Did not match the task text

- Point 2: see above, not in the source but in the shipped files.
- Points 4 and 5 have one cause and share a commit.
- The memory factor depends on the document: 8 on prose, 13 on the repeated section.

## Not run

- The WordPress integration job and Plugin Check: they need a running WordPress. The new filter is therefore tested
  with the stubs and the `WP_Scripts` check only, not on a real archive page or in a browser.
- PHPUnit on PHP 8.5, which CI also uses.

## Still open

- A chart *table* on an archive still shows only its table. An existing test fixes that, and it was a decision, so it
  stays. With point 4 in place the chart could be shown there too.
- A post with an include directive that expands still loads Chart.js from the source alone, also when the included
  file has no chart: an existing test expects it. The new filter would make that guess unnecessary. The same goes for
  a fence word such as `chart` in lower-case prose.
- KaTeX and the code block script have the faults of points 4 and 5: not loaded for included files or on archives.
- carve-php: registering `semanticSpan` alone should not cost the fast path, and a captioned code block gets another
  position in `codeBlockRenderer` on each of the two render paths. Because of the second, the span keys stay
  registered when Torchlight is on, so Torchlight gains less.
- Saving a post or making an excerpt with front matter parses the whole document to read the front matter.

## Changelog lines

- Rendering a long post takes up to four times less time and up to nine times less memory.
- The released plugin no longer causes PHP 8.4 notices about implicitly nullable parameters.
- A post that has `{{` only in a slides block no longer loads Chart.js.
- Charts and diagrams show on archive pages that print posts in full.
- Diagrams in included files show: their scripts are loaded.

DONE
