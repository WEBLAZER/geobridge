<?php
/**
 * Commandes WP-CLI pour le pilotage et la synchronisation GEO & LLMS.txt.
 *
 * @package Geo_LLMS_Txt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Geo_LLMS_CLI {

	/**
	 * Synchronise les contenus du site vers Markdown, llms.txt et le manifeste privé.
	 *
	 * ## OPTIONS
	 *
	 * [--all]
	 * : Force la régénération complète même si les contenus n'ont pas changé.
	 *
	 * [--post_type=<type>]
	 * : Limite la synchronisation à un type de contenu spécifique (page, post, realisation).
	 *
	 * ## EXEMPLES
	 *
	 *     wp geo sync
	 *     wp geo sync --all
	 *     wp geo sync --post_type=page
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public function sync( $args, $assoc_args ) {
		$force = isset( $assoc_args['all'] );

		if ( ! empty( $assoc_args['post_type'] ) ) {
			$post_types = explode( ',', sanitize_text_field( $assoc_args['post_type'] ) );
		} else {
			$post_types = Geo_LLMS_Telemetry::get_supported_post_types();
		}

		WP_CLI::line( WP_CLI::colorize( '%G== Démarrage de la synchronisation GEO & LLMS.txt ==%n' ) );

		$posts = get_posts( array(
			'post_type'      => $post_types,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		) );

		if ( empty( $posts ) ) {
			WP_CLI::warning( 'Aucun contenu publié trouvé pour les post types spécifiés.' );
			return;
		}

		$total   = count( $posts );
		$updated = 0;
		$skipped = 0;
		$noindex = 0;

		$progress = \WP_CLI\Utils\make_progress_bar( 'Conversion Markdown', $total );

		foreach ( $posts as $post ) {
			if ( ! Geo_LLMS_Yoast_Reader::is_post_indexable( $post ) ) {
				Geo_LLMS_Sync_Manager::sync_single_post( $post, true ); // Supprime le .md si existant
				$noindex++;
			} else {
				$synced = Geo_LLMS_Sync_Manager::sync_single_post( $post, $force );
				if ( $synced ) {
					$updated++;
				} else {
					$skipped++;
				}
			}
			$progress->tick();
		}

		$progress->finish();

		WP_CLI::line( sprintf( 'Fichiers Markdown : %d mis à jour, %d inchangés, %d exclus (noindex).', $updated, $skipped, $noindex ) );

		// Régénérer le fichier de contexte global
		WP_CLI::log( 'Mise à jour de site-context.json...' );
		$manifest = Geo_LLMS_Telemetry::build_and_save_manifest();
		if ( ! empty( $manifest ) ) {
			WP_CLI::success( sprintf( 'Fichier de contexte généré : %s (%d contenus)', Geo_LLMS_Storage::get_context_path(), count( $manifest['nodes'] ) ) );
		}

		// Régénérer llms.txt et llms-full.txt
		WP_CLI::log( 'Génération de llms.txt et llms-full.txt...' );
		$llms_result = Geo_LLMS_Generator::generate_and_save_all();

		if ( $llms_result['llms_txt'] ) {
			WP_CLI::success( 'Fichier racine /llms.txt généré avec succès.' );
		}
		if ( $llms_result['llms_full_txt'] ) {
			WP_CLI::success( 'Fichier racine /llms-full.txt généré avec succès.' );
		}

		WP_CLI::success( 'Synchronisation GEO & LLMS.txt terminée avec succès !' );
	}

	/**
	 * Importe un fichier CSV Google Search Console (Pages.csv) pour mettre à jour les métriques de trafic.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Chemin vers le fichier Pages.csv de Search Console.
	 *
	 * ## EXEMPLES
	 *
	 *     wp geo import-gsc /chemin/vers/Pages.csv
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public function import_gsc( $args, $assoc_args ) {
		if ( empty( $args[0] ) ) {
			WP_CLI::error( 'Veuillez spécifier le chemin vers le fichier Pages.csv.' );
		}

		$csv_file = $args[0];
		WP_CLI::line( sprintf( 'Importation des données Search Console depuis : %s', $csv_file ) );

		$res = Geo_LLMS_Telemetry::import_search_console_csv( $csv_file );
		if ( is_wp_error( $res ) ) {
			WP_CLI::error( $res->get_error_message() );
		}

		WP_CLI::success( sprintf(
			'Import réussi ! %d pages importées (%d clics, %d impressions).',
			$res['total_pages'],
			$res['total_clicks'],
			$res['total_impressions']
		) );

		WP_CLI::log( 'Rafraîchissement du manifeste JSON...' );
		Geo_LLMS_Telemetry::build_and_save_manifest();
		WP_CLI::success( 'Manifeste de télémétrie mis à jour avec les métriques fraîches.' );
	}

	/**
	 * Affiche l'état de synchronisation et les statistiques du plugin.
	 *
	 * ## EXEMPLES
	 *
	 *     wp geo status
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public function status( $args, $assoc_args ) {
		WP_CLI::line( WP_CLI::colorize( '%G== Diagnostic & État GEO & LLMS.txt ==%n' ) );

		$post_types = Geo_LLMS_Telemetry::get_supported_post_types();
		$table_data = array();

		foreach ( $post_types as $pt ) {
			$posts = get_posts( array(
				'post_type'      => $pt,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			) );

			$count = count( $posts );
			$indexable_count = 0;
			foreach ( $posts as $pid ) {
				if ( Geo_LLMS_Yoast_Reader::is_post_indexable( $pid ) ) {
					$indexable_count++;
				}
			}

			$dir = trailingslashit( Geo_LLMS_Storage::get_base_upload_dir() ) . $pt;
			$md_count = 0;
			if ( file_exists( $dir ) ) {
				$files    = glob( $dir . '/*.md' );
				$md_count = is_array( $files ) ? count( $files ) : 0;
			}

			$table_data[] = array(
				'Type de contenu' => $pt,
				'Publiés'         => $count,
				'Indexables'      => $indexable_count,
				'Fichiers .md'    => $md_count,
				'Statut'          => ( $indexable_count === $md_count ) ? 'OK' : 'À resynchroniser',
			);
		}

		\WP_CLI\Utils\format_items( 'table', $table_data, array( 'Type de contenu', 'Publiés', 'Indexables', 'Fichiers .md', 'Statut' ) );

		// Vérification des fichiers racine
		WP_CLI::line( '' );
		WP_CLI::line( WP_CLI::colorize( '%B-- Fichiers Système & GEO --%n' ) );

		$llms_file = Geo_LLMS_Storage::get_llms_txt_path();
		if ( file_exists( $llms_file ) ) {
			WP_CLI::line( sprintf( 'llms.txt       : Présent (%s, modifié le %s)', size_format( filesize( $llms_file ) ), gmdate( 'Y-m-d H:i:s', filemtime( $llms_file ) ) ) );
		} else {
			WP_CLI::warning( 'llms.txt       : Absent' );
		}

		$full_file = Geo_LLMS_Storage::get_llms_full_txt_path();
		if ( file_exists( $full_file ) ) {
			WP_CLI::line( sprintf( 'llms-full.txt  : Présent (%s, modifié le %s)', size_format( filesize( $full_file ) ), gmdate( 'Y-m-d H:i:s', filemtime( $full_file ) ) ) );
		} else {
			WP_CLI::warning( 'llms-full.txt  : Absent' );
		}

		$context_file = Geo_LLMS_Storage::get_context_path();
		if ( file_exists( $context_file ) ) {
			WP_CLI::line( sprintf( 'site-context.json : Présent (%s, modifié le %s)', size_format( filesize( $context_file ) ), gmdate( 'Y-m-d H:i:s', filemtime( $context_file ) ) ) );
		} else {
			WP_CLI::warning( 'site-context.json : Absent' );
		}

		// Search Console Overview
		$perf = get_option( 'ai_seo_site_performance', array() );
		if ( ! empty( $perf['last_updated'] ) ) {
			WP_CLI::line( sprintf(
				'Performance    : %d clics, %d impressions, %d vues, %d sessions (Source : %s, MAJ : %s)',
				isset( $perf['last_30_days_clicks'] ) ? $perf['last_30_days_clicks'] : 0,
				isset( $perf['last_30_days_impressions'] ) ? $perf['last_30_days_impressions'] : 0,
				isset( $perf['last_30_days_pageviews'] ) ? $perf['last_30_days_pageviews'] : 0,
				isset( $perf['last_30_days_sessions'] ) ? $perf['last_30_days_sessions'] : 0,
				isset( $perf['source'] ) ? $perf['source'] : 'Inconnue',
				$perf['last_updated']
			) );
		}

		// Yoast Table check
		$has_yoast = Geo_LLMS_Yoast_Reader::table_exists();
		WP_CLI::line( sprintf( 'Yoast Indexable: %s', $has_yoast ? 'Connecté (wpha_yoast_indexable)' : 'Non détecté (fallback postmeta)' ) );
	}

	/**
	 * Synchronise les métriques de trafic en direct depuis Google Site Kit (Search Console + GA4).
	 *
	 * ## EXEMPLES
	 *
	 *     wp geo sync_sitekit
	 *
	 * @param array $args
	 * @param array $assoc_args
	 */
	public function sync_sitekit( $args, $assoc_args ) {
		WP_CLI::line( WP_CLI::colorize( '%G== Synchronisation en direct avec Google Site Kit ==%n' ) );

		$result = Geo_LLMS_Telemetry::sync_sitekit_data();

		if ( is_wp_error( $result ) ) {
			WP_CLI::error( 'Erreur Site Kit : ' . $result->get_error_message() );
			return;
		}

		WP_CLI::success( sprintf(
			'Synchronisation réussie : %d URLs mises à jour (%d clics, %d impressions, %d vues, %d sessions).',
			$result['total_pages'],
			$result['total_clicks'],
			$result['total_impressions'],
			$result['total_pageviews'],
			$result['total_sessions']
		) );

		WP_CLI::log( 'Reconstruction du manifeste de télémétrie...' );
		$manifest = Geo_LLMS_Telemetry::build_and_save_manifest();
		if ( ! empty( $manifest ) ) {
			WP_CLI::success( 'Manifeste JSON mis à jour avec les métriques Site Kit.' );
		}
	}
}

WP_CLI::add_command( 'geo', 'Geo_LLMS_CLI' );
