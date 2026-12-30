<?php

declare(strict_types=1);

namespace WpCarve\Migration;

if (!defined('ABSPATH')) {
    exit;
}

use WpCarve\Plugin;
use WpCarve\ShortcodeTags;

/**
 * Keeps `[carve]…[/carve]` out of an import.
 *
 * The source between the tags is Carve already, and an importer would escape it
 * and the slash of the closing tag. A placeholder word takes its place.
 */
final class ShortcodeRegions
{
    /**
     * Source that is no plain paragraph and needs lines of its own.
     *
     * @var string
     */
    private const BLOCK = '#\n|^(?:={1,6}\s|[-*+]\s|(?:\d{1,9}|[a-zA-Z])[.)]\s|[>|]|:{3}|`{3}|\*{3})#';

    /**
     * Quote and list markers in front of a line.
     *
     * @var string
     */
    private const CONTAINER = '#^(?:[ \t]*(?:>|[-*+]|(?:\d{1,9}|[a-zA-Z])[.)])(?=[ \t]))*[ \t]*$#';

    /**
     * @var string
     */
    private const TABLE_ROW = '#^(?:[ \t]*(?:>|[-*+]|(?:\d{1,9}|[a-zA-Z])[.)])(?=[ \t]))*[ \t]*\|#';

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
        $this->masked = ShortcodeTags::replace($content, function (string $tag, string $source, int $offset) use ($content): string {
            $key = $this->word . count($this->regions) . 'z';
            $break = strrpos($content, "\n", $offset - strlen($content));
            $start = $break === false ? 0 : $break + 1;
            $before = substr($content, $start, $offset - $start);
            $this->regions[$key] = [$tag, self::source(self::withoutContainer($source, $before))];

            return $key;
        });
    }

    /**
     * Puts the regions back. Null when one has no place that keeps its source,
     * such as several lines inside a table cell.
     */
    public function restore(string $carve): ?string
    {
        if ($this->regions === []) {
            return $carve;
        }
        $pattern = '/' . $this->word . '\d+z/';
        $inline = fn (array $m): string => isset($this->regions[$m[0]]) ? implode('', $this->regions[$m[0]]) . '[/carve]' : $m[0];
        $lines = [];
        $restored = 0;
        $gap = null;
        foreach (explode("\n", $carve) as $line) {
            if ($gap !== null && trim($line, " \t>") !== '') {
                $lines[] = $gap;
            }
            $gap = null;
            $keys = preg_match_all($pattern, $line, $m) > 0 ? $m[0] : [];
            $restored += count($keys);
            if (!$this->needsOwnLines($keys)) {
                if (preg_match(self::TABLE_ROW, $line) === 1 && $this->holdPipe($keys)) {
                    return null;
                }
                $lines[] = $keys === [] ? $line : (string)preg_replace_callback($pattern, $inline, $line);

                continue;
            }
            [$before, $after] = explode($keys[0], $line, 2);
            // A backslash at the end is the line break the block replaces.
            if (!in_array(rtrim($after), ['', '\\'], true) || preg_match(self::CONTAINER, $before) !== 1) {
                return null;
            }
            $indent = (string)preg_replace('/[^\s>]/', ' ', $before);
            $last = count($lines) - 1;
            if ($indent === $before && $last >= 0 && trim($lines[$last], " \t>") !== '') {
                $lines[$last] = (string)preg_replace('/(?<!\\\\)\\\\$/', '', $lines[$last]);
                $lines[] = rtrim($indent);
            }
            array_push($lines, ...$this->block($keys[0], $before, $indent));
            $gap = rtrim($indent);
        }

        return $restored === count($this->regions) ? implode("\n", $lines) : null;
    }

    /**
     * @param array<int, string> $keys
     */
    private function needsOwnLines(array $keys): bool
    {
        foreach ($keys as $key) {
            if (preg_match(self::BLOCK, $this->regions[$key][1] ?? '') === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, string> $keys
     */
    private function holdPipe(array $keys): bool
    {
        foreach ($keys as $key) {
            if (str_contains($this->regions[$key][1] ?? '', '|')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Blank lines keep the tags out of the first and last block of the source.
     *
     * @return array<int, string>
     */
    private function block(string $key, string $before, string $indent): array
    {
        [$tag, $source] = $this->regions[$key];

        return [
            $before . $tag,
            ...array_map(
                static fn (string $line): string => $line === '' ? rtrim($indent) : $indent . $line,
                ['', ...explode("\n", $source), '', '[/carve]'],
            ),
        ];
    }

    /**
     * In a quote or list item every line of the region repeats its markers or indent.
     */
    private static function withoutContainer(string $source, string $before): string
    {
        $indent = (string)preg_replace('/[^\s>]/', ' ', $before);
        $lines = explode("\n", str_replace("\r\n", "\n", $source));
        if ($indent === '' || count($lines) === 1 || preg_match(self::CONTAINER, $before) !== 1) {
            return $source;
        }
        foreach ($lines as $index => $line) {
            if ($index === 0) {
                continue;
            }
            if (!str_starts_with($line, $indent) && rtrim($line) !== '' && rtrim($line) !== rtrim($indent)) {
                return $source;
            }
            $lines[$index] = substr($line, strlen($indent));
        }

        return implode("\n", $lines);
    }

    /**
     * The source the shortcode renders today. Tags typed inside it are part of
     * the source, except where the region starts and ends in other paragraphs.
     */
    private static function source(string $content): string
    {
        $content = str_replace("\r\n", "\n", $content);
        if (preg_match('#^\s*(?:</p>|<br)#', $content) !== 1) {
            $content = str_replace(['<', '>'], ['&lt;', '&gt;'], $content);
        }

        return Plugin::restoreShortcodeSource($content);
    }
}
