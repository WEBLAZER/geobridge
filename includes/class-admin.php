<?php
/**
 * Interface d'administration et console de monitoring GEO & LLMS.txt.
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
		add_action( 'wp_ajax_geo_llms_sync_sitekit', array( __CLASS__, 'ajax_sync_sitekit' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_gsc_upload' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_admin_columns' ) );
	}

	/**
	 * Enregistre les colonnes personnalisées pour tous les post types publics supportés.
	 */
	public static function register_admin_columns() {
		$post_types = Geo_LLMS_Telemetry::get_supported_post_types();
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
				$new_columns['geo_silo']     = __( 'Silo', 'geo-llms-txt' );
				$new_columns['geo_traffic']  = __( 'Traffic (GSC & GA4)', 'geo-llms-txt' );
				$new_columns['geo_markdown'] = __( 'Markdown', 'geo-llms-txt' );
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

		if ( 'geo_silo' === $column ) {
			echo wp_kses_post( Geo_LLMS_Telemetry::get_post_silo_display( $post ) );
		} elseif ( 'geo_traffic' === $column ) {
			$permalink = get_permalink( $post );
			$perf      = Geo_LLMS_Telemetry::get_single_page_performance( $permalink );

			if ( $perf['clicks'] > 0 || $perf['impressions'] > 0 || $perf['pageviews'] > 0 ) {
				echo '<strong>' . (int) $perf['clicks'] . '</strong> <small style="color:#646970;">' . esc_html__( 'clicks', 'geo-llms-txt' ) . '</small> · <small style="color:#8c8f94;">' . esc_html( number_format_i18n( (int) $perf['impressions'] ) ) . ' ' . esc_html__( 'impr.', 'geo-llms-txt' ) . '</small>';
				if ( $perf['pageviews'] > 0 ) {
					echo '<br /><span style="font-size:11px; color:#2271b1; font-weight:600;">' . (int) $perf['pageviews'] . ' ' . esc_html__( 'views', 'geo-llms-txt' ) . '</span> <small style="color:#8c8f94;">(' . (int) $perf['sessions'] . ' ' . esc_html__( 'sess.', 'geo-llms-txt' ) . ')</small>';
				}
			} else {
				echo '<span style="color:#a7aaad;">—</span>';
			}
		} elseif ( 'geo_markdown' === $column ) {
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
			'GEO & LLMS.txt',
			'GEO & LLMS.txt',
			'manage_options',
			'geo-llms-txt',
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Charge les styles et scripts de l'administration.
	 *
	 * @param string $hook
	 */
	public static function enqueue_assets( $hook ) {
		if ( ! in_array( $hook, array( 'tools_page_geo-llms-txt', 'edit.php' ), true ) ) {
			return;
		}

		wp_enqueue_style(
			'geo-llms-admin',
			GEO_LLMS_URL . 'assets/admin.css',
			array(),
			GEO_LLMS_VERSION
		);

		if ( 'tools_page_geo-llms-txt' === $hook ) {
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
					'errorPrefix'    => __( 'ERROR: ', 'geo-llms-txt' ),
					'unknownError'   => __( 'Unknown error.', 'geo-llms-txt' ),
					'networkError'   => __( 'NETWORK ERROR: ', 'geo-llms-txt' ),
					'syncDone'       => __( 'Synchronization complete!', 'geo-llms-txt' ),
					'initializing'   => __( 'Initializing...', 'geo-llms-txt' ),
					'startingBatch'  => __( 'Starting batch synchronization...', 'geo-llms-txt' ),
					'fetchingSk'     => __( 'Fetching Search Console and GA4...', 'geo-llms-txt' ),
				),
			) );
		}
	}

	/**
	 * Traite l'upload direct d'un fichier Search Console (Pages.csv).
	 */
	public static function handle_gsc_upload() {
		if ( ! isset( $_POST['geo_llms_import_gsc'] ) ) {
			return;
		}

		check_admin_referer( 'geo_llms_import_gsc_action', 'geo_llms_gsc_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'geo-llms-txt' ) );
		}

		if ( empty( $_FILES['gsc_csv']['tmp_name'] ) ) {
			add_settings_error( 'geo_llms_notices', 'no_file', __( 'Please select a CSV file.', 'geo-llms-txt' ), 'error' );
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- tmp_name is a server temporary file path verified with is_uploaded_file().
		$tmp_file = wp_unslash( $_FILES['gsc_csv']['tmp_name'] );
		if ( ! is_string( $tmp_file ) || ! is_uploaded_file( $tmp_file ) ) {
			add_settings_error( 'geo_llms_notices', 'invalid_file', __( 'Invalid CSV file.', 'geo-llms-txt' ), 'error' );
			return;
		}
		$result   = Geo_LLMS_Telemetry::import_search_console_csv( $tmp_file );

		if ( is_wp_error( $result ) ) {
			add_settings_error( 'geo_llms_notices', 'import_error', $result->get_error_message(), 'error' );
		} else {
			Geo_LLMS_Telemetry::build_and_save_manifest();
			add_settings_error(
				'geo_llms_notices',
				'import_success',
				/* translators: 1: total pages, 2: total clicks, 3: total impressions */
				sprintf( __( 'Import successful: %1$d pages synced (%2$d clicks, %3$d impressions). Context file updated.', 'geo-llms-txt' ), $result['total_pages'], $result['total_clicks'], $result['total_impressions'] ),
				'updated'
			);
		}
	}

	/**
	 * Affiche l'écran d'administration.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$post_types = Geo_LLMS_Telemetry::get_supported_post_types();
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

		$llms_path     = Geo_LLMS_Storage::get_llms_txt_path();
		$full_path     = Geo_LLMS_Storage::get_llms_full_txt_path();
		$context_path  = Geo_LLMS_Storage::get_context_path();

		$has_llms     = file_exists( $llms_path );
		$has_full     = file_exists( $full_path );
		$has_context  = file_exists( $context_path );

		$perf = get_option( 'ai_seo_site_performance', array() );

		// Prochain cron
		$next_cron = wp_next_scheduled( 'geo_llms_weekly_maintenance' );
		$cron_text = $next_cron ? human_time_diff( time(), $next_cron ) : __( 'Not scheduled', 'geo-llms-txt' );

		?>
		<div class="wrap geo-llms-wrap">
			<header class="geo-llms-header">
				<div class="geo-header-title">
					<h1>GEO &amp; LLMS.txt <span class="badge">v<?php echo esc_html( GEO_LLMS_VERSION ); ?></span></h1>
					<p class="tagline"><?php esc_html_e( 'Generative Engine Optimization (GEO), AI exposure (llms.txt), and context telemetry for editorial agents.', 'geo-llms-txt' ); ?></p>
				</div>
				<div class="geo-header-status">
					<span class="status-indicator <?php echo $has_llms && $has_context ? 'status-online' : 'status-pending'; ?>">
						<span class="status-dot"></span>
						<?php echo $has_llms && $has_context ? esc_html__( 'Active & Synced', 'geo-llms-txt' ) : esc_html__( 'Setup Required', 'geo-llms-txt' ); ?>
					</span>
				</div>
			</header>

			<?php settings_errors( 'geo_llms_notices' ); ?>

			<!-- Grille des KPIs (4 colonnes équilibrées) -->
			<div class="geo-llms-grid">
				<div class="geo-card stat-card">
					<div class="stat-icon"><span class="dashicons dashicons-admin-page"></span></div>
					<div class="stat-content">
						<h3>Contenus GEO Indexables</h3>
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
						<h3><?php esc_html_e( 'Standard Exposure (LLMS)', 'geo-llms-txt' ); ?></h3>
						<p class="stat-value <?php echo $has_llms ? 'text-success' : 'text-warning'; ?>">
							<?php echo $has_llms ? esc_html__( 'Online', 'geo-llms-txt' ) : esc_html__( 'Pending', 'geo-llms-txt' ); ?>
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
								<span class="meta-pill pill-muted"><?php esc_html_e( 'Not generated', 'geo-llms-txt' ); ?></span>
							<?php endif; ?>
						</div>
					</div>
				</div>

				<div class="geo-card stat-card">
					<div class="stat-icon"><span class="dashicons dashicons-chart-line"></span></div>
					<div class="stat-content">
						<h3><?php esc_html_e( 'Search Console (28d)', 'geo-llms-txt' ); ?></h3>
						<p class="stat-value">
							<?php echo isset( $perf['last_30_days_clicks'] ) ? (int) $perf['last_30_days_clicks'] : 0; ?>
							<small class="unit"><?php esc_html_e( 'clicks', 'geo-llms-txt' ); ?></small>
						</p>
						<div class="stat-meta">
							<span class="stat-text">
								<?php echo isset( $perf['last_30_days_impressions'] ) ? esc_html( number_format_i18n( (int) $perf['last_30_days_impressions'] ) . ' ' . __( 'impressions', 'geo-llms-txt' ) ) : esc_html__( '0 impressions', 'geo-llms-txt' ); ?>
							</span>
						</div>
					</div>
				</div>

				<div class="geo-card stat-card">
					<div class="stat-icon"><span class="dashicons dashicons-chart-bar"></span></div>
					<div class="stat-content">
						<h3><?php esc_html_e( 'Google Analytics 4 (28d)', 'geo-llms-txt' ); ?></h3>
						<p class="stat-value">
							<?php echo isset( $perf['last_30_days_sessions'] ) ? (int) $perf['last_30_days_sessions'] : 0; ?>
							<small class="unit"><?php esc_html_e( 'sessions', 'geo-llms-txt' ); ?></small>
						</p>
						<div class="stat-meta">
							<span class="stat-text">
								<?php echo isset( $perf['last_30_days_pageviews'] ) ? esc_html( number_format_i18n( (int) $perf['last_30_days_pageviews'] ) . ' ' . __( 'pageviews', 'geo-llms-txt' ) ) : esc_html__( '0 views', 'geo-llms-txt' ); ?>
							</span>
						</div>
					</div>
				</div>
			</div>

			<!-- Centre de Contrôle / Actions -->
			<div class="geo-card action-hub-card">
				<div class="action-hub-header">
					<div class="action-hub-title-block">
						<h2><?php esc_html_e( 'Control Center & Synchronization', 'geo-llms-txt' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Manages Markdown mirror generation, AI context file updates, and live synchronization with Google Site Kit.', 'geo-llms-txt' ); ?></p>
					</div>
					<div class="action-buttons">
						<button type="button" id="btn-start-sync" class="button button-primary button-hero btn-action">
							<span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Run Full Synchronization', 'geo-llms-txt' ); ?>
						</button>
						<button type="button" id="btn-sync-sitekit" class="button button-secondary button-hero btn-action">
							<span class="dashicons dashicons-google"></span> <?php esc_html_e( 'Refresh Site Kit (Direct API)', 'geo-llms-txt' ); ?>
						</button>
					</div>
				</div>

				<div class="action-feedback">
					<span id="sync-spinner" class="spinner"></span>
					<span id="sitekit-spinner" class="spinner"></span>
					<span id="sitekit-result-msg" class="feedback-msg"></span>
				</div>

				<!-- Barre de progression pour le batch AJAX -->
				<div id="sync-progress-container" class="geo-progress-container" style="display:none;">
					<div class="geo-progress-bar">
						<div id="sync-progress-fill" class="geo-progress-fill" style="width: 0%;"></div>
					</div>
					<div class="geo-progress-status">
						<span id="sync-progress-text"><?php esc_html_e( 'Preparing...', 'geo-llms-txt' ); ?></span>
						<span id="sync-progress-percent">0%</span>
					</div>
				</div>

				<div id="sync-console" class="geo-console" style="display:none;"></div>

				<!-- Meta infos système -->
				<div class="system-meta-row">
					<div class="meta-item">
						<span class="meta-label"><span class="dashicons dashicons-media-code"></span> <?php esc_html_e( 'AI Context:', 'geo-llms-txt' ); ?></span>
						<code class="meta-code">wp-content/uploads/geo-markdown/site-context.json</code>
						<span class="badge-tag"><?php esc_html_e( '.htaccess Protected', 'geo-llms-txt' ); ?></span>
					</div>
					<div class="meta-item">
						<span class="meta-label"><span class="dashicons dashicons-clock"></span> <?php esc_html_e( 'Auto Maintenance:', 'geo-llms-txt' ); ?></span>
						<span class="meta-cron-val">
							<?php
							/* translators: %s: human time diff until next cron */
							echo esc_html( sprintf( __( 'Weekly (next in %s)', 'geo-llms-txt' ), $cron_text ) );
							?>
						</span>
					</div>
				</div>
			</div>

			<!-- Navigation vers les tableaux natifs edit.php -->
			<div class="geo-card native-nav-card">
				<div class="nav-card-header">
					<h2><?php esc_html_e( 'Integrated Telemetry Columns', 'geo-llms-txt' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Silo, Traffic (Google Search Console + GA4), and Markdown Mirror columns are built directly into your WordPress content lists:', 'geo-llms-txt' ); ?></p>
				</div>
				<div class="nav-card-grid">
					<a href="<?php echo esc_url( admin_url( 'edit.php?post_type=page' ) ); ?>" class="nav-entry-card">
						<div class="nav-entry-icon"><span class="dashicons dashicons-admin-page"></span></div>
						<div class="nav-entry-body">
							<h4><?php esc_html_e( 'Manage Pages', 'geo-llms-txt' ); ?></h4>
							<p><?php esc_html_e( 'Silos, clicks, impressions, and individual Markdown mirrors', 'geo-llms-txt' ); ?></p>
						</div>
						<span class="nav-entry-arrow">→</span>
					</a>
					<a href="<?php echo esc_url( admin_url( 'edit.php' ) ); ?>" class="nav-entry-card">
						<div class="nav-entry-icon"><span class="dashicons dashicons-edit"></span></div>
						<div class="nav-entry-body">
							<h4><?php esc_html_e( 'Manage Posts', 'geo-llms-txt' ); ?></h4>
							<p><?php esc_html_e( 'Categories, Search Console traffic, and .md files', 'geo-llms-txt' ); ?></p>
						</div>
						<span class="nav-entry-arrow">→</span>
					</a>
				</div>
			</div>

			<!-- Section Outils Avancés (Repliable) -->
			<div class="geo-card fallback-card">
				<details class="fallback-details">
					<summary class="fallback-summary">
						<span class="summary-title"><span class="dashicons dashicons-admin-generic"></span> <?php esc_html_e( 'Advanced Tools & Manual Search Console CSV Import', 'geo-llms-txt' ); ?></span>
						<span class="summary-arrow"></span>
					</summary>
					<div class="fallback-body">
						<p><?php esc_html_e( 'If Google Site Kit is temporarily unavailable, you can manually import a Pages.csv export file from Google Search Console.', 'geo-llms-txt' ); ?></p>
						<form method="post" enctype="multipart/form-data" class="csv-upload-form">
							<?php wp_nonce_field( 'geo_llms_import_gsc_action', 'geo_llms_gsc_nonce' ); ?>
							<input type="file" name="gsc_csv" accept=".csv" required class="csv-input" />
							<button type="submit" name="geo_llms_import_gsc" class="button button-secondary">
								<?php esc_html_e( 'Import Pages.csv', 'geo-llms-txt' ); ?>
							</button>
						</form>
					</div>
				</details>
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
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'geo-llms-txt' ) ) );
		}

		$offset = isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0;
		$limit  = 15;

		$post_types = Geo_LLMS_Telemetry::get_supported_post_types();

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
				'message'   => __( 'No indexable content to process.', 'geo-llms-txt' ),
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
			// Finalisation : télémétrie enrichie + llms.txt
			Geo_LLMS_Telemetry::build_and_save_manifest();
			Geo_LLMS_Generator::generate_and_save_all();

			wp_send_json_success( array(
				'completed' => true,
				'processed' => $total_indexable,
				'total'     => $total_indexable,
				'percent'   => 100,
				/* translators: %d: number of processed indexable items */
				'message'   => sprintf( __( 'Sync complete! %d indexable items processed, site-context.json and llms.txt regenerated.', 'geo-llms-txt' ), $total_indexable ),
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
			'message'   => sprintf( __( 'Processing batch: %1$d / %2$d...', 'geo-llms-txt' ), $new_offset, $total_indexable ),
		) );
	}

	/**
	 * Traitement AJAX de la synchronisation directe Google Site Kit.
	 */
	public static function ajax_sync_sitekit() {
		check_ajax_referer( 'geo_llms_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'geo-llms-txt' ) ) );
		}

		$result = Geo_LLMS_Telemetry::sync_sitekit_data();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// Régénérer le fichier de contexte
		Geo_LLMS_Telemetry::build_and_save_manifest();

		wp_send_json_success( array(
			'message' => sprintf(
				/* translators: 1: URLs count, 2: clicks, 3: impressions, 4: pageviews */
				__( 'Sync successful! %1$d URLs updated (%2$d clicks, %3$d impressions, %4$d views).', 'geo-llms-txt' ),
				$result['total_pages'],
				$result['total_clicks'],
				$result['total_impressions'],
				$result['total_pageviews']
			),
			'data'    => $result,
		) );
	}
}
