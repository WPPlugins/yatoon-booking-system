<?php
/**
 * Attendance: clock-in and clock-out times and hours worked.
 *
 * Team members clock in on the front desk turn list or in the staff app
 * (after signing in with their PIN). Every clock-in and clock-out is kept
 * as one row here, so the owner can see hours for any week or month, fix a
 * forgotten clock-out, and export the hours for payroll. Clocking in also
 * puts that person on today's turn list (see YATOON_Walkins).
 *
 * Keep local times for display and shift dates, and UTC instants for elapsed time.
 *
 * @package Yatoon_Booking_System
 * @since 4.13.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class YATOON_Attendance {

	const SCHEMA        = '4.13.1-at2';
	const SCHEMA_OPTION = 'yatoon_attendance_schema';
	const PAGE          = 'yatoon-attendance';
	const CAPABILITY    = 'yatoon_manage_staff';
	const NONCE         = 'yatoon_attendance';
	const APP_OPTION    = 'yatoon_staff_time_clock';
	/** An open clock-in older than this is treated as a forgotten clock-out. */
	const OPEN_HOURS    = 16;
	/** Longest single stretch that can be entered by hand. */
	const MAX_MINUTES   = 1440;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 28 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		foreach ( array( 'save', 'delete', 'settings', 'export' ) as $action ) {
			add_action( 'admin_post_yatoon_attendance_' . $action, array( __CLASS__, 'handle_' . $action ) );
		}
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
		dbDelta( "CREATE TABLE {$wpdb->prefix}yatoon_time_punches (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			staff_id bigint(20) unsigned NOT NULL,
			location_id bigint(20) unsigned NOT NULL DEFAULT 0,
			work_date date NOT NULL,
			clock_in datetime NOT NULL,
			clock_out datetime NULL DEFAULT NULL,
			clock_in_utc datetime NULL DEFAULT NULL,
			clock_out_utc datetime NULL DEFAULT NULL,
			time_zone varchar(64) NOT NULL DEFAULT '',
			in_source varchar(20) NOT NULL DEFAULT 'desk',
			out_source varchar(20) NOT NULL DEFAULT '',
			note varchar(255) NOT NULL DEFAULT '',
			original_in datetime NULL DEFAULT NULL,
			original_out datetime NULL DEFAULT NULL,
			edited_by bigint(20) unsigned NOT NULL DEFAULT 0,
			edited_at datetime NULL DEFAULT NULL,
			created_by bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY staff_day (staff_id,work_date),
			KEY work_date (work_date),
			KEY staff_open (staff_id,clock_out)
		) {$charset};" );
		$ok = class_exists( 'YATOON_Schema_Verifier' ) ? YATOON_Schema_Verifier::tables_exist( array( 'yatoon_time_punches' ) ) : true;
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_time_punches" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema verification.
		$ok = $ok && ! array_diff( array( 'clock_in_utc', 'clock_out_utc', 'time_zone' ), (array) $columns );
		if ( $ok ) {
			update_option( self::SCHEMA_OPTION, self::SCHEMA, false );
		}
		return $ok;
	}

	private static function ready() {
		return self::SCHEMA === get_option( self::SCHEMA_OPTION, '' ) || self::install();
	}

	/** Owner switch: team members can clock in and out in the staff app. On by default. */
	public static function app_enabled() {
		return '1' === (string) get_option( self::APP_OPTION, '1' );
	}

	/* ------------------------------------------------------------------
	 * Time helpers
	 * ------------------------------------------------------------------ */

	private static function tz() {
		return function_exists( 'yatoon_timezone' ) ? yatoon_timezone() : wp_timezone();
	}

	private static function now() {
		return new DateTimeImmutable( 'now', self::tz() );
	}

	private static function today() {
		return self::now()->format( 'Y-m-d' );
	}

	private static function local( $mysql, ?DateTimeZone $tz = null ) {
		if ( empty( $mysql ) || 0 === strpos( (string) $mysql, '0000-00-00' ) ) {
			return null;
		}
		try {
			return new DateTimeImmutable( (string) $mysql, $tz ?: self::tz() );
		} catch ( Exception $e ) {
			return null;
		}
	}

	private static function clean_date( $value, $fallback = '' ) {
		$value = (string) $value;
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
			$parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, self::tz() );
			if ( $parsed && $parsed->format( 'Y-m-d' ) === $value ) {
				return $value;
			}
		}
		return $fallback;
	}

	private static function time_label( $mysql, ?DateTimeZone $tz = null ) {
		$tz = $tz ?: self::tz();
		$time = self::local( $mysql, $tz );
		return $time ? wp_date( get_option( 'time_format', 'g:i a' ), $time->getTimestamp(), $tz ) : '';
	}

	private static function date_label( $date, $format = '' ) {
		$noon = self::local( $date . ' 12:00:00' );
		return $noon ? wp_date( $format ? $format : get_option( 'date_format', 'F j, Y' ), $noon->getTimestamp(), self::tz() ) : (string) $date;
	}

	/**
	 * Find the actual instants for a wall time. During a fall-back there are
	 * two, and during a spring-forward gap there are none.
	 *
	 * @return DateTimeImmutable[] UTC instants in chronological order.
	 */
	private static function occurrences( $wall, DateTimeZone $tz ) {
		$utc = new DateTimeZone( 'UTC' );
		$naive = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) $wall, $utc );
		if ( ! $naive || $naive->format( 'Y-m-d H:i:s' ) !== $wall ) {
			return array();
		}
		$time = $naive->getTimestamp();
		$offsets = array( $tz->getOffset( $naive ) );
		foreach ( $tz->getTransitions( $time - 2 * DAY_IN_SECONDS, $time + 2 * DAY_IN_SECONDS ) ?: array() as $transition ) {
			$offsets[] = $transition['offset'];
		}
		$matches = array();
		foreach ( array_unique( $offsets ) as $offset ) {
			$stamp = $time - $offset;
			$instant = $naive->setTimestamp( $stamp );
			// On PHP 7.4, reading the timestamp back from a regional-zone
			// object can fold the second occurrence onto the first.
			if ( $instant->setTimezone( $tz )->format( 'Y-m-d H:i:s' ) === $wall ) {
				$matches[ $stamp ] = $instant;
			}
		}
		ksort( $matches, SORT_NUMERIC );
		return array_values( $matches );
	}

	private static function punch_zone( $punch ) {
		if ( ! empty( $punch->time_zone ) ) {
			try {
				return new DateTimeZone( $punch->time_zone );
			} catch ( Exception $e ) {
				// An older or invalid stored zone falls back to the salon setting.
			}
		}
		return self::tz();
	}

	private static function punch_instants( $punch, $field ) {
		if ( ! empty( $punch->{ $field . '_utc' } ) ) {
			return array( new DateTimeImmutable( $punch->{ $field . '_utc' }, new DateTimeZone( 'UTC' ) ) );
		}
		return self::occurrences( $punch->$field ?? '', self::punch_zone( $punch ) );
	}

	/** Minutes between two time strings; 0 when either is missing. */
	public static function minutes( $in, $out ) {
		$a = self::local( $in );
		$b = self::local( $out );
		if ( ! $a || ! $b ) {
			return 0;
		}
		return max( 0, (int) floor( ( $b->getTimestamp() - $a->getTimestamp() ) / 60 ) );
	}

	/** "7h 45m". */
	public static function duration( $minutes ) {
		$minutes = max( 0, (int) $minutes );
		/* translators: 1: hours, 2: minutes. Short form of a length of time, for example 7h 05m. */
		return sprintf( __( '%1$dh %2$02dm', 'yatoon-booking-system' ), intdiv( $minutes, 60 ), $minutes % 60 );
	}

	private static function source_label( $source ) {
		switch ( (string) $source ) {
			case 'app':
				return __( 'Staff app', 'yatoon-booking-system' );
			case 'admin':
				return _x( 'Manager', 'who entered a clock-in time', 'yatoon-booking-system' );
			case 'desk':
				return __( 'Front desk', 'yatoon-booking-system' );
			default:
				return '';
		}
	}

	/* ------------------------------------------------------------------
	 * Clocking in and out (called by the turn list and the staff app)
	 * ------------------------------------------------------------------ */

	public static function open_punch( $staff_id ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return null;
		}
		return yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_time_punches WHERE staff_id = %d AND clock_out IS NULL ORDER BY COALESCE(clock_in_utc, clock_in) DESC, id DESC LIMIT 1", absint( $staff_id ) ) );
	}

	/** An open clock-in that is too old to be a shift still in progress. */
	private static function is_forgotten( $punch ) {
		$instants = $punch ? self::punch_instants( $punch, 'clock_in' ) : array();
		$latest = end( $instants );
		return ! $latest || $latest->getTimestamp() < time() - self::OPEN_HOURS * HOUR_IN_SECONDS;
	}

	/** The current shift's open clock-in, or null. */
	public static function current_punch( $staff_id ) {
		$open = self::open_punch( $staff_id );
		return $open && ! self::is_forgotten( $open ) ? $open : null;
	}

	public static function punch_in( $staff_id, $location_id = 0, $source = 'desk' ) {
		global $wpdb;
		$staff_id = absint( $staff_id );
		if ( ! $staff_id || ! self::ready() ) {
			return 0;
		}
		$open = self::current_punch( $staff_id );
		if ( $open ) {
			return (int) $open->id;
		}
		$tz = $location_id ? yatoon_timezone( $location_id ) : self::tz();
		$stamp = time();
		$now = ( new DateTimeImmutable( '@' . $stamp ) )->setTimezone( $tz );
		$saved = yatoon_db_insert( $wpdb->prefix . 'yatoon_time_punches', array(
			'staff_id'    => $staff_id,
			'location_id' => absint( $location_id ),
			'work_date'   => $now->format( 'Y-m-d' ),
			'clock_in'    => $now->format( 'Y-m-d H:i:s' ),
			'clock_in_utc' => gmdate( 'Y-m-d H:i:s', $stamp ),
			'time_zone'   => $tz->getName(),
			'in_source'   => sanitize_key( $source ),
			'created_by'  => get_current_user_id(),
			'created_at'  => $now->format( 'Y-m-d H:i:s' ),
		) );
		return false === $saved ? 0 : (int) $wpdb->insert_id;
	}

	public static function punch_out( $staff_id, $source = 'desk' ) {
		global $wpdb;
		$open = self::current_punch( $staff_id );
		if ( ! $open ) {
			return false;
		}
		$tz = self::punch_zone( $open );
		$stamp = time();
		$now = ( new DateTimeImmutable( '@' . $stamp ) )->setTimezone( $tz );
		return 1 === yatoon_db_update( $wpdb->prefix . 'yatoon_time_punches', array(
			'clock_out'     => $now->format( 'Y-m-d H:i:s' ),
			'clock_out_utc' => gmdate( 'Y-m-d H:i:s', $stamp ),
			'time_zone'     => $tz->getName(),
			'out_source'    => sanitize_key( $source ),
		), array( 'id' => (int) $open->id, 'clock_out' => null ) );
	}

	/* ------------------------------------------------------------------
	 * Reading
	 * ------------------------------------------------------------------ */

	/** Punches whose work date falls in [from, to], oldest first. */
	public static function rows( $from, $to, $staff_id = 0 ) {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$where = $staff_id ? $wpdb->prepare( ' AND p.staff_id = %d', absint( $staff_id ) ) : '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table names; $where is prepared above.
		return (array) yatoon_db_get_results( $wpdb->prepare( "SELECT p.*, COALESCE(s.name,'') AS staff_name FROM {$wpdb->prefix}yatoon_time_punches p LEFT JOIN {$wpdb->prefix}yatoon_staff s ON s.id = p.staff_id WHERE p.work_date >= %s AND p.work_date <= %s{$where} ORDER BY p.work_date ASC, p.clock_in ASC, p.id ASC LIMIT 5000", $from, $to ) );
	}

	/** Worked minutes for a punch; an open shift counts until now, a forgotten one counts nothing. */
	private static function punch_minutes( $punch, &$state = null ) {
		$closed = ! empty( $punch->clock_out );
		$in = self::punch_instants( $punch, 'clock_in' );
		$out = $closed ? self::punch_instants( $punch, 'clock_out' ) : array( new DateTimeImmutable( '@' . time() ) );
		if ( 1 !== count( $in ) || 1 !== count( $out ) || ( $closed && $out[0] < $in[0] ) ) {
			$state = 'review';
			return 0;
		}
		if ( ! $closed && self::is_forgotten( $punch ) ) {
			$state = 'missing';
			return 0;
		}
		$state = $closed ? 'closed' : 'open';
		return max( 0, (int) floor( ( $out[0]->getTimestamp() - $in[0]->getTimestamp() ) / 60 ) );
	}

	/** Totals per team member. */
	private static function summarize( array $rows ) {
		$people = array();
		foreach ( $rows as $row ) {
			$sid = (int) $row->staff_id;
			if ( ! isset( $people[ $sid ] ) ) {
				$people[ $sid ] = array( 'id' => $sid, 'name' => '' !== $row->staff_name ? $row->staff_name : sprintf( '#%d', $sid ), 'days' => array(), 'minutes' => 0, 'missing' => 0, 'open' => false, 'edited' => 0 );
			}
			$state                       = '';
			$people[ $sid ]['minutes']  += self::punch_minutes( $row, $state );
			$people[ $sid ]['days'][ $row->work_date ] = true;
			if ( in_array( $state, array( 'missing', 'review' ), true ) ) {
				$people[ $sid ]['missing']++;
			} elseif ( 'open' === $state ) {
				$people[ $sid ]['open'] = true;
			}
			if ( ! empty( $row->edited_at ) ) {
				$people[ $sid ]['edited']++;
			}
		}
		uasort( $people, static function ( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		} );
		return array_values( $people );
	}

	/** Start of the week containing $day, following the site's "Week starts on" setting. */
	private static function week_start( DateTimeImmutable $day ) {
		$first = (int) get_option( 'start_of_week', 1 );
		$back  = ( (int) $day->format( 'w' ) - $first + 7 ) % 7;
		return $day->modify( '-' . $back . ' days' );
	}

	/** @return array{0:string,1:string,2:string} from, to, preset */
	private static function range_from_request( array $source ) {
		$today  = new DateTimeImmutable( 'today', self::tz() );
		$preset = isset( $source['range'] ) ? sanitize_key( wp_unslash( $source['range'] ) ) : 'week';
		switch ( $preset ) {
			case 'last_week':
				$start = self::week_start( $today )->modify( '-7 days' );
				return array( $start->format( 'Y-m-d' ), $start->modify( '+6 days' )->format( 'Y-m-d' ), $preset );
			case 'month':
				return array( $today->modify( 'first day of this month' )->format( 'Y-m-d' ), $today->modify( 'last day of this month' )->format( 'Y-m-d' ), $preset );
			case 'last_month':
				return array( $today->modify( 'first day of last month' )->format( 'Y-m-d' ), $today->modify( 'last day of last month' )->format( 'Y-m-d' ), $preset );
			case 'custom':
				$from = self::clean_date( isset( $source['from'] ) ? sanitize_text_field( wp_unslash( $source['from'] ) ) : '', $today->format( 'Y-m-d' ) );
				$to   = self::clean_date( isset( $source['to'] ) ? sanitize_text_field( wp_unslash( $source['to'] ) ) : '', $from );
				if ( $to < $from ) {
					list( $from, $to ) = array( $to, $from );
				}
				// Keep a report to about a year.
				$limit = ( new DateTimeImmutable( $from, self::tz() ) )->modify( '+370 days' )->format( 'Y-m-d' );
				return array( $from, min( $to, $limit ), $preset );
			default:
				$start = self::week_start( $today );
				return array( $start->format( 'Y-m-d' ), $start->modify( '+6 days' )->format( 'Y-m-d' ), 'week' );
		}
	}

	/* ------------------------------------------------------------------
	 * Staff app
	 * ------------------------------------------------------------------ */

	/** Clock status and this week's hours for one team member. */
	public static function staff_status( $staff_id ) {
		$staff_id = absint( $staff_id );
		$today    = new DateTimeImmutable( 'today', self::tz() );
		$start    = self::week_start( $today );
		$rows     = self::rows( $start->format( 'Y-m-d' ), $start->modify( '+6 days' )->format( 'Y-m-d' ), $staff_id );
		$open     = self::current_punch( $staff_id );
		$week     = 0;
		$day      = 0;
		$list     = array();
		$missing  = array();
		foreach ( $rows as $row ) {
			$state    = '';
			$minutes  = self::punch_minutes( $row, $state );
			$week    += $minutes;
			if ( $row->work_date === $today->format( 'Y-m-d' ) ) {
				$day += $minutes;
			}
			if ( 'missing' === $state ) {
				$missing[] = self::date_label( $row->work_date );
			}
			$tz = self::punch_zone( $row );
			$list[] = array(
				'date'    => self::date_label( $row->work_date, 'D, M j' ),
				'in'      => self::time_label( $row->clock_in, $tz ),
				'out'     => ! empty( $row->clock_out ) ? self::time_label( $row->clock_out, $tz ) : '',
				'state'   => 'review' === $state ? ( empty( $row->clock_out ) ? 'open' : 'closed' ) : $state,
				'hours'   => 'review' === $state ? __( 'Time needs review', 'yatoon-booking-system' ) : ( 'missing' === $state ? '' : self::duration( $minutes ) ),
				'edited'  => ! empty( $row->edited_at ),
			);
		}
		// Older forgotten clock-outs, so the team member can ask for a fix.
		$older = self::open_punch( $staff_id );
		if ( $older && ! $open && $older->work_date < $start->format( 'Y-m-d' ) ) {
			$missing[] = self::date_label( $older->work_date );
		}
		return array(
			'enabled'    => self::app_enabled(),
			'clocked_in' => (bool) $open,
			'since'      => $open ? self::time_label( $open->clock_in, self::punch_zone( $open ) ) : '',
			'today'      => self::duration( $day ),
			'week'       => self::duration( $week ),
			'range'      => self::date_label( $start->format( 'Y-m-d' ) ) . ' – ' . self::date_label( $start->modify( '+6 days' )->format( 'Y-m-d' ) ),
			'rows'       => array_reverse( $list ),
			'missing'    => array_values( array_unique( $missing ) ),
		);
	}

	/* ------------------------------------------------------------------
	 * Admin
	 * ------------------------------------------------------------------ */

	private static function can() {
		return class_exists( 'YATOON_Access' ) && YATOON_Access::can( self::CAPABILITY );
	}

	public static function add_menu() {
		add_submenu_page( 'yatoon-booking-system', __( 'Attendance', 'yatoon-booking-system' ), __( 'Attendance', 'yatoon-booking-system' ), self::CAPABILITY, self::PAGE, array( __CLASS__, 'render' ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Yatoon owns this capability.
	}

	public static function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
		$js     = is_readable( YATOON_PLUGIN_DIR . 'assets/js/admin-attendance' . $suffix . '.js' ) ? 'assets/js/admin-attendance' . $suffix . '.js' : 'assets/js/admin-attendance.js';
		$css    = is_readable( YATOON_PLUGIN_DIR . 'assets/css/admin-attendance' . $suffix . '.css' ) ? 'assets/css/admin-attendance' . $suffix . '.css' : 'assets/css/admin-attendance.css';
		wp_enqueue_style( 'yatoon-admin-attendance', YATOON_PLUGIN_URL . $css, array(), YATOON_VERSION );
		wp_style_add_data( 'yatoon-admin-attendance', 'rtl', 'replace' );
		wp_enqueue_script( 'yatoon-admin-attendance', YATOON_PLUGIN_URL . $js, array(), YATOON_VERSION, true );
		wp_localize_script( 'yatoon-admin-attendance', 'yatoonAttendance', array(
			'i18n' => array(
				'confirmDelete' => __( 'Delete this clock-in record?', 'yatoon-booking-system' ),
			),
		) );
	}

	private static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/** Report filters carried through forms and redirects. */
	private static function filter_args( array $source ) {
		$args = array();
		foreach ( array( 'range', 'from', 'to', 'staff' ) as $key ) {
			if ( isset( $source[ $key ] ) && '' !== $source[ $key ] ) {
				$args[ $key ] = 'staff' === $key ? absint( wp_unslash( $source[ $key ] ) ) : sanitize_text_field( wp_unslash( $source[ $key ] ) );
			}
		}
		return $args;
	}

	private static function back( $code, array $args ) {
		wp_safe_redirect( self::page_url( array_merge( $args, array( 'yat' => $code ) ) ) );
		exit;
	}

	private static function staff_list() {
		global $wpdb;
		return (array) yatoon_db_get_results( "SELECT id, name, is_active FROM {$wpdb->prefix}yatoon_staff ORDER BY is_active DESC, sort_order ASC, name ASC" );
	}

	/** Resolve a manager's wall time, retaining the recorded instant on an unchanged field. */
	private static function at( $date, $time, DateTimeZone $tz, $choice = '', $existing = null, $field = '' ) {
		if ( ! preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/D', (string) $time, $parts ) ) {
			return null;
		}
		$minute = sprintf( '%s %02d:%02d', $date, $parts[1], $parts[2] );
		$old = $existing && $field ? (string) ( $existing->$field ?? '' ) : '';
		$wall = substr( $old, 0, 16 ) === $minute ? $old : $minute . ':00';
		$matches = self::occurrences( $wall, $tz );
		if ( count( $matches ) < 2 ) {
			return $matches[0] ?? null;
		}
		if ( 'first' === $choice || 'second' === $choice ) {
			return $matches[ 'first' === $choice ? 0 : 1 ];
		}
		if ( $old === $wall && ! empty( $existing->{ $field . '_utc' } ) ) {
			$recorded = self::punch_instants( $existing, $field )[0];
			foreach ( $matches as $match ) {
				if ( $recorded->getTimestamp() === $match->getTimestamp() ) {
					return $match;
				}
			}
		}
		return new WP_Error( 'ambiguous' );
	}

	private static function occurrence_field( $field, $label ) {
		?>
		<label><span><?php echo esc_html( $label ); ?></span>
			<select name="<?php echo esc_attr( $field ); ?>">
				<option value=""><?php esc_html_e( 'Automatic', 'yatoon-booking-system' ); ?></option>
				<option value="first"><?php esc_html_e( 'First occurrence', 'yatoon-booking-system' ); ?></option>
				<option value="second"><?php esc_html_e( 'Second occurrence', 'yatoon-booking-system' ); ?></option>
			</select>
		</label>
		<?php
	}

	public static function handle_save() {
		if ( ! self::can() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'yatoon-booking-system' ), 403 );
		}
		check_admin_referer( self::NONCE );
		global $wpdb;
		$args  = self::filter_args( $_POST );
		$table = $wpdb->prefix . 'yatoon_time_punches';
		if ( ! self::ready() ) {
			self::back( 'error', $args );
		}
		$id       = absint( wp_unslash( $_POST['punch_id'] ?? 0 ) );
		$existing = $id ? yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ) ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		if ( $id && ! $existing ) {
			self::back( 'missing', $args );
		}
		$staff_id = $existing ? (int) $existing->staff_id : absint( wp_unslash( $_POST['staff_id'] ?? 0 ) );
		$date     = self::clean_date( sanitize_text_field( wp_unslash( $_POST['work_date'] ?? '' ) ) );
		$in_raw   = sanitize_text_field( wp_unslash( $_POST['clock_in'] ?? '' ) );
		$out_raw  = sanitize_text_field( wp_unslash( $_POST['clock_out'] ?? '' ) );
		$note     = sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) );
		$note     = function_exists( 'mb_substr' ) ? mb_substr( $note, 0, 255 ) : substr( $note, 0, 255 );
		$tz = self::punch_zone( $existing );
		$in_choice = sanitize_key( wp_unslash( $_POST['in_occurrence'] ?? '' ) );
		$out_choice = sanitize_key( wp_unslash( $_POST['out_occurrence'] ?? '' ) );
		$in = $date ? self::at( $date, $in_raw, $tz, $in_choice, $existing, 'clock_in' ) : null;
		if ( is_wp_error( $in ) ) {
			self::back( $in->get_error_code(), $args );
		}
		if ( ! $staff_id || ! $in ) {
			self::back( 'invalid', $args );
		}
		$now = new DateTimeImmutable( '@' . time() );
		if ( $in > $now ) {
			self::back( 'future', $args );
		}
		$out = null;
		if ( '' !== $out_raw ) {
			$next_date = ( new DateTimeImmutable( $date . ' 12:00:00', $tz ) )->modify( '+1 day' )->format( 'Y-m-d' );
			// Retain the next date on an unchanged overnight shift.
			$old_overnight = $existing && $date === $existing->work_date && $out_raw === substr( (string) $existing->clock_out, 11, 5 )
				&& $date !== substr( $existing->clock_out, 0, 10 );
			$out = self::at( $old_overnight ? $next_date : $date, $out_raw, $tz, $out_choice, $existing, 'clock_out' );
			if ( ! $old_overnight && $out instanceof DateTimeImmutable && $out <= $in ) {
				$out = $out->setTimezone( $tz )->format( 'H:i' ) <= $in->setTimezone( $tz )->format( 'H:i' ) ? self::at( $next_date, $out_raw, $tz, $out_choice, $existing, 'clock_out' ) : null;
			}
			if ( is_wp_error( $out ) ) {
				self::back( $out->get_error_code(), $args );
			}
			if ( ! $out ) {
				self::back( 'invalid', $args );
			}
			if ( $out > $now ) {
				self::back( 'future', $args );
			}
			if ( ( $out->getTimestamp() - $in->getTimestamp() ) / 60 > self::MAX_MINUTES ) {
				self::back( 'long', $args );
			}
		} elseif ( $in->getTimestamp() < $now->getTimestamp() - self::OPEN_HOURS * HOUR_IN_SECONDS ) {
			// Only a shift in progress may be left without a clock-out.
			self::back( 'need_out', $args );
		}
		$in_sql  = $in->setTimezone( $tz )->format( 'Y-m-d H:i:s' );
		$out_sql = $out ? $out->setTimezone( $tz )->format( 'Y-m-d H:i:s' ) : null;
		$in_utc  = gmdate( 'Y-m-d H:i:s', $in->getTimestamp() );
		$out_utc = $out ? gmdate( 'Y-m-d H:i:s', $out->getTimestamp() ) : null;
		// Use actual instants when known. Legacy rows with ambiguous endpoints
		// are checked against every plausible occurrence until a manager fixes them.
		$guard_end = $out ? $out->getTimestamp() : $now->getTimestamp();
		$first_day = gmdate( 'Y-m-d', $in->getTimestamp() - 3 * DAY_IN_SECONDS );
		$last_day = gmdate( 'Y-m-d', $guard_end + 2 * DAY_IN_SECONDS );
		$neighbors = yatoon_db_get_results( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE staff_id = %d AND id <> %d AND work_date BETWEEN %s AND %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
			$staff_id, $id, $first_day, $last_day
		) );
		if ( $wpdb->last_error ) {
			self::back( 'error', $args );
		}
		foreach ( (array) $neighbors as $neighbor ) {
			$other_in = self::punch_instants( $neighbor, 'clock_in' );
			$other_out = $neighbor->clock_out ? self::punch_instants( $neighbor, 'clock_out' ) : array( $now );
			if ( ! $neighbor->clock_out && self::is_forgotten( $neighbor ) ) {
				continue;
			}
			if ( $other_in && $other_out && $other_in[0]->getTimestamp() < $guard_end && end( $other_out )->getTimestamp() > $in->getTimestamp() ) {
				self::back( 'overlap', $args );
			}
			if ( ! $out && ! $neighbor->clock_out ) {
				self::back( 'overlap', $args );
			}
		}
		$user = get_current_user_id();
		if ( $existing ) {
			$data = array(
				'work_date' => $date,
				'clock_in'  => $in_sql,
				'clock_out' => $out_sql,
				'clock_in_utc' => $in_utc,
				'clock_out_utc' => $out_utc,
				'time_zone' => $tz->getName(),
				'note'      => $note,
			);
			$changed = $existing->clock_in !== $in_sql || (string) $existing->clock_out !== (string) $out_sql
				|| (string) $existing->clock_in_utc !== $in_utc || (string) $existing->clock_out_utc !== (string) $out_utc;
			if ( $changed ) {
				$data['edited_by'] = $user;
				$data['edited_at'] = $now->setTimezone( self::tz() )->format( 'Y-m-d H:i:s' );
				if ( empty( $existing->edited_at ) ) {
					// Keep what was first recorded, so changes stay visible.
					$data['original_in']  = $existing->clock_in;
					$data['original_out'] = $existing->clock_out;
				}
				if ( $out_sql && empty( $existing->clock_out ) ) {
					$data['out_source'] = 'admin';
				}
			}
			$saved = yatoon_db_update( $table, $data, array( 'id' => (int) $existing->id ) );
			$code = 'updated';
		} else {
			$saved = yatoon_db_insert( $table, array(
				'staff_id'    => $staff_id,
				'location_id' => 0,
				'work_date'   => $date,
				'clock_in'    => $in_sql,
				'clock_out'   => $out_sql,
				'clock_in_utc' => $in_utc,
				'clock_out_utc' => $out_utc,
				'time_zone'   => $tz->getName(),
				'in_source'   => 'admin',
				'out_source'  => $out_sql ? 'admin' : '',
				'note'        => $note,
				'created_by'  => $user,
				'created_at'  => $now->setTimezone( self::tz() )->format( 'Y-m-d H:i:s' ),
			) );
			$code = 'added';
		}
		if ( false === $saved ) {
			self::back( 'error', $args );
		}
		self::sync_turn_list( $staff_id );
		if ( class_exists( 'YATOON_Activity_Log' ) ) {
			YATOON_Activity_Log::record( 'attendance_edited', sprintf( 'Attendance for staff #%1$d on %2$s %3$s.', $staff_id, $date, $code ), array( 'staff_id' => $staff_id, 'date' => $date ) );
		}
		self::back( $code, $args );
	}

	public static function handle_delete() {
		if ( ! self::can() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'yatoon-booking-system' ), 403 );
		}
		check_admin_referer( self::NONCE );
		global $wpdb;
		$args = self::filter_args( $_POST );
		$id   = absint( wp_unslash( $_POST['punch_id'] ?? 0 ) );
		$row  = $id && self::ready() ? yatoon_db_get_row( $wpdb->prepare( "SELECT staff_id, work_date FROM {$wpdb->prefix}yatoon_time_punches WHERE id = %d", $id ) ) : null;
		if ( ! $row ) {
			self::back( 'missing', $args );
		}
		yatoon_db_delete( $wpdb->prefix . 'yatoon_time_punches', array( 'id' => $id ) );
		self::sync_turn_list( (int) $row->staff_id );
		if ( class_exists( 'YATOON_Activity_Log' ) ) {
			YATOON_Activity_Log::record( 'attendance_deleted', sprintf( 'Attendance for staff #%1$d on %2$s deleted.', (int) $row->staff_id, $row->work_date ), array( 'staff_id' => (int) $row->staff_id, 'date' => $row->work_date ) );
		}
		self::back( 'deleted', $args );
	}

	/** When a manager closes or removes today's open shift, take that person off the turn list too. */
	private static function sync_turn_list( $staff_id ) {
		if ( class_exists( 'YATOON_Walkins' ) && ! self::current_punch( $staff_id ) ) {
			YATOON_Walkins::clocked_out_elsewhere( $staff_id );
		}
	}

	public static function handle_settings() {
		if ( ! self::can() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'yatoon-booking-system' ), 403 );
		}
		check_admin_referer( self::NONCE );
		update_option( self::APP_OPTION, empty( $_POST['app_clock'] ) ? '0' : '1' );
		self::back( 'settings', self::filter_args( $_POST ) );
	}

	/** CSV for payroll. */
	public static function handle_export() {
		if ( ! self::can() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'yatoon-booking-system' ), 403 );
		}
		check_admin_referer( self::NONCE );
		list( $from, $to ) = self::range_from_request( $_POST );
		$staff_id          = absint( wp_unslash( $_POST['staff'] ?? 0 ) );
		$rows              = self::rows( $from, $to, $staff_id );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="attendance-' . $from . '-to-' . $to . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a download.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM so spreadsheet apps read names correctly.
		$guard = static function ( $value ) {
			$value = (string) $value;
			return '' !== $value && false !== strpos( '=+-@', $value[0] ) ? "'" . $value : $value;
		};
		fputcsv( $out, array( 'Date', 'Team member', 'Clock in', 'Clock out', 'Hours', 'Hours (decimal)', 'Clocked in from', 'Clocked out from', 'Note', 'Edited', __( 'Clock in (UTC)', 'yatoon-booking-system' ), __( 'Clock out (UTC)', 'yatoon-booking-system' ), __( 'Time zone', 'yatoon-booking-system' ), __( 'Needs review', 'yatoon-booking-system' ) ), ',', '"', '' );
		foreach ( $rows as $row ) {
			$state   = '';
			$minutes = self::punch_minutes( $row, $state );
			fputcsv( $out, array(
				$row->work_date,
				$guard( $row->staff_name ),
				substr( (string) $row->clock_in, 0, 16 ),
				$row->clock_out ? substr( (string) $row->clock_out, 0, 16 ) : ( 'missing' === $state ? 'MISSING' : 'IN' ),
				in_array( $state, array( 'missing', 'review' ), true ) ? '' : sprintf( '%d:%02d', intdiv( $minutes, 60 ), $minutes % 60 ),
				in_array( $state, array( 'missing', 'review' ), true ) ? '' : number_format( $minutes / 60, 2, '.', '' ),
				$row->in_source,
				$row->out_source,
				$guard( $row->note ),
				empty( $row->edited_at ) ? '' : 'yes',
				$row->clock_in_utc,
				$row->clock_out_utc,
				self::punch_zone( $row )->getName(),
				'review' === $state ? 'yes' : '',
			), ',', '"', '' );
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming a download.
		exit;
	}

	private static function notice( $code ) {
		$ok = array(
			'added'    => __( 'Shift added.', 'yatoon-booking-system' ),
			'updated'  => __( 'Shift updated.', 'yatoon-booking-system' ),
			'deleted'  => __( 'Shift deleted.', 'yatoon-booking-system' ),
			'settings' => __( 'Settings saved.', 'yatoon-booking-system' ),
		);
		$bad = array(
			'invalid'  => __( 'Enter a team member and valid local clock times. Times skipped by daylight saving cannot be saved.', 'yatoon-booking-system' ),
			'ambiguous' => __( 'That time occurred twice. Choose its first or second occurrence, then save again.', 'yatoon-booking-system' ),
			'future'   => __( 'Times cannot be in the future.', 'yatoon-booking-system' ),
			'long'     => __( 'A shift cannot be longer than 24 hours.', 'yatoon-booking-system' ),
			'need_out' => __( 'Enter a clock-out time. Only a shift in progress can be left open.', 'yatoon-booking-system' ),
			'overlap'  => __( 'This overlaps another shift for the same person.', 'yatoon-booking-system' ),
			'missing'  => __( 'That record no longer exists.', 'yatoon-booking-system' ),
			'error'    => __( 'Something went wrong. Please try again.', 'yatoon-booking-system' ),
		);
		if ( isset( $ok[ $code ] ) ) {
			return array( 'success', $ok[ $code ] );
		}
		return isset( $bad[ $code ] ) ? array( 'error', $bad[ $code ] ) : null;
	}

	private static function hidden_filters( array $args ) {
		foreach ( $args as $key => $value ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $key ), esc_attr( (string) $value ) );
		}
	}

	public static function render() {
		if ( ! self::can() ) {
			return;
		}
		self::install();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only report filters and our own notice key.
		list( $from, $to, $preset ) = self::range_from_request( $_GET );
		$staff_id                   = absint( wp_unslash( $_GET['staff'] ?? 0 ) );
		$notice                     = self::notice( isset( $_GET['yat'] ) ? sanitize_key( wp_unslash( $_GET['yat'] ) ) : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$args = array( 'range' => $preset );
		if ( 'custom' === $preset ) {
			$args['from'] = $from;
			$args['to']   = $to;
		}
		if ( $staff_id ) {
			$args['staff'] = $staff_id;
		}
		$rows      = self::rows( $from, $to, $staff_id );
		$people    = self::summarize( $rows );
		$staff     = self::staff_list();
		$title     = class_exists( 'YATOON_Staff_Terminology' ) ? YATOON_Staff_Terminology::admin_title() : __( 'Team member', 'yatoon-booking-system' );
		$total     = array_sum( wp_list_pluck( $people, 'minutes' ) );
		$missing   = array_sum( wp_list_pluck( $people, 'missing' ) );
		$open_now  = count( array_filter( wp_list_pluck( $people, 'open' ) ) );
		$today     = self::today();
		$presets   = array(
			'week'       => __( 'This week', 'yatoon-booking-system' ),
			'last_week'  => __( 'Last week', 'yatoon-booking-system' ),
			'month'      => __( 'This month', 'yatoon-booking-system' ),
			'last_month' => __( 'Last month', 'yatoon-booking-system' ),
			'custom'     => __( 'Custom dates', 'yatoon-booking-system' ),
		);
		$range_label = $from === $to ? self::date_label( $from ) : self::date_label( $from ) . ' – ' . self::date_label( $to );
		?>
		<div class="wrap yat-wrap">
			<div class="yat-head">
				<div>
					<h1><?php esc_html_e( 'Attendance', 'yatoon-booking-system' ); ?></h1>
					<p class="yat-sub"><?php esc_html_e( 'When each team member clocked in and out, and the hours they worked.', 'yatoon-booking-system' ); ?></p>
				</div>
			</div>
			<hr class="wp-header-end">

			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?> inline yatoon-keep-notice"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>

			<form method="get" class="yat-filters" data-yat-filters>
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE ); ?>">
				<label><span><?php esc_html_e( 'Period', 'yatoon-booking-system' ); ?></span>
					<select name="range" data-yat-range>
						<?php foreach ( $presets as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $preset, $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label class="yat-custom" <?php echo 'custom' === $preset ? '' : 'hidden'; ?>><span><?php esc_html_e( 'From', 'yatoon-booking-system' ); ?></span>
					<input type="date" name="from" value="<?php echo esc_attr( $from ); ?>" max="<?php echo esc_attr( $today ); ?>"></label>
				<label class="yat-custom" <?php echo 'custom' === $preset ? '' : 'hidden'; ?>><span><?php esc_html_e( 'To', 'yatoon-booking-system' ); ?></span>
					<input type="date" name="to" value="<?php echo esc_attr( $to ); ?>"></label>
				<label><span><?php echo esc_html( $title ); ?></span>
					<select name="staff">
						<option value="0"><?php esc_html_e( 'Everyone', 'yatoon-booking-system' ); ?></option>
						<?php foreach ( $staff as $member ) : ?>
							<option value="<?php echo esc_attr( (string) $member->id ); ?>" <?php selected( $staff_id, (int) $member->id ); ?>><?php echo esc_html( $member->name . ( (int) $member->is_active ? '' : ' (' . __( 'inactive', 'yatoon-booking-system' ) . ')' ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<button type="submit" class="button"><?php esc_html_e( 'Show', 'yatoon-booking-system' ); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="yat-export">
				<input type="hidden" name="action" value="yatoon_attendance_export">
				<?php wp_nonce_field( self::NONCE ); ?>
				<?php self::hidden_filters( $args ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Export CSV', 'yatoon-booking-system' ); ?></button>
			</form>

			<p class="yat-range"><?php echo esc_html( $range_label ); ?></p>

			<div class="yat-cards">
				<div class="yat-card yat-card-main"><span><?php esc_html_e( 'Hours worked', 'yatoon-booking-system' ); ?></span><strong><?php echo esc_html( self::duration( $total ) ); ?></strong></div>
				<div class="yat-card"><span><?php esc_html_e( 'Team members', 'yatoon-booking-system' ); ?></span><strong><?php echo esc_html( number_format_i18n( count( $people ) ) ); ?></strong></div>
				<div class="yat-card"><span><?php esc_html_e( 'Clocked in now', 'yatoon-booking-system' ); ?></span><strong><?php echo esc_html( number_format_i18n( $open_now ) ); ?></strong></div>
				<div class="yat-card<?php echo $missing ? ' yat-card-warn' : ''; ?>"><span><?php esc_html_e( 'Records needing review', 'yatoon-booking-system' ); ?></span><strong><?php echo esc_html( number_format_i18n( $missing ) ); ?></strong>
					<?php if ( $missing ) : ?><small><?php esc_html_e( 'Not counted until fixed', 'yatoon-booking-system' ); ?></small><?php endif; ?></div>
			</div>

			<section class="yat-panel">
				<h2><?php esc_html_e( 'Hours by team member', 'yatoon-booking-system' ); ?></h2>
				<?php if ( ! $people ) : ?>
					<p class="yat-empty"><?php esc_html_e( 'No one clocked in during this period.', 'yatoon-booking-system' ); ?></p>
				<?php else : ?>
					<div class="yat-scroll"><table class="yat-table">
						<thead><tr>
							<th><?php echo esc_html( $title ); ?></th>
							<th class="num"><?php esc_html_e( 'Days', 'yatoon-booking-system' ); ?></th>
							<th class="num"><?php echo esc_html_x( 'Hours', 'hours worked', 'yatoon-booking-system' ); ?></th>
							<th class="num"><?php esc_html_e( 'Records needing review', 'yatoon-booking-system' ); ?></th>
						</tr></thead>
						<tbody>
						<?php foreach ( $people as $person ) : ?>
							<tr>
								<td><a href="<?php echo esc_url( self::page_url( array_merge( $args, array( 'staff' => $person['id'] ) ) ) ); ?>"><?php echo esc_html( $person['name'] ); ?></a>
									<?php if ( $person['open'] ) : ?><span class="yat-badge yat-badge-in"><?php esc_html_e( 'Clocked in', 'yatoon-booking-system' ); ?></span><?php endif; ?></td>
								<td class="num"><?php echo esc_html( number_format_i18n( count( $person['days'] ) ) ); ?></td>
								<td class="num"><?php echo esc_html( self::duration( $person['minutes'] ) ); ?></td>
								<td class="num<?php echo $person['missing'] ? ' yat-warn' : ''; ?>"><?php echo esc_html( $person['missing'] ? number_format_i18n( $person['missing'] ) : '—' ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
						<?php if ( count( $people ) > 1 ) : ?>
						<tfoot><tr>
							<th><?php esc_html_e( 'Total', 'yatoon-booking-system' ); ?></th>
							<th class="num"></th>
							<th class="num"><?php echo esc_html( self::duration( $total ) ); ?></th>
							<th class="num"><?php echo esc_html( $missing ? number_format_i18n( $missing ) : '—' ); ?></th>
						</tr></tfoot>
						<?php endif; ?>
					</table></div>
				<?php endif; ?>
			</section>

			<section class="yat-panel">
				<div class="yat-panel-head">
					<h2><?php esc_html_e( 'Clock-in records', 'yatoon-booking-system' ); ?></h2>
					<button type="button" class="button button-primary" data-yat-add><?php esc_html_e( 'Add shift', 'yatoon-booking-system' ); ?></button>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="yat-add-form" data-yat-add-form hidden>
					<input type="hidden" name="action" value="yatoon_attendance_save">
					<?php wp_nonce_field( self::NONCE ); ?>
					<?php self::hidden_filters( $args ); ?>
					<label><span><?php echo esc_html( $title ); ?></span>
						<select name="staff_id" required>
							<option value=""><?php esc_html_e( 'Choose…', 'yatoon-booking-system' ); ?></option>
							<?php foreach ( $staff as $member ) : ?>
								<?php if ( (int) $member->is_active || (int) $member->id === $staff_id ) : ?>
									<option value="<?php echo esc_attr( (string) $member->id ); ?>" <?php selected( $staff_id, (int) $member->id ); ?>><?php echo esc_html( $member->name ); ?></option>
								<?php endif; ?>
							<?php endforeach; ?>
						</select></label>
					<label><span><?php esc_html_e( 'Date', 'yatoon-booking-system' ); ?></span><input type="date" name="work_date" value="<?php echo esc_attr( min( $to, $today ) ); ?>" max="<?php echo esc_attr( $today ); ?>" required></label>
					<label><span><?php esc_html_e( 'Clock in', 'yatoon-booking-system' ); ?></span><input type="time" name="clock_in" required></label>
					<label><span><?php esc_html_e( 'Clock out', 'yatoon-booking-system' ); ?></span><input type="time" name="clock_out"></label>
					<?php self::occurrence_field( 'in_occurrence', __( 'Clock-in occurrence', 'yatoon-booking-system' ) ); ?>
					<?php self::occurrence_field( 'out_occurrence', __( 'Clock-out occurrence', 'yatoon-booking-system' ) ); ?>
					<label class="yat-note-field"><span><?php esc_html_e( 'Reason', 'yatoon-booking-system' ); ?></span><input type="text" name="note" maxlength="255" placeholder="<?php esc_attr_e( 'For example: forgot to clock in', 'yatoon-booking-system' ); ?>"></label>
					<div class="yat-form-actions"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'yatoon-booking-system' ); ?></button> <button type="button" class="button" data-yat-cancel><?php esc_html_e( 'Cancel', 'yatoon-booking-system' ); ?></button></div>
				</form>
				<?php if ( ! $rows ) : ?>
					<p class="yat-empty"><?php esc_html_e( 'No clock-in records for this period.', 'yatoon-booking-system' ); ?></p>
				<?php else : ?>
					<div class="yat-scroll"><table class="yat-table yat-records">
						<thead><tr>
							<th><?php esc_html_e( 'Date', 'yatoon-booking-system' ); ?></th>
							<?php if ( ! $staff_id ) : ?><th><?php echo esc_html( $title ); ?></th><?php endif; ?>
							<th><?php esc_html_e( 'Clock in', 'yatoon-booking-system' ); ?></th>
							<th><?php esc_html_e( 'Clock out', 'yatoon-booking-system' ); ?></th>
							<th class="num"><?php echo esc_html_x( 'Hours', 'hours worked', 'yatoon-booking-system' ); ?></th>
							<th><?php esc_html_e( 'Note', 'yatoon-booking-system' ); ?></th>
							<th class="yat-actions"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'yatoon-booking-system' ); ?></span></th>
						</tr></thead>
						<tbody>
						<?php
						$columns = $staff_id ? 6 : 7;
						foreach ( array_reverse( $rows ) as $row ) :
							$state   = '';
							$minutes = self::punch_minutes( $row, $state );
							$tz      = self::punch_zone( $row );
							$in_dt   = self::local( $row->clock_in, $tz );
							$out_dt  = self::local( $row->clock_out, $tz );
							$next    = $in_dt && $out_dt && $out_dt->format( 'Y-m-d' ) !== $in_dt->format( 'Y-m-d' );
							$edited  = '';
							if ( ! empty( $row->edited_at ) ) {
								$editor = get_userdata( (int) $row->edited_by );
								$edited = sprintf(
									/* translators: 1: person who changed it, 2: date and time of the change, 3: clock-in time first recorded, 4: clock-out time first recorded. */
									__( 'Changed by %1$s on %2$s. First recorded: %3$s – %4$s', 'yatoon-booking-system' ),
									$editor ? $editor->display_name : __( 'a manager', 'yatoon-booking-system' ),
									wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), self::local( $row->edited_at ) ? self::local( $row->edited_at )->getTimestamp() : time(), self::tz() ),
									self::time_label( $row->original_in ),
									$row->original_out ? self::time_label( $row->original_out ) : __( 'no clock-out', 'yatoon-booking-system' )
								);
							}
							?>
							<tr class="yat-row<?php echo 'missing' === $state ? ' is-missing' : ''; ?>">
								<td><?php echo esc_html( self::date_label( $row->work_date, 'D, M j' ) ); ?></td>
								<?php if ( ! $staff_id ) : ?><td><?php echo esc_html( '' !== $row->staff_name ? $row->staff_name : sprintf( '#%d', (int) $row->staff_id ) ); ?></td><?php endif; ?>
								<td><?php echo esc_html( self::time_label( $row->clock_in, $tz ) ); ?><small><?php echo esc_html( self::source_label( $row->in_source ) ); ?></small></td>
								<td>
									<?php if ( 'closed' === $state ) : ?>
										<?php echo esc_html( self::time_label( $row->clock_out, $tz ) ); ?><?php if ( $next ) : ?> <em class="yat-next"><?php esc_html_e( 'next day', 'yatoon-booking-system' ); ?></em><?php endif; ?>
										<small><?php echo esc_html( self::source_label( $row->out_source ) ); ?></small>
									<?php elseif ( 'review' === $state ) : ?>
										<?php echo esc_html( self::time_label( $row->clock_out, $tz ) ); ?>
										<span class="yat-badge yat-badge-warn"><?php esc_html_e( 'Time needs review', 'yatoon-booking-system' ); ?></span>
									<?php elseif ( 'open' === $state ) : ?>
										<span class="yat-badge yat-badge-in"><?php esc_html_e( 'Clocked in', 'yatoon-booking-system' ); ?></span>
									<?php else : ?>
										<span class="yat-badge yat-badge-warn"><?php esc_html_e( 'No clock-out', 'yatoon-booking-system' ); ?></span>
									<?php endif; ?>
								</td>
								<td class="num"><?php echo esc_html( in_array( $state, array( 'missing', 'review' ), true ) ? '—' : self::duration( $minutes ) ); ?></td>
								<td class="yat-note"><?php echo esc_html( $row->note ); ?><?php if ( $edited ) : ?> <span class="yat-badge" title="<?php echo esc_attr( $edited ); ?>"><?php esc_html_e( 'Edited', 'yatoon-booking-system' ); ?></span><small class="yat-edited"><?php echo esc_html( $edited ); ?></small><?php endif; ?></td>
								<td class="yat-actions"><button type="button" class="button button-small" data-yat-edit="<?php echo esc_attr( (string) $row->id ); ?>"><?php echo esc_html( in_array( $state, array( 'missing', 'review' ), true ) ? __( 'Fix', 'yatoon-booking-system' ) : __( 'Edit', 'yatoon-booking-system' ) ); ?></button></td>
							</tr>
							<tr class="yat-edit-row" data-yat-edit-row="<?php echo esc_attr( (string) $row->id ); ?>" hidden>
								<td colspan="<?php echo esc_attr( (string) $columns ); ?>">
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="yat-edit-form">
										<input type="hidden" name="action" value="yatoon_attendance_save">
										<input type="hidden" name="punch_id" value="<?php echo esc_attr( (string) $row->id ); ?>">
										<?php wp_nonce_field( self::NONCE ); ?>
										<?php self::hidden_filters( $args ); ?>
										<label><span><?php esc_html_e( 'Date', 'yatoon-booking-system' ); ?></span><input type="date" name="work_date" value="<?php echo esc_attr( $row->work_date ); ?>" max="<?php echo esc_attr( $today ); ?>" required></label>
										<label><span><?php esc_html_e( 'Clock in', 'yatoon-booking-system' ); ?></span><input type="time" name="clock_in" value="<?php echo esc_attr( $in_dt ? $in_dt->format( 'H:i' ) : '' ); ?>" required></label>
										<label><span><?php esc_html_e( 'Clock out', 'yatoon-booking-system' ); ?></span><input type="time" name="clock_out" value="<?php echo esc_attr( $out_dt ? $out_dt->format( 'H:i' ) : '' ); ?>" <?php echo 'missing' === $state ? 'required' : ''; ?>></label>
										<?php self::occurrence_field( 'in_occurrence', __( 'Clock-in occurrence', 'yatoon-booking-system' ) ); ?>
										<?php self::occurrence_field( 'out_occurrence', __( 'Clock-out occurrence', 'yatoon-booking-system' ) ); ?>
										<label class="yat-note-field"><span><?php esc_html_e( 'Reason', 'yatoon-booking-system' ); ?></span><input type="text" name="note" maxlength="255" value="<?php echo esc_attr( $row->note ); ?>"></label>
										<div class="yat-form-actions">
											<button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'yatoon-booking-system' ); ?></button>
											<button type="button" class="button" data-yat-cancel><?php esc_html_e( 'Cancel', 'yatoon-booking-system' ); ?></button>
											<button type="submit" class="button-link yat-delete" form="yat-delete-<?php echo esc_attr( (string) $row->id ); ?>" data-yat-delete><?php esc_html_e( 'Delete', 'yatoon-booking-system' ); ?></button>
										</div>
										<p class="yat-hint"><?php esc_html_e( 'Earlier clock-outs roll into the next day. During a clock change, choose the occurrence that was worked.', 'yatoon-booking-system' ); ?></p>
									</form>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="yat-delete-<?php echo esc_attr( (string) $row->id ); ?>" hidden>
										<input type="hidden" name="action" value="yatoon_attendance_delete">
										<input type="hidden" name="punch_id" value="<?php echo esc_attr( (string) $row->id ); ?>">
										<?php wp_nonce_field( self::NONCE, '_wpnonce', false ); ?>
										<?php self::hidden_filters( $args ); ?>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table></div>
				<?php endif; ?>
			</section>

			<section class="yat-panel yat-settings">
				<h2><?php esc_html_e( 'How the team clocks in', 'yatoon-booking-system' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="yatoon_attendance_settings">
					<?php wp_nonce_field( self::NONCE ); ?>
					<?php self::hidden_filters( $args ); ?>
					<p><?php esc_html_e( 'The front desk can clock people in and out on Walk-ins & turns. Clocking in also puts that person on today’s turn list.', 'yatoon-booking-system' ); ?></p>
					<label class="yat-check"><input type="checkbox" name="app_clock" value="1" <?php checked( self::app_enabled() ); ?>> <?php esc_html_e( 'Team members can clock in and out themselves in the staff app (after signing in with their PIN)', 'yatoon-booking-system' ); ?></label>
					<p><button type="submit" class="button"><?php esc_html_e( 'Save', 'yatoon-booking-system' ); ?></button></p>
				</form>
			</section>
		</div>
		<?php
	}
}
