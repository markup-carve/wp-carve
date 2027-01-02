<?php

declare(strict_types=1);

/**
 * PHPUnit bootstrap: Composer autoload + a minimal set of WordPress function
 * and class stubs so the plugin's pure units (Converter, Migrator) can run
 * without a full WordPress install. Just enough surface for the units under
 * test -- not a WP shim.
 */

require __DIR__ . '/../vendor/autoload.php';

defined('ABSPATH') || define('ABSPATH', '/tmp/wp/');
defined('WPCARVE_VERSION') || define('WPCARVE_VERSION', '0.1.0');
defined('WPCARVE_FILE') || define('WPCARVE_FILE', __DIR__ . '/../carve-markup.php');
defined('WPCARVE_DIR') || define('WPCARVE_DIR', __DIR__ . '/../');
defined('WPCARVE_URL') || define('WPCARVE_URL', 'http://example.test/wp-content/plugins/wpcarve/');

// In-memory post store driven by tests via wpcarve_test_set_post().
$GLOBALS['_wpcarve_test_posts'] = [];
$GLOBALS['_wpcarve_test_meta'] = [];
$GLOBALS['_wpcarve_test_comments'] = [];

/**
 * * @param int $id
 *
 * @param int $id

 * @param array<string, mixed> $fields
 */
function wpcarve_test_set_post(int $id, array $fields): void
{
    $post = new WP_Post();
    $post->ID = $id;
    $post->post_content = (string)($fields['post_content'] ?? '');
    $post->post_excerpt = (string)($fields['post_excerpt'] ?? '');
    $post->post_type = (string)($fields['post_type'] ?? 'post');
    $post->post_author = (int)($fields['post_author'] ?? 0);
    $post->post_status = (string)($fields['post_status'] ?? 'publish');
    $post->post_password = (string)($fields['post_password'] ?? '');
    $post->post_name = (string)($fields['post_name'] ?? 'demo-post');
    $post->post_title = (string)($fields['post_title'] ?? 'Demo post');
    $post->post_modified_gmt = (string)($fields['post_modified_gmt'] ?? '2020-01-01 00:00:00');
    $GLOBALS['_wpcarve_test_posts'][$id] = $post;
    $GLOBALS['_wpcarve_test_current_post'] = $id;
}

if (!class_exists('WP_Post')) {
    class WP_Post
    {
        public int $ID = 0;

        public string $post_content = '';

        public string $post_excerpt = '';

        public string $post_type = 'post';

        public int $post_author = 0;

        public string $post_status = 'publish';

        public string $post_password = '';

        public string $post_name = '';

        public string $post_modified_gmt = '';

        public string $post_title = '';
    }
}

if (!class_exists('WP_Block')) {
    class WP_Block
    {
        /** @var array<string, mixed> */
        public array $context = [];
    }
}

/**
 * A real hook registry, not a pair of no-ops.
 *
 * `apply_filters` used to return its value untouched and `do_action` used to do
 * nothing, so every filter and action this plugin documents was unreachable
 * from a test - including `wpcarve_converter`, which docs/hooks.md calls "the
 * supported extension point". A change that stopped firing it, or fired it with
 * the wrong arguments, broke every integration and no test could tell.
 *
 * Small on purpose: priority ordering and argument count, which is what the
 * hooks here rely on. Not `current_filter`, not `did_action`. Reach for a WordPress test suite before growing
 * this into one.
 */
