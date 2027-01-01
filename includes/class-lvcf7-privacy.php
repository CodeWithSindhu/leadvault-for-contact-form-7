<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LVCF7_Privacy {

	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( LVCF7_CRON_HOOK, array( __CLASS__, 'run_retention_purge' ) );
	}

	/**
	 * Register WordPress GDPR personal data exporter.
	 *
	 * @param array $exporters Existing exporters.
	 * @return array
	 */
	public static function register_exporter( array $exporters ) {
		$exporters['leadvault-for-contact-form-7'] = array(
			'exporter_friendly_name' => __( 'LeadVault for Contact Form 7 Leads', 'leadvault-for-contact-form-7' ),
			'callback'               => array( __CLASS__, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * Register WordPress GDPR personal data eraser.
	 *
	 * @param array $erasers Existing erasers.
	 * @return array
	 */
	public static function register_eraser( array $erasers ) {
		$erasers['leadvault-for-contact-form-7'] = array(
			'eraser_friendly_name' => __( 'LeadVault for Contact Form 7 Leads', 'leadvault-for-contact-form-7' ),
			'callback'             => array( __CLASS__, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * Export all leads matching a requester email.
	 *
	 * @param string $email_address Requester email.
	 * @param int    $page          Page number.
	 * @return array
	 */
	public static function export_personal_data( $email_address, $page = 1 ) {
		$per_page = 50;
		$res      = LVCF7_DB::query_leads( array(
			'email'          => sanitize_email( (string) $email_address ),
			'is_quarantined' => -1, // Include both inbox and quarantined submissions for GDPR compliance.
			'per_page'       => $per_page,
			'page'           => max( 1, absint( $page ) ),
		) );

		$export_items = array();
		foreach ( $res['items'] as $lead ) {
			$data = array(
				array( 'name' => 'Reference ID', 'value' => $lead['reference_id'] ),
				array( 'name' => 'Form', 'value' => $lead['form_title'] ),
				array( 'name' => 'Submitted At', 'value' => $lead['created_at'] ),
				array( 'name' => 'Status', 'value' => $lead['status'] ),
				array( 'name' => 'Name', 'value' => $lead['contact_name'] ),
				array( 'name' => 'Email', 'value' => $lead['contact_email'] ),
				array( 'name' => 'IP Address', 'value' => $lead['ip_address'] ),
			);
			foreach ( $lead['fields'] as $k => $v ) {
				$data[] = array(
					'name'  => ucwords( str_replace( array( '-', '_' ), ' ', (string) $k ) ),
					'value' => is_array( $v ) ? implode( ', ', $v ) : (string) $v,
				);
			}

			$export_items[] = array(
				'group_id'    => 'lvcf7-leads',
				'group_label' => __( 'Contact Form 7 Leads (LeadVault)', 'leadvault-for-contact-form-7' ),
				'item_id'     => 'lvcf7-lead-' . $lead['id'],
				'data'        => $data,
			);
		}

		$done = count( $res['items'] ) < $per_page;
		return array(
			'data' => $export_items,
			'done' => $done,
		);
	}

	/**
	 * Permanently erase all leads, mail logs, and stored files matching a requester email.
	 *
	 * @param string $email_address Requester email.
	 * @param int    $page          Page number.
	 * @return array
	 */
	public static function erase_personal_data( $email_address, $page = 1 ) {
		$per_page = 50;
		$res      = LVCF7_DB::query_leads( array(
			'email'          => sanitize_email( (string) $email_address ),
			'is_quarantined' => -1, // Erase both inbox and quarantined submissions for GDPR compliance.
			'per_page'       => $per_page,
			'page'           => 1, // Always query page 1 as rows are deleted.
		) );

		$removed = 0;
		foreach ( $res['items'] as $lead ) {
			if ( LVCF7_DB::delete_lead( (int) $lead['id'] ) ) {
				$removed++;
			}
		}

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => $removed > 0
				? array( sprintf( /* translators: %d: number of erased leads */ __( 'Removed %d LeadVault submission(s).', 'leadvault-for-contact-form-7' ), $removed ) )
				: array(),
			'done'           => $res['total'] <= $per_page,
		);
	}

	/**
	 * Scheduled daily auto-retention purge for regular leads and quarantined spam.
	 */
	public static function run_retention_purge() {
		$opts = lvcf7_get_options();
		$days = absint( $opts['retention_days'] ?? 0 );
		if ( $days > 0 ) {
			LVCF7_DB::purge_older_than( $days );
		}
		$q_days = absint( $opts['quarantine_retention_days'] ?? 30 );
		if ( $q_days > 0 ) {
			LVCF7_DB::purge_quarantined_older_than( $q_days );
		}
	}
}
