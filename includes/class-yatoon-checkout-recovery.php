<?php
/** Durable checkout journal. Tokens are bearer secrets; drafts are encrypted at rest. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class YATOON_Checkout_Recovery {
    private static $own_reference = '';
    public static function init() {
        add_action( 'init', array( __CLASS__, 'install' ), 6 );
        foreach ( array( 'prepare', 'status' ) as $action ) {
            add_action( 'wp_ajax_yatoon_checkout_' . $action, array( __CLASS__, 'ajax_' . $action ) );
            add_action( 'wp_ajax_nopriv_yatoon_checkout_' . $action, array( __CLASS__, 'ajax_' . $action ) );
        }
        add_action( 'yatoon_booking_created', array( __CLASS__, 'booking_created' ), 99, 2 );
        add_action( 'yatoon_checkout_reconcile', array( __CLASS__, 'reconcile' ) );
        add_action( 'admin_enqueue_scripts', static function() { if ( isset( $_GET['page'] ) && 'yatoon-checkout-recovery' === $_GET['page'] ) { wp_enqueue_style( 'yatoon-recovery', YATOON_PLUGIN_URL . 'assets/css/yatoon-recovery.css', array(), YATOON_VERSION ); } } );
        add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
        add_action( 'admin_notices', array( __CLASS__, 'exception_notice' ) );
        add_filter('wp_privacy_personal_data_exporters',array(__CLASS__,'exporter'));
        add_filter('wp_privacy_personal_data_erasers',array(__CLASS__,'eraser'));
        add_action( 'admin_post_yatoon_checkout_recheck', array( __CLASS__, 'admin_recheck' ) );
    }
    public static function install() {
        global $wpdb;
        if ( '4805' !== get_option( 'yatoon_checkout_schema', '' ) ) {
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
                PRIMARY KEY  (reference),
                KEY reconciliation (state,updated_at),
                KEY expiry (expires_at),
                KEY privacy (email_hash),
                KEY active_ip (ip_hash,expires_at)
            ) ENGINE=InnoDB " . $wpdb->get_charset_collate() . ';' );
            $columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM `{$table}`" );
            $indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `{$table}`" );
            $names = array_column( $indexes, 'Key_name' );
            if ( ! array_diff( array( 'reference', 'token_hash', 'email_hash', 'ip_hash', 'alerted_at', 'provider_payload', 'state', 'expires_at' ), $columns ) && ! array_diff( array( 'PRIMARY', 'reconciliation', 'expiry', 'privacy', 'active_ip' ), $names ) ) {
                update_option( 'yatoon_checkout_schema', '4805', false );
            }
        }
        if ( ! wp_next_scheduled( 'yatoon_checkout_reconcile' ) ) {
            wp_schedule_event( time() + 300, 'hourly', 'yatoon_checkout_reconcile' );
        }
    }
    private static function table() { global $wpdb; return $wpdb->prefix . 'yatoon_checkouts'; }
    private static function ready() { return '4805' === get_option( 'yatoon_checkout_schema', '' ); }
    public static function reference( $request ) {
        $ref = strtoupper( sanitize_text_field( wp_unslash( $request['client_reference'] ?? '' ) ) );
        return preg_match( '/^[A-Z0-9-]{8,64}$/D', $ref ) ? $ref : '';
    }
    /** Only scheduling / monetary identity is hashed. Ephemeral security tokens are never stored. */
    public static function snapshot( $request ) {
        $data = array();
        foreach ( array( 'client_reference','start_at','services_json','service_id','staff_id','selected_options','yatoon_location_id','location_id','local_staff_map_json','staff_map_json','customer_name','customer_email','customer_phone','guest_label','guest_name','guest_phone','booking_group_id','notes','coupon_code','tip_amount','gift_card_code','gift_card_amount','custom_fields','design_attachment_id','design_upload_token' ) as $key ) {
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
        return self::ready() ? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE reference=%s', $reference ) ) : null;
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
        if ( ! is_wp_error( $row ) ) { self::$own_reference = $row->reference; }
    }
    public static function ajax_prepare() {
        check_ajax_referer( 'yatoon_frontend_nonce', 'nonce' );
        if ( function_exists( 'yatoon_public_rate_limit' ) ) { yatoon_public_rate_limit( 'checkout_hold', 6, 10 ); }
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
                $renew = $row; self::$own_reference = $row->reference;
            } else {
                if ( $changed ) { wp_send_json_error( array( 'message'=>__( 'This checkout has changed. Check its payment status before starting another payment.', 'yatoon-booking-system' ) ) ); }
                wp_send_json_success( self::status( $row ) );
            }
        }
        $challenge = YATOON_Reliability::checkout_challenge( $_POST );
        if ( is_wp_error( $challenge ) ) { wp_send_json_error( array( 'message' => $challenge->get_error_message() ) ); }
        $quota_lock = YATOON_Reliability::lock( 'checkout-active-quota' );
        if ( is_wp_error( $quota_lock ) ) { wp_send_json_error( array( 'message' => $quota_lock->get_error_message() ) ); }
        global $wpdb;
        $email_hash = self::email_hash( sanitize_email( wp_unslash( $_POST['customer_email'] ?? '' ) ) );
        $ip_hash = hash_hmac( 'sha256', YATOON_Request_Guard::client_ip(), wp_salt( 'nonce' ) );
        $active = "expires_at>UTC_TIMESTAMP() AND state IN ('draft','processing','paid_unbooked') AND reference<>%s";
        $email_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE {$active} AND email_hash=%s", $ref, $email_hash ) );
        $ip_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE {$active} AND ip_hash=%s", $ref, $ip_hash ) );
        if ( $wpdb->last_error || $email_count >= 2 || $ip_count >= 4 ) {
            wp_send_json_error( array( 'message' => __( 'You already have appointments waiting for payment. Complete or wait for those reservations before starting another.', 'yatoon-booking-system' ) ), 429 );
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
    private static function payments_enabled() {
        return ( class_exists( 'Yatoon_Stripe' ) && get_option( 'yatoon_deposit_enabled', '0' ) === '1' && get_option( 'yatoon_deposit_gateway', 'stripe' ) === 'stripe' && Yatoon_Stripe::is_configured() )
            || ( class_exists( 'YATOON_PayPal' ) && YATOON_PayPal::is_enabled() )
            || ( class_exists( 'Yatoon_Square_Payments' ) && Yatoon_Square_Payments::is_enabled() );
    }

    public static function exception_count() {
        if ( ! self::ready() ) { return 0; }
        global $wpdb;
        return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE state IN ('paid_unbooked','payment_review') AND created_at<UTC_TIMESTAMP()-INTERVAL 15 MINUTE" );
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
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $count = self::exception_count();
        if ( $count ) {
            /* translators: %d: number of payment exceptions. */
            echo '<div class="notice notice-error"><p>' . esc_html( sprintf( _n( '%d payment needs reconciliation.', '%d payments need reconciliation.', $count, 'yatoon-booking-system' ), $count ) ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=yatoon-checkout-recovery' ) ) . '">' . esc_html__( 'Review payments', 'yatoon-booking-system' ) . '</a></p></div>';
        }
    }

    /** Called before contacting any provider. A changed checkout cannot reuse a charge. */
    public static function begin_payment( $request, $provider, $amount, $currency ) {
        $payment_lock = YATOON_Reliability::lock( 'checkout-payment|' . self::reference( $request ) );
        if ( is_wp_error( $payment_lock ) ) { return $payment_lock; }
        $row = self::authorize( $request );
        if ( is_wp_error( $row ) ) { return $row; }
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
        $saved = yatoon_db_update( self::table(), array( 'provider'=>$provider,'amount_minor'=>(int)$amount,'currency'=>strtoupper($currency),'state'=>$row->state === 'draft' ? 'processing' : $row->state,'updated_at'=>gmdate('Y-m-d H:i:s') ), array('reference'=>$row->reference, 'provider'=>$row->provider, 'payload_hash'=>$row->payload_hash) );
        if(false===$saved) { return new WP_Error('checkout_storage',__('Payment recovery could not be saved. No payment was started.','yatoon-booking-system')); }
        $current = self::lookup( $row->reference );
        if ( ! $current || ! hash_equals($row->payload_hash,$current->payload_hash) || $current->provider !== $provider || (int)$current->amount_minor !== (int)$amount || strtoupper($current->currency) !== strtoupper($currency) ) {
            return new WP_Error('checkout_payment_changed',__('Check the existing payment before changing this checkout.','yatoon-booking-system'));
        }
        return $current;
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
    public static function record_payment( $reference, $payment_id, $state = 'processing' ) {
        $lock = YATOON_Reliability::lock( 'checkout-payment:' . $reference );
        if ( is_wp_error( $lock ) ) { return $lock; }
        try {
            $existing = self::lookup( $reference );
            if ( ! $existing || ( $existing->payment_id && $payment_id && ! hash_equals( $existing->payment_id, (string) $payment_id ) ) ) { return new WP_Error( 'checkout_payment_identity', __( 'Payment confirmation needs review. Keep your reference and do not pay again.', 'yatoon-booking-system' ) ); }
            if ( 'confirmed' === $existing->state ) { $state = 'confirmed'; }
            global $wpdb;
            $saved = yatoon_db_update( self::table(), array( 'payment_id' => sanitize_text_field( $payment_id ?: $existing->payment_id ), 'state' => $state, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'reference' => $reference ) );
            return false === $saved ? new WP_Error( 'checkout_payment_storage', __( 'The payment result could not be saved. Keep your reference, reload to check it and do not pay again.', 'yatoon-booking-system' ) ) : true;
        } finally { YATOON_Reliability::unlock( $lock ); }
    }
    public static function status( $row ) {
        global $wpdb;
        $booked = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE client_reference=%s LIMIT 1", $row->reference ) );
        if ( $booked ) {
            self::record_payment( $row->reference, $row->payment_id, 'confirmed' );
            return array( 'state'=>'confirmed', 'booking_id'=>absint($booked) );
        }
        if(!$row->payment_id && $row->provider==='square' && class_exists('YATOON_Square_API')) {
            $found=(new YATOON_Square_API())->find_checkout_payment(self::provider_reference($row->reference),$row->created_at);
            if(!is_wp_error($found) && !empty($found['id'])) { self::record_payment($row->reference,$found['id']);$row->payment_id=$found['id']; }
        }
        if ( $row->payment_id && 'confirmed' !== $row->state ) {
            $request = json_decode( YATOON_Crypto::decrypt( $row->payload ), true );
            $verified = new WP_Error('provider_unavailable', 'Provider unavailable');
            if ( $row->provider === 'stripe' && class_exists('Yatoon_Stripe') && is_array($request) ) { $verified = Yatoon_Stripe::verify_booking_payment($row->payment_id, (int)$row->amount_minor, wp_slash($request)); }
            elseif ( $row->provider === 'paypal' && class_exists('YATOON_PayPal') ) { $verified = YATOON_PayPal::verify_payment($row->payment_id, (int)$row->amount_minor); }
            elseif ( $row->provider === 'square' && class_exists('YATOON_Square_API') ) {
                $result = (new YATOON_Square_API())->get_payment($row->payment_id);
                $p = !is_wp_error($result) ? ($result['payment'] ?? array()) : array();
                if ( ($p['status'] ?? '') === 'COMPLETED' && (int)($p['amount_money']['amount'] ?? -1) === (int)$row->amount_minor && strtoupper($p['amount_money']['currency'] ?? '') === $row->currency && ($p['reference_id'] ?? '') === self::provider_reference($row->reference) && empty($p['refunded_money']['amount']) ) { $verified = $p; }
            }
            if ( !is_wp_error($verified) ) { self::record_payment($row->reference,$row->payment_id,'paid_unbooked'); $row->state='paid_unbooked'; }
            else { self::record_payment($row->reference,$row->payment_id,'payment_review');$row->state='payment_review'; }
        }
        $response = array('state'=>$row->state,'hold_expired'=>strtotime($row->expires_at.' UTC')<=time());
        if ( $row->state === 'paid_unbooked' ) {
            $fields = array('stripe'=>'deposit_intent_id','square'=>'square_payment_id','paypal'=>'paypal_order_id');
            $response['payment_field']=$fields[$row->provider] ?? ''; $response['payment_id']=$row->payment_id;
            $response['message']=__('Payment received; the appointment still needs confirmation. Resume this appointment or contact the salon with your reference. Do not pay again.','yatoon-booking-system');
        }
        return $response;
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
        if(array_key_exists(self::$own_reference,$cache)) return $cache[self::$own_reference];
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare('SELECT holds FROM '.self::table()." WHERE expires_at>%s AND state IN ('draft','processing','paid_unbooked') AND reference<>%s",gmdate('Y-m-d H:i:s'),self::$own_reference));
        $holds=class_exists( 'YATOON_Remote_Bookings' ) ? YATOON_Remote_Bookings::holds() : array(); foreach((array)$rows as $row) { foreach((array)json_decode($row->holds,true) as $hold) { $holds[]=$hold; } }
        $cache[self::$own_reference]=$holds;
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
    public static function reconcile() {
        if(!self::ready()) { return; } global $wpdb;
        $rows=$wpdb->get_results('SELECT * FROM '.self::table()." WHERE state IN ('processing','paid_unbooked','payment_review') ORDER BY updated_at ASC LIMIT 20");
        foreach((array)$rows as $row) { self::status($row); self::notify_exception( $row->reference ); yatoon_db_update(self::table(),array('updated_at'=>gmdate('Y-m-d H:i:s')),array('reference'=>$row->reference)); }
        // Only abandoned unpaid drafts expire automatically. Paid exceptions remain discoverable.
        yatoon_db_query("DELETE FROM ".self::table()." WHERE state='draft' AND expires_at<UTC_TIMESTAMP()-INTERVAL 2 DAY");
        yatoon_db_query("DELETE FROM ".self::table()." WHERE state='confirmed' AND updated_at<UTC_TIMESTAMP()-INTERVAL 30 DAY");
        if(get_option('yatoon_stage_schema','')==='4805') { yatoon_db_query("DELETE s FROM {$wpdb->prefix}yatoon_booking_stages s LEFT JOIN {$wpdb->prefix}yatoon_bookings b ON b.id=s.booking_id WHERE b.id IS NULL"); }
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
        return (array)$wpdb->get_results($wpdb->prepare('SELECT * FROM '.self::table().' WHERE email_hash=%s ORDER BY reference LIMIT 50 OFFSET %d',self::email_hash($email),(max(1,(int)$page)-1)*50));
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
        $rows=(array)$wpdb->get_results($wpdb->prepare('SELECT reference FROM '.self::table()." WHERE email_hash=%s AND state IN ('draft','confirmed') LIMIT 50",$hash));
        $removed=false;foreach($rows as $row) $removed=yatoon_db_delete(self::table(),array('reference'=>$row->reference)) || $removed;
        $retained=(int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM '.self::table()." WHERE email_hash=%s AND state NOT IN ('draft','confirmed')",$hash))>0;
        YATOON_Reliability::unlock( $privacy_lock );
        return array('items_removed'=>$removed,'items_retained'=>$retained,'messages'=>$retained ? array(__( 'Unresolved payment drafts are retained for payment reconciliation. Contact the salon to resolve the payment first.', 'yatoon-booking-system' )) : array(),'done'=>count($rows)<50);
    }
    public static function menu() { $count = self::exception_count(); $title = __( 'Checkout recovery', 'yatoon-booking-system' ) . ( $count ? ' <span class="update-plugins"><span class="plugin-count">' . absint( $count ) . '</span></span>' : '' ); add_submenu_page('yatoon-booking-system',__( 'Checkout recovery', 'yatoon-booking-system' ),$title,'manage_options','yatoon-checkout-recovery',array(__CLASS__,'render')); }
    public static function admin_recheck() {
        if(!current_user_can('manage_options')) { wp_die(__( 'Forbidden', 'yatoon-booking-system' )); }
        check_admin_referer('yatoon_checkout_recheck'); self::reconcile(); YATOON_Remote_Bookings::recover();
        wp_safe_redirect(admin_url('admin.php?page=yatoon-checkout-recovery'));exit;
    }
    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        global $wpdb;
        $total = self::ready() ? (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . self::table() . " WHERE state<>'confirmed'" ) : 0;
        $page = min( max( 1, absint( $_GET['checkout_page'] ?? 1 ) ), max( 1, (int) ceil( $total / 50 ) ) );
        $rows = self::ready() ? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE state<>'confirmed' ORDER BY (state='paid_unbooked') DESC,(state='payment_review') DESC,created_at DESC LIMIT 50 OFFSET %d", ( $page - 1 ) * 50 ) ) : array();
        $states = array( 'draft' => __( 'Draft', 'yatoon-booking-system' ), 'processing' => __( 'Checking payment', 'yatoon-booking-system' ), 'paid_unbooked' => __( 'Paid — appointment needs confirmation', 'yatoon-booking-system' ), 'payment_review' => __( 'Payment needs review', 'yatoon-booking-system' ) );
        echo '<div class="wrap yatoon-recovery"><h1>' . esc_html__( 'Checkout recovery', 'yatoon-booking-system' ) . '</h1><p>' . esc_html__( 'Check the payment provider before collecting another payment or issuing a refund. A received payment still needs an available appointment.', 'yatoon-booking-system' ) . '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        wp_nonce_field( 'yatoon_checkout_recheck' );
        echo '<input type="hidden" name="action" value="yatoon_checkout_recheck"><button class="button button-primary">' . esc_html__( 'Check payments and Square saves', 'yatoon-booking-system' ) . '</button></form><div class="yatoon-recovery-list">';
        foreach ( (array) $rows as $row ) {
            $draft = json_decode( YATOON_Crypto::decrypt( $row->payload ), true ) ?: array();
            echo '<article class="yatoon-recovery-card"><h2>' . esc_html( $states[ $row->state ] ?? $row->state ) . '</h2><dl>';
            $details = array( __( 'Reference', 'yatoon-booking-system' ) => $row->reference, __( 'Customer / appointment', 'yatoon-booking-system' ) => implode( ' · ', array_filter( array( $draft['customer_name'] ?? '', $draft['customer_email'] ?? '', $draft['start_at'] ?? '' ) ) ), __( 'Provider / payment', 'yatoon-booking-system' ) => $row->provider . ' / ' . $row->payment_id, __( 'Hold expires (UTC)', 'yatoon-booking-system' ) => $row->expires_at );
            foreach ( $details as $label => $value ) { echo '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd>'; }
            echo '</dl></article>';
        }
        if ( ! $rows ) { echo '<p>' . esc_html__( 'No unfinished checkouts.', 'yatoon-booking-system' ) . '</p>'; }
        echo '</div><p>' . esc_html( sprintf( _n( '%d unfinished checkout.', '%d unfinished checkouts.', $total, 'yatoon-booking-system' ), $total ) ) . '</p>';
        if ( $page > 1 ) { echo '<a class="button" href="' . esc_url( add_query_arg( 'checkout_page', $page - 1 ) ) . '">' . esc_html__( 'Previous', 'yatoon-booking-system' ) . '</a> '; }
        if ( $page * 50 < $total ) { echo '<a class="button" href="' . esc_url( add_query_arg( 'checkout_page', $page + 1 ) ) . '">' . esc_html__( 'Next', 'yatoon-booking-system' ) . '</a>'; }
        $pending = YATOON_Remote_Bookings::pending();
        if ( $pending ) {
            echo '<h2>' . esc_html__( 'Square saves awaiting recovery', 'yatoon-booking-system' ) . '</h2><p>' . esc_html__( 'Use the check button above to retry these saves with the original Square request. If recovery cannot complete, compare the reference and Square booking ID before editing or creating a replacement.', 'yatoon-booking-system' ) . '</p><div class="yatoon-recovery-list">';
            foreach ( array_slice( $pending, 0, 50 ) as $intent ) {
                echo '<article class="yatoon-recovery-card"><h3>' . esc_html( $intent['reference'] ) . '</h3><p>' . esc_html( ( $intent['remote_id'] ?? '' ) . ' · ' . ( $intent['data']['start_time'] ?? '' ) ) . '</p></article>';
            }
            echo '</div>';
        }
        echo '<p>' . esc_html__( 'Contact the customer to agree on another time or handle a refund through your payment tools if the original appointment cannot be confirmed.', 'yatoon-booking-system' ) . '</p></div>';
    }

}
YATOON_Checkout_Recovery::init();
