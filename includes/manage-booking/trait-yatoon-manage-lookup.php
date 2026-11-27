<?php
/**
 * Reading a booking and reconciling its status with the external platform.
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

trait Yatoon_Manage_Lookup {

    private function parse_booking_datetime( $datetime, DateTimeZone $local_tz ) {
        if ( empty( $datetime ) ) {
            return null;
        }

        try {
            return new DateTime( $datetime, $local_tz );
        } catch ( Exception $e ) {
            return null;
        }
    }

    /**
     * Resolve the timezone that owned the booking when it was created.
     *
     * Booking times are stored as local wall-clock strings, so changing the
     * WordPress timezone or active integration later must not reinterpret an
     * existing appointment in a different zone.
     */
    private function get_booking_timezone( $booking ) {
        $snapshot = trim( (string) ( $booking->booking_timezone ?? '' ) );
        if ( $snapshot !== '' ) {
            try {
                return new DateTimeZone( $snapshot );
            } catch ( Exception $e ) {
                // Fall through for legacy rows with a missing/invalid snapshot.
            }
        }

        return yatoon_timezone( $booking->location_id ?? null, $this->get_active_platform() );
    }

    private function is_cancelled_status( $status ) {
        $normalized = strtolower( trim( (string) $status ) );
        return in_array( $normalized, array( 'cancelled', 'canceled', 'cancelled_by_customer', 'cancelled_by_seller', 'canceled_by_customer', 'canceled_by_seller', 'declined', 'no_show' ), true );
    }

    private function get_active_platform() {
        return sanitize_key( (string) get_option( 'yatoon_active_platform', get_option( 'yatoon_booking_platform', 'local' ) ) );
    }

    private function extract_external_booking_status( $response, $platform ) {
        if ( ! is_array( $response ) ) {
            return '';
        }

        if ( $platform === 'square' ) {
            return strtoupper( (string) ( $response['booking']['status'] ?? '' ) );
        }

        $candidates = array(
            $response['status'] ?? '',
            $response['appointment']['status'] ?? '',
            $response['data']['status'] ?? '',
            $response['booking']['status'] ?? '',
            $response['appointmentStatus'] ?? '',
            $response['appointment_status'] ?? '',
        );

        foreach ( $candidates as $candidate ) {
            if ( $candidate !== '' && $candidate !== null ) {
                return strtoupper( (string) $candidate );
            }
        }

        return '';
    }

    private function external_status_is_cancelled( $status ) {
        $normalized = strtoupper( trim( (string) $status ) );
        if ( in_array( $normalized, array( 'CANCELLED', 'CANCELED', 'CANCELLED_BY_CUSTOMER', 'CANCELED_BY_CUSTOMER', 'CANCELLED_BY_SELLER', 'CANCELED_BY_SELLER', 'DECLINED', 'NO_SHOW' ), true ) ) {
            return true;
        }
        // Vagaro's bookingStatus values: Cancel, Deleted, Denied.
        return in_array( preg_replace( '/[^A-Z]/', '', $normalized ), array( 'CANCEL', 'DELETED', 'DENIED' ), true );
    }

    private function sync_cancelled_external_booking_rows( $external_booking_id ) {
        global $wpdb;

        $external_booking_id = (string) $external_booking_id;
        if ( $external_booking_id === '' ) {
            return;
        }

        $data = array( 'status' => 'cancelled' );
        $formats = array( '%s' );
        if ( $this->booking_column_exists( 'cancelled_at' ) ) {
            $data['cancelled_at'] = current_time( 'mysql' );
            $formats[] = '%s';
        }

        yatoon_db_update(
            $wpdb->prefix . 'yatoon_bookings',
            $data,
            array( 'square_booking_id' => $external_booking_id ),
            $formats,
            array( '%s' )
        );
        // Cancelled outside the plugin: the order no longer owes these appointments.
        if ( class_exists( 'YATOON_Commerce' ) ) {
            foreach ( (array) yatoon_db_get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id = %s", $external_booking_id ) ) as $cancelled_id ) {
                YATOON_Commerce::booking_status_changed( (int) $cancelled_id, 'cancelled', 'confirmed' );
            }
        }
    }

    private function fetch_external_booking_response( $platform, $external_booking_id ) {
        if ( $platform === 'square' ) {
            if ( ! class_exists( 'YATOON_Square_API' ) ) {
                return null;
            }
            $api = new YATOON_Square_API();
            return $api->get_booking( $external_booking_id );
        } elseif ( $platform === 'vagaro' ) {
            if ( ! class_exists( 'YATOON_Vagaro_API' ) || ! method_exists( 'YATOON_Vagaro_API', 'get_booking' ) ) {
                return null;
            }
            $api = new YATOON_Vagaro_API();
            // A customer reloading this page may reuse an answer up to a minute old (Vagaro bills each call).
            return $api->get_booking( $external_booking_id, false );
        }

        return null;
    }

    private function fetch_external_booking_status( $platform, $external_booking_id ) {
        $response = $this->fetch_external_booking_response( $platform, $external_booking_id );

        if ( is_wp_error( $response ) ) {
            yatoon_safe_log( 'Manage booking external status refresh failed for ' . $platform . ': ' . $response->get_error_message() );
            return '';
        }

        return $this->extract_external_booking_status( $response, $platform );
    }

    private function refresh_external_status_if_needed( $booking ) {
        if ( ! $booking ) {
            return $booking;
        }

        $platform = $this->get_active_platform();
        if ( $platform === 'local' || $platform === '' || ! in_array( $platform, array( 'square', 'vagaro' ), true ) ) {
            return $booking;
        }

        $rows = $this->get_related_bookings( $booking, false );
        $external_ids = array();
        foreach ( $rows as $row ) {
            if ( ! empty( $row->square_booking_id ) ) {
                $external_ids[ (string) $row->square_booking_id ] = true;
            }
        }

        if ( empty( $external_ids ) ) {
            return $booking;
        }

        $changed = false;
        foreach ( array_keys( $external_ids ) as $external_id ) {
            $external_response = $this->fetch_external_booking_response( $platform, $external_id );
            if ( is_wp_error( $external_response ) ) {
                yatoon_safe_log( 'Manage booking external status refresh failed for ' . $platform . ': ' . $external_response->get_error_message() );
                continue;
            }
            $external_status = $this->extract_external_booking_status( $external_response, $platform );
            if ( $this->external_status_is_cancelled( $external_status ) ) {
                $this->sync_cancelled_external_booking_rows( $external_id );
                $changed = true;
                continue;
            }

            // This page is the customer's source of truth for their own
            // appointment, so don't rely solely on the periodic sync/webhook
            // to catch service, staff, or time edits made directly in Square
            // (or a change-services request that Square accepted but which,
            // for whatever reason, never made it back into the local row).
            // Re-check the live Square booking every time this page loads and
            // pull any such edits in immediately.
            // Vagaro: apply a time, provider or status change made in Vagaro.
            if ( $platform === 'vagaro' && is_array( $external_response ) && $external_response && class_exists( 'YATOON_Vagaro_Sync' ) && method_exists( 'YATOON_Vagaro_Sync', 'apply_remote' ) ) {
                $before = (string) ( $booking->start_time ?? '' ) . '|' . (string) ( $booking->staff_id ?? '' ) . '|' . (string) ( $booking->status ?? '' );
                YATOON_Vagaro_Sync::apply_remote( $external_id, $external_response );
                global $wpdb;
                $after_row = yatoon_db_get_row( $wpdb->prepare( "SELECT start_time, staff_id, status FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d", (int) $booking->id ) );
                if ( $after_row && $before !== (string) $after_row->start_time . '|' . (string) $after_row->staff_id . '|' . (string) $after_row->status ) {
                    $changed = true;
                }
            }
            if ( $platform === 'square' && ! empty( $external_response['booking'] ) && function_exists( 'yatoon_reconcile_square_booking_segments' ) ) {
                $rows_changed = yatoon_reconcile_square_booking_segments( $external_response['booking'] );
                if ( $rows_changed ) {
                    $changed = true;
                }
            }
        }

        return $changed ? ( $this->get_booking_by_id( $booking->id ) ?: $booking ) : $booking;
    }

    private function booking_column_exists( $column ) {
        static $columns = null;
        global $wpdb;

        if ( $columns === null ) {
            $columns = array();
            $rows = yatoon_db_get_results( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_bookings" );
            foreach ( (array) $rows as $row ) {
                if ( ! empty( $row->Field ) ) {
                    $columns[ $row->Field ] = true;
                }
            }
        }

        return isset( $columns[ $column ] );
    }

    private function get_related_bookings( $booking, $active_only = false ) {
        global $wpdb;

        if ( ! $booking ) {
            return array();
        }

        $rows = array();
        $table = esc_sql( $wpdb->prefix . 'yatoon_bookings' );
        $status_sql = $active_only
            ? " AND LOWER(COALESCE(b.status,'')) NOT IN ('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','canceled_by_customer','canceled_by_seller','declined','no_show')"
            : '';

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ( ! empty( $booking->group_booking_id ) ) {
            $rows = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                "SELECT b.*, s.name AS service_name, st.name AS staff_name
                 FROM {$table} b
                 LEFT JOIN {$wpdb->prefix}yatoon_services s ON b.service_id = s.id
                 LEFT JOIN {$wpdb->prefix}yatoon_staff st ON b.staff_id = st.id
                 WHERE b.group_booking_id = %s {$status_sql}
                 ORDER BY b.service_order ASC, b.start_time ASC, b.id ASC",
                $booking->group_booking_id
            ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }

        // A manage token authorizes its explicit appointment group, not every
        // appointment sharing user-supplied contact details and a start time.
        // Legacy segments may still be joined by their exact Square booking ID.
        if ( count( $rows ) <= 1 && ! empty( $booking->square_booking_id ) ) {
            $fallback_rows = yatoon_db_get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                "SELECT b.*, s.name AS service_name, st.name AS staff_name
                 FROM {$table} b
                 LEFT JOIN {$wpdb->prefix}yatoon_services s ON b.service_id = s.id
                 LEFT JOIN {$wpdb->prefix}yatoon_staff st ON b.staff_id = st.id
                 WHERE b.square_booking_id = %s
                   {$status_sql}
                 ORDER BY b.service_order ASC, b.start_time ASC, b.id ASC",
                (string) $booking->square_booking_id
            ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( ! empty( $fallback_rows ) ) {
                $rows = array_merge( $rows, $fallback_rows );
            }
        }

        if ( empty( $rows ) && ( ! $active_only || ! $this->is_cancelled_status( $booking->status ) ) ) {
            $rows = array( $booking );
        }

        $unique = array();
        foreach ( $rows as $row ) {
            $unique[ intval( $row->id ) ] = $row;
        }

        return array_values( $unique );
    }

    /** Return customer-visible add-ons such as Custom Design / Nail Art. */
    private function get_booking_addon_labels( $booking_id, $service_name = '' ) {
        global $wpdb;
        $options = yatoon_db_get_results( $wpdb->prepare(
            "SELECT o.name, o.group_name
             FROM {$wpdb->prefix}yatoon_booking_options bo
             INNER JOIN {$wpdb->prefix}yatoon_service_options o ON o.id = bo.option_id
             WHERE bo.booking_id = %d
             ORDER BY bo.id ASC",
            absint( $booking_id )
        ) );
        $labels = array();
        foreach ( (array) $options as $option ) {
            $name = trim( (string) ( $option->name ?? '' ) );
            if ( $name === '' || 0 === strcasecmp( $name, trim( (string) $service_name ) ) ) {
                continue;
            }
            $is_addon = 0 === strcasecmp( trim( (string) ( $option->group_name ?? '' ) ), 'Add-on' )
                || preg_match( '/(?:custom\s*design|nail\s*art)/i', $name );
            if ( $is_addon ) {
                $labels[] = $name;
            }
        }
        return array_values( array_unique( $labels ) );
    }

    private function get_active_service( $service_id ) {
        global $wpdb;
        return yatoon_db_get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_services WHERE id = %d AND is_active = 1 AND is_addon_only = 0 LIMIT 1",
            absint( $service_id )
        ) );
    }
}
