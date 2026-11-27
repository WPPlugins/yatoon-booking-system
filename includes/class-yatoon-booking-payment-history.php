<?php
/** Read-only payment amounts for appointments created in any edition. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class YATOON_Booking_Payment_History {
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

    /** Gift card credit (net of returns) used by these bookings. */
    public static function credit_for_bookings( array $booking_ids ) {
        global $wpdb;
        $ids = array_values( array_filter( array_map( 'absint', $booking_ids ) ) );
        if ( ! $ids || ! YATOON_Schema_Verifier::tables_exist( array( 'yatoon_gift_card_transactions' ) ) ) { return 0.0; }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name and integer-cast ids only.
        return max( 0, round( (float) yatoon_db_get_var( "SELECT COALESCE(SUM(CASE WHEN type='redeem' THEN amount WHEN type='restore' THEN -amount ELSE 0 END),0) FROM {$wpdb->prefix}yatoon_gift_card_transactions WHERE booking_id IN (" . implode( ',', $ids ) . ')' ), 2 ) );
    }
}
