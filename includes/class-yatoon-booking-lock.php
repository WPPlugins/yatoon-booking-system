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
     * Acquire all calendar-day locks touched by an interval.
     *
     * @param DateTimeInterface|string $start_at Booking start in site time.
     * @param DateTimeInterface|string $end_at   Booking end in site time.
     * @param int                      $timeout  Seconds to wait per lock.
     * @return string[]|false
     */
    public static function acquire( $start_at, $end_at = null, $timeout = 8 ) {
        global $wpdb;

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
            $raw  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, max( 1, (int) $timeout ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( 1 !== (int) $raw ) {
                // NULL means the server could not evaluate GET_LOCK at all --
                // a proxy or managed service that has disabled advisory locks,
                // not a busy calendar. '0' is an honest timeout. The caller
                // shows a different message for each, and the Site Health test
                // below tells the operator which situation they are in.
                self::$last_failure = ( null === $raw ) ? 'unsupported' : 'busy';
                self::release( $locks );
                return false;
            }
            $locks[] = $lock;
        }

        self::$last_failure = '';
        return $locks;
    }

    /** @var string '' | 'busy' | 'unsupported' */
    private static $last_failure = '';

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
        $cached = $force ? false : get_transient( 'yatoon_advisory_locks_ok' );
        if ( ! $force && false !== $cached ) {
            return '1' === $cached;
        }

        global $wpdb;
        $probe = 'yatoon_probe_' . md5( home_url() . '|advisory-lock-probe' );
        $got   = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $probe, 1 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $ok    = ( 1 === (int) $got );
        if ( $ok ) {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $probe ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        }

        set_transient( 'yatoon_advisory_locks_ok', $ok ? '1' : '0', HOUR_IN_SECONDS );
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
        $ok = self::is_supported( true );
        return array(
            'label'       => $ok
                ? __( 'Yatoon can prevent double bookings', 'yatoon-booking-system' )
                : __( 'Yatoon cannot prevent double bookings on this database', 'yatoon-booking-system' ),
            'status'      => $ok ? 'good' : 'critical',
            'badge'       => array(
                'label' => __( 'Yatoon Booking', 'yatoon-booking-system' ),
                'color' => $ok ? 'blue' : 'red',
            ),
            'description' => '<p>' . ( $ok
                ? esc_html__( 'This database supports the advisory locks Yatoon uses to serialize booking writes, so two customers submitting the same time at the same moment cannot both be accepted.', 'yatoon-booking-system' )
                : esc_html__( 'This database did not grant an advisory lock. Yatoon uses MySQL GET_LOCK to make "check the slot, then write the booking" a single step. Without it, two customers submitting the same time at the same moment can both be accepted. Common causes are a managed database that disables advisory locks, a multi-writer cluster where locks do not span nodes, and a database drop-in that sends reads to a replica. Ask your host to enable GET_LOCK or to pin booking writes to a single writer.', 'yatoon-booking-system' ) ) . '</p>',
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
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || false === strpos( (string) $screen->id, 'yatoon' ) ) {
            return;
        }
        if ( self::is_supported() ) {
            return;
        }
        echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Yatoon: double-booking protection is not active.', 'yatoon-booking-system' ) . '</strong> ';
        esc_html_e( 'This database refused the advisory lock Yatoon uses to serialize booking writes, so two customers can be accepted for the same time. Check Tools → Site Health for details, and ask your host to enable GET_LOCK or pin booking writes to a single database writer.', 'yatoon-booking-system' );
        echo '</p></div>';
    }

    /** @param string[]|string $locks Lock names returned by acquire(). */
    public static function release( $locks ) {
        global $wpdb;
        foreach ( (array) $locks as $lock ) {
            if ( $lock ) {
                $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            }
        }
    }
}
