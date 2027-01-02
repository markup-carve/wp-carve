<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

use ArrayObject;
use Closure;
use LengthException;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\CarveInputError;
use MarkupCarve\Carve\Diagnostics\Channel;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Extension\CitationMode;
use MarkupCarve\Carve\Extension\Citations;
use MarkupCarve\Carve\Extension\DocumentTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Extension\Navigation;
use MarkupCarve\Carve\Extension\SmartQuotes;
use MarkupCarve\Carve\Extension\Standard;
use MarkupCarve\Carve\Extension\Transforms;
use MarkupCarve\Carve\Include\FileResolver;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Options;
use MarkupCarve\MediaEmbed\MediaEmbedExtension;
use MarkupCarve\MediaEmbed\MediaEmbedLinter;
use Throwable;
use WpCarve\Extension\DiagramFences;
use WpCarve\Extension\TorchlightExtension;
use WpCarve\Includes\IncludeReport;
use WpCarve\Includes\RecordingResolver;

/**
 * WordPress-facing wrapper around the carve-php 0.2 engine (`Carve::render()`).
 *
 * Builds the option array per context (post vs comment) from the configured
 * content profile and features, and renders Carve to HTML or plain text.
 */
class Converter
{
    /**
     * @var int
     */
    private const INCLUDE_BYTE_BUDGET = 4194304;

    /**
     * @var int
     */
    private const LARGE_SOURCE = 50_000;

    /**
     * Block containers counted against the untrusted nesting budget.
     *
     * @var array<string, true>
     */
    private const NESTING_TYPES = [
        'block_quote' => true,
        'list' => true,
        'div' => true,
        'admonition' => true,
        'definition_list' => true,
        'block_extension' => true,
    ];

    /**
     * Off while a render replaces the source, which must fail instead.
     */
    public static bool $lengthFallback = true;

    /**
     * @var array<string, array<string, mixed>>
     */
    private array $cache = [];

    /**
     * End offsets of captioned `{.diff}` code blocks in the render in progress.
     * The engine hands `codeBlockRenderer` a captioned block without its
     * attributes, which stay on the figure.
     *
     * @var \ArrayObject<string, true>
     */
    private ArrayObject $diffBlocks;

    /**
     * Attributes carried by a captioned code block's figure.
     *
     * @var \ArrayObject<string, array<string, string>>
     */
    private ArrayObject $captionCodeAttrs;

    /**
     * @var array<string, string>|null
     */
    private ?array $lintRules = null;

    /**
     * @param array<string, mixed> $settings Resolved plugin settings.
     */
    public function __construct(private array $settings)
    {
        $this->diffBlocks = new ArrayObject();
        $this->captionCodeAttrs = new ArrayObject();
    }

    public static function fromSettings(): self
    {
        return new self(Settings::all());
    }

