<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit; // Direct access is not allowed.
}


/**
 * Combine one guest's appointment rows for one employee's calendar display.
 * Clones retain component rows so actions never target a synthetic booking.
 *
 * @param array $bookings Normalized calendar rows with service/option names.
 * @return array Display rows; persisted bookings remain untouched.
 */
function yatoon_calendar_group_staff_bookings( $bookings ) {
    $buckets = array();
    foreach ( (array) $bookings as $source ) {
        $row = clone $source;
        $customer = array_map( static function ( $value ) { return strtolower( trim( (string) $value ) ); }, array(
            $row->customer_name ?? '', $row->customer_email ?? '', $row->customer_phone ?? '',
        ) );
        $visit = ! empty( $row->square_booking_id ) ? 'square:' . $row->square_booking_id
            : ( ! empty( $row->group_booking_id ) ? 'group:' . $row->group_booking_id
                : 'legacy:' . ( $row->start_time ?? '' ) );
        if ( ! implode( '', $customer ) ) { $visit = 'booking:' . $row->id; }
        $key = wp_json_encode( array( $visit, (int) ( $row->staff_id ?? 0 ), (int) ( $row->location_id ?? 0 ), $customer ) );
        $buckets[ $key ][] = $row;
    }
    $result = array();
    foreach ( $buckets as $rows ) {
        usort( $rows, static function ( $a, $b ) {
            return strcmp( $a->start_time, $b->start_time )
                ?: ( (int) ( $a->service_order ?? 0 ) <=> (int) ( $b->service_order ?? 0 ) )
                ?: ( (int) $a->id <=> (int) $b->id );
        } );
        $merged = clone $rows[0];
        $labels = array();
        $notes = array();
        $total = 0;
        $end = $merged->end_time;
        $statuses = array();
        $payments = array();
        foreach ( $rows as $row ) {
            $label = trim( (string) ( $row->service_name ?? '' ) ) ?: __( 'Service', 'yatoon-booking-system' );
            $options = trim( (string) ( $row->option_names ?? '' ) );
            if ( '' !== $options && $options !== $label ) { $label .= ' — ' . $options; }
            $labels[] = $label;
            $total += (float) ( $row->total_price ?? 0 );
            $end = max( $end, $row->end_time );
            if ( ! empty( $row->notes ) ) { $notes[] = $row->notes; }
            $statuses[] = $row->status ?? 'pending';
            $payments[] = $row->payment_status ?? 'unpaid';
            if ( empty( $merged->design_image_url ) && ! empty( $row->design_image_url ) ) { $merged->design_image_url = $row->design_image_url; }
        }
        $merged->service_name = implode( ', ', array_unique( $labels ) );
        $merged->end_time = $end;
        $merged->total_price = $total;
        $merged->notes = implode( "\n", array_unique( $notes ) );
        $merged->status = count( array_unique( $statuses ) ) === 1 ? $statuses[0] : 'mixed';
        $merged->payment_status = in_array( 'unpaid', $payments, true ) ? 'unpaid'
            : ( count( array_unique( $payments ) ) === 1 ? $payments[0] : 'mixed' );
        if ( count( $rows ) > 1 ) { $merged->_calendar_rows = $rows; }
        $result[] = $merged;
    }
    usort( $result, static function ( $a, $b ) { return strcmp( $a->start_time, $b->start_time ); } );
    return $result;
}


/** Only explicitly public employee fields may cross the frontend boundary. */
function yatoon_public_staff_record( $member ) {
    $source = (array) $member;
    $allowed = array(
        'id', 'name', 'bio', 'image_url', 'square_id', 'is_any_staff', 'gender',
        'is_active', 'is_bookable', 'duration_minutes', 'default_duration_minutes',
        'duration_min_minutes', 'duration_max_minutes', 'option_durations',
        'price_override', 'avg_rating', 'review_count', 'booking_count',
    );
    if (!class_exists('YATOON_Gender_Preference') || !YATOON_Gender_Preference::enabled()) { unset($source['gender']); }
    return (object) array_intersect_key( $source, array_fill_keys( $allowed, true ) );
}


/**
 * Return the duration of the appointment that was actually booked.
 *
 * Notification code must not use the first service's catalog duration for a
 * multi-service/add-on booking. The persisted start/end boundary is the source
 * of truth and also reflects any duration normalization returned by Square.
 *
 * @param array|object $booking Booking payload or database row.
 * @param object|null  $service Optional fallback service row.
 * @return int Duration in minutes.
 */
function yatoon_effective_booking_duration_minutes( $booking, $service = null ) {
    $get = static function ( $source, $key, $default = '' ) {
        if ( is_array( $source ) ) { return $source[ $key ] ?? $default;
        }
        if ( is_object( $source ) ) { return $source->{$key} ?? $default;
        }
        return $default;
    };

    $start_value = $get( $booking, 'start_time' );
    $end_value   = $get( $booking, 'end_time' );
    if ( $start_value && $end_value ) {
        try {
            $start = new DateTime( $start_value );
            $end   = new DateTime( $end_value );
            $minutes = (int) round( ( $end->getTimestamp() - $start->getTimestamp() ) / 60 );
            if ( $minutes > 0 ) { return $minutes;
            }
        } catch ( Exception $e ) {
            // Fall through to explicit/catalog duration for legacy records.
        }
    }

    $explicit = absint( $get( $booking, 'duration_minutes', 0 ) );
    if ( $explicit > 0 ) { return $explicit;
    }
    return max( 1, absint( is_object( $service ) ? ( $service->duration_minutes ?? 0 ) : 0 ) );
}

/**
 * Classify a Square segment as an option of the current service.
 * A public Nail Art service may follow Builder Gel as a separate service;
 * its name alone must never cause the second local row to be cancelled.
 *
 * @param object|null $option Mapped local option and service names.
 * @param int         $current_service_id Current primary service ID.
 * @return bool
 */
function yatoon_square_segment_is_addon( $option, $current_service_id ) {
    if ( ! $option || ! $current_service_id || intval( $option->service_id ?? 0 ) !== intval( $current_service_id ) ) {
        return false;
    }
    $label = (string) ( $option->option_name ?? '' ) . ' ' . (string) ( $option->service_name ?? '' );
    return 'Add-on' === (string) ( $option->group_name ?? '' )
        || (bool) preg_match( '/(?:custom\s*design|nail\s*art)/i', $label );
}

/**
 * Reconcile all local service rows belonging to one Square booking.
 *
 * A Square booking can contain several sequential appointment segments while
 * Yatoon stores one row per primary service. This maps segment boundaries back
 * to those rows, includes intervening Design/Add-on segments in the preceding
 * service, and updates local start/end/staff values after edits made in Square.
 *
 * @param array $square_booking Square Booking API object.
 * @return int Number of local rows changed.
 */
