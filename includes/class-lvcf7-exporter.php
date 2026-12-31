<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LVCF7_Exporter {

	public static function init() {
		add_action( 'admin_post_lvcf7_export_csv', array( __CLASS__, 'handle_export' ) );
	}

	public static function safe_cell( $value ) {
		$str = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		$str = str_replace( array( "\r\n", "\r" ), "\n", $str );
		if ( '' !== $str && in_array( $str[0], array( '=', '+', '-', '@', "\t" ), true ) ) {
			$str = "'" . $str;
		}
		return $str;
	}

	/**
	 * Format a single row as RFC 4180 CSV without direct PHP stream file calls.
	 *
	 * @param array $cells Row cell values.
	 * @return string
	 */
	public static function format_csv_row( array $cells ) {
		$encoded = array();
		foreach ( $cells as $cell ) {
			$val = (string) $cell;
			if ( false !== strpos( $val, '"' ) || false !== strpos( $val, ',' ) || false !== strpos( $val, "\n" ) || false !== strpos( $val, "\r" ) ) {
				$val = '"' . str_replace( '"', '""', $val ) . '"';
			}
			$encoded[] = $val;
		}
		return implode( ',', $encoded ) . "\r\n";
	}

	public static function handle_export() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to export leads.', 'leadvault-for-contact-form-7' ), 403 );
		}
		check_admin_referer( 'lvcf7_export_csv' );

		$args = array(
			'form_id'        => isset( $_GET['form_id'] ) ? absint( $_GET['form_id'] ) : 0,
			'status'         => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '',
			'mail_status'    => isset( $_GET['mail_status'] ) ? sanitize_key( wp_unslash( $_GET['mail_status'] ) ) : '',
			'is_quarantined' => isset( $_GET['quarantined'] ) ? ( absint( $_GET['quarantined'] ) ? 1 : 0 ) : 0,
			'search'         => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'per_page'       => 200,
			'page'           => 1,
		);

		$all_rows  = array();
		$all_keys  = array();
		$max_pages = 100;

		for ( $p = 1; $p <= $max_pages; $p++ ) {
			$args['page'] = $p;
			$res          = LVCF7_DB::query_leads( $args );
			if ( empty( $res['items'] ) ) {
				break;
			}
			foreach ( $res['items'] as $item ) {
				$all_rows[] = $item;
				foreach ( array_keys( $item['fields'] ) as $k ) {
					$all_keys[ $k ] = true;
				}
			}
			if ( count( $res['items'] ) < 200 ) {
				break;
			}
		}

		$dynamic_cols = array_keys( $all_keys );
		sort( $dynamic_cols );

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="leadvault-cf7-leads-' . gmdate( 'Y-m-d-His' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw UTF-8 BOM for Excel CSV download.
		echo "\xEF\xBB\xBF";

		$headers = array_merge(
			array( 'Reference', 'Date', 'Form', 'Status', 'Score', 'Tags', 'Mail Status', 'Mail Error', 'Webhook Status', 'Consent Recorded', 'Contact Name', 'Contact Email', 'Subject', 'Page URL', 'IP Address', 'Notes', 'Files' ),
			array_map(
				static function ( $k ) {
					return ucwords( str_replace( array( '-', '_' ), ' ', $k ) );
				},
				$dynamic_cols
			)
		);
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- RFC 4180 CSV download stream.
		echo self::format_csv_row( $headers );

		foreach ( $all_rows as $row ) {
			$file_names = array();
			foreach ( $row['files'] as $f ) {
				if ( ! empty( $f['orig_name'] ) ) {
					$file_names[] = $f['orig_name'];
				}
			}
			$consent_flag = ! empty( $row['consent_receipt'] ) ? 'Yes (' . count( $row['consent_receipt'] ) . ')' : 'None';

			$line = array(
				self::safe_cell( $row['reference_id'] ),
				self::safe_cell( $row['created_at'] ),
				self::safe_cell( $row['form_title'] ),
				self::safe_cell( LVCF7_DB::STATUSES[ $row['status'] ] ?? $row['status'] ),
				self::safe_cell( $row['lead_score'] ),
				self::safe_cell( $row['tags'] ),
				self::safe_cell( LVCF7_DB::MAIL_STATUSES[ $row['mail_status'] ] ?? $row['mail_status'] ),
				self::safe_cell( (string) $row['mail_error'] ),
				self::safe_cell( (string) $row['webhook_status'] ),
				self::safe_cell( $consent_flag ),
				self::safe_cell( $row['contact_name'] ),
				self::safe_cell( $row['contact_email'] ),
				self::safe_cell( $row['contact_subject'] ),
				self::safe_cell( $row['page_url'] ),
				self::safe_cell( $row['ip_address'] ),
				self::safe_cell( $row['notes'] ),
				self::safe_cell( implode( '; ', $file_names ) ),
			);

			foreach ( $dynamic_cols as $col ) {
				$line[] = self::safe_cell( $row['fields'][ $col ] ?? '' );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Formula-neutralized RFC 4180 CSV download stream.
			echo self::format_csv_row( $line );
		}

		exit;
	}
}
