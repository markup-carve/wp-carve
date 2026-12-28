<?php

declare(strict_types=1);

namespace WpCarve\Extension;

if (!defined('ABSPATH')) {
    exit;
}

use Phiki\Theme\Theme;
use Throwable;
use Torchlight\Engine\Engine;
use Torchlight\Engine\Options;

/**
 * Server-side syntax highlighting via Torchlight Engine (parity with wp-djot).
 *
 * Torchlight Engine highlights with TextMate grammars locally -- no API token,
 * no network. Replaces each
 * fenced block's `<pre><code>` with themed, highlighted HTML. Opt-in; requires
 * the suggested `torchlight/engine` package (it no-ops if absent).
 */
class TorchlightExtension
{
    private ?Engine $engine = null;

    /**
     * Cache of base-theme-name => resolved theme name to render with (either a
     * registered carve-tuned variant, or the base name when tuning is skipped).
     *
     * @var array<string, string>
     */
    private array $carveThemes = [];

    public function __construct(
        private string $theme = 'github-light',
        private bool $showLineNumbers = false,
        private string $themeDark = '',
    ) {
        if (class_exists(Engine::class)) {
            $this->engine = new Engine();
            // Register the Carve TextMate grammar so ```carve fences highlight
            // instead of falling back to plaintext. Ships in the
            // markup-carve/carve-grammars Composer package (parity with how
            // wp-djot registers php-collective/djot-grammars).
            $grammarDir = dirname(__DIR__, 2) . '/vendor/markup-carve/carve-grammars/textmate';
            $grammars = $this->engine->getEnvironment()->grammars;
            if (file_exists($grammarDir . '/carve.tmLanguage.json')) {
                $grammars->register('carve', $grammarDir . '/carve.tmLanguage.json');
            }
            // carve-grammars' csv/tsv grammars scope the separator and quoted
            // fields; phiki's own color columns only. The Carve grammar embeds
            // them by scope (a csv fence nested in a carve fence), and phiki has
            // no public API to map a scope.
            foreach (['csv', 'tsv'] as $language) {
                $path = $grammarDir . '/' . $language . '.tmLanguage.json';
                if (!file_exists($path)) {
                    continue;
                }
                $grammars->register($language, $path);
                (function (string $scope, string $name): void {
                    $this->scopesToGrammar[$scope] = $name;
                })->call($grammars, 'text.' . $language . '.carve', $language);
            }
        }
    }

