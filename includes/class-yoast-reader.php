<?php
/**
 * Lecteur optimisé des métadonnées SEO issues de Yoast SEO / Yoast SEO Premium.
 *
 * @package Geo_LLMS_Txt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Geo_LLMS_Yoast_Reader {

	/**
	 * Cache en mémoire des options wpseo_titles.
	 *
	 * @var array|null
	 */
	private static $wpseo_titles = null;

	/**
	 * Nom de la table Yoast indexable.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'yoast_indexable';
	}

	/**
	 * Vérifie si la table Yoast indexable existe en base de données.
	 *
	 * @return bool
	 */
	public static function table_exists() {
		static $exists = null;
		if ( null !== $exists ) {
			return $exists;
		}

		global $wpdb;
		$table  = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checking for optional third-party Yoast SEO table.
		$found  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		$exists = ( $found === $table );
		return $exists;
	}

	/**
	 * Récupère les options wpseo_titles avec mise en cache locale.
	 *
	 * @return array
	 */
	public static function get_wpseo_titles() {
		if ( null === self::$wpseo_titles ) {
			self::$wpseo_titles = get_option( 'wpseo_titles', array() );
			if ( ! is_array( self::$wpseo_titles ) ) {
				self::$wpseo_titles = array();
			}
		}
		return self::$wpseo_titles;
	}

	/**
	 * Vérifie si un type de contenu est globalement configuré en noindex dans Yoast.
	 *
	 * @param string $post_type
	 * @return bool True si le type de contenu entier est en noindex.
	 */
	public static function is_post_type_noindex( $post_type ) {
		$titles = self::get_wpseo_titles();
		$key    = 'noindex-' . $post_type;

		if ( isset( $titles[ $key ] ) ) {
			$val = $titles[ $key ];
			return ( true === $val || '1' === $val || 'true' === $val || 1 === $val );
		}

		return false;
	}

	/**
	 * Vérifie si un contenu est une page légale ou utilitaire (Confidentialité, CGV, Panier, Mentions légales...).
	 *
	 * @param WP_Post $post
	 * @return bool
	 */
	public static function is_legal_or_utility_page( $post ) {
		if ( 'page' !== $post->post_type ) {
			return false;
		}

		// 1. Pages officielles WordPress & WooCommerce par ID
		$excluded_ids = array_filter( array_map( 'intval', array(
			get_option( 'wp_page_for_privacy_policy' ),
			get_option( 'woocommerce_terms_page_id' ),
			get_option( 'woocommerce_cart_page_id' ),
			get_option( 'woocommerce_checkout_page_id' ),
			get_option( 'woocommerce_myaccount_page_id' ),
		) ) );

		if ( in_array( (int) $post->ID, $excluded_ids, true ) ) {
			return true;
		}

		// 2. Fallback par slug pour les pages légales classiques (sans option WP native)
		$legal_slugs = array(
			'mentions-legales',
			'mentions',
			'legal',
			'politique-de-confidentialite',
			'confidentialite',
			'privacy-policy',
			'cgv',
			'cgu',
			'conditions-generales-de-vente',
			'conditions-generales-dutilisation',
			'politique-de-cookies',
			'cookies',
		);

		return in_array( $post->post_name, $legal_slugs, true );
	}

	/**
	 * Indique si les règles noindex de Yoast SEO doivent être ignorées pour l'indexation GEO.
	 *
	 * @return bool
	 */
	public static function should_ignore_yoast_noindex() {
		return (bool) get_option( 'geo_llms_ignore_yoast_noindex', false );
	}

	/**
	 * Vérifie si un post est indexable selon les critères de Yoast SEO.
	 *
	 * @param WP_Post|int $post
	 * @return bool True si indexable (pas de noindex), false si noindex.
	 */
	public static function is_post_indexable( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return false;
		}

		// 0. Exclure les pages légales et utilitaires e-commerce du GEO / Markdown
		if ( apply_filters( 'geo_llms_exclude_legal_pages', true ) && self::is_legal_or_utility_page( $post ) ) {
			return false;
		}

		if ( self::should_ignore_yoast_noindex() ) {
			return true;
		}

		// 1. Vérification au niveau du type de contenu global
		if ( self::is_post_type_noindex( $post->post_type ) ) {
			return false;
		}

		// 2. Vérification au niveau du post unitaire (table Yoast indexable)
		if ( self::table_exists() ) {
			global $wpdb;
			$table       = self::get_table_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reading optional third-party Yoast SEO indexable table.
			$noindex_val = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT is_robots_noindex FROM %i WHERE object_type = 'post' AND object_id = %d LIMIT 1",
					$table,
					$post->ID
				)
			);

			if ( null !== $noindex_val && ( '1' === (string) $noindex_val || 1 === (int) $noindex_val ) ) {
				return false;
			}
		}

		// 3. Fallback sur postmeta
		$meta_noindex = get_post_meta( $post->ID, '_yoast_wpseo_meta-robots-noindex', true );
		if ( '1' === (string) $meta_noindex || 1 === (int) $meta_noindex ) {
			return false;
		}

		return true;
	}

	/**
	 * Récupère les métadonnées SEO pour un ensemble de post IDs en une seule requête SQL.
	 *
	 * @param array $post_ids
	 * @return array Indexé par post_id.
	 */
	public static function get_batch_seo_data( $post_ids ) {
		if ( empty( $post_ids ) ) {
			return array();
		}

		global $wpdb;
		$seo_map = array();

		// Initialisation avec les valeurs par défaut
		foreach ( $post_ids as $pid ) {
			$seo_map[ $pid ] = self::get_default_seo_structure();
		}

		if ( self::table_exists() ) {
			$table        = self::get_table_name();
			$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
			$params       = array_merge( array( $table ), array_map( 'intval', $post_ids ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Dynamic IN() placeholders built from %d array for third-party Yoast SEO table.
			$results = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT object_id, object_sub_type, primary_focus_keyword, primary_focus_keyword_score,
					        readability_score, is_cornerstone, title, description,
					        is_robots_noindex, link_count, incoming_link_count, estimated_reading_time_minutes
					 FROM %i
					 WHERE object_type = 'post' AND object_id IN ({$placeholders})",
					$params
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			if ( ! empty( $results ) ) {
				foreach ( $results as $row ) {
					$pid       = (int) $row['object_id'];
					$post_type = $row['object_sub_type'];
					$cpt_noindex = self::is_post_type_noindex( $post_type );
					$row_noindex = ( null !== $row['is_robots_noindex'] && ( '1' === (string) $row['is_robots_noindex'] || 1 === (int) $row['is_robots_noindex'] ) );
					$is_noindex  = ( $cpt_noindex || $row_noindex );

					$seo_map[ $pid ] = array(
						'title'                 => ! empty( $row['title'] ) ? $row['title'] : '',
						'meta_description'      => ! empty( $row['description'] ) ? $row['description'] : '',
						'focus_keyword'         => ! empty( $row['primary_focus_keyword'] ) ? $row['primary_focus_keyword'] : '',
						'focus_keyword_score'   => null !== $row['primary_focus_keyword_score'] ? (int) $row['primary_focus_keyword_score'] : null,
						'readability_score'     => null !== $row['readability_score'] ? (int) $row['readability_score'] : null,
						'content_score'         => null !== $row['primary_focus_keyword_score'] ? (string) $row['primary_focus_keyword_score'] : '',
						'is_cornerstone'        => (bool) $row['is_cornerstone'],
						'meta-robots-noindex'   => $is_noindex ? '1' : '0',
						'is_indexable'          => ! $is_noindex,
						'link_count'            => null !== $row['link_count'] ? (int) $row['link_count'] : 0,
						'incoming_link_count'   => null !== $row['incoming_link_count'] ? (int) $row['incoming_link_count'] : 0,
						'reading_time'          => null !== $row['estimated_reading_time_minutes'] ? (int) $row['estimated_reading_time_minutes'] : null,
					);
				}
			}
		}

		// Fallback sur postmeta pour les posts manquants ou si la table n'existe pas
		foreach ( $post_ids as $pid ) {
			$post = get_post( $pid );
			if ( ! $post ) {
				continue;
			}

			if ( empty( $seo_map[ $pid ]['title'] ) ) {
				$seo_map[ $pid ]['title'] = get_post_meta( $pid, '_yoast_wpseo_title', true );
			}
			if ( empty( $seo_map[ $pid ]['meta_description'] ) ) {
				$seo_map[ $pid ]['meta_description'] = get_post_meta( $pid, '_yoast_wpseo_metadesc', true );
			}
			if ( empty( $seo_map[ $pid ]['focus_keyword'] ) ) {
				$seo_map[ $pid ]['focus_keyword'] = get_post_meta( $pid, '_yoast_wpseo_focuskw', true );
			}
			if ( empty( $seo_map[ $pid ]['content_score'] ) ) {
				$score = get_post_meta( $pid, '_yoast_wpseo_content_score', true );
				$seo_map[ $pid ]['content_score'] = $score ? (string) $score : '';
			}

			// Vérifier noindex si non résolu
			if ( ! isset( $seo_map[ $pid ]['is_indexable'] ) ) {
				$cpt_noindex  = self::is_post_type_noindex( $post->post_type );
				$meta_noindex = get_post_meta( $pid, '_yoast_wpseo_meta-robots-noindex', true );
				$is_noindex   = ( $cpt_noindex || '1' === (string) $meta_noindex );

				$seo_map[ $pid ]['meta-robots-noindex'] = $is_noindex ? '1' : '0';
				$seo_map[ $pid ]['is_indexable']        = ! $is_noindex;
			}
		}

		return $seo_map;
	}

	/**
	 * Récupère les données SEO pour un post unique.
	 *
	 * @param int $post_id
	 * @return array
	 */
	public static function get_post_seo_data( $post_id ) {
		$batch = self::get_batch_seo_data( array( $post_id ) );
		return isset( $batch[ $post_id ] ) ? $batch[ $post_id ] : self::get_default_seo_structure();
	}

	/**
	 * Structure par défaut d'un bloc SEO.
	 *
	 * @return array
	 */
	private static function get_default_seo_structure() {
		return array(
			'title'               => '',
			'meta_description'    => '',
			'focus_keyword'       => '',
			'focus_keyword_score' => null,
			'readability_score'   => null,
			'content_score'       => '',
			'is_cornerstone'      => false,
			'meta-robots-noindex' => '0',
			'is_indexable'        => true,
			'link_count'          => 0,
			'incoming_link_count' => 0,
			'reading_time'        => null,
		);
	}
}
