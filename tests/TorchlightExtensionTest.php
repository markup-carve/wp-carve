<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpCarve\Converter;
use WpCarve\Extension\TorchlightExtension;

class TorchlightExtensionTest extends TestCase
{
    private function render(string $carve, string $theme, string $dark = ''): string
    {
        return (new Converter([
            'torchlight_enabled' => true,
            'torchlight_theme' => $theme,
            'torchlight_theme_dark' => $dark,
        ]))->toHtml($carve);
    }

    public function testHighlightReturnsThemedHtmlForOneBlock(): void
    {
        $html = (new TorchlightExtension(theme: 'github-light'))->highlight("echo 1;\n", 'php', ['class' => 'sample', 'data-line-start' => '3']);

        $this->assertNotNull($html);
        $this->assertStringStartsWith('<pre', $html);
        $this->assertStringContainsString('sample', $html);
        $this->assertStringContainsString('data-lang="php"', $html);
        $this->assertStringContainsString('data-line-start="3"', $html);
    }

    public function testAFenceKeepsItsOtherAttributes(): void
    {
        $html = $this->render("{#sample .wide style=\"color:red\" tabindex=0 lang=en title=T data-x=1}\n``` php\nx\n```\n", 'github-light');

        $this->assertStringStartsWith('<pre id="sample" style="color:red" tabindex="0" lang="en" class="wide" data-title="T" data-lang="php" data-x="1">', $html);
    }

    public function testACaptionedFenceKeepsItsAttributesOnTheFigureOnly(): void
    {
        $html = $this->render("{#sample tabindex=0}\n``` php\nx\n```\n^ Caption\n", 'github-light');

        $this->assertStringStartsWith('<figure id="sample" tabindex="0">', $html);
        $this->assertSame(1, substr_count($html, ' id='));
        $this->assertSame(1, substr_count($html, ' tabindex='));
    }

    public function testCodeLineOptionsHighlightTheRequestedRows(): void
    {
        foreach ([false, true] as $captioned) {
            $source = "{.line-numbers data-line-start=42 data-highlight=1,3-5}\n```php \"src/app.php\"\na();\nb();\nc();\nd();\ne();\n```\n";
            if ($captioned) {
                $source .= "^ Listing #: sample\n";
            }
            $html = $this->render($source, 'github-light');
            $this->assertSame(4, substr_count($html, 'line-highlight'), $html);
            $this->assertStringContainsString('data-highlight="1,3-5"', $html);
            $this->assertStringContainsString('data-line-start="42"', $html);
        }
    }

    public function testInvalidLineOptionsDoNotHighlightOrChangeTheStart(): void
    {
        $html = (string)(new TorchlightExtension(theme: 'github-light'))->highlight("a();\nb();\n", 'php', [
            'class' => 'line-numbers',
            'data-line-start' => 'auto',
            'data-highlight' => '1,b',
        ]);
        $this->assertStringNotContainsString('line-highlight', $html);
        $this->assertStringContainsString('class="line-number">1</span>', $html);
    }

    public function testHighlightStripsAndRestoresDiffMarkers(): void
    {
        $html = (string)(new TorchlightExtension(theme: 'github-light'))->highlight("- old();\n+ fresh();\n", 'php', [], true);

        $this->assertStringContainsString('has-diff', $html);
        $this->assertStringContainsString('<span class="diff-marker">+</span>', $html);
    }