    /**
     * Render Carve source to HTML for a given context ('post', 'comment',
     * 'feed', or 'editor' - the visual-editor seed, which omits
     * non-round-trippable markup).
     *
     * $profileOverride forces a specific content profile (full / article /
     * comment / minimal / none) regardless of the context default - used by the
     * Carve block's per-block profile attribute.
     *
     * @param string $carve
     * @param string $context
     * @param string|null $profileOverride
     * @param bool|null $safe Kept for callers; 0.2 sanitization does not depend on it.
     * @param array<int, mixed>|null $bibliography External CSL-JSON entries for citations.
     *   An empty list resolves citations against the document alone; null leaves them as text.
     * @param string $citationMode
     * @param \WpCarve\Includes\IncludeReport|null $includes Expands include directives
     *   against the configured root and records the outcome. Pass one only once
     *   IncludePolicy has allowed it.
     * @param int|null $maxNesting Maximum block container nesting for this render.
     * @param bool $lengthFallback
     * @param string $idPrefix Keeps the ids of parts rendered on their own apart on a page: see PartIds.
     *   A comment gets it on every id, a post only on generated ones, the editor on none.
     *
     * @throws \LengthException When the nesting or length budget is exceeded.
     */
    public function toHtml(
        string $carve,
        string $context = 'post',
        ?string $profileOverride = null,
        ?bool $safe = null,
        ?array $bibliography = null,
        string $citationMode = 'numbered',
        ?IncludeReport $includes = null,
        ?int $maxNesting = null,
        bool $lengthFallback = false,
        string $idPrefix = '',
    ): string {
        if (trim($carve) === '') {
            return '';
        }

        /**
         * Filter the raw Carve source before it is converted.
         *
         * @param string $carve The Carve source.
         * @param string $context 'post', 'comment', 'editor', or 'feed'.
         */
        $carve = (string)apply_filters('wpcarve_source', $carve, $context);
        if ($context !== 'comment') {
            self::allowLongSource($carve);
        }

        // Site-wide abbreviation defs are added for rendering, but the visual
        // editor seed must not carry them: they render <abbr> spans that serialize
        // back into per-post source (freezing a global setting into the post). So
        // the editor context renders the source alone.
        $source = $context === 'editor' ? $carve : (new HostPresentation($this->settings))->withAbbreviations($carve);
        $options = $this->optionsFor($context, $profileOverride);
        $citations = null;
        $generatedIds = null;
        if ($idPrefix !== '' && $context === 'comment') {
            $options['idPrefix'] = $idPrefix;
        } elseif ($idPrefix !== '' && $context !== 'editor') {
            $generatedIds = new GeneratedIds($idPrefix);
            $options['idPrefix'] = $generatedIds->token();
        }
        if ($bibliography !== null && $context !== 'editor' && $context !== 'comment') {
            $citations = Citations::bundle(CitationMode::from($citationMode === '' ? 'numbered' : $citationMode), $bibliography);
            // The engine refuses a second claim, so a citation extension from the filter wins.
            if (array_intersect(self::claims([$citations]), self::claims($options['extensions'])) === []) {
                $options['extensions'][] = $citations;
            }
        }
        $includes = $context !== 'editor' && $context !== 'comment' && str_contains($source, '{{') ? $includes : null;
        // An extension of the site, or an included file, may bring what the source does not show.
        if ($includes === null && empty($options['siteExtensions'])) {
            // Without the span keys the engine hands a code block renderer other positions than $diffBlocks holds.
            $options['extensions'] = IdleExtensions::without($options['extensions'], $source, isset($options['codeBlockRenderer']));
        }
        $citationTransforms = $citations !== null && in_array($citations, $options['extensions'], true) ? $citations->transforms() : [];

        try {
            $html = $includes !== null
                ? $this->renderWithIncludes($source, $options, $includes, $context, $maxNesting, $citationTransforms, $generatedIds)
                : $this->renderSource($source, $options, $context, $maxNesting, $citationTransforms, $generatedIds);
        } catch (CarveInputError) {
            if (!$lengthFallback) {
                throw new LengthException('Input length exceeds the profile limit');
            }

            return (string)apply_filters('wpcarve_rendered_html', $this->simpleHtml($carve, $context), $carve, $context);
        }

        $html = $generatedIds?->apply($html) ?? $html;

        // JSON diagram configs that carve.tableChart or an add-on emits in a
        // script tag are moved into a data attribute: wp_kses strips every script
        // tag, and wptexturize then curls the quotes of the leftover text. The
        // built-in diagram fences already write the attribute (DiagramFences).
        // esc_attr() would leave an entity in a label as it is and break the JSON.
        $html = preg_replace_callback(
            '/(class="chart-figure"[^>]*>\s*(?:<figcaption\b[^>]*>[^<]*+(?:<(?!\/figcaption>)[^<]*+)*+<\/figcaption>\s*)?)?<div class="([^"]*)"([^>]*)>\s*<script type="application\/json">([^<]*+(?:<(?!\/script>)[^<]*+)*+)<\/script>\s*<\/div>/s',
            static function (array $m): string {
                $out = $m[1] . '<div class="' . $m[2] . '"' . $m[3] . ' data-carve-json="' . htmlspecialchars($m[4], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"></div>';
                // The figure of carve.tableChart holds the source table already.
                if ($m[1] === '' && preg_match('/(^| )chart( |$)/', $m[2]) === 1) {
                    $out .= self::chartDataTable($m[4]);
                }

                return $out;
            },
            $html,
        ) ?? $html;

        // A {.diff} language fence keeps its language while its leading +/-/space
        // become diff markers. The engine leaves them as text; present them here,
        // before sanitizing (the added spans are allowlisted).
        $html = self::presentLanguageDiff($html);
        $html = (new HostPresentation($this->settings))->html($html, $context);

        // Rendering is always sanitized: the engine escapes raw HTML unless the
        // profile and `rawHtml` both allow it, and the generated markup
        // additionally passes through wp_kses so only allowlisted
        // tags/attributes ever reach output.
        $html = self::sanitizeHtml($html);

        /**
         * Filter the rendered HTML before it is returned to WordPress.
         *
         * @param string $html The rendered HTML.
         * @param string $carve The original Carve source.
         * @param string $context 'post', 'comment', or 'editor'.
         */
        return (string)apply_filters('wpcarve_rendered_html', $html, $carve, $context);
    }

    /**
     * toHtml() for stored content: a source over the length limit of its
     * profile shows with reduced formatting, since a page view must not fail.
     * Not as source, which would publish comments and front matter.
     * WordPress renders `[carve]` shortcodes in it, so they stay as written.
     *
     * @param string $carve
     * @param string $context
     * @param string|null $profileOverride
     * @param bool|null $safe
     * @param array<int, mixed>|null $bibliography
     * @param string $citationMode
     * @param \WpCarve\Includes\IncludeReport|null $includes
     * @param string $idPrefix
     */
    public function toStoredHtml(
        string $carve,
        string $context = 'post',
        ?string $profileOverride = null,
        ?bool $safe = null,
        ?array $bibliography = null,
        string $citationMode = 'numbered',
        ?IncludeReport $includes = null,
        string $idPrefix = '',
    ): string {
        $regions = ShortcodeRegions::inDocument($carve);

        return $regions->restoreInHtml($this->toHtml($regions->masked, $context, $profileOverride, $safe, $bibliography, $citationMode, $includes, null, self::$lengthFallback, $idPrefix));
    }

    /**
     * The render within the budgets for untrusted sources, or null when the source exceeds one.
     *
     * @param-out string $reason
     *
     * @param string $carve
     * @param string $context
     * @param bool|null $safe
     * @param string|null $reason 'source_size', 'render_depth' or ''.
     * @param string $idPrefix
     */
    public function toUntrustedHtml(string $carve, string $context, ?bool $safe = null, ?string &$reason = null, string $idPrefix = ''): ?string
    {
        $reason = '';
        if (strlen($carve) > self::untrustedMaxBytes()) {
            $reason = 'source_size';

            return null;
        }
        try {
            return $this->toHtml($carve, $context, null, $safe, maxNesting: max(1, (int)Settings::get('untrusted_max_nesting')), idPrefix: $idPrefix);
        } catch (LengthException $exception) {
            $reason = str_starts_with($exception->getMessage(), 'Input length') ? 'source_size' : 'render_depth';

            return null;
        }
    }

    public static function untrustedMaxBytes(): int
    {
        return max(1, (int)Settings::get('untrusted_max_bytes'));
    }

    /**
     * The render without a length limit, reduced to paragraphs, lists and
     * inline marks. The `plain` writer does not fit here: it writes unused
     * definitions and leaves raw nodes out.
     */
    private function simpleHtml(string $carve, string $context): string
    {
        $options = ['rawHtml' => false] + $this->optionsFor('text:' . $context, 'full');
        // The profiles with a limit hide editorial comments, `full` shows them.
        $withoutComments = new DocumentTransform('wpcarve.withoutComments', static fn (Document $view): Document => (new ChildListRewriter(
            static fn (array $nodes): array => array_values(array_filter($nodes, static fn (AstNode $node): bool => !$node instanceof CriticComment)),
        ))->document($view));
        $html = $this->renderSource($carve, $options, 'text:' . $context, null, [$withoutComments]);
        $html = (string)preg_replace_callback(
            '/(<li\b[^>]*>\s*(?:<p>)?)<input type="checkbox"[^>]*>/',
            static fn (array $m): string => $m[1] . '[' . (preg_match('/ data-task-state="([^"]*)"/', $m[1], $state) === 1 ? $state[1] : ' ') . ']',
            $html,
        );
        // The engine escapes `<` and `>` inside attribute values.
        $html = (string)preg_replace([
            '/\s*<a href="#[^"]*" role="doc-backlink" aria-label="[^"]*">↩(?:<sup>\d+<\/sup>)?<\/a>/',
            '/<img\b[^>]*?\salt="([^"]*)"[^>]*>/',
            '/<\/t[dh]>/',
            '/<(\/?)(?:h[1-6]|dt|summary|figcaption)\b[^>]*>/',
            '/<(\/?)(?:tr|dd|aside|section|figure|details)\b[^>]*>/',
        ], ['', '$1', ' ', '<$1p>', '<$1div>'], $html);
        $html = strip_tags($html, ['div', 'p', 'br', 'ol', 'ul', 'li', 'pre', 'code', 'strong', 'em', 'u', 's', 'mark', 'del', 'ins', 'sup', 'sub']);
        // A class or style can hide text, so only the list numbering stays.
        $html = (string)preg_replace_callback(
            '/<([a-z]+)\s[^>]*>/',
            static function (array $m): string {
                preg_match_all('/\s(?:reversed|start|type|value)="[-\w]*"/', in_array($m[1], ['ol', 'li'], true) ? $m[0] : '', $kept);

                return '<' . $m[1] . implode('', $kept[0]) . '>';
            },
            $html,
        );

        // WordPress runs shortcodes on the result, so `[` is encoded.
        return self::sanitizeHtml(str_replace('[', '&#91;', $html));
    }

    /**
     * At PHP's default of 128 MB a very long post ends the page view in a fatal error.
     */
    public static function allowLongSource(string $carve): void
    {
        if (strlen($carve) > self::LARGE_SOURCE) {
            wp_raise_memory_limit('wpcarve');
        }
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param string $context
     * @param int|null $maxNesting
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $extraTransforms
     * @param \WpCarve\GeneratedIds|null $generatedIds
     *
     * @throws \LengthException
     */
    private function renderSource(
        string $source,
        array $options,
        string $context,
        ?int $maxNesting,
        array $extraTransforms = [],
        ?GeneratedIds $generatedIds = null,
    ): string {
        $transforms = [...$this->documentTransforms($context), ...$extraTransforms];
        $engineOptions = new EngineOptions($options);
        if ($maxNesting === null && $transforms === [] && $generatedIds === null) {
            return Carve::render($source, $engineOptions->render());
        }

        $tree = Carve::parse($source, $engineOptions->parse());
        $generatedIds?->keepIdsOf($tree);
        if ($maxNesting !== null && self::nestingDepth($tree, new NodeWalker($tree)) > $maxNesting) {
            throw new LengthException('Nesting budget exceeded');
        }
        if (empty($options['siteExtensions']) && IdleExtensions::slowsTree($options['extensions'] ?? [])) {
            $tree = $source;
        }
        if ($transforms === []) {
            return Carve::render($tree, $engineOptions->render());
        }

        return Carve::renderWithDocumentTransforms($tree, $transforms, $engineOptions->render())->html;
    }

    /**
     * @param string $source
     * @param array<string, mixed> $options
     * @param \WpCarve\Includes\IncludeReport $report
     * @param string $context
     * @param int|null $maxNesting
     * @param array<\MarkupCarve\Carve\Extension\DocumentTransform> $extraTransforms
     * @param \WpCarve\GeneratedIds|null $generatedIds
     */
    private function renderWithIncludes(
        string $source,
        array $options,
        IncludeReport $report,
        string $context,
        ?int $maxNesting,
        array $extraTransforms = [],
        ?GeneratedIds $generatedIds = null,
    ): string {
        if (!str_contains($source, '{{')) {
            return $this->renderSource($source, $options, $context, $maxNesting, $extraTransforms, $generatedIds);
        }

        wp_raise_memory_limit('wpcarve');
        try {
            $resolver = new RecordingResolver(FileResolver::forRoot($report->root()));
        } catch (Throwable) {
            $report->refuseRoot();

            return $this->renderSource($source, $options, $context, $maxNesting, $extraTransforms, $generatedIds);
        }

        $includes = new Includes($resolver, bytes: self::INCLUDE_BYTE_BUDGET);
        $engineOptions = new EngineOptions($options);
        $tree = Carve::parse($source, $engineOptions->parse($includes));
        $generatedIds?->keepIdsOf($tree);
        if ($maxNesting !== null && self::nestingDepth($tree, new NodeWalker($tree)) > $maxNesting) {
            throw new LengthException('Nesting budget exceeded');
        }
        $transforms = [...$this->documentTransforms($context), ...$extraTransforms];
        $result = $transforms === []
            ? Carve::renderWithDiagnostics($tree, $engineOptions->render($includes))
            : Carve::renderWithDocumentTransforms($tree, $transforms, $engineOptions->render($includes));
        // The render-loss entries carry no resolver detail (no reason a path
        // was refused), unlike the parse entries, so only they are recorded.
        $report->record(
            Carve::includeDependencies($tree),
            $resolver->lookups(),
            array_values(array_filter(
                $result->diagnostics,
                static fn (Diagnostic $d): bool => $d->channel === Channel::RenderLoss && str_starts_with($d->code->value, 'include-'),
            )),
        );

        return $result->html;
    }

    /**
     * Deepest nesting of block containers in a tree.
     */
    private static function nestingDepth(AstNode $node, NodeWalker $walker): int
    {
        $max = 0;
        foreach ($walker->children($node) as $child) {
            $max = max($max, self::nestingDepth($child, $walker));
        }

        return $max + (isset(self::NESTING_TYPES[$node->type()->value]) ? 1 : 0);
    }

    /**
     * Host document transforms for a context, such as wiki link resolution,
     * which 0.1 shipped as an extension.
     *
     * @return array<\MarkupCarve\Carve\Extension\DocumentTransform>
     */
    private function documentTransforms(string $context): array
    {
        $forText = str_starts_with($context, 'text:');
        $base = $forText ? substr($context, 5) : $context;
        $transforms = [];
        if (!empty($this->settings['torchlight_enabled']) && !$forText && $base !== 'editor') {
            $diffBlocks = $this->diffBlocks;
            $captionCodeAttrs = $this->captionCodeAttrs;
            $transforms[] = new DocumentTransform('wpcarve.diffFigures', static function (Document $view) use ($diffBlocks, $captionCodeAttrs): Document {
                $diffBlocks->exchangeArray([]);
                $captionCodeAttrs->exchangeArray([]);
                foreach ((new NodeWalker($view))->walk() as $block) {
                    if (!$block instanceof CodeBlock || $block->caption === null || $block->attrs === null) {
                        continue;
                    }
                    $key = ($block->pos->file ?? '') . ':' . $block->pos->endOffset;
                    $attrs = ['class' => implode(' ', $block->attrs->classes ?? [])];
                    foreach ($block->attrs->keyValues ?? [] as [$name, $value]) {
                        $attrs[$name] = $value;
                    }
                    $captionCodeAttrs[$key] = $attrs;
                    if (in_array('diff', $block->attrs->classes ?? [], true)) {
                        $diffBlocks[$key] = true;
                    }
                }

                return $view;
            });
        }
        // The editor seed keeps the author's tabs so the source round-trips.
        if (!empty($this->settings['normalize_tabs']) && $base !== 'editor') {
            array_push($transforms, ...Transforms::tabNormalize(max(0, min(16, (int)($this->settings['tab_width'] ?? 2))))->transforms());
        }
        if ($base !== 'comment' && !empty($this->settings['wikilinks_enabled'])) {
            $transforms[] = new DocumentTransform('wpcarve.wikilinks', Closure::fromCallable([new WikiLinkTransform($forText), 'run']));
        }

        return $transforms;
    }

    /**
     * The names and the syntax that extension registrations claim.
     *
     * @param array<mixed> $extensions
     *
     * @return array<string>
     */
    private static function claims(array $extensions): array
    {
        $claims = [];
        foreach ($extensions as $extension) {
            $extension = $extension === Name::Citations ? Citations::bundle() : $extension;
            $definitions = $extension instanceof ExtensionProvider ? $extension->definitions() : [$extension];
            foreach ($definitions as $definition) {
                if (!$definition instanceof ExtensionDefinition) {
                    continue;
                }
                $claims[] = $definition->name;
                if ($definition->matcher !== null) {
                    $claims[] = $definition->matcher->form->value . ':' . $definition->matcher->name;
                }
            }
        }

        return $claims;
    }

    /**
     * Present a `{.diff}` language fence: `<pre class="diff"><code class="language-x">`
     * with the leading `+`/`-`/space left as text. Each line is wrapped as
     * `<span class="line diff add|remove">` with a `<span class="diff-marker">`,
     * matching the carve-grammars class contract. A captioned fence carries the
     * class on its `<figure>` instead (`<figure class="diff"><pre><code ...>`).
     * A block whose code was already highlighted into spans (Torchlight) is
     * left untouched.
     */
    private static function presentLanguageDiff(string $html): string
    {
        return (string)preg_replace_callback(
            '/(<figure\b[^>]*>\s*)?<pre(?: class="([^"]*)")?><code class="(language-[^"]*)">(.*?)<\/code><\/pre>/s',
            static function (array $m): string {
                $figure = $m[1];
                $preClasses = $m[2];
                $figureClasses = preg_match('/\sclass="([^"]*)"/', $figure, $fm) === 1 ? $fm[1] : '';
                // Present only a fence carrying the exact `diff` class token (not
                // `diff-example` etc.) whose code is not already highlighted into
                // spans (Torchlight, which is left as-is - see the method docblock).
                $isDiff = in_array('diff', explode(' ', $preClasses), true)
                    || in_array('diff', explode(' ', $figureClasses), true);
                if (!$isDiff || str_contains($m[4], '<span')) {
                    return $m[0];
                }
                // Drop only the renderer's single structural terminal newline, so
                // intentional trailing blank lines survive like an ordinary fence.
                $code = substr($m[4], -1) === "\n" ? substr($m[4], 0, -1) : $m[4];
                $out = '';
                foreach (explode("\n", $code) as $line) {
                    $marker = $line !== '' && in_array($line[0], ['+', '-', ' '], true) ? $line[0] : '';
                    $body = $marker !== '' ? substr($line, 1) : $line;
                    $lineClass = $marker === '+' ? 'line diff add' : ($marker === '-' ? 'line diff remove' : 'line');
                    $markerSpan = $marker !== '' ? '<span class="diff-marker">' . esc_html($marker) . '</span>' : '';
                    $out .= '<span class="' . $lineClass . '">' . $markerSpan . $body . '</span>' . "\n";
                }

                return $figure . '<pre class="' . trim($preClasses . ' has-diff') . '"><code class="' . $m[3] . '">' . rtrim($out, "\n") . '</code></pre>';
            },
            $html,
        ) ?? $html;
    }

    /**
     * A copy that lints with these rule states instead of the `lint_rules`
     * setting; null restores the setting.
     *
     * @param array<string, string>|null $rules `rule-id => on|off`, already validated.
     */
    public function withLintRules(?array $rules): static
    {
        $copy = clone $this;
        $copy->lintRules = $rules;

        return $copy;
    }

    /**
     * Run the carve-php 0.2 linter over the authored source, with the
     * extensions this context renders with so their references resolve.
     * Rule states come from withLintRules(), else this converter's `lint_rules`
     * setting, else the stored one.
     *
     * @return array<int, \WpCarve\LintFinding>
     */
    public function lint(string $carve, string $context = 'post'): array
    {
        if (trim($carve) === '') {
            return [];
        }
        if ($context !== 'comment') {
            self::allowLongSource($carve);
        }

        $options = $this->optionsFor($context);
        // The slash of a closing [carve] tag opens no emphasis; the columns stay.
        $diagnostics = Carve::lint(str_replace('[/carve]', '[xcarve]', $carve), new Options(
            extensions: $options['extensions'] ?? [],
            rules: LintRules::toEngine($this->lintRules ?? LintRules::configured(
                isset($this->settings['lint_rules']) ? (string)$this->settings['lint_rules'] : null,
            )),
        ));
        // Carve::lint() has no extension hook, so media-embed lints its own
        // directives against the instance the render registered.
        foreach ($options['extensions'] ?? [] as $extension) {
            if ($extension instanceof MediaEmbedExtension) {
                $diagnostics = array_merge($diagnostics, (new MediaEmbedLinter($extension))->lint($carve));
            }
        }
        $findings = array_map(
            static fn (Diagnostic $d): LintFinding => LintFinding::fromDiagnostic($d, $carve),
            array_filter($diagnostics, static function (Diagnostic $d) use ($carve): bool {
                if ($d->code->value !== 'html-comment-renders-as-text' || $d->range === null) {
                    return true;
                }
                $offset = $d->range->startOffset;
                $lineStart = strrpos(substr($carve, 0, $offset), "\n");
                $lineStart = $lineStart === false ? 0 : $lineStart + 1;
                $lineEnd = strpos($carve, "\n", $offset);
                $line = substr($carve, $lineStart, ($lineEnd === false ? strlen($carve) : $lineEnd) - $lineStart);

                return $line !== Pagination::MARKER;
            }),
        );
        foreach (Pagination::nextpageOffsets($carve) as $offset) {
            $before = substr($carve, 0, $offset);
            $findings[] = new LintFinding(
                substr_count($before, "\n") + 1,
                1,
                'nextpage-portability',
                '<!--nextpage--> renders as text outside WordPress. Use {.page-break} above *** for a portable break; enable page splitting in settings for web pagination.',
                'hint',
            );
        }
        usort($findings, static fn (LintFinding $a, LintFinding $b): int => [$a->line, $a->column] <=> [$b->line, $b->column]);

        return $findings;
    }

    /**
     * Render Carve source as plain text for a given context.
     *
     * Goes through the engine's `plain` writer; the HTML-derived text below is
     * the fallback for an engine without it.
     */
    public function toText(string $carve, string $context = 'post', ?string $profileOverride = null): string
    {
        if (trim($carve) === '') {
            return '';
        }

        /**
         * Filter the raw Carve source before it is converted.
         *
         * @param string $carve The Carve source.
         * @param string $context 'post', 'comment', or 'editor'.
         */
        $carve = (string)apply_filters('wpcarve_source', $carve, $context);
        if ($context !== 'comment') {
            self::allowLongSource($carve);
        }

        $source = $context === 'editor' ? $carve : (new HostPresentation($this->settings))->withAbbreviations($carve);
        $options = $this->optionsFor($context === 'editor' ? 'editor' : 'text:' . $context, $profileOverride);
        if (self::hasWriter('plain')) {
            $tree = Carve::parse($source, (new EngineOptions($options))->parse());
            foreach ($this->documentTransforms($context === 'editor' ? 'editor' : 'text:' . $context) as $transform) {
                $tree = $transform->transform->transform($tree);
            }
            $tree = (new PlainTextPreparation())->withoutNotes($tree);

            return trim(Carve::writeTo('plain', $tree, new Options(smartTypography: (bool)$options['smartTypography'])));
        }

        $html = $this->renderSource($source, $options, $context === 'editor' ? 'editor' : 'text:' . $context, null);
        $html = (string)preg_replace('/<section role="doc-endnotes".*?<\/section>/s', '', $html);
        $html = (string)preg_replace('/<a [^>]*role="doc-noteref"[^>]*>.*?<\/a>/s', '', $html);
        $html = (string)preg_replace('/<\/(p|h[1-6]|li|blockquote|pre|tr|dt|dd|div|aside|section|figure)>/', "$0\n", $html);
        $html = (string)preg_replace('/<\/t[dh]>/', '$0 ', $html);
        $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string)preg_replace("/\n{2,}/", "\n", $text));
    }

