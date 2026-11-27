<?php
/**
 * Portal session and customer auth cookie handling.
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

trait YATOON_Portal_Session {

    public static function get_instance() {
        return self::$instance;
    }

    /**
     * Resolve the public customer-account page without requiring the merchant
     * to copy its URL into a second settings field.
     */
    public static function portal_url() {
        $configured = trim( (string) get_option( 'yatoon_portal_url', '' ) );
        if ( $configured ) {
            return esc_url_raw( $configured );
        }

        $page_id = absint( get_option( 'yatoon_portal_page_id', 0 ) );
        if ( $page_id && 'publish' === get_post_status( $page_id ) ) {
            return esc_url_raw( get_permalink( $page_id ) );
        }

        global $wpdb;
        $like = '%' . $wpdb->esc_like( '[yatoon_customer_portal' ) . '%';
        $page_id = absint( yatoon_db_get_var( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type='page' AND post_status='publish' AND post_content LIKE %s ORDER BY ID ASC LIMIT 1",
            $like
        ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( $page_id ) {
            update_option( 'yatoon_portal_page_id', $page_id, false );
            return esc_url_raw( get_permalink( $page_id ) );
        }

        return '';
    }

    /** Resolve the customer before a theme or page builder sends HTML. */
    public function bootstrap_session() {
        // Restore the customer from the signed cookie. Kept as a public method
        // with the same name because class-yatoon-frontend.php calls it.
        $this->get_customer_session();
    }

    /**
     * 4.6.2: the equivalent of the session_regenerate_id( true ) that used to
     * guard every login point against session fixation.
     *
     * persist_customer_auth() reuses whatever token the browser already
     * presents, so without this a token planted before sign-in would survive
     * into the authenticated session -- the same fixation hole regenerating
     * the id was there to close. Revoking first forces a brand-new token, and
     * the pre-login handle is retired with it.
     */
    private function rotate_portal_session() {
        $this->clear_customer_auth();
        $this->clear_pending_login();
        $this->clear_portal_session_id();
        unset( $this->customer_cache[ get_current_blog_id() ] );
        // Every caller is a sign-in; the session saved next may be offered a passkey.
        $this->passkey_fresh_login = true;
    }

    /**
     * Signed, opaque, pre-login browser handle. Returns '' when the browser
     * presents none and $create is false, so read paths never set a cookie.
     */
    private function portal_session_id( $create = false ) {
        $name = self::portal_cookie_name( self::SID_COOKIE );
        $raw = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
        if ( $raw && 1 === substr_count( $raw, '.' ) ) {
            list( $sid, $signature ) = explode( '.', $raw, 2 );
            if ( preg_match( '/^[A-Za-z0-9]{32}$/', $sid )
                && preg_match( '/^[a-f0-9]{64}$/', $signature )
                && hash_equals( self::portal_cookie_signature( $sid ), $signature ) ) {
                return $sid;
            }
        }
        return $create ? $this->issue_portal_session_id() : '';
    }

    private function issue_portal_session_id() {
        $sid   = wp_generate_password( 32, false, false );
        $value = $sid . '.' . self::portal_cookie_signature( $sid );
        $this->set_portal_cookie( self::SID_COOKIE, $value, time() + self::PENDING_TTL );
        // Visible to the rest of this same request, exactly as the auth cookie is.
        $_COOKIE[ self::portal_cookie_name( self::SID_COOKIE ) ] = $value;
        return $sid;
    }

    private function clear_portal_session_id() {
        $this->set_portal_cookie( self::SID_COOKIE, '', time() - HOUR_IN_SECONDS );
        unset( $_COOKIE[ self::portal_cookie_name( self::SID_COOKIE ) ] );
    }

    private static function portal_cookie_name( $name ) {
        return is_multisite() ? $name . '_' . get_current_blog_id() : $name;
    }

    private static function portal_cookie_signature( $token ) {
        $value = is_multisite() ? get_current_blog_id() . ':' . $token : $token;
        return hash_hmac( 'sha256', $value, wp_salt( 'auth' ) );
    }

    private static function portal_cookie_path() {
        if ( ! is_multisite() ) {
            return '/';
        }
        $home = trailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
        $site = trailingslashit( (string) wp_parse_url( site_url( '/' ), PHP_URL_PATH ) );
        while ( 0 !== strpos( $site, $home ) ) {
            $home = trailingslashit( dirname( untrailingslashit( $home ) ) );
        }
        return $home;
    }

    /** One place for the cookie flags both portal cookies share. */
    private function set_portal_cookie( $name, $value, $expires ) {
        if ( headers_sent() ) {
            return;
        }
        setcookie(
            self::portal_cookie_name( $name ),
            $value,
            array(
                'expires'  => $expires,
                'path'     => self::portal_cookie_path(),
                'domain'   => ! is_multisite() && defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            )
        );
    }

    /**
     * 4.6.2: the pending-login bag that used to live in four $_SESSION keys.
     * Server-side in a transient, keyed by the signed handle above, so the
     * browser still holds nothing but an unguessable token.
     */
    private function pending_login_state() {
        $sid = $this->portal_session_id();
        if ( ! $sid ) {
            return array();
        }
        $state = get_transient( self::PENDING_PREFIX . hash( 'sha256', $sid ) );
        return is_array( $state ) ? $state : array();
    }

    /** Merge changes into the pending bag; a null value removes that key. */
    private function update_pending_login( array $changes ) {
        $state = $this->pending_login_state();
        foreach ( $changes as $key => $value ) {
            if ( null === $value ) {
                unset( $state[ $key ] );
                continue;
            }
            $state[ $key ] = $value;
        }
        $sid = $this->portal_session_id( true );
        set_transient( self::PENDING_PREFIX . hash( 'sha256', $sid ), $state, self::PENDING_TTL );
    }

    /** Create a short-lived, opaque and single-use customer login handoff. */
    public function create_login_handoff( array $customer ) {
        if ( empty( $customer ) ) {
            return '';
        }
        $token = wp_generate_password( 48, false, false );
        set_transient(
            self::HANDOFF_PREFIX . hash( 'sha256', $token ),
            array( 'customer' => $customer, 'created_at' => time() ),
            self::HANDOFF_TTL
        );
        return $token;
    }

    /**
     * Complete OAuth login on the actual booking/account page, then remove
     * the one-time credential from the address bar before rendering HTML.
     */
    public function consume_login_handoff() {
        if ( is_admin() || wp_doing_ajax() || empty( $_GET['yatoon_customer_handoff'] ) ) {
            return;
        }
        $token = sanitize_text_field( wp_unslash( $_GET['yatoon_customer_handoff'] ) );
        if ( ! preg_match( '/^[A-Za-z0-9]{48}$/', $token ) ) {
            return;
        }
        $key = self::HANDOFF_PREFIX . hash( 'sha256', $token );
        $payload = get_transient( $key );
        delete_transient( $key );
        if ( ! is_array( $payload ) || empty( $payload['customer'] ) || ! is_array( $payload['customer'] ) ) {
            return;
        }

        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin interoperability constant.
            define( 'DONOTCACHEPAGE', true );
        }
        // 4.6.2: was start_session() + session_regenerate_id(); the handoff is
        // a login, so it still retires any pre-existing token first.
        $this->rotate_portal_session();
        $this->set_customer_session( $payload['customer'] );

        $clean_url = remove_query_arg( 'yatoon_customer_handoff' );
        wp_safe_redirect( $clean_url );
        exit;
    }

    private function set_customer_session( array $customer ) {
        // 4.6.2: the session copy became a plain property. The signed cookie
        // plus transient written by persist_customer_auth() was already what
        // carried the login between requests, so nobody is signed out by this.
        if ( $this->passkey_fresh_login ) {
            $this->passkey_fresh_login = false;
            if ( self::passkeys_enabled() ) {
                $customer['passkey_offer'] = 1;
            }
        }
        $this->customer_cache[ get_current_blog_id() ] = $customer;
        $this->persist_customer_auth( $customer );
        $this->passkey_session_saved( $customer );
    }

    private function get_customer_session() {
        // 4.6.2: request-scoped cache in place of $_SESSION[ SESSION_KEY ].
        // Same purpose it always served -- this method is called a dozen times
        // per request and must not re-read the transient every time.
        $site_id = get_current_blog_id();
        $cached = $this->customer_cache[ $site_id ] ?? null;
        if ( is_array( $cached ) && 2 === (int) ( $cached['auth_version'] ?? 0 ) ) {
            return $cached;
        }

        $token = $this->validated_customer_auth_token();
        if ( ! $token ) {
            return null;
        }
        $customer = get_transient( self::AUTH_PREFIX . hash( 'sha256', $token ) );
        if ( ! is_array( $customer ) || empty( $customer ) ) {
            $this->clear_customer_auth();
            return null;
        }
        // Old sessions did not distinguish proved contacts from form details.
        if ( 2 !== (int) ( $customer['auth_version'] ?? 0 ) ) {
            $this->clear_customer_auth();
            return null;
        }

        // 4.6.2: hold it for the rest of this request while keeping the
        // signed, opaque cookie as the cross-request source of truth.
        $this->customer_cache[ get_current_blog_id() ] = $customer;
        return $customer;
    }

    /** Return a valid opaque customer token from the signed browser cookie. */
    private function validated_customer_auth_token() {
        $name = self::portal_cookie_name( self::AUTH_COOKIE );
        $raw = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
        if ( ! $raw || 1 !== substr_count( $raw, '.' ) ) {
            return '';
        }
        list( $token, $signature ) = explode( '.', $raw, 2 );
        if ( ! preg_match( '/^[A-Za-z0-9]{48}$/', $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $signature ) ) {
            return '';
        }
        $expected = self::portal_cookie_signature( $token );
        return hash_equals( $expected, $signature ) ? $token : '';
    }

    /** Persist only an opaque signed token in the browser; identity stays server-side. */
    private function persist_customer_auth( array $customer ) {
        $token = $this->validated_customer_auth_token();
        if ( ! $token ) {
            $token = wp_generate_password( 48, false, false );
        }
        $signature = self::portal_cookie_signature( $token );
        $value = $token . '.' . $signature;
        set_transient( self::AUTH_PREFIX . hash( 'sha256', $token ), $customer, self::AUTH_TTL );
        $this->set_portal_cookie( self::AUTH_COOKIE, $value, time() + self::AUTH_TTL );
        // The OAuth callback and any same-request rendering can see it too.
        $_COOKIE[ self::portal_cookie_name( self::AUTH_COOKIE ) ] = $value;
    }

    /** Revoke the durable customer token and expire it on every customer page. */
    private function clear_customer_auth() {
        $token = $this->validated_customer_auth_token();
        if ( $token ) {
            delete_transient( self::AUTH_PREFIX . hash( 'sha256', $token ) );
        }
        $this->set_portal_cookie( self::AUTH_COOKIE, '', time() - HOUR_IN_SECONDS );
        unset( $_COOKIE[ self::portal_cookie_name( self::AUTH_COOKIE ) ] );
    }

    /** Return the verified portal identity for booking-form prefill. */
    public function current_customer() {
        return $this->get_customer_session();
    }

    /**
     * Sign the customer out.
     *
     * 4.6.2: the old body emptied $_SESSION, expired the PHPSESSID cookie on
     * every plausible path and called session_destroy(). None of that is
     * needed once the identity no longer lives in a PHP session: revoking the
     * auth token deletes the server-side transient the cookie points at, so
     * even a replayed cookie resolves to nothing. A PHPSESSID left in a
     * browser from before the upgrade is inert -- this plugin no longer reads
     * it, and PHP's own garbage collection retires it.
     */
    private function clear_session() {
        $this->clear_customer_auth();
        $this->clear_pending_login();
        $this->clear_portal_session_id();
        unset( $this->customer_cache[ get_current_blog_id() ] );
    }

    private function get_request_ip() {
        return sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) );
    }

    private function get_otp_verify_key( $phone ) {
        // 4.6.2: session_id() -> the signed pre-login handle, which is what
        // that call was really standing in for: a per-browser value that
        // exists before sign-in. Created on demand so a browser mid-login
        // counts its own failed attempts rather than sharing a bucket.
        return self::OTP_PREFIX . 'verify_' . md5( $phone . '|' . $this->get_request_ip() . '|' . $this->portal_session_id( true ) );
    }

    /**
     * 4.6.2: dropping the four $_SESSION keys became dropping the one
     * transient that replaced them; the handle cookie itself is left in place
     * so an immediate retry does not need a new one.
     */
    private function clear_pending_login() {
        $sid = $this->portal_session_id();
        if ( $sid ) {
            delete_transient( self::PENDING_PREFIX . hash( 'sha256', $sid ) );
        }
    }
}
