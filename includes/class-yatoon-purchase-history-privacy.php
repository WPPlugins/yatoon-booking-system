<?php

/** WordPress privacy tools for purchase history retained from Pro. */

if ( ! defined( 'ABSPATH' ) ) { exit; }



final class YATOON_Purchase_History_Privacy {

    const SCHEMA = '4103-1';



    public static function init() {
        add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporter' ) );
        add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'eraser' ) );
    }

    public static function lookup( $reference ) {
        global $wpdb;
        if ( self::SCHEMA !== get_option( 'yatoon_purchase_schema', '' ) ) { return null; }
        $table = $wpdb->prefix . 'yatoon_purchase_attempts';
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE reference=%s", $reference ) );
    }

    private static function email_hash( $email ) {
        return hash_hmac( 'sha256', strtolower( sanitize_email( $email ) ), wp_salt( 'auth' ) );
    }

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . 'yatoon_purchase_attempts';
    }

    private static function save( $reference, $changes ) {
        $changes['updated_at'] = gmdate( 'Y-m-d H:i:s' );
        return false !== yatoon_db_update( self::table(), $changes, array( 'reference' => $reference ) );
    }

    public static function exporter( $items ) {
        $items['yatoon-purchases'] = array( 'exporter_friendly_name' => __( 'Yatoon purchases', 'yatoon-booking-system' ), 'callback' => array( __CLASS__, 'privacy_export' ) ); return $items;
    }

    public static function eraser( $items ) {
        $items['yatoon-purchases'] = array( 'eraser_friendly_name' => __( 'Yatoon purchases', 'yatoon-booking-system' ), 'callback' => array( __CLASS__, 'privacy_erase' ) ); return $items;
    }

    public static function privacy_export( $email, $page = 1 ) {
        if ( self::SCHEMA !== get_option( 'yatoon_purchase_schema', '' ) ) { return array( 'data' => array(), 'done' => true ); }
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_purchase_attempts';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE email_hash=%s ORDER BY reference LIMIT 50 OFFSET %d", self::email_hash( $email ), ( max( 1, (int) $page ) - 1 ) * 50 ) );
        $data = array();
        foreach ( (array) $rows as $row ) {
            $payload = json_decode( YATOON_Crypto::decrypt( $row->payload ), true );
            $fields = array();
            foreach ( array_merge( (array) ( $payload['input'] ?? array() ), array( 'reference' => $row->reference, 'state' => $row->state, 'amount_minor' => $row->amount_minor, 'currency' => $row->currency ) ) as $key => $value ) { $fields[] = array( 'name' => $key, 'value' => (string) $value ); }
            $data[] = array( 'group_id' => 'yatoon-purchases', 'group_label' => __( 'Yatoon purchases', 'yatoon-booking-system' ), 'item_id' => $row->reference, 'data' => $fields );
        }
        return array( 'data' => $data, 'done' => count( $rows ) < 50 );
    }

    public static function privacy_erase( $email, $page = 1 ) {
        if ( self::SCHEMA !== get_option( 'yatoon_purchase_schema', '' ) ) { return array( 'items_removed' => false, 'items_retained' => false, 'messages' => array(), 'done' => true ); }
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_purchase_attempts';
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE email_hash=%s AND erased_at IS NULL LIMIT 50", self::email_hash( $email ) ) );
        $retained = false; $removed = false; $failed = false;
        foreach ( (array) $rows as $row ) {
            $lock = YATOON_Reliability::lock( 'purchase|' . $row->reference );
            if ( is_wp_error( $lock ) ) { $failed = true; break; }
            try {
                $row = self::lookup( $row->reference );
                if ( ! $row ) { continue; }
                $unresolved = $row->provider_started_at && ! in_array( $row->state, array( 'active','refunded','manual','canceled' ), true );
                $changes = array( 'erased_at' => gmdate( 'Y-m-d H:i:s' ), 'token_hash' => hash( 'sha256', random_bytes( 32 ) ) );
                if ( $unresolved ) { $changes['state'] = 'privacy_review'; $retained = true; }
                else { $changes['payload'] = ''; $changes['email_hash'] = ''; }
                if ( ! self::save( $row->reference, $changes ) ) { $failed = true; break; }
                $removed = true;
            } finally { YATOON_Reliability::unlock( $lock ); }
        }
        $retained = $retained || (bool) $wpdb->get_var( $wpdb->prepare( "SELECT reference FROM {$table} WHERE email_hash=%s AND state='privacy_review' LIMIT 1", self::email_hash( $email ) ) );
        return array( 'items_removed' => $removed, 'items_retained' => $retained || $failed,
            'messages' => $retained || $failed ? array( __( 'Unresolved purchase payments retain an encrypted provider request for manual reconciliation. Customer access and automatic activation are revoked.', 'yatoon-booking-system' ) ) : array(), 'done' => ! $failed && count( $rows ) < 50 );
    }

}

YATOON_Purchase_History_Privacy::init();

