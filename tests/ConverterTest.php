<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Torchlight\Engine\Engine;
use WpCarve\Converter;

#[UsesClass(Converter::class)]
class ConverterTest extends TestCase
{
    public function testEmptyInputReturnsEmptyString(): void
    {
        $converter = new Converter([]);

        $this->assertSame('', $converter->toHtml('   '));
    }

    public function testPresentsADiffLanguageFence(): void
    {
        $converter = new Converter([]);

        $html = $converter->toHtml("{.diff}\n```js\n  keep();\n- old();\n+ fresh();\n```\n");

        $this->assertStringContainsString('has-diff', $html);
        $this->assertStringContainsString('class="line diff remove"', $html);
        $this->assertStringContainsString('class="line diff add"', $html);
        $this->assertStringContainsString('<span class="diff-marker">-</span>', $html);
        $this->assertStringContainsString('<span class="diff-marker">+</span>', $html);
        // Only the marker character is stripped; the space after it stays.
        $this->assertStringContainsString('<span class="diff-marker">-</span> old();', $html);
    }

    public function testAnOrdinaryFenceGetsNoDiffPresentation(): void
    {
        $converter = new Converter([]);

        $html = $converter->toHtml("```js\n- old();\n```\n");

        $this->assertStringNotContainsString('has-diff', $html);
        $this->assertStringNotContainsString('diff-marker', $html);
    }

