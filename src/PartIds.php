<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The id prefix of one separately rendered part: a post, block, slide or shortcode.
 *
 * It comes from the post id and the source, never from a counter per request: an
 * SEO plugin may render the post earlier in the same request, and the render
 * cache outlives it. Identical parts are numbered within one pass over the
 * content, so that every pass gives the same ids.
 */
final class PartIds
{
    /**
     * Prefixes handed out per open pass, innermost last.
     *
     * @var list<array<string, int>>
     */
    private static array $passes = [];

    public function register(): void
    {
        add_filter('the_content', [self::class, 'open'], PHP_INT_MIN);
        add_filter('the_content', [self::class, 'close'], PHP_INT_MAX);
    }

    public static function open(string $content): string
    {
        self::$passes[] = [];

        return $content;
    }

    public static function close(string $content): string
    {
        array_pop(self::$passes);

        return $content;
    }

    /**
     * Runs a render of several parts in the open pass, or in one of its own.
     *
     * @template T
     *
     * @param callable(): T $render
     *
     * @return T
     */
    public static function within(callable $render): mixed
    {
        if (self::$passes !== []) {
            return $render();
        }
        self::$passes[] = [];
        try {
            return $render();
        } finally {
            array_pop(self::$passes);
        }
    }

    public static function forPost(int $postId, string $source): string
    {
        return 'p' . max(0, $postId) . '-' . substr(hash('sha256', $source), 0, 8) . '-';
    }

    public static function forPart(int $postId, string $source): string
    {
        $prefix = self::forPost($postId, $source);
        $pass = array_key_last(self::$passes);
        if ($pass === null) {
            return $prefix;
        }
        $number = self::$passes[$pass][$prefix] = (self::$passes[$pass][$prefix] ?? 0) + 1;

        return $number === 1 ? $prefix : $prefix . $number . '-';
    }

    public static function forComment(int $commentId): string
    {
        return $commentId > 0 ? 'comment-' . $commentId . '-' : 'comment-preview-';
    }
}
