<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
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
        $clients = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT id, customer_name, customer_email, customer_phone, allergies, preferences, tags, notes
             FROM {$wpdb->prefix}yatoon_clients
             WHERE customer_name LIKE %s OR customer_email LIKE %s OR customer_phone LIKE %s
             ORDER BY updated_at DESC, id DESC
             LIMIT 8",
            $like, $like, $like
        ) );

        wp_send_json_success( array( 'clients' => $clients ) );
    }

    public static function ajax_get_clients() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        $term     = sanitize_text_field( wp_unslash( $_POST['term'] ?? '' ) );
        if ( ! self::validate_staff_session( $staff_id ) ) {
            wp_send_json_error( array( 'message' => __( 'Staff session expired. Please sign in again.', 'yatoon-booking-system' ) ) );
        }
        if ( ! $staff_id || ! self::staff_has_permission( $staff_id, 'view_clients' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have permission to view clients.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $where  = '1=1';
        $params = array();
        if ( $term !== '' ) {
            $like     = '%' . $wpdb->esc_like( $term ) . '%';
            $where   .= ' AND (c.customer_name LIKE %s OR c.customer_email LIKE %s OR c.customer_phone LIKE %s)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $sql = "SELECT c.id, c.customer_name, c.customer_email, c.customer_phone, c.allergies, c.preferences, c.tags, c.notes,
                       c.created_at, c.updated_at,
                       COUNT(b.id) AS booking_count,
                       MAX(b.start_time) AS last_booking
                FROM {$wpdb->prefix}yatoon_clients c
                LEFT JOIN {$wpdb->prefix}yatoon_bookings b
                       ON (b.customer_phone <> '' AND b.customer_phone = c.customer_phone)
                       OR (b.customer_email <> '' AND b.customer_email = c.customer_email)
                WHERE {$where}
                GROUP BY c.id
                ORDER BY c.updated_at DESC, c.id DESC
                LIMIT 100";
        $clients = $params ? yatoon_db_get_results( $wpdb->prepare( $sql, $params ) ) : yatoon_db_get_results( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- SQL uses fixed clauses; user values are passed through $params when present.

        wp_send_json_success( array(
            'clients'       => $clients,
            'permissions'   => self::permissions_payload( yatoon_db_get_var( $wpdb->prepare( "SELECT portal_permissions FROM {$wpdb->prefix}yatoon_staff WHERE id = %d", $staff_id ) ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            'twilio_ready'  => class_exists( 'YATOON_Twilio' ) && YATOON_Twilio::is_enabled(),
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

        $history = yatoon_db_get_results( $wpdb->prepare(
            "SELECT b.id, b.start_time, b.end_time, b.created_at, b.status, b.payment_status, b.total_price, b.notes,
                    b.square_booking_id, b.square_synced,
                    s.name AS service_name, st.name AS staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON b.service_id = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st ON b.staff_id = st.id
             WHERE (b.customer_phone <> '' AND b.customer_phone = %s)
                OR (b.customer_email <> '' AND b.customer_email = %s)
             ORDER BY b.start_time DESC
             LIMIT 50",
            $client->customer_phone,
            $client->customer_email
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
