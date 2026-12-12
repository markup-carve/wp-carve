<?php

declare(strict_types=1);

namespace WpCarve;

if (!defined('ABSPATH')) {
    exit;
}

final class ChartData
{
    /**
     * A collapsed data table for a Chart.js config: rows per label, one column
     * per dataset. The chart itself needs JS; this fallback is always in the
     * DOM, so the numbers stay accessible, indexable and copyable. Returns ''
     * for configs without a labels/datasets shape (Vega specs etc.).
     */
    public static function table(string $json): string
    {
        $config = json_decode($json, true);
        if (!is_array($config)) {
            return '';
        }
        $labels = $config['data']['labels'] ?? null;
        $datasets = $config['data']['datasets'] ?? null;
        if (!is_array($labels) || $labels === [] || !is_array($datasets) || $datasets === []) {
            return '';
        }

        $head = '<th scope="col"></th>';
        foreach ($datasets as $i => $set) {
            $name = is_array($set) && isset($set['label']) && is_scalar($set['label'])
                ? (string)$set['label']
                /* translators: %d: 1-based index of an unnamed chart data series. */
                : sprintf(__('Series %d', 'carve-markup'), $i + 1);
            $head .= '<th scope="col">' . esc_html($name) . '</th>';
        }

        $rows = '';
        foreach (array_values($labels) as $r => $label) {
            $rows .= '<tr><th scope="row">' . esc_html(is_scalar($label) ? (string)$label : '') . '</th>';
            foreach ($datasets as $set) {
                $value = is_array($set) && isset($set['data'][$r]) && is_scalar($set['data'][$r])
                    ? (string)$set['data'][$r]
                    : '';
                $rows .= '<td>' . esc_html($value) . '</td>';
            }
            $rows .= '</tr>';
        }

        return '<details class="wpcarve-chart-data"><summary>' . esc_html__('Chart data', 'carve-markup') . '</summary>'
            . '<table><thead><tr>' . $head . '</tr></thead><tbody>' . $rows . '</tbody></table></details>';
    }
}
