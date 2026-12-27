<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Carve;

final class HostPresentation
{
    /**
     * @param array<string, mixed> $settings
     */
    public function __construct(private array $settings)
    {
    }

    /**
     * Features the 0.1 engine provided as extensions and 0.2 dropped, rebuilt
     * on the rendered HTML: external link attributes, heading permalinks, the
     * injected table of contents and turning mentions off.
     */
    public function html(string $html, string $context): string
    {
        $s = $this->settings;
        $isComment = $context === 'comment';
        $isEditor = $context === 'editor';
        $isFeed = $context === 'feed';

        // @mention and #tag are core syntax in 0.2 and cannot be denied, so with
        // mentions off the span the engine writes goes back to its text.
        if (empty($s['mentions_enabled'])) {
            $html = (string)preg_replace('/<span class="(?:mention|tag)"><strong>([@#][^<]*)<\/strong><\/span>/', '$1', $html);
        }
        if ($isComment) {
            return $html;
        }
        if (!empty($s['external_links'])) {
            $html = self::markExternalLinks($html, !empty($s['external_links_new_tab']), !empty($s['external_links_nofollow']));
        }
        if ($isEditor) {
            return $html;
        }
        // `::: toc` places a contents list where the author wrote it (the 0.1
        // TocPlacementExtension); not gated on toc_enabled, which controls the
        // injected list below.
        $html = (string)preg_replace_callback(
            '/<div class="toc">\s*<\/div>/',
            static fn (): string => '<nav class="toc"><ul>' . self::tocItems($html, 2, 6) . '</ul></nav>',
            $html,
        );
        if (!empty($s['toc_enabled']) && !$isFeed) {
            $html = self::injectToc(
                $html,
                (int)($s['toc_min_level'] ?? 2),
                (int)($s['toc_max_level'] ?? 4),
                (string)($s['toc_list_type'] ?? 'ul') === 'ol' ? 'ol' : 'ul',
                (string)($s['toc_position'] ?? 'top'),
            );
        }
        // A feed carries no CSS, so a hover-only anchor would show as a bare pilcrow.
        if (!empty($s['permalinks_enabled']) && !$isFeed) {
            $anchor = '<span class="permalink-wrapper"><a class="permalink" href="#$3" aria-label="' . esc_attr__('Permalink', 'carve-markup') . '">¶</a></span>';
            $html = (string)preg_replace('/<h([1-6])( id="([^"]+)")([^>]*)>(.*?)<\/h\1>/s', '<h$1$2$4>$5' . $anchor . '</h$1>', $html);
            // A shifted level above 6 renders as a div heading (C2-H-021).
            $html = (string)preg_replace('/<div( role="heading" aria-level="\d+")( id="([^"]+)")([^>]*)>(.*?)<\/div>/s', '<div$1$2$4>$5' . $anchor . '</div>', $html);
        }

        return $html;
    }

    private static function markExternalLinks(string $html, bool $newTab, bool $nofollow): string
    {
        $internal = self::internalHosts();

        return (string)preg_replace_callback(
            '/<a href="(https?:\/\/[^"]+)"([^>]*)>/i',
            static function (array $m) use ($internal, $newTab, $nofollow): string {
                $host = wp_parse_url(html_entity_decode($m[1]), PHP_URL_HOST);
                if (!is_string($host) || in_array(strtolower($host), array_map('strtolower', $internal), true)) {
                    return $m[0];
                }
                $attrs = $m[2];
                $authored = preg_match('/ rel="([^"]*)"/', $attrs, $rm) === 1 ? preg_split('/\s+/', trim($rm[1])) ?: [] : [];
                $rel = array_values(array_unique(array_filter(array_merge($authored, ['noopener', 'noreferrer', $nofollow ? 'nofollow' : '']))));
                $attrs = (string)preg_replace('/ rel="[^"]*"/', '', $attrs) . ' rel="' . implode(' ', $rel) . '"';
                if ($newTab && !str_contains($attrs, ' target=')) {
                    $attrs .= ' target="_blank"';
                }

                return '<a href="' . $m[1] . '"' . $attrs . '>';
            },
            $html,
        );
    }

