<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LVCF7_Capture {

	private static $current_lead_id = 0;
	private static $current_mail_components = array();
	private static $last_mail_error = '';

	public static function init() {
		add_action( 'wpcf7_before_send_mail', array( __CLASS__, 'capture_before_mail' ), 5, 3 );
		add_filter( 'wpcf7_mail_components', array( __CLASS__, 'capture_mail_components' ), 10, 3 );
		add_action( 'wp_mail_failed', array( __CLASS__, 'on_wp_mail_failed' ), 10, 1 );
		add_action( 'wpcf7_mail_sent', array( __CLASS__, 'on_mail_sent' ), 10, 1 );
		add_action( 'wpcf7_mail_failed', array( __CLASS__, 'on_mail_failed' ), 10, 1 );
		add_action( 'wpcf7_submit', array( __CLASS__, 'on_submit_finished' ), 10, 2 );
		add_filter( 'wpcf7_spam', array( __CLASS__, 'capture_quarantined_spam' ), 999, 2 );
	}

	/**
	 * Clean posted submission array & detect core contact fields.
	 *
	 * @param array $posted Raw CF7 posted data.
	 * @return array{clean: array, name: string, email: string, subject: string}
	 */
	private static function extract_submission_fields( array $posted ) {
		$clean = array();
		foreach ( $posted as $key => $val ) {
			$k = (string) $key;
			if ( 0 === strpos( $k, '_' ) || 'mcp_website_hp' === $k || 'mcp_math_sig' === $k || 'mcp_form_ts' === $k ) {
				continue;
			}
			$clean[ $k ] = is_array( $val ) ? array_values( array_map( 'strval', $val ) ) : (string) $val;
		}

		$name    = self::detect_field( $clean, array( 'your-name', 'full-name', 'name', 'first-name', 'fname', 'contact-name' ) );
		$email   = self::detect_field( $clean, array( 'your-email', 'email', 'work-email', 'user-email', 'contact-email' ) );
		$subject = self::detect_field( $clean, array( 'your-subject', 'subject', 'service-interest', 'topic', 'inquiry-type' ) );

		if ( '' === $email ) {
			foreach ( $clean as $val ) {
				if ( is_string( $val ) && is_email( trim( $val ) ) ) {
					$email = trim( $val );
					break;
				}
			}
		}

		return array(
			'clean'   => $clean,
			'name'    => $name,
			'email'   => $email,
			'subject' => $subject,
		);
	}

	/**
	 * Capture every valid submission BEFORE email delivery (never lose a lead).
	 * Computes lead score, auto-tags, duplicate check, and GDPR consent receipt.
	 */
	public static function capture_before_mail( $contact_form, &$abort, $submission ) {
		if ( ! $submission || ! $contact_form ) {
			return;
		}

		self::$current_lead_id         = 0;
		self::$current_mail_components = array();
		self::$last_mail_error         = '';

		$opts      = lvcf7_get_options();
		$posted    = (array) $submission->get_posted_data();
		$extracted = self::extract_submission_fields( $posted );
		$files     = LVCF7_Files::persist_cf7_uploads( (array) $submission->uploaded_files() );

		$ip = ! empty( $opts['store_ip'] ) && isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';
		$ua = ! empty( $opts['store_user_agent'] ) && isset( $_SERVER['HTTP_USER_AGENT'] )
			? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 )
			: '';

		$page_url = (string) $submission->get_meta( 'url' );
		if ( '' === $page_url && isset( $_SERVER['HTTP_REFERER'] ) ) {
			$page_url = esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) );
		}

		$intel   = LVCF7_Intelligence::analyze( $extracted['clean'], $extracted['email'], $files, (int) $contact_form->id(), false );
		$consent = LVCF7_Intelligence::build_consent_receipt( $contact_form, $posted, $page_url, $ip );

		$lead_id = LVCF7_DB::insert_lead( array(
			'form_id'         => (int) $contact_form->id(),
			'form_title'      => (string) $contact_form->title(),
			'status'          => 'new',
			'mail_status'     => 'pending',
			'contact_name'    => $extracted['name'],
			'contact_email'   => $extracted['email'],
			'contact_subject' => $extracted['subject'],
			'fields'          => $extracted['clean'],
			'files'           => $files,
			'consent_receipt' => $consent,
			'lead_score'      => $intel['score'],
			'tags'            => implode( ', ', $intel['tags'] ),
			'page_url'        => $page_url,
			'ip_address'      => $ip,
			'user_agent'      => $ua,
		) );

		if ( $lead_id ) {
			self::$current_lead_id = $lead_id;
			$mail_prop = $contact_form->prop( 'mail' );
			if ( is_array( $mail_prop ) ) {
				$hdrs = isset( $mail_prop['additional_headers'] ) ? (string) $mail_prop['additional_headers'] : '';
				if ( ! empty( $mail_prop['use_html'] ) && false === stripos( $hdrs, 'content-type:' ) ) {
					$hdrs = trim( $hdrs . "\nContent-Type: text/html; charset=UTF-8" );
				}
				self::$current_mail_components = array(
					'recipient'          => isset( $mail_prop['recipient'] ) ? (string) $mail_prop['recipient'] : get_option( 'admin_email' ),
					'subject'            => isset( $mail_prop['subject'] ) ? (string) $mail_prop['subject'] : $contact_form->title(),
					'body'               => isset( $mail_prop['body'] ) ? (string) $mail_prop['body'] : '',
					'additional_headers' => $hdrs,
				);
			}
		}
	}

	/**
	 * Soft-quarantine spam-flagged submissions instead of silently discarding potential false positives.
	 *
	 * @param bool             $spam       Spam flag.
	 * @param WPCF7_Submission $submission Submission instance.
	 * @return bool
	 */
	public static function capture_quarantined_spam( $spam, $submission ) {
		if ( ! $spam || ! $submission ) {
			return $spam;
		}
		$opts = lvcf7_get_options();
		if ( empty( $opts['enable_quarantine'] ) ) {
			return $spam;
		}

		$contact_form = method_exists( $submission, 'get_contact_form' ) ? $submission->get_contact_form() : null;
		if ( ! $contact_form ) {
			return $spam;
		}

		$posted    = (array) $submission->get_posted_data();
		$extracted = self::extract_submission_fields( $posted );
		$spam_log  = method_exists( $submission, 'get_spam_log' ) ? (array) $submission->get_spam_log() : array();
		$reason    = 'Flagged by spam filter';
		if ( ! empty( $spam_log[0]['reason'] ) ) {
			$reason = (string) $spam_log[0]['reason'];
		}

		$ip = ! empty( $opts['store_ip'] ) && isset( $_SERVER['REMOTE_ADDR'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
			: '';
		$intel = LVCF7_Intelligence::analyze( $extracted['clean'], $extracted['email'], array(), (int) $contact_form->id(), true );

		LVCF7_DB::insert_lead( array(
			'form_id'           => (int) $contact_form->id(),
			'form_title'        => (string) $contact_form->title(),
			'status'            => 'archived',
			'mail_status'       => 'skipped',
			'contact_name'      => $extracted['name'],
			'contact_email'     => $extracted['email'],
			'contact_subject'   => $extracted['subject'],
			'fields'            => $extracted['clean'],
			'lead_score'        => $intel['score'],
			'tags'              => implode( ', ', $intel['tags'] ),
			'is_quarantined'    => 1,
			'quarantine_reason' => $reason,
			'ip_address'        => $ip,
			'is_read'           => 0,
		) );

		return $spam;
	}

	public static function capture_mail_components( $components, $contact_form, $mail ) {
		if ( self::$current_lead_id > 0 && empty( self::$current_mail_components['captured'] ) ) {
			$hdrs     = (string) ( $components['additional_headers'] ?? '' );
			$use_html = is_object( $mail ) && method_exists( $mail, 'get' ) && $mail->get( 'use_html' );
			if ( $use_html && false === stripos( $hdrs, 'content-type:' ) ) {
				$hdrs = trim( $hdrs . "\nContent-Type: text/html; charset=UTF-8" );
			}
			self::$current_mail_components = array(
				'recipient'          => (string) ( $components['recipient'] ?? '' ),
				'subject'            => (string) ( $components['subject'] ?? '' ),
				'body'               => (string) ( $components['body'] ?? '' ),
				'additional_headers' => $hdrs,
				'captured'           => true,
			);
		}
		return $components;
	}

	public static function on_wp_mail_failed( $wp_error ) {
		if ( $wp_error instanceof WP_Error ) {
			self::$last_mail_error = $wp_error->get_error_message();
		}
	}

	public static function on_mail_sent( $contact_form ) {
		if ( ! self::$current_lead_id ) {
			return;
		}
		LVCF7_DB::update_lead( self::$current_lead_id, array(
			'mail_status'   => 'sent',
			'mail_error'    => '',
			'next_retry_at' => null,
		) );
		LVCF7_DB::insert_mail_log( array(
			'lead_id'      => self::$current_lead_id,
			'attempt_type' => 'initial',
			'recipient'    => self::$current_mail_components['recipient'] ?? get_option( 'admin_email' ),
			'subject'      => self::$current_mail_components['subject'] ?? $contact_form->title(),
			'headers'      => self::$current_mail_components['additional_headers'] ?? '',
			'body'         => self::$current_mail_components['body'] ?? '',
			'status'       => 'sent',
		) );

		$opts = lvcf7_get_options();
		if ( 'always' === ( $opts['webhook_trigger'] ?? '' ) ) {
			LVCF7_Automation::dispatch_webhook( self::$current_lead_id, 'lead.captured' );
		}
	}

	public static function on_mail_failed( $contact_form ) {
		if ( ! self::$current_lead_id ) {
			return;
		}
		$err = '' !== self::$last_mail_error
			? self::$last_mail_error
			: __( 'wp_mail() returned false. Auto-retry has been scheduled.', 'leadvault-for-contact-form-7' );

		$next_retry = LVCF7_Automation::compute_next_retry( 0 );

		LVCF7_DB::update_lead( self::$current_lead_id, array(
			'mail_status'   => 'failed',
			'mail_error'    => $err,
			'next_retry_at' => $next_retry,
		) );
		LVCF7_DB::insert_mail_log( array(
			'lead_id'       => self::$current_lead_id,
			'attempt_type'  => 'initial',
			'recipient'     => self::$current_mail_components['recipient'] ?? get_option( 'admin_email' ),
			'subject'       => self::$current_mail_components['subject'] ?? $contact_form->title(),
			'headers'       => self::$current_mail_components['additional_headers'] ?? '',
			'body'          => self::$current_mail_components['body'] ?? '',
			'status'        => 'failed',
			'error_message' => $err,
		) );

		$opts = lvcf7_get_options();
		if ( in_array( $opts['webhook_trigger'] ?? '', array( 'on_mail_fail', 'always' ), true ) ) {
			LVCF7_Automation::dispatch_webhook( self::$current_lead_id, 'mail.failed' );
		}
	}

	public static function on_submit_finished( $contact_form, $result ) {
		if ( ! self::$current_lead_id ) {
			return;
		}
		$lead = LVCF7_DB::get_lead( self::$current_lead_id );
		if ( $lead && 'pending' === $lead['mail_status'] && isset( $result['status'] ) && 'mail_sent' === $result['status'] ) {
			LVCF7_DB::update_lead( self::$current_lead_id, array(
				'mail_status' => 'skipped',
				'mail_error'  => __( 'Mail sending was skipped by site configuration.', 'leadvault-for-contact-form-7' ),
			) );
			LVCF7_DB::insert_mail_log( array(
				'lead_id'       => self::$current_lead_id,
				'attempt_type'  => 'initial',
				'recipient'     => self::$current_mail_components['recipient'] ?? get_option( 'admin_email' ),
				'subject'       => self::$current_mail_components['subject'] ?? $contact_form->title(),
				'headers'       => self::$current_mail_components['additional_headers'] ?? '',
				'body'          => self::format_fields_plaintext( $lead ),
				'status'        => 'skipped',
				'error_message' => 'Mail skipped by filter (lead safely saved).',
			) );

			$opts = lvcf7_get_options();
			if ( 'always' === ( $opts['webhook_trigger'] ?? '' ) ) {
				LVCF7_Automation::dispatch_webhook( self::$current_lead_id, 'lead.captured' );
			}
		}
		self::$current_lead_id = 0;
	}

	public static function resend_lead_email( $lead_id, $recipient = '', $attempt_type = 'resend' ) {
		$lead = LVCF7_DB::get_lead( $lead_id );
		if ( ! $lead ) {
			return array(
				'success'   => false,
				'status'    => 'failed',
				'error'     => __( 'Lead not found.', 'leadvault-for-contact-form-7' ),
				'recipient' => '',
			);
		}

		$logs       = LVCF7_DB::get_mail_logs( $lead_id );
		$latest_log = ! empty( $logs ) ? $logs[0] : array();

		$list = lvcf7_parse_emails( '' !== $recipient ? $recipient : ( $latest_log['recipient'] ?? '' ) );
		if ( ! $list ) {
			$list = array( get_option( 'admin_email' ) );
		}
		$to = implode( ', ', $list );

		$subject = ! empty( $latest_log['subject'] )
			? (string) $latest_log['subject']
			: sprintf( '[%s] %s', $lead['reference_id'], $lead['form_title'] ?: 'Lead Submission' );

		$body         = ! empty( $latest_log['body'] ) ? (string) $latest_log['body'] : self::format_fields_plaintext( $lead );
		$headers      = array();
		$has_reply_to = false;

		if ( ! empty( $latest_log['headers'] ) ) {
			$allowed_headers = array( 'content-type', 'cc', 'bcc', 'reply-to', 'from', 'mime-version' );
			$raw_lines       = preg_split( '/\r\n|\r|\n/', (string) $latest_log['headers'] );
			foreach ( (array) $raw_lines as $line ) {
				$line = trim( (string) $line );
				if ( '' === $line || false === strpos( $line, ':' ) ) {
					continue;
				}
				list( $h_name, $h_val ) = explode( ':', $line, 2 );
				$h_key = strtolower( trim( $h_name ) );
				$h_val = trim( str_replace( array( "\r", "\n" ), '', $h_val ) );
				if ( '' === $h_val || ! in_array( $h_key, $allowed_headers, true ) ) {
					continue;
				}
				if ( in_array( $h_key, array( 'cc', 'bcc', 'reply-to' ), true ) ) {
					$parsed_hdr = lvcf7_parse_emails( $h_val );
					if ( empty( $parsed_hdr ) ) {
						continue;
					}
					$h_val = implode( ', ', $parsed_hdr );
				}
				if ( 'reply-to' === $h_key ) {
					$has_reply_to = true;
				}
				$headers[] = trim( $h_name ) . ': ' . $h_val;
			}
		}

		if ( ! $has_reply_to && ! empty( $lead['contact_email'] ) && is_email( $lead['contact_email'] ) ) {
			$headers[] = 'Reply-To: ' . $lead['contact_email'];
		}

		$attachments = array();
		foreach ( $lead['files'] as $f ) {
			if ( ! empty( $f['stored_name'] ) ) {
				$path = trailingslashit( LVCF7_Files::get_dir() ) . wp_basename( (string) $f['stored_name'] );
				if ( is_file( $path ) ) {
					$attachments[] = $path;
				}
			}
		}

		$captured_error = '';
		$error_listener = static function ( $wp_error ) use ( &$captured_error ) {
			if ( $wp_error instanceof WP_Error ) {
				$captured_error = $wp_error->get_error_message();
			}
		};
		add_action( 'wp_mail_failed', $error_listener );
		$sent = wp_mail( $to, $subject, $body, $headers, $attachments );
		remove_action( 'wp_mail_failed', $error_listener );

		$status = $sent ? 'sent' : 'failed';
		$err    = $sent ? '' : ( '' !== $captured_error ? $captured_error : __( 'wp_mail() returned false.', 'leadvault-for-contact-form-7' ) );

		LVCF7_DB::update_lead( $lead_id, array(
			'mail_status'   => $status,
			'mail_error'    => $err,
			'next_retry_at' => $sent ? null : LVCF7_Automation::compute_next_retry( (int) $lead['retry_count'] ),
		) );
		LVCF7_DB::insert_mail_log( array(
			'lead_id'       => $lead_id,
			'attempt_type'  => $attempt_type,
			'recipient'     => $to,
			'subject'       => $subject,
			'headers'       => implode( "\n", $headers ),
			'body'          => $body,
			'status'        => $status,
			'error_message' => $err,
		) );

		return array(
			'success'   => (bool) $sent,
			'status'    => $status,
			'error'     => $err,
			'recipient' => $to,
		);
	}

	public static function format_fields_plaintext( array $lead ) {
		$lines   = array();
		$lines[] = 'Reference: ' . ( $lead['reference_id'] ?? '' );
		$lines[] = 'Form: ' . ( $lead['form_title'] ?? '' );
		$lines[] = 'Lead Score: ' . ( $lead['lead_score'] ?? 50 ) . '/100';
		$lines[] = 'Submitted: ' . ( $lead['created_at'] ?? '' );
		$lines[] = str_repeat( '-', 40 );
		foreach ( $lead['fields'] ?? array() as $key => $val ) {
			if ( '' === $val || array() === $val ) {
				continue;
			}
			$label   = ucwords( str_replace( array( '-', '_' ), ' ', (string) $key ) );
			$value   = is_array( $val ) ? implode( ', ', $val ) : (string) $val;
			$lines[] = "{$label}: {$value}";
		}
		return implode( "\n", $lines );
	}

	private static function detect_field( array $clean, array $candidates ) {
		foreach ( $candidates as $key ) {
			if ( isset( $clean[ $key ] ) ) {
				$v = is_array( $clean[ $key ] ) ? implode( ', ', $clean[ $key ] ) : trim( (string) $clean[ $key ] );
				if ( '' !== $v ) {
					return $v;
				}
			}
		}
		return '';
	}
}
