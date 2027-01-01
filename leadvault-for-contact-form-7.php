<?php
/**
 * Plugin Name: LeadVault for Contact Form 7
 * Plugin URI: https://github.com/CodeWithSindhu/leadvault-for-contact-form-7
 * Description: Never lose a Contact Form 7 lead. DB backup, failed-mail auto-retry, follow-up reminders, reply templates, 30-day reports & GDPR tools.
 * Version: 1.4.8
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: LeadVault Team
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: leadvault-for-contact-form-7
 * Requires Plugins: contact-form-7
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LVCF7_VERSION', '1.4.8' );
define( 'LVCF7_FILE', __FILE__ );
define( 'LVCF7_DIR', plugin_dir_path( __FILE__ ) );
define( 'LVCF7_URL', plugin_dir_url( __FILE__ ) );
define( 'LVCF7_DB_VERSION', '1.3.0' );
define( 'LVCF7_CRON_HOOK', 'lvcf7_daily_retention_purge' );
define( 'LVCF7_RETRY_HOOK', 'lvcf7_retry_failed_mails' );

require_once LVCF7_DIR . 'includes/class-lvcf7-db.php';
require_once LVCF7_DIR . 'includes/class-lvcf7-files.php';
require_once LVCF7_DIR . 'includes/class-lvcf7-intelligence.php';
require_once LVCF7_DIR . 'includes/class-lvcf7-automation.php';
require_once LVCF7_DIR . 'includes/class-lvcf7-capture.php';
require_once LVCF7_DIR . 'includes/class-lvcf7-tools.php';
require_once LVCF7_DIR . 'includes/class-lvcf7-exporter.php';
require_once LVCF7_DIR . 'includes/class-lvcf7-privacy.php';
require_once LVCF7_DIR . 'includes/class-lvcf7-admin.php';
require_once LVCF7_DIR . 'includes/class-lvcf7-abilities.php';

/**
 * Parse and validate one or more email addresses from a raw header/input string.
 * Supports comma-separated lists and "Display Name <email@example.com>" formats.
 *
 * @param string $raw Raw email string.
 * @return string[] Validated unique email addresses.
 */
function lvcf7_parse_emails( $raw ) {
	preg_match_all( '/[A-Z0-9._%+\-\']+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', (string) $raw, $m );
	if ( empty( $m[0] ) ) {
		return array();
	}
	return array_values( array_unique( array_filter( $m[0], 'is_email' ) ) );
}

/**
 * Default plugin options.
 *
 * @return array
 */
function lvcf7_default_options() {
	return array(
		'retention_days'            => 0,
		'quarantine_retention_days' => 30,
		'enable_mcp_abilities'      => 0,
		'delete_on_uninstall'       => 0,
		'store_ip'                  => 1,
		'store_user_agent'          => 1,
		'reference_prefix'          => 'LV',
		'enable_quarantine'         => 1,
		'enable_auto_retry'         => 1,
		'enable_admin_alert'        => 1,
		'webhook_url'               => '',
		'webhook_format'            => 'json',        // json | slack | discord.
		'webhook_trigger'           => 'on_mail_fail', // disabled | on_mail_fail | always.
		'webhook_secret'            => '',
	);
}

/**
 * Get merged plugin settings.
 *
 * @return array
 */
function lvcf7_get_options() {
	$saved = get_option( 'lvcf7_settings', array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}
	return wp_parse_args( $saved, lvcf7_default_options() );
}

/**
 * Register custom 5-minute WP-Cron schedule for auto-retry queue.
 *
 * @param array $schedules Existing schedules.
 * @return array
 */
function lvcf7_cron_schedules( $schedules ) {
	if ( ! isset( $schedules['lvcf7_five_minutes'] ) ) {
		$schedules['lvcf7_five_minutes'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 Minutes (LeadVault Retry)', 'leadvault-for-contact-form-7' ),
		);
	}
	return $schedules;
}
add_filter( 'cron_schedules', 'lvcf7_cron_schedules' );

/**
 * Activation: create/upgrade tables, secure upload folder, schedule crons.
 */
function lvcf7_activate() {
	LVCF7_DB::create_tables();
	LVCF7_Files::ensure_protected_dir();

	if ( false === get_option( 'lvcf7_settings', false ) ) {
		add_option( 'lvcf7_settings', lvcf7_default_options() );
	}
	update_option( 'lvcf7_db_version', LVCF7_DB_VERSION, false );

	if ( ! wp_next_scheduled( LVCF7_CRON_HOOK ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', LVCF7_CRON_HOOK );
	}
	if ( ! wp_next_scheduled( LVCF7_RETRY_HOOK ) ) {
		wp_schedule_event( time() + ( 5 * MINUTE_IN_SECONDS ), 'lvcf7_five_minutes', LVCF7_RETRY_HOOK );
	}
}
register_activation_hook( __FILE__, 'lvcf7_activate' );

/**
 * Deactivation: clear scheduled crons (preserve lead data).
 */
function lvcf7_deactivate() {
	wp_clear_scheduled_hook( LVCF7_CRON_HOOK );
	wp_clear_scheduled_hook( LVCF7_RETRY_HOOK );
}
register_deactivation_hook( __FILE__, 'lvcf7_deactivate' );

/**
 * Bootstrap after plugins load.
 */
function lvcf7_bootstrap() {
	load_plugin_textdomain( 'leadvault-for-contact-form-7', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

	if ( LVCF7_DB_VERSION !== get_option( 'lvcf7_db_version' ) ) {
		LVCF7_DB::create_tables();
		update_option( 'lvcf7_db_version', LVCF7_DB_VERSION, false );
		if ( ! wp_next_scheduled( LVCF7_RETRY_HOOK ) ) {
			wp_schedule_event( time() + ( 5 * MINUTE_IN_SECONDS ), 'lvcf7_five_minutes', LVCF7_RETRY_HOOK );
		}
	}

	LVCF7_Files::init();
	LVCF7_Automation::init();
	LVCF7_Privacy::init();
	LVCF7_Abilities::init();

	if ( is_admin() ) {
		LVCF7_Admin::init();
		LVCF7_Exporter::init();
	}

	if ( ! class_exists( 'WPCF7' ) ) {
		add_action( 'admin_notices', 'lvcf7_missing_cf7_notice' );
		return;
	}

	LVCF7_Capture::init();
}
add_action( 'plugins_loaded', 'lvcf7_bootstrap', 20 );

/**
 * Admin notice if Contact Form 7 is not active.
 */
function lvcf7_missing_cf7_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p>';
	echo esc_html__( 'LeadVault for Contact Form 7 requires Contact Form 7 to be installed and activated in order to capture new submissions.', 'leadvault-for-contact-form-7' );
	echo '</p></div>';
}

/**
 * Add quick action links on the Plugins screen.
 *
 * @param array $links Existing links.
 * @return array
 */
function lvcf7_plugin_action_links( $links ) {
	$custom = array(
		'<a href="' . esc_url( admin_url( 'admin.php?page=lvcf7-leads' ) ) . '">' . esc_html__( 'Open LeadVault', 'leadvault-for-contact-form-7' ) . '</a>',
		'<a href="' . esc_url( admin_url( 'admin.php?page=lvcf7-settings' ) ) . '">' . esc_html__( 'Settings', 'leadvault-for-contact-form-7' ) . '</a>',
	);
	return array_merge( $custom, $links );
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'lvcf7_plugin_action_links' );
