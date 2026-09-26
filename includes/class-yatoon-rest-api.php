<?php
/**
 * Authenticated business REST API for bookings and directory data.
 *
 * Authentication is provided by WordPress (cookie + REST nonce or an
 * Application Password). Every route additionally checks a Yatoon capability.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_REST_API {
    const NAMESPACE = 'yatoon/v1';

    public static function init() {
        add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
    }

    public static function register_routes() {
        register_rest_route( self::NAMESPACE, '/bookings', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array( __CLASS__, 'list_bookings' ),
                'permission_callback' => array( __CLASS__, 'can_manage_bookings' ),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array( __CLASS__, 'create_booking' ),
                'permission_callback' => array( __CLASS__, 'can_manage_bookings' ),
            ),
        ) );
        register_rest_route( self::NAMESPACE, '/bookings/(?P<id>\d+)', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array( __CLASS__, 'get_booking' ),
                'permission_callback' => array( __CLASS__, 'can_manage_bookings' ),
            ),
            array(
                'methods' => WP_REST_Server::EDITABLE,
                'callback' => array( __CLASS__, 'update_booking' ),
                'permission_callback' => array( __CLASS__, 'can_manage_bookings' ),
                'args'     => array(
                    // Optional optimistic-concurrency token. Send back the
                    // updated_at this client last read and a booking that
                    // changed in the meantime answers 409 instead of being
                    // silently overwritten. Omitting it keeps the historic
                    // behaviour, so existing integrations are unaffected.
                    'expected_updated_at' => array(
                        'required' => false,
                        'type'     => 'string',
                    ),
                ),
            ),
            array(
                'methods' => WP_REST_Server::DELETABLE,
                'callback' => array( __CLASS__, 'cancel_booking' ),
                'permission_callback' => array( __CLASS__, 'can_manage_bookings' ),
            ),
        ) );
        // 4.7.1: the endpoint every integrator asked for first. Without it a
        // caller could create a booking through this API but had no supported
        // way to find out which times were actually free, and ended up either
        // scraping the booking form or duplicating the availability rules.
        register_rest_route( self::NAMESPACE, '/availability', array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( __CLASS__, 'get_availability' ),
                'permission_callback' => array( __CLASS__, 'can_read_directory' ),
                'args'                => array(
                    'date'       => array(
                        'required'          => true,
                        'description'       => 'Local calendar date, Y-m-d.',
                        // A regex alone accepts 2026-02-31 and 2026-13-01, which
                        // DateTimeImmutable then quietly rolls forward into a
                        // different month - so the caller asks about one day and
                        // is answered about another. checkdate() rejects those
                        // outright, and the caller gets a 400 naming the field.
                        'validate_callback' => function ( $value ) {
                            $value = (string) $value;
                            if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts ) ) {
                                return false;
                            }
                            return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
                        },
                    ),
                    'service_id' => array( 'required' => true, 'type' => 'integer' ),
                    'staff_id'   => array( 'required' => false, 'type' => 'integer', 'description' => 'Omit or 0 for any qualified staff member.' ),
                    'location_id'=> array( 'required' => false, 'type' => 'integer', 'description' => 'Yatoon location whose timezone, staff rules, and resources should be used.' ),
                    'days'       => array( 'required' => false, 'type' => 'integer', 'description' => 'Number of consecutive days to return, 1-31. Defaults to 1.' ),
                    'duration'   => array( 'required' => false, 'type' => 'integer', 'description' => 'Override the service duration in minutes.' ),
                ),
            ),
        ) );

        register_rest_route( self::NAMESPACE, '/orders/(?P<id>\d+)/refunds', array(
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => array( __CLASS__, 'create_refund' ),
            'permission_callback' => array( __CLASS__, 'can_manage_commerce' ),
        ) );

        foreach ( array( 'services', 'staff', 'locations', 'customers' ) as $entity ) {
            register_rest_route( self::NAMESPACE, '/' . $entity, array(
                array(
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => function ( $request ) use ( $entity ) {
					return YATOON_REST_API::list_entities( $entity, $request ); },
                    'permission_callback' => function () use ( $entity ) {
					return YATOON_REST_API::can_read_entity( $entity ); },
                ),
                array(
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => function ( $request ) use ( $entity ) {
					return YATOON_REST_API::create_entity( $entity, $request ); },
                    'permission_callback' => function () use ( $entity ) {
					return YATOON_REST_API::can_write_entity( $entity ); },
                ),
            ) );
            register_rest_route( self::NAMESPACE, '/' . $entity . '/(?P<id>\d+)', array(
                array(
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => function ( $request ) use ( $entity ) {
					return YATOON_REST_API::get_entity( $entity, $request ); },
                    'permission_callback' => function () use ( $entity ) {
					return YATOON_REST_API::can_read_entity( $entity ); },
                ),
                array(
                    'methods' => WP_REST_Server::EDITABLE,
                    'callback' => function ( $request ) use ( $entity ) {
					return YATOON_REST_API::update_entity( $entity, $request ); },
                    'permission_callback' => function () use ( $entity ) {
					return YATOON_REST_API::can_write_entity( $entity ); },
                ),
                array(
                    'methods' => WP_REST_Server::DELETABLE,
                    'callback' => function ( $request ) use ( $entity ) {
					return YATOON_REST_API::delete_entity( $entity, $request ); },
                    'permission_callback' => function () use ( $entity ) {
					return YATOON_REST_API::can_write_entity( $entity ); },
                ),
            ) );
        }
    }

    /**
     * Free start times for one service, on one day or a short range.
     *
     * Deliberately reuses YATOON_Business_Hours::get_available_slots_for_date()
     * rather than reimplementing anything: an API that answered a different
     * question from the booking form would be worse than no API at all. Staff
     * qualification, working hours, breaks, closed dates, per-service buffers,
     * lead time, the booking horizon, employee-specific durations and existing
     * appointments are all applied by that call.
     *
     * @since 4.7.1
     * @param WP_REST_Request $request
     * @return WP_REST_Response|WP_Error
     */
    public static function get_availability( WP_REST_Request $request ) {
        if ( ! class_exists( 'YATOON_Business_Hours' ) ) {
            return new WP_Error( 'yatoon_unavailable', __( 'Availability is not loaded on this site.', 'yatoon-booking-system' ), array( 'status' => 503 ) );
        }

        $service_id = absint( $request->get_param( 'service_id' ) );
        $staff_id   = absint( $request->get_param( 'staff_id' ) );
        $duration   = absint( $request->get_param( 'duration' ) );
        $days       = max( 1, min( 31, absint( $request->get_param( 'days' ) ?: 1 ) ) );
        $date       = (string) $request->get_param( 'date' );
        $location_id = absint( $request->get_param( 'location_id' ) );
        if ( $location_id && class_exists( 'YATOON_Locations' ) && ! YATOON_Locations::resolve( $location_id ) ) {
            return new WP_Error( 'yatoon_location_not_found', __( 'The selected location is not active.', 'yatoon-booking-system' ), array( 'status' => 404 ) );
        }
        $location_tz = function_exists( 'yatoon_timezone' ) ? yatoon_timezone( $location_id ?: null ) : wp_timezone();

        global $wpdb;
        $service = yatoon_db_get_row( $wpdb->prepare(
            "SELECT id, name, duration_minutes FROM {$wpdb->prefix}yatoon_services WHERE id = %d",
            $service_id
        ) );
        if ( ! $service ) {
            return new WP_Error( 'yatoon_service_not_found', __( 'No service with that id.', 'yatoon-booking-system' ), array( 'status' => 404 ) );
        }

        try {
            $cursor = new DateTimeImmutable( $date . ' 00:00:00', $location_tz );
        } catch ( Exception $exception ) {
            return new WP_Error( 'yatoon_bad_date', __( 'date must be a calendar date in Y-m-d form.', 'yatoon-booking-system' ), array( 'status' => 400 ) );
        }

        $out = array();
        for ( $offset = 0; $offset < $days; $offset++ ) {
            $day   = $cursor->modify( '+' . $offset . ' day' )->format( 'Y-m-d' );
            $slots = $staff_id
                ? (array) YATOON_Business_Hours::get_available_slots_for_date( $day, $service_id, $staff_id, null, $location_tz, $duration ?: null, $location_id )
                : (array) YATOON_Business_Hours::generate_slots( $day, $service_id, 0, $duration ?: null, $location_id );
            $times = array();
            foreach ( $slots as $slot ) {
                $times[] = array(
                    'start'   => isset( $slot['datetime'] ) ? $slot['datetime'] : ( $slot['start_at'] ?? '' ),
                    'display' => isset( $slot['display'] ) ? $slot['display'] : '',
                );
            }
            $out[] = array(
                'date'  => $day,
                'slots' => $times,
            );
        }

        return rest_ensure_response( array(
            'service'  => array(
                'id'       => (int) $service->id,
                'name'     => (string) $service->name,
                'duration' => $duration ?: (int) $service->duration_minutes,
            ),
            'staff_id' => $staff_id,
            // The slot times above are computed in yatoon_timezone(), which is
            // the location's / connected platform's zone and is NOT always the
            // WordPress zone. Returning wp_timezone_string() here labelled every
            // start time with the wrong offset on a site whose store sits in a
            // different zone from its host.
            'timezone' => function_exists( 'yatoon_timezone_string' ) ? yatoon_timezone_string() : wp_timezone_string(),
            'days'     => $out,
        ) );
    // phpcs:disable WordPress.WP.Capabilities.Unknown -- custom plugin capability (yatoon_*), always OR'd with current_user_can('manage_options') as a fallback; WPCS only recognizes WordPress core capabilities.
    }

    public static function can_manage_bookings() {
        return current_user_can( 'yatoon_manage_bookings' ) || current_user_can( 'manage_options' );
    // phpcs:enable WordPress.WP.Capabilities.Unknown
    // phpcs:disable WordPress.WP.Capabilities.Unknown -- custom plugin capability (yatoon_*), always OR'd with current_user_can('manage_options') as a fallback; WPCS only recognizes WordPress core capabilities.
    }

    public static function can_manage_commerce() {
        return current_user_can( 'yatoon_manage_commerce' ) || current_user_can( 'manage_options' );
    }

    public static function can_read_directory() {
        return self::can_manage_bookings()
            || current_user_can( 'yatoon_manage_services' )
            || current_user_can( 'yatoon_manage_staff' );
    // phpcs:enable WordPress.WP.Capabilities.Unknown
    }

    public static function can_read_entity( $entity ) {
        if ( 'customers' === $entity ) { return self::can_manage_bookings() || current_user_can( 'yatoon_manage_clients' );
        // phpcs:disable WordPress.WP.Capabilities.Unknown -- custom plugin capability (yatoon_*), always OR'd with current_user_can('manage_options') as a fallback; WPCS only recognizes WordPress core capabilities.
        }
        if ( 'staff' === $entity ) { return self::can_manage_bookings() || current_user_can( 'yatoon_manage_staff' );
        // phpcs:enable WordPress.WP.Capabilities.Unknown
        // phpcs:disable WordPress.WP.Capabilities.Unknown -- custom plugin capability (yatoon_*), always OR'd with current_user_can('manage_options') as a fallback; WPCS only recognizes WordPress core capabilities.
        }
        return self::can_manage_bookings() || current_user_can( 'yatoon_manage_services' );
        // phpcs:enable WordPress.WP.Capabilities.Unknown
    }

    public static function can_write_entity( $entity ) {
        $cap = in_array( $entity, array( 'services', 'locations' ), true ) ? 'yatoon_manage_services'
            : ( 'staff' === $entity ? 'yatoon_manage_staff'
                : ( 'customers' === $entity ? 'yatoon_manage_clients' : 'yatoon_manage_bookings' ) );
        return current_user_can( $cap ) || current_user_can( 'manage_options' );
    }

    private static function page_args( WP_REST_Request $request ) {
        return array(
            max( 1, min( 100, absint( $request->get_param( 'per_page' ) ?: 25 ) ) ),
            max( 1, absint( $request->get_param( 'page' ) ?: 1 ) ),
        );
    }

    private static function response_collection( $rows, $total, $page, $per_page ) {
        $response = new WP_REST_Response( array_values( (array) $rows ), 200 );
        $response->header( 'X-WP-Total', (int) $total );
        $response->header( 'X-WP-TotalPages', max( 1, (int) ceil( $total / $per_page ) ) );
        $response->header( 'X-Yatoon-Page', $page );
        return $response;
    }

    private static function sensitive_data_allowed( $request ) {
        if ( ! $request instanceof WP_REST_Request || ! rest_sanitize_boolean( $request->get_param( 'include_sensitive' ) ) ) { return false; }
        return class_exists( 'YATOON_Zapier' ) && YATOON_Zapier::authenticated_by_key()
            ? YATOON_Zapier::key_has_scope( 'sensitive_data' )
            : ( current_user_can( 'yatoon_manage_clients' ) || current_user_can( 'manage_options' ) );
    }

    private static function public_booking_row( array $row, $request = null ) {
        $base_fields = array( 'id', 'status', 'service_id', 'staff_id', 'location_id', 'start_time', 'end_time', 'total_price', 'currency', 'is_any_staff', 'service_name', 'staff_name', 'location_name', 'created_at', 'updated_at' );
        $sensitive_fields = array( 'customer_name', 'customer_email', 'customer_phone', 'notes', 'design_attachment_id', 'design_image_url', 'square_booking_id', 'client_reference', 'google_event_id', 'virtual_provider', 'virtual_meeting_id', 'virtual_meeting_url', 'consent_accepted', 'consent_signature', 'consent_signed_at', 'consent_text_snapshot', 'policy_acknowledged', 'policy_acknowledged_at', 'policy_text_snapshot', 'payment_status', 'payment_note', 'payment_updated_at', 'deposit_amount', 'deposit_paid', 'deposit_intent_id', 'tip_amount', 'tax_rate', 'tax_amount', 'net_amount', 'payment_id', 'payment_customer_id' );
        unset( $row['manage_token'], $row['manage_token_expires'], $row['design_upload_token'] );
        if ( self::sensitive_data_allowed( $request ) ) {
            return array_intersect_key( $row, array_flip( array_merge( $base_fields, $sensitive_fields ) ) );
        }
        if ( $request instanceof WP_REST_Request && rest_sanitize_boolean( $request->get_param( 'include_sensitive' ) ) ) {
            return new WP_Error( 'yatoon_sensitive_data_forbidden', __( 'Sensitive booking fields require the sensitive-data permission.', 'yatoon-booking-system' ), array( 'status' => 403 ) );
        }
        // An allowlist prevents new internal columns from being exposed by
        // accident when the booking schema grows.
        return array_intersect_key( $row, array_flip( $base_fields ) );
    }

    private static function public_entity_row( $entity, array $row, $request = null ) {
        if ( 'staff' === $entity ) { unset( $row['portal_pin'], $row['portal_pin_lookup'] );
        }
        if ( 'customers' === $entity ) {
            $include_sensitive = self::sensitive_data_allowed( $request );
            if ( $request instanceof WP_REST_Request && rest_sanitize_boolean( $request->get_param( 'include_sensitive' ) ) && ! $include_sensitive ) {
                return new WP_Error( 'yatoon_sensitive_data_forbidden', __( 'Sensitive customer fields require the sensitive-data permission.', 'yatoon-booking-system' ), array( 'status' => 403 ) );
            }
            $base_fields = array( 'id', 'created_at', 'updated_at' );
            $sensitive_fields = array( 'customer_name', 'customer_email', 'customer_phone', 'notes', 'allergies', 'preferences', 'preferred_staff', 'tags' );
            return array_intersect_key( $row, array_flip( $include_sensitive ? array_merge( $base_fields, $sensitive_fields ) : $base_fields ) );
        }
        return $row;
    }

    public static function list_bookings( WP_REST_Request $request ) {
        if ( rest_sanitize_boolean( $request->get_param( 'include_sensitive' ) ) && ! self::sensitive_data_allowed( $request ) ) {
            return new WP_Error( 'yatoon_sensitive_data_forbidden', __( 'Sensitive booking fields require the sensitive-data permission.', 'yatoon-booking-system' ), array( 'status' => 403 ) );
        }
        global $wpdb;
        list( $per_page, $page ) = self::page_args( $request );
        $where = array( '1=1' );
        $args  = array();
        foreach ( array( 'staff_id', 'service_id', 'location_id' ) as $key ) {
            if ( absint( $request->get_param( $key ) ) ) {
                $where[] = 'b.' . $key . '=%d';
                $args[]  = absint( $request->get_param( $key ) );
            }
        }
        if ( $request->get_param( 'status' ) ) {
            $where[] = 'b.status=%s';
            $args[]  = sanitize_key( $request->get_param( 'status' ) );
        }
        $date_from = $request->get_param( 'date_from' ) ?: $request->get_param( 'from' );
        $date_to = $request->get_param( 'date_to' ) ?: $request->get_param( 'to' );
        if ( $date_from ) {
            $where[] = 'b.start_time>=%s';
            $args[]  = sanitize_text_field( $date_from );
        }
        if ( $date_to ) {
            $where[] = 'b.start_time<%s';
            $args[]  = sanitize_text_field( $date_to );
        }
        if ( self::sensitive_data_allowed( $request ) && $request->get_param( 'search' ) ) {
            $like = '%' . $wpdb->esc_like( sanitize_text_field( $request->get_param( 'search' ) ) ) . '%';
            $where[] = '(b.customer_name LIKE %s OR b.customer_email LIKE %s OR b.customer_phone LIKE %s)';
            array_push( $args, $like, $like, $like );
        }
        // 4.7.2: polling automations (Zapier, Make, n8n) need "most recently
        // created first" and nothing else will do. Ordering by start_time - the
        // only order this endpoint offered - hides a booking taken today for
        // next month behind every appointment already on the calendar, so a
        // poller reading the first page never sees it and the automation
        // silently misses bookings. The allowlist keeps this an ORDER BY the
        // caller chooses from, never one they compose.
        $orderby_param = sanitize_key( (string) $request->get_param( 'orderby' ) );
        $order_columns = array(
            'created'    => 'b.id',
            'id'         => 'b.id',
            'start_time' => 'b.start_time',
        );
        $order_by  = $order_columns[ $orderby_param ] ?? 'b.start_time';
        $direction = 'asc' === strtolower( (string) $request->get_param( 'order' ) ) ? 'ASC' : 'DESC';

        $where_sql = implode( ' AND ', $where );
        $count_sql = "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_bookings b WHERE {$where_sql}";
        // The WHERE fragments above are fixed literals; only their values are placeholders.
        $count_query = $args ? $wpdb->prepare( $count_sql, $args ) : $count_sql; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $total = (int) yatoon_db_get_var( $count_query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $query_args = array_merge( $args, array( $per_page, ( $page - 1 ) * $per_page ) );
        $sql = "SELECT b.*,s.name service_name,st.name staff_name,l.name location_name
                FROM {$wpdb->prefix}yatoon_bookings b
                LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id=b.service_id
                LEFT JOIN {$wpdb->prefix}yatoon_staff st ON st.id=b.staff_id
                LEFT JOIN {$wpdb->prefix}yatoon_locations l ON l.id=b.location_id
                WHERE {$where_sql} ORDER BY {$order_by} {$direction} LIMIT %d OFFSET %d";
        $prepared_sql = $wpdb->prepare( $sql, $query_args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = array_map( function ( $row ) use ( $request ) { return self::public_booking_row( (array) $row, $request ); }, yatoon_db_get_results( $prepared_sql, ARRAY_A ) );
        foreach ( $rows as $row ) { if ( is_wp_error( $row ) ) { return $row; } }
        return self::response_collection( $rows, $total, $page, $per_page );
    }

    public static function get_booking( WP_REST_Request $request ) {
        if ( rest_sanitize_boolean( $request->get_param( 'include_sensitive' ) ) && ! self::sensitive_data_allowed( $request ) ) {
            return new WP_Error( 'yatoon_sensitive_data_forbidden', __( 'Sensitive booking fields require the sensitive-data permission.', 'yatoon-booking-system' ), array( 'status' => 403 ) );
        }
        global $wpdb;
        $row = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d", absint( $request['id'] ) ), ARRAY_A );
        return $row ? self::public_booking_row( $row, $request ) : new WP_Error( 'yatoon_not_found', __( 'Booking not found.', 'yatoon-booking-system' ), array( 'status' => 404 ) );
    }

    public static function create_booking( WP_REST_Request $request ) {
        if ( rest_sanitize_boolean( $request->get_param( 'include_sensitive' ) ) && ! self::sensitive_data_allowed( $request ) ) {
            return new WP_Error( 'yatoon_sensitive_data_forbidden', __( 'Sensitive booking fields require the sensitive-data permission.', 'yatoon-booking-system' ), array( 'status' => 403 ) );
        }
        global $wpdb;
        if ( 'local' !== sanitize_key( get_option( 'yatoon_active_platform', 'local' ) ) ) {
            return new WP_Error( 'yatoon_external_platform', __( 'REST booking creation is disabled in Square/Vagaro mode; use the synchronized booking workflow so the external platform remains authoritative.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
        }
        $service_id = absint( $request->get_param( 'service_id' ) );
        $staff_id   = absint( $request->get_param( 'staff_id' ) );
        $location_id = absint( $request->get_param( 'location_id' ) );
        if ( $location_id && class_exists( 'YATOON_Locations' ) && ! YATOON_Locations::resolve( $location_id ) ) {
            return new WP_Error( 'yatoon_location_not_found', __( 'The selected location is not active.', 'yatoon-booking-system' ), array( 'status' => 404 ) );
        }
        $service = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_services WHERE id=%d AND is_active=1", $service_id ) );
        $staff   = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_staff WHERE id=%d AND is_active=1 AND is_bookable=1", $staff_id ) );
        if ( ! $service || ! $staff ) {
            return new WP_Error( 'yatoon_invalid_assignment', __( 'Active service and staff are required.', 'yatoon-booking-system' ), array( 'status' => 400 ) );
        }
        $start = self::parse_datetime( $request->get_param( 'start_time' ), $location_id );
        if ( is_wp_error( $start ) ) {
            return $start;
        }
        $duration = max( 1, absint( $request->get_param( 'duration_minutes' ) ?: $service->duration_minutes ) );
        $end = clone $start;
        $end->modify( '+' . $duration . ' minutes' );
        if ( class_exists( 'YATOON_Business_Hours' )
            && ( YATOON_Business_Hours::violates_booking_cutoff( $start, $service_id, $start->getTimezone() )
                || YATOON_Business_Hours::violates_booking_horizon( $start, $start->getTimezone() ) ) ) {
            return new WP_Error( 'yatoon_booking_window', __( 'That time is outside the online booking window.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
        }
        $booking_locks = YATOON_Booking_Lock::acquire( $start, $end );
        if ( false === $booking_locks ) {
            return YATOON_Booking_Lock::failure_wp_error();
        }
        register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $booking_locks );
        $staff_conflict = class_exists( 'YATOON_Business_Hours' )
            ? YATOON_Business_Hours::staff_has_buffered_conflict( $staff_id, $service_id, $start, $end )
            : self::booking_conflict( $staff_id, $start, $end );
        if ( $staff_conflict ) {
            return new WP_Error( 'yatoon_booking_conflict', __( 'The staff member is already booked during this interval.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
        }
        if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::allows( $staff_id, $service_id, $location_id, $start, $end ) ) {
            return new WP_Error( 'yatoon_location_rule', __( 'The staff/location rule does not allow this booking.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
        }
        if ( class_exists( 'YATOON_Business_Hours' ) ) {
            $day_hours = YATOON_Business_Hours::get_day_hours( $start->format( 'Y-m-d' ), $start->getTimezone() );
            if ( ! $day_hours ) { return new WP_Error( 'yatoon_closed', __( 'The business is closed at this time.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
            }
            if ( ! YATOON_Business_Hours::window_fits_day_hours( $day_hours, $start, $end ) || YATOON_Business_Hours::has_staff_time_off_conflict( $staff_id, $start, $end, $start->getTimezone() ) || YATOON_Business_Hours::has_external_busy_conflict( $staff_id, $start, $end ) ) { return new WP_Error( 'yatoon_unavailable', __( 'The staff member is not available during this interval.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
            }
        }
        if ( class_exists( 'YATOON_Resources' ) && ! YATOON_Resources::is_available( $service_id, $start, $end, 0, $location_id ) ) { return new WP_Error( 'yatoon_resource_unavailable', __( 'A required resource is unavailable.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
        }
        $customer_name = sanitize_text_field( $request->get_param( 'customer_name' ) );
        $customer_email = sanitize_email( $request->get_param( 'customer_email' ) );
        if ( ! $customer_name || ! is_email( $customer_email ) ) { return new WP_Error( 'yatoon_customer_required', __( 'Customer name and a valid email address are required.', 'yatoon-booking-system' ), array( 'status' => 400 ) );
        }
        $base_price = YATOON_Business_Hours::get_staff_service_price( $service_id, $staff_id, $service->price, $location_id );
        $payable_total = class_exists( 'YATOON_Tax' ) ? YATOON_Tax::payable_total( $base_price, $service_id ) : $base_price;
        $client_timezone = sanitize_text_field( $request->get_param( 'client_timezone' ) );
        if ( $client_timezone && ! in_array( $client_timezone, timezone_identifiers_list(), true ) ) {
            $client_timezone = '';
        }
        $data = array(
            'square_booking_id' => null,
            'customer_name' => $customer_name,
            'customer_email' => $customer_email,
            'customer_phone' => sanitize_text_field( $request->get_param( 'customer_phone' ) ),
            'client_timezone' => $client_timezone,
            'booking_timezone' => $start->getTimezone()->getName(),
            'location_id' => $location_id ?: null,
            'service_id' => $service_id,
            'staff_id' => $staff_id,
            'start_time' => $start->format( 'Y-m-d H:i:s' ),
            'end_time' => $end->format( 'Y-m-d H:i:s' ),
            'status' => 'confirmed',
            'notes' => sanitize_textarea_field( $request->get_param( 'notes' ) ),
            'total_price' => $payable_total,
            'manage_token' => wp_generate_password( 40, false, false ),
            'manage_token_expires' => $end->modify( '+30 days' )->format( 'Y-m-d H:i:s' ),
            'created_at' => current_time( 'mysql' ),
            'created_at_gmt' => current_time( 'mysql', true ),
        );
        if ( class_exists( 'YATOON_Tax' ) && YATOON_Tax::columns_exist() ) {
            $data = array_merge( $data, YATOON_Tax::booking_fields( $base_price, $service_id ) );
        }
        if ( false === yatoon_db_insert( $wpdb->prefix . 'yatoon_bookings', $data ) ) {
            $status = function_exists( 'yatoon_is_slot_guard_conflict' ) && yatoon_is_slot_guard_conflict( $wpdb->last_error ) ? 409 : 500;
            return new WP_Error( 'yatoon_insert_failed', $status === 409 ? __( 'That slot was just booked.', 'yatoon-booking-system' ) : __( 'Booking could not be created.', 'yatoon-booking-system' ), array( 'status' => $status ) );
        }
        $id = (int) $wpdb->insert_id;
        do_action( 'yatoon_booking_created', array( 'booking_id' => $id, 'source' => 'rest_api' ) );
        YATOON_Activity_Log::record( 'booking_api_created', __( 'Booking created through REST API.', 'yatoon-booking-system' ), array( 'booking_id' => $id ) );
        $request->set_param( 'id', $id );
        YATOON_Booking_Lock::release( $booking_locks );
        return new WP_REST_Response( self::get_booking( $request ), 201 );
    }

    public static function update_booking( WP_REST_Request $request ) {
        if ( rest_sanitize_boolean( $request->get_param( 'include_sensitive' ) ) && ! self::sensitive_data_allowed( $request ) ) {
            return new WP_Error( 'yatoon_sensitive_data_forbidden', __( 'Sensitive booking fields require the sensitive-data permission.', 'yatoon-booking-system' ), array( 'status' => 403 ) );
        }
        global $wpdb;
        $id = absint( $request['id'] );
        $booking_locks = array();
        $booking_row_locks = YATOON_Booking_Lock::acquire_booking( $id );
        if ( false === $booking_row_locks ) {
            return YATOON_Booking_Lock::failure_wp_error();
        }
        register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $booking_row_locks );

        try {
            // This read deliberately happens after the stable booking-id lock.
            // Every decision below must observe the row left by the previous
            // updater, not a snapshot captured while that updater held the lock.
            $external_mode = 'local' !== sanitize_key( get_option( 'yatoon_active_platform', 'local' ) );
            $existing = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d", $id ) );
            if ( ! $existing ) {
                return new WP_Error( 'yatoon_not_found', __( 'Booking not found.', 'yatoon-booking-system' ), array( 'status' => 404 ) );
            }

            // Optimistic concurrency. The booking-id lock above serializes
            // concurrent writers, but it cannot tell whether this caller built
            // its payload from a row that somebody else has since changed --
            // the admin screen, a Square sync or another API client. A caller
            // that echoes back the updated_at it read gets a 409 instead of
            // silently overwriting the newer record.
            $expected_updated_at = $request->get_param( 'expected_updated_at' );
            if ( null !== $expected_updated_at && '' !== trim( (string) $expected_updated_at ) ) {
                $expected = self::normalize_row_timestamp( $expected_updated_at );
                $current  = self::normalize_row_timestamp( isset( $existing->updated_at ) ? $existing->updated_at : '' );
                if ( '' === $current || $expected !== $current ) {
                    return new WP_Error(
                        'yatoon_booking_stale',
                        __( 'This booking changed after it was loaded. Reload it and retry.', 'yatoon-booking-system' ),
                        array(
                            'status'              => 409,
                            'expected_updated_at' => $expected,
                            'current_updated_at'  => $current,
                        )
                    );
                }
            }
            $changes = array();
        foreach ( array( 'customer_name', 'customer_phone' ) as $field ) {
            if ( null !== $request->get_param( $field ) ) { $changes[ $field ] = sanitize_text_field( $request->get_param( $field ) );
            }
        }
        if ( null !== $request->get_param( 'customer_email' ) ) { $changes['customer_email'] = sanitize_email( $request->get_param( 'customer_email' ) );
        }
        if ( null !== $request->get_param( 'notes' ) ) { $changes['notes'] = sanitize_textarea_field( $request->get_param( 'notes' ) );
        }
        if ( null !== $request->get_param( 'status' ) ) {
            $status = sanitize_key( $request->get_param( 'status' ) );
            if ( ! in_array( $status, array( 'pending', 'confirmed', 'completed', 'no_show', 'cancelled' ), true ) ) {
                return new WP_Error( 'yatoon_invalid_status', __( 'Booking status is invalid.', 'yatoon-booking-system' ), array( 'status' => 400 ) );
            }
            if ( ( $external_mode || ! empty( $existing->square_booking_id ) ) && $status !== $existing->status ) {
                return new WP_Error( 'yatoon_external_booking', __( 'Use the Square/Vagaro synchronized workflow to change an external booking.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
            }
            $changes['status'] = $status;
        }
        $reactivating = isset( $changes['status'] ) && yatoon_status_occupies_slot( $changes['status'] ) && ! yatoon_status_occupies_slot( $existing->status );
        if ( $reactivating || null !== $request->get_param( 'duration_minutes' ) || null !== $request->get_param( 'start_time' ) || null !== $request->get_param( 'staff_id' ) || null !== $request->get_param( 'service_id' ) || null !== $request->get_param( 'location_id' ) ) {
            if ( $external_mode || ! empty( $existing->square_booking_id ) ) {
                return new WP_Error( 'yatoon_external_booking', __( 'Use the synchronized reschedule workflow for an external booking.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
            }
            $staff_id = absint( $request->get_param( 'staff_id' ) ?: $existing->staff_id );
            $service_id = absint( $request->get_param( 'service_id' ) ?: $existing->service_id );
            $location_id = absint( null !== $request->get_param( 'location_id' ) ? $request->get_param( 'location_id' ) : $existing->location_id );
            if ( $location_id && class_exists( 'YATOON_Locations' ) && ! YATOON_Locations::resolve( $location_id ) ) {
                return new WP_Error( 'yatoon_location_not_found', __( 'The selected location is not active.', 'yatoon-booking-system' ), array( 'status' => 404 ) );
            }
            $service = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_services WHERE id=%d AND is_active=1", $service_id ) );
            $staff = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_staff WHERE id=%d AND is_active=1 AND is_bookable=1", $staff_id ) );
            $start = self::parse_datetime( $request->get_param( 'start_time' ) ?: $existing->start_time, $location_id );
            if ( is_wp_error( $start ) || ! $service || ! $staff ) { return is_wp_error( $start ) ? $start : new WP_Error( 'yatoon_assignment_missing', __( 'Active service and staff are required.', 'yatoon-booking-system' ), array( 'status' => 400 ) );
            }
            $service_changed = $service_id !== (int) $existing->service_id;
            $duration = $request->get_param( 'duration_minutes' );
            if ( null === $duration ) {
                $duration = $service_changed ? $service->duration_minutes : yatoon_effective_booking_duration_minutes( $existing, $service );
            }
            if ( ! is_numeric( $duration ) || (float) $duration != (int) $duration || $duration < 1 || $duration > 366 * DAY_IN_SECONDS / MINUTE_IN_SECONDS ) {
                return new WP_Error( 'yatoon_invalid_duration', __( 'Duration must be a positive whole number of minutes within one year.', 'yatoon-booking-system' ), array( 'status' => 400 ) );
            }
            $end = clone $start;
            $end->modify( '+' . (int) $duration . ' minutes' );
            $booking_locks = YATOON_Booking_Lock::acquire( $start, $end );
            if ( false === $booking_locks ) {
                return YATOON_Booking_Lock::failure_wp_error();
            }
            register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $booking_locks );
            $staff_conflict = class_exists( 'YATOON_Business_Hours' )
                ? YATOON_Business_Hours::staff_has_buffered_conflict( $staff_id, $service_id, $start, $end, $id )
                : self::booking_conflict( $staff_id, $start, $end, $id );
            if ( $staff_conflict ) { return new WP_Error( 'yatoon_booking_conflict', __( 'The staff member is already booked during this interval.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
            }
            if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::allows( $staff_id, $service_id, $location_id, $start, $end ) ) { return new WP_Error( 'yatoon_location_rule', __( 'The staff/location rule does not allow this booking.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
            }
            if ( class_exists( 'YATOON_Business_Hours' ) ) {
                $day = YATOON_Business_Hours::get_day_hours( $start->format( 'Y-m-d' ), $start->getTimezone() );
                if ( ! $day || $start->format( 'Y-m-d' ) !== $end->format( 'Y-m-d' ) ) { return new WP_Error( 'yatoon_closed', __( 'The business is closed at this time.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
                }
                if ( ! YATOON_Business_Hours::window_fits_day_hours( $day, $start, $end ) || YATOON_Business_Hours::has_staff_time_off_conflict( $staff_id, $start, $end, $start->getTimezone() ) || YATOON_Business_Hours::has_external_busy_conflict( $staff_id, $start, $end ) ) { return new WP_Error( 'yatoon_unavailable', __( 'The staff member is not available during this interval.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
                }
            }
            if ( class_exists( 'YATOON_Resources' ) && ! YATOON_Resources::is_available( $service_id, $start, $end, $id, $location_id ) ) { return new WP_Error( 'yatoon_resource_unavailable', __( 'A required resource is unavailable.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
            }
            // Moving an existing appointment must preserve its agreed price,
            // add-ons, gift credit and tax snapshot. Reprice only a new service.
            if ( $service_changed ) {
                $has_options = yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_booking_options WHERE booking_id=%d LIMIT 1", $id ) );
                $has_credit = yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_gift_card_transactions WHERE booking_id=%d AND type='redeem' LIMIT 1", $id ) );
                if ( $has_options || $has_credit || ! empty( $existing->deposit_paid ) || ! in_array( (string) $existing->payment_status, array( '', 'unpaid' ), true ) ) {
                    return new WP_Error( 'yatoon_priced_service_change', __( 'Use the service-change workflow for bookings with options, credit or recorded payments.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
                }
                $base_price = YATOON_Business_Hours::get_staff_service_price( $service_id, $staff_id, $service->price, $location_id );
                $changes['total_price'] = ( class_exists( 'YATOON_Tax' ) ? YATOON_Tax::payable_total( $base_price, $service_id ) : $base_price ) + (float) ( $existing->tip_amount ?? 0 );
                if ( class_exists( 'YATOON_Tax' ) && YATOON_Tax::columns_exist() ) { $changes = array_merge( $changes, YATOON_Tax::booking_fields( $base_price, $service_id ) ); }
            }
            $changes = array_merge( $changes, array( 'staff_id' => $staff_id, 'service_id' => $service_id, 'location_id' => $location_id ?: null, 'start_time' => $start->format( 'Y-m-d H:i:s' ), 'end_time' => $end->format( 'Y-m-d H:i:s' ), 'booking_timezone' => $start->getTimezone()->getName() ) );
        }
        if ( $changes && false === yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', $changes, array( 'id' => $id ) ) ) {
            return new WP_Error( 'yatoon_update_failed', __( 'Booking could not be updated. Please try again.', 'yatoon-booking-system' ), array( 'status' => 500 ) );
        }
        if ( isset( $changes['status'] ) && $changes['status'] !== $existing->status ) { do_action( 'yatoon_booking_status_changed', $id, $changes['status'], $existing->status );
        }
        YATOON_Activity_Log::record( 'booking_api_updated', __( 'Booking updated through REST API.', 'yatoon-booking-system' ), array( 'booking_id' => $id ) );
        return self::get_booking( $request );
        } finally {
            YATOON_Booking_Lock::release( $booking_locks );
            YATOON_Booking_Lock::release( $booking_row_locks );
        }
    }

    public static function cancel_booking( WP_REST_Request $request ) {
        $request->set_param( 'status', 'cancelled' );
        return self::update_booking( $request );
    }

    public static function create_refund( WP_REST_Request $request ) {
        if ( ! self::can_manage_commerce() ) {
            return new WP_Error( 'yatoon_forbidden', __( 'You do not have permission to issue refunds.', 'yatoon-booking-system' ), array( 'status' => 403 ) );
        }
        if ( ! class_exists( 'YATOON_Commerce' ) || ( class_exists( 'YATOON_Feature_Modules' ) && ! YATOON_Feature_Modules::enabled( 'commerce' ) ) ) { return new WP_Error( 'yatoon_commerce_missing', __( 'Commerce module is unavailable.', 'yatoon-booking-system' ), array( 'status' => 503 ) );
        }
        $result = YATOON_Commerce::process_provider_refund( absint( $request['id'] ), (float) $request->get_param( 'amount' ), sanitize_key( $request->get_param( 'provider' ) ), sanitize_text_field( $request->get_param( 'reason' ) ) );
        return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 201 );
    }

    /**
     * Normalize a row timestamp for equality comparison.
     *
     * Clients echo back whatever the API handed them, which may be respelled
     * by their HTTP/JSON layer ("2026-09-16T01:02:03" instead of a space
     * separator). Comparing parsed values instead of raw strings keeps the
     * stale-write check from rejecting an honest caller. Both sides are naive
     * site-local strings, so the interpretation cancels out.
     *
     * @since 4.7.6
     * @param mixed $value Raw timestamp.
     * @return string Normalized 'Y-m-d H:i:s', or '' when unusable.
     */
    private static function normalize_row_timestamp( $value ) {
        $value = trim( sanitize_text_field( (string) $value ) );
        if ( '' === $value || '0000-00-00 00:00:00' === $value ) {
            return '';
        }
        $timestamp = strtotime( $value );
        return $timestamp ? gmdate( 'Y-m-d H:i:s', $timestamp ) : $value;
    }

    private static function parse_datetime( $value, $location_id = 0 ) {
        try {
            $timezone = function_exists( 'yatoon_timezone' ) ? yatoon_timezone( $location_id ) : wp_timezone();
            $value = sanitize_text_field( (string) $value );
            if ( '' === trim( $value ) ) { throw new InvalidArgumentException( 'Missing date/time' ); }
            $date = new DateTime( $value, $timezone );
            $errors = DateTime::getLastErrors();
            if ( $errors && ( $errors['warning_count'] || $errors['error_count'] ) ) { throw new InvalidArgumentException( 'Invalid date/time' ); }
            $date->setTimezone( $timezone );
            return $date;
        } catch ( Exception $e ) {
            return new WP_Error( 'yatoon_invalid_datetime', __( 'Date and time are invalid.', 'yatoon-booking-system' ), array( 'status' => 400 ) );
        }
    }

    private static function booking_conflict( $staff_id, DateTimeInterface $start, DateTimeInterface $end, $exclude = 0 ) {
        global $wpdb;
        $booking_conflict = (bool) yatoon_db_get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE staff_id=%d AND id<>%d AND status NOT IN ('cancelled','canceled','declined','no_show') AND start_time<%s AND end_time>%s LIMIT 1",
            $staff_id, $exclude, $end->format( 'Y-m-d H:i:s' ), $start->format( 'Y-m-d H:i:s' )
        ) );
        return $booking_conflict || ( class_exists( 'YATOON_Group_Appointments' ) && YATOON_Group_Appointments::staff_has_session_conflict( $staff_id, $start, $end ) );
    }

    private static function entity_config( $entity ) {
        $map = array(
            'services' => array( 'table' => 'yatoon_services', 'search' => array( 'name', 'description', 'category' ), 'fields' => array( 'square_id','name','description','duration_minutes','price','estimated_cost','category','image_url','is_active','is_addon_only','require_policy','require_consent','allow_staff_select','allow_design_upload','buffer_before_min','processing_time_min','cleanup_time_min','buffer_after_min','min_lead_time_min','sort_order','is_featured' ) ),
            'staff' => array( 'table' => 'yatoon_staff', 'search' => array( 'name', 'email', 'phone' ), 'fields' => array( 'square_id','name','email','phone','bio','image_url','calendar_color','is_bookable','is_active','sort_order','portal_role','portal_permissions' ) ),
            'locations' => array( 'table' => 'yatoon_locations', 'search' => array( 'name', 'address', 'phone' ), 'fields' => array( 'square_id','name','address','phone','timezone','is_active' ) ),
            'customers' => array( 'table' => 'yatoon_clients', 'search' => array( 'customer_name', 'customer_email', 'customer_phone' ), 'fields' => array( 'customer_name','customer_email','customer_phone','notes','allergies','preferences','preferred_staff','tags' ) ),
        );
        return $map[ $entity ] ?? null;
    }

    public static function list_entities( $entity, WP_REST_Request $request ) {
        if ( 'customers' === $entity && rest_sanitize_boolean( $request->get_param( 'include_sensitive' ) ) && ! self::sensitive_data_allowed( $request ) ) {
            return new WP_Error( 'yatoon_sensitive_data_forbidden', __( 'Sensitive customer fields require the sensitive-data permission.', 'yatoon-booking-system' ), array( 'status' => 403 ) );
        }
        global $wpdb;
        $config = self::entity_config( $entity );
        if ( ! $config ) { return new WP_Error( 'yatoon_invalid_entity', __( 'Resource type is invalid.', 'yatoon-booking-system' ), array( 'status' => 404 ) );
        }
        list( $per_page, $page ) = self::page_args( $request );
        $table = $wpdb->prefix . $config['table'];
        $where = '1=1';
$args = array();
        if ( $request->get_param( 'search' ) && ( 'customers' !== $entity || self::sensitive_data_allowed( $request ) ) ) {
            $like = '%' . $wpdb->esc_like( sanitize_text_field( $request->get_param( 'search' ) ) ) . '%';
            $where = '(' . implode( ' OR ', array_map( function ( $field ) {
 return $field . ' LIKE %s';
}, $config['search'] ) ) . ')';
            $args = array_fill( 0, count( $config['search'] ), $like );
        }
        $count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and search columns come from the fixed entity allowlist.
        $count_query = $args ? $wpdb->prepare( $count_sql, $args ) : $count_sql; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $total = (int) yatoon_db_get_var( $count_query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        $list_sql = "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- fixed allowlist.
        $list_query = $wpdb->prepare( $list_sql, array_merge( $args, array( $per_page, ( $page - 1 ) * $per_page ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = array_map( function ( $row ) use ( $entity, $request ) {
 return YATOON_REST_API::public_entity_row( $entity, (array) $row, $request );
}, yatoon_db_get_results( $list_query, ARRAY_A ) );
        foreach ( $rows as $row ) { if ( is_wp_error( $row ) ) { return $row; } }
        return self::response_collection( $rows, $total, $page, $per_page );
    }

    public static function get_entity( $entity, WP_REST_Request $request ) {
        if ( 'customers' === $entity && rest_sanitize_boolean( $request->get_param( 'include_sensitive' ) ) && ! self::sensitive_data_allowed( $request ) ) {
            return new WP_Error( 'yatoon_sensitive_data_forbidden', __( 'Sensitive customer fields require the sensitive-data permission.', 'yatoon-booking-system' ), array( 'status' => 403 ) );
        }
        global $wpdb;
        $config = self::entity_config( $entity );
        if ( ! $config ) { return new WP_Error( 'yatoon_invalid_entity', __( 'Resource type is invalid.', 'yatoon-booking-system' ), array( 'status' => 404 ) );
        }
        $table = $wpdb->prefix . $config['table'];
        $query = $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%d", absint( $request['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- fixed entity allowlist.
        $row = yatoon_db_get_row( $query, ARRAY_A );
        return $row ? self::public_entity_row( $entity, $row, $request ) : new WP_Error( 'yatoon_not_found', __( 'Resource not found.', 'yatoon-booking-system' ), array( 'status' => 404 ) );
    }

    private static function entity_data( $entity, WP_REST_Request $request, $creating = false ) {
        $config = self::entity_config( $entity );
$data = array();
        foreach ( $config['fields'] as $field ) {
            if ( null === $request->get_param( $field ) ) { continue;
            }
            $value = $request->get_param( $field );
            if ( false !== strpos( $field, 'email' ) ) { $value = sanitize_email( $value );
            } elseif ( in_array( $field, array( 'description','bio','address','notes','allergies','preferences' ), true ) ) { $value = sanitize_textarea_field( $value );
            } elseif ( in_array( $field, array( 'duration_minutes','sort_order','buffer_before_min','processing_time_min','cleanup_time_min','buffer_after_min','min_lead_time_min','is_active','is_addon_only','is_bookable','require_policy','require_consent','allow_staff_select','allow_design_upload','is_featured' ), true ) ) { $value = absint( $value );
            } elseif ( in_array( $field, array( 'price','estimated_cost' ), true ) ) { $value = max( 0, (float) $value );
            } else { $value = sanitize_text_field( $value );
            }
            $data[ $field ] = $value;
        }
        if ( $creating && in_array( $entity, array( 'services','staff','locations' ), true ) && empty( $data['square_id'] ) ) { $data['square_id'] = 'local-' . wp_generate_uuid4();
        }
        return $data;
    }

    public static function create_entity( $entity, WP_REST_Request $request ) {
        if ( 'customers' === $entity && rest_sanitize_boolean( $request->get_param( 'include_sensitive' ) ) && ! self::sensitive_data_allowed( $request ) ) {
            return new WP_Error( 'yatoon_sensitive_data_forbidden', __( 'Sensitive customer fields require the sensitive-data permission.', 'yatoon-booking-system' ), array( 'status' => 403 ) );
        }
        global $wpdb;
        $config = self::entity_config( $entity );
        if ( ! $config ) { return new WP_Error( 'yatoon_invalid_entity', __( 'Resource type is invalid.', 'yatoon-booking-system' ), array( 'status' => 404 ) );
        }
        $data = self::entity_data( $entity, $request, true );
        if ( in_array( $entity, array( 'services','staff','locations' ), true ) && empty( $data['name'] ) ) { return new WP_Error( 'yatoon_name_required', __( 'Name is required.', 'yatoon-booking-system' ), array( 'status' => 400 ) );
        }
        if ( 'services' === $entity ) { $data['duration_minutes'] = max( 1, absint( $data['duration_minutes'] ?? 30 ) );
$data['price'] = max( 0, (float) ( $data['price'] ?? 0 ) ); }
        if ( 'customers' === $entity && empty( $data['customer_name'] ) ) { return new WP_Error( 'yatoon_name_required', __( 'Customer name is required.', 'yatoon-booking-system' ), array( 'status' => 400 ) );
        }
        if ( 'staff' === $entity && class_exists( 'YATOON_License' ) && ! YATOON_License::can_create_staff( $data['is_active'] ?? 1 ) ) {
            return new WP_Error(
                'yatoon_staff_limit_reached',
                __( 'Unlimited staff requires an active Pro license.', 'yatoon-booking-system' ),
                array( 'status' => 403 )
            );
        }
        if ( false === yatoon_db_insert( $wpdb->prefix . $config['table'], $data ) ) { return new WP_Error( 'yatoon_insert_failed', __( 'Resource could not be created.', 'yatoon-booking-system' ), array( 'status' => 500 ) );
        }
        $request->set_param( 'id', (int) $wpdb->insert_id );
        return new WP_REST_Response( self::get_entity( $entity, $request ), 201 );
    }

    public static function update_entity( $entity, WP_REST_Request $request ) {
        global $wpdb;
        $existing = self::get_entity( $entity, $request );
        if ( is_wp_error( $existing ) ) { return $existing;
        }
        $config = self::entity_config( $entity );
        $data = self::entity_data( $entity, $request );
        if ( 'staff' === $entity && ! empty( $data['is_active'] ) && class_exists( 'YATOON_License' ) && ! YATOON_License::can_create_staff( 1, absint( $request['id'] ) ) ) {
            return new WP_Error(
                'yatoon_staff_limit_reached',
                __( 'Unlimited staff requires an active Pro license.', 'yatoon-booking-system' ),
                array( 'status' => 403 )
            );
        }
        if ( $data ) { yatoon_db_update( $wpdb->prefix . $config['table'], $data, array( 'id' => absint( $request['id'] ) ) );
        }
        return self::get_entity( $entity, $request );
    }

    public static function delete_entity( $entity, WP_REST_Request $request ) {
        global $wpdb;
        $id = absint( $request['id'] );
$config = self::entity_config( $entity );
        if ( ! $config ) { return new WP_Error( 'yatoon_invalid_entity', __( 'Resource type is invalid.', 'yatoon-booking-system' ), array( 'status' => 404 ) );
        }
        if ( 'customers' !== $entity ) {
            $column = 'services' === $entity ? 'service_id' : ( 'staff' === $entity ? 'staff_id' : 'location_id' );
            $reference_query = $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE {$column}=%d LIMIT 1", $id ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column comes from a fixed allowlist.
            if ( yatoon_db_get_var( $reference_query ) ) { return new WP_Error( 'yatoon_resource_in_use', __( 'Resource is referenced by bookings and cannot be deleted; deactivate it instead.', 'yatoon-booking-system' ), array( 'status' => 409 ) );
            }
        }
        if ( false === yatoon_db_delete( $wpdb->prefix . $config['table'], array( 'id' => $id ) ) ) { return new WP_Error( 'yatoon_delete_failed', __( 'Resource could not be deleted.', 'yatoon-booking-system' ), array( 'status' => 500 ) );
        }
        return new WP_REST_Response( null, 204 );
    }
}
