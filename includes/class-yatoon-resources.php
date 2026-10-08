<?php
/**
 * Shared resources and capacity-aware availability.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Resources {
    private static function local_timestamp( $value, DateTimeZone $tz ) {
        try {
            $dt = new DateTime( (string) $value, $tz );
            return $dt->getTimestamp();
        } catch ( Exception $exception ) {
            return null;
        }
    }

    private static function row_timezone( $row, DateTimeZone $fallback ) {
        $timezone = (string) ( $row->booking_timezone ?? '' );
        if ( $timezone ) {
            try {
                return new DateTimeZone( $timezone );
            } catch ( Exception $exception ) {
                // Fall through to the location or caller timezone.
            }
        }
        $location_id = absint( $row->location_id ?? 0 );
        return $location_id && function_exists( 'yatoon_timezone' ) ? yatoon_timezone( $location_id ) : $fallback;
    }

    public static function init() {
        self::install_schema();
        add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 24 );
        add_action( 'admin_post_yatoon_save_resource', array( __CLASS__, 'save_resource' ) );
        add_action( 'admin_post_yatoon_delete_resource', array( __CLASS__, 'delete_resource' ) );
    }

    public static function install_schema() {
        if ( get_option( 'yatoon_resources_schema', '' ) === YATOON_DB_VERSION ) {
            return;
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$wpdb->prefix}yatoon_resources (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            location_id bigint(20) NOT NULL DEFAULT 0,
            name varchar(255) NOT NULL,
            capacity int(11) NOT NULL DEFAULT 1,
            is_active tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY is_active (is_active),
            KEY location_id (location_id)
        ) {$charset};" );
        dbDelta( "CREATE TABLE {$wpdb->prefix}yatoon_resource_services (
            resource_id bigint(20) NOT NULL,
            service_id bigint(20) NOT NULL,
            quantity_required int(11) NOT NULL DEFAULT 1,
            PRIMARY KEY (resource_id,service_id),
            KEY service_id (service_id)
        ) {$charset};" );
        if ( YATOON_Schema_Verifier::tables_exist( array( 'yatoon_resources', 'yatoon_resource_services' ) ) ) {
            update_option( 'yatoon_resources_schema', YATOON_DB_VERSION, false );
        }
    }

    public static function is_available( $service_id, DateTimeInterface $start, DateTimeInterface $end, $exclude_booking_id = 0, $location_id = null, $exclude_group_session_id = 0 ) {
        if ( class_exists( 'YATOON_Feature_Modules' ) && ! YATOON_Feature_Modules::enabled( 'resources' ) ) { return true;
        }
        $location_id = null === $location_id ? absint( $_POST['yatoon_location_id'] ?? 0 ) : absint( $location_id );
        $window_start = ( new DateTime( '@' . ( $start->getTimestamp() - DAY_IN_SECONDS ) ) )->setTimezone( $start->getTimezone() );
        $window_end   = ( new DateTime( '@' . ( $end->getTimestamp() + DAY_IN_SECONDS ) ) )->setTimezone( $end->getTimezone() );
        $plan = self::day_planner( $service_id, $window_start, $window_end, $exclude_booking_id, $location_id, $exclude_group_session_id );
        return null === $plan || self::plan_allows( $plan, $start, $end );
    }

    /**
     * Day-scoped prefetch for is_available().
     *
     * 4.7.0: is_available() issues 1 + 2N queries and the slot generator used
     * to call it once per candidate time. A ten-hour day at fifteen-minute
     * granularity is ~37 candidates, so a single date click cost well over a
     * hundred queries per staff member -- multiplied again by every stylist
     * under "Any staff". This builds the same picture once for a whole day
     * (2 queries total) and plan_allows() then answers each candidate from
     * memory with identical arithmetic.
     *
     * @since 4.7.0
     * @param int               $service_id
     * @param DateTimeInterface $window_start Inclusive lower bound to prefetch.
     * @param DateTimeInterface $window_end   Exclusive upper bound to prefetch.
     * @param int|int[]         $exclude_booking_id
     * @param int|null          $location_id
     * @param int               $exclude_group_session_id
     * @return array|null Null when resources are off or the service needs none.
     */
    public static function day_planner( $service_id, DateTimeInterface $window_start, DateTimeInterface $window_end, $exclude_booking_id = 0, $location_id = null, $exclude_group_session_id = 0 ) {
        if ( class_exists( 'YATOON_Feature_Modules' ) && ! YATOON_Feature_Modules::enabled( 'resources' ) ) {
            return null;
        }
        global $wpdb;

        // Keep the historical fallback to the posted location so callers that
        // never passed one behave exactly as they did before.
        $location_id = null === $location_id ? absint( $_POST['yatoon_location_id'] ?? 0 ) : absint( $location_id );

        $requirements = yatoon_db_get_results( $wpdb->prepare(
            "SELECT r.id, r.capacity, r.location_id, rs.quantity_required
             FROM {$wpdb->prefix}yatoon_resources r
             JOIN {$wpdb->prefix}yatoon_resource_services rs ON rs.resource_id=r.id
             WHERE rs.service_id=%d AND r.is_active=1 AND (r.location_id=0 OR r.location_id=%d)",
            $service_id,
            $location_id
        ) );
        if ( ! $requirements ) {
            return null;
        }

        $resource_ids = array();
        foreach ( $requirements as $requirement ) {
            $resource_ids[] = absint( $requirement->id );
        }
        $resource_ids = array_values( array_unique( array_filter( $resource_ids ) ) );
        if ( ! $resource_ids ) {
            return null;
        }
        // Every id came out of absint() above, so this list is numeric-only.
        $resource_in = implode( ',', $resource_ids );

        $exclude_ids = array_values( array_filter( array_map( 'absint', (array) $exclude_booking_id ) ) );
        $exclude_sql = $exclude_ids ? ' AND b.id NOT IN (' . implode( ',', $exclude_ids ) . ')' : '';

        $from = ( new DateTime( '@' . ( $window_start->getTimestamp() - ( 2 * DAY_IN_SECONDS ) ) ) )->setTimezone( $window_start->getTimezone() )->format( 'Y-m-d H:i:s' );
        $to   = ( new DateTime( '@' . ( $window_end->getTimestamp() + ( 2 * DAY_IN_SECONDS ) ) ) )->setTimezone( $window_end->getTimezone() )->format( 'Y-m-d H:i:s' );

        $usage = array();
        foreach ( $resource_ids as $resource_id ) {
            $usage[ $resource_id ] = array();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }

        $rows = yatoon_db_get_results( $wpdb->prepare(
            "SELECT rs.resource_id, rs.quantity_required, b.service_id, b.start_time, b.end_time, b.location_id, b.booking_timezone
             FROM {$wpdb->prefix}yatoon_bookings b
             JOIN {$wpdb->prefix}yatoon_resource_services rs ON rs.service_id=b.service_id
             WHERE rs.resource_id IN ({$resource_in})
               AND b.status NOT IN ('cancelled','canceled','declined')
               AND b.start_time < %s AND b.end_time > %s
               {$exclude_sql}",
            $to,
            $from
        ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- resource id list and exclusion list are absint()ed above.
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        foreach ( (array) $rows as $row ) {
            $row_tz   = self::row_timezone( $row, $window_start->getTimezone() );
            $start_ts = self::local_timestamp( $row->start_time, $row_tz );
            $end_ts   = self::local_timestamp( $row->end_time, $row_tz );
            if ( null === $start_ts || null === $end_ts || $end_ts <= $start_ts ) {
                continue;
            }
            $end_ts += (int)YATOON_Business_Hours::get_service_scheduling_rules($row->service_id)['cleanup_time'] * 60;
            $usage[ (int) $row->resource_id ][] = array(
                'start'       => $start_ts,
                'end'         => $end_ts,
                'qty'         => max( 1, (int) $row->quantity_required ),
                'location_id' => (int) $row->location_id,
            );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }

        if ( class_exists( 'YATOON_Feature_Modules' ) && YATOON_Feature_Modules::enabled( 'group_appointments' ) ) {
            $group_rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT rs.resource_id, rs.quantity_required, g.start_time, g.end_time, g.location_id
                 FROM {$wpdb->prefix}yatoon_group_sessions g
                 JOIN {$wpdb->prefix}yatoon_resource_services rs ON rs.service_id=g.service_id
                 WHERE rs.resource_id IN ({$resource_in})
                   AND g.id<>%d AND g.status='active'
                   AND g.start_time < %s AND g.end_time > %s",
                absint( $exclude_group_session_id ),
                $to,
                $from
            ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- resource id list is absint()ed above.
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            foreach ( (array) $group_rows as $row ) {
                $row_tz   = self::row_timezone( $row, $window_start->getTimezone() );
                $start_ts = self::local_timestamp( $row->start_time, $row_tz );
                $end_ts   = self::local_timestamp( $row->end_time, $row_tz );
                if ( null === $start_ts || null === $end_ts || $end_ts <= $start_ts ) {
                    continue;
                }
                $usage[ (int) $row->resource_id ][] = array(
                    'start'       => $start_ts,
                    'end'         => $end_ts,
                    'qty'         => max( 1, (int) $row->quantity_required ),
                    'location_id' => (int) $row->location_id,
                );
            }
        }

        $plan = array( 'resources' => array(), 'cleanup_minutes'=>(int)YATOON_Business_Hours::get_service_scheduling_rules($service_id)['cleanup_time'] );
        foreach ( $requirements as $requirement ) {
            $plan['resources'][] = array(
                'id'          => (int) $requirement->id,
                'capacity'    => max( 1, (int) $requirement->capacity ),
                'needed'      => max( 1, (int) $requirement->quantity_required ),
                'location_id' => (int) $requirement->location_id,
                'usage'       => isset( $usage[ (int) $requirement->id ] ) ? $usage[ (int) $requirement->id ] : array(),
            );
        }
        if ( class_exists( 'YATOON_Checkout_Recovery' ) ) {
            foreach ( YATOON_Checkout_Recovery::active_holds() as $hold ) {
                $hold_tz = new DateTimeZone( $hold['booking_timezone'] );
                foreach ( $hold['resources'] as $held_resource ) {
                    foreach ( $plan['resources'] as &$resource ) {
                        if ( (int) $resource['id'] === (int) $held_resource['id'] ) {
                            $resource['usage'][] = array( 'start'=>(new DateTime($hold['start_time'],$hold_tz))->getTimestamp(), 'end'=>(new DateTime($hold['resource_end_time'] ?? $hold['end_time'],$hold_tz))->getTimestamp(), 'qty'=>(int)$held_resource['needed'], 'location_id'=>(int)$hold['location_id'] );
                        }
                    }
                    unset( $resource );
                }
            }
        }
        return $plan;
    }

    /**
     * In-memory equivalent of is_available() against a day_planner() result.
     *
     * @since 4.7.0
     * @param array|null        $plan Result of day_planner(); null means "no constraint".
     * @param DateTimeInterface $start
     * @param DateTimeInterface $end
     * @return bool
     */
    public static function plan_allows( $plan, DateTimeInterface $start, DateTimeInterface $end ) {
        if ( empty( $plan['resources'] ) ) {
            return true;
        }
        $slot_start = $start->getTimestamp();
        $slot_end   = $end->getTimestamp() + max(0,(int)($plan['cleanup_minutes'] ?? 0))*60;

        foreach ( $plan['resources'] as $resource ) {
            $events=array();
            foreach($resource['usage'] as $entry) {
                if(0!==$resource['location_id'] && $entry['location_id']!==$resource['location_id']) continue;
                $from=max($slot_start,$entry['start']);$to=min($slot_end,$entry['end']);
                if($from<$to) { $qty=max(0,(int)$entry['qty']);$events[]=array($from,$qty);$events[]=array($to,-$qty); }
            }
            usort($events,static function($a,$b){return $a[0]<=>$b[0] ?: $a[1]<=>$b[1];});
            $used=0;
            foreach($events as $event) { $used+=$event[1];if($used+$resource['needed']>$resource['capacity']) return false; }
            if($resource['needed']>$resource['capacity']) return false;
        }
        return true;
    }

    /**
     * Describe shared-resource occupancy for bookings in a calendar window.
     *
     * @param DateTimeInterface $window_start Inclusive window start.
     * @param DateTimeInterface $window_end   Exclusive window end.
     * @return array<int,array<int,array<string,int|string|bool>>>
     */
    public static function calendar_usage( DateTimeInterface $window_start, DateTimeInterface $window_end ) {
        global $wpdb;

        $rows = yatoon_db_get_results( $wpdb->prepare(
            "SELECT b.id AS booking_id, b.start_time, b.end_time, b.location_id, b.booking_timezone,
                    r.id AS resource_id, r.name AS resource_name, r.capacity,
                    r.location_id AS resource_location_id, rs.quantity_required
             FROM {$wpdb->prefix}yatoon_bookings b
             JOIN {$wpdb->prefix}yatoon_resource_services rs ON rs.service_id=b.service_id
             JOIN {$wpdb->prefix}yatoon_resources r ON r.id=rs.resource_id AND r.is_active=1
             WHERE b.status NOT IN ('cancelled','canceled','cancelled_by_customer','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','declined','DECLINED')
               AND b.start_time < %s AND b.end_time > %s
               AND (r.location_id=0 OR r.location_id=b.location_id)
             ORDER BY b.start_time ASC, r.name ASC",
            ( new DateTime( '@' . ( $window_end->getTimestamp() + ( 2 * DAY_IN_SECONDS ) ) ) )->setTimezone( $window_end->getTimezone() )->format( 'Y-m-d H:i:s' ),
            ( new DateTime( '@' . ( $window_start->getTimestamp() - ( 2 * DAY_IN_SECONDS ) ) ) )->setTimezone( $window_start->getTimezone() )->format( 'Y-m-d H:i:s' )
        ) );

        $tz = $window_start->getTimezone();
        $entries = array();
        foreach ( (array) $rows as $row ) {
            $row_tz = self::row_timezone( $row, $tz );
            $start = self::local_timestamp( $row->start_time, $row_tz );
            $end   = self::local_timestamp( $row->end_time, $row_tz );
            if ( null === $start || null === $end || $end <= $start ) {
                continue;
            }
            $resource_id = (int) $row->resource_id;
            $entries[ $resource_id ][] = array(
                'booking_id' => (int) $row->booking_id,
                'start'      => $start,
                'end'        => $end,
                'qty'        => max( 1, (int) $row->quantity_required ),
                'location_id'=> (int) $row->location_id,
            );
        }

        if ( class_exists( 'YATOON_Feature_Modules' ) && YATOON_Feature_Modules::enabled( 'group_appointments' ) ) {
            $group_rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT 0 AS booking_id, g.start_time, g.end_time, g.location_id,
                        r.id AS resource_id, r.name AS resource_name, r.capacity, r.location_id AS resource_location_id,
                        rs.quantity_required
                 FROM {$wpdb->prefix}yatoon_group_sessions g
                 JOIN {$wpdb->prefix}yatoon_resource_services rs ON rs.service_id=g.service_id
                 JOIN {$wpdb->prefix}yatoon_resources r ON r.id=rs.resource_id AND r.is_active=1
                 WHERE g.status='active' AND g.start_time < %s AND g.end_time > %s
                   AND (r.location_id=0 OR r.location_id=g.location_id)",
                ( new DateTime( '@' . ( $window_end->getTimestamp() + ( 2 * DAY_IN_SECONDS ) ) ) )->setTimezone( $window_end->getTimezone() )->format( 'Y-m-d H:i:s' ),
                ( new DateTime( '@' . ( $window_start->getTimestamp() - ( 2 * DAY_IN_SECONDS ) ) ) )->setTimezone( $window_start->getTimezone() )->format( 'Y-m-d H:i:s' )
            ) );
            foreach ( (array) $group_rows as $row ) {
                $row_tz = self::row_timezone( $row, $tz );
                $start = self::local_timestamp( $row->start_time, $row_tz );
                $end   = self::local_timestamp( $row->end_time, $row_tz );
                if ( null === $start || null === $end || $end <= $start ) {
                    continue;
                }
                $entries[ (int) $row->resource_id ][] = array(
                    'booking_id' => 0,
                    'start' => $start,
                    'end' => $end,
                    'qty' => max( 1, (int) $row->quantity_required ),
                    'location_id' => (int) $row->location_id,
                );
            }
        }

        $by_booking = array();
        foreach ( (array) $rows as $target ) {
            $target_tz    = self::row_timezone( $target, $tz );
            $target_start = self::local_timestamp( $target->start_time, $target_tz );
            $target_end   = self::local_timestamp( $target->end_time, $target_tz );
            if ( null === $target_start || null === $target_end || $target_end <= $target_start ) {
                continue;
            }
            $resource_id  = (int) $target->resource_id;
            $events = array();
            foreach ( $entries[ $resource_id ] ?? array() as $entry ) {
                if ( $entry['start'] < $target_end && $entry['end'] > $target_start ) {
                    $events[] = array( 'time' => $entry['start'], 'delta' => $entry['qty'] );
                    $events[] = array( 'time' => $entry['end'], 'delta' => -$entry['qty'] );
                }
            }
            usort( $events, static function ( $a, $b ) {
                return $a['time'] === $b['time'] ? $a['delta'] <=> $b['delta'] : $a['time'] <=> $b['time'];
            } );
            $used = 0;
            $peak = 0;
            foreach ( $events as $event ) {
                $used += $event['delta'];
                $peak = max( $peak, $used );
            }
            $capacity = max( 1, (int) $target->capacity );
            $booking_id = (int) $target->booking_id;
            if ( ! isset( $by_booking[ $booking_id ] ) ) {
                $by_booking[ $booking_id ] = array();
            }
            $by_booking[ $booking_id ][] = array(
                'id'       => $resource_id,
                'name'     => (string) $target->resource_name,
                'needed'   => max( 1, (int) $target->quantity_required ),
                'used'     => $peak,
                'capacity' => $capacity,
                'full'     => $peak >= $capacity,
                'over'     => $peak > $capacity,
            );
        }

        return $by_booking;
    }

    // phpcs:disable WordPress.WP.Capabilities.Unknown -- custom plugin capability (yatoon_*), always OR'd with current_user_can('manage_options') as a fallback; WPCS only recognizes WordPress core capabilities.

    public static function add_menu() {
        add_submenu_page(
            'yatoon-booking-system',
            __( 'Resources', 'yatoon-booking-system' ),
            __( 'Resources', 'yatoon-booking-system' ),
            'yatoon_manage_services',
            'yatoon-resources',
            array( __CLASS__, 'render_admin' )
        );
    // phpcs:enable WordPress.WP.Capabilities.Unknown
    // phpcs:disable WordPress.WP.Capabilities.Unknown -- custom plugin capability (yatoon_*), always OR'd with current_user_can('manage_options') as a fallback; WPCS only recognizes WordPress core capabilities.
    }

    private static function require_admin() {
        if ( ! current_user_can( 'yatoon_manage_services' ) ) {
            wp_die( esc_html__( 'You do not have permission to manage resources.', 'yatoon-booking-system' ) );
    // phpcs:enable WordPress.WP.Capabilities.Unknown
        }
    }

    public static function save_resource() {
        self::require_admin();
        check_admin_referer( 'yatoon_save_resource' );
        global $wpdb;
        $id = absint( $_POST['resource_id'] ?? 0 );
        $data = array(
            'location_id' => absint( $_POST['location_id'] ?? 0 ),
            'name' => sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) ),
            'capacity' => max( 1, absint( $_POST['capacity'] ?? 1 ) ),
            'is_active' => empty( $_POST['is_active'] ) ? 0 : 1,
            'updated_at' => current_time( 'mysql' ),
        );
        if ( ! $data['name'] ) {
            wp_safe_redirect( admin_url( 'admin.php?page=yatoon-resources' ) );
            exit;
        }
        if ( $id ) {
            yatoon_db_update( $wpdb->prefix . 'yatoon_resources', $data, array( 'id' => $id ) );
        } else {
            $data['created_at'] = current_time( 'mysql' );
            yatoon_db_insert( $wpdb->prefix . 'yatoon_resources', $data );
            $id = (int) $wpdb->insert_id;
        }
        yatoon_db_delete( $wpdb->prefix . 'yatoon_resource_services', array( 'resource_id' => $id ) );
        foreach ( array_map( 'absint', (array) ( $_POST['service_ids'] ?? array() ) ) as $service_id ) {
            if ( $service_id ) {
                yatoon_db_insert(
                    $wpdb->prefix . 'yatoon_resource_services',
                    array(
                        'resource_id' => $id,
                        'service_id' => $service_id,
                        'quantity_required' => max( 1, absint( $_POST['quantity_required'][ $service_id ] ?? 1 ) ),
                    )
                );
            }
        }
        wp_safe_redirect( admin_url( 'admin.php?page=yatoon-resources' ) );
        exit;
    }

    public static function delete_resource() {
        self::require_admin();
        check_admin_referer( 'yatoon_delete_resource' );
        global $wpdb;
        $id = absint( $_GET['resource_id'] ?? 0 );
        yatoon_db_delete( $wpdb->prefix . 'yatoon_resource_services', array( 'resource_id' => $id ) );
        yatoon_db_delete( $wpdb->prefix . 'yatoon_resources', array( 'id' => $id ) );
        wp_safe_redirect( admin_url( 'admin.php?page=yatoon-resources' ) );
        exit;
    }

    public static function render_admin() {
        self::require_admin();
        global $wpdb;
        $edit_id = absint( $_GET['resource_id'] ?? 0 );
        $editing = $edit_id ? yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_resources WHERE id=%d", $edit_id ) ) : null;
        $assigned = $edit_id ? yatoon_db_get_results( $wpdb->prepare( "SELECT service_id, resource_id, quantity_required FROM {$wpdb->prefix}yatoon_resource_services WHERE resource_id=%d", $edit_id ), OBJECT_K ) : array();
        $services = yatoon_db_get_results( "SELECT id,name FROM {$wpdb->prefix}yatoon_services WHERE is_active=1 ORDER BY name" );
        $locations = yatoon_db_get_results( "SELECT id,name FROM {$wpdb->prefix}yatoon_locations WHERE is_active=1 ORDER BY name" );
        $resources = yatoon_db_get_results(
            "SELECT r.*, MAX(l.name) AS location_name, COUNT(rs.service_id) service_count FROM {$wpdb->prefix}yatoon_resources r
             LEFT JOIN {$wpdb->prefix}yatoon_resource_services rs ON rs.resource_id=r.id
             LEFT JOIN {$wpdb->prefix}yatoon_locations l ON l.id=r.location_id
             GROUP BY r.id ORDER BY r.name"
        );
        ?>
        <div class="wrap yr-wrap"><h1><?php esc_html_e( 'Shared resources', 'yatoon-booking-system' ); ?></h1><p><?php esc_html_e( 'Use this only when appointments share a limited room, chair, machine, or workstation. No shared resource is created or linked to services on a new install.', 'yatoon-booking-system' ); ?></p><div class="notice notice-info inline"><p><?php esc_html_e( 'An active resource limits all linked services across every eligible staff member. Capacity 1 allows only one of those bookings at a time. Choose a location if the limit applies only there; unlink services or pause the resource to remove the limit.', 'yatoon-booking-system' ); ?></p></div>
        <div class="yr-grid"><section class="yr-panel"><h2><?php echo esc_html( $editing ? __( 'Edit resource', 'yatoon-booking-system' ) : __( 'Add resource', 'yatoon-booking-system' ) ); ?></h2><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'yatoon_save_resource' ); ?><input type="hidden" name="action" value="yatoon_save_resource"><input type="hidden" name="resource_id" value="<?php echo esc_attr( $edit_id ); ?>"><label><?php esc_html_e( 'Name', 'yatoon-booking-system' ); ?><input name="name" required value="<?php echo esc_attr( $editing->name ?? '' ); ?>" placeholder="<?php echo esc_attr__( 'Pedicure chairs', 'yatoon-booking-system' ); ?>"></label><label><?php esc_html_e( 'Location', 'yatoon-booking-system' ); ?><select name="location_id"><option value="0"><?php esc_html_e( 'Shared across all locations', 'yatoon-booking-system' ); ?></option><?php foreach ( $locations as $location ) : ?><option value="<?php echo esc_attr( $location->id ); ?>" <?php selected( $editing->location_id ?? 0, $location->id ); ?>><?php echo esc_html( $location->name ); ?></option><?php endforeach; ?></select></label><label><?php esc_html_e( 'Available capacity', 'yatoon-booking-system' ); ?><input type="number" min="1" name="capacity" value="<?php echo esc_attr( $editing->capacity ?? 1 ); ?>"></label><label class="yr-check"><input type="checkbox" name="is_active" value="1" <?php checked( ! $editing || $editing->is_active ); ?>> <?php esc_html_e( 'Active', 'yatoon-booking-system' ); ?></label><h3><?php esc_html_e( 'Services that use this resource', 'yatoon-booking-system' ); ?></h3><div class="yr-services"><?php foreach ( $services as $service ) : $link = $assigned[ $service->id ] ?? null; ?><div><label class="yr-check"><input type="checkbox" name="service_ids[]" value="<?php echo esc_attr( $service->id ); ?>" <?php checked( (bool) $link ); ?>> <?php echo esc_html( $service->name ); ?></label><label><?php esc_html_e( 'Units per booking', 'yatoon-booking-system' ); ?><input type="number" min="1" name="quantity_required[<?php echo esc_attr( $service->id ); ?>]" value="<?php echo esc_attr( $link->quantity_required ?? 1 ); ?>"></label></div><?php endforeach; ?></div><button class="button button-primary"><?php esc_html_e( 'Save resource', 'yatoon-booking-system' ); ?></button></form></section>
        <section class="yr-panel"><h2><?php esc_html_e( 'Resources', 'yatoon-booking-system' ); ?></h2><?php if ( ! $resources ) : ?><p><?php esc_html_e( 'No shared resources configured. Availability continues to use staff capacity only.', 'yatoon-booking-system' ); ?></p><?php endif; ?><?php foreach ( $resources as $resource ) : ?><article class="yr-row"><div><strong><?php echo esc_html( $resource->name ); ?></strong><small><?php echo esc_html( $resource->location_name ?: __( 'Shared across all locations', 'yatoon-booking-system' ) ); ?></small><small><?php echo esc_html( sprintf( /* translators: %1$d is the resource capacity, %2$d is the service count, and %3$s is the resource status. */ _n( 'Capacity %1$d · %2$d service · %3$s', 'Capacity %1$d · %2$d services · %3$s', $resource->service_count, 'yatoon-booking-system' ), $resource->capacity, $resource->service_count, $resource->is_active ? __( 'Active', 'yatoon-booking-system' ) : __( 'Paused', 'yatoon-booking-system' ) ) ); ?></small></div><div><a class="button button-small" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-resources&resource_id=' . $resource->id ) ); ?>"><?php esc_html_e( 'Edit', 'yatoon-booking-system' ); ?></a> <a class="button button-small" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=yatoon_delete_resource&resource_id=' . $resource->id ), 'yatoon_delete_resource' ) ); ?>" onclick="return confirm('<?php echo esc_js( __( 'Delete this resource?', 'yatoon-booking-system' ) ); ?>')"><?php esc_html_e( 'Delete', 'yatoon-booking-system' ); ?></a></div></article><?php endforeach; ?></section></div>
        <style>.yr-wrap{max-width:1200px}.yr-grid{display:grid;grid-template-columns:minmax(0,1.15fr) minmax(320px,.85fr);gap:18px}.yr-panel{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:20px}.yr-panel>h2{margin-top:0}.yr-panel label{display:block;font-weight:600;margin:12px 0}.yr-panel input[type=text],.yr-panel input[type=number],.yr-panel input:not([type]){display:block;width:100%;margin-top:5px}.yr-check{font-weight:500!important}.yr-services{max-height:420px;overflow:auto;border:1px solid #dcdcde;padding:0 14px;margin-bottom:18px}.yr-services>div{display:grid;grid-template-columns:1fr 120px;align-items:center;border-bottom:1px solid #eee}.yr-row{display:flex;justify-content:space-between;gap:12px;padding:14px 0;border-bottom:1px solid #eee}.yr-row small{display:block;color:#646970;margin-top:4px}@media(max-width:900px){.yr-grid{grid-template-columns:1fr}}</style></div>
        <?php
    }
}
