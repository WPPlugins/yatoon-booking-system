<?php
/**
 * Settings write endpoints: staff PIN, Square API credentials, the main settings save, template reset.
 *
 * Moved out of class-yatoon-ajax.php in the 2026-09 maintainability pass. The code is
 * unchanged and still loads at exactly the same point in the request, because
 * the original file require_once's this one from where the code used to sit.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}


// -- Staff Portal PIN management ------------------------------------------------
/**
 * Save the salon-wide staff PIN length from the Staff editor.
 *
 * This is a global setting living inside a per-employee editor, so it is
 * saved on its own the moment it changes rather than riding along with the
 * employee record - cancelling the employee editor must not quietly leave a
 * changed PIN length behind, and saving an employee must not quietly change
 * one either.
 */
add_action('wp_ajax_yatoon_set_staff_pin_length', function () {
    check_ajax_referer('yatoon_set_staff_pin', 'nonce');
    if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
        wp_send_json_error(array('message' => __('Permission denied.', 'yatoon-booking-system')));
    }
    $length = absint($_POST['pin_length'] ?? 0);
    if (!in_array($length, array(4, 6), true)) {
        wp_send_json_error(array('message' => __('PIN length must be 4 or 6 digits.', 'yatoon-booking-system')));
    }
    update_option('yatoon_staff_pin_length', $length, false);
    wp_send_json_success(array('pin_length' => $length));
});

add_action('wp_ajax_yatoon_set_staff_pin', function () {
    check_ajax_referer('yatoon_set_staff_pin', 'nonce');
    if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) { wp_send_json_error(array('message' => __( 'Permission denied.', 'yatoon-booking-system' )));
    }

    global $wpdb;
    $staff_id = absint($_POST['staff_id'] ?? 0);
    $pin      = preg_replace('/\D/', '', sanitize_text_field( wp_unslash( $_POST['pin'] ?? '' ) ) );

    if (!$staff_id) { wp_send_json_error(array('message' => __( 'Invalid staff ID.', 'yatoon-booking-system' )));
    }

    // Verify staff exists
    $exists = yatoon_db_get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE id = %d LIMIT 1", $staff_id
    )); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    if (!$exists) { wp_send_json_error(array('message' => __( 'Staff not found.', 'yatoon-booking-system' )));
    }

    // 4.4.3: keep the O(1) login lookup column in step with the PIN.
    if (class_exists('YATOON_Staff_Portal')) {
        YATOON_Staff_Portal::ensure_pin_lookup_column();
    }

    if ($pin === '') {
        // Remove PIN
        yatoon_db_update($wpdb->prefix . 'yatoon_staff', array('portal_pin' => '', 'portal_pin_lookup' => ''), array('id' => $staff_id), array('%s', '%s'), array('%d')); // phpcs:ignore
        wp_send_json_success(array('message' => __('PIN removed.', 'yatoon-booking-system')));
    }

    // 4.4.3: default raised from 4 to 6 digits. The staff portal login asks
    // for a PIN and nothing else, so every PIN shares one namespace across the
    // whole salon -- with N staff, a random guess hits SOMEONE with
    // probability N/10^length. At 4 digits and 50 staff that is 1-in-200 per
    // attempt. 6 digits puts it back in a sane place.
    $pin_length = in_array( (int) get_option( 'yatoon_staff_pin_length', 6 ), array( 4, 6 ), true ) ? (int) get_option( 'yatoon_staff_pin_length', 6 ) : 6;
    if (strlen($pin) !== $pin_length) {
        wp_send_json_error(array('message' => sprintf(
            /* translators: %d: required number of PIN digits. */
            __('PIN must be %d digits.', 'yatoon-booking-system'),
            $pin_length
        ),));
    }

    // Reject trivially guessable PINs (0000, 1234, 111111, ...).
    if (preg_match('/^(\d)\1*$/', $pin) || strpos('01234567890', $pin) !== false || strpos('09876543210', $pin) !== false) {
        wp_send_json_error(array('message' => __('Please choose a less predictable PIN - no repeated or sequential digits.', 'yatoon-booking-system')));
    }

    $lookup = hash_hmac('sha256', $pin, wp_salt('auth'));

    // 4.4.3: reject PIN collisions. Login matches on PIN alone, so two staff
    // sharing a PIN meant whoever the query returned first silently won -- the
    // other person would log in as their colleague. That is an identity mix-up,
    // not just an inconvenience, so it has to be blocked at write time.
    $collision = yatoon_db_get_var($wpdb->prepare(
        "SELECT name FROM {$wpdb->prefix}yatoon_staff
          WHERE id <> %d AND portal_pin_lookup = %s AND portal_pin <> '' LIMIT 1",
        $staff_id,
        $lookup
    )); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    if ($collision) {
        wp_send_json_error(array('message' => __('That PIN is already used by another staff member. Please choose a different one.', 'yatoon-booking-system')));
    }

    $hashed = wp_hash_password($pin);
    yatoon_db_update($wpdb->prefix . 'yatoon_staff', array('portal_pin' => $hashed, 'portal_pin_lookup' => $lookup), array('id' => $staff_id), array('%s', '%s'), array('%d')); // phpcs:ignore
    wp_send_json_success(array('message' => __('PIN saved.', 'yatoon-booking-system')));
});

