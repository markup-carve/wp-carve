<?php

declare(strict_types=1);

// phpcs:disable -- WordPress registry stub uses core method names and a global namespace.

namespace {
    if (!function_exists('serialize_blocks')) {
        function serialize_blocks(array $blocks): string
        {
            $block = $blocks[0];

            return '<!-- wp:carve/markup -->' . $block['innerHTML'] . '<!-- /wp:carve/markup -->';
        }
    }

    if (!function_exists('serialize_block')) {
        function serialize_block(array $block): string
        {
            return '<!-- wp:' . $block['blockName'] . ' ' . json_encode($block['attrs']) . ' /-->';
        }
    }

    if (!function_exists('wp_is_post_autosave')) {
        function wp_is_post_autosave(int $postId): bool
        {
            return false;
        }
    }

    if (!class_exists('WP_Block_Type_Registry')) {
        class WP_Block_Type_Registry
        {
            public static function get_instance(): self
            {
                return new self();
            }

            public function get_registered(string $name): ?object
            {
                if ($name !== 'carve/markup') {
                    return null;
                }
                return (object) ['render_callback' => static fn (array $attrs): string => '<div><h1>' . htmlspecialchars($attrs['carve']) . '</h1></div>'];
            }
        }
    }
}

namespace WpCarve\Test {
    use PHPUnit\Framework\TestCase;
    use ReflectionMethod;
    use WpCarve\Admin\ImportExport;
    use WpCarve\Admin\PostEditor;
    use WpCarve\Blocks\DeactivationConverter;
    use WpCarve\Blocks\FallbackContent;
    use WpCarve\Converter;

    final class FallbackContentTest extends TestCase
    {
        public function testRefreshPostWritesRenderedFallback(): void
        {
            \wpcarve_test_set_post(9941, ['post_content' => '<!-- wp:carve/markup {"carve":"Saved"} /-->']);
            $fallback = new FallbackContent();
            self::assertTrue($fallback->refreshPost(9941));
            self::assertStringContainsString('<h1>Saved</h1>', \get_post(9941)->post_content);
        }

        public function testRefreshesSavedHtmlAndPreservesSource(): void
        {
            $method = new ReflectionMethod(FallbackContent::class, 'refreshBlock');
            $block = [
                'blockName' => 'carve/markup',
                'attrs' => ['carve' => 'New source'],
                'innerBlocks' => [],
                'innerHTML' => '<div>Old render</div>',
                'innerContent' => ['<div>Old render</div>'],
            ];
            $fallback = new FallbackContent();
            self::assertTrue($method->invokeArgs($fallback, [&$block]));
            self::assertSame('<div><h1>New source</h1></div>', $block['innerHTML']);
            self::assertSame([$block['innerHTML']], $block['innerContent']);
            self::assertSame('New source', $block['attrs']['carve']);
            self::assertFalse($method->invokeArgs($fallback, [&$block]));
        }

        public function testTheEditorLoadsCarveBlocksWithoutFallbackHtml(): void
        {
            $raw = '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->'
                . '<!-- wp:carve/markup {"carve":"# A \\u002d\\u002d\\u003e"} --><div class="wpcarve"><h1>A</h1></div><!-- /wp:carve/markup -->'
                . '<!-- wp:carve/admonition {"carve":"b"} -->' . "\n<aside>b</aside>\n" . '<!-- /wp:carve/admonition -->'
                . '<!-- wp:carve/markup {"carve":"c"} /-->';
            $expected = '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->'
                . '<!-- wp:carve/markup {"carve":"# A \\u002d\\u002d\\u003e"} /-->'
                . '<!-- wp:carve/admonition {"carve":"b"} /-->'
                . '<!-- wp:carve/markup {"carve":"c"} /-->';
            self::assertSame($expected, FallbackContent::withoutFallback($raw));

            $edit = new \WP_REST_Request();
            $edit->set_param('context', 'edit');
            $response = (new FallbackContent())->stripForEditor(new \WP_REST_Response(['content' => ['raw' => $raw, 'rendered' => 'r']]), null, $edit);
            self::assertSame(['raw' => $expected, 'rendered' => 'r'], $response->get_data()['content']);

            $view = new \WP_REST_Request();
            $view->set_param('context', 'view');
            $kept = (new FallbackContent())->stripForEditor(new \WP_REST_Response(['content' => ['raw' => $raw]]), null, $view);
            self::assertSame($raw, $kept->get_data()['content']['raw']);
        }

        public function testTheEditorKeepsTheBlocksBetweenCarveBlocks(): void
        {
            $middle = "\n</div><!-- /wp:group -->\n<!-- wp:paragraph {\"align\":\"center\"} -->\n<p>Keep</p>\n<!-- /wp:paragraph -->\n<!-- wp:spacer {\"height\":\"9px\"} /-->\n";
            $raw = '<!-- wp:group --><div class="wp-block-group">' . "\n"
                . '<!-- wp:carve/markup {"carve":"A"} /-->' . $middle
                . '<!-- wp:carve/markup {"carve":"B"} --><p>B</p><!-- /wp:carve/markup -->' . $middle
                . '<!-- wp:carve/markup {"carve":"C"} /-->';
            self::assertSame(
                str_replace(' --><p>B</p><!-- /wp:carve/markup -->', ' /-->', $raw),
                FallbackContent::withoutFallback($raw),
            );
        }