    public function testTheZeroTwoCarveGrammarHighlightsACarveFence(): void
    {
        // carve-grammars next2 ships the 0.2 grammar as textmate/carve.tmLanguage.json.
        $html = (string)(new TorchlightExtension(theme: 'github-light'))->highlight("= Title\n\nSome *strong* text.\n", 'carve');

        $this->assertStringContainsString('<span class="token"', $html);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function diffFenceShapeProvider(): array
    {
        $body = "``` php\n- old();\n+ fresh();\n```\n";

        return [
            'pre class' => ["{.diff}\n" . $body, true],
            'captioned figure class' => ["{#lst-a .diff}\n" . $body . "^ Listing #: x\n", true],
            'captioned diffs' => ["{.diffs}\n" . $body . "^ x\n", false],
            'captioned side-diff' => ["{.side-diff}\n" . $body . "^ x\n", false],
            'pre side-diff' => ["{.side-diff}\n" . $body, false],
            'captioned without class' => [$body . "^ x\n", false],
        ];
    }

    #[DataProvider('diffFenceShapeProvider')]
    public function testDiffMarkersAreStrippedForBothFenceShapes(string $carve, bool $isDiff): void
    {
        $html = $this->render($carve, 'github-light');

        $this->assertSame($isDiff, str_contains($html, 'has-diff'), $html);
        $this->assertSame($isDiff, str_contains($html, '<span class="diff-marker">+</span>'), $html);
    }

    public function testCarveOverlayUsesDarkPaletteOnDarkBaseTheme(): void
    {
        $html = $this->render("```carve\n*bold*\n```", 'github-dark');

        // GitHub-dark accents, not the light palette (which is unreadable on
        // the #24292e background - the exact mix that shipped once).
        $this->assertStringContainsString('#ffab70', $html);
        $this->assertStringNotContainsString('#953800', $html);
    }

    public function testCarveOverlayUsesLightPaletteOnLightBaseTheme(): void
    {
        $html = $this->render("```carve\n*bold*\n```", 'github-light');

        $this->assertStringContainsString('#953800', $html);
        $this->assertStringNotContainsString('#ffab70', $html);
    }

    public function testClosingDelimiterKeepsItsColor(): void
    {
        // phiki recovers capture offsets with a first-occurrence search, so a
        // closing delimiter identical to the opening one lost its scope (and
        // color) - scripts/patch-phiki-offsets.php fixes the vendored copy.
        $html = $this->render("```carve\n*bold*\n```", 'github-light');

        $spans = substr_count($html, '>*</span>');
        $this->assertSame(2, $spans, 'both asterisks must be their own styled token');
        $this->assertSame(3, substr_count($html, '#953800'), 'opening delimiter, content, and closing delimiter each carry the bold hue');
    }

    public function testUnderlineContentIsStyled(): void
    {
        // The overlay previously styled markup.underline.carve while the
        // grammar emits markup.underline.text.carve - content lost its color.
        $html = $this->render("```carve\n{_under_}\n```", 'github-light');

        $this->assertStringContainsString('#0a6c74', $html);
    }

    public function testDualThemeEmitsDarkVariables(): void
    {
        $html = $this->render("```carve\n*bold*\n```", 'github-light', 'github-dark');

        $this->assertStringContainsString('phiki-themes', $html);
        $this->assertStringContainsString('--phiki-dark-color: #ffab70', $html);
        $this->assertStringContainsString('#953800', $html);
        // Well-formed style attributes: no glued variable pairs, no doubled
        // semicolons (wp_kses drops mangled attribute runs wholesale).
        $this->assertDoesNotMatchRegularExpression('/#[0-9a-fA-F]{3,8}--/', $html);
        $this->assertStringNotContainsString(';;', $html);
    }

    public function testDefaultThemesUseSharedCarveMarkerColors(): void
    {
        $html = $this->render("````carve\n:: Term\n: Description\n\n- [x] Done\n\n```php\n<?php echo 1;\n```\n````", 'github-light', 'github-dark');

        $this->assertStringContainsString('#735c0f', $html);
        $this->assertStringContainsString('--phiki-dark-color: #f2cc60', $html);
        $this->assertStringContainsString('style="color: #6f42c1;--phiki-dark-color: #d2a8ff;">::</span>', $html);
    }

    public function testSingleThemeStaysSingle(): void
    {
        $html = $this->render("```carve\n*bold*\n```", 'github-light');

        $this->assertStringNotContainsString('phiki-themes', $html);
        $this->assertStringNotContainsString('--phiki-dark-color', $html);
    }

    public function testCsvFenceScopesTheSeparator(): void
    {
        $html = $this->render("```csv\nname,qty\n\"a, b\",2\n```", 'github-light');

        $this->assertSame(2, substr_count($html, '<span class="token" style="color: #d73a49;">,</span>'), 'each separator is its own operator-colored token');
        $this->assertStringContainsString('<span class="token" style="color: #032f62;">&quot;a, b&quot;</span>', $html, 'a quoted field keeps its comma');
    }

    public function testTsvFenceScopesTheSeparator(): void
    {
        $html = $this->render("```tsv\nname\tqty\n```", 'github-light');

        $this->assertStringContainsString("<span class=\"token\" style=\"color: #d73a49;\">\t</span>", $html, 'the tab separator is its own operator-colored token');
    }

    public function testCsvFenceInsideCarveFenceIsHighlighted(): void
    {
        $html = $this->render("````carve\n```csv\nname,qty\n```\n````", 'github-light');

        $this->assertStringContainsString('<span class="token" style="color: #d73a49;">,</span>', $html);
    }

    public function testAdjacentFencesInASectionKeepTheirCodeLinesUnindented(): void
    {
        $html = $this->render("## Usage\n\n```php\n\$x = 1;\n```\n\n```php\n\$y = 2;\nif (\$a) {}\n```\n", 'github-light');

        $this->assertStringNotContainsString('</pre><pre', $html, 'each highlighted block starts on its own line');
        $this->assertDoesNotMatchRegularExpression('/^ +<\/span><\/div>/m', $html, 'no code line carries the section indentation');
    }
}
