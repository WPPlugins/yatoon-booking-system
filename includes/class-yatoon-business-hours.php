<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
/**
 * YATOON_Business_Hours
 *
 * Core: manage business hours, generate local time slots, check conflicts
 * Square supplies its own availability; explicit Yatoon restrictions also use these shared checks.
 */
class YATOON_Business_Hours {

    /**
     * Resolve the trusted price for one employee performing one service.
     * A location-specific rule is most specific, followed by the employee's
     * normal service price, then the Square/service default.
     */
    public static function get_staff_service_price( $service_id, $staff_id, $default_price, $location_id = 0 ) {
        global $wpdb;

        $service_id    = absint( $service_id );
        $staff_id      = absint( $staff_id );
        $location_id   = absint( $location_id );
        $default_price = max( 0, (float) $default_price );

        if ( $staff_id && class_exists( 'YATOON_Staff_Locations' ) ) {
            $location_rule = YATOON_Staff_Locations::rule_for( $staff_id, $service_id, $location_id );
            if ( $location_rule && null !== $location_rule->price_override && '' !== $location_rule->price_override ) {
                return max( 0, (float) $location_rule->price_override );
            }
        }

        if ( ! $staff_id || ! $service_id ) {
            return $default_price;
        }

        $table = $wpdb->prefix . 'yatoon_staff_services';
        static $has_price_column = array();
        $site_id = get_current_blog_id();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ( ! isset( $has_price_column[ $site_id ] ) ) {
            $has_price_column[ $site_id ] = (bool) yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'price_override' ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        if ( ! $has_price_column[ $site_id ] ) {
            return $default_price;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }

        $override = yatoon_db_get_var( $wpdb->prepare(
            "SELECT price_override FROM `{$table}` WHERE staff_id = %d AND service_id = %d LIMIT 1",
            $staff_id,
            $service_id
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return null !== $override && '' !== $override ? max( 0, (float) $override ) : $default_price;
    }

    /**
     * Per-request memos. Neither a staff member's time off nor a connected
     * calendar's busy list can change while a single request is running, and
     * both are consulted once per candidate slot by several checkers.
     *
     * @since 4.7.0
     * @var array<int,string>
     */
    private static $time_off_rules_memo = array();

    /** @since 4.7.0 @var array<string,array<int,object>> */
    private static $external_busy_memo = array();

    /**
     * Get the option key used for manual staff time-off blocks.
     */
    public static function get_staff_time_off_option_key( $staff_id ) {
        return 'yatoon_staff_time_off_' . absint( $staff_id );
    }

    /**
     * Normalize free-form textarea input for staff time-off rules.
     *
     * Supported formats:
     * - 2026-05-01 09:00|2026-05-01 13:00|Vacation
     * - 2026-05-02|all_day|Conference
     */
    public static function normalize_staff_time_off_rules( $raw_rules ) {
        $raw_rules = str_replace( array( "\r\n", "\r" ), "\n", (string) $raw_rules );
        $lines = array_filter( array_map( 'trim', explode( "\n", $raw_rules ) ) );
        $clean = array();

        foreach ( $lines as $line ) {
            $parts = array_map( 'trim', explode( '|', $line ) );
            if ( count( $parts ) < 2 ) {
                continue;
            }

            $start = sanitize_text_field( $parts[0] );
            $end   = sanitize_text_field( $parts[1] );
            $note  = isset( $parts[2] ) ? sanitize_text_field( $parts[2] ) : '';

            if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $start ) && strtolower( $end ) === 'all_day' ) {
                $normalized = $start . '|all_day';
                if ( $note !== '' ) {
                    $normalized .= '|' . $note;
                }
                $clean[] = $normalized;
                continue;
            }

            if (
                preg_match( '/^\d{4}-\d{2}-\d{2}\s\d{2}:\d{2}$/', $start ) &&
                preg_match( '/^\d{4}-\d{2}-\d{2}\s\d{2}:\d{2}$/', $end )
            ) {
                try {
                    $start_dt = new DateTime( $start );
                    $end_dt   = new DateTime( $end );
                    if ( $end_dt > $start_dt ) {
                        $normalized = $start_dt->format( 'Y-m-d H:i' ) . '|' . $end_dt->format( 'Y-m-d H:i' );
                        if ( $note !== '' ) {
                            $normalized .= '|' . $note;
                        }
                        $clean[] = $normalized;
                    }
                } catch ( Exception $e ) {
                    continue;
                }
            }
        }

        return implode( "\n", array_unique( $clean ) );
    }

    /**
     * Get parsed staff time-off blocks.
     *
     * @return array<int, array{start:DateTime,end:DateTime,reason:string,is_all_day:bool}>
     */
    /** Refresh time off immediately before a provider write. */
    public static function clear_staff_time_off_cache( $staff_id ) {
        unset( self::$time_off_rules_memo[ get_current_blog_id() ][absint($staff_id)] );
    }

    public static function get_staff_time_off_blocks( $staff_id, $tz = null ) {
        $staff_id = absint( $staff_id );
        if ( ! $staff_id ) {
            return array();
        }

        if ( ! ( $tz instanceof DateTimeZone ) ) {
            $tz = yatoon_timezone();
        }

        // 4.7.0: memoized for the request. A staff member's time off cannot
        // change while one request is running, but this is called once per
        // candidate slot from several availability checkers, so the repository
        // read behind it was being repeated dozens of times per page view.
        // save_staff_time_off_rules() clears the memo.
        if ( isset( self::$time_off_rules_memo[ get_current_blog_id() ][ $staff_id ] ) ) {
            $saved = self::$time_off_rules_memo[ get_current_blog_id() ][ $staff_id ];
        } else {
            $saved = YATOON_Schedule_Repository::get_staff_time_off_rules( $staff_id );
            if ( null === $saved ) {
                // Read-only compatibility path when the new table could not be
                // created. The migration keeps the option intact in that case.
                $saved = (string) get_option( self::get_staff_time_off_option_key( $staff_id ), '' );
            }
            $saved = self::normalize_staff_time_off_rules( $saved );
            self::$time_off_rules_memo[ get_current_blog_id() ][ $staff_id ] = $saved;
        }
        if ( $saved === '' ) {
            return array();
        }

        $blocks = array();
        $lines = array_filter( array_map( 'trim', explode( "\n", $saved ) ) );
        foreach ( $lines as $line ) {
            $parts = array_map( 'trim', explode( '|', $line ) );
            if ( count( $parts ) < 2 ) {
                continue;
            }

            $reason = isset( $parts[2] ) ? $parts[2] : '';

            try {
                if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $parts[0] ) && strtolower( $parts[1] ) === 'all_day' ) {
                    $start = new DateTime( $parts[0] . ' 00:00:00', $tz );
                    $end   = clone $start;
                    $end->modify( '+1 day' );
                    $blocks[] = array(
                        'start'      => $start,
                        'end'        => $end,
                        'reason'     => $reason,
                        'is_all_day' => true,
                    );
                    continue;
                }

                $start = new DateTime( $parts[0], $tz );
                $end   = new DateTime( $parts[1], $tz );
                if ( $end <= $start ) {
                    continue;
                }
                $blocks[] = array(
                    'start'      => $start,
                    'end'        => $end,
                    'reason'     => $reason,
                    'is_all_day' => false,
                );
            } catch ( Exception $e ) {
                continue;
            }
        }

