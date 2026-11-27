<?php
/** Durable Square refunds for payments without an appointment. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

trait YATOON_Checkout_Square_Refunds {
    private static function request_square_refund( $reference, $notify ) {
        global $wpdb;
        // Booking creation takes the same attempt lock before writing an appointment.
        $attempt = 'yatoon_attempt_' . md5( home_url() . '|' . $reference );
        if ( true !== YATOON_Booking_Lock::get_lock( $attempt, 5 ) ) { return 'busy'; }
        $lock = self::payment_lock( $reference, 5 );
        try {
            if ( is_wp_error( $lock ) ) { return $lock; }
            $row = self::lookup( $reference );
            if ( ! $row || 'square' !== $row->provider || ! $row->payment_id || (int) $row->amount_minor < 1
                || ! in_array( $row->state, array( 'paid_unbooked', 'payment_review' ), true ) ) { return 'unavailable'; }
            $booking = $wpdb->get_var( $wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE client_reference=%s OR deposit_intent_id=%s LIMIT 1",
                $reference, 'square:' . $row->payment_id
            ) );
            if ( $booking || $wpdb->last_error ) { return 'unavailable'; }

            // Persist the intent before contacting Square. If the response is
            // lost, the worker resends the same request with the same key.
            $changes = array(
                'state'                => 'refund_pending',
                'refund_status'        => 'submitting',
                'refund_notify'        => (int) $notify,
                'refund_next_check_at' => gmdate( 'Y-m-d H:i:s', time() + 90 ),
                'updated_at'           => gmdate( 'Y-m-d H:i:s' ),
            );
            if ( 1 !== yatoon_db_update( self::table(), $changes, array( 'reference' => $reference, 'state' => $row->state ) ) ) {
                return new WP_Error( 'refund_save_failed', __( 'Could not save the refund request.', 'yatoon-booking-system' ) );
            }
            Yatoon_Square_Payments::schedule_refund_check( time() + 90 );
            return self::advance_square_refund( self::lookup( $reference ), new YATOON_Square_API() );
        } finally {
            if ( ! is_wp_error( $lock ) ) { YATOON_Reliability::unlock( $lock ); }
            YATOON_Booking_Lock::release_lock( $attempt );
        }
    }

    /** Called by the bounded refund worker. */
    public static function poll_square_refund( $reference, $api ) {
        $lock = self::payment_lock( $reference, 0 );
        if ( is_wp_error( $lock ) ) { return; }
        try {
            $row = self::lookup( $reference );
            if ( ! $row || 'square' !== $row->provider || 'refund_pending' !== $row->state
                || ( $row->refund_next_check_at && strtotime( $row->refund_next_check_at . ' UTC' ) > time() ) ) { return; }
            if ( false === yatoon_db_update( self::table(), array( 'refund_next_check_at' => gmdate( 'Y-m-d H:i:s', time() + 300 ) ), array( 'reference' => $reference ) ) ) { return; }
            self::advance_square_refund( $row, $api );
        } finally {
            YATOON_Reliability::unlock( $lock );
        }
    }

    private static function advance_square_refund( $row, $api ) {
        if ( ! $row ) { return 'pending'; }
        $amount = (int) $row->amount_minor;
        $currency = strtoupper( (string) $row->currency );
        if ( $row->refund_id ) {
            $response = $api->get_refund( $row->refund_id );
        } else {
            // Keep the historical key, including its prefix, for older attempts.
            $key = 'yatoon-rcv-' . substr( hash( 'sha256', implode( '|', array( $row->reference, $row->provider, $row->payment_id, $amount ) ) ), 0, 40 );
            $response = $api->refund_payment( $row->payment_id, $amount, $currency, $key, 'Checkout recovery: appointment could not be confirmed (' . $row->reference . ')' );
        }
        if ( is_wp_error( $response ) ) {
            // A server/network error can arrive after Square accepted the refund.
            // Leave the durable request pending until it can be checked safely.
            return 'pending';
        }
        $refund = $response['refund'] ?? array();
        $id = (string) ( $refund['id'] ?? '' );
        $status = strtolower( (string) ( $refund['status'] ?? '' ) );
        if ( ! $id || ( $row->refund_id && $id !== $row->refund_id ) || ( $refund['payment_id'] ?? '' ) !== $row->payment_id
            || (int) ( $refund['amount_money']['amount'] ?? -1 ) !== $amount || ( $refund['amount_money']['currency'] ?? '' ) !== $currency
            || ! in_array( $status, array( 'pending', 'completed', 'failed', 'rejected' ), true ) ) { return 'pending'; }

        $state = 'pending' === $status ? 'refund_pending' : ( 'completed' === $status ? 'resolved' : 'refund_failed' );
        $changes = array(
            'state'         => $state,
            'refund_id'     => $id,
            'refund_status' => $status,
            'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
        );
        if ( 'refund_pending' !== $state ) { $changes['refund_next_check_at'] = null; }
        $saved = yatoon_db_update( self::table(), $changes, array( 'reference' => $row->reference, 'state' => 'refund_pending' ) );
        if ( false === $saved ) { return 'pending'; }
        if ( 'refund_pending' === $state ) { return 'pending'; }
        if ( 1 === $saved && class_exists( 'YATOON_Activity_Log' ) ) {
            YATOON_Activity_Log::record(
                'resolved' === $state ? 'checkout_refunded' : 'checkout_refund_failed',
                'resolved' === $state ? __( 'Unbooked checkout payment refunded.', 'yatoon-booking-system' ) : __( 'Square refund failed; customer still needs follow-up.', 'yatoon-booking-system' ),
                array( 'reference' => $row->reference, 'provider' => 'square', 'refund_id' => $id, 'status' => $status )
            );
        }
        if ( 'resolved' === $state ) {
            if ( 1 === $saved && $row->refund_notify ) { self::email_refund_confirmation( $row ); }
            return 'ok';
        }
        return new WP_Error( 'square_refund_failed', __( 'Square did not complete the refund. Review it in Square and follow up with the customer.', 'yatoon-booking-system' ) );
    }

    private static function email_refund_confirmation( $row ) {
        $draft = json_decode( (string) YATOON_Crypto::decrypt( $row->payload ), true ) ?: array();
        $to = sanitize_email( (string) ( $draft['customer_email'] ?? '' ) );
        if ( ! is_email( $to ) ) { return; }
        $shop = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
        wp_mail(
            $to,
            /* translators: %s: business name. */
            sprintf( __( 'Your payment to %s was refunded', 'yatoon-booking-system' ), $shop ),
            /* translators: 1: customer name, 2: business name, 3: website address. */
            sprintf( __( "Hi %1\$s,\n\nWe are sorry: the appointment you paid for at %2\$s could not be confirmed, so we have refunded your payment in full. It can take a few days to appear on your statement.\n\nYou are welcome to choose another time at %3\$s.", 'yatoon-booking-system' ), sanitize_text_field( (string) ( $draft['customer_name'] ?? '' ) ), $shop, home_url( '/' ) )
        );
    }
}
