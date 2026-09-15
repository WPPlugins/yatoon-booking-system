<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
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

        wp_send_json_success(array('message' => sprintf( __( '%d item(s) deleted', 'yatoon-booking-system' ), $deleted )));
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
        $customer_name   = isset( $_POST['customer_name'] )  ? sanitize_text_field( wp_unslash( $_POST['customer_name'] ) )     : '';

        if ( ! $id ) { wp_send_json_error( array( 'message' => __( 'Invalid client ID', 'yatoon-booking-system' ) ) ); }

        yatoon_db_update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $table,
            array(
                'notes'           => $notes,
                'allergies'       => $allergies,
                'preferences'     => $preferences,
                'preferred_staff' => $preferred_staff,
                'tags'            => $tags,
                'customer_name'   => $customer_name,
            ),
            array( 'id' => $id )
        );
        wp_send_json_success( array( 'message' => __( 'Client profile saved.', 'yatoon-booking-system' ) ) );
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

        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        yatoon_db_query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        wp_send_json_success( array(
                    'message' => sprintf( _n( '%d client deleted.', '%d clients deleted.', count( $ids ), 'yatoon-booking-system' ), count( $ids ) ),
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

        $bookings = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT b.id, b.start_time, b.end_time, b.status, b.payment_status, b.total_price, b.notes,
                    b.consent_accepted, b.policy_acknowledged,
                    s.name AS service_name, st.name AS staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s  ON b.service_id = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff   st ON b.staff_id   = st.id
             WHERE b.customer_phone = %s OR b.customer_email = %s
             ORDER BY b.start_time DESC LIMIT 50",
            $client->customer_phone, $client->customer_email
        ) );

        $staff_list = yatoon_db_get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT id, name FROM {$wpdb->prefix}yatoon_staff WHERE is_active = 1 ORDER BY name ASC"
        );

        $stats = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT
                COUNT(id) AS total_bookings,
                SUM(CASE WHEN status IN ('completed','COMPLETED') THEN 1 ELSE 0 END) AS completed_count,
                SUM(CASE WHEN status IN ('no_show','NO_SHOW') THEN 1 ELSE 0 END) AS no_show_count,
                SUM(CASE WHEN status LIKE 'cancelled%%' OR status LIKE 'CANCELLED%%' THEN 1 ELSE 0 END) AS cancelled_count,
                SUM(CASE WHEN payment_status IS NULL OR payment_status = 'unpaid' THEN 1 ELSE 0 END) AS unpaid_count,
                SUM(total_price) AS lifetime_value,
                MAX(start_time) AS last_visit
             FROM {$wpdb->prefix}yatoon_bookings
             WHERE customer_phone = %s OR customer_email = %s",
            $client->customer_phone, $client->customer_email
        ) );

        $looks = class_exists( 'YATOON_Client_Looks' ) ? YATOON_Client_Looks::get_looks_for_client( $client->id ) : array();
		$wallet = class_exists( 'YATOON_Customer_Wallet' ) ? YATOON_Customer_Wallet::snapshot( $client ) : array();

        wp_send_json_success( array(
            'client'     => $client,
            'bookings'   => $bookings,
            'staff_list' => $staff_list,
            'stats'      => $stats,
            'looks'      => $looks,
			'wallet'     => $wallet,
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

        wp_send_json_success(array('message' => sprintf( __( '%d message(s) deleted', 'yatoon-booking-system' ), $deleted )));
    }
}