if (!function_exists('wpcarve_test_reset_hooks')) {
    /** @var array<string, array<int, array<int, callable>>> */
    $GLOBALS['wpcarve_test_hooks'] = [];

    function wpcarve_test_reset_hooks(): void
    {
        $GLOBALS['wpcarve_test_hooks'] = [];
    }

    function add_action(string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        add_filter($tag, $callback, $priority, $acceptedArgs);
    }

    function add_filter(string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1): void
    {
        $GLOBALS['wpcarve_test_hooks'][$tag][$priority][] = [$callback, $acceptedArgs];
    }

    function apply_filters(string $tag, mixed $value, mixed ...$args): mixed
    {
        foreach (wpcarve_test_callbacks($tag) as [$callback, $acceptedArgs]) {
            $value = $callback(...array_slice([$value, ...$args], 0, $acceptedArgs));
        }

        return $value;
    }

    function do_action(string $tag, mixed ...$args): void
    {
        foreach (wpcarve_test_callbacks($tag) as [$callback, $acceptedArgs]) {
            $callback(...array_slice($args, 0, $acceptedArgs));
        }
    }

    /**
     * @return array<int, array{0: callable, 1: int}>
     */
    function wpcarve_test_callbacks(string $tag): array
    {
        $byPriority = $GLOBALS['wpcarve_test_hooks'][$tag] ?? [];
        ksort($byPriority);

        return array_merge(...array_values($byPriority)) ?: [];
    }
}

/**
 * URL and lookup helpers the link-shaping settings build on.
 *
 * Without these `function_exists()` is false, every one of those helpers takes
 * its fallback branch, and the tests exercising them pass for the wrong reason
 * - `wikilinkUrl()` in particular could only ever return `#`, so the resolution
 * half was unreachable while looking covered.
 *
 * `wpcarve_test_set_pages()` is how a test says which pages exist.
 */
if (!function_exists('home_url')) {
    /** @var array<string, \WP_Post> */
    $GLOBALS['wpcarve_test_pages'] = [];

    /**
     * @param array<string, int> $bySlug Slug to post ID.
     */
    function wpcarve_test_set_pages(array $bySlug): void
    {
        $GLOBALS['wpcarve_test_pages'] = $bySlug;
    }

    function home_url(string $path = ''): string
    {
        return 'https://example.test' . $path;
    }

    function wp_parse_url(string $url, int $component = -1): mixed
    {
        return parse_url($url, $component);
    }

    function sanitize_title(string $title): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($title)) ?? '', '-');
    }

    function get_page_by_path(string $path, string $output = 'OBJECT', array $types = ['page']): ?WP_Post
    {
        $id = $GLOBALS['wpcarve_test_pages'][$path] ?? null;
        if ($id === null) {
            return null;
        }

        $post = new WP_Post();
        $post->ID = $id;
        $post->post_name = $path;

        return $post;
    }
}

if (!defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
}

if (!function_exists('get_post')) {
    function get_post(?int $id = null): ?WP_Post
    {
        $id ??= (int)($GLOBALS['_wpcarve_test_current_post'] ?? 0);

        return $GLOBALS['_wpcarve_test_posts'][$id] ?? null;
    }
}

if (!function_exists('has_blocks')) {
    function has_blocks(string $content): bool
    {
        return str_contains($content, '<!-- wp:');
    }
}

if (!function_exists('has_block')) {
    function has_block(string $blockName, WP_Post|string|null $post = null): bool
    {
        $content = $post instanceof WP_Post ? $post->post_content : (string)$post;

        return str_contains($content, '<!-- wp:' . $blockName);
    }
}

if (!function_exists('wp_slash')) {
    function wp_slash(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map('wp_slash', $value);
        }

        return is_string($value) ? addslashes($value) : $value;
    }
}

if (!function_exists('wp_update_post')) {
    function wp_update_post(array $data): int
    {
        if (!empty($GLOBALS['_wpcarve_test_update_fails'])) {
            return 0;
        }
        $id = (int)($data['ID'] ?? 0);
        if (isset($GLOBALS['_wpcarve_test_posts'][$id]) && isset($data['post_content'])) {
            $GLOBALS['_wpcarve_test_posts'][$id]->post_content = stripslashes((string)$data['post_content']);
        }
        foreach ($data['meta_input'] ?? [] as $key => $value) {
            update_post_meta($id, $key, $value);
        }

        return $id;
    }
}

if (!function_exists('update_post_meta')) {
    /**
     * Mirrors core: the short-circuit filter runs first, and the stored value
     * is unslashed.
     */
    function update_post_meta(int $id, string $key, mixed $value): bool
    {
        $check = apply_filters('update_post_metadata', null, $id, $key, $value, '');
        if ($check !== null) {
            return (bool)$check;
        }
        $GLOBALS['_wpcarve_test_meta'][$id][$key] = is_string($value) ? stripslashes($value) : $value;

        return true;
    }
}


