<?php
/**
 * Générateur conforme des fichiers racine llms.txt et llms-full.txt (standard llmstxt.org).
 * N'inclut strictement QUE les contenus indexables selon Yoast SEO.
 *
 * @package Geo_LLMS_Txt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Geo_LLMS_Generator {

	/**
	 * Génère et sauvegarde llms.txt et llms-full.txt à la racine du site.
	 *
	 * @return array
	 */
	public static function generate_and_save_all() {
		$post_types = Geo_LLMS_Storage::get_supported_post_types();

		// Nettoyer les sous-dossiers vides ou de CPT exclus (ex: uncodeblock)
		Geo_LLMS_Storage::cleanup_directories( $post_types );

		// Récupérer les pages hiérarchiques par menu_order, et les autres contenus par date décroissante (les plus récents d'abord)
		$raw_posts = array();
		if ( in_array( 'page', $post_types, true ) ) {
			$pages = get_posts( array(
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'menu_order title',
				'order'          => 'ASC',
			) );
			$raw_posts = array_merge( $raw_posts, $pages );
		}

		$other_types = array_values( array_diff( $post_types, array( 'page' ) ) );
		if ( ! empty( $other_types ) ) {
			$others = get_posts( array(
				'post_type'      => $other_types,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'date',
				'order'          => 'DESC',
			) );
			$raw_posts = array_merge( $raw_posts, $others );
		}

		if ( empty( $raw_posts ) ) {
			return array(
				'llms_txt'      => false,
				'llms_full_txt' => false,
			);
		}

		// Filtrer STRICTEMENT les contenus indexables selon Yoast SEO
		$posts = array();
		foreach ( $raw_posts as $p ) {
			if ( Geo_LLMS_Yoast_Reader::is_post_indexable( $p ) ) {
				$posts[] = $p;
			}
		}

		if ( empty( $posts ) ) {
			return array(
				'llms_txt'      => false,
				'llms_full_txt' => false,
			);
		}

		$post_ids = wp_list_pluck( $posts, 'ID' );
		$seo_map  = Geo_LLMS_Yoast_Reader::get_batch_seo_data( $post_ids );

		// Regrouper par post_type
		$grouped = array();
		foreach ( $posts as $post ) {
			$type = $post->post_type;
			if ( ! isset( $grouped[ $type ] ) ) {
				$grouped[ $type ] = array();
			}
			$grouped[ $type ][] = $post;
		}

		// 1. Construire llms.txt (index hiérarchique épuré)
		$llms_content = self::build_llms_txt( $grouped, $seo_map );
		$path_llms    = Geo_LLMS_Storage::get_llms_txt_path();
		$ok_llms      = Geo_LLMS_Storage::write_root_file( $path_llms, $llms_content );

		// 2. Construire llms-full.txt (concaténation complète des contenus indexables)
		$llms_full_content = self::build_llms_full_txt( $posts, $seo_map );
		$path_full         = Geo_LLMS_Storage::get_llms_full_txt_path();
		$ok_full           = Geo_LLMS_Storage::write_root_file( $path_full, $llms_full_content );

		return array(
			'llms_txt'      => $ok_llms,
			'llms_full_txt' => $ok_full,
		);
	}

	/**
	 * Construit le contenu de llms.txt selon la norme llmstxt.org.
	 *
	 * @param array $grouped
	 * @param array $seo_map
	 * @return string
	 */
	private static function build_llms_txt( $grouped, $seo_map ) {
		$site_name = get_bloginfo( 'name' );
		$site_desc = get_bloginfo( 'description' );

		// Prioriser la meta description Yoast de la page d'accueil si elle existe (souvent plus riche que le slogan WP)
		$front_id = (int) get_option( 'page_on_front' );
		if ( $front_id > 0 && ! empty( $seo_map[ $front_id ]['meta_description'] ) ) {
			$site_desc = trim( preg_replace( '/\s+/', ' ', $seo_map[ $front_id ]['meta_description'] ) );
		}

		// Plafonds pour garder un llms.txt concis et exploitable par les LLMs (< 50 Ko)
		$max_posts          = (int) apply_filters( 'geo_llms_txt_max_posts', 30 );
		$max_cpt            = (int) apply_filters( 'geo_llms_txt_max_cpt_items', 20 );
		$optional_threshold = (int) apply_filters( 'geo_llms_txt_optional_cpt_threshold', 35 );
		$seen_desc          = array();

		$lines   = array();
		$lines[] = '# ' . $site_name;
		$lines[] = '';
		$lines[] = '> ' . $site_desc;
		$lines[] = '';

		// Section Pages & Offres (toutes les pages indexables)
		if ( ! empty( $grouped['page'] ) ) {
			$lines[] = '## Pages & Services';
			$lines[] = '';
			foreach ( $grouped['page'] as $p ) {
				$lines[] = self::format_llms_entry( $p, $seo_map, $seen_desc );
			}
			$lines[] = '';
		}

		// Section Articles & Guides (les N plus récents)
		if ( ! empty( $grouped['post'] ) ) {
			$lines[] = '## Recent Articles & Guides';
			$lines[] = '';
			$posts_slice = $max_posts > 0 ? array_slice( $grouped['post'], 0, $max_posts ) : $grouped['post'];
			foreach ( $posts_slice as $p ) {
				$lines[] = self::format_llms_entry( $p, $seo_map, $seen_desc );
			}
			$lines[] = '';
		}

		// Séparer les CPT stratégiques (peu nombreux, ex: Expertises, Cas clients) des CPT volumineux (flux/archives -> Optional)
		$optional_entries = array();
		foreach ( $grouped as $pt => $items ) {
			if ( in_array( $pt, array( 'page', 'post' ), true ) ) {
				continue;
			}

			$pt_obj      = get_post_type_object( $pt );
			$label       = $pt_obj ? $pt_obj->labels->name : ucfirst( $pt );
			$items_slice = $max_cpt > 0 ? array_slice( $items, 0, $max_cpt ) : $items;

			$is_optional = count( $items ) > $optional_threshold;
			$is_optional = (bool) apply_filters( 'geo_llms_txt_is_cpt_optional', $is_optional, $pt, $items );

			if ( $is_optional ) {
				foreach ( $items_slice as $p ) {
					$optional_entries[] = self::format_llms_entry( $p, $seo_map, $seen_desc );
				}
			} else {
				$lines[] = '## ' . $label;
				$lines[] = '';
				foreach ( $items_slice as $p ) {
					$lines[] = self::format_llms_entry( $p, $seo_map, $seen_desc );
				}
				$lines[] = '';
			}
		}

		// Section ## Optional conforme à llmstxt.org pour les flux secondaires
		if ( ! empty( $optional_entries ) ) {
			$lines[] = '## Optional';
			$lines[] = '';
			foreach ( $optional_entries as $entry ) {
				$lines[] = $entry;
			}
			$lines[] = '';
		}

		return implode( "\n", $lines );
	}

	/**
	 * Formate une entrée pour llms.txt : - [Titre](URL.md): Description
	 *
	 * @param WP_Post $post
	 * @param array   $seo_map
	 * @param array   $seen_desc Descriptions déjà utilisées (anti-doublon).
	 * @return string
	 */
	private static function format_llms_entry( $post, $seo_map, &$seen_desc = array() ) {
		$title = html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$url   = Geo_LLMS_Router::get_markdown_url( $post );
		$desc  = '';

		$badge = '';
		if ( 'product' === $post->post_type && class_exists( 'Geo_LLMS_WooCommerce_Reader' ) ) {
			$badge = Geo_LLMS_WooCommerce_Reader::get_llms_summary_badge( $post );
		}

		$prefix_title = '' !== $badge ? sprintf( '- [%s](%s) [%s]', $title, $url, $badge ) : sprintf( '- [%s](%s)', $title, $url );

		if ( isset( $seo_map[ $post->ID ]['meta_description'] ) && ! empty( $seo_map[ $post->ID ]['meta_description'] ) ) {
			$candidate      = preg_replace( '/\s+/', ' ', str_replace( array( "\n", "\r" ), ' ', trim( $seo_map[ $post->ID ]['meta_description'] ) ) );
			$candidate_hash = md5( mb_strtolower( $candidate ) );
			if ( ! isset( $seen_desc[ $candidate_hash ] ) ) {
				$desc = $candidate;
			}
		}

		if ( '' === $desc && ! empty( $post->post_excerpt ) ) {
			$desc = trim( wp_strip_all_tags( $post->post_excerpt ) );
		}

		if ( ! empty( $desc ) ) {
			$desc      = preg_replace( '/\s+/', ' ', str_replace( array( "\n", "\r" ), ' ', $desc ) );
			$desc_hash = md5( mb_strtolower( $desc ) );

			// Éviter de répéter à l'identique une meta description dupliquée en masse
			if ( isset( $seen_desc[ $desc_hash ] ) ) {
				return $prefix_title;
			}
			$seen_desc[ $desc_hash ] = true;

			if ( mb_strlen( $desc ) > 180 ) {
				$desc = rtrim( mb_substr( $desc, 0, 177 ) ) . '...';
			}

			return sprintf( '%s: %s', $prefix_title, $desc );
		}

		return $prefix_title;
	}

	/**
	 * Construit le document complet concaténé llms-full.txt.
	 *
	 * @param array $posts
	 * @param array $seo_map
	 * @return string
	 */
	private static function build_llms_full_txt( $posts, $seo_map ) {
		$site_name = get_bloginfo( 'name' );
		$site_desc = get_bloginfo( 'description' );

		$chunks   = array();
		$chunks[] = sprintf( "# %s — Complete Documentation & Knowledge Base\n\n> %s\n\nGenerated: %s\n", $site_name, $site_desc, current_time( 'Y-m-d H:i:s' ) );

		foreach ( $posts as $post ) {
			$seo_data   = isset( $seo_map[ $post->ID ] ) ? $seo_map[ $post->ID ] : array();
			$conversion = Geo_LLMS_Converter::convert_post_to_markdown( $post, $seo_data );
			$chunks[]   = $conversion['markdown'];
		}

		return implode( "\n---\n\n", $chunks );
	}
}
