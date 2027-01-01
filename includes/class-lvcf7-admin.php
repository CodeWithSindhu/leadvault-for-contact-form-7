<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LVCF7_Admin {

	/**
	 * Built-in plain-English quick reply templates (supports {name}, {subject}, {site}).
	 *
	 * @return array<string, array{label: string, subject: string, body: string}>
	 */
	public static function get_reply_templates() {
		return array(
			'acknowledge' => array(
				'label'   => 'Thanks — We got it',
				'subject' => 'Re: {subject}',
				'body'    => "Hi {name},\n\nThanks for reaching out to {site}! We received your message and are reviewing the details now. You can expect a full response within 1 business day.\n\nBest regards,\n{site}",
			),
			'book_call' => array(
				'label'   => 'Invite to a quick call',
				'subject' => 'Quick call about: {subject}',
				'body'    => "Hi {name},\n\nThanks for your inquiry! I would love to hop on a quick 15-minute call to understand your goals and share clear next steps.\n\nReply with two times that work well for you this week.\n\nBest regards,\n{site}",
			),
			'more_info' => array(
				'label'   => 'Ask for more details',
				'subject' => 'A couple quick questions — {subject}',
				'body'    => "Hi {name},\n\nThanks for getting in touch. To give you the most accurate answer and timeline, could you share:\n\n1. Your target launch or deadline\n2. Any links, examples, or budget range you have in mind\n\nLooking forward to your reply!\n\nBest regards,\n{site}",
			),
		);
	}

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menus' ), 30 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_actions' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_notices', array( __CLASS__, 'global_failed_mail_notice' ) );

		// AJAX handlers (Inbox, Quick-Preview Drawer, Quick Reply, Follow-Up Reminders).
		add_action( 'wp_ajax_lvcf7_update_status', array( __CLASS__, 'ajax_update_status' ) );
		add_action( 'wp_ajax_lvcf7_save_note', array( __CLASS__, 'ajax_save_note' ) );
		add_action( 'wp_ajax_lvcf7_get_lead', array( __CLASS__, 'ajax_get_lead' ) );
		add_action( 'wp_ajax_lvcf7_set_followup', array( __CLASS__, 'ajax_set_followup' ) );
		add_action( 'wp_ajax_lvcf7_mark_replied', array( __CLASS__, 'ajax_mark_replied' ) );
		add_action( 'wp_ajax_lvcf7_send_reply', array( __CLASS__, 'ajax_send_reply' ) );
		add_action( 'wp_ajax_lvcf7_restore_lead', array( __CLASS__, 'ajax_restore_lead' ) );
		add_action( 'wp_ajax_lvcf7_resend_mail', array( __CLASS__, 'ajax_resend_mail' ) );
		add_action( 'wp_ajax_lvcf7_test_webhook', array( __CLASS__, 'ajax_test_webhook' ) );
	}

	public static function register_menus() {
		$stats     = LVCF7_DB::get_stats();
		$followups = LVCF7_DB::get_followup_queue();
		$badge     = '';
		if ( $stats['failed_mails'] > 0 ) {
			$badge = ' <span class="update-plugins count-' . absint( $stats['failed_mails'] ) . '"><span class="plugin-count">' . absint( $stats['failed_mails'] ) . '</span></span>';
		} elseif ( $stats['unread'] > 0 ) {
			$badge = ' <span class="awaiting-mod count-' . absint( $stats['unread'] ) . '"><span class="pending-count">' . absint( $stats['unread'] ) . '</span></span>';
		}

		$menu_icon = 'dashicons-shield-alt';
		$svg_path  = LVCF7_DIR . 'assets/img/menu-icon.svg';
		if ( is_readable( $svg_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$svg_raw = file_get_contents( $svg_path );
			if ( false !== $svg_raw ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
				$menu_icon = 'data:image/svg+xml;base64,' . base64_encode( $svg_raw );
			}
		}

		add_menu_page( 'LeadVault', 'LeadVault' . $badge, 'manage_options', 'lvcf7-leads', array( __CLASS__, 'render_leads_page' ), $menu_icon, 29 );
		add_submenu_page( 'lvcf7-leads', 'Inbox', 'Inbox', 'manage_options', 'lvcf7-leads', array( __CLASS__, 'render_leads_page' ) );
		add_submenu_page( 'lvcf7-leads', 'Follow-Ups & Reports', 'Follow-Ups' . ( $followups['total_action'] > 0 ? ' (' . absint( $followups['total_action'] ) . ')' : '' ), 'manage_options', 'lvcf7-followups', array( __CLASS__, 'render_followups_page' ) );
		add_submenu_page( 'lvcf7-leads', 'Rescued Emails', 'Rescued Emails' . ( $stats['failed_mails'] > 0 ? ' (' . absint( $stats['failed_mails'] ) . ')' : '' ), 'manage_options', 'lvcf7-failed-mails', array( __CLASS__, 'render_failed_page' ) );
		add_submenu_page( 'lvcf7-leads', 'Spam Safety Net', 'Spam Safety Net' . ( $stats['quarantined'] > 0 ? ' (' . absint( $stats['quarantined'] ) . ')' : '' ), 'manage_options', 'lvcf7-quarantine', array( __CLASS__, 'render_quarantine_page' ) );
		add_submenu_page( 'lvcf7-leads', 'Status & Import', 'Status & Import', 'manage_options', 'lvcf7-health', array( __CLASS__, 'render_health_page' ) );
		add_submenu_page( 'lvcf7-leads', 'Settings', 'Settings', 'manage_options', 'lvcf7-settings', array( __CLASS__, 'render_settings_page' ) );
	}

	public static function enqueue_assets( $hook ) {
		if ( false === strpos( $hook, 'lvcf7-' ) ) {
			return;
		}
		wp_enqueue_style( 'lvcf7-admin', LVCF7_URL . 'assets/css/admin.css', array(), LVCF7_VERSION );
		wp_enqueue_script( 'lvcf7-admin', LVCF7_URL . 'assets/js/admin.js', array(), LVCF7_VERSION, true );
		wp_localize_script( 'lvcf7-admin', 'LVCF7_UI', array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'lvcf7_ajax' ),
			'detailUrl' => admin_url( 'admin.php?page=lvcf7-leads&lead_id=' ),
			'statuses'  => LVCF7_DB::STATUSES,
			'siteName'  => get_bloginfo( 'name' ),
			'templates' => self::get_reply_templates(),
		) );
	}

	public static function register_settings() {
		register_setting( 'lvcf7_settings_group', 'lvcf7_settings', array(
			'type'              => 'array',
			'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
			'default'           => lvcf7_default_options(),
		) );
	}

	public static function sanitize_settings( $raw ) {
		$raw    = is_array( $raw ) ? $raw : array();
		$prefix = preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) ( $raw['reference_prefix'] ?? 'LV' ) ) );
		if ( '' === $prefix ) {
			$prefix = 'LV';
		}
		$fmt     = in_array( $raw['webhook_format'] ?? 'json', array( 'json', 'slack', 'discord' ), true ) ? $raw['webhook_format'] : 'json';
		$trigger = in_array( $raw['webhook_trigger'] ?? 'on_mail_fail', array( 'disabled', 'on_mail_fail', 'always' ), true ) ? $raw['webhook_trigger'] : 'on_mail_fail';
		return array(
			'retention_days'            => min( 3650, absint( $raw['retention_days'] ?? 0 ) ),
			'quarantine_retention_days' => min( 3650, absint( $raw['quarantine_retention_days'] ?? 30 ) ),
			'enable_mcp_abilities'      => ! empty( $raw['enable_mcp_abilities'] ) ? 1 : 0,
			'delete_on_uninstall'  => ! empty( $raw['delete_on_uninstall'] ) ? 1 : 0,
			'store_ip'             => ! empty( $raw['store_ip'] ) ? 1 : 0,
			'store_user_agent'     => ! empty( $raw['store_user_agent'] ) ? 1 : 0,
			'enable_quarantine'    => ! empty( $raw['enable_quarantine'] ) ? 1 : 0,
			'enable_auto_retry'    => ! empty( $raw['enable_auto_retry'] ) ? 1 : 0,
			'enable_admin_alert'   => ! empty( $raw['enable_admin_alert'] ) ? 1 : 0,
			'reference_prefix'     => substr( $prefix, 0, 8 ),
			'webhook_url'          => esc_url_raw( trim( (string) ( $raw['webhook_url'] ?? '' ) ), array( 'http', 'https' ) ),
			'webhook_format'       => $fmt,
			'webhook_trigger'      => $trigger,
			'webhook_secret'       => sanitize_text_field( (string) ( $raw['webhook_secret'] ?? '' ) ),
		);
	}

	public static function global_failed_mail_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$opts = lvcf7_get_options();
		if ( empty( $opts['enable_admin_alert'] ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && false !== strpos( $screen->id, 'lvcf7-' ) ) {
			return;
		}
		$stats = LVCF7_DB::get_stats();
		if ( $stats['failed_mails'] < 1 ) {
			return;
		}
		$count = absint( $stats['failed_mails'] );
		$msg   = sprintf(
			/* translators: %d: number of contact form emails that could not be delivered. */
			_n( '%d contact form email could not be delivered, but we kept it safely in your inbox.', '%d contact form emails could not be delivered, but we kept them safely in your inbox.', $count, 'leadvault-for-contact-form-7' ),
			$count
		);
		printf(
			'<div class="notice notice-warning"><p><strong>LeadVault saved your inquiries:</strong> %s <a href="%s"><strong>%s</strong></a></p></div>',
			esc_html( $msg ),
			esc_url( admin_url( 'admin.php?page=lvcf7-failed-mails' ) ),
			esc_html__( 'Review & Resend →', 'leadvault-for-contact-form-7' )
		);
	}

	/* ------------------------------------------------------------------
	 * AJAX Handlers
	 * ------------------------------------------------------------------ */

	public static function ajax_get_lead() {
		check_ajax_referer( 'lvcf7_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		$lead_id = absint( $_POST['lead_id'] ?? 0 );
		$lead    = LVCF7_DB::get_lead( $lead_id );
		if ( ! $lead ) {
			wp_send_json_error( array( 'message' => 'Lead not found.' ), 404 );
		}
		if ( 0 === $lead['is_read'] ) {
			LVCF7_DB::update_lead( $lead_id, array( 'is_read' => 1 ) );
			$lead['is_read'] = 1;
		}
		$lead['relative_time'] = self::human_time( $lead['created_at'] );
		$lead['initials']      = self::initials( $lead['contact_name'] ?: $lead['contact_email'] ?: '?' );
		$lead['avatar_color']  = self::avatar_color( $lead['contact_email'] ?: $lead['reference_id'] );
		$lead['follow_up_ymd'] = $lead['follow_up_at'] ? substr( (string) $lead['follow_up_at'], 0, 10 ) : '';
		wp_send_json_success( $lead );
	}

	public static function ajax_update_status() {
		check_ajax_referer( 'lvcf7_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		$lead_id = absint( $_POST['lead_id'] ?? 0 );
		$status  = sanitize_key( wp_unslash( $_POST['status'] ?? '' ) );
		if ( ! $lead_id || ! isset( LVCF7_DB::STATUSES[ $status ] ) ) {
			wp_send_json_error( array( 'message' => 'Invalid request.' ), 400 );
		}
		LVCF7_DB::update_lead( $lead_id, array( 'status' => $status, 'is_read' => 1 ) );
		wp_send_json_success( array( 'lead_id' => $lead_id, 'status' => $status, 'label' => LVCF7_DB::STATUSES[ $status ] ) );
	}

	public static function ajax_save_note() {
		check_ajax_referer( 'lvcf7_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		$lead_id = absint( $_POST['lead_id'] ?? 0 );
		$notes   = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) );
		if ( ! $lead_id ) {
			wp_send_json_error( array( 'message' => 'Invalid lead.' ), 400 );
		}
		LVCF7_DB::update_lead( $lead_id, array( 'notes' => $notes ) );
		wp_send_json_success( array( 'saved' => true ) );
	}

	public static function ajax_set_followup() {
		check_ajax_referer( 'lvcf7_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		$lead_id = absint( $_POST['lead_id'] ?? 0 );
		$preset  = sanitize_key( wp_unslash( $_POST['preset'] ?? '' ) );
		$date    = sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) );
		if ( ! $lead_id ) {
			wp_send_json_error( array( 'message' => 'Invalid lead.' ), 400 );
		}

		$now_ts = current_time( 'timestamp' );
		$target = null;
		if ( 'clear' === $preset ) {
			$target = null;
		} elseif ( 'tomorrow' === $preset ) {
			$target = gmdate( 'Y-m-d 09:00:00', $now_ts + DAY_IN_SECONDS );
		} elseif ( '3d' === $preset ) {
			$target = gmdate( 'Y-m-d 09:00:00', $now_ts + ( 3 * DAY_IN_SECONDS ) );
		} elseif ( '7d' === $preset ) {
			$target = gmdate( 'Y-m-d 09:00:00', $now_ts + ( 7 * DAY_IN_SECONDS ) );
		} elseif ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			$target = $date . ' 09:00:00';
		}

		LVCF7_DB::update_lead( $lead_id, array( 'follow_up_at' => $target ) );
		wp_send_json_success( array(
			'follow_up_at' => $target,
			'label'        => $target ? gmdate( 'M j', strtotime( $target ) ) : 'Cleared',
		) );
	}

	public static function ajax_mark_replied() {
		check_ajax_referer( 'lvcf7_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		$lead_id = absint( $_POST['lead_id'] ?? 0 );
		$lead    = LVCF7_DB::get_lead( $lead_id );
		if ( ! $lead ) {
			wp_send_json_error( array( 'message' => 'Lead not found.' ), 404 );
		}
		$patch = array(
			'replied_at'   => current_time( 'mysql' ),
			'follow_up_at' => null,
			'is_read'      => 1,
		);
		if ( 'new' === $lead['status'] ) {
			$patch['status'] = 'qualified';
		}
		LVCF7_DB::update_lead( $lead_id, $patch );
		wp_send_json_success( array( 'marked' => true ) );
	}

	public static function ajax_send_reply() {
		check_ajax_referer( 'lvcf7_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		$lead_id = absint( $_POST['lead_id'] ?? 0 );
		$subject = sanitize_text_field( wp_unslash( $_POST['subject'] ?? '' ) );
		$body    = sanitize_textarea_field( wp_unslash( $_POST['body'] ?? '' ) );
		$lead    = LVCF7_DB::get_lead( $lead_id );
		if ( ! $lead || '' === $lead['contact_email'] || ! is_email( $lead['contact_email'] ) ) {
			wp_send_json_error( array( 'message' => 'This inquiry has no valid email address.' ), 400 );
		}
		if ( '' === trim( $body ) ) {
			wp_send_json_error( array( 'message' => 'Please write a short message first.' ), 400 );
		}
		if ( '' === $subject ) {
			$subject = 'Re: ' . ( $lead['contact_subject'] ?: 'Your inquiry' );
		}

		$mail_error = '';
		$err_cb     = static function ( $wp_error ) use ( &$mail_error ) {
			if ( $wp_error instanceof WP_Error ) {
				$mail_error = $wp_error->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $err_cb );
		$sent = wp_mail( $lead['contact_email'], $subject, $body );
		remove_action( 'wp_mail_failed', $err_cb );
		$err_msg = '' !== $mail_error ? $mail_error : 'wp_mail() failed — check your SMTP settings.';

		LVCF7_DB::insert_mail_log( array(
			'lead_id'       => $lead_id,
			'attempt_type'  => 'reply',
			'recipient'     => $lead['contact_email'],
			'subject'       => $subject,
			'body'          => $body,
			'status'        => $sent ? 'sent' : 'failed',
			'error_message' => $sent ? '' : $err_msg,
		) );

		if ( $sent ) {
			$patch = array(
				'replied_at'   => current_time( 'mysql' ),
				'follow_up_at' => null,
				'is_read'      => 1,
			);
			if ( 'new' === $lead['status'] ) {
				$patch['status'] = 'qualified';
			}
			LVCF7_DB::update_lead( $lead_id, $patch );
			wp_send_json_success( array(
				'message' => 'Reply sent & marked as Replied!',
			) );
		}

		wp_send_json_error( array( 'message' => 'Email could not be sent — ' . $err_msg ) );
	}

	public static function ajax_restore_lead() {
		check_ajax_referer( 'lvcf7_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		$lead_id = absint( $_POST['lead_id'] ?? 0 );
		if ( ! $lead_id || ! LVCF7_DB::get_lead( $lead_id ) ) {
			wp_send_json_error( array( 'message' => 'Lead not found.' ), 404 );
		}
		LVCF7_DB::update_lead( $lead_id, array( 'is_quarantined' => 0, 'quarantine_reason' => '', 'status' => 'new' ) );
		wp_send_json_success( array( 'lead_id' => $lead_id ) );
	}

	public static function ajax_resend_mail() {
		check_ajax_referer( 'lvcf7_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		$lead_id = absint( $_POST['lead_id'] ?? 0 );
		$res     = LVCF7_Capture::resend_lead_email( $lead_id );
		if ( $res['success'] ) {
			wp_send_json_success( $res );
		}
		wp_send_json_error( $res );
	}

	public static function ajax_test_webhook() {
		check_ajax_referer( 'lvcf7_ajax', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Permission denied.' ), 403 );
		}
		$opts = lvcf7_get_options();
		$raw  = isset( $_POST['webhook_url'] ) ? sanitize_text_field( wp_unslash( $_POST['webhook_url'] ) ) : (string) $opts['webhook_url'];
		$url  = esc_url_raw( trim( $raw ), array( 'http', 'https' ) );
		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			wp_send_json_error( array( 'message' => 'Enter a valid https:// webhook URL first.' ) );
		}
		$resp = wp_safe_remote_post( $url, array(
			'headers' => array( 'Content-Type' => 'application/json; charset=utf-8' ),
			'body'    => wp_json_encode( array( 'text' => 'LeadVault test alert — connected!', 'content' => 'LeadVault test alert — connected!', 'event' => 'test.ping', 'site' => home_url( '/' ) ) ),
			'timeout' => 8,
		) );
		if ( is_wp_error( $resp ) ) {
			wp_send_json_error( array( 'message' => $resp->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		if ( $code >= 200 && $code < 300 ) {
			wp_send_json_success( array( 'message' => 'Connected! Alert channel replied with HTTP ' . $code . '.' ) );
		}
		wp_send_json_error( array( 'message' => 'Endpoint returned HTTP ' . $code . '.' ) );
	}

	/* ------------------------------------------------------------------
	 * Classic POST / GET Actions
	 * ------------------------------------------------------------------ */

	public static function handle_actions() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( isset( $_POST['lvcf7_action'] ) && 'update_lead' === $_POST['lvcf7_action'] ) {
			$lead_id = absint( $_POST['lead_id'] ?? 0 );
			check_admin_referer( 'lvcf7_update_lead_' . $lead_id );
			$fu = sanitize_text_field( wp_unslash( $_POST['follow_up_date'] ?? '' ) );
			LVCF7_DB::update_lead( $lead_id, array(
				'status'       => sanitize_key( wp_unslash( $_POST['lead_status'] ?? 'new' ) ),
				'notes'        => sanitize_textarea_field( wp_unslash( $_POST['lead_notes'] ?? '' ) ),
				'follow_up_at' => preg_match( '/^\d{4}-\d{2}-\d{2}$/', $fu ) ? $fu . ' 09:00:00' : null,
				'is_read'      => 1,
			) );
			wp_safe_redirect( add_query_arg( array( 'page' => 'lvcf7-leads', 'lead_id' => $lead_id, 'lvcf7_msg' => 'updated' ), admin_url( 'admin.php' ) ) );
			exit;
		}
		if ( isset( $_POST['lvcf7_action'] ) && 'resend_mail' === $_POST['lvcf7_action'] ) {
			$lead_id = absint( $_POST['lead_id'] ?? 0 );
			check_admin_referer( 'lvcf7_resend_mail_' . $lead_id );
			$raw_to = isset( $_POST['resend_recipient'] ) ? sanitize_text_field( wp_unslash( $_POST['resend_recipient'] ) ) : '';
			$to     = implode( ', ', lvcf7_parse_emails( $raw_to ) );
			$res    = LVCF7_Capture::resend_lead_email( $lead_id, $to );
			wp_safe_redirect( add_query_arg( array( 'page' => 'lvcf7-leads', 'lead_id' => $lead_id, 'lvcf7_msg' => $res['success'] ? 'resent_ok' : 'resent_fail' ), admin_url( 'admin.php' ) ) );
			exit;
		}
		if ( isset( $_POST['lvcf7_action'] ) && 'replay_webhook' === $_POST['lvcf7_action'] ) {
			$lead_id = absint( $_POST['lead_id'] ?? 0 );
			check_admin_referer( 'lvcf7_replay_webhook_' . $lead_id );
			$res = LVCF7_Automation::dispatch_webhook( $lead_id, 'webhook.replay' );
			wp_safe_redirect( add_query_arg( array( 'page' => 'lvcf7-leads', 'lead_id' => $lead_id, 'lvcf7_msg' => $res['success'] ? 'wh_ok' : 'wh_fail' ), admin_url( 'admin.php' ) ) );
			exit;
		}
		if ( isset( $_POST['lvcf7_action'] ) && 'resend_all_failed' === $_POST['lvcf7_action'] ) {
			check_admin_referer( 'lvcf7_resend_all_failed' );
			$failed = LVCF7_DB::query_leads( array( 'mail_status' => 'failed', 'is_quarantined' => 0, 'per_page' => 50 ) );
			$ok     = 0;
			$bad    = 0;
			foreach ( $failed['items'] as $item ) {
				$r = LVCF7_Capture::resend_lead_email( (int) $item['id'] );
				if ( $r['success'] ) {
					$ok++;
				} else {
					$bad++;
				}
			}
			wp_safe_redirect( add_query_arg( array( 'page' => 'lvcf7-failed-mails', 'lvcf7_msg' => 'resent_all', 'ok' => $ok, 'bad' => $bad ), admin_url( 'admin.php' ) ) );
			exit;
		}
		if ( isset( $_POST['lvcf7_action'] ) && 'test_lead' === $_POST['lvcf7_action'] ) {
			check_admin_referer( 'lvcf7_test_lead' );
			$lid = LVCF7_DB::insert_lead( array(
				'form_id'         => 0,
				'form_title'      => 'Sample Contact Form',
				'status'          => 'new',
				'mail_status'     => 'sent',
				'contact_name'    => 'Sarah Chen',
				'contact_email'   => 'sarah.chen@brightworks.co',
				'contact_subject' => 'Website Redesign & SEO Inquiry',
				'fields'          => array(
					'message' => 'Hi team! We are planning a website redesign and SEO sprint for Q1 and would love a quick scope estimate and timeline.',
					'company' => 'BrightWorks Co.',
					'budget'  => '$5,000 – $10,000',
				),
				'consent_receipt' => array( array( 'field' => 'privacy-consent', 'statement' => 'I agree to let LeadVault store my inquiry so the team can reply.', 'accepted' => true, 'recorded_at' => gmdate( 'c' ), 'page_url' => home_url( '/contact/' ), 'ip_address' => '127.0.0.1' ) ),
				'lead_score'      => 88,
				'tags'            => 'Hot Lead, Work Email, Sample',
				'follow_up_at'    => gmdate( 'Y-m-d 09:00:00', current_time( 'timestamp' ) ),
			) );
			wp_safe_redirect( add_query_arg( array( 'page' => 'lvcf7-leads', 'lvcf7_msg' => 'test_ok', 'preview' => $lid ), admin_url( 'admin.php' ) ) );
			exit;
		}
		if ( isset( $_POST['lvcf7_action'] ) && 'import_source' === $_POST['lvcf7_action'] ) {
			check_admin_referer( 'lvcf7_import_source' );
			$src = sanitize_key( wp_unslash( $_POST['source'] ?? '' ) );
			$res = 'flamingo' === $src ? LVCF7_Tools::import_from_flamingo() : LVCF7_Tools::import_from_cfdb7();
			wp_safe_redirect( add_query_arg( array( 'page' => 'lvcf7-health', 'lvcf7_msg' => 'imported', 'cnt' => $res['imported'] ), admin_url( 'admin.php' ) ) );
			exit;
		}
		if ( isset( $_GET['lvcf7_delete'] ) ) {
			$lead_id = absint( $_GET['lvcf7_delete'] );
			check_admin_referer( 'lvcf7_delete_lead_' . $lead_id );
			LVCF7_DB::delete_lead( $lead_id );
			wp_safe_redirect( add_query_arg( array( 'page' => 'lvcf7-leads', 'lvcf7_msg' => 'deleted' ), admin_url( 'admin.php' ) ) );
			exit;
		}
		if ( isset( $_GET['lvcf7_restore'] ) ) {
			$lead_id = absint( $_GET['lvcf7_restore'] );
			check_admin_referer( 'lvcf7_restore_lead_' . $lead_id );
			LVCF7_DB::update_lead( $lead_id, array( 'is_quarantined' => 0, 'quarantine_reason' => '', 'status' => 'new' ) );
			wp_safe_redirect( add_query_arg( array( 'page' => 'lvcf7-quarantine', 'lvcf7_msg' => 'restored' ), admin_url( 'admin.php' ) ) );
			exit;
		}
		if ( isset( $_POST['lvcf7_bulk_apply'] ) && ! empty( $_POST['lead_ids'] ) && is_array( $_POST['lead_ids'] ) ) {
			check_admin_referer( 'lvcf7_bulk_leads' );
			$bulk = sanitize_key( wp_unslash( $_POST['bulk_action'] ?? '' ) );
			$ids  = array_map( 'absint', $_POST['lead_ids'] );
			$cnt  = 0;
			foreach ( $ids as $id ) {
				if ( 'delete' === $bulk && LVCF7_DB::delete_lead( $id ) ) {
					$cnt++;
				} elseif ( 'mark_read' === $bulk && LVCF7_DB::update_lead( $id, array( 'is_read' => 1 ) ) ) {
					$cnt++;
				} elseif ( 'restore' === $bulk && LVCF7_DB::update_lead( $id, array( 'is_quarantined' => 0, 'quarantine_reason' => '', 'status' => 'new' ) ) ) {
					$cnt++;
				} elseif ( 0 === strpos( $bulk, 'status_' ) ) {
					$st = substr( $bulk, 7 );
					if ( isset( LVCF7_DB::STATUSES[ $st ] ) && LVCF7_DB::update_lead( $id, array( 'status' => $st ) ) ) {
						$cnt++;
					}
				}
			}
			$target_page = 'restore' === $bulk ? 'lvcf7-quarantine' : 'lvcf7-leads';
			wp_safe_redirect( add_query_arg( array( 'page' => $target_page, 'lvcf7_msg' => 'bulk', 'cnt' => $cnt ), admin_url( 'admin.php' ) ) );
			exit;
		}
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	public static function initials( $text ) {
		$text  = trim( (string) $text );
		$parts = preg_split( '/[\s@._-]+/', $text );
		if ( count( $parts ) >= 2 && '' !== $parts[0] && '' !== $parts[1] ) {
			return strtoupper( substr( $parts[0], 0, 1 ) . substr( $parts[1], 0, 1 ) );
		}
		return strtoupper( substr( $text ?: '?', 0, 2 ) );
	}

	public static function avatar_color( $seed ) {
		$palette = array( '#0f766e', '#0369a1', '#4338ca', '#b45309', '#be123c', '#0f262a' );
		return $palette[ abs( crc32( (string) $seed ) ) % count( $palette ) ];
	}

	public static function human_time( $mysql_dt ) {
		$ts = strtotime( (string) $mysql_dt );
		if ( ! $ts ) {
			return (string) $mysql_dt;
		}
		$diff = current_time( 'timestamp' ) - $ts;
		if ( $diff < 60 ) {
			return 'Just now';
		}
		if ( $diff < HOUR_IN_SECONDS ) {
			return floor( $diff / 60 ) . 'm ago';
		}
		if ( $diff < DAY_IN_SECONDS ) {
			return floor( $diff / HOUR_IN_SECONDS ) . 'h ago';
		}
		if ( $diff < 2 * DAY_IN_SECONDS ) {
			return 'Yesterday';
		}
		if ( $diff < 7 * DAY_IN_SECONDS ) {
			return floor( $diff / DAY_IN_SECONDS ) . 'd ago';
		}
		return gmdate( 'M j, Y', $ts );
	}

	private static function score_pill( $score ) {
		$s     = (int) $score;
		$label = $s >= 75 ? 'Hot' : ( $s >= 45 ? 'Good' : 'Low' );
		$cls   = $s >= 75 ? 'is-high' : ( $s >= 45 ? 'is-mid' : 'is-low' );
		return sprintf( '<span class="lv-score %s" title="Lead quality score: %d/100">%d · %s</span>', esc_attr( $cls ), $s, $s, esc_html( $label ) );
	}

	/* ------------------------------------------------------------------
	 * Header & Navigation
	 * ------------------------------------------------------------------ */

	private static function render_shell_header( $active_tab, $stats ) {
		$fu   = LVCF7_DB::get_followup_queue();
		$tabs = array(
			'lvcf7-leads'        => array( 'label' => 'Inbox', 'icon' => 'dashicons-email-alt', 'count' => $stats['total'] ),
			'lvcf7-followups'    => array( 'label' => 'Follow-Ups & Reports', 'icon' => 'dashicons-calendar-alt', 'count' => $fu['total_action'], 'alert' => count( $fu['overdue'] ) > 0 ),
			'lvcf7-failed-mails' => array( 'label' => 'Rescued Emails', 'icon' => 'dashicons-backup', 'count' => $stats['failed_mails'], 'alert' => $stats['failed_mails'] > 0 ),
			'lvcf7-quarantine'   => array( 'label' => 'Spam Safety Net', 'icon' => 'dashicons-shield', 'count' => $stats['quarantined'] ),
			'lvcf7-health'       => array( 'label' => 'Status & Import', 'icon' => 'dashicons-heart', 'count' => null ),
			'lvcf7-settings'     => array( 'label' => 'Settings', 'icon' => 'dashicons-admin-generic', 'count' => null ),
		);
		$export_url = wp_nonce_url( add_query_arg( array( 'action' => 'lvcf7_export_csv' ), admin_url( 'admin-post.php' ) ), 'lvcf7_export_csv' );
		?>
		<header class="lv-header">
			<div class="lv-header-left">
				<span class="lv-mark"><img src="<?php echo esc_url( LVCF7_URL . 'assets/img/leadvault-mark.svg' ); ?>" width="44" height="44" alt="LeadVault" /></span>
				<div>
					<div class="lv-title-line">
						<h1>LeadVault</h1>
						<span class="lv-status-pill <?php echo $stats['failed_mails'] > 0 ? 'is-warn' : ''; ?>">
							<span class="lv-dot"></span>
							<?php echo $stats['failed_mails'] > 0 ? esc_html( $stats['failed_mails'] . ' email needs resend' ) : esc_html__( 'All inquiries protected', 'leadvault-for-contact-form-7' ); ?>
						</span>
					</div>
					<p class="lv-subtitle"><?php esc_html_e( 'Save every Contact Form 7 inquiry, reply faster, and never miss a follow-up.', 'leadvault-for-contact-form-7' ); ?></p>
				</div>
			</div>
			<div class="lv-header-actions">
				<form method="post" style="margin:0">
					<?php wp_nonce_field( 'lvcf7_test_lead' ); ?>
					<input type="hidden" name="lvcf7_action" value="test_lead" />
					<button type="submit" class="lv-btn lv-btn-secondary">+ <?php esc_html_e( 'Add Sample Lead', 'leadvault-for-contact-form-7' ); ?></button>
				</form>
				<a href="<?php echo esc_url( $export_url ); ?>" class="lv-btn lv-btn-primary">
					<span class="dashicons dashicons-download"></span> <?php esc_html_e( 'Export CSV', 'leadvault-for-contact-form-7' ); ?>
				</a>
			</div>
		</header>

		<nav class="lv-nav" aria-label="LeadVault Navigation">
			<?php foreach ( $tabs as $slug => $tab ) : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>" class="lv-nav-item <?php echo $active_tab === $slug ? 'is-active' : ''; ?> <?php echo ! empty( $tab['alert'] ) ? 'is-alert' : ''; ?>">
					<span class="dashicons <?php echo esc_attr( $tab['icon'] ); ?>"></span>
					<span><?php echo esc_html( $tab['label'] ); ?></span>
					<?php if ( null !== $tab['count'] ) : ?>
						<span class="lv-nav-count"><?php echo esc_html( number_format_i18n( $tab['count'] ) ); ?></span>
					<?php endif; ?>
				</a>
			<?php endforeach; ?>
		</nav>
		<?php
		self::render_notices();
	}

	private static function render_notices() {
		if ( empty( $_GET['lvcf7_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice.
			return;
		}
		$msg = sanitize_key( wp_unslash( $_GET['lvcf7_msg'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice.
		$ok_cnt  = isset( $_GET['ok'] ) ? absint( wp_unslash( $_GET['ok'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice.
		$bad_cnt = isset( $_GET['bad'] ) ? absint( wp_unslash( $_GET['bad'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice.
		$gen_cnt = isset( $_GET['cnt'] ) ? absint( wp_unslash( $_GET['cnt'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice.
		$map = array(
			'updated'     => array( 'success', 'Changes saved.' ),
			'resent_ok'   => array( 'success', 'Email sent successfully!' ),
			'resent_all'  => array( $bad_cnt > 0 ? 'info' : 'success', sprintf( 'Resend complete: %d sent, %d still failing (check SMTP settings if any failed).', $ok_cnt, $bad_cnt ) ),
			'resent_fail' => array( 'error', 'Could not send email — check your email/SMTP settings.' ),
			'wh_ok'       => array( 'success', 'Backup alert sent successfully.' ),
			'wh_fail'     => array( 'error', 'Backup alert failed — check your webhook URL.' ),
			'test_ok'     => array( 'success', 'Sample lead added with a follow-up reminder for today! Try the Quick-Reply Templates in the drawer.' ),
			'restored'    => array( 'success', 'Inquiry moved back into your Inbox.' ),
			'imported'    => array( 'success', sprintf( 'Imported %d past inquiry(ies). Duplicates were skipped.', $gen_cnt ) ),
			'deleted'     => array( 'success', 'Inquiry permanently deleted.' ),
			'bulk'        => array( 'success', sprintf( 'Updated %d inquiry(ies).', $gen_cnt ) ),
		);
		if ( isset( $map[ $msg ] ) ) {
			printf( '<div class="lv-banner is-%1$s">%2$s</div>', esc_attr( $map[ $msg ][0] ), esc_html( $map[ $msg ][1] ) );
		}
	}

	/* ------------------------------------------------------------------
	 * Inbox Insights Strip
	 * ------------------------------------------------------------------ */

	private static function render_insights( $stats ) {
		$series  = $stats['daily_series'] ?? array();
		$max_day = 1;
		foreach ( $series as $pt ) {
			if ( $pt['count'] > $max_day ) {
				$max_day = $pt['count'];
			}
		}
		$rep = LVCF7_DB::get_reports_data();
		$fu  = LVCF7_DB::get_followup_queue();
		?>
		<div class="lv-overview">
			<div class="lv-card lv-chart-card">
				<div class="lv-card-head">
					<div>
						<h3>Last 7 Days Activity</h3>
						<p><?php echo esc_html( sprintf( '%d new this week · %d today · Best day: %s', $stats['last_7_days'], $stats['today'], $rep['best_day'] ) ); ?></p>
					</div>
					<strong class="lv-big-num"><?php echo esc_html( number_format_i18n( $stats['total'] ) ); ?> <span>total</span></strong>
				</div>
				<div class="lv-bars" role="img" aria-label="Inquiries per day for the past 7 days">
					<?php foreach ( $series as $pt ) : ?>
						<?php $pct = $pt['count'] > 0 ? max( 12, (int) round( ( $pt['count'] / $max_day ) * 100 ) ) : 4; ?>
						<div class="lv-bar-col" title="<?php echo esc_attr( $pt['date'] . ': ' . $pt['count'] . ' lead(s)' ); ?>">
							<span class="lv-bar-val"><?php echo $pt['count'] > 0 ? esc_html( $pt['count'] ) : ''; ?></span>
							<div class="lv-bar-track"><div class="lv-bar-fill <?php echo $pt['count'] > 0 ? 'has-val' : ''; ?>" style="height:<?php echo esc_attr( $pct ); ?>%"></div></div>
							<span class="lv-bar-lbl"><?php echo esc_html( $pt['label'] ); ?></span>
						</div>
					<?php endforeach; ?>
				</div>
			</div>

			<div class="lv-card">
				<div class="lv-card-head">
					<div>
						<h3>Today's Action Snapshot</h3>
						<p>See who needs your reply right now.</p>
					</div>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=lvcf7-followups' ) ); ?>" class="lv-text-link">Open follow-ups →</a>
				</div>
				<div class="lv-snap-grid">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=lvcf7-followups' ) ); ?>" class="lv-snap <?php echo count( $fu['overdue'] ) ? 'is-alert' : ''; ?>">
						<strong><?php echo esc_html( count( $fu['overdue'] ) ); ?></strong><span>Overdue</span>
					</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=lvcf7-followups' ) ); ?>" class="lv-snap">
						<strong><?php echo esc_html( count( $fu['due_today'] ) ); ?></strong><span>Due Today</span>
					</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=lvcf7-followups' ) ); ?>" class="lv-snap">
						<strong><?php echo esc_html( $rep['reply_rate'] ); ?>%</strong><span>Reply Rate</span>
					</a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=lvcf7-followups' ) ); ?>" class="lv-snap">
						<strong><?php echo esc_html( $rep['peak_hour'] ); ?></strong><span>Peak Hour</span>
					</a>
				</div>
			</div>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------
	 * Main Screens
	 * ------------------------------------------------------------------ */

	public static function render_leads_page() {
		if ( ! empty( $_GET['lead_id'] ) ) {
			self::render_lead_detail( absint( $_GET['lead_id'] ) );
			return;
		}
		self::render_list_view( 'lvcf7-leads', '', 0 );
	}

	public static function render_failed_page() {
		self::render_list_view( 'lvcf7-failed-mails', 'failed', 0 );
	}

	public static function render_quarantine_page() {
		self::render_list_view( 'lvcf7-quarantine', '', 1 );
	}

	private static function render_list_view( $active_tab, $forced_mail, $quarantined ) {
		$stats       = LVCF7_DB::get_stats();
		$form_id     = isset( $_GET['form_id'] ) && '' !== $_GET['form_id'] ? (int) $_GET['form_id'] : -1;
		$status      = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$quick       = isset( $_GET['qf'] ) ? sanitize_key( wp_unslash( $_GET['qf'] ) ) : '';
		$mail_status = '' !== $forced_mail ? $forced_mail : ( isset( $_GET['mail_status'] ) ? sanitize_key( wp_unslash( $_GET['mail_status'] ) ) : '' );
		$search      = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$paged       = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$per_page    = 20;

		$result = LVCF7_DB::query_leads( array(
			'form_id'        => $form_id > 0 ? $form_id : 0,
			'status'         => $status,
			'mail_status'    => $mail_status,
			'is_quarantined' => $quarantined,
			'quick_filter'   => $quick,
			'search'         => $search,
			'per_page'       => $per_page,
			'page'           => $paged,
		) );
		$total_pages = max( 1, (int) ceil( $result['total'] / $per_page ) );
		$forms       = LVCF7_DB::get_distinct_forms();
		?>
		<div class="wrap lv-wrap" data-auto-preview="<?php echo esc_attr( absint( $_GET['preview'] ?? 0 ) ); ?>">
			<?php self::render_shell_header( $active_tab, $stats ); ?>

			<?php if ( 'lvcf7-leads' === $active_tab ) : ?>
				<?php self::render_insights( $stats ); ?>
			<?php elseif ( 'lvcf7-failed-mails' === $active_tab ) : ?>
				<div class="lv-callout lv-callout-flex">
					<div>
						<strong>Your safety net for broken emails.</strong>
						<span>Every inquiry below hit a mail server error, so LeadVault saved it safely here and retries automatically.</span>
					</div>
					<?php if ( $stats['failed_mails'] > 0 ) : ?>
						<form method="post" style="margin:0">
							<?php wp_nonce_field( 'lvcf7_resend_all_failed' ); ?>
							<input type="hidden" name="lvcf7_action" value="resend_all_failed" />
							<button type="submit" class="lv-btn lv-btn-accent lv-btn-sm">Resend All (<?php echo esc_html( $stats['failed_mails'] ); ?>)</button>
						</form>
					<?php endif; ?>
				</div>
			<?php elseif ( 'lvcf7-quarantine' === $active_tab ) : ?>
				<div class="lv-callout"><strong>Never lose a real customer to an aggressive spam filter.</strong> Blocked submissions sit quietly here instead of vanishing forever. Click <strong>Restore</strong> to move any real customer back into your Inbox.</div>
			<?php endif; ?>

			<div class="lv-card lv-inbox-card">
				<div class="lv-inbox-top">
					<?php if ( 'lvcf7-leads' === $active_tab ) : ?>
						<div class="lv-chips">
							<?php
							$chips = array(
								''       => array( 'All', $stats['total'] ),
								'unread' => array( 'Unread', $stats['unread'] ),
								'hot'    => array( 'Hot (75+)', $stats['hot_leads'] ),
								'failed' => array( 'Needs Resend', $stats['failed_mails'] ),
								'today'  => array( 'Today', $stats['today'] ),
							);
							foreach ( $chips as $ck => $cv ) :
								$url = add_query_arg( array( 'page' => 'lvcf7-leads', 'qf' => $ck ?: null ), admin_url( 'admin.php' ) );
								?>
								<a href="<?php echo esc_url( $url ); ?>" class="lv-chip <?php echo $quick === $ck ? 'is-active' : ''; ?>"><?php echo esc_html( $cv[0] ); ?> <span><?php echo esc_html( $cv[1] ); ?></span></a>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>

					<form method="get" class="lv-search-bar">
						<input type="hidden" name="page" value="<?php echo esc_attr( $active_tab ); ?>" />
						<?php if ( $quick ) : ?><input type="hidden" name="qf" value="<?php echo esc_attr( $quick ); ?>" /><?php endif; ?>
						<span class="lv-search-wrap">
							<span class="dashicons dashicons-search"></span>
							<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="Search leads by name, email…" />
						</span>
						<select name="form_id" class="lv-ctrl-select">
							<option value="" <?php selected( $form_id, -1 ); ?>>All Forms</option>
							<?php foreach ( $forms as $f ) : ?>
								<?php if ( (int) $f['form_id'] <= 0 ) { continue; } ?>
								<option value="<?php echo esc_attr( $f['form_id'] ); ?>" <?php selected( $form_id, (int) $f['form_id'] ); ?>><?php echo esc_html( $f['form_title'] ?: 'Form #' . $f['form_id'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<button type="submit" class="lv-btn lv-btn-secondary lv-ctrl-btn">Filter</button>
					</form>
				</div>

				<form method="post">
					<?php wp_nonce_field( 'lvcf7_bulk_leads' ); ?>
					<div class="lv-bulk-row">
						<label class="lv-check-label"><input type="checkbox" class="lvcf7-check-all" /> <span>Select all</span></label>
						<span class="lv-selected-count" hidden></span>
						<select name="bulk_action" class="lv-ctrl-select lv-bulk-select">
							<option value="">Bulk actions…</option>
							<?php if ( $quarantined ) : ?>
								<option value="restore">Restore to Inbox</option>
							<?php else : ?>
								<option value="mark_read">Mark as read</option>
								<?php foreach ( LVCF7_DB::STATUSES as $k => $label ) : ?><option value="status_<?php echo esc_attr( $k ); ?>"><?php echo esc_html( 'Set status: ' . $label ); ?></option><?php endforeach; ?>
							<?php endif; ?>
							<option value="delete">Delete permanently</option>
						</select>
						<button type="submit" name="lvcf7_bulk_apply" value="1" class="lv-btn lv-btn-secondary lv-btn-sm lv-bulk-apply">Apply</button>
					</div>

					<?php if ( empty( $result['items'] ) ) : ?>
						<div class="lv-empty">
							<span class="dashicons <?php echo $quarantined ? 'dashicons-shield' : 'dashicons-email-alt'; ?>"></span>
							<h3><?php echo $quarantined ? 'No blocked spam right now' : 'Your inbox is clear'; ?></h3>
							<p>Whenever someone submits a Contact Form 7 form, they appear here automatically. Click "+ Add Sample Lead" above to preview quick-replies and follow-up reminders.</p>
						</div>
					<?php else : ?>
						<div class="lv-list">
							<?php foreach ( $result['items'] as $lead ) : ?>
								<?php
								$view_url     = add_query_arg( array( 'page' => 'lvcf7-leads', 'lead_id' => $lead['id'] ), admin_url( 'admin.php' ) );
								$res_url      = wp_nonce_url( add_query_arg( array( 'page' => 'lvcf7-quarantine', 'lvcf7_restore' => $lead['id'] ), admin_url( 'admin.php' ) ), 'lvcf7_restore_lead_' . $lead['id'] );
								$display_name = $lead['contact_name'] ?: $lead['contact_email'] ?: 'Inquiry #' . $lead['id'];
								$snippet      = '';
								foreach ( array( 'project-summary', 'your-message', 'message', 'notes-field' ) as $mk ) {
									if ( ! empty( $lead['fields'][ $mk ] ) && is_string( $lead['fields'][ $mk ] ) ) {
										$snippet = wp_trim_words( $lead['fields'][ $mk ], 14 );
										break;
									}
								}
								?>
								<article class="lv-row <?php echo 0 === $lead['is_read'] ? 'is-unread' : ''; ?>" data-lead-id="<?php echo esc_attr( $lead['id'] ); ?>">
									<div class="lv-row-check"><input type="checkbox" name="lead_ids[]" value="<?php echo esc_attr( $lead['id'] ); ?>" /></div>
									<div class="lv-avatar" style="background:<?php echo esc_attr( self::avatar_color( $lead['contact_email'] ?: $lead['reference_id'] ) ); ?>"><?php echo esc_html( self::initials( $display_name ) ); ?></div>
									<div class="lv-row-main lv-open-drawer" data-lead-id="<?php echo esc_attr( $lead['id'] ); ?>">
										<div class="lv-row-top">
											<strong><?php echo esc_html( $display_name ); ?></strong>
											<?php if ( 0 === $lead['is_read'] ) : ?><span class="lv-unread-dot" title="Unread"></span><?php endif; ?>
											<?php if ( ! empty( $lead['replied_at'] ) ) : ?><span class="lv-pill is-ok">Replied</span><?php endif; ?>
										</div>
										<div class="lv-row-subject">
											<?php echo esc_html( $lead['contact_subject'] ?: $lead['form_title'] ?: 'Form inquiry' ); ?>
											<?php if ( $snippet ) : ?><span class="lv-row-snip"> — <?php echo esc_html( $snippet ); ?></span><?php endif; ?>
										</div>
										<div class="lv-row-meta">
											<span class="lv-meta-ref"><?php echo esc_html( $lead['reference_id'] ); ?></span>
											<span class="lv-meta-form"><?php echo esc_html( $lead['form_title'] ?: 'Form #' . $lead['form_id'] ); ?></span>
											<?php echo wp_kses_post( self::score_pill( $lead['lead_score'] ) ); ?>
											<?php if ( 'failed' === $lead['mail_status'] ) : ?><span class="lv-pill is-fail">Email failed</span><?php endif; ?>
											<?php if ( ! empty( $lead['follow_up_at'] ) && empty( $lead['replied_at'] ) ) : ?><span class="lv-pill is-warn">Follow-up: <?php echo esc_html( gmdate( 'M j', strtotime( $lead['follow_up_at'] ) ) ); ?></span><?php endif; ?>
											<?php if ( $quarantined && $lead['quarantine_reason'] ) : ?><span class="lv-pill is-warn"><?php echo esc_html( $lead['quarantine_reason'] ); ?></span><?php endif; ?>
										</div>
									</div>
									<div class="lv-row-time-col" title="<?php echo esc_attr( $lead['created_at'] ); ?>">
										<span class="lv-time-main"><?php echo esc_html( self::human_time( $lead['created_at'] ) ); ?></span>
										<span class="lv-time-sub <?php echo 'failed' === $lead['mail_status'] ? 'is-fail' : ''; ?>"><?php echo 'failed' === $lead['mail_status'] ? 'Mail failed' : ( 'sent' === $lead['mail_status'] ? 'Delivered' : 'Saved' ); ?></span>
									</div>
									<div class="lv-row-actions">
										<?php if ( $quarantined ) : ?>
											<a href="<?php echo esc_url( $res_url ); ?>" class="lv-btn lv-btn-primary lv-btn-sm">Restore</a>
										<?php else : ?>
											<select class="lv-inline-status lvcf7-inline-status" data-lead-id="<?php echo esc_attr( $lead['id'] ); ?>" aria-label="Change status">
												<?php foreach ( LVCF7_DB::STATUSES as $k => $label ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $lead['status'], $k ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
											</select>
											<?php if ( 'failed' === $lead['mail_status'] ) : ?>
												<button type="button" class="lv-btn lv-btn-accent lv-btn-sm lvcf7-ajax-resend" data-lead-id="<?php echo esc_attr( $lead['id'] ); ?>">Resend</button>
											<?php endif; ?>
											<button type="button" class="lv-icon-btn lv-open-drawer" data-lead-id="<?php echo esc_attr( $lead['id'] ); ?>" title="Quick reply &amp; preview"><span class="dashicons dashicons-email"></span></button>
										<?php endif; ?>
										<a href="<?php echo esc_url( $view_url ); ?>" class="lv-icon-btn" title="Open full record"><span class="dashicons dashicons-arrow-right-alt2"></span></a>
									</div>
								</article>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				</form>

				<?php if ( $total_pages > 1 ) : ?>
					<div class="tablenav bottom"><div class="tablenav-pages">
						<?php echo wp_kses_post( paginate_links( array( 'base' => add_query_arg( 'paged', '%#%' ), 'format' => '', 'total' => $total_pages, 'current' => $paged ) ) ); ?>
					</div></div>
				<?php endif; ?>
			</div>

			<?php self::render_drawer_shell(); ?>
		</div>
		<?php
	}

	/**
	 * NEW: Follow-Ups & Reports Screen (replaces Kanban board!).
	 */
	public static function render_followups_page() {
		$stats = LVCF7_DB::get_stats();
		$fu    = LVCF7_DB::get_followup_queue();
		$rep   = LVCF7_DB::get_reports_data();
		$max30 = 1;
		foreach ( $rep['daily_30'] as $pt ) {
			if ( $pt['count'] > $max30 ) {
				$max30 = $pt['count'];
			}
		}
		$d30_count = count( $rep['daily_30'] );
		$lbl_start = $d30_count ? gmdate( 'M j', strtotime( $rep['daily_30'][0]['date'] ) ) : '';
		$lbl_mid   = $d30_count ? gmdate( 'M j', strtotime( $rep['daily_30'][ (int) floor( $d30_count / 2 ) ]['date'] ) ) : '';
		$lbl_end   = 'Today';
		$total_30  = array_sum( array_column( $rep['daily_30'], 'count' ) );

		$groups = array(
			array( 'key' => 'overdue',   'title' => 'Overdue Follow-Ups', 'short' => 'Overdue',      'sub' => 'Needs reply first',  'icon' => 'dashicons-warning',      'desc' => 'Passed their due date — reply first.', 'items' => $fu['overdue'],   'tone' => 'is-fail' ),
			array( 'key' => 'today',     'title' => 'Due Today',          'short' => 'Due Today',    'sub' => 'Scheduled for today','icon' => 'dashicons-calendar-alt', 'desc' => 'Scheduled follow-ups for today.',      'items' => $fu['due_today'], 'tone' => 'is-amber' ),
			array( 'key' => 'unreplied', 'title' => 'Waiting 24h+',       'short' => 'Waiting 24h+', 'sub' => 'No reply logged yet','icon' => 'dashicons-clock',        'desc' => 'No reply logged after 24 hours.',      'items' => $fu['unreplied'], 'tone' => 'is-blue' ),
			array( 'key' => 'upcoming',  'title' => 'Upcoming Reminders', 'short' => 'Upcoming',     'sub' => 'Tomorrow or later',  'icon' => 'dashicons-calendar',     'desc' => 'Scheduled for tomorrow or later.',     'items' => $fu['upcoming'],  'tone' => 'is-teal' ),
		);
		$has_any_fu = ( count( $fu['overdue'] ) + count( $fu['due_today'] ) + count( $fu['unreplied'] ) + count( $fu['upcoming'] ) ) > 0;
		$y_top      = ( $max30 >= 2 && $max30 % 2 === 1 ) ? $max30 + 1 : max( 2, $max30 );
		$y_mid      = (int) ( $y_top / 2 );
		?>
		<div class="wrap lv-wrap">
			<?php self::render_shell_header( 'lvcf7-followups', $stats ); ?>

			<div class="lv-fu-kpis">
				<?php foreach ( $groups as $g ) : ?>
					<div class="lv-fu-kpi <?php echo esc_attr( $g['tone'] ); ?> <?php echo count( $g['items'] ) > 0 ? 'has-items' : ''; ?>">
						<span class="lv-set-icon"><span class="dashicons <?php echo esc_attr( $g['icon'] ); ?>"></span></span>
						<div>
							<strong><?php echo esc_html( count( $g['items'] ) ); ?></strong>
							<span><?php echo esc_html( $g['short'] ); ?></span>
							<small><?php echo esc_html( $g['sub'] ); ?></small>
						</div>
					</div>
				<?php endforeach; ?>
			</div>

			<div class="lv-split lv-rep-split">
				<div class="lv-fu-col">
					<?php if ( ! $has_any_fu ) : ?>
						<div class="lv-card lv-fu-allclear">
							<span class="lv-allclear-icon"><span class="dashicons dashicons-yes-alt"></span></span>
							<div>
								<h3><?php esc_html_e( "You're all caught up!", 'leadvault-for-contact-form-7' ); ?></h3>
								<p><?php esc_html_e( 'No overdue reminders or unanswered 24h+ inquiries. Open any lead in your Inbox to schedule a follow-up.', 'leadvault-for-contact-form-7' ); ?></p>
							</div>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=lvcf7-leads' ) ); ?>" class="lv-btn lv-btn-secondary lv-btn-sm"><?php esc_html_e( 'Open Inbox →', 'leadvault-for-contact-form-7' ); ?></a>
						</div>
					<?php else : ?>
						<?php foreach ( $groups as $g ) : ?>
							<?php if ( empty( $g['items'] ) ) { continue; } ?>
							<div class="lv-card">
								<div class="lv-card-head">
									<div class="lv-set-head">
										<span class="lv-set-icon is-sm <?php echo esc_attr( $g['tone'] ); ?>"><span class="dashicons <?php echo esc_attr( $g['icon'] ); ?>"></span></span>
										<div><h3><?php echo esc_html( $g['title'] ); ?></h3><p><?php echo esc_html( $g['desc'] ); ?></p></div>
									</div>
									<span class="lv-pill <?php echo esc_attr( 'is-fail' === $g['tone'] ? 'is-fail' : ( 'is-teal' === $g['tone'] ? 'is-ok' : 'is-warn' ) ); ?>"><?php echo esc_html( count( $g['items'] ) ); ?></span>
								</div>
								<div class="lv-fu-list">
									<?php foreach ( $g['items'] as $lead ) : ?>
										<?php $name = $lead['contact_name'] ?: $lead['contact_email'] ?: 'Inquiry #' . $lead['id']; ?>
										<div class="lv-fu-row" data-lead-id="<?php echo esc_attr( $lead['id'] ); ?>">
											<div class="lv-avatar lv-avatar-sm" style="background:<?php echo esc_attr( self::avatar_color( $lead['contact_email'] ?: $lead['reference_id'] ) ); ?>"><?php echo esc_html( self::initials( $name ) ); ?></div>
											<div class="lv-fu-main lv-open-drawer" data-lead-id="<?php echo esc_attr( $lead['id'] ); ?>">
												<strong><?php echo esc_html( $name ); ?></strong>
												<span class="lv-muted"> · <?php echo esc_html( $lead['contact_subject'] ?: $lead['form_title'] ); ?></span>
												<div class="lv-muted">Received <?php echo esc_html( self::human_time( $lead['created_at'] ) ); ?><?php if ( $lead['follow_up_at'] ) : ?> · Due <?php echo esc_html( gmdate( 'M j', strtotime( $lead['follow_up_at'] ) ) ); ?><?php endif; ?></div>
											</div>
											<div class="lv-fu-actions">
												<button type="button" class="lv-btn lv-btn-primary lv-btn-sm lv-open-drawer" data-lead-id="<?php echo esc_attr( $lead['id'] ); ?>">Reply</button>
												<button type="button" class="lv-btn lv-btn-secondary lv-btn-sm lv-snooze-btn" data-lead-id="<?php echo esc_attr( $lead['id'] ); ?>" data-preset="tomorrow">+1d</button>
												<button type="button" class="lv-btn lv-btn-secondary lv-btn-sm lv-snooze-btn" data-lead-id="<?php echo esc_attr( $lead['id'] ); ?>" data-preset="3d">+3d</button>
												<button type="button" class="lv-btn lv-btn-secondary lv-btn-sm lv-mark-replied-btn" data-lead-id="<?php echo esc_attr( $lead['id'] ); ?>">Done ✓</button>
											</div>
										</div>
									<?php endforeach; ?>
								</div>
							</div>
						<?php endforeach; ?>
					<?php endif; ?>

					<div class="lv-card">
						<div class="lv-card-head">
							<div><h3>Top Performing Forms</h3><p>Which forms generate the most inquiries.</p></div>
							<span class="lv-pill is-ok"><?php echo esc_html( count( $rep['top_forms'] ) ); ?> active</span>
						</div>
						<?php if ( empty( $rep['top_forms'] ) ) : ?>
							<p class="lv-muted">No form data yet.</p>
						<?php else : ?>
							<div class="lv-topforms">
								<?php foreach ( $rep['top_forms'] as $idx => $tf ) : ?>
									<div class="lv-topform-row">
										<div class="lv-topform-head">
											<span class="lv-rank is-r<?php echo esc_attr( min( 3, $idx + 1 ) ); ?>"><?php echo esc_html( $idx + 1 ); ?></span>
											<strong><?php echo esc_html( $tf['form_title'] ); ?></strong>
											<span class="lv-topform-last"><?php echo esc_html( ! empty( $tf['last_at'] ) ? 'Last ' . self::human_time( $tf['last_at'] ) : '' ); ?></span>
											<span class="lv-topform-stat"><b><?php echo esc_html( $tf['count'] ); ?></b> · <?php echo esc_html( $tf['share_pct'] ); ?>%</span>
										</div>
										<div class="lv-funnel-bar"><span class="lv-funnel-fill is-r<?php echo esc_attr( min( 3, $idx + 1 ) ); ?>" style="width:<?php echo esc_attr( max( 6, $tf['share_pct'] ) ); ?>%"></span></div>
									</div>
								<?php endforeach; ?>
							</div>
						<?php endif; ?>
					</div>
				</div>

				<div class="lv-rep-col">
					<div class="lv-card">
						<div class="lv-card-head">
							<div><h3>30-Day Inquiry Report</h3><p>Daily submissions across all active forms.</p></div>
							<span class="lv-total-badge"><strong><?php echo esc_html( $total_30 ); ?></strong> in 30d</span>
						</div>

						<div class="lv-chart30-shell">
							<div class="lv-chart-y" aria-hidden="true">
								<span class="is-top"><?php echo esc_html( $y_top ); ?></span>
								<span class="is-mid"><?php echo esc_html( $y_mid ); ?></span>
								<span class="is-zero">0</span>
							</div>
							<div class="lv-chart30-plot">
								<div class="lv-chart30-canvas">
									<div class="lv-gridline" style="top:0%"></div>
									<div class="lv-gridline" style="top:50%"></div>
									<div class="lv-bars-30" role="img" aria-label="Inquiries per day for the past 30 days">
										<?php foreach ( $rep['daily_30'] as $pt ) : ?>
											<?php $pct = $pt['count'] > 0 ? max( 8, (int) round( ( $pt['count'] / $y_top ) * 100 ) ) : 0; ?>
											<div class="lv-bar30-col" title="<?php echo esc_attr( gmdate( 'M j, Y', strtotime( $pt['date'] ) ) . ': ' . $pt['count'] . ' inquiry(ies)' ); ?>">
												<?php if ( $pct > 0 ) : ?>
													<div class="lv-bar30-fill" style="height:<?php echo esc_attr( $pct ); ?>%"><span class="lv-bar30-val"><?php echo esc_html( $pt['count'] ); ?></span></div>
												<?php else : ?>
													<span class="lv-bar30-zero" aria-hidden="true"></span>
												<?php endif; ?>
											</div>
										<?php endforeach; ?>
									</div>
								</div>
								<div class="lv-chart-axis">
									<span><?php echo esc_html( $lbl_start ); ?></span>
									<span><?php echo esc_html( $lbl_mid ); ?></span>
									<span><?php echo esc_html( $lbl_end ); ?></span>
								</div>
							</div>
						</div>

						<div class="lv-rep-kpis">
							<div class="lv-rep-tile">
								<span class="lv-rep-lbl">Reply Rate</span>
								<strong><?php echo esc_html( $rep['reply_rate'] ); ?>%</strong>
								<small><?php echo esc_html( $rep['replied'] . ' of ' . $rep['total'] . ' answered' ); ?></small>
							</div>
							<div class="lv-rep-tile">
								<span class="lv-rep-lbl">Best Day</span>
								<strong><?php echo esc_html( $rep['best_day'] ); ?></strong>
								<small><?php echo esc_html( $rep['best_day_cnt'] ? $rep['best_day_cnt'] . ' inquiries total' : 'No inquiries yet' ); ?></small>
							</div>
							<div class="lv-rep-tile">
								<span class="lv-rep-lbl">Peak Hour</span>
								<strong><?php echo esc_html( $rep['peak_hour'] ); ?></strong>
								<small><?php echo esc_html( $rep['peak_range'] ); ?></small>
							</div>
							<div class="lv-rep-tile">
								<span class="lv-rep-lbl">Spam Caught</span>
								<strong><?php echo esc_html( $rep['spam_rate'] ); ?>%</strong>
								<small><?php echo esc_html( $rep['quarantined'] . ' kept in safety net' ); ?></small>
							</div>
						</div>
					</div>
				</div>
			</div>

			<?php self::render_drawer_shell(); ?>
		</div>
		<?php
	}

	/**
	 * Slide-over Quick-Preview Drawer with Follow-Up Reminders & 1-Click Reply Templates.
	 */
	private static function render_drawer_shell() {
		$templates = self::get_reply_templates();
		?>
		<div class="lv-drawer-backdrop" hidden></div>
		<aside class="lv-drawer" aria-label="Inquiry Quick Preview" hidden>
			<div class="lv-drawer-head">
				<div class="lv-drawer-who">
					<div class="lv-avatar lv-drawer-avatar"></div>
					<div>
						<div class="lv-drawer-title-row">
							<h2 class="lv-drawer-name">Loading…</h2>
							<span class="lv-drawer-score"></span>
						</div>
						<p class="lv-drawer-email"></p>
					</div>
				</div>
				<button type="button" class="lv-icon-btn lv-drawer-close" aria-label="Close preview"><span class="dashicons dashicons-no-alt"></span></button>
			</div>

			<div class="lv-drawer-quick-actions">
				<button type="button" class="lv-btn lv-btn-secondary lv-btn-sm lv-drawer-copy-email"><span class="dashicons dashicons-admin-page"></span> Copy Email</button>
				<select class="lv-inline-status lv-drawer-status" aria-label="Lead status"></select>
				<button type="button" class="lv-btn lv-btn-secondary lv-btn-sm lv-drawer-mark-replied">Mark Replied ✓</button>
				<button type="button" class="lv-btn lv-btn-accent lv-btn-sm lv-drawer-resend" hidden>Resend Mail</button>
			</div>

			<div class="lv-drawer-body">
				<div class="lv-drawer-fields"></div>

				<div class="lv-drawer-section">
					<div class="lv-drawer-sec-head">
						<span class="lv-eyebrow">Follow-Up Reminder</span>
						<span class="lv-drawer-fu-state"></span>
					</div>
					<div class="lv-fu-pills">
						<button type="button" class="lv-chip-btn lv-drawer-snooze" data-preset="tomorrow">Tomorrow</button>
						<button type="button" class="lv-chip-btn lv-drawer-snooze" data-preset="3d">In 3 days</button>
						<button type="button" class="lv-chip-btn lv-drawer-snooze" data-preset="7d">Next week</button>
						<button type="button" class="lv-chip-btn lv-drawer-snooze is-subtle" data-preset="clear">Clear</button>
					</div>
				</div>

				<div class="lv-drawer-section lv-composer">
					<div class="lv-drawer-sec-head">
						<span class="lv-eyebrow">Quick Reply</span>
						<span class="lv-muted">Sent &amp; logged from WordPress</span>
					</div>
					<div class="lv-tpl-row">
						<?php foreach ( $templates as $tk => $tv ) : ?>
							<button type="button" class="lv-chip-btn lv-tpl-btn" data-tpl="<?php echo esc_attr( $tk ); ?>"><?php echo esc_html( $tv['label'] ); ?></button>
						<?php endforeach; ?>
					</div>
					<input type="text" class="lv-input lv-reply-subject" placeholder="Subject…" />
					<textarea class="lv-input lv-reply-body" rows="4" placeholder="Pick a template above or write your reply…"></textarea>
					<div class="lv-composer-foot">
						<button type="button" class="lv-btn lv-btn-primary lv-btn-sm lv-send-reply-btn"><span class="dashicons dashicons-email-alt"></span> Send Reply Now</button>
						<a href="#" class="lv-text-link lv-drawer-mailto">Open in mail app ↗</a>
					</div>
				</div>
			</div>

			<div class="lv-drawer-note-box">
				<label for="lv-drawer-notes" class="lv-eyebrow">Private Team Note</label>
				<textarea id="lv-drawer-notes" class="lv-input" rows="2" placeholder="Jot down next steps or call notes…"></textarea>
				<div class="lv-drawer-foot">
					<button type="button" class="lv-btn lv-btn-secondary lv-btn-sm lv-drawer-save-note">Save Note</button>
					<a href="#" class="lv-text-link lv-drawer-full-link">Open full record →</a>
				</div>
			</div>
		</aside>
		<?php
	}

	/**
	 * Status, Form Health & Migration Importer.
	 */
	public static function render_health_page() {
		$stats     = LVCF7_DB::get_stats();
		$checks    = LVCF7_Tools::get_health_checks();
		$health    = LVCF7_DB::get_form_health();
		$sources   = LVCF7_Tools::detect_import_sources();
		$passed    = count( array_filter( $checks, static function ( $c ) { return ! empty( $c['ok'] ); } ) );
		$total_chk = count( $checks );
		$importable = (int) $sources['flamingo'] + (int) $sources['cfdb7'];
		$plain_desc = array(
			'Custom Database Tables'       => 'Your inquiries are stored safely in a fast, dedicated vault.',
			'Protected Upload Directory'   => 'Uploaded customer files are locked from public access.',
			'Contact Form 7 Active'        => 'Ready to capture every new form submission automatically.',
			'Auto-Retry Queue Cron'        => 'Failed emails automatically retry in the background.',
			'GDPR Retention Cron'          => 'Old data auto-cleanup runs daily if you turn it on.',
			'WordPress Abilities / MCP API' => 'Optional AI assistant tools are ready when needed.',
		);
		?>
		<div class="wrap lv-wrap">
			<?php self::render_shell_header( 'lvcf7-health', $stats ); ?>

			<div class="lv-fu-kpis">
				<div class="lv-fu-kpi <?php echo $passed === $total_chk ? 'is-teal' : 'is-amber'; ?>">
					<span class="lv-set-icon"><span class="dashicons dashicons-shield-alt"></span></span>
					<div><strong><?php echo esc_html( $passed . '/' . $total_chk ); ?></strong><span>Safety Checks Passing</span></div>
				</div>
				<div class="lv-fu-kpi is-blue">
					<span class="lv-set-icon"><span class="dashicons dashicons-forms"></span></span>
					<div><strong><?php echo esc_html( count( $health ) ); ?></strong><span>Contact Forms Tracked</span></div>
				</div>
				<div class="lv-fu-kpi is-teal">
					<span class="lv-set-icon"><span class="dashicons dashicons-email-alt"></span></span>
					<div><strong><?php echo esc_html( $stats['total'] ); ?></strong><span>Inquiries Safely Stored</span></div>
				</div>
				<div class="lv-fu-kpi is-amber">
					<span class="lv-set-icon"><span class="dashicons dashicons-download"></span></span>
					<div><strong><?php echo esc_html( $importable ); ?></strong><span>Past Leads to Import</span></div>
				</div>
			</div>

			<div class="lv-split lv-rep-split">
				<div>
					<div class="lv-card">
						<div class="lv-card-head">
							<div><h3>Your Contact Forms</h3><p>Live delivery reliability across every Contact Form 7 form on this site.</p></div>
							<span class="lv-pill is-ok"><?php echo esc_html( count( $health ) ); ?> tracked</span>
						</div>
						<div class="lv-table-scroll">
						<table class="lv-clean-table">
							<thead><tr><th>Form Name</th><th>Total</th><th>7d / 30d</th><th>Email Delivery</th><th>Status</th><th></th></tr></thead>
							<tbody>
								<?php if ( empty( $health ) ) : ?>
									<tr><td colspan="6" class="lv-muted">No Contact Form 7 forms found yet.</td></tr>
								<?php else : ?>
									<?php foreach ( $health as $h ) : ?>
										<tr>
											<td><strong><?php echo esc_html( $h['title'] ); ?></strong></td>
											<td><strong><?php echo esc_html( $h['total'] ); ?></strong></td>
											<td><?php echo esc_html( $h['last_7_days'] . ' / ' . $h['last_30_days'] ); ?></td>
											<td><strong><?php echo esc_html( $h['delivery_rate'] . '%' ); ?></strong></td>
											<td><span class="lv-pill <?php echo 'healthy' === $h['state'] ? 'is-ok' : ( 'critical' === $h['state'] ? 'is-fail' : 'is-warn' ); ?>"><?php echo esc_html( ucfirst( $h['state'] ) ); ?></span></td>
											<td style="text-align:right"><a href="<?php echo esc_url( add_query_arg( array( 'page' => 'lvcf7-leads', 'form_id' => $h['form_id'] ), admin_url( 'admin.php' ) ) ); ?>" class="lv-text-link">View →</a></td>
										</tr>
									<?php endforeach; ?>
								<?php endif; ?>
							</tbody>
						</table>
						</div>
					</div>

					<div class="lv-card">
						<div class="lv-card-head"><div><h3>Import Past Inquiries</h3><p>Moving from another plugin? Bring old submissions in safely — duplicates are skipped.</p></div></div>
						<div class="lv-import-grid">
							<div class="lv-import-box">
								<strong>Flamingo</strong>
								<p><?php echo esc_html( $sources['flamingo'] ? $sources['flamingo'] . ' messages ready to import.' : 'No Flamingo messages found on this site.' ); ?></p>
								<form method="post"><?php wp_nonce_field( 'lvcf7_import_source' ); ?><input type="hidden" name="lvcf7_action" value="import_source" /><input type="hidden" name="source" value="flamingo" /><button type="submit" class="lv-btn lv-btn-secondary lv-btn-sm" <?php disabled( 0, $sources['flamingo'] ); ?>>Import from Flamingo</button></form>
							</div>
							<div class="lv-import-box">
								<strong>CFDB7</strong>
								<p><?php echo esc_html( $sources['cfdb7'] ? $sources['cfdb7'] . ' submissions ready to import.' : 'No CFDB7 submissions found on this site.' ); ?></p>
								<form method="post"><?php wp_nonce_field( 'lvcf7_import_source' ); ?><input type="hidden" name="lvcf7_action" value="import_source" /><input type="hidden" name="source" value="cfdb7" /><button type="submit" class="lv-btn lv-btn-secondary lv-btn-sm" <?php disabled( 0, $sources['cfdb7'] ); ?>>Import from CFDB7</button></form>
							</div>
						</div>
					</div>
				</div>

				<div class="lv-card">
					<div class="lv-card-head">
						<div><h3>Protection Checklist</h3><p>Everything working quietly behind the scenes for you.</p></div>
						<span class="lv-pill <?php echo $passed === $total_chk ? 'is-ok' : 'is-warn'; ?>"><?php echo $passed === $total_chk ? 'All good' : 'Needs attention'; ?></span>
					</div>
					<ul class="lv-checklist">
						<?php foreach ( $checks as $c ) : ?>
							<li class="<?php echo $c['ok'] ? 'is-ok' : 'is-bad'; ?>">
								<span class="lv-check-dot"><?php echo $c['ok'] ? '✓' : '!'; ?></span>
								<div>
									<strong><?php echo esc_html( $c['label'] ); ?></strong>
									<small><?php echo esc_html( $plain_desc[ $c['label'] ] ?? $c['detail'] ); ?></small>
								</div>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Full Lead Record Inspector.
	 */
	private static function render_lead_detail( $lead_id ) {
		$lead = LVCF7_DB::get_lead( $lead_id );
		if ( ! $lead ) {
			echo '<div class="wrap"><div class="notice notice-error"><p>Inquiry not found.</p></div></div>';
			return;
		}
		if ( 0 === $lead['is_read'] ) {
			LVCF7_DB::update_lead( $lead_id, array( 'is_read' => 1 ) );
		}
		$stats   = LVCF7_DB::get_stats();
		$logs    = LVCF7_DB::get_mail_logs( $lead_id );
		$name    = $lead['contact_name'] ?: $lead['contact_email'] ?: 'Inquiry #' . $lead['id'];
		$del_url = wp_nonce_url( add_query_arg( array( 'page' => 'lvcf7-leads', 'lvcf7_delete' => $lead['id'] ), admin_url( 'admin.php' ) ), 'lvcf7_delete_lead_' . $lead['id'] );
		$res_url = wp_nonce_url( add_query_arg( array( 'page' => 'lvcf7-quarantine', 'lvcf7_restore' => $lead['id'] ), admin_url( 'admin.php' ) ), 'lvcf7_restore_lead_' . $lead['id'] );
		?>
		<div class="wrap lv-wrap">
			<?php self::render_shell_header( $lead['is_quarantined'] ? 'lvcf7-quarantine' : 'lvcf7-leads', $stats ); ?>
			<div class="lv-detail-bar">
				<div>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . ( $lead['is_quarantined'] ? 'lvcf7-quarantine' : 'lvcf7-leads' ) ) ); ?>" class="lv-text-link">&larr; Back to list</a>
					<div class="lv-detail-title">
						<div class="lv-avatar" style="background:<?php echo esc_attr( self::avatar_color( $lead['contact_email'] ?: $lead['reference_id'] ) ); ?>"><?php echo esc_html( self::initials( $name ) ); ?></div>
						<div><h2><?php echo esc_html( $name ); ?> <?php echo wp_kses_post( self::score_pill( $lead['lead_score'] ) ); ?></h2><p><?php echo esc_html( $lead['reference_id'] . ' · ' . $lead['form_title'] . ' · ' . self::human_time( $lead['created_at'] ) ); ?></p></div>
					</div>
				</div>
				<div class="lv-header-actions">
					<?php if ( $lead['contact_email'] ) : ?><a href="mailto:<?php echo esc_attr( $lead['contact_email'] ); ?>?subject=<?php echo esc_attr( rawurlencode( 'Re: ' . ( $lead['contact_subject'] ?: 'Your inquiry' ) ) ); ?>" class="lv-btn lv-btn-primary"><span class="dashicons dashicons-email"></span> Reply</a><?php endif; ?>
					<?php if ( $lead['is_quarantined'] ) : ?><a href="<?php echo esc_url( $res_url ); ?>" class="lv-btn lv-btn-secondary">Restore to Inbox</a><?php endif; ?>
					<a href="<?php echo esc_url( $del_url ); ?>" class="lv-btn lv-btn-danger lvcf7-confirm-delete">Delete</a>
				</div>
			</div>

			<div class="lv-split">
				<div>
					<div class="lv-card">
						<h3>Inquiry Details</h3>
						<table class="lv-kv-table"><tbody>
							<?php foreach ( $lead['fields'] as $k => $v ) : ?>
								<?php if ( '' === $v || array() === $v ) { continue; } ?>
								<tr><th><?php echo esc_html( ucwords( str_replace( array( '-', '_' ), ' ', (string) $k ) ) ); ?></th><td><?php echo nl2br( esc_html( is_array( $v ) ? implode( ', ', $v ) : (string) $v ) ); ?></td></tr>
							<?php endforeach; ?>
						</tbody></table>
					</div>
					<?php if ( ! empty( $lead['files'] ) ) : ?>
						<div class="lv-card"><h3>Protected Attachments</h3><div class="lv-files">
							<?php foreach ( $lead['files'] as $f ) : ?><div class="lv-file-row"><span class="dashicons dashicons-paperclip"></span><strong><?php echo esc_html( $f['orig_name'] ); ?></strong><span class="lv-muted"><?php echo esc_html( size_format( (int) ( $f['size'] ?? 0 ) ) ); ?></span><a href="<?php echo esc_url( LVCF7_Files::get_download_url( $lead['id'], $f['stored_name'] ) ); ?>" class="lv-btn lv-btn-secondary lv-btn-sm">Download</a></div><?php endforeach; ?>
						</div></div>
					<?php endif; ?>
					<?php if ( ! empty( $lead['consent_receipt'] ) ) : ?>
						<div class="lv-card lv-consent-card"><h3>Consent Proof (Privacy Record)</h3>
							<?php foreach ( $lead['consent_receipt'] as $rc ) : ?><div class="lv-consent-item"><span class="lv-pill <?php echo ! empty( $rc['accepted'] ) ? 'is-ok' : 'is-fail'; ?>"><?php echo ! empty( $rc['accepted'] ) ? 'Agreed' : 'Not agreed'; ?></span><div><strong><?php echo esc_html( $rc['statement'] ); ?></strong><small><?php echo esc_html( $rc['recorded_at'] ); ?></small></div></div><?php endforeach; ?>
						</div>
					<?php endif; ?>
					<div class="lv-card"><h3>Email &amp; Reply Timeline</h3>
						<?php if ( empty( $logs ) ) : ?><p class="lv-muted">No emails recorded yet.</p><?php else : ?>
							<?php foreach ( $logs as $log ) : ?><div class="lv-log"><div class="lv-log-top"><span class="lv-pill <?php echo 'sent' === $log['status'] ? 'is-ok' : ( 'failed' === $log['status'] ? 'is-fail' : 'is-warn' ); ?>"><?php echo esc_html( ucfirst( $log['status'] ) ); ?></span><strong><?php echo esc_html( ucwords( str_replace( '_', ' ', $log['attempt_type'] ) ) ); ?></strong><span class="lv-muted">to <?php echo esc_html( $log['recipient'] ); ?> · <?php echo esc_html( self::human_time( $log['created_at'] ) ); ?></span></div><?php if ( ! empty( $log['error_message'] ) ) : ?><p class="lv-log-err"><?php echo esc_html( $log['error_message'] ); ?></p><?php endif; ?><details><summary>View email copy</summary><pre class="lv-pre"><?php echo esc_html( $log['body'] ); ?></pre></details></div><?php endforeach; ?>
						<?php endif; ?>
					</div>
				</div>
				<div>
					<div class="lv-card"><h3>Follow-Up Reminder &amp; Notes</h3>
						<form method="post">
							<?php wp_nonce_field( 'lvcf7_update_lead_' . $lead['id'] ); ?>
							<input type="hidden" name="lvcf7_action" value="update_lead" />
							<input type="hidden" name="lead_id" value="<?php echo esc_attr( $lead['id'] ); ?>" />
							<label><strong>Status</strong></label>
							<select name="lead_status" class="lv-input" style="margin:6px 0 10px"><?php foreach ( LVCF7_DB::STATUSES as $k => $label ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $lead['status'], $k ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
							<label><strong>Follow-Up Date</strong></label>
							<input type="date" name="follow_up_date" value="<?php echo esc_attr( $lead['follow_up_at'] ? substr( $lead['follow_up_at'], 0, 10 ) : '' ); ?>" class="lv-input" style="margin:6px 0 10px" />
							<label><strong>Private Note</strong></label>
							<textarea name="lead_notes" rows="4" class="lv-input" style="margin:6px 0 10px"><?php echo esc_textarea( $lead['notes'] ); ?></textarea>
							<button type="submit" class="lv-btn lv-btn-primary lv-btn-full">Save Follow-Up</button>
						</form>
					</div>
					<div class="lv-card"><h3>Resend or Backup Alert</h3>
						<form method="post" style="margin-bottom:8px"><?php wp_nonce_field( 'lvcf7_resend_mail_' . $lead['id'] ); ?><input type="hidden" name="lvcf7_action" value="resend_mail" /><input type="hidden" name="lead_id" value="<?php echo esc_attr( $lead['id'] ); ?>" /><input type="email" name="resend_recipient" class="lv-input" style="margin-bottom:8px" placeholder="Send to email (optional)" /><button type="submit" class="lv-btn lv-btn-secondary lv-btn-full">Resend Email</button></form>
						<form method="post"><?php wp_nonce_field( 'lvcf7_replay_webhook_' . $lead['id'] ); ?><input type="hidden" name="lvcf7_action" value="replay_webhook" /><input type="hidden" name="lead_id" value="<?php echo esc_attr( $lead['id'] ); ?>" /><button type="submit" class="lv-btn lv-btn-secondary lv-btn-full">Send Backup Alert</button></form>
					</div>
					<div class="lv-card"><h3>Tags &amp; Score</h3>
						<div class="lv-gauge"><div class="lv-gauge-fill" style="width:<?php echo esc_attr( $lead['lead_score'] ); ?>%"></div></div>
						<p class="lv-muted" style="margin:6px 0 10px"><strong><?php echo esc_html( $lead['lead_score'] ); ?>/100</strong> quality rating.</p>
						<div class="lv-tag-list"><?php foreach ( $lead['tags_array'] as $tg ) : ?><span class="lv-tag"><?php echo esc_html( $tg ); ?></span><?php endforeach; ?></div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Settings Page.
	 */
	public static function render_settings_page() {
		$opts  = lvcf7_get_options();
		$stats = LVCF7_DB::get_stats();
		?>
		<div class="wrap lv-wrap">
			<?php self::render_shell_header( 'lvcf7-settings', $stats ); ?>
			<?php if ( ! empty( $_GET['settings-updated'] ) ) : ?>
				<div class="lv-banner is-success"><?php esc_html_e( 'Settings saved successfully.', 'leadvault-for-contact-form-7' ); ?></div>
			<?php endif; ?>

			<form method="post" action="options.php" class="lv-settings-wrap">
				<?php settings_fields( 'lvcf7_settings_group' ); ?>

				<div class="lv-settings-grid">
					<div class="lv-card lv-set-card">
						<div class="lv-set-head">
							<span class="lv-set-icon"><span class="dashicons dashicons-email-alt"></span></span>
							<div>
								<h3>Email Safety &amp; Auto-Retry</h3>
								<p class="lv-card-desc">Protect every inquiry when your website’s email server goes down or hiccups.</p>
							</div>
						</div>
						<div class="lv-toggle-list">
							<label class="lv-switch-row">
								<input type="checkbox" name="lvcf7_settings[enable_auto_retry]" value="1" <?php checked( $opts['enable_auto_retry'], 1 ); ?> />
								<span class="lv-switch" aria-hidden="true"></span>
								<span class="lv-switch-copy"><strong>Retry failed emails automatically</strong><small>Re-tries sending after 5 minutes, 30 minutes, and 2 hours.</small></span>
							</label>
							<label class="lv-switch-row">
								<input type="checkbox" name="lvcf7_settings[enable_admin_alert]" value="1" <?php checked( $opts['enable_admin_alert'], 1 ); ?> />
								<span class="lv-switch" aria-hidden="true"></span>
								<span class="lv-switch-copy"><strong>Show a dashboard reminder if emails fail</strong><small>Displays a gentle alert bar until failed inquiries are handled.</small></span>
							</label>
						</div>
						<div class="lv-set-foot">
							<span class="lv-pill <?php echo $stats['failed_mails'] > 0 ? 'is-fail' : 'is-ok'; ?>"><?php echo esc_html( $stats['failed_mails'] > 0 ? $stats['failed_mails'] . ' failed email(s) waiting' : '0 failed emails right now' ); ?></span>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=lvcf7-failed-mails' ) ); ?>" class="lv-text-link">View Rescued Emails →</a>
						</div>
					</div>

					<div class="lv-card lv-set-card">
						<div class="lv-set-head">
							<span class="lv-set-icon is-amber"><span class="dashicons dashicons-shield"></span></span>
							<div>
								<h3>Spam Safety Net</h3>
								<p class="lv-card-desc">Keep blocked inquiries safe for review instead of deleting them immediately.</p>
							</div>
						</div>
						<div class="lv-toggle-list">
							<label class="lv-switch-row">
								<input type="checkbox" name="lvcf7_settings[enable_quarantine]" value="1" <?php checked( $opts['enable_quarantine'], 1 ); ?> />
								<span class="lv-switch" aria-hidden="true"></span>
								<span class="lv-switch-copy"><strong>Save spam-flagged messages for review</strong><small>Lets you restore real customers wrongly caught by spam filters.</small></span>
							</label>
						</div>
						<div class="lv-field">
							<label for="lv-q-ret-days">Auto-delete quarantined spam after (days)</label>
							<input type="number" id="lv-q-ret-days" name="lvcf7_settings[quarantine_retention_days]" value="<?php echo esc_attr( $opts['quarantine_retention_days'] ?? 30 ); ?>" min="0" max="3650" class="lv-input" />
							<small class="lv-muted">Defaults to 30 days so blocked spam doesn’t pile up. Use 0 to keep forever.</small>
						</div>
						<div class="lv-set-note">
							<strong>Why this matters:</strong> Strict anti-spam rules occasionally block genuine clients. Keeping them here guarantees zero lost business.
						</div>
						<div class="lv-set-foot">
							<span class="lv-pill is-warn"><?php echo esc_html( $stats['quarantined'] . ' blocked item(s) saved' ); ?></span>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=lvcf7-quarantine' ) ); ?>" class="lv-text-link">Open Safety Net →</a>
						</div>
					</div>

					<div class="lv-card lv-set-card">
						<div class="lv-set-head">
							<span class="lv-set-icon is-blue"><span class="dashicons dashicons-bell"></span></span>
							<div>
								<h3>Backup Alerts (Slack, Discord, or Zapier)</h3>
								<p class="lv-card-desc">Get an instant chat ping if an email fails — or on every new inquiry.</p>
							</div>
						</div>
						<div class="lv-field-grid">
							<div class="lv-field">
								<label for="lv-wh-url">Webhook URL</label>
								<input type="url" id="lv-wh-url" name="lvcf7_settings[webhook_url]" value="<?php echo esc_attr( $opts['webhook_url'] ); ?>" class="lv-input" placeholder="https://hooks.slack.com/services/..." />
							</div>
							<div class="lv-row-2">
								<div class="lv-field">
									<label for="lv-wh-fmt">Format</label>
									<select id="lv-wh-fmt" name="lvcf7_settings[webhook_format]" class="lv-input">
										<option value="slack" <?php selected( $opts['webhook_format'], 'slack' ); ?>>Slack</option>
										<option value="discord" <?php selected( $opts['webhook_format'], 'discord' ); ?>>Discord</option>
										<option value="json" <?php selected( $opts['webhook_format'], 'json' ); ?>>Zapier / JSON</option>
									</select>
								</div>
								<div class="lv-field">
									<label for="lv-wh-trg">When to alert</label>
									<select id="lv-wh-trg" name="lvcf7_settings[webhook_trigger]" class="lv-input">
										<option value="on_mail_fail" <?php selected( $opts['webhook_trigger'], 'on_mail_fail' ); ?>>Only when email fails</option>
										<option value="always" <?php selected( $opts['webhook_trigger'], 'always' ); ?>>Every new inquiry</option>
										<option value="disabled" <?php selected( $opts['webhook_trigger'], 'disabled' ); ?>>Off</option>
									</select>
								</div>
							</div>
							<div class="lv-test-row">
								<button type="button" class="lv-btn lv-btn-secondary lv-btn-sm lv-test-webhook">Send Test Alert</button>
								<span class="lv-muted">Sends a quick test ping to the URL above.</span>
							</div>
						</div>
					</div>

					<div class="lv-card lv-set-card">
						<div class="lv-set-head">
							<span class="lv-set-icon is-dark"><span class="dashicons dashicons-lock"></span></span>
							<div>
								<h3>Privacy &amp; Data Retention</h3>
								<p class="lv-card-desc">Choose what LeadVault stores and how long to keep old inquiries.</p>
							</div>
						</div>
						<div class="lv-row-2" style="margin-bottom:10px">
							<div class="lv-field">
								<label for="lv-ret-days">Auto-delete after (days)</label>
								<input type="number" id="lv-ret-days" name="lvcf7_settings[retention_days]" value="<?php echo esc_attr( $opts['retention_days'] ); ?>" min="0" max="3650" class="lv-input" />
								<small class="lv-muted">Use 0 to keep inquiries forever.</small>
							</div>
							<div class="lv-field">
								<label for="lv-ref-pfx">Ticket ID prefix</label>
								<input type="text" id="lv-ref-pfx" name="lvcf7_settings[reference_prefix]" value="<?php echo esc_attr( $opts['reference_prefix'] ); ?>" maxlength="8" class="lv-input" />
								<small class="lv-muted">Example: LV-2026-0001</small>
							</div>
						</div>
						<div class="lv-toggle-list">
							<label class="lv-switch-row">
								<input type="checkbox" name="lvcf7_settings[store_ip]" value="1" <?php checked( $opts['store_ip'], 1 ); ?> />
								<span class="lv-switch" aria-hidden="true"></span>
								<span class="lv-switch-copy"><strong>Save sender IP address</strong></span>
							</label>
							<label class="lv-switch-row">
								<input type="checkbox" name="lvcf7_settings[store_user_agent]" value="1" <?php checked( $opts['store_user_agent'], 1 ); ?> />
								<span class="lv-switch" aria-hidden="true"></span>
								<span class="lv-switch-copy"><strong>Save sender browser info</strong></span>
							</label>
							<label class="lv-switch-row is-danger">
								<input type="checkbox" name="lvcf7_settings[delete_on_uninstall]" value="1" <?php checked( $opts['delete_on_uninstall'], 1 ); ?> />
								<span class="lv-switch" aria-hidden="true"></span>
								<span class="lv-switch-copy"><strong>Erase all saved leads if I uninstall</strong></span>
							</label>
						</div>
					</div>

					<div class="lv-card lv-set-span">
						<details>
							<summary class="lv-details-title">
								<span class="lv-set-icon is-teal-sm"><span class="dashicons dashicons-admin-tools"></span></span>
								<strong>Advanced: AI Assistant &amp; Developer Settings</strong>
								<span class="lv-muted">Optional MCP tools &amp; webhook signing secret</span>
							</summary>
							<div class="lv-adv-grid">
								<div>
									<label class="lv-switch-row">
										<input type="checkbox" name="lvcf7_settings[enable_mcp_abilities]" value="1" <?php checked( $opts['enable_mcp_abilities'], 1 ); ?> />
										<span class="lv-switch" aria-hidden="true"></span>
										<span class="lv-switch-copy"><strong>Allow AI agents (MCP / WordPress Abilities API)</strong><small>Exposes 10 safe admin-only tools under <code>leadvault/*</code>.</small></span>
									</label>
								</div>
								<div class="lv-field">
									<label for="lv-wh-sec">Optional webhook signing secret</label>
									<input type="text" id="lv-wh-sec" name="lvcf7_settings[webhook_secret]" value="<?php echo esc_attr( $opts['webhook_secret'] ); ?>" class="lv-input" placeholder="Used to verify X-LeadVault-Signature header" />
								</div>
							</div>
						</details>
					</div>
				</div>

				<div class="lv-save-bar">
					<span class="lv-save-hint"><?php esc_html_e( 'Changes apply immediately after saving.', 'leadvault-for-contact-form-7' ); ?></span>
					<button type="submit" class="lv-btn lv-btn-primary">Save Settings</button>
				</div>
			</form>
		</div>
		<?php
	}
}
