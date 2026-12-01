<?php
/**
 * Plugin Name:       GEO & LLMS.txt – Generative Engine Optimization, AI Search & Markdown
 * Plugin URI:        https://github.com/WEBLAZER/geo-llms-txt
 * Description:       Generative Engine Optimization (GEO) engine for WordPress. Generates standard llms.txt & llms-full.txt, serves semantic Markdown mirrors for AI search engines with anti-duplicate SEO protection, and provides real-time private telemetry for AI agents.
 * Version:           1.0.0
 * Requires at least: 6.2
 * Requires PHP:      8.1
 * Author:            Arthur Ballan (WEB LAZER)
 * Author URI:        https://weblazer.fr
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       geo-llms-txt
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define Constants
define( 'GEO_LLMS_VERSION', '1.0.0' );
define( 'GEO_LLMS_FILE', __FILE__ );
define( 'GEO_LLMS_PATH', plugin_dir_path( __FILE__ ) );
define( 'GEO_LLMS_URL', plugin_dir_url( __FILE__ ) );

/**
 * Autoloader / Inclusion des modules
 */
require_once GEO_LLMS_PATH . 'includes/class-storage.php';
require_once GEO_LLMS_PATH . 'includes/class-converter.php';
require_once GEO_LLMS_PATH . 'includes/class-yoast-reader.php';
require_once GEO_LLMS_PATH . 'includes/class-telemetry.php';
require_once GEO_LLMS_PATH . 'includes/class-llms-generator.php';
require_once GEO_LLMS_PATH . 'includes/class-router.php';
require_once GEO_LLMS_PATH . 'includes/class-sync-manager.php';
require_once GEO_LLMS_PATH . 'includes/class-admin.php';

// WP-CLI Support
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once GEO_LLMS_PATH . 'includes/class-cli.php';
}

/**
 * Initialisation du plugin
 */
function geo_llms_init() {
	// Initialiser les composants
	Geo_LLMS_Storage::init();
	Geo_LLMS_Router::init();
	Geo_LLMS_Sync_Manager::init();

	if ( is_admin() ) {
		Geo_LLMS_Admin::init();
	}
}
add_action( 'plugins_loaded', 'geo_llms_init' );

/**
 * Activation Hook
 */
function geo_llms_activate() {
	require_once GEO_LLMS_PATH . 'includes/class-storage.php';
	Geo_LLMS_Storage::init();
	
	require_once GEO_LLMS_PATH . 'includes/class-router.php';
	Geo_LLMS_Router::add_rewrite_rules();
	flush_rewrite_rules( false );
}
register_activation_hook( __FILE__, 'geo_llms_activate' );

/**
 * Deactivation Hook
 */
function geo_llms_deactivate() {
	flush_rewrite_rules( false );
}
register_deactivation_hook( __FILE__, 'geo_llms_deactivate' );
