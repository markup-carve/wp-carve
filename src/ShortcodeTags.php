<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The `[carve]` tags inside stored Carve source.
 *
 * Its text is Carve with or without them. WordPress would run the shortcode on
 * the rendered HTML, which renders the content again without its markup.
 */
final class ShortcodeTags
{
    /**
     * An empty comment: no output, but it still opens a list item.
     *
     * @var string
     */
    private const COMMENT = '{%%}';

    /**
     * Replace every `[carve]…[/carve]`. The engine writers escape the slash of
     * the closing tag, and `[[carve]…[/carve]]` is text. A scan instead of one
     * pattern, because a long source would exceed the backtrack limit of PCRE.
     *
     * @param string $content
     * @param callable(string, string, int): string $replace Gets the opening tag, the source and the offset.
     */
    public static function replace(string $content, callable $replace): string
    {
        if (
            preg_match_all('#\[\\\\?/carve\]#', $content, $closing, PREG_OFFSET_CAPTURE) < 1
            || preg_match_all('#(?<!\[)\[carve(?:\s[^\[\]]*+)?(?<!/)\]#', $content, $opening, PREG_OFFSET_CAPTURE) < 1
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
            $out .= substr($content, $end, $offset - $end) . $replace($tag, substr($content, $start, $stop - $start), $offset);
            $end = $stop + strlen($close);
        }

        return $out . substr($content, $end);
    }

    public static function hide(string $carve): string
    {
        if (!Settings::get('enable_shortcode')) {
            return $carve;
        }

        return self::replace($carve, static fn (string $tag, string $source): string => self::COMMENT . $source . self::COMMENT);
    }

    /**
     * Code shows the comment as text.
     */
    public static function clean(string $html, string $carve): string
    {
        return str_contains($carve, self::COMMENT) ? $html : str_replace(self::COMMENT, '', $html);
    }
}
