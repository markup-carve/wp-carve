<?php

declare(strict_types=1);

namespace WpCarve\Extension;

if (!defined('ABSPATH')) {
    exit;
}

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Extension\Claim;
use MarkupCarve\Carve\Extension\ClosureTransform;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\FenceExtension;
use MarkupCarve\Carve\Extension\Matcher;
use MarkupCarve\Carve\Extension\Output\Raw;
use MarkupCarve\Carve\Extension\RenderHost;
use WpCarve\Converter;

/**
 * Diagram fences (```mermaid, ```chart, ...) as Carve 0.2 fence extensions.
 *
 * Writes the hydration containers diagrams.js reads: `<pre class="x">` for
 * text diagrams, `<div class="x" data-carve-json>` for JSON configs. There is
 * no build-time renderer, so `mode: static` (feeds) renders the fence fallback,
 * a readable code block.
 */
class DiagramFences implements ExtensionProvider
{
    /**
     * @param array<string, array<string, mixed>> $diagrams Enabled entries of Diagrams::all().
     */
    public function __construct(private array $diagrams)
    {
    }

    /**
     * @return array<\MarkupCarve\Carve\Extension\ExtensionDefinition>
     */
    public function definitions(): array
    {
        $definitions = [];
        foreach ($this->diagrams as $diagram) {
            $class = (string)($diagram['class'] ?? '');
            if ($class === '') {
                continue;
            }
            $json = ($diagram['mode'] ?? 'text') === 'json';
            $languages = array_merge([$class], array_map('strval', (array)($diagram['aliases'] ?? [])));
            foreach (array_unique($languages) as $language) {
                $definitions[] = self::definition($language, $class, $json);
            }
        }

        return $definitions;
    }

    private static function definition(string $language, string $class, bool $json): ExtensionDefinition
    {
        $name = 'wpcarve.diagram.' . preg_replace('/[^a-z0-9]+/', '-', strtolower($language));

        return new ExtensionDefinition(
            $name,
            '1',
            matcher: new Matcher(BlockExtensionForm::Fence, $language),
            transform: new ClosureTransform(static fn (Claim $claim): ?TypedNode => (new FenceExtension($name, 'text/plain'))->of($claim)),
            renderer: static function (TypedNode $node, RenderHost $host) use ($class, $json): Raw {
                $source = FenceExtension::source($node);
                $safeClass = htmlspecialchars($class, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                if (!$json) {
                    return new Raw('<pre class="' . $safeClass . '">' . htmlspecialchars($source, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>');
                }

                return new Raw('<div class="' . $safeClass . '" role="img" aria-label="'
                    . $safeClass . '" data-carve-json="' . htmlspecialchars($source, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"></div>'
                    . ($class === 'chart' ? Converter::chartDataTable($source) : ''));
            },
            trustedRaw: true,
        );
    }
}
