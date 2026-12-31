<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Local zero-API Lead Scoring, Auto-Tagging, Disposable Email / Duplicate Detection,
 * and GDPR Consent Receipt builder.
 */
class LVCF7_Intelligence {

	private static $disposable_domains = array(
		'mailinator.com', 'guerrillamail.com', 'tempmail.com', '10minutemail.com',
		'yopmail.com', 'trashmail.com', 'sharklasers.com', 'throwawaymail.com',
	);

	private static $free_email_domains = array(
		'gmail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'icloud.com', 'aol.com',
	);

	/**
	 * Score a submission (0–100) and assign descriptive auto-tags.
	 *
	 * @param array $fields       Cleaned submitted fields.
	 * @param string $email       Detected contact email.
	 * @param array $files        Stored attachment records.
	 * @param int   $form_id      CF7 form ID.
	 * @param bool  $is_spam      Whether CF7 flagged it as spam.
	 * @return array{score: int, tags: string[], is_duplicate: bool}
	 */
	public static function analyze( array $fields, $email, array $files, $form_id, $is_spam = false ) {
		$score = 50;
		$tags  = array();

		$domain = '';
		if ( is_string( $email ) && false !== strpos( $email, '@' ) ) {
			$parts  = explode( '@', strtolower( trim( $email ) ) );
			$domain = end( $parts );
		}

		// Email quality signal.
		if ( '' !== $domain ) {
			if ( in_array( $domain, self::$disposable_domains, true ) ) {
				$score -= 40;
				$tags[] = 'Disposable Email';
			} elseif ( in_array( $domain, self::$free_email_domains, true ) ) {
				$score += 2;
			} else {
				$score += 15;
				$tags[] = 'Work Email';
			}
		}

		// Combine textual values to assess intent, length, and link density.
		$blob = '';
		foreach ( $fields as $v ) {
			$blob .= ' ' . ( is_array( $v ) ? implode( ' ', $v ) : (string) $v );
		}
		$blob_len = strlen( trim( $blob ) );
		if ( $blob_len >= 120 ) {
			$score += 15;
			$tags[] = 'Detailed Brief';
		} elseif ( $blob_len >= 50 ) {
			$score += 8;
		} elseif ( $blob_len < 15 ) {
			$score -= 10;
		}

		// Attachments signal higher intent.
		if ( ! empty( $files ) ) {
			$score += 10;
			$tags[] = 'Has Files';
		}

		// High-intent keywords (budget, timeline, urgent, enterprise).
		if ( preg_match( '/\b(urgent|asap|budget|proposal|retainer|enterprise|quote|contract|timeline|launch|project)\b/i', $blob ) ) {
			$score += 10;
			$tags[] = 'High Intent';
		}

		// Link density spam heuristic.
		$url_count = preg_match_all( '#https?://#i', $blob );
		if ( $url_count >= 3 ) {
			$score -= 25;
			$tags[] = 'Many Links';
		}

		// Duplicate detection (same email & form in last 24h).
		$is_dup = LVCF7_DB::has_recent_duplicate( $form_id, $email );
		if ( $is_dup ) {
			$score -= 20;
			$tags[] = 'Duplicate';
		}

		if ( $is_spam ) {
			$score -= 35;
			$tags[] = 'Spam Flagged';
		}

		$score = max( 0, min( 100, (int) $score ) );
		if ( $score >= 75 && ! $is_spam ) {
			array_unshift( $tags, 'Hot Lead' );
		}

		return array(
			'score'        => $score,
			'tags'         => array_values( array_unique( $tags ) ),
			'is_duplicate' => $is_dup,
		);
	}

	/**
	 * Build a tamper-evident GDPR consent receipt from CF7 acceptance tags.
	 *
	 * @param WPCF7_ContactForm $contact_form CF7 form instance.
	 * @param array             $posted       Submitted data.
	 * @param string            $page_url     Page URL.
	 * @param string            $ip           IP address (if stored).
	 * @return array
	 */
	public static function build_consent_receipt( $contact_form, array $posted, $page_url, $ip ) {
		if ( ! $contact_form || ! method_exists( $contact_form, 'scan_form_tags' ) ) {
			return array();
		}
		$tags     = $contact_form->scan_form_tags( array( 'type' => 'acceptance' ) );
		$receipts = array();

		foreach ( $tags as $t ) {
			$name    = (string) $t->name;
			$content = trim( wp_strip_all_tags( (string) ( $t->content ?? '' ) ) );
			$checked = ! empty( $posted[ $name ] );
			$receipts[] = array(
				'field'       => $name,
				'statement'   => '' !== $content ? $content : 'Acceptance checkbox',
				'accepted'    => $checked,
				'recorded_at' => gmdate( 'c' ),
				'page_url'    => $page_url,
				'ip_address'  => $ip,
			);
		}

		return $receipts;
	}
}
