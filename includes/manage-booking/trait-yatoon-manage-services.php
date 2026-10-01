<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
/**
 * Changing the services on an existing booking.
 *
 * Extracted from class-yatoon-manage-booking.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait Yatoon_Manage_Services {

    // --- AJAX: Change services ----------------------------------------------

    public function ajax_get_manage_services() {
        check_ajax_referer( 'yatoon_manage_booking', 'nonce' );
        if ( function_exists( 'yatoon_is_pro' ) && ! yatoon_is_pro() ) {
            wp_send_json_error( array( 'message' => __( 'This feature requires Yatoon Pro.', 'yatoon-booking-system' ) ) );
        }
        if ( function_exists( 'yatoon_public_rate_limit' ) ) {
            yatoon_public_rate_limit( 'manage_get_services', 20, 10 );
        }
        global $wpdb;

        $token   = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
        $booking = $this->get_booking_by_token( $token );
        if ( ! $booking ) {
            wp_send_json_error( array( 'message' => __( 'Invalid or expired link.', 'yatoon-booking-system' ) ) );
        }
        $booking = $this->refresh_external_status_if_needed( $booking );

        if ( $this->is_cancelled_status( $booking->status ) ) {
            wp_send_json_error( array( 'message' => __( 'This appointment is already cancelled.', 'yatoon-booking-system' ) ) );
        }

        $services = class_exists( 'YATOON_Manage_Service_Catalog' )
            ? YATOON_Manage_Service_Catalog::choices()
            : array();

        // The staff choices are calculated for each selected service and its
        // actual appointment window by ajax_get_manage_service_staff().
        $rows = $this->get_related_bookings( $booking, true );
        $current = array();
        foreach ( $rows as $row ) {
            $current[] = array(
                'booking_id'   => intval( $row->id ),
                'service_id'   => intval( $row->service_id ),
                'staff_id'     => intval( $row->staff_id ),
                'service_name' => (string) ( $row->service_name ?? '' ),
                'staff_name'   => (string) ( $row->staff_name ?? '' ),
                'option_id'    => class_exists( 'YATOON_Manage_Service_Catalog' ) ? YATOON_Manage_Service_Catalog::current_main_option_id( $row->id ) : 0,
            );
        }

        wp_send_json_success( array(
            'services' => array_values( (array) $services ),
            'current' => $current,
        ) );
    }

    /** Return staff who can perform each draft service and are free for its exact window. */
    public function ajax_get_manage_service_staff() {
        check_ajax_referer( 'yatoon_manage_booking', 'nonce' );
        if ( function_exists( 'yatoon_is_pro' ) && ! yatoon_is_pro() ) {
            wp_send_json_error( array( 'message' => __( 'This feature requires Yatoon Pro.', 'yatoon-booking-system' ) ) );
        }
        if ( function_exists( 'yatoon_public_rate_limit' ) ) {
            yatoon_public_rate_limit( 'manage_service_staff', 30, 10 );
        }
        global $wpdb;
        $token = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
        $booking = $this->get_booking_by_token( $token );
        if ( ! $booking ) {
            wp_send_json_error( array( 'message' => __( 'Invalid or expired link.', 'yatoon-booking-system' ) ) );
        }
        $booking = $this->refresh_external_status_if_needed( $booking );
        $rows = $this->get_related_bookings( $booking, true );
        if ( empty( $rows ) ) {
            wp_send_json_error( array( 'message' => __( 'This appointment is already cancelled.', 'yatoon-booking-system' ) ) );
        }
        $items_raw = isset( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : '';
        if ( ! is_string( $items_raw ) || strlen( $items_raw ) > 32768 ) {
            wp_send_json_error( array( 'message' => __( 'The service list is invalid. Please refresh and try again.', 'yatoon-booking-system' ) ) );
        }
        $items = json_decode( $items_raw, true );
        if ( ! is_array( $items ) || empty( $items ) || count( $items ) > 20 ) {
            wp_send_json_error( array( 'message' => __( 'Please choose at least one service.', 'yatoon-booking-system' ) ) );
        }
        $tz = $this->get_booking_timezone( $booking );
        $cursor = $this->parse_booking_datetime( $rows[0]->start_time, $tz );
        if ( ! $cursor ) {
            wp_send_json_error( array( 'message' => __( 'This booking has an invalid scheduled time.', 'yatoon-booking-system' ) ) );
        }

        $platform = $this->get_active_platform();
        $profiles_by_staff = array();
        $has_explicit_profile_assignments = false;
        $square_busy = array();
        if ( 'square' === $platform && class_exists( 'YATOON_Square_API' ) ) {
            $api = new YATOON_Square_API();
            $profiles = $api->get_team_member_booking_profiles();
            if ( is_wp_error( $profiles ) ) {
                wp_send_json_error( array( 'message' => __( 'Square staff availability could not be checked right now. Please try again.', 'yatoon-booking-system' ) ) );
            }
            foreach ( (array) ( $profiles['team_member_booking_profiles'] ?? array() ) as $profile ) {
                $profile_ids = array_map( 'strval', (array) ( $profile['service_variation_ids'] ?? array() ) );
                if ( $profile_ids ) { $has_explicit_profile_assignments = true;
                }
                $profiles_by_staff[ (string) ( $profile['team_member_id'] ?? '' ) ] = array_fill_keys( $profile_ids, true );
            }
            $day_start = ( clone $cursor )->setTime( 0, 0 )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
            $day_end = ( clone $cursor )->setTime( 23, 59, 59 )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
            $live_bookings = array();
            $live_cursor = null;
            $live_pages = 0;
            do {
                $live = $api->list_bookings( $day_start, $day_end, $live_cursor );
                if ( is_wp_error( $live ) ) {
                    wp_send_json_error( array( 'message' => __( 'Square staff availability could not be checked right now. Please try again.', 'yatoon-booking-system' ) ) );
                }
                $live_bookings = array_merge( $live_bookings, (array) ( $live['bookings'] ?? array() ) );
                $live_cursor = (string) ( $live['cursor'] ?? '' );
                ++$live_pages;
            } while ( $live_cursor && $live_pages < 10 );
            $own_square_ids = array_fill_keys( array_filter( array_map( static function ( $row ) {
 return (string) ( $row->square_booking_id ?? '' );
}, $rows ) ), true );
            foreach ( $live_bookings as $live_booking ) {
                if ( isset( $own_square_ids[ (string) ( $live_booking['id'] ?? '' ) ] ) || in_array( strtoupper( (string) ( $live_booking['status'] ?? '' ) ), array( 'CANCELLED_BY_CUSTOMER', 'CANCELLED_BY_SELLER', 'DECLINED', 'NO_SHOW' ), true ) || empty( $live_booking['start_at'] ) ) { continue;
                }
                try { $live_cursor = new DateTime( $live_booking['start_at'] );
} catch ( Exception $e ) { continue; }
                foreach ( (array) ( $live_booking['appointment_segments'] ?? array() ) as $segment ) {
                    $duration = max( 1, absint( $segment['duration_minutes'] ?? 0 ) );
                    $live_end = ( clone $live_cursor )->modify( "+{$duration} minutes" );
                    $square_staff_id = (string) ( $segment['team_member_id'] ?? '' );
                    if ( $square_staff_id ) { $square_busy[ $square_staff_id ][] = array( clone $live_cursor, $live_end );
                    }
                    $live_cursor = clone $live_end;
                }
            }
        }

        $active_by_id = array();
        foreach ( $rows as $row ) { $active_by_id[ absint( $row->id ) ] = $row;
        }
        $square_ids = array_values( array_unique( array_filter( array_map( static function ( $row ) {
            return ! empty( $row->square_booking_id ) ? (string) $row->square_booking_id : '';
        }, $rows ) ) ) );
        $is_split_square = 'square' === $platform && count( $square_ids ) > 1;
        $square_cursors = array();
        if ( $is_split_square ) {
            foreach ( $rows as $row ) {
                $source_id = (string) ( $row->square_booking_id ?? '' );
                if ( '' === $source_id || isset( $square_cursors[ $source_id ] ) ) { continue;
                }
                $source_start = $this->parse_booking_datetime( $row->start_time, $tz );
                if ( $source_start ) { $square_cursors[ $source_id ] = $source_start;
                }
            }
        }
        $result = array();
        foreach ( array_values( $items ) as $index => $item ) {
            $service = class_exists( 'YATOON_Manage_Service_Catalog' ) ? YATOON_Manage_Service_Catalog::resolve( absint( $item['service_id'] ?? 0 ), absint( $item['option_id'] ?? 0 ) ) : null;
            if ( ! $service ) {
                $result[] = array( 'index' => $index, 'staff' => array(), 'message' => __( 'Choose a valid service first.', 'yatoon-booking-system' ) );
                continue;
            }
            $old = $active_by_id[ absint( $item['booking_id'] ?? 0 ) ] ?? null;
            $source_id = (string) ( $old->square_booking_id ?? '' );
            $item_start = clone $cursor;
            if ( $is_split_square && $source_id && isset( $square_cursors[ $source_id ] ) ) {
                $item_start = clone $square_cursors[ $source_id ];
            }
            $end = ( clone $item_start )->modify( '+' . max( 1, absint( $service->duration_minutes ) ) . ' minutes' );
            if ( class_exists( 'YATOON_Change_Service_Safety' ) && ! YATOON_Change_Service_Safety::within_open_hours( $item_start, $end ) ) {
                $result[] = array( 'index' => $index, 'staff' => array(), 'message' => __( 'This service would go past business hours or overlap a break. Choose a shorter service, remove another service, or reschedule first.', 'yatoon-booking-system' ) );
                if ( $is_split_square && $source_id ) { $square_cursors[ $source_id ] = clone $end;
                } else { $cursor = clone $end;
                }
                continue;
            }
            $location_id = absint( $old->location_id ?? ( $rows[0]->location_id ?? 0 ) );
            if ( class_exists( 'YATOON_Change_Service_Safety' ) && ! YATOON_Change_Service_Safety::resources_available( absint( $service->id ), $item_start, $end, $rows, $location_id ) ) {
                $result[] = array( 'index' => $index, 'staff' => array(), 'message' => __( 'A required chair, room, or shared resource is already in use at this time. Choose another service or reschedule first.', 'yatoon-booking-system' ) );
                if ( $is_split_square && $source_id ) { $square_cursors[ $source_id ] = clone $end;
                } else { $cursor = clone $end;
                }
                continue;
            }
            $staff_rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT DISTINCT st.* FROM {$wpdb->prefix}yatoon_staff st
                 INNER JOIN {$wpdb->prefix}yatoon_staff_services ss ON ss.staff_id=st.id
                 WHERE st.is_active=1 AND st.is_bookable=1 AND ss.service_id=%d
                 ORDER BY st.sort_order ASC, st.name ASC",
                absint( $service->id )
            ) );
            if ( 'square' === $platform ) {
                $staff_rows = yatoon_db_get_results(
                    "SELECT * FROM {$wpdb->prefix}yatoon_staff
                     WHERE is_active=1 AND is_bookable=1
                     ORDER BY sort_order ASC, name ASC"
                );
            }
            $available = array();
            $window_variation = (string) ( $service->selected_option_square_id ?? '' );
            foreach ( (array) $staff_rows as $staff ) {
                // The Square context makes this list agree with what
                // ajax_change_services() will accept: an employee who is not
                // on shift, or who has an Event block, is never offered.
                if ( ! $this->staff_window_available( absint( $staff->id ), $item_start, $end, $rows, $this->square_window_context( $staff, $window_variation, 'square' === $platform ) ) ) { continue;
                }
                if ( 'square' === $platform ) {
                    $sq_staff = (string) ( $staff->square_id ?? '' );
                    $variation = $window_variation;
                    if ( ! $sq_staff || ! $variation ) { continue;
                    }
                    // Older/limited Square booking-profile responses can omit
                    // service_variation_ids. Treat an explicit non-empty list
                    // as authoritative, but do not turn missing metadata into
                    // a false "this employee cannot do the service" result.
                    $profile_variations = $profiles_by_staff[ $sq_staff ] ?? array();
                    $locally_assigned = $this->staff_can_do_service( absint( $staff->id ), absint( $service->id ) );
                    if ( $has_explicit_profile_assignments && ! isset( $profile_variations[ $variation ] ) ) { continue;
                    }
                    if ( ! $has_explicit_profile_assignments && ! $locally_assigned ) { continue;
                    }
                    $busy = false;
                    foreach ( (array) ( $square_busy[ $sq_staff ] ?? array() ) as $window ) {
                        $candidate_start = ( clone $item_start )->setTimezone( new DateTimeZone( 'UTC' ) );
                        $candidate_end = ( clone $end )->setTimezone( new DateTimeZone( 'UTC' ) );
                        if ( $window[0] < $candidate_end && $window[1] > $candidate_start ) { $busy = true;
break; }
                    }
                    if ( $busy ) { continue;
                    }
                    // list_bookings() above is the authoritative conflict set
                    // after excluding every Square booking in this customer
                    // group. search_availability() cannot express that
                    // exclusion and therefore falsely hid staff assigned to a
                    // companion booking that is being edited in the same save.
                }
                $available[] = array( 'id' => absint( $staff->id ), 'name' => (string) $staff->name );
            }
            $result[] = array(
                'index'   => $index,
                'staff'   => $available,
                'message' => $available ? '' : __( 'No qualified staff member is free for this service at that time. Choose another service or reschedule first.', 'yatoon-booking-system' ),
            );
            if ( $is_split_square && $source_id ) { $square_cursors[ $source_id ] = clone $end;
            } else { $cursor = clone $end;
            }
        }
        if ( 'square' === $platform && $this->square_openings_lookup_failed ) {
            wp_send_json_error( array( 'message' => __( 'Square staff availability could not be checked right now. Please try again.', 'yatoon-booking-system' ) ) );
        }
        wp_send_json_success( array( 'rows' => $result, 'source' => 'square' === $platform ? 'square_live' : 'local_live' ) );
    }

    public function ajax_change_services() {
        check_ajax_referer( 'yatoon_manage_booking', 'nonce' );
        if ( function_exists( 'yatoon_is_pro' ) && ! yatoon_is_pro() ) {
            wp_send_json_error( array( 'message' => __( 'This feature requires Yatoon Pro.', 'yatoon-booking-system' ) ) );
        }
        if ( function_exists( 'yatoon_public_rate_limit' ) ) {
            yatoon_public_rate_limit( 'manage_change_services', 6, 10 );
        }
        global $wpdb;

        $token   = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
        $booking = $this->get_booking_by_token( $token );
        if ( ! $booking ) {
            wp_send_json_error( array( 'message' => __( 'Invalid or expired link.', 'yatoon-booking-system' ) ) );
        }
        $booking = $this->refresh_external_status_if_needed( $booking );

        $change_lock = '';
        if ( class_exists( 'YATOON_Change_Service_Safety' ) ) {
            $change_lock = YATOON_Change_Service_Safety::lock_name( $booking );
            if ( ! YATOON_Change_Service_Safety::acquire( $change_lock ) ) {
                wp_send_json_error( array( 'message' => __( 'Another change is being processed for this appointment. Please wait a moment and try again.', 'yatoon-booking-system' ) ) );
            }
            register_shutdown_function( array( 'YATOON_Change_Service_Safety', 'release' ), $change_lock );
            $booking = $this->get_booking_by_token( $token );
            if ( ! $booking ) wp_send_json_error( array( 'message' => __( 'Invalid or expired link.', 'yatoon-booking-system' ) ) );
        }

        $rows = $this->get_related_bookings( $booking, true );
        if ( empty( $rows ) ) {
            wp_send_json_error( array( 'message' => __( 'This appointment is already cancelled.', 'yatoon-booking-system' ) ) );
        }
        // Capture the original variation before any external/local save can
        // replace yatoon_booking_options. The old email summary must describe
        // what the customer booked, not the newly saved option.
        if ( class_exists( 'YATOON_Manage_Service_Catalog' ) ) {
            foreach ( $rows as $row ) {
                $old_option_id = YATOON_Manage_Service_Catalog::current_main_option_id( absint( $row->id ?? 0 ) );
                $old_service = $old_option_id
                    ? YATOON_Manage_Service_Catalog::resolve( absint( $row->service_id ?? 0 ), $old_option_id )
                    : null;
                $row->change_service_old_option_name = $old_service && ! empty( $old_service->selected_option_name )
                    ? (string) $old_service->selected_option_name
                    : '';
            }
        }

        $local_tz = $this->get_booking_timezone( $booking );
        $start_dt = $this->parse_booking_datetime( $rows[0]->start_time, $local_tz );
        if ( ! $start_dt ) {
            wp_send_json_error( array( 'message' => __( 'This booking has an invalid scheduled time.', 'yatoon-booking-system' ) ) );
        }

        foreach ( $rows as $row ) {
            $policy_error = YATOON_Change_Service_Safety::cancellation_error( $row, 'change' );
            if ( is_wp_error( $policy_error ) ) wp_send_json_error( array( 'message' => $policy_error->get_error_message() ) );
        }

        $platform = $this->get_active_platform();

        // 4.6.1: changing services changes the appointment's duration, which
        // means it claims (or frees) calendar time. The per-appointment change
        // lock above only stops two edits to the SAME booking; it shares no
        // namespace with the day lock every other write path uses, so a service
        // change could still race a new booking for the freed/claimed minutes.
        // Locking the appointment's calendar day puts this path in the same
        // serialization domain as create_booking, REST and the staff portal.
        $day_locks = class_exists( 'YATOON_Booking_Lock' )
            ? YATOON_Booking_Lock::acquire( $start_dt )
            : array();
        if ( false === $day_locks ) {
            if ( $change_lock && class_exists( 'YATOON_Change_Service_Safety' ) ) {
                YATOON_Change_Service_Safety::release( $change_lock );
            }
            wp_send_json_error( YATOON_Booking_Lock::failure_details() );
        }
        if ( $day_locks ) {
            // Shutdown release keeps this correct across the ~20 exit points
            // this handler already has, without threading a release into each.
            register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $day_locks );
        }

        $items_raw = isset( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : '';
        if ( is_string( $items_raw ) && strlen( $items_raw ) > 32768 ) {
            wp_send_json_error( array( 'message' => __( 'Too many services were submitted. Please refresh and try again.', 'yatoon-booking-system' ) ) );
        }
        $items = is_string( $items_raw ) ? json_decode( $items_raw, true ) : $items_raw;
        if ( ! is_array( $items ) || empty( $items ) ) {
            wp_send_json_error( array( 'message' => __( 'Please choose at least one service.', 'yatoon-booking-system' ) ) );
        }
        if ( count( $items ) > 20 ) {
            wp_send_json_error( array( 'message' => __( 'Too many services were submitted. Please refresh and try again.', 'yatoon-booking-system' ) ) );
        }

        $active_by_id = array();
        foreach ( $rows as $row ) {
            $active_by_id[ intval( $row->id ) ] = $row;
        }

        $requested = array();
        foreach ( $items as $item ) {
            $booking_id = absint( $item['booking_id'] ?? 0 );
            $service_id = absint( $item['service_id'] ?? 0 );
            $option_id  = absint( $item['option_id'] ?? 0 );
            $staff_id   = absint( $item['staff_id'] ?? 0 );
            if ( ! $service_id ) {
                continue;
            }
            if ( $booking_id && ! isset( $active_by_id[ $booking_id ] ) ) {
                continue;
            }
            $requested[] = array(
                'booking_id' => $booking_id,
                'service_id' => $service_id,
                'option_id'  => $option_id,
                'staff_id'   => $staff_id,
            );
        }

        if ( empty( $requested ) ) {
            wp_send_json_error( array( 'message' => __( 'Please choose at least one service.', 'yatoon-booking-system' ) ) );
        }

        $square_ids = array_values( array_unique( array_filter( array_map( static function ( $row ) {
            return ! empty( $row->square_booking_id ) ? (string) $row->square_booking_id : '';
        }, $rows ) ) ) );
        $is_split_square = $platform === 'square' && count( $square_ids ) > 1;

        $prepared = array();
        $cursor = clone $start_dt;
        $square_cursors = array();
        if ( $is_split_square ) {
            foreach ( $rows as $row ) {
                $source_id = (string) ( $row->square_booking_id ?? '' );
                if ( '' === $source_id || isset( $square_cursors[ $source_id ] ) ) { continue;
                }
                $source_start = $this->parse_booking_datetime( $row->start_time, $local_tz );
                if ( $source_start ) { $square_cursors[ $source_id ] = $source_start;
                }
            }
        }
        foreach ( $requested as $idx => $request_item ) {
            $service = class_exists( 'YATOON_Manage_Service_Catalog' )
                ? YATOON_Manage_Service_Catalog::resolve( $request_item['service_id'], $request_item['option_id'] )
                : $this->get_active_service( $request_item['service_id'] );
            if ( ! $service ) {
                wp_send_json_error( array( 'message' => __( 'One of the selected services is no longer available.', 'yatoon-booking-system' ) ) );
            }

            $existing = $request_item['booking_id'] ? $active_by_id[ $request_item['booking_id'] ] : null;
            if ( $is_split_square && ! $existing ) {
                YATOON_Change_Service_Safety::release( $change_lock );
                wp_send_json_error( array( 'message' => __( 'Add new services separately for this multi-staff appointment. Existing services can still be replaced here.', 'yatoon-booking-system' ) ) );
            }
            $entry_start = clone $cursor;
            if ( $is_split_square && $existing ) {
                $source_id = (string) ( $existing->square_booking_id ?? '' );
                if ( $source_id && isset( $square_cursors[ $source_id ] ) ) { $entry_start = clone $square_cursors[ $source_id ];
                }
            }
            $duration = max( 1, intval( $service->duration_minutes ) );
            $end = ( clone $entry_start )->modify( "+{$duration} minutes" );
            $requested_staff_id = absint( $request_item['staff_id'] ?? 0 );
            $preferred_staff_id = $requested_staff_id ?: ( $existing ? intval( $existing->staff_id ) : 0 );

            $prepared[] = array(
                'booking_id' => intval( $request_item['booking_id'] ),
                'service'    => $service,
                'option_id'  => absint( $service->selected_option_id ?? 0 ),
                'staff'      => null,
                'requested_staff_id' => $requested_staff_id,
                'preferred_staff_id' => $preferred_staff_id,
                'start'      => clone $entry_start,
                'end'        => $end,
                'order'      => $idx,
                'location_id'=> absint( $existing->location_id ?? ( $rows[0]->location_id ?? 0 ) ),
                'source_square_booking_id' => (string) ( $existing->square_booking_id ?? '' ),
                'square_booking_id'        => (string) ( $existing->square_booking_id ?? '' ),
            );
            if ( $is_split_square && ! empty( $source_id ) ) { $square_cursors[ $source_id ] = clone $end;
            } else { $cursor = clone $end;
            }
        }

        $prepared = $this->assign_staff_to_prepared_services( $prepared, $rows, 'square' === $platform );
        if ( is_wp_error( $prepared ) ) {
            YATOON_Change_Service_Safety::release( $change_lock );
            wp_send_json_error( array( 'message' => $prepared->get_error_message() ) );
        }

        if ( class_exists( 'YATOON_Change_Service_Safety' ) ) {
            $safety = YATOON_Change_Service_Safety::validate_prepared( $prepared, $rows, $platform );
            if ( is_wp_error( $safety ) ) {
                YATOON_Change_Service_Safety::release( $change_lock );
                wp_send_json_error( array( 'message' => $safety->get_error_message() ) );
            }
        }

        if ( 'local' === $platform && $this->services_change_is_noop( $prepared, $rows ) ) {
            YATOON_Change_Service_Safety::release( $change_lock );
            wp_send_json_success( array( 'message' => __( 'Your appointment services are already up to date.', 'yatoon-booking-system' ), 'status' => 'unchanged' ) );
        }

        $square_booking_id_for_save = '';
        $applied_square_plans = array();

        if ( $platform === 'square' && ! empty( $square_ids ) ) {
            if ( count( $square_ids ) > 1 ) {
                $rows_by_square = array();
                foreach ( $rows as $row ) { $rows_by_square[ (string) $row->square_booking_id ][] = $row;
                }
                $prepared_by_square = array();
                foreach ( $prepared as $entry ) {
                    $source_id = (string) ( $entry['source_square_booking_id'] ?? '' );
                    if ( $source_id === '' || ! isset( $rows_by_square[ $source_id ] ) ) {
                        YATOON_Change_Service_Safety::release( $change_lock );
                        wp_send_json_error( array( 'message' => __( 'This service could not be matched to its Square appointment. Please refresh and try again.', 'yatoon-booking-system' ) ) );
                    }
                    $prepared_by_square[ $source_id ][] = $entry;
                }
                $changed_square_ids = array();
                foreach ( $prepared_by_square as $source_id => $source_prepared ) {
                    if ( ! $this->services_change_is_noop( $source_prepared, $rows_by_square[ $source_id ] ) ) { $changed_square_ids[] = $source_id;
                    }
                }
                if ( empty( $changed_square_ids ) ) {
                    YATOON_Change_Service_Safety::release( $change_lock );
                    wp_send_json_success( array( 'message' => __( 'Your appointment services are already up to date.', 'yatoon-booking-system' ), 'status' => 'unchanged' ) );
                }
                // Square has no transaction spanning multiple booking IDs.
                // Prepare and validate every child first, then apply them as a
                // single customer action. If a later update fails, restore all
                // attempted children before touching the local database.
                $change_plans = array();
                foreach ( $changed_square_ids as $changed_square_id ) {
                    $changed_rows = $rows_by_square[ $changed_square_id ];
                    $changed_start = $prepared_by_square[ $changed_square_id ][0]['start'] ?? null;
                    $prepared_plan = $changed_start instanceof DateTime
                        ? $this->sync_square_changed_services( $changed_square_id, $prepared_by_square[ $changed_square_id ], $changed_start, $changed_rows, false, $changed_square_ids )
                        : new WP_Error( 'invalid_square_start', __( 'This Square appointment has an invalid start time.', 'yatoon-booking-system' ) );
                    if ( is_wp_error( $prepared_plan ) || empty( $prepared_plan['plan'] ) ) {
                        YATOON_Change_Service_Safety::release( $change_lock );
                        wp_send_json_error( array( 'message' => is_wp_error( $prepared_plan ) ? $prepared_plan->get_error_message() : __( 'Square could not prepare this appointment change. Nothing was changed.', 'yatoon-booking-system' ) ) );
                    }
                    $change_plans[] = $prepared_plan['plan'];
                }

                foreach ( $change_plans as $plan ) {
                    $sync_result = $this->apply_square_change_plan( $plan );
                    if ( is_wp_error( $sync_result ) ) {
                        $rollback_ok = true;
                        // A transport failure may have committed even when
                        // verification also failed, so restore that attempted
                        // child too. A definite Square rejection/version
                        // conflict must not overwrite a newer external edit.
                        $error_data = (array) $sync_result->get_error_data();
                        $rollback_plans = ! empty( $error_data['ambiguous'] )
                            ? array_merge( $applied_square_plans, array( $plan ) )
                            : $applied_square_plans;
                        foreach ( array_reverse( $rollback_plans ) as $rollback_plan ) {
                            if ( ! $this->rollback_square_change_plan( $rollback_plan ) ) { $rollback_ok = false;
                            }
                        }
                        if ( ! $rollback_ok ) {
                            $this->save_change_request_and_notify( $booking, $rows, $prepared, $sync_result->get_error_message() );
                            YATOON_Change_Service_Safety::release( $change_lock );
                            wp_send_json_error( array( 'message' => __( 'Square may have partially changed this appointment and automatic recovery could not be confirmed. The salon has been notified; please do not retry.', 'yatoon-booking-system' ) ) );
                        }
                        YATOON_Change_Service_Safety::release( $change_lock );
                        wp_send_json_error( array( 'message' => __( 'Square could not update every part of this appointment. The original appointment was restored and nothing was changed locally.', 'yatoon-booking-system' ) ) );
                    }
                    $applied_square_plans[] = $plan;
                }
            } else {
                if ( $this->services_change_is_noop( $prepared, $rows ) ) {
                    YATOON_Change_Service_Safety::release( $change_lock );
                    wp_send_json_success( array(
                        'message' => __( 'Your appointment services are already up to date.', 'yatoon-booking-system' ),
                        'status'  => 'unchanged',
                    ) );
                }
                $square_booking_id_for_save = $square_ids[0];
                $sync_result = $this->sync_square_changed_services( $square_ids[0], $prepared, $start_dt, $rows );
                if ( is_wp_error( $sync_result ) ) {
                    if ( $sync_result->get_error_code() === 'square_update_failed' ) {
                        $this->save_change_request_and_notify( $booking, $rows, $prepared, $sync_result->get_error_message() );
                        YATOON_Change_Service_Safety::release( $change_lock );
                        wp_send_json_success( array(
                            'message' => __( 'Your change request has been sent. The salon will confirm the update shortly.', 'yatoon-booking-system' ),
                            'status'  => 'request_sent',
                        ) );
                    }
                    YATOON_Change_Service_Safety::release( $change_lock );
                    wp_send_json_error( array( 'message' => $sync_result->get_error_message() ) );
                }
                if ( is_array( $sync_result ) && ! empty( $sync_result['square_booking_id'] ) ) {
                    $square_booking_id_for_save = (string) $sync_result['square_booking_id'];
                }
                foreach ( $prepared as &$prepared_entry ) { $prepared_entry['square_booking_id'] = $square_booking_id_for_save;
                }
                unset( $prepared_entry );
            }
        } elseif ( $platform === 'vagaro' && ! empty( $square_ids ) ) {
            wp_send_json_error( array(
                'message' => __( 'Changing services for Vagaro appointments is not available online yet. Please contact us for help.', 'yatoon-booking-system' ),
            ) );
        }

        // Re-check immediately before the local write. This closes the window
        // between the first availability lookup and saving the changed rows.
        if ( class_exists( 'YATOON_Change_Service_Safety' ) ) {
            $safety = YATOON_Change_Service_Safety::validate_prepared( $prepared, $rows, $platform );
            if ( is_wp_error( $safety ) ) {
                foreach ( array_reverse( $applied_square_plans ) as $rollback_plan ) {
                    $this->rollback_square_change_plan( $rollback_plan );
                }
                YATOON_Change_Service_Safety::release( $change_lock );
                wp_send_json_error( array( 'message' => $safety->get_error_message() ) );
            }
        }

        $this->save_changed_service_rows( $booking, $rows, $prepared, ( $platform === 'square' && ! empty( $square_booking_id_for_save ) ) ? $square_booking_id_for_save : '' );
        $verify_result = $this->verify_changed_service_rows( $prepared );
        if ( is_wp_error( $verify_result ) ) {
            if ( class_exists( 'YATOON_Change_Service_Safety' ) ) {
                YATOON_Change_Service_Safety::release( $change_lock );
            }
            wp_send_json_error( array( 'message' => $verify_result->get_error_message() ) );
        }

        if ( class_exists( 'YATOON_Change_Service_Safety' ) ) {
            YATOON_Change_Service_Safety::release( $change_lock );
        }

        $email_status = $this->notify_completed_service_change( $booking, $rows, $prepared );
        $change_lines = $this->format_change_request_lines( $rows, $prepared );

        wp_send_json_success( array(
            'message' => __( 'Your appointment services have been updated.', 'yatoon-booking-system' ),
            'status' => 'updated',
            'summary' => array_values( $change_lines['new'] ),
            'email_status' => $email_status,
        ) );
    }

    private function services_change_is_noop( array $prepared, array $old_rows ) {
        if ( count( $prepared ) !== count( $old_rows ) ) {
            return false;
        }

        $old_by_id = array();
        foreach ( $old_rows as $old_row ) {
            $old_by_id[ intval( $old_row->id ) ] = $old_row;
        }

        foreach ( $prepared as $entry ) {
            $booking_id = intval( $entry['booking_id'] ?? 0 );
            if ( ! $booking_id || ! isset( $old_by_id[ $booking_id ] ) ) {
                return false;
            }

            $old_row = $old_by_id[ $booking_id ];
            if (
                intval( $old_row->service_id ) !== intval( $entry['service']->id )
                || intval( $old_row->staff_id ) !== intval( $entry['staff']->id )
                || ( class_exists( 'YATOON_Manage_Service_Catalog' )
                    && YATOON_Manage_Service_Catalog::current_main_option_id( $booking_id ) !== absint( $entry['option_id'] ?? 0 ) )
            ) {
                return false;
            }
        }

        return true;
    }

    private function find_staff_for_service_window( $service_id, DateTime $start, DateTime $end, array $group_rows, $preferred_staff_id = 0, $strict_preferred = false, $allow_square_preferred = false, $variation_id = '' ) {
        $candidates = $this->staff_candidates_for_service_window( $service_id, $start, $end, $group_rows, $preferred_staff_id, $strict_preferred, $allow_square_preferred, $variation_id );
        return $candidates ? $candidates[0] : null;
    }

    /** Return every qualified/free candidate, preserving the preferred employee first. */
    private function staff_candidates_for_service_window( $service_id, DateTime $start, DateTime $end, array $group_rows, $preferred_staff_id = 0, $strict_preferred = false, $allow_square_preferred = false, $variation_id = '' ) {
        global $wpdb;

        $allowed_square_staff = $allow_square_preferred ? $this->square_staff_ids_for_variation( $variation_id ) : null;
        $is_eligible = function ( $staff ) use ( $allowed_square_staff, $service_id ) {
            if ( is_array( $allowed_square_staff ) ) { return isset( $allowed_square_staff[ (string) ( $staff->square_id ?? '' ) ] );
            }
            return $this->staff_can_do_service( absint( $staff->id ?? 0 ), $service_id );
        };
        $candidates = array();
        if ( $preferred_staff_id ) {
            $preferred = yatoon_db_get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}yatoon_staff WHERE id = %d AND is_active = 1 AND is_bookable = 1 LIMIT 1",
                $preferred_staff_id
            ) );
            if ( $preferred && $is_eligible( $preferred ) ) {
                $candidates[] = $preferred;
            }
        }

        if ( $strict_preferred ) {
            if ( empty( $candidates ) ) {
                return array();
            }
            $preferred = $candidates[0];
            return $this->staff_window_available( intval( $preferred->id ), $start, $end, $group_rows, $this->square_window_context( $preferred, $variation_id, $allow_square_preferred ) ) ? array( $preferred ) : array();
        }

        $assigned = yatoon_db_get_results( $wpdb->prepare(
            "SELECT st.* FROM {$wpdb->prefix}yatoon_staff st
             INNER JOIN {$wpdb->prefix}yatoon_staff_services ss ON st.id = ss.staff_id
             WHERE st.is_active = 1 AND st.is_bookable = 1 AND ss.service_id = %d
             ORDER BY st.sort_order ASC, st.name ASC",
            absint( $service_id )
        ) );
        foreach ( (array) $assigned as $staff ) {
            if ( ( ! $preferred_staff_id || intval( $staff->id ) !== intval( $preferred_staff_id ) ) && $is_eligible( $staff ) ) {
                $candidates[] = $staff;
            }
        }

        if ( empty( $candidates ) ) {
            $fallback = yatoon_db_get_results(
                "SELECT * FROM {$wpdb->prefix}yatoon_staff WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC"
            );
            foreach ( (array) $fallback as $staff ) { if ( $is_eligible( $staff ) ) { $candidates[] = $staff;
            }
            }
        }

        $seen = array();
        $available = array();
        foreach ( (array) $candidates as $staff ) {
            if ( isset( $seen[ intval( $staff->id ) ] ) ) {
                continue;
            }
            $seen[ intval( $staff->id ) ] = true;
            if ( $this->staff_window_available( intval( $staff->id ), $start, $end, $group_rows, $this->square_window_context( $staff, $variation_id, $allow_square_preferred ) ) ) {
                $available[] = $staff;
            }
        }

        return $available;
    }

    /**
     * Assign all Any-staff services together instead of independently choosing
     * the first candidate for every row. The most constrained service is
     * assigned first and backtracking finds a non-overlapping combination.
     */
    private function assign_staff_to_prepared_services( array $prepared, array $group_rows, $square_mode = false ) {
        $candidate_sets = array();
        foreach ( $prepared as $index => $entry ) {
            $service = $entry['service'];
            $requested_staff_id = absint( $entry['requested_staff_id'] ?? 0 );
            $preferred_staff_id = $requested_staff_id ?: absint( $entry['preferred_staff_id'] ?? 0 );
            $candidates = $this->staff_candidates_for_service_window(
                absint( $service->id ?? 0 ),
                $entry['start'],
                $entry['end'],
                $group_rows,
                $preferred_staff_id,
                $requested_staff_id > 0,
                $square_mode,
                (string) ( $service->selected_option_square_id ?? '' )
            );
            if ( empty( $candidates ) ) {
                if ( $square_mode && $this->square_openings_lookup_failed ) {
                    return new WP_Error( 'square_availability_check_failed', __( 'Square could not confirm employee availability right now, so nothing was changed. Please try again in a moment.', 'yatoon-booking-system' ) );
                }
                return new WP_Error( 'no_staff_for_service', sprintf(
                    /* translators: %s: Service name. */
                    __( 'No available staff can take %s at the current appointment time. Please reschedule first or contact us for help.', 'yatoon-booking-system' ),
                    (string) ( $service->name ?? '' )
                ) );
            }
            $candidate_sets[ $index ] = $candidates;
        }

        $assigned = class_exists( 'YATOON_Change_Service_Safety' )
            ? YATOON_Change_Service_Safety::choose_staff_assignment( $prepared, $candidate_sets )
            : false;
        if ( false === $assigned ) {
            return new WP_Error( 'staff_assignment_conflict', __( 'The selected services cannot be covered by the available staff at the same time. Choose a specific employee for one service, shorten the services, or reschedule.', 'yatoon-booking-system' ) );
        }
        foreach ( $assigned as $index => $staff ) { $prepared[ $index ]['staff'] = $staff;
        }
        return $prepared;
    }

    private function staff_can_do_service( $staff_id, $service_id ) {
        global $wpdb;
        $assigned = yatoon_db_get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}yatoon_staff_services WHERE staff_id = %d AND service_id = %d LIMIT 1",
            absint( $staff_id ),
            absint( $service_id )
        ) );
        return (bool) $assigned;
    }

    /** One Square client per request so SearchAvailability answers are reused. */
    private $manage_square_api_instance = null;

    /** variation|Y-m-d => [team_member_id => [[startTs, endTs], ...]] (null = Square could not answer). */
    private $square_day_openings_cache = array();

    /** True once a Square openings lookup failed, so callers can say so instead of "nobody is free". */
    private $square_openings_lookup_failed = false;

    private function manage_square_api() {
        if ( ! class_exists( 'YATOON_Square_API' ) ) {
            return null;
        }
        if ( null === $this->manage_square_api_instance ) {
            $this->manage_square_api_instance = new YATOON_Square_API();
        }
        return $this->manage_square_api_instance;
    }

    /** Build the Square context staff_window_available() needs, or null outside Square mode. */
    private function square_window_context( $staff, $variation_id, $square_mode ) {
        if ( ! $square_mode ) {
            return null;
        }
        return array(
            'staff_square_id' => (string) ( $staff->square_id ?? '' ),
            'variation_id'    => (string) $variation_id,
        );
    }

    /**
     * Openings Square itself would offer for one service variation across the
     * local day, grouped by team member.
     *
     * This is the only source that knows a team member's Square working hours
     * and their personal "Event" / blocked-time entries. ListBookings - which
     * this path relied on before - returns appointments only, so an employee
     * whose shift starts in the afternoon, or who blocked the day out, looked
     * completely free and could be handed a service. That is how a second
     * service on one appointment ended up on an employee who was not working
     * yet.
     *
     * @param string   $variation_id Square service variation (catalog) ID.
     * @param DateTime $day_local    Any moment inside the local day to inspect.
     * @return array<string,array<int,array{0:int,1:int}>>|null Null when Square could not answer.
     */
    private function square_variation_day_openings( $variation_id, DateTime $day_local ) {
        $variation_id = (string) $variation_id;
        if ( '' === $variation_id ) {
            return null;
        }
        $cache_key = $variation_id . '|' . $day_local->format( 'Y-m-d' );
        if ( array_key_exists( $cache_key, $this->square_day_openings_cache ) ) {
            return $this->square_day_openings_cache[ $cache_key ];
        }

        $api = $this->manage_square_api();
        if ( ! $api ) {
            $this->square_day_openings_cache[ $cache_key ] = null;
            return null;
        }

        $day_start = ( clone $day_local )->setTime( 0, 0, 0 );
        $day_end   = ( clone $day_local )->setTime( 23, 59, 59 );
        $response  = $api->search_availability(
            $variation_id,
            $day_start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
            $day_end->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' )
        );
        if ( is_wp_error( $response ) || ! isset( $response['availabilities'] ) || ! empty( $response['errors'] ) ) {
            $this->square_openings_lookup_failed           = true;
            $this->square_day_openings_cache[ $cache_key ] = null;
            if ( function_exists( 'yatoon_safe_log' ) ) {
                yatoon_safe_log( 'Yatoon manage: Square openings lookup failed for variation ' . $variation_id . ' on ' . $day_local->format( 'Y-m-d' ) );
            }
            return null;
        }

        $openings = array();
        foreach ( (array) $response['availabilities'] as $availability ) {
            if ( empty( $availability['start_at'] ) ) {
                continue;
            }
            try {
                $segment_start = new DateTimeImmutable( $availability['start_at'] );
            } catch ( Exception $e ) {
                continue;
            }
            // Square reports an opening once per candidate employee together
            // with the segment chain it would create, so walk the chain and
            // record the window each employee would actually occupy.
            foreach ( (array) ( $availability['appointment_segments'] ?? array() ) as $segment ) {
                $duration    = max( 1, absint( $segment['duration_minutes'] ?? 0 ) );
                $segment_end = $segment_start->modify( "+{$duration} minutes" );
                $team_member = (string) ( $segment['team_member_id'] ?? '' );
                if ( '' !== $team_member ) {
                    $openings[ $team_member ][] = array( $segment_start->getTimestamp(), $segment_end->getTimestamp() );
                }
                $segment_start = $segment_end;
            }
        }

        $this->square_day_openings_cache[ $cache_key ] = $openings;
        return $openings;
    }

    /**
     * Whether Square would actually let this employee work this exact window.
     *
     * Square hides the opening the customer's own appointment is sitting on, so
     * the windows this booking group already holds for the same employee are
     * added back before the coverage test. That keeps "swap my service, same
     * employee" working while still refusing an employee who is off shift or
     * has blocked the time out in Square.
     */
    private function square_staff_window_is_workable( $staff_id, $staff_square_id, $variation_id, DateTime $start, DateTime $end, array $group_rows ) {
        $staff_square_id = (string) $staff_square_id;
        $variation_id    = (string) $variation_id;
        if ( '' === $staff_square_id || '' === $variation_id ) {
            // Nothing to verify against. Keep the previous behaviour rather
            // than rejecting every candidate over missing Square metadata;
            // creation still refuses a service with no Square variation.
            return true;
        }

        $openings = $this->square_variation_day_openings( $variation_id, $start );
        if ( null === $openings ) {
            return false;
        }

        $windows = isset( $openings[ $staff_square_id ] ) ? $openings[ $staff_square_id ] : array();
        foreach ( $group_rows as $row ) {
            if ( intval( $row->staff_id ?? 0 ) !== intval( $staff_id ) ) {
                continue;
            }
            $own_start = $this->parse_booking_datetime( (string) ( $row->start_time ?? '' ), $start->getTimezone() );
            $own_end   = $this->parse_booking_datetime( (string) ( $row->end_time ?? '' ), $start->getTimezone() );
            if ( $own_start && $own_end ) {
                $windows[] = array( $own_start->getTimestamp(), $own_end->getTimestamp() );
            }
        }

        return self::square_openings_cover_window( $windows, $start->getTimestamp(), $end->getTimestamp() );
    }

    /** Whether overlapping/adjacent windows cover the requested interval with no gap. */
    private static function square_openings_cover_window( array $windows, $required_start, $required_end ) {
        if ( empty( $windows ) || $required_end <= $required_start ) {
            return false;
        }
        usort( $windows, static function ( $left, $right ) {
            return $left[0] <=> $right[0];
        } );
        $covered_until = $required_start;
        foreach ( $windows as $window ) {
            if ( ! isset( $window[0], $window[1] ) || $window[1] <= $covered_until ) {
                continue;
            }
            if ( $window[0] > $covered_until ) {
                break;
            }
            $covered_until = max( $covered_until, $window[1] );
            if ( $covered_until >= $required_end ) {
                return true;
            }
        }
        return false;
    }

    private function staff_window_available( $staff_id, DateTime $start, DateTime $end, array $group_rows, $square_ctx = null ) {
        global $wpdb;
        $group_ids = array_map( static function ( $row ) {
            return intval( $row->id );
        }, $group_rows );
        $exclude_sql = '';
        if ( ! empty( $group_ids ) ) {
            $exclude_sql = ' AND id NOT IN (' . implode( ',', array_map( 'intval', $group_ids ) ) . ')';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }

        $conflict = yatoon_db_get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}yatoon_bookings
             WHERE staff_id = %d
               AND LOWER(COALESCE(status,'')) NOT IN ('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','canceled_by_customer','canceled_by_seller','declined','no_show')
               AND start_time < %s
               AND end_time > %s
               {$exclude_sql}
             LIMIT 1",
            absint( $staff_id ),
            $end->format( 'Y-m-d H:i:s' ),
            $start->format( 'Y-m-d H:i:s' )
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        if ( $conflict ) {
            return false;
        }

        // A staff member with zero other bookings on a given day is trivially
        // "available" by the check above alone, even if they simply don't
        // work that day (time off, day off, etc.). The real booking form
        // already excludes staff on time off via YATOON_Business_Hours; this
        // path must use the same check, or Change Services can silently
        // hand a service to someone who isn't scheduled to work at all.
        if ( class_exists( 'YATOON_Business_Hours' ) ) {
            $local_tz = $start->getTimezone();
            if ( YATOON_Business_Hours::has_staff_time_off_conflict( $staff_id, $start, $end, $local_tz ) ) {
                return false;
            }
        }

        // In Square mode Square owns the calendar: shift hours and personal
        // "Event" blocks live there and none of the checks above can see them.
        // Without this an employee who is off shift passes every local test
        // (no local booking, no local time-off rule) and still gets the service.
        if ( is_array( $square_ctx ) && ! $this->square_staff_window_is_workable(
            $staff_id,
            $square_ctx['staff_square_id'] ?? '',
            $square_ctx['variation_id'] ?? '',
            $start,
            $end,
            $group_rows
        ) ) {
            return false;
        }

        return true;
    }

    private function format_change_request_lines( array $old_rows, array $prepared ) {
        $old_lines = array();
        foreach ( array_values( $old_rows ) as $idx => $row ) {
            $old_service_name = (string) ( $row->service_name ?? '-' );
            if ( ! empty( $row->change_service_old_option_name ) ) {
                $old_service_name .= ' - ' . $row->change_service_old_option_name;
            }
            $old_lines[] = sprintf(
                '%d. %s - %s (%s - %s)',
                $idx + 1,
                $old_service_name,
                $row->staff_name ?? '-',
                $row->start_time ?? '',
                $row->end_time ?? ''
            );
        }

        $new_lines = array();
        foreach ( array_values( $prepared ) as $idx => $entry ) {
            $new_service_name = (string) ( $entry['service']->name ?? '-' );
            if ( ! empty( $entry['service']->selected_option_name ) ) {
                $new_service_name .= ' - ' . $entry['service']->selected_option_name;
            }
            $new_lines[] = sprintf(
                '%d. %s - %s (%s - %s)',
                $idx + 1,
                $new_service_name,
                $entry['staff']->name ?? '-',
                $entry['start']->format( 'Y-m-d H:i:s' ),
                $entry['end']->format( 'Y-m-d H:i:s' )
            );
        }

        return array(
            'old' => $old_lines,
            'new' => $new_lines,
        );
    }

    private function ensure_change_requests_table() {
        global $wpdb;
        return $wpdb->prefix . 'yatoon_change_requests';
    }

    private function save_change_request_and_notify( $booking, array $old_rows, array $prepared, $error_message = '' ) {
        global $wpdb;

        $table = $this->ensure_change_requests_table();
        $lines = $this->format_change_request_lines( $old_rows, $prepared );

        $old_data = array_map( static function ( $row ) {
            return array(
                'booking_id' => intval( $row->id ),
                'service_id' => intval( $row->service_id ),
                'service'    => (string) ( $row->service_name ?? '' ),
                'staff_id'   => intval( $row->staff_id ),
                'staff'      => (string) ( $row->staff_name ?? '' ),
                'start_time' => (string) ( $row->start_time ?? '' ),
                'end_time'   => (string) ( $row->end_time ?? '' ),
            );
        }, $old_rows );

        $requested_data = array_map( static function ( $entry ) {
            return array(
                'booking_id' => intval( $entry['booking_id'] ?? 0 ),
                'service_id' => intval( $entry['service']->id ?? 0 ),
                'service'    => (string) ( $entry['service']->name ?? '' ),
                'staff_id'   => intval( $entry['staff']->id ?? 0 ),
                'staff'      => (string) ( $entry['staff']->name ?? '' ),
                'start_time' => $entry['start']->format( 'Y-m-d H:i:s' ),
                'end_time'   => $entry['end']->format( 'Y-m-d H:i:s' ),
            );
        }, $prepared );

        yatoon_db_insert(
            $table,
            array(
                'booking_id'        => intval( $booking->id ),
                'group_booking_id'  => (string) ( $booking->group_booking_id ?? '' ),
                'square_booking_id' => (string) ( $booking->square_booking_id ?? '' ),
                'customer_name'     => (string) ( $booking->customer_name ?? '' ),
                'customer_email'    => (string) ( $booking->customer_email ?? '' ),
                'customer_phone'    => (string) ( $booking->customer_phone ?? '' ),
                'request_type'      => 'change_services',
                'status'            => 'pending',
                'old_data'          => wp_json_encode( $old_data ),
                'requested_data'    => wp_json_encode( $requested_data ),
                'error_message'     => (string) $error_message,
                'created_at'        => current_time( 'mysql' ),
            ),
            array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
        );

        $request_id = intval( $wpdb->insert_id );
        $this->notify_admin_change_request( $booking, $lines, $error_message, $request_id );
        return $request_id;
    }

    private function notify_admin_change_request( $booking, array $lines, $error_message = '', $request_id = 0 ) {
        $admin_email   = get_option( 'yatoon_contact_email', get_option( 'admin_email' ) );
        $business_name = get_option( 'yatoon_business_name', get_bloginfo( 'name' ) );
        $subject = sprintf( '[%s] Appointment Change Request #%d', $business_name, intval( $request_id ) );
        $body = sprintf(
            "A customer requested a service/staff change, but Square could not update the appointment automatically.\n\nCustomer: %s\nEmail: %s\nPhone: %s\nSquare Booking ID: %s\nLocal Booking ID: %s\n\nCurrent appointment:\n%s\n\nRequested change:\n%s\n\nSquare response:\n%s\n\nPlease edit this appointment manually in Square and confirm with the customer.",
            $booking->customer_name ?? '',
            $booking->customer_email ?? '',
            $booking->customer_phone ?? '',
            $booking->square_booking_id ?? '',
            $booking->id ?? '',
            implode( "\n", (array) ( $lines['old'] ?? array() ) ),
            implode( "\n", (array) ( $lines['new'] ?? array() ) ),
            $error_message ?: 'N/A'
        );

        wp_mail( $admin_email, $subject, $body );
    }

    /** Send the verified result once to each distinct customer/admin address. */
    private function notify_completed_service_change( $booking, array $old_rows, array $prepared ) {
        if ( ! class_exists( 'Yatoon_Notifications' ) ) {
            return 'unavailable';
        }

        $recipients = array_unique( array_filter( array_map( 'sanitize_email', array(
            (string) ( $booking->customer_email ?? '' ),
            (string) get_option( 'yatoon_contact_email', get_option( 'admin_email' ) ),
        ) ), 'is_email' ) );
        if ( empty( $recipients ) ) {
            return 'unavailable';
        }
		$customer_email = sanitize_email( (string) ( $booking->customer_email ?? '' ) );
		$customer_email_status = 'unavailable';

        $business_name = sanitize_text_field( (string) get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ) );
        $subject = sprintf(
            /* translators: %s: Business name. */
            __( '[%s] Appointment services updated', 'yatoon-booking-system' ),
            $business_name
        );
        $body = $this->service_change_email_html( $booking, $old_rows, $prepared, $business_name );
        foreach ( $recipients as $recipient ) {
            $sent = Yatoon_Notifications::send_tracked_mail(
                $recipient,
                $subject,
                $body,
                array( 'Content-Type: text/html; charset=UTF-8' ),
                array(),
                '',
                array( 'booking_id' => absint( $booking->id ?? 0 ), 'template_type' => 'service_change' )
            );
			if ( $customer_email && strcasecmp( $recipient, $customer_email ) === 0 ) {
				$customer_email_status = $sent ? 'sent' : 'failed';
			}
        }
        return $customer_email_status;
    }

    /** Keep appointment changes readable on narrow mail screens and in Dark Mode. */
    private function service_change_email_html( $booking, array $old_rows, array $prepared, $business_name ) {
        $timezone = yatoon_timezone( absint( $booking->location_id ?? 0 ) ?: null );
        $date_format = (string) get_option( 'date_format', 'F j, Y' );
        $time_format = (string) get_option( 'time_format', 'g:i A' );
        $row_html = static function ( $service_name, $staff_name, $start_value, $end_value ) use ( $timezone, $date_format, $time_format ) {
            try {
                $start = new DateTimeImmutable( $start_value instanceof DateTimeInterface ? $start_value->format( 'Y-m-d H:i:s' ) : (string) $start_value, $timezone );
                $end = new DateTimeImmutable( $end_value instanceof DateTimeInterface ? $end_value->format( 'Y-m-d H:i:s' ) : (string) $end_value, $timezone );
                $when = wp_date( $date_format . ' · ' . $time_format, $start->getTimestamp(), $timezone )
                    . ' – ' . wp_date( $time_format, $end->getTimestamp(), $timezone );
            } catch ( Exception $exception ) {
                $when = '';
            }
            return '<li style="padding:10px 0;border-bottom:1px solid #e8eaf0;list-style:none;">'
                . '<strong style="display:block;color:#172033;font-size:15px;line-height:1.4;">' . esc_html( $service_name ) . '</strong>'
                . '<span style="display:block;margin-top:3px;color:#475467;font-size:13px;line-height:1.5;">'
                . esc_html( $staff_name ) . ( $when ? ' · ' . esc_html( $when ) : '' ) . '</span></li>';
        };

        $old_html = '';
        foreach ( $old_rows as $row ) {
            $name = (string) ( $row->service_name ?? '' );
            if ( ! empty( $row->change_service_old_option_name ) ) {
                $name .= ' · ' . $row->change_service_old_option_name;
            }
            $old_html .= $row_html( $name, (string) ( $row->staff_name ?? '' ), $row->start_time ?? '', $row->end_time ?? '' );
        }
        $new_html = '';
        foreach ( $prepared as $entry ) {
            $name = (string) ( $entry['service']->name ?? '' );
            if ( ! empty( $entry['service']->selected_option_name ) ) {
                $name .= ' · ' . $entry['service']->selected_option_name;
            }
            $new_html .= $row_html( $name, (string) ( $entry['staff']->name ?? '' ), $entry['start'] ?? '', $entry['end'] ?? '' );
        }

        $primary = sanitize_hex_color( get_option( 'yatoon_primary_color', '#db2777' ) ) ?: '#db2777';
        $manage_url = ! empty( $booking->manage_token ) && class_exists( 'Yatoon_Manage_Booking' )
            ? Yatoon_Manage_Booking::get_manage_url( $booking->manage_token ) : '';
        $action_html = $manage_url
            ? '<p style="margin:24px 0 0;"><a href="' . esc_url( $manage_url ) . '" style="display:inline-block;padding:12px 18px;border-radius:10px;background:' . esc_attr( $primary ) . ';color:#fff;font-size:14px;font-weight:700;text-decoration:none;">'
                . esc_html__( 'Manage appointment', 'yatoon-booking-system' ) . '</a></p>' : '';

        return '<!doctype html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="margin:0;padding:24px 12px;background:#f4f5f8;font-family:Arial,Helvetica,sans-serif;color:#172033;">'
            . '<table role="presentation" cellspacing="0" cellpadding="0" width="100%" style="max-width:600px;margin:0 auto;border:1px solid #e4e7ec;border-radius:16px;background:#fff;">'
            . '<tr><td style="padding:24px 24px 16px;border-bottom:3px solid ' . esc_attr( $primary ) . ';">'
            . '<p style="margin:0;color:#667085;font-size:12px;font-weight:700;letter-spacing:.04em;">' . esc_html( $business_name ) . '</p>'
            . '<h1 style="margin:8px 0 0;color:#172033;font-size:24px;line-height:1.25;">' . esc_html__( 'Your appointment has been updated', 'yatoon-booking-system' ) . '</h1>'
            . '</td></tr><tr><td style="padding:20px 24px 28px;">'
            . '<p style="margin:0 0 20px;color:#475467;font-size:14px;line-height:1.6;">'
            . esc_html( sprintf( /* translators: %s: Customer name. */ __( 'Hello %s, here are the details of your service change.', 'yatoon-booking-system' ), (string) ( $booking->customer_name ?? '' ) ) ) . '</p>'
            . '<h2 style="margin:0 0 4px;color:#667085;font-size:12px;letter-spacing:.04em;">' . esc_html__( 'Previous appointment', 'yatoon-booking-system' ) . '</h2>'
            . '<ul style="margin:0 0 22px;padding:0;">' . $old_html . '</ul>'
            . '<h2 style="margin:0 0 4px;color:#172033;font-size:12px;letter-spacing:.04em;">' . esc_html__( 'Updated appointment', 'yatoon-booking-system' ) . '</h2>'
            . '<ul style="margin:0;padding:0;">' . $new_html . '</ul>'
            . $action_html
            . '<p style="margin:24px 0 0;color:#667085;font-size:13px;line-height:1.5;">'
            . esc_html( sprintf( /* translators: %s: Business name. */ __( 'Please contact %s if any detail looks wrong.', 'yatoon-booking-system' ), $business_name ) ) . '</p>'
            . '</td></tr></table></body></html>';
    }

    private function save_changed_service_rows( $booking, array $old_rows, array &$prepared, $square_booking_id = '' ) {
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_bookings';
        $group_booking_id = ! empty( $booking->group_booking_id ) ? $booking->group_booking_id : wp_generate_uuid4();
        $kept_ids = array();
        $old_by_id = array();
        foreach ( $old_rows as $old_row ) {
            $old_by_id[ intval( $old_row->id ) ] = $old_row;
        }

        foreach ( $prepared as &$entry ) {
            $service = $entry['service'];
            $staff   = $entry['staff'];
            $existing_row = ! empty( $entry['booking_id'] ) ? ( $old_by_id[ intval( $entry['booking_id'] ) ] ?? null ) : null;
            $total_price = floatval( $service->price );
            // A no-op companion row in a parallel appointment may include
            // Custom Design/add-on pricing that is not part of the main
            // variation price. Preserve its frozen total while another
            // customer's Square booking is being changed.
            if ( $existing_row
                && intval( $existing_row->service_id ) === intval( $service->id )
                && ( ! class_exists( 'YATOON_Manage_Service_Catalog' )
                    || YATOON_Manage_Service_Catalog::current_main_option_id( $existing_row->id ) === absint( $entry['option_id'] ?? 0 ) ) ) {
                $total_price = floatval( $existing_row->total_price );
            }
            $data = array(
                'service_id'        => intval( $service->id ),
                'staff_id'          => intval( $staff->id ),
                'start_time'        => $entry['start']->format( 'Y-m-d H:i:s' ),
                'end_time'          => $entry['end']->format( 'Y-m-d H:i:s' ),
                'total_price'       => $total_price,
                'group_booking_id'  => $group_booking_id,
                'service_order'     => intval( $entry['order'] ),
            );
            $entry_square_booking_id = (string) ( $entry['square_booking_id'] ?? $square_booking_id );
            if ( $entry_square_booking_id ) {
                $data['square_booking_id'] = $entry_square_booking_id;
                $data['square_synced'] = 1;
            }

            $saved_booking_id = 0;
            if ( ! empty( $entry['booking_id'] ) ) {
                $saved_booking_id = intval( $entry['booking_id'] );
                yatoon_db_update(
                    $table,
                    $data,
                    array( 'id' => intval( $entry['booking_id'] ) ),
                    $entry_square_booking_id
                        ? array( '%d', '%d', '%s', '%s', '%f', '%s', '%d', '%s', '%d' )
                        : array( '%d', '%d', '%s', '%s', '%f', '%s', '%d' ),
                    array( '%d' )
                );
                $kept_ids[] = $saved_booking_id;
            } else {
                $source = $old_rows[0];
                $insert = array_merge( array(
                    'customer_name'     => $source->customer_name,
                    'customer_email'    => $source->customer_email,
                    'customer_phone'    => $source->customer_phone,
                    'status'            => $source->status,
                    'notes'             => $source->notes,
                    'payment_status'    => $source->payment_status,
                    'is_any_staff'      => 0,
                ), $data );
                yatoon_db_insert( $table, $insert );
                $saved_booking_id = intval( $wpdb->insert_id );
                $kept_ids[] = $saved_booking_id;
            }
            $entry['booking_id'] = $saved_booking_id;

            if ( $saved_booking_id && class_exists( 'YATOON_Manage_Service_Catalog' ) ) {
                $existing = ! empty( $entry['booking_id'] ) ? ( $old_by_id[ $saved_booking_id ] ?? null ) : null;
                $old_option_id = $existing ? YATOON_Manage_Service_Catalog::current_main_option_id( $saved_booking_id ) : 0;
                $new_option_id = absint( $entry['option_id'] ?? 0 );
                if ( ! $existing || intval( $existing->service_id ) !== intval( $service->id ) || $old_option_id !== $new_option_id ) {
                    YATOON_Manage_Service_Catalog::replace_booking_options( $saved_booking_id, $new_option_id );
                }
            }
        }
        unset( $entry );

        foreach ( $old_rows as $old_row ) {
            if ( ! in_array( intval( $old_row->id ), $kept_ids, true ) ) {
                $cancel_data = array(
                    'status' => 'cancelled',
                );
                $cancel_formats = array( '%s' );
                if ( $this->booking_column_exists( 'cancelled_at' ) ) {
                    $cancel_data['cancelled_at'] = current_time( 'mysql' );
                    $cancel_formats[] = '%s';
                }
                yatoon_db_update(
                    $table,
                    $cancel_data,
                    array( 'id' => intval( $old_row->id ) ),
                    $cancel_formats,
                    array( '%d' )
                );
            }
        }
    }

    private function verify_changed_service_rows( array $prepared ) {
        global $wpdb;

        foreach ( $prepared as $entry ) {
            $booking_id = intval( $entry['booking_id'] ?? 0 );
            if ( ! $booking_id ) {
                continue;
            }

            $row = yatoon_db_get_row( $wpdb->prepare(
                "SELECT service_id, staff_id, start_time, end_time
                 FROM {$wpdb->prefix}yatoon_bookings
                 WHERE id = %d
                 LIMIT 1",
                $booking_id
            ) );

            if ( ! $row ) {
                return new WP_Error( 'local_sync_missing_row', __( 'Square was updated, but the local appointment row could not be found. Please refresh or contact us.', 'yatoon-booking-system' ) );
            }

            $expected_start = $entry['start']->format( 'Y-m-d H:i:s' );
            $expected_end   = $entry['end']->format( 'Y-m-d H:i:s' );
            if (
                intval( $row->service_id ) !== intval( $entry['service']->id )
                || intval( $row->staff_id ) !== intval( $entry['staff']->id )
                || (string) $row->start_time !== $expected_start
                || (string) $row->end_time !== $expected_end
            ) {
                $updated = yatoon_db_update(
                    $wpdb->prefix . 'yatoon_bookings',
                    array(
                        'service_id' => intval( $entry['service']->id ),
                        'staff_id'   => intval( $entry['staff']->id ),
                        'start_time' => $expected_start,
                        'end_time'   => $expected_end,
                        'updated_at' => current_time( 'mysql' ),
                    ),
                    array( 'id' => $booking_id ),
                    array( '%d', '%d', '%s', '%s', '%s' ),
                    array( '%d' )
                );

                if ( $updated === false ) {
                    return new WP_Error( 'local_sync_failed', __( 'Square was updated, but the local appointment display could not be refreshed. Please contact us.', 'yatoon-booking-system' ) );
                }
            }

            if ( class_exists( 'YATOON_Manage_Service_Catalog' ) ) {
                $expected_option_id = absint( $entry['option_id'] ?? 0 );
                if ( YATOON_Manage_Service_Catalog::current_main_option_id( $booking_id ) !== $expected_option_id
                    && ! YATOON_Manage_Service_Catalog::replace_booking_options( $booking_id, $expected_option_id ) ) {
                    return new WP_Error( 'local_option_sync_failed', __( 'The service was updated, but its selected variation could not be saved. Please contact us.', 'yatoon-booking-system' ) );
                }
            }
        }

        return true;
    }
}
