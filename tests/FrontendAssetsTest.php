<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WpCarve\Blocks\CarveBlock;
use WpCarve\Blocks\SlidesBlock;
use WpCarve\Converter;
use WpCarve\Includes\IncludePolicy;
use WpCarve\Plugin;
use WpCarve\Settings;

/**
 * Which scripts and styles each kind of page loads for the Carve markup it shows.
 */
class FrontendAssetsTest extends TestCase
{
    private const CODE = ['wpcarve-code'];

    private const MATH = ['wpcarve-katex', 'wpcarve-katex-auto'];

    private Plugin $plugin;

    /**
     * @var array<string, mixed>
     */
    private array $settings;

    protected function setUp(): void
    {
        wpcarve_test_reset_hooks();
        wpcarve_test_reset_enqueued(false);
        $this->settings = ['permalinks_enabled' => true, 'mermaid_enabled' => true, 'chart_enabled' => true, 'render_cache' => false, 'include_root' => __DIR__ . '/fixtures/assets'] + Settings::defaults();
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = $this->settings;
        $this->plugin = new Plugin();
        (new ReflectionProperty($this->plugin, 'converter'))->setValue($this->plugin, new Converter($this->settings));
        $this->plugin->registerAssets();
    }

    protected function tearDown(): void
    {
        wpcarve_test_reset_hooks();
        foreach (['_wpcarve_test_is_archive', '_wpcarve_test_is_feed', 'wpcarve_test_doing_filter', 'wpcarve_test_is_admin', '_wpcarve_test_options', '_wpcarve_test_meta', '_wpcarve_test_posts'] as $key) {
            unset($GLOBALS[$key]);
        }
    }

    /**
     * @return list<string>
     */
    private static function scripts(): array
    {
        return array_keys($GLOBALS['wpcarve_test_enqueued']['scripts']);
    }

    /**
     * @return list<string>
     */
    private static function styles(): array
    {
        return array_keys($GLOBALS['wpcarve_test_enqueued']['styles'] ?? []);
    }

    private function block(string $source): string
    {
        $html = (new CarveBlock(new Converter($this->settings)))->render(['carve' => $source]);

        return (string)apply_filters('render_block_carve/markup', $html, [], null);
    }

    /**
     * @return array<string, array{string, list<string>, list<string>}>
     */
    public static function sources(): array
    {
        return [
            'prose' => ["Text with a \$ sign and `code`.\n", [], ['wpcarve']],
            'code' => ["``` php\n\$a = 1;\n```\n", self::CODE, ['wpcarve']],
            'code with line numbers' => ["{.line-numbers}\n```\na\n```\n^ Caption\n", self::CODE, ['wpcarve']],
            'inline math' => ["A \$`x^2` here.\n", self::MATH, ['wpcarve', 'wpcarve-katex']],
            'display math' => ["\$\$`x^2`\n", self::MATH, ['wpcarve', 'wpcarve-katex']],
            'a heading' => ["# Title\n", ['wpcarve-permalink'], ['wpcarve']],
            'markers in a code sample' => ["``` text\nA \$`x^2` here.\n# Title\n```\n", self::CODE, ['wpcarve']],
        ];
    }

    /**
     * @param list<string> $scripts
     * @param list<string> $styles
     */
    #[DataProvider('sources')]
    public function testAnArchiveOrSearchResultLoadsWhatItsPostsShow(string $source, array $scripts, array $styles): void
    {
        $GLOBALS['_wpcarve_test_is_archive'] = true;
        $this->plugin->enqueueFrontendAssets();
        $html = '<div class="wpcarve">' . (new Converter($this->settings))->toHtml($source) . '</div>';

        $this->assertSame($html, apply_filters('the_content', $html));

        $this->assertSame($scripts, self::scripts());
        $this->assertSame($styles, self::styles());
    }

    /**
     * @param list<string> $scripts
     * @param list<string> $styles
     */
    #[DataProvider('sources')]
    public function testASinglePostLoadsWhatItShows(string $source, array $scripts, array $styles): void
    {
        wpcarve_test_set_post(1, ['post_content' => $source]);
        update_post_meta(1, '_wpcarve_enabled', true);

        $this->plugin->enqueueFrontendAssets();
        apply_filters('the_content', $this->plugin->maybeRenderPost($source));

        $this->assertSame($scripts, self::scripts());
        $this->assertSame($styles, self::styles());
    }

