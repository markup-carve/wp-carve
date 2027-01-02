<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WP_REST_Request;
use WpCarve\Converter;
use WpCarve\Includes\IncludeReport;
use WpCarve\Meta\FrontmatterMeta;
use WpCarve\Pagination;
use WpCarve\Plugin;
use WpCarve\Rest\RenderController;
use WpCarve\Settings;
use WpCarve\ShortcodeRegions;
use function get_comment_meta;
use function update_comment_meta;

class UntrustedBudgetTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['_wpcarve_test_options'] = [];
        $GLOBALS['_wpcarve_budget_meta'] = [];
        $GLOBALS['_wpcarve_budget_comment'] = (object)['comment_ID' => 19];
    }

    private function plugin(): Plugin
    {
        $plugin = new Plugin();
        (new ReflectionProperty($plugin, 'converter'))->setValue($plugin, new Converter(Settings::defaults()));

        return $plugin;
    }

    public function testOversizeCommentFallsBackAndRecordsReason(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['untrusted_max_bytes' => 8];
        update_comment_meta(19, '_wpcarve_raw', '<b>long text</b>');

        $html = $this->plugin()->renderComment('stored');
        $this->assertStringContainsString('&lt;b&gt;long text&lt;/b&gt;', $html);
        $this->assertSame('source_size', get_comment_meta(19, '_wpcarve_budget', true));
    }

    public function testUnderLimitCommentRendersNormally(): void
    {
        update_comment_meta(19, '_wpcarve_raw', 'A *strong* word.');

        $html = $this->plugin()->renderComment('stored');
        $this->assertStringContainsString('<strong>strong</strong>', $html);
        $this->assertSame('', get_comment_meta(19, '_wpcarve_budget', true));
    }

    public function testACommentPassedToTheFilterIsRenderedWithoutAGlobalOne(): void
    {
        $GLOBALS['_wpcarve_budget_comment'] = null;
        update_comment_meta(23, '_wpcarve_raw', 'A *strong* word.');

        $html = $this->plugin()->renderComment('stored', (object)['comment_ID' => '23']);
        $this->assertStringContainsString('<strong>strong</strong>', $html);
    }

    public function testOnlyLongPostsAndIncludesRaiseTheMemoryLimit(): void
    {
        $GLOBALS['_wpcarve_test_memory_raises'] = [];
        $converter = new Converter(Settings::defaults());
        $long = str_repeat("Some words here.\n\n", 3000);
        $converter->toHtml('short');
        $converter->toHtml($long, 'comment');
        $converter->lint("<!--nextpage-->\n\n" . $long, 'comment');
        $this->assertSame([], $GLOBALS['_wpcarve_test_memory_raises']);
        $converter->toHtml($long);
        $this->assertSame(['wpcarve'], $GLOBALS['_wpcarve_test_memory_raises']);

        $GLOBALS['_wpcarve_test_memory_raises'] = [];
        ShortcodeRegions::inDocument('[carve]x[/carve]');
        $this->assertSame([], $GLOBALS['_wpcarve_test_memory_raises']);
        ShortcodeRegions::inDocument($long . '[carve]x[/carve]');
        $this->assertSame(['wpcarve'], $GLOBALS['_wpcarve_test_memory_raises']);

        foreach (
            [
                static fn (): string => $converter->toText($long),
                static fn (): array => Pagination::splitSource("{.page-break}\n***\n\n" . $long),
                static fn (): array => (new FrontmatterMeta())->extract("---\ntitle: x\n---\n\n" . $long),
            ] as $read
        ) {
            $GLOBALS['_wpcarve_test_memory_raises'] = [];
            $read();
            $this->assertSame(['wpcarve'], $GLOBALS['_wpcarve_test_memory_raises']);
        }

        $GLOBALS['_wpcarve_test_memory_raises'] = [];
        $converter->toHtml('short', includes: new IncludeReport(__DIR__));
        $this->assertSame([], $GLOBALS['_wpcarve_test_memory_raises']);
        $converter->toHtml('{{ part.crv }}', includes: new IncludeReport(__DIR__));
        $this->assertSame(['wpcarve'], $GLOBALS['_wpcarve_test_memory_raises']);
    }

    public function testTheStoredSourceKeepsItsBackslashes(): void
    {
        $data = $this->plugin()->storeRawComment(['comment_content' => wp_slash('\\*plain\\*')]);

        // add_metadata() unslashes once.
        $this->assertSame('\\*plain\\*', wp_unslash($data['comment_meta']['_wpcarve_raw']));
    }

    public function testDefaultsArePresent(): void
    {
        $this->assertSame(65536, Settings::defaults()['untrusted_max_bytes']);
        $this->assertSame(4, Settings::defaults()['untrusted_max_nesting']);
    }

    public function testDepthFallbackIsReevaluatedAfterRaisingBudget(): void
    {
        // 0.2 (U-002): a quote line directly under quoted text continues the
        // paragraph, so the nested quotes need a blank quoted line each.
        $source = "> a\n>\n> > b\n> >\n> > > c";
        update_comment_meta(19, '_wpcarve_raw', $source);
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['untrusted_max_nesting' => 1];
        $plugin = $this->plugin();

        $this->assertStringContainsString('&gt; a', $plugin->renderComment('stored'));
        $this->assertSame('render_depth', get_comment_meta(19, '_wpcarve_budget', true));

        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['untrusted_max_nesting' => 4];
        $this->assertStringContainsString('<blockquote>', $plugin->renderComment('stored'));
        $this->assertSame('', get_comment_meta(19, '_wpcarve_budget', true));
    }

    /**
     * @return iterable<string, array{array<string, int>, string, string}>
     */
    public static function overBudget(): iterable
    {
        yield 'size' => [['untrusted_max_bytes' => 10], '*Hello world*', 'source_size'];
        yield 'size above the preview cut' => [['untrusted_max_bytes' => 30000], '*b* ' . str_repeat('a', 30000), 'source_size'];
        yield 'nesting' => [[], "- one\n  - two\n    - three\n      - four\n        - five", 'render_depth'];
    }

    /**
     * @param array<string, int> $settings
     * @param string $source
     * @param string $reason
     */
    #[DataProvider('overBudget')]
    public function testThePreviewFallsBackLikeThePublishedComment(array $settings, string $source, string $reason): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['enable_comments' => true] + $settings;
        $GLOBALS['_wpcarve_test_transients'] = [];
        $request = new WP_REST_Request();
        $request->set_param('carve', $source);
        $preview = (new RenderController(new Converter(Settings::all())))->previewComment($request)->get_data();
        update_comment_meta(19, '_wpcarve_raw', $source);
        $published = $this->plugin()->renderComment('stored');

        $this->assertSame($reason, $preview['fallback_reason']);
        $this->assertSame($reason, get_comment_meta(19, '_wpcarve_budget', true));
        $this->assertStringStartsWith(substr($source, 0, 5), $preview['html']);
        $this->assertStringContainsString($preview['html'], $published);
    }

    public function testWordPressAddsLineBreaksOnlyToCommentsItShowsAsText(): void
    {
        wpcarve_test_reset_hooks();
        add_filter('comment_text', 'wpautop', 30);
        $GLOBALS['wpcarve_test_doing_filter'] = 'comment_text';
        $plugin = $this->plugin();

        try {
            $plugin->renderComment('Not Carve');
            $this->assertSame(30, has_filter('comment_text', 'wpautop'));

            update_comment_meta(19, '_wpcarve_raw', "First\nsecond");
            $this->assertStringContainsString("<p>First\nsecond</p>", $plugin->renderComment('stored'));
            $this->assertFalse(has_filter('comment_text', 'wpautop'));
            $this->assertSame('x', $plugin->restoreCommentWpautop('x'));
            $this->assertSame(['wpautop'], array_column(wpcarve_test_callbacks('comment_text'), 0));

            $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['untrusted_max_bytes' => 8];
            $plugin->renderComment('stored');
            $this->assertSame(30, has_filter('comment_text', 'wpautop'));
        } finally {
            unset($GLOBALS['wpcarve_test_doing_filter']);
            wpcarve_test_reset_hooks();
        }
    }
}
