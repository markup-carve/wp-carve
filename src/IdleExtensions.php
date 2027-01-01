<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

use MarkupCarve\Carve\Extension\Citations;
use MarkupCarve\Carve\Extension\ExtensionDefinition;
use MarkupCarve\Carve\Extension\ExtensionProvider;
use MarkupCarve\Carve\Extension\SemanticSpan;
use MarkupCarve\Carve\Extension\TableChart;

/**
 * Leaves out the extensions of the plugin that a source cannot use.
 *
 * One that edits the document or gives span keys a meaning keeps the engine from
 * rendering the tree it parsed: it copies the tree first, with several times the
 * memory and time, also where the extension then finds nothing to do.
 */
final class IdleExtensions
{
    /**
     * @param array<mixed> $extensions
     * @param string $source
     * @param bool $keepSpanKeys
     *
     * @return list<mixed>
     */
    public static function without(array $extensions, string $source, bool $keepSpanKeys = false): array
    {
        $used = [];
        foreach ($extensions as $at => $extension) {
            foreach (self::definitions($extension) as $definition) {
                if (self::mayApply($definition, $source)) {
                    $used[$at] = $extension;
                    // The engine edits a document faster with the span keys registered.
                    $keepSpanKeys = $keepSpanKeys || ($definition instanceof ExtensionDefinition && $definition->documentTransform !== null);
                }
            }
        }
        foreach ($keepSpanKeys ? $extensions : [] as $at => $extension) {
            if (self::slowsTree([$extension])) {
                $used[$at] = $extension;
            }
        }
        ksort($used);

        return array_values($used);
    }

    /**
     * Whether the engine copies a given tree, which costs more than a second parse.
     *
     * @param array<mixed> $extensions
     */
    public static function slowsTree(array $extensions): bool
    {
        foreach ($extensions as $extension) {
            foreach (self::definitions($extension) as $definition) {
                if ($definition instanceof ExtensionDefinition && $definition->semanticKeys !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array<mixed>
     */
    private static function definitions(mixed $extension): array
    {
        return $extension instanceof ExtensionProvider ? $extension->definitions() : [$extension];
    }

    /**
     * May say yes too often, never no too often. A pattern that fails says yes.
     */
    private static function mayApply(mixed $definition, string $source): bool
    {
        if (!$definition instanceof ExtensionDefinition) {
            return true;
        }

        return match ($definition->name) {
            Citations::CITE => str_contains($source, ':cite'),
            Citations::REFERENCES => preg_match('/:::[^\n:]*(?:references|bibliography)/', $source) !== 0,
            TableChart::NAME => stripos($source, 'chart') !== false,
            // A key in an attribute block, which ends on its line.
            'carve.semanticSpan' => preg_match('/^[^{\n]*+\{(?:[^\n]*[{ \t])?(?:' . implode('|', array_column(SemanticSpan::KEYS, 0)) . ')[ \t=}]/m', $source) !== 0,
            default => true,
        };
    }
}
