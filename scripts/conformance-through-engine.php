<?php
/**
 * Render every `render` example of the Carve 0.2 conformance file
 * (spec/0.2/conformance/examples.json in markup-carve/carve) through the engine
 * this plugin ships, and count the ones whose HTML differs.
 *
 *   php scripts/conformance-through-engine.php <examples.json> [--list] [--baseline=<file>] [--spec-dir=<dir>]
 *
 * Prints key=value lines for the workflow to read. With --baseline it exits
 * non-zero when an example outside the recorded list renders differently. With --spec-dir it counts the example
 * headers of the 0.2 documents in that directory and fails when examples.json does not hold that many, so a
 * truncated file cannot pass as a clean run.
 */

declare(strict_types=1);

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\OptionDefault;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Option\UrlPolicy;
use MarkupCarve\Carve\Options;

/**
 * @var array<int, string> $arguments
 */
$arguments = $_SERVER['argv'] ?? [];
$rest = array_slice($arguments, 1);
$list = in_array('--list', $rest, true);
$positional = array_values(array_filter($rest, static fn (string $a): bool => !str_starts_with($a, '--')));
$baselineFile = null;
$specDir = null;
foreach ($rest as $arg) {
    if (str_starts_with($arg, '--baseline=')) {
        $baselineFile = substr($arg, strlen('--baseline='));
    }
    if (str_starts_with($arg, '--spec-dir=')) {
        $specDir = substr($arg, strlen('--spec-dir='));
    }
}
if (count($positional) < 1 || !is_file($positional[0])) {
    fwrite(STDERR, "usage: conformance-through-engine.php <examples.json> [--list] [--baseline=<file>]\n");
    exit(2);
}

require __DIR__ . '/../vendor/autoload.php';

if (!class_exists(Carve::class)) {
    fwrite(STDERR, '::error::the installed engine has no ' . Carve::class . "; nothing can be measured\n");
    exit(1);
}

$data = json_decode((string)file_get_contents($positional[0]), true);
$examples = is_array($data) ? ($data['examples'] ?? null) : null;
if (!is_array($examples) || $examples === []) {
    fwrite(STDERR, "::error::{$positional[0]} holds no examples; nothing would be measured\n");
    exit(1);
}

if ($specDir !== null) {
    // The example header of scripts/lib/spec2-examples.mjs in markup-carve/carve, which generates examples.json.
    $declared = 0;
    foreach (glob($specDir . '/*.md') ?: [] as $document) {
        $declared += preg_match_all('/^Example \\d+ \\((?:generated|unverified|verified)[^)]*\\)\\s*$/m', (string)file_get_contents($document));
    }
    if ($declared === 0 || $declared !== count($examples)) {
        fwrite(STDERR, "::error::the documents in {$specDir} declare {$declared} examples, but {$positional[0]} holds " . count($examples) . "; a truncated or stale file is no clean run\n");
        exit(1);
    }
}

