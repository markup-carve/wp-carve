<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WP_Block;
use WpCarve\Converter;
use WpCarve\Meta\RenderCache;
use WpCarve\Pagination;
use WpCarve\PartIds;
use WpCarve\Plugin;
use WpCarve\Settings;

/**
 * Whole-post Carve mode on a post split with `<!--nextpage-->`.
 */
class PaginationTest extends TestCase
{
    /**
     * @var int
     */
    private const POST = 70;

    /**
     * @var string
     */
    private const SOURCE = "# Chapter\n\nFirst page.\n\n<!--nextpage-->\n\nSecond page.\n";

    protected function setUp(): void
    {
        wpcarve_test_reset_hooks();
        $GLOBALS['_wpcarve_test_options'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
        wpcarve_test_set_post(self::POST, ['post_content' => self::SOURCE]);
        update_post_meta(self::POST, '_wpcarve_enabled', '1');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['pages'], $GLOBALS['page'], $GLOBALS['multipage'], $GLOBALS['id']);
        unset($GLOBALS['_wpcarve_test_options']);
    }

    public function testPageBreakSettingDefaultsOffAndLeavesPagesAndHtmlAlone(): void
    {
        $source = "First.\n\n{.page-break}\n***\n\nSecond.";
        wpcarve_test_set_post(self::POST, ['post_content' => $source]);
        $this->assertFalse(Settings::get('split_page_breaks'));
        $this->assertSame([$source], Pagination::splitPages([$source], get_post()));
        $this->assertStringContainsString('class="page-break"', $this->render());
    }

    public function testTopLevelBreaksSplitAndKeepBlockPageLinks(): void
    {
        Settings::update(['split_page_breaks' => true]);
        $source = "First.\n\n{#print .page-break data-x=1}\n***\n\nSecond.";
        wpcarve_test_set_post(self::POST, ['post_content' => $source]);
        $pages = Pagination::splitPages([$source], get_post());
        $this->assertCount(2, $pages);
        $GLOBALS['pages'] = $pages;
        $GLOBALS['multipage'] = 1;
        $GLOBALS['id'] = self::POST;
        $GLOBALS['_wpcarve_test_page_links'] = '<p class="post-nav-links">Pages</p>';
        try {
            $GLOBALS['page'] = 1;
            $first = $this->plugin()->maybeRenderPost($pages[0] . $GLOBALS['_wpcarve_test_page_links']);
            $GLOBALS['page'] = 2;
            $second = $this->render();
        } finally {
            unset($GLOBALS['_wpcarve_test_page_links']);
        }
        $this->assertStringContainsString('First.', $first);
        $this->assertStringNotContainsString('Second.', $first);
        $this->assertStringEndsWith('<p class="post-nav-links">Pages</p>', $first);
        $this->assertStringContainsString('Second.', $second);
        $this->assertStringNotContainsString('page-break', $first . $second);
    }

    public function testOtherPostsKeepCorePagesWhenSettingIsOn(): void
    {
        Settings::update(['split_page_breaks' => true]);
        $source = "A\n\n{.page-break}\n***\n\nB";
        wpcarve_test_set_post(self::POST, ['post_content' => $source]);
        update_post_meta(self::POST, '_wpcarve_enabled', '');

        $this->assertSame([$source], Pagination::splitPages([$source], get_post()));
        $this->assertSame($source, $this->plugin()->maybeRenderPost($source));
    }

    public function testNestedFencedAndCommentedBreaksDoNotSplit(): void
    {
        $source = "A\n\n```carve\n{.page-break}\n***\n```\n\n> {.page-break}\n> ***\n\n- {.page-break}\n  ***\n\n::: note\n{.page-break}\n***\n:::\n\n%% {.page-break}\n%% ***\n\nB";
        $this->assertSame([$source], Pagination::splitSource($source));
    }

    public function testBothMarkersAndEmptyEndPages(): void
    {
        Settings::update(['split_page_breaks' => true]);
        $source = "First.\n\n{.page-break}\n***\n\nSecond.\n<!--nextpage-->\nThird.";
        $parts = Pagination::splitPages(explode('<!--nextpage-->', $source), get_post());
        $this->assertCount(3, $parts);
        $this->assertStringContainsString('Third.', $parts[2]);
        $this->assertCount(1, Pagination::splitSource("{.page-break}\n***\n\nOnly."));
        $this->assertSame('', Pagination::splitSource("Only.\n\n{.page-break}\n***")[1]);
    }

