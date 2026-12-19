<?php

declare(strict_types=1);

namespace WpCarve\CLI;

if (!defined('ABSPATH')) {
    exit;
}

use Throwable;
use WP_CLI;
use WP_Post;
use WpCarve\Converter;
use WpCarve\Diagrams;
use WpCarve\LintRules;
use WpCarve\Plugin;

/**
 * WP-CLI: lint Carve content for render health and visual-editor round-trip caveats.
 *
 *   wp carve lint [--post_type=<type>] [--post=<id>] [--rules=<list>]
 *
 * For every Carve-enabled post (the "Render as Carve" toggle or a carve/markup
 * block) it renders the source and reports:
 *
 *   - error the source threw or rendered empty (broken Carve),
 *   - warn carve-php's document linter flagged the source; each finding
 *              is listed below the post line. Rule states come from the
 *              `lint_rules` setting; `--rules=id:on,id:off` replaces them,
 *   - notes features the Visual editor simplifies vs the front end - a table
 *              of contents, heading permalinks, diagrams or abbreviations are
 *              generated on render and are intentionally omitted from the visual
 *              editor seed so they never freeze into the post source.
 *
 * This is a read-only report; it changes nothing.
 */
class LintCommand
{
    /**
     * @param array<int, string> $args
     * @param array<string, string|bool> $assoc
     */
    public function __invoke(array $args, array $assoc): void
    {
        $converter = Converter::fromSettings();
        $rules = null;
        if (array_key_exists('rules', $assoc)) {
            // A bare `--rules` arrives as true, `--no-rules` as false.
            if (!is_string($assoc['rules'])) {
                WP_CLI::error('--rules needs a value, e.g. --rules=heading-marker-mixed:on');
            }
            $rules = self::rulesOption($assoc['rules']);
        }

        $ids = isset($assoc['post'])
            ? [(int)$assoc['post']]
            : get_posts([
                'post_type' => $assoc['post_type'] ?? 'any',
                'post_status' => 'any',
                'numberposts' => -1,
                'fields' => 'ids',
            ]);

        $rows = [];
        $errors = 0;
        $withWarnings = 0;
        $withNotes = 0;
        foreach ($ids as $id) {
            $id = (int)$id;
            $postObj = get_post($id);
            if (!$postObj) {
                continue;
            }
            $sources = $this->carveSources($postObj);
            if ($sources === []) {
                continue;
            }

            // Render exactly as the front end would: raw HTML is gated on the
            // post author's capability, not the site setting.
            $safe = Plugin::safeForAuthor((int)$postObj->post_author);

            $status = 'ok';
            $notes = [];
            ['findings' => $findings, 'failures' => $failures] = self::engineFindings($converter, $sources, $rules);
            if ($failures !== []) {
                $status = 'error';
            }
            foreach ($sources as $source) {
                try {
                    $post = $converter->toHtml($source, 'post', null, $safe);
                    $editor = $converter->toHtml($source, 'editor', null, $safe);
                } catch (Throwable $e) {
                    $status = 'error';
                    $notes[] = 'render threw: ' . $e->getMessage();

                    continue;
                }
                if (trim($source) !== '' && trim($post) === '') {
                    $status = 'error';
                    $notes[] = 'empty render';

                    continue;
                }
                if ($post !== $editor) {
                    foreach ($this->simplifiedFeatures($post) as $feature) {
                        $notes[$feature] = $feature;
                    }
                }
            }

            $warnings = array_filter($findings, static fn (string $finding): bool => !str_contains($finding, ' nextpage-portability '));
            if ($status === 'ok' && $warnings !== []) {
                $status = 'warn';
            }
            if ($status === 'error') {
                $errors++;
            }
            if ($warnings !== []) {
                $withWarnings++;
            }
            if ($status !== 'error' && $notes !== []) {
                $withNotes++;
            }

            $simplifies = implode(', ', array_values($notes)) ?: '-';
            $rows[] = $id;
            WP_CLI::log(sprintf(
                '%-6s #%d  %s  [visual editor simplifies: %s]',
                strtoupper($status),
                $id,
                (string)get_the_title($id),
                $simplifies,
            ));
            foreach ([...$failures, ...$findings] as $finding) {
                WP_CLI::log('       ' . $finding);
            }
        }

        if ($rows === []) {
            WP_CLI::success('No Carve-enabled posts found.');

            return;
        }

        WP_CLI::success(sprintf(
            '%d Carve post(s): %d error(s), %d with lint warnings, %d with visual-editor caveats.',
            count($rows),
            $errors,
            $withWarnings,
            $withNotes,
        ));
    }

