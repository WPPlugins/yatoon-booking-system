<?php
/**
 * Read-only customer wallet aggregation.
 *
 * Existing gift-card, package, membership, and loyalty storage remains the
 * source of truth. This class provides one stable view without migrating or
 * duplicating financial data.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YATOON_Customer_Wallet {

	/** Prefix a ledger note with the exact local balance transition, within the legacy column limit. */
	public static function balance_note( $note, $before, $after ) {
		$prefix = sprintf( 'Balance %d -> %d; ', (int) $before, (int) $after );
		$note = sanitize_text_field( (string) $note );
		$remaining = max( 0, 255 - strlen( $prefix ) );
		if ( function_exists( 'mb_strcut' ) ) {
			$note = mb_strcut( $note, 0, $remaining, 'UTF-8' );
		} else {
			$note = wp_check_invalid_utf8( substr( $note, 0, $remaining ) );
		}
		return $prefix . $note;
	}

    /** Read the latest existing points entries without inventing missing historical balances. */
    public static function points_history( $client_id ) {
        global $wpdb;
        if ( ! $client_id || ! class_exists( 'YATOON_Loyalty' ) ) { return array(); }
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,created_at,points_change,reason,note FROM {$wpdb->prefix}yatoon_loyalty_ledger WHERE client_id=%d ORDER BY id DESC LIMIT 50", $client_id ), ARRAY_A );
        if ( $wpdb->last_error ) { return new WP_Error( 'points_history_unavailable', __( 'Points activity could not be loaded. Please try again.', 'yatoon-booking-system' ) ); }
        $sources = array(
            'migrated' => __( 'Square import', 'yatoon-booking-system' ),
            'square_reconcile' => __( 'Square balance reconciliation', 'yatoon-booking-system' ),
            'square_payment' => __( 'Square payment', 'yatoon-booking-system' ),
            'square_refund' => __( 'Square refund', 'yatoon-booking-system' ),
            'square_loyalty' => __( 'Square activity', 'yatoon-booking-system' ),
            'square_event' => __( 'Square activity', 'yatoon-booking-system' ),
            'square_manual' => __( 'Adjustment sent to Square', 'yatoon-booking-system' ),
            'square_export' => __( 'Transfer to Square', 'yatoon-booking-system' ),
            'manual' => __( 'Local adjustment', 'yatoon-booking-system' ),
            'manual_adjust' => __( 'Local adjustment', 'yatoon-booking-system' ),
            'earned' => __( 'Paid appointment', 'yatoon-booking-system' ),
            'redeemed' => __( 'Reward redemption', 'yatoon-booking-system' ),
        );
        foreach ( $rows as &$row ) {
            $row['source'] = $sources[ $row['reason'] ] ?? $row['reason'];
            $row['balance_after'] = null;
            // New writers record the exact local transition in the note. Legacy
            // entries without a recorded transition remain unknown by design.
            $has_snapshot = preg_match( '/^Balance (-?\d+) -> (-?\d+); /', (string) $row['note'], $match );
            // Legacy outbound notes describe the remote Square balance, not
            // the local balance. Only the reconciliation writer recorded a
            // trustworthy local transition before balance_note() was added.
            if ( ! $has_snapshot && 'square_reconcile' === $row['reason'] ) {
                $has_snapshot = preg_match( '/^(?:Admin \d+; )?live Square balance (-?\d+) -> (-?\d+);/', (string) $row['note'], $match );
            }
            if ( $has_snapshot && (int) $match[2] - (int) $match[1] === (int) $row['points_change'] ) {
                $row['balance_after'] = (int) $match[2];
            }
            $row['time_label'] = mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $row['created_at'] );
        }
        unset( $row );
        return $rows;
    }

	public static function snapshot( $client ) {
		$client = (array) $client;
		$email  = sanitize_email( $client['customer_email'] ?? '' );
		$phone  = sanitize_text_field( $client['customer_phone'] ?? '' );
		$empty  = array(
			'enabled'            => false,
			'gift_card_balance'  => 0.0,
			'gift_card_formatted'=> self::format_money( 0 ),
			'package_visits'     => 0,
			'membership_count'   => 0,
			'loyalty_points'     => (int) ( $client['loyalty_points'] ?? 0 ),
			'gift_cards'         => array(),
			'packages'           => array(),
			'memberships'        => array(),
		);

		// These products are premium. A downgraded Free install may retain the
		// tables, but must not expose premium data or call premium-only behavior.
		if ( ! function_exists( 'yatoon_is_pro' ) || ! yatoon_is_pro() ) {
			return $empty;
		}

		$empty['enabled'] = true;
		if ( '' === $email && '' === $phone ) {
			return $empty;
		}

		$gift_cards  = self::gift_cards( $email );
		$packages    = self::packages( $email, $phone );
		$memberships = self::memberships( $email, $phone );
		$balance     = array_sum( array_map( static function ( $card ) {
			return (float) ( $card['balance'] ?? 0 );
		}, $gift_cards ) );
		$visits      = array_sum( array_map( static function ( $package ) {
			return absint( $package['remaining_visits'] ?? 0 );
		}, $packages ) );

		$snapshot = array_merge( $empty, array(
			'gift_card_balance'   => round( $balance, 2 ),
			'gift_card_formatted' => self::format_money( $balance ),
			'package_visits'      => $visits,
			'membership_count'    => count( $memberships ),
			'gift_cards'          => $gift_cards,
			'packages'            => $packages,
			'memberships'         => $memberships,
		) );

		/**
		 * Filter a customer wallet snapshot for compatible credit providers.
		 *
		 * Consumers should append assets instead of changing the source ledgers.
		 *
		 * @param array  $snapshot Wallet snapshot.
		 * @param string $email    Normalized client email.
		 * @param string $phone    Sanitized client phone.
		 */
		return (array) apply_filters( 'yatoon_customer_wallet_snapshot', $snapshot, $email, $phone );
	}

	/**
	 * Return active gift cards assigned to or purchased by this email.
	 *
	 * @param string $email Customer email.
	 * @return array
	 */
	private static function gift_cards( $email ) {
		global $wpdb;
		$table = $wpdb->prefix . 'yatoon_gift_cards';
		if ( '' === $email || ! self::table_exists( $table ) ) {
			return array();
		}

		$today = current_time( 'Y-m-d' );
		$rows  = yatoon_db_get_results( $wpdb->prepare(
			"SELECT id, code, balance, expires_at
			 FROM {$table}
			 WHERE status = 'active' AND balance > 0
			   AND (expires_at IS NULL OR expires_at = '0000-00-00' OR expires_at >= %s)
			   AND (recipient_email = %s OR (recipient_email = '' AND purchased_email = %s))
			 ORDER BY expires_at IS NULL ASC, expires_at ASC, id DESC",
			$today,
			$email,
			$email
		) );

		return array_map( static function ( $row ) {
			$code = (string) ( $row->code ?? '' );
			return array(
				'id'                => absint( $row->id ?? 0 ),
				'label'             => '' !== $code ? '•••• ' . substr( $code, -4 ) : __( 'Gift card', 'yatoon-booking-system' ),
				'balance'           => (float) ( $row->balance ?? 0 ),
				'balance_formatted' => self::format_money( $row->balance ?? 0 ),
				'expires_at'        => self::valid_date( $row->expires_at ?? '' ),
			);
		}, (array) $rows );
	}

	/**
	 * Return active package balances for a customer identity.
	 *
	 * @param string $email Customer email.
	 * @param string $phone Customer phone.
	 * @return array
	 */
	private static function packages( $email, $phone ) {
		global $wpdb;
		$table    = $wpdb->prefix . 'yatoon_customer_packages';
		$products = $wpdb->prefix . 'yatoon_packages';
		if ( ! self::table_exists( $table ) || ! self::table_exists( $products ) ) {
			return array();
		}

		$identity = self::identity_clause( $email, $phone, 'cp' );
		if ( '' === $identity['sql'] ) {
			return array();
		}

		$today = current_time( 'Y-m-d' );
		$args  = array_merge( array( $today, $today ), $identity['args'] );
		$sql   = "SELECT cp.id, cp.remaining_visits, cp.purchased_visits, cp.expires_at, p.name
			FROM {$table} cp
			LEFT JOIN {$products} p ON p.id = cp.package_id
			WHERE cp.status = 'active' AND cp.remaining_visits > 0
			  AND (cp.starts_at IS NULL OR cp.starts_at = '0000-00-00' OR cp.starts_at <= %s)
			  AND (cp.expires_at IS NULL OR cp.expires_at = '0000-00-00' OR cp.expires_at >= %s)
			  AND ({$identity['sql']})
			ORDER BY cp.expires_at IS NULL ASC, cp.expires_at ASC, cp.id DESC";
		$rows = yatoon_db_get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.

		return array_map( static function ( $row ) {
			return array(
				'id'               => absint( $row->id ?? 0 ),
				'name'             => sanitize_text_field( $row->name ?? __( 'Package', 'yatoon-booking-system' ) ),
				'remaining_visits' => max( 0, absint( $row->remaining_visits ?? 0 ) ),
				'purchased_visits' => max( 0, absint( $row->purchased_visits ?? 0 ) ),
				'expires_at'       => self::valid_date( $row->expires_at ?? '' ),
			);
		}, (array) $rows );
	}

	/**
	 * Return active memberships for a customer identity.
	 *
	 * @param string $email Customer email.
	 * @param string $phone Customer phone.
	 * @return array
	 */
	private static function memberships( $email, $phone ) {
		global $wpdb;
		$table    = $wpdb->prefix . 'yatoon_customer_memberships';
		$products = $wpdb->prefix . 'yatoon_memberships';
		if ( ! self::table_exists( $table ) || ! self::table_exists( $products ) ) {
			return array();
		}

		$identity = self::identity_clause( $email, $phone, 'cm' );
		if ( '' === $identity['sql'] ) {
			return array();
		}

		$today = current_time( 'Y-m-d' );
		$args  = array_merge( array( $today, $today ), $identity['args'] );
		$sql   = "SELECT cm.id, cm.expires_at, m.name, m.booking_discount_percent
			FROM {$table} cm
			LEFT JOIN {$products} m ON m.id = cm.membership_id
			WHERE cm.status = 'active'
			  AND (cm.starts_at IS NULL OR cm.starts_at = '0000-00-00' OR cm.starts_at <= %s)
			  AND (cm.expires_at IS NULL OR cm.expires_at = '0000-00-00' OR cm.expires_at >= %s)
			  AND ({$identity['sql']})
			ORDER BY cm.expires_at IS NULL ASC, cm.expires_at ASC, cm.id DESC";
		$rows = yatoon_db_get_results( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.

		return array_map( static function ( $row ) {
			return array(
				'id'               => absint( $row->id ?? 0 ),
				'name'             => sanitize_text_field( $row->name ?? __( 'Membership', 'yatoon-booking-system' ) ),
				'discount_percent' => min( 100, max( 0, (float) ( $row->booking_discount_percent ?? 0 ) ) ),
				'expires_at'       => self::valid_date( $row->expires_at ?? '' ),
			);
		}, (array) $rows );
	}

	/**
	 * Build a prepared identity predicate without matching blank identities.
	 *
	 * @param string $email Email.
	 * @param string $phone Phone.
	 * @param string $alias Trusted internal SQL alias.
	 * @return array{sql:string,args:array}
	 */
	private static function identity_clause( $email, $phone, $alias ) {
		$clauses = array();
		$args    = array();
		if ( '' !== $email ) {
			$clauses[] = "{$alias}.customer_email = %s";
			$args[]    = $email;
		}
		if ( '' !== $phone ) {
			$clauses[] = "{$alias}.customer_phone = %s";
			$args[]    = $phone;
		}
		return array( 'sql' => implode( ' OR ', $clauses ), 'args' => $args );
	}

	/**
	 * Check table availability once per request.
	 *
	 * @param string $table Full trusted table name.
	 * @return bool
	 */
	private static function table_exists( $table ) {
		static $cache = array();
		global $wpdb;
		if ( ! array_key_exists( $table, $cache ) ) {
			$cache[ $table ] = $table === yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}
		return $cache[ $table ];
	}

	/**
	 * Normalize nullable MySQL dates for JSON.
	 *
	 * @param mixed $date Raw date.
	 * @return string
	 */
	private static function valid_date( $date ) {
		$date = sanitize_text_field( (string) $date );
		return in_array( $date, array( '', '0000-00-00' ), true ) ? '' : $date;
	}

	/**
	 * Format using the configured Yatoon currency.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	private static function format_money( $amount ) {
		return class_exists( 'YATOON_Tax' ) ? YATOON_Tax::format_money( $amount ) : number_format( (float) $amount, 2 );
	}
}