    public function testEachPageRendersOnlyItsOwnChunk(): void
    {
        // What setup_postdata() leaves behind for this post.
        $GLOBALS['pages'] = ["# Chapter\n\nFirst page.", 'Second page.'];
        $GLOBALS['multipage'] = 1;
        $GLOBALS['id'] = self::POST;

        $GLOBALS['page'] = 1;
        $first = $this->render();
        $GLOBALS['page'] = 2;
        $second = $this->render();

        $this->assertStringContainsString('First page.', $first);
        $this->assertStringNotContainsString('Second page.', $first);
        $this->assertStringContainsString('Second page.', $second);
        $this->assertStringNotContainsString('First page.', $second);
        $this->assertStringNotContainsString('nextpage', $first . $second);
    }

    public function testPageLinksAppendedBeforeTheFilterAreKept(): void
    {
        $GLOBALS['pages'] = ["# Chapter\n\nFirst page.", 'Second page.'];
        $GLOBALS['multipage'] = 1;
        $GLOBALS['id'] = self::POST;
        $GLOBALS['page'] = 1;
        $links = '<p class="post-nav-links">Pages: 1 <a href="/x/2/">2</a></p>';
        $GLOBALS['_wpcarve_test_page_links'] = $links;
        try {
            // The post-content block: the chunk plus core's links.
            $block = $this->plugin()->maybeRenderPost("# Chapter\n\nFirst page." . $links);
            // A classic theme: links printed later by the template.
            $classic = $this->plugin()->maybeRenderPost("# Chapter\n\nFirst page.");
        } finally {
            unset($GLOBALS['_wpcarve_test_page_links']);
        }

        $this->assertStringEndsWith($links, $block);
        $this->assertSame(1, substr_count($block, 'post-nav-links'));
        $this->assertStringNotContainsString('post-nav-links', $classic);
    }

    public function testPagesOfAnotherPostAreIgnored(): void
    {
        $GLOBALS['pages'] = ['Other post, page one.', 'Other post, page two.'];
        $GLOBALS['multipage'] = 1;
        $GLOBALS['page'] = 2;
        $GLOBALS['id'] = self::POST + 1;

        $html = $this->render();

        $this->assertStringContainsString('First page.', $html);
        $this->assertStringNotContainsString('Other post', $html);
    }

    public function testOtherPostsGlobalsDoNotTruncateCarvePageBreaks(): void
    {
        Settings::update(['split_page_breaks' => true]);
        wpcarve_test_set_post(self::POST, ['post_content' => "First section.\n\n{.page-break}\n***\n\nSecond section."]);
        $GLOBALS['pages'] = ['Other post one.', 'Other post two.'];
        $GLOBALS['multipage'] = 1;
        $GLOBALS['page'] = 2;
        $GLOBALS['id'] = self::POST + 1;

        $html = $this->render();

        $this->assertStringContainsString('First section.', $html);
        $this->assertStringContainsString('Second section.', $html);
    }

    public function testPostContentBlockAddsMissingLinksForItsContextPost(): void
    {
        Settings::update(['split_page_breaks' => true]);
        $source = "First section.\n\n{.page-break}\n***\n\nSecond section.";
        wpcarve_test_set_post(self::POST + 1, ['post_content' => $source]);
        update_post_meta(self::POST + 1, '_wpcarve_enabled', '1');
        $GLOBALS['pages'] = Pagination::splitSource($source);
        $GLOBALS['multipage'] = 1;
        $GLOBALS['page'] = 1;
        $GLOBALS['id'] = self::POST + 1;
        $GLOBALS['_wpcarve_test_page_links'] = '<p class="post-nav-links">Pages</p>';
        $block = new WP_Block();
        $block->context['postId'] = self::POST + 1;
        $GLOBALS['_wpcarve_test_current_post'] = self::POST;
        $html = '<div class="wp-block-post-content"><div class="wpcarve">First section.</div></div>';

        try {
            $withLinks = $this->plugin()->maybeAddPostContentPageLinks($html, [], $block);
            $alreadyLinked = $this->plugin()->maybeAddPostContentPageLinks(
                '<div class="wp-block-post-content">' . $GLOBALS['_wpcarve_test_page_links'] . '</div>',
                [],
                $block,
            );
            $block->context['postId'] = self::POST;
            $wrongPost = $this->plugin()->maybeAddPostContentPageLinks($html, [], $block);
            Settings::update(['split_page_breaks' => false]);
            $disabled = $this->plugin()->maybeAddPostContentPageLinks($html, [], $block);
        } finally {
            unset($GLOBALS['_wpcarve_test_page_links']);
        }

        $this->assertSame('<div class="wp-block-post-content"><div class="wpcarve">First section.</div><p class="post-nav-links">Pages</p></div>', $withLinks);
        $this->assertSame(1, substr_count($alreadyLinked, 'post-nav-links'));
        $this->assertSame($html, $wrongPost);
        $this->assertSame($html, $disabled);
    }

