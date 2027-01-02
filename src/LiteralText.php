<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Keeps wptexturize away from formulas, and from all rendered text while smart typography is off,
 * and do_shortcode away from code.
 *
 * WordPress texturizes a post in `the_content` and a block theme's whole page
 * once more, with no hook after it. So the characters it looks for are written
 * as entities: a browser shows the same text and no other markup is affected.
 */
final class LiteralText
{
    /**
     * What wptexturize replaces: quotes, ellipses, dashes, `9x9` and `(tm)`.
     *
     * @var string
     */
    private const CHARACTERS = '/["\'`]|\.(?=\.\.)|-(?=-)|(?<=-)-|(?<=\A|\s|\xC2\xA0|&nbsp;)-(?=\z|\s|\xC2\xA0|&nbsp;)|(?<=\d)x(?=\d)|(?<=\s)\((?=tm\))/';

    /**
     * Elements wptexturize skips by itself.
     *
     * @var string
     */
    private const SKIPPED = '#^<(/?)(?:pre|code|kbd|style|script|tt)(?=[\s>])#';

    /**
     * The opening tag of a formula and its text.
     *
     * @var string
     */
    private const MATH = '#(<span(?=[^>]*\sclass="(?:[^"]*\s)?math[\s"])[^>]*>)(\\\\[(\[][^<]*)#';

    /**
     * A code element with its text. Nothing in here backtracks, as a sample may be long.
     *
     * @var string
     */
    private const CODE = '#<(pre|code)(?=[\s>])[^<]*+(?:<(?!/\1>)[^<]*+)*+#i';

    public static function protect(string $html): string
    {
        if ($html === '') {
            return $html;
        }
        if (str_contains($html, '[')) {
            // Hexadecimal, since do_shortcode() turns `&#91;` back into a bracket.
            $html = preg_replace_callback(self::CODE, static fn (array $m): string => str_replace('[', '&#x5B;', $m[0]), $html) ?? $html;
        }
        if (Settings::get('smart_typography')) {
            return (string)preg_replace_callback(self::MATH, static fn (array $m): string => $m[1] . self::encode($m[2]), $html);
        }

        $parts = preg_split('/(<!--.*?-->|<[^>]*>' . self::shortcodes($html) . ')/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $html;
        }
        $skipped = 0;
        foreach ($parts as $index => $part) {
            // Every second part is a tag, a comment or a shortcode.
            if ($index % 2 === 1) {
                if (preg_match(self::SKIPPED, $part, $m) === 1) {
                    $skipped = max(0, $skipped + ($m[1] === '' ? 1 : -1));
                }

                continue;
            }
            if ($skipped === 0) {
                $parts[$index] = self::encode($part);
            }
        }

        return implode('', $parts);
    }

    private static function encode(string $text): string
    {
        return (string)preg_replace_callback(self::CHARACTERS, static fn (array $m): string => '&#' . ord($m[0]) . ';', $text);
    }

    /**
     * Shortcodes run later and need the quotes of their attributes.
     */
    private static function shortcodes(string $html): string
    {
        $registered = array_keys((array)($GLOBALS['shortcode_tags'] ?? []));
        if ($registered === [] || preg_match_all('@\[/?([^<>&/\[\]\x00-\x20=]++)@', $html, $m) === 0) {
            return '';
        }
        $names = array_map(static fn (string $name): string => preg_quote($name, '/'), array_intersect($registered, $m[1]));

        return $names === [] ? '' : '|\[[\/\[]?(?:' . implode('|', $names) . ')(?=[\s\]\/])(?:[^\[\]<>]|<[^\[\]>]*>)*+\]\]?';
    }
}