$wrong = [];
$threw = 0;
$rendered = 0;
$attempted = 0;
foreach ($examples as $example) {
    if (!is_array($example) || ($example['kind'] ?? '') !== 'render') {
        continue;
    }
    $expected = $example['expected'] ?? null;
    $html = is_array($expected) ? ($expected['html'] ?? null) : null;
    $pieces = is_array($expected) ? ($expected['htmlIncludes'] ?? null) : null;
    if (is_string($pieces)) {
        $pieces = [$pieces];
    }
    $rendered++;
    $id = is_scalar($example['id'] ?? null) ? (string)$example['id'] : '?';
    if (!is_string($html) && !is_array($pieces)) {
        // A render example with no expectation measures nothing; count it rather than skip it.
        $wrong[] = $id;

        continue;
    }
    $input = is_string($example['input'] ?? null) ? $example['input'] : '';
    $options = is_array($example['options'] ?? null) ? $example['options'] : [];
    $attempted++;
    try {
        $social = $options['social'] ?? null;
        $policy = $options['urlPolicy'] ?? null;
        $headingId = $options['headingIds'] ?? null;
        $mentionUrl = is_array($social) ? ($social['mentionUrl'] ?? null) : null;
        $tagUrl = is_array($social) ? ($social['tagUrl'] ?? null) : null;
        $allow = is_array($policy) ? ($policy['allow'] ?? null) : null;
        $deny = is_array($policy) ? ($policy['deny'] ?? null) : null;
        if (($headingId !== null && !is_string($headingId)) || ($mentionUrl !== null && !is_string($mentionUrl))
            || ($tagUrl !== null && !is_string($tagUrl)) || ($allow !== null && !is_array($allow))
            || ($deny !== null && !is_array($deny))) {
            throw new InvalidArgumentException('Malformed conformance options.');
        }
        $readScheme = static function ($scheme): string {
            if (!is_string($scheme)) {
                throw new InvalidArgumentException('Malformed conformance URL scheme.');
            }

            return $scheme;
        };
        $allow = $allow === null ? null : array_values(array_map($readScheme, $allow));
        $deny = $deny === null ? null : array_values(array_map($readScheme, $deny));
        $got = Carve::render($input, new Options(
            headingIds: $headingId === null ? OptionDefault::Unset : HeadingIds::from($headingId),
            rawHtml: array_key_exists('rawHtml', $options) ? $options['rawHtml'] : OptionDefault::Unset,
            roundtrip: array_key_exists('roundtrip', $options) ? $options['roundtrip'] : OptionDefault::Unset,
            profile: isset($options['profile']) ? RenderProfile::from($options['profile']) : OptionDefault::Unset,
            mode: isset($options['mode']) ? RenderMode::from($options['mode']) : OptionDefault::Unset,
            social: array_key_exists('social', $options) ? new Social(
                mentionUrl: $mentionUrl,
                tagUrl: $tagUrl,
            ) : OptionDefault::Unset,
            urlPolicy: array_key_exists('urlPolicy', $options) ? new UrlPolicy(
                allow: $allow,
                deny: $deny,
            ) : OptionDefault::Unset,
        ));
    } catch (Throwable) {
        $threw++;
        $wrong[] = $id;

        continue;
    }
    // The conformance README compares HTML byte for byte; `htmlIncludes` names pieces the output holds.
    $differs = is_string($html) ? $got !== $html : false;
    foreach (is_array($pieces) ? $pieces : [] as $piece) {
        $differs = $differs || !is_string($piece) || !str_contains($got, $piece);
    }
    if ($differs) {
        $wrong[] = $id;
    }
}

if ($attempted > 0 && $threw === $attempted) {
    fwrite(STDERR, "::error::every render example threw, so the installed engine does not run\n");
    exit(1);
}
if ($rendered === 0) {
    fwrite(STDERR, "::error::no render examples in {$positional[0]}\n");
    exit(1);
}
if ($list) {
    foreach ($wrong as $id) {
        fwrite(STDOUT, "wrong: {$id}\n");
    }
}
fwrite(STDOUT, "documents={$rendered}\n");
fwrite(STDOUT, 'wrong=' . count($wrong) . "\n");
fwrite(STDOUT, "threw={$threw}\n");

if ($baselineFile !== null) {
    $lines = is_readable($baselineFile) ? file($baselineFile, FILE_IGNORE_NEW_LINES) : false;
    if ($lines === false) {
        fwrite(STDERR, "::error::cannot read the baseline {$baselineFile}\n");
        exit(1);
    }
    $known = array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== '' && !str_starts_with($l, '#'));
    $new = array_values(array_diff($wrong, $known));
    foreach ($new as $id) {
        fwrite(STDERR, "::error::{$id} renders differently from the conformance example and is not in the baseline\n");
    }
    exit($new === [] ? 0 : 1);
}
