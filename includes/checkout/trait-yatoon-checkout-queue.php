<?php
/** Bounded, restartable payment reconciliation. The hourly hook remains a watchdog. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
trait YATOON_Checkout_Queue {
    private static function schedule_queue( $timestamp ) {
        $next = wp_next_scheduled( 'yatoon_checkout_queue_tick' );
        $timestamp = max( time() + 10, (int) $timestamp );
        if ( ! $next || $next > $timestamp + 10 ) {
            if ( $next ) { wp_unschedule_event( $next, 'yatoon_checkout_queue_tick' ); }
            wp_schedule_single_event( $timestamp, 'yatoon_checkout_queue_tick' );
        }
    }
    /** Bound even explicit gateway timeouts to the worker's remaining wall time. */
    public static function queue_http_budget( $args, $url ) {
        $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
        if ( in_array( $host, array( 'api.stripe.com', 'api-m.paypal.com', 'api-m.sandbox.paypal.com', 'connect.squareup.com', 'connect.squareupsandbox.com' ), true ) ) {
            $remaining = max( 0.1, self::$worker_deadline - microtime( true ) );
            $args['timeout'] = min( (float) ( $args['timeout'] ?? 5 ), 5, $remaining );
            $args['redirection'] = 0;
        }
        return $args;
    }
    public static function queue_http_guard( $preempt, $args, $url ) {
        if ( self::$worker_deadline && microtime( true ) >= self::$worker_deadline ) {
            return new WP_Error( 'checkout_budget', __( 'Payment status check will continue shortly.', 'yatoon-booking-system' ) );
        }
        return $preempt;
    }
    public static function reconcile() {
        if ( ! self::ready() ) { return; }
        $lock = YATOON_Reliability::lock( 'checkout-queue-worker', 0 );
        if ( is_wp_error( $lock ) ) { return; }
        global $wpdb;
        // Leave headroom for storage, shutdown handlers and other cron callbacks.
        $execution = (int) ini_get( 'max_execution_time' );
        $budget = $execution > 0 ? min( 15, max( 1, $execution - 5 ) ) : 15;
        self::$worker_deadline = microtime( true ) + $budget;
        add_filter( 'http_request_args', array( __CLASS__, 'queue_http_budget' ), 999, 2 );
        add_filter( 'pre_http_request', array( __CLASS__, 'queue_http_guard' ), 999, 3 );
        try {
            $rows = $wpdb->get_results( 'SELECT * FROM ' . self::table() . " WHERE state IN ('processing','paid_unbooked','payment_review') AND (next_check_at IS NULL OR next_check_at<=UTC_TIMESTAMP()) ORDER BY next_check_at ASC,updated_at ASC LIMIT 20" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL built from the plugin's own table name; no request input is concatenated.
            foreach ( (array) $rows as $row ) {
                if ( microtime( true ) >= self::$worker_deadline - 0.5 ) { break; }
                $aged = strtotime( $row->created_at . ' UTC' ) < time() - 14 * DAY_IN_SECONDS;
                if ( ! $aged ) { self::status( $row ); }
                $current = self::lookup( $row->reference );
                if ( ! $current || in_array( $current->state, array( 'confirmed', 'resolved', 'payment_failed' ), true ) ) { continue; }
                $attempt = min( 30, (int) $row->check_attempts + 1 );
                $delay = min( 3600, 30 * ( 2 ** min( 7, $attempt - 1 ) ) );
                // Unknown payments are never silently discarded. After 14 days,
                // stop polling the provider automatically and surface for review.
                $aged = strtotime( $current->created_at . ' UTC' ) < time() - 14 * DAY_IN_SECONDS;
                if ( $aged ) { self::record_payment( $current->reference, $current->payment_id, 'payment_review', $current, 'automatic_checks_exhausted' ); }
                $values = array( 'check_attempts' => $attempt, 'next_check_at' => gmdate( 'Y-m-d H:i:s', time() + ( $aged ? DAY_IN_SECONDS : $delay ) ) );
                yatoon_db_update( self::table(), $values, array( 'reference' => $current->reference, 'state' => $aged ? 'payment_review' : $current->state, 'payment_id' => $current->payment_id ) );
                if ( microtime( true ) < self::$worker_deadline - 1 ) { self::notify_exception( $current->reference ); }
            }
            $next = $wpdb->get_var( 'SELECT MIN(COALESCE(next_check_at,UTC_TIMESTAMP())) FROM ' . self::table() . " WHERE state IN ('processing','paid_unbooked','payment_review')" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL built from the plugin's own table name; no request input is concatenated.
            if ( $next ) { self::schedule_queue( strtotime( $next . ' UTC' ) ); }
            $count = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE state IN ('processing','paid_unbooked','payment_review')" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL built from the plugin's own table name; no request input is concatenated.
            update_option( 'yatoon_checkout_queue_health', array( 'checked_at' => time(), 'pending' => $count, 'next_at' => $next ?: '', 'oldest_at' => $wpdb->get_var( 'SELECT MIN(created_at) FROM ' . self::table() . " WHERE state IN ('processing','paid_unbooked','payment_review')" ) ), false ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL built from the plugin's own table name; no request input is concatenated.
            if ( microtime( true ) < self::$worker_deadline ) {
                yatoon_db_query( 'DELETE FROM ' . self::table() . " WHERE state='draft' AND expires_at<UTC_TIMESTAMP()-INTERVAL 2 DAY LIMIT 200" );
                yatoon_db_query( 'DELETE FROM ' . self::table() . " WHERE state IN ('confirmed','resolved','payment_failed') AND updated_at<UTC_TIMESTAMP()-INTERVAL 30 DAY LIMIT 200" );
            }
        } finally {
            remove_filter( 'http_request_args', array( __CLASS__, 'queue_http_budget' ), 999 );
            remove_filter( 'pre_http_request', array( __CLASS__, 'queue_http_guard' ), 999 );
            self::$worker_deadline = 0;
            YATOON_Reliability::unlock( $lock );
        }
    }
}
