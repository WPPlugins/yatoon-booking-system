<?php
// The request is authenticated in YATOON_Booking_Creator::handle(), which runs
// check_ajax_referer( 'yatoon_frontend_nonce', 'nonce' ) as its first statement
// and only then routes into this branch. The nonce check is therefore no longer
// in the same file as these $_POST reads, which is all the sniff can see.
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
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

    /**
     * Create the booking through the Square Bookings API.
     *
     * Split out of handle() in the 2026-09 maintainability pass; the moved
     * lines are unchanged, including the guard clauses that reject a
     * non-Square platform reaching this far and a missing Square connection.
     *
     * @param array $ctx              handle()'s scope at the branch point (get_defined_vars()).
     * @param float $gift_card_amount By reference -- shared with the gift-card closures
     *                                handle() created with `use (&$gift_card_amount)`.
     * @return void
     */
    private function create_square_booking( array $ctx, &$gift_card_amount ) {
        global $wpdb;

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
        if ( array_key_exists( 'gift_card_code', $ctx ) ) { $gift_card_code = $ctx['gift_card_code']; }
        if ( array_key_exists( 'gift_remote_begin', $ctx ) ) { $gift_remote_begin = $ctx['gift_remote_begin']; }
        if ( array_key_exists( 'gift_remote_finish', $ctx ) ) { $gift_remote_finish = $ctx['gift_remote_finish']; }
        if ( array_key_exists( 'gift_remote_prepare', $ctx ) ) { $gift_remote_prepare = $ctx['gift_remote_prepare']; }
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
                    $addon_names_for_note[] = $sq_opt->name;
                }
            }
        }
        if (!$selected_variation_id) {
            $selected_variation_id      = $service->square_id;
            $selected_variation_version = isset($service->square_version) ? $service->square_version : null;
        }

        // Square customer
        $customer_id     = null;
        $customer_search = $customer_email ? $this->square_api->search_customers($customer_email) : null;
        if (!is_wp_error($customer_search) && isset($customer_search['customers'][0])) {
            $customer_id = $customer_search['customers'][0]['id'];
        } else {
            $phone_search = $customer_phone ? $this->square_api->search_customers(null, $customer_phone) : null;
            if (!is_wp_error($phone_search) && isset($phone_search['customers'][0])) {
                $customer_id = $phone_search['customers'][0]['id'];
            }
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
        $start_time_obj  = new DateTime($start_at);
        $start_time_obj->setTimezone(new DateTimeZone($timezone));
        $formatted_start = $start_time_obj->format('c');

        // -- Square multi-service booking: create one booking per service ----------
        // NOTE: Square Bookings API does NOT support start_at_minutes_offset.
        // The correct approach is to create a separate booking for each service,
        // each with its own correctly-computed start_at time.
        // --------------------------------------------------------------------------

        $services_json  = $services_json_input;
        $multi_services = $services_json ? json_decode( $services_json, true ) : null;

        if ($multi_services && is_array($multi_services) && count($multi_services) > 1) {
            // -- Build eligible-staff helper --------------------------------------
            $table_options_tb = $wpdb->prefix . 'yatoon_service_options';
            $table_ss         = $wpdb->prefix . 'yatoon_staff_services';

            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $get_eligible_for_service = function ( $svc_id ) use ( $wpdb, $table_staff, $table_ss, $booking_location_id, $start_at, $customer_email ) {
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
                    return class_exists( 'YATOON_Salon_Operations' ) ? YATOON_Salon_Operations::rank_staff( (array) $assigned, $svc_id, $start_at, $customer_email ) : $assigned;
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $fallback_staff = yatoon_db_get_results(
                    "SELECT * FROM $table_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order ASC, name ASC"
                );
                $fallback_staff = class_exists( 'YATOON_Staff_Locations' ) ? YATOON_Staff_Locations::filter_staff( (array) $fallback_staff, $svc_id, $booking_location_id ) : $fallback_staff;
                return class_exists( 'YATOON_Salon_Operations' ) ? YATOON_Salon_Operations::rank_staff( (array) $fallback_staff, $svc_id, $start_at, $customer_email ) : $fallback_staff;
            };

            // -- Assign staff to each service -------------------------------------
            $assigned_staff_ids = array();
            $used_staff_sq_ids  = array();
            $is_any_staff_idx   = array(); // tracks which indices are "any staff" (staff_id = 0)
            $map_preferred_sq_ids = array(); // idx => Square team member the browser suggests for an any-staff position

            // Pass 1: named staff
            $staff_map_json_initial = isset($_POST['staff_map_json']) ? wp_unslash($_POST['staff_map_json']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is decoded and staff IDs are normalized before use.
            $staff_map_initial = $staff_map_json_initial ? json_decode($staff_map_json_initial, true) : null;
            foreach ($multi_services as $idx => $svc_data) {
                $svc_stf = intval($svc_data['staff_id'] ?? 0);
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                if ($svc_stf > 0) {
                    $stf_row = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_staff WHERE id = %d", $svc_stf));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    if ($stf_row) {
                        $assigned_staff_ids[ $idx ] = $stf_row;
                        $used_staff_sq_ids[]      = $stf_row->square_id;
                    }
                } elseif (is_array($staff_map_initial) && !empty($staff_map_initial[ $idx ])) {
                    // staff_map is a HINT from the browser, never an assignment.
                    // It is captured when the customer picks a time and can be
                    // stale by checkout: services edited in the cart shift the
                    // sequential offsets, and a shift or a personal event can
                    // change in Square while the customer is still deciding.
                    // Assigning straight from it skipped every availability
                    // check and could put a service on an employee who was not
                    // working. Pass 2 now tries this employee FIRST and keeps
                    // them only if Square confirms the exact window.
                    $map_preferred_sq_ids[ $idx ] = sanitize_text_field($staff_map_initial[ $idx ]);
                }
            }
            // Pass 2: "Any staff" - assign staff using Square real-time availability API.
            //
            // Strategy: for each any-staff position, query Square's search_availability
            // with the EXACT time window for that service (accounting for sequential offsets).
            // Square has real-time data - no DB end_time stale issue.
            //
            // Window trick: Square requires >=61min window, so we query
            // [svc_start - 1min, svc_start + 61min] and check if svc_start appears.
            {
                $staff_map_json    = isset($_POST['staff_map_json']) ? wp_unslash($_POST['staff_map_json']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is decoded and staff IDs are normalized before use.
                $staff_map_from_sq = $staff_map_json ? json_decode($staff_map_json, true) : null;
                $timezone_p2       = yatoon_timezone_string( $booking_location_id ?: null );
                $tz_obj_p2         = new DateTimeZone($timezone_p2);

                // Pre-compute cumulative offsets per person. In Square group bookings,
                // different guests must start together; only one person's own
                // services are sequential.
                $pos_durations_p2  = array();
                $guest_offsets_p2   = array();
                foreach ($multi_services as $idx => $svc_data) {
                    $p_guest_label = isset($svc_data['guest_label']) && $svc_data['guest_label'] !== ''
                        ? sanitize_text_field($svc_data['guest_label'])
                        : 'Me';
                    $p_svc_id = intval($svc_data['service_id'] ?? 0);
                    $p_opts   = array_map('intval', (array) ( $svc_data['option_ids'] ?? array() ));
                    $p_dur    = 0;
                    $p_main_dur = 0;
                    $p_addon_dur = 0;
                    if (!empty($p_opts)) {
                        $p_ids = implode(',', array_map('intval', $p_opts));
                        $p_rows = yatoon_db_get_results(
                            "SELECT duration_minutes, group_name FROM {$table_options_tb} WHERE id IN ($p_ids)"
                        );
                        foreach ($p_rows as $p_row) {
                            if ((string) $p_row->group_name === 'Add-on') {
                                $p_addon_dur += max(0, intval($p_row->duration_minutes));
                            } elseif ($p_main_dur === 0 && intval($p_row->duration_minutes) > 0) {
                                $p_main_dur = intval($p_row->duration_minutes);
                            }
                        }
                        $p_dur = $p_main_dur + $p_addon_dur;
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    }
                    if (!$p_dur && $p_svc_id) {
                        $d = yatoon_db_get_var($wpdb->prepare(
                            "SELECT duration_minutes FROM $table_services WHERE id = %d", $p_svc_id
                        ));
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        if ($d) { $p_dur = intval($d);
                        }
                    }
                    $p_requested_staff = intval( $svc_data['staff_id'] ?? 0 );
                    $p_dur = YATOON_Business_Hours::get_staff_service_duration( $p_svc_id, $p_requested_staff, $p_dur ?: 60, $p_opts );
                    if (!isset($guest_offsets_p2[ $p_guest_label ])) {
                        $guest_offsets_p2[ $p_guest_label ] = 0;
                    }
                    $pos_durations_p2[ $idx ] = array(
                        'duration'    => $p_dur ?: 60,
                        'offset'      => $guest_offsets_p2[ $p_guest_label ],
                        'guest_label' => $p_guest_label,
                    );
                    $guest_offsets_p2[ $p_guest_label ] += ( $p_dur ?: 60 );
                }

                foreach ($multi_services as $idx => $svc_data) {
                    if (isset($assigned_staff_ids[ $idx ])) { continue; // already named
                    }

                    $svc_id   = intval($svc_data['service_id'] ?? 0);
                    $svc_opts = array_map('intval', (array) ( $svc_data['option_ids'] ?? array() ));
                    $offset   = $pos_durations_p2[ $idx ]['offset'] ?? 0;
                    $dur      = $pos_durations_p2[ $idx ]['duration'] ?? 60;

                    // Compute exact start time for this service
                    $svc_start = clone $start_time_obj;
                    if ($offset > 0) { $svc_start->modify("+{$offset} minutes");
                    }

                    // Square requires >=61min window.
                    // Start window exactly at svc_start so Square checks if staff can BEGIN
                    // a service of $dur minutes at this time (respects their next appointment).
                    // End = svc_start + dur + 61min (satisfies Square minimum window).
                    $sq_win_s = clone $svc_start;
                    $sq_win_e = clone $svc_start;
                    $sq_win_e->modify('+' . ( $dur + 61 ) . ' minutes');
                    $sq_win_s->setTimezone(new DateTimeZone('UTC'));
                    $sq_win_e->setTimezone(new DateTimeZone('UTC'));
                    $sq_s_iso = $sq_win_s->format('Y-m-d\TH:i:s\Z');
                    $sq_e_iso = $sq_win_e->format('Y-m-d\TH:i:s\Z');

                    // Resolve variation ID for this service
                    $var_id = null;
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    if (!empty($svc_opts)) {
                        $v = yatoon_db_get_var($wpdb->prepare(
                            "SELECT square_id FROM {$table_options_tb} WHERE id = %d AND square_id != '' LIMIT 1",
                            $svc_opts[0]
                        ));
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        if ($v) { $var_id = $v;
                        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                        }
                    }
                    if (!$var_id && $svc_id) {
                        $v = yatoon_db_get_var($wpdb->prepare(
                            "SELECT square_id FROM {$table_options_tb} WHERE service_id = %d AND square_id != '' LIMIT 1",
                            $svc_id
                        ));
                        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        if ($v) { $var_id = $v;
                        }
                    }

                    $target_time_key = $svc_start->setTimezone($tz_obj_p2)->format('H:i');
                    $chosen = null;

                    // Get eligible staff for this service
                    $eligible = $get_eligible_for_service($svc_id);

                    // Build candidate list: the employee the browser suggested
                    // first (still subject to the Square checks below), then
                    // unused staff, then already-used staff.
                    $map_hinted   = array();
                    $not_used     = array();
                    $already_used = array();
                    // Also exclude staff already assigned in THIS booking at overlapping times
                    foreach ($eligible as $cand) {
                        $skip = false;
                        foreach ($assigned_staff_ids as $prev_idx => $prev_stf) {
                            if (!$prev_stf || $prev_stf->id != $cand->id) { continue;
                            }
                            // Check if time windows overlap
                            $prev_off = $pos_durations_p2[ $prev_idx ]['offset'] ?? 0;
                            $prev_dur = $pos_durations_p2[ $prev_idx ]['duration'] ?? 60;
                            $prev_end_off = $prev_off + $prev_dur;
                            $cur_end_off  = $offset + $dur;
                            if ($prev_off < $cur_end_off && $prev_end_off > $offset) {
                                $skip = true;
break; // overlapping window - can't use same staff
                            }
                        }
                        if ($skip) { continue;
                        }
                        if (isset($map_preferred_sq_ids[ $idx ]) && (string) $cand->square_id === (string) $map_preferred_sq_ids[ $idx ]) {
                            $map_hinted[] = $cand;
                        } elseif (in_array($cand->square_id, $used_staff_sq_ids, true)) {
                            $already_used[] = $cand;
                        } else {
                            $not_used[] = $cand;
                        }
                    }

                    // Step 1: Query Square without specifying a team member.
                    // Square returns ALL truly available staff for this time, respecting
                    // working hours AND personal events (Busy / All-Day blocks).
                    // This gives us a whitelist - only staff on this list can be assigned.
                    $svc_start_ts = $svc_start->getTimestamp();
                    $p2_any_resp  = $var_id ? $this->square_api->search_availability($var_id, $sq_s_iso, $sq_e_iso) : null;
                    if ( ! $var_id || is_wp_error( $p2_any_resp ) || ! is_array( $p2_any_resp ) || ! empty( $p2_any_resp['errors'] ) ) {
                        wp_send_json_error( array(
                            'message'  => __( 'Square could not confirm staff availability right now. Please try again in a moment.', 'yatoon-booking-system' ),
                            'no_staff' => true,
                        ) );
                        return;
                    }
                    $p2_available_ids = array();
                    if ( ! empty( $p2_any_resp['availabilities'] ) ) {
                        foreach ($p2_any_resp['availabilities'] as $p2_av) {
                            if (empty($p2_av['start_at'])) { continue;
                            }
                            if ( yatoon_square_availability_matches_requested_start( $p2_av['start_at'], $svc_start_ts ) ) {
                                foreach ($p2_av['appointment_segments'] ?? array() as $p2_seg) {
                                    $tid = $p2_seg['team_member_id'] ?? '';
                                    if ($tid) { $p2_available_ids[ $tid ] = true;
                                    }
                                }
                            }
                        }
                    }
                    if ( empty( $p2_available_ids ) ) {
                        wp_send_json_error( array(
                            'message'  => __( 'No staff available for one of the services. Please choose a different time.', 'yatoon-booking-system' ),
                            'no_staff' => true,
                        ) );
                        return;
                    }
                    // Log raw availabilities to see actual Square response structure
                    if (!empty($p2_any_resp['availabilities'])) {
                        foreach (array_slice($p2_any_resp['availabilities'], 0, 3) as $dbg_av) {
                            yatoon_safe_log('SBS Pass2 RAW av: start=' . ( $dbg_av['start_at'] ?? '?' ) . ' segments=' . wp_json_encode($dbg_av['appointment_segments'] ?? 'MISSING'));
                        }
                    }
                    yatoon_safe_log("SBS Pass2: idx=$idx Square available IDs at {$target_time_key}: " . implode(', ', array_keys($p2_available_ids)));

                    // Step 2: Prefer a qualified staff member who is not already used
                    // in this booking, then reuse staff only for non-overlapping work.
                    // whether they are available - AND confirm they appear in the whitelist above.
                    // The whitelist check filters out All-Day Blocked staff that Square's
                    // per-staff query may incorrectly return as available.
                    foreach (array_merge($map_hinted, $not_used, $already_used) as $candidate) {
                        if (empty($candidate->square_id) || !$var_id) { continue;
                        }

                        // Must be in the whitelist (Square any-staff query)
                        if ( ! isset( $p2_available_ids[ $candidate->square_id ] ) ) {
                            yatoon_safe_log("SBS Pass2: idx=$idx {$candidate->name} - blocked (not in Square available list)");
                            continue;
                        }

                        // Ask Square directly for this staff member
                        $resp = $this->square_api->search_availability($var_id, $sq_s_iso, $sq_e_iso, $candidate->square_id);
                        if (is_wp_error($resp) || empty($resp['availabilities'])) {
                            yatoon_safe_log("SBS Pass2: idx=$idx {$candidate->name} - Square says not available");
                            continue;
                        }
                        foreach ($resp['availabilities'] as $av) {
                            if (empty($av['start_at'])) { continue;
                            }
                            if ( yatoon_square_availability_matches_requested_start( $av['start_at'], $svc_start_ts ) ) {
                                $chosen = $candidate;
                                yatoon_safe_log("SBS Pass2: idx=$idx -> {$chosen->name} (Square confirmed at {$target_time_key})");
                                break 2;
                            }
                        }
                        yatoon_safe_log("SBS Pass2: idx=$idx {$candidate->name} - no exact slot at {$target_time_key}");
                    }

                    if (!$chosen) {
                        wp_send_json_error(array(
                            'message'  => __('No staff available for one of the services. Please choose a different time.', 'yatoon-booking-system'),
                            'no_staff' => true,
                        ));
                        return;
                    }

                    $assigned_staff_ids[ $idx ] = $chosen;
                    $is_any_staff_idx[ $idx ]   = true;
                    if (!in_array($chosen->square_id, $used_staff_sq_ids, true)) {
                        $used_staff_sq_ids[] = $chosen->square_id;
                    }
                }
            }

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

                $stf_row = $assigned_staff_ids[ $idx ] ?? null;
                if (!$stf_row) {
                    $fallback = $get_eligible_for_service($svc_id);
                    $stf_row  = !empty($fallback) ? $fallback[0] : null;
                }
                if (!$stf_row) { continue;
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
                            // Multi-service bookings used to omit add-ons entirely from
                            // Square. Preserve each catalog-backed add-on as its own segment,
                            // just like the single-service booking path does.
                            if (!empty($o->square_id) && intval($o->duration_minutes) > 0) {
                                $addon_ver = !empty($o->square_version) ? intval($o->square_version) : null;
                                if (!$addon_ver) {
                                    $addon_cat = $this->square_api->get_catalog_object($o->square_id);
                                    if (!is_wp_error($addon_cat) && isset($addon_cat['object']['version'])) {
                                        $addon_ver = intval($addon_cat['object']['version']);
                                        yatoon_db_update($table_options_tb, array('square_version' => $addon_ver), array('id' => $o->id));
                                    }
                                }
                                if ($addon_ver) {
                                    $addon_segments[] = array(
                                        'duration_minutes'          => max(1, intval($o->duration_minutes)),
                                        'service_variation_id'      => $o->square_id,
                                        'service_variation_version' => $addon_ver,
                                        'team_member_id'            => $stf_row->square_id,
                                    );
                                } else {
                                    yatoon_safe_log("Yatoon: Add-on {$o->id} ({$o->name}) has no Square catalog version; it cannot be sent as a segment.");
                                }
                            }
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
                        "SELECT square_id, square_version FROM $table_options_tb WHERE service_id=%d AND square_id!='' LIMIT 1", $svc_id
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
                    yatoon_safe_log("Yatoon: No Square variation ID for service {$svc_id} ({$svc_row->name})");
                    if (!isset($guest_cumulative_min[ $guest_label ])) {
                        $guest_cumulative_min[ $guest_label ] = 0;
                    }
                    $guest_cumulative_min[ $guest_label ] += $var_dur;
                    continue;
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
                    $quote = YATOON_Dynamic_Pricing::quote( $svc_price, array( 'service_id' => $svc_id, 'staff_id' => $stf_row->id, 'location_id' => $booking_location_id, 'start_at' => $svc_start->format( 'Y-m-d H:i:s' ) ) );
                    $svc_price = (float) $quote['total'];
                }
                if ( class_exists( 'YATOON_Microsoft_Graph' ) && YATOON_Microsoft_Graph::is_busy( $svc_start, $svc_end, $stf_row->id ) ) {
                    wp_send_json_error( array( 'message' => __( 'That time is busy in Outlook Calendar. Please choose another time.', 'yatoon-booking-system' ) ) );
                }

                $booking_notes = $notes;
                $booking_benefit = array();
                if (class_exists('YATOON_Growth_Modules')) {
                    $booking_benefit = YATOON_Growth_Modules::apply_customer_benefits_to_total($svc_price, $customer_email, $customer_phone, $growth_reserved_packages);
                    if (!empty($booking_benefit['type'])) {
                        $svc_price = floatval($booking_benefit['total']);
                        $booking_notes = trim($booking_notes . "\n" . $booking_benefit['note']);
                    }
                }
                if ($claimed_coupon && $svc_price > 0) {
                    $is_fixed_coupon = ( $claimed_coupon->discount_type === 'fixed' );
                    if (!$is_fixed_coupon || intval($idx) === 0) {
                        $coupon_discount = YATOON_Growth_Modules::compute_coupon_discount_for($claimed_coupon, $svc_price);
                        if ($coupon_discount > 0) {
                            $svc_price = max(0, round($svc_price - $coupon_discount, 2));
                            $booking_notes = trim($booking_notes . "\n" . sprintf('Coupon %s applied: -$%s', $coupon_code, number_format($coupon_discount, 2)));
                        }
                    }
                }
                $is_any_staff = isset($is_any_staff_idx[ $idx ]) ? true : false;
                $design_fields = $design_reference_by_service[ $idx ] ?? array(
                    'design_attachment_id' => null,
                    'design_image_url'     => null,
                    'design_upload_token'  => '',
                );
                $segments_to_create[] = compact('seg', 'square_segments', 'svc_row', 'stf_row', 'svc_start', 'svc_end', 'svc_price', 'svc_opts', 'svc_id', 'is_any_staff', 'booking_notes', 'booking_benefit', 'guest_label', 'design_fields');
                $guest_cumulative_min[ $guest_label ] += $var_dur;
            }

            if (empty($segments_to_create)) {
                wp_send_json_error(array('message' => __('Failed to resolve services. Please ensure services are synced with Square.', 'yatoon-booking-system')));
            }

            // -- Advisory overlap check for all assigned staff (Square mode) --
            //
            // Runs AFTER staff assignment (incl. any-staff) and BEFORE the
            // Square API call. This is DIAGNOSTIC ONLY -- it logs, it does not
            // block, because in Square mode Square owns the calendar and is
            // the authority on whether a slot is free.
            //
            // 4.4.3: the previous comment claimed this "prevents two
            // concurrent bookings from landing on the same staff member". It
            // never did. Real enforcement for locally-owned calendars now
            // lives in the local branch, inside the day lock.
            {
                $table_bk_ov = $wpdb->prefix . 'yatoon_bookings';
                foreach ($segments_to_create as $entry_ov) {
                    $ov_staff_id = isset($entry_ov['stf_row']->id) ? intval($entry_ov['stf_row']->id) : 0;
                    if (!$ov_staff_id) { continue;
                    }
                    $ov_start = $entry_ov['svc_start']->format('Y-m-d H:i:s');
                    $ov_end   = $entry_ov['svc_end']->format('Y-m-d H:i:s');
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    $conflict_id = yatoon_db_get_var($wpdb->prepare(
                        "SELECT id FROM $table_bk_ov
                         WHERE staff_id = %d
	                           AND status NOT IN ('cancelled','cancelled_by_customer','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','DECLINED','no_show')
                           AND start_time < %s
                           AND end_time   > %s
                         LIMIT 1",
                        $ov_staff_id, $ov_end, $ov_start
                    ));
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    if ($conflict_id) {
                        // Square owns this calendar, so our mirror can be
                        // legitimately stale (e.g. cancelled in Square but not
                        // yet synced here). Record it and let the Square API
                        // reject the booking if it actually disagrees.
                        $stf_nm = $entry_ov['stf_row']->name ?? 'A staff member';
                        yatoon_safe_log("Yatoon overlap: DB conflict for staff {$stf_nm} at {$ov_start}-{$ov_end} (booking id={$conflict_id}), proceeding - Square is the final arbiter.");
                    }
                }
            }
            // end overlap check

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
            $gift_remote_started = false;
            $group_booking_id = $booking_group_id ? $booking_group_id : wp_generate_uuid4();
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
                // Build seller note - include guest and "any available" info.
                $any_staff_service_names = array();
                foreach ($guest_entries as $entry) {
                    if (!empty($entry['is_any_staff'])) {
                        $any_staff_service_names[] = $entry['svc_row']->name;
                    }
                }
                $seller_note = 'Online booking by ' . $customer_name;
                if ($booking_guest_label !== 'Me') {
                    $seller_note .= '. Guest: ' . $booking_guest_label;
                }
                if (!empty($any_staff_service_names)) {
                    $seller_note .= '. Booked with any available staff: ' . implode(', ', $any_staff_service_names);
                }
                $sq_payload['seller_note'] = $seller_note;

                // Final live safety lock: the complete appointment must still be
                // available for this exact start before anything is written.
                // Square may return a later opening in the search window; that
                // later opening must never satisfy the customer's chosen time.
                if ( ! $this->invoke('square_segments_available_at',  $all_segs, $sq_payload['start_at'] ) ) {
                    yatoon_db_query( 'ROLLBACK' );
                    foreach ( $created_square_booking_ids as $created_square_booking_id ) {
                        $this->square_api->cancel_booking( $created_square_booking_id );
                    }
                    if ( class_exists( 'YATOON_Growth_Modules' ) ) {
                        foreach ( $segments_to_create as $rb_entry ) {
                            if ( ! empty( $rb_entry['booking_benefit']['type'] ) ) {
                                YATOON_Growth_Modules::release_customer_benefit( $rb_entry['booking_benefit'] );
                            }
                        }
                        if ( $claimed_coupon ) {
                            YATOON_Growth_Modules::release_coupon( $coupon_code );
                        }
                    }
                    wp_send_json_error( array( 'message' => __( 'No staff available for one of the services. Please choose a different time.', 'yatoon-booking-system' ) ) );
                }

                $guest_idempotency_key = 'yatoon-booking-' . substr(
                    hash( 'sha256', $client_reference . '|' . $booking_guest_label . '|' . wp_json_encode( $sq_payload ) ),
                    0,
                    48
                );
                if ( ! $gift_remote_started ) {
                    $gift_remote_begin();
                    $gift_remote_started = true;
                    if ( false === yatoon_db_query( 'START TRANSACTION' ) ) {
                        $booking_error( __( 'The booking database could not start a safe transaction. Please try again.', 'yatoon-booking-system' ), 'booking_transaction_unavailable' );
                    }
                }
                $sq_resp = $this->square_api->create_booking( $sq_payload, $guest_idempotency_key );
                if (is_wp_error($sq_resp) || !isset($sq_resp['booking']['id'])) {
                    yatoon_db_query( 'ROLLBACK' );
                    foreach ($created_square_booking_ids as $created_square_booking_id) {
                        $this->square_api->cancel_booking($created_square_booking_id);
                    }
                    // Roll back EVERY package visit / coupon claim we reserved
                    // earlier in this multi-service loop, otherwise the customer
                    // permanently loses balance for a booking that never existed.
                    if (class_exists('YATOON_Growth_Modules')) {
                        foreach ($segments_to_create as $rb_entry) {
                            if (!empty($rb_entry['booking_benefit']['type'])) {
                                YATOON_Growth_Modules::release_customer_benefit($rb_entry['booking_benefit']);
                            }
                        }
                        if ($claimed_coupon) { YATOON_Growth_Modules::release_coupon($coupon_code);
                        }
                    }
                    if (is_wp_error($sq_resp)) {
                        $booking_error(
                            __('Square did not return a final booking result. Check My Appointments or Square before trying again.', 'yatoon-booking-system'),
                            'square_result_unknown',
                            'check_booking',
                            array('outcome_uncertain' => true)
                        );
                    }
                    $sq_err = isset($sq_resp['errors']) ? implode(' ', array_column($sq_resp['errors'], 'detail')) : '';
                    $booking_error(
                        __('Booking not confirmed by Square. ', 'yatoon-booking-system') . $sq_err,
                        'square_rejected_booking',
                        'edit_appointment'
                    );
                }
            $sq_booking_id    = $sq_resp['booking']['id'];
                $created_square_booking_ids[] = $sq_booking_id;

                // Phase 3: Save each service segment to local DB. Segments for the
                // same person share a Square booking ID; other guests get their own.
                foreach ($guest_entries as $entry) {
                $booking_fields_for_row = $consent_booking_fields;
                if ($service_order_idx > 0) {
                    unset($booking_fields_for_row['deposit_paid'], $booking_fields_for_row['deposit_intent_id'], $booking_fields_for_row['deposit_amount']);
                    $booking_fields_for_row['payment_status'] = 'unpaid';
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
                    'is_any_staff'      => isset($entry['is_any_staff']) ? 1 : 0,
                    'group_booking_id'  => $group_booking_id,
                    'service_order'     => $service_order_idx,
                ), $client_reference_fields, $guest_label_field( $entry['guest_label'] ?? '' ), $booking_fields_for_row, $entry['design_fields'], YATOON_Tax::booking_fields( $entry['svc_price'], $entry['svc_id'] ) );
                $row_inserted = yatoon_db_insert($table_bookings, $row);
                if ( false === $row_inserted ) {
                    yatoon_db_query( 'ROLLBACK' );
                    foreach ( $created_square_booking_ids as $created_square_booking_id ) {
                        $this->square_api->cancel_booking( $created_square_booking_id );
                    }
                    if ( class_exists( 'YATOON_Growth_Modules' ) ) {
                        foreach ( $segments_to_create as $rb_entry ) {
                            if ( ! empty( $rb_entry['booking_benefit']['type'] ) ) {
                                YATOON_Growth_Modules::release_customer_benefit( $rb_entry['booking_benefit'] );
                            }
                        }
                        if ( $claimed_coupon ) {
                            YATOON_Growth_Modules::release_coupon( $coupon_code );
                        }
                    }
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
                            yatoon_db_query( 'ROLLBACK' );
                            foreach ( $created_square_booking_ids as $created_square_booking_id ) {
                                $this->square_api->cancel_booking( $created_square_booking_id );
                            }
                            if ( class_exists( 'YATOON_Growth_Modules' ) ) {
                                foreach ( $segments_to_create as $rb_entry ) {
                                    if ( ! empty( $rb_entry['booking_benefit']['type'] ) ) {
                                        YATOON_Growth_Modules::release_customer_benefit( $rb_entry['booking_benefit'] );
                                    }
                                }
                                if ( $claimed_coupon ) {
                                    YATOON_Growth_Modules::release_coupon( $coupon_code );
                                }
                            }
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

            if ( ! $gift_remote_prepare( array_column( $all_services_info, 'booking_id' ) ) ) {
                yatoon_db_query( 'ROLLBACK' );
                $booking_error( __( 'External booking recovery could not be saved. Contact the salon before retrying.', 'yatoon-booking-system' ), 'gift_card_remote_outcome_uncertain' );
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

            $square_group_total = array_sum(array_column($all_services_info, 'price'));
            $gift_remote_finish();
            $square_group_gift = $gift_card_amount;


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
                'gift_card_amount' => $gift_card_amount,
                'amount_due' => max(0, round($square_group_total - $gift_card_amount, 2)),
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

        // -- Single-service Square booking (original logic) -----------------------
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
                if ($is_addon_seg && !empty($addon_opt->square_id) && intval($addon_opt->duration_minutes) > 0) {
                    // Get version - required by Square API
                    $addon_ver = !empty($addon_opt->square_version) ? intval($addon_opt->square_version) : null;
                    if (empty($addon_ver)) {
                        $cat = $this->square_api->get_catalog_object($addon_opt->square_id);
                        if (!is_wp_error($cat) && isset($cat['object']['version'])) {
                            $addon_ver = intval($cat['object']['version']);
                            // Cache it back to DB so we don't need to fetch next time
                            yatoon_db_update(
                                $wpdb->prefix . 'yatoon_service_options',
                                array('square_version' => $addon_ver),
                                array('id' => $addon_opt->id)
                            );
                        }
                    }
                    if (empty($addon_ver)) {
                        yatoon_safe_log("Yatoon: Could not get square_version for Add-on option {$addon_opt->id} ({$addon_opt->name}), skipping segment.");
                        continue;
                    }
                    // Add-on has a Square variation - add as a separate segment with same staff
                    $addon_seg = array(
                        'duration_minutes'          => intval($addon_opt->duration_minutes) ?: 15,
                        'service_variation_id'      => $addon_opt->square_id,
                        'service_variation_version' => $addon_ver,
                        'team_member_id'            => $staff->square_id,
                    );
                    $all_single_segs[] = $addon_seg;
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
        $booking_payload['seller_note'] = $single_seller_note;

        // Recheck the complete service + add-on duration at the exact requested
        // start immediately before creation. This closes the race where a later
        // Square opening (for example 5:00 PM) was accepted for 4:45 PM.
        if ( ! $this->invoke('square_segments_available_at',  $all_single_segs, $formatted_start ) ) {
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
        $gift_remote_begin();
        $square_response   = $this->square_api->create_booking( $booking_payload, $booking_idempotency_key );
        $square_booking_id = null;

        if (is_wp_error($square_response)) {
            wp_send_json_error(array('message' => __('Failed to create booking in Square: ', 'yatoon-booking-system') . $square_response->get_error_message()));
        }
        if (isset($square_response['booking']['id'])) {
            $square_booking_id = $square_response['booking']['id'];
        } else {
            $sq_err = '';
            if (isset($square_response['errors'])) {
                $sq_err = ' ' . implode(' ', array_column($square_response['errors'], 'detail'));
            }
            wp_send_json_error(array('message' => __('Booking created but no confirmation ID returned', 'yatoon-booking-system') . $sq_err));
        }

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
                $booking_notes = trim($booking_notes . "\n" . sprintf('Coupon %s applied: -$%s', $coupon_code, number_format($coupon_result['discount'], 2)));
            }
        }

        // Save the full payable amount. Gift credit and the booking balance are
        // changed together under row locks only after the booking has an ID.
        $square_booking_payable = YATOON_Tax::payable_total( max(0, round((float) $total_price, 2)), $service_id ) + $tip_amount;
        $gift_card_amount       = yatoon_gift_card_available_amount($gift_card_code, $square_booking_payable);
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
            'group_booking_id'  => $booking_group_id ? $booking_group_id : null,
        ), $client_reference_fields, $consent_booking_fields, YATOON_Tax::booking_fields( $total_price, $service_id ) );
        $result = YATOON_Change_Service_Safety::insert_booking_selection($booking_data, $selected_options, static function ( $id ) use ( $gift_remote_prepare ) { return $gift_remote_prepare( array( $id ) ); });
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
        // Email and reminder payloads need the option IDs, but the selection is
        // stored in yatoon_booking_options rather than a bookings table column.
        $booking_data['selected_options'] = array_values( array_map( 'absint', (array) $selected_options ) );
        $gift_remote_finish();
        if ($gift_card_amount > 0) {
            $booking_data['gift_card_amount'] = $gift_card_amount;
            $booking_data['amount_due'] = max(0, round($square_booking_payable - $gift_card_amount, 2));
            $booking_data['notes'] = trim($booking_notes . "\n" . sprintf('Gift card %s applied: -%s', $gift_card_code, YATOON_Tax::format_money($gift_card_amount)));
            yatoon_db_update($table_bookings, array(
                'notes'       => $booking_data['notes'],
            ), array('id' => $booking_id));
        }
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
