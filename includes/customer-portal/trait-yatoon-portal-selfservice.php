<?php
/**
 * Customer-initiated cancel, reschedule and change-of-service.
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

trait YATOON_Portal_Selfservice {

    private function is_local_only_mode() {
        return get_option('yatoon_active_platform', 'local') === 'local';
    }

    /**
     * Stop a self-service write the connected platform cannot carry out.
     *
     * Vagaro publishes no write API for an existing appointment, so cancel,
     * reschedule and change-service have nowhere to send the change. The
     * booking list already hides these actions (can_cancel / can_reschedule are
     * false for those rows); this is the matching server-side refusal for a
     * request that arrives anyway - from a stale page, a cached list, or a
     * direct call - and it answers with the same sentence the UI shows rather
     * than a "Booking not found" from a Square lookup that was never going to
     * match a Vagaro id.
     *
     * @since 4.7.2
     */
    private function block_external_selfservice( $booking ) {
        if ( ! $booking || ! function_exists( 'yatoon_external_selfservice_blocked' ) || ! yatoon_external_selfservice_blocked( $booking ) ) {
            return;
        }
        wp_send_json_error( array(
            'code'    => 'external_selfservice_unavailable',
            'message' => function_exists( 'yatoon_external_selfservice_notice' )
                ? yatoon_external_selfservice_notice()
                : __( 'This appointment cannot be changed online. Please contact us to reschedule or cancel.', 'yatoon-booking-system' ),
        ) );
    }

    /**
     * Find the local mirror identified by either its local or external id and
     * confirm it belongs to the signed-in customer before applying platform
     * restrictions. This keeps Vagaro-backed rows locked without preventing a
     * genuinely local row from being managed on a site that also uses Vagaro.
     *
     * @param string $booking_id Local booking id or external booking id.
     * @param array  $customer   Verified portal customer session.
     * @return object|null
     */
    private function get_owned_booking_for_selfservice( $booking_id, array $customer ) {
        global $wpdb;

        $booking_id = sanitize_text_field( (string) $booking_id );
        if ( '' === $booking_id ) {
            return null;
        }

        $rows = yatoon_db_get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_bookings
             WHERE id = %d OR square_booking_id = %s
             ORDER BY id ASC
             LIMIT 2",
            absint( $booking_id ),
            $booking_id
        ) );

        foreach ( (array) $rows as $booking ) {
            if ( $this->local_customer_row_matches( $booking, $customer ) ) {
                return $booking;
            }
        }

        return null;
    }

    private function phones_match( string $phone_a, string $phone_b ) {
        $norm_a = $this->normalize_phone($phone_a);
        $norm_b = $this->normalize_phone($phone_b);
        return $norm_a && $norm_b && $norm_a === $norm_b;
    }

    /**
     * Build a verified-customer predicate for legacy local records.
     *
     * Phone values predate one canonical database representation.  The exact
     * candidates keep normal indexed records fast; the compact comparison
     * retains the established phones_match() compatibility for common legacy
     * punctuation.  Callers must still use local_customer_row_matches() before
     * returning a row, because that method remains the identity authority.
     *
     * @param array  $customer     Verified portal-session identity.
     * @param string $email_column Trusted SQL column expression.
     * @param string $phone_column Trusted SQL column expression.
     * @return array{0:string,1:array}
     */
    private function local_customer_identity_clause( array $customer, $email_column, $phone_column ) {
        $conditions = array();
        $args       = array();
        $identity   = $this->authorized_customer_identity( $customer );
        $email      = strtolower( $identity['email'] );
        $phone      = $identity['phone'];

        if ( $email !== '' ) {
            $conditions[] = "({$email_column} <> '' AND LOWER({$email_column}) = LOWER(%s))";
            $args[]       = $email;
        }

        if ( $phone ) {
            $digits = preg_replace( '/\D+/', '', $phone );
            if ( strlen( $digits ) === 11 && strpos( $digits, '1' ) === 0 ) {
                $digits = substr( $digits, 1 );
            }
            if ( strlen( $digits ) === 10 ) {
                // MySQL 5.7-compatible normalization for the punctuation that
                // has historically been accepted by normalize_phone().
                $compact = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$phone_column}, ' ', ''), '-', ''), '(', ''), ')', ''), '.', ''), '+', '')";
                // The final-four fallback is intentionally only a candidate
                // lookup for unusual legacy formatting.  It cannot authorize
                // a row: local_customer_row_matches() still requires a full
                // phones_match() before anything is returned to the browser.
                $conditions[] = "({$phone_column} <> '' AND ({$phone_column} IN (%s, %s, %s, %s) OR {$compact} IN (%s, %s) OR {$phone_column} LIKE %s))";
                array_push( $args, $phone, $digits, '1' . $digits, '+1' . $digits, $digits, '1' . $digits, '%' . substr( $digits, -4 ) . '%' );
            }
        }

        return array( $conditions ? '(' . implode( ' OR ', $conditions ) . ')' : '1=0', $args );
    }

    /**
     * Keep the existing PHP identity comparison as a defence-in-depth check
     * after an SQL identity predicate has narrowed the result set.
     */
    private function local_customer_row_matches( $row, array $customer ) {
        $customer = $this->authorized_customer_identity( $customer );
        $email_match = ! empty( $customer['email'] )
            && ! empty( $row->customer_email )
            && strtolower( (string) $row->customer_email ) === strtolower( (string) $customer['email'] );
        $phone_match = ! empty( $customer['phone'] )
            && ! empty( $row->customer_phone )
            && $this->phones_match( (string) $row->customer_phone, (string) $customer['phone'] );
        return $email_match || $phone_match;
    }

    /** Prepare an identity-scoped query without passing an empty argument list to wpdb. */
    private function prepare_local_customer_identity_query( $query, array $args ) {
        global $wpdb;
        return $args ? call_user_func_array( array( $wpdb, 'prepare' ), array_merge( array( $query ), $args ) ) : $query;
    }

    private function get_local_customer_by_phone( string $phone ) {
        global $wpdb;

        $identity = array( 'phone' => $this->normalize_phone( $phone ), 'verified_phone' => $this->normalize_phone( $phone ) );
        list( $client_where, $client_args ) = $this->local_customer_identity_clause( $identity, 'customer_email', 'customer_phone' );
        $clients = (array) yatoon_db_get_results( $this->prepare_local_customer_identity_query( "SELECT id,customer_name,customer_email,customer_phone FROM {$wpdb->prefix}yatoon_clients WHERE {$client_where} ORDER BY id DESC", $client_args ) );
        $matched = array_values( array_filter( $clients, function ( $client ) use ( $identity ) { return $this->local_customer_row_matches( $client, $identity ); } ) );
        if ( 1 === count( $matched ) ) {
            $client = $matched[0];
            return array( 'local_client_id' => absint( $client->id ), 'phone' => $identity['phone'], 'email' => sanitize_email( $client->customer_email ?? '' ), 'name' => sanitize_text_field( $client->customer_name ?: 'Valued Customer' ), 'square_id' => '', 'all_square_ids' => array(), 'local_mode' => $this->is_local_only_mode() );
        }
        if ( count( $matched ) > 1 ) { return null; }
        list( $where, $args ) = $this->local_customer_identity_clause( $identity, 'customer_email', 'customer_phone' );
        $query = "SELECT customer_name, customer_email, customer_phone
             FROM {$wpdb->prefix}yatoon_bookings
             WHERE {$where}
             ORDER BY id DESC";

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = yatoon_db_get_results( $this->prepare_local_customer_identity_query( $query, $args ) );

        foreach ($rows as $row) {
            if (!$this->phones_match($row->customer_phone ?? '', $phone)) {
                continue;
            }
            return array(
                'phone'        => $this->normalize_phone($row->customer_phone),
                'email'        => sanitize_email($row->customer_email ?? ''),
                'name'         => sanitize_text_field($row->customer_name ?: 'Valued Customer'),
                'square_id'    => null,
                'all_square_ids' => array(),
                'local_mode'   => true,
            );
        }

        return null;
    }

    private function get_local_customer_by_email( string $email ) {
        global $wpdb;
        $email = sanitize_email( $email );
        if ( ! $email ) { return null; }
        $clients = (array) yatoon_db_get_results( $wpdb->prepare(
            "SELECT id,customer_name,customer_email,customer_phone FROM {$wpdb->prefix}yatoon_clients WHERE LOWER(customer_email)=LOWER(%s) ORDER BY id DESC LIMIT 2",
            $email
        ) );
        $client = 1 === count( $clients ) ? $clients[0] : null;
        if ( $client ) {
            return array(
                'local_client_id' => absint( $client->id ),
                'phone' => $this->normalize_phone( $client->customer_phone ?? '' ),
                'email' => sanitize_email( $client->customer_email ),
                'name' => sanitize_text_field( $client->customer_name ?: 'Valued Customer' ),
                'square_id' => null,
                'all_square_ids' => array(),
                'local_mode' => $this->is_local_only_mode(),
            );
        }
        list( $where, $args ) = $this->local_customer_identity_clause( array( 'email' => $email, 'verified_email' => $email ), 'customer_email', 'customer_phone' );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and identity clause use only fixed internal column expressions.
        $rows = yatoon_db_get_results( $this->prepare_local_customer_identity_query(
            "SELECT customer_name,customer_email,customer_phone FROM {$wpdb->prefix}yatoon_bookings WHERE {$where} ORDER BY id DESC",
            $args
        ) );
        $row = null;
        foreach ( (array) $rows as $candidate ) {
            if ( $this->local_customer_row_matches( $candidate, array( 'email' => $email, 'verified_email' => $email ) ) ) {
                $row = $candidate;
                break;
            }
        }
        if ( ! $row ) { return null; }
        return array(
            'local_client_id' => 0,
            'phone'          => $this->normalize_phone( $row->customer_phone ?? '' ),
            'email'          => sanitize_email( $row->customer_email ),
            'name'           => sanitize_text_field( $row->customer_name ?: 'Valued Customer' ),
            'square_id'      => null,
            'all_square_ids' => array(),
            'local_mode'     => $this->is_local_only_mode(),
        );
    }

    private function get_local_booking_row( $booking_id, array $customer ) {
        global $wpdb;

        $booking = yatoon_db_get_row($wpdb->prepare(
            "SELECT b.*, s.name AS service_name, s.duration_minutes, st.name AS staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON b.service_id = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st ON b.staff_id = st.id
             WHERE b.id = %d
             LIMIT 1",
            intval($booking_id)
        ));

        if (!$booking) {
            return null;
        }

        if ( ! $this->local_customer_row_matches( $booking, $customer ) ) {
            return null;
        }

        return $booking;
    }

    private function get_local_booking_timezone( $booking ) {
        $snapshot = trim( (string) ( $booking->booking_timezone ?? '' ) );
        if ( $snapshot !== '' ) {
            try {
                return new DateTimeZone( $snapshot );
            } catch ( Exception $e ) {
                // Legacy rows fall back to the current location/platform zone.
            }
        }
        return yatoon_timezone( $booking->location_id ?? null, 'local' );
    }

    private function get_local_booking_group( $booking ) {
        global $wpdb;
        if ( empty( $booking->group_booking_id ) ) {
            return array( $booking );
        }
        $rows = yatoon_db_get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_bookings
             WHERE group_booking_id = %s
               AND LOWER(COALESCE(status,'')) NOT IN ('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','declined','no_show')
             ORDER BY service_order ASC, start_time ASC, id ASC",
            $booking->group_booking_id
        ) );
        return $rows ?: array( $booking );
    }

    private function local_staff_window_available( $staff_id, DateTime $start, DateTime $end, array $group_rows ) {
        global $wpdb;
        $ids = array_map( static function ( $row ) {
 return intval( $row->id );
}, $group_rows );
        $exclude = $ids ? ' AND id NOT IN (' . implode( ',', $ids ) . ')' : '';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $conflict = yatoon_db_get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}yatoon_bookings
             WHERE staff_id = %d
               AND LOWER(COALESCE(status,'')) NOT IN ('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','declined','no_show')
               AND start_time < %s AND end_time > %s {$exclude} LIMIT 1",
            intval( $staff_id ), $end->format( 'Y-m-d H:i:s' ), $start->format( 'Y-m-d H:i:s' )
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return ! $conflict && ! YATOON_Business_Hours::has_staff_time_off_conflict( $staff_id, $start, $end, $start->getTimezone() );
    }

    private function get_local_group_reschedule_slots( $booking, $date ) {
        $rows = $this->get_local_booking_group( $booking );
        $tz   = $this->get_local_booking_timezone( $booking );
        $location_id = absint( $booking->location_id ?? 0 );
        $base = $rows[0];
        $base_old = new DateTime( $base->start_time, $tz );
        $ids = array_map( static function ( $row ) {
 return intval( $row->id );
}, $rows );
        $slots = YATOON_Business_Hours::get_available_slots_for_date(
            $date, intval( $base->service_id ), intval( $base->staff_id ), $ids, $tz,
            max( 1, (int) ceil( ( ( new DateTime( $base->end_time, $tz ) )->getTimestamp() - $base_old->getTimestamp() ) / 60 ) ),
            $location_id, $base->id
        );
        if ( count( $rows ) <= 1 ) { return $slots;
        }

        $allowed = array();
        foreach ( $rows as $row ) {
            $start = new DateTime( $row->start_time, $tz );
            $end = new DateTime( $row->end_time, $tz );
            $duration = max( 1, (int) ceil( ( $end->getTimestamp() - $start->getTimestamp() ) / 60 ) );
            $offset = $start->getTimestamp() - $base_old->getTimestamp();
            $allowed[] = array( 'offset' => $offset, 'times' => array_fill_keys( array_column(
                YATOON_Business_Hours::get_available_slots_for_date( $date, intval( $row->service_id ), intval( $row->staff_id ), $ids, $tz, $duration, $location_id, $row->id ), 'datetime'
            ), true ) );
        }
        return array_values( array_filter( $slots, static function ( $slot ) use ( $allowed, $tz ) {
            $base = new DateTime( $slot['datetime'], $tz );
            foreach ( $allowed as $segment ) {
                $start = ( clone $base )->modify( $segment['offset'] . ' seconds' );
                if ( ! isset( $segment['times'][ $start->format( 'Y-m-d H:i:s' ) ] ) ) return false;
            }
            return true;
        } ) );
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: CANCEL BOOKING
    ═══════════════════════════════════════════════════════════════ */

    public function handle_cancel_booking() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');

        $customer = $this->get_customer_session();
        if (!$customer) { wp_send_json_error(array('code' => 'not_logged_in'));
        }

        $booking_id = isset($_POST['booking_id']) ? sanitize_text_field( wp_unslash( $_POST['booking_id'] ) ) : '';
        if (!$booking_id) { wp_send_json_error(array('message' => __( 'Missing booking ID', 'yatoon-booking-system' )));
        }
        $this->block_external_selfservice( $this->get_owned_booking_for_selfservice( $booking_id, $customer ) );

        if ($this->is_local_only_mode()) {
            $local = $this->get_local_booking_row($booking_id, $customer);
            if (!$local) {
                wp_send_json_error(array('message' => __('Booking not found.', 'yatoon-booking-system')));
            }

            $lock = YATOON_Change_Service_Safety::lock_for_request( $local );
            if ( is_wp_error( $lock ) ) wp_send_json_error( array( 'message' => $lock->get_error_message() ) );
            $local = $this->get_local_booking_row( $booking_id, $customer );
            if ( ! $local ) wp_send_json_error( array( 'message' => __( 'Booking not found.', 'yatoon-booking-system' ) ) );
            global $wpdb;
            $rows = empty( $local->group_booking_id ) ? array( $local ) : yatoon_db_get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE group_booking_id = %s ORDER BY start_time ASC, id ASC", $local->group_booking_id
            ) );
            if ( ! is_array( $rows ) || empty( $rows ) ) wp_send_json_error( array( 'message' => __( 'Booking not found.', 'yatoon-booking-system' ) ) );
            $active = array();
            foreach ( $rows as $row ) {
                if ( in_array( strtolower( (string) $row->status ), array( 'cancelled', 'canceled', 'cancelled_by_customer', 'cancelled_by_seller' ), true ) ) continue;
                $policy_error = YATOON_Change_Service_Safety::cancellation_error( $row );
                if ( is_wp_error( $policy_error ) ) wp_send_json_error( array( 'message' => $policy_error->get_error_message() ) );
                $active[] = $row;
            }
            if ( empty( $active ) ) wp_send_json_success( array( 'message' => __( 'This appointment is already cancelled.', 'yatoon-booking-system' ) ) );
            // One statement avoids partially cancelling a group after a DB failure.
            $ids = implode( ',', array_map( static function( $row ) { return absint( $row->id ); }, $active ) );
            $updated = yatoon_db_query( "UPDATE {$wpdb->prefix}yatoon_bookings SET status = 'cancelled' WHERE id IN ({$ids})" );
            $local = clone $active[0];

            if ( false === $updated ) {
                wp_send_json_error( array( 'message' => __( 'Could not save the cancellation. Please check the appointment status and try again.', 'yatoon-booking-system' ) ) );
            }
            $local->status = 'cancelled';
            $payload = array( 'booking' => (array) $local, 'channel' => 'customer' );
            if ( ! YATOON_Job_Queue::enqueue( 'customer_cancel_notice', $payload ) ) {
                wp_schedule_single_event( time() + 5, 'yatoon_customer_cancel_notice_fallback', array( $payload ) );
            }
            // 4.10.2: package visits and online payment, as on the manage page.
            $refund_note = class_exists( 'YATOON_Cancellation_Refunds' )
                ? YATOON_Cancellation_Refunds::after_customer_cancel( array_map( static function ( $row ) { return absint( $row->id ); }, $active ) )
                : '';

            wp_send_json_success(array('message' => trim( __('Appointment cancelled successfully.', 'yatoon-booking-system') . ' ' . $refund_note )));
        }

        // Verify this booking belongs to this customer
        $sq_booking = $this->square_api->get_booking($booking_id);
        if (is_wp_error($sq_booking) || empty($sq_booking['booking'])) {
            wp_send_json_error(array('message' => __('Booking not found.', 'yatoon-booking-system')));
        }
        $bk = $sq_booking['booking'];

        if ( ! $this->square_booking_belongs_to_customer( $bk, $customer ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to cancel this booking.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $lock_row = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id = %s ORDER BY id ASC LIMIT 1", $booking_id ) );
        if ( ! $lock_row ) $lock_row = (object) array( 'square_booking_id' => $booking_id, 'id' => $booking_id );
        $lock = YATOON_Change_Service_Safety::lock_for_request( $lock_row );
        if ( is_wp_error( $lock ) ) wp_send_json_error( array( 'message' => $lock->get_error_message() ) );
        $fresh = $this->square_api->get_booking( $booking_id );
        if ( is_wp_error( $fresh ) || empty( $fresh['booking'] ) || ! $this->square_booking_belongs_to_customer( $fresh['booking'], $customer ) ) {
            wp_send_json_error( array( 'message' => __( 'Booking not found.', 'yatoon-booking-system' ) ) );
        }
        $bk = $fresh['booking'];
        if ( in_array( strtoupper( (string) ( $bk['status'] ?? '' ) ), array( 'CANCELLED_BY_CUSTOMER', 'CANCELLED_BY_SELLER' ), true ) ) {
            wp_send_json_success( array( 'message' => __( 'This appointment is already cancelled.', 'yatoon-booking-system' ) ) );
        }
        $policy_error = YATOON_Change_Service_Safety::cancellation_error( (object) array( 'start_time' => $bk['start_at'] ?? '', 'status' => $bk['status'] ?? '' ) );
        if ( is_wp_error( $policy_error ) ) wp_send_json_error( array( 'message' => $policy_error->get_error_message() ) );
        $version = intval($bk['version'] ?? 0);
        $result  = $this->square_api->cancel_booking($booking_id, $version);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        // Update local DB too
        global $wpdb;
        $updated = yatoon_db_update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prefix . 'yatoon_bookings', // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            array('status' => 'cancelled'),
            array('square_booking_id' => $booking_id)
        );

        if ( false === $updated ) {
            wp_send_json_error( array( 'message' => __( 'Square cancelled the appointment, but the local status could not be saved. Refresh the page or contact us; do not submit another cancellation.', 'yatoon-booking-system' ) ) );
        }

        // 4.10.2: a cancelled appointment is no longer owed on its order.
        if ( class_exists( 'YATOON_Commerce' ) ) {
            foreach ( (array) yatoon_db_get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id = %s", $booking_id ) ) as $cancelled_id ) {
                YATOON_Commerce::booking_status_changed( (int) $cancelled_id, 'cancelled', 'confirmed' );
            }
        }

        // 4.10.2: package visits and online payment, as on the manage page.
        $refund_note = class_exists( 'YATOON_Cancellation_Refunds' )
            ? YATOON_Cancellation_Refunds::after_customer_cancel( array_map( 'absint', (array) yatoon_db_get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id = %s", $booking_id ) ) ) )
            : '';

        // Send cancellation notification if customer opted in
        if ( ! empty( $_POST['notify_customer'] ) && intval( $_POST['notify_customer'] ) === 1 ) {
            $local = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id = %s LIMIT 1",
                $booking_id
            ) );
            if ( $local ) {
                $payload = array( 'booking' => (array) $local, 'channel' => 'customer' );
                if ( ! YATOON_Job_Queue::enqueue( 'customer_cancel_notice', $payload ) ) {
                    wp_schedule_single_event( time() + 5, 'yatoon_customer_cancel_notice_fallback', array( $payload ) );
                }
            }
        }

        wp_send_json_success(array('message' => trim( __('Appointment cancelled successfully.', 'yatoon-booking-system') . ' ' . $refund_note )));
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: GET RESCHEDULE SLOTS
    ═══════════════════════════════════════════════════════════════ */

    public function handle_get_reschedule_slots() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');

        $customer = $this->get_customer_session();
        if (!$customer) { wp_send_json_error(array('code' => 'not_logged_in'));
        }

        $booking_id = sanitize_text_field($_POST['booking_id'] ?? '');
        $date       = sanitize_text_field($_POST['date'] ?? '');

        if (!$booking_id || !$date) {
            wp_send_json_error(array('message' => __( 'Missing parameters', 'yatoon-booking-system' )));
        }
        $this->block_external_selfservice( $this->get_owned_booking_for_selfservice( $booking_id, $customer ) );

        $result = $this->resolve_reschedule_slots( $booking_id, $customer, $date );
        if ( isset( $result['error'] ) ) {
            wp_send_json_error( array( 'message' => $result['error'] ) );
        }

        wp_send_json_success( array( 'slots' => $result['slots'], 'date' => $date ) );
    }

    /**
     * Resolve open reschedule slots for a booking + date. Shared by the
     * manual date-picker flow (handle_get_reschedule_slots) and the AI
     * reschedule assistant (handle_ai_parse_reschedule) so both read
     * availability through the exact same logic. Returns array('slots' =>
     * [...]) on success or array('error' => 'message') on failure — this
     * helper never emits JSON itself.
     */
    private function resolve_reschedule_slots( $booking_id, array $customer, $date ) {
        if ($this->is_local_only_mode()) {
            $local = $this->get_local_booking_row($booking_id, $customer);
            if (!$local) {
                return array( 'error' => __('Booking not found.', 'yatoon-booking-system') );
            }

            $slots = $this->get_local_group_reschedule_slots( $local, $date );

            if (empty($slots)) {
                return array( 'error' => __('No available times on this date. Please try another day.', 'yatoon-booking-system') );
            }

            $formatted = array();
            foreach ($slots as $slot) {
                $slot_value = is_array($slot) ? ( $slot['datetime'] ?? '' ) : $slot;
                $slot_label = is_array($slot) ? ( $slot['display'] ?? '' ) : '';
                if ( ! $slot_value ) {
                    continue;
                }
                $formatted[] = array(
                    'start_at' => str_replace( ' ', 'T', $slot_value ),
                    'display'  => $slot_label,
                    'staff_ids'=> array((string) intval($local->staff_id)),
                );
            }

            return array( 'slots' => $formatted );
        }

        // Fetch original booking to get variation & duration
        $sq_booking = $this->square_api->get_booking($booking_id);
        if (is_wp_error($sq_booking) || empty($sq_booking['booking'])) {
            return array( 'error' => __( 'Booking not found', 'yatoon-booking-system' ) );
        }
        $bk  = $sq_booking['booking'];
        $seg = $bk['appointment_segments'][0] ?? null;
        if (!$seg) {
            return array( 'error' => __( 'No segments', 'yatoon-booking-system' ) );
        }

        $variation_id = isset($seg['service_variation_id']) ? $seg['service_variation_id'] : '';
        $staff_id     = isset($seg['team_member_id']) ? $seg['team_member_id'] : null;
        $timezone     = yatoon_timezone_string();
        $tz           = new DateTimeZone($timezone);

        $start = ( new DateTime($date . ' 00:00:00', $tz) )->format('c');
        $end   = ( new DateTime($date . ' 23:59:59', $tz) )->format('c');

        $resp = null;

        // Try with original service_variation_id first
        if ($variation_id) {
            $try = $this->square_api->search_availability($variation_id, $start, $end, $staff_id);
            if (!is_wp_error($try)) {
                // Check if Square returned a "not bookable" error
                $has_not_bookable = false;
                if (!empty($try['errors'])) {
                    foreach ($try['errors'] as $err) {
                        if (isset($err['code']) && strpos($err['code'], 'NOT_BOOKABLE') !== false) {
                            $has_not_bookable = true;
                        }
                        if (isset($err['detail']) && strpos($err['detail'], 'not bookable') !== false) {
                            $has_not_bookable = true;
                        }
                    }
                }
                if (!$has_not_bookable) {
                    $resp = $try;
                }
            }
        }

        // Fallback: find any bookable service variation and use that to get available slots
        if (!$resp || empty($resp['availabilities'])) {
            // Get all services from local DB and try each one until we get slots
            global $wpdb;
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $variations = yatoon_db_get_col("SELECT square_id FROM {$wpdb->prefix}yatoon_service_options WHERE square_id != '' LIMIT 10");
            foreach ($variations as $var_id) {
                if ($var_id === $variation_id) { continue; // already tried
                }
                $try = $this->square_api->search_availability($var_id, $start, $end, $staff_id);
                if (!is_wp_error($try) && empty($try['errors']) && !empty($try['availabilities'])) {
                    $resp = $try;
                    break;
                }
            }
            // Last resort: try without staff filter
            if (!$resp || empty($resp['availabilities'])) {
                foreach ($variations as $var_id) {
                    $try = $this->square_api->search_availability($var_id, $start, $end, null);
                    if (!is_wp_error($try) && empty($try['errors']) && !empty($try['availabilities'])) {
                        $resp = $try;
                        break;
                    }
                }
            }
        }

        if (!$resp) {
            return array( 'error' => __( 'Unable to load available times. Please call us to reschedule.', 'yatoon-booking-system' ) );
        }

        $slots = array();
        foreach (( $resp['availabilities'] ?? array() ) as $av) {
            if (empty($av['start_at'])) { continue;
            }
            $t = new DateTime($av['start_at']);
            $t->setTimezone($tz);
            $slots[] = array(
                'start_at' => $av['start_at'],
                'display'  => $t->format('g:i A'),
                'staff_ids'=> array_column($av['appointment_segments'] ?? array(), 'team_member_id'),
            );
        }

        return array( 'slots' => $slots );
    }

    /**
     * Choose the real slot that best matches a loose time-of-day preference
     * or an exact HH:MM, from the already-verified list of open slots for
     * the day. Always returns a real slot from the list (never null) unless
     * the list itself is empty.
     */
    private function pick_best_reschedule_slot( array $slots, $time_pref, $exact_time ) {
        if ( empty( $slots ) ) {
            return null;
        }

        if ( $exact_time && preg_match( '/^\d{2}:\d{2}$/', $exact_time ) ) {
            list( $target_h, $target_m ) = array_map( 'intval', explode( ':', $exact_time ) );
            $target_minutes = $target_h * 60 + $target_m;
            $best = null;
            $best_diff = null;
            foreach ( $slots as $slot ) {
                $hm = $this->reschedule_slot_minutes( $slot );
                if ( null === $hm ) {
                    continue;
                }
                $diff = abs( $hm - $target_minutes );
                if ( null === $best_diff || $diff < $best_diff ) {
                    $best_diff = $diff;
                    $best = $slot;
                }
            }
            if ( $best ) {
                return $best;
            }
        }

        $ranges = array(
            'morning'   => array( 0, 720 ),     // before 12:00
            'afternoon' => array( 720, 1020 ),  // 12:00–17:00
            'evening'   => array( 1020, 1440 ), // after 17:00
        );
        if ( isset( $ranges[ $time_pref ] ) ) {
            list( $lo, $hi ) = $ranges[ $time_pref ];
            foreach ( $slots as $slot ) {
                $hm = $this->reschedule_slot_minutes( $slot );
                if ( null !== $hm && $hm >= $lo && $hm < $hi ) {
                    return $slot;
                }
            }
        }

        // "any" preference, or nothing matched the requested window — offer
        // the first open slot of the day rather than refusing outright.
        return $slots[0];
    }

    private function reschedule_slot_minutes( $slot ) {
        $start_at = is_array( $slot ) ? ( $slot['start_at'] ?? '' ) : '';
        if ( ! $start_at ) {
            return null;
        }
        try {
            $dt = new DateTime( str_replace( 'T', ' ', $start_at ) );
            return ( (int) $dt->format( 'H' ) ) * 60 + (int) $dt->format( 'i' );
        } catch ( Exception $e ) {
            return null;
        }
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: RESCHEDULE BOOKING
    ═══════════════════════════════════════════════════════════════ */

    public function handle_reschedule_booking() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');

        $customer = $this->get_customer_session();
        if (!$customer) { wp_send_json_error(array('code' => 'not_logged_in'));
        }

        $booking_id = sanitize_text_field($_POST['booking_id'] ?? '');
        $new_start  = sanitize_text_field($_POST['new_start_at'] ?? '');
        $staff_id   = sanitize_text_field($_POST['staff_id'] ?? '');

        if (!$booking_id || !$new_start) {
            wp_send_json_error(array('message' => __( 'Missing parameters', 'yatoon-booking-system' )));
        }
        $this->block_external_selfservice( $this->get_owned_booking_for_selfservice( $booking_id, $customer ) );

        if ($this->is_local_only_mode()) {
            $local = $this->get_local_booking_row($booking_id, $customer);
            if (!$local) {
                wp_send_json_error(array('message' => __('Booking not found.', 'yatoon-booking-system')));
            }

            $lock = YATOON_Change_Service_Safety::lock_for_request( $local );
            if ( is_wp_error( $lock ) ) wp_send_json_error( array( 'message' => $lock->get_error_message() ) );
            $local = $this->get_local_booking_row( $booking_id, $customer );
            if ( ! $local ) wp_send_json_error( array( 'message' => __( 'Booking not found.', 'yatoon-booking-system' ) ) );
            $rows = $this->get_local_booking_group( $local );
            foreach ( $rows as $row ) {
                $error = YATOON_Change_Service_Safety::cancellation_error( $row, 'change' );
                if ( is_wp_error( $error ) ) wp_send_json_error( array( 'message' => $error->get_error_message() ) );
            }
            $tz = $this->get_local_booking_timezone( $local );
            try {
                $new_start_dt = new DateTime( $new_start, $tz );
                if ( $new_start_dt <= new DateTime( 'now', $tz ) ) throw new RuntimeException( 'Past time' );
                $base = new DateTime( $rows[0]->start_time, $tz );
                $span = 0;
                foreach ( $rows as $row ) $span = max( $span, ( new DateTime( $row->end_time, $tz ) )->getTimestamp() - $base->getTimestamp() );
                $end = ( clone $new_start_dt )->modify( '+' . max( 60, $span ) . ' seconds' );
            } catch ( Exception $error ) {
                wp_send_json_error( array( 'message' => __( 'Please select a valid time slot.', 'yatoon-booking-system' ) ) );
            }
            $calendar_locks = YATOON_Booking_Lock::acquire( $new_start_dt, $end );
            if ( false === $calendar_locks ) wp_send_json_error( YATOON_Booking_Lock::failure_details() );
            register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $calendar_locks );
            $valid_slots = $this->get_local_group_reschedule_slots( $local, $new_start_dt->format( 'Y-m-d' ) );
            if ( ! in_array( $new_start_dt->format( 'Y-m-d H:i:s' ), array_column( $valid_slots, 'datetime' ), true ) ) {
                wp_send_json_error(array('message' => __('That time slot is no longer available. Please choose another.', 'yatoon-booking-system')));
            }

            global $wpdb;
            $rows = $this->get_local_booking_group( $local );
            $old_base = new DateTime( $rows[0]->start_time, $tz );
            yatoon_db_query( 'START TRANSACTION' );
            $ok = true;
            foreach ( $rows as $row ) {
                $old_row_start = new DateTime( $row->start_time, $tz );
                $old_row_end   = new DateTime( $row->end_time, $tz );
                $row_start = ( clone $new_start_dt )->modify( ( $old_row_start->getTimestamp() - $old_base->getTimestamp() ) . ' seconds' );
                $row_end   = ( clone $row_start )->modify( ( $old_row_end->getTimestamp() - $old_row_start->getTimestamp() ) . ' seconds' );
                if ( false === yatoon_db_update(
                    $wpdb->prefix . 'yatoon_bookings',
                    // Changing a time does not revoke an existing confirmation.
                    array( 'start_time' => $row_start->format('Y-m-d H:i:s'), 'end_time' => $row_end->format('Y-m-d H:i:s') ),
                    array( 'id' => intval( $row->id ) ), array('%s', '%s'), array('%d')
                ) ) {
                    $ok = false;
                    break;
                }
            }
            yatoon_db_query( $ok ? 'COMMIT' : 'ROLLBACK' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Transaction keywords are fixed SQL commands.
            if ( ! $ok ) { wp_send_json_error( array( 'message' => __( 'The appointment could not be rescheduled. Nothing was changed.', 'yatoon-booking-system' ) ) );
            }

            $updated = $this->get_local_booking_row($booking_id, $customer);
            if ($updated && class_exists('YATOON_Notifications')) {
                $notif = new YATOON_Notifications();
                $notif->send_reschedule_email((array) $updated);
            }

            wp_send_json_success(array(
                'message' => __('Appointment rescheduled successfully!', 'yatoon-booking-system'),
            ));
        }

        // Fetch original
        $sq_booking = $this->square_api->get_booking($booking_id);
        if (is_wp_error($sq_booking) || empty($sq_booking['booking'])) {
            wp_send_json_error(array('message' => __( 'Booking not found', 'yatoon-booking-system' )));
        }
        $bk = $sq_booking['booking'];

        if ( ! $this->square_booking_belongs_to_customer( $bk, $customer ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $lock_row = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id = %s ORDER BY id ASC LIMIT 1", $booking_id ) );
        if ( ! $lock_row ) $lock_row = (object) array( 'square_booking_id' => $booking_id, 'id' => $booking_id );
        $lock = YATOON_Change_Service_Safety::lock_for_request( $lock_row );
        if ( is_wp_error( $lock ) ) wp_send_json_error( array( 'message' => $lock->get_error_message() ) );
        $fresh = $this->square_api->get_booking( $booking_id );
        if ( is_wp_error( $fresh ) || empty( $fresh['booking'] ) || ! $this->square_booking_belongs_to_customer( $fresh['booking'], $customer ) ) wp_send_json_error( array( 'message' => __( 'Booking not found.', 'yatoon-booking-system' ) ) );
        $bk = $fresh['booking'];
        $error = YATOON_Change_Service_Safety::cancellation_error( (object) array( 'start_time' => $bk['start_at'] ?? '', 'status' => $bk['status'] ?? '' ), 'change' );
        if ( is_wp_error( $error ) ) wp_send_json_error( array( 'message' => $error->get_error_message() ) );
        try {
            if ( new DateTime( $new_start ) <= new DateTime( 'now' ) ) throw new RuntimeException( 'Past time' );
        } catch ( Exception $error ) {
            wp_send_json_error( array( 'message' => __( 'Please select a valid time slot.', 'yatoon-booking-system' ) ) );
        }

        // Build minimal update payload - only fields Square accepts on PUT /v2/bookings/:id
        $clean_segments = array();
        if (!empty($bk['appointment_segments'])) {
            foreach ($bk['appointment_segments'] as $seg) {
                $clean_seg = array(
                    'service_variation_id'      => isset($seg['service_variation_id']) ? $seg['service_variation_id'] : '',
                    'service_variation_version' => isset($seg['service_variation_version']) ? intval($seg['service_variation_version']) : 0,
                    'team_member_id'            => $staff_id ? $staff_id : ( isset($seg['team_member_id']) ? $seg['team_member_id'] : '' ),
                    'duration_minutes'          => isset($seg['duration_minutes']) ? intval($seg['duration_minutes']) : 60,
                );
                // Only include team_member_id if not empty
                if (empty($clean_seg['team_member_id'])) { unset($clean_seg['team_member_id']);
                }
                $clean_segments[] = $clean_seg;
            }
        }

        $updated_bk = array(
            'version'              => isset($bk['version']) ? intval($bk['version']) : 0,
            'start_at'             => $new_start,
            'location_id'          => isset($bk['location_id']) ? $bk['location_id'] : get_option('yatoon_square_location_id'),
            'appointment_segments' => $clean_segments,
        );
        if (!empty($bk['customer_id'])) {
            $updated_bk['customer_id'] = $bk['customer_id'];
        }
        // Another staff member keeps every service and its minutes (Square add-on time included).
        if ( yatoon_square_segments_unchanged( $bk['appointment_segments'] ?? array(), $clean_segments ) ) {
            unset( $updated_bk['appointment_segments'] );
        }

        $result = $this->square_api->update_booking($booking_id, $updated_bk);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        // Update local DB
        $timezone = yatoon_timezone_string();
        $tz       = new DateTimeZone($timezone);
        $start_dt = new DateTime($new_start);
        $start_dt->setTimezone($tz);
        $end_dt   = clone $start_dt;
        $total_min = array_sum(array_column($bk['appointment_segments'] ?? array(), 'duration_minutes'));
        $end_dt->modify("+{$total_min} minutes");

        global $wpdb;
        $local_saved = yatoon_db_update($wpdb->prefix . 'yatoon_bookings', array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            'start_time' => $start_dt->format('Y-m-d H:i:s'),
            'end_time'   => $end_dt->format('Y-m-d H:i:s'),
            'status'     => 'confirmed',
        ), array('square_booking_id' => $booking_id));

        if ( false === $local_saved ) {
            wp_send_json_error( array( 'message' => __( 'The appointment could not be rescheduled locally. Please refresh and contact us if the time changed in the external booking system.', 'yatoon-booking-system' ) ) );
        }

        // Send reschedule notification if customer opted in
        if ( ! empty( $_POST['notify_customer'] ) && intval( $_POST['notify_customer'] ) === 1 ) {
            $local = yatoon_db_get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id = %s LIMIT 1",
                $booking_id
            ) );
            if ( $local ) {
                if ( class_exists( 'YATOON_Notifications' ) ) {
                    $notif = new YATOON_Notifications();
                    $notif->send_reschedule_email( $local );
                }
                if ( class_exists( 'YATOON_WhatsApp' ) ) { YATOON_WhatsApp::send_reschedule( $local );
                }
            }
        }

        wp_send_json_success(array(
            'message' => __('Appointment rescheduled successfully!', 'yatoon-booking-system'),
        ));
    }

    private function square_booking_belongs_to_customer( array $booking, array $customer ) {
        if ( ! empty( $customer['needs_profile_completion'] ) ) { return false; }
        $customer_id = sanitize_text_field( $booking['customer_id'] ?? '' );
        $ids = array_values( array_unique( array_filter( array_map( 'sanitize_text_field', (array) ( $customer['all_square_ids'] ?? array() ) ) ) ) );
        if ( ! empty( $customer['square_id'] ) && ! in_array( $customer['square_id'], $ids, true ) ) { $ids[] = sanitize_text_field( $customer['square_id'] ); }
        if ( $customer_id ) { return in_array( $customer_id, $ids, true ); }

        global $wpdb;
        $mirror = yatoon_db_get_row( $wpdb->prepare( "SELECT customer_email,customer_phone FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id=%s LIMIT 1", sanitize_text_field( $booking['id'] ?? '' ) ) );
        if ( ! $mirror ) { return false; }
        return $this->local_customer_row_matches( $mirror, $customer );
    }

    private function get_change_service_context( $booking_id, array $customer ) {
        if ( '1' !== (string) get_option( 'yatoon_portal_change_service_enabled', '1' ) ) {
            return new WP_Error( 'disabled', __( 'Online service changes are disabled.', 'yatoon-booking-system' ) );
        }
        $cutoff = max( 0, absint( get_option( 'yatoon_manage_min_hours_before', 2 ) ) );
        if ( $this->is_local_only_mode() ) {
            $row = $this->get_local_booking_row( $booking_id, $customer );
            if ( ! $row || ! empty( $row->group_booking_id ) ) { return new WP_Error( 'not_editable', __( 'This appointment cannot be changed online.', 'yatoon-booking-system' ) ); }
            if ( ! in_array( sanitize_key( $row->payment_status ?? '' ), array( '', 'unpaid', 'pending' ), true ) ) { return new WP_Error( 'payment_locked', __( 'Paid or deposit appointments must be changed by the salon.', 'yatoon-booking-system' ) ); }
            $policy = YATOON_Change_Service_Safety::cancellation_error( $row, 'change' );
            if ( is_wp_error( $policy ) ) return $policy;
            $tz = $this->get_local_booking_timezone( $row );
            if ( new DateTime( $row->start_time, $tz ) <= ( new DateTime( 'now', $tz ) )->modify( "+{$cutoff} hours" ) ) { return new WP_Error( 'cutoff', __( 'This appointment is too close to its start time to change online.', 'yatoon-booking-system' ) ); }
            return array( 'mode' => 'local', 'local' => $row, 'timezone' => $tz );
        }

        $result = $this->square_api->get_booking( sanitize_text_field( $booking_id ) );
        $booking = ! is_wp_error( $result ) ? (array) ( $result['booking'] ?? array() ) : array();
        if ( ! $booking || ! $this->square_booking_belongs_to_customer( $booking, $customer ) || 1 !== yatoon_square_main_segment_count( $booking['appointment_segments'] ?? array() ) ) {
            return new WP_Error( 'not_editable', __( 'This appointment cannot be changed online.', 'yatoon-booking-system' ) );
        }
        global $wpdb;
        $mirror = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id=%s ORDER BY id ASC LIMIT 1", sanitize_text_field( $booking_id ) ) );
        if ( ! $mirror ) { return new WP_Error( 'not_synced', __( 'This Square appointment must be changed by the salon because its local payment record is unavailable.', 'yatoon-booking-system' ) ); }
        if ( ! in_array( sanitize_key( $mirror->payment_status ?? '' ), array( '', 'unpaid', 'pending' ), true ) ) { return new WP_Error( 'payment_locked', __( 'Paid or deposit appointments must be changed by the salon.', 'yatoon-booking-system' ) ); }
        $policy = YATOON_Change_Service_Safety::cancellation_error( (object) array( 'start_time' => $booking['start_at'] ?? '', 'status' => $booking['status'] ?? '' ), 'change' );
        if ( is_wp_error( $policy ) ) return $policy;
        $tz = yatoon_timezone();
        if ( new DateTime( $booking['start_at'] ?? 'now', new DateTimeZone( 'UTC' ) ) <= ( new DateTime( 'now', new DateTimeZone( 'UTC' ) ) )->modify( "+{$cutoff} hours" ) ) { return new WP_Error( 'cutoff', __( 'This appointment is too close to its start time to change online.', 'yatoon-booking-system' ) ); }
        return array( 'mode' => 'square', 'booking' => $booking, 'local' => $mirror, 'timezone' => $tz );
    }

    /**
     * The appointment's own start time, offered again when the new service still fits for the same staff member.
     *
     * Square's availability search counts the appointment being changed as busy, so its own time would
     * never be listed. The staff member must be able to do the new service. A shorter or equal service
     * always fits in the time it already holds; a longer one only when the extra minutes stay inside the
     * salon's and the staff member's hours and no other appointment of that staff member sits in them
     * (Square still has the last word when the change is saved).
     *
     * @param array|null $choice The new service choice; the staff member's own length for it is used.
     * @return array|null start_at (ISO 8601), team_member_id and display, or null.
     */
    private function change_own_slot( array $context, $date, $new_minutes, $choice = null ) {
        if ( 'square' !== ( $context['mode'] ?? '' ) || empty( $context['booking']['start_at'] ) || empty( $context['local']->id ) ) { return null; }
        $booking = (array) $context['booking'];
        $segments = array_values( (array) ( $booking['appointment_segments'] ?? array() ) );
        $member = sanitize_text_field( ( (array) ( $segments[0] ?? array() ) )['team_member_id'] ?? '' );
        // The service and the add-ons booked after it by the same staff member are one held window.
        $held = 0;
        foreach ( $segments as $segment ) {
            $segment = (array) $segment;
            if ( (string) ( $segment['team_member_id'] ?? '' ) !== $member ) { break; }
            $held += max( 0, (int) ( $segment['duration_minutes'] ?? 0 ) );
        }
        $new_minutes = max( 0, (int) $new_minutes );
        if ( '' === $member || ! $held || ! $new_minutes ) { return null; }
        try {
            $start = new DateTime( $booking['start_at'] );
            $start->setTimezone( $context['timezone'] );
        } catch ( Exception $error ) { return null; }
        if ( $start->format( 'Y-m-d' ) !== $date || $start <= new DateTime( 'now', $context['timezone'] ) ) { return null; }
        global $wpdb;
        $local_staff = absint( yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE square_id=%s AND is_active=1 AND is_bookable=1 LIMIT 1", $member ) ) );
        $service_id = absint( is_array( $choice ) ? ( $choice['service_id'] ?? 0 ) : ( $context['local']->service_id ?? 0 ) );
        if ( is_array( $choice ) ) {
            // Same staff member only when they do the new service; their own length for it counts.
            if ( ! $local_staff || ! YATOON_Business_Hours::staff_can_perform_service( $service_id, $local_staff ) ) { return null; }
            $new_minutes = max( 1, (int) YATOON_Business_Hours::get_staff_service_duration( $service_id, $local_staff, $new_minutes, $this->change_choice_option_ids( $choice ) ) );
        }
        if ( $new_minutes > $held ) {
            if ( ! $local_staff ) { return null; }
            $extra_from = ( clone $start )->modify( '+' . $held . ' minutes' );
            $extra_to = ( clone $start )->modify( '+' . $new_minutes . ' minutes' );
            $staff_day = class_exists( 'YATOON_Schedule_Repository' ) ? YATOON_Schedule_Repository::get_staff_day_hours( $local_staff, $start->format( 'Y-m-d' ) ) : null;
            if ( is_wp_error( $staff_day ) ) { return null; }
            if ( ! YATOON_Business_Hours::window_fits_day_hours( YATOON_Business_Hours::get_day_hours( $start->format( 'Y-m-d' ), $context['timezone'] ), $start, $extra_to )
                || ( null !== $staff_day && ! YATOON_Business_Hours::window_fits_day_hours( $staff_day, $start, $extra_to ) )
                || YATOON_Business_Hours::has_staff_time_off_conflict( $local_staff, $extra_from, $extra_to, $context['timezone'] ) ) { return null; }
            if ( YATOON_Business_Hours::staff_has_buffered_conflict( $local_staff, $service_id, $extra_from, $extra_to, absint( $context['local']->id ) ) ) { return null; }
        }
        return array( 'start_at' => $booking['start_at'], 'team_member_id' => $member, 'display' => $start->format( 'g:i A' ) );
    }

    private function resolve_change_service_choice( $service_id, $option_id = 0, array $addon_ids = array() ) {
        global $wpdb;
        $service = yatoon_db_get_row( $wpdb->prepare( "SELECT id,name,price,duration_minutes,square_id FROM {$wpdb->prefix}yatoon_services WHERE id=%d AND is_active=1 AND is_addon_only=0 LIMIT 1", absint( $service_id ) ) );
        if ( ! $service ) { return null; }
        $option = null;
        if ( $option_id ) {
            $option = yatoon_db_get_row( $wpdb->prepare( "SELECT id,name,duration_minutes,price_modifier,square_id,square_version,group_name FROM {$wpdb->prefix}yatoon_service_options WHERE id=%d AND service_id=%d AND COALESCE(group_name,'')<>'Add-on' LIMIT 1", absint( $option_id ), absint( $service_id ) ) );
            if ( ! $option ) { return null; }
        }
        // Add-ons add their own price and minutes, exactly as on the booking page.
        $addons = array();
        $addon_ids = array_values( array_unique( array_filter( array_map( 'absint', $addon_ids ) ) ) );
        if ( $addon_ids ) {
            $marks = implode( ',', array_fill( 0, count( $addon_ids ), '%d' ) );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $marks is a list of %d placeholders.
            $addons = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d AND group_name='Add-on' AND id IN ({$marks}) ORDER BY sort_order ASC,id ASC", array_merge( array( absint( $service_id ) ), $addon_ids ) ) );
            if ( count( $addons ) !== count( $addon_ids ) ) { return null; }
        }
        $main_duration = (int) ( $option->duration_minutes ?? 0 ) > 0 ? (int) $option->duration_minutes : (int) $service->duration_minutes;
        $addon_minutes = 0;
        $addon_price = 0.0;
        $addon_names = array();
        $sorted = array();
        foreach ( $addons as $addon ) {
            $addon_minutes += max( 0, (int) $addon->duration_minutes );
            $addon_price += (float) $addon->price_modifier;
            $addon_names[] = (string) $addon->name;
            $sorted[] = absint( $addon->id );
        }
        sort( $sorted, SORT_NUMERIC );
        $name = $service->name . ( $option && strtolower( $option->name ) !== strtolower( $service->name ) ? ' – ' . $option->name : '' );
        if ( $addon_names ) { $name .= ' + ' . implode( ' + ', $addon_names ); }
        return array(
            'service_id' => (int) $service->id, 'option_id' => (int) ( $option->id ?? 0 ),
            'addon_ids' => $sorted,
            'name' => sanitize_text_field( $name ),
            'duration' => max( 5, $main_duration + $addon_minutes ), 'price' => max( 0, (float) $service->price + (float) ( $option->price_modifier ?? 0 ) + $addon_price ),
            'variation_id' => sanitize_text_field( $option->square_id ?? $service->square_id ),
            'variation_version' => absint( $option->square_version ?? 0 ),
        );
    }

    /** Add-ons posted with a portal service change: a sorted id list, or a WP_Error. */
    private function posted_change_addon_ids() {
        if ( ! class_exists( 'YATOON_Manage_Service_Catalog' ) ) { return array(); }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the calling handler verified the portal nonce.
        $raw = isset( $_POST['addon_ids'] ) ? map_deep( wp_unslash( $_POST['addon_ids'] ), 'sanitize_text_field' ) : array();
        return YATOON_Manage_Service_Catalog::normalize_addon_ids( $raw );
    }

    /** All option ids of a portal choice: the variation first, then add-ons. */
    private function change_choice_option_ids( array $choice ) {
        return array_values( array_filter( array_merge( array( absint( $choice['option_id'] ?? 0 ) ), array_map( 'absint', (array) ( $choice['addon_ids'] ?? array() ) ) ) ) );
    }

    /** The customer agreed that add-ons chosen in Square go when the service changes. */
    private function posted_square_addons_confirmed() {
        return ! empty( $_POST['confirm_square_addons'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the calling handler verifies the nonce.
    }

    /** Rules for a changed portal selection: option groups, add-ons offered online, Square modifiers. */
    private function change_choice_error( array $context, array $choice, $committing = true ) {
        if ( ! class_exists( 'YATOON_Manage_Service_Catalog' ) ) { return null; }
        $local = $context['local'] ?? null;
        if ( $local && class_exists( 'YATOON_Service_Pricing' ) ) {
            $ids = $this->change_choice_option_ids( $choice );
            sort( $ids, SORT_NUMERIC );
            $requested = absint( $choice['service_id'] ) . ':' . implode( ',', $ids );
            $square_recorded = YATOON_Manage_Service_Catalog::booking_has_square_modifier( $local->id );
            if ( $square_recorded ) {
                // Add-ons recorded from Square are not part of what the customer picks here.
                $own = array_values( array_filter( array_merge( array( YATOON_Manage_Service_Catalog::current_main_option_id( $local->id ) ), YATOON_Manage_Service_Catalog::current_addon_ids( $local->id ) ) ) );
                sort( $own, SORT_NUMERIC );
                $same = absint( $local->service_id ) . ':' . implode( ',', $own ) === $requested;
            } else {
                $same = YATOON_Service_Pricing::selection_signature( $local->id ) === $requested;
            }
            if ( $same ) { return null; }
            if ( $committing && $square_recorded && ! $this->posted_square_addons_confirmed() ) {
                return new WP_Error( 'square_addons_confirm', yatoon_square_addons_confirm_message() );
            }
        }
        $valid = YATOON_Manage_Service_Catalog::validate_selection( $choice['service_id'], $choice['option_id'], (array) $choice['addon_ids'] );
        return is_wp_error( $valid ) ? $valid : null;
    }

    /** Square segments for the add-ons of a choice that are booked as their own Square service. */
    private function change_choice_addon_segments( array $choice, $team_member_id ) {
        global $wpdb;
        $ids = array_map( 'absint', (array) ( $choice['addon_ids'] ?? array() ) );
        if ( ! $ids ) { return array(); }
        $marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $marks is a list of %d placeholders.
        $rows = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d AND group_name='Add-on' AND id IN ({$marks}) ORDER BY sort_order ASC,id ASC", array_merge( array( absint( $choice['service_id'] ) ), $ids ) ) );
        $segments = array();
        foreach ( $rows as $row ) {
            $segment = $this->square_api->booking_addon_segment( $row, (string) $team_member_id );
            if ( is_wp_error( $segment ) ) { return $segment; }
            if ( $segment ) { $segments[] = $segment; }
        }
        return $segments;
    }

    /**
     * A visit with several services is changed in the full service editor (one row per service,
     * each with its own add-ons and staff member), the same one the appointment's manage page
     * uses. This returns a link to it for the signed-in customer's own appointment, opened on
     * that editor, with a way back to My Appointments.
     */

    public function handle_get_change_service_options() {
        check_ajax_referer( 'yatoon_portal_nonce', 'nonce' );
        $customer = $this->get_customer_session();
        if ( ! $customer ) { wp_send_json_error( array( 'code' => 'not_logged_in' ) ); }
        $booking_id = sanitize_text_field( wp_unslash( $_POST['booking_id'] ?? '' ) );
        $this->block_external_selfservice( $this->get_owned_booking_for_selfservice( $booking_id, $customer ) );
        $context = $this->get_change_service_context( $booking_id, $customer );
        if ( is_wp_error( $context ) ) { wp_send_json_error( array( 'message' => $context->get_error_message() ) ); }
        global $wpdb;
        $services = yatoon_db_get_results( "SELECT id,name,price,duration_minutes,square_id FROM {$wpdb->prefix}yatoon_services WHERE is_active=1 AND is_addon_only=0 ORDER BY sort_order ASC,name ASC" );
        $choices = array();
        foreach ( (array) $services as $service ) {
            $options = yatoon_db_get_results( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d AND COALESCE(group_name,'')<>'Add-on' ORDER BY sort_order ASC,id ASC", $service->id ) );
            if ( ! $options ) { $options = array( (object) array( 'id' => 0 ) ); }
            foreach ( $options as $option ) {
                $choice = $this->resolve_change_service_choice( $service->id, $option->id );
                if ( ! $choice || ( 'square' === $context['mode'] && ! $choice['variation_id'] ) ) { continue; }
                $choices[] = array_merge( $choice, array( 'price_label' => YATOON_Tax::format_money( $choice['price'] ) ) );
            }
        }
        $current = array( 'service_id' => 0, 'option_id' => 0, 'addon_ids' => array() );
        if ( ! empty( $context['local'] ) && class_exists( 'YATOON_Manage_Service_Catalog' ) ) {
            $current = array(
                'service_id' => (int) $context['local']->service_id,
                'option_id'  => YATOON_Manage_Service_Catalog::current_main_option_id( $context['local']->id ),
                'addon_ids'  => YATOON_Manage_Service_Catalog::current_addon_ids( $context['local']->id ),
                'addon_labels' => (object) YATOON_Manage_Service_Catalog::current_addon_labels( $context['local']->id ),
            );
        }
        wp_send_json_success( array(
            'choices' => $choices,
            'mode'    => $context['mode'],
            'addons'  => class_exists( 'YATOON_Manage_Service_Catalog' ) ? (object) YATOON_Manage_Service_Catalog::addon_catalog() : (object) array(),
            'current' => $current,
            // Add-ons chosen in Square cannot be read here: the page warns before they are replaced.
            'square_addons' => function_exists( 'yatoon_square_native_addon_state' ) ? yatoon_square_native_addon_state( ! empty( $context['local'] ) ? array( $context['local'] ) : array() ) : array( 'possible' => false, 'names' => array() ),
        ) );
    }

    public function handle_get_change_service_slots() {
        check_ajax_referer( 'yatoon_portal_nonce', 'nonce' );
        $customer = $this->get_customer_session();
        if ( ! $customer ) { wp_send_json_error( array( 'code' => 'not_logged_in' ) ); }
        $booking_id = sanitize_text_field( wp_unslash( $_POST['booking_id'] ?? '' ) );
        $date = sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) );
        $this->block_external_selfservice( $this->get_owned_booking_for_selfservice( $booking_id, $customer ) );
        $addon_ids = $this->posted_change_addon_ids();
        if ( is_wp_error( $addon_ids ) ) { wp_send_json_error( array( 'message' => $addon_ids->get_error_message() ) ); }
        $choice = $this->resolve_change_service_choice( absint( $_POST['service_id'] ?? 0 ), absint( $_POST['option_id'] ?? 0 ), $addon_ids );
        $context = $this->get_change_service_context( $booking_id, $customer );
        if ( is_wp_error( $context ) || ! $choice || ! yatoon_is_valid_date( $date ) ) { wp_send_json_error( array( 'message' => is_wp_error( $context ) ? $context->get_error_message() : __( 'Invalid service or date.', 'yatoon-booking-system' ) ) ); }
        $choice_error = $this->change_choice_error( $context, $choice, false );
        if ( is_wp_error( $choice_error ) ) { wp_send_json_error( array( 'message' => $choice_error->get_error_message() ) ); }
        $slots = array();
        if ( 'local' === $context['mode'] ) {
            global $wpdb;
            $staff_ids = yatoon_db_get_col( $wpdb->prepare( "SELECT s.id FROM {$wpdb->prefix}yatoon_staff s INNER JOIN {$wpdb->prefix}yatoon_staff_services ss ON ss.staff_id=s.id WHERE ss.service_id=%d AND s.is_active=1 AND s.is_bookable=1 ORDER BY s.sort_order,s.name", $choice['service_id'] ) );
            if ( ! $staff_ids ) { $staff_ids = yatoon_db_get_col( "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order,name" ); }
            $by_time = array();
            foreach ( array_map( 'absint', $staff_ids ) as $staff_id ) {
                $staff_duration = YATOON_Business_Hours::get_staff_service_duration( $choice['service_id'], $staff_id, $choice['duration'], $this->change_choice_option_ids( $choice ) );
                foreach ( YATOON_Business_Hours::get_available_slots_for_date( $date, $choice['service_id'], $staff_id, $context['local']->id, $context['timezone'], $staff_duration, absint( $context['local']->location_id ?? 0 ) ) as $slot ) {
                    $key = $slot['datetime'];
                    if ( ! isset( $by_time[ $key ] ) ) { $by_time[ $key ] = array( 'start_at' => str_replace( ' ', 'T', $key ), 'display' => $slot['display'], 'staff_ids' => array() ); }
                    $by_time[ $key ]['staff_ids'][] = (string) $staff_id;
                }
            }
            $slots = array_values( $by_time );
        } else {
            $tz = $context['timezone'];
            $start = ( new DateTime( $date . ' 00:00:00', $tz ) )->format( 'c' );
            $end = ( new DateTime( $date . ' 23:59:59', $tz ) )->format( 'c' );
            // Add-ons booked as their own Square service must fit right after the main service.
            $addon_segments = $this->change_choice_addon_segments( $choice, '' );
            if ( is_wp_error( $addon_segments ) ) { wp_send_json_error( array( 'message' => $addon_segments->get_error_message() ) ); }
            if ( $addon_segments ) {
                $search = array( array( 'variation_id' => $choice['variation_id'] ) );
                foreach ( $addon_segments as $addon_segment ) { $search[] = array( 'variation_id' => $addon_segment['service_variation_id'] ); }
                $response = $this->square_api->search_availability_multi_segment( $search, $start, $end );
            } else {
                $response = $this->square_api->search_availability( $choice['variation_id'], $start, $end, null );
            }
            if ( is_wp_error( $response ) ) { wp_send_json_error( array( 'message' => $response->get_error_message() ) ); }
            foreach ( (array) ( $response['availabilities'] ?? array() ) as $availability ) {
                if ( empty( $availability['start_at'] ) ) { continue; }
                $display = new DateTime( $availability['start_at'] ); $display->setTimezone( $tz );
                $slots[] = array( 'start_at' => $availability['start_at'], 'display' => $display->format( 'g:i A' ), 'staff_ids' => array_values( array_filter( array_column( (array) ( $availability['appointment_segments'] ?? array() ), 'team_member_id' ) ) ) );
            }
            // The appointment's own time stays available when the new service still fits there.
            $own = $this->change_own_slot( $context, $date, $choice['duration'], $choice );
            if ( $own ) {
                $found = false;
                foreach ( $slots as $index => $slot ) {
                    if ( strtotime( $slot['start_at'] ) === strtotime( $own['start_at'] ) ) {
                        $found = true;
                        if ( ! in_array( $own['team_member_id'], $slot['staff_ids'], true ) ) { $slots[ $index ]['staff_ids'][] = $own['team_member_id']; }
                        break;
                    }
                }
                if ( ! $found ) {
                    $slots[] = array( 'start_at' => $own['start_at'], 'display' => $own['display'], 'staff_ids' => array( $own['team_member_id'] ) );
                    usort( $slots, static function ( $a, $b ) { return strtotime( $a['start_at'] ) <=> strtotime( $b['start_at'] ); } );
                }
            }
        }
        wp_send_json_success( array( 'slots' => $slots, 'choice' => $choice ) );
    }

    public function handle_change_booking_service() {
        check_ajax_referer( 'yatoon_portal_nonce', 'nonce' );
        $customer = $this->get_customer_session();
        if ( ! $customer ) { wp_send_json_error( array( 'code' => 'not_logged_in' ) ); }
        $booking_id = sanitize_text_field( wp_unslash( $_POST['booking_id'] ?? '' ) );
        $this->block_external_selfservice( $this->get_owned_booking_for_selfservice( $booking_id, $customer ) );
        $new_start = sanitize_text_field( wp_unslash( $_POST['new_start_at'] ?? '' ) );
        $staff_id = sanitize_text_field( wp_unslash( $_POST['staff_id'] ?? '' ) );
        $addon_ids = $this->posted_change_addon_ids();
        if ( is_wp_error( $addon_ids ) ) { wp_send_json_error( array( 'message' => $addon_ids->get_error_message() ) ); }
        $choice = $this->resolve_change_service_choice( absint( $_POST['service_id'] ?? 0 ), absint( $_POST['option_id'] ?? 0 ), $addon_ids );
        $context = $this->get_change_service_context( $booking_id, $customer );
        if ( is_wp_error( $context ) || ! $choice || ! $new_start || ! $staff_id ) { wp_send_json_error( array( 'message' => is_wp_error( $context ) ? $context->get_error_message() : __( 'Please select a service and available time.', 'yatoon-booking-system' ) ) ); }
        $lock = YATOON_Change_Service_Safety::lock_for_request( $context['local'] );
        if ( is_wp_error( $lock ) ) wp_send_json_error( array( 'message' => $lock->get_error_message() ) );
        $context = $this->get_change_service_context( $booking_id, $customer );
        if ( is_wp_error( $context ) ) wp_send_json_error( array( 'message' => $context->get_error_message() ) );
        $choice_error = $this->change_choice_error( $context, $choice );
        if ( is_wp_error( $choice_error ) ) wp_send_json_error( array( 'message' => $choice_error->get_error_message(), 'code' => $choice_error->get_error_code() ) );
        $option_ids = $this->change_choice_option_ids( $choice );
        try {
            $target_start = new DateTime( $new_start, $context['timezone'] );
            if ( $target_start <= new DateTime( 'now', $context['timezone'] ) ) throw new RuntimeException( 'Past time' );
            $target_end = ( clone $target_start )->modify( '+' . $choice['duration'] . ' minutes' );
        } catch ( Exception $error ) {
            wp_send_json_error( array( 'message' => __( 'Please select a valid time slot.', 'yatoon-booking-system' ) ) );
        }
        $calendar_locks = YATOON_Booking_Lock::acquire( $target_start, $target_end );
        if ( false === $calendar_locks ) wp_send_json_error( YATOON_Booking_Lock::failure_details() );
        register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $calendar_locks );
        global $wpdb;
        if ( ! YATOON_Change_Service_Safety::booking_storage_is_transactional() ) {
            wp_send_json_error( array( 'message' => __( 'Online changes require transactional booking storage. Please contact the salon.', 'yatoon-booking-system' ) ) );
        }
        // Check before any Square update so a local price state failure leaves both copies unchanged.
        if ( ! YATOON_Service_Pricing::square_price_column_exists()
            && 2 === YATOON_Service_Pricing::replacement_price_state( $choice['service_id'], $option_ids ) ) {
            $sorted_ids = $option_ids;
            sort( $sorted_ids, SORT_NUMERIC );
            $selection = absint( $choice['service_id'] ) . ':' . implode( ',', $sorted_ids );
            if ( YATOON_Service_Pricing::selection_signature( $context['local']->id ) !== $selection ) {
                wp_send_json_error( array( 'message' => __( 'This service cannot be chosen online right now. Please contact the salon to change to it.', 'yatoon-booking-system' ) ) );
            }
        }
        $price = class_exists( 'YATOON_Tax' ) ? YATOON_Tax::payable_total( $choice['price'], $choice['service_id'] ) : $choice['price'];
        // A tip already on the visit stays with it; the tax columns follow the new price.
        $price += ! empty( $context['local'] ) ? max( 0, (float) ( $context['local']->tip_amount ?? 0 ) ) : 0;
        $tax_fields = class_exists( 'YATOON_Tax' ) ? (array) YATOON_Tax::booking_fields( $choice['price'], $choice['service_id'] ) : array();
        if ( 'local' === $context['mode'] ) {
            $staff_id = absint( $staff_id );
            if ( ! $staff_id || ! (int) yatoon_db_get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_staff WHERE id=%d AND is_active=1 AND is_bookable=1", $staff_id ) ) ) {
                wp_send_json_error( array( 'message' => __( 'That employee is not available for the selected service.', 'yatoon-booking-system' ) ) );
            }
            $assigned_count = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_staff_services WHERE service_id=%d", $choice['service_id'] ) );
            if ( $assigned_count && ! (int) yatoon_db_get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_staff_services WHERE service_id=%d AND staff_id=%d", $choice['service_id'], $staff_id ) ) ) { wp_send_json_error( array( 'message' => __( 'That employee is not available for the selected service.', 'yatoon-booking-system' ) ) ); }
            $effective_duration = YATOON_Business_Hours::get_staff_service_duration( $choice['service_id'], $staff_id, $choice['duration'], $option_ids );
            $start = new DateTime( $new_start, $context['timezone'] );
            $valid = YATOON_Business_Hours::get_available_slots_for_date( $start->format( 'Y-m-d' ), $choice['service_id'], $staff_id, $context['local']->id, $context['timezone'], $effective_duration, absint( $context['local']->location_id ?? 0 ) );
            if ( ! in_array( $start->format( 'Y-m-d H:i:s' ), array_column( $valid, 'datetime' ), true ) ) { wp_send_json_error( array( 'message' => __( 'That time is no longer available.', 'yatoon-booking-system' ) ) ); }
            $end = ( clone $start )->modify( '+' . $effective_duration . ' minutes' );
            $ok = YATOON_Change_Service_Safety::replace_booking_selection(
                $context['local']->id,
                // Keep the approval state, including genuinely pending visits.
                array_merge( array( 'service_id' => $choice['service_id'], 'staff_id' => $staff_id, 'start_time' => $start->format('Y-m-d H:i:s'), 'end_time' => $end->format('Y-m-d H:i:s'), 'total_price' => $price ), $tax_fields ),
                array_merge( array( '%d','%d','%s','%s','%f' ), $this->change_tax_formats( $tax_fields ) ), $option_ids
            );
            if ( ! $ok ) wp_send_json_error( array( 'message' => __( 'The service change could not be saved. Please refresh the appointment before trying again.', 'yatoon-booking-system' ) ) );
        } else {
            $date = new DateTime( $new_start ); $date->setTimezone( $context['timezone'] );
            $day_start = ( new DateTime( $date->format( 'Y-m-d' ) . ' 00:00:00', $context['timezone'] ) )->format( 'c' );
            $day_end = ( new DateTime( $date->format( 'Y-m-d' ) . ' 23:59:59', $context['timezone'] ) )->format( 'c' );
            $addon_segments = $this->change_choice_addon_segments( $choice, $staff_id );
            if ( is_wp_error( $addon_segments ) ) { wp_send_json_error( array( 'message' => $addon_segments->get_error_message() ) ); }
            if ( $addon_segments ) {
                $search = array( array( 'variation_id' => $choice['variation_id'], 'team_member_id' => $staff_id ) );
                foreach ( $addon_segments as $addon_segment ) { $search[] = array( 'variation_id' => $addon_segment['service_variation_id'], 'team_member_id' => $staff_id ); }
                $availability = $this->square_api->search_availability_multi_segment( $search, $day_start, $day_end );
            } else {
                $availability = $this->square_api->search_availability( $choice['variation_id'], $day_start, $day_end, $staff_id );
            }
            $valid = false;
            foreach ( (array) ( is_wp_error( $availability ) ? array() : ( $availability['availabilities'] ?? array() ) ) as $slot ) { if ( ! empty( $slot['start_at'] ) && strtotime( $slot['start_at'] ) === strtotime( $new_start ) ) { $valid = true; break; } }
            if ( ! $valid ) {
                // The appointment's own time is not in Square's list, since the appointment itself holds it.
                $own = $this->change_own_slot( $context, $date->format( 'Y-m-d' ), $choice['duration'], $choice );
                $valid = $own && strtotime( $own['start_at'] ) === strtotime( $new_start ) && (string) $own['team_member_id'] === (string) $staff_id;
            }
            if ( ! $valid ) { wp_send_json_error( array( 'message' => __( 'That time is no longer available.', 'yatoon-booking-system' ) ) ); }
            if ( ! $choice['variation_version'] ) { $catalog = $this->square_api->get_catalog_object( $choice['variation_id'] ); $choice['variation_version'] = absint( $catalog['object']['version'] ?? 0 ); }
            $local_staff = absint( yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE square_id=%s AND is_active=1 AND is_bookable=1 LIMIT 1", $staff_id ) ) );
            if ( ! $local_staff ) wp_send_json_error( array( 'message' => __( 'That employee is not available for the selected service.', 'yatoon-booking-system' ) ) );
            $effective_duration = YATOON_Business_Hours::get_staff_service_duration( $choice['service_id'], $local_staff, $choice['duration'], $option_ids );
            $booking = $context['booking'];
            // Add-ons with their own Square service get their own segment; the main one keeps the rest.
            $addon_square_minutes = array_sum( array_map( static function ( $addon_segment ) { return max( 0, (int) ( $addon_segment['duration_minutes'] ?? 0 ) ); }, $addon_segments ) );
            $segment = array( 'service_variation_id' => $choice['variation_id'], 'team_member_id' => $staff_id, 'duration_minutes' => max( 5, $effective_duration - $addon_square_minutes ) );
            if ( $choice['variation_version'] ) { $segment['service_variation_version'] = $choice['variation_version']; }
            $payload = array( 'version' => absint( $booking['version'] ?? 0 ), 'start_at' => $new_start, 'location_id' => sanitize_text_field( $booking['location_id'] ?? get_option( 'yatoon_square_location_id' ) ), 'customer_id' => sanitize_text_field( $booking['customer_id'] ?? '' ), 'appointment_segments' => array_merge( array( $segment ), $addon_segments ) );
            if ( ! $payload['customer_id'] ) { unset( $payload['customer_id'] ); }
            if ( yatoon_square_booking_has_native_addons( $booking ) ) {
                $same_segments = yatoon_square_segments_unchanged( $booking['appointment_segments'] ?? array(), $payload['appointment_segments'] );
                if ( $same_segments || yatoon_square_segments_same_services( $booking['appointment_segments'] ?? array(), $payload['appointment_segments'] ) ) {
                    // Only the time or the staff member changes: the services and their minutes stay,
                    // and so do the add-ons staff recorded.
                    if ( $same_segments ) { unset( $payload['appointment_segments'] ); }
                    if ( ! empty( $context['local'] ) ) { $option_ids = array_values( array_unique( array_merge( $option_ids, array_keys( YATOON_Manage_Service_Catalog::square_modifier_addons( $context['local']->id ) ) ) ) ); }
                } else {
                    // Square never discloses its own add-ons: a changed service replaces them, after the customer agreed.
                    if ( ! $this->posted_square_addons_confirmed() ) { wp_send_json_error( array( 'message' => yatoon_square_addons_confirm_message(), 'code' => 'square_addons_confirm' ) ); }
                    $payload['_allow_native_addon_change'] = true;
                }
            }
            $result = $this->square_api->update_booking( $booking_id, $payload );
            if ( is_wp_error( $result ) ) { wp_send_json_error( array( 'message' => $result->get_error_message() ) ); }
            if ( $context['local'] ) {
                $local_start = new DateTime( $new_start ); $local_start->setTimezone( $context['timezone'] );
                $local_end = ( clone $local_start )->modify( '+' . $effective_duration . ' minutes' );
                $saved = YATOON_Change_Service_Safety::replace_booking_selection(
                    $context['local']->id,
                    array_merge( array( 'service_id' => $choice['service_id'], 'staff_id' => $local_staff, 'start_time' => $local_start->format('Y-m-d H:i:s'), 'end_time' => $local_end->format('Y-m-d H:i:s'), 'total_price' => $price, 'status' => 'confirmed' ), $tax_fields ),
                    array_merge( array( '%d','%d','%s','%s','%f','%s' ), $this->change_tax_formats( $tax_fields ) ), $option_ids
                );
                if ( ! $saved ) wp_send_json_error( array( 'message' => __( 'Square updated the appointment, but the local service details could not be saved. Please refresh and contact the salon before making another change.', 'yatoon-booking-system' ) ) );

            }
        }
        $updated = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d LIMIT 1", absint( $context['local']->id ) ) );
        if ( $updated ) {
            if ( class_exists( 'YATOON_Notifications' ) ) {
                $notif = new YATOON_Notifications();
                $notif->send_reschedule_email( (array) $updated );
            }
            if ( class_exists( 'YATOON_Twilio' ) ) { YATOON_Twilio::send_reschedule_sms( (array) $updated ); }
            if ( class_exists( 'YATOON_WhatsApp' ) ) { YATOON_WhatsApp::send_reschedule( $updated ); }
        }
        wp_send_json_success( array( 'message' => __( 'Service and appointment time updated successfully.', 'yatoon-booking-system' ), 'service' => $choice['name'], 'price' => YATOON_Tax::format_money( $price ) ) );
    }

    /* ═══════════════════════════════════════════════════════════════
       UTILITY
    ═══════════════════════════════════════════════════════════════ */

    private function change_tax_formats( array $tax_fields ) {
        $formats = array();
        foreach ( array_keys( $tax_fields ) as $key ) { $formats[] = 'tax_inclusive' === $key ? '%d' : '%f'; }
        return $formats;
    }

    private function normalize_phone( string $phone ) {
        $digits = preg_replace('/\D/', '', $phone);
        if (strlen($digits) === 10) { return '+1' . $digits;
        }
        if (strlen($digits) === 11 && $digits[0] === '1') { return '+' . $digits;
        }
        return '';
    }
}
