<?php

declare(strict_types=1);

/**
 * Render and lint through a staged (and downgraded) plugin tree, outside
 * WordPress. Parsing alone cannot catch a downgrade that changes behavior:
 * rewriting carve-php's xxh3 hashes to md5 kept every file parseable and made
 * every lint call throw in the shipped 0.2.3 zip.
 *
 * Usage: php scripts/smoke-dist.php [dist-dir]   (default: build/dist/carve-markup)
 */

define('ABSPATH', sys_get_temp_dir() . '/');

function get_option(string $name, mixed $default = false): mixed
{
    return $default;
}

function apply_filters(string $tag, mixed $value, mixed ...$args): mixed
{
    return $value;
}

$dist = rtrim($argv[1] ?? dirname(__DIR__) . '/build/dist/carve-markup', '/');
require $dist . '/vendor/autoload.php';

$failures = [];
$converter = new WpCarve\Converter([]);

$html = MarkupCarve\Carve\Carve::render("# Smoke\n\nSome *strong* text.\n");
if (!str_contains($html, '<strong>strong</strong>')) {
    $failures[] = 'render: ' . $html;
}

$rules = static fn (array $findings): array => array_map(static fn (WpCarve\LintFinding $f): string => $f->rule, $findings);
try {
    if (!in_array('bare-html-tag', $rules($converter->lint("Text <b>x</b> here.\n")), true)) {
        $failures[] = 'lint: bare-html-tag not reported';
    }
    $styled = $converter->withLintRules(['heading-marker-mixed' => 'on'])->lint("# One\n\n== Two\n");
    if (!in_array('heading-marker-mixed', $rules($styled), true)) {
        $failures[] = 'lint: heading-marker-mixed not reported when turned on';
    }
} catch (Throwable $e) {
    $failures[] = 'lint threw: ' . $e->getMessage();
}

// PHP 8.4 reports `Foo $foo = null` as deprecated, which the downgrade can write.
$implicit = '/^(?!\h*(?:\*|\/|#))(?:.*[(,])?\h*(?:(?:public|protected|private|readonly)\h+)*(?!(?:mixed|null)\h)\\\\?[a-z_][\w\\\\]*\h+&?\$\w+\h*=\h*null\h*[,)]/im';
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dist, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() === 'php' && preg_match($implicit, (string)file_get_contents((string)$file)) === 1) {
        $failures[] = 'implicitly nullable parameter in ' . $file;
    }
}

if ($failures !== []) {
    fwrite(STDERR, "The staged plugin tree fails the smoke test:\n  - " . implode("\n  - ", $failures) . "\n");
    exit(1);
}
echo "The staged plugin tree renders and lints.\n";
