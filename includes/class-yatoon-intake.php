<?php
/**
 * Pre-visit form and "book again" links.
 *
 * Pre-visit form: the confirmation email links to a short page, opened with
 * the booking's own manage token, where the customer records allergies or
 * sensitivities and anything the technician should know, and signs the
 * consent form when a booked service needs it and it was not signed at
 * booking (Square, Vagaro, staff-entered and imported appointments). Answers
 * are saved on the client profile that the admin calendar and staff app
 * already show, so the technician sees them before the visit.
 *
 * Book again: one link that opens the booking page with the same service and
 * professional already chosen.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YATOON_Intake {

	const QUERY_VAR = 'yatoon_intake';

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render' ), 1 );
	}

	/** Whether confirmation emails should link to the pre-visit form. */
	public static function enabled() {
		return '1' === (string) get_option( 'yatoon_intake_enabled', '1' );
	}

	/** Pre-visit form URL for a manage token ('' when disabled or no token). */
	public static function url( $token ) {
		$token = is_string( $token ) ? trim( $token ) : '';
		if ( ! self::enabled() || strlen( $token ) < 40 ) {
			return '';
		}
		return add_query_arg( self::QUERY_VAR, rawurlencode( $token ), home_url( '/' ) );
	}

	/** Only email delivery may include this additional profile-access credential. */
	public static function email_url( $token ) {
		$url     = self::url( $token );
		$booking = $url ? self::booking_for_token( $token ) : null;
		if ( ! $booking || ! is_email( $booking->customer_email ) ) {
			return $url;
		}
		return add_query_arg( 'yatoon_intake_auth', self::email_credential( $booking ), $url );
	}

	private static function email_credential( $booking ) {
		return hash_hmac( 'sha256', 'intake-email|' . (int) $booking->id . '|' . strtolower( (string) $booking->customer_email ) . '|' . (string) $booking->manage_token, wp_salt( 'auth' ) );
	}

	/** A booking token alone never proves ownership of an existing customer profile. */
	private static function email_verified( $booking ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- independent email bearer credential, checked with constant-time comparison.
		$credential = isset( $_GET['yatoon_intake_auth'] ) && is_string( $_GET['yatoon_intake_auth'] ) ? sanitize_text_field( wp_unslash( $_GET['yatoon_intake_auth'] ) ) : '';
		return is_email( $booking->customer_email ) && 64 === strlen( $credential ) && hash_equals( self::email_credential( $booking ), $credential );
	}

	/** Old email links and SMS links remain usable through an email verification step. */
	private static function render_verification( $booking, $token ) {
		$message = __( 'To protect your personal details, open the pre-visit link sent to your appointment email address.', 'yatoon-booking-system' );
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['yatoon_intake_verify_nonce'] ) ) {
			if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['yatoon_intake_verify_nonce'] ) ), 'yatoon_intake_verify_' . $token ) ) {
				$message = __( 'Your session expired. Please refresh this page and try again.', 'yatoon-booking-system' );
			} elseif ( is_email( $booking->customer_email ) ) {
				$key = 'yatoon_intake_mail_' . hash( 'sha256', strtolower( $booking->customer_email ) );
				if ( YATOON_Request_Guard::consume_counter( $key, HOUR_IN_SECONDS ) <= 3 ) {
					/* translators: %s: private pre-visit form link. */
					$body = sprintf( __( 'Open this private link to complete your pre-visit form: %s', 'yatoon-booking-system' ), self::email_url( $token ) );
					$sent = wp_mail( $booking->customer_email, __( 'Your private pre-visit form', 'yatoon-booking-system' ), $body );
					$message = $sent ? __( 'The link was sent to your appointment email address. Please check your inbox.', 'yatoon-booking-system' ) : __( 'The email could not be sent. Please try again later or contact the salon.', 'yatoon-booking-system' );
				} else {
					$message = __( 'Please check your inbox, or try again in an hour.', 'yatoon-booking-system' );
				}
			}
		}
		self::page_start( __( 'Verify your email', 'yatoon-booking-system' ) );
		?>
<h1><?php esc_html_e( 'Verify your email', 'yatoon-booking-system' ); ?></h1>
<p class="yi-visit" role="status"><?php echo esc_html( $message ); ?></p>
		<?php if ( is_email( $booking->customer_email ) ) : ?>
<form method="post" action="<?php echo esc_url( self::url( $token ) ); ?>">
			<?php wp_nonce_field( 'yatoon_intake_verify_' . $token, 'yatoon_intake_verify_nonce' ); ?>
