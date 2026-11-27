<?php
/** Shared customer-facing service price and duration previews. */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Service_Pricing {
    /** @var array<int,array> */
    private static $options = array();

    public static function square_price_column_exists() {
        static $exists = array();
        $site_id = get_current_blog_id();
        if ( ! isset( $exists[ $site_id ] ) ) {
            global $wpdb;
            $exists[ $site_id ] = (bool) yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_bookings LIKE %s", 'square_price_pending' ) );
        }
        return $exists[ $site_id ];
    }

    public static function varies_deposit_column_exists() {
        static $exists = array();
        $site_id = get_current_blog_id();
        if ( ! isset( $exists[ $site_id ] ) ) {
            global $wpdb;
            $exists[ $site_id ] = (bool) yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_bookings LIKE %s", 'varies_deposit' ) );
        }
        return $exists[ $site_id ];
    }

    /** Square appointment segments identify services but carry no sale amount. */
    public static function square_import_fields() {
        return self::square_price_column_exists() ? array( 'square_price_pending' => 1 ) : array();
    }

    /** An open Square visit whose price can still be filled in from the service menu. */
    public static function square_price_needs_review( $booking ) {
        return self::square_visit_open_unpaid( $booking ) && self::square_price_unknown( $booking );
    }

    private static function square_visit_open_unpaid( $booking ) {
        return 'unpaid' === ( (string) ( $booking->payment_status ?? '' ) ?: 'unpaid' )
            && empty( $booking->deposit_paid ) && empty( $booking->deposit_intent_id )
            && in_array( strtolower( (string) $booking->status ), array( 'pending', 'confirmed', 'accepted', 'arrived', 'in_progress', 'completed' ), true );
    }

    private static function square_price_unknown( $booking ) {
        if ( empty( $booking->square_booking_id ) || empty( $booking->square_synced ) ) {
            return false;
        }
        $zero = 0.0 === (float) $booking->total_price;
        if ( isset( $booking->square_price_pending ) ) {
            // Earlier builds could save a provisional amount while retaining the import marker.
            return 1 === (int) $booking->square_price_pending && ( $zero || self::square_price_varies( $booking ) );
        }
        // Older Square imports had no price marker. Preserve local quotes,
        // including a real zero saved by Yatoon after a discount or package.
        return $zero && 'square' === get_option( 'yatoon_active_platform', 'local' )
            && empty( $booking->price_has_local_quote )
            && ! isset( $booking->net_amount )
            && empty( $booking->client_reference )
            && empty( $booking->package_redemption_id )
            && empty( $booking->gift_card_amount );
    }

    /** $0 saved automatically from the menu, with nothing entered by a person since. */
    private static function square_price_auto_zero( $booking ) {
        return ! empty( $booking->square_booking_id ) && isset( $booking->square_price_pending ) && 0 === (int) $booking->square_price_pending
            && 0.0 === (float) $booking->total_price
            && 1 === preg_match( '/(?:^|\R)Price filled in from the service menu \([^\r\n]+\)\s*$/D', (string) ( $booking->payment_note ?? '' ) );
    }

    /**
     * True when a service or option of this appointment is marked "Price varies by design"
     * (Price type in the service options, a variable Square modifier, or "price varies" in its name).
     * Such a price is agreed at the appointment, so staff confirm it before checkout.
     */
    public static function square_price_varies( $booking ) {
        $flags = self::price_varies_flags( array( (int) $booking->id => $booking ) );
        return ! empty( $flags[ (int) $booking->id ] );
    }

    /**
     * square_price_pending = 2: booked on the website, by staff or by the REST API with a
     * "price varies" service. The price is agreed at the appointment, so it waits for
     * staff or an administrator, even when a deposit or the known part was paid online.
     */
    public static function price_to_confirm_marked( $booking ) {
        return isset( $booking->square_price_pending ) && 2 === (int) $booking->square_price_pending;
    }

    /**
     * Legacy appointments and rows left after repairing the price-state column
     * may have no recorded state. Keep settled visits out of this fallback.
     */
    private static function lacks_price_state( $booking ) {
        return ! isset( $booking->square_price_pending ) && self::visit_open( $booking ) && self::visit_recent( $booking )
            && ! in_array( (string) ( $booking->payment_status ?? '' ), array(
                'paid', 'paid_square_pos', 'paid_gift_card', 'refunded', 'waived',
                'no_show_fee_charged', 'no_show_fee_waived',
            ), true );
    }

    /**
     * Days after an appointment during which an unpriced "price varies" visit still asks staff
     * to confirm its price. Older visits were settled long ago (often outside Yatoon), so they
     * stop showing "Price to confirm" and no longer block checkout.
     */
    const PRICE_REVIEW_GRACE_DAYS = 3;

    /** Appointment is today, upcoming, or ended within the last few days (site time). */
    private static function visit_recent( $booking ) {
        $start = trim( (string) ( $booking->start_time ?? '' ) );
        if ( '' === $start ) { return true; }
        try {
            $zone = function_exists( 'yatoon_timezone' ) ? yatoon_timezone() : wp_timezone();
            $when = new DateTimeImmutable( $start, $zone );
            $limit = ( new DateTimeImmutable( 'now', $zone ) )->modify( '-' . (int) apply_filters( 'yatoon_price_review_grace_days', self::PRICE_REVIEW_GRACE_DAYS ) . ' days' );
        } catch ( Exception $exception ) {
            return true;
        }
        return $when >= $limit;
    }

    private static function visit_open( $booking ) {
        return in_array( strtolower( (string) ( $booking->status ?? '' ) ), array( 'pending', 'confirmed', 'accepted', 'arrived', 'in_progress', 'completed' ), true );
    }

    /** Whether an administrator may set this appointment's price with Edit price. */
    public static function price_editable( $booking ) {
        return ! empty( $booking->square_booking_id ) || self::price_to_confirm_marked( $booking )
            || ( self::lacks_price_state( $booking ) && self::square_price_varies( $booking ) )
            || 1 === preg_match( '/(?:^|\R)(?:Service price confirmed in Staff Portal|Price set in WordPress admin)/', (string) ( $booking->payment_note ?? '' ) );
    }

    /**
     * The booking page's "Price varies" rule (ysPriceVaries in frontend.js), so staff are asked
     * to confirm exactly what customers were told varies. A selected main option sets the
     * main price. Add-ons can make the total variable and leave the main price unchanged.
     * An explicit Price type wins for each option: "Fixed (0 = Included)" (or
     * Square's fixed price) never varies, even when the name says "price varies", and "Price
     * varies by design" (or Square's "Variable price") always does. "Legacy / automatic" varies
     * when the name says so or the price is $0 or less.
     */
    private static function rows_price_varies( $service, array $options, array &$configs ) {
        $has_main = false;
        foreach ( $options as $option ) {
            $is_addon = 'Add-on' === (string) $option->group_name;
            $has_main = $has_main || ! $is_addon;
            $mode = 'auto';
            if ( function_exists( 'yatoon_option_group_meta' ) ) {
                $sid = (int) $option->service_id;
                if ( ! isset( $configs[ $sid ] ) ) { $configs[ $sid ] = yatoon_option_group_config( $sid ); }
                $mode = yatoon_option_group_meta( $option, $configs[ $sid ] )['price_mode'];
            }
            // An explicit Price type wins over the name, exactly like ysPriceVaries() on the booking page.
            if ( 'fixed' === $mode ) { continue; }
            if ( 'varies' === $mode || 1 === preg_match( '/price\s*varies/i', (string) $option->name ) ) { return true; }
            $absolute = $is_addon
                ? (float) $option->price_modifier
                : (float) ( $service->price ?? 0 ) + (float) $option->price_modifier;
            if ( $absolute <= 0 ) { return true; }
        }
        return ! $has_main && $service
            && ( 1 === preg_match( '/price\s*varies/i', (string) $service->name ) || (float) $service->price <= 0 );
    }

    /** True when the chosen service or any chosen option is "price varies". */
    public static function selection_price_varies( $service_id, array $option_ids ) {
        global $wpdb;
        $service = yatoon_db_get_row( $wpdb->prepare( "SELECT id, name, price FROM {$wpdb->prefix}yatoon_services WHERE id=%d", (int) $service_id ) );
        $option_ids = array_values( array_filter( array_map( 'absint', $option_ids ) ) );
        $options = array();
        if ( $option_ids ) {
            $marks = implode( ',', array_fill( 0, count( $option_ids ), '%d' ) );
            $options = (array) yatoon_db_get_results( $wpdb->prepare(
                "SELECT id, service_id, name, group_name, square_id, price_modifier FROM {$wpdb->prefix}yatoon_service_options WHERE id IN ({$marks})",
                $option_ids
            ) );
        }
        $configs = array();
        return self::rows_price_varies( $service, $options, $configs );
    }

    /** Price state for a replacement selection, written with the new amount. */
    public static function replacement_price_state( $service_id, $option_id ) {
        // One main option id, or the full list (main option and add-ons).
        $option_ids = is_array( $option_id ) ? $option_id : ( $option_id ? array( $option_id ) : array() );
        return self::selection_price_varies( $service_id, $option_ids ) ? 2 : 0;
    }

    /** The service and the chosen option ids of a booking, to tell whether a save changed them. */
    public static function selection_signature( $booking_id ) {
        global $wpdb;
        $row = yatoon_db_get_row( $wpdb->prepare( "SELECT service_id FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d", absint( $booking_id ) ) );
        $ids = array_map( 'absint', (array) yatoon_db_get_col( $wpdb->prepare( "SELECT option_id FROM {$wpdb->prefix}yatoon_booking_options WHERE booking_id=%d", absint( $booking_id ) ) ) );
        sort( $ids );
        return ( $row ? (int) $row->service_id : 0 ) . ':' . implode( ',', $ids );
    }

    /** Online payment taken for each "price varies" service (its price is agreed at the appointment). 0 = none. */
    public static function varies_deposit_amount() {
        return max( 0.0, round( (float) get_option( 'yatoon_varies_deposit', 0 ), 2 ) );
    }

    public static function sanitize_varies_deposit( $value ) {
        return (string) min( 99999.99, max( 0.0, round( (float) $value, 2 ) ) );
    }

    /** How many services of a booking request (services_json, or service_id + selected_options) are "price varies". */
    public static function request_varies_count( $request ) {
        $rows = array();
        if ( ! empty( $request['services_json'] ) ) {
            $decoded = json_decode( wp_unslash( (string) $request['services_json'] ), true );
            foreach ( is_array( $decoded ) ? $decoded : array() as $row ) {
                if ( is_array( $row ) ) { $rows[] = array( absint( $row['service_id'] ?? 0 ), (array) ( $row['option_ids'] ?? array() ) ); }
            }
        } else {
            $rows[] = array( absint( $request['service_id'] ?? 0 ), (array) ( $request['selected_options'] ?? array() ) );
        }
        $count = 0;
        foreach ( $rows as $row ) {
            if ( $row[0] && self::selection_price_varies( $row[0], array_filter( $row[1], 'is_scalar' ) ) ) { ++$count; }
        }
        return $count;
    }

    /** Amount (major units) added to the online payment for the "price varies" services of a request. */
    public static function request_varies_deposit( $request ) {
        $amount = self::varies_deposit_amount();
        // A gift card checkout settles what it covers; it is not asked for this deposit on top.
        if ( $amount <= 0 || ! is_array( $request ) || '' !== trim( (string) ( $request['gift_card_code'] ?? '' ) ) ) { return 0.0; }
        return round( $amount * self::request_varies_count( $request ), 2 );
    }

    /** Deposit taken online for the "price varies" services of these rows, as recorded when booked. */
    public static function varies_deposit_paid( array $rows ) {
        $total = 0.0;
        foreach ( $rows as $row ) { $total += max( 0, (float) ( $row->varies_deposit ?? 0 ) ); }
        return round( $total, 2 );
    }

    /** yatoon_booking_created: new appointments with a "price varies" service wait for a confirmed price. */
    public static function mark_new_booking( $data ) {
        if ( ! self::square_price_column_exists() || ! is_array( $data ) || empty( $data['booking_id'] ) ) { return; }
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_bookings';
        $first = yatoon_db_get_row( $wpdb->prepare( "SELECT id, group_booking_id FROM {$table} WHERE id=%d", absint( $data['booking_id'] ) ) );
        if ( ! $first ) { return; }
        $rows = empty( $first->group_booking_id )
            ? yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%d AND square_price_pending IS NULL", $first->id ) )
            : yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE group_booking_id=%s AND square_price_pending IS NULL", $first->group_booking_id ) );
        if ( ! $rows ) { return; }
        $by_id = array();
        foreach ( (array) $rows as $row ) { $by_id[ (int) $row->id ] = $row; }
        foreach ( self::price_varies_flags( $by_id ) as $id => $varies ) {
            if ( $varies && $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET square_price_pending=2 WHERE id=%d AND square_price_pending IS NULL", $id ) ) ) {
                // An invoice made while booking must not read "paid" before the price is agreed.
                if ( class_exists( 'YATOON_Commerce' ) && method_exists( 'YATOON_Commerce', 'refresh_booking_orders' ) ) {
                    YATOON_Commerce::refresh_booking_orders( (int) $id );
                }
            }
        }
    }

    /** Open, unpaid Square visit with a "price varies" service whose price nobody has confirmed. */
    public static function square_price_requires_confirmation( $booking ) {
        // Visits that ended long ago are not chased for a price any more.
        if ( ! self::visit_recent( $booking ) ) { return false; }
        if ( self::price_to_confirm_marked( $booking ) ) { return self::visit_open( $booking ); }
        if ( self::lacks_price_state( $booking ) && self::square_price_varies( $booking ) ) {
            return true;
        }
        return self::square_visit_open_unpaid( $booking )
            && ( self::square_price_unknown( $booking ) || self::square_price_auto_zero( $booking ) )
            && self::square_price_varies( $booking );
    }

    /** Any service of this visit (the whole group) still waiting for a confirmed price. */
    public static function visit_needs_price_review( $booking ) {
        if ( empty( $booking->group_booking_id ) ) { return self::square_price_requires_confirmation( $booking ); }
        global $wpdb;
        $rows = yatoon_db_get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE group_booking_id = %s",
            $booking->group_booking_id
        ) );
        if ( $wpdb->last_error ) { return true; }
        foreach ( (array) $rows as $row ) {
            if ( self::square_price_requires_confirmation( $row ) ) { return true; }
        }
        return false;
    }

    public static function order_has_adjustments( $order ) {
        return $order && ( (float) ( $order->paid_total ?? 0 ) > 0 || (float) ( $order->refunded_total ?? 0 ) > 0 || (float) ( $order->discount_total ?? 0 ) > 0 );
    }

    /**
     * Price Square appointments from the service menu.
     *
     * Square sends services and staff but no sale amount, so imported rows start at 0.
     * Open visits get the menu price saved automatically (a $0 "included" price stays $0),
     * except services marked "Price varies by design": staff or an administrator
     * confirm those. Visits already paid or with payments recorded keep their amount
     * and only show the menu price as an estimate.
     * Returns booking id => array( estimate, requires_confirmation, can_confirm ) for rows still without a price.
     */
    public static function square_price_review( $bookings, $orders = null ) {
        $pending = array();
        $auto_zero = array();
        foreach ( (array) $bookings as $booking ) {
            if ( ! is_object( $booking ) ) { continue; }
            if ( self::square_price_unknown( $booking ) ) {
                $pending[ (int) $booking->id ] = $booking;
            } elseif ( self::square_price_auto_zero( $booking ) && self::square_visit_open_unpaid( $booking ) ) {
                $auto_zero[ (int) $booking->id ] = $booking;
            }
        }
        if ( $auto_zero ) {
            // A $0 filled in before the service was marked "Price varies by design" goes back to "to confirm".
            global $wpdb;
            $flags = self::price_varies_flags( $auto_zero );
            foreach ( $auto_zero as $id => $booking ) {
                if ( empty( $flags[ $id ] ) ) { continue; }
                $updated = $wpdb->query( $wpdb->prepare(
                    "UPDATE {$wpdb->prefix}yatoon_bookings SET square_price_pending=1 WHERE id=%d AND square_price_pending=0 AND total_price=0",
                    $id
                ) );
                if ( $updated ) {
                    $booking->square_price_pending = 1;
                    $pending[ $id ] = $booking;
                }
            }
        }
        $marked = array();
        $unmarked = array();
        $can_save = self::square_price_column_exists();
        foreach ( (array) $bookings as $booking ) {
            if ( ! is_object( $booking ) ) { continue; }
            if ( self::price_to_confirm_marked( $booking ) && self::visit_open( $booking ) ) {
                $marked[ (int) $booking->id ] = array( 'estimate' => null, 'requires_confirmation' => self::visit_recent( $booking ), 'can_confirm' => $can_save );
            } elseif ( self::lacks_price_state( $booking ) ) {
                $unmarked[ (int) $booking->id ] = $booking;
            }
        }
        foreach ( self::price_varies_flags( $unmarked ) as $id => $varies ) {
            if ( ! $varies ) { continue; }
            $marked[ $id ] = array( 'estimate' => null, 'requires_confirmation' => true, 'can_confirm' => $can_save );
            unset( $pending[ $id ] );
        }
        if ( ! $pending ) { return $marked; }

        global $wpdb;
        $key_for = static function ( $row ) {
            return empty( $row->group_booking_id ) ? 'booking:' . $row->id : 'group:' . $row->group_booking_id;
        };
        if ( null === $orders ) {
            $orders = array();
            if ( YATOON_Schema_Verifier::tables_exist( array( 'yatoon_orders' ) ) ) {
                $keys = array_values( array_unique( array_map( $key_for, $pending ) ) );
                foreach ( array_chunk( $keys, 200 ) as $batch ) {
                    $markers = implode( ',', array_fill( 0, count( $batch ), '%s' ) );
                    $rows = yatoon_db_get_results( $wpdb->prepare(
                        "SELECT source_key, paid_total, refunded_total, discount_total FROM {$wpdb->prefix}yatoon_orders WHERE source_key IN ({$markers})",
                        $batch
                    ) );
                    foreach ( (array) $rows as $row ) { $orders[ $row->source_key ] = $row; }
                }
            }
        }

        $estimates = self::catalog_prices( $pending );
        $varies = self::price_varies_flags( $pending );
        $review = array();
        $applied = 0;
        foreach ( $pending as $id => $booking ) {
            $estimate = $estimates[ $id ] ?? null;
            $can_confirm = $can_save && self::square_price_needs_review( $booking )
                && ! self::order_has_adjustments( $orders[ $key_for( $booking ) ] ?? null );
            if ( null !== $estimate && empty( $varies[ $id ] ) && $applied < 100 && $can_confirm ) {
                ++$applied;
                if ( true === self::save_price( $booking, $estimate, 'Price filled in from the service menu', true ) ) {
                    $booking->total_price = number_format( $estimate, 2, '.', '' );
                    $booking->square_price_pending = 0;
                    continue;
                }
            }
            $review[ $id ] = array(
                'estimate' => $estimate,
                'requires_confirmation' => ! empty( $varies[ $id ] ) && self::square_visit_open_unpaid( $booking ) && self::visit_recent( $booking ),
                'can_confirm' => $can_confirm,
            );
        }
        return $review + $marked;
    }

    /** booking id => true when the booked service or an option is "price varies". */
    private static function price_varies_flags( array $bookings ) {
        global $wpdb;
        $flags = array();
        if ( ! $bookings ) { return $flags; }
        $service_ids = array();
        foreach ( $bookings as $booking ) { $service_ids[ (int) $booking->service_id ] = true; }
        $services = array();
        foreach ( array_chunk( array_keys( $service_ids ), 200 ) as $ids ) {
            $markers = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $rows = yatoon_db_get_results( $wpdb->prepare( "SELECT id, name, price FROM {$wpdb->prefix}yatoon_services WHERE id IN ({$markers})", $ids ) );
            foreach ( (array) $rows as $row ) { $services[ (int) $row->id ] = $row; }
        }
        $options = array();
        foreach ( array_chunk( array_keys( $bookings ), 200 ) as $ids ) {
            $markers = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT bo.booking_id, so.id, so.service_id, so.name, so.group_name, so.square_id, so.price_modifier
                 FROM {$wpdb->prefix}yatoon_booking_options bo
                 INNER JOIN {$wpdb->prefix}yatoon_service_options so ON so.id=bo.option_id
                 WHERE bo.booking_id IN ({$markers})",
                $ids
            ) );
            foreach ( (array) $rows as $row ) { $options[ (int) $row->booking_id ][] = $row; }
        }
        $configs = array();
        foreach ( $bookings as $id => $booking ) {
            $flags[ (int) $id ] = self::rows_price_varies( $services[ (int) $booking->service_id ] ?? null, $options[ (int) $id ] ?? array(), $configs );
        }
        return $flags;
    }

    /** Remember Square's price type of each service variation (catalog sync). */
    public static function store_square_pricing( array $pricing ) {
        $stored = get_option( 'yatoon_square_variation_pricing', array() );
        if ( ! is_array( $stored ) ) { $stored = array(); }
        foreach ( $pricing as $variation_id => $type ) {
            $stored[ (string) $variation_id ] = 'variable' === $type ? 'variable' : 'fixed';
        }
        update_option( 'yatoon_square_variation_pricing', $stored, false );
    }

    /**
     * Read Square's price types once after an update, so "Legacy / automatic" options follow
     * Square (fixed $0 = included, variable = price varies) before the next full catalog sync.
     */
    public static function maybe_schedule_square_pricing() {
        if ( false !== get_option( 'yatoon_square_variation_pricing', false ) || 'square' !== get_option( 'yatoon_active_platform', 'local' )
            || ! function_exists( 'wp_next_scheduled' ) || wp_next_scheduled( 'yatoon_refresh_square_pricing' ) || get_transient( 'yatoon_square_pricing_tried' ) ) {
            return;
        }
        wp_schedule_single_event( time() + 30, 'yatoon_refresh_square_pricing' );
    }

    public static function refresh_square_pricing() {
        set_transient( 'yatoon_square_pricing_tried', 1, 6 * HOUR_IN_SECONDS );
        if ( ! class_exists( 'YATOON_Square_API' ) || ! method_exists( 'YATOON_Square_API', 'get_catalog_items' ) ) { return; }
        $api = new YATOON_Square_API();
        $response = $api->get_catalog_items( 'ITEM' );
        if ( is_wp_error( $response ) || ! is_array( $response ) ) { return; }
        $pricing = array();
        foreach ( (array) ( $response['objects'] ?? array() ) as $item ) {
            if ( 'ITEM' !== ( $item['type'] ?? '' ) || 'APPOINTMENTS_SERVICE' !== ( $item['item_data']['product_type'] ?? '' ) ) { continue; }
            foreach ( (array) ( $item['item_data']['variations'] ?? array() ) as $variation ) {
                if ( empty( $variation['id'] ) ) { continue; }
                $pricing[ (string) $variation['id'] ] = 'VARIABLE_PRICING' === ( $variation['item_variation_data']['pricing_type'] ?? '' ) ? 'variable' : 'fixed';
            }
        }
        if ( $pricing ) { self::store_square_pricing( $pricing ); }
    }

    /** Menu price (tax included) of each booking's service and options, or null when it cannot be read. */
    private static function catalog_prices( array $bookings ) {
        global $wpdb;
        $services = array();
        foreach ( $bookings as $booking ) { $services[ (int) $booking->service_id ] = true; }
        $catalog = array();
        foreach ( array_chunk( array_keys( $services ), 200 ) as $ids ) {
            $markers = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT s.id, s.price, EXISTS (SELECT 1 FROM {$wpdb->prefix}yatoon_service_options o
                    WHERE o.service_id=s.id AND COALESCE(o.group_name,'') != 'Add-on') AS has_variations
                 FROM {$wpdb->prefix}yatoon_services s WHERE s.id IN ({$markers})",
                $ids
            ) );
            if ( $wpdb->last_error ) { return array(); }
            foreach ( (array) $rows as $row ) { $catalog[ (int) $row->id ] = $row; }
        }
        $prices = array();
        foreach ( array_chunk( array_keys( $bookings ), 200 ) as $ids ) {
            $markers = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT bo.booking_id, so.id, so.service_id, so.name, so.group_name, so.price_modifier, so.duration_minutes
                 FROM {$wpdb->prefix}yatoon_booking_options bo
                 LEFT JOIN {$wpdb->prefix}yatoon_service_options so ON so.id=bo.option_id
                 WHERE bo.booking_id IN ({$markers}) ORDER BY bo.id ASC",
                $ids
            ) );
            if ( $wpdb->last_error ) { continue; }
            $options = array();
            foreach ( (array) $rows as $row ) { $options[ (int) $row->booking_id ][] = $row; }
            foreach ( $ids as $id ) {
                $booking = $bookings[ $id ];
                $service = $catalog[ (int) $booking->service_id ] ?? null;
                $prices[ $id ] = $service ? self::catalog_price( $booking, $service, $options[ $id ] ?? array() ) : null;
            }
        }
        return $prices;
    }

    private static function catalog_price( $booking, $service, array $options ) {
        $service_id = (int) $booking->service_id;
        $main_count = 0;
        foreach ( $options as $option ) {
            // An option of another service, or one deleted from the menu, cannot be priced.
            if ( (int) $option->service_id !== $service_id || ! is_numeric( $option->price_modifier ) ) { return null; }
            if ( 'Add-on' !== $option->group_name ) { ++$main_count; }
        }
        if ( $main_count !== ( $service->has_variations ? 1 : 0 ) ) { return null; }

        $base = YATOON_Business_Hours::get_staff_service_price( $service_id, (int) $booking->staff_id, (float) $service->price, (int) ( $booking->location_id ?? 0 ) );
        $totals = yatoon_option_totals( $base, 0, $options );
        return round( max( 0.0, (float) YATOON_Tax::payable_total( max( 0.0, (float) $totals['price'] ), $service_id ) ), 2 );
    }

    public static function price_confirmation_error( $pending_message = '' ) {
        if ( ! self::square_price_column_exists() ) {
            return new WP_Error( 'yatoon_price_schema', __( 'Prices cannot be confirmed until the Yatoon database update finishes. Please ask an administrator to complete it in WordPress admin.', 'yatoon-booking-system' ) );
        }
        return new WP_Error( 'yatoon_price_pending', $pending_message ?: __( 'Confirm the missing service prices before checking out this visit.', 'yatoon-booking-system' ) );
    }

    /**
     * Save a price on one appointment and its open invoice line.
     *
     * $automatic: only fills a price Square left empty, never overrides a payment or an
     * amount someone entered. An administrator's correction ($automatic false) may change
     * any Square appointment; the invoice balance follows the new price.
     *
     * @return true|WP_Error
     */
    public static function save_price( $booking, $amount, $note, $automatic = false, $menu_amount = null, $staff_confirmation = false ) {
        global $wpdb;
        $amount = round( (float) $amount, 2 );
        if ( ! self::square_price_column_exists() ) {
            // The price status field is added by a database update; without it a confirmation cannot be recorded.
            return self::price_confirmation_error();
        }
        if ( $amount < 0 || $amount > 99999999.99 ) {
            return new WP_Error( 'yatoon_price_invalid', __( 'Enter a price of 0 or more, with at most two decimal places.', 'yatoon-booking-system' ) );
        }
        $table = $wpdb->prefix . 'yatoon_bookings';
        $has_orders = YATOON_Schema_Verifier::tables_exist( array( 'yatoon_orders' ) );
        $tables = array( $table );
        if ( $has_orders ) {
            foreach ( array( 'yatoon_orders', 'yatoon_order_items', 'yatoon_payments', 'yatoon_invoices' ) as $suffix ) { $tables[] = $wpdb->prefix . $suffix; }
            if ( ! class_exists( 'YATOON_Commerce' ) && ! ( class_exists( 'YATOON_Feature_Modules' ) && YATOON_Feature_Modules::ensure_loaded( 'commerce' ) ) ) {
                return new WP_Error( 'yatoon_price_ledger', __( 'Payment records are unavailable. Please try again later.', 'yatoon-booking-system' ) );
            }
        }
        $failed = new WP_Error( 'yatoon_price_save', __( 'The appointment price could not be saved. Please try again.', 'yatoon-booking-system' ) );
        $changed = new WP_Error( 'yatoon_price_changed', __( 'This appointment price or payment status changed. Refresh the page before trying again.', 'yatoon-booking-system' ) );
        if ( class_exists( 'YATOON_Reliability' ) && is_wp_error( YATOON_Reliability::transactional( $tables ) ) ) { return $failed; }
        $source_key = empty( $booking->group_booking_id ) ? 'booking:' . $booking->id : 'group:' . $booking->group_booking_id;
        // A manual correction waits for staff edits of this appointment; the automatic fill never waits.
        $booking_lock = ( $automatic || ! class_exists( 'YATOON_Booking_Lock' ) ) ? array() : YATOON_Booking_Lock::acquire_booking( (int) $booking->id );
        if ( false === $booking_lock ) { return $changed; }
        $lock = class_exists( 'YATOON_Reliability' ) ? YATOON_Reliability::lock( 'checkout:' . $source_key, $automatic ? 0 : 8 ) : true;
        if ( is_wp_error( $lock ) ) {
            if ( $booking_lock && class_exists( 'YATOON_Booking_Lock' ) ) { YATOON_Booking_Lock::release( $booking_lock ); }
            return $automatic ? $failed : $lock;
        }

        $transaction = false;
        try {
            if ( false === yatoon_db_query( 'START TRANSACTION' ) ) { return $failed; }
            $transaction = true;
            // An order opened before the appointment joined a group is moved under the group's key.
            if ( $has_orders ) { YATOON_Commerce::align_order_key( (int) $booking->id ); }
            $row = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%d FOR UPDATE", $booking->id ) );
            if ( ! $row || ! self::price_editable( $row ) || (string) $row->group_booking_id !== (string) $booking->group_booking_id
                || (int) $row->staff_id !== (int) $booking->staff_id || (int) $row->service_id !== (int) $booking->service_id ) { return $changed; }
            if ( null !== $menu_amount ) {
                // Tax and tip from the locked row, in case either changed after the page loaded.
                $amount = self::payable_from_menu( $row, $menu_amount );
                if ( $amount < 0 || $amount > 99999999.99 ) { return $failed; }
            }
            // Staff may only set a price nobody has entered yet; an administrator may correct any.
            $marked = self::price_to_confirm_marked( $row )
                || ( self::lacks_price_state( $row ) && self::square_price_varies( $row ) );
            if ( $automatic && ( $marked || ! self::square_price_needs_review( $row ) || self::square_price_varies( $row ) ) ) { return $changed; }
            if ( $staff_confirmation && ! $marked && ! self::square_price_needs_review( $row ) ) { return $changed; }
            if ( $has_orders ) {
                $order = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_orders WHERE source_key=%s FOR UPDATE", $source_key ) );
                if ( $wpdb->last_error ) { return $failed; }
                // A deposit or the known part paid online is expected on a marked visit.
                if ( $order && ( $automatic || ( $staff_confirmation && ! $marked ) ) && self::order_has_adjustments( $order ) ) { return $changed; }
            }
            $note_line = sprintf( '%s (%s)', $note, current_time( 'mysql' ) );
            $data = array( 'total_price' => $amount, 'square_price_pending' => 0, 'payment_note' => trim( (string) $row->payment_note . "\n" . $note_line ) );
            if ( null !== $menu_amount && class_exists( 'YATOON_Tax' ) ) { $data = array_merge( $data, YATOON_Tax::booking_fields( (float) $menu_amount, $row->service_id ) ); }
            if ( false === yatoon_db_update( $table, $data, array( 'id' => $row->id ) ) ) { return $failed; }
            if ( $has_orders && ! empty( $order ) ) {
                // A changed amount updates the invoice line; the same amount still refreshes the invoice
                // status, because the visit is no longer waiting for a confirmed price.
                if ( (float) $row->total_price !== $amount ) {
                    if ( ! YATOON_Commerce::sync_staff_booking_order( $row->id ) ) { return $failed; }
                } else {
                    YATOON_Commerce::refresh_booking_orders( (int) $row->id );
                }
            }
            if ( false === yatoon_db_query( 'COMMIT' ) ) { return $failed; }
            $transaction = false;
            return true;
        } finally {
            if ( $transaction ) { yatoon_db_query( 'ROLLBACK' ); }
            if ( class_exists( 'YATOON_Reliability' ) && is_string( $lock ) ) { YATOON_Reliability::unlock( $lock ); }
            if ( $booking_lock && class_exists( 'YATOON_Booking_Lock' ) ) { YATOON_Booking_Lock::release( $booking_lock ); }
        }
    }

    /** True when the shop adds tax on top of the menu price for this service. */
    public static function tax_added_on_top( $service_id ) {
        return class_exists( 'YATOON_Tax' ) && YATOON_Tax::is_enabled() && ! YATOON_Tax::prices_include_tax() && YATOON_Tax::rate_for_service( $service_id ) > 0;
    }

    /** The visit price as written in the service menu (before tax when tax is added on top), without tip. */
    public static function menu_amount( $booking ) {
        $gross = max( 0.0, round( (float) $booking->total_price - (float) ( $booking->tip_amount ?? 0 ), 2 ) );
        $service_id = isset( $booking->service_id ) ? (int) $booking->service_id : null;
        if ( ! self::tax_added_on_top( $service_id ) ) { return $gross; }
        if ( isset( $booking->net_amount ) && null !== $booking->net_amount && abs( (float) $booking->net_amount + (float) ( $booking->tax_amount ?? 0 ) - $gross ) < 0.015 ) {
            return round( (float) $booking->net_amount, 2 );
        }
        return round( $gross / ( 1 + YATOON_Tax::rate_for_service( $service_id ) / 100 ), 2 );
    }

    /** The amount customers pay for a menu price: tax added when the shop works that way, plus any tip. */
    public static function payable_from_menu( $booking, $menu_amount ) {
        return round( (float) YATOON_Tax::payable_total( (float) $menu_amount, isset( $booking->service_id ) ? (int) $booking->service_id : null ) + (float) ( $booking->tip_amount ?? 0 ), 2 );
    }

    /** "Edit price" link for a Square appointment in the admin Bookings list. */
    public static function admin_edit_button( $booking ) {
        if ( ! self::price_editable( $booking ) || 'cancelled' === (string) $booking->status || ! self::square_price_column_exists()
            || ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            return '';
        }
        $prompt = self::tax_added_on_top( isset( $booking->service_id ) ? (int) $booking->service_id : null )
            ? __( 'Service price before tax (tax is added automatically, without tip):', 'yatoon-booking-system' )
            : __( 'Service price (without tip):', 'yatoon-booking-system' );
        return '<br><button type="button" class="button-link yatoon-edit-price" data-id="' . esc_attr( (string) $booking->id ) . '" data-price="' . esc_attr( self::square_price_requires_confirmation( $booking ) ? '' : number_format( self::menu_amount( $booking ), 2, '.', '' ) ) . '" data-prompt="' . esc_attr( $prompt ) . '">' . esc_html__( 'Edit price', 'yatoon-booking-system' ) . '</button>';
    }

    /** Format a visit's price in the admin list and appointment details. */
    public static function booking_price_label( array $bookings, array $review ) {
        $total = 0.0;
        $estimated = false;
        $unknown = 0;
        foreach ( $bookings as $booking ) {
            $entry = $review[ (int) $booking->id ] ?? null;
            if ( $entry ) {
                if ( ! empty( $entry['requires_confirmation'] ) ) { return __( 'Price to confirm', 'yatoon-booking-system' ); }
                if ( null === $entry['estimate'] ) { ++$unknown; continue; }
                $total += $entry['estimate'];
                $estimated = true;
            } else {
                $total += (float) $booking->total_price;
            }
        }
        if ( $unknown && $unknown === count( $bookings ) ) { return __( 'Price unavailable', 'yatoon-booking-system' ); }
        $formatted = YATOON_Tax::format_money( $total );
        /* translators: %s: estimated appointment price. */
        return ( $estimated || $unknown ) ? sprintf( __( 'Est. %s', 'yatoon-booking-system' ), $formatted ) : $formatted;
    }


    /** Load option rows once for a list of service cards. */
    public static function preload( $services ) {
        global $wpdb;
        $site_id = get_current_blog_id();
        if ( ! isset( self::$options[ $site_id ] ) ) {
            self::$options[ $site_id ] = array();
        }
        $missing = array();
        foreach ( (array) $services as $service ) {
            $id = absint( $service->id ?? 0 );
            if ( $id && ! isset( self::$options[ $site_id ][ $id ] ) ) {
                $missing[ $id ] = $id;
            }
        }
        foreach ( array_chunk( array_values( $missing ), 200 ) as $ids ) {
            foreach ( $ids as $id ) {
                self::$options[ $site_id ][ $id ] = array();
            }
            $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT service_id, price_modifier, duration_minutes, group_name, is_required
                 FROM {$wpdb->prefix}yatoon_service_options
                 WHERE service_id IN ({$placeholders})
                 ORDER BY sort_order ASC, id ASC",
                ...$ids
            ) );
            foreach ( (array) $rows as $row ) {
                self::$options[ $site_id ][ (int) $row->service_id ][] = $row;
            }
        }
    }

    /** Match the booking card: compare primary options, excluding optional add-ons. */
    public static function summary( $service ) {
        $site_id = get_current_blog_id();
        $id = absint( $service->id ?? 0 );
        if ( $id && ! isset( self::$options[ $site_id ][ $id ] ) ) {
            self::preload( array( $service ) );
        }
        $base_price = (float) ( $service->price ?? 0 );
        $base_duration = (int) ( $service->duration_minutes ?? 0 );
        $prices = array();
        $durations = array();
        foreach ( self::$options[ $site_id ][ $id ] ?? array() as $option ) {
            $group_name = strtolower( trim( (string) ( $option->group_name ?? '' ) ) );
            $is_addon = false !== strpos( $group_name, 'add' ) || false !== strpos( $group_name, 'extra' );
            if ( $is_addon && empty( $option->is_required ) ) {
                continue;
            }
            $price = $base_price + (float) ( $option->price_modifier ?? 0 );
            if ( $price > 0 ) {
                $prices[] = $price;
            }
            $duration = (int) ( $option->duration_minutes ?? 0 );
            if ( $duration > 0 ) {
                $durations[] = $duration;
            }
        }
        if ( ! $prices && $base_price > 0 ) {
            $prices[] = $base_price;
        }
        if ( ! $durations && $base_duration > 0 ) {
            $durations[] = $base_duration;
        }

        $minute_label = YATOON_Customer_Language::customer_text( 'min' );
        $duration_label = $base_duration > 0 ? $base_duration . ' ' . $minute_label . '+' : '';
        if ( $durations ) {
            $min_duration = min( $durations );
            $max_duration = max( $durations );
            $duration_label = $min_duration === $max_duration
                ? $min_duration . ' ' . $minute_label
                : $min_duration . '-' . $max_duration . ' ' . $minute_label;
        }

        $minimum_price = $prices ? min( $prices ) : null;
        $maximum_price = $prices ? max( $prices ) : null;
        $price_label = YATOON_Customer_Language::customer_text( 'Price varies' );
        if ( null !== $minimum_price ) {
            $price_label = $minimum_price === $maximum_price
                ? yatoon_money( $minimum_price, floor( $minimum_price ) === $minimum_price ? 0 : null )
                /* translators: %s: lowest price, already formatted with the shop currency. */
                : sprintf( YATOON_Customer_Language::customer_text( 'from %s' ), yatoon_money( $minimum_price, floor( $minimum_price ) === $minimum_price ? 0 : null ) );
        }
        return array(
            'duration_label' => $duration_label,
            'price_label' => $price_label,
            'minimum_price' => $minimum_price,
            'maximum_price' => $maximum_price,
        );
    }

    /** Consistent starting-price copy for service menu cards. */
    public static function from_price_text( $service ) {
        $minimum = self::summary( $service )['minimum_price'];
        if ( null === $minimum ) {
            return YATOON_Customer_Language::customer_text( 'Price varies' );
        }
        return sprintf(
            /* translators: %s is the lowest service option price. */
            YATOON_Customer_Language::customer_text( 'From %s' ),
            yatoon_money( $minimum )
        );
    }
}

if ( function_exists( 'add_action' ) ) {
    add_action( 'yatoon_booking_created', array( 'YATOON_Service_Pricing', 'mark_new_booking' ), 1 );
    add_action( 'admin_init', array( 'YATOON_Service_Pricing', 'maybe_schedule_square_pricing' ) );
    add_action( 'yatoon_refresh_square_pricing', array( 'YATOON_Service_Pricing', 'refresh_square_pricing' ) );
}