        return $blocks;
    }

    /**
     * Return the raw textarea value for admin editing.
     */
    public static function get_staff_time_off_rules( $staff_id ) {
        $saved = YATOON_Schedule_Repository::get_staff_time_off_rules( $staff_id );
        return null === $saved ? (string) get_option( self::get_staff_time_off_option_key( $staff_id ), '' ) : $saved;
    }

    /**
     * Opaque identifier for removing one normalized time-off rule.
     *
     * @param string $rule Normalized rule line.
     * @return string
     */
    public static function time_off_rule_key( $rule ) {
        return hash_hmac( 'sha256', (string) $rule, wp_salt( 'nonce' ) );
    }

    /** Persist staff time off in the structured schedule table. */
    public static function save_staff_time_off_rules( $staff_id, $rules ) {
        $rules = self::normalize_staff_time_off_rules( $rules );
        unset( self::$time_off_rules_memo[ get_current_blog_id() ][ absint( $staff_id ) ] );
        if ( YATOON_Schedule_Repository::save_staff_time_off_rules( $staff_id, $rules ) ) {
            delete_option( self::get_staff_time_off_option_key( $staff_id ) );
            return true;
        }
        // Do not lose an admin's update if a host has temporarily denied DDL.
        return update_option( self::get_staff_time_off_option_key( $staff_id ), $rules, false );
    }

    /** Return explicit staff hours, falling back to business hours on upgraded sites. */
    public static function get_staff_hours( $staff_id ) {
        $hours = YATOON_Schedule_Repository::get_staff_weekly_hours( $staff_id );
        return is_array( $hours ) ? $hours : self::get_hours();
    }

    /** Save the staff member's real weekly booking schedule. */
    public static function save_staff_hours( $staff_id, $hours ) {
        return YATOON_Schedule_Repository::save_staff_weekly_hours( $staff_id, $hours );
    }

    /** Whether this staff member has at least one explicitly saved weekly shift. */
    public static function staff_has_weekly_availability( $staff_id ) {
        return YATOON_Schedule_Repository::staff_has_weekly_availability( $staff_id );
    }

    /** True when a slot falls outside this staff member's weekly booking hours. */
    public static function is_outside_staff_hours( $staff_id, $slot_start, $slot_end ) {
        $staff_id = absint( $staff_id );
        if ( ! $staff_id || ! ( $slot_start instanceof DateTimeInterface ) || ! ( $slot_end instanceof DateTimeInterface ) ) {
            return true;
        }
        $day = YATOON_Schedule_Repository::get_staff_day_hours( $staff_id, $slot_start->format('Y-m-d') );
        if ( is_wp_error( $day ) ) { return true; }
        if ( null === $day ) { return false; } // Square provides the default schedule.
        return ! self::window_fits_day_hours( $day, $slot_start, $slot_end );
    }

    /**
     * True when the slot is outside weekly staff hours or overlaps time off.
     */
    public static function has_staff_time_off_conflict( $staff_id, $slot_start, $slot_end, $tz = null ) {
        $staff_id = absint( $staff_id );
        if ( ! $staff_id ) {
            return false;
        }

        if ( ! ( $slot_start instanceof DateTimeInterface ) || ! ( $slot_end instanceof DateTimeInterface ) ) {
            return false;
        }

        if ( class_exists( 'YATOON_Group_Appointments' ) && YATOON_Group_Appointments::staff_has_session_conflict( $staff_id, $slot_start, $slot_end ) ) {
            return true;
        }

        if ( self::is_outside_staff_hours( $staff_id, $slot_start, $slot_end ) ) {
            return true;
        }

        foreach ( self::get_staff_time_off_blocks( $staff_id, $tz ) as $block ) {
            if ( $slot_start < $block['end'] && $slot_end > $block['start'] ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Default business hours structure
     */
    public static function get_default_hours() {
        return array(
            'mon' => array('open' => true,  'start' => '09:00', 'end' => '18:00', 'break_start' => '', 'break_end' => ''),
            'tue' => array('open' => true,  'start' => '09:00', 'end' => '18:00', 'break_start' => '', 'break_end' => ''),
            'wed' => array('open' => true,  'start' => '09:00', 'end' => '18:00', 'break_start' => '', 'break_end' => ''),
            'thu' => array('open' => true,  'start' => '09:00', 'end' => '18:00', 'break_start' => '', 'break_end' => ''),
            'fri' => array('open' => true,  'start' => '09:00', 'end' => '18:00', 'break_start' => '', 'break_end' => ''),
            'sat' => array('open' => true,  'start' => '10:00', 'end' => '17:00', 'break_start' => '', 'break_end' => ''),
            'sun' => array('open' => false, 'start' => '10:00', 'end' => '17:00', 'break_start' => '', 'break_end' => ''),
        );
    }

    /**
     * Get current business hours settings
     */
    public static function get_hours() {
        $hours = YATOON_Schedule_Repository::get_business_hours();
        if ( null === $hours ) {
            $saved = get_option('yatoon_business_hours', '');
            $hours = $saved ? json_decode($saved, true) : null;
        }
        if ( is_array( $hours ) ) {
            // Merge with defaults to handle newly added fields
            $defaults = self::get_default_hours();
            foreach ($defaults as $day => $vals) {
                if (!isset($hours[ $day ])) { $hours[ $day ] = $vals;
                }
                $hours[ $day ] = array_merge($vals, $hours[ $day ]);
            }
            return $hours;
        }
        return self::get_default_hours();
    }

    /**
     * Save business hours settings
     */
    public static function save_hours( $data ) {
        $days    = array('mon','tue','wed','thu','fri','sat','sun');
        $cleaned = array();
        foreach ($days as $day) {
            $cleaned[ $day ] = array(
                'open'        => !empty($data[ $day ]['open']),
                'start'       => sanitize_text_field($data[ $day ]['start'] ?? '09:00'),
                'end'         => sanitize_text_field($data[ $day ]['end']   ?? '18:00'),
                'break_start' => sanitize_text_field($data[ $day ]['break_start'] ?? ''),
                'break_end'   => sanitize_text_field($data[ $day ]['break_end']   ?? ''),
            );
        }
        if ( YATOON_Schedule_Repository::save_business_hours( $cleaned ) ) {
            delete_option( 'yatoon_business_hours' );
            delete_option( YATOON_Schedule_Repository::BUSINESS_FALLBACK_OPTION );
            return true;
        }
        // A failed table write makes the compatibility option authoritative.
        // The explicit marker prevents stale table rows from hiding the
        // administrator's newly saved value on the next read.
        $encoded = wp_json_encode( $cleaned );
        update_option( 'yatoon_business_hours', $encoded, false );
        if ( (string) get_option( 'yatoon_business_hours', '' ) !== $encoded ) {
            return false;
        }
        update_option( YATOON_Schedule_Repository::BUSINESS_FALLBACK_OPTION, '1', false );
        return true;
    }

    /**
     * Get whether a day is open and its time range
     * @param string $date  Y-m-d
     * @return array|false  false = closed
     */
    public static function get_day_hours( $date, $tz = null ) {
        if ( self::is_closed_date( $date ) ) {
            return false;
        }
        $special = self::get_special_hours();
        if ( isset( $special[ $date ] ) ) {
            return array( 'open' => true, 'start' => $special[ $date ]['start'], 'end' => $special[ $date ]['end'], 'break_start' => '', 'break_end' => '', 'special' => true );
        }
        $hours    = self::get_hours();
        $local_tz = $tz instanceof DateTimeZone ? $tz : yatoon_timezone();
        $day_dt   = new DateTimeImmutable($date . ' 12:00:00', $local_tz);
        $day_key  = strtolower($day_dt->format('D')); // mon/tue/...
        $day_data = $hours[ $day_key ] ?? null;
        if (!$day_data || empty($day_data['open'])) { return false;
        }
        return $day_data;
    }

    /**
     * One-time opening hours for single dates, e.g. "2026-11-23 09:30-19:00".
     * They replace the weekly hours for that date only; a closed date still wins.
     *
     * @param string|null $raw Text to parse; defaults to the saved option.
     * @return array Y-m-d => array( 'start' => 'HH:MM', 'end' => 'HH:MM' ), sorted by date.
     */
    public static function get_special_hours( $raw = null ) {
        $raw = null === $raw ? get_option( 'yatoon_special_hours', '' ) : $raw;
        $out = array();
        foreach ( preg_split( '/\r\n|\r|\n/', is_scalar( $raw ) ? (string) $raw : '' ) as $line ) {
            $line = trim( str_replace( array( "\u{2013}", "\u{2014}" ), '-', $line ) );
            if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})\s+(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})$/', $line, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
                continue;
            }
            $start = sprintf( '%02d:%s', (int) $m[4], $m[5] );
            $end   = sprintf( '%02d:%s', (int) $m[6], $m[7] );
            $valid = '/^(?:[01]\d|2[0-3]):[0-5]\d$/';
            if ( ! preg_match( $valid, $start ) || ! preg_match( $valid, $end ) || $end <= $start ) {
                continue;
            }
            $out[ $m[1] . '-' . $m[2] . '-' . $m[3] ] = array( 'start' => $start, 'end' => $end );
        }
        ksort( $out );
        return $out;
    }

    /** Return whether an explicit site-wide closure contains this local date. */
    public static function is_closed_date( $date ) {
        $date = trim( (string) $date );
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return false;
        }
        $closed = preg_split( '/[\s,]+/', (string) get_option( 'yatoon_closed_dates', '' ) );
        return in_array( $date, array_filter( array_map( 'trim', (array) $closed ) ), true );
    }

    /** Parse a local wall-clock value without silently normalizing DST gaps/folds. */
    public static function parse_strict_local_datetime( $value, DateTimeZone $tz ) {
        $value = (string) $value;
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) ) {
            return false;
        }
        if ( '00' !== substr( $value, -2 ) ) {
            return false;
        }
        try {
            $dt = new DateTime( $value, $tz );
            if ( $dt->format( 'Y-m-d H:i:s' ) !== $value ) {
                return false;
            }
            $wall = ( new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
            $transitions = $tz->getTransitions( $dt->getTimestamp() - 86400, $dt->getTimestamp() + 86400 );
            foreach ( is_array( $transitions ) ? $transitions : array() as $index => $transition ) {
                if ( 0 === $index ) {
                    continue;
                }
                $previous = $transitions[ $index - 1 ];
                if ( (int) $transition['offset'] < (int) $previous['offset'] ) {
                    $fold_start = (int) $transition['ts'] + (int) $transition['offset'];
                    $fold_end   = (int) $transition['ts'] + (int) $previous['offset'];
                    if ( $wall >= $fold_start && $wall < $fold_end ) {
                        return false;
                    }
                }
            }
            return $dt;
        } catch ( Exception $exception ) {
            return false;
        }
    }

    /** Accept the browser's absolute ISO timestamp or an exact salon wall-clock value. */
    public static function parse_booking_start($value,DateTimeZone $tz) {
        $value=(string)$value;
        if(preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:00(?:\.000)?(Z|[+-]\d{2}:\d{2})?$/D',$value,$match)) {
            $wall=str_replace('T',' ',substr($value,0,19));
            $check=DateTime::createFromFormat('!Y-m-d H:i:s',$wall,new DateTimeZone('UTC'));
            if(!$check || $check->format('Y-m-d H:i:s')!==$wall) return false;
            if(empty($match[1])) return self::parse_strict_local_datetime($wall,$tz);
            try { $instant=new DateTime($value);$instant->setTimezone($tz); }
            catch(Exception $e) { return false; }
            return self::parse_strict_local_datetime($instant->format('Y-m-d H:i:s'),$tz);
        }
        return self::parse_strict_local_datetime($value,$tz);
    }

    /** Return the continuous open segments used by availability and the grid. */
    public static function get_day_segments( $date, $tz = null ) {
        $tz = $tz instanceof DateTimeZone ? $tz : yatoon_timezone();
        $day = self::get_day_hours( $date, $tz );
        return $day ? self::build_segments( $day, $date, $tz ) : array();
    }

    /** Read effective staff segments without inventing provider-only availability. */
    public static function get_staff_day_segments( $staff_id, $date, $tz = null ) {
        $day = YATOON_Schedule_Repository::get_staff_day_hours( $staff_id, $date );
        if ( null === $day || is_wp_error( $day ) ) {
            return $day;
        }
        $tz = $tz instanceof DateTimeZone ? $tz : yatoon_timezone();
        return ! empty( $day['open'] ) ? self::build_segments( $day, $date, $tz ) : array();
    }

    /** Check that a named employee may perform a service in this window. */
    public static function staff_can_perform_service( $service_id, $staff_id, $start = null, $end = null, $location_id = 0 ) {
        global $wpdb;
        static $staff_cache = array();
        static $service_staff_cache = array();
        $site_id = get_current_blog_id();
        $service_id  = absint( $service_id );
        $staff_id    = absint( $staff_id );
        $location_id = absint( $location_id );
        if ( ! $service_id || ! $staff_id ) {
            return false;
        }
        if ( ! isset( $staff_cache[ $site_id ][ $staff_id ] ) ) {
            $staff_cache[ $site_id ][ $staff_id ] = (bool) yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE id=%d AND is_active=1 AND is_bookable=1 LIMIT 1", $staff_id ) );
        }
        if ( ! $staff_cache[ $site_id ][ $staff_id ] ) {
            return false;
        }
        if ( ! isset( $service_staff_cache[ $site_id ][ $service_id ] ) ) {
            $service_staff_cache[ $site_id ][ $service_id ] = array_map(
                'absint',
                (array) yatoon_db_get_col( $wpdb->prepare( "SELECT staff_id FROM {$wpdb->prefix}yatoon_staff_services WHERE service_id=%d", $service_id ) )
            );
        }
        if ( $service_staff_cache[ $site_id ][ $service_id ] && ! in_array( $staff_id, $service_staff_cache[ $site_id ][ $service_id ], true ) ) {
            return false;
        }
        if ( $location_id && class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::allows( $staff_id, $service_id, $location_id, $start, $end ) ) {
            return false;
        }
        return true;
    }

    /**
     * True only when the complete requested window fits inside one open
     * segment. This is shared by every server-side booking entry point so a
     * request cannot be forged into the second or later closed gap.
     */
    public static function window_fits_day_hours( $day, $start, $end ) {
        if ( ! is_array( $day ) || empty( $day['open'] )
            || ! ( $start instanceof DateTimeInterface )
            || ! ( $end instanceof DateTimeInterface )
            || $end <= $start
            || $start->format( 'Y-m-d' ) !== $end->format( 'Y-m-d' ) ) {
            return false;
        }
        $segments = self::build_segments( $day, $start->format( 'Y-m-d' ), $start->getTimezone() );
        foreach ( $segments as $segment ) {
            if ( $start >= $segment['start'] && $end <= $segment['end'] ) {
                return true;
            }
        }
        return false;
    }

    /** Check every sequential segment at its real location-local date, never create provider availability. */
    public static function check_square_staff_schedule( $booking, $zone ) {
        global $wpdb;
        if ( !($zone instanceof DateTimeZone) || empty($booking['start_at']) || empty($booking['appointment_segments']) ) { return new WP_Error('staff_hours_booking',__('The complete appointment time and staff must be verified.', 'yatoon-booking-system')); }
        try{$cursor=new DateTimeImmutable($booking['start_at']);$cursor=$cursor->setTimezone($zone);}catch(Exception $error){return new WP_Error('staff_hours_start',__('The appointment time is invalid.', 'yatoon-booking-system'));}
        if ( array_sum( array_column( $booking['appointment_segments'], 'duration_minutes' ) ) <= 0 ) {
            return new WP_Error( 'staff_hours_segment', __( 'The complete appointment duration and staff must be verified.', 'yatoon-booking-system' ) );
        }
        static $staff_map = array();
        $site_id = get_current_blog_id();
        $staff_map[ $site_id ] = $staff_map[ $site_id ] ?? array();
        foreach($booking['appointment_segments']as$segment){
            $square_id=(string)($segment['team_member_id']??'');$minutes=(int)($segment['duration_minutes']??0);
            if(!$square_id||$minutes<0){return new WP_Error('staff_hours_segment',__('The complete appointment duration and staff must be verified.', 'yatoon-booking-system'));}
            // A catalog-backed price-only add-on consumes no employee time.
            if ( 0 === $minutes ) { continue; }
            $end=$cursor->setTimestamp($cursor->getTimestamp()+$minutes*60);
            if(!array_key_exists( $square_id, $staff_map[ $site_id ] )){
                $ids=yatoon_db_get_col($wpdb->prepare("SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE square_id=%s",$square_id));
                if($wpdb->last_error){return new WP_Error('staff_hours_read',__('Employee hours could not be checked. Try again.', 'yatoon-booking-system'));}
                if(count((array)$ids)>1){return new WP_Error('staff_hours_identity',__('Square staff is linked to multiple Yatoon employees. Review the staff association.', 'yatoon-booking-system'));}
                $staff_map[ $site_id ][ $square_id ]=$ids?absint(reset($ids)):0;
            }
            if($staff_map[ $site_id ][ $square_id ]){
                $day=YATOON_Schedule_Repository::get_staff_day_hours($staff_map[ $site_id ][ $square_id ],$cursor->format('Y-m-d'));
                if(is_wp_error($day)){return $day;}
                if((null!==$day&&!self::window_fits_day_hours($day,$cursor,$end))||self::has_staff_time_off_conflict($staff_map[ $site_id ][ $square_id ],$cursor,$end,$zone)){return false;}
            }
            $cursor=$end;
        }
        return true;
    }

    /**
     * Generate all available time slots for a day (excluding conflicts and breaks)
     *
     * KEY FIX: Now respects service-staff assignments.
     * - If staff_id > 0 (named staff): check only that staff member's bookings.
     * - If staff_id = 0 (Any staff):   find all staff who CAN do this service,
     *   then show a slot only if AT LEAST ONE of those staff is free.
     *   This prevents: (a) showing Lisa's free slots for Acrylic when Lisa can't do Acrylic,
     *                  (b) hiding slots when only one staff is booked but another is still free.
     *
     * @param string $date        Y-m-d
     * @param int    $service_id
     * @param int    $staff_id    0 = any staff
     * @param int    $location_id Optional Yatoon location context.
     * @return array  [['time'=>'09:00','display'=>'9:00 AM','start_at'=>'ISO8601'],...]
     */
	    public static function generate_slots( $date, $service_id, $staff_id = 0, $duration_override = null, $location_id = 0, $option_ids = array(), $gender_preference = 'any' ) {
        $tz = yatoon_timezone( absint( $location_id ) ?: null );
        try {
            $requested_day = new DateTime( $date . ' 12:00:00', $tz );
        } catch ( Exception $e ) {
            return array();
        }
        if ( self::violates_booking_horizon( $requested_day, $requested_day->getTimezone() ) ) {
            return array();
        }
        $day = self::get_day_hours( $date, $tz );
        if (!$day) { return array(); // closed
        }

        global $wpdb;

        // Service duration plus the buffers and lead time configured for it.
        // 4.7.0: this generator read only duration_minutes, which is why the
        // three scheduling columns had no observable effect anywhere.
        $rules      = self::get_service_scheduling_rules( $service_id );
	        $duration = $duration_override ? intval($duration_override) : ( $rules['duration'] ?: 60 );
	        $duration = max( 1, $duration );
        $pad_before = (int) $rules['buffer_before'];
        $pad_after  = (int) $rules['buffer_after'];

        $interval = max( 1, intval(get_option('yatoon_slot_interval', 30)) );

        // Earliest a new booking may start. Previously any future day passed
        // unconditionally, so a 24-hour notice policy still offered tomorrow
        // morning.
        $now      = self::get_booking_cutoff( $tz, $rules['lead_minutes'] );

        $segments = self::build_segments($day, $date, $tz);

        // -- Determine which staff members are eligible for this service --------
        if ($staff_id > 0) {
            // Named staff: check only them
            $eligible_staff_ids = array($staff_id);
        } else {
            // Any staff: only staff who are assigned to this service
            $table_ss  = $wpdb->prefix . 'yatoon_staff_services'; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $table_stf = $wpdb->prefix . 'yatoon_staff'; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $assigned = yatoon_db_get_col($wpdb->prepare(
                "SELECT s.id FROM $table_stf s
                 INNER JOIN $table_ss ss ON s.id = ss.staff_id
                 WHERE ss.service_id = %d AND s.is_active = 1 AND s.is_bookable = 1
                 ORDER BY s.sort_order ASC, s.name ASC",
                $service_id
            ));
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

            if (!empty($assigned)) {
                $eligible_staff_ids = array_map('intval', $assigned);
            } else {
                // Local mode should keep taking bookings even if the assignment table
                // is empty or an older install has not saved service assignments yet.
                $eligible_staff_ids = array_map('intval', (array) yatoon_db_get_col(
                    "SELECT id FROM $table_stf WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC"
                ));
            }
        }

        $eligible_staff_ids = YATOON_Gender_Preference::filter_ids( $eligible_staff_ids, $gender_preference );
        if (empty($eligible_staff_ids)) { return array();
        }

        if ( class_exists( 'YATOON_Staff_Locations' ) && absint( $location_id ) ) {
            $eligible_staff_ids = array_values( array_filter( $eligible_staff_ids, static function ( $candidate_id ) use ( $service_id, $location_id ) {
                return YATOON_Staff_Locations::is_assigned( $candidate_id, $service_id, $location_id );
            } ) );
        }
        if ( empty( $eligible_staff_ids ) ) {
            return array();
        }

        // Pre-load bookings per eligible staff member
        $bookings_by_staff = array();
        foreach ($eligible_staff_ids as $sid) {
            $bookings_by_staff[ $sid ] = self::get_booked_slots( $date, $sid, $tz );
        }

        $resource_window_start = ( new DateTime( $date . ' 00:00:00', $tz ) )->modify( '-1 day' );
        $resource_window_end   = ( new DateTime( $date . ' 23:59:59', $tz ) )->modify( '+1 day' );
        $resource_plan = class_exists( 'YATOON_Resources' )
            ? YATOON_Resources::day_planner( $service_id, $resource_window_start, $resource_window_end, 0, $location_id )
            : null;

        $slots = array();

        foreach ($segments as $seg) {
            $cursor = clone $seg['start'];

            while (true) {
                if ( $cursor >= $seg['end'] ) { break;
                }

                // 4.7.0: the cutoff applies on every day, not only today.
                if ( $cursor > $now ) {
                    // Slot is available if AT LEAST ONE eligible staff member is free
                    $someone_free = false;
                    foreach ($eligible_staff_ids as $sid) {
                        $staff_duration = self::get_staff_service_duration( $service_id, $sid, $duration, $option_ids );
                        $slot_end = ( clone $cursor )->modify( "+{$staff_duration} minutes" );
                        if ( $slot_end > $seg['end'] ) {
                            continue;
                        }
                        if (
                            !self::has_conflict($cursor, $slot_end, $bookings_by_staff[ $sid ], $pad_before, $pad_after, $service_id) &&
                            '' === self::staff_stage_reason($service_id,$sid,$cursor,$slot_end,$location_id) &&
                            ( null === $resource_plan || YATOON_Resources::plan_allows( $resource_plan, $cursor, $slot_end ) )
                        ) {
                            $someone_free = true;
                            break;
                        }
                    }

                    if ($someone_free) {
                        $slots[] = array(
                            'time'     => $cursor->format('H:i'),
                            'display'  => $cursor->format(( class_exists( 'YATOON_Customer_Language' ) ? YATOON_Customer_Language::slot_time_format() : 'g:i A' )),
                            'start_at' => $cursor->format('c'),
                        );
                    }
                }

                $cursor->modify("+{$interval} minutes");
            }
        }

        // 4.11.0: gap-fill. The fixed grid hides time that is genuinely free, for
        // example the 10 minutes after a 10:20 finish, or a shift that starts at
        // 9:15. Also test the moments a staff member actually becomes free.
        if ( self::gap_fill_enabled() && $slots !== null ) {
            $slots = self::add_gap_fill_slots( $slots, $date, $tz, $segments, $eligible_staff_ids, $bookings_by_staff, array(
                'service_id' => $service_id, 'duration' => $duration, 'option_ids' => $option_ids,
                'pad_before' => $pad_before, 'pad_after' => $pad_after, 'interval' => $interval,
                'now' => $now, 'location_id' => $location_id, 'resource_plan' => $resource_plan,
            ) );
        }

        return $slots;
    }

    /** Whether local availability also offers times right after bookings, breaks and shift starts. */
    public static function gap_fill_enabled() {
        return (bool) apply_filters( 'yatoon_local_gap_fill_slots', '1' === (string) get_option( 'yatoon_slot_gap_fill', '0' ) );
    }

    /**
     * Extra candidate start times for a day: shift starts and break ends,
     * the minute a booking (with its cleanup buffer) ends, and time-off ends.
     * Each is tested with exactly the checks the fixed grid uses. A candidate
     * is skipped when a slot already sits within 15 minutes, so the picker
     * is not flooded with near-duplicates.
     *
     * @param array $slots   Grid slots already found.
     * @param array $ctx     Values prepared by generate_slots().
     * @return array
     */
    private static function add_gap_fill_slots( array $slots, $date, DateTimeZone $tz, array $segments, array $staff_ids, array $bookings_by_staff, array $ctx ) {
        $candidates = array();
        foreach ( $staff_ids as $sid ) {
            try {
                $sday = class_exists( 'YATOON_Schedule_Repository' ) ? YATOON_Schedule_Repository::get_staff_day_hours( $sid, $date ) : null;
                if ( is_array( $sday ) && ( ! empty( $sday['segments'] ) || ( ! empty( $sday['open'] ) && isset( $sday['start'], $sday['end'] ) ) ) ) {
                    foreach ( self::build_segments( $sday, $date, $tz ) as $shift ) {
                        $candidates[] = $shift['start']->getTimestamp();
                    }
                }
                foreach ( (array) ( $bookings_by_staff[ $sid ] ?? array() ) as $b ) {
                    $booking_tz = $tz;
                    if ( ! empty( $b->booking_timezone ) ) {
                        try { $booking_tz = new DateTimeZone( (string) $b->booking_timezone ); } catch ( Exception $e ) { $booking_tz = $tz; }
                    }
                    $end_ts = ( new DateTime( $b->end_time, $booking_tz ) )->getTimestamp()
                        + ( isset( $b->pad_after ) ? max( 0, (int) $b->pad_after ) * 60 : 0 )
                        + max( 0, (int) $ctx['pad_before'] ) * 60;
                    $candidates[] = $end_ts;
                }
                foreach ( self::get_staff_time_off_blocks( $sid, $tz ) as $block ) {
                    if ( isset( $block['end'] ) && $block['end'] instanceof DateTimeInterface ) { $candidates[] = $block['end']->getTimestamp(); }
                }
            } catch ( Throwable $e ) {
                continue;
            }
        }
        if ( ! $candidates ) { return $slots; }

        $day_start = ( new DateTime( $date . ' 00:00:00', $tz ) )->getTimestamp();
        $day_end   = ( new DateTime( $date . ' 00:00:00', $tz ) )->modify( '+1 day' )->getTimestamp();
        $taken     = array();
        foreach ( $slots as $slot ) { $taken[] = strtotime( $slot['start_at'] ); }
        $min_gap   = min( 15, max( 5, (int) $ctx['interval'] ) ) * 60;

        $round = array();
        foreach ( $candidates as $ts ) {
            $ts = (int) ( ceil( $ts / 300 ) * 300 ); // whole 5-minute marks only.
            if ( $ts >= $day_start && $ts < $day_end ) { $round[ $ts ] = true; }
        }
        $round = array_keys( $round );
        sort( $round );
        $added = 0;
        foreach ( $round as $ts ) {
            if ( $added >= 40 ) { break; }
            $near = false;
            foreach ( $taken as $existing ) { if ( abs( $existing - $ts ) < $min_gap ) { $near = true; break; } }
            if ( $near ) { continue; }
            $cursor = ( new DateTime( '@' . $ts ) )->setTimezone( $tz );
            if ( $cursor <= $ctx['now'] ) { continue; }
            $in_hours = false;
            $seg_end  = null;
            foreach ( $segments as $seg ) {
                if ( $cursor >= $seg['start'] && $cursor < $seg['end'] ) { $in_hours = true; $seg_end = $seg['end']; break; }
            }
            if ( ! $in_hours ) { continue; }
            $free = false;
            foreach ( $staff_ids as $sid ) {
                $staff_duration = self::get_staff_service_duration( $ctx['service_id'], $sid, $ctx['duration'], $ctx['option_ids'] );
                $slot_end = ( clone $cursor )->modify( "+{$staff_duration} minutes" );
                if ( $slot_end > $seg_end ) { continue; }
                if (
                    ! self::has_conflict( $cursor, $slot_end, $bookings_by_staff[ $sid ] ?? array(), $ctx['pad_before'], $ctx['pad_after'], $ctx['service_id'] ) &&
                    '' === self::staff_stage_reason( $ctx['service_id'], $sid, $cursor, $slot_end, $ctx['location_id'] ) &&
                    ( null === $ctx['resource_plan'] || YATOON_Resources::plan_allows( $ctx['resource_plan'], $cursor, $slot_end ) )
                ) { $free = true; break; }
            }
            if ( ! $free ) { continue; }
            $slots[]  = array( 'time' => $cursor->format( 'H:i' ), 'display' => $cursor->format( ( class_exists( 'YATOON_Customer_Language' ) ? YATOON_Customer_Language::slot_time_format() : 'g:i A' ) ), 'start_at' => $cursor->format( 'c' ) );
            $taken[]  = $ts;
            ++$added;
        }
        usort( $slots, static function ( $a, $b ) { return strtotime( $a['start_at'] ) <=> strtotime( $b['start_at'] ); } );
        return $slots;
    }

    /**
     * Split business hours + breaks into continuous open segments
     */
    private static function build_segments( $day, $date, $tz ) {
        if ( ! empty( $day['segments'] ) && is_array( $day['segments'] ) ) {
            $segments = array();
            foreach ( $day['segments'] as $segment ) {
                if ( empty( $segment['start'] ) || empty( $segment['end'] ) ) {
                    continue;
                }
                $segment_start = new DateTime( $date . ' ' . $segment['start'], $tz );
                $segment_end   = new DateTime( $date . ' ' . $segment['end'], $tz );
                if ( $segment_end > $segment_start ) {
                    $segments[] = array( 'start' => $segment_start, 'end' => $segment_end );
                }
            }
            if ( $segments ) {
                return $segments;
            }
        }
        $open  = new DateTime($date . ' ' . $day['start'], $tz);
        $close = new DateTime($date . ' ' . $day['end'],   $tz);

        if (!empty($day['break_start']) && !empty($day['break_end'])) {
            $bstart = new DateTime($date . ' ' . $day['break_start'], $tz);
            $bend   = new DateTime($date . ' ' . $day['break_end'],   $tz);
            if ($bstart > $open && $bend < $close) {
                return array(
                    array('start' => $open,  'end' => $bstart),
                    array('start' => $bend,  'end' => $close),
                );
            }
        }
        return array(array('start' => $open, 'end' => $close));
    }

    /**
     * Query booked time slots for a day
     */
    private static function get_booked_slots( $date, $staff_id = null, $local_tz = null ) {
        global $wpdb;

        // 4.7.0: two changes here.
        //
        // 1. Each row now carries its own service's buffers, so has_conflict()
        //    can treat an appointment as occupying its time PLUS the prep or
        //    cleanup minutes the salon configured for it.
        // 2. The filter moved from DATE(start_time) = %s to an overlap window.
        //    The old form could not use the (staff_id, start_time, status)
        //    index, and it missed both an appointment that began the previous
        //    evening and a buffer reaching across midnight. Every caller does
        //    exact interval maths, so the wider set changes no answer.
        $tz   = $local_tz instanceof DateTimeZone ? $local_tz : yatoon_timezone();
        $from = ( new DateTime( $date . ' 00:00:00', $tz ) )->modify( '-1 day' )->format( 'Y-m-d H:i:s' );
        $to   = ( new DateTime( $date . ' 23:59:59', $tz ) )->modify( '+1 day' )->format( 'Y-m-d H:i:s' );

        $pad_select = self::occupied_padding_select();

        $sql  = "SELECT b.id, b.service_id, b.start_time, b.end_time, b.booking_timezone, {$pad_select}
                 FROM {$wpdb->prefix}yatoon_bookings b
                 LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = b.service_id
                 WHERE b.start_time < %s AND b.end_time > %s
                   AND b.status NOT IN ('cancelled','cancelled_by_customer','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','DECLINED','no_show')"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table uses $wpdb->prefix directly; column list is one of two literals.
        $args = array( $to, $from );

        if ($staff_id) {
            $sql   .= ' AND b.staff_id = %d';
            $args[] = $staff_id;
        }

        $rows = yatoon_db_get_results($wpdb->prepare($sql, ...$args)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- dynamic WHERE clause, table uses $wpdb->prefixctQuery
        $rows = is_array($rows) ? $rows : array();

        if (class_exists('YATOON_Service_Stages')) { $rows=YATOON_Service_Stages::expand($rows,$tz); }
        // 4.4.3: fold in busy time from the staff member's own external
        // calendar.
        //
        // Every conflict check in the plugin funnels through this method --
        // has_conflict(), get_available_slots_for_date() and the multi-service
        // checker in class-yatoon-ajax.php all call it. Returning external
        // busy periods as ordinary {start_time, end_time} rows therefore
        // blocks them everywhere at once, with no changes to any caller.
        //
        // Only meaningful for a specific staff member: "is anyone free?" has
        // no external calendar to consult.
        if ($staff_id) {
            foreach (self::get_external_busy_slots($date, $staff_id, $tz) as $busy) {
                $rows[] = $busy;
            }
        }

        if ( $staff_id && class_exists( 'YATOON_Checkout_Recovery' ) ) { $rows = array_merge( $rows, YATOON_Checkout_Recovery::staff_holds( $staff_id ) ); }
        return $rows;
    }

    /**
     * Does [$start, $end) collide with the staff member's external calendar?
     *
     * get_booked_slots() covers everything that goes through the slot-list
     * path, but the final gate before INSERT in class-yatoon-ajax.php runs its
     * own raw overlap query for speed. Without this, an external conflict
     * would grey the slot out in the picker yet still be accepted on submit --
     * which is exactly the sort of "filtered but not enforced" gap that let
     * double bookings through before 4.4.3.
     *
     * @since 4.4.3
     * @param int      $staff_id
     * @param DateTime $start
     * @param DateTime $end
     * @return bool
     */
    public static function has_external_busy_conflict( $staff_id, $start, $end, $exclude_walkin_id = 0 ) {
        $staff_id = (int) $staff_id;
        if ( $staff_id <= 0 ) {
            return false;
        }

        // A booking can straddle midnight, so check both local days.
        $dates = array_unique( array( $start->format( 'Y-m-d' ), $end->format( 'Y-m-d' ) ) );

        foreach ( $dates as $date ) {
            foreach ( self::get_external_busy_slots( $date, $staff_id, $start->getTimezone() ) as $busy ) {
                if ( $exclude_walkin_id && 'walkin' === ( $busy->external ?? '' )
                    && $exclude_walkin_id === (int) ( $busy->walkin_hold_id ?? 0 ) ) {
                    continue;
                }
                try {
                    $busy_start = new DateTime( $busy->start_time, $start->getTimezone() );
                    $busy_end   = new DateTime( $busy->end_time, $start->getTimezone() );
                } catch ( Exception $e ) {
                    continue;
                }
                if ( $start < $busy_end && $end > $busy_start ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Busy periods for a staff member sourced from outside the database.
     *
     * Currently Google Calendar; the filter lets other calendar providers (or
     * a site's own logic) contribute without touching the availability engine.
     *
     * @since 4.4.3
     * @param string $date     Y-m-d, site local time.
     * @param int    $staff_id
     * @return array<int, object> Rows shaped like booking rows.
     */
    private static function get_external_busy_slots( $date, $staff_id, $timezone = null ) {
        // 4.7.0: memoized for the request, for the same reason as time off.
        $timezone = $timezone instanceof DateTimeZone ? $timezone : yatoon_timezone();
        $memo_key = get_current_blog_id() . '|' . $date . '|' . (int) $staff_id . '|' . $timezone->getName();
        if ( isset( self::$external_busy_memo[ $memo_key ] ) ) {
            return self::$external_busy_memo[ $memo_key ];
        }
        $slots = array();

        if ( class_exists( 'YATOON_Google_Calendar' ) && YATOON_Google_Calendar::is_two_way_enabled() ) {
            foreach ( YATOON_Google_Calendar::get_busy_windows( $staff_id, $date, $timezone ) as $window ) {
                $slots[] = (object) array(
                    'start_time' => $window['start']->format( 'Y-m-d H:i:s' ),
                    'end_time'   => $window['end']->format( 'Y-m-d H:i:s' ),
                    'external'   => 'google',
                );
            }
        }

        /**
         * Contribute additional external busy windows.
         *
         * @since 4.4.3
         * @param array  $slots    Rows with start_time/end_time in site local time.
         * @param string $date     Y-m-d.
         * @param int    $staff_id
         */
        self::$external_busy_memo[ $memo_key ] = (array) apply_filters( 'yatoon_external_busy_slots', $slots, $date, $staff_id, $timezone );
        return self::$external_busy_memo[ $memo_key ];
    }

    /** A writer may have waited behind a walk-in assignment. Read its committed state. */
    public static function clear_external_busy_cache() {
        self::$external_busy_memo = array();
        if ( class_exists( 'YATOON_Walkins' ) ) {
            YATOON_Walkins::clear_busy_cache();
        }
    }

    /**
     * Public wrapper for get_booked_slots — used by the multi-service booking
     * conflict checker in class-yatoon-ajax.php.
     */
    public static function get_booked_slots_public( $date, $staff_id = null, $local_tz = null ) {
        return self::get_booked_slots( $date, $staff_id, $local_tz );
    }

    /**
     * Check whether [slot_start, slot_end) conflicts with existing bookings.
     *
     * 4.7.0: both sides are widened by their configured buffers before the
     * overlap test. The candidate reserves its own prep and cleanup minutes,
     * and each existing appointment reserves the ones its own service asked
     * for, so a service needing 15 minutes of cleanup can no longer be
     * followed immediately by the next customer.
     *
     * @param DateTime               $slot_start
     * @param DateTime               $slot_end
     * @param array<int,object>      $booked      Rows from get_booked_slots().
     * @param int                    $pad_before  Candidate's own buffer, minutes.
     * @param int                    $pad_after   Candidate's own buffer, minutes.
     * @return bool
     */
    public static function has_conflict( $slot_start, $slot_end, $booked, $pad_before = 0, $pad_after = 0, $service_id = 0, $exclude_id = 0 ) {
        $local_tz = $slot_start->getTimezone();
        $ts_start = $slot_start->getTimestamp() - ( max( 0, (int) $pad_before ) * 60 );
        $ts_end   = $slot_end->getTimestamp() + ( max( 0, (int) $pad_after ) * 60 );

        $windows=class_exists('YATOON_Service_Stages') ? YATOON_Service_Stages::candidate($service_id,$slot_start,$slot_end,$pad_before,$pad_after,$exclude_id) : array(array($ts_start,$ts_end));
        foreach ($booked as $b) {
            $booking_tz = $local_tz;
            if ( ! empty( $b->booking_timezone ) ) {
                try {
                    $booking_tz = new DateTimeZone( (string) $b->booking_timezone );
                } catch ( Exception $exception ) {
                    $booking_tz = $local_tz;
                }
            }
            $bs = ( new DateTime( $b->start_time, $booking_tz ) )->getTimestamp()
                - ( isset( $b->pad_before ) ? max( 0, (int) $b->pad_before ) * 60 : 0 );
            $be = ( new DateTime( $b->end_time, $booking_tz ) )->getTimestamp()
                + ( isset( $b->pad_after ) ? max( 0, (int) $b->pad_after ) * 60 : 0 );
            // Overlap: slot_start < booking_end && slot_end > booking_start
            if (YATOON_Service_Stages::overlap($windows,array(array($bs,$be)))) { return true;
            }
        }
        return false;
    }

    /**
     * Check whether a specific time falls within business hours (used when creating bookings)
     */
    public static function is_valid_slot( $start_at, $service_id, $staff_id = 0, $exclude_booking_id = null, $local_tz = null, $duration_override = null, $location_id = 0 ) {
        $tz = $local_tz instanceof DateTimeZone ? $local_tz : yatoon_timezone( absint( $location_id ) ?: null );
        $dt = self::parse_strict_local_datetime( $start_at, $tz );
        if ( ! $dt ) {
            return false;
        }
        $date  = $dt->format( 'Y-m-d' );
        $rules = self::get_service_scheduling_rules( $service_id );
        $end   = clone $dt;
        $end->setTimestamp( $dt->getTimestamp() + ( max( 1, absint( $duration_override ?: $rules['duration'] ) ) * 60 ) );
        if ( ! self::staff_can_perform_service( $service_id, $staff_id, $dt, $end, $location_id ) ) {
            return false;
        }

        // When rescheduling, check the expanded slot list that excludes the current booking
        if ( $exclude_booking_id ) {
            $slots = self::get_available_slots_for_date( $date, $service_id, $staff_id, $exclude_booking_id, $tz, $duration_override, $location_id );
            foreach ( $slots as $s ) {
                // $s['datetime'] is 'Y-m-d H:i:s' in local TZ
                if ( (string) ( $s['datetime'] ?? '' ) === $dt->format( 'Y-m-d H:i:s' ) ) {
                    return true;
                }
            }
            return false;
        }

        // Validation receives actual occupied minutes, whereas the generator
        // receives catalog minutes and applies the employee adjustment itself.
        $catalog_override = $duration_override;
        if ( null !== $duration_override && $staff_id ) {
            $base = max( 1, (int) $rules['duration'] );
            $catalog_override = max( 1, (int) $duration_override - ( self::get_staff_service_duration( $service_id, $staff_id, $base ) - $base ) );
        }
        $slots = self::generate_slots( $date, $service_id, $staff_id, $catalog_override, $location_id );
        foreach ($slots as $s) {
            if (($s['start_at'] ?? '') === $dt->format( 'c' )) { return true;
            }
        }
        return false;
    }

    /**
     * Return open/closed status for each day of a week (used to disable closed days in calendar)
     */
    public static function get_week_status( $start_date ) {
        $hours  = self::get_hours();
        $status = array();
        $local_tz = yatoon_timezone();
        $start_dt = new DateTimeImmutable($start_date . ' 12:00:00', $local_tz);
        for ($i = 0; $i < 7; $i++) {
            $day = $start_dt->modify("+$i days");
            $d   = $day->format('Y-m-d');
            $key = strtolower($day->format('D'));
            $special = self::get_special_hours();
            $status[ $d ] = ! self::is_closed_date( $d ) && ( isset( $special[ $d ] ) || !empty($hours[ $key ]['open']) );
        }
        return $status;
    }

    /**
     * True when yatoon_services carries the per-service scheduling columns.
     *
     * The columns arrive through migration, so a site caught mid-upgrade must
     * not fatal with "Unknown column". Probed once per request.
     *
     * @since 4.7.0
     * @return bool
     */
    private static function schema_has_service_scheduling_columns() {
        static $has = array();
        $site_id = get_current_blog_id();
        if ( isset( $has[ $site_id ] ) ) {
            return $has[ $site_id ];
        }
        global $wpdb;
        $found = yatoon_db_get_col( $wpdb->prepare(
            "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_services LIKE %s",
            'buffer_before_min'
        ) );
        $has[ $site_id ] = ! empty( $found );
        return $has[ $site_id ];
    }

    /** Whether processing and cleaning/disinfection padding is available. */
    private static function schema_has_extended_service_scheduling_columns() {
        static $has = array();
        $site_id = get_current_blog_id();
        if ( isset( $has[ $site_id ] ) ) return $has[ $site_id ];
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_services';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $processing = yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'processing_time_min' ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $cleanup = yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'cleanup_time_min' ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $has[ $site_id ] = ! empty( $processing ) && ! empty( $cleanup );
        return $has[ $site_id ];
    }

    /** SQL fragment that gives every existing appointment its full occupied padding. */
    private static function occupied_padding_select() {
        if ( self::schema_has_extended_service_scheduling_columns() ) {
            return 's.buffer_before_min AS pad_before, (COALESCE(s.buffer_after_min,0) + COALESCE(s.processing_time_min,0) + COALESCE(s.cleanup_time_min,0)) AS pad_after';
        }
        return self::schema_has_service_scheduling_columns()
            ? 's.buffer_before_min AS pad_before, s.buffer_after_min AS pad_after'
            : '0 AS pad_before, 0 AS pad_after';
    }

    /**
     * Per-service scheduling rules: duration plus the buffers and lead time.
     *
     * 4.7.0: buffer_before_min, buffer_after_min and min_lead_time_min were
     * editable in Services, saved, exported and exposed over REST since 4.2,
     * but nothing in the availability engine or the booking validator ever
     * read them. A salon that set "15 minutes after" for cleanup still got
     * back-to-back slots offered, with the setting screen reporting success.
     * This is the single place those three columns are now read from.
     *
     * @since 4.7.0
     * @param int $service_id
     * @return array{duration:int,buffer_before:int,buffer_after:int,lead_minutes:int}
     */
    public static function get_service_scheduling_rules( $service_id ) {
        global $wpdb;
        static $cache = array();

        $service_id = absint( $service_id );
        $cache_key = get_current_blog_id() . ':' . $service_id;
        if ( isset( $cache[ $cache_key ] ) ) {
            return $cache[ $cache_key ];
        }

        $rules = array( 'duration' => 0, 'buffer_before' => 0, 'buffer_after' => 0, 'processing_time' => 0, 'cleanup_time' => 0, 'lead_minutes' => 0 );
        if ( $service_id ) {
            $columns = self::schema_has_extended_service_scheduling_columns()
                ? 'duration_minutes, buffer_before_min, buffer_after_min, processing_time_min, cleanup_time_min, min_lead_time_min'
                : ( self::schema_has_service_scheduling_columns()
                    ? 'duration_minutes, buffer_before_min, buffer_after_min, min_lead_time_min'
                    : 'duration_minutes' );
            $row = yatoon_db_get_row( $wpdb->prepare(
                "SELECT {$columns} FROM {$wpdb->prefix}yatoon_services WHERE id = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column list is one of two literals chosen above.
                $service_id
            ) );
            if ( $row ) {
                $rules['duration']      = max( 0, (int) $row->duration_minutes );
                $rules['buffer_before'] = isset( $row->buffer_before_min ) ? max( 0, (int) $row->buffer_before_min ) : 0;
                $rules['processing_time'] = isset( $row->processing_time_min ) ? max( 0, (int) $row->processing_time_min ) : 0;
                $rules['cleanup_time'] = isset( $row->cleanup_time_min ) ? max( 0, (int) $row->cleanup_time_min ) : 0;
                $rules['buffer_after']  = ( isset( $row->buffer_after_min ) ? max( 0, (int) $row->buffer_after_min ) : 0 ) + $rules['processing_time'] + $rules['cleanup_time'];
                $rules['lead_minutes']  = isset( $row->min_lead_time_min ) ? max( 0, (int) $row->min_lead_time_min ) : 0;
            }
        }

        /**
         * Adjust the scheduling rules read for one service.
         *
         * @since 4.7.0
         * @param array $rules      duration / buffer_before / buffer_after / lead_minutes, all minutes.
         * @param int   $service_id
         */
        if (class_exists('YATOON_Service_Stages') && YATOON_Service_Stages::config($service_id)) { $rules['buffer_after']=max(0,$rules['buffer_after']-$rules['processing_time']); }
        $rules = (array) apply_filters( 'yatoon_service_scheduling_rules', $rules, $service_id );
        $cache[ $cache_key ] = $rules;
        return $rules;
    }

    /** Catalog minutes, before employee adjustments; options must belong to this service. */
    public static function service_catalog_duration( $service_id, $option_ids = array() ) {
        global $wpdb;
        static $cache = array();
        $ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $option_ids ) ) ) );
        sort( $ids );
        $key = get_current_blog_id() . ':' . absint( $service_id ) . ':' . implode( ',', $ids );
        if ( array_key_exists( $key, $cache ) ) { return $cache[ $key ]; }
        $service = yatoon_db_get_row( $wpdb->prepare( "SELECT duration_minutes FROM {$wpdb->prefix}yatoon_services WHERE id=%d AND is_active=1", $service_id ) );
        if ( ! $service ) { return $cache[ $key ] = false; }
        $rows = array();
        if ( $ids ) {
            $ph = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $rows = yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d AND id IN ({$ph}) ORDER BY sort_order,id", ...array_merge( array( absint( $service_id ) ), $ids ) ) );
            if ( count( (array) $rows ) !== count( $ids ) ) { return $cache[ $key ] = false; }
        }
        $totals = yatoon_option_totals( 0, max( 1, (int) $service->duration_minutes ), $rows );
        return $cache[ $key ] = $totals['duration'];
    }

    /** Legal basic option choices for a waitlist request without exact options. */
    public static function waitlist_option_choices( $service_id, $selected = null ) {
        global $wpdb;
        $rows = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d ORDER BY sort_order,id", $service_id ) );
        $rows = yatoon_available_options( $rows );
        $config = yatoon_option_group_config( $service_id );
        if ( null !== $selected ) {
            return is_wp_error( yatoon_validate_option_selection( $rows, $selected, $config ) ) ? array() : array( array_map( 'absint', $selected ) );
        }
        $groups = array();
        foreach ( $rows as $row ) {
            $meta = yatoon_option_group_meta( $row, $config );
            $key = $meta['option_group_id'];
            if ( ! isset( $groups[ $key ] ) ) { $groups[ $key ] = array( 'required' => $meta['group_required'], 'ids' => array() ); }
            $groups[ $key ]['ids'][] = absint( $row->id );
        }
        $choices = array( array() );
        foreach ( $groups as $group ) {
            // Optional add-ons remain optional; never sum every variation.
            if ( ! $group['required'] ) { continue; }
            $next = array();
            foreach ( $choices as $choice ) {
                foreach ( $group['ids'] as $id ) { $next[] = array_merge( $choice, array( $id ) ); }
            }
            $choices = array_slice( $next, 0, 256 );
        }
        $choices = array_values( array_filter( $choices, static function ( $choice ) use ( $rows, $config ) {
            return ! is_wp_error( yatoon_validate_option_selection( $rows, $choice, $config ) );
        } ) );
        usort( $choices, static function ( $a, $b ) use ( $service_id ) { return self::service_catalog_duration( $service_id, $a ) <=> self::service_catalog_duration( $service_id, $b ); } );
        return $choices;
    }

    /** One canonical assignment/timeline for availability, waitlist and local creation. */
    public static function plan_local_visit( $start_at, array $services, $location_id = 0, array $busy_windows = array(), &$diagnostics = array(), $customer_email = '' ) {
        global $wpdb;
        static $eligible_cache = array();
        static $window_cache = array();
        static $resource_cache = array();
        static $booked_cache = array();
        $site_id = get_current_blog_id();
        static $rank_rows_cache = array();
        static $ranked_candidates_cache = array();
        $tz = yatoon_timezone( absint( $location_id ) ?: null );
        $start = self::parse_booking_start( $start_at, $tz );
        if ( ! $start || ! $services || count( $services ) > 40 ) { return false; }
        $segments = array();
        foreach ( $services as $idx => $row ) {
            $sid = absint( $row['service_id'] ?? 0 );
            $opts = array_values( array_filter( array_map( 'absint', (array) ( $row['option_ids'] ?? array() ) ) ) );
            $choices = isset( $row['option_choices'] ) ? (array) $row['option_choices'] : array( $opts );
            $resolved_choices = array();
            foreach ( $choices as $choice ) {
                $catalog = self::service_catalog_duration( $sid, $choice );
                if ( false !== $catalog ) { $resolved_choices[] = array( 'ids' => $choice, 'duration' => $catalog ); }
            }
            if ( ! $resolved_choices ) { $diagnostics['invalid_service_options'] = 1; return false; }
            $selected = absint( $row['staff_id'] ?? 0 );
            $preference = YATOON_Gender_Preference::row( $row );
            $cache_key = $site_id . ':' . $sid . ':' . $selected . ':' . absint( $location_id ) . ':' . (string) $preference;
            if ( ! isset( $eligible_cache[ $cache_key ] ) ) {
                $candidates = $selected ? array( $selected ) : array_map( 'absint', (array) yatoon_db_get_col( "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order,name" ) );
                $eligible_cache[ $cache_key ] = array_values( array_filter( $candidates, static function ( $staff ) use ( $sid, $location_id, $preference ) {
                    return self::staff_can_perform_service( $sid, $staff, null, null, $location_id ) && YATOON_Gender_Preference::matches( $staff, $preference );
                } ) );
            }
            if ( ! $eligible_cache[ $cache_key ] ) { $diagnostics['staff_service_location'] = 1; return false; }
            $segment_start = ! empty( $row['start_at'] ) ? self::parse_booking_start( $row['start_at'], $tz ) : clone $start;
            if ( ! $segment_start ) { return false; }
            $ordered_candidates = $eligible_cache[ $cache_key ];
            $segments[] = array( 'index' => $idx, 'service_id' => $sid, 'choices' => $resolved_choices, 'guest' => (string) ( $row['guest_label'] ?? 'Me' ), 'base' => $segment_start, 'candidates' => $ordered_candidates );
        }
        $nodes = 0;
        $try = function ( $pos, $assigned, $guest_offsets ) use ( &$try, &$nodes, $segments, $tz, $location_id, $busy_windows, &$diagnostics, &$window_cache, &$resource_cache, &$booked_cache, $site_id ) {
            if ( $pos >= count( $segments ) ) { return $assigned; }
            if ( ++$nodes > 5000 ) { $diagnostics['assignment_limit'] = 1; return false; }
            $seg = $segments[ $pos ];
            foreach ( $seg['choices'] as $choice ) {
            foreach ( $seg['candidates'] as $candidate ) {
                $minutes = self::get_staff_service_duration( $seg['service_id'], $candidate, $choice['duration'], $choice['ids'] );
                $offset = $guest_offsets[ $seg['guest'] ] ?? 0;
                $from = ( clone $seg['base'] )->modify( '+' . $offset . ' minutes' );
                $to = ( clone $from )->modify( '+' . $minutes . ' minutes' );
                $rules = self::get_service_scheduling_rules( $seg['service_id'] );
                $key = implode( ':', array( $site_id, $seg['service_id'], $candidate, $location_id, $from->getTimestamp(), $to->getTimestamp() ) );
                if ( ! array_key_exists( $key, $window_cache ) ) {
                    $booked_key = $site_id . ':' . $candidate . ':' . $from->format( 'Y-m-d' ) . ':' . $tz->getName();
                    if ( ! isset( $booked_cache[ $booked_key ] ) ) { $booked_cache[ $booked_key ] = self::get_booked_slots( $from->format( 'Y-m-d' ), $candidate, $tz ); }
                    $reason = '';
                    $day = self::get_day_hours( $from->format( 'Y-m-d' ), $tz );
                    if ( ! self::window_fits_day_hours( $day, $from, $to ) ) { $reason = 'business_hours'; }
                    elseif ( self::violates_booking_cutoff( $from, $seg['service_id'], $tz ) || self::violates_booking_horizon( $from, $tz ) ) { $reason = 'booking_notice_window'; }
                    elseif ( self::has_conflict( $from, $to, $booked_cache[ $booked_key ], $rules['buffer_before'], $rules['buffer_after'], $seg['service_id'] ) ) { $reason = 'booked_or_buffered'; }
                    else { $reason=self::staff_stage_reason($seg['service_id'],$candidate,$from,$to,$location_id); }
                    $window_cache[ $key ] = $reason;
                }
                if ( $window_cache[ $key ] ) { $diagnostics[ $window_cache[ $key ] ] = ( $diagnostics[ $window_cache[ $key ] ] ?? 0 ) + 1; continue; }
                $staff_windows=YATOON_Service_Stages::candidate($seg['service_id'],$from,$to,$rules['buffer_before'],$rules['buffer_after']);
                $conflict = false;
                foreach ( $assigned as $previous ) {
                    if ($previous['guest_label']===$seg['guest'] && $from >= $previous['end']) { continue; }
                    if ( $previous['staff_id'] === $candidate && YATOON_Service_Stages::overlap($staff_windows,$previous['staff_windows']) ) { $conflict = true; break; }
                }
                foreach ( $busy_windows[ $candidate ] ?? array() as $busy ) {
                    if ( YATOON_Service_Stages::overlap($staff_windows,array(array($busy['startTs'],$busy['endTs']))) ) { $conflict = true; break; }
                }
                if ( $conflict ) { $diagnostics['cart_staff_overlap'] = ( $diagnostics['cart_staff_overlap'] ?? 0 ) + 1; continue; }
                $resource_key = $site_id . ':' . $seg['service_id'] . ':' . $location_id . ':' . $from->format( 'Y-m-d' );
                if ( ! array_key_exists( $resource_key, $resource_cache ) ) {
                    $resource_cache[ $resource_key ] = class_exists( 'YATOON_Resources' ) ? YATOON_Resources::day_planner( $seg['service_id'], ( clone $from )->modify( '-1 day' ), ( clone $to )->modify( '+1 day' ), 0, $location_id ) : null;
                }
                $resource_plan = $resource_cache[ $resource_key ];
                if ( $resource_plan ) {
                    foreach ( $assigned as $previous ) {
                        foreach ( $previous['resources']['resources'] ?? array() as $previous_resource ) {
                            foreach ( $resource_plan['resources'] as &$resource ) {
                                if ( $resource['id'] === $previous_resource['id'] ) {
                                    $resource['usage'][] = array( 'start' => $previous['start']->getTimestamp(), 'end' => $previous['end']->getTimestamp() + (int)($previous['resources']['cleanup_minutes'] ?? 0)*60, 'qty' => $previous_resource['needed'], 'location_id' => absint( $location_id ) );
                                }
                            }
                            unset( $resource );
                        }
                    }
                    if ( ! YATOON_Resources::plan_allows( $resource_plan, $from, $to ) ) { $diagnostics['resource_capacity'] = ( $diagnostics['resource_capacity'] ?? 0 ) + 1; continue; }
                }
                $next = $assigned;
                $next[ $seg['index'] ] = array( 'staff_windows'=>$staff_windows, 'staff_id' => $candidate, 'service_id' => $seg['service_id'], 'duration' => $minutes, 'option_ids' => $choice['ids'], 'offset' => $offset, 'guest_label' => $seg['guest'], 'start' => $from, 'end' => $to, 'resources' => $resource_cache[ $resource_key ] );
                $offsets = $guest_offsets;
                $offsets[ $seg['guest'] ] = $offset + $minutes;
                $result = $try( $pos + 1, $next, $offsets );
                if ( false !== $result ) { return $result; }
            }
            }
            return false;
        };
        return $try( 0, array(), array() );
    }


    /** Employee-only checks respect unattended waiting; resources use the full visit. */
    public static function staff_stage_reason($service_id,$staff_id,$start,$end,$location_id=0,$exclude_id=0) {
        if (absint($exclude_id)) {
            global $wpdb;
            $original=yatoon_db_get_row($wpdb->prepare("SELECT gender_preference FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d",absint($exclude_id)));
            if ($original && !YATOON_Gender_Preference::matches($staff_id,YATOON_Gender_Preference::row($original))) { return 'gender_preference'; }
        }
        $windows=YATOON_Service_Stages::candidate($service_id,$start,$end,0,0,$exclude_id);
        foreach($windows as $window) {
            $from=(new DateTime('@'.$window[0]))->setTimezone($start->getTimezone());
            $to=(new DateTime('@'.$window[1]))->setTimezone($start->getTimezone());
            if(!self::staff_can_perform_service($service_id,$staff_id,$from,$to,$location_id)) return 'staff_schedule_location';
            if(self::has_staff_time_off_conflict($staff_id,$from,$to,$start->getTimezone())) return 'staff_time_off';
            if(self::has_external_busy_conflict($staff_id,$from,$to) || (class_exists('YATOON_Microsoft_Graph') && YATOON_Microsoft_Graph::is_busy($from,$to,$staff_id))) return 'external_calendar';
            if(class_exists('YATOON_Group_Appointments') && YATOON_Group_Appointments::staff_has_session_conflict($staff_id,$from,$to)) return 'group_session';
        }
        return '';
    }

    /**
     * Resolve the occupied time for a service and employee. The override
     * replaces the base duration while preserving variation and add-on time.
     * Any staff uses the longest eligible duration to avoid overbooking.
     */
    public static function get_staff_service_duration( $service_id, $staff_id = 0, $requested_duration = null, $option_ids = array() ) {
        global $wpdb;
        static $cache = array();
        static $duration_column_exists = array();
        $site_id = get_current_blog_id();

        $service_id = absint( $service_id );
        $staff_id   = absint( $staff_id );
        $rules      = self::get_service_scheduling_rules( $service_id );
        $base       = max( 1, (int) ( $rules['duration'] ?: 60 ) );
        $requested  = null === $requested_duration || (int) $requested_duration < 1 ? $base : max( 1, (int) $requested_duration );
        $option_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $option_ids ) ) ) );
        sort( $option_ids, SORT_NUMERIC );
        $cache_key  = $site_id . ':' . $service_id . ':' . $staff_id . ':' . $requested . ':' . implode( ',', $option_ids );
        if ( isset( $cache[ $cache_key ] ) ) {
            return $cache[ $cache_key ];
        }

        // "Any available" must reserve enough time for whichever eligible
        // employee receives the booking, including the selected variation.
        if ( ! $staff_id && $option_ids ) {
            $staff_ids = yatoon_db_get_col( $wpdb->prepare(
                "SELECT staff_id FROM `{$wpdb->prefix}yatoon_staff_services` WHERE service_id = %d",
                $service_id
            ) );
            if ( ! $staff_ids ) {
                $staff_ids = yatoon_db_get_col( "SELECT id FROM `{$wpdb->prefix}yatoon_staff` WHERE is_active = 1 AND is_bookable = 1" );
            }
            $longest = 0;
            foreach ( (array) $staff_ids as $eligible_staff_id ) {
                $longest = max( $longest, self::get_staff_service_duration( $service_id, absint( $eligible_staff_id ), $requested, $option_ids ) );
            }
            $cache[ $cache_key ] = $longest ?: $requested;
            return $cache[ $cache_key ];
        }

        $effective_base = $base;
        $option_overrides = array();
        $table = $wpdb->prefix . 'yatoon_staff_services';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ( ! isset( $duration_column_exists[ $site_id ] ) ) {
            $duration_column_exists[ $site_id ] = (bool) yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'duration_minutes' ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }
        if ( $service_id && $duration_column_exists[ $site_id ] ) {
            if ( $staff_id ) {
                $assignment = yatoon_db_get_row( $wpdb->prepare(
                    "SELECT duration_minutes, option_duration_overrides FROM `{$table}` WHERE staff_id = %d AND service_id = %d LIMIT 1",
                    $staff_id,
                    $service_id
                ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if ( $assignment && null !== $assignment->duration_minutes && (int) $assignment->duration_minutes > 0 ) {
                    $effective_base = (int) $assignment->duration_minutes;
                }
                if ( $assignment ) {
                    $decoded = json_decode( (string) $assignment->option_duration_overrides, true );
                    $option_overrides = is_array( $decoded ) ? $decoded : array();
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                }
            } else {
                $longest = yatoon_db_get_var( $wpdb->prepare(
                    "SELECT MAX(COALESCE(NULLIF(duration_minutes, 0), %d)) FROM `{$table}` WHERE service_id = %d",
                    $base,
                    $service_id
                ) );
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if ( null !== $longest && (int) $longest > 0 ) {
                    $effective_base = (int) $longest;
                }
            }
        }

        $duration = max( 1, $requested + $effective_base - $base );
        if ( $staff_id && $option_ids && $option_overrides ) {
            $placeholders = implode( ',', array_fill( 0, count( $option_ids ), '%d' ) );
            $query_args = array_merge( array( $service_id ), $option_ids );
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $option_rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT id, duration_minutes, group_name FROM `{$wpdb->prefix}yatoon_service_options` WHERE service_id = %d AND id IN ({$placeholders})",
                ...$query_args
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $has_main_specific = false;
            $specific_delta = 0;
            foreach ( (array) $option_rows as $option_row ) {
                $key = (string) absint( $option_row->id );
                if ( ! isset( $option_overrides[ $key ] ) || absint( $option_overrides[ $key ] ) < 1 ) {
                    continue;
                }
                $is_addon = 'add-on' === strtolower( trim( (string) $option_row->group_name ) );
                $specific_delta += absint( $option_overrides[ $key ] ) - absint( $option_row->duration_minutes );
                if ( ! $is_addon ) {
                    $has_main_specific = true;
                }
            }
            if ( $has_main_specific ) {
                // A specific main-choice value is absolute and therefore wins
                // over the broader parent-service fallback.
                $duration -= ( $effective_base - $base );
            }
            $duration = max( 1, $duration + $specific_delta );
        }
        $duration = max( 1, (int) apply_filters( 'yatoon_staff_service_duration', $duration, $service_id, $staff_id, $requested, $base, $option_ids ) );
        $cache[ $cache_key ] = $duration;
        return $duration;
    }

    /**
     * The earliest moment a NEW booking may start.
     *
     * 4.7.0: this used to read yatoon_manage_min_hours_before, which is the
     * "how late may a customer still change or cancel" cutoff -- a different
     * policy that happens to be measured in the same unit. The Setup Wizard's
     * own "Minimum advance notice (hours)" field wrote yatoon_min_advance_hours
     * and nothing ever read it, so that control did nothing at all. The two are
     * now separate: this one governs booking, manage_min_hours_before keeps
     * governing changes to an existing booking. yatoon_seed_min_advance_hours()
     * copies the old value forward so existing sites behave as before.
     *
     * @since 4.7.0
     * @param DateTimeZone $local_tz
     * @param int          $service_lead_minutes Per-service minimum, in minutes.
     * @return DateTime
     */
    public static function get_booking_cutoff( DateTimeZone $local_tz, $service_lead_minutes = 0 ) {
        $global_minutes  = max( 0, (int) get_option( 'yatoon_min_advance_hours', get_option( 'yatoon_manage_min_hours_before', 2 ) ) ) * 60;
        $service_minutes = max( 0, (int) $service_lead_minutes );
        $lead            = max( $global_minutes, $service_minutes );

        /**
         * Adjust the minimum advance notice, in minutes, for a new booking.
         *
         * @since 4.7.0
         * @param int $lead                 Effective lead time in minutes.
         * @param int $service_lead_minutes Per-service value that fed into it.
         */
        $lead = max( 0, (int) apply_filters( 'yatoon_booking_lead_minutes', $lead, $service_minutes ) );

        $cutoff = new DateTime( 'now', $local_tz );
        if ( $lead > 0 ) {
            $cutoff->modify( '+' . $lead . ' minutes' );
        }
        return $cutoff;
    // phpcs:disable WordPress.WP.Capabilities.Unknown -- custom plugin capability (yatoon_*), always OR'd with current_user_can('manage_options') as a fallback; WPCS only recognizes WordPress core capabilities.
    }

    /**
     * Server-side gate: is this start time too soon (or already past)?
     *
     * 4.7.0: the slot list hid times inside the notice window, but nothing on
     * the write path checked it, so a direct POST or REST call could book a
     * time five minutes out -- or in the past. "Filtered but not enforced" is
     * the exact shape of gap that let double bookings through before 4.4.3.
     *
     * @since 4.7.0
     * @param DateTimeInterface $start
     * @param int               $service_id
     * @param DateTimeZone|null $local_tz
     * @return bool True when the booking must be refused.
     */
    public static function violates_booking_cutoff( DateTimeInterface $start, $service_id = 0, $local_tz = null ) {
        // A notice period is a rule for customers, not for the salon. Someone
        // who can manage bookings is entering a walk-in or taking a phone
        // call, and must be able to put it in the diary for ten minutes' time.
        if ( function_exists( 'current_user_can' )
            && ( current_user_can( 'yatoon_manage_bookings' ) || current_user_can( 'manage_options' ) ) ) {
            return false;
    // phpcs:enable WordPress.WP.Capabilities.Unknown
        }

        $tz     = $local_tz instanceof DateTimeZone ? $local_tz : yatoon_timezone();
        $rules  = self::get_service_scheduling_rules( $service_id );
        $cutoff = self::get_booking_cutoff( $tz, $rules['lead_minutes'] );

        /**
         * Allow or refuse a start time that falls inside the notice window.
         *
         * @since 4.7.0
         * @param bool              $violates
         * @param DateTimeInterface $start
         * @param int               $service_id
         */
        return (bool) apply_filters(
            'yatoon_violates_booking_cutoff',
            $start->getTimestamp() < $cutoff->getTimestamp(),
            $start,
            $service_id
        );
    // phpcs:disable WordPress.WP.Capabilities.Unknown -- custom plugin capability (yatoon_*), always OR'd with current_user_can('manage_options') as a fallback; WPCS only recognizes WordPress core capabilities.
    }

    /**
     * Server-side gate for the furthest date customers may book.
     *
     * The calendar UI is only a convenience; REST/AJAX callers must be held to
     * the same horizon or a crafted request can create appointments years out.
     * Staff entering bookings from wp-admin remain exempt, matching the minimum
     * notice rule above.
     *
     * @since 4.7.0
     * @param DateTimeInterface $start
     * @param DateTimeZone|null $local_tz
     * @return bool
     */
    public static function violates_booking_horizon( DateTimeInterface $start, $local_tz = null ) {
        if ( function_exists( 'current_user_can' )
            && ( current_user_can( 'yatoon_manage_bookings' ) || current_user_can( 'manage_options' ) ) ) {
            return false;
    // phpcs:enable WordPress.WP.Capabilities.Unknown
        }

        $tz       = $local_tz instanceof DateTimeZone ? $local_tz : yatoon_timezone();
        $max_days = max( 1, min( 730, (int) get_option( 'yatoon_max_advance_days', 90 ) ) );
        $last_day = new DateTime( 'today', $tz );
        $last_day->modify( '+' . $max_days . ' days' )->setTime( 23, 59, 59 );

        return (bool) apply_filters(
            'yatoon_violates_booking_horizon',
            $start->getTimestamp() > $last_day->getTimestamp(),
            $start,
            $max_days
        );
    }

    /**
     * Buffer-aware overlap check for one staff member.
     *
     * The candidate reserves its own service's buffers and every existing
     * appointment reserves its own, so the test is:
     *
     *   (cand_start - cand_before) < (row_end + row_after)
     *   AND (cand_end + cand_after) > (row_start - row_before)
     *
     * 4.7.0: the write paths in the booking creator ran a plain overlap query
     * that ignored buffers entirely, which meant the slot picker could hide a
     * time while the final gate before INSERT still accepted it.
     *
     * @since 4.7.0
     * @param int               $staff_id
     * @param int               $service_id         Service being booked.
     * @param DateTimeInterface $start
     * @param DateTimeInterface $end
     * @param int|int[]         $exclude_booking_id Booking(s) to ignore (reschedule).
     * @return int Conflicting booking id, or 0 when the window is free. Safe
     *             to use as a boolean; callers that log benefit from the id.
     */
    public static function staff_has_buffered_conflict( $staff_id, $service_id, DateTimeInterface $start, DateTimeInterface $end, $exclude_booking_id = 0, $stage_booking_id = 0 ) {
        global $wpdb;

        $staff_id = absint( $staff_id );
        if ( ! $staff_id ) {
            return false;
        }

        $rules      = self::get_service_scheduling_rules( $service_id );
        $pad_before = (int) $rules['buffer_before'] * 60;
        $pad_after  = (int) $rules['buffer_after'] * 60;

        $tz             = $start->getTimezone() ?: yatoon_timezone();
        $padded_start   = ( new DateTime( '@' . ( $start->getTimestamp() - $pad_before ) ) )->setTimezone( $tz );
        $padded_end     = ( new DateTime( '@' . ( $end->getTimestamp() + $pad_after ) ) )->setTimezone( $tz );
        // Bookings are stored as wall-clock values plus their timezone
        // snapshot. Widen the indexed pre-filter enough to cover the maximum
        // practical offset, then compare normalized instants in PHP.
        $coarse_from    = ( clone $padded_start )->modify( '-2 days' )->format( 'Y-m-d H:i:s' );
        $coarse_to      = ( clone $padded_end )->modify( '+2 days' )->format( 'Y-m-d H:i:s' );

        $exclude_ids = array_values( array_filter( array_map( 'absint', (array) $exclude_booking_id ) ) );
        $exclude_sql = $exclude_ids ? ' AND b.id NOT IN (' . implode( ',', array_fill( 0, count( $exclude_ids ), '%d' ) ) . ')' : '';

        $padding_select = self::occupied_padding_select();
        $prepare_args = array_merge( array( $staff_id, $coarse_to, $coarse_from ), $exclude_ids );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Internal table prefixes and one of two fixed scheduling clauses; excluded IDs are absint()-normalized and bound below.
        $rows = yatoon_db_get_results( $wpdb->prepare(
            "SELECT b.id, b.service_id, b.start_time, b.end_time, b.booking_timezone, {$padding_select} FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = b.service_id
             WHERE b.staff_id = %d
               AND b.status NOT IN ('cancelled','cancelled_by_customer','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','DECLINED','no_show')
               AND b.start_time < %s
               AND b.end_time   > %s
               {$exclude_sql}
             ORDER BY b.start_time ASC",
            ...$prepare_args
        ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- exclusion list is absint()ed; the exact clause is one of two literals.
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        $rows=YATOON_Service_Stages::expand((array)$rows,$tz);
        if(class_exists('YATOON_Checkout_Recovery')) {
            // A failed earlier save of this same appointment must not block its own retry.
            foreach(YATOON_Checkout_Recovery::staff_holds($staff_id) as $hold) { if(!empty($hold->booking_id) && in_array(absint($hold->booking_id),$exclude_ids,true)) { continue; } $rows[]=$hold; }
        }
        foreach($rows as $row) {
            if(self::has_conflict($start,$end,array($row),$rules['buffer_before'],$rules['buffer_after'],$service_id,$stage_booking_id ?: $exclude_booking_id)) return (int)($row->id ?? -1);
        }
        return 0;
    }

    /**
     * Get all available time slots for a given date, service, and staff.
     * Used by the customer reschedule panel.
     *
     * @param string     $date        'Y-m-d' in local timezone
     * @param int        $service_id
     * @param int        $staff_id
     * @param int|null   $exclude_booking_id  Booking to exclude from conflict check (the one being rescheduled)
     * @param DateTimeZone|null $local_tz Optional booking/location timezone snapshot.
     * @return array  Array of ['display' => '9:00 AM', 'datetime' => 'Y-m-d H:i:s' (local TZ)]
     */
    public static function get_available_slots_for_date( $date, $service_id, $staff_id, $exclude_booking_id = null, $local_tz = null, $duration_override = null, $location_id = 0, $stage_booking_id = 0 ) {
        global $wpdb;
        foreach ((array)($stage_booking_id ?: $exclude_booking_id) as $preference_booking_id) {
            $preference_booking=yatoon_db_get_row($wpdb->prepare("SELECT gender_preference FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d",absint($preference_booking_id)));
            if ($preference_booking && !YATOON_Gender_Preference::matches($staff_id,YATOON_Gender_Preference::row($preference_booking))) { return array(); }
        }

        $local_tz = $local_tz instanceof DateTimeZone ? $local_tz : yatoon_timezone( absint( $location_id ) ?: null );
        try {
            $requested_day = new DateTime( $date . ' 00:00:00', $local_tz );
        } catch ( Exception $exception ) {
            return array();
        }
        if ( self::violates_booking_horizon( $requested_day, $local_tz ) ) {
            return array();
        }
        $day_hours = self::get_day_hours( $date, $local_tz );
        if ( ! $day_hours ) {
            return array();
        }

        $availability_segments = self::build_segments( $day_hours, $date, $local_tz );

        $interval_min = intval( get_option( 'yatoon_slot_interval', 30 ) );
        if ( $interval_min < 5 ) { $interval_min = 30;
        }

        // Service duration plus its own buffers and lead time.
        $rules        = self::get_service_scheduling_rules( $service_id );
        $duration_min = null !== $duration_override ? max( 1, absint( $duration_override ) ) : self::get_staff_service_duration( $service_id, $staff_id, $rules['duration'] ?: 60 );
        $pad_before   = (int) $rules['buffer_before'];
        $pad_after    = (int) $rules['buffer_after'];

        $now = self::get_booking_cutoff( $local_tz, $rules['lead_minutes'] );

        // Local-mode bookings are stored as local datetime strings.
        $day_start_local = new DateTime( $date . ' 00:00:00', $local_tz );
        $day_end_local   = new DateTime( $date . ' 23:59:59', $local_tz );

        // Prefetch a day either side. Buffers push an occupied window past
        // midnight, and a long service can run into the next day, so a window
        // clipped to this calendar day would miss real conflicts. Over-fetching
        // is harmless: every comparison below is an exact interval test.
        $window_start = ( clone $day_start_local )->modify( '-1 day' );
        $window_end   = ( clone $day_end_local )->modify( '+1 day' );

        $exclude_ids = array_values( array_filter( array_map( 'absint', (array) $exclude_booking_id ) ) );
        $exclude_sql = $exclude_ids
            ? ' AND b.id NOT IN (' . implode( ',', $exclude_ids ) . ')'
            : '';
        $buffer_select = self::occupied_padding_select();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $existing = yatoon_db_get_results( $wpdb->prepare(
            "SELECT b.id, b.service_id, b.start_time, b.end_time, b.booking_timezone, {$buffer_select}
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = b.service_id
             WHERE b.staff_id = %d
               AND b.start_time < %s
               AND b.end_time   > %s
               AND b.status NOT IN ('cancelled','cancelled_by_customer','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','DECLINED')
               {$exclude_sql}",
            $staff_id,
            $window_end->format( 'Y-m-d H:i:s' ),
            $window_start->format( 'Y-m-d H:i:s' )
        ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- exclusion list is absint()ed above; column list is one of two literals.
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $existing=YATOON_Service_Stages::expand((array)$existing,$local_tz);
        if(class_exists('YATOON_Checkout_Recovery')) { $existing=array_merge($existing,YATOON_Checkout_Recovery::staff_holds($staff_id)); }
        // An existing appointment occupies its own time PLUS its own buffers.
        $busy = array();
        foreach ( $existing as $row ) {
            $booking_tz = $local_tz;
            if ( ! empty( $row->booking_timezone ) ) {
                try {
                    $booking_tz = new DateTimeZone( (string) $row->booking_timezone );
                } catch ( Exception $exception ) {
                    $booking_tz = $local_tz;
                }
            }
            $busy_start = new DateTime( $row->start_time, $booking_tz );
            $busy_end   = new DateTime( $row->end_time, $booking_tz );
            $busy[] = array(
                'start' => $busy_start->getTimestamp() - ( max( 0, (int) $row->pad_before ) * 60 ),
                'end'   => $busy_end->getTimestamp() + ( max( 0, (int) $row->pad_after ) * 60 ),
            );
        }

        // ---- Day-scoped prefetch -------------------------------------------
        //
        // 4.7.0: what follows used to run inside the slot loop. Time off,
        // group sessions, external calendars and shared resources were each
        // re-queried for every candidate time, so one date click cost 110+
        // queries per stylist and close to a thousand under "Any staff". The
        // facts do not change between candidates, so they are gathered once
        // and every candidate is answered from memory.
        $time_off = array();
        foreach ( self::get_staff_time_off_blocks( $staff_id, $local_tz ) as $block ) {
            $time_off[] = array(
                'start' => $block['start']->getTimestamp(),
                'end'   => $block['end']->getTimestamp(),
            );
        }

        if ( ! self::staff_can_perform_service( $service_id, $staff_id, null, null, $location_id ) ) {
            return array();
        }

        $group_busy = array();
        if ( absint( $staff_id ) && class_exists( 'YATOON_Feature_Modules' ) && YATOON_Feature_Modules::enabled( 'group_appointments' ) ) {
            $group_rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT start_time, end_time FROM {$wpdb->prefix}yatoon_group_sessions
                 WHERE staff_id = %d AND status = 'active'
                   AND start_time < %s AND end_time > %s",
                absint( $staff_id ),
                $window_end->format( 'Y-m-d H:i:s' ),
                $window_start->format( 'Y-m-d H:i:s' )
            ) );
            foreach ( (array) $group_rows as $row ) {
                try {
                    $group_start = new DateTime( $row->start_time, $local_tz );
                    $group_end   = new DateTime( $row->end_time, $local_tz );
                    $group_busy[] = array( 'start' => $group_start->getTimestamp(), 'end' => $group_end->getTimestamp() );
                } catch ( Exception $exception ) {
                    continue;
                }
            }
        }

        $external_busy = array();
        if ( absint( $staff_id ) ) {
            $external_dates = array( $date, ( clone $day_start_local )->modify( '+1 day' )->format( 'Y-m-d' ) );
            foreach ( array_unique( $external_dates ) as $external_date ) {
                foreach ( self::get_external_busy_slots( $external_date, absint( $staff_id ), $local_tz ) as $window ) {
                    try {
                        $external_start = new DateTime( $window->start_time, $local_tz );
                        $external_end   = new DateTime( $window->end_time, $local_tz );
                        $external_busy[] = array( 'start' => $external_start->getTimestamp(), 'end' => $external_end->getTimestamp() );
                    } catch ( Exception $exception ) {
                        continue;
                    }
                }
            }
        }

        $resource_plan = class_exists( 'YATOON_Resources' )
            ? YATOON_Resources::day_planner( $service_id, $window_start, $window_end, $exclude_ids, $location_id )
            : null;

        $blocking = array_merge( $busy, $time_off, $group_busy, $external_busy );

        $slots = array();
        foreach ( $availability_segments as $availability_segment ) {
            $current  = clone $availability_segment['start'];
            $close_dt = $availability_segment['end'];

            while ( true ) {
            $slot_end = clone $current;
            $slot_end->setTimestamp( $current->getTimestamp() + ( $duration_min * 60 ) );
            if ( $slot_end > $close_dt ) { break;
            }

            // Must be in the future (after cutoff)
            if ( $current > $now ) {
                // The candidate reserves its own buffers too, so a service
                // that needs 15 minutes of prep cannot start 15 minutes after
                // the previous appointment ends.
                $ts_start = $current->getTimestamp() - ( $pad_before * 60 );
                $ts_end   = $slot_end->getTimestamp() + ( $pad_after * 60 );

                $staff_windows=YATOON_Service_Stages::candidate($service_id,$current,$slot_end,$pad_before,$pad_after,$stage_booking_id ?: $exclude_booking_id);
                $conflict = false;
                foreach ($staff_windows as $staff_window) {
                    $staff_start=(new DateTimeImmutable('@'.$staff_window[0]))->setTimezone($local_tz);
                    $staff_end=(new DateTimeImmutable('@'.$staff_window[1]))->setTimezone($local_tz);
                    if(self::is_outside_staff_hours($staff_id,$staff_start,$staff_end)) { $conflict=true; break; }
                }

                foreach ( $blocking as $b ) {
                    if ( YATOON_Service_Stages::overlap($staff_windows,array(array($b['start'],$b['end']))) ) {
                        $conflict = true;
                        break;
                    }
                }

                if ( ! $conflict && null !== $resource_plan && ! YATOON_Resources::plan_allows( $resource_plan, $current, $slot_end ) ) {
                    $conflict = true;
                }

                if ( ! $conflict && $location_id && class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::allows( $staff_id, $service_id, $location_id, $current, $slot_end ) ) {
                    $conflict = true;
                }

                if ( ! $conflict ) {
                    $canonical = self::parse_strict_local_datetime( $current->format( 'Y-m-d H:i:s' ), $local_tz );
                    if ( ! $canonical ) {
                        $current->modify( "+{$interval_min} minutes" );
                        continue;
                    }
                    $slots[] = array(
                        'display'  => $canonical->format( ( class_exists( 'YATOON_Customer_Language' ) ? YATOON_Customer_Language::slot_time_format() : 'g:i A' ) ),
                        'datetime' => $canonical->format( 'Y-m-d H:i:s' ),
                    );
                }
            }

            $current->modify( "+{$interval_min} minutes" );
            }
        }

        return $slots;
    }
}
