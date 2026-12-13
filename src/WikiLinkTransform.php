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
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;

/**
 * Resolves wiki directives on the readonly render view.
 */
final class WikiLinkTransform
{
    public function __construct(private bool $forText)
    {
    }

    public function run(Document $view): Document
    {
        return (new ChildListRewriter(Closure::fromCallable([$this, 'replace'])))->document($view);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function replace(array $nodes, ChildSlot $slot): array
    {
        foreach ($nodes as $index => $node) {
            if (!$node instanceof InlineExtension || $node->name !== 'carve.wiki') {
                continue;
            }
            $page = $this->page($node);
            $nodes[$index] = new Link(
                children: $node->fallback ?? [],
                href: $this->forText ? '#' : self::url($page),
                attrs: new Attributes(classes: ['wikilink'], keyValues: [['data-wikilink', $page]]),
                pos: $node->pos,
            );
        }

        return $nodes;
    }

    private function page(InlineExtension $node): string
    {
        $parts = [];
        foreach ($node->fallback ?? [] as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            foreach ((new NodeWalker($child))->walk() as $part) {
                if ($part instanceof Text) {
                    $parts[] = $part->value;
                }
            }
        }

        return trim(implode('', $parts));
    }

    private static function url(string $page): string
    {
        $resolved = apply_filters('wpcarve_wikilink_url', null, $page);
        if (is_string($resolved) && $resolved !== '') {
            return $resolved;
        }
        if (!function_exists('get_page_by_path') || !function_exists('sanitize_title')) {
            return '#';
        }
        $post = get_page_by_path(sanitize_title($page), OBJECT, ['post', 'page']);
        if ($post === null || !function_exists('get_permalink')) {
            return '#';
        }

        return (string)get_permalink($post);
    }
}
