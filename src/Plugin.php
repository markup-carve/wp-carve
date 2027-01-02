<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

use WP_Block;
use WP_CLI;
use WP_Post;
use WP_Query;
use WpCarve\Admin\BulkMigrate;
use WpCarve\Admin\Deactivate;
use WpCarve\Admin\ImportExport;
use WpCarve\Admin\MediaPicker;
use WpCarve\Admin\PostEditor;
use WpCarve\Admin\PostMode;
use WpCarve\Admin\RevisionDiff;
use WpCarve\Admin\SettingsPage;
use WpCarve\Blocks\CarveBlock;
use WpCarve\Blocks\FallbackContent;
use WpCarve\Blocks\SlidesBlock;
use WpCarve\CLI\BackfillCommand;
use WpCarve\CLI\DetachCommand;
use WpCarve\CLI\LintCommand;
use WpCarve\CLI\MigrateCommand;
use WpCarve\CLI\SourceCommand;
use WpCarve\CLI\UpgradeCommand;
use WpCarve\Includes\IncludePolicy;
use WpCarve\Ingest\PasteController;
use WpCarve\Meta\FrontmatterMeta;
use WpCarve\Meta\RenderCache;
use WpCarve\Rest\RenderController;
use WpCarve\Upgrade\ContentUpgrader;

/**
 * Plugin bootstrap: registers all WordPress hooks and wires the feature units.
 */
class Plugin
{
    /**
     * @var list<string>
     */
    private const CARVE_BLOCKS = [
        'carve/markup',
        'carve/slides',
        'carve/admonition',
        'carve/code-group',
        'carve/table-spans',
    ];

    private Converter $converter;

    /**
     * The diagram types whose scripts this request loads.
     *
     * @var array<string, true>
     */
    private array $loadedDiagrams = [];

    private bool $mathLoaded = false;