if (!function_exists('get_current_user_id')) {
    function get_current_user_id(): int
    {
        return (int)($GLOBALS['_wpcarve_test_current_user'] ?? 0);
    }
}

if (!function_exists('current_user_can')) {
    function current_user_can(string $capability, mixed ...$args): bool
    {
        // A meta capability on an object, such as edit_post, is granted as "edit_post:<id>".
        if ($args !== []) {
            $capability .= ':' . $args[0];
        }

        return user_can(get_current_user_id(), $capability);
    }
}

if (!function_exists('get_post_meta')) {
    function get_post_meta(int $id, string $key, bool $single = false): mixed
    {
        return $GLOBALS['_wpcarve_test_meta'][$id][$key] ?? '';
    }
}

if (!function_exists('get_option')) {
    function get_option(string $name, mixed $default = false): mixed
    {
        return $GLOBALS['_wpcarve_test_options'][$name] ?? $default;
    }
}

if (!function_exists('get_the_ID')) {
    function get_the_ID(): int
    {
        return (int)($GLOBALS['_wpcarve_test_current_post'] ?? 0);
    }
}

if (!function_exists('get_post_field')) {
    function get_post_field(string $field, int $id = 0): mixed
    {
        return $GLOBALS['_wpcarve_test_posts'][$id]->$field ?? '';
    }
}

if (!function_exists('user_can')) {
    function user_can(int $userId, string $capability): bool
    {
        return (bool)($GLOBALS['_wpcarve_test_caps'][$userId][$capability] ?? false);
    }
}

if (!function_exists('esc_attr')) {
    function esc_attr(string $text): string
    {
        // WordPress keeps the entities a text already has.
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8', false);
    }
}

if (!function_exists('esc_html')) {
    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES);
    }
}

if (!function_exists('esc_html__')) {
    function esc_html__(string $text, string $domain = 'default'): string
    {
        return htmlspecialchars($text, ENT_QUOTES);
    }
}

if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}

if (!function_exists('esc_attr__')) {
    function esc_attr__(string $text, string $domain = 'default'): string
    {
        return esc_attr($text);
    }
}

if (!function_exists('is_singular')) {
    function is_singular(): bool
    {
        return empty($GLOBALS['_wpcarve_test_is_archive']);
    }
}

if (!function_exists('is_preview')) {
    function is_preview(): bool
    {
        return !empty($GLOBALS['_wpcarve_test_is_preview']);
    }
}

if (!function_exists('in_the_loop')) {
    function in_the_loop(): bool
    {
        return true;
    }
}

if (!function_exists('is_main_query')) {
    function is_main_query(): bool
    {
        return true;
    }
}

if (!function_exists('wp_link_pages')) {
    function wp_link_pages(array $args = []): string
    {
        return (string)($GLOBALS['_wpcarve_test_page_links'] ?? '');
    }
}

if (!function_exists('post_password_required')) {
    function post_password_required(mixed $post = null): bool
    {
        $post = $post instanceof WP_Post ? $post : get_post();

        return $post !== null && $post->post_password !== '' && empty($GLOBALS['_wpcarve_test_password_ok']);
    }
}

if (!function_exists('is_feed')) {
    function is_feed(): bool
    {
        return !empty($GLOBALS['_wpcarve_test_is_feed']);
    }
}

if (!function_exists('esc_url')) {
    function esc_url(string $url): string
    {
        return $url;
    }
}

if (!function_exists('get_permalink')) {
    function get_permalink(WP_Post|int $post): string
    {
        $id = $post instanceof WP_Post ? $post->ID : $post;

        return 'http://example.test/?p=' . $id;
    }
}

if (!function_exists('add_query_arg')) {
    function add_query_arg(string $key, string $value, string $url): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . rawurlencode($key) . '=' . rawurlencode($value);
    }
}

