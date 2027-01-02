<?php

declare(strict_types=1);

namespace WpCarve\Meta;

if (!defined('ABSPATH')) {
    exit;
}

use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Carve;
use WP_Post;
use WpCarve\Converter;

/**
 * Innovation C: map a post's typed Carve frontmatter (---yaml / ---json /
 * ---toml) to WordPress meta and SEO fields at save time.
 *
 * Non-destructive by design: it sets the excerpt only when empty, writes SEO
 * description/canonical to common SEO plugins when present, and stores the full
 * frontmatter as `_wpcarve_frontmatter` for theme/plugin use. It never silently
 * overwrites the post title or slug.
 */
class FrontmatterMeta
{
    public function register(): void
    {
        add_action('save_post', [$this, 'onSave'], 15, 2);
    }

    public function onSave(int $postId, WP_Post $post): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (wp_is_post_revision($postId) || !get_post_meta($postId, '_wpcarve_enabled', true)) {
            return;
        }

        $data = $this->extract($post->post_content);
        if ($data === []) {
            delete_post_meta($postId, '_wpcarve_frontmatter');
            delete_post_meta($postId, '_wpcarve_excerpt');
            $this->writeSeoDescription($postId, '');
            delete_post_meta($postId, '_wpcarve_canonical');

            return;
        }

        // update_post_meta() unslashes, which would strip the JSON escapes.
        update_post_meta($postId, '_wpcarve_frontmatter', wp_slash((string)wp_json_encode($data)));

        if (!empty($data['excerpt']) && trim((string)$post->post_excerpt) === '') {
            update_post_meta($postId, '_wpcarve_excerpt', wp_slash(sanitize_text_field((string)$data['excerpt'])));
        } else {
            delete_post_meta($postId, '_wpcarve_excerpt');
        }

        $this->writeSeoDescription($postId, sanitize_text_field((string)($data['description'] ?? $data['seo_description'] ?? '')));

        if (!empty($data['canonical'])) {
            update_post_meta($postId, '_wpcarve_canonical', wp_slash(esc_url_raw((string)$data['canonical'])));
        } else {
            delete_post_meta($postId, '_wpcarve_canonical');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function extract(string $content): array
    {
        // Skip the full parse for the common post without frontmatter.
        if (!str_contains(substr($content, 0, 64), '---')) {
            return [];
        }
        Converter::allowLongSource($content);
        // Frontmatter is a core node in 0.2: the first child of the document.
        $first = Carve::parse(self::leadingBlock($content))->children[0] ?? null;
        if (!$first instanceof Frontmatter) {
            return [];
        }

        $format = $first->format;
        $raw = $first->value;

        if ($format === 'json') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : [];
        }

        // yaml / yml / toml (and unknown): flat `key: value` / `key = value`.
        return $this->parseFlat($raw);
    }

    /**
     * The closed front matter block that starts on line 1 (C2-B-161, C2-B-162), since no later line can change it.
     * Any other content comes back whole, so the parser still decides.
     */
    private static function leadingBlock(string $content): string
    {
        $block = '/\A---(?: ?[A-Za-z0-9]+)?[ \t]*\r?\n.*?^---[ \t]*\r?(?:\n|\z)/ms';

        return preg_match($block, $content, $m) === 1 ? $m[0] : $content;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseFlat(string $raw): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            if (!preg_match('/^([A-Za-z0-9_-]+)\s*[:=]\s*(.*)$/', trim($line), $m)) {
                continue;
            }
            $value = trim($m[2], " \t\"'");
            if ($value !== '') {
                $out[strtolower($m[1])] = $value;
            }
        }

        return $out;
    }

    /**
     * An empty description clears the field, and the copies this plugin made for SEO plugins.
     */
    private function writeSeoDescription(int $postId, string $description): void
    {
        if ($description === '') {
            delete_post_meta($postId, '_wpcarve_seo_description');
        } else {
            update_post_meta($postId, '_wpcarve_seo_description', wp_slash($description));
        }
        // Best-effort hand-off to common SEO plugins when active.
        $this->copyDescription($postId, '_yoast_wpseo_metadesc', '_wpcarve_yoast_description', defined('WPSEO_VERSION'), $description);
        $this->copyDescription($postId, '_aioseo_description', '_wpcarve_aioseo_description', defined('AIOSEO_VERSION'), $description);
    }

    /**
     * The record holds the text this plugin put into the field. Without one, the text there is an author's.
     */
    private function copyDescription(int $postId, string $field, string $record, bool $active, string $description): void
    {
        $before = (string)get_post_meta($postId, $field, true);
        $ours = $this->keepRecord($postId, $field, $record, (string)get_post_meta($postId, $record, true));
        if ($description === '') {
            if ($ours !== '') {
                delete_post_meta($postId, $field);
            }
        } elseif ($active && update_post_meta($postId, $field, wp_slash($description))) {
            // Read back, as the SEO plugin may change the text it stores.
            $after = (string)get_post_meta($postId, $field, true);
            $ours = $after === $before ? $ours : $after;
        }
        $this->keepRecord($postId, $field, $record, $ours);
    }

    /**
     * Stores the record while the field holds the same text, and drops it otherwise.
     */
    private function keepRecord(int $postId, string $field, string $record, string $text): string
    {
        if ($text === '' || (string)get_post_meta($postId, $field, true) !== $text) {
            delete_post_meta($postId, $record);

            return '';
        }
        update_post_meta($postId, $record, wp_slash($text));

        return $text;
    }
}