    /**
     * Whether the engine's writer registry has a target yet.
     */
    public static function hasWriter(string $target): bool
    {
        try {
            return Carve::writers()->has($target);
        } catch (Throwable) {
            return false;
        }
    }

    public static function chartDataTable(string $json): string
    {
        return ChartData::table($json);
    }

    public static function sanitizeHtml(string $html): string
    {
        return HtmlSanitizer::sanitize($html);
    }

    /**
     * @return array<string, array<string, bool>>
     */
    public static function allowedHtml(): array
    {
        return HtmlSanitizer::allowed();
    }

    /**
     * The engine options for a context. `text:<context>` builds the options of
     * the plain-text derivation: no render-only widgets.
     *
     * @return array<string, mixed>
     */
    private function optionsFor(string $context, ?string $profileOverride = null): array
    {
        $forText = str_starts_with($context, 'text:');
        $base = $forText ? substr($context, 5) : $context;
        $isComment = $base === 'comment';
        // The visual editor seeds itself from rendered HTML and serializes it
        // back to Carve source, so generated, non-round-trippable markup stays
        // out of the 'editor' context (and the abbreviation defs, see toHtml()).
        $isEditor = $base === 'editor';
        // A feed renders like a post and then degrades: nothing in a feed reader
        // runs the plugin's JavaScript, so static mode writes the extension
        // fallbacks (a diagram becomes its readable source block).
        $isFeed = $base === 'feed';
        $cacheKey = $context . ':' . ($profileOverride ?? '');
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $profileName = $profileOverride !== null && $profileOverride !== ''
            ? $profileOverride
            : (string)($this->settings[$isComment ? 'comment_profile' : 'post_profile'] ?? ($isComment ? 'comment' : 'article'));

        $options = [
            // 0.2 has no profile-free mode; 'none' was full without denials.
            'profile' => in_array($profileName, ['full', 'article', 'comment', 'minimal'], true) ? $profileName : ($profileName === 'none' ? 'full' : 'article'),
            // Authored surfaces may emit raw HTML where the profile allows raw
            // nodes (Full only); wp_kses stays the authoritative gate. Comments
            // never do (upgrade row U-076: rawHtml defaults to false).
            'rawHtml' => !$isComment,
            // Headings keep their ids on the heading element, as in 0.1, so TOC
            // and permalink anchors resolve.
            'sections' => false,
            // The 0.1 engine rendered glyphs everywhere whatever `smart_quotes`
            // said, so the default stays on; `smart_quotes` adds locale quotes.
            'smartTypography' => (bool)($this->settings['smart_typography'] ?? true),
        ];
        $softBreak = (string)($this->settings[$isComment ? 'comment_soft_break' : 'post_soft_break'] ?? 'newline');
        if (in_array($softBreak, ['space', 'br'], true)) {
            $options['softBreak'] = $softBreak;
        }
        if ($isFeed) {
            $options['mode'] = 'static';
        }
        $headingShift = max(0, min(5, (int)($this->settings['heading_shift'] ?? 0)));
        if ($headingShift > 0 && !$forText && !$isEditor && !$isComment) {
            $options['headingShift'] = $headingShift;
        }
        if (!$isComment && !empty($this->settings['mentions_enabled'])) {
            $options['social'] = [
                'mentionUrl' => HostPresentation::archiveTemplate('wpcarve_mention_url', 'author'),
                'tagUrl' => HostPresentation::archiveTemplate('wpcarve_tag_url', 'tag'),
            ];
        }

        $extensions = [];
        $renderers = [];
        if (!$isComment && !empty($this->settings['wikilinks_enabled'])) {
            $extensions = array_merge($extensions, Standard::definitions('carve.wiki') ?? []);
        }
        if ($options['smartTypography'] && !$isComment && !empty($this->settings['smart_quotes']) && is_string($this->settings['smart_quotes_locale'] ?? null) && $this->settings['smart_quotes_locale'] !== '') {
            $extensions[] = SmartQuotes::bundle($this->settings['smart_quotes_locale']);
        }
        if (!$isComment) {
            foreach (Extensions::enabled($this->settings) as $name) {
                if (($isEditor || $forText) && !in_array($name, Extensions::INLINE, true)) {
                    continue;
                }
                [$items, $modes] = Extensions::registration($name);
                $extensions = array_merge($extensions, $items);
                $renderers += $modes;
            }
        }
        // Render-only: an iframe does not serialize back to the directive, and
        // an excerpt would show the embed URL. A feed gets the link (static mode).
        if (!$isComment && !$isEditor && !$forText && !empty($this->settings['media_embed_enabled']) && class_exists(MediaEmbedExtension::class)) {
            $extensions[] = new MediaEmbedExtension();
        }
        if (!empty($this->settings['torchlight_enabled']) && !$isEditor && !$forText && class_exists(TorchlightExtension::class)) {
            $options['codeBlockRenderer'] = self::torchlightRenderer($this->diffBlocks, $this->captionCodeAttrs, new TorchlightExtension(
                (string)($this->settings['torchlight_theme'] ?? 'github-light'),
                (bool)($this->settings['torchlight_line_numbers'] ?? false),
                (string)($this->settings['torchlight_theme_dark'] ?? ''),
            ));
        }
        if (!$isComment && !$isEditor && !$forText) {
            if (!empty($this->settings['heading_numbers'])) {
                $extensions[] = Navigation::headingNumbers();
            }
            $enabled = [];
            foreach (Diagrams::all() as $name => $diagram) {
                if (!empty($this->settings[Diagrams::settingKey($name)])) {
                    $enabled[$name] = $diagram;
                }
            }
            if ($enabled !== []) {
                $extensions[] = new DiagramFences($enabled);
            }
        }

        /**
         * Filter the carve-php 0.2 extensions for a context: a list of
         * ExtensionDefinition or ExtensionProvider instances (the `extensions`
         * option). Replaces the 0.1 `wpcarve_converter` action. See docs/hooks.md.
         *
         * @param array<mixed> $extensions
         * @param string $context 'post', 'comment', 'feed', 'editor' or 'text:<context>'.
         */
        $options['extensions'] = array_values((array)apply_filters('wpcarve_extensions', $extensions, $context));
        $options['siteExtensions'] = $options['extensions'] !== array_values($extensions);
        if ($renderers !== []) {
            $options['renderers'] = $renderers;
        }

        return $this->cache[$cacheKey] = $options;
    }