    public function boot(): void
    {
        // Translations are loaded automatically: WordPress.org serves them for
        // the plugin slug, and core's just-in-time loader handles the rest.
        $this->converter = Converter::fromSettings();
        $settings = Settings::all();
        if (get_option(ContentUpgrader::SINCE_OPTION) === false) {
            add_option(ContentUpgrader::SINCE_OPTION, min(gmdate('Y-m-d H:i:s'), ContentUpgrader::FIRST_02_RELEASE));
        }

        // --- Rendering surfaces ---
        if (!empty($settings['enable_shortcode'])) {
            add_shortcode('carve', [$this, 'renderShortcode']);
            // Before the embeds (8), blocks (9) and wpautop (10) of core.
            add_filter('the_content', [self::class, 'protectShortcodeSource'], 7);
            add_filter('no_texturize_shortcodes', [$this, 'excludeShortcodeFromTexturize']);
        }

        if (!empty($settings['enable_comments'])) {
            add_filter('comment_text', [$this, 'renderComment'], 9, 2);
            add_filter('preprocess_comment', [$this, 'storeRawComment']);
            add_action('manage_comments_custom_column', [$this, 'showCommentBudget'], 10, 2);
            add_filter('manage_edit-comments_columns', [$this, 'addCommentBudgetColumn']);
        }
        (new CommentSource())->register(!empty($settings['enable_comments']));

        // Whole-post "render as Carve" mode (per-post meta toggle).
        (new PostMode())->register();
        add_filter('content_pagination', [Pagination::class, 'splitPages'], 10, 2);
        add_filter('pre_handle_404', [$this, 'allowCarvePageBreakPage'], 10, 2);
        add_filter('the_content', [$this, 'maybeRenderPost'], 9);
        $this->registerAssets();
        add_filter('render_block_core/post-content', [$this, 'maybeAddPostContentPageLinks'], 10, 3);
        (new PartIds())->register();
        (new SourceFooter())->register();
        if (!empty($settings['enable_excerpts'])) {
            add_filter('get_the_excerpt', [$this, 'maybeRenderExcerpt'], 9, 2);
        }

        // Gutenberg block (raw Carve attribute -> server render). Innovation A
        // (live preview) is wired in the block's editor script.
        (new CarveBlock($this->converter))->register();
        (new SlidesBlock($this->converter))->register();
        (new FallbackContent())->register();

        // --- Innovations ---
        // Runs on every save, before the render cache reads the bit.
        (new IncludePolicy())->register();
        // E: render-on-save caching + REST.
        (new RenderCache($this->converter))->register();
        (new RenderController($this->converter))->register();
        // B: multi-format paste ingest (Markdown/Djot/BBCode/HTML -> Carve).
        if (!empty($settings['paste_ingest'])) {
            (new PasteController())->register();
        }
        // C: frontmatter -> post meta / SEO.
        if (!empty($settings['frontmatter_meta'])) {
            (new FrontmatterMeta())->register();
        }

        // --- Admin + assets + CLI ---
        if (is_admin()) {
            (new RevisionDiff())->register();
            (new SettingsPage())->register();
            // Whole-post Carve mode gets a plain code editor + live preview
            // instead of the rich-text/block editor.
            (new PostEditor($this->converter))->register();
            (new ImportExport())->register();
            (new BulkMigrate())->register();
            (new Deactivate())->register();
        }
        add_action('enqueue_block_editor_assets', [$this, 'enqueueEditorAssets']);
        add_action('enqueue_block_assets', [$this, 'enqueueEditorCanvasStyles']);
        add_filter('script_loader_tag', [$this, 'deferFrontendScripts'], 10, 2);
        add_action('wp_head', [$this, 'autoOgImage'], 5);
        add_filter('wpcarve_rendered_html', [$this, 'oembedBridge'], 10, 3);

        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::add_command('carve', new MigrateCommand());
            WP_CLI::add_command('carve lint', new LintCommand());
            WP_CLI::add_command('carve backfill', new BackfillCommand());
            WP_CLI::add_command('carve detach', new DetachCommand());
            WP_CLI::add_command('carve source', new SourceCommand());
            WP_CLI::add_command('carve upgrade', new UpgradeCommand());
        }
    }

    public function registerAssets(): void
    {
        add_action('wp_enqueue_scripts', [$this, 'enqueueFrontendAssets']);
        add_filter('the_content', [self::class, 'keepOnlyTablesOfCharts'], 99);
        add_filter('the_content', [$this, 'loadAssets'], 100);
        // Widget areas, block templates and comments show Carve that never passes the_content.
        foreach (['do_shortcode_tag', 'comment_text', ...array_map(static fn (string $name): string => 'render_block_' . $name, self::CARVE_BLOCKS)] as $hook) {
            add_filter($hook, [$this, 'loadPartAssets'], 100);
        }
    }

    public function renderShortcode(mixed $atts, ?string $content = null): string
    {
        if ($content === null) {
            return '';
        }
        $raw = self::restoreShortcodeSource($content);
        $safe = self::safeForAuthor((int)get_post_field('post_author', get_the_ID()));

        return $this->renderUntrusted($raw, 'post', $safe, idPrefix: PartIds::forPart((int)get_the_ID(), $raw));
    }

    /**
     * wptexturize runs on the_content at priority 10, before shortcodes
     * execute at 11 - without this exclusion it curls the straight quotes of
     * a fence title (`::: tab "Overview"`), the line stops being a fence, and
     * the whole block degrades to a literal paragraph.
     *
     * @param array<string> $shortcodes
     *
     * @return array<string>
     */
    public function excludeShortcodeFromTexturize(array $shortcodes): array
    {
        $shortcodes[] = 'carve';

        return $shortcodes;
    }

    /**
     * Writes tags and line breaks between `[carve]` and `[/carve]` as entities,
     * which restoreShortcodeSource() decodes. wpautop would add its own `<p>` and
     * `<br />`, which nobody can tell from those of a code sample afterwards.
     *
     * In a post of blocks only the Shortcode block holds typed source. The tags
     * of other blocks come from the editor.
     */
    public static function protectShortcodeSource(string $content): string
    {
        if (!str_contains($content, '[carve')) {
            return $content;
        }
        if (!has_blocks($content)) {
            return self::encodeShortcodeSource($content);
        }

        return (string)preg_replace_callback(
            '/(?<=<!-- wp:shortcode -->).*?(?=<!-- \/wp:shortcode -->)/s',
            static fn (array $m): string => self::encodeShortcodeSource($m[0]),
            $content,
        );
    }

    private static function encodeShortcodeSource(string $content): string
    {
        return (string)preg_replace_callback(
            '/' . get_shortcode_regex(['carve']) . '/s',
            static function (array $m): string {
                $source = (string)($m[5] ?? '');
                // `[[carve]]` is text.
                if ($source === '' || $m[1] === '[') {
                    return $m[0];
                }

                return '[carve' . $m[3] . ']' . str_replace(["\r\n", "\n", '<', '>'], ['&#10;', '&#10;', '&lt;', '&gt;'], $source) . '[/carve]' . $m[6];
            },
            $content,
        );
    }

    /**
     * Undo what the_content filters did to `[carve]` shortcode content before
     * the shortcode ran: tags, entity encoding, and - on fence opener lines
     * only - typographic quotes. The no_texturize_shortcodes exclusion prevents
     * the curling on this site, but content can still arrive pre-curled (widgets
     * calling do_shortcode on texturized text, or quotes pasted from a word
     * processor); on a `:::` line a typographic quote is never intended, so
     * straightening is lossless there.
     *
     * Any tag left here did not pass protectShortcodeSource(), so WordPress or
     * an editor wrote it. In a code block only paragraph tags and breaks are sure
     * to be theirs, so the others stay.
     */
    public static function restoreShortcodeSource(string $content): string
    {
        $content = (string)preg_replace(
            ['#</p>\s*<p(?:\s[^>]*)?>#', '#<br\s*/?>\n?#', '#</?p(?:\s[^>]*)?>#'],
            ["\n\n", "\n", ''],
            $content,
        );
        $source = [];
        $text = [];
        $codeFence = null;
        foreach (explode("\n", str_replace('&#10;', "\n", $content)) as $line) {
            if ($codeFence !== null) {
                $source[] = html_entity_decode($line, ENT_QUOTES, 'UTF-8');
                if (
                    preg_match('/^[ \t]*(`{3,}|~{3,})[ \t\r]*$/', $line, $m) === 1
                    && $m[1][0] === $codeFence[0]
                    && strlen($m[1]) >= strlen($codeFence)
                ) {
                    $codeFence = null;
                }

                continue;
            }
            $text[] = $line;
            if (preg_match('/^[ \t]*(`{3,}|~{3,})/', $line, $m) === 1) {
                $codeFence = $m[1];
                $source[] = self::restoreShortcodeText(implode("\n", $text));
                $text = [];
            }
        }
        if ($text !== []) {
            $source[] = self::restoreShortcodeText(implode("\n", $text));
        }

        return trim(implode("\n", $source));
    }

    /**
     * Text outside code blocks. A code sample documenting a curly-quoted fence
     * line stays verbatim, so quotes are straightened only here.
     */
    private static function restoreShortcodeText(string $text): string
    {
        // wp_strip_all_tags() trims; the leading `|` keeps the indent of a list item.
        $text = substr(wp_strip_all_tags('|' . $text), 1);

        return (string)preg_replace_callback(
            '/^[ \t]*:{3,}.*$/m',
            static fn (array $m): string => str_replace(['“', '”', '„'], '"', $m[0]),
            html_entity_decode($text, ENT_QUOTES, 'UTF-8'),
        );
    }

    /**
     * Wrap rendered Carve HTML so the `.wpcarve` stylesheet (admonitions,
     * permalinks, code) applies on every surface. The rendered markup passes
     * through wp_kses here as well, so the value returned from every content
     * callback (the_content, [carve] shortcode, comments) is escaped at the
     * point of output, not only inside the converter.
     */
    private function wrap(string $html): string
    {
        return $html === '' ? '' : '<div class="wpcarve">' . LiteralText::protect(Converter::sanitizeHtml($html)) . '</div>';
    }

    /**
     * @param string $text
     * @param mixed $comment The comment as WordPress passes it. A block theme sets no global comment.
     */
    public function renderComment(string $text, mixed $comment = null): string
    {
        $comment = get_comment($comment);
        if (!$comment) {
            return $text;
        }
        $raw = get_comment_meta((int)$comment->comment_ID, '_wpcarve_raw', true);
        if (!is_string($raw) || $raw === '') {
            return $text;
        }

        $reason = '';
        $html = $this->renderUntrusted($raw, 'comment', null, $reason, PartIds::forComment((int)$comment->comment_ID));
        $storedReason = get_comment_meta((int)$comment->comment_ID, '_wpcarve_budget', true);
        if ($reason !== '' && $storedReason !== $reason) {
            update_comment_meta((int)$comment->comment_ID, '_wpcarve_budget', $reason);
        } elseif ($reason === '' && $storedReason !== '') {
            delete_comment_meta((int)$comment->comment_ID, '_wpcarve_budget');
        }
        // The setting decides about line breaks. The fallback is plain text, which has only wpautop.
        if ($reason === '') {
            self::pauseWpautop('comment_text', [$this, 'restoreCommentWpautop']);
        }

        return $html;
    }

    /**
     * Render a bounded untrusted source.
     *
     * @param-out string $reason
     */
    private function renderUntrusted(string $raw, string $context, ?bool $safe = null, ?string &$reason = null, string $idPrefix = ''): string
    {
        return $this->wrap($this->converter->toUntrustedHtml($raw, $context, $safe, $reason, $idPrefix) ?? esc_html($raw));
    }

    /**
     * Add the comment budget column.
     *
     * @param array<string, string> $columns
     *
     * @return array<string, string>
     */
    public function addCommentBudgetColumn(array $columns): array
    {
        $columns['wpcarve_budget'] = __('Carve budget', 'carve-markup');

        return $columns;
    }

    public function showCommentBudget(string $column, int $commentId): void
    {
        if ($column !== 'wpcarve_budget') {
            return;
        }
        $reason = get_comment_meta($commentId, '_wpcarve_budget', true);
        if ($reason === 'source_size') {
            echo esc_html__('Source exceeds the size budget.', 'carve-markup');
        } elseif ($reason === 'render_depth') {
            echo esc_html__('Source exceeds the nesting budget.', 'carve-markup');
        }
    }

    /**
     * @param array<string, mixed> $commentdata
     *
     * @return array<string, mixed>
     */
    public function storeRawComment(array $commentdata): array
    {
        // Persist the raw Carve so re-rendering is lossless. The stored
        // comment_content stays as the rendered/escaped text WordPress expects.
        if (isset($commentdata['comment_content'])) {
            // Stays slashed: WordPress unslashes the meta when it stores it.
            $commentdata['comment_meta']['_wpcarve_raw'] = (string)$commentdata['comment_content'];
        }

        return $commentdata;
    }

    /**
     * Whether whole-post Carve rendering is enabled for this post's type. The
     * "Posts" / "Pages" toggles gate those types; custom types rely on the
     * per-post opt-in meta alone.
     */
    private function typeEnabled(WP_Post $post): bool
    {
        if ($post->post_type === 'post') {
            return (bool)Settings::get('enable_posts');
        }
        if ($post->post_type === 'page') {
            return (bool)Settings::get('enable_pages');
        }

        return true;
    }

    public function maybeRenderExcerpt(string $excerpt, mixed $post = null): string
    {
        $post = $post instanceof WP_Post ? $post : get_post();
        if (!$post || !$this->typeEnabled($post) || post_password_required($post)) {
            return $excerpt;
        }
        $isDocument = (bool)get_post_meta($post->ID, '_wpcarve_enabled', true);
        if (!$isDocument && !self::postHasCarveBlock($post)) {
            return $excerpt;
        }
        $src = '';
        if (trim((string)$post->post_excerpt) !== '') {
            // A hand-written excerpt is Carve too, so it keeps being rendered
            // rather than shown with its markers.
            $src = (string)$post->post_excerpt;
        } elseif ($isDocument) {
            $src = self::frontmatterExcerpt((string)$post->post_content);
            if ($src === '') {
                $src = Pagination::withoutMarkers((string)$post->post_content);
            }
        } else {
            // Block posts previously fell through to core, which drops the
            // dynamic block entirely (empty excerpt) - or, when the comment
            // delimiters are malformed (an unescaped --> inside the attribute
            // JSON ends the comment early), leaks the raw serialized block
            // into the excerpt. Build the excerpt from the carve source.
            $src = self::carveFromBlocks((string)$post->post_content);
        }
        if (trim($src) === '') {
            return $excerpt;
        }
        $regions = ShortcodeRegions::inDocument($src);
        $text = $regions->replace(
            $this->converter->toText($regions->masked, 'post'),
            fn (string $tag, string $source): string => $this->converter->toText($source, 'post'),
        );
        // Plain-text blocks are deliberately separated by newlines. Collapse
        // them here so archive excerpts remain a single readable line.
        $text = trim((string)preg_replace('/\s+/u', ' ', $text));

        return wp_trim_words($text, 55);
    }

    /**
     * The `excerpt` of the post's current frontmatter. Read from the source, not
     * from meta: `_wpcarve_excerpt` was never cleared before 0.2.1, and saves stop
     * updating meta once the frontmatter_meta setting is off.
     */
    private static function frontmatterExcerpt(string $content): string
    {
        if (!Settings::get('frontmatter_meta')) {
            return '';
        }
        $excerpt = (new FrontmatterMeta())->extract($content)['excerpt'] ?? '';

        return is_scalar($excerpt) ? trim((string)$excerpt) : '';
    }

    /**
     * Extract the carve source from carve/markup blocks. parse_blocks() covers
     * well-formed comments; a malformed one (raw `-->` inside the JSON) parses
     * as freeform, so the attribute JSON string - which itself stays valid -
     * is salvaged directly. Never returns serialized block markup.
     */
    public static function carveFromBlocks(string $content): string
    {
        $src = '';
        $collect = static function (array $blocks) use (&$collect, &$src): void {
            foreach ($blocks as $block) {
                if (self::isCarveBlockName((string)($block['blockName'] ?? ''))) {
                    $src .= (string)($block['attrs']['carve'] ?? '') . "\n\n";
                }
                if (!empty($block['innerBlocks']) && is_array($block['innerBlocks'])) {
                    $collect($block['innerBlocks']);
                }
            }
        };
        $collect(parse_blocks($content));
        if (trim($src) === '' && preg_match_all('/"carve"\s*:\s*("(?:[^"\\\\]|\\\\.)*")/s', $content, $m)) {
            foreach ($m[1] as $json) {
                $decoded = json_decode($json);
                if (is_string($decoded)) {
                    $src .= $decoded . "\n\n";
                }
            }
        }

        return trim($src);
    }

    public static function isCarveBlockName(string $name): bool
    {
        return in_array($name, self::CARVE_BLOCKS, true);
    }

    public static function postHasCarveBlock(WP_Post $post): bool
    {
        foreach (self::CARVE_BLOCKS as $name) {
            if (has_block($name, $post)) {
                return true;
            }
        }

        return false;
    }

    private static function postHasShortcode(WP_Post $post): bool
    {
        return Settings::get('enable_shortcode') && has_shortcode((string)$post->post_content, 'carve');
    }

    public function maybeRenderPost(string $content): string
    {
        $post = get_post();
        if (!$post || !get_post_meta($post->ID, '_wpcarve_enabled', true) || !$this->typeEnabled($post)) {
            return $content;
        }
        // $content is core's password form here; rendering the source would show the post to anyone.
        if (post_password_required($post)) {
            return $content;
        }

        $safe = self::safeForAuthor((int)$post->post_author);
        $includes = IncludePolicy::reportForPost($post);
        $postSource = (string)$post->post_content;
        $splitBreaks = Settings::get('split_page_breaks');
        $pageSource = Pagination::currentPageSource($post);
        $pageLinks = '';

        // A feed reader runs none of this plugin's JavaScript, so the
        // interactive render hands it empty hydration containers where the
        // diagrams were. The feed context renders the same document in static
        // mode, which degrades each one to its source as a code block.
        //
        // The cache is skipped in BOTH directions on purpose: it stores the
        // interactive render for the 'post' context, so reading it here would
        // serve exactly the markup this avoids, and writing to it would put
        // feed markup on the page.
        if (function_exists('is_feed') && is_feed()) {
            // A feed item carries the whole post; it has no page links.
            $source = Pagination::withoutMarkers($postSource);
            $rendered = $this->converter->toStoredHtml($source, 'feed', null, $safe, [], includes: $includes, idPrefix: PartIds::forPost($post->ID, $source));
        } elseif (str_contains($postSource, Pagination::MARKER) || ($splitBreaks && str_contains($postSource, 'page-break'))) {
            // The cache holds the raw whole post. A lone leading marker leaves
            // WordPress with one page, so no page source, but still a marker.
            $source = $pageSource ?? Pagination::withoutMarkers($postSource);
            if ($pageSource === null && $splitBreaks && str_contains($source, 'page-break')) {
                $parts = Pagination::splitSource($source);
                if (count($parts) === 1) {
                    $source = $parts[0];
                }
            }
            $rendered = $this->converter->toStoredHtml($source, 'post', null, $safe, [], includes: $includes, idPrefix: PartIds::forPost($post->ID, $source));
            $pageLinks = $pageSource !== null ? Pagination::pageLinksIn($content) : '';
        } else {
            $cached = RenderCache::read($post->ID, $safe);
            $rendered = $cached ?? $this->converter->toStoredHtml($postSource, 'post', null, $safe, [], includes: $includes, idPrefix: PartIds::forPost($post->ID, $postSource));
        }

        // Carve already produced block HTML; keep wpautop away from it, and put it
        // back for the next post. One that ran before this filter (9) needs neither.
        self::pauseWpautop('the_content', [$this, 'restoreWpautop']);
        // wptexturize returns early on empty text and would not use up the exclusion.
        if ($rendered !== '' && !Settings::get('smart_typography') && has_filter('the_content', 'wptexturize') > 9) {
            add_filter('no_texturize_tags', [$this, 'excludeDivFromTexturizeOnce']);
        }

        return $this->wrap($rendered) . $pageLinks;
    }

    /**
     * Takes wpautop out of the filter that is running, when it is still to come.
     *
     * @param string $hook
     * @param callable(string): string $restore Runs right after it and puts it back.
     */
    private static function pauseWpautop(string $hook, callable $restore): void
    {
        $priority = has_filter($hook, 'wpautop');
        if (is_int($priority) && $priority > 9 && doing_filter($hook)) {
            remove_filter($hook, 'wpautop', $priority);
            add_filter($hook, $restore, $priority + 1);
        }
    }

    /**
     * Core's _restore_wpautop_hook() for this filter, except that
     * shortcode_unautop still runs after wpautop.
     */
    public function restoreWpautop(string $content): string
    {
        $priority = has_filter('the_content', [$this, 'restoreWpautop']);
        if (is_int($priority)) {
            remove_filter('the_content', [$this, 'restoreWpautop'], $priority);
            add_filter('the_content', 'wpautop', $priority - 1);
            if (remove_filter('the_content', 'shortcode_unautop', $priority - 1)) {
                add_filter('the_content', 'shortcode_unautop', $priority - 1);
            }
        }

        return $content;
    }

    public function restoreCommentWpautop(string $text): string
    {
        $priority = has_filter('comment_text', [$this, 'restoreCommentWpautop']);
        if (is_int($priority)) {
            remove_filter('comment_text', [$this, 'restoreCommentWpautop'], $priority);
            add_filter('comment_text', 'wpautop', $priority - 1);
        }

        return $text;
    }

    /**
     * Keeps wptexturize out of the rendered post's wrapper, for its next run only.
     *
     * @param array<string> $tags
     *
     * @return array<string>
     */
    public function excludeDivFromTexturizeOnce(array $tags): array
    {
        remove_filter('no_texturize_tags', [$this, 'excludeDivFromTexturizeOnce']);
        $tags[] = 'div';

        return $tags;
    }

    /**
     * Add the links core omits for Carve page breaks inside post-content blocks.
     *
     * @param string $content The rendered block HTML.
     * @param array<string, mixed> $parsedBlock The parsed post-content block.
     * @param \WP_Block $block The block instance with post context.
     */
    public function maybeAddPostContentPageLinks(string $content, array $parsedBlock, WP_Block $block): string
    {
        if (!Settings::get('split_page_breaks') || $content === '' || !isset($block->context['postId'])) {
            return $content;
        }
        $post = get_post((int)($block->context['postId'] ?? 0));
        if (
            !$post || !get_post_meta($post->ID, '_wpcarve_enabled', true) || !$this->typeEnabled($post)
            || Pagination::currentPageSource($post) === null || !Pagination::hasPageBreak((string)$post->post_content)
        ) {
            return $content;
        }
        $links = (string)wp_link_pages(['echo' => 0]);
        if ($links === '' || str_contains($content, $links)) {
            return $content;
        }
        $end = strrpos($content, '</div>');

        return $end === false ? $content : substr_replace($content, $links, $end, 0);
    }

    public function allowCarvePageBreakPage(bool $preempt, WP_Query $query): bool
    {
        if ($preempt || !Settings::get('split_page_breaks') || !$query->is_singular() || !$query->post instanceof WP_Post) {
            return $preempt;
        }
        $post = $query->post;
        $page = (int)$query->get('page');
        if ($page < 2 || !get_post_meta($post->ID, '_wpcarve_enabled', true) || !$this->typeEnabled($post)) {
            return $preempt;
        }

        // Core's own 404 check counts only raw nextpage markers, before content_pagination runs.
        if (!Pagination::hasPageBreak((string)$post->post_content)) {
            return $preempt;
        }
        $data = $query->generate_postdata($post);

        return is_array($data) && $page <= $data['numpages'];
    }

    /**
     * Styles that must exist INSIDE the editor-canvas iframe. Styles from
     * enqueue_block_editor_assets land in the parent admin document only;
     * without KaTeX's stylesheet in the iframe the MathML fallback renders
     * visibly next to the typeset math in the preview pane.
     */
    public function enqueueEditorCanvasStyles(): void
    {
        if (!is_admin()) {
            return;
        }
        $katexBase = rtrim((string)apply_filters('wpcarve_katex_base', WPCARVE_URL . 'assets/js/vendor/katex'), '/');
        wp_enqueue_style('wpcarve-katex', esc_url_raw($katexBase . '/katex.min.css'), [], WPCARVE_VERSION);
    }

    public function enqueueEditorAssets(): void
    {
        $asset = WPCARVE_DIR . 'assets/blocks/carve/index.asset.php';
        $deps = ['wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n'];
        MediaPicker::enqueue();
        $ver = WPCARVE_VERSION;
        if (is_readable($asset)) {
            $data = require $asset;
            $deps = $data['dependencies'] ?? $deps;
            $ver = $data['version'] ?? $ver;
        }
        // Cache-bust on file changes: the hand-maintained asset version only
        // moves on releases, which strands editors on stale block JS during
        // development and after in-place updates.
        $ver .= '-' . $this->assetVersion('assets/blocks/carve/index.js');
        // The preview pane shows the full display render, so it needs the same
        // client renderers as the front end: KaTeX for math and the enabled
        // diagram libraries (Chart.js, Mermaid, ...). Content is dynamic in the
        // editor, so enabled types load unconditionally; the preview effect in
        // index.js re-runs the initializers after each render.
        $katexBase = rtrim((string)apply_filters('wpcarve_katex_base', WPCARVE_URL . 'assets/js/vendor/katex'), '/');
        wp_enqueue_script('wpcarve-katex', esc_url_raw($katexBase . '/katex.min.js'), [], WPCARVE_VERSION, true);
        wp_enqueue_script('wpcarve-katex-auto', esc_url_raw($katexBase . '/contrib/auto-render.min.js'), ['wpcarve-katex'], WPCARVE_VERSION, true);
        $needDiagrams = false;
        foreach (Diagrams::all() as $name => $diagram) {
            if (!Settings::get(Diagrams::settingKey($name))) {
                continue;
            }
            $needDiagrams = true;
            $i = 0;
            foreach ((array)($diagram['libs'] ?? []) as $lib) {
                $src = (string)apply_filters('wpcarve_diagram_src', WPCARVE_URL . 'assets/js/vendor/' . $lib, $name, $lib);
                wp_enqueue_script('wpcarve-diagram-' . $name . '-' . $i, esc_url_raw($src), [], WPCARVE_VERSION, true);
                $i++;
            }
        }
        if ($needDiagrams) {
            wp_enqueue_script('wpcarve-diagrams', WPCARVE_URL . 'assets/js/diagrams.js', [], $this->assetVersion('assets/js/diagrams.js'), true);
            // Same Kroki server the front end uses, so an editor preview of a
            // PlantUML block honors a self-hosted `wpcarve_kroki_server` too
            // instead of falling back to the public kroki.io.
            wp_localize_script('wpcarve-diagrams', 'wpCarveDiagramsL10n', [
                'kroki' => esc_url_raw((string)apply_filters('wpcarve_kroki_server', 'https://kroki.io')),
            ]);
        }

        // Optional in-browser Carve engine (innovation A). Built by `npm run
        // build` into assets/js/vendor/carve.js (sets window.wpCarveEngine). When
        // absent, the editor falls back to the REST render endpoint.
        $engine = WPCARVE_DIR . 'assets/js/vendor/carve.js';
        if (Settings::get('live_preview') && is_readable($engine)) {
            wp_enqueue_script('wpcarve-engine', WPCARVE_URL . 'assets/js/vendor/carve.js', [], $this->assetVersion('assets/js/vendor/carve.js'), true);
            $deps[] = 'wpcarve-engine';
        }

        // BBCode paste and import convert in the browser (carve-js only in 0.2).
        $importer = WPCARVE_DIR . 'assets/js/vendor/carve-import.js';
        if (Settings::get('paste_ingest') && is_readable($importer)) {
            wp_enqueue_script('wpcarve-import', WPCARVE_URL . 'assets/js/vendor/carve-import.js', [], $this->assetVersion('assets/js/vendor/carve-import.js'), true);
            $deps[] = 'wpcarve-import';
        }

        $deps[] = MediaPicker::HANDLE;
        $deps[] = InlineToggle::register();
        $deps[] = ListContinuation::register();
        wp_enqueue_script('wpcarve-source-highlight', WPCARVE_URL . 'assets/js/vendor/carve-source-highlight.js', [], $this->assetVersion('assets/js/vendor/carve-source-highlight.js'), true);
        $deps[] = 'wpcarve-source-highlight';
        wp_enqueue_script(
            'wpcarve-editor',
            WPCARVE_URL . 'assets/blocks/carve/index.js',
            $deps,
            $ver,
            true,
        );
        wp_enqueue_style('wpcarve', WPCARVE_URL . 'assets/css/carve.css', [], $this->assetVersion('assets/css/carve.css'));
        wp_enqueue_script('wpcarve-slides', WPCARVE_URL . 'assets/js/slides.js', [], $this->assetVersion('assets/js/slides.js'), true);
        wp_localize_script('wpcarve-editor', 'wpCarve', [
            'restRender' => esc_url_raw(rest_url('carve/v1/render')),
            'previewError' => __('Preview failed. Check the document size and try again.', 'carve-markup'),
            'restIngest' => esc_url_raw(rest_url('carve/v1/ingest')),
            'nonce' => wp_create_nonce('wp_rest'),
            'livePreview' => (bool)Settings::get('live_preview'),
            'preview' => self::previewSettings(),
            'pasteIngest' => (bool)Settings::get('paste_ingest'),
            // An object even when empty, so carve-js reads it as a rules map.
            'lintRules' => (object)LintRules::configured(),
            // Tiptap visual editor: the locally-bundled ES module (esbuild;
            // no CDN). Empty string hides the Visual tab. Lazy-loaded via
            // dynamic import() from the block only when Visual mode is used.
            'visualEditor' => Settings::get('visual_editor_mode') !== 'disabled'
                ? esc_url_raw(WPCARVE_URL . 'assets/js/vendor/carve-editor.js') . '?ver=' . $this->assetVersion('assets/js/vendor/carve-editor.js')
                : '',
            // Default mode when a Carve block is opened.
            'startMode' => Settings::get('visual_editor_mode') === 'enabled_default' ? 'visual' : 'write',
            'savedCarveBlocks' => $this->savedCarveBlocks(),
            // The in-browser engine cannot expand includes, so a preview that
            // may expand them has to come from the server. The server decides;
            // this also covers the post's bit changing on a save in this session.
            'includes' => IncludePolicy::enabled()
                && (IncludePolicy::userTrusted(get_current_user_id()) || IncludePolicy::postTrusted((int)get_the_ID())),
            'toDocumentUrl' => get_the_ID() > 0 ? wp_nonce_url(
                admin_url('admin-post.php?action=wpcarve_to_document&post=' . (int)get_the_ID()),
                'wpcarve_to_document_' . (int)get_the_ID(),
            ) : '',
        ]);
    }

    /**
     * The render settings the in-browser preview applies, matching the post render.
     *
     * @return array<string, mixed>
     */
    public static function previewSettings(): array
    {
        $settings = Settings::all();

        return [
            'extensions' => Extensions::enabled($settings),
            'softBreak' => (string)($settings['post_soft_break'] ?? 'newline'),
            'smartTypography' => (bool)($settings['smart_typography'] ?? true),
            'smartQuotes' => !empty($settings['smart_quotes']),
            'quoteLocale' => (string)($settings['smart_quotes_locale'] ?? ''),
            'tabWidth' => !empty($settings['normalize_tabs']) ? max(0, min(16, (int)($settings['tab_width'] ?? 2))) : null,
        ];
    }

    /**
     * @return list<string>
     */
    private function savedCarveBlocks(): array
    {
        $postId = (int)get_the_ID();
        if ($postId < 1) {
            return [];
        }
        $post = get_post($postId);
        if (!$post instanceof WP_Post) {
            return [];
        }

        return array_column(self::carveBlocks(parse_blocks((string)$post->post_content)), 1);
    }

    /**
     * @param array<mixed> $blocks
     *
     * @return list<array{string, string}> The name and the source of each Carve block, nested ones included.
     */
    private static function carveBlocks(array $blocks): array
    {
        $found = [];
        foreach ($blocks as $block) {
            $name = (string)($block['blockName'] ?? '');
            if (self::isCarveBlockName($name)) {
                $found[] = [$name, (string)($block['attrs']['carve'] ?? '')];
            }
            if (!empty($block['innerBlocks']) && is_array($block['innerBlocks'])) {
                array_push($found, ...self::carveBlocks($block['innerBlocks']));
            }
        }

        return $found;
    }

    /**
     * Cache-busting version for a bundled asset: its mtime, so edits show
     * immediately and a browser never holds a stale copy. Falls back to the
     * plugin version.
     */

    /**
     * Defer the plugin's front-end scripts (they enhance already-rendered
     * markup, so nothing needs them before paint). Editor scripts are left
     * untouched. Uses the tag filter so it works on WordPress < 6.3 too.
     */
    public function deferFrontendScripts(string $tag, string $handle): string
    {
        if (is_admin() || strncmp($handle, 'wpcarve', 8) !== 0) {
            return $tag;
        }
        if (str_contains($tag, ' defer') || str_contains($tag, ' async')) {
            return $tag;
        }

        return str_replace('<script ', '<script defer ', $tag);
    }

    /**
     * oEmbed fallback: when the media-embed extension is off, a standalone
     * `:youtube[ID]` / `:vimeo[ID]` / `:media[URL]` renders as an `ext-*` span,
     * and the leaf extension line `::youtube[ID]` as an `ext-*` div.
     * Turn those into WordPress core oEmbeds so any oEmbed provider works even
     * without carve-php-media-embed. No-op when media-embed produced iframes.
     * A feed gets a link instead, as media-embed writes it there.
     */
    public function oembedBridge(string $html, string $carve = '', string $context = 'post'): string
    {
        // Never fetch on behalf of untrusted commenters, and only when enabled.
        if ($context === 'comment' || !apply_filters('wpcarve_media_oembed', true) || !str_contains($html, 'ext-')) {
            return $html;
        }

        $out = preg_replace_callback(
            '#<p>\s*<span class="ext-(youtube|vimeo|media)">([^<]+)</span>\s*</p>|<div\b[^>]*\sclass="ext-(youtube|vimeo|media)(?:\s[^"]*)?"[^>]*>([^<]+)</div>#i',
            static function (array $m) use ($context): string {
                $type = strtolower($m[1] !== '' ? $m[1] : $m[3]);
                $arg = html_entity_decode(trim($m[1] !== '' ? $m[2] : $m[4]), ENT_QUOTES, 'UTF-8');
                if ($type === 'media') {
                    // Arbitrary author-supplied URL: require a valid public http(s)
                    // URL. wp_http_validate_url rejects loopback/private/link-local
                    // hosts, closing the SSRF vector.
                    $url = wp_http_validate_url($arg);
                    if ($url === false) {
                        return $m[0];
                    }
                } else {
                    // Provider id only - restrict to a safe id charset.
                    if (!preg_match('/^[A-Za-z0-9_-]+$/', $arg)) {
                        return $m[0];
                    }
                    $url = $type === 'youtube'
                        ? 'https://www.youtube.com/watch?v=' . $arg
                        : 'https://vimeo.com/' . $arg;
                }
                if ($context === 'feed') {
                    return '<p><a href="' . esc_url($url) . '">' . esc_html($url) . '</a></p>';
                }
                $embed = wp_oembed_get($url);

                return $embed ? '<div class="wpcarve-oembed">' . $embed . '</div>' : $m[0];
            },
            $html,
        );

        return $out ?? $html;
    }

    /**
     * Fallback OG image for Carve posts without a featured image: the first
     * `![](url)` in the source. Skipped if a featured image exists or the
     * `wpcarve_auto_og_image` filter returns false.
     */
    public function autoOgImage(): void
    {
        if (!is_singular() || has_post_thumbnail()) {
            return;
        }
        if (!apply_filters('wpcarve_auto_og_image', true)) {
            return;
        }
        $post = get_post();
        if (!$post instanceof WP_Post) {
            return;
        }
        $isCarve = get_post_meta($post->ID, '_wpcarve_enabled', true)
            || self::postHasCarveBlock($post);
        if (!$isCarve) {
            return;
        }
        if (!preg_match('/!\[[^\]]*\]\(\s*([^)\s]+)/', (string)$post->post_content, $m)) {
            return;
        }

        printf('<meta property="og:image" content="%s">' . "\n", esc_url($m[1]));
    }

    /**
     * Safe mode is unconditional for every author on every surface: rendered
     * Carve always passes through wp_kses, so raw HTML/script/style can never be
     * emitted. Retained (always returning true) so existing call sites stay
     * explicit about requesting a sanitized render.
     */
    public static function safeForAuthor(?int $authorId): bool
    {
        return true;
    }

    private function assetVersion(string $relPath): string
    {
        $mtime = @filemtime(WPCARVE_DIR . $relPath);

        return $mtime ? (string)$mtime : WPCARVE_VERSION;
    }

    /**
     * Whether the current front-end view renders any Carve, so the stylesheet
     * is worth loading. Filterable via `wpcarve_enqueue_styles` for surfaces the
     * detection cannot see (e.g. a `[carve]` shortcode injected by a widget or
     * page builder outside the queried post content).
     */
    private function shouldEnqueueStyles(): bool
    {
        return (bool)apply_filters('wpcarve_enqueue_styles', $this->pageUsesCarve());
    }

    private function pageUsesCarve(): bool
    {
        // Comment Carve needs the stylesheet on any singular page that either
        // shows the toolbar (comments open, its preview renders into `.wpcarve`)
        // or already displays stored Carve comments (rendered via comment_text
        // even after the thread is closed) - independent of whether the post
        // itself is Carve.
        if (is_singular() && Settings::get('enable_comments') && (comments_open() || (int)get_comments_number() > 0)) {
            return true;
        }

        foreach ($this->queriedPosts() as $post) {
            if (
                get_post_meta($post->ID, '_wpcarve_enabled', true)
                || self::postHasCarveBlock($post)
                // A synced/reusable block (core/block) only stores a reference
                // here; do_blocks() resolves the referenced block later, which
                // may contain Carve. We cannot cheaply see inside, so enqueue
                // conservatively when any reusable block is present.
                || has_block('core/block', $post)
            ) {
                return true;
            }
            if (self::postHasShortcode($post)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The posts the current request will display: the single queried post on a
     * singular view, or the main query's loop on an archive/home listing (so a
     * `[carve]` shortcode inside any listed post is detected).
     *
     * @return array<int, \WP_Post>
     */
    private function queriedPosts(): array
    {
        if (is_singular()) {
            $post = get_post();

            return $post instanceof WP_Post ? [$post] : [];
        }

        $query = $GLOBALS['wp_query'] ?? null;
        $posts = $query instanceof WP_Query ? $query->posts : [];

        return array_values(array_filter($posts, static fn ($post): bool => $post instanceof WP_Post));
    }

    /**
     * The attribute name of a chart table may be written in any case, and an
     * included file, which the post source does not show, may hold one.
     */
    private function mayHoldChartTable(WP_Post $post, string $content): bool
    {
        return preg_match('/\bchart\s*=/i', $content) === 1
            || ($this->mayExpandInclude($post, $content) && IncludePolicy::reportForPost($post) !== null);
    }

    /**
     * A slides block and the shortcode leave include directives as text.
     */
    private function mayExpandInclude(WP_Post $post, string $content): bool
    {
        if (!str_contains($content, '{{')) {
            return false;
        }
        if (get_post_meta($post->ID, '_wpcarve_enabled', true) && $this->typeEnabled($post)) {
            return true;
        }
        foreach (self::carveBlocks(parse_blocks($content)) as [$name, $source]) {
            if ($name !== 'carve/slides' && str_contains($source, '{{')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Archives and feeds load no chart library, so a chart table shows only its table there. enqueueFrontendAssets()
     * leaves out the same views. Whether the script is enqueued says nothing here: block themes render the content first.
     */
    public static function keepOnlyTablesOfCharts(string $content): string
    {
        if (!str_contains($content, 'class="chart-figure"') || (is_singular() && !is_feed())) {
            return $content;
        }

        return preg_replace(
            '/(class="chart-figure"[^>]*>\s*(?:<figcaption\b[^>]*>[^<]*+(?:<(?!\/figcaption>)[^<]*+)*+<\/figcaption>\s*)?)<div class="chart"[^>]* data-carve-json="[^>]*><\/div>/',
            '$1',
            $content,
        ) ?? $content;
    }

    public function enqueueFrontendAssets(): void
    {
        // The stylesheet used to load on every front-end view. Only enqueue it
        // where Carve is actually rendered (a Carve post/block, a `[carve]`
        // shortcode in the queried content, or a comment preview) so non-Carve
        // pages ship no extra CSS.
        if ($this->shouldEnqueueStyles()) {
            wp_enqueue_style('wpcarve', WPCARVE_URL . 'assets/css/carve.css', [], $this->assetVersion('assets/css/carve.css'));
        }

        if (!is_singular()) {
            return;
        }

        // Comment toolbar (independent of whether the post itself is Carve).
        if (Settings::get('enable_comments') && comments_open()) {
            wp_enqueue_script('wpcarve-source-highlight', WPCARVE_URL . 'assets/js/vendor/carve-source-highlight.js', [], $this->assetVersion('assets/js/vendor/carve-source-highlight.js'), true);
            wp_enqueue_script('wpcarve-comment-toolbar', WPCARVE_URL . 'assets/js/comment-toolbar.js', [InlineToggle::register(), ListContinuation::register(), 'wpcarve-source-highlight'], $this->assetVersion('assets/js/comment-toolbar.js'), true);
            wp_localize_script('wpcarve-comment-toolbar', 'wpCarveComment', [
                'previewUrl' => rest_url('carve/v1/preview-comment'),
                'previewLabel' => __('Preview', 'carve-markup'),
                'writeLabel' => __('Write', 'carve-markup'),
                'emptyText' => __('Nothing to preview yet.', 'carve-markup'),
                'loadingText' => __('Rendering preview…', 'carve-markup'),
                'errorText' => __('Preview failed - please try again.', 'carve-markup'),
                'linkUrlLabel' => __('Link URL', 'carve-markup'),
                'linkTextLabel' => __('Link text', 'carve-markup'),
            ]);
        }

        $post = get_post();
        // Carve is present as whole-post mode (meta), a Carve block or the
        // shortcode; all such surfaces need the shared enhancements.
        if (!$post || (!get_post_meta($post->ID, '_wpcarve_enabled', true) && !self::postHasCarveBlock($post) && !self::postHasShortcode($post))) {
            return;
        }
        $content = (string)$post->post_content;

        // Diagram renderers (Mermaid, Chart.js, Vega-Lite, ...). Each type's
        // library loads only when the type is enabled AND the page uses it; the
        // shared diagrams.js initializes whichever libraries are present. Local
        // vendored builds (no CDN) keep requests on this host.
        $shown = [];
        foreach (Diagrams::all() as $name => $diagram) {
            // $content is the raw Carve source, so match the fence word (which
            // is also the rendered CSS class), not the rendered markup. Some
            // types accept alias fences too (e.g. `puml` for PlantUML), so
            // check the class plus any registered aliases.
            $class = (string)($diagram['class'] ?? $name);
            $tokens = array_merge([$class], (array)($diagram['aliases'] ?? []));
            $matched = $name === 'chart' && $this->mayHoldChartTable($post, $content);
            foreach ($tokens as $token) {
                $matched = $matched || ((string)$token !== '' && str_contains($content, (string)$token));
            }
            if ($matched) {
                $shown[$name] = $diagram;
            }
        }
        $this->enqueueDiagrams($shown);
    }

    /**
     * Loads the scripts and styles of the Carve markup in rendered content. The post source does not show what an
     * included file holds, nor whether an archive shows a post in full.
     */
    public function loadAssets(string $content): string
    {
        // WordPress may run this filter to make an excerpt, which keeps the text only.
        $html = is_admin() || is_feed() || doing_filter('get_the_excerpt') ? '' : self::carveMarkup($content);
        if ($html === '') {
            return $content;
        }
        if (apply_filters('wpcarve_enqueue_styles', true)) {
            wp_enqueue_style('wpcarve', WPCARVE_URL . 'assets/css/carve.css', [], $this->assetVersion('assets/css/carve.css'));
        }
        // wp_kses() sorts the attributes, so others may stand in front of the class.
        if (preg_match('/<pre\b[^>]*>\s*<code\b/', $html) === 1) {
            wp_enqueue_script('wpcarve-code', WPCARVE_URL . 'assets/js/code-blocks.js', [], $this->assetVersion('assets/js/code-blocks.js'), true);
        }
        if (Settings::get('permalinks_enabled') && preg_match('/<a\s(?:[^>]*\s)?class="permalink"/', $html) === 1) {
            wp_enqueue_script('wpcarve-permalink', WPCARVE_URL . 'assets/js/permalink.js', [], $this->assetVersion('assets/js/permalink.js'), true);
        }
        if (preg_match('/<div\s(?:[^>]*\s)?class="wpcarve wpcarve-slides[ "]/', $html) === 1) {
            wp_enqueue_script('wpcarve-slides', WPCARVE_URL . 'assets/js/slides.js', [], $this->assetVersion('assets/js/slides.js'), true);
        }
        if (preg_match('/<span\s(?:[^>]*\s)?class="math (?:inline|display)[ "]/', $html) === 1) {
            $this->enqueueMath();
        }
        $shown = [];
        foreach (Diagrams::all() as $name => $diagram) {
            $class = htmlspecialchars((string)($diagram['class'] ?? $name), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if (preg_match('/<(?:pre|div)\s(?:[^>]*\s)?class="' . preg_quote($class, '/') . '"/', $html) === 1) {
                $shown[$name] = $diagram;
            }
        }
        $this->enqueueDiagrams($shown);

        return $content;
    }

    /**
     * loadAssets() for one part. Inside the_content the finished content decides, which may have lost a chart.
     */
    public function loadPartAssets(string $html): string
    {
        return doing_filter('the_content') ? $html : $this->loadAssets($html);
    }

    /**
     * The `.wpcarve` elements of a page part, without the markup of others around them: Mermaid would draw theirs too.
     * Goes from tag to tag, as a list of all tags of a long post takes much memory.
     */
    private static function carveMarkup(string $content): string
    {
        if (!str_contains($content, 'wpcarve')) {
            return '';
        }
        // Text that looks like tags. Nothing in here backtracks, as a script may be long.
        $text = '/<!--(?:[^-]++|-(?!->))*+-->|<(script|style|textarea)(?=[\s>\/])[^<]*+(?:<(?!\/\1[\s>])[^<]*+)*+<\/\1/i';
        $content = preg_replace($text, '', $content) ?? $content;
        $markup = '';
        $offset = 0;
        while (preg_match('/<(?i:div\s(?:[^>]*\s)?class)="wpcarve[\s"]/', $content, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = $match[0][1];
            $offset = $start + 1;
            $depth = 1;
            while ($depth > 0 && preg_match('/<(\/?)div(?=[\s>])/i', $content, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
                $offset = $match[0][1] + strlen($match[0][0]);
                $depth += $match[1][0] === '' ? 1 : -1;
            }
            if ($depth > 0) {
                return $markup . substr($content, $start);
            }
            $markup .= substr($content, $start, $offset - $start);
        }

        return $markup;
    }

    /**
     * KaTeX auto-render handles the \(…\) and \[…\] of carve-php. Vendored locally (css + js + fonts) so the font
     * requests the stylesheet triggers stay on this host.
     */
    private function enqueueMath(): void
    {
        if ($this->mathLoaded) {
            return;
        }
        $this->mathLoaded = true;
        $base = rtrim((string)apply_filters('wpcarve_katex_base', WPCARVE_URL . 'assets/js/vendor/katex'), '/');
        wp_enqueue_style('wpcarve-katex', esc_url_raw($base . '/katex.min.css'), [], WPCARVE_VERSION);
        wp_enqueue_script('wpcarve-katex', esc_url_raw($base . '/katex.min.js'), [], WPCARVE_VERSION, true);
        wp_enqueue_script('wpcarve-katex-auto', esc_url_raw($base . '/contrib/auto-render.min.js'), ['wpcarve-katex'], WPCARVE_VERSION, true);
        wp_add_inline_script(
            'wpcarve-katex-auto',
            'document.addEventListener("DOMContentLoaded",function(){if(window.renderMathInElement){document.querySelectorAll(".wpcarve").forEach(function(e){renderMathInElement(e,{throwOnError:false});});}});',
        );
    }

    /**
     * Each type's library loads only when the type is enabled AND the page uses it; the shared diagrams.js
     * initializes whichever libraries are present. Local vendored builds (no CDN) keep requests on this host.
     *
     * @param array<string, array<string, mixed>> $diagrams Entries of Diagrams::all().
     */
    private function enqueueDiagrams(array $diagrams): void
    {
        $first = $this->loadedDiagrams === [];
        $handles = [];
        $inits = [];
        foreach ($diagrams as $name => $diagram) {
            if (isset($this->loadedDiagrams[$name]) || !Settings::get(Diagrams::settingKey($name))) {
                continue;
            }
            $this->loadedDiagrams[$name] = true;
            $i = 0;
            $lastHandle = null;
            foreach ((array)($diagram['libs'] ?? []) as $lib) {
                $lastHandle = 'wpcarve-diagram-' . $name . '-' . $i++;
                $src = (string)apply_filters('wpcarve_diagram_src', WPCARVE_URL . 'assets/js/vendor/' . $lib, $name, $lib);
                wp_enqueue_script($lastHandle, esc_url_raw($src), [], WPCARVE_VERSION, true);
                $handles[] = $lastHandle;
            }
            foreach ((array)($diagram['src'] ?? []) as $url) {
                $lastHandle = 'wpcarve-diagram-' . $name . '-ext-' . $i++;
                wp_enqueue_script($lastHandle, esc_url_raw((string)$url), [], WPCARVE_VERSION, true);
                $handles[] = $lastHandle;
            }
            // A custom renderer's init runs after its own libraries (attached to
            // the last one); with no libraries it rides the shared diagrams.js.
            if (!empty($diagram['init']) && is_string($diagram['init'])) {
                $inits[] = [$lastHandle ?? 'wpcarve-diagrams', $diagram['init']];
            }
        }
        if ($this->loadedDiagrams === []) {
            return;
        }
        if ($first) {
            $this->enqueueDiagramRunner($handles);
        } else {
            // diagrams.js draws as soon as it runs, so a library found later has to go before it too.
            $runner = wp_scripts()->query('wpcarve-diagrams');
            if (is_object($runner)) {
                $runner->deps = array_merge($runner->deps, $handles);
            }
        }
        foreach ($inits as [$handle, $init]) {
            wp_add_inline_script($handle, $init);
        }
    }

    /**
     * @param list<string> $libraries
     */
    private function enqueueDiagramRunner(array $libraries): void
    {
        wp_enqueue_script('wpcarve-diagrams', WPCARVE_URL . 'assets/js/diagrams.js', $libraries, $this->assetVersion('assets/js/diagrams.js'), true);
        // Mermaid auto-runs on DOMContentLoaded (startOnLoad defaults to
        // true), racing diagrams.js: the source stash could capture an
        // already-rendered SVG, and a scheme-change re-render then fed
        // that garbage back to mermaid ("Syntax error in text"). Stash and
        // park every diagram BEFORE the vendor scripts run their handlers:
        // data-processed makes mermaid's auto-run skip the node;
        // diagrams.js unparks it.
        $park = 'document.querySelectorAll(".wpcarve .mermaid").forEach(function(n){'
            . 'if(n.dataset.carveSource===undefined){'
            . 'n.dataset.carveSource=n.textContent;'
            . 'n.setAttribute("data-processed","carve-defer");'
            . '}});';
        wp_add_inline_script('wpcarve-diagrams', $park, 'before');
        // Config + labels for the hover copy/download controls on rendered
        // diagrams. `export` gates the controls (off by default).
        wp_localize_script('wpcarve-diagrams', 'wpCarveDiagramsL10n', [
            'export' => (bool)Settings::get('diagram_export'),
            'download' => __('Download', 'carve-markup'),
            'copy' => __('Copy SVG', 'carve-markup'),
            'copied' => __('Copied', 'carve-markup'),
            // PlantUML has no browser library; diagrams.js renders it by
            // POSTing the source to this Kroki server. Filterable so a site
            // can point at a self-hosted Kroki instance for privacy.
            'kroki' => esc_url_raw((string)apply_filters('wpcarve_kroki_server', 'https://kroki.io')),
        ]);
    }
}
