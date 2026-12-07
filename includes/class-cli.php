<?php
/**
 * Commandes WP-CLI pour le pilotage et la synchronisation GEOBridge.
 *
 * @package Geo_LLMS_Txt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Geo_LLMS_CLI {

	/**
	 * Synchronise les contenus du site vers Markdown, llms.txt et llms-full.txt.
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
			$post_types = Geo_LLMS_Storage::get_supported_post_types();
		}

		WP_CLI::line( WP_CLI::colorize( '%G== Démarrage de la synchronisation GEOBridge ==%n' ) );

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

		// Régénérer llms.txt et llms-full.txt
		WP_CLI::log( 'Génération de llms.txt et llms-full.txt...' );
		$llms_result = Geo_LLMS_Generator::generate_and_save_all();

		if ( $llms_result['llms_txt'] ) {
			WP_CLI::success( 'Fichier /llms.txt généré avec succès.' );
		}
		if ( $llms_result['llms_full_txt'] ) {
			WP_CLI::success( 'Fichier /llms-full.txt généré avec succès.' );
		}

		WP_CLI::success( 'Synchronisation GEOBridge terminée avec succès !' );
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
		WP_CLI::line( WP_CLI::colorize( '%G== Diagnostic & État GEOBridge ==%n' ) );

		$post_types = Geo_LLMS_Storage::get_supported_post_types();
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

		// Yoast Table check
		$has_yoast = Geo_LLMS_Yoast_Reader::table_exists();
		WP_CLI::line( sprintf( 'Yoast Indexable: %s', $has_yoast ? 'Connecté (' . Geo_LLMS_Yoast_Reader::get_table_name() . ')' : 'Non détecté (fallback postmeta)' ) );
	}
}

WP_CLI::add_command( 'geo', 'Geo_LLMS_CLI' );