// -- Save Square API settings directly --------------------------------------
add_action('wp_ajax_yatoon_save_square_api_settings', function () {
    check_ajax_referer('yatoon_save_square_api', 'nonce');
    if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error(array('message' => __( 'Permission denied.', 'yatoon-booking-system' )));
    }

    $token = sanitize_text_field(wp_unslash($_POST['access_token'] ?? ''));
    $loc   = sanitize_text_field(wp_unslash($_POST['location_id']  ?? ''));
    $env   = sanitize_text_field(wp_unslash($_POST['environment']   ?? 'production'));

    if ($token) { YATOON_Crypto::update_option('yatoon_square_access_token', $token);
    }
    if ($loc) {   update_option('yatoon_square_location_id',  $loc);
    }
    update_option('yatoon_square_environment', in_array($env, array('production','sandbox'), true) ? $env : 'production');

    wp_send_json_success(array('message' => __( 'Square API settings saved.', 'yatoon-booking-system' )));
});

// -- Save ALL settings via AJAX ----------------------------------------------
// This bypasses options.php which can be blocked by Hostinger WAF
add_action('wp_ajax_yatoon_save_all_settings', function () {
    check_ajax_referer('yatoon_save_all_settings', 'nonce');
    if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
        wp_send_json_error(array('message' => __( 'Permission denied.', 'yatoon-booking-system' )));
    }

    // Per-tab field definitions - only save fields belonging to the current tab
    $tab_fields = array(
        'general' => array(
            'yatoon_active_platform', 'yatoon_booking_template', 'yatoon_show_advanced_menu', 'yatoon_test_booking_mode', 'yatoon_square_environment', 'sbs_square_environment',
            'yatoon_square_access_token', 'yatoon_square_location_id', 'yatoon_square_oauth_client_id', 'yatoon_square_oauth_sandbox_client_id', 'yatoon_square_oauth_client_secret',
            'yatoon_vagaro_api_key', 'yatoon_vagaro_client_secret', 'yatoon_vagaro_region', 'yatoon_vagaro_business_id', 'yatoon_vagaro_timezone',
            'yatoon_auto_sync_enabled', 'yatoon_sync_interval',
            'yatoon_booking_sync_enabled', 'yatoon_booking_sync_interval',
            'yatoon_phone_mode', 'yatoon_phone_preset_country',
            'yatoon_verify_email_otp', 'yatoon_verify_sms_otp', 'yatoon_otp_expiry_minutes',
            'yatoon_staff_pin_length', 'yatoon_staff_idle_lock_minutes',
            'yatoon_policy_enabled', 'yatoon_policy_require_ack',
            'yatoon_policy_title', 'yatoon_policy_text', 'yatoon_policy_ack_label',
            'yatoon_consent_enabled', 'yatoon_consent_title', 'yatoon_consent_text',
            'yatoon_consent_signature_label',
            'yatoon_waitlist_enabled', 'yatoon_waitlist_auto_notify', 'yatoon_waitlist_claim_minutes',
            'yatoon_multi_appointment', 'yatoon_max_guests_together',
            'yatoon_multi_location_enabled', 'yatoon_booking_immersive_mode',
            'yatoon_show_next_opening', 'yatoon_show_availability_source_note',
            'yatoon_availability_help_text', 'yatoon_latest_end_hour',
            'yatoon_show_success_next', 'yatoon_success_next_title',
            'yatoon_success_action_note', 'yatoon_success_followup_text',
            'yatoon_success_deposit_text', 'yatoon_success_pay_later_text',
            'yatoon_rebooking_nudge_text', 'yatoon_rebooking_nudge_btn',
            'yatoon_show_venue_hero', 'yatoon_venue_kicker',
            'yatoon_venue_deposit_label', 'yatoon_venue_pay_later_label',
            'yatoon_tip_enabled', 'yatoon_tip_label', 'yatoon_tip_presets',
            'yatoon_gift_card_enabled', 'yatoon_enable_coupons',
            'yatoon_show_portal_banner', 'yatoon_portal_banner_bg',
            'yatoon_portal_banner_text', 'yatoon_portal_banner_prompt',
            'yatoon_portal_url', 'yatoon_portal_label', 'yatoon_portal_new_tab',
            'yatoon_portal_login_title', 'yatoon_portal_login_subtitle',
            'yatoon_portal_login_brand', 'yatoon_portal_btn_label',
            'yatoon_portal_primary_color', 'yatoon_book_new_url',
            'yatoon_portal_signin_label', 'yatoon_portal_signin_bg',
            'yatoon_portal_signin_text', 'yatoon_portal_signin_panel_bg',
            'yatoon_portal_email_signin_label', 'yatoon_portal_sms_signin_label',
            'yatoon_show_ratings_on_cards', 'yatoon_public_rating_label',
            'yatoon_payment_request_url', 'yatoon_square_checkout_url',
            'yatoon_square_app_url', 'yatoon_square_checkout_note',
            'yatoon_square_payments_enabled', 'yatoon_square_application_id',
            'yatoon_square_payment_mode', 'yatoon_square_payment_methods',
            'yatoon_square_country_code',
            'yatoon_deposit_enabled',
            'yatoon_deposit_amount', 'yatoon_deposit_type',
            'yatoon_deposit_stripe_key', 'yatoon_deposit_stripe_secret',
            'yatoon_stripe_webhook_secret',
            'yatoon_deposit_gateway', 'yatoon_native_payment_mode', 'yatoon_paypal_environment',
            'yatoon_paypal_client_id', 'yatoon_paypal_client_secret',
            'yatoon_whatsapp_enabled', 'yatoon_whatsapp_number',
            'yatoon_whatsapp_prefill', 'yatoon_whatsapp_label',
            'yatoon_text_us_enabled', 'yatoon_textus_bg_color', 'yatoon_textus_text_color',
            'yatoon_pwa_enabled', 'yatoon_banner_bg_color',
            'yatoon_banner_btn_color', 'yatoon_banner_text_color',
            'yatoon_contact_phone', 'yatoon_contact_email',
            'yatoon_business_address', 'yatoon_business_phone', 'yatoon_business_website',
        ),
        'hours' => array(
            'sbs_header_offset', 'sbs_slot_interval', 'yatoon_header_offset', 'yatoon_slot_interval',
            'yatoon_booking_immersive_mode', 'yatoon_latest_end_hour',
            'yatoon_max_guests_together', 'yatoon_multi_appointment',
        ),
        'email' => array(
            'yatoon_send_confirmation_email', 'yatoon_email_notify_admin',
            'yatoon_email_subject', 'yatoon_email_template', 'yatoon_email_template_style',
            'yatoon_manage_booking_page_id', 'yatoon_staff_portal_page_id', 'yatoon_manage_token_days',
            'yatoon_manage_min_hours_before', 'yatoon_manage_allow_reschedule',
            'yatoon_manage_notify_admin_cancel', 'yatoon_manage_notify_admin_reschedule',
            'yatoon_reminder_enabled', 'yatoon_reminder_hours_before',
            'yatoon_reminder_subject', 'yatoon_reminder_template',
            'yatoon_review_enabled', 'yatoon_review_hours_after',
            'yatoon_review_subject', 'yatoon_review_template', 'yatoon_review_google_link',
            'yatoon_cancel_subject', 'yatoon_cancel_template',
            'yatoon_reschedule_subject', 'yatoon_reschedule_template',
            'yatoon_no_show_followup_enabled', 'yatoon_no_show_followup_hours_after',
            'yatoon_no_show_followup_subject', 'yatoon_no_show_followup_template',
        ),
        'sms' => array(
            'yatoon_twilio_enabled', 'yatoon_twilio_account_sid', 'yatoon_twilio_auth_token',
            'yatoon_twilio_from_number', 'yatoon_twilio_admin_number',
            'yatoon_twilio_customer_sms', 'yatoon_twilio_customer_template',
            'yatoon_twilio_admin_sms', 'yatoon_twilio_admin_template',
            'yatoon_twilio_reminder_sms', 'yatoon_twilio_reminder_template',
            'yatoon_twilio_logs',
            'yatoon_whatsapp_cloud_enabled', 'yatoon_whatsapp_phone_number_id',
            'yatoon_whatsapp_access_token', 'yatoon_whatsapp_api_version',
            'yatoon_whatsapp_language', 'yatoon_whatsapp_customer_confirmation',
            'yatoon_whatsapp_confirmation_template', 'yatoon_whatsapp_admin_alert',
            'yatoon_whatsapp_admin_number', 'yatoon_whatsapp_admin_template',
            'yatoon_whatsapp_reminder_enabled', 'yatoon_whatsapp_reminder_template',
            'yatoon_whatsapp_customer_updates', 'yatoon_whatsapp_cancel_template',
            'yatoon_whatsapp_reschedule_template', 'yatoon_whatsapp_test_template',
        ),
        'calendar' => array(
            'yatoon_google_cal_enabled', 'yatoon_google_cal_calendar_id',
            'yatoon_google_cal_client_id', 'yatoon_google_cal_client_secret',
            'yatoon_google_cal_refresh_token', 'yatoon_google_cal_send_invites',
        ),
        'colors' => array(
            'yatoon_business_name', 'yatoon_business_logo', 'yatoon_business_logo_id',
            'sbs_business_logo', 'sbs_business_logo_id',
            'yatoon_primary_color', 'yatoon_secondary_color', 'yatoon_body_text_color',
            'yatoon_price_color', 'yatoon_button_radius', 'yatoon_card_radius',
            'yatoon_font_family', 'sbs_button_radius', 'sbs_card_radius', 'sbs_font_family',
            'sbs_readmore_color', 'sbs_heading_font', 'sbs_heading_color',
            'sbs_heading_size', 'sbs_main_title_size', 'yatoon_cat_tab_size', 'sbs_cat_tab_size',
        ),
    );

    // Get current tab from POST
    $active_tab = sanitize_key( $_POST['active_tab'] ?? 'general' );
    // Use tab-specific fields if available, otherwise use all allowed fields
    $tab_allowed = isset( $tab_fields[ $active_tab ] ) ? $tab_fields[ $active_tab ] : null;

    // All allowed option keys - complete list from settings.php
    $allowed = array(
        // Square / Platform
        'yatoon_active_platform', 'yatoon_booking_template', 'yatoon_show_advanced_menu', 'yatoon_test_booking_mode', 'yatoon_square_environment', 'sbs_square_environment',
        'yatoon_square_access_token', 'yatoon_square_location_id', 'yatoon_square_oauth_client_id', 'yatoon_square_oauth_sandbox_client_id', 'yatoon_square_oauth_client_secret',
        'yatoon_vagaro_api_key', 'yatoon_vagaro_client_secret', 'yatoon_vagaro_region', 'yatoon_vagaro_business_id', 'yatoon_vagaro_timezone',
        // Sync
        'yatoon_auto_sync_enabled', 'yatoon_sync_interval',
        'yatoon_booking_sync_enabled', 'yatoon_booking_sync_interval',
        // Email
        'yatoon_send_confirmation_email', 'yatoon_email_notify_admin',
        'yatoon_email_subject', 'yatoon_email_template', 'yatoon_email_template_style',
        // Manage booking
        'yatoon_manage_booking_page_id', 'yatoon_staff_portal_page_id', 'yatoon_manage_token_days',
        'yatoon_manage_min_hours_before', 'yatoon_manage_allow_reschedule',
        'yatoon_manage_notify_admin_cancel', 'yatoon_manage_notify_admin_reschedule',
        // Reminder / Review
        'yatoon_reminder_enabled', 'yatoon_reminder_hours_before',
        'yatoon_reminder_subject', 'yatoon_reminder_template',
        'yatoon_review_enabled', 'yatoon_review_hours_after',
        'yatoon_review_subject', 'yatoon_review_template', 'yatoon_review_google_link',
        // No-show followup
        'yatoon_no_show_followup_enabled', 'yatoon_no_show_followup_hours_after',
        'yatoon_no_show_followup_subject', 'yatoon_no_show_followup_template',
        // Cancel / Reschedule emails
        'yatoon_cancel_subject', 'yatoon_cancel_template',
        'yatoon_reschedule_subject', 'yatoon_reschedule_template',
        // Business info
        'yatoon_business_name', 'yatoon_contact_phone', 'yatoon_contact_email',
        'yatoon_business_address', 'yatoon_business_phone', 'yatoon_business_website',
        'yatoon_business_logo', 'yatoon_business_logo_id',
        'sbs_business_address', 'sbs_business_logo', 'sbs_business_logo_id',
        'sbs_business_phone', 'sbs_business_website',
        // Brand & Colors
        'yatoon_primary_color', 'yatoon_secondary_color', 'yatoon_body_text_color',
        'yatoon_price_color', 'yatoon_portal_primary_color', 'yatoon_banner_bg_color',
        'yatoon_banner_btn_color', 'yatoon_banner_text_color',
        'yatoon_textus_bg_color', 'yatoon_textus_text_color',
        'yatoon_button_radius', 'yatoon_card_radius', 'yatoon_font_family',
        'yatoon_header_offset', 'yatoon_slot_interval',
        'sbs_button_radius', 'sbs_card_radius', 'sbs_font_family',
        'sbs_readmore_color', 'sbs_heading_font', 'sbs_heading_color',
        'sbs_heading_size', 'sbs_main_title_size', 'yatoon_cat_tab_size', 'sbs_cat_tab_size',
        'sbs_header_offset', 'sbs_slot_interval',
        // Checkout options
        'yatoon_tip_enabled', 'yatoon_tip_label', 'yatoon_tip_presets',
        'yatoon_gift_card_enabled', 'yatoon_enable_coupons',
        // Phone / OTP
        'yatoon_phone_mode', 'yatoon_phone_preset_country',
        'yatoon_verify_email_otp', 'yatoon_verify_sms_otp', 'yatoon_otp_expiry_minutes',
        // Staff portal security
        'yatoon_staff_pin_length', 'yatoon_staff_idle_lock_minutes',
        // Policy / Consent
        'yatoon_policy_enabled', 'yatoon_policy_require_ack',
        'yatoon_policy_title', 'yatoon_policy_text', 'yatoon_policy_ack_label',
        'yatoon_consent_enabled', 'yatoon_consent_title', 'yatoon_consent_text',
        'yatoon_consent_signature_label',
        // Waitlist
        'yatoon_waitlist_enabled', 'yatoon_waitlist_auto_notify', 'yatoon_waitlist_claim_minutes',
        // Booking options
        'yatoon_multi_appointment', 'yatoon_max_guests_together',
        'yatoon_multi_location_enabled', 'yatoon_booking_immersive_mode',
        'yatoon_show_next_opening', 'yatoon_show_availability_source_note',
        'yatoon_availability_help_text', 'yatoon_slot_interval',
        'yatoon_latest_end_hour',
        // Success page
        'yatoon_show_success_next', 'yatoon_success_next_title',
        'yatoon_success_action_note', 'yatoon_success_followup_text',
        'yatoon_success_deposit_text', 'yatoon_success_pay_later_text',
        'yatoon_rebooking_nudge_text', 'yatoon_rebooking_nudge_btn',
        // Portal
        'yatoon_portal_url', 'yatoon_portal_label', 'yatoon_portal_new_tab',
        'yatoon_portal_login_title', 'yatoon_portal_login_subtitle',
        'yatoon_portal_login_brand', 'yatoon_portal_btn_label',
        'yatoon_show_portal_banner', 'yatoon_portal_banner_bg',
        'yatoon_portal_banner_text', 'yatoon_portal_banner_prompt',
        'yatoon_portal_signin_label', 'yatoon_portal_signin_bg',
        'yatoon_portal_signin_text', 'yatoon_portal_signin_panel_bg',
        'yatoon_portal_email_signin_label', 'yatoon_portal_sms_signin_label',
        'yatoon_book_new_url',
        // Venue / Hero
        'yatoon_show_venue_hero', 'yatoon_venue_kicker',
        'yatoon_venue_deposit_label', 'yatoon_venue_pay_later_label',
        // Reviews
        'yatoon_show_ratings_on_cards', 'yatoon_public_rating_label',
        // Deposit gateways
        'yatoon_deposit_enabled', 'yatoon_deposit_amount', 'yatoon_deposit_type',
        'yatoon_deposit_stripe_key', 'yatoon_deposit_stripe_secret',
        'yatoon_stripe_webhook_secret', 'yatoon_payment_request_url',
        'yatoon_deposit_gateway', 'yatoon_native_payment_mode', 'yatoon_paypal_environment',
        'yatoon_paypal_client_id', 'yatoon_paypal_client_secret',
        'yatoon_square_checkout_url', 'yatoon_square_app_url',
        'yatoon_square_checkout_note',
        'yatoon_square_payments_enabled', 'yatoon_square_application_id',
        'yatoon_square_payment_mode', 'yatoon_square_payment_methods',
        'yatoon_square_country_code',
        // WhatsApp / Text Us
        'yatoon_whatsapp_enabled', 'yatoon_whatsapp_number', 'yatoon_whatsapp_prefill',
        'yatoon_whatsapp_label', 'yatoon_text_us_enabled',
        // Google Calendar
        'yatoon_google_cal_enabled', 'yatoon_google_cal_calendar_id',
        'yatoon_google_cal_client_id', 'yatoon_google_cal_client_secret',
        'yatoon_google_cal_refresh_token', 'yatoon_google_cal_send_invites',
        // Twilio / SMS
        'yatoon_twilio_enabled', 'yatoon_twilio_account_sid', 'yatoon_twilio_auth_token',
        'yatoon_twilio_from_number', 'yatoon_twilio_admin_number',
        'yatoon_twilio_customer_sms', 'yatoon_twilio_customer_template',
        'yatoon_twilio_admin_sms', 'yatoon_twilio_admin_template',
        'yatoon_twilio_reminder_sms', 'yatoon_twilio_reminder_template',
        'yatoon_twilio_logs',
        // Meta WhatsApp Cloud API
        'yatoon_whatsapp_cloud_enabled', 'yatoon_whatsapp_phone_number_id',
        'yatoon_whatsapp_access_token', 'yatoon_whatsapp_api_version',
        'yatoon_whatsapp_language', 'yatoon_whatsapp_customer_confirmation',
        'yatoon_whatsapp_confirmation_template', 'yatoon_whatsapp_admin_alert',
        'yatoon_whatsapp_admin_number', 'yatoon_whatsapp_admin_template',
        'yatoon_whatsapp_reminder_enabled', 'yatoon_whatsapp_reminder_template',
        'yatoon_whatsapp_customer_updates', 'yatoon_whatsapp_cancel_template',
        'yatoon_whatsapp_reschedule_template', 'yatoon_whatsapp_test_template',
        'yatoon_whatsapp_logs',
        // PWA
        'yatoon_pwa_enabled',
    );

    // Keys that should be deleted (not saved as empty) so defaults kick in
    $template_keys = array(
        'yatoon_email_template', 'yatoon_email_subject',
        'yatoon_reminder_template', 'yatoon_reminder_subject',
        'yatoon_review_template', 'yatoon_review_subject',
        'yatoon_cancel_template', 'yatoon_cancel_subject',
        'yatoon_reschedule_template', 'yatoon_reschedule_subject',
        'yatoon_no_show_followup_template', 'yatoon_no_show_followup_subject',
        'yatoon_policy_text', 'yatoon_policy_title', 'yatoon_policy_ack_label',
        'yatoon_consent_text', 'yatoon_consent_title', 'yatoon_consent_signature_label',
        'yatoon_twilio_customer_template', 'yatoon_twilio_admin_template',
        'yatoon_twilio_reminder_template',
        'yatoon_whatsapp_confirmation_template', 'yatoon_whatsapp_admin_template',
        'yatoon_whatsapp_reminder_template', 'yatoon_whatsapp_cancel_template',
        'yatoon_whatsapp_reschedule_template', 'yatoon_whatsapp_test_template',
        'yatoon_success_next_title', 'yatoon_success_pay_later_text',
        'yatoon_success_deposit_text', 'yatoon_success_followup_text',
        'yatoon_success_action_note', 'yatoon_rebooking_nudge_text',
        'yatoon_rebooking_nudge_btn', 'yatoon_venue_kicker',
        'yatoon_venue_pay_later_label', 'yatoon_venue_deposit_label',
        'yatoon_tip_label', 'yatoon_whatsapp_label', 'yatoon_whatsapp_prefill',
        'yatoon_portal_login_title', 'yatoon_portal_login_subtitle',
        'yatoon_portal_btn_label', 'yatoon_portal_banner_text', 'yatoon_portal_signin_label',
        'yatoon_portal_email_signin_label', 'yatoon_portal_sms_signin_label',
    );

    // Fields that should NEVER be overwritten with empty (passwords, secrets, tokens, platform settings)
    $protected_keys = array(
        // Platform selection - only present in General tab
        'yatoon_active_platform', 'yatoon_booking_template', 'yatoon_show_advanced_menu', 'yatoon_test_booking_mode', 'yatoon_square_environment', 'sbs_square_environment',
        // API credentials
        'yatoon_square_access_token', 'yatoon_square_location_id', 'yatoon_square_oauth_client_id', 'yatoon_square_oauth_sandbox_client_id', 'yatoon_square_oauth_client_secret',
        'yatoon_vagaro_api_key', 'yatoon_vagaro_client_secret', 'yatoon_vagaro_region', 'yatoon_vagaro_business_id', 'yatoon_vagaro_timezone',
        // Payment
        'yatoon_deposit_stripe_key', 'yatoon_deposit_stripe_secret',
        'yatoon_stripe_webhook_secret',
        'yatoon_paypal_client_id', 'yatoon_paypal_client_secret',
        'yatoon_square_application_id',
        // SMS
        'yatoon_twilio_account_sid', 'yatoon_twilio_auth_token',
        'yatoon_twilio_from_number', 'yatoon_twilio_admin_number',
        // WhatsApp
        'yatoon_whatsapp_phone_number_id', 'yatoon_whatsapp_access_token',
        'yatoon_whatsapp_admin_number',
        // Google Calendar
        'yatoon_google_cal_client_id', 'yatoon_google_cal_client_secret',
        'yatoon_google_cal_refresh_token', 'yatoon_google_cal_calendar_id',
        // Sync settings
        'yatoon_booking_sync_interval', 'yatoon_sync_interval',
        // Business identity
        'yatoon_business_logo', 'yatoon_business_logo_id',
        'sbs_business_logo', 'sbs_business_logo_id',
    );

    $saved = 0;
    foreach ($allowed as $key) {
        // Skip fields not belonging to current tab
        if ( $tab_allowed !== null && ! in_array( $key, $tab_allowed, true ) ) {
            continue;
        }
        if (isset($_POST[ $key ])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $raw = wp_unslash($_POST[ $key ]);
            if (is_array($raw)) {
                $val = array_values(array_filter(array_map('sanitize_key', $raw)));
            } else {
                $val = sanitize_textarea_field($raw);
            }
            if ($key === 'yatoon_staff_pin_length') {
                $val = in_array((int) $val, array(4, 6), true) ? (string) (int) $val : '4';
            }
            if ( $key === 'yatoon_native_payment_mode' ) {
                $val = in_array( sanitize_key( $val ), array( 'deposit', 'full' ), true ) ? sanitize_key( $val ) : 'deposit';
            }

            // Never overwrite protected keys with empty value
            if ($val === '' && in_array($key, $protected_keys, true)) {
                continue; // skip - keep existing value
            }
            // For template/text fields: if empty, delete option so defaults are used
            if ($val === '' && in_array($key, $template_keys, true)) {
                delete_option($key);
            } elseif ( YATOON_Crypto::is_sensitive( $key ) ) {
                YATOON_Crypto::update_option($key, $val);
            } elseif ( function_exists( 'yatoon_option_wants_autoload' )
                && ! yatoon_option_wants_autoload( $key, is_array( $val ) ? null : strlen( (string) $val ) ) ) {
                // 4.6.2: autoload is now decided by yatoon_option_wants_autoload()
                // (class-yatoon-activator.php), the same predicate the upgrade
                // migration uses, instead of by membership in $template_keys.
                //
                // What was wrong: $template_keys exists to answer "delete this
                // when it is submitted empty so the built-in default comes
                // back", and it is full of short front-end copy -
                // yatoon_tip_label, yatoon_venue_kicker, yatoon_portal_btn_label,
                // yatoon_success_next_title and ~30 more. Reusing that list to
                // decide autoload pulled all of them out of alloptions, so a
                // booking page that reads dozens of these labels paid one extra
                // SELECT per label. That is slower than never having demoted
                // anything. $template_keys is left untouched for its original
                // delete-when-empty job above.
                update_option( $key, $val, false );
            } else {
                update_option($key, $val);
            }
            $saved++;
        } else {
            // Unchecked checkboxes - only clear if it's a known checkbox key
            $checkboxes = array(
                'yatoon_send_confirmation_email', 'yatoon_email_notify_admin',
                'yatoon_reminder_enabled', 'yatoon_review_enabled',
                'yatoon_tip_enabled', 'yatoon_gift_card_enabled', 'yatoon_enable_coupons',
                'yatoon_multi_location_enabled', 'yatoon_auto_sync_enabled',
                'yatoon_booking_sync_enabled', 'yatoon_pwa_enabled', 'yatoon_show_advanced_menu', 'yatoon_test_booking_mode',
                'yatoon_whatsapp_enabled', 'yatoon_text_us_enabled',
                'yatoon_deposit_enabled', 'yatoon_square_payments_enabled', 'yatoon_no_show_followup_enabled',
                'yatoon_google_cal_enabled', 'yatoon_google_cal_send_invites',
                'yatoon_manage_allow_reschedule', 'yatoon_manage_notify_admin_cancel',
                'yatoon_manage_notify_admin_reschedule',
                'yatoon_verify_email_otp', 'yatoon_verify_sms_otp',
                'yatoon_policy_enabled', 'yatoon_policy_require_ack',
                'yatoon_consent_enabled', 'yatoon_waitlist_enabled',
                'yatoon_waitlist_auto_notify', 'yatoon_waitlist_claim_minutes', 'yatoon_multi_appointment',
                'yatoon_show_next_opening', 'yatoon_show_availability_source_note',
                'yatoon_show_success_next', 'yatoon_show_venue_hero',
                'yatoon_show_portal_banner', 'yatoon_portal_new_tab',
                'yatoon_show_ratings_on_cards', 'yatoon_booking_immersive_mode',
                'yatoon_twilio_enabled', 'yatoon_twilio_customer_sms',
                'yatoon_twilio_admin_sms', 'yatoon_twilio_reminder_sms', 'yatoon_twilio_logs',
                'yatoon_whatsapp_cloud_enabled', 'yatoon_whatsapp_customer_confirmation',
                'yatoon_whatsapp_admin_alert', 'yatoon_whatsapp_reminder_enabled',
                'yatoon_whatsapp_customer_updates',
            );
            if (in_array($key, $checkboxes, true)) {
                update_option($key, '0');
            }
        }
    }

    // Reschedule booking sync if interval changed
    if (class_exists('YATOON_Cron')) {
        YATOON_Cron::maybe_reschedule_booking_sync();
    }

    wp_send_json_success(array('message' => __( 'Settings saved.', 'yatoon-booking-system' ), 'count' => $saved));
});

