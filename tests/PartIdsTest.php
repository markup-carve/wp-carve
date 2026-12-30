<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WP_REST_Request;
use WpCarve\Blocks\CarveBlock;
use WpCarve\Blocks\SlidesBlock;
use WpCarve\Converter;
use WpCarve\GeneratedIds;
use WpCarve\Includes\IncludePolicy;
use WpCarve\Meta\RenderCache;
use WpCarve\PartIds;
use WpCarve\Plugin;
use WpCarve\Rest\RenderController;
use WpCarve\Settings;
use function update_comment_meta;

/**
 * Parts of one page are rendered on their own, so the ids the engine numbers
 * from 1 in each render have to differ between them.
 */
#[UsesClass(PartIds::class)]
#[UsesClass(GeneratedIds::class)]
class PartIdsTest extends TestCase
{
    /**
     * @var string
     */
    private const GROUP = "::: code-group\n``` php\n%s\n```\n\n``` js\ny\n```\n:::\n";

    protected function setUp(): void
    {
        wpcarve_test_reset_hooks();
        $GLOBALS['_wpcarve_test_options'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
        wpcarve_test_set_post(42, []);
        (new PartIds())->register();
    }

    protected function tearDown(): void
    {
        wpcarve_test_reset_hooks();
        $GLOBALS['_wpcarve_test_options'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
        unset($GLOBALS['_wpcarve_test_current_post'], $GLOBALS['_wpcarve_budget_comment']);
    }

    private function block(string $carve): string
    {
        return (new CarveBlock(new Converter(Settings::defaults())))->render(['carve' => $carve]);
    }

    private function plugin(): Plugin
    {
        $plugin = new Plugin();
        (new ReflectionProperty($plugin, 'converter'))->setValue($plugin, new Converter(Settings::all()));

        return $plugin;
    }

    /**
     * Every id once, and every reference to an id with its target.
     */
    private function assertConsistentIds(string $html): void
    {
        preg_match_all('/ id="([^"]*)"/', $html, $ids);
        $this->assertNotSame([], $ids[1]);
        $this->assertSame(array_values(array_unique($ids[1])), $ids[1]);
        preg_match_all('/ (?:href="#|for="|aria-labelledby=")([^"]*)"/', $html, $references);
        $this->assertSame([], array_values(array_diff($references[1], $ids[1])));
        $this->assertStringNotContainsString('wpcarve-', str_replace(['wpcarve-slide', 'data-wpcarve-'], '', $html));
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function pairs(): array
    {
        return [
            'footnotes' => ["Alpha[^a]\n\n[^a]: One\n", "Beta[^b]\n\n[^b]: Two\n", 0],
            'code groups' => [sprintf(self::GROUP, '1'), sprintf(self::GROUP, '2'), 2],
            'tabs' => [
                ":::: tabs\n::: tab \"A\"\na\n:::\n::: tab \"B\"\nb\n:::\n::::\n",
                ":::: tabs\n::: tab \"C\"\nc\n:::\n::: tab \"D\"\nd\n:::\n::::\n",
                2,
            ],
            'admonition titles' => ["::: note \"A\"\na\n:::\n", "::: note \"B\"\nb\n:::\n", 0],
        ];
    }

    #[DataProvider('pairs')]
    public function testPartsOfAPageShareNoGeneratedId(string $first, string $second, int $groups): void
    {
        $this->assertConsistentIds($this->block($first) . $this->block($second));

        $deck = (new SlidesBlock(new Converter(Settings::defaults())))->render(['carve' => "{$first}\n---\n\n{$second}"]);
        $this->assertSame(2, substr_count($deck, '<section class="wpcarve-slide'));
        $this->assertConsistentIds($deck);

        $shortcodes = $this->plugin()->renderShortcode([], $first) . $this->plugin()->renderShortcode([], $second);
        $this->assertConsistentIds($shortcodes);

        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['render_cache' => true];
        $page = '';
        foreach ([42 => $first, 43 => $first, 44 => $second] as $id => $source) {
            wpcarve_test_set_post($id, ['post_content' => $source]);
            update_post_meta($id, '_wpcarve_enabled', '1');
            $page .= $this->plugin()->maybeRenderPost('');
        }
        $this->assertConsistentIds($page);

        preg_match_all('/<input type="radio" name="([^"]*)"/', $shortcodes, $names);
        $this->assertCount($groups, array_unique($names[1]));
    }

    public function testTheIdsComeFromThePostAndTheSource(): void
    {
        $source = "Alpha[^a]\n\n[^a]: One\n";
        $prefix = 'p42-' . substr(hash('sha256', $source), 0, 8) . '-';
        $html = $this->block($source);

        $this->assertStringContainsString('<a id="' . $prefix . 'fnref1" href="#' . $prefix . 'fn1"', $html);
        $this->assertStringContainsString('<li id="' . $prefix . 'fn1">', $html);
        $this->assertStringContainsString('<a href="#' . $prefix . 'fnref1" role="doc-backlink"', $html);
        $this->block('Moved in front[^1]');
        $this->assertSame($html, $this->block($source));
    }

    public function testIdenticalPartsAreNumberedTheSameInEveryPass(): void
    {
        $source = sprintf(self::GROUP, '1');
        add_filter('the_content', fn (string $content): string => $this->block($source) . $this->block($source));

        $first = apply_filters('the_content', '');
        $this->assertConsistentIds($first);
        $this->assertSame($first, apply_filters('the_content', ''));

        $slides = new SlidesBlock(new Converter(Settings::defaults()));
        $deck = $slides->render(['carve' => "{$source}\n---\n\n{$source}"]);
        $this->assertConsistentIds($deck);
        $this->assertSame($deck, $slides->render(['carve' => "{$source}\n---\n\n{$source}"]));
    }

    public function testACachedPostHasTheIdsOfAFreshRender(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['render_cache' => true];
        wpcarve_test_set_post(42, ['post_content' => "# Setup\n\nAlpha[^a]\n\n[^a]: One\n"]);
        update_post_meta(42, '_wpcarve_enabled', '1');
        $fresh = $this->plugin()->maybeRenderPost('');

        (new RenderCache(new Converter(Settings::all())))->onSave(42, get_post(42));
        $cached = RenderCache::read(42);

        $this->assertIsString($cached);
        $this->assertStringContainsString($cached, $fresh);
        $this->assertStringContainsString('<h1 id="Setup">', $cached);
        $this->assertStringContainsString(' id="p42-', $cached);
    }

    public function testHeadingAndAuthoredIdsStay(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['toc_enabled' => true, 'permalinks_enabled' => true];
        $source = "# Setup\n\n## Über *uns*\n\n"
            . "A [span]{#fn1}[^a] [to span](#fn1) [to heading](#Setup) [elsewhere](#other) `id=\"fnref1\" href=\"#fn2\"` [r][x]\n\n"
            . "{#codegroup-1}\nid=\"fn1\" [anchor](/y){name=\"tabs-1\"}\n\n[x]: /u {#ref}\n\n[^a]: One\n\n    {#inner}\n    Two\n";
        $html = (new Converter(Settings::all()))->toHtml($source, idPrefix: 'P-');

        foreach (
            [
                '<h1 id="Setup">', '<h2 id="Über-uns">', '<a href="#Über-uns">', 'class="permalink" href="#Setup"',
                '<span id="fn1">', '<a href="#fn1">to span</a>', '<a href="#Setup">to heading</a>', '<a href="#other">elsewhere</a>',
                '<p id="codegroup-1">', ' name="tabs-1"', ' id="ref"', '<p id="inner">',
            // The engine moves its own id out of the way of the authored one.
                '<a id="P-fnref1" href="#P-fn1-2" role="doc-noteref">', '<li id="P-fn1-2">',
            ] as $expected
        ) {
            $this->assertStringContainsString($expected, $html);
        }
        $this->assertSame((new Converter(Settings::all()))->toHtml($source), str_replace('P-', '', $html));
    }

    public function testRawHtmlAndReferenceListsKeepTheirIds(): void
    {
        $source = "```=html\n<b id=\"fn1\">x</b>\n```\n\n{#a}\nText[^n]\n\n{aria-describedby=\"a fn1\"}\nMore\n\n[^n]: N\n";
        $html = (new Converter(['post_profile' => 'full'] + Settings::defaults()))->toHtml($source, idPrefix: 'P-');

        $this->assertStringContainsString('<b id="fn1">x</b>', $html);
        $this->assertStringContainsString('aria-describedby="a P-fn1"', $html);
    }

    public function testAuthoredNamesAndEncodedIdsAreNotTakenForGeneratedOnes(): void
    {
        $tabs = ":::: tabs\n::: tab \"A\"\na\n:::\n::::\n";
        $html = (new Converter(Settings::defaults()))->toHtml("[anchor](/y){name=\"tabs-1\"} [jump](#tabs-1)\n\n{$tabs}", idPrefix: 'P-');
        $this->assertStringContainsString(' name="tabs-1"', $html);
        $this->assertStringContainsString('<a href="#tabs-1">jump</a>', $html);
        $this->assertStringContainsString('<input type="radio" name="P-tabs-1" id="P-tabs-1-0"', $html);

        $html = (new Converter(Settings::defaults()))->toHtml('[a]{id="%66n1"} [jump](#%2566n1) [own](#%66n1)^[N]', idPrefix: 'P-');
        $this->assertStringContainsString(' id="%66n1"', $html);
        $this->assertStringContainsString('<a href="#%2566n1">jump</a>', $html);
        $this->assertStringContainsString('<a href="#%66n1">own</a>', $html);

        $html = (new Converter(Settings::defaults()))->toHtml('[note](#%66n1)^[N]', idPrefix: 'P-');
        $this->assertStringContainsString('<a href="#P-%66n1">note</a>', $html);

        $html = (new Converter(Settings::defaults()))->toHtml("[note](#%66n1)^[N]\n\n[^unused]: [a]{id=\"%66n1\"}", idPrefix: 'P-');
        $this->assertStringContainsString('<a href="#P-%66n1">note</a>', $html);

        $source = "See :cite[éb] [a]{id=\"ref-é%62\"} [link](#ref-é%62).\n\n::: references\n:: éb\n:  A paper.\n:::\n";
        $html = (new Converter(Settings::defaults()))->toHtml($source, bibliography: [], idPrefix: 'P-');
        $this->assertStringContainsString('<li id="P-ref-éb">', $html);
        $this->assertStringContainsString('<a href="#P-ref-é%62">link</a>', $html);

        $source = "See :cite[foo%20bar].\n\n::: references\n:: foo%20bar\n:  A paper.\n:::\n";
        $html = (new Converter(Settings::defaults()))->toHtml($source, bibliography: [], idPrefix: 'P-');
        $this->assertStringContainsString('<a id="P-cite-foo%20bar-1" href="#P-ref-foo%20bar"', $html);
        $this->assertStringContainsString('<li id="P-ref-foo%20bar">', $html);
        $this->assertStringContainsString('<a href="#P-cite-foo%20bar-1"', $html);
    }

    public function testCitationsArePrefixed(): void
    {
        $source = "# Paper\n\nSee :cite[paper].\n\n::: references\n:: paper\n:  A paper.\n:::\n";
        $html = (new Converter(Settings::defaults()))->toHtml($source, bibliography: [], idPrefix: 'P-');

        $this->assertStringContainsString('<a id="P-cite-paper-1" href="#P-ref-paper"', $html);
        $this->assertStringContainsString('<li id="P-ref-paper">', $html);
        $this->assertStringContainsString('<a href="#P-cite-paper-1"', $html);
        $this->assertStringContainsString('<h1 id="Paper">', $html);
    }

    public function testHeadingsOfAnIncludedFileKeepTheirIds(): void
    {
        $root = sys_get_temp_dir() . '/wpcarve-ids-' . bin2hex(random_bytes(6));
        mkdir($root);
        file_put_contents($root . '/part.crv', "## Included\n\n{#own}\nText[^i]\n\n[^i]: Note\n");
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['include_root' => $root];
        $GLOBALS['_wpcarve_test_caps'] = [1 => [IncludePolicy::CAPABILITY => true]];
        $GLOBALS['_wpcarve_test_current_user'] = 1;
        try {
            wpcarve_test_set_post(42, ['post_content' => "{{ part.crv }}\n"]);
            update_post_meta(42, '_wpcarve_enabled', '1');
            (new IncludePolicy())->onSave(42, get_post(42));
            $html = $this->plugin()->maybeRenderPost('');
        } finally {
            unlink($root . '/part.crv');
            rmdir($root);
            unset($GLOBALS['_wpcarve_test_caps'], $GLOBALS['_wpcarve_test_current_user']);
        }

        $this->assertStringContainsString('<h2 id="Included">', $html);
        $this->assertStringContainsString('<p id="own">', $html);
        $this->assertStringContainsString('<li id="p42-', $html);
        $this->assertConsistentIds($html);
    }

    public function testACommentPrefixesEveryId(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['enable_comments' => true, 'comment_profile' => 'article'];
        $source = "# Setup\n\n[own]{#respond} [up](#Setup) Note[^a]\n\n[^a]: One\n";
        $GLOBALS['_wpcarve_budget_comment'] = (object)['comment_ID' => 19];
        update_comment_meta(19, '_wpcarve_raw', $source);
        $html = $this->plugin()->renderComment('');

        $this->assertStringContainsString('<h1 id="comment-19-Setup">', $html);
        $this->assertStringContainsString('<a href="#comment-19-Setup">', $html);
        $this->assertStringContainsString(' id="comment-19-respond"', $html);
        $this->assertStringContainsString('<li id="comment-19-fn1">', $html);
        $this->assertDoesNotMatchRegularExpression('/ id="(?!comment-19-)/', $html);
        $this->assertConsistentIds($html);

        $request = new WP_REST_Request();
        $request->set_param('carve', $source);
        $preview = (new RenderController(new Converter(Settings::all())))->previewComment($request)->get_data()['html'];
        $this->assertSame(str_replace('comment-19-', 'comment-preview-', $html), '<div class="wpcarve">' . $preview . '</div>');
    }

    public function testTheVisualEditorSeedHasNoPrefix(): void
    {
        $converter = new Converter(Settings::defaults());

        $this->assertSame($converter->toHtml('A^[b]', 'editor'), $converter->toHtml('A^[b]', 'editor', idPrefix: 'P-'));
    }

    public function testEqualBlocksHaveTheirOwnIdsInTheEditorPreview(): void
    {
        $names = [];
        foreach (['0a1b-2', '3c4d-5'] as $blockId) {
            $request = new WP_REST_Request();
            $request->set_param('carve', "= Title\n\n" . sprintf(self::GROUP, 'x'));
            $request->set_param('post_id', 42);
            $request->set_param('block_id', $blockId);
            $html = (string)(new RenderController(new Converter(Settings::defaults())))->render($request)->get_data()['html'];
            $this->assertStringContainsString('id="Title"', $html);
            preg_match('/<input\b[^>]* name="([^"]+)"/', $html, $m);
            $names[] = $m[1];
        }

        $this->assertSame(['block-0a1b-2-codegroup-1', 'block-3c4d-5-codegroup-1'], $names);
    }
}
