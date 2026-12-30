<?php

declare(strict_types=1);

namespace WpCarve\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use WpCarve\CLI\LintCommand;
use WpCarve\Converter;
use WpCarve\LintRules;
use WpCarve\Settings;

#[UsesClass(LintRules::class)]
#[UsesClass(LintCommand::class)]
#[UsesClass(Converter::class)]
#[UsesClass(Settings::class)]
class LintRulesTest extends TestCase
{
    private const MIXED_HEADINGS = "# One\n\n== Two\n";

    protected function tearDown(): void
    {
        unset($GLOBALS['_wpcarve_test_options'][Settings::OPTION]);
        wpcarve_test_reset_hooks();
    }

    /**
     * @return array<string, array{0: string, 1: array<string, string>, 2: array<int, string>}>
     */
    public static function parseCases(): array
    {
        return [
            'colon' => ["heading-marker-mixed: on\nbare-html-tag: off", ['heading-marker-mixed' => 'on', 'bare-html-tag' => 'off'], []],
            'bare id means on' => ['plus-attach', ['plus-attach' => 'on'], []],
            'space and case' => ['plus-attach   OFF', ['plus-attach' => 'off'], []],
            'comments and blanks' => ["# style\n\n  table-column-arity: on  \n", ['table-column-arity' => 'on'], []],
            'later line wins' => ["plus-attach: on\nplus-attach: off", ['plus-attach' => 'off'], []],
            'namespaced id' => ['a11y/image-alt: off', ['a11y/image-alt' => 'off'], []],
            'unknown rule' => ['no-such-rule: on', [], ['no-such-rule: on']],
            'bad state' => ['plus-attach: maybe', [], ['plus-attach: maybe']],
            'non-ascii comment stays a comment' => ["# ✅ heading-marker-mixed: on", [], []],
            'platform rule needs platforms' => ['platform-issue-reference: on', [], ['platform-issue-reference: on']],
            'void rule' => ['table-row-without-closing-pipe: on', [], ['table-row-without-closing-pipe: on']],
            'windows newlines' => ["plus-attach: on\r\nbare-html-tag: off", ['plus-attach' => 'on', 'bare-html-tag' => 'off'], []],
        ];
    }

    /**
     * @param array<string, string> $rules
     * @param array<int, string> $invalid
     */
    #[DataProvider('parseCases')]
    public function testParse(string $text, array $rules, array $invalid): void
    {
        $this->assertSame(['rules' => $rules, 'invalid' => $invalid], LintRules::parse($text));
    }

    public function testStyleRuleIsOffByDefault(): void
    {
        $this->assertNotContains('heading-marker-mixed', $this->rules((new Converter([]))->lint(self::MIXED_HEADINGS)));
    }

    public function testSettingTurnsAStyleRuleOn(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['lint_rules' => "heading-marker-mixed: on\n"];

        $this->assertContains('heading-marker-mixed', $this->rules((new Converter([]))->lint(self::MIXED_HEADINGS)));
    }

    public function testSettingTurnsADefaultRuleOff(): void
    {
        $source = "Text <b>x</b> here.\n";
        $this->assertContains('bare-html-tag', $this->rules((new Converter([]))->lint($source)));

        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['lint_rules' => 'bare-html-tag: off'];
        $this->assertNotContains('bare-html-tag', $this->rules((new Converter([]))->lint($source)));
    }

    public function testConverterSettingsCarryLintRules(): void
    {
        $converter = new Converter(['lint_rules' => 'heading-marker-mixed: on']);

        $this->assertContains('heading-marker-mixed', $this->rules($converter->lint(self::MIXED_HEADINGS)));
    }

    public function testFilterAdjustsRulesAndDropsUnknownIds(): void
    {
        add_filter(LintRules::FILTER, static fn (array $rules): array => $rules + ['heading-marker-mixed' => true, 'no-such-rule' => 'on']);

        $this->assertSame(['heading-marker-mixed' => 'on'], LintRules::configured());
        $this->assertContains('heading-marker-mixed', $this->rules((new Converter([]))->lint(self::MIXED_HEADINGS)));
    }

    public function testExplicitRulesReplaceTheSetting(): void
    {
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['lint_rules' => "heading-marker-mixed: on\n"];

        $findings = LintCommand::engineFindings(new Converter([]), [self::MIXED_HEADINGS], ['heading-marker-mixed' => 'off'])['findings'];
        $this->assertSame([], $findings);
    }

    public function testTheClosingShortcodeTagIsNoUnclosedEmphasis(): void
    {
        $findings = (new Converter([]))->lint("🌳 [carve]a[/carve]\n\nb [carve]c[/carve] and /d e\n");
        $this->assertSame([[3, 'unclosed-inline-emphasis']], array_map(static fn ($f): array => [$f->line, $f->rule], $findings));
    }

    public function testRulesOptionReadsACommaList(): void
    {
        $this->assertSame(
            ['heading-marker-mixed' => 'on', 'bare-html-tag' => 'off'],
            LintCommand::rulesOption('heading-marker-mixed:on,bare-html-tag:off'),
        );
    }

    public function testLintRulesDoNotChangeTheRenderSignature(): void
    {
        $before = Settings::renderSignature();
        $GLOBALS['_wpcarve_test_options'][Settings::OPTION] = ['lint_rules' => 'plus-attach: on'];

        $this->assertSame($before, Settings::renderSignature());
    }

    /**
     * @param array<int, \WpCarve\LintFinding> $findings
     *
     * @return array<int, string>
     */
    private function rules(array $findings): array
    {
        return array_map(static fn ($finding): string => $finding->rule, $findings);
    }
}
