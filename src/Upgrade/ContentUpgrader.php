<?php

declare(strict_types=1);

namespace WpCarve\Upgrade;

if (!defined('ABSPATH')) {
    exit;
}

use InvalidArgumentException;
use WP_Error;
use WP_Post;
use WpCarve\Blocks\FallbackContent;
use WpCarve\Includes\IncludePolicy;

final class ContentUpgrader
{
    /**
     * Option holding the UTC time the 0.2 plugin first ran on this site.
     *
     * @var string
     */
    public const SINCE_OPTION = 'wpcarve_syntax_02_since';

    /**
     * 0.2.0 shipped without recording its install time; nothing saved since can be trusted to be 0.1.
     *
     * @var string
     */
    public const FIRST_02_RELEASE = '2026-12-04 18:12:11';

    /**
     * Hashes of the sources this command wrote, so a second run leaves them alone.
     *
     * @var string
     */
    private const DONE_META = '_wpcarve_02_upgraded';

    /**
     * The post's modified date after this command's own save.
     *
     * @var string
     */
    private const SAVED_AT_META = '_wpcarve_02_upgraded_at';

    /**
     * @var int
     */
    private const BATCH = 100;

    /**
     * @var callable(int): mixed
     */
    private $refreshFallback;

    /**
     * @var array<string, string>
     */
    private array $skipped = [];

