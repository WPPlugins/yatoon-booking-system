<?php
/**
 * Final server-side guard for customer service changes.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Change_Service_Safety {
    /** Serialize customer mutations, including cancellation and rescheduling. */
    public static function lock_for_request( $booking ) {
        $name = self::lock_name( $booking );
        if ( ! self::acquire( $name ) ) {
            return new WP_Error( 'booking_busy', __( 'Another change is being processed for this appointment. Please wait a moment and try again.', 'yatoon-booking-system' ) );
        }
        register_shutdown_function( array( __CLASS__, 'release' ), $name );
        return $name;
    }

    /** The portal and manage-link must enforce the same cancellation policy. */
    public static function cancellation_error( $booking, $action = 'cancel' ) {
        $status = strtolower( (string) ( $booking->status ?? '' ) );
        if ( in_array( $status, array( 'completed', 'no_show', 'declined', 'cancelled', 'canceled', 'cancelled_by_customer', 'cancelled_by_seller' ), true ) ) {
            return new WP_Error( 'not_cancellable', __( 'This appointment can no longer be cancelled online. Please contact us.', 'yatoon-booking-system' ) );
        }
        try {
            $zone = ! empty( $booking->booking_timezone ) ? new DateTimeZone( $booking->booking_timezone ) : yatoon_timezone( $booking->location_id ?? null );
            if ( empty( $booking->start_time ) ) throw new RuntimeException( 'Missing start time' );
            $start = new DateTimeImmutable( $booking->start_time, $zone );
            $now = new DateTimeImmutable( 'now', $zone );
        } catch ( Exception $error ) {
            return new WP_Error( 'invalid_time', __( 'This booking has an invalid scheduled time.', 'yatoon-booking-system' ) );
        }
        if ( $start <= $now ) {
            return new WP_Error( 'appointment_started', __( 'This appointment has already started. Please contact us for changes.', 'yatoon-booking-system' ) );
        }
        $hours = max( 0, intval( get_option( 'yatoon_manage_min_hours_before', 2 ) ) );
        if ( $hours > 0 && $start <= $now->modify( '+' . $hours . ' hours' ) ) {
            return new WP_Error( 'cancellation_cutoff', sprintf(
                /* translators: %d: Minimum cancellation notice in hours. */
                'cancel' === $action ? __( 'Cancellations must be made at least %d hour(s) in advance. Please call us directly.', 'yatoon-booking-system' ) : __( 'Changes must be made at least %d hour(s) in advance. Please call us directly.', 'yatoon-booking-system' ), $hours
            ) );
        }
        return null;
    }

    /**
     * Payment states in which a customer may still change services online. A visit that is
     * paid, waived, refunded or still settling is changed by the salon, so a paid amount can
     * never end up above the new price without anyone noticing.
     */
    const SELF_SERVICE_PAYMENT_STATES = array( '', 'unpaid', 'pending', 'deposit_paid', 'payment_failed' );

    /** Error when any part of a visit is paid in a way that blocks online service changes. */
    public static function payment_change_error( array $rows ) {
        foreach ( $rows as $row ) {
            $status = sanitize_key( (string) ( $row->payment_status ?? '' ) );
            if ( ! in_array( $status, self::SELF_SERVICE_PAYMENT_STATES, true ) ) {
                return new WP_Error( 'payment_locked', __( 'This appointment has already been paid. Please contact the salon to change services.', 'yatoon-booking-system' ) );
            }
        }
        return null;
    }

    /** Money already taken for these bookings (payments less successful refunds), from the order ledger. */
    public static function net_paid_for_rows( array $rows ) {
        global $wpdb;
        $ids = array_values( array_filter( array_map( static function ( $row ) { return absint( $row->id ?? 0 ); }, $rows ) ) );
        if ( ! $ids ) { return 0.0; }
        $tables = array( $wpdb->prefix . 'yatoon_order_items', $wpdb->prefix . 'yatoon_payments' );
        foreach ( $tables as $table ) {
            if ( ! yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { return 0.0; }
        }
        $in = implode( ',', $ids );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the IN list holds absint() ids only.
        $order_ids = array_values( array_filter( array_map( 'absint', (array) yatoon_db_get_col( "SELECT DISTINCT order_id FROM {$wpdb->prefix}yatoon_order_items WHERE booking_id IN ({$in})" ) ) ) );
        if ( ! $order_ids ) { return 0.0; }
        $orders = implode( ',', $order_ids );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the IN list holds absint() ids only.
        $paid = (float) yatoon_db_get_var( "SELECT COALESCE(SUM(amount),0) FROM {$wpdb->prefix}yatoon_payments WHERE order_id IN ({$orders}) AND payment_type='payment'" );
        $refunded = abs( (float) yatoon_db_get_var( "SELECT COALESCE(SUM(amount),0) FROM {$wpdb->prefix}yatoon_payments WHERE order_id IN ({$orders}) AND payment_type='refund' AND COALESCE(provider_status,'') IN ('','succeeded','completed','approved','recorded')" ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        return max( 0.0, round( $paid - $refunded, 2 ) );
    }

    /** Fail before external writes if local booking/option writes cannot roll back. */
    public static function booking_storage_is_transactional() {
        global $wpdb;
        foreach ( array( 'yatoon_bookings', 'yatoon_booking_options' ) as $suffix ) {
            $engine = yatoon_db_get_var( $wpdb->prepare(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->prefix . $suffix
            ) );
            if ( 'innodb' !== strtolower( (string) $engine ) ) return false;
        }
        return true;
    }

    /**
     * Keep a booking and its replacement option selection in one transaction.
     *
     * $option_id is the main option id, or the full list of option ids (main option and add-ons).
     */
    public static function replace_booking_selection( $id, array $data, array $formats, $option_id ) {
        global $wpdb;
        $option_ids = array_values( array_unique( array_filter( array_map( 'absint', is_array( $option_id ) ? $option_id : array( $option_id ) ) ) ) );
        if ( ! self::booking_storage_is_transactional() || false === yatoon_db_query( 'START TRANSACTION' ) ) return false;
        $committed = false;
        $changed = true;
        try {
            // The same service and options again (only the time changes) keeps the price already agreed.
            if ( class_exists( 'YATOON_Service_Pricing' ) && isset( $data['service_id'], $data['total_price'] ) ) {
                $before = YATOON_Service_Pricing::selection_signature( absint( $id ) );
                $sorted = $option_ids;
                sort( $sorted, SORT_NUMERIC );
                $after = absint( $data['service_id'] ) . ':' . implode( ',', $sorted );
                $changed = $before !== $after;
                if ( ! $changed ) {
                    // Keep the agreed price and the tax recorded with it.
                    foreach ( array( 'total_price', 'tax_rate', 'tax_amount', 'net_amount', 'tax_inclusive' ) as $kept ) {
                        $keys = array_keys( $data );
                        $position = array_search( $kept, $keys, true );
                        if ( false === $position ) { continue; }
                        unset( $data[ $kept ] );
                        array_splice( $formats, $position, 1 );
                    }
                } else {
                    $price_state = YATOON_Service_Pricing::replacement_price_state( $data['service_id'], $option_ids );
                    if ( YATOON_Service_Pricing::square_price_column_exists() ) {
                        $data['square_price_pending'] = $price_state;
                        $formats[] = '%d';
                    } elseif ( 2 === $price_state ) {
                        return false;
                    }
                }
            }
            if ( false === yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', $data, array( 'id' => absint( $id ) ), $formats, array( '%d' ) ) ) return false;
            if ( false === yatoon_db_delete( $wpdb->prefix . 'yatoon_booking_options', array( 'booking_id' => absint( $id ) ), array( '%d' ) ) ) return false;
            foreach ( $option_ids as $saved_option_id ) {
                if ( false === yatoon_db_insert( $wpdb->prefix . 'yatoon_booking_options', array( 'booking_id' => absint( $id ), 'option_id' => $saved_option_id ), array( '%d', '%d' ) ) ) return false;
            }
            $committed = false !== yatoon_db_query( 'COMMIT' );
            if ( $committed ) {
                if ( $changed && class_exists( 'YATOON_Commerce' ) && method_exists( 'YATOON_Commerce', 'sync_changed_services' ) ) {
                    if ( method_exists( 'YATOON_Commerce', 'align_order_key' ) ) { YATOON_Commerce::align_order_key( absint( $id ) ); }
                    if ( ! YATOON_Commerce::sync_changed_services( array( absint( $id ) ) ) ) {
                        yatoon_safe_log( 'Yatoon: the order could not be updated after a customer changed services (booking ' . absint( $id ) . ').' );
                    }
                }
            }
            return $committed;
        } catch ( Throwable $error ) {
            return false;
        } finally {
            if ( ! $committed ) yatoon_db_query( 'ROLLBACK' );
        }
    }

    /** Create a booking and all its options, or leave neither behind. */
    public static function insert_booking_selection( array $data, array $option_ids, $before_commit = null ) {
        global $wpdb;
        if ( ! self::booking_storage_is_transactional() || false === yatoon_db_query( 'START TRANSACTION' ) ) {
            return false;
        }
        $committed = false;
        try {
            if ( false === yatoon_db_insert( $wpdb->prefix . 'yatoon_bookings', $data ) ) {
                return false;
            }
            $booking_id = (int) $wpdb->insert_id;
            foreach ( array_unique( array_filter( array_map( 'absint', $option_ids ) ) ) as $option_id ) {
                if ( false === yatoon_db_insert( $wpdb->prefix . 'yatoon_booking_options', array( 'booking_id' => $booking_id, 'option_id' => $option_id ) ) ) {
                    return false;
                }
            }
            if ( $before_commit && false === call_user_func( $before_commit, $booking_id ) ) {
                return false;
            }
            $committed = false !== yatoon_db_query( 'COMMIT' );
            return $committed ? $booking_id : false;
        } finally {
            if ( ! $committed ) {
                $error = $wpdb->last_error;
                yatoon_db_query( 'ROLLBACK' );
                $wpdb->last_error = $error;
            }
        }
    }

    /** Find a complete non-overlapping employee assignment for a replacement set. */
    public static function choose_staff_assignment( array $prepared, array $candidate_sets ) {
        $order = array_keys( $candidate_sets );
        usort( $order, static function ( $left, $right ) use ( $candidate_sets, $prepared ) {
            $left_explicit = ! empty( $prepared[ $left ]['requested_staff_id'] );
            $right_explicit = ! empty( $prepared[ $right ]['requested_staff_id'] );
            if ( $left_explicit !== $right_explicit ) {
                return $left_explicit ? -1 : 1;
            }
            $by_count = count( $candidate_sets[ $left ] ) <=> count( $candidate_sets[ $right ] );
            return 0 !== $by_count ? $by_count : $left <=> $right;
        } );

        $assigned = array();
        $search = function ( $position ) use ( &$search, &$assigned, $order, $candidate_sets, $prepared ) {
            if ( $position >= count( $order ) ) {
                return true;
            }
            $index = $order[ $position ];
            foreach ( $candidate_sets[ $index ] as $staff ) {
                $conflict = false;
                foreach ( $assigned as $other_index => $other_staff ) {
                    if (
                        absint( $other_staff->id ?? 0 ) === absint( $staff->id ?? 0 )
                        && $prepared[ $index ]['start'] < $prepared[ $other_index ]['end']
                        && $prepared[ $index ]['end'] > $prepared[ $other_index ]['start']
                    ) {
                        $conflict = true;
                        break;
                    }
                }
                if ( $conflict ) {
                    continue;
                }
                $assigned[ $index ] = $staff;
                if ( $search( $position + 1 ) ) {
                    return true;
                }
                unset( $assigned[ $index ] );
            }
            return false;
        };

        return $search( 0 ) ? $assigned : false;
    }

    public static function lock_name( $booking ) {
        $identity = ! empty( $booking->group_booking_id )
            ? (string) $booking->group_booking_id
            : ( ! empty( $booking->square_booking_id ) ? (string) $booking->square_booking_id : (string) $booking->id );
        return 'yatoon_change_' . substr( hash( 'sha256', home_url() . '|' . $identity ), 0, 32 );
    }

    public static function acquire( $name, $timeout = 3 ) {
        return true === YATOON_Booking_Lock::get_lock( $name, max( 0, absint( $timeout ) ) );
    }

    public static function release( $name ) {
        if ( $name ) {
            YATOON_Booking_Lock::release_lock( $name );
        }
    }

    public static function validate_prepared( array $prepared, array $group_rows, $platform = 'local' ) {
        // The database checks below intentionally exclude the appointment's
        // existing rows. Check the complete replacement set against itself so
        // two parallel guests cannot accidentally be assigned to the same
        // employee at overlapping times in one multi-booking save.
        foreach ( array_values( $prepared ) as $index => $entry ) {
            foreach ( array_slice( array_values( $prepared ), $index + 1 ) as $other ) {
                $staff_id = absint( $entry['staff']->id ?? 0 );
                $other_staff_id = absint( $other['staff']->id ?? 0 );
                $start = $entry['start'] ?? null;
                $end = $entry['end'] ?? null;
                $other_start = $other['start'] ?? null;
                $other_end = $other['end'] ?? null;
                if (
                    $staff_id && $staff_id === $other_staff_id
                    && $start instanceof DateTime && $end instanceof DateTime
                    && $other_start instanceof DateTime && $other_end instanceof DateTime
                    && $start < $other_end && $end > $other_start
                ) {
                    return new WP_Error( 'staff_conflict', __( 'Two services in this appointment overlap for the same staff member. Choose another available staff member for one of them.', 'yatoon-booking-system' ) );
                }
            }
        }

        foreach ( $prepared as $entry ) {
            $service_id = absint( $entry['service']->id ?? 0 );
            $staff_id   = absint( $entry['staff']->id ?? 0 );
            $preference=$entry['gender_preference'] ?? 'any';
            foreach ($group_rows as $original_row) { if ((int)($entry['booking_id']??0)===(int)$original_row->id) { $preference=YATOON_Gender_Preference::row($original_row); break; } }
            if (!YATOON_Gender_Preference::matches($staff_id,$preference)) { return new WP_Error('technician_preference_unavailable',YATOON_Gender_Preference::message()); }
            $start      = $entry['start'] ?? null;
            $end        = $entry['end'] ?? null;
            if ( ! $service_id || ! $staff_id || ! $start instanceof DateTime || ! $end instanceof DateTime ) {
                return new WP_Error( 'invalid_change_window', __( 'The updated appointment schedule is incomplete. Please try again.', 'yatoon-booking-system' ) );
            }
            // Business hours are a hard salon rule regardless of the active
            // integration. Square accepts booking updates outside a seller's
            // opening window in some cases, so it cannot be the only guard.
            if ( ! self::within_open_hours( $start, $end ) ) {
                return new WP_Error( 'outside_business_hours', __( 'The selected services would extend outside business hours or into a break. Please reschedule first.', 'yatoon-booking-system' ) );
            }
            if ( self::is_closed_date( $start ) ) {
                return new WP_Error( 'closed_date', __( 'The appointment date is closed for online changes. Please contact the salon.', 'yatoon-booking-system' ) );
            }
            if ( ! self::staff_window_free( $staff_id, $start, $end, $group_rows ) ) {
                return new WP_Error( 'staff_conflict', __( 'That time is no longer available for the assigned staff member. Please reschedule first.', 'yatoon-booking-system' ) );
            }
            $location_id = absint( $entry['location_id'] ?? ( $group_rows[0]->location_id ?? 0 ) );
            if ( ! self::resources_available( $service_id, $start, $end, $group_rows, $location_id ) ) {
                return new WP_Error( 'resource_conflict', __( 'A required chair, room, or shared resource is not available for the added service. Please choose another time.', 'yatoon-booking-system' ) );
            }
        }
        return true;
    }

    public static function within_open_hours( DateTime $start, DateTime $end ) {
        if ( $start >= $end || $start->format( 'Y-m-d' ) !== $end->format( 'Y-m-d' ) ) {
            return false;
        }
        if ( ! class_exists( 'YATOON_Business_Hours' ) ) {
            return true;
        }
        $day = YATOON_Business_Hours::get_day_hours( $start->format( 'Y-m-d' ) );
        if ( ! $day || empty( $day['start'] ) || empty( $day['end'] ) ) {
            return false;
        }
        return YATOON_Business_Hours::window_fits_day_hours( $day, $start, $end );
    }

    public static function is_closed_date( DateTime $start ) {
        $dates = preg_split( '/[\s,]+/', (string) get_option( 'yatoon_closed_dates', '' ) );
        return in_array( $start->format( 'Y-m-d' ), array_filter( array_map( 'trim', (array) $dates ) ), true );
    }

    private static function excluded_ids( array $group_rows ) {
        return array_values( array_filter( array_map( static function ( $row ) {
            return absint( $row->id ?? 0 );
        }, $group_rows ) ) );
    }

    public static function staff_window_free( $staff_id, DateTime $start, DateTime $end, array $group_rows ) {
        global $wpdb;
        $exclude = self::excluded_ids( $group_rows );
        $exclude_sql = $exclude ? ' AND id NOT IN (' . implode( ',', $exclude ) . ')' : '';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $conflict = yatoon_db_get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}yatoon_bookings
             WHERE staff_id=%d
               AND LOWER(COALESCE(status,'')) NOT IN ('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','canceled_by_customer','canceled_by_seller','declined','no_show')
               AND start_time < %s AND end_time > %s {$exclude_sql} LIMIT 1",
            absint( $staff_id ),
            $end->format( 'Y-m-d H:i:s' ),
            $start->format( 'Y-m-d H:i:s' )
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( $conflict ) {
            return false;
        }
        $tz = yatoon_timezone();
        return ! class_exists( 'YATOON_Business_Hours' ) || ! YATOON_Business_Hours::has_staff_time_off_conflict( $staff_id, $start, $end, $tz );
    }

    public static function resources_available( $service_id, DateTime $start, DateTime $end, array $group_rows, $location_id = 0 ) {
        if ( class_exists( 'YATOON_Feature_Modules' ) && ! YATOON_Feature_Modules::enabled( 'resources' ) ) {
            return true;
        }
        global $wpdb;
        $requirements = yatoon_db_get_results( $wpdb->prepare(
            "SELECT r.id, r.capacity, r.location_id, rs.quantity_required
             FROM {$wpdb->prefix}yatoon_resources r
             INNER JOIN {$wpdb->prefix}yatoon_resource_services rs ON rs.resource_id=r.id
             WHERE rs.service_id=%d AND r.is_active=1 AND (r.location_id=0 OR r.location_id=%d)",
            absint( $service_id ),
            absint( $location_id )
        ) );
        if ( ! $requirements ) {
            return true;
        }
        $exclude = self::excluded_ids( $group_rows );
        $exclude_sql = $exclude ? ' AND b.id NOT IN (' . implode( ',', $exclude ) . ')' : '';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        foreach ( $requirements as $resource ) {
            $used = (int) yatoon_db_get_var( $wpdb->prepare(
                "SELECT COALESCE(SUM(rs.quantity_required),0)
                 FROM {$wpdb->prefix}yatoon_bookings b
                 INNER JOIN {$wpdb->prefix}yatoon_resource_services rs ON rs.service_id=b.service_id
                 WHERE rs.resource_id=%d {$exclude_sql}
                   AND (%d=0 OR b.location_id=%d)
                   AND LOWER(COALESCE(b.status,'')) NOT IN ('cancelled','canceled','declined','no_show')
                   AND b.start_time < %s AND b.end_time > %s",
                absint( $resource->id ),
                absint( $resource->location_id ),
                absint( $resource->location_id ),
                $end->format( 'Y-m-d H:i:s' ),
                $start->format( 'Y-m-d H:i:s' )
            ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( $used + max( 1, (int) $resource->quantity_required ) > max( 1, (int) $resource->capacity ) ) {
                return false;
            }
        }
        return true;
    }
}
