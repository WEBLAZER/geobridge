=== GEO & LLMS.txt – Generative Engine Optimization, AI Search & Markdown ===
Contributors: weblazer
Tags: llms.txt, geo, generative engine optimization, markdown, ai search
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Generates llms.txt & llms-full.txt, serves clean Markdown mirrors for AI search engines with anti-duplicate SEO headers, and provides GEO telemetry.

== Description ==

**GEO & LLMS.txt** is a lightweight, zero-dependency Generative Engine Optimization (GEO) plugin designed for modern WordPress websites. It prepares your content for AI answer engines (Perplexity, ChatGPT Search, Claude, Gemini) and empowers developers and AI coding agents to audit and pilot editorial content directly from their code editor.

### Key Features

* **Standard llms.txt & llms-full.txt:** Automatically builds and updates clean, hierarchical `/llms.txt` and full contextual `/llms-full.txt` files at the root of your site following the [llmstxt.org](https://llmstxt.org/) specification.
* **Semantic Markdown Mirror:** Converts complex Gutenberg block layouts into clean, distraction-free Markdown files with complete YAML Frontmatter (title, slug, date, author, focus keyword, meta description, reading time).
* **AI Content Negotiation:** Supports HTTP content negotiation (`Accept: text/markdown`) and dedicated `/*.md` endpoints.
* **Zero Duplicate Content Risk:** Automatically injects strict `X-Robots-Tag: noindex, follow, noarchive` and `Link: <canonical>; rel="canonical"` headers on every Markdown response so traditional search engines (Google, Bing) never penalize your rankings.
* **Private SEO Telemetry for AI Agents:** Maintains a structured `site-context.json` protected by `.htaccess` containing word counts, H1/H2/H3 hierarchies, Yoast SEO scores, and internal link maps for rapid agent auditing.
* **Real-time Synchronization:** Listens to `save_post` and post status transitions to keep your files up-to-date instantly.
* **LiteSpeed Cache Integration:** Automatically purges relevant cache tags and URLs when content updates.
* **WP-CLI Support:** Built-in `wp geo sync` and `wp geo status` commands.

== Installation ==

1. Upload the `geo-llms-txt` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Navigate to **Tools > GEO & LLMS.txt** to run the initial batch synchronization, or run `wp geo sync --all` in your terminal.

== Frequently Asked Questions ==

= Does serving Markdown harm my Google SEO? =
No. Every Markdown file and stream served by this plugin includes strict `X-Robots-Tag: noindex, follow, noarchive` headers and canonical links pointing back to your public HTML page. Google will never index your Markdown files as duplicate content.

= Does it support custom post types? =
Yes. By default, it supports Pages, Posts, and Custom Post Types like Portfolio/Realisations. You can customize supported post types using the `geo_llms_supported_post_types` filter.

= Is it compatible with Yoast SEO? =
Yes! It automatically reads focus keywords, readability scores, SEO scores, and internal/incoming link counts from Yoast SEO Premium indexables.

== Changelog ==

= 1.0.0 =
* Initial release.
