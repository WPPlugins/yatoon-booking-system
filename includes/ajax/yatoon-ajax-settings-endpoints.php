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

if ( ! function_exists( 'yatoon_staff_pin_is_weak' ) ) {
    /**
     * True for PINs that are trivial to guess: one repeated digit (0000), straight
     * runs up or down (1234, 654321), a short block repeated (1212, 123123) and a
     * handful of the most commonly chosen PINs.
     */
    function yatoon_staff_pin_is_weak( $pin ) {
        $pin = (string) $pin;
        if ( preg_match( '/^(\d)\1*$/', $pin ) ) {
            return true;
        }
        if ( false !== strpos( '01234567890', $pin ) || false !== strpos( '09876543210', $pin ) ) {
            return true;
        }
        if ( preg_match( '/^(\d{2,3})\1+$/', $pin ) ) {
            return true;
        }
        $common = array( '1004', '2000', '2580', '1122', '1313', '6969', '4200', '0852', '112233', '121212', '123321', '159753', '147258', '258369', '520520', '131313', '696969', '654321', '159357' );
        return in_array( $pin, $common, true );
    }
}

add_action('wp_ajax_yatoon_set_staff_pin', function () {
    check_ajax_referer('yatoon_set_staff_pin', 'nonce');
    if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
        wp_send_json_error(array('message' => __( 'Permission denied.', 'yatoon-booking-system' )));
    }

    global $wpdb;
    $staff_id = absint($_POST['staff_id'] ?? 0);
    $pin      = preg_replace('/\D/', '', sanitize_text_field( wp_unslash( $_POST['pin'] ?? '' ) ) );

    if (!$staff_id) {
        wp_send_json_error(array('message' => __( 'Invalid staff ID.', 'yatoon-booking-system' )));
    }

    // Verify staff exists
    $exists = yatoon_db_get_var($wpdb->prepare(
        "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE id = %d LIMIT 1", $staff_id
    )); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    if (!$exists) {
        wp_send_json_error(array('message' => __( 'Staff not found.', 'yatoon-booking-system' )));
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
    if ( yatoon_staff_pin_is_weak( $pin ) ) {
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
    if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
        wp_send_json_error(array('message' => __( 'Permission denied.', 'yatoon-booking-system' )));
    }

    $token = sanitize_text_field(wp_unslash($_POST['access_token'] ?? ''));
    $loc   = sanitize_text_field(wp_unslash($_POST['location_id']  ?? ''));
    $env   = sanitize_text_field(wp_unslash($_POST['environment']   ?? 'production'));
    $app   = sanitize_text_field(wp_unslash($_POST['application_id'] ?? ''));

    if ($app) {
        YATOON_Crypto::update_option('yatoon_square_application_id', $app);
    }
    if ($token) {
        YATOON_Crypto::update_option('yatoon_square_access_token', $token);
    }
    if ($loc) {
        update_option('yatoon_square_location_id',  $loc);
    }
    update_option('yatoon_square_environment', in_array($env, array('production','sandbox'), true) ? $env : 'production');

    wp_send_json_success(array('message' => __( 'Square API settings saved.', 'yatoon-booking-system' )));
});

// The old "save all settings" AJAX endpoint was removed in 4.8.3: no screen
// called it and it kept a third, outdated copy of the settings list. Settings >
// General now saves through YATOON_Settings_Registry.

// -- Restore default templates ------------------------------------------------
add_action('wp_ajax_yatoon_restore_default_templates', function () {
    check_ajax_referer('yatoon_restore_defaults', 'nonce');
    if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
        wp_send_json_error();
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
