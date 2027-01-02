<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WpCarve\Converter;
use WpCarve\Includes\IncludePolicy;
use WpCarve\Plugin;
use WpCarve\Settings;

/**
 * Sanitization is unconditional: safeForAuthor always requests a safe render,
 * regardless of author capability or any stored setting. There is no raw-HTML
 * passthrough.
 */
class PluginTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['_wpcarve_test_options'] = [];
        $GLOBALS['_wpcarve_test_caps'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['_wpcarve_test_options'],
            $GLOBALS['_wpcarve_test_caps'],
            $GLOBALS['_wpcarve_test_meta'],
            $GLOBALS['_wpcarve_test_current_post'],
        );
    }

    private function excerptFor(string $source): string
    {
        wpcarve_test_set_post(1, ['post_content' => $source]);
        update_post_meta(1, '_wpcarve_enabled', true);

        $plugin = new Plugin();
        (new ReflectionProperty($plugin, 'converter'))->setValue($plugin, new Converter(Settings::defaults()));

        return $plugin->maybeRenderExcerpt('Core fallback');
    }

    private function excerptWithMeta(array $meta, string $excerpt = 'A short teaser'): string
    {
        wpcarve_test_set_post(1, ['post_content' => "---yaml\n" . ($excerpt === '' ? 'title: T' : "excerpt: $excerpt") . "\n---\n\nThe whole post body."]);
        foreach ($meta as $key => $value) {
            update_post_meta(1, $key, $value);
        }

        $plugin = new Plugin();
        (new ReflectionProperty($plugin, 'converter'))->setValue($plugin, new Converter(Settings::defaults()));

        return $plugin->maybeRenderExcerpt('Core fallback');
    }

    public function testExcerptUsesFrontmatterExcerpt(): void
    {
        $this->assertSame('A short teaser', $this->excerptWithMeta(['_wpcarve_enabled' => true]));
    }

    public function testFrontmatterExcerptKeepsQuotesAndAutolinks(): void
    {
        $this->assertSame(
            'Read https://example.com, he said “hi”.',
            $this->excerptWithMeta(['_wpcarve_enabled' => true], 'Read <https://example.com>, he said "hi".'),
        );
    }

    public function testExcerptIgnoresStaleExcerptMeta(): void
    {
        // Releases before 0.2.1 never cleared _wpcarve_excerpt once the key left the frontmatter.
        $this->assertSame('The whole post body.', $this->excerptWithMeta([
            '_wpcarve_enabled' => true,
            '_wpcarve_excerpt' => 'Old teaser',
        ], ''));
    }

    public function testExcerptIgnoresFrontmatterOfPostOutOfCarveMode(): void
    {
        $this->assertSame('Core fallback', $this->excerptWithMeta(['_wpcarve_excerpt' => 'A short teaser']));
    }

    public function testExcerptIgnoresFrontmatterWhenMappingIsOff(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['frontmatter_meta' => false] + Settings::defaults();

        $this->assertSame('The whole post body.', $this->excerptWithMeta(['_wpcarve_enabled' => true]));
    }

    #[DataProvider('chartTableSources')]
    public function testAChartTableLoadsTheChartLibrary(string $source): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['chart_enabled' => true, 'enable_comments' => false] + Settings::defaults();
        wpcarve_test_set_post(1, ['post_content' => $source]);
        update_post_meta(1, '_wpcarve_enabled', true);
        wpcarve_test_reset_enqueued();

        (new Plugin())->enqueueFrontendAssets();

        $this->assertArrayHasKey('wpcarve-diagram-chart-0', $GLOBALS['wpcarve_test_enqueued']['scripts']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function chartTableSources(): array
    {
        return [
            'lower case' => ["{chart=bar}\n| a | 1 |\n"],
            'the engine reads the name in any case' => ["{Chart=bar}\n| a | 1 |\n"],
        ];
    }

    public function testAChartTableIsOnlyATableWhereNoChartLibraryLoads(): void
    {
        $html = (new Converter(['chart_enabled' => true] + Settings::defaults()))
            ->toHtml("{chart=bar header-rows=1}\n| Quarter | \"North\" |\n| Q1 | 120 |\n^ Sales *now*\n");
        $this->assertSame(1, substr_count($html, 'data-carve-json='));
        $this->assertSame($html, Plugin::keepOnlyTablesOfCharts($html));

        try {
            foreach (['_wpcarve_test_is_archive', '_wpcarve_test_is_feed'] as $view) {
                $GLOBALS[$view] = true;
                $content = Plugin::keepOnlyTablesOfCharts($html);
                $this->assertStringNotContainsString('class="chart"', $content, $view);
                $this->assertStringNotContainsString('data-carve-json', $content, $view);
                $this->assertStringContainsString('<table', $content, $view);
                $this->assertStringContainsString('Sales', $content, $view);
                $foreign = '<figure class="chart-figure"><div class="chart" data-series="1"></div></figure>';
                $this->assertSame($foreign, Plugin::keepOnlyTablesOfCharts($foreign), $view);
                unset($GLOBALS[$view]);
            }
        } finally {
            unset($GLOBALS['_wpcarve_test_is_archive'], $GLOBALS['_wpcarve_test_is_feed']);
        }
    }

    public function testAnIncludeLoadsTheChartLibraryOnlyWhereItExpands(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['chart_enabled' => true, 'enable_comments' => false, 'include_root' => __DIR__] + Settings::defaults();
        wpcarve_test_set_post(1, ['post_content' => '{{ sales.crv }}']);
        update_post_meta(1, '_wpcarve_enabled', true);

        wpcarve_test_reset_enqueued();
        (new Plugin())->enqueueFrontendAssets();
        $this->assertArrayNotHasKey('wpcarve-diagram-chart-0', $GLOBALS['wpcarve_test_enqueued']['scripts']);

        update_post_meta(1, IncludePolicy::TRUST_META, '1');
        (new Plugin())->enqueueFrontendAssets();
        $this->assertArrayHasKey('wpcarve-diagram-chart-0', $GLOBALS['wpcarve_test_enqueued']['scripts']);
    }

    public function testAnIncludeThatNeverExpandsLoadsNoChartLibrary(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['chart_enabled' => true, 'enable_comments' => false, 'include_root' => __DIR__] + Settings::defaults();
        $block = static fn (string $name): string => '<!-- wp:carve/' . $name . ' {"carve":"{{ sales.crv }}"} /-->';
        foreach (['slides' => false, 'markup' => true] as $name => $loads) {
            wpcarve_test_set_post(1, ['post_content' => $block($name)]);
            update_post_meta(1, IncludePolicy::TRUST_META, '1');
            wpcarve_test_reset_enqueued();

            (new Plugin())->enqueueFrontendAssets();

            $this->assertSame($loads, isset($GLOBALS['wpcarve_test_enqueued']['scripts']['wpcarve-diagram-chart-0']), $name);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function diagramScripts(): array
    {
        return $GLOBALS['wpcarve_test_enqueued']['scripts'];
    }

    public function testADiagramShownInFullOnAnArchiveLoadsItsScript(): void
    {
        $settings = ['chart_enabled' => true, 'mermaid_enabled' => true, 'graphviz_enabled' => true, 'enable_comments' => false] + Settings::defaults();
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = $settings;
        $html = '<div class="wpcarve">' . (new Converter($settings))->toHtml("``` chart\n{\"type\":\"bar\"}\n```\n") . '</div>';
        $diagram = '<div class="wpcarve">' . (new Converter($settings))->toHtml("``` mermaid\ngraph TD\n```\n") . '</div>';
        $GLOBALS['_wpcarve_test_is_archive'] = true;
        try {
            wpcarve_test_reset_enqueued(false);
            $plugin = new Plugin();
            $plugin->enqueueFrontendAssets();
            $this->assertSame([], self::diagramScripts());

            $this->assertSame($html, $plugin->loadAssets($html));
            $this->assertSame(['wpcarve-diagram-chart-0', 'wpcarve-diagrams'], array_keys(self::diagramScripts()));
            $this->assertSame(['wpcarve-diagram-chart-0'], self::diagramScripts()['wpcarve-diagrams']['deps']);

            // A library found later still has to run before the shared script.
            $plugin->loadAssets($diagram);
            $this->assertSame(['wpcarve-diagram-chart-0', 'wpcarve-diagram-mermaid-0'], self::diagramScripts()['wpcarve-diagrams']['deps']);
        } finally {
            unset($GLOBALS['_wpcarve_test_is_archive']);
        }
    }

    public function testAChartWhoseAttributesWordPressSortedLoadsItsScript(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['chart_enabled' => true, 'mermaid_enabled' => true, 'enable_comments' => false] + Settings::defaults();
        wpcarve_test_reset_enqueued(false);

        (new Plugin())->loadAssets('<div class="wpcarve"><div aria-label="chart" class="chart" data-carve-json="{}" role="img"></div></div>');
        $this->assertSame(['wpcarve-diagram-chart-0', 'wpcarve-diagrams'], array_keys(self::diagramScripts()));
    }

    public function testNoDiagramScriptLoadsWhereNoDiagramIsShown(): void
    {
        $settings = ['chart_enabled' => true, 'enable_comments' => false] + Settings::defaults();
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = $settings;
        $html = '<div class="wpcarve">' . (new Converter($settings))->toHtml("``` chart\n{\"type\":\"bar\"}\n```\n") . '</div>';
        $table = '<div class="wpcarve">' . (new Converter($settings))->toHtml("{chart=bar header-rows=1}\n| a | b |\n| c | 1 |\n") . '</div>';
        wpcarve_test_reset_enqueued(false);

        (new Plugin())->loadAssets('<div class="wpcarve"><p>A chart.</p></div>');
        $this->assertSame([], self::diagramScripts(), 'prose');
        (new Plugin())->loadAssets('<div class="chart"></div>');
        $this->assertSame([], self::diagramScripts(), 'markup of someone else');
        (new Plugin())->loadAssets('<div class="chart"></div><div class="wpcarve"><p>A chart.</p></div>');
        $this->assertSame([], self::diagramScripts(), 'markup of someone else in front');

        try {
            $GLOBALS['wpcarve_test_doing_filter'] = 'get_the_excerpt';
            (new Plugin())->loadAssets($html);
            $this->assertSame([], self::diagramScripts(), 'excerpt');
            unset($GLOBALS['wpcarve_test_doing_filter']);

            $GLOBALS['_wpcarve_test_is_archive'] = true;
            (new Plugin())->loadAssets(Plugin::keepOnlyTablesOfCharts($table));
            $this->assertSame([], self::diagramScripts(), 'a chart table on an archive');

            $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['chart_enabled' => false] + $settings;
            (new Plugin())->loadAssets($html);
            $this->assertSame([], self::diagramScripts(), 'type off');
        } finally {
            unset($GLOBALS['wpcarve_test_doing_filter'], $GLOBALS['_wpcarve_test_is_archive']);
        }
    }

    public function testADiagramInAnIncludedFileLoadsItsScript(): void
    {
        $settings = ['mermaid_enabled' => true, 'graphviz_enabled' => true, 'vega_enabled' => true, 'render_cache' => false, 'enable_comments' => false, 'include_root' => __DIR__ . '/fixtures/diagrams'] + Settings::defaults();
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = $settings;
        wpcarve_test_set_post(1, ['post_content' => "{{ flow.crv }}\n"]);
        update_post_meta(1, '_wpcarve_enabled', true);
        update_post_meta(1, IncludePolicy::TRUST_META, '1');
        $plugin = new Plugin();
        (new ReflectionProperty($plugin, 'converter'))->setValue($plugin, new Converter($settings));
        wpcarve_test_reset_enqueued(false);

        $plugin->enqueueFrontendAssets();
        $plugin->loadAssets($plugin->maybeRenderPost("{{ flow.crv }}\n"));

        $this->assertSame(['wpcarve-diagram-mermaid-0', 'wpcarve-diagrams'], array_keys(self::diagramScripts()));
    }

    public function testProseThatNamesADiagramTypeLoadsNoLibrary(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['chart_enabled' => true, 'mermaid_enabled' => true, 'enable_comments' => false] + Settings::defaults();
        wpcarve_test_set_post(1, ['post_content' => 'Mermaid and Chart are words.']);
        update_post_meta(1, '_wpcarve_enabled', true);
        wpcarve_test_reset_enqueued();

        (new Plugin())->enqueueFrontendAssets();

        $this->assertArrayNotHasKey('wpcarve-diagrams', $GLOBALS['wpcarve_test_enqueued']['scripts']);
    }

    public function testExcerptOmitsFootnoteDefinition(): void
    {
        $excerpt = $this->excerptFor("Visible text with a note.[^1]\n\n[^1]: Definition must stay out.");

        $this->assertStringContainsString('Visible text with a note.', $excerpt);
        $this->assertStringNotContainsString('Definition must stay out', $excerpt);
    }

    public function testExcerptSeparatesFigureCaptionFromFollowingParagraph(): void
    {
        $excerpt = $this->excerptFor("![Diagram](diagram.png)\n^ A useful caption\n\nFollowing paragraph.");

        $this->assertStringContainsString('A useful caption Following paragraph.', $excerpt);
        $this->assertStringNotContainsString('captionFollowing', $excerpt);
    }

    public function testExcerptSeparatesTableCells(): void
    {
        $excerpt = $this->excerptFor("|= First |= Second |\n| Alpha | Beta |");

        $this->assertMatchesRegularExpression('/First.*Second.*Alpha.*Beta/', $excerpt);
        $this->assertStringNotContainsString('FirstSecond', $excerpt);
        $this->assertStringNotContainsString('AlphaBeta', $excerpt);
    }

    public function testManualExcerptWinsOverBodyAndIsRenderedAsCarve(): void
    {
        wpcarve_test_set_post(1, [
            'post_content' => 'Body that must not replace the excerpt.',
            'post_excerpt' => 'A *manual* excerpt.',
        ]);
        update_post_meta(1, '_wpcarve_enabled', true);

        $plugin = new Plugin();
        (new ReflectionProperty($plugin, 'converter'))->setValue($plugin, new Converter(Settings::defaults()));

        $excerpt = $plugin->maybeRenderExcerpt('A *manual* excerpt.');

        // The hand-written excerpt is Carve as well: it is rendered, not shown
        // with its markers, and the post body never reaches the excerpt.
        $this->assertSame('A manual excerpt.', $excerpt);
        $this->assertStringNotContainsString('Body that must not', $excerpt);
    }

    public function testTheExcerptComesFromThePostTheFilterNames(): void
    {
        $plugin = new Plugin();
        (new ReflectionProperty($plugin, 'converter'))->setValue($plugin, new Converter(Settings::defaults()));
        wpcarve_test_set_post(2, ['post_content' => 'Second body']);
        wpcarve_test_set_post(1, ['post_content' => 'First body']);
        update_post_meta(1, '_wpcarve_enabled', true);
        update_post_meta(2, '_wpcarve_enabled', true);

        $this->assertSame('Second body', $plugin->maybeRenderExcerpt('', get_post(2)));
        $this->assertSame('First body', $plugin->maybeRenderExcerpt(''));
    }

    public function testAnOrdinaryPostKeepsItsManualExcerpt(): void
    {
        $excerpt = str_repeat('word ', 60) . '*last*';
        wpcarve_test_set_post(1, ['post_content' => 'Body', 'post_excerpt' => $excerpt]);

        $this->assertSame($excerpt, (new Plugin())->maybeRenderExcerpt($excerpt, get_post(1)));
    }

    public function testACarvePostRestoresWpautopForTheNextPost(): void
    {
        wpcarve_test_reset_hooks();
        add_filter('the_content', 'wpautop');
        add_filter('the_content', 'shortcode_unautop');
        $GLOBALS['wpcarve_test_doing_filter'] = 'the_content';
        $plugin = new Plugin();
        (new ReflectionProperty($plugin, 'converter'))->setValue($plugin, new Converter(Settings::defaults()));
        wpcarve_test_set_post(1, ['post_content' => 'Body']);
        update_post_meta(1, '_wpcarve_enabled', true);

        try {
            $plugin->maybeRenderPost('Body');
            $this->assertFalse(has_filter('the_content', 'wpautop'));
            $this->assertSame('x', $plugin->restoreWpautop('x'));
            $this->assertSame(['wpautop', 'shortcode_unautop'], array_column(wpcarve_test_callbacks('the_content'), 0));
        } finally {
            unset($GLOBALS['wpcarve_test_doing_filter']);
            wpcarve_test_reset_hooks();
        }
    }

    public function testTexturizeSkipsARenderedPostOnceWithSmartTypographyOff(): void
    {
        wpcarve_test_reset_hooks();
        add_filter('the_content', 'wptexturize');
        $plugin = new Plugin();
        (new ReflectionProperty($plugin, 'converter'))->setValue($plugin, new Converter(Settings::defaults()));
        wpcarve_test_set_post(1, ['post_content' => 'Body']);
        update_post_meta(1, '_wpcarve_enabled', true);

        $plugin->maybeRenderPost('Body');
        $this->assertSame(['pre'], apply_filters('no_texturize_tags', ['pre']));

        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['smart_typography' => false];
        $plugin->maybeRenderPost('Body');
        $this->assertSame(['pre', 'div'], apply_filters('no_texturize_tags', ['pre']));
        $this->assertSame(['pre'], apply_filters('no_texturize_tags', ['pre']));

        wpcarve_test_set_post(1, ['post_content' => "---\ntitle: T\n---\n"]);
        $this->assertSame('', $plugin->maybeRenderPost(''));
        $this->assertSame(['pre'], apply_filters('no_texturize_tags', ['pre']));
        wpcarve_test_reset_hooks();
    }

    public function testDisabledPostTypeShortCircuitsRendering(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['enable_pages' => false];
        wpcarve_test_set_post(1, [
            'post_content' => 'Body that must not replace the excerpt.',
            'post_type' => 'page',
        ]);
        update_post_meta(1, '_wpcarve_enabled', true);

        $this->assertSame('Core fallback', (new Plugin())->maybeRenderExcerpt('Core fallback'));
    }

    public function testExcludeShortcodeFromTexturize(): void
    {
        $plugin = new Plugin();
        $this->assertSame(['wpvideo', 'carve'], $plugin->excludeShortcodeFromTexturize(['wpvideo']));
    }

    public function testRestoreShortcodeSourceStraightensFenceLineQuotes(): void
    {
        // wptexturize output for `::: tab "Overview"` inside [carve]…[/carve]:
        // wpautop tags plus curled quotes (literal or entity-encoded).
        $texturized = "<p>::: tab &#8220;Overview&#8221;<br />\nBody.<br />\n:::</p>";

        $this->assertSame(
            "::: tab \"Overview\"\nBody.\n:::",
            Plugin::restoreShortcodeSource($texturized),
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function autopSourceProvider(): array
    {
        // Real output of WordPress for the source next to it.
        return [
            'inline tag in a code sample' => ["<p>```html<br />\n<em>Hello</em><br />\n```</p>\n", "```html\n<em>Hello</em>\n```"],
            'block tag in a code sample' => ["<p>```html</p>\n<div>x</div>\n<p>```</p>\n", "```html\n<div>x</div>\n```"],
            'paragraphs' => ["<p>one</p>\n<p>two</p>\n", "one\n\ntwo"],
            'paragraph blocks' => ["</p>\n\n\n<p class=\"wp-block-paragraph\">*a*<br>b</p>\n\n<h2 class=\"wp-block-heading\">T</h2>\n\n<p class=\"wp-block-paragraph\">c</p>\n<p>", "*a*\nb\n\nT\n\nc"],
            'indented text after a code block' => ['- a&#10;&#10;  ```&#10;  x&#10;  ```&#10;&#10;  b', "- a\n\n  ```\n  x\n  ```\n\n  b"],
            'indented text after a tag' => ["- a\n\n  ```\n  x\n  ```\n<!-- c -->\n  b", "- a\n\n  ```\n  x\n  ```\n\n  b"],
            'link of an embed' => ['a <a href="https://e.test">https://e.test</a>', 'a https://e.test'],
            'protected source' => ['&#10;`&lt;p&gt;`&#10;&#10;&#10;```&#10;&lt;br&gt;&#10;```&#10;', "`<p>`\n\n\n```\n<br>\n```"],
            'escaped tag' => ['<p>`&lt;b&gt;`</p>', '`<b>`'],
        ];
    }

    #[DataProvider('autopSourceProvider')]
    public function testRestoreShortcodeSourceRemovesOnlyWhatWpautopWrote(string $content, string $source): void
    {
        $this->assertSame($source, Plugin::restoreShortcodeSource($content));
    }

    public function testRestoreShortcodeSourceKeepsProseQuotesCurly(): void
    {
        // Typographic quotes OUTSIDE a fence line are the author's prose;
        // only ::: opener/closer lines are straightened.
        $in = "::: note \u{201C}T\u{201D}\nShe said \u{201C}hi\u{201D}.\n:::";

        $this->assertSame(
            "::: note \"T\"\nShe said \u{201C}hi\u{201D}.\n:::",
            Plugin::restoreShortcodeSource($in),
        );
    }

    public function testRestoreShortcodeSourceLeavesCodeBlocksVerbatim(): void
    {
        // A code sample documenting a curly-quoted fence line stays verbatim.
        $in = "```\n::: note \u{201C}T\u{201D}\n```\n::: tab \u{201C}Overview\u{201D}\nBody.\n:::";

        $this->assertSame(
            "```\n::: note \u{201C}T\u{201D}\n```\n::: tab \"Overview\"\nBody.\n:::",
            Plugin::restoreShortcodeSource($in),
        );
    }

    public function testCarveFromBlocksParsesWellFormedBlock(): void
    {
        $content = '<!-- wp:carve/markup {"carve":"# Hi\\n\\nBody text."} /-->';

        $this->assertSame("# Hi\n\nBody text.", Plugin::carveFromBlocks($content));
    }

    public function testCarveFromBlocksSalvagesMalformedComment(): void
    {
        // An unescaped --> inside the attribute JSON ends the HTML comment
        // early; the block parser sees freeform text, but the JSON string is
        // intact and must be salvaged - raw block markup must never leak.
        $content = '<!-- wp:carve/markup {"carve":"Arrow demo\\n\\n``` mermaid\\nA --> B\\n```\\nEnd."} /-->';

        $carve = Plugin::carveFromBlocks($content);
        $this->assertStringContainsString('Arrow demo', $carve);
        $this->assertStringContainsString('End.', $carve);
        $this->assertStringNotContainsString('wp:carve', $carve);
    }

    public function testTrustedAuthorIsStillSafe(): void
    {
        $GLOBALS['_wpcarve_test_caps'][9] = ['unfiltered_html' => true];

        // Even an unfiltered_html author gets a sanitized render.
        $this->assertTrue(Plugin::safeForAuthor(9));
    }

    public function testUntrustedAuthorIsSafe(): void
    {
        $this->assertTrue(Plugin::safeForAuthor(7));
    }

    public function testUnknownAuthorIsSafe(): void
    {
        $this->assertTrue(Plugin::safeForAuthor(0));
    }

    public function testStoredSettingCannotDisableSafety(): void
    {
        // A legacy/tampered option value never lifts sanitization.
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['safe_mode' => false];
        $GLOBALS['_wpcarve_test_caps'][9] = ['unfiltered_html' => true];

        $this->assertTrue(Plugin::safeForAuthor(9));
    }

    public function testOembedBridgeEmbedsTheInlineFormAndTheLeafExtensionLine(): void
    {
        $plugin = new Plugin();
        $html = '<p><span class="ext-youtube">abc_1</span></p>' . "\n"
            . '<div class="ext-vimeo" title="T">76979871</div>' . "\n"
            . '<div id="intro" class="ext-youtube wide">xyz</div>';

        $this->assertSame(
            '<div class="wpcarve-oembed"><iframe src="https://www.youtube.com/watch?v=abc_1"></iframe></div>' . "\n"
            . '<div class="wpcarve-oembed"><iframe src="https://vimeo.com/76979871"></iframe></div>' . "\n"
            . '<div class="wpcarve-oembed"><iframe src="https://www.youtube.com/watch?v=xyz"></iframe></div>',
            $plugin->oembedBridge($html),
        );
    }

    public function testOembedBridgeWritesALinkInAFeed(): void
    {
        $this->assertSame(
            '<p><a href="https://www.youtube.com/watch?v=abc_1">https://www.youtube.com/watch?v=abc_1</a></p>',
            (new Plugin())->oembedBridge('<div class="ext-youtube">abc_1</div>', '', 'feed'),
        );
    }

    /**
     * @param string $source
     * @param string $expected
     */
    #[DataProvider('documentsWithTags')]
    public function testACarveDocumentLeavesTheSourceInAShortcodeToWordPress(string $source, string $expected): void
    {
        $this->assertSame($expected, trim((new Converter(Settings::defaults()))->toStoredHtml($source)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function documentsWithTags(): iterable
    {
        yield 'blocks' => ["*a*\n\n[carve]\n= T\n\nA *b* <i>\n[/carve]\n", "<p><strong>a</strong></p>\n<p>[carve]\n= T\n\nA *b* &lt;i&gt;\n[/carve]</p>"];
        yield 'a slash after the tag' => ["[carve]*b*[/carve] and/ or\n", '<p>[carve]*b*[/carve] and/ or</p>'];
        yield 'a closing tag as the writers escape it' => ["[carve]*b*[\\/carve]\n", '<p>[carve]*b*[/carve]</p>'];
        yield 'source that opens a comment' => ["[carve]x %% y[/carve] z\n", '<p>[carve]x %% y[/carve] z</p>'];
        yield 'inside a comment' => ["A {% secret [carve]x[/carve] hidden %} b\n", '<p>A  b</p>'];
        yield 'a whole link' => ["[[carve]*b*[/carve]](/x)\n", '<p><a href="/x">[carve]*b*[/carve]</a></p>'];
        yield 'an attribute' => ["[l](/[carve]\" onclick=\"x[/carve])\n", '<p><a href="/[carve]&quot; onclick=&quot;x[/carve]">l</a></p>'];
        yield 'an escaped shortcode' => ["[[carve]*b*[/carve]]\n", '<p>[[carve]<strong>b</strong>[/carve]]</p>'];
        yield 'a tag in front matter' => ["---\ntitle: Use [carve]\n---\n\nA\n\n[carve]*x*[/carve]\n", "<p>A</p>\n<p>[carve]*x*[/carve]</p>"];
        yield 'a tag in a line comment' => ["%% see [carve]\n\nA\n\n[carve]*x*[/carve]\n", "<p>A</p>\n<p>[carve]*x*[/carve]</p>"];
        yield 'a tag in an inline comment' => ["A{% secret [carve] %}\n\nB [carve]*x*[/carve]\n", "<p>A</p>\n<p>B [carve]*x*[/carve]</p>"];
        yield 'a tag that is a link' => ["[carve](/x) *a* [carve]*x*[/carve]\n", '<p><a href="/x">carve</a> <strong>a</strong> [carve]*x*[/carve]</p>'];
        yield 'an escaped tag' => ["\\[carve] *a* [carve]*x*[/carve]\n", '<p>[carve] <strong>a</strong> [carve]*x*[/carve]</p>'];
        yield 'a tag that defines a link' => ["[carve]: /x\n\n*a* [carve]*x*[/carve]\n", '<p><strong>a</strong> [carve]*x*[/carve]</p>'];
        yield 'a tag after source that hides it' => ["[carve]{% a[/carve] [carve]*x*[/carve] %}\n", '<p>[carve]{% a[/carve] [carve]*x*[/carve] %}</p>'];
        yield 'a tag named in code' => ["`[carve]` *a*\n\n%% secret\n\n[carve]*x*[/carve]\n", "<p><code>[carve]</code> <strong>a</strong></p>\n<p>[carve]*x*[/carve]</p>"];
        yield 'a shortcode in a code block' => ["```\n[carve]*x*[/carve]\n```\n\n[carve]*y*[/carve]\n", "<pre><code>[carve]*x*[/carve]\n</code></pre>\n<p>[carve]*y*[/carve]</p>"];
        yield 'a shortcode in a code span' => ["`[carve]*x*[/carve]` [carve]*y*[/carve]\n", '<p><code>[carve]*x*[/carve]</code> [carve]*y*[/carve]</p>'];
        yield 'entities in the source' => ["[carve]`&lt; &#10;` & b[/carve]\n", '<p>[carve]`&amp;lt; &amp;#10;` &amp; b[/carve]</p>'];
        yield 'a heading' => ["= P [carve]*5*[/carve]\n", '<h1 id="P-carve-5-carve">P [carve]*5*[/carve]</h1>'];
        yield 'an unpaired tag' => ["[carve] *x*\n", '<p>[carve] <strong>x</strong></p>'];
    }

    public function testTheShortcodeOfACarveDocumentGetsItsSourceAsWritten(): void
    {
        $source = "```\n&lt;em&gt; &#10; &amp; <b>\n```";
        $html = (new Converter(Settings::defaults()))->toStoredHtml("[carve]\n{$source}\n[/carve]");

        $this->assertSame($source, Plugin::restoreShortcodeSource(substr($html, strlen('<p>[carve]'), -strlen('[/carve]</p>'))));
    }

    public function testTheExcerptOfACarveDocumentHasNoShortcodeTags(): void
    {
        $this->assertSame('T A b', $this->excerptFor("[carve]\n\n= T\n\nA *b*\n\n[/carve]\n"));
        $this->assertSame('A b', $this->excerptFor("A {% secret [carve] %}\n\n[carve]*b*[/carve]\n"));
        $this->assertSame('b carve', $this->excerptFor("[carve]*b*[\\/carve] [carve](https://example.org)\n"));
    }
}
