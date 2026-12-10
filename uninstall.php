<?php
/**
 * Uninstall cleanup for GEOBridge.
 *
 * @package Geo_LLMS_Txt
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Unschedule recurring maintenance cron.
$geo_llms_timestamp = wp_next_scheduled( 'geo_llms_weekly_maintenance' );
if ( $geo_llms_timestamp ) {
	wp_unschedule_event( $geo_llms_timestamp, 'geo_llms_weekly_maintenance' );
}
wp_clear_scheduled_hook( 'geo_llms_weekly_maintenance' );

// Remove plugin options.
delete_option( 'geo_llms_rewrite_version' );
delete_option( 'geo_llms_enabled_post_types' );
delete_option( 'geo_llms_ignore_yoast_noindex' );
