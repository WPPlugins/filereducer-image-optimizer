<?php
/**
 * Uninstall: removes settings, history and the site key only when
 * "Delete plugin data on uninstall" is enabled. Optimized images and
 * backups in wp-content/uploads are never removed.
 */
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Background jobs never outlive the plugin, whatever the cleanup setting.
wp_unschedule_hook( 'filereducer_bulk_tick' );
wp_unschedule_hook( 'filereducer_auto_optimize' );
wp_unschedule_hook( 'filereducer_serve_tick' );
wp_unschedule_hook( 'filereducer_webp_tick' );

$filereducer_image_optimizer_settings = get_option( 'filereducer_settings', array() );
if ( empty( $filereducer_image_optimizer_settings['cleanup'] ) ) {
	return;
}

global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}filereducer_history" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

$filereducer_image_optimizer_like    = $wpdb->esc_like( 'filereducer_' ) . '%';
$filereducer_image_optimizer_tlike   = $wpdb->esc_like( '_transient_filereducer_' ) . '%';
$filereducer_image_optimizer_timeout = $wpdb->esc_like( '_transient_timeout_filereducer_' ) . '%';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $filereducer_image_optimizer_like, $filereducer_image_optimizer_tlike, $filereducer_image_optimizer_timeout ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

delete_post_meta_by_key( '_filereducer' );
delete_metadata( 'user', 0, 'filereducer_connect_notice_dismissed', '', true );
delete_post_meta_by_key( '_filereducer_status' );
