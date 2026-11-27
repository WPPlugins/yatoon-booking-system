<?php
/**
 * Mirroring a service change onto a Square-owned booking, with rollback.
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

trait Yatoon_Manage_Square {

    private function square_staff_ids_for_variation( $variation_id ) {
        if ( ! $variation_id || ! class_exists( 'YATOON_Square_API' ) ) {
            return null;
        }
        $api = new YATOON_Square_API();
        $response = $api->get_team_member_booking_profiles();
        if ( is_wp_error( $response ) ) {
            return null;
        }
        $has_assignments = false;
        $allowed = array();
        foreach ( (array) ( $response['team_member_booking_profiles'] ?? array() ) as $profile ) {
            $ids = array_map( 'strval', (array) ( $profile['service_variation_ids'] ?? array() ) );
            if ( ! $ids ) {
                continue;
            }
            $has_assignments = true;
            if ( in_array( (string) $variation_id, $ids, true ) && ! empty( $profile['team_member_id'] ) ) {
                $allowed[ (string) $profile['team_member_id'] ] = true;
            }
        }
        return $has_assignments ? $allowed : null;
    }

    private function get_square_staff_bookable_variation_ids( $square_api, $staff_square_id ) {
        $staff_square_id = (string) $staff_square_id;
        if ( $staff_square_id === '' || ! method_exists( $square_api, 'get_team_member_booking_profiles' ) ) {
            return array();
        }

        $profiles = $square_api->get_team_member_booking_profiles();
        if ( is_wp_error( $profiles ) || empty( $profiles['team_member_booking_profiles'] ) ) {
            return array();
        }

        foreach ( (array) $profiles['team_member_booking_profiles'] as $profile ) {
            if ( (string) ( $profile['team_member_id'] ?? '' ) !== $staff_square_id ) {
                continue;
            }
            return array_values( array_filter( array_map( 'strval', (array) ( $profile['service_variation_ids'] ?? array() ) ) ) );
        }

        return array();
    }

    private function add_square_variation_candidate( array &$candidates, $square_api, $variation_id, $version = 0, $duration = 0 ) {
        $variation_id = (string) $variation_id;
        if ( $variation_id === '' ) {
            return;
        }

        $cat = $square_api->get_catalog_object( $variation_id );
        if ( ! is_wp_error( $cat ) && isset( $cat['object']['type'] ) && $cat['object']['type'] === 'ITEM' ) {
            foreach ( (array) ( $cat['object']['item_data']['variations'] ?? array() ) as $variation ) {
                if ( ! empty( $variation['id'] ) ) {
                    $candidates[ (string) $variation['id'] ] = array(
                        'id'       => (string) $variation['id'],
                        'version'  => intval( $variation['version'] ?? 0 ),
                        'duration' => max( 1, intval( $duration ) ),
                    );
                }
            }
            return;
        }

        if ( ! $version && ! is_wp_error( $cat ) && isset( $cat['object']['version'] ) ) {
            $version = intval( $cat['object']['version'] );
        }

        $candidates[ $variation_id ] = array(
            'id'       => $variation_id,
            'version'  => intval( $version ),
            'duration' => max( 1, intval( $duration ) ),
        );
    }

    private function get_square_variation_for_service( $service, $square_api, $booking_id = 0, $staff_square_id = '', $preferred_variation_id = '' ) {
        global $wpdb;

        if ( ! $service ) {
            return null;
        }

        $candidates = array();
        if ( $preferred_variation_id !== '' ) {
            $this->add_square_variation_candidate( $candidates, $square_api, $preferred_variation_id, 0, intval( $service->duration_minutes ) );
        }

        if ( $booking_id ) {
            $booking_options = yatoon_db_get_results( $wpdb->prepare(
                "SELECT o.square_id, o.square_version, o.duration_minutes
                 FROM {$wpdb->prefix}yatoon_booking_options bo
                 INNER JOIN {$wpdb->prefix}yatoon_service_options o ON o.id = bo.option_id
                 WHERE bo.booking_id = %d
                   AND o.service_id = %d
                   AND o.square_id != ''
                   AND (o.group_name IS NULL OR o.group_name = '' OR o.group_name != 'Add-on')
                 ORDER BY bo.id ASC
                 LIMIT 5",
                absint( $booking_id ),
                intval( $service->id )
            ) );
            foreach ( (array) $booking_options as $option ) {
                $this->add_square_variation_candidate( $candidates, $square_api, $option->square_id, $option->square_version ?? 0, $option->duration_minutes ?: $service->duration_minutes );
            }
        }

        $options = yatoon_db_get_results( $wpdb->prepare(
            "SELECT square_id, square_version, duration_minutes
             FROM {$wpdb->prefix}yatoon_service_options
             WHERE service_id = %d
               AND square_id != ''
             ORDER BY CASE WHEN group_name = 'Add-on' THEN 1 ELSE 0 END, sort_order ASC, id ASC
             LIMIT 20",
            intval( $service->id )
        ) );
        foreach ( (array) $options as $option ) {
            $this->add_square_variation_candidate( $candidates, $square_api, $option->square_id, $option->square_version ?? 0, $option->duration_minutes ?: $service->duration_minutes );
        }

        if ( ! empty( $service->square_id ) ) {
            $this->add_square_variation_candidate( $candidates, $square_api, $service->square_id, $service->square_version ?? 0, $service->duration_minutes );
        }

        if ( empty( $candidates ) ) {
            return null;
        }

        $allowed_ids = $this->get_square_staff_bookable_variation_ids( $square_api, $staff_square_id );
        if ( $preferred_variation_id !== '' && isset( $candidates[ $preferred_variation_id ] ) ) {
            if ( empty( $allowed_ids ) || in_array( $preferred_variation_id, $allowed_ids, true ) ) {
                return $candidates[ $preferred_variation_id ];
            }
            return new WP_Error( 'square_staff_service_not_bookable', __( 'The selected staff member is not enabled for that service in Square. Please choose a different staff member or contact us for help.', 'yatoon-booking-system' ) );
        }

        if ( ! empty( $allowed_ids ) ) {
            $allowed = array_fill_keys( $allowed_ids, true );
            foreach ( $candidates as $candidate_id => $candidate ) {
                if ( isset( $allowed[ $candidate_id ] ) ) {
                    return $candidate;
                }
            }
            return new WP_Error( 'square_staff_service_not_bookable', __( 'The selected staff member is not enabled for that service in Square. Please choose a different staff member or contact us for help.', 'yatoon-booking-system' ) );
        }

        return reset( $candidates );
    }

    private function square_sorted_ids( $ids ) {
        $ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
        sort( $ids, SORT_NUMERIC );
        return $ids;
    }

    /**
     * Split a Square booking's segments by local row, in order: each row's service segment
     * followed by the segments of its add-ons that are separate Square services. Returns
     * booking id => segments, or null when the segments do not line up with the local rows.
     */
    private function square_segment_slices( array $old_rows, array $current_segments ) {
        global $wpdb;
        $segments = array_values( $current_segments );
        $cursor = 0;
        $slices = array();
        foreach ( array_values( $old_rows ) as $row ) {
            if ( ! isset( $segments[ $cursor ] ) ) {
                return null;
            }
            $booking_id = intval( $row->id );
            $slice = array( $segments[ $cursor ] );
            ++$cursor;
            $addon_variations = array_map( 'strval', (array) yatoon_db_get_col( $wpdb->prepare(
                "SELECT o.square_id FROM {$wpdb->prefix}yatoon_booking_options bo
                 INNER JOIN {$wpdb->prefix}yatoon_service_options o ON o.id=bo.option_id
                 WHERE bo.booking_id=%d AND o.group_name='Add-on' AND o.square_id!=''
                 ORDER BY o.sort_order ASC, o.id ASC",
                $booking_id
            ) ) );
            while ( $addon_variations && isset( $segments[ $cursor ] ) ) {
                $position = array_search( (string) ( $segments[ $cursor ]['service_variation_id'] ?? '' ), $addon_variations, true );
                if ( false === $position ) {
                    break;
                }
                unset( $addon_variations[ $position ] );
                $slice[] = $segments[ $cursor ];
                ++$cursor;
            }
            $slices[ $booking_id ] = $slice;
        }
        return $cursor === count( $segments ) ? $slices : null;
    }

    private function clean_square_segment_for_update( array $segment ) {
        $allowed = array(
            'duration_minutes'          => true,
            'service_variation_id'      => true,
            'service_variation_version' => true,
            'team_member_id'            => true,
        );

        $clean = array();
        foreach ( $segment as $key => $value ) {
            if ( isset( $allowed[ $key ] ) ) {
                $clean[ $key ] = $value;
            }
        }

        return $clean;
    }

    /**
     * Confirm that Square already contains the exact service/staff schedule
     * requested by Change Services. This recovers the common ambiguous-write
     * case where Square committed a PUT but WordPress received a timeout or an
     * unusable response and would otherwise create a false pending request.
     */
    private function square_booking_matches_segments( array $booking, array $expected_segments ) {
        $actual_segments = isset( $booking['appointment_segments'] ) && is_array( $booking['appointment_segments'] )
            ? array_values( $booking['appointment_segments'] )
            : array();
        $expected_segments = array_values( $expected_segments );

        if ( count( $actual_segments ) !== count( $expected_segments ) ) {
            return false;
        }

        foreach ( $expected_segments as $index => $expected ) {
            $actual = $actual_segments[ $index ] ?? array();
            if (
                (string) ( $actual['service_variation_id'] ?? '' ) !== (string) ( $expected['service_variation_id'] ?? '' )
                || (string) ( $actual['team_member_id'] ?? '' ) !== (string) ( $expected['team_member_id'] ?? '' )
                || intval( $actual['duration_minutes'] ?? 0 ) !== intval( $expected['duration_minutes'] ?? 0 )
            ) {
                return false;
            }
        }

        return true;
    }

    private function recover_applied_square_change( $square_api, $square_booking_id, array $expected_segments, $update_response = null ) {
        $booking = is_array( $update_response ) && ! empty( $update_response['booking'] )
            ? $update_response['booking']
            : null;

        if ( ! is_array( $booking ) || ! $this->square_booking_matches_segments( $booking, $expected_segments ) ) {
            $verify_response = $square_api->get_booking( $square_booking_id );
            $booking = ! is_wp_error( $verify_response ) && ! empty( $verify_response['booking'] )
                ? $verify_response['booking']
                : null;
        }

        if ( ! is_array( $booking ) || ! $this->square_booking_matches_segments( $booking, $expected_segments ) ) {
            return false;
        }

        return true;
    }

    private function square_errors_to_message( $errors ) {
        $parts = array();
        foreach ( (array) $errors as $error ) {
            if ( ! is_array( $error ) ) {
                continue;
            }
            $piece = $error['detail'] ?? $error['code'] ?? $error['field'] ?? '';
            if ( ! empty( $error['field'] ) && strpos( (string) $piece, (string) $error['field'] ) === false ) {
                $piece = $error['field'] . ': ' . $piece;
            }
            if ( $piece !== '' ) {
                $parts[] = $piece;
            }
        }
        return implode( '; ', array_filter( $parts ) );
    }

    private function build_square_booking_payload_from_response( array $booking, array $segments, DateTime $start_dt ) {
        $start_utc = ( clone $start_dt )->setTimezone( new DateTimeZone( 'UTC' ) );
        $payload = array(
            'location_id'          => $booking['location_id'] ?? get_option( 'yatoon_square_location_id' ),
            'customer_id'          => $booking['customer_id'] ?? '',
            'start_at'             => $start_utc->format( 'Y-m-d\TH:i:s\Z' ),
            'appointment_segments' => $segments,
        );

        foreach ( array( 'customer_note', 'seller_note' ) as $field ) {
            if ( ! empty( $booking[ $field ] ) ) {
                $payload[ $field ] = $booking[ $field ];
            }
        }

        return array_filter( $payload, static function ( $value ) {
            return $value !== '' && $value !== null;
        } );
    }

    /** Final live Square conflict check, excluding every booking changed in this save. */
    private function square_staff_windows_free( $square_api, array $prepared, $current_square_booking_ids ) {
        if ( empty( $prepared ) || ! method_exists( $square_api, 'list_bookings' ) ) {
            return true;
        }
        $first = clone $prepared[0]['start'];
        $last = clone $prepared[ count( $prepared ) - 1 ]['end'];
        $range_start = ( clone $first )->setTime( 0, 0 )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
        $range_end = ( clone $last )->setTime( 23, 59, 59 )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
        $bookings = array();
        $cursor = null;
        $pages = 0;
        do {
            $response = $square_api->list_bookings( $range_start, $range_end, $cursor );
            if ( is_wp_error( $response ) ) {
                return new WP_Error( 'square_availability_check_failed', __( 'Square could not confirm this opening right now, so the appointment was not changed. Try again in a moment or ask the salon to sync Square.', 'yatoon-booking-system' ) );
            }
            $bookings = array_merge( $bookings, (array) ( $response['bookings'] ?? array() ) );
            $cursor = (string) ( $response['cursor'] ?? '' );
            ++$pages;
        } while ( $cursor && $pages < 10 );

        $requested = array();
        foreach ( $prepared as $entry ) {
            $staff_square_id = (string) ( $entry['staff']->square_id ?? '' );
            if ( $staff_square_id ) {
                $requested[ $staff_square_id ][] = array(
                    ( clone $entry['start'] )->setTimezone( new DateTimeZone( 'UTC' ) ),
                    ( clone $entry['end'] )->setTimezone( new DateTimeZone( 'UTC' ) ),
                );
            }
        }
        $excluded_square_ids = array_fill_keys( array_filter( array_map( 'strval', (array) $current_square_booking_ids ) ), true );
        foreach ( $bookings as $booking ) {
            if ( isset( $excluded_square_ids[ (string) ( $booking['id'] ?? '' ) ] ) ) {
                continue;
            }
            if ( in_array( strtoupper( (string) ( $booking['status'] ?? '' ) ), array( 'CANCELLED_BY_CUSTOMER', 'CANCELLED_BY_SELLER', 'DECLINED', 'NO_SHOW' ), true ) || empty( $booking['start_at'] ) ) {
                continue;
            }
            try {
                $busy_start = new DateTime( $booking['start_at'] );
            } catch ( Exception $e ) {
                continue;
            }
            foreach ( (array) ( $booking['appointment_segments'] ?? array() ) as $segment ) {
                $busy_end = ( clone $busy_start )->modify( '+' . max( 1, absint( $segment['duration_minutes'] ?? 0 ) ) . ' minutes' );
                $staff_square_id = (string) ( $segment['team_member_id'] ?? '' );
                foreach ( (array) ( $requested[ $staff_square_id ] ?? array() ) as $window ) {
                    if ( $busy_start < $window[1] && $busy_end > $window[0] ) {
                        return new WP_Error( 'square_staff_conflict', __( 'That staff member is no longer free for this time. The appointment was not changed; choose another available staff member or Any staff.', 'yatoon-booking-system' ) );
                    }
                }
                $busy_start = clone $busy_end;
            }
        }
        return true;
    }

    private function recreate_square_booking_after_change( $square_api, $square_booking_id, array $current_booking, array $new_segments, DateTime $start_dt, $version ) {
        $old_segments = array();
        foreach ( (array) ( $current_booking['appointment_segments'] ?? array() ) as $segment ) {
            if ( is_array( $segment ) ) {
                $old_segments[] = $this->clean_square_segment_for_update( $segment );
            }
        }

        $create_payload = $this->build_square_booking_payload_from_response( $current_booking, $new_segments, $start_dt );
        $hours_check = $square_api->validate_booking_staff_hours( $create_payload );
        if ( is_wp_error( $hours_check ) ) {
            return $hours_check;
        }

        $cancel_resp = $square_api->cancel_booking( $square_booking_id, $version );
        if ( is_wp_error( $cancel_resp ) ) {
            return new WP_Error( 'square_replace_cancel_failed', sprintf(
                /* translators: %s: Square error message. */
                __( 'Square could not replace the booking: %s', 'yatoon-booking-system' ),
                $cancel_resp->get_error_message()
            ) );
        }

        $create_resp = $square_api->create_booking( $create_payload );
        if ( is_wp_error( $create_resp ) || empty( $create_resp['booking']['id'] ) ) {
            if ( ! empty( $old_segments ) ) {
                $restore_payload = $this->build_square_booking_payload_from_response( $current_booking, $old_segments, $start_dt );
                $square_api->create_booking( $restore_payload );
            }
            $message = is_wp_error( $create_resp )
                ? $create_resp->get_error_message()
                : $this->square_errors_to_message( $create_resp['errors'] ?? array() );
            return new WP_Error( 'square_replace_create_failed', sprintf(
                /* translators: %s: Square error message. */
                __( 'Square could not create the changed appointment: %s', 'yatoon-booking-system' ),
                $message ?: __( 'Please contact us for help.', 'yatoon-booking-system' )
            ) );
        }

        return array(
            'square_booking_id' => (string) $create_resp['booking']['id'],
            'mode'              => 'recreated',
        );
    }

    /** Refresh only the recognised Yatoon-generated clause; keep merchant text intact. */
    private function refresh_square_any_staff_note( $note, array $prepared, array $old_rows ) {
        $note = (string) $note;
        if ( 0 !== strpos( $note, 'Online booking by ' ) ) {
            return $note;
        }
        $marker = '. Booked with any available staff: ';
        $new_names = array();
        foreach ( $prepared as $entry ) {
            $entry_any = array_key_exists( 'is_any_staff', $entry )
                ? ! empty( $entry['is_any_staff'] )
                : ( isset( $entry['requested_staff_id'] ) && 0 === (int) $entry['requested_staff_id'] );
            if ( $entry_any ) {
                $new_names[] = (string) $entry['service']->name;
            }
        }
        $replacement = $new_names ? $marker . implode( ', ', $new_names ) : '';
        $offset = strpos( $note, $marker );
        if ( false === $offset ) {
            // Only extend a plain generated note, never arbitrary merchant prose.
            $prefix = 'Online booking by ' . (string) ( $old_rows[0]->customer_name ?? '' );
            if ( $replacement && $note === $prefix ) {
                return $note . $replacement;
            }
            return $note;
        }
        $all_names = array();
        $any_names = array();
        foreach ( $old_rows as $row ) {
            $name = (string) ( $row->service_name ?? '' );
            if ( '' !== $name ) {
                $all_names[] = $name;
                if ( ! empty( $row->is_any_staff ) ) { $any_names[] = $name; }
            }
        }
        $candidates = array_filter( array_unique( array(
            implode( ', ', $all_names ), implode( ', ', $any_names ), implode( ', ', $new_names ),
        ) ) );
        usort( $candidates, static function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
        foreach ( $candidates as $names ) {
            $old_clause = $marker . $names;
            if ( substr( $note, $offset, strlen( $old_clause ) ) !== $old_clause ) { continue; }
            $tail = substr( $note, $offset + strlen( $old_clause ) );
            // A longer service name or a manually rewritten clause is not ours to erase.
            if ( '' !== $tail && ! preg_match( '/^(?:\r|\n|\. |; )/', $tail ) ) { continue; }
            return substr( $note, 0, $offset ) . $replacement . $tail;
        }
        return $note;
    }

    private function sync_square_changed_services( $square_booking_id, array $prepared, DateTime $start_dt, array $old_rows = array(), $execute = true, array $exclude_square_ids = array() ) {
        if ( ! class_exists( 'YATOON_Square_API' ) ) {
            return new WP_Error( 'square_unavailable', __( 'Square is not available. Please contact us to change services.', 'yatoon-booking-system' ) );
        }

        $square_api = new YATOON_Square_API();
        $sq_resp = $square_api->get_booking( $square_booking_id );
        if ( is_wp_error( $sq_resp ) || empty( $sq_resp['booking'] ) || ! is_array( $sq_resp['booking'] ) ) {
            $details = is_wp_error( $sq_resp ) ? $sq_resp->get_error_message() : __( 'Square returned no booking data.', 'yatoon-booking-system' );
            return new WP_Error( 'square_booking_load_failed', sprintf(
                /* translators: %s: Square error message. */
                __( 'Square could not verify the existing appointment: %s', 'yatoon-booking-system' ),
                $details
            ) );
        }
        $version = null;
        $current_segments = array();
        $version = isset( $sq_resp['booking']['version'] ) ? intval( $sq_resp['booking']['version'] ) : null;
        $current_segments = isset( $sq_resp['booking']['appointment_segments'] ) && is_array( $sq_resp['booking']['appointment_segments'] )
            ? $sq_resp['booking']['appointment_segments']
            : array();

        $old_by_id = array();
        $old_index_by_id = array();
        foreach ( array_values( $old_rows ) as $old_index => $old_row ) {
            $old_by_id[ intval( $old_row->id ) ] = $old_row;
            $old_index_by_id[ intval( $old_row->id ) ] = $old_index;
        }
        // Square segments that belong to each local row: its service, then any add-on that is
        // booked as its own Square service. Rows that keep their service reuse them unchanged.
        $old_slices = $this->square_segment_slices( $old_rows, $current_segments );

        $segments = array();
        $staff_swapped = false;
        foreach ( $prepared as $entry ) {
            $service = $entry['service'];
            $staff   = $entry['staff'];
            $booking_id = intval( $entry['booking_id'] ?? 0 );
            if ( $booking_id && isset( $old_by_id[ $booking_id ], $old_index_by_id[ $booking_id ] ) ) {
                $old_row = $old_by_id[ $booking_id ];
                $old_index = $old_index_by_id[ $booking_id ];
                $addons_kept = ! isset( $entry['addon_ids'] ) || ! class_exists( 'YATOON_Manage_Service_Catalog' )
                    || YATOON_Manage_Service_Catalog::current_addon_ids( $booking_id ) === $this->square_sorted_ids( $entry['addon_ids'] );
                $new_staff = intval( $old_row->staff_id ) !== intval( $staff->id );
                if (
                    intval( $old_row->service_id ) === intval( $service->id )
                    && ( ! $new_staff || '' !== (string) ( $staff->square_id ?? '' ) )
                    && ( ! class_exists( 'YATOON_Manage_Service_Catalog' )
                        || YATOON_Manage_Service_Catalog::current_main_option_id( $booking_id ) === absint( $entry['option_id'] ?? 0 ) )
                    && $addons_kept
                ) {
                    // Same services: keep Square's own segments, minutes included (add-on time chosen
                    // in Square stays). Another staff member only takes over those segments.
                    $kept = null;
                    if ( null !== $old_slices && ! empty( $old_slices[ $booking_id ] ) ) {
                        $kept = $old_slices[ $booking_id ];
                    } elseif ( null === $old_slices && count( $current_segments ) === count( $old_rows )
                        && isset( $current_segments[ $old_index ] )
                        && ! empty( $current_segments[ $old_index ]['service_variation_id'] ) ) {
                        $kept = array( $current_segments[ $old_index ] );
                    }
                    if ( null !== $kept ) {
                        foreach ( $kept as $kept_segment ) {
                            $kept_segment = $this->clean_square_segment_for_update( $kept_segment );
                            if ( $new_staff ) {
                                $kept_segment['team_member_id'] = (string) $staff->square_id;
                                $staff_swapped = true;
                            }
                            $segments[] = $kept_segment;
                        }
                        continue;
                    }
                }
            }

            $selected_variation_id = (string) ( $service->selected_option_square_id ?? '' );
            $preferred_variation_id = $selected_variation_id ?: ( (
                $booking_id
                && isset( $old_by_id[ $booking_id ], $old_index_by_id[ $booking_id ], $current_segments[ $old_index_by_id[ $booking_id ] ]['service_variation_id'] )
                && intval( $old_by_id[ $booking_id ]->service_id ) === intval( $service->id )
            )
                ? (string) $current_segments[ $old_index_by_id[ $booking_id ] ]['service_variation_id']
                : '' );
            // The service segment is the service alone; add-ons get their own segments below.
            $variation_service = clone $service;
            if ( isset( $service->main_duration_minutes ) ) {
                $variation_service->duration_minutes = max( 1, (int) $service->main_duration_minutes );
            }
            $variation = $this->get_square_variation_for_service( $variation_service, $square_api, intval( $entry['booking_id'] ?? 0 ), (string) ( $staff->square_id ?? '' ), $preferred_variation_id );
            if ( is_wp_error( $variation ) ) {
                return $variation;
            }
            if ( ! $variation || empty( $variation['id'] ) || empty( $staff->square_id ) ) {
                return new WP_Error( 'square_mapping_missing', __( 'One of the selected services or staff members is not fully synced with Square. Please contact us to change this appointment.', 'yatoon-booking-system' ) );
            }
            $segment = array(
                'duration_minutes'     => max( 1, intval( $variation['duration'] ) ),
                'service_variation_id' => (string) $variation['id'],
                'team_member_id'       => (string) $staff->square_id,
            );
            if ( ! empty( $variation['version'] ) ) {
                $segment['service_variation_version'] = intval( $variation['version'] );
            }
            $segments[] = $this->clean_square_segment_for_update( $segment );
            // Add-ons follow their service: one made from a separate Square service gets its own
            // segment, as on the booking page. One without a Square service adds no time in Square.
            foreach ( (array) ( $service->selected_addons ?? array() ) as $addon ) {
                $addon_segment = $square_api->booking_addon_segment( $addon, (string) $staff->square_id );
                if ( is_wp_error( $addon_segment ) ) {
                    return $addon_segment;
                }
                if ( $addon_segment ) {
                    $segments[] = $this->clean_square_segment_for_update( $addon_segment );
                }
            }
        }

        if ( empty( $exclude_square_ids ) ) {
            $exclude_square_ids = array( $square_booking_id );
        }
        $live_safety = $this->square_staff_windows_free( $square_api, $prepared, $exclude_square_ids );
        if ( is_wp_error( $live_safety ) ) {
            return $live_safety;
        }
        if ( $staff_swapped ) {
            // Square's minutes can run longer than this site's (add-ons chosen in Square): check the
            // new staff member is free for the segments exactly as Square will hold them.
            $windows = array();
            $cursor = clone $start_dt;
            foreach ( $segments as $segment ) {
                $end = ( clone $cursor )->modify( '+' . max( 1, (int) ( $segment['duration_minutes'] ?? 0 ) ) . ' minutes' );
                $windows[] = array( 'start' => clone $cursor, 'end' => $end, 'staff' => (object) array( 'square_id' => (string) ( $segment['team_member_id'] ?? '' ) ) );
                $cursor = $end;
            }
            $segment_safety = $this->square_staff_windows_free( $square_api, $windows, $exclude_square_ids );
            if ( is_wp_error( $segment_safety ) ) {
                return $segment_safety;
            }
        }

        $native_addons = yatoon_square_booking_has_native_addons( $sq_resp['booking'] ?? array() );
        $drop_native = false;
        $segments_unchanged = yatoon_square_segments_unchanged( $current_segments, $segments );
        if ( $native_addons && ! $segments_unchanged && ! yatoon_square_segments_same_services( $current_segments, $segments ) ) {
            // Square never discloses its own add-ons, so a changed service replaces them. Ask first.
            if ( ! $this->square_addons_confirmed ) {
                return new WP_Error( 'square_addons_confirm', yatoon_square_addons_confirm_message() );
            }
            $drop_native = true;
            $this->square_addons_dropped = true;
        }
        $start_utc = ( clone $start_dt )->setTimezone( new DateTimeZone( 'UTC' ) );
        $seller_note = $this->refresh_square_any_staff_note( $sq_resp['booking']['seller_note'] ?? '', $prepared, $old_rows );
        $idempotency_key = 'yatoon-change-' . substr( hash( 'sha256', $square_booking_id . '|' . $start_utc->format( 'c' ) . '|' . wp_json_encode( $segments ) . '|' . $seller_note ), 0, 48 );
        $plan = array(
            'api'                   => $square_api,
            'square_booking_id'     => (string) $square_booking_id,
            'version'               => $version,
            'start_at'              => $start_utc->format( 'Y-m-d\TH:i:s\Z' ),
            'segments'              => $segments,
            'idempotency_key'       => $idempotency_key,
            'original_booking'      => $sq_resp['booking'],
            'seller_note'           => $seller_note,
            // Only an untouched set of segments is left out of the update; another staff member is sent.
            'native_addons'         => $native_addons && $segments_unchanged,
            'drop_native'           => $drop_native,
        );
        if ( ! $execute ) {
            return array( 'square_booking_id' => (string) $square_booking_id, 'mode' => 'prepared', 'plan' => $plan );
        }

        return $this->apply_square_change_plan( $plan );
    }

    private function apply_square_change_plan( array $plan ) {
        $square_api = $plan['api'];
        $square_booking_id = (string) $plan['square_booking_id'];
        $segments = (array) $plan['segments'];
        $update_data = array( 'start_at' => (string) $plan['start_at'], 'appointment_segments' => $segments );
        if ( ! empty( $plan['native_addons'] ) ) { unset( $update_data['appointment_segments'] ); }
        // The customer was told the add-ons chosen in Square go with this change.
        if ( ! empty( $plan['drop_native'] ) ) { $update_data['_allow_native_addon_change'] = true; }
        if ( array_key_exists( 'seller_note', $plan ) ) { $update_data['seller_note'] = $plan['seller_note']; }
        $update_resp = $square_api->update_booking(
            $square_booking_id,
            $update_data,
            $plan['version'],
            (string) $plan['idempotency_key']
        );

        if ( is_wp_error( $update_resp ) ) {
            if ( $this->recover_applied_square_change( $square_api, $square_booking_id, $segments ) ) {
                return array(
                    'square_booking_id' => (string) $square_booking_id,
                    'mode'              => 'verified_after_ambiguous_response',
                );
            }
            return new WP_Error( 'square_update_failed', sprintf(
                /* translators: %s: Square error message. */
                __( 'Square could not update the services: %s', 'yatoon-booking-system' ),
                $update_resp->get_error_message()
            ), array( 'ambiguous' => true ) );
        }
        if ( isset( $update_resp['errors'] ) ) {
            if ( $this->recover_applied_square_change( $square_api, $square_booking_id, $segments, $update_resp ) ) {
                return array(
                    'square_booking_id' => (string) $square_booking_id,
                    'mode'              => 'verified_after_ambiguous_response',
                );
            }
            $details = $this->square_errors_to_message( $update_resp['errors'] );
            return new WP_Error( 'square_update_failed', $details ? sprintf(
                /* translators: %s: Square error message. */
                __( 'Square could not update the services: %s', 'yatoon-booking-system' ),
                $details
            ) : __( 'Square could not update the services. Please contact us for help.', 'yatoon-booking-system' ) );
        }

        return array(
            'square_booking_id' => (string) $square_booking_id,
            'mode'              => 'updated',
        );
    }

    /** Restore the exact start and segments captured before a multi-booking save. */
    private function rollback_square_change_plan( array $plan ) {
        $square_api = $plan['api'];
        $square_booking_id = (string) $plan['square_booking_id'];
        $original = (array) ( $plan['original_booking'] ?? array() );
        $original_segments = array();
        foreach ( (array) ( $original['appointment_segments'] ?? array() ) as $segment ) {
            if ( is_array( $segment ) ) {
                $original_segments[] = $this->clean_square_segment_for_update( $segment );
            }
        }
        if ( empty( $original['start_at'] ) || empty( $original_segments ) ) {
            return false;
        }

        $current = $square_api->get_booking( $square_booking_id );
        if ( is_wp_error( $current ) || empty( $current['booking'] ) ) {
            return false;
        }
        $current_version = isset( $current['booking']['version'] ) ? intval( $current['booking']['version'] ) : null;
        $restore_note = (string) ( $current['booking']['seller_note'] ?? '' );
        $sent_note = (string) ( $plan['seller_note'] ?? '' );
        if ( array_key_exists( 'seller_note', $plan ) && $restore_note === $sent_note ) {
            $restore_note = (string) ( $original['seller_note'] ?? '' );
        } elseif ( '' !== $sent_note && 0 === strpos( $restore_note, $sent_note ) ) {
            $tail = substr( $restore_note, strlen( $sent_note ) );
            if ( preg_match( '/^(?:\r|\n|\. |; )/', $tail ) ) {
                $restore_note = (string) ( $original['seller_note'] ?? '' ) . $tail;
            }
        }
        $idempotency_key = 'yatoon-rollback-' . substr( hash( 'sha256', $square_booking_id . '|' . $original['start_at'] . '|' . wp_json_encode( $original_segments ) . '|' . $restore_note ), 0, 46 );
        $response = $square_api->update_booking(
            $square_booking_id,
            array_merge(
                array(
                    'start_at'    => (string) $original['start_at'],
                    'seller_note' => $restore_note,
                ),
                empty( $plan['native_addons'] ) ? array( 'appointment_segments' => $original_segments ) : array()
            ),
            $current_version,
            $idempotency_key
        );
        $restored = ! is_wp_error( $response ) && empty( $response['errors'] ) && ! empty( $response['booking'] )
            ? $response['booking']
            : null;
        if ( ! is_array( $restored ) ) {
            $verify = $square_api->get_booking( $square_booking_id );
            $restored = ! is_wp_error( $verify ) && ! empty( $verify['booking'] ) ? $verify['booking'] : null;
        }
        return is_array( $restored )
            && $this->square_booking_matches_segments( $restored, $original_segments )
            && strtotime( (string) ( $restored['start_at'] ?? '' ) ) === strtotime( (string) $original['start_at'] );
    }
}
