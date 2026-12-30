<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\DataProvider;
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

    /**
     * @param string $content
     * @param string $expected
     */
    #[DataProvider('shortcodeRegions')]
    public function testTheSourceInACarveShortcodeStaysAsWritten(string $content, string $expected): void
    {
        wpcarve_test_set_post(30, ['post_content' => $content]);

        $migrator = new Migrator();
        $this->assertTrue($migrator->analyze(30)['can_auto_migrate']);
        $migrator->migrate(30);

        $this->assertSame($expected, get_post(30)->post_content);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function shortcodeRegions(): iterable
    {
        yield 'inline in Markdown' => [
            "# T\n\nA [carve]*b* /c/[/carve] and [carve]`d`[/carve] **e**\n",
            "= T\n\nA [carve]*b* /c/[/carve] and [carve]`d`[/carve] *e*\n",
        ];

        yield 'inline in HTML' => ['<p>A [carve]*b* a_b[/carve] <b>c</b></p>', "A [carve]*b* a_b[/carve] *c*\n"];
        yield 'blocks in Markdown' => [
            "# T\n\n[carve]\n= Sub\n\nA *b*\n\n- c\n[/carve]\n\n**e**\n",
            "= T\n\n[carve]\n\n= Sub\n\nA *b*\n\n- c\n\n[/carve]\n\n*e*\n",
        ];

        yield 'blocks between lines of a paragraph' => [
            "# T\n\nbefore\n[carve]\n- a\n- b\n[/carve]\nafter\n",
            "= T\n\nbefore\n\n[carve]\n\n- a\n- b\n\n[/carve]\n\nafter\n",
        ];

        yield 'blocks after an HTML line break' => [
            "<p>before<br>[carve]\n- a\n- b\n[/carve]<br>after</p>",
            "before\n\n[carve]\n\n- a\n- b\n\n[/carve]\n\nafter\n",
        ];

        yield 'blocks in a quote' => [
            "# T\n\n> [carve]= Sub[/carve]\n>\n> more\n",
            "= T\n\n> [carve]\n>\n> = Sub\n>\n> [/carve]\n>\n> more\n",
        ];

        yield 'blocks in a list item' => ['<ul><li>[carve]= Sub[/carve]</li></ul>', "- [carve]\n\n  = Sub\n\n  [/carve]\n"];
        yield 'lines that repeat their quote marker' => [
            "# T\n\n> [carve]\n> - a\n> - b\n> [/carve]\n",
            "= T\n\n> [carve]\n>\n> - a\n> - b\n>\n> [/carve]\n",
        ];

        yield 'a later slash that would close emphasis' => ["# T\n\n[carve]*b*[/carve] and/ or\n", "= T\n\n[carve]*b*[/carve] and/ or\n"];
        yield 'attributes and CRLF' => ["<p>[carve id=\"a\"]\r\n*b*\r\n\r\nc\r\n[/carve]</p>", "[carve id=\"a\"]\n\n*b*\n\nc\n\n[/carve]\n"];
        yield 'tags in a code sample' => ["<p>[carve]\n```\n<p>x</p>\n```\n[/carve]</p>", "[carve]\n\n```\n<p>x</p>\n```\n\n[/carve]\n"];
        yield 'Carve lists do not make an HTML post Markdown' => ["Text <b>x</b>\n[carve]\n- a\n[/carve]", "Text *x*\n\n[carve]\n\n- a\n\n[/carve]\n"];
        yield 'a word like the placeholder' => ['<p>wpcarveregion0z [carve]*b*[/carve]</p>', "wpcarveregion0z [carve]*b*[/carve]\n"];
    }

    public function testAShortcodeWithoutRoomForItsSourceNeedsReview(): void
    {
        wpcarve_test_set_post(31, ['post_content' => "<table><tr><td>[carve]\n- a\n- b\n[/carve]</td></tr></table>"]);

        $migrator = new Migrator();
        $analysis = $migrator->analyze(31);

        $this->assertFalse($analysis['can_auto_migrate']);
        $this->assertContains('carve-shortcode-rewritten', array_column($analysis['report']['diagnostics'], 'code'));
        $this->assertNull($migrator->migrate(31));
        $this->assertNotNull($migrator->migrate(31, true));
        $this->assertStringNotContainsString('wpcarveregion', get_post(31)->post_content);
    }

    public function testMarkdownLinksAndTasksAreNoShortcodes(): void
    {
        wpcarve_test_set_post(32, ['post_content' => "# T\n\n- [x] See [docs](https://example.test) and [the guide][g].\n\n[g]: https://example.test/g\n"]);
        wpcarve_test_set_post(33, ['post_content' => "# T\n\n[gallery/]\n"]);

        $this->assertSame('markdown', (new Migrator())->analyze(32)['source']);
        $this->assertSame('shortcodes', (new Migrator())->analyze(33)['source']);
    }

    public function testAClassicPostKeepsItsParagraphs(): void
    {
        wpcarve_test_reset_hooks();
        add_filter('the_content', 'wpautop');
        $GLOBALS['_wpcarve_test_wpautop'] = static fn (string $text): string => '<p>' . str_replace(["\n\n", "\n"], ['</p><p>', '<br />'], $text) . '</p>';
        wpcarve_test_set_post(34, ['post_content' => "One <b>x</b>.\n\nTwo.\nThree."]);

        try {
            (new Migrator())->migrate(34);
        } finally {
            unset($GLOBALS['_wpcarve_test_wpautop']);
            wpcarve_test_reset_hooks();
        }

        $this->assertSame("One *x*.\n\nTwo.\\\nThree.\n", get_post(34)->post_content);
    }

    /**
     * @param string $content
     */
    #[DataProvider('regionsToReview')]
    public function testAPostThatWouldChangeNeedsReview(string $content): void
    {
        $GLOBALS['shortcode_tags'] = ['gallery' => 'strlen', 'carve' => 'strlen'];
        wpcarve_test_set_post(35, ['post_content' => $content]);

        try {
            $this->assertFalse((new Migrator())->analyze(35)['can_auto_migrate']);
        } finally {
            unset($GLOBALS['shortcode_tags']);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function regionsToReview(): iterable
    {
        yield 'a pipe in a table cell' => ['<table><tr><td>[carve]a|b[/carve]</td></tr></table>'];
        yield 'a registered shortcode that looks like a link' => ["# T\n\n[gallery ids=\"1,2\"](2025)"];
    }

    public function testAPostWithReferenceLinksIsMarkdown(): void
    {
        wpcarve_test_set_post(36, ['post_content' => "See [one][phone].\n\n[phone]: https://example.com\n"]);
        (new Migrator())->migrate(36);

        $this->assertStringContainsString('https://example.com', get_post(36)->post_content);
        $this->assertStringNotContainsString('\\[', get_post(36)->post_content);
    }

    public function testAVeryLongShortcodeKeepsThePost(): void
    {
        $source = str_repeat('long text ', 100000);
        wpcarve_test_set_post(37, ['post_content' => "<p>[carve]{$source}[/carve] Bye!</p>"]);
        (new Migrator())->migrate(37);

        $this->assertSame('[carve]' . trim($source) . "[/carve] Bye!\n", get_post(37)->post_content);
    }
}