    /**
     * Highlight one code block; the converter calls it from the engine's
     * `codeBlockRenderer` option.
     *
     * @param string $code The block source.
     * @param string $language The fence language.
     * @param array<string, mixed> $attrs Block attributes; `class` is a space-separated list.
     * @param bool $isDiff Whether the block or its figure carries the `diff` class.
     * @param string $plain The engine's own block, whose other attributes are kept.
     *
     * @return string|null The highlighted HTML, or null to keep the engine's block.
     */
    public function highlight(string $code, string $language, array $attrs = [], bool $isDiff = false, string $plain = ''): ?string
    {
        if ($this->engine === null) {
            return null;
        }
        $language = $language !== '' ? $language : 'text';
        $classes = array_values(array_filter(explode(' ', (string)($attrs['class'] ?? ''))));
        // In a tsv body the tab is the separator the grammar scopes. A tsv
        // fence nested in a carve fence still gets spaces, so it stays plain.
        $code = $language === 'tsv' ? $code : str_replace("\t", '    ', $code);
        // A `{.diff}` fence keeps its markers out of the highlighter: they are
        // stripped here and restored after, the same order
        // carve-grammars/diff/index.js uses.
        $diffMarkers = [];
        if ($isDiff || in_array('diff', $classes, true)) {
            [$code, $diffMarkers] = self::stripDiffMarkers($code);
        }
        $gutter = in_array('line-numbers', $classes, true) || $this->showLineNumbers;
        $startValue = (string)($attrs['data-line-start'] ?? '1');
        $start = preg_match('/^[1-9][0-9]*$/D', $startValue) === 1 ? (int)$startValue : 1;
        $overrides = ['withGutter' => $gutter];
        if ($start !== 1) {
            $overrides['lineNumbersStart'] = $start;
        }

        // Per-block theme override: `{theme=dracula}` on the fence wins over
        // the global setting. An unknown theme throws and falls back below.
        $blockTheme = isset($attrs['theme']) && is_string($attrs['theme']) && $attrs['theme'] !== ''
            ? $attrs['theme']
            : null;
        $light = $blockTheme ?? $this->theme;
        $dark = $blockTheme === null && $this->themeDark !== '' && $this->themeDark !== $light
            ? $this->themeDark
            : null;
        if ($language === 'carve') {
            $light = $this->carveTheme($light);
            $dark = $dark === null ? null : $this->carveTheme($dark);
        }
        $theme = $dark === null ? $light : ['light' => $light, 'dark' => $dark];

        try {
            $this->engine->setTorchlightOptions(Options::default()->mergeWith($overrides));
            $html = $this->engine->codeToHtml($code, $language, $theme);
            // The engine glues the class attribute onto the preceding quoted
            // style value (`style="..."class='...'`), which wp_kses drops.
            $html = preg_replace('/(["\'])class=/', '$1 class=', $html) ?? $html;
            // Normalize glued dual-theme variables INSIDE style attributes only.
            $html = preg_replace_callback(
                '/style=([\'"])(.*?)\1/s',
                static function (array $m): string {
                    $value = preg_replace('/(#[0-9a-fA-F]{3,8})(--)/', '$1;$2', $m[2]) ?? $m[2];
                    $value = preg_replace('/;{2,}/', ';', $value) ?? $value;

                    return 'style=' . $m[1] . $value . $m[1];
                },
                $html,
            ) ?? $html;
            if ($diffMarkers !== []) {
                $html = self::restoreDiffMarkers($html, $diffMarkers);
            }
            $html = self::highlightLines($html, (string)($attrs['data-highlight'] ?? ''));
            $html = self::keepAttributes($html, $plain);

            return rtrim($this->reapplyPreAttributes($html, $language, $classes, $attrs, $diffMarkers !== [] ? ['has-diff'] : []), "\n") . "\n";
        } catch (Throwable) {
            // Unknown grammar / theme: keep the engine's plain output.
            return null;
        }
    }

    /**
     * Copies `id`, `style`, `tabindex` and the like from the engine's `<pre>`,
     * which has filtered and escaped them. `class`, `title` and `data-*` get
     * their own treatment in reapplyPreAttributes().
     */
    private static function keepAttributes(string $html, string $plain): string
    {
        if (preg_match('/^\s*<pre\b([^>]*)>/', $plain, $pre) !== 1) {
            return $html;
        }
        preg_match_all('/\s(?!(?:class|title|theme|data-[^\s=]*)=)[^\s="]+="[^"]*"/', $pre[1], $kept);

        return str_starts_with($html, '<pre') ? '<pre' . implode('', $kept[0]) . substr($html, 4) : $html;
    }

    private static function highlightLines(string $html, string $value): string
    {
        if (preg_match('/^[1-9][0-9]*(?:-[1-9][0-9]*)?(?:,[1-9][0-9]*(?:-[1-9][0-9]*)?)*$/D', $value) !== 1) {
            return $html;
        }

        $ranges = [];
        foreach (explode(',', $value) as $part) {
            $ends = array_map('intval', explode('-', $part));
            $ranges[] = [$ends[0], end($ends)];
        }
        $line = 0;

        return preg_replace_callback(
            '/<div\b(?P<before>[^>]*?)class=(?P<quote>[\'"])(?P<classes>[^\'"]*)(?P=quote)(?P<after>[^>]*)>/s',
            static function (array $m) use ($ranges, &$line): string {
                if (!in_array('line', preg_split('/\s+/', $m['classes']) ?: [], true)) {
                    return $m[0];
                }

                $line++;
                foreach ($ranges as [$first, $last]) {
                    if ($line >= $first && $line <= $last) {
                        return '<div' . $m['before'] . 'class=' . $m['quote'] . $m['classes'] . ' line-highlight' . $m['quote'] . $m['after'] . '>';
                    }
                }

                return $m[0];
            },
            $html,
        ) ?? $html;
    }

