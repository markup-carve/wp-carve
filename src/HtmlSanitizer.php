<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

final class HtmlSanitizer
{
    /**
     * Run rendered HTML through wp_kses with the Carve allowlist. This is the
     * authoritative sanitization gate: it strips <script>/<style>, drops event
     * handlers, and sanitizes inline styles and URL schemes. No-op only outside
     * WordPress (the unit suite has no wp_kses); the WP-integration checks
     * exercise the real filter.
     */
    public static function sanitize(string $html): string
    {
        if ($html === '' || !function_exists('wp_kses')) {
            return $html;
        }

        [$html, $svgUris] = self::maskImgFenceSvgUris($html);
        // wp_kses() turns `&amp;#8211;` into `&#8211;`, so an entity shown as text would become its character.
        $html = (string)preg_replace('/&#0*38;#/', '&amp;#', wp_kses(str_replace('&amp;#', '&#038;#', $html), self::allowed()));

        return $svgUris === [] ? $html : strtr($html, $svgUris);
    }

    /**
     * The sanitized `data:image/svg+xml` URI an `img` fence emits, as the engine
     * spells it: `rawurlencode` output with `!*'()` restored, so the value can
     * only hold unreserved characters and percent escapes.
     *
     * @var string
     */
    private const SVG_DATA_URI_PATTERN = '/src="(data:image\/svg\+xml,[A-Za-z0-9%\-_.~!*\'()]*)"/';

    /**
     * An `img` tag, bounded by the fact that the engine escapes `<` and `>`
     * inside every attribute value it writes.
     *
     * @var string
     */
    private const IMG_TAG_PATTERN = '/<img\s[^<>]*>/i';

    /**
     * Hide the `img` fence's data URI from wp_kses behind an opaque token, so it
     * survives sanitization, then restore it afterwards.
     *
     * `data:` is not in wp_allowed_protocols(), so kses rewrites the URI to the
     * relative `image/svg+xml,%3Csvg...` and every img fence renders a 404. The
     * alternative - adding `data:` to the protocol allowlist - would admit every
     * data URI on every surface, comments included, which is a far larger change
     * than the defect.
     *
     * What makes the restored URI safe is the `<img>` boundary, not the token: a
     * browser renders an SVG referenced by `<img src>` in a restricted mode with
     * no script execution, no external fetches and no access to the embedding
     * document, whatever the SVG contains. The engine's SvgSanitizer is a second,
     * independent layer on top (see the class note in carve-php: it is a
     * tokenizer with a presentational allowlist, and it is explicitly NOT
     * browser-grade, which is why the engine's inline-SVG mode stays off here).
     *
     * So the match is anchored to `<img>` tags and to the engine's own URI
     * spelling. An `<iframe src="data:image/svg+xml,...">` - which WOULD run
     * script, and which author raw HTML could spell on a profile that allows raw
     * nodes - is deliberately not matched and keeps being stripped.
     *
     * @param string $html
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private static function maskImgFenceSvgUris(string $html): array
    {
        if (!str_contains($html, 'data:image/svg+xml,')) {
            return [$html, []];
        }

        $uris = [];
        $masked = preg_replace_callback(
            self::IMG_TAG_PATTERN,
            static function (array $tag) use (&$uris): string {
                return (string)preg_replace_callback(
                    self::SVG_DATA_URI_PATTERN,
                    static function (array $match) use (&$uris): string {
                        // Minted per call from 128 random bits, so nothing in the
                        // author's own text can spell a token and have a URI
                        // substituted into it.
                        $token = 'wpcarve-svg-' . bin2hex(random_bytes(16));
                        $uris[$token] = $match[1];

                        return 'src="' . $token . '"';
                    },
                    $tag[0],
                );
            },
            $html,
        );

        return $masked === null ? [$html, []] : [$masked, $uris];
    }

    /**
     * Allowed tags/attributes for sanitizing rendered Carve output: the core
     * `post` allowlist (which already permits class, id, role, and any aria- or
     * data- attribute globally) plus the elements Carve generates beyond it - task-list
     * checkboxes and media-embed iframes. URL attributes stay restricted to
     * core's allowed protocols, so javascript: URIs never survive.
     *
     * @return array<string, array<string, bool>>
     */
    public static function allowed(): array
    {
        $allowed = function_exists('wp_kses_allowed_html')
            ? wp_kses_allowed_html('post')
            : [];

        $allowed['input'] = [
            'type' => true,
            'checked' => true,
            'disabled' => true,
            'aria-label' => true,
            'class' => true,
            'id' => true,
            // Radio groups for the CSS-only tabs / code-group widgets share a
            // `name` so exactly one panel shows at a time. Core's `post`
            // allowlist has no global `name`, so without this wp_kses strips it,
            // ungrouping the radios and breaking panel switching.
            'name' => true,
        ];
        // Makes a scrolling code block reachable by keyboard.
        foreach (['pre', 'figure'] as $tag) {
            $allowed[$tag] = (array)($allowed[$tag] ?? []) + ['tabindex' => true];
        }
        $allowed['label'] = [
            'for' => true,
            'class' => true,
        ];
        $allowed['iframe'] = [
            'src' => true,
            'width' => true,
            'height' => true,
            'title' => true,
            'class' => true,
            'allow' => true,
            'allowfullscreen' => true,
            'frameborder' => true,
            'loading' => true,
            'referrerpolicy' => true,
        ];

        /**
         * Filter the allowed HTML tags/attributes for sanitizing rendered Carve.
         *
         * @param array<string, array<string, bool>> $allowed wp_kses-style allowlist.
         */
        if (function_exists('apply_filters')) {
            /** @var array<string, array<string, bool>> */
            return apply_filters('wpcarve_allowed_html', $allowed);
        }

        return $allowed;
    }
}