if (!function_exists('wp_kses_allowed_html')) {
    /**
     * @return array<string, array<string, bool>>
     */
    function wp_kses_allowed_html(string $context = 'post'): array
    {
        return [
            'a' => ['href' => true, 'title' => true],
            'p' => [],
            'pre' => ['class' => true],
            'code' => ['class' => true],
        ];
    }
}

if (!function_exists('update_option')) {
    function update_option(string $name, mixed $value): bool
    {
        $GLOBALS['_wpcarve_test_options'][$name] = $value;

        return true;
    }
}

if (!function_exists('wp_is_post_revision')) {
    function wp_is_post_revision(int $id): bool
    {
        return false;
    }
}

if (!function_exists('delete_post_meta')) {
    function delete_post_meta(int $id, string $key): bool
    {
        unset($GLOBALS['_wpcarve_test_meta'][$id][$key]);

        return true;
    }
}

if (!function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $data, int $flags = 0): string|false
    {
        return json_encode($data, $flags);
    }
}

if (!function_exists('sanitize_text_field')) {
    function sanitize_text_field(string $str): string
    {
        return trim((string)preg_replace('/[\r\n\t ]+/', ' ', strip_tags($str)));
    }
}

if (!function_exists('esc_url_raw')) {
    function esc_url_raw(string $url): string
    {
        return $url;
    }
}

if (!function_exists('parse_blocks')) {
    /**
     * Minimal mirror of core's comment-delimited block parser: enough for
     * well-formed `<!-- wp:name {json} /-->` blocks; anything else is
     * freeform (blockName null), matching how core treats malformed input.
     *
     * @return array<int, array{blockName: ?string, attrs: array<string, mixed>}>
     */
    function parse_blocks(string $content): array
    {
        $blocks = [];
        $pattern = '/<!--\s+wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)\s+({(?:(?!}\s+\/?-->).)*})\s+\/?-->/s';
        if (preg_match_all($pattern, $content, $m, PREG_SET_ORDER)) {
            foreach ($m as $match) {
                $attrs = json_decode($match[3], true);
                if (!is_array($attrs)) {
                    continue;
                }
                $blocks[] = ['blockName' => rtrim($match[1], '/') . '/' . $match[2], 'attrs' => $attrs];
            }
        }
        if ($blocks === []) {
            $blocks[] = ['blockName' => null, 'attrs' => []];
        }

        return $blocks;
    }
}

if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags(string $text, bool $removeBreaks = false): string
    {
        $text = strip_tags($text);
        if ($removeBreaks) {
            $text = (string)preg_replace('/[\r\n\t ]+/', ' ', $text);
        }

        return trim($text);
    }
}

if (!function_exists('wp_trim_words')) {
    function wp_trim_words(string $text, int $numWords = 55, ?string $more = null): string
    {
        $words = preg_split('/\s+/', trim($text)) ?: [];
        if (count($words) <= $numWords) {
            return implode(' ', $words);
        }

        return implode(' ', array_slice($words, 0, $numWords)) . ($more ?? '&hellip;');
    }
}

if (!function_exists('remove_filter')) {
    function remove_filter(string $tag, mixed $callback, int $priority = 10): bool
    {
        foreach ($GLOBALS['wpcarve_test_hooks'][$tag][$priority] ?? [] as $i => [$registered]) {
            if ($registered === $callback) {
                unset($GLOBALS['wpcarve_test_hooks'][$tag][$priority][$i]);

                return true;
            }
        }

        return false;
    }

    function has_filter(string $tag, mixed $callback = false): bool|int
    {
        foreach ($GLOBALS['wpcarve_test_hooks'][$tag] ?? [] as $priority => $callbacks) {
            foreach ($callbacks as [$registered]) {
                if ($callback === false || $registered === $callback) {
                    return $callback === false ? true : $priority;
                }
            }
        }

        return false;
    }

    function doing_filter(string $tag): bool
    {
        return ($GLOBALS['wpcarve_test_doing_filter'] ?? '') === $tag;
    }

    function wpautop(string $text): string
    {
        return isset($GLOBALS['_wpcarve_test_wpautop']) ? $GLOBALS['_wpcarve_test_wpautop']($text) : $text;
    }

    function shortcode_unautop(string $text): string
    {
        return $text;
    }

    function wptexturize(string $text): string
    {
        return $text;
    }
}

