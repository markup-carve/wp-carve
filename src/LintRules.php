<?php

declare(strict_types=1);

namespace WpCarve;

use MarkupCarve\Carve\Option\LintRule;
use MarkupCarve\Carve\Option\RuleState;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Site-wide lint rule states: the `lint_rules` setting, one `rule-id: on|off`
 * per line, passed to carve-php and carve-js as their `rules` option.
 */
final class LintRules
{
    /**
     * @var string
     */
    public const FILTER = 'wpcarve_lint_rules';

    /**
     * Rule ids the engine accepts but a state alone cannot run here: the
     * platform checks also need the `platforms` option, the others are void.
     *
     * @var array<int, string>
     */
    private const UNSUPPORTED = [
        'platform-issue-reference',
        'platform-mention-token',
        'references-placement-in-container',
        'table-row-without-closing-pipe',
    ];

    /**
     * Read `rule-id: on|off` lines. A bare id means on; blank lines and lines
     * starting with `#` are skipped. A later line for the same rule wins.
     *
     * @param string $text
     *
     * @return array{rules: array<string, string>, invalid: array<int, string>}
     */
    public static function parse(string $text): array
    {
        $rules = [];
        $invalid = [];
        // Not \R: without UTF-8 mode it splits on the 0x85 byte inside characters.
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = preg_split('/\s*[:=\s]\s*/', $line, 2) ?: [$line];
            $id = $parts[0];
            $state = strtolower(trim($parts[1] ?? 'on'));
            if (!self::supported($id) || !in_array($state, ['on', 'off'], true)) {
                $invalid[] = $line;

                continue;
            }
            $rules[$id] = $state;
        }

        return ['rules' => $rules, 'invalid' => $invalid];
    }

    /**
     * The configured rule states after the `wpcarve_lint_rules` filter. Entries
     * the engine does not know are dropped, so a filter cannot break linting.
     *
     * @param string|null $text `lint_rules` setting text; null reads the stored setting.
     *
     * @return array<string, string>
     */
    public static function configured(?string $text = null): array
    {
        $rules = self::parse($text ?? (string)Settings::get('lint_rules'))['rules'];
        $filtered = apply_filters(self::FILTER, $rules);

        return self::valid(is_array($filtered) ? $filtered : $rules);
    }

    /**
     * @param array<mixed> $rules
     *
     * @return array<string, string>
     */
    public static function valid(array $rules): array
    {
        $out = [];
        foreach ($rules as $id => $state) {
            if (!is_string($id) || !self::supported($id)) {
                continue;
            }
            $state = is_bool($state) ? ($state ? 'on' : 'off') : $state;
            if ($state === 'on' || $state === 'off') {
                $out[$id] = $state;
            }
        }

        return $out;
    }

    private static function supported(string $id): bool
    {
        return LintRule::tryFrom($id) !== null && !in_array($id, self::UNSUPPORTED, true);
    }

    /**
     * @param array<string, string> $rules
     *
     * @return array<string, \MarkupCarve\Carve\Option\RuleState>
     */
    public static function toEngine(array $rules): array
    {
        return array_map(static fn (string $state): RuleState => RuleState::from($state), $rules);
    }
}
