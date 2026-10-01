<?php
// The request is authenticated in YATOON_Booking_Creator::handle(), which runs
// check_ajax_referer( 'yatoon_frontend_nonce', 'nonce' ) as its first statement
// and only then routes into this branch. The nonce check is therefore no longer
// in the same file as these $_POST reads, which is all the sniff can see.
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
/**
 * Local-mode booking creation (the plugin's own tables).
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

trait YATOON_Booking_Local {

    /**
     * Create the booking in the plugin's own tables (Local mode).
     *
     * Split out of handle() in the 2026-09 maintainability pass; the moved
     * lines are unchanged. Covers the multi-service group path and the
     * single-service path, and answers the request on every success path.
     *
     * @param array $ctx              handle()'s scope at the branch point (get_defined_vars()).
     * @param float $gift_card_amount By reference -- shared with the gift-card closures
     *                                handle() created with `use (&$gift_card_amount)`.
     * @return void
     */
    private function create_local_booking( array $ctx, &$gift_card_amount ) {
        global $wpdb;

        // State inherited from handle(). Copied name by name, and only when
        // handle() actually holds it, so anything undefined at the call site
        // stays undefined here and isset()/empty()/compact() below behave
        // exactly as they did before this branch was moved out.
        if ( array_key_exists( 'booking_data', $ctx ) ) { $booking_data = $ctx['booking_data']; }
        if ( array_key_exists( 'base_total_duration', $ctx ) ) { $base_total_duration = $ctx['base_total_duration']; }
        if ( array_key_exists( 'booking_error', $ctx ) ) { $booking_error = $ctx['booking_error']; }
        if ( array_key_exists( 'booking_group_id', $ctx ) ) { $booking_group_id = $ctx['booking_group_id']; }
        if ( array_key_exists( 'booking_location_id', $ctx ) ) { $booking_location_id = $ctx['booking_location_id']; }
        if ( array_key_exists( 'claimed_coupon', $ctx ) ) { $claimed_coupon = $ctx['claimed_coupon']; }
        if ( array_key_exists( 'client_reference_fields', $ctx ) ) { $client_reference_fields = $ctx['client_reference_fields']; }
        if ( array_key_exists( 'consent_booking_fields', $ctx ) ) { $consent_booking_fields = $ctx['consent_booking_fields']; }
        if ( array_key_exists( 'coupon_code', $ctx ) ) { $coupon_code = $ctx['coupon_code']; }
        if ( array_key_exists( 'custom_field_values', $ctx ) ) { $custom_field_values = $ctx['custom_field_values']; }
        if ( array_key_exists( 'customer_email', $ctx ) ) { $customer_email = $ctx['customer_email']; }
        if ( array_key_exists( 'customer_name', $ctx ) ) { $customer_name = $ctx['customer_name']; }
        if ( array_key_exists( 'customer_phone', $ctx ) ) { $customer_phone = $ctx['customer_phone']; }
        if ( array_key_exists( 'design_reference_by_service', $ctx ) ) { $design_reference_by_service = $ctx['design_reference_by_service']; }
        if ( array_key_exists( 'design_reference_fields', $ctx ) ) { $design_reference_fields = $ctx['design_reference_fields']; }
        if ( array_key_exists( 'end_time', $ctx ) ) { $end_time = $ctx['end_time']; }
        if ( array_key_exists( 'gift_card_code', $ctx ) ) { $gift_card_code = $ctx['gift_card_code']; }
        if ( array_key_exists( 'gift_settle', $ctx ) ) { $gift_settle = $ctx['gift_settle']; }
        if ( array_key_exists( 'guest_label', $ctx ) ) { $guest_label = $ctx['guest_label']; }
        if ( array_key_exists( 'guest_label_field', $ctx ) ) { $guest_label_field = $ctx['guest_label_field']; }
        if ( array_key_exists( 'initial_status', $ctx ) ) { $initial_status = $ctx['initial_status']; }
        if ( array_key_exists( 'local_booking_id', $ctx ) ) { $local_booking_id = $ctx['local_booking_id']; }
        if ( array_key_exists( 'manage_token', $ctx ) ) { $manage_token = $ctx['manage_token']; }
        if ( array_key_exists( 'notes', $ctx ) ) { $notes = $ctx['notes']; }
        if ( array_key_exists( 'option_totals', $ctx ) ) { $option_totals = $ctx['option_totals']; }
        if ( array_key_exists( 'platform', $ctx ) ) { $platform = $ctx['platform']; }
        if ( array_key_exists( 'price_staff_id', $ctx ) ) { $price_staff_id = $ctx['price_staff_id']; }
        if ( array_key_exists( 'requested_staff_id', $ctx ) ) { $requested_staff_id = $ctx['requested_staff_id']; }
        if ( array_key_exists( 'selected_options', $ctx ) ) { $selected_options = $ctx['selected_options']; }
        if ( array_key_exists( 'service', $ctx ) ) { $service = $ctx['service']; }
        if ( array_key_exists( 'service_id', $ctx ) ) { $service_id = $ctx['service_id']; }
        if ( array_key_exists( 'services_json_input', $ctx ) ) { $services_json_input = $ctx['services_json_input']; }
        if ( array_key_exists( 'staff', $ctx ) ) { $staff = $ctx['staff']; }
        if ( array_key_exists( 'staff_id', $ctx ) ) { $staff_id = $ctx['staff_id']; }
        if ( array_key_exists( 'start_at', $ctx ) ) { $start_at = $ctx['start_at']; }
        if ( array_key_exists( 'start_time', $ctx ) ) { $start_time = $ctx['start_time']; }
        if ( array_key_exists( 'table_booking_options', $ctx ) ) { $table_booking_options = $ctx['table_booking_options']; }
        if ( array_key_exists( 'table_bookings', $ctx ) ) { $table_bookings = $ctx['table_bookings']; }
        if ( array_key_exists( 'table_services', $ctx ) ) { $table_services = $ctx['table_services']; }
        if ( array_key_exists( 'table_ss_local', $ctx ) ) { $table_ss_local = $ctx['table_ss_local']; }
        if ( array_key_exists( 'table_staff', $ctx ) ) { $table_staff = $ctx['table_staff']; }
        if ( array_key_exists( 'tip_amount', $ctx ) ) { $tip_amount = $ctx['tip_amount']; }
        if ( array_key_exists( 'total_price', $ctx ) ) { $total_price = $ctx['total_price']; }

        if ($platform !== 'square') {
            // Local mode booking flow - mirrors Square flow but uses local DB
            // ------------------------------------------------------------
            $timezone_local  = yatoon_timezone_string( $booking_location_id ?: null );
            $tz_obj_local    = new DateTimeZone($timezone_local);
            $start_time_obj  = new DateTime($start_at, $tz_obj_local);

            $table_options_local = $wpdb->prefix . 'yatoon_service_options';
            $table_ss_local      = $wpdb->prefix . 'yatoon_staff_services';

            // Helper: get eligible staff for a service
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $get_eligible_local = function ( $svc_id ) use ( $wpdb, $table_staff, $table_ss_local, $start_at, $booking_location_id, $customer_email ) {
                $assigned = yatoon_db_get_results($wpdb->prepare(
                    "SELECT s.* FROM $table_staff s
                     INNER JOIN $table_ss_local ss ON s.id = ss.staff_id
                     WHERE ss.service_id = %d AND s.is_active=1 AND s.is_bookable=1
                     ORDER BY s.sort_order ASC, s.name ASC",
                    $svc_id
                ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if (empty($assigned)) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
                    $assigned = yatoon_db_get_results("SELECT * FROM $table_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order ASC, name ASC");
                }
                if ( class_exists( 'YATOON_Staff_Locations' ) ) {
                    $assigned = YATOON_Staff_Locations::filter_staff( (array) $assigned, $svc_id, $booking_location_id );
                }
                return class_exists('YATOON_Salon_Operations') ? YATOON_Salon_Operations::rank_staff((array) $assigned, $svc_id, $start_at, $customer_email) : $assigned;
            };

            $services_json_local  = $services_json_input;
            $multi_services_local = $services_json_local ? json_decode($services_json_local, true) : null;

            // ===== MULTI-SERVICE LOCAL BOOKING ===============================
            if ($multi_services_local && is_array($multi_services_local) && count($multi_services_local) > 1) {

                // -- Staff assignment -----------------------------------------
                $assigned_local       = array();
                // Track staff usage per guest_label so different guests can share
                // the same staff member (they start at the same time, not sequentially).
                $used_staff_per_guest = array(); // guest_label => [staff_id, ...]

                // Pass 1: named staff
                foreach ($multi_services_local as $idx => $svc_data) {
                    $svc_stf     = intval($svc_data['staff_id'] ?? 0);
                    $guest_label = isset($svc_data['guest_label']) && $svc_data['guest_label'] !== '' ? $svc_data['guest_label'] : 'Me';
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    if ($svc_stf > 0) {
                        $stf_row = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_staff WHERE id = %d AND is_active=1 AND is_bookable=1", $svc_stf));
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        if ($stf_row) {
                            $assigned_local[ $idx ] = $stf_row;
                            $used_staff_per_guest[ $guest_label ][] = intval($stf_row->id);
                        }
                    }
                }

                // Pass 2: any staff - prefer unused staff, but never assign a staff
                // to two services whose time windows overlap (across any guest).
                // Pre-compute offset+duration per index so we can check overlaps.
	                {
	                    $pos_dur_local = array();
	                    $guest_off_tmp = array();
                    foreach ($multi_services_local as $idx => $svc_data) {
                        $gl  = isset($svc_data['guest_label']) && $svc_data['guest_label'] !== '' ? $svc_data['guest_label'] : 'Me';
                        $sid = intval($svc_data['service_id'] ?? 0);
                        $opts = array_map('intval', (array) ( $svc_data['option_ids'] ?? array() ));
	                        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
	                        $dur = intval(yatoon_db_get_var($wpdb->prepare("SELECT duration_minutes FROM $table_services WHERE id = %d", $sid)) ?: 60);
	                        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	                        if (!empty($opts)) {
	                            $ids_pl = implode(',', array_map('intval', $opts));
	                            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	                            $opt_rows = yatoon_db_get_results("SELECT * FROM $table_options_local WHERE id IN ($ids_pl) ORDER BY sort_order ASC, id ASC");
	                            $dur = yatoon_option_totals( 0, $dur, $opt_rows )['duration'];
	                        }
	                        $requested_staff_for_duration = intval( $svc_data['staff_id'] ?? 0 );
	                        $dur = YATOON_Business_Hours::get_staff_service_duration( $sid, $requested_staff_for_duration, max(1, $dur), $opts );
                        $off = $guest_off_tmp[ $gl ] ?? 0;
                        $pos_dur_local[ $idx ] = array('offset' => $off, 'duration' => $dur, 'guest_label' => $gl);
	                        $guest_off_tmp[ $gl ] = $off + $dur;
	                    }
	                }

                $local_candidate_available_for_window = function ( $candidate_staff_id, $offset_min, $duration_min, $resource_service_id = 0 ) use ( $wpdb, $table_bookings, $start_time_obj, $tz_obj_local, $booking_location_id ) {
	                    $candidate_staff_id = intval($candidate_staff_id);
	                    if ($candidate_staff_id <= 0) { return false;
                        }

	                    $svc_start_check = clone $start_time_obj;
	                    if (intval($offset_min) > 0) { $svc_start_check->modify('+' . intval($offset_min) . ' minutes');
                        }
                    $svc_end_check = clone $svc_start_check;
                    $svc_end_check->modify('+' . max(1, intval($duration_min)) . ' minutes');

                    if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::allows( $candidate_staff_id, $resource_service_id, $booking_location_id, $svc_start_check, $svc_end_check ) ) { return false;
                        }
	                    if ( class_exists( 'YATOON_Group_Appointments' ) && YATOON_Group_Appointments::staff_has_session_conflict( $candidate_staff_id, $svc_start_check, $svc_end_check ) ) { return false;
	                        }

	                    $slot_date = $svc_start_check->format('Y-m-d');
	                    $day_hours = YATOON_Business_Hours::get_day_hours($slot_date);
	                    if (!$day_hours) { return false;
                        }
                        if ( ! YATOON_Business_Hours::window_fits_day_hours( $day_hours, $svc_start_check, $svc_end_check ) ) { return false;
                        }

	                    // 4.7.0: buffer-aware, and the notice window is enforced
	                    // here too rather than only being hidden in the picker.
	                    if ( YATOON_Business_Hours::violates_booking_cutoff( $svc_start_check, $resource_service_id, $tz_obj_local )
	                        || YATOON_Business_Hours::violates_booking_horizon( $svc_start_check, $tz_obj_local ) ) { return false;
                        }
	                    $conflict = YATOON_Business_Hours::staff_has_buffered_conflict(
	                        $candidate_staff_id,
	                        $resource_service_id,
	                        $svc_start_check,
	                        $svc_end_check
	                    );
	                    if ($conflict) { return false;
                        }
	                    if ($resource_service_id && class_exists('YATOON_Resources') && !YATOON_Resources::is_available($resource_service_id, $svc_start_check, $svc_end_check, 0, $booking_location_id)) { return false;
                        }
	                    if ( class_exists( 'YATOON_Microsoft_Graph' ) && YATOON_Microsoft_Graph::is_busy( $svc_start_check, $svc_end_check, $candidate_staff_id ) ) { return false;
                        }

	                    // 4.4.3: external calendar busy time (two-way Google sync).
	                    if (YATOON_Business_Hours::has_external_busy_conflict($candidate_staff_id, $svc_start_check, $svc_end_check)) { return false;
                        }

	                    return !YATOON_Business_Hours::has_staff_time_off_conflict($candidate_staff_id, $svc_start_check, $svc_end_check, $tz_obj_local);
	                };

	                $candidate_sets_local = array();
	                foreach ($multi_services_local as $idx => $svc_data) {
	                    $svc_id  = intval($svc_data['service_id'] ?? 0);
	                    $svc_stf = intval($svc_data['staff_id'] ?? 0);
	                    $candidates = array();
	                    if ($svc_stf > 0) {
	                        if (isset($assigned_local[ $idx ])) {
	                            $candidates[] = $assigned_local[ $idx ];
	                        }
	                    } else {
	                        $candidates = $get_eligible_local($svc_id);
	                    }
	                    $candidate_sets_local[ $idx ] = $candidates;
	                }

	                $assignment_is_available = function ( $candidate, $idx, $current_assignment ) use ( $pos_dur_local, $local_candidate_available_for_window, $multi_services_local ) {
	                    $cid = intval($candidate->id);
	                    $cur_off = $pos_dur_local[ $idx ]['offset'] ?? 0;
	                    $cur_dur = $pos_dur_local[ $idx ]['duration'] ?? 60;
	                    $cur_end = $cur_off + $cur_dur;
	                    $resource_service_id = intval($multi_services_local[ $idx ]['service_id'] ?? 0);
	                    if (!$local_candidate_available_for_window($cid, $cur_off, $cur_dur, $resource_service_id)) {
	                        return false;
	                    }
	                    foreach ($current_assignment as $prev_idx => $prev_stf) {
	                        if (!$prev_stf || intval($prev_stf->id) !== $cid) {
	                            continue;
	                        }
	                        $prev_off = $pos_dur_local[ $prev_idx ]['offset'] ?? 0;
	                        $prev_end = $prev_off + ( $pos_dur_local[ $prev_idx ]['duration'] ?? 60 );
	                        if ($prev_off < $cur_end && $prev_end > $cur_off) {
	                            return false;
	                        }
	                    }
	                    return true;
	                };

	                $assigned_local = array();
	                $assign_indexes_local = array_keys($multi_services_local);
	                usort($assign_indexes_local, function ( $a, $b ) use ( $candidate_sets_local ) {
	                    return count($candidate_sets_local[ $a ] ?? array()) <=> count($candidate_sets_local[ $b ] ?? array());
	                });
	                $try_assign_local = function ( $pos, $current_assignment ) use ( &$try_assign_local, $assign_indexes_local, $candidate_sets_local, $assignment_is_available ) {
	                    if ($pos >= count($assign_indexes_local)) {
	                        return $current_assignment;
	                    }
	                    $idx = $assign_indexes_local[ $pos ];
	                    foreach (( $candidate_sets_local[ $idx ] ?? array() ) as $candidate) {
	                        if (!$assignment_is_available($candidate, $idx, $current_assignment)) {
	                            continue;
	                        }
	                        $next_assignment = $current_assignment;
	                        $next_assignment[ $idx ] = $candidate;
	                        $result = $try_assign_local($pos + 1, $next_assignment);
	                        if ($result !== false) {
	                            return $result;
	                        }
	                    }
	                    return false;
	                };
	                $assignment_result_local = $try_assign_local(0, array());
	                if ($assignment_result_local === false) {
	                    wp_send_json_error(array('message' => __('Sorry, that time slot is no longer available. Please choose another time.', 'yatoon-booking-system')));
	                }
	                $assigned_local = $assignment_result_local;

                // ===== Phase 1: Calculate timing + validate ALL slots before saving ===
                // Track time used per guest_label (guests run in parallel, services within
                // a guest run sequentially on their assigned staff).
                $guest_time_used_local    = array(); // guest_label => minutes offset from start
                $cumulative_min_local     = 0;
                $growth_reserved_packages = array();
                $prepared_bookings        = array();

                foreach ($multi_services_local as $idx => $svc_data) {
                    $svc_id   = intval($svc_data['service_id'] ?? 0);
                    $svc_opts = array_map('intval', (array) ( $svc_data['option_ids'] ?? array() ));

                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    $svc_row = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_services WHERE id = %d", $svc_id));
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    if (!$svc_row) { continue;
                    }

                    $stf_row = $assigned_local[ $idx ] ?? null;
                    if (!$stf_row) {
                        $fallback = $get_eligible_local($svc_id);
                        $stf_row  = !empty($fallback) ? $fallback[0] : null;
                    }
                    if (!$stf_row) { continue;
                    }

                    // Duration from options
                    $svc_dur   = intval($svc_row->duration_minutes);
                    $price_staff_id = ! empty( $svc_data['staff_id'] ) ? $stf_row->id : 0;
                    $svc_price = YATOON_Business_Hours::get_staff_service_price( $svc_id, $price_staff_id, $svc_row->price, $booking_location_id );
                    if (!empty($svc_opts)) {
                        $ids_pl = implode(',', array_map('intval', $svc_opts));
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        $all_opts = yatoon_db_get_results("SELECT * FROM $table_options_local WHERE id IN ($ids_pl) ORDER BY sort_order ASC, id ASC");
                        $option_totals = yatoon_option_totals( $svc_price, $svc_dur, $all_opts );
                        $svc_price = $option_totals['price'];
                        $svc_dur = $option_totals['duration'];
                    }
                    $svc_dur = YATOON_Business_Hours::get_staff_service_duration( $svc_id, $stf_row->id, $svc_dur, $svc_opts );

                    // Timing: services within the same guest run sequentially;
                    // services for different guests run in parallel from the same start time.
                    $guest_label  = isset($svc_data['guest_label']) && $svc_data['guest_label'] !== '' ? $svc_data['guest_label'] : 'Me';
                    $guest_offset = $guest_time_used_local[ $guest_label ] ?? 0;
                    $svc_start    = clone $start_time_obj;
                    if ($guest_offset > 0) { $svc_start->modify("+{$guest_offset} minutes");
                    }
                    $svc_end = clone $svc_start;
                    $svc_end->modify("+{$svc_dur} minutes");

                    if ( class_exists( 'YATOON_Dynamic_Pricing' ) ) {
                        $quote = YATOON_Dynamic_Pricing::quote( $svc_price, array( 'service_id' => $svc_id, 'staff_id' => $stf_row->id, 'location_id' => $booking_location_id, 'start_at' => $svc_start->format( 'Y-m-d H:i:s' ) ) );
                        $svc_price = (float) $quote['total'];
                    }

                    if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::allows( $stf_row->id, $svc_id, $booking_location_id, $svc_start, $svc_end ) ) {
                        /* translators: %s: service name. */
                        wp_send_json_error( array( 'message' => sprintf( __( '%s is not offered by the selected staff member at this location and time.', 'yatoon-booking-system' ), $svc_row->name ) ) );
                    }
                    if ( class_exists( 'YATOON_Microsoft_Graph' ) && YATOON_Microsoft_Graph::is_busy( $svc_start, $svc_end, $stf_row->id ) ) {
                        wp_send_json_error( array( 'message' => __( 'That time is busy in Outlook Calendar. Please choose another time.', 'yatoon-booking-system' ) ) );
                    }

                    // Validate slot: check business hours + existing DB bookings,
                    // but also check in-memory prepared_bookings (same staff, overlapping time)
                    // so that within-group bookings don't block each other.
                    $date_for_slot = $svc_start->format('Y-m-d');
                    $day_hours     = YATOON_Business_Hours::get_day_hours( $date_for_slot, $tz_obj_local );
                    if (!$day_hours) {
                        wp_send_json_error(array('message' => sprintf(
                            /* translators: %s: Service name. */
                            __('Sorry, %s is not available on that date. Please choose another time.', 'yatoon-booking-system'),
                            $svc_row->name
                        ),));
                    }
                    if ( ! YATOON_Business_Hours::window_fits_day_hours( $day_hours, $svc_start, $svc_end ) ) {
                        wp_send_json_error(array('message' => sprintf(
                            /* translators: %s: Service name. */
                            __('Sorry, %s is outside the available business hours. Please choose another time.', 'yatoon-booking-system'),
                            $svc_row->name
                        ),));
                    }
                    // Check existing DB conflicts for this staff
                    $db_booked  = YATOON_Business_Hours::get_booked_slots_public( $date_for_slot, intval($stf_row->id), $tz_obj_local );
                    $db_conflict = false;
                    foreach ($db_booked as $b) {
                        $booking_tz = $tz_obj_local;
                        if ( ! empty( $b->booking_timezone ) ) {
                            try { $booking_tz = new DateTimeZone( (string) $b->booking_timezone ); } catch ( Exception $exception ) { $booking_tz = $tz_obj_local; }
                        }
                        $bs = new DateTime($b->start_time, $booking_tz);
                        $be = new DateTime($b->end_time,   $booking_tz);
                        if ($svc_start < $be && $svc_end > $bs) { $db_conflict = true;
break; }
                    }
                    // Check in-memory conflicts (other bookings in this same group for the same staff)
                    $mem_conflict = false;
                    foreach ($prepared_bookings as $pb_check) {
                        if (intval($pb_check['stf_row']->id) !== intval($stf_row->id)) { continue;
                        }
                        if ($svc_start < $pb_check['svc_end'] && $svc_end > $pb_check['svc_start']) {
                            $mem_conflict = true;
break;
                        }
                    }
                    if ($db_conflict || $mem_conflict) {
                        wp_send_json_error(array('message' => sprintf(
                            /* translators: %s: Service name. */
                            __('Sorry, the time slot for %s is no longer available. Please choose another time.', 'yatoon-booking-system'),
                            $svc_row->name
                        ),));
                    }

                    $guest_time_used_local[ $guest_label ] = $guest_offset + $svc_dur;
                    $cumulative_min_local = max($cumulative_min_local, $guest_time_used_local[ $guest_label ]);

                    $design_fields = $design_reference_by_service[ $idx ] ?? array(
                        'design_attachment_id' => null,
                        'design_image_url'     => null,
                        'design_upload_token'  => '',
                    );
                    $prepared_bookings[] = compact('svc_row', 'stf_row', 'svc_id', 'svc_opts', 'svc_dur', 'svc_price', 'svc_start', 'svc_end', 'design_fields', 'guest_label');
                }

                if (empty($prepared_bookings)) {
                    wp_send_json_error(array('message' => __('Failed to create booking. Please try again.', 'yatoon-booking-system')));
                }

                // -- Phase 2: All slots valid - save all bookings.
                $first_booking_id       = null;
                $all_services_info      = array();
                $group_booking_id_local = $booking_group_id ? $booking_group_id : wp_generate_uuid4();
                $service_order_local    = 0;

                if ( false === yatoon_db_query( 'START TRANSACTION' ) ) {
                    $booking_error( __( 'The booking database could not start a safe transaction. Please try again.', 'yatoon-booking-system' ), 'booking_transaction_unavailable', 'retry', array( 'retry_safe' => true ) );
                }

                foreach ($prepared_bookings as $pb) {
                    $svc_row   = $pb['svc_row'];
                    $stf_row   = $pb['stf_row'];
                    $svc_id    = $pb['svc_id'];
                    $svc_opts  = $pb['svc_opts'];
                    $svc_price = $pb['svc_price'];
                    $svc_start = $pb['svc_start'];
                    $svc_end   = $pb['svc_end'];
                    // A checkout tip belongs to the group, not to every service
                    // row. Store it on the primary row only so reports/orders do
                    // not multiply it by the number of booked services.
                    $row_tip_amount = 0 === $service_order_local ? $tip_amount : 0.0;

                    $booking_notes   = $notes;
                    $booking_benefit = array();
                    if (class_exists('YATOON_Growth_Modules')) {
                        $booking_benefit = YATOON_Growth_Modules::apply_customer_benefits_to_total($svc_price, $customer_email, $customer_phone, $growth_reserved_packages);
                        if (!empty($booking_benefit['type'])) {
                            $svc_price     = floatval($booking_benefit['total']);
                            $booking_notes = trim($booking_notes . "\n" . $booking_benefit['note']);
                        }
                    }
                    if ($claimed_coupon && $svc_price > 0) {
                        $is_fixed_coupon = ( $claimed_coupon->discount_type === 'fixed' );
                        if (!$is_fixed_coupon || $service_order_local === 0) {
                            $coupon_discount = YATOON_Growth_Modules::compute_coupon_discount_for($claimed_coupon, $svc_price);
                            if ($coupon_discount > 0) {
                                $svc_price     = max(0, round($svc_price - $coupon_discount, 2));
                                $booking_notes = trim($booking_notes . "\n" . sprintf('Coupon %s applied: -$%s', $coupon_code, number_format($coupon_discount, 2)));
                            }
                        }
                    }

                    $booking_fields_for_row = $consent_booking_fields;
                    if ($service_order_local > 0) {
                        unset($booking_fields_for_row['deposit_paid'], $booking_fields_for_row['deposit_intent_id'], $booking_fields_for_row['deposit_amount']);
                        $booking_fields_for_row['payment_status'] = 'unpaid';
                    }
                    $insert_result = yatoon_db_insert($table_bookings, array_merge(array(
                        'square_booking_id'  => null,
                        'customer_name'      => $customer_name,
                        'customer_email'     => $customer_email,
                        'customer_phone'     => $customer_phone,
                        'service_id'         => $svc_id,
                        'staff_id'           => $stf_row->id,
                        'start_time'         => $svc_start->format('Y-m-d H:i:s'),
                        'end_time'           => $svc_end->format('Y-m-d H:i:s'),
                        'status'             => $initial_status,
                        'notes'              => $booking_notes,
                        'tip_amount'         => $row_tip_amount,
                        'custom_field_values'=> $custom_field_values,
                        'total_price'        => YATOON_Tax::payable_total($svc_price, $svc_id) + $row_tip_amount,
                        'square_synced'      => 0,
                        'payment_status'     => 'unpaid',
                        'group_booking_id'   => $group_booking_id_local,
                        'service_order'      => $service_order_local,
                        'is_any_staff'       => 0,
                        // NOTE: slot_guard is a STORED GENERATED column -- MySQL
                        // derives it from staff_id/start_time/status/square_booking_id
                        // on every write, so it must NOT be assigned here.
                    ), $client_reference_fields, $guest_label_field( $pb['guest_label'] ?? '' ), $booking_fields_for_row, $pb['design_fields'], YATOON_Tax::booking_fields($svc_price, $svc_id)));

                    if ($insert_result === false) {
                        yatoon_db_query( 'ROLLBACK' );
                        if (class_exists('YATOON_Growth_Modules')) {
                            if ($claimed_coupon) { YATOON_Growth_Modules::release_coupon($coupon_code);
                            }
                        }
                        // A slot_guard collision means another request won the
                        // race for this staff member and start time. Say so,
                        // rather than reporting a generic failure.
                        if (yatoon_last_error_is_duplicate_key()) {
                            wp_send_json_error(array('message' => __('Sorry, that time slot was just taken. Please choose another time.', 'yatoon-booking-system')));
                        }
                        wp_send_json_error(array('message' => __('Failed to create booking. Please try again.', 'yatoon-booking-system')));
                    }

                    $local_booking_id = $wpdb->insert_id;
                    if (class_exists('YATOON_Growth_Modules') && !empty($booking_benefit['type'])) {
                        YATOON_Growth_Modules::record_booking_benefit($booking_benefit, $local_booking_id);
                    }
                    if ($first_booking_id === null) { $first_booking_id = $local_booking_id;
                    }
                    ++$service_order_local;

                    if (!empty($svc_opts)) {
                        foreach ($svc_opts as $opt_id) {
                            if ( false === yatoon_db_insert($table_booking_options, array('booking_id' => $local_booking_id, 'option_id' => $opt_id)) ) {
                                yatoon_db_query( 'ROLLBACK' );
                                if ( class_exists( 'YATOON_Growth_Modules' ) && $claimed_coupon ) {
                                    YATOON_Growth_Modules::release_coupon( $coupon_code );
                                }
                                $booking_error( __( 'The booking options could not be saved. Nothing was booked; please try again.', 'yatoon-booking-system' ), 'local_booking_options_failed', 'retry', array( 'retry_safe' => true ) );
                            }
                        }
                    }

                    $all_services_info[] = array(
                        'booking_id' => $local_booking_id,
                        'service'    => $svc_row,
                        'staff'      => $stf_row,
                        'start_time' => $svc_start->format('Y-m-d H:i:s'),
                        'end_time'   => $svc_end->format('Y-m-d H:i:s'),
                        'price'      => $svc_price,
                        'option_ids' => array_values( array_map( 'intval', (array) $svc_opts ) ),
                        // Carried into the notification emails so a visit booked
                        // for two people reads as two people.
                        'guest_label' => $pb['guest_label'] ?? '',
                    );
                }

	                if (empty($all_services_info)) {
	                    yatoon_db_query( 'ROLLBACK' );
	                    wp_send_json_error(array('message' => __('Failed to create booking. Please try again.', 'yatoon-booking-system')));
	                }

	                if ($initial_status === 'confirmed') {
	                    yatoon_db_update(
	                        $table_bookings,
	                        array('status' => 'confirmed'),
	                        array('group_booking_id' => $group_booking_id_local),
	                        array('%s'),
	                        array('%s')
	                    );
	                }

                if ( ! $gift_settle( array_column( $all_services_info, 'booking_id' ) ) ) {
                    yatoon_db_query( 'ROLLBACK' );
                    if ( $claimed_coupon && class_exists( 'YATOON_Growth_Modules' ) ) { YATOON_Growth_Modules::release_coupon( $coupon_code ); }
                    $booking_error( __( 'Gift card payment failed; no appointments were created. Please retry the same reference.', 'yatoon-booking-system' ), 'gift_card_payment_failed', 'retry', array( 'retry_safe' => true ) );
                }
	                if ( false === yatoon_db_query( 'COMMIT' ) ) {
	                    yatoon_db_query( 'ROLLBACK' );
	                    $booking_error( __( 'WordPress could not confirm whether the booking was saved. Check Bookings before trying again.', 'yatoon-booking-system' ), 'local_booking_commit_unknown', 'check_booking', array( 'outcome_uncertain' => true ) );
	                }

	                if ($coupon_code && class_exists('YATOON_Growth_Modules')) {
                    YATOON_Growth_Modules::mark_coupon_used($coupon_code);
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                }

                $group_total = (float) yatoon_db_get_var($wpdb->prepare(
                    "SELECT COALESCE(SUM(total_price),0) FROM {$table_bookings} WHERE group_booking_id = %s",
                    $group_booking_id_local
                ));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $multi_gift_card_amount = $gift_card_amount;


                // Manage token for first booking
                $manage_token = Yatoon_Manage_Booking::create_token($first_booking_id);
                $manage_url   = $manage_token ? Yatoon_Manage_Booking::get_manage_url($manage_token) : '';
                $calendar_url = YATOON_Calendar_Links::get_calendar_url($first_booking_id, $manage_token ?? '');

                // Build combined service name for email
                $combined_svc_names = array_map(function ( $si ) {
 return $si['service']->name;
}, $all_services_info);
                $combined_svc_obj   = clone $all_services_info[0]['service'];
                $combined_svc_obj->name = implode(', ', $combined_svc_names);

                $booking_data_multi = array(
                    'customer_name'      => $customer_name,
                    'customer_email'     => $customer_email,
                    'customer_phone'     => $customer_phone,
                    'start_time'         => $all_services_info[0]['start_time'],
                    'end_time'           => end($all_services_info)['end_time'],
                    'total_price'        => $group_total,
                    'gift_card_amount' => $gift_card_amount,
                    'amount_due' => max(0, round($group_total - $gift_card_amount, 2)),
                    'tip_amount'         => $tip_amount,
                    'custom_field_values'=> $custom_field_values,
                    'notes'              => $notes,
                    'services_info'      => $all_services_info,
                    'manage_token'       => $manage_token,
                    'booking_id'         => $first_booking_id,
                    'manage_url'         => $manage_url,
                    'calendar_url'       => $calendar_url,
                ) + $consent_booking_fields;
                $booking_data_multi['duration_minutes'] = yatoon_effective_booking_duration_minutes( $booking_data_multi, $combined_svc_obj );
                $combined_svc_obj->duration_minutes = $booking_data_multi['duration_minutes'];
                $booking_data_multi['design_references'] = array_values($design_reference_by_service);

                if (get_option('yatoon_send_confirmation_email', '1') === '1') {
                    $this->invoke('send_confirmation_email', $booking_data_multi, $combined_svc_obj, $all_services_info[0]['staff']);
                }
                $this->invoke('notify_admin_new_booking', $booking_data_multi, $combined_svc_obj, $all_services_info[0]['staff']);
                YATOON_Twilio::send_customer_confirmation($booking_data_multi, $combined_svc_obj, $all_services_info[0]['staff']);
                YATOON_Twilio::send_admin_alert($booking_data_multi, $combined_svc_obj, $all_services_info[0]['staff']);
                if ( class_exists( 'YATOON_WhatsApp' ) ) {
                    YATOON_WhatsApp::send_customer_confirmation($booking_data_multi, $combined_svc_obj, $all_services_info[0]['staff']);
                    YATOON_WhatsApp::send_admin_alert($booking_data_multi, $combined_svc_obj, $all_services_info[0]['staff']);
                }

                do_action('yatoon_booking_created', $booking_data_multi);

                if ( class_exists( 'YATOON_PWA' ) ) { YATOON_PWA::send_push_to_admins(array(
                    'title'      => 'New Booking',
                    'body'       => $customer_name . ' - ' . $all_services_info[0]['service']->name . ' at ' . yatoon_format_local('g:i A', $all_services_info[0]['start_time']),
                    'url'        => admin_url('admin.php?page=yatoon-booking-system'),
                    'booking_id' => $first_booking_id,
                )); }

                wp_send_json_success(array(
                    'message'      => __('Booking created successfully!', 'yatoon-booking-system'),
                    'booking_id'   => $first_booking_id,
                    'manage_url'   => $manage_url,
                    'service_name' => $combined_svc_obj->name ?? '',
                    'calendar_url' => $calendar_url,
                    'square_synced'=> false,
                    'mode'         => 'local',
                    'woocommerce_checkout_url' => class_exists('YATOON_WooCommerce') ? YATOON_WooCommerce::checkout_url($first_booking_id) : '',
                    'design_attachment_id' => $design_reference_fields['design_attachment_id'] ?? 0,
                    'design_image_url' => $design_reference_fields['design_image_url'] ?? '',
                    'design_upload_token' => $design_reference_fields['design_upload_token'] ?? '',
                ));
            }

	            // ===== SINGLE-SERVICE LOCAL BOOKING ==============================
	            // Validate the final service window using the actual selected option/add-on duration.
	            $local_slot_is_available = function ( $candidate_staff_id, $candidate_end_time ) use ( $start_time, $tz_obj_local, $service_id, $booking_location_id ) {
	                $candidate_staff_id = intval($candidate_staff_id);
	                if ($candidate_staff_id <= 0) { return false;
                    }

	                $slot_date = $start_time->format('Y-m-d');
	                $day_hours = YATOON_Business_Hours::get_day_hours($slot_date);
	                if (!$day_hours) { return false;
                    }
                    if ( ! YATOON_Business_Hours::window_fits_day_hours( $day_hours, $start_time, $candidate_end_time ) ) { return false;
                    }

	                // 4.7.0: buffer-aware, and the notice window is enforced on
	                // the write path rather than only hidden in the picker.
	                if ( YATOON_Business_Hours::violates_booking_cutoff( $start_time, $service_id, $tz_obj_local )
	                    || YATOON_Business_Hours::violates_booking_horizon( $start_time, $tz_obj_local ) ) { return false;
                    }
	                $conflict = YATOON_Business_Hours::staff_has_buffered_conflict(
	                    $candidate_staff_id,
	                    $service_id,
	                    $start_time,
	                    $candidate_end_time
	                );
	                if ($conflict) { return false;
                    }
	                if (class_exists('YATOON_Resources') && !YATOON_Resources::is_available($service_id, $start_time, $candidate_end_time, 0, $booking_location_id)) { return false;
                    }
	                if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::allows( $candidate_staff_id, $service_id, $booking_location_id, $start_time, $candidate_end_time ) ) { return false;
                    }
	                if ( class_exists( 'YATOON_Group_Appointments' ) && YATOON_Group_Appointments::staff_has_session_conflict( $candidate_staff_id, $start_time, $candidate_end_time ) ) { return false;
	                    }
	                if ( class_exists( 'YATOON_Microsoft_Graph' ) && YATOON_Microsoft_Graph::is_busy( $start_time, $candidate_end_time, $candidate_staff_id ) ) { return false;
                    }

	                // 4.4.3: the staff member's own external calendar (two-way
	                // Google sync). Without this the slot would be hidden in the
	                // picker but still accepted on submit.
	                if (YATOON_Business_Hours::has_external_busy_conflict($candidate_staff_id, $start_time, $candidate_end_time)) { return false;
                    }

	                return !YATOON_Business_Hours::has_staff_time_off_conflict($candidate_staff_id, $start_time, $candidate_end_time, $tz_obj_local);
	            };

	            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
	            if (intval($requested_staff_id) === 0) {
	                $eligible_for_slot = yatoon_db_get_results($wpdb->prepare(
	                    "SELECT s.* FROM $table_staff s
	                     INNER JOIN $table_ss_local ss ON s.id = ss.staff_id
	                     WHERE ss.service_id = %d AND s.is_active = 1 AND s.is_bookable = 1
	                     ORDER BY s.sort_order ASC, s.name ASC",
	                    $service_id
	                ));
	            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    if (empty($eligible_for_slot)) {
                        $eligible_for_slot = yatoon_db_get_results(
                            "SELECT * FROM $table_staff WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC"
                        );
                    }
                    if (class_exists('YATOON_Salon_Operations')) {
                        $eligible_for_slot = YATOON_Salon_Operations::rank_staff((array) $eligible_for_slot, $service_id, $start_at, $customer_email);
                    }

	                $staff = null;
	                foreach ((array) $eligible_for_slot as $candidate_staff) {
	                    $candidate_staff_id = absint( $candidate_staff->id );
	                    $candidate_duration = YATOON_Business_Hours::get_staff_service_duration(
	                        $service_id,
	                        $candidate_staff_id,
	                        $base_total_duration,
	                        $selected_options
	                    );
	                    $candidate_end_time = ( clone $start_time )->modify( '+' . $candidate_duration . ' minutes' );
	                    if ( $local_slot_is_available( $candidate_staff_id, $candidate_end_time ) ) {
	                        $staff = $candidate_staff;
	                        $staff_id = $candidate_staff_id;
	                        $end_time = $candidate_end_time;
	                        break;
	                    }
	                }
	            }

	            $slot_staff_id = !empty($staff->id) ? intval($staff->id) : $staff_id;
	            if ( ( 0 === (int) $requested_staff_id && ! $staff ) || ! $local_slot_is_available( $slot_staff_id, $end_time ) ) {
	                if ($claimed_coupon && class_exists('YATOON_Growth_Modules')) {
	                    YATOON_Growth_Modules::release_coupon($coupon_code);
	                }
	                wp_send_json_error(array('message' => __('Sorry, that time slot is no longer available. Please choose another time.', 'yatoon-booking-system')));
	            }

            $booking_notes   = $notes;
            $booking_benefit = array();
            if (class_exists('YATOON_Growth_Modules')) {
                $booking_benefit = YATOON_Growth_Modules::apply_customer_benefits_to_total($total_price, $customer_email, $customer_phone);
                if (!empty($booking_benefit['type'])) {
                    $total_price   = floatval($booking_benefit['total']);
                    $booking_notes = trim($booking_notes . "\n" . $booking_benefit['note']);
                }
            }
            if ($claimed_coupon && $total_price > 0) {
                $coupon_discount = YATOON_Growth_Modules::compute_coupon_discount_for($claimed_coupon, $total_price);
                if ($coupon_discount > 0) {
                    $total_price   = max(0, round($total_price - $coupon_discount, 2));
                    $booking_notes = trim($booking_notes . "\n" . sprintf('Coupon %s applied: -$%s', $coupon_code, number_format($coupon_discount, 2)));
                }
            }

            $booking_payable  = YATOON_Tax::payable_total($total_price, $service_id) + $tip_amount;
            $gift_card_amount = yatoon_gift_card_available_amount($gift_card_code, $booking_payable);
            $result = YATOON_Change_Service_Safety::insert_booking_selection(array_merge(array(
                'square_booking_id'  => null,
                'customer_name'      => $customer_name,
                'customer_email'     => $customer_email,
                'customer_phone'     => $customer_phone,
                'service_id'         => $service_id,
                'staff_id'           => $staff->id,
                'start_time'         => $start_time->format('Y-m-d H:i:s'),
                'end_time'           => $end_time->format('Y-m-d H:i:s'),
                'status'             => $initial_status,
                'notes'              => $booking_notes,
                'tip_amount'         => $tip_amount,
                'custom_field_values'=> $custom_field_values,
                'total_price'        => $booking_payable,
                'square_synced'      => 0,
                'payment_status'     => 'unpaid',
                // Preserve what the customer selected. The runtime assignment
                // above replaces staff_id=0 with the qualified employee who
                // will perform the service, but that must not erase Any Staff.
                'is_any_staff'       => ( (int) $requested_staff_id === 0 ) ? 1 : 0,
                'group_booking_id'   => $booking_group_id ? $booking_group_id : null,
                // NOTE: slot_guard is a STORED GENERATED column -- MySQL derives
                // it from staff_id/start_time/status/square_booking_id on every
                // write, so it must NOT be assigned here.
            ), $client_reference_fields, $consent_booking_fields, YATOON_Tax::booking_fields($total_price, $service_id)), $selected_options, static function ( $id ) use ( $gift_settle ) { return $gift_settle( array( $id ) ); });

            if ($result === false) {
                if (class_exists('YATOON_Growth_Modules')) {
                    if (!empty($booking_benefit['type'])) { YATOON_Growth_Modules::release_customer_benefit($booking_benefit);
                    }
                    if ($claimed_coupon) { YATOON_Growth_Modules::release_coupon($coupon_code);
                    }
                }
                // A slot_guard collision means another request won the race for
                // this staff member and start time. Say so, rather than
                // reporting a generic failure.
                if (yatoon_last_error_is_duplicate_key()) {
                    wp_send_json_error(array('message' => __('Sorry, that time slot was just taken. Please choose another time.', 'yatoon-booking-system')));
                }
                if ($gift_card_code !== '') {
                    $booking_error(
                        __('Gift card payment failed; no appointment was created. Please retry the same booking reference.', 'yatoon-booking-system'),
                        'gift_card_payment_failed',
                        'retry',
                        array('retry_safe' => true)
                    );
                }
                wp_send_json_error(array('message' => __('Failed to create booking. Please try again.', 'yatoon-booking-system')));
            }

            $booking_id = $result;
            if ($gift_card_amount > 0) {
                $booking_notes = trim($booking_notes . "\n" . sprintf('Gift card %s applied: -%s', $gift_card_code, YATOON_Tax::format_money($gift_card_amount)));
                yatoon_db_update($table_bookings, array('notes' => $booking_notes), array('id' => $booking_id));
            }
            if (class_exists('YATOON_Growth_Modules') && !empty($booking_benefit['type'])) {
                YATOON_Growth_Modules::record_booking_benefit($booking_benefit, $booking_id);
            }

            $manage_token = Yatoon_Manage_Booking::create_token($booking_id);
            $booking_data = array_merge(array(
                'customer_name'  => $customer_name,
                'customer_email' => $customer_email,
                'customer_phone' => $customer_phone,
                'start_time'     => $start_time->format('Y-m-d H:i:s'),
                'end_time'       => $end_time->format('Y-m-d H:i:s'),
                'total_price'    => $booking_payable,
                'gift_card_amount' => $gift_card_amount,
                'amount_due' => max(0, round($booking_payable - $gift_card_amount, 2)),
                'notes'          => $booking_notes,
                'selected_options' => array_values( array_map( 'absint', (array) $selected_options ) ),
                'manage_token'   => $manage_token,
                'booking_id'     => $booking_id,
                'manage_url'     => $manage_token ? Yatoon_Manage_Booking::get_manage_url($manage_token) : '',
                'calendar_url'   => YATOON_Calendar_Links::get_calendar_url($booking_id, $manage_token ?? ''),
            ), $consent_booking_fields);

            if ($coupon_code && class_exists('YATOON_Growth_Modules')) {
                YATOON_Growth_Modules::mark_coupon_used($coupon_code);
            }

            if (get_option('yatoon_send_confirmation_email', '1') === '1') {
                $this->invoke('send_confirmation_email', $booking_data, $service, $staff);
            }

            $this->invoke('notify_admin_new_booking', $booking_data, $service, $staff);
            YATOON_Twilio::send_customer_confirmation($booking_data, $service, $staff);
            YATOON_Twilio::send_admin_alert($booking_data, $service, $staff);
            if ( class_exists( 'YATOON_WhatsApp' ) ) {
                YATOON_WhatsApp::send_customer_confirmation($booking_data, $service, $staff);
                YATOON_WhatsApp::send_admin_alert($booking_data, $service, $staff);
            }

            if (YATOON_Google_Calendar::is_enabled()) {
                $google_event_id = YATOON_Google_Calendar::add_event($booking_data, $service, $staff);
                if ($google_event_id) {
                    yatoon_db_update($table_bookings, array('google_event_id' => $google_event_id), array('id' => $booking_id));
                }
            }

            do_action('yatoon_booking_created', array_merge($booking_data, array('booking_id' => $booking_id)));

            if ( class_exists( 'YATOON_PWA' ) ) { YATOON_PWA::send_push_to_admins(array(
                'title'      => 'New Booking',
                'body'       => $customer_name . ' - ' . $service->name . ' at ' . yatoon_format_local('g:i A', $booking_data['start_time']),
                'url'        => admin_url('admin.php?page=yatoon-booking-system'),
                'booking_id' => $booking_id,
            )); }

            wp_send_json_success(array(
                'message'      => __('Booking created successfully!', 'yatoon-booking-system'),
                'booking_id'   => $booking_id,
                'manage_url'   => $booking_data['manage_url'],
                'calendar_url' => $booking_data['calendar_url'],
                'service_name' => $service->name ?? '',
                'square_synced'=> false,
                'mode'         => 'local',
                'woocommerce_checkout_url' => class_exists('YATOON_WooCommerce') ? YATOON_WooCommerce::checkout_url($booking_id) : '',
                'design_attachment_id' => $design_reference_fields['design_attachment_id'] ?? 0,
                'design_image_url' => $design_reference_fields['design_image_url'] ?? '',
                'design_upload_token' => $design_reference_fields['design_upload_token'] ?? '',
            ));
        }
    }
}
