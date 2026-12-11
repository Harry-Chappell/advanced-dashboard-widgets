<?php
/**
 * Removes the plugin's settings, logs and cached lookups when it is deleted.
 *
 * @package AdvancedDashboardWidgets
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'advdw_settings' );
delete_option( 'advdw_mail_failures' );
delete_option( 'advdw_mail_last_success' );
delete_option( 'advdw_connections' );
delete_option( 'advdw_connection_log' );
delete_option( 'advdw_connect_allow_updates' );
delete_transient( 'advdw_media_size' );
delete_transient( 'advdw_site_health' );
delete_site_transient( 'advdw_geo' );

// Cached lookups whose names include a hash (domain, DNS, changelog, log exposure).
global $wpdb;

$advdw_patterns = array(
	$wpdb->esc_like( '_site_transient_advdw_' ) . '%',
	$wpdb->esc_like( '_site_transient_timeout_advdw_' ) . '%',
);

// Pairing codes and replay protection (short-lived transients).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_advdw_' ) . '%', $wpdb->esc_like( '_transient_timeout_advdw_' ) . '%' ) );

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off cleanup on uninstall.
if ( is_multisite() ) {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s", $advdw_patterns[0], $advdw_patterns[1] ) );
} else {
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $advdw_patterns[0], $advdw_patterns[1] ) );
}
// phpcs:enable
