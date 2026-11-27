<?php
/**
 * Admin-side booking operations: status, payment status, reschedule, delete, customer emails.
 *
 * Extracted from class-yatoon-admin.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Admin_Bookings {

    /**
     * Normalize the Front Desk filters shared by the initial page and AJAX
     * pagination. Keeping these values in one place prevents a loaded page
     * from drifting away from the active filter.
     *
     * @param array $request Request values.
     * @return array<string, int|string>
     */
    private function front_desk_filters_from_request( array $request ) {
        $status = isset( $request['front_desk_status'] ) ? sanitize_key( wp_unslash( $request['front_desk_status'] ) ) : '';
        if ( ! in_array( $status, array( 'pending', 'confirmed', 'arrived', 'in_progress', 'completed', 'no_show', 'cancelled' ), true ) ) {
            $status = '';
        }

        $search = isset( $request['front_desk_search'] ) ? sanitize_text_field( wp_unslash( $request['front_desk_search'] ) ) : '';
        $search = substr( trim( $search ), 0, 100 );

        return array(
            'status'      => $status,
            'staff_id'    => isset( $request['front_desk_staff'] ) ? absint( $request['front_desk_staff'] ) : 0,
            'location_id' => isset( $request['front_desk_location'] ) ? absint( $request['front_desk_location'] ) : 0,
            'search'      => $search,
        );
    }

    /**
     * Build a safe SQL fragment for a single day of Front Desk bookings.
     *
     * The start-time range remains outside this helper so every caller keeps
     * the indexed daily boundary as the first predicate.
     *
     * @param array<string, int|string> $filters Normalized filters.
     * @return array{sql:string,args:array<int,mixed>}
     */
    private function front_desk_filter_sql( array $filters ) {
        global $wpdb;

        $clauses = array();
        $args    = array();
        $status  = (string) ( $filters['status'] ?? '' );

        if ( 'confirmed' === $status ) {
            $clauses[] = "(b.status = %s OR b.status = 'ACCEPTED')";
            $args[]    = 'confirmed';
        } elseif ( 'cancelled' === $status ) {
            $clauses[] = 'b.status LIKE %s';
            $args[]    = 'cancelled%';
        } elseif ( '' !== $status ) {
            $clauses[] = 'b.status = %s';
            $args[]    = $status;
        }

        $staff_id = absint( $filters['staff_id'] ?? 0 );
        if ( $staff_id ) {
            $clauses[] = 'b.staff_id = %d';
            $args[]    = $staff_id;
        }

        $location_id = absint( $filters['location_id'] ?? 0 );
        if ( $location_id ) {
            $clauses[] = 'b.location_id = %d';
            $args[]    = $location_id;
        }

        $search = (string) ( $filters['search'] ?? '' );
        if ( '' !== $search ) {
            $like      = '%' . $wpdb->esc_like( $search ) . '%';
            $clauses[] = '(b.customer_name LIKE %s OR b.customer_email LIKE %s OR b.customer_phone LIKE %s OR s.name LIKE %s)';
            $args      = array_merge( $args, array( $like, $like, $like, $like ) );
        }

        return array(
            'sql'  => $clauses ? ' AND ' . implode( ' AND ', $clauses ) : '',
            'args' => $args,
        );
    }

    /**
     * AJAX: load the next page of today's Front Desk appointments.
     * The dashboard renders only the first 20 rows server-side so large salons
     * do not pay the cost of rendering the entire day on initial load.
     */
    public function ajax_front_desk_load_more() {
        check_ajax_referer( 'yatoon_admin_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied', 'yatoon-booking-system' ) ) );
        }

        $offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
        $limit  = isset( $_POST['limit'] ) ? min( 50, max( 1, absint( $_POST['limit'] ) ) ) : 20;
        global $wpdb;
        $bookings_table = esc_sql( $wpdb->prefix . 'yatoon_bookings' );
        $services_table = esc_sql( $wpdb->prefix . 'yatoon_services' );
        $staff_table    = esc_sql( $wpdb->prefix . 'yatoon_staff' );
        $locations_table = esc_sql( $wpdb->prefix . 'yatoon_locations' );
        $filters        = $this->front_desk_filters_from_request( $_POST );
        $location_id    = absint( $filters['location_id'] ?? 0 );
        $front_desk_tz  = yatoon_timezone( $location_id ?: null );
        $today          = ( new DateTimeImmutable( 'now', $front_desk_tz ) )->format( 'Y-m-d' );
        $today_start    = $today . ' 00:00:00';
        $today_end      = ( new DateTimeImmutable( $today, $front_desk_tz ) )->modify( '+1 day' )->format( 'Y-m-d' ) . ' 00:00:00';
        $filter_query   = $this->front_desk_filter_sql( $filters );
        $filter_sql     = $filter_query['sql'];
        $filter_args    = $filter_query['args'];
        $total_query    = 'SELECT COUNT(b.id) FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from the fixed WordPress prefix. */ $bookings_table . ' b
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from the fixed WordPress prefix. */ $services_table . ' s ON b.service_id = s.id
             WHERE b.start_time >= %s AND b.start_time < %s' . $filter_sql;
        $total          = (int) yatoon_db_get_var( $wpdb->prepare( $total_query, array_merge( array( $today_start, $today_end ), $filter_args ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        $bookings_query =
            'SELECT b.*, s.name AS service_name, st.name AS staff_name, l.name AS location_name
             FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from the fixed WordPress prefix. */ $bookings_table . ' b
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from the fixed WordPress prefix. */ $services_table . ' s ON b.service_id = s.id
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from the fixed WordPress prefix. */ $staff_table . ' st ON b.staff_id = st.id
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from the fixed WordPress prefix. */ $locations_table . ' l ON b.location_id = l.id
             WHERE b.start_time >= %s AND b.start_time < %s' . $filter_sql . '
             ORDER BY b.start_time ASC, b.id ASC
             LIMIT %d OFFSET %d';
        $today_bookings = yatoon_db_get_results( $wpdb->prepare( $bookings_query, array_merge( array( $today_start, $today_end ), $filter_args, array( $limit, $offset ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.

        $front_desk_statuses = array(
            'pending'   => __( 'Pending', 'yatoon-booking-system' ),
            'confirmed' => __( 'Confirmed', 'yatoon-booking-system' ),
            'arrived'   => __( 'Checked in', 'yatoon-booking-system' ),
        'in_progress' => __( 'In service', 'yatoon-booking-system' ),
            'completed' => __( 'Completed', 'yatoon-booking-system' ),
            'no_show'   => __( 'No-show', 'yatoon-booking-system' ),
            'cancelled' => __( 'Cancelled', 'yatoon-booking-system' ),
        );
        $front_desk_payment_statuses = array(
            'unpaid'              => __( 'Unpaid', 'yatoon-booking-system' ),
            'paid'                => __( 'Paid', 'yatoon-booking-system' ),
            'paid_square_pos'     => __( 'Paid in Square POS', 'yatoon-booking-system' ),
            'deposit_paid'        => __( 'Deposit paid', 'yatoon-booking-system' ),
            'payment_processing'  => __( 'Bank payment processing', 'yatoon-booking-system' ),
            'payment_failed'      => __( 'Payment failed', 'yatoon-booking-system' ),
            'no_show_fee_charged' => __( 'No-show fee charged', 'yatoon-booking-system' ),
            'no_show_fee_waived'  => __( 'No-show fee waived', 'yatoon-booking-system' ),
            'partially_refunded'  => __( 'Partially refunded', 'yatoon-booking-system' ),
            'refunded'            => __( 'Refunded', 'yatoon-booking-system' ),
            'waived'              => __( 'Waived', 'yatoon-booking-system' ),
        );
        $front_desk_can_manage_commerce = YATOON_Access::can( 'yatoon_manage_commerce' );
        $front_desk_row_offset          = $offset;
        ob_start();
        include SBS_PLUGIN_DIR . 'admin/views/partials/front-desk-booking-rows.php';
        $html  = ob_get_clean();
        $loaded = count( (array) $today_bookings );
        $shown  = min( $total, $offset + $loaded );
        wp_send_json_success( array(
            'html'        => $html,
            'total'       => $total,
            'shown'       => $shown,
            'next_offset' => $offset + $loaded,
            'has_more'    => ( $offset + $loaded ) < $total,
        ) );
    }

    /**
     * AJAX: bulk delete bookings
     */
    public function ajax_delete_bookings() {
        check_ajax_referer('yatoon_delete_bookings', 'nonce');

        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $booking_ids = isset($_POST['booking_ids']) ? array_map('intval', $_POST['booking_ids']) : array();

        if (empty($booking_ids)) {
            wp_send_json_error(__( 'No bookings selected', 'yatoon-booking-system' ));
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_bookings' );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is derived from the fixed WordPress prefix.
        $deleted = yatoon_db_query($wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            'DELETE FROM `' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . '` WHERE id IN (' . implode(',', array_fill(0, count($booking_ids), '%d')) . ')', // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names use $wpdb->prefix
            $booking_ids
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

        if ($deleted !== false) {
            wp_send_json_success(array(
                'message' => sprintf('%d booking(s) deleted successfully', $deleted),
            ));
        } else {
            wp_send_json_error(__( 'Failed to delete bookings', 'yatoon-booking-system' ));
        }
    }

    /**
     * AJAX: delete a single booking (including multi-service group members)
     * Fixes: yatoon_delete_single_booking was called in JS but never registered.
     */
    public function ajax_delete_single_booking() {
        check_ajax_referer('yatoon_delete_bookings', 'nonce');

        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }

        $id = isset($_POST['id']) ? intval($_POST['id']) : 0;
        if (!$id) {
            wp_send_json_error(array('message' => __( 'Invalid booking ID', 'yatoon-booking-system' )));
        }

        global $wpdb;
        $table = esc_sql($wpdb->prefix . 'yatoon_bookings');

        // Find the group_id of this booking so we can delete all siblings in the same multi-service group
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is derived from the fixed WordPress prefix.
        $booking = yatoon_db_get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $wpdb->prepare('SELECT group_id FROM `' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . '` WHERE id = %d', $id)
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

        if ($booking && !empty($booking->group_id)) {
            // Delete all bookings in the same multi-service group
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is derived from the fixed WordPress prefix.
            $deleted = yatoon_db_query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->prepare('DELETE FROM `' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . '` WHERE group_id = %s', $booking->group_id)
            );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
        } else {
            // Single-service booking
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is derived from the fixed WordPress prefix.
            $deleted = yatoon_db_query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $wpdb->prepare('DELETE FROM `' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . '` WHERE id = %d', $id)
            );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
        }

        if ($deleted !== false) {
            wp_send_json_success(array('message' => __( 'Booking deleted successfully', 'yatoon-booking-system' )));
        } else {
            wp_send_json_error(array('message' => __( 'Failed to delete booking', 'yatoon-booking-system' )));
        }
    }

    /**
     * AJAX: update booking operational status
     */
    /** Correct the price of a Square appointment (Square sends no sale amount). */
    public function ajax_set_booking_price() {
        check_ajax_referer( 'yatoon_admin_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error( __( 'Permission denied', 'yatoon-booking-system' ) );
        }
        $id  = absint( $_POST['booking_id'] ?? 0 );
        $raw = trim( sanitize_text_field( wp_unslash( $_POST['price'] ?? '' ) ) );
        if ( ! $id || ! preg_match( '/^\d{1,8}(?:\.\d{1,2})?$/D', $raw ) ) {
            wp_send_json_error( __( 'Enter a price of 0 or more, with at most two decimal places.', 'yatoon-booking-system' ) );
        }
        global $wpdb;
        $booking = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d", $id ) );
        if ( ! $booking || ! YATOON_Service_Pricing::price_editable( $booking ) ) {
            wp_send_json_error( __( 'Booking not found.', 'yatoon-booking-system' ) );
        }
        $result = YATOON_Service_Pricing::save_price( $booking, YATOON_Service_Pricing::payable_from_menu( $booking, (float) $raw ), sprintf( 'Price set in WordPress admin by user #%d', get_current_user_id() ), false, (float) $raw );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message() );
        }
        wp_send_json_success( array( 'message' => __( 'Price saved.', 'yatoon-booking-system' ) ) );
    }

    public function ajax_update_booking_status() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $id = isset($_POST['booking_id']) ? intval($_POST['booking_id']) : 0;
        $status = isset($_POST['status']) ? sanitize_key(wp_unslash($_POST['status'])) : '';
        $allowed = array('pending', 'confirmed', 'arrived', 'in_progress', 'completed', 'no_show', 'cancelled');
        if (!$id || !in_array($status, $allowed, true)) {
            wp_send_json_error(__( 'Invalid booking status', 'yatoon-booking-system' ));
        }

        global $wpdb;
        if ( isset( $_POST['expected_status'] ) && ! is_scalar( $_POST['expected_status'] ) ) {
            wp_send_json_error( __( 'Invalid visit transition.', 'yatoon-booking-system' ) );
        }
        $expected_status = isset( $_POST['expected_status'] ) ? sanitize_key( wp_unslash( $_POST['expected_status'] ) ) : '';
        $status_where = array( 'id' => $id );
        if ( '' !== $expected_status ) {
            $transitions = array( 'confirmed' => 'pending', 'arrived' => 'confirmed', 'in_progress' => 'arrived', 'completed' => 'in_progress' );
            if ( ! isset( $transitions[ $status ] ) || $transitions[ $status ] !== $expected_status ) {
                wp_send_json_error( __( 'Invalid visit transition.', 'yatoon-booking-system' ) );
            }
            $status_where['status'] = $expected_status;
        }
        $result = YATOON_Reliability::booking_status( $id, $status, $expected_status );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( array( 'message' => $result->get_error_message(), 'error_code' => $result->get_error_code() ) );
        }
        wp_send_json_success(array('message' => __( 'Booking status updated.', 'yatoon-booking-system' )));
    }

    /**
     * AJAX: update booking payment status
     */
    public function ajax_update_payment_status() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_commerce' ) ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $id = isset($_POST['booking_id']) ? intval($_POST['booking_id']) : 0;
        $payment_status = isset($_POST['payment_status']) ? sanitize_key(wp_unslash($_POST['payment_status'])) : '';
        $note = isset($_POST['payment_note']) ? sanitize_textarea_field(wp_unslash($_POST['payment_note'])) : '';
        $allowed = array('unpaid', 'paid', 'paid_square_pos', 'deposit_paid', 'payment_processing', 'payment_failed', 'partially_refunded', 'refunded', 'waived', 'no_show_fee_charged', 'no_show_fee_waived');
        if (!$id || !in_array($payment_status, $allowed, true)) {
            wp_send_json_error(__( 'Invalid payment status', 'yatoon-booking-system' ));
        }

        global $wpdb;
        if ( in_array( $payment_status, array( 'paid', 'paid_square_pos', 'deposit_paid' ), true ) ) {
            $booking = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d", $id ) );
            if ( $booking && YATOON_Service_Pricing::visit_needs_price_review( $booking ) ) {
                $price_error = YATOON_Service_Pricing::price_confirmation_error( __( 'Confirm the missing service prices before marking this visit paid.', 'yatoon-booking-system' ) );
                wp_send_json_error( $price_error->get_error_message() );
            }
        }
        $result = yatoon_db_update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prefix . 'yatoon_bookings',
            array(
                'payment_status'     => $payment_status,
                'payment_note'       => $note,
                'payment_updated_at' => current_time('mysql'),
                'updated_at'         => current_time('mysql'),
            ),
            array('id' => $id),
            array('%s', '%s', '%s', '%s'),
            array('%d')
        );

        if ($result === false) {
            wp_send_json_error(__( 'Failed to update payment status', 'yatoon-booking-system' ));
        }
        $booking_row = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d LIMIT 1", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ( $booking_row ) {
            do_action( 'yatoon_payment_status_changed', $id, $payment_status, $booking_row );
        }
        wp_send_json_success(array('message' => __( 'Payment status updated.', 'yatoon-booking-system' )));
    }

    public function ajax_get_admin_reschedule_slots() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }

        $booking_id = isset($_POST['booking_id']) ? absint($_POST['booking_id']) : 0;
        $staff_id   = isset($_POST['staff_id']) ? absint($_POST['staff_id']) : 0;
        $date       = isset($_POST['date']) ? sanitize_text_field(wp_unslash($_POST['date'])) : '';

        if ( ! $booking_id || ! $staff_id || ! yatoon_is_valid_date( $date ) ) {
            wp_send_json_error(array('message' => __( 'Invalid reschedule request.', 'yatoon-booking-system' )));
        }

        global $wpdb;
        $booking = yatoon_db_get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d LIMIT 1",
            $booking_id
        ));
        if (!$booking) {
            wp_send_json_error(array('message' => __( 'Booking not found.', 'yatoon-booking-system' )));
        }

        if ( ! empty( $booking->group_booking_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Grouped appointments must be moved as one visit.', 'yatoon-booking-system' ) ) );
        }
        $location_id = absint( $booking->location_id ?? 0 );
        try {
            $local_tz = ! empty( $booking->booking_timezone )
                ? new DateTimeZone( $booking->booking_timezone )
                : yatoon_timezone( $location_id ?: null );
            $original_start = new DateTime( $booking->start_time, $local_tz );
            $original_end   = new DateTime( $booking->end_time, $local_tz );
            $duration_min   = max( 1, (int) round( ( $original_end->getTimestamp() - $original_start->getTimestamp() ) / 60 ) );
        } catch ( Exception $exception ) {
            wp_send_json_error( array( 'message' => __( 'The existing booking time is invalid.', 'yatoon-booking-system' ) ) );
        }
        $slots = class_exists('YATOON_Business_Hours')
            ? YATOON_Business_Hours::get_available_slots_for_date($date, intval($booking->service_id), $staff_id, $booking_id, $local_tz, $duration_min, $location_id)
            : array();

        $grid_day_start = new DateTime( $date . ' 00:00:00', $local_tz );
        wp_send_json_success(array(
            'slots' => array_map(function ( $slot ) use ( $local_tz, $grid_day_start ) {
                $grid_minute = null;
                try {
                    $slot_start  = new DateTime( $slot['datetime'] ?? '', $local_tz );
                    $grid_minute = (int) round( ( $slot_start->getTimestamp() - $grid_day_start->getTimestamp() ) / 60 );
                } catch ( Exception $exception ) {
                    // Keep the slot usable by the Move fallback even if one
                    // malformed display coordinate cannot be calculated.
                }
                return array(
                    'display'     => $slot['display'] ?? '',
                    'datetime'    => $slot['datetime'] ?? '',
                    'grid_minute' => $grid_minute,
                );
            }, (array) $slots),
        ));
    }

    public function ajax_admin_reschedule_booking() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }

        if (get_option('yatoon_active_platform', 'local') !== 'local') {
            wp_send_json_error(array('message' => __( 'Drag reschedule is available for Local booking mode. Update Square/Vagaro appointments in the source calendar, then sync.', 'yatoon-booking-system' )));
        }

        $booking_id = isset($_POST['booking_id']) ? absint($_POST['booking_id']) : 0;
        $staff_id   = isset($_POST['staff_id']) ? absint($_POST['staff_id']) : 0;
        $start_raw  = isset($_POST['start_at']) ? sanitize_text_field(wp_unslash($_POST['start_at'])) : '';

        // notify_method: 'none' | 'email' | 'sms' | 'both'. Falls back to the legacy
        // boolean notify_customer (checkbox) so any cached/old JS keeps working.
        $notify_method = isset($_POST['notify_method']) ? sanitize_key(wp_unslash($_POST['notify_method'])) : '';
        if (!in_array($notify_method, array('none', 'email', 'sms', 'both', 'whatsapp', 'email_whatsapp', 'all'), true)) {
            $notify_method = !empty($_POST['notify_customer']) ? 'email' : 'none';
        }

        if (!$booking_id || !$staff_id || !$start_raw) {
            wp_send_json_error(array('message' => __( 'Missing reschedule details.', 'yatoon-booking-system' )));
        }

        global $wpdb;
        // Same visit lock as cancel, status, staff portal, REST and customer
        // changes. Read the row only after it is held, so a cancellation that
        // finished while this request waited can never be overwritten.
        $row_locks = YATOON_Booking_Lock::acquire_booking( $booking_id );
        if ( false === $row_locks ) {
            wp_send_json_error( YATOON_Booking_Lock::failure_details() );
        }
        register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $row_locks );
        $booking = yatoon_db_get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d LIMIT 1",
            $booking_id
        ));
        if (!$booking) {
            wp_send_json_error(array('message' => __( 'Booking not found.', 'yatoon-booking-system' )));
        }
        $current_status = (string) $booking->status;
        if ( ! yatoon_status_occupies_slot( $current_status ) || in_array( strtolower( $current_status ), array( 'completed', 'canceled', 'cancelled_by_seller', 'declined' ), true ) ) {
            wp_send_json_error( array( 'message' => __( 'This appointment is cancelled or already finished, so it cannot be moved. Reload the calendar. To bring a cancelled appointment back, restore it first.', 'yatoon-booking-system' ), 'error_code' => 'booking_not_movable' ) );
        }
        if ( ! class_exists( 'YATOON_Business_Hours' ) ) {
            wp_send_json_error( array( 'message' => __( 'Availability validation is unavailable.', 'yatoon-booking-system' ) ) );
        }

        try {
            $tz = ! empty( $booking->booking_timezone )
                ? new DateTimeZone( $booking->booking_timezone )
                : yatoon_timezone( absint( $booking->location_id ?? 0 ) ?: null );
            $start_dt = YATOON_Business_Hours::parse_strict_local_datetime( $start_raw, $tz );
            if ( ! $start_dt ) {
                throw new Exception( 'invalid local time' );
            }
        } catch (Exception $e) {
            wp_send_json_error(array('message' => __( 'Invalid date or time.', 'yatoon-booking-system' )));
        }

        // Booking datetimes are stored as site-local wall time. Parse both in
        // that same timezone so a reschedule preserves the real duration when
        // the selected day or the original booking crosses a DST transition.
        try {
            $original_start = new DateTime( $booking->start_time, $tz );
            $original_end   = new DateTime( $booking->end_time, $tz );
            $duration_min   = max( 1, (int) round( ( $original_end->getTimestamp() - $original_start->getTimestamp() ) / 60 ) );
        } catch ( Exception $exception ) {
            wp_send_json_error( array( 'message' => __( 'The existing booking duration is invalid.', 'yatoon-booking-system' ) ) );
        }
        $end_dt       = clone $start_dt;
        $end_dt->setTimestamp( $start_dt->getTimestamp() + ( $duration_min * MINUTE_IN_SECONDS ) );

        if ( ! empty( $booking->group_booking_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Grouped appointments must be moved as one visit.', 'yatoon-booking-system' ) ) );
        }
        $location_id = absint( $booking->location_id ?? 0 );
        $booking_locks = class_exists( 'YATOON_Booking_Lock' ) ? YATOON_Booking_Lock::acquire( $start_dt, $end_dt ) : false;
        if ( false === $booking_locks ) {
            wp_send_json_error( YATOON_Booking_Lock::failure_details() );
        }
        register_shutdown_function( static function () use ( $booking_locks ) {
            if ( class_exists( 'YATOON_Booking_Lock' ) ) {
                YATOON_Booking_Lock::release( $booking_locks );
            }
        } );
        if (!class_exists('YATOON_Business_Hours') || !YATOON_Business_Hours::is_valid_slot(
            $start_dt->format('Y-m-d H:i:s'),
            intval($booking->service_id),
            $staff_id,
            $booking_id,
            $tz,
            $duration_min,
            $location_id
        )) {
            wp_send_json_error(array('message' => __( 'That time is no longer available for this staff member.', 'yatoon-booking-system' )));
        }

        if ( false === yatoon_db_query( 'START TRANSACTION' ) ) {
            wp_send_json_error( array( 'message' => __( 'Could not start the reschedule transaction.', 'yatoon-booking-system' ) ) );
        }
        $updated = yatoon_db_update(
            $wpdb->prefix . 'yatoon_bookings',
            array(
                'staff_id'    => $staff_id,
                'start_time'  => $start_dt->format('Y-m-d H:i:s'),
                'end_time'    => $end_dt->format('Y-m-d H:i:s'),
                'status'      => 'pending',
                'updated_at'  => current_time('mysql'),
            ),
            array('id' => $booking_id, 'status' => $current_status),
            array('%d', '%s', '%s', '%s', '%s'),
            array('%d', '%s')
        );
        if ( 0 === $updated ) {
            // Zero rows: either nothing changed, or the status moved on.
            $now_status = yatoon_db_get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d", $booking_id ) );
            if ( (string) $now_status !== $current_status ) {
                yatoon_db_query( 'ROLLBACK' );
                wp_send_json_error( array( 'message' => __( 'This appointment changed while you were moving it. Reload the calendar and try again.', 'yatoon-booking-system' ), 'error_code' => 'booking_changed' ) );
            }
        }

        if ($updated === false || false === yatoon_db_query( 'COMMIT' ) ) {
            yatoon_db_query( 'ROLLBACK' );
            wp_send_json_error(array('message' => __( 'Could not reschedule booking.', 'yatoon-booking-system' )));
        }

        if ($notify_method !== 'none') {
            // Join service/staff names so the email + SMS templates render properly
            // (the bare bookings row only has service_id/staff_id).
            $fresh = yatoon_db_get_row($wpdb->prepare(
                "SELECT b.*, s.name AS service_name, st.name AS staff_name
                 FROM {$wpdb->prefix}yatoon_bookings b
                 LEFT JOIN {$wpdb->prefix}yatoon_services s ON b.service_id = s.id
                 LEFT JOIN {$wpdb->prefix}yatoon_staff st ON b.staff_id = st.id
                 WHERE b.id = %d LIMIT 1",
                $booking_id
            ));
            if ($fresh) {
                $fresh_arr = (array) $fresh;
                if (in_array($notify_method, array('email', 'both', 'email_whatsapp', 'all'), true) && class_exists('YATOON_Notifications')) {
                    $notif = new YATOON_Notifications();
                    $notif->send_reschedule_email($fresh_arr);
                }
                if (in_array($notify_method, array('sms', 'both', 'all'), true) && class_exists('YATOON_Twilio')) {
                    YATOON_Twilio::send_reschedule_sms($fresh_arr);
                }
                if (class_exists('YATOON_WhatsApp') && in_array($notify_method, array('whatsapp', 'email_whatsapp', 'all'), true)) {
                    YATOON_WhatsApp::send_reschedule($fresh_arr);
                }
            }
        }

        $integration_booking = yatoon_db_get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d", $booking_id));
        if ($integration_booking) {
            do_action('yatoon_booking_rescheduled', $integration_booking);
        }

        wp_send_json_success(array(
            'message'    => __( 'Booking rescheduled.', 'yatoon-booking-system' ),
            'start_time' => $start_dt->format('g:i A'),
            'end_time'   => $end_dt->format('g:i A'),
            'date'       => $start_dt->format('Y-m-d'),
            'staff_id'   => $staff_id,
        ));
    }

    /** Add a one-day staff break from the operations calendar. */
    public function ajax_add_calendar_break() {
        check_ajax_referer( 'yatoon_admin_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ), 403 );
        }

        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        $date     = sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) );
        $start    = sanitize_text_field( wp_unslash( $_POST['start_time'] ?? '' ) );
        $end      = sanitize_text_field( wp_unslash( $_POST['end_time'] ?? '' ) );
        $reason   = sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) );

        if ( ! $staff_id || ! yatoon_is_valid_date( $date ) || ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $start ) || ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $end ) ) {
            wp_send_json_error( array( 'message' => __( 'Choose a valid employee, date, start, and end time.', 'yatoon-booking-system' ) ) );
        }

        try {
            $break_tz = yatoon_timezone();
            $start_dt = YATOON_Business_Hours::parse_strict_local_datetime( $date . ' ' . $start . ':00', $break_tz );
            $end_dt   = YATOON_Business_Hours::parse_strict_local_datetime( $date . ' ' . $end . ':00', $break_tz );
            if ( ! $start_dt || ! $end_dt ) {
                throw new Exception( 'invalid local time' );
            }
        } catch ( Exception $e ) {
            wp_send_json_error( array( 'message' => __( 'The break time is invalid.', 'yatoon-booking-system' ) ) );
        }
        if ( $end_dt <= $start_dt ) {
            wp_send_json_error( array( 'message' => __( 'Break end time must be after its start time.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $staff_exists = (bool) yatoon_db_get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE id=%d AND is_active=1 LIMIT 1",
            $staff_id
        ) );
        if ( ! $staff_exists ) {
            wp_send_json_error( array( 'message' => __( 'Employee not found.', 'yatoon-booking-system' ) ) );
        }

        $booking_conflict = (bool) yatoon_db_get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}yatoon_bookings
             WHERE staff_id=%d
               AND status NOT IN ('cancelled','canceled','cancelled_by_customer','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','declined','DECLINED')
               AND start_time < %s AND end_time > %s
             LIMIT 1",
            $staff_id,
            $end_dt->format( 'Y-m-d H:i:s' ),
            $start_dt->format( 'Y-m-d H:i:s' )
        ) );
        if ( $booking_conflict ) {
            wp_send_json_error( array( 'message' => __( 'This break overlaps an existing booking. Move the booking first.', 'yatoon-booking-system' ) ) );
        }

        $rule = $start_dt->format( 'Y-m-d H:i' ) . '|' . $end_dt->format( 'Y-m-d H:i' );
        if ( '' !== $reason ) {
            $rule .= '|' . $reason;
        }
        $existing = YATOON_Business_Hours::get_staff_time_off_rules( $staff_id );
        $rules = trim( $existing . "\n" . $rule );
        if ( ! YATOON_Business_Hours::save_staff_time_off_rules( $staff_id, $rules ) ) {
            wp_send_json_error( array( 'message' => __( 'Could not save the break.', 'yatoon-booking-system' ) ) );
        }

        wp_send_json_success( array( 'message' => __( 'Temporary break added.', 'yatoon-booking-system' ) ) );
    }

    /** Remove one staff time-off rule from the operations calendar. */
    public function ajax_delete_calendar_break() {
        check_ajax_referer( 'yatoon_admin_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ), 403 );
        }

        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        $rule_key = sanitize_text_field( wp_unslash( $_POST['break_key'] ?? '' ) );
        $rules = YATOON_Business_Hours::normalize_staff_time_off_rules( YATOON_Business_Hours::get_staff_time_off_rules( $staff_id ) );
        $kept = array();
        $removed = false;
        foreach ( array_filter( array_map( 'trim', explode( "\n", $rules ) ) ) as $rule ) {
            if ( hash_equals( YATOON_Business_Hours::time_off_rule_key( $rule ), $rule_key ) ) {
                $removed = true;
                continue;
            }
            $kept[] = $rule;
        }
        if ( ! $staff_id || ! $removed ) {
            wp_send_json_error( array( 'message' => __( 'Break not found.', 'yatoon-booking-system' ) ) );
        }
        if ( ! YATOON_Business_Hours::save_staff_time_off_rules( $staff_id, implode( "\n", $kept ) ) ) {
            wp_send_json_error( array( 'message' => __( 'Could not remove the break.', 'yatoon-booking-system' ) ) );
        }

        wp_send_json_success( array( 'message' => __( 'Break removed.', 'yatoon-booking-system' ) ) );
    }

    public function ajax_send_payment_request() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_commerce' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }

        $booking_id = isset($_POST['booking_id']) ? absint($_POST['booking_id']) : 0;
        if (!$booking_id) {
            wp_send_json_error(array('message' => __( 'Invalid booking.', 'yatoon-booking-system' )));
        }

        global $wpdb;
        $booking = yatoon_db_get_row($wpdb->prepare(
            "SELECT b.*, s.name AS service_name, st.name AS staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON b.service_id = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st ON b.staff_id = st.id
             WHERE b.id = %d LIMIT 1",
            $booking_id
        ));
        if (!$booking || empty($booking->customer_email)) {
            wp_send_json_error(array('message' => __( 'Booking email not found.', 'yatoon-booking-system' )));
        }

        $business = get_option('yatoon_business_name', get_bloginfo('name'));
        $pay_url = get_option('yatoon_payment_request_url', '');
        if (!$pay_url) {
            wp_send_json_error(array('message' => __( 'Configure a Payment Request URL in Settings before sending a payment request.', 'yatoon-booking-system' )));
        }

        /* translators: %s: business name. */
        $subject = sprintf(__('Payment reminder for your appointment at %s', 'yatoon-booking-system'), $business);
        $body = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;padding:20px;color:#111827;">'
              . '<h2 style="margin-top:0;">' . esc_html($business) . '</h2>'
              . '<p>' . sprintf( /* translators: %s: customer name. */ esc_html__( 'Hi %s,', 'yatoon-booking-system' ), esc_html($booking->customer_name) ) . '</p>'
              . '<p>' . esc_html__( 'This is a friendly payment reminder for your appointment.', 'yatoon-booking-system' ) . '</p>'
              . '<p><strong>' . esc_html__( 'Service:', 'yatoon-booking-system' ) . '</strong> ' . esc_html($booking->service_name ?: __( 'Appointment', 'yatoon-booking-system' )) . '<br>'
              . '<strong>' . esc_html__( 'Date:', 'yatoon-booking-system' ) . '</strong> ' . esc_html(gmdate('F j, Y g:i A', strtotime($booking->start_time))) . '<br>'
              . '<strong>' . esc_html__( 'Total:', 'yatoon-booking-system' ) . '</strong> $' . esc_html(number_format(YATOON_Booking_Payment_History::amount_due($booking), 2)) . '</p>';
        $body .= '<p><a href="' . esc_url($pay_url) . '" style="display:inline-block;background:#111827;color:#fff;padding:12px 20px;border-radius:6px;text-decoration:none;font-weight:700;">' . esc_html__( 'Pay now', 'yatoon-booking-system' ) . '</a></p>';
        $body .= '<p>' . esc_html__( 'If you already paid, please ignore this message. Thank you!', 'yatoon-booking-system' ) . '</p></div>';

        $sent = wp_mail($booking->customer_email, $subject, $body, array('Content-Type: text/html; charset=UTF-8'));
        if (!$sent) {
            wp_send_json_error(array('message' => __( 'Email failed.', 'yatoon-booking-system' )));
        }
        yatoon_db_update(
            $wpdb->prefix . 'yatoon_bookings',
            array(
                'payment_note' => trim(( $booking->payment_note ? $booking->payment_note . "\n" : '' ) . 'Payment request sent ' . current_time('mysql')),
                'payment_updated_at' => current_time('mysql'),
            ),
            array('id' => $booking_id),
            array('%s', '%s'),
            array('%d')
        );
        wp_send_json_success(array('message' => __( 'Payment request sent.', 'yatoon-booking-system' )));
    }

    public function ajax_send_recall_email() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_clients' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }
        $name  = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : __( 'there', 'yatoon-booking-system' );
        $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
        if (!$email || !is_email($email)) {
            wp_send_json_error(array('message' => __( 'Customer email missing.', 'yatoon-booking-system' )));
        }
        $business = get_option('yatoon_business_name', get_bloginfo('name'));
        $book_url = get_option('yatoon_book_new_url', '');
        /* translators: %s: business name. */
        $subject = sprintf(__('We would love to see you again at %s', 'yatoon-booking-system'), $business);
        $body = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;padding:20px;color:#111827;">'
              . '<h2 style="margin-top:0;">' . esc_html($business) . '</h2>'
              . '<p>' . sprintf( /* translators: %s: name. */ esc_html__( 'Hi %s,', 'yatoon-booking-system' ), esc_html($name ?: __( 'there', 'yatoon-booking-system' )) ) . '</p>'
              . '<p>' . esc_html__( 'It has been a little while since your last visit. We would love to welcome you back.', 'yatoon-booking-system' ) . '</p>';
        if ($book_url) {
            $body .= '<p><a href="' . esc_url($book_url) . '" style="display:inline-block;background:#111827;color:#fff;padding:12px 20px;border-radius:6px;text-decoration:none;font-weight:700;">' . esc_html__( 'Book again', 'yatoon-booking-system' ) . '</a></p>';
        }
        $body .= '<p>' . esc_html__( 'Thank you for choosing us.', 'yatoon-booking-system' ) . '</p></div>';
        $sent = wp_mail($email, $subject, $body, array('Content-Type: text/html; charset=UTF-8'));
        if (!$sent) {
            wp_send_json_error(array('message' => __( 'Email failed.', 'yatoon-booking-system' )));
        }
        wp_send_json_success(array('message' => __( 'Recall email sent.', 'yatoon-booking-system' )));
    }
}