if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        /**
         * @var array<string, mixed>
         */
        private array $params = [];

        public function set_param(string $key, mixed $value): void
        {
            $this->params[$key] = $value;
        }

        public function get_param(string $key): mixed
        {
            return $this->params[$key] ?? null;
        }
    }
}

if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response
    {
        public function __construct(public mixed $data = null, public int $status = 200)
        {
        }

        public function get_data(): mixed
        {
            return $this->data;
        }

        public function get_status(): int
        {
            return $this->status;
        }

        public function set_data(mixed $data): void
        {
            $this->data = $data;
        }
    }
}

if (!function_exists('sanitize_textarea_field')) {
    function sanitize_textarea_field(string $str): string
    {
        return trim(strip_tags($str));
    }
}

/**
 * Script-queue stubs, so an enqueue contract (which handles, which screens) can
 * be asserted without WordPress. `$GLOBALS['wpcarve_test_enqueued']` records the
 * calls; `wpcarve_test_reset_enqueued()` clears them between tests.
 */
function wpcarve_test_reset_enqueued(bool $admin = true): void
{
    $GLOBALS['wpcarve_test_enqueued'] = ['scripts' => [], 'media' => 0, 'localized' => []];
    $GLOBALS['wpcarve_test_is_admin'] = $admin;
}

if (!function_exists('is_admin')) {
    function is_admin(): bool
    {
        return (bool)($GLOBALS['wpcarve_test_is_admin'] ?? true);
    }
}

if (!function_exists('wp_enqueue_media')) {
    function wp_enqueue_media(array $args = []): void
    {
        $GLOBALS['wpcarve_test_enqueued']['media'] = ($GLOBALS['wpcarve_test_enqueued']['media'] ?? 0) + 1;
    }
}

if (!function_exists('wp_enqueue_style')) {
    function wp_enqueue_style(string $handle, string $src = '', array $deps = [], string|bool|null $ver = false): void
    {
        $GLOBALS['wpcarve_test_enqueued']['styles'][$handle] = ['src' => $src, 'deps' => $deps, 'ver' => $ver];
    }
}

if (!function_exists('wp_enqueue_script')) {
    function wp_enqueue_script(
        string $handle,
        string $src = '',
        array $deps = [],
        $ver = false,
        $args = []
    ): void {
        $GLOBALS['wpcarve_test_enqueued']['scripts'][$handle] = ['src' => $src, 'deps' => $deps, 'ver' => $ver];
    }
}

if (!function_exists('wp_scripts')) {
    function wp_scripts(): object
    {
        return new class {
            public function query(string $handle): object|false
            {
                if (!isset($GLOBALS['wpcarve_test_enqueued']['scripts'][$handle])) {
                    return false;
                }
                $script = (object)['deps' => []];
                $script->deps = &$GLOBALS['wpcarve_test_enqueued']['scripts'][$handle]['deps'];

                return $script;
            }
        };
    }
}

if (!function_exists('wp_add_inline_script')) {
    function wp_add_inline_script(string $handle, string $data, string $position = 'after'): bool
    {
        return true;
    }
}

if (!function_exists('wp_localize_script')) {
    function wp_localize_script(string $handle, string $name, array $data): bool
    {
        $GLOBALS['wpcarve_test_enqueued']['localized'][$handle] = [$name => $data];

        return true;
    }
}

if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
}

if (!function_exists('wp_unslash')) {
    function wp_unslash(mixed $value): mixed
    {
        return is_string($value) ? stripslashes($value) : $value;
    }
}

if (!function_exists('register_rest_route')) {
    function register_rest_route(string $namespace, string $route, array $args = []): bool
    {
        $GLOBALS['_wpcarve_test_routes'][$namespace . $route] = $args;

        return true;
    }
}

