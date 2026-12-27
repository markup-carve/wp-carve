<?php

declare(strict_types=1);

// phpcs:disable -- WordPress function stubs, namespaced so no other test sees them.

namespace WpCarve\Admin {
    function wp_nonce_url(string $url): string
    {
        return $url;
    }

    function admin_url(string $path): string
    {
        return $path;
    }

    function wp_kses_post(string $html): string
    {
        return $html;
    }
}

namespace WpCarve\Test {

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use WpCarve\Admin\PostEditor;
use WpCarve\Converter;
use WpCarve\Settings;

/**
 * Every template of the Carve Document toolbar, rendered by the engine.
 */
class EditorToolbarTest extends TestCase
{
    /**
     * Buttons and menu entries whose markup the script builds.
     *
     * @var list<string>
     */
    private const SCRIPTED = ['Link', 'Image', 'Media embed', 'Footnote', 'Inline math', 'Citation'];

    /**
     * @var array<string, string>
     */
    private const EXPECTED = [
        'Heading 2' => '<h2 id="text">text</h2>',
        'Strong' => '<strong>text</strong>',
        'Emphasis' => '<em>text</em>',
        'Underline' => '<u>text</u>',
        'Inline code' => '<code>text</code>',
        'Blockquote' => '<blockquote><p>text</p></blockquote>',
        'Bullet list' => '<ul>',
        'Ordered list' => '<ol>',
        'Task list' => '<ul class="task-list">',
        'Code block' => '<pre><code>',
        'Table' => '<th scope="col">Heading</th>',
        'Admonition' => '<aside class="admonition note"',
        'Disclosure' => '<summary>Summary</summary>',
        'Divider' => '<hr>',
        'Definition list' => '<dt>Term</dt>',
    ];

    protected function tearDown(): void
    {
        unset($_GET['post']);
        $GLOBALS['_wpcarve_test_options'] = [];
    }

    public function testEachTemplateRendersAsItsLabel(): void
    {
        $seen = [];
        $converter = new Converter(Settings::defaults());
        foreach ($this->templates() as $label => $source) {
            if (in_array($label, self::SCRIPTED, true)) {
                continue;
            }
            $this->assertArrayHasKey($label, self::EXPECTED);
            $this->assertStringContainsString(self::EXPECTED[$label], $converter->toHtml($source), $label);
            $seen[] = $label;
        }
        $this->assertSame([], array_diff(array_keys(self::EXPECTED), $seen));
    }

    /**
     * @return array<string, string>
     */
    private function templates(): array
    {
        wpcarve_test_set_post(981, ['post_content' => 'text']);
        update_post_meta(981, '_wpcarve_enabled', 1);
        $_GET['post'] = '981';
        ob_start();
        try {
            (new PostEditor(new Converter([])))->documentHeader(get_post(981));
        } finally {
            $html = (string)ob_get_clean();
        }

        $document = new DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8">' . $html, LIBXML_NOERROR);
        $xpath = new DOMXPath($document);
        $templates = [];
        foreach ($xpath->query('//button[@data-wpcarve-action]') ?: [] as $button) {
            $insert = $button->getAttribute('data-wpcarve-insert');
            $block = $button->getAttribute('data-wpcarve-action') === 'block';
            $templates[$button->getAttribute('title')] = $insert . $button->getAttribute('data-wpcarve-open')
                . ($block ? '' : 'text') . $button->getAttribute('data-wpcarve-close');
        }
        foreach ($xpath->query('//option[@value != ""]') ?: [] as $option) {
            $templates[$option->textContent] = $option->getAttribute('value');
        }

        return $templates;
    }
}

}
