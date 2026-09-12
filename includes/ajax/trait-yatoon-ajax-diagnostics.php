<?php
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
/**
 * Support/diagnostic endpoints, gated behind the diagnostics switch.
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

trait YATOON_Ajax_Diagnostics {

    /**
     * Keep raw booking/API diagnostics unavailable on normal production sites.
     * Administrators may opt in temporarily with WP_DEBUG or the explicit
     * YATOON_ENABLE_ADMIN_DIAGNOSTICS constant in wp-config.php.
     */
    private function admin_diagnostics_enabled() {
        $wp_debug = defined( 'WP_DEBUG' ) && true === WP_DEBUG;
        $explicit = defined( 'YATOON_ENABLE_ADMIN_DIAGNOSTICS' ) && true === YATOON_ENABLE_ADMIN_DIAGNOSTICS;
        return $wp_debug || $explicit;
    }

    /** Validate an exact calendar date before it reaches DateTime or SQL. */
    private function is_valid_diagnostic_date( $date ) {
        if ( ! is_string( $date ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
            return false;
        }
        $parsed = DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
        $errors = DateTimeImmutable::getLastErrors();
        return false !== $parsed && ( false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) ) && $parsed->format( 'Y-m-d' ) === $date;
    }

    public function debug_square_availability() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! $this->admin_diagnostics_enabled() ) {
            wp_send_json_error( array( 'message' => __( 'Admin diagnostics are disabled on this site.', 'yatoon-booking-system' ) ) );
        }
        global $wpdb;
        // 4.6.2: date() formats in PHP's default timezone, which WordPress sets
        // to UTC on virtually every host. On a US West Coast salon anything
        // after 5pm local made this diagnostic default to *tomorrow*, so the
        // page reported "no bookings" for a day that had not started yet.
        // current_time() resolves against the site timezone instead.
        $date       = isset($_POST['date'])       ? sanitize_text_field( wp_unslash( $_POST['date'] ) )  : current_time('Y-m-d');
        $service_id = isset($_POST['service_id']) ? intval($_POST['service_id'])         : 0;
        if ( ! $this->is_valid_diagnostic_date( $date ) || $service_id < 1 ) {
            wp_send_json_error( array( 'message' => __( 'Please provide a valid date and service.', 'yatoon-booking-system' ) ) );
        }

        $timezone = yatoon_timezone_string();
        $tz_obj   = new DateTimeZone($timezone);
        $date_start = ( new DateTime($date . ' 00:00:00', $tz_obj) )->format('c');
        $date_end   = ( new DateTime($date . ' 23:59:59', $tz_obj) )->format('c');

        // Get all eligible staff for this service
        $staff_list = yatoon_db_get_results($wpdb->prepare(
            "SELECT st.id, st.name, st.square_id
             FROM {$wpdb->prefix}yatoon_staff st
             INNER JOIN {$wpdb->prefix}yatoon_staff_services ss ON st.id = ss.staff_id
             WHERE st.is_active=1 AND st.is_bookable=1 AND ss.service_id=%d
             ORDER BY st.sort_order ASC, st.name ASC",
            $service_id
        ));
        if (empty($staff_list)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $staff_list = yatoon_db_get_results(
                "SELECT id, name, square_id FROM {$wpdb->prefix}yatoon_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order ASC, name ASC"
            );
        }

        // Get all variations for this service
        $variations = yatoon_db_get_results($wpdb->prepare(
            "SELECT id, name, square_id, duration_minutes, group_name FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d AND square_id!='' ORDER BY sort_order ASC, id ASC",
            $service_id
        ));

        $service = yatoon_db_get_row($wpdb->prepare("SELECT name FROM {$wpdb->prefix}yatoon_services WHERE id=%d", $service_id));

        $results_per_staff = array();
        foreach ($staff_list as $staff) {
            if (empty($staff->square_id)) { continue;
            }
            $staff_result = array(
                'staff_id'    => $staff->id,
                'staff_name'  => $staff->name,
                'staff_sq_id' => $staff->square_id,
                'variations'  => array(),
            );
            foreach ($variations as $var) {
                $resp = $this->square_api->search_availability($var->square_id, $date_start, $date_end, $staff->square_id);
                $slots = array();
                $sq_error = null;
                if (is_wp_error($resp)) {
                    $sq_error = $resp->get_error_message();
                } elseif (isset($resp['availabilities'])) {
                    foreach ($resp['availabilities'] as $av) {
                        if (empty($av['start_at'])) { continue;
                        }
                        $t = new DateTime($av['start_at']);
                        $t->setTimezone($tz_obj);
                        $slots[] = $t->format('g:i A');
                    }
                } elseif (isset($resp['errors'])) {
                    $sq_error = wp_json_encode($resp['errors']);
                }
                $staff_result['variations'][] = array(
                    'var_name'       => $var->name,
                    'var_sq_id'      => $var->square_id,
                    'duration_min'   => $var->duration_minutes,
                    'group_name'     => $var->group_name,
                    'slots_count'    => count($slots),
                    'slots'          => $slots,
                    'error'          => $sq_error,
                );
            }
            $results_per_staff[] = $staff_result;
        }

        wp_send_json_success(array(
            'date'             => $date,
            'service_id'       => $service_id,
            'service_name'     => $service ? $service->name : "id=$service_id",
            'timezone'         => $timezone,
            'staff_count'      => count($results_per_staff),
            'variation_count'  => count($variations),
            'results_per_staff'=> $results_per_staff,
        ));
    }

    public function debug_date_bookings() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! $this->admin_diagnostics_enabled() ) {
            wp_send_json_error( array( 'message' => __( 'Admin diagnostics are disabled on this site.', 'yatoon-booking-system' ) ) );
        }
        global $wpdb;
        // 4.6.2: same UTC-vs-site-timezone defect as debug_square_availability().
        // date('Y-m-d') used PHP's default (UTC) timezone, so late-afternoon
        // admins in negative UTC offsets were shown tomorrow's bookings by
        // default. current_time() uses the site timezone.
        $date = isset($_POST['date']) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : current_time('Y-m-d');
        if ( ! $this->is_valid_diagnostic_date( $date ) ) {
            wp_send_json_error( array( 'message' => __( 'Please provide a valid date.', 'yatoon-booking-system' ) ) );
        }
        $timezone  = yatoon_timezone_string();
        $tz_obj    = new DateTimeZone($timezone);
        $tz_utc    = new DateTimeZone('UTC');
		$date_start = $date . ' 00:00:00';
		$date_end   = ( new DateTimeImmutable( $date, $tz_obj ) )->modify( '+1 day' )->format( 'Y-m-d' ) . ' 00:00:00';

        // All bookings on this date (not cancelled/no_show)
        // Show ALL records regardless of status - this reveals "confirmed" records
        // that should have been cancelled but weren't updated in the local DB.
        $rows = yatoon_db_get_results($wpdb->prepare(
            "SELECT b.id, b.square_booking_id, b.customer_name, b.service_id, b.staff_id,
                    b.start_time, b.end_time, b.status, b.square_synced,
                    s.name AS service_name, st.name AS staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s  ON b.service_id = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff   st ON b.staff_id   = st.id
             WHERE b.start_time >= %s AND b.start_time < %s
             ORDER BY b.status ASC, b.start_time ASC",
            $date_start,
			$date_end
        ));

        $result = array();
        foreach ($rows as $r) {
            // Parse stored time (assumed local tz) and compute UTC
            try {
                $start_local = new DateTime($r->start_time, $tz_obj);
                $end_local   = new DateTime($r->end_time,   $tz_obj);
                $start_utc   = clone $start_local;
$start_utc->setTimezone($tz_utc);
                $end_utc     = clone $end_local;
$end_utc->setTimezone($tz_utc);
                $duration_min = round(( $end_local->getTimestamp() - $start_local->getTimestamp() ) / 60);
            } catch (Exception $e) {
                $start_utc = $end_utc = null;
                $duration_min = '?';
            }
            $result[] = array(
                'id'               => $r->id,
                'square_booking_id'=> $r->square_booking_id,
                'customer'         => $r->customer_name,
                'service'          => $r->service_name  ?: "id={$r->service_id}",
                'staff'            => $r->staff_name    ?: "id={$r->staff_id}",
                'status'           => $r->status,
                'square_synced'    => $r->square_synced,
                'start_time_raw'   => $r->start_time,
                'end_time_raw'     => $r->end_time,
                'duration_min'     => $duration_min,
                'start_local'      => $start_local ? $start_local->format('Y-m-d H:i:s T') : 'parse error',
                'end_local'        => $end_local   ? $end_local->format('Y-m-d H:i:s T')   : 'parse error',
                'start_utc'        => $start_utc   ? $start_utc->format('Y-m-d H:i:s') . ' UTC' : 'parse error',
                'end_utc'          => $end_utc     ? $end_utc->format('Y-m-d H:i:s') . ' UTC'   : 'parse error',
                'flag'             => ( $duration_min !== '?' && ( $duration_min <= 0 || $duration_min > 480 ) )
                                        ? 'Warning: SUSPICIOUS DURATION'
                                        : ( in_array($r->status, array('confirmed','pending')) ? 'BLOCKS AVAILABILITY' : 'OK not blocking' ),
            );
        }

        wp_send_json_success(array(
            'date'          => $date,
            'timezone'      => $timezone,
            'booking_count' => count($result),
            'bookings'      => $result,
            'note'          => 'start_time/end_time in DB are stored in local timezone (' . $timezone . '). If any end_time looks wrong or duration is 0 or >480min, that record is causing the conflict.',
        ));
    }

    /**
     * Admin diagnostic: test Square availability search for a service
     */
    public function diagnose_service() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }
        check_ajax_referer('yatoon_admin_nonce', 'nonce');

        $service_id = isset($_POST['service_id']) ? intval($_POST['service_id']) : 0;
        if (!$service_id) { wp_send_json_error(__( 'Missing service_id', 'yatoon-booking-system' ));
        }

        global $wpdb;
        $service = yatoon_db_get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_services WHERE id = %d", $service_id
        ));
        if (!$service) { wp_send_json_error(__( 'Service not found', 'yatoon-booking-system' ));
        }

        $options = yatoon_db_get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id = %d ORDER BY sort_order ASC, id ASC", $service_id
        ));

        $result = array(
            'service'             => array(
                'id'        => $service->id,
                'name'      => $service->name,
                'square_id' => $service->square_id,
                'price'     => $service->price,
            ),
            'variations'          => array(),
            'availability_tests'  => array(),
            'catalog_object'      => null,
            'correct_ids_found'   => array(),
        );

        foreach ($options as $opt) {
            $result['variations'][] = array(
                'id'             => $opt->id,
                'name'           => $opt->name,
                'square_id'      => $opt->square_id,
                'price_modifier' => $opt->price_modifier,
                'duration'       => $opt->duration_minutes,
            );
        }

        $tz       = yatoon_timezone();
        $tomorrow = new DateTime('tomorrow', $tz);
        $start    = ( clone $tomorrow )->setTime(0,0,0)->format('c');
        $end      = ( clone $tomorrow )->setTime(23,59,59)->format('c');

        foreach ($options as $opt) {
            if (empty($opt->square_id)) { continue;
            }
            $resp = $this->square_api->search_availability($opt->square_id, $start, $end, null);
            $test = array(
                'variation_name'  => $opt->name,
                'variation_sq_id' => $opt->square_id,
                'date_tested'     => $tomorrow->format('Y-m-d'),
            );
            if (is_wp_error($resp)) {
                $test['error'] = $resp->get_error_message();
            } else {
                $test['slots_found'] = isset($resp['availabilities']) ? count($resp['availabilities']) : 0;
                if (isset($resp['errors'])) { $test['sq_errors'] = $resp['errors'];
                }
            }
            $result['availability_tests'][] = $test;
        }

        // Fetch catalog object to see ALL its variation IDs and test each one
        $cat_resp = $this->square_api->get_catalog_object($service->square_id);
        if (!is_wp_error($cat_resp) && isset($cat_resp['object'])) {
            $obj = $cat_resp['object'];
            $variations_from_catalog = array();
            if (isset($obj['item_data']['variations'])) {
                foreach ($obj['item_data']['variations'] as $v) {
                    $vname = isset($v['item_variation_data']['name']) ? $v['item_variation_data']['name'] : '?';
                    $vprice = isset($v['item_variation_data']['price_money']['amount']) ? $v['item_variation_data']['price_money']['amount']/100 : 0;
                    $variations_from_catalog[] = array(
                        'id'    => $v['id'],
                        'name'  => $vname,
                        'price' => $vprice,
                    );
                    // Test this ID against Appointments API
                    $avail = $this->square_api->search_availability($v['id'], $start, $end, null);
                    if (!is_wp_error($avail) && isset($avail['availabilities']) && count($avail['availabilities']) > 0) {
                        $result['correct_ids_found'][] = array(
                            'variation_name' => $vname,
                            'correct_sq_id'  => $v['id'],
                            'slots'          => count($avail['availabilities']),
                        );
                    }
                }
            }
            $result['catalog_object'] = array(
                'type'       => $obj['type'],
                'variations' => $variations_from_catalog,
            );
        } elseif (is_wp_error($cat_resp)) {
            $result['catalog_error'] = $cat_resp->get_error_message();
        }

        wp_send_json_success($result);
    }

    /**
     * Admin: Auto-fix incorrect variation IDs in the database
     * Called after diagnose finds correct_ids_found
     */
    public function fix_variation_ids() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }
        check_ajax_referer('yatoon_admin_nonce', 'nonce');

        $service_id = isset($_POST['service_id']) ? intval($_POST['service_id']) : 0;
        $fixes_raw  = isset($_POST['fixes']) ? stripslashes($_POST['fixes']) : '';
        $fixes      = json_decode($fixes_raw, true);

        if (!$service_id || empty($fixes)) {
            wp_send_json_error(__( 'Missing parameters', 'yatoon-booking-system' ));
        }

        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_service_options';

        // Get all stored options for this service
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $stored = yatoon_db_get_results($wpdb->prepare(
            "SELECT * FROM $table WHERE service_id = %d ORDER BY id ASC", $service_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $updated = 0;
        // Match by position order: fix[0] -> stored[0], fix[1] -> stored[1] etc.
        foreach ($fixes as $i => $fix) {
            if (!isset($stored[ $i ])) { continue;
            }
            $opt = $stored[ $i ];
            $new_sq_id = sanitize_text_field($fix['correct_sq_id']);
            $result = yatoon_db_update(
                $table,
                array('square_id' => $new_sq_id),
                array('id' => $opt->id),
                array('%s'),
                array('%d')
            );
            if ($result !== false) { ++$updated;
            }
        }

        wp_send_json_success(array('updated' => $updated));
    }
}
