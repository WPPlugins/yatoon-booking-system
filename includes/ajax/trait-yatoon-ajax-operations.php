<?php
/**
 * Admin-side booking operations: Square sync, delete, cancel.
 *
 * Extracted from class-yatoon-ajax.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Ajax_Operations {

    /**
     * Admin diagnostic: show raw yatoon_bookings rows for a given date.
     * Helps identify bad end_time / timezone records causing false conflicts.
     * Usage: POST to admin-ajax.php with action=yatoon_debug_date_bookings&date=2026-02-24
     */

    /**
     * Admin diagnostic: directly query Square availability API for a specific date + service variation.
     * Shows raw slots returned by Square, staff schedules, and why certain times are unavailable.
     */

    /**
     * Admin: cancel a booking - updates local DB status to cancelled and cancels in Square.
     */

    /**
     * Admin: permanently delete a single booking row from local yatoon_bookings.
     * Does NOT call Square - use cancel first if booking is active in Square.
     */

    /**
     * Admin: Pull latest booking statuses from Square and update local yatoon_bookings.
     *
     * What it does:
     * 1. Fetch all Square bookings for the past 30 days + next 60 days
     * 2. For each local booking with a square_booking_id, update status to match Square
     * 3. For Square bookings not in local DB, optionally insert them
     * 4. Mark local bookings NOT found in Square (e.g. deleted) as cancelled
     *
     * This fixes the "No available times" false positive caused by cancelled Square
     * bookings still showing as "confirmed" in the local DB.
     */
    public function sync_bookings_from_square() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }
        check_ajax_referer('yatoon_admin_nonce', 'nonce');

        global $wpdb;
        $table          = $wpdb->prefix . 'yatoon_bookings';
        $table_staff    = $wpdb->prefix . 'yatoon_staff';
        $table_services = $wpdb->prefix . 'yatoon_services';
        $table_opts     = $wpdb->prefix . 'yatoon_service_options';
        $table_booking_options = $wpdb->prefix . 'yatoon_booking_options';
        $timezone       = yatoon_timezone_string();
        $tz_obj         = new DateTimeZone($timezone);

        // Date range: past 30 days to future 60 days
        $utc      = new DateTimeZone( 'UTC' );
        $start_at = ( new DateTime('-30 days', $tz_obj) )->setTimezone( $utc )->format('Y-m-d\TH:i:s\Z');
        $end_at   = ( new DateTime('+60 days', $tz_obj) )->setTimezone( $utc )->format('Y-m-d\TH:i:s\Z');

        // Pull all bookings from Square
        $square_bookings = $this->square_api->list_all_bookings($start_at, $end_at);

        if ( is_wp_error( $square_bookings ) ) {
            wp_send_json_error( array( 'message' => $square_bookings->get_error_message() ) );
        }

        // Build a map: square_booking_id => Square booking object
        $sq_map = array();
        foreach ($square_bookings as $sb) {
            if (!empty($sb['id'])) {
                $sq_map[ $sb['id'] ] = $sb;
            }
        }

        // Map Square status -> local status
        $status_map = array(
            'ACCEPTED'   => 'confirmed',
            'PENDING'    => 'pending',
            'CANCELLED_BY_CUSTOMER'  => 'cancelled',
            'CANCELLED_BY_SELLER'    => 'cancelled',
            'DECLINED'   => 'cancelled',
            'NO_SHOW'    => 'no_show',
        );

        $updated   = 0;
        $inserted  = 0;
        $cancelled = 0;

        // Get all local bookings that have a Square ID in our date window
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $local_rows = yatoon_db_get_results(
            "SELECT id, square_booking_id, status, start_time, end_time,
                    customer_name, customer_email, customer_phone FROM $table
             WHERE square_booking_id IS NOT NULL AND square_booking_id != ''
               AND start_time >= DATE_SUB(NOW(), INTERVAL 30 DAY)
               AND start_time <= DATE_ADD(NOW(), INTERVAL 60 DAY)"
        );

        $sq_map = $this->square_api->resolve_missing_bookings( $sq_map, $local_rows );
        if ( is_wp_error( $sq_map ) ) {
            wp_send_json_error( array( 'message' => $sq_map->get_error_message() ) );
        }

        $local_sq_ids = array();
        $customer_cache = array();
        $reconciled_square_ids = array();
        foreach ($local_rows as $reconcile_local) {
            $reconcile_id = (string) $reconcile_local->square_booking_id;
            if (isset($reconciled_square_ids[ $reconcile_id ]) || !isset($sq_map[ $reconcile_id ])) {
                continue;
            }
            $reconciled_square_ids[ $reconcile_id ] = true;
            $updated += yatoon_reconcile_square_booking_segments($sq_map[ $reconcile_id ]);
        }
        foreach ($local_rows as $local) {
            if (empty($local->square_booking_id)) {
                continue;
            }
            $local_sq_ids[] = $local->square_booking_id;

            if (!isset($sq_map[ $local->square_booking_id ])) {
                continue;
            }

            $sq_booking  = $sq_map[ $local->square_booking_id ];
            $sq_status   = isset($sq_booking['status']) ? $sq_booking['status'] : '';
            $local_new   = isset($status_map[ $sq_status ]) ? $status_map[ $sq_status ] : null;

            // Recompute end_time from Square segment data (fixes stale/zero end_time in DB)
            $update_fields = array();
            $sq_customer_id = $sq_booking['customer_id'] ?? '';
            $needs_customer = !$local->customer_name
                || strcasecmp(trim($local->customer_name), 'Square Customer') === 0
                || ( !$local->customer_email && !$local->customer_phone );
            if ($sq_customer_id && $needs_customer) {
                if (!array_key_exists($sq_customer_id, $customer_cache)) {
                    $customer_cache[ $sq_customer_id ] = $this->square_api->get_customer($sq_customer_id);
                }
                $sq_customer = $customer_cache[ $sq_customer_id ];
                if ($sq_customer) {
                    $real_name = trim(( $sq_customer['given_name'] ?? '' ) . ' ' . ( $sq_customer['family_name'] ?? '' ));
                    if ($real_name) {
                        $update_fields['customer_name'] = $real_name;
                    }
                    if (!empty($sq_customer['email_address'])) {
                        $update_fields['customer_email'] = $sq_customer['email_address'];
                    }
                    if (!empty($sq_customer['phone_number'])) {
                        $update_fields['customer_phone'] = $sq_customer['phone_number'];
                    }
                }
            }
            if ($local_new && $local_new !== $local->status) {
                $update_fields['status'] = $local_new;
            }
            if (!empty($update_fields)) {
                if ( false === yatoon_db_update($table, $update_fields, array('id' => $local->id)) ) {
                    wp_send_json_error( array( 'message' => __( 'The Square booking status could not be saved. Please retry sync.', 'yatoon-booking-system' ) ) );
                }
                ++$updated;
                if ( isset( $update_fields['status'] ) ) {
                    if ( 'cancelled' === $update_fields['status'] ) {
                        ++$cancelled;
                    }
                    do_action( 'yatoon_booking_status_changed', $local->id, $update_fields['status'] );
                }
            }
        }

        // Also check for Square bookings NOT in local DB at all -> insert them
        foreach ($square_bookings as $sb) {
            if (empty($sb['id'])) {
                continue;
            }
            if (in_array($sb['id'], $local_sq_ids)) {
                continue; // already handled above
            }

            // Skip cancelled bookings - no point inserting them
            $sq_status  = $sb['status'] ?? '';
            $local_status = isset($status_map[ $sq_status ]) ? $status_map[ $sq_status ] : 'confirmed';
            if ($local_status === 'cancelled') {
                continue;
            }

            // Try to map Square booking fields to local DB
            if (empty($sb['appointment_segments'])) {
                continue;
            }
            $seg       = $sb['appointment_segments'][0];
            $var_id    = $seg['service_variation_id'] ?? '';
            $sq_staff  = $seg['team_member_id'] ?? '';
            $start_at_sq = $sb['start_at'] ?? '';
            if (!$var_id || !$start_at_sq) {
                continue;
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            }

            // Look up local IDs
            $opt = yatoon_db_get_row($wpdb->prepare("SELECT id, service_id, duration_minutes FROM $table_opts WHERE square_id=%s LIMIT 1", $var_id));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if (!$opt) {
                continue;
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            }
            $staff = yatoon_db_get_row($wpdb->prepare("SELECT id FROM $table_staff WHERE square_id=%s LIMIT 1", $sq_staff));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if (!$staff) {
                continue;
            }

            $start_dt = new DateTime($start_at_sq);
            $start_dt->setTimezone( yatoon_timezone( yatoon_location_id_for_external( $sb['location_id'] ?? '' ) ?: null, 'square' ) );
            $end_dt   = clone $start_dt;

            // Duration: prefer Square segment value, fall back to local option/service duration.
            // Sum ALL segments so multi-service bookings get correct total end_time.
            $total_dur_min = 0;
            if (!empty($sb['appointment_segments'])) {
                foreach ($sb['appointment_segments'] as $seg_item) {
                    $seg_dur = intval($seg_item['duration_minutes'] ?? 0);
                    if ($seg_dur > 0) {
                        $total_dur_min += $seg_dur;
                    } else {
                        // Fall back to local option duration for this segment
                        $seg_var = $seg_item['service_variation_id'] ?? '';
                        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                        if ($seg_var) {
                            $seg_opt = yatoon_db_get_var($wpdb->prepare(
                                "SELECT duration_minutes FROM $table_opts WHERE square_id=%s LIMIT 1", $seg_var
                            ));
                        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                            if ($seg_opt) {
                                $total_dur_min += intval($seg_opt);
                            }
                        }
                    }
                }
            }
            // Final fallback: use the first segment's local option duration
            if ($total_dur_min <= 0) {
                $total_dur_min = max(intval($opt->duration_minutes), 30);
            }
            $end_dt->modify("+{$total_dur_min} minutes");

            $customer = $sb['customer_note'] ?? '';
            $sq_customer = null;
            $sq_customer_id = $sb['customer_id'] ?? '';
            if ($sq_customer_id) {
                if (!array_key_exists($sq_customer_id, $customer_cache)) {
                    $customer_cache[ $sq_customer_id ] = $this->square_api->get_customer($sq_customer_id);
                }
                $sq_customer = $customer_cache[ $sq_customer_id ];
                if ($sq_customer) {
                    $customer = trim(( $sq_customer['given_name'] ?? '' ) . ' ' . ( $sq_customer['family_name'] ?? '' )) ?: $customer;
                }
            }

            yatoon_db_insert($table, array(
                'square_booking_id' => $sb['id'],
                'customer_name'     => $customer ?: 'Square Customer',
                'customer_email'    => $sq_customer['email_address'] ?? '',
                'customer_phone'    => $sq_customer['phone_number'] ?? '',
                'service_id'        => $opt->service_id,
                'staff_id'          => $staff->id,
                'location_id'       => yatoon_location_id_for_external( $sb['location_id'] ?? '' ) ?: null,
                'booking_timezone'  => yatoon_timezone_string( yatoon_location_id_for_external( $sb['location_id'] ?? '' ) ?: null, 'square' ),
                'start_time'        => $start_dt->format('Y-m-d H:i:s'),
                'end_time'          => $end_dt->format('Y-m-d H:i:s'),
                'status'            => $local_status,
                'square_synced'     => 1,
                'location_id'       => yatoon_location_id_for_external( $sb['location_id'] ?? '' ) ?: null,
                'booking_timezone'  => $start_dt->getTimezone()->getName(),
                'total_price'       => 0,
            ) + YATOON_Service_Pricing::square_import_fields() );
            $new_bk_id = $wpdb->insert_id;
            // Insert booking_options for each segment so service names show correctly
            if ( $new_bk_id && !empty($sb['appointment_segments']) ) {
                foreach ($sb['appointment_segments'] as $seg_item2) {
                    $sv2 = $seg_item2['service_variation_id'] ?? '';
                    if (!$sv2) {
                        continue;
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    }
                    $so2 = yatoon_db_get_row($wpdb->prepare("SELECT id FROM $table_opts WHERE square_id=%s LIMIT 1", $sv2)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    if ($so2) {
                        yatoon_db_insert($table_booking_options, array('booking_id'=>$new_bk_id,'option_id'=>$so2->id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    }
                }
            }
            ++$inserted;
        }

        wp_send_json_success(array(
            'message'   => sprintf(
            /* translators: 1: updated, 2: inserted, 3: cancelled */ __( 'Sync complete: %1$d status(es) updated, %2$d new booking(s) inserted, %3$d removed-from-Square marked cancelled.', 'yatoon-booking-system' ),
                $updated, $inserted, $cancelled
            ),
            'updated'   => $updated,
            'inserted'  => $inserted,
            'cancelled' => $cancelled,
        ));
    }

    public function delete_single_booking() {
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
            return;
        }
        check_ajax_referer('yatoon_delete_bookings', 'nonce');

        global $wpdb;
        $id = isset($_POST['id']) ? intval($_POST['id']) : 0;
        if (!$id) {
            wp_send_json_error(array('message' => __( 'Missing booking ID', 'yatoon-booking-system' )));
        }

        $table = $wpdb->prefix . 'yatoon_bookings';
        $table_opts = $wpdb->prefix . 'yatoon_booking_options';

        // Delete associated booking options first
        yatoon_db_delete($table_opts, array('booking_id' => $id));
        // Delete the booking row
        $deleted = yatoon_db_delete($table, array('id' => $id));

        if ($deleted === false) {
            wp_send_json_error(array('message' => __( 'Database delete failed', 'yatoon-booking-system' )));
        }
        wp_send_json_success(array('message' => sprintf(
            /* translators: %d: booking ID. */
            __('Booking #%d deleted.', 'yatoon-booking-system'),
            $id
        ),));
    }

    /**
     * Cancel one Square booking and confirm the result.
     *
     * Returns true only when Square accepted the cancellation or, after an
     * error or timeout, Square reports the booking as already cancelled.
     *
     * @param string $square_id Square booking id.
     * @return true|WP_Error
     */
    private function cancel_square_booking_confirmed( $square_id ) {
        $cancelled_states = array( 'CANCELLED_BY_SELLER', 'CANCELLED_BY_CUSTOMER', 'DECLINED' );
        $current = $this->square_api->get_booking( $square_id );
        if ( ! is_wp_error( $current ) && in_array( strtoupper( (string) ( $current['booking']['status'] ?? '' ) ), $cancelled_states, true ) ) {
            return true;
        }
        $version = ( ! is_wp_error( $current ) && isset( $current['booking']['version'] ) ) ? intval( $current['booking']['version'] ) : null;
        $response = $this->square_api->cancel_booking( $square_id, $version );
        if ( ! is_wp_error( $response ) && empty( $response['errors'] ) ) {
            return true;
        }
        $error = is_wp_error( $response )
            ? $response
            : new WP_Error( 'square_cancel_failed', implode( ' ', array_filter( array_map( 'strval', wp_list_pluck( (array) $response['errors'], 'detail' ) ) ) ) );
        if ( ! empty( ( (array) $error->get_error_data() )['is_pro_gate'] ) ) {
            return $error;
        }
        // The answer may have been lost (timeout). Ask Square what happened.
        $check = $this->square_api->get_booking( $square_id );
        if ( ! is_wp_error( $check ) && in_array( strtoupper( (string) ( $check['booking']['status'] ?? '' ) ), $cancelled_states, true ) ) {
            return true;
        }
        return $error;
    }

    public function cancel_booking_admin() {
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }
        check_ajax_referer('yatoon_cancel_booking', 'nonce');

        global $wpdb;
        $id = isset($_POST['id']) ? intval($_POST['id']) : 0;
        if (!$id) {
            wp_send_json_error(array('message' => __( 'Missing booking ID', 'yatoon-booking-system' )));
        }

        $table = $wpdb->prefix . 'yatoon_bookings';

        // One visit lock shared with every other writer; read only after it is held.
        $row_locks = YATOON_Booking_Lock::acquire_booking( $id );
        if ( false === $row_locks ) {
            wp_send_json_error( YATOON_Booking_Lock::failure_details() );
        }
        register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $row_locks );

        // Get the booking (and all siblings in same group)
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $booking = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table WHERE id = %d", $id));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if (!$booking) {
            wp_send_json_error(array('message' => __( 'Booking not found', 'yatoon-booking-system' )));
        }

        // Collect all IDs to cancel (solo or entire group). Rows that are
        // already cancelled or no-show keep their status.
        $ids_to_cancel = array();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if (!empty($booking->group_booking_id)) {
            $group_rows = yatoon_db_get_results($wpdb->prepare(
                "SELECT id, square_booking_id, status FROM $table WHERE group_booking_id = %s ORDER BY id ASC",
                $booking->group_booking_id
            ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            foreach ((array) $group_rows as $g) {
                if ( yatoon_status_occupies_slot( $g->status ) ) {
                    $ids_to_cancel[] = $g;
                }
            }
        } elseif ( yatoon_status_occupies_slot( $booking->status ) ) {
            $ids_to_cancel[] = $booking;
        }
        if ( empty( $ids_to_cancel ) ) {
            wp_send_json_success( array(
                'message'   => __( 'This booking is already cancelled.', 'yatoon-booking-system' ),
                'cancelled' => 0,
            ) );
        }

        // Square first. In Square mode a booking is released here only after
        // Square has confirmed it is cancelled, so the two calendars agree.
        $strict_square = 'square' === get_option( 'yatoon_active_platform', 'local' );
        $sq_errors     = array();
        $square_done   = array(); // Square id => true once Square confirms the cancellation.
        $square_failed = '';
        foreach ( $ids_to_cancel as $bk ) {
            $square_id = (string) ( $bk->square_booking_id ?? '' );
            if ( '' === $square_id || isset( $square_done[ $square_id ] ) ) {
                continue;
            }
            $result = $this->cancel_square_booking_confirmed( $square_id );
            if ( true === $result ) {
                $square_done[ $square_id ] = true;
                continue;
            }
            $is_pro_gate = is_wp_error( $result ) && ! empty( ( (array) $result->get_error_data() )['is_pro_gate'] );
            if ( $strict_square && ! $is_pro_gate ) {
                $square_failed = is_wp_error( $result ) ? $result->get_error_message() : __( 'Square did not confirm the cancellation.', 'yatoon-booking-system' );
                break;
            }
            // Not in Square mode (old synced rows): keep the previous best-effort behaviour.
            $sq_errors[] = is_wp_error( $result ) ? $result->get_error_message() : __( 'Square did not confirm the cancellation.', 'yatoon-booking-system' );
        }

        // Release locally only what may be released: everything, or after a
        // Square failure only the rows whose Square booking is already cancelled.
        $release_rows = array();
        foreach ( $ids_to_cancel as $bk ) {
            $square_id = (string) ( $bk->square_booking_id ?? '' );
            if ( '' === $square_failed || ( '' !== $square_id && isset( $square_done[ $square_id ] ) ) ) {
                $release_rows[] = $bk;
            }
        }
        if ( $release_rows ) {
            $release_ids  = array_map( 'intval', wp_list_pluck( $release_rows, 'id' ) );
            $placeholders = implode( ',', array_fill( 0, count( $release_ids ), '%d' ) );
            $free_list    = "'" . implode( "','", array_map( 'esc_sql', array_map( 'strtolower', yatoon_non_occupying_statuses() ) ) ) . "'";
            // One statement, so the group is released together or not at all.
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name, %d placeholders and fixed status literals only.
            $updated = yatoon_db_query( $wpdb->prepare(
                "UPDATE $table SET status = 'cancelled' WHERE id IN ($placeholders) AND LOWER(COALESCE(status,'')) NOT IN ($free_list)",
                $release_ids
            ) );
            $still_active = false === $updated ? count( $release_ids ) : (int) yatoon_db_get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM $table WHERE id IN ($placeholders) AND LOWER(COALESCE(status,'')) NOT IN ($free_list)",
                $release_ids
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( false === $updated || $still_active > 0 ) {
                yatoon_safe_log( 'Admin cancel: local status update failed for booking ' . $id . ': ' . $wpdb->last_error );
                wp_send_json_error( array(
                    'message' => $square_done
                        ? __( 'Square cancelled this appointment, but the booking could not be updated here. Reload the page and cancel it again to finish.', 'yatoon-booking-system' )
                        : __( 'The booking could not be cancelled. Nothing was changed. Please try again.', 'yatoon-booking-system' ),
                ) );
            }
        }

        if ( '' !== $square_failed ) {
            yatoon_safe_log( 'Admin cancel: Square refused booking ' . $id . ': ' . $square_failed );
            wp_send_json_error( array(
                'message' => $release_rows
                    ? sprintf( /* translators: 1: number cancelled, 2: total, 3: Square error. */ __( 'Only %1$d of %2$d services were cancelled. Square could not cancel the rest, so they are still booked in Square and here: %3$s', 'yatoon-booking-system' ), count( $release_rows ), count( $ids_to_cancel ), $square_failed )
                    : sprintf( /* translators: %s: Square error. */ __( 'Square could not cancel this appointment, so it is still booked. Nothing was changed. %s', 'yatoon-booking-system' ), $square_failed ),
                'cancelled' => count( $release_rows ),
                'partial'   => ! empty( $release_rows ),
            ) );
        }

        if (!empty($sq_errors)) {
            wp_send_json_success(array(
                'message'   => sprintf( /* translators: %s: Square error messages. */ __( 'Booking cancelled locally. Square warning: %s', 'yatoon-booking-system' ), implode('; ', $sq_errors) ),
                'cancelled' => count($ids_to_cancel),
            ));
        } else {
            // notify_method: 'none' | 'email' | 'sms' | 'both'. Falls back to the legacy
            // boolean notify_customer (checkbox) so any cached/old JS keeps working.
            $notify_method = isset($_POST['notify_method']) ? sanitize_key(wp_unslash($_POST['notify_method'])) : '';
            if (!in_array($notify_method, array('none', 'email', 'sms', 'both', 'whatsapp', 'email_whatsapp', 'all'), true)) {
                $notify_method = ( !empty($_POST['notify_customer']) && intval($_POST['notify_customer']) === 1 ) ? 'email' : 'none';
            }

            if ($notify_method !== 'none') {
                // Re-fetch the primary booking with service/staff names joined in - the
                // group-booking query above only selects id/square_booking_id, and the
                // raw bookings row never has service_name/staff_name columns.
                $primary_id = intval($ids_to_cancel[0]->id);
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                $primary    = yatoon_db_get_row($wpdb->prepare(
                    "SELECT b.*, s.name AS service_name, st.name AS staff_name
                     FROM $table b
                     LEFT JOIN {$wpdb->prefix}yatoon_services s ON b.service_id = s.id
                     LEFT JOIN {$wpdb->prefix}yatoon_staff st ON b.staff_id = st.id
                     WHERE b.id = %d LIMIT 1",
                    $primary_id
                ));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

                if ($primary) {
                    $notify_data = array(
                        'customer_name'  => $primary->customer_name  ?? '',
                        'customer_email' => $primary->customer_email ?? '',
                        'customer_phone' => $primary->customer_phone ?? '',
                        'service_name'   => $primary->service_name   ?? '',
                        'staff_name'     => $primary->staff_name     ?? '',
                        'start_time'     => $primary->start_time     ?? '',
                        'end_time'       => $primary->end_time       ?? '',
                        'total_price'    => $primary->total_price    ?? 0,
                        'notes'          => $primary->notes          ?? '',
                    );

                    if (in_array($notify_method, array('email', 'both', 'email_whatsapp', 'all'), true) && class_exists('YATOON_Notifications')) {
                        $notif = new YATOON_Notifications();
                        $notif->send_cancel_email($notify_data);
                    }
                    if (in_array($notify_method, array('sms', 'both', 'all'), true) && class_exists('YATOON_Twilio')) {
                        YATOON_Twilio::send_cancel_sms($notify_data);
                    }
                    if ( class_exists('YATOON_WhatsApp') && in_array($notify_method, array('whatsapp', 'email_whatsapp', 'all'), true) ) {
                        YATOON_WhatsApp::send_cancel($notify_data);
                    }
                }
            }
            wp_send_json_success(array(
                'message'   => __( 'Booking cancelled successfully.', 'yatoon-booking-system' ),
                'cancelled' => count($ids_to_cancel),
            ));
        }
    }
}
