<?php
/**
 * Reading and formatting the customer's bookings, including rebooking payloads.
 *
 * Extracted from class-yatoon-customer-portal.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Portal_Bookings {

    private function get_booking_portal_actions( $booking, $is_upcoming ) {
        $payment_status = sanitize_key( (string) ( $booking->payment_status ?? 'unpaid' ) );
        $token          = (string) ( $booking->manage_token ?? '' );
        $booking_id     = absint( $booking->id ?? 0 );
        $unpaid         = in_array( $payment_status, array( '', 'unpaid', 'pending', 'deposit_required', 'deposit_paid' ), true );
        $pay_url        = '';
        $invoice_url    = '';

        if ( $is_upcoming && $unpaid && $booking_id && $token ) {
            $configured = trim( (string) get_option( 'yatoon_payment_request_url', '' ) );
            if ( $configured !== '' ) {
                $pay_url = add_query_arg( array( 'booking' => $booking_id, 'token' => $token ), $configured );
            }
        }
        if ( get_option( 'yatoon_invoice_enabled', '0' ) === '1' && $booking_id && $token && class_exists( 'YATOON_Invoice' ) ) {
            $invoice_url = YATOON_Invoice::get_download_url( $booking_id, $token );
        }

        return array( 'pay_url' => esc_url_raw( $pay_url ), 'invoice_url' => esc_url_raw( $invoice_url ) );
    }

    public function handle_get_bookings() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');

        $customer = $this->get_customer_session();
        if (!$customer) {
            wp_send_json_error(array('code' => 'not_logged_in'));
        }

        if ( ! empty( $customer['needs_profile_completion'] ) ) { wp_send_json_error( array( 'code' => 'profile_required', 'customer' => $customer ) ); }

        $timezone = yatoon_timezone_string();
        $tz       = new DateTimeZone($timezone);
        $now      = new DateTime('now', $tz);

        if ($this->is_local_only_mode()) {
            $local = $this->get_local_bookings_payload($customer, $tz, $now);
            wp_send_json_success($local);
        }

        // Square API max 31 days per request - split into 30-day chunks
        $sq_bookings = array();
        $chunk_days  = 28; // safe under 31-day limit
        $total_past  = self::HISTORY_DAYS;
        $total_future= self::FUTURE_DAYS;

        // Past chunks (oldest to newest)
        for ($offset = $total_past; $offset > 0; $offset -= $chunk_days) {
            $chunk_start = ( clone $now )->modify('-' . $offset . ' days')->setTimezone( new DateTimeZone('UTC') )->format('Y-m-d\TH:i:s\Z');
            $chunk_end   = ( clone $now )->modify('-' . max(0, $offset - $chunk_days) . ' days')->setTimezone( new DateTimeZone('UTC') )->format('Y-m-d\TH:i:s\Z');
            $chunk       = $this->fetch_customer_bookings($customer['square_id'], $chunk_start, $chunk_end, isset($customer['email']) ? $customer['email'] : '');
            $sq_bookings = array_merge($sq_bookings, $chunk);
        }
        // Future chunk
        $future_start = ( clone $now )->setTimezone( new DateTimeZone('UTC') )->format('Y-m-d\TH:i:s\Z');
        $future_end   = ( clone $now )->modify('+' . $total_future . ' days')->setTimezone( new DateTimeZone('UTC') )->format('Y-m-d\TH:i:s\Z');
        $chunk        = $this->fetch_customer_bookings($customer['square_id'], $future_start, $future_end, isset($customer['email']) ? $customer['email'] : '');
        $sq_bookings  = array_merge($sq_bookings, $chunk);

        $upcoming = array();
        $past     = array();
        $visit_count = 0;

        foreach ($sq_bookings as $sb) {
            $formatted = $this->format_booking($sb, $tz, $now);
            if (!$formatted) { continue;
            }

            if ($formatted['is_upcoming']) {
                $upcoming[] = $formatted;
            } else {
                $past[] = $formatted;
                if ( ! $formatted['is_cancelled'] ) {
                    ++$visit_count;
                }
            }
        }

        // Sort: upcoming ASC, past DESC
        usort($upcoming, function ( $a, $b ) {
 return strcmp($a['start_at_raw'], $b['start_at_raw']);
});
        usort($past,     function ( $a, $b ) {
 return strcmp($b['start_at_raw'], $a['start_at_raw']);
});

        wp_send_json_success(array(
            'customer'    => $customer,
            'upcoming'    => $upcoming,
            'past'        => array_slice($past, 0, 50), // cap at 50 past records
            'visit_count' => $visit_count,
            'wallet'      => $this->get_wallet_payload( $customer ),
        ));
    }

    private function get_local_bookings_payload( array $customer, DateTimeZone $tz, DateTime $now ) {
        global $wpdb;

        list( $where, $args ) = $this->local_customer_identity_clause( $customer, 'customer_email', 'customer_phone' );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = yatoon_db_get_results( $this->prepare_local_customer_identity_query(
            "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE {$where} ORDER BY start_time DESC, id DESC",
            $args
        ) );

        $upcoming = array();
        $past = array();
        $visit_count = 0;

        $groups = array();
        foreach ($rows as $row) {
            if ( ! $this->local_customer_row_matches( $row, $customer ) ) {
                continue;
            }

            $group_key = ! empty( $row->group_booking_id ) ? 'group:' . $row->group_booking_id : 'row:' . $row->id;
            $groups[ $group_key ][] = $row;
        }

        foreach ( $groups as $group_rows ) {
            usort( $group_rows, static function ( $a, $b ) {
 return strcmp( $a->start_time, $b->start_time );
} );
            $formatted = $this->format_local_booking( $group_rows, $now );
            if (!$formatted) {
                continue;
            }

            if ($formatted['is_upcoming']) {
                $upcoming[] = $formatted;
            } else {
                $past[] = $formatted;
                if ( ! $formatted['is_cancelled'] ) {
                    ++$visit_count;
                }
            }
        }

        usort($upcoming, function ( $a, $b ) {
 return strcmp($a['start_at_raw'], $b['start_at_raw']);
});
        usort($past, function ( $a, $b ) {
 return strcmp($b['start_at_raw'], $a['start_at_raw']);
});

        return array(
            'customer'    => $customer,
            'upcoming'    => $upcoming,
            // Local records are already scoped by the verified session above.
            // Do not silently discard older appointments after an arbitrary
            // global batch; a customer must be able to see all of their history.
            'past'        => $past,
            'visit_count' => $visit_count,
            'wallet'      => $this->get_wallet_payload( $customer ),
        );
    }

    private function format_local_booking( array $bookings, DateTime $now ) {
        static $service_name_cache = array();
        static $staff_name_cache = array();
        if ( empty( $bookings ) ) { return null;
        }
        $booking = $bookings[0];
        $tz = $this->get_local_booking_timezone( $booking );
        try {
            $start = new DateTime($booking->start_time, $tz);
            $end   = clone $start;
            foreach ( $bookings as $group_row ) {
                $row_start = new DateTime( $group_row->start_time, $tz );
                $row_end   = new DateTime( $group_row->end_time, $tz );
                if ( $row_start < $start ) { $start = $row_start;
                }
                if ( $row_end > $end ) { $end = $row_end;
                }
            }
        } catch (Exception $e) {
            return null;
        }

        global $wpdb;
        $service_names = array();
        $staff_names = array();
        $price_raw = 0.0;
        $site_id = get_current_blog_id();
        foreach ( $bookings as $group_row ) {
            $service_id = absint( $group_row->service_id );
            $staff_id = absint( $group_row->staff_id );
            if ( ! isset( $service_name_cache[ $site_id ][ $service_id ] ) ) {
                $service_name_cache[ $site_id ][ $service_id ] = yatoon_db_get_var( $wpdb->prepare(
                    "SELECT name FROM {$wpdb->prefix}yatoon_services WHERE id = %d LIMIT 1", $service_id
                ) ) ?: __( 'Appointment', 'yatoon-booking-system' );
            }
            if ( ! isset( $staff_name_cache[ $site_id ][ $staff_id ] ) ) {
                $staff_name_cache[ $site_id ][ $staff_id ] = yatoon_db_get_var( $wpdb->prepare(
                    "SELECT name FROM {$wpdb->prefix}yatoon_staff WHERE id = %d LIMIT 1", $staff_id
                ) ) ?: __( 'Any Staff', 'yatoon-booking-system' );
            }
            $service_names[] = $service_name_cache[ $site_id ][ $service_id ];
            $staff_names[] = $staff_name_cache[ $site_id ][ $staff_id ];
            $price_raw += floatval( $group_row->total_price ?? 0 );
        }
        $service_name = implode( ' + ', array_unique( $service_names ) );
        $staff_name   = implode( ' + ', array_unique( $staff_names ) );

        $status = strtoupper((string) ( $booking->status ?? 'PENDING' ));
        $is_cancelled = in_array($status, array('CANCELLED', 'CANCELLED_BY_CUSTOMER', 'CANCELLED_BY_SELLER', 'DECLINED'), true);
        $is_upcoming = $start > $now && !$is_cancelled;
        $duration_min = max(0, intval(( $end->getTimestamp() - $start->getTimestamp() ) / 60));

        $label_map = array(
            'PENDING' => __('Pending', 'yatoon-booking-system'),
            'CONFIRMED' => __('Confirmed', 'yatoon-booking-system'),
            'ARRIVED' => __('Arrived', 'yatoon-booking-system'),
            'IN_PROGRESS' => __('In progress', 'yatoon-booking-system'),
            'COMPLETED' => __('Completed', 'yatoon-booking-system'),
            'CANCELLED' => __('Cancelled', 'yatoon-booking-system'),
            'CANCELLED_BY_CUSTOMER' => __('Cancelled by you', 'yatoon-booking-system'),
            'CANCELLED_BY_SELLER' => __('Cancelled by salon', 'yatoon-booking-system'),
        );
        $payment_label_map = array(
            'unpaid'          => __('Pay at salon', 'yatoon-booking-system'),
            'paid_square_pos' => __('Paid in salon', 'yatoon-booking-system'),
            'deposit_paid'    => __('Deposit paid', 'yatoon-booking-system'),
            'payment_processing' => __('Bank payment processing', 'yatoon-booking-system'),
            'payment_failed'  => __('Payment failed', 'yatoon-booking-system'),
            'partially_refunded' => __('Partially refunded', 'yatoon-booking-system'),
            'refunded'        => __('Refunded', 'yatoon-booking-system'),
            'waived'          => __('Waived', 'yatoon-booking-system'),
        );
        $payment_status = sanitize_key((string) ( $booking->payment_status ?? 'unpaid' ));
        $portal_actions = $this->get_booking_portal_actions( $booking, $is_upcoming );
        $can_modify = $is_upcoming && ! $is_cancelled;
        foreach ( $bookings as $group_row ) {
            if ( is_wp_error( YATOON_Change_Service_Safety::cancellation_error( $group_row ) ) ) $can_modify = false;
            // 4.7.2: Vagaro-backed rows are refused by the write endpoints, so
            // the portal must not offer Cancel / Reschedule / Change service.
            if ( function_exists( 'yatoon_external_selfservice_blocked' )
                && yatoon_external_selfservice_blocked( $group_row ) ) {
                $can_modify = false;
            }
        }
        $change_service_mode = 1 === count( $bookings ) ? 'single' : 'multi';
        $can_change_service = '1' === (string) get_option( 'yatoon_portal_change_service_enabled', '1' )
            && $is_upcoming && ! $is_cancelled
            && 'single' === $change_service_mode
            && in_array( $payment_status, array( '', 'unpaid', 'pending' ), true );

        return array(
            'id'            => (string) intval($booking->id),
            'start_at_raw'  => $start->format('Y-m-d H:i:s'),
            'date_iso'      => $start->format('Y-m-d'),
            'timezone'      => $tz->getName(),
            'date'          => $start->format('l, F j, Y'),
            'time'          => $start->format('g:i A') . ' - ' . $end->format('g:i A'),
            'services'      => $service_name,
            'staff'         => $staff_name,
            'duration_min'  => $duration_min,
            'status'        => $status,
            'status_label'  => $label_map[ $status ] ?? $status,
            'is_upcoming'   => $is_upcoming,
            'is_cancelled'  => $is_cancelled,
            'price_raw'     => $price_raw,
            // 4.6.3: "+" when the visit includes an option priced by design -
            // the same starting-price marker the booking form and the
            // confirmation email now use.
            'price'         => YATOON_Tax::format_money( $price_raw )
                               . ( function_exists( 'yatoon_price_varies_suffix' )
                                   ? yatoon_price_varies_suffix( array(
                                       'booking_id'   => intval( $booking->id ),
                                       'service_name' => (string) $service_name,
                                   ) )
                                   : '' ),
            'payment_status'=> $payment_status,
            'payment_label' => $payment_label_map[ $payment_status ] ?? ucwords(str_replace('_', ' ', $payment_status)),
            'can_cancel'    => $can_modify,
            'can_reschedule'=> $can_modify,
            'can_change_service' => $can_change_service && $can_modify,
            'change_service_mode' => $change_service_mode,
            'pay_url'       => $portal_actions['pay_url'],
            'invoice_url'   => $portal_actions['invoice_url'],
            'rebook'        => $this->build_rebook_payload_from_local_rows( $bookings ),
        );
    }

    /**
     * Build a fresh, server-validated selection for the customer portal's
     * "Book Again" action. Historical rows identify the requested items only;
     * all names, prices, durations, rules and staff eligibility come from the
     * current catalogue.
     */
    public function build_waitlist_selection( array $service_ids, array $preferences = array() ) {
        $items = array();
        foreach ( array_slice( array_unique( array_map( 'absint', $service_ids ) ), 0, 20 ) as $service_id ) {
            $preference = array();
            foreach ( $preferences as $candidate ) { if ( absint( $candidate['service_id'] ?? 0 ) === $service_id ) { $preference = $candidate; break; } }
            $item = $this->build_rebook_item( $service_id, 0, absint( $preference['staff_id'] ?? 0 ), (array) ( $preference['option_ids'] ?? array() ) );
            if ( $item ) { $items[] = $item; }
        }
        return array( 'version' => 1, 'services' => $items, 'createdAt' => time() * 1000 );
    }

    private function build_rebook_payload_from_local_rows( array $bookings ) {
        $items = array();
        $skipped = 0;
        foreach ( $bookings as $booking ) {
            $item = $this->build_rebook_item(
                absint( $booking->service_id ?? 0 ),
                absint( $booking->id ?? 0 ),
                absint( $booking->staff_id ?? 0 )
            );
            if ( $item ) {
                $items[] = $item;
            } else {
                ++$skipped;
            }
        }
        return array( 'version' => 1, 'services' => $items, 'skipped' => $skipped );
    }

    /** Build a Book Again payload directly from Square when no local mirror exists. */
    private function build_rebook_payload_from_square_booking( array $booking ) {
        global $wpdb;
        $items = array();
        $skipped = 0;
        foreach ( (array) ( $booking['appointment_segments'] ?? array() ) as $segment ) {
            $variation_id = sanitize_text_field( $segment['service_variation_id'] ?? '' );
            $service_id = 0;
            $option_ids = array();
            if ( $variation_id ) {
                $option = yatoon_db_get_row( $wpdb->prepare(
                    "SELECT id, service_id FROM {$wpdb->prefix}yatoon_service_options WHERE square_id=%s LIMIT 1",
                    $variation_id
                ) );
                if ( $option ) {
                    $service_id = absint( $option->service_id );
                    $option_ids[] = absint( $option->id );
                } else {
                    $service_id = absint( yatoon_db_get_var( $wpdb->prepare(
                        "SELECT id FROM {$wpdb->prefix}yatoon_services WHERE square_id=%s LIMIT 1",
                        $variation_id
                    ) ) );
                }
            }
            $staff_id = 0;
            if ( ! empty( $segment['team_member_id'] ) && empty( $segment['any_team_member'] ) ) {
                $staff_id = absint( yatoon_db_get_var( $wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE square_id=%s LIMIT 1",
                    sanitize_text_field( $segment['team_member_id'] )
                ) ) );
            }
            $item = $this->build_rebook_item( $service_id, 0, $staff_id, $option_ids );
            if ( $item ) {
                $items[] = $item;
            } else {
                ++$skipped;
            }
        }
        return array( 'version' => 1, 'services' => $items, 'skipped' => $skipped );
    }

    /** Resolve one historical selection against today's catalogue and staff. */
    private function build_rebook_item( $service_id, $booking_id = 0, $preferred_staff_id = 0, array $forced_option_ids = array() ) {
        global $wpdb;
        $service_id = absint( $service_id );
        if ( ! $service_id ) { return null; }

        $service = yatoon_db_get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_services WHERE id=%d AND is_active=1 AND is_addon_only=0 LIMIT 1",
            $service_id
        ) );
        if ( ! $service ) { return null; }

        $requested_option_count = 0;
        if ( $booking_id ) {
            $requested_option_count = absint( yatoon_db_get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_booking_options WHERE booking_id=%d",
                absint( $booking_id )
            ) ) );
            $options = yatoon_db_get_results( $wpdb->prepare(
                "SELECT so.* FROM {$wpdb->prefix}yatoon_booking_options bo
                 INNER JOIN {$wpdb->prefix}yatoon_service_options so ON so.id=bo.option_id
                 WHERE bo.booking_id=%d AND so.service_id=%d ORDER BY bo.id ASC",
                absint( $booking_id ), $service_id
            ) );
        } elseif ( $forced_option_ids ) {
            $ids = array_values( array_filter( array_map( 'absint', $forced_option_ids ) ) );
            $requested_option_count = count( $ids );
            if ( $ids ) {
                $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                $query = $wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d AND id IN ($placeholders) ORDER BY sort_order ASC, id ASC",
                    array_merge( array( $service_id ), $ids )
                );
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $options = yatoon_db_get_results( $query ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Query was prepared with placeholders immediately above.
            } else {
                $options = array();
            }
        } else {
            $options = array();
        }

        $has_current_main_options = (bool) yatoon_db_get_var( $wpdb->prepare(
            "SELECT 1 FROM {$wpdb->prefix}yatoon_service_options
             WHERE service_id=%d AND LOWER(TRIM(COALESCE(group_name,''))) <> 'add-on' LIMIT 1",
            $service_id
        ) );
        $has_selected_main_option = false;
        foreach ( (array) $options as $option ) {
            if ( 'add-on' !== strtolower( trim( (string) ( $option->group_name ?? '' ) ) ) ) {
                $has_selected_main_option = true;
                break;
            }
        }
        $options_complete = count( (array) $options ) === $requested_option_count
            && ( ! $has_current_main_options || $has_selected_main_option );
        $options_complete = $options_complete && ! is_wp_error( yatoon_validate_service_options( $service_id, array_map( static function( $row ) { return intval( $row->id ); }, (array) $options ) ) );

        $base_price = (float) $service->price;
        $option_payload = array();
        foreach ( (array) $options as $option ) {
            $is_addon = 'add-on' === strtolower( trim( (string) ( $option->group_name ?? '' ) ) );
            $modifier = (float) $option->price_modifier;
            $option_payload[] = array_merge( array(
                'id' => absint( $option->id ),
                'name' => sanitize_text_field( $option->name ),
                'price' => $is_addon ? $modifier : $base_price + $modifier,
                'price_modifier' => $modifier,
                'duration' => absint( $option->duration_minutes ),
                'group' => sanitize_text_field( $option->group_name ),
                'is_addon' => $is_addon,
                'linked_service_id' => null,
                'allowDesignUpload' => ! empty( $service->allow_design_upload ),
                'square_id' => sanitize_text_field( $option->square_id ?? '' ),
            ), yatoon_option_group_meta( $option ) );
        }

        $staff = yatoon_db_get_results( $wpdb->prepare(
            "SELECT DISTINCT s.id, s.name FROM {$wpdb->prefix}yatoon_staff s
             INNER JOIN {$wpdb->prefix}yatoon_staff_services ss ON ss.staff_id=s.id
             WHERE ss.service_id=%d AND s.is_active=1 AND s.is_bookable=1
             ORDER BY s.sort_order ASC, s.name ASC",
            $service_id
        ) );
        if ( empty( $staff ) ) {
            $staff = yatoon_db_get_results(
                "SELECT id, name FROM {$wpdb->prefix}yatoon_staff
                 WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order ASC, name ASC"
            );
        }
        $eligible_ids = array_map( 'absint', wp_list_pluck( (array) $staff, 'id' ) );
        $selected_staff = null;
        $preferred_staff_id = absint( $preferred_staff_id );
        if ( $preferred_staff_id && in_array( $preferred_staff_id, $eligible_ids, true ) ) {
            foreach ( $staff as $member ) {
                if ( absint( $member->id ) === $preferred_staff_id ) {
                    $selected_staff = array( 'id' => $preferred_staff_id, 'name' => sanitize_text_field( $member->name ), 'price_override' => null );
                    break;
                }
            }
        } elseif ( ! $preferred_staff_id && count( $eligible_ids ) >= 2 ) {
            $selected_staff = array( 'id' => 0, 'name' => __( 'Any Staff', 'yatoon-booking-system' ), 'price_override' => null );
        }

        return array(
            'service' => array(
                'id' => $service_id,
                'name' => sanitize_text_field( $service->name ),
                'price' => $base_price,
                'taxRate' => class_exists( 'YATOON_Tax' ) && YATOON_Tax::is_enabled() ? (float) YATOON_Tax::rate_for_service( $service_id ) : 0,
                'duration' => absint( $service->duration_minutes ),
                'description' => wp_strip_all_tags( (string) ( $service->description ?? '' ) ),
                'image_url' => esc_url_raw( $service->image_url ?? '' ),
                'category' => sanitize_text_field( $service->category ?? '' ),
                'requirePolicy' => ! empty( $service->require_policy ),
                'requireConsent' => ! empty( $service->require_consent ),
                'allowStaffSelect' => ! empty( $service->allow_staff_select ),
                'allowDesignUpload' => ! empty( $service->allow_design_upload ),
            ),
            'options' => $option_payload,
            'optionsComplete' => $options_complete,
            'staff' => $selected_staff,
            'eligibleStaffIds' => $eligible_ids,
            'guestLabel' => __( 'Me', 'yatoon-booking-system' ),
            'groupAppointment' => false,
        );
    }

    private function fetch_customer_bookings( $sq_customer_id, $start_at, $end_at, $email = '' ) {
        $all    = array();

        // Get all customer IDs from session (handles duplicate/merged customers)
        $session_customer = $this->get_customer_session();
        if ( ! is_array( $session_customer ) ) { $session_customer = array(); }
        $all_ids = isset($session_customer['all_square_ids']) ? $session_customer['all_square_ids'] : array();
        if ($sq_customer_id && !in_array($sq_customer_id, $all_ids)) {
            $all_ids[] = $sq_customer_id;
        }
        if (empty($all_ids)) { return array();
        }

        // Query Square once per customer ID
        foreach ($all_ids as $cid) {
            $cursor = null;
            $safety = 0;
            do {
                $qp = array(
                    'location_id'  => get_option('yatoon_square_location_id', ''),
                    'limit'        => 100,
                    'start_at_min' => $start_at,
                    'start_at_max' => $end_at,
                    'customer_id'  => $cid,
                );
                if ($cursor) { $qp['cursor'] = $cursor;
                }
                $resp = $this->square_api_get('/v2/bookings?' . http_build_query($qp));
                if (is_wp_error($resp)) { break;
                }
                if (!empty($resp['bookings'])) { $all = array_merge($all, $resp['bookings']);
                }
                $cursor = isset($resp['cursor']) ? $resp['cursor'] : null;
                ++$safety;
            } while ($cursor && $safety < 10);
        }

        return $all;
    }

    /**
     * Square API GET for the customer portal. The HTTP call lives in the
     * Pro-only YATOON_Square_API class; Free ships a stub that returns a
     * WP_Error, which every caller already treats as "no bookings".
     */
    private function square_api_get( $path ) {
        if ( ! class_exists( 'YATOON_Square_API' ) || ! method_exists( 'YATOON_Square_API', 'portal_get' ) ) {
            return new WP_Error( 'yatoon_pro_required', __( 'Square integration requires Yatoon Pro.', 'yatoon-booking-system' ) );
        }
        $resp = YATOON_Square_API::portal_get( $path );
        return ( is_array( $resp ) || is_wp_error( $resp ) ) ? $resp : array();
    }

    private function format_booking( array $sb, DateTimeZone $tz, DateTime $now ) {
        if (empty($sb['start_at'])) { return null;
        }

        $start = new DateTime($sb['start_at']);
        $start->setTimezone($tz);

        $status     = $sb['status'] ?? 'UNKNOWN';
        $cancelled_statuses = array('CANCELLED','CANCELED','CANCELLED_BY_CUSTOMER','CANCELED_BY_CUSTOMER','CANCELLED_BY_SELLER','CANCELED_BY_SELLER','DECLINED');
        $is_cancelled = in_array($status, $cancelled_statuses, true);
        $is_upcoming  = $start > $now && ! $is_cancelled;

        // Build service description from segments
        $services  = array();
        $staff_ids = array();
        $total_min = 0;
        foreach (( $sb['appointment_segments'] ?? array() ) as $seg) {
            $dur  = intval(isset($seg['duration_minutes']) ? $seg['duration_minutes'] : 0);
            $name = $this->lookup_variation_name(isset($seg['service_variation_id']) ? $seg['service_variation_id'] : '');
            $services[] = $name;
            $total_min += $dur;
            // Collect staff - only if explicitly chosen by customer (any_team_member = false or not set)
            if (!empty($seg['team_member_id']) && empty($seg['any_team_member'])) {
                $staff_ids[] = $seg['team_member_id'];
            }
        }
        // Lookup staff names
        $staff_label = 'Any Staff';
        if (!empty($staff_ids)) {
            $staff_names = array();
            foreach (array_unique($staff_ids) as $tid) {
                $sname = $this->lookup_staff_name($tid);
                if ($sname) { $staff_names[] = $sname;
                }
            }
            if (!empty($staff_names)) { $staff_label = implode(', ', $staff_names);
            }
        }

        // Price: try to fetch from Square order/invoice - use 0 if unavailable
        $price_raw = 0.0;
        global $wpdb;
        $local_mirrors = yatoon_db_get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id=%s ORDER BY id ASC",
            sanitize_text_field( $sb['id'] )
        ) );
        $local_mirror = $local_mirrors ? $local_mirrors[0] : null;
        $payment_status = '';
        $portal_actions = array( 'pay_url' => '', 'invoice_url' => '' );
        if ( $local_mirror ) {
            // A visit with several services is stored as one row per service: the price is all of them.
            foreach ( (array) $local_mirrors as $mirror_row ) {
                if ( ! in_array( strtolower( (string) ( $mirror_row->status ?? '' ) ), array( 'cancelled', 'canceled', 'cancelled_by_customer', 'cancelled_by_seller', 'declined' ), true ) ) {
                    $price_raw += max( 0, (float) $mirror_row->total_price );
                }
            }
            $payment_status = sanitize_key( (string) $local_mirror->payment_status );
            $portal_actions = $this->get_booking_portal_actions( $local_mirror, $is_upcoming );
        }
        $can_modify = $is_upcoming && ! $is_cancelled && ! is_wp_error( YATOON_Change_Service_Safety::cancellation_error( (object) array( 'start_time' => $sb['start_at'] ?? '', 'status' => $status ) ) );
        // 4.7.2: an externally held appointment the write endpoints will refuse
        // (Vagaro) must not show Cancel / Reschedule / Change service.
        if ( function_exists( 'yatoon_external_selfservice_blocked' )
            && yatoon_external_selfservice_blocked( array( 'square_booking_id' => (string) ( $sb['id'] ?? '' ) ) ) ) {
            $can_modify = false;
        }
        // One service with its add-ons is changed in the portal's own panel; several services in the full editor.
        $change_service_mode = 1 === count( (array) $local_mirrors ) && 1 === yatoon_square_main_segment_count( $sb['appointment_segments'] ?? array() ) ? 'single' : 'multi';
        $can_change_service = '1' === (string) get_option( 'yatoon_portal_change_service_enabled', '1' )
            && $local_mirror && $is_upcoming && ! $is_cancelled
            && 'single' === $change_service_mode
            && in_array( $payment_status, array( '', 'unpaid', 'pending' ), true );

        $cancelled_label_map = array(
            'CANCELLED_BY_CUSTOMER' => __('Cancelled by you',  'yatoon-booking-system'),
            'CANCELLED_BY_SELLER'   => __('Cancelled by salon', 'yatoon-booking-system'),
            'DECLINED'              => __('Declined', 'yatoon-booking-system'),
            'ACCEPTED'              => __('Confirmed', 'yatoon-booking-system'),
            'PENDING'               => __('Pending', 'yatoon-booking-system'),
            'NO_SHOW'               => __('No-show', 'yatoon-booking-system'),
        );

        // Compute end time
        $end = clone $start;
        $end->modify("+{$total_min} minutes");

        return array(
            'id'           => $sb['id'],
            'start_at_raw' => $sb['start_at'],
            'date_iso'     => $start->format('Y-m-d'),
            'timezone'     => $tz->getName(),
            'date'         => $start->format('l, F j, Y'),
            'time'         => $start->format('g:i A') . ' - ' . $end->format('g:i A'),
            'services'     => implode(' + ', $services) ?: 'Appointment',
            'staff'        => $staff_label,
            'duration_min' => $total_min,
            'status'       => $status,
            'status_label' => $cancelled_label_map[ $status ] ?? $status,
            'is_upcoming'  => $is_upcoming,
            'is_cancelled' => $is_cancelled,
            'price_raw'    => $price_raw,
            'price'        => $price_raw > 0
                ? YATOON_Tax::format_money( $price_raw )
                    . ( function_exists( 'yatoon_price_varies_suffix' )
                        ? yatoon_price_varies_suffix( array( 'option_names' => implode( ', ', $services ) ) )
                        : '' )
                : '-',
            'payment_status'=> $payment_status,
            'payment_label' => $payment_status ? ucwords( str_replace( '_', ' ', $payment_status ) ) : ( get_option('yatoon_deposit_enabled', '0') === '1'
                ? __('Payment handled at booking or salon', 'yatoon-booking-system')
                : __('Pay at salon', 'yatoon-booking-system') ),
            'can_cancel'   => $can_modify,
            'can_reschedule'=> $can_modify,
            'can_change_service' => $can_change_service && $can_modify,
            'change_service_mode' => $change_service_mode,
            'pay_url'       => $portal_actions['pay_url'],
            'invoice_url'   => $portal_actions['invoice_url'],
            'rebook'        => $local_mirrors
                ? $this->build_rebook_payload_from_local_rows( $local_mirrors )
                : $this->build_rebook_payload_from_square_booking( $sb ),
        );
    }

    private function lookup_variation_name( $variation_sq_id ) {
        if (!$variation_sq_id) { return 'Service';
        }
        if (isset($this->_variation_cache[ $variation_sq_id ])) {
            return $this->_variation_cache[ $variation_sq_id ];
        }
        global $wpdb;

        // Try yatoon_service_options first (variation level)
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = yatoon_db_get_row($wpdb->prepare(
            "SELECT so.name as var_name, s.name as svc_name
             FROM {$wpdb->prefix}yatoon_service_options so
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = so.service_id
             WHERE so.square_id = %s LIMIT 1",
            $variation_sq_id
        ));

        if ($row) {
            $var_name = trim($row->var_name ?: '');
            $svc_name = trim($row->svc_name ?: '');
            // Generic/meaningless variation names to skip
            $generic = array('regular','standard','default','normal','base','option','service','');
            if ($svc_name && in_array(strtolower($var_name), $generic)) {
                // Just show the parent service name
                $name = $svc_name;
            } elseif ($svc_name && $var_name && strtolower($var_name) !== strtolower($svc_name)) {
                $name = $svc_name . ' - ' . $var_name;
            } elseif ($var_name) {
                $name = $var_name;
            } else {
                $name = $svc_name ?: 'Service';
            }
        } else {
            // Fallback: try matching variation ID against yatoon_services.square_id
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $name = yatoon_db_get_var($wpdb->prepare(
                "SELECT name FROM {$wpdb->prefix}yatoon_services WHERE square_id = %s LIMIT 1",
                $variation_sq_id
            )) ?: '';

            // Also try square_variation_id column if it exists
            if (!$name) {
                $name = yatoon_db_get_var($wpdb->prepare(
                    "SELECT s.name FROM {$wpdb->prefix}yatoon_services s
                     INNER JOIN {$wpdb->prefix}yatoon_service_options so ON so.service_id = s.id
                     WHERE so.square_id = %s LIMIT 1",
                    $variation_sq_id
                )) ?: 'Service';
            }
        }

        $this->_variation_cache[ $variation_sq_id ] = $name;
        return $name;
    }

    private function lookup_staff_name( $team_member_id ) {
        if (!$team_member_id) { return '';
        }
        if (isset($this->_staff_cache[ $team_member_id ])) {
            return $this->_staff_cache[ $team_member_id ];
        }
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $name = yatoon_db_get_var($wpdb->prepare(
            "SELECT name FROM {$wpdb->prefix}yatoon_staff WHERE square_id = %s LIMIT 1",
            $team_member_id
        ));
        $this->_staff_cache[ $team_member_id ] = $name ?: '';
        return $name ?: '';
    }

    /**
     * Human-readable current date/time for a booking, used only to phrase
     * the AI cancel-confirmation prompt. Returns null if the booking can't
     * be found — never guesses.
     */
    private function describe_booking_time( $booking_id, array $customer ) {
        if ( $this->is_local_only_mode() ) {
            $local = $this->get_local_booking_row( $booking_id, $customer );
            if ( ! $local || empty( $local->start_time ) ) {
                return null;
            }
            try {
                $dt = new DateTime( $local->start_time );
                return $dt->format( 'M j \a\t g:i A' );
            } catch ( Exception $e ) {
                return null;
            }
        }

        $sq_booking = $this->square_api->get_booking( $booking_id );
        if ( is_wp_error( $sq_booking ) || empty( $sq_booking['booking']['start_at'] ) ) {
            return null;
        }
        try {
            $dt = new DateTime( $sq_booking['booking']['start_at'] );
            $dt->setTimezone( new DateTimeZone( yatoon_timezone_string() ) );
            return $dt->format( 'M j \a\t g:i A' );
        } catch ( Exception $e ) {
            return null;
        }
    }
}
