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

    /** 4.9.0: turn an appointment into a repeating series from the staff app. */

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

        // Services marked "Price varies by design": staff enter the agreed price before checkout.
        if ( 'confirm_service_price' === $checkout_op ) {
            $amount = trim( sanitize_text_field( wp_unslash( $_POST['service_price'] ?? '' ) ) );
            if ( ! preg_match( '/^\d{1,8}(?:\.\d{1,2})?$/D', $amount ) ) {
                wp_send_json_error( array( 'message' => __( 'Enter a price of 0 or more, with at most two decimal places.', 'yatoon-booking-system' ) ) );
            }
            $menu_price = (float) $amount;
            $result = YATOON_Service_Pricing::save_price( $booking, YATOON_Service_Pricing::payable_from_menu( $booking, $menu_price ),
                sprintf( 'Service price confirmed in Staff Portal by staff #%d', $staff_id ), false, $menu_price, true );
            if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ) ); }
            wp_send_json_success( array( 'message' => __( 'Appointment price confirmed.', 'yatoon-booking-system' ) ) );
        }

        if ( in_array( $checkout_op, array( 'record_payment', 'send_request', 'mark_cash', 'mark_square_pos', 'paid_in_full', 'mark_deposit' ), true )
            && YATOON_Service_Pricing::visit_needs_price_review( $booking ) ) {
            wp_send_json_error( array( 'message' => YATOON_Service_Pricing::price_confirmation_error()->get_error_message() ) );
        }

        // 4.9.0: take payment here - tip plus one or more tenders (cash and
        // card, for example) recorded in the payment ledger. When the visit
        // is fully paid the status update below runs as "paid in full".
        $checkout_result = null;
        if ( 'record_payment' === $checkout_op ) {
            // The ledger is shared core code, also needed by Free/lean profiles.
            // Load it only after staff authorization without enabling Pro modules
            // or changing the merchant's chosen runtime profile.
            if ( ! class_exists( 'YATOON_Commerce' ) && ! YATOON_Feature_Modules::ensure_loaded( 'commerce' ) ) {
                wp_send_json_error( array( 'message' => __( 'Payment records are unavailable. Please contact the salon administrator.', 'yatoon-booking-system' ) ) );
            }
            YATOON_Commerce::install_schema();
            if ( ! YATOON_Schema_Verifier::tables_exist( array( 'yatoon_orders', 'yatoon_order_items', 'yatoon_payments', 'yatoon_invoices' ) ) ) {
                wp_send_json_error( array( 'message' => __( 'Payment records could not be prepared. Please try again or contact the salon administrator.', 'yatoon-booking-system' ) ) );
            }
            if ( class_exists( 'YATOON_Loyalty' ) && YATOON_Loyalty::staff_reward_pending( $booking_id ) ) {
                wp_send_json_error( array( 'message' => __( 'Resume pending reward confirmation before marking this visit paid.', 'yatoon-booking-system' ) ) );
            }
            if ( ! empty( $booking->group_booking_id ) ) {
                foreach ( (array) yatoon_db_get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE group_booking_id = %s", $booking->group_booking_id ) ) as $sibling_id ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    if ( ! self::staff_can_manage_booking( $staff_id, (int) $sibling_id, 'checkout' ) ) {
                        wp_send_json_error( array( 'message' => __( 'A manager must checkout this visit because it includes another employee’s appointment.', 'yatoon-booking-system' ) ) );
                    }
                }
            }
            $raw_tenders = isset( $_POST['tenders'] ) && is_string( $_POST['tenders'] ) ? json_decode( wp_unslash( $_POST['tenders'] ), true ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded JSON is validated field by field in record_checkout().
            $staff_name  = (string) yatoon_db_get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}yatoon_staff WHERE id = %d", $staff_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $checkout_result = YATOON_Commerce::record_checkout(
                $booking_id,
                is_array( $raw_tenders ) ? $raw_tenders : array(),
                (float) ( $_POST['tip'] ?? 0 ),
                sanitize_text_field( wp_unslash( $_POST['request_key'] ?? '' ) ),
                /* translators: %s: staff member name. */
                sprintf( __( 'Recorded in the staff app by %s', 'yatoon-booking-system' ), $staff_name )
            );
            if ( is_wp_error( $checkout_result ) ) {
                wp_send_json_error( array( 'message' => $checkout_result->get_error_message() ) );
            }
            if ( $checkout_result['balance_due'] > 0.009 ) {
                wp_send_json_success( array(
                    /* translators: %s: amount still due. */
                    'message'        => sprintf( __( 'Payment recorded. %s is still due.', 'yatoon-booking-system' ), number_format_i18n( $checkout_result['balance_due'], 2 ) ),
                    'payment_status' => $booking->payment_status,
                    'balance_due'    => $checkout_result['balance_due'],
                    'partial'        => true,
                ) );
            }
            $checkout_op = 'paid_in_full';
        }

        $payment_labels = array(
            'paid_in_full'            => array( 'status' => 'paid', 'note' => 'Paid in person - recorded at checkout' ),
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
                if ( in_array( $checkout_op, array( 'mark_cash', 'mark_square_pos', 'paid_in_full' ), true ) && class_exists( 'YATOON_Loyalty' ) && YATOON_Loyalty::staff_reward_pending( $id_to_update ) ) {
                    $release_locks();
                    wp_send_json_error( array( 'message' => __( 'Resume pending reward confirmation before marking this visit paid.', 'yatoon-booking-system' ) ) );
                }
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
                if ( $id_to_update === $booking_id && $expected && $expected !== $current->payment_status && null === $checkout_result ) { $failed = true; break; }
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
        if ( class_exists( 'YATOON_Commerce' ) && method_exists( 'YATOON_Commerce', 'align_order_key' ) ) { YATOON_Commerce::align_order_key( (int) $booking->id ); }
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
            /* translators: 1: customer name, 2: business, 3: amount, 4: service name, 5: pay url */ __( 'Hi %1$s, this is %2$s. Your appointment balance is %3$s for %4$s. %5$s', 'yatoon-booking-system' ),
            $booking->customer_name ?: __( 'there', 'yatoon-booking-system' ),
            $business,
            $amount,
            $booking->service_name ?: __( 'your appointment', 'yatoon-booking-system' ),
            $pay_url ? sprintf( /* translators: %s: pay url. */ __( 'Pay here: %s', 'yatoon-booking-system' ), $pay_url ) : __( 'Please contact us to complete payment.', 'yatoon-booking-system' )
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

    /**
     * Final availability check for a Local staff-portal save.
     *
     * Mirrors the online booking planner: staff can do the service (active,
     * bookable, assigned, location rule), opening hours, staff hours and time
     * off, external calendars, group sessions and shared resources.
     *
     * @return true|WP_Error
     */
    private static function local_window_error( $service_id, $staff_id, DateTime $start, DateTime $end, $exclude_booking_id = 0, $location_id = 0, $override = false ) {
        if ( ! class_exists( 'YATOON_Business_Hours' ) ) {
            return new WP_Error( 'availability_unavailable', __( 'Availability could not be checked. Please try again.', 'yatoon-booking-system' ) );
        }
        if ( $override ) {
            // Overridden: only the checks that protect other bookings remain.
            global $wpdb;
            $active = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_staff WHERE id = %d AND is_active = 1", $staff_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( ! $active ) {
                return new WP_Error( 'staff_inactive', __( 'This team member is no longer active.', 'yatoon-booking-system' ) );
            }
            if ( class_exists( 'YATOON_Group_Appointments' ) && YATOON_Group_Appointments::staff_has_session_conflict( $staff_id, $start, $end ) ) {
                return new WP_Error( 'group_session', __( 'This staff member is teaching a group session at that time.', 'yatoon-booking-system' ) );
            }
            if ( class_exists( 'YATOON_Resources' ) && ! YATOON_Resources::is_available( $service_id, $start, $end, absint( $exclude_booking_id ), absint( $location_id ) ) ) {
                return new WP_Error( 'resource_conflict', __( 'A room or piece of equipment this service needs is already in use at that time.', 'yatoon-booking-system' ) );
            }
            return true;
        }
        if ( ! YATOON_Business_Hours::staff_can_perform_service( $service_id, $staff_id, $start, $end, $location_id ) ) {
            return new WP_Error( 'staff_not_qualified', __( 'This staff member is not set up to do this service (or is not bookable). Choose another staff member or service.', 'yatoon-booking-system' ) );
        }
        $day = YATOON_Business_Hours::get_day_hours( $start->format( 'Y-m-d' ), $start->getTimezone() );
        if ( ! YATOON_Business_Hours::window_fits_day_hours( $day, $start, $end ) ) {
            return new WP_Error( 'business_hours', __( 'That time is outside opening hours.', 'yatoon-booking-system' ) );
        }
        $reason = YATOON_Business_Hours::staff_stage_reason( $service_id, $staff_id, $start, $end, $location_id, $exclude_booking_id );
        if ( 'staff_schedule_location' === $reason ) {
            return new WP_Error( 'staff_not_qualified', __( 'This staff member is not available for this service at that time or location.', 'yatoon-booking-system' ) );
        }
        if ( 'staff_time_off' === $reason ) {
            return new WP_Error( 'staff_time_off', __( 'This staff member is off or outside their working hours at that time.', 'yatoon-booking-system' ) );
        }
        if ( 'external_calendar' === $reason ) {
            return new WP_Error( 'external_calendar', __( 'This staff member is busy in their connected calendar at that time.', 'yatoon-booking-system' ) );
        }
        if ( '' !== $reason ) {
            return new WP_Error( 'staff_unavailable', __( 'This staff member is not available at that time.', 'yatoon-booking-system' ) );
        }
        if ( class_exists( 'YATOON_Resources' ) && ! YATOON_Resources::is_available( $service_id, $start, $end, absint( $exclude_booking_id ), absint( $location_id ) ) ) {
            return new WP_Error( 'resource_conflict', __( 'A room or piece of equipment this service needs is already in use at that time.', 'yatoon-booking-system' ) );
        }
        return true;
    }

    /** Window errors a manager may override; everything else stays a hard stop. */
    private static function overridable_window_errors() {
        return array( 'staff_not_qualified', 'business_hours', 'staff_time_off', 'external_calendar' );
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

    /** Keep only the segment fields Square accepts on an update; it rejects the read-only ones it returns. */
    private static function square_writable_segments( array $segments ) {
        $allowed = array_flip( array( 'duration_minutes', 'service_variation_id', 'service_variation_version', 'team_member_id' ) );
        return array_map( static function ( $segment ) use ( $allowed ) {
            return array_intersect_key( (array) $segment, $allowed );
        }, array_values( $segments ) );
    }

    private static function square_booking_payload( $service, $staff_id, $start_dt, $name, $email, $phone, $notes, $option_ids = array(), $total_duration = 0, $for_update = false ) {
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
        // Add-ons that get their own Square segment are subtracted from the main one; imported
        // Square modifiers do not, so their minutes stay inside the main segment.
        $segment_addon_duration = array_sum( array_map( function ( $addon ) {
 return function_exists( 'yatoon_square_modifier_binding' ) && yatoon_square_modifier_binding( $addon ) ? 0 : max( 0, intval( $addon->duration_minutes ) );
}, $addons ) );
        $effective_total = $total_duration > 0 ? intval( $total_duration ) : max( 5, intval( $main ? $main->duration_minutes : $service->duration_minutes ) + $addon_duration );
        if ( $effective_total <= $segment_addon_duration ) { return new WP_Error( 'duration_too_short', __( 'Duration must be longer than the selected add-on time.', 'yatoon-booking-system' ) );
        }

        $segments = array( array(
            'duration_minutes'          => max( 5, $effective_total - $segment_addon_duration ),
            'service_variation_id'      => $main_square_id,
            'service_variation_version' => $main_version,
            'team_member_id'            => $staff->square_id,
        ), );
        foreach ( $addons as $addon ) {
            $segment = $square->booking_addon_segment( $addon, $staff->square_id );
            if ( is_wp_error( $segment ) ) { return $segment; }
            if ( $segment ) { $segments[] = $segment; }
        }

        // Square does not allow the customer or the location of an existing booking to change, so an
        // update must not send them (it answers "customer_id: Field is immutable").
        $identity = array();
        if ( ! $for_update ) {
            $customer_id = self::get_square_customer_id( $name, $email, $phone );
            if ( ! $customer_id ) {
                return new WP_Error( 'square_customer_missing', __( 'Could not create or find the Square customer.', 'yatoon-booking-system' ) );
            }
            $identity = array( 'location_id' => get_option( 'yatoon_square_location_id' ), 'customer_id' => $customer_id );
        }

        return $identity + array(
            'start_at'             => $start_dt->format( 'c' ),
            'customer_note'        => $notes,
            // Square has no field for modifier add-ons: keep their names, prices and minutes in the note.
            'seller_note'          => 'Staff Portal booking by ' . $name . ( ( $addon_note = class_exists( 'YATOON_Square_Modifiers' ) ? YATOON_Square_Modifiers::selection_note( $service->id, $option_ids ) : '' ) ? '. Add-ons: ' . $addon_note : '' ),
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
        $raw_options = json_decode( wp_unslash( $_POST['option_ids'] ?? '[]' ), true );
        if ( ! is_array( $raw_options ) ) { wp_send_json_error( array( 'message' => __( 'Invalid option selection. Please review the service details.', 'yatoon-booking-system' ) ) ); }
        $option_ids = array();
        foreach ( $raw_options as $option ) {
            if ( ! is_scalar( $option ) || ! ctype_digit( (string) $option ) || (int) $option < 1 || in_array( (int) $option, $option_ids, true ) ) {
                wp_send_json_error( array( 'message' => __( 'Invalid or duplicate option selection. Please review the service details.', 'yatoon-booking-system' ) ) );
            }
            $option_ids[] = (int) $option;
        }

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
        // Staff without client access never received the contact details, so an
        // edit from them keeps what the appointment already has.
        $keep_contact = $booking_id && ! self::staff_has_permission( $actor_staff_id, 'view_clients' );
        if ( ! $target_staff || ! $service_id || ! $date || ! $time || ! $name || ( ! $phone && ! $keep_contact ) ) {
            wp_send_json_error( array( 'message' => __( 'Name, phone, service, staff, date, and time are required.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $previous_booking = null;
        $previous_options = array();
        if ( $booking_id ) {
            $identity_lock = YATOON_Booking_Lock::acquire_booking( $booking_id );
            if ( false === $identity_lock ) { wp_send_json_error( YATOON_Booking_Lock::failure_details() ); }
            register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $identity_lock );
            $previous_booking = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d", $booking_id ) );
            if ( ! $previous_booking || ! self::staff_can_manage_booking( $actor_staff_id, $booking_id, 'edit_booking' ) ) {
                wp_send_json_error( array( 'message' => __( 'This appointment changed. Refresh and try again.', 'yatoon-booking-system' ) ) );
            }
            $previous_options = array_map( 'intval', (array) yatoon_db_get_col( $wpdb->prepare( "SELECT option_id FROM {$wpdb->prefix}yatoon_booking_options WHERE booking_id=%d ORDER BY option_id", $booking_id ) ) );
            if ( $keep_contact ) {
                if ( '' === $phone ) { $phone = (string) $previous_booking->customer_phone; }
                if ( '' === $email ) { $email = (string) $previous_booking->customer_email; }
            }
        }
        $transaction_check = YATOON_Reliability::transactional( array( $wpdb->prefix . 'yatoon_bookings', $wpdb->prefix . 'yatoon_booking_options' ) );
        if ( is_wp_error( $transaction_check ) ) { wp_send_json_error( array( 'message' => $transaction_check->get_error_message() ) ); }
        $service = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_services WHERE id = %d AND is_active = 1", $service_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ( ! $service ) {
            wp_send_json_error( array( 'message' => __( 'Service not found.', 'yatoon-booking-system' ) ) );
        }
        sort( $option_ids, SORT_NUMERIC );
        sort( $previous_options, SORT_NUMERIC );
        $selection_changed = ! $previous_booking || (int) $previous_booking->service_id !== $service_id
            || (int) $previous_booking->staff_id !== $target_staff || $previous_options !== $option_ids;
        if ( $selection_changed ) {
            $option_check = yatoon_validate_service_options( $service_id, $option_ids );
            if ( is_wp_error( $option_check ) ) { wp_send_json_error( array( 'message' => $option_check->get_error_message() ) ); }
        }
        $location_id = $previous_booking ? absint( $previous_booking->location_id ?? 0 ) : 0;
        $selected_options = array();
        if ( $option_ids ) {
            $marks = implode( ',', array_fill( 0, count( $option_ids ), '%d' ) );
            $selected_options = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d AND id IN ({$marks}) ORDER BY sort_order,id", array_merge( array( $service_id ), $option_ids ) ) );
        }
        $totals = yatoon_option_totals(
            YATOON_Business_Hours::get_staff_service_price( $service_id, $target_staff, $service->price, $location_id ),
            (int) $service->duration_minutes, $selected_options
        );
        $duration = max( 5, YATOON_Business_Hours::get_staff_service_duration( $service_id, $target_staff, $totals['duration'], $option_ids ) );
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
        $quoted_price = (float) $totals['price'];
        if ( $selection_changed && class_exists( 'YATOON_Dynamic_Pricing' ) ) {
            $quote = YATOON_Dynamic_Pricing::quote( $quoted_price, array( 'service_id' => $service_id, 'staff_id' => $target_staff, 'location_id' => $location_id, 'start_at' => $start ) );
            $quoted_price = (float) $quote['total'];
        }
        if ( $previous_booking && $selection_changed ) {
            $quoted_price += max( 0, (float) ( $previous_booking->tip_amount ?? 0 ) ) + max( 0, (float) ( $previous_booking->tax_amount ?? 0 ) );
        }
        // Preserve a confirmed quote, discounts and payments when only the time,
        // duration, customer details or notes are edited.
        if ( $previous_booking && ! $selection_changed ) { $quoted_price = (float) $previous_booking->total_price; }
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
            'total_price'    => max( 0, $quoted_price ),
            'updated_at'     => current_time( 'mysql' ),
        );
        if ( $selection_changed && YATOON_Service_Pricing::square_price_column_exists() ) {
            if ( YATOON_Service_Pricing::selection_price_varies( $service_id, $option_ids ) ) {
                // A "price varies" service: the price is agreed at the appointment.
                $data['square_price_pending'] = 2;
            } elseif ( $previous_booking && ( ! empty( $previous_booking->square_synced ) || YATOON_Service_Pricing::price_to_confirm_marked( $previous_booking ) ) ) {
                $data['square_price_pending'] = 0;
            }
        }
        $sync_order = $previous_booking && (float) $previous_booking->total_price !== (float) $data['total_price']
            && yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'yatoon_orders' ) ) );
        if ( $sync_order ) {
            if ( ! class_exists( 'YATOON_Commerce' ) && ! YATOON_Feature_Modules::ensure_loaded( 'commerce' ) ) {
                wp_send_json_error( array( 'message' => __( 'The existing invoice could not be updated. Please contact the administrator.', 'yatoon-booking-system' ) ) );
            }
            $order_check = YATOON_Reliability::transactional( array( $wpdb->prefix . 'yatoon_orders', $wpdb->prefix . 'yatoon_order_items', $wpdb->prefix . 'yatoon_payments', $wpdb->prefix . 'yatoon_invoices' ) );
            if ( is_wp_error( $order_check ) ) { wp_send_json_error( array( 'message' => $order_check->get_error_message() ) ); }
        }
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
            $payload = self::square_booking_payload( $service, $target_staff, $start_dt, $name, $email, $phone, $notes, $option_ids, $duration, (bool) $booking_id );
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
                        $square_segments = $current['booking']['appointment_segments'];
                        array_splice( $current_segments, $start_index, max(1, $end_index - $start_index), $payload['appointment_segments'] );
                        // Segments Square returned carry read-only fields (any_team_member, intermission_minutes):
                        // send back only what an update accepts.
                        $payload['appointment_segments'] = self::square_writable_segments( $current_segments );
                        if ( $start_index > 0 ) { $payload['start_at'] = $current['booking']['start_at'];
                        }
                        // Add-ons chosen in Square are invisible to the API. A change of services, staff
                        // or length replaces them: staff confirm that first, and the appointment is then an
                        // ordinary one that this site describes completely.
                        if ( yatoon_square_booking_has_native_addons( $current['booking'] ) ) {
                            if ( yatoon_square_segments_unchanged( $square_segments, $payload['appointment_segments'] ) ) {
                                unset( $payload['appointment_segments'] );
                            } elseif ( yatoon_square_segments_same_services( $square_segments, $payload['appointment_segments'] ) ) {
                                // Another staff member: services and minutes stay, nothing to confirm.
                                $payload['appointment_segments'] = array_values( $payload['appointment_segments'] );
                            } else {
                                if ( empty( $_POST['confirm_square_addons'] ) ) {
                                    // Nothing was sent to Square: forget the recovery record so cancelling leaves no trace.
                                    delete_option( $intent['key'] );
                                    wp_send_json_error( array( 'message' => yatoon_square_addons_confirm_message(), 'code' => 'square_addons_confirm' ) );
                                }
                                $payload['_allow_native_addon_change'] = true;
                                $square_addon_dropped = true;
                            }
                        }
                    }
                    $updated = YATOON_Remote_Bookings::request( $intent, $payload, $existing->square_booking_id, $version );
                    if ( is_wp_error( $updated ) || ! empty( $updated['errors'] ) ) {
                        $msg = is_wp_error( $updated ) ? $updated->get_error_message() : implode( ' ', wp_list_pluck( $updated['errors'], 'detail' ) );
                        wp_send_json_error( array( 'message' => sprintf( /* translators: %s: error message. */ __( 'Square update failed: %s', 'yatoon-booking-system' ), $msg ) ) );
                    }
                    $square_booking_id = $existing->square_booking_id;

                }
            } else {
                $created = YATOON_Remote_Bookings::request( $intent, $payload );
                if ( is_wp_error( $created ) || empty( $created['booking']['id'] ) ) {
                    $msg = is_wp_error( $created ) ? $created->get_error_message() : ( ! empty( $created['errors'] ) ? implode( ' ', wp_list_pluck( $created['errors'], 'detail' ) ) : __( 'No Square booking ID returned.', 'yatoon-booking-system' ) );
                    wp_send_json_error( array( 'message' => sprintf( /* translators: %s: error message. */ __( 'Square booking failed: %s', 'yatoon-booking-system' ), $msg ) ) );
                }
                $square_booking_id = $created['booking']['id'];
            }
            }
            $booking_locks = YATOON_Booking_Lock::acquire( $start_dt, $end_dt );
            if ( false === $booking_locks ) { wp_send_json_error( YATOON_Booking_Lock::failure_details() ); }
            $saved_id = YATOON_Remote_Bookings::apply( $intent );
            YATOON_Booking_Lock::release( $booking_locks );
            if ( is_wp_error( $saved_id ) ) { wp_send_json_error( array( 'message' => $saved_id->get_error_message(), 'reference' => $intent['reference'] ) ); }
            if ( ! empty( $square_addon_dropped ) && class_exists( 'YATOON_Manage_Service_Catalog' ) ) {
                YATOON_Manage_Service_Catalog::remove_square_modifier_addons( (int) $saved_id );
            }
            wp_send_json_success( array(
                'message'    => ! empty( $square_addon_dropped )
                    ? __( 'Appointment saved. The add-ons chosen in Square were removed; choose the add-ons it needs here.', 'yatoon-booking-system' )
                    : __( 'Appointment saved.', 'yatoon-booking-system' ),
                'booking_id' => $saved_id,
            ) );
        }

        $booking_locks = YATOON_Booking_Lock::acquire( $start_dt, $end_dt );
        if ( false === $booking_locks ) {
            wp_send_json_error( YATOON_Booking_Lock::failure_details() );
        }
        register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $booking_locks );
        if ( self::has_conflict( $target_staff, $start, $end, $booking_id, $service_id ) ) {
            wp_send_json_error( array( 'message' => __( 'This staff member already has an appointment at that time.', 'yatoon-booking-system' ) ) );
        }
        // Local mode: the same final checks as the online booking page, run
        // inside the calendar-day lock so nothing can change in between.
        // A manager with the "override availability" permission may confirm
        // a booking outside hours/time off/service setup. Double booking and
        // shared-resource clashes are never overridable.
        $can_override = self::staff_has_permission( $actor_staff_id, 'override_availability' );
        $override     = $can_override && ! empty( $_POST['override_availability'] );
        $window_error = self::local_window_error( $service_id, $target_staff, $start_dt, $end_dt, $booking_id, $location_id, $override );
        if ( is_wp_error( $window_error ) ) {
            $overridable = in_array( $window_error->get_error_code(), self::overridable_window_errors(), true );
            wp_send_json_error( array(
                'message'      => $window_error->get_error_message(),
                'error_code'   => $window_error->get_error_code(),
                'can_override' => $can_override && $overridable,
            ) );
        }
        if ( $override && class_exists( 'YATOON_Activity_Log' ) && is_wp_error( self::local_window_error( $service_id, $target_staff, $start_dt, $end_dt, $booking_id, $location_id, false ) ) ) {
            YATOON_Activity_Log::record( 'staff_availability_override', __( 'Staff Portal booking saved with an availability override.', 'yatoon-booking-system' ), array( 'booking_id' => $booking_id, 'actor_staff_id' => $actor_staff_id, 'staff_id' => $target_staff, 'start_time' => $start ) );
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
            if ( $sync_order && ! YATOON_Commerce::sync_staff_booking_order( $booking_id ) ) { wp_send_json_error( array( 'message' => __( 'The invoice could not be updated. The appointment was not changed.', 'yatoon-booking-system' ) ) ); }
            // Same price, but the visit now waits for (or no longer waits for) a confirmed price: refresh the invoice status.
            if ( ! $sync_order && array_key_exists( 'square_price_pending', $data ) && ( class_exists( 'YATOON_Commerce' ) || ( class_exists( 'YATOON_Feature_Modules' ) && YATOON_Feature_Modules::ensure_loaded( 'commerce' ) ) ) && method_exists( 'YATOON_Commerce', 'refresh_booking_orders' ) ) { YATOON_Commerce::refresh_booking_orders( $booking_id ); }
            if ( false === yatoon_db_query( 'COMMIT' ) ) { wp_send_json_error( array( 'message' => __( 'The appointment could not be committed.', 'yatoon-booking-system' ) ) ); }
            $transaction_open = false;
            YATOON_Booking_Events::saved( $booking_id, $previous_booking, false, $previous_options !== $option_ids );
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
        YATOON_Booking_Events::saved( $new_booking_id, null, true );
        YATOON_Booking_Lock::release( $booking_locks );
        wp_send_json_success( array( 'message' => __( 'Appointment added.', 'yatoon-booking-system' ), 'booking_id' => $new_booking_id ) );
    }

    /** Discover the complete local scope before any remote cancellation. */
    private static function cancellation_rows( $booking, $square_mode ) {
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_bookings';
        if ( ! empty( $booking->group_booking_id ) ) {
            $rows = yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE group_booking_id=%s ORDER BY id", $booking->group_booking_id ) );
        } elseif ( ! empty( $booking->square_booking_id ) ) {
            $rows = yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE square_booking_id=%s ORDER BY id", $booking->square_booking_id ) );
        } else {
            // Legacy grouping must not join unrelated people sharing a household phone.
            $conditions = array( 'start_time=%s', 'customer_name=%s' );
            $args = array( $booking->start_time, $booking->customer_name );
            foreach ( array( 'customer_email', 'customer_phone' ) as $field ) {
                if ( ! empty( $booking->$field ) ) { $conditions[] = $field . '=%s'; $args[] = $booking->$field; }
            }
            $rows = count( $conditions ) > 2
                ? yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE " . implode( ' AND ', $conditions ) . ' ORDER BY id', $args ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Conditions are fixed column names with %s placeholders.
                : array( $booking );
        }
        if ( null === $rows || $wpdb->last_error ) { return new WP_Error( 'cancel_read', __( 'The visit could not be checked. Refresh and try again.', 'yatoon-booking-system' ) ); }
        $by_id = array();
        foreach ( (array) $rows as $row ) { $by_id[ (int) $row->id ] = $row; }
        if ( $square_mode ) {
            // Cancelling one Square id cancels all its segments, including any
            // local rows outside the selected group. Authorize every one of them.
            $square_ids = array_values( array_unique( array_filter( wp_list_pluck( (array) $rows, 'square_booking_id' ) ) ) );
            if ( $square_ids ) {
                $marks = implode( ',', array_fill( 0, count( $square_ids ), '%s' ) );
                $siblings = yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE square_booking_id IN ({$marks}) ORDER BY id", $square_ids ) );
                if ( null === $siblings || $wpdb->last_error ) { return new WP_Error( 'cancel_read', __( 'The Square visit could not be checked. Try again.', 'yatoon-booking-system' ) ); }
                foreach ( (array) $siblings as $row ) { $by_id[ (int) $row->id ] = $row; }
            }
        }
        ksort( $by_id, SORT_NUMERIC );
        return $by_id;
    }

    private static function square_cancellation_confirmed( $square, $square_id ) {
        $cancelled = array( 'CANCELLED_BY_SELLER', 'CANCELLED_BY_CUSTOMER', 'DECLINED' );
        $current = $square->get_booking( $square_id );
        if ( ! is_wp_error( $current ) && in_array( strtoupper( (string) ( $current['booking']['status'] ?? '' ) ), $cancelled, true ) ) { return true; }
        $version = ! is_wp_error( $current ) && isset( $current['booking']['version'] ) ? (int) $current['booking']['version'] : null;
        $result = $square->cancel_booking( $square_id, $version );
        if ( ! is_wp_error( $result ) && empty( $result['errors'] ) && in_array( strtoupper( (string) ( $result['booking']['status'] ?? '' ) ), $cancelled, true ) ) { return true; }
        // A timeout can hide a successful cancellation. Re-read before deciding.
        $check = $square->get_booking( $square_id );
        if ( ! is_wp_error( $check ) && in_array( strtoupper( (string) ( $check['booking']['status'] ?? '' ) ), $cancelled, true ) ) { return true; }
        return is_wp_error( $result ) ? $result : new WP_Error( 'square_cancel', __( 'Square did not confirm the cancellation. The remaining services are still booked.', 'yatoon-booking-system' ) );
    }

    /** All local rows in one confirmed result commit together. No hooks before commit. */
    private static function persist_cancelled_rows( array $rows ) {
        global $wpdb;
        if ( ! $rows ) { return true; }
        if ( false === yatoon_db_query( 'START TRANSACTION' ) ) { return false; }
        foreach ( $rows as $row ) {
            $saved = yatoon_db_update( $wpdb->prefix . 'yatoon_bookings',
                array( 'status' => 'cancelled', 'updated_at' => current_time( 'mysql' ) ),
                array( 'id' => (int) $row->id, 'status' => $row->status ), array( '%s', '%s' ), array( '%d', '%s' ) );
            if ( 1 !== $saved ) { yatoon_db_query( 'ROLLBACK' ); return false; }
        }
        if ( false === yatoon_db_query( 'COMMIT' ) ) { yatoon_db_query( 'ROLLBACK' ); return false; }
        YATOON_Booking_Events::cancelled( $rows );
        return true;
    }

    public static function ajax_cancel_booking() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
        $staff_id = self::send_staff_auth_error( 'cancel_booking' );
        $booking_id = absint( $_POST['booking_id'] ?? 0 );
        if ( ! $booking_id || ! self::staff_can_manage_booking( $staff_id, $booking_id, 'cancel_booking' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to cancel this appointment.', 'yatoon-booking-system' ) ) );
        }
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_bookings';
        $square_mode = 'square' === get_option( 'yatoon_active_platform', 'local' );
        if ( $square_mode && ! class_exists( 'YATOON_Square_API' ) ) { wp_send_json_error( array( 'message' => __( 'Square is unavailable. No appointments were cancelled.', 'yatoon-booking-system' ) ) ); }
        $booking = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%d", $booking_id ) );
        if ( ! $booking ) { wp_send_json_error( array( 'message' => __( 'Appointment not found.', 'yatoon-booking-system' ) ) ); }
        $rows = self::cancellation_rows( $booking, $square_mode );
        if ( is_wp_error( $rows ) ) { wp_send_json_error( array( 'message' => $rows->get_error_message() ) ); }
        $locks = array();
        $release = static function() use ( &$locks ) { foreach ( array_reverse( $locks ) as $lock ) { YATOON_Booking_Lock::release( $lock ); } $locks = array(); };
        register_shutdown_function( $release );
        foreach ( $rows as $row ) {
            if ( ! self::staff_can_manage_booking( $staff_id, $row->id, 'cancel_booking' ) ) {
                $release();
                wp_send_json_error( array( 'message' => __( 'A manager must cancel this visit because it includes another employee’s appointment.', 'yatoon-booking-system' ) ) );
            }
            $lock = YATOON_Booking_Lock::acquire_booking( $row->id );
            if ( false === $lock ) { $release(); wp_send_json_error( YATOON_Booking_Lock::failure_details() ); }
            $locks[] = $lock;
        }
        // Membership/ownership might have changed while the locks were acquired.
        $booking = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%d", $booking_id ) );
        $fresh = $booking ? self::cancellation_rows( $booking, $square_mode ) : new WP_Error( 'missing', __( 'Appointment not found.', 'yatoon-booking-system' ) );
        if ( is_wp_error( $fresh ) || array_keys( $rows ) !== array_keys( $fresh ) ) {
            $release(); wp_send_json_error( array( 'message' => __( 'This visit changed. Refresh before cancelling it.', 'yatoon-booking-system' ) ) );
        }
        foreach ( $fresh as $row ) {
            if ( ! self::staff_can_manage_booking( $staff_id, $row->id, 'cancel_booking' ) ) { $release(); wp_send_json_error( array( 'message' => __( 'You no longer have permission to cancel this visit.', 'yatoon-booking-system' ) ) ); }
        }
        $check = YATOON_Reliability::transactional( array( $table ) );
        if ( is_wp_error( $check ) ) { $release(); wp_send_json_error( array( 'message' => $check->get_error_message() ) ); }
        $active = array_filter( $fresh, static function( $row ) { return yatoon_status_occupies_slot( $row->status ) && ! in_array( strtolower( (string) $row->status ), array( 'completed', 'no_show' ), true ); } );
        $done = array();
        $error = '';
        $refresh_required = false;
        if ( $square_mode ) {
            $square = new YATOON_Square_API();
            $batches = array();
            foreach ( $active as $row ) { $batches[ (string) ( $row->square_booking_id ?? '' ) ][] = $row; }
            foreach ( $batches as $square_id => $batch ) {
                if ( '' !== (string) $square_id ) {
                    $confirmed = self::square_cancellation_confirmed( $square, (string) $square_id );
                    if ( is_wp_error( $confirmed ) ) { $error = $confirmed->get_error_message(); break; }
                }
                if ( ! self::persist_cancelled_rows( $batch ) ) {
                    $error = __( 'Square may already have cancelled this appointment, but its local status could not be saved. Refresh and retry cancellation to finish reconciliation.', 'yatoon-booking-system' );
                    $refresh_required = true;
                    break;
                }
                $done = array_merge( $done, array_map( 'intval', wp_list_pluck( $batch, 'id' ) ) );
            }
        } elseif ( ! self::persist_cancelled_rows( $active ) ) {
            $error = __( 'The visit could not be cancelled. No local services were changed.', 'yatoon-booking-system' );
        } else { $done = array_map( 'intval', wp_list_pluck( $active, 'id' ) ); }
        $release();
        $payload = array( 'cancelled_ids' => array_values( $done ), 'cancelled_count' => count( $done ), 'partial' => '' !== $error && ! empty( $done ), 'refresh_required' => $refresh_required );
        if ( '' !== $error ) {
            error_log( '[Yatoon] Staff cancel failed for booking #' . (int) $booking_id . ': ' . wp_strip_all_tags( $error ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            $payload['message'] = $done ? sprintf( /* translators: 1: cancelled count, 2: provider error. */ __( '%1$d services were cancelled. The rest were not cancelled: %2$s', 'yatoon-booking-system' ), count( $done ), $error ) : $error;
            wp_send_json_error( $payload );
        }
        $payload['message'] = $done ? sprintf( /* translators: %d: cancelled count. */ _n( '%d appointment cancelled.', '%d appointments cancelled.', count( $done ), 'yatoon-booking-system' ), count( $done ) ) : __( 'This appointment is already cancelled or finished.', 'yatoon-booking-system' );
        wp_send_json_success( $payload );
    }

    // -- AJAX: update status -----------------------------------------------

    /** Record the Square add-ons a client chose on Square's booking page (Square's API does not send them). */
    public static function ajax_confirm_square_addons() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
        $staff_id   = self::send_staff_auth_error( 'update_status' );
        $booking_id = absint( $_POST['booking_id'] ?? 0 );
        if ( ! $staff_id || ! $booking_id || ! class_exists( 'YATOON_Square_Modifiers' ) || ! method_exists( 'YATOON_Square_Modifiers', 'confirm_addons' ) ) {
            wp_send_json_error( array( 'message' => __( 'Invalid request.', 'yatoon-booking-system' ) ) );
        }
        global $wpdb;
        $own = self::staff_has_permission( $staff_id, 'view_all_schedules' )
            ? yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d", $booking_id ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            : yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d AND staff_id = %d", $booking_id, $staff_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ( ! $own ) { wp_send_json_error( array( 'message' => __( 'Booking not found.', 'yatoon-booking-system' ) ) ); }
        $ids = isset( $_POST['modifier_ids'] ) && is_array( $_POST['modifier_ids'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['modifier_ids'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized per element.
        $result = YATOON_Square_Modifiers::confirm_addons( $booking_id, $ids );
        if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ) ); }
        wp_send_json_success( array_merge( $result, array( 'message' => __( 'Square add-ons saved.', 'yatoon-booking-system' ) ) ) );
    }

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
