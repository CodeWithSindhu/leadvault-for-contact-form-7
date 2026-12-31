<?php
/**
 * Uninstall cleanup for LeadVault for Contact Form 7.
 * Only deletes lead tables, protected uploads, and settings when explicitly opted in.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$settings = get_option( 'lvcf7_settings', array() );
if ( empty( $settings['delete_on_uninstall'] ) ) {
	return;
}

global $wpdb;

// Drop custom tables.
$leads_table = $wpdb->prefix . 'lvcf7_leads';
$logs_table  = $wpdb->prefix . 'lvcf7_mail_logs';
// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$logs_table}" );
// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$leads_table}" );

// Remove options & scheduled hook.
delete_option( 'lvcf7_settings' );
delete_option( 'lvcf7_db_version' );
// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'lvcf7_seq_%'" );
wp_clear_scheduled_hook( 'lvcf7_daily_retention_purge' );
wp_clear_scheduled_hook( 'lvcf7_retry_failed_mails' );

// Remove protected uploads directory.
$uploads = wp_upload_dir();
$dir     = trailingslashit( $uploads['basedir'] ) . 'leadvault-cf7';
if ( is_dir( $dir ) ) {
	$items = @scandir( $dir );
	if ( is_array( $items ) ) {
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			wp_delete_file( trailingslashit( $dir ) . $item );
		}
	}
	global $wp_filesystem;
	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	if ( WP_Filesystem() && $wp_filesystem ) {
		$wp_filesystem->rmdir( $dir, true );
	}
}
