<?php
/**
 * Convertisseur sémantique Gutenberg vers Markdown pur avec Frontmatter YAML.
 *
 * @package Geo_LLMS_Txt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Geo_LLMS_Converter {

	/**
	 * Convertit un WP_Post en document Markdown complet (avec Frontmatter).
	 *
	 * @param WP_Post $post
	 * @param array   $seo_meta Données SEO complémentaires (ex: Yoast).
	 * @return array Contient 'markdown', 'raw_body', 'frontmatter', et 'stats'.
	 */
	public static function convert_post_to_markdown( $post, $seo_meta = array() ) {
		// 1. Extraire les blocs Gutenberg ou le contenu brut
		$raw_content = $post->post_content;
		$blocks      = parse_blocks( $raw_content );

		// 2. Traiter les blocs et construire le corps Markdown
		$body_parts = array();
		if ( ! empty( $blocks ) ) {
			foreach ( $blocks as $block ) {
				$rendered = self::render_block_to_markdown( $block );
				if ( '' !== trim( $rendered ) ) {
					$body_parts[] = trim( $rendered );
				}
			}
		}

		$body = implode( "\n\n", $body_parts );

		// Fallback si aucun bloc parsable (ex: ancien contenu classique)
		if ( empty( trim( $body ) ) && ! empty( trim( $raw_content ) ) ) {
			$body = self::html_to_clean_markdown( $raw_content );
		}

		// Nettoyer les glyphes d'icônes (Unicode Private Use Area) et compresser les lignes vides
		$body = preg_replace( '/[\x{E000}-\x{F8FF}]/u', '', $body );
		$body = preg_replace( '/\n{3,}/', "\n\n", trim( $body ) );

		// 3. Calculer les statistiques sémantiques
		$stats = self::analyze_content_stats( $body, $post );

		// 4. Générer le Frontmatter YAML
		$frontmatter_data = array(
			'id'                   => (int) $post->ID,
			'title'                => html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'slug'                 => $post->post_name,
			'url'                  => get_permalink( $post ),
			'date_published'       => get_the_date( 'c', $post ),
			'date_modified'        => get_the_modified_date( 'c', $post ),
			'post_type'            => $post->post_type,
			'author'               => get_the_author_meta( 'display_name', $post->post_author ),
			'seo_title'            => ! empty( $seo_meta['title'] ) ? $seo_meta['title'] : '',
			'meta_description'     => ! empty( $seo_meta['meta_description'] ) ? $seo_meta['meta_description'] : '',
			'word_count'           => $stats['word_count'],
			'reading_time_minutes' => ! empty( $seo_meta['reading_time'] ) ? (int) $seo_meta['reading_time'] : max( 1, (int) ceil( $stats['word_count'] / 200 ) ),
		);

		$yaml = self::build_yaml_frontmatter( $frontmatter_data );

		$full_markdown = $yaml . "\n\n" . $body . "\n";

		return array(
			'markdown'    => $full_markdown,
			'raw_body'    => $body,
			'frontmatter' => $frontmatter_data,
			'stats'       => $stats,
		);
	}

	/**
	 * Convertit récursivement un bloc Gutenberg en Markdown pur.
	 *
	 * @param array $block
	 * @return string
	 */
	public static function render_block_to_markdown( $block ) {
		$block_name = isset( $block['blockName'] ) ? $block['blockName'] : null;

		// Blocs ignorés car purement visuels ou décoratifs
		$ignored_blocks = array(
			'core/spacer',
			'core/separator',
			'core/buttons',
			'core/button',
			'contact-form-7/contact-form-selector',
			'contact-form-cfdb7/cfdb7',
			'create-block/native-blocks-carousel',
			'yoast-seo/breadcrumbs',
		);

		if ( in_array( $block_name, $ignored_blocks, true ) ) {
			return '';
		}

		// Gestion des conteneurs de mise en page (récursion sur innerBlocks)
		$container_blocks = array(
			'core/group',
			'core/columns',
			'core/column',
			'core/block',
			'core/cover',
		);

		if ( in_array( $block_name, $container_blocks, true ) ) {
			$inner_output = array();
			if ( ! empty( $block['innerBlocks'] ) ) {
				foreach ( $block['innerBlocks'] as $inner_block ) {
					$res = self::render_block_to_markdown( $inner_block );
					if ( '' !== trim( $res ) ) {
						$inner_output[] = trim( $res );
					}
				}
			}
			return implode( "\n\n", $inner_output );
		}

		// Gestion par type de bloc sémantique
		switch ( $block_name ) {
			case 'core/paragraph':
				return self::html_to_clean_markdown( $block['innerHTML'] );

			case 'core/heading':
				$level  = isset( $block['attrs']['level'] ) ? (int) $block['attrs']['level'] : 2;
				$level  = max( 1, min( 6, $level ) );
				$prefix = str_repeat( '#', $level ) . ' ';
				$text   = wp_strip_all_tags( $block['innerHTML'] );
				return $prefix . trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

			case 'core/list':
				return self::render_list_block( $block );

			case 'core/quote':
			case 'core/pullquote':
				$text  = self::html_to_clean_markdown( $block['innerHTML'] );
				$lines = explode( "\n", $text );
				$lines = array_map( function( $l ) {
					return '> ' . $l;
				}, $lines );
				return implode( "\n", $lines );

			case 'core/table':
				return self::render_table_block( $block['innerHTML'] );

			case 'core/code':
			case 'core/preformatted':
				$code = wp_strip_all_tags( $block['innerHTML'] );
				return "```\n" . trim( html_entity_decode( $code, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) . "\n```";

			case 'core/image':
				return self::render_image_block( $block );

			case 'yoast-seo/faq-block':
				return self::render_yoast_faq_block( $block );

			case 'core/details':
				return self::render_details_block( $block );

			default:
				// Pour les autres blocs (ex: custom blocks, HTML personnalisé)
				if ( ! empty( $block['innerBlocks'] ) ) {
					$inner_output = array();
					foreach ( $block['innerBlocks'] as $inner_block ) {
						$res = self::render_block_to_markdown( $inner_block );
						if ( '' !== trim( $res ) ) {
							$inner_output[] = trim( $res );
						}
					}
					if ( ! empty( $inner_output ) ) {
						return implode( "\n\n", $inner_output );
					}
				}

				if ( ! empty( $block['innerHTML'] ) ) {
					return self::html_to_clean_markdown( $block['innerHTML'] );
				}
				return '';
		}
	}

	/**
	 * Convertit un bloc de liste en Markdown.
	 *
	 * @param array $block
	 * @return string
	 */
	private static function render_list_block( $block ) {
		$ordered = ! empty( $block['attrs']['ordered'] );
		$output  = array();
		$index   = 1;

		if ( ! empty( $block['innerBlocks'] ) ) {
			foreach ( $block['innerBlocks'] as $item ) {
				$prefix = $ordered ? ( $index++ . '. ' ) : '- ';
				$text   = self::html_to_clean_markdown( $item['innerHTML'] );
				$output[] = $prefix . trim( $text );
			}
		} else {
			// Fallback si innerHTML contient directement les <li>
			if ( preg_match_all( '/<li[^>]*>(.*?)<\/li>/is', $block['innerHTML'], $matches ) ) {
				foreach ( $matches[1] as $item_html ) {
					$prefix   = $ordered ? ( $index++ . '. ' ) : '- ';
					$output[] = $prefix . trim( self::html_to_clean_markdown( $item_html ) );
				}
			}
		}

		return implode( "\n", $output );
	}

	/**
	 * Convertit un tableau HTML en tableau Markdown standard.
	 *
	 * @param string $html
	 * @return string
	 */
	private static function render_table_block( $html ) {
		if ( empty( trim( $html ) ) ) {
			return '';
		}

		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();

		$xpath = new DOMXPath( $dom );
		$rows  = $xpath->query( '//tr' );
		if ( ! $rows || 0 === $rows->length ) {
			return '';
		}

		$table_md    = array();
		$first_row   = true;
		$col_count   = 0;

		foreach ( $rows as $row ) {
			$cells      = $xpath->query( 'th|td', $row );
			$row_values = array();

			foreach ( $cells as $cell ) {
				$cell_text = trim( preg_replace( '/\s+/', ' ', $cell->textContent ) );
				$row_values[] = str_replace( '|', '\|', $cell_text );
			}

			if ( empty( $row_values ) ) {
				continue;
			}

			if ( $first_row ) {
				$col_count  = count( $row_values );
				$table_md[] = '| ' . implode( ' | ', $row_values ) . ' |';
				$table_md[] = '| ' . implode( ' | ', array_fill( 0, $col_count, '---' ) ) . ' |';
				$first_row  = false;
			} else {
				// Aligner le nombre de colonnes
				while ( count( $row_values ) < $col_count ) {
					$row_values[] = '';
				}
				$table_md[] = '| ' . implode( ' | ', array_slice( $row_values, 0, $col_count ) ) . ' |';
			}
		}

		return implode( "\n", $table_md );
	}

	/**
	 * Convertit un bloc d'image en Markdown (![alt](url "caption")).
	 *
	 * @param array $block
	 * @return string
	 */
	private static function render_image_block( $block ) {
		$attrs   = isset( $block['attrs'] ) ? $block['attrs'] : array();
		$url     = isset( $attrs['url'] ) ? $attrs['url'] : '';
		$alt     = isset( $attrs['alt'] ) ? $attrs['alt'] : '';
		$caption = isset( $attrs['caption'] ) ? trim( wp_strip_all_tags( $attrs['caption'] ) ) : '';

		// Si l'URL n'est pas dans les attrs, essayer de la parser dans l'innerHTML
		if ( empty( $url ) && ! empty( $block['innerHTML'] ) ) {
			if ( preg_match( '/<img[^>]+src=["\']([^"\']+)["\']/i', $block['innerHTML'], $m ) ) {
				$url = $m[1];
			}
			if ( preg_match( '/<img[^>]+alt=["\']([^"\']*)["\']/i', $block['innerHTML'], $m ) ) {
				$alt = $m[1];
			}
			if ( preg_match( '/<figcaption[^>]*>(.*?)<\/figcaption>/is', $block['innerHTML'], $m ) ) {
				$caption = trim( wp_strip_all_tags( $m[1] ) );
			}
		}

		if ( empty( $url ) ) {
			return '';
		}

		$md = '![' . $alt . '](' . $url . ')';
		if ( ! empty( $caption ) ) {
			$md .= "\n*" . $caption . '*';
		}

		return $md;
	}

	/**
	 * Convertit le bloc FAQ Yoast SEO en format Markdown clair.
	 *
	 * @param array $block
	 * @return string
	 */
	private static function render_yoast_faq_block( $block ) {
		$output = array();

		// Si les questions/réponses sont dans les attributs JSON
		if ( ! empty( $block['attrs']['questions'] ) && is_array( $block['attrs']['questions'] ) ) {
			foreach ( $block['attrs']['questions'] as $q ) {
				$question = isset( $q['question'] ) ? wp_strip_all_tags( $q['question'] ) : '';
				$answer   = isset( $q['answer'] ) ? self::html_to_clean_markdown( $q['answer'] ) : '';
				if ( ! empty( $question ) ) {
					$output[] = '### ' . trim( $question ) . "\n\n" . trim( $answer );
				}
			}
		} elseif ( ! empty( $block['innerHTML'] ) ) {
			// Extraction regex dans le HTML rendu par Yoast
			preg_match_all( '/<div class="schema-faq-section"[^>]*>(.*?)<\/div>/is', $block['innerHTML'], $sections );
			if ( ! empty( $sections[1] ) ) {
				foreach ( $sections[1] as $sec ) {
					$q = '';
					$a = '';
					if ( preg_match( '/<strong class="schema-faq-question"[^>]*>(.*?)<\/strong>/is', $sec, $mq ) ) {
						$q = wp_strip_all_tags( $mq[1] );
					}
					if ( preg_match( '/<p class="schema-faq-answer"[^>]*>(.*?)<\/p>/is', $sec, $ma ) ) {
						$a = self::html_to_clean_markdown( $ma[1] );
					}
					if ( ! empty( $q ) ) {
						$output[] = '### ' . trim( $q ) . "\n\n" . trim( $a );
					}
				}
			}
		}

		return implode( "\n\n", $output );
	}

	/**
	 * Convertit un bloc details / accordéon en Markdown.
	 *
	 * @param array $block
	 * @return string
	 */
	private static function render_details_block( $block ) {
		$summary = '';
		if ( preg_match( '/<summary[^>]*>(.*?)<\/summary>/is', $block['innerHTML'], $m ) ) {
			$summary = wp_strip_all_tags( $m[1] );
		}

		$inner_text = '';
		if ( ! empty( $block['innerBlocks'] ) ) {
			$parts = array();
			foreach ( $block['innerBlocks'] as $ib ) {
				$parts[] = self::render_block_to_markdown( $ib );
			}
			$inner_text = implode( "\n\n", array_filter( $parts ) );
		} else {
			$inner_text = preg_replace( '/<summary[^>]*>.*?<\/summary>/is', '', $block['innerHTML'] );
			$inner_text = self::html_to_clean_markdown( $inner_text );
		}

		if ( ! empty( $summary ) ) {
			return '### ' . trim( $summary ) . "\n\n" . trim( $inner_text );
		}

		return trim( $inner_text );
	}

	/**
	 * Convertit du HTML inline/paragraphe en Markdown propre.
	 *
	 * @param string $html
	 * @return string
	 */
	public static function html_to_clean_markdown( $html ) {
		if ( empty( trim( $html ) ) ) {
			return '';
		}

		// Remplacer les liens : <a href="url">texte</a> -> [texte](url)
		$html = preg_replace_callback( '/<a\s+[^>]*href=["\']([^"\']+)["\'][^>]*>(.*?)<\/a>/is', function( $m ) {
			$url  = $m[1];
			$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $m[2] ) ) );
			return ! empty( $text ) ? '[' . $text . '](' . $url . ')' : '';
		}, $html );

		// Remplacer gras / strong : <strong>texte</strong> ou <b>texte</b> -> **texte**
		$html = preg_replace( '/<(strong|b)[^>]*>(.*?)<\/(strong|b)>/is', '**$2**', $html );

		// Remplacer italique : <em>texte</em> ou <i>texte</i> -> *texte*
		$html = preg_replace( '/<(em|i)[^>]*>(.*?)<\/(em|i)>/is', '*$2*', $html );

		// Remplacer code inline : <code>texte</code> -> `texte`
		$html = preg_replace( '/<code[^>]*>(.*?)<\/code>/is', '`$1`', $html );

		// Remplacer retours à la ligne <br> -> \n
		$html = preg_replace( '/<br\s*\/?>/i', "\n", $html );

		// Nettoyer les shortcodes (Visual Composer, Uncode, caption, etc.) en conservant le contenu texte interne
		$html = preg_replace( '/\[\/?(?:vc_|uncode_|caption)[^\]]*\]/i', '', $html );

		// Nettoyer tous les autres tags HTML restants
		$clean = wp_strip_all_tags( $html );

		// Décoder les entités HTML (&nbsp;, &amp;, etc.)
		$clean = html_entity_decode( $clean, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		// Nettoyer les espaces multiples tout en préservant les sauts de ligne
		$lines = explode( "\n", $clean );
		$lines = array_map( function( $l ) {
			return trim( preg_replace( '/[ \t]+/', ' ', $l ) );
		}, $lines );

		return trim( implode( "\n", $lines ) );
	}

	/**
	 * Construit le bloc YAML Frontmatter.
	 *
	 * @param array $data
	 * @return string
	 */
	public static function build_yaml_frontmatter( $data ) {
		$yaml = "---\n";
		foreach ( $data as $key => $val ) {
			if ( is_int( $val ) || is_float( $val ) ) {
				$yaml .= sprintf( "%s: %s\n", $key, $val );
			} elseif ( is_bool( $val ) ) {
				$yaml .= sprintf( "%s: %s\n", $key, $val ? 'true' : 'false' );
			} else {
				// Échapper les guillemets et retours chariots
				$clean_val = str_replace( array( '"', "\n", "\r" ), array( '\"', ' ', '' ), (string) $val );
				$yaml .= sprintf( "%s: \"%s\"\n", $key, $clean_val );
			}
		}
		$yaml .= '---';
		return $yaml;
	}

	/**
	 * Analyse les statistiques sémantiques et structurelles du contenu.
	 *
	 * @param string  $body
	 * @param WP_Post $post
	 * @return array
	 */
	public static function analyze_content_stats( $body, $post ) {
		// Nombre de mots réels
		$word_count = (int) str_word_count( wp_strip_all_tags( $body ) );

		// Analyse des titres (H1, H2, H3)
		$h1_titles = array();
		$h2_titles = array();
		$h3_titles = array();

		$lines = explode( "\n", $body );
		foreach ( $lines as $line ) {
			$trimmed = trim( $line );
			if ( preg_match( '/^#\s+(.+)$/', $trimmed, $m ) ) {
				$h1_titles[] = trim( $m[1] );
			} elseif ( preg_match( '/^##\s+(.+)$/', $trimmed, $m ) ) {
				$h2_titles[] = trim( $m[1] );
			} elseif ( preg_match( '/^###\s+(.+)$/', $trimmed, $m ) ) {
				$h3_titles[] = trim( $m[1] );
			}
		}

		// Analyse des images
		$images      = array();
		$missing_alt = 0;
		if ( preg_match_all( '/!\[(.*?)\]\((.*?)\)/', $body, $img_matches, PREG_SET_ORDER ) ) {
			foreach ( $img_matches as $im ) {
				$alt = trim( $im[1] );
				$src = trim( $im[2] );
				if ( empty( $alt ) ) {
					$missing_alt++;
				}
				$images[] = array(
					'src' => $src,
					'alt' => $alt,
				);
			}
		}

		// Analyse des liens
		$site_url       = home_url();
		$internal_links = array();
		$external_links = array();
		if ( preg_match_all( '/(?<!!)\[(.*?)\]\((https?:\/\/[^\s\)]+)\)/i', $body, $link_matches, PREG_SET_ORDER ) ) {
			foreach ( $link_matches as $lm ) {
				$anchor = trim( $lm[1] );
				$url    = trim( $lm[2] );
				if ( 0 === strpos( $url, $site_url ) || 0 === strpos( $url, '/' ) ) {
					$internal_links[] = array(
						'url'    => $url,
						'anchor' => $anchor,
					);
				} else {
					$external_links[] = array(
						'url'    => $url,
						'anchor' => $anchor,
					);
				}
			}
		}

		return array(
			'word_count'           => $word_count,
			'h1_count'             => count( $h1_titles ),
			'h1_text'              => ! empty( $h1_titles ) ? $h1_titles[0] : '',
			'h2_count'             => count( $h2_titles ),
			'h2_titles'            => $h2_titles,
			'h3_count'             => count( $h3_titles ),
			'images'               => array(
				'total'       => count( $images ),
				'missing_alt' => $missing_alt,
				'list'        => $images,
			),
			'link_count'           => count( $internal_links ) + count( $external_links ),
			'internal_links_count' => count( $internal_links ),
			'external_links'       => array_column( $external_links, 'url' ),
			'link_map'             => $internal_links,
		);
	}
}
