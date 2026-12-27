<?php

declare(strict_types=1);

namespace WpCarve\Blocks;

use WP_Block_Type_Registry;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

final class FallbackContent
{
    /**
     * A block comment as core's WP_Block_Parser reads it. The attributes match
     * possessively, so a long source cannot exhaust the backtrack limit.
     *
     * @var string
     */
    private const DELIMITER = '/<!--\s+(?P<closer>\/)?wp:(?P<name>(?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->/s';

    private bool $updating = false;

    public function register(): void
    {
        add_action('wp_after_insert_post', [$this, 'onSave'], 20, 1);
        add_action('rest_api_init', [$this, 'registerEditorFilters']);
    }

    public function registerEditorFilters(): void
    {
        foreach (get_post_types(['show_in_rest' => true]) as $type) {
            add_filter('rest_prepare_' . $type, [$this, 'stripForEditor'], 10, 3);
        }
    }

    /**
     * The block editor validates saved HTML against save(), which is null for
     * Carve blocks, so the fallback is kept out of the content it loads; the
     * next save writes it back.
     *
     * @param \WP_REST_Response $response
     * @param mixed $post
     * @param \WP_REST_Request $request
     *
     * @return \WP_REST_Response
     */
    public function stripForEditor(WP_REST_Response $response, mixed $post, WP_REST_Request $request): WP_REST_Response
    {
        if ($request->get_param('context') !== 'edit') {
            return $response;
        }
        $data = $response->get_data();
        $raw = is_array($data) ? ($data['content']['raw'] ?? null) : null;
        if (!is_string($raw) || !str_contains($raw, '<!-- wp:carve/')) {
            return $response;
        }
        if ($post instanceof WP_Post && get_post_meta($post->ID, '_wpcarve_enabled', true)) {
            return $response;
        }
        $data['content']['raw'] = self::withoutFallback($raw);
        $response->set_data($data);

        return $response;
    }

    /**
     * Turns every Carve block back into a self-closing comment with its source attributes only.
     */
    public static function withoutFallback(string $content): string
    {
        if (!preg_match_all(self::DELIMITER, $content, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return $content;
        }
        $out = '';
        $offset = 0;
        foreach ($tokens as $i => $token) {
            $close = $tokens[$i + 1] ?? null;
            $name = $token['name'][0];
            // The rendered HTML holds no block comments, so the closer is the next delimiter.
            if (
                !str_starts_with($name, 'carve/') || $token['closer'][0] !== '' || ($token['void'][0] ?? '') !== ''
                || $close === null || $close['closer'][0] === '' || $close['name'][0] !== $name
            ) {
                continue;
            }
            $attrs = rtrim($token['attrs'][0] ?? '');
            $out .= substr($content, $offset, $token[0][1] - $offset)
                . '<!-- wp:' . $name . ($attrs === '' ? '' : ' ' . $attrs) . ' /-->';
            $offset = $close[0][1] + strlen($close[0][0]);
        }

        return $out . substr($content, $offset);
    }

    public function onSave(int $postId): void
    {
        if ($this->updating || wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
            return;
        }
        $this->refreshPost($postId);
    }

    public function refreshPost(int $postId): bool
    {
        $post = get_post($postId);
        if (!$post instanceof WP_Post || !has_blocks($post->post_content)) {
            return false;
        }
        // A Carve Document is source as a whole; a block comment in it is an example.
        if (get_post_meta($postId, '_wpcarve_enabled', true)) {
            return false;
        }
        $blocks = parse_blocks($post->post_content);
        $changed = false;
        $previous = $GLOBALS['post'] ?? null;
        $GLOBALS['post'] = $post;
        try {
            foreach ($blocks as &$block) {
                $changed = $this->refreshBlock($block) || $changed;
            }
            unset($block);
        } finally {
            $GLOBALS['post'] = $previous;
        }
        if (!$changed) {
            return false;
        }
        $this->updating = true;
        try {
            return (bool)wp_update_post(['ID' => $postId, 'post_content' => wp_slash(serialize_blocks($blocks))]);
        } finally {
            $this->updating = false;
        }
    }

    /**
     * @param array<string, mixed> $block
     */
    private function refreshBlock(array &$block): bool
    {
        $changed = false;
        if (!empty($block['innerBlocks'])) {
            foreach ($block['innerBlocks'] as &$child) {
                $changed = $this->refreshBlock($child) || $changed;
            }
            unset($child);
        }
        $name = $block['blockName'] ?? '';
        if (!is_string($name) || !str_starts_with($name, 'carve/')) {
            return $changed;
        }
        $type = WP_Block_Type_Registry::get_instance()->get_registered($name);
        if (!$type || !is_callable($type->render_callback)) {
            return $changed;
        }
        $html = (string)call_user_func($type->render_callback, $block['attrs'] ?? []);
        if (($block['innerHTML'] ?? '') === $html && ($block['innerContent'] ?? []) === [$html]) {
            return $changed;
        }
        $block['innerHTML'] = $html;
        $block['innerContent'] = [$html];

        return true;
    }
}