    /**
     * Resolve (and lazily register) a carve-tuned variant of a base theme.
     *
     * phiki matches theme rules by exact scope, so a base theme's generic
     * `markup.bold` rule never reaches carve's `markup.bold.carve` tokens - the
     * inline-markup constructs render with no distinct style. This overlays
     * exact-scope rules for the carve markup scopes onto the base theme so a
     * ```carve fence shows strong/emphasis/highlight/etc the way the rendered
     * output does. Degrades to the base theme name if it cannot be loaded/parsed.
     */
    private function carveTheme(string $base): string
    {
        if (isset($this->carveThemes[$base])) {
            return $this->carveThemes[$base];
        }

        $fallback = $this->carveThemes[$base] = $base;
        if ($this->engine === null || !class_exists(Theme::class)) {
            return $fallback;
        }

        $path = dirname(__DIR__, 2) . '/vendor/torchlight/engine/resources/themes/normalized/' . $base . '.json';
        if (!is_file($path)) {
            return $fallback;
        }
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data)) {
            return $fallback;
        }

        // Give each inline-markup scope a distinct foreground so it stands out
        // in the fence. Torchlight/phiki emits `color` reliably but drops
        // `fontStyle`, so bold/italic/etc are distinguished by hue (plus a
        // background for highlight, mirroring <mark>), not by weight/slant.
        // Two palettes: the overlay must match the BASE THEME'S brightness -
        // GitHub-light hues on github-dark's #24292e background are unreadable
        // (that exact mix shipped once). The normalized theme json's `type`
        // field is unreliable (torchlight normalizes every theme to "dark"),
        // so brightness is derived from the editor background's luminance.
        $dark = $this->isDarkBackground((string)($data['colors']['editor.background'] ?? ''), $base);
        $overlay = $dark ? [
            ['scope' => ['markup.bold.carve', 'punctuation.definition.bold.carve'], 'settings' => ['foreground' => '#ffab70']],
            ['scope' => ['markup.italic.carve', 'punctuation.definition.italic.carve'], 'settings' => ['foreground' => '#79b8ff']],
            ['scope' => ['markup.underline.text.carve', 'punctuation.definition.underline.carve'], 'settings' => ['foreground' => '#56d4dd']],
            ['scope' => ['markup.strikethrough.carve', 'punctuation.definition.strike.carve'], 'settings' => ['foreground' => '#959da5']],
            ['scope' => ['markup.highlight.carve', 'punctuation.definition.highlight.carve'], 'settings' => ['foreground' => '#ffd33d', 'background' => '#3a2d00']],
            ['scope' => ['markup.superscript.carve', 'markup.subscript.carve'], 'settings' => ['foreground' => '#b392f0']],
            ['scope' => ['markup.raw.inline.carve', 'punctuation.definition.raw.carve'], 'settings' => ['foreground' => '#79b8ff', 'background' => '#2f363d']],
            ['scope' => ['string.other.link.title.carve', 'markup.underline.link.carve', 'punctuation.definition.link.carve'], 'settings' => ['foreground' => '#79b8ff']],
            ['scope' => ['punctuation.definition.list.unnumbered.carve', 'punctuation.definition.list.numbered.carve', 'punctuation.definition.list.carve', 'punctuation.definition.checkbox.carve', 'constant.language.checkbox.carve'], 'settings' => ['foreground' => '#85e89d']],
            ['scope' => ['punctuation.definition.list.continuation.carve', 'keyword.operator.table.continuation.carve'], 'settings' => ['foreground' => '#79b8ff']],
            ['scope' => ['punctuation.separator.table.carve'], 'settings' => ['foreground' => '#6a737d']],
            ['scope' => ['keyword.operator.table.header.carve', 'keyword.operator.table.alignment.carve', 'keyword.operator.table.rowspan.carve', 'keyword.operator.table.colspan.carve'], 'settings' => ['foreground' => '#f97583']],
            ['scope' => ['markup.bold.italic.carve', 'punctuation.definition.bold-italic.carve'], 'settings' => ['foreground' => '#ffab70']],
            ['scope' => ['punctuation.definition.superscript.carve', 'punctuation.definition.subscript.carve'], 'settings' => ['foreground' => '#6a737d']],
            ['scope' => ['markup.math.carve', 'punctuation.definition.math.carve'], 'settings' => ['foreground' => '#b392f0']],
            ['scope' => ['variable.other.mention.carve', 'punctuation.definition.mention.carve'], 'settings' => ['foreground' => '#f97583']],
            ['scope' => ['variable.other.tag.carve', 'punctuation.definition.tag.carve'], 'settings' => ['foreground' => '#85e89d']],
            ['scope' => ['meta.attributes.carve', 'punctuation.definition.attributes.carve'], 'settings' => ['foreground' => '#ffab70']],
            ['scope' => ['markup.caption.carve'], 'settings' => ['foreground' => '#959da5']],
            ['scope' => ['punctuation.definition.caption.carve'], 'settings' => ['foreground' => '#ffab70']],
            ['scope' => ['fenced_code.block.language.carve'], 'settings' => ['foreground' => '#85e89d']],
            ['scope' => ['punctuation.definition.fenced.carve', 'punctuation.definition.admonition.carve'], 'settings' => ['foreground' => '#f97583']],
            ['scope' => ['markup.heading.carve', 'punctuation.definition.heading.carve'], 'settings' => ['foreground' => '#79b8ff']],
            ['scope' => ['constant.other.footnote.carve', 'punctuation.definition.footnote.carve'], 'settings' => ['foreground' => '#79b8ff']],
            ['scope' => ['punctuation.definition.image.carve'], 'settings' => ['foreground' => '#f97583']],
            ['scope' => ['markup.underline.link.image.carve'], 'settings' => ['foreground' => '#9ecbff']],
            ['scope' => ['entity.name.section.carve'], 'settings' => ['foreground' => '#79b8ff']],
        ] : [
            ['scope' => ['markup.bold.carve', 'punctuation.definition.bold.carve'], 'settings' => ['foreground' => '#953800']],
            ['scope' => ['markup.italic.carve', 'punctuation.definition.italic.carve'], 'settings' => ['foreground' => '#0550ae']],
            ['scope' => ['markup.underline.text.carve', 'punctuation.definition.underline.carve'], 'settings' => ['foreground' => '#0a6c74']],
            ['scope' => ['markup.strikethrough.carve', 'punctuation.definition.strike.carve'], 'settings' => ['foreground' => '#6a737d']],
            ['scope' => ['markup.highlight.carve', 'punctuation.definition.highlight.carve'], 'settings' => ['foreground' => '#9a6700', 'background' => '#fff8c5']],
            ['scope' => ['markup.superscript.carve', 'markup.subscript.carve'], 'settings' => ['foreground' => '#6f42c1']],
            // Inline code chip + links, so they read as distinctly as the marks.
            ['scope' => ['markup.raw.inline.carve', 'punctuation.definition.raw.carve'], 'settings' => ['foreground' => '#0a3069', 'background' => '#eff1f3']],
            ['scope' => ['string.other.link.title.carve', 'markup.underline.link.carve', 'punctuation.definition.link.carve'], 'settings' => ['foreground' => '#0969da']],
            // List / task markers (green).
            ['scope' => ['punctuation.definition.list.unnumbered.carve', 'punctuation.definition.list.numbered.carve', 'punctuation.definition.list.carve', 'punctuation.definition.checkbox.carve', 'constant.language.checkbox.carve'], 'settings' => ['foreground' => '#116329']],
            // Continuation marker (+), lone or with text, in bright blue.
            ['scope' => ['punctuation.definition.list.continuation.carve', 'keyword.operator.table.continuation.carve'], 'settings' => ['foreground' => '#0969da']],
            // Tables: pipes in muted gray, structural operators (header |=,
            // alignment, rowspan ^, colspan <) in a keyword red.
            ['scope' => ['punctuation.separator.table.carve'], 'settings' => ['foreground' => '#6a737d']],
            ['scope' => ['keyword.operator.table.header.carve', 'keyword.operator.table.alignment.carve', 'keyword.operator.table.rowspan.carve', 'keyword.operator.table.colspan.carve'], 'settings' => ['foreground' => '#cf222e']],
            ['scope' => ['markup.bold.italic.carve', 'punctuation.definition.bold-italic.carve'], 'settings' => ['foreground' => '#953800']],
            ['scope' => ['punctuation.definition.superscript.carve', 'punctuation.definition.subscript.carve'], 'settings' => ['foreground' => '#959da5']],
            ['scope' => ['markup.math.carve', 'punctuation.definition.math.carve'], 'settings' => ['foreground' => '#6f42c1']],
            ['scope' => ['variable.other.mention.carve', 'punctuation.definition.mention.carve'], 'settings' => ['foreground' => '#d73a49']],
            ['scope' => ['variable.other.tag.carve', 'punctuation.definition.tag.carve'], 'settings' => ['foreground' => '#22863a']],
            ['scope' => ['meta.attributes.carve', 'punctuation.definition.attributes.carve'], 'settings' => ['foreground' => '#e36209']],
            ['scope' => ['markup.caption.carve'], 'settings' => ['foreground' => '#6a737d']],
            ['scope' => ['punctuation.definition.caption.carve'], 'settings' => ['foreground' => '#e36209']],
            ['scope' => ['fenced_code.block.language.carve'], 'settings' => ['foreground' => '#22863a']],
            ['scope' => ['punctuation.definition.fenced.carve', 'punctuation.definition.admonition.carve'], 'settings' => ['foreground' => '#d73a49']],
            ['scope' => ['markup.heading.carve', 'punctuation.definition.heading.carve'], 'settings' => ['foreground' => '#005cc5']],
            ['scope' => ['constant.other.footnote.carve', 'punctuation.definition.footnote.carve'], 'settings' => ['foreground' => '#005cc5']],
            ['scope' => ['punctuation.definition.image.carve'], 'settings' => ['foreground' => '#d73a49']],
            ['scope' => ['markup.underline.link.image.carve'], 'settings' => ['foreground' => '#032f62']],
            ['scope' => ['entity.name.section.carve'], 'settings' => ['foreground' => '#005cc5']],
        ];
        if (in_array($base, ['github-light', 'github-dark'], true)) {
            $palette = self::syntaxPalette($dark);
            if ($palette !== []) {
                $shared = [
                    ['scope' => ['punctuation.definition.list.unnumbered.carve', 'punctuation.definition.list.numbered.carve', 'punctuation.definition.list.carve'], 'settings' => ['foreground' => $palette['list']]],
                    ['scope' => ['punctuation.definition.list.definition.carve', 'entity.name.tag.definition.term.carve', 'punctuation.definition.list.continuation.carve'], 'settings' => ['foreground' => $palette['definition']]],
                    ['scope' => ['constant.language.checkbox.carve', 'constant.language.checkbox.done.carve'], 'settings' => ['foreground' => $palette['task']]],
                    ['scope' => ['punctuation.definition.checkbox.carve', 'punctuation.definition.fenced.carve'], 'settings' => ['foreground' => $palette['muted']]],
                    ['scope' => ['fenced_code.block.language.carve', 'entity.name.abbreviation.carve', 'constant.other.raw.format.carve'], 'settings' => ['foreground' => $palette['language']]],
                    ['scope' => ['punctuation.separator.table.carve'], 'settings' => ['foreground' => $palette['tableBoundary']]],
                    ['scope' => ['keyword.operator.table.header.carve'], 'settings' => ['foreground' => $palette['tableHeader']]],
                    ['scope' => ['keyword.operator.table.alignment.carve'], 'settings' => ['foreground' => $palette['tableOperator']]],
                    ['scope' => ['keyword.operator.table.rowspan.carve', 'keyword.operator.table.colspan.carve'], 'settings' => ['foreground' => $palette['tableSpan']]],
                    ['scope' => ['keyword.operator.table.continuation.carve'], 'settings' => ['foreground' => $palette['tableContinuation']]],
                ];
                $replacementScopes = array_merge(...array_column($shared, 'scope'));
                foreach ($overlay as $index => $rule) {
                    $remaining = array_values(array_diff($rule['scope'], $replacementScopes));
                    if ($remaining === []) {
                        unset($overlay[$index]);
                    } else {
                        $overlay[$index]['scope'] = $remaining;
                    }
                }
                $overlay = array_merge(array_values($overlay), $shared);
            }
        }
        $data['tokenColors'] = array_merge($data['tokenColors'] ?? [], $overlay);
        $name = $base . '-carve';

        try {
            $this->engine->getEnvironment()->themes->register($name, Theme::parse($data));
        } catch (Throwable) {
            return $fallback;
        }

        return $this->carveThemes[$base] = $name;
    }

    /**
     * Load the copied syntax palette for the selected theme.
     *
     * @return array<string, string>
     */
    private static function syntaxPalette(bool $dark): array
    {
        static $palettes;
        if ($palettes === null) {
            $file = dirname(__DIR__, 2) . '/assets/syntax-palette.json';
            $json = is_file($file) ? file_get_contents($file) : false;
            $palettes = $json === false ? [] : json_decode($json, true);
            if (!is_array($palettes)) {
                $palettes = [];
            }
        }

        $colors = $palettes[$dark ? 'dark' : 'light'] ?? [];
        if (!is_array($colors)) {
            return [];
        }
        $result = [];
        foreach ($colors as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $result[$key] = $value;
            }
        }
        foreach (['list', 'definition', 'task', 'muted', 'language', 'tableBoundary', 'tableHeader', 'tableOperator', 'tableSpan', 'tableContinuation'] as $key) {
            if (!isset($result[$key])) {
                return [];
            }
        }

        return $result;
    }

    /**
     * A theme counts as dark when its editor background is dark. Relative
     * luminance over the hex background (3- or 6-digit); when the theme
     * carries no usable background, the theme NAME is the fallback signal.
     */
    private function isDarkBackground(string $hex, string $base): bool
    {
        $hex = ltrim(trim($hex), '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (preg_match('/^[0-9a-fA-F]{6}$/', $hex) !== 1) {
            return str_contains($base, 'dark') || str_contains($base, 'night') || str_contains($base, 'black');
        }
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));

        return (0.2126 * $r + 0.7152 * $g + 0.0722 * $b) / 255 < 0.5;
    }

    /**
     * Split a diff fence's code into marker-free lines and the markers.
     *
     * @return array{string, list<string>} The code the highlighter sees, and
     *   one marker per line (`+`, `-`, ` `, or `` for an unmarked line).
     */
    private static function stripDiffMarkers(string $code): array
    {
        $code = substr($code, -1) === "\n" ? substr($code, 0, -1) : $code;
        $bodies = [];
        $markers = [];
        foreach (explode("\n", $code) as $line) {
            $marker = $line !== '' && in_array($line[0], ['+', '-', ' '], true) ? $line[0] : '';
            $markers[] = $marker;
            $bodies[] = $marker !== '' ? substr($line, 1) : $line;
        }

        return [implode("\n", $bodies), $markers];
    }

    /**
     * Put each line's marker back into the highlighted markup.
     *
     * The engine wraps every line in `<div class='line'>`, in source order, so
     * the markers map back positionally. The marker span goes after a line
     * number when the gutter is on, and `+`/`-` lines gain the
     * `line diff add` / `line diff remove` classes the stylesheet and
     * carve-grammars/diff/carve-diff.css both key on.
     *
     * A client-side diff pass would have to read the marker from the DOM, not
     * from textContent: with the gutter on, the line number's digits come first.
     *
     * @param string $html
     * @param list<string> $markers
     */
    private static function restoreDiffMarkers(string $html, array $markers): string
    {
        $index = 0;
        $replaced = preg_replace_callback(
            '/<div\b(?P<before>[^>]*?)class=(?P<quote>[\'"])(?P<classes>[^\'"]*)(?P=quote)(?P<after>[^>]*)>'
                . '(?P<gutter>(?:<span\b[^>]*class=(?P<nq>[\'"])line-number(?P=nq)[^>]*>.*?<\/span>)?)/s',
            static function (array $m) use ($markers, &$index): string {
                $classes = preg_split('/\s+/', trim($m['classes'])) ?: [];
                if (!in_array('line', $classes, true)) {
                    return $m[0];
                }
                $marker = $markers[$index] ?? '';
                $index++;
                if ($marker === '+') {
                    $classes[] = 'diff';
                    $classes[] = 'add';
                } elseif ($marker === '-') {
                    $classes[] = 'diff';
                    $classes[] = 'remove';
                }
                $span = $marker !== ''
                    ? '<span class="diff-marker">' . esc_html($marker) . '</span>'
                    : '';

                return '<div' . $m['before'] . 'class=' . $m['quote'] . implode(' ', $classes)
                    . $m['quote'] . $m['after'] . '>' . $m['gutter'] . $span;
            },
            $html,
        );

        return is_string($replaced) ? $replaced : $html;
    }

    /**
     * @param string $html
     * @param string $language
     * @param list<string> $classes
     * @param array<string, mixed> $attrs
     * @param list<string> $additionalClasses
     */
    private function reapplyPreAttributes(string $html, string $language, array $classes, array $attrs, array $additionalClasses = []): string
    {
        $extraClasses = array_values(array_filter(
            array_merge($classes, $additionalClasses),
            static fn (string $class): bool => $class !== 'line-numbers',
        ));
        $extraAttrs = [];

        if (isset($attrs['title']) && is_scalar($attrs['title'])) {
            $extraAttrs['data-title'] = (string)$attrs['title'];
        }

        // Expose the language on the <pre> (the engine only sets it on the
        // scrolling <code>) so the stylesheet can pin a language pill.
        if ($language !== '' && $language !== 'text') {
            $extraAttrs['data-lang'] = $language;
        }

        foreach ($attrs as $name => $value) {
            if (
                is_string($name)
                && preg_match('/^data-[a-zA-Z0-9_.:-]+$/', $name) === 1
                && is_scalar($value)
            ) {
                $extraAttrs[$name] = (string)$value;
            }
        }

        $replaced = preg_replace_callback('/^<pre\b([^>]*)>/', function (array $matches) use ($extraClasses, $extraAttrs): string {
            $preAttrs = (string)$matches[1];
            if ($extraClasses !== []) {
                $preAttrs = $this->mergeClassAttribute($preAttrs, $extraClasses);
            }

            foreach ($extraAttrs as $name => $value) {
                $preAttrs .= sprintf(' %s="%s"', $name, $this->escapeAttribute($value));
            }

            return '<pre' . $preAttrs . '>';
        }, $html, 1);

        return is_string($replaced) ? $replaced : $html;
    }

    /**
     * @param string $attrs
     * @param list<string> $extraClasses
     */
    private function mergeClassAttribute(string $attrs, array $extraClasses): string
    {
        if (preg_match('/\sclass=(["\'])(.*?)\1/', $attrs, $matches) !== 1) {
            return $attrs . ' class="' . $this->escapeAttribute(implode(' ', $extraClasses)) . '"';
        }

        $classes = preg_split('/\s+/', trim((string)$matches[2])) ?: [];
        $classes = array_values(array_unique(array_filter(array_merge($classes, $extraClasses))));
        $classAttr = ' class=' . $matches[1] . $this->escapeAttribute(implode(' ', $classes)) . $matches[1];

        return preg_replace('/\sclass=(["\'])(.*?)\1/', $classAttr, $attrs, 1) ?? $attrs;
    }

    private function escapeAttribute(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
