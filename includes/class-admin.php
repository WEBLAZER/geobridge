<?php
/**
 * Interface d'administration et console de monitoring GEOBridge.
 *
 * @package Geo_LLMS_Txt
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Geo_LLMS_Admin {

	/**
	 * Initialise les hooks de l'administration.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_admin_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_ajax_geo_llms_batch_sync', array( __CLASS__, 'ajax_batch_sync' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_admin_columns' ) );
		add_action( 'admin_post_geo_llms_save_settings', array( __CLASS__, 'handle_save_settings' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_onboarding_notice' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( GEO_LLMS_FILE ), array( __CLASS__, 'add_plugin_action_links' ) );
	}

	/**
	 * Ajoute un lien Settings dans la liste des extensions.
	 *
	 * @param array $links
	 * @return array
	 */
	public static function add_plugin_action_links( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'tools.php?page=geobridge' ) ),
			esc_html__( 'Settings', 'geobridge' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Affiche une notification d'onboarding tant que llms.txt n'a pas encore été généré.
	 */
	public static function render_onboarding_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'tools_page_geobridge' === $screen->id ) {
			return;
		}

		if ( file_exists( Geo_LLMS_Storage::get_llms_txt_path() ) ) {
			return;
		}
		?>
		<div class="notice notice-info is-dismissible">
			<p>
				<strong>GEOBridge:</strong>
				<?php esc_html_e( 'Select which post types to index and run the initial synchronization to generate your llms.txt.', 'geobridge' ); ?>
				<a href="<?php echo esc_url( admin_url( 'tools.php?page=geobridge' ) ); ?>" class="button button-primary button-small" style="margin-left: 8px; vertical-align: baseline;">
					<?php esc_html_e( 'Configure & Sync', 'geobridge' ); ?>
				</a>
			</p>
		</div>
		<?php
	}

	/**
	 * Enregistre les paramètres des types de contenus indexés.
	 */
	public static function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'geobridge' ) );
		}

		check_admin_referer( 'geo_llms_save_settings', 'geo_llms_settings_nonce' );

		$available = array_keys( Geo_LLMS_Storage::get_available_post_types() );
		$raw_types = isset( $_POST['geo_llms_post_types'] ) && is_array( $_POST['geo_llms_post_types'] )
			? array_map( 'sanitize_key', wp_unslash( $_POST['geo_llms_post_types'] ) )
			: array();

		$enabled = array_values( array_intersect( $available, $raw_types ) );

		$ignore_yoast = isset( $_POST['geo_llms_ignore_yoast_noindex'] ) ? 1 : 0;

		update_option( 'geo_llms_enabled_post_types', $enabled );
		update_option( 'geo_llms_ignore_yoast_noindex', $ignore_yoast );

		$supported = Geo_LLMS_Storage::get_supported_post_types();
		Geo_LLMS_Storage::cleanup_directories( $supported );
		Geo_LLMS_Generator::generate_and_save_all();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'             => 'geobridge',
					'settings-updated' => '1',
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	/**
	 * Enregistre les colonnes personnalisées pour tous les post types publics supportés.
	 */
	public static function register_admin_columns() {
		$post_types = Geo_LLMS_Storage::get_supported_post_types();
		foreach ( $post_types as $pt ) {
			add_filter( "manage_{$pt}_posts_columns", array( __CLASS__, 'add_admin_columns' ) );
			add_action( "manage_{$pt}_posts_custom_column", array( __CLASS__, 'render_admin_columns' ), 10, 2 );
		}
	}

	/**
	 * Ajoute les colonnes personnalisées dans edit.php.
	 *
	 * @param array $columns
	 * @return array
	 */
	public static function add_admin_columns( $columns ) {
		$new_columns = array();

		foreach ( $columns as $key => $title ) {
			if ( 'date' === $key ) {
				$new_columns['geo_markdown'] = __( 'Markdown', 'geobridge' );
			}
			$new_columns[ $key ] = $title;
		}

		return $new_columns;
	}

	/**
	 * Affiche le contenu des cellules pour les colonnes personnalisées.
	 *
	 * @param string $column
	 * @param int    $post_id
	 */
	public static function render_admin_columns( $column, $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return;
		}

		if ( 'geo_markdown' === $column ) {
			if ( ! Geo_LLMS_Yoast_Reader::is_post_indexable( $post ) ) {
				echo '<span style="background:#f0f0f1; color:#8c8f94; font-size:10px; padding:2px 6px; border-radius:4px; font-weight:600;">noindex</span>';
			} else {
				$md_url = Geo_LLMS_Router::get_markdown_url( $post );
				echo '<a href="' . esc_url( $md_url ) . '" target="_blank" rel="noopener" class="button button-small" style="font-size:11px; padding:0 8px; height:24px; line-height:22px;">.md ↗</a>';
			}
		}
	}

	/**
	 * Ajoute la page sous le menu Outils.
	 */
	public static function add_admin_menu() {
		add_management_page(
			'GEOBridge',
			'GEOBridge',
			'manage_options',
			'geobridge',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Charge les styles et scripts de l'administration.
	 *
	 * @param string $hook
	 */
	public static function enqueue_assets( $hook ) {
		if ( ! in_array( $hook, array( 'tools_page_geobridge', 'edit.php' ), true ) ) {
			return;
		}

		wp_enqueue_style(
			'geo-llms-admin',
			GEO_LLMS_URL . 'assets/admin.css',
			array(),
			GEO_LLMS_VERSION
		);

		if ( 'tools_page_geobridge' === $hook ) {
			wp_enqueue_script(
				'geo-llms-admin',
				GEO_LLMS_URL . 'assets/admin.js',
				array( 'jquery' ),
				GEO_LLMS_VERSION,
				true
			);

			wp_localize_script( 'geo-llms-admin', 'geoLlmsData', array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'geo_llms_admin_nonce' ),
				'i18n'    => array(
					'errorPrefix'    => __( 'ERROR: ', 'geobridge' ),
					'unknownError'   => __( 'Unknown error.', 'geobridge' ),
					'networkError'   => __( 'NETWORK ERROR: ', 'geobridge' ),
					'syncDone'       => __( 'Synchronization complete!', 'geobridge' ),
					'initializing'   => __( 'Initializing...', 'geobridge' ),
					'startingBatch'  => __( 'Starting batch synchronization...', 'geobridge' ),
				),
			) );
		}
	}

	/**
	 * Affiche l'écran d'administration.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$post_types = Geo_LLMS_Storage::get_supported_post_types();
		$total_posts = 0;
		$indexable_posts = 0;
		$breakdown = array();

		foreach ( $post_types as $pt ) {
			$posts = get_posts( array(
				'post_type'      => $pt,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'fields'         => 'ids',
			) );

			$cnt = count( $posts );
			$total_posts += $cnt;
			$idx_count = 0;

			foreach ( $posts as $pid ) {
				if ( Geo_LLMS_Yoast_Reader::is_post_indexable( $pid ) ) {
					$indexable_posts++;
					$idx_count++;
				}
			}

			$breakdown[ $pt ] = array(
				'total'     => $cnt,
				'indexable' => $idx_count,
			);
		}

		$noindex_posts = $total_posts - $indexable_posts;

		$llms_path = Geo_LLMS_Storage::get_llms_txt_path();
		$full_path = Geo_LLMS_Storage::get_llms_full_txt_path();

		$has_llms = file_exists( $llms_path );
		$has_full = file_exists( $full_path );

		?>
		<div class="wrap geo-llms-wrap">
			<header class="geo-llms-header">
				<div class="geo-header-title">
					<h1>GEOBridge <span class="badge">v<?php echo esc_html( GEO_LLMS_VERSION ); ?></span></h1>
					<p class="tagline"><?php esc_html_e( 'Generative Engine Optimization (GEO), llms.txt & Markdown mirrors for AI search engines.', 'geobridge' ); ?></p>
				</div>
				<div class="geo-header-status">
					<span class="status-indicator <?php echo $has_llms && $has_full ? 'status-online' : 'status-pending'; ?>">
						<span class="status-dot"></span>
						<?php echo $has_llms && $has_full ? esc_html__( 'Active & Synced', 'geobridge' ) : esc_html__( 'Setup Required', 'geobridge' ); ?>
					</span>
				</div>
			</header>

			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status flag after redirect.
			if ( isset( $_GET['settings-updated'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['settings-updated'] ) ) ) :
				?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Indexed post types saved and llms.txt regenerated.', 'geobridge' ); ?></p>
				</div>
			<?php endif; ?>

			<?php settings_errors( 'geo_llms_notices' ); ?>

			<!-- Grille des KPIs (4 colonnes équilibrées) -->
			<div class="geo-llms-grid">
				<div class="geo-card stat-card">
					<div class="stat-icon"><span class="dashicons dashicons-admin-page"></span></div>
					<div class="stat-content">
						<h3><?php esc_html_e( 'Indexable GEO Contents', 'geobridge' ); ?></h3>
						<p class="stat-value"><?php echo (int) $indexable_posts; ?></p>
						<div class="stat-meta">
							<span class="meta-pill">
								<?php
								$details = array();
								foreach ( $breakdown as $pt => $d ) {
									if ( $d['indexable'] > 0 ) {
										$details[] = sprintf( '%d %s', $d['indexable'], esc_html( $pt ) . ( $d['indexable'] > 1 ? 's' : '' ) );
									}
								}
								echo esc_html( implode( ', ', $details ) );
								?>
							</span>
							<span class="meta-pill pill-muted"><?php echo esc_html( sprintf( '%d noindex', (int) $noindex_posts ) ); ?></span>
						</div>
					</div>
				</div>

				<div class="geo-card stat-card">
					<div class="stat-icon"><span class="dashicons dashicons-admin-site-alt3"></span></div>
					<div class="stat-content">
						<h3><?php esc_html_e( 'Standard Exposure (LLMS)', 'geobridge' ); ?></h3>
						<p class="stat-value <?php echo $has_llms ? 'text-success' : 'text-warning'; ?>">
							<?php echo $has_llms ? esc_html__( 'Online', 'geobridge' ) : esc_html__( 'Pending', 'geobridge' ); ?>
						</p>
						<div class="stat-links-row">
							<?php if ( $has_llms ) : ?>
								<a href="<?php echo esc_url( home_url( '/llms.txt' ) ); ?>" target="_blank" rel="noopener" class="llms-link-badge">
									/llms.txt ↗
								</a>
								<?php if ( $has_full ) : ?>
									<a href="<?php echo esc_url( home_url( '/llms-full.txt' ) ); ?>" target="_blank" rel="noopener" class="llms-link-badge">
										/llms-full.txt ↗
									</a>
								<?php endif; ?>
							<?php else : ?>
								<span class="meta-pill pill-muted"><?php esc_html_e( 'Not generated', 'geobridge' ); ?></span>
							<?php endif; ?>
						</div>
					</div>
				</div>
			</div>

			<!-- Centre de Contrôle / Actions -->
			<div class="geo-card action-hub-card">
				<div class="action-hub-header">
					<div class="action-hub-title-block">
						<h2><?php esc_html_e( 'Control Center & Synchronization', 'geobridge' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Generates and updates llms.txt, llms-full.txt, and Markdown mirrors for all indexable contents.', 'geobridge' ); ?></p>
					</div>
					<div class="action-buttons">
						<button type="button" id="btn-start-sync" class="button button-primary button-hero btn-action">
							<span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Run Full Synchronization', 'geobridge' ); ?>
						</button>
					</div>
				</div>

				<div class="action-feedback">
					<span id="sync-spinner" class="spinner"></span>
				</div>

				<!-- Barre de progression pour le batch AJAX -->
				<div id="sync-progress-container" class="geo-progress-container" style="display:none;">
					<div class="geo-progress-bar">
						<div id="sync-progress-fill" class="geo-progress-fill" style="width: 0%;"></div>
					</div>
					<div class="geo-progress-status">
						<span id="sync-progress-text"><?php esc_html_e( 'Preparing...', 'geobridge' ); ?></span>
						<span id="sync-progress-percent">0%</span>
					</div>
				</div>

				<div id="sync-console" class="geo-console" style="display:none;"></div>
			</div>

			<!-- Sélection des Custom Post Types -->
			<div class="geo-card geo-settings-card">
				<h2><?php esc_html_e( 'Indexed Post Types', 'geobridge' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Select which public post types are included in llms.txt, llms-full.txt, and Markdown mirrors.', 'geobridge' ); ?></p>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="geo-settings-form">
					<input type="hidden" name="action" value="geo_llms_save_settings" />
					<?php wp_nonce_field( 'geo_llms_save_settings', 'geo_llms_settings_nonce' ); ?>
					<?php $ignore_yoast = Geo_LLMS_Yoast_Reader::should_ignore_yoast_noindex(); ?>

					<label class="geo-bypass-option">
						<input type="checkbox" id="geo-ignore-yoast-noindex" name="geo_llms_ignore_yoast_noindex" value="1" <?php checked( $ignore_yoast ); ?> />
						<span>
							<strong><?php esc_html_e( 'Ignore Yoast SEO noindex rules', 'geobridge' ); ?></strong>
							<span class="geo-bypass-hint"><?php esc_html_e( 'Allows indexing post types and posts marked as noindex in Yoast SEO.', 'geobridge' ); ?></span>
						</span>
					</label>

					<div class="geo-post-types-grid">
						<?php
						$available_post_types = Geo_LLMS_Storage::get_available_post_types();
						foreach ( $available_post_types as $pt_slug => $pt_obj ) :
							$is_yoast_noindex = Geo_LLMS_Yoast_Reader::is_post_type_noindex( $pt_slug );
							$is_locked        = $is_yoast_noindex && ! $ignore_yoast;
							$is_checked       = ! $is_locked && in_array( $pt_slug, $post_types, true );
							?>
							<label class="geo-post-type-option <?php echo $is_locked ? 'is-yoast-noindex' : ''; ?>" <?php echo $is_yoast_noindex ? 'data-yoast-noindex="1"' : ''; ?>>
								<input type="checkbox"
									name="geo_llms_post_types[]"
									value="<?php echo esc_attr( $pt_slug ); ?>"
									<?php checked( $is_checked ); ?>
									<?php disabled( $is_locked ); ?>
									<?php echo $is_yoast_noindex ? 'data-yoast-noindex="1"' : ''; ?> />
								<span class="geo-post-type-label">
									<strong>
										<?php echo esc_html( $pt_obj->labels->name ); ?>
										<?php if ( $is_yoast_noindex ) : ?>
											<span class="geo-yoast-badge"><?php esc_html_e( 'Yoast noindex', 'geobridge' ); ?></span>
										<?php endif; ?>
									</strong>
									<code><?php echo esc_html( $pt_slug ); ?></code>
								</span>
							</label>
						<?php endforeach; ?>
					</div>

					<p class="submit">
						<button type="submit" class="button button-secondary">
							<?php esc_html_e( 'Save Post Types', 'geobridge' ); ?>
						</button>
					</p>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Endpoint AJAX de traitement par lots sans timeout.
	 */
	public static function ajax_batch_sync() {
		check_ajax_referer( 'geo_llms_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'geobridge' ) ) );
		}

		$offset = isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0;
		$limit  = 15;

		$post_types = Geo_LLMS_Storage::get_supported_post_types();

		if ( empty( $post_types ) ) {
			Geo_LLMS_Storage::cleanup_directories( array() );
			Geo_LLMS_Generator::generate_and_save_all();

			wp_send_json_success( array(
				'completed' => true,
				'processed' => 0,
				'total'     => 0,
				'percent'   => 100,
				'message'   => __( 'No post types selected. llms.txt regenerated.', 'geobridge' ),
			) );
		}

		// Récupérer tous les posts publiés
		$all_posts = get_posts( array(
			'post_type'      => $post_types,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		) );

		// Filtrer les indexables
		$indexable_posts = array();
		foreach ( $all_posts as $p ) {
			if ( Geo_LLMS_Yoast_Reader::is_post_indexable( $p ) ) {
				$indexable_posts[] = $p;
			} else {
				// Supprimer le markdown si existant
				Geo_LLMS_Storage::delete_post_markdown( $p );
			}
		}

		$total_indexable = count( $indexable_posts );

		if ( 0 === $total_indexable ) {
			wp_send_json_success( array(
				'completed' => true,
				'processed' => 0,
				'total'     => 0,
				'percent'   => 100,
				'message'   => __( 'No indexable content to process.', 'geobridge' ),
			) );
		}

		// Découpage du lot
		$batch = array_slice( $indexable_posts, $offset, $limit );
		foreach ( $batch as $post ) {
			Geo_LLMS_Sync_Manager::sync_single_post( $post, true );
		}

		$new_offset = $offset + count( $batch );
		$is_done    = ( $new_offset >= $total_indexable );

		if ( $is_done ) {
			// Finalisation : génération de llms.txt et llms-full.txt
			Geo_LLMS_Generator::generate_and_save_all();

			wp_send_json_success( array(
				'completed' => true,
				'processed' => $total_indexable,
				'total'     => $total_indexable,
				'percent'   => 100,
				/* translators: %d: number of processed indexable items */
				'message'   => sprintf( __( 'Sync complete! %d indexable items processed, llms.txt and llms-full.txt regenerated.', 'geobridge' ), $total_indexable ),
			) );
		}

		$percent = min( 99, (int) round( ( $new_offset / $total_indexable ) * 100 ) );

		wp_send_json_success( array(
			'completed' => false,
			'offset'    => $new_offset,
			'processed' => $new_offset,
			'total'     => $total_indexable,
			'percent'   => $percent,
			/* translators: 1: processed count, 2: total count */
			'message'   => sprintf( __( 'Processing batch: %1$d / %2$d...', 'geobridge' ), $new_offset, $total_indexable ),
		) );
	}
}
