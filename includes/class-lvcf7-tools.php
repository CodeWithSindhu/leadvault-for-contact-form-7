<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Migration Importer (Flamingo & CFDB7) + Storage / Security / Form Health Diagnostics.
 */
class LVCF7_Tools {

	/**
	 * Run system health diagnostics.
	 *
	 * @return array
	 */
	public static function get_health_checks() {
		global $wpdb;
		$t_leads = LVCF7_DB::leads_table();
		$t_logs  = LVCF7_DB::mail_logs_table();
		$dir     = LVCF7_Files::get_dir();

		$checks = array(
			array(
				'label'  => 'Custom Database Tables',
				'ok'     => ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t_leads ) ) === $t_leads )
					&& ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t_logs ) ) === $t_logs ),
				'detail' => $t_leads . ', ' . $t_logs,
			),
			array(
				'label'  => 'Protected Upload Directory',
				'ok'     => file_exists( $dir . '/.htaccess' ) && file_exists( $dir . '/index.php' ) && file_exists( $dir . '/web.config' ),
				'detail' => $dir,
			),
			array(
				'label'  => 'Contact Form 7 Active',
				'ok'     => defined( 'WPCF7_VERSION' ),
				'detail' => defined( 'WPCF7_VERSION' ) ? 'CF7 v' . WPCF7_VERSION : 'Inactive',
			),
			array(
				'label'  => 'Auto-Retry Queue Cron',
				'ok'     => (bool) wp_next_scheduled( LVCF7_RETRY_HOOK ),
				'detail' => wp_next_scheduled( LVCF7_RETRY_HOOK ) ? 'Scheduled every 5 min' : 'Not scheduled',
			),
			array(
				'label'  => 'GDPR Retention Cron',
				'ok'     => (bool) wp_next_scheduled( LVCF7_CRON_HOOK ),
				'detail' => wp_next_scheduled( LVCF7_CRON_HOOK ) ? 'Scheduled daily' : 'Not scheduled',
			),
			array(
				'label'  => 'WordPress Abilities / MCP API',
				'ok'     => function_exists( 'wp_register_ability' ),
				'detail' => function_exists( 'wp_register_ability' ) ? 'Available (leadvault/* active)' : 'Optional (requires WP 6.9+)',
			),
		);

		return $checks;
	}

	/**
	 * Detect available competitor databases for 1-click migration.
	 *
	 * @return array{flamingo: int, cfdb7: int}
	 */
	public static function detect_import_sources() {
		global $wpdb;
		$flamingo = 0;
		if ( post_type_exists( 'flamingo_inbound' ) ) {
			$flamingo = (int) wp_count_posts( 'flamingo_inbound' )->publish;
		}
		$cfdb7       = 0;
		$cfdb7_table = $wpdb->prefix . 'db7_forms';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $cfdb7_table ) ) === $cfdb7_table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$cfdb7 = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$cfdb7_table}" );
		}
		return array(
			'flamingo' => $flamingo,
			'cfdb7'    => $cfdb7,
		);
	}

	/**
	 * Import Flamingo inbound messages without duplicating existing imports.
	 *
	 * @return array{imported: int, skipped: int}
	 */
	public static function import_from_flamingo() {
		if ( ! post_type_exists( 'flamingo_inbound' ) ) {
			return array( 'imported' => 0, 'skipped' => 0 );
		}
		$batch    = 200;
		$paged    = 1;
		$imported = 0;
		$skipped  = 0;

		while ( true ) {
			$posts = get_posts( array(
				'post_type'      => 'flamingo_inbound',
				'post_status'    => 'publish',
				'posts_per_page' => $batch,
				'paged'          => $paged,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			) );
			if ( empty( $posts ) ) {
				break;
			}
			foreach ( $posts as $p ) {
				$ref = 'FLM-' . $p->ID;
				if ( LVCF7_DB::reference_exists( $ref ) ) {
					$skipped++;
					continue;
				}
				$fields = get_post_meta( $p->ID, '_fields', true );
				$fields = is_array( $fields ) ? $fields : array();
				$email  = (string) get_post_meta( $p->ID, '_from_email', true );
				$name   = (string) get_post_meta( $p->ID, '_from_name', true );
				LVCF7_DB::insert_lead( array(
					'reference_id'    => $ref,
					'form_title'      => (string) ( get_post_meta( $p->ID, '_channel', true ) ?: 'Flamingo Import' ),
					'status'          => 'new',
					'mail_status'     => 'sent',
					'contact_name'    => $name,
					'contact_email'   => $email,
					'contact_subject' => (string) get_post_meta( $p->ID, '_subject', true ),
					'fields'          => $fields,
					'tags'            => 'Imported: Flamingo',
					'lead_score'      => 50,
					'is_read'         => 1,
					'created_at'      => $p->post_date,
				) );
				$imported++;
			}
			if ( count( $posts ) < $batch ) {
				break;
			}
			$paged++;
		}
		return array( 'imported' => $imported, 'skipped' => $skipped );
	}

	/**
	 * Import CFDB7 submissions without duplicating existing imports.
	 *
	 * @return array{imported: int, skipped: int}
	 */
	public static function import_from_cfdb7() {
		global $wpdb;
		$table = $wpdb->prefix . 'db7_forms';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return array( 'imported' => 0, 'skipped' => 0 );
		}
		$batch    = 200;
		$offset   = 0;
		$imported = 0;
		$skipped  = 0;

		while ( true ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT form_id, form_post_id, form_value, form_date FROM {$table} ORDER BY form_id ASC LIMIT %d OFFSET %d", $batch, $offset ), ARRAY_A );
			if ( empty( $rows ) ) {
				break;
			}
			foreach ( (array) $rows as $r ) {
				$ref = 'CFDB-' . absint( $r['form_id'] );
				if ( LVCF7_DB::reference_exists( $ref ) ) {
					$skipped++;
					continue;
				}
				// Safe unserialize: disallow objects.
				$fields = @unserialize( (string) $r['form_value'], array( 'allowed_classes' => false ) );
				if ( ! is_array( $fields ) ) {
					$fields = array();
				}
				$email = '';
				$name  = '';
				foreach ( $fields as $k => $v ) {
					if ( '' === $email && is_string( $v ) && is_email( trim( $v ) ) ) {
						$email = trim( $v );
					}
					if ( '' === $name && false !== stripos( (string) $k, 'name' ) && is_string( $v ) ) {
						$name = trim( $v );
					}
				}
				LVCF7_DB::insert_lead( array(
					'reference_id'  => $ref,
					'form_id'       => absint( $r['form_post_id'] ),
					'form_title'    => get_the_title( absint( $r['form_post_id'] ) ) ?: 'CFDB7 Import',
					'status'        => 'new',
					'mail_status'   => 'sent',
					'contact_name'  => $name,
					'contact_email' => $email,
					'fields'        => $fields,
					'tags'          => 'Imported: CFDB7',
					'lead_score'    => 50,
					'is_read'       => 1,
					'created_at'    => (string) $r['form_date'],
				) );
				$imported++;
			}
			if ( count( $rows ) < $batch ) {
				break;
			}
			$offset += $batch;
		}
		return array( 'imported' => $imported, 'skipped' => $skipped );
	}
}
