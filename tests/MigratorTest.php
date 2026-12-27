<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use WpCarve\Migration\Migrator;

#[UsesClass(Migrator::class)]
class MigratorTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['_wpcarve_test_posts'] = [];
        $GLOBALS['_wpcarve_test_meta'] = [];
    }

    public function testMissingPostCannotMigrate(): void
    {
        $analysis = (new Migrator())->analyze(999);

        $this->assertFalse($analysis['can_auto_migrate']);
        $this->assertSame('none', $analysis['source']);
    }

    public function testEmptyContentCannotMigrate(): void
    {
        wpcarve_test_set_post(1, ['post_content' => '   ']);

        $analysis = (new Migrator())->analyze(1);

        $this->assertFalse($analysis['can_auto_migrate']);
        $this->assertSame('none', $analysis['source']);
    }

    public function testBlockEditorContentIsSkipped(): void
    {
        wpcarve_test_set_post(2, ['post_content' => "<!-- wp:paragraph -->\n<p>Hi</p>\n<!-- /wp:paragraph -->"]);

        $analysis = (new Migrator())->analyze(2);

        $this->assertFalse($analysis['can_auto_migrate']);
        $this->assertSame('blocks', $analysis['source']);
    }

    public function testForeignShortcodeIsSkipped(): void
    {
        wpcarve_test_set_post(3, ['post_content' => 'Before [gallery ids="1,2"] after']);

        $analysis = (new Migrator())->analyze(3);

        $this->assertFalse($analysis['can_auto_migrate']);
        $this->assertSame('shortcodes', $analysis['source']);
    }

    public function testOwnCarveShortcodeIsNotComplex(): void
    {
        wpcarve_test_set_post(4, ['post_content' => "# Heading\n\n[carve]more[/carve]"]);

        $migrator = new Migrator();
        $analysis = $migrator->analyze(4);

        $this->assertSame('markdown', $analysis['source']);
        $this->assertTrue($analysis['can_auto_migrate']);
        $migrator->migrate(4);
        $this->assertStringContainsString('[carve]more[/carve]', (string)get_post(4)->post_content);
    }

    public function testMarkdownIsDetected(): void
    {
        wpcarve_test_set_post(5, ['post_content' => "# Heading\n\n- a\n- b\n\n**bold**"]);

        $analysis = (new Migrator())->analyze(5);

        $this->assertSame('markdown', $analysis['source']);
        $this->assertTrue($analysis['can_auto_migrate']);
        $this->assertSame('OK', $analysis['reason']);
        $this->assertSame([], $analysis['report']['diagnostics']);
    }

    public function testMarkdownPostCanMigrateWithTheImporter(): void
    {
        wpcarve_test_set_post(15, ['post_content' => "# Heading\n\n- a\n- b\n\n**bold**"]);

        $migrator = new Migrator();
        $analysis = $migrator->analyze(15);

        $this->assertSame('markdown', $analysis['source']);
        $this->assertTrue($analysis['can_auto_migrate']);
        $this->assertSame('OK', $analysis['reason']);
        $this->assertNotNull($migrator->migrate(15, true));
    }

    public function testACarveDocumentIsNeverMigrated(): void
    {
        $source = "| a | < |\n| b | c |\n| ^ | d |\n";
        wpcarve_test_set_post(17, ['post_content' => $source]);
        update_post_meta(17, '_wpcarve_enabled', 1);

        $migrator = new Migrator();
        $analysis = $migrator->analyze(17);

        $this->assertFalse($analysis['can_auto_migrate']);
        $this->assertSame('carve', $analysis['source']);
        $this->assertNull($migrator->migrate(17));
        $this->assertNull($migrator->migrate(17, true));
        $this->assertSame($source, get_post(17)->post_content);
    }

    public function testAnEarlierAnalysisDoesNotOverwriteAPostThatBecameCarve(): void
    {
        wpcarve_test_set_post(19, ['post_content' => '<p>Text</p>']);
        $migrator = new Migrator();
        $migrator->analyze(19);
        wpcarve_test_set_post(19, ['post_content' => '*Carve*']);
        update_post_meta(19, '_wpcarve_enabled', 1);

        $this->assertNull($migrator->migrate(19, true));
        $this->assertSame('*Carve*', get_post(19)->post_content);
    }

    public function testAFailedSaveDoesNotSwitchThePostToCarve(): void
    {
        wpcarve_test_set_post(18, ['post_content' => '<p>Text</p>']);
        $GLOBALS['_wpcarve_test_update_fails'] = true;

        try {
            $this->assertNull((new Migrator())->migrate(18, true));
        } finally {
            unset($GLOBALS['_wpcarve_test_update_fails']);
        }
        $this->assertSame('', get_post_meta(18, '_wpcarve_enabled', true));
        $this->assertSame('', get_post_meta(18, '_wpcarve_import_report', true));
    }

    public function testHtmlMigrationUsesTheZeroTwoImporter(): void
    {
        wpcarve_test_set_post(16, ['post_content' => '<p>Just a <em>paragraph</em>.</p>']);

        $this->assertNotNull((new Migrator())->migrate(16, true));
        $this->assertSame("Just a /paragraph/.\n", get_post(16)->post_content);
    }

    public function testHtmlIsDetected(): void
    {
        wpcarve_test_set_post(6, ['post_content' => '<p>Just a <strong>paragraph</strong>.</p>']);

        $analysis = (new Migrator())->analyze(6);

        $this->assertSame('html', $analysis['source']);
    }

    public function testMigrateConvertsAndFlagsPost(): void
    {
        wpcarve_test_set_post(7, ['post_content' => "# Heading\n\nsome **text**"]);

        $len = (new Migrator())->migrate(7, true);

        $this->assertNotNull($len);
        $this->assertGreaterThan(0, $len);
        $this->assertSame(1, $GLOBALS['_wpcarve_test_meta'][7]['_wpcarve_enabled']);
        $report = json_decode(stripslashes($GLOBALS['_wpcarve_test_meta'][7]['_wpcarve_import_report']), true);
        $this->assertSame(2, $report['schemaVersion']);
    }

    public function testMigrateTurnsAGitHubAlertIntoAnAdmonition(): void
    {
        wpcarve_test_set_post(8, ['post_content' => "# Heading\n\n> [!NOTE]\n> Read **this** first.\n"]);

        (new Migrator())->migrate(8, true);

        $this->assertStringContainsString("::: note\nRead *this* first.\n:::", get_post(8)->post_content);
    }

    public function testMigrateReadsNoDjotCarrier(): void
    {
        wpcarve_test_set_post(9, ['post_content' => '<p>See <span data-djot-ref="n1">x</span>.</p>']);

        (new Migrator())->migrate(9, true);

        $this->assertStringContainsString('{data-djot-ref=n1}', get_post(9)->post_content);
    }

    public function testMigrateReturnsNullForBlockPostWithoutForce(): void
    {
        wpcarve_test_set_post(8, ['post_content' => '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->']);

        $this->assertNull((new Migrator())->migrate(8));
    }
}
