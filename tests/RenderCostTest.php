<?php

declare(strict_types=1);

namespace WpCarve\Test;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WpCarve\Converter;
use WpCarve\PartIds;
use WpCarve\Settings;

final class RenderCostTest extends TestCase
{
    protected function tearDown(): void
    {
        wpcarve_test_reset_hooks();
    }

    private static function article(string $end = ''): string
    {
        $section = "# Part %d\n\nSome *bold* and /italic/ text with `code` and [a link](https://example.com/).\n\n"
            . "- one\n- two\n\n|= a |= b |\n| 1 | 2 |\n\n> A quote.\n\n```php\necho 1;\n```\n\n";

        return implode('', array_map(static fn (int $i): string => sprintf($section, $i), range(1, 200))) . $end;
    }

    /**
     * @return array{string, int}
     */
    private static function measured(callable $render): array
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $html = $render();

        return [$html, memory_get_peak_usage() - $before];
    }

    /**
     * @param array<string, mixed> $settings
     * @param string $end
     * @param float $factor
     */
    #[DataProvider('renders')]
    public function testAPostNeedsLittleMoreMemoryThanTheLibrary(array $settings, string $end, float $factor): void
    {
        $source = self::article($end);
        $converter = new Converter($settings + Settings::defaults());
        // Loads the classes both renders need.
        $converter->toStoredHtml("# a\n\nb\n" . $end, bibliography: [], idPrefix: 'p-');
        [, $library] = self::measured(static fn (): string => Carve::render($source));

        [$html, $plugin] = self::measured(static fn (): string => $converter->toStoredHtml($source, bibliography: [], idPrefix: PartIds::forPost(1, $source)));

        $this->assertStringContainsString('Part 200', $html);
        $this->assertLessThan($factor * $library, $plugin);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, float}>
     */
    public static function renders(): iterable
    {
        yield 'default settings' => [[], '', 2.0];
        yield 'a span key' => [[], "[Ctrl]{kbd}\n", 3.0];
        yield 'charts on' => [['chart_enabled' => true], '', 2.0];
        yield 'wiki links on' => [['wikilinks_enabled' => true], '', 3.0];
    }

    #[DataProvider('features')]
    public function testAFeatureTheSourceUsesStillApplies(string $source, string $expected): void
    {
        $html = (new Converter(['chart_enabled' => true] + Settings::defaults()))->toStoredHtml($source, bibliography: [], idPrefix: 'p-');

        $this->assertStringContainsString($expected, $html);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function features(): iterable
    {
        foreach (['samp', 'var', 'cite', 'dfn', 'q', 'kbd', 'abbr', 'time'] as $key) {
            yield $key => ['[a]{' . $key . '}', '<' . $key];
        }

        yield 'a key after others' => ['[a]{#x title="}{" .c samp .d}', '<samp id="x"'];
        yield 'a key with a value' => ['[a]{.c dfn="b"}', '<dfn title="b"'];
        yield 'a key in a second block' => ['[a]{#x}{q}', '<q id="x"'];
        yield 'a key beside a citation list' => ["[a]{q} :cite[x]\n\n::: references\n\n:: x\n:  Foo\n\n:::\n", '<q>a</q> ['];
        yield 'a list without a citation' => ["> ::::   bibliography\n> :: x\n>    Foo\n> ::::\n", '<ol class="references">'];
        yield 'a chart table' => ["{chart=bar}\n|= a |= b |\n| x | 1 |\n", 'class="chart-figure"'];
    }

    public function testAnExtensionOfTheSiteMayAddSpanKeys(): void
    {
        $edit = static fn ($view) => Carve::parse("[a]{samp}\n");
        add_filter('wpcarve_extensions', static fn (array $extensions): array => [
            ...$extensions,
            new ExtensionDefinition('site.edit', '1', documentTransform: $edit),
        ]);

        $html = (new Converter(Settings::defaults()))->toHtml("Text.\n", bibliography: []);

        $this->assertSame('<p><samp>a</samp></p>', trim($html));
    }
}
