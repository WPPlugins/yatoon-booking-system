<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
/**
 * Manage-link tokens and the page they resolve to.
 *
 * Extracted from class-yatoon-manage-booking.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait Yatoon_Manage_Tokens {

    public static function get_instance() {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function get_request_token() {
        $token = sanitize_text_field( wp_unslash( $_GET['yatoon_token'] ?? '' ) );
        if ( empty( $token ) ) {
            $token = sanitize_text_field( wp_unslash( $_GET['token'] ?? '' ) );
        }
        return $token;
    }

    // --- Token helpers -------------------------------------------------------

    /**
     * Generate and save a manage token for a booking.
     * Called right after a booking is created.
     *
     * @param int|string $booking_id  DB row id
     * @return string  The generated token
     */
    public static function create_token( $booking_id ) {
        // Generate manage token for all booking modes (local, Square, Vagaro)
        global $wpdb;
        $token   = bin2hex( random_bytes( 24 ) ); // 48-char hex
        // A blank settings submission can persist this option as 0 even
        // though the HTML field has min=1. Never create an immediately
        // expired link; keep the server-side contract within the UI limits.
        $days    = intval( get_option( 'yatoon_manage_token_days', 7 ) );
        $days    = ( $days >= 1 && $days <= 30 ) ? $days : 7;
        // NOTE: deliberately UTC. This value is read back with strtotime()
        // (line ~218), which also parses in PHP's default zone, so writing
        // and reading agree. Switching only this side to site-local time
        // would shift every manage-link expiry by the site's UTC offset.
        $expires = gmdate( 'Y-m-d H:i:s', strtotime( "+{$days} days" ) );

        yatoon_db_update(
            $wpdb->prefix . 'yatoon_bookings',
            array(
                'manage_token'         => $token,
                'manage_token_expires' => $expires,
            ),
            array( 'id' => intval( $booking_id ) ),
            array( '%s', '%s' ),
            array( '%d' )
        );

        return $token;
    }

    /**
     * Build the manage-booking URL for a token.
     */
    public static function get_manage_url( $token ) {
        $base = self::get_manage_page_url();
        return add_query_arg( 'yatoon_token', rawurlencode( $token ), $base );
    }

    public static function get_manage_page_url() {
        $page_id = intval( get_option( 'yatoon_manage_booking_page_id', 0 ) );
        if ( $page_id > 0 && get_post_status( $page_id ) ) {
            $url = get_permalink( $page_id );
            if ( $url ) {
                return $url;
            }
        }

        $page_id = self::find_manage_page_id();
        if ( $page_id > 0 ) {
            update_option( 'yatoon_manage_booking_page_id', $page_id );
            $url = get_permalink( $page_id );
            if ( $url ) {
                return $url;
            }
        }

        return home_url( '/' );
    }

    private static function find_manage_page_id() {
        global $wpdb;

        $like = '%' . $wpdb->esc_like( '[yatoon_manage_booking' ) . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $page_id = absint( yatoon_db_get_var( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type = 'page'
               AND post_status IN ('publish','private')
               AND post_content LIKE %s
             ORDER BY post_status = 'publish' DESC, ID DESC
             LIMIT 1",
            $like
        ) ) );
        if ( $page_id > 0 ) {
            return $page_id;
        }

        foreach ( array( 'yatoon_manage_booking', 'yatoon-manage-booking', 'manage-booking', 'manage-appointment', 'my-booking' ) as $slug ) {
            $page = get_page_by_path( $slug );
            if ( $page && in_array( $page->post_status, array( 'publish', 'private' ), true ) ) {
                return absint( $page->ID );
            }
        }

        return 0;
    }

    public function maybe_redirect_token_to_manage_page() {
        $token = $this->get_request_token();
        if ( empty( $token ) || is_admin() || wp_doing_ajax() ) {
            return;
        }

        // This page shows live booking status (confirmed/cancelled) that can
        // change between visits, so it must never be served from a full-page
        // cache (browser, LiteSpeed, WP Rocket, etc.) or customers will see
        // stale status after cancelling/rescheduling.
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );
        }
        nocache_headers();
        if ( ! empty( $_SERVER['SERVER_SOFTWARE'] ) && stripos( $_SERVER['SERVER_SOFTWARE'], 'litespeed' ) !== false ) {
            header( 'X-LiteSpeed-Cache-Control: no-cache' );
        }
        add_filter( 'litespeed_control_set_nocache', '__return_true' );

        $page_id = self::find_manage_page_id();
        if ( $page_id <= 0 || is_page( $page_id ) ) {
            return;
        }

        $target = add_query_arg( 'yatoon_token', rawurlencode( $token ), get_permalink( $page_id ) );
        if ( $target ) {
            wp_safe_redirect( $target );
            exit;
        }
    }

    /**
     * Look up a booking by token (checks expiry and status).
     *
     * @return object|null  Booking row or null if invalid/expired/cancelled.
     */
    private function get_booking_by_token( $token ) {
        global $wpdb;
        if ( empty( $token ) || strlen( $token ) < 40 ) { return null;
        }

        $token   = sanitize_text_field( $token );
        // yatoon-release-checks: expiry-checked-in-php
        // 4.6.2: the expiry IS enforced, just below, and deliberately not in the
        // WHERE clause. An already-cancelled booking stays readable after its
        // token expires so that a customer following a stale link out of a
        // cancellation email sees "this was cancelled" instead of a dead error
        // page. That makes the expiry and the cancelled-status test one
        // decision, which a single SQL condition cannot express. Keep the two
        // halves together: if the status test below is ever removed, the expiry
        // belongs back in this query.
        $booking = yatoon_db_get_row( $wpdb->prepare(
            "SELECT b.*, s.name AS service_name, s.duration_minutes,
                    st.name AS staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s  ON b.service_id = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff   st ON b.staff_id   = st.id
             WHERE b.manage_token = %s
             LIMIT 1",
            $token
        ) );

        if ( ! $booking ) { return null;
        }
        $is_cancelled = $this->is_cancelled_status( $booking->status );
        if ( ! $is_cancelled && $booking->manage_token_expires && strtotime( $booking->manage_token_expires ) < time() ) { return null;
        }
        // Already cancelled appointments stay viewable so customers are not left at a dead link.
        return $booking;
    }

    private function get_booking_by_id( $booking_id ) {
        global $wpdb;

        $booking_id = absint( $booking_id );
        if ( ! $booking_id ) {
            return null;
        }

        return yatoon_db_get_row( $wpdb->prepare(
            "SELECT b.*, s.name AS service_name, s.duration_minutes,
                    st.name AS staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s  ON b.service_id = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff   st ON b.staff_id   = st.id
             WHERE b.id = %d
             LIMIT 1",
            $booking_id
        ) );
    }
}
