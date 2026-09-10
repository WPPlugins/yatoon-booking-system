<?php
/** Gift card settlement. Amounts are rounded once, in currency minor units. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class YATOON_Gift_Cards {
    public static function init() {
        add_action( 'wp_ajax_yatoon_gift_card_quote', array( __CLASS__, 'ajax_quote' ) );
        add_action( 'wp_ajax_nopriv_yatoon_gift_card_quote', array( __CLASS__, 'ajax_quote' ) );
    }

    /** Ordered, cent-exact tender allocation shared by cart quotes/settlement. */
    public static function allocate( array $totals, $balance ) {
        $remaining = max( 0, (int) round( (float) $balance * 100 ) );
        $result = array();
        foreach ( $totals as $total ) {
            $credit = min( $remaining, max( 0, (int) round( (float) $total * 100 ) ) );
            $result[] = $credit / 100.0;
            $remaining -= $credit;
        }
        return $result;
    }

    public static function ajax_quote() {
        check_ajax_referer( 'yatoon_frontend_nonce', 'nonce' );
        yatoon_public_rate_limit( 'gift_card_quote', 30, 10 );
        if ( ! self::entitled() ) { wp_send_json_error( array( 'message' => __( 'Gift cards require Pro.', 'yatoon-booking-system' ) ), 403 ); }
        // require_once on a missing file is fatal, and the Free build ships no
        // includes/pro/. entitled() should already have returned, but a Freemius
        // state where ybs_is_pro() is true on a Free package must not white-screen.
        if ( ! class_exists( 'Yatoon_Stripe' ) ) {
            if ( ! file_exists( __DIR__ . '/pro/class-yatoon-stripe.php' ) ) {
                wp_send_json_error( array( 'message' => __( 'Gift cards require Pro.', 'yatoon-booking-system' ) ), 403 );
            }
            require_once __DIR__ . '/pro/class-yatoon-stripe.php';
        }
        $card = self::card( sanitize_text_field( wp_unslash( $_POST['gift_card_code'] ?? '' ) ) );
        if ( is_wp_error( $card ) ) { wp_send_json_error( array( 'message' => $card->get_error_message() ), 400 ); }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is decoded and each cart item is validated and normalized before pricing.
        $cart = json_decode( wp_unslash( $_POST['cart_json'] ?? '' ), true );
        if ( ! is_array( $cart ) || ! $cart || count( $cart ) > 30 ) { wp_send_json_error( array( 'message' => __( 'Invalid cart.', 'yatoon-booking-system' ) ), 400 ); }
        $quotes = array();
        $preview_reserved = array();
        foreach ( $cart as $index => $item ) {
            if ( ! is_array( $item ) ) { wp_send_json_error( array( 'message' => __( 'Invalid cart.', 'yatoon-booking-system' ) ), 400 ); }
            if ( ! is_array( $item['services'] ?? null ) || count( $item['services'] ) > 30 ) { wp_send_json_error( array( 'message' => __( 'Invalid cart.', 'yatoon-booking-system' ) ), 400 ); }
            $tip_amount = 0 === $index ? max( 0, (float) sanitize_text_field( wp_unslash( $_POST['tip_amount'] ?? 0 ) ) ) : 0;
            $request = array_merge( $_POST, array( 'gift_card_code' => '', 'services_json' => wp_json_encode( $item['services'] ?? array() ), 'start_at' => $item['start_at'] ?? '', 'tip_amount' => $tip_amount ) );
            $quote = Yatoon_Stripe::calculate_total_from_request( $request, true, true, $preview_reserved );
            if ( is_wp_error( $quote ) ) { wp_send_json_error( array( 'message' => $quote->get_error_message() ), 400 ); }
            $quotes[] = $quote;
        }
        $allocation = self::allocate( array_column( $quotes, 'total' ), $card->balance );
        foreach ( $quotes as $i => &$quote ) {
            $quote['gift_card_amount'] = $allocation[ $i ];
            $quote['amount_due'] = round( $quote['total'] - $allocation[ $i ], 2 );
        }
        unset( $quote );
        $result = array( 'cart' => $quotes, 'balance' => (float) $card->balance, 'gift_card_amount' => array_sum( $allocation ) );
        foreach ( array( 'subtotal', 'tax', 'tip', 'total', 'amount_due' ) as $key ) { $result[ $key ] = round( array_sum( array_column( $quotes, $key ) ), 2 ); }
        $result['remaining_balance'] = round( $result['balance'] - $result['gift_card_amount'], 2 );
        wp_send_json_success( $result );
    }

    public static function error( $code = 'gift_card_payment_failed' ) {
        return new WP_Error( $code, __( 'Gift card payment could not be completed. Please review the balance and try again using the same booking reference.', 'yatoon-booking-system' ) );
    }

    public static function entitled() {
        return function_exists( 'ybs_is_pro' ) && ybs_is_pro();
    }

    /** A separate tender field keeps original booking totals intact. */
    public static function ensure_schema() {
        global $wpdb;
        if ( ! self::entitled() ) { return false; }
        $table = $wpdb->prefix . 'yatoon_bookings';
        $column = yatoon_db_get_row( "SHOW COLUMNS FROM {$table} LIKE 'gift_card_amount'" );
        if ( $column && 'decimal(10,2)' === strtolower( $column->Type ) && '0.00' === (string) $column->Default ) { return true; }
        $lock = 'yatoon_gift_schema_' . md5( $table );
        if ( '1' !== (string) yatoon_db_get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) { return false; }
        try {
            $column = yatoon_db_get_row( "SHOW COLUMNS FROM {$table} LIKE 'gift_card_amount'" );
            if ( ! $column && false === yatoon_db_query( "ALTER TABLE {$table} ADD gift_card_amount decimal(10,2) NULL DEFAULT NULL" ) ) { return false; }
            if ( $column && 'decimal(10,2)' !== strtolower( $column->Type ) ) { return false; }
            // NULL is the migration sentinel. Both fields change in the same
            // statement, so a failed/interrupted upgrade cannot add credit twice.
            $ledger = $wpdb->prefix . 'yatoon_gift_card_transactions';
            if ( false === yatoon_db_query( "UPDATE {$table} b LEFT JOIN (SELECT booking_id, SUM(amount) amount FROM {$ledger} WHERE type='redeem' GROUP BY booking_id) t ON t.booking_id=b.id SET b.total_price=b.total_price+COALESCE(t.amount,0), b.gift_card_amount=COALESCE(t.amount,0) WHERE b.gift_card_amount IS NULL" ) ) { return false; }
            if ( false === yatoon_db_query( "ALTER TABLE {$table} MODIFY gift_card_amount decimal(10,2) NULL DEFAULT 0.00" ) ) { return false; }
            $column = yatoon_db_get_row( "SHOW COLUMNS FROM {$table} LIKE 'gift_card_amount'" );
            return $column && 'decimal(10,2)' === strtolower( $column->Type ) && '0.00' === (string) $column->Default;
        } finally {
            yatoon_db_get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    public static function amount_due( $row ) {
        $row = (object) $row;
        if ( in_array( $row->payment_status ?? '', array( 'paid', 'paid_square_pos', 'not_required' ), true ) ) { return 0.0; }
        return max( 0, round( (float) $row->total_price - (float) ( $row->gift_card_amount ?? 0 ) - ( ! empty( $row->deposit_paid ) ? (float) ( $row->deposit_amount ?? 0 ) : 0 ), 2 ) );
    }

    public static function summary_html( array $rows ) {
        $gift = array_sum( array_map( static function ( $row ) { return (float) ( $row->gift_card_amount ?? 0 ); }, $rows ) );
        if ( $gift <= 0 ) { return ''; }
        $due = array_sum( array_map( array( __CLASS__, 'amount_due' ), $rows ) );
        return '<br><small>' . esc_html( sprintf(
            /* translators: 1: Gift Card discount amount, 2: amount still due. */
            __( 'Gift card: -%1$s · Due: %2$s', 'yatoon-booking-system' ),
            YATOON_Tax::format_money( $gift ),
            YATOON_Tax::format_money( $due )
        ) ) . '</small>';
    }

    public static function issue( array $data ) {
        global $wpdb;
        if ( ! self::entitled() ) { return self::error( 'gift_card_pro_required' ); }
        foreach ( array( 'yatoon_gift_cards', 'yatoon_gift_card_transactions' ) as $suffix ) {
            if ( 'innodb' !== strtolower( (string) yatoon_db_get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->prefix . $suffix ) ) ) ) { return self::error( 'gift_card_storage_unavailable' ); }
        }
        if ( false === yatoon_db_query( 'START TRANSACTION' ) ) { return self::error(); }
        $complete = false;
        try {
            if ( false === yatoon_db_insert( $wpdb->prefix . 'yatoon_gift_cards', $data ) ) { return self::error( 'gift_card_issue_failed' ); }
            $id = (int) $wpdb->insert_id;
            if ( ! $id || false === yatoon_db_insert( $wpdb->prefix . 'yatoon_gift_card_transactions', array( 'gift_card_id' => $id, 'type' => 'issue', 'amount' => $data['initial_amount'], 'balance_after' => $data['initial_amount'], 'note' => 'Issued by admin' ) ) ) { return self::error( 'gift_card_issue_failed' ); }
            $complete = false !== yatoon_db_query( 'COMMIT' );
            return $complete ? $id : self::error( 'gift_card_issue_failed' );
        } finally {
            if ( ! $complete ) { yatoon_db_query( 'ROLLBACK' ); }
        }
    }

    /** A DATE expiry includes the entire named day in the salon timezone. */
    public static function expired( $date ) {
        return ! empty( $date ) && $date < current_time( 'Y-m-d' );
    }

    public static function card( $code ) {
        global $wpdb;
        if ( ! self::entitled() ) { return self::error( 'gift_card_pro_required' ); }
        if ( ! self::ensure_schema() ) { return self::error( 'gift_card_storage_unavailable' ); }
        $card = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_gift_cards WHERE code = %s", strtoupper( trim( sanitize_text_field( $code ) ) ) ) );
        if ( ! $card || 'active' !== $card->status || (float) $card->balance <= 0 || self::expired( $card->expires_at ) ) {
            return self::error( 'gift_card_unavailable' );
        }
        return $card;
    }

    /** The caller can enlist settlement in its existing booking transaction. */
    public static function settle( $code, $amount, array $booking_ids, $own_transaction = true ) {
        global $wpdb;
        if ( ! self::entitled() ) { return self::error( 'gift_card_pro_required' ); }
        if ( $own_transaction && ! self::ensure_schema() ) { return self::error( 'gift_card_storage_unavailable' ); }
        $ids = array_values( array_unique( array_filter( array_map( 'absint', $booking_ids ) ) ) );
        sort( $ids );
        $wanted = (int) round( (float) $amount * 100 );
        if ( ! $ids || $wanted <= 0 ) { return self::error(); }
        $cards = $wpdb->prefix . 'yatoon_gift_cards';
        $ledger = $wpdb->prefix . 'yatoon_gift_card_transactions';
        $bookings = $wpdb->prefix . 'yatoon_bookings';
        $tables = array( $cards, $ledger, $bookings );
        if ( class_exists( 'YATOON_Commerce' ) ) {
            foreach ( array( 'yatoon_orders', 'yatoon_order_items', 'yatoon_invoices', 'yatoon_payments' ) as $suffix ) { $tables[] = $wpdb->prefix . $suffix; }
        }
        foreach ( $tables as $table ) {
            if ( 'innodb' !== strtolower( (string) yatoon_db_get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table ) ) ) ) {
                return self::error( 'gift_card_storage_unavailable' );
            }
        }
        if ( $own_transaction && false === yatoon_db_query( 'START TRANSACTION' ) ) { return self::error(); }
        $complete = false;
        $new_redemption = false;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        try {
            // Lock the card first even when used/expired: a completed retry must
            // still find its original ledger, without charging a second time.
            $card = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$cards} WHERE code = %s FOR UPDATE", strtoupper( trim( sanitize_text_field( $code ) ) ) ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( ! $card ) { return self::error(); }
            $list = implode( ',', $ids );
            $rows = yatoon_db_get_results( "SELECT * FROM {$bookings} WHERE id IN ({$list}) ORDER BY id FOR UPDATE" );
            if ( count( (array) $rows ) !== count( $ids ) ) { return self::error(); }
            $previous = yatoon_db_get_results( "SELECT gift_card_id, amount FROM {$ledger} WHERE booking_id IN ({$list}) AND type = 'redeem' FOR UPDATE" );
            if ( $wpdb->last_error ) { return self::error(); }
            if ( $previous ) {
                $paid = 0;
                foreach ( $previous as $entry ) {
                    if ( (int) $entry->gift_card_id !== (int) $card->id ) { return self::error( 'gift_card_payment_conflict' ); }
                    $paid += (int) round( (float) $entry->amount * 100 );
                }
                if ( $paid !== $wanted ) { return self::error( 'gift_card_payment_conflict' ); }
            } else {
                $new_redemption = true;
                $balance = (int) round( (float) $card->balance * 100 );
                $payable = array_sum( array_map( static function ( $row ) { return max( 0, (int) round( (float) $row->total_price * 100 ) ); }, $rows ) );
                if ( 'active' !== $card->status || self::expired( $card->expires_at ) || $balance < $wanted || $payable < $wanted ) {
                    return self::error( 'gift_card_balance_changed' );
                }
                $remaining = $wanted;
                foreach ( $rows as $row ) {
                    $credit = min( $remaining, max( 0, (int) round( (float) $row->total_price * 100 ) ) );
                    if ( ! $credit ) { continue; }
                    $balance -= $credit;
                    $payment = array( 'gift_card_amount' => $credit / 100.0 );
                    if ( $credit + ( ! empty( $row->deposit_paid ) ? (int) round( (float) $row->deposit_amount * 100 ) : 0 ) >= (int) round( (float) $row->total_price * 100 ) ) { $payment['payment_status'] = 'paid'; }
                    if ( false === yatoon_db_update( $bookings, $payment, array( 'id' => $row->id ) )
                        || false === yatoon_db_insert( $ledger, array( 'gift_card_id' => $card->id, 'booking_id' => $row->id, 'type' => 'redeem', 'amount' => $credit / 100.0, 'balance_after' => $balance / 100.0, 'note' => 'Booking #' . $row->id ) ) ) {
                        return self::error();
                    }
                    $remaining -= $credit;
                }
                if ( false === yatoon_db_update( $cards, array( 'balance' => $balance / 100.0, 'status' => $balance ? 'active' : 'used' ), array( 'id' => $card->id ) ) ) { return self::error(); }
            }
            if ( class_exists( 'YATOON_Commerce' ) && ! YATOON_Commerce::sync_gift_order( $ids[0] ) ) { return self::error( 'gift_card_order_failed' ); }
            $complete = ! $own_transaction || false !== yatoon_db_query( 'COMMIT' );
            if ( $complete && $new_redemption ) {
                do_action( 'yatoon_giftcard_redeemed', $ids, $wanted / 100.0 );
            }
            return $complete ? $wanted / 100.0 : self::error();
        } finally {
            if ( $own_transaction && ! $complete ) { yatoon_db_query( 'ROLLBACK' ); }
        }
    }

    public static function attempt_key( $reference ) {
        return 'yatoon_gift_attempt_' . hash( 'sha256', $reference );
    }

    public static function payment_key( $request, $provider ) {
        if ( empty( $request['gift_card_code'] ) ) { return ''; }
        $reference = strtoupper( sanitize_text_field( wp_unslash( $request['client_reference'] ?? '' ) ) );
        if ( ! preg_match( '/^[A-Z0-9-]{8,64}$/D', $reference ) ) { return self::error( 'gift_card_reference_required' ); }
        return 'ygc-' . substr( hash( 'sha256', home_url() . '|' . $provider . '|' . $reference . '|' . strtolower( sanitize_email( wp_unslash( $request['customer_email'] ?? '' ) ) ) ), 0, 40 );
    }

    /** Durable guard before a non-transactional provider call, with no TTL. */
    public static function begin_remote( $reference, $code ) {
        $key = self::attempt_key( $reference );
        if ( get_option( $key, false ) !== false ) { return self::error( 'gift_card_remote_outcome_uncertain' ); }
        return add_option( $key, array( 'card' => hash( 'sha256', strtoupper( $code ) ), 'state' => 'remote_started' ), '', false ) ? true : self::error();
    }

    /** Save recovery information BEFORE committing externally accepted rows. */
    public static function prepare_remote( $reference, $code, $amount, array $ids ) {
        global $wpdb;
        $list = implode( ',', array_map( 'absint', $ids ) );
        $rows = yatoon_db_get_results( "SELECT id, status, payment_status, start_time, end_time, service_id, staff_id, total_price FROM {$wpdb->prefix}yatoon_bookings WHERE id IN ({$list})" );
        if ( count( (array) $rows ) !== count( $ids ) ) { return self::error(); }
        $state = array( 'card' => hash( 'sha256', strtoupper( $code ) ), 'state' => 'payment_pending', 'amount' => $amount, 'rows' => $rows );
        if ( ! update_option( self::attempt_key( $reference ), $state, false ) ) { return self::error(); }
        foreach ( $rows as $row ) {
            if ( false === yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', array( 'status' => 'pending', 'payment_status' => 'gift_pending' ), array( 'id' => $row->id ) ) ) { return self::error(); }
        }
        return true;
    }

    public static function resume_remote( $reference, $code ) {
        global $wpdb;
        $state = get_option( self::attempt_key( $reference ), false );
        if ( ! is_array( $state ) || ! hash_equals( $state['card'], hash( 'sha256', strtoupper( $code ) ) ) || 'payment_pending' !== $state['state'] ) {
            return self::error( 'gift_card_remote_outcome_uncertain' );
        }
        if ( false === yatoon_db_query( 'START TRANSACTION' ) ) { return self::error(); }
        $complete = false;
        try {
            // Match settle()'s lock order: card, booking rows, then ledger/order.
            yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_gift_cards WHERE code=%s FOR UPDATE", strtoupper( $code ) ) );
            foreach ( $state['rows'] as $saved ) {
                $current = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d FOR UPDATE", $saved->id ) );
                if ( ! $current || in_array( $current->status, yatoon_non_occupying_statuses(), true ) ) { return self::error( 'gift_card_pending_booking_changed' ); }
                foreach ( array( 'start_time', 'end_time', 'service_id', 'staff_id', 'total_price' ) as $field ) {
                    if ( (string) $current->$field !== (string) $saved->$field ) { return self::error( 'gift_card_pending_booking_changed' ); }
                }
            }
            $result = self::settle( $code, $state['amount'], array_map( static function ( $row ) { return $row->id; }, $state['rows'] ), false );
            if ( is_wp_error( $result ) ) { return $result; }
            foreach ( $state['rows'] as $row ) {
                $current = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d", $row->id ) );
                $payment_status = self::amount_due( $current ) <= 0 ? 'paid' : $row->payment_status;
                if ( false === yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', array( 'status' => $row->status, 'payment_status' => $payment_status ), array( 'id' => $row->id ) ) ) { return self::error(); }
            }
            $complete = false !== yatoon_db_query( 'COMMIT' );
            if ( ! $complete ) { return self::error(); }
            delete_option( self::attempt_key( $reference ) );
            return $result;
        } finally {
            if ( ! $complete ) { yatoon_db_query( 'ROLLBACK' ); }
        }
    }
}
