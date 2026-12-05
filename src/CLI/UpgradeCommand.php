<?php

declare(strict_types=1);

namespace WpCarve\CLI;

if (!defined('ABSPATH')) {
    exit;
}

use InvalidArgumentException;
use RuntimeException;
use WP_CLI;
use WpCarve\Upgrade\CarveCliRunner;
use WpCarve\Upgrade\ContentUpgrader;

/**
 * Upgrades stored Carve 0.1 source to Carve 0.2 with the carve-js `carve upgrade` command.
 */
final class UpgradeCommand
{
    /**
     * Upgrade Carve 0.1 source in posts, blocks and comments to Carve 0.2.
     *
     * Runs a dry run unless --write is given. Only sources whose upgrade check
     * passes are written; mismatches are listed for a manual edit. Sources that
     * were upgraded before, or saved after the 0.2 plugin was installed, are
     * skipped; --post upgrades a post saved since then, --since moves that date.
     *
     * ## OPTIONS
     *
     * [--post=<id>]
     * : Upgrade one post, and with --comments only its comments.
     *
     * [--post_type=<type>]
     * : Limit to one post type.
     * ---
     * default: any
     * ---
     *
     * [--comments]
     * : Also upgrade approved Carve comments.
     *
     * [--all-comments]
     * : Also upgrade Carve comments of every status.
     *
     * [--since=<datetime>]
     * : UTC time the site moved to Carve 0.2, as Y-m-d H:i:s. Content saved since then is skipped.
     * Defaults to the wpcarve_syntax_02_since option.
     *
     * [--write]
     * : Store the upgraded source. Without it nothing is saved.
     *
     * [--verbose]
     * : List each upgrade record.
     *
     * [--carve=<command>]
     * : Path of the carve-js `carve` command.
     * ---
     * default: carve
     * ---
     *
     * ## EXAMPLES
     *
     *     wp carve upgrade
     *     wp carve upgrade --post=123 --verbose
     *     wp carve upgrade --comments --write
     *
     * @param array<int, string> $args
     * @param array<string, mixed> $assoc
     */
    public function __invoke(array $args, array $assoc): void
    {
        $command = apply_filters('wpcarve_upgrade_command', [(string)($assoc['carve'] ?? 'carve')]);
        try {
            if (!is_array($command)) {
                throw new RuntimeException('Invalid Carve command filter result.');
            }
            if (array_key_exists('since', $assoc) && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', (string)$assoc['since']) !== 1) {
                throw new RuntimeException('--since takes a UTC time as Y-m-d H:i:s.');
            }
            $runner = new CarveCliRunner(array_values($command));
            WP_CLI::line(array_key_exists('write', $assoc) ? 'Upgrade write mode' : 'Upgrade dry run; no content will be saved.');
            $upgrader = new ContentUpgrader($runner);
            $rows = $upgrader->run([
                ...(array_key_exists('post', $assoc) ? ['post' => $assoc['post']] : []),
                'post_type' => $assoc['post_type'] ?? 'any',
                'comments' => array_key_exists('comments', $assoc) || array_key_exists('all-comments', $assoc),
                'all_comments' => array_key_exists('all-comments', $assoc),
                'write' => array_key_exists('write', $assoc),
                ...(array_key_exists('since', $assoc) ? ['since' => (string)$assoc['since']] : []),
            ]);
            $changed = $writable = $written = $review = $failed = 0;
            foreach ($rows as $row) {
                $result = $row['result'];
                $changed += (int)$result->changed;
                $writable += (int)$result->writable();
                $written += (int)$row['written'];
                $review += (int)($result->check === 'mismatch');
                $target = $row['kind'] . ' ' . $row['id'] . ($row['index'] === null ? '' : ' block ' . $row['index']);
                WP_CLI::line(sprintf('%s: %s, %s, %d record(s)', $target, $result->changed ? 'changed' : 'unchanged', $result->check, count($result->records)));
                if ($row['error'] !== null) {
                    $failed++;
                    WP_CLI::warning(sprintf('%s was not written: %s', $target, $row['error']));
                }
                if (array_key_exists('verbose', $assoc)) {
                    foreach ($result->records as $record) {
                        WP_CLI::line(sprintf('  %s line %s: %s', $record['entry'] ?? '', $record['line'] ?? '', $record['message'] ?? ''));
                    }
                }
            }
            foreach ($upgrader->skipped() as $target => $reason) {
                WP_CLI::line(sprintf('%s: skipped, %s', $target, $reason));
            }
            WP_CLI::line(sprintf('Targets: %d; changed: %d; writable: %d; written: %d; failed: %d; needing review: %d; skipped: %d.', count($rows), $changed, $writable, $written, $failed, $review, count($upgrader->skipped())));
        } catch (RuntimeException | InvalidArgumentException $exception) {
            WP_CLI::error($exception->getMessage());
        }
    }
}
