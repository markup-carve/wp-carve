<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WpCarve\Converter;
use WpCarve\Extensions;
use WpCarve\Ingest\Importer;
use WpCarve\Ingest\ImporterUnavailable;
use WpCarve\Ingest\PasteController;
use WpCarve\Settings;

/**
 * Settings that map onto carve-php 0.2 engine options and extensions.
 */
class EngineWiringTest extends TestCase
{
    /**
     * @var string
     */
    private const CHART_TABLE = "{#sales chart=bar header-rows=1}\n| Quarter | North |\n| Q1 | 120 |\n| Q2 | 135 |\n^ Sales\n";

    public function testCodeGroupRendersTabPanels(): void
    {
        $html = (new Converter(Settings::defaults()))->toHtml("::: code-group\n```php\n\$a = 1;\n```\n\n```js\nconst a = 1;\n```\n:::\n");

        $this->assertStringContainsString('<div class="code-group"', $html);
        $this->assertStringContainsString('class="code-group-label">php</label>', $html);
    }

    public function testSemanticSpansRenderTheirElements(): void
    {
        $html = (new Converter(Settings::defaults()))->toHtml("Press [Ctrl]{kbd} to see [out]{samp}.\n");

        $this->assertStringContainsString('<kbd>Ctrl</kbd>', $html);
        $this->assertStringContainsString('<samp>out</samp>', $html);
    }

    public function testAnExtensionTurnedOffByNameRendersItsFallback(): void
    {
        $settings = Settings::defaults();
        $settings[Extensions::settingKey('codeGroup')] = false;

        $html = (new Converter($settings))->toHtml("::: code-group\n```php\nx\n```\n:::\n");

        $this->assertStringNotContainsString('code-group-label', $html);
    }

    public function testATableWithAChartAttributeDrawsAChart(): void
    {
        $settings = ['chart_enabled' => true] + Settings::defaults();

        $html = (new Converter($settings))->toHtml(self::CHART_TABLE);

        $this->assertStringContainsString('<figure id="sales" class="chart-figure">', $html);
        $this->assertStringContainsString('<figcaption>Sales</figcaption>', $html);
        $this->assertMatchesRegularExpression('/<div class="chart" role="img" aria-label="Sales" data-carve-json="\{[^"]*North[^"]*\}"><\/div>/', $html);
        $this->assertStringNotContainsString('<script', $html);
        // The table is the data of the chart, so it is written once.
        $this->assertSame(1, substr_count($html, '<table'));
        $this->assertStringNotContainsString('wpcarve-chart-data', $html);
    }

