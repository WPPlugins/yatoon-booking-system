<?php
/**
 * Calendar badges: first-visit ("New client") detection and service colours.
 *
 * A booking is a first visit when the same customer (matched by email, or by
 * phone when no email is stored) has no earlier non-cancelled appointment on
 * a previous day. Comparing by day keeps every service of a multi-service
 * first visit marked as new, not only the first service of the day.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YATOON_Client_Badges {

	/** Status values that never count as a visit. */
	const CANCELLED = array( 'cancelled', 'canceled', 'cancelled_by_customer', 'canceled_by_customer', 'cancelled_by_seller', 'canceled_by_seller', 'declined', 'no_show' );

	/**
	 * Map booking id => true when that booking is the customer's first visit.
	 *
	 * @param array $bookings Rows with id, customer_email, customer_phone, start_time (local wall time "Y-m-d H:i:s").
	 * @return array<int,bool>
	 */
	public static function first_visit_map( array $bookings ) {
		global $wpdb;
		$emails = array();
		$phones = array();
		foreach ( $bookings as $booking ) {
			$email = self::email_key( $booking->customer_email ?? '' );
			if ( '' !== $email ) {
				$emails[ $email ] = true;
				continue;
			}
			$phone = trim( (string) ( $booking->customer_phone ?? '' ) );
			if ( '' !== $phone ) {
				$phones[ $phone ] = true;
			}
		}
		if ( ! $emails && ! $phones ) {
			return array();
		}

		$cancelled    = self::CANCELLED;
		$status_marks = implode( ',', array_fill( 0, count( $cancelled ), '%s' ) );
		$first_by_email = array();
		$first_by_phone = array();

		foreach ( array_chunk( array_keys( $emails ), 200 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
			$rows = yatoon_db_get_results( $wpdb->prepare( "SELECT LOWER(customer_email) AS k, MIN(start_time) AS first_start FROM {$wpdb->prefix}yatoon_bookings WHERE LOWER(customer_email) IN ({$marks}) AND LOWER(status) NOT IN ({$status_marks}) GROUP BY LOWER(customer_email)", array_merge( $chunk, $cancelled ) ) );
			foreach ( (array) $rows as $row ) {
				$first_by_email[ (string) $row->k ] = (string) $row->first_start;
			}
		}
		foreach ( array_chunk( array_keys( $phones ), 200 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
			$rows = yatoon_db_get_results( $wpdb->prepare( "SELECT customer_phone AS k, MIN(start_time) AS first_start FROM {$wpdb->prefix}yatoon_bookings WHERE customer_phone IN ({$marks}) AND LOWER(status) NOT IN ({$status_marks}) GROUP BY customer_phone", array_merge( $chunk, $cancelled ) ) );
			foreach ( (array) $rows as $row ) {
				$first_by_phone[ (string) $row->k ] = (string) $row->first_start;
			}
		}

		$map = array();
		foreach ( $bookings as $booking ) {
			$email = self::email_key( $booking->customer_email ?? '' );
			$first = '' !== $email
				? ( $first_by_email[ $email ] ?? '' )
				: ( $first_by_phone[ trim( (string) ( $booking->customer_phone ?? '' ) ) ] ?? '' );
			$day   = substr( (string) ( $booking->_stored_start_time ?? $booking->start_time ?? '' ), 0, 10 );
			$map[ (int) $booking->id ] = '' !== $first && '' !== $day && substr( $first, 0, 10 ) >= $day;
		}
		return $map;
	}

	/** Sanitized #rrggbb calendar colour, or '' for none. */
	public static function color( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		return preg_match( '/^#[0-9a-fA-F]{6}$/', $value ) ? strtolower( $value ) : '';
	}

	private static function email_key( $email ) {
		$email = strtolower( trim( (string) $email ) );
		return is_email( $email ) ? $email : '';
	}
}