        public function testTheEditorLoadsABlockWithALargeSource(): void
        {
            $open = '<!-- wp:carve/markup {"carve":"' . str_repeat('a', 520000) . '"}';
            $raw = $open . ' --><p>' . str_repeat('a', 520000) . '</p><!-- /wp:carve/markup -->';
            self::assertSame($open . ' /-->', FallbackContent::withoutFallback($raw));
        }

        public function testTheEditorDropsFallbackHtmlThatHoldsBlockComments(): void
        {
            $raw = '<!-- wp:carve/markup {"carve":"A"} --><!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph --><!-- wp:spacer /--><!-- /wp:carve/markup --><!-- wp:more /-->';
            self::assertSame('<!-- wp:carve/markup {"carve":"A"} /--><!-- wp:more /-->', FallbackContent::withoutFallback($raw));
        }

        public function testAnUnclosedBlockIsLeftAlone(): void
        {
            $raw = '<!-- wp:carve/markup {"carve":"A"} --><!-- wp:carve/markup {"carve":"B"} --><p>B</p><!-- /wp:carve/markup -->';
            self::assertSame(
                '<!-- wp:carve/markup {"carve":"A"} --><!-- wp:carve/markup {"carve":"B"} /-->',
                FallbackContent::withoutFallback($raw),
            );
        }

        public function testRefreshesNestedBlocks(): void
        {
            $method = new ReflectionMethod(FallbackContent::class, 'refreshBlock');
            $block = [
                'blockName' => 'core/group',
                'attrs' => [],
                'innerBlocks' => [
                    ['blockName' => 'carve/markup', 'attrs' => ['carve' => 'Hi'], 'innerBlocks' => [], 'innerHTML' => '', 'innerContent' => []],
                ],
                'innerHTML' => '<div></div>',
                'innerContent' => ['<div>', null, '</div>'],
            ];
            $fallback = new FallbackContent();
            self::assertTrue($method->invokeArgs($fallback, [&$block]));
            self::assertSame('<div><h1>Hi</h1></div>', $block['innerBlocks'][0]['innerHTML']);
            self::assertFalse($method->invokeArgs($fallback, [&$block]));
        }

        public function testACarveDocumentKeepsItsBlockExample(): void
        {
            $source = "```html\n<!-- wp:carve/markup {\"carve\":\"Hi\"} --><p>Hi</p><!-- /wp:carve/markup -->\n```\n";
            \wpcarve_test_set_post(9942, ['post_content' => $source]);
            \update_post_meta(9942, '_wpcarve_enabled', 1);

            self::assertFalse((new FallbackContent())->refreshPost(9942));
            self::assertSame($source, \get_post(9942)->post_content);
            self::assertSame($source, (new ImportExport())->extractSource(\get_post(9942)));
            self::assertSame(0, (new DeactivationConverter())->convertPost(9942)['blocks']);

            $edit = new \WP_REST_Request();
            $edit->set_param('context', 'edit');
            $response = (new FallbackContent())->stripForEditor(new \WP_REST_Response(['content' => ['raw' => $source]]), \get_post(9942), $edit);
            self::assertSame($source, $response->get_data()['content']['raw']);
        }

        public function testAFailedSaveIsNotAnUpdate(): void
        {
            \wpcarve_test_set_post(9943, ['post_content' => '<!-- wp:carve/markup {"carve":"Saved"} /-->']);
            $GLOBALS['_wpcarve_test_update_fails'] = true;
            try {
                self::assertFalse((new FallbackContent())->refreshPost(9943));
            } finally {
                unset($GLOBALS['_wpcarve_test_update_fails']);
            }
        }

        public function testMovingBetweenDocumentAndBlock(): void
        {
            \wpcarve_test_set_post(9944, ['post_content' => 'Moved']);
            \update_post_meta(9944, '_wpcarve_enabled', 1);
            $editor = new PostEditor(new Converter([]));

            $GLOBALS['_wpcarve_test_update_fails'] = true;
            try {
                self::assertFalse($editor->moveToBlock(\get_post(9944)));
                self::assertSame(1, \get_post_meta(9944, '_wpcarve_enabled', true));
            } finally {
                unset($GLOBALS['_wpcarve_test_update_fails']);
            }
            self::assertTrue($editor->moveToBlock(\get_post(9944)));
            self::assertSame('', \get_post_meta(9944, '_wpcarve_enabled', true));
            self::assertStringContainsString('<h1>Moved</h1>', \get_post(9944)->post_content);

            $GLOBALS['_wpcarve_test_update_fails'] = true;
            try {
                self::assertFalse($editor->moveToDocument(9944, 'Moved'));
                self::assertSame('', \get_post_meta(9944, '_wpcarve_enabled', true));
            } finally {
                unset($GLOBALS['_wpcarve_test_update_fails']);
            }
            self::assertTrue($editor->moveToDocument(9944, 'Moved'));
            self::assertSame(1, \get_post_meta(9944, '_wpcarve_enabled', true));
            self::assertSame('Moved', \get_post(9944)->post_content);
        }
    }
}
