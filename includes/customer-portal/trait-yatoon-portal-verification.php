<?php
/** Verified contact boundaries and social-account completion. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
trait YATOON_Portal_Verification {
    /**
     * Must a new account prove its phone with a text-message code?
     *
     * 4.9.0: follows the admin's SMS verification setting, which only applies
     * in Local mode (see YATOON_Phone::sms_otp_required()). When it is off the
     * phone is collected unverified and the email code proves the account.
     * Square and Vagaro keep their own customer verification. The one exception
     * is a site that turned email codes off and left text codes on: SMS is then
     * the only channel that can carry a registration code at all.
     */
    private function registration_sms_enabled() {
        if ( ! class_exists( 'YATOON_Twilio' ) || ! YATOON_Twilio::is_enabled() ) { return false; }
        if ( YATOON_Phone::sms_otp_required() ) { return true; }
        return '1' === (string) get_option( 'yatoon_portal_sms_login_enabled', '1' ) && '1' !== (string) get_option( 'yatoon_portal_email_login_enabled', '1' );
    }
    /** Has the signed-in customer already proved exactly this phone or email? Server session only. */
    public function session_has_verified_contact( $channel, $value ) {
        $proved = $this->current_verified_identity();
        if ( 'sms' === $channel ) {
            $a = YATOON_Request_Guard::normalize_phone_digits( $proved['phone'] ?? '' );
            $b = YATOON_Request_Guard::normalize_phone_digits( $value );
            return '' !== $a && hash_equals( $a, $b );
        }
        $a = strtolower( trim( (string) ( $proved['email'] ?? '' ) ) );
        return '' !== $a && hash_equals( $a, strtolower( trim( (string) $value ) ) );
    }
    private function registration_phone_required() {
        return $this->registration_sms_enabled() || '1' === (string) get_option( 'yatoon_portal_registration_phone_required', '1' );
    }
    private function phone_client_conflict( $phone, $own_id = 0, $verified_email = '' ) {
        if ( ! $phone ) { return false; }
        global $wpdb;
        $identity = array( 'phone' => $phone, 'verified_phone' => $phone );
        list( $where, $args ) = $this->local_customer_identity_clause( $identity, 'customer_email', 'customer_phone' );
        $rows = (array) yatoon_db_get_results( $this->prepare_local_customer_identity_query( "SELECT id,customer_email,customer_phone FROM {$wpdb->prefix}yatoon_clients WHERE {$where}", $args ) );
        foreach ( $rows as $row ) {
            // Completion may encounter duplicate historical rows for the same
            // proved email. Their phone is not another customer's identity.
            if ( $verified_email && strtolower( $verified_email ) === strtolower( trim( (string) ( $row->customer_email ?? '' ) ) ) ) { continue; }
            if ( absint( $row->id ) !== absint( $own_id ) && $this->phones_match( $phone, $row->customer_phone ?? '' ) ) { return true; }
        }
        return false;
    }
    /** Contact details are not authorization. Only the exact proved values may match records. */
    private function authorized_customer_identity( array $customer ) {
        if ( ! empty( $customer['needs_profile_completion'] ) ) { return array( 'email' => '', 'phone' => '' ); }
        $email = sanitize_email( $customer['email'] ?? '' );
        $phone = $this->normalize_phone( (string) ( $customer['phone'] ?? '' ) );
        return array(
            'email' => $email && strtolower( $email ) === strtolower( (string) ( $customer['verified_email'] ?? '' ) ) ? $email : '',
            'phone' => $phone && $phone === ( $customer['verified_phone'] ?? '' ) ? $phone : '',
        );
    }
    public function current_verified_identity() {
        $customer = $this->get_customer_session();
        return $customer ? $this->authorized_customer_identity( $customer ) : array( 'email' => '', 'phone' => '' );
    }
    public function external_customer_is_verified( array $record ) {
        return $this->session_has_verified_contact( 'email', $record['email_address'] ?? '' )
            || $this->session_has_verified_contact( 'sms', $record['phone_number'] ?? '' );
    }
    private function stamp_verified_contact( array $customer, $channel, $destination ) {
        $customer['auth_version'] = 2;
        $customer['verified_email'] = 'email' === $channel ? sanitize_email( $destination ) : '';
        $customer['verified_phone'] = 'sms' === $channel ? $this->normalize_phone( (string) $destination ) : '';
        return $customer;
    }
    private function social_verified_email( $provider, $subject, $email ) {
        if ( is_email( $email ) ) { return sanitize_email( $email ); }
        global $wpdb;
        $proof = yatoon_db_get_row( $wpdb->prepare( "SELECT verified_email FROM {$wpdb->prefix}yatoon_identity_links WHERE account_type='customer' AND provider='portal_contacts' AND provider_subject=%s LIMIT 1", $provider . ':' . $subject ) );
        return sanitize_email( $proof->verified_email ?? '' );
    }
    /** Revalidate old subject links before returning any customer profile fields. */
    private function social_profile_matches_verified_contact( $local, $provider, $subject, $email ) {
        if ( ! $local ) { return false; }
        if ( $email && strtolower( (string) $local->customer_email ) === strtolower( $email ) ) { return true; }
        global $wpdb;
        $proof = yatoon_db_get_row( $wpdb->prepare( "SELECT external_account_id FROM {$wpdb->prefix}yatoon_identity_links WHERE account_type='customer' AND provider='portal_contacts' AND provider_subject=%s LIMIT 1", $provider . ':' . $subject ) );
        $phone = $this->normalize_phone( (string) ( $proof->external_account_id ?? '' ) );
        return $phone && $this->phones_match( $phone, (string) ( $local->customer_phone ?? '' ) );
    }
    private function finish_social_identity( array $customer ) {
        global $wpdb;
        $customer = $this->stamp_verified_contact( $customer, 'email', $customer['_social_verified_email'] ?? $customer['email'] ?? '' );
        unset( $customer['_social_verified_email'] );
        if ( in_array( $customer['name'] ?? '', array( 'New Customer', 'Valued Customer' ), true ) ) { $customer['name'] = ''; }
        $subject = ( $customer['identity_provider'] ?? '' ) . ':' . ( $customer['identity_sub'] ?? '' );
        $proof = yatoon_db_get_row( $wpdb->prepare( "SELECT id,external_account_id,verified_email FROM {$wpdb->prefix}yatoon_identity_links WHERE account_type='customer' AND provider='portal_contacts' AND provider_subject=%s LIMIT 1", $subject ) );
        // Apple/Facebook may omit email on later callbacks. Persist only a proved
        // email under the provider's stable subject, never the form's contact email.
        if ( $customer['verified_email'] && ( $customer['identity_sub'] ?? '' ) ) {
            if ( $proof ) {
                if ( $customer['verified_email'] !== ( $proof->verified_email ?? '' ) ) {
                    yatoon_db_update( $wpdb->prefix . 'yatoon_identity_links', array( 'verified_email' => $customer['verified_email'] ), array( 'id' => absint( $proof->id ) ) );
                }
            } else {
                yatoon_db_insert( $wpdb->prefix . 'yatoon_identity_links', array( 'account_type' => 'customer', 'account_id' => absint( $customer['local_client_id'] ?? 0 ), 'provider' => 'portal_contacts', 'provider_subject' => $subject, 'verified_email' => $customer['verified_email'], 'external_account_id' => '', 'last_login_at' => current_time( 'mysql', true ) ) );
            }
        }
        $phone = $this->normalize_phone( (string) ( $customer['phone'] ?? '' ) );
        if ( $phone && $phone === ( $proof->external_account_id ?? '' ) ) { $customer['verified_phone'] = $phone; }
        $customer['needs_profile_completion'] = ( ! $customer['verified_email'] && ! $customer['verified_phone'] ) || ! is_email( $customer['email'] ?? '' ) || strlen( trim( $customer['name'] ?? '' ) ) < 2
            || ( $this->registration_phone_required() && ! $phone )
            || ( $this->registration_sms_enabled() && empty( $customer['verified_phone'] ) );
        return $customer;
    }
    private function validate_profile_fields( $name, $email, $phone_raw ) {
        $phone = $this->normalize_phone( $phone_raw );
        if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name ) ) < 2 ) {
            wp_send_json_error( array( 'message' => __( 'Please enter your name.', 'yatoon-booking-system' ) ) );
        }
        if ( ! is_email( $email ) ) { wp_send_json_error( array( 'message' => __( 'Please enter a valid email address.', 'yatoon-booking-system' ) ) ); }
        if ( ( '' !== $phone_raw && ! $phone ) || ( $this->registration_phone_required() && ! $phone ) ) {
            wp_send_json_error( array( 'message' => __( 'Please enter a valid phone number.', 'yatoon-booking-system' ) ) );
        }
        return $phone;
    }
    /** Called after verification, or after a social login whose email is already proved. */
    private function save_completed_profile( array $current, array $details ) {
        global $wpdb;
        $lock = YATOON_Reliability::lock( 'portal-registration' );
        if ( is_wp_error( $lock ) ) { wp_send_json_error( array( 'message' => $lock->get_error_message() ) ); }
        $id = absint( $current['local_client_id'] ?? 0 );
        $id = YATOON_Client_Merge::canonical( $id );
        if ( $id ) {
            $linked = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE id=%d LIMIT 1", $id ) );
            if ( ! $linked || ! $this->local_customer_row_matches( $linked, array_merge( $current, array( 'needs_profile_completion' => false ) ) ) ) { $id = 0; }
        }
        // Use server-held contact proof, never the submitted email alone. SMS
        // proves the phone only; it cannot claim an existing email profile.
        $proved = $this->authorized_customer_identity( array_merge( $current, $details, array( 'needs_profile_completion' => false ) ) );
        $owns_email = ! empty( $proved['email'] ) && strtolower( $proved['email'] ) === strtolower( $details['email'] );
        $email_matches = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_clients WHERE LOWER(customer_email)=LOWER(%s) ORDER BY id DESC", $details['email'] ) );
        // Keep a known subject-linked profile. If its link is missing, a proved
        // email can reuse the latest matching profile, as the portal already
        // does when displaying that email's customer record. Only this row is
        // updated: no historical rows, appointments or balances are merged.
        if ( ! $id && $owns_email && $email_matches ) { $id = absint( $email_matches[0]->id ); }
        foreach ( $email_matches as $match ) {
            if ( ! $owns_email && absint( $match->id ) !== $id ) { wp_send_json_error( array( 'code' => 'profile_email_conflict', 'message' => __( 'This email is linked to another customer profile. Use a different email or contact the business to link your profiles.', 'yatoon-booking-system' ) ) ); }
        }
        if ( ! empty( $details['phone'] ) ) {
            $other = $this->get_local_customer_by_phone( $details['phone'] );
            $same_email = $owns_email && $other && strtolower( $other['email'] ?? '' ) === strtolower( $proved['email'] );
            if ( $this->phone_client_conflict( $details['phone'], $id, $owns_email ? $proved['email'] : '' ) || ( $other && ! $same_email && absint( $other['local_client_id'] ?? 0 ) !== $id ) ) {
                wp_send_json_error( array( 'message' => __( 'An account already uses this phone number. Please sign in or use another number.', 'yatoon-booking-system' ) ) );
            }
        }
        $data = array( 'customer_name' => $details['name'], 'customer_email' => $details['email'], 'customer_phone' => $details['phone'] );
        if ( $id ) {
            $ok = yatoon_db_update( $wpdb->prefix . 'yatoon_clients', $data, array( 'id' => $id ) );
        } else {
            $ok = yatoon_db_insert( $wpdb->prefix . 'yatoon_clients', $data );
            $id = false === $ok ? 0 : absint( $wpdb->insert_id );
        }
        if ( false === $ok || ! $id ) { wp_send_json_error( array( 'message' => __( 'Your account could not be created. Please try again.', 'yatoon-booking-system' ) ) ); }
        $customer = array_merge( $current, $details, array( 'local_client_id' => $id, 'needs_profile_completion' => false, 'needs_account_link' => false, 'needs_square_link' => false ) );
        $customer['auth_version'] = 2;
        // Never retain proof when its contact value was edited.
        $identity = $this->authorized_customer_identity( $customer );
        $customer['verified_email'] = $identity['email'];
        $customer['verified_phone'] = $identity['phone'];
        $provider = sanitize_key( $customer['identity_provider'] ?? '' );
        $subject = sanitize_text_field( $customer['identity_sub'] ?? '' );
        if ( $provider && $subject ) {
            yatoon_db_update( $wpdb->prefix . 'yatoon_identity_links', array( 'account_id' => $id ), array( 'account_type' => 'customer', 'provider' => $provider, 'provider_subject' => $subject ) );
            if ( $customer['verified_phone'] || $customer['verified_email'] ) {
                $key = $provider . ':' . $subject;
                $proof_id = absint( yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_identity_links WHERE account_type='customer' AND provider='portal_contacts' AND provider_subject=%s LIMIT 1", $key ) ) );
                $proof = array( 'account_id' => $id, 'verified_email' => $customer['verified_email'], 'external_account_id' => $customer['verified_phone'], 'last_login_at' => current_time( 'mysql', true ) );
                $proof_ok = $proof_id ? yatoon_db_update( $wpdb->prefix . 'yatoon_identity_links', $proof, array( 'id' => $proof_id ) )
                    : yatoon_db_insert( $wpdb->prefix . 'yatoon_identity_links', array_merge( $proof, array( 'account_type' => 'customer', 'provider' => 'portal_contacts', 'provider_subject' => $key ) ) );
                if ( false === $proof_ok ) { wp_send_json_error( array( 'message' => __( 'Profile could not be saved. Please try again.', 'yatoon-booking-system' ) ) ); }
            }
        }
        YATOON_Reliability::unlock( $lock );
        $this->set_customer_session( $customer );
        return $customer;
    }
    public function handle_complete_profile() {
        check_ajax_referer( 'yatoon_portal_nonce', 'nonce' );
        $current = $this->get_customer_session();
        if ( ! $current || ! in_array( $current['identity_provider'] ?? '', array( 'google', 'apple', 'facebook' ), true ) ) { wp_send_json_error( array( 'code' => 'not_logged_in' ) ); }
        $name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
        $email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
        $phone = $this->validate_profile_fields( $name, $email, sanitize_text_field( wp_unslash( $_POST['phone'] ?? '' ) ) );
        if ( $this->registration_sms_enabled() || strtolower( $email ) !== strtolower( $current['verified_email'] ?? '' ) ) {
            wp_send_json_error( array( 'message' => __( 'Please verify your contact details with a code.', 'yatoon-booking-system' ) ) );
        }
        $customer = $this->save_completed_profile( $current, array( 'name' => $name, 'email' => $email, 'phone' => $phone ) );
        wp_send_json_success( array( 'customer' => $customer ) );
    }
}
