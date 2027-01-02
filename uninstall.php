<?php

declare(strict_types=1);

// Fired by WordPress when the plugin is deleted.

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Removes the data of the current site. The copies of original sources stay.
 */
function wpcarve_uninstall_site(): void
{
    global $wpdb;

    delete_option('wpcarve_settings');
    delete_option('wpcarve_syntax_02_since');

    // Remove plugin post meta across all posts. One-time uninstall cleanup: a direct
    // query is the correct tool (no per-row hooks needed) and caching is irrelevant.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time uninstall cleanup.
    $wpdb->query(
        "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_wpcarve_enabled', '_wpcarve_html', '_wpcarve_html_version', '_wpcarve_frontmatter', '_wpcarve_excerpt', '_wpcarve_seo_description', '_wpcarve_yoast_description', '_wpcarve_aioseo_description', '_wpcarve_canonical', '_wpcarve_import_report', '_wpcarve_html_safe', '_wpcarve_html_includes', '_wpcarve_attribution', '_wpcarve_source_access', '_wpcarve_02_upgraded', '_wpcarve_02_upgraded_at', '_wpcarve_include_trusted', '_wpcarve_include_deps', '_wpcarve_include_warnings')",
    );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time uninstall cleanup.
    $wpdb->query("DELETE FROM {$wpdb->commentmeta} WHERE meta_key IN ('_wpcarve_raw', '_wpcarve_budget', '_wpcarve_02_upgraded')");
}

if (is_multisite()) {
    // Without a number get_sites() stops at 100.
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $wpcarve_site_id) {
        switch_to_blog((int)$wpcarve_site_id);
        wpcarve_uninstall_site();
        restore_current_blog();
    }
} else {
    wpcarve_uninstall_site();
}
