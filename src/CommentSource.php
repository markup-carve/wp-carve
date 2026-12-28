<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

use WP_Comment;
use WP_REST_Response;

/**
 * Keeps the Carve source of a comment in step with edits of the comment.
 *
 * Readers see the render of `_wpcarve_raw`. WordPress edits `comment_content`,
 * where it has removed tags, also those in code samples. So an edit form gets
 * the source, and the source of an edit is read before those tags are removed.
 */
final class CommentSource
{
    /**
     * @var string
     */
    public const META = '_wpcarve_raw';

    /**
     * Whether edit forms and REST clients were given the source.
     */
    private bool $rendered = false;

    /**
     * The last comment text WordPress started to filter, slashed.
     */
    private string $submitted = '';

    /**
     * The text of the last REST request for a comment, slashed.
     */
    private ?string $requested = null;

    /**
     * New sources of updates in progress, by comment id.
     *
     * @var array<int, string>
     */
    private array $edited = [];

    /**
     * The last text prepared for an edit form, escaped.
     */
    private ?string $escaped = null;

    /**
     * @param bool $rendered Whether readers see comments rendered as Carve.
     */
    public function register(bool $rendered): void
    {
        $this->rendered = $rendered;
        // Also with comments off: a later switch back on must not show an old source.
        add_filter('pre_comment_content', [$this, 'remember'], PHP_INT_MIN);
        add_filter('wp_update_comment_data', [$this, 'compare'], PHP_INT_MAX, 2);
        add_filter('rest_preprocess_comment', [$this, 'rememberRequest']);
        add_action('edit_comment', [$this, 'store']);
        if ($rendered) {
            add_filter('format_to_edit', [$this, 'rememberEscaped'], PHP_INT_MAX);
            add_filter('comment_edit_pre', [$this, 'sourceForForm'], PHP_INT_MIN);
            add_filter('rest_prepare_comment', [$this, 'sourceForRest'], 10, 2);
        }
    }

    public function remember(string $content): string
    {
        $this->submitted = $content;

        return $content;
    }

    public function rememberRequest(mixed $prepared): mixed
    {
        $this->requested = is_array($prepared) && isset($prepared['comment_content'])
            ? (string)wp_slash($prepared['comment_content'])
            : null;

        return $prepared;
    }

    /**
     * An update of the status or the author sends the stored text along, which
     * is no edit. A form or REST request with that text is one: it was given
     * the source, and somebody removed the tags WordPress had removed too.
     *
     * @param mixed $data
     * @param array<string, mixed> $comment The comment before the update.
     */
    public function compare(mixed $data, array $comment): mixed
    {
        $id = (int)($comment['comment_ID'] ?? 0);
        unset($this->edited[$id]);
        if (!is_array($data) || !metadata_exists('comment', $id, self::META)) {
            return $data;
        }
        $source = (string)wp_unslash($this->submitted);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Compared only; core has checked the request.
        $explicit = $this->rendered && ($this->submitted === $this->requested || $this->submitted === ($_POST['content'] ?? null));
        $before = get_comment($id);
        if ($before !== null && ($explicit || self::lines($source) !== self::lines((string)$before->comment_content))) {
            $this->edited[$id] = $source;
        }

        return $data;
    }

    public function store(int $commentId): void
    {
        if (!isset($this->edited[$commentId])) {
            return;
        }
        update_comment_meta($commentId, self::META, wp_slash($this->edited[$commentId]));
        delete_comment_meta($commentId, '_wpcarve_budget');
        unset($this->edited[$commentId]);
    }

    public function rememberEscaped(string $content): string
    {
        $this->escaped = esc_textarea($content);

        return $content;
    }

    /**
     * The edit screen passes the text escaped, the quick edit of the comment
     * list passes it as stored and escapes it afterwards.
     */
    public function sourceForForm(string $content): string
    {
        $comment = get_comment();
        $source = $comment === null ? null : self::of($comment);
        if ($source === null) {
            return $content;
        }
        if ($content === $this->escaped) {
            return esc_textarea($source);
        }

        return $content === (string)$comment->comment_content ? $source : $content;
    }

    /**
     * `content.raw` is what a REST client edits. It is there in the edit context only.
     */
    public function sourceForRest(WP_REST_Response $response, WP_Comment $comment): WP_REST_Response
    {
        $data = $response->get_data();
        $source = self::of($comment);
        if ($source !== null && is_array($data) && isset($data['content']['raw'])) {
            $data['content']['raw'] = $source;
            $response->set_data($data);
        }

        return $response;
    }

    private static function of(object $comment): ?string
    {
        $source = get_comment_meta((int)$comment->comment_ID, self::META, true);

        return is_string($source) && $source !== '' ? $source : null;
    }

    /**
     * Forms send `\r\n`.
     */
    private static function lines(string $text): string
    {
        return str_replace("\r\n", "\n", $text);
    }
}