    /**
     * A collapsible contents list of the headings in a level range, placed at
     * the top or bottom of the content (`none` places nothing).
     */
    private static function tocItems(string $html, int $min, int $max): string
    {
        preg_match_all('/<h([1-6]) id="([^"]+)"[^>]*>(.*?)<\/h\1>/s', $html, $matches, PREG_SET_ORDER);
        $items = '';
        foreach ($matches as $m) {
            $level = (int)$m[1];
            if ($level >= $min && $level <= $max) {
                $items .= '<li class="toc-level-' . $level . '"><a href="#' . $m[2] . '">' . wp_strip_all_tags($m[3]) . '</a></li>';
            }
        }

        return $items;
    }

    private static function injectToc(string $html, int $min, int $max, string $listType, string $position): string
    {
        $items = $position === 'none' ? '' : self::tocItems($html, $min, $max);
        if ($items === '') {
            return $html;
        }
        $toc = '<details class="toc"><summary>' . esc_html__('Table of Contents', 'carve-markup') . '</summary><'
            . $listType . '>' . $items . '</' . $listType . '></details>';

        return $position === 'bottom' ? $html . "\n" . $toc : $toc . "\n" . $html;
    }

    /**
     * The hosts that count as this site, so everything else is "external".
     *
     * A site can be reachable on more than one host - a staging domain, a
     * multisite mapping, a CDN - and only the site knows which. The filter is
     * the answer to that; the default is the one host WordPress is sure of.
     *
     * @return array<int, string>
     */
    private static function internalHosts(): array
    {
        $hosts = [];
        if (function_exists('home_url') && function_exists('wp_parse_url')) {
            $host = wp_parse_url((string)home_url(), PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $hosts[] = $host;
            }
        }

        /** @var array<int, string> $filtered */
        $filtered = (array)apply_filters('wpcarve_internal_hosts', $hosts);

        return array_values(array_filter(array_map('strval', $filtered), static fn (string $h): bool => $h !== ''));
    }

    /**
     * Adds the site-wide abbreviation definitions to a source, behind its
     * frontmatter, which only counts as such at the very start.
     */
    public function withAbbreviations(string $carve): string
    {
        $defs = $this->abbreviationDefs();
        // Up to the closing line only, so the body is not parsed twice. Without
        // one, frontmatter runs to the end and leaves no text to abbreviate.
        $block = '/\A(?:\xEF\xBB\xBF)?---[^\n]*(?:\z|\n(?:(?!---[ \t]*(?:\r?\n|\z))[^\n]*\n)*+(---[ \t]*(?=\r?\n|\z))?)/';
        if ($defs === '' || preg_match($block, $carve, $m) !== 1) {
            return $defs . $carve;
        }
        $closed = isset($m[1]);
        $first = Carve::parse($closed ? $m[0] : substr($carve, 0, strcspn($carve, "\n") + 1))->children[0] ?? null;
        if (!$first instanceof Frontmatter) {
            return $defs . $carve;
        }
        if (!$closed) {
            return $carve;
        }
        $end = $first->pos->endOffset;

        return substr($carve, 0, $end) . "\n\n" . $defs . substr($carve, $end);
    }

    /**
     * Site-wide abbreviation definitions, from a `KEY: expansion` per line
     * setting, emitted as Carve `*[KEY]: expansion` definition lines that render
     * nothing themselves but turn matching words into <abbr> across all content.
     */
    public function abbreviationDefs(): string
    {
        $raw = (string)($this->settings['abbreviations'] ?? '');
        if (trim($raw) === '') {
            return '';
        }
        $defs = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            if ($key === '' || $value === '') {
                continue;
            }
            $defs[] = '*[' . $key . ']: ' . $value;
        }

        return $defs !== [] ? implode("\n", $defs) . "\n\n" : '';
    }

    /**
     * A `{name}` URL template for an author or tag archive.
     *
     * Built from `home_url()` rather than `get_author_posts_url()` because the
     * extension needs a TEMPLATE and those functions need a resolved term - and
     * because a mention may name someone who is not a user here. Sites that
     * have moved their author base, or that route mentions somewhere else
     * entirely, replace the whole template through the filter.
     */
    public static function archiveTemplate(string $filter, string $base): string
    {
        $template = '/' . $base . '/{name}/';
        if (function_exists('home_url')) {
            $template = (string)home_url('/' . $base . '/{name}/');
        }

        return (string)apply_filters($filter, $template, $base);
    }
}
