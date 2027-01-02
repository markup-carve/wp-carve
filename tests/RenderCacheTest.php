<?php

declare(strict_types=1);

namespace WpCarve\Test;

use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WpCarve\Converter;
use WpCarve\Meta\RenderCache;
use WpCarve\Settings;

/**
 * The render cache must invalidate not only on a plugin/engine upgrade but on
 * any change to a render-affecting setting - otherwise a settings change (new
 * TOC, a different smart-quotes locale, a torchlight theme) would leave every
 * already-saved post serving its stale cached HTML.
 */
class RenderCacheTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['_wpcarve_test_options'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['_wpcarve_test_options'], $GLOBALS['_wpcarve_test_meta']);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function setSettings(array $settings): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = $settings;
    }

    public function testSignatureIsStableForUnchangedSettings(): void
    {
        $this->setSettings(['torchlight_theme' => 'github-light']);
        $first = Settings::renderSignature();
        $second = Settings::renderSignature();

        $this->assertSame($first, $second);
    }

    public function testRenderAffectingSettingChangesTheSignature(): void
    {
        $this->setSettings(['torchlight_theme' => 'github-light']);
        $before = Settings::renderSignature();

        $this->setSettings(['torchlight_theme' => 'github-dark']);
        $after = Settings::renderSignature();

        $this->assertNotSame($before, $after);
    }

    public function testSurfaceOnlySettingDoesNotChangeTheSignature(): void
    {
        $this->setSettings(['live_preview' => true, 'paste_ingest' => true]);
        $before = Settings::renderSignature();

        // Surface/editor-only toggles must not bust the render cache.
        $this->setSettings(['live_preview' => false, 'paste_ingest' => false]);
        $after = Settings::renderSignature();

        $this->assertSame($before, $after);
    }

    /**
     * 0.2 has no LIB_VERSION constant; the engine version is the installed
     * package version and its source reference, read here independently.
     */
    private static function engineVersion(): string
    {
        return InstalledVersions::getPrettyVersion('markup-carve/carve-php') . '@' . InstalledVersions::getReference('markup-carve/carve-php');
    }

    public function testReadReturnsCachedHtmlWhenSignatureMatches(): void
    {
        $postId = 42;
        update_post_meta($postId, '_wpcarve_html', '<p>cached</p>');
        update_post_meta($postId, '_wpcarve_html_version', RenderCache::composeSignature(WPCARVE_VERSION, self::engineVersion(), Settings::renderSignature()));
        update_post_meta($postId, '_wpcarve_html_safe', '1');

        $this->assertSame('<p>cached</p>', RenderCache::read($postId, true));
    }

    public function testAPreviewDoesNotReadTheCache(): void
    {
        update_post_meta(42, '_wpcarve_html', '<p>published</p>');
        update_post_meta(42, '_wpcarve_html_version', RenderCache::composeSignature(WPCARVE_VERSION, self::engineVersion(), Settings::renderSignature()));
        update_post_meta(42, '_wpcarve_html_safe', '1');
        $GLOBALS['_wpcarve_test_is_preview'] = true;

        try {
            $this->assertNull(RenderCache::read(42, true));
        } finally {
            unset($GLOBALS['_wpcarve_test_is_preview']);
        }
    }

    public function testTheShortcodeSettingInvalidatesTheCache(): void
    {
        $this->setSettings(['enable_shortcode' => true]);
        $before = Settings::renderSignature();
        $this->setSettings(['enable_shortcode' => false]);

        $this->assertNotSame($before, Settings::renderSignature());
    }

    public function testASaveOverTheProfileLimitDropsTheCache(): void
    {
        $settings = ['post_profile' => 'minimal'];
        $this->setSettings($settings);
        wpcarve_test_set_post(43, ['post_content' => str_repeat('a', 10001)]);
        update_post_meta(43, '_wpcarve_enabled', 1);
        update_post_meta(43, '_wpcarve_html', '<p>old</p>');

        (new RenderCache(new Converter($settings)))->onSave(43, get_post(43));

        $this->assertSame('', get_post_meta(43, '_wpcarve_html', true));
    }

    public function testASaveWithTheCacheOffDropsTheOldHtml(): void
    {
        wpcarve_test_reset_hooks();
        $settings = ['render_cache' => false];
        $this->setSettings($settings);
        wpcarve_test_set_post(44, ['post_content' => 'New text']);
        update_post_meta(44, '_wpcarve_enabled', 1);
        update_post_meta(44, '_wpcarve_html', '<p>Old text</p>');

        (new RenderCache(new Converter($settings)))->register();
        do_action('save_post', 44, get_post(44));

        $this->assertSame('', get_post_meta(44, '_wpcarve_html', true));
        wpcarve_test_reset_hooks();
    }

    public function testReadInvalidatesWhenARenderSettingChanged(): void
    {
        $postId = 42;
        update_post_meta($postId, '_wpcarve_html', '<p>cached</p>');
        // Cached under the current signature...
        update_post_meta($postId, '_wpcarve_html_version', RenderCache::composeSignature(WPCARVE_VERSION, self::engineVersion(), Settings::renderSignature()));
        update_post_meta($postId, '_wpcarve_html_safe', '1');

        // ...then a render-affecting setting changes: the stored HTML is stale.
        $this->setSettings(['smart_quotes' => true, 'smart_quotes_locale' => 'de']);

        $this->assertNull(RenderCache::read($postId, true));
    }

    public function testReadInvalidatesOnSafeModeMismatch(): void
    {
        $postId = 42;
        update_post_meta($postId, '_wpcarve_html', '<p>cached</p>');
        update_post_meta($postId, '_wpcarve_html_version', RenderCache::composeSignature(WPCARVE_VERSION, self::engineVersion(), Settings::renderSignature()));
        update_post_meta($postId, '_wpcarve_html_safe', '0');

        // Rendered unsafe, now an unsafe render is expected to differ from safe.
        $this->assertNull(RenderCache::read($postId, true));
    }

    /**
     * The fingerprint must carry the engine version, not just the plugin's.
     * composer.json requires carve-php on a caret range, so the engine can move
     * from 0.1.9 to 0.1.10 under an unchanged plugin version; a rendering change
     * in that move would otherwise keep serving HTML the old engine produced.
     */
    public function testSignatureCarriesTheEngineVersion(): void
    {
        $method = new ReflectionMethod(RenderCache::class, 'signature');

        $this->assertSame(
            RenderCache::composeSignature(WPCARVE_VERSION, self::engineVersion(), Settings::renderSignature()),
            $method->invoke(null),
        );
    }

    /**
     * Pins the property rather than the spelling: the engine version is varied
     * as an argument, so this cannot pass by reading the same constant the code
     * under test reads.
     */
    public function testComposedSignatureChangesWithTheEngineVersion(): void
    {
        $this->assertNotSame(
            RenderCache::composeSignature('0.1.0', '0.1.9', 'settings-hash'),
            RenderCache::composeSignature('0.1.0', '0.1.10', 'settings-hash'),
        );
    }
}
