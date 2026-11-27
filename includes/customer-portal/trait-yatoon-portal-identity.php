<?php
/**
 * Sign-in paths: Google/Apple/Facebook identity and the OTP flow.
 *
 * Extracted from class-yatoon-customer-portal.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Portal_Identity {

    /** Create a local customer profile for a verified social identity that has no booking record yet. */
    private function ensure_customer_profile_for_verified_identity( string $email, string $name = '', string $phone = '' ) {
        global $wpdb;
        $email = sanitize_email( $email );
        if ( ! $email ) { return 0; }
        $matches = (array) yatoon_db_get_results( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}yatoon_clients WHERE LOWER(customer_email)=LOWER(%s) ORDER BY id LIMIT 2",
            $email
        ) );
        if ( 1 === count( $matches ) ) { return absint( $matches[0]->id ?? 0 ); }
        if ( $matches ) { return 0; } // Never merge a social identity into ambiguous duplicate customer records.
        $inserted = yatoon_db_insert( $wpdb->prefix . 'yatoon_clients', array(
            'customer_name' => sanitize_text_field( $name ) ?: __( 'New Customer', 'yatoon-booking-system' ),
            'customer_email' => $email,
            'customer_phone' => sanitize_text_field( $phone ),
        ) );
        return false === $inserted ? 0 : absint( $wpdb->insert_id );
    }

    /**
     * Establish a customer session from a validated Google OIDC assertion.
     * Google identity remains local; Square customer IDs are business records.
     */
    public function login_from_google( array $claims ) {
        $email = sanitize_email( $claims['email'] ?? '' );
        if ( ! $email || empty( $claims['sub'] ) ) {
            return new WP_Error( 'google_identity_invalid', __( 'Google did not return a verified email address.', 'yatoon-booking-system' ) );
        }
        global $wpdb;
        $identity_link = yatoon_db_get_row( $wpdb->prepare(
            "SELECT account_id,external_account_id FROM {$wpdb->prefix}yatoon_identity_links WHERE account_type='customer' AND provider='google' AND provider_subject=%s LIMIT 1",
            sanitize_text_field( $claims['sub'] )
        ) );
        $local_client_id = (int) ( $identity_link->account_id ?? 0 );
        $local_client_id = YATOON_Client_Merge::canonical($local_client_id);
        $local = null;
        if ( $local_client_id ) {
            $local = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE id=%d LIMIT 1", $local_client_id ) );
            if ( ! $this->social_profile_matches_verified_contact( $local, 'google', sanitize_text_field( $claims['sub'] ), $email ) ) { $local = null; $local_client_id = 0; }
        } else {
            // A verified Google email may prefill an existing record only when
            // the match is unambiguous. Duplicate emails are never auto-merged.
            $matches = yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE LOWER(customer_email)=LOWER(%s) ORDER BY id DESC LIMIT 2", $email ) );
            if ( 1 === count( $matches ) ) {
                $local = $matches[0];
                $local_client_id = (int) $local->id;
            }
        }
        $square_ids = array();
        $square_customer = null;
        if ( ! $this->is_local_only_mode() ) {
            $linked_square_id = sanitize_text_field( $identity_link->external_account_id ?? '' );
            if ( $linked_square_id ) {
                $linked_customer = $this->square_api->get_customer( $linked_square_id );
                if ( is_array( $linked_customer ) && ! empty( $linked_customer['id'] ) && $this->social_profile_matches_verified_contact( (object) array( 'customer_email' => $linked_customer['email_address'] ?? '', 'customer_phone' => $linked_customer['phone_number'] ?? '' ), 'google', sanitize_text_field( $claims['sub'] ), $email ) ) {
                    $square_ids[] = $linked_customer['id'];
                    $square_customer = $linked_customer;
                }
            }
            $result = $this->square_api->search_customers( $email, null );
            $customers = ! is_wp_error( $result ) ? (array) ( $result['customers'] ?? array() ) : array();
            foreach ( $customers as $candidate ) {
                if ( ! empty( $candidate['id'] ) ) { $square_ids[] = sanitize_text_field( $candidate['id'] ); }
            }
            if ( ! $square_customer ) { $square_customer = $customers[0] ?? null; }
        }
        if ( ! $local_client_id && ! $square_ids ) {
            $local_client_id = $this->ensure_customer_profile_for_verified_identity( $email, sanitize_text_field( $claims['name'] ?? '' ) );
            if ( $local_client_id ) { $local = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE id=%d LIMIT 1", $local_client_id ) ); }
        }
        $customer = array(
            'name' => sanitize_text_field( $local->customer_name ?? $claims['name'] ?? 'Valued Customer' ),
            'email' => $email,
            'phone' => sanitize_text_field( $local->customer_phone ?? $square_customer['phone_number'] ?? '' ),
            'square_id' => sanitize_text_field( $square_customer['id'] ?? '' ),
            'all_square_ids' => array_values( array_unique( $square_ids ) ),
            'local_client_id' => $local_client_id,
            'google_sub' => sanitize_text_field( $claims['sub'] ),
            'identity_provider' => 'google',
            'identity_sub' => sanitize_text_field( $claims['sub'] ),
            'picture' => esc_url_raw( $claims['picture'] ?? '' ),
            'local_mode' => $this->is_local_only_mode(),
            'needs_square_link' => ! $this->is_local_only_mode() && empty( $square_ids ) && empty( $local_client_id ),
            'needs_account_link' => empty( $local_client_id ) && empty( $square_ids ),
        );
        // 4.6.2: was start_session() + session_regenerate_id( true ) -- see
        // rotate_portal_session() for how fixation protection survives the
        // removal of PHP sessions.
        $this->rotate_portal_session();
        $customer = $this->finish_social_identity( $customer );
        $this->set_customer_session( $customer );
        return $customer;
    }

    /** Establish a customer session from a verified Apple identity token. */
    public function login_from_apple( array $claims ) {
        $subject = sanitize_text_field( $claims['sub'] ?? '' );
        $email = sanitize_email( $claims['email'] ?? '' );
        if ( ! $subject ) { return new WP_Error( 'apple_identity_invalid', __( 'Apple did not return a valid identity.', 'yatoon-booking-system' ) ); }
        global $wpdb;
        $identity_link = yatoon_db_get_row( $wpdb->prepare(
            "SELECT account_id,external_account_id,verified_email FROM {$wpdb->prefix}yatoon_identity_links WHERE account_type='customer' AND provider='apple' AND provider_subject=%s LIMIT 1",
            $subject
        ) );
        $email = $this->social_verified_email( 'apple', $subject, $email );
        $local_client_id = absint( $identity_link->account_id ?? 0 );
        $local_client_id = YATOON_Client_Merge::canonical($local_client_id);
        $local = $local_client_id ? yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE id=%d LIMIT 1", $local_client_id ) ) : null;
        if ( $local && ! $this->social_profile_matches_verified_contact( $local, 'apple', $subject, $email ) ) { $local = null; $local_client_id = 0; }
        if ( ! $local && $email ) {
            $matches = yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE LOWER(customer_email)=LOWER(%s) ORDER BY id DESC LIMIT 2", $email ) );
            if ( 1 === count( $matches ) ) { $local = $matches[0]; $local_client_id = absint( $local->id ); }
        }
        $square_ids = array();
        $square_customer = null;
        if ( ! $this->is_local_only_mode() ) {
            $linked_square_id = sanitize_text_field( $identity_link->external_account_id ?? '' );
            if ( $linked_square_id ) {
                $linked = $this->square_api->get_customer( $linked_square_id );
                if ( is_array( $linked ) && ! empty( $linked['id'] ) && $this->social_profile_matches_verified_contact( (object) array( 'customer_email' => $linked['email_address'] ?? '', 'customer_phone' => $linked['phone_number'] ?? '' ), 'apple', $subject, $email ) ) { $square_customer = $linked; $square_ids[] = sanitize_text_field( $linked['id'] ); }
            }
            if ( $email && ! $square_customer ) {
                $result = $this->square_api->search_customers( $email, null );
                $matches = ! is_wp_error( $result ) ? (array) ( $result['customers'] ?? array() ) : array();
                foreach ( $matches as $match ) { if ( ! empty( $match['id'] ) ) { $square_ids[] = sanitize_text_field( $match['id'] ); } }
                $square_customer = $matches[0] ?? null;
            }
        }
        if ( ! $local_client_id && ! $square_ids ) {
            $local_client_id = $this->ensure_customer_profile_for_verified_identity( $email, sanitize_text_field( $claims['name'] ?? '' ) );
            if ( $local_client_id ) { $local = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE id=%d LIMIT 1", $local_client_id ) ); }
        }
        $customer = array(
            'name' => sanitize_text_field( $local->customer_name ?? $claims['name'] ?? 'Valued Customer' ),
            'email' => $email,
            'phone' => sanitize_text_field( $local->customer_phone ?? $square_customer['phone_number'] ?? '' ),
            'square_id' => sanitize_text_field( $square_customer['id'] ?? '' ),
            'all_square_ids' => array_values( array_unique( $square_ids ) ),
            'local_client_id' => $local_client_id,
            'apple_sub' => $subject,
            'identity_provider' => 'apple',
            'identity_sub' => $subject,
            'local_mode' => $this->is_local_only_mode(),
            'needs_square_link' => ! $this->is_local_only_mode() && empty( $square_ids ) && empty( $local_client_id ),
            'needs_account_link' => empty( $local_client_id ) && empty( $square_ids ),
            'private_email' => ! empty( $claims['is_private_email'] ),
        );
        // 4.6.2: was start_session() + session_regenerate_id( true ) -- see
        // rotate_portal_session() for how fixation protection survives the
        // removal of PHP sessions.
        $this->rotate_portal_session();
        $customer['_social_verified_email'] = $email;
        if ( ! $email && $local ) { $customer['email'] = sanitize_email( $local->customer_email ?? '' ); }
        $customer = $this->finish_social_identity( $customer );
        $this->set_customer_session( $customer );
        return $customer;
    }

    /** Establish a customer session from a Facebook profile validated server-side. */
    public function login_from_facebook( array $claims ) {
        $subject = sanitize_text_field( $claims['sub'] ?? '' );
        $email = sanitize_email( $claims['email'] ?? '' );
        if ( ! $subject ) { return new WP_Error( 'facebook_identity_invalid', __( 'Facebook did not return a valid identity.', 'yatoon-booking-system' ) ); }
        global $wpdb;
        $identity_link = yatoon_db_get_row( $wpdb->prepare(
            "SELECT account_id,external_account_id,verified_email FROM {$wpdb->prefix}yatoon_identity_links WHERE account_type='customer' AND provider='facebook' AND provider_subject=%s LIMIT 1", $subject
        ) );
        $email = $this->social_verified_email( 'facebook', $subject, $email );
        $local_client_id = absint( $identity_link->account_id ?? 0 );
        $local_client_id = YATOON_Client_Merge::canonical($local_client_id);
        $local = $local_client_id ? yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE id=%d LIMIT 1", $local_client_id ) ) : null;
        if ( $local && ! $this->social_profile_matches_verified_contact( $local, 'facebook', $subject, $email ) ) { $local = null; $local_client_id = 0; }
        if ( ! $local && $email ) {
            $matches = yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE LOWER(customer_email)=LOWER(%s) ORDER BY id DESC LIMIT 2", $email ) );
            if ( 1 === count( $matches ) ) { $local = $matches[0]; $local_client_id = absint( $local->id ); }
        }
        $square_ids = array(); $square_customer = null;
        if ( ! $this->is_local_only_mode() ) {
            $linked_square_id = sanitize_text_field( $identity_link->external_account_id ?? '' );
            if ( $linked_square_id ) { $linked = $this->square_api->get_customer( $linked_square_id ); if ( is_array( $linked ) && ! empty( $linked['id'] ) && $this->social_profile_matches_verified_contact( (object) array( 'customer_email' => $linked['email_address'] ?? '', 'customer_phone' => $linked['phone_number'] ?? '' ), 'facebook', $subject, $email ) ) { $square_customer = $linked; $square_ids[] = sanitize_text_field( $linked['id'] ); } }
            if ( $email && ! $square_customer ) { $result = $this->square_api->search_customers( $email, null ); $matches = ! is_wp_error( $result ) ? (array) ( $result['customers'] ?? array() ) : array(); foreach ( $matches as $match ) { if ( ! empty( $match['id'] ) ) { $square_ids[] = sanitize_text_field( $match['id'] ); } } $square_customer = $matches[0] ?? null; }
        }
        if ( ! $local_client_id && ! $square_ids ) {
            $local_client_id = $this->ensure_customer_profile_for_verified_identity( $email, sanitize_text_field( $claims['name'] ?? '' ) );
            if ( $local_client_id ) { $local = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE id=%d LIMIT 1", $local_client_id ) ); }
        }
        $customer = array(
            'name' => sanitize_text_field( $local->customer_name ?? $claims['name'] ?? 'Valued Customer' ), 'email' => $email,
            'phone' => sanitize_text_field( $local->customer_phone ?? $square_customer['phone_number'] ?? '' ), 'square_id' => sanitize_text_field( $square_customer['id'] ?? '' ),
            'all_square_ids' => array_values( array_unique( $square_ids ) ), 'local_client_id' => $local_client_id,
            'facebook_sub' => $subject, 'identity_provider' => 'facebook', 'identity_sub' => $subject,
            'local_mode' => $this->is_local_only_mode(), 'needs_square_link' => ! $this->is_local_only_mode() && empty( $square_ids ) && empty( $local_client_id ),
            'needs_account_link' => empty( $local_client_id ) && empty( $square_ids ),
        );
        // 4.6.2: was start_session() + session_regenerate_id( true ).
        $customer['_social_verified_email'] = $email;
        if ( ! $email && $local ) { $customer['email'] = sanitize_email( $local->customer_email ?? '' ); }
        $customer = $this->finish_social_identity( $customer );
        $this->rotate_portal_session(); $this->set_customer_session( $customer ); return $customer;
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: SEND OTP
       Flow: customer enters phone -> look up in Square -> send OTP
             to the email address Square has on file for that number.
    ═══════════════════════════════════════════════════════════════ */

    public function handle_send_otp() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');

        $channel = sanitize_key( wp_unslash( $_POST['channel'] ?? 'email' ) );
        $purpose = sanitize_key( wp_unslash( $_POST['purpose'] ?? 'login' ) );
        $identifier = trim( sanitize_text_field( wp_unslash( $_POST['identifier'] ?? $_POST['phone'] ?? '' ) ) );
        if ( ! in_array( $channel, array( 'email', 'sms' ), true ) ) { $channel = 'email'; }
        if ( ! in_array( $purpose, array( 'login', 'link', 'register', 'profile' ), true ) ) { $purpose = 'login'; }
        $previous = $this->pending_login_state()['pending_auth'] ?? array();
        $sms_registration_required = in_array( $purpose, array( 'register', 'profile' ), true ) && $this->registration_sms_enabled();
        if ( $sms_registration_required ) {
            $channel = 'sms';
            $identifier = trim( sanitize_text_field( wp_unslash( $_POST['phone'] ?? $identifier ) ) );
        } elseif ( in_array( $purpose, array( 'register', 'profile' ), true ) ) {
            $channel = 'email';
            $identifier = trim( sanitize_text_field( wp_unslash( $_POST['email'] ?? $identifier ) ) );
        }
        if ( ! isset( $_POST['name'] ) && in_array( $purpose, array( 'register', 'profile' ), true )
            && $purpose === ( $previous['purpose'] ?? '' ) && $channel === ( $previous['channel'] ?? '' )
            && ( 'sms' === $channel ? $this->phones_match( $previous['identifier'] ?? '', $identifier ) : strtolower( $previous['identifier'] ?? '' ) === strtolower( $identifier ) ) ) {
            foreach ( array( 'name', 'email', 'phone' ) as $field ) { $_POST[$field] = $previous['customer'][$field] ?? ''; }
        }

        /*
         * Treat the identifier as the source of truth. Older cached portal
         * scripts could submit an email with channel=sms (or a phone with
         * channel=email), producing the absurd opposite validation message.
         * Server-side detection makes the endpoint correct even while a CDN
         * or optimisation plugin is still replacing an old browser asset.
         */
        if ( in_array( $purpose, array( 'login', 'link' ), true ) && is_email( $identifier ) ) {
            $channel = 'email';
        } elseif ( in_array( $purpose, array( 'login', 'link' ), true ) && false === strpos( $identifier, '@' ) && $this->normalize_phone( $identifier ) ) {
            $channel = 'sms';
        }
        if ( 'email' === $channel && '1' !== (string) get_option( 'yatoon_portal_email_login_enabled', '1' ) ) { wp_send_json_error( array( 'message' => __( 'Email sign-in is disabled.', 'yatoon-booking-system' ) ) ); }
        if ( 'sms' === $channel && ! $sms_registration_required && '1' !== (string) get_option( 'yatoon_portal_sms_login_enabled', '1' ) ) { wp_send_json_error( array( 'message' => __( 'Text-message sign-in is disabled.', 'yatoon-booking-system' ) ) ); }

        $existing = $this->get_customer_session();
        $existing_provider = sanitize_key( $existing['identity_provider'] ?? ( ! empty( $existing['google_sub'] ) ? 'google' : '' ) );
        $existing_subject = sanitize_text_field( $existing['identity_sub'] ?? $existing['google_sub'] ?? '' );
        if ( 'link' === $purpose && ( ! in_array( $existing_provider, array( 'apple', 'google', 'facebook' ), true ) || ! $existing_subject ) ) {
            wp_send_json_error( array( 'message' => __( 'Sign in with Apple or Google before linking an appointment account.', 'yatoon-booking-system' ) ) );
        }

        if ( 'email' === $channel ) {
            $identifier = sanitize_email( $identifier );
            if ( ! $identifier ) { wp_send_json_error( array( 'message' => __( 'Please enter a valid email address.', 'yatoon-booking-system' ) ) ); }
        } else {
            $identifier = $this->normalize_phone( $identifier );
            if ( ! $identifier ) { wp_send_json_error( array( 'message' => __( 'Please enter a valid US phone number.', 'yatoon-booking-system' ) ) ); }
            if ( ! class_exists( 'YATOON_Twilio' ) || ! YATOON_Twilio::is_enabled() ) {
                wp_send_json_error( array( 'message' => __( 'Text-message sign-in is not available. Please use Google or email.', 'yatoon-booking-system' ) ) );
            }
        }

        $rate_key = self::OTP_PREFIX . 'rate_' . md5( $channel . '|' . $identifier );
        $ip_rate_key = self::OTP_PREFIX . 'rate_ip_' . md5( $this->get_request_ip() );
        $rate_count = (int) get_transient( $rate_key );
        $ip_rate_count = (int) get_transient( $ip_rate_key );
        if ( $rate_count >= 3 || $ip_rate_count >= 12 ) {
            wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes and try again.', 'yatoon-booking-system' ) ) );
        }
        set_transient( $rate_key, $rate_count + 1, self::OTP_TTL );
        set_transient( $ip_rate_key, $ip_rate_count + 1, self::OTP_TTL );

        $customer = null;
        if ( 'profile' === $purpose ) {
            if ( ! $existing || ! in_array( $existing_provider, array( 'google', 'apple', 'facebook' ), true ) || ! $existing_subject ) { wp_send_json_error( array( 'code' => 'not_logged_in' ) ); }
            $name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
            $email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
            $phone = $this->validate_profile_fields( $name, $email, sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ) );
            $expected = 'sms' === $channel ? $phone : $email;
            if ( $identifier !== $expected ) { wp_send_json_error( array( 'message' => __( 'Please verify your contact details with a code.', 'yatoon-booking-system' ) ) ); }
            $customer = array_merge( $existing, array( 'name' => $name, 'email' => $email, 'phone' => $phone ) );
        } elseif ( 'register' === $purpose ) {
            if ( 'email' === $channel && '1' !== (string) get_option( 'yatoon_portal_email_login_enabled', '1' ) ) {
                wp_send_json_error( array( 'message' => __( 'Email verification is disabled.', 'yatoon-booking-system' ) ) );
            }
            $previous = $this->pending_login_state()['pending_auth'] ?? array();
            $same_pending_registration = is_array( $previous ) && 'register' === ( $previous['purpose'] ?? '' ) && sanitize_key( $previous['channel'] ?? '' ) === $channel && ( 'email' === $channel ? sanitize_email( $previous['customer']['email'] ?? '' ) === sanitize_email( $_POST['email'] ?? $identifier ) : $this->phones_match( $previous['customer']['phone'] ?? '', $identifier ) );
            $name = sanitize_text_field( wp_unslash( $_POST['name'] ?? ( $same_pending_registration ? ( $previous['customer']['name'] ?? '' ) : '' ) ) );
            $email = sanitize_email( wp_unslash( $_POST['email'] ?? ( $same_pending_registration ? ( $previous['customer']['email'] ?? '' ) : ( 'email' === $channel ? $identifier : '' ) ) ) );
            $phone_raw = sanitize_text_field( wp_unslash( $_POST['phone'] ?? ( $same_pending_registration ? ( $previous['customer']['phone'] ?? '' ) : ( 'sms' === $channel ? $identifier : '' ) ) ) );
            $phone = $this->normalize_phone( $phone_raw );
            $phone_required = '1' === (string) get_option( 'yatoon_portal_registration_phone_required', '1' ) || $sms_registration_required;
            $name_length = function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name );
            if ( $name_length < 2 ) { wp_send_json_error( array( 'message' => __( 'Please enter your name.', 'yatoon-booking-system' ) ) ); }
            if ( ! is_email( $email ) ) { wp_send_json_error( array( 'message' => __( 'Please enter a valid email address.', 'yatoon-booking-system' ) ) ); }
            if ( '' !== trim( $phone_raw ) && ! $phone ) { wp_send_json_error( array( 'message' => __( 'Please enter a valid phone number.', 'yatoon-booking-system' ) ) ); }
            if ( ! $phone && ( $phone_required || 'sms' === $channel ) ) { wp_send_json_error( array( 'message' => __( 'A valid phone number is required for this registration method.', 'yatoon-booking-system' ) ) ); }
            global $wpdb;
            $existing = yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_clients WHERE LOWER(customer_email)=LOWER(%s) ORDER BY id LIMIT 1", $email ) );
            if ( ! $existing && ! $this->is_local_only_mode() ) {
                $square_matches = $this->square_api->search_customers( $email, null );
                if ( ! is_wp_error( $square_matches ) && ! empty( $square_matches['customers'] ) ) { $existing = true; }
            }
            if ( $existing ) { wp_send_json_error( array( 'message' => __( 'An account already uses this email. Please sign in instead.', 'yatoon-booking-system' ) ) ); }
            $existing_phone = $phone ? $this->get_local_customer_by_phone( $phone ) : null;
            if ( $existing_phone || $this->phone_client_conflict( $phone ) ) { wp_send_json_error( array( 'message' => __( 'An account already uses this phone number. Please sign in or use another number.', 'yatoon-booking-system' ) ) ); }
            $customer = array( 'name' => $name, 'email' => $email, 'phone' => $phone, 'square_id' => '', 'all_square_ids' => array(), 'local_mode' => $this->is_local_only_mode(), 'registration' => true );
        } elseif ( $this->is_local_only_mode() ) {
            $customer = 'email' === $channel ? $this->get_local_customer_by_email( $identifier ) : $this->get_local_customer_by_phone( $identifier );
        } else {
            $response = 'email' === $channel
                ? $this->square_api->search_customers( $identifier, null )
                : $this->square_api->search_customers( null, $identifier );
            $matches = ! is_wp_error( $response ) ? (array) ( $response['customers'] ?? array() ) : array();
            if ( 'sms' === $channel ) {
                $matches = array_values( array_filter( $matches, function ( $candidate ) use ( $identifier ) {
                    return $this->phones_match( $candidate['phone_number'] ?? '', $identifier );
                } ) );
            }
            if ( $matches ) {
                $first = $matches[0];
                $ids = array_values( array_unique( array_filter( array_map( static function ( $item ) {
                    return sanitize_text_field( $item['id'] ?? '' );
                }, $matches ) ) ) );
                $square_customer = array(
                    'phone'          => sanitize_text_field( $first['phone_number'] ?? ( 'sms' === $channel ? $identifier : '' ) ),
                    'email'          => sanitize_email( $first['email_address'] ?? ( 'email' === $channel ? $identifier : '' ) ),
                    'square_id'      => sanitize_text_field( $first['id'] ?? '' ),
                    'all_square_ids' => $ids,
                    'name'           => trim( sanitize_text_field( ( $first['given_name'] ?? '' ) . ' ' . ( $first['family_name'] ?? '' ) ) ) ?: 'Valued Customer',
                    'local_mode'     => false,
                );
                $customer = 'email' === $channel ? $this->get_local_customer_by_email( $identifier ) : null;
                $customer = $customer ? array_merge( $square_customer, $customer, array( 'square_id' => $square_customer['square_id'], 'all_square_ids' => $ids, 'local_mode' => false ) ) : $square_customer;
            } else {
                $customer = 'email' === $channel ? $this->get_local_customer_by_email( $identifier ) : $this->get_local_customer_by_phone( $identifier );
            }
        }

        if ( ! $customer ) {
            wp_send_json_error( array( 'message' => __( 'We could not find an appointment account with those details. Please contact us for help.', 'yatoon-booking-system' ) ) );
        }

        $destination = 'email' === $channel ? sanitize_email( $customer['email'] ?? $identifier ) : $this->normalize_phone( $customer['phone'] ?? $identifier );
        if ( ( 'email' === $channel && ! is_email( $destination ) ) || ( 'sms' === $channel && ! $destination ) ) {
            wp_send_json_error( array( 'message' => __( 'That appointment account does not have the selected contact method.', 'yatoon-booking-system' ) ) );
        }

        $code = sprintf( '%06d', random_int( 100000, 999999 ) );
        $challenge = wp_generate_password( 32, false, false );
        set_transient( self::OTP_PREFIX . 'challenge_' . $challenge, wp_hash_password( $code ), self::OTP_TTL );
        // 4.6.2: $_SESSION['yatoon_portal_pending_auth'] -> the pending bag.
        // Same server-side storage, same lifetime as an unfinished login; the
        // browser gets the signed handle cookie on this AJAX response and
        // presents it again on the verify call below.
        $this->update_pending_login( array(
            'pending_auth' => array(
                'challenge' => $challenge, 'channel' => $channel, 'purpose' => $purpose,
                'identifier' => $identifier, 'destination' => $destination, 'customer' => $customer, 'attempts' => 0,
                'profile_subject' => 'profile' === $purpose ? $existing_provider . ':' . $existing_subject : '',
            ),
        ) );

        $sent = false;
        if ( 'sms' === $channel ) {
            $sent = (bool) YATOON_Twilio::send( $destination, sprintf( /* translators: %1$s is the site name and %2$s is the one-time sign-in code. */ __( 'Your %1$s sign-in code is %2$s. It expires in 10 minutes.', 'yatoon-booking-system' ), get_bloginfo( 'name' ), $code ) );
        } else {
            $sent = wp_mail( $destination, sprintf( /* translators: %s is the site name. */ __( '[%s] Your verification code', 'yatoon-booking-system' ), get_bloginfo( 'name' ) ), $this->build_otp_email( get_bloginfo( 'name' ), $code ), array( 'Content-Type: text/html; charset=UTF-8' ) );
        }
        if ( ! $sent ) {
            delete_transient( self::OTP_PREFIX . 'challenge_' . $challenge );
            $this->clear_pending_login();
            wp_send_json_error( array( 'message' => __( 'The verification code could not be sent. Please try another sign-in method.', 'yatoon-booking-system' ) ) );
        }

        $masked = 'email' === $channel ? $this->mask_email( $destination ) : substr( $destination, 0, 2 ) . '••••••' . substr( $destination, -2 );
        wp_send_json_success( array( 'channel' => $channel, 'masked_destination' => $masked ) );
        return;

        $raw_phone = isset($_POST['phone']) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
        $phone     = $this->normalize_phone($raw_phone);

        if (!$phone) {
            wp_send_json_error(array('message' => __('Please enter a valid US phone number.', 'yatoon-booking-system')));
        }

        // Rate limit by both account identifier and source IP.
        $rate_key   = self::OTP_PREFIX . 'rate_' . md5($phone);
        $ip_rate_key = self::OTP_PREFIX . 'rate_ip_' . md5( $this->get_request_ip() );
        $rate_count = (int) get_transient($rate_key);
        $ip_rate_count = (int) get_transient( $ip_rate_key );
        if ($rate_count >= 3 || $ip_rate_count >= 12) {
            wp_send_json_error(array('message' => __('Too many attempts. Please wait a few minutes and try again.', 'yatoon-booking-system')));
        }
        set_transient($rate_key, $rate_count + 1, self::OTP_TTL);
        set_transient( $ip_rate_key, $ip_rate_count + 1, self::OTP_TTL );

        $email = '';
        $local_customer = null;

        if ($this->is_local_only_mode()) {
            $local_customer = $this->get_local_customer_by_phone($phone);
            $email = $local_customer['email'] ?? '';
        } else {
            // -- Look up customer in Square by phone --------------------------
            $sq_resp     = $this->square_api->search_customers(null, $phone);
            $customers   = ( !is_wp_error($sq_resp) && !empty($sq_resp['customers']) ) ? $sq_resp['customers'] : array();
            $sq_customer = $customers[0] ?? null;
            $email       = $sq_customer['email_address'] ?? '';

            if (!$email || !is_email($email)) {
                wp_send_json_error(array(
                    'message' => __('We could not find an appointment with that phone number. Please contact us for help.', 'yatoon-booking-system'),
                ));
            }
        }

        if (!$email || !is_email($email)) {
            wp_send_json_error(array(
                'message' => __('We could not find an appointment with that phone number. Please contact us for help.', 'yatoon-booking-system'),
            ));
        }

        // Generate & store OTP keyed to phone.
        $otp     = sprintf('%06d', random_int(100000, 999999));
        $otp_key = self::OTP_PREFIX . md5($phone);
        set_transient($otp_key, wp_hash_password($otp), self::OTP_TTL);
        delete_transient( $this->get_otp_verify_key( $phone ) );

        // 4.6.2: store phone + masked email in the pending bag instead of
        // $_SESSION. Passing null for the local customer drops that key, which
        // is what the unset() in the replaced code did.
        $this->update_pending_login( array(
            'pending_phone'          => $phone,
            'pending_email'          => $email, // used in verify step
            'pending_local_customer' => $local_customer ? $local_customer : null,
        ) );

        // -- Send verification email via wp_mail --------------------------
        $biz_name  = get_option('blogname', '');
        $biz_email = get_option('admin_email');
        /* translators: %s: business name. */
        $subject   = sprintf(__('[%s] Your verification code', 'yatoon-booking-system'), $biz_name);
        $body      = $this->build_otp_email($biz_name, $otp);

        $mail_content_type_filter = static function () {
 return 'text/html';
};
        add_filter('wp_mail_content_type', $mail_content_type_filter);
        $sent = wp_mail($email, $subject, $body, array(
            'From: ' . $biz_name . ' <' . $biz_email . '>',
            'Reply-To: ' . $biz_email,
        ));
        remove_filter('wp_mail_content_type', $mail_content_type_filter);

        if (!$sent) {
            wp_send_json_error(array('message' => __('Failed to send email. Please try again or contact us.', 'yatoon-booking-system')));
        }

        // Return masked email so front-end can display "Code sent to j***@gmail.com"
        $masked = $this->mask_email($email);
        wp_send_json_success(array(
			/* translators: %s: masked customer email address. */
			'message'      => sprintf(__('Verification code sent to %s', 'yatoon-booking-system'), $masked),
            'masked_email' => $masked,
        ));
    }

    /** Mask email for display: john@gmail.com -> j***@gmail.com */
    private function mask_email( string $email ) {
        [$local, $domain] = explode('@', $email, 2);
        $masked_local = substr($local, 0, 1) . str_repeat('*', max(strlen($local) - 1, 3));
        return $masked_local . '@' . $domain;
    }

    /** Build HTML verification email body */
    private function build_otp_email( string $biz_name, string $otp ) {
        $primary     = get_option('yatoon_portal_primary_color', get_option('yatoon_primary_color', '#ec4899'));
        $banner_bg   = get_option('yatoon_portal_banner_bg',   '#fdf2f8');
        $banner_text = get_option('yatoon_portal_banner_text', '#9d174d');
        return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f9fafb;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:40px 16px;">
<table width="520" cellpadding="0" cellspacing="0" style="background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 4px 20px rgba(0,0,0,.08);">
  <tr><td style="background:' . esc_attr($primary) . ';padding:28px 32px;text-align:center;">
    <h1 style="margin:0;color:#fff;font-size:22px;font-weight:700;">' . esc_html($biz_name) . '</h1>
  </td></tr>
  <tr><td style="padding:36px 32px;text-align:center;">
    <p style="margin:0 0 8px;font-size:15px;color:#374151;">Your verification code is:</p>
    <div style="display:inline-block;background:#f3f4f6;border-radius:12px;padding:18px 36px;margin:16px 0;">
      <span style="font-size:38px;font-weight:800;letter-spacing:10px;color:' . esc_attr($primary) . ';">' . esc_html($otp) . '</span>
    </div>
    <p style="margin:16px 0 0;font-size:13px;color:#9ca3af;">This code expires in <strong>10 minutes</strong>.<br>If you did not request this, you can ignore this email.</p>
  </td></tr>
  <tr><td style="padding:20px 32px;border-top:1px solid #f0f0f0;text-align:center;">
    <p style="margin:0;font-size:12px;color:#d1d5db;">&copy; ' . gmdate('Y') . ' ' . esc_html($biz_name) . '</p>
  </td></tr>
</table></td></tr></table></body></html>';
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: VERIFY OTP
    ═══════════════════════════════════════════════════════════════ */

    public function handle_verify_otp() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');

        // 4.6.2: read the pending login from the transient the signed handle
        // cookie points at, not from $_SESSION. An expired or missing handle
        // yields no pending state, which lands on the same "Session expired"
        // message the customer used to get from a dropped PHP session.
        $pending = $this->pending_login_state()['pending_auth'] ?? null;
        $code = preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( (string) ( $_POST['code'] ?? '' ) ) ) );
        if ( ! is_array( $pending ) || empty( $pending['challenge'] ) || strlen( $code ) !== 6 ) {
            wp_send_json_error( array( 'message' => __( 'Session expired. Please request a new code.', 'yatoon-booking-system' ) ) );
        }
        $challenge = preg_replace( '/[^A-Za-z0-9]/', '', (string) $pending['challenge'] );
        $otp_key = self::OTP_PREFIX . 'challenge_' . $challenge;
        // Reserve an attempt before checking the password. A read/modify/write
        // counter in the pending-login transient loses concurrent increments.
        $attempts = YATOON_Request_Guard::consume_counter( $otp_key . '_attempts', self::OTP_TTL );
        if ( $attempts > 6 ) {
            delete_transient( $otp_key );
            $this->clear_pending_login();
            wp_send_json_error( array( 'message' => __( 'Too many incorrect codes. Please request a new code.', 'yatoon-booking-system' ) ) );
        }
        $stored = get_transient( $otp_key );
        if ( ! $stored || ! wp_check_password( $code, $stored ) ) {
            $pending['attempts'] = $attempts;
            // 4.6.2: the attempt counter has to survive the request, so it is
            // written back to the transient rather than to $_SESSION.
            $this->update_pending_login( array( 'pending_auth' => $pending ) );
            if ( $pending['attempts'] >= 6 ) {
                delete_transient( $otp_key );
                $this->clear_pending_login();
            }
            wp_send_json_error( array( 'message' => __( 'Invalid or expired code. Please try again.', 'yatoon-booking-system' ) ) );
        }
        delete_transient( $otp_key );
        $verified = $this->stamp_verified_contact( (array) ( $pending['customer'] ?? array() ), $pending['channel'] ?? 'email', $pending['destination'] ?? $pending['identifier'] ?? '' );
        if ( 'profile' === ( $pending['purpose'] ?? '' ) ) {
            $current = $this->get_customer_session();
            $subject = ( $current['identity_provider'] ?? '' ) . ':' . ( $current['identity_sub'] ?? '' );
            if ( ! $current || $subject !== ( $pending['profile_subject'] ?? '' ) ) { $this->clear_pending_login(); wp_send_json_error( array( 'code' => 'not_logged_in' ) ); }
            if ( 'sms' === ( $pending['channel'] ?? '' ) && strtolower( $verified['email'] ) === strtolower( $current['verified_email'] ?? '' ) ) { $verified['verified_email'] = $current['verified_email']; }
            $customer = $this->save_completed_profile( $current, $verified );
            $this->clear_pending_login();
            wp_send_json_success( array( 'customer' => $customer ) );
        }

        if ( 'register' === ( $pending['purpose'] ?? '' ) ) {
            $email = sanitize_email( $verified['email'] ?? $pending['identifier'] ?? '' );
            if ( ! is_email( $email ) || empty( $verified['registration'] ) ) {
                $this->clear_pending_login();
                wp_send_json_error( array( 'message' => __( 'Registration expired. Please start again.', 'yatoon-booking-system' ) ) );
            }
            $lock = YATOON_Reliability::lock( 'portal-registration' );
            if ( is_wp_error( $lock ) ) { wp_send_json_error( array( 'message' => $lock->get_error_message() ) ); }
            global $wpdb;
            if ( ! empty( $verified['phone'] ) && ( $this->phone_client_conflict( $verified['phone'] ) || $this->get_local_customer_by_phone( $verified['phone'] ) ) ) { wp_send_json_error( array( 'message' => __( 'An account already uses this phone number. Please sign in or use another number.', 'yatoon-booking-system' ) ) ); }
            $existing_id = absint( yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_clients WHERE LOWER(customer_email)=LOWER(%s) ORDER BY id LIMIT 1", $email ) ) );
            if ( $existing_id ) {
                $this->clear_pending_login();
                wp_send_json_error( array( 'message' => __( 'An account already uses this email. Please sign in instead.', 'yatoon-booking-system' ) ) );
            }
            $inserted = yatoon_db_insert( $wpdb->prefix . 'yatoon_clients', array(
                'customer_name' => sanitize_text_field( $verified['name'] ?? '' ),
                'customer_email' => $email,
                'customer_phone' => sanitize_text_field( $verified['phone'] ?? '' ),
            ) );
            if ( false === $inserted || empty( $wpdb->insert_id ) ) {
                $this->clear_pending_login();
                wp_send_json_error( array( 'message' => __( 'Your account could not be created. Please try again.', 'yatoon-booking-system' ) ) );
            }
            $verified['local_client_id'] = absint( $wpdb->insert_id );
            $verified['email'] = $email;
            $verified['local_mode'] = $this->is_local_only_mode();
            $verified['needs_square_link'] = false;
            $verified['needs_account_link'] = false;
            unset( $verified['registration'] );
            YATOON_Reliability::unlock( $lock );
        }

        if ( 'link' === ( $pending['purpose'] ?? 'login' ) ) {
            $current = $this->get_customer_session();
            $provider = sanitize_key( $current['identity_provider'] ?? ( ! empty( $current['google_sub'] ) ? 'google' : '' ) );
            $subject = sanitize_text_field( $current['identity_sub'] ?? $current['google_sub'] ?? '' );
            if ( ! in_array( $provider, array( 'apple', 'google', 'facebook' ), true ) || ! $subject ) {
                $this->clear_pending_login();
                wp_send_json_error( array( 'message' => __( 'The secure link could not be completed. Please sign in again.', 'yatoon-booking-system' ) ) );
            }
            global $wpdb;
            yatoon_db_update(
                $wpdb->prefix . 'yatoon_identity_links',
                array( 'verified_email' => 'email' === ( $pending['channel'] ?? '' ) ? sanitize_email( $verified['email'] ?? '' ) : sanitize_email( $current['verified_email'] ?? '' ), 'external_account_id' => sanitize_text_field( $verified['square_id'] ?? '' ), 'last_login_at' => current_time( 'mysql', true ) ),
                array( 'account_type' => 'customer', 'provider' => $provider, 'provider_subject' => $subject ),
                array( '%s', '%s', '%s' ), array( '%s', '%s', '%s' )
            );
            $current['square_id'] = sanitize_text_field( $verified['square_id'] ?? '' );
            $current['all_square_ids'] = array_values( array_unique( array_filter( (array) ( $verified['all_square_ids'] ?? array() ) ) ) );
            $current['phone'] = sanitize_text_field( $verified['phone'] ?? $current['phone'] ?? '' );
            $current['email'] = sanitize_email( $verified['email'] ?? $current['email'] ?? '' );
            $current['name'] = sanitize_text_field( $verified['name'] ?? $current['name'] ?? 'Valued Customer' );
            $current['needs_square_link'] = false;
            $current['needs_account_link'] = false;
            $customer = $this->stamp_verified_contact( $current, $pending['channel'], $pending['destination'] ?? $pending['identifier'] );
        } else {
            $customer = $verified;
        }

        // 4.6.2: was session_regenerate_id( true ) -- a fresh auth token is
        // minted here instead, so the signed-in cookie is never one the
        // browser was carrying before it signed in.
        $this->rotate_portal_session();
        $this->set_customer_session( $customer );
        $this->clear_pending_login();
        wp_send_json_success( array( 'customer' => $customer, 'linked' => 'link' === ( $pending['purpose'] ?? 'login' ) ) );
        return;

        // 4.6.2: pending bag instead of $_SESSION, as above.
        $pending_state = $this->pending_login_state();
        $phone = $pending_state['pending_phone'] ?? '';
        $code  = isset($_POST['code']) ? preg_replace('/\D/', '', $_POST['code']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash

        if (!$phone || !$code) {
            wp_send_json_error(array('message' => __('Session expired. Please request a new code.', 'yatoon-booking-system')));
        }

        $otp_key = self::OTP_PREFIX . md5($phone);
        $stored  = get_transient($otp_key);
        $verify_key = $this->get_otp_verify_key( $phone );
        $failed_attempts = (int) get_transient( $verify_key );

        $valid_code = $stored && (
            wp_check_password( $code, $stored )
            || ( is_string( $stored ) && hash_equals( $stored, $code ) )
        );

        if (!$valid_code) {
            ++$failed_attempts;
            set_transient( $verify_key, $failed_attempts, self::OTP_TTL );
            if ( $failed_attempts >= 6 ) {
                delete_transient( $otp_key );
                delete_transient( $verify_key );
                $this->clear_pending_login();
                wp_send_json_error(array('message' => __('Too many incorrect codes. Please request a new code.', 'yatoon-booking-system')));
            }
            wp_send_json_error(array('message' => __('Invalid or expired code. Please try again.', 'yatoon-booking-system')));
        }

        // Valid - delete OTP
        delete_transient($otp_key);
        delete_transient($verify_key);

        if ($this->is_local_only_mode()) {
            $customer = $pending_state['pending_local_customer'] ?? null; // 4.6.2: pending bag, was $_SESSION
            if (!$customer) {
                wp_send_json_error(array('message' => __('Session expired. Please request a new code.', 'yatoon-booking-system')));
            }
        } else {
            // Re-fetch Square customer by phone - collect ALL matching IDs
            $sq_resp     = $this->square_api->search_customers(null, $phone);
            $customers   = ( !is_wp_error($sq_resp) && !empty($sq_resp['customers']) ) ? $sq_resp['customers'] : array();
            $sq_customer = !empty($customers) ? $customers[0] : null;
            // Collect all customer IDs associated with this phone
            $all_square_ids = array();
            foreach ($customers as $c) {
                if (!empty($c['id'])) { $all_square_ids[] = $c['id'];
                }
            }

            $customer = array(
                'phone'          => $phone,
                // 4.6.2: pending bag, was $_SESSION['yatoon_portal_pending_email'].
                'email'          => isset($sq_customer['email_address']) ? $sq_customer['email_address'] : ( $pending_state['pending_email'] ?? '' ),
                'square_id'      => isset($sq_customer['id']) ? $sq_customer['id'] : null,
                'all_square_ids' => $all_square_ids,
                'name'           => trim(( isset($sq_customer['given_name']) ? $sq_customer['given_name'] : '' ) . ' ' . ( isset($sq_customer['family_name']) ? $sq_customer['family_name'] : '' )),
                'local_mode'     => false,
            );
            if (!$customer['name']) { $customer['name'] = 'Valued Customer';
            }
        }

        // 4.6.2: was session_regenerate_id( true ); see rotate_portal_session().
        $this->rotate_portal_session();
        $this->set_customer_session($customer);
        $this->clear_pending_login();

        wp_send_json_success(array('customer' => $customer));
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: LOGOUT
    ═══════════════════════════════════════════════════════════════ */

    public function handle_logout() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');
        $this->clear_session();
        wp_send_json_success( array( 'logged_out' => true ) );
    }

    /** Sign out from the booking-page banner, then return to that same page. */
    public function handle_logout_return() {
        check_admin_referer( 'yatoon_portal_logout_return' );
        $fallback = home_url( '/' );
        $return   = esc_url_raw( wp_unslash( $_POST['return_url'] ?? $fallback ) );
        $return   = wp_validate_redirect( $return, $fallback );

        // Keep the redirect on this WordPress site even if a crafted form posts
        // a valid-looking external URL.
        if ( strtolower( (string) wp_parse_url( $return, PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) ) {
            $return = $fallback;
        }

        $this->clear_session();
        wp_safe_redirect( add_query_arg( 'yatoon_signed_out', time(), $return ) );
        exit;
    }
}