    /**
     * @param list<string> $scripts
     * @param list<string> $styles
     */
    #[DataProvider('sources')]
    public function testABlockInAWidgetAreaOrTemplateLoadsWhatItShows(string $source, array $scripts, array $styles): void
    {
        foreach ([false, true] as $archive) {
            wpcarve_test_reset_enqueued(false);
            $this->setUp();
            $GLOBALS['_wpcarve_test_is_archive'] = $archive;

            $this->block($source);

            $this->assertSame($scripts, self::scripts());
            $this->assertSame($styles, self::styles());
        }
    }

    public function testAShortcodeOutsideThePostLoadsWhatItShows(): void
    {
        $html = $this->plugin->renderShortcode([], "A \$`x` here.\n\n```\na\n```");

        $this->assertSame($html, apply_filters('do_shortcode_tag', $html, 'carve', [], []));
        $this->assertSame([...self::CODE, ...self::MATH], self::scripts());
        $this->assertSame(['wpcarve', 'wpcarve-katex'], self::styles());
    }

    public function testACommentWithCodeLoadsItsScript(): void
    {
        apply_filters('comment_text', '<div class="wpcarve">' . (new Converter($this->settings))->toHtml("```\na\n```\n", 'comment') . '</div>', null);

        $this->assertSame(self::CODE, self::scripts());
    }

    public function testADeckInAWidgetAreaOrOnAnArchiveLoadsItsScript(): void
    {
        $deck = (new SlidesBlock(new Converter($this->settings)))->render(['carve' => "One\n\n---\n\nTwo"]);
        foreach (['render_block_carve/slides', 'the_content'] as $hook) {
            $this->setUp();
            $GLOBALS['_wpcarve_test_is_archive'] = true;
            apply_filters($hook, $deck, [], null);
            $this->assertSame(['wpcarve-slides'], self::scripts(), $hook);
        }
    }

    public function testADiagramInAWidgetAreaLoadsItsScript(): void
    {
        $this->block("``` mermaid\ngraph TD\n```\n");

        $this->assertSame(['wpcarve-diagram-mermaid-0', 'wpcarve-diagrams'], self::scripts());
    }

    public function testMathAndCodeFromAnIncludeLoadTheirScripts(): void
    {
        $source = "{{ math.crv }}\n";
        wpcarve_test_set_post(1, ['post_content' => $source]);
        update_post_meta(1, '_wpcarve_enabled', true);
        update_post_meta(1, IncludePolicy::TRUST_META, '1');

        $this->plugin->enqueueFrontendAssets();
        apply_filters('the_content', $this->plugin->maybeRenderPost($source));

        $this->assertSame([...self::CODE, ...self::MATH], array_values(array_diff(self::scripts(), ['wpcarve-diagram-chart-0', 'wpcarve-diagrams'])));
    }

    public function testADetachedPostKeepsItsScripts(): void
    {
        $this->assertSame([], self::scripts());
        apply_filters('the_content', "<p>Before</p>\n<div class=\"wpcarve\"><div><p>x</p></div><p><span class=\"math inline\">\\(x\\)</span></p></div>");

        $this->assertSame(self::MATH, self::scripts());
    }

    public function testWordPressSortedAttributesAreFound(): void
    {
        $this->plugin->loadAssets('<div aria-label="x" class="wpcarve" id="y"><pre aria-label="Code" class="line-numbers" tabindex="0"><code class="language-php">a</code></pre>'
            . '<span aria-label="z" class="math inline" role="math">\(x\)</span><a aria-label="Permalink" class="permalink" href="#t">¶</a></div>');

        $this->assertSame(['wpcarve-code', 'wpcarve-permalink', ...self::MATH], self::scripts());
    }

    public function testTagsInACommentOrAScriptDoNotEndACarvePart(): void
    {
        $this->plugin->loadAssets('<DIV class="wpcarve' . "\n" . 'wide"><!-- </div> --><script>const end = "</div>";</script><textarea></div></textarea><p><span class="math inline">\(x\)</span></p></DIV>'
            . '<div class="entry"><pre><code>a</code></pre></div>');
        $this->assertSame(self::MATH, self::scripts());

        $this->setUp();
        $this->plugin->loadAssets('<div class="wpcarve"><!-- <div> --><p>x</p></div><div class="entry"><pre><code>a</code></pre></div>');
        $this->plugin->loadAssets('<div class="wpcarve"><textarea></div><pre><code>a</code></pre></textarea></div>');
        $this->plugin->loadAssets('<div class="wpcarve"><style-guide><div><style>p{}</style></div></style-guide><script>' . str_repeat('"</a>",', 300_000)
            . '</script></div><pre><code>a</code></pre>');
        $this->plugin->loadAssets('<div class="WPCARVE"><pre><code>a</code></pre></div>');
        $this->assertSame([], self::scripts());
    }

