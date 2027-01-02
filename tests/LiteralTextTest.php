<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpCarve\Blocks\CarveBlock;
use WpCarve\Blocks\SlidesBlock;
use WpCarve\Converter;
use WpCarve\LiteralText;
use WpCarve\Settings;

class LiteralTextTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['smart_typography' => false];
        $GLOBALS['shortcode_tags'] = ['gallery' => 'strlen'];
        wpcarve_test_set_post(1, []);
    }

    protected function tearDown(): void
    {
        $GLOBALS['_wpcarve_test_options'] = [];
        unset($GLOBALS['shortcode_tags'], $GLOBALS['_wpcarve_test_current_post']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function textProvider(): array
    {
        return [
            'quotes' => ["<p>\"a\" 'b' ``</p>", '<p>&#34;a&#34; &#39;b&#39; &#96;&#96;</p>'],
            'ellipsis and full stop' => ['<p>a... b.</p>', '<p>a&#46;.. b.</p>'],
            'dashes' => ['<p>a -- b---c - d e-f</p>', '<p>a &#45;&#45; b&#45;&#45;&#45;c &#45; d e-f</p>'],
            'dash next to a tag' => ['<b>a</b>- b', '<b>a</b>&#45; b'],
            'dash next to a no-break space' => ["a\u{A0}- b", "a\u{A0}&#45; b"],
            'times and trademark' => ['<p>9x9 ax9 (tm) (b)</p>', '<p>9&#120;9 ax9 &#40;tm) (b)</p>'],
            'attributes and comments' => ['<a title="a -- b">x</a><!-- "c" -->', '<a title="a -- b">x</a><!-- "c" -->'],
            'code' => ['<pre class="x"><code>"a"</code> "b"</pre>"c"', '<pre class="x"><code>"a"</code> "b"</pre>&#34;c&#34;'],
            'shortcode' => ['[gallery ids="1,2"] [other a="b"]', '[gallery ids="1,2"] [other a=&#34;b&#34;]'],
            'nothing to protect' => ['<p>ä &amp; b</p>', '<p>ä &amp; b</p>'],
        ];
    }

    #[DataProvider('textProvider')]
    public function testWritesTheCharactersOfWptexturizeAsEntities(string $html, string $expected): void
    {
        $this->assertSame($expected, LiteralText::protect($html));
        $this->assertSame(html_entity_decode($html), html_entity_decode($expected));
    }

    public function testLeavesTheTextAloneWithSmartTypographyOn(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['smart_typography' => true];

        $this->assertSame('<p>"a"</p>', LiteralText::protect('<p>"a"</p>'));
    }

    public function testKeepsFormulasAsWrittenWithSmartTypographyOn(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['smart_typography' => true];

        $this->assertSame(
            '<p>"a" - <span class="math inline" role="math">\(a &#45; f&#39;(3&#120;3)\)</span> - <span class="mathematics">b - c</span></p>',
            LiteralText::protect('<p>"a" - <span class="math inline" role="math">\(a - f\'(3x3)\)</span> - <span class="mathematics">b - c</span></p>'),
        );
        $styled = '<p><span class="math">3x3 <strong>grid</strong> 4x4</span></p>';
        $this->assertSame($styled, LiteralText::protect($styled), 'a span that an author gave the class');
        $this->assertStringContainsString('<span class="math inline" role="math">\(a &#45; b\)</span> - c', (new CarveBlock(new Converter(Settings::all())))->render(['carve' => '$`a - b` - c']));
    }

    public function testKeepsShortcodesInCodeAsWritten(): void
    {
        $html = '<p>[a] <code>[a]</code> [b]</p><pre class="x"><code>[a] <span>[/a]</span></code></pre><pre class="mermaid">A[b]</pre><p>[c]</p>';
        foreach ([true, false] as $smart) {
            $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['smart_typography' => $smart];

            $this->assertSame(
                '<p>[a] <code>&#x5B;a]</code> [b]</p><pre class="x"><code>&#x5B;a] <span>&#x5B;/a]</span></code></pre><pre class="mermaid">A&#x5B;b]</pre><p>[c]</p>',
                LiteralText::protect($html),
            );
        }
        $this->assertSame('<code>&#x5B;a]</CODE> [b] <PRE>&#x5B;a]</PRE>', LiteralText::protect('<code>[a]</CODE> [b] <PRE>[a]</PRE>'));
        $long = '<pre><code>' . str_repeat('[x] &lt; <i>y</i> ', 200000) . '</code></pre>[carve]';
        $this->assertSame(1, substr_count(LiteralText::protect($long), '['));
    }

    public function testBlocksAreProtected(): void
    {
        $converter = new Converter(Settings::all());
        $attributes = ['carve' => '"hello" ... --'];

        $this->assertSame('<div class="wpcarve"><p>&#34;hello&#34; &#46;.. &#45;&#45;</p></div>', (new CarveBlock($converter))->render($attributes));
        $this->assertStringContainsString('<p>&#34;hello&#34; &#46;.. &#45;&#45;</p>', (new SlidesBlock($converter))->render($attributes));
    }
}
