<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Keeps `[carve]…[/carve]` out of an import or the render of the text around it.
 *
 * The source between the tags is a Carve document of its own, which WordPress
 * renders when it runs the shortcode. A placeholder word takes its place.
 */
final class ShortcodeRegions
{
    /**
     * Placeholder => opening tag and source.
     *
     * @var array<string, array{string, string}>
     */
    private array $regions = [];

    private string $word = 'wpcarveregion';

    public readonly string $masked;

    public function __construct(string $content)
    {
        while (stripos($content, $this->word) !== false) {
            $this->word .= 'x';
        }
        $this->masked = Settings::get('enable_shortcode') ? $this->mask($content) : $content;
    }

    /**
     * Put the regions back as they were written.
     */
    public function restore(string $text): string
    {
        return $this->replace($text, static fn (string $tag, string $source): string => $tag . $source . '[/carve]');
    }

    /**
     * Put the regions back into rendered HTML for WordPress to run. The source
     * may stand in an attribute there; restoreShortcodeSource() decodes it.
     */
    public function restoreInHtml(string $html): string
    {
        return $this->replace($html, static fn (string $tag, string $source): string => str_replace(
            ['<', '>', '"', "'"],
            ['&lt;', '&gt;', '&quot;', '&#039;'],
            '[carve]' . $source . '[/carve]',
        ));
    }

    /**
     * @param string $text
     * @param callable(string, string): string $write Gets the opening tag and the source.
     */
    public function replace(string $text, callable $write): string
    {
        if ($this->regions === []) {
            return $text;
        }

        return (string)preg_replace_callback(
            '/' . $this->word . '\d+z/',
            fn (array $m): string => isset($this->regions[$m[0]]) ? $write(...$this->regions[$m[0]]) : $m[0],
            $text,
        );
    }

    /**
     * Whether every region still has exactly one place.
     */
    public function keptIn(string $text): bool
    {
        preg_match_all('/' . $this->word . '\d+z/', $text, $m);

        return count($m[0]) === count($this->regions) && array_diff(array_keys($this->regions), $m[0]) === [];
    }

    /**
     * A scan instead of one pattern: a long source would exceed the backtrack
     * limit of PCRE. The engine writers escape the slash of the closing tag.
     */
    private function mask(string $content): string
    {
        if (
            preg_match_all('#\[\\\\?/carve\]#', $content, $closing, PREG_OFFSET_CAPTURE) < 1
            || preg_match_all('#\[carve(?:\s[^\[\]]*+)?(?<!/)\]#', $content, $opening, PREG_OFFSET_CAPTURE) < 1
        ) {
            return $content;
        }
        $out = '';
        $end = 0;
        $next = 0;
        foreach ($opening[0] as [$tag, $offset]) {
            if ($offset < $end) {
                continue;
            }
            $start = $offset + strlen($tag);
            while (isset($closing[0][$next]) && $closing[0][$next][1] < $start) {
                $next++;
            }
            if (!isset($closing[0][$next])) {
                break;
            }
            [$close, $stop] = $closing[0][$next];
            $after = $stop + strlen($close);
            // `[[carve]…[/carve]]` is text, unless the outer brackets are a link.
            if ($offset > 0 && $content[$offset - 1] === '[' && preg_match('/\G\](?!\()/', $content, $m, 0, $after) === 1) {
                $out .= substr($content, $end, $after - $end);
                $end = $after;

                continue;
            }
            $key = $this->word . count($this->regions) . 'z';
            $this->regions[$key] = [$tag, substr($content, $start, $stop - $start)];
            $out .= substr($content, $end, $offset - $end) . $key;
            $end = $after;
        }

        return $out . substr($content, $end);
    }
}
