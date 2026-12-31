<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\ThematicBreak;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use WP_Post;

/**
 * `<!--nextpage-->` support for whole-post Carve mode.
 *
 * WordPress splits post_content on the marker in setup_postdata() and serves
 * one chunk per page; wp_link_pages() prints the page links. The post render
 * has to follow that split, or every page shows the whole post.
 */
class Pagination
{
    /**
     * @var string
     */
    public const MARKER = '<!--nextpage-->';

    /**
     * Split core's already separated nextpage chunks at top-level Carve breaks.
     *
     * @param array<int, string> $pages
     * @param \WP_Post $post
     *
     * @return array<int, string>
     */
    public static function splitPages(array $pages, WP_Post $post): array
    {
        if (
            !Settings::get('split_page_breaks') || !get_post_meta($post->ID, '_wpcarve_enabled', true)
            || ($post->post_type === 'post' && !Settings::get('enable_posts'))
            || ($post->post_type === 'page' && !Settings::get('enable_pages'))
        ) {
            return $pages;
        }

        $result = [];
        foreach ($pages as $page) {
            foreach (self::splitSource($page) as $part) {
                $result[] = $part;
            }
        }

        return $result;
    }

    public static function hasPageBreak(string $source): bool
    {
        return self::splitSource($source) !== [$source];
    }

    /**
     * Offsets of standalone nextpage lines parsed as prose, never fence text.
     *
     * @return array<int, int>
     */
    public static function nextpageOffsets(string $source): array
    {
        if (!str_contains($source, self::MARKER)) {
            return [];
        }
        Converter::allowLongSource($source);
        $offsets = [];
        foreach ((new NodeWalker(Carve::parse($source)))->filter(Paragraph::class) as $node) {
            if ($node instanceof Paragraph && $node->pos !== null) {
                $start = $node->pos->startOffset;
                $text = substr($source, $start, $node->pos->endOffset - $start);
                if (preg_match_all('/^<!--nextpage-->$/m', $text, $matches, PREG_OFFSET_CAPTURE)) {
                    foreach ($matches[0] as $match) {
                        $offsets[] = $start + $match[1];
                    }
                }
            }
        }

        return $offsets;
    }

    /**
     * Parse each source chunk so only document-level thematic breaks count.
     * Core omits a leading marker but retains an empty last page.
     *
     * @return array<int, string>
     */
    public static function splitSource(string $source): array
    {
        if (!str_contains($source, 'page-break')) {
            return [$source];
        }
        Converter::allowLongSource($source);
        $tree = Carve::parse($source);
        $parts = [];
        $cursor = 0;
        foreach ($tree->children as $node) {
            if (!$node instanceof ThematicBreak || !in_array('page-break', $node->attrs === null ? [] : ($node->attrs->classes ?? []), true) || $node->pos === null) {
                continue;
            }
            $end = $node->pos->endOffset;
            $before = $node->pos->startOffset;
            if ($before > $cursor && $source[$before - 1] === "\n") {
                --$before;
            }
            if (isset($source[$end]) && $source[$end] === "\n") {
                ++$end;
            }
            $parts[] = substr($source, $cursor, $before - $cursor);
            $cursor = $end;
        }
        if ($parts === []) {
            return [$source];
        }
        $parts[] = substr($source, $cursor);
        if ($parts[0] === '') {
            array_shift($parts);
        }

        return $parts;
    }

    /**
     * The Carve source of the page WordPress is showing, or null when the
     * post is not paginated (or the globals belong to another post).
     */
    public static function currentPageSource(WP_Post $post): ?string
    {
        $pages = $GLOBALS['pages'] ?? null;
        if (empty($GLOBALS['multipage']) || !is_array($pages) || count($pages) < 2) {
            return null;
        }
        // setup_postdata() sets $id with $pages; a render for another post
        // (a widget, a nested query) must not pick up this post's pages.
        if ((int)($GLOBALS['id'] ?? 0) !== $post->ID) {
            return null;
        }
        $page = min(max(1, (int)($GLOBALS['page'] ?? 1)), count($pages));

        return (string)$pages[$page - 1];
    }

    /**
     * The page links core put at the end of $content, or ''. The post-content
     * block appends wp_link_pages() before the_content runs; a classic theme
     * prints them from its template instead, so they must not be added there.
     */
    public static function pageLinksIn(string $content): string
    {
        $links = (string)wp_link_pages(['echo' => 0]);

        return $links !== '' && str_ends_with($content, $links) ? $links : '';
    }

    /**
     * Whole-post source with the markers taken out, for renders that show the
     * post as one piece (feeds, excerpts). Unremoved, a marker renders as visible
     * `<!--nextpage-->` text because raw HTML is off.
     */
    public static function withoutMarkers(string $source): string
    {
        if (!str_contains($source, self::MARKER)) {
            return $source;
        }

        return str_replace(self::MARKER, "\n", $source);
    }
}
