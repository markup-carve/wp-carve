<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use WpCarve\Blocks\SlidesBlock;
use WpCarve\Converter;

#[UsesClass(SlidesBlock::class)]
class SlidesBlockTest extends TestCase
{
    public function testRenderSplitsSlidesOutsideCodeFences(): void
    {
        $block = new SlidesBlock(new Converter([]));
        $source = "# One\n\n```text\n---\n```\n\n---\n\n## Two";

        $html = $block->render([
            'align' => 'wide',
            'carve' => $source,
            'layout' => 'wide',
            'theme' => 'night',
        ]);

        $this->assertStringContainsString('wpcarve-slides--night', $html);
        $this->assertStringContainsString('wpcarve-slides--wide', $html);
        $this->assertStringContainsString('alignwide', $html);
        $this->assertStringContainsString('data-count="2"', $html);
        $this->assertSame(2, substr_count($html, 'data-slide="'));
        $this->assertStringContainsString('class="language-text"', $html);
        $this->assertStringContainsString("---\n</code>", $html);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function decks(): iterable
    {
        yield 'a shorter fence in a code sample' => ["````\n```\n---\n```\n````\n\n---\n\n= End", 2];
        yield 'a run with text closes nothing' => ["```\n```php\n---\n```\n\n---\n\n= End", 2];
        yield 'a longer run closes' => ["```\n---\n`````\n\n---\n\n= End", 2];
        yield 'a code span at the start of a line' => ["```a``` b\n\n---\n\n= End", 2];
        yield 'tildes are text' => ["~~~\n\n---\n\nb\n\n---\n\n= End", 3];
        yield 'a comment block' => ["a\n\n%%%\n---\n```\n%%%\n\n---\n\n= End", 2];
        yield 'CRLF' => ["````\r\n```\r\n---\r\n````\r\n\r\n---\r\n\r\n= End", 2];
    }

    #[DataProvider('decks')]
    public function testOnlyASeparatorOutsideCodeStartsASlide(string $source, int $slides): void
    {
        $html = (new SlidesBlock(new Converter([])))->render(['carve' => $source]);

        $this->assertStringContainsString('data-count="' . $slides . '"', $html);
        $this->assertStringContainsString('<h1 id="End">End</h1>', $html);
    }
}
