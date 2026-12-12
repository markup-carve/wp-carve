<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

use Closure;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Footnote;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;

/**
 * Removes notes that WordPress excerpts and feeds omit.
 */
final class PlainTextPreparation
{
    public function withoutNotes(Document $document): Document
    {
        return (new ChildListRewriter(Closure::fromCallable([$this, 'filter'])))->document($document);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function filter(array $nodes, ChildSlot $slot): array
    {
        return array_values(array_filter(
            $nodes,
            static fn (Node $node): bool => !$node instanceof Footnote
                && !$node instanceof FootnoteRef
                && !$node instanceof InlineFootnote,
        ));
    }
}
