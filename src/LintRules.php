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
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = preg_split('/\s*[:=\s]\s*/', $line, 2) ?: [$line];
            $id = $parts[0];
            $state = strtolower(trim($parts[1] ?? 'on'));
            if (LintRule::tryFrom($id) === null || !in_array($state, ['on', 'off'], true)) {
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
     * @return array<string, string>
     */
    public static function configured(): array
    {
        $rules = self::parse((string)Settings::get('lint_rules'))['rules'];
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
            if (!is_string($id) || LintRule::tryFrom($id) === null) {
                continue;
            }
            $state = is_bool($state) ? ($state ? 'on' : 'off') : $state;
            if ($state === 'on' || $state === 'off') {
                $out[$id] = $state;
            }
        }

        return $out;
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