    public function testTextThatOnlyLooksLikeAScriptHidesNothing(): void
    {
        $this->plugin->loadAssets('<p title="Use <script> here">Text</p><svg><style/></svg><div class="wpcarve"><pre><code>a</code></pre></div>');

        $this->assertSame(['wpcarve-code'], self::scripts());
    }

    public function testSearchingALongPostTakesLittleMemory(): void
    {
        $post = '<div class="wpcarve"><pre><code>' . str_repeat('<div class="line">a</div>', 50_000) . '</code></pre></div>';
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $this->plugin->loadAssets($post);

        $this->assertSame(['wpcarve-code'], self::scripts());
        $this->assertLessThan(8_000_000, memory_get_peak_usage() - $before);
    }

    public function testMarkupOfSomeoneElseLoadsNothing(): void
    {
        $foreign = '<div class="entry"><pre class="wp-block-code"><code>a</code></pre><span class="math inline">x</span><a class="permalink" href="#a">#</a></div>';

        apply_filters('the_content', $foreign);
        $this->assertSame([], self::scripts());
        $this->assertSame([], self::styles());

        apply_filters('the_content', $foreign . '<div class="wpcarve"><div class="note"><p>Text</p></div><p>More</p></div>' . $foreign);
        $this->assertSame([], self::scripts(), 'around a Carve part');
        $this->assertSame(['wpcarve'], self::styles());

        $this->setUp();
        apply_filters('the_content', '<div class="wpcarve-oembed"><pre><code>a</code></pre></div>');
        $this->assertSame([], self::scripts(), 'another class with the prefix');
    }

    public function testAViewWithoutTheMarkupLoadsNothing(): void
    {
        $html = '<div class="wpcarve">' . (new Converter($this->settings))->toHtml("# T\n\n\$`x`\n\n```\na\n```\n") . '</div>';

        foreach (['_wpcarve_test_is_feed' => true, 'wpcarve_test_doing_filter' => 'get_the_excerpt', 'wpcarve_test_is_admin' => true] as $key => $value) {
            $this->setUp();
            $GLOBALS[$key] = $value;
            apply_filters('the_content', $html);
            apply_filters('render_block_carve/markup', $html, [], null);
            $this->assertSame([], self::scripts(), $key);
            $this->assertSame([], self::styles(), $key);
            unset($GLOBALS[$key]);
        }
    }

    public function testAPartOfThePostWaitsForTheFinishedContent(): void
    {
        // keepOnlyTablesOfCharts() takes the chart out of the archive later.
        $GLOBALS['_wpcarve_test_is_archive'] = true;
        $GLOBALS['wpcarve_test_doing_filter'] = 'the_content';
        $html = $this->block("{chart=bar header-rows=1}\n| a | b |\n| c | 1 |\n");
        $this->assertSame([], self::scripts());

        apply_filters('the_content', $html);
        $this->assertSame([], self::scripts());

        unset($GLOBALS['wpcarve_test_doing_filter']);
        $this->block("{chart=bar header-rows=1}\n| a | b |\n| c | 1 |\n");
        $this->assertSame(['wpcarve-diagram-chart-0', 'wpcarve-diagrams'], self::scripts(), 'a widget keeps its chart');
    }

    public function testAPasswordFormLoadsNoScript(): void
    {
        wpcarve_test_set_post(1, ['post_content' => "\$`x`\n\n```\na\n```\n"]);
        update_post_meta(1, '_wpcarve_enabled', true);

        $this->plugin->enqueueFrontendAssets();
        apply_filters('the_content', '<form class="post-password-form"></form>');

        $this->assertSame([], self::scripts());
    }

    public function testTheStyleFilterCanTurnTheStylesheetOff(): void
    {
        add_filter('wpcarve_enqueue_styles', static fn (): bool => false);

        $this->block("Text\n");

        $this->assertSame([], self::styles());
    }

    public function testMathIsSetUpOnce(): void
    {
        $this->block("\$`x`\n");
        $GLOBALS['wpcarve_test_enqueued']['scripts'] = [];
        $this->block("\$`y`\n");

        $this->assertSame([], self::scripts());
    }
}
