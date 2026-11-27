<?php
/**
 * Clients, messages and waitlist maintenance endpoints.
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

trait YATOON_Admin_Clients {

    /**
     * AJAX: bulk delete waitlist
     */
    public function ajax_delete_waitlist() {
        check_ajax_referer('yatoon_delete_waitlist', 'nonce');

        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $ids = isset($_POST['ids']) ? array_map('intval', $_POST['ids']) : array();

        if (empty($ids)) {
            wp_send_json_error(__( 'No items selected', 'yatoon-booking-system' ));
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_waitlist' );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is derived from the fixed WordPress prefix.
        $deleted = yatoon_db_query($wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            'DELETE FROM `' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . '` WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')', // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names use $wpdb->prefix
            $ids
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

        wp_send_json_success(array('message' => sprintf( /* translators: %d: number of items deleted. */ __( '%d item(s) deleted', 'yatoon-booking-system' ), $deleted )));
    }

    public function ajax_check_waitlist_now() {
        check_ajax_referer('yatoon_waitlist_check', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $cron = new YATOON_Cron();
        $result = $cron->check_waitlist_availability(50);
        wp_send_json_success($result);
    }

    public function ajax_notify_waitlist_customer() {
        check_ajax_referer('yatoon_waitlist_notify', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        global $wpdb;
        $id = intval($_POST['id'] ?? 0);
        $table = esc_sql( $wpdb->prefix . 'yatoon_waitlist' );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is derived from the fixed WordPress prefix.
        $item = yatoon_db_get_row($wpdb->prepare('SELECT * FROM `' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . '` WHERE id = %d', $id));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
        if (!$item || empty($item->customer_email)) {
            wp_send_json_error(array('message' => __( 'Waitlist request or email not found.', 'yatoon-booking-system' )));
        }
        $location_id = absint($item->location_id ?? 0);
        $location = $location_id && class_exists('YATOON_Locations') ? YATOON_Locations::resolve($location_id) : null;
        if ($location_id && !$location) {
            wp_send_json_error(array('message' => __( 'The waitlist location is no longer active. Choose an active location before notifying this customer.', 'yatoon-booking-system' )));
        }

        $business_name = get_option('yatoon_business_name', get_bloginfo('name'));
        $booking_url = get_option('yatoon_book_new_url', '');
        if (!$booking_url) {
            $booking_page = get_page_by_path('booking');
            $booking_url = $booking_page ? get_permalink($booking_page->ID) : home_url('/');
        }
        if ($location) {
            $booking_url = add_query_arg('yatoon_location', $location_id, $booking_url);
        }
        $subject = '[' . $business_name . '] An appointment opening may be available';
        $body = "Hi {$item->customer_name},\n\nAn opening may be available for your waitlist request.";
        if ($location) {
            $body .= "\nLocation: {$location->name}";
        }
        if (!empty($item->preferred_date)) {
            $body .= "\nPreferred date: " . yatoon_format_local('F j, Y', $item->preferred_date);
        }
        if (!empty($item->preferred_time)) {
            $body .= "\nPreferred time: {$item->preferred_time}";
        }
        $body .= "\n\nBook here: {$booking_url}\n\n- {$business_name}";

        $sent = wp_mail($item->customer_email, $subject, nl2br(esc_html($body)), array('Content-Type: text/html; charset=UTF-8'));
        if (!$sent) {
            wp_send_json_error(array('message' => __( 'Email could not be sent.', 'yatoon-booking-system' )));
        }

        yatoon_db_update($table, array(
            'notified' => 1,
            'notified_at' => current_time('mysql'),
        ), array('id' => $id));
        wp_send_json_success(array('message' => __( 'Customer notified.', 'yatoon-booking-system' )));
    }

    /**
     * AJAX: Save client notes/profile
     */
    public function ajax_save_client_notes() {
        check_ajax_referer( 'yatoon_client_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_clients' ) ) { wp_send_json_error();
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_clients' );

        $id              = isset( $_POST['id'] )             ? intval( $_POST['id'] )                                            : 0;
        $notes           = isset( $_POST['notes'] )          ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) )          : '';
        $allergies       = isset( $_POST['allergies'] )      ? sanitize_textarea_field( wp_unslash( $_POST['allergies'] ) )      : '';
        $preferences     = isset( $_POST['preferences'] )    ? sanitize_textarea_field( wp_unslash( $_POST['preferences'] ) )    : '';
        $preferred_staff = isset( $_POST['preferred_staff'] )? sanitize_text_field( wp_unslash( $_POST['preferred_staff'] ) )    : '';
        $tags            = isset( $_POST['tags'] )           ? sanitize_text_field( wp_unslash( $_POST['tags'] ) )              : '';
        $vip_override    = isset( $_POST['vip_override'] )    ? sanitize_key( wp_unslash( $_POST['vip_override'] ) )             : 'auto';
        if ( ! in_array( $vip_override, array( 'auto', 'vip', 'not_vip' ), true ) ) {
            wp_send_json_error( array( 'message' => __( 'Please choose a valid VIP status.', 'yatoon-booking-system' ) ) );
        }
        $gender_preference = null;
        if ( isset( $_POST['gender_preference'] ) ) {
            $gender_preference = YATOON_Gender_Preference::normalize( wp_unslash( $_POST['gender_preference'] ) );
            if ( null === $gender_preference ) {
                wp_send_json_error( array( 'message' => YATOON_Gender_Preference::review_message() ) );
            }
        }
        $customer_name   = isset( $_POST['customer_name'] )  ? sanitize_text_field( wp_unslash( $_POST['customer_name'] ) )     : '';
        $customer_email = null;
        $customer_phone = null;
        if ( isset( $_POST['customer_email'] ) ) {
            if ( ! is_string( $_POST['customer_email'] ) ) { wp_send_json_error( array( 'message' => __( 'Please enter a valid email address.', 'yatoon-booking-system' ) ) ); }
            $raw_email = trim( wp_unslash( $_POST['customer_email'] ) );
            if ( '' !== $raw_email && ( ! is_email( $raw_email ) || strlen( $raw_email ) > 255 ) ) { wp_send_json_error( array( 'message' => __( 'Please enter a valid email address.', 'yatoon-booking-system' ) ) ); }
            $customer_email = sanitize_email( $raw_email );
        }
        if ( isset( $_POST['customer_phone'] ) ) {
            if ( ! is_string( $_POST['customer_phone'] ) ) { wp_send_json_error( array( 'message' => __( 'Please enter a valid phone number.', 'yatoon-booking-system' ) ) ); }
            $customer_phone = trim( sanitize_text_field( wp_unslash( $_POST['customer_phone'] ) ) );
            if ( '' !== $customer_phone && ( strlen( $customer_phone ) > 50 || ! preg_match( '/^[+0-9().\s-]+$/D', $customer_phone ) || ! YATOON_Client_Merge::phone( $customer_phone ) ) ) { wp_send_json_error( array( 'message' => __( 'Please enter a valid phone number.', 'yatoon-booking-system' ) ) ); }
        }

        if ( ! $id ) { wp_send_json_error( array( 'message' => __( 'Invalid client ID', 'yatoon-booking-system' ) ) ); }

        $updates = array(
            'notes'           => $notes,
            'allergies'       => $allergies,
            'preferences'     => $preferences,
            'preferred_staff' => $preferred_staff,
            'tags'            => $tags,
            'vip_override'    => $vip_override,
            'customer_name'   => $customer_name,
        );
        if ( null !== $customer_email ) {
            $updates['customer_email'] = $customer_email;
        }
        if ( null !== $gender_preference ) { $updates['gender_preference'] = $gender_preference; }

        if ( null !== $customer_phone ) { $updates['customer_phone'] = $customer_phone; }
        $saved = $this->save_client_profile( $id, $updates );
        if ( is_wp_error( $saved ) ) { wp_send_json_error( array( 'message' => $saved->get_error_message() ) ); }
        wp_send_json_success( array( 'message' => __( 'Client profile saved.', 'yatoon-booking-system' ) ) );
    }

    /** Save the lifetime-spend threshold that automatically marks clients VIP. */
    public function handle_save_client_vip_threshold() {
        if ( ! YATOON_Access::can( 'yatoon_manage_clients' ) ) {
            wp_die( esc_html__( 'Permission denied.', 'yatoon-booking-system' ), 403 );
        }
        check_admin_referer( 'yatoon_save_client_vip_threshold' );
        $raw = isset( $_POST['vip_threshold'] ) ? wp_unslash( $_POST['vip_threshold'] ) : '';
        $threshold = is_numeric( $raw ) ? (float) $raw : 500.0;
        $threshold = max( 0, min( 100000000, round( $threshold, 2 ) ) );
        update_option( 'yatoon_client_vip_threshold', $threshold, false );
        wp_safe_redirect( add_query_arg( array( 'page' => 'yatoon-clients', 'vip_saved' => '1' ), admin_url( 'admin.php' ) ) );
        exit;
    }

    /** Save contacts together with their unique booking links; retain the Square account binding. */
    private function save_client_profile( $id, $updates ) {
        global $wpdb;
        $clients = $wpdb->prefix . 'yatoon_clients';
        $bookings = $wpdb->prefix . 'yatoon_bookings';
        $privacy = YATOON_Reliability::lock( 'backup-privacy' );
        if ( is_wp_error( $privacy ) ) { return $privacy; }
        $balances = YATOON_Reliability::lock( 'loyalty-balances' );
        if ( is_wp_error( $balances ) ) { YATOON_Reliability::unlock( $privacy ); return $balances; }
        try {
            $check = YATOON_Reliability::transactional( array( $clients, $bookings ) );
            if ( is_wp_error( $check ) ) { return $check; }
            if ( false === yatoon_db_query( 'START TRANSACTION' ) ) { throw new RuntimeException( 'transaction' ); }
            $current = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$clients} WHERE id=%d FOR UPDATE", $id ), ARRAY_A );
            if ( $wpdb->last_error || ! $current ) { throw new RuntimeException( 'client' ); }
            $contacts = array();
            foreach ( array( 'customer_email', 'customer_phone' ) as $field ) {
                if ( isset( $updates[$field] ) && $updates[$field] !== $current[$field] ) { $contacts[$field] = $updates[$field]; }
            }
            if ( $contacts ) {
                // Do not make another customer's history match this profile accidentally.
                $new_email = strtolower( (string) ( $contacts['customer_email'] ?? '' ) );
                $new_phone = ! empty( $contacts['customer_phone'] ) ? YATOON_Client_Merge::phone( $contacts['customer_phone'] ) : '';
                $others    = YATOON_Client_Merge::find_clients( array( 'customer_email', 'customer_phone' ), static function( $other ) use ( $id, $new_email, $new_phone ) {
                    return (int) $other['id'] !== $id && ( ( '' !== $new_email && strtolower( (string) $other['customer_email'] ) === $new_email ) || ( '' !== $new_phone && YATOON_Client_Merge::phone( $other['customer_phone'] ) === $new_phone ) );
                }, 1, 1000, array( 'phones' => array( $new_phone ), 'emails' => array( $new_email ), 'merge' => true ) );
                if ( null === $others ) { throw new RuntimeException( 'contacts' ); }
                if ( YATOON_Client_Merge::ready() ) {
                    $alias_where = YATOON_Client_Merge::contact_where( array( 'phones' => array( $new_phone ), 'emails' => array( $new_email ), 'merge' => true ), 'cm' );
                    $aliases = (array) $wpdb->get_results( "SELECT cm.target_id AS id,cm.customer_email,cm.customer_phone FROM {$wpdb->prefix}yatoon_client_merges cm WHERE {$alias_where}", ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
                    if ( $wpdb->last_error ) { throw new RuntimeException( 'aliases' ); }
                    $others = array_merge( $others, $aliases );
                }
                foreach ( $others as $other ) {
                    if ( (int) $other['id'] === $id ) { continue; }
                    $email_match = ! empty( $contacts['customer_email'] ) && strtolower( $contacts['customer_email'] ) === strtolower( $other['customer_email'] );
                    $phone_match = ! empty( $contacts['customer_phone'] ) && YATOON_Client_Merge::phone( $contacts['customer_phone'] ) === YATOON_Client_Merge::phone( $other['customer_phone'] );
                    if ( $email_match || $phone_match ) {
                        yatoon_db_query( 'ROLLBACK' );
                        return new WP_Error( 'contact_conflict', __( 'Customer match needs review', 'yatoon-booking-system' ) );
                    }
                }
                $match = YATOON_Client_Merge::booking_match_sql( 'c', 'b' );
                $booking_ids = (array) $wpdb->get_col( $wpdb->prepare( "SELECT b.id FROM {$bookings} b JOIN {$clients} c ON c.id=%d WHERE {$match} FOR UPDATE", $id ) );
                if ( $wpdb->last_error ) { throw new RuntimeException( 'bookings' ); }
                if ( $booking_ids && ! ( $updates['customer_email'] ?? $current['customer_email'] ) && ! ( $updates['customer_phone'] ?? $current['customer_phone'] ) ) {
                    yatoon_db_query( 'ROLLBACK' );
                    return new WP_Error( 'contact_required', __( 'Please enter a valid phone number.', 'yatoon-booking-system' ) );
                }
                // Capture matching IDs before the profile changes, so phone-only history survives.
                foreach ( array_chunk( $booking_ids, 100 ) as $batch ) {
                    $ids = implode( ',', array_map( 'absint', $batch ) );
                    $sets = array(); $values = array();
                    foreach ( $contacts as $field => $value ) { $sets[] = "{$field}=%s"; $values[] = $value; }
                    if ( false === yatoon_db_query( $wpdb->prepare( "UPDATE {$bookings} SET " . implode( ',', $sets ) . " WHERE id IN ({$ids})", $values ) ) ) { throw new RuntimeException( 'booking_contact' ); } // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
                }
            }
            if ( false === yatoon_db_update( $clients, $updates, array( 'id' => $id ) ) || false === yatoon_db_query( 'COMMIT' ) ) { throw new RuntimeException( 'save' ); }
            return true;
        } catch ( Throwable $exception ) {
            yatoon_db_query( 'ROLLBACK' );
            return new WP_Error( 'client_save', __( 'Error saving.', 'yatoon-booking-system' ) );
        } finally { YATOON_Reliability::unlock( $balances ); YATOON_Reliability::unlock( $privacy ); }
    }

    /**
     * AJAX: Bulk-delete one or more client profiles. This only removes the
     * client's profile row (name/notes/tags/preferences) - their booking
     * history stays intact in the bookings table, just no longer linked to
     * a client profile.
     */
    public function ajax_delete_clients() {
        check_ajax_referer( 'yatoon_client_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_clients' ) ) { wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_clients' );

        $ids = isset( $_POST['client_ids'] ) ? (array) wp_unslash( $_POST['client_ids'] ) : array();
        $ids = array_filter( array_map( 'intval', $ids ) );
        if ( empty( $ids ) ) {
            wp_send_json_error( array( 'message' => __( 'No clients selected.', 'yatoon-booking-system' ) ) );
        }

        foreach ( $ids as $id ) { if ( ! YATOON_Client_Merge::erase_target( $id ) ) { wp_send_json_error( array( 'message' => __( 'Merged aliases could not be deleted.', 'yatoon-booking-system' ) ) ); } }
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        yatoon_db_query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        wp_send_json_success( array(
                    'message' => sprintf( /* translators: %d: number of clients deleted. */ _n( '%d client deleted.', '%d clients deleted.', count( $ids ), 'yatoon-booking-system' ), count( $ids ) ),
            'deleted' => count( $ids ),
        ) );
    }

    /**
     * AJAX: Get single client data (for modal)
     */
    public function ajax_get_client() {
        check_ajax_referer( 'yatoon_client_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_clients' ) ) { wp_send_json_error();
        }

        global $wpdb;
        $id = isset( $_POST['id'] ) ? intval( $_POST['id'] ) : 0;
        if ( ! $id ) { wp_send_json_error();
        }

        $client = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT * FROM {$wpdb->prefix}yatoon_clients WHERE id = %d",
            $id
        ) );
        if ( ! $client ) { wp_send_json_error( array( 'message' => __( 'Client not found', 'yatoon-booking-system' ) ) ); }

        $merge_match = YATOON_Client_Merge::booking_match_sql();
        $bookings = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT b.id, b.start_time, b.end_time, b.status, b.payment_status, b.total_price, b.notes,
                    b.consent_accepted, b.policy_acknowledged,
                    s.name AS service_name, st.name AS staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s  ON b.service_id = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff   st ON b.staff_id   = st.id
             INNER JOIN {$wpdb->prefix}yatoon_clients c ON c.id=%d
             WHERE {$merge_match}
             ORDER BY b.start_time DESC LIMIT 50",
            $client->id
        ) );

        $staff_list = yatoon_db_get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT id, name FROM {$wpdb->prefix}yatoon_staff WHERE is_active = 1 ORDER BY name ASC"
        );

        $stats = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT
                COUNT(b.id) AS total_bookings,
                SUM(CASE WHEN status IN ('completed','COMPLETED') THEN 1 ELSE 0 END) AS completed_count,
                SUM(CASE WHEN status IN ('no_show','NO_SHOW') THEN 1 ELSE 0 END) AS no_show_count,
                SUM(CASE WHEN LEFT(status,9) = 'cancelled' OR LEFT(status,9) = 'CANCELLED' THEN 1 ELSE 0 END) AS cancelled_count,
                SUM(CASE WHEN payment_status IS NULL OR payment_status = 'unpaid' THEN 1 ELSE 0 END) AS unpaid_count,
                SUM(total_price) AS lifetime_value,
                MAX(start_time) AS last_visit
             FROM {$wpdb->prefix}yatoon_bookings b
             INNER JOIN {$wpdb->prefix}yatoon_clients c ON c.id=%d
             WHERE {$merge_match}",
            $client->id
        ) );

        // 4.9.0: signed consent forms, pre-visit answers and the design
        // photos customers attached, newest first, so the whole story of a
        // client is on one screen.
        $records   = array();
        $have_cols = array();
        foreach ( (array) yatoon_db_get_col( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_bookings" ) as $yatoon_col ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $have_cols[ $yatoon_col ] = true;
        }
        $record_cols = array_values( array_intersect( array( 'consent_signature', 'consent_signed_at', 'design_image_url', 'intake_completed_at' ), array_keys( $have_cols ) ) );
        if ( $record_cols ) {
            $conditions = array();
            foreach ( $record_cols as $yatoon_col ) {
                $conditions[] = "COALESCE(b.{$yatoon_col},'') NOT IN ('','0000-00-00 00:00:00')";
            }
            $select      = implode( ', ', array_map( static function ( $col ) { return 'b.' . $col; }, $record_cols ) );
            $any_record  = implode( ' OR ', $conditions );
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- column names and conditions come from a fixed allow-list; the client id is bound.
            $record_rows = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                "SELECT b.id, b.start_time, s.name AS service_name, {$select}
                 FROM {$wpdb->prefix}yatoon_bookings b
                 LEFT JOIN {$wpdb->prefix}yatoon_services s ON b.service_id = s.id
                 INNER JOIN {$wpdb->prefix}yatoon_clients c ON c.id=%d
                 WHERE {$merge_match} AND ({$any_record})
                 ORDER BY b.start_time DESC LIMIT 30",
                $client->id
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
            foreach ( (array) $record_rows as $record_row ) {
                $records[] = array(
                    'booking_id' => (int) $record_row->id,
                    'date'       => yatoon_format_local( get_option( 'date_format', 'M j, Y' ), $record_row->start_time ),
                    'service'    => (string) $record_row->service_name,
                    'signature'  => (string) ( $record_row->consent_signature ?? '' ),
                    'signed_at'  => ! empty( $record_row->consent_signed_at ) && '0000-00-00 00:00:00' !== $record_row->consent_signed_at ? wp_date( get_option( 'date_format', 'M j, Y' ), strtotime( $record_row->consent_signed_at . ' UTC' ) ) : '',
                    'intake'     => ! empty( $record_row->intake_completed_at ) && '0000-00-00 00:00:00' !== $record_row->intake_completed_at,
                    'design_url' => esc_url_raw( (string) ( $record_row->design_image_url ?? '' ) ),
                );
            }
        }

        $looks = class_exists( 'YATOON_Client_Looks' ) ? YATOON_Client_Looks::get_looks_for_client( $client->id ) : array();
		$wallet = class_exists( 'YATOON_Customer_Wallet' ) ? YATOON_Customer_Wallet::snapshot( $client ) : array();
        $points_history = class_exists( 'YATOON_Loyalty' ) ? YATOON_Customer_Wallet::points_history( (int) $client->id ) : array();

        wp_send_json_success( array(
            'client'     => $client,
            'bookings'   => $bookings,
            'staff_list' => $staff_list,
            'stats'      => $stats,
            'looks'      => $looks,
            'records'    => $records,
			'wallet'     => $wallet,
            'points_history' => is_wp_error( $points_history ) ? array() : $points_history,
            'points_history_error' => is_wp_error( $points_history ) ? $points_history->get_error_message() : '',
        ) );
    }

    /**
     * AJAX: bulk delete messages
     */
    public function ajax_delete_messages() {
        check_ajax_referer('yatoon_delete_messages', 'nonce');

        if ( ! YATOON_Access::can( 'yatoon_manage_clients' ) ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $ids = isset($_POST['ids']) ? array_map('intval', $_POST['ids']) : array();

        if (empty($ids)) {
            wp_send_json_error(__( 'No messages selected', 'yatoon-booking-system' ));
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_contact_messages' );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is derived from the fixed WordPress prefix.
        $deleted = yatoon_db_query($wpdb->prepare( // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            'DELETE FROM `' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . '` WHERE id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')', // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names use $wpdb->prefix
            $ids
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

        wp_send_json_success(array('message' => sprintf( /* translators: %d: number of items deleted. */ __( '%d message(s) deleted', 'yatoon-booking-system' ), $deleted )));
    }
}
