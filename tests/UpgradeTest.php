<?php

declare(strict_types=1);

namespace WpCarve\Test;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpCarve\Upgrade\BlockSources;
use WpCarve\Upgrade\CarveCliRunner;
use WpCarve\Upgrade\ContentUpgrader;
use WpCarve\Upgrade\UpgradeResult;
use WpCarve\Upgrade\UpgradeRunner;
use function add_filter;
use function get_comment_meta;
use function get_post;
use function get_post_meta;
use function update_post_meta;
use function wpcarve_test_reset_hooks;
use function wpcarve_test_set_post;

final class UpgradeTest extends TestCase
{
    public function testResultAndBlocks(): void
    {
        self::assertTrue((new UpgradeResult('a', 'b', true, 'explained', []))->writable());
        self::assertFalse((new UpgradeResult('a', 'a', true, 'mismatch', []))->writable());
        $content = 'before<!-- wp:other/block {"x":1} /--><!-- wp:carve/markup {"carve":"héllo \\"friend\\""} /-->middle<!-- wp:carve/markup {"carve":"two"} -->fallback<!-- /wp:carve/markup -->after';
        self::assertSame([0 => 'héllo "friend"', 1 => 'two'], BlockSources::extract($content));
        $updated = BlockSources::replace($content, [1 => 'new "quoted" café']);
        self::assertSame([0 => 'héllo "friend"', 1 => 'new "quoted" café'], BlockSources::extract($updated));
        self::assertStringContainsString('<!-- wp:other/block {"x":1} /-->', $updated);
        self::assertStringContainsString('fallback<!-- /wp:carve/markup -->after', $updated);
    }

