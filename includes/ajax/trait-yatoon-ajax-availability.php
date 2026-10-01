<?php
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
/**
 * Availability and open-slot lookups (the booking form's time picker).
 *
 * Extracted from class-yatoon-ajax.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Ajax_Availability {

    /**
     * Get available staff
     */
    public function get_available_staff() {
        check_ajax_referer('yatoon_frontend_nonce', 'nonce');

        $service_id = isset($_POST['service_id']) ? intval($_POST['service_id']) : 0;
        $date = isset($_POST['date']) ? sanitize_text_field(wp_unslash($_POST['date'])) : '';
        $selected_option_ids = array();
        if ( ! empty( $_POST['option_ids'] ) ) {
            $decoded_option_ids = json_decode( wp_unslash( $_POST['option_ids'] ), true );
            $selected_option_ids = is_array( $decoded_option_ids )
                ? array_values( array_unique( array_filter( array_map( 'absint', $decoded_option_ids ) ) ) )
                : array();
        }

        if (!$service_id) {
            wp_send_json_error(array('message' => __('Invalid service ID', 'yatoon-booking-system')));
        }

        global $wpdb;
        $table_staff = $wpdb->prefix . 'yatoon_staff';
        $table_staff_services = $wpdb->prefix . 'yatoon_staff_services';
        $table_services = $wpdb->prefix . 'yatoon_services';

        // Get service name for logging
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $service = yatoon_db_get_row($wpdb->prepare(
            "SELECT name, duration_minutes, price FROM $table_services WHERE id = %d", $service_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $service_name = $service ? $service->name : "Unknown ($service_id)";

        // Check if this service has specific staff assigned
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $service_staff = yatoon_db_get_results($wpdb->prepare("
            SELECT DISTINCT s.id, s.name, s.bio, s.image_url, s.square_id, s.is_active, s.is_bookable, s.sort_order, ss.duration_minutes AS staff_duration_override, ss.price_override, ss.option_duration_overrides
            FROM $table_staff s
            INNER JOIN $table_staff_services ss ON s.id = ss.staff_id
            WHERE s.is_active = 1
            AND s.is_bookable = 1
            AND ss.service_id = %d
            ORDER BY s.sort_order ASC, s.name ASC
        ", $service_id));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        if (!empty($service_staff)) {
            // Service has assigned staff - show only them
            $staff = $service_staff;
        } else {
            // Service has no staff assignment - show all bookable staff (fallback)
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $staff = yatoon_db_get_results("
                SELECT id, name, bio, image_url, square_id, is_active, is_bookable FROM $table_staff
                WHERE is_active = 1 AND is_bookable = 1
                ORDER BY sort_order ASC, name ASC
            ");
        }

        $requested_location_id = absint( $_POST['yatoon_location_id'] ?? 0 );

        if ( $date && class_exists( 'YATOON_Business_Hours' ) ) {
            try {
                $requested_day = new DateTime( $date . ' 12:00:00', yatoon_timezone( $requested_location_id ?: null ) );
                if ( YATOON_Business_Hours::violates_booking_horizon( $requested_day, $requested_day->getTimezone() ) ) {
                    wp_send_json_success( array(
                        'times'   => array(),
                        'message' => __( 'This date is outside the online booking window.', 'yatoon-booking-system' ),
                        'closed'  => true,
                    ) );
                }
            } catch ( Exception $e ) {
                wp_send_json_error( array( 'message' => __( 'Please provide a valid date.', 'yatoon-booking-system' ) ) );
            }
        }
        if ( class_exists( 'YATOON_Staff_Locations' ) ) {
            $staff = YATOON_Staff_Locations::filter_staff( (array) $staff, $service_id, $requested_location_id );
        }

        // Only add "Any staff" option when there are 2+ staff members
        if (count($staff) >= 2) {
            $longest_duration = 0;
            foreach ( $staff as $duration_member ) {
                $longest_duration = max( $longest_duration, YATOON_Business_Hours::get_staff_service_duration( $service_id, $duration_member->id, null, $selected_option_ids ) );
            }
            $any_staff = (object) array(
                'id' => 0,
                'name' => 'Any staff',
                'is_any_staff' => true,
                'is_active' => 1,
                'is_bookable' => 1,
                'default_duration_minutes' => max( 1, intval( $service->duration_minutes ?: 60 ) ),
                'duration_minutes' => $longest_duration,
                'option_durations' => array(),
            );
            array_unshift($staff, $any_staff);
        }

        // Enrich staff with avg rating and booking count from reviews
        $reviews_table  = $wpdb->prefix . 'yatoon_reviews';
        $bookings_table = $wpdb->prefix . 'yatoon_bookings';
        foreach ($staff as $member) {
            if (empty($member->id) || intval($member->id) === 0) { continue;
            }
            $member->default_duration_minutes = max( 1, intval( $service->duration_minutes ?: 60 ) );
            $member->duration_minutes = YATOON_Business_Hours::get_staff_service_duration( $service_id, $member->id, null, $selected_option_ids );
            $decoded_option_durations = json_decode( (string) ( $member->option_duration_overrides ?? '' ), true );
            $member->option_durations = is_array( $decoded_option_durations ) ? $decoded_option_durations : array();
            $effective_price = YATOON_Business_Hours::get_staff_service_price( $service_id, $member->id, $service->price ?? 0, $requested_location_id );
            $member->price_override = abs( $effective_price - (float) ( $service->price ?? 0 ) ) > 0.0001 ? $effective_price : null;
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $member->avg_rating = floatval(yatoon_db_get_var($wpdb->prepare(
                "SELECT AVG(r.rating) FROM $reviews_table r
                 INNER JOIN $bookings_table b ON b.id = r.booking_id
                 WHERE b.staff_id = %d AND r.status = 'approved'",
                intval($member->id)
            )));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $member->review_count = intval(yatoon_db_get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $reviews_table r
                 INNER JOIN $bookings_table b ON b.id = r.booking_id
                 WHERE b.staff_id = %d AND r.status = 'approved'",
                intval($member->id)
            )));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $member->booking_count = intval(yatoon_db_get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM $bookings_table WHERE staff_id = %d AND status NOT IN ('cancelled','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','DECLINED','no_show')",
                intval($member->id)
            )));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }

        wp_send_json_success(array('staff' => array_values( array_map( 'yatoon_public_staff_record', $staff ) )));
    }

    /**
     * Get available time slots
     */
    public function get_available_times() {
        // 4.7.1: this was the "no available times for any staff member" bug.
        //
        // $wpdb was only pulled into scope inside two branches further down
        // (the Vagaro block and the multi-staff intersection block). The
        // staff/location filter near the end of local mode then evaluated
        // `$wpdb->prepare(...)` at function level, where $wpdb did not exist:
        //
        //     $duration_for_rule = $total_duration_hint > 0
        //         ? $total_duration_hint
        //         : absint( yatoon_db_get_var( $wpdb->prepare( ... ) ) );
        //
        // PHP 8 turns that into "Call to a member function prepare() on null",
        // so admin-ajax returned a 500 and the booking form, which can only
        // read JSON, rendered it as "no available times". It fired only when a
        // named staff member was chosen (staff_id 0 skipped the block) and only
        // when the request carried no total_duration (the ternary short-circuits
        // otherwise) -- which is exactly the first request the form makes after
        // a customer picks a technician.
        global $wpdb;

        check_ajax_referer('yatoon_frontend_nonce', 'nonce');
        if ( function_exists( 'yatoon_public_rate_limit' ) ) {
            yatoon_public_rate_limit( 'available_times', 60, 1 );
        }

        $service_id    = isset($_POST['service_id']) ? intval($_POST['service_id'])        : 0;
        $staff_id      = isset($_POST['staff_id'])   ? intval($_POST['staff_id'])          : 0;
        $date          = isset($_POST['date'])        ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '';
        $requested_location_id = absint( $_POST['yatoon_location_id'] ?? 0 );

        if ( $staff_id > 0 && class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::is_assigned( $staff_id, $service_id, $requested_location_id ) ) {
            wp_send_json_error( array( 'message' => __( 'This staff member does not offer the service at the selected location.', 'yatoon-booking-system' ), 'no_availability' => true ) );
        }

        // -- Global closed dates check ------------------------------------------
        if ($date) {
            $closed_raw   = get_option('yatoon_closed_dates', '');
        $closed_label = get_option('yatoon_closed_label', __( 'We are closed on this date.', 'yatoon-booking-system' ));
            $closed_list  = array_filter(array_map('trim', explode("\n", $closed_raw)));
            if (in_array($date, $closed_list, true)) {
                wp_send_json_success(array(
                    'times'   => array(),
                    'message' => $closed_label,
                    'closed'  => true,
                ));
                return;
            }
        }
        // -- End closed dates ---------------------------------------------------
        $timezone      = yatoon_timezone_string( $requested_location_id ?: null );
        // Extra minutes from add-on options (e.g. Remove Acrylic = 20 min).
        // Square's availability API only accounts for the main variation duration,
        // so we must filter slots locally to ensure the full window (main + addons) is available.
        $addon_duration = isset($_POST['addon_duration']) ? max(0, intval($_POST['addon_duration'])) : 0;

        // Add-on option IDs - used to do a real-time multi-segment Square availability query
        // so Square itself validates the combined duration fits in the available window.
        $addon_option_ids = array();
        if (!empty($_POST['addon_option_ids'])) {
            $raw_addon = json_decode(stripslashes($_POST['addon_option_ids']), true);
            if (is_array($raw_addon)) {
                $addon_option_ids = array_map('intval', $raw_addon);
            }
        }

        // Total appointment duration hint (sum of all services' durations) sent from frontend.
        // Used by the latest-end-time cutoff filter below. 0 = unknown, fallback to per-service lookup.
        $total_duration_hint = isset($_POST['total_duration']) ? max(0, intval($_POST['total_duration'])) : 0;

        // -- Latest-end-time cutoff ---------------------------------------------
        // No appointment should end later than this time (configurable, default 8:00 PM).
        // Applied to every time-slot array before it is returned to the frontend.
        $latest_end_hour   = intval(get_option('yatoon_latest_end_hour', 20));   // 20 = 8 PM
        $latest_end_minute = intval(get_option('yatoon_latest_end_minute', 0));

        /**
         * Filter a times array, removing any slot whose end time (start + duration) is
         * after the configured latest-end cutoff.
         *
         * @param array $times          Array of ['time'=>'H:i', 'display'=>..., 'start_at'=>...].
         * @param int   $duration_min   Total appointment duration in minutes.
         * @param string $date          'Y-m-d' string for the day.
         * @return array Filtered times.
         */
        $apply_cutoff = function ( array $times, int $duration_min, string $slot_date ) use ( $latest_end_hour, $latest_end_minute, $timezone ) {
            if ($duration_min <= 0 || empty($times)) { return $times;
            }
            $tz_obj = new DateTimeZone( $timezone );
            $cutoff = new DateTime($slot_date . ' ' . str_pad($latest_end_hour, 2, '0', STR_PAD_LEFT) . ':' . str_pad($latest_end_minute, 2, '0', STR_PAD_LEFT) . ':00', $tz_obj);
            $filtered = array();
            foreach ($times as $slot) {
                try {
                    $start  = new DateTime($slot['start_at']);
                    $start->setTimezone($tz_obj);
                    $end    = clone $start;
                    $end->modify("+{$duration_min} minutes");
                    if ($end <= $cutoff) {
                        $filtered[] = $slot;
                    }
                } catch (Exception $e) {
                    $filtered[] = $slot; // keep on parse error
                }
            }
            return $filtered;
        };

        // -- Multi-staff intersection: when multiple staff are selected for a
        //    multi-service appointment, only show times ALL staff are free ------
        $all_staff_ids_raw = isset($_POST['all_staff_ids']) ? stripslashes($_POST['all_staff_ids']) : '';
        $all_staff_ids     = array();
        if (!empty($all_staff_ids_raw)) {
            $decoded = json_decode($all_staff_ids_raw, true);
            if (is_array($decoded) && count($decoded) > 1) {
                $all_staff_ids = array_map('intval', $decoded);
            }
        }
        // Also parse all_option_ids per staff (parallel array of option_ids JSON strings)
        $all_option_ids_raw = isset($_POST['all_option_ids']) ? stripslashes($_POST['all_option_ids']) : '';
        $all_option_ids_arr = array(); // array of arrays, one per staff
        if (!empty($all_option_ids_raw)) {
            $decoded = json_decode($all_option_ids_raw, true);
            if (is_array($decoded)) {
                $all_option_ids_arr = $decoded;
            }
        }

        // Per-staff service IDs - fallback when option variation lookup returns empty
        $all_service_ids_raw = isset($_POST['all_service_ids']) ? stripslashes($_POST['all_service_ids']) : '';
        $all_service_ids_arr = array(); // array of service_ids, one per staff (same index as all_staff_ids)
        if (!empty($all_service_ids_raw)) {
            $decoded = json_decode($all_service_ids_raw, true);
            if (is_array($decoded)) {
                $all_service_ids_arr = array_map('intval', $decoded);
            }
        }

        // Guest labels distinguish sequential services for one guest from
        // simultaneous services for guests booking together.
        $all_guest_labels_raw = isset($_POST['all_guest_labels']) ? stripslashes($_POST['all_guest_labels']) : '';
        $all_guest_labels_arr = array();
        if (!empty($all_guest_labels_raw)) {
            $decoded = json_decode($all_guest_labels_raw, true);
            if (is_array($decoded)) {
                $all_guest_labels_arr = array_map('sanitize_text_field', $decoded);
            }
        }

        $all_durations_raw = isset($_POST['all_durations']) ? stripslashes($_POST['all_durations']) : '';
        $all_durations_arr = array();
        if (!empty($all_durations_raw)) {
            $decoded = json_decode($all_durations_raw, true);
            if (is_array($decoded)) {
                $all_durations_arr = array_map('intval', $decoded);
            }
        }

        // Parse selected_option_ids early (also used in multi-staff block below)
        $selected_option_ids = array();
        if (!empty($_POST['option_ids'])) {
            $raw_opts = json_decode(stripslashes($_POST['option_ids']), true);
            if (is_array($raw_opts)) {
                $selected_option_ids = array_map('intval', $raw_opts);
            }
        }

        // A primary option that was accidentally grouped as "Add-on" used to be
        // sent in both option_ids and addon_option_ids by 4.6.0. That made the
        // Square request contain the same variation twice and produced a false
        // "No available times" result after a customer selected a staff member.
        // Keep the server defensive so cached copies of the old frontend cannot
        // reintroduce the duplicate segment.
        if ( ! empty( $selected_option_ids ) && ! empty( $addon_option_ids ) ) {
            $addon_option_ids = array_values( array_diff( $addon_option_ids, $selected_option_ids ) );
        }

        // -- Parse cart busy-staff windows sent from frontend -----------------
        // Format: [{ staff_id: int, start_at: ISO-string, duration: int-minutes }, ...]
        // Used to exclude already-occupied named staff from Any-staff candidate pools.
        $cart_busy_windows = array(); // staff_id => [ [startMs, endMs], ... ]
        if (!empty($_POST['cart_busy_staff'])) {
            $raw_busy = json_decode(stripslashes($_POST['cart_busy_staff']), true);
            if (is_array($raw_busy)) {
                foreach ($raw_busy as $w) {
                    $sid = isset($w['staff_id']) ? intval($w['staff_id']) : 0;
                    $dur = isset($w['duration']) ? intval($w['duration']) : 0;
                    if ($sid <= 0 || empty($w['start_at'])) { continue;
                    }
                    try {
                        $wStart = new DateTime($w['start_at']);
                        $wEnd   = clone $wStart;
                        $wEnd->modify("+{$dur} minutes");
                        if (!isset($cart_busy_windows[ $sid ])) { $cart_busy_windows[ $sid ] = array();
                        }
                        $cart_busy_windows[ $sid ][] = array(
                            'startTs' => $wStart->getTimestamp(),
                            'endTs'   => $wEnd->getTimestamp(),
                        );
                    } catch (Exception $e) {}
                }
            }
        }

        /**
         * Check if a staff member is busy (has a cart appointment) during a given window.
         * @param int $staff_id
         * @param int $slotStartTs  Unix timestamp of candidate slot start
         * @param int $durationMin  Duration of the service in minutes
         * @return bool
         */
        $is_staff_cart_busy = function ( $staff_id, $slotStartTs, $durationMin ) use ( $cart_busy_windows ) {
            if (empty($cart_busy_windows[ $staff_id ])) { return false;
            }
            $wEnd = $slotStartTs + $durationMin * 60;
            foreach ($cart_busy_windows[ $staff_id ] as $iv) {
                if ($slotStartTs < $iv['endTs'] && $wEnd > $iv['startTs']) { return true;
                }
            }
            return false;
        };

        if (!$service_id || !$date) {
            wp_send_json_error(array('message' => __('Missing required parameters', 'yatoon-booking-system')));
        }

        // -- Shared: reject dates in the past ---------------------------------
        $timezone_str_early = yatoon_timezone_string( $requested_location_id ?: null );
        $tz_now_early       = new DateTimeZone($timezone_str_early);
        $now_early          = new DateTime('now', $tz_now_early);
        $today_str_early    = $now_early->format('Y-m-d');

        if ($date < $today_str_early) {
            wp_send_json_error(array(
                'message'         => __('This date has already passed.', 'yatoon-booking-system'),
                'no_availability' => true,
            ));
        }

        // Route based on active platform
        $platform = sanitize_key((string) get_option('yatoon_active_platform', 'local'));
        if (!in_array($platform, array('local', 'square', 'vagaro'), true)) {
            $platform = 'local';
        }

        $external_closed_day_message = function () use ( $platform, $date, $timezone ) {
            static $checked = false;
            static $message = null;

            if ($checked) {
                return $message;
            }
            $checked = true;

            $closed_text = __('No online times are available for this date. We may be closed or fully booked. Please choose another date or contact us.', 'yatoon-booking-system');

            if ($platform === 'square' && is_object($this->square_api) && method_exists($this->square_api, 'is_location_closed_on')) {
                $square_closed = $this->square_api->is_location_closed_on($date, $timezone);
                if ($square_closed === true) {
                    $message = $closed_text;
                    return $message;
                }
            }

            if (in_array($platform, array('square', 'vagaro'), true)
                && class_exists('YATOON_Business_Hours')
                && get_option('yatoon_external_closed_day_fallback', '1') === '1'
                && YATOON_Business_Hours::get_day_hours($date) === false
            ) {
                $message = $closed_text;
            }

            return $message;
        };

        // -- VAGARO MODE -------------------------------------------------------
        if ($platform === 'vagaro') {
            if (!class_exists('YATOON_Vagaro_API')) {
                require_once SBS_PLUGIN_DIR . 'includes/class-yatoon-vagaro-api.php';
            }
            $vagaro = new YATOON_Vagaro_API();

            // Get the Vagaro service_id and employee_id for this booking
            global $wpdb;
            $svc = yatoon_db_get_row($wpdb->prepare(
                "SELECT square_id FROM {$wpdb->prefix}yatoon_services WHERE id = %d", $service_id
            )); // square_id column stores the external platform ID for all platforms
            $vagaro_service_id = $svc ? $svc->square_id : '';

            $vagaro_employee_id = null;
            if ($staff_id) {
                $stf = yatoon_db_get_row($wpdb->prepare(
                    "SELECT square_id FROM {$wpdb->prefix}yatoon_staff WHERE id = %d", $staff_id
                ));
                if ($stf) { $vagaro_employee_id = $stf->square_id;
                }
            }

            if (empty($vagaro_service_id)) {
                wp_send_json_error(array(
                    'message'         => __('Unable to check availability for this service. Please call us to book.', 'yatoon-booking-system'),
                    'no_availability' => true,
                ));
            }

            $resp = $vagaro->get_availability($vagaro_service_id, $vagaro_employee_id, $date);

            if (is_wp_error($resp)) {
                wp_send_json_error(array(
                    'message'         => ( $external_closed_day_message() ?: __('No available times on this date.', 'yatoon-booking-system') ),
                    'no_availability' => true,
                ));
            }

            // Vagaro returns times in response - normalise to our format
            $timezone   = yatoon_timezone_string( $requested_location_id ?: null );
            $times      = array();
            $slots_raw  = $resp['slots'] ?? $resp['availabilities'] ?? $resp['times'] ?? array();

            foreach ($slots_raw as $slot) {
                $time_str = $slot['startTime'] ?? $slot['start_at'] ?? $slot['time'] ?? '';
                if (!$time_str) { continue;
                }
                try {
                    $t = new DateTime($time_str);
                    $t->setTimezone(new DateTimeZone($timezone));
                    $times[] = array(
                        'time'     => $t->format('H:i'),
                        'display'  => $t->format('g:i A'),
                        'start_at' => $time_str,
                    );
                } catch (Exception $e) {}
            }

            if (empty($times)) {
                wp_send_json_error(array(
                    'message'         => ( $external_closed_day_message() ?: __('No available times on this date.', 'yatoon-booking-system') ),
                    'no_availability' => true,
                ));
            }

            wp_send_json_success(array(
                'times' => $times,
                'count' => count($times),
                'mode'  => 'vagaro',
            ));
        }

        // -- LOCAL MODE --------------------------------------------------------
        if ($platform === 'local') {
            $day_hours_local = YATOON_Business_Hours::get_day_hours($date);
            if (!$day_hours_local) {
                wp_send_json_error(array(
                    'message'         => __('We are closed on this day. Please choose another date.', 'yatoon-booking-system'),
                    'no_availability' => true,
                ));
            }

	            $local_duration_override = null;
	            if ( $total_duration_hint > 0 && empty($all_service_ids_arr) ) {
	                $base_duration = YATOON_Business_Hours::get_service_scheduling_rules( $service_id )['duration'] ?: 60;
	                $staff_base_duration = YATOON_Business_Hours::get_staff_service_duration( $service_id, $staff_id, $base_duration );
	                $local_duration_override = max( 1, $total_duration_hint - ( $staff_base_duration - $base_duration ) );
	            }
	            $slots = YATOON_Business_Hours::generate_slots( $date, $service_id, $staff_id, $local_duration_override, $requested_location_id );

            if (!empty($all_staff_ids) && count($all_staff_ids) > 1 && !empty($all_service_ids_arr)) {
                global $wpdb;
                $local_tz_obj = new DateTimeZone( $timezone );
                $table_staff_services = $wpdb->prefix . 'yatoon_staff_services';
                $table_staff = $wpdb->prefix . 'yatoon_staff';
                $table_bookings = $wpdb->prefix . 'yatoon_bookings';

                $duration_for_service = function ( $idx, $svc_id ) use ( $wpdb, $all_durations_arr, $all_staff_ids ) {
                    $catalog_duration = 0;
                    if (isset($all_durations_arr[ $idx ]) && intval($all_durations_arr[ $idx ]) > 0) {
                        $catalog_duration = max(1, intval($all_durations_arr[ $idx ]));
                    }
                    if ( ! $catalog_duration ) {
                        $catalog_duration = max(1, intval(yatoon_db_get_var($wpdb->prepare(
                            "SELECT duration_minutes FROM {$wpdb->prefix}yatoon_services WHERE id = %d LIMIT 1",
                            intval($svc_id)
                        )) ?: 60));
                    }
                    $selected_staff_id = isset( $all_staff_ids[ $idx ] ) ? intval( $all_staff_ids[ $idx ] ) : 0;
                    return YATOON_Business_Hours::get_staff_service_duration( $svc_id, $selected_staff_id, $catalog_duration );
                };

                // 4.6.1 availability cache.
                //
                // The closures below are called once per candidate staff member
                // per time slot per service segment. With a 2-service cart,
                // "any staff" across 4 staff and 18 slots that was ~84 queries;
                // with multi-location rules on it measured 618 for a single
                // page of times, none of them cached. Every one of those
                // answers is constant for the duration of one request, so they
                // are memoized here and the per-window booking lookup is
                // replaced by one query per (staff, day) whose result is then
                // scanned in memory.
                $availability_cache = array(
                    'staff'    => array(),
                    'hours'    => array(),
                    'bookings' => array(),
                    'resources'=> array(),
                );

                $eligible_local_staff = function ( $svc_id, $selected_staff_id ) use ( $wpdb, $table_staff_services, $table_staff, $requested_location_id, &$availability_cache ) {
                    $selected_staff_id = intval($selected_staff_id);
                    $memo_key = intval($svc_id) . '|' . $selected_staff_id;
                    if ( isset( $availability_cache['staff'][ $memo_key ] ) ) {
                        return $availability_cache['staff'][ $memo_key ];
                    }
                    if ($selected_staff_id > 0) {
                        $resolved = class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::is_assigned( $selected_staff_id, $svc_id, $requested_location_id ) ? array() : array($selected_staff_id);
                        $availability_cache['staff'][ $memo_key ] = $resolved;
                        return $resolved;
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    }
                    $assigned = yatoon_db_get_col($wpdb->prepare(
                        "SELECT s.id
                           FROM $table_staff s
                           INNER JOIN $table_staff_services ss ON s.id = ss.staff_id
                          WHERE ss.service_id = %d
                            AND s.is_active = 1
                            AND s.is_bookable = 1
                          ORDER BY s.sort_order ASC, s.name ASC",
                        intval($svc_id)
                    ));
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    if (empty($assigned)) {
                        $assigned = yatoon_db_get_col(
                            "SELECT id FROM $table_staff WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC"
                        );
                    }
                    $assigned = array_map('intval', (array) $assigned);
                    if ( class_exists( 'YATOON_Staff_Locations' ) ) {
                        $assigned = array_values( array_filter( $assigned, function ( $candidate ) use ( $svc_id, $requested_location_id ) {
                            return YATOON_Staff_Locations::is_assigned( $candidate, $svc_id, $requested_location_id );
                        } ) );
                    }
                    $availability_cache['staff'][ $memo_key ] = $assigned;
                    return $assigned;
                };

                $staff_window_is_free = function ( $staff_id, $service_for_window, DateTime $win_start, DateTime $win_end, array $assigned_windows ) use ( $wpdb, $table_bookings, $local_tz_obj, $requested_location_id, &$availability_cache ) {
                    if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::allows( $staff_id, $service_for_window, $requested_location_id, $win_start, $win_end ) ) {
                        return false;
                    }
                    $slot_date = $win_start->format('Y-m-d');
                    if ( ! array_key_exists( $slot_date, $availability_cache['hours'] ) ) {
                        $availability_cache['hours'][ $slot_date ] = YATOON_Business_Hours::get_day_hours( $slot_date, $local_tz_obj );
                    }
                    $day_hours = $availability_cache['hours'][ $slot_date ];
                    if (!$day_hours) {
                        return false;
                    }

                    if ( ! YATOON_Business_Hours::window_fits_day_hours( $day_hours, $win_start, $win_end ) ) {
                        return false;
                    }

                    foreach ($assigned_windows as $assigned) {
                        if (intval($assigned['staff_id']) === intval($staff_id) && $win_start < $assigned['end'] && $win_end > $assigned['start']) {
                            return false;
                        }
                    }

                    // One query per (staff member, calendar day) instead of one
                    // per candidate window. 'Y-m-d H:i:s' sorts lexically, so
                    // the overlap test below is exactly the SQL predicate it
                    // replaces.
                    $day_from         = ( clone $win_start )->modify( '-2 days' )->format('Y-m-d 00:00:00');
                    $day_to           = ( clone $win_end )->modify( '+2 days' )->format('Y-m-d 23:59:59');
                    $bookings_key     = intval($staff_id) . '|' . $win_start->format('Y-m-d') . '|' . $win_end->format('Y-m-d');
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    if ( ! isset( $availability_cache['bookings'][ $bookings_key ] ) ) {
                        $availability_cache['bookings'][ $bookings_key ] = (array) yatoon_db_get_results($wpdb->prepare(
                            "SELECT start_time, end_time, booking_timezone FROM $table_bookings
                              WHERE staff_id = %d
                                AND status NOT IN ('cancelled','cancelled_by_customer','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','DECLINED','no_show')
                                AND start_time < %s
                                AND end_time > %s",
                            intval($staff_id),
                            $day_to,
                            $day_from
                        ), ARRAY_A);
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    }
                    foreach ( $availability_cache['bookings'][ $bookings_key ] as $busy ) {
                        $busy_tz = $local_tz_obj;
                        if ( ! empty( $busy['booking_timezone'] ) ) {
                            try { $busy_tz = new DateTimeZone( (string) $busy['booking_timezone'] ); } catch ( Exception $exception ) { $busy_tz = $local_tz_obj; }
                        }
                        $busy_start = new DateTime( (string) $busy['start_time'], $busy_tz );
                        $busy_end   = new DateTime( (string) $busy['end_time'], $busy_tz );
                        if ( $busy_start < $win_end && $busy_end > $win_start ) {
                            return false;
                        }
                    }

                    $resource_key = intval( $service_for_window ) . '|' . $slot_date;
                    if ( class_exists( 'YATOON_Resources' ) ) {
                        if ( ! array_key_exists( $resource_key, $availability_cache['resources'] ) ) {
                            $resource_from = ( new DateTime( $slot_date . ' 00:00:00', $local_tz_obj ) )->modify( '-1 day' );
                            $resource_to   = ( new DateTime( $slot_date . ' 23:59:59', $local_tz_obj ) )->modify( '+1 day' );
                            $availability_cache['resources'][ $resource_key ] = YATOON_Resources::day_planner( $service_for_window, $resource_from, $resource_to, 0, $requested_location_id );
                        }
                        $resource_plan = $availability_cache['resources'][ $resource_key ];
                        if ( null !== $resource_plan && ! YATOON_Resources::plan_allows( $resource_plan, $win_start, $win_end ) ) {
                            return false;
                        }
                    }

                    // 4.4.3: external calendar busy time (two-way Google sync).
                    if (YATOON_Business_Hours::has_external_busy_conflict(intval($staff_id), $win_start, $win_end)) {
                        return false;
                    }

                    return !YATOON_Business_Hours::has_staff_time_off_conflict(intval($staff_id), $win_start, $win_end, $local_tz_obj);
                };

                $segments = array();
                $guest_offsets = array();
                foreach ($all_service_ids_arr as $idx => $svc_id_for_segment) {
                    $svc_id_for_segment = intval($svc_id_for_segment);
                    if ($svc_id_for_segment <= 0) {
                        continue;
                    }
                    $guest_label = isset($all_guest_labels_arr[ $idx ]) && $all_guest_labels_arr[ $idx ] !== '' ? $all_guest_labels_arr[ $idx ] : 'Me';
                    $offset = isset($guest_offsets[ $guest_label ]) ? intval($guest_offsets[ $guest_label ]) : 0;
                    $duration = $duration_for_service($idx, $svc_id_for_segment);
                    $guest_offsets[ $guest_label ] = $offset + $duration;
                    $segments[] = array(
                        'service_id' => $svc_id_for_segment,
                        'staff_id'   => isset($all_staff_ids[ $idx ]) ? intval($all_staff_ids[ $idx ]) : 0,
                        'offset'     => $offset,
                        'duration'   => $duration,
                    );
                }

                $whole_cart_slot_is_available = function ( $slot ) use ( $segments, $eligible_local_staff, $staff_window_is_free, $local_tz_obj ) {
                    if (empty($segments)) {
                        return true;
                    }
                    try {
                        $slot_start = new DateTime($slot['start_at']);
                        $slot_start->setTimezone($local_tz_obj);
                    } catch (Exception $e) {
                        return false;
                    }

                    $windows = array();
                    foreach ($segments as $segment) {
                        $win_start = clone $slot_start;
                        if ($segment['offset'] > 0) {
                            $win_start->modify('+' . intval($segment['offset']) . ' minutes');
                        }
                        $win_end = clone $win_start;
                        $win_end->modify('+' . intval($segment['duration']) . ' minutes');
                        $candidates = $eligible_local_staff($segment['service_id'], $segment['staff_id']);
                        if (empty($candidates)) {
                            return false;
                        }
                        $windows[] = array(
                            'start'      => $win_start,
                            'end'        => $win_end,
                            'service_id' => $segment['service_id'],
                            'candidates' => $candidates,
                        );
                    }

                    $try_assign = function ( $idx, $assigned_windows ) use ( &$try_assign, $windows, $staff_window_is_free ) {
                        if ($idx >= count($windows)) {
                            return true;
                        }
                        foreach ($windows[ $idx ]['candidates'] as $candidate_staff_id) {
                            if (!$staff_window_is_free($candidate_staff_id, $windows[ $idx ]['service_id'], $windows[ $idx ]['start'], $windows[ $idx ]['end'], $assigned_windows)) {
                                continue;
                            }
                            $next_assigned = $assigned_windows;
                            $next_assigned[] = array(
                                'staff_id' => intval($candidate_staff_id),
                                'start'    => $windows[ $idx ]['start'],
                                'end'      => $windows[ $idx ]['end'],
                            );
                            if ($try_assign($idx + 1, $next_assigned)) {
                                return true;
                            }
                        }
                        return false;
                    };

                    return $try_assign(0, array());
                };

                $slots = array_values(array_filter($slots, $whole_cart_slot_is_available));
            }
            // 4.7.1: also skip the whole block when no location was requested.
            // filter_slots() returns the list unchanged in that case, so the
            // lookup below was pure cost -- and it was the statement that
            // dereferenced the unbound $wpdb.
            if ( class_exists( 'YATOON_Staff_Locations' ) && $staff_id > 0 && $requested_location_id > 0 ) {
                $duration_for_rule = $total_duration_hint > 0
                    ? $total_duration_hint
                    : absint( yatoon_db_get_var( $wpdb->prepare( "SELECT duration_minutes FROM {$wpdb->prefix}yatoon_services WHERE id=%d", $service_id ) ) );
                $slots = YATOON_Staff_Locations::filter_slots( $slots, $staff_id, $service_id, $requested_location_id, $duration_for_rule, $date );
            }
            if (empty($slots)) {
                $msg = ( $date === $today_str_early )
                    ? __('No more available times today. Please choose another date.', 'yatoon-booking-system')
                    : __('No available times on this date. All slots may be booked.', 'yatoon-booking-system');
                wp_send_json_error(array('message' => $msg, 'no_availability' => true));
            }

            wp_send_json_success(array(
                'times' => $slots,
                'count' => count($slots),
                'mode'  => 'local',
            ));
        }

        // -- SQUARE MODE below - local business hours are NOT consulted --------

        // ------------------------------------------------------------
        // MULTI-STAFF INTERSECTION MODE (including Any Staff expansion)
        //
        // Handles two scenarios:
        // A) All staff are named -> find times ALL are free simultaneously
        // B) Some staff = "Any staff" (id=0) -> expand to all eligible staff,
        //    find a valid assignment where all services can be covered at once.
        //    e.g. Staff A is booked for svc1, "Any staff" for svc2:
        //    -> check if that staff (or any other available staff) can cover svc2
        //      at the same start time AFTER finishing svc1.
        //    Square handles sequential booking natively - if the staff has a slot
        //    at T that's long enough for BOTH services, Square will show it.
        //    But if the staff is only free for svc1's duration, the slot won't appear
        //    for svc2 - so "Any staff" must be resolved to a real staff member
        //    who has enough time, not just whoever Square returns for "null".
        // ------------------------------------------------------------
        if (!empty($all_staff_ids) && count($all_staff_ids) > 1) {
            global $wpdb;
            $table_staff_ms    = $wpdb->prefix . 'yatoon_staff';
            $table_options_ms  = $wpdb->prefix . 'yatoon_service_options';
            $table_ss_ms       = $wpdb->prefix . 'yatoon_staff_services';

            $timezone_ms   = yatoon_timezone_string( $requested_location_id ?: null );
            $tz_obj_ms     = new DateTimeZone($timezone_ms);
            $date_start_ms = ( new DateTime($date . ' 00:00:00', $tz_obj_ms) )->format('c');
            $date_end_ms   = ( new DateTime($date . ' 23:59:59', $tz_obj_ms) )->format('c');

            // -- Helper: fetch Square slots for one staff + one variation list -
            $get_staff_slots = function ( $sq_staff_id, $variations, $date_s, $date_e ) use ( $tz_obj_ms ) {
                $slots = array();
                foreach ($variations as $var_id) {
                    $resp = $this->square_api->search_availability($var_id, $date_s, $date_e, $sq_staff_id);
                    if (is_wp_error($resp) || !isset($resp['availabilities'])) { continue;
                    }
                    foreach ($resp['availabilities'] as $av) {
                        if (empty($av['start_at'])) { continue;
                        }
                        $t = new DateTime($av['start_at']);
                        $t->setTimezone($tz_obj_ms);
                        $key = $t->format('H:i');
                        if (!isset($slots[ $key ])) { $slots[ $key ] = $av['start_at'];
                        }
                    }
                    if (!empty($slots)) { break;
                    }
                }
                return $slots;
            };

            // -- Helper: get variation square_ids for a list of option DB IDs -
            $get_variations = function ( $opt_ids, $fallback_service_id ) use ( $wpdb, $table_options_ms ) {
                $vars = array();
                if (!empty($opt_ids)) {
                    $clean = array_map('intval', (array) $opt_ids);
                    $ph    = implode(',', array_fill(0, count($clean), '%d'));
                    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- 
                    $rows  = yatoon_db_get_results(
                        $wpdb->prepare("SELECT square_id FROM $table_options_ms WHERE id IN ($ph) AND square_id != ''", ...$clean)
                    );
                    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
                    foreach ($rows as $r) { $vars[] = $r->square_id;
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    }
                }
                if (empty($vars) && $fallback_service_id) {
                    $rows = yatoon_db_get_results($wpdb->prepare(
                        "SELECT square_id FROM $table_options_ms WHERE service_id = %d AND square_id != '' LIMIT 3",
                        $fallback_service_id
                    ));
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    foreach ($rows as $r) { $vars[] = $r->square_id;
                    }
                }
                return $vars;
            };

            // -- Helper: get all active bookable staff who can do a service ----
            // First tries yatoon_staff_services for precise assignment; if the table has no
            // entries for this service (e.g. after a sync that missed some services),
            // falls back to ALL active bookable staff so availability is never blocked by
            // a missing DB row - Square's own availability API is the true gatekeeper.
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $get_eligible_staff = function ( $svc_id ) use ( $wpdb, $table_staff_ms, $table_ss_ms ) {
                $assigned = yatoon_db_get_results($wpdb->prepare("
                    SELECT s.id, s.square_id, s.name
                    FROM $table_staff_ms s
                    INNER JOIN $table_ss_ms ss ON s.id = ss.staff_id
                    WHERE s.is_active = 1 AND s.is_bookable = 1 AND ss.service_id = %d
                    ORDER BY s.sort_order ASC, s.name ASC
                ", $svc_id));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if (!empty($assigned)) { return $assigned;
                }
                // Fallback: yatoon_staff_services has no rows for this service.
                // Return all bookable staff - Square's availability API will filter
                // to only those who actually have the service in their booking profile.
                yatoon_safe_log("SBS get_eligible_staff: yatoon_staff_services empty for service_id=$svc_id - falling back to all bookable staff");
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                return yatoon_db_get_results(
                    "SELECT id, square_id, name FROM $table_staff_ms WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order ASC, name ASC"
                );
            };

            $get_position_duration = function ( $opt_ids, $fallback_service_id ) use ( $wpdb ) {
                $opt_ids = is_array($opt_ids) ? $opt_ids : array();
                if (!empty($opt_ids)) {
                    $opt_dur = yatoon_db_get_var($wpdb->prepare(
                        "SELECT duration_minutes FROM {$wpdb->prefix}yatoon_service_options WHERE id = %d LIMIT 1",
                        intval($opt_ids[0])
                    ));
                    if ($opt_dur) {
                        return max(1, intval($opt_dur));
                    }
                }

                $svc_dur = yatoon_db_get_var($wpdb->prepare(
                    "SELECT duration_minutes FROM {$wpdb->prefix}yatoon_services WHERE id = %d LIMIT 1",
                    intval($fallback_service_id)
                ));

                return $svc_dur ? max(1, intval($svc_dur)) : 60;
            };

            // -- Check if any staff_id = 0 (Any staff) in the list -------------
            $has_any_staff = in_array(0, $all_staff_ids, true);

            if (!$has_any_staff) {
                // -------------------------------------------------------------
                // CASE A: All staff are explicitly named.
                // Group services by staff member, then query each staff with ALL
                // their services as one multi-segment request so Square validates
                // the combined duration (e.g. Staff: 40min + 30min = 70min)
                // against her actual availability window in a single API call.
                // -------------------------------------------------------------

                // Build per-guest segment lists. Each guest's services are sequential,
                // while separate guests must share the same appointment start time.
                $guest_segments = array(); // guest_label => [segment, ...]
                $guest_offsets  = array();
                $staff_windows  = array();
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                foreach ($all_staff_ids as $s_idx => $s_id) {
                    $s_row = yatoon_db_get_row($wpdb->prepare("SELECT square_id FROM $table_staff_ms WHERE id = %d", $s_id));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    if (!$s_row || empty($s_row->square_id)) { continue;
                    }
                    $s_opts = isset($all_option_ids_arr[ $s_idx ]) ? (array) $all_option_ids_arr[ $s_idx ] : array();
                    $s_fallback_svc = isset($all_service_ids_arr[ $s_idx ]) && $all_service_ids_arr[ $s_idx ] > 0
                        ? $all_service_ids_arr[ $s_idx ]
                        : $service_id;
                    $s_vars = $get_variations($s_opts, $s_fallback_svc);
                    if (empty($s_vars)) { continue;
                    }

                    $guest_label = isset($all_guest_labels_arr[ $s_idx ]) && $all_guest_labels_arr[ $s_idx ] !== ''
                        ? $all_guest_labels_arr[ $s_idx ]
                        : 'Me';
                    if (!isset($guest_offsets[ $guest_label ])) {
                        $guest_offsets[ $guest_label ] = 0;
                    }
                    $pos_offset   = intval($guest_offsets[ $guest_label ]);
                    $pos_duration = isset($all_durations_arr[ $s_idx ]) && intval($all_durations_arr[ $s_idx ]) > 0
                        ? max(1, intval($all_durations_arr[ $s_idx ]))
                        : $get_position_duration($s_opts, $s_fallback_svc);
                    $guest_offsets[ $guest_label ] += $pos_duration;

                    if (!isset($staff_windows[ $s_id ])) {
                        $staff_windows[ $s_id ] = array();
                    }
                    foreach ($staff_windows[ $s_id ] as $window) {
                        if ($pos_offset < $window['end'] && ( $pos_offset + $pos_duration ) > $window['start']) {
                            wp_send_json_error(array(
                                'message'         => __('One staff member cannot serve multiple guests at the same start time. Please choose different staff or Any staff.', 'yatoon-booking-system'),
                                'no_availability' => true,
                            ));
                        }
                    }
                    $staff_windows[ $s_id ][] = array(
                        'start' => $pos_offset,
                        'end'   => $pos_offset + $pos_duration,
                    );

                    if (!isset($guest_segments[ $guest_label ])) {
                        $guest_segments[ $guest_label ] = array();
                    }
                    foreach ($s_vars as $v) {
                        $guest_segments[ $guest_label ][] = array(
                            'variation_id'   => $v,
                            'team_member_id' => $s_row->square_id,
                        );
                    }
                }

                if (!empty($guest_segments)) {
                    $times_per_guest = array();
                    foreach ($guest_segments as $guest_label => $segments) {
                        $resp  = $this->square_api->search_availability_multi_segment($segments, $date_start_ms, $date_end_ms);
                        $slots = array();
                        if (!is_wp_error($resp) && isset($resp['availabilities'])) {
                            foreach ($resp['availabilities'] as $av) {
                                if (empty($av['start_at'])) { continue;
                                }
                                $t = new DateTime($av['start_at']);
                                $t->setTimezone($tz_obj_ms);
                                $key = $t->format('H:i');
                                if (!isset($slots[ $key ])) { $slots[ $key ] = $av['start_at'];
                                }
                            }
                        }
                        yatoon_safe_log("SBS Multi-Guest(A multi-seg) - guest=$guest_label segs=" . count($segments) . ' slots=' . count($slots));
                        $times_per_guest[ $guest_label ] = $slots;
                    }

                    // Intersect across guests so every guest can begin together.
                    $intersection = reset($times_per_guest);
                    foreach ($times_per_guest as $slots) {
                        $intersection = array_intersect_key($intersection, $slots);
                    }
                    ksort($intersection);

                    if (empty($intersection)) {
                        wp_send_json_error(array(
                            'message'         => ( $external_closed_day_message() ?: __('We could not find a time when all selected staff are available together.', 'yatoon-booking-system') ),
                            'no_availability' => true,
                        ));
                    }

                    $final_times = array();
                    foreach ($intersection as $key => $start_at) {
                        $t = new DateTime($start_at);
                        $t->setTimezone($tz_obj_ms);
                        $final_times[] = array('time' => $key, 'display' => $t->format('g:i A'), 'start_at' => $start_at);
                    }
                    $final_times = $apply_cutoff($final_times, $total_duration_hint, $date);
                    if (empty($final_times)) {
                        wp_send_json_error(array('message' => __('No available times - all remaining slots would end after our closing time.', 'yatoon-booking-system'), 'no_availability' => true));
                    }
                    wp_send_json_success(array('times' => $final_times, 'count' => count($final_times), 'mode' => 'square_multi_staff'));
                }
                // fall through to single-staff query if no staff_segments

            } else {
                // -------------------------------------------------------------
                // CASE B: Mixed - some staff named, at least one is "Any staff"
                //
                // SEQUENTIAL MODEL (mirrors Square's own logic):
                // Services run one after another in booking order. For booking
                // start time T:
                //   - Position 0 runs  T -> T+dur0          (staffA)
                //   - Position 1 runs  T+dur0 -> T+dur0+dur1 (staffB or staffA)
                //   - etc.
                //
                // For "Any staff" positions we enumerate all eligible staff
                // combinations and use Square's multi-segment API with the FULL
                // ordered segment list (named + any, in position order). Square
                // validates each staff's window at the correct sequential offset.
                //
                // This is exactly how Square's widget works - e.g. Dipping Powder
                // 11:15 (Staff A, 35 min) + Acrylic Fill-in 12:00 (Staff B, 40 min) ->
                // shows 11:15 as a valid slot.
                // -------------------------------------------------------------

                // Step 1: Parse each position - named vs any-staff
                // ordered_positions[s_idx] = ['type' => 'named'|'any', 'staff_id'=>...,
                //   'sq_id'=>..., 'variations'=>[...], 'duration'=>..., 'candidates'=>...]
                $ordered_positions = array();
                $has_named = false;

                foreach ($all_staff_ids as $s_idx => $s_id) {
                    $s_opts = isset($all_option_ids_arr[ $s_idx ]) ? (array) $all_option_ids_arr[ $s_idx ] : array();
                    $s_fallback_svc = isset($all_service_ids_arr[ $s_idx ]) && $all_service_ids_arr[ $s_idx ] > 0
                        ? $all_service_ids_arr[ $s_idx ]
                        : $service_id;
                    $s_vars = $get_variations($s_opts, $s_fallback_svc);
                    $pos_duration = isset($all_durations_arr[ $s_idx ]) && intval($all_durations_arr[ $s_idx ]) > 0
                        ? max(1, intval($all_durations_arr[ $s_idx ]))
                        : $get_position_duration($s_opts, $s_fallback_svc);

                    if ($s_id === 0) {
                        // Any staff position
                        $svc_for_any = $s_fallback_svc;
                        if (!empty($s_opts)) {
                            $opt_svc = yatoon_db_get_var($wpdb->prepare(
                                "SELECT service_id FROM {$wpdb->prefix}yatoon_service_options WHERE id = %d LIMIT 1",
                                intval($s_opts[0])
                            ));
                            if ($opt_svc) { $svc_for_any = intval($opt_svc);
                            }
                        }
                        $candidates = $get_eligible_staff($svc_for_any);
                        $ordered_positions[ $s_idx ] = array(
                            'type'       => 'any',
                            'variations' => $s_vars,
                            'duration'   => $pos_duration,
                            'candidates' => $candidates,
                            'service_id' => $svc_for_any,
                        );
                    } else {
                        // Named staff position
                        $s_row = yatoon_db_get_row($wpdb->prepare(
                            "SELECT id, square_id, name FROM {$wpdb->prefix}yatoon_staff WHERE id = %d", $s_id
                        ));
                        if (!$s_row || empty($s_row->square_id) || empty($s_vars)) { continue;
                        }
                        $has_named = true;
                        $ordered_positions[ $s_idx ] = array(
                            'type'      => 'named',
                            'staff_id'  => $s_id,
                            'sq_id'     => $s_row->square_id,
                            'name'      => $s_row->name,
                            'variations' => $s_vars,
                            'duration'  => $pos_duration,
                        );
                    }
                }

                if (empty($ordered_positions)) {
                    wp_send_json_error(array('message' => __('No valid services found.', 'yatoon-booking-system'), 'no_availability' => true));
                }

                // Step 2: Pre-compute start times for each position.
                // Same guest = sequential services. Different guests = same start time.
                // and filter out candidates who have DB conflicts at their actual time window.
                $guest_offsets = array();
                foreach ($ordered_positions as $s_idx => $pos) {
                    if ($pos['type'] === 'any') {
                        // We don't know exact start until user picks a time, so we use
                        // the DB check only at booking time (Pass2). At Step 4 we trust Square.
                        // The key fix is: don't allow same staff twice in simultaneous positions.
                        // For sequential (non-overlapping) positions, same staff is OK.
                    }
                    $guest_label = isset($all_guest_labels_arr[ $s_idx ]) && $all_guest_labels_arr[ $s_idx ] !== ''
                        ? $all_guest_labels_arr[ $s_idx ]
                        : 'Me';
                    if (!isset($guest_offsets[ $guest_label ])) {
                        $guest_offsets[ $guest_label ] = 0;
                    }
                    $ordered_positions[ $s_idx ]['guest_label'] = $guest_label;
                    $ordered_positions[ $s_idx ]['cum_offset']  = intval($guest_offsets[ $guest_label ]);
                    $guest_offsets[ $guest_label ] += intval($pos['duration'] ?? 60);
                }

                // Build all candidate combinations to query
                // For named positions, the staff is fixed.
                // For any-positions, enumerate candidates.
                // Separate into any-positions array (ordered by s_idx)
                $any_idxs = array();
                foreach ($ordered_positions as $s_idx => $pos) {
                    if ($pos['type'] === 'any') { $any_idxs[] = $s_idx;
                    }
                }

                // Build combination arrays for any-positions
                // Each combination: [s_idx => candidate_object, ...]
                $combinations = array(array()); // start with one empty combination
                foreach ($any_idxs as $s_idx) {
                    $pos = $ordered_positions[ $s_idx ];
                    $pos_offset = $pos['cum_offset'] ?? 0;
                    $new_combos = array();
                    foreach ($combinations as $combo) {
                        foreach ($pos['candidates'] as $cand) {
                            if (empty($cand->square_id)) { continue;
                            }
                            // For two any-positions at the SAME offset (simultaneous),
                            // do NOT allow the same staff twice.
                            // For sequential positions (different offsets), same staff is OK.
                            $conflict_with_same_offset = false;
                            foreach ($combo as $prev_idx => $prev_cand) {
                                $prev_offset = $ordered_positions[ $prev_idx ]['cum_offset'] ?? -1;
                                if ($prev_offset === $pos_offset && $prev_cand->square_id === $cand->square_id) {
                                    $conflict_with_same_offset = true;
                                    break;
                                }
                            }
                            if ($conflict_with_same_offset) { continue;
                            }
                            $new_combo = $combo;
                            $new_combo[ $s_idx ] = $cand;
                            $new_combos[] = $new_combo;
                        }
                    }
                    $combinations = $new_combos;
                }

                // Deduplicate combinations that would produce identical API queries
                // (same staff assignment for all positions in same order)
                $combo_keys_seen = array();
                $unique_combos = array();
                foreach ($combinations as $combo) {
                    $key_parts = array();
                    foreach ($ordered_positions as $s_idx => $pos) {
                        if ($pos['type'] === 'named') {
                            $key_parts[] = 'n' . $pos['sq_id'];
                        } else {
                            $cand = isset($combo[ $s_idx ]) ? $combo[ $s_idx ] : null;
                            $key_parts[] = 'a' . ( $cand ? $cand->square_id : '?' );
                        }
                    }
                    $ckey = implode('|', $key_parts);
                    if (!isset($combo_keys_seen[ $ckey ])) {
                        $combo_keys_seen[ $ckey ] = true;
                        $unique_combos[] = $combo;
                    }
                }

                // Step 3: For each unique combination, query Square per guest.
                // Each guest's services are sequential; different guests start together.
                $valid_slots           = array(); // 'H:i' => start_at
                $valid_slots_staff_map = array(); // 'H:i' => [s_idx => sq_staff_id]

                foreach ($unique_combos as $combo) {
                    $guest_segments = array();
                    $staff_windows  = array();
                    $slot_staff     = array();
                    $valid_combo    = true;

                    foreach ($ordered_positions as $s_idx => $pos) {
                        if (empty($pos['variations'])) {
                            $valid_combo = false;
break;
                        }
                        if ($pos['type'] === 'named') {
                            $sq_staff_id = $pos['sq_id'];
                        } else {
                            $cand = isset($combo[ $s_idx ]) ? $combo[ $s_idx ] : null;
                            if (!$cand || empty($cand->square_id)) { $valid_combo = false;
break; }
                            $sq_staff_id = $cand->square_id;
                        }

                        $offset   = intval($pos['cum_offset'] ?? 0);
                        $duration = intval($pos['duration'] ?? 60);
                        if (!isset($staff_windows[ $sq_staff_id ])) {
                            $staff_windows[ $sq_staff_id ] = array();
                        }
                        foreach ($staff_windows[ $sq_staff_id ] as $window) {
                            if ($offset < $window['end'] && ( $offset + $duration ) > $window['start']) {
                                $valid_combo = false;
                                break 2;
                            }
                        }
                        $staff_windows[ $sq_staff_id ][] = array('start' => $offset, 'end' => $offset + $duration);

                        $guest_label = isset($pos['guest_label']) && $pos['guest_label'] !== '' ? $pos['guest_label'] : 'Me';
                        if (!isset($guest_segments[ $guest_label ])) {
                            $guest_segments[ $guest_label ] = array();
                        }
                        foreach ($pos['variations'] as $variation_id) {
                            $guest_segments[ $guest_label ][] = array(
                                'variation_id'   => $variation_id,
                                'team_member_id' => $sq_staff_id,
                            );
                        }
                        $slot_staff[ $s_idx ] = $sq_staff_id;
                    }

                    if (!$valid_combo || empty($guest_segments)) { continue;
                    }

                    $combo_intersection = null;
                    foreach ($guest_segments as $guest_label => $segments) {
                        $resp = $this->square_api->search_availability_multi_segment($segments, $date_start_ms, $date_end_ms);
                        if (is_wp_error($resp) || !isset($resp['availabilities'])) {
                            $combo_intersection = array();
                            break;
                        }

                        $guest_slots = array();
                        foreach ($resp['availabilities'] as $av) {
                            if (empty($av['start_at'])) { continue;
                            }
                            $t = new DateTime($av['start_at']);
                            $t->setTimezone($tz_obj_ms);
                            $guest_slots[ $t->format('H:i') ] = $av['start_at'];
                        }

                        $combo_intersection = ( $combo_intersection === null )
                            ? $guest_slots
                            : array_intersect_key($combo_intersection, $guest_slots);
                        if (empty($combo_intersection)) { break;
                        }
                    }

                    if (empty($combo_intersection)) { continue;
                    }

                    foreach ($combo_intersection as $key => $start_at) {
                        // Always record this slot (from all combos) so ALL valid times are shown.
                        if (!isset($valid_slots[ $key ])) {
                            $valid_slots[ $key ] = $start_at;
                        }
                        if (!isset($valid_slots_staff_map[ $key ])) {
                            $valid_slots_staff_map[ $key ] = $slot_staff;
                        }
                    }
                }

                ksort($valid_slots);
                yatoon_safe_log('SBS Multi-Staff(B sequential) - combos=' . count($unique_combos) . ' valid slots=' . count($valid_slots));

                if (empty($valid_slots)) {
                    wp_send_json_error(array(
                        'message'         => ( $external_closed_day_message() ?: __('We could not find a time when all selected staff are available together.', 'yatoon-booking-system') ),
                        'no_availability' => true,
                    ));
                }

                $final_times = array();
                foreach ($valid_slots as $key => $start_at) {
                    $t = new DateTime($start_at);
                    $t->setTimezone($tz_obj_ms);
                    $entry = array('time' => $key, 'display' => $t->format('g:i A'), 'start_at' => $start_at);
                    if (isset($valid_slots_staff_map[ $key ])) {
                        $entry['staff_map'] = $valid_slots_staff_map[ $key ];
                    }
                    $final_times[] = $entry;
                }
                $final_times = $apply_cutoff($final_times, $total_duration_hint, $date);
                if (empty($final_times)) {
                    wp_send_json_error(array('message' => __('No available times - all remaining slots would end after our closing time.', 'yatoon-booking-system'), 'no_availability' => true));
                }
                wp_send_json_success(array('times' => $final_times, 'count' => count($final_times), 'mode' => 'square_any_staff'));
            }
            // fall through to single-staff query if no valid data
        }

        // -- Real-time Square API availability query -----------------------------
        global $wpdb;
        $table_services = $wpdb->prefix . 'yatoon_services';
        $table_staff    = $wpdb->prefix . 'yatoon_staff';

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $service = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_services WHERE id = %d", $service_id));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if (!$service) {
            wp_send_json_error(array('message' => __('Service not found', 'yatoon-booking-system')));
        }

        // CORRECT: yatoon_service_options.square_id = Square ITEM_VARIATION ID (needed for availability search)
        //          yatoon_services.square_id         = Square ITEM ID (parent, NOT usable for availability)
        $table_options = $wpdb->prefix . 'yatoon_service_options';

        // Parse the user-selected option IDs (sent from frontend Step 2)
        $selected_option_ids = array();
        if (!empty($_POST['option_ids'])) {
            $raw = json_decode(stripslashes($_POST['option_ids']), true);
            if (is_array($raw)) {
                $selected_option_ids = array_map('intval', $raw);
            }
        }

        // KEY FIX: If the user selected a specific option (e.g. "Acrylic Full Set" = 120 min),
        // we MUST query Square using ONLY that variation's ID.
        // Square's availability API uses the variation to determine required duration:
        // querying the wrong variation (e.g. "Acrylic Fill-in" = 40 min) returns slots that
        // don't have enough time for the actual service selected.
        //
        // Only fall back to "all variations for this service" when NO option was selected
        // (user didn't pick a sub-option, just the parent service).
        if (!empty($selected_option_ids)) {
            // User selected specific option(s) - use ONLY those variations.
            // ORDER BY sort_order ASC, id ASC ensures the primary (first) option comes first.
            $placeholders = implode(',', array_fill(0, count($selected_option_ids), '%d'));
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- 
            $all_variations = yatoon_db_get_results(
                $wpdb->prepare(
                    "SELECT id, square_id, name, duration_minutes FROM $table_options WHERE id IN ($placeholders) AND square_id != '' ORDER BY sort_order ASC, id ASC",
                    ...$selected_option_ids
                )
            );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
            yatoon_safe_log('SBS Availability Debug - Using SELECTED option variation(s): ' . implode(', ', array_column((array) $all_variations, 'name')));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        } else {
            // No option selected - get the default/first variation for this service
            $all_variations = yatoon_db_get_results($wpdb->prepare(
                "SELECT id, square_id, name, duration_minutes FROM $table_options WHERE service_id = %d AND square_id != '' ORDER BY id ASC LIMIT 1",
                $service_id
            ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            yatoon_safe_log('SBS Availability Debug - No option selected, using default variation: ' . ( !empty($all_variations) ? $all_variations[0]->name : 'NONE' ));
        }

        $variation_id = !empty($all_variations) ? $all_variations[0]->square_id : null;

        // -- KEY FIX: single-service multi-option ------------------------------
        // When the user picks multiple options under the SAME service (e.g. "Acrylic Full Set"
        // + "Acrylic on Toe" both stored as options of one service), $all_variations contains
        // more than one variation.  Square's availability API MUST be called with ONLY ONE
        // variation - the PRIMARY one (longest duration = the main service).
        //
        // The "break on first result" loop below was designed for "try multiple candidate
        // variations, use whichever Square knows about". But when TWO semantically different
        // variations are present (main + add-on), whichever happens to be first in the DB
        // order gets queried first; if that's the add-on (short duration, possibly no Square
        // availability on its own), it gets 0 results, falls through to the main - BUT if the
        // add-on DOES have some Square slots (e.g. it's also a standalone service), the break
        // fires on it and the main is never queried, returning wrong/no results.
        //
        // Correct behaviour: sort by duration DESC so the primary (longest) variation is
        // always [0], query ONLY that one, and accumulate the remaining durations into
        // $addon_duration for the local secondary filter.
        if (count($all_variations) > 1) {
            // Sort by duration_minutes DESC - primary service always has the longest duration
            usort($all_variations, function ( $a, $b ) {
                return intval($b->duration_minutes) - intval($a->duration_minutes);
            });
            $extra_duration = 0;
            foreach (array_slice((array) $all_variations, 1) as $extra_var) {
                $extra_duration += intval($extra_var->duration_minutes);
            }
            $addon_duration += $extra_duration;
            $all_variations = array($all_variations[0]); // only the primary (longest) variation
            yatoon_safe_log("SBS Availability Debug - multi-option same service: primary='{$all_variations[0]->name}' ({$all_variations[0]->duration_minutes}min), added {$extra_duration}min to addon_duration (now {$addon_duration}min)");
        }

        // Debug log
        yatoon_safe_log("SBS Availability Debug - service: {$service->name} (id={$service_id}), date={$date}, staff_id={$staff_id}");
        yatoon_safe_log("SBS Availability Debug - service square_id (ITEM): {$service->square_id}");
        yatoon_safe_log('SBS Availability Debug - selected_option_ids: ' . wp_json_encode($selected_option_ids));
        yatoon_safe_log('SBS Availability Debug - variations found: ' . count($all_variations));
        foreach ($all_variations as $v) {
            yatoon_safe_log("  variation: id={$v->id}, name={$v->name}, square_id={$v->square_id}");
        }
        yatoon_safe_log('SBS Availability Debug - using variation_id: ' . ( $variation_id ?: 'NONE' ));

        // If no options exist, the service has no variations - cannot query Square availability
        if (empty($variation_id)) {
            // Square mode: no variation ID means we can't check Square - tell user to call
            wp_send_json_error(array(
                'message'         => __('Unable to check availability for this service. Please call us to book.', 'yatoon-booking-system'),
                'no_availability' => true,
            ));
        }

        $timezone   = yatoon_timezone_string( $requested_location_id ?: null );
        $tz_obj     = new DateTimeZone($timezone);
        $date_start = new DateTime($date . ' 00:00:00', $tz_obj);
        $date_end   = new DateTime($date . ' 23:59:59', $tz_obj);
        $start_date = $date_start->format('c');
        $end_date   = $date_end->format('c');

        // Build the list of Square team member IDs to query.
        // staff_id > 0  -> one specific staff member.
        // staff_id = 0  -> "Any staff": pass the explicit eligible team-member set to
        //                  Square in one request for the common single-service path.
        //                  Never pass null: that would include ineligible staff.
        $staff_square_ids_to_query = array();
        $sq_to_local_id = array(); // square_id -> local DB id, used for cart-busy check
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ($staff_id > 0) {
            $s = yatoon_db_get_row($wpdb->prepare("SELECT square_id, name FROM $table_staff WHERE id = %d", $staff_id));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ($s && !empty($s->square_id)) {
                // Staff created manually use a local placeholder ID. Sending that
                // value to Square always returns zero availability even when the
                // employee is free. Do not disguise a configuration mismatch as a
                // fully-booked day.
                if ( 0 === strpos( (string) $s->square_id, 'manual_' ) || 0 === strpos( (string) $s->square_id, 'local-' ) ) {
                    wp_send_json_error( array(
                        'message'         => sprintf(
                            /* translators: %s: staff member name. */
                            __( '%s is a local staff record and is not linked to Square. Sync this employee from Square, or switch the booking platform to Local Only.', 'yatoon-booking-system' ),
                            $s->name ?: __( 'This employee', 'yatoon-booking-system' )
                        ),
                        'no_availability' => true,
                        'reason'          => 'staff_not_linked_to_square',
                    ) );
                }
                $staff_square_ids_to_query[] = trim( (string) $s->square_id );
            }
        } else {
            // Any staff: ONLY query staff who are assigned to this service.
            // Do NOT fall back to all staff - that causes staff who can't do the
            // service (e.g. Lisa for Acrylic) to bleed their free slots into results.
            $table_ss_sq  = $wpdb->prefix . 'yatoon_staff_services';
            $table_stf_sq = $wpdb->prefix . 'yatoon_staff';
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $eligible = yatoon_db_get_results($wpdb->prepare("
                SELECT st.id, st.square_id, st.name
                FROM $table_stf_sq st
                INNER JOIN $table_ss_sq ss ON st.id = ss.staff_id
                WHERE st.is_active = 1 AND st.is_bookable = 1 AND ss.service_id = %d
                ORDER BY st.sort_order ASC, st.name ASC
            ", $service_id));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if (!empty($eligible)) {
                foreach ($eligible as $e) {
                    if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::is_assigned( $e->id, $service_id, $requested_location_id ) ) { continue;
                    }
                    if (!empty($e->square_id)) { $staff_square_ids_to_query[] = $e->square_id;
                    }
                }
            }
            yatoon_safe_log("SBS Availability Debug - Any staff for service_id=$service_id: found " . count($staff_square_ids_to_query) . ' eligible staff in yatoon_staff_services');
            // Build square_id -> local_id map for cart-busy check
            $sq_to_local_id = array();
            foreach ($eligible as $e) {
                if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::is_assigned( $e->id, $service_id, $requested_location_id ) ) { continue;
                }
                if (!empty($e->square_id)) { $sq_to_local_id[ $e->square_id ] = intval($e->id);
                }
            }

            // IMPORTANT: If yatoon_staff_services is empty for this service, we cannot safely
            // show availability - doing a fallback to ALL staff would include staff who
            // cannot perform this service, showing their free slots incorrectly.
            // Instead, return an error prompting the admin to rebuild service assignments.
            if (empty($staff_square_ids_to_query)) {
                wp_send_json_error(array(
                    'message'         => __('Staff-service assignments not configured. Please go to WP Admin -> Square Booking -> Staff and click "Rebuild Service Assignments" to fix availability.', 'yatoon-booking-system'),
                    'no_availability' => true,
                ));
            }
        }

        if (empty($staff_square_ids_to_query)) {
            wp_send_json_error(array(
                'message'         => __('No available staff for this service.', 'yatoon-booking-system'),
                'no_availability' => true,
            ));
        }

        yatoon_safe_log("SBS Availability Debug - start: $start_date  end: $end_date");

        // -- REVISED ANY-STAFF SLOT LOGIC -------------------------------------
        // For "Any staff" (staff_id = 0), a time slot is only available if AT LEAST
        // ONE eligible staff member is FREE at that time (not busy in the cart).
        //
        // Previous bug: $seen_times marked a slot as "done" even when skipped due to
        // cart-busy. So if Staff A's 3:30 was skipped (busy), Staff B's 3:30 still
        // passed through - even though in some cases only Staff A was eligible.
        //
        // Fix: collect per-slot data for ALL staff first, then decide per slot:
        //   - slot_free_staff[time]  = count of staff who are free at that time
        //   - slot_data[time]        = the start_at value for that slot
        // A slot is included in results only if slot_free_staff[time] >= 1.
        // ---------------------------------------------------------------------
        $slot_dur          = !empty($all_variations) ? intval($all_variations[0]->duration_minutes) : 60;
        $slot_free_staff    = array(); // time_key => count of free staff at that time
        $slot_start_at      = array(); // time_key => ISO start_at string
        $slot_free_staff_ids = array(); // time_key => [ square_staff_id, ... ]
        $square_coverage_by_staff = array(); // Square staff ID => continuous bookable windows.
        $variations_to_try = !empty($all_variations) ? $all_variations : array();
        // "Any staff" may combine employees with different service durations.
        // Keep the actual required window for each employee; the longest one is
        // only a conservative display hint and must not hide a shorter employee's
        // otherwise bookable opening.
        $staff_required_durations = array();
        if ( 0 === $staff_id ) {
            $duration_option_ids = array_values( array_unique( array_merge( $selected_option_ids, $addon_option_ids ) ) );
            foreach ( $staff_square_ids_to_query as $square_staff_id ) {
                $local_staff_id = isset( $sq_to_local_id[ $square_staff_id ] ) ? absint( $sq_to_local_id[ $square_staff_id ] ) : 0;
                $staff_required_durations[ $square_staff_id ] = $local_staff_id > 0
                    ? YATOON_Business_Hours::get_staff_service_duration( $service_id, $local_staff_id, $slot_dur + $addon_duration, $duration_option_ids )
                    : max( 1, $slot_dur + $addon_duration );
            }
        }
        $mixed_staff_durations = count( array_unique( array_values( $staff_required_durations ) ) ) > 1;

        // Preserve every segment window Square says is bookable. Overlapping
        // catalog-duration windows can then prove that a longer employee
        // override is continuously available (30-minute catalog + another
        // overlapping opening must cover a requested 45-minute appointment).
        $record_square_coverage = function ( $availability_response ) use ( &$square_coverage_by_staff ) {
            if ( is_wp_error( $availability_response ) || empty( $availability_response['availabilities'] ) ) {
                return;
            }
            foreach ( (array) $availability_response['availabilities'] as $square_opening ) {
                if ( empty( $square_opening['start_at'] ) ) { continue; }
                try {
                    $opening_start = ( new DateTime( $square_opening['start_at'] ) )->getTimestamp();
                } catch ( Exception $e ) {
                    continue;
                }
                $offset_minutes = 0;
                foreach ( (array) ( $square_opening['appointment_segments'] ?? array() ) as $opening_segment ) {
                    $segment_duration = max( 1, intval( $opening_segment['duration_minutes'] ?? 0 ) );
                    $segment_staff = trim( (string) ( $opening_segment['team_member_id'] ?? '' ) );
                    if ( '' !== $segment_staff ) {
                        $segment_start = $opening_start + ( $offset_minutes * 60 );
                        $square_coverage_by_staff[ $segment_staff ][] = array(
                            $segment_start,
                            $segment_start + ( $segment_duration * 60 ),
                        );
                    }
                    $offset_minutes += $segment_duration + max( 0, intval( $opening_segment['intermission_minutes'] ?? 0 ) );
                }
            }
        };

        // For named staff (staff_id > 0), build local_id map too so cart-busy works
        if ($staff_id > 0 && empty($sq_to_local_id) && !empty($staff_square_ids_to_query)) {
            $sq_id = $staff_square_ids_to_query[0];
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $row   = yatoon_db_get_row($wpdb->prepare("SELECT id FROM $table_staff WHERE square_id = %s LIMIT 1", $sq_id));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ($row) { $sq_to_local_id[ $sq_id ] = intval($row->id);
            }
        }

        // Helper: find a fallback bookable variation with similar duration. Cache by
        // duration within this request so a Square fallback never repeats the DB query.
        $fallback_cache = array();
        $find_bookable_fallback = function ( $target_duration_min ) use ( $wpdb, &$fallback_cache ) {
            $target_duration_min = intval( $target_duration_min );
            if ( isset( $fallback_cache[ $target_duration_min ] ) ) {
                return $fallback_cache[ $target_duration_min ];
            }
            $table_opts = $wpdb->prefix . 'yatoon_service_options';
            // Get variations with close duration (within 30 min), ordered by closest match
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $rows = yatoon_db_get_results($wpdb->prepare(
                "SELECT square_id, duration_minutes FROM {$table_opts}
                 WHERE square_id != '' AND duration_minutes BETWEEN %d AND %d
                 ORDER BY ABS(duration_minutes - %d) ASC LIMIT 10",
                max(0, $target_duration_min - 30), $target_duration_min + 30, $target_duration_min
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $fallback_cache[ $target_duration_min ] = $rows ?: array();
            return $fallback_cache[ $target_duration_min ];
        };

        // Resolve add-ons once. Previously this identical query ran once per staff.
        $addon_rows = array();
        if ( ! empty( $addon_option_ids ) ) {
            $table_opts_av = $wpdb->prefix . 'yatoon_service_options';
            $addon_ph      = implode(',', array_fill(0, count($addon_option_ids), '%d'));
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- 
            $addon_rows = yatoon_db_get_results(
                $wpdb->prepare(
                    "SELECT square_id, duration_minutes FROM $table_opts_av WHERE id IN ($addon_ph) AND square_id != ''",
                    ...$addon_option_ids
                )
            );
            // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        }

        // The common Any Staff path becomes one Square request per variation instead
        // of one request per eligible employee. Multi-segment add-ons intentionally
        // remain per-staff so every segment is guaranteed to use the same employee.
        // A batched Square response can identify just one employee for a time.
        // Group employees by required duration so a longer employee cannot
        // obscure a shorter employee who can take the same opening. This keeps
        // one request per duration group instead of one request per employee.
        $batch_any_staff = 0 === $staff_id && empty( $addon_option_ids );
        if ( $batch_any_staff && $mixed_staff_durations ) {
            $duration_groups = array();
            foreach ( $staff_square_ids_to_query as $square_staff_id ) {
                $duration_key = $staff_required_durations[ $square_staff_id ] ?? $slot_dur;
                $duration_groups[ $duration_key ][] = $square_staff_id;
            }
            $staff_queries = array_values( $duration_groups );
        } else {
            $staff_queries = $batch_any_staff ? array( $staff_square_ids_to_query ) : $staff_square_ids_to_query;
        }
        $batch_variation_id_for_recheck = '';

        foreach ($staff_queries as $staff_query) {
            $sq_staff_id = is_array( $staff_query ) ? '' : $staff_query;
            $local_id = $sq_staff_id && isset($sq_to_local_id[ $sq_staff_id ]) ? $sq_to_local_id[ $sq_staff_id ] : 0;
            foreach ($variations_to_try as $var) {
                $response_variation_id = $var->square_id;

                // -- If Add-on option IDs were sent, resolve their Square variation IDs
                // and use multi-segment availability query so Square validates the full
                // combined duration (main + addon) fits in a single continuous window.
                if (!empty($addon_option_ids)) {
                    if (!empty($addon_rows)) {
                        // Build multi-segment: [main, addon1, addon2, ...]
                        $multi_segments = array(array(
                            'variation_id'   => $var->square_id,
                            'team_member_id' => $sq_staff_id,
                        ),);
                        foreach ($addon_rows as $addon_row) {
                            $multi_segments[] = array(
                                'variation_id'   => $addon_row->square_id,
                                'team_member_id' => $sq_staff_id,
                            );
                        }
                        $response = $this->square_api->search_availability_multi_segment($multi_segments, $start_date, $end_date);
                        yatoon_safe_log("SBS Availability Debug - staff={$sq_staff_id} MULTI-SEGMENT (main+addon) query: " . ( is_wp_error($response) ? 'WP_ERROR: ' . $response->get_error_message() : ( isset($response['availabilities']) ? count($response['availabilities']) . ' slots' : 'no availabilities key' ) ));
                    } else {
                        // Addon has no square_id - fall back to single-segment + local filter
                        $response = $this->square_api->search_availability($var->square_id, $start_date, $end_date, $sq_staff_id);
                        yatoon_safe_log("SBS Availability Debug - staff={$sq_staff_id} variation='{$var->name}' (addon has no sq_id, single-segment): " . ( is_wp_error($response) ? 'WP_ERROR: ' . $response->get_error_message() : ( isset($response['availabilities']) ? count($response['availabilities']) . ' slots' : 'no availabilities key' ) ));
                    }
                } else {
                    $response = $this->square_api->search_availability($var->square_id, $start_date, $end_date, $staff_query);
                    $query_label = is_array( $staff_query ) ? 'eligible-set:' . count( $staff_query ) : $sq_staff_id;
                    yatoon_safe_log("SBS Availability Debug - staff={$query_label} variation='{$var->name}': " . ( is_wp_error($response) ? 'WP_ERROR: ' . $response->get_error_message() : ( isset($response['availabilities']) ? count($response['availabilities']) . ' slots' : 'no availabilities key' ) ));
                }

                // If this variation is not bookable on Square, try other variations with same duration
                if (!is_wp_error($response) && isset($response['errors'])) {
                    $is_not_bookable = false;
                    foreach ($response['errors'] as $err) {
                        if (!empty($err['detail']) && stripos($err['detail'], 'not bookable') !== false) {
                            $is_not_bookable = true;
                            break;
                        }
                    }
                    if ($is_not_bookable) {
                        yatoon_safe_log("SBS Availability - variation '{$var->name}' not bookable, trying fallback variations");
                        $fallbacks = $find_bookable_fallback(intval($var->duration_minutes));
                        foreach ($fallbacks as $fb) {
                            if ($fb->square_id === $var->square_id) { continue;
                            }
                            $fb_resp = $this->square_api->search_availability($fb->square_id, $start_date, $end_date, $staff_query);
                            if (!is_wp_error($fb_resp) && empty($fb_resp['errors']) && !empty($fb_resp['availabilities'])) {
                                yatoon_safe_log("SBS Availability - fallback variation {$fb->square_id} ({$fb->duration_minutes}min) returned " . count($fb_resp['availabilities']) . ' slots');
                                $response = $fb_resp;
                                $response_variation_id = $fb->square_id;
                                break;
                            }
                        }
                    }
                }

                if (is_wp_error($response)) { continue;
                }

                $record_square_coverage( $response );
                if (isset($response['availabilities']) && is_array($response['availabilities'])) {
                    foreach ($response['availabilities'] as $availability) {
                        if (empty($availability['start_at'])) { continue;
                        }
                        $t = new DateTime($availability['start_at']);
                        $t->setTimezone(new DateTimeZone($timezone));
                        $slot_key = $t->format('H:i');

                        // Record the start_at for this slot (first time we see it)
                        if (!isset($slot_start_at[ $slot_key ])) {
                            $slot_start_at[ $slot_key ] = $availability['start_at'];
                            $slot_free_staff[ $slot_key ] = 0;
                            $slot_free_staff_ids[ $slot_key ] = array();
                        }

                        // A batched Square response identifies the matching employee in
                        // appointment_segments. Union all matching eligible employees for
                        // this start time; named-staff responses retain the known ID.
                        $matched_staff_ids = array();
                        if ( is_array( $staff_query ) ) {
                            foreach ( (array) ( $availability['appointment_segments'] ?? array() ) as $segment ) {
                                $matched_id = sanitize_text_field( $segment['team_member_id'] ?? '' );
                                if ( $matched_id && in_array( $matched_id, $staff_query, true ) ) {
                                    $matched_staff_ids[] = $matched_id;
                                }
                            }
                            $matched_staff_ids = array_values( array_unique( $matched_staff_ids ) );
                        } elseif ( $sq_staff_id ) {
                            $matched_staff_ids[] = $sq_staff_id;
                        }

                        foreach ( $matched_staff_ids as $matched_staff_id ) {
                            $matched_local_id = $sq_to_local_id[ $matched_staff_id ] ?? $local_id;
                            $matched_duration = $staff_required_durations[ $matched_staff_id ] ?? ( $matched_local_id > 0
                                ? YATOON_Business_Hours::get_staff_service_duration( $service_id, $matched_local_id, $slot_dur + $addon_duration, array_values( array_unique( array_merge( $selected_option_ids, $addon_option_ids ) ) ) )
                                : $slot_dur + $addon_duration );
                            if ( $matched_local_id > 0 && $is_staff_cart_busy($matched_local_id, $t->getTimestamp(), $matched_duration) ) {
                                continue;
                            }
                            $slot_free_staff_ids[ $slot_key ][] = $matched_staff_id;
                        }
                        $slot_free_staff_ids[ $slot_key ] = array_values( array_unique( $slot_free_staff_ids[ $slot_key ] ) );
                        $slot_free_staff[ $slot_key ] = count( $slot_free_staff_ids[ $slot_key ] );
                    }
                    if (!empty($response['availabilities'])) {
                        if ( $batch_any_staff ) {
                            $batch_variation_id_for_recheck = $response_variation_id;
                        }
                        break; // got slots from this variation for this staff - try next variation
                    }
                }
            }
        } // end foreach staff

        // Rare cart-overlay fallback: Square's multi-member ANY response may choose
        // one eligible employee for a time where several employees are available.
        // If that returned employee is occupied by another item in this customer's
        // current cart, individually recheck the remaining eligible employees only
        // for those unresolved times. This preserves the fast one-request path for
        // normal traffic without hiding a slot another qualified employee can take.
        if ( $batch_any_staff && $batch_variation_id_for_recheck ) {
            $unresolved_slot_keys = array();
            foreach ( $slot_start_at as $slot_key => $unused_start_at ) {
                if ( empty( $slot_free_staff_ids[ $slot_key ] ) ) {
                    $unresolved_slot_keys[ $slot_key ] = true;
                }
            }

            foreach ( $staff_square_ids_to_query as $fallback_staff_id ) {
                if ( empty( $unresolved_slot_keys ) ) {
                    break;
                }
                $fallback_local_id = isset( $sq_to_local_id[ $fallback_staff_id ] ) ? intval( $sq_to_local_id[ $fallback_staff_id ] ) : 0;
                $fallback_response = $this->square_api->search_availability(
                    $batch_variation_id_for_recheck,
                    $start_date,
                    $end_date,
                    $fallback_staff_id
                );
                if ( is_wp_error( $fallback_response ) || empty( $fallback_response['availabilities'] ) ) {
                    continue;
                }
                $record_square_coverage( $fallback_response );

                foreach ( $fallback_response['availabilities'] as $fallback_availability ) {
                    if ( empty( $fallback_availability['start_at'] ) ) {
                        continue;
                    }
                    $fallback_time = new DateTime( $fallback_availability['start_at'] );
                    $fallback_time->setTimezone( new DateTimeZone( $timezone ) );
                    $fallback_slot_key = $fallback_time->format( 'H:i' );
                    if ( empty( $unresolved_slot_keys[ $fallback_slot_key ] ) ) {
                        continue;
                    }
                    if ( $fallback_local_id > 0 && $is_staff_cart_busy( $fallback_local_id, $fallback_time->getTimestamp(), $slot_dur ) ) {
                        continue;
                    }
                    $slot_free_staff_ids[ $fallback_slot_key ] = array( $fallback_staff_id );
                    $slot_free_staff[ $fallback_slot_key ] = 1;
                    unset( $unresolved_slot_keys[ $fallback_slot_key ] );
                }
            }
        }

        // Build final available_times: only include slots where at least 1 staff is free
        $available_times = array();
        foreach ($slot_start_at as $slot_key => $start_at) {
            if (( $slot_free_staff[ $slot_key ] ?? 0 ) >= 1) {
                $t = new DateTime($start_at);
                $t->setTimezone(new DateTimeZone($timezone));
                $free_staff_ids = array_values(array_unique($slot_free_staff_ids[ $slot_key ] ?? array()));
                $available_time = array(
                    'time'          => $slot_key,
                    'display'       => $t->format('g:i A'),
                    'start_at'      => $start_at,
                    'free_staff_ids' => $free_staff_ids,
                );
                // Keep the Square staff member that made this Any Staff slot valid.
                // The checkout can then verify the same assignment instead of
                // performing a second, potentially different Any Staff selection.
                if (0 === $staff_id && !empty($free_staff_ids)) {
                    $available_time['staff_map'] = array(0 => $free_staff_ids[0]);
                }
                $available_times[] = $available_time;
            }
        }

        // Sort by time
        usort($available_times, function ( $a, $b ) {
 return strcmp($a['time'], $b['time']);
});

        // -- Secondary filter: full-duration conflict check using Square live data --
        // Square's availability API only validates the MAIN variation duration.
        // When add-ons are selected (e.g. Custom Design = 30 min extra), a slot
        // returned by Square as "free for 45 min" may actually be blocked at
        // 45+30=75 min because the next booking starts within that window.
        //
        // IMPORTANT: Filter per-staff. A slot is kept if at least one free staff
        // member has no conflict in the full window. Don't use global busy_windows
        // that would incorrectly block slots for other staff.
        $square_full_duration = $total_duration_hint > 0
            ? $total_duration_hint
            : max( 1, $slot_dur + $addon_duration );
        if ( 0 === $staff_id && $staff_required_durations ) {
            $square_full_duration = max( $staff_required_durations );
        }
        if ($square_full_duration > $slot_dur && !empty($available_times)) {
            $timezone_filter  = yatoon_timezone_string( $requested_location_id ?: null );
            $tz_filter        = new DateTimeZone($timezone_filter);
            $total_duration   = $square_full_duration;

            // Fetch Square's live bookings for this day
            $sq_day_start = ( new DateTime($date . ' 00:00:00', $tz_filter) )->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            $sq_day_end   = ( new DateTime($date . ' 23:59:59', $tz_filter) )->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            $sq_live_bookings = $this->square_api->list_all_bookings($sq_day_start, $sq_day_end);

            // Build busy windows PER STAFF: [ staff_square_id => [ [start_ts, end_ts], ... ] ]
            $busy_by_staff = array();
            if (!empty($sq_live_bookings) && is_array($sq_live_bookings)) {
                foreach ($sq_live_bookings as $sq_bk) {
                    if (empty($sq_bk['start_at'])) { continue;
                    }
                    $status = strtoupper($sq_bk['status'] ?? '');
                    if (in_array($status, array('CANCELLED', 'NO_SHOW', 'CANCELLED_BY_SELLER', 'CANCELLED_BY_CUSTOMER'), true)) { continue;
                    }

                    $bk_start_ts = ( new DateTime($sq_bk['start_at']) )->getTimestamp();
                    $bk_segments = ( !empty($sq_bk['appointment_segments']) && is_array($sq_bk['appointment_segments']) )
                        ? array_values($sq_bk['appointment_segments'])
                        : array();

                    // 4.6.3 FIX - per-segment busy windows.
                    //
                    // A Square booking can hand the customer from one employee to
                    // the next: "Gina, 2:00 PM" is one booking whose segments are
                    // Yoyo 2:00-3:15 and Jen 3:15-4:45. The previous code summed
                    // EVERY segment's duration (165 min here) and then marked that
                    // whole block busy for EVERY employee named anywhere in the
                    // booking - so Yoyo looked occupied 2:00-4:45 PM when she was
                    // actually free from 3:15. Square's own availability search
                    // returned her real 3:15/3:30/3:45/4:00 openings and this
                    // filter then deleted all of them, which is why a service +
                    // add-on reported "No availability" on exactly the days that
                    // contained a multi-employee booking, while the same employee
                    // with two separate services (a code path that skips this
                    // filter) showed times normally.
                    //
                    // Square's appointment_segments run sequentially from the
                    // booking's start_at, so each segment is attributed to its own
                    // team member at its own offset - and only to that member.
                    $seg_offset_min  = 0;
                    $segments_mapped = false;
                    foreach ($bk_segments as $seg) {
                        $seg_dur = isset($seg['duration_minutes']) ? intval($seg['duration_minutes']) : 0;
                        if ($seg_dur <= 0) { $seg_dur = 60;
                        }
                        $seg_member = isset($seg['team_member_id']) ? trim((string) $seg['team_member_id']) : '';
                        if ($seg_member !== '') {
                            $seg_start_ts = $bk_start_ts + ( $seg_offset_min * 60 );
                            $seg_end_ts   = $seg_start_ts + ( $seg_dur * 60 );
                            if (!isset($busy_by_staff[ $seg_member ])) { $busy_by_staff[ $seg_member ] = array();
                            }
                            $busy_by_staff[ $seg_member ][] = array($seg_start_ts, $seg_end_ts);
                            $segments_mapped = true;
                        }
                        $seg_offset_min += $seg_dur + ( isset($seg['intermission_minutes']) ? max(0, intval($seg['intermission_minutes'])) : 0 );
                    }

                    // A segment with no team_member_id cannot be attributed to
                    // anyone, so it blocks nobody - exactly as before this fix,
                    // where a booking with no team member produced no window.
                    unset($segments_mapped);
                }
            }

            if ( function_exists( 'yatoon_safe_log' ) ) {
                $busy_debug = array();
                foreach ($busy_by_staff as $debug_staff_id => $debug_windows) {
                    $busy_debug[] = $debug_staff_id . ':' . count($debug_windows) . 'w';
                }
                yatoon_safe_log("SBS Addon filter - total={$total_duration}min, staff_with_busy=" . count($busy_by_staff) . ' [' . implode(' ', $busy_debug) . '], slots_before=' . count($available_times));
            }

            // Filter slots: keep slot if at least one free staff has no conflict
            $filtered_times = array();
            foreach ($available_times as $slot) {
                $slot_start_ts  = ( new DateTime($slot['start_at']) )->getTimestamp();
                $free_staff_ids = $slot['free_staff_ids'] ?? array();

                $has_free_staff = false;
                $selected_staff_id = '';
                foreach ($free_staff_ids as $sq_staff_id) {
                    $required_duration = 0 === $staff_id
                        ? ( $staff_required_durations[ $sq_staff_id ] ?? $total_duration )
                        : $total_duration;
                    $slot_end_ts = $slot_start_ts + ( $required_duration * 60 );
                    if ( ! self::square_windows_cover_interval( $square_coverage_by_staff[ $sq_staff_id ] ?? array(), $slot_start_ts, $slot_end_ts ) ) {
                        continue;
                    }
                    $staff_busy = $busy_by_staff[ $sq_staff_id ] ?? array();
                    $conflict = false;
                    foreach ($staff_busy as $bw) {
                        if ($slot_start_ts < $bw[1] && $slot_end_ts > $bw[0]) {
                            $conflict = true;
                            break;
                        }
                    }
                    if (!$conflict) {
                        $has_free_staff = true;
                        $selected_staff_id = $sq_staff_id;
                        break;
                    }
                }

                if ($has_free_staff) {
                    if (0 === $staff_id && $selected_staff_id) {
                        $slot['staff_map'] = array(0 => $selected_staff_id);
                    }
                    $filtered_times[] = $slot;
                }
            }

            yatoon_safe_log('SBS Addon filter - slots_after=' . count($filtered_times));
            $available_times = $filtered_times;
        }

        // Square returned no availability for this date. Keep Square as the
        // source of available slots, but improve the closed-day message.
        if (empty($available_times)) {
            wp_send_json_error(array(
                'message'         => ( $external_closed_day_message() ?: __('No available times on this date.', 'yatoon-booking-system') ),
                'no_availability' => true,
            ));
        }

        // Apply latest-end-time cutoff - use total_duration if hint was sent,
        // otherwise fall back to the $total_duration already computed for addon filter
        $cutoff_dur = $total_duration_hint > 0 ? $total_duration_hint
                    : ( isset($total_duration) ? $total_duration : ( isset($main_duration) ? $main_duration : 0 ) );
        if ( 0 === $staff_id && $staff_required_durations ) {
            $within_cutoff = array();
            foreach ( $available_times as $slot ) {
                $mapped_staff_id = $slot['staff_map'][0] ?? '';
                $required_duration = $staff_required_durations[ $mapped_staff_id ] ?? $cutoff_dur;
                if ( $apply_cutoff( array( $slot ), $required_duration, $date ) ) {
                    $within_cutoff[] = $slot;
                }
            }
            $available_times = $within_cutoff;
        } else {
            $available_times = $apply_cutoff($available_times, $cutoff_dur, $date);
        }
        if (empty($available_times)) {
            wp_send_json_error(array('message' => __('No available times - all remaining slots would end after our closing time.', 'yatoon-booking-system'), 'no_availability' => true));
        }

        wp_send_json_success(array(
            'times' => $available_times,
            'count' => count($available_times),
            'mode'  => 'square',
        ));
    }

        /**
     * Generate default time slots
     */
    private function generate_default_times( $date ) {
        $times = array();
        $start_hour = 9; // 9 AM
        $end_hour = 18; // 6 PM
        $interval = 30; // 30-minute interval

        for ($hour = $start_hour; $hour < $end_hour; $hour++) {
            for ($minute = 0; $minute < 60; $minute += $interval) {
                $time = sprintf('%02d:%02d', $hour, $minute);
                $timestamp = strtotime($date . ' ' . $time);

                $times[] = array(
                    'time' => $time,
                    // Both sides use gmdate so the 'Z' suffix is honest and
                    // the pair no longer depends on PHP's default timezone
                    // happening to be UTC. $timestamp came from strtotime()
                    // on the same basis, so behaviour is unchanged.
                    'display' => gmdate('g:i A', $timestamp),
                    'start_at' => gmdate('Y-m-d\TH:i:s\Z', $timestamp),
                );
            }
        }

        return $times;
    }

    /**
     * Find next available date (searches forward up to 60 days)
     * Used by the "Go to next available" button
     */
    public function get_next_available() {
        check_ajax_referer('yatoon_frontend_nonce', 'nonce');

        $service_id = isset($_POST['service_id']) ? intval($_POST['service_id'])        : 0;
        $staff_id   = isset($_POST['staff_id'])   ? intval($_POST['staff_id'])          : 0;
        $from_date  = isset($_POST['from_date'])  ? sanitize_text_field( wp_unslash( $_POST['from_date'] ) ) : '';
        $requested_location_id = absint( $_POST['yatoon_location_id'] ?? 0 );

        if (!$service_id || !$from_date) {
            wp_send_json_error(array('message' => __( 'Missing parameters', 'yatoon-booking-system' )));
        }

        $timezone_str = yatoon_timezone_string( $requested_location_id ?: null );
        $tz           = new DateTimeZone($timezone_str);
        $platform     = get_option('yatoon_active_platform', 'local');

        // Start searching from tomorrow
        $search_from = new DateTime($from_date, $tz);
        $search_from->modify('+1 day');
        $search_to   = ( clone $search_from )->modify('+59 days'); // 60-day window

        global $wpdb;

        // -- SQUARE MODE ----------------------------------------------------------
        if ($platform === 'square') {

            $table_opts_na = $wpdb->prefix . 'yatoon_service_options';
            $table_stf_na  = $wpdb->prefix . 'yatoon_staff';

            // Helper: build correct date chunks (Square max window = 32 days)
            // Returns array of ['start' => ISO8601, 'end' => ISO8601]
            $build_chunks = function ( $from_dt, $num_chunks = 2 ) {
                $chunks = array();
                for ($i = 0; $i < $num_chunks; $i++) {
                    $s = clone $from_dt;
                    $s->modify('+' . ( $i * 30 ) . ' days')->setTime(0, 0, 0);
                    $e = clone $s;
                    $e->modify('+29 days')->setTime(23, 59, 59);
                    $chunks[] = array('start' => $s->format('c'), 'end' => $e->format('c'));
                }
                return $chunks;
            };

            // Helper: resolve Square variation IDs from option DB IDs (or fallback to service default)
            // KEY FIX: If user selected specific options, use ONLY those variations.
            // Never add other variations as fallback - they have different durations
            // and would cause Square to return availability for the wrong service length.
            $resolve_vars = function ( $opt_ids, $svc_id ) use ( $wpdb, $table_opts_na ) {
                $vars = array();
                if (!empty($opt_ids)) {
                    $clean = array_map('intval', (array) $opt_ids);
                    $ph    = implode(',', array_fill(0, count($clean), '%d'));
                    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- 
                    $rows  = yatoon_db_get_results(
                        $wpdb->prepare("SELECT square_id FROM $table_opts_na WHERE id IN ($ph) AND square_id != ''", ...$clean)
                    );
                    // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
                    foreach ($rows as $r) { $vars[] = $r->square_id;
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    }
                    // Do NOT add fallback here - user chose a specific option with a specific duration
                }
                // Only use default when no option was selected at all
                if (empty($vars) && $svc_id) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $rows = yatoon_db_get_results(
                        $wpdb->prepare("SELECT square_id FROM $table_opts_na WHERE service_id = %d AND square_id != '' ORDER BY id ASC LIMIT 1", $svc_id)
                    );
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    foreach ($rows as $r) { $vars[] = $r->square_id;
                    }
                }
                return $vars;
            };

            // Helper: search all chunks for earliest date using single-service query
            $find_earliest_single = function ( $variation_ids, $sq_staff_id ) use ( $build_chunks, $search_from, $tz ) {
                $chunks   = $build_chunks($search_from, 2);
                $earliest = null;
                $disp     = null;
                foreach ($chunks as $chunk) {
                    if ($earliest !== null) { break;
                    }
                    foreach ($variation_ids as $var_id) {
                        $resp = $this->square_api->search_availability($var_id, $chunk['start'], $chunk['end'], $sq_staff_id);
                        if (is_wp_error($resp) || empty($resp['availabilities'])) { continue;
                        }
                        foreach ($resp['availabilities'] as $av) {
                            if (empty($av['start_at'])) { continue;
                            }
                            $t = new DateTime($av['start_at']);
                            $t->setTimezone($tz);
                            $d = $t->format('Y-m-d');
                            if ($earliest === null || $d < $earliest) {
                                $earliest = $d;
                                $disp     = $t->format('l, F j');
                            }
                        }
                        break; // first working variation is enough
                    }
                }
                return array($earliest, $disp);
            };

            // Helper: search all chunks for earliest date using multi-segment query
            $find_earliest_multi = function ( $segments ) use ( $build_chunks, $search_from, $tz ) {
                $chunks   = $build_chunks($search_from, 2);
                $earliest = null;
                $disp     = null;
                foreach ($chunks as $chunk) {
                    if ($earliest !== null) { break;
                    }
                    $resp = $this->square_api->search_availability_multi_segment($segments, $chunk['start'], $chunk['end']);
                    if (is_wp_error($resp) || empty($resp['availabilities'])) { continue;
                    }
                    foreach ($resp['availabilities'] as $av) {
                        if (empty($av['start_at'])) { continue;
                        }
                        $t = new DateTime($av['start_at']);
                        $t->setTimezone($tz);
                        $d = $t->format('Y-m-d');
                        if ($earliest === null || $d < $earliest) {
                            $earliest = $d;
                            $disp     = $t->format('l, F j');
                        }
                    }
                }
                return array($earliest, $disp);
            };

            // -- Parse multi-service params (sent from frontend for multi-service bookings) --
            $ms_staff_ids  = array();
            $ms_option_ids = array();
            $ms_guest_labels = array();
            $raw_sids = isset($_POST['all_staff_ids'])  ? stripslashes($_POST['all_staff_ids'])  : '';
            $raw_oids = isset($_POST['all_option_ids']) ? stripslashes($_POST['all_option_ids']) : '';
            $raw_guest_labels = isset($_POST['all_guest_labels']) ? stripslashes($_POST['all_guest_labels']) : '';
            if (!empty($raw_sids)) {
                $d = json_decode($raw_sids, true);
                if (is_array($d)) { $ms_staff_ids = array_map('intval', $d);
                }
            }
            if (!empty($raw_oids)) {
                $d = json_decode($raw_oids, true);
                if (is_array($d)) { $ms_option_ids = $d;
                }
            }
            if (!empty($raw_guest_labels)) {
                $d = json_decode($raw_guest_labels, true);
                if (is_array($d)) { $ms_guest_labels = array_map('sanitize_text_field', $d);
                }
            }

            // -- PATH A: Multi-service booking (2+ services in pendingServices) -------------
            if (count($ms_staff_ids) >= 2) {
                $has_any = in_array(0, $ms_staff_ids, true);

                // Helper: get service_id for a pending position (from option's service, fallback to $service_id)
                $get_svc_for_pos = function ( $opt_ids ) use ( $wpdb, $service_id ) {
                    if (!empty($opt_ids)) {
                        $first_opt = intval($opt_ids[0]);
                        if ($first_opt) {
                            $row = yatoon_db_get_var($wpdb->prepare(
                                "SELECT service_id FROM {$wpdb->prefix}yatoon_service_options WHERE id = %d LIMIT 1",
                                $first_opt
                            ));
                            if ($row) { return intval($row);
                            }
                        }
                    }
                    return $service_id;
                };

                if (!$has_any) {
                    // CASE A: All named staff - build one multi-segment query per guest.
                    // Same guest services remain sequential; different guests start together.
                    $guest_segs = array(); // guest_label => [segment, ...]
                    $guest_offsets = array();
                    $staff_windows = array();
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    foreach ($ms_staff_ids as $idx => $s_id) {
                        $s_row = yatoon_db_get_row($wpdb->prepare("SELECT square_id FROM $table_stf_na WHERE id = %d", $s_id));
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        if (!$s_row || empty($s_row->square_id)) { continue;
                        }
                        $opts   = isset($ms_option_ids[ $idx ]) ? (array) $ms_option_ids[ $idx ] : array();
                        $svc_id = $get_svc_for_pos($opts);
                        $vars   = $resolve_vars($opts, $svc_id);
                        if (empty($vars)) { continue;
                        }
                        $sq_sid = $s_row->square_id;
                        $guest_label = isset($ms_guest_labels[ $idx ]) && $ms_guest_labels[ $idx ] !== '' ? $ms_guest_labels[ $idx ] : 'Me';
                        if (!isset($guest_offsets[ $guest_label ])) { $guest_offsets[ $guest_label ] = 0;
                        }

                        $dur = 60;
                        if (!empty($opts)) {
                            $d = yatoon_db_get_var($wpdb->prepare(
                                "SELECT duration_minutes FROM {$wpdb->prefix}yatoon_service_options WHERE id = %d LIMIT 1",
                                intval($opts[0])
                            ));
                            if ($d) { $dur = intval($d);
                            }
                        }
                        $offset = intval($guest_offsets[ $guest_label ]);
                        $guest_offsets[ $guest_label ] += $dur;

                        if (!isset($staff_windows[ $sq_sid ])) { $staff_windows[ $sq_sid ] = array();
                        }
                        foreach ($staff_windows[ $sq_sid ] as $w) {
                            if ($offset < $w['end'] && ( $offset + $dur ) > $w['start']) {
                                wp_send_json_error(array('message' => __( 'No availability found in the next 60 days.', 'yatoon-booking-system' )));
                            }
                        }
                        $staff_windows[ $sq_sid ][] = array('start' => $offset, 'end' => $offset + $dur);

                        if (!isset($guest_segs[ $guest_label ])) { $guest_segs[ $guest_label ] = array();
                        }
                        $guest_segs[ $guest_label ][] = array('variation_id' => $vars[0], 'team_member_id' => $sq_sid);
                    }

                    if (!empty($guest_segs)) {
                        // Find the date where ALL guests have availability to begin together.
                        $per_guest_earliest = array();
                        foreach ($guest_segs as $guest_label => $segs) {
                            list($d, $dp) = $find_earliest_multi($segs);
                            $per_guest_earliest[ $guest_label ] = $d;
                        }
                        // All guests must be free on the same day, so use the latest
                        // individual earliest date as the first date worth showing.
                        $latest_date = null;
                        $latest_disp = null;
                        foreach ($per_guest_earliest as $guest_label => $d) {
                            if ($d === null) { $latest_date = null;
break; } // one staff has no avail
                            if ($latest_date === null || $d > $latest_date) {
                                $latest_date = $d;
                                $t = new DateTime($d . ' 00:00:00', $tz);
                                $latest_disp = $t->format('l, F j');
                            }
                        }
                        if ($latest_date) {
                            wp_send_json_success(array('date' => $latest_date, 'display' => $latest_disp));
                        }
                        wp_send_json_error(array('message' => __( 'No availability found in the next 60 days.', 'yatoon-booking-system' )));
                    }
                } else {
                    // CASE B: At least one "Any staff" - collect all any-service variations,
                    // then query each bookable staff member with ALL combined variations.
                    $all_vars_for_any = array();
                    foreach ($ms_staff_ids as $idx => $s_id) {
                        $opts   = isset($ms_option_ids[ $idx ]) ? (array) $ms_option_ids[ $idx ] : array();
                        $svc_id = $get_svc_for_pos($opts);
                        $v_list = $resolve_vars($opts, $svc_id);
                        if (!empty($v_list)) { $all_vars_for_any[] = $v_list[0];
                        }
                    }

                    if (!empty($all_vars_for_any)) {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        $all_candidates = yatoon_db_get_results(
                            "SELECT square_id, name FROM $table_stf_na WHERE is_active=1 AND is_bookable=1 AND square_id != '' ORDER BY sort_order ASC, name ASC"
                        );

                        $earliest_date = null;
                        $earliest_disp = null;

                        foreach ($all_candidates as $cand) {
                            // Build combined multi-segment: all services done by this one staff
                            $segs = array();
                            foreach ($all_vars_for_any as $vid) {
                                $segs[] = array('variation_id' => $vid, 'team_member_id' => $cand->square_id);
                            }
                            list($d, $dp) = $find_earliest_multi($segs);
                            if ($d !== null && ( $earliest_date === null || $d < $earliest_date )) {
                                $earliest_date = $d;
                                $earliest_disp = $dp;
                            }
                        }

                        if ($earliest_date) {
                            wp_send_json_success(array('date' => $earliest_date, 'display' => $earliest_disp));
                        }
                        wp_send_json_error(array('message' => __( 'No availability found in the next 60 days.', 'yatoon-booking-system' )));
                    }
                }
                // fall through to single-service logic if we couldn't resolve variations
            }

            // -- PATH B: Single-service booking ---------------------------------------------
            $staff_square_id = null;
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            if ($staff_id) {
                $s_row = yatoon_db_get_row($wpdb->prepare("SELECT square_id FROM $table_stf_na WHERE id = %d", $staff_id));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if ($s_row) { $staff_square_id = $s_row->square_id;
                }
            }

            // Collect the same variation used by get_available_times(). When a
            // customer selected a specific option, do not fall back to another
            // variation: a shorter/different variation can expose a date that
            // is not actually available for the requested service.
            $sel_opt_ids = array();
            if (!empty($_POST['option_ids'])) {
                $raw = json_decode(stripslashes($_POST['option_ids']), true);
                if (is_array($raw)) { $sel_opt_ids = array_map('intval', $raw);
                }
            }

            $all_variation_ids = array();
            if (!empty($sel_opt_ids)) {
                $ph   = implode(',', array_fill(0, count($sel_opt_ids), '%d'));
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                $rows = yatoon_db_get_results($wpdb->prepare("SELECT square_id FROM $table_opts_na WHERE id IN ($ph) AND square_id != ''", ...$sel_opt_ids));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                foreach ($rows as $r) { $all_variation_ids[] = $r->square_id;
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                }
            }
            // With no selected option, mirror get_available_times() and use
            // only the service's default/first variation.
            if (empty($sel_opt_ids)) {
                $rows = yatoon_db_get_results($wpdb->prepare("SELECT square_id FROM $table_opts_na WHERE service_id = %d AND square_id != '' ORDER BY id ASC LIMIT 1", $service_id));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                foreach ($rows as $r) {
                    $all_variation_ids[] = $r->square_id;
                }
            }

            if (empty($all_variation_ids)) {
                wp_send_json_error(array('message' => __( 'No availability found. Please call us to book.', 'yatoon-booking-system' )));
            }

            list($earliest_date, $earliest_disp) = $find_earliest_single($all_variation_ids, $staff_square_id);

            if (!$earliest_date) {
                wp_send_json_error(array('message' => __( 'No availability found in the next 60 days.', 'yatoon-booking-system' )));
            }

            wp_send_json_success(array('date' => $earliest_date, 'display' => $earliest_disp));
        }

        // -- VAGARO MODE: try day-by-day (Vagaro API doesn't support multi-day range) --
        if ($platform === 'vagaro') {
            if (!class_exists('YATOON_Vagaro_API')) {
                require_once SBS_PLUGIN_DIR . 'includes/class-yatoon-vagaro-api.php';
            }
            $vagaro = new YATOON_Vagaro_API();
            $svc    = yatoon_db_get_row($wpdb->prepare(
                "SELECT square_id FROM {$wpdb->prefix}yatoon_services WHERE id = %d", $service_id
            ));
            $vagaro_service_id  = $svc ? $svc->square_id : null;
            $vagaro_employee_id = null;
            if ($staff_id) {
                $stf = yatoon_db_get_row($wpdb->prepare(
                    "SELECT square_id FROM {$wpdb->prefix}yatoon_staff WHERE id = %d", $staff_id
                ));
                if ($stf) { $vagaro_employee_id = $stf->square_id;
                }
            }

            if (!$vagaro_service_id) {
                wp_send_json_error(array('message' => __( 'No availability found. Please call us to book.', 'yatoon-booking-system' )));
            }

            $cursor   = clone $search_from;
            $max_days = 60;
            for ($i = 0; $i < $max_days; $i++) {
                $check_date = $cursor->format('Y-m-d');
                $resp = $vagaro->get_availability($vagaro_service_id, $vagaro_employee_id, $check_date);
                if (!is_wp_error($resp)) {
                    $slots_raw = $resp['slots'] ?? $resp['availabilities'] ?? $resp['times'] ?? array();
                    if (!empty($slots_raw)) {
                        wp_send_json_success(array(
                            'date'    => $check_date,
                            'display' => $cursor->format('l, F j'),
                        ));
                    }
                }
                $cursor->modify('+1 day');
            }
            wp_send_json_error(array('message' => __( 'No availability found in the next 60 days.', 'yatoon-booking-system' )));
        }

        // -- LOCAL MODE: fast - just check business hours + existing bookings --
        $cursor   = clone $search_from;
        $max_days = 60;
        for ($i = 0; $i < $max_days; $i++) {
            $check_date = $cursor->format('Y-m-d');
            $day_hours  = YATOON_Business_Hours::get_day_hours( $check_date, $tz );
            if ($day_hours) {
                $slots = YATOON_Business_Hours::generate_slots( $check_date, $service_id, $staff_id, null, $requested_location_id );
                if (!empty($slots)) {
                    wp_send_json_success(array(
                        'date'    => $check_date,
                        'display' => $cursor->format('l, F j'),
                    ));
                }
            }
            $cursor->modify('+1 day');
        }
        wp_send_json_error(array('message' => __( 'No availability found in the next 60 days.', 'yatoon-booking-system' )));
    }

    /**
     * Recheck the complete Square appointment immediately before creation.
     * This validates the exact requested start and every assigned segment as
     * one continuous appointment, reducing stale-slot and concurrent-write risk.
     */
    private function square_segments_available_at( $segments, $requested_start_at ) {
        if ( empty( $segments ) || empty( $requested_start_at ) ) {
            return false;
        }

        try {
            $start = new DateTimeImmutable( $requested_start_at );
        } catch ( Exception $e ) {
            return false;
        }

        $availability_segments = array();
        $total_duration = 0;
        foreach ( $segments as $segment ) {
            $variation_id = $segment['variation_id'] ?? ( $segment['service_variation_id'] ?? '' );
            $team_member_id = $segment['team_member_id'] ?? '';
            if ( empty( $variation_id ) || empty( $team_member_id ) ) {
                return false;
            }
            $availability_segments[] = array(
                'variation_id'  => $variation_id,
                'team_member_id' => $team_member_id,
            );
            $total_duration += max( 1, intval( $segment['duration_minutes'] ?? 1 ) );
        }

        $window_start = $start->setTimezone( new DateTimeZone( 'UTC' ) );
        $window_end = $start->modify( '+' . ( $total_duration + 61 ) . ' minutes' )->setTimezone( new DateTimeZone( 'UTC' ) );
        $start_iso = $window_start->format( 'Y-m-d\TH:i:s\Z' );
        $end_iso = $window_end->format( 'Y-m-d\TH:i:s\Z' );

        if ( count( $availability_segments ) > 1 ) {
            $response = $this->square_api->search_availability_multi_segment( $availability_segments, $start_iso, $end_iso );
        } else {
            $only = $availability_segments[0];
            $response = $this->square_api->search_availability( $only['variation_id'], $start_iso, $end_iso, $only['team_member_id'] );
        }

        if ( is_wp_error( $response ) || empty( $response['availabilities'] ) ) {
            return false;
        }

        foreach ( $response['availabilities'] as $availability ) {
            if ( yatoon_square_availability_matches_requested_start( $availability['start_at'] ?? '', $start->getTimestamp() ) ) {
                $offered = $availability['appointment_segments'] ?? array();
                if ( count( $offered ) !== count( $segments ) ) { continue; }
                $matches = true;
                foreach ( array_values( $segments ) as $index => $requested ) {
                    $actual = $offered[ $index ];
                    if ( (string) ( $requested['variation_id'] ?? $requested['service_variation_id'] ?? '' ) !== (string) ( $actual['service_variation_id'] ?? '' )
                        || (string) ( $requested['team_member_id'] ?? '' ) !== (string) ( $actual['team_member_id'] ?? '' )
                        || (int) ( $requested['duration_minutes'] ?? 0 ) <= 0 ) {
                        /*
                         * SearchAvailability always reports Square's catalog
                         * duration. Employee overrides cannot be expressed in
                         * that request, so start, variation and employee are the
                         * trusted preflight match. create_booking() receives the
                         * real override and rejects an actual conflict atomically.
                         */
                        $matches = false;
                        break;
                    }
                }
                if ( $matches ) { return true; }
            }
        }

        return false;
    }

    /**
     * Whether overlapping/adjacent Square catalog openings cover a longer
     * employee-specific appointment without a gap.
     *
     * @param array<int,array{0:int,1:int}> $coverage Unix timestamp windows.
     * @param int $required_start
     * @param int $required_end
     */
    private static function square_windows_cover_interval( $coverage, $required_start, $required_end ) {
        if ( empty( $coverage ) || $required_end <= $required_start ) { return false; }
        usort( $coverage, function ( $left, $right ) { return $left[0] <=> $right[0]; } );
        $covered_until = $required_start;
        foreach ( $coverage as $window ) {
            if ( ! isset( $window[0], $window[1] ) || $window[1] <= $covered_until ) { continue; }
            if ( $window[0] > $covered_until ) { break; }
            $covered_until = max( $covered_until, $window[1] );
            if ( $covered_until >= $required_end ) { return true; }
        }
        return false;
    }

    /**
     * 4.6.2: how many slots are still open on each day of a range.
     *
     * Why this exists: the calendar could only ask for one day at a time, so
     * the week/month density bars were always empty and a customer had to click
     * every single day to find out which ones had space.
     *
     * Reuses YATOON_Business_Hours::generate_slots() - the same primitive
     * get_available_times() calls for the local platform - rather than
     * reimplementing the scheduling rules, so business hours, breaks, staff
     * eligibility, staff time-off, existing bookings and the lead-time cutoff
     * all stay in one place. yatoon_get_next_openings_handler() already scans
     * forward across days the same way.
     *
     * Response: { density: { 'YYYY-MM-DD': <int open slots>, ... } }
     */
    public function get_availability_density() {
        check_ajax_referer('yatoon_frontend_nonce', 'nonce');

        // Cheap to request, expensive to answer: a 31-day scan touches business
        // hours and bookings for every day, so it is rate limited like the
        // other public read endpoints.
        $this->enforce_public_rate_limit('availability_density', 30, 10);

        $start_date  = isset($_POST['start_date']) ? sanitize_text_field( wp_unslash( $_POST['start_date'] ) ) : '';
        $end_date    = isset($_POST['end_date'])   ? sanitize_text_field( wp_unslash( $_POST['end_date'] ) )   : '';
        $staff_id    = isset($_POST['staff_id'])    ? absint($_POST['staff_id'])    : 0;
        $location_id = isset($_POST['location_id']) ? absint($_POST['location_id']) : 0;

        if ( ! $this->is_ymd_date( $start_date ) || ! $this->is_ymd_date( $end_date ) ) {
            wp_send_json_error(array('message' => __( 'Please provide a valid date range.', 'yatoon-booking-system' )));
        }

        // service_ids accepts an array or a comma-separated string.
        $service_ids_raw = isset($_POST['service_ids']) ? wp_unslash( $_POST['service_ids'] ) : array();
        if ( ! is_array( $service_ids_raw ) ) {
            $service_ids_raw = explode( ',', (string) $service_ids_raw );
        }
        // Drop anything that is not a scalar before absint() sees it - a nested
        // array in the request must not reach intval().
        $service_ids_raw = array_filter( $service_ids_raw, 'is_scalar' );
        $service_ids = array_values( array_unique( array_filter( array_map( 'absint', $service_ids_raw ) ) ) );
        // Bounded so one request cannot fan out into an unbounded number of
        // per-service scans.
        $service_ids = array_slice( $service_ids, 0, 5 );

        if ( empty( $service_ids ) ) {
            wp_send_json_error(array('message' => __( 'Please select a service first.', 'yatoon-booking-system' )));
        }

        $timezone = yatoon_timezone_string( $location_id ?: null );
        try {
            $tz = new DateTimeZone( $timezone );
        } catch ( Exception $e ) {
            $tz = new DateTimeZone( 'UTC' );
        }

        try {
            $start = new DateTime( $start_date . ' 00:00:00', $tz );
            $end   = new DateTime( $end_date . ' 00:00:00', $tz );
        } catch ( Exception $e ) {
            wp_send_json_error(array('message' => __( 'Please provide a valid date range.', 'yatoon-booking-system' )));
        }

        if ( $end < $start ) {
            $end = clone $start;
        }

        // Hard span cap. Truncating rather than erroring keeps a mis-sized
        // month view working, and stops a crafted request from asking for a
        // ten-year scan.
        $max_days  = 31;
        $span_days = (int) $start->diff( $end )->days + 1;
        if ( $span_days > $max_days ) {
            $span_days = $max_days;
            $end       = clone $start;
            $end->modify( '+' . ( $max_days - 1 ) . ' days' );
        }

        $cache_key = 'yatoon_density_' . md5( wp_json_encode( array(
            $start->format('Y-m-d'),
            $end->format('Y-m-d'),
            $staff_id,
            $location_id,
            $service_ids,
            $timezone,
            YATOON_VERSION,
            // Bumped on every booking create / cancel / reschedule, so a fresh
            // booking does not leave a stale density bar behind.
            yatoon_availability_cache_version(),
        ) ) );

        $cached = get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            wp_send_json_success( array( 'density' => $cached, 'cached' => true ) );
        }

        $density = array();
        $cursor  = clone $start;
        for ( $i = 0; $i < $span_days; $i++ ) {
            $density[ $cursor->format('Y-m-d') ] = 0;
            $cursor->modify('+1 day');
        }

        // Square and Vagaro own their own availability; deriving it from local
        // business hours would show numbers the booking step then contradicts.
        // yatoon_get_next_openings_handler() makes the same call.
        $platform = get_option('yatoon_active_platform', 'local');
        if ( 'local' !== $platform || ! class_exists('YATOON_Business_Hours') ) {
            // Do not return placeholder zeroes. Older frontends interpret every
            // zero as "fully booked", even though Square/Vagaro availability
            // has not been queried at all. An empty result means "unknown" and
            // keeps every date selectable for its authoritative live lookup.
            wp_send_json_success( array( 'density' => array(), 'supported' => false ) );
        }

        // Same global closed-date list get_available_times() honours.
        $closed_list = array_filter( array_map( 'trim', explode( "\n", (string) get_option('yatoon_closed_dates', '') ) ) );

        foreach ( array_keys( $density ) as $day ) {
            if ( in_array( $day, $closed_list, true ) ) {
                continue; // stays 0
            }

            // For a multi-service cart every requested service has to fit, so
            // the day's open times are the intersection across services. With
            // the usual single service this is simply the slot count.
            $day_times = null;
            foreach ( $service_ids as $service_id ) {
                if ( $staff_id > 0 && class_exists( 'YATOON_Staff_Locations' )
                    && ! YATOON_Staff_Locations::is_assigned( $staff_id, $service_id, $location_id ) ) {
                    $day_times = array();
                    break;
                }

                $slots = YATOON_Business_Hours::generate_slots( $day, $service_id, $staff_id, null, $location_id );
                $times = array();
                foreach ( (array) $slots as $slot ) {
                    if ( isset( $slot['time'] ) ) {
                        $times[] = $slot['time'];
                    }
                }

                $day_times = ( null === $day_times ) ? $times : array_intersect( $day_times, $times );
                if ( empty( $day_times ) ) {
                    break;
                }
            }

            $density[ $day ] = is_array( $day_times ) ? count( $day_times ) : 0;
        }

        set_transient( $cache_key, $density, 3 * MINUTE_IN_SECONDS );
        wp_send_json_success( array( 'density' => $density ) );
    }

    /**
     * 4.6.2: strict Y-m-d validation for public date input.
     *
     * strtotime() accepts things like "now" and "+1 year", which is not what a
     * calendar should be allowed to send.
     *
     * @param string $value Candidate date.
     * @return bool
     */
    private function is_ymd_date( $value ) {
        $value = (string) $value;
        if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) ) {
            return false;
        }
        $parts = explode( '-', $value );
        return checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] );
    }
}
