<?php
/**
 * Passkey sign-in for the customer portal.
 *
 * A signed-in customer whose email or phone has been proved adds a passkey
 * from the portal. The passkey is bound to that proved contact: signing in
 * with it restores the same verified portal session, with no code to type.
 * Only the public key is stored (options, not autoloaded, and kept out of
 * settings backups); the private key never leaves the customer's device.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Portal_Passkeys {

    /** Set by rotate_portal_session(); the next saved session is a fresh sign-in. */
    private $passkey_fresh_login = false;

    private static $passkey_max   = 10;
    private static $challenge_ttl = 300;

    public static function passkeys_enabled() {
        return '1' === (string) get_option( 'yatoon_portal_passkeys_enabled', '1' )
            && class_exists( 'YATOON_WebAuthn' )
            && YATOON_WebAuthn::secure_site()
            && function_exists( 'openssl_verify' );
    }

    private function register_passkey_hooks() {
        foreach ( array( 'status', 'login_options', 'login', 'register_options', 'register', 'delete' ) as $step ) {
            add_action( 'wp_ajax_yatoon_portal_passkey_' . $step, array( $this, 'handle_passkey_' . $step ) );
            add_action( 'wp_ajax_nopriv_yatoon_portal_passkey_' . $step, array( $this, 'handle_passkey_' . $step ) );
        }
        add_action( 'yatoon_client_erased', array( $this, 'erase_client_passkeys' ) );
    }

    /* ── Ownership and storage ───────────────────────────────────────── */

    /** Fields of a session that never belong in the stored copy. */
    private static function passkey_volatile_keys() {
        return array( 'passkey_offer' );
    }

    /**
     * The proved contact a passkey belongs to, or '' when the session cannot hold one.
     * A passkey is only ever bound to an email or phone the customer proved.
     */
    private function passkey_owner( $customer ) {
        if ( ! is_array( $customer ) || 2 !== (int) ( $customer['auth_version'] ?? 0 ) || ! empty( $customer['needs_profile_completion'] ) ) {
            return '';
        }
        $proved = $this->authorized_customer_identity( $customer );
        if ( '' !== $proved['email'] ) {
            return 'e:' . strtolower( $proved['email'] );
        }
        if ( '' !== $proved['phone'] ) {
            return 'p:' . $proved['phone'];
        }
        return '';
    }

    private static function passkey_owner_option( $owner ) {
        return 'yatoon_passkey_o_' . hash( 'sha256', $owner );
    }

    private static function passkey_cred_option( $id ) {
        return 'yatoon_passkey_c_' . hash( 'sha256', $id );
    }

    /** Owner record: { handle, creds: [ credential id, ... ] }. */
    private static function passkey_owner_record( $owner, $create = false ) {
        $record = get_option( self::passkey_owner_option( $owner ), array() );
        $record = is_array( $record ) ? $record : array();
        if ( empty( $record['handle'] ) && $create ) {
            $record['handle'] = YATOON_WebAuthn::b64u_encode( random_bytes( 32 ) );
        }
        $record['creds'] = array_values( array_filter( (array) ( $record['creds'] ?? array() ), 'is_string' ) );
        return $record;
    }

    private static function save_passkey_owner_record( $owner, array $record ) {
        if ( empty( $record['creds'] ) ) {
            delete_option( self::passkey_owner_option( $owner ) );
            return;
        }
        update_option( self::passkey_owner_option( $owner ), $record, false );
    }

    private static function passkey_cred( $id ) {
        $data = get_option( self::passkey_cred_option( $id ), array() );
        return is_array( $data ) && ! empty( $data['pem'] ) ? $data : null;
    }

    private static function passkey_public_list( $owner ) {
        $out = array();
        foreach ( self::passkey_owner_record( $owner )['creds'] as $id ) {
            $data = self::passkey_cred( $id );
            if ( ! $data ) {
                continue;
            }
            $out[] = array(
                'id'       => $id,
                'label'    => (string) ( $data['label'] ?? '' ),
                'created'  => gmdate( 'c', (int) ( $data['created'] ?? 0 ) ),
                'lastUsed' => empty( $data['used'] ) ? '' : gmdate( 'c', (int) $data['used'] ),
            );
        }
        return $out;
    }

    private static function passkey_snapshot( array $customer ) {
        foreach ( self::passkey_volatile_keys() as $key ) {
            unset( $customer[ $key ] );
        }
        return $customer;
    }

    /** Keep stored sessions current when the signed-in profile changes (name, linked records). */
    private function passkey_session_saved( array $customer ) {
        $owner = $this->passkey_owner( $customer );
        if ( '' === $owner ) {
            return;
        }
        foreach ( self::passkey_owner_record( $owner )['creds'] as $id ) {
            $data = self::passkey_cred( $id );
            $snapshot = self::passkey_snapshot( $customer );
            if ( $data && ( $data['owner'] ?? '' ) === $owner && ( $data['snapshot'] ?? null ) !== $snapshot ) {
                $data['snapshot'] = $snapshot;
                update_option( self::passkey_cred_option( $id ), $data, false );
            }
        }
    }

    /** A client profile was erased: its passkeys go too. */
    public function erase_client_passkeys( $client_id ) {
        global $wpdb;
        $row = yatoon_db_get_row( $wpdb->prepare( "SELECT customer_email,customer_phone FROM {$wpdb->prefix}yatoon_clients WHERE id=%d LIMIT 1", absint( $client_id ) ) );
        if ( ! $row ) {
            return;
        }
        $owners = array();
        if ( is_email( $row->customer_email ?? '' ) ) {
            $owners[] = 'e:' . strtolower( sanitize_email( $row->customer_email ) );
        }
        $phone = $this->normalize_phone( (string) ( $row->customer_phone ?? '' ) );
        if ( $phone ) {
            $owners[] = 'p:' . $phone;
        }
        foreach ( $owners as $owner ) {
            foreach ( self::passkey_owner_record( $owner )['creds'] as $id ) {
                delete_option( self::passkey_cred_option( $id ) );
            }
            delete_option( self::passkey_owner_option( $owner ) );
        }
    }

    /* ── Challenges ──────────────────────────────────────────────────── */

    private static function issue_passkey_challenge( $ceremony, $owner = '' ) {
        $token     = YATOON_WebAuthn::b64u_encode( random_bytes( 24 ) );
        $challenge = YATOON_WebAuthn::b64u_encode( random_bytes( 32 ) );
        set_transient( 'yatoon_pk_ch_' . $token, array( 'challenge' => $challenge, 'ceremony' => $ceremony, 'owner' => $owner ), self::$challenge_ttl );
        return array( $token, $challenge );
    }

    /** Each challenge works once: it is removed as soon as it is read. */
    private static function take_passkey_challenge( $token, $ceremony, $owner = '' ) {
        if ( ! is_string( $token ) || ! preg_match( '/^[A-Za-z0-9_-]{32}$/D', $token ) ) {
            return null;
        }
        $stored = get_transient( 'yatoon_pk_ch_' . $token );
        delete_transient( 'yatoon_pk_ch_' . $token );
        if ( ! is_array( $stored ) || ( $stored['ceremony'] ?? '' ) !== $ceremony || ! hash_equals( (string) ( $stored['owner'] ?? '' ), (string) $owner ) ) {
            return null;
        }
        return (string) $stored['challenge'];
    }

    /* ── AJAX ────────────────────────────────────────────────────────── */

    private function passkey_guard() {
        check_ajax_referer( 'yatoon_portal_nonce', 'nonce' );
        if ( ! self::passkeys_enabled() ) {
            wp_send_json_error( array( 'message' => __( 'Passkey sign-in is not available on this site.', 'yatoon-booking-system' ) ) );
        }
    }

    private static function passkey_post( $key ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in passkey_guard().
        return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
    }

    /** Owner of the signed-in session, or an error response for anyone else. */
    private function passkey_signed_in_owner() {
        $owner = $this->passkey_owner( $this->get_customer_session() );
        if ( '' === $owner ) {
            wp_send_json_error( array( 'message' => __( 'Please sign in to your account first.', 'yatoon-booking-system' ), 'code' => 'not_logged_in' ) );
        }
        return $owner;
    }

    /** Passkeys of the signed-in customer, plus a one-time offer right after a sign-in. */
    public function handle_passkey_status() {
        $this->passkey_guard();
        $customer = $this->get_customer_session();
        $owner    = $this->passkey_owner( $customer );
        if ( '' === $owner ) {
            wp_send_json_success( array( 'eligible' => false, 'passkeys' => array(), 'offer' => false ) );
        }
        $offer = ! empty( $customer['passkey_offer'] );
        if ( $offer ) {
            unset( $customer['passkey_offer'] );
            $this->set_customer_session( $customer );
        }
        wp_send_json_success( array( 'eligible' => true, 'passkeys' => self::passkey_public_list( $owner ), 'offer' => $offer ) );
    }

    public function handle_passkey_login_options() {
        $this->passkey_guard();
        list( $token, $challenge ) = self::issue_passkey_challenge( 'get' );
        wp_send_json_success( array(
            'token'     => $token,
            'publicKey' => array(
                'challenge'        => $challenge,
                'rpId'             => YATOON_WebAuthn::rp_id(),
                'timeout'          => 120000,
                'userVerification' => 'required',
                'allowCredentials' => array(),
            ),
        ) );
    }

    public function handle_passkey_login() {
        $this->passkey_guard();
        $failed = __( 'That passkey could not be used. Please sign in another way.', 'yatoon-booking-system' );
        $ip     = $this->get_request_ip();
        if ( YATOON_Request_Guard::consume_counter( 'yatoon_pk_login_' . md5( $ip ), 15 * MINUTE_IN_SECONDS ) > 30 ) {
            wp_send_json_error( array( 'message' => __( 'Too many sign-in attempts. Please wait a few minutes and try again.', 'yatoon-booking-system' ) ) );
        }
        $challenge = self::take_passkey_challenge( self::passkey_post( 'token' ), 'get' );
        if ( null === $challenge ) {
            wp_send_json_error( array( 'message' => __( 'The sign-in request expired. Please try again.', 'yatoon-booking-system' ) ) );
        }
        $id        = self::passkey_post( 'id' );
        $client    = YATOON_WebAuthn::b64u_decode( self::passkey_post( 'clientDataJSON' ) );
        $auth_data = YATOON_WebAuthn::b64u_decode( self::passkey_post( 'authenticatorData' ) );
        $signature = YATOON_WebAuthn::b64u_decode( self::passkey_post( 'signature' ) );
        $handle    = self::passkey_post( 'userHandle' );
        $data      = ( strlen( $id ) <= 1400 && null !== YATOON_WebAuthn::b64u_decode( $id ) ) ? self::passkey_cred( $id ) : null;
        if ( null === $client || null === $auth_data || null === $signature || ! $data ) {
            wp_send_json_error( array( 'message' => __( 'This passkey is no longer linked to an account here. Please sign in another way, then add it again.', 'yatoon-booking-system' ) ) );
        }
        $owner  = (string) ( $data['owner'] ?? '' );
        $record = '' !== $owner ? self::passkey_owner_record( $owner ) : array( 'creds' => array() );
        if ( ! in_array( $id, $record['creds'], true ) || ( '' !== $handle && ! hash_equals( (string) ( $record['handle'] ?? '' ), $handle ) ) ) {
            wp_send_json_error( array( 'message' => $failed ) );
        }
        $count = YATOON_WebAuthn::verify_assertion( $challenge, $client, $auth_data, $signature, (string) $data['pem'], (int) ( $data['count'] ?? 0 ), YATOON_WebAuthn::rp_id(), YATOON_WebAuthn::origins() );
        if ( is_wp_error( $count ) ) {
            wp_send_json_error( array( 'message' => $failed ) );
        }
        $customer = is_array( $data['snapshot'] ?? null ) ? $data['snapshot'] : array();
        if ( $this->passkey_owner( $customer ) !== $owner ) {
            wp_send_json_error( array( 'message' => $failed ) );
        }
        $customer = $this->passkey_refresh_records( $customer );

        $data['count'] = $count;
        $data['used']  = time();
        update_option( self::passkey_cred_option( $id ), $data, false );

        // A passkey sign-in is a sign-in: retire any token the browser carried before.
        $this->rotate_portal_session();
        $this->passkey_fresh_login = false;
        $this->set_customer_session( $customer );
        wp_send_json_success( array( 'customer' => $customer ) );
    }

    /**
     * Square may hold new customer records for the proved contact since the
     * passkey was added. Add them, exactly as a code sign-in would find them.
     */
    private function passkey_refresh_records( array $customer ) {
        if ( $this->is_local_only_mode() || ! class_exists( 'YATOON_Square_API' ) ) {
            return $customer;
        }
        $proved = $this->authorized_customer_identity( $customer );
        $result = '' !== $proved['email'] ? $this->square_api->search_customers( $proved['email'], null ) : $this->square_api->search_customers( null, $proved['phone'] );
        if ( is_wp_error( $result ) || empty( $result['customers'] ) ) {
            return $customer;
        }
        $ids = (array) ( $customer['all_square_ids'] ?? array() );
        foreach ( (array) $result['customers'] as $candidate ) {
            if ( ! empty( $candidate['id'] ) ) {
                $ids[] = sanitize_text_field( $candidate['id'] );
            }
        }
        $customer['all_square_ids'] = array_values( array_unique( array_filter( $ids ) ) );
        if ( empty( $customer['square_id'] ) && $customer['all_square_ids'] ) {
            $customer['square_id'] = $customer['all_square_ids'][0];
        }
        return $customer;
    }

    public function handle_passkey_register_options() {
        $this->passkey_guard();
        $owner  = $this->passkey_signed_in_owner();
        $record = self::passkey_owner_record( $owner, true );
        if ( count( $record['creds'] ) >= self::$passkey_max ) {
            wp_send_json_error( array( 'message' => __( 'You already have the maximum number of passkeys. Remove one first.', 'yatoon-booking-system' ) ) );
        }
        update_option( self::passkey_owner_option( $owner ), $record, false ); // Keeps the handle stable before the first key exists.
        $customer = $this->get_customer_session();
        list( $token, $challenge ) = self::issue_passkey_challenge( 'create', $owner );
        $exclude = array();
        foreach ( $record['creds'] as $id ) {
            $exclude[] = array( 'type' => 'public-key', 'id' => $id );
        }
        $business = trim( (string) get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ) );
        $account  = substr( $owner, 2 );
        wp_send_json_success( array(
            'token'     => $token,
            'publicKey' => array(
                'challenge'              => $challenge,
                'rp'                     => array( 'id' => YATOON_WebAuthn::rp_id(), 'name' => '' !== $business ? $business : YATOON_WebAuthn::rp_id() ),
                'user'                   => array(
                    'id'          => $record['handle'],
                    'name'        => $account,
                    'displayName' => trim( (string) ( $customer['name'] ?? '' ) ) ?: $account,
                ),
                'pubKeyCredParams'       => array( array( 'type' => 'public-key', 'alg' => -7 ), array( 'type' => 'public-key', 'alg' => -257 ) ),
                'timeout'                => 120000,
                'attestation'            => 'none',
                'excludeCredentials'     => $exclude,
                'authenticatorSelection' => array( 'residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required' ),
            ),
        ) );
    }

    public function handle_passkey_register() {
        $this->passkey_guard();
        $owner     = $this->passkey_signed_in_owner();
        $challenge = self::take_passkey_challenge( self::passkey_post( 'token' ), 'create', $owner );
        if ( null === $challenge ) {
            wp_send_json_error( array( 'message' => __( 'The request expired. Please try again.', 'yatoon-booking-system' ) ) );
        }
        $client      = YATOON_WebAuthn::b64u_decode( self::passkey_post( 'clientDataJSON' ) );
        $attestation = YATOON_WebAuthn::b64u_decode( self::passkey_post( 'attestationObject' ) );
        if ( null === $client || null === $attestation ) {
            wp_send_json_error( array( 'message' => __( 'This device could not create a passkey. Please try again or use another device.', 'yatoon-booking-system' ) ) );
        }
        $result = YATOON_WebAuthn::verify_registration( $challenge, $client, $attestation, YATOON_WebAuthn::rp_id(), YATOON_WebAuthn::origins() );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => __( 'This device could not create a passkey. Please try again or use another device.', 'yatoon-booking-system' ) ) );
        }
        $id     = YATOON_WebAuthn::b64u_encode( $result['id'] );
        $record = self::passkey_owner_record( $owner, true );
        if ( in_array( $id, $record['creds'], true ) || self::passkey_cred( $id ) ) {
            wp_send_json_error( array( 'message' => __( 'This device already has a passkey for your account.', 'yatoon-booking-system' ) ) );
        }
        if ( count( $record['creds'] ) >= self::$passkey_max ) {
            wp_send_json_error( array( 'message' => __( 'You already have the maximum number of passkeys. Remove one first.', 'yatoon-booking-system' ) ) );
        }
        $label = substr( preg_replace( '/[^\p{L}\p{N} ._()-]/u', '', self::passkey_post( 'label' ) ), 0, 40 );
        update_option( self::passkey_cred_option( $id ), array(
            'owner'    => $owner,
            'pem'      => $result['pem'],
            'count'    => (int) $result['count'],
            'label'    => '' !== trim( $label ) ? trim( $label ) : __( 'Passkey', 'yatoon-booking-system' ),
            'created'  => time(),
            'used'     => 0,
            'snapshot' => self::passkey_snapshot( (array) $this->get_customer_session() ),
        ), false );
        $record['creds'][] = $id;
        self::save_passkey_owner_record( $owner, $record );
        wp_send_json_success( array( 'passkeys' => self::passkey_public_list( $owner ) ) );
    }

    public function handle_passkey_delete() {
        $this->passkey_guard();
        $owner  = $this->passkey_signed_in_owner();
        $id     = self::passkey_post( 'id' );
        $record = self::passkey_owner_record( $owner );
        if ( in_array( $id, $record['creds'], true ) ) {
            delete_option( self::passkey_cred_option( $id ) );
            $record['creds'] = array_values( array_diff( $record['creds'], array( $id ) ) );
            self::save_passkey_owner_record( $owner, $record );
        }
        wp_send_json_success( array( 'passkeys' => self::passkey_public_list( $owner ) ) );
    }

    /* ── Front end ───────────────────────────────────────────────────── */

    private function enqueue_passkey_assets() {
        if ( ! self::passkeys_enabled() ) {
            return;
        }
        $js  = SBS_PLUGIN_DIR . 'assets/js/yatoon-passkeys' . YATOON_ASSET_SUFFIX . '.js';
        $css = SBS_PLUGIN_DIR . 'assets/css/yatoon-passkeys' . YATOON_ASSET_SUFFIX . '.css';
        wp_enqueue_style( 'yatoon-passkeys', SBS_PLUGIN_URL . 'assets/css/yatoon-passkeys' . YATOON_ASSET_SUFFIX . '.css', array( 'sbs-portal-css' ), SBS_VERSION . '.' . ( is_file( $css ) ? (string) filemtime( $css ) : '0' ) );
        wp_style_add_data( 'yatoon-passkeys', 'rtl', 'replace' );
        wp_enqueue_script( 'yatoon-passkeys', SBS_PLUGIN_URL . 'assets/js/yatoon-passkeys' . YATOON_ASSET_SUFFIX . '.js', array( 'sbs-portal-js', 'wp-i18n' ), SBS_VERSION . '.' . ( is_file( $js ) ? (string) filemtime( $js ) : '0' ), true );
        yatoon_set_script_i18n( 'yatoon-passkeys' );
    }
}
