<?php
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
     * Staff changes Square confirmed for each offered reschedule time (4.9.0).
     * Filled by square_reschedule_slots(); keyed by local 'Y-m-d H:i:s'. Kept on
     * the server so the browser can never choose who does the appointment.
     *
     * @var array
     */
    private $yatoon_sq_reschedule_teams = array();

    /**
     * Return slots that can fit every service row in an appointment group.
     */
    private function staff_window_available( $staff_id, DateTime $start, DateTime $end, array $group_rows, $stage_row ) {
        global $wpdb;
        $group_ids = array_map( static function ( $row ) {
            return intval( $row->id );
        }, $group_rows );
        if($stage_row && 'local' === $this->get_active_platform()) {
            $conflict=YATOON_Business_Hours::staff_has_buffered_conflict($staff_id,$stage_row->service_id,$start,$end,$group_ids,$stage_row->id);
            if($conflict || YATOON_Business_Hours::staff_stage_reason($stage_row->service_id,$staff_id,$start,$end,absint($stage_row->location_id??0),$stage_row->id)) return false;
            return true;
        }
        $existing=YATOON_Business_Hours::get_booked_slots_public($start->format('Y-m-d'),$staff_id,$start->getTimezone());
        $existing=array_values(array_filter($existing,static function($b)use($group_ids){return !in_array(absint($b->id??0),$group_ids,true);}));
        if(YATOON_Business_Hours::has_conflict($start,$end,$existing)) return false;

        // A staff member with zero other bookings on a given day is trivially
        // "available" by the check above alone, even if they simply don't
        // work that day (time off, day off, etc.). The real booking form
        // already excludes staff on time off via YATOON_Business_Hours; this
        // path must use the same check, or Change Services can silently
        // hand a service to someone who isn't scheduled to work at all.
        if ( class_exists( 'YATOON_Business_Hours' ) ) {
            $local_tz = $start->getTimezone();
            if ( YATOON_Business_Hours::has_staff_time_off_conflict( $staff_id, $start, $end, $local_tz ) ) {
                return false;
            }
        }

        return true;
    }

    private function get_reschedule_slots_for_booking( $booking, $date ) {
        $this->yatoon_sq_reschedule_teams = array();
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

        // 4.9.0: Square appointments take their times straight from Square (plus the
        // employee's Yatoon schedule, time off and notice rules). Starting from the
        // WordPress opening hours hid real Square openings whenever the two calendars
        // were not set up identically.
        $square_ready = 'square' === $this->get_active_platform();
        foreach ( $rows as $row ) {
            if ( empty( $row->square_booking_id ) ) {
                $square_ready = false;
                break;
            }
        }
        if ( $square_ready ) {
            return $this->square_reschedule_slots( $rows, $base_old, $date, $tz );
        }

        $exclude_ids = array_map( static function ( $row ) {
            return intval( $row->id );
        }, $rows );
        $slots = Yatoon_Business_Hours::get_available_slots_for_date(
            $date,
            intval( $base_row->service_id ),
            intval( $base_row->staff_id ),
            $exclude_ids,
            $tz,
            max(1,(int)ceil(((new DateTime($base_row->end_time,$tz))->getTimestamp()-$base_old->getTimestamp())/60)),
            absint( $base_row->location_id ?? 0 ),
            $base_row->id
        );

        if ( count( $rows ) > 1 ) {
            $slots = array_values( array_filter( $slots, function ( $slot ) use ( $rows, $base_old, $tz ) {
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
                    if ( ! $this->staff_window_available( intval( $row->staff_id ), $new_start, $new_end, $rows, $row ) ) {
                        return false;
                    }
                }
                return true;
            } ) );
        }

        // A Square-platform group with a row that never reached Square cannot be
        // moved safely; apply_square_reschedule_updates() would skip that row.
        if ( 'square' === $this->get_active_platform() ) {
            foreach ( $rows as $row ) {
                if ( ! empty( $row->square_booking_id ) ) {
                    return new WP_Error( 'square_reschedule_group_invalid', __( 'This appointment group could not be read safely. Please contact the business.', 'yatoon-booking-system' ) );
                }
            }
        }

        return $slots;
    }

    /**
     * Reschedule times for a Square appointment group (4.9.0).
     *
     * Every distinct Square booking in the group is asked with Square's own
     * reschedule search (booking_id filter), which keeps its employees and ignores
     * the booking's own current time. For a single Square booking whose services
     * were booked with "Any professional", other qualified employees are offered too
     * (square_reschedule_team_alternatives()). A group of several Square bookings
     * (guests starting together) keeps its employees so two guests can never be moved
     * onto the same person at the same time.
     *
     * @return array|WP_Error Slots: array of ['display', 'datetime'].
     */
    private function square_reschedule_slots( array $rows, DateTime $base_old, $date, DateTimeZone $tz ) {
        if ( ! class_exists( 'YATOON_Square_API' ) ) {
            return new WP_Error( 'square_reschedule_api_missing', __( 'Square availability cannot be checked right now. Please try again later.', 'yatoon-booking-system' ) );
        }
        try {
            $range_start = new DateTime( $date . ' 00:00:00', $tz );
        } catch ( Exception $exception ) {
            return new WP_Error( 'square_reschedule_date_invalid', __( 'The selected date is invalid.', 'yatoon-booking-system' ) );
        }

        $square_starts = array();
        $square_rows   = array();
        foreach ( $rows as $row ) {
            $square_id = sanitize_text_field( (string) ( $row->square_booking_id ?? '' ) );
            $row_start = $this->parse_booking_datetime( (string) ( $row->start_time ?? '' ), $tz );
            if ( '' === $square_id || ! $row_start ) {
                return new WP_Error( 'square_reschedule_group_invalid', __( 'This appointment group could not be read safely. Please contact the business.', 'yatoon-booking-system' ) );
            }
            if ( ! isset( $square_starts[ $square_id ] ) || $row_start < $square_starts[ $square_id ] ) {
                $square_starts[ $square_id ] = $row_start;
            }
            $square_rows[ $square_id ][] = $row;
        }

        // More than 24 hours is required by Square and also covers DST days and
        // guest bookings whose relative offset crosses midnight.
        $range_start->modify( '-1 day' );
        $range_end = ( clone $range_start )->modify( '+3 days' );
        $start_iso = ( clone $range_start )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
        $end_iso   = ( clone $range_end )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );

        $square_api = new YATOON_Square_API();
        $single     = 1 === count( $square_starts );
        $allowed    = null; // local datetime => true (keep the employees) or a list of options (true or team plans).
        foreach ( $square_starts as $square_id => $old_square_start ) {
            $current = $square_api->get_booking( $square_id );
            if ( is_wp_error( $current ) || empty( $current['booking']['appointment_segments'] ) ) {
                if ( function_exists( 'yatoon_safe_log' ) ) {
                    yatoon_safe_log( 'Yatoon reschedule: could not read Square booking ' . $square_id . ' before availability lookup.' );
                }
                return new WP_Error( 'square_reschedule_booking_unreadable', __( 'Square could not confirm the current appointment before showing reschedule times. Please try again.', 'yatoon-booking-system' ) );
            }
            $response = $square_api->search_reschedule_availability( $square_id, $start_iso, $end_iso );
            if ( is_wp_error( $response ) || ! is_array( $response ) || ! empty( $response['errors'] ) ) {
                if ( function_exists( 'yatoon_safe_log' ) ) {
                    yatoon_safe_log( 'Yatoon reschedule: Square availability lookup failed for booking ' . $square_id . '.' );
                }
                return new WP_Error( 'square_reschedule_availability_failed', __( 'Square could not confirm reschedule times right now. Please try again in a moment.', 'yatoon-booking-system' ) );
            }

            $offset       = $old_square_start->getTimestamp() - $base_old->getTimestamp();
            $booking_keys = array();
            foreach ( (array) ( $response['availabilities'] ?? array() ) as $availability ) {
                if ( empty( $availability['start_at'] ) || ! $this->square_reschedule_availability_matches_booking( $availability, $current['booking'] ) ) {
                    continue;
                }
                try {
                    $available_start = new DateTimeImmutable( $availability['start_at'] );
                } catch ( Exception $exception ) {
                    continue;
                }
                $candidate_base = ( new DateTimeImmutable( '@' . ( $available_start->getTimestamp() - $offset ) ) )->setTimezone( $tz );
                if ( $candidate_base->format( 'Y-m-d' ) === $date ) {
                    $booking_keys[ $candidate_base->format( 'Y-m-d H:i:s' ) ] = true;
                }
            }

            if ( $single ) {
                $alternatives = $this->square_reschedule_team_alternatives( $square_api, $current['booking'], $square_rows[ $square_id ], $old_square_start, $start_iso, $end_iso, $tz );
                foreach ( $alternatives as $timestamp => $plans ) {
                    $candidate_base = ( new DateTimeImmutable( '@' . ( (int) $timestamp - $offset ) ) )->setTimezone( $tz );
                    $key = $candidate_base->format( 'Y-m-d H:i:s' );
                    if ( $candidate_base->format( 'Y-m-d' ) !== $date ) {
                        continue;
                    }
                    foreach ( $plans as $plan_index => $plan ) {
                        $plans[ $plan_index ]['square_id'] = $square_id;
                    }
                    // The current employees are tried first; other teams follow in order.
                    $booking_keys[ $key ] = array_merge( isset( $booking_keys[ $key ] ) ? array( true ) : array(), $plans );
                }
            }

            $allowed = null === $allowed ? $booking_keys : array_intersect_key( $allowed, $booking_keys );
            if ( empty( $allowed ) ) {
                return array();
            }
        }

        $rules  = Yatoon_Business_Hours::get_service_scheduling_rules( intval( $rows[0]->service_id ) );
        $cutoff = Yatoon_Business_Hours::get_booking_cutoff( $tz, $rules['lead_minutes'] );
        $slots  = array();
        foreach ( $allowed as $key => $options ) {
            $new_base = $this->parse_booking_datetime( (string) $key, $tz );
            if ( ! $new_base || $new_base <= $cutoff || Yatoon_Business_Hours::violates_booking_horizon( $new_base, $tz ) ) {
                continue;
            }
            // Yatoon-only rules Square does not know about: time off, external
            // calendars, group sessions and location assignments. The first option
            // (current employees first) that passes them is used.
            $chosen = null;
            foreach ( is_array( $options ) ? $options : array( $options ) as $plan ) {
                $ok = true;
                foreach ( $rows as $row ) {
                    $old_start = $this->parse_booking_datetime( $row->start_time, $tz );
                    $old_end   = $this->parse_booking_datetime( $row->end_time, $tz );
                    if ( ! $old_start || ! $old_end ) {
                        $ok = false;
                        break;
                    }
                    $new_start = ( clone $new_base )->modify( ( $old_start->getTimestamp() - $base_old->getTimestamp() ) . ' seconds' );
                    $new_end   = ( clone $new_start )->modify( ( $old_end->getTimestamp() - $old_start->getTimestamp() ) . ' seconds' );
                    $staff_id  = is_array( $plan ) && isset( $plan['staff'][ (int) $row->id ] ) ? (int) $plan['staff'][ (int) $row->id ] : (int) $row->staff_id;
                    if ( '' !== Yatoon_Business_Hours::staff_stage_reason( intval( $row->service_id ), $staff_id, $new_start, $new_end, absint( $row->location_id ?? 0 ), intval( $row->id ) ) ) {
                        $ok = false;
                        break;
                    }
                }
                if ( $ok ) {
                    $chosen = $plan;
                    break;
                }
            }
            if ( null === $chosen ) {
                continue;
            }
            $plan = $chosen;
            $slots[ $key ] = array(
                'display'  => $new_base->format( 'g:i A' ),
                'datetime' => $new_base->format( 'Y-m-d H:i:s' ),
            );
            if ( is_array( $plan ) ) {
                $this->yatoon_sq_reschedule_teams[ $key ] = $plan;
            }
        }
        ksort( $slots );
        return array_values( $slots );
    }

    /**
     * Other employees who could take a single "Any professional" Square booking (4.9.0).
     *
     * Square's reschedule search keeps the booked employees. When the customer
     * originally chose "Any professional", any qualified employee may do the moved
     * appointment, so this asks Square (in parallel) for exact openings of other
     * teams with every segment pinned to its employee. Segments the customer booked
     * with a named employee never change.
     *
     * @return array Square start timestamp => list of array( 'segments' => full segment list, 'staff' => row id => local staff id ), best first.
     */
    private function square_reschedule_team_alternatives( $square_api, array $booking, array $rows, DateTime $square_start, $start_iso, $end_iso, DateTimeZone $tz ) {
        global $wpdb;
        if ( ! method_exists( $square_api, 'search_availability_multi_segment_batch' ) ) {
            return array();
        }
        $location = (string) ( $booking['location_id'] ?? '' );
        if ( '' !== $location && method_exists( $square_api, 'get_location_id' ) && $location !== (string) $square_api->get_location_id() ) {
            return array();
        }
        $segments = array_values( (array) ( $booking['appointment_segments'] ?? array() ) );
        if ( empty( $segments ) ) {
            return array();
        }

        // Consecutive segments with the same employee form one "run" (a service and
        // its add-ons). A run changes employee as a whole.
        $runs   = array();
        $offset = 0;
        foreach ( $segments as $index => $segment ) {
            $team     = (string) ( $segment['team_member_id'] ?? '' );
            $duration = max( 0, (int) ( $segment['duration_minutes'] ?? 0 ) );
            if ( '' === $team || empty( $segment['service_variation_id'] ) ) {
                return array();
            }
            $last = count( $runs ) - 1;
            if ( $last >= 0 && $runs[ $last ]['team'] === $team ) {
                $runs[ $last ]['segments'][] = $index;
                $runs[ $last ]['end']       += $duration;
            } else {
                $runs[] = array( 'team' => $team, 'segments' => array( $index ), 'start' => $offset, 'end' => $offset + $duration, 'rows' => array() );
            }
            $offset += $duration;
        }

        $staff_rows = yatoon_db_get_results( "SELECT id, square_id, is_active, is_bookable FROM {$wpdb->prefix}yatoon_staff WHERE square_id IS NOT NULL AND square_id != ''" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix, no input.
        $by_local   = array();
        $by_square  = array();
        foreach ( (array) $staff_rows as $staff ) {
            $by_local[ (int) $staff->id ] = $staff;
            if ( ! empty( $staff->is_active ) && ! empty( $staff->is_bookable ) ) {
                $by_square[ (string) $staff->square_id ] = (int) $staff->id;
            }
        }

        // Attach every local row to the run that contains its start.
        foreach ( $rows as $row ) {
            $row_start = $this->parse_booking_datetime( (string) $row->start_time, $tz );
            if ( ! $row_start ) {
                return array();
            }
            $row_offset = (int) round( ( $row_start->getTimestamp() - $square_start->getTimestamp() ) / 60 );
            $found = false;
            foreach ( $runs as $run_index => $run ) {
                if ( $row_offset >= $run['start'] && ( $row_offset < $run['end'] || $run['start'] === $run['end'] ) ) {
                    $local_staff = $by_local[ (int) $row->staff_id ] ?? null;
                    if ( ! $local_staff || (string) $local_staff->square_id !== $run['team'] ) {
                        return array(); // Local copy and Square disagree: never guess.
                    }
                    $runs[ $run_index ]['rows'][] = $row;
                    $found = true;
                    break;
                }
            }
            if ( ! $found ) {
                return array();
            }
        }

        // Who may take each flexible run: active, bookable, qualified for every service in it.
        $flexible = array();
        foreach ( $runs as $run_index => $run ) {
            if ( empty( $run['rows'] ) ) {
                continue;
            }
            $any = true;
            $service_ids = array();
            foreach ( $run['rows'] as $row ) {
                if ( empty( $row->is_any_staff ) ) {
                    $any = false;
                }
                $service_ids[ (int) $row->service_id ] = true;
            }
            if ( ! $any ) {
                continue;
            }
            $candidates = array( $run['team'] );
            foreach ( $by_square as $square_staff => $local_staff ) {
                if ( $square_staff === $run['team'] || count( $candidates ) >= 8 ) {
                    continue;
                }
                $qualified = true;
                foreach ($run['rows'] as $preference_row) { if (!YATOON_Gender_Preference::matches($local_staff,YATOON_Gender_Preference::row($preference_row))) { $qualified=false; break; } }
                if (!$qualified) { continue; }
                foreach ( array_keys( $service_ids ) as $service_id ) {
                    if ( ! Yatoon_Business_Hours::staff_can_perform_service( $service_id, $local_staff, null, null, absint( $run['rows'][0]->location_id ?? 0 ) ) ) {
                        $qualified = false;
                        break;
                    }
                }
                if ( $qualified ) {
                    $candidates[] = $square_staff;
                }
            }
            if ( count( $candidates ) > 1 ) {
                $flexible[ $run_index ] = $candidates;
            }
        }
        if ( empty( $flexible ) ) {
            return array();
        }

        $run_query = function ( $run_index, $square_staff ) use ( $runs, $segments ) {
            $query = array();
            foreach ( $runs[ $run_index ]['segments'] as $segment_index ) {
                $query[] = array( 'variation_id' => $segments[ $segment_index ]['service_variation_id'], 'team_member_id' => $square_staff );
            }
            return $query;
        };
        // Keep the optional alternative-team search bounded. Materializing every
        // combination first can exhaust PHP memory before Square is even queried.
        $teams_of = function ( $flexible, $openings = array(), $limit = 0 ) use ( $runs ) {
            $rank = function ( $team ) use ( $runs, $openings ) {
                $changed = 0;
                $common = null;
                foreach ( $team as $run_index => $candidate ) {
                    if ( $candidate === $runs[ $run_index ]['team'] ) { continue; }
                    ++$changed;
                    if ( isset( $openings[ $run_index ][ $candidate ] ) ) {
                        $common = null === $common ? $openings[ $run_index ][ $candidate ] : array_intersect_key( $common, $openings[ $run_index ][ $candidate ] );
                    }
                }
                return array( $changed, null === $common ? 1 : count( $common ) );
            };
            $teams = array( array() );
            foreach ( $flexible as $run_index => $candidates ) {
                $next = array();
                foreach ( $teams as $team ) {
                    foreach ( $candidates as $candidate ) {
                        $team[ $run_index ] = $candidate;
                        $next[] = $team;
                    }
                }
                if ( $limit > 0 && count( $next ) > $limit ) {
                    usort( $next, function ( $a, $b ) use ( $rank ) {
                        $a_rank = $rank( $a );
                        $b_rank = $rank( $b );
                        return $a_rank[0] !== $b_rank[0] ? $a_rank[0] - $b_rank[0] : $b_rank[1] - $a_rank[1];
                    } );
                    $next = array_slice( $next, 0, $limit );
                }
                $teams = $next;
            }
            return $teams;
        };
        $changes = function ( $team ) use ( $runs ) {
            $count = 0;
            foreach ( $team as $run_index => $square_staff ) {
                if ( $square_staff !== $runs[ $run_index ]['team'] ) {
                    ++$count;
                }
            }
            return $count;
        };

        $team_count = 1;
        foreach ( $flexible as $candidates ) {
            $team_count *= count( $candidates );
            if ( $team_count > 9 ) { break; }
        }
        if ( $team_count > 9 ) {
            // Many combinations: first ask, in parallel, when each other employee can do
            // each run, drop the ones Square says cannot, and rank teams by how many
            // start times line up. Only certain answers drop an employee.
            $queries = array();
            foreach ( $flexible as $run_index => $candidates ) {
                foreach ( $candidates as $candidate ) {
                    if ( $candidate !== $runs[ $run_index ]['team'] ) {
                        $queries[ $run_index . '|' . $candidate ] = $run_query( $run_index, $candidate );
                    }
                }
            }
            $answers  = $square_api->search_availability_multi_segment_batch( $queries, $start_iso, $end_iso, microtime( true ) + 8 );
            $openings = array();
            foreach ( $flexible as $run_index => $candidates ) {
                $kept = array( $runs[ $run_index ]['team'] );
                foreach ( $candidates as $candidate ) {
                    if ( $candidate === $runs[ $run_index ]['team'] ) {
                        continue;
                    }
                    $answer = $answers[ $run_index . '|' . $candidate ] ?? null;
                    if ( is_wp_error( $answer ) ) {
                        $error_data = (array) $answer->get_error_data();
                        if ( 'api_error' === $answer->get_error_code() && in_array( (int) ( $error_data['status'] ?? 0 ), array( 400, 404, 422 ), true ) ) {
                            continue;
                        }
                        $kept[] = $candidate; // Unknown: keep, no ranking information.
                        continue;
                    }
                    $stamps = array();
                    foreach ( (array) ( $answer['availabilities'] ?? array() ) as $opening ) {
                        $stamp = empty( $opening['start_at'] ) ? false : strtotime( $opening['start_at'] );
                        if ( false !== $stamp ) {
                            $stamps[ $stamp - $runs[ $run_index ]['start'] * 60 ] = true;
                        }
                    }
                    if ( empty( $stamps ) ) {
                        continue;
                    }
                    $openings[ $run_index ][ $candidate ] = $stamps;
                    $kept[] = $candidate;
                }
                $flexible[ $run_index ] = $kept;
            }
            $scored = array();
            foreach ( $teams_of( $flexible, $openings, 128 ) as $team ) {
                $common = null;
                foreach ( $team as $run_index => $candidate ) {
                    if ( $candidate === $runs[ $run_index ]['team'] || ! isset( $openings[ $run_index ][ $candidate ] ) ) {
                        continue;
                    }
                    $common = null === $common ? $openings[ $run_index ][ $candidate ] : array_intersect_key( $common, $openings[ $run_index ][ $candidate ] );
                }
                $score = null === $common ? 1 : count( $common );
                if ( $score > 0 && $changes( $team ) > 0 ) {
                    $scored[] = array( 'team' => $team, 'score' => $score );
                }
            }
            usort( $scored, function ( $a, $b ) use ( $changes ) {
                $by_changes = $changes( $a['team'] ) - $changes( $b['team'] );
                return 0 !== $by_changes ? $by_changes : $b['score'] - $a['score'];
            } );
            $teams = array_column( array_slice( $scored, 0, 12 ), 'team' );
        } else {
            $teams = $teams_of( $flexible );
            $teams = array_values( array_filter( $teams, function ( $team ) use ( $changes ) {
                return $changes( $team ) > 0;
            } ) );
            usort( $teams, function ( $a, $b ) use ( $changes ) {
                return $changes( $a ) - $changes( $b );
            } );
        }
        if ( empty( $teams ) ) {
            return array();
        }

        // Square confirms every team with all segments pinned.
        $queries = array();
        foreach ( $teams as $team_index => $team ) {
            $query = array();
            foreach ( $runs as $run_index => $run ) {
                $square_staff = $team[ $run_index ] ?? $run['team'];
                foreach ( $run['segments'] as $segment_index ) {
                    $query[] = array( 'variation_id' => $segments[ $segment_index ]['service_variation_id'], 'team_member_id' => $square_staff );
                }
            }
            $queries[ $team_index ] = $query;
        }
        $answers = $square_api->search_availability_multi_segment_batch( $queries, $start_iso, $end_iso, microtime( true ) + 10 );
        $result  = array();
        foreach ( $teams as $team_index => $team ) {
            $answer = $answers[ $team_index ] ?? null;
            if ( ! is_array( $answer ) || is_wp_error( $answer ) ) {
                continue;
            }
            $new_segments = array();
            $staff        = array();
            foreach ( $runs as $run_index => $run ) {
                $square_staff = $team[ $run_index ] ?? $run['team'];
                foreach ( $run['segments'] as $segment_index ) {
                    $segment = $this->clean_square_segment_for_update( (array) $segments[ $segment_index ] );
                    $segment['team_member_id'] = $square_staff;
                    $new_segments[ $segment_index ] = $segment;
                }
                if ( $square_staff !== $run['team'] ) {
                    if ( ! isset( $by_square[ $square_staff ] ) ) {
                        continue 2;
                    }
                    foreach ( $run['rows'] as $row ) {
                        $staff[ (int) $row->id ] = $by_square[ $square_staff ];
                    }
                }
            }
            ksort( $new_segments );
            $new_segments = array_values( $new_segments );
            foreach ( (array) ( $answer['availabilities'] ?? array() ) as $opening ) {
                $stamp = empty( $opening['start_at'] ) ? false : strtotime( $opening['start_at'] );
                if ( false === $stamp || count( $result[ $stamp ] ?? array() ) >= 4 ) {
                    continue;
                }
                if ( ! empty( $opening['appointment_segments'] ) ) {
                    $offered = array_values( (array) $opening['appointment_segments'] );
                    if ( count( $offered ) !== count( $new_segments ) ) {
                        continue;
                    }
                    foreach ( $new_segments as $segment_index => $segment ) {
                        if ( (string) ( $offered[ $segment_index ]['team_member_id'] ?? '' ) !== (string) $segment['team_member_id'] ) {
                            continue 2;
                        }
                    }
                }
                $result[ $stamp ][] = array( 'segments' => $new_segments, 'staff' => $staff );
            }
        }
        return $result;
    }

    /** Ensure a returned slot keeps the existing Square staff and services. */
    private function square_reschedule_availability_matches_booking( array $availability, array $booking ) {
        $offered  = array_values( (array) ( $availability['appointment_segments'] ?? array() ) );
        $expected = array_values( (array) ( $booking['appointment_segments'] ?? array() ) );
        if ( count( $offered ) !== count( $expected ) ) {
            return false;
        }
        foreach ( $expected as $index => $segment ) {
            if (
                (string) ( $segment['team_member_id'] ?? '' ) !== (string) ( $offered[ $index ]['team_member_id'] ?? '' )
                || (string) ( $segment['service_variation_id'] ?? '' ) !== (string) ( $offered[ $index ]['service_variation_id'] ?? '' )
            ) {
                return false;
            }
        }
        return true;
    }

    /** Build a complete, read-only remote update plan before changing Square. */
    private function prepare_square_reschedule_plan( array $rows, DateTime $base_old, DateTime $new_base, DateTimeZone $tz, $team_plan = null ) {
        if ( ! class_exists( 'YATOON_Square_API' ) ) {
            return new WP_Error( 'square_reschedule_api_missing', __( 'Square cannot be reached for this appointment right now.', 'yatoon-booking-system' ) );
        }

        $square_starts = array();
        foreach ( $rows as $row ) {
            $square_id = sanitize_text_field( (string) ( $row->square_booking_id ?? '' ) );
            if ( '' === $square_id ) {
                continue;
            }
            $row_start = $this->parse_booking_datetime( (string) ( $row->start_time ?? '' ), $tz );
            if ( ! $row_start ) {
                return new WP_Error( 'square_reschedule_group_invalid', __( 'This appointment group could not be read safely. Please contact the business.', 'yatoon-booking-system' ) );
            }
            if ( ! isset( $square_starts[ $square_id ] ) || $row_start < $square_starts[ $square_id ] ) {
                $square_starts[ $square_id ] = $row_start;
            }
        }

        $square_api = new YATOON_Square_API();
        $plans      = array();
        foreach ( $square_starts as $square_id => $old_local_start ) {
            $response = $square_api->get_booking( $square_id );
            if ( is_wp_error( $response ) || ! isset( $response['booking']['start_at'], $response['booking']['version'] ) ) {
                if ( function_exists( 'yatoon_safe_log' ) ) {
                    yatoon_safe_log( 'Yatoon reschedule: could not read Square booking ' . $square_id . ' before update.' );
                }
                return new WP_Error( 'square_reschedule_booking_unreadable', __( 'Square could not confirm the current appointment before rescheduling. Nothing was changed.', 'yatoon-booking-system' ) );
            }

            $offset       = $old_local_start->getTimestamp() - $base_old->getTimestamp();
            $new_start    = ( clone $new_base )->modify( $offset . ' seconds' );
            $new_start_at = ( clone $new_start )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
            $old_segments = array();
            foreach ( (array) ( $response['booking']['appointment_segments'] ?? array() ) as $segment ) {
                $old_segments[] = $this->clean_square_segment_for_update( (array) $segment );
            }
            $new_segments = null;
            if ( is_array( $team_plan ) && ( $team_plan['square_id'] ?? '' ) === $square_id ) {
                // 4.9.0 employee change: only if Square still holds the same services.
                $planned = array_values( (array) ( $team_plan['segments'] ?? array() ) );
                if ( count( $planned ) !== count( $old_segments ) ) {
                    return new WP_Error( 'square_reschedule_changed', __( 'This appointment was changed a moment ago. Please refresh the page and pick a time again.', 'yatoon-booking-system' ) );
                }
                foreach ( $old_segments as $segment_index => $segment ) {
                    if ( (string) ( $segment['service_variation_id'] ?? '' ) !== (string) ( $planned[ $segment_index ]['service_variation_id'] ?? '' )
                        || (int) ( $segment['duration_minutes'] ?? 0 ) !== (int) ( $planned[ $segment_index ]['duration_minutes'] ?? 0 ) ) {
                        return new WP_Error( 'square_reschedule_changed', __( 'This appointment was changed a moment ago. Please refresh the page and pick a time again.', 'yatoon-booking-system' ) );
                    }
                }
                $new_segments = $planned;
                // Same services and minutes, only the staff member differs: the time Square reserved for
                // its own add-ons stays with the appointment.
                if ( yatoon_square_segments_unchanged( $old_segments, $planned ) ) {
                    $new_segments = null;
                }
            }
            $verify_segments=$new_segments ?? $old_segments;
            foreach ($rows as $preference_row) {
                if ((string)$preference_row->square_booking_id!==$square_id) { continue; }
                $row_start=$this->parse_booking_datetime($preference_row->start_time,$tz);
                $offset_minutes=(int)round(($row_start->getTimestamp()-$square_starts[$square_id]->getTimestamp())/60);
                $cursor_minutes=0; $matching_segment=null;
                foreach ($verify_segments as $verify_segment) { $segment_end=$cursor_minutes+(int)($verify_segment['duration_minutes']??0); if ($offset_minutes >= $cursor_minutes && $offset_minutes < $segment_end) { $matching_segment=$verify_segment; break; } $cursor_minutes=$segment_end; }
                global $wpdb;
                $local_employee=$matching_segment ? yatoon_db_get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE square_id=%s",$matching_segment['team_member_id']??'')) : 0;
                if (!YATOON_Gender_Preference::matches($local_employee,YATOON_Gender_Preference::row($preference_row))) { return new WP_Error('technician_preference_unavailable',YATOON_Gender_Preference::message()); }
            }
            $plans[]      = array(
                'booking_id'   => $square_id,
                'old_start_at' => (string) $response['booking']['start_at'],
                'new_start_at' => $new_start_at,
                'version'      => intval( $response['booking']['version'] ),
                'old_segments' => $old_segments,
                'new_segments' => $new_segments,
            );
        }

        return array( 'api' => $square_api, 'plans' => $plans );
    }

    /** Verify the complete remote schedule before treating a write as applied. */
    private function square_reschedule_result_matches( $response, $booking_id, $start_at, array $segments ) {
        if ( is_wp_error( $response ) || ! is_array( $response ) || ! empty( $response['errors'] ) || empty( $segments ) ) {
            return false;
        }
        $remote = $response['booking'] ?? null;
        if ( ! is_array( $remote ) || (string) ( $remote['id'] ?? '' ) !== (string) $booking_id
            || ! isset( $remote['version'] ) || ! is_numeric( $remote['version'] ) || empty( $remote['start_at'] ) ) {
            return false;
        }
        if ( in_array( strtoupper( (string) ( $remote['status'] ?? '' ) ), array( 'CANCELLED_BY_CUSTOMER', 'CANCELLED_BY_SELLER', 'DECLINED', 'NO_SHOW' ), true ) ) {
            return false;
        }
        try {
            if ( ( new DateTimeImmutable( $remote['start_at'] ) )->getTimestamp() !== ( new DateTimeImmutable( $start_at ) )->getTimestamp() ) {
                return false;
            }
        } catch ( Exception $exception ) {
            return false;
        }
        return $this->square_booking_matches_segments( $remote, $segments );
    }

    /** Restore already-moved Square bookings after a later remote/local failure. */
    private function rollback_square_reschedule_updates( $square_api, array $updated ) {
        if ( ! $square_api || empty( $updated ) ) {
            return true;
        }
        $restored = true;
        foreach ( array_reverse( $updated ) as $entry ) {
            $restore = array( 'start_at' => $entry['old_start_at'] );
            if ( ! empty( $entry['restore_segments'] ) && ! empty( $entry['old_segments'] ) ) {
                $restore['appointment_segments'] = $entry['old_segments'];
            }
            $idempotency_key = 'yatoon-reschedule-restore-' . substr(
                hash( 'sha256', $entry['booking_id'] . '|' . $entry['old_start_at'] . '|' . wp_json_encode( $restore ) . '|' . (string) $entry['version_after_update'] ),
                0,
                48
            );
            $response = $square_api->update_booking(
                $entry['booking_id'],
                $restore,
                $entry['version_after_update'],
                $idempotency_key
            );
            if ( ! $this->square_reschedule_result_matches( $response, $entry['booking_id'], $entry['old_start_at'], (array) ( $entry['old_segments'] ?? array() ) ) ) {
                // A timed-out PUT can still have committed. Read back the exact
                // time, services and employees before claiming restore failure.
                $response = $square_api->get_booking( $entry['booking_id'] );
            }
            if ( ! $this->square_reschedule_result_matches( $response, $entry['booking_id'], $entry['old_start_at'], (array) ( $entry['old_segments'] ?? array() ) ) ) {
                $restored = false;
                if ( function_exists( 'yatoon_safe_log' ) ) {
                    yatoon_safe_log( 'Yatoon reschedule: automatic Square restore failed for booking ' . $entry['booking_id'] . '.' );
                }
            }
        }
        return $restored;
    }

    /** Update every distinct Square booking represented by one local appointment group. */
    private function apply_square_reschedule_updates( array $rows, DateTime $base_old, DateTime $new_base, DateTimeZone $tz, $team_plan = null ) {
        $prepared = $this->prepare_square_reschedule_plan( $rows, $base_old, $new_base, $tz, $team_plan );
        if ( is_wp_error( $prepared ) ) {
            return $prepared;
        }

        $square_api = $prepared['api'];
        $updated    = array();
        foreach ( $prepared['plans'] as $plan ) {
            try {
                $old_timestamp = ( new DateTimeImmutable( $plan['old_start_at'] ) )->getTimestamp();
                $new_timestamp = ( new DateTimeImmutable( $plan['new_start_at'] ) )->getTimestamp();
            } catch ( Exception $exception ) {
                $old_timestamp = null;
                $new_timestamp = null;
            }
            if ( null !== $old_timestamp && $old_timestamp === $new_timestamp && empty( $plan['new_segments'] ) ) {
                continue;
            }

            $change = array( 'start_at' => $plan['new_start_at'] );
            if ( ! empty( $plan['new_segments'] ) ) {
                $change['appointment_segments'] = $plan['new_segments'];
            }
            $idempotency_key = 'yatoon-reschedule-' . substr(
                hash( 'sha256', $plan['booking_id'] . '|' . wp_json_encode( $change ) . '|' . $plan['version'] ),
                0,
                48
            );
            $response = $square_api->update_booking(
                $plan['booking_id'],
                $change,
                $plan['version'],
                $idempotency_key
            );
            $expected_segments = ! empty( $plan['new_segments'] ) ? $plan['new_segments'] : $plan['old_segments'];
            $verified = $this->square_reschedule_result_matches( $response, $plan['booking_id'], $plan['new_start_at'], $expected_segments );
            $outcome_unknown = false;
            if ( ! $verified ) {
                // Do not infer that Square did nothing from a lost HTTP response.
                // A read of the requested schedule also recovers malformed replies.
                $remote = $square_api->get_booking( $plan['booking_id'] );
                if ( $this->square_reschedule_result_matches( $remote, $plan['booking_id'], $plan['new_start_at'], $expected_segments ) ) {
                    $response = $remote;
                    $verified = true;
                } else {
                    $outcome_unknown = ! $this->square_reschedule_result_matches( $remote, $plan['booking_id'], $plan['old_start_at'], $plan['old_segments'] );
                }
            }
            if ( ! $verified ) {
                $restored = $this->rollback_square_reschedule_updates( $square_api, $updated );
                if ( function_exists( 'yatoon_safe_log' ) ) {
                    $detail = is_wp_error( $response ) ? $response->get_error_message() : 'invalid Square response';
                    yatoon_safe_log( 'Yatoon reschedule failed for Square booking ' . $plan['booking_id'] . ': ' . $detail );
                }
                if ( $outcome_unknown ) {
                    return new WP_Error( 'square_reschedule_outcome_unknown', __( 'Square may have changed an appointment, but its final state could not be verified. Nothing was changed locally. Please refresh to check the appointment before trying again, or contact the business.', 'yatoon-booking-system' ), array( 'outcome_uncertain' => true, 'earlier_changes_restored' => $restored ) );
                }
                $message = $restored
                    ? __( 'Square could not reschedule every appointment in this group. Earlier changes were restored and nothing was changed locally.', 'yatoon-booking-system' )
                    : __( 'Square could not finish rescheduling this appointment group and an automatic restore also failed. Nothing was changed locally; please contact the business.', 'yatoon-booking-system' );
                return new WP_Error( 'square_reschedule_update_failed', $message );
            }

            $updated[] = array(
                'booking_id'           => $plan['booking_id'],
                'old_start_at'         => $plan['old_start_at'],
                'old_segments'         => $plan['old_segments'],
                'restore_segments'     => ! empty( $plan['new_segments'] ),
                'version_after_update' => isset( $response['booking']['version'] ) ? intval( $response['booking']['version'] ) : null,
            );
        }

        return array( 'api' => $square_api, 'updated' => $updated );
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
        if ( $platform === 'vagaro' ) {
            foreach ( $rows_to_cancel as $row_to_cancel ) {
                if ( ! empty( $row_to_cancel->square_booking_id ) ) {
                    wp_send_json_error( array(
                        'message' => __( 'Online cancellation for Vagaro appointments is not available yet. Please contact us for help.', 'yatoon-booking-system' ),
                    ) );
                }
            }
        }

        // Step 1: Square. Each distinct Square appointment is cancelled once.
        // Stop at the first refusal; what Square already cancelled cannot be
        // rolled back, so it is recorded locally below and reported honestly.
        $square_api = null;
        $cancelled_square_ids = array();
        $square_failed = false;
        if ( $platform === 'square' ) {
            foreach ( $rows_to_cancel as $row_to_cancel ) {
                $square_id = (string) ( $row_to_cancel->square_booking_id ?? '' );
                if ( '' === $square_id || in_array( $square_id, $cancelled_square_ids, true ) ) {
                    continue;
                }
                if ( ! $square_api ) {
                    $square_api = new YATOON_Square_API();
                }
                $sq_resp = $square_api->get_booking( $square_id );
                $already = ! is_wp_error( $sq_resp ) && in_array( strtoupper( (string) ( $sq_resp['booking']['status'] ?? '' ) ), array( 'CANCELLED_BY_SELLER', 'CANCELLED_BY_CUSTOMER', 'DECLINED' ), true );
                if ( ! $already ) {
                    $version = ( ! is_wp_error( $sq_resp ) && isset( $sq_resp['booking']['version'] ) ) ? intval( $sq_resp['booking']['version'] ) : null;
                    $cancel_resp = $square_api->cancel_booking( $square_id, $version );
                    if ( is_wp_error( $cancel_resp ) || ! empty( $cancel_resp['errors'] ) ) {
                        // A timeout may still have cancelled it: ask Square before giving up.
                        $check = $square_api->get_booking( $square_id );
                        $already = ! is_wp_error( $check ) && in_array( strtoupper( (string) ( $check['booking']['status'] ?? '' ) ), array( 'CANCELLED_BY_SELLER', 'CANCELLED_BY_CUSTOMER', 'DECLINED' ), true );
                        if ( ! $already ) {
                            yatoon_safe_log( 'Square cancel failed for booking ' . $row_to_cancel->id . ': ' . ( is_wp_error( $cancel_resp ) ? $cancel_resp->get_error_message() : 'Square returned errors' ) );
                            $square_failed = true;
                            break;
                        }
                    }
                }
                $cancelled_square_ids[] = $square_id;
            }
        }

        // Step 2: local rows. Without a Square failure every selected row is
        // released; after one, only rows whose Square appointment is gone.
        $release_rows = array();
        foreach ( $rows_to_cancel as $row_to_cancel ) {
            $square_id = (string) ( $row_to_cancel->square_booking_id ?? '' );
            if ( ! $square_failed || ( '' !== $square_id && in_array( $square_id, $cancelled_square_ids, true ) ) ) {
                $release_rows[] = $row_to_cancel;
            }
        }
        $updated_ids = array_map( 'intval', wp_list_pluck( $release_rows, 'id' ) );

        if ( ! empty( $updated_ids ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $updated_ids ), '%d' ) );
            $set_sql  = "status = 'cancelled'";
            $set_args = array();
            if ( $this->booking_column_exists( 'cancelled_at' ) ) {
                $set_sql   .= ', cancelled_at = %s';
                $set_args[] = current_time( 'mysql' );
            }
            // One UPDATE statement for the whole selection: InnoDB applies it
            // to every row or to none, so a group is never left half cancelled.
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $updated = yatoon_db_query( $wpdb->prepare(
                "UPDATE {$table} SET {$set_sql} WHERE id IN ({$placeholders})",
                array_merge( $set_args, $updated_ids )
            ) );
            $still_active = false === $updated ? count( $updated_ids ) : yatoon_db_get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_bookings
                 WHERE id IN ({$placeholders})
                   AND LOWER(COALESCE(status,'')) NOT IN ('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','canceled_by_customer','canceled_by_seller','declined','no_show')",
                $updated_ids
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( false === $updated || intval( $still_active ) > 0 ) {
                yatoon_safe_log( 'Customer cancel: local status update failed for booking ' . intval( $booking->id ) . ': ' . $wpdb->last_error );
                wp_send_json_error( array(
                    'message' => ! empty( $cancelled_square_ids )
                        ? __( 'Your appointment was cancelled with the salon, but this page could not be updated. Please refresh the page; if it still shows as booked, contact us.', 'yatoon-booking-system' )
                        : __( 'We could not cancel the appointment. Nothing was changed; please refresh and try again, or contact us for help.', 'yatoon-booking-system' ),
                ) );
            }
        }

        // 4.10.2: this path writes the status directly, so tell the order: a cancelled
        // item is no longer owed. Without this the balance kept the cancelled price.
        if ( ! empty( $updated_ids ) && class_exists( 'YATOON_Commerce' ) ) {
            foreach ( $updated_ids as $cancelled_id ) {
                YATOON_Commerce::booking_status_changed( $cancelled_id, 'cancelled', 'confirmed' );
            }
        }

        // 4.10.2: return package visits and refund the online payment of
        // appointments that are now fully cancelled (see Settings > Payments).
        $refund_note = ! empty( $updated_ids ) && class_exists( 'YATOON_Cancellation_Refunds' )
            ? YATOON_Cancellation_Refunds::after_customer_cancel( $updated_ids )
            : '';

        if ( $square_failed ) {
            if ( empty( $release_rows ) ) {
                wp_send_json_error( array(
                    'message' => __( 'Square could not cancel this appointment. Nothing was changed; please try again or contact us for help.', 'yatoon-booking-system' ),
                ) );
            }
            // Partial: tell the salon and the customer exactly what happened.
            $this->queue_customer_cancel_notices( $release_rows[0] );
            wp_send_json_error( array(
                'message' => trim( sprintf(
                    /* translators: 1: number of cancelled items, 2: number of selected items. */
                    __( 'Only %1$d of %2$d appointment items were cancelled. The rest could not be cancelled and are still booked. Please contact us to finish cancelling.', 'yatoon-booking-system' ),
                    count( $release_rows ),
                    count( $rows_to_cancel )
                ) . ' ' . $refund_note ),
                'partial'         => true,
                'cancelled_count' => count( $release_rows ),
                'remaining_count' => count( $this->get_related_bookings( $this->get_booking_by_id( $booking->id ), true ) ),
            ) );
        }

        $this->queue_customer_cancel_notices( ! empty( $rows_to_cancel[0] ) ? $rows_to_cancel[0] : $booking );

        $cancelled_count = count( $rows_to_cancel );
        $message = $cancelled_count > 1
            ? sprintf(
                /* translators: %d: Number of cancelled appointment items. */
                __( 'Your selected %d appointment items have been cancelled. We hope to see you again soon!', 'yatoon-booking-system' ),
                $cancelled_count
            )
            : __( 'Your appointment has been cancelled. We hope to see you again soon!', 'yatoon-booking-system' );
        if ( '' !== $refund_note ) {
            $message .= ' ' . $refund_note;
        }

        wp_send_json_success( array(
            'message'         => $message,
            'cancelled_count' => $cancelled_count,
            'remaining_count' => count( $this->get_related_bookings( $this->get_booking_by_id( $booking->id ), true ) ),
        ) );
    }

    /** Queue the customer, salon and integration notices for a cancellation. */
    private function queue_customer_cancel_notices( $source_booking ) {
        $notification_booking = clone $source_booking;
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

        if ( is_wp_error( $slots ) ) {
            wp_send_json_error( array( 'message' => $slots->get_error_message() ) );
        }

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

        // 4.9.0: use the real length of the whole visit (every service in the group,
        // staff timing and add-ons). duration_minutes is only the first service's
        // catalog length, which made the lock window and the "new time" email wrong
        // for multi-service or add-on appointments.
        $duration_min = 0;
        $span_start = null;
        $span_end = null;
        foreach ( $this->get_related_bookings( $booking, true ) as $span_row ) {
            $row_start = $this->parse_booking_datetime( (string) ( $span_row->start_time ?? '' ), $local_tz );
            $row_end   = $this->parse_booking_datetime( (string) ( $span_row->end_time ?? '' ), $local_tz );
            if ( ! $row_start || ! $row_end ) { continue; }
            if ( ! $span_start || $row_start < $span_start ) { $span_start = $row_start; }
            if ( ! $span_end || $row_end > $span_end ) { $span_end = $row_end; }
        }
        if ( $span_start && $span_end ) {
            $duration_min = (int) round( ( $span_end->getTimestamp() - $span_start->getTimestamp() ) / 60 );
        }
        if ( $duration_min <= 0 ) {
            $duration_min = intval( $booking->duration_minutes ?: 60 );
        }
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
            wp_send_json_error( YATOON_Booking_Lock::failure_details() );
        }
        if ( $booking_locks ) {
            // Released on shutdown so every wp_send_json_* exit below is covered.
            register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $booking_locks );
        }

        // 4.9.0: in Square mode also hold the same location lock online booking uses
        // while it confirms and creates, so a new booking and this move cannot both
        // win the same opening between the check below and the Square update.
        if ( 'square' === $this->get_active_platform() && class_exists( 'YATOON_Square_API' ) && class_exists( 'YATOON_Booking_Lock' ) ) {
            $square_lock_api  = new YATOON_Square_API();
            $square_lock_name = 'yatoon_sq_create_' . md5( home_url() . '|' . $square_lock_api->get_location_id() );
            $square_lock      = YATOON_Booking_Lock::get_lock( $square_lock_name, 10 );
            if ( true !== $square_lock ) {
                wp_send_json_error( array( 'message' => __( 'Another booking is being saved right now. Please try again in a few seconds.', 'yatoon-booking-system' ) ) );
            }
            if ( true === $square_lock ) {
                register_shutdown_function( array( 'YATOON_Booking_Lock', 'release_lock' ), $square_lock_name );
            }
        }

        // Validate the selected slot again and ensure it still fits every
        // service/staff segment in a multi-service appointment.
        $available_slots = $this->get_reschedule_slots_for_booking( $booking, $new_start_local->format( 'Y-m-d' ) );
        if ( is_wp_error( $available_slots ) ) {
            wp_send_json_error( array( 'message' => $available_slots->get_error_message() ) );
        }
        $available_datetimes = array_column( $available_slots, 'datetime' );
        if ( ! in_array( $new_start_local->format( 'Y-m-d H:i:s' ), $available_datetimes, true ) ) {
            wp_send_json_error( array( 'message' => __( 'That time slot is no longer available. Please choose another.', 'yatoon-booking-system' ) ) );
        }
        // Employee change Square confirmed for this time (only for "Any professional" bookings).
        $team_plan = $this->yatoon_sq_reschedule_teams[ $new_start_local->format( 'Y-m-d H:i:s' ) ] ?? null;
        $new_staff_by_row = is_array( $team_plan ) ? (array) ( $team_plan['staff'] ?? array() ) : array();

        $old_start = $booking->start_time;
        $platform = $this->get_active_platform();
        $group_rows = $this->get_related_bookings( $booking, true );
        if ( empty( $group_rows ) ) {
            wp_send_json_error( array(
                'message' => __( 'This appointment group could not be read safely. Please refresh and try again.', 'yatoon-booking-system' ),
            ) );
        }
        $group_base_old = $this->parse_booking_datetime( $group_rows[0]->start_time ?? '', $local_tz );
        if ( ! $group_base_old ) {
            wp_send_json_error( array(
                'message' => __( 'This appointment group could not be read safely. Please refresh and try again.', 'yatoon-booking-system' ),
            ) );
        }

        if ( $platform === 'vagaro' && ! empty( $booking->square_booking_id ) ) {
            wp_send_json_error( array(
                'message' => __( 'Online rescheduling for Vagaro appointments is not available yet. Please contact us for help.', 'yatoon-booking-system' ),
            ) );
        }

        $square_state = array( 'api' => null, 'updated' => array() );
        if ( 'square' === $platform ) {
            $square_state = $this->apply_square_reschedule_updates( $group_rows, $group_base_old, $new_start_local, $local_tz, $team_plan );
            if ( is_wp_error( $square_state ) ) {
                wp_send_json_error( array( 'message' => $square_state->get_error_message() ) );
            }
        }

        // Move the complete appointment group while preserving each service's
        // relative start and duration. External sync above succeeds first, so
        // a remote failure can never leave local data out of sync.
        if ( false === yatoon_db_query( 'START TRANSACTION' ) ) {
            $restored = $this->rollback_square_reschedule_updates( $square_state['api'], $square_state['updated'] );
            wp_send_json_error( array(
                'message' => $restored
                    ? __( 'The appointment database could not start a safe update. Square changes were restored; please try again.', 'yatoon-booking-system' )
                    : __( 'The appointment database could not start a safe update and Square could not be restored automatically. Please contact the business.', 'yatoon-booking-system' ),
            ) );
        }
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
            $row_change = array(
                'start_time' => $row_start->format( 'Y-m-d H:i:s' ),
                'end_time'   => $row_end->format( 'Y-m-d H:i:s' ),
            );
            $row_format = array( '%s', '%s' );
            if ( isset( $new_staff_by_row[ (int) $group_row->id ] ) ) {
                $row_change['staff_id'] = (int) $new_staff_by_row[ (int) $group_row->id ];
                $row_format[] = '%d';
            }
            $updated = yatoon_db_update(
                $wpdb->prefix . 'yatoon_bookings',
                $row_change,
                array( 'id' => intval( $group_row->id ) ),
                $row_format,
                array( '%d' )
            );
            if ( false === $updated ) {
                $local_update_ok = false;
                break;
            }
        }
        if ( $local_update_ok ) {
            $local_update_ok = false !== yatoon_db_query( 'COMMIT' );
            if ( ! $local_update_ok ) {
                yatoon_db_query( 'ROLLBACK' );
            }
        } else {
            yatoon_db_query( 'ROLLBACK' );
        }
        if ( ! $local_update_ok ) {
            $restored = $this->rollback_square_reschedule_updates( $square_state['api'], $square_state['updated'] );
            wp_send_json_error( array(
                'message' => $restored
                    ? __( 'The appointment could not be rescheduled locally. Square changes were restored; please refresh and try again.', 'yatoon-booking-system' )
                    : __( 'The appointment could not be rescheduled locally and Square could not be restored automatically. Please contact the business.', 'yatoon-booking-system' ),
            ) );
        }

        // Refresh token expiry: at least N days from now, and never before the
        // rescheduled visit is over.
        $expires = self::manage_token_expiry_for( $booking->id );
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
        if ( isset( $new_staff_by_row[ (int) $booking->id ] ) ) {
            $booking->staff_id = (int) $new_staff_by_row[ (int) $booking->id ];
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
            $new_staff_name = yatoon_db_get_var( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}yatoon_staff WHERE id=%d", $booking->staff_id ) );
            if ( $new_staff_name ) {
                $booking->staff_name = $new_staff_name;
            }
        }
        if ( function_exists( 'yatoon_bump_availability_generation' ) ) {
            yatoon_bump_availability_generation();
        }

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
        if ( get_option( 'yatoon_manage_notify_admin_cancel', '1' ) !== '1' ) {
            return;
        }
        $admin_email   = yatoon_owner_alert_email();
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
        if ( get_option( 'yatoon_manage_notify_admin_reschedule', '1' ) !== '1' ) {
            return;
        }
        $admin_email   = yatoon_owner_alert_email();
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
