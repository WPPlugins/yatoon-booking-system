<?php
/**
 * Client list, history, notes and messaging from the portal.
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

trait YATOON_Staff_Clients {

    public static function ajax_get_profile() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        if ( ! $staff_id || ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Your staff session has expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }
        global $wpdb;
        $profile = yatoon_db_get_row( $wpdb->prepare(
            "SELECT id, name, email, bio, image_url, calendar_color
             FROM {$wpdb->prefix}yatoon_staff
             WHERE id = %d AND is_active = 1
             LIMIT 1",
            $staff_id
        ), ARRAY_A );
        if ( ! $profile ) {
            wp_send_json_error( array( 'message' => __( 'Staff profile not found.', 'yatoon-booking-system' ) ) );
        }
        wp_send_json_success( array( 'profile' => $profile ) );
    }

    public static function ajax_save_profile() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        if ( ! $staff_id || ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Your staff session has expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }
        $name  = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
        $bio   = sanitize_textarea_field( wp_unslash( $_POST['bio'] ?? '' ) );
        $color = sanitize_hex_color( wp_unslash( $_POST['calendar_color'] ?? '' ) );
        if ( '' === $name ) {
            wp_send_json_error( array( 'message' => __( 'Please enter your display name.', 'yatoon-booking-system' ) ) );
        }
        global $wpdb;
        $updated = yatoon_db_update(
            $wpdb->prefix . 'yatoon_staff',
            array(
                'name'           => $name,
                'bio'            => $bio,
                'calendar_color' => $color ?: '#ec4899',
            ),
            array( 'id' => $staff_id ),
            array( '%s', '%s', '%s' ),
            array( '%d' )
        );
        if ( false === $updated ) {
            wp_send_json_error( array( 'message' => __( 'Profile could not be saved.', 'yatoon-booking-system' ) ) );
        }
        wp_send_json_success( array(
            'message' => __( 'Profile saved.', 'yatoon-booking-system' ),
            'profile' => array( 'name' => $name, 'bio' => $bio, 'calendar_color' => $color ?: '#ec4899' ),
        ) );
    }

    /**
     * Calendar colour of one staff member. Everyone can change their own colour;
     * staff who can see all schedules can change anyone's.
     */
    public static function ajax_set_staff_color() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
        $actor_id = absint( $_POST['staff_id'] ?? 0 );
        if ( ! $actor_id || ! self::validate_staff_session( $actor_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Your staff session has expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }
        $target_id = absint( $_POST['target_staff_id'] ?? 0 );
        if ( ! $target_id ) {
            $target_id = $actor_id;
        }
        if ( $target_id !== $actor_id && ! self::staff_has_permission( $actor_id, 'view_all_schedules' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to change this color.', 'yatoon-booking-system' ) ) );
        }
        $color = sanitize_hex_color( wp_unslash( $_POST['calendar_color'] ?? '' ) );
        if ( ! $color ) {
            wp_send_json_error( array( 'message' => __( 'Please choose a valid color.', 'yatoon-booking-system' ) ) );
        }
        global $wpdb;
        $exists = yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE id = %d AND is_active = 1", $target_id ) );
        if ( ! $exists ) {
            wp_send_json_error( array( 'message' => __( 'Staff profile not found.', 'yatoon-booking-system' ) ) );
        }
        $updated = yatoon_db_update(
            $wpdb->prefix . 'yatoon_staff',
            array( 'calendar_color' => $color ),
            array( 'id' => $target_id ),
            array( '%s' ),
            array( '%d' )
        );
        if ( false === $updated ) {
            wp_send_json_error( array( 'message' => __( 'The color could not be saved.', 'yatoon-booking-system' ) ) );
        }
        wp_send_json_success( array( 'staff_id' => $target_id, 'color' => $color ) );
    }

    public static function ajax_search_clients() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        $term     = sanitize_text_field( wp_unslash( $_POST['term'] ?? '' ) );
        if ( ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Staff session expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }
        if ( ! $staff_id || strlen( $term ) < 2 ) {
            wp_send_json_success( array( 'clients' => array() ) );
        }
        if ( ! self::staff_has_permission( $staff_id, 'create_booking' ) && ! self::staff_has_permission( $staff_id, 'edit_booking' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to search clients.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $like = '%' . $wpdb->esc_like( $term ) . '%';
        $alias_search = YATOON_Client_Merge::ready() ? " OR EXISTS (SELECT 1 FROM {$wpdb->prefix}yatoon_client_merges cm WHERE cm.target_id=c.id AND (cm.customer_email LIKE %s OR cm.customer_phone LIKE %s))" : '';
        $params = array( $like, $like, $like );
        if ( $alias_search ) {
            $params[] = $like;
            $params[] = $like;
        }
        $clients = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT c.id, c.customer_name, c.customer_email, c.customer_phone, c.allergies, c.preferences, c.tags, c.notes, c.gender_preference
             FROM {$wpdb->prefix}yatoon_clients c
             WHERE (c.customer_name LIKE %s OR c.customer_email LIKE %s OR c.customer_phone LIKE %s{$alias_search})
             ORDER BY c.updated_at DESC, c.id DESC
             LIMIT 8",
            $params
        ) );

        wp_send_json_success( array( 'clients' => $clients ) );
    }

    /**
     * Completed/attended visits, not service rows. A reference identifies one
     * appointment, while a cart group may span several days. Legacy groups
     * without a reference are separated by local date; standalone rows keep
     * their own identity. Ownership is resolved before grouping.
     */
    private static function client_visit_totals_sql() {
        global $wpdb;
        $owned = YATOON_Client_Merge::owned_bookings_sql( array(
            'id', 'client_reference', 'square_booking_id', 'group_booking_id',
            'start_time', 'end_time', 'status', 'payment_status', 'payment_note',
        ) );
        $now = $wpdb->prepare( '%s', current_time( 'mysql' ) );
        $today = $wpdb->prepare( '%s', current_time( 'Y-m-d' ) . ' 23:59:59' );
        $key = "CASE WHEN COALESCE(o.client_reference,'')<>'' THEN CONCAT('ref:',o.client_reference)"
            . " WHEN COALESCE(o.square_booking_id,'')<>'' THEN CONCAT('sq:',o.square_booking_id)"
            . " WHEN COALESCE(o.group_booking_id,'')<>'' THEN CONCAT('group:',o.group_booking_id,':',DATE(o.start_time))"
            . " ELSE CONCAT('row:',o.id) END";
        $occurred = "(COALESCE(o.end_time,o.start_time)<={$now} OR (o.start_time<={$today} AND (o.status IN ('completed','arrived')"
            . " OR o.payment_status IN ('paid_square_pos','waived','paid_gift_card')"
            . " OR (o.payment_status='paid' AND LEFT(o.payment_note,14)='Paid in person'))))";
        return "SELECT v.owner_id,COUNT(*) AS booking_count,MAX(v.visit_start) AS last_booking FROM ("
            . "SELECT o.owner_id,{$key} AS visit_key,MIN(o.start_time) AS visit_start FROM ({$owned}) o"
            . " WHERE o.owner_id IS NOT NULL AND COALESCE(o.status,'') NOT IN"
            . " ('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','declined','no_show')"
            . " GROUP BY o.owner_id,visit_key HAVING MAX(CASE WHEN {$occurred} THEN 1 ELSE 0 END)=1"
            . ") v GROUP BY v.owner_id";
    }

    public static function ajax_get_clients() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        $term = sanitize_text_field( wp_unslash( $_POST['term'] ?? '' ) );
        if ( ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Staff session expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }
        if ( ! $staff_id || ! self::staff_has_permission( $staff_id, 'view_clients' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to view clients.', 'yatoon-booking-system' ) ) );
        }
        global $wpdb;
        $where = '1=1';
        $params = array();
        if ( '' !== $term ) {
            $like = '%' . $wpdb->esc_like( $term ) . '%';
            $where .= ' AND (c.customer_name LIKE %s OR c.customer_email LIKE %s OR c.customer_phone LIKE %s';
            $params = array( $like, $like, $like );
            if ( YATOON_Client_Merge::ready() ) {
                $where .= " OR EXISTS (SELECT 1 FROM {$wpdb->prefix}yatoon_client_merges cm WHERE cm.target_id=c.id AND (cm.customer_email LIKE %s OR cm.customer_phone LIKE %s))";
                $params[] = $like;
                $params[] = $like;
            }
            $where .= ')';
        }
        $where = $params ? $wpdb->prepare( $where, $params ) : $where; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fragments are fixed; the search term is bound through the placeholders.
        $offset = min( 1000000, absint( $_POST['offset'] ?? 0 ) );
        $limit = isset( $_POST['limit'] ) ? min( 1500, max( 1, absint( $_POST['limit'] ) ) ) : 100;
        $sort = sanitize_key( wp_unslash( $_POST['sort'] ?? '' ) );
        $initial = 'UPPER(LEFT(TRIM(c.customer_name),1))';
        $orders = array(
            'recent' => 'v.last_booking IS NULL ASC,v.last_booking DESC,c.updated_at DESC,c.id DESC',
            'visits' => 'COALESCE(v.booking_count,0) DESC,v.last_booking DESC,c.id DESC',
            'newest' => 'c.created_at DESC,c.id DESC',
            'az' => "CASE WHEN {$initial} BETWEEN 'A' AND 'Z' THEN 0 ELSE 1 END ASC,COALESCE(NULLIF(TRIM(c.customer_name),''),c.customer_phone) ASC,c.id ASC",
        );
        $order = $orders[ $sort ] ?? 'c.updated_at DESC,c.id DESC';
        $totals = self::client_visit_totals_sql();
        $from = "FROM {$wpdb->prefix}yatoon_clients c LEFT JOIN ({$totals}) v ON v.owner_id=c.id WHERE {$where}";
        // Pagination stays in the database for every order. Only the current
        // page crosses into PHP; large customer lists no longer load/sort all rows.
        $clients = (array) yatoon_db_get_results(
            "SELECT c.id,c.customer_name,c.customer_email,c.customer_phone,c.allergies,c.preferences,c.tags,c.notes,c.gender_preference,c.created_at,c.updated_at,"
            . "COALESCE(v.booking_count,0) AS booking_count,v.last_booking {$from} ORDER BY {$order} LIMIT {$limit} OFFSET {$offset}"
        ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed fields/orders; search is prepared and pagination is bounded integers.
        if ( $wpdb->last_error ) {
            wp_send_json_error( array( 'message' => __( 'Could not load clients. Please try again.', 'yatoon-booking-system' ) ) );
        }
        $summary = yatoon_db_get_row( "SELECT COUNT(*) AS total,COALESCE(SUM(c.customer_phone<>''),0) AS with_phone,COALESCE(SUM(COALESCE(v.booking_count,0)>1),0) AS repeat_count {$from}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        if ( ! $summary || $wpdb->last_error ) {
            wp_send_json_error( array( 'message' => __( 'Could not load clients. Please try again.', 'yatoon-booking-system' ) ) );
        }
        $letters = null;
        if ( 'az' === $sort ) {
            $letters = array();
            $initials = yatoon_db_get_results( "SELECT LEFT(TRIM(c.customer_name),1) AS initial,COUNT(*) AS total FROM {$wpdb->prefix}yatoon_clients c WHERE {$where} GROUP BY BINARY initial" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
            if ( $wpdb->last_error ) {
                wp_send_json_error( array( 'message' => __( 'Could not load clients. Please try again.', 'yatoon-booking-system' ) ) );
            }
            foreach ( (array) $initials as $entry ) {
                $letter = strtoupper( remove_accents( (string) $entry->initial ) );
                $letter = preg_match( '/^[A-Z]$/D', $letter ) ? $letter : '#';
                $letters[ $letter ] = ( $letters[ $letter ] ?? 0 ) + (int) $entry->total;
            }
            ksort( $letters );
            if ( isset( $letters['#'] ) ) { $other = $letters['#']; unset( $letters['#'] ); $letters['#'] = $other; }
            foreach ( $clients as $row ) {
                $first = strtoupper( substr( remove_accents( trim( (string) $row->customer_name ) ), 0, 1 ) );
                $row->letter = preg_match( '/^[A-Z]$/D', $first ) ? $first : '#';
            }
        }
        $total = (int) $summary->total;
        wp_send_json_success( array(
            'clients' => $clients, 'total' => $total,
            'stats' => 0 === $offset ? array( 'total' => $total, 'with_phone' => (int) $summary->with_phone, 'repeat' => (int) $summary->repeat_count ) : null,
            'letters' => $letters,
            'has_more' => $offset + count( $clients ) < $total,
            'permissions' => self::permissions_payload( yatoon_db_get_var( $wpdb->prepare( "SELECT portal_permissions FROM {$wpdb->prefix}yatoon_staff WHERE id=%d", $staff_id ) ) ),
            'twilio_ready' => class_exists( 'YATOON_Twilio' ) && YATOON_Twilio::is_enabled(),
        ) );
    }

    public static function ajax_get_client_history() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $staff_id   = absint( $_POST['staff_id'] ?? 0 );
        $client_id  = absint( $_POST['client_id'] ?? 0 );
        if ( ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Staff session expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }
        if ( ! $staff_id || ! $client_id || ! self::staff_has_permission( $staff_id, 'view_clients' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to view client history.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $client = yatoon_db_get_row( $wpdb->prepare(
            "SELECT id, customer_name, customer_email, customer_phone FROM {$wpdb->prefix}yatoon_clients WHERE id = %d LIMIT 1",
            $client_id
        ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ( ! $client ) {
            wp_send_json_error( array( 'message' => __( 'Client not found.', 'yatoon-booking-system' ) ) );
        }

        $match = YATOON_Client_Merge::booking_match_sql();
        // 4.9.0: the design photo and consent status travel with each visit.
        $extra = array();
        foreach ( (array) yatoon_db_get_col( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_bookings" ) as $yatoon_col ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( in_array( $yatoon_col, array( 'design_image_url', 'consent_accepted', 'consent_signature' ), true ) ) {
                $extra[] = 'b.' . $yatoon_col;
            }
        }
        $extra_sql = $extra ? implode( ', ', $extra ) . ',' : '';
        $history = yatoon_db_get_results( $wpdb->prepare(
            "SELECT b.id, b.start_time, b.end_time, b.created_at, b.status, b.payment_status, b.total_price, b.notes,
                    b.square_booking_id, b.square_synced, {$extra_sql}
                    s.name AS service_name, st.name AS staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON b.service_id = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st ON b.staff_id = st.id
             INNER JOIN {$wpdb->prefix}yatoon_clients c ON c.id=%d
             WHERE {$match}
             ORDER BY b.start_time DESC
             LIMIT 50",
            $client->id
        ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

        $tz_obj = yatoon_timezone();
        foreach ( $history as $row ) {
            foreach ( array( 'start_time', 'end_time' ) as $field ) {
                if ( empty( $row->{$field} ) ) {
                    $row->{$field} = 0;
                    continue;
                }
                try {
                    $dt = new DateTime( $row->{$field}, $tz_obj );
                    $row->{$field} = $dt->getTimestamp() * 1000;
                } catch ( Exception $e ) {
                    $row->{$field} = 0;
                }
            }
            if ( ! empty( $row->created_at ) ) {
                try {
                    $created_dt = new DateTime( $row->created_at, new DateTimeZone( 'UTC' ) );
                    $row->created_at = $created_dt->getTimestamp() * 1000;
                } catch ( Exception $e ) {
                    $row->created_at = 0;
                }
            } else {
                $row->created_at = 0;
            }
        }

        wp_send_json_success( array(
            'client'  => $client,
            'history' => $history,
        ) );
    }

    public static function ajax_save_client() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        if ( ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Staff session expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }
        if ( ! $staff_id || ! self::staff_has_permission( $staff_id, 'manage_clients' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to manage clients.', 'yatoon-booking-system' ) ) );
        }

        $client_id = absint( $_POST['client_id'] ?? 0 );
        $name      = sanitize_text_field( wp_unslash( $_POST['customer_name'] ?? '' ) );
        $email     = sanitize_email( wp_unslash( $_POST['customer_email'] ?? '' ) );
        $phone     = sanitize_text_field( wp_unslash( $_POST['customer_phone'] ?? '' ) );
        $allergies = sanitize_textarea_field( wp_unslash( $_POST['allergies'] ?? '' ) );
        $prefs     = sanitize_textarea_field( wp_unslash( $_POST['preferences'] ?? '' ) );
        $tags      = sanitize_text_field( wp_unslash( $_POST['tags'] ?? '' ) );
        $notes     = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) );
        $gender_preference = null;
        if ( isset( $_POST['gender_preference'] ) ) {
            $gender_preference = YATOON_Gender_Preference::normalize( wp_unslash( $_POST['gender_preference'] ) );
            if ( null === $gender_preference ) {
                wp_send_json_error( array( 'message' => YATOON_Gender_Preference::review_message() ) );
            }
        }

        if ( $name === '' && $phone === '' && $email === '' ) {
            wp_send_json_error( array( 'message' => __( 'Add a name, phone, or email.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_clients' );
        $data  = array(
            'customer_name'  => $name,
            'customer_email' => $email,
            'customer_phone' => $phone,
            'allergies'      => $allergies,
            'preferences'    => $prefs,
            'tags'           => $tags,
            'notes'          => $notes,
            'updated_at'     => current_time( 'mysql' ),
        );
        $formats = array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );
        if ( null !== $gender_preference ) {
            $data['gender_preference'] = $gender_preference;
            $formats[]                 = '%s';
        }

        if ( $client_id ) {
            yatoon_db_update( $table, $data, array( 'id' => $client_id ), $formats, array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        } else {
            $data['created_at'] = current_time( 'mysql' );
            yatoon_db_insert( $table, $data, array_merge( $formats, array( '%s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $client_id = (int) $wpdb->insert_id;
        }

        wp_send_json_success( array( 'message' => __( 'Client saved.', 'yatoon-booking-system' ), 'client_id' => $client_id ) );
    }

    public static function ajax_delete_client() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $staff_id  = absint( $_POST['staff_id'] ?? 0 );
        $client_id = absint( $_POST['client_id'] ?? 0 );
        if ( ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Staff session expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }
        if ( ! $staff_id || ! $client_id || ! self::staff_has_permission( $staff_id, 'manage_clients' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to delete clients.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        if ( ! YATOON_Client_Merge::erase_target( $client_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Merged profile history could not be removed.', 'yatoon-booking-system' ) ) );
        }
        yatoon_db_delete( $wpdb->prefix . 'yatoon_clients', array( 'id' => $client_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        wp_send_json_success( array( 'message' => __( 'Client deleted.', 'yatoon-booking-system' ) ) );
    }

    private static function whatsapp_link_for( $phone, $message ) {
        $digits = preg_replace( '/\D+/', '', (string) $phone );
        if ( ! $digits ) {
            return '';
        }
        return 'https://wa.me/' . $digits . '?text=' . rawurlencode( $message );
    }

    public static function ajax_send_message() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $staff_id   = absint( $_POST['staff_id'] ?? 0 );
        $client_id  = absint( $_POST['client_id'] ?? 0 );
        $booking_id = absint( $_POST['booking_id'] ?? 0 );
        $channel    = sanitize_key( wp_unslash( $_POST['channel'] ?? 'sms' ) );
        $message    = sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) );
        if ( ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Staff session expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }
        if ( ! $staff_id || ( ! $client_id && ! $booking_id ) || ! self::staff_has_permission( $staff_id, 'send_messages' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to message clients.', 'yatoon-booking-system' ) ) );
        }
        if ( $message === '' ) {
            wp_send_json_error( array( 'message' => __( 'Message cannot be empty.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        if ( $client_id ) {
            $client = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                "SELECT id, customer_name, customer_phone, customer_email FROM {$wpdb->prefix}yatoon_clients WHERE id = %d LIMIT 1",
                $client_id
            ) );
        } else {
            if ( ! self::staff_can_manage_booking( $staff_id, $booking_id, 'send_messages' ) ) {
                wp_send_json_error( array( 'message' => __( 'You do not have permission to message this appointment.', 'yatoon-booking-system' ) ) );
            }
            $client = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                "SELECT id, customer_name, customer_phone, customer_email FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d LIMIT 1",
                $booking_id
            ) );
        }
        if ( ! $client || empty( $client->customer_phone ) ) {
            wp_send_json_error( array( 'message' => __( 'This client does not have a phone number.', 'yatoon-booking-system' ) ) );
        }

        if ( $channel === 'whatsapp' ) {
            $link = self::whatsapp_link_for( $client->customer_phone, $message );
            if ( ! $link ) {
                wp_send_json_error( array( 'message' => __( 'Could not build WhatsApp link for this phone.', 'yatoon-booking-system' ) ) );
            }
            wp_send_json_success( array( 'message' => __( 'Open WhatsApp to send.', 'yatoon-booking-system' ), 'whatsapp_url' => $link ) );
        }

        if ( ! class_exists( 'YATOON_Twilio' ) || ! YATOON_Twilio::is_enabled() ) {
            wp_send_json_error( array( 'message' => __( 'SMS requires Twilio to be configured in Settings -> SMS.', 'yatoon-booking-system' ) ) );
        }

        $sent = YATOON_Twilio::send( $client->customer_phone, $message );
        if ( ! $sent ) {
            wp_send_json_error( array( 'message' => __( 'SMS failed. Check Twilio settings and logs.', 'yatoon-booking-system' ) ) );
        }

        wp_send_json_success( array( 'message' => __( 'SMS sent.', 'yatoon-booking-system' ) ) );
    }

    private static function upsert_client( $name, $email, $phone ) {
        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_clients' );
        $existing = 0;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ( $phone ) {
            $existing = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE customer_phone = %s LIMIT 1", $phone ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }
        if ( ! $existing && $email ) {
            $existing = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE customer_email = %s LIMIT 1", $email ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }

        $data = array(
            'customer_name'  => $name,
            'customer_email' => $email,
            'customer_phone' => $phone,
            'updated_at'     => current_time( 'mysql' ),
        );
        if ( $existing ) {
            yatoon_db_update( $table, $data, array( 'id' => $existing ), array( '%s', '%s', '%s', '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            return $existing;
        }
        $data['created_at'] = current_time( 'mysql' );
        yatoon_db_insert( $table, $data, array( '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return (int) $wpdb->insert_id;
    }
}
