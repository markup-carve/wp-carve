<?php

declare(strict_types=1);

namespace WpCarve\Upgrade;

if (!defined('ABSPATH')) {
    exit;
}

use stdClass;

final class BlockSources
{
    /**
     * @return array<int, string>
     */
    public static function extract(string $content): array
    {
        $sources = [];
        foreach (self::matches($content) as $index => $match) {
            $attrs = json_decode($match[2], true);
            if (is_array($attrs) && is_string($attrs['carve'] ?? null)) {
                $sources[$index] = $attrs['carve'];
            }
        }

        return $sources;
    }

    /**
     * @param string $content
     * @param array<int, string> $replacements
     */
    public static function replace(string $content, array $replacements): string
    {
        $matches = self::matches($content);
        for ($index = count($matches) - 1; $index >= 0; $index--) {
            if (!array_key_exists($index, $replacements)) {
                continue;
            }
            [$full, $json, $offset] = [$matches[$index][0], $matches[$index][2], $matches[$index][3]];
            // Objects, not arrays: an empty `{}` in other attributes must stay an object.
            $attrs = json_decode($json);
            if (!$attrs instanceof stdClass || !is_string($attrs->carve ?? null)) {
                continue;
            }
            $attrs->carve = $replacements[$index];
            $encoded = self::encode($attrs);
            if ($encoded === null) {
                continue;
            }
            $replacement = str_replace($json, $encoded, $full);
            $content = substr_replace($content, $replacement, $offset, strlen($full));
        }

        return $content;
    }

    /**
     * Same output as core's serialize_block_attributes(), which only takes arrays.
     */
    private static function encode(stdClass $attrs): ?string
    {
        $encoded = json_encode($attrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($encoded)) {
            return null;
        }

        return str_replace(['--', '<', '>', '&', '\\"'], ['\\u002d\\u002d', '\\u003c', '\\u003e', '\\u0026', '\\u0022'], $encoded);
    }

    /**
     * @return array<int, array{0: string, 1: string, 2: string, 3: int}>
     */
    private static function matches(string $content): array
    {
        preg_match_all('/<!-- wp:carve\/(?:markup|admonition|code-group|table-spans|slides)\s+(\{.*?\})(\s*\/?)-->/s', $content, $raw, PREG_OFFSET_CAPTURE);
        $matches = [];
        foreach ($raw[0] as $i => [$full, $offset]) {
            $matches[] = [$full, $raw[2][$i][0], $raw[1][$i][0], $offset];
        }

        return $matches;
    }
}
