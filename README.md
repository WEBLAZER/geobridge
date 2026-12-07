# GEOBridge – LLMs.txt, AI Search & Markdown

Generative Engine Optimization (GEO) engine for WordPress. Generates standard `/llms.txt` and `/llms-full.txt` files and serves semantic Markdown mirrors (`.md` and `Accept: text/markdown`) for AI search engines with anti-duplicate SEO headers.

## Features

- **Standard `llms.txt` & `llms-full.txt`**: Follows the [llmstxt.org](https://llmstxt.org/) specification. Stored safely in the site uploads directory (`wp_upload_dir()`) and served at `/llms.txt` and `/llms-full.txt` via WordPress rewrite rules and `template_redirect` (`Content-Type: text/plain; charset=utf-8`).
- **Full-path `.md` mirrors & `<link rel="alternate">`**: Converts Gutenberg block layouts into clean Markdown files with YAML Frontmatter (`seo_title`, `meta_description`, `word_count`, `reading_time_minutes`) and supports `Accept: text/markdown` content negotiation.
- **Zero Duplicate Content Risk**: Strict `X-Robots-Tag: noindex, follow, noarchive` and `Link: <canonical>; rel="canonical"` headers on responses so traditional search engines never penalize your rankings.
- **Yoast SEO Compatibility**: Respects Yoast SEO `noindex` directives and excludes non-indexable items, WordPress privacy policy, and WooCommerce utility pages.
- **WP-CLI & LiteSpeed Cache**: Built-in `wp geo sync` / `wp geo status` commands and automatic URL purge on content updates.

## Requirements

- WordPress 6.2+
- PHP 8.1+

## License

GPLv2 or later.
