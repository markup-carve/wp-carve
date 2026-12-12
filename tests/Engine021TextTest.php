<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\TestCase;
use WpCarve\Converter;

final class Engine021TextTest extends TestCase
{
    public function testPlainTextUsesConfiguredTabNormalization(): void
    {
        $converter = new Converter(['normalize_tabs' => true, 'tab_width' => 4]);

        self::assertSame('a    b', $converter->toText("```\na\tb\n```\n"));
    }
}
