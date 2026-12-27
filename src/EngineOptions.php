<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

use Closure;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\Name;
use MarkupCarve\Carve\Option\HeadingIds;
use MarkupCarve\Carve\Option\Includes;
use MarkupCarve\Carve\Option\OptionDefault;
use MarkupCarve\Carve\Option\Renderers;
use MarkupCarve\Carve\Option\RenderMode;
use MarkupCarve\Carve\Option\RenderProfile;
use MarkupCarve\Carve\Option\Social;
use MarkupCarve\Carve\Option\SoftBreak;
use MarkupCarve\Carve\Option\StandardRenderer;
use MarkupCarve\Carve\Options;
use UnexpectedValueException;

/**
 * Validates WordPress's dynamic settings at the typed engine boundary.
 */
final class EngineOptions
{
    /**
     * @param array<string, mixed> $values
     */
    public function __construct(private array $values)
    {
    }

    public function parse(?Includes $includes = null): Options
    {
        return new Options(
            extensions: $this->extensions(),
            headingIds: isset($this->values['headingIds'])
                ? HeadingIds::from((string)$this->values['headingIds'])
                : OptionDefault::Unset,
            includes: $includes,
        );
    }

    public function render(?Includes $includes = null): Options
    {
        $social = $this->values['social'] ?? null;
        $renderers = [];
        foreach ($this->values['renderers'] ?? [] as $name => $mode) {
            if ($mode !== 'standard') {
                throw new UnexpectedValueException('Invalid extension renderer');
            }
            $renderers[$name] = new StandardRenderer();
        }
        $codeBlockRenderer = $this->values['codeBlockRenderer'] ?? null;
        if ($codeBlockRenderer !== null && !$codeBlockRenderer instanceof Closure) {
            throw new UnexpectedValueException('Invalid code block renderer');
        }

        return new Options(
            extensions: $this->extensions(),
            profile: RenderProfile::from((string)($this->values['profile'] ?? 'article')),
            rawHtml: (bool)($this->values['rawHtml'] ?? false),
            sections: (bool)($this->values['sections'] ?? false),
            smartTypography: (bool)($this->values['smartTypography'] ?? true),
            softBreak: SoftBreak::from((string)($this->values['softBreak'] ?? 'newline')),
            mode: RenderMode::from((string)($this->values['mode'] ?? 'interactive')),
            headingShift: (int)($this->values['headingShift'] ?? 0),
            idPrefix: (string)($this->values['idPrefix'] ?? ''),
            social: is_array($social) ? new Social(
                mentionUrl: isset($social['mentionUrl']) ? (string)$social['mentionUrl'] : null,
                tagUrl: isset($social['tagUrl']) ? (string)$social['tagUrl'] : null,
            ) : null,
            renderers: new Renderers($renderers),
            codeBlockRenderer: $codeBlockRenderer,
            includes: $includes,
        );
    }

    /**
     * @throws \UnexpectedValueException
     *
     * @return list<\MarkupCarve\Carve\Extension\ExtensionDefinition|\MarkupCarve\Carve\Extension\ExtensionProvider|\MarkupCarve\Carve\Extension\Name>
     */
    private function extensions(): array
    {
        $extensions = $this->values['extensions'] ?? [];
        if (!is_array($extensions)) {
            throw new UnexpectedValueException('Invalid extensions');
        }
        foreach ($extensions as $extension) {
            if (!$extension instanceof ExtensionDefinition && !$extension instanceof ExtensionProvider && !$extension instanceof Name) {
                throw new UnexpectedValueException('Invalid extension registration');
            }
        }

        return array_values($extensions);
    }
}
