<?php
/**
 * Générateur et gestionnaire de la télémétrie SEO privée (manifeste.json).
 * Intègre la topologie complète des silos, le graphe des liens entrants et les métriques de performance.
 *
 * @package Geo_LLMS_Txt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Geo_LLMS_Telemetry {

	/**
	 * Cache en mémoire des performances par page.
	 *
	 * @var array|null
	 */
	private static $page_performance_map = null;

	/**
	 * Post types publics à inclure dans l'analyse et la télémétrie GEO.
	 * Détecte automatiquement tous les Custom Post Types publics déclarés sur le site.
	 *
	 * @return array
	 */
	public static function get_supported_post_types() {
		$args = array(
			'public'   => true,
			'_builtin' => false,
		);
		$custom_types = get_post_types( $args, 'names' );

		// CPT internes ou techniques WordPress / Page Builders à exclure
		$excluded = array(
			'attachment',
			'revision',
			'nav_menu_item',
			'custom_css',
			'customize_changeset',
			'oembed_cache',
			'user_request',
			'wp_block',
			'wp_template',
			'wp_template_part',
			'wp_global_styles',
			'wp_navigation',
			'uncodeblock',
			'vc_grid_item',
			'elementor_library',
			'et_pb_layout',
			'wpcf7_contact_form',
		);

		$cpts = array();
		foreach ( $custom_types as $cpt ) {
			if ( ! in_array( $cpt, $excluded, true ) ) {
				$cpts[] = $cpt;
			}
		}

		$all_types = array_unique( array_merge( array( 'page', 'post' ), $cpts ) );

		return apply_filters( 'geo_llms_supported_post_types', $all_types );
	}

	/**
	 * Génère l'intégralité du manifeste JSON et le sauvegarde sur disque.
	 *
	 * @return array Le manifeste généré.
	 */
	public static function build_and_save_manifest() {
		$post_types = self::get_supported_post_types();

		$posts = get_posts( array(
			'post_type'      => $post_types,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'post_type date',
			'order'          => 'DESC',
		) );

		if ( empty( $posts ) ) {
			return array();
		}

		$post_ids = wp_list_pluck( $posts, 'ID' );
		$seo_map  = Geo_LLMS_Yoast_Reader::get_batch_seo_data( $post_ids );

		// Précharger la map de performance (Search Console)
		self::init_page_performance_map();

		// Passe 1 : Convertir le contenu et construire la cartographie inversée des liens entrants
		$conversions   = array();
		$site_url      = home_url();
		$incoming_graph = array();

		foreach ( $posts as $p ) {
			$seo_data           = isset( $seo_map[ $p->ID ] ) ? $seo_map[ $p->ID ] : array();
			$conversions[ $p->ID ] = Geo_LLMS_Converter::convert_post_to_markdown( $p, $seo_data );

			// Analyser les liens sortants pour construire le graphe entrant
			$out_links = $conversions[ $p->ID ]['stats']['link_map'];
			foreach ( $out_links as $link ) {
				$target_path = self::normalize_url_path( $link['url'], $site_url );
				if ( ! empty( $target_path ) ) {
					if ( ! isset( $incoming_graph[ $target_path ] ) ) {
						$incoming_graph[ $target_path ] = array();
					}
					$incoming_graph[ $target_path ][] = array(
						'id'     => $p->ID,
						'slug'   => $p->post_name,
						'title'  => html_entity_decode( get_the_title( $p ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
						'anchor' => $link['anchor'],
					);
				}
			}
		}

		// Indexer les pages par ID pour construire la hiérarchie des silos
		$pages_by_id = array();
		foreach ( $posts as $p ) {
			if ( 'page' === $p->post_type ) {
				$pages_by_id[ $p->ID ] = $p;
			}
		}

		// Passe 2 : Construire chaque nœud avec la topologie de silo et les liens entrants
		$nodes = array();
		foreach ( $posts as $post ) {
			$seo_data    = isset( $seo_map[ $post->ID ] ) ? $seo_map[ $post->ID ] : array();
			$conversion  = $conversions[ $post->ID ];
			$target_path = self::normalize_url_path( get_permalink( $post ), $site_url );

			$in_links = isset( $incoming_graph[ $target_path ] ) ? $incoming_graph[ $target_path ] : array();

			$nodes[] = self::build_single_node( $post, $seo_data, $conversion, $pages_by_id, $in_links );
		}

		$manifest = array(
			'site_info'  => array(
				'name'                => get_bloginfo( 'name' ),
				'tagline'             => get_bloginfo( 'description' ),
				'url'                 => home_url(),
				'export_date'         => current_time( 'Y-m-d H:i:s' ),
				'generator'           => 'geo-llms-txt v' . GEO_LLMS_VERSION,
				'total_nodes'         => count( $nodes ),
				'performance_summary' => self::get_performance_overview(),
			),
			'taxonomies' => self::get_global_taxonomies(),
			'nodes'      => $nodes,
		);

		Geo_LLMS_Storage::save_manifest( $manifest );

		return $manifest;
	}

	/**
	 * Construit le nœud d'un post avec sa topologie de silo complète.
	 *
	 * @param WP_Post $post
	 * @param array   $seo_data
	 * @param array   $conversion
	 * @param array   $pages_by_id
	 * @param array   $incoming_links
	 * @return array
	 */
	public static function build_single_node( $post, $seo_data = array(), $conversion = array(), $pages_by_id = array(), $incoming_links = array() ) {
		if ( empty( $seo_data ) ) {
			$seo_data = Geo_LLMS_Yoast_Reader::get_post_seo_data( $post->ID );
		}

		if ( empty( $conversion ) ) {
			$conversion = Geo_LLMS_Converter::convert_post_to_markdown( $post, $seo_data );
		}

		$is_indexable = isset( $seo_data['is_indexable'] ) ? (bool) $seo_data['is_indexable'] : Geo_LLMS_Yoast_Reader::is_post_indexable( $post );
		$stats        = $conversion['stats'];

		$md_path     = Geo_LLMS_Storage::get_post_markdown_path( $post );
		$rel_md_path = str_replace( ABSPATH, '', $md_path );

		// Construction du Silo & Taxonomies
		$silo_info = self::extract_silo_info( $post, $pages_by_id );

		$permalink   = get_permalink( $post );
		$performance = self::get_single_page_performance( $permalink );

		return array(
			'id'           => (int) $post->ID,
			'title'        => html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'url'          => $permalink,
			'dates'        => array(
				'published' => get_the_date( 'Y-m-d H:i:s', $post ),
				'modified'  => get_the_modified_date( 'Y-m-d H:i:s', $post ),
			),
			'slug'         => $post->post_name,
			'type'         => $post->post_type,
			'is_indexable' => $is_indexable,
			'silo'         => $silo_info,
			'taxonomies'   => $silo_info['taxonomies'],
			'seo'          => array(
				'metadesc'            => ! empty( $seo_data['meta_description'] ) ? $seo_data['meta_description'] : '',
				'title'               => ! empty( $seo_data['title'] ) ? $seo_data['title'] : get_the_title( $post ),
				'focus_keyword'       => ! empty( $seo_data['focus_keyword'] ) ? $seo_data['focus_keyword'] : '',
				'focus_keyword_score' => $seo_data['focus_keyword_score'],
				'readability_score'   => $seo_data['readability_score'],
				'content_score'       => ! empty( $seo_data['content_score'] ) ? $seo_data['content_score'] : '',
				'is_cornerstone'      => ! empty( $seo_data['is_cornerstone'] ),
				'meta-robots-noindex' => ! empty( $seo_data['meta-robots-noindex'] ) ? $seo_data['meta-robots-noindex'] : ( $is_indexable ? '0' : '1' ),
			),
			'performance'  => $performance,
			'stats'        => array(
				'word_count'           => $stats['word_count'],
				'h1_count'             => $stats['h1_count'],
				'h1_text'              => $stats['h1_text'],
				'h2_count'             => $stats['h2_count'],
				'h2_titles'            => $stats['h2_titles'],
				'h3_count'             => $stats['h3_count'],
				'images'               => array(
					'total'       => $stats['images']['total'],
					'missing_alt' => $stats['images']['missing_alt'],
				),
				'link_count'           => $stats['link_count'],
				'link_map'             => $stats['link_map'],
				'external_links'       => $stats['external_links'],
				'incoming_links_count' => count( $incoming_links ),
				'incoming_links'       => $incoming_links,
			),
			'markdown'     => $is_indexable ? array(
				'file'     => $rel_md_path,
				'url'      => Geo_LLMS_Storage::get_post_markdown_url( $post ),
				'endpoint' => home_url( '/' . $post->post_name . '.md' ),
			) : null,
		);
	}

	/**
	 * Calcule la structure de silo (arborescence parent/enfants/sœurs et catégories).
	 *
	 * @param WP_Post $post
	 * @param array   $pages_by_id
	 * @return array
	 */
	private static function extract_silo_info( $post, $pages_by_id ) {
		$info = array(
			'silo_path'        => '',
			'parent_slug'      => null,
			'parent_title'     => null,
			'children'         => array(),
			'siblings'         => array(),
			'primary_category' => null,
			'taxonomies'       => array(
				'categories' => array(),
				'tags'       => array(),
			),
		);

		if ( 'page' === $post->post_type ) {
			// Calcul du fil d'Ariane de la page
			$ancestors = get_post_ancestors( $post->ID );
			$path_parts = array();

			if ( ! empty( $ancestors ) ) {
				$ancestors = array_reverse( $ancestors );
				foreach ( $ancestors as $aid ) {
					$path_parts[] = html_entity_decode( get_the_title( $aid ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				}
				$parent_id = end( $ancestors );
				$info['parent_slug']  = get_post_field( 'post_name', $parent_id );
				$info['parent_title'] = html_entity_decode( get_the_title( $parent_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}

			$path_parts[] = html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$info['silo_path'] = implode( ' > ', $path_parts );

			// Enfants directs
			foreach ( $pages_by_id as $pid => $p ) {
				if ( (int) $p->post_parent === (int) $post->ID ) {
					$info['children'][] = array(
						'id'    => $p->ID,
						'slug'  => $p->post_name,
						'title' => html_entity_decode( get_the_title( $p ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					);
				}
				// Sœurs du même niveau
				if ( (int) $p->post_parent === (int) $post->post_parent && (int) $p->ID !== (int) $post->ID ) {
					$info['siblings'][] = array(
						'id'    => $p->ID,
						'slug'  => $p->post_name,
						'title' => html_entity_decode( get_the_title( $p ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
					);
				}
			}
		} elseif ( 'post' === $post->post_type ) {
			// Taxonomies de l'article
			$post_cats = get_the_category( $post->ID );
			if ( ! empty( $post_cats ) && ! is_wp_error( $post_cats ) ) {
				$info['taxonomies']['categories'] = wp_list_pluck( $post_cats, 'name' );
			}
			$post_tags = get_the_tags( $post->ID );
			if ( ! empty( $post_tags ) && ! is_wp_error( $post_tags ) ) {
				$info['taxonomies']['tags'] = wp_list_pluck( $post_tags, 'name' );
			}

			// Catégorie principale Yoast
			$primary_cat_id = get_post_meta( $post->ID, '_yoast_wpseo_primary_category', true );
			if ( $primary_cat_id ) {
				$pcat = get_term( $primary_cat_id, 'category' );
				if ( $pcat && ! is_wp_error( $pcat ) ) {
					$info['primary_category'] = $pcat->name;
				}
			}

			if ( empty( $info['primary_category'] ) && ! empty( $info['taxonomies']['categories'] ) ) {
				$info['primary_category'] = $info['taxonomies']['categories'][0];
			}

			$info['silo_path'] = 'Blog > ' . ( $info['primary_category'] ? $info['primary_category'] . ' > ' : '' ) . html_entity_decode( get_the_title( $post ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		return $info;
	}

	/**
	 * Normalise un chemin d'URL pour le graphe de maillage interne.
	 *
	 * @param string $url
	 * @param string $site_url
	 * @return string|null
	 */
	private static function normalize_url_path( $url, $site_url ) {
		$url = strtolower( trim( $url ) );
		$site_url = strtolower( trim( $site_url ) );

		if ( 0 === strpos( $url, $site_url ) ) {
			$path = substr( $url, strlen( $site_url ) );
		} elseif ( 0 === strpos( $url, '/' ) ) {
			$path = $url;
		} else {
			return null;
		}

		// Retirer ancre éventuelle (#...) et query string (?...)
		$path = preg_replace( '/[#?].*$/', '', $path );
		$path = trim( $path, '/' );

		return ! empty( $path ) ? '/' . $path . '/' : '/';
	}

	/**
	 * Importe un fichier CSV de Search Console (Pages.csv) pour mettre à jour les métriques de trafic.
	 *
	 * @param string $csv_file_path
	 * @return array|WP_Error
	 */
	public static function import_search_console_csv( $csv_file_path ) {
		if ( ! file_exists( $csv_file_path ) || ! is_readable( $csv_file_path ) ) {
			return new WP_Error( 'file_not_found', 'Fichier CSV introuvable ou illisible : ' . $csv_file_path );
		}

		$lines = file( $csv_file_path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		if ( empty( $lines ) ) {
			return new WP_Error( 'empty_csv', 'Le fichier CSV est vide.' );
		}

		// Ignorer la ligne d'en-tête
		array_shift( $lines );

		$pages       = array();
		$tot_clicks  = 0;
		$tot_impress = 0;

		foreach ( $lines as $line ) {
			$row = str_getcsv( $line, ',' );
			if ( count( $row ) < 4 ) {
				continue;
			}

			$url         = trim( $row[0] );
			$clicks      = (int) str_replace( array( ' ', "\xC2\xA0" ), '', $row[1] );
			$impressions = (int) str_replace( array( ' ', "\xC2\xA0" ), '', $row[2] );
			$ctr         = trim( $row[3] );

			$tot_clicks  += $clicks;
			$tot_impress += $impressions;

			$pages[] = array(
				'url'         => $url,
				'clicks'      => $clicks,
				'impressions' => $impressions,
				'ctr'         => $ctr,
			);
		}

		$performance_data = array(
			'last_30_days_clicks'      => $tot_clicks,
			'last_30_days_impressions' => $tot_impress,
			'last_updated'             => current_time( 'Y-m-d H:i:s' ),
			'source'                   => 'Search Console CSV (' . basename( $csv_file_path ) . ')',
			'pages'                    => $pages,
		);

		update_option( 'ai_seo_site_performance', $performance_data );
		self::$page_performance_map = null; // Réinitialiser le cache

		return array(
			'total_pages'       => count( $pages ),
			'total_clicks'      => $tot_clicks,
			'total_impressions' => $tot_impress,
		);
	}

	/**
	 * Synchronise automatiquement les métriques de trafic via Google Site Kit (Search Console + GA4).
	 *
	 * @return array|WP_Error
	 */
	public static function sync_sitekit_data() {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1 ) );
		if ( ! empty( $admins ) ) {
			wp_set_current_user( $admins[0]->ID );
		}

		if ( ! class_exists( '\Google\Site_Kit\Plugin' ) ) {
			return new WP_Error( 'sitekit_not_installed', 'Le plugin Google Site Kit n\'est pas installé ou inactif.' );
		}

		try {
			$plugin  = \Google\Site_Kit\Plugin::instance();
			$modules = new \Google\Site_Kit\Core\Modules\Modules( $plugin->context() );

			// 1. Search Console (derniers 28 jours)
			$sc      = $modules->get_module( 'search-console' );
			$sc_rows = $sc->get_data( 'searchanalytics', array(
				'startDate'  => gmdate( 'Y-m-d', strtotime( '-28 days' ) ),
				'endDate'    => gmdate( 'Y-m-d', strtotime( '-2 days' ) ),
				'dimensions' => array( 'page' ),
			) );

			// 2. Google Analytics 4 (derniers 28 jours)
			$ga_pages      = array();
			$tot_pageviews = 0;
			$tot_sessions  = 0;
			try {
				$analytics = $modules->get_module( 'analytics-4' );
				$ga_report = $analytics->get_data( 'report', array(
					'startDate'  => gmdate( 'Y-m-d', strtotime( '-28 days' ) ),
					'endDate'    => gmdate( 'Y-m-d', strtotime( '-2 days' ) ),
					'metrics'    => array(
						array( 'name' => 'screenPageViews' ),
						array( 'name' => 'sessions' ),
					),
					'dimensions' => array( 'pagePath' ),
				) );

				if ( is_object( $ga_report ) && method_exists( $ga_report, 'getRows' ) ) {
					foreach ( (array) $ga_report->getRows() as $r ) {
						$dim_values = $r->getDimensionValues();
						$met_values = $r->getMetricValues();
						$raw_path   = isset( $dim_values[0] ) ? $dim_values[0]->getValue() : '';
						$pv         = isset( $met_values[0] ) ? (int) $met_values[0]->getValue() : 0;
						$sess       = isset( $met_values[1] ) ? (int) $met_values[1]->getValue() : 0;

						$tot_pageviews += $pv;
						$tot_sessions  += $sess;

						$norm_path = '/' . trim( preg_replace( '/[#?].*$/', '', $raw_path ), '/' );
						if ( '/' !== $norm_path ) {
							$norm_path .= '/';
						}
						$ga_pages[ strtolower( $norm_path ) ] = array(
							'pageviews' => $pv,
							'sessions'  => $sess,
						);
					}
				}
			} catch ( \Throwable $e ) {
				// GA4 optionnel si erreur temporaire
			}

			$pages           = array();
			$tot_clicks      = 0;
			$tot_impressions = 0;

			if ( is_array( $sc_rows ) ) {
				foreach ( $sc_rows as $row ) {
					$keys        = $row->getKeys();
					$url         = isset( $keys[0] ) ? $keys[0] : '';
					$clicks      = (int) $row->getClicks();
					$impressions = (int) $row->getImpressions();
					$ctr         = round( $row->getCtr() * 100, 2 ) . '%';
					$position    = round( $row->getPosition(), 1 );

					$tot_clicks      += $clicks;
					$tot_impressions += $impressions;

					// Extraire le path pour associer GA4
					$path      = wp_parse_url( $url, PHP_URL_PATH );
					$norm_path = '/' . trim( (string) $path, '/' );
					if ( '/' !== $norm_path ) {
						$norm_path .= '/';
					}
					$norm_path = strtolower( $norm_path );

					$pageviews = isset( $ga_pages[ $norm_path ]['pageviews'] ) ? $ga_pages[ $norm_path ]['pageviews'] : 0;
					$sessions  = isset( $ga_pages[ $norm_path ]['sessions'] ) ? $ga_pages[ $norm_path ]['sessions'] : 0;

					$pages[] = array(
						'url'         => $url,
						'clicks'      => $clicks,
						'impressions' => $impressions,
						'ctr'         => $ctr,
						'position'    => $position,
						'pageviews'   => $pageviews,
						'sessions'    => $sessions,
					);
				}
			}

			$performance_data = array(
				'last_30_days_clicks'      => $tot_clicks,
				'last_30_days_impressions' => $tot_impressions,
				'last_30_days_pageviews'   => $tot_pageviews,
				'last_30_days_sessions'    => $tot_sessions,
				'last_updated'             => current_time( 'Y-m-d H:i:s' ),
				'source'                   => 'Google Site Kit (Search Console + GA4)',
				'pages'                    => $pages,
			);

			update_option( 'ai_seo_site_performance', $performance_data );
			self::$page_performance_map = null; // Réinitialiser le cache

			return array(
				'total_pages'       => count( $pages ),
				'total_clicks'      => $tot_clicks,
				'total_impressions' => $tot_impressions,
				'total_pageviews'   => $tot_pageviews,
				'total_sessions'    => $tot_sessions,
			);
		} catch ( \Throwable $e ) {
			return new WP_Error( 'sitekit_api_error', $e->getMessage() );
		}
	}

	/**
	 * Charge la table de hachage des performances par page.
	 */
	private static function init_page_performance_map() {
		if ( null !== self::$page_performance_map ) {
			return;
		}

		self::$page_performance_map = array();
		$perf = get_option( 'ai_seo_site_performance', array() );

		if ( isset( $perf['pages'] ) && is_array( $perf['pages'] ) ) {
			foreach ( $perf['pages'] as $p ) {
				if ( isset( $p['url'] ) ) {
					$clean_url = untrailingslashit( strtolower( $p['url'] ) );
					self::$page_performance_map[ $clean_url ] = array(
						'clicks'      => isset( $p['clicks'] ) ? (int) $p['clicks'] : 0,
						'impressions' => isset( $p['impressions'] ) ? (int) $p['impressions'] : 0,
						'ctr'         => isset( $p['ctr'] ) ? $p['ctr'] : '0%',
						'position'    => isset( $p['position'] ) ? $p['position'] : null,
						'pageviews'   => isset( $p['pageviews'] ) ? (int) $p['pageviews'] : 0,
						'sessions'    => isset( $p['sessions'] ) ? (int) $p['sessions'] : 0,
					);
				}
			}
		}
	}

	/**
	 * Retourne les données de performance pour une URL donnée.
	 *
	 * @param string $url
	 * @return array
	 */
	public static function get_single_page_performance( $url ) {
		self::init_page_performance_map();

		$clean_url = untrailingslashit( strtolower( $url ) );

		if ( isset( self::$page_performance_map[ $clean_url ] ) ) {
			return self::$page_performance_map[ $clean_url ];
		}

		return array(
			'clicks'      => 0,
			'impressions' => 0,
			'ctr'         => '0%',
			'position'    => null,
			'pageviews'   => 0,
			'sessions'    => 0,
		);
	}

	/**
	 * Retourne l'affichage condensé du silo pour un post donné.
	 *
	 * @param WP_Post $post
	 * @return string
	 */
	public static function get_post_silo_display( $post ) {
		if ( ! is_a( $post, 'WP_Post' ) ) {
			return '—';
		}

		if ( is_post_type_hierarchical( $post->post_type ) ) {
			$ancestors = get_post_ancestors( $post->ID );
			if ( empty( $ancestors ) ) {
				return '<span style="color:#646970; font-size:12px;">Racine (Niveau 1)</span>';
			}
			$ancestors = array_reverse( $ancestors );
			$titles = array();
			foreach ( $ancestors as $aid ) {
				$titles[] = esc_html( html_entity_decode( get_the_title( $aid ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			}
			return '<span style="font-size:11px; color:#50575e; background:#f0f0f1; padding:2px 6px; border-radius:4px; display:inline-block; max-width:200px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;" title="' . esc_attr( implode( ' > ', $titles ) ) . '">' . implode( ' > ', $titles ) . '</span>';
		}

		// Pour les articles ou CPT non hiérarchiques, chercher la première taxonomie catégorielle
		$taxonomies = get_object_taxonomies( $post->post_type, 'objects' );
		foreach ( $taxonomies as $tax_name => $tax_obj ) {
			if ( $tax_obj->hierarchical || 'category' === $tax_name ) {
				$terms = get_the_terms( $post->ID, $tax_name );
				if ( ! empty( $terms ) && ! is_wp_error( $terms ) ) {
					return '<span style="font-size:11px; color:#1a6296; background:#e7f1f9; padding:2px 6px; border-radius:4px;">' . esc_html( $terms[0]->name ) . '</span>';
				}
			}
		}

		return '<span style="color:#a7aaad;">—</span>';
	}

	/**
	 * Retourne l'aperçu global des performances.
	 *
	 * @return array|string
	 */
	private static function get_performance_overview() {
		return get_option( 'ai_seo_site_performance', 'Site Kit data not synced.' );
	}

	/**
	 * Extrait les taxonomies globales du site.
	 *
	 * @return array
	 */
	private static function get_global_taxonomies() {
		$output = array(
			'categories' => array(),
			'tags'       => array(),
		);

		$categories = get_categories( array( 'hide_empty' => true ) );
		if ( ! empty( $categories ) && ! is_wp_error( $categories ) ) {
			foreach ( $categories as $cat ) {
				$output['categories'][] = array(
					'id'    => $cat->term_id,
					'name'  => $cat->name,
					'slug'  => $cat->slug,
					'count' => $cat->count,
				);
			}
		}

		$tags = get_tags( array( 'hide_empty' => true ) );
		if ( ! empty( $tags ) && ! is_wp_error( $tags ) ) {
			foreach ( $tags as $tag ) {
				$output['tags'][] = array(
					'id'    => $tag->term_id,
					'name'  => $tag->name,
					'slug'  => $tag->slug,
					'count' => $tag->count,
				);
			}
		}

		return $output;
	}

	/**
	 * Charge le fichier de contexte global (site-context.json) s'il existe.
	 *
	 * @return array|null
	 */
	public static function get_site_context() {
		$path = Geo_LLMS_Storage::get_context_path();
		if ( ! file_exists( $path ) ) {
			return null;
		}

		$raw = file_get_contents( $path );
		if ( empty( $raw ) ) {
			return null;
		}

		return json_decode( $raw, true );
	}

	/**
	 * Retourne la liste résumée des contenus indexables pour le tableau de bord.
	 *
	 * @return array
	 */
	public static function get_admin_contents_list() {
		$context = self::get_site_context();
		if ( ! empty( $context ) && ! empty( $context['nodes'] ) ) {
			$list = array();
			foreach ( $context['nodes'] as $node ) {
				if ( empty( $node['is_indexable'] ) ) {
					continue;
				}
				$list[] = array(
					'id'             => $node['id'],
					'title'          => $node['title'],
					'slug'           => $node['slug'],
					'post_type'      => $node['post_type'],
					'permalink'      => $node['permalink'],
					'silo_path'      => isset( $node['silo']['silo_path'] ) ? $node['silo']['silo_path'] : '/',
					'word_count'     => isset( $node['stats']['word_count'] ) ? $node['stats']['word_count'] : 0,
					'incoming_links' => isset( $node['stats']['incoming_links_count'] ) ? $node['stats']['incoming_links_count'] : 0,
					'seo_score'      => isset( $node['seo']['score'] ) ? $node['seo']['score'] : 'na',
					'focus_keyword'  => isset( $node['seo']['focus_keyword'] ) ? $node['seo']['focus_keyword'] : '',
					'clicks'         => isset( $node['performance']['clicks'] ) ? (int) $node['performance']['clicks'] : 0,
					'impressions'    => isset( $node['performance']['impressions'] ) ? (int) $node['performance']['impressions'] : 0,
					'ctr'            => isset( $node['performance']['ctr'] ) ? $node['performance']['ctr'] : '0%',
					'position'       => isset( $node['performance']['position'] ) ? $node['performance']['position'] : null,
					'pageviews'      => isset( $node['performance']['pageviews'] ) ? (int) $node['performance']['pageviews'] : 0,
					'sessions'       => isset( $node['performance']['sessions'] ) ? (int) $node['performance']['sessions'] : 0,
					'md_url'         => home_url( '/' . $node['slug'] . '.md' ),
				);
			}
			return $list;
		}

		return array();
	}
}