    /**
     * The engine's `codeBlockRenderer`: Torchlight HTML for a code block, or
     * null to keep the engine's block.
     *
     * @param \ArrayObject<string, true> $diffBlocks
     * @param \ArrayObject<string, array<string, string>> $captionCodeAttrs
     * @param \WpCarve\Extension\TorchlightExtension $torchlight
     */
    private static function torchlightRenderer(ArrayObject $diffBlocks, ArrayObject $captionCodeAttrs, TorchlightExtension $torchlight): Closure
    {
        return static function (CodeBlock $node, string $html) use ($diffBlocks, $captionCodeAttrs, $torchlight): ?string {
            $key = ($node->pos->file ?? '') . ':' . $node->pos->endOffset;
            $attrs = $captionCodeAttrs[$key] ?? [];
            if ($node->attrs !== null) {
                if ($node->attrs->classes !== null) {
                    $attrs['class'] = implode(' ', $node->attrs->classes);
                }
                foreach ($node->attrs->keyValues ?? [] as [$name, $value]) {
                    $attrs[$name] = $value;
                }
            }
            if (!isset($attrs['title']) && preg_match('/^<pre\b[^>]*\stitle="([^"]*)"/', $html, $m) === 1) {
                $attrs['title'] = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }

            return $torchlight->highlight(
                $node->value,
                $node->syntax ?? '',
                $attrs,
                isset($diffBlocks[$key]),
                $html,
            );
        };
    }
}