if (!function_exists('get_transient')) {
    function get_transient(string $key): mixed
    {
        $entry = $GLOBALS['_wpcarve_test_transients'][$key] ?? null;
        if ($entry === null || $entry['expires'] <= time()) {
            return false;
        }

        return $entry['value'];
    }
}

if (!function_exists('set_transient')) {
    function set_transient(string $key, mixed $value, int $ttl = 0): bool
    {
        $GLOBALS['_wpcarve_test_transients'][$key] = [
            'value' => $value,
            'expires' => time() + max(1, $ttl),
        ];

        return true;
    }
}

if (!function_exists('wp_oembed_get')) {
    function wp_oembed_get(string $url): string|false
    {
        return '<iframe src="' . $url . '"></iframe>';
    }
}

if (!function_exists('get_posts')) {
    function get_posts(array $args = []): array
    {
        $ids = [];
        foreach ($GLOBALS['_wpcarve_test_posts'] as $id => $post) {
            $type = $args['post_type'] ?? 'any';
            if ($type === 'any' || in_array($post->post_type, (array)$type, true)) {
                $ids[] = $id;
            }
        }
        $per = (int)($args['posts_per_page'] ?? -1);

        return $per > 0 ? array_slice($ids, ($args['paged'] - 1) * $per, $per) : $ids;
    }
}

if (!function_exists('metadata_exists')) {
    function metadata_exists(string $type, int $id, string $key): bool
    {
        $store = $type === 'post' ? '_wpcarve_test_meta' : '_wpcarve_budget_meta';
        return array_key_exists($key, $GLOBALS[$store][$id] ?? []);
    }
}

if (!function_exists('get_comments')) {
    function get_comments(array $args = []): array
    {
        $comments = array_values(array_filter($GLOBALS['_wpcarve_test_comments'], static fn ($comment) => (($args['status'] ?? 'all') === 'all' || $comment->comment_approved === '1')
            && (!isset($args['post_id']) || (int)($comment->comment_post_ID ?? 0) === $args['post_id'])));
        $number = (int)($args['number'] ?? 0);

        return $number > 0 ? array_slice($comments, (int)($args['offset'] ?? 0), $number) : $comments;
    }
}

if (!function_exists('get_post_types')) {
    /**
     * @return array<string, string>
     */
    function get_post_types(): array
    {
        return ['post' => 'post', 'page' => 'page', 'wp_block' => 'wp_block', 'revision' => 'revision'];
    }
}

if (!function_exists('wp_raise_memory_limit')) {
    function wp_raise_memory_limit(string $context = 'admin'): string|bool
    {
        $GLOBALS['_wpcarve_test_memory_raises'][] = $context;

        return false;
    }
}

if (!function_exists('get_comment')) {
    function get_comment(mixed $comment = null): ?object
    {
        return is_object($comment) ? $comment : $GLOBALS['_wpcarve_budget_comment'] ?? null;
    }
}

if (!function_exists('get_comment_meta')) {
    function get_comment_meta(int $id, string $key, bool $single = false): mixed
    {
        return $GLOBALS['_wpcarve_budget_meta'][$id][$key] ?? '';
    }
}

if (!function_exists('update_comment_meta')) {
    function update_comment_meta(int $id, string $key, mixed $value): bool
    {
        $check = apply_filters('update_comment_metadata', null, $id, $key, $value, '');
        if ($check !== null) {
            return (bool)$check;
        }
        $GLOBALS['_wpcarve_budget_meta'][$id][$key] = $value;

        return true;
    }
}

if (!function_exists('delete_comment_meta')) {
    function delete_comment_meta(int $id, string $key): void
    {
        unset($GLOBALS['_wpcarve_budget_meta'][$id][$key]);
    }
}

if (!function_exists('get_temp_dir')) {
    function get_temp_dir(): string
    {
        return rtrim(sys_get_temp_dir(), '/') . '/';
    }
}

if (!function_exists('wp_delete_file')) {
    function wp_delete_file(string $file): void
    {
        @unlink($file);
    }
}
