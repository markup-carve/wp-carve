# Carve Markup for WordPress

[![CI](https://github.com/markup-carve/wp-carve/actions/workflows/ci.yml/badge.svg)](https://github.com/markup-carve/wp-carve/actions/workflows/ci.yml)
[![WordPress Plugin Version](https://img.shields.io/wordpress/plugin/v/carve-markup)](https://wordpress.org/plugins/carve-markup/)
[![WordPress Plugin Downloads](https://img.shields.io/wordpress/plugin/dt/carve-markup)](https://wordpress.org/plugins/carve-markup/)
[![WordPress Plugin Rating](https://img.shields.io/wordpress/plugin/stars/carve-markup)](https://wordpress.org/plugins/carve-markup/)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-purple.svg)](https://php.net)
[![WordPress 6.3+](https://img.shields.io/badge/WordPress-6.3%2B-blue.svg)](https://wordpress.org)

Carve Markup lets WordPress authors write posts, pages, and comments in Carve. See the [online Carve documentation](https://markup-carve.github.io/carve/) for the language.

## Install

- PHP 8.2+, WordPress 6.3+ (the blocks use Block API v3)
- The PHP extensions `ctype` and `mbstring`
- Composer is required for a source install. Node.js 20.19 or newer and npm are needed to build the optional browser preview.

```bash
cd wp-content/plugins
git clone https://github.com/markup-carve/wp-carve.git
cd wp-carve
composer install --no-dev
npm install && npm run build  # optional browser preview
```

Activate **Carve Markup** in WordPress. Configure it under **Settings → Carve Markup**.

## Usage

Add this shortcode to a post or page:

```text
[carve]
= Hello, Carve

This is *strong* text.
[/carve]
```

## Documentation

- [Carve documentation](https://markup-carve.github.io/carve/)
- [Plugin guide and feature overview](docs/README.md)
- [REST API](docs/rest-api.md)
