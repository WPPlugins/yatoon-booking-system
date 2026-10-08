<?php
/** Shared database and request safeguards. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class YATOON_Reliability {
    public static $maintenance_owner = false;

    public static function maintenance_busy() {
        if ( self::$maintenance_owner ) { return false; }
        global $wpdb;
        // Read directly: a request that began before restore may have cached options.
        $active = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", 'yatoon_restore_maintenance' ) );
        if ( ! $active ) { return false; }
        $name = 'yatoon_' . substr( hash( 'sha256', $wpdb->prefix . '|backup-privacy' ), 0, 48 );
        return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $name ) );
    }

    public static function guard_ajax( $action, $result ) {
        if ( $result && 0 === strpos( (string) $action, 'yatoon_' ) && self::maintenance_busy() ) {
            wp_send_json_error( array( 'message' => __( 'The booking system is being restored. Please wait and try again; do not start another payment.', 'yatoon-booking-system' ), 'error_code' => 'maintenance', 'retry_safe' => false ), 503 );
        }
    }

    public static function guard_rest( $result, $server, $request ) {
        if ( 0 === strpos( $request->get_route(), '/yatoon' ) && ! in_array( $request->get_method(), array( 'GET', 'HEAD', 'OPTIONS' ), true ) && self::maintenance_busy() ) {
            return new WP_Error( 'yatoon_maintenance', __( 'The booking system is being restored. Please try again later.', 'yatoon-booking-system' ), array( 'status' => 503 ) );
        }
        return $result;
    }

    public static function fresh_nonce() {
        nocache_headers();
        header( 'Cache-Control: no-store, private, max-age=0', true );
        if ( class_exists( 'YATOON_Request_Guard' ) ) { YATOON_Request_Guard::enforce( 'nonce_refresh', 60, 10 ); }
        wp_send_json_success( array( 'nonce' => wp_create_nonce( 'yatoon_frontend_nonce' ) ) );
    }

    public static function checkout_challenge( $request ) {
        if ( '1' !== get_option( 'yatoon_turnstile_enabled', '0' ) ) { return true; }
        $secret = YATOON_Crypto::get_option( 'yatoon_turnstile_secret_key', '' );
        $token = sanitize_text_field( wp_unslash( $request['cf_turnstile_response'] ?? '' ) );
        $reference = YATOON_Checkout_Recovery::reference( $request );
        $key = 'yatoon_checkout_challenge_' . hash( 'sha256', $token . '|' . $reference . '|' . YATOON_Request_Guard::client_ip() );
        if ( $token && get_transient( $key ) ) { return true; }
        if ( ! $secret || ! $token || ! $reference ) { return new WP_Error( 'challenge_required', __( 'The security check did not complete. Please try again.', 'yatoon-booking-system' ) ); }
        $response = wp_remote_post( 'https://challenges.cloudflare.com/turnstile/v0/siteverify', array( 'timeout' => 10, 'body' => array( 'secret' => $secret, 'response' => $token, 'remoteip' => YATOON_Request_Guard::client_ip() ) ) );
        $body = ! is_wp_error( $response ) ? json_decode( wp_remote_retrieve_body( $response ), true ) : array();
        if ( empty( $body['success'] ) ) { return new WP_Error( 'challenge_failed', __( 'The security check failed. Please try again.', 'yatoon-booking-system' ) ); }
        set_transient( $key, '1', 90 );
        return true;
    }

    public static function enqueue_nonce_refresh() {
        if ( wp_script_is( 'sbs-frontend-js', 'enqueued' ) ) {
            wp_enqueue_script( 'yatoon-nonce-refresh', YATOON_PLUGIN_URL . 'assets/js/yatoon-nonce-refresh.js', array( 'jquery' ), YATOON_VERSION, true );
        }
    }
    public static function lock( $scope, $timeout = 8 ) {
        global $wpdb;
        if ( ! YATOON_Booking_Lock::is_supported() ) {
            return new WP_Error( 'database_locks', __( 'Booking changes are unavailable on this database. Check Tools → Site Health.', 'yatoon-booking-system' ) );
        }
        $name = 'yatoon_' . substr( hash( 'sha256', $wpdb->prefix . '|' . $scope ), 0, 48 );
        if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,%d)', $name, max( 0, (int) $timeout ) ) ) ) {
            return new WP_Error( 'operation_busy', __( 'Another update is in progress. Please try again.', 'yatoon-booking-system' ) );
        }
        register_shutdown_function( array( __CLASS__, 'unlock' ), $name );
        return $name;
    }

    public static function unlock( $name ) {
        global $wpdb;
        if ( is_string( $name ) && $name ) { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); }
    }

    public static function transactional( array $tables ) {
        global $wpdb;
        foreach ( array_unique( $tables ) as $table ) {
            $row = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name=%s', $table ) );
            if ( ! $row || 'INNODB' !== strtoupper( (string) $row->Engine ) ) {
                return new WP_Error( 'transactional_tables_required', __( 'This operation requires all affected tables to use InnoDB. Ask your host to check the database engines.', 'yatoon-booking-system' ) );
            }
        }
        return true;
    }

    /** One state mutation, including a fresh interval/resource check. */
    public static function booking_status( $id, $status, $expected = '' ) {
        global $wpdb;
        $id = absint( $id );
        $locks = YATOON_Booking_Lock::acquire_booking( $id );
        if ( false === $locks ) { return YATOON_Booking_Lock::failure_wp_error(); }
        try {
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d", $id ) );
            if ( ! $row ) { return new WP_Error( 'booking_missing', __( 'Appointment not found.', 'yatoon-booking-system' ) ); }
            if ( $expected && $row->status !== $expected ) { return new WP_Error( 'booking_changed', __( 'This appointment changed. Reload before continuing.', 'yatoon-booking-system' ) ); }
            if ( $row->status === $status ) { return array( 'changed' => false, 'old' => $row->status ); }
            $free = array_map( 'strtolower', yatoon_non_occupying_statuses() );
            if ( ! in_array( strtolower( $status ), $free, true ) && in_array( strtolower( $row->status ), $free, true ) ) {
                if ( ! absint( $row->staff_id ) || ! absint( $row->service_id ) || strtotime( $row->end_time ) <= strtotime( $row->start_time ) ) { return new WP_Error( 'booking_assignment', __( 'Assign a valid service, staff member and time before restoring this appointment.', 'yatoon-booking-system' ) ); }
                $tz = ! empty( $row->booking_timezone ) ? new DateTimeZone( $row->booking_timezone ) : yatoon_timezone( absint( $row->location_id ?? 0 ) ?: null );
                $start = new DateTime( $row->start_time, $tz );
                $end = new DateTime( $row->end_time, $tz );
                $days = YATOON_Booking_Lock::acquire( ( clone $start )->modify( '-2 days' ), ( clone $end )->modify( '+2 days' ) );
                if ( false === $days ) { return YATOON_Booking_Lock::failure_wp_error(); }
                $locks = array_merge( $locks, $days );
                $pieces = class_exists( 'YATOON_Service_Stages' ) ? YATOON_Service_Stages::expand( array( $row ), $tz ) : array( $row );
                foreach ( $pieces as $piece ) {
                    $from = new DateTime( $piece->start_time, $tz );
                    $to = new DateTime( $piece->end_time, $tz );
                    if ( YATOON_Business_Hours::staff_has_buffered_conflict( $row->staff_id, $row->service_id, $from, $to, $id ) ) {
                        return new WP_Error( 'booking_conflict', __( 'This time is occupied. Choose another time before restoring this appointment.', 'yatoon-booking-system' ) );
                    }
                }
                if ( class_exists( 'YATOON_Resources' ) && ! YATOON_Resources::is_available( $row->service_id, $start, $end, $id, absint( $row->location_id ?? 0 ) ?: null ) ) {
                    return new WP_Error( 'resource_conflict', __( 'A required resource is occupied at this time.', 'yatoon-booking-system' ) );
                }
            }
            if ( $wpdb->last_error ) { return new WP_Error( 'booking_validation', __( 'Availability could not be checked. Retry before changing this appointment.', 'yatoon-booking-system' ) ); }
            $changed = yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', array( 'status' => $status, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $id, 'status' => $row->status ) );
            if ( 1 !== $changed ) { return new WP_Error( 'booking_changed', __( 'The appointment could not be updated. Reload before continuing.', 'yatoon-booking-system' ) ); }
            $old_status = $row->status;
            if ( 'no_show' === $status ) { do_action( 'yatoon_booking_marked_no_show', $id ); }
            if ( 'cancelled' === $status ) { $row->status = $status; do_action( 'yatoon_booking_cancelled', $row ); }
            do_action( 'yatoon_booking_status_changed', $id, $status, $old_status );
            return array( 'changed' => true, 'old' => $old_status );
        } catch ( Throwable $exception ) {
            return new WP_Error( 'booking_update_failed', __( 'The appointment could not be updated safely.', 'yatoon-booking-system' ) );
        } finally { YATOON_Booking_Lock::release( $locks ); }
    }

    public static function schema_notice() {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        if ( get_option( 'yatoon_booking_slot_guard_conflicts' ) || get_option( 'yatoon_payment_reference_conflict' ) ) {
            echo '<div class="notice notice-error"><p>' . esc_html__( 'Yatoon database protection is incomplete because historical appointments or payment references conflict. Resolve these records under Bookings, then retry the database update. Existing records have been preserved.', 'yatoon-booking-system' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=yatoon-bookings' ) ) . '">' . esc_html__( 'Open bookings', 'yatoon-booking-system' ) . '</a></p></div>';
        }
        $state = (array) get_option( 'yatoon_migration_status_v1', array() );
        if ( in_array( $state['status'] ?? '', array( 'backup_failed', 'restore_failed' ), true ) ) {
            echo '<div class="notice notice-error"><p>' . esc_html( $state['error'] ?? __( 'Yatoon backup protection needs attention.', 'yatoon-booking-system' ) ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=yatoon-operations&tab=reliability' ) ) . '">' . esc_html__( 'Review backup protection', 'yatoon-booking-system' ) . '</a></p></div>';
        }
    }
}
add_action( 'admin_notices', array( 'YATOON_Reliability', 'schema_notice' ) );
add_action( 'check_ajax_referer', array( 'YATOON_Reliability', 'guard_ajax' ), 10, 2 );
add_filter( 'rest_pre_dispatch', array( 'YATOON_Reliability', 'guard_rest' ), 10, 3 );
add_action( 'wp_ajax_yatoon_refresh_nonce', array( 'YATOON_Reliability', 'fresh_nonce' ) );
add_action( 'wp_ajax_nopriv_yatoon_refresh_nonce', array( 'YATOON_Reliability', 'fresh_nonce' ) );
add_action( 'wp_enqueue_scripts', array( 'YATOON_Reliability', 'enqueue_nonce_refresh' ), 100 );
