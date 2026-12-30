<?php

declare(strict_types=1);

namespace WpCarve\Ingest;

if (!defined('ABSPATH')) {
    exit;
}

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\ImportInputError;
use MarkupCarve\Carve\Option\ImportFormat;
use MarkupCarve\Carve\Option\PhpImport;
use MarkupCarve\Carve\Options;

/**
 * Converts foreign markup to Carve with the carve-php 0.2 importer.
 *
 * The server imports HTML, Markdown and Djot. BBCode import is carve-js only
 * in Carve 0.2, so the block editor converts it in the browser.
 */
final class Importer
{
    /**
     * The formats the server imports.
     *
     * @var array<int, string>
     */
    public const FORMATS = ['html', 'markdown', 'djot'];

    /**
     * @throws \WpCarve\Ingest\ImporterUnavailable
     *
     * @return array{value: string, report: array{source_format: string, diagnostics: array<int, array<string, string>>}}
     */
    public static function import(string $from, string $source): array
    {
        if (!in_array($from, self::FORMATS, true)) {
            throw new ImporterUnavailable(esc_html($from));
        }

        // WordPress authors use GitHub Markdown alerts and task lists.
        $format = $from === 'markdown' ? ImportFormat::Gfm : ImportFormat::from($from);
        try {
            $result = Carve::importDocument($source, new Options(), new PhpImport($format));
        } catch (ImportInputError $error) {
            throw new ImporterUnavailable(esc_html($from), esc_html($error->getMessage()));
        }

        return [
            'value' => $result->source,
            'report' => [
                'schemaVersion' => 2,
                'source_format' => $from,
                'diagnostics' => array_values(array_filter(
                    array_map(static fn (Diagnostic $d): array => self::entry($d), $result->diagnostics),
                    // A GFM import assesses every construct; the ones it kept are no finding to review.
                    static fn (array $entry): bool => $entry['channel'] !== 'import-assessment' || !in_array($entry['fidelity'], ['preserved', 'normalized'], true),
                )),
            ],
        ];
    }

    /**
     * One report entry in the 0.1 report shape the editor and the migrator read.
     *
     * @return array<string, string>
     */
    private static function entry(Diagnostic $diagnostic): array
    {
        $fidelity = $diagnostic->fidelity->value ?? match (true) {
            str_contains($diagnostic->code->value, 'dropped') => 'dropped',
            $diagnostic->severity->value === 'hint' => 'normalized',
            default => 'approximated',
        };

        return [
            'code' => $diagnostic->code->value,
            'message' => $diagnostic->message,
            'severity' => $diagnostic->severity->value,
            'fidelity' => $fidelity,
            'element' => (string)$diagnostic->foreignType,
            'channel' => $diagnostic->channel->value,
        ];
    }
}
