# GEO & LLMS.txt

Generative Engine Optimization (GEO) engine for WordPress. Generates standard `/llms.txt` & `/llms-full.txt` files, serves semantic Markdown mirrors (`.md` & `Accept: text/markdown`) for AI search engines with anti-duplicate SEO headers, and provides private GEO telemetry (`site-context.json`).

## Features

- **Standard `llms.txt` & `llms-full.txt`**: Follows the [llmstxt.org](https://llmstxt.org/) specification, automatically using the front page Yoast meta description, placing strategic CPTs in main sections and high-volume archives under `## Optional`.
- **Full-path `.md` mirrors & `<link rel="alternate">`**: Serves clean Markdown mirrors matching each post permalink (plus `Accept: text/markdown` content negotiation).
- **Zero Duplicate Content Risk**: Strict `X-Robots-Tag: noindex, follow, noarchive` and `Link: <canonical>; rel="canonical"` headers on all Markdown responses.
- **Privacy & Legal Exclusions**: Automatically excludes WordPress privacy policy, WooCommerce utility pages, and `noindex` Yoast SEO items.
- **Google Site Kit & Search Console Telemetry**: Tracks clicks, impressions, sessions, and pageviews inside `wp-admin` columns and `site-context.json`.
- **WP-CLI & LiteSpeed Cache**: Built-in `wp geo sync` / `wp geo status` commands and automatic URL purge.

## Requirements

- WordPress 6.2+
- PHP 8.1+

## License

GPLv2 or later.
