<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LVCF7_Files {

	const SUBDIR = 'leadvault-cf7';

	public static function init() {
		add_action( 'admin_post_lvcf7_download_file', array( __CLASS__, 'handle_download' ) );
	}

	/**
	 * Absolute path to the protected storage directory.
	 *
	 * @return string
	 */
	public static function get_dir() {
		$uploads = wp_upload_dir();
		return trailingslashit( $uploads['basedir'] ) . self::SUBDIR;
	}

	/**
	 * Ensure directory exists and blocks direct HTTP access (.htaccess + index.php + web.config).
	 *
	 * @return string Directory path.
	 */
	public static function ensure_protected_dir() {
		$dir = self::get_dir();
		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$htaccess = trailingslashit( $dir ) . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			@file_put_contents( $htaccess, "Order deny,allow\nDeny from all\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n" );
		}

		$index = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}

		$web_config = trailingslashit( $dir ) . 'web.config';
		if ( ! file_exists( $web_config ) ) {
			@file_put_contents( $web_config, "<configuration><system.webServer><authorization><deny users=\"*\"/></authorization></system.webServer></configuration>\n" );
		}

		return $dir;
	}

	/**
	 * Copy CF7 uploaded temp files into protected storage with randomized filenames.
	 *
	 * @param array $uploaded_files Array from $submission->uploaded_files().
	 * @return array Stored file metadata records.
	 */
	public static function persist_cf7_uploads( array $uploaded_files ) {
		if ( empty( $uploaded_files ) ) {
			return array();
		}

		$dir   = self::ensure_protected_dir();
		$saved = array();

		foreach ( $uploaded_files as $field => $paths ) {
			foreach ( (array) $paths as $src ) {
				if ( ! is_string( $src ) || ! is_file( $src ) ) {
					continue;
				}
				$orig_name   = sanitize_file_name( wp_basename( $src ) );
				$ext         = strtolower( pathinfo( $orig_name, PATHINFO_EXTENSION ) );
				$stored_name = wp_generate_password( 20, false, false ) . ( $ext ? '.' . $ext : '' );
				$dest        = trailingslashit( $dir ) . $stored_name;

				if ( @copy( $src, $dest ) ) {
					$ft      = wp_check_filetype( $orig_name );
					$saved[] = array(
						'field'       => sanitize_key( (string) $field ),
						'orig_name'   => $orig_name,
						'stored_name' => $stored_name,
						'mime'        => ! empty( $ft['type'] ) ? $ft['type'] : 'application/octet-stream',
						'size'        => (int) filesize( $dest ),
					);
				}
			}
		}

		return $saved;
	}

	/**
	 * Delete a single protected file safely (guards against path traversal).
	 *
	 * @param string $stored_name Basename only.
	 */
	public static function delete_file( $stored_name ) {
		$safe = wp_basename( (string) $stored_name );
		if ( '' === $safe || '.' === $safe || '..' === $safe ) {
			return;
		}
		$path = trailingslashit( self::get_dir() ) . $safe;
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Build an authenticated, nonce-protected admin download URL.
	 *
	 * @param int    $lead_id     Lead ID.
	 * @param string $stored_name Stored file basename.
	 * @return string
	 */
	public static function get_download_url( $lead_id, $stored_name ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'lvcf7_download_file',
					'lead_id' => absint( $lead_id ),
					'file'    => rawurlencode( wp_basename( (string) $stored_name ) ),
				),
				admin_url( 'admin-post.php' )
			),
			'lvcf7_download_' . absint( $lead_id ) . '_' . wp_basename( (string) $stored_name )
		);
	}

	/**
	 * Authenticated streaming download handler.
	 */
	public static function handle_download() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to download this file.', 'leadvault-for-contact-form-7' ), 403 );
		}

		$lead_id     = isset( $_GET['lead_id'] ) ? absint( $_GET['lead_id'] ) : 0;
		$stored_name = isset( $_GET['file'] ) ? wp_basename( sanitize_file_name( wp_unslash( $_GET['file'] ) ) ) : '';

		if ( ! $lead_id || '' === $stored_name ) {
			wp_die( esc_html__( 'Invalid file request.', 'leadvault-for-contact-form-7' ), 400 );
		}

		check_admin_referer( 'lvcf7_download_' . $lead_id . '_' . $stored_name );

		$lead = LVCF7_DB::get_lead( $lead_id );
		if ( ! $lead ) {
			wp_die( esc_html__( 'Lead record not found.', 'leadvault-for-contact-form-7' ), 404 );
		}

		$match = null;
		foreach ( $lead['files'] as $f ) {
			if ( isset( $f['stored_name'] ) && $f['stored_name'] === $stored_name ) {
				$match = $f;
				break;
			}
		}
		if ( ! $match ) {
			wp_die( esc_html__( 'File not associated with this lead.', 'leadvault-for-contact-form-7' ), 404 );
		}

		$path = trailingslashit( self::get_dir() ) . $stored_name;
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'File is missing from storage.', 'leadvault-for-contact-form-7' ), 404 );
		}

		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $match['orig_name'] ) . '"' );
		header( 'Content-Length: ' . (int) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		readfile( $path );
		exit;
	}

	/**
	 * Remove entire protected directory (used only in uninstall.php when opted in).
	 */
	public static function remove_all() {
		$dir = self::get_dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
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
}
