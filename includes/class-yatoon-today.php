<?php
/**
 * Extra "Today" signals for the dashboard: open time left today, no-shows
 * that still need a decision, and consent forms not yet signed.
 *
 * Every helper is read-only and cheap (a few indexed queries), returns plain
 * arrays, and degrades to "nothing to show" when a table or a schedule is not
 * available, so the dashboard never breaks because one signal is missing.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YATOON_Today {

	/** Shortest gap worth showing, in minutes. */
	const MIN_GAP = 30;

	public static function init() {
		add_action( 'admin_post_yatoon_send_intake_link', array( __CLASS__, 'handle_send_intake_link' ) );
	}

	/**
	 * Free time left today for each bookable team member with saved hours.
	 *
	 * Staff whose hours come only from Square (no Yatoon schedule) are left
	 * out: their real shifts are not known here, and guessing would show
	 * openings that cannot be booked.
	 *
	 * @return array{rows:array<int,array{staff:string,gaps:array<int,array{start:string,end:string,minutes:int}>}>,minutes:int,known:bool}
	 */
	public static function open_time() {
		$out = array( 'rows' => array(), 'minutes' => 0, 'known' => false );
		if ( ! class_exists( 'YATOON_Business_Hours' ) || ! class_exists( 'YATOON_Schedule_Repository' ) || ! YATOON_Schedule_Repository::is_ready() ) {
			return $out;
		}
		global $wpdb;
		$tz    = yatoon_timezone();
		$now   = new DateTimeImmutable( 'now', $tz );
		$today = $now->format( 'Y-m-d' );
		if ( YATOON_Business_Hours::is_closed_date( $today ) ) {
			$out['known'] = true;
			return $out;
		}
		$staff = yatoon_db_get_results( "SELECT id, name FROM {$wpdb->prefix}yatoon_staff WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC LIMIT 40" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$floor = self::round_up( $now );
		foreach ( (array) $staff as $member ) {
			$segments = YATOON_Business_Hours::get_staff_day_segments( (int) $member->id, $today, $tz );
			if ( null === $segments || is_wp_error( $segments ) ) {
				continue;
			}
			$out['known'] = true;
			$busy = array();
			foreach ( (array) YATOON_Business_Hours::get_booked_slots_public( $today, (int) $member->id, $tz ) as $row ) {
				try {
					$row_tz = ! empty( $row->booking_timezone ) ? new DateTimeZone( $row->booking_timezone ) : $tz;
					$busy[] = array(
						( new DateTimeImmutable( $row->start_time, $row_tz ) )->getTimestamp() - 60 * (int) ( $row->pad_before ?? 0 ),
						( new DateTimeImmutable( $row->end_time, $row_tz ) )->getTimestamp() + 60 * (int) ( $row->pad_after ?? 0 ),
					);
				} catch ( Exception $e ) {
					continue;
				}
			}
			foreach ( YATOON_Business_Hours::get_staff_time_off_blocks( (int) $member->id, $tz ) as $block ) {
				$busy[] = array( $block['start']->getTimestamp(), $block['end']->getTimestamp() );
			}
			$gaps = array();
			foreach ( (array) $segments as $segment ) {
				$from = max( $segment['start']->getTimestamp(), $floor );
				$to   = $segment['end']->getTimestamp();
				foreach ( self::subtract( $from, $to, $busy ) as $gap ) {
					$minutes = (int) floor( ( $gap[1] - $gap[0] ) / 60 );
					if ( $minutes < self::MIN_GAP ) {
						continue;
					}
					$gaps[] = array(
						'start'   => wp_date( get_option( 'time_format', 'g:i A' ), $gap[0], $tz ),
						'end'     => wp_date( get_option( 'time_format', 'g:i A' ), $gap[1], $tz ),
						'minutes' => $minutes,
					);
					$out['minutes'] += $minutes;
				}
			}
			if ( $gaps ) {
				$out['rows'][] = array( 'staff' => (string) $member->name, 'gaps' => $gaps );
			}
		}
		return $out;
	}

	/** Remove busy intervals from [from, to). */
	private static function subtract( $from, $to, array $busy ) {
		if ( $to <= $from ) {
			return array();
		}
		usort( $busy, static function ( $a, $b ) { return $a[0] <=> $b[0]; } );
		$free   = array();
		$cursor = $from;
		foreach ( $busy as $interval ) {
			if ( $interval[1] <= $cursor || $interval[0] >= $to ) {
				continue;
			}
			if ( $interval[0] > $cursor ) {
				$free[] = array( $cursor, min( $interval[0], $to ) );
			}
			$cursor = max( $cursor, $interval[1] );
			if ( $cursor >= $to ) {
				break;
			}
		}
		if ( $cursor < $to ) {
			$free[] = array( $cursor, $to );
		}
		return $free;
	}

	/** Next quarter hour, so a gap never starts in the past. */
	private static function round_up( DateTimeImmutable $now ) {
		$ts = $now->getTimestamp();
		return (int) ( ceil( $ts / 900 ) * 900 );
	}

	/** Whether this salon charges for no-shows (card on file or Square). */
	public static function no_show_fee_configured() {
		$cof = class_exists( 'YATOON_Card_On_File' ) && YATOON_Card_On_File::is_enabled()
			&& 'off' !== sanitize_key( (string) get_option( 'yatoon_cof_noshow_mode', 'off' ) );
		$square = 'square' === get_option( 'yatoon_active_platform', 'local' )
			&& '1' === (string) get_option( 'yatoon_square_no_show_fee_enabled', '0' );
		return $cof || $square;
	}

	/**
	 * No-shows from the last seven days with no fee charged or waived yet.
	 *
	 * @return array<object>
	 */
	public static function no_shows_to_handle( $limit = 6 ) {
		if ( ! self::no_show_fee_configured() ) {
			return array();
		}
		global $wpdb;
		$since = wp_date( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );
		$rows  = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT b.*, s.name AS service_name, st.name AS staff_name
			 FROM {$wpdb->prefix}yatoon_bookings b
			 LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = b.service_id
			 LEFT JOIN {$wpdb->prefix}yatoon_staff st ON st.id = b.staff_id
			 WHERE b.status = 'no_show' AND b.start_time >= %s
			   AND COALESCE(b.payment_status,'') NOT IN ('no_show_fee_charged','no_show_fee_waived','paid','paid_square_pos','waived','paid_gift_card')
			 ORDER BY b.start_time DESC LIMIT %d",
			$since,
			max( 1, (int) $limit ) + 10
		) );
		$charges_table = $wpdb->prefix . 'yatoon_card_charges';
		$has_charges   = (bool) yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $charges_table ) ) );
		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( $has_charges && yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$charges_table} WHERE booking_id = %d LIMIT 1", (int) $row->id ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				continue;
			}
			$out[] = $row;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Today's upcoming visits whose service needs a signed consent form that
	 * the customer has not signed yet.
	 *
	 * @return array<object>
	 */
	public static function unsigned_consents( $limit = 8 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'yatoon_bookings';
		$cols  = array();
		foreach ( (array) yatoon_db_get_col( "SHOW COLUMNS FROM {$table}" ) as $col ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			$cols[ $col ] = true;
		}
		if ( empty( $cols['consent_accepted'] ) ) {
			return array();
		}
		$global = '1' === (string) get_option( 'yatoon_consent_enabled', '0' );
		$svc_cols = array();
		foreach ( (array) yatoon_db_get_col( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_services" ) as $col ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			$svc_cols[ $col ] = true;
		}
		if ( ! $global && empty( $svc_cols['require_consent'] ) ) {
			return array();
		}
		$need = $global ? '1=1' : 's.require_consent = 1';
		$tz   = yatoon_timezone();
		$now  = new DateTimeImmutable( 'now', $tz );
		$rows = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			"SELECT b.*, s.name AS service_name, st.name AS staff_name
			 FROM {$table} b
			 LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = b.service_id
			 LEFT JOIN {$wpdb->prefix}yatoon_staff st ON st.id = b.staff_id
			 WHERE b.start_time >= %s AND b.start_time < %s
			   AND b.status IN ('pending','confirmed','ACCEPTED','arrived')
			   AND COALESCE(b.consent_accepted,0) = 0 AND {$need}
			 ORDER BY b.start_time ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $need is one of two literals.
			$now->modify( '-30 minutes' )->format( 'Y-m-d H:i:s' ),
			$now->format( 'Y-m-d' ) . ' 23:59:59',
			max( 1, (int) $limit )
		) );
		return (array) $rows;
	}

	/** Send the pre-visit form link to a customer from the Today page. */
	public static function handle_send_intake_link() {
		check_admin_referer( 'yatoon_send_intake_link' );
		if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
			wp_die( esc_html__( 'Forbidden', 'yatoon-booking-system' ) );
		}
		global $wpdb;
		$id      = absint( $_POST['booking_id'] ?? 0 );
		$booking = $id ? yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d", $id ) ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$sent    = 0;
		if ( $booking && class_exists( 'YATOON_Intake' ) ) {
			$token = (string) ( $booking->manage_token ?? '' );
			$expired = ! empty( $booking->manage_token_expires ) && '0000-00-00 00:00:00' !== $booking->manage_token_expires && strtotime( $booking->manage_token_expires . ' UTC' ) < time();
			if ( ( strlen( $token ) < 40 || $expired ) && class_exists( 'Yatoon_Manage_Booking' ) && method_exists( 'Yatoon_Manage_Booking', 'create_token' ) ) {
				$token = (string) Yatoon_Manage_Booking::create_token( $id );
			}
			$url = YATOON_Intake::email_url( $token );
			if ( '' !== $url ) {
				$business = get_option( 'yatoon_business_name', get_bloginfo( 'name' ) );
				/* translators: 1: customer first name, 2: business name, 3: form link. */
				$text = sprintf( __( 'Hi %1$s, %2$s here. Before your visit today, please sign our consent form and tell us about any allergies: %3$s', 'yatoon-booking-system' ), explode( ' ', (string) $booking->customer_name, 2 )[0], $business, $url );
				if ( is_email( $booking->customer_email ) ) {
					/* translators: %s: business name. */
					$sent += wp_mail( $booking->customer_email, sprintf( __( 'Before your visit to %s', 'yatoon-booking-system' ), $business ), $text ) ? 1 : 0;
				}
				if ( ! empty( $booking->customer_phone ) && class_exists( 'YATOON_Twilio' ) && YATOON_Twilio::is_enabled() ) {
					$sent += YATOON_Twilio::send( $booking->customer_phone, str_replace( $url, YATOON_Intake::url( $token ), $text ) ) ? 1 : 0;
				}
			}
		}
		$back = wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=yatoon-dashboard' );
		wp_safe_redirect( add_query_arg( 'yatoon_intake_sent', $sent ? '1' : '0', remove_query_arg( 'yatoon_intake_sent', $back ) ) );
		exit;
	}
}
YATOON_Today::init();
