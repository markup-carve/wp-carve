<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WpCarve\Converter;
use WpCarve\Includes\IncludeReport;
use WpCarve\Meta\FrontmatterMeta;
use WpCarve\Pagination;
use WpCarve\Plugin;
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
        $converter->lint($long, 'comment');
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
                static fn (): array => Pagination::nextpageOffsets("<!--nextpage-->\n\n" . $long),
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
}
