<?php
/**
 * Daily close: the end-of-day money summary for the front desk.
 *
 * Counts what was actually collected on a day (cash basis, by payment
 * method), what was sold onto prepaid balances, tips and sales per team
 * member, and which of the day's visits are still unpaid. The person closing
 * enters the opening float, cash paid out and the cash they counted; Yatoon
 * shows the expected cash and whether the drawer is over or short, and keeps
 * the close for later.
 *
 * Money recorded in Yatoon is always counted. With Square connected (Pro),
 * payments taken on the Square terminal or POS are read from Square and
 * shown alongside, and Square cash goes into the expected drawer. Vagaro
 * terminal payments stay in Vagaro.
 *
 * @package Yatoon_Booking_System
 * @since 4.13.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class YATOON_Daily_Close {

	const SCHEMA        = '4.13.0-dc1';
	const SCHEMA_OPTION = 'yatoon_daily_close_schema';
	const FLOAT_OPTION  = 'yatoon_daily_close_float';
	const DRAFT_PREFIX  = 'yatoon_daily_close_draft_';
	const UNPAID_PAGE   = 100;
	const PAGE          = 'yatoon-daily-close';
	const NONCE         = 'yatoon_daily_close';
	const CAPABILITY    = 'yatoon_manage_commerce';

	/** Refund statuses that mean the money really went back. */
	const REFUND_DONE = array( '', 'succeeded', 'completed', 'approved', 'recorded' );

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 27 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_yatoon_daily_close_save', array( __CLASS__, 'handle_save' ) );
	}

	/* ------------------------------------------------------------------
	 * Schema
	 * ------------------------------------------------------------------ */

	public static function install() {
		if ( self::SCHEMA === get_option( self::SCHEMA_OPTION, '' ) ) {
			return true;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$wpdb->prefix}yatoon_day_closes (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			close_date date NOT NULL,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			opening_float decimal(12,2) NOT NULL DEFAULT 0.00,
			paid_out decimal(12,2) NOT NULL DEFAULT 0.00,
			expected_cash decimal(12,2) NOT NULL DEFAULT 0.00,
			counted_cash decimal(12,2) NOT NULL DEFAULT 0.00,
			difference decimal(12,2) NOT NULL DEFAULT 0.00,
			net_collected decimal(12,2) NOT NULL DEFAULT 0.00,
			note text NULL,
			snapshot longtext NULL,
			closed_by bigint(20) unsigned NOT NULL DEFAULT 0,
			closed_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY day_location (close_date,location_id)
		) {$charset};" );
		$ok = class_exists( 'YATOON_Schema_Verifier' ) ? YATOON_Schema_Verifier::tables_exist( array( 'yatoon_day_closes' ) ) : true;
		if ( $ok ) {
			update_option( self::SCHEMA_OPTION, self::SCHEMA, false );
		}
		return $ok;
	}

	/* ------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	private static function tz() {
		return function_exists( 'yatoon_timezone' ) ? yatoon_timezone() : wp_timezone();
	}

	/** Today in the salon's time zone. */
	public static function today() {
		return ( new DateTimeImmutable( 'now', self::tz() ) )->format( 'Y-m-d' );
	}

	/** A valid Y-m-d that is not in the future, or today. */
	public static function clean_date( $date ) {
		$date = is_string( $date ) ? trim( $date ) : '';
		$dt   = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, self::tz() );
		if ( ! $dt || $dt->format( 'Y-m-d' ) !== $date || $date > self::today() ) {
			return self::today();
		}
		return $date;
	}

	private static function shift( $date, $days ) {
		return ( new DateTimeImmutable( $date, self::tz() ) )->modify( ( $days >= 0 ? '+' : '' ) . (int) $days . ' day' )->format( 'Y-m-d' );
	}

	/**
	 * The same moment as WordPress local time. Payments are stamped with
	 * current_time( 'mysql' ), which follows the WordPress time zone; it can
	 * differ from the salon (location or Square) time zone used by bookings.
	 */
	private static function to_wp_time( $salon_mysql ) {
		$moment = new DateTimeImmutable( $salon_mysql, self::tz() );
		return $moment->setTimezone( wp_timezone() )->format( 'Y-m-d H:i:s' );
	}

	private static function table_ready( $tables ) {
		return class_exists( 'YATOON_Schema_Verifier' ) && YATOON_Schema_Verifier::tables_exist( (array) $tables );
	}

	private static function has_column( $table, $column ) {
		global $wpdb;
		return in_array( $column, (array) $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- internal table name.
	}

	/**
	 * The ledger stores database-local DATETIME values via CURRENT_TIMESTAMP.
	 * Convert each historical instant in the database session's time zone,
	 * including SYSTEM and named time zones that observe daylight saving.
	 */
	private static function ledger_day_bounds( $start, $end ) {
		global $wpdb;
		return yatoon_db_get_row( $wpdb->prepare(
			'SELECT FROM_UNIXTIME(%d) AS day_start, FROM_UNIXTIME(%d) AS day_end',
			( new DateTimeImmutable( $start, self::tz() ) )->getTimestamp(),
			( new DateTimeImmutable( $end, self::tz() ) )->getTimestamp()
		) );
	}

	public static function money( $amount ) {
		if ( function_exists( 'yatoon_money' ) ) {
			return yatoon_money( round( (float) $amount, 2 ) );
		}
		return number_format_i18n( (float) $amount, 2 );
	}

	/** Translated label for a payment bucket. */
	public static function bucket_label( $bucket ) {
		$labels = array(
			'cash'          => __( 'Cash', 'yatoon-booking-system' ),
			'card'          => __( 'Card', 'yatoon-booking-system' ),
			'online_stripe' => __( 'Online – Stripe', 'yatoon-booking-system' ),
			'online_square' => __( 'Online – Square', 'yatoon-booking-system' ),
			'online_paypal' => __( 'Online – PayPal', 'yatoon-booking-system' ),
			'other'         => __( 'Other', 'yatoon-booking-system' ),
			'gift_card'     => __( 'Gift card', 'yatoon-booking-system' ),
			'prepaid'       => __( 'Prepaid balance', 'yatoon-booking-system' ),
		);
		return $labels[ $bucket ] ?? $labels['other'];
	}

	/** Group a ledger row into the bucket the drawer cares about. */
	public static function bucket( $method, $provider ) {
		$method   = sanitize_key( (string) $method );
		$provider = sanitize_key( (string) $provider );
		if ( in_array( $provider, array( 'stripe', 'square', 'paypal' ), true ) ) {
			return 'online_' . $provider;
		}
		if ( 'gift_card' === $provider || 'gift_card' === $method ) {
			return 'gift_card';
		}
		if ( 'prepaid' === $method ) {
			return 'prepaid';
		}
		if ( in_array( $method, array( 'cash', 'card' ), true ) ) {
			return $method;
		}
		return 'other';
	}

	/** Balances already paid for: using them is not new money. */
	public static function is_balance_bucket( $bucket ) {
		return in_array( $bucket, array( 'gift_card', 'prepaid' ), true );
	}

	/* ------------------------------------------------------------------
	 * Data
	 * ------------------------------------------------------------------ */

	/**
	 * Everything the close screen shows for one day.
	 *
	 * @param string $date Y-m-d in the salon's time zone.
	 * @return array
	 */
	public static function collect( $date, $unpaid_page = 1, $refresh_external = false ) {
		global $wpdb;
		$date  = self::clean_date( $date );
		$start    = $date . ' 00:00:00';
		$end      = self::shift( $date, 1 ) . ' 00:00:00';
		$wp_start = self::to_wp_time( $start );
		$wp_end   = self::to_wp_time( $end );
		$data     = array(
			'date'           => $date,
			'methods'        => array(),
			'collected'      => 0.0,
			'refunded'       => 0.0,
			'net_new_money'  => 0.0,
			'balance_used'   => 0.0,
			'cash_net'       => 0.0,
			'prepaid'        => array( 'available' => false, 'sales' => array(), 'paid' => 0.0, 'bonus' => 0.0, 'count' => 0, 'cash' => 0.0, 'refunds' => 0.0, 'refund_count' => 0 ),
			'gift_issued'    => array( 'count' => 0, 'amount' => 0.0 ),
			'visits'         => array( 'booked' => 0, 'completed' => 0, 'no_show' => 0, 'cancelled' => 0, 'sales' => 0.0 ),
			'tips'           => 0.0,
			'staff'          => array(),
			'walkins'        => 0,
			'commission'     => 0.0,
			'commission_on'  => false,
			'unpaid'         => array(),
			'unpaid_total'   => 0.0,
			'unpaid_count'   => 0,
			'unpaid_page'    => 1,
			'ledger'         => false,
			'ledger_time_error' => false,
			'external'       => null,
		);

		// 1. Money recorded on this day, by method (cash basis).
		if ( self::table_ready( array( 'yatoon_payments', 'yatoon_orders' ) ) ) {
			$data['ledger'] = true;
			$done           = "'" . implode( "','", array_map( 'esc_sql', self::REFUND_DONE ) ) . "'";
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table names and a fixed status list.
			$rows = (array) yatoon_db_get_results( $wpdb->prepare(
				"SELECT method, provider, payment_type, COUNT(*) AS n, COALESCE(SUM(amount),0) AS total
				 FROM {$wpdb->prefix}yatoon_payments
				 WHERE created_at >= %s AND created_at < %s
				   AND ( ( payment_type = 'payment' AND COALESCE(provider_status,'') NOT IN ('failed','canceled','cancelled','rejected','pending') )
				      OR ( payment_type = 'refund' AND COALESCE(provider_status,'') IN ({$done}) ) )
				 GROUP BY method, provider, payment_type",
				$wp_start,
				$wp_end
			) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$order = array( 'cash', 'card', 'online_stripe', 'online_square', 'online_paypal', 'other', 'gift_card', 'prepaid' );
			$methods = array();
			foreach ( $rows as $row ) {
				$bucket = self::bucket( $row->method, $row->provider );
				if ( ! isset( $methods[ $bucket ] ) ) {
					$methods[ $bucket ] = array( 'bucket' => $bucket, 'count' => 0, 'collected' => 0.0, 'refunded' => 0.0, 'net' => 0.0, 'balance' => self::is_balance_bucket( $bucket ) );
				}
				if ( 'refund' === $row->payment_type ) {
					$methods[ $bucket ]['refunded'] += abs( (float) $row->total );
				} else {
					$methods[ $bucket ]['collected'] += (float) $row->total;
					$methods[ $bucket ]['count']     += (int) $row->n;
				}
			}
			uksort( $methods, static function ( $a, $b ) use ( $order ) {
				return array_search( $a, $order, true ) <=> array_search( $b, $order, true );
			} );
			foreach ( $methods as $bucket => &$method ) {
				$method['collected'] = round( $method['collected'], 2 );
				$method['refunded']  = round( $method['refunded'], 2 );
				$method['net']       = round( $method['collected'] - $method['refunded'], 2 );
				if ( $method['balance'] ) {
					$data['balance_used'] += $method['net'];
				} else {
					$data['collected']     += $method['collected'];
					$data['refunded']      += $method['refunded'];
					$data['net_new_money'] += $method['net'];
				}
				if ( 'cash' === $bucket ) {
					$data['cash_net'] = $method['net'];
				}
			}
			unset( $method );
			$data['methods'] = array_values( $methods );
		}

		// 2. Prepaid balances sold, topped up and refunded today.
		$cards  = $wpdb->prefix . 'yatoon_gift_cards';
		$ledger = $wpdb->prefix . 'yatoon_gift_card_transactions';
		$has_gift_ledger = self::table_ready( array( 'yatoon_gift_cards', 'yatoon_gift_card_transactions' ) );
		$bounds          = $has_gift_ledger ? self::ledger_day_bounds( $start, $end ) : null;
		$data['ledger_time_error'] = $has_gift_ledger && ( empty( $bounds->day_start ) || empty( $bounds->day_end ) );
		if ( $has_gift_ledger && ! $data['ledger_time_error'] ) {
			$db_start = $bounds->day_start;
			$db_end   = $bounds->day_end;
			$prepaid  = self::has_column( $cards, 'card_type' ) && self::has_column( $ledger, 'principal_amount' );
			if ( $prepaid ) {
				// Keep historical Pro receipts visible after a downgrade.
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table names only.
				$sales = (array) yatoon_db_get_results( $wpdb->prepare(
					"SELECT t.method, COUNT(*) AS n, COALESCE(SUM(t.principal_amount),0) AS paid, COALESCE(SUM(t.amount - t.principal_amount),0) AS bonus
					 FROM {$ledger} t INNER JOIN {$cards} c ON c.id = t.gift_card_id
					 WHERE c.card_type = 'prepaid' AND t.type IN ('issue','topup') AND t.created_at >= %s AND t.created_at < %s
					 GROUP BY t.method",
					$db_start,
					$db_end
				) );
				$refund = yatoon_db_get_row( $wpdb->prepare(
					"SELECT COUNT(*) AS n, COALESCE(SUM(-t.principal_amount),0) AS paid
					 FROM {$ledger} t INNER JOIN {$cards} c ON c.id = t.gift_card_id
					 WHERE c.card_type = 'prepaid' AND t.type = 'refund' AND t.created_at >= %s AND t.created_at < %s",
					$db_start,
					$db_end
				) );
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( $sales as $sale ) {
					$method = sanitize_key( (string) $sale->method );
					$method = in_array( $method, array( 'cash', 'card' ), true ) ? $method : 'other';
					if ( ! isset( $data['prepaid']['sales'][ $method ] ) ) {
						$data['prepaid']['sales'][ $method ] = array( 'bucket' => $method, 'count' => 0, 'paid' => 0.0, 'bonus' => 0.0 );
					}
					$data['prepaid']['sales'][ $method ]['count'] += (int) $sale->n;
					$data['prepaid']['sales'][ $method ]['paid']  += round( (float) $sale->paid, 2 );
					$data['prepaid']['sales'][ $method ]['bonus'] += round( (float) $sale->bonus, 2 );
					$data['prepaid']['paid']  += (float) $sale->paid;
					$data['prepaid']['bonus'] += (float) $sale->bonus;
					$data['prepaid']['count'] += (int) $sale->n;
					if ( 'cash' === $method ) {
						$data['prepaid']['cash'] += (float) $sale->paid;
					}
				}
				$rank = array( 'cash' => 0, 'card' => 1, 'other' => 2 );
				uksort( $data['prepaid']['sales'], static function ( $a, $b ) use ( $rank ) {
					return $rank[ $a ] <=> $rank[ $b ];
				} );
				$data['prepaid']['sales']        = array_values( $data['prepaid']['sales'] );
				$data['prepaid']['refunds']      = round( (float) ( $refund->paid ?? 0 ), 2 );
				$data['prepaid']['refund_count'] = (int) ( $refund->n ?? 0 );
				$data['prepaid']['available']    = $data['prepaid']['available'] || $data['prepaid']['count'] > 0 || $data['prepaid']['refund_count'] > 0;
				$data['net_new_money']          += $data['prepaid']['paid'] - $data['prepaid']['refunds'];
			}
			$plain = $prepaid ? "AND COALESCE(c.card_type,'') <> 'prepaid'" : '';
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table names and a fixed fragment.
			$issued = yatoon_db_get_row( $wpdb->prepare(
				"SELECT COUNT(*) AS n, COALESCE(SUM(t.amount),0) AS amount
				 FROM {$ledger} t INNER JOIN {$cards} c ON c.id = t.gift_card_id
				 WHERE t.type = 'issue' {$plain} AND t.created_at >= %s AND t.created_at < %s",
				$db_start,
				$db_end
			) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$data['gift_issued'] = array( 'count' => (int) ( $issued->n ?? 0 ), 'amount' => round( (float) ( $issued->amount ?? 0 ), 2 ) );
		}

		// 3. The day's visits, sales and tips per team member.
		$bookings = $wpdb->prefix . 'yatoon_bookings';
		$staff    = $wpdb->prefix . 'yatoon_staff';
		$cancel   = "LOWER(b.status) IN ('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','declined')";
		$no_show  = "LOWER(b.status) = 'no_show'";
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table names and fixed status expressions.
		$visit = yatoon_db_get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS booked,
			        COALESCE(SUM(CASE WHEN LOWER(b.status) = 'completed' THEN 1 ELSE 0 END),0) AS completed,
			        COALESCE(SUM(CASE WHEN {$no_show} THEN 1 ELSE 0 END),0) AS no_show,
			        COALESCE(SUM(CASE WHEN {$cancel} THEN 1 ELSE 0 END),0) AS cancelled,
			        COALESCE(SUM(CASE WHEN NOT ({$cancel}) AND NOT ({$no_show}) THEN b.total_price ELSE 0 END),0) AS sales
			 FROM {$bookings} b WHERE b.start_time >= %s AND b.start_time < %s",
			$start,
			$end
		) );
		$staff_rows = (array) yatoon_db_get_results( $wpdb->prepare(
			"SELECT b.staff_id, COALESCE(st.name,'') AS name, COUNT(*) AS visits, COALESCE(SUM(b.total_price),0) AS sales
			 FROM {$bookings} b LEFT JOIN {$staff} st ON st.id = b.staff_id
			 WHERE b.start_time >= %s AND b.start_time < %s AND NOT ({$cancel}) AND NOT ({$no_show})
			 GROUP BY b.staff_id, st.name",
			$start,
			$end
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$data['visits'] = array(
			'booked'    => (int) ( $visit->booked ?? 0 ),
			'completed' => (int) ( $visit->completed ?? 0 ),
			'no_show'   => (int) ( $visit->no_show ?? 0 ),
			'cancelled' => (int) ( $visit->cancelled ?? 0 ),
			'sales'     => round( (float) ( $visit->sales ?? 0 ), 2 ),
		);
		$people = array();
		foreach ( $staff_rows as $row ) {
			$key = (int) $row->staff_id;
			$people[ $key ] = array( 'name' => (string) $row->name, 'visits' => (int) $row->visits, 'sales' => round( (float) $row->sales, 2 ), 'tips' => 0.0, 'walkins' => 0 );
		}
		if ( self::table_ready( array( 'yatoon_orders', 'yatoon_order_items' ) ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table names.
			$tips = (array) yatoon_db_get_results( $wpdb->prepare(
				"SELECT b.staff_id, COALESCE(st.name,'') AS name, COALESCE(SUM(i.line_total),0) AS tips
				 FROM {$wpdb->prefix}yatoon_order_items i
				 INNER JOIN {$wpdb->prefix}yatoon_orders o ON o.id = i.order_id
				 INNER JOIN {$bookings} b ON b.id = COALESCE(i.booking_id, o.primary_booking_id)
				 LEFT JOIN {$staff} st ON st.id = b.staff_id
				 WHERE i.item_type = 'tip' AND i.line_total > 0 AND o.status IN ('paid','partial')
				   AND b.start_time >= %s AND b.start_time < %s
				 GROUP BY b.staff_id, st.name",
				$start,
				$end
			) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $tips as $row ) {
				$key = (int) $row->staff_id;
				if ( ! isset( $people[ $key ] ) ) {
					$people[ $key ] = array( 'name' => (string) $row->name, 'visits' => 0, 'sales' => 0.0, 'tips' => 0.0, 'walkins' => 0 );
				}
				$people[ $key ]['tips'] = round( (float) $row->tips, 2 );
				$data['tips']          += (float) $row->tips;
			}
		}
		if ( self::table_ready( array( 'yatoon_walkins' ) ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table names.
			$walkins = (array) yatoon_db_get_results( $wpdb->prepare(
				"SELECT w.staff_id, COALESCE(st.name,'') AS name, COUNT(*) AS n
				 FROM {$wpdb->prefix}yatoon_walkins w LEFT JOIN {$staff} st ON st.id = w.staff_id
				 WHERE w.work_date = %s AND w.status = 'done' GROUP BY w.staff_id, st.name",
				$date
			) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			foreach ( $walkins as $row ) {
				$key = (int) $row->staff_id;
				if ( ! isset( $people[ $key ] ) ) {
					$people[ $key ] = array( 'name' => (string) $row->name, 'visits' => 0, 'sales' => 0.0, 'tips' => 0.0, 'walkins' => 0 );
				}
				$people[ $key ]['walkins'] = (int) $row->n;
				$data['walkins']          += (int) $row->n;
			}
		}
		// Commission (Pro), calculated when an appointment is marked completed.
		if ( function_exists( 'yatoon_is_pro' ) && yatoon_is_pro() && self::table_ready( array( 'yatoon_commission_entries' ) ) ) {
			$data['commission_on'] = true;
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name and fixed status expressions.
			$sources = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT b.id, b.group_booking_id FROM {$bookings} b WHERE b.start_time >= %s AND b.start_time < %s AND NOT ({$cancel}) AND NOT ({$no_show})", $start, $end ) );
			$keys    = array();
			foreach ( $sources as $source ) {
				$keys[] = ! empty( $source->group_booking_id ) ? 'group:' . sanitize_key( $source->group_booking_id ) : 'booking:' . (int) $source->id;
			}
			$keys = array_values( array_unique( $keys ) );
			foreach ( array_chunk( $keys, 500 ) as $chunk ) {
				$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one %s placeholder per key, filled by $chunk.
				$entries = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT e.staff_id, COALESCE(st.name,'') AS name, COALESCE(SUM(e.service_commission),0) AS commission FROM {$wpdb->prefix}yatoon_commission_entries e LEFT JOIN {$staff} st ON st.id = e.staff_id WHERE e.source_key IN ({$marks}) GROUP BY e.staff_id, st.name", $chunk ) );
				foreach ( $entries as $row ) {
					$key = (int) $row->staff_id;
					if ( ! isset( $people[ $key ] ) ) {
						$people[ $key ] = array( 'name' => (string) $row->name, 'visits' => 0, 'sales' => 0.0, 'tips' => 0.0, 'walkins' => 0 );
					}
					$people[ $key ]['commission'] = round( ( $people[ $key ]['commission'] ?? 0 ) + (float) $row->commission, 2 );
					$data['commission']          += (float) $row->commission;
				}
			}
		}
		foreach ( $people as $key => &$person ) {
			$person['commission'] = (float) ( $person['commission'] ?? 0 );
			if ( '' === $person['name'] ) {
				$person['name'] = $key ? sprintf( '#%d', $key ) : __( 'Unassigned', 'yatoon-booking-system' );
			}
		}
		unset( $person );
		uasort( $people, static function ( $a, $b ) {
			return $b['sales'] <=> $a['sales'] ?: strcasecmp( $a['name'], $b['name'] );
		} );
		$data['staff'] = array_values( $people );

		// 4. Totals include every visit; only the displayed rows are paged.
		$until = $date === self::today() ? ( new DateTimeImmutable( 'now', self::tz() ) )->format( 'Y-m-d H:i:s' ) : $end;
		$data = array_replace( $data, self::unpaid_visits( $start, $until, $cancel, $no_show, $unpaid_page ) );

		// 5. Money taken outside Yatoon (Square terminal and POS, Pro).
		$external = apply_filters( 'yatoon_daily_close_external', null, $date, self::tz(), $refresh_external );
		if ( is_array( $external ) && isset( $external['rows'] ) ) {
			$data['external'] = $external;
			if ( ! empty( $external['ok'] ) ) {
				$data['net_new_money'] += (float) $external['net'];
			}
		}

		foreach ( array( 'collected', 'refunded', 'net_new_money', 'balance_used', 'cash_net', 'tips', 'commission', 'unpaid_total' ) as $key ) {
			$data[ $key ] = round( (float) $data[ $key ], 2 );
		}
		foreach ( array( 'paid', 'bonus', 'cash' ) as $key ) {
			$data['prepaid'][ $key ] = round( (float) $data['prepaid'][ $key ], 2 );
		}
		return $data;
	}

	/** Cash that should be in the drawer before paid-outs and the float. */
	/**
	 * An open order supplies the authoritative balance, once per order.
	 * Bookings without an order retain their legacy payment status and credits.
	 */
	private static function unpaid_visits( $start, $until, $cancel, $no_show, $page ) {
		global $wpdb;
		$bookings = $wpdb->prefix . 'yatoon_bookings';
		$orders   = $wpdb->prefix . 'yatoon_orders';
		$items    = $wpdb->prefix . 'yatoon_order_items';
		$has_orders = self::table_ready( array( 'yatoon_orders', 'yatoon_order_items' ) );
		$gift = self::has_column( $bookings, 'gift_card_amount' ) ? 'COALESCE(b.gift_card_amount,0)' : '0';
		$legacy_due = "CASE WHEN b.payment_status IN ('paid','paid_square_pos','paid_gift_card','waived','refunded','partially_refunded') THEN 0
			ELSE GREATEST(0, COALESCE(b.total_price,0) - {$gift}
				- CASE WHEN COALESCE(b.deposit_paid,0) = 1 OR b.payment_status = 'deposit_paid' THEN COALESCE(b.deposit_amount,0) ELSE 0 END) END";
		$order_id = $has_orders ? 'o.id' : 'NULL';
		$due = $has_orders ? "CASE WHEN o.id IS NULL THEN {$legacy_due} WHEN o.status IN ('open','partial') THEN o.balance_due ELSE 0 END" : $legacy_due;
		$order_join = $has_orders ? "LEFT JOIN {$orders} o ON o.id = COALESCE(
			(SELECT MIN(i.order_id) FROM {$items} i WHERE i.booking_id = b.id AND i.item_type <> 'tip'),
			(SELECT MIN(p.id) FROM {$orders} p WHERE p.primary_booking_id = b.id)
		)" : '';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- fixed fragments and internal table names.
		$eligible = $wpdb->prepare(
			"SELECT b.id, b.start_time, {$order_id} AS order_id, {$due} AS due
			 FROM {$bookings} b {$order_join}
			 WHERE b.start_time >= %s AND b.start_time < %s AND NOT ({$cancel}) AND NOT ({$no_show})",
			$start, $until
		);
		$grouped = "SELECT MIN(id) AS id, MIN(start_time) AS start_time, MAX(due) AS due
			FROM ({$eligible}) eligible WHERE due > 0
			GROUP BY order_id, CASE WHEN order_id IS NULL THEN id ELSE 0 END";
		$totals = yatoon_db_get_row( "SELECT COUNT(*) AS visits, COALESCE(SUM(due),0) AS total FROM ({$grouped}) visits" );
		$count  = (int) ( $totals->visits ?? 0 );
		$page   = min( max( 1, absint( $page ) ), max( 1, (int) ceil( $count / self::UNPAID_PAGE ) ) );
		$rows   = array();
		if ( $count ) {
			$staff = $wpdb->prefix . 'yatoon_staff';
			$services = $wpdb->prefix . 'yatoon_services';
			$limit = $wpdb->prepare( 'LIMIT %d OFFSET %d', self::UNPAID_PAGE, ( $page - 1 ) * self::UNPAID_PAGE );
			$rows = (array) yatoon_db_get_results(
				"SELECT v.id, v.start_time AS time, b.customer_name AS customer,
				        COALESCE(st.name,'') AS staff, COALESCE(s.name,'') AS service, v.due
				 FROM ({$grouped}) v
				 INNER JOIN {$bookings} b ON b.id = v.id
				 LEFT JOIN {$staff} st ON st.id = b.staff_id
				 LEFT JOIN {$services} s ON s.id = b.service_id
				 ORDER BY v.start_time ASC, v.id ASC {$limit}",
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		return array(
			'unpaid'       => $rows,
			'unpaid_total' => round( (float) ( $totals->total ?? 0 ), 2 ),
			'unpaid_count' => $count,
			'unpaid_page'  => $page,
		);
	}

	public static function cash_in( array $data ) {
		return round( (float) $data['cash_net'] + (float) $data['prepaid']['cash'] + self::external_cash( $data ), 2 );
	}

	/** Cash rung up on the Square terminal or POS: it is in the same drawer. */
	public static function external_cash( array $data ) {
		return ! empty( $data['external']['ok'] ) ? (float) $data['external']['cash_net'] : 0.0;
	}

	public static function expected_cash( array $data, $float, $paid_out ) {
		return round( (float) $float + self::cash_in( $data ) - (float) $paid_out, 2 );
	}

	/**
	 * Over / short label, CSS state and signed amount for the difference row.
	 *
	 * @return array{0:string,1:string,2:string}
	 */
	public static function difference_parts( $difference ) {
		$difference = round( (float) $difference, 2 );
		if ( abs( $difference ) < 0.005 ) {
			return array( _x( 'Balanced', 'cash drawer matches', 'yatoon-booking-system' ), 'is-even', self::money( 0 ) );
		}
		if ( $difference > 0 ) {
			return array( _x( 'Over', 'cash drawer has more than expected', 'yatoon-booking-system' ), 'is-over', '+' . self::money( $difference ) );
		}
		return array( _x( 'Short', 'cash drawer has less than expected', 'yatoon-booking-system' ), 'is-short', '−' . self::money( abs( $difference ) ) );
	}

	public static function saved_close( $date ) {
		global $wpdb;
		if ( ! self::table_ready( array( 'yatoon_day_closes' ) ) ) {
			return null;
		}
		return yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_day_closes WHERE close_date = %s AND location_id = 0", $date ) );
	}

	/* ------------------------------------------------------------------
	 * Saving a close
	 * ------------------------------------------------------------------ */

	private static function amount( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_save().
		$raw = isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		$raw = preg_replace( '/[^0-9.\-]/', '', str_replace( ',', '.', $raw ) );
		return round( max( 0, min( 9999999, (float) $raw ) ), 2 );
	}

	private static function snapshot( array $data ) {
		return array(
			'methods'       => $data['methods'],
			'net_new_money' => $data['net_new_money'],
			'cash_in'       => self::cash_in( $data ),
			'prepaid'       => $data['prepaid'],
			'tips'          => $data['tips'],
			'unpaid_total'  => $data['unpaid_total'],
			'external'      => empty( $data['external']['ok'] ) ? null : array(
				'provider' => $data['external']['provider'],
				'rows'     => $data['external']['rows'],
				'net'      => $data['external']['net'],
				'tips'     => $data['external']['tips'],
				'cash_net' => $data['external']['cash_net'],
			),
		);
	}

	private static function review_signature( array $data ) {
		return hash( 'sha256', wp_json_encode( self::snapshot( $data ) ) );
	}

	private static function reconcile_pending( array $data ) {
		return null !== $data['external'] && empty( $data['external']['ok'] );
	}

	public static function handle_save() {
		if ( ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to close the day.', 'yatoon-booking-system' ) );
		}
		check_admin_referer( self::NONCE );
		global $wpdb;
		$date = self::clean_date( isset( $_POST['close_date'] ) ? sanitize_text_field( wp_unslash( $_POST['close_date'] ) ) : '' );
		$back = add_query_arg( array( 'page' => self::PAGE, 'date' => $date ), admin_url( 'admin.php' ) );
		if ( ! self::install() ) {
			wp_safe_redirect( add_query_arg( 'ydc', 'error', $back ) );
			exit;
		}
		$float    = self::amount( 'opening_float' );
		$paid_out = self::amount( 'paid_out' );
		$counted  = self::amount( 'counted_cash' );
		$note     = isset( $_POST['note'] ) ? substr( sanitize_textarea_field( wp_unslash( $_POST['note'] ) ), 0, 2000 ) : '';
		$data     = self::collect( $date, 1, true );
		if ( $data['ledger_time_error'] ) {
			wp_safe_redirect( add_query_arg( 'ydc', 'error', $back ) );
			exit;
		}
		$review = sanitize_text_field( wp_unslash( $_POST['review_signature'] ?? '' ) );
		$unreviewed = ! empty( $data['external']['ok'] ) && ! hash_equals( self::review_signature( $data ), $review );
		if ( self::reconcile_pending( $data ) || $unreviewed || isset( $_POST['save_draft'] ) ) {
			$key = self::DRAFT_PREFIX . $date;
			$draft = array( 'opening_float' => $float, 'paid_out' => $paid_out, 'counted_cash' => $counted, 'note' => $note );
			$stored = update_option( $key, $draft, false ) || get_option( $key ) === $draft;
			wp_safe_redirect( add_query_arg( 'ydc', $stored ? 'draft' : 'error', $back ) );
			exit;
		}
		$expected = self::expected_cash( $data, $float, $paid_out );
		$existing = self::saved_close( $date );
		$snapshot = self::snapshot( $data );
		if ( $existing ) {
			$previous = json_decode( (string) $existing->snapshot, true );
			if ( is_array( $previous ) ) {
				unset( $previous['previous_close'] );
			}
			$snapshot['previous_close'] = array(
				'closed_by' => (int) $existing->closed_by,
				'closed_at' => $existing->closed_at,
				'opening_float' => $existing->opening_float,
				'paid_out' => $existing->paid_out,
				'expected_cash' => $existing->expected_cash,
				'counted_cash' => $existing->counted_cash,
				'snapshot' => $previous,
			);
		}
		$row      = array(
			'close_date'    => $date,
			'location_id'   => 0,
			'opening_float' => $float,
			'paid_out'      => $paid_out,
			'expected_cash' => $expected,
			'counted_cash'  => $counted,
			'difference'    => round( $counted - $expected, 2 ),
			'net_collected' => $data['net_new_money'],
			'note'          => $note,
			'snapshot'      => wp_json_encode( $snapshot ),
			'closed_by'     => get_current_user_id(),
			'closed_at'     => current_time( 'mysql' ),
		);
		$saved    = $existing
			? yatoon_db_update( $wpdb->prefix . 'yatoon_day_closes', $row, array( 'id' => (int) $existing->id ) )
			: yatoon_db_insert( $wpdb->prefix . 'yatoon_day_closes', $row );
		if ( false === $saved ) {
			wp_safe_redirect( add_query_arg( 'ydc', 'error', $back ) );
			exit;
		}
		delete_option( self::DRAFT_PREFIX . $date );
		update_option( self::FLOAT_OPTION, $float, false );
		if ( class_exists( 'YATOON_Activity_Log' ) ) {
			YATOON_Activity_Log::record(
				'day_closed',
				sprintf( 'Day %1$s closed: expected cash %2$s, counted %3$s.', $date, number_format( $expected, 2, '.', '' ), number_format( $counted, 2, '.', '' ) ),
				array( 'date' => $date )
			);
		}
		wp_safe_redirect( add_query_arg( 'ydc', $existing ? 'updated' : 'saved', $back ) );
		exit;
	}

	/* ------------------------------------------------------------------
	 * Admin screen
	 * ------------------------------------------------------------------ */

	public static function add_menu() {
		add_submenu_page( 'yatoon-booking-system', __( 'Daily close', 'yatoon-booking-system' ), __( 'Daily close', 'yatoon-booking-system' ), self::CAPABILITY, self::PAGE, array( __CLASS__, 'render' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Yatoon owns this capability.
	}

	public static function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
		$js     = is_readable( YATOON_PLUGIN_DIR . 'assets/js/admin-daily-close' . $suffix . '.js' ) ? 'assets/js/admin-daily-close' . $suffix . '.js' : 'assets/js/admin-daily-close.js';
		$css    = is_readable( YATOON_PLUGIN_DIR . 'assets/css/admin-daily-close' . $suffix . '.css' ) ? 'assets/css/admin-daily-close' . $suffix . '.css' : 'assets/css/admin-daily-close.css';
		wp_enqueue_style( 'yatoon-admin-daily-close', YATOON_PLUGIN_URL . $css, array(), YATOON_VERSION );
		wp_style_add_data( 'yatoon-admin-daily-close', 'rtl', 'replace' );
		wp_enqueue_script( 'yatoon-admin-daily-close', YATOON_PLUGIN_URL . $js, array(), YATOON_VERSION, true );
		$currency = strtoupper( (string) get_option( 'yatoon_currency', 'USD' ) );
		wp_localize_script( 'yatoon-admin-daily-close', 'yatoonDailyClose', array(
			// Same shape as YATOON_Tax::format_money(), so typed and saved amounts match.
			'currency' => $currency,
			'symbol'   => class_exists( 'YATOON_Tax' ) ? YATOON_Tax::currency_symbol( $currency ) : '$',
			'decimals' => class_exists( 'YATOON_Tax' ) ? (int) YATOON_Tax::currency_decimals( $currency ) : 2,
			'i18n'     => array(
				'over'     => _x( 'Over', 'cash drawer has more than expected', 'yatoon-booking-system' ),
				'short'    => _x( 'Short', 'cash drawer has less than expected', 'yatoon-booking-system' ),
				'balanced' => _x( 'Balanced', 'cash drawer matches', 'yatoon-booking-system' ),
			),
		) );
	}

	private static function platform() {
		return sanitize_key( (string) get_option( 'yatoon_active_platform', get_option( 'yatoon_booking_platform', 'local' ) ) );
	}

	/** A salon-local booking time, shown in the salon's time zone. */
	private static function time_label( $mysql ) {
		try {
			$moment = new DateTimeImmutable( (string) $mysql, self::tz() );
		} catch ( Exception $e ) {
			return '';
		}
		return wp_date( get_option( 'time_format', 'g:i a' ), $moment->getTimestamp(), self::tz() );
	}

	public static function render() {
		if ( ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( self::CAPABILITY ) ) {
			return;
		}
		self::install();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only date navigation.
		$date   = self::clean_date( isset( $_GET['date'] ) ? sanitize_text_field( wp_unslash( $_GET['date'] ) ) : '' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
		$data   = self::collect( $date, absint( wp_unslash( $_GET['unpaid_page'] ?? 1 ) ) );
		$saved  = self::saved_close( $date );
		$draft  = (array) get_option( self::DRAFT_PREFIX . $date, array() );
		$today  = self::today();
		$cash_in = self::cash_in( $data );
		$float   = (float) ( $draft['opening_float'] ?? $saved->opening_float ?? get_option( self::FLOAT_OPTION, 0 ) );
		$paid    = (float) ( $draft['paid_out'] ?? $saved->paid_out ?? 0 );
		$counted = $draft['counted_cash'] ?? $saved->counted_cash ?? null;
		$counted = null === $counted ? '' : number_format( (float) $counted, 2, '.', '' );
		$pending = self::reconcile_pending( $data );
		$previous = $saved ? json_decode( (string) $saved->snapshot, true ) : null;
		if ( is_array( $previous ) ) {
			unset( $previous['previous_close'] );
		}
		$changed  = $saved && ! $pending && (
			( is_array( $previous ) && $previous !== json_decode( wp_json_encode( self::snapshot( $data ) ), true ) )
			|| abs( (float) $saved->expected_cash - self::expected_cash( $data, $saved->opening_float, $saved->paid_out ) ) >= 0.01
		);
		$expected = self::expected_cash( $data, $float, $paid );
		$url    = static function ( $d ) {
			return add_query_arg( array( 'page' => self::PAGE, 'date' => $d ), admin_url( 'admin.php' ) );
		};
		$noon      = ( new DateTimeImmutable( $date . ' 12:00:00', self::tz() ) )->getTimestamp();
		$day_label = wp_date( get_option( 'date_format', 'F j, Y' ), $noon, self::tz() );
		$weekday   = wp_date( 'l', $noon, self::tz() );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice key set by our own redirect.
		$notice = isset( $_GET['ydc'] ) ? sanitize_key( wp_unslash( $_GET['ydc'] ) ) : '';
		$staff_title = class_exists( 'YATOON_Staff_Terminology' ) ? YATOON_Staff_Terminology::admin_title() : __( 'Team member', 'yatoon-booking-system' );
		?>
		<div class="wrap ydc-wrap">
			<div class="ydc-head">
				<div>
					<h1><?php esc_html_e( 'Daily close', 'yatoon-booking-system' ); ?></h1>
					<p class="ydc-sub"><?php esc_html_e( 'What came in today, by payment method, and whether the cash drawer matches.', 'yatoon-booking-system' ); ?></p>
				</div>
				<div class="ydc-nav no-print">
					<a class="button" href="<?php echo esc_url( $url( self::shift( $date, -1 ) ) ); ?>" aria-label="<?php esc_attr_e( 'Previous day', 'yatoon-booking-system' ); ?>">&lsaquo;</a>
					<form method="get" class="ydc-date">
						<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
						<label class="screen-reader-text" for="ydc-date"><?php esc_html_e( 'Date', 'yatoon-booking-system' ); ?></label>
						<input type="date" id="ydc-date" name="date" value="<?php echo esc_attr( $date ); ?>" max="<?php echo esc_attr( $today ); ?>" data-ydc-date>
					</form>
					<?php if ( $date < $today ) : ?>
						<a class="button" href="<?php echo esc_url( $url( self::shift( $date, 1 ) ) ); ?>" aria-label="<?php esc_attr_e( 'Next day', 'yatoon-booking-system' ); ?>">&rsaquo;</a>
						<a class="button" href="<?php echo esc_url( $url( $today ) ); ?>"><?php esc_html_e( 'Today', 'yatoon-booking-system' ); ?></a>
					<?php endif; ?>
					<button type="button" class="button" data-ydc-print><?php esc_html_e( 'Print', 'yatoon-booking-system' ); ?></button>
				</div>
			</div>
			<hr class="wp-header-end">
			<p class="ydc-day"><strong><?php echo esc_html( $weekday ); ?></strong> · <?php echo esc_html( $day_label ); ?></p>
			<?php if ( $data['ledger_time_error'] ) : ?>
				<div class="notice notice-error inline"><p><?php esc_html_e( 'The ledger day could not be calculated. Choose another date or check the database time zone before saving.', 'yatoon-booking-system' ); ?></p></div>
			<?php endif; ?>

			<?php if ( 'saved' === $notice || 'updated' === $notice ) : ?>
				<div class="notice notice-success inline no-print yatoon-keep-notice"><p><?php echo esc_html( 'saved' === $notice ? __( 'Day closed and saved.', 'yatoon-booking-system' ) : __( 'Close updated.', 'yatoon-booking-system' ) ); ?></p></div>
			<?php elseif ( 'draft' === $notice ) : ?>
				<div class="notice notice-warning inline no-print"><p><?php esc_html_e( 'Draft saved. Review the payment totals before closing the day.', 'yatoon-booking-system' ); ?></p></div>
			<?php elseif ( 'error' === $notice ) : ?>
				<div class="notice notice-error inline no-print yatoon-keep-notice"><p><?php esc_html_e( 'The close could not be saved. Please try again.', 'yatoon-booking-system' ); ?></p></div>
			<?php endif; ?>

			<?php if ( $draft && 'draft' !== $notice ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'A draft is waiting for reconciliation. Review the payment totals, then close the day.', 'yatoon-booking-system' ); ?></p></div>
			<?php endif; ?>
			<?php $ext = $data['external']; ?>
			<?php if ( $ext && empty( $ext['ok'] ) ) : ?>
				<div class="notice notice-warning inline"><p>
					<?php
					/* translators: %s: error message from Square. */
					echo esc_html( sprintf( __( 'Square payments could not be read, so they are not in these totals: %s', 'yatoon-booking-system' ), $ext['error'] ) );
					?>
					<a href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'date' => $date, 'ydc_refresh' => 1 ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Try again', 'yatoon-booking-system' ); ?></a>
				</p></div>
			<?php elseif ( ! $ext && 'local' !== self::platform() ) : ?>
				<div class="ydc-note">
					<?php esc_html_e( 'Only payments recorded in Yatoon are counted here. Payments you take on your Square or Vagaro terminal are in that system’s own sales report.', 'yatoon-booking-system' ); ?>
				</div>
			<?php endif; ?>

			<div class="ydc-cards">
				<div class="ydc-card ydc-card-main">
					<span><?php esc_html_e( 'New money in', 'yatoon-booking-system' ); ?></span>
					<strong><?php echo esc_html( self::money( $data['net_new_money'] ) ); ?></strong>
					<small><?php esc_html_e( 'All methods, after refunds', 'yatoon-booking-system' ); ?></small>
				</div>
				<div class="ydc-card">
					<span><?php esc_html_e( 'Cash taken', 'yatoon-booking-system' ); ?></span>
					<strong><?php echo esc_html( self::money( $cash_in ) ); ?></strong>
				</div>
				<div class="ydc-card">
					<span><?php echo esc_html_x( 'Tips', 'gratuity money', 'yatoon-booking-system' ); ?></span>
					<strong><?php echo esc_html( self::money( $data['tips'] + ( ! empty( $ext['ok'] ) ? (float) $ext['tips'] : 0 ) ) ); ?></strong>
					<?php if ( ! empty( $ext['ok'] ) && $ext['tips'] > 0 ) : ?>
						<?php /* translators: %s: tips taken on Square. */ ?>
						<small><?php echo esc_html( sprintf( __( 'incl. %s on Square', 'yatoon-booking-system' ), self::money( $ext['tips'] ) ) ); ?></small>
					<?php endif; ?>
				</div>
				<div class="ydc-card<?php echo $data['unpaid'] ? ' ydc-card-warn' : ''; ?>">
					<span><?php esc_html_e( 'Still to collect', 'yatoon-booking-system' ); ?></span>
					<strong><?php echo esc_html( self::money( $data['unpaid_total'] ) ); ?></strong>
					<?php /* translators: %d: number of visits. */ ?>
					<small><?php echo esc_html( sprintf( _n( '%d visit', '%d visits', $data['unpaid_count'], 'yatoon-booking-system' ), $data['unpaid_count'] ) ); ?></small>
				</div>
			</div>

			<div class="ydc-grid">
				<section class="ydc-panel">
					<h2><?php esc_html_e( 'Payments by method', 'yatoon-booking-system' ); ?></h2>
					<?php if ( ! $data['methods'] ) : ?>
						<p class="ydc-empty"><?php esc_html_e( 'No payments were recorded on this day.', 'yatoon-booking-system' ); ?></p>
					<?php else : ?>
						<div class="ydc-scroll"><table class="ydc-table">
							<thead><tr>
								<th><?php esc_html_e( 'Method', 'yatoon-booking-system' ); ?></th>
								<th class="num"><?php echo esc_html_x( 'Payments', 'number of payments', 'yatoon-booking-system' ); ?></th>
								<th class="num"><?php esc_html_e( 'Collected', 'yatoon-booking-system' ); ?></th>
								<th class="num"><?php esc_html_e( 'Refunded', 'yatoon-booking-system' ); ?></th>
								<th class="num"><?php esc_html_e( 'Net', 'yatoon-booking-system' ); ?></th>
							</tr></thead>
							<tbody>
							<?php
							$shown_balance_heading = false;
							foreach ( $data['methods'] as $method ) :
								if ( $method['balance'] && ! $shown_balance_heading ) :
									$shown_balance_heading = true;
									?>
									<tr class="ydc-subhead"><td colspan="5"><?php esc_html_e( 'Paid from balances (already counted when they were sold)', 'yatoon-booking-system' ); ?></td></tr>
								<?php endif; ?>
								<tr class="<?php echo $method['balance'] ? 'ydc-muted' : ''; ?>">
									<td><?php echo esc_html( self::bucket_label( $method['bucket'] ) ); ?></td>
									<td class="num"><?php echo esc_html( number_format_i18n( $method['count'] ) ); ?></td>
									<td class="num"><?php echo esc_html( self::money( $method['collected'] ) ); ?></td>
									<td class="num"><?php echo esc_html( $method['refunded'] > 0 ? '−' . self::money( $method['refunded'] ) : '—' ); ?></td>
									<td class="num"><strong><?php echo esc_html( self::money( $method['net'] ) ); ?></strong></td>
								</tr>
							<?php endforeach; ?>
							</tbody>
						</table></div>
					<?php endif; ?>

					<?php if ( $data['prepaid']['available'] ) : ?>
						<h3><?php esc_html_e( 'Prepaid balances sold', 'yatoon-booking-system' ); ?></h3>
						<?php if ( ! $data['prepaid']['sales'] && ! $data['prepaid']['refund_count'] ) : ?>
							<p class="ydc-empty"><?php esc_html_e( 'None today.', 'yatoon-booking-system' ); ?></p>
						<?php else : ?>
							<div class="ydc-scroll"><table class="ydc-table">
								<thead><tr>
									<th><?php esc_html_e( 'Method', 'yatoon-booking-system' ); ?></th>
									<th class="num"><?php esc_html_e( 'Sales', 'yatoon-booking-system' ); ?></th>
									<th class="num"><?php esc_html_e( 'Paid', 'yatoon-booking-system' ); ?></th>
									<th class="num"><?php esc_html_e( 'Bonus given', 'yatoon-booking-system' ); ?></th>
								</tr></thead>
								<tbody>
								<?php foreach ( $data['prepaid']['sales'] as $sale ) : ?>
									<tr>
										<td><?php echo esc_html( self::bucket_label( $sale['bucket'] ) ); ?></td>
										<td class="num"><?php echo esc_html( number_format_i18n( $sale['count'] ) ); ?></td>
										<td class="num"><strong><?php echo esc_html( self::money( $sale['paid'] ) ); ?></strong></td>
										<td class="num ydc-muted"><?php echo esc_html( self::money( $sale['bonus'] ) ); ?></td>
									</tr>
								<?php endforeach; ?>
								<?php if ( $data['prepaid']['refund_count'] ) : ?>
									<tr>
										<td><?php esc_html_e( 'Refunded balances', 'yatoon-booking-system' ); ?></td>
										<td class="num"><?php echo esc_html( number_format_i18n( $data['prepaid']['refund_count'] ) ); ?></td>
										<td class="num"><strong><?php echo esc_html( '−' . self::money( $data['prepaid']['refunds'] ) ); ?></strong></td>
										<td class="num">—</td>
									</tr>
								<?php endif; ?>
								</tbody>
							</table></div>
						<?php endif; ?>
					<?php endif; ?>

					<?php if ( $data['gift_issued']['count'] ) : ?>
						<p class="ydc-hint">
							<?php
							echo esc_html( sprintf(
								/* translators: 1: number of gift cards, 2: their total value. */
								_n( '%1$d gift card issued today (%2$s). Gift card payments are not recorded in Yatoon, so if you sold it for cash, add that money when you count.', '%1$d gift cards issued today (%2$s). Gift card payments are not recorded in Yatoon, so if you sold them for cash, add that money when you count.', $data['gift_issued']['count'], 'yatoon-booking-system' ),
								$data['gift_issued']['count'],
								self::money( $data['gift_issued']['amount'] )
							) );
							?>
						</p>
					<?php endif; ?>

					<?php if ( $ext && ! empty( $ext['ok'] ) ) : ?>
						<h3 class="ydc-ext-head">
							<?php esc_html_e( 'Taken on Square (terminal and POS)', 'yatoon-booking-system' ); ?>
							<a class="ydc-refresh no-print" href="<?php echo esc_url( add_query_arg( array( 'page' => self::PAGE, 'date' => $date, 'ydc_refresh' => 1 ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Refresh', 'yatoon-booking-system' ); ?></a>
						</h3>
						<?php if ( ! $ext['rows'] ) : ?>
							<p class="ydc-empty"><?php esc_html_e( 'No Square payments on this day.', 'yatoon-booking-system' ); ?></p>
						<?php else : ?>
							<div class="ydc-scroll"><table class="ydc-table">
								<thead><tr>
									<th><?php esc_html_e( 'Method', 'yatoon-booking-system' ); ?></th>
									<th class="num"><?php echo esc_html_x( 'Payments', 'number of payments', 'yatoon-booking-system' ); ?></th>
									<th class="num"><?php esc_html_e( 'Collected', 'yatoon-booking-system' ); ?></th>
									<th class="num"><?php echo esc_html_x( 'Tips', 'gratuity money', 'yatoon-booking-system' ); ?></th>
									<th class="num"><?php esc_html_e( 'Refunded', 'yatoon-booking-system' ); ?></th>
									<th class="num"><?php esc_html_e( 'Net', 'yatoon-booking-system' ); ?></th>
								</tr></thead>
								<tbody>
								<?php foreach ( $ext['rows'] as $line ) : ?>
									<tr>
										<td><?php echo esc_html( self::bucket_label( $line['bucket'] ) ); ?></td>
										<td class="num"><?php echo esc_html( number_format_i18n( $line['count'] ) ); ?></td>
										<td class="num"><?php echo esc_html( self::money( $line['collected'] ) ); ?></td>
										<td class="num"><?php echo esc_html( $line['tips'] > 0 ? self::money( $line['tips'] ) : '—' ); ?></td>
										<td class="num"><?php echo esc_html( $line['refunded'] > 0 ? '−' . self::money( $line['refunded'] ) : '—' ); ?></td>
										<td class="num"><strong><?php echo esc_html( self::money( $line['net'] ) ); ?></strong></td>
									</tr>
								<?php endforeach; ?>
								</tbody>
								<tfoot><tr>
									<th><?php esc_html_e( 'Total', 'yatoon-booking-system' ); ?></th>
									<th class="num"><?php echo esc_html( number_format_i18n( $ext['count'] ) ); ?></th>
									<th class="num"><?php echo esc_html( self::money( $ext['collected'] ) ); ?></th>
									<th class="num"><?php echo esc_html( self::money( $ext['tips'] ) ); ?></th>
									<th class="num"><?php echo esc_html( $ext['refunded'] > 0 ? '−' . self::money( $ext['refunded'] ) : '—' ); ?></th>
									<th class="num"><?php echo esc_html( self::money( $ext['net'] ) ); ?></th>
								</tr></tfoot>
							</table></div>
							<?php if ( $ext['staff_tips'] ) : ?>
								<p class="ydc-hint"><strong><?php esc_html_e( 'Square tips by team member:', 'yatoon-booking-system' ); ?></strong>
									<?php
									$parts = array();
									foreach ( $ext['staff_tips'] as $tip_name => $tip_amount ) {
										$parts[] = $tip_name . ' ' . self::money( $tip_amount );
									}
									echo esc_html( implode( ' · ', $parts ) );
									?>
								</p>
							<?php endif; ?>
						<?php endif; ?>
						<p class="ydc-hint">
							<?php
							$ext_note = __( 'Read from Square. Collected includes tips. Square processing fees are not taken off.', 'yatoon-booking-system' );
							if ( $ext['skipped'] ) {
								/* translators: %d: number of Square payments already recorded in Yatoon. */
								$ext_note .= ' ' . sprintf( _n( '%d Square payment made through Yatoon is counted above, not here.', '%d Square payments made through Yatoon are counted above, not here.', $ext['skipped'], 'yatoon-booking-system' ), $ext['skipped'] );
							}
							if ( $ext['fees'] > 0 ) {
								/* translators: %s: total Square processing fees. */
								$ext_note .= ' ' . sprintf( __( 'Fees so far: %s.', 'yatoon-booking-system' ), self::money( $ext['fees'] ) );
							}
							echo esc_html( $ext_note );
							?>
						</p>
					<?php endif; ?>
				</section>

				<section class="ydc-panel ydc-drawer">
					<h2><?php esc_html_e( 'Cash drawer', 'yatoon-booking-system' ); ?></h2>
					<?php if ( $saved ) : ?>
						<?php
						$by = get_userdata( (int) $saved->closed_by );
						?>
						<p class="ydc-closed">
							<?php
							echo esc_html( sprintf(
								/* translators: 1: person's name, 2: time. */
								__( 'Closed by %1$s at %2$s.', 'yatoon-booking-system' ),
								$by ? $by->display_name : __( 'someone', 'yatoon-booking-system' ),
								mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $saved->closed_at )
							) );
							?>
						</p>
						<?php if ( $changed ) : ?>
							<p class="ydc-changed"><?php esc_html_e( 'Payment or balance totals changed after this day was closed. Review the changes before updating the close.', 'yatoon-booking-system' ); ?></p>
						<?php endif; ?>
					<?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="ydc-form" data-ydc-form data-cash-in="<?php echo esc_attr( number_format( $cash_in, 2, '.', '' ) ); ?>">
						<input type="hidden" name="action" value="yatoon_daily_close_save">
						<input type="hidden" name="close_date" value="<?php echo esc_attr( $date ); ?>">
						<input type="hidden" name="review_signature" value="<?php echo esc_attr( self::review_signature( $data ) ); ?>">
						<?php wp_nonce_field( self::NONCE ); ?>
						<div class="ydc-line">
							<label for="ydc-float"><?php esc_html_e( 'Opening float', 'yatoon-booking-system' ); ?>
								<small><?php esc_html_e( 'Cash in the drawer when you opened', 'yatoon-booking-system' ); ?></small></label>
							<input type="text" inputmode="decimal" id="ydc-float" name="opening_float" value="<?php echo esc_attr( number_format( $float, 2, '.', '' ) ); ?>" data-ydc-float>
						</div>
						<div class="ydc-line ydc-calc">
							<span><?php esc_html_e( '+ Cash taken', 'yatoon-booking-system' ); ?>
								<small><?php echo esc_html( self::external_cash( $data ) || ! empty( $ext['ok'] ) ? __( 'Cash payments after cash refunds (Yatoon and Square), plus prepaid balances sold for cash', 'yatoon-booking-system' ) : __( 'Cash payments after cash refunds, plus prepaid balances sold for cash', 'yatoon-booking-system' ) ); ?></small></span>
							<strong><?php echo esc_html( self::money( $cash_in ) ); ?></strong>
						</div>
						<div class="ydc-line">
							<label for="ydc-paid-out"><?php esc_html_e( '− Cash paid out', 'yatoon-booking-system' ); ?>
								<small><?php esc_html_e( 'Card tips paid in cash, supplies, prepaid refunds and anything else taken out', 'yatoon-booking-system' ); ?></small></label>
							<input type="text" inputmode="decimal" id="ydc-paid-out" name="paid_out" value="<?php echo esc_attr( number_format( $paid, 2, '.', '' ) ); ?>" data-ydc-paid>
						</div>
						<div class="ydc-line ydc-calc ydc-total">
							<span><?php esc_html_e( '= Expected in drawer', 'yatoon-booking-system' ); ?></span>
							<strong data-ydc-expected><?php echo esc_html( self::money( $expected ) ); ?></strong>
						</div>
						<div class="ydc-line">
							<label for="ydc-counted"><?php esc_html_e( 'Cash counted', 'yatoon-booking-system' ); ?></label>
							<input type="text" inputmode="decimal" id="ydc-counted" name="counted_cash" value="<?php echo esc_attr( $counted ); ?>" placeholder="0.00" data-ydc-counted required>
						</div>
						<?php $diff_parts = '' === $counted ? array( __( 'Difference', 'yatoon-booking-system' ), '', '' ) : self::difference_parts( (float) $counted - $expected ); ?>
						<div class="ydc-line ydc-calc ydc-diff <?php echo esc_attr( $diff_parts[1] ); ?>" data-ydc-diff-row<?php echo '' === $counted ? ' hidden' : ''; ?>>
							<span data-ydc-diff-label><?php echo esc_html( $diff_parts[0] ); ?></span>
							<strong data-ydc-diff><?php echo esc_html( $diff_parts[2] ); ?></strong>
						</div>
						<label class="ydc-note-label" for="ydc-note"><?php esc_html_e( 'Note', 'yatoon-booking-system' ); ?></label>
						<textarea id="ydc-note" name="note" rows="2" placeholder="<?php esc_attr_e( 'For example: $20 short, customer change mistake', 'yatoon-booking-system' ); ?>"><?php echo esc_textarea( (string) ( $draft['note'] ?? $saved->note ?? '' ) ); ?></textarea>
						<p class="no-print">
							<?php if ( $pending ) : ?>
								<button type="submit" name="save_draft" value="1" class="button button-primary"><?php esc_html_e( 'Save draft', 'yatoon-booking-system' ); ?></button>
							<?php else : ?>
								<button type="submit" class="button button-primary"><?php echo esc_html( $saved ? __( 'Update close', 'yatoon-booking-system' ) : __( 'Close the day', 'yatoon-booking-system' ) ); ?></button>
							<?php endif; ?>
						</p>
					</form>
					<?php if ( $data['tips'] > 0 ) : ?>
						<p class="ydc-hint"><?php esc_html_e( 'Tips are part of the payments above. If you pay card tips out in cash tonight, enter them under cash paid out.', 'yatoon-booking-system' ); ?></p>
					<?php endif; ?>
				</section>
			</div>

			<section class="ydc-panel">
				<h2><?php esc_html_e( 'Team', 'yatoon-booking-system' ); ?></h2>
				<?php if ( ! $data['staff'] ) : ?>
					<p class="ydc-empty"><?php esc_html_e( 'No visits on this day.', 'yatoon-booking-system' ); ?></p>
				<?php else : ?>
					<div class="ydc-scroll"><table class="ydc-table">
						<thead><tr>
							<th><?php echo esc_html( $staff_title ); ?></th>
							<th class="num"><?php echo esc_html_x( 'Appointments', 'number of appointments', 'yatoon-booking-system' ); ?></th>
							<th class="num"><?php esc_html_e( 'Walk-ins', 'yatoon-booking-system' ); ?></th>
							<th class="num"><?php esc_html_e( 'Service sales', 'yatoon-booking-system' ); ?></th>
							<th class="num"><?php echo esc_html_x( 'Tips', 'gratuity money', 'yatoon-booking-system' ); ?></th>
							<?php if ( $data['commission_on'] ) : ?><th class="num"><?php esc_html_e( 'Commission', 'yatoon-booking-system' ); ?></th><?php endif; ?>
						</tr></thead>
						<tbody>
						<?php foreach ( $data['staff'] as $person ) : ?>
							<tr>
								<td><?php echo esc_html( $person['name'] ); ?></td>
								<td class="num"><?php echo esc_html( number_format_i18n( $person['visits'] ) ); ?></td>
								<td class="num"><?php echo esc_html( $person['walkins'] ? number_format_i18n( $person['walkins'] ) : '—' ); ?></td>
								<td class="num"><?php echo esc_html( self::money( $person['sales'] ) ); ?></td>
								<td class="num"><?php echo esc_html( self::money( $person['tips'] ) ); ?></td>
								<?php if ( $data['commission_on'] ) : ?><td class="num"><?php echo esc_html( self::money( $person['commission'] ) ); ?></td><?php endif; ?>
							</tr>
						<?php endforeach; ?>
						</tbody>
						<tfoot><tr>
							<th><?php esc_html_e( 'Total', 'yatoon-booking-system' ); ?></th>
							<th class="num"><?php echo esc_html( number_format_i18n( array_sum( wp_list_pluck( $data['staff'], 'visits' ) ) ) ); ?></th>
							<th class="num"><?php echo esc_html( number_format_i18n( $data['walkins'] ) ); ?></th>
							<th class="num"><?php echo esc_html( self::money( $data['visits']['sales'] ) ); ?></th>
							<th class="num"><?php echo esc_html( self::money( $data['tips'] ) ); ?></th>
							<?php if ( $data['commission_on'] ) : ?><th class="num"><?php echo esc_html( self::money( $data['commission'] ) ); ?></th><?php endif; ?>
						</tr></tfoot>
					</table></div>
					<p class="ydc-hint">
						<?php
						echo esc_html( sprintf(
							/* translators: 1: completed, 2: no-shows, 3: cancelled. */
							__( 'Completed: %1$d · No-shows: %2$d · Cancelled: %3$d. Service sales are appointment prices before tax. Walk-ins are counted but not priced.', 'yatoon-booking-system' ),
							$data['visits']['completed'],
							$data['visits']['no_show'],
							$data['visits']['cancelled']
						) );
						?>
					<?php if ( $data['commission_on'] ) : ?> <?php esc_html_e( 'Commission is added when an appointment is marked completed.', 'yatoon-booking-system' ); ?><?php endif; ?>
					</p>
				<?php endif; ?>
			</section>

			<section class="ydc-panel">
				<h2><?php esc_html_e( 'Still to collect', 'yatoon-booking-system' ); ?></h2>
				<?php if ( ! $data['unpaid'] ) : ?>
					<p class="ydc-empty"><?php esc_html_e( 'Every visit so far has been paid.', 'yatoon-booking-system' ); ?></p>
				<?php else : ?>
					<?php if ( 'local' !== self::platform() || ! empty( $ext['ok'] ) ) : ?>
						<p class="ydc-hint"><?php esc_html_e( 'Visits paid on your Square or Vagaro terminal will still show here.', 'yatoon-booking-system' ); ?></p>
					<?php endif; ?>
					<div class="ydc-scroll"><table class="ydc-table">
						<thead><tr>
							<th><?php esc_html_e( 'Time', 'yatoon-booking-system' ); ?></th>
							<th><?php esc_html_e( 'Customer', 'yatoon-booking-system' ); ?></th>
							<th><?php esc_html_e( 'Service', 'yatoon-booking-system' ); ?></th>
							<th><?php echo esc_html( $staff_title ); ?></th>
							<th class="num"><?php echo esc_html_x( 'Due', 'amount owed', 'yatoon-booking-system' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $data['unpaid'] as $visit ) : ?>
							<tr>
								<td><?php echo esc_html( self::time_label( $visit['time'] ) ); ?></td>
								<td><?php echo esc_html( '' !== $visit['customer'] ? $visit['customer'] : '—' ); ?></td>
								<td><?php echo esc_html( '' !== $visit['service'] ? $visit['service'] : '—' ); ?></td>
								<td><?php echo esc_html( '' !== $visit['staff'] ? $visit['staff'] : '—' ); ?></td>
								<td class="num"><?php echo esc_html( self::money( $visit['due'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table></div>
					<?php if ( $data['unpaid_count'] > self::UNPAID_PAGE ) : ?>
						<div class="tablenav no-print"><div class="tablenav-pages">
							<?php
							$pages = (int) ceil( $data['unpaid_count'] / self::UNPAID_PAGE );
							$placeholder_url = add_query_arg( 'unpaid_page', 999999999, $url( $date ) );
							echo wp_kses_post( paginate_links( array(
								'base' => str_replace( '999999999', '%#%', $placeholder_url ),
								'format' => '',
								'current' => $data['unpaid_page'],
								'total' => $pages,
							) ) );
							?>
						</div></div>
					<?php endif; ?>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}
}
