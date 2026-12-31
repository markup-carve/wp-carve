# wp-carve: carve-js 0.2.5 and carve-php 0.2.4

Branch `prep025/wp-carve`, started from `origin/release/0.2.5` at `7c1c186` (the head the brief expected).

## What changed

- Pins: `@markup-carve/carve` 0.2.3 to 0.2.5, `carve-php` 0.2.3 to 0.2.4, `carve-php-media-embed` 0.2.1 to 0.2.2, with both locks. `parse5` moves to 8.1.1 and its `entities` to 9.0.0.
- `carve-grammars` stays at 0.2.9 in both manifests, as instructed.
- Bundles rebuilt: `carve.js`, `carve-import.js`, `carve-editor.js`. `carve-source-highlight.js` came out byte-identical. A second build left `assets/js/vendor` clean.
- New `tableChart` extension in `src/Extensions.php`, `assets/js/src/engine.js` and the shipped-bundle test. Its setting is on by default, but it draws only when `chart_enabled` is on. Without Chart.js the page would show an empty 360px box above the table.
- `src/Converter.php`: the JSON of a chart table moves into `data-carve-json`, and the plugin's extra "Chart data" table is left out there, because the source table already stands below the chart. A `chart` fence keeps it.
- `src/Plugin.php`: Chart.js also loads for `{Chart=bar}`. The engine ignores the case of the attribute name; the check did not, which left an empty box.
- Docs: `docs/extensions.md`, `docs/syntax.md`, `docs/settings.md` (chart tables, 1,000 includes), `README.md` and `readme.txt` (`ctype`, `mbstring`, Node.js 20.19).
- `readme.txt` 0.2.5 has the engine line, without the grammars part. CHANGELOG.md is untouched.
- `tests/bootstrap.php` has stubs for `wp_enqueue_style` and `wp_add_inline_script`, needed by the new enqueue test.

## Tests

| Check | Result |
| --- | --- |
| `vendor/bin/phpunit` (all) | 462 tests, 1219 assertions, OK (before: 456, 1194) |
| phpunit filtered to Extensions, EngineWiring, Ingest, Paste, Settings, Include | 96 tests, 210 assertions, OK |
| `npm run test:js` | 619 tests, 610 pass, 0 fail, 9 skipped (before: 617, 608, 0, 9; the skips are old) |
| `vendor/bin/phpstan analyze` | no errors |
| `vendor/bin/phpcs` | clean |
| `scripts/check-php-engine-pin.sh <carve-php clone>` | passes: lock 0.2.4 (`f9cad27`), latest tag 0.2.4 |
| `scripts/check-php-floor.sh` | passes |
| Conformance at spec `b95d5dd` | documents=522 wrong=0 threw=0 |
| `build-dist.sh`, `downgrade-dist.sh`, `smoke-dist.php` (in a clone, before the last `src/Plugin.php` fix) | pass |
| Chart in Chromium with the real Chart.js, front-end HTML and preview HTML | one canvas, one table, no page errors in both (one-off script, not committed) |

The new tests for the chart table and for the attribute case failed before their code was written.

Not run:

- `lint-dist-floor.sh` (parse on PHP 8.0 to 8.2): needs Docker, no daemon here.
- WordPress integration checks and Plugin Check: need wp-env, which needs Docker.
- `tests/test_deploy_wordpress_svn.py`: 5 of 5 fail here because `svn` is not installed. No CI job in `ci.yml` runs it, and this branch does not touch the deploy script.
- PHPUnit ran on PHP 8.3.6 only, not on 8.2 and 8.5.

## The carve-js#7077 repro

Both results start with `| a | b |`, have no `{widths=` line, escaped or not, and report the column loss once.

Through the plugin. The script loads `vendor/autoload.php` and `tests/bootstrap.php`, then runs:

```php
$in = '<table><colgroup><col><col style="width:30%"></colgroup><tr><td>a</td><td>b</td></tr></table>';
$r = WpCarve\Ingest\Importer::import('html', $in);
```

```text
"value": "| a | b |\n"
"diagnostics": [ { "code": "field-unspellable",
  "message": "Carve source cannot spell the columns field of a table node here",
  "severity": "warning", "fidelity": "approximated", "element": "", "channel": "render-loss" } ]
```

`PasteController::ingest()` with `from=html` answers 200 with the same value and the same single diagnostic.

Through the installed carve-js:

```bash
node --input-type=module -e "
import { importDocument } from '@markup-carve/carve/import'
const r = importDocument('<table><colgroup><col><col style=\"width:30%\"></colgroup><tr><td>a</td><td>b</td></tr></table>', { from: 'html' })
console.log(r.source); console.log(JSON.stringify(r.diagnostics, null, 1))"
```

```text
| a | b |

[ { "code": "field-unspellable", "severity": "warning", "channel": "render-loss",
    "message": "Carve source cannot spell the field columns of a table node here",
    "path": "/children/0/columns" } ]
```

## Djot import

`php-collective/djot` resolves to 0.1.37. `Importer::import('djot', "# Title\n\nSome *strong* and _em_ text.\n\n- one\n- two\n")` gives:

```text
= Title

Some *strong* and /em/ text.

- one
- two
```

The constraint in `composer.json` is still `^0.1.36`. carve-php 0.2.4 conflicts with every other version, so only 0.1.37 can be installed.

## Points of the task that did not match

- CC-9087, CC-9088 and CC-9089 need no entries in `scripts/conformance-divergences.txt`. They are not in `examples.json`, the file CI compares, and nothing in it differs, so the list stays empty.
- The brief asks for carve-grammars 0.2.10; the later instruction said not to move that pin.
- The composer here is older than the one that wrote the lock and rewrote unrelated metadata. `composer.lock` keeps the old metadata and takes over only the two packages and the content hash. `composer validate` and `composer install --dry-run` accept it.
- The brief does not mention that `tableChart` needs Chart.js. It depends on `chart_enabled`, as described above.

## Still open

- The carve-grammars pin, its lock entries, the rebuilt bundles and the grammars part of the `readme.txt` line.
- On archive pages the plugin loads no diagram libraries, so a chart table shows an empty chart area above its table there. Chart fences already do the same.
- Codex review, CI, the PR text and the `blocked` label.
- Remove this file before the merge.

For the coordinator:

- Notes line once the grammars are in: "Posts and comments use carve-php 0.2.4, editor previews use carve-js 0.2.5, syntax highlighting uses carve-grammars <version>."
- New feature for the notes: with Chart.js charts on, `{chart=bar}`, `line` or `pie` above a table draws a chart from it.
- Breaking candidates: at most 1,000 includes per post; PHP needs `ctype` and `mbstring`.
- No Fixes line for carve-js#7077: it is not reachable here, and no released version carried engine 0.2.4.

DONE