<button type="submit" class="yi-btn"><?php esc_html_e( 'Email me the secure link', 'yatoon-booking-system' ); ?></button>
</form>
		<?php else : ?>
<p><?php esc_html_e( 'Please contact the salon to complete your pre-visit form.', 'yatoon-booking-system' ); ?></p>
		<?php endif;
		self::page_end();
	}

	/**
	 * Booking page URL with the same service and professional preselected.
	 *
	 * @param array|object $booking Needs service_id; staff_id and is_any_staff are optional.
	 */
	public static function rebook_url( $booking ) {
		$booking    = (array) $booking;
		$service_id = absint( $booking['service_id'] ?? 0 );
		$base       = class_exists( 'YATOON_Email_Layout' ) ? YATOON_Email_Layout::booking_url( $service_id ) : home_url( '/' );
		$args       = array( 'yatoon_channel' => 'rebook' );
		$staff_id   = absint( $booking['staff_id'] ?? 0 );
		if ( $staff_id && empty( $booking['is_any_staff'] ) ) {
			$args['yatoon_staff'] = $staff_id;
		}
		return esc_url_raw( add_query_arg( $args, $base ) );
	}

	/** Render or save the form when the request carries our query var. */
	public static function maybe_render() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the token is the credential; the POST below is nonce-checked.
		$token = isset( $_GET[ self::QUERY_VAR ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ) ) : '';
		if ( '' === $token ) {
			return;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Referrer-Policy: no-referrer', true );
		$booking = self::enabled() ? self::booking_for_token( $token ) : null;
		if ( ! $booking ) {
			self::render_message( __( 'This link has expired', 'yatoon-booking-system' ), __( 'Please contact the salon if you would like to update your details before your visit.', 'yatoon-booking-system' ) );
			exit;
		}
		if ( ! self::email_verified( $booking ) ) {
			self::render_verification( $booking, $token );
			exit;
		}

		$needs_consent = self::needs_consent( $booking );
		$client        = self::client_for_booking( $booking );
		$errors        = array();

		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['yatoon_intake_nonce'] ) ) {
			if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['yatoon_intake_nonce'] ) ), 'yatoon_intake_' . $token ) ) {
				$errors[] = __( 'Your session expired. Please submit the form again.', 'yatoon-booking-system' );
			} else {
				$allergies = isset( $_POST['allergies'] ) ? sanitize_textarea_field( wp_unslash( $_POST['allergies'] ) ) : '';
				$notes     = isset( $_POST['preferences'] ) ? sanitize_textarea_field( wp_unslash( $_POST['preferences'] ) ) : '';
				$allergies = mb_substr( $allergies, 0, 1000 );
				$notes     = mb_substr( $notes, 0, 1000 );
				$signature = isset( $_POST['consent_signature'] ) ? sanitize_text_field( wp_unslash( $_POST['consent_signature'] ) ) : '';
				$agreed    = ! empty( $_POST['consent_accepted'] );
				if ( $needs_consent && ( ! $agreed || '' === trim( $signature ) ) ) {
					$errors[] = __( 'Please agree to the consent form and type your full name to sign it.', 'yatoon-booking-system' );
				}
				if ( ! $errors ) {
					$saved = self::save( $booking, $allergies, $notes, $needs_consent ? mb_substr( $signature, 0, 120 ) : '' );
					if ( is_wp_error( $saved ) ) {
						$errors[] = $saved->get_error_message();
					} else {
						self::render_message( __( 'Thank you', 'yatoon-booking-system' ), __( 'Your details were sent to the salon. We look forward to seeing you.', 'yatoon-booking-system' ), $booking );
						exit;
					}
				}
				$client = (object) array_merge( (array) $client, array( 'allergies' => $allergies, 'preferences' => $notes ) );
			}
		}

		self::render_form( $booking, $token, $client, $needs_consent, $errors );
		exit;
	}

	/** Booking row for a valid, unexpired, not-cancelled manage token. */
	private static function booking_for_token( $token ) {
		global $wpdb;
		if ( strlen( $token ) < 40 || strlen( $token ) > 64 ) {
			return null;
		}
		$booking = yatoon_db_get_row( $wpdb->prepare(
			"SELECT b.*, s.name AS service_name, s.require_consent, st.name AS staff_name
			 FROM {$wpdb->prefix}yatoon_bookings b
			 LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = b.service_id
			 LEFT JOIN {$wpdb->prefix}yatoon_staff st ON st.id = b.staff_id
			 WHERE b.manage_token = %s LIMIT 1",
			$token
		) );
		if ( ! $booking || ! hash_equals( (string) $booking->manage_token, $token ) ) {
			return null;
		}
		if ( in_array( strtolower( (string) $booking->status ), YATOON_Client_Badges::CANCELLED, true ) ) {
			return null;
		}
		if ( ! empty( $booking->manage_token_expires ) && strtotime( $booking->manage_token_expires ) < time() ) {
			return null;
		}
		return $booking;
	}

	/** Rows of the same visit (group booking) for this customer. */
	private static function visit_rows( $booking ) {
		global $wpdb;
		if ( empty( $booking->group_booking_id ) ) {
			return array( $booking );
		}
		$rows = yatoon_db_get_results( $wpdb->prepare(
			"SELECT b.*, s.require_consent FROM {$wpdb->prefix}yatoon_bookings b
			 LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = b.service_id
			 WHERE b.group_booking_id = %s AND LOWER(b.customer_email) = LOWER(%s) AND b.customer_phone = %s",
			$booking->group_booking_id, (string) $booking->customer_email, (string) $booking->customer_phone
		) );
		return $rows ? $rows : array( $booking );
	}

	/** Same rule as booking: the shop-wide consent switch, or a service that requires it. */
	private static function row_needs_consent( $row ) {
		$required = '1' === (string) get_option( 'yatoon_consent_enabled', '0' ) || ! empty( $row->require_consent );
		return $required && empty( $row->consent_accepted );
	}

	private static function needs_consent( $booking ) {
		foreach ( self::visit_rows( $booking ) as $row ) {
			if ( self::row_needs_consent( $row ) ) {
				return true;
			}
		}
		return false;
	}

	private static function client_for_booking( $booking ) {
		global $wpdb;
		$client_id = self::email_verified( $booking ) && function_exists( 'yatoon_resolve_client_id' ) ? yatoon_resolve_client_id( $booking->customer_email, '' ) : 0;
		if ( ! $client_id ) {
			return (object) array( 'id' => 0, 'allergies' => '', 'preferences' => '' );
		}
		$client = yatoon_db_get_row( $wpdb->prepare( "SELECT id, allergies, preferences FROM {$wpdb->prefix}yatoon_clients WHERE id = %d", $client_id ) );
		return $client ? $client : (object) array( 'id' => 0, 'allergies' => '', 'preferences' => '' );
	}

	private static function save( $booking, $allergies, $preferences, $signature ) {
		global $wpdb;
		if ( ! self::email_verified( $booking ) ) {
			return new WP_Error( 'intake_verification', __( 'Please open the secure link sent to your appointment email address.', 'yatoon-booking-system' ) );
		}
		$tables = array( $wpdb->prefix . 'yatoon_clients', $wpdb->prefix . 'yatoon_bookings' );
		$ready  = YATOON_Reliability::transactional( $tables );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$lock = YATOON_Reliability::lock( 'intake:' . hash( 'sha256', strtolower( $booking->customer_email ) ) );
		if ( is_wp_error( $lock ) ) {
			return $lock;
		}
		$committed = false;
		try {
			if ( false === yatoon_db_query( 'START TRANSACTION' ) ) {
				return self::save_error();
			}
			$client = self::client_for_booking( $booking );
			$table  = $wpdb->prefix . 'yatoon_clients';
			if ( $client->id ) {
				$saved = yatoon_db_update( $table, array( 'allergies' => $allergies, 'preferences' => $preferences ), array( 'id' => (int) $client->id ), array( '%s', '%s' ), array( '%d' ) );
			} else {
				$saved = yatoon_db_insert( $table, array(
					'customer_name'  => (string) $booking->customer_name,
					'customer_email' => (string) $booking->customer_email,
					// Only the email was verified; never bind an unverified phone to the profile.
					'customer_phone' => '',
					'allergies'      => $allergies,
					'preferences'    => $preferences,
				) );
			}
			if ( false === $saved ) {
				return self::save_error();
			}

			$now      = current_time( 'mysql', true );
			$snapshot = wp_strip_all_tags( (string) get_option( 'yatoon_consent_text', '' ) );
			$has_intake_column = (bool) yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_bookings LIKE %s", 'intake_completed_at' ) );
			if ( ! $has_intake_column ) {
				return self::save_error();
			}
			foreach ( self::visit_rows( $booking ) as $row ) {
				$data    = $has_intake_column ? array( 'intake_completed_at' => $now ) : array();
				$formats = $has_intake_column ? array( '%s' ) : array();
				if ( '' !== $signature && self::row_needs_consent( $row ) ) {
					$data['consent_accepted']      = 1;
					$data['consent_signature']     = $signature;
					$data['consent_signed_at']     = $now;
					$data['consent_text_snapshot'] = $snapshot;
					array_push( $formats, '%d', '%s', '%s', '%s' );
				}
				if ( $data ) {
					if ( false === yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', $data, array( 'id' => (int) $row->id ), $formats, array( '%d' ) ) ) {
						return self::save_error();
					}
				}
			}
			if ( false === yatoon_db_query( 'COMMIT' ) ) {
				return self::save_error();
			}
			$committed = true;
		} finally {
			if ( ! $committed ) {
				yatoon_db_query( 'ROLLBACK' );
			}
			YATOON_Reliability::unlock( $lock );
		}
		if ( class_exists( 'YATOON_Activity_Log' ) ) {
			/* translators: %d: booking ID */
			YATOON_Activity_Log::record( 'intake_completed', sprintf( __( 'Customer completed the pre-visit form for booking #%d.', 'yatoon-booking-system' ), (int) $booking->id ), array( 'actor' => 'Customer', 'booking_id' => (int) $booking->id ) );
		}
		do_action( 'yatoon_intake_completed', (int) $booking->id );
		return true;
	}

	private static function save_error() {
		return new WP_Error( 'intake_save_failed', __( 'Your details could not be saved. Please try again or contact the salon.', 'yatoon-booking-system' ) );
	}

	private static function page_start( $title ) {
		$business = get_option( 'yatoon_business_name', get_bloginfo( 'name' ) );
		$accent   = sanitize_hex_color( (string) get_option( 'yatoon_primary_color', '#ec4899' ) ) ?: '#ec4899';
		?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?php echo esc_html( $title . ' - ' . $business ); ?></title>
<style>
*{box-sizing:border-box}
body{margin:0;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;background:#f6f7f9;color:#111827;padding:24px 16px;line-height:1.5}
.yi-card{max-width:520px;margin:0 auto;background:#fff;border:1px solid #e5e7eb;border-radius:16px;padding:28px 22px;box-shadow:0 8px 28px rgba(17,24,39,.06)}
.yi-business{margin:0 0 4px;color:#6b7280;font-size:13px;font-weight:600;letter-spacing:.04em;text-transform:uppercase}
h1{margin:0 0 6px;font-size:23px;line-height:1.25}
.yi-visit{margin:0 0 22px;color:#4b5563;font-size:15px}
label{display:block;margin:0 0 6px;font-weight:650;font-size:15px}
.yi-help{margin:-2px 0 8px;color:#6b7280;font-size:13px}
textarea,input[type=text]{width:100%;border:1px solid #d1d5db;border-radius:10px;padding:11px 12px;font:inherit;font-size:16px;color:#111827;background:#fff}
textarea{min-height:92px;resize:vertical}
textarea:focus,input[type=text]:focus{outline:2px solid <?php echo esc_attr( $accent ); ?>;outline-offset:1px;border-color:transparent}
.yi-field{margin:0 0 20px}
.yi-consent{border:1px solid #e5e7eb;border-radius:12px;padding:14px;background:#f9fafb;margin:0 0 20px}
.yi-consent h2{margin:0 0 6px;font-size:16px}
.yi-consent p{margin:0 0 12px;color:#374151;font-size:14px;white-space:pre-line}
.yi-check{display:flex;gap:10px;align-items:flex-start;font-weight:500}
.yi-check input{margin-top:4px;width:18px;height:18px}
.yi-error{margin:0 0 16px;padding:10px 12px;border-radius:10px;background:#fef2f2;color:#991b1b;font-size:14px}
.yi-btn{display:block;width:100%;border:0;border-radius:12px;padding:14px;background:<?php echo esc_attr( $accent ); ?>;color:#fff;font:inherit;font-size:16px;font-weight:700;text-align:center;text-decoration:none;cursor:pointer}
.yi-btn.secondary{background:#fff;color:<?php echo esc_attr( $accent ); ?>;border:1px solid <?php echo esc_attr( $accent ); ?>;margin-top:10px}
.yi-privacy{margin:14px 0 0;color:#6b7280;font-size:12px;text-align:center}
</style>
</head>
<body>
<main class="yi-card">
<p class="yi-business"><?php echo esc_html( $business ); ?></p>
		<?php
	}

	private static function page_end() {
		echo "</main>\n</body>\n</html>";
	}

	private static function render_form( $booking, $token, $client, $needs_consent, $errors ) {
		self::page_start( __( 'Before your visit', 'yatoon-booking-system' ) );
		$when = function_exists( 'yatoon_format_local' ) ? yatoon_format_local( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $booking->start_time ) : $booking->start_time;
		?>
<h1><?php esc_html_e( 'Before your visit', 'yatoon-booking-system' ); ?></h1>
<p class="yi-visit"><?php echo esc_html( trim( ( $booking->service_name ?: __( 'Appointment', 'yatoon-booking-system' ) ) . ' · ' . $when ) ); ?></p>
		<?php foreach ( $errors as $error ) : ?>
<p class="yi-error" role="alert"><?php echo esc_html( $error ); ?></p>
		<?php endforeach; ?>
<form method="post" action="<?php echo esc_url( self::email_url( $token ) ); ?>">
		<?php wp_nonce_field( 'yatoon_intake_' . $token, 'yatoon_intake_nonce' ); ?>
<div class="yi-field">
<label for="yi-allergies"><?php esc_html_e( 'Allergies or sensitivities', 'yatoon-booking-system' ); ?></label>
<p class="yi-help"><?php esc_html_e( 'For example acrylic, gel, latex, fragrance or skin conditions. Leave blank if none.', 'yatoon-booking-system' ); ?></p>
<textarea id="yi-allergies" name="allergies" maxlength="1000"><?php echo esc_textarea( (string) ( $client->allergies ?? '' ) ); ?></textarea>
</div>
<div class="yi-field">
<label for="yi-preferences"><?php esc_html_e( 'Anything your technician should know?', 'yatoon-booking-system' ); ?></label>
<p class="yi-help"><?php esc_html_e( 'Shape, length, colors you love, or anything else.', 'yatoon-booking-system' ); ?></p>
<textarea id="yi-preferences" name="preferences" maxlength="1000"><?php echo esc_textarea( (string) ( $client->preferences ?? '' ) ); ?></textarea>
</div>
		<?php if ( $needs_consent ) : ?>
<div class="yi-consent">
<h2><?php echo esc_html( get_option( 'yatoon_consent_title', __( 'Consent & Release', 'yatoon-booking-system' ) ) ); ?></h2>
<p><?php echo esc_html( wp_strip_all_tags( (string) get_option( 'yatoon_consent_text', '' ) ) ); ?></p>
<label class="yi-check"><input type="checkbox" name="consent_accepted" value="1" required> <span><?php esc_html_e( 'I have read and agree to the consent form.', 'yatoon-booking-system' ); ?></span></label>
<div class="yi-field" style="margin:12px 0 0">
<label for="yi-signature"><?php echo esc_html( get_option( 'yatoon_consent_signature_label', __( 'Type your full name as your signature', 'yatoon-booking-system' ) ) ); ?></label>
<input type="text" id="yi-signature" name="consent_signature" maxlength="120" autocomplete="name" required>
</div>
</div>
		<?php endif; ?>
<button type="submit" class="yi-btn"><?php esc_html_e( 'Send to the salon', 'yatoon-booking-system' ); ?></button>
<p class="yi-privacy"><?php esc_html_e( 'Only the salon team sees these answers. They are used to prepare for your visit.', 'yatoon-booking-system' ); ?></p>
</form>
		<?php
		self::page_end();
	}

	private static function render_message( $title, $message, $booking = null ) {
		self::page_start( $title );
		?>
<h1><?php echo esc_html( $title ); ?></h1>
<p class="yi-visit"><?php echo esc_html( $message ); ?></p>
		<?php if ( $booking && ! empty( $booking->manage_token ) && class_exists( 'Yatoon_Manage_Booking' ) ) : ?>
<a class="yi-btn secondary" href="<?php echo esc_url( Yatoon_Manage_Booking::get_manage_url( $booking->manage_token ) ); ?>"><?php esc_html_e( 'View my appointment', 'yatoon-booking-system' ); ?></a>
		<?php endif; ?>
		<?php
		self::page_end();
	}
}

YATOON_Intake::init();
