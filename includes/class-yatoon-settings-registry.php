<?php
/**
 * Single list of the options on Settings > General.
 *
 * Both save paths (the AJAX "Save Settings" button and the no-JS admin-post
 * fallback) read this registry, so a field added to the form only needs to
 * be added here. Previously each path kept its own list; fields that were
 * missing from one list were silently discarded.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class YATOON_Settings_Registry {

	/**
	 * Every option posted by the General settings form, keyed by option name.
	 *
	 * Types: text, textarea, color, checkbox, secret, int, float, enum,
	 * country, list, custom (saved by dedicated code in the handler).
	 *
	 * @return array<string,array>
	 */
	public static function general() {
		$fields = array(
			// The form field keeps its legacy name; the live setting is yatoon_square_environment.
			'sbs_square_environment' => array( 'type' => 'enum', 'choices' => array( 'production', 'sandbox' ), 'default' => 'production', 'mirror' => array( 'yatoon_square_environment' ) ),
			'yatoon_active_platform' => array( 'type' => 'custom' ),
			'yatoon_admin_color_scheme' => array( 'type' => 'enum', 'choices' => array( 'light', 'dark' ), 'default' => 'light' ),
			'yatoon_allow_design_upload' => array( 'type' => 'checkbox' ),
			'yatoon_appt_type_layout' => array( 'type' => 'enum', 'choices' => array( 'stacked', 'side-by-side' ), 'default' => 'stacked' ),
			'yatoon_appt_type_size' => array( 'type' => 'enum', 'choices' => array( 'compact', 'standard', 'large' ), 'default' => 'compact' ),
			'yatoon_appt_type_title_size' => array( 'type' => 'int', 'min' => 12, 'max' => 24 ),
			'yatoon_auto_sync_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_availability_help_text' => array( 'type' => 'text' ),
			'yatoon_banner_bg_color' => array( 'type' => 'color' ),
			'yatoon_banner_btn_color' => array( 'type' => 'color' ),
			'yatoon_banner_text_color' => array( 'type' => 'color' ),
			'yatoon_book_new_url' => array( 'type' => 'text' ),
			'yatoon_booking_bats_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_booking_color_scheme' => array( 'type' => 'enum', 'choices' => array( 'follow-system', 'light', 'dark' ), 'default' => 'follow-system' ),
			'yatoon_booking_emerald_effect_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_booking_glass_reveal_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_booking_leaves_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_booking_pumpkins_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_booking_snowfall_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_booking_sync_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_booking_sync_interval' => array( 'type' => 'text' ),
			'yatoon_booking_template' => array( 'type' => 'enum', 'choices' => array( 'custom', 'beauty', 'clean', 'luxury', 'modern', 'festive-red', 'halloween', 'emerald' ), 'default' => 'beauty' ),
			'yatoon_booking_title' => array( 'type' => 'text' ),
			'yatoon_business_address' => array( 'type' => 'text' ),
			'yatoon_business_phone' => array( 'type' => 'text' ),
			'yatoon_business_website' => array( 'type' => 'text' ),
			'yatoon_consent_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_intake_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_intake_in_reminder' => array( 'type' => 'checkbox' ),
			'yatoon_sms_assistant_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_sms_assistant_ai' => array( 'type' => 'checkbox' ),
			'yatoon_sms_assistant_notify' => array( 'type' => 'checkbox' ),
			'yatoon_consent_signature_label' => array( 'type' => 'text' ),
			'yatoon_consent_text' => array( 'type' => 'textarea' ),
			'yatoon_consent_title' => array( 'type' => 'text' ),
			'yatoon_contact_email' => array( 'type' => 'text' ),
			'yatoon_currency' => array( 'type' => 'currency' ),
			'yatoon_deposit_amount' => array( 'type' => 'float', 'min' => 0 ),
			'yatoon_cancel_refund_mode' => array( 'type' => 'enum', 'choices' => array( 'auto', 'manual' ), 'default' => 'auto' ),
			'yatoon_cancel_refund_hours' => array( 'type' => 'int', 'min' => 0, 'max' => 720 ),
			'yatoon_deposit_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_deposit_gateway' => array( 'type' => 'enum', 'choices' => array( 'stripe', 'paypal', 'woocommerce' ), 'default' => 'stripe' ),
			'yatoon_deposit_stripe_key' => array( 'type' => 'text' ),
			'yatoon_deposit_stripe_secret' => array( 'type' => 'secret' ),
			'yatoon_deposit_type' => array( 'type' => 'text' ),
			'yatoon_invoice_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_invoice_prefix' => array( 'type' => 'text' ),
			'yatoon_load_external_phone_assets' => array( 'type' => 'checkbox' ),
			'yatoon_multi_location_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_native_payment_mode' => array( 'type' => 'enum', 'choices' => array( 'deposit', 'full' ), 'default' => 'deposit' ),
			'yatoon_otp_expiry_minutes' => array( 'type' => 'text' ),
			'yatoon_otp_remember_device' => array( 'type' => 'checkbox' ),
			'yatoon_otp_device_days' => array( 'type' => 'text' ),
			'yatoon_otp_device_default' => array( 'type' => 'enum', 'choices' => array( 'auto', 'on', 'off' ), 'default' => 'auto' ),
			'yatoon_payment_request_url' => array( 'type' => 'text' ),
			'yatoon_paypal_client_id' => array( 'type' => 'text' ),
			'yatoon_paypal_client_secret' => array( 'type' => 'secret' ),
			'yatoon_paypal_environment' => array( 'type' => 'enum', 'choices' => array( 'live', 'sandbox' ), 'default' => 'live' ),
			'yatoon_business_country' => array( 'type' => 'country', 'default' => '' ),
			'yatoon_phone_mode' => array( 'type' => 'text' ),
			'yatoon_phone_preset_country' => array( 'type' => 'text' ),
			'yatoon_policy_ack_label' => array( 'type' => 'text' ),
			'yatoon_policy_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_policy_require_ack' => array( 'type' => 'checkbox' ),
			'yatoon_policy_text' => array( 'type' => 'textarea' ),
			'yatoon_policy_title' => array( 'type' => 'text' ),
			'yatoon_portal_banner_bg' => array( 'type' => 'color' ),
			'yatoon_portal_banner_prompt' => array( 'type' => 'text' ),
			'yatoon_portal_banner_text' => array( 'type' => 'color' ),
			'yatoon_portal_btn_label' => array( 'type' => 'text' ),
			'yatoon_portal_change_service_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_portal_email_login_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_portal_email_signin_label' => array( 'type' => 'text' ),
			'yatoon_portal_label' => array( 'type' => 'text' ),
			'yatoon_portal_login_brand' => array( 'type' => 'text' ),
			'yatoon_portal_login_subtitle' => array( 'type' => 'text' ),
			'yatoon_portal_login_title' => array( 'type' => 'text' ),
			'yatoon_portal_new_tab' => array( 'type' => 'checkbox' ),
			'yatoon_portal_passkeys_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_portal_primary_color' => array( 'type' => 'color' ),
			'yatoon_portal_registration_phone_required' => array( 'type' => 'checkbox' ),
			'yatoon_portal_signin_bg' => array( 'type' => 'color' ),
			'yatoon_portal_signin_label' => array( 'type' => 'text' ),
			'yatoon_portal_signin_panel_bg' => array( 'type' => 'color' ),
			'yatoon_portal_signin_text' => array( 'type' => 'color' ),
			'yatoon_portal_sms_login_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_portal_sms_signin_label' => array( 'type' => 'text' ),
			'yatoon_portal_url' => array( 'type' => 'text' ),
			'yatoon_price_color' => array( 'type' => 'color' ),
			'yatoon_public_rating_label' => array( 'type' => 'text' ),
			'yatoon_pwa_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_rebooking_nudge_btn' => array( 'type' => 'text' ),
			'yatoon_rebooking_nudge_text' => array( 'type' => 'text' ),
			'yatoon_show_advanced_menu' => array( 'type' => 'checkbox' ),
			'yatoon_show_availability_source_note' => array( 'type' => 'checkbox' ),
			'yatoon_show_booking_title' => array( 'type' => 'checkbox' ),
			'yatoon_show_next_opening' => array( 'type' => 'checkbox' ),
			'yatoon_show_ratings_on_cards' => array( 'type' => 'checkbox' ),
			'yatoon_show_service_search' => array( 'type' => 'checkbox' ),
			'yatoon_show_success_next' => array( 'type' => 'checkbox' ),
			'yatoon_show_venue_hero' => array( 'type' => 'checkbox' ),
			'yatoon_square_access_token' => array( 'type' => 'secret' ),
			'yatoon_square_app_url' => array( 'type' => 'text' ),
			'yatoon_square_application_id' => array( 'type' => 'secret' ),
			'yatoon_square_checkout_note' => array( 'type' => 'text' ),
			'yatoon_square_checkout_url' => array( 'type' => 'text' ),
			'yatoon_square_country_code' => array( 'type' => 'country', 'default' => 'US' ),
			'yatoon_square_location_id' => array( 'type' => 'text' ),
			'yatoon_square_no_show_fee_amount' => array( 'type' => 'float', 'min' => 0 ),
			'yatoon_square_no_show_fee_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_square_no_show_fee_note' => array( 'type' => 'text' ),
			'yatoon_square_oauth_client_id' => array( 'type' => 'text' ),
			'yatoon_square_oauth_sandbox_client_id' => array( 'type' => 'text', 'keep_when_empty' => true ),
			'yatoon_square_payment_methods' => array( 'type' => 'list', 'choices' => array( 'card', 'apple_pay', 'google_pay', 'cash_app_pay', 'gift_card' ) ),
			'yatoon_square_payment_mode' => array( 'type' => 'enum', 'choices' => array( 'deposit', 'full' ), 'default' => 'deposit' ),
			'yatoon_square_payments_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_square_webhook_signature_key' => array( 'type' => 'secret' ),
			'yatoon_staff_idle_lock_minutes' => array( 'type' => 'enum', 'choices' => array( '0', '2', '5', '10', '30' ), 'default' => '5' ),
			'yatoon_staff_pin_length' => array( 'type' => 'enum', 'choices' => array( '4', '6' ), 'default' => '6' ),
			'yatoon_staff_portal_color_scheme' => array( 'type' => 'enum', 'choices' => array( 'light', 'dark' ), 'default' => 'light' ),
			'yatoon_stripe_webhook_secret' => array( 'type' => 'secret' ),
			'yatoon_success_action_note' => array( 'type' => 'text' ),
			'yatoon_success_deposit_text' => array( 'type' => 'text' ),
			'yatoon_success_followup_text' => array( 'type' => 'text' ),
			'yatoon_success_next_title' => array( 'type' => 'text' ),
			'yatoon_success_pay_later_text' => array( 'type' => 'text' ),
			'yatoon_sync_interval' => array( 'type' => 'text' ),
			'yatoon_tax_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_tax_label' => array( 'type' => 'text' ),
			'yatoon_tax_prices_include' => array( 'type' => 'checkbox' ),
			'yatoon_tax_rate' => array( 'type' => 'float', 'min' => 0, 'max' => 100 ),
			'yatoon_tax_registration_id' => array( 'type' => 'text' ),
			'yatoon_test_booking_mode' => array( 'type' => 'checkbox' ),
			'yatoon_text_us_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_text_us_floating' => array( 'type' => 'checkbox' ),
			'yatoon_textus_bg_color' => array( 'type' => 'color' ),
			'yatoon_textus_text_color' => array( 'type' => 'color' ),
			'yatoon_tip_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_tip_label' => array( 'type' => 'text' ),
			'yatoon_tip_presets' => array( 'type' => 'text' ),
			'yatoon_use_ip_geo_phone_detect' => array( 'type' => 'checkbox' ),
			'yatoon_vagaro_api_key' => array( 'type' => 'secret' ),
			'yatoon_vagaro_business_id' => array( 'type' => 'text' ),
			'yatoon_vagaro_client_secret' => array( 'type' => 'secret' ),
			'yatoon_vagaro_region' => array( 'type' => 'text' ),
			'yatoon_vagaro_timezone' => array( 'type' => 'text' ),
			'yatoon_vagaro_verification_token' => array( 'type' => 'secret' ),
			'yatoon_venue_deposit_label' => array( 'type' => 'text' ),
			'yatoon_venue_kicker' => array( 'type' => 'text' ),
			'yatoon_venue_pay_later_label' => array( 'type' => 'text' ),
			'yatoon_verify_email_otp' => array( 'type' => 'checkbox' ),
			'yatoon_verify_sms_otp' => array( 'type' => 'checkbox' ),
			'yatoon_waitlist_auto_notify' => array( 'type' => 'checkbox' ),
			'yatoon_waitlist_claim_minutes' => array( 'type' => 'int', 'min' => 10, 'max' => 120 ),
			'yatoon_waitlist_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_waitlist_sms' => array( 'type' => 'checkbox' ),
			'yatoon_whatsapp_enabled' => array( 'type' => 'checkbox' ),
			'yatoon_whatsapp_label' => array( 'type' => 'text' ),
			'yatoon_whatsapp_number' => array( 'type' => 'text' ),
			'yatoon_whatsapp_prefill' => array( 'type' => 'text' ),
		);

		/**
		 * Filters the General settings registry.
		 *
		 * @param array $fields Option specs keyed by option name.
		 */
		return apply_filters( 'yatoon_general_settings_registry', $fields );
	}

	/**
	 * Save registered General options from a request.
	 *
	 * @param array  $request Raw request array (normally $_POST, slashed).
	 * @param string $mode    'ajax' leaves absent checkboxes untouched because
	 *                        the script posts unchecked boxes explicitly and
	 *                        partial saves (platform, theme) post a few keys;
	 *                        'form' treats an absent checkbox as unchecked.
	 * @return string[] Option names that were written.
	 */
	public static function save_general( array $request, $mode = 'ajax' ) {
		$saved = array();
		foreach ( self::general() as $key => $spec ) {
			$type = isset( $spec['type'] ) ? $spec['type'] : 'text';
			if ( 'custom' === $type ) {
				continue;
			}
			if ( ! array_key_exists( $key, $request ) ) {
				if ( 'form' === $mode && 'checkbox' === $type ) {
					update_option( $key, '0' );
					$saved[] = $key;
				}
				continue;
			}
			$value = self::sanitize( $key, wp_unslash( $request[ $key ] ), $spec );
			if ( null === $value ) {
				continue;
			}
			if ( '' === $value && ( 'secret' === $type || ! empty( $spec['keep_when_empty'] ) ) ) {
				// An empty password box means "keep the saved credential".
				continue;
			}
			if ( class_exists( 'YATOON_Crypto' ) && YATOON_Crypto::is_sensitive( $key ) ) {
				YATOON_Crypto::update_option( $key, $value );
			} else {
				update_option( $key, $value );
			}
			$saved[] = $key;
			if ( ! empty( $spec['mirror'] ) ) {
				foreach ( (array) $spec['mirror'] as $mirror ) {
					update_option( $mirror, $value );
				}
			}
		}

		// Legacy aliases read by older templates.
		foreach ( array( 'yatoon_business_phone' => 'sbs_business_phone', 'yatoon_business_address' => 'sbs_business_address', 'yatoon_business_website' => 'sbs_business_website' ) as $key => $alias ) {
			if ( in_array( $key, $saved, true ) ) {
				update_option( $alias, get_option( $key, '' ) );
			}
		}
		return $saved;
	}

	/**
	 * Sanitize one value according to its spec. Returns null to skip saving.
	 *
	 * @param string $key   Option name.
	 * @param mixed  $raw   Unslashed request value.
	 * @param array  $spec  Field spec.
	 * @return mixed
	 */
	public static function sanitize( $key, $raw, array $spec ) {
		$type = isset( $spec['type'] ) ? $spec['type'] : 'text';
		switch ( $type ) {
			case 'checkbox':
				return ( is_scalar( $raw ) && '' !== (string) $raw && '0' !== (string) $raw ) ? '1' : '';
			case 'list':
				$items   = is_array( $raw ) ? $raw : ( '' === (string) $raw ? array() : array( $raw ) );
				$allowed = isset( $spec['choices'] ) ? $spec['choices'] : array();
				$out     = array();
				foreach ( $items as $item ) {
					$item = sanitize_key( (string) $item );
					if ( $item && ( ! $allowed || in_array( $item, $allowed, true ) ) && ! in_array( $item, $out, true ) ) {
						$out[] = $item;
					}
				}
				return $out;
		}
		if ( is_array( $raw ) ) {
			return null;
		}
		$raw = (string) $raw;
		switch ( $type ) {
			case 'textarea':
				return sanitize_textarea_field( $raw );
			case 'color':
				$color = sanitize_hex_color( trim( $raw ) );
				return null === $color ? '' : $color;
			case 'int':
				$value = (int) round( (float) $raw );
				if ( isset( $spec['min'] ) ) {
					$value = max( (int) $spec['min'], $value );
				}
				if ( isset( $spec['max'] ) ) {
					$value = min( (int) $spec['max'], $value );
				}
				return (string) $value;
			case 'float':
				$value = (float) $raw;
				if ( isset( $spec['min'] ) ) {
					$value = max( (float) $spec['min'], $value );
				}
				if ( isset( $spec['max'] ) ) {
					$value = min( (float) $spec['max'], $value );
				}
				return $value;
			case 'enum':
				$value = sanitize_text_field( $raw );
				return in_array( $value, $spec['choices'], true ) ? $value : ( isset( $spec['default'] ) ? $spec['default'] : null );
			case 'currency':
				// ISO 4217 code; anything else keeps the saved currency.
				$value = strtoupper( trim( sanitize_text_field( $raw ) ) );
				return preg_match( '/^[A-Z]{3}$/', $value ) ? $value : null;
			case 'country':
				$value = strtoupper( sanitize_text_field( $raw ) );
				return preg_match( '/^[A-Z]{2}$/', $value ) ? $value : ( isset( $spec['default'] ) ? $spec['default'] : 'US' );
			case 'secret':
				return trim( sanitize_text_field( $raw ) );
			default:
				return sanitize_text_field( $raw );
		}
	}
}