    public function testAnEntityInAChartLabelKeepsTheChartDataValid(): void
    {
        $html = (new Converter(['chart_enabled' => true] + Settings::defaults()))
            ->toHtml("{chart=pie header-rows=1}\n| Sign | Uses |\n| `&quot;` | 3 |\n| b | 4 |\n");

        $this->assertSame(1, preg_match('/data-carve-json="([^"]*)"/', $html, $match));
        $config = json_decode(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        $this->assertSame(['&quot;', 'b'], $config['data']['labels'] ?? null);
    }

    public function testALargeChartTableKeepsThePost(): void
    {
        $rows = '';
        for ($i = 0; $i < 1100; $i++) {
            $rows .= '| ' . str_repeat('a', 1000) . ' | ' . $i . " |\n";
        }

        $html = (new Converter(['chart_enabled' => true] + Settings::defaults()))->toHtml("Before\n\n{chart=bar header-rows=1}\n| Name | Count |\n" . $rows . "\nAfter\n");

        $this->assertStringContainsString('Before', $html);
        $this->assertStringContainsString('After', $html);
        $this->assertStringContainsString('data-carve-json=', $html);
    }

    public function testAChartTableStaysATableWhereNoChartIsDrawn(): void
    {
        $chart = ['chart_enabled' => true] + Settings::defaults();
        $renders = [
            'Chart.js off' => [Settings::defaults(), 'post'],
            'extension off' => [[Extensions::settingKey('tableChart') => false] + $chart, 'post'],
            'feed' => [$chart, 'feed'],
            'editor' => [$chart, 'editor'],
        ];
        foreach ($renders as $label => [$settings, $context]) {
            $html = (new Converter($settings))->toHtml(self::CHART_TABLE, $context);

            $this->assertStringContainsString('<table', $html, $label);
            $this->assertStringNotContainsString('class="chart', $html, $label);
            $this->assertStringNotContainsString('datasets', $html, $label);
        }
    }

    public function testAChartFenceKeepsItsDataTableBesideAChartTable(): void
    {
        $fence = "``` chart\n{\"type\":\"bar\",\"data\":{\"labels\":[\"A\"],\"datasets\":[{\"label\":\"S\",\"data\":[1]}]}}\n```\n";

        $html = (new Converter(['chart_enabled' => true] + Settings::defaults()))->toHtml(self::CHART_TABLE . "\n" . $fence);

        $this->assertSame(2, substr_count($html, 'data-carve-json='));
        $this->assertSame(1, substr_count($html, 'wpcarve-chart-data'));
    }

    public function testThePreviewDrawsChartTablesOnlyWithChartJs(): void
    {
        $this->assertNotContains('tableChart', Extensions::enabled(Settings::defaults()));
        $this->assertContains('tableChart', Extensions::enabled(['chart_enabled' => true] + Settings::defaults()));
    }

    public function testEveryCatalogEntryHasADefaultOnSetting(): void
    {
        $defaults = Settings::defaults();
        foreach (array_keys(Extensions::CATALOG) as $name) {
            $this->assertTrue($defaults[Extensions::settingKey($name)], $name);
        }
        $this->assertSame('extension_code_group', Extensions::settingKey('codeGroup'));
    }

    public function testSoftBreakSettingReachesTheEngine(): void
    {
        $settings = Settings::defaults();
        $settings['post_soft_break'] = 'br';

        $html = (new Converter($settings))->toHtml("one\ntwo\n");

        $this->assertStringContainsString("one<br>\ntwo", $html);
    }

    public function testTabNormalizationUsesTheConfiguredWidth(): void
    {
        $settings = Settings::defaults();
        $settings['normalize_tabs'] = true;
        $settings['tab_width'] = 4;

        $html = (new Converter($settings))->toHtml("```\n\tx\n```\n");

        $this->assertStringContainsString("<code>    x\n", $html);
    }

    public function testDefaultSettingsKeepSmartTypography(): void
    {
        $html = (new Converter(Settings::defaults()))->toHtml("It's \"quoted\" -- 1...2\n");

        $this->assertStringContainsString('It’s “quoted” – 1…2', $html);
    }

    public function testCommentsKeepSmartTypography(): void
    {
        $html = (new Converter(Settings::defaults()))->toHtml("It's \"quoted\"\n", 'comment');

        $this->assertStringContainsString('It’s “quoted”', $html);
    }

    public function testSmartTypographyCanBeTurnedOff(): void
    {
        $settings = Settings::defaults();
        $settings['smart_typography'] = false;
        $settings['smart_quotes'] = true;
        $settings['smart_quotes_locale'] = 'de';

        $html = (new Converter($settings))->toHtml("It's \"quoted\" -- 1...2\n");

        $this->assertStringContainsString('It\'s "quoted" -- 1...2', $html);
    }

    public function testSmartQuoteLocaleReachesTheEngine(): void
    {
        $settings = Settings::defaults();
        $settings['post_profile'] = 'full';
        $settings['smart_quotes'] = true;
        $settings['smart_quotes_locale'] = 'de';

        $html = (new Converter($settings))->toHtml("He said \"hi\".\n");

        $this->assertStringContainsString('„hi“', $html);
    }

    public function testSmartQuoteLocaleReachesTheArticleProfile(): void
    {
        $settings = Settings::defaults();
        $settings['post_profile'] = 'article';
        $settings['smart_quotes'] = true;
        $settings['smart_quotes_locale'] = 'de';

        $html = (new Converter($settings))->toHtml("He said \"hi\".\n");

        $this->assertStringContainsString('„hi“', $html);
    }

    public function testExcerptsUseThePlainWriter(): void
    {
        $text = (new Converter(Settings::defaults()))->toText("= Title\n\nSome *bold* text.\n\n- a\n- b\n");

        $this->assertSame("Title\n\nSome bold text.\n\n- a\n- b", $text);
    }

    public function testServerRefusesBbcodeAndPointsAtTheBrowser(): void
    {
        $request = new WP_REST_Request('POST', '/carve/v1/ingest');
        $request->set_param('source', '[b]bold[/b]');
        $request->set_param('from', 'auto');

        $response = (new PasteController())->ingest($request);

        $this->assertSame(422, $response->get_status());
        $this->assertSame('bbcode', $response->get_data()['from']);
        $this->assertTrue($response->get_data()['browser']);
    }

    public function testServerImportsMarkdownAndDjot(): void
    {
        $this->assertStringContainsString('*bold*', Importer::import('markdown', "Some **bold** text.\n")['value']);
        $this->assertStringContainsString('*strong*', Importer::import('djot', "Some *strong* text.\n")['value']);
    }

    public function testImporterNamesTheBrowserPathForBbcode(): void
    {
        $this->expectException(ImporterUnavailable::class);
        $this->expectExceptionMessage('BBCode is converted in the block editor');

        Importer::import('bbcode', '[b]x[/b]');
    }
}
