<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LVCF7_Abilities {

	public static function init() {
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		$opts = lvcf7_get_options();
		if ( empty( $opts['enable_mcp_abilities'] ) ) {
			return;
		}

		$add = static function ( $slug, $label, $desc, $callback, $schema = array(), $readonly = true ) {
			$args = array(
				'label'               => $label,
				'description'         => $desc,
				'category'            => 'site',
				'execute_callback'    => $callback,
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'meta'                => array(
					'mcp'         => array( 'public' => true ),
					'annotations' => array(
						'readonly'    => $readonly,
						'destructive' => false,
						'idempotent'  => $readonly,
					),
				),
			);
			if ( ! empty( $schema ) ) {
				$args['input_schema'] = $schema;
			}
			wp_register_ability( 'leadvault/' . $slug, $args );
		};

		// 1. List forms with health metrics.
		$add(
			'list-forms',
			'LeadVault: List CF7 forms & health',
			'Returns Contact Form 7 forms with lead counts, 7-day velocity, failed emails, delivery rate, and health status.',
			static function () {
				$health = LVCF7_DB::get_form_health();
				return array( 'forms' => $health, 'total' => count( $health ) );
			}
		);

		// 2. List leads (supports inbox or quarantine).
		$add(
			'list-leads',
			'LeadVault: List leads',
			'Lists stored Contact Form 7 leads with score, tags, status, mail_status, quarantine filter, search, and pagination.',
			static function ( $in ) {
				$in  = is_array( $in ) ? $in : array();
				$res = LVCF7_DB::query_leads( array(
					'form_id'        => absint( $in['form_id'] ?? 0 ),
					'status'         => sanitize_key( (string) ( $in['status'] ?? '' ) ),
					'mail_status'    => sanitize_key( (string) ( $in['mail_status'] ?? '' ) ),
					'is_quarantined' => isset( $in['quarantined'] ) ? ( $in['quarantined'] ? 1 : 0 ) : 0,
					'search'         => sanitize_text_field( (string) ( $in['search'] ?? '' ) ),
					'per_page'       => max( 1, min( 100, absint( $in['limit'] ?? 20 ) ) ),
					'page'           => max( 1, absint( $in['page'] ?? 1 ) ),
				) );
				$leads = array();
				foreach ( $res['items'] as $row ) {
					$leads[] = array(
						'id'                => $row['id'],
						'reference_id'      => $row['reference_id'],
						'form_title'        => $row['form_title'],
						'status'            => $row['status'],
						'mail_status'       => $row['mail_status'],
						'lead_score'        => $row['lead_score'],
						'tags'              => $row['tags_array'],
						'is_quarantined'    => (bool) $row['is_quarantined'],
						'quarantine_reason' => $row['quarantine_reason'],
						'contact_name'      => $row['contact_name'],
						'contact_email'     => $row['contact_email'],
						'contact_subject'   => $row['contact_subject'],
						'created_at'        => $row['created_at'],
					);
				}
				return array( 'leads' => $leads, 'total' => $res['total'] );
			},
			array(
				'type'       => 'object',
				'properties' => array(
					'form_id'     => array( 'type' => 'integer' ),
					'status'      => array( 'type' => 'string', 'enum' => array_keys( LVCF7_DB::STATUSES ) ),
					'mail_status' => array( 'type' => 'string', 'enum' => array_keys( LVCF7_DB::MAIL_STATUSES ) ),
					'quarantined' => array( 'type' => 'boolean' ),
					'search'      => array( 'type' => 'string' ),
					'limit'       => array( 'type' => 'integer' ),
					'page'        => array( 'type' => 'integer' ),
				),
			)
		);

		// 3. Get full lead detail + consent receipt + mail logs.
		$add(
			'get-lead',
			'LeadVault: Get lead detail',
			'Returns full submitted fields, score, tags, consent receipt, webhook status, attachments, notes, and mail delivery history.',
			static function ( $in ) {
				$id   = absint( $in['lead_id'] ?? 0 );
				$lead = LVCF7_DB::get_lead( $id );
				if ( ! $lead ) {
					return new WP_Error( 'not_found', 'Lead not found.' );
				}
				$lead['mail_logs'] = LVCF7_DB::get_mail_logs( $id );
				return $lead;
			},
			array(
				'type'       => 'object',
				'required'   => array( 'lead_id' ),
				'properties' => array( 'lead_id' => array( 'type' => 'integer' ) ),
			)
		);

		// 4. Update pipeline status & notes.
		$add(
			'update-lead-status',
			'LeadVault: Update lead status',
			'Updates workflow status (new, qualified, proposal, won, archived) and optional notes for a stored lead.',
			static function ( $in ) {
				$id   = absint( $in['lead_id'] ?? 0 );
				$lead = LVCF7_DB::get_lead( $id );
				if ( ! $lead ) {
					return new WP_Error( 'not_found', 'Lead not found.' );
				}
				$patch = array();
				if ( isset( $in['status'] ) ) {
					$patch['status'] = sanitize_key( (string) $in['status'] );
				}
				if ( isset( $in['notes'] ) ) {
					$patch['notes'] = sanitize_textarea_field( (string) $in['notes'] );
				}
				LVCF7_DB::update_lead( $id, $patch );
				$updated = LVCF7_DB::get_lead( $id );
				return array(
					'updated'      => true,
					'lead_id'      => $id,
					'reference_id' => $updated['reference_id'],
					'status'       => $updated['status'],
					'notes'        => $updated['notes'],
				);
			},
			array(
				'type'       => 'object',
				'required'   => array( 'lead_id', 'status' ),
				'properties' => array(
					'lead_id' => array( 'type' => 'integer' ),
					'status'  => array( 'type' => 'string', 'enum' => array_keys( LVCF7_DB::STATUSES ) ),
					'notes'   => array( 'type' => 'string' ),
				),
			),
			false
		);

		// 5. Resend failed email.
		$add(
			'resend-lead-mail',
			'LeadVault: Resend lead email',
			'Retries email delivery for a stored lead and logs the attempt.',
			static function ( $in ) {
				$id = absint( $in['lead_id'] ?? 0 );
				$to = isset( $in['recipient'] ) ? sanitize_email( (string) $in['recipient'] ) : '';
				return LVCF7_Capture::resend_lead_email( $id, $to );
			},
			array(
				'type'       => 'object',
				'required'   => array( 'lead_id' ),
				'properties' => array(
					'lead_id'   => array( 'type' => 'integer' ),
					'recipient' => array( 'type' => 'string' ),
				),
			),
			false
		);

		// 6. Restore a false-positive quarantined lead to inbox.
		$add(
			'restore-quarantined',
			'LeadVault: Restore quarantined lead',
			'Restores a false-positive spam submission from Quarantine back to the main Inbox.',
			static function ( $in ) {
				$id   = absint( $in['lead_id'] ?? 0 );
				$lead = LVCF7_DB::get_lead( $id );
				if ( ! $lead ) {
					return new WP_Error( 'not_found', 'Lead not found.' );
				}
				LVCF7_DB::update_lead( $id, array(
					'is_quarantined'    => 0,
					'quarantine_reason' => '',
					'status'            => 'new',
				) );
				return array( 'restored' => true, 'lead_id' => $id, 'reference_id' => $lead['reference_id'] );
			},
			array(
				'type'       => 'object',
				'required'   => array( 'lead_id' ),
				'properties' => array( 'lead_id' => array( 'type' => 'integer' ) ),
			),
			false
		);

		// 7. Replay webhook delivery.
		$add(
			'replay-webhook',
			'LeadVault: Replay webhook',
			'Re-dispatches the configured signed JSON, Slack, or Discord webhook for a stored lead.',
			static function ( $in ) {
				return LVCF7_Automation::dispatch_webhook( absint( $in['lead_id'] ?? 0 ), 'webhook.replay' );
			},
			array(
				'type'       => 'object',
				'required'   => array( 'lead_id' ),
				'properties' => array( 'lead_id' => array( 'type' => 'integer' ) ),
			),
			false
		);

		// 8. Pipeline & health stats.
		$add(
			'get-stats',
			'LeadVault: Get pipeline stats',
			'Returns LeadVault KPI metrics: total leads, unread, failed emails, quarantined, average score, last 7 days, breakdown by status and form.',
			static function () {
				return LVCF7_DB::get_stats();
			}
		);

		// 9. Follow-up action queue.
		$add(
			'get-followups',
			'LeadVault: Get follow-up queue',
			'Returns leads needing follow-up: overdue, due today, upcoming reminders, and unreplied inquiries older than 24h.',
			static function () {
				return LVCF7_DB::get_followup_queue();
			}
		);

		// 10. 30-day reports & insights.
		$add(
			'get-reports',
			'LeadVault: Get 30-day reports',
			'Returns 30-day daily lead trend, reply rate, best day of week, peak hour, spam rate, and top performing forms.',
			static function () {
				return LVCF7_DB::get_reports_data();
			}
		);
	}
}
