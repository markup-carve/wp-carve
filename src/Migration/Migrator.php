<?php

declare(strict_types=1);

namespace WpCarve\Migration;

if (!defined('ABSPATH')) {
    exit;
}

use WP_Post;
use WpCarve\Ingest\Importer;
use WpCarve\Ingest\ImporterUnavailable;
use WpCarve\ShortcodeRegions;

/**
 * Migrate existing post content into Carve, with a safety analysis first.
 *
 * `analyze()` decides whether a post can be auto-migrated: it skips posts that
 * already use the block editor or carry non-trivial shortcodes, and detects
 * whether the source looks like Markdown or HTML. `migrate()` performs the
 * conversion and flags the post to render as Carve.
 */
class Migrator
{
    /**
     * The address of a Markdown link definition.
     *
     * @var string
     */
    private const TARGET = '\s*<?(?:[a-zA-Z][a-zA-Z0-9+.-]*:|[\/#.])\S';

    /**
     * Reuse the assessed conversion when a batch immediately migrates it.
     *
     * @var array<int, array{value: string, report: array<string, mixed>}>
     */
    private array $assessments = [];

    /**
     * Reuse the safety decision made by a dry-run or bulk-list pass.
     *
     * @var array<int, array{post_id: int, source: string, can_auto_migrate: bool, reason: string, report?: array<string, mixed>}>
     */
    private array $analyses = [];

    /**
     * @return array{post_id: int, source: string, can_auto_migrate: bool, reason: string, report?: array<string, mixed>}
     */
    public function analyze(int $postId): array
    {
        $post = get_post($postId);
        if (!$post instanceof WP_Post) {
            return ['post_id' => $postId, 'source' => 'none', 'can_auto_migrate' => false, 'reason' => 'Post not found.'];
        }

        if (get_post_meta($postId, '_wpcarve_enabled', true)) {
            return ['post_id' => $postId, 'source' => 'carve', 'can_auto_migrate' => false, 'reason' => 'Already a Carve Document.'];
        }

        $content = (string)$post->post_content;
        if (trim($content) === '') {
            return ['post_id' => $postId, 'source' => 'none', 'can_auto_migrate' => false, 'reason' => 'Empty content.'];
        }
        if (has_blocks($content)) {
            return ['post_id' => $postId, 'source' => 'blocks', 'can_auto_migrate' => false, 'reason' => 'Uses the block editor; convert manually.'];
        }
        if ($this->hasComplexShortcodes($content)) {
            return ['post_id' => $postId, 'source' => 'shortcodes', 'can_auto_migrate' => false, 'reason' => 'Contains shortcodes; convert manually.'];
        }

        $source = $this->sourceFormat($content);

        try {
            $result = $this->import($source, $content);
        } catch (ImporterUnavailable $e) {
            return ['post_id' => $postId, 'source' => $source, 'can_auto_migrate' => false, 'reason' => $e->getMessage()];
        }
        $report = $result['report'];
        $this->assessments[$postId] = $result;
        $unsafe = array_filter(
            $report['diagnostics'],
            static fn (array $item): bool => !in_array($item['fidelity'], ['preserved', 'normalized'], true),
        );

        $analysis = [
            'post_id' => $postId,
            'source' => $source,
            'can_auto_migrate' => $unsafe === [],
            'reason' => $unsafe === [] ? 'OK' : 'Migration fidelity requires review.',
            'report' => $report,
        ];
        $this->analyses[$postId] = $analysis;

        return $analysis;
    }

    /**
     * Convert and flag the post. Returns the new Carve length, or null when the
     * post cannot be auto-migrated (unless $force), already is Carve, or was not saved.
     */
    public function migrate(int $postId, bool $force = false): ?int
    {
        // Carve source read as Markdown or HTML loses its markup, so neither force
        // nor an analysis made before the post became Carve applies.
        if (get_post_meta($postId, '_wpcarve_enabled', true)) {
            $this->forgetAnalysis($postId);

            return null;
        }
        $analysis = $this->analyses[$postId] ?? $this->analyze($postId);
        if (!$analysis['can_auto_migrate'] && !$force) {
            $this->forgetAnalysis($postId);

            return null;
        }

        $post = get_post($postId);
        if (!$post instanceof WP_Post) {
            $this->forgetAnalysis($postId);

            return null;
        }

        try {
            $result = $this->assessments[$postId] ?? $this->import($analysis['source'] === 'markdown' ? 'markdown' : 'html', (string)$post->post_content);
        } catch (ImporterUnavailable) {
            $this->forgetAnalysis($postId);

            return null;
        }
        $carve = $result['value'];

        // wp_update_post unslashes its input; slash so Carve backslash escapes
        // (e.g. \* or math \(...\)) survive instead of being stripped.
        // The flag goes in with the save, so the save hooks already see a Carve Document.
        $saved = wp_update_post([
            'ID' => $postId,
            'post_content' => wp_slash($carve),
            'meta_input' => ['_wpcarve_enabled' => 1],
        ]);
        if (!$saved) {
            $this->forgetAnalysis($postId);

            return null;
        }
        // Again, in case a save hook removed it.
        update_post_meta($postId, '_wpcarve_enabled', 1);
        $report = $result['report'];
        if (in_array($analysis['source'], ['blocks', 'shortcodes'], true)) {
            $report['diagnostics'][] = [
                'code' => 'analysis-overridden',
                'message' => $analysis['reason'],
                'severity' => 'warning',
                'fidelity' => 'dropped',
                'confidence' => 'fallback',
            ];
        }
        update_post_meta($postId, '_wpcarve_import_report', wp_slash(wp_json_encode($report)));
        $this->forgetAnalysis($postId);

        return strlen($carve);
    }

