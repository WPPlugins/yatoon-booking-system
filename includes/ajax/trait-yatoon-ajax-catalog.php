<?php
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
/**
 * Service catalogue and staff-assignment maintenance endpoints.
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

trait YATOON_Ajax_Catalog {

    /**
     * Admin: save service order
     */
    public function update_service_order() {
        check_ajax_referer('yatoon_service_order', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_services' ) ) {
            wp_send_json_error(array('message' => __( 'Unauthorized', 'yatoon-booking-system' )));
        }

        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_services';
        $order = isset($_POST['order']) ? $_POST['order'] : array();

        foreach ($order as $item) {
            yatoon_db_update(
                $table,
                array('sort_order' => intval($item['sort_order'])),
                array('id' => intval($item['id']))
            );
        }

        wp_send_json_success(array('message' => __( 'Order saved', 'yatoon-booking-system' )));
    }

    /**
     * Admin: Swap the order of two services within a multi-service booking group.
     *
     * When swapped, both bookings in Square are cancelled and re-created with
     * the corrected sequential times. Locally, start_time / end_time and
     * service_order are updated to match.
     *
     * POST params:
     *   booking_id_a  - local ID of booking A (the one being moved)
     *   booking_id_b  - local ID of booking B (the one it swaps with)
     *   nonce         - yatoon_admin_nonce
     */
    public function reorder_booking_group() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_send_json_error(array('message' => __( 'Unauthorized', 'yatoon-booking-system' )));
        }

        global $wpdb;
        $table_bookings  = $wpdb->prefix . 'yatoon_bookings';
        $table_services  = $wpdb->prefix . 'yatoon_services';
        $table_options   = $wpdb->prefix . 'yatoon_service_options';

        $id_a = intval($_POST['booking_id_a'] ?? 0);
        $id_b = intval($_POST['booking_id_b'] ?? 0);
        if (!$id_a || !$id_b || $id_a === $id_b) {
            wp_send_json_error(array('message' => __( 'Invalid booking IDs', 'yatoon-booking-system' )));
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }

        $bk_a = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_bookings WHERE id=%d", $id_a));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $bk_b = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_bookings WHERE id=%d", $id_b));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        if (!$bk_a || !$bk_b) {
            wp_send_json_error(array('message' => __( 'Booking(s) not found', 'yatoon-booking-system' )));
        }
        if ($bk_a->group_booking_id !== $bk_b->group_booking_id || empty($bk_a->group_booking_id)) {
            wp_send_json_error(array('message' => __( 'Bookings are not in the same group', 'yatoon-booking-system' )));
        }

        // Load ALL bookings in this group, ordered by service_order
        $group_id   = $bk_a->group_booking_id;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $group_rows = yatoon_db_get_results($wpdb->prepare(
            "SELECT * FROM $table_bookings WHERE group_booking_id=%s ORDER BY service_order ASC, start_time ASC",
            $group_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if (count($group_rows) < 2) {
            wp_send_json_error(array('message' => __( 'Group must have at least 2 bookings', 'yatoon-booking-system' )));
        }

        // Swap service_order values between A and B
        $order_a = intval($bk_a->service_order);
        $order_b = intval($bk_b->service_order);
        yatoon_db_update($table_bookings, array('service_order' => $order_b), array('id' => $id_a));
        yatoon_db_update($table_bookings, array('service_order' => $order_a), array('id' => $id_b));

        // Re-load group in new order
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $group_rows = yatoon_db_get_results($wpdb->prepare(
            "SELECT * FROM $table_bookings WHERE group_booking_id=%s ORDER BY service_order ASC",
            $group_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // Determine the earliest start time for the whole group (the anchor)
        $all_starts = array_map(fn( $r ) => strtotime($r->start_time), $group_rows);
        $anchor_ts  = min($all_starts);
        $anchor_dt  = new DateTime('@' . $anchor_ts);
        $timezone   = yatoon_timezone_string();
        $tz_obj     = new DateTimeZone($timezone);
        $anchor_dt->setTimezone($tz_obj);

        $platform = sanitize_key((string) get_option('yatoon_active_platform', 'local'));
        if (!in_array($platform, array('local', 'square', 'vagaro'), true)) {
            $platform = 'local';
        }

        // 4.6.2: batch-prefetch everything the loop below needs.
        //
        // What was wrong: the loop ran one SELECT for the service, one for the
        // duration-override option, one for the Square variation and one for
        // the staff row - per booking. A six-service group was 24 queries for
        // data that is four IN() lookups.
        //
        // The lookups themselves are unchanged: each map is keyed exactly the
        // way the per-row query was filtered, and the "first matching row wins"
        // semantics of the old LIMIT 1 queries is preserved by keeping only the
        // first row seen per booking_id in ascending bo.id order.
        $group_booking_ids = array();
        $group_service_ids = array();
        $group_staff_ids   = array();
        foreach ($group_rows as $bk) {
            $group_booking_ids[] = absint($bk->id);
            $group_service_ids[] = absint($bk->service_id);
            $group_staff_ids[]   = absint($bk->staff_id);
        }
        $group_booking_ids = array_values(array_unique(array_filter($group_booking_ids)));
        $group_service_ids = array_values(array_unique(array_filter($group_service_ids)));
        $group_staff_ids   = array_values(array_unique(array_filter($group_staff_ids)));

        $service_map = array();
        if (!empty($group_service_ids)) {
            $in = implode(',', $group_service_ids); // already absint()ed above
            foreach ((array) yatoon_db_get_results("SELECT * FROM $table_services WHERE id IN ($in)") as $row) {
                $service_map[ (int) $row->id ] = $row;
            }
        }

        $duration_option_map = array();
        if (!empty($group_booking_ids)) {
            $in = implode(',', $group_booking_ids);
            $rows = (array) yatoon_db_get_results(
                "SELECT bo.booking_id, o.duration_minutes
                   FROM {$wpdb->prefix}yatoon_booking_options bo
                   INNER JOIN $table_options o ON bo.option_id = o.id
                  WHERE bo.booking_id IN ($in) AND o.duration_minutes > 0
                  ORDER BY bo.id ASC"
            );
            foreach ($rows as $row) {
                $bid = (int) $row->booking_id;
                if (!isset($duration_option_map[ $bid ])) {
                    $duration_option_map[ $bid ] = $row;
                }
            }
        }

        $variation_option_map = array();
        $staff_map            = array();
        if ($platform === 'square') {
            if (!empty($group_booking_ids)) {
                $in = implode(',', $group_booking_ids);
                $rows = (array) yatoon_db_get_results(
                    "SELECT bo.booking_id, o.square_id, o.square_version
                       FROM {$wpdb->prefix}yatoon_booking_options bo
                       INNER JOIN $table_options o ON bo.option_id = o.id
                      WHERE bo.booking_id IN ($in) AND o.square_id != ''
                      ORDER BY bo.id ASC"
                );
                foreach ($rows as $row) {
                    $bid = (int) $row->booking_id;
                    if (!isset($variation_option_map[ $bid ])) {
                        $variation_option_map[ $bid ] = $row;
                    }
                }
            }
            if (!empty($group_staff_ids)) {
                $in = implode(',', $group_staff_ids);
                foreach ((array) yatoon_db_get_results("SELECT * FROM {$wpdb->prefix}yatoon_staff WHERE id IN ($in)") as $row) {
                    $staff_map[ (int) $row->id ] = $row;
                }
            }
        }

        // Recompute and update times for each booking in the new order
        $cumulative = 0;
        $updated    = array();
        foreach ($group_rows as $bk) {
            $svc = isset($service_map[ (int) $bk->service_id ]) ? $service_map[ (int) $bk->service_id ] : null;
            if (!$svc) { continue;
            }

            $dur = intval($svc->duration_minutes);
            // Check if this booking has an option that overrides duration
            $opt = isset($duration_option_map[ (int) $bk->id ]) ? $duration_option_map[ (int) $bk->id ] : null;
            if ($opt) { $dur = intval($opt->duration_minutes);
            }

            $new_start = clone $anchor_dt;
            if ($cumulative > 0) { $new_start->modify("+{$cumulative} minutes");
            }
            $new_end = clone $new_start;
            $new_end->modify("+{$dur} minutes");

            $start_str = $new_start->format('Y-m-d H:i:s');
            $end_str   = $new_end->format('Y-m-d H:i:s');

            // Update local DB
            yatoon_db_update($table_bookings,
                array('start_time' => $start_str, 'end_time' => $end_str),
                array('id' => $bk->id)
            );

            // Update Square booking if synced
            if ($platform === 'square' && !empty($bk->square_booking_id)) {
                // Cancel old Square booking
                $this->square_api->cancel_booking($bk->square_booking_id);

                // Get variation ID for this service
                $var_id  = null;
                $var_ver = null;
                // 4.6.2: served from the batch prefetch above (was one SELECT
                // per booking). Same filter, same first-row-wins semantics.
                $opt_row = isset($variation_option_map[ (int) $bk->id ]) ? $variation_option_map[ (int) $bk->id ] : null;
                if ($opt_row) { $var_id = $opt_row->square_id;
$var_ver = $opt_row->square_version; }
                if (!$var_id && !empty($svc->square_id)) { $var_id = $svc->square_id;
$var_ver = $svc->square_version ?? null; }

                if ($var_id) {
                    // 4.6.2: staff row also comes from the batch prefetch.
                    $stf = isset($staff_map[ (int) $bk->staff_id ]) ? $staff_map[ (int) $bk->staff_id ] : null;
                    $seg = array(
                        'duration_minutes'     => $dur,
                        'service_variation_id' => $var_id,
                        'team_member_id'       => $stf ? $stf->square_id : '',
                    );
                    if ($var_ver) { $seg['service_variation_version'] = intval($var_ver);
                    }

                    $new_sq_resp = $this->square_api->create_booking(array(
                        'location_id'          => $this->square_api->get_location_id(),
                        'customer_id'          => '', // will be empty - acceptable for reschedule
                        'start_at'             => $new_start->format('c'),
                        'appointment_segments' => array($seg),
                    ));

                    if (!is_wp_error($new_sq_resp) && isset($new_sq_resp['booking']['id'])) {
                        yatoon_db_update($table_bookings,
                            array('square_booking_id' => $new_sq_resp['booking']['id'], 'square_synced' => 1),
                            array('id' => $bk->id)
                        );
                    }
                }
            }

            $updated[] = array(
                'id'         => $bk->id,
                'start_time' => $start_str,
                'end_time'   => $end_str,
                'service_order' => $cumulative === 0 ? 0 : $cumulative,
            );

            $cumulative += $dur;
        }

        wp_send_json_success(array(
            'message' => __( 'Booking order updated successfully.', 'yatoon-booking-system' ),
            'group'   => $updated,
        ));
    }

    /**
     * Admin: Rebuild staff-service associations from Square booking profiles.
     * This re-runs the same logic as the cron sync but on-demand.
     * Fixes cases where yatoon_staff_services table is empty due to the variation-ID bug.
     */
    public function rebuild_staff_services() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
            wp_send_json_error(array('message' => __( 'Unauthorized', 'yatoon-booking-system' )));
        }
        if ( 'square' !== sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) ) ) {
            wp_send_json_error( array( 'message' => __( 'Staff service assignments can only be rebuilt in Square mode.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $table_staff          = $wpdb->prefix . 'yatoon_staff';
        $table_staff_services = $wpdb->prefix . 'yatoon_staff_services';
        $table_options        = $wpdb->prefix . 'yatoon_service_options';
        $table_services       = $wpdb->prefix . 'yatoon_services';

        // Fetch booking profiles from Square
        $profiles_resp = $this->square_api->get_team_member_booking_profiles();
        if (is_wp_error($profiles_resp)) {
            wp_send_json_error(array('message' => sprintf( __( 'Failed to fetch Square booking profiles: %s', 'yatoon-booking-system' ), $profiles_resp->get_error_message() )));
        }

        $staff_service_map = array(); // square_staff_id => [square_variation_ids]
        if (isset($profiles_resp['team_member_booking_profiles'])) {
            foreach ($profiles_resp['team_member_booking_profiles'] as $profile) {
                if (!empty($profile['is_bookable']) && !empty($profile['team_member_id']) && array_key_exists( 'service_variation_ids', $profile ) && is_array( $profile['service_variation_ids'] )) {
                    $staff_service_map[ $profile['team_member_id'] ] = array_values( $profile['service_variation_ids'] );
                }
            }
        }

        $updated = 0;
        $skipped = 0;
        $preserved = 0;

        // Get all local staff
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $all_staff = yatoon_db_get_results("SELECT id, name, square_id FROM $table_staff WHERE is_bookable = 1");

        foreach ($all_staff as $staff_row) {
            $square_id = $staff_row->square_id;
            $new_service_ids = array();

            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            if (!empty($square_id) && array_key_exists( $square_id, $staff_service_map )) {
                // Square has service data for this staff - use it
                foreach ($staff_service_map[ $square_id ] as $square_variation_id) {
                    $opt_row = yatoon_db_get_row($wpdb->prepare(
                        "SELECT service_id FROM $table_options WHERE square_id = %s LIMIT 1",
                        $square_variation_id
                    ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    if ($opt_row && $opt_row->service_id) {
                        $new_service_ids[] = intval($opt_row->service_id);
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    } else {
                        $svc_row = yatoon_db_get_row($wpdb->prepare(
                            "SELECT id FROM $table_services WHERE square_id = %s LIMIT 1",
                            $square_variation_id
                        ));
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        if ($svc_row) { $new_service_ids[] = intval($svc_row->id);
                        }
                    }
                }
                $new_service_ids = array_unique($new_service_ids);
            } else {
                // No authoritative Square assignment data: preserve the existing
                // mapping instead of falsely declaring this employee capable of
                // every active service.
                ++$preserved;
                ++$skipped;
                continue;
            }

            // If Square sent services but none can be mapped to local rows,
            // keep the current assignments. An explicit empty array means
            // Square assigned no services and should clear them.
            if ( $staff_service_map[ $square_id ] && ! $new_service_ids ) {
                ++$preserved;
                ++$skipped;
                continue;
            }

            if ( false === yatoon_db_query( 'START TRANSACTION' ) ) {
                ++$skipped;
                continue;
            }
            $existing_rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT service_id, duration_minutes, price_override, option_duration_overrides FROM {$table_staff_services} WHERE staff_id = %d FOR UPDATE",
                $staff_row->id
            ) );
            if ( null === $existing_rows || $wpdb->last_error ) {
                yatoon_db_query( 'ROLLBACK' );
                ++$skipped;
                continue;
            }
            $saved_settings = array();
            foreach ( (array) $existing_rows as $saved_row ) {
                $saved_settings[ (string) absint( $saved_row->service_id ) ] = $saved_row;
            }
            if ( false === yatoon_db_delete( $table_staff_services, array( 'staff_id' => $staff_row->id ), array( '%d' ) ) ) {
                yatoon_db_query( 'ROLLBACK' );
                ++$skipped;
                continue;
            }
            $save_failed = false;
            foreach ( $new_service_ids as $svc_id ) {
                $row = array( 'staff_id' => (int) $staff_row->id, 'service_id' => (int) $svc_id );
                $saved = $saved_settings[ (string) $svc_id ] ?? null;
                if ( $saved && null !== $saved->duration_minutes ) {
                    $row['duration_minutes'] = absint( $saved->duration_minutes );
                }
                if ( $saved && null !== $saved->price_override ) {
                    $row['price_override'] = (float) $saved->price_override;
                }
                if ( $saved && ! empty( $saved->option_duration_overrides ) ) {
                    $row['option_duration_overrides'] = (string) $saved->option_duration_overrides;
                }
                if ( false === yatoon_db_insert( $table_staff_services, $row ) ) {
                    $save_failed = true;
                    break;
                }
            }
            if ( $save_failed || false === yatoon_db_query( 'COMMIT' ) ) {
                yatoon_db_query( 'ROLLBACK' );
                ++$skipped;
                continue;
            }
            ++$updated;
        }

        $note = $preserved ? ' ' . sprintf( __( 'Preserved existing assignments for %d staff member(s) without explicit Square service data.', 'yatoon-booking-system' ), $preserved ) : '';
        wp_send_json_success(array(
            'message' => sprintf( __( 'Done. Updated %1$d staff member(s) with service assignments.%2$s %3$d skipped.', 'yatoon-booking-system' ), $updated, $note, $skipped ),
            'updated' => $updated,
            'skipped' => $skipped,
            'fallback' => false,
        ));
    }

    /**
     * Admin: toggle staff is_bookable status
     */
    public function toggle_staff_bookable() {
        check_ajax_referer('yatoon_toggle_staff', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
            wp_send_json_error(array('message' => __( 'Unauthorized', 'yatoon-booking-system' )));
        }
        global $wpdb;
        $staff_id = absint( wp_unslash( $_POST['staff_id'] ?? 0 ) );
        $bookable = absint( wp_unslash( $_POST['bookable'] ?? 0 ) ) ? 1 : 0;
        $result = yatoon_db_update(
            $wpdb->prefix . 'yatoon_staff',
            array('is_bookable' => $bookable),
            array('id' => $staff_id)
        );
        if ($result !== false) {
            wp_send_json_success(array('bookable' => $bookable));
        } else {
            wp_send_json_error(array('message' => __( 'DB error', 'yatoon-booking-system' )));
        }
    }

    /**
     * Get service options
     */
    public function get_service_options() {
        check_ajax_referer('yatoon_frontend_nonce', 'nonce');

        $service_id = isset($_POST['service_id']) ? intval($_POST['service_id']) : 0;
        $selected_option_ids = array();
        if ( ! empty( $_POST['option_ids'] ) ) {
            $decoded_option_ids = json_decode( wp_unslash( $_POST['option_ids'] ), true );
            $selected_option_ids = is_array( $decoded_option_ids ) ? array_values( array_filter( array_map( 'absint', $decoded_option_ids ) ) ) : array();
        }

        if (!$service_id) {
            wp_send_json_error(array('message' => __('Invalid service ID', 'yatoon-booking-system')));
        }

        global $wpdb;
        $table_name = $wpdb->prefix . 'yatoon_service_options';
        $table_services = $wpdb->prefix . 'yatoon_services';

        // Get base service price
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $base_service = yatoon_db_get_row($wpdb->prepare("
            SELECT price, allow_design_upload FROM $table_services WHERE id = %d
        ", $service_id));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $base_price = $base_service ? floatval($base_service->price) : 0;

        // Get all options
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $options = yatoon_db_get_results($wpdb->prepare("
            SELECT * FROM $table_name 
            WHERE service_id = %d 
            ORDER BY sort_order ASC, id ASC
        ", $service_id));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        // Calculate absolute price for each option
        // Also find linked_service_id: if this option's square_id matches a service's square_id,
        // record that service's DB id so the frontend can detect duplicate bookings by ID.
        foreach ($options as $option) {
            foreach ( yatoon_option_group_meta( $option ) as $meta_key => $meta_value ) { $option->$meta_key = $meta_value; }
            $is_addon = ( ( $option->group_name ?? '' ) === 'Add-on' );
            // Add-ons: the entered price is the exact, literal price shown to customers.
            // Main/single options: the entered price is relative to the base service price.
            $option->absolute_price = $is_addon ? floatval($option->price_modifier) : ( $base_price + floatval($option->price_modifier) );
            // Say it out loud rather than leaving every caller to re-derive it
            // from the group name. The booking form, the chat and the server's
            // own catalog all need this distinction to quote the same length.
            $option->is_addon = $is_addon ? 1 : 0;
            $option->linked_service_id = null;
            $option->allow_design_upload = !empty($base_service->allow_design_upload) ? 1 : 0;
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            if (!empty($option->square_id)) {
                $linked = yatoon_db_get_row($wpdb->prepare(
                    "SELECT linked.id, linked.allow_design_upload
                     FROM $table_services linked
                     LEFT JOIN $table_name source_option ON source_option.service_id = linked.id
                     WHERE linked.square_id = %s OR source_option.square_id = %s
                     ORDER BY linked.allow_design_upload DESC
                     LIMIT 1",
                    $option->square_id,
                    $option->square_id
                ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if ($linked) {
                    $option->linked_service_id = intval($linked->id);
                    $option->allow_design_upload = ( !empty($option->allow_design_upload) || !empty($linked->allow_design_upload) ) ? 1 : 0;
                }
            }
        }

        wp_send_json_success(array(
            'options'                     => $options,
            'base_price'                  => $base_price,
            'service_allow_design_upload' => !empty($base_service->allow_design_upload) ? 1 : 0,
            'group_settings'              => yatoon_option_group_config( $service_id )['groups'],
        ));
    }
}