// -- Restore default templates ------------------------------------------------
add_action('wp_ajax_yatoon_restore_default_templates', function () {
    check_ajax_referer('yatoon_restore_defaults', 'nonce');
    if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error();
    }

    // Delete template/text options so get_option() falls back to built-in defaults
    $reset_keys = array(
        // Email templates
        'yatoon_email_template', 'yatoon_email_subject',
        'yatoon_reminder_template', 'yatoon_reminder_subject',
        'yatoon_review_template', 'yatoon_review_subject',
        'yatoon_cancel_template', 'yatoon_cancel_subject',
        'yatoon_reschedule_template', 'yatoon_reschedule_subject',
        'yatoon_no_show_followup_template', 'yatoon_no_show_followup_subject',
        // Policy / Consent
        'yatoon_policy_text', 'yatoon_policy_title', 'yatoon_policy_ack_label',
        'yatoon_consent_text', 'yatoon_consent_title', 'yatoon_consent_signature_label',
        // SMS templates
        'yatoon_twilio_customer_template', 'yatoon_twilio_admin_template',
        'yatoon_twilio_reminder_template',
        // WhatsApp templates
        'yatoon_whatsapp_confirmation_template', 'yatoon_whatsapp_admin_template',
        'yatoon_whatsapp_reminder_template', 'yatoon_whatsapp_cancel_template',
        'yatoon_whatsapp_reschedule_template', 'yatoon_whatsapp_test_template',
        // Success page text fields (have defaults in get_option second arg)
        'yatoon_success_next_title', 'yatoon_success_pay_later_text',
        'yatoon_success_deposit_text', 'yatoon_success_followup_text',
        'yatoon_success_action_note', 'yatoon_rebooking_nudge_text',
        'yatoon_rebooking_nudge_btn', 'yatoon_availability_help_text',
        // Venue labels
        'yatoon_venue_kicker', 'yatoon_venue_pay_later_label', 'yatoon_venue_deposit_label',
        // Portal labels
        'yatoon_portal_login_title', 'yatoon_portal_login_subtitle',
        'yatoon_portal_btn_label', 'yatoon_portal_banner_text', 'yatoon_portal_banner_prompt',
        'yatoon_portal_signin_label', 'yatoon_portal_signin_bg', 'yatoon_portal_signin_text', 'yatoon_portal_signin_panel_bg',
        'yatoon_portal_email_signin_label', 'yatoon_portal_sms_signin_label',
        // Tip
        'yatoon_tip_label', 'yatoon_tip_presets',
        // WhatsApp
        'yatoon_whatsapp_label', 'yatoon_whatsapp_prefill',
    );
    foreach ($reset_keys as $key) {
        delete_option($key);
    }
    wp_send_json_success(array('message' => __( 'Default templates restored. Reload the page to see them.', 'yatoon-booking-system' )));
});
