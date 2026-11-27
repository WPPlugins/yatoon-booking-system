<?php
/**
 * Walk-in queue and turn list.
 *
 * Nail salons run largely on walk-ins and share them out by "turns": whoever
 * has served the fewest customers today, and is free, takes the next one.
 * This screen replaces the paper list at the front desk:
 *
 *  - staff clock in when they arrive; that sets today's turn order;
 *  - the front desk adds walk-ins to a waiting list;
 *  - Yatoon suggests the next technician (free now, can do the services,
 *    no booked appointment in the way, fewest turns), and the desk assigns;
 *  - while a walk-in is in service that technician's time is blocked for
 *    online booking, so the website cannot sell the same chair twice.
 *
 * Walk-ins are not appointments: they are not synchronized to Square or
 * Vagaro and are paid in the salon's usual way.
 *
 * @package Yatoon_Booking_System
 * @since 4.13.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.NonceVerification.Missing -- desk AJAX handlers call self::guard() first (check_ajax_referer() and a capability check); customer check-in handlers call self::public_guard() first (check_ajax_referer() and rate limits).
final class YATOON_Walkins {

	const SCHEMA          = '4.13.0-w5';
	const SCHEMA_OPTION   = 'yatoon_walkins_schema';
	const SETTINGS_OPTION = 'yatoon_walkin_settings';
	const PAGE            = 'yatoon-walkins';
	const NONCE           = 'yatoon_walkins';
	const PUBLIC_NONCE    = 'yatoon_walkin_checkin';
	const SHORTCODE       = 'yatoon_walkin_checkin';
	const MAX_WAITING     = 40;
	const MAX_PHONE_WAITING = 15; // Waiting entries that came from phones, so a flood cannot fill the whole list.
	const MAX_PHONE_HOURLY  = 12; // Phone check-ins accepted per hour at one location.

	/** @var array<string,array>|null In-service blocks for today, per request. */
	private static $busy_cache = null;
	private static $hold_cache = null;
	private static $holds     = array();
	private static $holding   = false;
	private static $preview   = false;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 26 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		foreach ( array( 'state', 'add', 'assign', 'hold', 'finish', 'requeue', 'remove', 'clock', 'adjust', 'settings', 'checkin_mode', 'pair_new', 'unpair' ) as $action ) {
			add_action( 'wp_ajax_yatoon_walkins_' . $action, array( __CLASS__, 'ajax_' . $action ) );
		}
		add_filter( 'yatoon_external_busy_slots', array( __CLASS__, 'busy_slots' ), 20, 4 );
		add_action( 'yatoon_walkins_cleanup', array( __CLASS__, 'cleanup' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( 'wp_ajax_yatoon_walkins_checkin_page', array( __CLASS__, 'ajax_checkin_page' ) );
		// Customer self check-in (signed-in or not).
		foreach ( array( 'checkin', 'status', 'leave', 'summary' ) as $action ) {
			add_action( 'wp_ajax_yatoon_walkin_' . $action, array( __CLASS__, 'public_' . $action ) );
			add_action( 'wp_ajax_nopriv_yatoon_walkin_' . $action, array( __CLASS__, 'public_' . $action ) );
		}
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode' ) );
		// Front-desk tablet: a full-screen page that can be added to the home screen as an app.
		add_action( 'template_redirect', array( __CLASS__, 'pair_page' ), 1 );
		add_action( 'template_redirect', array( __CLASS__, 'preview_page' ), 2 );
		add_action( 'template_redirect', array( __CLASS__, 'kiosk_page' ), 5 );
		add_action( 'wp_ajax_yatoon_walkin_manifest', array( __CLASS__, 'kiosk_manifest' ) );
		add_action( 'init', array( __CLASS__, 'handle_stop' ), 1 );
		add_action( 'wp_ajax_nopriv_yatoon_walkin_manifest', array( __CLASS__, 'kiosk_manifest' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy_text' ) );
	}

	/** Suggested wording for the site's privacy policy page. */
	public static function privacy_policy_text() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				__( 'Yatoon Booking: walk-ins', 'yatoon-booking-system' ),
				'<p>' . esc_html__( 'When a walk-in customer joins the waiting list, we keep their name and, if they give them, an email address or phone number, the services they asked for and the time they checked in. If they choose to be notified, we use that email address (or phone number, when text messages are on) only to tell them about their place in line on that visit. These details are removed 30 days after the visit; an anonymous record of the turn is kept.', 'yatoon-booking-system' ) . ' ' . esc_html__( 'The phone number is also matched to the customer profile with the same number, or a new profile is created, so our team can see past visits and preferences.', 'yatoon-booking-system' ) . '</p>'
			);
		}
	}

	public static function schedule() {
		// An upgrade from an earlier walk-in schema adds the new columns at once,
		// so online blocking and self check-in never wait for the board to open.
		$current = (string) get_option( self::SCHEMA_OPTION, '' );
		if ( '' !== $current && self::SCHEMA !== $current ) {
			self::install();
		}
		if ( self::SCHEMA === get_option( self::SCHEMA_OPTION, '' ) && ! wp_next_scheduled( 'yatoon_walkins_cleanup' ) ) {
			wp_schedule_event( time() + 2 * HOUR_IN_SECONDS, 'daily', 'yatoon_walkins_cleanup' );
		}
	}

	/**
	 * Walk-in names and phone numbers are only needed on the day. After 30
	 * days they are removed; the anonymous rows keep turn history.
	 */
	public static function cleanup() {
		global $wpdb;
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION, '' ) ) {
			return;
		}
		$before = ( new DateTimeImmutable( 'today', yatoon_timezone() ) )->modify( '-30 days' )->format( 'Y-m-d' );
		yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_walkins SET customer_name = '', customer_phone = '', customer_email = '', note = '', public_token = '' WHERE work_date < %s AND (customer_name <> '' OR customer_phone <> '' OR customer_email <> '' OR note <> '' OR public_token <> '')", $before ) );
		yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_walkins SET status = 'left' WHERE work_date < %s AND status IN ('waiting','in_service')", $before ) );
	}

	/* ------------------------------------------------------------------
	 * Schema and settings
	 * ------------------------------------------------------------------ */

	public static function install() {
		if ( self::SCHEMA === get_option( self::SCHEMA_OPTION, '' ) ) {
			return true;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$wpdb->prefix}yatoon_walkins (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			work_date date NOT NULL,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			customer_name varchar(120) NOT NULL DEFAULT '',
			customer_phone varchar(50) NOT NULL DEFAULT '',
			customer_email varchar(100) NOT NULL DEFAULT '',
			service_ids varchar(255) NOT NULL DEFAULT '',
			service_label varchar(255) NOT NULL DEFAULT '',
			duration_minutes int(11) NOT NULL DEFAULT 30,
			requested_staff_id bigint(20) unsigned NOT NULL DEFAULT 0,
			hold_staff_id bigint(20) unsigned NOT NULL DEFAULT 0,
			staff_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'waiting',
			turn_value decimal(4,2) NOT NULL DEFAULT 1.00,
			counts_turn tinyint(1) NOT NULL DEFAULT 1,
			note varchar(255) NOT NULL DEFAULT '',
			checked_in_at datetime NOT NULL,
			started_at datetime NULL DEFAULT NULL,
			expected_end_at datetime NULL DEFAULT NULL,
			finished_at datetime NULL DEFAULT NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			source varchar(12) NOT NULL DEFAULT 'desk',
			public_token varchar(40) NOT NULL DEFAULT '',
			sms_ok tinyint(1) NOT NULL DEFAULT 0,
			notified_next_at datetime NULL DEFAULT NULL,
			notified_ready_at datetime NULL DEFAULT NULL,
			client_id bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY day_status (work_date,status),
			KEY staff_day (staff_id,work_date),
			KEY public_token (public_token)
		) {$charset};" );
		dbDelta( "CREATE TABLE {$wpdb->prefix}yatoon_staff_shifts (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			work_date date NOT NULL,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			staff_id bigint(20) unsigned NOT NULL,
			clock_in_at datetime NULL DEFAULT NULL,
			clock_out_at datetime NULL DEFAULT NULL,
			break_until datetime NULL DEFAULT NULL,
			turn_adjust decimal(6,2) NOT NULL DEFAULT 0.00,
			position int(11) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY day_staff (work_date,location_id,staff_id)
		) {$charset};" );
		$ok = class_exists( 'YATOON_Schema_Verifier' ) ? YATOON_Schema_Verifier::tables_exist( array( 'yatoon_walkins', 'yatoon_staff_shifts' ) ) : true;
		// 4.13.0-w2 adds the self check-in columns to an existing table.
		$ok = $ok && yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_walkins LIKE %s", 'public_token' ) );
		// 4.13.0-w4 links each walk-in to the customer profile with the same phone number.
		$ok = $ok && yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_walkins LIKE %s", 'client_id' ) );
		// 4.13.0-w5 lets the desk choose which team member the waiting line holds time for.
		$ok = $ok && yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_walkins LIKE %s", 'hold_staff_id' ) );
		if ( $ok ) {
			update_option( self::SCHEMA_OPTION, self::SCHEMA, false );
		}
		return $ok;
	}

	public static function settings() {
		$saved = get_option( self::SETTINGS_OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'half_turn_services' => array_values( array_filter( array_map( 'absint', (array) ( $saved['half_turn_services'] ?? array() ) ) ) ),
			'half_turn_below'    => max( 0, round( (float) ( $saved['half_turn_below'] ?? 0 ), 2 ) ),
			// Services kept off the check-in lists, for example extras that are only ever added to a main service.
			'hidden_services'    => array_values( array_filter( array_map( 'absint', (array) ( $saved['hidden_services'] ?? array() ) ) ) ),
			'request_counts'     => ! empty( $saved['request_counts'] ),
			'appointments_count' => ! empty( $saved['appointments_count'] ),
			'block_online'       => ! array_key_exists( 'block_online', $saved ) || ! empty( $saved['block_online'] ),
			// Time the waiting line is expected to use is not offered to online bookings.
			'hold_waiting'       => ! array_key_exists( 'hold_waiting', $saved ) || ! empty( $saved['hold_waiting'] ),
			'default_minutes'    => min( 480, max( 5, absint( $saved['default_minutes'] ?? 30 ) ) ),
			// A customer who checked in and never came, or left without telling the desk, is taken off the list after this many minutes (0 = never).
			'auto_leave_minutes' => min( 600, absint( $saved['auto_leave_minutes'] ?? 90 ) ),
			'self_checkin'       => ! empty( $saved['self_checkin'] ),
			// Who may check in: the paired front-desk tablet only (default), or customers' own phones too.
			'checkin_access'     => 'phones' === ( $saved['checkin_access'] ?? 'tablet' ) ? 'phones' : 'tablet',
			// The tablet shows a welcome screen between customers; a tap starts the check-in.
			'kiosk_welcome'      => ! array_key_exists( 'kiosk_welcome', $saved ) || ! empty( $saved['kiosk_welcome'] ),
			// What the tablet shows across the top: the business logo and/or the business name.
			'kiosk_logo'         => ! array_key_exists( 'kiosk_logo', $saved ) || ! empty( $saved['kiosk_logo'] ),
			// Language buttons and a "book online" QR code on the welcome screen.
			'kiosk_languages'    => ! array_key_exists( 'kiosk_languages', $saved ) || ! empty( $saved['kiosk_languages'] ),
			'kiosk_qr'           => ! array_key_exists( 'kiosk_qr', $saved ) || ! empty( $saved['kiosk_qr'] ),
			'kiosk_name'         => ! array_key_exists( 'kiosk_name', $saved ) || ! empty( $saved['kiosk_name'] ),
			// Seconds of no touching before the tablet clears the form and returns to its start screen.
			'kiosk_timeout'      => min( 600, max( 20, absint( $saved['kiosk_timeout'] ?? 90 ) ) ),
			'next_minutes'       => min( 60, max( 0, absint( $saved['next_minutes'] ?? 10 ) ) ),
			// Email is on unless the salon turns it off; texts cost money, so they start off.
			'notify_email'       => ! array_key_exists( 'notify_email', $saved ) || ! empty( $saved['notify_email'] ),
			'notify_sms'         => ! empty( $saved['notify_sms'] ),
			// A phone number is asked for by default: it links the visit to the customer's profile.
			'require_contact'    => in_array( $saved['require_contact'] ?? 'phone', array( 'none', 'phone', 'one', 'both' ), true ) ? ( $saved['require_contact'] ?? 'phone' ) : 'phone',
			'require_service'    => ! array_key_exists( 'require_service', $saved ) || ! empty( $saved['require_service'] ),
			'fit_before_close'   => ! array_key_exists( 'fit_before_close', $saved ) || ! empty( $saved['fit_before_close'] ),
		);
	}

	/* ------------------------------------------------------------------
	 * Time helpers (site local time, like bookings)
	 * ------------------------------------------------------------------ */

	private static function now() {
		return new DateTimeImmutable( 'now', yatoon_timezone() );
	}

	private static function today() {
		return self::now()->format( 'Y-m-d' );
	}

	private static function mysql( DateTimeImmutable $time ) {
		return $time->format( 'Y-m-d H:i:s' );
	}

	private static function local( $mysql ) {
		if ( empty( $mysql ) || '0000-00-00 00:00:00' === $mysql ) {
			return null;
		}
		try {
			return new DateTimeImmutable( $mysql, yatoon_timezone() );
		} catch ( Exception $e ) {
			return null;
		}
	}

	private static function clock( $mysql ) {
		$time = self::local( $mysql );
		return $time ? wp_date( get_option( 'time_format' ), $time->getTimestamp(), yatoon_timezone() ) : '';
	}

	/* ------------------------------------------------------------------
	 * Online availability: a walk-in in service blocks that technician.
	 * ------------------------------------------------------------------ */

	public static function clear_busy_cache() {
		self::$busy_cache = null;
		self::$hold_cache = null;
	}

	/**
	 * Time the waiting line is expected to use, per team member, so nobody can book online into
	 * the slot a waiting customer was just promised. Worked out from the same estimate the
	 * customer sees. Only today's line, only people who are clocked in.
	 *
	 * @return array staff id => array of array( from timestamp, to timestamp )
	 */
	private static function waiting_holds() {
		if ( null !== self::$hold_cache ) {
			return self::$hold_cache;
		}
		if ( self::$holding ) {
			return array(); // state() is asking; do not loop back into it.
		}
		self::expire_waiting();
		global $wpdb;
		self::$hold_cache = array();
		$locations        = array_map( 'intval', (array) yatoon_db_get_col( $wpdb->prepare( "SELECT DISTINCT location_id FROM {$wpdb->prefix}yatoon_walkins WHERE work_date = %s AND status = 'waiting'", self::today() ) ) );
		if ( ! $locations ) {
			return self::$hold_cache;
		}
		self::$holding = true;
		self::$holds   = array();
		foreach ( $locations as $location_id ) {
			self::state( $location_id );
		}
		self::$holding    = false;
		self::$hold_cache = self::$holds;
		return self::$hold_cache;
	}

	/**
	 * Is this team member held for the walk-in line (or in service) during the window?
	 * Square and Vagaro keep their own availability, which cannot see walk-ins, so their
	 * online slots and bookings ask here before offering or accepting a time.
	 *
	 * @param int               $staff_id Local team member id.
	 * @param DateTimeInterface $start    Start of the requested time.
	 * @param DateTimeInterface $end      End of the requested time.
	 */
	public static function blocks_online( $staff_id, $start, $end ) {
		$staff_id = absint( $staff_id );
		if ( ! $staff_id || ! ( $start instanceof DateTimeInterface ) || ! ( $end instanceof DateTimeInterface ) ) {
			return false;
		}
		$timezone = yatoon_timezone();
		$from     = ( new DateTimeImmutable( '@' . $start->getTimestamp() ) )->setTimezone( $timezone );
		$to       = ( new DateTimeImmutable( '@' . $end->getTimestamp() ) )->setTimezone( $timezone );
		$dates    = array_unique( array( $from->format( 'Y-m-d' ), $to->format( 'Y-m-d' ) ) );
		foreach ( $dates as $date ) {
			foreach ( (array) self::busy_slots( array(), $date, $staff_id, $timezone ) as $busy ) {
				$busy_from = new DateTimeImmutable( (string) $busy->start_time );
				$busy_to   = new DateTimeImmutable( (string) $busy->end_time );
				if ( $from < $busy_to && $to > $busy_from ) {
					return true;
				}
			}
		}
		return false;
	}

	public static function busy_slots( $slots, $date, $staff_id, $timezone = null ) {
		$settings = self::settings();
		if ( ( ! $settings['block_online'] && ! $settings['hold_waiting'] ) || ! $staff_id || self::SCHEMA !== get_option( self::SCHEMA_OPTION, '' ) ) {
			return $slots;
		}
		$timezone = $timezone instanceof DateTimeZone ? $timezone : yatoon_timezone();
		$day      = new DateTimeImmutable( $date, $timezone );
		$day_end  = $day->modify( '+1 day' );
		$windows  = array();
		if ( $settings['block_online'] ) {
			if ( null === self::$busy_cache ) {
				global $wpdb;
				self::$busy_cache = array();
				$rows             = yatoon_db_get_results( $wpdb->prepare( "SELECT staff_id, started_at, expected_end_at FROM {$wpdb->prefix}yatoon_walkins WHERE status = 'in_service' AND work_date >= %s", ( new DateTimeImmutable( 'yesterday', yatoon_timezone() ) )->format( 'Y-m-d' ) ) );
				foreach ( (array) $rows as $row ) {
					$from = self::local( $row->started_at );
					$to   = self::local( $row->expected_end_at );
					if ( $from && $to && $to > $from ) {
						self::$busy_cache[ (int) $row->staff_id ][] = array( $from, $to );
					}
				}
			}
			$windows = self::$busy_cache[ (int) $staff_id ] ?? array();
		}
		if ( $settings['hold_waiting'] ) {
			foreach ( self::waiting_holds()[ (int) $staff_id ] ?? array() as list( $from, $to, , , $walkin_id ) ) {
				$windows[] = array( ( new DateTimeImmutable( '@' . (int) $from ) )->setTimezone( $timezone ), ( new DateTimeImmutable( '@' . (int) $to ) )->setTimezone( $timezone ), $walkin_id );
			}
		}
		foreach ( $windows as $window ) {
			list( $from, $to ) = $window;
			if ( $from < $day_end && $to > $day ) {
				$slots[] = (object) array(
					'start_time' => $from->setTimezone( $timezone )->format( 'c' ),
					'end_time'   => $to->setTimezone( $timezone )->format( 'c' ),
					'external'   => 'walkin',
					'walkin_hold_id' => $window[2] ?? 0,
				);
			}
		}
		return $slots;
	}

	/* ------------------------------------------------------------------
	 * Data
	 * ------------------------------------------------------------------ */

	private static function staff_rows() {
		global $wpdb;
		return (array) yatoon_db_get_results( "SELECT id, name, calendar_color FROM {$wpdb->prefix}yatoon_staff WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC" );
	}

	/**
	 * Active services. With $pickable, the ones the salon hid from the walk-in lists are left out; without it
	 * every service is returned so existing walk-ins and turn counts keep working.
	 */
	private static function service_rows( $pickable = false ) {
		global $wpdb;
		$table  = $wpdb->prefix . 'yatoon_services';
		$addon  = yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'is_addon_only' ) ) ? ' AND is_addon_only = 0' : ''; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		$rows   = (array) yatoon_db_get_results( "SELECT id, name, duration_minutes, price FROM {$table} WHERE is_active = 1{$addon} ORDER BY sort_order ASC, name ASC LIMIT 300" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name and fixed fragment.
		if ( $pickable ) {
			$hidden = self::settings()['hidden_services'];
			if ( $hidden ) {
				$rows = array_values( array_filter( $rows, static function ( $row ) use ( $hidden ) {
					return ! in_array( (int) $row->id, $hidden, true );
				} ) );
			}
		}
		return $rows;
	}

	/**
	 * Choices inside one service (length, style, add-ons), grouped the way the booking page groups them.
	 * Empty when the service has none.
	 */
	private static function option_groups( $service_id ) {
		static $cache = array();
		$service_id = absint( $service_id );
		if ( isset( $cache[ $service_id ] ) ) {
			return $cache[ $service_id ];
		}
		$out = array();
		if ( function_exists( 'yatoon_available_options' ) && function_exists( 'yatoon_option_group_meta' ) && function_exists( 'yatoon_option_group_config' ) ) {
			global $wpdb;
			$rows   = yatoon_available_options( (array) yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id = %d ORDER BY sort_order, id", $service_id ) ) );
			$config = yatoon_option_group_config( $service_id );
			foreach ( $rows as $row ) {
				$meta = yatoon_option_group_meta( $row, $config );
				$key  = (string) $meta['option_group_id'];
				$add  = 'Add-on' === (string) $row->group_name;
				if ( ! isset( $out[ $key ] ) ) {
					$out[ $key ] = array(
						'id'       => $key,
						'label'    => (string) $meta['option_group_label'],
						'single'   => 'single' === $meta['selection_mode'],
						'required' => ! empty( $meta['group_required'] ),
						'min'      => (int) $meta['group_min'],
						'max'      => (int) $meta['group_max'],
						'add'      => $add,
						'options'  => array(),
					);
				}
				$out[ $key ]['options'][] = array(
					'id'      => (int) $row->id,
					'name'    => (string) $row->name,
					'minutes' => max( 0, (int) $row->duration_minutes ),
					'on'      => ! empty( $meta['default_selected'] ),
				);
			}
			// The main choice comes first, add-ons after it.
			uasort( $out, static function ( $a, $b ) {
				return (int) $a['add'] <=> (int) $b['add'];
			} );
		}
		return $cache[ $service_id ] = array_values( $out );
	}

	/**
	 * Checks the chosen options of every chosen service and works out the visit length and label.
	 *
	 * @param array  $by_service Services keyed by id.
	 * @param array  $ids        Chosen service ids.
	 * @param string $raw        JSON object: service id => option ids.
	 * @return array|WP_Error    array( minutes, labels )
	 */
	private static function resolve_visit( array $by_service, array $ids, $raw ) {
		global $wpdb;
		$choices = is_string( $raw ) ? json_decode( $raw, true ) : array();
		$choices = is_array( $choices ) ? $choices : array();
		$minutes = 0;
		$labels  = array();
		foreach ( $ids as $id ) {
			$service  = $by_service[ $id ];
			$duration = max( 5, (int) $service->duration_minutes );
			$label    = (string) $service->name;
			$selected = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $choices[ $id ] ?? array() ) ) ) ) );
			if ( function_exists( 'yatoon_validate_service_options' ) && function_exists( 'yatoon_option_totals' ) ) {
				$check = yatoon_validate_service_options( $id, $selected );
				if ( is_wp_error( $check ) ) {
					if ( in_array( $check->get_error_code(), array( 'required_option_group', 'option_group_limit' ), true ) ) {
						/* translators: %s: service name. */
						return new WP_Error( 'option', sprintf( __( 'Please choose an option for %s.', 'yatoon-booking-system' ), $label ) );
					}
					return $check;
				}
				if ( $selected ) {
					$marks = implode( ',', array_fill( 0, count( $selected ), '%d' ) );
					$rows  = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id = %d AND id IN ({$marks}) ORDER BY sort_order, id", ...array_merge( array( $id ), $selected ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
					$total    = yatoon_option_totals( 0, $duration, $rows );
					$duration = max( 5, (int) $total['duration'] );
					$names    = function_exists( 'yatoon_visible_option_names' ) ? yatoon_visible_option_names( wp_list_pluck( $rows, 'name' ) ) : wp_list_pluck( $rows, 'name' );
					if ( $names ) {
						$label .= ' (' . implode( ', ', $names ) . ')';
					}
				}
			}
			$minutes += $duration;
			$labels[] = $label;
		}
		return array( $minutes, $labels );
	}

	/** 0.5 when every chosen service is a half turn, otherwise 1. */
	private static function turn_value( array $service_ids, array $services_by_id ) {
		if ( ! $service_ids ) {
			return 1.0;
		}
		$settings = self::settings();
		foreach ( $service_ids as $id ) {
			$service = $services_by_id[ $id ] ?? null;
			$half    = in_array( (int) $id, $settings['half_turn_services'], true )
				|| ( $service && $settings['half_turn_below'] > 0 && (float) $service->price > 0 && (float) $service->price < $settings['half_turn_below'] );
			if ( ! $half ) {
				return 1.0;
			}
		}
		return 0.5;
	}

	private static function location_id() {
		$id = absint( wp_unslash( $_REQUEST['location_id'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- callers verify the nonce first; this only scopes the board.
		return $id;
	}

	/**
	 * Takes waiting customers off the list once they have waited longer than the salon allows, so
	 * someone who never came (or left without telling the desk) does not hold a team member's time,
	 * or block online booking, all day. Runs whenever the board or the held time is read.
	 */
	private static function expire_waiting() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done    = true;
		$minutes = (int) self::settings()['auto_leave_minutes'];
		if ( $minutes < 1 ) {
			return;
		}
		global $wpdb;
		$now = self::now();
		yatoon_db_query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}yatoon_walkins SET status = 'left', finished_at = %s WHERE work_date = %s AND status = 'waiting' AND checked_in_at <= %s",
			self::mysql( $now ),
			self::today(),
			self::mysql( $now->modify( '-' . $minutes . ' minutes' ) )
		) );
	}

	/** Full board for one day and location. */
	public static function state( $location_id = 0 ) {
		global $wpdb;
		self::expire_waiting();
		$location_id = absint( $location_id );
		$today       = self::today();
		$now         = self::now();
		$settings    = self::settings();
		$services    = self::service_rows();
		$by_service  = array();
		foreach ( $services as $service ) {
			$by_service[ (int) $service->id ] = $service;
		}
		$staff_rows = self::staff_rows();
		$staff_name = array();
		foreach ( $staff_rows as $member ) {
			$staff_name[ (int) $member->id ] = (string) $member->name;
		}
		$walkins = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_walkins WHERE work_date = %s AND location_id = %d ORDER BY checked_in_at ASC, id ASC", $today, $location_id ) );
		$shifts  = array();
		foreach ( (array) yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_staff_shifts WHERE work_date = %s AND location_id = %d", $today, $location_id ) ) as $shift ) {
			$shifts[ (int) $shift->staff_id ] = $shift;
		}

		// Turns and last turn per employee.
		$turns     = array();
		$last_turn = array();
		$busy      = array();
		foreach ( $walkins as $walkin ) {
			$sid = (int) $walkin->staff_id;
			if ( ! $sid || ! in_array( $walkin->status, array( 'in_service', 'done' ), true ) ) {
				continue;
			}
			if ( (int) $walkin->counts_turn ) {
				$turns[ $sid ] = ( $turns[ $sid ] ?? 0 ) + (float) $walkin->turn_value;
			}
			$last_turn[ $sid ] = max( (string) ( $last_turn[ $sid ] ?? '' ), (string) $walkin->started_at );
			if ( 'in_service' === $walkin->status ) {
				$busy[ $sid ] = max( (string) ( $busy[ $sid ] ?? '' ), (string) $walkin->expected_end_at );
			}
		}

		// Today's appointments: who is with a client now, and who has one coming up.
		$skip      = function_exists( 'yatoon_non_occupying_statuses' ) ? yatoon_non_occupying_statuses() : array( 'cancelled', 'no_show' );
		$skip[]    = 'completed';
		$marks     = implode( ',', array_fill( 0, count( $skip ), '%s' ) );
		$day_end   = ( new DateTimeImmutable( $today, yatoon_timezone() ) )->modify( '+1 day' )->format( 'Y-m-d H:i:s' );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- internal table name; one %s placeholder per fixed status, filled by the merged array.
		$bookings  = (array) yatoon_db_get_results( $wpdb->prepare(
			"SELECT staff_id, service_id, start_time, end_time FROM {$wpdb->prefix}yatoon_bookings WHERE staff_id > 0 AND start_time >= %s AND start_time < %s AND status NOT IN ({$marks}) ORDER BY start_time ASC",
			array_merge( array( $today . ' 00:00:00', $day_end ), $skip )
		) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$next_appt = array();
		$later     = array(); // Appointments still to come, per team member, for wait estimates.
		$now_sql   = self::mysql( $now );
		foreach ( $bookings as $booking ) {
			$sid = (int) $booking->staff_id;
			if ( $booking->start_time <= $now_sql && $booking->end_time > $now_sql ) {
				$busy[ $sid ] = max( (string) ( $busy[ $sid ] ?? '' ), (string) $booking->end_time );
			} elseif ( $booking->start_time > $now_sql && ! isset( $next_appt[ $sid ] ) ) {
				$next_appt[ $sid ] = (string) $booking->start_time;
			}
			if ( $booking->start_time > $now_sql ) {
				$later[ $sid ][] = array( (string) $booking->start_time, (string) $booking->end_time );
			}
			if ( $settings['appointments_count'] && $booking->start_time <= $now_sql ) {
				$turns[ $sid ] = ( $turns[ $sid ] ?? 0 ) + self::turn_value( array( (int) $booking->service_id ), $by_service );
			}
		}

		$staff = array();
		foreach ( $staff_rows as $member ) {
			$sid      = (int) $member->id;
			$shift    = $shifts[ $sid ] ?? null;
			$in       = $shift && ! empty( $shift->clock_in_at ) && empty( $shift->clock_out_at );
			$on_break = $in && ! empty( $shift->break_until ) && $shift->break_until > $now_sql;
			$count    = ( $turns[ $sid ] ?? 0 ) + ( $shift ? (float) $shift->turn_adjust : 0 );
			$staff[]  = array(
				'id'          => $sid,
				'name'        => (string) $member->name,
				'color'       => (string) $member->calendar_color,
				'clocked_in'  => $in,
				'clocked_out' => $shift && ! empty( $shift->clock_out_at ),
				'clock_in'    => $shift ? self::clock( $shift->clock_in_at ) : '',
				'on_break'    => $on_break,
				'break_until' => $on_break ? self::clock( $shift->break_until ) : '',
				'turns'       => round( $count, 2 ),
				'busy'        => isset( $busy[ $sid ] ),
				'busy_until'  => isset( $busy[ $sid ] ) ? self::clock( $busy[ $sid ] ) : '',
				'next_appt'   => isset( $next_appt[ $sid ] ) ? self::clock( $next_appt[ $sid ] ) : '',
				'_next_raw'   => $next_appt[ $sid ] ?? '',
				'_free_raw'   => max( $now_sql, (string) ( $busy[ $sid ] ?? '' ), $on_break ? (string) $shift->break_until : '' ),
				'_last'       => (string) ( $last_turn[ $sid ] ?? '' ),
				'_position'   => $shift ? (int) $shift->position : PHP_INT_MAX,
			);
		}
		// Turn order: fewest turns, then longest since the last turn, then who clocked in first.
		usort( $staff, static function ( $a, $b ) {
			if ( $a['clocked_in'] !== $b['clocked_in'] ) {
				return $a['clocked_in'] ? -1 : 1;
			}
			if ( abs( $a['turns'] - $b['turns'] ) > 0.001 ) {
				return $a['turns'] < $b['turns'] ? -1 : 1;
			}
			if ( $a['_last'] !== $b['_last'] ) {
				return strcmp( $a['_last'], $b['_last'] );
			}
			return $a['_position'] <=> $b['_position'];
		} );

		$queue      = array();
		$in_service = array();
		$done       = 0;
		$reserved   = array(); // Each waiting customer is pointed at a different free technician.
		foreach ( $walkins as $walkin ) {
			$ids   = array_values( array_filter( array_map( 'absint', explode( ',', (string) $walkin->service_ids ) ) ) );
			$entry = array(
				'id'         => (int) $walkin->id,
				'name'       => (string) $walkin->customer_name,
				'phone'      => (string) $walkin->customer_phone,
				'services'   => (string) $walkin->service_label,
				'minutes'    => (int) $walkin->duration_minutes,
				'note'       => (string) $walkin->note,
				'requested'  => (int) $walkin->requested_staff_id,
				'hold'       => (int) ( $walkin->hold_staff_id ?? 0 ),
				'requested_name' => $staff_name[ (int) $walkin->requested_staff_id ] ?? '',
				'source'     => (string) ( $walkin->source ?? 'desk' ),
				'sms'        => ! empty( $walkin->sms_ok ) && '' !== (string) $walkin->customer_phone,
				'email'      => '' !== (string) ( $walkin->customer_email ?? '' ),
				'client'     => in_array( $walkin->status, array( 'waiting', 'in_service' ), true ) ? self::client_summary( (int) ( $walkin->client_id ?? 0 ), (int) $walkin->id ) : null,
			);
			$entry['notify'] = self::wants_notice( $walkin );
			if ( 'waiting' === $walkin->status ) {
				$checked          = self::local( $walkin->checked_in_at );
				$entry['wait']    = $checked ? max( 0, (int) floor( ( $now->getTimestamp() - $checked->getTimestamp() ) / 60 ) ) : 0;
				$entry['checked'] = self::clock( $walkin->checked_in_at );
				// A person the customer asked for, or the one the desk chose under "Hold for", is who the walk-in is pointed at.
				$entry['suggest'] = self::suggest( $ids, (int) $walkin->duration_minutes, (int) $walkin->requested_staff_id ? (int) $walkin->requested_staff_id : (int) ( $walkin->hold_staff_id ?? 0 ), $staff, $now, $location_id, $reserved );
				if ( $entry['suggest'] && in_array( $entry['suggest']['reason'], array( 'next', 'requested' ), true ) ) {
					$reserved[] = (int) $entry['suggest']['staff_id'];
				}
				$entry['_ids']    = $ids;
				$queue[]          = $entry;
			} elseif ( 'in_service' === $walkin->status ) {
				$entry['staff_id']   = (int) $walkin->staff_id;
				$entry['staff_name'] = $staff_name[ (int) $walkin->staff_id ] ?? '';
				$entry['started']    = self::clock( $walkin->started_at );
				$entry['ends']       = self::clock( $walkin->expected_end_at );
				$entry['overdue']    = (string) $walkin->expected_end_at < $now_sql;
				$in_service[]        = $entry;
			} elseif ( 'done' === $walkin->status ) {
				$done++;
			}
		}
		$queue = self::estimate_waits( $queue, $staff, $later, $now, $location_id );
		foreach ( $staff as &$member ) {
			unset( $member['_next_raw'], $member['_free_raw'], $member['_last'], $member['_position'] );
		}
		unset( $member );

		$locations = array();
		if ( class_exists( 'YATOON_Locations' ) ) {
			foreach ( (array) YATOON_Locations::get_all( true ) as $location ) {
				$locations[] = array( 'id' => (int) $location->id, 'name' => (string) $location->name );
			}
		}

		return array(
			'date'        => wp_date( get_option( 'date_format' ), $now->getTimestamp(), yatoon_timezone() ),
			'time'        => wp_date( get_option( 'time_format' ), $now->getTimestamp(), yatoon_timezone() ),
			'location_id' => $location_id,
			'locations'   => count( $locations ) > 1 ? $locations : array(),
			'queue'       => $queue,
			'in_service'  => $in_service,
			'done'        => $done,
			'staff'       => $staff,
			'services'    => array_map( static function ( $service ) {
				return array( 'id' => (int) $service->id, 'name' => (string) $service->name, 'minutes' => (int) $service->duration_minutes, 'groups' => self::option_groups( (int) $service->id ) );
			}, self::service_rows( true ) ),
			// Every service, for the settings lists.
			'all_services' => array_map( static function ( $service ) {
				return array( 'id' => (int) $service->id, 'name' => (string) $service->name );
			}, $services ),
			'settings'    => $settings,
			'can_settings'=> class_exists( 'YATOON_Access' ) && YATOON_Access::can( 'yatoon_manage_settings' ),
			'checkin'     => array(
				'url'         => self::checkin_url(),
				// Paired tablets are listed for people who manage settings.
				'devices'     => class_exists( 'YATOON_Access' ) && YATOON_Access::can( 'yatoon_manage_settings' ) ? self::device_rows() : array(),
				'access'      => $settings['checkin_access'],
				'sms'         => self::sms_available(),
				'sms_capable' => self::sms_installed(),
				'email'       => self::email_available(),
			),
		);
	}

	/**
	 * Rough wait for each customer in line.
	 *
	 * Plays the line forward: each customer goes, in order, to whoever who can
	 * do their services will be free first (or the person they asked for),
	 * fitting around booked appointments. Good enough to tell a customer
	 * "about 20 minutes"; the desk still decides who takes whom.
	 *
	 * @param array $queue Waiting entries in line order (with '_ids').
	 * @param array $staff Staff from state(), with '_free_raw'.
	 * @param array $later Upcoming appointments per staff id: [ [start, end], ... ].
	 * @return array Queue with 'position' and 'eta' (minutes, or null when no one is clocked in).
	 */
	private static function estimate_waits( array $queue, array $staff, array $later, DateTimeImmutable $now, $location_id ) {
		$free  = array();
		$names = array();
		foreach ( $staff as $member ) {
			$names[ (int) $member['id'] ] = (string) $member['name'];
			if ( $member['clocked_in'] ) {
				$moment = self::local( $member['_free_raw'] );
				$free[ (int) $member['id'] ] = $moment ? max( $now->getTimestamp(), $moment->getTimestamp() ) : $now->getTimestamp();
			}
		}
		$appts = array();
		foreach ( $later as $sid => $rows ) {
			foreach ( $rows as list( $start, $end ) ) {
				$from = self::local( $start );
				$to   = self::local( $end );
				if ( $from && $to ) {
					$appts[ (int) $sid ][] = array( $from->getTimestamp(), $to->getTimestamp() );
				}
			}
		}
		$can = array();
		foreach ( $queue as $index => &$entry ) {
			$entry['position'] = $index + 1;
			$entry['eta']      = null;
			$entry['holding']  = null;
			$seconds           = max( 5, (int) $entry['minutes'] ) * MINUTE_IN_SECONDS;
			$best              = null;
			$best_sid          = 0;
			foreach ( $free as $sid => $from ) {
				$only = (int) $entry['requested'] ? (int) $entry['requested'] : (int) ( $entry['hold'] ?? 0 );
				if ( $only && $sid !== $only ) {
					continue;
				}
				foreach ( $entry['_ids'] as $service_id ) {
					$key = $service_id . ':' . $sid;
					if ( ! isset( $can[ $key ] ) ) {
						$can[ $key ] = ! class_exists( 'YATOON_Business_Hours' ) || YATOON_Business_Hours::staff_can_perform_service( $service_id, $sid, null, null, $location_id );
					}
					if ( ! $can[ $key ] ) {
						continue 2;
					}
				}
				$start = $from;
				foreach ( $appts[ $sid ] ?? array() as list( $a_start, $a_end ) ) {
					if ( $start + $seconds <= $a_start ) {
						break;
					}
					if ( $a_end > $start ) {
						$start = $a_end;
					}
				}
				if ( null === $best || $start < $best ) {
					$best     = $start;
					$best_sid = $sid;
				}
			}
			if ( null !== $best ) {
				$free[ $best_sid ] = $best + $seconds;
				$tf                = (string) get_option( 'time_format', 'g:i a' );
				$zone              = yatoon_timezone();
				$entry['holding']  = array(
					'staff_id' => $best_sid,
					'name'     => $names[ $best_sid ] ?? '',
					'from'     => wp_date( $tf, $best, $zone ),
					'to'       => wp_date( $tf, $best + $seconds, $zone ),
					'fixed'    => (bool) ( (int) $entry['requested'] ? (int) $entry['requested'] : (int) ( $entry['hold'] ?? 0 ) ),
				);
				self::$holds[ $best_sid ][] = array( $best, $best + $seconds, (string) $entry['name'], (string) $entry['services'], (int) $entry['id'] );
				$minutes           = max( 0, (int) ceil( ( $best - $now->getTimestamp() ) / 60 ) );
				$entry['eta']      = $minutes > 0 ? (int) ( ceil( $minutes / 5 ) * 5 ) : 0;
			}
			unset( $entry['_ids'] );
		}
		unset( $entry );
		return $queue;
	}

	/**
	 * Who should take this walk-in.
	 *
	 * @param array $ordered  Staff in turn order (from state()).
	 * @param int[] $reserved Staff already suggested for customers ahead in the line.
	 * @return array|null { staff_id, name, reason }
	 */
	private static function suggest( array $service_ids, $minutes, $requested, array $ordered, DateTimeImmutable $now, $location_id, array $reserved = array() ) {
		$finish = self::mysql( $now->modify( '+' . max( 5, (int) $minutes ) . ' minutes' ) );
		foreach ( $ordered as $member ) {
			if ( $requested && (int) $member['id'] !== $requested ) {
				continue;
			}
			// Already suggested for someone ahead in the line.
			if ( ! $requested && in_array( (int) $member['id'], $reserved, true ) ) {
				continue;
			}
			if ( ! $member['clocked_in'] ) {
				return $requested ? array( 'staff_id' => (int) $member['id'], 'name' => $member['name'], 'reason' => 'not_in' ) : null;
			}
			if ( $member['on_break'] || $member['busy'] ) {
				if ( $requested ) {
					return array( 'staff_id' => (int) $member['id'], 'name' => $member['name'], 'reason' => 'busy' );
				}
				continue;
			}
			foreach ( $service_ids as $service_id ) {
				if ( class_exists( 'YATOON_Business_Hours' ) && ! YATOON_Business_Hours::staff_can_perform_service( $service_id, (int) $member['id'], null, null, $location_id ) ) {
					if ( $requested ) {
						return array( 'staff_id' => (int) $member['id'], 'name' => $member['name'], 'reason' => 'service' );
					}
					continue 2;
				}
			}
			if ( '' !== $member['_next_raw'] && $member['_next_raw'] < $finish ) {
				if ( $requested ) {
					return array( 'staff_id' => (int) $member['id'], 'name' => $member['name'], 'reason' => 'appointment' );
				}
				continue;
			}
			return array( 'staff_id' => (int) $member['id'], 'name' => $member['name'], 'reason' => $requested ? 'requested' : 'next' );
		}
		return null;
	}

	/* ------------------------------------------------------------------
	 * AJAX
	 * ------------------------------------------------------------------ */

	private static function guard( $cap = 'yatoon_manage_bookings' ) {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( $cap ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ), 403 );
		}
		if ( ! self::install() ) {
			wp_send_json_error( array( 'message' => __( 'The walk-in list could not be prepared. Please try again.', 'yatoon-booking-system' ) ) );
		}
	}

	private static function respond( $message = '' ) {
		$state = self::state( self::location_id() );
		self::notify_next( $state );
		wp_send_json_success( array( 'state' => $state, 'message' => $message ) );
	}

	private static function walkin( $id ) {
		global $wpdb;
		return yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_walkins WHERE id = %d", absint( $id ) ) );
	}

	private static function shift( $staff_id, $location_id ) {
		global $wpdb;
		return yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_staff_shifts WHERE work_date = %s AND location_id = %d AND staff_id = %d", self::today(), absint( $location_id ), absint( $staff_id ) ) );
	}

	public static function ajax_state() {
		self::guard();
		self::respond();
	}

	public static function ajax_add() {
		self::guard();
		global $wpdb;
		$name = sanitize_text_field( wp_unslash( $_POST['customer_name'] ?? '' ) );
		if ( '' === $name ) {
			wp_send_json_error( array( 'message' => __( 'Enter the customer’s name.', 'yatoon-booking-system' ) ) );
		}
		$by_service = array();
		foreach ( self::service_rows( true ) as $service ) {
			$by_service[ (int) $service->id ] = $service;
		}
		$ids = array();
		foreach ( array_map( 'absint', (array) wp_unslash( $_POST['service_ids'] ?? array() ) ) as $id ) {
			$id = absint( $id );
			if ( isset( $by_service[ $id ] ) && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		$ids      = array_slice( $ids, 0, 8 );
		if ( ! $ids && $by_service && self::settings()['require_service'] ) {
			wp_send_json_error( array( 'message' => __( 'Choose a service, so the wait can be planned.', 'yatoon-booking-system' ) ) );
		}
		$visit    = self::resolve_visit( $by_service, $ids, (string) wp_unslash( $_POST['options'] ?? '' ) );
		if ( is_wp_error( $visit ) ) {
			wp_send_json_error( array( 'message' => $visit->get_error_message() ) );
		}
		list( $minutes, $labels ) = $visit;
		$settings  = self::settings();
		$minutes   = $minutes ? min( 600, $minutes ) : $settings['default_minutes'];
		$requested = absint( wp_unslash( $_POST['requested_staff_id'] ?? 0 ) );
		$guests    = min( 6, max( 1, absint( wp_unslash( $_POST['guests'] ?? 1 ) ) ) );
		$now       = self::mysql( self::now() );
		$phone     = self::clean_phone( wp_unslash( $_POST['customer_phone'] ?? '' ), false );
		if ( is_wp_error( $phone ) ) {
			wp_send_json_error( array( 'message' => $phone->get_error_message() ) );
		}
		$sms_ok    = ! empty( $_POST['sms'] ) && '' !== $phone && self::sms_available();
		$email     = self::clean_email( wp_unslash( $_POST['customer_email'] ?? '' ) );
		$client_id = self::link_client( $name, $phone, $email );
		for ( $i = 1; $i <= $guests; $i++ ) {
			yatoon_db_insert( $wpdb->prefix . 'yatoon_walkins', array(
				'work_date'          => self::today(),
				'location_id'        => self::location_id(),
				'customer_name'      => $guests > 1 ? sprintf( '%1$s (%2$d/%3$d)', $name, $i, $guests ) : $name,
				'customer_phone'     => $phone,
				'customer_email'     => 1 === $i ? $email : '', // One message per party, to the person who checked in.
				'sms_ok'             => 1 === $i && $sms_ok ? 1 : 0,
				'service_ids'        => implode( ',', $ids ),
				'service_label'      => substr( implode( ', ', $labels ), 0, 255 ),
				'duration_minutes'   => $minutes,
				'requested_staff_id' => 1 === $i ? $requested : 0,
				'turn_value'         => self::turn_value( $ids, $by_service ),
				'note'               => substr( sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) ), 0, 255 ),
				'checked_in_at'      => $now,
				'created_by'         => get_current_user_id(),
				'client_id'          => 1 === $i ? $client_id : 0,
			) );
		}
		self::respond( __( 'Added to the waiting list.', 'yatoon-booking-system' ) );
	}

	/** The desk picks which team member the line holds time for (0 = automatic). */
	public static function ajax_hold() {
		self::guard();
		global $wpdb;
		$location_id = self::location_id();
		$walkin      = self::walkin( absint( wp_unslash( $_POST['walkin_id'] ?? 0 ) ) );
		$staff_id    = absint( wp_unslash( $_POST['staff_id'] ?? 0 ) );
		if ( ! $walkin || 'waiting' !== $walkin->status || (int) $walkin->location_id !== $location_id ) {
			wp_send_json_error( array( 'message' => __( 'This walk-in was already assigned. The list has been refreshed.', 'yatoon-booking-system' ), 'state' => self::state( $location_id ) ) );
		}
		if ( $staff_id ) {
			$known = false;
			foreach ( self::staff_rows() as $member ) {
				$known = $known || (int) $member->id === $staff_id;
			}
			if ( ! $known ) {
				wp_send_json_error( array( 'message' => __( 'Choose a team member.', 'yatoon-booking-system' ) ) );
			}
			foreach ( array_filter( array_map( 'absint', explode( ',', (string) $walkin->service_ids ) ) ) as $service_id ) {
				if ( class_exists( 'YATOON_Business_Hours' ) && ! YATOON_Business_Hours::staff_can_perform_service( $service_id, $staff_id, null, null, $location_id ) ) {
					wp_send_json_error( array( 'message' => __( 'That team member does not do this service.', 'yatoon-booking-system' ), 'state' => self::state( $location_id ) ) );
				}
			}
		}
		yatoon_db_update( $wpdb->prefix . 'yatoon_walkins', array( 'hold_staff_id' => $staff_id ), array( 'id' => (int) $walkin->id ) );
		if ( class_exists( 'YATOON_Business_Hours' ) ) {
			YATOON_Business_Hours::clear_external_busy_cache();
		}
		self::clear_busy_cache();
		self::respond();
	}

	/**
	 * Held time for the staff app, by date, as faint blocks on the schedule.
	 *
	 * @param int $only_staff Show only this team member's holds (0 = everyone).
	 * @return array date => list of { staff_id, start_time, end_time (ms), name, services, label }
	 */
	public static function staff_holds( $only_staff = 0 ) {
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION, '' ) || ! self::settings()['hold_waiting'] ) {
			return array();
		}
		$out  = array();
		$zone = yatoon_timezone();
		foreach ( self::waiting_holds() as $sid => $rows ) {
			if ( $only_staff && (int) $sid !== (int) $only_staff ) {
				continue;
			}
			foreach ( $rows as $row ) {
				$out[ wp_date( 'Y-m-d', $row[0], $zone ) ][] = array(
					'staff_id'   => (int) $sid,
					'start_time' => (int) $row[0] * 1000,
					'end_time'   => (int) $row[1] * 1000,
					'name'       => (string) $row[2],
					'services'   => (string) $row[3],
					'walkin_id'  => (int) ( $row[4] ?? 0 ),
					'label'      => __( 'Holding for a walk-in', 'yatoon-booking-system' ),
				);
			}
		}
		return $out;
	}

	public static function ajax_assign() {
		self::guard();
		$location_id = self::location_id();
		$walkin_id   = absint( wp_unslash( $_POST['walkin_id'] ?? 0 ) );
		$staff_id    = absint( wp_unslash( $_POST['staff_id'] ?? 0 ) );
		$result      = self::assign( $walkin_id, $staff_id, $location_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message(), 'state' => self::state( $location_id ) ) );
		}
		self::respond();
	}

	private static function assign( $walkin_id, $staff_id, $location_id ) {
		global $wpdb;
		$walkin  = self::walkin( $walkin_id );
		$start   = self::now();
		$changed = new WP_Error( 'walkin_changed', __( 'This walk-in was already assigned. The list has been refreshed.', 'yatoon-booking-system' ) );
		if ( ! $walkin || 'waiting' !== $walkin->status || (int) $walkin->location_id !== $location_id || $walkin->work_date !== $start->format( 'Y-m-d' ) ) {
			return $changed;
		}
		$seconds = max( 5, (int) $walkin->duration_minutes ) * MINUTE_IN_SECONDS;
		$end     = $start->setTimestamp( $start->getTimestamp() + $seconds );
		$locks   = YATOON_Booking_Lock::acquire( $start, $end );
		if ( ! $locks ) {
			return YATOON_Booking_Lock::failure_wp_error();
		}
		try {
			$walkin = self::walkin( $walkin_id );
			$now    = self::now();
			$finish = $now->setTimestamp( $now->getTimestamp() + $seconds );
			if ( ! $walkin || 'waiting' !== $walkin->status || (int) $walkin->location_id !== $location_id || $walkin->work_date !== $now->format( 'Y-m-d' ) ) {
				return $changed;
			}
			if ( $finish->format( 'Y-m-d' ) !== $end->format( 'Y-m-d' ) ) {
				return new WP_Error( 'walkin_day_changed', __( 'That calendar is being updated. Please try again.', 'yatoon-booking-system' ) );
			}
			$shift = self::shift( $staff_id, $location_id );
			YATOON_Business_Hours::clear_external_busy_cache();
			if ( ! self::can_assign( $walkin, $staff_id, $now, $finish, $shift ) ) {
				return new WP_Error( 'walkin_staff_unavailable', __( 'That team member is unavailable for this walk-in. Choose another team member.', 'yatoon-booking-system' ) );
			}
			foreach ( $locks as $lock ) {
				if ( ! YATOON_Booking_Lock::owns_lock( $lock ) ) {
					return new WP_Error( 'walkin_lock_lost', __( 'That calendar is being updated. Please try again.', 'yatoon-booking-system' ) );
				}
			}
			$counts = (int) $walkin->requested_staff_id !== $staff_id || self::settings()['request_counts'];
			$updated = yatoon_db_query( $wpdb->prepare(
				"UPDATE {$wpdb->prefix}yatoon_walkins SET status = 'in_service', staff_id = %d, counts_turn = %d, started_at = %s, expected_end_at = %s WHERE id = %d AND status = 'waiting'",
				$staff_id, $counts ? 1 : 0, self::mysql( $now ), self::mysql( $finish ), $walkin_id
			) );
			if ( ! $updated ) {
				return $changed;
			}
			// A successful manual assignment also clocks in the employee when necessary.
			if ( ! $shift || empty( $shift->clock_in_at ) || ! empty( $shift->clock_out_at ) ) {
				self::clock_in( $staff_id, $location_id );
			}
			self::notify_ready( $walkin_id, $staff_id );
			return true;
		} finally {
			YATOON_Booking_Lock::release( $locks );
		}
	}

	private static function can_assign( $walkin, $staff_id, DateTimeImmutable $start, DateTimeImmutable $end, $shift ) {
		global $wpdb;
		$location_id = (int) $walkin->location_id;
		if ( ! yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE id = %d AND is_active = 1 AND is_bookable = 1", $staff_id ) ) ) {
			return false;
		}
		if ( $shift && empty( $shift->clock_out_at ) && (string) $shift->break_until > self::mysql( $start ) ) {
			return false;
		}
		if ( $location_id && class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::works_at_location( $staff_id, $location_id ) ) {
			return false;
		}
		foreach ( array_filter( array_map( 'absint', explode( ',', (string) $walkin->service_ids ) ) ) as $service_id ) {
			if ( ! YATOON_Business_Hours::staff_can_perform_service( $service_id, $staff_id, $start, $end, $location_id ) ) {
				return false;
			}
		}
		// Staff may work across locations. Always check their other walk-ins,
		// even when the salon has turned off online blocking.
		$busy = yatoon_db_get_var( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}yatoon_walkins WHERE staff_id = %d AND status = 'in_service' AND started_at < %s AND (expected_end_at > %s OR work_date = %s) LIMIT 1",
			$staff_id, self::mysql( $end ), self::mysql( $start ), $start->format( 'Y-m-d' )
		) );
		if ( $busy || $wpdb->last_error ) {
			return false;
		}
		$conflict = YATOON_Business_Hours::staff_has_buffered_conflict( $staff_id, 0, $start, $end );
		return ! $conflict && ! $wpdb->last_error
			&& ! YATOON_Business_Hours::has_staff_time_off_conflict( $staff_id, $start, $end )
			&& ! YATOON_Business_Hours::has_external_busy_conflict( $staff_id, $start, $end, (int) $walkin->id );
	}

	/**
	 * Staff app: assign a waiting walk-in to a team member, or take them off the list.
	 *
	 * @param int    $acting_id  Signed-in team member.
	 * @param bool   $manage_all True when they may change the line for everyone (front desk / manager).
	 * @param int    $walkin_id  Waiting walk-in.
	 * @param string $op         'assign' or 'left'.
	 * @param int    $target_id  Team member to assign to.
	 * @return string|WP_Error Message to show.
	 */
	public static function portal_manage( $acting_id, $manage_all, $walkin_id, $op, $target_id = 0 ) {
		global $wpdb;
		if ( ! self::install() ) {
			return new WP_Error( 'walkin_unavailable', __( 'The walk-in list could not be prepared. Please try again.', 'yatoon-booking-system' ) );
		}
		$acting_id = absint( $acting_id );
		$walkin_id = absint( $walkin_id );
		$target_id = absint( $target_id );
		$walkin    = self::walkin( $walkin_id );
		if ( ! $walkin || 'waiting' !== $walkin->status ) {
			return new WP_Error( 'walkin_changed', __( 'This walk-in was already assigned. The list has been refreshed.', 'yatoon-booking-system' ) );
		}
		if ( ! $manage_all ) {
			// Without front-desk rights, a team member may only act on time held for them.
			$mine = false;
			foreach ( self::waiting_holds()[ $acting_id ] ?? array() as $hold ) {
				$mine = $mine || (int) ( $hold[4] ?? 0 ) === $walkin_id;
			}
			if ( ! $mine || ( 'assign' === $op && $target_id !== $acting_id ) ) {
				return new WP_Error( 'walkin_denied', __( 'You do not have permission to perform this action.', 'yatoon-booking-system' ) );
			}
		}
		$location_id = (int) $walkin->location_id;
		if ( 'left' === $op ) {
			yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_walkins SET status = 'left', finished_at = %s WHERE id = %d AND status = 'waiting'", self::mysql( self::now() ), $walkin_id ) );
			$message = __( 'Taken off the waiting list.', 'yatoon-booking-system' );
		} elseif ( 'assign' === $op && $target_id ) {
			$result = self::assign( $walkin_id, $target_id, $location_id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$message = __( 'Assigned.', 'yatoon-booking-system' );
		} else {
			return new WP_Error( 'walkin_bad_request', __( 'Could not save. Please try again.', 'yatoon-booking-system' ) );
		}
		self::clear_busy_cache();
		self::notify_next( self::state( $location_id ) );
		return $message;
	}

	public static function ajax_finish() {
		self::guard();
		global $wpdb;
		$now = self::mysql( self::now() );
		yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_walkins SET status = 'done', finished_at = %s, expected_end_at = LEAST(COALESCE(expected_end_at, %s), %s) WHERE id = %d AND status = 'in_service'", $now, $now, $now, absint( wp_unslash( $_POST['walkin_id'] ?? 0 ) ) ) );
		self::respond();
	}

	/** Undo an assignment: back to the waiting list, no turn counted. */
	public static function ajax_requeue() {
		self::guard();
		global $wpdb;
		yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_walkins SET status = 'waiting', staff_id = 0, started_at = NULL, expected_end_at = NULL WHERE id = %d AND status = 'in_service'", absint( wp_unslash( $_POST['walkin_id'] ?? 0 ) ) ) );
		self::respond();
	}

	public static function ajax_remove() {
		self::guard();
		global $wpdb;
		yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_walkins SET status = 'left', finished_at = %s WHERE id = %d AND status = 'waiting'", self::mysql( self::now() ), absint( wp_unslash( $_POST['walkin_id'] ?? 0 ) ) ) );
		self::respond();
	}

	private static function clock_in( $staff_id, $location_id, $source = 'desk' ) {
		global $wpdb;
		if ( class_exists( 'YATOON_Attendance' ) ) {
			YATOON_Attendance::punch_in( $staff_id, $location_id, $source );
		}
		$table = $wpdb->prefix . 'yatoon_staff_shifts';
		$shift = self::shift( $staff_id, $location_id );
		$now   = self::mysql( self::now() );
		if ( $shift ) {
			// Back after clocking out: keep today's turns, rejoin at the end of the order.
			$position = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT COALESCE(MAX(position),0) + 1 FROM {$table} WHERE work_date = %s AND location_id = %d", self::today(), $location_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
			yatoon_db_update( $table, array( 'clock_in_at' => $shift->clock_in_at ? $shift->clock_in_at : $now, 'clock_out_at' => null, 'break_until' => null, 'position' => $shift->clock_out_at ? $position : (int) $shift->position ), array( 'id' => (int) $shift->id ) );
			return;
		}
		$position = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT COALESCE(MAX(position),0) + 1 FROM {$table} WHERE work_date = %s AND location_id = %d", self::today(), $location_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		yatoon_db_insert( $table, array( 'work_date' => self::today(), 'location_id' => $location_id, 'staff_id' => $staff_id, 'clock_in_at' => $now, 'position' => $position ) );
	}

	public static function ajax_clock() {
		self::guard();
		global $wpdb;
		$staff_id    = absint( wp_unslash( $_POST['staff_id'] ?? 0 ) );
		$op          = sanitize_key( wp_unslash( $_POST['op'] ?? '' ) );
		$location_id = self::location_id();
		$table       = $wpdb->prefix . 'yatoon_staff_shifts';
		if ( ! $staff_id ) {
			wp_send_json_error( array( 'message' => __( 'Choose a team member.', 'yatoon-booking-system' ) ) );
		}
		if ( 'in' === $op ) {
			self::clock_in( $staff_id, $location_id );
		} else {
			$shift = self::shift( $staff_id, $location_id );
			if ( $shift ) {
				$now = self::now();
				if ( 'out' === $op ) {
					yatoon_db_update( $table, array( 'clock_out_at' => self::mysql( $now ), 'break_until' => null ), array( 'id' => (int) $shift->id ) );
					if ( class_exists( 'YATOON_Attendance' ) ) {
						YATOON_Attendance::punch_out( $staff_id, 'desk' );
					}
				} elseif ( 'break' === $op ) {
					$minutes = min( 120, max( 5, absint( wp_unslash( $_POST['minutes'] ?? 15 ) ) ) );
					yatoon_db_update( $table, array( 'break_until' => self::mysql( $now->modify( '+' . $minutes . ' minutes' ) ) ), array( 'id' => (int) $shift->id ) );
				} elseif ( 'back' === $op ) {
					yatoon_db_update( $table, array( 'break_until' => null ), array( 'id' => (int) $shift->id ) );
				}
			}
		}
		self::respond();
	}

	/**
	 * Clock in or out from somewhere other than this screen (the staff app).
	 * Clocking in puts the person on today's turn list for their location.
	 */
	public static function clock_staff( $staff_id, $op, $location_id = 0, $source = 'app' ) {
		$staff_id = absint( $staff_id );
		if ( ! $staff_id || ! self::install() ) {
			return false;
		}
		if ( 'in' === $op ) {
			self::clock_in( $staff_id, absint( $location_id ), $source );
			return true;
		}
		if ( class_exists( 'YATOON_Attendance' ) ) {
			YATOON_Attendance::punch_out( $staff_id, $source );
		}
		self::clocked_out_elsewhere( $staff_id );
		return true;
	}

	/** Takes the person off today's turn list at every location. */
	public static function clocked_out_elsewhere( $staff_id ) {
		global $wpdb;
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION, '' ) ) {
			return;
		}
		yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_staff_shifts SET clock_out_at = %s, break_until = NULL WHERE work_date = %s AND staff_id = %d AND clock_in_at IS NOT NULL AND clock_out_at IS NULL", self::mysql( self::now() ), self::today(), absint( $staff_id ) ) );
	}

	/** Board location a team member clocks in at from the staff app: the same default the front desk sees. */
	public static function home_location( $staff_id ) {
		if ( ! class_exists( 'YATOON_Locations' ) ) {
			return 0;
		}
		$locations = (array) YATOON_Locations::get_all( true );
		if ( count( $locations ) < 2 ) {
			return 0;
		}
		if ( class_exists( 'YATOON_Staff_Locations' ) ) {
			foreach ( $locations as $location ) {
				if ( YATOON_Staff_Locations::works_at_location( $staff_id, (int) $location->id ) ) {
					return (int) $location->id;
				}
			}
		}
		return (int) $locations[0]->id;
	}

	/** Manual correction of a turn count (for example a turn shared by two). */
	public static function ajax_adjust() {
		self::guard();
		global $wpdb;
		$staff_id = absint( wp_unslash( $_POST['staff_id'] ?? 0 ) );
		$delta    = (float) sanitize_text_field( wp_unslash( $_POST['delta'] ?? '0' ) );
		if ( ! $staff_id || ! in_array( $delta, array( -1.0, -0.5, 0.5, 1.0 ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Choose a team member.', 'yatoon-booking-system' ) ) );
		}
		$location_id = self::location_id();
		if ( ! self::shift( $staff_id, $location_id ) ) {
			self::clock_in( $staff_id, $location_id );
		}
		yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_staff_shifts SET turn_adjust = turn_adjust + %f WHERE work_date = %s AND location_id = %d AND staff_id = %d", $delta, self::today(), $location_id, $staff_id ) );
		self::respond();
	}

	public static function ajax_settings() {
		self::guard( 'yatoon_manage_settings' );
		$half = array();
		foreach ( array_map( 'absint', (array) wp_unslash( $_POST['half_turn_services'] ?? array() ) ) as $id ) {
			if ( absint( $id ) ) {
				$half[] = absint( $id );
			}
		}
		$hidden = array();
		foreach ( array_map( 'absint', (array) wp_unslash( $_POST['hidden_services'] ?? array() ) ) as $id ) {
			if ( $id ) {
				$hidden[] = $id;
			}
		}
		update_option( self::SETTINGS_OPTION, array(
			'half_turn_services' => array_values( array_unique( $half ) ),
			'hidden_services'    => array_values( array_unique( $hidden ) ),
			'half_turn_below'    => max( 0, round( (float) sanitize_text_field( wp_unslash( $_POST['half_turn_below'] ?? '0' ) ), 2 ) ),
			'request_counts'     => ! empty( $_POST['request_counts'] ) ? 1 : 0,
			'appointments_count' => ! empty( $_POST['appointments_count'] ) ? 1 : 0,
			'block_online'       => ! empty( $_POST['block_online'] ) ? 1 : 0,
			'hold_waiting'       => ! empty( $_POST['hold_waiting'] ) ? 1 : 0,
			'default_minutes'    => min( 480, max( 5, absint( wp_unslash( $_POST['default_minutes'] ?? 30 ) ) ) ),
			'auto_leave_minutes' => min( 600, absint( wp_unslash( $_POST['auto_leave_minutes'] ?? 90 ) ) ),
			'self_checkin'       => ! empty( $_POST['self_checkin'] ) ? 1 : 0,
			'checkin_access'     => 'phones' === sanitize_key( wp_unslash( $_POST['checkin_access'] ?? 'tablet' ) ) ? 'phones' : 'tablet',
			'kiosk_welcome'      => ! empty( $_POST['kiosk_welcome'] ) ? 1 : 0,
			'kiosk_logo'         => ! empty( $_POST['kiosk_logo'] ) ? 1 : 0,
			'kiosk_languages'    => ! empty( $_POST['kiosk_languages'] ) ? 1 : 0,
			'kiosk_qr'           => ! empty( $_POST['kiosk_qr'] ) ? 1 : 0,
			'kiosk_name'         => ! empty( $_POST['kiosk_name'] ) ? 1 : 0,
			'kiosk_timeout'      => min( 600, max( 20, absint( wp_unslash( $_POST['kiosk_timeout'] ?? 90 ) ) ) ),
			'next_minutes'       => min( 60, max( 0, absint( wp_unslash( $_POST['next_minutes'] ?? 10 ) ) ) ),
			'notify_email'       => ! empty( $_POST['notify_email'] ) ? 1 : 0,
			'require_contact'    => in_array( sanitize_key( wp_unslash( $_POST['require_contact'] ?? 'phone' ) ), array( 'none', 'phone', 'one', 'both' ), true ) ? sanitize_key( wp_unslash( $_POST['require_contact'] ) ) : 'phone',
			'require_service'    => ! empty( $_POST['require_service'] ) ? 1 : 0,
			'fit_before_close'   => ! empty( $_POST['fit_before_close'] ) ? 1 : 0,
			// Without Twilio the switch is not shown, so keep whatever was saved.
			'notify_sms'         => self::sms_installed() ? ( ! empty( $_POST['notify_sms'] ) ? 1 : 0 ) : (int) self::settings()['notify_sms'],
		), false );
		self::respond( __( 'Settings saved.', 'yatoon-booking-system' ) );
	}


	/* ------------------------------------------------------------------
	 * Customer self check-in
	 * ------------------------------------------------------------------ */

	/** Twilio (Pro) is set up, so the salon can choose to offer text messages. */
	public static function sms_installed() {
		return class_exists( 'YATOON_Twilio' ) && YATOON_Twilio::is_enabled();
	}

	/** Text messages: Pro with Twilio, and switched on in the walk-in settings. */
	public static function sms_available() {
		return self::sms_installed() && ! empty( self::settings()['notify_sms'] );
	}

	/** Email updates work on every plan; the salon can turn them off. */
	public static function email_available() {
		return ! empty( self::settings()['notify_email'] );
	}

	/** An email address a customer typed, or '' when it is not usable. */
	private static function clean_email( $value ) {
		$value = trim( substr( sanitize_text_field( (string) $value ), 0, 100 ) );
		return is_email( $value ) ? sanitize_email( $value ) : '';
	}

	/** True when at least one channel can reach this customer right now. */
	private static function wants_notice( $walkin ) {
		$by_sms   = ! empty( $walkin->sms_ok ) && '' !== (string) $walkin->customer_phone && self::sms_available();
		$by_email = '' !== (string) ( $walkin->customer_email ?? '' ) && self::email_available();
		return $by_sms || $by_email;
	}

	/** Published page that carries the check-in shortcode, if any. */
	public static function checkin_page_id() {
		global $wpdb;
		$saved = absint( get_option( 'yatoon_walkin_checkin_page', 0 ) );
		if ( $saved && 'publish' === get_post_status( $saved ) && has_shortcode( (string) get_post_field( 'post_content', $saved ), self::SHORTCODE ) ) {
			return $saved;
		}
		$found = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type = 'page' AND post_content LIKE %s ORDER BY ID ASC LIMIT 1", '%' . $wpdb->esc_like( '[' . self::SHORTCODE ) . '%' ) );
		if ( $found !== $saved ) {
			update_option( 'yatoon_walkin_checkin_page', $found, false );
		}
		return $found;
	}

	public static function checkin_url() {
		$id = self::checkin_page_id();
		return $id ? (string) get_permalink( $id ) : '';
	}

	/** Creates the check-in page from the walk-in board. */
	public static function ajax_checkin_page() {
		self::guard( 'yatoon_manage_settings' );
		if ( ! self::checkin_page_id() ) {
			$id = wp_insert_post( array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'Walk-in check-in', 'yatoon-booking-system' ),
				'post_content' => '<!-- wp:shortcode -->[' . self::SHORTCODE . ']<!-- /wp:shortcode -->',
			), true );
			if ( is_wp_error( $id ) ) {
				wp_send_json_error( array( 'message' => $id->get_error_message() ) );
			}
			update_option( 'yatoon_walkin_checkin_page', (int) $id, false );
		}
		self::respond( __( 'Check-in page created.', 'yatoon-booking-system' ) );
	}

	/** Phone number in the store's format (business country), or a WP_Error with the message to show. */
	private static function clean_phone( $raw, $required ) {
		$raw = trim( substr( sanitize_text_field( (string) $raw ), 0, 40 ) );
		if ( '' === $raw ) {
			return $required ? new WP_Error( 'phone', __( 'Please enter your phone number.', 'yatoon-booking-system' ) ) : '';
		}
		if ( ! class_exists( 'YATOON_Phone' ) ) {
			return strlen( preg_replace( '/\D/', '', $raw ) ) >= 7 ? $raw : new WP_Error( 'phone', __( 'Please check your phone number.', 'yatoon-booking-system' ) );
		}
		$mode  = (string) get_option( 'yatoon_phone_mode', 'us_only' );
		$error = YATOON_Phone::error( $raw, $mode, $required );
		if ( '' !== $error ) {
			return new WP_Error( 'phone', $error );
		}
		return (string) YATOON_Phone::normalize( $raw, $mode );
	}

	/**
	 * Customer profile for a walk-in: the one with this phone number (or, failing that, this email),
	 * created when there is none. 0 when several profiles share the number - the desk decides then.
	 */
	private static function link_client( $name, $phone, $email ) {
		global $wpdb;
		if ( '' === $phone && '' === $email ) {
			return 0;
		}
		$table = $wpdb->prefix . 'yatoon_clients';
		if ( ! yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return 0;
		}
		$id = function_exists( 'yatoon_resolve_client_id' ) ? (int) yatoon_resolve_client_id( '', $phone ) : 0;
		if ( ! $id && '' !== $email && function_exists( 'yatoon_resolve_client_id' ) ) {
			$id = (int) yatoon_resolve_client_id( $email, '' );
		}
		if ( $id ) {
			$row = yatoon_db_get_row( $wpdb->prepare( "SELECT customer_name, customer_phone, customer_email FROM {$table} WHERE id = %d", $id ) );
			if ( $row ) {
				// Only fill gaps; never overwrite what the salon already has.
				$fill = array();
				if ( '' === trim( (string) $row->customer_name ) && '' !== $name ) {
					$fill['customer_name'] = $name;
				}
				if ( '' === trim( (string) $row->customer_phone ) && '' !== $phone ) {
					$fill['customer_phone'] = $phone;
				}
				if ( '' === trim( (string) $row->customer_email ) && '' !== $email ) {
					$fill['customer_email'] = $email;
				}
				if ( $fill ) {
					yatoon_db_update( $table, $fill, array( 'id' => $id ) );
				}
			}
			return $id;
		}
		// Several profiles with this number: leave it to the desk instead of adding another.
		$digits = preg_replace( '/\D/', '', $phone );
		if ( strlen( $digits ) >= 7 ) {
			$tail   = substr( $digits, -9 );
			$shared = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(customer_phone,' ',''),'-',''),'(',''),')',''),'.','') LIKE %s", '%' . $wpdb->esc_like( $tail ) ) );
			if ( $shared > 0 ) {
				return 0;
			}
		}
		if ( ! yatoon_db_insert( $table, array( 'customer_name' => $name, 'customer_phone' => $phone, 'customer_email' => $email ) ) ) {
			return 0;
		}
		return (int) $wpdb->insert_id;
	}

	/** What the desk should know about a linked customer: visits, preferences, allergies. */
	private static function client_summary( $client_id, $walkin_id ) {
		global $wpdb;
		static $cache = array();
		$client_id = absint( $client_id );
		if ( ! $client_id ) {
			return null;
		}
		if ( isset( $cache[ $client_id ] ) ) {
			return $cache[ $client_id ];
		}
		$row = yatoon_db_get_row( $wpdb->prepare( "SELECT id, customer_name, customer_phone, customer_email, notes, allergies, preferences, preferred_staff, created_at FROM {$wpdb->prefix}yatoon_clients WHERE id = %d", $client_id ) );
		if ( ! $row ) {
			return $cache[ $client_id ] = null;
		}
		$visits = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_walkins WHERE client_id = %d AND status = 'done' AND id <> %d", $client_id, absint( $walkin_id ) ) );
		$digits = preg_replace( '/\D/', '', (string) $row->customer_phone );
		$email  = strtolower( trim( (string) $row->customer_email ) );
		if ( strlen( $digits ) >= 7 || '' !== $email ) {
			$phone_pattern = strlen( $digits ) >= 7 ? '%' . $wpdb->esc_like( substr( $digits, -9 ) ) : '';
			$visits += (int) yatoon_db_get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_bookings
				 WHERE (REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(customer_phone,' ',''),'-',''),'(',''),')',''),'.',''),'+','') LIKE NULLIF(%s,'')
				    OR LOWER(customer_email) = NULLIF(%s,''))
				   AND start_time < %s AND LOWER(COALESCE(status,'')) NOT IN ('cancelled','canceled','no_show','pending_payment','expired','failed')",
				$phone_pattern,
				$email,
				self::mysql( self::now() )
			) );
		}
		$created = (string) $row->created_at;
		$short   = static function ( $text ) {
			$text = trim( wp_strip_all_tags( (string) $text ) );
			return function_exists( 'mb_strimwidth' ) ? mb_strimwidth( $text, 0, 120, '…' ) : substr( $text, 0, 120 );
		};
		return $cache[ $client_id ] = array(
			'id'          => (int) $row->id,
			'visits'      => $visits,
			'new'         => 0 === $visits && ( '' === $created || substr( $created, 0, 10 ) >= self::today() ),
			'allergies'   => $short( $row->allergies ),
			'preferences' => $short( $row->preferences ),
			'staff'       => $short( $row->preferred_staff ),
			'notes'       => $short( $row->notes ),
			'url'         => admin_url( 'admin.php?page=yatoon-clients&s=' . rawurlencode( '' !== (string) $row->customer_phone ? (string) $row->customer_phone : (string) $row->customer_email ) ),
		);
	}

	/** Venue hours use the same site-wide schedule, closed dates and timezone as the booking header. */
	public static function welcome_hours( $now = null ) {
		if ( ! class_exists( 'YATOON_Business_Hours' ) ) { return null; }
		$tz = yatoon_timezone();
		$now = $now instanceof DateTimeImmutable ? $now->setTimezone( $tz ) : new DateTimeImmutable( 'now', $tz );
		$day = YATOON_Business_Hours::get_day_hours( $now->format( 'Y-m-d' ), $tz );
		if ( false === $day ) { return array( 'state' => 'closed_today', 'hours' => '' ); }
		$valid = static function ( $value ) { return is_string( $value ) && 1 === preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value ); };
		if ( ! is_array( $day ) || ! $valid( $day['start'] ?? null ) || ! $valid( $day['end'] ?? null ) || $day['end'] <= $day['start'] ) { return null; }
		$start = new DateTimeImmutable( $now->format( 'Y-m-d' ) . ' ' . $day['start'], $tz );
		$end = new DateTimeImmutable( $now->format( 'Y-m-d' ) . ' ' . $day['end'], $tz );
		$state = $now >= $start && $now < $end ? 'open_now' : 'closed_now';
		if ( 'open_now' === $state && $valid( $day['break_start'] ?? null ) && $valid( $day['break_end'] ?? null ) && $day['break_end'] > $day['break_start'] ) {
			$break_start = new DateTimeImmutable( $now->format( 'Y-m-d' ) . ' ' . $day['break_start'], $tz );
			$break_end = new DateTimeImmutable( $now->format( 'Y-m-d' ) . ' ' . $day['break_end'], $tz );
			if ( $now >= $break_start && $now < $break_end ) { $state = 'on_break'; }
		}
		$format = (string) get_option( 'time_format', 'g:i A' );
		$render = static function ( $at ) use ( $format ) {
			$fmt = $format;
			if ( '00' === $at->format( 'i' ) && in_array( $fmt, array( 'g:i A', 'g:i a', 'h:i A', 'h:i a' ), true ) ) { $fmt = str_replace( ':i', '', $fmt ); }
			return wp_date( $fmt, $at->getTimestamp(), $at->getTimezone() );
		};
		return array( 'state' => $state, 'hours' => $render( $start ) . ' – ' . $render( $end ) );
	}

	/** Closing time today as a timestamp, or null when the hours do not say. */
	private static function closing_ts() {
		if ( ! class_exists( 'YATOON_Business_Hours' ) ) {
			return null;
		}
		$day = YATOON_Business_Hours::get_day_hours( self::today(), yatoon_timezone() );
		if ( ! is_array( $day ) || empty( $day['end'] ) ) {
			return null;
		}
		$end = DateTimeImmutable::createFromFormat( 'Y-m-d H:i', self::today() . ' ' . substr( (string) $day['end'], 0, 5 ), yatoon_timezone() );
		return $end ? $end->getTimestamp() : null;
	}

	/** Placeholder for the phone box: an example in the shape the booking system's country expects. */
	private static function phone_placeholder() {
		$cfg = self::phone_config();
		return '1' === $cfg['dial'] ? '(212) 555-0123' : '';
	}

	/** Flag emoji for a two-letter country code (regional indicator symbols). */
	private static function flag_emoji( $iso ) {
		$iso = strtoupper( (string) $iso );
		if ( ! preg_match( '/^[A-Z]{2}$/D', $iso ) ) {
			return '';
		}
		$out = '';
		foreach ( str_split( $iso ) as $letter ) {
			$out .= html_entity_decode( '&#' . ( 0x1F1E6 + ord( $letter ) - 65 ) . ';', ENT_NOQUOTES, 'UTF-8' );
		}
		return $out;
	}

	/**
	 * What the phone box needs to know: the country the booking system is set to (flag and dial code shown in front
	 * of the number) and how long a number is there. The server still checks everything again.
	 */
	private static function phone_config() {
		$fallback = array( 'mode' => 'us_only', 'country' => 'us', 'flag' => self::flag_emoji( 'us' ), 'name' => 'United States', 'dial' => '1', 'min' => 10, 'max' => 10, 'trunk' => false );
		if ( ! class_exists( 'YATOON_Phone' ) ) {
			return $fallback;
		}
		$mode = (string) get_option( 'yatoon_phone_mode', 'us_only' );
		if ( ! in_array( $mode, array( 'us_only', 'intl_picker', 'intl_preset' ), true ) ) {
			$mode = 'us_only';
		}
		$profile = 'us_only' === $mode ? array_merge( YATOON_Phone::phone_profile(), array( 'country' => 'us', 'dial' => '1', 'min' => 10, 'max' => 10, 'trunk' => false ) ) : YATOON_Phone::phone_profile();
		$all     = YATOON_Phone::countries();
		$row     = $all[ $profile['country'] ] ?? $all['us'];
		return array(
			'mode'    => $mode,
			'country' => (string) $profile['country'],
			'flag'    => self::flag_emoji( 'uk' === $profile['country'] ? 'gb' : $profile['country'] ),
			'name'    => (string) $row[0],
			'dial'    => (string) $profile['dial'],
			'min'     => (int) $profile['min'],
			'max'     => (int) $profile['max'],
			'trunk'   => (bool) $profile['trunk'],
		);
	}

	/** Customer-facing list of services (no add-ons, no prices needed). */
	private static function public_services() {
		return array_map( static function ( $service ) {
			return array( 'id' => (int) $service->id, 'name' => (string) $service->name, 'minutes' => (int) $service->duration_minutes, 'groups' => self::option_groups( (int) $service->id ) );
		}, self::service_rows( true ) );
	}

	/* ------------------------------------------------------------------
	 * Tablet pairing: only a tablet the salon has paired can check customers in.
	 * Pairing uses a one-time code shown in the admin; the tablet then keeps a key of its own,
	 * which the salon can remove at any time. Keys are stored hashed.
	 * ------------------------------------------------------------------ */

	const DEVICES_OPTION = 'yatoon_walkin_devices';
	const PAIRING_OPTION = 'yatoon_walkin_pairing';
	const DEVICE_COOKIE  = 'yatoon_walkin_device';
	const MAX_DEVICES    = 6;

	private static $device_cache = null;

	private static function devices() {
		$list = get_option( self::DEVICES_OPTION, array() );
		return is_array( $list ) ? $list : array();
	}

	private static function key_hash( $key ) {
		return hash_hmac( 'sha256', (string) $key, wp_salt( 'auth' ) );
	}

	/** The id of the paired tablet this key belongs to, or '' when it is not one. */
	private static function device_id( $raw ) {
		$raw = is_string( $raw ) ? trim( $raw ) : '';
		if ( 20 > strlen( $raw ) || 64 < strlen( $raw ) ) {
			return '';
		}
		$hash = self::key_hash( $raw );
		foreach ( self::devices() as $id => $device ) {
			if ( ! empty( $device['hash'] ) && hash_equals( (string) $device['hash'], $hash ) ) {
				return (string) $id;
			}
		}
		return '';
	}

	/** True when a request carries a paired tablet's key. Remembers when the tablet was last used. */
	private static function device_ok( $raw ) {
		$id = self::device_id( $raw );
		if ( '' === $id ) {
			return false;
		}
		$list = self::devices();
		if ( time() - (int) ( $list[ $id ]['last'] ?? 0 ) > 10 * MINUTE_IN_SECONDS ) {
			$list[ $id ]['last'] = time();
			update_option( self::DEVICES_OPTION, $list, false );
		}
		return true;
	}

	/** The paired tablet's key in this request's address or cookie ('' when there is none that works). */
	private static function paired_key() {
		if ( null !== self::$device_cache ) {
			return self::$device_cache;
		}
		self::$device_cache = '';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- compared with stored hashes, not a form action.
		$candidates = array(
			isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '',
			isset( $_COOKIE[ self::DEVICE_COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::DEVICE_COOKIE ] ) ) : '',
		);
		// phpcs:enable
		foreach ( $candidates as $candidate ) {
			if ( '' !== $candidate && self::device_ok( $candidate ) ) {
				self::$device_cache = $candidate;
				break;
			}
		}
		return self::$device_cache;
	}

	private static function request_paired() {
		return '' !== self::paired_key();
	}

	/** Short name of a device from its browser, for the list in the admin. */
	private static function device_kind() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) ) : '';
		if ( false !== strpos( $ua, 'ipad' ) || ( false !== strpos( $ua, 'macintosh' ) && false !== strpos( $ua, 'mobile' ) ) ) {
			return 'ipad';
		}
		if ( false !== strpos( $ua, 'android' ) ) {
			return 'android';
		}
		return 'other';
	}

	private static function device_label( $kind ) {
		$labels = array(
			'ipad'    => __( 'iPad', 'yatoon-booking-system' ),
			'android' => __( 'Android tablet', 'yatoon-booking-system' ),
			'other'   => __( 'Tablet or browser', 'yatoon-booking-system' ),
		);
		return $labels[ $kind ] ?? $labels['other'];
	}

	/** Paired tablets for the admin list (never their keys). */
	private static function device_rows() {
		$rows = array();
		foreach ( self::devices() as $id => $device ) {
			$rows[] = array(
				'id'     => (string) $id,
				'label'  => self::device_label( (string) ( $device['kind'] ?? 'other' ) ),
				'paired' => wp_date( (string) get_option( 'date_format', 'M j, Y' ), (int) ( $device['created'] ?? 0 ), yatoon_timezone() ),
				'last'   => ! empty( $device['last'] ) ? human_time_diff( (int) $device['last'], time() ) : '',
			);
		}
		return $rows;
	}

	/** Self check-in switch kept next to the check-in tools: off, tablet only, or tablet and customers' phones. Nothing else is touched. */
	public static function ajax_checkin_mode() {
		self::guard( 'yatoon_manage_settings' );
		$mode     = sanitize_key( wp_unslash( $_POST['mode'] ?? 'tablet' ) );
		$settings = get_option( self::SETTINGS_OPTION, array() );
		$settings = is_array( $settings ) ? $settings : array();
		$settings['self_checkin']   = 'off' === $mode ? 0 : 1;
		$settings['checkin_access'] = 'phones' === $mode ? 'phones' : 'tablet';
		update_option( self::SETTINGS_OPTION, $settings, false );
		self::respond( __( 'Settings saved.', 'yatoon-booking-system' ) );
	}

	/** A one-time link that pairs the tablet it is opened on. Valid for 10 minutes. */
	public static function ajax_pair_new() {
		self::guard( 'yatoon_manage_settings' );
		if ( ! self::checkin_url() ) {
			wp_send_json_error( array( 'message' => __( 'Create the check-in page first.', 'yatoon-booking-system' ) ) );
		}
		if ( count( self::devices() ) >= self::MAX_DEVICES ) {
			wp_send_json_error( array( 'message' => __( 'Too many tablets are paired. Remove one first.', 'yatoon-booking-system' ) ) );
		}
		$code = wp_generate_password( 24, false, false );
		update_option( self::PAIRING_OPTION, array( 'hash' => self::key_hash( $code ), 'exp' => time() + 10 * MINUTE_IN_SECONDS ), false );
		$args = array( 'kiosk' => 1, 'pair' => $code );
		if ( self::location_id() ) {
			$args['location'] = self::location_id();
		}
		wp_send_json_success( array( 'link' => add_query_arg( $args, self::checkin_url() ), 'expires' => 10 ) );
	}

	/** The salon removes a tablet: it stops checking customers in at once. */
	public static function ajax_unpair() {
		self::guard( 'yatoon_manage_settings' );
		$list = self::devices();
		$id   = sanitize_key( wp_unslash( $_POST['device_id'] ?? '' ) );
		if ( isset( $list[ $id ] ) ) {
			unset( $list[ $id ] );
			update_option( self::DEVICES_OPTION, $list, false );
		}
		self::respond( __( 'The tablet was removed.', 'yatoon-booking-system' ) );
	}

	/** Opening the pairing link on the tablet: spend the one-time code, give the tablet its own key, continue to the kiosk. */
	public static function pair_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the one-time code is the credential.
		$code = isset( $_GET['pair'] ) ? sanitize_text_field( wp_unslash( $_GET['pair'] ) ) : '';
		if ( '' === $code || is_admin() || ! is_singular( 'page' ) ) {
			return;
		}
		$page_id = self::checkin_page_id();
		if ( ! $page_id || (int) get_queried_object_id() !== $page_id ) {
			return;
		}
		nocache_headers();
		$pending = get_option( self::PAIRING_OPTION, array() );
		$list    = self::devices();
		$valid   = is_array( $pending ) && ! empty( $pending['hash'] ) && (int) ( $pending['exp'] ?? 0 ) > time() && hash_equals( (string) $pending['hash'], self::key_hash( $code ) );
		if ( ! $valid || count( $list ) >= self::MAX_DEVICES ) {
			wp_die( esc_html__( 'This pairing link has expired or was already used. In Walk-ins, open Self check-in and choose Pair a tablet to get a new one.', 'yatoon-booking-system' ), '', array( 'response' => 403 ) );
		}
		delete_option( self::PAIRING_OPTION ); // One use only.
		$key  = wp_generate_password( 32, false, false );
		$list[ wp_generate_password( 8, false, false ) ] = array( 'hash' => self::key_hash( $key ), 'kind' => self::device_kind(), 'created' => time(), 'last' => time() );
		$list = array_change_key_case( $list, CASE_LOWER );
		update_option( self::DEVICES_OPTION, $list, false );
		setcookie( self::DEVICE_COOKIE, $key, array( 'expires' => time() + 5 * YEAR_IN_SECONDS, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the location is checked against active locations.
		wp_safe_redirect( self::kiosk_url( self::public_location( wp_unslash( $_GET['location'] ?? 0 ) ), $key ), 302 );
		exit;
	}

	/** A signed time stamp the page carries, so a check-in sent faster than a person could type is refused. */
	private static function form_stamp() {
		$now = (string) time();
		return $now . '.' . substr( hash_hmac( 'sha256', 'walkin-form|' . $now, wp_salt( 'nonce' ) ), 0, 20 );
	}

	/** Seconds since the page was made, or -1 when the stamp is not ours. */
	private static function form_age( $stamp ) {
		$parts = explode( '.', is_string( $stamp ) ? $stamp : '' );
		if ( 2 !== count( $parts ) || ! ctype_digit( $parts[0] ) ) {
			return -1;
		}
		$expect = substr( hash_hmac( 'sha256', 'walkin-form|' . $parts[0], wp_salt( 'nonce' ) ), 0, 20 );
		return hash_equals( $expect, $parts[1] ) ? time() - (int) $parts[0] : -1;
	}

	/** Is anyone clocked in at this location right now? */
	private static function open_now( $location_id ) {
		global $wpdb;
		return (bool) yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_staff_shifts WHERE work_date = %s AND location_id = %d AND clock_in_at IS NOT NULL AND clock_out_at IS NULL LIMIT 1", self::today(), absint( $location_id ) ) );
	}

	private static function public_location( $raw ) {
		$id = absint( $raw );
		if ( ! class_exists( 'YATOON_Locations' ) ) {
			return 0;
		}
		$all = (array) YATOON_Locations::get_all( true );
		foreach ( $all as $location ) {
			if ( $id && (int) $location->id === $id ) {
				return $id;
			}
		}
		// A link without a location (an older QR code or home-screen app) means the main one when there are several,
		// the same one the Walk-ins page opens on, so the team's clock-ins and the customers' check-ins meet.
		return count( $all ) > 1 ? (int) $all[0]->id : 0;
	}

	/** First name only: other customers may see the screen. */
	private static function first_name( $name ) {
		$name  = trim( preg_replace( '/\s*\(\d+\/\d+\)$/', '', (string) $name ) );
		$parts = preg_split( '/\s+/', $name );
		return (string) ( $parts[0] ?? '' );
	}

	private static function public_fail( $message, $code = 'walkin' ) {
		wp_send_json_error( array( 'message' => $message, 'code' => $code ) );
	}

	private static function public_guard( $scope, $limit ) {
		nocache_headers();
		if ( ! check_ajax_referer( self::PUBLIC_NONCE, 'nonce', false ) ) {
			self::public_fail( __( 'This page has expired. Please reload it and try again.', 'yatoon-booking-system' ), 'expired' );
		}
		if ( class_exists( 'YATOON_Request_Guard' ) ) {
			YATOON_Request_Guard::enforce( $scope, $limit, 10 );
		}
		if ( ! self::settings()['self_checkin'] ) {
			self::public_fail( __( 'Online check-in is not available right now. Please see the front desk.', 'yatoon-booking-system' ), 'closed' );
		}
		if ( ! self::install() ) {
			self::public_fail( __( 'Something went wrong. Please see the front desk.', 'yatoon-booking-system' ) );
		}
	}

	/** Where a customer stands, for the status screen. Never includes other customers. */
	private static function public_view( $walkin, $notify = true ) {
		$view = array(
			'status'   => (string) $walkin->status,
			'name'     => self::first_name( $walkin->customer_name ),
			'services' => (string) $walkin->service_label,
			'position' => null,
			'eta'      => null,
			'staff'    => '',
			'sms'      => ! empty( $walkin->sms_ok ) && '' !== (string) $walkin->customer_phone && self::sms_available(),
			'email'    => '' !== (string) ( $walkin->customer_email ?? '' ) && self::email_available(),
		);
		if ( 'waiting' === $walkin->status && $walkin->work_date === self::today() ) {
			$state = self::state( (int) $walkin->location_id );
			if ( $notify ) {
				self::notify_next( $state );
			}
			foreach ( $state['queue'] as $entry ) {
				if ( (int) $entry['id'] === (int) $walkin->id ) {
					$view['position'] = (int) $entry['position'];
					$view['eta']      = $entry['eta'];
					break;
				}
			}
		} elseif ( 'in_service' === $walkin->status ) {
			global $wpdb;
			$view['staff'] = self::first_name( (string) yatoon_db_get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}yatoon_staff WHERE id = %d", (int) $walkin->staff_id ) ) );
		} elseif ( 'waiting' === $walkin->status ) {
			$view['status'] = 'left';
		}
		return $view;
	}

	private static function by_token( $token ) {
		global $wpdb;
		$token = preg_replace( '/[^A-Za-z0-9]/', '', (string) $token );
		if ( strlen( $token ) < 20 ) {
			return null;
		}
		return yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_walkins WHERE public_token = %s LIMIT 1", $token ) );
	}

	public static function public_checkin() {
		// The salon's own tablet carries a private key. Anything else is a phone or a script on the internet.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked in public_guard().
		$paired = self::device_ok( sanitize_text_field( wp_unslash( $_POST['device'] ?? '' ) ) ); // Paired tablets only.
		// A tablet and guests on salon Wi-Fi share one address, so they are counted apart.
		self::public_guard( $paired ? 'walkin_checkin' : 'walkin_phone', $paired ? 30 : 6 );
		global $wpdb;
		// Bots fill every field; people never see this one.
		if ( '' !== sanitize_text_field( wp_unslash( $_POST['website'] ?? '' ) ) ) {
			self::public_fail( __( 'Something went wrong. Please see the front desk.', 'yatoon-booking-system' ) );
		}
		if ( ! $paired && 'tablet' === self::settings()['checkin_access'] ) {
			self::public_fail( __( 'Check-in is at our front-desk tablet. Please see the front desk.', 'yatoon-booking-system' ), 'locked' );
		}
		if ( ! $paired ) {
			// A form sent faster than a person can type, or from a page opened yesterday, is not a customer.
			$age = self::form_age( sanitize_text_field( wp_unslash( $_POST['stamp'] ?? '' ) ) );
			if ( $age < 4 || $age > 12 * HOUR_IN_SECONDS ) {
				self::public_fail( __( 'This page has expired. Please reload it and try again.', 'yatoon-booking-system' ), 'expired' );
			}
		}
		$location_id = self::public_location( wp_unslash( $_POST['location_id'] ?? 0 ) );
		if ( ! self::open_now( $location_id ) ) {
			self::public_fail( __( 'Online check-in is not available right now. Please see the front desk.', 'yatoon-booking-system' ), 'closed' );
		}
		// The business hours say closed: nobody is added to the list, even with a team member clocked in.
		$hours = self::welcome_hours();
		if ( $hours && in_array( $hours['state'], array( 'closed_now', 'closed_today' ), true ) ) {
			self::public_fail( __( 'We are closed right now. Please come back during our opening hours.', 'yatoon-booking-system' ), 'closed' );
		}
		$name = trim( substr( sanitize_text_field( wp_unslash( $_POST['customer_name'] ?? '' ) ), 0, 60 ) );
		if ( '' === $name ) {
			self::public_fail( __( 'Please enter your name.', 'yatoon-booking-system' ), 'name' );
		}
		$rule  = self::settings()['require_contact'];
		$phone = self::clean_phone( wp_unslash( $_POST['customer_phone'] ?? '' ), in_array( $rule, array( 'phone', 'both' ), true ) || ( 'one' === $rule && ! self::email_available() ) );
		if ( is_wp_error( $phone ) ) {
			self::public_fail( $phone->get_error_message(), 'phone' );
		}
		$sms   = ! empty( $_POST['sms'] ) && self::sms_available();
		if ( $sms && '' === $phone ) {
			self::public_fail( __( 'Enter your phone number so we can text you.', 'yatoon-booking-system' ), 'phone' );
		}
		$raw_email = trim( sanitize_text_field( wp_unslash( $_POST['customer_email'] ?? '' ) ) );
		$email     = self::clean_email( $raw_email );
		if ( '' !== $raw_email && '' === $email ) {
			self::public_fail( __( 'Please check your email address.', 'yatoon-booking-system' ), 'email' );
		}
		// Salon's rule for self check-in: how to reach the customer (the desk adds walk-ins without it).
		if ( 'none' !== $rule ) {
			$has_phone = '' !== $phone;
			$has_email = '' !== $email;
			$email_on  = self::email_available();
			if ( 'both' === $rule && ! $has_phone ) {
				self::public_fail( __( 'Please enter your phone number.', 'yatoon-booking-system' ), 'phone' );
			}
			if ( 'both' === $rule && $email_on && ! $has_email ) {
				self::public_fail( __( 'Please enter your email address.', 'yatoon-booking-system' ), 'email' );
			}
			if ( 'one' === $rule && ! $has_phone && ! ( $email_on && $has_email ) ) {
				self::public_fail( $email_on ? __( 'Please enter an email or a phone number so we can reach you.', 'yatoon-booking-system' ) : __( 'Please enter your phone number.', 'yatoon-booking-system' ), $email_on ? 'contact' : 'phone' );
			}
		}
		if ( '' !== $email ) {
			// Nobody can use this form to fill a stranger's inbox: a few check-ins per address a day.
			$key   = 'yatoon_wk_em_' . md5( strtolower( $email ) );
			$count = (int) get_transient( $key );
			if ( $count >= 3 ) {
				$email = '';
			} else {
				set_transient( $key, $count + 1, 12 * HOUR_IN_SECONDS );
			}
		}
		$waiting = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_walkins WHERE work_date = %s AND location_id = %d AND status = 'waiting'", self::today(), $location_id ) );
		if ( $waiting >= self::MAX_WAITING ) {
			self::public_fail( __( 'The waiting list is full right now. Please see the front desk.', 'yatoon-booking-system' ), 'full' );
		}
		if ( ! $paired ) {
			// Phones get a smaller share of the list, one place per number, and a ceiling per hour.
			$from_phones = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_walkins WHERE work_date = %s AND location_id = %d AND status = 'waiting' AND source = 'self'", self::today(), $location_id ) );
			$hour_key    = 'yatoon_wk_ph_' . $location_id . '_' . gmdate( 'YmdH' );
			$hour_count  = (int) get_transient( $hour_key );
			if ( $from_phones >= self::MAX_PHONE_WAITING || $hour_count >= self::MAX_PHONE_HOURLY ) {
				self::public_fail( __( 'Online check-in is busy right now. Please see the front desk.', 'yatoon-booking-system' ), 'full' );
			}
			if ( '' !== $phone && (int) yatoon_db_get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_walkins WHERE work_date = %s AND location_id = %d AND status = 'waiting' AND customer_phone = %s", self::today(), $location_id, $phone ) ) ) {
				self::public_fail( __( 'This number is already on the waiting list.', 'yatoon-booking-system' ), 'duplicate' );
			}
			set_transient( $hour_key, $hour_count + 1, HOUR_IN_SECONDS );
		}
		$by_service = array();
		foreach ( self::service_rows( true ) as $service ) {
			$by_service[ (int) $service->id ] = $service;
		}
		$ids = array();
		foreach ( (array) wp_unslash( $_POST['service_ids'] ?? array() ) as $id ) {
			$id = absint( $id );
			if ( isset( $by_service[ $id ] ) && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		$ids     = array_slice( $ids, 0, 4 );
		if ( ! $ids && $by_service && self::settings()['require_service'] ) {
			self::public_fail( __( 'Please choose what you would like today, so we can plan your time.', 'yatoon-booking-system' ), 'service' );
		}
		$visit = self::resolve_visit( $by_service, $ids, (string) wp_unslash( $_POST['options'] ?? '' ) );
		if ( is_wp_error( $visit ) ) {
			self::public_fail( $visit->get_error_message(), 'service' );
		}
		list( $minutes, $labels ) = $visit;
		$token = wp_generate_password( 32, false, false );
		$saved = yatoon_db_insert( $wpdb->prefix . 'yatoon_walkins', array(
			'work_date'        => self::today(),
			'location_id'      => $location_id,
			'customer_name'    => $name,
			'customer_phone'   => $phone,
			'customer_email'   => $email,
			'service_ids'      => implode( ',', $ids ),
			'service_label'    => substr( implode( ', ', $labels ), 0, 255 ),
			'duration_minutes' => $minutes ? min( 600, $minutes ) : self::settings()['default_minutes'],
			'turn_value'       => self::turn_value( $ids, $by_service ),
			'checked_in_at'    => self::mysql( self::now() ),
			'source'           => $paired ? 'kiosk' : 'self',
			'public_token'     => $token,
			'sms_ok'           => $sms ? 1 : 0,
		) );
		if ( ! $saved ) {
			self::public_fail( __( 'Something went wrong. Please see the front desk.', 'yatoon-booking-system' ) );
		}
		$walkin = self::by_token( $token );
		$view   = self::public_view( $walkin, false );
		// Would the visit end after closing? Then say so now, instead of after a long wait.
		$closing = self::settings()['fit_before_close'] ? self::closing_ts() : null;
		if ( null !== $closing && null !== $view['eta'] ) {
			$finish = self::now()->getTimestamp() + ( (int) $view['eta'] + (int) $walkin->duration_minutes ) * MINUTE_IN_SECONDS;
			if ( $finish > $closing ) {
				yatoon_db_query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}yatoon_walkins WHERE id = %d", (int) $walkin->id ) );
				self::public_fail( sprintf(
					/* translators: %s: closing time, such as 7:00 PM. */
					__( 'Sorry, there is not enough time left today to finish this before we close at %s. Please choose a shorter service or see the front desk.', 'yatoon-booking-system' ),
					wp_date( (string) get_option( 'time_format', 'g:i a' ), $closing, yatoon_timezone() )
				), 'closing' );
			}
		}
		// Link the visit to the customer profile only once it is accepted.
		$client_id = self::link_client( $name, $phone, $email );
		if ( $client_id ) {
			yatoon_db_update( $wpdb->prefix . 'yatoon_walkins', array( 'client_id' => $client_id ), array( 'id' => (int) $walkin->id ) );
		}
		if ( self::wants_notice( $walkin ) ) {
			// Already at the front: one message that says so, not two.
			$next = null !== $view['eta'] && $view['eta'] <= (int) self::settings()['next_minutes'];
			if ( $next ) {
				yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_walkins SET notified_next_at = %s WHERE id = %d", self::mysql( self::now() ), (int) $walkin->id ) );
			}
			$link = self::status_link( sanitize_text_field( wp_unslash( $_POST['page_url'] ?? '' ) ), $token );
			self::notify( $walkin, array(
				'sms'   => self::checked_in_text( $view, $link, $next, 'text' ),
				'email' => self::checked_in_text( $view, '', $next, 'email' ),
				'link'  => $link,
			), $next ? __( 'you are next', 'yatoon-booking-system' ) : __( 'you are on the waiting list', 'yatoon-booking-system' ), $next ? __( 'You are next', 'yatoon-booking-system' ) : __( 'You are checked in', 'yatoon-booking-system' ) );
		}
		wp_send_json_success( array( 'token' => $token, 'walkin' => $view ) );
	}

	public static function public_status() {
		self::public_guard( 'walkin_status', 240 );
		$walkin = self::by_token( wp_unslash( $_POST['token'] ?? '' ) );
		if ( ! $walkin ) {
			self::public_fail( __( 'We could not find your check-in. Please see the front desk.', 'yatoon-booking-system' ), 'missing' );
		}
		wp_send_json_success( array( 'walkin' => self::public_view( $walkin ) ) );
	}

	/**
	 * What the tablet welcome screen shows between customers: whether we are open and how many are waiting.
	 * No names, no wait promises.
	 */
	public static function public_summary() {
		self::public_guard( 'walkin_status', 240 );
		$state   = self::state( self::public_location( wp_unslash( $_POST['location_id'] ?? 0 ) ) );
		$waiting = count( (array) $state['queue'] );
		$open    = false;
		$free    = false;
		foreach ( (array) $state['staff'] as $member ) {
			if ( ! empty( $member['clocked_in'] ) ) {
				$open = true;
				if ( empty( $member['busy'] ) && empty( $member['on_break'] ) ) {
					$free = true;
				}
			}
		}
		wp_send_json_success( array( 'open' => $open, 'waiting' => $waiting, 'free' => $free && 0 === $waiting, 'hours' => self::welcome_hours() ) );
	}

	/** The customer takes themselves off the list. */
	public static function public_leave() {
		self::public_guard( 'walkin_status', 240 );
		global $wpdb;
		$walkin = self::by_token( wp_unslash( $_POST['token'] ?? '' ) );
		if ( ! $walkin ) {
			self::public_fail( __( 'We could not find your check-in. Please see the front desk.', 'yatoon-booking-system' ), 'missing' );
		}
		yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_walkins SET status = 'left', finished_at = %s WHERE id = %d AND status = 'waiting'", self::mysql( self::now() ), (int) $walkin->id ) );
		wp_send_json_success( array( 'walkin' => self::public_view( self::walkin( (int) $walkin->id ) ) ) );
	}

	/** Status page link for a text message; only links back to this site. */
	private static function status_link( $page_url, $token ) {
		$page_url = esc_url_raw( (string) $page_url );
		$home     = wp_parse_url( home_url() );
		$parts    = wp_parse_url( $page_url );
		if ( ! $page_url || empty( $parts['host'] ) || strtolower( $parts['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			$page_url = self::checkin_url();
		}
		if ( ! $page_url ) {
			return '';
		}
		$page_url = remove_query_arg( array( 'walkin', 'kiosk', 'key' ), strtok( $page_url, '#' ) );
		return add_query_arg( 'walkin', $token, $page_url );
	}

	/* ------------------------------------------------------------------
	 * Text messages (Pro, Twilio)
	 * ------------------------------------------------------------------ */

	/** Sends one message by every channel the customer chose. True if any went out. */
	private static function notify( $walkin, array $texts, $subject, $heading = '' ) {
		if ( ! $walkin ) {
			return false;
		}
		$sent = false;
		if ( ! empty( $walkin->sms_ok ) && '' !== (string) $walkin->customer_phone && self::sms_available() ) {
			$sent = (bool) YATOON_Twilio::send( (string) $walkin->customer_phone, $texts['sms'] );
		}
		$email = (string) ( $walkin->customer_email ?? '' );
		if ( '' !== $email && is_email( $email ) && self::email_available() ) {
			$link = isset( $texts['link'] ) ? (string) $texts['link'] : self::status_link( '', (string) $walkin->public_token );
			$sent = self::send_email( $email, $walkin, $subject, $heading, (string) $texts['email'], $link ) || $sent;
		}
		return $sent;
	}

	/** Branded email with the salon logo, phone and address, and an unsubscribe link. */
	private static function send_email( $to, $walkin, $subject, $heading, $message, $link ) {
		$salon   = self::salon_name();
		$subject = trim( preg_replace( '/[\r\n]+/', ' ', $salon . ': ' . $subject ) );
		$message = self::strip_salon_prefix( $message, $salon );
		$stop    = self::stop_url( $walkin );
		$contact = self::contact_lines();
		/* translators: %s: salon name. */
		$why     = sprintf( __( 'You are getting this because you joined the waiting list at %s today. We will only email you about this visit.', 'yatoon-booking-system' ), $salon );
		$label   = __( 'See your place in line', 'yatoon-booking-system' );
		$style   = (string) get_option( 'yatoon_email_template_style', 'modern' );

		$plain = $message;
		if ( $link ) {
			$plain .= "\n\n" . $label . ': ' . $link;
		}
		$plain .= "\n\n--\n" . $salon;
		foreach ( $contact as $row ) {
			$plain .= "\n" . $row['text'];
		}
		$plain .= "\n\n" . $why;
		if ( $stop ) {
			$plain .= "\n" . __( 'Unsubscribe', 'yatoon-booking-system' ) . ': ' . $stop;
		}

		$headers = array();
		if ( $stop ) {
			$headers[] = 'List-Unsubscribe: <' . esc_url_raw( $stop ) . '>';
			$headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
		}
		if ( 'plain' === $style || ! class_exists( 'YATOON_Email_Layout' ) ) {
			return (bool) wp_mail( $to, $subject, $plain, $headers );
		}

		$footer = esc_html( $why ) . ( $stop ? ' <a href="' . esc_url( $stop ) . '" style="color:inherit;text-decoration:underline;">' . esc_html__( 'Unsubscribe', 'yatoon-booking-system' ) . '</a>' : '' );
		$html   = YATOON_Email_Layout::notice(
			'' !== $heading ? $heading : $salon,
			$message,
			$link ? array( 'label' => $label, 'url' => $link ) : array(),
			$contact,
			$footer,
			$style
		);
		$type = static function () {
			return 'text/html';
		};
		$alt = static function ( $mailer ) use ( $plain ) {
			$mailer->AltBody = $plain; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
		};
		add_filter( 'wp_mail_content_type', $type );
		add_action( 'phpmailer_init', $alt );
		$ok = (bool) wp_mail( $to, $subject, $html, $headers );
		remove_filter( 'wp_mail_content_type', $type );
		remove_action( 'phpmailer_init', $alt );
		return $ok;
	}

	/** The salon name is already in the email header, so drop it from the start of the message. */
	private static function strip_salon_prefix( $text, $salon ) {
		$prefix = $salon . ': ';
		if ( 0 === strpos( $text, $prefix ) ) {
			$text = substr( $text, strlen( $prefix ) );
			$text = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $text, 0, 1 ) ) . mb_substr( $text, 1 ) : ucfirst( $text );
		}
		return $text;
	}

	/** Phone, address and website from Business details, as email lines. */
	private static function contact_lines() {
		$rows    = array();
		$phone   = trim( (string) get_option( 'yatoon_business_phone', '' ) );
		$address = trim( (string) get_option( 'yatoon_business_address', '' ) );
		$site    = trim( (string) get_option( 'yatoon_business_website', '' ) );
		if ( '' !== $phone ) {
			$rows[] = array( 'text' => $phone, 'href' => 'tel:' . preg_replace( '/[^0-9+]/', '', $phone ) );
		}
		if ( '' !== $address ) {
			$flat   = trim( preg_replace( '/\s*[\r\n]+\s*/', ', ', $address ) );
			$rows[] = array( 'text' => $flat, 'href' => 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $flat ) );
		}
		if ( '' !== $site ) {
			$rows[] = array( 'text' => preg_replace( '~^https?://~i', '', untrailingslashit( $site ) ), 'href' => esc_url_raw( $site ) );
		}
		return $rows;
	}

	/* ------------------------------------------------------------------
	 * Unsubscribe from emails about one visit
	 * ------------------------------------------------------------------ */

	private static function stop_url( $walkin ) {
		$token = $walkin ? preg_replace( '/[^A-Za-z0-9]/', '', (string) $walkin->public_token ) : '';
		return strlen( $token ) < 20 ? '' : add_query_arg( 'yatoon_walkin_stop', $token, home_url( '/' ) );
	}

	/**
	 * Link in the email. Opening it only asks; the stop happens on the button (a POST), so mail
	 * scanners that open links cannot unsubscribe anyone. Mail apps use the one-click POST.
	 */
	public static function handle_stop() {
		if ( empty( $_REQUEST['yatoon_walkin_stop'] ) || is_admin() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the signed token in the link is the credential.
			return;
		}
		$walkin = self::by_token( wp_unslash( $_REQUEST['yatoon_walkin_stop'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- by_token() strips everything but letters and digits.
		$post   = isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'];
		$done   = false;
		if ( $walkin && $post ) {
			global $wpdb;
			yatoon_db_update( $wpdb->prefix . 'yatoon_walkins', array( 'customer_email' => '' ), array( 'id' => (int) $walkin->id ) );
			$done = true;
		}
		self::stop_page( (bool) $walkin, $done );
	}

	private static function stop_page( $found, $done ) {
		$site  = self::salon_name();
		$color = self::theme()['primary'];
		$logo  = trim( (string) get_option( 'yatoon_business_logo', '' ) );
		if ( '' === $logo && absint( get_option( 'yatoon_business_logo_id', 0 ) ) ) {
			$logo = (string) wp_get_attachment_image_url( absint( get_option( 'yatoon_business_logo_id', 0 ) ), 'medium' );
		}
		if ( ! $found ) {
			$title = __( 'We could not find this check-in. It may already be finished or removed.', 'yatoon-booking-system' );
		} elseif ( $done ) {
			$title = __( 'You will not get any more emails about this visit.', 'yatoon-booking-system' );
		} else {
			$title = __( 'Stop emails about this visit?', 'yatoon-booking-system' );
		}
		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $site ); ?></title>
</head>
<body style="margin:0;background:#f4f5f8;font-family:Arial,Helvetica,sans-serif;color:#111827;">
<main style="max-width:460px;margin:12vh auto;padding:32px 24px;background:#fff;border-radius:16px;border:1px solid #e4e7ec;text-align:center;">
<?php if ( '' !== $logo ) : ?><img src="<?php echo esc_url( $logo ); ?>" alt="" style="max-width:160px;max-height:64px;margin:0 auto 12px;display:block;"><?php endif; ?>
<p style="margin:0 0 18px;color:#667085;font-weight:700;"><?php echo esc_html( $site ); ?></p>
<h1 style="font-size:20px;line-height:1.4;margin:0 0 20px;"><?php echo esc_html( $title ); ?></h1>
<?php if ( $found && ! $done ) : ?>
<form method="post" action=""><input type="hidden" name="yatoon_walkin_stop" value="<?php echo esc_attr( preg_replace( '/[^A-Za-z0-9]/', '', (string) wp_unslash( $_REQUEST['yatoon_walkin_stop'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- reduced to letters and digits. ?>"><button type="submit" style="background:<?php echo esc_attr( $color ); ?>;color:<?php echo esc_attr( self::readable_on( $color ) ); ?>;border:0;border-radius:10px;padding:13px 26px;font-size:16px;font-weight:700;cursor:pointer;"><?php esc_html_e( 'Unsubscribe', 'yatoon-booking-system' ); ?></button></form>
<?php endif; ?>
</main>
</body>
</html>
		<?php
		exit;
	}

	private static function salon_name() {
		$name = trim( (string) get_option( 'yatoon_business_name', '' ) );
		return wp_specialchars_decode( '' !== $name ? $name : (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/** Check-in confirmation. $channel is 'text' or 'email' and only changes the wording. */
	private static function checked_in_text( array $view, $link, $next = false, $channel = 'text' ) {
		$email = 'email' === $channel;
		if ( $next ) {
			$text = sprintf(
				/* translators: %s: salon name. */
				__( '%s: you are checked in and you are next. Please stay close to the front desk.', 'yatoon-booking-system' ),
				self::salon_name()
			);
		} elseif ( null !== $view['eta'] && $view['eta'] > 0 ) {
			$text = $email
				/* translators: 1: salon name, 2: place in line, 3: minutes. */
				? sprintf( __( '%1$s: you are checked in. You are number %2$d in line, about %3$d min. We will email you when it is almost your turn.', 'yatoon-booking-system' ), self::salon_name(), (int) $view['position'], (int) $view['eta'] )
				/* translators: 1: salon name, 2: place in line, 3: minutes. */
				: sprintf( __( '%1$s: you are checked in. You are number %2$d in line, about %3$d min. We will text you when it is almost your turn.', 'yatoon-booking-system' ), self::salon_name(), (int) $view['position'], (int) $view['eta'] );
		} else {
			$text = $email
				/* translators: %s: salon name. */
				? sprintf( __( '%s: you are checked in. We will email you when it is your turn.', 'yatoon-booking-system' ), self::salon_name() )
				/* translators: %s: salon name. */
				: sprintf( __( '%s: you are checked in. We will text you when it is your turn.', 'yatoon-booking-system' ), self::salon_name() );
		}
		return $link ? $text . ' ' . $link : $text;
	}

	/**
	 * "You're next" message: once, to each of the first customers in line who
	 * left a way to reach them, when their estimated wait drops to the
	 * configured minutes.
	 */
	private static function notify_next( array $state ) {
		if ( empty( $state['queue'] ) || ( ! self::sms_available() && ! self::email_available() ) ) {
			return;
		}
		global $wpdb;
		$limit = (int) self::settings()['next_minutes'];
		foreach ( $state['queue'] as $entry ) {
			if ( empty( $entry['notify'] ) || null === $entry['eta'] || $entry['eta'] > $limit ) {
				continue;
			}
			// Only the people at the front of the line, one per free chair.
			if ( $entry['position'] > 3 ) {
				break;
			}
			$claimed = yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_walkins SET notified_next_at = %s WHERE id = %d AND status = 'waiting' AND (sms_ok = 1 OR customer_email <> '') AND notified_next_at IS NULL", self::mysql( self::now() ), (int) $entry['id'] ) );
			if ( $claimed ) {
				/* translators: %s: salon name. */
				$text = sprintf( __( '%s: you are next! Please come back to the front desk now.', 'yatoon-booking-system' ), self::salon_name() );
				self::notify( self::walkin( (int) $entry['id'] ), array( 'sms' => $text, 'email' => $text ), __( 'you are next', 'yatoon-booking-system' ), __( 'You are next', 'yatoon-booking-system' ) );
			}
		}
	}

	/** "Ready now" message when the desk assigns the walk-in. */
	private static function notify_ready( $walkin_id, $staff_id ) {
		global $wpdb;
		if ( ! self::sms_available() && ! self::email_available() ) {
			return;
		}
		$claimed = yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_walkins SET notified_ready_at = %s, notified_next_at = COALESCE(notified_next_at, %s) WHERE id = %d AND (sms_ok = 1 OR customer_email <> '') AND notified_ready_at IS NULL", self::mysql( self::now() ), self::mysql( self::now() ), absint( $walkin_id ) ) );
		if ( ! $claimed ) {
			return;
		}
		$name = self::first_name( (string) yatoon_db_get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}yatoon_staff WHERE id = %d", absint( $staff_id ) ) ) );
		/* translators: 1: salon name, 2: team member's first name. */
		$text = sprintf( __( '%1$s: it is your turn! %2$s is ready for you now.', 'yatoon-booking-system' ), self::salon_name(), $name );
		self::notify( self::walkin( $walkin_id ), array( 'sms' => $text, 'email' => $text ), __( 'it is your turn', 'yatoon-booking-system' ), __( 'It is your turn', 'yatoon-booking-system' ) );
	}

	/* ------------------------------------------------------------------
	 * Check-in page (shortcode)
	 * ------------------------------------------------------------------ */


	/**
	 * The look of the check-in page, resolved the same way the booking page resolves it: a named template
	 * (Beauty, Clean, Luxury) brings its own palette; Custom uses the colors saved under Appearance.
	 * Radii and font follow the Shape & Typography settings. Returns plain values, already sanitised.
	 */
	public static function theme() {
		$template = sanitize_key( (string) get_option( 'yatoon_booking_template', 'beauty' ) );
		$named    = array(
			'beauty' => array( '#db2777', '#1a1a1a' ),
			'clean'  => array( '#2563eb', '#111827' ),
			'luxury' => array( '#92722a', '#1a1109' ),
		);
		if ( isset( $named[ $template ] ) ) {
			$primary = $named[ $template ][0];
			$ink     = $named[ $template ][1];
			$page    = '';
		} else {
			$primary = sanitize_hex_color( (string) get_option( 'yatoon_primary_color', '#ec4899' ) );
			$ink     = sanitize_hex_color( (string) get_option( 'yatoon_text_color', '#1a1a1a' ) );
			$page    = sanitize_hex_color( (string) get_option( 'yatoon_plugin_page_bg_color', '' ) );
		}
		$primary = $primary ? $primary : '#111827';
		$ink     = $ink ? $ink : '#111827';
		$btn_r   = max( 0, min( 28, (int) get_option( 'sbs_button_radius', get_option( 'yatoon_button_radius', 8 ) ) ) );
		$card_r  = max( 0, min( 28, (int) get_option( 'sbs_card_radius', get_option( 'yatoon_card_radius', 12 ) ) ) );
		$fonts   = array(
			'inter' => 'Inter', 'poppins' => 'Poppins', 'roboto' => 'Roboto', 'montserrat' => 'Montserrat', 'lato' => 'Lato',
			'playfair' => 'Playfair Display', 'oswald' => 'Oswald', 'nunito' => 'Nunito', 'raleway' => 'Raleway', 'ubuntu' => 'Ubuntu',
		);
		$key  = (string) get_option( 'sbs_font_family', get_option( 'yatoon_font_family', 'system' ) );
		$font = isset( $fonts[ $key ] ) ? "'" . $fonts[ $key ] . "', system-ui, -apple-system, sans-serif" : 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif';
		return array(
			'primary' => $primary,
			'on'      => self::readable_on( $primary ),
			'ink'     => $ink,
			'page'    => $page ? $page : 'color-mix(in srgb, ' . $primary . ' 5%, #f8f9fc)',
			'btn_r'   => $btn_r,
			'card_r'  => $card_r,
			'font'    => $font,
		);
	}

	/** Dark or white text, whichever reads better on this background color. */
	private static function readable_on( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		$hex = 3 === strlen( $hex ) ? $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2] : $hex;
		$lum = 0;
		foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
			$c    = hexdec( substr( $hex, $i * 2, 2 ) ) / 255;
			$lum += $weight * ( $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 ) );
		}
		return $lum > 0.18 ? '#111827' : '#ffffff';
	}

	/** The theme as CSS custom properties, for a style attribute. */
	public static function theme_style( $with_page = false ) {
		$t   = self::theme();
		$css = '--ywc-accent:' . $t['primary'] . ';--ywc-on-accent:' . $t['on'] . ';--ywc-ink:' . $t['ink'] . ';--ywc-btn-r:' . $t['btn_r'] . 'px;--ywc-card-r:' . $t['card_r'] . 'px;--ywc-font:' . $t['font'];
		if ( $with_page ) {
			$css .= ';--ywc-page:' . $t['page'];
		}
		return $css;
	}

	public static function shortcode( $atts = array() ) {
		$atts = shortcode_atts( array( 'location' => 0, 'kiosk' => '' ), (array) $atts, self::SHORTCODE );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- shared cache-plugin constant.
		}
		if ( ! self::$preview ) { self::install(); }
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display switch only.
		$paired = self::request_paired();
		$kiosk  = ( $paired || self::$preview ) && ( in_array( strtolower( (string) $atts['kiosk'] ), array( '1', 'yes', 'true' ), true ) || ! empty( $_GET['kiosk'] ) );
		$opts0  = self::settings();
		// Who may check in here: the paired tablet, a salon preview, or anyone when phones are allowed.
		$allowed = ( self::$preview || $opts0['self_checkin'] ) && ( self::$preview || $paired || 'phones' === $opts0['checkin_access'] );
		$locked  = $opts0['self_checkin'] && ! $allowed;
		$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
		$js     = is_readable( YATOON_PLUGIN_DIR . 'assets/js/walkin-checkin' . $suffix . '.js' ) ? 'assets/js/walkin-checkin' . $suffix . '.js' : 'assets/js/walkin-checkin.js';
		$css    = is_readable( YATOON_PLUGIN_DIR . 'assets/css/walkin-checkin' . $suffix . '.css' ) ? 'assets/css/walkin-checkin' . $suffix . '.css' : 'assets/css/walkin-checkin.css';
		wp_enqueue_style( 'yatoon-walkin-checkin', YATOON_PLUGIN_URL . $css, array(), self::asset_version( $css ) );
		wp_style_add_data( 'yatoon-walkin-checkin', 'rtl', 'replace' );
		$opts      = self::settings();
		$book_url  = '';
		if ( ! self::$preview && $kiosk && $opts['kiosk_qr'] && class_exists( 'YATOON_Email_Layout' ) ) {
			$book_url = (string) YATOON_Email_Layout::booking_url();
		}
		$qr_ready = $book_url && is_readable( YATOON_PLUGIN_DIR . 'assets/vendor/qrcode-generator/qrcode.js' );
		if ( $qr_ready ) {
			wp_enqueue_script( 'yatoon-qrcode', YATOON_PLUGIN_URL . 'assets/vendor/qrcode-generator/qrcode.js', array(), '2.0.4', true );
		}
		// Language buttons for the tablet: only the languages the salon turned on for customers.
		$languages = array();
		$lang_now  = '';
		$lang_def  = '';
		if ( ( self::$preview || ! $kiosk || $opts['kiosk_languages'] ) && class_exists( 'YATOON_Customer_Language' ) ) {
			$enabled = (array) YATOON_Customer_Language::languages();
			if ( count( $enabled ) > 1 ) {
				foreach ( $enabled as $code => $unused ) {
					$languages[] = array( 'code' => (string) $code, 'label' => YATOON_Customer_Language::selector_label( $code ), 'short' => YATOON_Customer_Language::selector_short_label( $code ), 'flag' => YATOON_Customer_Language::selector_flag( $code ), 'html' => str_replace( '_', '-', (string) $code ) );
				}
				$lang_now = (string) YATOON_Customer_Language::language();
				$lang_def = isset( $enabled['en_US'] ) ? 'en_US' : (string) key( $enabled );
			}
		}
		wp_enqueue_script( 'yatoon-walkin-checkin', YATOON_PLUGIN_URL . $js, $qr_ready ? array( 'yatoon-qrcode' ) : array(), self::asset_version( $js ), true );
		wp_localize_script( 'yatoon-walkin-checkin', 'yatoonWalkinCheckin', array(
			'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( self::PUBLIC_NONCE ),
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display switch only; the location is checked against active locations.
			'location' => self::public_location( $atts['location'] ? $atts['location'] : wp_unslash( $_GET['location'] ?? 0 ) ),
			'kiosk'    => $kiosk,
			'device'   => $paired ? self::paired_key() : '',
			'stamp'    => $allowed && ! $paired && ! self::$preview ? self::form_stamp() : '',
			'locked'   => $locked,
			'preview'  => self::$preview,
			'timeout'  => self::settings()['kiosk_timeout'],
			'languages'   => $languages,
			'langNow'     => $lang_now,
			'langDefault' => $lang_def,
			'bookUrl'     => $qr_ready ? $book_url : '',
			'hours'       => self::welcome_hours(),
			'welcome'  => $kiosk && ( self::$preview || $opts0['self_checkin'] ) && $opts0['kiosk_welcome'],
			'sms'      => self::sms_available(),
			'email'    => self::email_available(),
			'require'  => self::settings()['require_contact'],
			'needService' => self::settings()['require_service'],
			// Server messages come back in the language this page is shown in.
			'lang'        => class_exists( 'YATOON_Customer_Language' ) ? (string) YATOON_Customer_Language::language() : '',
			'phoneHint'   => self::phone_placeholder(),
			'phone'       => self::phone_config(),
			'services' => $allowed ? self::public_services() : array(),
			'i18n'     => array(
				'title'      => __( 'Customer check-in', 'yatoon-booking-system' ),
				'welcomeTag'   => __( 'Customer waitlist', 'yatoon-booking-system' ),
				'welcomeTitle' => __( 'Welcome!', 'yatoon-booking-system' ),
				'welcomeSub'   => __( 'Join our waiting list', 'yatoon-booking-system' ),
				/* translators: %d: number of people waiting. */
				'welcomeWaiting' => __( 'Waiting now: %d', 'yatoon-booking-system' ),
				'welcomeNone'  => __( 'No wait right now', 'yatoon-booking-system' ),
				'welcomeClosed' => __( 'Check-in opens when our team is in', 'yatoon-booking-system' ),
				'hoursOpen' => __( 'Open now', 'yatoon-booking-system' ),
				'hoursClosed' => __( 'Closed now', 'yatoon-booking-system' ),
				'hoursTodayClosed' => __( 'Closed today', 'yatoon-booking-system' ),
				'hoursBreak' => __( 'On a break', 'yatoon-booking-system' ),
				'closedHours' => __( 'We are closed right now. Please come back during our opening hours.', 'yatoon-booking-system' ),
				'lockedTitle' => __( 'Check in at the front desk', 'yatoon-booking-system' ),
				'lockedText'  => __( 'Please use the tablet at our front desk to join the waiting list. We will let you know when it is your turn.', 'yatoon-booking-system' ),
				'language'     => __( 'Language', 'yatoon-booking-system' ),
				'bookQr'       => __( 'Scan to book online', 'yatoon-booking-system' ),
				'welcomeTap'   => __( 'Tap to check in', 'yatoon-booking-system' ),
				'intro'      => __( 'Join the waiting list. We will let you know when it is your turn.', 'yatoon-booking-system' ),
				'name'       => __( 'Your name', 'yatoon-booking-system' ),
				'phone'      => __( 'Mobile number', 'yatoon-booking-system' ),
				'optional'   => __( 'optional', 'yatoon-booking-system' ),
				'email'      => __( 'Email', 'yatoon-booking-system' ),
				'needPhone'  => __( 'Please enter your phone number.', 'yatoon-booking-system' ),
				'needEmail'  => __( 'Please enter your email address.', 'yatoon-booking-system' ),
				'contactHint' => __( 'Add an email or a phone number so we can reach you.', 'yatoon-booking-system' ),
				'emailNote'  => __( 'We will email you when it is almost your turn. Only about this visit.', 'yatoon-booking-system' ),
				'services'   => __( 'What would you like today?', 'yatoon-booking-system' ),
				'servicesHint' => __( 'Choose up to 4. Not sure? Skip this and tell us at the desk.', 'yatoon-booking-system' ),
				'servicesNeed' => __( 'Choose up to 4, so we can plan your time.', 'yatoon-booking-system' ),
				'needService'  => __( 'Please select at least one main service before checking in.', 'yatoon-booking-system' ),
				/* translators: %s: service name. */
				'needOption'   => __( 'Please choose an option for %s.', 'yatoon-booking-system' ),
				'phoneNote'    => __( 'We may call or text you about your visit, and use your number to find your customer profile.', 'yatoon-booking-system' ),
				'requiredNote' => __( 'Required field', 'yatoon-booking-system' ),
				'badPhone'     => __( 'Please enter a valid phone number.', 'yatoon-booking-system' ),
				'badPhoneUs'   => __( 'Please enter a valid 10-digit US phone number.', 'yatoon-booking-system' ),
				'sms'        => __( 'Text me when it is almost my turn', 'yatoon-booking-system' ),
				'smsNote'    => __( 'Up to 3 texts about this visit only. Message and data rates may apply.', 'yatoon-booking-system' ),
				'submit'     => __( 'Check in', 'yatoon-booking-system' ),
				'sending'    => __( 'Checking you in…', 'yatoon-booking-system' ),
				/* translators: %s: customer's first name. */
				'hello'      => __( 'You are checked in, %s!', 'yatoon-booking-system' ),
				'position'   => __( 'Your place in line', 'yatoon-booking-system' ),
				'wait'       => __( 'Estimated wait', 'yatoon-booking-system' ),
				/* translators: %d: number of minutes. */
				'aboutMin'   => __( 'about %d min', 'yatoon-booking-system' ),
				'soon'       => __( 'any minute now', 'yatoon-booking-system' ),
				'unknown'    => __( 'we will let you know', 'yatoon-booking-system' ),
				'stayClose'  => __( 'Keep this page open, or stay close to the front desk.', 'yatoon-booking-system' ),
				'takeSeat'   => __( 'Please take a seat. We will call your name.', 'yatoon-booking-system' ),
				'willText'   => __( 'We will text you when it is almost your turn.', 'yatoon-booking-system' ),
				'willEmail'  => __( 'We will email you when it is almost your turn.', 'yatoon-booking-system' ),
				'willBoth'   => __( 'We will text and email you when it is almost your turn.', 'yatoon-booking-system' ),
				'yourTurn'   => __( 'It is your turn!', 'yatoon-booking-system' ),
				/* translators: %s: team member's first name. */
				'withStaff'  => __( '%s is ready for you. Please come to the front desk.', 'yatoon-booking-system' ),
				'readyNoName'=> __( 'Please come to the front desk.', 'yatoon-booking-system' ),
				'done'       => __( 'Thanks for visiting! See you next time.', 'yatoon-booking-system' ),
				'left'       => __( 'You are no longer on the waiting list.', 'yatoon-booking-system' ),
				'leave'      => __( 'I can’t wait – take me off the list', 'yatoon-booking-system' ),
				'confirmLeave' => __( 'Take yourself off the waiting list?', 'yatoon-booking-system' ),
				'again'      => __( 'Check in someone else', 'yatoon-booking-system' ),
				/* translators: %d: seconds before the screen resets. */
				'kioskReset' => __( 'This screen resets in %d seconds.', 'yatoon-booking-system' ),
				'closed'     => __( 'Online check-in is not available right now. Please see the front desk.', 'yatoon-booking-system' ),
				'error'      => __( 'Something went wrong. Please try again or see the front desk.', 'yatoon-booking-system' ),
				/* translators: %d: number of minutes. */
				'minutes'    => __( '%d min', 'yatoon-booking-system' ),
			),
		) );
		$style = ' style="' . esc_attr( self::theme_style() ) . '"';
		return '<div class="ywc' . ( $kiosk ? ' ywc-kiosk' : '' ) . '" data-yatoon-walkin-checkin' . $style . '><noscript>' . esc_html__( 'Please turn on JavaScript to check in, or see the front desk.', 'yatoon-booking-system' ) . '</noscript></div>';
	}

	/* ------------------------------------------------------------------
	 * Tablet kiosk app
	 * ------------------------------------------------------------------ */

	/** Version string that changes with the file, so a tablet never keeps running an old copy. */
	private static function asset_version( $relative ) {
		$file = YATOON_PLUGIN_DIR . $relative;
		return YATOON_VERSION . ( is_readable( $file ) ? '.' . filemtime( $file ) : '' );
	}

	/** Local file of the business logo, when it is in the uploads folder. */
	private static function logo_file() {
		$id = absint( get_option( 'yatoon_business_logo_id', 0 ) );
		if ( $id ) {
			$file = get_attached_file( $id );
			if ( $file && is_readable( $file ) ) {
				return $file;
			}
		}
		$url = trim( (string) get_option( 'yatoon_business_logo', '' ) );
		if ( '' !== $url ) {
			$up = wp_get_upload_dir();
			if ( 0 === strpos( $url, $up['baseurl'] ) ) {
				$file = $up['basedir'] . strtok( substr( $url, strlen( $up['baseurl'] ) ), '?' );
				if ( is_readable( $file ) ) {
					return $file;
				}
			}
		}
		return '';
	}

	/**
	 * Square app icon made from the business logo (logo centered on white), so the home-screen icon
	 * is never stretched or cropped. Falls back to the plugin icon when there is no usable logo.
	 */
	public static function app_icon( $size ) {
		$size = absint( $size );
		$file = self::logo_file();
		if ( $file && function_exists( 'imagecreatetruecolor' ) ) {
			$up   = wp_get_upload_dir();
			$name = 'walkin-icon-' . $size . '-' . substr( md5( $file . '|' . (string) filemtime( $file ) ), 0, 10 ) . '.png';
			$dir  = trailingslashit( $up['basedir'] ) . 'yatoon-assets/';
			if ( is_readable( $dir . $name ) || ( wp_mkdir_p( $dir ) && self::make_icon( $file, $dir . $name, $size ) ) ) {
				return trailingslashit( $up['baseurl'] ) . 'yatoon-assets/' . $name;
			}
		}
		return class_exists( 'YATOON_PWA' ) ? YATOON_PWA::get_app_icon_url( $size > 256 ? 512 : 192 ) : '';
	}

	private static function make_icon( $src, $dest, $size ) {
		$info = @getimagesize( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- unreadable images simply fall back to the default icon.
		if ( ! $info ) {
			return false;
		}
		$img = false;
		if ( IMAGETYPE_PNG === $info[2] ) {
			$img = @imagecreatefrompng( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} elseif ( IMAGETYPE_JPEG === $info[2] ) {
			$img = @imagecreatefromjpeg( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} elseif ( IMAGETYPE_GIF === $info[2] ) {
			$img = @imagecreatefromgif( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		} elseif ( defined( 'IMAGETYPE_WEBP' ) && IMAGETYPE_WEBP === $info[2] && function_exists( 'imagecreatefromwebp' ) ) {
			$img = @imagecreatefromwebp( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( ! $img ) {
			return false;
		}
		$w      = imagesx( $img );
		$h      = imagesy( $img );
		$canvas = imagecreatetruecolor( $size, $size );
		imagefill( $canvas, 0, 0, imagecolorallocate( $canvas, 255, 255, 255 ) );
		$box   = $size * 0.72;
		$scale = min( $box / max( 1, $w ), $box / max( 1, $h ) );
		$nw    = max( 1, (int) round( $w * $scale ) );
		$nh    = max( 1, (int) round( $h * $scale ) );
		imagealphablending( $canvas, true );
		imagecopyresampled( $canvas, $img, (int) floor( ( $size - $nw ) / 2 ), (int) floor( ( $size - $nh ) / 2 ), 0, 0, $nw, $nh, $w, $h );
		$ok = imagepng( $canvas, $dest, 6 );
		imagedestroy( $img );
		imagedestroy( $canvas );
		return (bool) $ok;
	}

	/** Kiosk address of the check-in page, for one location or all. */
	public static function kiosk_url( $location_id = 0, $key = '' ) {
		$url = self::checkin_url();
		if ( ! $url ) {
			return '';
		}
		$args = array( 'kiosk' => 1 );
		if ( absint( $location_id ) ) {
			$args['location'] = absint( $location_id );
		}
		if ( '' !== (string) $key ) {
			$args['key'] = (string) $key;
		}
		return add_query_arg( $args, $url );
	}

	/** Web app manifest, so a tablet can add the kiosk to its home screen and open it full screen. */
	/** Home-screen icons: square versions of the logo, or the plugin default. */
	private static function manifest_icons() {
		if ( '' !== self::logo_file() ) {
			$icons = array();
			foreach ( array( 192, 512 ) as $size ) {
				$url = self::app_icon( $size );
				if ( $url && '.png' === substr( strtok( $url, '?' ), -4 ) && false !== strpos( $url, 'walkin-icon-' ) ) {
					$icons[] = array( 'src' => $url, 'sizes' => $size . 'x' . $size, 'type' => 'image/png', 'purpose' => 'any' );
				}
			}
			if ( $icons ) {
				return $icons;
			}
		}
		return class_exists( 'YATOON_PWA' ) ? YATOON_PWA::get_manifest_icons() : array();
	}

	public static function kiosk_manifest() {
		$location = self::public_location( wp_unslash( $_GET['location'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public, read-only file.
		// The home-screen app remembers the private link only when it was installed from that link.
		$start    = self::kiosk_url( $location, self::paired_key() );
		if ( ! $start ) {
			status_header( 404 );
			exit;
		}
		$path  = (string) wp_parse_url( self::checkin_url(), PHP_URL_PATH );
		$site  = self::salon_name();
		$color = self::theme()['primary'];
		nocache_headers();
		header( 'Content-Type: application/manifest+json; charset=utf-8' );
		echo wp_json_encode( array(
			/* translators: %s: business name. */
			'name'             => sprintf( __( '%s check-in', 'yatoon-booking-system' ), $site ),
			'short_name'       => __( 'Check-in', 'yatoon-booking-system' ),
			'id'               => $start,
			'start_url'        => $start,
			'scope'            => trailingslashit( '' !== $path ? $path : '/' ),
			'display'          => 'standalone',
			'orientation'      => 'any',
			'background_color' => '#f8f9fc',
			'theme_color'      => $color ? $color : '#111827',
			'lang'             => get_bloginfo( 'language' ),
			'icons'            => self::manifest_icons(),
		), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}

	/** Private, read-only simulation of the customer check-in experience. */
	public static function preview_page() {
		if ( ! isset( $_GET['yatoon_walkin_preview'] ) ) { return; }
		$mode = sanitize_key( wp_unslash( $_GET['yatoon_walkin_preview'] ) );
		$nonce = isset( $_GET['preview_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['preview_nonce'] ) ) : '';
		if ( ! in_array( $mode, array( 'phone', 'tablet' ), true ) || ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( 'yatoon_manage_bookings' ) || ! wp_verify_nonce( $nonce, 'yatoon_walkin_preview' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'yatoon-booking-system' ), '', array( 'response' => 403 ) );
		}
		self::$preview = true;
		$markup = self::shortcode( array( 'kiosk' => 'tablet' === $mode ? '1' : '' ) );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		?><!doctype html><html <?php language_attributes(); ?>><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title><?php esc_html_e( 'Check-in preview', 'yatoon-booking-system' ); ?></title><?php wp_print_styles( array( 'yatoon-walkin-checkin' ) ); ?><style>body{margin:0;background:#f4f5f8;font-family:system-ui,sans-serif}.ywc-preview-notice{padding:14px;text-align:center;background:#fff4d6;color:#553900;font-size:14px}.ywc-preview-frame{margin:24px auto;max-width:<?php echo 'phone' === $mode ? '390px' : '1100px'; ?>;padding:16px;box-sizing:border-box}.ywc-preview-frame .ywc-kiosk{min-height:65vh}</style></head><body><div class="ywc-preview-notice" role="status"><strong><?php esc_html_e( 'Check-in preview', 'yatoon-booking-system' ); ?></strong> — <?php esc_html_e( 'Preview only: simulated check-ins do not join the waiting list or send messages.', 'yatoon-booking-system' ); ?></div><main class="ywc-preview-frame"><?php echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- generated by shortcode(). ?></main><?php wp_print_scripts( array( 'yatoon-walkin-checkin' ) ); ?></body></html><?php
		exit;
	}

	/**
	 * The check-in page opened with ?kiosk=1 is drawn without the theme: no menus or links to wander off to,
	 * large touch targets, and the tags a tablet needs to install it as a full-screen app.
	 */
	public static function kiosk_page() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display switch only.
		if ( empty( $_GET['kiosk'] ) || is_admin() || ! is_singular( 'page' ) || ! self::request_paired() ) {
			return;
		}
		$page_id = self::checkin_page_id();
		if ( ! $page_id || (int) get_queried_object_id() !== $page_id ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the location is checked against active locations.
		$location = self::public_location( wp_unslash( $_GET['location'] ?? 0 ) );
		$markup   = self::shortcode( array( 'kiosk' => '1', 'location' => $location ) );
		$site     = self::salon_name();
		$color    = self::theme()['primary'];
		$logo     = trim( (string) get_option( 'yatoon_business_logo', '' ) );
		if ( '' === $logo && absint( get_option( 'yatoon_business_logo_id', 0 ) ) ) {
			$logo = (string) wp_get_attachment_image_url( absint( get_option( 'yatoon_business_logo_id', 0 ) ), 'medium' );
		}
		$opts     = self::settings();
		$icon     = self::app_icon( 180 );
		$manifest = add_query_arg( array_filter( array( 'action' => 'yatoon_walkin_manifest', 'location' => $location, 'key' => self::paired_key() ) ), admin_url( 'admin-ajax.php' ) );
		nocache_headers();
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( sprintf( /* translators: %s: business name. */ __( '%s check-in', 'yatoon-booking-system' ), $site ) ); ?></title>
<link rel="manifest" href="<?php echo esc_url( $manifest ); ?>">
<meta name="theme-color" content="<?php echo esc_attr( $color ? $color : '#111827' ); ?>">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="<?php echo esc_attr( __( 'Check-in', 'yatoon-booking-system' ) ); ?>">
<?php if ( $icon ) : ?><link rel="apple-touch-icon" href="<?php echo esc_url( $icon ); ?>">
<?php endif; ?>
<?php wp_print_styles( array( 'yatoon-walkin-checkin' ) ); ?>
</head>
<body class="ywc-kiosk-body" style="<?php echo esc_attr( self::theme_style( true ) ); ?>">
<?php $show_logo = '' !== $logo && $opts['kiosk_logo']; $show_name = $opts['kiosk_name'] && '' !== $site; ?>
<?php if ( $show_logo || $show_name ) : ?><header class="ywc-kiosk-head"><?php if ( $show_logo ) : ?><img src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $show_name ? '' : $site ); ?>"><?php endif; ?><?php if ( $show_name ) : ?><span><?php echo esc_html( $site ); ?></span><?php endif; ?></header>
<?php endif; ?>
<main class="ywc-kiosk-main"><?php echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built by shortcode() from escaped parts. ?></main>
<?php wp_print_scripts( array( 'yatoon-walkin-checkin' ) ); ?>
</body>
</html>
		<?php
		exit;
	}

	/* ------------------------------------------------------------------
	 * Admin page
	 * ------------------------------------------------------------------ */

	public static function add_menu() {
		add_submenu_page( 'yatoon-booking-system', __( 'Walk-ins & turns', 'yatoon-booking-system' ), __( 'Walk-ins & turns', 'yatoon-booking-system' ), 'yatoon_manage_bookings', self::PAGE, array( __CLASS__, 'render' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Yatoon owns this capability.
	}

	public static function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
		$js     = is_readable( YATOON_PLUGIN_DIR . 'assets/js/admin-walkins' . $suffix . '.js' ) ? 'assets/js/admin-walkins' . $suffix . '.js' : 'assets/js/admin-walkins.js';
		$css    = is_readable( YATOON_PLUGIN_DIR . 'assets/css/admin-walkins' . $suffix . '.css' ) ? 'assets/css/admin-walkins' . $suffix . '.css' : 'assets/css/admin-walkins.css';
		wp_enqueue_style( 'yatoon-admin-walkins', YATOON_PLUGIN_URL . $css, array(), self::asset_version( $css ) );
		wp_style_add_data( 'yatoon-admin-walkins', 'rtl', 'replace' );
		$deps = array();
		if ( is_readable( YATOON_PLUGIN_DIR . 'assets/vendor/qrcode-generator/qrcode.js' ) ) {
			wp_enqueue_script( 'yatoon-qrcode', YATOON_PLUGIN_URL . 'assets/vendor/qrcode-generator/qrcode.js', array(), '2.0.4', true );
			$deps[] = 'yatoon-qrcode';
		}
		wp_enqueue_script( 'yatoon-admin-walkins', YATOON_PLUGIN_URL . $js, $deps, self::asset_version( $js ), true );
		$title = class_exists( 'YATOON_Staff_Terminology' ) ? YATOON_Staff_Terminology::admin_title( true ) : __( 'team member', 'yatoon-booking-system' );
		wp_localize_script( 'yatoon-admin-walkins', 'yatoonWalkins', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'previewPhone' => add_query_arg( array( 'yatoon_walkin_preview' => 'phone', 'preview_nonce' => wp_create_nonce( 'yatoon_walkin_preview' ) ), home_url( '/' ) ),
			'previewTablet' => add_query_arg( array( 'yatoon_walkin_preview' => 'tablet', 'preview_nonce' => wp_create_nonce( 'yatoon_walkin_preview' ) ), home_url( '/' ) ),
			'i18n'    => array(
				'waiting'        => __( 'Waiting', 'yatoon-booking-system' ),
				'inService'      => _x( 'In service', 'walk-in status', 'yatoon-booking-system' ),
				'turnList'       => __( 'Turn list', 'yatoon-booking-system' ),
				'notIn'          => __( 'Not clocked in', 'yatoon-booking-system' ),
				'addWalkin'      => __( 'Add walk-in', 'yatoon-booking-system' ),
				'name'           => __( 'Customer name', 'yatoon-booking-system' ),
				'phone'          => __( 'Phone (optional)', 'yatoon-booking-system' ),
				'services'       => __( 'Services', 'yatoon-booking-system' ),
				/* translators: %s: service name. */
				'needOption'     => __( 'Please choose an option for %s.', 'yatoon-booking-system' ),
				'anyTech'        => __( 'Anyone (next in turn)', 'yatoon-booking-system' ),
				'requested'      => __( 'Asked for', 'yatoon-booking-system' ),
				'guests'         => __( 'Guests', 'yatoon-booking-system' ),
				'note'           => __( 'Note', 'yatoon-booking-system' ),
				'add'            => __( 'Add to waiting list', 'yatoon-booking-system' ),
				'cancel'         => __( 'Cancel', 'yatoon-booking-system' ),
				/* translators: %s: team member's name. */
				'assignTo'       => __( 'Assign to %s', 'yatoon-booking-system' ),
				'assign'         => __( 'Assign', 'yatoon-booking-system' ),
				'chooseTech'     => __( 'Someone else…', 'yatoon-booking-system' ),
				'noOneFree'      => __( 'No one is free right now', 'yatoon-booking-system' ),
				'left'           => _x( 'Left', 'walk-in customer left without being served', 'yatoon-booking-system' ),
				'done'           => __( 'Done', 'yatoon-booking-system' ),
				'backToQueue'    => __( 'Back to list', 'yatoon-booking-system' ),
				/* translators: %d: number of minutes. */
				'waitMin'        => __( 'waiting %d min', 'yatoon-booking-system' ),
				/* translators: %s: time of day. */
				'until'          => __( 'until %s', 'yatoon-booking-system' ),
				/* translators: 1: start time, 2: expected end time. */
				'started'        => __( 'Started %1$s · ends about %2$s', 'yatoon-booking-system' ),
				'overdue'        => __( 'Running over', 'yatoon-booking-system' ),
				'emptyQueue'     => __( 'No one is waiting.', 'yatoon-booking-system' ),
				'emptyService'   => __( 'No walk-ins in service.', 'yatoon-booking-system' ),
				/* translators: %d: number of walk-ins served today. */
				'doneToday'      => __( 'Served today: %d', 'yatoon-booking-system' ),
				'turns'          => __( 'Turns', 'yatoon-booking-system' ),
				'available'      => __( 'Free', 'yatoon-booking-system' ),
				/* translators: %s: time when the team member is free again. */
				'busy'           => __( 'Busy %s', 'yatoon-booking-system' ),
				/* translators: %s: time when the break ends. */
				'onBreak'        => __( 'Break %s', 'yatoon-booking-system' ),
				/* translators: %s: time of the next appointment. */
				'nextAppt'       => __( 'Appt %s', 'yatoon-booking-system' ),
				'clockIn'        => __( 'Clock in', 'yatoon-booking-system' ),
				'clockOut'       => __( 'Clock out', 'yatoon-booking-system' ),
				'break'          => __( 'Break', 'yatoon-booking-system' ),
				'back'           => __( 'Back', 'yatoon-booking-system' ),
				'clockedOut'     => __( 'Clocked out', 'yatoon-booking-system' ),
				/* translators: %s: team member's name. */
				'reasonBusy'     => __( '%s is busy right now', 'yatoon-booking-system' ),
				/* translators: %s: team member's name. */
				'reasonNotIn'    => __( '%s has not clocked in', 'yatoon-booking-system' ),
				/* translators: %s: team member's name. */
				'reasonService'  => __( '%s does not do this service', 'yatoon-booking-system' ),
				/* translators: %s: team member's name. */
				'reasonAppt'     => __( '%s has an appointment soon', 'yatoon-booking-system' ),
				'settings'       => __( 'Turn rules', 'yatoon-booking-system' ),
				'halfServices'   => __( 'Services that count as half a turn', 'yatoon-booking-system' ),
				'halfBelow'      => __( 'Also count services under this price as half a turn (0 = off)', 'yatoon-booking-system' ),
				/* translators: %s: singular staff title, for example nail technician. */
				'requestCounts'  => sprintf( __( 'A customer who asks for a specific %s counts as that person’s turn', 'yatoon-booking-system' ), $title ),
				'apptCounts'     => __( 'Booked appointments count as turns', 'yatoon-booking-system' ),
				/* translators: %s: singular staff title, for example nail technician. */
				'blockOnline'    => sprintf( __( 'While a walk-in is in service, block that %s for online booking', 'yatoon-booking-system' ), $title ),
				'holdWaiting'    => __( 'Keep the time for people already waiting free online, so nobody can book it', 'yatoon-booking-system' ),
				/* translators: %s: team member's name. */
				'holdingFor'     => __( 'Time held for %s', 'yatoon-booking-system' ),
				'holdChange'     => __( 'Hold for', 'yatoon-booking-system' ),
				'holdAuto'       => __( 'Automatic', 'yatoon-booking-system' ),
				'holdRequested'  => __( 'The customer asked for this person.', 'yatoon-booking-system' ),
				'holdNone'       => __( 'No time is held yet. That team member is not clocked in.', 'yatoon-booking-system' ),
				'defaultMinutes' => __( 'Minutes to plan for a walk-in who has no service chosen', 'yatoon-booking-system' ),
				'autoLeave'      => __( 'Take someone off the waiting list after this many minutes if they have not been seen (0 = never)', 'yatoon-booking-system' ),
				'save'           => __( 'Save', 'yatoon-booking-system' ),
				'location'       => __( 'Location', 'yatoon-booking-system' ),
				'error'          => __( 'Something went wrong. Please try again.', 'yatoon-booking-system' ),
				'confirmLeft'    => __( 'Remove this customer from the waiting list?', 'yatoon-booking-system' ),
				/* translators: %s: team member's name. */
				'confirmOut'     => __( 'Clock out %s?', 'yatoon-booking-system' ),
				/* translators: %d: number of minutes. */
				'minutes'        => __( '%d min', 'yatoon-booking-system' ),
				'help'           => __( 'Walk-ins are not appointments: they are not sent to Square or Vagaro. Take payment the way you normally do.', 'yatoon-booking-system' ),
				/* translators: %d: number of minutes. */
				'etaMin'         => __( 'next in about %d min', 'yatoon-booking-system' ),
				'etaNow'         => __( 'can start now', 'yatoon-booking-system' ),
				'viaPhone'       => __( 'Checked in online', 'yatoon-booking-system' ),
				'viaKiosk'       => __( 'Checked in at the kiosk', 'yatoon-booking-system' ),
				'textsOn'        => __( 'Gets texts', 'yatoon-booking-system' ),
				'emailsOn'       => __( 'Gets emails', 'yatoon-booking-system' ),
				'email'          => __( 'Email (optional)', 'yatoon-booking-system' ),
				'requireContact' => __( 'Customers who check in themselves must leave', 'yatoon-booking-system' ),
				'requireNone'    => __( 'Nothing extra (name only)', 'yatoon-booking-system' ),
				'requirePhone'   => __( 'A phone number (email optional)', 'yatoon-booking-system' ),
				'requireService' => __( 'Customers must choose a service, so the wait and finish time can be worked out', 'yatoon-booking-system' ),
				'fitBeforeClose' => __( 'Do not accept a walk-in who cannot be finished before closing time', 'yatoon-booking-system' ),
				'newClient'      => __( 'New customer', 'yatoon-booking-system' ),
				/* translators: %d: number of earlier visits. */
				'visits'         => __( 'Returning customer · visits: %d', 'yatoon-booking-system' ),
				'knownClient'    => __( 'Customer profile on file', 'yatoon-booking-system' ),
				'profile'        => __( 'Profile', 'yatoon-booking-system' ),
				'allergies'      => __( 'Allergies', 'yatoon-booking-system' ),
				'prefersStaff'   => __( 'Prefers', 'yatoon-booking-system' ),
				'preferences'    => __( 'Preferences', 'yatoon-booking-system' ),
				'clientNotes'    => __( 'Notes', 'yatoon-booking-system' ),
				'tabletTitle'    => __( 'Use a tablet as the check-in kiosk:', 'yatoon-booking-system' ),
				'tabletHelp'     => __( 'pair it first (scan the code or open the pairing link on it), then on iPad tap Share → Add to Home Screen, or on Android tap ⋮ → Install app (or Add to Home screen). It then opens full screen like an app, without the browser bar. Turn on Guided Access (iPad) or screen pinning (Android) to keep customers in the check-in screen.', 'yatoon-booking-system' ),
				'requireOne'     => __( 'An email or a phone number', 'yatoon-booking-system' ),
				'requireBoth'    => __( 'Both an email and a phone number', 'yatoon-booking-system' ),
				'notifyEmail'    => __( 'Email customers when it is almost their turn (if they give an email)', 'yatoon-booking-system' ),
				'notifySms'      => __( 'Also offer text messages (uses your Twilio account)', 'yatoon-booking-system' ),
				'textWhenReady'  => __( 'Text the customer when it is their turn', 'yatoon-booking-system' ),
				'selfCheckin'    => __( 'Let customers check themselves in', 'yatoon-booking-system' ),
				'accessLabel'    => __( 'Self check-in', 'yatoon-booking-system' ),
				'accessTablet'   => __( 'Front-desk tablet only (recommended)', 'yatoon-booking-system' ),
				'accessPhones'   => __( 'Front-desk tablet and customers’ own phones (QR code)', 'yatoon-booking-system' ),
				'checkinTabletOn' => __( 'Customers check in on the tablet at your front desk. Only a tablet you have paired can add customers, so nobody can join your list from the internet. Customers can only check in while someone is clocked in.', 'yatoon-booking-system' ),
				'pairedTablets'  => __( 'Paired tablets', 'yatoon-booking-system' ),
				'noTablet'       => __( 'No tablet is paired yet. Pair the tablet at your front desk to start checking customers in.', 'yatoon-booking-system' ),
				/* translators: %s: date. */
				'pairedOn'       => __( 'Paired %s', 'yatoon-booking-system' ),
				/* translators: %s: time since, such as 5 minutes. */
				'lastUsed'       => __( 'last used %s ago', 'yatoon-booking-system' ),
				'removeTablet'   => __( 'Remove', 'yatoon-booking-system' ),
				'confirmRemove'  => __( 'Remove this tablet? It will stop checking customers in.', 'yatoon-booking-system' ),
				'pairNew'        => __( 'Pair a tablet', 'yatoon-booking-system' ),
				'pairNewAgain'   => __( 'Make a new pairing link', 'yatoon-booking-system' ),
				'pairTitle'      => __( 'Pair this tablet:', 'yatoon-booking-system' ),
				'pairHelp'       => __( 'scan the code with the tablet’s camera, or open the link on it. The link works once and expires in 10 minutes.', 'yatoon-booking-system' ),
				'pairLinkLabel'  => __( 'One-time pairing link', 'yatoon-booking-system' ),
				'pairQrAlt'      => __( 'QR code for pairing a tablet', 'yatoon-booking-system' ),
				'nextMinutes'    => __( 'Send the “you’re next” text when the wait is this many minutes or less', 'yatoon-booking-system' ),
				'kioskTimeout'   => __( 'Tablet returns to the start screen after this many seconds without a touch', 'yatoon-booking-system' ),
				'checkinNobody'  => __( 'Nobody is clocked in right now, so customers cannot check in yet. Clock in at least one team member to open check-in.', 'yatoon-booking-system' ),
				'hiddenServices' => __( 'Hide these services from the walk-in lists (for example extras that are only added to a main service)', 'yatoon-booking-system' ),
				'kioskLanguages' => __( 'Show the language selector on the tablet (the languages turned on for customers)', 'yatoon-booking-system' ),
				'kioskQr'        => __( 'Show a QR code on the tablet welcome screen so customers can book online from their own phone', 'yatoon-booking-system' ),
				'kioskLogo'      => __( 'Show the business logo at the top of the tablet', 'yatoon-booking-system' ),
				'kioskName'      => __( 'Show the business name at the top of the tablet', 'yatoon-booking-system' ),
				'kioskWelcome'   => __( 'Show a welcome screen on the tablet; customers tap it to start', 'yatoon-booking-system' ),
				'selfCheckinTitle' => __( 'Self check-in', 'yatoon-booking-system' ),
				'previewPhone' => __( 'Preview phone', 'yatoon-booking-system' ),
				'previewTablet' => __( 'Preview tablet', 'yatoon-booking-system' ),
				'previewHelp' => __( 'Preview only: simulated check-ins do not join the waiting list or send messages.', 'yatoon-booking-system' ),
				'on'             => _x( 'On', 'feature is turned on', 'yatoon-booking-system' ),
				'off'            => _x( 'Off', 'feature is turned off', 'yatoon-booking-system' ),
				'checkinOff'     => __( 'Choose Front-desk tablet only above to turn it on. Customers then use the tablet at your front desk to join the waiting list and see their wait.', 'yatoon-booking-system' ),
				'checkinNoPage'  => __( 'Self check-in is on, but there is no check-in page yet.', 'yatoon-booking-system' ),
				'createPage'     => __( 'Create check-in page', 'yatoon-booking-system' ),
				'checkinOn'      => __( 'Print the QR code for your door or mirror, or pair a tablet for the desk. Customers can only check in while someone is clocked in.', 'yatoon-booking-system' ),
				'checkinLink'    => __( 'Check-in link', 'yatoon-booking-system' ),
				'openPage'       => __( 'Open page', 'yatoon-booking-system' ),
				'openKiosk'      => __( 'Open kiosk view', 'yatoon-booking-system' ),
				'printQr'        => __( 'Print QR code', 'yatoon-booking-system' ),
				'qrAlt'          => __( 'QR code for walk-in check-in', 'yatoon-booking-system' ),
				'scanTitle'      => __( 'Walk-in? Check in here', 'yatoon-booking-system' ),
				'scanText'       => __( 'Scan with your phone camera to join the waiting list.', 'yatoon-booking-system' ),
				'checkinBoth'    => __( 'Customers can ask for a text or an email when it is almost their turn.', 'yatoon-booking-system' ),
				'checkinEmail'   => __( 'Customers who add an email get a message when it is almost their turn.', 'yatoon-booking-system' ),
				'checkinSms'     => __( 'Customers can ask for a text when it is almost their turn.', 'yatoon-booking-system' ),
				'checkinNone'    => __( 'Customers see their place in line on their own phone.', 'yatoon-booking-system' ),
				'smsHint'        => __( 'Text messages are available: turn them on in Settings below.', 'yatoon-booking-system' ),
			),
		) );
	}

	public static function render() {
		if ( ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
			return;
		}
		self::install();
		?>
		<div class="wrap ywi-wrap">
			<div class="ywi-head">
				<div>
					<h1><?php esc_html_e( 'Walk-ins & turns', 'yatoon-booking-system' ); ?></h1>
					<p class="ywi-sub"><?php esc_html_e( 'Clock in your team, add walk-ins as they arrive, and assign each one to whoever is next in turn.', 'yatoon-booking-system' ); ?></p>
				</div>
				<div class="ywi-head-meta" data-ywi-meta></div>
			</div>
			<div id="ywi-app" class="ywi-app" aria-live="polite"><p class="ywi-loading"><?php esc_html_e( 'Loading…', 'yatoon-booking-system' ); ?></p></div>
		</div>
		<?php
	}
}
