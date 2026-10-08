<?php
/**
 * Creating, editing, cancelling and checking out bookings from the portal.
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

trait YATOON_Staff_Bookings {

    private static function get_booking_payment_url( $booking ) {
        $pay_url = get_option( 'yatoon_square_checkout_url', '' );
        if ( ! $pay_url ) {
            $pay_url = get_option( 'yatoon_payment_request_url', '' );
        }
        if ( ! $pay_url && ! empty( $booking->manage_token ) && class_exists( 'Yatoon_Manage_Booking' ) ) {
            $pay_url = Yatoon_Manage_Booking::get_manage_url( $booking->manage_token );
        }
        return $pay_url;
    }

    public static function ajax_checkout() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $staff_id    = absint( $_POST['staff_id'] ?? 0 );
        $booking_id  = absint( $_POST['booking_id'] ?? 0 );
        $checkout_op = sanitize_key( wp_unslash( $_POST['checkout_op'] ?? '' ) );
        $channel     = sanitize_key( wp_unslash( $_POST['channel'] ?? 'email' ) );

        if ( ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Staff session expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }
        if ( ! $staff_id || ! $booking_id || ! self::staff_has_permission( $staff_id, 'checkout' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to checkout appointments.', 'yatoon-booking-system' ) ) );
        }
        if ( ! self::staff_can_manage_booking( $staff_id, $booking_id, 'checkout' ) ) {
            wp_send_json_error( array( 'message' => __( 'You cannot checkout this appointment.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $booking = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT b.*, s.name AS service_name, st.name AS staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON b.service_id = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st ON b.staff_id = st.id
             WHERE b.id = %d LIMIT 1",
            $booking_id
        ) );
        if ( ! $booking ) {
            wp_send_json_error( array( 'message' => __( 'Booking not found.', 'yatoon-booking-system' ) ) );
        }

        $payment_labels = array(
            'mark_cash'               => array( 'status' => 'paid_square_pos', 'note' => 'Paid in person - cash/manual checkout' ),
            'mark_square_pos'         => array( 'status' => 'paid_square_pos', 'note' => 'Paid in Square POS / Tap to Pay' ),
            'mark_deposit'            => array( 'status' => 'deposit_paid', 'note' => 'Deposit paid' ),
            'mark_waived'             => array( 'status' => 'waived', 'note' => 'Payment waived' ),
            'mark_unpaid'             => array( 'status' => 'unpaid', 'note' => 'Marked unpaid' ),
            'mark_no_show_fee_square' => array( 'status' => 'no_show_fee_charged', 'note' => 'No-show fee charged in Square' ),
            'waive_no_show_fee'       => array( 'status' => 'no_show_fee_waived', 'note' => 'No-show fee waived' ),
        );

        if ( isset( $payment_labels[ $checkout_op ] ) ) {
            $entry = $payment_labels[ $checkout_op ];
            $note  = trim( ( $booking->payment_note ? $booking->payment_note . "\n" : '' ) . $entry['note'] . ' by Staff Portal ' . current_time( 'mysql' ) );

            // If this booking is part of a multi-service visit (shared
            // group_booking_id), apply the same payment status to every
            // service in the group, not just the one row the staff tapped.
            $ids_to_update = array( $booking_id );
            if ( ! empty( $booking->group_booking_id ) ) {
                $sibling_ids = yatoon_db_get_col( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE group_booking_id = %s",
                    $booking->group_booking_id
                ) );
                if ( $sibling_ids ) {
                    $ids_to_update = array_map( 'intval', $sibling_ids );
                }
            }

            sort( $ids_to_update, SORT_NUMERIC );
            $locks = array();
            $release_locks = static function() use ( &$locks ) {
                foreach ( $locks as $lock ) { YATOON_Booking_Lock::release( $lock ); }
                $locks = array();
            };
            register_shutdown_function( $release_locks );
            foreach ( $ids_to_update as $id_to_update ) {
                if ( ! self::staff_can_manage_booking( $staff_id, $id_to_update, 'checkout' ) ) {
                    $release_locks();
                    wp_send_json_error( array( 'message' => __( 'A manager must checkout this visit because it includes another employee’s appointment.', 'yatoon-booking-system' ) ) );
                }
                $lock = YATOON_Booking_Lock::acquire_booking( $id_to_update );
                if ( ! $lock ) {
                    $release_locks();
                    wp_send_json_error( array( 'message' => __( 'This visit is being updated. Refresh and try again.', 'yatoon-booking-system' ) ) );
                }
                $locks[] = $lock;
            }
            if ( false === yatoon_db_query( 'START TRANSACTION' ) ) {
                $release_locks();
                wp_send_json_error( array( 'message' => __( 'Payment status could not be saved.', 'yatoon-booking-system' ) ) );
            }
            $changed = false;
            $failed = false;
            foreach ( $ids_to_update as $id_to_update ) {
                $current = yatoon_db_get_row( $wpdb->prepare( "SELECT payment_status,payment_note FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d", $id_to_update ) );
                if ( ! $current ) { $failed = true; break; }
                if ( $current->payment_status === $entry['status'] ) { continue; }
                $expected = isset( $_POST['expected_payment_status'] ) && is_scalar( $_POST['expected_payment_status'] ) ? sanitize_key( wp_unslash( $_POST['expected_payment_status'] ) ) : '';
                if ( $id_to_update === $booking_id && $expected && $expected !== $current->payment_status ) { $failed = true; break; }
                $saved = yatoon_db_update(
                    $wpdb->prefix . 'yatoon_bookings',
                    array(
                        'payment_status' => $entry['status'],
                        'payment_note' => trim( ( $current->payment_note ? $current->payment_note . "\n" : '' ) . $entry['note'] . ' by Staff Portal ' . current_time( 'mysql' ) ),
                        'payment_updated_at' => current_time( 'mysql' ),
                        'updated_at' => current_time( 'mysql' ),
                    ),
                    array( 'id' => $id_to_update, 'payment_status' => $current->payment_status ),
                    array( '%s', '%s', '%s', '%s' ), array( '%d', '%s' )
                );
                if ( 1 !== $saved ) { $failed = true; break; }
                $changed = true;
            }
            if ( $failed || false === yatoon_db_query( 'COMMIT' ) ) {
                yatoon_db_query( 'ROLLBACK' );
                $release_locks();
                wp_send_json_error( array( 'message' => __( 'Payment status could not be saved. Refresh this visit before trying again.', 'yatoon-booking-system' ) ) );
            }
            if ( $changed ) { do_action( 'yatoon_payment_status_changed', $booking_id, $entry['status'], $booking ); }
            $release_locks();
            wp_send_json_success( array(
                'message' => __( 'Payment status updated.', 'yatoon-booking-system' ),
                'payment_status' => $entry['status'],
                'pay_url' => self::get_booking_payment_url( $booking ),
                'square_checkout_url' => get_option( 'yatoon_square_checkout_url', '' ),
                'square_app_url' => get_option( 'yatoon_square_app_url', '' ),
            ) );
        }

        if ( $checkout_op !== 'send_request' ) {
            wp_send_json_error( array( 'message' => __( 'Invalid checkout action.', 'yatoon-booking-system' ) ) );
        }

        $pay_url = self::get_booking_payment_url( $booking );
        $business = get_option( 'yatoon_business_name', get_bloginfo( 'name' ) );
        $source_key = ! empty( $booking->group_booking_id ) ? 'group:' . $booking->group_booking_id : 'booking:' . $booking->id;
        $currency = strtoupper( sanitize_key( get_option( 'yatoon_currency', 'USD' ) ) );
        $balance = max( 0, (float) $booking->total_price - ( ! empty( $booking->deposit_paid ) ? (float) $booking->deposit_amount : 0 ) );
        $ledger = null;
        if ( yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'yatoon_orders' ) ) ) ) {
            $ledger = yatoon_db_get_row( $wpdb->prepare( "SELECT balance_due,currency FROM {$wpdb->prefix}yatoon_orders WHERE source_key=%s LIMIT 1", $source_key ) );
        }
        if ( $ledger ) { $balance = max( 0, (float) $ledger->balance_due ); $currency = strtoupper( sanitize_key( $ledger->currency ) ); }
        elseif ( ! empty( $booking->group_booking_id ) ) {
            $balance = (float) yatoon_db_get_var( $wpdb->prepare( "SELECT SUM(CASE WHEN payment_status IN ('paid','paid_square_pos','waived','paid_gift_card') THEN 0 ELSE GREATEST(0,total_price-CASE WHEN deposit_paid=1 THEN deposit_amount ELSE 0 END) END) FROM {$wpdb->prefix}yatoon_bookings WHERE group_booking_id=%s", $booking->group_booking_id ) );
        }
        if ( in_array( $booking->payment_status, array( 'paid', 'paid_square_pos', 'waived', 'paid_gift_card' ), true ) ) { $balance = 0; }
        if ( $balance <= 0 ) { wp_send_json_error( array( 'message' => __( 'This appointment has no outstanding balance.', 'yatoon-booking-system' ) ) ); }
        $amount = $currency . ' ' . number_format_i18n( $balance, 2 );
        $message = sprintf(
            __( 'Hi %1$s, this is %2$s. Your appointment balance is %3$s for %4$s. %5$s', 'yatoon-booking-system' ),
            $booking->customer_name ?: __( 'there', 'yatoon-booking-system' ),
            $business,
            $amount,
            $booking->service_name ?: __( 'your appointment', 'yatoon-booking-system' ),
            $pay_url ? sprintf( __( 'Pay here: %s', 'yatoon-booking-system' ), $pay_url ) : __( 'Please contact us to complete payment.', 'yatoon-booking-system' )
        );

        if ( $channel === 'whatsapp' ) {
            if ( empty( $booking->customer_phone ) ) {
                wp_send_json_error( array( 'message' => __( 'Customer phone not found.', 'yatoon-booking-system' ) ) );
            }
            $link = self::whatsapp_link_for( $booking->customer_phone, $message );
            wp_send_json_success( array( 'message' => __( 'Open WhatsApp to send payment request.', 'yatoon-booking-system' ), 'whatsapp_url' => $link ) );
        }

        if ( $channel === 'sms' ) {
            if ( empty( $booking->customer_phone ) ) {
                wp_send_json_error( array( 'message' => __( 'Customer phone not found.', 'yatoon-booking-system' ) ) );
            }
            if ( ! class_exists( 'YATOON_Twilio' ) || ! YATOON_Twilio::is_enabled() ) {
                wp_send_json_error( array( 'message' => __( 'SMS requires Twilio to be configured in Settings -> SMS.', 'yatoon-booking-system' ) ) );
            }
            if ( ! YATOON_Twilio::send( $booking->customer_phone, $message ) ) {
                wp_send_json_error( array( 'message' => __( 'SMS failed. Check Twilio logs.', 'yatoon-booking-system' ) ) );
            }
        } else {
            if ( empty( $booking->customer_email ) ) {
                wp_send_json_error( array( 'message' => __( 'Customer email not found.', 'yatoon-booking-system' ) ) );
            }
            $subject = sprintf( 'Payment request from %s', $business );
            $body = nl2br( esc_html( $message ) );
            if ( ! wp_mail( $booking->customer_email, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) ) ) {
                wp_send_json_error( array( 'message' => __( 'Email failed.', 'yatoon-booking-system' ) ) );
            }
        }

        yatoon_db_update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prefix . 'yatoon_bookings',
            array(
                'payment_note'       => trim( ( $booking->payment_note ? $booking->payment_note . "\n" : '' ) . 'Payment request sent by Staff Portal via ' . $channel . ' ' . current_time( 'mysql' ) ),
                'payment_updated_at' => current_time( 'mysql' ),
            ),
            array( 'id' => $booking_id ),
            array( '%s', '%s' ),
            array( '%d' )
        );

        wp_send_json_success( array(
            'message' => strtoupper( $channel ) . ' payment request sent.',
            'pay_url' => $pay_url,
            'square_checkout_url' => get_option( 'yatoon_square_checkout_url', '' ),
            'square_app_url' => get_option( 'yatoon_square_app_url', '' ),
        ) );
    }

    private static function staff_can_manage_booking( $actor_staff_id, $booking_id, $permission ) {
        if ( ! self::staff_has_permission( $actor_staff_id, $permission ) ) {
            return false;
        }
        if ( self::staff_has_permission( $actor_staff_id, 'view_all_schedules' ) ) {
            return true;
        }
        global $wpdb;
        $owner = (int) yatoon_db_get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT staff_id FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d LIMIT 1",
            $booking_id
        ) );
        return $owner === (int) $actor_staff_id;
    }

    private static function has_conflict( $staff_id, $start, $end, $exclude_booking_id = 0, $service_id = 0 ) {
        global $wpdb;
        if ( $service_id ) {
            $tz = yatoon_timezone();
            return (bool) YATOON_Business_Hours::staff_has_buffered_conflict( $staff_id, $service_id, new DateTime( $start, $tz ), new DateTime( $end, $tz ), $exclude_booking_id );
        }
        $sql = "SELECT id FROM {$wpdb->prefix}yatoon_bookings
                WHERE staff_id = %d
                  AND status NOT IN ('cancelled','cancelled_by_customer','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','DECLINED')
                  AND start_time < %s
                  AND end_time > %s";
        $args = array( $staff_id, $end, $start );
        if ( $exclude_booking_id ) {
            $related_ids = yatoon_db_get_col( $wpdb->prepare(
                "SELECT sibling.id FROM {$wpdb->prefix}yatoon_bookings current
                 INNER JOIN {$wpdb->prefix}yatoon_bookings sibling ON sibling.id=current.id
                    OR (current.square_booking_id!='' AND sibling.square_booking_id=current.square_booking_id)
                    OR (current.group_booking_id!='' AND sibling.group_booking_id=current.group_booking_id)
                 WHERE current.id=%d", $exclude_booking_id
            ) );
            $related_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $related_ids ) ) ) );
            if ( !$related_ids ) { $related_ids = array( $exclude_booking_id );
            }
            $sql .= ' AND id NOT IN (' . implode( ',', array_fill( 0, count( $related_ids ), '%d' ) ) . ')';
            $args = array_merge( $args, $related_ids );
        }
        $sql .= ' LIMIT 1';
        return (bool) yatoon_db_get_var( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- SQL uses fixed clauses and prepared arguments.
    }

    private static function get_square_customer_id( $name, $email, $phone ) {
        if ( ! class_exists( 'YATOON_Square_API' ) ) {
            return '';
        }

        $square = new YATOON_Square_API();
        $found  = $square->search_customers( $email, $phone );
        if ( ! is_wp_error( $found ) && ! empty( $found['customers'][0]['id'] ) ) {
            return $found['customers'][0]['id'];
        }

        $name_parts = explode( ' ', trim( $name ), 2 );
        $phone_digits = preg_replace( '/[^0-9]/', '', $phone );
        $formatted_phone = $phone_digits ? ( strlen( $phone_digits ) === 10 ? '+1' . $phone_digits : '+' . $phone_digits ) : '';
        $created = $square->create_customer( array(
            'given_name'  => $name_parts[0] ?? $name,
            'family_name' => $name_parts[1] ?? '',
            'email'       => $email,
            'phone'       => $formatted_phone,
        ) );

        return ( ! is_wp_error( $created ) && ! empty( $created['customer']['id'] ) ) ? $created['customer']['id'] : '';
    }

    private static function square_booking_payload( $service, $staff_id, $start_dt, $name, $email, $phone, $notes, $option_ids = array(), $total_duration = 0 ) {
        if ( ! class_exists( 'YATOON_Square_API' ) ) {
            return new WP_Error( 'square_missing', __( 'Square API is not available.', 'yatoon-booking-system' ) );
        }

        global $wpdb;
        $staff = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT * FROM {$wpdb->prefix}yatoon_staff WHERE id = %d LIMIT 1",
            $staff_id
        ) );
        if ( ! $staff || empty( $staff->square_id ) || empty( $service->square_id ) ) {
            return new WP_Error( 'square_mapping_missing', __( 'This service or staff member is not mapped to Square.', 'yatoon-booking-system' ) );
        }

        $square = new YATOON_Square_API();
        $selected_options = array();
        if ( $option_ids ) {
            $ids = implode( ',', array_map( 'absint', $option_ids ) );
            $selected_options = yatoon_db_get_results(
                "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id = " . absint( $service->id ) . " AND id IN ({$ids}) ORDER BY CASE WHEN group_name = 'Add-on' THEN 1 ELSE 0 END, sort_order ASC, id ASC"
            );
        }
        $main = null;
        $addons = array();
        foreach ( $selected_options as $selected_option ) {
            if ( (string) $selected_option->group_name === 'Add-on' ) { $addons[] = $selected_option;
            } elseif ( !$main ) { $main = $selected_option;
            }
        }
        $main_square_id = $main && $main->square_id ? $main->square_id : $service->square_id;
        $main_version   = $main && !empty( $main->square_version ) ? intval( $main->square_version ) : intval( $service->square_version ?? 0 );
        if ( !$main_version ) {
            $cat = $square->get_catalog_object( $main_square_id );
            if ( !is_wp_error( $cat ) && isset( $cat['object']['version'] ) ) { $main_version = intval( $cat['object']['version'] );
            }
        }
        if ( !$main_square_id || !$main_version ) { return new WP_Error( 'square_version_missing', __( 'Could not read the selected Square service version.', 'yatoon-booking-system' ) );
        }

        $addon_duration = array_sum( array_map( function ( $addon ) {
 return max( 0, intval( $addon->duration_minutes ) );
}, $addons ) );
        $effective_total = $total_duration > 0 ? intval( $total_duration ) : max( 5, intval( $main ? $main->duration_minutes : $service->duration_minutes ) + $addon_duration );
        if ( $effective_total <= $addon_duration ) { return new WP_Error( 'duration_too_short', __( 'Duration must be longer than the selected add-on time.', 'yatoon-booking-system' ) );
        }

        $segments = array( array(
            'duration_minutes'          => max( 5, $effective_total - $addon_duration ),
            'service_variation_id'      => $main_square_id,
            'service_variation_version' => $main_version,
            'team_member_id'            => $staff->square_id,
        ), );
        foreach ( $addons as $addon ) {
            $segment = $square->booking_addon_segment( $addon, $staff->square_id );
            if ( is_wp_error( $segment ) ) { return $segment; }
            if ( $segment ) { $segments[] = $segment; }
        }

        $customer_id = self::get_square_customer_id( $name, $email, $phone );
        if ( ! $customer_id ) {
            return new WP_Error( 'square_customer_missing', __( 'Could not create or find the Square customer.', 'yatoon-booking-system' ) );
        }

        return array(
            'location_id'          => get_option( 'yatoon_square_location_id' ),
            'customer_id'          => $customer_id,
            'start_at'             => $start_dt->format( 'c' ),
            'customer_note'        => $notes,
            'seller_note'          => 'Staff Portal booking by ' . $name,
            'appointment_segments' => $segments,
        );
    }

    public static function ajax_save_booking() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $actor_staff_id = self::send_staff_auth_error();
        $booking_id     = absint( $_POST['booking_id'] ?? 0 );
        $target_staff   = absint( $_POST['booking_staff_id'] ?? $actor_staff_id );
        $service_id     = absint( $_POST['service_id'] ?? 0 );
        $date           = sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) );
        $time           = sanitize_text_field( wp_unslash( $_POST['time'] ?? '' ) );
        $name           = sanitize_text_field( wp_unslash( $_POST['customer_name'] ?? '' ) );
        $email          = sanitize_email( wp_unslash( $_POST['customer_email'] ?? '' ) );
        $phone          = sanitize_text_field( wp_unslash( $_POST['customer_phone'] ?? '' ) );
        $notes          = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) );
        $custom_duration = isset( $_POST['duration_minutes'] ) ? absint( $_POST['duration_minutes'] ) : 0;
        $option_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) json_decode( wp_unslash( $_POST['option_ids'] ?? '[]' ), true ) ) ) ) );

        if ( $booking_id ) {
            if ( ! self::staff_can_manage_booking( $actor_staff_id, $booking_id, 'edit_booking' ) ) {
                wp_send_json_error( array( 'message' => __( 'You do not have permission to edit this appointment.', 'yatoon-booking-system' ) ) );
            }
        } elseif ( ! self::staff_has_permission( $actor_staff_id, 'create_booking' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to add appointments.', 'yatoon-booking-system' ) ) );
        }
        if ( ! self::staff_has_permission( $actor_staff_id, 'view_all_schedules' ) ) {
            $target_staff = $actor_staff_id;
        }
        if ( ! $target_staff || ! $service_id || ! $date || ! $time || ! $name || ! $phone ) {
            wp_send_json_error( array( 'message' => __( 'Name, phone, service, staff, date, and time are required.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        if ( $booking_id ) {
            $identity_lock = YATOON_Booking_Lock::acquire_booking( $booking_id );
            if ( false === $identity_lock ) { wp_send_json_error( YATOON_Booking_Lock::failure_details() ); }
            register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $identity_lock );
        }
        $transaction_check = YATOON_Reliability::transactional( array( $wpdb->prefix . 'yatoon_bookings', $wpdb->prefix . 'yatoon_booking_options' ) );
        if ( is_wp_error( $transaction_check ) ) { wp_send_json_error( array( 'message' => $transaction_check->get_error_message() ) ); }
        $service = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_services WHERE id = %d AND is_active = 1", $service_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ( ! $service ) {
            wp_send_json_error( array( 'message' => __( 'Service not found.', 'yatoon-booking-system' ) ) );
        }
        $duration = max( 5, (int) $service->duration_minutes );
        if ( $custom_duration > 0 ) {
            $duration = min( 600, max( 5, $custom_duration ) ); // clamp to 5 min - 10 hours
        }
        $tz       = yatoon_timezone();
        try {
            $start_dt = new DateTime( $date . ' ' . $time, $tz );
        } catch ( Exception $e ) {
            wp_send_json_error( array( 'message' => __( 'Invalid date or time.', 'yatoon-booking-system' ) ) );
        }
        $end_dt = clone $start_dt;
        $end_dt->modify( '+' . $duration . ' minutes' );
        $start = $start_dt->format( 'Y-m-d H:i:s' );
        $end   = $end_dt->format( 'Y-m-d H:i:s' );
        $data = array(
            'customer_name'  => $name,
            'customer_email' => $email,
            'customer_phone' => $phone,
            'service_id'     => $service_id,
            'staff_id'       => $target_staff,
            'start_time'     => $start,
            'end_time'       => $end,
            'notes'          => $notes,
            'booking_timezone' => $tz->getName(),
            'total_price'    => (float) $service->price,
            'updated_at'     => current_time( 'mysql' ),
        );
        $platform          = sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) );
        $square_booking_id = '';
        if ( $platform === 'square' ) {
            $request_reference = sanitize_text_field( wp_unslash( $_POST['client_reference'] ?? '' ) );
            if ( ! preg_match( '/^[A-Za-z0-9-]{8,64}$/D', $request_reference ) ) {
                $reference_data = $data; unset( $reference_data['updated_at'] );
                $request_reference = hash( 'sha256', wp_json_encode( array( $reference_data, $option_ids, $booking_id ) ) );
            }
            $intent = YATOON_Remote_Bookings::begin( $actor_staff_id . '|' . $request_reference, $data, $option_ids, $booking_id );
            if ( is_wp_error( $intent ) ) { wp_send_json_error( array( 'message' => $intent->get_error_message() ) ); }
            if ( 'complete' === $intent['phase'] ) { wp_send_json_success( array( 'message' => __( 'Appointment saved.', 'yatoon-booking-system' ), 'booking_id' => $intent['booking_id'] ) ); }
        $booking_locks = YATOON_Booking_Lock::acquire( $start_dt, $end_dt );
        if ( false === $booking_locks ) {
            wp_send_json_error( YATOON_Booking_Lock::failure_details() );
        }
        register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $booking_locks );
        if ( self::has_conflict( $target_staff, $start, $end, $booking_id, $service_id ) ) {
            wp_send_json_error( array( 'message' => __( 'This staff member already has an appointment at that time.', 'yatoon-booking-system' ) ) );
        }

        self::upsert_client( $name, $email, $phone );

            // The durable intent supplies a short hold while Square is contacted.
            YATOON_Booking_Lock::release( $booking_locks ); $booking_locks = array();
            if ( 'accepted' === $intent['phase'] ) {
                $square_booking_id = $intent['remote_id'];
            } else {
            $payload = self::square_booking_payload( $service, $target_staff, $start_dt, $name, $email, $phone, $notes, $option_ids, $duration );
            if ( is_wp_error( $payload ) ) {
                wp_send_json_error( array( 'message' => $payload->get_error_message() ) );
            }
            $square = new YATOON_Square_API();
            if ( $booking_id ) {
                $existing = yatoon_db_get_row( $wpdb->prepare( "SELECT square_booking_id FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d", $booking_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                if ( empty( $existing->square_booking_id ) ) { wp_send_json_error( array( 'message' => __( 'This appointment has no Square binding. Reconcile it before editing in Square mode.', 'yatoon-booking-system' ) ) ); }
                if ( ! empty( $existing->square_booking_id ) ) {
                    $current = $square->get_booking( $existing->square_booking_id );
                    $version = ( ! is_wp_error( $current ) && isset( $current['booking']['version'] ) ) ? intval( $current['booking']['version'] ) : null;
                    // Preserve every other service in a multi-service Square booking.
                    if ( !is_wp_error( $current ) && !empty( $current['booking']['appointment_segments'] ) ) {
                        $current_segments = $current['booking']['appointment_segments'];
                        $current_main_id = yatoon_db_get_var( $wpdb->prepare(
                            "SELECT o.square_id FROM {$wpdb->prefix}yatoon_booking_options bo INNER JOIN {$wpdb->prefix}yatoon_service_options o ON o.id=bo.option_id WHERE bo.booking_id=%d AND (o.group_name IS NULL OR o.group_name != 'Add-on') AND o.square_id!='' ORDER BY bo.id ASC LIMIT 1", $booking_id
                        ) );
                        $start_index = 0;
                        foreach ( $current_segments as $i => $current_segment ) {
                            if ( $current_main_id && (string) ( $current_segment['service_variation_id'] ?? '' ) === (string) $current_main_id ) { $start_index = $i;
break; }
                        }
                        $end_index = count( $current_segments );
                        $next_main_id = yatoon_db_get_var( $wpdb->prepare(
                            "SELECT o.square_id FROM {$wpdb->prefix}yatoon_bookings b INNER JOIN {$wpdb->prefix}yatoon_booking_options bo ON bo.booking_id=b.id INNER JOIN {$wpdb->prefix}yatoon_service_options o ON o.id=bo.option_id WHERE b.square_booking_id=%s AND b.start_time>(SELECT start_time FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d) AND (o.group_name IS NULL OR o.group_name!='Add-on') AND o.square_id!='' ORDER BY b.start_time ASC, bo.id ASC LIMIT 1", $existing->square_booking_id, $booking_id
                        ) );
                        if ( $next_main_id ) { foreach ( $current_segments as $i => $current_segment ) {
                            if ( $i > $start_index && (string) ( $current_segment['service_variation_id'] ?? '' ) === (string) $next_main_id ) { $end_index = $i;
break; }
                        }
                        }
                        array_splice( $current_segments, $start_index, max(1, $end_index - $start_index), $payload['appointment_segments'] );
                        $payload['appointment_segments'] = $current_segments;
                        if ( $start_index > 0 ) { $payload['start_at'] = $current['booking']['start_at'];
                        }
                    }
                    $updated = YATOON_Remote_Bookings::request( $intent, $payload, $existing->square_booking_id, $version );
                    if ( is_wp_error( $updated ) || ! empty( $updated['errors'] ) ) {
                        $msg = is_wp_error( $updated ) ? $updated->get_error_message() : implode( ' ', wp_list_pluck( $updated['errors'], 'detail' ) );
                        wp_send_json_error( array( 'message' => sprintf( __( 'Square update failed: %s', 'yatoon-booking-system' ), $msg ) ) );
                    }
                    $square_booking_id = $existing->square_booking_id;

                }
            } else {
                $created = YATOON_Remote_Bookings::request( $intent, $payload );
                if ( is_wp_error( $created ) || empty( $created['booking']['id'] ) ) {
                    $msg = is_wp_error( $created ) ? $created->get_error_message() : ( ! empty( $created['errors'] ) ? implode( ' ', wp_list_pluck( $created['errors'], 'detail' ) ) : __( 'No Square booking ID returned.', 'yatoon-booking-system' ) );
                    wp_send_json_error( array( 'message' => sprintf( __( 'Square booking failed: %s', 'yatoon-booking-system' ), $msg ) ) );
                }
                $square_booking_id = $created['booking']['id'];
            }
            }
            $booking_locks = YATOON_Booking_Lock::acquire( $start_dt, $end_dt );
            if ( false === $booking_locks ) { wp_send_json_error( YATOON_Booking_Lock::failure_details() ); }
            $saved_id = YATOON_Remote_Bookings::apply( $intent );
            YATOON_Booking_Lock::release( $booking_locks );
            if ( is_wp_error( $saved_id ) ) { wp_send_json_error( array( 'message' => $saved_id->get_error_message(), 'reference' => $intent['reference'] ) ); }
            wp_send_json_success( array( 'message' => __( 'Appointment saved.', 'yatoon-booking-system' ), 'booking_id' => $saved_id ) );
        }

        $booking_locks = YATOON_Booking_Lock::acquire( $start_dt, $end_dt );
        if ( false === $booking_locks ) {
            wp_send_json_error( YATOON_Booking_Lock::failure_details() );
        }
        register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $booking_locks );
        if ( self::has_conflict( $target_staff, $start, $end, $booking_id, $service_id ) ) {
            wp_send_json_error( array( 'message' => __( 'This staff member already has an appointment at that time.', 'yatoon-booking-system' ) ) );
        }

        self::upsert_client( $name, $email, $phone );

        if ( false === yatoon_db_query( 'START TRANSACTION' ) ) { wp_send_json_error( array( 'message' => __( 'The appointment transaction could not start.', 'yatoon-booking-system' ) ) ); }
        $transaction_open = true;
        register_shutdown_function( static function() use ( &$transaction_open ) { if ( $transaction_open ) { yatoon_db_query( 'ROLLBACK' ); } } );

        if ( $booking_id ) {
            $ok = yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', $data, array( 'id' => $booking_id ), null, array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( $ok === false ) {
                wp_send_json_error( array( 'message' => __( 'Failed to update appointment.', 'yatoon-booking-system' ) ) );
            }
            if ( false === yatoon_db_delete( $wpdb->prefix . 'yatoon_booking_options', array( 'booking_id' => $booking_id ) ) ) { wp_send_json_error( array( 'message' => __( 'Appointment options could not be saved.', 'yatoon-booking-system' ) ) ); }
            foreach ( $option_ids as $option_id ) { if ( ! yatoon_db_insert( $wpdb->prefix . 'yatoon_booking_options', array( 'booking_id' => $booking_id, 'option_id' => $option_id ) ) ) { wp_send_json_error( array( 'message' => __( 'Appointment options could not be saved.', 'yatoon-booking-system' ) ) ); }
            }
            if ( false === yatoon_db_query( 'COMMIT' ) ) { wp_send_json_error( array( 'message' => __( 'The appointment could not be committed.', 'yatoon-booking-system' ) ) ); }
            $transaction_open = false;
            YATOON_Booking_Lock::release( $booking_locks );
            wp_send_json_success( array( 'message' => __( 'Appointment updated.', 'yatoon-booking-system' ), 'booking_id' => $booking_id ) );
        }

        $data['status']         = 'confirmed';
        $data['square_booking_id'] = $square_booking_id;
        $data['square_synced']  = $square_booking_id ? 1 : 0;
        $data['payment_status'] = 'unpaid';
        $data['created_at']     = current_time( 'mysql' );
        $data['created_at_gmt'] = current_time( 'mysql', true );
        $ok = yatoon_db_insert( $wpdb->prefix . 'yatoon_bookings', $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ( ! $ok ) {
            wp_send_json_error( array( 'message' => __( 'Failed to add appointment.', 'yatoon-booking-system' ) ) );
        }
        $new_booking_id = (int) $wpdb->insert_id;
        foreach ( $option_ids as $option_id ) { if ( ! yatoon_db_insert( $wpdb->prefix . 'yatoon_booking_options', array( 'booking_id' => $new_booking_id, 'option_id' => $option_id ) ) ) { wp_send_json_error( array( 'message' => __( 'Appointment options could not be saved.', 'yatoon-booking-system' ) ) ); }
        }
        if ( false === yatoon_db_query( 'COMMIT' ) ) { wp_send_json_error( array( 'message' => __( 'The appointment could not be committed.', 'yatoon-booking-system' ) ) ); }
            $transaction_open = false;
        YATOON_Booking_Lock::release( $booking_locks );
        wp_send_json_success( array( 'message' => __( 'Appointment added.', 'yatoon-booking-system' ), 'booking_id' => $new_booking_id ) );
    }

    public static function ajax_cancel_booking() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $staff_id   = self::send_staff_auth_error();
        $booking_id = absint( $_POST['booking_id'] ?? 0 );
        if ( ! $staff_id || ! $booking_id || ! self::staff_can_manage_booking( $staff_id, $booking_id, 'cancel_booking' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to cancel this appointment.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $table   = esc_sql( $wpdb->prefix . 'yatoon_bookings' );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $booking = yatoon_db_get_row( $wpdb->prepare( "SELECT id, square_booking_id, group_booking_id, customer_email, customer_phone, start_time FROM {$table} WHERE id = %d LIMIT 1", $booking_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( ! $booking ) {
            wp_send_json_error( array( 'message' => __( 'Appointment not found.', 'yatoon-booking-system' ) ) );
        }

        $rows_to_cancel = array( $booking );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ( ! empty( $booking->group_booking_id ) ) {
            $group_rows = yatoon_db_get_results( $wpdb->prepare( "SELECT id, square_booking_id, group_booking_id, customer_email, customer_phone, start_time FROM {$table} WHERE group_booking_id = %s", $booking->group_booking_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( ! empty( $group_rows ) ) {
                $rows_to_cancel = $group_rows;
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            }
        } elseif ( ! empty( $booking->start_time ) && ( ! empty( $booking->customer_email ) || ! empty( $booking->customer_phone ) ) ) {
            $legacy_group_rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT id, square_booking_id, group_booking_id, customer_email, customer_phone, start_time FROM {$table}
                 WHERE start_time = %s
                   AND status NOT IN ('cancelled','cancelled_by_customer','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','DECLINED')
                   AND ((customer_email <> '' AND customer_email = %s) OR (customer_phone <> '' AND customer_phone = %s))",
                $booking->start_time,
                (string) $booking->customer_email,
                (string) $booking->customer_phone
            ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( ! empty( $legacy_group_rows ) ) {
                $rows_to_cancel = $legacy_group_rows;
            }
        }

        if ( get_option( 'yatoon_active_platform', 'local' ) === 'square' && class_exists( 'YATOON_Square_API' ) ) {
            $square               = new YATOON_Square_API();
            $cancelled_square_ids = array();
            foreach ( $rows_to_cancel as $row_to_cancel ) {
                if ( empty( $row_to_cancel->square_booking_id ) || in_array( $row_to_cancel->square_booking_id, $cancelled_square_ids, true ) ) {
                    continue;
                }
                $current = $square->get_booking( $row_to_cancel->square_booking_id );
                $version = ( ! is_wp_error( $current ) && isset( $current['booking']['version'] ) ) ? intval( $current['booking']['version'] ) : null;
                $cancel  = $square->cancel_booking( $row_to_cancel->square_booking_id, $version );
                if ( is_wp_error( $cancel ) || ! empty( $cancel['errors'] ) ) {
                    $msg = is_wp_error( $cancel ) ? $cancel->get_error_message() : implode( ' ', wp_list_pluck( $cancel['errors'], 'detail' ) );
                    wp_send_json_error( array( 'message' => sprintf( __( 'Square cancel failed: %s', 'yatoon-booking-system' ), $msg ) ) );
                }
                $cancelled_square_ids[] = $row_to_cancel->square_booking_id;
            }
        }

        $ids = array_values( array_unique( array_map( 'intval', wp_list_pluck( $rows_to_cancel, 'id' ) ) ) );
        if ( empty( $ids ) ) {
            $ids = array( $booking_id );
        }
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $ok = yatoon_db_query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "UPDATE {$table} SET status = %s, updated_at = %s WHERE id IN ({$placeholders})",
                array_merge( array( 'cancelled', current_time( 'mysql' ) ), $ids )
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( $ok === false ) {
            wp_send_json_error( array( 'message' => __( 'Failed to cancel appointment.', 'yatoon-booking-system' ) ) );
        }
        $count = count( $ids );
        wp_send_json_success( array(
            'message'         => sprintf( _n( '%d appointment cancelled.', '%d appointments cancelled.', $count, 'yatoon-booking-system' ), $count ),
            'cancelled_ids'   => $ids,
            'cancelled_count' => $count,
        ) );
    }

    // -- AJAX: update status -----------------------------------------------

    public static function ajax_update_status() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $staff_id   = self::send_staff_auth_error( 'update_status' );
        $booking_id = absint( $_POST['booking_id'] ?? 0 );
        $new_status = sanitize_text_field( wp_unslash( $_POST['status'] ?? '' ) );

        $allowed = array( 'arrived', 'in_progress', 'no_show', 'completed', 'confirmed' );
        if ( ! in_array( $new_status, $allowed, true ) ) {
            wp_send_json_error( array( 'message' => __( 'Invalid status.', 'yatoon-booking-system' ) ) );
        }
        if ( ! $staff_id || ! $booking_id ) {
            wp_send_json_error( array( 'message' => __( 'Invalid request.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;

        $status_locks = YATOON_Booking_Lock::acquire_booking( $booking_id );
        if ( false === $status_locks ) {
            wp_send_json_error( array( 'message' => __( 'This appointment is being updated. Please retry.', 'yatoon-booking-system' ) ) );
        }
        register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $status_locks );

        $can_view_all = self::staff_has_permission( $staff_id, 'view_all_schedules' );
        if ( $can_view_all ) {
            $booking = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                "SELECT id, staff_id, status FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d LIMIT 1",
                $booking_id
            ) );
        } else {
            // Verify booking belongs to this staff member
            $booking = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                "SELECT id, staff_id, status FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d AND staff_id = %d LIMIT 1",
                $booking_id, $staff_id
            ) );
        }

        if ( ! $booking ) {
            YATOON_Booking_Lock::release( $status_locks );
            wp_send_json_error( array( 'message' => __( 'Booking not found.', 'yatoon-booking-system' ) ) );
        }

        if ( $booking->status === $new_status ) {
            YATOON_Booking_Lock::release( $status_locks );
            wp_send_json_success( array( 'message' => __( 'Status is already up to date.', 'yatoon-booking-system' ), 'status' => $new_status ) );
        }
        $expected = isset( $_POST['expected_status'] ) && is_scalar( $_POST['expected_status'] ) ? sanitize_key( wp_unslash( $_POST['expected_status'] ) ) : '';
        if ( $expected && $expected !== $booking->status ) {
            YATOON_Booking_Lock::release( $status_locks );
            wp_send_json_error( array( 'message' => __( 'This appointment changed. Refresh and try again.', 'yatoon-booking-system' ), 'status' => $booking->status ) );
        }
        $transitions = array(
            'arrived' => array( 'confirmed', 'pending' ),
            'in_progress' => array( 'arrived' ),
            'completed' => array( 'confirmed', 'pending', 'arrived', 'in_progress' ),
            'no_show' => array( 'confirmed', 'pending' ),
            'confirmed' => array( 'pending', 'arrived', 'in_progress' ),
        );
        if ( ! in_array( $booking->status, $transitions[ $new_status ], true ) ) {
            YATOON_Booking_Lock::release( $status_locks );
            wp_send_json_error( array( 'message' => __( 'That action is not available for the current appointment status.', 'yatoon-booking-system' ) ) );
        }

        $status_updated = yatoon_db_update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prefix . 'yatoon_bookings',
            array( 'status' => $new_status, 'updated_at' => current_time( 'mysql' ) ),
            array( 'id' => $booking_id, 'status' => $booking->status ),
            array( '%s', '%s' ),
            array( '%d', '%s' )
        );

        if ( ! $status_updated ) {
            YATOON_Booking_Lock::release( $status_locks );
            wp_send_json_error( array( 'message' => __( 'The appointment could not be updated. Refresh and try again.', 'yatoon-booking-system' ) ) );
        }

        do_action( 'yatoon_booking_status_changed', $booking_id, $new_status );
        YATOON_Booking_Lock::release( $status_locks );

        wp_send_json_success( array( 'message' => __( 'Status updated.', 'yatoon-booking-system' ), 'status' => $new_status ) );
    }
}
