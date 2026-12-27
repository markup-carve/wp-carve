<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use WP_REST_Request;
use WpCarve\Converter;
use WpCarve\Rest\RenderController;
use WpCarve\Settings;

/**
 * `/carve/v1/preview-comment` runs the full render pipeline for an
 * unauthenticated caller, so every content setting that is off has to be off
 * here too. The mentions switch is the one worth pinning: it reaches a public
 * surface, and the renderer auto-registers mentions unless something says no.
 */
#[UsesClass(RenderController::class)]
#[UsesClass(Converter::class)]
class CommentPreviewMentionsTest extends TestCase
{
    /**
     * @param array<string, mixed> $settings
     * @param string $carve
     */
    private function previewAnonymously(array $settings, string $carve): string
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['enable_comments' => true] + $settings;
        $GLOBALS['_wpcarve_test_current_user'] = 0;
        $GLOBALS['_wpcarve_test_transients'] = [];

        $request = new WP_REST_Request();
        $request->set_param('carve', $carve);
        $response = (new RenderController(new Converter(Settings::all())))->previewComment($request);

        $this->assertSame(200, $response->get_status());
        $data = $response->get_data();

        return (string)$data['html'];
    }

    public function testThePublicPreviewHonorsMentionsBeingOff(): void
    {
        $html = $this->previewAnonymously([], 'Hello @alice and #topic here.');

        $this->assertStringNotContainsString('class="mention"', $html);
        $this->assertStringNotContainsString('class="tag"', $html);
        $this->assertStringContainsString('@alice', $html);
        $this->assertStringContainsString('#topic', $html);
    }

    public function testThePreviewKeepsTheAuthoredSource(): void
    {
        (new RenderController(new Converter([])))->routes();
        $carve = $GLOBALS['_wpcarve_test_routes']['carve/v1/preview-comment']['args']['carve'];
        $this->assertArrayNotHasKey('sanitize_callback', $carve);

        $this->assertStringContainsString('&lt;em&gt;Hello&lt;/em&gt;', $this->previewAnonymously([], "```html\n<em>Hello</em>\n```"));
        $this->assertStringContainsString('/a%20b', $this->previewAnonymously([], '[tea](https://example.test/a%20b)'));
    }

    public function testALongPreviewIsCutBetweenCharacters(): void
    {
        $html = $this->previewAnonymously([], str_repeat('a', 19999) . '😃');

        $this->assertStringNotContainsString("\u{FFFD}", $html);
        $this->assertStringContainsString('aaa</p>', $html);
    }

    public function testThePublicPreviewStillMarksUpMentionsWhenOn(): void
    {
        $html = $this->previewAnonymously(['mentions_enabled' => true], 'Hello @alice and #topic here.');

        $this->assertStringContainsString('class="mention"', $html);
        // 0.2 (C2-H-163, the `comment` profile table): `tag` is outside the
        // comment profile and degrades to its text.
        $this->assertStringContainsString('#topic', $html);
        $this->assertStringNotContainsString('class="tag"', $html);
    }
}
