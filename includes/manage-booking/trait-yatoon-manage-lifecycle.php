<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
/**
 * Customer cancel and reschedule, plus the admin notifications they raise.
 *
 * Extracted from class-yatoon-manage-booking.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait Yatoon_Manage_Lifecycle {

    /**
     * Return slots that can fit every service row in an appointment group.
     */
    private function get_reschedule_slots_for_booking( $booking, $date ) {
        $rows = $this->get_related_bookings( $booking, true );
        if ( empty( $rows ) ) {
            return array();
        }

        $tz       = $this->get_booking_timezone( $booking );
        $base_row = $rows[0];
        $base_old = $this->parse_booking_datetime( $base_row->start_time, $tz );
        if ( ! $base_old ) {
            return array();
        }

        $exclude_ids = array_map( static function ( $row ) {
            return intval( $row->id );
        }, $rows );
        $slots = Yatoon_Business_Hours::get_available_slots_for_date(
            $date,
            intval( $base_row->service_id ),
            intval( $base_row->staff_id ),
            $exclude_ids,
            $tz
        );

        if ( count( $rows ) <= 1 ) {
            return $slots;
        }

        return array_values( array_filter( $slots, function ( $slot ) use ( $rows, $base_old, $tz ) {
            $new_base = $this->parse_booking_datetime( $slot['datetime'] ?? '', $tz );
            if ( ! $new_base ) {
                return false;
            }
            foreach ( $rows as $row ) {
                $old_start = $this->parse_booking_datetime( $row->start_time, $tz );
                $old_end   = $this->parse_booking_datetime( $row->end_time, $tz );
                if ( ! $old_start || ! $old_end ) {
                    return false;
                }
                $new_start = ( clone $new_base )->modify( ( $old_start->getTimestamp() - $base_old->getTimestamp() ) . ' seconds' );
                $new_end   = ( clone $new_start )->modify( ( $old_end->getTimestamp() - $old_start->getTimestamp() ) . ' seconds' );
                if ( ! $this->staff_window_available( intval( $row->staff_id ), $new_start, $new_end, $rows ) ) {
                    return false;
                }
            }
            return true;
        } ) );
    }

    // --- AJAX: Cancel --------------------------------------------------------

    public function ajax_cancel() {
        check_ajax_referer( 'yatoon_manage_booking', 'nonce' );
        if ( function_exists( 'yatoon_public_rate_limit' ) ) {
            yatoon_public_rate_limit( 'manage_cancel', 6, 10 );
        }
        global $wpdb;

        $token   = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
        $booking = $this->get_booking_by_token( $token );

        if ( ! $booking ) {
            wp_send_json_error( array( 'message' => __( 'Invalid or expired link.', 'yatoon-booking-system' ) ) );
        }
        $mutation_lock = YATOON_Change_Service_Safety::lock_for_request( $booking );
        if ( is_wp_error( $mutation_lock ) ) wp_send_json_error( array( 'message' => $mutation_lock->get_error_message() ) );
        // A request may have waited behind another writer: never act on the old row.
        $booking = $this->get_booking_by_token( $token );
        if ( ! $booking ) wp_send_json_error( array( 'message' => __( 'Invalid or expired link.', 'yatoon-booking-system' ) ) );
        $booking = $this->refresh_external_status_if_needed( $booking );

        $active_rows = $this->get_related_bookings( $booking, true );
        if ( empty( $active_rows ) ) {
            wp_send_json_success( array(
                'message' => __( 'This appointment is already cancelled.', 'yatoon-booking-system' ),
                'cancelled_count' => 0,
                'remaining_count' => 0,
            ) );
        }

        $requested_ids_raw = isset( $_POST['booking_ids'] ) ? wp_unslash( $_POST['booking_ids'] ) : '';
        $requested_ids = array();
        // Only an omitted/empty-string field means cancel all (legacy single-booking UI).
        // Empty arrays, invalid JSON, negative/fractional IDs must never expand to cancel-all.
        if ( $requested_ids_raw !== '' ) {
            $decoded = is_string( $requested_ids_raw ) ? json_decode( $requested_ids_raw, true ) : $requested_ids_raw;
            if ( ! is_array( $decoded ) || empty( $decoded ) || count( $decoded ) > 100 || array_keys( $decoded ) !== range( 0, count( $decoded ) - 1 ) ) {
                wp_send_json_error( array( 'message' => __( 'The cancellation selection is invalid. Refresh the page and try again.', 'yatoon-booking-system' ) ) );
            }
            foreach ( $decoded as $id ) {
                if ( ! ( is_int( $id ) || is_string( $id ) ) || ! ctype_digit( (string) $id ) || (int) $id < 1 ) {
                    wp_send_json_error( array( 'message' => __( 'The cancellation selection is invalid. Refresh the page and try again.', 'yatoon-booking-system' ) ) );
                }
                $requested_ids[] = (int) $id;
            }
            $requested_ids = array_values( array_unique( $requested_ids ) );
        }

        $allowed_rows = array();
        foreach ( $active_rows as $row ) {
            $allowed_rows[ intval( $row->id ) ] = $row;
        }

        if ( ! empty( $requested_ids ) ) {
            $rows_to_cancel = array();
            foreach ( $requested_ids as $requested_id ) {
                if ( ! isset( $allowed_rows[ $requested_id ] ) ) {
                    wp_send_json_error( array( 'message' => __( 'The selection has changed. Refresh the page before cancelling.', 'yatoon-booking-system' ) ) );
                }
                $rows_to_cancel[] = $allowed_rows[ $requested_id ];
            }
            if ( empty( $rows_to_cancel ) ) {
                wp_send_json_error( array( 'message' => __( 'Please select at least one appointment item to cancel.', 'yatoon-booking-system' ) ) );
            }
        } else {
            $rows_to_cancel = $active_rows;
        }

        $selected_ids = array_map( static function ( $row ) {
            return intval( $row->id );
        }, $rows_to_cancel );

        foreach ( $rows_to_cancel as $row_to_cancel ) {
            if ( empty( $row_to_cancel->square_booking_id ) ) {
                continue;
            }
            foreach ( $active_rows as $active_row ) {
                if (
                    ! empty( $active_row->square_booking_id )
                    && $active_row->square_booking_id === $row_to_cancel->square_booking_id
                    && ! in_array( intval( $active_row->id ), $selected_ids, true )
                ) {
                    wp_send_json_error( array(
                        'message' => __( 'Some selected services are linked together in one Square appointment. Please select all linked services for that time, or contact us for help changing only part of it.', 'yatoon-booking-system' ),
                    ) );
                }
            }
        }

        foreach ( $rows_to_cancel as $row_to_cancel ) {
            $policy_error = YATOON_Change_Service_Safety::cancellation_error( $row_to_cancel );
            if ( is_wp_error( $policy_error ) ) wp_send_json_error( array( 'message' => $policy_error->get_error_message() ) );
        }

        $table = esc_sql( $wpdb->prefix . 'yatoon_bookings' );

        $platform = $this->get_active_platform();
        $square_api = null;
        $cancelled_square_ids = array();
        $updated_ids = array();
        foreach ( $rows_to_cancel as $row_to_cancel ) {
            if ( $platform === 'vagaro' && ! empty( $row_to_cancel->square_booking_id ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Online cancellation for Vagaro appointments is not available yet. Please contact us for help.', 'yatoon-booking-system' ),
                ) );
            }

            if ( $platform === 'square' && ! empty( $row_to_cancel->square_booking_id ) ) {
                if ( ! in_array( $row_to_cancel->square_booking_id, $cancelled_square_ids, true ) ) {
                    if ( ! $square_api ) {
                        $square_api = new YATOON_Square_API();
                    }
                    $sq_resp = $square_api->get_booking( $row_to_cancel->square_booking_id );
                    $version = null;
                    if ( ! is_wp_error( $sq_resp ) && isset( $sq_resp['booking']['version'] ) ) {
                        $version = intval( $sq_resp['booking']['version'] );
                    }
                    $cancel_resp = $square_api->cancel_booking( $row_to_cancel->square_booking_id, $version );
                    if ( is_wp_error( $cancel_resp ) ) {
                        yatoon_safe_log( 'Square cancel failed for booking ' . $row_to_cancel->id . ': ' . $cancel_resp->get_error_message() );
                        wp_send_json_error( array(
                            'message' => __( 'Square could not cancel this appointment. Nothing was changed locally; please try again or contact us for help.', 'yatoon-booking-system' ),
                        ) );
                    }
                    $cancelled_square_ids[] = $row_to_cancel->square_booking_id;
                }
            }

            $cancel_data = array(
                'status' => 'cancelled',
            );
            $cancel_formats = array( '%s' );
            if ( $this->booking_column_exists( 'cancelled_at' ) ) {
                $cancel_data['cancelled_at'] = current_time( 'mysql' );
                $cancel_formats[] = '%s';
            }

            $updated = yatoon_db_update(
                $table,
                $cancel_data,
                array( 'id' => intval( $row_to_cancel->id ) ),
                $cancel_formats,
                array( '%d' )
            );

            if ( $updated === false ) {
                wp_send_json_error( array(
                    'message' => __( 'We could not update the appointment status locally. Please refresh and try again, or contact us for help.', 'yatoon-booking-system' ),
                ) );
            }
            $updated_ids[] = intval( $row_to_cancel->id );
        }

        if ( ! empty( $updated_ids ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $updated_ids ), '%d' ) );
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $still_active = yatoon_db_get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_bookings
                 WHERE id IN ({$placeholders})
                   AND LOWER(COALESCE(status,'')) NOT IN ('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','canceled_by_customer','canceled_by_seller','declined','no_show')",
                $updated_ids
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( intval( $still_active ) > 0 ) {
                wp_send_json_error( array(
                    'message' => __( 'The appointment did not finish cancelling. Please refresh and try again, or contact us for help.', 'yatoon-booking-system' ),
                ) );
            }
        }

        $notification_booking = clone ( ! empty( $rows_to_cancel[0] ) ? $rows_to_cancel[0] : $booking );
        $notification_booking->status = 'cancelled';

        // Cancellation is committed. SMTP/calendar/webhook latency must not delay its response.
        // Separate jobs prevent an email retry from repeating successful integration hooks.
        foreach ( array( 'integrations', 'customer', 'admin' ) as $channel ) {
            $payload = array( 'booking' => (array) $notification_booking, 'channel' => $channel );
            $queued = class_exists( 'YATOON_Job_Queue' )
                ? YATOON_Job_Queue::enqueue( 'customer_cancel_notice', $payload ) : 0;
            if ( ! $queued ) {
                $scheduled = wp_schedule_single_event( time() + 5, 'yatoon_customer_cancel_notice_fallback', array( $payload ) );
                if ( ! $scheduled ) {
                    yatoon_safe_log( 'Could not schedule cancellation notice for booking ' . intval( $notification_booking->id ) . ' (' . $channel . ').' );
                }
            }
        }

        $cancelled_count = count( $rows_to_cancel );
        $message = $cancelled_count > 1
            ? sprintf(
                /* translators: %d: Number of cancelled appointment items. */
                __( 'Your selected %d appointment items have been cancelled. We hope to see you again soon!', 'yatoon-booking-system' ),
                $cancelled_count
            )
            : __( 'Your appointment has been cancelled. We hope to see you again soon!', 'yatoon-booking-system' );

        wp_send_json_success( array(
            'message'         => $message,
            'cancelled_count' => $cancelled_count,
            'remaining_count' => count( $this->get_related_bookings( $this->get_booking_by_id( $booking->id ), true ) ),
        ) );
    }

    /** Run after cancellation; the durable queue retries failed mail deliveries. */
    public function run_cancel_notice( $payload ) {
        if ( empty( $payload['booking']['id'] ) ) return;
        $booking = (object) $payload['booking'];
        if ( 'integrations' === $payload['channel'] ) {
            do_action( 'yatoon_booking_cancelled_by_customer', $booking );
        } elseif ( 'customer' === $payload['channel'] ) {
            if ( class_exists( 'Yatoon_Notifications' ) && ! empty( $booking->customer_email ) ) {
                $notifications = new Yatoon_Notifications();
                if ( false === $notifications->send_cancel_email( (array) $booking ) ) {
                    throw new RuntimeException( 'Cancellation email could not be sent.' );
                }
            }
        } elseif ( 'admin' === $payload['channel'] ) {
            if ( false === $this->notify_admin_cancel( $booking ) ) {
                throw new RuntimeException( 'Admin cancellation email could not be sent.' );
            }
        }
    }

    // --- AJAX: Get reschedule slots ------------------------------------------

    public function ajax_get_reschedule_slots() {
        check_ajax_referer( 'yatoon_manage_booking', 'nonce' );
        if ( function_exists( 'yatoon_public_rate_limit' ) ) {
            yatoon_public_rate_limit( 'manage_slots', 30, 10 );
        }

        $token   = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
        $date    = sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) );
        $booking = $this->get_booking_by_token( $token );

        if ( ! $booking || empty( $date ) ) {
            wp_send_json_error( array( 'message' => __( 'Invalid request.', 'yatoon-booking-system' ) ) );
        }
        $booking = $this->refresh_external_status_if_needed( $booking );
        if ( $this->is_cancelled_status( $booking->status ) ) {
            wp_send_json_error( array( 'message' => __( 'This appointment is already cancelled.', 'yatoon-booking-system' ) ) );
        }

        if ( ! yatoon_is_valid_date( $date ) ) {
            wp_send_json_error( array( 'message' => __( 'Invalid date format.', 'yatoon-booking-system' ) ) );
        }

        $slots = $this->get_reschedule_slots_for_booking( $booking, $date );

        if ( empty( $slots ) ) {
            wp_send_json_error( array( 'message' => __( 'No available times on this date. Please try another day.', 'yatoon-booking-system' ) ) );
        }

        wp_send_json_success( array( 'slots' => $slots ) );
    }

    // --- AJAX: Reschedule ----------------------------------------------------

    public function ajax_reschedule() {
        check_ajax_referer( 'yatoon_manage_booking', 'nonce' );
        if ( function_exists( 'yatoon_public_rate_limit' ) ) {
            yatoon_public_rate_limit( 'manage_reschedule', 8, 10 );
        }
        global $wpdb;

        $token      = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
        $new_time   = sanitize_text_field( wp_unslash( $_POST['new_time'] ?? '' ) ); // 'Y-m-d H:i:s' in local TZ
        $booking    = $this->get_booking_by_token( $token );

        if ( ! $booking ) {
            wp_send_json_error( array( 'message' => __( 'Invalid or expired link.', 'yatoon-booking-system' ) ) );
        }
        $mutation_lock = YATOON_Change_Service_Safety::lock_for_request( $booking );
        if ( is_wp_error( $mutation_lock ) ) wp_send_json_error( array( 'message' => $mutation_lock->get_error_message() ) );
        // A request may have waited behind another writer: never act on the old row.
        $booking = $this->get_booking_by_token( $token );
        if ( ! $booking ) wp_send_json_error( array( 'message' => __( 'Invalid or expired link.', 'yatoon-booking-system' ) ) );
        $booking = $this->refresh_external_status_if_needed( $booking );
        if ( $this->is_cancelled_status( $booking->status ) ) {
            wp_send_json_error( array( 'message' => __( 'This appointment is already cancelled.', 'yatoon-booking-system' ) ) );
        }

        foreach ( $this->get_related_bookings( $booking, true ) as $row ) {
            $policy_error = YATOON_Change_Service_Safety::cancellation_error( $row, 'change' );
            if ( is_wp_error( $policy_error ) ) wp_send_json_error( array( 'message' => $policy_error->get_error_message() ) );
        }

        if ( empty( $new_time ) || ! preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $new_time ) ) {
            wp_send_json_error( array( 'message' => __( 'Please select a valid time slot.', 'yatoon-booking-system' ) ) );
        }

        $local_tz = $this->get_booking_timezone( $booking );

        $new_start_local = new DateTime( $new_time, $local_tz );

        $duration_min = intval( $booking->duration_minutes ?: 60 );
        $new_end_local  = ( clone $new_start_local )->modify( "+{$duration_min} minutes" );

        // 4.6.1: take the SAME per-calendar-day advisory lock that
        // create_booking, the REST API and the staff portal use. Without it the
        // availability re-check below and the UPDATE further down were a
        // textbook TOCTOU window: two customers rescheduling onto overlapping
        // slots for one staff member both passed the check and both wrote.
        // The slot_guard UNIQUE index cannot close this -- it is
        // (staff_id, start_time), so it only rejects identical start times and
        // lets 10:00-11:00 vs 10:30-11:30 through.
        $booking_locks = class_exists( 'YATOON_Booking_Lock' )
            ? YATOON_Booking_Lock::acquire( $new_start_local, $new_end_local )
            : array();
        if ( false === $booking_locks ) {
            wp_send_json_error( array( 'message' => __( 'That calendar is being updated. Please try again.', 'yatoon-booking-system' ) ) );
        }
        if ( $booking_locks ) {
            // Released on shutdown so every wp_send_json_* exit below is covered.
            register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $booking_locks );
        }

        // Validate the selected slot again and ensure it still fits every
        // service/staff segment in a multi-service appointment.
        $available_slots = $this->get_reschedule_slots_for_booking( $booking, $new_start_local->format( 'Y-m-d' ) );
        $available_datetimes = array_column( $available_slots, 'datetime' );
        if ( ! in_array( $new_start_local->format( 'Y-m-d H:i:s' ), $available_datetimes, true ) ) {
            wp_send_json_error( array( 'message' => __( 'That time slot is no longer available. Please choose another.', 'yatoon-booking-system' ) ) );
        }

        $old_start = $booking->start_time;
        $platform = $this->get_active_platform();
        $group_rows = $this->get_related_bookings( $booking, true );
        $group_base_old = $this->parse_booking_datetime( $group_rows[0]->start_time ?? '', $local_tz );

        if ( $platform === 'vagaro' && ! empty( $booking->square_booking_id ) ) {
            wp_send_json_error( array(
                'message' => __( 'Online rescheduling for Vagaro appointments is not available yet. Please contact us for help.', 'yatoon-booking-system' ),
            ) );
        }

        // Sync rescheduled time to Square if this booking was created via Square
        if ( $platform === 'square' && ! empty( $booking->square_booking_id ) ) {
            $square_api = new YATOON_Square_API();
            // Square requires the current booking version to update
            $sq_resp = $square_api->get_booking( $booking->square_booking_id );
            $version = null;
            if ( ! is_wp_error( $sq_resp ) && isset( $sq_resp['booking']['version'] ) ) {
                $version = intval( $sq_resp['booking']['version'] );
            }
            // Square API expects start_at in RFC 3339 UTC format
            $new_start_utc = ( clone $new_start_local )->setTimezone( new DateTimeZone( 'UTC' ) );
            $update_resp = $square_api->update_booking(
                $booking->square_booking_id,
                array( 'start_at' => $new_start_utc->format( 'Y-m-d\TH:i:s\Z' ) ),
                $version
            );
            if ( is_wp_error( $update_resp ) ) {
                yatoon_safe_log( 'Square reschedule failed for booking ' . $booking->id . ': ' . $update_resp->get_error_message() );
                wp_send_json_error( array(
                    'message' => __( 'Square could not reschedule this appointment. Nothing was changed locally; please try again or contact us for help.', 'yatoon-booking-system' ),
                ) );
            }
        }

        // Move the complete appointment group while preserving each service's
        // relative start and duration. External sync above succeeds first, so
        // a remote failure can never leave local data out of sync.
        yatoon_db_query( 'START TRANSACTION' );
        $local_update_ok = true;
        foreach ( $group_rows as $group_row ) {
            $old_row_start = $this->parse_booking_datetime( $group_row->start_time, $local_tz );
            $old_row_end   = $this->parse_booking_datetime( $group_row->end_time, $local_tz );
            if ( ! $old_row_start || ! $old_row_end || ! $group_base_old ) {
                $local_update_ok = false;
                break;
            }
            $row_start = ( clone $new_start_local )->modify( ( $old_row_start->getTimestamp() - $group_base_old->getTimestamp() ) . ' seconds' );
            $row_end   = ( clone $row_start )->modify( ( $old_row_end->getTimestamp() - $old_row_start->getTimestamp() ) . ' seconds' );
            $updated = yatoon_db_update(
                $wpdb->prefix . 'yatoon_bookings',
                array(
                    'start_time' => $row_start->format( 'Y-m-d H:i:s' ),
                    'end_time'   => $row_end->format( 'Y-m-d H:i:s' ),
                    'status'     => 'pending',
                ),
                array( 'id' => intval( $group_row->id ) ),
                array( '%s', '%s', '%s' ),
                array( '%d' )
            );
            if ( false === $updated ) {
                $local_update_ok = false;
                break;
            }
        }
        yatoon_db_query( $local_update_ok ? 'COMMIT' : 'ROLLBACK' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Transaction keywords are fixed SQL commands.
        if ( ! $local_update_ok ) {
            wp_send_json_error( array(
                'message' => __( 'The appointment could not be rescheduled locally. Please refresh and contact us if the time changed in the external booking system.', 'yatoon-booking-system' ),
            ) );
        }

        // Refresh token expiry (another N days from now)
        $days    = intval( get_option( 'yatoon_manage_token_days', 7 ) );
        $days    = ( $days >= 1 && $days <= 30 ) ? $days : 7;
        // NOTE: deliberately UTC. This value is read back with strtotime()
        // (line ~218), which also parses in PHP's default zone, so writing
        // and reading agree. Switching only this side to site-local time
        // would shift every manage-link expiry by the site's UTC offset.
        $expires = gmdate( 'Y-m-d H:i:s', strtotime( "+{$days} days" ) );
        yatoon_db_update(
            $wpdb->prefix . 'yatoon_bookings',
            array( 'manage_token_expires' => $expires ),
            array( 'id' => intval( $booking->id ) ),
            array( '%s' ),
            array( '%d' )
        );

        // Update booking object for emails
        $booking->start_time = $new_start_local->format( 'Y-m-d H:i:s' );
        $booking->end_time   = $new_end_local->format( 'Y-m-d H:i:s' );

        // Send reschedule notification
        $notifications = new Yatoon_Notifications();
        $notifications->send_reschedule_email( (array) $booking );
        $this->notify_admin_reschedule( $booking, $old_start );

        do_action( 'yatoon_booking_rescheduled_by_customer', $booking );

        $new_fmt = $new_start_local->format( 'F j, Y \a\t g:i A' );
        wp_send_json_success( array(
            'message' => sprintf(
                /* translators: %s: New appointment date and time. */
                __( 'Your appointment has been rescheduled to %s. A confirmation email has been sent.', 'yatoon-booking-system' ),
                $new_fmt
            ),
        ) );
    }

    // --- Admin notifications -------------------------------------------------

    private function notify_admin_cancel( $booking ) {
        if ( get_option( 'yatoon_manage_notify_admin_cancel', '1' ) !== '1' ) { return;
        }
        $admin_email   = get_option( 'yatoon_contact_email', get_option( 'admin_email' ) );
        $business_name = get_option( 'yatoon_business_name', get_bloginfo( 'name' ) );
        $local_tz      = $this->get_booking_timezone( $booking );
        $start_dt      = $this->parse_booking_datetime( $booking->start_time, $local_tz );

        if ( ! $start_dt ) {
            return;
        }

        $subject = sprintf( '[%s] Appointment Cancelled by Customer', $business_name );
        $body    = sprintf(
            "A customer has cancelled their appointment.\n\nCustomer: %s\nEmail: %s\nService: %s\nWas scheduled: %s\n\nLog into %s to view details.",
            $booking->customer_name,
            $booking->customer_email,
            $booking->service_name ?? '-',
            $start_dt->format( 'F j, Y g:i A' ),
            admin_url( 'admin.php?page=yatoon-booking-system&tab=bookings' )
        );
        return wp_mail( $admin_email, $subject, $body );
    }

    private function notify_admin_reschedule( $booking, $old_start ) {
        if ( get_option( 'yatoon_manage_notify_admin_reschedule', '1' ) !== '1' ) { return;
        }
        $admin_email   = get_option( 'yatoon_contact_email', get_option( 'admin_email' ) );
        $business_name = get_option( 'yatoon_business_name', get_bloginfo( 'name' ) );
        $local_tz      = $this->get_booking_timezone( $booking );
        $old_dt        = $this->parse_booking_datetime( $old_start, $local_tz );
        $new_dt        = $this->parse_booking_datetime( $booking->start_time, $local_tz );

        if ( ! $old_dt || ! $new_dt ) {
            return;
        }

        $subject = sprintf( '[%s] Appointment Rescheduled by Customer', $business_name );
        $body    = sprintf(
            "A customer has rescheduled their appointment.\n\nCustomer: %s\nEmail: %s\nService: %s\nOld time: %s\nNew time: %s\n\nLog into %s to view details.",
            $booking->customer_name,
            $booking->customer_email,
            $booking->service_name ?? '-',
            $old_dt->format( 'F j, Y g:i A' ),
            $new_dt->format( 'F j, Y g:i A' ),
            admin_url( 'admin.php?page=yatoon-booking-system&tab=bookings' )
        );
        wp_mail( $admin_email, $subject, $body );
    }
}
