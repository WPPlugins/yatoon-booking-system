<?php
/**
 * Optional, privacy-first retention worker. It never deletes financial or
 * appointment timing records; it removes customer identifiers and reference
 * photos only after the business-selected retention period.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class YATOON_Data_Retention {
    const HOOK = 'yatoon_apply_data_retention';

    public static function init() {
        add_action( self::HOOK, array( __CLASS__, 'run' ) );
        if ( ! wp_next_scheduled( self::HOOK ) ) {
            wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', self::HOOK );
        }
    }

    /** Retention is opt-in: a new install keeps its existing behavior. */
    public static function run() {
        if ( '1' !== (string) get_option( 'yatoon_retention_enabled', '0' ) ) { return; }
        global $wpdb;
        $months = max( 3, min( 120, absint( get_option( 'yatoon_retention_months', 24 ) ) ) );
        // 4.7.2: end_time is stored in SITE LOCAL time, so the cutoff has to be
        // built in the same zone. gmdate( ..., strtotime( '-N months' ) ) built
        // it in UTC, which put the boundary hours out on every site that is not
        // on UTC - erasing identifiers up to a day early behind UTC, and up to a
        // day late ahead of it.
        try {
            $zone   = function_exists( 'yatoon_timezone' ) ? yatoon_timezone() : wp_timezone();
            $cutoff = ( new DateTimeImmutable( 'now', $zone ) )->modify( '-' . $months . ' months' )->format( 'Y-m-d H:i:s' );
        } catch ( Exception $exception ) {
            $cutoff = gmdate( 'Y-m-d H:i:s', strtotime( '-' . $months . ' months' ) );
        }
        $table = $wpdb->prefix . 'yatoon_bookings';
        // Work in small batches. Future and active appointments are never touched.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $rows = yatoon_db_get_results( $wpdb->prepare(
            "SELECT id, design_attachment_id FROM {$table}
             WHERE end_time < %s AND status IN ('completed','cancelled','canceled','no_show')
               AND customer_email <> '' ORDER BY id ASC LIMIT 100", $cutoff )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( ! $rows ) { return; }
        $privacy_lock = YATOON_Release_Safety::begin_privacy_change();
        if ( is_wp_error( $privacy_lock ) ) { return; }
        foreach ( (array) $rows as $row ) {
            if ( ! empty( $row->design_attachment_id ) ) { wp_delete_attachment( absint( $row->design_attachment_id ), true ); }
            yatoon_db_update( $table, array(
                'customer_name' => __( 'Removed customer', 'yatoon-booking-system' ), 'customer_email' => '', 'customer_phone' => '', 'notes' => '',
                'design_attachment_id' => null, 'design_image_url' => null, 'design_upload_token' => null,
            ), array( 'id' => absint( $row->id ) ), array( '%s','%s','%s','%s','%d','%s','%s' ), array( '%d' ) );
        }
        YATOON_Reliability::unlock( $privacy_lock );
        update_option( 'yatoon_retention_last_run', current_time( 'mysql', true ), false );
    }
}