    public function testAClassContainingDiffAsSubstringGetsNoDiffPresentation(): void
    {
        $converter = new Converter([]);

        $html = $converter->toHtml("{.diff-example}\n```js\n- old();\n```\n");

        // The fence still renders (with its custom class), it just is not a diff.
        $this->assertStringContainsString('diff-example', $html);
        $this->assertStringNotContainsString('has-diff', $html);
        $this->assertStringNotContainsString('diff-marker', $html);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function diffFenceShapeProvider(): array
    {
        $body = "```js\n- old();\n+ fresh();\n```\n";

        return [
            'pre class' => ["{.diff}\n" . $body, true],
            'captioned figure class' => ["{#lst-a .diff}\n" . $body . "^ Listing #: x\n", true],
            'captioned among other classes' => ["{.wide .diff}\n" . $body . "^ x\n", true],
            'captioned diffs' => ["{.diffs}\n" . $body . "^ x\n", false],
            'captioned side-diff' => ["{.side-diff}\n" . $body . "^ x\n", false],
            'pre side-diff' => ["{.side-diff}\n" . $body, false],
            'captioned without class' => [$body . "^ x\n", false],
        ];
    }

    #[DataProvider('diffFenceShapeProvider')]
    public function testDiffPresentationAcceptsBothFenceShapes(string $carve, bool $isDiff): void
    {
        $html = (new Converter([]))->toHtml($carve);

        $this->assertSame($isDiff, str_contains($html, 'has-diff'), $html);
        $this->assertSame($isDiff, str_contains($html, '<span class="diff-marker">+</span> fresh();'), $html);
        if (str_contains($carve, '^ ')) {
            $this->assertStringContainsString('<figcaption>', $html);
        }
    }

    public function testRendersHeadingAndEmphasis(): void
    {
        $converter = new Converter([]);

        $html = $converter->toHtml("# Title\n\nSome *strong* here.");

        $this->assertStringContainsString('<h1', $html);
        $this->assertStringContainsString('Title', $html);
        $this->assertStringContainsString('<strong>strong</strong>', $html);
    }

    public function testCommentContextStripsRawHtml(): void
    {
        // Comments are untrusted: the engine strips raw HTML outright (strict
        // safe mode), so nothing survives even before wp_kses runs.
        $converter = new Converter(['comment_profile' => 'comment']);

        $html = $converter->toHtml('<div>hi</div><script>alert(1)</script>', 'comment');

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<div>', $html);
    }

    public function testFullProfileRendersRawHtml(): void
    {
        // Raw HTML is a Full-profile capability, written with Djot's explicit
        // `=html` raw block. The engine renders it verbatim (RAW_HTML_ALLOW); the
        // wp_kses gate - absent in this unit suite, covered by the WP-integration
        // checks - then strips scripts/handlers.
        $converter = new Converter(['post_profile' => 'full']);

        $html = $converter->toHtml("```=html\n<div class=\"callout\">hi</div>\n```", 'post');

        $this->assertStringContainsString('<div class="callout">', $html);
        $this->assertStringContainsString('hi', $html);
    }

    public function testArticleProfileDoesNotRenderRawHtml(): void
    {
        // The default article profile denies raw HTML at the profile level: the
        // same `=html` block is escaped to text, never a live element.
        $converter = new Converter(['post_profile' => 'article']);

        $html = $converter->toHtml("```=html\n<div class=\"callout\">hi</div>\n```", 'post');

        $this->assertStringNotContainsString('<div class="callout">', $html);
    }

    public function testAllowedHtmlExtendsCoreAllowlistWithCarveExtras(): void
    {
        $allowed = Converter::allowedHtml();

        // Base allowlist from wp_kses_allowed_html('post') is preserved.
        $this->assertArrayHasKey('a', $allowed);
        $this->assertArrayHasKey('pre', $allowed);
        // Carve-specific extras: task-list checkboxes and media-embed iframes.
        $this->assertArrayHasKey('input', $allowed);
        $this->assertTrue($allowed['input']['checked']);
        $this->assertTrue($allowed['input']['aria-label']);
        $this->assertArrayHasKey('label', $allowed);
        $this->assertArrayHasKey('iframe', $allowed);
        $this->assertTrue($allowed['iframe']['allowfullscreen']);
    }

    public function testSanitizeHtmlIsNoopWithoutWpKses(): void
    {
        // The unit suite has no wp_kses(); the sanitizer must pass HTML through
        // untouched instead of failing (WordPress always provides it at runtime).
        $html = '<p onclick="x()">hi</p>';

        $this->assertSame($html, Converter::sanitizeHtml($html));
    }

    public function testTableOfContentsExtensionEmitsTocList(): void
    {
        $converter = new Converter([
            'toc_enabled' => true,
            'toc_position' => 'top',
            'permalinks_enabled' => false,
        ]);

        $html = $converter->toHtml("# One\n\n## Two\n\n## Three\n\ntext");

        $this->assertStringContainsString('toc', $html);
    }

    public function testTableOfContentsIsCollapsibleDisclosure(): void
    {
        $converter = new Converter([
            'toc_enabled' => true,
            'toc_position' => 'top',
            'permalinks_enabled' => false,
        ]);

        $html = $converter->toHtml("# One\n\n## Two\n\n## Three\n\ntext");

        // The generated TOC is wrapped in a <details>/<summary> so it starts
        // collapsed and only opens on click; the plain <nav> must be gone and no
        // `open` attribute may leak in (closed by default).
        $this->assertStringContainsString('<details class="toc">', $html);
        $this->assertStringContainsString('<summary>Table of Contents</summary>', $html);
        $this->assertStringNotContainsString('<nav class="toc"', $html);
        $this->assertStringNotContainsString('<details class="toc" open', $html);
        // The heading list survives inside the disclosure.
        $this->assertStringContainsString('href="#Two"', $html);
    }

    public function testTabRadioNameSurvivesAllowlist(): void
    {
        // The CSS-only tabs widget groups its radios with a shared `name`; the
        // sanitization allowlist must keep it, or panel switching breaks.
        $this->assertArrayHasKey('name', Converter::allowedHtml()['input']);
    }

    /**
     * Round-trip-safety harness for the visual-editor seed.
     *
     * The Visual editor seeds from rendered HTML and serializes it back to Carve
     * on every edit, so any generated/injected markup in the seed gets frozen
     * into per-post source (a global setting leaking into the post, or generated
     * navigation stacking up each render). Each case below is markup that the
     * 'post' render injects; the 'editor' seed must NOT contain it. Add a row
     * here whenever a new render-side extension is introduced.
     *
     * @param array<string, mixed> $settings
     * @param string $generatedMarker
     * @param string $carve
     */
    #[DataProvider('editorSeedProvider')]
    public function testEditorSeedOmitsGeneratedMarkup(array $settings, string $carve, string $generatedMarker): void
    {
        $converter = new Converter($settings);

        // 'post' seeds the frontend: the generated markup is present.
        $this->assertStringContainsString(
            $generatedMarker,
            $converter->toHtml($carve, 'post'),
            'post context should inject the generated markup',
        );

        // 'editor' seeds the visual editor: nothing generated to freeze into source.
        $this->assertStringNotContainsString(
            $generatedMarker,
            $converter->toHtml($carve, 'editor'),
            'editor seed must not carry non-round-trippable markup',
        );
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string, 2: string}>
     */
    public static function editorSeedProvider(): array
    {
        return [
            // name              => [ settings,                              carve source,                              marker only 'post' should render ]
            'table of contents' => [['toc_enabled' => true], "# A\n\n## B\n\ntext", 'class="toc"'],
            'heading permalinks' => [['permalinks_enabled' => true], "# A\n\n## B", 'class="permalink"'],
            'abbreviations' => [['abbreviations' => 'HTML: HyperText Markup Language'], 'We use HTML often.', '<abbr'],
            'diagram (mermaid)' => [['mermaid_enabled' => true], "``` mermaid\ngraph TD; A-->B;\n```", 'class="mermaid"'],
            'heading level shift' => [['heading_shift' => 2], '# A', '<h3'],
            // Details/spoiler render <details> on the front end but the editor
            // seed keeps the generic <div class="..."> so carveDiv round-trips.
            'details disclosure' => [[], "::: details \"More\"\nBody.\n:::", '<details'],
            'spoiler disclosure' => [[], "::: spoiler \"Reveal\"\nSecret.\n:::", '<details'],
            // ```img renders a sandboxed data:image/svg+xml <img> on the front
            // end; the editor seed keeps the raw ```img code block (no data URI)
            // so the source round-trips.
            'svg img fence' => [[], "``` img\n<svg viewBox=\"0 0 24 24\"><path d=\"M4 12l4 4 8-8\"/></svg>\n```", 'data:image/svg+xml'],
        ];
    }

    public function testEditorContextPreservesAuthoredContent(): void
    {
        // Stripping generated markup must not drop the author's own content.
        $converter = new Converter(['toc_enabled' => true, 'permalinks_enabled' => true]);
        $editor = $converter->toHtml("# Title\n\n## Getting started\n\nBody text.", 'editor');

        $this->assertStringContainsString('<h2', $editor);
        $this->assertStringContainsString('Getting started', $editor);
        $this->assertStringContainsString('Body text.', $editor);
    }

    public function testJsonDiagramConfigSurvivesAsDataAttribute(): void
    {
        $converter = new Converter(['chart_enabled' => true]);

        $html = $converter->toHtml("``` chart\n{ \"type\": \"bar\" }\n```");

        // wp_kses strips script tags, so the config must travel in a
        // kses-safe, texturize-proof data attribute instead.
        $this->assertStringContainsString('data-carve-json=', $html);
        $this->assertStringContainsString('class="chart"', $html);
        $this->assertStringNotContainsString('<script', $html);

        // The engine's accessibility attributes have to survive the rewrite.
        // They are the reason it stopped matching in the first place, and
        // dropping them would trade one silent regression for another.
        $this->assertStringContainsString('role="img"', $html);
        $this->assertStringContainsString('aria-label="chart"', $html);
    }

    public function testChartConfigGetsDataTableFallback(): void
    {
        $converter = new Converter(['chart_enabled' => true]);

        $html = $converter->toHtml("``` chart\n{ \"type\": \"bar\", \"data\": { \"labels\": [\"5.3\", \"5.4\"], \"datasets\": [{ \"label\": \"Removals\", \"data\": [15, 22] }] } }\n```");

        $this->assertStringContainsString('<details class="wpcarve-chart-data">', $html);
        $this->assertStringContainsString('<th scope="col">Removals</th>', $html);
        $this->assertStringContainsString('<th scope="row">5.3</th>', $html);
        $this->assertStringContainsString('<td>22</td>', $html);
    }

    public function testChartTableFallbackSkipsNonTabularConfigs(): void
    {
        $converter = new Converter(['chart_enabled' => true]);

        $html = $converter->toHtml("``` chart\n{ \"type\": \"bar\" }\n```");

        $this->assertStringContainsString('data-carve-json=', $html);
        $this->assertStringNotContainsString('wpcarve-chart-data', $html);
    }

    public function testListTableRendersAsTable(): void
    {
        $converter = new Converter([]);

        $html = $converter->toHtml("{header-rows=1}\n::: list-table \"Quarterly\"\n- - Version\n  - Notes\n- - 5.4\n  - RC out.\n:::");

        $this->assertStringContainsString('<table>', $html);
        $this->assertStringContainsString('<caption>Quarterly</caption>', $html);
        $this->assertStringContainsString('<th scope="col">Version</th>', $html);
        $this->assertStringContainsString('<td>RC out.</td>', $html);
        $this->assertStringNotContainsString('class="list-table"', $html);
    }

    public function testBracedCellAlignmentSurvivesThePostRender(): void
    {
        $converter = new Converter([]);

        $html = $converter->toHtml("|={<} Item |={>} Price |\n| Tea | 3.50 |\n| Cake |{~} n/a |\n");

        $this->assertStringContainsString('<th scope="col" style="text-align: right;">Price</th>', $html);
        $this->assertStringContainsString('<td style="text-align: right;">3.50</td>', $html);
        $this->assertStringContainsString('<td style="text-align: center;">n/a</td>', $html);
        $this->assertStringNotContainsString('{', $html);
    }

    public function testAFirstLineDashRunWithoutCloserIsFrontmatterToTheEnd(): void
    {
        $converter = new Converter([]);

        $html = $converter->toHtml("---\ntitle: Draft\n\nNot a paragraph.\n");

        $this->assertStringNotContainsString('<hr', $html);
        $this->assertStringNotContainsString('Not a paragraph.', $html);
    }

    public function testTorchlightCodeBlockPreservesAttributesAndLineNumbers(): void
    {
        if (!class_exists(Engine::class)) {
            $this->markTestSkipped('Torchlight Engine is not installed.');
        }

        $converter = new Converter([
            'torchlight_enabled' => true,
            'torchlight_theme' => 'github-light',
        ]);
        $source = <<<'CARVE'
{.line-numbers .sample data-line-start=42 data-hl="1" title="Example"}
``` php
echo 1; // [tl! highlight]
```
CARVE;

        $html = $converter->toHtml($source);

        $this->assertStringContainsString('<pre class="sample"', $html);
        $this->assertStringContainsString('data-title="Example"', $html);
        $this->assertStringContainsString('data-hl="1"', $html);
        $this->assertStringContainsString('class="line-number">42</span>', $html);
        $this->assertStringContainsString('line-highlight', $html);
        $this->assertStringNotContainsString('[tl! highlight]', $html);
        $this->assertStringNotContainsString('line-numbers', $html);
    }

    public function testPlainCodeBlockPreservesQuotedFenceTitleAndLanguage(): void
    {
        $converter = new Converter([]);

        $html = $converter->toHtml("```python \"greet.py\"\nprint('Hello')\n```\n");

        $this->assertStringContainsString('<pre title="greet.py">', $html);
        $this->assertStringContainsString('<code class="language-python">', $html);
    }

    public function testTorchlightSpecialLineAttributesAreKsesSafe(): void
    {
        if (!class_exists(Engine::class)) {
            $this->markTestSkipped('Torchlight Engine is not installed.');
        }

        // The engine glues the class attribute onto the preceding quoted style
        // value on highlight/diff lines (`style="..."class='line ...'`). That
        // markup survives string assertions, but wp_kses drops the mangled
        // attribute run at render time, so the line loses its classes (and with
        // them the gutter padding + accent styles). The extension must emit a
        // space between the attributes.
        $converter = new Converter([
            'torchlight_enabled' => true,
            'torchlight_theme' => 'github-light',
        ]);

        $html = $converter->toHtml("``` php\na(); // [tl! highlight]\nb(); // [tl! ++]\nc(); // [tl! --]\n```");

        $this->assertStringContainsString('line-highlight', $html);
        $this->assertStringContainsString('line-add', $html);
        $this->assertStringContainsString('line-remove', $html);
        $this->assertDoesNotMatchRegularExpression('/["\']class=/', $html);
    }

    public function testADiffFenceKeepsBothHighlightingAndDiffRows(): void
    {
        if (!class_exists(Engine::class)) {
            $this->markTestSkipped('Torchlight Engine is not installed.');
        }

        $converter = new Converter([
            'torchlight_enabled' => true,
            'torchlight_theme' => 'github-light',
        ]);

        $html = $converter->toHtml("{.diff}\n``` php\n- old();\n+ fresh();\n  keep();\n```\n");

        // Diff presentation.
        $this->assertStringContainsString('has-diff', $html);
        $this->assertStringContainsString('line diff remove', $html);
        $this->assertStringContainsString('line diff add', $html);
        $this->assertStringContainsString('<span class="diff-marker">-</span>', $html);
        $this->assertStringContainsString('<span class="diff-marker">+</span>', $html);
        // Highlighting, in the same block.
        $this->assertStringContainsString('phiki language-php', $html);
        $this->assertMatchesRegularExpression('/<span class="token" style="color: #[0-9a-f]{6};">old<\/span>/', $html);
        // The marker span must not re-trigger the glued attribute run kses drops.
        $this->assertDoesNotMatchRegularExpression('/["\']class=/', $html);
    }

    public function testADiffFenceStripsTheMarkerBeforeHighlighting(): void
    {
        if (!class_exists(Engine::class)) {
            $this->markTestSkipped('Torchlight Engine is not installed.');
        }

        // `-*/ end` lexes as a single `-*/` operator in C when the marker
        // reaches the lexer, and `+/* start` never opens a comment. Stripping
        // the marker first is what makes the body tokenize as written.
        $converter = new Converter([
            'torchlight_enabled' => true,
            'torchlight_theme' => 'github-light',
        ]);

        $html = $converter->toHtml("{.diff}\n``` c\n-*/ end\n+/* start\n```\n");

        $this->assertStringNotContainsString('>-*/<', $html);
        $this->assertMatchesRegularExpression('/<span class="token" style="color: #[0-9a-f]{6};">\*\/<\/span>/', $html);
    }

    public function testADiffFenceWithLineNumbersPutsTheMarkerAfterTheNumber(): void
    {
        if (!class_exists(Engine::class)) {
            $this->markTestSkipped('Torchlight Engine is not installed.');
        }

        $converter = new Converter([
            'torchlight_enabled' => true,
            'torchlight_theme' => 'github-light',
            'torchlight_line_numbers' => true,
        ]);

        $html = $converter->toHtml("{.diff}\n``` php\n- old();\n```\n");

        $this->assertStringContainsString(
            'class="line-number">1</span><span class="diff-marker">-</span>',
            $html,
        );
    }

    public function testADiffFenceWithLineNumbersOrdersGutterThenMarkerThenTokens(): void
    {
        if (!class_exists(Engine::class)) {
            $this->markTestSkipped('Torchlight Engine is not installed.');
        }

        $converter = new Converter([
            'torchlight_enabled' => true,
            'torchlight_theme' => 'github-light',
            'torchlight_line_numbers' => true,
        ]);

        $html = $converter->toHtml("{.diff}\n``` php\n- old();\n+ fresh();\n  keep();\n```\n");

        $this->assertStringContainsString('has-diff', $html);
        // Per row: the opening div's classes, then the line-number span, then
        // the marker span, then the first highlighted token - in that order.
        // Order is the property, not presence: a marker emitted before the
        // gutter would still satisfy every containment assertion while
        // pushing the numbers out of their column.
        $row = '/<div class=\'line diff %s\'>'
            . '<span style="[^"]*" class="line-number">%d<\/span>'
            . '<span class="diff-marker">\%s<\/span>'
            . '<span class="token"/';
        $this->assertMatchesRegularExpression(sprintf($row, 'remove', 1, '-'), $html);
        $this->assertMatchesRegularExpression(sprintf($row, 'add', 2, '+'), $html);
        // A context line keeps the same order, with no diff class on the row.
        $this->assertMatchesRegularExpression(
            '/<div class=\'line\'><span style="[^"]*" class="line-number">3<\/span>'
                . '<span class="diff-marker"> <\/span><span class="token"/',
            $html,
        );
        // Highlighting survives beside the gutter and the markers.
        $this->assertStringContainsString('phiki language-php', $html);
        $this->assertMatchesRegularExpression('/class="token" style="color: #[0-9a-f]{6};">old<\/span>/', $html);
    }

    public function testADiffFenceWithoutTorchlightKeepsTheGutterClassAndOneLinePerRow(): void
    {
        // The plain gutter is client-side (assets/js/code-blocks.js), keyed on
        // `pre.line-numbers` and counting the newlines in the code element. So
        // the diff presentation must keep that class and emit exactly one
        // newline-separated row per source line, or the numbers drift.
        $converter = new Converter([]);

        $html = $converter->toHtml("{.diff .line-numbers}\n``` js\n  keep();\n- old();\n+ fresh();\n```\n");

        $this->assertStringContainsString('<pre class="diff line-numbers has-diff">', $html);
        $this->assertStringContainsString('<span class="line diff remove"><span class="diff-marker">-</span>', $html);
        $this->assertStringContainsString('<span class="line diff add"><span class="diff-marker">+</span>', $html);
        $code = (string)preg_replace('/^.*<code class="language-js">(.*)<\/code>.*$/s', '$1', $html);
        $this->assertCount(3, explode("\n", $code), 'one row per source line, so the counted gutter stays aligned');
    }

    public function testTorchlightLineNumbersCanBeEnabledGlobally(): void
    {
        if (!class_exists(Engine::class)) {
            $this->markTestSkipped('Torchlight Engine is not installed.');
        }

        $converter = new Converter([
            'torchlight_enabled' => true,
            'torchlight_theme' => 'github-light',
            'torchlight_line_numbers' => true,
        ]);

        $html = $converter->toHtml("``` php\necho 1;\n```");

        $this->assertStringContainsString('class="line-number">1</span>', $html);
    }

    public function testTorchlightPerBlockThemeOverridesGlobalSetting(): void
    {
        if (!class_exists(Engine::class)) {
            $this->markTestSkipped('Torchlight Engine is not installed.');
        }

        $converter = new Converter([
            'torchlight_enabled' => true,
            'torchlight_theme' => 'github-light',
        ]);
        $source = <<<'CARVE'
{theme=dracula}
``` php
echo 1;
```
CARVE;

        $html = $converter->toHtml($source);

        // The per-block theme wins; the global github-light theme is not applied.
        $this->assertStringContainsString('dracula', $html);
        $this->assertStringNotContainsString('github', $html);
    }

    public function testCarveFenceHighlightsWithTorchlightWhenGrammarInstalled(): void
    {
        $grammar = dirname(__DIR__) . '/vendor/markup-carve/carve-grammars/textmate/carve.tmLanguage.json';
        if (!file_exists($grammar)) {
            $this->markTestSkipped('markup-carve/carve-grammars TextMate grammar not installed');
        }
        if (!class_exists(Engine::class)) {
            $this->markTestSkipped('torchlight/engine not installed');
        }

        $converter = new Converter(['post_profile' => 'full', 'torchlight_enabled' => true]);
        $html = $converter->toHtml("``` carve\n# Heading\n\n*strong* text.\n```", 'post');

        // The carve grammar is registered, so the fence highlights as `carve`
        // instead of falling back to plaintext.
        $this->assertStringContainsString('language-carve', $html);
        $this->assertStringContainsString('torchlight', $html);
        // A matched grammar colors tokens distinctly; plaintext would be uniform.
        preg_match_all('/color:\s*#?[0-9a-fA-F]{3,8}/', $html, $m);
        $this->assertGreaterThan(1, count(array_unique($m[0])), 'expected varied token colors from the carve grammar');
    }

    /**
     * @return array<string, array{0: string, 1: array<string>}>
     */
    public static function adjacentHighlightedFencesProvider(): array
    {
        $first = "## Requirements\n\n- PHP 8.3 or later\n- Composer 2\n- A database\n";
        $second = "## Requirements\n\n- PHP 8.2 or later\n- Composer 2.7\n- A database\n";
        $third = "if (\$a) {\n    return;\n}\n";

        return [
            'two fences in a section' => [
                "# Examples\n\n```carve\n{$first}```\n```carve\n{$second}```\n",
                [$first, $second],
            ],
            'three fences in a container' => [
                "# Examples\n\n::: note\n```carve\n{$first}```\n```carve\n{$second}```\n```php\n{$third}```\n:::\n",
                [$first, $second, $third],
            ],
            'two fences in a details block' => [
                "# Examples\n\n::: details Requirements\n```carve\n{$first}```\n```php\n{$third}```\n:::\n",
                [$first, $third],
            ],
        ];
    }

    /**
     * @param string $source
     * @param array<string> $expected
     */
    #[DataProvider('adjacentHighlightedFencesProvider')]
    public function testAdjacentHighlightedFencesKeepTheirCodeText(string $source, array $expected): void
    {
        $converter = new Converter(['post_profile' => 'full', 'torchlight_enabled' => true]);
        $html = $converter->toHtml($source, 'post');

        preg_match_all('/<pre\b.*?<code\b[^>]*>(.*?)<\/code><\/pre>/s', $html, $blocks);
        $actual = array_map(
            static fn (string $code): string => html_entity_decode(strip_tags($code), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            $blocks[1],
        );
        $this->assertSame($expected, $actual);
    }

    public function testCslBibliographyRendersNumberedCitationsAndReferences(): void
    {
        $converter = new Converter(['post_profile' => 'article']);
        $bibliography = [
            [
                'id' => 'knuth84',
                'author' => [['family' => 'Knuth', 'given' => 'Donald']],
                'issued' => ['date-parts' => [[1984]]],
                'title' => 'Literate Programming',
            ],
        ];

        $html = $converter->toHtml(
            "See :cite[knuth84].\n\n::: references\n:::",
            bibliography: $bibliography,
        );

        $this->assertStringContainsString('data-cite-key="knuth84"', $html);
        $this->assertStringContainsString('Literate Programming', $html);
        $this->assertStringContainsString('Knuth', $html);
    }

    /**
     * `::: toc` places a contents list where the author wrote it. Without
     * TocPlacement registered the div is claimed by nothing and renders as an
     * empty `<div class="toc">` - which assets/css/carve.css gives a border and
     * a background, so the reader sees an empty box where the contents belong.
     */
    public function testTocDirectivePlacesAContentsList(): void
    {
        $converter = new Converter([]);

        $html = $converter->toHtml("# Intro\n\n::: toc\n:::\n\n## First\n\ntext\n\n## Second\n\ntext\n");

        $this->assertStringContainsString('<nav class="toc"', $html);
        $this->assertStringContainsString('href="#First"', $html);
        $this->assertStringContainsString('href="#Second"', $html);
        $this->assertStringNotContainsString('<div class="toc">', $html);
    }

    /**
     * The directive does not depend on toc_enabled. That setting controls the
     * contents list the plugin INJECTS at the top or bottom of a post; this one
     * is authored content, and gating it would leave the empty box behind
     * whenever the setting is off.
     */
    public function testTocDirectiveDoesNotNeedTheTocSetting(): void
    {
        $withSetting = (new Converter(['toc_enabled' => true]))
            ->toHtml("# Intro\n\n::: toc\n:::\n\n## First\n\ntext\n");
        $withoutSetting = (new Converter([]))
            ->toHtml("# Intro\n\n::: toc\n:::\n\n## First\n\ntext\n");

        $this->assertStringContainsString('<nav class="toc"', $withSetting);
        $this->assertStringContainsString('<nav class="toc"', $withoutSetting);
        // ...and only the setting adds the injected disclosure on top of it.
        $this->assertStringContainsString('<details class="toc"', $withSetting);
        $this->assertStringNotContainsString('<details class="toc"', $withoutSetting);
    }

    /**
     * The editor seed keeps the generic div: carveDiv serializes that straight
     * back to `::: toc`, so the directive survives the round trip. A generated
     * nav would be frozen into the post source instead.
     */
    public function testTocDirectiveStaysUnexpandedInTheEditorSeed(): void
    {
        $converter = new Converter([]);

        $html = $converter->toHtml("# Intro\n\n::: toc\n:::\n\n## First\n\ntext\n", 'editor');

        $this->assertStringContainsString('<div class="toc">', $html);
        $this->assertStringNotContainsString('<nav class="toc"', $html);
    }

    /**
     * The mask in Converter::sanitizeHtml() matches the engine's own spelling of
     * the URI, so it breaks silently if the engine changes how it encodes one.
     * The pattern is written out here rather than read from the constant: a check
     * that takes its expected value from the value under test cannot fail.
     *
     * Whether the URI then survives wp_kses is settled in
     * tests/integration/checks.php - there is no wp_kses in this suite.
     */
    public function testImgFenceEmitsAPercentEncodedSvgDataUri(): void
    {
        $converter = new Converter([]);

        // 0.2 (C2-X-060): the sanitizer keeps only inert shape elements, so a
        // `<title>` refuses the image, and the image has an empty alt.
        $html = $converter->toHtml(
            "```img\n<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 10 10\">"
            . "<circle cx=\"5\" cy=\"5\" r=\"4\"/></svg>\n```\n",
        );

        $this->assertSame(1, preg_match('/<img src="([^"]*)" alt="">/', $html, $m), $html);
        $this->assertMatchesRegularExpression(
            '/^data:image\/svg\+xml,[A-Za-z0-9%\-_.~!*\'()]*$/',
            $m[1],
        );
        $this->assertStringContainsString('%3Csvg', $m[1]);
    }

    public function testMediaEmbedsRenderAsFramesInAPostAndAsLinksInAFeed(): void
    {
        $converter = new Converter(['media_embed_enabled' => true]);
        $source = "Watch :youtube[dQw4w9WgXcQ] and :media[https://vimeo.com/76979871].\n";

        $post = $converter->toHtml($source);
        $this->assertStringContainsString('<iframe data-carve-source=":youtube[dQw4w9WgXcQ]" src="//www.youtube.com/embed/dQw4w9WgXcQ', $post);
        $this->assertStringContainsString('src="//player.vimeo.com/video/76979871', $post);

        $feed = $converter->toHtml($source, 'feed');
        $this->assertStringNotContainsString('<iframe', $feed);
        $this->assertStringContainsString('<a data-carve-source=":youtube[dQw4w9WgXcQ]" href="//www.youtube.com/embed/dQw4w9WgXcQ', $feed);
    }

    public function testTheLeafExtensionLineRendersAsAnEmbed(): void
    {
        $converter = new Converter(['media_embed_enabled' => true]);
        $source = '::youtube[dQw4w9WgXcQ]{title="Launch"}' . "\n";

        $post = $converter->toHtml($source);
        $this->assertStringContainsString('src="//www.youtube.com/embed/dQw4w9WgXcQ', $post);
        $this->assertStringContainsString('title="Launch"', $post);
        $this->assertStringNotContainsString('<p>', $post);

        $this->assertStringContainsString('href="//www.youtube.com/embed/dQw4w9WgXcQ', $converter->toHtml($source, 'feed'));
        $this->assertSame('<div class="ext-youtube" title="Launch">dQw4w9WgXcQ</div>', trim((new Converter([]))->toHtml($source)));
    }

    public function testMediaEmbedsStayUnclaimedWhenOffAndInComments(): void
    {
        $source = "Watch :youtube[dQw4w9WgXcQ].\n";

        $this->assertSame('<p>Watch <span class="ext-youtube">dQw4w9WgXcQ</span>.</p>', trim((new Converter([]))->toHtml($source)));
        $this->assertSame(
            '<p>Watch <span class="ext-youtube">dQw4w9WgXcQ</span>.</p>',
            trim((new Converter(['media_embed_enabled' => true]))->toHtml($source, 'comment')),
        );
    }

    public function testMediaEmbedsStayOutOfPlainText(): void
    {
        $this->assertSame('Watch dQw4w9WgXcQ.', trim((new Converter(['media_embed_enabled' => true]))->toText("Watch :youtube[dQw4w9WgXcQ].\n")));
    }

    public function testHeadingShiftReachesTheEngine(): void
    {
        // carve#6325: the engine shifts levels; ids keep the authored text.
        $html = (new Converter(['heading_shift' => 1]))->toHtml("# Chapter\n\n## Section\n");

        $this->assertStringContainsString('<h2 id="Chapter">Chapter</h2>', $html);
        $this->assertStringContainsString('<h3 id="Section">Section</h3>', $html);
    }

    public function testHeadingShiftAboveSixKeepsTheLevel(): void
    {
        // C2-H-021: a shifted level above 6 is an aria heading, not a clamped h6.
        $html = (new Converter(['heading_shift' => 2]))->toHtml("##### Deep\n");

        $this->assertStringContainsString('aria-level="7"', $html);
    }

    public function testHeadingShiftOutsideTheRangeIsClamped(): void
    {
        $this->assertStringContainsString('<h6', (new Converter(['heading_shift' => 9]))->toHtml("# A\n"));
        $this->assertStringContainsString('<h1', (new Converter(['heading_shift' => -3]))->toHtml("# A\n"));
    }

    public function testHeadingShiftSkipsComments(): void
    {
        $this->assertStringContainsString('<h1', (new Converter(['heading_shift' => 2, 'comment_profile' => 'article']))->toHtml("# A\n", 'comment'));
    }

    public function testPermalinksReachShiftedHeadingsAboveSix(): void
    {
        $html = (new Converter(['heading_shift' => 2, 'permalinks_enabled' => true]))->toHtml("# Top\n\n##### Deep\n");

        $this->assertStringContainsString('<h3 id="Top">Top<span class="permalink-wrapper"><a class="permalink" href="#Top"', $html);
        $this->assertStringContainsString('aria-level="7" id="Deep">Deep<span class="permalink-wrapper"><a class="permalink" href="#Deep"', $html);
    }

    #[DataProvider('frontmatterSources')]
    public function testSiteAbbreviationsKeepTheFrontmatterHidden(string $source): void
    {
        $converter = new Converter(['abbreviations' => 'API: interface']);

        $this->assertSame('<p><abbr title="interface">API</abbr></p>', trim($converter->toHtml($source)));
        $this->assertSame('API (interface)', $converter->toText($source));
    }

    public function testSiteAbbreviationsKeepUnclosedFrontmatterHidden(): void
    {
        $converter = new Converter(['abbreviations' => 'API: interface']);

        foreach (["---\nexcerpt: Hi\n", "---\nexcerpt: Hi", "---\n\nAPI\n"] as $source) {
            $this->assertSame('', $converter->toHtml($source));
            $this->assertSame('', $converter->toText($source));
        }

        // A lone carriage return is text, so this is no opener.
        $this->assertStringContainsString('<abbr', $converter->toHtml("--- API\r"));

        // Exactly at the profile's length limit: the definitions must not count.
        $atLimit = "---\nexcerpt: " . str_repeat('x', 9986) . "\n";
        $this->assertSame(10000, strlen($atLimit));
        $this->assertSame('', $converter->toHtml($atLimit, 'post', 'minimal'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function frontmatterSources(): array
    {
        return [
            'none' => ["API\n"],
            'bare' => ["---\nexcerpt: Hi\n---\n\nAPI\n"],
            'no blank line after it' => ["---json\n{}\n---\nAPI\n"],
            'empty' => ["---\n---\n\nAPI\n"],
            'CRLF' => ["---\r\na: 1\r\n---\r\nAPI\r\n"],
        ];
    }
}
