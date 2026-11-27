<?php
/**
 * Booking rules that can be checked before any money is taken.
 *
 * 4.10.2: with online payment on, the customer paid first and the booking
 * request checked the rest afterwards (contact format, blocked contacts,
 * verification code, policy / consent, upcoming-visit limit, coupon, Vagaro
 * single-service rule). Any of those failing left a captured payment with no
 * appointment, and the booking page then offered "Review appointment",
 * which starts a fresh checkout and a second charge. The checkout prepare step
 * now runs the same rules first. create_booking still enforces all of them.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class YATOON_Booking_Preflight {

    /** Statuses that do not count as an upcoming visit. */
    const INACTIVE_STATUSES = "'cancelled','canceled','cancelled_by_customer','cancelled_by_seller','declined','no_show','completed'";

    /**
     * Optional Twilio phone check ("Phone authenticity" setting). Returns an error message, or ''
     * when the number is fine, the check is off, or Twilio could not answer. A verdict is kept
     * for a few minutes so the check before payment and the one when the booking is saved
     * do not look the same number up twice.
     */
    public static function phone_lookup_error( $phone ) {
        if ( '1' !== (string) get_option( 'yatoon_phone_lookup_enabled', '0' ) || '' === trim( (string) $phone ) || ! class_exists( 'YATOON_Twilio' ) ) {
            return '';
        }
        $block_voip = '1' === (string) get_option( 'yatoon_phone_lookup_block_voip', '0' );
        $key = 'yatoon_phone_lookup_' . md5( preg_replace( '/\D/', '', (string) $phone ) . '|' . ( $block_voip ? '1' : '0' ) );
        $cached = get_transient( $key );
        if ( is_array( $cached ) ) {
            $lookup = $cached;
        } else {
            $lookup = YATOON_Twilio::lookup_validate( $phone );
            if ( ! empty( $lookup['checked'] ) ) { set_transient( $key, $lookup, 5 * MINUTE_IN_SECONDS ); }
        }
        if ( empty( $lookup['checked'] ) ) { return ''; }
        if ( empty( $lookup['valid'] ) ) {
            return __( 'Please enter a valid, active phone number.', 'yatoon-booking-system' );
        }
        if ( $block_voip && 'nonFixedVoip' === ( $lookup['line_type'] ?? '' ) ) {
            return __( 'Please enter a mobile or landline phone number (not a VOIP number).', 'yatoon-booking-system' );
        }
        return '';
    }

    /**
     * Upcoming visits for a phone number (a multi-service visit counts once).
     *
     * start_time is stored in salon-local wall-clock time, so "now" is taken
     * in the same timezone (see the 4.9.1 note in the booking creator).
     *
     * @param string $phone_digits Phone number, digits only.
     * @param string $mode         Phone mode option ('us_only' or international).
     * @param int    $location_id  Booking location.
     * @return int
     */
    public static function future_booking_count( $phone_digits, $mode, $location_id = 0 ) {
        global $wpdb;
        $phone_digits = preg_replace( '/\D/', '', (string) $phone_digits );
        if ( '' === $phone_digits ) {
            return 0;
        }
        $now = ( new DateTime( 'now', yatoon_timezone( absint( $location_id ) ?: null ) ) )->format( 'Y-m-d H:i:s' );
        // Keep country codes in international mode; US legacy rows may
        // contain either ten digits or an explicit +1 prefix.
        $digits_sql = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(customer_phone,'-',''),' ',''),'(',''),')',''),'+',''),'.',''),'\t','')";
        $match_sql  = 'us_only' === $mode
            ? "RIGHT($digits_sql, 10)"
            : "CASE WHEN LEFT($digits_sql, 2) = '00' THEN SUBSTRING($digits_sql, 3) ELSE $digits_sql END";
        $inactive_statuses = self::INACTIVE_STATUSES;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- internal SQL fragments built from fixed strings; values are bound.
        $count = yatoon_db_get_var( $wpdb->prepare(
            "SELECT COUNT(DISTINCT COALESCE(NULLIF(group_booking_id,''), CONCAT('id:', id)))
               FROM {$wpdb->prefix}yatoon_bookings
              WHERE {$match_sql} = %s
                AND start_time > %s
                AND LOWER(COALESCE(status,'')) NOT IN ({$inactive_statuses})",
            $phone_digits,
            $now
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter
        return (int) $count;
    }

    /**
     * Platform limits that make a request impossible to book as asked.
     *
     * @param string $services_json Raw services_json value.
     * @return true|WP_Error
     */
    public static function platform_error( $services_json ) {
        $platform = sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) );
        if ( 'vagaro' !== $platform || '' === (string) $services_json ) {
            return true;
        }
        $rows = json_decode( (string) $services_json, true );
        if ( is_array( $rows ) && count( $rows ) > 1 ) {
            return new WP_Error( 'vagaro_single_service', __( 'Online booking can confirm one service at a time. Please book each service separately or contact the salon.', 'yatoon-booking-system' ) );
        }
        return true;
    }

    /**
     * Run every request-level rule that does not depend on the live calendar.
     *
     * @param array $request Raw request ($_POST shape, slashed).
     * @return true|WP_Error
     */
    public static function check( array $request ) {
        global $wpdb;
        $field = static function ( $key ) use ( $request ) {
            return ( isset( $request[ $key ] ) && is_scalar( $request[ $key ] ) ) ? wp_unslash( (string) $request[ $key ] ) : '';
        };

        $service_id    = absint( $field( 'service_id' ) );
        $start_at      = sanitize_text_field( $field( 'start_at' ) );
        $name          = sanitize_text_field( $field( 'customer_name' ) );
        $email         = sanitize_email( $field( 'customer_email' ) );
        $phone         = sanitize_text_field( $field( 'customer_phone' ) );
        $services_json = sanitize_textarea_field( $field( 'services_json' ) );
        $location_id   = absint( $field( 'yatoon_location_id' ) );

        if ( ! $service_id || '' === $start_at || '' === $name || '' === $email || '' === $phone ) {
            return new WP_Error( 'booking_required_fields', __( 'Please fill in all required fields (including phone number)', 'yatoon-booking-system' ) );
        }
        $email_error = YATOON_Phone::email_error( $email );
        if ( $email_error ) {
            return new WP_Error( 'booking_email_format', $email_error );
        }
        $platform_error = self::platform_error( $services_json );
        if ( is_wp_error( $platform_error ) ) {
            return $platform_error;
        }

        $timezone = yatoon_timezone( $location_id ?: null );
        $start    = YATOON_Business_Hours::parse_booking_start( $start_at, $timezone );
        if ( ! $start ) {
            return new WP_Error( 'invalid_start_time', __( 'Please choose the appointment time again.', 'yatoon-booking-system' ) );
        }
        if ( $start->getTimestamp() <= time() ) {
            return new WP_Error( 'start_time_passed', __( 'That time has already passed. Please choose another time.', 'yatoon-booking-system' ) );
        }

        // Customer-selectable services only (staff tools may book others).
        $privileged = is_user_logged_in() && ( current_user_can( 'yatoon_manage_bookings' ) || current_user_can( 'manage_options' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- custom plugin capability.
        $service_ids = array( $service_id );
        $rows = '' !== $services_json ? json_decode( $services_json, true ) : array();
        if ( '' !== $services_json && ! is_array( $rows ) ) {
            return new WP_Error( 'invalid_service', __( 'Invalid service selection', 'yatoon-booking-system' ) );
        }
        foreach ( (array) $rows as $row ) {
            $service_ids[] = absint( is_array( $row ) ? ( $row['service_id'] ?? 0 ) : 0 );
        }
        $service_ids = array_values( array_unique( $service_ids ) );
        if ( in_array( 0, $service_ids, true ) ) {
            return new WP_Error( 'invalid_service', __( 'Invalid service selection', 'yatoon-booking-system' ) );
        }
        $requires_policy  = false;
        $requires_consent = false;
        foreach ( $service_ids as $id ) {
            $service = yatoon_db_get_row( $wpdb->prepare( "SELECT id, is_active, is_addon_only, require_policy, require_consent FROM {$wpdb->prefix}yatoon_services WHERE id = %d", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( ! $service || ( ! $privileged && ( empty( $service->is_active ) || ! empty( $service->is_addon_only ) ) ) ) {
                return new WP_Error( 'invalid_service', __( 'Invalid service selection', 'yatoon-booking-system' ) );
            }
            $requires_policy  = $requires_policy || ! empty( $service->require_policy );
            $requires_consent = $requires_consent || ! empty( $service->require_consent );
        }

        // Verification code (same rule and order as create_booking).
        $channel = YATOON_Phone::booking_otp_channel();
        if ( '' !== $channel && function_exists( 'yatoon_otp_receipt_is_valid' ) ) {
            $contact  = 'sms' === $channel ? $phone : $email;
            $portal   = class_exists( 'YATOON_Customer_Portal' ) ? YATOON_Customer_Portal::get_instance() : null;
            $verified = $portal && method_exists( $portal, 'session_has_verified_contact' ) && $portal->session_has_verified_contact( $channel, $contact );
            if ( ! $verified && YATOON_Phone::device_has_verified( $channel, $contact ) ) {
                $verified = true;
            }
            if ( ! $verified ) {
                $otp_channel = sanitize_key( $field( 'otp_channel' ) );
                $otp_channel = in_array( $otp_channel, array( 'email', 'sms' ), true ) ? $otp_channel : $channel;
                if ( $otp_channel !== $channel || ! yatoon_otp_receipt_is_valid( sanitize_text_field( $field( 'otp_verified_key' ) ), $channel, $email, $phone ) ) {
                    return new WP_Error( 'booking_verification_required', __( 'Please complete booking verification before confirming.', 'yatoon-booking-system' ) );
                }
            }
        }

        $policy_enabled = '1' === get_option( 'yatoon_policy_enabled', '0' );
        if ( ( ( $policy_enabled && '1' === get_option( 'yatoon_policy_require_ack', '1' ) ) || $requires_policy ) && empty( $request['policy_acknowledged'] ) ) {
            return new WP_Error( 'booking_policy_required', __( 'Please review and acknowledge the cancellation / no-show policy before booking.', 'yatoon-booking-system' ) );
        }
        $consent_required = '1' === get_option( 'yatoon_consent_enabled', '0' ) || $requires_consent;
        if ( $consent_required && ( empty( $request['consent_accepted'] ) || '' === sanitize_text_field( $field( 'consent_signature' ) ) ) ) {
            return new WP_Error( 'booking_consent_required', __( 'Please read and sign the consent form before booking.', 'yatoon-booking-system' ) );
        }

        // Phone format and blocked contacts.
        $mode        = get_option( 'yatoon_phone_mode', 'us_only' );
        $phone_error = YATOON_Phone::error( $phone, $mode, true );
        if ( $phone_error ) {
            return new WP_Error( 'booking_phone_format', $phone_error );
        }
        // The optional phone lookup must run before any card is charged, not after.
        $lookup_error = self::phone_lookup_error( YATOON_Phone::normalize( $phone, $mode ) );
        if ( $lookup_error ) {
            return new WP_Error( 'booking_phone_lookup', $lookup_error );
        }
        $blocked_message = __( 'Unable to complete this booking. Please call us directly.', 'yatoon-booking-system' );
        $list = static function ( $option ) {
            return array_filter( array_map( 'trim', explode( "\n", (string) get_option( $option, '' ) ) ) );
        };
        $client_ip = YATOON_Request_Guard::client_ip();
        if ( YATOON_Phone::is_blocked( $phone, $list( 'yatoon_blacklist_phones' ), $mode )
            || in_array( strtolower( $email ), array_map( 'strtolower', $list( 'yatoon_blacklist_emails' ) ), true )
            || ( '' !== $client_ip && in_array( $client_ip, $list( 'yatoon_blacklist_ips' ), true ) ) ) {
            return new WP_Error( 'booking_blocked', $blocked_message );
        }

        $max_future = (int) get_option( 'yatoon_max_future_bookings_per_phone', 0 );
        if ( $max_future > 0 ) {
            $future = self::future_booking_count( preg_replace( '/\D/', '', YATOON_Phone::normalize( $phone, $mode ) ), $mode, $location_id );
            if ( $future >= $max_future ) {
                return new WP_Error( 'booking_future_limit', sprintf(
                    /* translators: %d: Number of the customer's upcoming appointments. */
                    __( 'You already have %d upcoming appointments. Please cancel an existing appointment before booking a new one, or call us.', 'yatoon-booking-system' ),
                    $future
                ) );
            }
        }

        if ( '' !== trim( sanitize_text_field( $field( 'coupon_code' ) ) ) ) {
            return new WP_Error( 'coupon_unavailable', __( 'Coupon codes are unavailable for this booking. Clear the code before trying again.', 'yatoon-booking-system' ) );
        }

        return true;
    }
}
