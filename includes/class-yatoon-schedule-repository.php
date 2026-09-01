<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Structured persistence for weekly availability and staff time off.
 *
 * Schedule data used to live in one JSON option plus one dynamically named
 * option per staff member. Rows make time windows queryable and allow more
 * than one working interval per day, which is required by staggered service
 * scheduling. Legacy options are retained only until their rows are safely
 * committed.
 *
 * @since 4.6.3
 */
final class YATOON_Schedule_Repository {

    const OWNER_BUSINESS = 'business';
    const OWNER_STAFF    = 'staff';
    const TYPE_WEEKLY    = 'weekly';
    const TYPE_TIME_OFF  = 'time_off';
    const MIGRATION_OPTION = 'yatoon_schedules_migrated_463';
    const BACKUP_OPTION = 'yatoon_schedules_legacy_backup_463';
    const BUSINESS_FALLBACK_OPTION = 'yatoon_business_hours_write_fallback_463';
    const STAFF_MIGRATION_HOOK = 'yatoon_continue_schedule_migration_463';
    const STAFF_BATCH_SIZE = 50;

    private static $table_exists = array();

    public static function table_name() {
        global $wpdb;
        return $wpdb->prefix . 'yatoon_schedules';
    }

    public static function install_and_migrate() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        if ( ! self::ensure_legacy_snapshot() ) {
            return false;
        }

