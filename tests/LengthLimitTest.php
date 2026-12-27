<?php

declare(strict_types=1);

// phpcs:disable -- WordPress function stubs, namespaced so no other test sees them.

namespace WpCarve\Admin {
    function wp_kses(string $html, array $allowed): string
    {
        return $html;
    }
}

namespace WpCarve\Blocks {
    function render_block(array $block): string
    {
        return (new CarveBlock(new \WpCarve\Converter(\WpCarve\Settings::all())))->render($block['attrs']);
    }
}

namespace WpCarve\Test {

use LengthException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WP_REST_Request;
use WpCarve\Admin\PostEditor;
use WpCarve\Blocks\CarveBlock;
use WpCarve\Blocks\DeactivationConverter;
use WpCarve\Blocks\SlidesBlock;
use WpCarve\Converter;
use WpCarve\Pagination;
use WpCarve\Plugin;
use WpCarve\Rest\RenderController;
use WpCarve\Settings;

/**
 * Stored content over the length limit of its profile (10,000 bytes for `minimal`).
 */
#[UsesClass(Converter::class)]
class LengthLimitTest extends TestCase
{
    /**
     * @var string
     */
    private const SOURCE = "---\ntitle: Private title\n---\n\n# Long *post*\n\n%% private remark\n\nFirst <b>line</b>[^1]\n\n[^1]: A footnote\n\n[unused]: https://private.test\n\n{title=\"A reversed list\"}\n3. one\n4. {-two-}{+three+}\n\n[site](https://site.test) ![alt text](i.png)\n\n{.screen-reader-text}\nA {=marked=} line\n\n:: term\n:  def\n\n   more\n\nAgain[^1]{#custom}\n\n{reversed=\"reversed\" start=\"-2\"}\n1. x\n2. y\n\n```=html\n<i>raw</i> [gallery]\n```\n\nSeen{#a private revision#}{#private#}{.x}\n\n- [x] submitted\n- [ ] approved\n- [-] halfway\n\n";

    private Converter $converter;

    private string $source;

    protected function setUp(): void
    {
        $settings = ['post_profile' => 'minimal', 'comment_profile' => 'minimal', 'enable_comments' => true, 'abbreviations' => 'CPU: Central Processing Unit'] + Settings::defaults();
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = $settings;
        $this->converter = new Converter($settings);
        $this->source = self::SOURCE . str_repeat('word ', 2100);
    }

    protected function tearDown(): void
    {
        $GLOBALS['_wpcarve_test_options'] = [];
        unset($GLOBALS['_wpcarve_test_current_post'], $_GET['post']);
        $GLOBALS['_wpcarve_test_is_feed'] = false;
    }

    #[TestWith([false, ''])]
    #[TestWith([true, ''])]
    #[TestWith([false, "\n\n" . Pagination::MARKER . "\n\nEnd"])]
    public function testAWholePostShowsWithReducedFormatting(bool $feed, string $suffix): void
    {
        $source = $this->source . $suffix;
        $this->storePost($source);
        $GLOBALS['_wpcarve_test_is_feed'] = $feed;
        $plugin = new Plugin();
        (new ReflectionProperty($plugin, 'converter'))->setValue($plugin, $this->converter);

        $this->assertReduced($plugin->maybeRenderPost('core'));
        $this->assertSame($source, get_post(971)->post_content);
    }

    public function testACarveBlockShowsWithReducedFormatting(): void
    {
        $this->assertReduced((new CarveBlock($this->converter))->render(['carve' => $this->source]));
        $this->assertReduced((new CarveBlock(new Converter(Settings::defaults())))->render(['carve' => $this->source, 'profile' => 'minimal']));
    }

    public function testOnlyTheLongSlideShowsWithReducedFormatting(): void
    {
        $html = (new SlidesBlock($this->converter))->render(['carve' => "A *short* slide\n\n---\n\n# Long *post*\n\n" . str_repeat('word ', 2100)]);

        $this->assertStringContainsString('A <strong>short</strong> slide', $html);
        $this->assertStringContainsString('<p>Long <strong>post</strong></p>', $html);
    }

    public function testTheDocumentEditorOpensWithAMessage(): void
    {
        $this->storePost($this->source);
        $_GET['post'] = '971';

        ob_start();
        try {
            (new PostEditor($this->converter))->previewMarkup(get_post(971));
        } finally {
            $html = (string)ob_get_clean();
        }
        $this->assertStringContainsString('class="wpcarve wpcarve-preview-error">The document is too large to preview.<', $html);
    }

