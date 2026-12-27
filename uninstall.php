<?php

declare(strict_types=1);

// Fired by WordPress when the plugin is deleted.

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

delete_option('wpcarve_settings');
delete_option('wpcarve_syntax_02_since');

// Remove plugin post meta across all posts. One-time uninstall cleanup: a direct
// query is the correct tool (no per-row hooks needed) and caching is irrelevant.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time uninstall cleanup.
$wpdb->query(
    "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_wpcarve_enabled', '_wpcarve_html', '_wpcarve_html_version', '_wpcarve_frontmatter', '_wpcarve_excerpt', '_wpcarve_seo_description', '_wpcarve_canonical', '_wpcarve_import_report', '_wpcarve_html_safe', '_wpcarve_html_includes', '_wpcarve_attribution', '_wpcarve_source_access', '_wpcarve_02_upgraded', '_wpcarve_02_upgraded_at', '_wpcarve_include_trusted', '_wpcarve_include_deps', '_wpcarve_include_warnings')",
);
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time uninstall cleanup.
$wpdb->query("DELETE FROM {$wpdb->commentmeta} WHERE meta_key IN ('_wpcarve_raw', '_wpcarve_budget', '_wpcarve_02_upgraded')");
