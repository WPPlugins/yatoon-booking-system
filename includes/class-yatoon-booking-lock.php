<?php
/**
 * Shared serialization for booking mutations.
 *
 * Every write path uses the same per-calendar-day advisory lock so interval
 * conflict checks and their following INSERT/UPDATE cannot race each other.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Booking_Lock {
    /**
     * Serialize mutations of one existing booking independently of its date.
     *
     * Calendar-day locks protect slot conflict checks. They cannot by
     * themselves serialize two requests that both move the same booking to
     * different dates, because each request may lock a different target day.
     * This stable booking-id lock is acquired before reading the row, then held
     * alongside any target-day locks until the mutation has finished.
     *
     * @since 4.7.6
     * @param int $booking_id Booking row id.
     * @param int $timeout    Seconds to wait.
     * @return string[]|false
     */
    public static function acquire_booking( $booking_id, $timeout = 8 ) {
        global $wpdb;

        if ( 'none' === self::backend() ) {
            self::$last_failure = 'unsupported';
            return false;
        }
        $booking_id = absint( $booking_id );
        if ( ! $booking_id ) {
            return false;
        }

        // 4.9.1: also take the visit-level change lock used by the customer
        // manage link and portal (group id, else Square id, else booking id).
        // Admin, staff portal, REST and customer writers to the same visit
        // are now serialized by one protocol. Order is always
        // change lock -> booking-id lock -> calendar-day locks.
        $lock = 'yatoon_booking_' . md5( home_url() . '|' . $booking_id );
        for ( $attempt = 0; $attempt < 3; $attempt++ ) {
            $identity = self::booking_identity( $booking_id );
            $locks    = array();
            if ( $identity && class_exists( 'YATOON_Change_Service_Safety' ) ) {
                $change = YATOON_Change_Service_Safety::lock_name( $identity );
                $raw    = self::get_lock( $change, max( 1, (int) $timeout ) );
                if ( true !== $raw ) {
                    self::$last_failure = ( null === $raw ) ? 'unsupported' : 'busy';
                    return false;
                }
                $locks[] = $change;
            }
            $raw = self::get_lock( $lock, max( 1, (int) $timeout ) );
            if ( true !== $raw ) {
                self::release( $locks );
                self::$last_failure = ( null === $raw ) ? 'unsupported' : 'busy';
                return false;
            }
            $locks[] = $lock;
            // The visit identity can change while we waited (for example a
            // Square id written by the first sync). Retry with the new one.
            $current = self::booking_identity( $booking_id );
            if ( ! $identity || ! $current || ! class_exists( 'YATOON_Change_Service_Safety' )
                || YATOON_Change_Service_Safety::lock_name( $identity ) === YATOON_Change_Service_Safety::lock_name( $current ) ) {
                self::$last_failure = '';
                return $locks;
            }
            self::release( $locks );
        }
        self::$last_failure = 'busy';
        return false;
    }

    /** Fields that decide the visit-level change lock of one booking. */
    private static function booking_identity( $booking_id ) {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT id, group_booking_id, square_booking_id FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d LIMIT 1", absint( $booking_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        return $row ? $row : null;
    }

    /**
     * Acquire all calendar-day locks touched by an interval.
     *
     * @param DateTimeInterface|string $start_at Booking start in site time.
     * @param DateTimeInterface|string $end_at   Booking end in site time.
     * @param int                      $timeout  Seconds to wait per lock.
     * @return string[]|false
     */
    public static function acquire( $start_at, $end_at = null, $timeout = 8 ) {
        global $wpdb;

        if ( 'none' === self::backend() ) {
            self::$last_failure = 'unsupported';
            return false;
        }
        $timezone = function_exists( 'yatoon_timezone' ) ? yatoon_timezone() : wp_timezone();
        $dates    = array();
        foreach ( array( $start_at, $end_at ) as $value ) {
            if ( empty( $value ) ) {
                continue;
            }
            try {
                if ( $value instanceof DateTimeInterface ) {
                    $date = new DateTime( '@' . $value->getTimestamp() );
                    $date->setTimezone( $timezone );
                } else {
                    $date = new DateTime( (string) $value, $timezone );
                }
                $dates[] = $date->format( 'Y-m-d' );
            } catch ( Exception $exception ) {
                return false;
            }
        }

        $dates = array_values( array_unique( array_filter( $dates ) ) );
        if ( empty( $dates ) ) {
            return false;
        }
        sort( $dates );
        // Include intervening days too; locking only the endpoints leaves a gap.
        $first = new DateTime( $dates[0], $timezone );
        $last = new DateTime( $dates[ count( $dates ) - 1 ], $timezone );
        if ( (int) $first->diff( $last )->days > 366 ) return false;
        $dates = array();
        for ( $day = clone $first; $day <= $last; $day->modify( '+1 day' ) ) $dates[] = $day->format( 'Y-m-d' );

        $locks = array();
        foreach ( $dates as $date ) {
            $lock = 'yatoon_day_' . md5( home_url() . '|' . $date );
            $raw  = self::get_lock( $lock, max( 1, (int) $timeout ) );
            if ( true !== $raw ) {
                // NULL means no locking backend could be used at all, which is
                // different from a busy calendar. The caller shows a different
                // message for each, and the Site Health test below tells the
                // operator which situation they are in.
                self::$last_failure = ( null === $raw ) ? 'unsupported' : 'busy';
                self::release( $locks );
                return false;
            }
            $locks[] = $lock;
        }

        self::$last_failure = '';
        if ( class_exists( 'YATOON_Business_Hours' ) ) {
            YATOON_Business_Hours::clear_external_busy_cache();
        }
        return $locks;
    }

    /** @var string '' | 'busy' | 'unsupported' */
    private static $last_failure = '';

    /**
     * Turn the last acquire() failure into the right thing to tell the caller.
     *
     * 4.7.0 taught the public booking form to tell 'busy' and 'unsupported'
     * apart, because the advice differs completely: a busy calendar clears in
     * seconds, while a database that cannot grant advisory locks never clears
     * and "please try again" loops the customer forever while the operator
     * sees nothing at all. Every other write path -- customer reschedule,
     * service change, admin drag-and-drop, staff portal, REST -- still said
     * "that calendar is being updated" for both, and logged nothing.
     *
     * The correctness behaviour is unchanged and was already right: all of
     * those paths refuse the mutation. This only makes the refusal legible.
     *
     * @since 4.7.6
     * @return array{message:string,error_code:string,status:int}
     */
    public static function failure_details() {
        if ( 'unsupported' !== self::$last_failure ) {
            return array(
                'message'    => __( 'That calendar is being updated. Please try again.', 'yatoon-booking-system' ),
                'error_code' => 'booking_calendar_busy',
                'status'     => 409,
            );
        }

        // One log line an hour is enough to diagnose the host; this fires on
        // every booking attempt while the database stays in this state.
        if ( false === get_transient( 'yatoon_advisory_lock_logged' ) ) {
            set_transient( 'yatoon_advisory_lock_logged', '1', HOUR_IN_SECONDS );
            if ( function_exists( 'yatoon_safe_log' ) ) {
                yatoon_safe_log( 'Yatoon: booking write refused because this database does not grant advisory locks (GET_LOCK returned NULL). See Tools > Site Health.' );
            }
        }

        return array(
            'message'    => __( 'Booking changes are temporarily unavailable. Please contact the salon.', 'yatoon-booking-system' ),
            'error_code' => 'booking_locks_unavailable',
            'status'     => 503,
        );
    }

    /**
     * The same failure as a WP_Error, for REST callers.
     *
     * @since 4.7.6
     * @return WP_Error
     */
    public static function failure_wp_error() {
        $details = self::failure_details();
        return new WP_Error(
            'unsupported' === self::$last_failure ? 'yatoon_booking_locks_unavailable' : 'yatoon_booking_busy',
            $details['message'],
            array( 'status' => $details['status'] )
        );
    }

    /**
     * Why the most recent acquire() returned false.
     *
     * @since 4.7.0
     * @return string '' when the last call succeeded, otherwise 'busy' or 'unsupported'.
     */
    public static function last_failure() {
        return self::$last_failure;
    }

    /**
     * Can this database serialize bookings at all?
     *
     * Advisory locks are the only thing standing between two simultaneous
     * customers and the same appointment slot, and several situations remove
     * them silently: a managed database that disables GET_LOCK, a multi-writer
     * cluster (Galera, XtraDB, Aurora multi-master) where locks do not span
     * nodes, and query-splitting drop-ins such as HyperDB that can route
     * SELECT GET_LOCK to a replica or a different connection than the INSERT.
     *
     * 4.7.0: none of this was detectable from the admin before -- protection
     * just stopped, with nothing in the interface saying so.
     *
     * @since 4.7.0
     * @param bool $force Skip the cached result.
     * @return bool
     */
    public static function is_supported( $force = false ) {
        $cached = $force ? false : get_transient( 'yatoon_advisory_locks_multi_v2' );
        if ( ! $force && false !== $cached ) {
            return '1' === $cached;
        }

        global $wpdb;
        $version = (string) $wpdb->get_var( 'SELECT VERSION()' );
        $maria = false !== stripos( $version, 'mariadb' );
        preg_match( $maria ? '/(?:5\.5\.5-)?(\d+\.\d+\.\d+)/' : '/(\d+\.\d+\.\d+)/', $version, $parts );
        $ok = isset( $parts[1] ) && version_compare( $parts[1], $maria ? '10.2' : '5.7', '>=' );
        $probe = 'yatoon_probe_' . substr( hash( 'sha256', $wpdb->prefix . '|' . wp_generate_uuid4() ), 0, 32 );
        $other = $probe . '_2';
        if ( $ok ) {
            $ok = 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $probe ) )
                && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $other ) )
                && (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $probe ) ) === (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $other ) );
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $probe ) );
        }

        set_transient( 'yatoon_advisory_locks_multi_v2', $ok ? '1' : '0', HOUR_IN_SECONDS );
        return $ok;
    }

    /**
     * Register the Site Health test and the admin warning.
     *
     * @since 4.7.0
     * @return void
     */
    public static function init() {
        add_filter( 'site_status_tests', array( __CLASS__, 'register_site_health_test' ) );
        add_action( 'admin_notices', array( __CLASS__, 'maybe_warn' ) );
    }

    /**
     * @since 4.7.0
     * @param array $tests
     * @return array
     */
    public static function register_site_health_test( $tests ) {
        $tests['direct']['yatoon_advisory_locks'] = array(
            'label' => __( 'Yatoon booking conflict protection', 'yatoon-booking-system' ),
            'test'  => array( __CLASS__, 'site_health_test' ),
        );
        return $tests;
    }

    /**
     * @since 4.7.0
     * @return array
     */
    public static function site_health_test() {
        self::is_supported( true );
        $backend = self::backend();
        if ( 'advisory' === $backend ) {
            return array(
                'label'       => __( 'Yatoon can prevent double bookings', 'yatoon-booking-system' ),
                'status'      => 'good',
                'badge'       => array( 'label' => __( 'Yatoon Booking', 'yatoon-booking-system' ), 'color' => 'blue' ),
                'description' => '<p>' . esc_html__( 'This database supports the advisory locks Yatoon uses to serialize booking writes, so two customers submitting the same time at the same moment cannot both be accepted.', 'yatoon-booking-system' ) . '</p>',
                'test'        => 'yatoon_advisory_locks',
            );
        }
        if ( 'table' === $backend ) {
            return array(
                'label'       => __( 'Yatoon is using its backup booking lock', 'yatoon-booking-system' ),
                'status'      => 'recommended',
                'badge'       => array( 'label' => __( 'Yatoon Booking', 'yatoon-booking-system' ), 'color' => 'orange' ),
                'description' => '<p>' . esc_html__( 'This database did not grant a MySQL advisory lock, so Yatoon is serializing booking writes with a small lock table instead. Double-booking protection is active. Advisory locks are slightly faster; if your host can enable GET_LOCK, Yatoon will switch to it automatically.', 'yatoon-booking-system' ) . '</p>',
                'test'        => 'yatoon_advisory_locks',
            );
        }
        return array(
            'label'       => __( 'Yatoon cannot prevent double bookings on this database', 'yatoon-booking-system' ),
            'status'      => 'critical',
            'badge'       => array( 'label' => __( 'Yatoon Booking', 'yatoon-booking-system' ), 'color' => 'red' ),
            'description' => '<p>' . esc_html__( 'This database refused an advisory lock and Yatoon could not create its backup lock table (the database user may lack CREATE TABLE permission). Without a lock, two customers submitting the same time at the same moment could both be accepted, so online booking is paused. Ask your host to enable GET_LOCK or to allow CREATE TABLE for the WordPress database user.', 'yatoon-booking-system' ) . '</p>',
            'test'        => 'yatoon_advisory_locks',
        );
    }

    /**
     * Warn on Yatoon admin screens when protection is missing.
     *
     * @since 4.7.0
     * @return void
     */
    public static function maybe_warn() {
        if ( ! YATOON_Access::owner() ) {
            return;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || false === strpos( (string) $screen->id, 'yatoon' ) ) {
            return;
        }
        if ( 'none' !== self::backend() ) {
            return;
        }
        echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Yatoon: double-booking protection is not active.', 'yatoon-booking-system' ) . '</strong> ';
        esc_html_e( 'This database refused the advisory lock Yatoon uses to serialize booking writes and Yatoon could not create its backup lock table, so online booking is paused. Check Tools → Site Health for details, and ask your host to enable GET_LOCK or allow CREATE TABLE for the WordPress database user.', 'yatoon-booking-system' );
        echo '</p></div>';
    }

    /** @param string[]|string $locks Lock names returned by acquire(). */
    public static function release( $locks ) {
        foreach ( (array) $locks as $lock ) {
            if ( $lock ) {
                self::release_lock( (string) $lock );
            }
        }
    }

    // ------------------------------------------------------------------
    // Lock primitive: advisory locks first, lock table as the fallback.
    // ------------------------------------------------------------------

    /** @var array<string,int> Table-backed locks held by this request, with re-entrancy counts. */
    private static $table_held = array();

    /** @var array<string,YATOON_Lock_Connection> Sessions holding InnoDB row locks. */
    private static $table_connections = array();

    /** @var string Per-request owner token written to the lock table. */
    private static $owner = '';

    /** @var bool Whether the release-on-shutdown hook is registered. */
    private static $shutdown_registered = false;

    /**
     * Which mechanism serializes booking writes on this database.
     *
     * 'advisory' - MySQL GET_LOCK (preferred, nothing is stored).
     * 'table'    - connection-bound InnoDB row lock in a small lock table. Used when the
     *              database refuses advisory locks (managed/proxied services)
     *              or a site owner forces it with the filter or constant
     *              YATOON_BOOKING_LOCK_BACKEND.
     * 'none'     - neither works; booking writes are refused.
     *
     * @since 4.8.2
     * @return string
     */
    public static function backend() {
        static $resolved = array();
        $site_id = get_current_blog_id();
        $forced = defined( 'YATOON_BOOKING_LOCK_BACKEND' ) ? (string) YATOON_BOOKING_LOCK_BACKEND : '';
        $forced = (string) apply_filters( 'yatoon_booking_lock_backend', $forced );
        if ( in_array( $forced, array( 'advisory', 'table' ), true ) ) {
            if ( 'table' === $forced ) {
                return self::table_ready() ? 'table' : 'none';
            }
            return self::is_supported() ? 'advisory' : 'none';
        }
        if ( isset( $resolved[ $site_id ] ) ) {
            return $resolved[ $site_id ];
        }
        if ( self::is_supported() ) {
            $resolved[ $site_id ] = 'advisory';
        } else {
            $resolved[ $site_id ] = self::table_ready() ? 'table' : 'none';
        }
        return $resolved[ $site_id ];
    }

    /**
     * Take a named lock.
     *
     * @since 4.8.2
     * @param string $name    Lock name (64 characters or fewer).
     * @param int    $timeout Seconds to wait.
     * @param int    $ttl     Legacy expiry metadata. A live row-lock session never expires by time alone.
     * @return bool|null true acquired, false busy/timeout, null no usable backend.
     */
    public static function get_lock( $name, $timeout = 8, $ttl = 120 ) {
        global $wpdb;
        $name = (string) $name;
        $backend = self::backend();
        if ( 'none' === $backend ) {
            return null;
        }
        if ( 'advisory' === $backend ) {
            $raw = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, max( 0, (int) $timeout ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( null === $raw ) {
                return null;
            }
            return 1 === (int) $raw;
        }
        return self::table_acquire( $name, max( 0, (int) $timeout ), max( 5, (int) $ttl ) );
    }

    /**
     * Release a lock taken by get_lock(). Safe to call for a lock that is not held.
     *
     * @since 4.8.2
     * @param string $name Lock name.
     * @return void
     */
    public static function release_lock( $name ) {
        global $wpdb;
        $name = (string) $name;
        if ( isset( self::$table_held[ $name ] ) ) {
            self::table_release( $name );
            return;
        }
        if ( 'advisory' !== self::backend() ) {
            return;
        }
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }

    /**
     * Whether any connection currently holds a named lock.
     *
     * @since 4.8.2
     * @param string $name Lock name.
     * @return bool
     */
    public static function is_locked( $name ) {
        global $wpdb;
        $name = (string) $name;
        if ( isset( self::$table_held[ $name ] ) ) {
            return self::owns_lock( $name );
        }
        if ( 'table' === self::backend() ) {
            $table = self::table_name();
            $db = self::lock_connection();
            if ( ! $db ) { return true; }
            $db->query( 'START TRANSACTION' );
            $row = $db->get_row( $db->prepare( "SELECT owner, expires_at FROM {$table} WHERE lock_key = %s FOR UPDATE", $name ) );
            $busy = '' !== $db->last_error || ( $row && '' !== $row->owner && (int) $row->expires_at >= time() );
            $db->query( 'ROLLBACK' );
            $db->close();
            return $busy;
        }
        return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }

    /** @return string */
    public static function table_name() {
        global $wpdb;
        return $wpdb->prefix . 'yatoon_locks';
    }

    /** Whether this request still owns the physical lock, including after a disconnect. */
    public static function owns_lock( $name ) {
        global $wpdb;
        if ( isset( self::$table_connections[ $name ] ) ) {
            $db = self::$table_connections[ $name ];
            $owner = $db->get_var( $db->prepare( 'SELECT owner FROM ' . self::table_name() . ' WHERE lock_key = %s', $name ) );
            return '' === $db->last_error && is_string( $owner ) && hash_equals( self::owner(), $owner );
        }
        return 'advisory' === self::backend()
            && (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $name ) ) === (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
    }

    /**
     * Keep the lock table transactional. The separate session owns each row
     * until release or disconnect, without touching the booking transaction.
     *
     * @since 4.8.2
     * @return bool
     */
    public static function table_ready() {
        global $wpdb;
        static $ready = array();
        $site_id = get_current_blog_id();
        if ( isset( $ready[ $site_id ] ) ) {
            return $ready[ $site_id ];
        }
        $table = self::table_name();
        $status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ) );
        if ( $status && 'INNODB' === strtoupper( $status->Engine ) ) { return $ready[ $site_id ] = true; }
        $charset = $wpdb->get_charset_collate();
        $wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} (
            lock_key varchar(100) NOT NULL,
            owner varchar(64) NOT NULL DEFAULT '',
            expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (lock_key),
            KEY expires_at (expires_at)
        ) ENGINE=InnoDB {$charset}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- plugin-owned table.
        if ( $status && 'INNODB' !== strtoupper( $status->Engine ) ) {
            $wpdb->query( "ALTER TABLE {$table} ENGINE=InnoDB" );
        }
        $status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ) );
        $ready[ $site_id ] = $status && 'INNODB' === strtoupper( $status->Engine );
        if ( $ready[ $site_id ] ) {
            update_option( 'yatoon_lock_table_ready', '1', false );
        }
        return $ready[ $site_id ];
    }

    private static function owner() {
        if ( '' === self::$owner ) {
            self::$owner = substr( wp_generate_uuid4(), 0, 36 ) . '-' . getmypid();
        }
        return self::$owner;
    }

    private static function table_acquire( $name, $timeout, $ttl ) {
        if ( isset( self::$table_held[ $name ] ) ) {
            if ( ! self::owns_lock( $name ) ) { return false; }
            ++self::$table_held[ $name ];
            return true;
        }
        $table    = self::table_name();
        $owner    = self::owner();
        $deadline = microtime( true ) + $timeout;
        $db       = self::lock_connection();
        if ( ! $db ) { return null; }
        do {
            // Commit only an empty placeholder. The following transaction holds
            // the row exclusively, even while mail/HTTP blocks beyond the TTL.
            $exists = $db->get_var( $db->prepare( "SELECT lock_key FROM {$table} WHERE lock_key = %s", $name ) );
            if ( '' !== $db->last_error ) { break; }
            if ( null === $exists && false === $db->query( $db->prepare( "INSERT IGNORE INTO {$table} (lock_key, owner, expires_at) VALUES (%s, '', 0)", $name ) ) ) {
                if ( microtime( true ) >= $deadline ) { break; }
                continue;
            }
            if ( false === $db->query( 'START TRANSACTION' ) ) { break; }
            $row = $db->get_row( $db->prepare( "SELECT owner, expires_at FROM {$table} WHERE lock_key = %s FOR UPDATE", $name ) );
            // Respect unexpired leases left by a pre-update worker. New workers
            // rely on the physical row lock, not the timestamp in this row.
            if ( $row && '' === $db->last_error && ( '' === $row->owner || (int) $row->expires_at < time() ) ) {
                $updated = $db->query( $db->prepare( "UPDATE {$table} SET owner = %s, expires_at = %d WHERE lock_key = %s", $owner, time() + $ttl, $name ) );
                if ( false !== $updated ) {
                    self::$table_held[ $name ] = 1;
                    self::$table_connections[ $name ] = $db;
                    if ( ! self::$shutdown_registered ) {
                        self::$shutdown_registered = true;
                        register_shutdown_function( array( __CLASS__, 'release_all_table_locks' ) );
                    }
                    return true;
                }
            }
            $db->query( 'ROLLBACK' );
            if ( microtime( true ) >= $deadline ) { break; }
            usleep( 20000 );
        } while ( microtime( true ) < $deadline );
        $db->query( 'ROLLBACK' );
        $db->close();
        return false;
    }

    /** A dedicated session prevents lock lifetime from depending on an application transaction. */
    private static function lock_connection() {
        require_once __DIR__ . '/class-yatoon-lock-connection.php';
        $db = new YATOON_Lock_Connection( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
        $db->suppress_errors( true );
        if ( ! $db->ready || false === $db->query( 'SET SESSION innodb_lock_wait_timeout = 1' ) ) {
            $db->close();
            return null;
        }
        $db->query( 'SET SESSION wait_timeout = 86400' );
        return $db;
    }

    private static function table_release( $name ) {
        if ( ! isset( self::$table_held[ $name ] ) ) {
            return;
        }
        if ( --self::$table_held[ $name ] > 0 ) {
            return;
        }
        unset( self::$table_held[ $name ] );
        $table = self::table_name();
        $db = self::$table_connections[ $name ];
        unset( self::$table_connections[ $name ] );
        $db->query( $db->prepare( "DELETE FROM {$table} WHERE lock_key = %s AND owner = %s", $name, self::owner() ) );
        $db->query( 'COMMIT' );
        $db->close();
    }

    /** Shutdown safety net: never leave a table lock behind for the full TTL. */
    public static function release_all_table_locks() {
        foreach ( array_keys( self::$table_held ) as $name ) {
            self::$table_held[ $name ] = 1;
            self::table_release( $name );
        }
    }
}