    /**
     * Read `--rules=id:on,id:off` (a bare id means on). An unknown rule or
     * state stops the command instead of linting with a silently dropped rule.
     *
     * @param string $value
     *
     * @return array<string, string>
     */
    public static function rulesOption(string $value): array
    {
        ['rules' => $rules, 'invalid' => $invalid] = LintRules::parse(str_replace(',', "\n", $value));
        if ($invalid !== []) {
            WP_CLI::error('Unknown lint rule or state (use rule-id:on or rule-id:off): ' . implode(', ', $invalid));
        }
        // An empty list would silently drop the site's configured rules.
        if ($rules === []) {
            WP_CLI::error('--rules lists no rule, e.g. --rules=heading-marker-mixed:on');
        }

        return $rules;
    }

    /**
     * Run carve-php's document linter over each source and format every
     * finding as `line:column rule message`, prefixed with the source's
     * position when a post holds more than one. A linter that throws is a
     * failure, not a finding: no rule result exists for that source.
     *
     * @param \WpCarve\Converter $converter
     * @param array<int, string> $sources
     * @param array<string, string>|null $rules Rule states; null uses the `lint_rules` setting.
     *
     * @return array{findings: array<int, string>, failures: array<int, string>}
     */
    public static function engineFindings(Converter $converter, array $sources, ?array $rules = null): array
    {
        $findings = [];
        $failures = [];
        $label = count($sources) > 1;
        if ($rules !== null) {
            $converter = $converter->withLintRules($rules);
        }
        foreach (array_values($sources) as $i => $source) {
            try {
                $warnings = $converter->lint($source);
            } catch (Throwable $e) {
                $failures[] = ($label ? 'source ' . ($i + 1) . ' ' : '') . 'lint threw: ' . $e->getMessage();

                continue;
            }
            foreach ($warnings as $warning) {
                $findings[] = sprintf(
                    '%s%d:%d %s %s',
                    $label ? 'source ' . ($i + 1) . ' ' : '',
                    $warning->line,
                    $warning->column,
                    $warning->rule,
                    $warning->message,
                );
            }
        }

        return ['findings' => $findings, 'failures' => $failures];
    }

    /**
     * Collect every Carve source in a post: the raw content of a "Render as
     * Carve" post (the same body the `the_content` filter renders), plus the
     * `carve` attribute of each carve/markup block, including blocks nested
     * inside container blocks (Group, Columns, ...).
     *
     * @param \WP_Post $post
     *
     * @return array<int, string>
     */
    private function carveSources(WP_Post $post): array
    {
        $sources = [];
        if (get_post_meta($post->ID, '_wpcarve_enabled', true)) {
            $sources[] = (string)$post->post_content;
        }

        $this->collectBlockSources(parse_blocks((string)$post->post_content), $sources);

        return array_values(array_filter($sources, static fn (string $s): bool => trim($s) !== ''));
    }

    /**
     * Recursively collect carve/markup block sources, descending into
     * innerBlocks so nested Carve blocks are not missed.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @param array<int, string> $sources
     */
    private function collectBlockSources(array $blocks, array &$sources): void
    {
        foreach ($blocks as $block) {
            if (($block['blockName'] ?? '') === 'carve/markup' && isset($block['attrs']['carve'])) {
                $sources[] = (string)$block['attrs']['carve'];
            }
            if (!empty($block['innerBlocks']) && is_array($block['innerBlocks'])) {
                $this->collectBlockSources($block['innerBlocks'], $sources);
            }
        }
    }

    /**
     * Which generated features appear in the front-end render but are stripped
     * from the visual-editor seed.
     *
     * @return array<int, string>
     */
    private function simplifiedFeatures(string $postHtml): array
    {
        $found = [];
        if (str_contains($postHtml, 'class="toc"')) {
            $found[] = 'table of contents';
        }
        if (str_contains($postHtml, 'class="permalink"')) {
            $found[] = 'heading permalinks';
        }
        if (str_contains($postHtml, '<abbr')) {
            $found[] = 'abbreviations';
        }
        foreach (Diagrams::all() as $name => $diagram) {
            $class = (string)($diagram['class'] ?? $name);
            if ($class !== '' && str_contains($postHtml, 'class="' . $class . '"')) {
                $found[] = 'diagrams';

                break;
            }
        }

        return $found;
    }
}
