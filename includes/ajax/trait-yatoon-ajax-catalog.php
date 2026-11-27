<?php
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
        $table_bookings = $wpdb->prefix . 'yatoon_bookings';

        $id_a = intval($_POST['booking_id_a'] ?? 0);
        $id_b = intval($_POST['booking_id_b'] ?? 0);
        if (!$id_a || !$id_b || $id_a === $id_b) {
            wp_send_json_error(array('message' => __( 'Invalid booking IDs', 'yatoon-booking-system' )));
        }

        $platform = sanitize_key((string) get_option('yatoon_active_platform', 'local'));
        if ( 'vagaro' === $platform ) {
            wp_send_json_error( array( 'message' => __( 'Change the order of these services in Vagaro, then sync.', 'yatoon-booking-system' ) ) );
        }
        if ( 'square' !== $platform ) {
            $platform = 'local';
        }

        // 4.9.2: same visit lock as every other writer; read only after it is held.
        $locks = array();
        foreach ( array( $id_a, $id_b ) as $lock_id ) {
            $row_lock = YATOON_Booking_Lock::acquire_booking( $lock_id );
            if ( false === $row_lock ) {
                YATOON_Booking_Lock::release( $locks );
                wp_send_json_error( YATOON_Booking_Lock::failure_details() );
            }
            $locks = array_merge( $locks, $row_lock );
        }
        register_shutdown_function( static function () use ( &$locks ) {
            YATOON_Booking_Lock::release( $locks );
        } );

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $bk_a = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_bookings WHERE id=%d", $id_a));
        $bk_b = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_bookings WHERE id=%d", $id_b));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if (!$bk_a || !$bk_b) {
            wp_send_json_error(array('message' => __( 'Booking(s) not found', 'yatoon-booking-system' )));
        }
        if ((string) $bk_a->group_booking_id !== (string) $bk_b->group_booking_id || empty($bk_a->group_booking_id)) {
            wp_send_json_error(array('message' => __( 'Bookings are not in the same group', 'yatoon-booking-system' )));
        }
        // Each guest of a group appointment has their own line of services.
        if ( (string) ( $bk_a->guest_label ?? '' ) !== (string) ( $bk_b->guest_label ?? '' ) ) {
            wp_send_json_error( array( 'message' => __( 'These services belong to different guests. Only one guest\'s services can be reordered at a time.', 'yatoon-booking-system' ) ) );
        }
        $movable = static function ( $row ) {
            return yatoon_status_occupies_slot( $row->status ) && ! in_array( strtolower( (string) $row->status ), array( 'completed', 'canceled', 'cancelled_by_seller', 'declined', 'in_progress' ), true );
        };
        if ( ! $movable( $bk_a ) || ! $movable( $bk_b ) ) {
            wp_send_json_error( array( 'message' => __( 'Cancelled, started or finished services cannot be reordered. Reload the page.', 'yatoon-booking-system' ) ) );
        }

        // This guest's active services in their real time order.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $group_rows = (array) yatoon_db_get_results($wpdb->prepare(
            "SELECT * FROM $table_bookings WHERE group_booking_id=%s ORDER BY start_time ASC, service_order ASC, id ASC",
            $bk_a->group_booking_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $sequence = array();
        foreach ( $group_rows as $row ) {
            if ( (string) ( $row->guest_label ?? '' ) === (string) ( $bk_a->guest_label ?? '' ) && $movable( $row ) ) {
                $sequence[] = $row;
            }
        }
        $ids = array_map( 'intval', wp_list_pluck( $sequence, 'id' ) );
        $pos_a = array_search( $id_a, $ids, true );
        $pos_b = array_search( $id_b, $ids, true );
        if ( count( $sequence ) < 2 || false === $pos_a || false === $pos_b ) {
            wp_send_json_error( array( 'message' => __( 'This appointment changed. Reload the page and try again.', 'yatoon-booking-system' ) ) );
        }

        // Times are stored as salon wall time: parse them in the salon's time zone.
        try {
            $tz = ! empty( $bk_a->booking_timezone ) ? new DateTimeZone( $bk_a->booking_timezone ) : yatoon_timezone( absint( $bk_a->location_id ?? 0 ) ?: null );
            $old = array();
            foreach ( $sequence as $row ) {
                $start = new DateTime( $row->start_time, $tz );
                $end   = new DateTime( $row->end_time, $tz );
                if ( $end <= $start ) {
                    throw new Exception( 'invalid duration' );
                }
                $old[ (int) $row->id ] = array( 'start' => $start, 'end' => $end, 'minutes' => (int) round( ( $end->getTimestamp() - $start->getTimestamp() ) / 60 ) );
            }
        } catch ( Exception $exception ) {
            wp_send_json_error( array( 'message' => __( 'One of these services has an invalid time. Fix it before reordering.', 'yatoon-booking-system' ) ) );
        }
        $anchor = clone $old[ $ids[0] ]['start'];
        if ( $anchor <= new DateTime( 'now', $tz ) ) {
            wp_send_json_error( array( 'message' => __( 'This visit has already started, so its services cannot be reordered.', 'yatoon-booking-system' ) ) );
        }

        // New order: swap the two positions, then lay the services back to back
        // from the same first start time, each keeping its own length.
        $order = $sequence;
        $order[ $pos_a ] = $sequence[ $pos_b ];
        $order[ $pos_b ] = $sequence[ $pos_a ];
        $plan = array();
        $cursor = clone $anchor;
        foreach ( $order as $index => $row ) {
            $start = clone $cursor;
            $end   = ( clone $start )->modify( '+' . $old[ (int) $row->id ]['minutes'] . ' minutes' );
            $plan[] = array( 'row' => $row, 'start' => $start, 'end' => $end, 'order' => $index );
            $cursor = clone $end;
        }

        $day_locks = YATOON_Booking_Lock::acquire( $anchor, $cursor );
        if ( false === $day_locks ) {
            wp_send_json_error( YATOON_Booking_Lock::failure_details() );
        }
        $locks = array_merge( $locks, $day_locks );

        if ( 'local' === $platform && class_exists( 'YATOON_Business_Hours' ) ) {
            foreach ( $plan as $item ) {
                $row = $item['row'];
                $location_id = absint( $row->location_id ?? 0 );
                $day = YATOON_Business_Hours::get_day_hours( $item['start']->format( 'Y-m-d' ), $tz );
                $problem = '';
                if ( ! YATOON_Business_Hours::window_fits_day_hours( $day, $item['start'], $item['end'] ) ) {
                    $problem = __( 'the new time is outside opening hours', 'yatoon-booking-system' );
                } elseif ( YATOON_Business_Hours::staff_has_buffered_conflict( $row->staff_id, $row->service_id, $item['start'], $item['end'], $ids ) ) {
                    $problem = __( 'the team member has another appointment then', 'yatoon-booking-system' );
                } elseif ( '' !== YATOON_Business_Hours::staff_stage_reason( (int) $row->service_id, (int) $row->staff_id, $item['start'], $item['end'], $location_id, (int) $row->id ) ) {
                    $problem = __( 'the team member is not available then', 'yatoon-booking-system' );
                } elseif ( class_exists( 'YATOON_Resources' ) && ! YATOON_Resources::is_available( $row->service_id, $item['start'], $item['end'], $ids, $location_id ) ) {
                    $problem = __( 'a room or piece of equipment it needs is in use then', 'yatoon-booking-system' );
                }
                if ( '' !== $problem ) {
                    wp_send_json_error( array( 'message' => sprintf( /* translators: 1: time, 2: reason. */ __( 'Cannot reorder: at %1$s %2$s. Nothing was changed.', 'yatoon-booking-system' ), $item['start']->format( 'g:i A' ), $problem ) ) );
                }
            }
        }

        // Square first (it is the source of truth in Square mode). The booking
        // is updated in place, so the customer and booking id are kept.
        $square_undo = null;
        if ( 'square' === $platform ) {
            $square_result = $this->reorder_square_bookings( $sequence, $plan, $old, $ids );
            if ( is_wp_error( $square_result ) ) {
                wp_send_json_error( array( 'message' => $square_result->get_error_message() ) );
            }
            $square_undo = $square_result;
        }

        // Local rows: all or nothing.
        $saved = false !== yatoon_db_query( 'START TRANSACTION' );
        if ( $saved ) {
            // The slot_guard unique index (staff + start time) is checked row by
            // row, so putting one service on the start time another still holds
            // would be refused. Park the rows on unique placeholder times first;
            // everything is inside the transaction and ends on the real times.
            $row_ids = array_map( function ( $item ) { return (int) $item['row']->id; }, $plan );
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal; ids are cast to int above.
            if ( false === yatoon_db_query( "UPDATE $table_bookings SET start_time = DATE_ADD('2000-01-01 00:00:00', INTERVAL id SECOND) WHERE id IN (" . implode( ',', $row_ids ) . ')' ) ) {
                $saved = false;
            }
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        if ( $saved ) {
            foreach ( $plan as $item ) {
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                $changed = yatoon_db_query( $wpdb->prepare(
                    "UPDATE $table_bookings SET start_time=%s, end_time=%s, service_order=%d WHERE id=%d AND status=%s",
                    $item['start']->format( 'Y-m-d H:i:s' ),
                    $item['end']->format( 'Y-m-d H:i:s' ),
                    $item['order'],
                    (int) $item['row']->id,
                    (string) $item['row']->status
                ) );
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if ( ! $changed ) { // false = error, 0 = the booking changed meanwhile.
                    $saved = false;
                    break;
                }
            }
        }
        if ( ! $saved || false === yatoon_db_query( 'COMMIT' ) ) {
            yatoon_db_query( 'ROLLBACK' );
            $undone = is_callable( $square_undo ) ? call_user_func( $square_undo ) : true;
            yatoon_safe_log( 'Reorder: local save failed for group ' . $bk_a->group_booking_id . ': ' . $wpdb->last_error );
            wp_send_json_error( array( 'message' => true === $undone
                ? __( 'The new order could not be saved. Nothing was changed.', 'yatoon-booking-system' )
                : __( 'The new order was saved in Square but not here, and Square could not be changed back. Run a Square sync now so both calendars match.', 'yatoon-booking-system' ) ) );
        }

        $updated = array();
        foreach ( $plan as $item ) {
            $updated[] = array(
                'id'            => (int) $item['row']->id,
                'start_time'    => $item['start']->format( 'Y-m-d H:i:s' ),
                'end_time'      => $item['end']->format( 'Y-m-d H:i:s' ),
                'service_order' => $item['order'],
            );
        }
        wp_send_json_success(array(
            'message' => __( 'Booking order updated successfully.', 'yatoon-booking-system' ),
            'group'   => $updated,
        ));
    }

    /**
     * Apply a reorder to Square without cancelling anything.
     *
     * One Square appointment holding all the services: its segments are
     * reordered in a single update. One Square appointment per service: each
     * start time is updated, and earlier updates are reverted if a later one
     * fails. Returns an undo callback, or WP_Error when Square was left as it was.
     *
     * @return callable|WP_Error
     */
    private function reorder_square_bookings( array $sequence, array $plan, array $old, array $ids ) {
        global $wpdb;
        $by_row = array();
        foreach ( $sequence as $row ) {
            $by_row[ (int) $row->id ] = (string) ( $row->square_booking_id ?? '' );
        }
        $square_ids = array_values( array_unique( array_filter( $by_row ) ) );
        if ( ! $square_ids ) {
            return static function () { return true; };
        }
        if ( count( $square_ids ) !== count( array_filter( $by_row ) ) && count( $square_ids ) > 1 ) {
            return new WP_Error( 'square_mixed', __( 'These services are linked to Square in a way that cannot be reordered here. Change the order in Square, then sync.', 'yatoon-booking-system' ) );
        }
        if ( in_array( '', $by_row, true ) ) {
            return new WP_Error( 'square_unlinked', __( 'Some of these services are not linked to Square yet. Sync with Square first, then reorder.', 'yatoon-booking-system' ) );
        }
        // Never touch a Square appointment that also holds other guests or visits.
        $placeholders = implode( ',', array_fill( 0, count( $square_ids ), '%s' ) );
        $id_holders   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and placeholder lists only.
        $shared = (array) yatoon_db_get_col( $wpdb->prepare(
            "SELECT status FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id IN ($placeholders) AND id NOT IN ($id_holders)",
            array_merge( $square_ids, $ids )
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        foreach ( $shared as $other_status ) {
            if ( yatoon_status_occupies_slot( $other_status ) ) {
                return new WP_Error( 'square_shared', __( 'This Square appointment also holds other services or guests. Change the order in Square, then sync.', 'yatoon-booking-system' ) );
            }
        }
        $api = $this->square_api;
        $out_of_sync = new WP_Error( 'square_out_of_sync', __( 'Square shows different times for this visit. Run a Square sync, then try again. Nothing was changed.', 'yatoon-booking-system' ) );
        $clean = static function ( array $segment ) {
            return array_intersect_key( $segment, array( 'duration_minutes' => 1, 'service_variation_id' => 1, 'service_variation_version' => 1, 'team_member_id' => 1 ) );
        };

        if ( 1 === count( $square_ids ) ) {
            // One appointment, several services: reorder its segments.
            $square_id = $square_ids[0];
            $current = $api->get_booking( $square_id );
            if ( is_wp_error( $current ) || empty( $current['booking'] ) ) {
                return new WP_Error( 'square_read', __( 'Could not read this appointment from Square. Nothing was changed.', 'yatoon-booking-system' ) );
            }
            // A new order keeps every segment and its minutes, add-on time chosen in Square included.
            $booking = $current['booking'];
            try {
                $square_start = new DateTime( (string) ( $booking['start_at'] ?? '' ) );
            } catch ( Exception $exception ) {
                return $out_of_sync;
            }
            $first = $old[ (int) $sequence[0]->id ]['start'];
            if ( $square_start->getTimestamp() !== $first->getTimestamp() ) {
                return $out_of_sync;
            }
            $old_segments = array_values( (array) ( $booking['appointment_segments'] ?? array() ) );
            $chunks = array();
            $offset = $square_start->getTimestamp();
            foreach ( $old_segments as $segment ) {
                $owner = 0;
                foreach ( $old as $row_id => $window ) {
                    if ( $offset >= $window['start']->getTimestamp() && $offset < $window['end']->getTimestamp() ) {
                        $owner = (int) $row_id;
                        break;
                    }
                }
                if ( ! $owner ) {
                    return $out_of_sync;
                }
                $chunks[ $owner ][] = $clean( (array) $segment );
                $offset += 60 * max( 0, (int) ( $segment['duration_minutes'] ?? 0 ) ) + 60 * max( 0, (int) ( $segment['intermission_minutes'] ?? 0 ) );
            }
            $new_segments = array();
            foreach ( $plan as $item ) {
                $row_id = (int) $item['row']->id;
                if ( empty( $chunks[ $row_id ] ) || array_sum( array_map( 'intval', wp_list_pluck( $chunks[ $row_id ], 'duration_minutes' ) ) ) !== $old[ $row_id ]['minutes'] ) {
                    return $out_of_sync;
                }
                $new_segments = array_merge( $new_segments, $chunks[ (int) $item['row']->id ] );
            }
            $old_clean = array_map( $clean, $old_segments );
            $put = function ( array $segments ) use ( $api, $square_id, $booking ) {
                $fresh = $api->get_booking( $square_id );
                $version = ( ! is_wp_error( $fresh ) && isset( $fresh['booking']['version'] ) ) ? (int) $fresh['booking']['version'] : ( isset( $booking['version'] ) ? (int) $booking['version'] : null );
                $response = $api->update_booking( $square_id, array( 'start_at' => $booking['start_at'], 'appointment_segments' => $segments ), $version );
                if ( ! is_wp_error( $response ) && empty( $response['errors'] ) ) {
                    return true;
                }
                // The answer may have been lost: check what Square now holds.
                $check = $api->get_booking( $square_id );
                $now = ( ! is_wp_error( $check ) && ! empty( $check['booking']['appointment_segments'] ) ) ? array_values( $check['booking']['appointment_segments'] ) : array();
                if ( count( $now ) === count( $segments ) ) {
                    $same = true;
                    foreach ( array_values( $segments ) as $i => $want ) {
                        if ( (string) ( $now[ $i ]['service_variation_id'] ?? '' ) !== (string) ( $want['service_variation_id'] ?? '' ) || (int) ( $now[ $i ]['duration_minutes'] ?? 0 ) !== (int) ( $want['duration_minutes'] ?? 0 ) || (string) ( $now[ $i ]['team_member_id'] ?? '' ) !== (string) ( $want['team_member_id'] ?? '' ) ) {
                            $same = false;
                            break;
                        }
                    }
                    if ( $same ) {
                        return true;
                    }
                }
                return is_wp_error( $response ) ? $response : new WP_Error( 'square_update', implode( ' ', array_filter( array_map( 'strval', wp_list_pluck( (array) $response['errors'], 'detail' ) ) ) ) );
            };
            $result = $put( $new_segments );
            if ( true !== $result ) {
                return new WP_Error( 'square_update', sprintf( /* translators: %s: Square error. */ __( 'Square could not change the order, so nothing was changed. %s', 'yatoon-booking-system' ), $result->get_error_message() ) );
            }
            return static function () use ( $put, $old_clean ) {
                return true === $put( $old_clean );
            };
        }

        // One Square appointment per service: check every one before writing.
        $versions = array();
        foreach ( $plan as $item ) {
            $row_id = (int) $item['row']->id;
            $current = $api->get_booking( $by_row[ $row_id ] );
            if ( is_wp_error( $current ) || empty( $current['booking'] ) ) {
                return new WP_Error( 'square_read', __( 'Could not read this appointment from Square. Nothing was changed.', 'yatoon-booking-system' ) );
            }
            try {
                $square_start = new DateTime( (string) ( $current['booking']['start_at'] ?? '' ) );
            } catch ( Exception $exception ) {
                return $out_of_sync;
            }
            if ( $square_start->getTimestamp() !== $old[ $row_id ]['start']->getTimestamp() ) {
                return $out_of_sync;
            }
        }
        $move = static function ( $square_id, DateTime $to ) use ( $api ) {
            $fresh = $api->get_booking( $square_id );
            $version = ( ! is_wp_error( $fresh ) && isset( $fresh['booking']['version'] ) ) ? (int) $fresh['booking']['version'] : null;
            $response = $api->update_booking( $square_id, array( 'start_at' => $to->format( 'c' ) ), $version );
            if ( ! is_wp_error( $response ) && empty( $response['errors'] ) ) {
                return true;
            }
            $check = $api->get_booking( $square_id );
            if ( ! is_wp_error( $check ) && ! empty( $check['booking']['start_at'] ) ) {
                try {
                    if ( ( new DateTime( $check['booking']['start_at'] ) )->getTimestamp() === $to->getTimestamp() ) {
                        return true;
                    }
                } catch ( Exception $exception ) {
                    unset( $exception );
                }
            }
            return is_wp_error( $response ) ? $response : new WP_Error( 'square_update', implode( ' ', array_filter( array_map( 'strval', wp_list_pluck( (array) $response['errors'], 'detail' ) ) ) ) );
        };
        $done = array();
        $undo = static function () use ( &$done, $move ) {
            $ok = true;
            foreach ( array_reverse( $done ) as $entry ) {
                $ok = ( true === $move( $entry[0], $entry[1] ) ) && $ok;
            }
            return $ok;
        };
        foreach ( $plan as $item ) {
            $row_id = (int) $item['row']->id;
            if ( $item['start']->getTimestamp() === $old[ $row_id ]['start']->getTimestamp() ) {
                continue;
            }
            $result = $move( $by_row[ $row_id ], $item['start'] );
            if ( true !== $result ) {
                $reverted = $undo();
                return new WP_Error( 'square_update', $reverted
                    ? sprintf( /* translators: %s: Square error. */ __( 'Square could not change the order, so nothing was changed. %s', 'yatoon-booking-system' ), $result->get_error_message() )
                    : __( 'Square accepted only part of the new order and could not be changed back. Check this visit in Square, then run a Square sync.', 'yatoon-booking-system' ) );
            }
            $done[] = array( $by_row[ $row_id ], clone $old[ $row_id ]['start'] );
        }
        return $undo;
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

        global $wpdb;
        $table_staff          = $wpdb->prefix . 'yatoon_staff';
        $table_staff_services = $wpdb->prefix . 'yatoon_staff_services';
        $table_options        = $wpdb->prefix . 'yatoon_service_options';
        $table_services       = $wpdb->prefix . 'yatoon_services';

        // Fetch booking profiles from Square
        $profiles_resp = $this->square_api->get_team_member_booking_profiles();
        if (is_wp_error($profiles_resp)) {
            wp_send_json_error(array('message' => sprintf( /* translators: %s: error message. */ __( 'Failed to fetch Square booking profiles: %s', 'yatoon-booking-system' ), $profiles_resp->get_error_message() )));
        }

        $staff_service_map = array(); // square_staff_id => [square_variation_ids]
        if (isset($profiles_resp['team_member_booking_profiles'])) {
            foreach ($profiles_resp['team_member_booking_profiles'] as $profile) {
                if (!empty($profile['is_bookable']) && !empty($profile['team_member_id']) && !empty($profile['service_variation_ids'])) {
                    $staff_service_map[ $profile['team_member_id'] ] = $profile['service_variation_ids'];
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
            if (!empty($square_id) && isset($staff_service_map[ $square_id ]) && !empty($staff_service_map[ $square_id ])) {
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
                        if ($svc_row) {
                            $new_service_ids[] = intval($svc_row->id);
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

            if (!empty($new_service_ids)) {
                yatoon_db_delete($table_staff_services, array('staff_id' => $staff_row->id));
                foreach ($new_service_ids as $svc_id) {
                    yatoon_db_insert($table_staff_services, array(
                        'staff_id'   => $staff_row->id,
                        'service_id' => $svc_id,
                    ), array('%d', '%d'));
                }
                ++$updated;
            } else {
                ++$skipped;
            }
        }

        $note = $preserved ? ' ' . sprintf( /* translators: %d: number of staff members. */ __( 'Preserved existing assignments for %d staff member(s) without explicit Square service data.', 'yatoon-booking-system' ), $preserved ) : '';
        wp_send_json_success(array(
            'message' => sprintf( /* translators: 1: updated, 2: note, 3: skipped */ __( 'Done. Updated %1$d staff member(s) with service assignments.%2$s %3$d skipped.', 'yatoon-booking-system' ), $updated, $note, $skipped ),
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

        $options = yatoon_available_options( $options );

        // Calculate absolute price for each option
        // Also find linked_service_id: if this option's square_id matches a service's square_id,
        // record that service's DB id so the frontend can detect duplicate bookings by ID.
        foreach ($options as $option) {
            foreach ( yatoon_option_group_meta( $option ) as $meta_key => $meta_value ) {
                $option->$meta_key = $meta_value;
            }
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
            'group_settings'              => yatoon_public_option_groups( $service_id ),
        ));
    }
}
