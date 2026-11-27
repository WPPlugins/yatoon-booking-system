<?php
// The request is authenticated in YATOON_Booking_Creator::handle(), which runs
// check_ajax_referer( 'yatoon_frontend_nonce', 'nonce' ) as its first statement
// and only then routes into this branch. The nonce check is therefore no longer
// in the same file as these $_POST reads, which is all the sniff can see.
/**
 * Square-platform booking creation.
 *
 * Extracted from class-yatoon-booking-creator.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Booking_Square {

    /** Validate every guest and sequential service using the creation planner. */
    public function verify_square_checkout_plan( array $snapshot ) {
        global $wpdb;
        $location = absint( $snapshot['yatoon_location_id'] ?? 0 );
        $tz = yatoon_timezone( $location ?: null );
        $start = YATOON_Business_Hours::parse_booking_start( $snapshot['start_at'] ?? '', $tz );
        $rows = json_decode( $snapshot['services_json'] ?? '', true );
        if ( ! $rows ) {
            $options = $snapshot['selected_options'] ?? array();
            if ( ! is_array( $options ) ) { $options = json_decode( $options, true ) ?: array(); }
            $rows = array( array( 'service_id' => absint( $snapshot['service_id'] ?? 0 ), 'staff_id' => absint( $snapshot['staff_id'] ?? 0 ), 'option_ids' => $options, 'gender_preference' => $snapshot['gender_preference'] ?? 'any' ) );
        }
        if ( ! $start || ! is_array( $rows ) || count( $rows ) > 24 ) { return new WP_Error( 'invalid_service', __( 'Choose a valid appointment before paying.', 'yatoon-booking-system' ) ); }
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) || empty( $row['service_id'] ) ) { return new WP_Error( 'invalid_service', __( 'Invalid service selection', 'yatoon-booking-system' ) ); }
            // Browser start_at values are quote hints. Like the booking writer,
            // the planner recomputes each guest's chain from actual staff durations.
        }
        $eligible = static function ( $service_id ) use ( $wpdb, $location ) {
            $ids = yatoon_db_get_col( $wpdb->prepare( "SELECT staff_id FROM {$wpdb->prefix}yatoon_staff_services WHERE service_id=%d", $service_id ) );
            if ( $wpdb->last_error ) { return array(); }
            $staff = yatoon_db_get_results( "SELECT * FROM {$wpdb->prefix}yatoon_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order,id" );
            if ( $ids ) { $staff = array_values( array_filter( (array) $staff, static function ( $member ) use ( $ids ) { return in_array( (int) $member->id, array_map( 'intval', $ids ), true ); } ) ); }
            return class_exists( 'YATOON_Staff_Locations' ) ? YATOON_Staff_Locations::filter_staff( (array) $staff, $service_id, $location ) : $staff;
        };
        $preferred = json_decode( $snapshot['staff_map_json'] ?? '', true ) ?: array();
        $plan = $this->resolve_square_group_staff( array_values( $rows ), $start, $eligible, $location, $preferred );
        return is_wp_error( $plan ) ? $plan : true;
    }
    /** Recheck the employee's local constraints; Square owns booking conflicts. */
    private function square_assignment_allowed( $service_id, $staff, $start, $end, $segments, $location_id ) {
        global $wpdb;
        if ( ! yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE id=%d AND square_id=%s AND is_active=1 AND is_bookable=1", $staff->id, $staff->square_id ) ) ) { return false; }
        $qualified = yatoon_db_get_col( $wpdb->prepare( "SELECT staff_id FROM {$wpdb->prefix}yatoon_staff_services WHERE service_id=%d", $service_id ) );
        if ( $wpdb->last_error ) { return new WP_Error( 'square_staff_read', __( 'Employee availability could not be checked.', 'yatoon-booking-system' ) ); }
        if ( $qualified && ! in_array( (int) $staff->id, array_map( 'intval', $qualified ), true ) ) { return false; }
        YATOON_Schedule_Repository::clear_staff_booking_cache( $staff->id );
        YATOON_Business_Hours::clear_staff_time_off_cache( $staff->id );
        if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::allows( $staff->id, $service_id, $location_id, $start, $end, true ) ) { return false; }
        if ( YATOON_Business_Hours::staff_stage_reason( $service_id, $staff->id, $start, $end, $location_id ) ) { return false; }
        return YATOON_Business_Hours::check_square_staff_schedule(
            array( 'start_at' => $start->format( 'c' ), 'appointment_segments' => $segments ), $start->getTimezone()
        );
    }

    /** Find a complete, live-verified assignment before reserving any guest. */
    private function resolve_square_group_staff( $services, $start, $eligible_staff, $location_id = 0, $preferred = array() ) {
        global $wpdb;
        $positions = array();
        $guests = array();
        foreach ( $services as $index => $request ) {
            $service_id = absint( $request['service_id'] ?? 0 );
            $option_ids = array_values( array_filter( array_map( 'absint', (array) ( $request['option_ids'] ?? array() ) ) ) );
            $service = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_services WHERE id=%d", $service_id ) );
            if ( ! $service ) { return new WP_Error( 'square_variation_missing', __( 'A selected service is no longer available. Please review your appointment.', 'yatoon-booking-system' ) ); }
            $options = array();
            if ( $option_ids ) {
                $placeholders = implode( ',', array_fill( 0, count( $option_ids ), '%d' ) );
                $options = yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE id IN ($placeholders) ORDER BY CASE WHEN group_name='Add-on' THEN 1 ELSE 0 END, sort_order ASC, id ASC", ...$option_ids ) );
            }
            $main = null; $addons = array(); $addon_duration = 0;
            foreach ( (array) $options as $option ) {
                if ( 'Add-on' === (string) ( $option->group_name ?? '' ) ) {
                    $addon_duration += max( 0, (int) $option->duration_minutes );
                    if ( yatoon_square_modifier_binding( $option ) ) {
                        $verified_addon = $this->square_api->booking_addon_segment( $option, '' );
                        if ( is_wp_error( $verified_addon ) ) { return $verified_addon; }
                    }
                    if ( ! empty( $option->square_id ) ) {
                        $addons[] = array( 'service_variation_id' => $option->square_id, 'duration_minutes' => (int) $option->duration_minutes );
                    }
                } elseif ( ! $main ) { $main = $option; }
            }
            if ( ! $main || empty( $main->square_id ) ) {
                $main = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d AND square_id!='' AND COALESCE(group_name,'')!='Add-on' ORDER BY sort_order ASC,id ASC LIMIT 1", $service_id ) );
            }
            // Older catalogs may store the variation directly on the service.
            if ( ! $main && ! empty( $service->square_id ) ) { $main = $service; }
            if ( ! $main || empty( $main->square_id ) ) { return new WP_Error( 'square_variation_missing', __( 'A selected service is not synced with Square. Please contact the salon.', 'yatoon-booking-system' ) ); }
            $base_duration = ( (int) ( $main->duration_minutes ?? 0 ) > 0 ? (int) $main->duration_minutes : max( 1, (int) $service->duration_minutes ) ) + $addon_duration;
            $requested_staff = absint( $request['staff_id'] ?? 0 );
            $candidates = array();
            foreach ( (array) $eligible_staff( $service_id ) as $staff ) {
                if ( !YATOON_Gender_Preference::matches($staff->id,YATOON_Gender_Preference::row($request)) || empty( $staff->square_id ) || ( $requested_staff && (int) $staff->id !== $requested_staff ) ) { continue; }
                $duration = YATOON_Business_Hours::get_staff_service_duration( $service_id, $staff->id, $base_duration, $option_ids );
                $main_duration = $duration - array_sum( array_column( $addons, 'duration_minutes' ) );
                if ( $main_duration <= 0 ) { continue; }
                $segments = array_merge( array( array( 'service_variation_id' => $main->square_id, 'duration_minutes' => $main_duration ) ), $addons );
                foreach ( $segments as &$segment ) { $segment['team_member_id'] = $staff->square_id; }
                unset( $segment );
                $candidate = array( 'staff' => $staff, 'duration' => $duration, 'segments' => $segments );
                // Browser staff maps are availability estimates, never assignment authority.
                $candidates[] = $candidate;
            }
            $guest = sanitize_text_field( $request['guest_label'] ?? 'Me' ) ?: 'Me';
            $positions[ $index ] = array( 'guest' => $guest, 'service_id' => $service_id, 'candidates' => $candidates );
            $guests[ $guest ][] = $index;
        }
        // 4.9.0: the time list already had Square confirm one complete team for this
        // start (staff_map). Try that team first; it is still re-verified below, so
        // the browser hint only decides the order, never the assignment itself.
        foreach ( $positions as $index => $position ) {
            $hint = isset( $preferred[ $index ] ) ? (string) $preferred[ $index ] : '';
            if ( '' === $hint || count( $position['candidates'] ) < 2 ) { continue; }
            $first = array(); $rest = array();
            foreach ( $position['candidates'] as $candidate ) {
                if ( $hint === (string) $candidate['staff']->square_id || $hint === (string) $candidate['staff']->id ) { $first[] = $candidate; } else { $rest[] = $candidate; }
            }
            $positions[ $index ]['candidates'] = array_merge( $first, $rest );
        }
        // 4.9.0: when several "Any professional" services multiply into many teams,
        // ask Square in parallel which employee has any opening for each service around
        // this appointment and drop the ones who cannot (day off, service not offered,
        // fully booked). Only certain answers prune; an unclear answer keeps the employee.
        // Without this, each team cost one sequential Square request and three
        // flexible services could exceed the time limit before reaching a valid team.
        $unpruned_positions = $positions;
        $pruned = false;
        $team_count = 1;
        foreach ( $positions as $position ) { $team_count *= max( 1, count( $position['candidates'] ) ); }
        if ( $team_count > 4 && method_exists( $this->square_api, 'search_availability_multi_segment_batch' ) ) {
            $span = 0;
            foreach ( $positions as $position ) {
                $longest = 0;
                foreach ( $position['candidates'] as $candidate ) { $longest = max( $longest, (int) $candidate['duration'] ); }
                $span += $longest;
            }
            $utc = new DateTimeZone( 'UTC' );
            $window_start = ( clone $start ); $window_start->setTimezone( $utc ); $window_start->modify( '-60 minutes' );
            $window_end = ( clone $start ); $window_end->setTimezone( $utc ); $window_end->modify( '+' . ( $span + 120 ) . ' minutes' );
            $queries = array();
            foreach ( $positions as $index => $position ) {
                foreach ( $position['candidates'] as $candidate ) {
                    $segments = array();
                    foreach ( $candidate['segments'] as $segment ) {
                        $segments[] = array( 'variation_id' => $segment['service_variation_id'], 'team_member_id' => $segment['team_member_id'] );
                    }
                    $queries[ $index . '|' . $candidate['staff']->square_id ] = $segments;
                }
            }
            if ( method_exists( $this->square_api, 'clear_availability_cache' ) ) { $this->square_api->clear_availability_cache(); }
            $openings = $this->square_api->search_availability_multi_segment_batch( $queries, $window_start->format( 'Y-m-d\TH:i:s\Z' ), $window_end->format( 'Y-m-d\TH:i:s\Z' ), microtime( true ) + 8 );
            foreach ( $positions as $index => $position ) {
                $kept = array();
                foreach ( $position['candidates'] as $candidate ) {
                    $response = $openings[ $index . '|' . $candidate['staff']->square_id ] ?? null;
                    if ( is_wp_error( $response ) ) {
                        $error_data = (array) $response->get_error_data();
                        $status = (int) ( $error_data['status'] ?? 0 );
                        // Square said this employee cannot do it; anything else is unknown, so keep.
                        if ( 'api_error' === $response->get_error_code() && in_array( $status, array( 400, 404, 422 ), true ) ) { continue; }
                        $kept[] = $candidate;
                        continue;
                    }
                    if ( ! is_array( $response ) || ! isset( $response['availabilities'] ) ) { $kept[] = $candidate; continue; }
                    $stamps = array();
                    foreach ( $response['availabilities'] as $opening ) {
                        if ( empty( $opening['start_at'] ) ) { continue; }
                        $stamp = strtotime( $opening['start_at'] );
                        if ( false !== $stamp ) { $stamps[] = $stamp; }
                    }
                    // No opening anywhere around this appointment: this employee cannot take it.
                    if ( empty( $stamps ) ) { continue; }
                    $kept[] = $candidate;
                }
                if ( count( $kept ) !== count( $position['candidates'] ) ) { $pruned = true; }
                $positions[ $index ]['candidates'] = $kept;
            }
        }
        // Complete each guest's sequential chain, then backtrack across guests.
        // A flexible service must not consume the only employee for another guest.
        $order = array();
        foreach ( $guests as $indices ) { $order = array_merge( $order, $indices ); }
        $availability = array();
        $deadline = microtime( true ) + 20;
        $timed_out = false;
        $search = function ( $depth, $assigned, $windows, $offsets, $guest_segments ) use ( &$search, &$availability, &$timed_out, $deadline, &$positions, $order, $start, $location_id ) {
            if ( microtime( true ) >= $deadline ) { $timed_out = true; return false; }
            if ( $depth === count( $order ) ) { return $assigned; }
            $index = $order[ $depth ];
            $guest = $positions[ $index ]['guest'];
            $offset = $offsets[ $guest ] ?? 0;
            foreach ( $positions[ $index ]['candidates'] as $candidate ) {
                $staff_key = (string) $candidate['staff']->square_id;
                $end = $offset + $candidate['duration'];
                $overlaps = false;
                foreach ( $windows[ $staff_key ] ?? array() as $window ) {
                    if ( $offset < $window[1] && $end > $window[0] ) { $overlaps = true; break; }
                }
                if ( $overlaps ) { continue; }
                $candidate_start = clone $start; $candidate_start->modify( "+{$offset} minutes" );
                $candidate_end = clone $start; $candidate_end->modify( "+{$end} minutes" );
                $allowed = $this->square_assignment_allowed( $positions[ $index ]['service_id'], $candidate['staff'], $candidate_start, $candidate_end, $candidate['segments'], $location_id );
                if ( is_wp_error( $allowed ) ) { return $allowed; }
                if ( true !== $allowed ) { continue; }
                $next_segments = $guest_segments;
                $next_segments[ $guest ] = array_merge( $guest_segments[ $guest ] ?? array(), $candidate['segments'] );
                $last_for_guest = ! isset( $order[ $depth + 1 ] ) || $positions[ $order[ $depth + 1 ] ]['guest'] !== $guest;
                if ( $last_for_guest ) {
                    $key = wp_json_encode( $next_segments[ $guest ] );
                    if ( ! array_key_exists( $key, $availability ) ) {
                        if ( microtime( true ) >= $deadline ) { $timed_out = true; return false; }
                        $availability[ $key ] = $this->invoke( 'square_segments_available_at', $next_segments[ $guest ], $start->format( 'c' ), true );
                        if ( is_wp_error( $availability[ $key ] ) ) { return $availability[ $key ]; }
                    }
                    if ( ! $availability[ $key ] ) { continue; }
                }
                $next_assigned = $assigned; $next_assigned[ $index ] = $candidate['staff'];
                $next_windows = $windows; $next_windows[ $staff_key ][] = array( $offset, $end );
                $next_offsets = $offsets; $next_offsets[ $guest ] = $end;
                $result = $search( $depth + 1, $next_assigned, $next_windows, $next_offsets, $next_segments );
                if ( false !== $result ) { return $result; }
                if ( $timed_out ) { return false; }
            }
            return false;
        };
        $result = $search( 0, array(), array(), array(), array() );
        if ( false === $result && $pruned && ! $timed_out ) {
            // The quick filter is only a shortcut. If it left no complete team, check
            // every employee the slow way before telling the customer the time is gone.
            $positions = $unpruned_positions;
            $result = $search( 0, array(), array(), array(), array() );
        }
        if ( is_wp_error( $result ) ) { return $result; }
        if ( false !== $result ) { ksort( $result ); return $result; }
        return new WP_Error( $timed_out ? 'square_availability_check_timeout' : 'no_qualified_staff', $timed_out
            ? __( 'Checking Square availability took too long. Please refresh the available times before confirming again.', 'yatoon-booking-system' )
            : __( 'The selected time is no longer available for the complete appointment. Please choose another time or professional.', 'yatoon-booking-system' ) );
    }



    /**
     * Create the booking through the Square Bookings API.
     *
     * Split out of handle() in the 2026-09 maintainability pass; the moved
     * lines are unchanged, including the guard clauses that reject a
     * non-Square platform reaching this far and a missing Square connection.
     *
     * @param array $ctx              handle()'s scope at the branch point (get_defined_vars()).
     * @return void
     */
    private function create_square_booking( array $ctx ) {
        global $wpdb;
        $gender_preference = $ctx['gender_preference'] ?? 'any';

        // State inherited from handle(). Copied name by name, and only when
        // handle() actually holds it, so anything undefined at the call site
        // stays undefined here and isset()/empty()/compact() below behave
        // exactly as they did before this branch was moved out.
        if ( array_key_exists( 'all_opts', $ctx ) ) { $all_opts = $ctx['all_opts']; }
        if ( array_key_exists( 'all_services_info', $ctx ) ) { $all_services_info = $ctx['all_services_info']; }
        if ( array_key_exists( 'booking_benefit', $ctx ) ) { $booking_benefit = $ctx['booking_benefit']; }
        if ( array_key_exists( 'booking_data', $ctx ) ) { $booking_data = $ctx['booking_data']; }
        if ( array_key_exists( 'booking_data_multi', $ctx ) ) { $booking_data_multi = $ctx['booking_data_multi']; }
        if ( array_key_exists( 'booking_error', $ctx ) ) { $booking_error = $ctx['booking_error']; }
        if ( array_key_exists( 'booking_fields_for_row', $ctx ) ) { $booking_fields_for_row = $ctx['booking_fields_for_row']; }
        if ( array_key_exists( 'booking_group_id', $ctx ) ) { $booking_group_id = $ctx['booking_group_id']; }
        if ( array_key_exists( 'booking_id', $ctx ) ) { $booking_id = $ctx['booking_id']; }
        if ( array_key_exists( 'booking_location_id', $ctx ) ) { $booking_location_id = $ctx['booking_location_id']; }
        if ( array_key_exists( 'booking_notes', $ctx ) ) { $booking_notes = $ctx['booking_notes']; }
        if ( array_key_exists( 'claimed_coupon', $ctx ) ) { $claimed_coupon = $ctx['claimed_coupon']; }
        if ( array_key_exists( 'client_reference', $ctx ) ) { $client_reference = $ctx['client_reference']; }
        if ( array_key_exists( 'client_reference_fields', $ctx ) ) { $client_reference_fields = $ctx['client_reference_fields']; }
        if ( array_key_exists( 'consent_booking_fields', $ctx ) ) { $consent_booking_fields = $ctx['consent_booking_fields']; }
        if ( array_key_exists( 'coupon_code', $ctx ) ) { $coupon_code = $ctx['coupon_code']; }
        if ( array_key_exists( 'coupon_discount', $ctx ) ) { $coupon_discount = $ctx['coupon_discount']; }
        if ( array_key_exists( 'customer_email', $ctx ) ) { $customer_email = $ctx['customer_email']; }
        if ( array_key_exists( 'customer_name', $ctx ) ) { $customer_name = $ctx['customer_name']; }
        if ( array_key_exists( 'customer_phone', $ctx ) ) { $customer_phone = $ctx['customer_phone']; }
        if ( array_key_exists( 'design_fields', $ctx ) ) { $design_fields = $ctx['design_fields']; }
        if ( array_key_exists( 'design_reference_by_service', $ctx ) ) { $design_reference_by_service = $ctx['design_reference_by_service']; }
        if ( array_key_exists( 'design_reference_fields', $ctx ) ) { $design_reference_fields = $ctx['design_reference_fields']; }
        if ( array_key_exists( 'dur', $ctx ) ) { $dur = $ctx['dur']; }
        if ( array_key_exists( 'end_time', $ctx ) ) { $end_time = $ctx['end_time']; }
        if ( array_key_exists( 'fallback', $ctx ) ) { $fallback = $ctx['fallback']; }
        if ( array_key_exists( 'first_booking_id', $ctx ) ) { $first_booking_id = $ctx['first_booking_id']; }
        if ( array_key_exists( 'google_event_id', $ctx ) ) { $google_event_id = $ctx['google_event_id']; }
        if ( array_key_exists( 'growth_reserved_packages', $ctx ) ) { $growth_reserved_packages = $ctx['growth_reserved_packages']; }
        if ( array_key_exists( 'guest_label', $ctx ) ) { $guest_label = $ctx['guest_label']; }
        if ( array_key_exists( 'guest_label_field', $ctx ) ) { $guest_label_field = $ctx['guest_label_field']; }
        if ( array_key_exists( 'ids_pl', $ctx ) ) { $ids_pl = $ctx['ids_pl']; }
        if ( array_key_exists( 'idx', $ctx ) ) { $idx = $ctx['idx']; }
        if ( array_key_exists( 'initial_status', $ctx ) ) { $initial_status = $ctx['initial_status']; }
        if ( array_key_exists( 'is_fixed_coupon', $ctx ) ) { $is_fixed_coupon = $ctx['is_fixed_coupon']; }
        if ( array_key_exists( 'mapped_square_staff_id', $ctx ) ) { $mapped_square_staff_id = $ctx['mapped_square_staff_id']; }
        if ( array_key_exists( 'notes', $ctx ) ) { $notes = $ctx['notes']; }
        if ( array_key_exists( 'opt_id', $ctx ) ) { $opt_id = $ctx['opt_id']; }
        if ( array_key_exists( 'platform', $ctx ) ) { $platform = $ctx['platform']; }
        if ( array_key_exists( 'price_staff_id', $ctx ) ) { $price_staff_id = $ctx['price_staff_id']; }
        if ( array_key_exists( 'quote', $ctx ) ) { $quote = $ctx['quote']; }
        if ( array_key_exists( 'requested_staff_id', $ctx ) ) { $requested_staff_id = $ctx['requested_staff_id']; }
        if ( array_key_exists( 'result', $ctx ) ) { $result = $ctx['result']; }
        if ( array_key_exists( 'seg', $ctx ) ) { $seg = $ctx['seg']; }
        if ( array_key_exists( 'selected_options', $ctx ) ) { $selected_options = $ctx['selected_options']; }
        if ( array_key_exists( 'service', $ctx ) ) { $service = $ctx['service']; }
        if ( array_key_exists( 'service_id', $ctx ) ) { $service_id = $ctx['service_id']; }
        if ( array_key_exists( 'services_json_input', $ctx ) ) { $services_json_input = $ctx['services_json_input']; }
        if ( array_key_exists( 'staff', $ctx ) ) { $staff = $ctx['staff']; }
        if ( array_key_exists( 'start_at', $ctx ) ) { $start_at = $ctx['start_at']; }
        if ( array_key_exists( 'start_time', $ctx ) ) { $start_time = $ctx['start_time']; }
        if ( array_key_exists( 'start_time_obj', $ctx ) ) { $start_time_obj = $ctx['start_time_obj']; }
        if ( array_key_exists( 'stf_row', $ctx ) ) { $stf_row = $ctx['stf_row']; }
        if ( array_key_exists( 'svc_data', $ctx ) ) { $svc_data = $ctx['svc_data']; }
        if ( array_key_exists( 'svc_end', $ctx ) ) { $svc_end = $ctx['svc_end']; }
        if ( array_key_exists( 'svc_id', $ctx ) ) { $svc_id = $ctx['svc_id']; }
        if ( array_key_exists( 'svc_opts', $ctx ) ) { $svc_opts = $ctx['svc_opts']; }
        if ( array_key_exists( 'svc_price', $ctx ) ) { $svc_price = $ctx['svc_price']; }
        if ( array_key_exists( 'svc_row', $ctx ) ) { $svc_row = $ctx['svc_row']; }
        if ( array_key_exists( 'svc_start', $ctx ) ) { $svc_start = $ctx['svc_start']; }
        if ( array_key_exists( 'svc_stf', $ctx ) ) { $svc_stf = $ctx['svc_stf']; }
        if ( array_key_exists( 'table_booking_options', $ctx ) ) { $table_booking_options = $ctx['table_booking_options']; }
        if ( array_key_exists( 'table_bookings', $ctx ) ) { $table_bookings = $ctx['table_bookings']; }
        if ( array_key_exists( 'table_services', $ctx ) ) { $table_services = $ctx['table_services']; }
        if ( array_key_exists( 'table_staff', $ctx ) ) { $table_staff = $ctx['table_staff']; }
        if ( array_key_exists( 'tid', $ctx ) ) { $tid = $ctx['tid']; }
        if ( array_key_exists( 'tip_amount', $ctx ) ) { $tip_amount = $ctx['tip_amount']; }
        if ( array_key_exists( 'total_duration', $ctx ) ) { $total_duration = $ctx['total_duration']; }
        if ( array_key_exists( 'total_price', $ctx ) ) { $total_price = $ctx['total_price']; }
        if ( array_key_exists( 'ybs_phone_mode', $ctx ) ) { $ybs_phone_mode = $ctx['ybs_phone_mode']; }

        if ($platform !== 'square') {
            wp_send_json_error(array('message' => __('Booking could not be completed. Please refresh and try again.', 'yatoon-booking-system')));
        }
        if (!$this->square_api || !is_object($this->square_api)) {
            wp_send_json_error(array('message' => __('Square is not connected. Please switch to Local mode or reconnect Square.', 'yatoon-booking-system')));
        }
        // Seller-level Square writes can double-book. Serialize this site's
        // public Square creates through a shared location lock, including single
        // appointments. The per-reference lock alone cannot protect two users.
        $square_location_lock = 'yatoon_sq_create_' . md5( home_url() . '|' . $this->square_api->get_location_id() );
        if ( true !== YATOON_Booking_Lock::get_lock( $square_location_lock, 8 ) ) {
            $booking_error( __( 'Another appointment is being confirmed. Please try again shortly.', 'yatoon-booking-system' ), 'square_booking_lock_unavailable', 'retry', array( 'retry_safe' => true ) );
        }
        register_shutdown_function( array( $this, 'release_booking_locks' ), $square_location_lock );
        // Protect unresolved attempts even if a retry changes single/group shape.
        foreach ( array( 'single', 'group' ) as $attempt_shape ) {
            $attempt_key = 'yatoon_sq_' . $attempt_shape . '_' . hash( 'sha256', $this->square_api->get_location_id() . '|' . $client_reference );
            $pending_attempt = get_option( $attempt_key, false );
            if ( $pending_attempt && 'rolled_back' !== ( $pending_attempt['state'] ?? '' ) ) {
                $booking_error( __( 'This appointment attempt needs its Square result checked before retrying. Contact the salon with your reference.', 'yatoon-booking-system' ), 'square_' . $attempt_shape . '_reconciliation_required', 'check_booking', array( 'outcome_uncertain' => true ) );
            }
        }
        // ------------------------------------------------------------
        // Get variation ID - use MAIN (non-addon) option for Square variation.
        // Add-on options (e.g. Custom Design) are NOT Square variations;
        // they are sent as separate appointment_segments with their own duration.
        $selected_variation_id       = null;
        $selected_variation_version  = null;
        $selected_variation_duration = intval($service->duration_minutes); // main service duration ONLY (no addons)
        $addon_names_for_note        = array(); // collect add-on names for seller_note

        if (!empty($selected_options)) {
            $table_options_sq  = $wpdb->prefix . 'yatoon_service_options';
            $sq_ids_str        = implode(',', array_map('intval', $selected_options));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $sq_all_opts       = yatoon_db_get_results(
                "SELECT * FROM $table_options_sq WHERE id IN ($sq_ids_str) ORDER BY CASE WHEN group_name = 'Add-on' THEN 1 ELSE 0 END, sort_order ASC, id ASC"
            );
            foreach ($sq_all_opts as $sq_opt) {
                $is_addon_sq = ( isset($sq_opt->group_name) && $sq_opt->group_name === 'Add-on' );
                if (!$is_addon_sq && $selected_variation_id === null) {
                    $selected_variation_id      = $sq_opt->square_id;
                    $selected_variation_version = $sq_opt->square_version ?? null;
                    // Use main option's own duration if set
                    if (intval($sq_opt->duration_minutes) > 0) {
                        $selected_variation_duration = intval($sq_opt->duration_minutes);
                    }
                } elseif ($is_addon_sq) {
                    $addon_names_for_note[] = class_exists( 'YATOON_Square_Modifiers' ) ? YATOON_Square_Modifiers::option_note( $sq_opt ) : $sq_opt->name;
                }
            }
        }
        if (!$selected_variation_id) {
            $selected_variation_id      = $service->square_id;
            $selected_variation_version = isset($service->square_version) ? $service->square_version : null;
        }

        // Square customer
        $customer_id     = null;
        $customer_lookup_failed = false;
        $customer_search = $customer_email ? $this->square_api->search_customers($customer_email) : null;
        if ( is_wp_error( $customer_search ) ) { $customer_lookup_failed = true; }
        if (!is_wp_error($customer_search) && isset($customer_search['customers'][0])) {
            $customer_id = $customer_search['customers'][0]['id'];
        } else {
            $phone_search = $customer_phone ? $this->square_api->search_customers(null, $customer_phone) : null;
            if ( is_wp_error( $phone_search ) ) { $customer_lookup_failed = true; }
            if (!is_wp_error($phone_search) && !empty($phone_search['customers'])) {
                // 4.9.0: the phone search is fuzzy. Only reuse a customer whose number
                // really ends with the same ten digits, so a booking is never filed
                // under somebody else's Square profile.
                $wanted_digits = substr( preg_replace( '/\D/', '', (string) $customer_phone ), -10 );
                foreach ( (array) $phone_search['customers'] as $phone_customer ) {
                    $found_digits = substr( preg_replace( '/\D/', '', (string) ( $phone_customer['phone_number'] ?? '' ) ), -10 );
                    if ( '' !== $wanted_digits && $found_digits === $wanted_digits && ! empty( $phone_customer['id'] ) ) {
                        $customer_id = $phone_customer['id'];
                        break;
                    }
                }
            }
        }
        if ( ! $customer_id && $customer_lookup_failed ) {
            // 4.9.0: Square could not be searched (network or rate limit). Creating a
            // new profile now would duplicate the customer in Square, so ask to retry.
            $booking_error( __( 'Square could not be reached to find your customer profile. Please try again in a moment.', 'yatoon-booking-system' ), 'square_customer_lookup_failed', 'retry', array( 'retry_safe' => true ) );
        }
        if (!$customer_id) {
            $name_parts     = explode(' ', $customer_name, 2);
            $phone_digits   = preg_replace('/[^0-9]/', '', $customer_phone);
            $formatted_phone = YATOON_Phone::to_e164( $customer_phone, $ybs_phone_mode );
            $customer_resp  = $this->square_api->create_customer(array(
                'given_name'  => $name_parts[0],
                'family_name' => $name_parts[1] ?? '',
                'email'       => $customer_email,
                'phone'       => $formatted_phone,
            ));
            if (!is_wp_error($customer_resp) && isset($customer_resp['customer']['id'])) {
                $customer_id = $customer_resp['customer']['id'];
            }
        }

        if (!$customer_id) {
            wp_send_json_error(array('message' => __('Failed to create customer in Square', 'yatoon-booking-system')));
        }

        // Get version (if missing)
        if (empty($selected_variation_version)) {
            $cat = $this->square_api->get_catalog_object($selected_variation_id);
            if (!is_wp_error($cat) && isset($cat['object']['version'])) {
                $selected_variation_version = $cat['object']['version'];
            }
        }

        $timezone        = yatoon_timezone_string( $booking_location_id ?: null );
        $start_time_obj  = new DateTime($start_at, new DateTimeZone($timezone));
        $start_time_obj->setTimezone(new DateTimeZone($timezone));
        $formatted_start = $start_time_obj->format('c');

        // -- Square multi-service booking: create one booking per service ----------
        // NOTE: Square Bookings API does NOT support start_at_minutes_offset.
        // The correct approach is to create a separate booking for each service,
        // each with its own correctly-computed start_at time.
        // --------------------------------------------------------------------------

        $services_json  = $services_json_input;
        $multi_services = $services_json ? json_decode( $services_json, true ) : null;

        // Team the time list already had Square confirm (index => Square team member ID).
        // Used only to decide which employee to verify first.
        $preferred_staff_map = array();
        $staff_map_raw = isset( $_POST['staff_map_json'] ) ? json_decode( wp_unslash( (string) $_POST['staff_map_json'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- nonce verified in handle(); each value is sanitized below.
        if ( is_array( $staff_map_raw ) ) {
            foreach ( $staff_map_raw as $map_index => $map_staff ) {
                if ( is_scalar( $map_staff ) && '' !== (string) $map_staff ) { $preferred_staff_map[ absint( $map_index ) ] = sanitize_text_field( (string) $map_staff ); }
            }
        }

        // -- Build eligible-staff helper --------------------------------------
        $table_options_tb = $wpdb->prefix . 'yatoon_service_options';
        $table_ss         = $wpdb->prefix . 'yatoon_staff_services';

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $get_eligible_for_service = function ( $svc_id ) use ( $wpdb, $table_staff, $table_ss, $booking_location_id ) {
            $assigned = yatoon_db_get_results($wpdb->prepare(
                "SELECT s.* FROM $table_staff s
                 INNER JOIN $table_ss ss ON s.id = ss.staff_id
                 WHERE ss.service_id = %d AND s.is_active = 1 AND s.is_bookable = 1
                 ORDER BY s.sort_order ASC, s.name ASC",
                $svc_id
            ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $had_service_assignments = ! empty( $assigned );
            if ( class_exists( 'YATOON_Staff_Locations' ) ) {
                $assigned = YATOON_Staff_Locations::filter_staff( (array) $assigned, $svc_id, $booking_location_id );
            }
            if ( $had_service_assignments ) {
                return $assigned;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $fallback_staff = yatoon_db_get_results(
                "SELECT * FROM $table_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order ASC, name ASC"
            );
            $fallback_staff = class_exists( 'YATOON_Staff_Locations' ) ? YATOON_Staff_Locations::filter_staff( (array) $fallback_staff, $svc_id, $booking_location_id ) : $fallback_staff;
            return $fallback_staff;
        };

        if ($multi_services && is_array($multi_services) && count($multi_services) > 1) {
            // Keep uncertain external attempts durable across AJAX requests and
            // local transaction rollback. Never reassign an unresolved attempt:
            // doing so changes its provider idempotency keys and can duplicate it.
            $square_attempt_key = 'yatoon_sq_group_' . hash( 'sha256', $this->square_api->get_location_id() . '|' . $client_reference );
            $square_attempt = get_option( $square_attempt_key, false );
            if ( $square_attempt && 'rolled_back' !== ( $square_attempt['state'] ?? '' ) ) {
                $booking_error( __( 'This appointment attempt needs its Square result checked before retrying. Contact the salon with your reference.', 'yatoon-booking-system' ), 'square_group_reconciliation_required', 'check_booking', array( 'outcome_uncertain' => true ) );
            }
            $square_attempt_generation = 1 + (int) ( $square_attempt['generation'] ?? 0 );
            $square_attempt_started = false;
            $assigned_staff_ids = $this->resolve_square_group_staff( $multi_services, $start_time_obj, $get_eligible_for_service, $booking_location_id, $preferred_staff_map );
            if ( is_wp_error( $assigned_staff_ids ) ) {
                $unverified = in_array( $assigned_staff_ids->get_error_code(), array( 'square_availability_unverified', 'square_availability_check_timeout' ), true );
                $booking_error( $assigned_staff_ids->get_error_message(), $assigned_staff_ids->get_error_code(), $unverified ? 'retry' : 'edit_appointment', array( 'no_staff' => ! $unverified, 'retry_safe' => $unverified ) );
                return;
            }
            $is_any_staff_idx = array();
            foreach ( $multi_services as $idx => $svc_data ) {
                if ( empty( $svc_data['staff_id'] ) ) { $is_any_staff_idx[ $idx ] = true; }
            }

            $first_booking_id = null;
            $all_services_info = array();

            // Phase 1: Collect all segments + local metadata (no API calls yet)
            $segments_to_create = array(); // each entry: [seg, svc_row, stf_row, svc_start, svc_end, svc_price, svc_opts, svc_id, is_any_staff]
            $guest_cumulative_min = array();
            $growth_reserved_packages = array();

            foreach ($multi_services as $idx => $svc_data) {
                $guest_label = isset($svc_data['guest_label']) && $svc_data['guest_label'] !== ''
                    ? sanitize_text_field($svc_data['guest_label'])
                    : 'Me';
                $svc_id   = intval($svc_data['service_id'] ?? 0);
                $svc_opts = array_map('intval', (array) ( $svc_data['option_ids'] ?? array() ));

                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                $svc_row = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_services WHERE id = %d", $svc_id));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if (!$svc_row) { continue;
                }

                // 4.9.0: resolve_square_group_staff() returns a Square-verified employee
                // for every service or an error, so there is no unverified fallback.
                $stf_row = $assigned_staff_ids[ $idx ] ?? null;
                if (!$stf_row) {
                    $booking_error( __( 'The selected time is no longer available for the complete appointment. Please choose another time or professional.', 'yatoon-booking-system' ), 'no_qualified_staff', 'edit_appointment', array( 'no_staff' => true ) );
                    return;
                }

                // Resolve variation ID and duration
                // Separate Main option (has Square variation, single-select) from
                // Add-on options (multi-select, duration added on top of main).
                $var_id      = null;
                $var_dur     = intval($svc_row->duration_minutes);
                $var_ver     = null;
                $addon_extra = 0; // total extra minutes from Add-on options
                $addon_segments = array();

                if (!empty($svc_opts)) {
                    $ids_pl = implode(',', array_map('intval', $svc_opts));
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $all_opts = yatoon_db_get_results(
                        "SELECT * FROM $table_options_tb WHERE id IN ($ids_pl) ORDER BY CASE WHEN group_name = 'Add-on' THEN 1 ELSE 0 END, sort_order ASC, id ASC"
                    );
                    // Main option = group_name IS NULL or '' (single-select)
                    // Add-on option = group_name = 'Add-on'
                    $main_opt = null;
                    foreach ($all_opts as $o) {
                        $is_addon = ( isset($o->group_name) && $o->group_name === 'Add-on' );
                        if (!$is_addon && !$main_opt) {
                            $main_opt = $o; // first non-addon = main
                        }
                        if ($is_addon) {
                            $addon_extra += intval($o->duration_minutes); // add addon duration
                            $addon_segment = $this->square_api->booking_addon_segment( $o, $stf_row->square_id );
                            if ( is_wp_error( $addon_segment ) ) {
                                wp_send_json_error( array( 'message' => $addon_segment->get_error_message() ) );
                            }
                            if ( $addon_segment ) { $addon_segments[] = $addon_segment; }
                        }
                    }
                    if ($main_opt) {
                        $var_id  = $main_opt->square_id;
                        $var_ver = $main_opt->square_version ?? null;
                        if (intval($main_opt->duration_minutes) > 0) {
                            $var_dur = intval($main_opt->duration_minutes);
                        }
                    }
                }
                // Local/custom add-ons without a Square segment still reserve time.
                $catalog_total = $var_dur + $addon_extra;
                $var_dur = YATOON_Business_Hours::get_staff_service_duration( $svc_id, $stf_row->id, $catalog_total, $svc_opts );
                $staff_duration_delta = $var_dur - $catalog_total;
                $var_dur_sq = $catalog_total - array_sum( array_column( $addon_segments, 'duration_minutes' ) ) + $staff_duration_delta;
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                if (!$var_id) {
                    $opt = yatoon_db_get_row($wpdb->prepare(
                        "SELECT square_id, square_version FROM $table_options_tb WHERE service_id=%d AND square_id!='' AND COALESCE(group_name,'')!='Add-on' ORDER BY sort_order ASC,id ASC LIMIT 1", $svc_id
                    ));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    if ($opt) { $var_id = $opt->square_id;
$var_ver = $opt->square_version ?? null; }
                }
                if (!$var_id && !empty($svc_row->square_id)) {
                    $var_id  = $svc_row->square_id;
                    $var_ver = $svc_row->square_version ?? null;
                }
                if (!$var_id) {
                    // Never drop a paid-for service silently from the Square appointment.
                    yatoon_safe_log("Yatoon: No Square variation ID for service {$svc_id} ({$svc_row->name})");
                    $booking_error( __( 'A selected service is not synced with Square. Please contact the salon.', 'yatoon-booking-system' ), 'square_variation_missing', 'contact_salon' );
                    return;
                }

                // Get version if missing
                if (empty($var_ver)) {
                    $cat = $this->square_api->get_catalog_object($var_id);
                    if (!is_wp_error($cat) && isset($cat['object']['version'])) {
                        $var_ver = intval($cat['object']['version']);
                    }
                }

                // Calculate this service's start/end time
                if (!isset($guest_cumulative_min[ $guest_label ])) {
                    $guest_cumulative_min[ $guest_label ] = 0;
                }
                $svc_start = clone $start_time_obj;
                if ($guest_cumulative_min[ $guest_label ] > 0) {
                    $svc_start->modify("+{$guest_cumulative_min[$guest_label]} minutes");
                }
                $svc_end = clone $svc_start;
                $svc_end->modify("+{$var_dur} minutes"); // includes addon time

                if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::is_assigned( $stf_row->id, $svc_id, $booking_location_id ) ) {
                    /* translators: %s: service name. */
                    wp_send_json_error( array( 'message' => sprintf( __( '%s is not offered by the selected staff member at this location.', 'yatoon-booking-system' ), $svc_row->name ) ) );
                }

                // Build segment - Square uses the variation's own duration (no addon padding)
                $seg = array(
                    'duration_minutes'     => $var_dur_sq,
                    'service_variation_id' => $var_id,
                    'team_member_id'       => $stf_row->square_id,
                );
                if ($var_ver) { $seg['service_variation_version'] = intval($var_ver);
                }
                $square_segments = array_merge(array($seg), $addon_segments);

                // Resolve price: sum main option modifier + all addon modifiers
                $price_staff_id = ! empty( $svc_data['staff_id'] ) ? $stf_row->id : 0;
                $svc_price = YATOON_Business_Hours::get_staff_service_price( $svc_id, $price_staff_id, $svc_row->price, $booking_location_id );
                if (!empty($svc_opts)) {
                    $ids_pl = implode(',', array_map('intval', $svc_opts));
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $price_opts = yatoon_db_get_results(
                        "SELECT id, group_name, price_modifier, duration_minutes FROM $table_options_tb WHERE id IN ($ids_pl) ORDER BY sort_order ASC, id ASC"
                    );
                    $price_totals = yatoon_option_totals( $svc_price, $svc_row->duration_minutes, $price_opts );
                    $svc_price = $price_totals['price'];
                }

                if ( class_exists( 'YATOON_Dynamic_Pricing' ) ) {
                    // 4.10.2: price with the staff the customer chose (0 = any), exactly as the payment quote does.
                    $quote = YATOON_Dynamic_Pricing::quote( $svc_price, array( 'service_id' => $svc_id, 'staff_id' => $price_staff_id, 'location_id' => $booking_location_id, 'start_at' => $svc_start->format( 'Y-m-d H:i:s' ) ) );
                    $svc_price = (float) $quote['total'];
                }
                if ( class_exists( 'YATOON_Microsoft_Graph' ) && YATOON_Microsoft_Graph::is_busy( $svc_start, $svc_end, $stf_row->id ) ) {
                    wp_send_json_error( array( 'message' => __( 'That time is busy in Outlook Calendar. Please choose another time.', 'yatoon-booking-system' ) ) );
                }

                // 4.10.2: package visits are reserved only after every service
                // has passed its checks (below). Reserving them here leaked a
                // visit whenever a later service failed (Outlook busy, location,
                // missing variation, technician preference).
                $booking_notes = $notes;
                $booking_benefit = array();
                $price_index = (int) $idx;
                $row_gender_preference=YATOON_Gender_Preference::row($svc_data);
                if (!YATOON_Gender_Preference::matches($stf_row->id,$row_gender_preference)) { $booking_error(YATOON_Gender_Preference::message(),'technician_preference_unavailable','choose_time'); }
                $is_any_staff = isset($is_any_staff_idx[ $idx ]) ? true : false;
                $design_fields = $design_reference_by_service[ $idx ] ?? array(
                    'design_attachment_id' => null,
                    'design_image_url'     => null,
                    'design_upload_token'  => '',
                );
                $segments_to_create[] = compact('row_gender_preference', 'seg', 'square_segments', 'svc_row', 'stf_row', 'svc_start', 'svc_end', 'svc_price', 'svc_opts', 'svc_id', 'is_any_staff', 'booking_notes', 'booking_benefit', 'guest_label', 'design_fields', 'price_index');
                $guest_cumulative_min[ $guest_label ] += $var_dur;
            }

            if (empty($segments_to_create)) {
                wp_send_json_error(array('message' => __('Failed to resolve services. Please ensure services are synced with Square.', 'yatoon-booking-system')));
            }

            // Every service passed: now reserve package visits and apply the
            // coupon, in the original service order. A failure from here on
            // goes through $rollback_square_group(), which releases them.
            foreach ( $segments_to_create as &$priced_entry ) {
                if ( class_exists( 'YATOON_Growth_Modules' ) ) {
                    $priced_entry['booking_benefit'] = YATOON_Growth_Modules::apply_customer_benefits_to_total( $priced_entry['svc_price'], $customer_email, $customer_phone, $growth_reserved_packages );
                    if ( ! empty( $priced_entry['booking_benefit']['type'] ) ) {
                        $priced_entry['svc_price'] = floatval( $priced_entry['booking_benefit']['total'] );
                        $priced_entry['booking_notes'] = trim( $priced_entry['booking_notes'] . "\n" . $priced_entry['booking_benefit']['note'] );
                    }
                }
                if ( $claimed_coupon && $priced_entry['svc_price'] > 0 && ( 'fixed' !== $claimed_coupon->discount_type || 0 === $priced_entry['price_index'] ) ) {
                    $coupon_discount = YATOON_Growth_Modules::compute_coupon_discount_for( $claimed_coupon, $priced_entry['svc_price'] );
                    if ( $coupon_discount > 0 ) {
                        $priced_entry['svc_price'] = max( 0, round( $priced_entry['svc_price'] - $coupon_discount, 2 ) );
                        $priced_entry['booking_notes'] = trim( $priced_entry['booking_notes'] . "\n" . sprintf( 'Coupon %s applied: -%s', $coupon_code, yatoon_money( $coupon_discount ) ) );
                    }
                }
            }
            unset( $priced_entry );

            // 4.9.0: the diagnostic-only local overlap query that ran here was removed.
            // It never blocked anything; Square confirms the exact team just below
            // (square_segments_available_at) under the location lock.

            // Phase 2: Create one Square booking per person. Square does not support
            // start_at offsets, and Me/Guest appointments must remain separate so
            // they can begin at the same time with different staff.
            $segments_by_guest = array();
            foreach ($segments_to_create as $entry) {
                $entry_guest_label = isset($entry['guest_label']) && $entry['guest_label'] !== '' ? $entry['guest_label'] : 'Me';
                if (!isset($segments_by_guest[ $entry_guest_label ])) {
                    $segments_by_guest[ $entry_guest_label ] = array();
                }
                $segments_by_guest[ $entry_guest_label ][] = $entry;
            }

            $created_square_booking_ids = array();
            $service_order_idx = 0;
            $square_group_transaction_started = false;
            $group_booking_id = $booking_group_id ? $booking_group_id : wp_generate_uuid4();
            $rollback_square_group = function ( $remote_outcome_known ) use ( &$created_square_booking_ids, &$square_attempt, &$square_attempt_started, $square_attempt_key, $segments_to_create, $claimed_coupon, $coupon_code ) {
                yatoon_db_query( 'ROLLBACK' );
                $verified = (bool) $remote_outcome_known;
                foreach ( array_unique( $created_square_booking_ids ) as $id ) {
                    $cancelled = $this->square_api->cancel_booking( $id );
                    if ( is_wp_error( $cancelled ) || ! in_array( $cancelled['booking']['status'] ?? '', array( 'CANCELLED_BY_SELLER', 'CANCELLED_BY_CUSTOMER' ), true ) ) { $verified = false; }
                }
                if ( class_exists( 'YATOON_Growth_Modules' ) ) {
                    foreach ( $segments_to_create as $entry ) {
                        if ( ! empty( $entry['booking_benefit']['type'] ) ) { YATOON_Growth_Modules::release_customer_benefit( $entry['booking_benefit'] ); }
                    }
                    if ( $claimed_coupon ) { YATOON_Growth_Modules::release_coupon( $coupon_code ); }
                }
                if ( $square_attempt_started ) {
                    $square_attempt['state'] = $verified ? 'rolled_back' : 'unknown';
                    $square_attempt['booking_ids'] = $created_square_booking_ids;
                    update_option( $square_attempt_key, $square_attempt, false );
                    $saved = get_option( $square_attempt_key, array() );
                    $verified = $verified && 'rolled_back' === ( $saved['state'] ?? '' );
                }
                return $verified;
            };
            $square_seller_notes = array();
            foreach ( $segments_by_guest as $label => $entries ) {
                $note = 'Online booking by ' . $customer_name . ( 'Me' !== $label ? '. Guest: ' . $label : '' );
                foreach ( $entries as $entry ) {
                    $addon_notes = class_exists( 'YATOON_Square_Modifiers' ) ? YATOON_Square_Modifiers::selection_note( $entry['svc_id'], $entry['svc_opts'] ) : '';
                    if ( $addon_notes ) { $note .= '. ' . $entry['svc_row']->name . ' add-ons: ' . $addon_notes; }
                    if ( ! empty( $entry['is_any_staff'] ) ) { $note .= '. Any available staff: ' . $entry['svc_row']->name; }
                }
                if ( mb_strlen( $note ) > 4096 ) { $booking_error( __( 'The add-on details are too long for Square. Please reduce the selection or contact the salon.', 'yatoon-booking-system' ), 'square_addon_note_limit', 'edit_appointment' ); }
                $square_seller_notes[ $label ] = $note;
            }
            foreach ($segments_by_guest as $booking_guest_label => $guest_entries) {
                $all_segs = array();
                foreach ($guest_entries as $guest_entry) {
                    $entry_segments = !empty($guest_entry['square_segments']) ? $guest_entry['square_segments'] : array($guest_entry['seg']);
                    $all_segs = array_merge($all_segs, $entry_segments);
                }
                $sq_payload = array(
                    'location_id'          => $this->square_api->get_location_id(),
                    'customer_id'          => $customer_id,
                    'start_at'             => $guest_entries[0]['svc_start']->format('c'),
                    'appointment_segments' => $all_segs,
                );
                if ($notes) { $sq_payload['customer_note'] = $notes;
                }
                $sq_payload['seller_note'] = $square_seller_notes[ $booking_guest_label ];

                // Final live safety lock: the complete appointment must still be
                // available for this exact start before anything is written.
                // Square may return a later opening in the search window; that
                // later opening must never satisfy the customer's chosen time.
                $final_availability = $this->invoke( 'square_segments_available_at', $all_segs, $sq_payload['start_at'], true );
                foreach ( $guest_entries as $entry ) {
                    if ( true !== $final_availability ) { break; }
                    $final_availability = $this->square_assignment_allowed( $entry['svc_id'], $entry['stf_row'], $entry['svc_start'], $entry['svc_end'], $entry['square_segments'], $booking_location_id );
                    if ( true !== $final_availability ) { break; }
                }
                if ( true !== $final_availability ) {
                    $cancellation_verified = $rollback_square_group( true );
                    if ( $cancellation_verified && is_wp_error( $final_availability ) ) {
                        $booking_error( $final_availability->get_error_message(), $final_availability->get_error_code(), 'retry', array( 'retry_safe' => true, 'outcome_uncertain' => false ) );
                    }
                    $booking_error( $cancellation_verified
                        ? __( 'The selected time is no longer available for the complete appointment. Please choose another time or professional.', 'yatoon-booking-system' )
                        : __( 'A guest appointment was created, but its cancellation could not be verified. Check Square or contact the salon before booking again.', 'yatoon-booking-system' ),
                        $cancellation_verified ? 'square_group_slot_changed' : 'square_group_cancellation_unknown',
                        $cancellation_verified ? 'edit_appointment' : 'check_booking',
                        array( 'no_staff' => true, 'outcome_uncertain' => ! $cancellation_verified ) );
                }

                $guest_idempotency_key = 'yatoon-booking-' . substr(
                    hash( 'sha256', $client_reference . '|' . $square_attempt_generation . '|' . $booking_guest_label . '|' . wp_json_encode( $sq_payload ) ),
                    0,
                    48
                );
                if ( ! $square_group_transaction_started ) {
                    $square_attempt = array( 'state' => 'pending', 'generation' => $square_attempt_generation, 'start_at' => $formatted_start, 'created_at' => time() );
                    if ( false === get_option( $square_attempt_key, false ) ) { add_option( $square_attempt_key, $square_attempt, '', false ); }
                    else { update_option( $square_attempt_key, $square_attempt, false ); }
                    if ( get_option( $square_attempt_key, false ) !== $square_attempt ) {
                        $booking_error( __( 'Appointment recovery could not be saved. Please try again.', 'yatoon-booking-system' ), 'square_group_recovery_unavailable' );
                    }
                    $square_attempt_started = true;
                    $square_group_transaction_started = true;
                    if ( false === yatoon_db_query( 'START TRANSACTION' ) ) {
                        $rollback_square_group( true );
                        $booking_error( __( 'The booking database could not start a safe transaction. Please try again.', 'yatoon-booking-system' ), 'booking_transaction_unavailable' );
                    }
                }
                $sq_resp = $this->square_api->create_booking( $sq_payload, $guest_idempotency_key );
                if ( is_wp_error( $sq_resp ) || empty( $sq_resp['booking']['id'] ) || ! in_array( $sq_resp['booking']['status'] ?? '', array( 'ACCEPTED', 'PENDING' ), true ) ) {
                    $error_data = is_wp_error( $sq_resp ) ? (array) $sq_resp->get_error_data() : array();
                    $http_status = (int) ( $error_data['status'] ?? 0 );
                    $rejected = is_wp_error( $sq_resp )
                        ? ( 'api_error' === $sq_resp->get_error_code() && $http_status >= 400 && $http_status < 500 && 408 !== $http_status )
                        : ( ! empty( $sq_resp['errors'] ) && empty( $sq_resp['booking'] ) );
                    $verified = $rollback_square_group( $rejected );
                    $booking_error( $verified
                        ? __( 'Square did not accept the complete appointment. Please review the available times.', 'yatoon-booking-system' )
                        : __( 'The complete Square appointment could not be verified. Contact the salon with your reference before booking again.', 'yatoon-booking-system' ),
                        $verified ? 'square_rejected_booking' : 'square_result_unknown',
                        $verified ? 'edit_appointment' : 'check_booking', array( 'outcome_uncertain' => ! $verified ) );
                }
            $sq_booking_id    = $sq_resp['booking']['id'];
                $created_square_booking_ids[] = $sq_booking_id;

                // Phase 3: Save each service segment to local DB. Segments for the
                // same person share a Square booking ID; other guests get their own.
                foreach ($guest_entries as $entry) {
                $booking_fields_for_row = $consent_booking_fields;
                if ($service_order_idx > 0) {
                    unset($booking_fields_for_row['deposit_paid'], $booking_fields_for_row['deposit_intent_id'], $booking_fields_for_row['deposit_amount'], $booking_fields_for_row['varies_deposit']);
                    $booking_fields_for_row['payment_status'] = ( $consent_booking_fields['payment_status'] ?? '' ) === 'paid' ? 'paid' : 'unpaid';
                }
                $row = array_merge( array(
                    'square_booking_id' => $sq_booking_id,
                    'customer_name'     => $customer_name,
                    'customer_email'    => $customer_email,
                    'customer_phone'    => $customer_phone,
                    'service_id'        => $entry['svc_id'],
                    'staff_id'          => $entry['stf_row']->id,
                    'start_time'        => $entry['svc_start']->format('Y-m-d H:i:s'),
                    'end_time'          => $entry['svc_end']->format('Y-m-d H:i:s'),
                    'status'            => $initial_status,
                    'notes'             => $entry['booking_notes'] ?? $notes,
                    'total_price'       => YATOON_Tax::payable_total( $entry['svc_price'], $entry['svc_id'] ) + ( 0 === $service_order_idx ? $tip_amount : 0 ),
                    'tip_amount'        => 0 === $service_order_idx ? $tip_amount : 0,
                    'square_synced'     => 1,
                    'payment_status'    => 'unpaid',
                    'is_any_staff'      => ! empty($entry['is_any_staff']) ? 1 : 0,
                    'gender_preference' => $entry['row_gender_preference'],
                    'group_booking_id'  => $group_booking_id,
                    'service_order'     => $service_order_idx,
                ), $client_reference_fields, $guest_label_field( $entry['guest_label'] ?? '' ), $booking_fields_for_row, $entry['design_fields'], YATOON_Tax::booking_fields( $entry['svc_price'], $entry['svc_id'] ) );
                $row_inserted = yatoon_db_insert($table_bookings, $row);
                if ( false === $row_inserted ) {
                    $rollback_square_group( true );
                    $booking_error(
                        __( 'Square accepted the appointment, but the local booking record could not be saved. Automatic cancellation was requested; check Square before trying again.', 'yatoon-booking-system' ),
                        'local_booking_insert_failed',
                        'check_booking',
                        array( 'outcome_uncertain' => true )
                    );
                }
                $local_id = $wpdb->insert_id;
                if (class_exists('YATOON_Growth_Modules') && !empty($entry['booking_benefit']['type'])) {
                    YATOON_Growth_Modules::record_booking_benefit($entry['booking_benefit'], $local_id);
                }
                if ($first_booking_id === null) { $first_booking_id = $local_id;
                }
                ++$service_order_idx;

                if (!empty($entry['svc_opts'])) {
                    foreach ($entry['svc_opts'] as $opt_id) {
                        if ( false === yatoon_db_insert($table_booking_options, array('booking_id' => $local_id, 'option_id' => $opt_id)) ) {
                            $rollback_square_group( true );
                            $booking_error(
                                __( 'Square accepted the appointment, but its service options could not be saved. Automatic cancellation was requested; check Square before trying again.', 'yatoon-booking-system' ),
                                'local_booking_options_failed',
                                'check_booking',
                                array( 'outcome_uncertain' => true )
                            );
                        }
                    }
                }

                $all_services_info[] = array(
                    'booking_id' => $local_id,
                    'service'    => $entry['svc_row'],
                    'staff'      => $entry['stf_row'],
                    'start_time' => $entry['svc_start']->format('Y-m-d H:i:s'),
                    'end_time'   => $entry['svc_end']->format('Y-m-d H:i:s'),
                    'start_at'   => $entry['svc_start']->format('c'),
                    'end_at'     => $entry['svc_end']->format('c'),
                    'duration_minutes' => max( 1, (int) round( ( $entry['svc_end']->getTimestamp() - $entry['svc_start']->getTimestamp() ) / 60 ) ),
                    'price'      => (float) $row['total_price'],
                    'option_ids' => array_values( array_map( 'intval', (array) $entry['svc_opts'] ) ),
                    'guest_label' => $entry['guest_label'] ?? '',
                );
                }
                // Square can normalize catalog durations. Re-read the returned
                // segment sequence immediately so local rows match Square from
                // the moment the booking is created, not only after cron runs.
                if (!empty($sq_resp['booking'])) {
                    yatoon_reconcile_square_booking_segments($sq_resp['booking']);
                }
            }

            if (empty($all_services_info)) {
                yatoon_db_query( 'ROLLBACK' );
                wp_send_json_error(array('message' => __('Failed to create any bookings. Please ensure services are synced with Square.', 'yatoon-booking-system')));
            }

            if ( false === yatoon_db_query( 'COMMIT' ) ) {
                yatoon_db_query( 'ROLLBACK' );
                $booking_error(
                    __( 'Square accepted the appointment, but WordPress could not confirm the local save. Check Square and Bookings before trying again.', 'yatoon-booking-system' ),
                    'local_booking_commit_unknown',
                    'check_booking',
                    array( 'outcome_uncertain' => true )
                );
            }


            // A committed client_reference is the durable success deduplication.
            // Older schemas retain the marker so an identical request cannot write again.
            if ( ! empty( $client_reference_fields['client_reference'] ) ) { delete_option( $square_attempt_key ); }
            $square_group_total = array_sum(array_column($all_services_info, 'price'));


            // Send confirmation email for multi-service
            $booking_data_multi = array(
                'customer_name'  => $customer_name,
                'customer_email' => $customer_email,
                'customer_phone' => $customer_phone,
                'start_time'     => $all_services_info[0]['start_time'],
                'end_time'       => end($all_services_info)['end_time'],
                'start_at'       => $all_services_info[0]['start_at'],
                'end_at'         => end($all_services_info)['end_at'],
                'total_price'    => $square_group_total,
                'gift_card_amount' => 0.0,
                'amount_due' => max(0, round($square_group_total, 2)),
                'notes'          => $notes,
                'services_info'  => $all_services_info,
                'manage_token'   => $first_booking_id ? Yatoon_Manage_Booking::create_token( $first_booking_id ) : '',
                'booking_id'     => $first_booking_id,
            ) + $consent_booking_fields;
            $booking_data_multi['manage_url'] = ! empty( $booking_data_multi['manage_token'] )
                ? Yatoon_Manage_Booking::get_manage_url( $booking_data_multi['manage_token'] )
                : '';
            $booking_data_multi['design_references'] = array_values($design_reference_by_service);
            $booking_data_multi['calendar_url'] = YATOON_Calendar_Links::get_calendar_url( $first_booking_id, $booking_data_multi['manage_token'] ?? '' );
            if ($coupon_code && class_exists('YATOON_Growth_Modules')) {
                YATOON_Growth_Modules::mark_coupon_used($coupon_code);
            }
            // Build combined service name for multi-service email
            $combined_service_names_sq = array_map(function ( $si ) {
 return $si['service']->name;
}, $all_services_info);
            $combined_service_obj_sq = clone $all_services_info[0]['service'];
            $combined_service_obj_sq->name = implode(', ', $combined_service_names_sq);
            $booking_data_multi['duration_minutes'] = yatoon_effective_booking_duration_minutes( $booking_data_multi, $combined_service_obj_sq );
            $combined_service_obj_sq->duration_minutes = $booking_data_multi['duration_minutes'];

            if (get_option('yatoon_send_confirmation_email', '1') === '1') {
                $this->invoke('send_confirmation_email', $booking_data_multi, $combined_service_obj_sq, $all_services_info[0]['staff']);
            }
            $this->invoke('notify_admin_new_booking', $booking_data_multi, $combined_service_obj_sq, $all_services_info[0]['staff']);
            YATOON_Twilio::send_customer_confirmation($booking_data_multi, $combined_service_obj_sq, $all_services_info[0]['staff']);
            YATOON_Twilio::send_admin_alert($booking_data_multi, $combined_service_obj_sq, $all_services_info[0]['staff']);
            if ( class_exists( 'YATOON_WhatsApp' ) ) {
                YATOON_WhatsApp::send_customer_confirmation($booking_data_multi, $combined_service_obj_sq, $all_services_info[0]['staff']);
                YATOON_WhatsApp::send_admin_alert($booking_data_multi, $combined_service_obj_sq, $all_services_info[0]['staff']);
            }

            // Schedule reminder + review request emails
            do_action( 'yatoon_booking_created', array_merge( $booking_data_multi, array( 'booking_id' => $first_booking_id ) ) );

            wp_send_json_success(array(
                'message'       => __('Booking created successfully!', 'yatoon-booking-system'),
                'booking_id'    => $first_booking_id,
                'manage_url'    => $booking_data_multi['manage_url'],
                'calendar_url'  => $booking_data_multi['calendar_url'],
                'service_name'  => $combined_service_obj_sq->name ?? '',
                'start_at'      => $booking_data_multi['start_at'],
                'end_at'        => $booking_data_multi['end_at'],
                'confirmed_services' => array_map( static function ( $item ) {
                    return array(
                        'service_id'       => intval( $item['service']->id ?? 0 ),
                        'staff_id'         => intval( $item['staff']->id ?? 0 ),
                        'staff_name'       => (string) ( $item['staff']->name ?? '' ),
                        'guest_label'      => (string) ( $item['guest_label'] ?? '' ),
                        'start_at'         => (string) ( $item['start_at'] ?? '' ),
                        'end_at'           => (string) ( $item['end_at'] ?? '' ),
                        'duration_minutes' => intval( $item['duration_minutes'] ?? 0 ),
                    );
                }, $all_services_info ),
                'square_synced' => true,
                'mode'          => 'square',
                'woocommerce_checkout_url' => class_exists('YATOON_WooCommerce') ? YATOON_WooCommerce::checkout_url($first_booking_id) : '',
                'design_attachment_id' => $design_reference_fields['design_attachment_id'] ?? 0,
                'design_image_url' => $design_reference_fields['design_image_url'] ?? '',
                'design_upload_token' => $design_reference_fields['design_upload_token'] ?? '',
            ));
        }

        $single_attempt_key = 'yatoon_sq_single_' . hash( 'sha256', $this->square_api->get_location_id() . '|' . $client_reference );
        if ( get_option( $single_attempt_key, false ) ) {
            $booking_error( __( 'This appointment attempt needs its Square result checked before retrying. Contact the salon with your reference.', 'yatoon-booking-system' ), 'square_single_reconciliation_required', 'check_booking', array( 'outcome_uncertain' => true ) );
        }
        if ( 0 === (int) $requested_staff_id ) {
            $assignment = $this->resolve_square_group_staff(
                array( array( 'service_id' => $service_id, 'staff_id' => 0, 'gender_preference' => $gender_preference, 'option_ids' => $selected_options, 'guest_label' => 'Me' ) ),
                $start_time_obj, $get_eligible_for_service, $booking_location_id, $preferred_staff_map
            );
            if ( is_wp_error( $assignment ) ) {
                $unverified = in_array( $assignment->get_error_code(), array( 'square_availability_unverified', 'square_availability_check_timeout' ), true );
                $booking_error( $assignment->get_error_message(), $assignment->get_error_code(), $unverified ? 'retry' : 'edit_appointment', array( 'no_staff' => ! $unverified, 'retry_safe' => $unverified ) );
            }
            $staff = $assignment[0];
            $total_duration = YATOON_Business_Hours::get_staff_service_duration( $service_id, $staff->id, $ctx['base_total_duration'] ?? $total_duration, $selected_options );
            $start_time = clone $start_time_obj;
            $end_time = clone $start_time; $end_time->modify( "+{$total_duration} minutes" );
        }

        // -- Single-service Square booking ---------------------------------------
        // Main service segment
        $seg = array(
            'duration_minutes'     => intval($selected_variation_duration),
            'service_variation_id' => $selected_variation_id,
            'team_member_id'       => $staff->square_id,
        );
        if ($selected_variation_version) {
            $seg['service_variation_version'] = intval($selected_variation_version);
        }

        // Build all appointment segments: main + any Add-on options that have a Square variation ID
        $all_single_segs = array($seg);
        if (!empty($selected_options)) {
            $table_options_addon = $wpdb->prefix . 'yatoon_service_options';
            $addon_ids_str = implode(',', array_map('intval', $selected_options));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $addon_opts = yatoon_db_get_results(
                "SELECT * FROM $table_options_addon WHERE id IN ($addon_ids_str) ORDER BY sort_order ASC, id ASC"
            );
            foreach ($addon_opts as $addon_opt) {
                $is_addon_seg = ( isset($addon_opt->group_name) && $addon_opt->group_name === 'Add-on' );
                if ( $is_addon_seg ) {
                    $addon_segment = $this->square_api->booking_addon_segment( $addon_opt, $staff->square_id );
                    if ( is_wp_error( $addon_segment ) ) {
                        wp_send_json_error( array( 'message' => $addon_segment->get_error_message() ) );
                    }
                    if ( $addon_segment ) { $all_single_segs[] = $addon_segment; }
                }
            }
        }

        $all_single_segs[0]['duration_minutes'] = max( 1, $total_duration - array_sum( array_column( array_slice( $all_single_segs, 1 ), 'duration_minutes' ) ) );

        $booking_payload = array(
            'location_id'          => $this->square_api->get_location_id(),
            'customer_id'          => $customer_id,
            'start_at'             => $formatted_start,
            'appointment_segments' => $all_single_segs,
        );
        if ($notes) { $booking_payload['customer_note'] = $notes;
        }
        // Add seller_note - flag if staff was auto-assigned (any available)
        $single_seller_note = 'Online booking by ' . $customer_name;
        if (!empty($addon_names_for_note)) {
            $single_seller_note .= '. Add-ons: ' . implode(', ', $addon_names_for_note);
        }
        // staff_id now contains the concrete Square team member selected from
        // the live availability response. Use the original request to retain
        // the customer's Any Staff choice in Square's merchant-facing note.
        if ((int) $requested_staff_id === 0) {
            $single_seller_note .= '. Booked with any available staff: ' . $service->name;
        }
        if ( mb_strlen( $single_seller_note ) > 4096 ) { $booking_error( __( 'The add-on details are too long for Square. Please reduce the selection or contact the salon.', 'yatoon-booking-system' ), 'square_addon_note_limit', 'edit_appointment' ); }
        $booking_payload['seller_note'] = $single_seller_note;

        // Recheck the complete service + add-on duration at the exact requested
        // start immediately before creation. This closes the race where a later
        // Square opening (for example 5:00 PM) was accepted for 4:45 PM.
        $final_availability = $this->invoke( 'square_segments_available_at', $all_single_segs, $formatted_start, true );
        if ( true === $final_availability ) { $final_availability = $this->square_assignment_allowed( $service_id, $staff, $start_time, $end_time, $all_single_segs, $booking_location_id ); }
        if ( true !== $final_availability ) {
            if ( class_exists( 'YATOON_Growth_Modules' ) && $claimed_coupon ) {
                YATOON_Growth_Modules::release_coupon( $coupon_code );
            }
            wp_send_json_error( array( 'message' => __( 'Sorry, the selected staff member is not available at this time. Please choose a different time or staff.', 'yatoon-booking-system' ) ) );
        }

        $booking_idempotency_key = 'yatoon-booking-' . substr(
            hash( 'sha256', $client_reference . '|single|' . wp_json_encode( $booking_payload ) ),
            0,
            48
        );
        if (!YATOON_Gender_Preference::matches($staff->id,$gender_preference)) { $booking_error(YATOON_Gender_Preference::message(),'technician_preference_unavailable','choose_time'); }
        $single_attempt = array( 'state' => 'submitting', 'staff_id' => (int) $staff->id, 'idempotency_key' => $booking_idempotency_key, 'start_at' => $formatted_start, 'segments' => $all_single_segs );
        if ( ! add_option( $single_attempt_key, $single_attempt, '', false ) || get_option( $single_attempt_key, false ) !== $single_attempt ) {
            $booking_error( __( 'The appointment attempt could not be recorded safely. Please try again.', 'yatoon-booking-system' ), 'square_attempt_storage_failed', 'retry', array( 'retry_safe' => true ) );
        }
        $square_response   = $this->square_api->create_booking( $booking_payload, $booking_idempotency_key );
        $square_booking_id = null;

        if (is_wp_error($square_response)) {
            $error_data = $square_response->get_error_data();
            $http_status = (int) ( ( (array) $error_data )['status'] ?? 0 );
            $rejected = ( 'api_error' === $square_response->get_error_code() && $http_status >= 400 && $http_status < 500 && 408 !== $http_status )
                || 0 === strpos( $square_response->get_error_code(), 'staff_hours_' );
            if ( $rejected ) { delete_option( $single_attempt_key ); }
            $booking_error( $square_response->get_error_message(), $rejected ? 'square_rejected_booking' : 'square_result_unknown', $rejected ? 'edit_appointment' : 'check_booking', array( 'outcome_uncertain' => ! $rejected ) );
        }
        if (isset($square_response['booking']['id']) && in_array( $square_response['booking']['status'] ?? '', array( 'ACCEPTED', 'PENDING' ), true )) {
            $square_booking_id = $square_response['booking']['id'];
        } else {
            $sq_err = '';
            if (isset($square_response['errors'])) {
                $sq_err = ' ' . implode(' ', array_column($square_response['errors'], 'detail'));
            }
            $rejected = ! empty( $square_response['errors'] ) && empty( $square_response['booking'] );
            if ( $rejected ) { delete_option( $single_attempt_key ); }
            $booking_error( __( 'Square could not confirm this appointment.', 'yatoon-booking-system' ) . $sq_err, $rejected ? 'square_rejected_booking' : 'square_result_unknown', $rejected ? 'edit_appointment' : 'check_booking', array( 'outcome_uncertain' => ! $rejected ) );
        }

        $single_attempt['state'] = 'accepted';
        $single_attempt['square_booking_id'] = $square_booking_id;
        update_option( $single_attempt_key, $single_attempt, false );

        $booking_notes = $notes;
        $booking_benefit = array();
        if (class_exists('YATOON_Growth_Modules')) {
            $booking_benefit = YATOON_Growth_Modules::apply_customer_benefits_to_total($total_price, $customer_email, $customer_phone);
            if (!empty($booking_benefit['type'])) {
                $total_price = floatval($booking_benefit['total']);
                $booking_notes = trim($booking_notes . "\n" . $booking_benefit['note']);
            }
        }
        if ($claimed_coupon && $total_price > 0) {
            $coupon_result = array(
                'valid'    => true,
                'discount' => YATOON_Growth_Modules::compute_coupon_discount_for($claimed_coupon, $total_price),
            );
            if ($coupon_result['discount'] > 0) {
                $total_price = max(0, round($total_price - floatval($coupon_result['discount']), 2));
                $booking_notes = trim($booking_notes . "\n" . sprintf('Coupon %s applied: -%s', $coupon_code, yatoon_money($coupon_result['discount'])));
            }
        }

        // Save the full payable amount. Gift credit and the booking balance are
        // changed together under row locks only after the booking has an ID.
        $square_booking_payable = YATOON_Tax::payable_total( max(0, round((float) $total_price, 2)), $service_id ) + $tip_amount;
        $booking_data = array_merge( array(
            'square_booking_id' => $square_booking_id,
            'customer_name'     => $customer_name,
            'customer_email'    => $customer_email,
            'customer_phone'    => $customer_phone,
            'service_id'        => $service_id,
            'staff_id'          => $staff->id,
            'start_time'        => $start_time->format('Y-m-d H:i:s'),
            'end_time'          => $end_time->format('Y-m-d H:i:s'),
            'status'            => $initial_status,
            'notes'             => $booking_notes,
            'total_price'       => $square_booking_payable,
            'tip_amount'        => $tip_amount,
            'square_synced'     => 1,
            'payment_status'    => 'unpaid',
            'is_any_staff'      => ( (int) $requested_staff_id === 0 ) ? 1 : 0,
            'gender_preference' => $gender_preference,
            'group_booking_id'  => $booking_group_id ? $booking_group_id : null,
        ), $client_reference_fields, $consent_booking_fields, YATOON_Tax::booking_fields( $total_price, $service_id ) );
        $result = YATOON_Change_Service_Safety::insert_booking_selection($booking_data, $selected_options);
        if ($result === false) {
            // Log the real MySQL error so this can actually be diagnosed next
            // time, instead of just "Failed to save booking" with no trace.
            if (function_exists('yatoon_safe_log')) {
                yatoon_safe_log( 'Booking insert failed: ' . $wpdb->last_error . ' | fields: ' . implode( ',', array_keys( $booking_data ) ) );
            }
            // Square booking already created but local insert failed: roll back
            // the local benefit + coupon reservations so the customer balance
            // is not silently consumed. (The Square booking remains and admin
            // will see it on next sync; this is the lesser of two evils.)
            if (class_exists('YATOON_Growth_Modules')) {
                if (!empty($booking_benefit['type'])) { YATOON_Growth_Modules::release_customer_benefit($booking_benefit);
                }
                if ($claimed_coupon) { YATOON_Growth_Modules::release_coupon($coupon_code);
                }
            }
            $booking_error(
                __( 'Square confirmed the appointment, but WordPress could not save it locally. Contact the salon with this reference before starting another booking.', 'yatoon-booking-system' ),
                'local_booking_insert_failed',
                'contact_salon',
                array( 'outcome_uncertain' => true )
            );
        }
        $booking_id = $result;
        if ( ! empty( $client_reference_fields['client_reference'] ) ) { delete_option( $single_attempt_key ); }
        // Email and reminder payloads need the option IDs, but the selection is
        // stored in yatoon_booking_options rather than a bookings table column.
        $booking_data['selected_options'] = array_values( array_map( 'absint', (array) $selected_options ) );
        if (class_exists('YATOON_Growth_Modules') && !empty($booking_benefit['type'])) {
            YATOON_Growth_Modules::record_booking_benefit($booking_benefit, $booking_id);
        }
        if ($coupon_code && class_exists('YATOON_Growth_Modules')) {
            YATOON_Growth_Modules::mark_coupon_used($coupon_code);
        }

        // Generate manage token for customer self-service
        $booking_data['manage_token'] = Yatoon_Manage_Booking::create_token( $booking_id );
        $booking_data['booking_id'] = $booking_id;
        $booking_data['manage_url'] = ! empty( $booking_data['manage_token'] )
            ? Yatoon_Manage_Booking::get_manage_url( $booking_data['manage_token'] )
            : '';
        $booking_data['calendar_url'] = YATOON_Calendar_Links::get_calendar_url( $booking_id, $booking_data['manage_token'] ?? '' );

        if (get_option('yatoon_send_confirmation_email', '1') === '1') {
            $this->invoke('send_confirmation_email', $booking_data, $service, $staff);
        }

        YATOON_Twilio::send_customer_confirmation($booking_data, $service, $staff);
        YATOON_Twilio::send_admin_alert($booking_data, $service, $staff);
        if ( class_exists( 'YATOON_WhatsApp' ) ) {
            YATOON_WhatsApp::send_customer_confirmation($booking_data, $service, $staff);
            YATOON_WhatsApp::send_admin_alert($booking_data, $service, $staff);
        }

        if (YATOON_Google_Calendar::is_enabled()) {
            $google_event_id = YATOON_Google_Calendar::add_event($booking_data, $service, $staff);
            if ($google_event_id) {
                yatoon_db_update($table_bookings, array('google_event_id'=>$google_event_id), array('id'=>$booking_id), array('%s'), array('%d'));
            }
        }

        // Schedule reminder + review request emails
        do_action( 'yatoon_booking_created', array_merge( $booking_data, array( 'booking_id' => $booking_id ) ) );

        wp_send_json_success(array(
            'message'      => __('Booking created successfully!', 'yatoon-booking-system'),
            'booking_id'   => $booking_id,
            'manage_url'   => $booking_data['manage_url'],
            'calendar_url' => $booking_data['calendar_url'],
            'service_name' => $service->name ?? '',
            'start_at'     => $start_time->format('c'),
            'end_at'       => $end_time->format('c'),
            'confirmed_services' => array( array(
                'service_id'       => intval( $service_id ),
                'staff_id'         => intval( $staff->id ),
                'staff_name'       => (string) ( $staff->name ?? '' ),
                'start_at'         => $start_time->format('c'),
                'end_at'           => $end_time->format('c'),
                'duration_minutes' => max( 1, (int) round( ( $end_time->getTimestamp() - $start_time->getTimestamp() ) / 60 ) ),
            ) ),
            'square_synced'=> true,
            'mode'         => 'square',
            'woocommerce_checkout_url' => class_exists('YATOON_WooCommerce') ? YATOON_WooCommerce::checkout_url($booking_id) : '',
            'design_attachment_id' => $design_reference_fields['design_attachment_id'] ?? 0,
            'design_image_url' => $design_reference_fields['design_image_url'] ?? '',
            'design_upload_token' => $design_reference_fields['design_upload_token'] ?? '',
        ));
    }
}
