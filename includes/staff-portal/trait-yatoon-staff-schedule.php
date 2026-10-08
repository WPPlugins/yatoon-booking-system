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
    public static function maybe_auto_sync_bookings() {
        if ( get_option( 'yatoon_booking_sync_enabled', '1' ) !== '1' ) {
            return;
        }
        if ( ! class_exists( 'YATOON_Cron' ) || ! class_exists( 'YATOON_Square_API' ) ) {
            return;
        }
        $platform = sanitize_key( (string) get_option( 'yatoon_active_platform', get_option( 'yatoon_booking_platform', 'local' ) ) );
        if ( $platform !== 'square' ) {
            return;
        }
        if ( get_transient( 'yatoon_staff_portal_auto_sync_lock' ) ) {
            return;
        }
        set_transient( 'yatoon_staff_portal_auto_sync_lock', 1, 90 );
        try {
            $cron = new YATOON_Cron();
            $cron->sync_bookings_only();
        } catch ( \Throwable $e ) {
            yatoon_safe_log( 'Staff Portal auto-sync failed: ' . $e->getMessage() );
        }
    }

    // -- AJAX: get schedule ------------------------------------------------

    public static function ajax_get_schedule() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        if ( ! $staff_id || ! self::validate_staff_session( $staff_id ) ) { wp_send_json_error( array( 'message' => __( 'Your staff session has expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }

        self::maybe_auto_sync_bookings();

        // Verify staff exists and is active
        global $wpdb;
        $staff = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT id, name, calendar_color, portal_role, portal_permissions FROM {$wpdb->prefix}yatoon_staff WHERE id = %d AND is_active = 1 LIMIT 1",
            $staff_id
        ) );
        if ( ! $staff ) { wp_send_json_error( array( 'message' => __( 'Staff not found.', 'yatoon-booking-system' ) ) );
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

        // Fetch bookings with all service names (main + options via GROUP_CONCAT)
        if ( $can_view_all ) {
            $bookings_raw = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                "SELECT b.id, b.service_id, b.staff_id, b.customer_name, b.customer_email, b.customer_phone,
                    b.start_time, b.end_time, b.booking_timezone, b.created_at, b.created_at_gmt, b.status, b.notes, b.total_price, b.payment_status, b.payment_note,
                    b.square_booking_id, b.square_synced, b.deposit_paid, b.deposit_amount, b.deposit_intent_id,
                    b.design_attachment_id, b.design_image_url, b.group_booking_id,
                    c.id AS client_id, c.allergies AS client_allergies, c.preferences AS client_preferences,
                    c.notes AS client_notes, c.tags AS client_tags,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_bookings cb
                     WHERE (c.id IS NOT NULL) AND ((c.customer_email != '' AND cb.customer_email = c.customer_email) OR (c.customer_phone != '' AND cb.customer_phone = c.customer_phone))) AS client_booking_count,
                    (SELECT MAX(cb2.start_time) FROM {$wpdb->prefix}yatoon_bookings cb2
                     WHERE (c.id IS NOT NULL) AND ((c.customer_email != '' AND cb2.customer_email = c.customer_email) OR (c.customer_phone != '' AND cb2.customer_phone = c.customer_phone))
                     AND cb2.id != b.id) AS client_last_booking,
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
                    GROUP_CONCAT(so.name ORDER BY bo.id SEPARATOR ', ') AS option_names,
                    GROUP_CONCAT(so.id ORDER BY bo.id SEPARATOR ',') AS option_ids
             FROM   {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s       ON b.service_id  = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st         ON b.staff_id    = st.id
             LEFT JOIN {$wpdb->prefix}yatoon_clients c        ON c.id = (
                SELECT c2.id FROM {$wpdb->prefix}yatoon_clients c2
                WHERE (c2.customer_email != '' AND c2.customer_email = b.customer_email)
                   OR (c2.customer_phone != '' AND c2.customer_phone = b.customer_phone)
                ORDER BY c2.updated_at DESC LIMIT 1
             )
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
                    c.id AS client_id, c.allergies AS client_allergies, c.preferences AS client_preferences,
                    c.notes AS client_notes, c.tags AS client_tags,
                    (SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_bookings cb
                     WHERE (c.id IS NOT NULL) AND ((c.customer_email != '' AND cb.customer_email = c.customer_email) OR (c.customer_phone != '' AND cb.customer_phone = c.customer_phone))) AS client_booking_count,
                    (SELECT MAX(cb2.start_time) FROM {$wpdb->prefix}yatoon_bookings cb2
                     WHERE (c.id IS NOT NULL) AND ((c.customer_email != '' AND cb2.customer_email = c.customer_email) OR (c.customer_phone != '' AND cb2.customer_phone = c.customer_phone))
                     AND cb2.id != b.id) AS client_last_booking,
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
                    GROUP_CONCAT(so.name ORDER BY bo.id SEPARATOR ', ') AS option_names,
                    GROUP_CONCAT(so.id ORDER BY bo.id SEPARATOR ',') AS option_ids
             FROM   {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s       ON b.service_id  = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st         ON b.staff_id    = st.id
             LEFT JOIN {$wpdb->prefix}yatoon_clients c        ON c.id = (
                SELECT c2.id FROM {$wpdb->prefix}yatoon_clients c2
                WHERE (c2.customer_email != '' AND c2.customer_email = b.customer_email)
                   OR (c2.customer_phone != '' AND c2.customer_phone = b.customer_phone)
                ORDER BY c2.updated_at DESC LIMIT 1
             )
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
        $order_balances = array();
        $balance_keys = array();
        foreach ( $bookings_raw as $balance_booking ) {
            $balance_keys[] = ! empty( $balance_booking->group_booking_id ) ? 'group:' . $balance_booking->group_booking_id : 'booking:' . $balance_booking->id;
        }
        $balance_keys = array_values( array_unique( $balance_keys ) );
        if ( $balance_keys && yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'yatoon_orders' ) ) ) ) {
            $balance_placeholders = implode( ',', array_fill( 0, count( $balance_keys ), '%s' ) );
            $balance_rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT source_key, balance_due, currency FROM {$wpdb->prefix}yatoon_orders WHERE source_key IN ({$balance_placeholders})",
                $balance_keys
            ) );
            foreach ( $balance_rows as $balance_row ) { $order_balances[ $balance_row->source_key ] = $balance_row; }
        }
        $canonical_profiles = array();
        foreach ( $bookings_raw as $b ) {
            $canonical_id = yatoon_resolve_client_id( $b->customer_email, $b->customer_phone );
            if ( $canonical_id && ! array_key_exists($canonical_id,$canonical_profiles) ) {
                $canonical_profiles[$canonical_id] = yatoon_db_get_row( $wpdb->prepare("SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE id=%d",$canonical_id) );
            }
            $canonical_profile = $canonical_profiles[$canonical_id] ?? null;
            $b->client_id = $canonical_profile ? $canonical_id : 0;
            if ($canonical_profile) {
                $history_match=YATOON_Client_Merge::booking_match_sql();
                $history_stats=yatoon_db_get_row($wpdb->prepare("SELECT COUNT(b.id) AS visits, MAX(CASE WHEN b.id<>%d THEN b.start_time ELSE NULL END) AS last_visit FROM {$wpdb->prefix}yatoon_bookings b INNER JOIN {$wpdb->prefix}yatoon_clients c ON c.id=%d WHERE {$history_match}",$b->id,$canonical_id));
                $b->client_booking_count=$history_stats ? (int)$history_stats->visits : 0;
                $b->client_last_booking=$history_stats ? $history_stats->last_visit : '';
            } else { $b->client_booking_count=0; $b->client_last_booking=''; }

            foreach (array('allergies','preferences','notes','tags') as $field) { $b->{'client_'.$field} = $canonical_profile ? ($canonical_profile->{$field} ?? '') : ''; }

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
            $b->service_name = $main_service_name ?: 'Service';
            $option_names = ! empty( $b->option_names ) ? array_map( 'trim', explode( ',', (string) $b->option_names ) ) : array();
            $b->option_names = implode( ', ', array_values( array_unique( array_filter( $option_names ) ) ) );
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
            if ( ! isset( $schedule[ $date ] ) ) { $schedule[ $date ] = array();
            }
            $schedule[ $date ][] = $b;
        }

        $staff_roster = $can_view_all
            ? yatoon_db_get_results( "SELECT id, name, calendar_color AS color FROM {$wpdb->prefix}yatoon_staff WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC" )
            : array( (object) array( 'id' => $staff->id, 'name' => $staff->name, 'color' => $staff->calendar_color ) );

        wp_send_json_success( array(
            'schedule'    => $schedule,
            'today'       => ( new DateTime( 'today', $tz_obj ) )->format( 'Y-m-d' ),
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
                "SELECT id, name, duration_minutes, price_modifier, group_name
                 FROM {$wpdb->prefix}yatoon_service_options
                 WHERE service_id = %d
                 ORDER BY CASE WHEN group_name = 'Add-on' THEN 1 ELSE 0 END, sort_order ASC, id ASC",
                $service->id
            ) );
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

        wp_send_json_success( array(
            'services'    => $services,
            'staff'       => $staff,
            'permissions' => self::permissions_payload( yatoon_db_get_var( $wpdb->prepare( "SELECT portal_permissions FROM {$wpdb->prefix}yatoon_staff WHERE id = %d", $staff_id ) ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        ) );
    }
}
