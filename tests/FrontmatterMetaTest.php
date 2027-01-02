<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use WP_Post;
use WpCarve\Meta\FrontmatterMeta;

/**
 * Frontmatter-to-meta must be non-destructive: it stores the parsed frontmatter,
 * fills the excerpt only when the post has none, and records SEO description and
 * canonical, without ever clobbering author-set fields. It also clears its meta
 * when the frontmatter is removed.
 *
 */
#[UsesClass(FrontmatterMeta::class)]
class FrontmatterMetaTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['_wpcarve_test_meta'] = [];
        $GLOBALS['_wpcarve_test_posts'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['_wpcarve_test_meta'], $GLOBALS['_wpcarve_test_posts']);
    }

    private function post(int $id, string $content, string $excerpt = ''): WP_Post
    {
        $post = new WP_Post();
        $post->ID = $id;
        $post->post_content = $content;
        $post->post_excerpt = $excerpt;

        return $post;
    }

    public function testYamlFrontmatterMapsToMeta(): void
    {
        $post = $this->post(1, "---yaml\nexcerpt: A short teaser\ndescription: SEO desc\ncanonical: https://example.com/x\n---\n\n# Body\n");
        update_post_meta(1, '_wpcarve_enabled', '1');

        (new FrontmatterMeta())->onSave(1, $post);

        $stored = json_decode((string)get_post_meta(1, '_wpcarve_frontmatter', true), true);
        $this->assertSame('SEO desc', $stored['description']);
        $this->assertSame('A short teaser', get_post_meta(1, '_wpcarve_excerpt', true));
        $this->assertSame('SEO desc', get_post_meta(1, '_wpcarve_seo_description', true));
        $this->assertSame('https://example.com/x', get_post_meta(1, '_wpcarve_canonical', true));
    }

    public function testExcerptIsNotOverwrittenWhenPostAlreadyHasOne(): void
    {
        $post = $this->post(2, "---yaml\nexcerpt: From frontmatter\n---\n\n# Body\n", 'Author excerpt');
        update_post_meta(2, '_wpcarve_enabled', '1');

        (new FrontmatterMeta())->onSave(2, $post);

        // The frontmatter is still stored, but the excerpt meta is not written
        // because the post already carries an author excerpt.
        $this->assertNotSame('', get_post_meta(2, '_wpcarve_frontmatter', true));
        $this->assertSame('', get_post_meta(2, '_wpcarve_excerpt', true));
    }

    public function testExcerptMetaIsClearedWhenTheKeyIsRemoved(): void
    {
        update_post_meta(4, '_wpcarve_enabled', '1');
        (new FrontmatterMeta())->onSave(4, $this->post(4, "---yaml\nexcerpt: Old teaser\n---\n\nBody\n"));

        (new FrontmatterMeta())->onSave(4, $this->post(4, "---yaml\ndescription: Still here\n---\n\nBody\n"));

        $this->assertSame('', get_post_meta(4, '_wpcarve_excerpt', true));
    }

    public function testStoredFrontmatterKeepsItsJsonEscapes(): void
    {
        update_post_meta(6, '_wpcarve_enabled', '1');
        (new FrontmatterMeta())->onSave(6, $this->post(6, "---yaml\ntitle: He said \"hi\" here\n---\n\nBody\n"));

        $stored = json_decode((string)get_post_meta(6, '_wpcarve_frontmatter', true), true);
        $this->assertSame('He said "hi" here', $stored['title'] ?? null);
    }

    public function testJsonFrontmatterMapsToMeta(): void
    {
        $post = $this->post(3, "---json\n{\"description\":\"JSON desc\",\"canonical\":\"https://e.test/p\"}\n---\n\nBody\n");
        update_post_meta(3, '_wpcarve_enabled', '1');

        (new FrontmatterMeta())->onSave(3, $post);

        $this->assertSame('JSON desc', get_post_meta(3, '_wpcarve_seo_description', true));
        $this->assertSame('https://e.test/p', get_post_meta(3, '_wpcarve_canonical', true));
    }

    public function testNoFrontmatterClearsStoredMeta(): void
    {
        // A prior save left frontmatter meta behind...
        update_post_meta(4, '_wpcarve_enabled', '1');
        update_post_meta(4, '_wpcarve_frontmatter', '{"description":"old"}');

        // ...and the content no longer has any frontmatter.
        (new FrontmatterMeta())->onSave(4, $this->post(4, "# Just a heading\n\nNo frontmatter here.\n"));

        $this->assertSame('', get_post_meta(4, '_wpcarve_frontmatter', true));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function withoutSeoFields(): iterable
    {
        yield 'no frontmatter' => ["Second\n"];
        yield 'other fields' => ["---yaml\ntitle: T\n---\n\nSecond\n"];
    }

    #[DataProvider('withoutSeoFields')]
    public function testRemovedSeoFieldsClearTheirMeta(string $content): void
    {
        update_post_meta(7, '_wpcarve_enabled', '1');
        (new FrontmatterMeta())->onSave(7, $this->post(7, "---\ndescription: First\ncanonical: https://example.test/first\n---\n\nFirst\n"));
        $this->assertSame('First', get_post_meta(7, '_wpcarve_seo_description', true));
        (new FrontmatterMeta())->onSave(7, $this->post(7, $content));

        $this->assertFalse(metadata_exists('post', 7, '_wpcarve_seo_description'));
        $this->assertFalse(metadata_exists('post', 7, '_wpcarve_canonical'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnlyTheDescriptionThePluginWroteIsCleared(): void
    {
        define('WPSEO_VERSION', '1');
        define('AIOSEO_VERSION', '1');
        $with = "---\ndescription: Our C:\\Tools\n---\n\nFirst\n";
        $without = "Second\n";
        $text = 'Our C:\Tools';
        foreach (['_yoast_wpseo_metadesc', '_aioseo_description'] as $offset => $key) {
            $id = 20 + 10 * $offset;
            $save = function (int $id, string ...$contents): void {
                update_post_meta($id, '_wpcarve_enabled', '1');
                foreach ($contents as $content) {
                    (new FrontmatterMeta())->onSave($id, $this->post($id, $content));
                }
            };

            $save($id, $with, $with);
            $this->assertSame($text, get_post_meta($id, $key, true));
            $save($id, $without);
            $this->assertFalse(metadata_exists('post', $id, $key), 'written here and unchanged');

            update_post_meta($id, $key, wp_slash($text));
            $save($id, $without);
            $this->assertSame($text, get_post_meta($id, $key, true), 'the record went with the copy');

            // No record: an author had the same text, or the post was saved before there was one.
            $save($id + 1, $without);
            update_post_meta($id + 1, $key, wp_slash($text));
            $save($id + 1, $with, $with, $without);
            $this->assertSame($text, get_post_meta($id + 1, $key, true), 'the same text stood there before');

            $save($id + 2, $with);
            update_post_meta($id + 2, $key, 'Typed in the plugin');
            $save($id + 2, $without);
            $this->assertSame('Typed in the plugin', get_post_meta($id + 2, $key, true), 'changed since');

            // The author types the next description before the frontmatter has it.
            $save($id + 3, "---\ndescription: First\n---\n\nFirst\n");
            update_post_meta($id + 3, $key, wp_slash($text));
            $save($id + 3, $with, $without);
            $this->assertSame($text, get_post_meta($id + 3, $key, true), 'typed while another one was ours');
        }
    }

    public function testADescriptionIsNotRecordedForAnSeoPluginThatIsOff(): void
    {
        update_post_meta(10, '_wpcarve_enabled', '1');
        update_post_meta(10, '_yoast_wpseo_metadesc', 'First');
        (new FrontmatterMeta())->onSave(10, $this->post(10, "---\ndescription: First\n---\n\nFirst\n"));
        (new FrontmatterMeta())->onSave(10, $this->post(10, "Second\n"));

        $this->assertSame('First', get_post_meta(10, '_yoast_wpseo_metadesc', true));
    }

    public function testACopyIsClearedWhileItsSeoPluginIsOff(): void
    {
        update_post_meta(11, '_wpcarve_enabled', '1');
        update_post_meta(11, '_yoast_wpseo_metadesc', 'First');
        update_post_meta(11, '_wpcarve_yoast_description', 'First');
        (new FrontmatterMeta())->onSave(11, $this->post(11, "Second\n"));

        $this->assertFalse(metadata_exists('post', 11, '_yoast_wpseo_metadesc'));
        $this->assertFalse(metadata_exists('post', 11, '_wpcarve_yoast_description'));
    }

    public function testAnEditedCopyIsNoLongerRecordedWhileItsSeoPluginIsOff(): void
    {
        update_post_meta(12, '_wpcarve_enabled', '1');
        update_post_meta(12, '_yoast_wpseo_metadesc', 'Edited');
        update_post_meta(12, '_wpcarve_yoast_description', 'First');
        (new FrontmatterMeta())->onSave(12, $this->post(12, "---\ndescription: First\n---\n\nFirst\n"));
        update_post_meta(12, '_yoast_wpseo_metadesc', 'First');
        (new FrontmatterMeta())->onSave(12, $this->post(12, "Second\n"));

        $this->assertSame('First', get_post_meta(12, '_yoast_wpseo_metadesc', true));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testATextStoredByAFilterInsteadIsNotRecorded(): void
    {
        define('WPSEO_VERSION', '1');
        add_filter('update_post_metadata', static function (mixed $check, int $id, string $key): mixed {
            if ($key !== '_yoast_wpseo_metadesc') {
                return $check;
            }
            $GLOBALS['_wpcarve_test_meta'][$id][$key] = 'From the filter';

            return false;
        }, 10, 3);
        update_post_meta(13, '_wpcarve_enabled', '1');
        (new FrontmatterMeta())->onSave(13, $this->post(13, "---\ndescription: First\n---\n\nFirst\n"));
        (new FrontmatterMeta())->onSave(13, $this->post(13, "Second\n"));

        $this->assertSame('From the filter', get_post_meta(13, '_yoast_wpseo_metadesc', true));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testARefusedWriteKeepsTheRecordOnlyOfAnUnchangedField(): void
    {
        define('WPSEO_VERSION', '1');
        $first = "---\ndescription: First\n---\n\nFirst\n";
        $second = "---\ndescription: Second\n---\n\nSecond\n";
        foreach ([14 => 'From the filter', 15 => null] as $id => $replacement) {
            update_post_meta($id, '_wpcarve_enabled', '1');
            (new FrontmatterMeta())->onSave($id, $this->post($id, $first));
            add_filter('update_post_metadata', static function (mixed $check, int $post, string $key) use ($id, $replacement): mixed {
                if ($key !== '_yoast_wpseo_metadesc' || $post !== $id) {
                    return $check;
                }
                $GLOBALS['_wpcarve_test_meta'][$id][$key] = $replacement ?? $GLOBALS['_wpcarve_test_meta'][$id][$key];

                return false;
            }, 10, 3);
            (new FrontmatterMeta())->onSave($id, $this->post($id, $second));
            $this->assertSame($replacement === null ? 'First' : '', get_post_meta($id, '_wpcarve_yoast_description', true));
        }
        $GLOBALS['_wpcarve_test_meta'][14]['_yoast_wpseo_metadesc'] = 'First';
        foreach ([14, 15] as $id) {
            (new FrontmatterMeta())->onSave($id, $this->post($id, "Third\n"));
        }

        $this->assertSame('First', get_post_meta(14, '_yoast_wpseo_metadesc', true), 'typed by an author after the filter');
        $this->assertFalse(metadata_exists('post', 15, '_yoast_wpseo_metadesc'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testARecordThatCannotBeReplacedIsDropped(): void
    {
        define('WPSEO_VERSION', '1');
        update_post_meta(16, '_wpcarve_enabled', '1');
        (new FrontmatterMeta())->onSave(16, $this->post(16, "---\ndescription: First\n---\n\nFirst\n"));
        update_post_meta(16, '_yoast_wpseo_metadesc', 'Edited');
        add_filter(
            'update_post_metadata',
            static fn (mixed $check, int $post, string $key): mixed => $key === '_wpcarve_yoast_description' ? false : $check,
            10,
            3,
        );
        (new FrontmatterMeta())->onSave(16, $this->post(16, "---\ndescription: Second\n---\n\nSecond\n"));
        update_post_meta(16, '_yoast_wpseo_metadesc', 'First');
        (new FrontmatterMeta())->onSave(16, $this->post(16, "Third\n"));

        $this->assertSame('First', get_post_meta(16, '_yoast_wpseo_metadesc', true));
    }

    public function testDerivedFieldsKeepTheirBackslashes(): void
    {
        update_post_meta(9, '_wpcarve_enabled', '1');
        (new FrontmatterMeta())->onSave(9, $this->post(9, "---\nexcerpt: In C:\\Tools\ndescription: Use C:\\Tools\n---\n\nText\n"));

        $this->assertSame('In C:\\Tools', get_post_meta(9, '_wpcarve_excerpt', true));
        $this->assertSame('Use C:\\Tools', get_post_meta(9, '_wpcarve_seo_description', true));
    }

    public function testDisabledPostIsIgnored(): void
    {
        // _wpcarve_enabled is not set: the hook must do nothing.
        (new FrontmatterMeta())->onSave(5, $this->post(5, "---yaml\ndescription: x\n---\n\nBody\n"));

        $this->assertSame('', get_post_meta(5, '_wpcarve_frontmatter', true));
    }

    /**
     * The shapes of the front matter cases of the specification, with a key in the block.
     *
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function leadingBlocks(): array
    {
        $body = "\nText\n\n---\n\nk: later\n\n---yaml\nk: last\n---\n";

        return [
            'bare opener' => ["---\nk: v\n---\n" . $body, ['k' => 'v']],
            'glued format' => ["---toml\nk = \"v\"\n---\n" . $body, ['k' => 'v']],
            'format after a space' => ["--- toml\nk = \"v\"\n---\n" . $body, ['k' => 'v']],
            'format with capitals is unknown' => ["---JSON\n{\"k\": 1}\n---\n" . $body, []],
            'format of a digit' => ["---1\nk: v\n---\n" . $body, ['k' => 'v']],
            'spaces and tabs after both lines' => ["---yaml \t\nk: v\n--- \t\n" . $body, ['k' => 'v']],
            'CRLF' => [str_replace("\n", "\r\n", "---yaml\nk: v\n---\n" . $body), ['k' => 'v']],
            'CRLF after the closer only' => ["---\nk: v\n---\r\n" . $body, ['k' => 'v']],
            'a lone CR ends no line' => ["---\nk: v\n---\rj: w\n---\n" . $body, ['k' => "v", 'j' => 'w']],
            'nothing after the closer' => ["---\nk: v\n---", ['k' => 'v']],
            'an empty block' => ["---\n---\n" . $body, []],
            'a closer with text or indent is no closer' => ["---\nk: v\n---x\n ---\n----\nj: w\n---\n" . $body, ['k' => 'v', 'j' => 'w']],
            'unclosed' => ["---yaml\nk: v\n\nj: w\n", ['k' => 'v', 'j' => 'w']],
            'below attribute lines' => ["{#meta}\n---yaml\nk: v\n---\n" . $body, ['k' => 'v']],
            'below a blank line' => ["\n---yaml\nk: v\n---\n" . $body, ['k' => 'v']],
            'a bare opener after line 1' => ["\n---\nk: v\n---\n", []],
            'a name with a hyphen' => ["---x-y\nk: v\n---\n", []],
            'two spaces before the name' => ["---  yaml\nk: v\n---\n", []],
            'four hyphens' => ["----\nk: v\n---\n", []],
            'an indented opener' => [" ---\nk: v\n---\n", []],
            'a byte order mark' => ["\u{FEFF}---\nk: v\n---\n" . $body, ['k' => 'v']],
        ];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('leadingBlocks')]
    public function testOnlyTheLeadingBlockIsRead(string $content, array $expected): void
    {
        $this->assertSame($expected, (new FrontmatterMeta())->extract($content));
    }

    public function testReadingTheFrontmatterDoesNotParseTheWholePost(): void
    {
        $meta = new FrontmatterMeta();
        $head = "---yaml\nk: v\n---\n\n";
        $meta->extract($head);
        $content = $head . str_repeat("Some *bold* text with [a link](https://example.com/).\n\n", 2400);
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $this->assertSame(['k' => 'v'], $meta->extract($content));
        $this->assertLessThan(strlen($content), memory_get_peak_usage() - $before);
    }
}
