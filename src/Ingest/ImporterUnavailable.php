<?php

declare(strict_types=1);

namespace WpCarve\Ingest;

if (!defined('ABSPATH')) {
    exit;
}

use MarkupCarve\Carve\Import\ImportInputError;
use RuntimeException;

/**
 * An import the server cannot do: the format, or a source over the limits of the engine.
 */
final class ImporterUnavailable extends RuntimeException
{
    public function __construct(public string $format, ?ImportInputError $refused = null)
    {
        parent::__construct($refused?->getMessage() ?? ($format === 'bbcode'
            ? 'BBCode is converted in the block editor in Carve 0.2; the server does not import it.'
            : sprintf('Importing %s is not supported.', $format)), 0, $refused);
    }

    /**
     * Whether the block editor converts this format in the browser.
     */
    public function inBrowser(): bool
    {
        return $this->format === 'bbcode';
    }
}
