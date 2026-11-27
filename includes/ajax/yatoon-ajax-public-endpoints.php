<?php
/**
 * Public (nopriv) endpoints: OTP send/verify and the next-openings widget.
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


/**
 * AJAX: Send OTP (email or SMS) for booking verification
 */
add_action('wp_ajax_yatoon_send_otp',        'yatoon_send_otp_handler');
add_action('wp_ajax_nopriv_yatoon_send_otp', 'yatoon_send_otp_handler');
if ( ! function_exists( 'yatoon_public_rate_limit' ) ) {
    function yatoon_public_rate_limit( $scope, $limit = 5, $minutes = 10, $contact = '' ) {
        YATOON_Request_Guard::enforce( $scope, $limit, $minutes, $contact );
    }
}

function yatoon_send_otp_handler() {
    check_ajax_referer('yatoon_frontend_nonce', 'nonce');

    $channel = isset($_POST['channel']) ? sanitize_text_field(wp_unslash($_POST['channel'])) : 'email';
    $email   = isset($_POST['email'])   ? sanitize_email(wp_unslash($_POST['email']))           : '';
    $phone   = isset($_POST['phone'])   ? sanitize_text_field(wp_unslash($_POST['phone']))       : '';
    $name    = isset($_POST['name'])    ? sanitize_text_field(wp_unslash($_POST['name']))        : '';
    if ( ! in_array( $channel, array( 'email', 'sms' ), true ) ) {
        wp_send_json_error( array( 'message' => __( 'Invalid verification channel.', 'yatoon-booking-system' ) ) );
    }
    // 4.9.0: no text codes unless SMS verification is actually required (Local mode); this keeps
    // an open endpoint from sending Twilio messages the salon pays for on Square or Vagaro sites.
    if ( 'sms' === $channel && ! YATOON_Phone::sms_otp_required() ) {
        wp_send_json_error( array( 'message' => __( 'Text-message verification is not available.', 'yatoon-booking-system' ) ) );
    }
    // A per-contact bucket alone can be reset by rotating phone/email values.
    yatoon_public_rate_limit( 'otp_send_ip', 12, 15 );
    yatoon_public_rate_limit( 'otp_send', 3, 15, $email ?: $phone );

    if ($channel === 'email' && empty($email)) {
        // sanitize_email() returns '' for a malformed address; say so instead of "required".
        $raw_email = isset($_POST['email']) ? trim( sanitize_text_field( wp_unslash( $_POST['email'] ) ) ) : '';
        wp_send_json_error(array('message' => '' !== $raw_email
            ? __('Please enter a valid email address.', 'yatoon-booking-system')
            : __('Email address is required to send OTP.', 'yatoon-booking-system')));
    }
    if ($channel === 'sms' && empty($phone)) {
        wp_send_json_error(array('message' => __('Phone number is required to send OTP.', 'yatoon-booking-system')));
    }
    // 4.9.0: check the format before spending a message on it.
    $contact_error = 'sms' === $channel
        ? YATOON_Phone::error( $phone, get_option( 'yatoon_phone_mode', 'us_only' ), true )
        : YATOON_Phone::email_error( $email );
    if ( $contact_error ) {
        wp_send_json_error( array( 'message' => $contact_error ) );
    }

    // SECURITY (4.4.3): SMS costs the site owner real money on every send, and
    // the per-contact limit above does nothing against an attacker who simply
    // supplies a different phone number each time -- the classic "SMS pumping"
    // toll-fraud pattern, where the attacker earns a share of the termination
    // fees the salon pays. Cap total outbound verification SMS per hour so the
    // worst case is a bounded bill instead of an open tap.
    if ($channel === 'sms') {
        $sms_cap = (int) apply_filters('yatoon_otp_sms_hourly_cap', 60);
        if ($sms_cap > 0) {
            $cap_key = 'yatoon_otp_sms_hourly';
            $sent_this_hour = YATOON_Request_Guard::consume_counter($cap_key, HOUR_IN_SECONDS);
            if ($sent_this_hour > $sms_cap) {
                yatoon_safe_log(sprintf( /* translators: %d: monthly SMS limit. */ __( 'Yatoon: hourly verification-SMS cap (%d) reached; further SMS suppressed.', 'yatoon-booking-system' ), $sms_cap));
                wp_send_json_error(array('message' => __('SMS verification is temporarily unavailable. Please choose email verification instead.', 'yatoon-booking-system')));
            }
        }
    }

    // Generate 6-digit OTP
    $otp     = str_pad((string) wp_rand(0, 999999), 6, '0', STR_PAD_LEFT);
    $expiry  = max( 1, min( 30, intval(get_option('yatoon_otp_expiry_minutes', 10)) ) );
    $expires = time() + ( $expiry * 60 );
    $key     = md5($channel . $email . $phone);

    // Store transiently (per-channel, per-contact)
    set_transient('yatoon_otp_' . $key, array(
        'otp_hash' => hash( 'sha256', $otp ),
        'expires'  => $expires,
        'attempts' => 0,
    ), $expiry * 60 + 30);

    $biz = get_option('yatoon_business_name', get_bloginfo('name'));

    if ($channel === 'email') {
        $subject = sprintf(
            /* translators: %s: Business name. */
            __('Your booking code for %s', 'yatoon-booking-system'),
            $biz
        );
        $body    = sprintf(
            /* translators: 1: Customer name, 2: Verification code, 3: Expiry in minutes, 4: Business name. */
            __('Hi %1$s,

Your verification code is: %2$s

This code expires in %3$d minutes.

%4$s', 'yatoon-booking-system'),
            $name ?: __('there', 'yatoon-booking-system'), $otp, $expiry, $biz
        );
        $sent = wp_mail($email, $subject, $body);
        if (!$sent) {
            wp_send_json_error(array('message' => __('Failed to send verification email. Please try again.', 'yatoon-booking-system')));
        }
        wp_send_json_success(array('message' => sprintf(
            /* translators: %s: Customer email address. */
            __('A 6-digit code was sent to %s', 'yatoon-booking-system'),
            $email
        ),));
    } else {
        // SMS via Twilio. The REST call lives in the Pro-only YATOON_Twilio
        // class; the Free package ships a no-op stub, so Free never contacts
        // Twilio.
        if (!class_exists('YATOON_Twilio') || !method_exists('YATOON_Twilio', 'is_enabled') || !YATOON_Twilio::is_enabled()) {
            wp_send_json_error(array('message' => __('SMS verification requires Twilio to be configured in Settings -> SMS.', 'yatoon-booking-system')));
        }
        $msg    = sprintf(
            /* translators: 1: Business name, 2: Verification code, 3: Expiry in minutes. */
            __('Your %1$s booking code: %2$s (expires in %3$d min)', 'yatoon-booking-system'),
            $biz,
            $otp,
            $expiry
        );
        if (!YATOON_Twilio::send($phone, $msg)) {
            wp_send_json_error(array('message' => __('Failed to send SMS. Please check Twilio settings.', 'yatoon-booking-system')));
        }
        wp_send_json_success(array('message' => sprintf(
            /* translators: %s: Customer phone number. */
            __('A 6-digit code was sent via SMS to %s', 'yatoon-booking-system'),
            $phone
        ),));
    }
}

/**
 * AJAX: Verify OTP entered by customer
 */
add_action('wp_ajax_yatoon_verify_otp',        'yatoon_verify_otp_handler');
add_action('wp_ajax_nopriv_yatoon_verify_otp', 'yatoon_verify_otp_handler');
function yatoon_verify_otp_handler() {
    check_ajax_referer('yatoon_frontend_nonce', 'nonce');

    $channel  = isset($_POST['channel']) ? sanitize_text_field(wp_unslash($_POST['channel'])) : 'email';
    $email    = isset($_POST['email'])   ? sanitize_email(wp_unslash($_POST['email']))         : '';
    $phone    = isset($_POST['phone'])   ? sanitize_text_field(wp_unslash($_POST['phone']))     : '';
    $code     = isset($_POST['code'])    ? sanitize_text_field(wp_unslash($_POST['code']))      : '';
    if ( ! in_array( $channel, array( 'email', 'sms' ), true ) ) {
        wp_send_json_error( array( 'message' => __( 'Invalid verification channel.', 'yatoon-booking-system' ) ) );
    }
    // A per-contact bucket alone can be reset by rotating phone/email values.
    yatoon_public_rate_limit( 'otp_verify_ip', 30, 15 );
    yatoon_public_rate_limit( 'otp_verify', 8, 15, $email ?: $phone );

    $key      = md5($channel . $email . $phone);
    $stored   = get_transient('yatoon_otp_' . $key);

    if (!$stored || !is_array($stored)) {
        wp_send_json_error(array('message' => __('Verification code expired or not found. Please request a new code.', 'yatoon-booking-system')));
    }
    if (time() > $stored['expires']) {
        delete_transient('yatoon_otp_' . $key);
        wp_send_json_error(array('message' => __('Verification code has expired. Please request a new one.', 'yatoon-booking-system')));
    }
    $expected_hash = isset( $stored['otp_hash'] ) ? (string) $stored['otp_hash'] : hash( 'sha256', (string) ( $stored['otp'] ?? '' ) );
    if ( ! hash_equals( $expected_hash, hash( 'sha256', $code ) ) ) {
        $stored['attempts'] = absint( $stored['attempts'] ?? 0 ) + 1;
        if ( $stored['attempts'] >= 5 ) {
            delete_transient('yatoon_otp_' . $key);
            wp_send_json_error(array('message' => __('Too many incorrect attempts. Please request a new code.', 'yatoon-booking-system')));
        }
        set_transient('yatoon_otp_' . $key, $stored, max( 1, (int) $stored['expires'] - time() ) );
        wp_send_json_error(array('message' => __('Incorrect code. Please try again.', 'yatoon-booking-system')));
    }
    delete_transient('yatoon_otp_' . $key);

    // OTP is correct.
    //
    // SECURITY (4.4.3): the verified marker used to be
    // md5( channel + email + phone + 'verified' ) -- a value anyone who knew
    // the customer's email or phone number could compute, stored in a
    // site-wide transient for an hour. Whoever went first unlocked the
    // "verified" state for everybody: a second party submitting the same
    // contact details sailed straight past verification without ever
    // receiving a code.
    //
    // The receipt is now an unguessable random token. The contact details it
    // was issued for are stored ALONGSIDE it (not derived from it), so the
    // booking endpoint can still confirm the verified identity matches the
    // one being booked, but only the browser that actually received the code
    // holds the token.
    $receipt = wp_generate_password( 32, false, false );
    set_transient(
        'yatoon_otp_receipt_' . hash( 'sha256', $receipt ),
        array(
            'channel' => $channel,
            'email'   => $email,
            'phone'   => $phone,
        ),
        HOUR_IN_SECONDS
    );
    delete_transient('yatoon_otp_' . $key);

    // 4.9.0: remember this browser for the contact it just proved, so the same person is not asked again.
    if ( ! empty( $_POST['remember'] ) && '0' !== sanitize_text_field( wp_unslash( $_POST['remember'] ) ) ) {
        YATOON_Phone::remember_verified_device( $channel, 'sms' === $channel ? $phone : $email );
    }

    wp_send_json_success(array('message' => __('Verified!', 'yatoon-booking-system'), 'verified_key' => $receipt));
}

/**
 * AJAX: has this browser already verified this phone/email? (signed cookie, see YATOON_Phone)
 * Lets the booking form skip the code box without exposing anything to the page.
 */
add_action('wp_ajax_yatoon_otp_device_check',        'yatoon_otp_device_check_handler');
add_action('wp_ajax_nopriv_yatoon_otp_device_check', 'yatoon_otp_device_check_handler');
function yatoon_otp_device_check_handler() {
    check_ajax_referer('yatoon_frontend_nonce', 'nonce');
    yatoon_public_rate_limit( 'otp_device_check_ip', 60, 15 );
    $channel = YATOON_Phone::booking_otp_channel();
    $email   = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
    $phone   = isset($_POST['phone']) ? sanitize_text_field(wp_unslash($_POST['phone'])) : '';
    $ok      = '' !== $channel && YATOON_Phone::device_has_verified( $channel, 'sms' === $channel ? $phone : $email );
    wp_send_json_success( array( 'verified' => $ok ) );
}

/**
 * Confirm an OTP receipt token was issued to this exact contact.
 *
 * @since 4.4.3
 * @param string $receipt Token returned by yatoon_verify_otp_handler().
 * @param string $channel 'email' or 'sms'.
 * @param string $email
 * @param string $phone
 * @return bool
 */
function yatoon_otp_receipt_is_valid( $receipt, $channel, $email, $phone ) {
    $receipt = (string) $receipt;
    if ( '' === $receipt ) {
        return false;
    }

    $stored = get_transient( 'yatoon_otp_receipt_' . hash( 'sha256', $receipt ) );
    if ( ! is_array( $stored ) ) {
        return false;
    }

    if ( ! hash_equals( (string) ( $stored['channel'] ?? '' ), (string) $channel ) ) {
        return false;
    }

    // Whichever channel was verified must match the contact being booked.
    if ( 'sms' === $channel ) {
        $a = YATOON_Request_Guard::normalize_phone_digits( $stored['phone'] ?? '' );
        $b = YATOON_Request_Guard::normalize_phone_digits( $phone );
        return ( '' !== $a && hash_equals( $a, $b ) );
    }

    $a = strtolower( trim( (string) ( $stored['email'] ?? '' ) ) );
    $b = strtolower( trim( (string) $email ) );
    return ( '' !== $a && hash_equals( $a, $b ) );
}

/**
 * AJAX: Bulk-fetch "next available opening" for multiple services
 * Lightweight check: searches forward up to 14 days, returns first day with at least one open slot.
 * Cached per-service for 5 minutes via transient.
 *
 * Request:  POST service_ids[] = array of service IDs
 * Response: { service_id: { label: "Today 3:00 pm", urgent: bool } | null }
 */
add_action('wp_ajax_yatoon_get_next_openings',        'yatoon_get_next_openings_handler');
add_action('wp_ajax_nopriv_yatoon_get_next_openings', 'yatoon_get_next_openings_handler');
function yatoon_get_next_openings_handler() {
    check_ajax_referer('yatoon_frontend_nonce', 'nonce');

    if (!class_exists('YATOON_Business_Hours')) {
        wp_send_json_success(array('openings' => array()));
    }

    $service_ids = isset($_POST['service_ids']) ? (array) $_POST['service_ids'] : array();
    $service_ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $service_ids)))), 0, 24);
    if (empty($service_ids)) {
        wp_send_json_success(array('openings' => array()));
    }

    // Don't run on Square/Vagaro - those need real API calls and are too slow for cards.
    // For non-local platforms we return empty (cards just won't show the opening hint).
    $platform = get_option('yatoon_active_platform', 'local');
    if ($platform !== 'local') {
        wp_send_json_success(array('openings' => array()));
    }

    $location_id = absint( $_POST['yatoon_location_id'] ?? 0 );
    if ( $location_id && class_exists( 'YATOON_Locations' ) && ! YATOON_Locations::resolve( $location_id ) ) {
        wp_send_json_success( array( 'openings' => array() ) );
    }

    $tz_str   = yatoon_timezone_string( $location_id ?: null );
    try {
        $tz = new DateTimeZone($tz_str);
    } catch (Exception $e) {
        $tz = new DateTimeZone('UTC');
    }
    $now      = new DateTime('now', $tz);
    $today_ts = (int) $now->format('U');

    // The labels are translated, so each visitor language needs its own cache entry.
    $label_locale = class_exists( 'YATOON_Customer_Language' ) ? (string) YATOON_Customer_Language::language() : '';
    $label_lang   = substr( $label_locale, 0, 2 );
    $openings = array();
    $batch_key_ids = $service_ids;
    sort($batch_key_ids);
    $batch_cache_key = 'yatoon_next_open_batch_' . md5(implode(',', $batch_key_ids) . '|' . $location_id . '|' . $tz_str . '|' . $label_locale . '|' . YATOON_VERSION);
    $batch_cached = get_transient($batch_cache_key);
    if (is_array($batch_cached)) {
        wp_send_json_success(array('openings' => $batch_cached, 'cached' => true));
    }

    foreach ($service_ids as $svc_id) {
        $cache_key = 'yatoon_next_open_' . md5($svc_id . '|' . $location_id . '|' . $tz_str . '|' . $label_locale . '|' . YATOON_VERSION);
        $cached    = get_transient($cache_key);
        if ($cached !== false) {
            $openings[ $svc_id ] = $cached;
            continue;
        }

        $found_label = null;
        $found_urgent = false;

        // Search forward up to 14 days
        for ($d = 0; $d < 14; $d++) {
            $check = clone $now;
            $check->modify('+' . $d . ' days');
            $date_str = $check->format('Y-m-d');

            $slots = YATOON_Business_Hours::generate_slots($date_str, $svc_id, 0, null, $location_id);
            if (!is_array($slots) || empty($slots)) {
                continue;
            }

            // Find first slot that's still in the future (today's slots may have already passed)
            foreach ($slots as $slot) {
                // generate_slots returns array of times like '09:00' or full datetime objects depending on impl
                $slot_time = is_array($slot) ? ( $slot['time'] ?? $slot['start'] ?? '' ) : $slot;
                if (!$slot_time) {
                    continue;
                }

                // Build a DateTime for slot
                if (strpos($slot_time, 'T') !== false || strpos($slot_time, ' ') !== false) {
                    try {
                        $slot_dt = new DateTime($slot_time, $tz);
                    } catch (Exception $e) {
                        continue;
                    }
                } else {
                    try {
                        $slot_dt = new DateTime($date_str . ' ' . $slot_time, $tz);
                    } catch (Exception $e) {
                        continue;
                    }
                }

                if ($slot_dt->getTimestamp() <= $today_ts + 1800) {
                    continue; // need at least 30 min lead time
                }

                $time_label = $slot_dt->format( in_array( $label_lang, array( 'de', 'fr' ), true ) ? 'H:i' : 'g:i a' );
                if ($d === 0) {
                    $found_label  = sprintf(
                        /* translators: %s: Available appointment time. */
                        __('Today %s', 'yatoon-booking-system'),
                        $time_label
                    );
                    $found_urgent = true;
                } elseif ($d === 1) {
                    $found_label = sprintf(
                        /* translators: %s: Available appointment time. */
                        __('Tomorrow %s', 'yatoon-booking-system'),
                        $time_label
                    );
                } else {
                    $found_label = $slot_dt->format('D, M j ' . 'g:i a');
                    if ( in_array( $label_lang, array( 'de', 'fr' ), true ) && class_exists( 'IntlDateFormatter' ) ) {
                        $formatter = new IntlDateFormatter( $label_locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $tz, IntlDateFormatter::GREGORIAN, 'EEE d MMM, HH:mm' );
                        $formatted = $formatter ? $formatter->format( $slot_dt ) : false;
                        if ( is_string( $formatted ) && '' !== $formatted ) { $found_label = $formatted; }
                    }
                }
                break 2;
            }
        }

        $result = $found_label ? array('label' => $found_label, 'urgent' => $found_urgent) : null;
        set_transient($cache_key, $result, 5 * MINUTE_IN_SECONDS);
        $openings[ $svc_id ] = $result;
    }

    set_transient($batch_cache_key, $openings, 5 * MINUTE_IN_SECONDS);
    wp_send_json_success(array('openings' => $openings));
}

// Register the new option
add_action('admin_init', function () {
    register_setting('yatoon_settings', 'yatoon_show_ratings_on_cards', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_show_next_opening',     array('sanitize_callback' => 'yatoon_sanitize_setting'));
}, 26);
// phpcs:enable


/** Suggested privacy-policy text for the verified-browser cookie (Settings > Privacy > Policy Guide). */
add_action( 'admin_init', function () {
    if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
        wp_add_privacy_policy_content(
            __( 'Yatoon Booking - verified browser', 'yatoon-booking-system' ),
            '<p>' . esc_html__( 'When booking verification is on and a customer enters a correct code, they can tick "Remember this browser". If they do, a first-party cookie named yatoon_verified_contacts is stored in that browser. It holds only a one-way hash of the verified phone number or email address and lasts for the number of days set in the booking settings (90 by default), so the customer is not asked for a code again on the same browser. It is not set unless the box is ticked.', 'yatoon-booking-system' ) . '</p>'
        );
    }
} );
