<?php

declare(strict_types=1);

namespace WpCarve;

use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Options;
use Throwable;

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

    private string $word;

    public string $masked;

    /**
     * @param string $content
     * @param array<int, true>|null $shown Offsets of the opening tags that count; null for all.
     * @param bool $mark Whether to mark the other opening tags with their offset.
     */
    public function __construct(string $content, ?array $shown = null, bool $mark = false)
    {
        // Hashed, so the content cannot hold the word.
        $this->word = 'wpcarve' . substr(hash('sha256', $content), 0, 16) . 'n';
        $this->masked = Settings::get('enable_shortcode') ? $this->mask($content, $shown, $mark) : $content;
    }

    /**
     * The regions of a Carve Document. WordPress looks for shortcodes in the
     * rendered page, so a tag in a comment, front matter or link opens none.
     * One in a code sample is code, see LiteralText.
     *
     * @param string $carve
     * @param bool $inCode Whether to count the shortcodes in code samples too.
     */
    public static function inDocument(string $carve, bool $inCode = false): self
    {
        $regions = new self($carve);
        if ($regions->regions === []) {
            return $regions;
        }
        Converter::allowLongSource($carve);
        $shown = [];
        // A region can hide the tags after it, so look again with it masked.
        for ($round = 0; $round < 3; $round++) {
            $found = (new self($carve, $shown, true))->shownTags($inCode);
            if ($found === []) {
                break;
            }
            $shown += $found;
        }

        return new self($carve, $shown);
    }

    public function count(): int
    {
        return count($this->regions);
    }

    /**
     * Put the regions back as they were written.
     */
    public function restore(string $text): string
    {
        return $this->replace($text, static fn (string $tag, string $source): string => $tag . $source . '[/carve]');
    }

    /**
     * Whether the sources in the shortcodes of a post may hold entities for the
     * characters they show: the migration takes them over from a classic post,
     * where the visual editor writes `&` as `&amp;`.
     */
    public static function mayHoldEntities(int $postId): bool
    {
        return metadata_exists('post', $postId, '_wpcarve_import_report');
    }

    /**
     * Put the regions back into rendered HTML for WordPress to run. The source
     * may stand in an attribute there; restoreShortcodeSource() decodes it.
     *
     * @param string $html
     * @param bool $entities Whether entities in the source stand for their characters.
     */
    public function restoreInHtml(string $html, bool $entities = false): string
    {
        // A heading id is made from the text, tags included.
        $html = $this->regions === [] ? $html : (string)preg_replace_callback(
            '/\b(?:id|for|name|aria-[a-z]+)="[^"]*+"|\bhref="#[^"]*+"/',
            fn (array $m): string => $this->replace($m[0], static fn (string $tag, string $source): string => trim(
                (string)preg_replace('/[^\p{L}\p{N}_]+/u', '-', $tag . $source . '[/carve]'),
                '-',
            )),
            $html,
        );

        return $this->replace($html, static fn (string $tag, string $source): string => str_replace(
            ['&', '<', '>', '"', "'"],
            [$entities ? '&' : '&amp;', '&lt;', '&gt;', '&quot;', '&#039;'],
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
        if ($this->regions === []) {
            return true;
        }
        preg_match_all('/' . $this->word . '\d+z/', $text, $m);

        return count($m[0]) === count($this->regions) && array_diff(array_keys($this->regions), $m[0]) === [];
    }

    /**
     * A scan instead of one pattern: a long source would exceed the backtrack
     * limit of PCRE. The engine writers escape the slash of the closing tag.
     *
     * @param string $content
     * @param array<int, true>|null $shown
     * @param bool $mark
     */
    private function mask(string $content, ?array $shown, bool $mark): string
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
            if ($shown !== null && !isset($shown[$offset])) {
                if ($mark && !self::isEscapedOrDefinition($content, $offset, $start)) {
                    $out .= substr($content, $end, $offset - $end) . '[' . $this->word . $offset . 't]';
                    $end = $start;
                }

                continue;
            }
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

    /**
     * Offsets of the marked opening tags that the text of a document shows.
     *
     * @return array<int, true>
     */
    private function shownTags(bool $inCode): array
    {
        $mark = '/\[' . $this->word . '(\d+)t\]/';
        try {
            $tree = Carve::parse($this->masked);
            $text = Carve::writeTo('plain', $tree, new Options());
        } catch (Throwable) {
            // The render reports what is wrong with the document.
            return [];
        }
        preg_match_all($mark, $text, $m);

        $shown = [];
        foreach ($m[1] as $offset) {
            $shown[(int)$offset] = true;
        }
        // A tag named in a code sample must not run on into the text after it.
        foreach ((new NodeWalker($tree))->walk() as $node) {
            if ($node instanceof Code || $node instanceof CodeBlock) {
                $parts = $inCode ? (preg_split('#\[\\\\?/carve\]#', $node->value) ?: ['']) : [$node->value];
                preg_match_all($mark, (string)end($parts), $m);
                $shown = array_diff_key($shown, array_flip($m[1]));
            }
        }

        return $shown;
    }

    /**
     * An escaped tag, or the start of a link definition.
     */
    private static function isEscapedOrDefinition(string $content, int $offset, int $after): bool
    {
        $slashes = 0;
        while ($offset > $slashes && $content[$offset - $slashes - 1] === '\\') {
            $slashes++;
        }

        return $slashes % 2 === 1 || (preg_match('/\G:\s/', $content, $m, 0, $after) === 1 && ($offset === 0 || $content[$offset - 1] === "\n"));
    }
}
