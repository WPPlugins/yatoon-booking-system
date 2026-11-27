<?php
/** Durable Square appointment saves. Provider calls never run inside a day lock. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class YATOON_Remote_Bookings {
    private static $own = '';
    public static function begin( $reference, array $data, array $options, $booking_id ) {
        $key = 'yatoon_remote_booking_' . hash( 'sha256', $reference );
        $lock = YATOON_Reliability::lock( $key );
        if ( is_wp_error( $lock ) ) { return $lock; }
        self::$own = $key;
        $hash_data = $data; unset( $hash_data['updated_at'] );
        $hash = hash( 'sha256', wp_json_encode( array( $hash_data, $options, absint( $booking_id ) ) ) );
        $existing = self::read( $key );
        if ( $existing ) {
            if ( ! hash_equals( $existing['hash'], $hash ) ) { return new WP_Error( 'remote_changed', __( 'This save is already in progress. Reopen the editor before changing its details.', 'yatoon-booking-system' ) ); }
            if ( 'complete' === $existing['phase'] ) { self::finish_events( $existing ); }
            return $existing;
        }
        $intent = array( 'key' => $key, 'reference' => substr( hash( 'sha256', $reference ), 0, 16 ), 'hash' => $hash, 'data' => $data, 'options' => $options, 'booking_id' => absint( $booking_id ), 'phase' => 'prepared', 'created' => time(), 'idempotency' => 'ybs-' . substr( hash( 'sha256', $reference ), 0, 40 ) );
        if ( $booking_id ) {
            global $wpdb; $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d", $booking_id ), ARRAY_A );
            if ( ! $row ) { return new WP_Error( 'booking_missing', __( 'Appointment not found.', 'yatoon-booking-system' ) ); }
            $intent['expected'] = array_intersect_key( $row, array_flip( array( 'staff_id', 'service_id', 'start_time', 'end_time', 'status', 'square_booking_id', 'updated_at' ) ) );
        }
        return self::save( $intent ) ? $intent : new WP_Error( 'remote_storage', __( 'The recovery record could not be saved. No appointment was sent to Square.', 'yatoon-booking-system' ) );
    }
    public static function read( $key ) {
        $stored = get_option( $key, '' );
        if ( ! $stored ) { $stored = get_option( str_replace( 'yatoon_remote_booking_', 'yatoon_remote_saved_', $key ), '' ); }
        return $stored ? json_decode( YATOON_Crypto::decrypt( $stored ), true ) : null;
    }
    public static function save( array &$intent ) {
        $intent['updated'] = microtime( true );
        $stored = YATOON_Crypto::encrypt( wp_json_encode( $intent ) );
        if ( false === $stored ) { return false; }
        $key = 'complete' === $intent['phase'] ? str_replace( 'yatoon_remote_booking_', 'yatoon_remote_saved_', $intent['key'] ) : $intent['key'];
        $saved = update_option( $key, $stored, false );
        if ( $saved && 'complete' === $intent['phase'] ) { delete_option( $intent['key'] ); }
        return $saved;
    }
    public static function request( array &$intent, $payload, $remote_id = '', $version = null ) {
        if ( empty( $intent['payload'] ) ) {
            $intent['payload'] = $payload; $intent['remote_id'] = $remote_id; $intent['version'] = $version;
            if ( ! self::save( $intent ) ) { return new WP_Error( 'remote_storage', __( 'The recovery record could not be saved. No appointment was sent to Square.', 'yatoon-booking-system' ) ); }
        }
        $api = new YATOON_Square_API();
        $result = $intent['remote_id']
            ? $api->update_booking( $intent['remote_id'], $intent['payload'], $intent['version'], $intent['idempotency'] )
            : $api->create_booking( $intent['payload'], $intent['idempotency'] );
        if ( is_wp_error( $result ) || empty( $result['booking']['id'] ) ) {
            if ( is_wp_error( $result ) && self::definitely_rejected( $result ) ) {
                // Square (or our own pre-check) refused the request, so nothing was applied. Drop the
                // recovery record and show the real reason; the save can be corrected and tried again.
                delete_option( $intent['key'] );
                return $result;
            }
            $intent['error'] = 'provider_result_unconfirmed';
            $intent['last_error'] = is_wp_error( $result ) ? substr( wp_strip_all_tags( $result->get_error_message() ), 0, 300 ) : 'Square returned no booking.';
            self::save( $intent );
            $unknown = __( 'The Square result is not confirmed. Recovery will check this save; do not create another appointment for the same time.', 'yatoon-booking-system' );
            if ( ! empty( $intent['last_error'] ) ) { $unknown .= ' ' . sprintf( /* translators: %s: error text from Square or the site. */ __( 'Last answer: %s', 'yatoon-booking-system' ), $intent['last_error'] ); }
            return new WP_Error( 'square_result_unknown', $unknown );
        }
        $intent['phase'] = 'accepted'; $intent['remote_id'] = $result['booking']['id']; $intent['result'] = $result['booking']; unset( $intent['error'] );
        if ( ! self::save( $intent ) ) { return new WP_Error( 'remote_storage', __( 'Square accepted the appointment. Its local confirmation needs recovery; do not create it again.', 'yatoon-booking-system' ) ); }
        return $result;
    }
    /** True only when the request provably did not change anything: a 4xx answer (not a timeout or rate limit) or a refusal made before sending. */
    private static function definitely_rejected( WP_Error $error ) {
        $data = $error->get_error_data();
        $status = is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
        if ( $status >= 400 && $status < 500 && ! in_array( $status, array( 408, 429 ), true ) ) { return true; }
        return in_array( $error->get_error_code(), array( 'staff_hours_booking', 'staff_hours_unavailable', 'staff_hours_timezone', 'square_native_addons', 'square_booking_changed', 'no_token' ), true );
    }

    /** Admin decision for a save that cannot be confirmed: forget it after checking Square. Accepted saves are never discarded. */
    public static function discard( $reference ) {
        foreach ( self::pending() as $intent ) {
            if ( (string) $intent['reference'] !== (string) $reference || 'accepted' === ( $intent['phase'] ?? '' ) ) { continue; }
            $lock = YATOON_Reliability::lock( $intent['key'], 0 );
            if ( is_wp_error( $lock ) ) { return false; }
            try { delete_option( $intent['key'] ); return true; } finally { YATOON_Reliability::unlock( $lock ); }
        }
        return false;
    }

    public static function apply( array &$intent ) {
        global $wpdb;
        if ( 'complete' === $intent['phase'] ) { self::finish_events( $intent ); return absint( $intent['booking_id'] ); }
        $check = YATOON_Reliability::transactional( array( $wpdb->prefix . 'yatoon_bookings', $wpdb->prefix . 'yatoon_booking_options' ) );
        if ( is_wp_error( $check ) ) { return $check; }
        $data = $intent['data']; $id = absint( $intent['booking_id'] );
        $data['square_booking_id'] = $intent['remote_id']; $data['square_synced'] = 1;
        if ( ! isset( $intent['event_before'] ) ) {
            $previous = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id=%s" , $intent['remote_id'] ), ARRAY_A );
            if ( $wpdb->last_error ) { return new WP_Error( 'event_snapshot', __( 'The appointment could not be prepared for local recovery.', 'yatoon-booking-system' ) ); }
            $intent['event_before'] = array();
            foreach ( (array) $previous as $row ) { $intent['event_before'][ (int) $row['id'] ] = YATOON_Booking_Events::snapshot( $row ); }
            if ( $id && ! isset( $intent['event_before'][ $id ] ) ) {
                $before = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d", $id ), ARRAY_A );
                if ( $before ) { $intent['event_before'][ $id ] = YATOON_Booking_Events::snapshot( $before ); }
            }
            if ( ! self::save( $intent ) ) { return new WP_Error( 'event_snapshot', __( 'The appointment recovery record could not be saved.', 'yatoon-booking-system' ) ); }
        }
        if ( ! $id ) {
            $id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id=%s AND service_id=%d AND start_time=%s LIMIT 1", $intent['remote_id'], $data['service_id'], $data['start_time'] ) );
        }
        $sync_order = isset( $intent['event_before'][ $id ] ) && (float) $intent['event_before'][ $id ]['total_price'] !== (float) $data['total_price']
            && yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'yatoon_orders' ) ) );
        if ( $sync_order ) {
            if ( ! class_exists( 'YATOON_Commerce' ) && ! YATOON_Feature_Modules::ensure_loaded( 'commerce' ) ) { return new WP_Error( 'invoice_unavailable', __( 'The existing invoice needs recovery before this appointment can be updated.', 'yatoon-booking-system' ) ); }
            $order_check = YATOON_Reliability::transactional( array( $wpdb->prefix . 'yatoon_orders', $wpdb->prefix . 'yatoon_order_items', $wpdb->prefix . 'yatoon_payments', $wpdb->prefix . 'yatoon_invoices' ) );
            if ( is_wp_error( $order_check ) ) { return $order_check; }
        }
        if ( false === yatoon_db_query( 'START TRANSACTION' ) ) { return new WP_Error( 'transaction_failed', __( 'The appointment transaction could not start.', 'yatoon-booking-system' ) ); }
        try {
            if ( $id ) {
                $current = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d FOR UPDATE", $id ), ARRAY_A );
                if ( ! $current ) { throw new RuntimeException( 'booking_missing' ); }
                $already_applied = true;
                foreach ( $data as $field => $value ) { if ( 'updated_at' !== $field && (string) ( $current[ $field ] ?? '' ) !== (string) $value ) { $already_applied = false; break; } }
                if ( ! $already_applied ) { foreach ( (array) ( $intent['expected'] ?? array() ) as $field => $value ) { if ( (string) ( $current[ $field ] ?? '' ) !== (string) $value ) { throw new RuntimeException( 'booking_changed' ); } } }
                if ( false === yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', $data, array( 'id' => $id ) ) ) { throw new RuntimeException( 'booking_update' ); }
                if ( false === yatoon_db_delete( $wpdb->prefix . 'yatoon_booking_options', array( 'booking_id' => $id ) ) ) { throw new RuntimeException( 'option_delete' ); }
            } else {
                $data['status'] = 'confirmed'; $data['payment_status'] = 'unpaid';
                $data['created_at'] = current_time( 'mysql' ); $data['created_at_gmt'] = current_time( 'mysql', true );
                if ( ! yatoon_db_insert( $wpdb->prefix . 'yatoon_bookings', $data ) ) { throw new RuntimeException( 'booking_insert' ); }
                $id = (int) $wpdb->insert_id;
            }
            foreach ( $intent['options'] as $option_id ) {
                if ( ! yatoon_db_insert( $wpdb->prefix . 'yatoon_booking_options', array( 'booking_id' => $id, 'option_id' => absint( $option_id ) ) ) ) { throw new RuntimeException( 'option_insert' ); }
            }
            if ( ! empty( $intent['result']['appointment_segments'] ) ) { yatoon_reconcile_square_booking_segments( $intent['result'], true ); }
            if ( $sync_order && ! YATOON_Commerce::sync_staff_booking_order( $id ) ) { throw new RuntimeException( 'invoice_update' ); }
            // Same price, but the visit now waits for (or no longer waits for) a confirmed price: refresh the invoice status.
            if ( ! $sync_order && array_key_exists( 'square_price_pending', $data ) && ( class_exists( 'YATOON_Commerce' ) || ( class_exists( 'YATOON_Feature_Modules' ) && YATOON_Feature_Modules::ensure_loaded( 'commerce' ) ) ) && method_exists( 'YATOON_Commerce', 'refresh_booking_orders' ) ) { YATOON_Commerce::refresh_booking_orders( $id ); }
            if ( false === yatoon_db_query( 'COMMIT' ) ) { throw new RuntimeException( 'commit' ); }
        } catch ( Throwable $exception ) {
            yatoon_db_query( 'ROLLBACK' );
            return new WP_Error( 'square_local_recovery', __( 'Square accepted the appointment, but its local save failed. Recovery will retry; do not create it again.', 'yatoon-booking-system' ) );
        }
        $intent['booking_id'] = $id; $intent['phase'] = 'complete'; unset( $intent['payload'], $intent['result'], $intent['options'], $intent['data'] );
        // Preserve the hash/reference so retries cannot create a second booking.
        if ( ! self::save( $intent ) ) { return new WP_Error( 'remote_storage', __( 'The appointment was saved. Recovery confirmation is pending; reload before trying again.', 'yatoon-booking-system' ) ); }
        self::finish_events( $intent );
        return $id;
    }

    /** A completed receipt can finish its post-commit work on a safe retry. */
    private static function finish_events( array &$intent ) {
        if ( ! isset( $intent['event_before'] ) ) { return; }
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id=%s ORDER BY id", $intent['remote_id'] ) );
        if ( $wpdb->last_error ) { return; }
        foreach ( (array) $rows as $row ) {
            $before = $intent['event_before'][ (int) $row->id ] ?? null;
            YATOON_Booking_Events::saved( (int) $row->id, $before, null === $before );
        }
        unset( $intent['event_before'] );
        self::save( $intent );
    }
    public static function pending() {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'yatoon_remote_booking_' ) . '%' ) );
        $pending = array();
        foreach ( (array) $rows as $row ) {
            $intent = json_decode( YATOON_Crypto::decrypt( $row->option_value ), true );
            if ( is_array( $intent ) && 'complete' !== ( $intent['phase'] ?? '' ) ) { $pending[] = $intent; }
        }
        return $pending;
    }
    public static function holds() {
        $holds = array();
        foreach ( self::pending() as $intent ) {
            if ( $intent['key'] === self::$own || $intent['created'] < time() - 600 ) { continue; }
            $data = $intent['data']; $rules = YATOON_Business_Hours::get_service_scheduling_rules( $data['service_id'] );
            $holds[] = array( 'booking_id' => absint( $intent['booking_id'] ?? 0 ), 'staff_id' => $data['staff_id'], 'start_time' => $data['start_time'], 'end_time' => $data['end_time'], 'service_id' => $data['service_id'], 'booking_timezone' => $data['booking_timezone'], 'pad_before' => $rules['buffer_before'], 'pad_after' => $rules['buffer_after'], 'location_id' => absint( $data['location_id'] ?? 0 ), 'resources' => self::resources( $data ), 'resource_end_time' => ( new DateTime( $data['end_time'], new DateTimeZone( $data['booking_timezone'] ) ) )->modify( '+' . (int) $rules['cleanup_time'] . ' minutes' )->format( 'Y-m-d H:i:s' ), 'staff_windows' => array( array( ( new DateTime( $data['start_time'], new DateTimeZone( $data['booking_timezone'] ) ) )->getTimestamp(), ( new DateTime( $data['end_time'], new DateTimeZone( $data['booking_timezone'] ) ) )->getTimestamp() ) ) );
        }
        return $holds;
    }
    private static function resources( $data ) {
        if ( ! class_exists( 'YATOON_Feature_Modules' ) || ! YATOON_Feature_Modules::enabled( 'resources' ) ) { return array(); }
        global $wpdb;
        return (array) $wpdb->get_results( $wpdb->prepare( "SELECT r.id,rs.quantity_required needed FROM {$wpdb->prefix}yatoon_resources r JOIN {$wpdb->prefix}yatoon_resource_services rs ON rs.resource_id=r.id WHERE rs.service_id=%d AND r.is_active=1 AND (r.location_id=0 OR r.location_id=%d)", $data['service_id'], absint( $data['location_id'] ?? 0 ) ), ARRAY_A );
    }
    public static function recover() {
        self::prune_completed();
        if ( ! class_exists( 'YATOON_Square_API' ) || YATOON_Reliability::maintenance_busy() ) { return; }
        foreach ( array_slice( self::pending(), 0, 20 ) as $intent ) {
            $lock = YATOON_Reliability::lock( $intent['key'], 0 );
            if ( is_wp_error( $lock ) ) { continue; }
            $days = array(); $booking_lock = array();
            try {
                $intent = self::read( $intent['key'] );
                if ( ! $intent || 'complete' === $intent['phase'] || empty( $intent['payload'] ) ) { continue; }
                self::$own = $intent['key'];
                if ( $intent['booking_id'] ) {
                    $booking_lock = YATOON_Booking_Lock::acquire_booking( $intent['booking_id'] );
                    if ( false === $booking_lock ) { $booking_lock = array(); continue; }
                }
                if ( 'accepted' !== $intent['phase'] ) {
                    $result = self::request( $intent, $intent['payload'] );
                    if ( is_wp_error( $result ) ) { continue; }
                }
                $days = YATOON_Booking_Lock::acquire( $intent['data']['start_time'], $intent['data']['end_time'] );
                if ( false === $days ) { $days = array(); continue; }
                self::apply( $intent );
            } finally { self::$own = ''; YATOON_Booking_Lock::release( $days ); YATOON_Booking_Lock::release( $booking_lock ); YATOON_Reliability::unlock( $lock ); }
        }
    }
    /** Prevent a recovered appointment from reintroducing erased local identifiers. */
    public static function erase_local_identity( $email ) {
        $hash = hash_hmac( 'sha256', strtolower( $email ), wp_salt( 'auth' ) );
        $retained = false;
        foreach ( self::pending() as $intent ) {
            if ( strtolower( $intent['data']['customer_email'] ?? '' ) !== strtolower( $email ) && ( $intent['erasure_hash'] ?? '' ) !== $hash ) { continue; }
            $lock = YATOON_Reliability::lock( $intent['key'] );
            if ( is_wp_error( $lock ) ) { return $lock; }
            try {
                $intent = self::read( $intent['key'] );
                if ( ! $intent || 'complete' === $intent['phase'] ) { continue; }
                $intent['erasure_hash'] = $hash;
                $attachment_id = absint( $intent['data']['design_attachment_id'] ?? 0 );
                if ( $attachment_id && get_post( $attachment_id ) && ! wp_delete_attachment( $attachment_id, true ) ) { return new WP_Error( 'remote_privacy_photo', __( 'A pending reference photo could not be removed. Please retry.', 'yatoon-booking-system' ) ); }
                $intent['data'] = array_merge( $intent['data'], YATOON_Privacy::booking_personal_fields() );
                if ( ! self::save( $intent ) ) { return new WP_Error( 'remote_privacy_storage', __( 'A pending Square save could not be anonymized. Retry erasure after recovery.', 'yatoon-booking-system' ) ); }
                $retained = true;
            } finally { YATOON_Reliability::unlock( $lock ); }
        }
        return $retained;
    }
    public static function prune_completed() {
        global $wpdb;
        $names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 1000", $wpdb->esc_like( 'yatoon_remote_saved_' ) . '%' ) );
        foreach ( (array) $names as $name ) {
            $intent = self::read( $name );
            if ( $intent && isset( $intent['event_before'] ) ) {
                $lock = YATOON_Reliability::lock( $intent['key'], 0 );
                if ( is_wp_error( $lock ) ) { continue; }
                try { $intent = self::read( $name ); if ( $intent ) { self::finish_events( $intent ); } }
                finally { YATOON_Reliability::unlock( $lock ); }
            }
            if ( $intent && (int) ( $intent['created'] ?? 0 ) < time() - 90 * DAY_IN_SECONDS ) { delete_option( $name ); }
        }
    }
    public static function notice() {
        if ( ! YATOON_Access::owner() ) { return; }
        $pending = array_filter( self::pending(), static function( $intent ) { return $intent['created'] < time() - 900; } );
        if ( $pending ) {
            echo '<div class="notice notice-error"><p>' . esc_html__( 'Square appointment saves need recovery. Do not create replacements until these references have been reconciled:', 'yatoon-booking-system' ) . ' ' . esc_html( implode( ', ', array_column( $pending, 'reference' ) ) ) . ' <a class="button" href="' . esc_url( admin_url( 'admin.php?page=yatoon-checkout-recovery' ) ) . '">' . esc_html__( 'Review recovery', 'yatoon-booking-system' ) . '</a></p></div>';
        }
    }
}
add_action( 'yatoon_checkout_reconcile', array( 'YATOON_Remote_Bookings', 'recover' ) );
add_action( 'admin_notices', array( 'YATOON_Remote_Bookings', 'notice' ) );
