<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\TestCase;
use WpCarve\Converter;

final class Engine021TextTest extends TestCase
{
    public function testLongArrowsAndLiteralAnglePair(): void
    {
        $converter = new Converter([]);

        self::assertSame(
            "<p>a &lt;=&gt; b</p>\n<p>⟶ ⟵ ⟷ ⟹ ⟸ ⟺</p>",
            $converter->toHtml("a <=> b\n\n---> <--- <---> ===> <=== <===>\n"),
        );
    }

    public function testPlainTextUsesConfiguredTabNormalization(): void
    {
        $converter = new Converter(['normalize_tabs' => true, 'tab_width' => 4]);

        self::assertSame('a    b', $converter->toText("```\na\tb\n```\n"));
    }
}