    /**
     * Release cached dry-run data once its caller has rendered or logged it.
     */
    public function forgetAnalysis(int $postId): void
    {
        unset($this->analyses[$postId], $this->assessments[$postId]);
    }

    /**
     * Import a post as its readers see it: `[carve]` regions keep their source,
     * and the blank lines of a classic post are its paragraphs.
     *
     * @return array{value: string, report: array<string, mixed>}
     */
    private function import(string $source, string $content): array
    {
        $regions = new ShortcodeRegions($content);
        $result = Importer::import($source, self::withParagraphs($source, $regions->masked));
        if ($regions->keptIn($result['value'])) {
            $restored = $regions->restore($result['value']);
            // `[carve](text)` is a link in a Carve Document.
            if (ShortcodeRegions::inDocument($restored, true)->count() === $regions->count()) {
                $result['value'] = $restored;

                return $result;
            }
        }

        $result = Importer::import($source, self::withParagraphs($source, $content));
        $result['report']['diagnostics'][] = [
            'code' => 'carve-shortcode-rewritten',
            'message' => 'A [carve] shortcode stands where the import does not keep text.',
            'severity' => 'warning',
            'fidelity' => 'approximated',
            'element' => 'carve',
            'channel' => 'import',
        ];

        return $result;
    }

    private static function withParagraphs(string $source, string $content): string
    {
        return $source === 'html' && has_filter('the_content', 'wpautop') !== false ? wpautop($content) : $content;
    }

    private function sourceFormat(string $content): string
    {
        // Carve inside the shortcode says nothing about the text around it.
        return $this->detectMarkdown((new ShortcodeRegions($content))->masked) ? 'markdown' : 'html';
    }

    private function detectMarkdown(string $content): bool
    {
        // Strong Markdown signals that are not valid HTML.
        return (bool)preg_match('/^ {0,3}\[[^\[\]]+\]:' . self::TARGET . '|^#{1,6}\s|\*\*[^*]+\*\*|^[-*+]\s|\[[^\]]+\]\([^)]+\)|^>\s/m', $content)
            && !preg_match('/^\s*<[a-z]/i', $content);
    }

    private function hasComplexShortcodes(string $content): bool
    {
        // The source in our own shortcode is not run again.
        $content = (new ShortcodeRegions($content))->masked;
        // Text such as `[gallery](2025)` still runs a registered shortcode.
        $registered = array_diff(array_keys((array)($GLOBALS['shortcode_tags'] ?? [])), ['carve']);
        if (preg_match_all('#\[/?([^<>&/\[\]\x00-\x20=]++)#', $content, $m) > 0 && array_intersect($registered, $m[1]) !== []) {
            return true;
        }
        if (!preg_match_all('/\[(?!x\])([a-z][a-z0-9_-]*)(\/?|\s[^\[\]]*+)\](?=(\(|\[[^\[\]]*+\])?)/i', $content, $m, PREG_SET_ORDER)) {
            return false;
        }
        // Markdown links are no shortcodes, but `[a][b]` is one only with a definition of `[b]`.
        preg_match_all('/^ {0,3}\[([^\[\]]+)\]:' . self::TARGET . '/m', $content, $labels);
        $labels = array_fill_keys(array_map('strtolower', $labels[1]), true);
        foreach ($m as $match) {
            $label = strtolower($match[1] . $match[2]);
            $after = strtolower($match[3] ?? '');
            $link = ($after === '(' && !str_contains($match[2], '=')) || isset($labels[$after === '' || $after === '[]' ? $label : trim($after, '[]')]);
            if (!$link && strtolower($match[1]) !== 'carve') {
                return true;
            }
        }

        return false;
    }
}
