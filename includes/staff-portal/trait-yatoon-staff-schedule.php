<?php
/**
 * The staff member's own schedule and time-off requests.
 *
 * Extracted from class-yatoon-staff-portal.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Staff_Schedule {

    /**
     * Give the staff portal's own schedule view a chance to self-heal instead
     * of only relying on the admin manually clicking "Sync Now" or waiting
     * for the scheduled cron. Rate-limited so opening/refreshing the
     * schedule repeatedly doesn't hammer the Square API.
     */
    /**
     * Square mode: reconcile bookings with Square.
     *
     * Only the date range being looked at is pulled (the staff app sends it), so a sync is a
     * small request instead of the next 30 days. Each range is rate-limited on its own: every
     * 90 seconds, or every 5 minutes while the Square webhook has recently delivered a change.
     * A failed sync only waits 30 seconds before it may be retried. Only one staff-triggered sync
     * runs at a time. The webhook and the scheduled sync keep the whole 30-day window current.
     *
     * With $defer the work runs after the response has been sent, so the page or
     * request that asked for it is not held up by Square.
     *
     * @param bool   $defer Run after the response is sent.
     * @param string $from  Y-m-d start of the range (default: today).
     * @param string $to    Y-m-d end of the range (default: 30 days ahead).
     * @return bool True when a sync ran or was scheduled.
     */
    /** Message of the last failed staff-triggered sync in this request ('' = none). */
    private static $last_sync_error = '';

    public static function maybe_auto_sync_bookings( $defer = false, $from = '', $to = '' ) {
        if ( get_option( 'yatoon_booking_sync_enabled', '1' ) !== '1' ) {
            return false;
        }
        if ( ! class_exists( 'YATOON_Cron' ) || ! class_exists( 'YATOON_Square_API' ) ) {
            return false;
        }
        $platform = sanitize_key( (string) get_option( 'yatoon_active_platform', get_option( 'yatoon_booking_platform', 'local' ) ) );
        if ( $platform !== 'square' ) {
            return false;
        }
        $window = self::sync_window( $from, $to );
        if ( null === $window ) {
            return false; // Invalid dates, or a range entirely in the past: nothing to refresh from Square.
        }
        self::$last_sync_error = '';
        $lock   = 'yatoon_staff_sync_' . md5( $window['from'] . '|' . $window['to'] );

        // Cheap check first, then the exclusive lock, then the check again: two requests can
        // both pass the first check, but only one can hold the lock.
        if ( get_transient( $lock ) || ! self::acquire_sync_lock() ) {
            return false;
        }
        if ( get_transient( $lock ) ) {
            self::release_sync_lock();
            return false;
        }
        set_transient( $lock, 1, self::square_webhook_live() ? 5 * MINUTE_IN_SECONDS : 90 );
        if ( $defer ) {
            add_action( 'shutdown', function () use ( $window, $lock ) {
                self::run_auto_sync_after_response( $window['from'], $window['to'], $lock );
            }, 0 );
            return true;
        }
        self::run_auto_sync( $window['from'], $window['to'], $lock );
        return true;
    }

    /**
     * One staff-triggered sync at a time. add_option() is atomic (the option name is unique), so
     * unlike a transient it cannot be taken by two requests at once. A lock older than two minutes
     * belongs to a request that died and is taken over.
     */
    private static function acquire_sync_lock() {
        global $wpdb;
        $name = 'yatoon_staff_sync_running';
        $now  = time();
        if ( add_option( $name, (string) $now, '', 'no' ) ) {
            return true;
        }
        wp_cache_delete( $name, 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        $held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ( '' === $held || ( $now - (int) $held ) <= 2 * MINUTE_IN_SECONDS ) {
            return false;
        }
        // Take over only if nobody else did first (the UPDATE matches the stale value).
        $taken = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $now, $name, $held ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        wp_cache_delete( $name, 'options' );
        return 1 === (int) $taken;
    }

    private static function release_sync_lock() {
        delete_option( 'yatoon_staff_sync_running' );
    }

    /** Strict Y-m-d to DateTime (rejects 2026-99-99), or null. */
    private static function parse_ymd( $value, $time ) {
        if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
            return null;
        }
        try {
            return new DateTime( $value . ' ' . $time, yatoon_timezone() );
        } catch ( \Throwable $e ) {
            return null;
        }
    }

    /**
     * Clamp a requested range to something small and sensible. No range given: today to 30 days
     * ahead. Invalid dates, or a range that ended more than 14 days ago, return null (not synced:
     * past visits do not change in Square, and the local copy already has them).
     */
    private static function sync_window( $from, $to ) {
        if ( '' === (string) $from ) {
            return array( 'from' => 'today', 'to' => '+30 days' );
        }
        $start = self::parse_ymd( (string) $from, '00:00:00' );
        if ( ! $start ) {
            return null;
        }
        $end = '' === (string) $to ? ( clone $start )->modify( '+1 day' ) : self::parse_ymd( (string) $to, '23:59:59' );
        if ( ! $end ) {
            return null;
        }
        if ( $end < $start ) { $end = clone $start; }
        $floor = ( new DateTime( 'today', yatoon_timezone() ) )->modify( '-14 days' );
        if ( $end < $floor ) {
            return null;
        }
        if ( $start < $floor ) { $start = $floor; } // Month views that begin earlier still refresh their recent part.
        $cap = ( clone $start )->modify( '+42 days' );
        if ( $end > $cap ) { $end = $cap; }
        return array( 'from' => $start->format( 'Y-m-d' ) . ' 00:00:00', 'to' => $end->format( 'Y-m-d' ) . ' 23:59:59' );
    }

    /**
     * True when Square is pushing booking changes to the webhook: a signature key is saved and the
     * Square delivered an event that was accepted within the last 6 hours (the same status set as the
     * operations health check; an old success says nothing about today).
     */
    private static function square_webhook_live() {
        if ( ! class_exists( 'YATOON_Crypto' ) || '' === trim( (string) YATOON_Crypto::get_option( 'yatoon_square_webhook_signature_key', '' ) ) ) {
            return false;
        }
        $health = (array) get_option( 'yatoon_square_webhook_health', array() );
        if ( ! in_array( sanitize_key( (string) ( $health['status'] ?? '' ) ), array( 'queued', 'ok', 'ok_after_retry', 'duplicate', 'ignored' ), true ) || empty( $health['checked_at'] ) ) {
            return false;
        }
        try {
            $at = ( new DateTime( (string) $health['checked_at'], yatoon_timezone() ) )->getTimestamp();
        } catch ( \Throwable $e ) {
            return false;
        }
        return ( time() - $at ) <= 6 * HOUR_IN_SECONDS;
    }

    /** Send the response first (where the server allows it), then sync. */
    public static function run_auto_sync_after_response( $from = 'today', $to = '+30 days', $lock = '' ) {
        if ( function_exists( 'fastcgi_finish_request' ) ) {
            fastcgi_finish_request();
        } elseif ( function_exists( 'litespeed_finish_request' ) ) {
            litespeed_finish_request();
        }
        ignore_user_abort( true );
        self::run_auto_sync( $from, $to, $lock );
    }

    private static function run_auto_sync( $from = 'today', $to = '+30 days', $lock = '' ) {
        $ok = false;
        try {
            $cron   = new YATOON_Cron();
            $result = $cron->sync_bookings_only( $from, $to );
            if ( is_wp_error( $result ) ) {
                self::$last_sync_error = $result->get_error_message();
            } elseif ( is_array( $result ) && ! empty( $result['error'] ) ) {
                self::$last_sync_error = (string) $result['error'];
            } else {
                $ok = true;
            }
        } catch ( \Throwable $e ) {
            self::$last_sync_error = $e->getMessage();
            yatoon_safe_log( 'Staff Portal auto-sync failed: ' . $e->getMessage() );
        } finally {
            if ( ! $ok && '' !== $lock ) {
                // Do not make a failed range wait out the full success interval.
                set_transient( $lock, 1, 30 );
            }
            self::release_sync_lock();
        }
    }

    /**
     * AJAX: let the staff app start the Square sync after it has already drawn the
     * schedule, so opening the app never waits for Square.
     */
    public static function ajax_sync_bookings() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        if ( ! $staff_id || ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Your staff session has expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }
        $from = sanitize_text_field( wp_unslash( $_POST['date_from'] ?? '' ) );
        $to   = sanitize_text_field( wp_unslash( $_POST['date_to'] ?? '' ) );
        $ran = self::maybe_auto_sync_bookings( false, $from, $to );
        if ( $ran && '' !== self::$last_sync_error ) {
            wp_send_json_error( array(
                'message'     => __( 'Square could not be refreshed. Showing the last saved schedule; it will retry shortly.', 'yatoon-booking-system' ),
                'retry_after' => 30,
            ) );
        }
        wp_send_json_success( array( 'ran' => $ran ) );
    }

    // -- AJAX: get schedule ------------------------------------------------

    /** @var array|null Visit history per client, shared by every booking in one request. */
    private static $history_cache = null;
    private static $history_dirty = false;
    private static $history_flush_registered = false;

    /** Invalidate both this request and other workers after their writes commit. */
    public static function invalidate_history_cache() {
        self::$history_cache = null;
        self::$history_dirty = false;
        if ( ! self::$history_flush_registered ) {
            self::$history_flush_registered = true;
            delete_transient( 'yatoon_staff_history_v2' );
            register_shutdown_function( array( __CLASS__, 'flush_history_cache' ) );
        }
    }

    public static function flush_history_cache() {
        update_option( 'yatoon_staff_history_revision', wp_generate_uuid4(), false );
        delete_transient( 'yatoon_staff_history_v2' );
        self::$history_flush_registered = false;
    }

    private static function history_revision() {
        return (string) get_option( 'yatoon_staff_history_revision', 'staff-history-v2-20261029' );
    }

    /**
     * Visits and last earlier visit for one client. Matching bookings to a client is an expensive
     * query, so it runs once per client and the result is kept until the booking list changes.
     */
    private static function client_history_stats( $client_id, $booking_id, $before = '' ) {
        global $wpdb;
        if ( null === self::$history_cache ) {
            $stored = get_transient( 'yatoon_staff_history_v2' );
            $rev    = self::history_revision();
            self::$history_cache = ( is_array( $stored ) && ( $stored['rev'] ?? '' ) === $rev && is_array( $stored['clients'] ?? null ) )
                ? $stored
                : array( 'rev' => $rev, 'clients' => array() );
        }
        if ( ! isset( self::$history_cache['clients'][ $client_id ] ) ) {
            $match = YATOON_Client_Merge::booking_match_sql();
            $rows  = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT b.id, b.start_time, b.end_time, b.status FROM {$wpdb->prefix}yatoon_bookings b INNER JOIN {$wpdb->prefix}yatoon_clients c ON c.id=%d WHERE {$match}", $client_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $list  = array();
            foreach ( $rows as $row ) {
                $list[] = array( (int) $row->id, (string) $row->start_time, (string) $row->end_time, strtolower( (string) $row->status ) );
            }
            self::$history_cache['clients'][ $client_id ] = $list;
            self::$history_dirty = true;
        }
        $last = '';
        $visits = 0;
        $now = current_time( 'mysql' );
        $cutoff = $before && $before < $now ? $before : $now;
        $excluded = array( 'cancelled', 'canceled', 'cancelled_by_customer', 'canceled_by_customer', 'cancelled_by_seller', 'canceled_by_seller', 'declined', 'no_show' );
        foreach ( self::$history_cache['clients'][ $client_id ] as $entry ) {
            if ( $entry[0] === $booking_id || $entry[1] >= $cutoff || $entry[2] > $now || in_array( $entry[3], $excluded, true ) ) { continue; }
            ++$visits;
            if ( $entry[1] > $last ) { $last = $entry[1]; }
        }
        return array( 'visits' => $visits, 'last_visit' => $last );
    }

    private static function save_client_history_cache() {
        if ( self::$history_dirty && is_array( self::$history_cache ) && self::$history_cache['rev'] === self::history_revision() ) {
            set_transient( 'yatoon_staff_history_v2', self::$history_cache, 10 * MINUTE_IN_SECONDS );
        }
        self::$history_dirty = false;
    }

    /**
     * Staff name as shown in the staff app. With "Show staff last names" off (Settings), only the
     * first name is used, matching the booking page.
     */
    public static function staff_display_name( $name ) {
        $name = trim( (string) $name );
        if ( '' === $name || '0' !== (string) get_option( 'yatoon_staff_show_last_name', '1' ) ) {
            return $name;
        }
        $parts = preg_split( '/\s+/', $name );
        return $parts && '' !== $parts[0] ? $parts[0] : $name;
    }

    public static function ajax_get_schedule() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        if ( ! $staff_id || ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Your staff session has expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }

        // Square sync is started separately by the app (yatoon_staff_sync_bookings) so this request stays fast.

        // Verify staff exists and is active
        global $wpdb;
        $staff = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT id, name, calendar_color, portal_role, portal_permissions FROM {$wpdb->prefix}yatoon_staff WHERE id = %d AND is_active = 1 LIMIT 1",
            $staff_id
        ) );
        if ( ! $staff ) {
            wp_send_json_error( array( 'message' => __( 'Staff not found.', 'yatoon-booking-system' ) ) );
        }

        // Fetch the requested portal week. DB stores local WP time.
        $tz_obj    = yatoon_timezone();
        $date_from = sanitize_text_field( wp_unslash( $_POST['date_from'] ?? '' ) );
        $date_to   = sanitize_text_field( wp_unslash( $_POST['date_to'] ?? '' ) );

        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_from ) ) {
            $date_from = ( new DateTime( 'today', $tz_obj ) )->format( 'Y-m-d' );
        }
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date_to ) ) {
            $tmp_to = new DateTime( $date_from, $tz_obj );
            $tmp_to->modify( '+6 days' );
            $date_to = $tmp_to->format( 'Y-m-d' );
        }

        $range_start = new DateTime( $date_from . ' 00:00:00', $tz_obj );
        $range_end   = new DateTime( $date_to . ' 23:59:59', $tz_obj );
        if ( $range_end < $range_start ) {
            $range_end = clone $range_start;
            $range_end->modify( '+6 days' )->setTime( 23, 59, 59 );
        }
        $max_end = clone $range_start;
        $max_end->modify( '+30 days' )->setTime( 23, 59, 59 );
        if ( $range_end > $max_end ) {
            $range_end = $max_end;
        }

        $start_dt = $range_start->format( 'Y-m-d H:i:s' );
        $end_dt   = $range_end->format( 'Y-m-d H:i:s' );
        $query_start_dt = ( clone $range_start )->modify( '-2 days' )->format( 'Y-m-d H:i:s' );
        $query_end_dt   = ( clone $range_end )->modify( '+2 days' )->format( 'Y-m-d H:i:s' );

        $can_view_all = self::staff_has_permission( $staff_id, 'view_all_schedules' );
        // Without client access the app gets the client's name only (allergies stay for safety).
        $can_view_clients = self::staff_has_permission( $staff_id, 'view_clients' );
        $service_color_select = yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_services LIKE %s", 'calendar_color' ) ) ? 's.calendar_color AS service_color,' : "'' AS service_color,";
        $square_price_select = YATOON_Service_Pricing::square_price_column_exists() ? 'b.square_price_pending,' : 'NULL AS square_price_pending,';
        $quote_select = YATOON_Tax::columns_exist() ? 'b.net_amount IS NOT NULL' : '0';
        $gift_quote = yatoon_db_get_var( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_bookings LIKE 'gift_card_amount'" ) ? 'COALESCE(b.gift_card_amount,0) != 0' : '0';
        // Fetch bookings with all service names (main + options via GROUP_CONCAT)
        if ( $can_view_all ) {
            $bookings_raw = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                "SELECT b.id, b.service_id, b.staff_id, b.customer_name, b.customer_email, b.customer_phone,
                    b.start_time, b.end_time, b.booking_timezone, b.created_at, b.created_at_gmt, b.status, b.notes, b.total_price, b.payment_status, b.payment_note,
                    b.square_booking_id, b.square_synced, b.deposit_paid, b.deposit_amount, b.deposit_intent_id,
                    b.design_attachment_id, b.design_image_url, b.group_booking_id,
                    {$service_color_select}
                    {$square_price_select}
                    ({$quote_select} OR COALESCE(b.client_reference,'') != '' OR COALESCE(b.package_redemption_id,0) != 0 OR {$gift_quote}) AS price_has_local_quote,
                    b.location_id,
                    s.name AS main_service_name,
                    (SELECT ps.name
                     FROM {$wpdb->prefix}yatoon_booking_options pbo
                     INNER JOIN {$wpdb->prefix}yatoon_service_options pso ON pso.id = pbo.option_id
                     INNER JOIN {$wpdb->prefix}yatoon_services ps ON ps.id = pso.service_id
                     WHERE pbo.booking_id = b.id
                       AND COALESCE(pso.group_name, '') != 'Add-on'
                     ORDER BY pbo.id ASC LIMIT 1) AS option_parent_service_name,
                    st.name AS staff_name,
                    st.calendar_color AS staff_color,
                    GROUP_CONCAT(CASE WHEN LOWER(TRIM(so.name)) = 'regular' THEN NULL ELSE so.name END ORDER BY bo.id SEPARATOR ', ') AS option_names,
                    GROUP_CONCAT(so.id ORDER BY bo.id SEPARATOR ',') AS option_ids
             FROM   {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s       ON b.service_id  = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st         ON b.staff_id    = st.id
             LEFT JOIN {$wpdb->prefix}yatoon_booking_options bo ON b.id         = bo.booking_id
             LEFT JOIN {$wpdb->prefix}yatoon_service_options so ON bo.option_id = so.id
             WHERE  b.start_time >= %s
             AND    b.start_time <= %s
             AND    LOWER(b.status) NOT IN ('cancelled','canceled','cancelled_by_customer','canceled_by_customer','cancelled_by_seller','canceled_by_seller','declined')
             GROUP  BY b.id
             ORDER  BY b.start_time ASC",
                $query_start_dt, $query_end_dt
            ) );
        } else {
            $bookings_raw = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                "SELECT b.id, b.service_id, b.staff_id, b.customer_name, b.customer_email, b.customer_phone,
                    b.start_time, b.end_time, b.booking_timezone, b.created_at, b.created_at_gmt, b.status, b.notes, b.total_price, b.payment_status, b.payment_note,
                    b.square_booking_id, b.square_synced, b.deposit_paid, b.deposit_amount, b.deposit_intent_id,
                    b.design_attachment_id, b.design_image_url, b.group_booking_id,
                    {$service_color_select}
                    {$square_price_select}
                    ({$quote_select} OR COALESCE(b.client_reference,'') != '' OR COALESCE(b.package_redemption_id,0) != 0 OR {$gift_quote}) AS price_has_local_quote,
                    b.location_id,
                    s.name AS main_service_name,
                    (SELECT ps.name
                     FROM {$wpdb->prefix}yatoon_booking_options pbo
                     INNER JOIN {$wpdb->prefix}yatoon_service_options pso ON pso.id = pbo.option_id
                     INNER JOIN {$wpdb->prefix}yatoon_services ps ON ps.id = pso.service_id
                     WHERE pbo.booking_id = b.id
                       AND COALESCE(pso.group_name, '') != 'Add-on'
                     ORDER BY pbo.id ASC LIMIT 1) AS option_parent_service_name,
                    st.name AS staff_name,
                    st.calendar_color AS staff_color,
                    GROUP_CONCAT(CASE WHEN LOWER(TRIM(so.name)) = 'regular' THEN NULL ELSE so.name END ORDER BY bo.id SEPARATOR ', ') AS option_names,
                    GROUP_CONCAT(so.id ORDER BY bo.id SEPARATOR ',') AS option_ids
             FROM   {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s       ON b.service_id  = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st         ON b.staff_id    = st.id
             LEFT JOIN {$wpdb->prefix}yatoon_booking_options bo ON b.id         = bo.booking_id
             LEFT JOIN {$wpdb->prefix}yatoon_service_options so ON bo.option_id = so.id
             WHERE  b.staff_id  = %d
             AND    b.start_time >= %s
             AND    b.start_time <= %s
             AND    LOWER(b.status) NOT IN ('cancelled','canceled','cancelled_by_customer','canceled_by_customer','cancelled_by_seller','canceled_by_seller','declined')
             GROUP  BY b.id
             ORDER  BY b.start_time ASC",
                $staff_id, $query_start_dt, $query_end_dt
            ) );
        }

        // Build service_name and format times
        // DB stores local WP time.
        // Send as Unix timestamp (milliseconds) so JS Date() is unambiguous across all browsers.
        $bookings = array();
        // Filling in a menu price updates the invoice, so price first and read balances afterwards.
        $price_review = YATOON_Service_Pricing::square_price_review( $bookings_raw );
        $order_balances = array();
        $balance_keys = array();
        foreach ( $bookings_raw as $balance_booking ) {
            $balance_keys[] = ! empty( $balance_booking->group_booking_id ) ? 'group:' . $balance_booking->group_booking_id : 'booking:' . $balance_booking->id;
        }
        $balance_keys = array_values( array_unique( $balance_keys ) );
        if ( $balance_keys && yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'yatoon_orders' ) ) ) ) {
            $balance_placeholders = implode( ',', array_fill( 0, count( $balance_keys ), '%s' ) );
            $balance_rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT source_key, balance_due, currency, paid_total, refunded_total, discount_total FROM {$wpdb->prefix}yatoon_orders WHERE source_key IN ({$balance_placeholders})",
                $balance_keys
            ) );
            foreach ( $balance_rows as $balance_row ) {
                $order_balances[ $balance_row->source_key ] = $balance_row;
            }
        }
        $first_visits = YATOON_Client_Badges::first_visit_map( (array) $bookings_raw );
        $square_addon_map = function_exists( 'yatoon_square_addon_map' ) ? yatoon_square_addon_map( (array) $bookings_raw ) : array();
        $canonical_profiles = array();
        foreach ( $bookings_raw as $b ) {
            if ( isset( $price_review[ (int) $b->id ] ) ) {
                // No saved price yet: "price varies" services wait for staff, others show the menu price as an estimate.
                $review = $price_review[ (int) $b->id ];
                $b->price_unknown = true;
                $b->price_needs_review = ! empty( $review['requires_confirmation'] );
                $b->price_can_confirm = ! empty( $review['can_confirm'] );
                $b->price_estimate = $review['estimate'];
            }
            unset( $b->square_price_pending, $b->price_has_local_quote );
            $b->is_new_client = ! empty( $first_visits[ (int) $b->id ] ) ? 1 : 0;
            $b->service_color = YATOON_Client_Badges::color( $b->service_color ?? '' );
            $canonical_id = yatoon_resolve_client_id( $b->customer_email, $b->customer_phone );
            if ( $canonical_id && ! array_key_exists($canonical_id,$canonical_profiles) ) {
                $canonical_profiles[$canonical_id] = yatoon_db_get_row( $wpdb->prepare("SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE id=%d",$canonical_id) );
            }
            $canonical_profile = $canonical_profiles[$canonical_id] ?? null;
            $b->client_id = $canonical_profile ? $canonical_id : 0;
            if ($canonical_profile) {
                $history_stats=self::client_history_stats($canonical_id,(int)$b->id,(string)$b->start_time);
                $b->client_booking_count=$history_stats['visits'];
                $b->client_last_booking=$history_stats['last_visit'];
            } else {
                $b->client_booking_count=0;
                $b->client_last_booking='';
            }

            foreach (array('allergies','preferences','notes','tags') as $field) {
                $b->{'client_'.$field} = $canonical_profile ? ($canonical_profile->{$field} ?? '') : '';
            }

            if ( ! $can_view_clients ) {
                $b->customer_email       = '';
                $b->customer_phone       = '';
                $b->client_id            = 0;
                $b->client_preferences   = '';
                $b->client_notes         = '';
                $b->client_tags          = '';
                $b->client_booking_count = 0;
                $b->client_last_booking  = '';
                $b->contact_hidden       = 1;
            }

            $balance_key = ! empty( $b->group_booking_id ) ? 'group:' . $b->group_booking_id : 'booking:' . $b->id;
            $b->balance_currency = strtoupper( sanitize_key( get_option( 'yatoon_currency', 'USD' ) ) );
            $b->balance_scope = 'booking:' . $b->id;
            $b->balance_due = in_array( $b->payment_status, array( 'paid', 'paid_square_pos', 'waived', 'paid_gift_card' ), true ) ? 0.0
                : max( 0, (float) $b->total_price - ( ! empty( $b->deposit_paid ) ? (float) $b->deposit_amount : 0 ) );
            if ( isset( $order_balances[ $balance_key ] ) ) {
                $b->balance_scope = $balance_key;
                $b->balance_currency = strtoupper( sanitize_key( $order_balances[ $balance_key ]->currency ) );
                // A manual paid/waived mark is authoritative even before the ledger hook refreshes.
                if ( ! in_array( $b->payment_status, array( 'paid', 'paid_square_pos', 'waived', 'paid_gift_card' ), true ) ) {
                    $b->balance_due = max( 0, (float) $order_balances[ $balance_key ]->balance_due );
                }
            }
            // Keep the base service name and any selected options as
            // separate fields. This used to collapse into a single
            // $service_name that showed ONLY the option list (e.g. "With Gel
            // Polish") and silently dropped the actual service name (e.g.
            // "Luxe Pedicure") whenever any options were selected -- which
            // is most bookings -- leaving staff with no way to tell what the
            // appointment was actually for. The Staff Portal UI now shows
            // service_name as the line title and option_names as a subtitle.
            $main_service_name = ! empty( $b->main_service_name ) ? (string) $b->main_service_name : '';
            $option_parent_name = ! empty( $b->option_parent_service_name ) ? (string) $b->option_parent_service_name : '';
            if ( preg_match( '/(?:custom\s*design|nail\s*art)/i', $main_service_name )
                && $option_parent_name
                && ! preg_match( '/(?:custom\s*design|nail\s*art)/i', $option_parent_name ) ) {
                $main_service_name = $option_parent_name;
            }
            $b->staff_name   = self::staff_display_name( $b->staff_name ?? '' );
            $b->service_name = $main_service_name ?: 'Service';
            $option_names = ! empty( $b->option_names ) ? array_map( 'trim', explode( ',', (string) $b->option_names ) ) : array();
            $b->option_names = implode( ', ', array_values( array_unique( array_filter( $option_names ) ) ) );
            if ( ! empty( $square_addon_map[ (int) $b->id ] ) ) {
                $b->square_extra_note = $square_addon_map[ (int) $b->id ]['note'];
                $b->square_addon_choices = $square_addon_map[ (int) $b->id ]['choices'];
                $b->square_edit_notice = __( 'This appointment was made in Square and has extra time or add-ons that Yatoon cannot see. You can still change it here, but check the add-ons in Square afterwards.', 'yatoon-booking-system' );
            }
            if ( ! empty( $b->client_last_booking ) ) {
                try {
                    $last_dt = new DateTime( $b->client_last_booking, $tz_obj );
                    $b->client_last_booking = $last_dt->getTimestamp() * 1000;
                } catch ( Exception $e ) {
                    $b->client_last_booking = 0;
                }
            }

            // Interpret each row in the timezone where its wall time was
            // stored, then send one unambiguous instant to the staff device.
            try {
                $booking_tz = ! empty( $b->booking_timezone )
                    ? new DateTimeZone( $b->booking_timezone )
                    : $tz_obj;
                $start_dt = new DateTime( $b->start_time, $booking_tz );
                $end_dt   = new DateTime( $b->end_time, $booking_tz );
                $start_dt->setTimezone( $tz_obj );
                $end_dt->setTimezone( $tz_obj );
                $b->booking_timezone = $tz_obj->getName();
                $b->start_time = $start_dt->getTimestamp() * 1000;
                $b->end_time   = $end_dt->getTimestamp()   * 1000;
            } catch ( Exception $e ) {
                $b->start_time = 0;
                $b->end_time   = 0;
            }
            if ( ! empty( $b->created_at_gmt ) || ! empty( $b->created_at ) ) {
                try {
                    // created_at is site-local; only created_at_gmt is UTC.
                    // Older rows can lack the GMT column value, so interpret
                    // their local wall time using the configured site zone.
                    $created_dt = ! empty( $b->created_at_gmt )
                        ? new DateTime( $b->created_at_gmt, new DateTimeZone( 'UTC' ) )
                        : new DateTime( $b->created_at, $tz_obj );
                    $b->created_at = $created_dt->getTimestamp() * 1000;
                } catch ( Exception $e ) {
                    $b->created_at = 0;
                }
            }
            unset( $b->created_at_gmt );

            $bookings[] = $b;
        }

        self::save_client_history_cache();

        // Group by local date (using WP timezone) from the Unix timestamp
        $schedule = array();
        foreach ( $bookings as $b ) {
            if ( is_numeric( $b->start_time ) && $b->start_time > 0 ) {
                $dt   = new DateTime( '@' . intval( $b->start_time / 1000 ) );
                $dt->setTimezone( $tz_obj );
                $date = $dt->format( 'Y-m-d' );
            } else {
                $date = substr( (string) $b->start_time, 0, 10 );
            }
            if ( ! isset( $schedule[ $date ] ) ) {
                $schedule[ $date ] = array();
            }
            $schedule[ $date ][] = $b;
        }

        $staff_roster = $can_view_all
            ? yatoon_db_get_results( "SELECT id, name, calendar_color AS color FROM {$wpdb->prefix}yatoon_staff WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC" )
            : array( (object) array( 'id' => $staff->id, 'name' => $staff->name, 'color' => $staff->calendar_color ) );
        foreach ( (array) $staff_roster as $roster_row ) {
            $roster_row->name = self::staff_display_name( $roster_row->name );
        }

        wp_send_json_success( array(
            'schedule'    => $schedule,
            'walkin_holds' => class_exists( 'YATOON_Walkins' ) ? YATOON_Walkins::staff_holds( $can_view_all ? 0 : (int) $staff->id ) : array(),
            'today'       => ( new DateTime( 'today', $tz_obj ) )->format( 'Y-m-d' ),
            'name'        => self::staff_display_name( $staff->name ),
            'staff'       => $staff_roster,
            'role'        => $staff->portal_role ?: 'staff',
            'permissions' => self::permissions_payload( $staff->portal_permissions ?? '' ),
        ) );
    }

    public static function ajax_get_time_off() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
        global $wpdb;
        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        if ( ! $staff_id || ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Your staff session has expired.', 'yatoon-booking-system' ) ) );
        }
        $can_approve = self::staff_has_permission( $staff_id, 'approve_time_off' );
        if ( ! self::staff_has_permission( $staff_id, 'request_time_off' ) && ! $can_approve ) {
            wp_send_json_error( array( 'message' => __( 'Time off access is not enabled.', 'yatoon-booking-system' ) ) );
        }
        $where = $can_approve ? '1=1' : $wpdb->prepare( 'r.staff_id = %d', $staff_id );
        $requests = yatoon_db_get_results(
            "SELECT r.*, s.name AS staff_name, reviewer.name AS reviewer_name
             FROM {$wpdb->prefix}yatoon_staff_time_off_requests r
             LEFT JOIN {$wpdb->prefix}yatoon_staff s ON s.id = r.staff_id
             LEFT JOIN {$wpdb->prefix}yatoon_staff reviewer ON reviewer.id = r.reviewed_by
             WHERE {$where}
             ORDER BY (r.status = 'pending') DESC, r.start_at DESC
             LIMIT 100"
        );
        wp_send_json_success( array(
            'requests' => $requests,
            'can_approve' => $can_approve,
        ) );
    }

    public static function ajax_request_time_off() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
        global $wpdb;
        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        if ( ! $staff_id || ! self::validate_staff_session( $staff_id ) || ! self::staff_has_permission( $staff_id, 'request_time_off' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to request time off.', 'yatoon-booking-system' ) ) );
        }
        $date = sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) );
        $start = sanitize_text_field( wp_unslash( $_POST['start'] ?? '' ) );
        $end = sanitize_text_field( wp_unslash( $_POST['end'] ?? '' ) );
        $all_day = ! empty( $_POST['all_day'] ) ? 1 : 0;
        $reason = sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) );
        if ( ! yatoon_is_valid_date( $date ) ) {
            wp_send_json_error( array( 'message' => __( 'Choose a valid date.', 'yatoon-booking-system' ) ) );
        }
        if ( $all_day ) {
            $start_at = $date . ' 00:00:00';
            $end_at = $date . ' 23:59:59';
        } else {
            if ( ! preg_match( '/^\d{2}:\d{2}$/', $start ) || ! preg_match( '/^\d{2}:\d{2}$/', $end ) || $end <= $start ) {
                wp_send_json_error( array( 'message' => __( 'Choose a valid start and end time.', 'yatoon-booking-system' ) ) );
            }
            $start_at = $date . ' ' . $start . ':00';
            $end_at = $date . ' ' . $end . ':00';
        }
        yatoon_db_insert(
            $wpdb->prefix . 'yatoon_staff_time_off_requests',
            array(
                'staff_id' => $staff_id,
                'start_at' => $start_at,
                'end_at' => $end_at,
                'is_all_day' => $all_day,
                'reason' => $reason,
                'status' => 'pending',
            ),
            array( '%d', '%s', '%s', '%d', '%s', '%s' )
        );
        wp_send_json_success( array( 'message' => __( 'Time off request sent for approval.', 'yatoon-booking-system' ) ) );
    }

    public static function ajax_review_time_off() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
        global $wpdb;
        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        $request_id = absint( $_POST['request_id'] ?? 0 );
        $decision = sanitize_key( wp_unslash( $_POST['decision'] ?? '' ) );
        $review_note = sanitize_text_field( wp_unslash( $_POST['review_note'] ?? '' ) );
        if ( ! $staff_id || ! self::validate_staff_session( $staff_id ) || ! self::staff_has_permission( $staff_id, 'approve_time_off' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to review time off.', 'yatoon-booking-system' ) ) );
        }
        if ( ! in_array( $decision, array( 'approved', 'rejected' ), true ) ) {
            wp_send_json_error( array( 'message' => __( 'Invalid review decision.', 'yatoon-booking-system' ) ) );
        }
        $request = yatoon_db_get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_staff_time_off_requests WHERE id = %d AND status = 'pending' LIMIT 1",
            $request_id
        ) );
        if ( ! $request ) {
            wp_send_json_error( array( 'message' => __( 'This request was already reviewed.', 'yatoon-booking-system' ) ) );
        }
        yatoon_db_update(
            $wpdb->prefix . 'yatoon_staff_time_off_requests',
            array(
                'status' => $decision,
                'reviewed_by' => $staff_id,
                'review_note' => $review_note,
                'reviewed_at' => current_time( 'mysql' ),
            ),
            array( 'id' => $request_id ),
            array( '%s', '%d', '%s', '%s' ),
            array( '%d' )
        );
        if ( $decision === 'approved' && class_exists( 'YATOON_Business_Hours' ) ) {
            $rules = YATOON_Business_Hours::get_staff_time_off_rules( $request->staff_id );
            $line = (int) $request->is_all_day
                ? substr( $request->start_at, 0, 10 ) . '|all_day|' . $request->reason
                : substr( $request->start_at, 0, 16 ) . '|' . substr( $request->end_at, 0, 16 ) . '|' . $request->reason;
            $lines = array_filter( array_map( 'trim', preg_split( '/\r?\n/', (string) $rules ) ) );
            $lines[] = $line;
            YATOON_Business_Hours::save_staff_time_off_rules(
                $request->staff_id,
                implode( "\n", array_unique( $lines ) )
            );
        }
        wp_send_json_success( array( 'message' => $decision === 'approved' ? __( 'Time off approved.', 'yatoon-booking-system' ) : __( 'Time off rejected.', 'yatoon-booking-system' ) ) );
    }

    public static function ajax_get_booking_form_data() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $staff_id = self::send_staff_auth_error();
        if ( ! self::staff_has_permission( $staff_id, 'create_booking' ) && ! self::staff_has_permission( $staff_id, 'edit_booking' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to manage appointments.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $services = yatoon_db_get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT id, name, duration_minutes, price, category FROM {$wpdb->prefix}yatoon_services WHERE is_active = 1 ORDER BY category ASC, sort_order ASC, name ASC"
        );
        foreach ( $services as $service ) {
            $service->options = yatoon_db_get_results( $wpdb->prepare(
                "SELECT id, service_id, square_id, name, duration_minutes, price_modifier, group_name
                 FROM {$wpdb->prefix}yatoon_service_options
                 WHERE service_id = %d
                 ORDER BY CASE WHEN group_name = 'Add-on' THEN 1 ELSE 0 END, sort_order ASC, id ASC",
                $service->id
            ) );
            if ( function_exists( 'yatoon_available_options' ) ) { $service->options = yatoon_available_options( $service->options ); }
        }

        $can_view_all = self::staff_has_permission( $staff_id, 'view_all_schedules' );
        if ( $can_view_all ) {
            $staff = yatoon_db_get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                "SELECT id, name, calendar_color FROM {$wpdb->prefix}yatoon_staff WHERE is_active = 1 ORDER BY sort_order ASC, name ASC"
            );
        } else {
            $staff = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                "SELECT id, name, calendar_color FROM {$wpdb->prefix}yatoon_staff WHERE id = %d AND is_active = 1",
                $staff_id
            ) );
        }

        foreach ( (array) $staff as $staff_row ) {
            $staff_row->name = self::staff_display_name( $staff_row->name );
        }

        wp_send_json_success( array(
            'services'    => $services,
            'staff'       => $staff,
            'permissions' => self::permissions_payload( yatoon_db_get_var( $wpdb->prepare( "SELECT portal_permissions FROM {$wpdb->prefix}yatoon_staff WHERE id = %d", $staff_id ) ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        ) );
    }
}
