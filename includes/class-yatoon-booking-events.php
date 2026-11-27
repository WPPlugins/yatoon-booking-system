<?php
/** Post-commit lifecycle notifications shared by staff and Square recovery writes. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class YATOON_Booking_Events {
    public static function fingerprint( array $row ) {
        $values = array();
        foreach ( array( 'service_id', 'staff_id', 'start_time', 'end_time', 'booking_timezone', 'customer_name', 'customer_email', 'customer_phone', 'notes', 'total_price' ) as $field ) {
            $values[] = (string) ( $row[ $field ] ?? '' );
        }
        return hash_hmac( 'sha256', wp_json_encode( $values ), wp_salt( 'nonce' ) );
    }

    /** Recovery receipts retain the previous interval, without old contact details. */
    public static function snapshot( array $row ) {
        $snapshot = array_intersect_key( $row, array_flip( array( 'id', 'service_id', 'staff_id', 'start_time', 'end_time', 'booking_timezone', 'total_price' ) ) );
        $snapshot['_event_data_hash'] = self::fingerprint( $row );
        return $snapshot;
    }

    public static function saved( $booking_id, $before = null, $created = false, $options_changed = false ) {
        global $wpdb;
        $row = yatoon_db_get_row( $wpdb->prepare(
            "SELECT b.*, s.name AS service_name, st.name AS staff_name FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id=b.service_id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st ON st.id=b.staff_id WHERE b.id=%d", absint( $booking_id )
        ), ARRAY_A );
        if ( ! $row ) { return; }
        $row = (array) $row;
        $row['booking_id'] = (int) $booking_id;
        if ( $created ) {
            do_action( 'yatoon_booking_created', $row );
            return;
        }
        $before = (array) $before;
        $old_hash = $before['_event_data_hash'] ?? self::fingerprint( $before );
        $changed = $options_changed || ! hash_equals( $old_hash, self::fingerprint( $row ) );
        if ( ! $changed ) { return; }
        do_action( 'yatoon_booking_updated', $row, $before );
        // A notes/customer edit must not reset reminders that were already sent.
        foreach ( array( 'service_id', 'staff_id', 'start_time', 'end_time', 'booking_timezone' ) as $field ) {
            if ( (string) ( $before[ $field ] ?? '' ) !== (string) ( $row[ $field ] ?? '' ) ) {
                do_action( 'yatoon_booking_rescheduled', (object) $row );
                break;
            }
        }
    }

    public static function cancelled( array $rows ) {
        foreach ( $rows as $row ) {
            $row = (object) $row;
            $old_status = (string) $row->status;
            $row->status = 'cancelled';
            wp_clear_scheduled_hook( 'yatoon_send_reminder', array( (int) $row->id ) );
            wp_clear_scheduled_hook( 'yatoon_send_review_request', array( (int) $row->id ) );
            do_action( 'yatoon_booking_cancelled', $row );
            do_action( 'yatoon_booking_status_changed', (int) $row->id, 'cancelled', $old_status );
        }
    }
}
