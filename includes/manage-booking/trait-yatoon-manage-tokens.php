<?php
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
    /**
     * UTC expiry for a booking's self-service link.
     *
     * 4.9.1: the link used to expire a fixed number of days after it was
     * emailed. A customer who booked three weeks ahead found the "Reschedule
     * or cancel" link in their confirmation (and in the reminder, which reuses
     * the same token) already dead when they needed it. The setting is now a
     * minimum: the link always stays valid until the visit is over.
     *
     * NOTE: deliberately UTC. The value is read back with strtotime(), which
     * also parses in PHP's default zone (UTC under WordPress).
     *
     * @param int $booking_id Booking row id.
     * @return string 'Y-m-d H:i:s' UTC.
     */
    public static function manage_token_expiry_for( $booking_id ) {
        global $wpdb;
        $days = intval( get_option( 'yatoon_manage_token_days', 7 ) );
        $days = ( $days >= 1 && $days <= 30 ) ? $days : 7;
        $expires_ts = strtotime( "+{$days} days" );
        $row = yatoon_db_get_row( $wpdb->prepare(
            "SELECT end_time, booking_timezone, group_booking_id FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d LIMIT 1",
            absint( $booking_id )
        ) );
        if ( $row ) {
            $end_time = (string) $row->end_time;
            if ( ! empty( $row->group_booking_id ) ) {
                $group_end = (string) yatoon_db_get_var( $wpdb->prepare(
                    "SELECT MAX(end_time) FROM {$wpdb->prefix}yatoon_bookings WHERE group_booking_id = %s",
                    (string) $row->group_booking_id
                ) );
                if ( '' !== $group_end ) {
                    $end_time = $group_end;
                }
            }
            if ( '' !== $end_time ) {
                try {
                    $zone = ! empty( $row->booking_timezone ) ? new DateTimeZone( (string) $row->booking_timezone ) : yatoon_timezone();
                    $visit_end = new DateTimeImmutable( $end_time, $zone );
                    $expires_ts = max( $expires_ts, $visit_end->getTimestamp() + DAY_IN_SECONDS );
                } catch ( Exception $exception ) {
                    // Keep the configured minimum when the stored time is unreadable.
                    unset( $exception );
                }
            }
        }
        return gmdate( 'Y-m-d H:i:s', $expires_ts );
    }

    public static function create_token( $booking_id ) {
        // Generate manage token for all booking modes (local, Square, Vagaro)
        global $wpdb;
        $token   = bin2hex( random_bytes( 24 ) ); // 48-char hex
        // A blank settings submission can persist this option as 0 even
        // though the HTML field has min=1. Never create an immediately
        // expired link; keep the server-side contract within the UI limits.
        $expires = self::manage_token_expiry_for( $booking_id );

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
     * The booking's current manage link token, created only when it has none
     * or it has expired.
     *
     * A repeated booking request (double tap, retry after a timeout) is the
     * same booking. create_token() replaces the stored token, which would kill
     * the link already shown to the customer or sent in the confirmation, so a
     * replay must reuse the live token instead of rotating it.
     */
    public static function ensure_token( $booking_id ) {
        global $wpdb;
        $row = yatoon_db_get_row( $wpdb->prepare(
            "SELECT manage_token, manage_token_expires FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d LIMIT 1",
            absint( $booking_id )
        ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $token = $row ? (string) $row->manage_token : '';
        if ( preg_match( '/^[a-f0-9]{48}$/', $token ) ) {
            $expires = ! empty( $row->manage_token_expires ) ? strtotime( (string) $row->manage_token_expires . ' UTC' ) : 0;
            if ( $expires && $expires > time() ) {
                return $token;
            }
        }
        return self::create_token( $booking_id );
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
        if ( empty( $token ) || strlen( $token ) < 40 ) {
            return null;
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

        if ( ! $booking ) {
            return null;
        }
        $is_cancelled = $this->is_cancelled_status( $booking->status );
        if ( ! $is_cancelled && $booking->manage_token_expires && strtotime( $booking->manage_token_expires ) < time() ) {
            return null;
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
