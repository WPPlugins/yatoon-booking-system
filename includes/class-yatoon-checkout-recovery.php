<?php
/** Durable checkout journal. Tokens are bearer secrets; drafts are encrypted at rest. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
require_once __DIR__ . '/checkout/trait-yatoon-checkout-queue.php';
require_once __DIR__ . '/checkout/trait-yatoon-checkout-square-refunds.php';
final class YATOON_Checkout_Recovery {
    use YATOON_Checkout_Queue;
    use YATOON_Checkout_Square_Refunds;
    private static $own_reference = array();
    const SCHEMA = '4810-r29';
    private static $worker_deadline = 0;
    public static function init() {
        add_action( 'init', array( __CLASS__, 'install' ), 6 );
        foreach ( array( 'prepare', 'status' ) as $action ) {
            add_action( 'wp_ajax_yatoon_checkout_' . $action, array( __CLASS__, 'ajax_' . $action ) );
            add_action( 'wp_ajax_nopriv_yatoon_checkout_' . $action, array( __CLASS__, 'ajax_' . $action ) );
        }
        add_action( 'yatoon_booking_created', array( __CLASS__, 'booking_created' ), 99, 2 );
        add_action( 'yatoon_checkout_reconcile', array( __CLASS__, 'reconcile' ) );
        add_action( 'yatoon_checkout_reconcile_soon', array( __CLASS__, 'reconcile' ) );
        add_action( 'yatoon_checkout_queue_tick', array( __CLASS__, 'reconcile' ) );
        add_action( 'admin_enqueue_scripts', static function() { if ( isset( $_GET['page'] ) && 'yatoon-checkout-recovery' === $_GET['page'] ) { wp_enqueue_style( 'yatoon-recovery', YATOON_PLUGIN_URL . 'assets/css/yatoon-recovery.css', array(), YATOON_VERSION ); } } );
        add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
        add_action( 'admin_notices', array( __CLASS__, 'exception_notice' ) );
        add_filter('wp_privacy_personal_data_exporters',array(__CLASS__,'exporter'));
        add_filter('wp_privacy_personal_data_erasers',array(__CLASS__,'eraser'));
        add_action( 'admin_post_yatoon_checkout_recheck', array( __CLASS__, 'admin_recheck' ) );
        add_action( 'admin_post_yatoon_checkout_resolve', array( __CLASS__, 'admin_resolve' ) );
        add_action( 'admin_post_yatoon_remote_discard', array( __CLASS__, 'admin_remote_discard' ) );
        add_action( 'admin_post_yatoon_checkout_refund', array( __CLASS__, 'admin_refund' ) );
        add_action( 'admin_post_yatoon_checkout_apply', array( __CLASS__, 'admin_apply' ) );
    }
    public static function install() {
        global $wpdb;
        if ( self::SCHEMA !== get_option( 'yatoon_checkout_schema', '' ) ) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $table = $wpdb->prefix . 'yatoon_checkouts';
            dbDelta( "CREATE TABLE $table (
                reference varchar(64) NOT NULL,
                token_hash varchar(64) NOT NULL,
                email_hash varchar(64) NOT NULL,
                ip_hash varchar(64) NOT NULL DEFAULT '',
                alerted_at datetime NULL,
                payload_hash varchar(64) NOT NULL,
                payload longtext NOT NULL,
                holds longtext NOT NULL,
                provider_payload longtext NULL,
                provider varchar(12) NOT NULL DEFAULT '',
                payment_id varchar(128) NOT NULL DEFAULT '',
                amount_minor bigint NOT NULL DEFAULT 0,
                currency varchar(3) NOT NULL DEFAULT '',
                state varchar(24) NOT NULL DEFAULT 'draft',
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                expires_at datetime NOT NULL,
                next_check_at datetime NULL,
                check_attempts int unsigned NOT NULL DEFAULT 0,
                last_check_code varchar(64) NOT NULL DEFAULT '',
                refund_id varchar(255) NOT NULL DEFAULT '',
                refund_status varchar(16) NOT NULL DEFAULT '',
                refund_notify tinyint unsigned NOT NULL DEFAULT 0,
                refund_next_check_at datetime NULL,
                PRIMARY KEY  (reference),
                KEY reconciliation (state,updated_at),
                KEY due_check (state,next_check_at),
                KEY due_refund (state,refund_next_check_at),
                KEY expiry (expires_at),
                KEY privacy (email_hash),
                KEY active_ip (ip_hash,expires_at)
            ) ENGINE=InnoDB " . $wpdb->get_charset_collate() . ';' );
            $columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
            $indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`" );
            $names = array_column( $indexes, 'Key_name' );
            if ( ! array_diff( array( 'reference', 'token_hash', 'email_hash', 'ip_hash', 'alerted_at', 'provider_payload', 'state', 'expires_at', 'next_check_at', 'check_attempts', 'last_check_code', 'refund_id', 'refund_status', 'refund_notify', 'refund_next_check_at' ), $columns ) && ! array_diff( array( 'PRIMARY', 'reconciliation', 'due_check', 'due_refund', 'expiry', 'privacy', 'active_ip' ), $names ) ) {
                update_option( 'yatoon_checkout_schema', self::SCHEMA, false );
            }
        }
        if ( ! wp_next_scheduled( 'yatoon_checkout_reconcile' ) ) {
            wp_schedule_event( time() + 300, 'hourly', 'yatoon_checkout_reconcile' );
        }
    }
    private static function table() { global $wpdb; return $wpdb->prefix . 'yatoon_checkouts'; }
    public static function ready() { return self::SCHEMA === get_option( 'yatoon_checkout_schema', '' ); }
    public static function reference( $request ) {
        $ref = strtoupper( sanitize_text_field( wp_unslash( $request['client_reference'] ?? '' ) ) );
        return preg_match( '/^[A-Z0-9-]{8,64}$/D', $ref ) ? $ref : '';
    }
    /** Only scheduling / monetary identity is hashed. Ephemeral security tokens are never stored. */
    public static function snapshot( $request ) {
        $data = array();
        foreach ( array( 'client_reference','start_at','services_json','service_id','staff_id','gender_preference','selected_options','yatoon_location_id','location_id','local_staff_map_json','staff_map_json','customer_name','customer_email','customer_phone','guest_label','guest_name','guest_phone','booking_group_id','notes','coupon_code','tip_amount','gift_card_code','gift_card_amount','custom_fields','design_attachment_id','design_upload_token' ) as $key ) {
            $value = wp_unslash( $request[ $key ] ?? '' );
            if ( is_array( $value ) ) { $value = map_deep( $value, 'sanitize_text_field' ); }
            else { $value = sanitize_textarea_field( (string) $value ); }
            $data[ $key ] = $value;
        }
        $data['customer_email'] = strtolower( sanitize_email( $data['customer_email'] ) );
        return $data;
    }
    public static function lookup( $reference ) {
        global $wpdb;
        return self::ready() ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE reference=%s', $reference ) ) : null; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
    }
    public static function authorize( $request, $match_payload = true ) {
        $row = self::lookup( self::reference( $request ) );
        $token = (string) ( $request['checkout_token'] ?? '' );
        if ( ! $row || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) || ! hash_equals( $row->token_hash, hash( 'sha256', $token ) ) ) {
            return new WP_Error( 'checkout_token', __( 'This checkout could not be verified. Refresh the form before paying.', 'yatoon-booking-system' ) );
        }
        if ( $match_payload && ! hash_equals( $row->payload_hash, hash( 'sha256', wp_json_encode( self::snapshot( $request ) ) ) ) ) {
            return new WP_Error( 'checkout_changed', __( 'This checkout has changed. Check its payment status before starting another payment.', 'yatoon-booking-system' ) );
        }
        return $row;
    }
    public static function use_own_hold( $request ) {
        if ( empty( $request['checkout_token'] ) ) { return; }
        $row = self::authorize( $request );
        if ( ! is_wp_error( $row ) ) { self::$own_reference[ get_current_blog_id() ] = $row->reference; }
    }
    public static function ajax_prepare() {
        check_ajax_referer( 'yatoon_frontend_nonce', 'nonce' );
        // 4.10.2: a cart is checked and reserved up front (one call per
        // appointment) and again as each one is paid, so allow more calls.
        if ( function_exists( 'yatoon_public_rate_limit' ) ) { yatoon_public_rate_limit( 'checkout_hold', 30, 10 ); }
        $ref = self::reference( $_POST );
        $token = (string) ( $_POST['checkout_token'] ?? '' );
        if ( ! self::ready() || ! $ref || ! preg_match( '/^[a-f0-9]{64}$/D', $token ) || ! is_email( sanitize_email( wp_unslash( $_POST['customer_email'] ?? '' ) ) ) ) {
            wp_send_json_error( array( 'message' => __( 'Payment recovery is not ready. Please contact the salon.', 'yatoon-booking-system' ) ) );
        }
        if ( ! self::payments_enabled() ) { wp_send_json_error( array( 'message' => __( 'Online payment is not enabled.', 'yatoon-booking-system' ) ) ); }
        $renew = null;
        if ( self::lookup( $ref ) ) {
            $row = self::authorize( $_POST, false );
            if ( is_wp_error( $row ) ) { wp_send_json_error( array( 'message' => $row->get_error_message() ) ); }
            $changed = ! hash_equals( $row->payload_hash, hash( 'sha256', wp_json_encode( self::snapshot( $_POST ) ) ) );
            if ( $row->state === 'draft' && ! $row->provider && ( $changed || strtotime( $row->expires_at . ' UTC' ) <= time() ) ) {
                // Unpaid edits / expired holds are replanned; payment attempts remain immutable.
                $renew = $row; self::$own_reference[ get_current_blog_id() ] = $row->reference;
            } else {
                if ( $changed ) { wp_send_json_error( array( 'message'=>__( 'This checkout has changed. Check its payment status before starting another payment.', 'yatoon-booking-system' ) ) ); }
                wp_send_json_success( self::status( $row ) );
            }
        }
        // 4.10.2: refuse what create_booking would refuse before any payment
        // starts. 'preflight' tells the browser this is a fixable form error,
        // not an uncertain payment.
        $preflight = YATOON_Booking_Preflight::check( $_POST );
        if ( is_wp_error( $preflight ) ) {
            wp_send_json_error( array( 'message' => $preflight->get_error_message(), 'error_code' => $preflight->get_error_code(), 'preflight' => true ) );
        }
        $challenge = YATOON_Reliability::checkout_challenge( $_POST );
        if ( is_wp_error( $challenge ) ) { wp_send_json_error( array( 'message' => $challenge->get_error_message(), 'error_code' => $challenge->get_error_code(), 'preflight' => true ) ); }
        $quota_lock = YATOON_Reliability::lock( 'checkout-active-quota' );
        if ( is_wp_error( $quota_lock ) ) { wp_send_json_error( array( 'message' => $quota_lock->get_error_message() ) ); }
        global $wpdb;
        $email_hash = self::email_hash( sanitize_email( wp_unslash( $_POST['customer_email'] ?? '' ) ) );
        $ip_hash = hash_hmac( 'sha256', YATOON_Request_Guard::client_ip(), wp_salt( 'nonce' ) );
        // 4.10.2: appointments of the same cart ("REF-1", "REF-2"...) are one
        // checkout for the quota, so a cart can be reserved before paying.
        $cart_base = preg_replace( '/-\d{1,2}$/D', '', $ref );
        $siblings  = $cart_base !== $ref ? $wpdb->esc_like( $cart_base . '-' ) . '%' : $ref;
        $active = "expires_at>UTC_TIMESTAMP() AND state IN ('draft','processing','paid_unbooked','payment_review') AND reference<>%s AND reference NOT LIKE %s";
        $email_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE {$active} AND email_hash=%s", $ref, $siblings, $email_hash ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        $ip_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE {$active} AND ip_hash=%s", $ref, $siblings, $ip_hash ) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        $sibling_count = $cart_base !== $ref ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE expires_at>UTC_TIMESTAMP() AND state IN ('draft','processing','paid_unbooked','payment_review') AND reference<>%s AND reference LIKE %s", $ref, $siblings ) ) : 0; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments and bound placeholders.
        if ( $wpdb->last_error || $email_count >= 2 || $ip_count >= 4 || $sibling_count >= 12 ) {
            wp_send_json_error( array( 'message' => __( 'You already have appointments waiting for payment. Complete or wait for those reservations before starting another.', 'yatoon-booking-system' ), 'preflight' => true ), 429 );
        }
        $snapshot = self::snapshot( $_POST );
        $encrypted = YATOON_Crypto::encrypt( wp_json_encode( $snapshot ) );
        if ( false === $encrypted ) { wp_send_json_error( array( 'message' => __( 'Secure checkout storage is unavailable.', 'yatoon-booking-system' ) ) ); }
        $holds = array(); $locks = array();
        if ( 'local' === get_option( 'yatoon_active_platform', 'local' ) ) {
            $tz = yatoon_timezone( absint( $snapshot['yatoon_location_id'] ) ?: null );
            $start = YATOON_Business_Hours::parse_booking_start( $snapshot['start_at'], $tz );
            $services = json_decode( $snapshot['services_json'], true );
            if ( ! $start || ! is_array( $services ) || ! $services || count( $services ) > 24 ) {
                wp_send_json_error( array( 'message' => __( 'Choose an appointment before paying.', 'yatoon-booking-system' ) ) );
            }
            $locks = YATOON_Booking_Lock::acquire( $start, ( clone $start )->modify( '+2 days' ) );
            if ( false === $locks ) { wp_send_json_error( array( 'message' => __( 'The appointment could not be reserved. Please try again.', 'yatoon-booking-system' ) ) ); }
            $staff_map=json_decode($snapshot['local_staff_map_json'],true) ?: array();
            foreach ( $services as $index=>&$service ) { unset( $service['start_at'] );if(empty($service['staff_id']) && !empty($staff_map[$index])) $service['staff_id']=absint($staff_map[$index]); }
            unset( $service );
            $diagnostics = array();
            $plan = YATOON_Business_Hours::plan_local_visit( $start->format('Y-m-d H:i:s'), $services, absint( $snapshot['yatoon_location_id'] ), array(), $diagnostics, $snapshot['customer_email'] );
            if ( ! $plan ) {
                YATOON_Booking_Lock::release( $locks );
                wp_send_json_error( array( 'message' => __( 'This time is no longer available. Choose another time before paying.', 'yatoon-booking-system' ) ) );
            }
            foreach ( $plan as $segment ) {
                $holds[] = array( 'staff_windows'=>$segment['staff_windows'], 'staff_id' => $segment['staff_id'], 'start_time' => $segment['start']->format( 'Y-m-d H:i:s' ), 'resource_end_time'=>(clone $segment['end'])->modify('+'.(int)YATOON_Business_Hours::get_service_scheduling_rules($segment['service_id'])['cleanup_time'].' minutes')->format('Y-m-d H:i:s'), 'end_time' => $segment['end']->format( 'Y-m-d H:i:s' ), 'booking_timezone' => $tz->getName(), 'service_id' => $segment['service_id'], 'location_id' => absint( $snapshot['yatoon_location_id'] ), 'pad_before' => YATOON_Business_Hours::get_service_scheduling_rules($segment['service_id'])['buffer_before'], 'pad_after' => YATOON_Business_Hours::get_service_scheduling_rules($segment['service_id'])['buffer_after'], 'resources' => array_map(static function($r) { return array('id'=>$r['id'],'needed'=>$r['needed']); }, $segment['resources']['resources'] ?? array()) );
            }
        }
        elseif ( 'square' === get_option( 'yatoon_active_platform', 'local' ) ) {
            // 4.11.0: Square mode used to find out a slot was gone only AFTER the
            // customer had paid. Recheck the live Square availability first.
            $square_ok = self::square_slot_still_open( $snapshot );
            if ( is_wp_error( $square_ok ) ) {
                YATOON_Reliability::unlock( $quota_lock );
                wp_send_json_error( array( 'message' => $square_ok->get_error_message(), 'error_code' => $square_ok->get_error_code(), 'preflight' => true ) );
            }
        }
        global $wpdb;
        $now = gmdate( 'Y-m-d H:i:s' );
        $values = array( 'reference'=>$ref, 'token_hash'=>hash( 'sha256', $token ), 'email_hash'=>self::email_hash($snapshot['customer_email']), 'ip_hash'=>$ip_hash, 'payload_hash'=>hash( 'sha256', wp_json_encode( $snapshot ) ), 'payload'=>$encrypted, 'holds'=>wp_json_encode( $holds ), 'created_at'=>$now, 'updated_at'=>$now, 'expires_at'=>gmdate( 'Y-m-d H:i:s', time()+600 ) );
        if ( $renew ) {
            unset( $values['reference'], $values['created_at'] );
            $saved = yatoon_db_update( self::table(), $values, array( 'reference'=>$ref, 'state'=>'draft', 'provider'=>'', 'expires_at'=>$renew->expires_at, 'payload_hash'=>$renew->payload_hash ) );
        } else { $saved = yatoon_db_insert( self::table(), $values ); }
        if ( $locks ) { YATOON_Booking_Lock::release( $locks ); }
        if ( ! $saved ) { wp_send_json_error( array( 'message' => __( 'Checkout could not be saved. No payment was started.', 'yatoon-booking-system' ) ) ); }
        YATOON_Reliability::unlock( $quota_lock );
        wp_send_json_success( array( 'state'=>'draft', 'expires_at'=>time()+600 ) );
    }
    /** Reuse the booking writer's complete Square assignment and interval checks. */
    private static function square_slot_still_open( $snapshot ) {
        if ( ! class_exists( 'YATOON_Ajax' ) || ! class_exists( 'YATOON_Booking_Creator' ) ) {
            return new WP_Error( 'square_availability_unverified', __( 'Square availability could not be verified. Please try again shortly.', 'yatoon-booking-system' ) );
        }
        try {
            return YATOON_Ajax::verify_square_checkout( $snapshot );
        } catch ( Throwable $exception ) {
            return new WP_Error( 'square_availability_unverified', __( 'Square availability could not be verified. Please try again shortly.', 'yatoon-booking-system' ) );
        }
    }
    /** All state writers, including operator actions, share this lock scope. */
    private static function payment_lock( $reference, $timeout = 8 ) {
        return YATOON_Reliability::lock( 'checkout-payment|' . $reference, $timeout );
    }
    private static function payments_enabled() {
        return ( class_exists( 'Yatoon_Stripe' ) && get_option( 'yatoon_deposit_enabled', '0' ) === '1' && get_option( 'yatoon_deposit_gateway', 'stripe' ) === 'stripe' && Yatoon_Stripe::is_configured() )
            || ( class_exists( 'YATOON_PayPal' ) && YATOON_PayPal::is_enabled() )
            || ( class_exists( 'Yatoon_Square_Payments' ) && Yatoon_Square_Payments::is_enabled() );
    }

    public static function exception_count() {
        if ( ! self::ready() ) { return 0; }
        global $wpdb;
        return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE state IN ('paid_unbooked','payment_review','refund_failed') AND created_at<UTC_TIMESTAMP()-INTERVAL 15 MINUTE" ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
    }

    public static function notify_exception( $reference ) {
        $row = self::lookup( $reference );
        if ( ! $row || ! in_array( $row->state, array( 'paid_unbooked', 'payment_review' ), true ) || $row->alerted_at || strtotime( $row->created_at . ' UTC' ) > time() - 900 ) { return; }
        $lock = YATOON_Reliability::lock( 'checkout-alert|' . $reference, 0 );
        if ( is_wp_error( $lock ) ) { return; }
        try {
            $row = self::lookup( $reference );
            if ( ! $row || $row->alerted_at || ! in_array( $row->state, array( 'paid_unbooked', 'payment_review' ), true ) ) { return; }
            $sent = wp_mail( get_option( 'admin_email' ), __( 'Yatoon: a payment needs attention', 'yatoon-booking-system' ),
                /* translators: 1: checkout reference, 2: administrative recovery URL. */
                sprintf( __( 'Checkout %1$s still needs payment or appointment reconciliation. Check the provider before collecting another payment or issuing a refund. Review: %2$s', 'yatoon-booking-system' ), $reference, admin_url( 'admin.php?page=yatoon-checkout-recovery' ) ) );
            if ( $sent ) { global $wpdb; yatoon_db_update( self::table(), array( 'alerted_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'reference' => $reference ) ); }
        } finally { YATOON_Reliability::unlock( $lock ); }
    }

    public static function exception_notice() {
        if ( ! YATOON_Access::owner() ) { return; }
        global $wpdb;
        $late = self::ready() ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE state IN ('processing','paid_unbooked','payment_review') AND created_at<UTC_TIMESTAMP()-INTERVAL 2 HOUR AND (next_check_at IS NULL OR next_check_at<UTC_TIMESTAMP()-INTERVAL 2 HOUR)" ) : 0; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Fixed SQL built from the plugin's own table name; no request input is concatenated.
        $health = (array) get_option( 'yatoon_checkout_queue_health', array() );
        if ( $late || ( ! empty( $health['pending'] ) && (int) ( $health['checked_at'] ?? 0 ) < time() - 2 * HOUR_IN_SECONDS ) ) {
            echo '<div class="notice notice-warning"><p>' . esc_html__( 'Payment recovery has not run recently. Check the site scheduler and review pending payments.', 'yatoon-booking-system' ) . '</p></div>';
        }
        $count = self::exception_count();
        if ( $count ) {
            /* translators: %d: number of payment exceptions. */
            echo '<div class="notice notice-error"><p>' . esc_html( sprintf( _n( '%d payment needs reconciliation.', '%d payments need reconciliation.', $count, 'yatoon-booking-system' ), $count ) ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=yatoon-checkout-recovery' ) ) . '">' . esc_html__( 'Review payments', 'yatoon-booking-system' ) . '</a></p></div>';
        }
    }

    /** Called before contacting any provider. A changed checkout cannot reuse a charge. */
    public static function begin_payment( $request, $provider, $amount, $currency ) {
        $payment_lock = self::payment_lock( self::reference( $request ) );
        if ( is_wp_error( $payment_lock ) ) { return $payment_lock; }
        $row = self::authorize( $request );
        if ( is_wp_error( $row ) ) { return $row; }
        if ( in_array( $row->state, array( 'resolved', 'confirmed', 'payment_failed', 'refund_pending', 'refund_failed' ), true ) ) {
            return new WP_Error( 'checkout_resolved', __( 'The salon has already handled this payment. Refresh the page and start a new booking.', 'yatoon-booking-system' ) );
        }
        if ( 'payment_review' === $row->state ) { return new WP_Error( 'checkout_review', __( 'Check this payment with the salon before paying again.', 'yatoon-booking-system' ) ); }
        if ( ! $row->provider && 'square' === get_option( 'yatoon_active_platform', 'local' ) ) {
            $available = self::square_slot_still_open( self::snapshot( $request ) );
            if ( is_wp_error( $available ) ) { return $available; }
        }
        if ( $row->provider && ( $row->provider !== $provider || (int) $row->amount_minor !== (int) $amount || strtoupper( $row->currency ) !== strtoupper( $currency ) ) ) {
            return new WP_Error( 'checkout_payment_changed', __( 'Check the existing payment before changing this checkout.', 'yatoon-booking-system' ) );
        }
        if ( ! $row->provider && strtotime( $row->expires_at . ' UTC' ) <= time() ) {
            return new WP_Error( 'checkout_expired', __( 'The payment hold expired. Choose the time again.', 'yatoon-booking-system' ) );
        }
        if($row->provider && !$row->payment_id && strtotime($row->created_at.' UTC') < time()-3600) {
            return new WP_Error('checkout_unknown',__('Check provider activity with the salon before starting another payment.','yatoon-booking-system'));
        }
        global $wpdb;
        $changes = array( 'provider'=>$provider,'amount_minor'=>(int)$amount,'currency'=>strtoupper($currency),'state'=>$row->state === 'draft' ? 'processing' : $row->state,'updated_at'=>gmdate('Y-m-d H:i:s') );
        // 4.10.2: the 10-minute hold started when the form was submitted, not
        // when the customer finished typing card details or 3-D Secure. Keep
        // the time reserved while paying (bounded to 30 minutes in total) so a
        // slow payment does not lose its slot after the money is taken.
        $hold_expires = strtotime( $row->expires_at . ' UTC' );
        if ( $hold_expires > time() && in_array( $row->state, array( 'draft', 'processing' ), true ) ) {
            $changes['expires_at'] = gmdate( 'Y-m-d H:i:s', min( strtotime( $row->created_at . ' UTC' ) + 1800, max( $hold_expires, time() + 1200 ) ) );
        }
        $saved = yatoon_db_update( self::table(), $changes, array('reference'=>$row->reference, 'provider'=>$row->provider, 'payload_hash'=>$row->payload_hash, 'state'=>$row->state) );
        if(false===$saved) { return new WP_Error('checkout_storage',__('Payment recovery could not be saved. No payment was started.','yatoon-booking-system')); }
        $current = self::lookup( $row->reference );
        if ( ! $current || ! hash_equals($row->payload_hash,$current->payload_hash) || $current->provider !== $provider || (int)$current->amount_minor !== (int)$amount || strtoupper($current->currency) !== strtoupper($currency) ) {
            return new WP_Error('checkout_payment_changed',__('Check the existing payment before changing this checkout.','yatoon-booking-system'));
        }
        self::schedule_queue( time() + 30 );
        return $current;
    }
    /** Release only the exact Square attempt confirmed declined by the provider. */
    public static function release_declined_square_attempt( $reference, $attempt ) {
        $row = self::lookup( $reference );
        if ( ! $row || 'square' !== $row->provider || $row->payment_id || ! in_array( $row->state, array( 'draft', 'processing' ), true ) ) { return false; }
        $saved = json_decode( YATOON_Crypto::decrypt( $row->provider_payload ), true );
        if ( ! is_array( $saved ) || $saved !== $attempt ) { return false; }
        // Compare-and-swap: a simultaneous reconciliation must never be erased.
        return 1 === yatoon_db_update( self::table(), array(
            'provider' => '', 'provider_payload' => null, 'amount_minor' => 0,
            'currency' => '', 'state' => 'draft', 'updated_at' => gmdate( 'Y-m-d H:i:s' ),
        ), array( 'reference' => $reference, 'provider' => 'square', 'payment_id' => '',
            'state' => $row->state, 'provider_payload' => $row->provider_payload, 'payload_hash' => $row->payload_hash ) );
    }

    public static function provider_payload( $row, $payload ) {
        if ( ! empty( $row->provider_payload ) ) {
            $saved = json_decode( YATOON_Crypto::decrypt( $row->provider_payload ), true );
            return is_array( $saved ) ? $saved : new WP_Error( 'checkout_storage', __( 'Secure payment data could not be read.', 'yatoon-booking-system' ) );
        }
        $encrypted = YATOON_Crypto::encrypt( wp_json_encode( $payload ) );
        if ( false === $encrypted ) { return new WP_Error( 'checkout_storage', __( 'Secure payment data could not be saved.', 'yatoon-booking-system' ) ); }
        global $wpdb;
        // Freeze the first request even if two browser callbacks arrive together.
        $saved = yatoon_db_update( self::table(), array('provider_payload'=>$encrypted), array('reference'=>$row->reference, 'provider_payload'=>null) );
        if ( false === $saved ) { return new WP_Error('checkout_storage',__( 'Payment data could not be saved.', 'yatoon-booking-system' )); }
        if ( ! $saved ) {
            $current=self::lookup($row->reference);
            $frozen=$current ? json_decode(YATOON_Crypto::decrypt($current->provider_payload),true) : null;
            return is_array($frozen) ? $frozen : new WP_Error('checkout_storage',__( 'Secure payment data could not be read.', 'yatoon-booking-system' ));
        }
        return $payload;
    }
    public static function record_payment( $reference, $payment_id, $state = 'processing', $expected = null, $check_code = '' ) {
        $lock = self::payment_lock( $reference );
        if ( is_wp_error( $lock ) ) { return $lock; }
        try {
            $existing = self::lookup( $reference );
            if ( ! $existing || ( $existing->payment_id && $payment_id && ! hash_equals( $existing->payment_id, (string) $payment_id ) ) ) { return new WP_Error( 'checkout_payment_identity', __( 'Payment confirmation needs review. Keep your reference and do not pay again.', 'yatoon-booking-system' ) ); }
            if ( $expected && ( $existing->state !== $expected->state || $existing->payment_id !== $expected->payment_id || $existing->provider !== $expected->provider ) ) { return true; }
            if ( 'refund_pending' === $existing->state || ( 'refund_failed' === $existing->state && 'resolved' !== $state ) ) { return true; }
            if ( 'processing' === $state && in_array( $existing->state, array( 'paid_unbooked', 'payment_review', 'payment_failed' ), true ) ) { $state = $existing->state; }
            if ( 'confirmed' === $existing->state ) { $state = 'confirmed'; }
            // Operator resolution and booking confirmation are terminal states.
            elseif ( 'resolved' === $existing->state ) { $state = 'resolved'; }
            global $wpdb;
            $changes = array( 'payment_id' => sanitize_text_field( $payment_id ?: $existing->payment_id ), 'state' => $state, 'updated_at' => gmdate( 'Y-m-d H:i:s' ), 'last_check_code' => substr( sanitize_key( $check_code ), 0, 64 ) );
            if ( $state !== $existing->state ) { $changes['next_check_at'] = null; $changes['check_attempts'] = 0; }
            // 4.10.2: when the money first arrives, keep the slot held long
            // enough for the booking request that follows (at most once, and
            // never more than an hour after checkout started).
            if ( 'paid_unbooked' === $state && in_array( $existing->state, array( 'draft', 'processing' ), true ) ) {
                $hold_expires = strtotime( $existing->expires_at . ' UTC' );
                if ( $hold_expires > time() - 300 ) {
                    $changes['expires_at'] = gmdate( 'Y-m-d H:i:s', min( strtotime( $existing->created_at . ' UTC' ) + 3600, max( $hold_expires, time() + 900 ) ) );
                }
            }
            $saved = yatoon_db_update( self::table(), $changes, array( 'reference' => $reference, 'state' => $existing->state, 'payment_id' => $existing->payment_id ) );
            if ( false !== $saved && ! self::$worker_deadline && in_array( $state, array( 'processing', 'paid_unbooked', 'payment_review' ), true ) ) { self::schedule_queue( time() + 30 ); }
            return false === $saved ? new WP_Error( 'checkout_payment_storage', __( 'The payment result could not be saved. Keep your reference, reload to check it and do not pay again.', 'yatoon-booking-system' ) ) : true;
        } finally { YATOON_Reliability::unlock( $lock ); }
    }
    /**
     * Ask the payment provider again whether this checkout's payment really is
     * a completed, unrefunded payment of the right amount, currency and
     * reference. Returns the provider's payment data, or a WP_Error when it
     * cannot be confirmed (declined, not captured, wrong amount, refunded,
     * provider unreachable). Nothing may be marked paid on a WP_Error.
     */
    public static function verify_provider_payment( $row ) {
        if ( ! is_object( $row ) || '' === (string) $row->payment_id ) { return new WP_Error( 'provider_unavailable', 'No payment to verify' ); }
        $request = json_decode( YATOON_Crypto::decrypt( $row->payload ), true );
        $verified = new WP_Error('provider_unavailable', 'Provider unavailable');
        if ( $row->provider === 'stripe' && class_exists('Yatoon_Stripe') && is_array($request) ) { $verified = Yatoon_Stripe::verify_booking_payment($row->payment_id, (int)$row->amount_minor, wp_slash($request)); }
        elseif ( $row->provider === 'paypal' && class_exists('YATOON_PayPal') ) { $verified = YATOON_PayPal::verify_payment($row->payment_id, (int)$row->amount_minor, $row->reference); }
        elseif ( $row->provider === 'square' && class_exists('YATOON_Square_API') ) {
            // Payments are created at the configured global payment location;
            // the appointment's scheduling location may be different.
            $api = new YATOON_Square_API();
            $result = $api->get_payment($row->payment_id);
            if ( is_wp_error( $result ) ) { return $result; }
            $p = $result['payment'] ?? array();
            if ( ! $p ) { return new WP_Error( 'provider_unavailable', 'Provider unavailable' ); }
            if ( ( $p['id'] ?? '' ) !== $row->payment_id || ( $p['location_id'] ?? '' ) !== $api->get_location_id() || (int) ( $p['amount_money']['amount'] ?? -1 ) !== (int) $row->amount_minor || strtoupper( $p['amount_money']['currency'] ?? '' ) !== $row->currency || ( $p['reference_id'] ?? '' ) !== self::provider_reference( $row->reference ) || ! empty( $p['refunded_money']['amount'] ) ) {
                return new WP_Error( 'checkout_payment_mismatch', __( 'Payment details need review by the salon.', 'yatoon-booking-system' ) );
            }
            $status = strtoupper( (string) ( $p['status'] ?? '' ) );
            if ( in_array( $status, array( 'CANCELED', 'FAILED' ), true ) ) { return new WP_Error( 'checkout_payment_failed', __( 'The payment did not complete.', 'yatoon-booking-system' ) ); }
            if ( 'COMPLETED' === $status ) { $verified = $p; }
            else { return new WP_Error( 'payment_incomplete', __( 'Payment is still processing.', 'yatoon-booking-system' ) ); }
        }
        return $verified;
    }
    public static function status( $row ) {
        global $wpdb;
        if ( 'resolved' === $row->state ) {
            return array( 'state' => 'resolved', 'hold_expired' => true, 'message' => __( 'The salon has handled this payment. Check your email or contact the salon with your reference. Do not pay again.', 'yatoon-booking-system' ) );
        }
        if ( in_array( $row->state, array( 'refund_pending', 'refund_failed' ), true ) ) {
            $message = 'refund_pending' === $row->state
                ? __( 'Your refund is being processed. Check this status later.', 'yatoon-booking-system' )
                : __( 'The refund could not be completed. Contact the salon with your reference.', 'yatoon-booking-system' );
            return array( 'state' => $row->state, 'hold_expired' => true, 'message' => $message );
        }
        $booked = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE client_reference=%s LIMIT 1", $row->reference ) );
        if ( $booked ) {
            self::record_payment( $row->reference, $row->payment_id, 'confirmed' );
            return array( 'state'=>'confirmed', 'booking_id'=>absint($booked) );
        }
        if(!$row->payment_id && $row->provider==='square' && class_exists('YATOON_Square_API')) {
            $found=(new YATOON_Square_API())->find_checkout_payment(self::provider_reference($row->reference),$row->created_at);
            if(!is_wp_error($found) && !empty($found['id'])) { self::record_payment($row->reference,$found['id']);$row->payment_id=$found['id']; }
        }
        if ( ! $row->payment_id && $row->provider && strtotime( $row->created_at . ' UTC' ) < time() - HOUR_IN_SECONDS ) {
            self::record_payment( $row->reference, '', 'payment_review', $row, 'provider_identity_missing' );
            $row = self::lookup( $row->reference );
        }
        if ( $row->payment_id && ! in_array( $row->state, array( 'confirmed', 'payment_failed' ), true ) ) {
            $verified = self::verify_provider_payment( $row );
            $state = $row->state;
            $code = is_wp_error( $verified ) ? $verified->get_error_code() : 'verified';
            if ( ! is_wp_error( $verified ) ) { $state = 'paid_unbooked'; }
            elseif ( 'checkout_payment_failed' === $code ) { $state = 'paid_unbooked' === $row->state ? 'payment_review' : 'payment_failed'; }
            elseif ( in_array( $code, array( 'payment_unverified', 'payment_amount_mismatch', 'payment_currency_mismatch', 'payment_booking_mismatch', 'payment_refunded', 'paypal_booking_mismatch', 'paypal_currency', 'paypal_amount', 'checkout_payment_mismatch' ), true ) ) { $state = 'payment_review'; }
            $saved = self::record_payment( $row->reference, $row->payment_id, $state, $row, $code );
            if ( is_wp_error( $saved ) ) { return array( 'state' => 'processing', 'message' => $saved->get_error_message(), 'retry_safe' => false ); }
            $row = self::lookup( $row->reference );
            if ( ! $row ) { return array( 'state' => 'processing', 'retry_safe' => false ); }
        }
        $response = array('state'=>$row->state,'hold_expired'=>strtotime($row->expires_at.' UTC')<=time());
        if ( 'payment_failed' === $row->state ) { $response['message'] = __( 'The payment was cancelled or declined. Start a new appointment; contact the salon if your provider shows a charge.', 'yatoon-booking-system' ); }
        if ( $row->state === 'paid_unbooked' ) {
            $fields = array('stripe'=>'deposit_intent_id','square'=>'square_payment_id','paypal'=>'paypal_order_id');
            $response['payment_field']=$fields[$row->provider] ?? ''; $response['payment_id']=$row->payment_id;
            $response['message']=__('Payment received; the appointment still needs confirmation. Resume this appointment or contact the salon with your reference. Do not pay again.','yatoon-booking-system');
        }
        return $response;
    }
    /**
     * Shutdown hook for a booking request that carried a verified payment.
     *
     * 4.10.2: if the request ended without saving the appointment, the
     * checkout is marked "paid, appointment needs confirmation" right away
     * (the provider was verified in this request) and a reconciliation run is
     * queued for just after the 15-minute alert threshold, instead of waiting
     * for the next hourly run. Nothing here calls a payment provider.
     *
     * @param string $reference Booking attempt reference.
     */
    public static function paid_request_finished( $reference ) {
        global $wpdb;
        $reference = self::reference( array( 'client_reference' => $reference ) );
        if ( ! $reference || ! self::ready() ) { return; }
        $booked = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE client_reference=%s LIMIT 1", $reference ) );
        if ( $booked || $wpdb->last_error ) { return; }
        $row = self::lookup( $reference );
        if ( ! $row || ! $row->payment_id || ! in_array( $row->state, array( 'draft', 'processing', 'paid_unbooked' ), true ) ) { return; }
        if ( 'paid_unbooked' !== $row->state ) {
            self::record_payment( $reference, $row->payment_id, 'paid_unbooked' );
        }
        $due = max( time() + 60, strtotime( $row->created_at . ' UTC' ) + 960 );
        if ( ! wp_next_scheduled( 'yatoon_checkout_reconcile_soon' ) ) {
            wp_schedule_single_event( $due, 'yatoon_checkout_reconcile_soon' );
        }
    }

    public static function provider_reference( $reference ) { return 'yb-' . substr(hash('sha256',home_url().'|'.$reference),0,32); }
    public static function ajax_status() {
        check_ajax_referer('yatoon_frontend_nonce','nonce');
        if (function_exists('yatoon_public_rate_limit')) { yatoon_public_rate_limit('checkout_status',20,10); }
        $row=self::authorize($_POST,false);
        if(is_wp_error($row)) { wp_send_json_error(array('message'=>$row->get_error_message())); }
        wp_send_json_success(self::status($row));
    }
    public static function active_holds() {
        if(!self::ready()) { return array(); }
        static $cache=array();
        $site_id = get_current_blog_id();
        $reference = self::$own_reference[ $site_id ] ?? '';
        $cache_key = $site_id . ':' . $reference;
        if ( isset( $cache[ $cache_key ] ) ) {
            return $cache[ $cache_key ];
        }
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare('SELECT holds FROM '.self::table()." WHERE expires_at>%s AND state IN ('draft','processing','paid_unbooked','payment_review') AND reference<>%s",gmdate('Y-m-d H:i:s'), $reference )); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        $holds=class_exists( 'YATOON_Remote_Bookings' ) ? YATOON_Remote_Bookings::holds() : array(); foreach((array)$rows as $row) { foreach((array)json_decode($row->holds,true) as $hold) { $holds[]=$hold; } }
        $cache[ $cache_key ] = $holds;
        return $holds;
    }
    public static function staff_holds( $staff_id ) {
        $rows=array();
        foreach(self::active_holds() as $hold) {
            if((int)$hold['staff_id']!==(int)$staff_id) continue;
            $tz=new DateTimeZone($hold['booking_timezone']);
            foreach($hold['staff_windows'] ?? array() as $window) {
                $piece=$hold;$piece['start_time']=(new DateTime('@'.$window[0]))->setTimezone($tz)->format('Y-m-d H:i:s');$piece['end_time']=(new DateTime('@'.$window[1]))->setTimezone($tz)->format('Y-m-d H:i:s');$piece['pad_before']=0;$piece['pad_after']=0;$rows[]=(object)$piece;
            }
        }
        return $rows;
    }
    public static function booking_created( $booking_id, $data = array() ) {
        global $wpdb;
        $booking_id = is_array($booking_id) ? absint($booking_id['booking_id'] ?? 0) : absint($booking_id);
        $ref=$wpdb->get_var($wpdb->prepare("SELECT client_reference FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d",absint($booking_id)));
        if($ref && ($row=self::lookup($ref))) { self::record_payment($ref,$row->payment_id,'confirmed'); }
    }
    private static function email_hash($email) { return hash_hmac('sha256',strtolower(sanitize_email($email)),wp_salt('auth')); }
    public static function exporter($items) {
        $items['yatoon-checkouts']=array('exporter_friendly_name'=>__( 'Yatoon checkout drafts', 'yatoon-booking-system' ),'callback'=>array(__CLASS__,'privacy_export'));return $items;
    }
    public static function eraser($items) {
        $items['yatoon-checkouts']=array('eraser_friendly_name'=>__( 'Yatoon checkout drafts', 'yatoon-booking-system' ),'callback'=>array(__CLASS__,'privacy_erase'));return $items;
    }
    private static function privacy_rows($email,$page) {
        if(!self::ready()) return array();global $wpdb;
        return (array)$wpdb->get_results($wpdb->prepare('SELECT * FROM '.self::table().' WHERE email_hash=%s ORDER BY reference LIMIT 50 OFFSET %d',self::email_hash($email),(max(1,(int)$page)-1)*50)); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
    }
    public static function privacy_export($email,$page=1) {
        $rows=self::privacy_rows($email,$page);$data=array();
        foreach($rows as $row) {
            $draft=json_decode(YATOON_Crypto::decrypt($row->payload),true) ?: array();
            $fields=array();foreach(array('customer_name','customer_email','customer_phone','start_at','services_json','notes') as $key) $fields[]=array('name'=>ucwords(str_replace('_',' ',$key)),'value'=>(string)($draft[$key]??''));
            $fields[]=array('name'=>__( 'Reference', 'yatoon-booking-system' ),'value'=>$row->reference);$fields[]=array('name'=>__( 'State', 'yatoon-booking-system' ),'value'=>$row->state);
            $data[]=array('group_id'=>'yatoon-checkouts','group_label'=>__( 'Yatoon checkout drafts', 'yatoon-booking-system' ),'item_id'=>'checkout-'.$row->reference,'data'=>$fields);
        }
        return array('data'=>$data,'done'=>count($rows)<50);
    }
    public static function privacy_erase($email,$page=1) {
        if(!self::ready()) return array('items_removed'=>false,'items_retained'=>false,'messages'=>array(),'done'=>true);
        $privacy_lock = YATOON_Release_Safety::begin_privacy_change();
        if ( is_wp_error( $privacy_lock ) ) { return array( 'items_removed' => false, 'items_retained' => true, 'messages' => array( $privacy_lock->get_error_message() ), 'done' => false ); }
        global $wpdb;$hash=self::email_hash($email);
        $rows=(array)$wpdb->get_results($wpdb->prepare('SELECT reference FROM '.self::table()." WHERE email_hash=%s AND state IN ('draft','confirmed','resolved') LIMIT 50",$hash)); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        $removed=false;foreach($rows as $row) $removed=yatoon_db_delete(self::table(),array('reference'=>$row->reference)) || $removed;
        $retained=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.self::table()." WHERE email_hash=%s AND state NOT IN ('draft','confirmed','resolved')",$hash))>0; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        YATOON_Reliability::unlock( $privacy_lock );
        return array('items_removed'=>$removed,'items_retained'=>$retained,'messages'=>$retained ? array(__( 'Unresolved payment drafts are retained for payment reconciliation. Contact the salon to resolve the payment first.', 'yatoon-booking-system' )) : array(),'done'=>count($rows)<50);
    }
    public static function menu() { $count = self::exception_count(); $title = __( 'Checkout recovery', 'yatoon-booking-system' ) . ( $count ? ' <span class="update-plugins"><span class="plugin-count">' . absint( $count ) . '</span></span>' : '' ); add_submenu_page('yatoon-booking-system',__( 'Checkout recovery', 'yatoon-booking-system' ),$title,YATOON_Access::OWNER_CAP,'yatoon-checkout-recovery',array(__CLASS__,'render')); }
    public static function admin_remote_discard() {
        if ( ! YATOON_Access::owner() ) { wp_die( esc_html__( 'Forbidden', 'yatoon-booking-system' ) ); }
        $reference = sanitize_text_field( wp_unslash( $_POST['reference'] ?? '' ) );
        check_admin_referer( 'yatoon_remote_discard_' . $reference );
        YATOON_Remote_Bookings::discard( $reference );
        wp_safe_redirect( admin_url( 'admin.php?page=yatoon-checkout-recovery' ) ); exit;
    }
    public static function admin_recheck() {
        if(!YATOON_Access::owner()) { wp_die( esc_html__( 'Forbidden', 'yatoon-booking-system' ) ); }
        check_admin_referer('yatoon_checkout_recheck'); self::reconcile(); YATOON_Remote_Bookings::recover(); if ( class_exists( 'Yatoon_Square_Payments' ) ) { Yatoon_Square_Payments::get_instance()->reconcile_pending_refunds(); }
        wp_safe_redirect(admin_url('admin.php?page=yatoon-checkout-recovery'));exit;
    }
    /** 4.10.2: let the salon close a paid exception once it was refunded or confirmed another way. */
    public static function admin_resolve() {
        if ( ! YATOON_Access::owner() ) { wp_die( esc_html__( 'Forbidden', 'yatoon-booking-system' ) ); }
        $reference = sanitize_text_field( wp_unslash( $_POST['reference'] ?? '' ) );
        check_admin_referer( 'yatoon_checkout_resolve_' . $reference );
        $row = self::lookup( $reference );
        if ( $row && in_array( $row->state, array( 'paid_unbooked', 'payment_review', 'refund_failed' ), true ) ) {
            self::record_payment( $reference, $row->payment_id, 'resolved', $row );
            yatoon_safe_log( 'Checkout ' . $reference . ' marked as handled by user ' . get_current_user_id() . '.' );
        }
        wp_safe_redirect( admin_url( 'admin.php?page=yatoon-checkout-recovery&yatoon_resolved=1' ) );
        exit;
    }
    /**
     * 4.11.0: one-click refund for a payment that was received but whose
     * appointment could not be booked. Uses the provider's own refund API with
     * a stable idempotency key, so pressing the button twice never refunds twice.
     */
    public static function admin_refund() {
        if ( ! YATOON_Access::owner() ) { wp_die( esc_html__( 'Forbidden', 'yatoon-booking-system' ) ); }
        $reference = sanitize_text_field( wp_unslash( $_POST['reference'] ?? '' ) );
        check_admin_referer( 'yatoon_checkout_refund_' . $reference );
        $back = admin_url( 'admin.php?page=yatoon-checkout-recovery' );
        $row  = self::lookup( $reference );
        if ( ! $row || ! in_array( $row->state, array( 'paid_unbooked', 'payment_review' ), true ) || '' === (string) $row->payment_id || (int) $row->amount_minor < 1 ) {
            wp_safe_redirect( add_query_arg( 'yatoon_refund', 'unavailable', $back ) );
            exit;
        }
        if ( 'square' === $row->provider && class_exists( 'Yatoon_Square_Payments' ) ) {
            $result = self::request_square_refund( $reference, ! empty( $_POST['notify_customer'] ) );
            if ( is_wp_error( $result ) ) {
                set_transient( 'yatoon_checkout_refund_error_' . get_current_user_id(), sanitize_text_field( $result->get_error_message() ), 5 * MINUTE_IN_SECONDS );
                $result = 'failed';
            }
            wp_safe_redirect( add_query_arg( 'yatoon_refund', $result, $back ) );
            exit;
        }
        $lock = self::payment_lock( $reference, 5 );
        if ( is_wp_error( $lock ) ) {
            wp_safe_redirect( add_query_arg( 'yatoon_refund', 'busy', $back ) );
            exit;
        }
        $error = '';
        try {
            $row = self::lookup( $reference );
            if ( ! $row || ! in_array( $row->state, array( 'paid_unbooked', 'payment_review' ), true ) ) {
                wp_safe_redirect( add_query_arg( 'yatoon_refund', 'unavailable', $back ) );
                exit;
            }
            $amount   = (int) $row->amount_minor;
            $currency = strtoupper( (string) $row->currency );
            $idem     = 'yatoon-rcv-' . substr( hash( 'sha256', implode( '|', array( $reference, $row->provider, $row->payment_id, $amount ) ) ), 0, 40 );
            $reason   = 'Checkout recovery: appointment could not be confirmed (' . $reference . ')';
            $refund_id = '';
            if ( 'stripe' === $row->provider && class_exists( 'Yatoon_Stripe' ) ) {
                $res = Yatoon_Stripe::get_instance()->refund_payment( $row->payment_id, $amount, $idem, $reason );
                if ( is_wp_error( $res ) ) {
                    $error = $res->get_error_message();
                    // "No successful charge" means the customer was never charged
                    // (an abandoned or declined attempt). Say so, and what to do.
                    if ( false !== stripos( $error, 'charge' ) && method_exists( 'Yatoon_Stripe', 'verify_payment' ) ) {
                        $check = Yatoon_Stripe::verify_payment( $row->payment_id, null, true );
                        if ( is_wp_error( $check ) && 'payment_incomplete' === $check->get_error_code() ) {
                            $error = sprintf(
                                /* translators: %s: the payment status reported by Stripe, such as requires_payment_method. */
                                __( 'Stripe shows this payment as "%s": it was never completed, so the customer was not charged and there is nothing to refund. Click "Mark as handled" to remove it from this list.', 'yatoon-booking-system' ),
                                sanitize_text_field( trim( (string) preg_replace( '/^.*Status:\s*/', '', $check->get_error_message() ) ) )
                            );
                        } elseif ( is_wp_error( $check ) && 'payment_refunded' === $check->get_error_code() ) {
                            $error = __( 'This payment was already refunded in Stripe. Click "Mark as handled" to remove it from this list.', 'yatoon-booking-system' );
                        }
                    }
                }
                elseif ( empty( $res['id'] ) || in_array( strtolower( (string) ( $res['status'] ?? '' ) ), array( 'failed', 'canceled' ), true ) ) { $error = __( 'Stripe did not accept the refund.', 'yatoon-booking-system' ); }
                else { $refund_id = (string) $res['id']; }
            } elseif ( 'paypal' === $row->provider && class_exists( 'Yatoon_PayPal' ) ) {
                $paid = Yatoon_PayPal::verify_payment( $row->payment_id );
                if ( is_wp_error( $paid ) ) { $error = $paid->get_error_message(); }
                else {
                    $res = Yatoon_PayPal::get_instance()->refund_capture( $paid['capture_id'], $amount, $currency, $idem, $reason );
                    if ( is_wp_error( $res ) ) { $error = $res->get_error_message(); }
                    elseif ( empty( $res['id'] ) ) { $error = __( 'PayPal did not accept the refund.', 'yatoon-booking-system' ); }
                    else { $refund_id = (string) $res['id']; }
                }
            } else {
                $error = __( 'This payment provider is not available for refunds here. Refund it in your provider dashboard, then mark it as handled.', 'yatoon-booking-system' );
            }
            if ( '' === $error ) {
                yatoon_db_update( self::table(), array( 'state' => 'resolved', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'reference' => $reference ) );
                yatoon_safe_log( 'Checkout ' . $reference . ' refunded (' . $row->provider . ' ' . $refund_id . ') by user ' . get_current_user_id() . '.' );
                if ( class_exists( 'YATOON_Activity_Log' ) ) {
                    YATOON_Activity_Log::record( 'checkout_refunded', __( 'Unbooked checkout payment refunded.', 'yatoon-booking-system' ), array( 'reference' => $reference, 'provider' => $row->provider, 'refund_id' => $refund_id ) );
                }
                if ( ! empty( $_POST['notify_customer'] ) ) { self::email_refund_confirmation( $row ); }
            }
        } finally {
            YATOON_Reliability::unlock( $lock );
        }
        if ( '' !== $error ) {
            set_transient( 'yatoon_checkout_refund_error_' . get_current_user_id(), sanitize_text_field( $error ), 5 * MINUTE_IN_SECONDS );
            wp_safe_redirect( add_query_arg( 'yatoon_refund', 'failed', $back ) );
            exit;
        }
        wp_safe_redirect( add_query_arg( 'yatoon_refund', 'ok', $back ) );
        exit;
    }
    /**
     * 4.11.0: appointments a received payment could be moved to.
     *
     * Same customer (email or the last ten phone digits), not cancelled, from
     * yesterday on, and not already carrying an online payment -- so a payment
     * can never be stacked onto an appointment that was paid another way.
     */
    private static function apply_candidates( array $draft ) {
        global $wpdb;
        $email  = strtolower( sanitize_email( (string) ( $draft['customer_email'] ?? '' ) ) );
        $digits = substr( preg_replace( '/\D/', '', (string) ( $draft['customer_phone'] ?? '' ) ), -10 );
        if ( '' === $email && strlen( $digits ) < 7 ) { return array(); }
        $since = function_exists( 'current_time' ) ? gmdate( 'Y-m-d 00:00:00', strtotime( current_time( 'Y-m-d' ) ) - DAY_IN_SECONDS ) : gmdate( 'Y-m-d 00:00:00', time() - DAY_IN_SECONDS );
        $rows = (array) $wpdb->get_results( $wpdb->prepare(
            "SELECT b.id, b.start_time, b.total_price, b.customer_name, b.customer_email, b.customer_phone, b.status, s.name AS service_name, st.name AS staff_name
               FROM {$wpdb->prefix}yatoon_bookings b
               LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = b.service_id
               LEFT JOIN {$wpdb->prefix}yatoon_staff st ON st.id = b.staff_id
              WHERE b.start_time >= %s
                AND LOWER(COALESCE(b.status,'')) NOT IN ('cancelled','canceled','cancelled_by_customer','canceled_by_customer','cancelled_by_seller','canceled_by_seller','declined')
                AND COALESCE(b.deposit_intent_id,'') = ''
                AND ( ( %s <> '' AND LOWER(b.customer_email) = %s ) OR ( %s <> '' AND RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(b.customer_phone,' ',''),'-',''),'(',''),')',''),'+',''),'.',''),10) = %s ) )
              ORDER BY b.start_time ASC
              LIMIT 15",
            $since, $email, $email, strlen( $digits ) >= 7 ? $digits : '', strlen( $digits ) >= 7 ? $digits : ''
        ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return $wpdb->last_error ? array() : $rows;
    }

    /** Provider reference in the same format the booking creator stores. */
    private static function booking_payment_reference( $row ) {
        if ( 'square' === $row->provider ) { return 'square:' . $row->payment_id; }
        if ( 'paypal' === $row->provider ) {
            $capture = '';
            if ( class_exists( 'Yatoon_PayPal' ) ) {
                $paid = Yatoon_PayPal::verify_payment( $row->payment_id );
                if ( ! is_wp_error( $paid ) ) { $capture = (string) ( $paid['capture_id'] ?? '' ); }
            }
            return 'paypal:' . $row->payment_id . ( '' !== $capture ? ':' . $capture : '' );
        }
        return (string) $row->payment_id;
    }

    /**
     * 4.11.0: move a received payment onto an appointment booked afterwards
     * (the "rebook" half of refund-or-rebook). The salon books the new time the
     * usual way -- calendar, staff app or Square -- and then applies the money
     * here, so it is counted as paid and never collected twice at checkout.
     */
    public static function admin_apply() {
        if ( ! YATOON_Access::owner() ) { wp_die( esc_html__( 'Forbidden', 'yatoon-booking-system' ) ); }
        $reference  = sanitize_text_field( wp_unslash( $_POST['reference'] ?? '' ) );
        check_admin_referer( 'yatoon_checkout_apply_' . $reference );
        $booking_id = absint( wp_unslash( $_POST['booking_id'] ?? 0 ) );
        $back       = admin_url( 'admin.php?page=yatoon-checkout-recovery' );
        $lock       = self::payment_lock( $reference, 5 ); // Same lock as refund: one or the other, never both.
        if ( is_wp_error( $lock ) ) {
            wp_safe_redirect( add_query_arg( 'yatoon_apply', 'busy', $back ) );
            exit;
        }
        $result = 'unavailable';
        try {
            global $wpdb;
            $row = self::lookup( $reference );
            if ( $row && $booking_id && in_array( $row->state, array( 'paid_unbooked', 'payment_review' ), true ) && '' !== (string) $row->payment_id && (int) $row->amount_minor > 0 ) {
                $draft      = json_decode( YATOON_Crypto::decrypt( $row->payload ), true ) ?: array();
                $candidates = wp_list_pluck( self::apply_candidates( $draft ), 'id' );
                $booking    = in_array( (string) $booking_id, array_map( 'strval', $candidates ), true )
                    ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d", $booking_id ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                    : null;
                // Re-check with the provider now. The stored state may be stale or
                // may have been a "needs review" payment that never verified.
                $verified = $booking ? self::verify_provider_payment( $row ) : null;
                $already_paid = $booking && ( ! empty( $booking->deposit_paid ) || in_array( (string) ( $booking->payment_status ?? '' ), array( 'paid', 'deposit_paid', 'partially_paid', 'refunded', 'partially_refunded' ), true ) );
                $used_elsewhere = $booking ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE deposit_intent_id=%s LIMIT 1", self::booking_payment_reference( $row ) ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
                if ( $booking && is_wp_error( $verified ) ) {
                    $result = 'unverified';
                } elseif ( $booking && ( $already_paid || $used_elsewhere ) ) {
                    $result = 'already_paid';
                } elseif ( $booking && '' === (string) ( $booking->deposit_intent_id ?? '' ) ) {
                    $amount   = class_exists( 'Yatoon_Stripe' ) ? (float) Yatoon_Stripe::from_stripe_amount( (int) $row->amount_minor, $row->currency ) : round( (int) $row->amount_minor / 100, 2 );
                    $paid_ref = self::booking_payment_reference( $row );
                    $note     = trim( (string) ( $booking->payment_note ?? '' ) . ' ' . sprintf( 'Online payment from checkout %s applied by user %d.', $reference, get_current_user_id() ) );
                    $updated  = yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', array(
                        'deposit_paid'      => 1,
                        'deposit_amount'    => $amount,
                        'deposit_intent_id' => $paid_ref,
                        'payment_status'    => $amount + 0.004 >= (float) $booking->total_price ? 'paid' : 'deposit_paid',
                        'payment_note'      => substr( $note, 0, 1000 ),
                    ), array( 'id' => $booking_id, 'deposit_intent_id' => '' ) );
                    if ( 1 === (int) $updated ) {
                        if ( class_exists( 'YATOON_Commerce' ) ) {
                            YATOON_Commerce::create_for_booking( array( 'booking_id' => $booking_id ) );
                            YATOON_Commerce::record_online_payment( $booking_id );
                        }
                        yatoon_db_update( self::table(), array( 'state' => 'confirmed', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'reference' => $reference ) );
                        yatoon_safe_log( 'Checkout ' . $reference . ' payment applied to booking ' . $booking_id . ' by user ' . get_current_user_id() . '.' );
                        if ( class_exists( 'YATOON_Activity_Log' ) ) {
                            YATOON_Activity_Log::record( 'checkout_applied', __( 'Unbooked checkout payment applied to an appointment.', 'yatoon-booking-system' ), array( 'reference' => $reference, 'booking_id' => $booking_id ) );
                        }
                        $result = 'ok';
                    } else {
                        $result = 'failed';
                    }
                }
            }
        } finally {
            YATOON_Reliability::unlock( $lock );
        }
        wp_safe_redirect( add_query_arg( 'yatoon_apply', $result, $back ) );
        exit;
    }

    public static function render() {
        if ( ! YATOON_Access::owner() ) { return; }
        global $wpdb;
        $total = self::ready() ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE state NOT IN ('confirmed','resolved')" ) : 0; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        $page = min( max( 1, absint( $_GET['checkout_page'] ?? 1 ) ), max( 1, (int) ceil( $total / 50 ) ) );
        $rows = self::ready() ? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE state NOT IN ('confirmed','resolved') ORDER BY (state='paid_unbooked') DESC,(state='payment_review') DESC,created_at DESC LIMIT 50 OFFSET %d", ( $page - 1 ) * 50 ) ) : array(); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
        $states = array( 'draft' => __( 'Draft', 'yatoon-booking-system' ), 'processing' => __( 'Checking payment', 'yatoon-booking-system' ), 'paid_unbooked' => __( 'Paid — appointment needs confirmation', 'yatoon-booking-system' ), 'payment_review' => __( 'Payment needs review', 'yatoon-booking-system' ), 'payment_failed' => __( 'Payment cancelled or declined', 'yatoon-booking-system' ), 'refund_pending' => __( 'Square refund pending', 'yatoon-booking-system' ), 'refund_failed' => __( 'Square refund failed — follow up with the customer', 'yatoon-booking-system' ) );
        echo '<div class="wrap yatoon-recovery"><h1>' . esc_html__( 'Checkout recovery', 'yatoon-booking-system' ) . '</h1><p>' . esc_html__( 'Check the payment provider before collecting another payment or issuing a refund. A received payment still needs an available appointment.', 'yatoon-booking-system' ) . '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        if ( ! empty( $_GET['yatoon_resolved'] ) ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Marked as handled.', 'yatoon-booking-system' ) . '</p></div>'; }
        $refund_flag = isset( $_GET['yatoon_refund'] ) ? sanitize_key( wp_unslash( $_GET['yatoon_refund'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only result flag after a redirect.
        if ( 'ok' === $refund_flag ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'The payment was refunded and removed from this list.', 'yatoon-booking-system' ) . '</p></div>'; }
        elseif ( 'pending' === $refund_flag ) { echo '<div class="notice notice-info inline"><p>' . esc_html__( 'The refund is pending. This checkout stays on the list until Square confirms the result.', 'yatoon-booking-system' ) . '</p></div>'; }
        elseif ( 'failed' === $refund_flag ) {
            $refund_error_key = 'yatoon_checkout_refund_error_' . get_current_user_id();
            $refund_error = (string) get_transient( $refund_error_key );
            delete_transient( $refund_error_key );
            echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The refund was not completed.', 'yatoon-booking-system' ) . ' ' . esc_html( $refund_error ) . '</p></div>';
        } elseif ( 'busy' === $refund_flag || 'unavailable' === $refund_flag ) { echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This payment is already being handled or can no longer be refunded here. Reload and check its state.', 'yatoon-booking-system' ) . '</p></div>'; }
        $apply_flag = isset( $_GET['yatoon_apply'] ) ? sanitize_key( wp_unslash( $_GET['yatoon_apply'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only result flag after a redirect.
        if ( 'ok' === $apply_flag ) { echo '<div class="notice notice-success inline"><p>' . esc_html__( 'The payment was added to the appointment and removed from this list.', 'yatoon-booking-system' ) . '</p></div>'; }
        elseif ( 'unverified' === $apply_flag ) { echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The payment provider could not confirm this payment as completed, so it was not added to the appointment. Check the payment with the provider, then try again or refund it.', 'yatoon-booking-system' ) . '</p></div>'; }
        elseif ( 'already_paid' === $apply_flag ) { echo '<div class="notice notice-error inline"><p>' . esc_html__( 'That appointment already has a payment recorded, so nothing was changed. Choose another appointment or refund this payment.', 'yatoon-booking-system' ) . '</p></div>'; }
        elseif ( '' !== $apply_flag ) { echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The payment could not be added to that appointment. Reload and check that the appointment still exists and has no other online payment.', 'yatoon-booking-system' ) . '</p></div>'; }
        wp_nonce_field( 'yatoon_checkout_recheck' );
        echo '<input type="hidden" name="action" value="yatoon_checkout_recheck"><button class="button button-primary">' . esc_html__( 'Check payments and Square saves', 'yatoon-booking-system' ) . '</button></form><div class="yatoon-recovery-list">';
        foreach ( (array) $rows as $row ) {
            $draft = json_decode( YATOON_Crypto::decrypt( $row->payload ), true ) ?: array();
            echo '<article class="yatoon-recovery-card"><h2>' . esc_html( $states[ $row->state ] ?? $row->state ) . '</h2><dl>';
            $details = array( __( 'Reference', 'yatoon-booking-system' ) => $row->reference, __( 'Customer / appointment', 'yatoon-booking-system' ) => implode( ' · ', array_filter( array( $draft['customer_name'] ?? '', $draft['customer_email'] ?? '', $draft['start_at'] ?? '' ) ) ), __( 'Provider / payment', 'yatoon-booking-system' ) => $row->provider . ' / ' . $row->payment_id, __( 'Hold expires (UTC)', 'yatoon-booking-system' ) => $row->expires_at );
            if ( $row->refund_status ) {
                $details[ __( 'Square refund status', 'yatoon-booking-system' ) ] = $row->refund_status . ( $row->refund_id ? ' / ' . $row->refund_id : '' );
            }
            foreach ( $details as $label => $value ) { echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>'; }
            echo '</dl>';
            if ( in_array( $row->state, array( 'paid_unbooked', 'payment_review' ), true ) && '' !== (string) $row->payment_id && (int) $row->amount_minor > 0 && in_array( $row->provider, array( 'stripe', 'square', 'paypal' ), true ) ) {
                $refund_display = class_exists( 'Yatoon_Stripe' ) ? number_format_i18n( Yatoon_Stripe::from_stripe_amount( (int) $row->amount_minor, $row->currency ), 2 ) . ' ' . strtoupper( $row->currency ) : strtoupper( $row->currency ) . ' ' . (int) $row->amount_minor;
                /* translators: %s: amount and currency. */
                $refund_confirm = sprintf( __( 'Refund %s to the customer now? This cannot be undone.', 'yatoon-booking-system' ), $refund_display );
                echo '<form method="post" style="margin-bottom:8px" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-yatoon-confirm="' . esc_attr( $refund_confirm ) . '" data-yatoon-confirm-ok="' . esc_attr( sprintf( /* translators: %s: amount and currency. */ __( 'Refund %s', 'yatoon-booking-system' ), $refund_display ) ) . '">';
                wp_nonce_field( 'yatoon_checkout_refund_' . $row->reference );
                echo '<input type="hidden" name="action" value="yatoon_checkout_refund"><input type="hidden" name="reference" value="' . esc_attr( $row->reference ) . '">';
                echo '<label style="display:block;margin-bottom:6px"><input type="checkbox" name="notify_customer" value="1" checked> ' . esc_html__( 'Email the customer that they were refunded', 'yatoon-booking-system' ) . '</label>';
                /* translators: %s: amount and currency. */
                echo '<button class="button button-primary">' . esc_html( sprintf( __( 'Refund %s', 'yatoon-booking-system' ), $refund_display ) ) . '</button></form>';
            }
            if ( in_array( $row->state, array( 'paid_unbooked', 'payment_review' ), true ) && '' !== (string) $row->payment_id && (int) $row->amount_minor > 0 ) {
                $candidates = self::apply_candidates( $draft );
                echo '<div class="yatoon-recovery-apply" style="margin:0 0 10px;padding:10px;border:1px solid #dcdcde;border-radius:6px">';
                echo '<strong>' . esc_html__( 'Rebook with this payment', 'yatoon-booking-system' ) . '</strong>';
                if ( $candidates ) {
                    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:6px">';
                    wp_nonce_field( 'yatoon_checkout_apply_' . $row->reference );
                    echo '<input type="hidden" name="action" value="yatoon_checkout_apply"><input type="hidden" name="reference" value="' . esc_attr( $row->reference ) . '">';
                    echo '<select name="booking_id" required style="max-width:100%">';
                    foreach ( $candidates as $candidate ) {
                        $when = function_exists( 'yatoon_format_local' ) ? yatoon_format_local( 'D M j, g:i A', $candidate->start_time ) : $candidate->start_time;
                        $label = implode( ' · ', array_filter( array( $when, $candidate->service_name, $candidate->staff_name, $candidate->customer_name ) ) );
                        echo '<option value="' . esc_attr( $candidate->id ) . '">' . esc_html( $label ) . '</option>';
                    }
                    echo '</select> <button class="button">' . esc_html__( 'Add payment to this appointment', 'yatoon-booking-system' ) . '</button></form>';
                    echo '<p class="description">' . esc_html__( 'The appointment is marked as paid (or deposit paid), so the customer is not charged again at checkout.', 'yatoon-booking-system' ) . '</p>';
                } else {
                    echo '<p class="description" style="margin:6px 0 0">' . esc_html__( 'Book the customer a new time first (Calendar, staff app or Square), then reload this page to add this payment to it. Only appointments for the same email or phone with no other online payment are listed.', 'yatoon-booking-system' ) . '</p>';
                }
                echo '</div>';
            }
            if ( in_array( $row->state, array( 'paid_unbooked', 'payment_review', 'refund_failed' ), true ) ) {
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-yatoon-confirm="' . esc_attr( __( 'Only continue if this payment was refunded in your payment provider, or the customer was booked another way. This removes it from the list.', 'yatoon-booking-system' ) ) . '" data-yatoon-confirm-ok="' . esc_attr__( 'Mark as handled', 'yatoon-booking-system' ) . '">';
                wp_nonce_field( 'yatoon_checkout_resolve_' . $row->reference );
                echo '<input type="hidden" name="action" value="yatoon_checkout_resolve"><input type="hidden" name="reference" value="' . esc_attr( $row->reference ) . '"><button class="button">' . esc_html__( 'Mark as handled', 'yatoon-booking-system' ) . '</button></form>';
            }
            echo '</article>';
        }
        if ( ! $rows ) { echo '<p>' . esc_html__( 'No unfinished checkouts.', 'yatoon-booking-system' ) . '</p>'; }
        echo '</div><p>' . esc_html( sprintf( /* translators: %d: total number. */ _n( '%d unfinished checkout.', '%d unfinished checkouts.', $total, 'yatoon-booking-system' ), $total ) ) . '</p>';
        if ( $page > 1 ) { echo '<a class="button" href="' . esc_url( add_query_arg( 'checkout_page', $page - 1 ) ) . '">' . esc_html__( 'Previous', 'yatoon-booking-system' ) . '</a> '; }
        if ( $page * 50 < $total ) { echo '<a class="button" href="' . esc_url( add_query_arg( 'checkout_page', $page + 1 ) ) . '">' . esc_html__( 'Next', 'yatoon-booking-system' ) . '</a>'; }
        $pending = YATOON_Remote_Bookings::pending();
        if ( $pending ) {
            echo '<h2>' . esc_html__( 'Square saves awaiting recovery', 'yatoon-booking-system' ) . '</h2><p>' . esc_html__( 'Use the check button above to retry these saves with the original Square request. If recovery cannot complete, compare the reference and Square booking ID before editing or creating a replacement.', 'yatoon-booking-system' ) . '</p><div class="yatoon-recovery-list">';
            foreach ( array_slice( $pending, 0, 50 ) as $intent ) {
                echo '<article class="yatoon-recovery-card"><h3>' . esc_html( $intent['reference'] ) . '</h3><p>' . esc_html( ( $intent['remote_id'] ?? '' ) . ' · ' . ( $intent['data']['start_time'] ?? '' ) ) . '</p>';
                if ( ! empty( $intent['last_error'] ) ) { echo '<p>' . esc_html( sprintf( /* translators: %s: error text from Square or the site. */ __( 'Last answer: %s', 'yatoon-booking-system' ), $intent['last_error'] ) ) . '</p>'; }
                if ( 'accepted' !== ( $intent['phase'] ?? '' ) ) {
                    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-yatoon-confirm="' . esc_attr( __( 'Only discard this after checking in Square that the appointment is not there (or is already as you want it). It cannot be undone.', 'yatoon-booking-system' ) ) . '">';
                    wp_nonce_field( 'yatoon_remote_discard_' . $intent['reference'] );
                    echo '<input type="hidden" name="action" value="yatoon_remote_discard"><input type="hidden" name="reference" value="' . esc_attr( $intent['reference'] ) . '"><button class="button">' . esc_html__( 'Discard this save', 'yatoon-booking-system' ) . '</button></form>';
                }
                echo '</article>';
            }
            echo '</div>';
        }
        echo '<p>' . esc_html__( 'Contact the customer to agree on another time or handle a refund through your payment tools if the original appointment cannot be confirmed.', 'yatoon-booking-system' ) . '</p></div>';
        YATOON_Confirm_Dialog::print_script();
    }
}
YATOON_Checkout_Recovery::init();
