<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class UninstallTest extends TestCase
{
    /**
     * @return list<string> What the uninstall removed, in order.
     */
    private function uninstall(bool $multisite): array
    {
        eval('
            function is_multisite(): bool { return $GLOBALS["multisite"]; }
            function get_sites(array $args): array {
                $sites = range(1, 120);

                return array_slice($sites, 0, ($args["number"] ?? 100) ?: null);
            }
            function switch_to_blog(int $id): void { $GLOBALS["wpdb"]->use($id); }
            function restore_current_blog(): void { $GLOBALS["wpdb"]->use(1); }
            function delete_option(string $name): void { $GLOBALS["wpdb"]->removed[] = $GLOBALS["wpdb"]->prefix . $name; }
        ');
        $GLOBALS['multisite'] = $multisite;
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';

            public string $postmeta = 'wp_postmeta';

            public string $commentmeta = 'wp_commentmeta';

            /**
             * @var list<string>
             */
            public array $removed = [];

            public function use(int $site): void
            {
                $this->prefix = $site === 1 ? 'wp_' : 'wp_' . $site . '_';
                $this->postmeta = $this->prefix . 'postmeta';
                $this->commentmeta = $this->prefix . 'commentmeta';
            }

            public function query(string $sql): void
            {
                $this->removed[] = explode(' ', $sql)[2];
            }
        };
        define('WP_UNINSTALL_PLUGIN', 'carve-markup/carve-markup.php');
        require __DIR__ . '/../uninstall.php';

        return $GLOBALS['wpdb']->removed;
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testASingleSiteIsCleaned(): void
    {
        $this->assertSame(['wp_wpcarve_settings', 'wp_wpcarve_syntax_02_since', 'wp_postmeta', 'wp_commentmeta'], $this->uninstall(false));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEverySiteOfANetworkIsCleaned(): void
    {
        $removed = $this->uninstall(true);

        $this->assertCount(480, $removed);
        $this->assertSame(['wp_120_wpcarve_settings', 'wp_120_wpcarve_syntax_02_since', 'wp_120_postmeta', 'wp_120_commentmeta'], array_slice($removed, -4));
        $this->assertSame('wp_', $GLOBALS['wpdb']->prefix);
    }

    public function testTheRecordsOfCopiedDescriptionsAreRemoved(): void
    {
        $uninstall = (string)file_get_contents(__DIR__ . '/../uninstall.php');
        $this->assertStringContainsString("'_wpcarve_yoast_description'", $uninstall);
        $this->assertStringContainsString("'_wpcarve_aioseo_description'", $uninstall);
    }
}