        $table = self::table_name();
        dbDelta(
            "CREATE TABLE {$table} (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                owner_type varchar(20) NOT NULL,
                owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
                schedule_type varchar(20) NOT NULL,
                day_of_week tinyint(3) unsigned DEFAULT NULL,
                start_time time DEFAULT NULL,
                end_time time DEFAULT NULL,
                start_at datetime DEFAULT NULL,
                end_at datetime DEFAULT NULL,
                is_available tinyint(1) NOT NULL DEFAULT 1,
                is_all_day tinyint(1) NOT NULL DEFAULT 0,
                label varchar(255) NOT NULL DEFAULT '',
                sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
                created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY owner_schedule (owner_type,owner_id,schedule_type),
                KEY weekly_lookup (owner_type,owner_id,schedule_type,day_of_week,sort_order),
                KEY time_off_lookup (owner_type,owner_id,schedule_type,start_at,end_at)
            ) ENGINE=InnoDB {$wpdb->get_charset_collate()};"
        );
        unset( self::$table_exists[ $table ] );

        if ( ! self::is_ready() || ! self::is_transactional() ) {
            return false;
        }

        $ok = self::migrate_business_hours();
        self::migrate_staff_time_off_options();
        return $ok;
    }

    public static function is_ready() {
        global $wpdb;
        $table = self::table_name();
        if ( array_key_exists( $table, self::$table_exists ) ) {
            return self::$table_exists[ $table ];
        }
        self::$table_exists[ $table ] = ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
        return self::$table_exists[ $table ];
    }

    /** Return weekly rows in the legacy UI shape, including all segments. */
    public static function get_business_hours() {
        if ( '1' === (string) get_option( self::BUSINESS_FALLBACK_OPTION, '' )
            || '1' !== (string) get_option( self::MIGRATION_OPTION, '' )
            || ! self::is_ready() ) {
            return null;
        }
        global $wpdb;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT day_of_week,start_time,end_time,is_available,sort_order FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is an internal fixed repository table. */ self::table_name() . ' WHERE owner_type=%s AND owner_id=0 AND schedule_type=%s ORDER BY day_of_week,sort_order,id',
                self::OWNER_BUSINESS,
                self::TYPE_WEEKLY
            ),
            ARRAY_A
        );
        if ( ! $rows || 7 !== count( array_unique( array_map( 'intval', wp_list_pluck( $rows, 'day_of_week' ) ) ) ) ) {
            return null;
        }

        $keys = array( 1 => 'mon', 2 => 'tue', 3 => 'wed', 4 => 'thu', 5 => 'fri', 6 => 'sat', 7 => 'sun' );
        $hours = array();
        foreach ( $keys as $number => $key ) {
            $day_rows = array_values( array_filter( $rows, static function ( $row ) use ( $number ) {
                return (int) $row['day_of_week'] === $number;
            } ) );
            $segments = array();
            $configured = array();
            foreach ( $day_rows as $row ) {
                if ( $row['start_time'] && $row['end_time'] ) {
                    $configured[] = array(
                        'start' => substr( $row['start_time'], 0, 5 ),
                        'end'   => substr( $row['end_time'], 0, 5 ),
                    );
                }
                if ( ! empty( $row['is_available'] ) && $row['start_time'] && $row['end_time'] ) {
                    $segments[] = array(
                        'start' => substr( $row['start_time'], 0, 5 ),
                        'end'   => substr( $row['end_time'], 0, 5 ),
                    );
                }
            }
            $first = reset( $segments );
            $last  = end( $segments );
            $configured_first = reset( $configured );
            $configured_last  = end( $configured );
            $hours[ $key ] = array(
                'open'        => ! empty( $segments ),
                'start'       => $first ? $first['start'] : ( $configured_first ? $configured_first['start'] : '09:00' ),
                'end'         => $last ? $last['end'] : ( $configured_last ? $configured_last['end'] : '18:00' ),
                'break_start' => count( $segments ) > 1 ? $segments[0]['end'] : '',
                'break_end'   => count( $segments ) > 1 ? $segments[1]['start'] : '',
                'segments'    => $segments,
            );
        }
        return $hours;
    }

    public static function save_business_hours( $hours ) {
        if ( ! self::is_ready() || ! self::is_transactional() || ! is_array( $hours ) ) {
            return false;
        }
        global $wpdb;
        $table = self::table_name();
        $keys  = array( 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7 );
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return false;
        }
        $deleted = $wpdb->delete( $table, array( 'owner_type' => self::OWNER_BUSINESS, 'owner_id' => 0, 'schedule_type' => self::TYPE_WEEKLY ), array( '%s', '%d', '%s' ) );
        if ( false === $deleted ) {
            $wpdb->query( 'ROLLBACK' );
            return false;
        }

        foreach ( $keys as $key => $number ) {
            $day = isset( $hours[ $key ] ) && is_array( $hours[ $key ] ) ? $hours[ $key ] : array();
            if ( empty( $day['open'] ) ) {
                $segments = array( array(
                    'start'     => self::valid_time( $day['start'] ?? '' ),
                    'end'       => self::valid_time( $day['end'] ?? '' ),
                    'available' => 0,
                ) );
            } else {
                $segments = self::normalize_segments( $day );
                if ( ! $segments ) {
                    $wpdb->query( 'ROLLBACK' );
                    return false;
                }
            }
            foreach ( $segments as $order => $segment ) {
                $inserted = $wpdb->insert(
                    $table,
                    array(
                        'owner_type'   => self::OWNER_BUSINESS,
                        'owner_id'     => 0,
                        'schedule_type'=> self::TYPE_WEEKLY,
                        'day_of_week'  => $number,
                        'start_time'   => $segment['start'],
                        'end_time'     => $segment['end'],
                        'is_available' => isset( $segment['available'] ) ? $segment['available'] : 1,
                        'sort_order'   => $order,
                    ),
                    array( '%s', '%d', '%s', '%d', '%s', '%s', '%d', '%d' )
                );
                if ( false === $inserted ) {
                    $wpdb->query( 'ROLLBACK' );
                    return false;
                }
            }
        }
        if ( ! self::weekly_rows_complete() ) {
            $wpdb->query( 'ROLLBACK' );
            return false;
        }
        return false !== $wpdb->query( 'COMMIT' );
    }

    private static function normalize_segments( $day ) {
        $segments = array();
        if ( ! empty( $day['segments'] ) && is_array( $day['segments'] ) ) {
            $source = $day['segments'];
        } else {
            $start = self::valid_time( $day['start'] ?? '' );
            $end   = self::valid_time( $day['end'] ?? '' );
            if ( ! $start || ! $end || $start >= $end ) {
                return false;
            }
            $source = array( array( 'start' => $start, 'end' => $end ) );
            if ( ! empty( $day['break_start'] ) && ! empty( $day['break_end'] ) ) {
                $break_start = self::valid_time( $day['break_start'] );
                $break_end   = self::valid_time( $day['break_end'] );
                // Preserve 4.6.2 behavior: only split when the complete break is
                // strictly inside the opening window. Out-of-range legacy data
                // remains a full open day instead of being silently truncated.
                if ( $break_start && $break_end && $break_start > $start && $break_end < $end && $break_start < $break_end ) {
                    $source = array(
                        array( 'start' => $start, 'end' => $break_start ),
                        array( 'start' => $break_end, 'end' => $end ),
                    );
                }
            }
        }
        foreach ( $source as $segment ) {
            $start = self::valid_time( $segment['start'] ?? '' );
            $end   = self::valid_time( $segment['end'] ?? '' );
            if ( ! $start || ! $end || $start >= $end ) {
                return false;
            }
            $segments[] = array( 'start' => $start, 'end' => $end );
        }
        return $segments;
    }

    private static function valid_time( $value ) {
        $value = substr( sanitize_text_field( (string) $value ), 0, 5 );
        return preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value ) ? $value : null;
    }

    public static function get_staff_time_off_rules( $staff_id ) {
        $staff_id = absint( $staff_id );
        if ( ! $staff_id ) {
            return null;
        }
        $legacy = get_option( 'yatoon_staff_time_off_' . $staff_id, false );
        if ( false !== $legacy ) {
            return (string) $legacy;
        }
        if ( ! self::is_ready() ) {
            return null;
        }
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT start_at,end_at,is_all_day,label FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is an internal fixed repository table. */ self::table_name() . ' WHERE owner_type=%s AND owner_id=%d AND schedule_type=%s ORDER BY start_at,id',
            self::OWNER_STAFF,
            $staff_id,
            self::TYPE_TIME_OFF
        ) );
        if ( ! $rows ) {
            $legacy = get_option( 'yatoon_staff_time_off_' . $staff_id, false );
            return false === $legacy ? '' : (string) $legacy;
        }
        $lines = array();
        foreach ( $rows as $row ) {
            if ( $row->is_all_day ) {
                $line = substr( $row->start_at, 0, 10 ) . '|all_day';
            } else {
                $line = substr( $row->start_at, 0, 16 ) . '|' . substr( $row->end_at, 0, 16 );
            }
            if ( '' !== $row->label ) {
                $line .= '|' . $row->label;
            }
            $lines[] = $line;
        }
        return implode( "\n", $lines );
    }

    public static function save_staff_time_off_rules( $staff_id, $rules ) {
        $staff_id = absint( $staff_id );
        if ( ! $staff_id || ! self::is_ready() || ! self::is_transactional() ) {
            return false;
        }
        global $wpdb;
        $table = self::table_name();
        $rules = YATOON_Business_Hours::normalize_staff_time_off_rules( $rules );
        $wpdb->query( 'START TRANSACTION' );
        if ( false === $wpdb->delete( $table, array( 'owner_type' => self::OWNER_STAFF, 'owner_id' => $staff_id, 'schedule_type' => self::TYPE_TIME_OFF ), array( '%s', '%d', '%s' ) ) ) {
            $wpdb->query( 'ROLLBACK' );
            return false;
        }
        foreach ( array_filter( explode( "\n", $rules ) ) as $order => $line ) {
            $parts = array_map( 'trim', explode( '|', $line ) );
            $all_day = ( isset( $parts[1] ) && 'all_day' === strtolower( $parts[1] ) );
            $start_at = $all_day ? $parts[0] . ' 00:00:00' : $parts[0] . ':00';
            $end_at = $all_day
                ? ( new DateTimeImmutable( $parts[0] . ' 00:00:00', new DateTimeZone( 'UTC' ) ) )->modify( '+1 day' )->format( 'Y-m-d H:i:s' )
                : $parts[1] . ':00';
            $inserted = $wpdb->insert(
                $table,
                array(
                    'owner_type'    => self::OWNER_STAFF,
                    'owner_id'      => $staff_id,
                    'schedule_type' => self::TYPE_TIME_OFF,
                    'start_at'      => $start_at,
                    'end_at'        => $end_at,
                    'is_available'  => 0,
                    'is_all_day'    => $all_day ? 1 : 0,
                    'label'         => isset( $parts[2] ) ? $parts[2] : '',
                    'sort_order'    => $order,
                ),
                array( '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%d' )
            );
            if ( false === $inserted ) {
                $wpdb->query( 'ROLLBACK' );
                return false;
            }
        }
        $wpdb->query( 'COMMIT' );
        return true;
    }

    public static function delete_staff_schedule( $staff_id ) {
        if ( ! self::is_ready() ) {
            return false;
        }
        global $wpdb;
        return false !== $wpdb->delete( self::table_name(), array( 'owner_type' => self::OWNER_STAFF, 'owner_id' => absint( $staff_id ) ), array( '%s', '%d' ) );
    }

    private static function migrate_business_hours() {
        global $wpdb;
        if ( '1' === (string) get_option( self::MIGRATION_OPTION, '' ) ) {
            return true;
        }

        $legacy = get_option( 'yatoon_business_hours', false );
        if ( false === $legacy ) {
            if ( self::weekly_rows_complete() ) {
                update_option( self::MIGRATION_OPTION, '1', false );
                return true;
            }
            if ( self::weekly_row_count() > 0 ) {
                return false;
            }
            $hours = YATOON_Business_Hours::get_default_hours();
        } else {
            $hours = json_decode( (string) $legacy, true );
            if ( ! is_array( $hours ) ) {
                return false;
            }
        }
        if ( ! self::save_business_hours( $hours ) ) {
            return false;
        }
        if ( ! self::weekly_rows_complete() ) {
            return false;
        }
        update_option( self::MIGRATION_OPTION, '1', false );
        delete_option( self::BUSINESS_FALLBACK_OPTION );
        delete_option( 'yatoon_business_hours' );
        return true;
    }

    public static function migrate_staff_time_off_options() {
        global $wpdb;
        $prefix = 'yatoon_staff_time_off_';
        $like   = $wpdb->esc_like( $prefix ) . '%';
        $limit  = self::STAFF_BATCH_SIZE + 1;
        $rows   = $wpdb->get_results( $wpdb->prepare( "SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC LIMIT %d", $like, $limit ) );
        $batch  = array_slice( $rows, 0, self::STAFF_BATCH_SIZE );
        $retry  = count( $rows ) > self::STAFF_BATCH_SIZE;
        foreach ( $batch as $row ) {
            $staff_id = absint( substr( $row->option_name, strlen( $prefix ) ) );
            if ( ! $staff_id || ! self::save_staff_time_off_rules( $staff_id, maybe_unserialize( $row->option_value ) ) ) {
                $retry = true;
                continue;
            }
            delete_option( $row->option_name );
        }
        if ( $retry && ! wp_next_scheduled( self::STAFF_MIGRATION_HOOK ) ) {
            wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::STAFF_MIGRATION_HOOK );
        }
        return true;
    }

    private static function ensure_legacy_snapshot() {
        if ( false !== get_option( self::BACKUP_OPTION, false ) ) {
            return true;
        }
        global $wpdb;
        $prefix = 'yatoon_staff_time_off_';
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC",
            $wpdb->esc_like( $prefix ) . '%'
        ) );
        $staff = array();
        foreach ( $rows as $row ) {
            // Preserve the exact option payload; recovery code can decide when
            // and how to unserialize it without losing the original bytes.
            $staff[ $row->option_name ] = (string) $row->option_value;
        }
        $snapshot = array(
            'created_at_gmt' => gmdate( 'Y-m-d H:i:s' ),
            'plugin_version' => defined( 'YATOON_VERSION' ) ? YATOON_VERSION : '4.6.3',
            'business_hours' => get_option( 'yatoon_business_hours', null ),
            'staff_time_off' => $staff,
        );
        add_option( self::BACKUP_OPTION, $snapshot, '', false );
        return false !== get_option( self::BACKUP_OPTION, false );
    }

    private static function is_transactional() {
        global $wpdb;
        $status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', self::table_name() ), ARRAY_A );
        return is_array( $status ) && isset( $status['Engine'] ) && 'INNODB' === strtoupper( (string) $status['Engine'] );
    }

    private static function weekly_row_count() {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(*) FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is an internal fixed repository table. */ self::table_name() . ' WHERE owner_type=%s AND owner_id=0 AND schedule_type=%s',
            self::OWNER_BUSINESS,
            self::TYPE_WEEKLY
        ) );
    }

    private static function weekly_rows_complete() {
        global $wpdb;
        return 7 === (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT COUNT(DISTINCT day_of_week) FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is an internal fixed repository table. */ self::table_name() . ' WHERE owner_type=%s AND owner_id=0 AND schedule_type=%s AND day_of_week BETWEEN 1 AND 7',
            self::OWNER_BUSINESS,
            self::TYPE_WEEKLY
        ) );
    }
}

add_action( YATOON_Schedule_Repository::STAFF_MIGRATION_HOOK, array( 'YATOON_Schedule_Repository', 'migrate_staff_time_off_options' ) );