    public function testThePreviewRouteReportsTheSize(): void
    {
        $request = new WP_REST_Request();
        $request->set_param('carve', $this->source);
        $response = (new RenderController($this->converter))->render($request);

        $this->assertSame(413, $response->get_status());
        $this->assertSame('The document is too large to preview.', $response->get_data()['message']);
    }

    public function testTheCommentPreviewShowsTheSourceLikeThePublishedComment(): void
    {
        $GLOBALS['_wpcarve_test_transients'] = [];
        $request = new WP_REST_Request();
        $request->set_param('carve', '*a* <b>' . str_repeat('b', 10000));
        $response = (new RenderController($this->converter))->previewComment($request);

        $this->assertSame(200, $response->get_status());
        $this->assertStringStartsWith('*a* &lt;b&gt;b', $response->get_data()['html']);
    }

    public function testDetachingDoesNotReplaceABlockWithTheFallback(): void
    {
        $content = '<!-- wp:carve/markup ' . wp_json_encode(['carve' => $this->source]) . ' /-->';
        wpcarve_test_set_post(972, ['post_content' => $content]);

        try {
            (new DeactivationConverter())->convertPost(972);
            $this->fail('The block must not be converted');
        } catch (LengthException) {
            $this->assertSame($content, get_post(972)->post_content);
            $this->assertSame('', get_post_meta(972, '_wpcarve_archived_sources', true));
        }
        $this->assertTrue(Converter::$lengthFallback);
    }

    public function testANestedConversionKeepsTheFallbackOff(): void
    {
        wpcarve_test_set_post(973, ['post_content' => '<!-- wp:carve/markup ' . wp_json_encode(['carve' => $this->source]) . ' /-->']);
        Converter::$lengthFallback = false;
        try {
            (new DeactivationConverter())->convertPost(973);
            $this->fail('The block must not be converted');
        } catch (LengthException) {
            $this->assertFalse(Converter::$lengthFallback);
        } finally {
            Converter::$lengthFallback = true;
        }
    }

    public function testTheFiltersRunOnceOnTheReducedVersion(): void
    {
        $runs = [];
        foreach (['wpcarve_source', 'wpcarve_rendered_html'] as $hook) {
            add_filter($hook, static function (string $value) use (&$runs, $hook): string {
                $runs[] = $hook;

                return $value . ($hook === 'wpcarve_source' ? ' sourced' : '<!-- filtered -->');
            });
        }
        try {
            $html = $this->converter->toStoredHtml($this->source);
        } finally {
            unset($GLOBALS['wpcarve_test_hooks']['wpcarve_source'], $GLOBALS['wpcarve_test_hooks']['wpcarve_rendered_html']);
        }

        $this->assertSame(['wpcarve_source', 'wpcarve_rendered_html'], $runs);
        $this->assertStringContainsString('sourced', $html);
        $this->assertStringEndsWith('<!-- filtered -->', $html);
    }

    private function storePost(string $source): void
    {
        wpcarve_test_set_post(971, ['post_content' => $source]);
        update_post_meta(971, '_wpcarve_enabled', 1);
        $GLOBALS['_wpcarve_test_current_post'] = 971;
    }

    private function assertReduced(string $html): void
    {
        $this->assertStringStartsWith('<div class="wpcarve"><p>Long <strong>post</strong></p>', $html);
        $this->assertStringContainsString('First &lt;b&gt;line&lt;/b&gt;', $html);
        $this->assertStringContainsString('A footnote', $html);
        $this->assertStringContainsString('<ol start="3">', $html);
        $this->assertStringContainsString('<del>two</del><ins>three</ins>', $html);
        $this->assertStringContainsString('<p>site alt text</p>', $html);
        $this->assertStringContainsString('<p>A <mark>marked</mark> line</p>', $html);
        $this->assertMatchesRegularExpression('/<div>\s*<p>def<\/p>\s*<p>more<\/p>\s*<\/div>/', $html);
        $this->assertMatchesRegularExpression('/A footnote<\/p>/', $html);
        $this->assertStringContainsString('<ol reversed="reversed" start="-2">', $html);
        $this->assertSame(1, substr_count($html, 'class='));
        $this->assertStringContainsString('&lt;i&gt;raw&lt;/i&gt; &#91;gallery]', $html);
        $this->assertStringContainsString('<p>Seen</p>', $html);
        $this->assertMatchesRegularExpression('/<li>&#91;x] submitted<\/li>\s*<li>&#91; ] approved<\/li>\s*<li>&#91;-] halfway<\/li>/', $html);
        $this->assertStringNotContainsString('CPU', $html);
        $this->assertStringNotContainsString('rivate', $html);
    }
}

}
