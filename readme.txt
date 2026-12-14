=== GEOBridge – LLMs.txt, AI Search & Markdown ===
Contributors: weblazer
Tags: llms.txt, geo, generative engine optimization, markdown, ai search
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Generates llms.txt & llms-full.txt and serves clean Markdown mirrors for AI search engines with anti-duplicate SEO headers.

== Description ==

**GEOBridge** is a lightweight, zero-dependency Generative Engine Optimization (GEO) plugin designed for modern WordPress websites. It prepares your content for AI answer engines (Perplexity, ChatGPT Search, Claude, Gemini) and empowers developers and AI coding agents to audit and pilot editorial content directly from their code editor.

### Key Features

* **Standard llms.txt & llms-full.txt:** Automatically builds and updates clean, hierarchical `/llms.txt` and full contextual `/llms-full.txt` files served at `/llms.txt` and `/llms-full.txt` via WordPress rewrite rules (stored safely in the site uploads directory) following the [llmstxt.org](https://llmstxt.org/) specification.
* **Semantic Markdown Mirror:** Converts complex Gutenberg block layouts into clean, distraction-free Markdown files with complete YAML Frontmatter (title, slug, date, author, SEO title, meta description, reading time).
* **AI Content Negotiation:** Supports HTTP content negotiation (`Accept: text/markdown`) and dedicated `/*.md` endpoints.
* **Zero Duplicate Content Risk:** Automatically injects strict `X-Robots-Tag: noindex, follow, noarchive` and `Link: <canonical>; rel="canonical"` headers on every Markdown response so traditional search engines (Google, Bing) never penalize your rankings.
* **Real-time Synchronization:** Listens to `save_post` and post status transitions to keep your files up-to-date instantly.
* **LiteSpeed Cache Integration:** Automatically purges relevant cache tags and URLs when content updates.
* **WP-CLI Support:** Built-in `wp geo sync` and `wp geo status` commands.

== Installation ==

1. Upload the `geobridge` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Navigate to **Tools > GEOBridge** to run the initial batch synchronization, or run `wp geo sync --all` in your terminal.

== Frequently Asked Questions ==

= Does serving Markdown harm my Google SEO? =
No. Every Markdown file and stream served by this plugin includes strict `X-Robots-Tag: noindex, follow, noarchive` headers and canonical links pointing back to your public HTML page. Google will never index your Markdown files as duplicate content.

= Does it support custom post types? =
Yes. By default, it supports Pages, Posts, and public Custom Post Types. You can choose which post types to index directly from **Tools > GEOBridge** (with an option to ignore Yoast SEO `noindex` rules if needed) or via the `geo_llms_supported_post_types` filter.

= Is it compatible with Yoast SEO? =
Yes. It automatically respects Yoast SEO `noindex` directives (excluding non-indexable pages from `llms.txt` and Markdown mirrors) and pulls your SEO titles and meta descriptions into the YAML Frontmatter.

== Changelog ==

= 1.2.0 =
* Added full WooCommerce product support: exports short description, regular/sale/variable prices, currency, stock status and quantity, SKU, product brands (`product_brand` and third-party brand taxonomies), categories, tags, attributes, main image, gallery images, and ratings into YAML Frontmatter and structured Markdown sections.
* Added real-time WooCommerce sync hooks (`woocommerce_update_product`, `woocommerce_product_set_stock`, `woocommerce_variation_set_stock`) and product metadata hashing.
* Enriched `llms.txt` product entries with price & stock badges and automatic fallback to product short description when SEO meta descriptions are duplicated.
* Added universal Page Builder & Classic Editor HTML-to-Markdown fallback (WPBakery/Uncode, Elementor, Divi, shortcodes) when a post does not use Gutenberg blocks.

= 1.1.0 =
* Added Custom Post Type selection UI in Tools > GEOBridge.
* Added an option to ignore Yoast SEO noindex rules when indexing post types and posts for AI engines.
* Added an onboarding admin notice and a direct Settings link in the Plugins list.
* Renamed the uploads storage subdirectory to `uploads/geobridge/`.
* Fixed multiline whitespace inside converted Markdown links.

= 1.0.0 =
* Initial release.