function yatoon_reconcile_square_booking_segments( $square_booking, $strict = false ) {
    $write = static function( $method, ...$args ) use ( $strict ) {
        $result = yatoon_db_call( $method, $args );
        if ( $strict && false === $result ) { throw new RuntimeException( 'square_segment_' . $method ); } // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception; the message is escaped wherever it is displayed.
        return $result;
    };
    global $wpdb;

    $square_id = sanitize_text_field( (string) ( $square_booking['id'] ?? '' ) );
    $segments  = isset( $square_booking['appointment_segments'] ) && is_array( $square_booking['appointment_segments'] )
        ? array_values( $square_booking['appointment_segments'] )
        : array();
    if ( !$square_id || !$segments || empty( $square_booking['start_at'] ) ) { return 0;
    }

    $bookings_table = $wpdb->prefix . 'yatoon_bookings';
    $options_table  = $wpdb->prefix . 'yatoon_service_options';
    $services_table = $wpdb->prefix . 'yatoon_services';
    $links_table    = $wpdb->prefix . 'yatoon_booking_options';
    $staff_table    = $wpdb->prefix . 'yatoon_staff';

    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
    $rows = yatoon_db_get_results( $wpdb->prepare(
        "SELECT id, service_id, staff_id, start_time, end_time, service_order,
                status, group_booking_id, customer_name, customer_email,
                customer_phone, notes, payment_status
         FROM {$bookings_table}
         WHERE square_booking_id = %s
           AND status NOT IN ('cancelled','cancelled_by_customer','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','DECLINED')
         ORDER BY service_order ASC, start_time ASC, id ASC",
        $square_id
    ) );
    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    if ( !$rows ) { return 0;
    }

    try {
        $cursor = new DateTime( $square_booking['start_at'] );
        $cursor->setTimezone( yatoon_timezone( yatoon_location_id_for_external( $square_booking['location_id'] ?? '' ) ?: null, 'square' ) );
    } catch ( Exception $e ) {
        return 0;
    }

    // Work out the TRUE set of groups this Square booking should have locally,
    // independent of how many rows currently exist: walk every segment in
    // order and start a new group whenever the staff member changes or a new
    // (non Add-on) main service begins, folding intervening Design/Add-on
    // segments into the group they belong to. This is authoritative - it
    // doesn't depend on guessing boundaries from whatever rows happen to
    // exist already, which is what made the previous version of this
    // function silently swallow a second staff member's segment into the
    // first staff member's row instead of ever noticing it was missing.
    $groups  = array();
    $current = null;
    foreach ( $segments as $seg_item ) {
        $seg_var  = (string) ( $seg_item['service_variation_id'] ?? '' );
        $seg_team = (string) ( $seg_item['team_member_id'] ?? '' );
        $seg_dur  = max( 0, intval( $seg_item['duration_minutes'] ?? 0 ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $seg_opt  = $seg_var ? yatoon_db_get_row( $wpdb->prepare(
            "SELECT o.id, o.service_id, o.duration_minutes, o.group_name, o.name AS option_name,
                    s.name AS service_name
             FROM {$options_table} o
             LEFT JOIN {$services_table} s ON s.id = o.service_id
             WHERE o.square_id = %s LIMIT 1", $seg_var
        ) ) : null;
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // Only an option mapped to this primary service can be folded into
        // it. A separately bookable Design/Nail Art service starts a new row.
        $is_addon = yatoon_square_segment_is_addon( $seg_opt, $current['service_id'] ?? 0 );
        if ( $seg_dur <= 0 ) { $seg_dur = $seg_opt ? intval( $seg_opt->duration_minutes ) : 0;
        }

        $starts_new_group = ( $current === null ) || ( $current['team_member_id'] !== $seg_team ) || ! $is_addon;
        if ( $starts_new_group ) {
            if ( $current !== null ) { $groups[] = $current;
            }
            $current = array(
                'team_member_id' => $seg_team,
                'service_id'     => $seg_opt ? intval( $seg_opt->service_id ) : 0,
                'duration'       => $seg_dur,
                'option_ids'     => $seg_opt ? array( intval( $seg_opt->id ) ) : array(),
                'fully_mapped'   => (bool) $seg_opt,
            );
        } else {
            $current['duration'] += $seg_dur;
            if ( $seg_opt ) { $current['option_ids'][] = intval( $seg_opt->id );
            } else { $current['fully_mapped'] = false;
            }
        }
    }
    if ( $current !== null ) { $groups[] = $current;
    }
    if ( empty( $groups ) ) { return 0;
    }

    // Older reconciliation could cancel a real second service after folding
    // every Nail Art segment into the first. Reuse those cancelled rows when
    // the live Square segments map to the same ordered services; backfilling
    // instead would create a duplicate local appointment.
    $square_status = strtoupper( (string) ( $square_booking['status'] ?? '' ) );
    if ( in_array( $square_status, array( 'ACCEPTED', 'PENDING' ), true ) ) {
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is built from the trusted WordPress prefix.
        $all_rows = yatoon_db_get_results( $wpdb->prepare(
            "SELECT id, service_id, staff_id, start_time, end_time, service_order,
                    status, group_booking_id, customer_name, customer_email,
                    customer_phone, notes, payment_status
             FROM {$bookings_table}
             WHERE square_booking_id = %s
             ORDER BY service_order ASC, start_time ASC, id ASC",
            $square_id
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( count( (array) $all_rows ) === count( $groups ) ) {
            $same_services = true;
            foreach ( $groups as $position => $group ) {
                if ( ! $group['service_id'] || intval( $all_rows[ $position ]->service_id ) !== intval( $group['service_id'] ) ) {
                    $same_services = false;
                    break;
                }
            }
            if ( $same_services ) {
                $rows = $all_rows;
            }
        }
    }

    // Turn each group's duration into a concrete start/end time by walking
    // the shared cursor forward group by group, in order.
    foreach ( $groups as &$group ) {
        $group['start'] = clone $cursor;
        $duration       = max( 1, intval( $group['duration'] ) );
        $group['end']   = ( clone $group['start'] )->modify( "+{$duration} minutes" );
        $cursor         = clone $group['end'];
    }
    unset( $group );

    // Existing rows and computed groups are both already ordered the same
    // way (creation/segment order), so match them 1:1 by position: update
    // whichever rows already exist, then backfill any leftover groups that
    // don't have a row yet (e.g. a second staff member's portion that never
    // got synced).
    $changed  = 0;
    $row_count   = count( $rows );
    $group_count = count( $groups );
    $match_count = min( $row_count, $group_count );

    $group_booking_id = '';
    foreach ( $rows as $existing_row ) {
        if ( ! empty( $existing_row->group_booking_id ) ) { $group_booking_id = $existing_row->group_booking_id;
break; }
    }
    if ( ! $group_booking_id ) { $group_booking_id = wp_generate_uuid4();
    }

    for ( $i = 0; $i < $match_count; $i++ ) {
        $row   = $rows[ $i ];
        $group = $groups[ $i ];

        $update = array(
            'start_time' => $group['start']->format( 'Y-m-d H:i:s' ),
            'end_time'   => $group['end']->format( 'Y-m-d H:i:s' ),
            'booking_timezone' => yatoon_timezone_string( yatoon_location_id_for_external( $square_booking['location_id'] ?? '' ) ?: null, 'square' ),
            'updated_at' => current_time( 'mysql' ),
        );
        if ( $group['service_id'] ) { $update['service_id'] = intval( $group['service_id'] );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }
        if ( $group['team_member_id'] ) {
            $staff_id = yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$staff_table} WHERE square_id = %s LIMIT 1", $group['team_member_id'] ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( $staff_id ) { $update['staff_id'] = intval( $staff_id );
            }
        }
        if ( empty( $row->group_booking_id ) ) { $update['group_booking_id'] = $group_booking_id;
        }
        if ( ! yatoon_status_occupies_slot( $row->status ) && in_array( $square_status, array( 'ACCEPTED', 'PENDING' ), true ) ) {
            $update['status'] = 'ACCEPTED' === $square_status ? 'confirmed' : 'pending';
        }

        if ( $update['start_time'] !== $row->start_time
            || $update['end_time'] !== $row->end_time
            || ( isset( $update['service_id'] ) && intval( $update['service_id'] ) !== intval( $row->service_id ) )
            || ( isset( $update['staff_id'] ) && intval( $update['staff_id'] ) !== intval( $row->staff_id ) )
            || isset( $update['group_booking_id'] )
            || isset( $update['status'] ) ) {
            $write( 'update', $bookings_table, $update, array( 'id' => $row->id ) );
            // A row that just joined a group keeps its order (and invoice) under the group's key.
            if ( isset( $update['group_booking_id'] ) ) { if ( class_exists( 'YATOON_Commerce' ) && method_exists( 'YATOON_Commerce', 'align_order_key' ) ) { YATOON_Commerce::align_order_key( (int) $row->id ); } }
            ++$changed;
        }

        // Square is authoritative here. Replace stale links as well as adding
        // new ones; merely appending left an old Gel/Builder variation first
        // in the list after Square had changed it to Dipping Powder, so the
        // customer change screen selected the wrong service. Only do an exact
        // replacement when every segment was mapped locally.
        if ( ! empty( $group['fully_mapped'] ) ) {
            $desired_ids  = array_values( array_unique( array_filter( array_map( 'absint', $group['option_ids'] ) ) ) );
            // Square cannot describe local-only extras on older appointments.
            // Keep these selections when repairing times/statuses.
            $local_extras = yatoon_db_get_col( $wpdb->prepare(
                "SELECT o.id FROM {$links_table} l INNER JOIN {$options_table} o ON o.id=l.option_id WHERE l.booking_id=%d AND o.group_name='Add-on' AND (o.square_id IS NULL OR o.square_id='')",
                $row->id
            ) );
            $desired_ids = array_values( array_unique( array_merge( $desired_ids, array_map( 'intval', (array) $local_extras ) ) ) );
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $existing_ids = array_map( 'absint', (array) yatoon_db_get_col( $wpdb->prepare(
                "SELECT option_id FROM {$links_table} WHERE booking_id = %d ORDER BY id ASC",
                $row->id
            ) ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            foreach ( array_diff( $existing_ids, $desired_ids ) as $option_id ) {
                $write( 'delete', $links_table, array( 'booking_id' => $row->id, 'option_id' => $option_id ), array( '%d', '%d' ) );
            }
            foreach ( array_diff( $desired_ids, $existing_ids ) as $option_id ) {
                $write( 'insert', $links_table, array( 'booking_id' => $row->id, 'option_id' => $option_id ), array( '%d', '%d' ) );
            }
        }
    }

    // Backfill: more groups than we have rows for - most commonly a
    // multi-staff visit (one guest getting a service from staff A, then a
    // different service from staff B) where only the first staff member's
    // portion was ever synced locally. Create the missing row(s) now instead
    // of silently leaving that staff member's calendar without the visit.
    if ( $group_count > $row_count ) {
        $template   = $rows[0];
        $next_order = 0;
        foreach ( $rows as $existing_row ) {
            $next_order = max( $next_order, intval( $existing_row->service_order ) + 1 );
        }

        for ( $i = $row_count; $i < $group_count; $i++ ) {
            $group    = $groups[ $i ];
            if ( ! $group['service_id'] ) { continue; // Unmapped variation - can't place it safely.
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            }
            $staff_id = $group['team_member_id'] ? yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$staff_table} WHERE square_id = %s LIMIT 1", $group['team_member_id'] ) ) : 0;
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( ! $staff_id ) { continue; // Can't place it without a matching local staff record.
            }

            $insert = array(
                'square_booking_id' => $square_id,
                'customer_name'     => $template->customer_name,
                'customer_email'    => $template->customer_email,
                'customer_phone'    => $template->customer_phone,
                'status'            => $template->status,
                'notes'             => $template->notes,
                'payment_status'    => $template->payment_status,
                'service_id'        => $group['service_id'],
                'staff_id'          => intval( $staff_id ),
                'location_id'       => yatoon_location_id_for_external( $square_booking['location_id'] ?? '' ) ?: null,
                'booking_timezone'  => yatoon_timezone_string( yatoon_location_id_for_external( $square_booking['location_id'] ?? '' ) ?: null, 'square' ),
                'start_time'        => $group['start']->format( 'Y-m-d H:i:s' ),
                'end_time'          => $group['end']->format( 'Y-m-d H:i:s' ),
                'square_synced'     => 1,
                'total_price'       => 0,
                'group_booking_id'  => $group_booking_id,
                'service_order'     => $next_order,
            ) + YATOON_Service_Pricing::square_import_fields();
            $write( 'insert', $bookings_table, $insert );
            $new_id = $wpdb->insert_id;
            ++$next_order;
            if ( $new_id ) {
                foreach ( array_unique( $group['option_ids'] ) as $option_id ) {
                    $write( 'insert', $links_table, array( 'booking_id' => $new_id, 'option_id' => $option_id ) );
                }
                ++$changed;
            }
        }
    }

    // Square is authoritative for a synced booking. Older Change Services
    // builds could reconcile a newly added segment and then insert it locally
    // a second time. Cancel any unmatched active local rows so those historical
    // duplicates disappear on the next refresh without deleting audit data.
    if ( $row_count > $group_count ) {
        for ( $i = $group_count; $i < $row_count; $i++ ) {
            $extra = $rows[ $i ];
            $write( 'update',
                $bookings_table,
                array( 'status' => 'cancelled', 'updated_at' => current_time( 'mysql' ) ),
                array( 'id' => absint( $extra->id ) ),
                array( '%s', '%s' ),
                array( '%d' )
            );
            ++$changed;
        }
    }

    return $changed;
}
/**
 * Shared runtime contract for every Yatoon Booking package.
 */

if ( !function_exists( 'yatoon_db_call' ) ) {
    function yatoon_db_call( $method, $args ) {
        global $wpdb;
        $allowed = array( 'get_var', 'get_row', 'get_results', 'get_col', 'query', 'insert', 'update', 'delete', 'replace' );
        if ( !in_array( $method, $allowed, true ) ) {
            return null;
        }
        $write = in_array( $method, array( 'insert', 'update', 'delete', 'replace' ), true )
            || ( 'query' === $method && preg_match( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE|CREATE)\b/i', (string) ( $args[0] ?? '' ) ) );
        if ( $write && class_exists( 'YATOON_Reliability' ) && YATOON_Reliability::maintenance_busy() ) {
            $wpdb->last_error = 'Yatoon restore is in progress'; return false;
        }
        if ( in_array( $method, array( 'insert', 'update', 'replace' ), true ) && ( $args[0] ?? '' ) === $wpdb->prefix . 'yatoon_staff' && class_exists( 'YATOON_License' ) ) {
            $data = (array) ( $args[1] ?? array() );
            if ( ( 'update' !== $method || array_key_exists( 'is_active', $data ) ) && ! YATOON_License::can_create_staff( $data['is_active'] ?? 1, 'update' === $method ? absint( $args[2]['id'] ?? 0 ) : 0 ) ) {
                $wpdb->last_error = 'Yatoon active staff limit reached'; return false;
            }
        }
        if ( class_exists( 'YATOON_Gender_Preference' ) && ! YATOON_Gender_Preference::guard_write( $method, $args ) ) {
            $wpdb->last_error = 'The employee does not match the customer technician preference'; return false;
        }
        $result = call_user_func_array( array( $wpdb, $method ), $args );
        // History is cached per customer. Counts/MAX(id) cannot detect an edit,
        // cancellation or merge, especially several writes in the same second.
        if ( $write && false !== $result && $result > 0 && class_exists( 'YATOON_Staff_Portal' )
            && preg_match( '/\b' . preg_quote( $wpdb->prefix, '/' ) . 'yatoon_(?:bookings|clients|client_merges)\b/i', (string) ( $args[0] ?? '' ) ) ) {
            YATOON_Staff_Portal::invalidate_history_cache();
        }
        return $result;
    }
}

if ( !function_exists( 'yatoon_db_get_var' ) ) {
    function yatoon_db_get_var() {
 return yatoon_db_call( 'get_var', func_get_args() ); }
    function yatoon_db_get_row() {
 return yatoon_db_call( 'get_row', func_get_args() ); }
    function yatoon_db_get_results() {
 return yatoon_db_call( 'get_results', func_get_args() ); }
    function yatoon_db_get_col() {
 return yatoon_db_call( 'get_col', func_get_args() ); }
    function yatoon_db_query() {
 return yatoon_db_call( 'query', func_get_args() ); }
    function yatoon_db_insert() {
        global $wpdb;
        $args = func_get_args();
        if ( isset( $args[0], $args[1] ) && $args[0] === $wpdb->prefix . 'yatoon_bookings' && is_array( $args[1] ) ) {
            $added_formats = 0;
            if ( ! array_key_exists( 'created_at', $args[1] ) ) {
                $args[1]['created_at'] = current_time( 'mysql' );
                ++$added_formats;
            }
            if ( ! array_key_exists( 'created_at_gmt', $args[1] ) ) {
                $args[1]['created_at_gmt'] = current_time( 'mysql', true );
                ++$added_formats;
            }
            if ( $added_formats && isset( $args[2] ) && is_array( $args[2] ) ) {
                $args[2] = array_merge( $args[2], array_fill( 0, $added_formats, '%s' ) );
            }
        }
        return yatoon_db_call( 'insert', $args );
    }
    function yatoon_db_update() {
 return yatoon_db_call( 'update', func_get_args() ); }
    function yatoon_db_delete() {
 return yatoon_db_call( 'delete', func_get_args() ); }
    function yatoon_db_replace() {
 return yatoon_db_call( 'replace', func_get_args() ); }
}

/**
 * Resolve one client row id from the contact details a caller supplied.
 *
 * 4.7.6 dropped the UNIQUE index on clients.customer_phone: a household, a
 * couple or a parent booking for a child legitimately share one number, and
 * phone-less imports all stored ''. A phone number is therefore an identity
 * *hint*, never a key. Every lookup that used to lean on the old constraint
 * must go through this resolver so it cannot silently pick an arbitrary
 * sibling row.
 *
 * Order of trust: an exact email match wins. Phone is consulted only when it
 * resolves to exactly one client; an ambiguous number returns 0 so the caller
 * can create a fresh record or ask a human, rather than mutating the wrong
 * customer's balance or history.
 *
 * @since 4.7.6
 * @param string $email Customer email, may be empty.
 * @param string $phone Customer phone as entered, may be empty.
 * @return int Client id, or 0 when unresolved or ambiguous.
 */
if ( ! function_exists( 'yatoon_resolve_client_id' ) ) {
    function yatoon_resolve_client_id( $email, $phone ) {
        global $wpdb;

        $email = sanitize_email( (string) $email );
        $phone = trim( sanitize_text_field( (string) $phone ) );
        $table = $wpdb->prefix . 'yatoon_clients';
        if ( class_exists( 'YATOON_Client_Merge' ) ) {
            $resolved = YATOON_Client_Merge::resolve( $email, $phone );
            if ( null !== $resolved ) { return $resolved; }
        }


        if ( '' !== $email ) {
            $email_ids = (array) yatoon_db_get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE LOWER(customer_email)=LOWER(%s) ORDER BY id ASC LIMIT 2", $email ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            if ( $email_ids ) { return 1 === count( $email_ids ) ? (int) $email_ids[0] : 0; }
        }

        if ( '' === $phone ) {
            return 0;
        }

        // Two rows is all we need to know the number is shared.
        $ids = (array) yatoon_db_get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE customer_phone=%s ORDER BY id ASC LIMIT 2", $phone ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        if ( $ids ) { return ( 1 === count( $ids ) ) ? (int) $ids[0] : 0; }
        // Square exports use E.164. Existing bookings often keep national formatting.
        if ( class_exists( 'YATOON_Loyalty_Migration' ) ) {
            $normalized = YATOON_Loyalty_Migration::phone( $phone, get_option( 'yatoon_loyalty_phone_country', '1' ) );
            if ( ! $normalized ) { return 0; }
            $matches = array();
            foreach ( (array) $wpdb->get_results( "SELECT id,customer_phone FROM {$table}" ) as $client ) {
                if ( YATOON_Loyalty_Migration::phone( $client->customer_phone, get_option( 'yatoon_loyalty_phone_country', '1' ) ) === $normalized ) { $matches[] = $client->id; }
            }
            return 1 === count( $matches ) ? absint( $matches[0] ) : 0;
        }
        return 0;
    }
}

/**
 * Resolve the business location attached to the current booking request.
 *
 * @param int|string|null $location_id Yatoon location id/slug. Null reads the request.
 * @return object|null
 */
if ( ! function_exists( 'yatoon_booking_location' ) ) {
    function yatoon_booking_location( $location_id = null ) {
        if ( null === $location_id ) {
            $location_id = isset( $_REQUEST['yatoon_location_id'] ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only location preselection for building the response, not a state change.
                ? sanitize_text_field( wp_unslash( (string) $_REQUEST['yatoon_location_id'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only value or an externally-authenticated webhook/token endpoint where WP nonces do not apply; verified in the 2026-09 security audit.
                : '';
        }
        if ( '' === (string) $location_id || ! class_exists( 'YATOON_Locations' ) ) {
            return null;
        }
        return YATOON_Locations::resolve( $location_id );
    }
}

/** Return the selected external location id without falling back to browser data. */
if ( ! function_exists( 'yatoon_external_location_id' ) ) {
    function yatoon_external_location_id( $location_id = null, $platform = null ) {
        $platform = $platform ?: (string) get_option( 'yatoon_active_platform', 'local' );
        if ( ! in_array( $platform, array( 'local', 'square', 'vagaro' ), true ) ) { $platform = 'local';
        }
        $location = yatoon_booking_location( $location_id );
        if ( 'square' === $platform ) {
            return $location && ! empty( $location->square_id )
                ? (string) $location->square_id
                : (string) get_option( 'yatoon_square_location_id', '' );
        }
        return '';
    }
}

/** Map a Square Location id back to its Yatoon location row. */
if ( ! function_exists( 'yatoon_location_id_for_external' ) ) {
    function yatoon_location_id_for_external( $external_location_id ) {
        if ( ! $external_location_id || ! class_exists( 'YATOON_Locations' ) ) { return 0;
        }
        foreach ( (array) YATOON_Locations::get_all( true ) as $location ) {
            if ( (string) ( $location->square_id ?? '' ) === (string) $external_location_id ) {
                return (int) $location->id;
            }
        }
        return 0;
    }
}

/**
 * The authoritative booking timezone, as a DateTimeZone.
 *
 * Every date/time calculation in this plugin MUST go through this (or
 * yatoon_timezone_string()). Do not call get_option( 'timezone_string' )
 * directly:
 *
 *   WordPress stores the timezone in one of two mutually exclusive ways.
 *   If the admin picked a city ("Asia/Shanghai") it lives in the
 *   timezone_string option. If they picked a raw UTC offset ("UTC+8") then
 *   timezone_string is an EMPTY STRING and the real value lives in
 *   gmt_offset. Code that does `get_option('timezone_string') ?: 'Some/Zone'`
 *   silently runs the entire availability engine in the wrong timezone on
 *   every offset-configured site.
 *
 * wp_timezone() handles both cases and never returns an empty value, so
 * there is no fallback zone here by design -- a hardcoded fallback is what
 * caused the bug this helper exists to prevent.
 *
 * @since 4.4.3
 * @return DateTimeZone
 */
if ( !function_exists( 'yatoon_timezone' ) ) {
    function yatoon_timezone( $location_id = null, $platform = null ) {
        $platform = $platform ?: (string) get_option( 'yatoon_active_platform', 'local' );
        if ( ! in_array( $platform, array( 'local', 'square', 'vagaro' ), true ) ) { $platform = 'local';
        }
        $location = yatoon_booking_location( $location_id );

        // An explicitly configured Yatoon location always describes the
        // calendar being rendered, regardless of where WordPress is hosted.
        if ( $location && ! empty( $location->timezone ) ) {
            try {
                return new DateTimeZone( (string) $location->timezone );
            } catch ( Exception $exception ) {
                // Fall through to the connected platform / WordPress setting.
            }
        }

        if ( 'square' === $platform && class_exists( 'YATOON_Square_API' ) ) {
            $square_location_id = yatoon_external_location_id( $location_id, 'square' );
            if ( $square_location_id ) {
                $square = new YATOON_Square_API( $square_location_id );
                if ( method_exists( $square, 'get_location_timezone' ) ) {
                    $timezone = $square->get_location_timezone();
                    if ( is_string( $timezone ) && '' !== $timezone ) {
                        try {
                            return new DateTimeZone( $timezone );
                        } catch ( Exception $exception ) {
                            // Invalid remote data must never break booking.
                        }
                    }
                }
            }
        }

        if ( 'vagaro' === $platform ) {
            $vagaro_timezone = trim( (string) get_option( 'yatoon_vagaro_timezone', '' ) );
            if ( $vagaro_timezone ) {
                try {
                    return new DateTimeZone( $vagaro_timezone );
                } catch ( Exception $exception ) {
                    // Fall through.
                }
            }
        }

        return wp_timezone();
    }
}

/**
 * The site's booking timezone as a string.
 *
 * Returns either an Olson identifier ("Asia/Shanghai") or a fixed offset
 * ("+08:00"), both of which DateTimeZone accepts.
 *
 * @since 4.4.3
 * @return string
 */
if ( !function_exists( 'yatoon_timezone_string' ) ) {
    function yatoon_timezone_string( $location_id = null, $platform = null ) {
        return yatoon_timezone( $location_id, $platform )->getName();
    }
}

/**
 * Format a site-local datetime string for display.
 *
 * Booking timestamps (start_time, created_at on our own tables, etc.) are
 * stored as 'Y-m-d H:i:s' in SITE LOCAL time. Two things used to go wrong when
 * printing them:
 *
 *   1. date() formats using PHP's default timezone. WordPress sets that to
 *      UTC, so a 2pm appointment printed as 2pm only by coincidence on UTC
 *      sites and was silently correct-looking everywhere else because the
 *      string was already local -- but any arithmetic around it was not.
 *   2. date() never translates. "March" stayed "March" on a Spanish site.
 *
 * The naive fix, wp_date( $format, strtotime( $local_string ) ), is WORSE:
 * strtotime() parses the string in PHP's default zone (UTC) and wp_date()
 * then converts to site time, shifting the value by the site's offset. This
 * helper parses in the site zone first, so there is exactly one conversion.
 *
 * @since 4.4.3
 * @param string $format   PHP date format.
 * @param string $datetime Site-local 'Y-m-d H:i:s' (or anything DateTime parses).
 * @param string $fallback Returned when $datetime is empty or unparseable.
 * @return string
 */
if ( !function_exists( 'yatoon_format_local' ) ) {
    function yatoon_format_local( $format, $datetime, $fallback = '-' ) {
        $datetime = trim( (string) $datetime );
        if ( '' === $datetime || '0000-00-00 00:00:00' === $datetime ) {
            return $fallback;
        }
        try {
            $dt = new DateTime( $datetime, yatoon_timezone() );
        } catch ( Exception $e ) {
            return $fallback;
        }
        return wp_date( $format, $dt->getTimestamp() );
    }
}

/** Convert a site-local database datetime to Unix time without a UTC shift. */
if ( ! function_exists( 'yatoon_local_datetime_timestamp' ) ) {
function yatoon_local_datetime_timestamp( $datetime ) {
        $datetime = trim( (string) $datetime );
        if ( '' === $datetime || '0000-00-00 00:00:00' === $datetime ) { return false;
        }
        try {
            return ( new DateTimeImmutable( $datetime, yatoon_timezone() ) )->getTimestamp();
        } catch ( Exception $exception ) {
            return false;
        }
    }
}

/**
 * Is this a real calendar date in Y-m-d form?
 *
 * '/^\d{4}-\d{2}-\d{2}$/' happily accepts 2026-02-31 and 2026-13-01. Every
 * consumer of a validated date here goes on to build a DateTime from it, and
 * DateTime does not reject those - it rolls them forward, so a request about
 * 31 February is silently answered about 3 March. checkdate() is the missing
 * half of the check.
 *
 * @since 4.7.2
 * @param mixed $value Candidate date string.
 * @return bool
 */
if ( ! function_exists( 'yatoon_bump_availability_generation' ) ) {
    /**
     * Make every cached "available times" answer stale (4.9.0).
     *
     * Availability answers are kept for a short time so the calendar feels
     * instant. Anything that creates, moves or cancels an appointment calls this,
     * including Square webhooks for changes made on the Square POS, so those
     * changes show in the time list on the next request.
     *
     * @return void
     */
    function yatoon_bump_availability_generation() {
        update_option( 'yatoon_avail_gen', (int) get_option( 'yatoon_avail_gen', 0 ) + 1, false );
    }
}

if ( ! function_exists( 'yatoon_is_valid_date' ) ) {
    function yatoon_is_valid_date( $value ) {
        if ( ! is_string( $value ) && ! is_numeric( $value ) ) {
            return false;
        }
        if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', (string) $value, $parts ) ) {
            return false;
        }
        return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
    }
}

/**
 * Can this appointment be cancelled, rescheduled or re-scoped by the customer?
 *
 * Vagaro has no public write API for an existing appointment, so the cancel,
 * reschedule and change-service endpoints all refuse a Vagaro-backed row. That
 * refusal is correct, but it used to arrive only AFTER the customer had found
 * the button, opened the panel, picked a new time and pressed Confirm. This
 * helper exists so the UI can make the same decision the endpoint will, and
 * hide the button instead of promising something that ends in an error.
 *
 * A locally created booking on a Vagaro site has no external id and stays
 * fully self-serviceable; only rows that actually live in Vagaro are blocked.
 *
 * @since 4.7.2
 * @param object|array|null $booking  Booking row, or null to ask about the platform alone.
 * @param string|null       $platform Active platform; read from options when omitted.
 * @return bool True when online self-service must be withheld.
 */
if ( ! function_exists( 'yatoon_external_selfservice_blocked' ) ) {
    function yatoon_external_selfservice_blocked( $booking = null, $platform = null ) {
        if ( null === $platform ) {
            $platform = (string) get_option( 'yatoon_active_platform', get_option( 'yatoon_booking_platform', 'local' ) );
        }
        if ( 'vagaro' !== sanitize_key( (string) $platform ) ) {
            return false;
        }
        if ( null === $booking ) {
            return true;
        }
        if ( is_array( $booking ) ) {
            $external_id = $booking['square_booking_id'] ?? ( $booking['external_id'] ?? '' );
        } elseif ( is_object( $booking ) ) {
            $external_id = $booking->square_booking_id ?? ( $booking->external_id ?? '' );
        } else {
            $external_id = (string) $booking;
        }
        return '' !== trim( (string) $external_id );
    }
}

/**
 * The sentence shown where a Vagaro appointment's self-service buttons would be.
 *
 * @since 4.7.2
 * @return string
 */
if ( ! function_exists( 'yatoon_external_selfservice_notice' ) ) {
    function yatoon_external_selfservice_notice() {
        $phone = trim( (string) get_option( 'yatoon_contact_phone', '' ) );
        $text  = __( 'This appointment is managed by our booking system and cannot be changed online. Please contact us to reschedule or cancel.', 'yatoon-booking-system' );
        if ( '' !== $phone ) {
            /* translators: %s: business phone number. */
            $text .= ' ' . sprintf( __( 'Call us at %s.', 'yatoon-booking-system' ), $phone );
        }
        return $text;
    }
}

require_once __DIR__ . '/class-yatoon-booking-payment-history.php';

/**
 * Booking statuses that do NOT occupy a slot on a staff member's calendar.
 *
 * Historically this list was copy-pasted into roughly a dozen SQL strings,
 * which meant adding a status meant finding every copy. Anything not in this
 * list is treated as occupying the slot.
 *
 * @since 4.4.3
 * @return string[]
 */
if ( !function_exists( 'yatoon_non_occupying_statuses' ) ) {
    function yatoon_non_occupying_statuses() {
        return array(
            'cancelled',
            'cancelled_by_customer',
            'CANCELLED_BY_CUSTOMER',
            'CANCELLED_BY_SELLER',
            'DECLINED',
            'no_show',
        );
    }
}

/**
 * Whether a booking status occupies its slot.
 *
 * @since 4.4.3
 * @param string $status
 * @return bool
 */
if ( !function_exists( 'yatoon_status_occupies_slot' ) ) {
    function yatoon_status_occupies_slot( $status ) {
        $status = (string) $status;
        foreach ( yatoon_non_occupying_statuses() as $free ) {
            if ( 0 === strcasecmp( $status, $free ) ) {
                return false;
            }
        }
        return true;
    }
}

/**
 * Whether the last $wpdb error was a duplicate-key violation.
 *
 * Used to turn a slot_guard collision into a friendly "that slot was just
 * taken" message instead of a generic failure.
 *
 * @since 4.4.3
 * @return bool
 */
if ( !function_exists( 'yatoon_last_error_is_duplicate_key' ) ) {
    function yatoon_last_error_is_duplicate_key() {
        global $wpdb;
        $error = isset( $wpdb->last_error ) ? (string) $wpdb->last_error : '';
        if ( '' === $error ) {
            return false;
        }
        return ( false !== stripos( $error, 'duplicate entry' ) )
            || ( false !== stripos( $error, 'slot_guard' ) );
    }
}

if ( !function_exists( 'yatoon_should_run_schema_migration' ) ) {
    function yatoon_should_run_schema_migration( $installed_version, $target_version ) {
        return !version_compare( (string) $installed_version, (string) $target_version, '>=' );
    }
}

if ( !function_exists( 'yatoon_booking_required_column_definitions' ) ) {
	/**
	 * Columns required by current booking write/read paths beyond the original base table.
	 *
	 * Activation, versioned migration, completion checks, and same-version repair all
	 * consume this single manifest so a newly added field cannot be silently omitted
	 * from one of those paths.
	 */
	function yatoon_booking_required_column_definitions() {
		return array(
			'client_reference'       => "varchar(64) DEFAULT '' AFTER square_booking_id",
			'virtual_provider'       => 'varchar(20) DEFAULT NULL AFTER google_event_id',
			'virtual_meeting_id'     => 'varchar(255) DEFAULT NULL AFTER virtual_provider',
			'virtual_meeting_url'    => 'text DEFAULT NULL AFTER virtual_meeting_id',
			'consent_accepted'       => 'tinyint(1) DEFAULT 0 AFTER google_event_id',
			'consent_signature'      => 'varchar(255) DEFAULT NULL AFTER consent_accepted',
			'consent_signed_at'      => 'datetime DEFAULT NULL AFTER consent_signature',
			'consent_text_snapshot'  => 'text DEFAULT NULL AFTER consent_signed_at',
			'policy_acknowledged'    => 'tinyint(1) DEFAULT 0 AFTER consent_text_snapshot',
			'policy_acknowledged_at' => 'datetime DEFAULT NULL AFTER policy_acknowledged',
			'policy_text_snapshot'   => 'text DEFAULT NULL AFTER policy_acknowledged_at',
			'payment_status'         => "varchar(30) DEFAULT 'unpaid' AFTER policy_text_snapshot",
			'payment_note'           => 'text DEFAULT NULL AFTER payment_status',
			'payment_updated_at'     => 'datetime DEFAULT NULL AFTER payment_note',
			'design_attachment_id'   => 'bigint(20) DEFAULT NULL AFTER notes',
			'design_image_url'       => 'varchar(500) DEFAULT NULL AFTER design_attachment_id',
			'design_upload_token'    => 'varchar(64) DEFAULT NULL AFTER design_image_url',
			'manage_token'           => 'varchar(64) DEFAULT NULL AFTER payment_updated_at',
			'manage_token_expires'   => 'datetime DEFAULT NULL AFTER manage_token',
			'deposit_amount'         => 'decimal(10,2) DEFAULT NULL AFTER manage_token_expires',
			'deposit_paid'           => 'tinyint(1) DEFAULT 0 AFTER deposit_amount',
			'deposit_intent_id'      => 'varchar(255) DEFAULT NULL AFTER deposit_paid',
			'reminder_sent'          => 'tinyint(1) DEFAULT 0 AFTER deposit_intent_id',
			'review_requested'       => 'tinyint(1) DEFAULT 0 AFTER reminder_sent',
			'client_timezone'        => 'varchar(100) DEFAULT NULL AFTER customer_phone',
			'booking_timezone'       => 'varchar(100) DEFAULT NULL AFTER client_timezone',
			'location_id'            => 'bigint(20) DEFAULT NULL AFTER booking_timezone',
			'created_at_gmt'         => 'datetime DEFAULT NULL AFTER created_at',
			// Who this segment is for within a group visit. Empty (or "Me")
			// is the person who booked; anything else is a guest they brought.
			// Without it a two-person visit came back from the database as two
			// indistinguishable services, so the manage page and the
			// notification emails could not say whose was whose.
			'guest_label'            => "varchar(60) NOT NULL DEFAULT '' AFTER customer_phone",
		);
	}
}

if ( !function_exists( 'yatoon_main_schema_migration_complete' ) ) {
    /**
     * Verify the schema owned by yatoon_run_migrations().
     *
     * The version option is a completion marker, not an attempt marker. Keep
     * this manifest independent from wpdb so failed-migration behaviour can be
     * regression tested without a database.
     */
    function yatoon_main_schema_migration_complete( $table_exists, $column_exists ) {
        if ( !is_callable( $table_exists ) || !is_callable( $column_exists ) ) {
            return false;
        }

        $required = array(
            'yatoon_service_options' => array('group_name', 'square_version'),
            'yatoon_bookings'        => array_keys( yatoon_booking_required_column_definitions() ),
            'yatoon_services'        => array(
                'require_policy', 'require_consent', 'allow_staff_select',
                'allow_design_upload', 'buffer_before_min', 'processing_time_min', 'cleanup_time_min', 'buffer_after_min',
                'min_lead_time_min', 'image_url', 'estimated_cost', 'is_addon_only',
            ),
            'yatoon_staff'           => array('calendar_color', 'portal_role'),
            'yatoon_staff_time_off_requests' => array('id', 'staff_id', 'start_at', 'end_at', 'status'),
            'yatoon_clients'         => array('id', 'preferences'),
            'yatoon_waitlist'        => array('location_id', 'notified_at', 'matched_date', 'matched_time', 'matched_start_at', 'claim_token', 'claim_expires_at', 'claim_status'),
            'yatoon_customer_favorites' => array('id', 'customer_key', 'service_id'),
        );

        foreach ( $required as $table => $columns ) {
            if ( !$table_exists( $table ) ) {
                return false;
            }
            foreach ( $columns as $column ) {
                if ( !$column_exists( $table, $column ) ) {
                    return false;
                }
            }
        }
        return true;
    }
}

if ( !function_exists( 'yatoon_record_onboarding_milestone' ) ) {
    function yatoon_record_onboarding_milestone( $milestone ) {
        $milestone = sanitize_key( $milestone );
        if ( '' === $milestone ) {
            return false;
        }
        $milestones = get_option( 'yatoon_onboarding_milestones', array() );
        if ( !is_array( $milestones ) ) {
            $milestones = array();
        }
        if ( isset( $milestones[ $milestone ] ) ) {
            return false;
        }
        $recorded_at = current_time( 'mysql' );
        $milestones[ $milestone ] = $recorded_at;
        update_option( 'yatoon_onboarding_milestones', $milestones, false );
        do_action( 'yatoon_onboarding_milestone_recorded', $milestone, $recorded_at );
        return true;
    }
}

if ( ! function_exists( 'yatoon_is_generic_option_name' ) ) {
    /**
     * True when a variation is literally named "Regular" (the Square default).
     * It carries no information next to the service name, so labels drop it.
     * Only the exact word matches; "Regular Polish" or a service called
     * "Regular Pedicure" are never affected.
     *
     * @param mixed $name Option/variation name.
     * @return bool
     */
    function yatoon_is_generic_option_name( $name ) {
        return 'regular' === strtolower( trim( (string) $name ) );
    }
}

if ( ! function_exists( 'yatoon_visible_option_names' ) ) {
    /**
     * Drops generic option names from a list, keeping order.
     *
     * @param array $names Option names.
     * @return array
     */
    function yatoon_visible_option_names( $names ) {
        return array_values( array_filter( (array) $names, static function ( $name ) {
            return ! yatoon_is_generic_option_name( $name );
        } ) );
    }
}

if ( ! function_exists( 'yatoon_booking_price_varies' ) ) {
    /**
     * 4.6.3: does this booking's total describe a STARTING price rather than
     * the price?
     *
     * A salon prices nail art and custom design by the design itself, so those
     * options carry no amount. The booking total then adds zero for them, and a
     * confirmation email reading "Total: $45.00" tells a customer who chose a
     * $45 fill-in plus "Standard Nail Art (Price varies by design)" something
     * that is not true. Detecting it lets the total print as "$45.00+", which
     * matches what the booking form now shows on screen.
     *
     * Use the checkout pricing rule when the service is known. For older
     * payloads without a service id, fall back to the available names and options.
     *
     * @param mixed $booking Booking row, booking-data array, or booking ID.
     * @return bool
     */
    function yatoon_booking_price_varies( $booking ) {
        $marker = '/price\s*varies/i';

        $read = function ( $key ) use ( $booking ) {
            if ( is_object( $booking ) ) {
                return isset( $booking->$key ) ? $booking->$key : null;
            }
            if ( is_array( $booking ) ) {
                return isset( $booking[ $key ] ) ? $booking[ $key ] : null;
            }
            return null;
        };

        $marker_hint = false;
        foreach ( array( 'option_names', 'service_name' ) as $field ) {
            $value = $read( $field );
            if ( is_string( $value ) && $value !== '' && preg_match( $marker, $value ) ) {
                $marker_hint = true;
            }
        }

        $option_ids = array();
        $selected = $read( 'selected_options' );
        if ( is_array( $selected ) ) {
            $option_ids = array_filter( array_map( 'intval', $selected ) );
        }

        $booking_id = 0;
        if ( is_numeric( $booking ) ) {
            $booking_id = intval( $booking );
        } else {
            $booking_id = intval( $read( 'booking_id' ) ?: $read( 'id' ) );
        }

        static $cache = array();
        $cache_key = get_current_blog_id() . ':' . $booking_id . ':' . absint( $read( 'service_id' ) ) . ':' . implode( ',', $option_ids ) . ':' . ( $marker_hint ? 'varies' : 'exact' );
        if ( isset( $cache[ $cache_key ] ) ) {
            return $cache[ $cache_key ];
        }

        global $wpdb;
        if ( ! $wpdb ) {
            return $marker_hint;
        }

        if ( empty( $option_ids ) && $booking_id > 0 ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $rows = yatoon_db_get_col( $wpdb->prepare(
                "SELECT option_id FROM {$wpdb->prefix}yatoon_booking_options WHERE booking_id = %d",
                $booking_id
            ) );
            $option_ids = array_filter( array_map( 'intval', (array) $rows ) );
        }

        $service_id = absint( $read( 'service_id' ) );
        if ( ! $service_id && $booking_id > 0 ) {
            $service_id = absint( yatoon_db_get_var( $wpdb->prepare(
                "SELECT service_id FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d",
                $booking_id
            ) ) );
        }
        if ( $service_id && class_exists( 'YATOON_Service_Pricing' ) ) {
            $cache[ $cache_key ] = YATOON_Service_Pricing::selection_price_varies( $service_id, $option_ids );
            return $cache[ $cache_key ];
        }

        if ( empty( $option_ids ) ) {
            $cache[ $cache_key ] = $marker_hint;
            return $marker_hint;
        }

        $placeholders = implode( ',', array_fill( 0, count( $option_ids ), '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- This short-lived booking calculation reads internal plugin data.
        $options = yatoon_db_get_results( $wpdb->prepare(
            // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Placeholder list is generated from integer option IDs and every value is bound below.
            "SELECT id, service_id, name, group_name, price_modifier FROM {$wpdb->prefix}yatoon_service_options WHERE id IN ($placeholders)",
            array_values( $option_ids )
        ) );

        $varies = false;
        foreach ( (array) $options as $option ) {
            $mode = function_exists( 'yatoon_option_group_meta' ) ? yatoon_option_group_meta( $option )['price_mode'] : 'auto';
            if ( 'fixed' === $mode ) { continue; }
            if ( 'varies' === $mode ) { $varies = true; break; }
            if ( preg_match( $marker, (string) ( $option->name ?? '' ) ) ) {
                $varies = true;
                break;
            }
            $is_addon = isset( $option->group_name ) && 'Add-on' === $option->group_name;
            if ( $is_addon && floatval( $option->price_modifier ) <= 0 ) {
                $varies = true;
                break;
            }
        }

        if ( empty( $options ) ) { $varies = $marker_hint; }
        $cache[ $cache_key ] = $varies;
        return $varies;
    }
}

if ( ! function_exists( 'yatoon_price_varies_suffix' ) ) {
    /**
     * "+" for a total that is only a starting price, "" otherwise. Kept to one
     * character so it is safe to append inside an SMS as well as an email.
     */
    function yatoon_price_varies_suffix( $booking ) {
        return yatoon_booking_price_varies( $booking ) ? '+' : '';
    }
}

if ( !function_exists( 'yatoon_track_created_booking_milestone' ) ) {
    function yatoon_track_created_booking_milestone( $booking_data ) {
        unset( $booking_data );
        $test_flag = filter_input( INPUT_POST, 'yatoon_test_booking', FILTER_SANITIZE_NUMBER_INT );
        $is_test = YATOON_Access::owner()
            && '1' === get_option( 'yatoon_test_booking_mode', '0' )
            && '1' === (string) $test_flag;
        yatoon_record_onboarding_milestone( $is_test ? 'first_test_booking' : 'first_real_booking' );
    }
    add_action( 'yatoon_booking_created', 'yatoon_track_created_booking_milestone', 1, 1 );
}

/** Appointment units use stored identities, never a customer's name or date. */
function yatoon_appointment_unit_sql() {
    return "CASE WHEN b.group_booking_id IS NOT NULL AND b.group_booking_id <> '' THEN CONCAT('group:', b.group_booking_id) WHEN b.square_booking_id IS NOT NULL AND b.square_booking_id <> '' THEN CONCAT('square:', b.square_booking_id) ELSE CONCAT('booking:', b.id) END";
}

/** Normalize provider cancellation variants for presentation only. */
function yatoon_booking_display_status( $status ) {
    $status = strtolower( (string) $status );
    return in_array( $status, array( 'cancelled', 'canceled', 'cancelled_by_customer', 'cancelled_by_seller', 'declined' ), true ) ? 'cancelled' : $status;
}

/** Summarize Today's list by stored appointment identity, retaining real action rows. */
function yatoon_group_daily_appointments( $bookings ) {
    $groups = array();
    foreach ( (array) $bookings as $source ) {
        $row = clone $source;
        $row->status = yatoon_booking_display_status( $row->status );
        $key = ! empty( $row->group_booking_id ) ? 'group:' . $row->group_booking_id
            : ( ! empty( $row->square_booking_id ) ? 'square:' . $row->square_booking_id : 'booking:' . $row->id );
        $groups[ $key ][] = $row;
    }
    $result = array();
    foreach ( $groups as $rows ) {
        usort( $rows, static fn( $a, $b ) => strcmp( $a->start_time, $b->start_time ) ?: ( (int) ( $a->service_order ?? 0 ) <=> (int) ( $b->service_order ?? 0 ) ) );
        $active = array_values( array_filter( $rows, static fn( $row ) => 'cancelled' !== $row->status ) );
        if ( ! $active ) { continue; }
        $summary = clone $active[0];
        $summary->_appointment_rows = $rows;
        $summary->service_name = implode( ' + ', array_map( static fn( $row ) => ( $row->service_name ?: __( 'Service', 'yatoon-booking-system' ) ) . ( ! empty( $row->service_is_addon ) ? ' (' . __( 'Add-on', 'yatoon-booking-system' ) . ')' : '' ), $active ) );
        $summary->staff_name = implode( ', ', array_unique( array_map( static fn( $row ) => $row->staff_name ?: __( 'Any', 'yatoon-booking-system' ), $active ) ) );
        $statuses = array_unique( array_column( $active, 'status' ) );
        $summary->status = count( $statuses ) === 1 ? $statuses[0] : 'mixed';
        $summary->_has_arrived = in_array( 'arrived', $statuses, true );
        $summary->_has_active = (bool) array_intersect( array( 'pending', 'confirmed', 'arrived', 'in_progress', 'accepted' ), $statuses );
        $summary->_has_unpaid = (bool) array_filter( $active, static fn( $row ) => 'unpaid' === ( $row->payment_status ?: 'unpaid' ) );
        $result[] = $summary;
    }
    usort( $result, static fn( $a, $b ) => strcmp( $a->start_time, $b->start_time ) );
    return $result;
}

if ( ! function_exists( 'yatoon_owner_alert_email' ) ) {
    /**
     * 4.9.1: where owner alerts go (new booking, cancel, reschedule, Text us,
     * waitlist). The contact email option is created empty on activation, so
     * get_option()'s default never applied and a new site's alerts went to an
     * empty address. Fall back to the WordPress admin email.
     *
     * @return string
     */
    function yatoon_owner_alert_email() {
        $email = sanitize_email( (string) get_option( 'yatoon_contact_email', '' ) );
        if ( ! is_email( $email ) ) {
            $email = sanitize_email( (string) get_option( 'admin_email', '' ) );
        }
        return is_email( $email ) ? $email : '';
    }
}

if ( ! function_exists( 'yatoon_effective_max_guests' ) ) {
    /**
     * 4.9.1: everyone in a group appointment starts together, so each person
     * needs their own professional. With one bookable team member (a typical new
     * salon) the group option could never find a time, so the guest limit is
     * capped at bookable team members minus one.
     *
     * @return int
     */
    function yatoon_effective_max_guests() {
        static $cached = array();
        $site_id = get_current_blog_id();
        if ( isset( $cached[ $site_id ] ) ) {
            return $cached[ $site_id ];
        }
        global $wpdb;
        $max   = max( 0, min( 10, intval( get_option( 'yatoon_max_guests_together', 2 ) ) ) );
        // Count only team members who can actually be booked for something.
        $staff = (int) yatoon_db_get_var(
            "SELECT COUNT(DISTINCT st.id) FROM {$wpdb->prefix}yatoon_staff st
             INNER JOIN {$wpdb->prefix}yatoon_staff_services ss ON ss.staff_id=st.id
             INNER JOIN {$wpdb->prefix}yatoon_services sv ON sv.id=ss.service_id AND sv.is_active=1
             WHERE st.is_active=1 AND st.is_bookable=1"
        );
        return $cached[ $site_id ] = min( $max, max( 0, $staff - 1 ) );
    }
}