    public function testALoneLeadingMarkerNeverRendersAsText(): void
    {
        // WordPress drops a leading marker and keeps a single page, so it
        // sets no page globals for this post.
        wpcarve_test_set_post(self::POST, ['post_content' => "<!--nextpage-->\n\nOnly page."]);

        $html = $this->render();

        $this->assertStringContainsString('Only page.', $html);
        $this->assertStringNotContainsString('nextpage', $html);
    }

    public function testTheExcerptDropsTheMarker(): void
    {
        $plugin = $this->plugin();

        $excerpt = $plugin->maybeRenderExcerpt('');

        $this->assertStringContainsString('First page.', $excerpt);
        $this->assertStringContainsString('Second page.', $excerpt);
        $this->assertStringNotContainsString('nextpage', $excerpt);
    }

    public function testAProtectedPostKeepsThePasswordForm(): void
    {
        wpcarve_test_set_post(self::POST, ['post_content' => self::SOURCE, 'post_password' => 'secret']);
        $form = '<form class="post-password-form"></form>';
        $plugin = $this->plugin();

        $this->assertSame($form, $plugin->maybeRenderPost($form));
        $this->assertSame('protected', $plugin->maybeRenderExcerpt('protected'));

        $GLOBALS['_wpcarve_test_password_ok'] = true;
        try {
            $this->assertStringContainsString('First page.', $plugin->maybeRenderPost($form));
        } finally {
            unset($GLOBALS['_wpcarve_test_password_ok']);
        }
    }

    private function render(): string
    {
        return $this->plugin()->maybeRenderPost('');
    }

    private function plugin(): Plugin
    {
        $plugin = new Plugin();
        (new ReflectionProperty($plugin, 'converter'))->setValue($plugin, new Converter(Settings::all()));

        return $plugin;
    }

    public function testAWholePostNumbersItsCitationsEverywhereItIsPublished(): void
    {
        $source = "See :cite[paper].\n\n::: references\n:: paper\n:  A paper.\n:::\n";
        $number = '>1</a>]';
        $entry = 'ref-paper">A paper.';
        wpcarve_test_set_post(self::POST, ['post_content' => $source]);
        $preview = (new Converter(Settings::all()))->toHtml($source, bibliography: [], idPrefix: PartIds::forPost(self::POST, $source));
        $this->assertStringContainsString($number, $preview);
        $this->assertStringContainsString($entry, $preview);

        $this->assertStringContainsString($preview, $this->render());

        $GLOBALS['_wpcarve_test_is_feed'] = true;
        try {
            $feed = $this->render();
        } finally {
            $GLOBALS['_wpcarve_test_is_feed'] = false;
        }
        $this->assertStringContainsString($number, $feed);
        $this->assertStringContainsString($entry, $feed);

        (new RenderCache(new Converter(Settings::all())))->onSave(self::POST, get_post(self::POST));
        $this->assertSame($preview, get_post_meta(self::POST, '_wpcarve_html', true));

        wpcarve_test_set_post(self::POST, ['post_content' => $source . "\n<!--nextpage-->\n\nLast page.\n"]);
        $GLOBALS['pages'] = [$source, "Last page.\n"];
        $GLOBALS['page'] = 1;
        $GLOBALS['multipage'] = 1;
        $GLOBALS['id'] = self::POST;
        $paged = $this->render();
        $this->assertStringContainsString($preview, $paged);
        $this->assertStringNotContainsString('Last page.', $paged);
    }
}
