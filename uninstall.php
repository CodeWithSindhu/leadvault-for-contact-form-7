<?php
/**
 * Uninstall cleanup for LeadVault for Contact Form 7.
 * Only deletes lead tables, protected uploads, and settings when explicitly opted in.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$lvcf7_settings = get_option( 'lvcf7_settings', array() );
if ( empty( $lvcf7_settings['delete_on_uninstall'] ) ) {
	return;
}

global $wpdb;

// Drop custom tables.
$lvcf7_leads_table = $wpdb->prefix . 'lvcf7_leads';
$lvcf7_logs_table  = $wpdb->prefix . 'lvcf7_mail_logs';
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$lvcf7_logs_table}" );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$lvcf7_leads_table}" );

// Remove options & scheduled hooks.
delete_option( 'lvcf7_settings' );
delete_option( 'lvcf7_db_version' );
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'lvcf7_seq_' ) . '%' ) );
wp_clear_scheduled_hook( 'lvcf7_daily_retention_purge' );
wp_clear_scheduled_hook( 'lvcf7_retry_failed_mails' );

// Remove protected uploads directory.
$lvcf7_uploads = wp_upload_dir();
$lvcf7_dir     = trailingslashit( $lvcf7_uploads['basedir'] ) . 'leadvault-cf7';
if ( is_dir( $lvcf7_dir ) ) {
	$lvcf7_items = @scandir( $lvcf7_dir );
	if ( is_array( $lvcf7_items ) ) {
		foreach ( $lvcf7_items as $lvcf7_item ) {
			if ( '.' === $lvcf7_item || '..' === $lvcf7_item ) {
				continue;
			}
			wp_delete_file( trailingslashit( $lvcf7_dir ) . $lvcf7_item );
		}
	}
	global $wp_filesystem;
	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	if ( WP_Filesystem() && $wp_filesystem ) {
		$wp_filesystem->rmdir( $lvcf7_dir, true );
	}
}
