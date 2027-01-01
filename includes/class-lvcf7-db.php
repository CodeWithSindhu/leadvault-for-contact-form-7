<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LVCF7_DB {

	const STATUSES = array(
		'new'       => 'New',
		'qualified' => 'Qualified',
		'proposal'  => 'Proposal Sent',
		'won'       => 'Won',
		'archived'  => 'Archived',
	);

	const MAIL_STATUSES = array(
		'pending' => 'Pending',
		'sent'    => 'Sent',
		'failed'  => 'Failed',
		'skipped' => 'Skipped',
	);

	public static function leads_table() {
		global $wpdb;
		return $wpdb->prefix . 'lvcf7_leads';
	}

	public static function mail_logs_table() {
		global $wpdb;
		return $wpdb->prefix . 'lvcf7_mail_logs';
	}

	/**
	 * Create or upgrade custom tables via dbDelta().
	 */
	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$leads_table     = self::leads_table();
		$logs_table      = self::mail_logs_table();

		$sql_leads = "CREATE TABLE {$leads_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			reference_id varchar(40) NOT NULL,
			form_id bigint(20) unsigned NOT NULL DEFAULT 0,
			form_title varchar(255) NOT NULL DEFAULT '',
			status varchar(24) NOT NULL DEFAULT 'new',
			mail_status varchar(24) NOT NULL DEFAULT 'pending',
			mail_error text NULL,
			contact_name varchar(191) NOT NULL DEFAULT '',
			contact_email varchar(191) NOT NULL DEFAULT '',
			contact_subject varchar(255) NOT NULL DEFAULT '',
			fields_json longtext NOT NULL,
			files_json longtext NULL,
			consent_receipt longtext NULL,
			notes text NULL,
			lead_score smallint(5) unsigned NOT NULL DEFAULT 50,
			tags varchar(255) NOT NULL DEFAULT '',
			is_quarantined tinyint(1) NOT NULL DEFAULT 0,
			quarantine_reason varchar(255) NOT NULL DEFAULT '',
			retry_count tinyint(3) unsigned NOT NULL DEFAULT 0,
			next_retry_at datetime NULL,
			webhook_status varchar(24) NOT NULL DEFAULT '',
			webhook_error text NULL,
			page_url varchar(500) NOT NULL DEFAULT '',
			ip_address varchar(64) NOT NULL DEFAULT '',
			user_agent varchar(255) NOT NULL DEFAULT '',
			is_read tinyint(1) NOT NULL DEFAULT 0,
			follow_up_at datetime NULL,
			replied_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY reference_id (reference_id),
			KEY form_id (form_id),
			KEY status (status),
			KEY mail_status (mail_status),
			KEY is_quarantined (is_quarantined),
			KEY next_retry_at (next_retry_at),
			KEY follow_up_at (follow_up_at),
			KEY contact_email (contact_email),
			KEY created_at (created_at)
		) {$charset_collate};";

		$sql_logs = "CREATE TABLE {$logs_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			lead_id bigint(20) unsigned NOT NULL,
			attempt_type varchar(24) NOT NULL DEFAULT 'initial',
			recipient varchar(255) NOT NULL DEFAULT '',
			subject varchar(255) NOT NULL DEFAULT '',
			headers text NULL,
			body longtext NULL,
			status varchar(24) NOT NULL DEFAULT 'pending',
			error_message text NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY lead_id (lead_id),
			KEY status (status)
		) {$charset_collate};";

		dbDelta( $sql_leads );
		dbDelta( $sql_logs );
	}

	public static function next_reference_id() {
		$opts   = lvcf7_get_options();
		$prefix = preg_replace( '/[^A-Z0-9]/', '', strtoupper( (string) $opts['reference_prefix'] ) );
		if ( '' === $prefix ) {
			$prefix = 'LV';
		}
		$year = gmdate( 'Y' );
		$key  = 'lvcf7_seq_' . $year;
		$seq  = (int) get_option( $key, 0 ) + 1;
		update_option( $key, $seq, false );
		return sprintf( '%s-%s-%04d', $prefix, $year, $seq );
	}

	public static function insert_lead( array $data ) {
		global $wpdb;

		$now = isset( $data['created_at'] ) && '' !== $data['created_at'] ? (string) $data['created_at'] : current_time( 'mysql' );
		$ref = isset( $data['reference_id'] ) && '' !== $data['reference_id']
			? sanitize_text_field( $data['reference_id'] )
			: self::next_reference_id();

		$inserted = $wpdb->insert(
			self::leads_table(),
			array(
				'reference_id'      => $ref,
				'form_id'           => absint( $data['form_id'] ?? 0 ),
				'form_title'        => sanitize_text_field( (string) ( $data['form_title'] ?? '' ) ),
				'status'            => self::sanitize_status( (string) ( $data['status'] ?? 'new' ) ),
				'mail_status'       => self::sanitize_mail_status( (string) ( $data['mail_status'] ?? 'pending' ) ),
				'mail_error'        => isset( $data['mail_error'] ) ? sanitize_textarea_field( (string) $data['mail_error'] ) : null,
				'contact_name'      => sanitize_text_field( (string) ( $data['contact_name'] ?? '' ) ),
				'contact_email'     => sanitize_email( (string) ( $data['contact_email'] ?? '' ) ),
				'contact_subject'   => sanitize_text_field( (string) ( $data['contact_subject'] ?? '' ) ),
				'fields_json'       => wp_json_encode( $data['fields'] ?? array() ),
				'files_json'        => wp_json_encode( $data['files'] ?? array() ),
				'consent_receipt'   => wp_json_encode( $data['consent_receipt'] ?? array() ),
				'notes'             => isset( $data['notes'] ) ? sanitize_textarea_field( (string) $data['notes'] ) : '',
				'lead_score'        => min( 100, absint( $data['lead_score'] ?? 50 ) ),
				'tags'              => substr( sanitize_text_field( (string) ( $data['tags'] ?? '' ) ), 0, 255 ),
				'is_quarantined'    => ! empty( $data['is_quarantined'] ) ? 1 : 0,
				'quarantine_reason' => substr( sanitize_text_field( (string) ( $data['quarantine_reason'] ?? '' ) ), 0, 255 ),
				'retry_count'       => absint( $data['retry_count'] ?? 0 ),
				'next_retry_at'     => ! empty( $data['next_retry_at'] ) ? (string) $data['next_retry_at'] : null,
				'webhook_status'    => sanitize_key( (string) ( $data['webhook_status'] ?? '' ) ),
				'webhook_error'     => isset( $data['webhook_error'] ) ? sanitize_textarea_field( (string) $data['webhook_error'] ) : null,
				'page_url'          => esc_url_raw( (string) ( $data['page_url'] ?? '' ) ),
				'ip_address'        => sanitize_text_field( (string) ( $data['ip_address'] ?? '' ) ),
				'user_agent'        => substr( sanitize_text_field( (string) ( $data['user_agent'] ?? '' ) ), 0, 255 ),
				'is_read'           => ! empty( $data['is_read'] ) ? 1 : 0,
				'follow_up_at'      => ! empty( $data['follow_up_at'] ) ? (string) $data['follow_up_at'] : null,
				'replied_at'        => ! empty( $data['replied_at'] ) ? (string) $data['replied_at'] : null,
				'created_at'        => $now,
				'updated_at'        => $now,
			),
			array(
				'%s', '%d', '%s', '%s', '%s', '%s',
				'%s', '%s', '%s', '%s', '%s', '%s',
				'%s', '%d', '%s', '%d', '%s', '%d',
				'%s', '%s', '%s', '%s', '%s', '%s',
				'%d', '%s', '%s', '%s', '%s',
			)
		);

		// Retry once with a unique suffix if a concurrent insert hit a reference_id collision.
		if ( ! $inserted && ! empty( $wpdb->last_error ) && false !== stripos( $wpdb->last_error, 'Duplicate entry' ) && empty( $data['reference_id'] ) ) {
			$retry_ref = $ref . '-' . strtoupper( substr( wp_generate_password( 4, false, false ), 0, 4 ) );
			$inserted  = $wpdb->insert(
				self::leads_table(),
				array(
					'reference_id'      => $retry_ref,
					'form_id'           => absint( $data['form_id'] ?? 0 ),
					'form_title'        => sanitize_text_field( (string) ( $data['form_title'] ?? '' ) ),
					'status'            => self::sanitize_status( (string) ( $data['status'] ?? 'new' ) ),
					'mail_status'       => self::sanitize_mail_status( (string) ( $data['mail_status'] ?? 'pending' ) ),
					'mail_error'        => isset( $data['mail_error'] ) ? sanitize_textarea_field( (string) $data['mail_error'] ) : null,
					'contact_name'      => sanitize_text_field( (string) ( $data['contact_name'] ?? '' ) ),
					'contact_email'     => sanitize_email( (string) ( $data['contact_email'] ?? '' ) ),
					'contact_subject'   => sanitize_text_field( (string) ( $data['contact_subject'] ?? '' ) ),
					'fields_json'       => wp_json_encode( $data['fields'] ?? array() ),
					'files_json'        => wp_json_encode( $data['files'] ?? array() ),
					'consent_receipt'   => wp_json_encode( $data['consent_receipt'] ?? array() ),
					'notes'             => isset( $data['notes'] ) ? sanitize_textarea_field( (string) $data['notes'] ) : '',
					'lead_score'        => min( 100, absint( $data['lead_score'] ?? 50 ) ),
					'tags'              => substr( sanitize_text_field( (string) ( $data['tags'] ?? '' ) ), 0, 255 ),
					'is_quarantined'    => ! empty( $data['is_quarantined'] ) ? 1 : 0,
					'quarantine_reason' => substr( sanitize_text_field( (string) ( $data['quarantine_reason'] ?? '' ) ), 0, 255 ),
					'retry_count'       => absint( $data['retry_count'] ?? 0 ),
					'next_retry_at'     => ! empty( $data['next_retry_at'] ) ? (string) $data['next_retry_at'] : null,
					'webhook_status'    => sanitize_key( (string) ( $data['webhook_status'] ?? '' ) ),
					'webhook_error'     => isset( $data['webhook_error'] ) ? sanitize_textarea_field( (string) $data['webhook_error'] ) : null,
					'page_url'          => esc_url_raw( (string) ( $data['page_url'] ?? '' ) ),
					'ip_address'        => sanitize_text_field( (string) ( $data['ip_address'] ?? '' ) ),
					'user_agent'        => substr( sanitize_text_field( (string) ( $data['user_agent'] ?? '' ) ), 0, 255 ),
					'is_read'           => ! empty( $data['is_read'] ) ? 1 : 0,
					'follow_up_at'      => ! empty( $data['follow_up_at'] ) ? (string) $data['follow_up_at'] : null,
					'replied_at'        => ! empty( $data['replied_at'] ) ? (string) $data['replied_at'] : null,
					'created_at'        => $now,
					'updated_at'        => $now,
				),
				array(
					'%s', '%d', '%s', '%s', '%s', '%s',
					'%s', '%s', '%s', '%s', '%s', '%s',
					'%s', '%d', '%s', '%d', '%s', '%d',
					'%s', '%s', '%s', '%s', '%s', '%s',
					'%d', '%s', '%s', '%s', '%s',
				)
			);
		}

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	public static function get_lead( $lead_id ) {
		global $wpdb;
		$table = self::leads_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $lead_id ) ), ARRAY_A );
		return $row ? self::hydrate_lead( $row ) : null;
	}

	public static function update_lead( $lead_id, array $fields ) {
		global $wpdb;

		$map_str = array( 'status', 'mail_status', 'mail_error', 'notes', 'tags', 'quarantine_reason', 'next_retry_at', 'follow_up_at', 'replied_at', 'webhook_status', 'webhook_error' );
		$map_int = array( 'is_read', 'is_quarantined', 'lead_score', 'retry_count' );

		$data    = array();
		$formats = array();

		foreach ( $map_str as $k ) {
			if ( array_key_exists( $k, $fields ) ) {
				$v = $fields[ $k ];
				if ( 'status' === $k ) {
					$v = self::sanitize_status( (string) $v );
				} elseif ( 'mail_status' === $k ) {
					$v = self::sanitize_mail_status( (string) $v );
				} elseif ( 'next_retry_at' === $k || 'follow_up_at' === $k || 'replied_at' === $k ) {
					$v = empty( $v ) ? null : (string) $v;
				} elseif ( null !== $v ) {
					$v = sanitize_textarea_field( (string) $v );
				}
				$data[ $k ] = $v;
				$formats[]  = '%s';
			}
		}

		foreach ( $map_int as $k ) {
			if ( array_key_exists( $k, $fields ) ) {
				$val        = absint( $fields[ $k ] );
				$data[ $k ] = 'lead_score' === $k ? min( 100, $val ) : $val;
				$formats[]  = '%d';
			}
		}

		if ( empty( $data ) ) {
			return false;
		}

		$data['updated_at'] = current_time( 'mysql' );
		$formats[]          = '%s';

		$updated = $wpdb->update(
			self::leads_table(),
			$data,
			array( 'id' => absint( $lead_id ) ),
			$formats,
			array( '%d' )
		);

		return false !== $updated;
	}

	public static function delete_lead( $lead_id ) {
		global $wpdb;
		$lead_id = absint( $lead_id );
		$lead    = self::get_lead( $lead_id );
		if ( ! $lead ) {
			return false;
		}

		if ( ! empty( $lead['files'] ) && is_array( $lead['files'] ) ) {
			foreach ( $lead['files'] as $file ) {
				if ( ! empty( $file['stored_name'] ) ) {
					LVCF7_Files::delete_file( (string) $file['stored_name'] );
				}
			}
		}

		$wpdb->delete( self::mail_logs_table(), array( 'lead_id' => $lead_id ), array( '%d' ) );
		return (bool) $wpdb->delete( self::leads_table(), array( 'id' => $lead_id ), array( '%d' ) );
	}

	public static function query_leads( array $args = array() ) {
		global $wpdb;

		$defaults = array(
			'form_id'        => 0,
			'status'         => '',
			'mail_status'    => '',
			'is_quarantined' => 0, // 0 = inbox only, 1 = quarantine only, -1 = all.
			'quick_filter'   => '', // unread | hot | today | failed.
			'search'         => '',
			'email'          => '',
			'per_page'       => 20,
			'page'           => 1,
			'orderby'        => 'created_at',
			'order'          => 'DESC',
		);
		$args = wp_parse_args( $args, $defaults );

		$where  = array( '1=1' );
		$params = array();

		if ( (int) $args['is_quarantined'] >= 0 ) {
			$where[]  = 'is_quarantined = %d';
			$params[] = (int) $args['is_quarantined'] ? 1 : 0;
		}
		if ( ! empty( $args['form_id'] ) ) {
			$where[]  = 'form_id = %d';
			$params[] = absint( $args['form_id'] );
		}
		if ( '' !== $args['status'] && isset( self::STATUSES[ $args['status'] ] ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		if ( '' !== $args['mail_status'] && isset( self::MAIL_STATUSES[ $args['mail_status'] ] ) ) {
			$where[]  = 'mail_status = %s';
			$params[] = $args['mail_status'];
		}
		if ( 'unread' === $args['quick_filter'] ) {
			$where[] = 'is_read = 0';
		} elseif ( 'hot' === $args['quick_filter'] ) {
			$where[] = 'lead_score >= 75';
		} elseif ( 'failed' === $args['quick_filter'] ) {
			$where[]  = 'mail_status = %s';
			$params[] = 'failed';
		} elseif ( 'today' === $args['quick_filter'] ) {
			$where[]  = 'created_at >= %s';
			$params[] = gmdate( 'Y-m-d 00:00:00', current_time( 'timestamp' ) );
		}
		if ( '' !== $args['email'] ) {
			$where[]  = 'contact_email = %s';
			$params[] = sanitize_email( $args['email'] );
		}
		if ( '' !== trim( (string) $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( trim( (string) $args['search'] ) ) . '%';
			$where[]  = '(reference_id LIKE %s OR contact_name LIKE %s OR contact_email LIKE %s OR contact_subject LIKE %s OR form_title LIKE %s OR tags LIKE %s OR fields_json LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$allowed_orderby = array( 'id', 'created_at', 'contact_name', 'status', 'mail_status', 'lead_score', 'form_title' );
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'created_at';
		$order           = 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';

		$table     = self::leads_table();
		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$total = (int) $wpdb->get_var( $count_sql );
		}

		$per_page = max( 1, min( 200, absint( $args['per_page'] ) ) );
		$page     = max( 1, absint( $args['page'] ) );
		$offset   = ( $page - 1 ) * $per_page;

		$query_sql    = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
		$query_params = array_merge( $params, array( $per_page, $offset ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( $query_sql, $query_params ), ARRAY_A );
		$items = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$items[] = self::hydrate_lead( $row );
			}
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Find recent duplicate submission by email & form inside last 24h.
	 *
	 * @param int    $form_id Form ID.
	 * @param string $email   Contact email.
	 * @return bool
	 */
	public static function has_recent_duplicate( $form_id, $email ) {
		global $wpdb;
		if ( '' === $email ) {
			return false;
		}
		$table  = self::leads_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$cnt = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$table} WHERE form_id = %d AND contact_email = %s AND created_at >= %s",
			absint( $form_id ),
			sanitize_email( $email ),
			$cutoff
		) );
		return $cnt > 0;
	}

	/**
	 * Fetch leads whose failed mail auto-retry timestamp has arrived.
	 *
	 * @param int $limit Batch size.
	 * @return array
	 */
	public static function get_retry_due_leads( $limit = 10 ) {
		global $wpdb;
		$table = self::leads_table();
		$now   = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE mail_status = %s AND is_quarantined = 0 AND retry_count < 3 AND next_retry_at IS NOT NULL AND next_retry_at <= %s ORDER BY next_retry_at ASC LIMIT %d",
			'failed',
			$now,
			absint( $limit )
		), ARRAY_A );
		$out = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$out[] = self::hydrate_lead( $r );
			}
		}
		return $out;
	}

	/**
	 * Check whether an imported reference already exists (prevents duplicate imports).
	 *
	 * @param string $reference_id Unique reference key.
	 * @return bool
	 */
	public static function reference_exists( $reference_id ) {
		global $wpdb;
		$table = self::leads_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE reference_id = %s LIMIT 1", sanitize_text_field( $reference_id ) ) );
	}

	public static function insert_mail_log( array $entry ) {
		global $wpdb;

		$inserted = $wpdb->insert(
			self::mail_logs_table(),
			array(
				'lead_id'       => absint( $entry['lead_id'] ?? 0 ),
				'attempt_type'  => sanitize_key( (string) ( $entry['attempt_type'] ?? 'initial' ) ),
				'recipient'     => implode( ', ', lvcf7_parse_emails( $entry['recipient'] ?? '' ) ),
				'subject'       => sanitize_text_field( (string) ( $entry['subject'] ?? '' ) ),
				'headers'       => (string) ( $entry['headers'] ?? '' ),
				'body'          => (string) ( $entry['body'] ?? '' ),
				'status'        => self::sanitize_mail_status( (string) ( $entry['status'] ?? 'pending' ) ),
				'error_message' => sanitize_textarea_field( (string) ( $entry['error_message'] ?? '' ) ),
				'created_at'    => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return $inserted ? (int) $wpdb->insert_id : 0;
	}

	public static function get_mail_logs( $lead_id ) {
		global $wpdb;
		$table = self::mail_logs_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE lead_id = %d ORDER BY id DESC", absint( $lead_id ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	public static function get_stats() {
		global $wpdb;
		$table = self::leads_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE is_quarantined = 0" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$unread = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE is_quarantined = 0 AND is_read = 0" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$failed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE is_quarantined = 0 AND mail_status = %s", 'failed' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$quarantined = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE is_quarantined = 1" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$last_7 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE is_quarantined = 0 AND created_at >= %s", gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 7 * DAY_IN_SECONDS ) ) );

		$by_status = array_fill_keys( array_keys( self::STATUSES ), 0 );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$status_rows = $wpdb->get_results( "SELECT status, COUNT(*) AS cnt FROM {$table} WHERE is_quarantined = 0 GROUP BY status", ARRAY_A );
		if ( is_array( $status_rows ) ) {
			foreach ( $status_rows as $r ) {
				$by_status[ $r['status'] ] = (int) $r['cnt'];
			}
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$avg_score = (int) round( (float) $wpdb->get_var( "SELECT AVG(lead_score) FROM {$table} WHERE is_quarantined = 0" ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$hot_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE is_quarantined = 0 AND lead_score >= 75" );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$today_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE is_quarantined = 0 AND created_at >= %s", gmdate( 'Y-m-d 00:00:00', current_time( 'timestamp' ) ) ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$form_rows = $wpdb->get_results( "SELECT form_id, form_title, COUNT(*) AS cnt FROM {$table} WHERE is_quarantined = 0 GROUP BY form_id, form_title ORDER BY cnt DESC LIMIT 20", ARRAY_A );

		return array(
			'total'        => $total,
			'unread'       => $unread,
			'failed_mails' => $failed,
			'quarantined'  => $quarantined,
			'hot_leads'    => $hot_count,
			'today'        => $today_count,
			'last_7_days'  => $last_7,
			'avg_score'    => $avg_score,
			'by_status'    => $by_status,
			'by_form'      => is_array( $form_rows ) ? $form_rows : array(),
			'daily_series' => self::get_daily_series( 7 ),
		);
	}

	/**
	 * Daily submission counts for the last N days (fills zero-count days cleanly for charts).
	 *
	 * @param int $days Number of days.
	 * @return array<int, array{date: string, label: string, count: int}>
	 */
	public static function get_daily_series( $days = 7 ) {
		global $wpdb;
		$days   = max( 3, min( 30, absint( $days ) ) );
		$table  = self::leads_table();
		$now_ts = current_time( 'timestamp' );
		$start  = gmdate( 'Y-m-d 00:00:00', $now_ts - ( ( $days - 1 ) * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT DATE(created_at) AS d, COUNT(*) AS cnt FROM {$table} WHERE is_quarantined = 0 AND created_at >= %s GROUP BY DATE(created_at)",
			$start
		), ARRAY_A );

		$map = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $r ) {
				$map[ $r['d'] ] = (int) $r['cnt'];
			}
		}

		$series = array();
		for ( $i = $days - 1; $i >= 0; $i-- ) {
			$ts       = $now_ts - ( $i * DAY_IN_SECONDS );
			$ymd      = gmdate( 'Y-m-d', $ts );
			$series[] = array(
				'date'  => $ymd,
				'label' => gmdate( 'D', $ts ),
				'count' => $map[ $ymd ] ?? 0,
			);
		}
		return $series;
	}

	/**
	 * Actionable follow-up queues: overdue, due today, upcoming, and waiting for first reply (>24h).
	 *
	 * @return array{overdue: array, due_today: array, upcoming: array, unreplied: array, total_action: int}
	 */
	public static function get_followup_queue() {
		global $wpdb;
		$table     = self::leads_table();
		$now_ts    = current_time( 'timestamp' );
		$now       = gmdate( 'Y-m-d H:i:s', $now_ts );
		$end_today = gmdate( 'Y-m-d 23:59:59', $now_ts );
		$cut_24h   = gmdate( 'Y-m-d H:i:s', $now_ts - DAY_IN_SECONDS );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$overdue = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE is_quarantined = 0 AND follow_up_at IS NOT NULL AND follow_up_at < %s AND replied_at IS NULL ORDER BY follow_up_at ASC LIMIT 30",
			$now
		), ARRAY_A );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$due_today = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE is_quarantined = 0 AND follow_up_at IS NOT NULL AND follow_up_at >= %s AND follow_up_at <= %s AND replied_at IS NULL ORDER BY follow_up_at ASC LIMIT 30",
			$now,
			$end_today
		), ARRAY_A );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$upcoming = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE is_quarantined = 0 AND follow_up_at IS NOT NULL AND follow_up_at > %s AND replied_at IS NULL ORDER BY follow_up_at ASC LIMIT 30",
			$end_today
		), ARRAY_A );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$unreplied = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE is_quarantined = 0 AND replied_at IS NULL AND follow_up_at IS NULL AND status IN ('new','qualified') AND created_at <= %s ORDER BY created_at ASC LIMIT 30",
			$cut_24h
		), ARRAY_A );

		$hydrate = static function ( $rows ) {
			$out = array();
			foreach ( (array) $rows as $r ) {
				$out[] = self::hydrate_lead( $r );
			}
			return $out;
		};

		$o = $hydrate( $overdue );
		$t = $hydrate( $due_today );
		$u = $hydrate( $upcoming );
		$w = $hydrate( $unreplied );

		return array(
			'overdue'      => $o,
			'due_today'    => $t,
			'upcoming'     => $u,
			'unreplied'    => $w,
			'total_action' => count( $o ) + count( $t ) + count( $w ),
		);
	}

	/**
	 * Actionable business reports: 30-day trend, top forms, peak day/hour, reply rate.
	 *
	 * @return array
	 */
	public static function get_reports_data() {
		global $wpdb;
		$table = self::leads_table();

		$stats = self::get_stats();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$replied = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE is_quarantined = 0 AND replied_at IS NOT NULL" );
		$reply_rate = $stats['total'] > 0 ? round( ( $replied / $stats['total'] ) * 100, 1 ) : 0.0;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$dow_row = $wpdb->get_row( "SELECT DAYNAME(created_at) AS dname, COUNT(*) AS cnt FROM {$table} WHERE is_quarantined = 0 GROUP BY DAYNAME(created_at) ORDER BY cnt DESC LIMIT 1", ARRAY_A );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$hr_row = $wpdb->get_row( "SELECT HOUR(created_at) AS hr, COUNT(*) AS cnt FROM {$table} WHERE is_quarantined = 0 GROUP BY HOUR(created_at) ORDER BY cnt DESC LIMIT 1", ARRAY_A );
		$peak_hour = '—';
		$peak_range = 'Most active send time';
		if ( is_array( $hr_row ) && isset( $hr_row['hr'] ) ) {
			$h          = (int) $hr_row['hr'];
			$peak_hour  = gmdate( 'g A', mktime( $h, 0, 0, 1, 1, 2026 ) );
			$peak_range = gmdate( 'g', mktime( $h, 0, 0, 1, 1, 2026 ) ) . '–' . gmdate( 'g A', mktime( ( $h + 1 ) % 24, 0, 0, 1, 1, 2026 ) ) . ' site time';
		}

		$forms_out = array();
		foreach ( $stats['by_form'] as $f ) {
			$cnt         = (int) $f['cnt'];
			$fid         = (int) $f['form_id'];
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$last_at     = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(created_at) FROM {$table} WHERE form_id = %d AND is_quarantined = 0", $fid ) );
			$forms_out[] = array(
				'form_id'    => $fid,
				'form_title' => $f['form_title'] ?: 'Form #' . $fid,
				'count'      => $cnt,
				'share_pct'  => $stats['total'] > 0 ? round( ( $cnt / $stats['total'] ) * 100 ) : 0,
				'last_at'    => $last_at,
			);
		}

		$total_all   = $stats['total'] + $stats['quarantined'];
		$spam_rate   = $total_all > 0 ? round( ( $stats['quarantined'] / $total_all ) * 100, 1 ) : 0.0;

		return array(
			'daily_30'    => self::get_daily_series( 30 ),
			'replied'     => $replied,
			'reply_rate'  => $reply_rate,
			'best_day'    => ! empty( $dow_row['dname'] ) ? (string) $dow_row['dname'] : '—',
			'best_day_cnt' => ! empty( $dow_row['cnt'] ) ? (int) $dow_row['cnt'] : 0,
			'peak_hour'   => $peak_hour,
			'peak_range'  => $peak_range,
			'spam_rate'   => $spam_rate,
			'avg_score'   => $stats['avg_score'],
			'top_forms'   => $forms_out,
			'total'       => $stats['total'],
			'quarantined' => $stats['quarantined'],
		);
	}

	/**
	 * Per-form delivery health summary (velocity & failure rate).
	 *
	 * @return array
	 */
	public static function get_form_health() {
		global $wpdb;
		$table = self::leads_table();
		$forms = class_exists( 'WPCF7_ContactForm' ) ? WPCF7_ContactForm::find( array( 'posts_per_page' => -1 ) ) : array();
		$out   = array();
		$cut7  = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 7 * DAY_IN_SECONDS );
		$cut30 = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 30 * DAY_IN_SECONDS );

		foreach ( $forms as $f ) {
			$fid = (int) $f->id();
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$tot = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE form_id = %d AND is_quarantined = 0", $fid ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$w7 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE form_id = %d AND is_quarantined = 0 AND created_at >= %s", $fid, $cut7 ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$w30 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE form_id = %d AND is_quarantined = 0 AND created_at >= %s", $fid, $cut30 ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$fail = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE form_id = %d AND is_quarantined = 0 AND mail_status = %s", $fid, 'failed' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$last = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(created_at) FROM {$table} WHERE form_id = %d AND is_quarantined = 0", $fid ) );

			$delivery_rate = $tot > 0 ? round( ( ( $tot - $fail ) / $tot ) * 100, 1 ) : 100.0;
			$state         = 'healthy';
			if ( $fail > 0 && $delivery_rate < 80 ) {
				$state = 'critical';
			} elseif ( $fail > 0 || ( $w30 >= 8 && 0 === $w7 ) ) {
				$state = 'warning';
			}

			$out[] = array(
				'form_id'       => $fid,
				'title'         => $f->title(),
				'total'         => $tot,
				'last_7_days'   => $w7,
				'last_30_days'  => $w30,
				'failed'        => $fail,
				'delivery_rate' => $delivery_rate,
				'last_lead_at'  => $last,
				'state'         => $state,
			);
		}
		return $out;
	}

	public static function get_distinct_forms() {
		global $wpdb;
		$table = self::leads_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT DISTINCT form_id, form_title FROM {$table} ORDER BY form_title ASC", ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	public static function purge_older_than( $days ) {
		global $wpdb;
		$days = absint( $days );
		if ( $days < 1 ) {
			return 0;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - ( $days * DAY_IN_SECONDS ) );
		$table  = self::leads_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE created_at < %s", $cutoff ) );
		$cnt = 0;
		if ( is_array( $ids ) ) {
			foreach ( $ids as $id ) {
				if ( self::delete_lead( (int) $id ) ) {
					$cnt++;
				}
			}
		}
		return $cnt;
	}

	/**
	 * Automatically purge quarantined spam records older than N days.
	 *
	 * @param int $days Retention period in days (0 disables).
	 * @return int Number of deleted records.
	 */
	public static function purge_quarantined_older_than( $days ) {
		global $wpdb;
		$days = absint( $days );
		if ( $days < 1 ) {
			return 0;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - ( $days * DAY_IN_SECONDS ) );
		$table  = self::leads_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE is_quarantined = 1 AND created_at < %s", $cutoff ) );
		$cnt = 0;
		if ( is_array( $ids ) ) {
			foreach ( $ids as $id ) {
				if ( self::delete_lead( (int) $id ) ) {
					$cnt++;
				}
			}
		}
		return $cnt;
	}

	private static function hydrate_lead( array $row ) {
		$fields  = json_decode( (string) ( $row['fields_json'] ?? '[]' ), true );
		$files   = json_decode( (string) ( $row['files_json'] ?? '[]' ), true );
		$consent = json_decode( (string) ( $row['consent_receipt'] ?? '[]' ), true );

		$row['id']              = (int) $row['id'];
		$row['form_id']         = (int) $row['form_id'];
		$row['is_read']         = (int) $row['is_read'];
		$row['is_quarantined']  = (int) ( $row['is_quarantined'] ?? 0 );
		$row['lead_score']      = (int) ( $row['lead_score'] ?? 50 );
		$row['retry_count']     = (int) ( $row['retry_count'] ?? 0 );
		$row['fields']          = is_array( $fields ) ? $fields : array();
		$row['files']           = is_array( $files ) ? $files : array();
		$row['consent_receipt'] = is_array( $consent ) ? $consent : array();
		$row['tags_array']      = array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $row['tags'] ?? '' ) ) ) ) );
		return $row;
	}

	public static function sanitize_status( $status ) {
		$key = sanitize_key( $status );
		return isset( self::STATUSES[ $key ] ) ? $key : 'new';
	}

	public static function sanitize_mail_status( $status ) {
		$key = sanitize_key( $status );
		return isset( self::MAIL_STATUSES[ $key ] ) ? $key : 'pending';
	}
}