    /**
     * @param \WpCarve\Upgrade\UpgradeRunner $runner
     * @param (callable(int): mixed)|null $refreshFallback Refreshes the saved HTML of a post's Carve blocks.
     */
    public function __construct(private UpgradeRunner $runner, ?callable $refreshFallback = null)
    {
        $this->refreshFallback = $refreshFallback ?? static fn (int $id): bool => (new FallbackContent())->refreshPost($id);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @throws \InvalidArgumentException When the post ID is not a positive integer.
     *
     * @return array<string, array{result: \WpCarve\Upgrade\UpgradeResult, written: bool, error: ?string, kind: string, id: int, index: ?int}>
     */
    public function run(array $options = []): array
    {
        $this->skipped = [];
        $since = $options['since'] ?? get_option(self::SINCE_OPTION);
        $since = is_string($since) && $since !== '' ? $since : null;
        $explicit = array_key_exists('post', $options);
        $postType = $options['post_type'] ?? 'any';
        if ($explicit && filter_var($options['post'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new InvalidArgumentException('--post takes a post ID.');
        }
        $rows = [];
        foreach ($this->postPages($explicit ? (int)$options['post'] : null, $postType) as $chunk) {
            $sources = [];
            $posts = [];
            foreach ($chunk as $id) {
                $id = (int)$id;
                $post = get_post($id);
                if ($post === null) {
                    continue;
                }
                $found = get_post_meta($id, '_wpcarve_enabled', true)
                    ? ['post:' . $id => $post->post_content]
                    : array_combine(
                        array_map(static fn (int $index): string => 'block:' . $id . ':' . $index, array_keys(BlockSources::extract($post->post_content))),
                        BlockSources::extract($post->post_content),
                    );
                $found = $this->pending('post', $id, $found);
                if ($found === []) {
                    continue;
                }
                $reason = $explicit ? null : $this->skipReason('post', $id, (string)$post->post_modified_gmt, $since);
                if ($reason !== null) {
                    $this->skipped['post ' . $id] = $reason;

                    continue;
                }
                $posts[$id] = $post->post_content;
                $sources += $found;
            }
            $rows += $this->upgrade($sources, $posts, $options);
        }
        if (($options['comments'] ?? false) === true) {
            $query = ['status' => ($options['all_comments'] ?? false) ? 'all' : 'approve', 'number' => self::BATCH, 'orderby' => 'comment_ID', 'order' => 'ASC', 'fields' => 'ids'];
            if ($explicit) {
                $query['post_id'] = (int)$options['post'];
            } elseif ($postType !== 'any') {
                $query['post_type'] = $postType;
            }
            for ($offset = 0; ($chunk = get_comments($query + ['offset' => $offset])) !== []; $offset += self::BATCH) {
                $sources = [];
                foreach ($chunk as $id) {
                    $id = (int)(is_object($id) ? $id->comment_ID : $id);
                    $raw = get_comment_meta($id, '_wpcarve_raw', true);
                    if (!is_string($raw) || $raw === '') {
                        continue;
                    }
                    if ($this->pending('comment', $id, ['comment:' . $id => $raw]) === []) {
                        continue;
                    }
                    $comment = get_comment($id);
                    // --post does not lift this for comments: they are written in 0.2 since the update.
                    $reason = $this->skipReason('comment', $id, (string)($comment->comment_date_gmt ?? ''), $since);
                    if ($reason !== null) {
                        $this->skipped['comment ' . $id] = $reason;

                        continue;
                    }
                    $sources['comment:' . $id] = $raw;
                }
                $rows += $this->upgrade($sources, [], $options);
            }
        }

        return $rows;
    }

    /**
     * Carve sources left out of the last run, with the reason.
     *
     * @return array<string, string>
     */
    public function skipped(): array
    {
        return $this->skipped;
    }

    /**
     * @return iterable<array<int, int|string>>
     */
    private function postPages(?int $post, string $postType): iterable
    {
        if ($post !== null) {
            yield [$post];

            return;
        }
        for ($page = 1;; $page++) {
            $ids = get_posts([
                'post_type' => $postType === 'any' ? self::postTypes() : $postType,
                'post_status' => 'any',
                'posts_per_page' => self::BATCH,
                'paged' => $page,
                'orderby' => 'ID',
                'order' => 'ASC',
                'fields' => 'ids',
                'no_found_rows' => true,
            ]);
            if ($ids === []) {
                return;
            }

            yield $ids;
        }
    }

    /**
     * Every post type that can hold stored Carve source, synced patterns and templates included.
     *
     * @return array<int, string>
     */
    private static function postTypes(): array
    {
        $excluded = ['revision', 'nav_menu_item', 'customize_changeset', 'oembed_cache', 'user_request', 'custom_css', 'wp_global_styles', 'wp_font_family', 'wp_font_face'];

        return array_values(array_diff(array_values(get_post_types()), $excluded));
    }

    /**
     * Drops the sources this command wrote before: the upgrade is not idempotent.
     *
     * @param string $kind
     * @param int $id
     * @param array<string, string> $sources
     *
     * @return array<string, string>
     */
    private function pending(string $kind, int $id, array $sources): array
    {
        $done = $this->done($kind, $id);
        $left = array_filter($sources, static fn (string $source): bool => !in_array(sha1($source), $done, true));
        if ($sources !== [] && $left === []) {
            $this->skipped[$kind . ' ' . $id] = 'already upgraded';
        }

        return $left;
    }

    /**
     * @return array<int, string>
     */
    private function done(string $kind, int $id): array
    {
        $done = $kind === 'comment' ? get_comment_meta($id, self::DONE_META, true) : get_post_meta($id, self::DONE_META, true);

        return is_array($done) ? array_values(array_filter($done, 'is_string')) : [];
    }

    /**
     * @param string $kind
     * @param int $id
     * @param array<int, string> $outputs
     */
    private function markDone(string $kind, int $id, array $outputs): void
    {
        $done = array_values(array_unique([...$this->done($kind, $id), ...array_map('sha1', $outputs)]));
        if ($kind === 'comment') {
            update_comment_meta($id, self::DONE_META, $done);

            return;
        }
        update_post_meta($id, self::DONE_META, $done);
    }

    private function skipReason(string $kind, int $id, string $date, ?string $since): ?string
    {
        // Content saved after the 0.2 plugin was installed is written in 0.2 syntax already.
        if ($since === null || $date === '' || $date < $since) {
            return null;
        }
        if ($kind === 'post' && get_post_meta($id, self::SAVED_AT_META, true) === $date) {
            return null;
        }
        $hint = $kind === 'post' ? '; name it with --post to upgrade it' : '';

        return ($this->done($kind, $id) !== [] ? 'partly upgraded before, ' : '') . 'saved since ' . $since . ' UTC' . $hint;
    }

    /**
     * @param array<string, string> $sources
     * @param array<int, string> $posts
     * @param array<string, mixed> $options
     *
     * @return array<string, array{result: \WpCarve\Upgrade\UpgradeResult, written: bool, error: ?string, kind: string, id: int, index: ?int}>
     */
    private function upgrade(array $sources, array $posts, array $options): array
    {
        if ($sources === []) {
            return [];
        }
        $results = $this->runner->run($sources);
        $rows = [];
        $postChanges = [];
        foreach ($results as $key => $result) {
            $parts = explode(':', $key);
            $kind = $parts[0];
            $id = (int)$parts[1];
            $index = $kind === 'block' ? (int)$parts[2] : null;
            $rows[$key] = ['result' => $result, 'written' => false, 'error' => null, 'kind' => $kind, 'id' => $id, 'index' => $index];
            if (($options['write'] ?? false) !== true || !$result->writable() || $result->output === $result->original) {
                continue;
            }
            if ($kind === 'comment') {
                if (!metadata_exists('comment', $id, '_wpcarve_raw_pre02') && !update_comment_meta($id, '_wpcarve_raw_pre02', wp_slash($result->original))) {
                    $rows[$key]['error'] = 'the original source could not be backed up';

                    continue;
                }
                $saved = update_comment_meta($id, '_wpcarve_raw', wp_slash($result->output)) !== false;
                if ($saved) {
                    $this->markDone('comment', $id, [$result->output]);
                }
                $rows[$key]['written'] = $saved;
                $rows[$key]['error'] = $saved ? null : 'comment meta was not updated';
            } elseif ($kind === 'post') {
                $postChanges[$id] = $result->output;
            } else {
                $postChanges[$id][(int)$index] = $result->output;
            }
        }
        foreach ($this->writePosts($postChanges, $posts) as $id => $error) {
            foreach ($rows as $key => $row) {
                if ($row['id'] !== $id || $row['kind'] === 'comment') {
                    continue;
                }
                $change = $postChanges[$id];
                if ($row['kind'] === 'block' && (!is_array($change) || !array_key_exists((int)$row['index'], $change))) {
                    continue;
                }
                $rows[$key]['written'] = $error === null;
                $rows[$key]['error'] = $error;
            }
        }

        return $rows;
    }

    /**
     * @param array<int, string|array<int, string>> $postChanges
     * @param array<int, string> $posts
     *
     * @return array<int, string|null> Post id to its error, null when saved.
     */
    private function writePosts(array $postChanges, array $posts): array
    {
        $errors = [];
        foreach ($postChanges as $id => $change) {
            if (function_exists('clean_post_cache')) {
                clean_post_cache($id);
            }
            if (get_post($id)?->post_content !== $posts[$id]) {
                $errors[$id] = 'the post changed during the upgrade; run it again';

                continue;
            }
            $content = is_array($change) ? BlockSources::replace($posts[$id], $change) : $change;
            if (is_array($change)) {
                $stored = BlockSources::extract($content);
                foreach ($change as $index => $source) {
                    if (($stored[$index] ?? null) !== $source) {
                        $errors[$id] = 'block ' . $index . ' could not be encoded';

                        continue 2;
                    }
                }
            }
            if (!metadata_exists('post', $id, '_wpcarve_pre02_content') && !update_post_meta($id, '_wpcarve_pre02_content', wp_slash($posts[$id]))) {
                $errors[$id] = 'the original content could not be backed up';

                continue;
            }
            // Only Carve source changes, and the rest of the post passed kses when it was
            // saved. WP-CLI has no user, so kses would filter all of it again.
            $kses = function_exists('kses_remove_filters') && has_filter('content_save_pre', 'wp_filter_post_kses') !== false;
            if ($kses) {
                kses_remove_filters();
            }
            try {
                $saved = IncludePolicy::keepingTrust($id, static fn (): mixed => wp_update_post(['ID' => $id, 'post_content' => wp_slash($content)], true));
                if ($saved instanceof WP_Error || $saved === 0) {
                    $errors[$id] = $saved instanceof WP_Error ? $saved->get_error_message() : 'the post was not updated';

                    continue;
                }
                $this->markDone('post', $id, is_array($change) ? array_values($change) : [$change]);
                if (is_array($change)) {
                    IncludePolicy::keepingTrust($id, fn (): mixed => ($this->refreshFallback)($id));
                }
                // This save moves the modified date; a later run must still see the post as unedited.
                $after = get_post($id);
                update_post_meta($id, self::SAVED_AT_META, $after instanceof WP_Post ? $after->post_modified_gmt : '');
                $errors[$id] = null;
            } finally {
                if ($kses) {
                    kses_init_filters();
                }
            }
        }

        return $errors;
    }
}
