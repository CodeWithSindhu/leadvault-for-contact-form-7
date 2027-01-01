<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exponential Auto-Retry Queue for failed emails + Instant Fallback Webhooks (JSON / Slack / Discord).
 */
class LVCF7_Automation {

	/** Retry delay schedule in seconds: 5m -> 30m -> 2h. */
	private static $retry_delays = array(
		1 => 300,
		2 => 1800,
		3 => 7200,
	);

	public static function init() {
		add_action( LVCF7_RETRY_HOOK, array( __CLASS__, 'process_retry_queue' ) );
	}

	/**
	 * Calculate next retry MySQL datetime after a failure.
	 *
	 * @param int $current_attempts Attempts already made.
	 * @return string|null Null when max retries (3) reached.
	 */
	public static function compute_next_retry( $current_attempts ) {
		$opts = lvcf7_get_options();
		if ( empty( $opts['enable_auto_retry'] ) ) {
			return null;
		}
		$next = $current_attempts + 1;
		if ( ! isset( self::$retry_delays[ $next ] ) ) {
			return null;
		}
		return gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) + self::$retry_delays[ $next ] );
	}

	/**
	 * Process due failed-mail retries (runs every 5 min via WP-Cron).
	 */
	public static function process_retry_queue() {
		$opts = lvcf7_get_options();
		if ( empty( $opts['enable_auto_retry'] ) ) {
			return 0;
		}

		$due   = LVCF7_DB::get_retry_due_leads( 10 );
		$count = 0;

		foreach ( $due as $lead ) {
			$res      = LVCF7_Capture::resend_lead_email( (int) $lead['id'], '', 'auto_retry' );
			$attempts = (int) $lead['retry_count'] + 1;
			if ( $res['success'] ) {
				LVCF7_DB::update_lead( (int) $lead['id'], array(
					'retry_count'   => $attempts,
					'next_retry_at' => null,
				) );
			} else {
				LVCF7_DB::update_lead( (int) $lead['id'], array(
					'retry_count'   => $attempts,
					'next_retry_at' => self::compute_next_retry( $attempts ),
				) );
			}
			$count++;
		}
		return $count;
	}

	/**
	 * Send signed JSON / Slack / Discord webhook for a lead (SSRF-safe via wp_safe_remote_post).
	 *
	 * @param int    $lead_id Lead ID.
	 * @param string $event   Event label (lead.captured | mail.failed | webhook.replay).
	 * @return array{success: bool, status: string, error: string}
	 */
	public static function dispatch_webhook( $lead_id, $event = 'lead.captured' ) {
		$opts = lvcf7_get_options();
		$url  = esc_url_raw( trim( (string) $opts['webhook_url'] ) );

		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			return array( 'success' => false, 'status' => 'skipped', 'error' => 'Webhook URL is empty or invalid.' );
		}

		$lead = LVCF7_DB::get_lead( $lead_id );
		if ( ! $lead ) {
			return array( 'success' => false, 'status' => 'failed', 'error' => 'Lead not found.' );
		}

		$format = (string) ( $opts['webhook_format'] ?? 'json' );
		$secret = (string) ( $opts['webhook_secret'] ?? '' );

		if ( 'slack' === $format ) {
			// Escape &, <, > per Slack mrkdwn spec so visitor input cannot trigger <!channel>/<!here> or spoof links.
			$esc_slack = static function ( $val ) {
				$s = str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), (string) $val );
				return preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s );
			};
			$payload = array(
				'text' => sprintf(
					"*%s* (%s) — *%s*\n*Form:* %s | *Score:* %d/100 | *Mail:* %s\n*Contact:* %s (%s)\n*Tags:* %s",
					'mail.failed' === $event ? 'CF7 Mail Failed — Lead Saved!' : 'New CF7 Lead Captured',
					$esc_slack( $lead['reference_id'] ),
					$esc_slack( $lead['contact_subject'] ?: 'Submission' ),
					$esc_slack( $lead['form_title'] ),
					$lead['lead_score'],
					strtoupper( $esc_slack( $lead['mail_status'] ) ),
					$esc_slack( $lead['contact_name'] ?: 'Unknown' ),
					$esc_slack( $lead['contact_email'] ?: 'n/a' ),
					$esc_slack( $lead['tags'] ?: 'none' )
				),
			);
		} elseif ( 'discord' === $format ) {
			// Disable all @everyone/@here/user/role mentions and neutralize backticks/angle brackets.
			$esc_discord = static function ( $val ) {
				$s = str_replace( array( '@', '`', '<', '>' ), array( "@\u{200B}", "'", '‹', '›' ), (string) $val );
				return preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s );
			};
			$payload = array(
				'allowed_mentions' => array( 'parse' => array() ),
				'content'          => sprintf(
					"**%s** (`%s`) — **%s**\nForm: %s | Score: %d/100 | Mail: `%s`\nFrom: %s (%s)",
					'mail.failed' === $event ? 'CF7 Mail Failed — Lead Saved!' : 'New CF7 Lead Captured',
					$esc_discord( $lead['reference_id'] ),
					$esc_discord( $lead['contact_subject'] ?: 'Submission' ),
					$esc_discord( $lead['form_title'] ),
					$lead['lead_score'],
					strtoupper( $esc_discord( $lead['mail_status'] ) ),
					$esc_discord( $lead['contact_name'] ?: 'Unknown' ),
					$esc_discord( $lead['contact_email'] ?: 'n/a' )
				),
			);
		} else {
			$payload = array(
				'event'        => $event,
				'site'         => home_url( '/' ),
				'reference_id' => $lead['reference_id'],
				'form_id'      => $lead['form_id'],
				'form_title'   => $lead['form_title'],
				'status'       => $lead['status'],
				'mail_status'  => $lead['mail_status'],
				'mail_error'   => $lead['mail_error'],
				'lead_score'   => $lead['lead_score'],
				'tags'         => $lead['tags_array'],
				'contact'      => array(
					'name'    => $lead['contact_name'],
					'email'   => $lead['contact_email'],
					'subject' => $lead['contact_subject'],
				),
				'fields'       => $lead['fields'],
				'created_at'   => $lead['created_at'],
			);
		}

		$json_body = wp_json_encode( $payload );
		$headers   = array( 'Content-Type' => 'application/json; charset=utf-8' );
		if ( '' !== $secret ) {
			$headers['X-LeadVault-Signature'] = 'sha256=' . hash_hmac( 'sha256', (string) $json_body, $secret );
		}

		$response = wp_safe_remote_post( $url, array(
			'headers' => $headers,
			'body'    => $json_body,
			'timeout' => 8,
		) );

		if ( is_wp_error( $response ) ) {
			$err = $response->get_error_message();
			LVCF7_DB::update_lead( $lead_id, array( 'webhook_status' => 'failed', 'webhook_error' => $err ) );
			return array( 'success' => false, 'status' => 'failed', 'error' => $err );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			LVCF7_DB::update_lead( $lead_id, array( 'webhook_status' => 'sent', 'webhook_error' => '' ) );
			return array( 'success' => true, 'status' => 'sent', 'error' => '' );
		}

		$err = sprintf( 'HTTP %d returned by webhook endpoint.', $code );
		LVCF7_DB::update_lead( $lead_id, array( 'webhook_status' => 'failed', 'webhook_error' => $err ) );
		return array( 'success' => false, 'status' => 'failed', 'error' => $err );
	}
}
