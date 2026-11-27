<?php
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
            SELECT DISTINCT s.id, s.gender, s.name, s.bio, s.image_url, s.square_id, s.is_active, s.is_bookable, s.sort_order, ss.duration_minutes AS staff_duration_override, ss.price_override, ss.option_duration_overrides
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
                SELECT id, gender, name, bio, image_url, square_id, is_active, is_bookable FROM $table_staff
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
                        'staff'   => array(),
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

        $staff = YATOON_Gender_Preference::filter_staff( (array) $staff, YATOON_Gender_Preference::request() );

        // Only add "Any staff" option when there are 2+ staff members
        if (count($staff) >= 2) {
            $longest_duration = 0;
            foreach ( $staff as $duration_member ) {
                $longest_duration = max( $longest_duration, YATOON_Business_Hours::get_staff_service_duration( $service_id, $duration_member->id ) );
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
        $real_ids = array_values( array_filter( array_map( static function ( $member ) { return absint( $member->id ); }, $staff ) ) );
        $ratings = array();
        $booking_counts = array();
        if ( $real_ids ) {
            $ph = implode( ',', array_fill( 0, count( $real_ids ), '%d' ) );
            foreach ( (array) yatoon_db_get_results( $wpdb->prepare( "SELECT b.staff_id,AVG(r.rating) AS avg_rating,COUNT(*) AS review_count FROM $reviews_table r JOIN $bookings_table b ON b.id=r.booking_id WHERE b.staff_id IN ({$ph}) AND r.status='approved' GROUP BY b.staff_id", ...$real_ids ) ) as $rating ) { $ratings[ absint( $rating->staff_id ) ] = $rating; }
            foreach ( (array) yatoon_db_get_results( $wpdb->prepare( "SELECT staff_id,COUNT(*) AS booking_count FROM $bookings_table WHERE staff_id IN ({$ph}) AND status NOT IN ('cancelled','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','DECLINED','no_show') GROUP BY staff_id", ...$real_ids ) ) as $count ) { $booking_counts[ absint( $count->staff_id ) ] = absint( $count->booking_count ); }
        }
        foreach ($staff as $member) {
            if (empty($member->id) || intval($member->id) === 0) { continue;
            }
            $member->default_duration_minutes = max( 1, intval( $service->duration_minutes ?: 60 ) );
            $member->duration_minutes = YATOON_Business_Hours::get_staff_service_duration( $service_id, $member->id );
            $decoded_option_durations = json_decode( (string) ( $member->option_duration_overrides ?? '' ), true );
            $member->option_durations = is_array( $decoded_option_durations ) ? $decoded_option_durations : array();
            $effective_price = YATOON_Business_Hours::get_staff_service_price( $service_id, $member->id, $service->price ?? 0, $requested_location_id );
            $member->price_override = abs( $effective_price - (float) ( $service->price ?? 0 ) ) > 0.0001 ? $effective_price : null;
            $member->avg_rating = floatval( $ratings[ $member->id ]->avg_rating ?? 0 );
            $member->review_count = absint( $ratings[ $member->id ]->review_count ?? 0 );
            $member->booking_count = $booking_counts[ $member->id ] ?? 0;
        }

        wp_send_json_success(array('staff' => array_values( array_map( 'yatoon_public_staff_record', $staff ) )));
    }

    /**
     * Get available time slots.
     *
     * The work is split by platform and by step; each step is a private
     * availability_* method below. They all share one context array built by
     * availability_parse_request(). Every step either answers the request
     * (wp_send_json_* ends it) or hands the context to the next step.
     *
     * 4.7.1 note: a step that touches $wpdb must declare `global $wpdb;` itself.
     * When this was one function, a missing declaration in one branch turned the
     * "no times for any staff member" lookup into a fatal error on PHP 8.
     */
    public function get_available_times() {
        check_ajax_referer('yatoon_frontend_nonce', 'nonce');
        if ( function_exists( 'yatoon_public_rate_limit' ) ) {
            yatoon_public_rate_limit( 'available_times', 60, 1 );
        }

        $ctx = $this->availability_parse_request();
        if ( null === $ctx ) {
            return;
        }

        $platform = $ctx['platform'];
        if ( 'vagaro' === $platform ) {
            $this->availability_respond_vagaro( $ctx );
        }
        if ( 'local' === $platform ) {
            $this->availability_respond_local( $ctx );
        }

        $this->availability_respond_square( $ctx );
    }

    /**
     * Square: multi-service search when several employees are selected, otherwise the single-service search.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     */
    private function availability_respond_square( array $ctx ) {
        // -- SQUARE MODE - local business hours are NOT consulted --------
        // Square's availability search (team member schedules) decides which
        // days have times. Location business hours only word the "no times"
        // message; they never skip the search, so a day with staff shifts
        // stays bookable even if the location hours do not list it.

        // ------------------------------------------------------------
        // MULTI-STAFF INTERSECTION MODE (including Any Staff expansion)
        //
        // A) All staff are named -> find times ALL are free simultaneously.
        // B) Some staff = "Any staff" (id=0) -> expand to all eligible staff and
        //    find an assignment where every service can be covered in order.
        //    Square handles sequential booking natively, but "Any staff" must be
        //    resolved to a real employee with enough time, not just whoever
        //    Square returns for "null".
        // When neither path can answer, the request falls through to the
        // single-service query below.
        // ------------------------------------------------------------
        if ( ! empty( $ctx['all_staff_ids'] ) && count( $ctx['all_staff_ids'] ) > 1 ) {
            $ctx = $this->availability_square_multi_prepare( $ctx );
            if ( ! $ctx['has_any_staff'] ) {
                $ctx = $this->availability_square_multi_named( $ctx );
            } else {
                $ctx = $this->availability_square_multi_mixed_positions( $ctx );
                $ctx = $this->availability_square_multi_mixed_search( $ctx );
                $ctx = $this->availability_square_multi_mixed_confirm( $ctx );
            }
        }

        // -- Real-time Square API availability query for one service -----
        $ctx = $this->availability_square_resolve_service( $ctx );
        $ctx = $this->availability_square_resolve_staff( $ctx );
        $ctx = $this->availability_square_collect_slots( $ctx );
        $ctx = $this->availability_square_build_times( $ctx );
        $ctx = $this->availability_square_filter_full_duration( $ctx );
        $ctx = $this->availability_square_apply_walkin_holds( $ctx );
        $this->availability_square_respond( $ctx );
    }
    /**
     * Read and validate the request, then build the shared context used by every platform path.
     *
     * @return array|null Shared context, or null when the request was already answered.
     */
    private function availability_parse_request() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- get_available_times() verifies the nonce before calling this method.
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
                return null;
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
        $gender_preference = YATOON_Gender_Preference::request();
        $all_gender_preferences = YATOON_Gender_Preference::request_list( max( 1, count( $all_staff_ids ) ) );
        foreach ( $all_staff_ids ?: array( $staff_id ) as $gi => $gender_staff_id ) {
            if ( $gender_staff_id > 0 && ! YATOON_Gender_Preference::matches( $gender_staff_id, $all_gender_preferences[ $gi ] ) ) {
                wp_send_json_error( array( 'message' => YATOON_Gender_Preference::message(), 'no_availability' => true ) );
            }
        }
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

        // Raw request values that later steps need are read here, once, after the nonce check above.
        $cart_visits_raw = ! empty( $_POST['cart_visits'] ) ? wp_unslash( $_POST['cart_visits'] ) : '';
        $option_ids_raw  = ! empty( $_POST['option_ids'] ) ? stripslashes( $_POST['option_ids'] ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        return array(
            'platform' => $platform,
            'date' => $date,
            'timezone' => $timezone,
            'requested_location_id' => $requested_location_id,
            'cart_busy_windows' => $cart_busy_windows,
            'all_staff_ids' => $all_staff_ids,
            'all_option_ids_arr' => $all_option_ids_arr,
            'all_service_ids_arr' => $all_service_ids_arr,
            'service_id' => $service_id,
            'all_guest_labels_arr' => $all_guest_labels_arr,
            'all_durations_arr' => $all_durations_arr,
            'external_closed_day_message' => $external_closed_day_message,
            'apply_cutoff' => $apply_cutoff,
            'total_duration_hint' => $total_duration_hint,
            'all_gender_preferences' => $all_gender_preferences,
            'addon_duration' => $addon_duration,
            'staff_id' => $staff_id,
            'gender_preference' => $gender_preference,
            'selected_option_ids' => $selected_option_ids,
            'addon_option_ids' => $addon_option_ids,
            'is_staff_cart_busy' => $is_staff_cart_busy,
            'cart_visits_raw' => $cart_visits_raw,
            'option_ids_raw' => $option_ids_raw,
        );
    }

    /**
     * Vagaro: look the service/employee up and return normalised times. Always ends the request.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     */
    private function availability_respond_vagaro( array $ctx ) {
        global $wpdb;
        if ( ! method_exists( 'YATOON_Vagaro_API', 'calendar_day' ) ) {
            wp_send_json_error( array( 'message' => __( 'Vagaro availability is unavailable. Please contact the salon.', 'yatoon-booking-system' ) ) );
        }
        $service_id = $ctx['service_id'];
        $location_id = $ctx['requested_location_id'];
        $external = yatoon_db_get_var( $wpdb->prepare( "SELECT square_id FROM {$wpdb->prefix}yatoon_services WHERE id=%d", $service_id ) );
        $staff = YATOON_Vagaro_API::candidate_staff( $service_id, $ctx['staff_id'], $ctx['gender_preference'], $location_id );
        $times = $external ? ( new YATOON_Vagaro_API() )->calendar_day( $external, $service_id, $staff, $ctx['date'], $location_id ) : array();
        if ( is_wp_error( $times ) ) {
            wp_send_json_error( array( 'message' => __( 'Vagaro availability could not be verified. Please try again shortly.', 'yatoon-booking-system' ), 'error_code' => 'vagaro_availability_unverified' ) );
        }
        if ( ! $times ) {
            $closed = $ctx['external_closed_day_message'];
            wp_send_json_error( array(
                'message' => $closed() ?: __( 'No available times on this date.', 'yatoon-booking-system' ),
                'no_availability' => true,
            ) );
        }
        wp_send_json_success( array(
            'times' => $times,
            'count' => count( $times ),
            'mode' => 'vagaro',
            'timezone' => yatoon_timezone_string( $location_id ?: null, 'vagaro' ),
        ) );
    }

    /**
     * Local scheduling: plan each candidate start with YATOON_Business_Hours. Always ends the request.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     */
    private function availability_respond_local( array $ctx ) {
        $all_service_ids_arr = $ctx['all_service_ids_arr'];
        $all_staff_ids = $ctx['all_staff_ids'];
        $all_option_ids_arr = $ctx['all_option_ids_arr'];
        $all_gender_preferences = $ctx['all_gender_preferences'];
        $all_guest_labels_arr = $ctx['all_guest_labels_arr'];
        $service_id = $ctx['service_id'];
        $staff_id = $ctx['staff_id'];
        $gender_preference = $ctx['gender_preference'];
        $selected_option_ids = $ctx['selected_option_ids'];
        $addon_option_ids = $ctx['addon_option_ids'];
        $date = $ctx['date'];
        $requested_location_id = $ctx['requested_location_id'];
        $cart_busy_windows = $ctx['cart_busy_windows'];
        $cart_visits_raw = $ctx['cart_visits_raw'];

        $active_rows = array();
        if ( count( $all_service_ids_arr ) > 1 ) {
            if ( count( $all_service_ids_arr ) !== count( $all_staff_ids ) || count( $all_service_ids_arr ) > 20 ) {
                wp_send_json_error( array( 'message' => __( 'Please review your selected services.', 'yatoon-booking-system' ) ) );
            }
            foreach ( $all_service_ids_arr as $idx => $sid ) {
                $opts = $all_option_ids_arr[ $idx ] ?? array();
                if ( is_string( $opts ) ) { $opts = json_decode( $opts, true ); }
                $active_rows[] = array( 'service_id' => absint( $sid ), 'staff_id' => absint( $all_staff_ids[ $idx ] ), 'gender_preference' => $all_gender_preferences[ $idx ], 'option_ids' => (array) $opts, 'guest_label' => 'active:' . ( $all_guest_labels_arr[ $idx ] ?? 'Me' ) );
            }
        } else {
            $active_rows[] = array( 'service_id' => $service_id, 'staff_id' => $staff_id, 'gender_preference' => $gender_preference, 'option_ids' => array_values( array_unique( array_merge( $selected_option_ids, $addon_option_ids ) ) ), 'guest_label' => 'active:Me' );
        }
        $first = $active_rows[0];
        $catalog = YATOON_Business_Hours::service_catalog_duration( $first['service_id'], $first['option_ids'] );
        if ( false === $catalog ) { wp_send_json_error( array( 'message' => __( 'Please review your service options.', 'yatoon-booking-system' ) ) ); }
        $candidates = YATOON_Business_Hours::generate_slots( $date, $first['service_id'], $first['staff_id'], $catalog, $requested_location_id, $first['option_ids'], $first['gender_preference'] );
        $cart_rows = array();
        $cart_indexes = array();
        $posted_cart = ! empty( $cart_visits_raw ) ? json_decode( $cart_visits_raw, true ) : array();
        if ( ! is_array( $posted_cart ) || count( $posted_cart ) > 20 ) { wp_send_json_error( array( 'message' => __( 'Please review your appointment cart.', 'yatoon-booking-system' ) ) ); }
        foreach ( $posted_cart as $ci => $visit ) {
            if ( ! is_array( $visit ) || empty( $visit['start_at'] ) || ! is_array( $visit['services'] ?? null ) ) { continue; }
            foreach ( $visit['services'] as $si => $row ) {
                if ( ! is_array( $row ) ) { continue; }
                $cart_indexes[ count( $cart_rows ) ] = array( $ci, $si );
                $cart_rows[] = array( 'service_id' => absint( $row['service_id'] ?? 0 ), 'staff_id' => absint( $row['staff_id'] ?? 0 ), 'gender_preference' => YATOON_Gender_Preference::row( $row ), 'option_ids' => (array) ( $row['option_ids'] ?? array() ), 'guest_label' => 'cart:' . $ci . ':' . sanitize_text_field( $row['guest_label'] ?? 'Me' ), 'start_at' => sanitize_text_field( $visit['start_at'] ) );
            }
        }
        $times = array();
        $diagnostics = array();
        foreach ( $candidates as $slot ) {
            $rows = array_merge( $cart_rows, $active_rows );
            // Whole-cart planning supersedes legacy busy windows (which cannot
            // represent an unresolved Any-employee appointment).
            $plan = YATOON_Business_Hours::plan_local_visit( $slot['start_at'], $rows, $requested_location_id, $cart_rows ? array() : $cart_busy_windows, $diagnostics );
            if ( false === $plan ) { continue; }
            $slot['local_staff_map'] = array();
            $slot['planned_services'] = array();
            $slot['cart_local_staff_maps'] = array();
            foreach ( $plan as $idx => $segment ) {
                if ( $idx < count( $cart_rows ) ) {
                    list( $ci, $si ) = $cart_indexes[ $idx ];
                    $slot['cart_local_staff_maps'][ $ci ][ $si ] = $segment['staff_id'];
                } else {
                    $si = $idx - count( $cart_rows );
                    $slot['local_staff_map'][ $si ] = $segment['staff_id'];
                    $slot['planned_services'][ $si ] = array( 'staff_id' => $segment['staff_id'], 'duration' => $segment['duration'], 'offset' => $segment['offset'] );
                }
            }
            $times[] = $slot;
        }
        if ( ! $times ) {
            if ( ! $candidates ) { $diagnostics['first_service_no_slots'] = 1; }
            if ( class_exists( 'YATOON_Insights' ) ) {
                $diagnostic_key = 'yatoon_av_empty_' . md5( $date . '|' . $requested_location_id . '|' . wp_json_encode( $active_rows ) );
                if ( ! get_transient( $diagnostic_key ) ) {
                    YATOON_Insights::audit( 'availability_empty', 'No complete visit was available; see scheduling reasons.', 'service', $service_id, array( 'date' => $date, 'location_id' => $requested_location_id, 'reasons' => $diagnostics ) );
                    set_transient( $diagnostic_key, 1, 5 * MINUTE_IN_SECONDS );
                }
            }
            wp_send_json_error( array( 'message' => __( 'No available times for the complete appointment. Try another date or employee, or join the waitlist.', 'yatoon-booking-system' ), 'no_availability' => true ) );
        }
        wp_send_json_success( array( 'times' => $times, 'count' => count( $times ), 'mode' => 'local' ) );
    }

    /**
     * Square multi-service: shared lookups and cart-busy windows for the named and mixed paths.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     * @return array The context, including anything later stages need.
     */
    private function availability_square_multi_prepare( array $ctx ) {
        $requested_location_id = $ctx['requested_location_id'];
        $date = $ctx['date'];
        $cart_busy_windows = $ctx['cart_busy_windows'];
        $all_staff_ids = $ctx['all_staff_ids'];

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

        // 4.9.1: staff already used by appointments waiting in the customer's cart are busy for this
        // search too (the one-service path already did this; group and multi-service searches did not,
        // so a time could be offered that no free professional could actually take).
        $cart_busy_by_local = array(); // local staff id => [[startMinute, endMinute], ...] on $date
        $cart_busy_by_sq    = array(); // Square team member id => same
        if (!empty($cart_busy_windows)) {
            $day_midnight = ( new DateTime($date . ' 00:00:00', $tz_obj_ms) )->getTimestamp();
            foreach ($cart_busy_windows as $busy_local_id => $busy_list) {
                foreach ($busy_list as $iv) {
                    $cart_busy_by_local[ $busy_local_id ][] = array(
                        intdiv($iv['startTs'] - $day_midnight, 60),
                        intdiv($iv['endTs'] - $day_midnight + 59, 60),
                    );
                }
            }
            foreach ((array) yatoon_db_get_results("SELECT id, square_id FROM $table_staff_ms WHERE square_id <> ''") as $busy_row) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if (isset($cart_busy_by_local[ (int) $busy_row->id ])) {
                    $cart_busy_by_sq[ (string) $busy_row->square_id ] = $cart_busy_by_local[ (int) $busy_row->id ];
                }
            }
        }

        // -- Check if any staff_id = 0 (Any staff) in the list -------------
        $has_any_staff = in_array(0, $all_staff_ids, true);
        return array_merge(
            $ctx,
            array(
                'table_staff_ms' => $table_staff_ms,
                'get_variations' => $get_variations,
                'get_position_duration' => $get_position_duration,
                'date_start_ms' => $date_start_ms,
                'date_end_ms' => $date_end_ms,
                'tz_obj_ms' => $tz_obj_ms,
                'cart_busy_by_local' => $cart_busy_by_local,
                'get_eligible_staff' => $get_eligible_staff,
                'cart_busy_by_sq' => $cart_busy_by_sq,
                'has_any_staff' => $has_any_staff,
            )
        );
    }

    /**
     * Square multi-service, every employee named: intersect each employee's Square times.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     * @return array The context, including anything later stages need.
     */
    private function availability_square_multi_named( array $ctx ) {
        global $wpdb;
        $all_staff_ids = $ctx['all_staff_ids'];
        $table_staff_ms = $ctx['table_staff_ms'];
        $all_option_ids_arr = $ctx['all_option_ids_arr'];
        $all_service_ids_arr = $ctx['all_service_ids_arr'];
        $service_id = $ctx['service_id'];
        $get_variations = $ctx['get_variations'];
        $all_guest_labels_arr = $ctx['all_guest_labels_arr'];
        $all_durations_arr = $ctx['all_durations_arr'];
        $get_position_duration = $ctx['get_position_duration'];
        $date_start_ms = $ctx['date_start_ms'];
        $date_end_ms = $ctx['date_end_ms'];
        $tz_obj_ms = $ctx['tz_obj_ms'];
        $cart_busy_by_local = $ctx['cart_busy_by_local'];
        $external_closed_day_message = $ctx['external_closed_day_message'];
        $apply_cutoff = $ctx['apply_cutoff'];
        $total_duration_hint = $ctx['total_duration_hint'];
        $date = $ctx['date'];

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

            if ($cart_busy_by_local) {
                foreach ($intersection as $key => $unused_start) {
                    $key_parts = explode(':', $key);
                    $slot_min_of_day = intval($key_parts[0]) * 60 + intval($key_parts[1] ?? 0);
                    foreach ($staff_windows as $win_staff_id => $win_list) {
                        foreach (isset($cart_busy_by_local[ $win_staff_id ]) ? $cart_busy_by_local[ $win_staff_id ] : array() as $cw) {
                            foreach ($win_list as $w) {
                                if ($slot_min_of_day + $w['start'] < $cw[1] && $slot_min_of_day + $w['end'] > $cw[0]) {
                                    unset($intersection[ $key ]);
                                    continue 4;
                                }
                            }
                        }
                    }
                }
            }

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
                $final_times[] = array('time' => $key, 'display' => $t->format(( class_exists( 'YATOON_Customer_Language' ) ? YATOON_Customer_Language::slot_time_format() : 'g:i A' )), 'start_at' => $start_at);
            }
            $final_times = $apply_cutoff($final_times, $total_duration_hint, $date);
            if (empty($final_times)) {
                wp_send_json_error(array('message' => __('No available times - all remaining slots would end after our closing time.', 'yatoon-booking-system'), 'no_availability' => true));
            }
            wp_send_json_success(array('times' => $final_times, 'count' => count($final_times), 'mode' => 'square_multi_staff'));
        }
        // fall through to single-staff query if no staff_segments

        return $ctx;
    }

    /**
     * Square multi-service with "Any staff": read the cache, then list each position (named or any) with its variations and start offset.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     * @return array The context, including anything later stages need.
     */
    private function availability_square_multi_mixed_positions( array $ctx ) {
        global $wpdb;
        $date = $ctx['date'];
        $requested_location_id = $ctx['requested_location_id'];
        $service_id = $ctx['service_id'];
        $all_staff_ids = $ctx['all_staff_ids'];
        $all_option_ids_arr = $ctx['all_option_ids_arr'];
        $all_service_ids_arr = $ctx['all_service_ids_arr'];
        $all_guest_labels_arr = $ctx['all_guest_labels_arr'];
        $all_durations_arr = $ctx['all_durations_arr'];
        $total_duration_hint = $ctx['total_duration_hint'];
        $cart_busy_by_local = $ctx['cart_busy_by_local'];
        $get_variations = $ctx['get_variations'];
        $get_position_duration = $ctx['get_position_duration'];
        $get_eligible_staff = $ctx['get_eligible_staff'];
        $all_gender_preferences = $ctx['all_gender_preferences'];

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
        // 4.9.0: the calendar pre-checks every visible day in the background with the same
        // request; keep each answer for 90 seconds so tapping that day shows times at once.
        // A new booking bumps yatoon_avail_gen, so its time disappears immediately.
        $b_cache_key = 'yatoon_avb_' . md5(wp_json_encode(array(
            $date, $requested_location_id, $service_id, $all_staff_ids, $all_option_ids_arr, $all_service_ids_arr,
            $all_guest_labels_arr, $all_durations_arr, $total_duration_hint,
            (string) get_option('yatoon_square_location_id', ''), intval(get_option('yatoon_avail_gen', 0)), $cart_busy_by_local,
        )));
        $b_cached = get_transient($b_cache_key);
        if (is_array($b_cached) && isset($b_cached['success'], $b_cached['data'])) {
            if ($b_cached['success']) {
                wp_send_json_success($b_cached['data']);
            }
            wp_send_json_error($b_cached['data']);
        }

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
                $candidates = YATOON_Gender_Preference::filter_staff( (array) $get_eligible_staff($svc_for_any), $all_gender_preferences[ $s_idx ] );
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

        return array_merge(
            $ctx,
            array(
                'ordered_positions' => $ordered_positions,
                'b_cache_key' => $b_cache_key,
            )
        );
    }

    /**
     * Square multi-service with "Any staff", phases 1-2: ask Square when each eligible employee can do each position, then build the assignments that fit the timeline.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     * @return array The context, including anything later stages need.
     */
    private function availability_square_multi_mixed_search( array $ctx ) {
        $date_start_ms = $ctx['date_start_ms'];
        $date_end_ms = $ctx['date_end_ms'];
        $ordered_positions = $ctx['ordered_positions'];
        $tz_obj_ms = $ctx['tz_obj_ms'];
        $cart_busy_by_sq = $ctx['cart_busy_by_sq'];

        // 4.9.0 "ANY PROFESSIONAL" SEARCH
        // The old approach asked Square once for every possible staff combination, one
        // request after another (5 staff x 3 services = 125 requests), which timed out.
        // Asking Square to mix staff itself (one "any of" request) does not find mixed
        // teams such as "Yoyo does Acrylic, Zula does the manicure".
        //   Phase 1: in parallel, ask Square when EACH eligible staff member can do EACH
        //            position (exact per-staff answers).
        //   Phase 2: combine those answers locally into staff assignments that fit the
        //            sequential timeline (same staff may do back-to-back services, never
        //            two things at once).
        //   Phase 3: in parallel, ask Square to confirm the best assignments with every
        //            segment pinned to its staff member. Only Square-confirmed times are
        //            shown, so every listed time can really be booked.
        $b_started    = microtime(true);
        $b_deadline   = $b_started + 17; // 4.9.1: no new Square request starts after 17s and every request is cut off at 19s, so the whole search ends inside the browser's wait (22s). Fast answers are shown at once; this only limits slow ones.
        if ( function_exists( 'set_time_limit' ) ) { @set_time_limit( 40 ); } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- a long search must not hit a short PHP limit.
        $b_soft_errors = 0; // timeouts / rate limits / server errors (not "staff cannot do it")
        $b_is_soft_error = function ($resp) {
            if (!is_wp_error($resp)) { return false; }
            if ($resp->get_error_code() !== 'api_error') { return true; }
            $err_data = $resp->get_error_data();
            $status   = is_array($err_data) && isset($err_data['status']) ? intval($err_data['status']) : 0;
            return $status === 0 || $status >= 429;
        };
        $b_batch = function ($queries) use ($date_start_ms, $date_end_ms, &$b_deadline) {
            if (empty($queries)) { return array(); }
            if (method_exists($this->square_api, 'search_availability_multi_segment_batch')) {
                return $this->square_api->search_availability_multi_segment_batch($queries, $date_start_ms, $date_end_ms, $b_deadline);
            }
            $out = array();
            foreach ($queries as $qk => $segs) {
                $out[ $qk ] = microtime(true) > $b_deadline
                    ? new WP_Error('availability_deadline', 'Availability search ran out of time.')
                    : $this->square_api->search_availability_multi_segment($segs, $date_start_ms, $date_end_ms);
            }
            return $out;
        };

        // Staff that may serve each position (named = that one person).
        $staff_lists = array();
        foreach ($ordered_positions as $s_idx => $pos) {
            $ids = array();
            if ($pos['type'] === 'any') {
                foreach ((array) $pos['candidates'] as $cand) {
                    if (!empty($cand->square_id)) { $ids[] = (string) $cand->square_id; }
                }
            } elseif (!empty($pos['sq_id'])) {
                $ids[] = (string) $pos['sq_id'];
            }
            $staff_lists[ $s_idx ] = array_values(array_unique($ids));
        }

        // Phase 1: per position + staff member, when can they do it today?
        $p1_queries = array();
        $p1_keys    = array(); // s_idx => [sq_id => query key]
        foreach ($ordered_positions as $s_idx => $pos) {
            if (empty($pos['variations'])) { continue; }
            foreach ($staff_lists[ $s_idx ] as $sq) {
                $segs = array();
                foreach ($pos['variations'] as $variation_id) {
                    $segs[] = array('variation_id' => $variation_id, 'team_member_id' => $sq);
                }
                $qk = md5(wp_json_encode($segs));
                $p1_queries[ $qk ] = $segs;
                $p1_keys[ $s_idx ][ $sq ] = $qk;
            }
        }
        $p1_results = $b_batch($p1_queries);

        $slot_min = array(); // s_idx => sq_id => [minute_of_day => true]
        $grid     = 0;
        foreach ($p1_keys as $s_idx => $by_staff) {
            foreach ($by_staff as $sq => $qk) {
                $resp = isset($p1_results[ $qk ]) ? $p1_results[ $qk ] : new WP_Error('missing', 'missing');
                if (is_wp_error($resp) || !is_array($resp) || !isset($resp['availabilities'])) {
                    if ($b_is_soft_error($resp)) { $b_soft_errors++; }
                    continue;
                }
                $mins = array();
                foreach ($resp['availabilities'] as $av) {
                    if (empty($av['start_at'])) { continue; }
                    $t = new DateTime($av['start_at']);
                    $t->setTimezone($tz_obj_ms);
                    $mins[ intval($t->format('G')) * 60 + intval($t->format('i')) ] = true;
                }
                if (empty($mins)) { continue; }
                $slot_min[ $s_idx ][ $sq ] = $mins;
                $sorted = array_keys($mins);
                sort($sorted);
                for ($i = 1, $n = count($sorted); $i < $n; $i++) {
                    $diff = $sorted[ $i ] - $sorted[ $i - 1 ];
                    if ($diff > 0 && ( $grid === 0 || $diff < $grid )) { $grid = $diff; }
                }
            }
        }
        if ($grid <= 0 || $grid > 60) { $grid = 15; }

        // Phase 2: build staff assignments that fit the timeline.
        // strict  = the staff member is free for the whole service at that minute
        //           (an opening at that minute, or openings on both sides of it);
        // relaxed = an opening within one booking interval (Square makes the final call).
        $can_serve = function ($s_idx, $sq, $minute, $relaxed) use (&$slot_min, $grid) {
            if (!isset($slot_min[ $s_idx ][ $sq ])) { return false; }
            $set = $slot_min[ $s_idx ][ $sq ];
            if (isset($set[ $minute ])) { return true; }
            $floor = $minute - ( $minute % $grid );
            return $relaxed
                ? ( isset($set[ $floor ]) || isset($set[ $floor + $grid ]) )
                : ( isset($set[ $floor ]) && isset($set[ $floor + $grid ]) );
        };
        $pos_order  = array_keys($ordered_positions);
        $first_idx  = $pos_order ? $pos_order[0] : null;
        $start_mins = array();
        if (null !== $first_idx && !empty($slot_min[ $first_idx ])) {
            foreach ($slot_min[ $first_idx ] as $mins) {
                foreach ($mins as $minute => $unused) { $start_mins[ $minute ] = true; }
            }
        }
        ksort($start_mins);

        $combos   = array(); // json(map) => ['map' => [s_idx => sq_id], 'hits' => int, 'strict' => bool]
        $by_start = array(); // start minute => [json(map), ...] assignments that fit that start
        foreach (array(false, true) as $relaxed) {
            $node_budget = 30000;
            foreach (array_keys($start_mins) as $T) {
                // The relaxed pass only looks at start times the strict pass could not place.
                if ($relaxed && !empty($by_start[ $T ])) { continue; }
                $assign  = array();
                $windows = array();
                $found   = 0;
                $search  = function ($k) use (&$search, &$assign, &$windows, &$found, &$combos, &$by_start, &$node_budget, $pos_order, $ordered_positions, $staff_lists, $can_serve, $cart_busy_by_sq, $T, $relaxed) {
                    if ($found >= 3 || $node_budget <= 0) { return; }
                    if ($k >= count($pos_order)) {
                        $ck = wp_json_encode($assign);
                        if (!isset($combos[ $ck ])) {
                            $combos[ $ck ] = array('map' => $assign, 'hits' => 0, 'strict' => !$relaxed);
                        }
                        $combos[ $ck ]['hits']++;
                        $by_start[ $T ][] = $ck;
                        $found++;
                        return;
                    }
                    $s_idx = $pos_order[ $k ];
                    $pos   = $ordered_positions[ $s_idx ];
                    $start = $T + intval($pos['cum_offset'] ?? 0);
                    $end   = $start + max(1, intval($pos['duration'] ?? 60));
                    $order = $staff_lists[ $s_idx ];
                    // Prefer the person who did this guest's previous service.
                    if ($k > 0) {
                        $prev_idx = $pos_order[ $k - 1 ];
                        if (isset($assign[ $prev_idx ]) && ( $ordered_positions[ $prev_idx ]['guest_label'] ?? 'Me' ) === ( $pos['guest_label'] ?? 'Me' ) && in_array($assign[ $prev_idx ], $order, true)) {
                            $order = array_values(array_unique(array_merge(array($assign[ $prev_idx ]), $order)));
                        }
                    }
                    foreach ($order as $sq) {
                        $node_budget--;
                        if (!$can_serve($s_idx, $sq, $start, $relaxed)) { continue; }
                        $clash = false;
                        foreach (isset($windows[ $sq ]) ? $windows[ $sq ] : array() as $w) {
                            if ($start < $w[1] && $end > $w[0]) { $clash = true; break; }
                        }
                        if (!$clash && isset($cart_busy_by_sq[ $sq ])) {
                            foreach ($cart_busy_by_sq[ $sq ] as $w) {
                                if ($start < $w[1] && $end > $w[0]) { $clash = true; break; }
                            }
                        }
                        if ($clash) { continue; }
                        $assign[ $s_idx ]  = $sq;
                        $windows[ $sq ][]  = array($start, $end);
                        $search($k + 1);
                        array_pop($windows[ $sq ]);
                        unset($assign[ $s_idx ]);
                        if ($found >= 3 || $node_budget <= 0) { return; }
                    }
                };
                $search(0);
                if ($node_budget <= 0) { break; }
            }
        }
        ksort($by_start);

        // 4.9.1: Square must confirm an assignment for EVERY start time, not just the most
        // common few. The old code kept only the 12 busiest assignments, so a time that only
        // one rarer team could cover (for example when three guests all pick "Any") was never
        // checked and the customer was told nothing was free. Pick a small set that covers
        // every start time (assignments shared by many start times first), then ask Square.
        $chosen = array();
        foreach ($by_start as $T => $cks) {
            $covered = false;
            foreach ($cks as $ck) {
                if (isset($chosen[ $ck ])) { $covered = true; break; }
            }
            if ($covered) { continue; }
            $best = $cks[0];
            foreach ($cks as $ck) {
                if ($combos[ $ck ]['hits'] > $combos[ $best ]['hits']) { $best = $ck; }
            }
            $chosen[ $best ] = true;
        }
        $tried  = $chosen;
        $chosen = array_intersect_key($combos, $chosen);
        // Strict matches first, then the ones covering the most start times.
        uasort($chosen, function ($a, $b) {
            if ($a['strict'] !== $b['strict']) { return $a['strict'] ? -1 : 1; }
            return $b['hits'] <=> $a['hits'];
        });

        return array_merge(
            $ctx,
            array(
                'b_soft_errors' => $b_soft_errors,
                'b_batch' => $b_batch,
                'b_is_soft_error' => $b_is_soft_error,
                'chosen' => $chosen,
                'b_deadline' => $b_deadline,
                'by_start' => $by_start,
                'tried' => $tried,
                'combos' => $combos,
                'p1_queries' => $p1_queries,
                'b_started' => $b_started,
            )
        );
    }

    /**
     * Square multi-service with "Any staff", phase 3: have Square confirm the best assignments, then send the response.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     * @return array The context, including anything later stages need.
     */
    private function availability_square_multi_mixed_confirm( array $ctx ) {
        $b_soft_errors = $ctx['b_soft_errors'];
        $ordered_positions = $ctx['ordered_positions'];
        $b_batch = $ctx['b_batch'];
        $b_is_soft_error = $ctx['b_is_soft_error'];
        $tz_obj_ms = $ctx['tz_obj_ms'];
        $cart_busy_by_sq = $ctx['cart_busy_by_sq'];
        $chosen = $ctx['chosen'];
        $b_deadline = $ctx['b_deadline'];
        $by_start = $ctx['by_start'];
        $tried = $ctx['tried'];
        $combos = $ctx['combos'];
        $p1_queries = $ctx['p1_queries'];
        $b_started = $ctx['b_started'];
        $external_closed_day_message = $ctx['external_closed_day_message'];
        $b_cache_key = $ctx['b_cache_key'];
        $apply_cutoff = $ctx['apply_cutoff'];
        $total_duration_hint = $ctx['total_duration_hint'];
        $date = $ctx['date'];

        // Phase 3: Square confirms each assignment exactly (per guest, every segment pinned).
        $valid_slots           = array(); // 'H:i' => start_at
        $valid_slots_staff_map = array(); // 'H:i' => [s_idx => sq_staff_id]
        $p3_count              = 0;
        $run_confirm = function (array $set) use (&$valid_slots, &$valid_slots_staff_map, &$b_soft_errors, &$p3_count, $ordered_positions, $b_batch, $b_is_soft_error, $tz_obj_ms, $cart_busy_by_sq) {
            $p3_queries = array();
            $p3_meta    = array(); // combo key => [guest => query key]
            foreach ($set as $ck => $combo) {
                $guest_segments = array();
                foreach ($ordered_positions as $s_idx => $pos) {
                    $guest_label = isset($pos['guest_label']) && $pos['guest_label'] !== '' ? $pos['guest_label'] : 'Me';
                    foreach ($pos['variations'] as $variation_id) {
                        $guest_segments[ $guest_label ][] = array('variation_id' => $variation_id, 'team_member_id' => $combo['map'][ $s_idx ]);
                    }
                }
                foreach ($guest_segments as $guest_label => $segs) {
                    $qk = md5(wp_json_encode($segs));
                    $p3_queries[ $qk ] = $segs;
                    $p3_meta[ $ck ][ $guest_label ] = $qk;
                }
            }
            $p3_count += count($p3_queries);
            $p3_results = $b_batch($p3_queries);
            foreach ($set as $ck => $combo) {
                $combo_intersection = null;
                foreach ($p3_meta[ $ck ] as $guest_label => $qk) {
                    $resp = isset($p3_results[ $qk ]) ? $p3_results[ $qk ] : new WP_Error('missing', 'missing');
                    if (is_wp_error($resp) || !is_array($resp) || !isset($resp['availabilities'])) {
                        if ($b_is_soft_error($resp)) { $b_soft_errors++; }
                        $combo_intersection = array();
                        break;
                    }
                    $guest_slots = array();
                    foreach ($resp['availabilities'] as $av) {
                        if (empty($av['start_at'])) { continue; }
                        $t = new DateTime($av['start_at']);
                        $t->setTimezone($tz_obj_ms);
                        $guest_slots[ $t->format('H:i') ] = $av['start_at'];
                    }
                    $combo_intersection = ( $combo_intersection === null )
                        ? $guest_slots
                        : array_intersect_key($combo_intersection, $guest_slots);
                    if (empty($combo_intersection)) { break; }
                }
                foreach ((array) $combo_intersection as $key => $start_at) {
                    // Square confirms this team for every time it is free, including times when one of
                    // them is already used by an appointment in the customer's cart.
                    if ($cart_busy_by_sq) {
                        $key_parts = explode(':', $key);
                        $key_min   = intval($key_parts[0]) * 60 + intval($key_parts[1] ?? 0);
                        $blocked   = false;
                        foreach ($ordered_positions as $s_idx => $pos) {
                            $sq = isset($combo['map'][ $s_idx ]) ? $combo['map'][ $s_idx ] : '';
                            if (!isset($cart_busy_by_sq[ $sq ])) { continue; }
                            $pos_start = $key_min + intval($pos['cum_offset'] ?? 0);
                            $pos_end   = $pos_start + max(1, intval($pos['duration'] ?? 60));
                            foreach ($cart_busy_by_sq[ $sq ] as $w) {
                                if ($pos_start < $w[1] && $pos_end > $w[0]) { $blocked = true; break 2; }
                            }
                        }
                        if ($blocked) { continue; }
                    }
                    if (!isset($valid_slots[ $key ])) {
                        $valid_slots[ $key ]           = $start_at;
                        $valid_slots_staff_map[ $key ] = $combo['map'];
                    }
                }
            }
        };
        $run_confirm($chosen);

        // Second look: a start time whose chosen assignment Square did not confirm gets its next
        // best assignment (only when there is time left before the browser gives up).
        if (microtime(true) < $b_deadline - 3) {
            $retry = array();
            foreach ($by_start as $T => $cks) {
                $key = sprintf('%02d:%02d', intdiv($T, 60), $T % 60);
                if (isset($valid_slots[ $key ])) { continue; }
                foreach ($cks as $ck) {
                    if (!isset($tried[ $ck ])) { $retry[ $ck ] = $combos[ $ck ]; $tried[ $ck ] = true; break; }
                }
                if (count($retry) >= 16) { break; }
            }
            if ($retry) { $run_confirm($retry); }
        }

        ksort($valid_slots);
        yatoon_safe_log(sprintf(
            'SBS Any-staff search - positions=%d phase1=%d combos=%d phase3=%d slots=%d soft_errors=%d time=%.2fs',
            count($ordered_positions), count($p1_queries), count($chosen), $p3_count, count($valid_slots), $b_soft_errors, microtime(true) - $b_started
        ));

        if (empty($valid_slots)) {
            if ($b_soft_errors > 0) {
                // Square was slow or busy: say so instead of claiming the day is full, and do not cache.
                wp_send_json_error(array(
                    'message' => __('We could not check every professional just now. Please try again in a moment.', 'yatoon-booking-system'),
                ));
            }
            $no_times = array(
                'message'         => ( $external_closed_day_message() ?: __('We could not find a time when all selected staff are available together.', 'yatoon-booking-system') ),
                'no_availability' => true,
            );
            set_transient($b_cache_key, array('success' => false, 'data' => $no_times), 90);
            wp_send_json_error($no_times);
        }

        $final_times = array();
        foreach ($valid_slots as $key => $start_at) {
            $t = new DateTime($start_at);
            $t->setTimezone($tz_obj_ms);
            $entry = array('time' => $key, 'display' => $t->format(( class_exists( 'YATOON_Customer_Language' ) ? YATOON_Customer_Language::slot_time_format() : 'g:i A' )), 'start_at' => $start_at);
            if (isset($valid_slots_staff_map[ $key ])) {
                $entry['staff_map'] = $valid_slots_staff_map[ $key ];
            }
            $final_times[] = $entry;
        }
        $final_times = $apply_cutoff($final_times, $total_duration_hint, $date);
        if (empty($final_times)) {
            $late = array('message' => __('No available times - all remaining slots would end after our closing time.', 'yatoon-booking-system'), 'no_availability' => true);
            set_transient($b_cache_key, array('success' => false, 'data' => $late), 90);
            wp_send_json_error($late);
        }
        $b_payload = array('times' => $final_times, 'count' => count($final_times), 'mode' => 'square_any_staff');
        if ($b_soft_errors === 0) {
            set_transient($b_cache_key, array('success' => true, 'data' => $b_payload), 90);
        }
        wp_send_json_success($b_payload);
        return $ctx;
    }

    /**
     * Square single service: load the service, resolve its Square variation(s) and the day window.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     * @return array The context, including anything later stages need.
     */
    private function availability_square_resolve_service( array $ctx ) {
        $service_id = $ctx['service_id'];
        $addon_duration = $ctx['addon_duration'];
        $date = $ctx['date'];
        $staff_id = $ctx['staff_id'];
        $requested_location_id = $ctx['requested_location_id'];
        $option_ids_raw = $ctx['option_ids_raw'];
        $all_variations = null;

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
        if (!empty($option_ids_raw)) {
            $raw = json_decode($option_ids_raw, true);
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
        return array_merge(
            $ctx,
            array(
                'table_staff' => $table_staff,
                'start_date' => $start_date,
                'end_date' => $end_date,
                'all_variations' => $all_variations,
                'selected_option_ids' => $selected_option_ids,
                'addon_duration' => $addon_duration,
                'timezone' => $timezone,
            )
        );
    }

    /**
     * Square single service: choose which Square team members to query.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     * @return array The context, including anything later stages need.
     */
    private function availability_square_resolve_staff( array $ctx ) {
        global $wpdb;
        $staff_id = $ctx['staff_id'];
        $table_staff = $ctx['table_staff'];
        $service_id = $ctx['service_id'];
        $gender_preference = $ctx['gender_preference'];
        $requested_location_id = $ctx['requested_location_id'];
        $start_date = $ctx['start_date'];
        $end_date = $ctx['end_date'];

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
            $eligible = YATOON_Gender_Preference::filter_staff( (array) $eligible, $gender_preference );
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
            if (empty($staff_square_ids_to_query) && 'any' !== $gender_preference) {
                wp_send_json_error( array( 'message' => YATOON_Gender_Preference::message(), 'no_availability' => true ) );
            }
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
        return array_merge(
            $ctx,
            array(
                'staff_square_ids_to_query' => $staff_square_ids_to_query,
                'sq_to_local_id' => $sq_to_local_id,
            )
        );
    }

    /**
     * Square single service: query Square and record which employees are free at each start time.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     * @return array The context, including anything later stages need.
     */
    private function availability_square_collect_slots( array $ctx ) {
        global $wpdb;
        $all_variations = $ctx['all_variations'] ?? null;
        $staff_id = $ctx['staff_id'];
        $selected_option_ids = $ctx['selected_option_ids'];
        $addon_option_ids = $ctx['addon_option_ids'];
        $staff_square_ids_to_query = $ctx['staff_square_ids_to_query'];
        $sq_to_local_id = $ctx['sq_to_local_id'];
        $service_id = $ctx['service_id'];
        $addon_duration = $ctx['addon_duration'];
        $table_staff = $ctx['table_staff'];
        $start_date = $ctx['start_date'];
        $end_date = $ctx['end_date'];
        $timezone = $ctx['timezone'];
        $is_staff_cart_busy = $ctx['is_staff_cart_busy'];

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
        return array_merge(
            $ctx,
            array(
                'slot_start_at' => $slot_start_at,
                'slot_free_staff' => $slot_free_staff,
                'slot_free_staff_ids' => $slot_free_staff_ids,
                'slot_dur' => $slot_dur,
                'staff_required_durations' => $staff_required_durations,
                'square_coverage_by_staff' => $square_coverage_by_staff,
            )
        );
    }

    /**
     * Square single service: turn the per-start employee map into a sorted times list.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     * @return array The context, including anything later stages need.
     */
    private function availability_square_build_times( array $ctx ) {
        $slot_start_at = $ctx['slot_start_at'];
        $slot_free_staff = $ctx['slot_free_staff'];
        $timezone = $ctx['timezone'];
        $slot_free_staff_ids = $ctx['slot_free_staff_ids'];
        $staff_id = $ctx['staff_id'];

        // Build final available_times: only include slots where at least 1 staff is free
        $available_times = array();
        foreach ($slot_start_at as $slot_key => $start_at) {
            if (( $slot_free_staff[ $slot_key ] ?? 0 ) >= 1) {
                $t = new DateTime($start_at);
                $t->setTimezone(new DateTimeZone($timezone));
                $free_staff_ids = array_values(array_unique($slot_free_staff_ids[ $slot_key ] ?? array()));
                $available_time = array(
                    'time'          => $slot_key,
                    'display'       => $t->format(( class_exists( 'YATOON_Customer_Language' ) ? YATOON_Customer_Language::slot_time_format() : 'g:i A' )),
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
        return array_merge(
            $ctx,
            array(
                'available_times' => $available_times,
            )
        );
    }

    /**
     * Square single service: drop starts that fall inside time the walk-in line is holding
     * for a team member (or a walk-in in service). Square cannot see walk-ins, so without this
     * a held time would still be offered online.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     * @return array The context with available_times filtered.
     */
    private function availability_square_apply_walkin_holds( array $ctx ) {
        $available_times = $ctx['available_times'] ?? array();
        if ( empty( $available_times ) || ! class_exists( 'YATOON_Walkins' ) || ! method_exists( 'YATOON_Walkins', 'blocks_online' ) ) {
            return $ctx;
        }
        global $wpdb;
        $staff_id      = (int) ( $ctx['staff_id'] ?? 0 );
        $sq_to_local   = (array) ( $ctx['sq_to_local_id'] ?? array() );
        $required      = (array) ( $ctx['staff_required_durations'] ?? array() );
        $default_mins  = (int) ( $ctx['total_duration'] ?? 0 );
        if ( $default_mins <= 0 ) {
            $default_mins = (int) ( $ctx['total_duration_hint'] ?? 0 );
        }
        if ( $default_mins <= 0 ) {
            $default_mins = max( 1, (int) ( $ctx['slot_dur'] ?? 0 ) + (int) ( $ctx['addon_duration'] ?? 0 ) );
        }
        $local_for = function ( $square_staff_id ) use ( &$sq_to_local, $wpdb ) {
            if ( ! isset( $sq_to_local[ $square_staff_id ] ) ) {
                $sq_to_local[ $square_staff_id ] = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE square_id = %s LIMIT 1", (string) $square_staff_id ) );
            }
            return absint( $sq_to_local[ $square_staff_id ] );
        };
        $kept = array();
        foreach ( $available_times as $slot ) {
            $free = (array) ( $slot['free_staff_ids'] ?? array() );
            if ( ! $free || empty( $slot['start_at'] ) ) {
                $kept[] = $slot;
                continue;
            }
            try {
                $start_ts = ( new DateTime( $slot['start_at'] ) )->getTimestamp();
            } catch ( Exception $e ) {
                $kept[] = $slot;
                continue;
            }
            $selected = '';
            foreach ( $free as $square_staff_id ) {
                $mins  = 0 === $staff_id ? (int) ( $required[ $square_staff_id ] ?? $default_mins ) : $default_mins;
                $local = $local_for( $square_staff_id );
                if ( ! $local || ! YATOON_Walkins::blocks_online( $local, new DateTimeImmutable( '@' . $start_ts ), new DateTimeImmutable( '@' . ( $start_ts + max( 1, $mins ) * 60 ) ) ) ) {
                    $selected = $square_staff_id;
                    break;
                }
            }
            if ( '' === $selected ) {
                continue; // Everyone who could take it is held for the walk-in line.
            }
            if ( 0 === $staff_id ) {
                $slot['staff_map'] = array( 0 => $selected );
            }
            $kept[] = $slot;
        }
        return array_merge( $ctx, array( 'available_times' => $kept ) );
    }

    /**
     * Square single service: drop starts whose full duration (with add-ons) collides with a live Square booking.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     * @return array The context, including anything later stages need.
     */
    private function availability_square_filter_full_duration( array $ctx ) {
        $total_duration_hint = $ctx['total_duration_hint'];
        $slot_dur = $ctx['slot_dur'];
        $addon_duration = $ctx['addon_duration'];
        $staff_id = $ctx['staff_id'];
        $staff_required_durations = $ctx['staff_required_durations'];
        $available_times = $ctx['available_times'];
        $requested_location_id = $ctx['requested_location_id'];
        $date = $ctx['date'];
        $square_coverage_by_staff = $ctx['square_coverage_by_staff'];
        $total_duration = null;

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
            if ( is_wp_error( $sq_live_bookings ) ) {
                wp_send_json_error( array( 'message' => __( 'Square bookings could not be verified. Please try again shortly.', 'yatoon-booking-system' ) ) );
            }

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
        return array_merge(
            $ctx,
            array(
                'available_times' => $available_times,
                'total_duration' => $total_duration,
            )
        );
    }

    /**
     * Square single service: apply the closing-time cutoff and send the response.
     *
     * @param array $ctx Shared context built by availability_parse_request().
     * @return array The context, including anything later stages need.
     */
    private function availability_square_respond( array $ctx ) {
        $available_times = $ctx['available_times'];
        $external_closed_day_message = $ctx['external_closed_day_message'];
        $total_duration_hint = $ctx['total_duration_hint'];
        $total_duration = $ctx['total_duration'] ?? null;
        $staff_id = $ctx['staff_id'];
        $staff_required_durations = $ctx['staff_required_durations'];
        $apply_cutoff = $ctx['apply_cutoff'];
        $date = $ctx['date'];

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
        return $ctx;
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
                    'display' => gmdate(( class_exists( 'YATOON_Customer_Language' ) ? YATOON_Customer_Language::slot_time_format() : 'g:i A' ), $timestamp),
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
    /** Preference-aware shortcut. It never advertises unrestricted openings. */
    private function get_gender_next_available($service_id,$staff_id,$from_date,$location_id,$platform,$preference) {
        global $wpdb;
        $ids = !empty($_POST['all_service_ids']) ? json_decode(wp_unslash($_POST['all_service_ids']),true) : array();
        $staff_ids = !empty($_POST['all_staff_ids']) ? json_decode(wp_unslash($_POST['all_staff_ids']),true) : array();
        $prefs = YATOON_Gender_Preference::request_list(max(1,count((array)$staff_ids)));
        if (count((array)$staff_ids)>1 && 'local' !== $platform) {
            wp_send_json_error(array('message'=>__('Please choose a date to check times for your complete appointment and technician preferences.','yatoon-booking-system')));
        }
        $options = !empty($_POST['option_ids']) ? json_decode(wp_unslash($_POST['option_ids']),true) : array();
        $all_options = !empty($_POST['all_option_ids']) ? json_decode(wp_unslash($_POST['all_option_ids']),true) : array();
        $labels = !empty($_POST['all_guest_labels']) ? json_decode(wp_unslash($_POST['all_guest_labels']),true) : array();
        $rows = array();
        foreach ((array)($ids ?: array($service_id)) as $i=>$sid) {
            $rows[]=array('service_id'=>absint($sid),'staff_id'=>absint($staff_ids[$i]??$staff_id),'gender_preference'=>$prefs[$i]??$preference,'option_ids'=>(array)($all_options[$i]??$options),'guest_label'=>$labels[$i]??'Me');
        }
        $cursor = new DateTime($from_date,yatoon_timezone($location_id?:null)); $cursor->modify('+1 day');
        if ('local' === $platform) {
            for ($d=0;$d<60;$d++,$cursor->modify('+1 day')) {
                $catalog=YATOON_Business_Hours::service_catalog_duration($service_id,(array)$options);
                $slots=YATOON_Business_Hours::generate_slots($cursor->format('Y-m-d'),$service_id,$staff_id,$catalog,$location_id,(array)$options,$preference);
                foreach ($slots as $slot) { $diagnostics=array(); if (false!==YATOON_Business_Hours::plan_local_visit($slot['start_at'],$rows,$location_id,array(),$diagnostics)) {
                    wp_send_json_success(array('date'=>$cursor->format('Y-m-d'),'display'=>$cursor->format('l, F j')));
                }}
            }
        } elseif ('square' === $platform) {
            $staff = yatoon_db_get_results($wpdb->prepare("SELECT DISTINCT s.* FROM {$wpdb->prefix}yatoon_staff s JOIN {$wpdb->prefix}yatoon_staff_services ss ON ss.staff_id=s.id WHERE ss.service_id=%d AND s.is_active=1 AND s.is_bookable=1",$service_id));
            $staff=YATOON_Gender_Preference::filter_staff((array)$staff,$preference);
            $var = $options ? yatoon_db_get_var($wpdb->prepare("SELECT square_id FROM {$wpdb->prefix}yatoon_service_options WHERE id=%d",absint($options[0]))) : yatoon_db_get_var($wpdb->prepare("SELECT square_id FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d AND square_id!='' ORDER BY sort_order,id LIMIT 1",$service_id));
            $end=(clone $cursor)->modify('+29 days'); $earliest=null;
            foreach($staff as $member) {
                if (($staff_id && $staff_id!=(int)$member->id) || empty($member->square_id) || !YATOON_Staff_Locations::is_assigned($member->id,$service_id,$location_id)) continue;
                $response=$this->square_api->search_availability($var,$cursor->format('c'),$end->format('c'),$member->square_id);
                if(is_wp_error($response)) continue;
                foreach($response['availabilities']??array() as $slot) { if(!empty($slot['start_at']) && (!$earliest || $slot['start_at']<$earliest)) $earliest=$slot['start_at']; }
            }
            if($earliest) { $found=new DateTime($earliest); $found->setTimezone($cursor->getTimezone()); wp_send_json_success(array('date'=>$found->format('Y-m-d'),'display'=>$found->format('l, F j'))); }
        }
        wp_send_json_error(array('message'=>YATOON_Gender_Preference::message(),'no_availability'=>true));
    }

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

        $gender_preference = YATOON_Gender_Preference::request();
        $posted_gender_list = !empty($_POST['all_gender_preferences']) ? json_decode(wp_unslash($_POST['all_gender_preferences']),true) : array();
        $restricted = 'any' !== $gender_preference || (is_array($posted_gender_list) && array_diff($posted_gender_list,array('any')));
        if ( $restricted && 'vagaro' !== $platform ) { $this->get_gender_next_available($service_id,$staff_id,$from_date,$requested_location_id,$platform,$gender_preference); }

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

        if ( 'vagaro' === $platform ) {
            if ( ! method_exists( 'YATOON_Vagaro_API', 'calendar_day' ) ) {
                wp_send_json_error( array( 'message' => __( 'Vagaro availability is unavailable. Please contact the salon.', 'yatoon-booking-system' ) ) );
            }
            $external = yatoon_db_get_var( $wpdb->prepare( "SELECT square_id FROM {$wpdb->prefix}yatoon_services WHERE id=%d", $service_id ) );
            $staff = YATOON_Vagaro_API::candidate_staff( $service_id, $staff_id, $gender_preference, $requested_location_id );
            if ( $external && $staff ) {
                $api = ( new YATOON_Vagaro_API() )->set_timeout( 5 );
                $deadline = microtime( true ) + 10;
                $cursor = clone $search_from;
                for ( $i = 0; $i < 21 && microtime( true ) < $deadline; ++$i ) {
                    $date = $cursor->format( 'Y-m-d' );
                    $times = $api->calendar_day( $external, $service_id, $staff, $date, $requested_location_id );
                    if ( is_wp_error( $times ) ) {
                        wp_send_json_error( array( 'message' => __( 'Vagaro availability could not be verified. Please try again shortly.', 'yatoon-booking-system' ), 'error_code' => 'vagaro_availability_unverified' ) );
                    }
                    if ( $times ) { wp_send_json_success( array( 'date' => $date, 'display' => $cursor->format( 'l, F j' ) ) ); }
                    $cursor->modify( '+1 day' );
                }
            }
            wp_send_json_error( array( 'message' => __( 'No availability found in the dates checked. Please pick a date on the calendar.', 'yatoon-booking-system' ) ) );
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
    private function square_segments_available_at( $segments, $requested_start_at, $return_provider_error = false ) {
        return self::verify_square_segments( $this->square_api, $segments, $requested_start_at, $return_provider_error );
    }
    /** Read-only bridge shared by payment and booking preflights. */
    public static function verify_square_segments( $api, $segments, $requested_start_at, $return_provider_error = true ) {
        // This is a write preflight, not the calendar's reusable search result.
        if ( method_exists( $api, 'clear_availability_cache' ) ) {
            $api->clear_availability_cache();
        }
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
            $total_duration += max( 0, intval( $segment['duration_minutes'] ?? 0 ) );
        }

        $window_start = $start->setTimezone( new DateTimeZone( 'UTC' ) );
        $window_end = $start->modify( '+' . ( $total_duration + 61 ) . ' minutes' )->setTimezone( new DateTimeZone( 'UTC' ) );
        $start_iso = $window_start->format( 'Y-m-d\TH:i:s\Z' );
        $end_iso = $window_end->format( 'Y-m-d\TH:i:s\Z' );

        if ( count( $availability_segments ) > 1 ) {
            $response = $api->search_availability_multi_segment( $availability_segments, $start_iso, $end_iso );
        } else {
            $only = $availability_segments[0];
            $response = $api->search_availability( $only['variation_id'], $start_iso, $end_iso, $only['team_member_id'] );
        }

        if ( is_wp_error( $response ) || ! is_array( $response ) || ! empty( $response['errors'] ) ) {
            return $return_provider_error
                ? new WP_Error( 'square_availability_unverified', __( 'Square availability could not be verified. Please try again shortly.', 'yatoon-booking-system' ) )
                : false;
        }
        if ( empty( $response['availabilities'] ) ) {
            return false;
        }

        // SearchAvailability reports catalog durations, while CreateBooking can
        // use employee overrides. Require continuous bookable coverage for each
        // employee over the actual requested interval; seller-level writes do
        // not guarantee conflict rejection. Reuse the calendar's coverage check.
        $coverage = array();
        foreach ( $response['availabilities'] as $opening ) {
            if ( empty( $opening['start_at'] ) ) { continue; }
            try { $cursor = ( new DateTimeImmutable( $opening['start_at'] ) )->getTimestamp(); }
            catch ( Exception $e ) { continue; }
            foreach ( $opening['appointment_segments'] ?? array() as $offered_segment ) {
                $duration = (int) ( $offered_segment['duration_minutes'] ?? 0 );
                if ( $duration < 0 ) { break; }
                if ( 0 === $duration ) { continue; }
                $finish = $cursor + $duration * 60;
                $coverage[ (string) ( $offered_segment['team_member_id'] ?? '' ) ][] = array( $cursor, $finish );
                $cursor = $finish;
            }
        }
        $cursor = $start->getTimestamp();
        foreach ( $segments as $requested ) {
            if ( 0 === (int) ( $requested['duration_minutes'] ?? 0 ) ) { continue; }
            $finish = $cursor + (int) ( $requested['duration_minutes'] ?? 0 ) * 60;
            if ( ! self::square_windows_cover_interval( $coverage[ (string) $requested['team_member_id'] ] ?? array(), $cursor, $finish ) ) { return false; }
            $cursor = $finish;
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
                        || (int) ( $requested['duration_minutes'] ?? 0 ) < 0 ) {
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
        $gender_preference = YATOON_Gender_Preference::request();
        $gender_list = isset($_POST['all_gender_preferences']) ? json_decode(wp_unslash($_POST['all_gender_preferences']), true) : array();
        if ('any' !== $gender_preference || (is_array($gender_list) && array_diff($gender_list, array('any')))) {
            wp_send_json_success(array('density'=>array(), 'supported'=>false));
        }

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
