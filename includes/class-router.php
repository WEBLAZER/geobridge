<?php
/**
 * Gestionnaire du routage, de la négociation de contenu HTTP et des règles d'indexation.
 *
 * @package Geo_LLMS_Txt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Geo_LLMS_Router {

	/**
	 * Initialise les hooks de routage.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'add_rewrite_rules' ) );
		add_filter( 'query_vars', array( __CLASS__, 'add_query_vars' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_request' ), 1 );
		add_action( 'wp_head', array( __CLASS__, 'output_markdown_head_link' ), 5 );
		add_filter( 'robots_txt', array( __CLASS__, 'filter_robots_txt' ), 10, 2 );
	}

	/**
	 * Retourne l'URL Markdown miroir correspondant au permalien exact du post.
	 *
	 * @param WP_Post|int $post
	 * @return string
	 */
	public static function get_markdown_url( $post ) {
		$post = get_post( $post );
		if ( ! $post ) {
			return '';
		}

		$front_id = (int) get_option( 'page_on_front' );
		if ( $front_id > 0 && (int) $post->ID === $front_id ) {
			return home_url( '/' . $post->post_name . '.md' );
		}

		$permalink = get_permalink( $post );
		if ( ! $permalink ) {
			return home_url( '/' . $post->post_name . '.md' );
		}

		return untrailingslashit( $permalink ) . '.md';
	}

	/**
	 * Ajoute la balise <link rel="alternate" type="text/markdown"> dans le <head>.
	 */
	public static function output_markdown_head_link() {
		if ( ! is_singular() ) {
			return;
		}

		global $post;
		if ( ! ( $post instanceof WP_Post ) ) {
			return;
		}

		$supported = Geo_LLMS_Storage::get_supported_post_types();
		if ( ! in_array( $post->post_type, $supported, true ) ) {
			return;
		}

		if ( ! Geo_LLMS_Yoast_Reader::is_post_indexable( $post ) ) {
			return;
		}

		$md_url = self::get_markdown_url( $post );
		if ( ! empty( $md_url ) ) {
			echo '<link rel="alternate" type="text/markdown" href="' . esc_url( $md_url ) . '" />' . "\n";
		}
	}

	/**
	 * Déclare les règles de réécriture pour /llms.txt, /llms-full.txt et les URLs .md.
	 */
	public static function add_rewrite_rules() {
		add_rewrite_rule(
			'^llms\.txt/?$',
			'index.php?geo_llms_file=llms',
			'top'
		);
		add_rewrite_rule(
			'^llms-full\.txt/?$',
			'index.php?geo_llms_file=llms-full',
			'top'
		);
		add_rewrite_rule(
			'^(.+)\.md/?$',
			'index.php?geo_md_slug=$matches[1]',
			'top'
		);

		// Auto-flush unique lors du passage aux règles llms.txt / llms-full.txt
		if ( '3' !== get_option( 'geo_llms_rewrite_version' ) ) {
			flush_rewrite_rules( false );
			update_option( 'geo_llms_rewrite_version', '3' );
		}
	}

	/**
	 * Déclare les variables de requête personnalisées.
	 *
	 * @param array $vars
	 * @return array
	 */
	public static function add_query_vars( $vars ) {
		$vars[] = 'geo_llms_file';
		$vars[] = 'geo_md_slug';
		return $vars;
	}

	/**
	 * Traite la requête entrante (llms.txt, URL .md ou négociation de contenu Accept).
	 */
	public static function handle_request() {
		$llms_file = get_query_var( 'geo_llms_file' );
		if ( 'llms' === $llms_file || 'llms-full' === $llms_file ) {
			self::serve_llms_file( $llms_file );
			exit;
		}

		$md_slug = get_query_var( 'geo_md_slug' );

		// Cas 1 : URL dédiée chemin.md
		if ( ! empty( $md_slug ) ) {
			self::serve_post_by_path( $md_slug );
			exit;
		}

		// Cas 2 : Négociation de contenu HTTP (Content Negotiation)
		if ( is_singular() ) {
			$accept_header = isset( $_SERVER['HTTP_ACCEPT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ) ) ) : '';

			// Si le client demande explicitement du markdown et pas du html en priorité
			$wants_markdown = (
				false !== strpos( $accept_header, 'text/markdown' ) ||
				( false !== strpos( $accept_header, 'text/plain' ) && false === strpos( $accept_header, 'text/html' ) )
			);

			if ( $wants_markdown ) {
				global $post;
				if ( $post instanceof WP_Post ) {
					// Si le post n'est pas indexable (noindex), refuser le markdown
					if ( ! Geo_LLMS_Yoast_Reader::is_post_indexable( $post ) ) {
						return; // Laisser WordPress servir la page standard avec sa balise noindex
					}

					self::serve_post_markdown( $post );
					exit;
				}
			}
		}
	}

	/**
	 * Trouve et sert le contenu Markdown correspondant à un chemin complet (ou un slug en fallback).
	 *
	 * @param string $raw_path
	 */
	private static function serve_post_by_path( $raw_path ) {
		$path       = trim( (string) $raw_path, '/' );
		$post_types = Geo_LLMS_Storage::get_supported_post_types();
		$post       = null;

		if ( empty( $post_types ) ) {
			self::send_404( sprintf( "No Markdown content found for '%s'.", esc_html( $path ) ) );
		}

		// 1. Résolution exacte via le permalien complet (évite toute collision de slug entre CPT)
		$candidate_urls = array(
			home_url( '/' . $path . '/' ),
			home_url( '/' . $path ),
		);

		foreach ( $candidate_urls as $candidate_url ) {
			$post_id = url_to_postid( $candidate_url );
			if ( $post_id > 0 ) {
				$found = get_post( $post_id );
				if ( $found && 'publish' === $found->post_status && in_array( $found->post_type, $post_types, true ) ) {
					$post = $found;
					break;
				}
			}
		}

		// 2. Fallback rétro-compatible par slug (dernier segment)
		if ( ! $post ) {
			$slug  = sanitize_title( basename( $path ) );
			$posts = get_posts( array(
				'name'           => $slug,
				'post_type'      => $post_types,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
			) );
			if ( ! empty( $posts ) ) {
				$post = $posts[0];
			}
		}

		if ( ! $post ) {
			self::send_404( sprintf( "No Markdown content found for '%s'.", esc_html( $path ) ) );
		}

		// Vérifier si le contenu est indexable selon Yoast
		if ( ! Geo_LLMS_Yoast_Reader::is_post_indexable( $post ) ) {
			self::send_404( __( 'This content is set to noindex and has no public Markdown mirror.', 'geobridge' ) );
		}

		self::serve_post_markdown( $post );
	}

	/**
	 * Sert /llms.txt ou /llms-full.txt depuis le dossier uploads du site.
	 *
	 * @param string $type 'llms' ou 'llms-full'.
	 */
	private static function serve_llms_file( $type ) {
		$file_path = ( 'llms-full' === $type )
			? Geo_LLMS_Storage::get_llms_full_txt_path()
			: Geo_LLMS_Storage::get_llms_txt_path();

		if ( ! file_exists( $file_path ) ) {
			Geo_LLMS_Generator::generate_and_save_all();
		}

		$content = file_exists( $file_path ) ? file_get_contents( $file_path ) : '';
		if ( empty( $content ) ) {
			self::send_404( __( 'Requested llms file could not be generated.', 'geobridge' ) );
		}

		status_header( 200 );
		header( 'Content-Type: text/plain; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, follow, noarchive' );
		header( 'Cache-Control: public, max-age=3600' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $content;
		exit;
	}

	/**
	 * Envoie une 404 propre.
	 *
	 * @param string $message
	 */
	private static function send_404( $message ) {
		status_header( 404 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo '404 Not Found : ' . esc_html( $message );
		exit;
	}

	/**
	 * Envoie le flux Markdown avec les headers de sécurité anti-duplicate SEO.
	 *
	 * @param WP_Post $post
	 */
	public static function serve_post_markdown( $post ) {
		$canonical_url = get_permalink( $post );
		$md_file_path  = Geo_LLMS_Storage::get_post_markdown_path( $post );
		$content       = '';

		if ( file_exists( $md_file_path ) ) {
			$content = file_get_contents( $md_file_path );
		}

		// Si le fichier n'existe pas encore sur disque, le générer si indexable
		if ( empty( $content ) ) {
			if ( ! Geo_LLMS_Yoast_Reader::is_post_indexable( $post ) ) {
				self::send_404( __( 'This content is set to noindex.', 'geobridge' ) );
			}

			$seo_data   = Geo_LLMS_Yoast_Reader::get_post_seo_data( $post->ID );
			$conversion = Geo_LLMS_Converter::convert_post_to_markdown( $post, $seo_data );
			$content    = $conversion['markdown'];

			Geo_LLMS_Storage::save_post_markdown( $post, $content );
		}

		// En-têtes HTTP de sécurité absolue contre le Duplicate Content
		status_header( 200 );
		header( 'Content-Type: text/markdown; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, follow, noarchive' );
		header( 'Link: <' . esc_url( $canonical_url ) . '>; rel="canonical"' );
		header( 'Vary: Accept' );
		header( 'Cache-Control: public, max-age=3600' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $content;
		exit;
	}

	/**
	 * Enrichit le robots.txt virtuel de WordPress pour les robots IA.
	 *
	 * @param string $output
	 * @param bool   $public
	 * @return string
	 */
	public static function filter_robots_txt( $output, $public ) {
		if ( '0' === (string) $public ) {
			return $output;
		}

		$ai_rules  = "\n# ---------------------------\n";
		$ai_rules .= "# AI Crawlers & Agents (GEO / LLMS.txt)\n";
		$ai_rules .= "# ---------------------------\n";

		$ai_agents = array(
			'GPTBot',
			'ClaudeBot',
			'PerplexityBot',
			'Applebot-Extended',
			'Google-Extended',
			'Meta-ExternalAgent',
		);

		foreach ( $ai_agents as $agent ) {
			$ai_rules .= sprintf( "User-agent: %s\n", $agent );
			$ai_rules .= "Allow: /llms.txt\n";
			$ai_rules .= "Allow: /llms-full.txt\n";
			$ai_rules .= "Allow: /*.md$\n\n";
		}

		return $output . $ai_rules;
	}
}
