<?php
/**
 * Gestionnaire du système de fichiers et des dossiers de stockage.
 *
 * @package Geo_LLMS_Txt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Geo_LLMS_Storage {

	/**
	 * Nom du sous-dossier d'uploads pour les fichiers Markdown.
	 */
	const UPLOADS_SUBDIR = 'geobridge';

	/**
	 * Initialise et retourne l'instance WP_Filesystem.
	 *
	 * @return WP_Filesystem_Base|null
	 */
	private static function get_filesystem() {
		global $wp_filesystem;

		if ( empty( $wp_filesystem ) ) {
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			WP_Filesystem();
		}

		return ( $wp_filesystem instanceof WP_Filesystem_Base ) ? $wp_filesystem : null;
	}

	/**
	 * Écrit un fichier via WP_Filesystem.
	 *
	 * @param string $file_path
	 * @param string $content
	 * @return bool
	 */
	private static function write_file_safe( $file_path, $content ) {
		$fs = self::get_filesystem();
		if ( $fs ) {
			return (bool) $fs->put_contents( $file_path, $content, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
		}
		return false;
	}

	/**
	 * Initialise les répertoires nécessaires.
	 */
	public static function init() {
		$upload_dir = self::get_base_upload_dir();
		if ( ! file_exists( $upload_dir ) ) {
			wp_mkdir_p( $upload_dir );
		}

		// Créer un index.php de protection dans le dossier d'upload
		$index_file = trailingslashit( $upload_dir ) . 'index.php';
		if ( ! file_exists( $index_file ) ) {
			self::write_file_safe( $index_file, "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Retourne le chemin absolu du dossier d'upload Markdown.
	 *
	 * @return string
	 */
	public static function get_base_upload_dir() {
		$wp_upload = wp_upload_dir();
		return trailingslashit( $wp_upload['basedir'] ) . self::UPLOADS_SUBDIR;
	}

	/**
	 * Retourne l'URL de base du dossier d'upload Markdown.
	 *
	 * @return string
	 */
	public static function get_base_upload_url() {
		$wp_upload = wp_upload_dir();
		return trailingslashit( $wp_upload['baseurl'] ) . self::UPLOADS_SUBDIR;
	}

	/**
	 * Retourne le chemin absolu du fichier Markdown pour un post donné.
	 *
	 * @param WP_Post $post
	 * @param bool    $create_dir Créer le sous-dossier s'il n'existe pas.
	 * @return string
	 */
	public static function get_post_markdown_path( $post, $create_dir = true ) {
		$dir = trailingslashit( self::get_base_upload_dir() ) . $post->post_type;
		if ( $create_dir && ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		return trailingslashit( $dir ) . $post->post_name . '.md';
	}

	/**
	 * Retourne l'URL publique directe du fichier Markdown pour un post donné.
	 *
	 * @param WP_Post $post
	 * @return string
	 */
	public static function get_post_markdown_url( $post ) {
		$url = trailingslashit( self::get_base_upload_url() ) . $post->post_type;
		return trailingslashit( $url ) . $post->post_name . '.md';
	}

	/**
	 * Sauvegarde le contenu Markdown d'un post.
	 *
	 * @param WP_Post $post
	 * @param string  $content
	 * @return bool
	 */
	public static function save_post_markdown( $post, $content ) {
		$file_path = self::get_post_markdown_path( $post );
		return self::write_file_safe( $file_path, $content );
	}

	/**
	 * Supprime le fichier Markdown associé à un post.
	 *
	 * @param WP_Post $post
	 * @return bool
	 */
	public static function delete_post_markdown( $post ) {
		$file_path = self::get_post_markdown_path( $post, false );
		if ( file_exists( $file_path ) ) {
			wp_delete_file( $file_path );
		}
		return ! file_exists( $file_path );
	}

	/**
	 * Nettoie les sous-dossiers vides ou appartenant à des CPT non supportés dans geobridge/.
	 *
	 * @param array|null $supported_post_types
	 */
	public static function cleanup_directories( $supported_post_types = null ) {
		$base_dir = self::get_base_upload_dir();
		if ( ! is_dir( $base_dir ) ) {
			return;
		}

		$entries = scandir( $base_dir );
		if ( false === $entries ) {
			return;
		}

		$fs = self::get_filesystem();

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$sub_dir = trailingslashit( $base_dir ) . $entry;
			if ( ! is_dir( $sub_dir ) ) {
				continue;
			}

			$is_unsupported = is_array( $supported_post_types ) && ! in_array( $entry, $supported_post_types, true );
			$files          = array_diff( scandir( $sub_dir ), array( '.', '..' ) );

			// Si le CPT n'est plus supporté, supprimer ses éventuels anciens .md puis le dossier
			if ( $is_unsupported ) {
				foreach ( $files as $file ) {
					$fpath = trailingslashit( $sub_dir ) . $file;
					if ( is_file( $fpath ) ) {
						wp_delete_file( $fpath );
					}
				}
				if ( $fs ) {
					$fs->rmdir( $sub_dir, true );
				}
			} elseif ( empty( $files ) && $fs ) {
				$fs->rmdir( $sub_dir, false );
			}
		}
	}

	/**
	 * Retourne le chemin du fichier llms.txt dans le dossier uploads du site.
	 *
	 * @return string
	 */
	public static function get_llms_txt_path() {
		return trailingslashit( self::get_base_upload_dir() ) . 'llms.txt';
	}

	/**
	 * Retourne le chemin du fichier llms-full.txt dans le dossier uploads du site.
	 *
	 * @return string
	 */
	public static function get_llms_full_txt_path() {
		return trailingslashit( self::get_base_upload_dir() ) . 'llms-full.txt';
	}

	/**
	 * Sauvegarde un fichier généré (llms.txt ou llms-full.txt) dans le dossier uploads.
	 *
	 * @param string $file_path
	 * @param string $content
	 * @return bool
	 */
	public static function write_root_file( $file_path, $content ) {
		$dir = dirname( $file_path );
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		return self::write_file_safe( $file_path, $content );
	}

	/**
	 * Retourne tous les post types publics éligibles (built-in + CPT).
	 *
	 * @return array<string, WP_Post_Type>
	 */
	public static function get_available_post_types() {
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

		$available = array();
		foreach ( array( 'post', 'page' ) as $builtin ) {
			$obj = get_post_type_object( $builtin );
			if ( $obj ) {
				$available[ $builtin ] = $obj;
			}
		}

		$custom_types = get_post_types(
			array(
				'public'   => true,
				'_builtin' => false,
			),
			'objects'
		);

		foreach ( $custom_types as $slug => $obj ) {
			if ( ! in_array( $slug, $excluded, true ) ) {
				$available[ $slug ] = $obj;
			}
		}

		return $available;
	}

	/**
	 * Retourne les post types publics supportés par le plugin.
	 *
	 * @return array
	 */
	public static function get_supported_post_types() {
		$available = array_keys( self::get_available_post_types() );
		$saved     = get_option( 'geo_llms_enabled_post_types', null );

		if ( is_array( $saved ) ) {
			$enabled = array_values( array_intersect( $available, $saved ) );
		} else {
			$enabled = $available;
		}

		return apply_filters( 'geo_llms_supported_post_types', $enabled );
	}
}
