<?php
/**
 * Staff app: the signed-in employee's own earnings.
 *
 * @package Yatoon_Booking_System
 * @since 4.13.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait YATOON_Staff_Earnings {

	/** Owner switch on the Staff page; on by default. */
	public static function earnings_enabled() {
		return '1' === (string) get_option( 'yatoon_staff_earnings_enabled', '1' );
	}

	/** Commission is shown only where compensation rules are in use and the owner allows it. */
	private static function earnings_commission_available() {
		global $wpdb;
		if ( '1' !== (string) get_option( 'yatoon_staff_earnings_commission', '1' ) ) {
			return false;
		}
		$table = $wpdb->prefix . 'yatoon_commission_entries';
		return $table === yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/** @return array{0:DateTimeImmutable,1:DateTimeImmutable} */
	private static function earnings_range( $period, DateTimeZone $tz ) {
		$today = new DateTimeImmutable( 'today', $tz );
		switch ( $period ) {
			case 'week':
			case 'last_week':
				$first = (int) get_option( 'start_of_week', 1 );
				$back  = ( (int) $today->format( 'w' ) - $first + 7 ) % 7;
				$start = $today->modify( '-' . $back . ' days' );
				if ( 'last_week' === $period ) {
					$start = $start->modify( '-7 days' );
				}
				return array( $start, $start->modify( '+7 days' ) );
			case 'month':
				$start = $today->modify( 'first day of this month' );
				return array( $start, $start->modify( 'first day of next month' ) );
			case 'last_month':
				$start = $today->modify( 'first day of last month' );
				return array( $start, $start->modify( 'first day of next month' ) );
			default:
				return array( $today, $today->modify( '+1 day' ) );
		}
	}

	private static function earnings_money( $amount ) {
		return class_exists( 'YATOON_Tax' ) ? YATOON_Tax::format_money( $amount ) : number_format_i18n( (float) $amount, 2 );
	}

	/** First name and last initial; staff see their own clients, not full contact details. */
	private static function earnings_client_label( $name ) {
		$parts = preg_split( '/\s+/', trim( (string) $name ) );
		if ( ! $parts || '' === $parts[0] ) {
			return '';
		}
		$label = $parts[0];
		if ( count( $parts ) > 1 ) {
			$last   = end( $parts );
			$label .= ' ' . ( function_exists( 'mb_substr' ) ? mb_substr( $last, 0, 1 ) : substr( $last, 0, 1 ) ) . '.';
		}
		return $label;
	}

	public static function ajax_get_earnings() {
		check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
		$staff_id = self::send_staff_auth_error();
		if ( ! self::earnings_enabled() ) {
			wp_send_json_error( array( 'message' => __( 'Earnings are turned off. Ask the owner to turn them on.', 'yatoon-booking-system' ) ) );
		}
		global $wpdb;
		$periods = array( 'today', 'week', 'last_week', 'month', 'last_month' );
		$period  = sanitize_key( wp_unslash( $_POST['period'] ?? 'today' ) );
		if ( ! in_array( $period, $periods, true ) ) {
			$period = 'today';
		}
		$tz             = yatoon_timezone();
		list( $from, $to ) = self::earnings_range( $period, $tz );
		$now            = new DateTimeImmutable( 'now', $tz );
		$skip           = function_exists( 'yatoon_non_occupying_statuses' ) ? yatoon_non_occupying_statuses() : array( 'cancelled', 'no_show' );
		$marks          = implode( ',', array_fill( 0, count( $skip ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- internal table names; one %s placeholder per fixed status, filled by the merged array.
		$rows           = (array) yatoon_db_get_results( $wpdb->prepare(
			"SELECT b.*, s.name AS service_name
			 FROM {$wpdb->prefix}yatoon_bookings b
			 LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = b.service_id
			 WHERE b.staff_id = %d AND b.start_time >= %s AND b.start_time < %s AND b.status NOT IN ({$marks})
			 ORDER BY b.start_time ASC LIMIT 500",
			array_merge( array( $staff_id, $from->format( 'Y-m-d H:i:s' ), $to->format( 'Y-m-d H:i:s' ) ), $skip )
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$ids = array_map( static function ( $row ) { return (int) $row->id; }, $rows );

		// Tips recorded at checkout or paid online, from the payment ledger.
		$order_tips = array();
		if ( $ids && YATOON_Schema_Verifier::tables_exist( array( 'yatoon_orders', 'yatoon_order_items' ) ) ) {
			$list = implode( ',', $ids );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table names and integer ids.
			foreach ( (array) yatoon_db_get_results( "SELECT COALESCE(i.booking_id, o.primary_booking_id) AS bid, SUM(i.line_total) AS tips FROM {$wpdb->prefix}yatoon_order_items i INNER JOIN {$wpdb->prefix}yatoon_orders o ON o.id = i.order_id WHERE i.item_type = 'tip' AND i.line_total > 0 AND o.status IN ('paid','partial') AND COALESCE(i.booking_id, o.primary_booking_id) IN ({$list}) GROUP BY bid" ) as $tip_row ) {
				$order_tips[ (int) $tip_row->bid ] = (float) $tip_row->tips;
			}
		}

		// Existing commission entries may have been recorded by the separate Pro edition.
		$commission_on = self::earnings_commission_available();
		$entries       = array();
		if ( $commission_on && $rows ) {
			$keys = array();
			foreach ( $rows as $row ) {
				$keys[] = ! empty( $row->group_booking_id ) ? 'group:' . sanitize_key( $row->group_booking_id ) : 'booking:' . (int) $row->id;
			}
			$keys  = array_values( array_unique( $keys ) );
			$kmark = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders generated per key.
			foreach ( (array) yatoon_db_get_results( $wpdb->prepare( "SELECT source_key, service_commission, tip_amount FROM {$wpdb->prefix}yatoon_commission_entries WHERE staff_id = %d AND source_key IN ({$kmark})", array_merge( array( $staff_id ), $keys ) ) ) as $entry ) {
				$entries[ (string) $entry->source_key ] = $entry;
			}
		}

		$paid_statuses = array( 'paid', 'paid_square_pos', 'paid_gift_card', 'deposit_paid', 'waived' );
		$totals        = array( 'count' => 0, 'sales' => 0.0, 'commission' => 0.0, 'tips' => 0.0, 'upcoming_count' => 0, 'upcoming_sales' => 0.0 );
		$out           = array();
		$used_keys     = array();
		$date_format   = get_option( 'date_format' );
		$time_format   = get_option( 'time_format' );
		foreach ( $rows as $row ) {
			$start    = new DateTimeImmutable( $row->start_time, $tz );
			$tip_part = (float) ( $row->tip_amount ?? 0 );
			$tax_part = (float) ( $row->tax_amount ?? 0 );
			$sale     = max( 0, round( (float) $row->total_price - $tip_part - $tax_part, 2 ) );
			$upcoming = $start > $now;
			$key      = ! empty( $row->group_booking_id ) ? 'group:' . sanitize_key( $row->group_booking_id ) : 'booking:' . (int) $row->id;
			$commission = null;
			$entry_tip  = 0.0;
			if ( isset( $entries[ $key ] ) && ! isset( $used_keys[ $key ] ) ) {
				// One entry covers every service this employee did in the visit.
				$commission        = (float) $entries[ $key ]->service_commission;
				$entry_tip         = (float) $entries[ $key ]->tip_amount;
				$used_keys[ $key ] = true;
			}
			// A group visit's tip is split between the team; the entry holds this person's share.
			$tip = ( null !== $commission && 0 === strpos( $key, 'group:' ) ) ? $entry_tip : max( $order_tips[ (int) $row->id ] ?? 0.0, $entry_tip );
			if ( $upcoming ) {
				$totals['upcoming_count']++;
				$totals['upcoming_sales'] += $sale;
			} else {
				$totals['count']++;
				$totals['sales']      += $sale;
				$totals['commission'] += (float) $commission;
				$totals['tips']       += $tip;
			}
			if ( 'completed' === strtolower( (string) $row->status ) ) {
				$state = __( 'Completed', 'yatoon-booking-system' );
			} elseif ( in_array( (string) $row->payment_status, $paid_statuses, true ) ) {
				$state = __( 'Paid', 'yatoon-booking-system' );
			} elseif ( $upcoming ) {
				$state = __( 'Upcoming', 'yatoon-booking-system' );
			} else {
				$state = __( 'Not completed', 'yatoon-booking-system' );
			}
			$out[] = array(
				'id'         => (int) $row->id,
				'when'       => 'today' === $period ? wp_date( $time_format, $start->getTimestamp(), $tz ) : wp_date( $date_format . ' ' . $time_format, $start->getTimestamp(), $tz ),
				'client'     => self::earnings_client_label( $row->customer_name ),
				'service'    => (string) ( $row->service_name ?? '' ),
				'sale'       => self::earnings_money( $sale ),
				'commission' => null === $commission ? '' : self::earnings_money( $commission ),
				'tip'        => $tip > 0 ? self::earnings_money( $tip ) : '',
				'state'      => $state,
				'upcoming'   => $upcoming,
			);
		}

		$earned = $totals['tips'] + ( $commission_on ? $totals['commission'] : 0 );
		wp_send_json_success( array(
			'period'               => $period,
			'range'                => wp_date( $date_format, $from->getTimestamp(), $tz ) . ( 'today' === $period ? '' : ' – ' . wp_date( $date_format, $to->modify( '-1 day' )->getTimestamp(), $tz ) ),
			'commission_available' => $commission_on,
			'totals'               => array(
				'count'          => $totals['count'],
				'sales'          => self::earnings_money( $totals['sales'] ),
				'commission'     => self::earnings_money( $totals['commission'] ),
				'tips'           => self::earnings_money( $totals['tips'] ),
				'earned'         => self::earnings_money( $earned ),
				'upcoming_count' => $totals['upcoming_count'],
				'upcoming_sales' => self::earnings_money( $totals['upcoming_sales'] ),
			),
			'rows'                 => $out,
		) );
	}
}
