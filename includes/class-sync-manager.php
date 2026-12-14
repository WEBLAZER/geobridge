<?php
/**
 * Gestionnaire de la synchronisation automatique en temps réel et purge du cache.
 *
 * @package Geo_LLMS_Txt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Geo_LLMS_Sync_Manager {

	/**
	 * Flag pour éviter les doubles déclenchements dans la même requête.
	 *
	 * @var bool
	 */
	private static $has_scheduled_refresh = false;

	/**
	 * Initialise les hooks de synchronisation.
	 */
	public static function init() {
		// Hook lors de la sauvegarde d'un contenu
		add_action( 'save_post', array( __CLASS__, 'on_save_post' ), 20, 2 );

		// Hook lors d'un changement de statut (publié vers brouillon/corbeille ou inversement)
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition_post_status' ), 10, 3 );

		// Hook lors de la suppression définitive
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete_post' ), 10, 1 );

		// Hook sur l'arrêt pour rafraîchir llms.txt et la télémétrie une seule fois en fin de requête
		add_action( 'shutdown', array( __CLASS__, 'process_deferred_refresh' ) );

		// Hooks WooCommerce (stock et mise à jour produit sans passer uniquement par save_post)
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_woocommerce_product_change' ), 20, 1 );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_woocommerce_stock_change' ), 20, 1 );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_woocommerce_stock_change' ), 20, 1 );

		// Cron récurrent automatique (hebdomadaire)
		add_action( 'geo_llms_weekly_maintenance', array( __CLASS__, 'run_scheduled_maintenance' ) );
		if ( ! wp_next_scheduled( 'geo_llms_weekly_maintenance' ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', 'geo_llms_weekly_maintenance' );
		}
	}

	/**
	 * Exécution de la maintenance automatique programmée (Cron).
	 */
	public static function run_scheduled_maintenance() {

		// Rafraîchir le graphe des silos et la télémétrie

		// Rafraîchir les fichiers llms.txt et llms-full.txt
		Geo_LLMS_Generator::generate_and_save_all();

		// Purger le cache LiteSpeed
		self::purge_litespeed_url( home_url( '/llms.txt' ) );
		self::purge_litespeed_url( home_url( '/llms-full.txt' ) );
	}

	/**
	 * Déclenché lors de la sauvegarde d'un post.
	 *
	 * @param int     $post_id
	 * @param WP_Post $post
	 */
	public static function on_save_post( $post_id, $post ) {
		// Ignorer autosave et révisions
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		// Vérifier le post_type
		$supported = Geo_LLMS_Storage::get_supported_post_types();
		if ( ! in_array( $post->post_type, $supported, true ) ) {
			return;
		}

		// Si le post est publié, tenter la synchronisation
		if ( 'publish' === $post->post_status ) {
			self::sync_single_post( $post );
			self::schedule_deferred_refresh();
		}
	}

	/**
	 * Déclenché lors de la transition d'un statut à un autre.
	 *
	 * @param string  $new_status
	 * @param string  $old_status
	 * @param WP_Post $post
	 */
	public static function on_transition_post_status( $new_status, $old_status, $post ) {
		$supported = Geo_LLMS_Storage::get_supported_post_types();
		if ( ! in_array( $post->post_type, $supported, true ) ) {
			return;
		}

		// Cas 1 : Le post était publié et passe en brouillon/corbeille/privé
		if ( 'publish' === $old_status && 'publish' !== $new_status ) {
			Geo_LLMS_Storage::delete_post_markdown( $post );
			self::purge_cache_for_post( $post );
			self::schedule_deferred_refresh();
		}

		// Cas 2 : Le post devient publié
		if ( 'publish' !== $old_status && 'publish' === $new_status ) {
			self::sync_single_post( $post );
			self::schedule_deferred_refresh();
		}
	}

	/**
	 * Déclenché avant la suppression définitive d'un post.
	 *
	 * @param int $post_id
	 */
	public static function on_delete_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		$supported = Geo_LLMS_Storage::get_supported_post_types();
		if ( in_array( $post->post_type, $supported, true ) ) {
			Geo_LLMS_Storage::delete_post_markdown( $post );
			self::purge_cache_for_post( $post );
			self::schedule_deferred_refresh();
		}
	}

	/**
	 * Synchronise un post unitaire (conversion markdown, stockage fichier, détection par hash).
	 * Si le post ou son CPT est configuré en noindex dans Yoast, le fichier .md est supprimé.
	 *
	 * @param WP_Post $post
	 * @param bool    $force
	 * @return bool True si écrit, false si inchangé, noindex ou échec.
	 */
	public static function sync_single_post( $post, $force = false ) {
		// Vérifier si le post est indexable selon Yoast
		$is_indexable = Geo_LLMS_Yoast_Reader::is_post_indexable( $post );

		// Si NON indexable (ex: CPT réalisation ou page marquée noindex) : supprimer le .md existant
		if ( ! $is_indexable ) {
			Geo_LLMS_Storage::delete_post_markdown( $post );
			delete_post_meta( $post->ID, '_geo_markdown_hash' );
			delete_post_meta( $post->ID, '_geo_last_synced' );
			self::purge_cache_for_post( $post );
			return false;
		}

		$extra_hash = '';
		if ( 'product' === $post->post_type && class_exists( 'Geo_LLMS_WooCommerce_Reader' ) ) {
			$extra_hash = Geo_LLMS_WooCommerce_Reader::get_product_hash( $post->ID );
		}

		$content_hash = md5( $post->post_content . $post->post_excerpt . $post->post_title . $post->post_modified . $extra_hash );
		$stored_hash  = get_post_meta( $post->ID, '_geo_markdown_hash', true );

		if ( ! $force && $stored_hash === $content_hash && file_exists( Geo_LLMS_Storage::get_post_markdown_path( $post ) ) ) {
			return false; // Inchangé
		}

		$seo_data   = Geo_LLMS_Yoast_Reader::get_post_seo_data( $post->ID );
		$conversion = Geo_LLMS_Converter::convert_post_to_markdown( $post, $seo_data );

		$saved = Geo_LLMS_Storage::save_post_markdown( $post, $conversion['markdown'] );
		if ( $saved ) {
			update_post_meta( $post->ID, '_geo_markdown_hash', $content_hash );
			update_post_meta( $post->ID, '_geo_last_synced', current_time( 'mysql' ) );

			self::purge_cache_for_post( $post );
			return true;
		}

		return false;
	}

	/**
	 * Déclenché lors d'une mise à jour produit WooCommerce (prix, stock, attributs...).
	 *
	 * @param int $product_id
	 */
	public static function on_woocommerce_product_change( $product_id ) {
		$post = get_post( $product_id );
		if ( ! $post || 'product' !== $post->post_type || 'publish' !== $post->post_status ) {
			return;
		}
		if ( ! in_array( 'product', Geo_LLMS_Storage::get_supported_post_types(), true ) ) {
			return;
		}
		self::sync_single_post( $post );
		self::schedule_deferred_refresh();
	}

	/**
	 * Déclenché lors d'un changement de stock (produit simple ou variation).
	 *
	 * @param WC_Product $product
	 */
	public static function on_woocommerce_stock_change( $product ) {
		if ( ! ( $product instanceof WC_Product ) ) {
			return;
		}
		$product_id = $product->is_type( 'variation' ) ? $product->get_parent_id() : $product->get_id();
		if ( $product_id ) {
			self::on_woocommerce_product_change( $product_id );
		}
	}

	/**
	 * Planifie un rafraîchissement global de llms.txt et de la télémétrie en fin d'exécution.
	 */
	public static function schedule_deferred_refresh() {
		self::$has_scheduled_refresh = true;
	}

	/**
	 * Exécute la mise à jour différée de llms.txt et du manifeste JSON.
	 */
	public static function process_deferred_refresh() {
		if ( ! self::$has_scheduled_refresh ) {
			return;
		}

		// Régénérer le manifeste

		// Régénérer llms.txt et llms-full.txt
		Geo_LLMS_Generator::generate_and_save_all();

		// Purger le cache LiteSpeed pour llms.txt
		self::purge_litespeed_url( home_url( '/llms.txt' ) );
		self::purge_litespeed_url( home_url( '/llms-full.txt' ) );
	}

	/**
	 * Purge sélectivement le cache pour un post et son équivalent markdown.
	 *
	 * @param WP_Post $post
	 */
	public static function purge_cache_for_post( $post ) {
		$permalink = get_permalink( $post );
		$md_url    = Geo_LLMS_Router::get_markdown_url( $post );

		self::purge_litespeed_url( $permalink );
		self::purge_litespeed_url( $md_url );
	}

	/**
	 * Déclenche l'action de purge LiteSpeed pour une URL donnée.
	 *
	 * @param string $url
	 */
	private static function purge_litespeed_url( $url ) {
		if ( has_action( 'litespeed_purge_url' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party LiteSpeed Cache public purge hook.
			do_action( 'litespeed_purge_url', $url );
		}
	}
}
