<?php
if (!defined('ABSPATH')) {
    exit;
}

/** Manage existing recurring bookings retained from Pro. */
class YATOON_Recurring {

    public function __construct() {
        // AJAX: set up recurring series from success page

        // AJAX: cancel series
        add_action('wp_ajax_yatoon_cancel_recurring_series',        array($this, 'ajax_cancel_series'));
        add_action('wp_ajax_nopriv_yatoon_cancel_recurring_series', array($this, 'ajax_cancel_series'));

        // Hook: when a booking is cancelled, check if it's part of a series
        add_action('yatoon_booking_cancelled', array($this, 'handle_booking_cancelled'), 10, 1);
    }

    // -------------------------------------------------------------------------
    // AJAX: Cancel entire series
    // -------------------------------------------------------------------------

    public function ajax_cancel_series() {
        check_ajax_referer('yatoon_frontend_nonce', 'nonce');
        if (function_exists('yatoon_public_rate_limit')) {
            yatoon_public_rate_limit('recurring_cancel', 5, 10);
        }

        $series_id    = sanitize_text_field(wp_unslash($_POST['series_id'] ?? ''));
        $manage_token = sanitize_text_field(wp_unslash($_POST['manage_token'] ?? ''));

        if (!$series_id || !$manage_token) {
            wp_send_json_error(array('message' => __( 'Missing parameters.', 'yatoon-booking-system' )));
        }

        global $wpdb;
        $bookings_table  = $wpdb->prefix . 'yatoon_bookings';
        $recurring_table = $wpdb->prefix . 'yatoon_recurring';

        // Verify the token belongs to a booking in this series
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $valid = yatoon_db_get_var($wpdb->prepare(
            "SELECT r.id FROM $recurring_table r
             JOIN $bookings_table b ON b.id = r.booking_id
             WHERE r.series_id = %s
               AND b.manage_token = %s
               AND (b.manage_token_expires IS NULL OR b.manage_token_expires = '0000-00-00 00:00:00' OR b.manage_token_expires >= %s)
             LIMIT 1",
            $series_id, $manage_token, gmdate( 'Y-m-d H:i:s' )
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        if (!$valid) {
            wp_send_json_error(array('message' => __( 'Invalid series or token.', 'yatoon-booking-system' )));
        }

        // Get all future booking IDs in series
        $now    = current_time('mysql');
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $future = yatoon_db_get_col($wpdb->prepare(
            "SELECT r.booking_id FROM $recurring_table r
             JOIN $bookings_table b ON b.id = r.booking_id
             WHERE r.series_id = %s AND r.status = 'active' AND b.start_time > %s",
            $series_id, $now
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        foreach ($future as $bid) {
            yatoon_db_update($bookings_table,
                array('status' => 'CANCELLED_BY_CUSTOMER'),
                array('id' => absint($bid))
            );
            yatoon_db_update($recurring_table,
                array('status' => 'cancelled', 'cancelled_at' => $now),
                array('booking_id' => absint($bid))
            );
        }

        wp_send_json_success(array(
            'cancelled' => count($future),
            /* translators: %d: number of appointments cancelled. */
            'message'   => sprintf( _n( '%d future appointment cancelled.', '%d future appointments cancelled.', count( $future ), 'yatoon-booking-system' ), count( $future ) ),
        ));
    }

    // -------------------------------------------------------------------------
    // Hook: booking cancelled - mark recurring entry
    // -------------------------------------------------------------------------

    public function handle_booking_cancelled( $booking_id ) {
        global $wpdb;
        $booking_id = is_object( $booking_id ) ? absint( $booking_id->id ?? 0 ) : absint( $booking_id );
        yatoon_db_update(
            $wpdb->prefix . 'yatoon_recurring',
            array('status' => 'cancelled', 'cancelled_at' => current_time('mysql')),
            array('booking_id' => absint($booking_id))
        );
    }
}