    public function testContentDryRunAndWrite(): void
    {
        $GLOBALS['_wpcarve_test_posts'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
        wpcarve_test_set_post(10, ['post_content' => 'old']);
        update_post_meta(10, '_wpcarve_enabled', 1);
        $runner = new class implements UpgradeRunner {
            public function run(array $sources): array
            {
                return ['post:10' => new UpgradeResult('old', 'new', true, 'pass', [])];
            }
        };
        $upgrader = new ContentUpgrader($runner);
        self::assertFalse($upgrader->run(['post' => 10])['post:10']['written']);
        self::assertSame('old', get_post(10)->post_content);
        self::assertTrue($upgrader->run(['post' => 10, 'write' => true])['post:10']['written']);
        self::assertSame('new', get_post(10)->post_content);
        self::assertSame('old', get_post_meta(10, '_wpcarve_pre02_content', true));
        self::assertSame([], $upgrader->run(['post' => 10, 'write' => true]));
        self::assertSame(['post 10' => 'already upgraded'], $upgrader->skipped());
        self::assertSame('old', get_post_meta(10, '_wpcarve_pre02_content', true));
    }

    public function testARerunUpgradesOnlyTheBlocksLeftOver(): void
    {
        $GLOBALS['_wpcarve_test_posts'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
        wpcarve_test_set_post(10, ['post_content' => '<!-- wp:carve/markup {"carve":"a"} /--><!-- wp:carve/slides {"carve":"b"} /-->']);
        $runner = new class implements UpgradeRunner {
            public string $check = 'mismatch';

            public function run(array $sources): array
            {
                return array_map(fn ($source) => new UpgradeResult($source, $source . '2', true, $source === 'b' ? $this->check : 'pass', []), $sources);
            }
        };
        $upgrader = new ContentUpgrader($runner, static fn (int $id): bool => true);
        $rows = $upgrader->run(['post' => 10, 'write' => true]);
        self::assertTrue($rows['block:10:0']['written']);
        self::assertFalse($rows['block:10:1']['written']);
        $runner->check = 'pass';
        $GLOBALS['_wpcarve_test_options'][ContentUpgrader::SINCE_OPTION] = '2026-12-01 00:00:00';
        get_post(10)->post_modified_gmt = '2026-12-02 00:00:00';
        update_post_meta(10, '_wpcarve_02_upgraded_at', '2026-12-02 00:00:00');
        try {
            self::assertSame(['block:10:1'], array_keys($upgrader->run(['write' => true])));
        } finally {
            unset($GLOBALS['_wpcarve_test_options'][ContentUpgrader::SINCE_OPTION]);
        }
        self::assertSame([0 => 'a2', 1 => 'b2'], BlockSources::extract(get_post(10)->post_content));
        self::assertSame([], $upgrader->run(['post' => 10, 'write' => true]));
        self::assertSame(['post 10' => 'already upgraded'], $upgrader->skipped());
    }

    public function testReplacingSourceKeepsEmptyObjects(): void
    {
        $content = '<!-- wp:carve/markup {"carve":"a","metadata":{"bindings":{}},"list":[]} /-->';

        self::assertSame('<!-- wp:carve/markup {"carve":"b","metadata":{"bindings":{}},"list":[]} /-->', BlockSources::replace($content, [0 => 'b']));
    }

    public function testAPostEditedDuringTheRunIsNotOverwritten(): void
    {
        $GLOBALS['_wpcarve_test_posts'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
        wpcarve_test_set_post(10, ['post_content' => 'old']);
        update_post_meta(10, '_wpcarve_enabled', 1);
        $runner = new class implements UpgradeRunner {
            public function run(array $sources): array
            {
                get_post(10)->post_content = 'edited';

                return ['post:10' => new UpgradeResult('old', 'new', true, 'pass', [])];
            }
        };
        $row = (new ContentUpgrader($runner))->run(['post' => 10, 'write' => true])['post:10'];
        self::assertFalse($row['written']);
        self::assertNotNull($row['error']);
        self::assertSame('edited', get_post(10)->post_content);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPostIds(): array
    {
        return ['zero' => ['0'], 'fraction' => ['1.5'], 'exponent' => ['1e1'], 'word' => ['ten']];
    }

    #[DataProvider('invalidPostIds')]
    public function testAnInvalidPostIdIsRefused(string $id): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ContentUpgrader(new class implements UpgradeRunner {
            public function run(array $sources): array
            {
                return [];
            }
        }))->run(['post' => $id, 'comments' => true, 'write' => true]);
    }

    public function testMismatchIsNotWritten(): void
    {
        $GLOBALS['_wpcarve_test_posts'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
        wpcarve_test_set_post(10, ['post_content' => 'old']);
        update_post_meta(10, '_wpcarve_enabled', 1);
        $mismatch = new class implements UpgradeRunner {
            public function run(array $sources): array
            {
                return ['post:10' => new UpgradeResult('old', 'bad', true, 'mismatch', [])];
            }
        };
        self::assertFalse((new ContentUpgrader($mismatch))->run(['post' => 10, 'write' => true])['post:10']['written']);
        self::assertSame('old', get_post(10)->post_content);
    }

    public function testBroadRunsSkipContentSavedSinceThe02UpdateAndScanSyncedPatterns(): void
    {
        $GLOBALS['_wpcarve_test_posts'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
        $GLOBALS['_wpcarve_test_comments'] = [];
        $GLOBALS['_wpcarve_test_options'][ContentUpgrader::SINCE_OPTION] = '2026-12-01 00:00:00';
        wpcarve_test_set_post(10, ['post_content' => '<!-- wp:carve/markup {"carve":"old"} /-->']);
        wpcarve_test_set_post(11, ['post_content' => '<!-- wp:carve/markup {"carve":"= Title"} /-->', 'post_modified_gmt' => '2026-12-02 00:00:00']);
        wpcarve_test_set_post(12, ['post_content' => '<!-- wp:carve/markup {"carve":"pattern"} /-->', 'post_type' => 'wp_block']);
        wpcarve_test_set_post(13, ['post_content' => '<!-- wp:carve/markup {"carve":"history"} /-->', 'post_type' => 'revision']);
        wpcarve_test_set_post(14, ['post_content' => 'plain', 'post_modified_gmt' => '2026-12-02 00:00:00']);
        $runner = new class implements UpgradeRunner {
            public function run(array $sources): array
            {
                return array_map(static fn ($source) => new UpgradeResult($source, $source, false, 'pass', []), $sources);
            }
        };
        $upgrader = new ContentUpgrader($runner);
        try {
            self::assertSame(['block:10:0', 'block:12:0'], array_keys($upgrader->run()));
            self::assertSame(['post 11'], array_keys($upgrader->skipped()));
            self::assertSame(['block:11:0'], array_keys($upgrader->run(['post' => 11])));
        } finally {
            unset($GLOBALS['_wpcarve_test_options'][ContentUpgrader::SINCE_OPTION]);
        }
    }

    public function testCommentApprovalAndRollback(): void
    {
        $GLOBALS['_wpcarve_test_posts'] = [];
        unset($GLOBALS['_wpcarve_budget_comment']);
        $GLOBALS['_wpcarve_test_comments'] = [
            (object)['comment_ID' => 21, 'comment_approved' => '1', 'comment_post_ID' => 5],
            (object)['comment_ID' => 22, 'comment_approved' => '0', 'comment_post_ID' => 5],
            (object)['comment_ID' => 23, 'comment_approved' => '1', 'comment_post_ID' => 6],
        ];
        $GLOBALS['_wpcarve_budget_meta'] = [
            21 => ['_wpcarve_raw' => 'old'],
            22 => ['_wpcarve_raw' => 'old'],
            23 => ['_wpcarve_raw' => 'old'],
        ];
        $runner = new class implements UpgradeRunner {
            public function run(array $sources): array
            {
                return array_map(static fn ($source) => new UpgradeResult($source, 'new', true, 'pass', []), $sources);
            }
        };
        $upgrader = new ContentUpgrader($runner);
        self::assertSame(['comment:21', 'comment:23'], array_keys($upgrader->run(['comments' => true])));
        self::assertSame('old', get_comment_meta(21, '_wpcarve_raw', true));
        self::assertSame(['comment:21', 'comment:22'], array_keys($upgrader->run(['post' => 5, 'comments' => true, 'all_comments' => true, 'write' => true])));
        self::assertSame('new', get_comment_meta(21, '_wpcarve_raw', true));
        self::assertSame('old', get_comment_meta(21, '_wpcarve_raw_pre02', true));
        self::assertSame('old', get_comment_meta(23, '_wpcarve_raw', true));
        self::assertSame(['comment:23'], array_keys($upgrader->run(['comments' => true])));
        self::assertSame(['comment 21' => 'already upgraded'], $upgrader->skipped());
    }

    public function testNothingIsWrittenWithoutABackup(): void
    {
        $GLOBALS['_wpcarve_test_posts'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
        unset($GLOBALS['_wpcarve_budget_comment']);
        wpcarve_test_set_post(10, ['post_content' => 'old']);
        update_post_meta(10, '_wpcarve_enabled', 1);
        $GLOBALS['_wpcarve_test_comments'] = [(object)['comment_ID' => 21, 'comment_approved' => '1', 'comment_post_ID' => 10]];
        $GLOBALS['_wpcarve_budget_meta'] = [21 => ['_wpcarve_raw' => 'old']];
        $runner = new class implements UpgradeRunner {
            public function run(array $sources): array
            {
                return array_map(static fn ($source) => new UpgradeResult($source, 'new', true, 'pass', []), $sources);
            }
        };
        wpcarve_test_reset_hooks();
        $refuse = static fn (mixed $check, int $id, string $key): mixed => in_array($key, ['_wpcarve_pre02_content', '_wpcarve_raw_pre02'], true) ? false : $check;
        add_filter('update_post_metadata', $refuse, 10, 3);
        add_filter('update_comment_metadata', $refuse, 10, 3);

        try {
            $rows = (new ContentUpgrader($runner))->run(['post' => 10, 'comments' => true, 'write' => true]);
        } finally {
            wpcarve_test_reset_hooks();
        }
        self::assertSame(['post:10', 'comment:21'], array_keys($rows));
        foreach ($rows as $row) {
            self::assertFalse($row['written']);
            self::assertStringContainsString('could not be backed up', (string)$row['error']);
        }
        self::assertSame('old', get_post(10)->post_content);
        self::assertSame('old', get_comment_meta(21, '_wpcarve_raw', true));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function awkwardSources(): array
    {
        return [
            'comment closer' => ["a --> b -- c\n"],
            'markup characters' => ["<b>x</b> & y\n"],
            'backslash and quote' => ["path\\to \\\"q\" end\\\n"],
            'unicode and newlines' => ["Größe „x“\n\n= Title\n"],
        ];
    }

    #[DataProvider('awkwardSources')]
    public function testReplaceRoundTripsAwkwardSources(string $source): void
    {
        $content = '<!-- wp:carve/markup {"carve":"old"} /-->';
        $updated = BlockSources::replace($content, [0 => $source]);

        self::assertSame([0 => $source], BlockSources::extract($updated));
        self::assertSame(1, substr_count($updated, '-->'));
        self::assertStringNotContainsString('<b>', $updated);
    }

    public function testMismatchKeepsTheSourceWhileOtherBlocksAreWritten(): void
    {
        $GLOBALS['_wpcarve_test_posts'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
        wpcarve_test_set_post(30, ['post_content' => '<!-- wp:carve/markup {"carve":"a"} /--><!-- wp:carve/markup {"carve":"b"} /-->']);
        $runner = new class implements UpgradeRunner {
            public function run(array $sources): array
            {
                return [
                    'block:30:0' => new UpgradeResult('a', 'A', true, 'pass', []),
                    'block:30:1' => new UpgradeResult('b', 'B', true, 'mismatch', []),
                ];
            }
        };

        $rows = (new ContentUpgrader($runner, static fn (int $id): bool => true))->run(['post' => 30, 'write' => true]);

        self::assertTrue($rows['block:30:0']['written']);
        self::assertFalse($rows['block:30:1']['written']);
        self::assertSame([0 => 'A', 1 => 'b'], BlockSources::extract(get_post(30)->post_content));
    }

    public function testEveryCarveSourceBlockTypeIsUpgraded(): void
    {
        $content = '<!-- wp:carve/admonition {"carve":"a"} /--><!-- wp:carve/code-group {"carve":"b"} /--><!-- wp:carve/table-spans {"carve":"c"} /--><!-- wp:paragraph {"carve":"x"} /-->';

        self::assertSame([0 => 'a', 1 => 'b', 2 => 'c'], BlockSources::extract($content));
        self::assertSame([0 => 'a', 1 => 'B', 2 => 'c'], BlockSources::extract(BlockSources::replace($content, [1 => 'B'])));
    }

    public function testCliRunner(): void
    {
        $modes = [];
        $runner = new CarveCliRunner([PHP_BINARY, __DIR__ . '/fixtures/fake-carve.php'], static function (string $shell) use (&$modes): array {
            preg_match_all("/'([^']+\\.crv)'/", $shell, $files);
            foreach ($files[1] as $file) {
                $modes[] = fileperms($file) & 0777;
            }
            exec($shell, $output, $exit);

            return [$exit, implode("\n", $output)];
        });
        $result = $runner->run(['first' => 'old'])['first'];
        self::assertSame('new', $result->output);
        self::assertSame('pass', $result->check);
        self::assertTrue($result->changed);
        self::assertSame([0600], $modes);
    }
}
