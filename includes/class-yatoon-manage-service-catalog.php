<?php
/**
 * Service, variation and add-on catalog used by customer appointment changes.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Manage_Service_Catalog {
    /** Most add-ons a customer can keep on one service in a self-service change. */
    const MAX_ADDONS = 30;

    public static function choices() {
        global $wpdb;
        $services = yatoon_db_get_results(
            "SELECT id, name, duration_minutes, price
             FROM {$wpdb->prefix}yatoon_services
             WHERE is_active = 1 AND is_addon_only = 0
             ORDER BY sort_order ASC, name ASC, id ASC"
        );
        $options = yatoon_db_get_results(
            "SELECT id, service_id, name, duration_minutes, price_modifier, square_id, square_version, sort_order
             FROM {$wpdb->prefix}yatoon_service_options
             WHERE COALESCE(group_name, '') != 'Add-on'
             ORDER BY service_id ASC, sort_order ASC, name ASC, id ASC"
        );
        $by_service = array();
        foreach ( (array) $options as $option ) {
            $by_service[ absint( $option->service_id ) ][] = $option;
        }

        $choices = array();
        foreach ( (array) $services as $service ) {
            $service_id = absint( $service->id );
            $main_options = $by_service[ $service_id ] ?? array();
            foreach ( $main_options as $option ) {
                $choices[] = array(
                    'value'      => $service_id . ':' . absint( $option->id ),
                    'service_id' => $service_id,
                    'option_id'  => absint( $option->id ),
                    'group'      => (string) $service->name,
                    'name'       => (string) $option->name,
                    'duration'   => self::main_duration( $service, $option ),
                    'price'      => (float) $service->price + (float) $option->price_modifier,
                    'is_whole'   => false,
                );
            }
        }
        return $choices;
    }

    /**
     * Add-ons a customer may choose for each service, grouped the way the booking page groups
     * them. Imported Square modifiers are left out: Square keeps no record of them on a booking,
     * so a self-service change could not carry them over safely.
     *
     * @return array<int, array> service id => list of groups, each with its add-ons.
     */
    public static function addon_catalog( array $service_ids = array() ) {
        global $wpdb;
        $where = '';
        $service_ids = array_values( array_filter( array_map( 'absint', $service_ids ) ) );
        if ( $service_ids ) {
            $where = ' AND service_id IN (' . implode( ',', $service_ids ) . ')';
        }
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the IN list holds absint() ids only.
        $rows = yatoon_db_get_results( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE group_name = 'Add-on'{$where} ORDER BY service_id ASC, sort_order ASC, id ASC" );
        $catalog = array();
        $configs = array();
        foreach ( (array) $rows as $row ) {
            if ( ! self::addon_offered( $row ) ) {
                continue;
            }
            $service_id = absint( $row->service_id );
            if ( ! isset( $configs[ $service_id ] ) ) {
                $configs[ $service_id ] = function_exists( 'yatoon_option_group_config' ) ? yatoon_option_group_config( $service_id ) : array( 'groups' => array(), 'options' => array() );
            }
            $meta = function_exists( 'yatoon_option_group_meta' ) ? yatoon_option_group_meta( $row, $configs[ $service_id ] ) : array(
                'option_group_id' => 'addons', 'option_group_label' => __( 'Add-ons', 'yatoon-booking-system' ), 'selection_mode' => 'multiple',
                'group_required' => false, 'group_min' => 0, 'group_max' => 0, 'price_mode' => 'auto', 'default_selected' => false,
            );
            $group_id = (string) $meta['option_group_id'];
            if ( ! isset( $catalog[ $service_id ][ $group_id ] ) ) {
                $catalog[ $service_id ][ $group_id ] = array(
                    'id'       => $group_id,
                    'label'    => (string) $meta['option_group_label'],
                    'mode'     => 'single' === $meta['selection_mode'] ? 'single' : 'multiple',
                    'required' => ! empty( $meta['group_required'] ),
                    'min'      => max( 0, (int) $meta['group_min'] ),
                    'max'      => max( 0, (int) $meta['group_max'] ),
                    // The service's own "fixed / expanded / collapsed" setting, as on the booking page.
                    'display'  => in_array( $configs[ $service_id ]['groups'][ $group_id ]['display'] ?? 'fixed', array( 'fixed', 'expanded', 'collapsed' ), true ) ? $configs[ $service_id ]['groups'][ $group_id ]['display'] : 'fixed',
                    'addons'   => array(),
                );
            }
            $varies = self::addon_price_varies( $row, (string) $meta['price_mode'] );
            $price = max( 0, (float) $row->price_modifier );
            $catalog[ $service_id ][ $group_id ]['addons'][] = array(
                'id'         => absint( $row->id ),
                'name'       => (string) $row->name,
                'price'      => $price,
                'duration'   => max( 0, (int) $row->duration_minutes ),
                'varies'     => $varies,
                'price_label' => $varies ? __( 'Price varies', 'yatoon-booking-system' ) : ( $price > 0 ? '+' . self::money( $price ) : __( 'Included', 'yatoon-booking-system' ) ),
                'default'    => ! empty( $meta['default_selected'] ),
            );
        }
        $out = array();
        foreach ( $catalog as $service_id => $groups ) {
            $out[ $service_id ] = array_values( $groups );
        }
        return $out;
    }

    /** Add-on option ids saved on a booking, sorted. */
    public static function current_addon_ids( $booking_id, $include_square = false ) {
        global $wpdb;
        $ids = array_map( 'absint', (array) yatoon_db_get_col( $wpdb->prepare(
            "SELECT o.id
             FROM {$wpdb->prefix}yatoon_booking_options bo
             INNER JOIN {$wpdb->prefix}yatoon_service_options o ON o.id=bo.option_id
             WHERE bo.booking_id=%d AND o.group_name='Add-on'",
            absint( $booking_id )
        ) ) );
        $ids = array_values( array_unique( array_filter( $ids ) ) );
        if ( ! $include_square ) {
            $ids = array_values( array_diff( $ids, array_keys( self::square_modifier_addons( $booking_id ) ) ) );
        }
        sort( $ids, SORT_NUMERIC );
        return $ids;
    }

    /**
     * Add-ons staff recorded from a Square appointment (Square modifiers). They are history
     * of what Square holds, never offered online, and go when the services are changed here.
     * Returns option id => name.
     */
    public static function square_modifier_addons( $booking_id ) {
        if ( ! function_exists( 'yatoon_square_modifier_binding' ) ) {
            return array();
        }
        global $wpdb;
        $rows = yatoon_db_get_results( $wpdb->prepare(
            "SELECT o.* FROM {$wpdb->prefix}yatoon_booking_options bo
             INNER JOIN {$wpdb->prefix}yatoon_service_options o ON o.id=bo.option_id
             WHERE bo.booking_id=%d AND o.group_name='Add-on'",
            absint( $booking_id )
        ) );
        $out = array();
        foreach ( (array) $rows as $row ) {
            $binding = yatoon_square_modifier_binding( $row );
            if ( is_array( $binding ) && ! empty( $binding['confirmed_only'] ) ) {
                $out[ absint( $row->id ) ] = (string) $row->name;
            }
        }
        return $out;
    }

    public static function square_modifier_addon_names( $booking_id ) {
        return array_values( self::square_modifier_addons( $booking_id ) );
    }

    /** True when a booking carries add-ons staff recorded from Square. */
    public static function booking_has_square_modifier( $booking_id ) {
        return (bool) self::square_modifier_addons( $booking_id );
    }

    /** Unlink the recorded Square add-ons once the services were changed here. */
    public static function remove_square_modifier_addons( $booking_id ) {
        global $wpdb;
        foreach ( array_keys( self::square_modifier_addons( $booking_id ) ) as $option_id ) {
            yatoon_db_query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}yatoon_booking_options WHERE booking_id=%d AND option_id=%d", absint( $booking_id ), absint( $option_id ) ) );
        }
    }

    /**
     * Read a posted add-on list: positive whole numbers, no duplicates. Returns a sorted list,
     * or a WP_Error for anything else.
     */
    public static function normalize_addon_ids( $raw ) {
        if ( null === $raw || '' === $raw ) {
            return array();
        }
        if ( is_string( $raw ) ) {
            $raw = json_decode( $raw, true );
        }
        if ( ! is_array( $raw ) || count( $raw ) > self::MAX_ADDONS ) {
            return new WP_Error( 'invalid_addons', __( 'Invalid add-on selection. Please review your add-ons.', 'yatoon-booking-system' ) );
        }
        $ids = array();
        foreach ( $raw as $value ) {
            if ( ! is_scalar( $value ) || ! ctype_digit( (string) $value ) || (int) $value < 1 || isset( $ids[ (int) $value ] ) ) {
                return new WP_Error( 'invalid_addons', __( 'Invalid add-on selection. Please review your add-ons.', 'yatoon-booking-system' ) );
            }
            $ids[ (int) $value ] = true;
        }
        $ids = array_keys( $ids );
        sort( $ids, SORT_NUMERIC );
        return $ids;
    }

    public static function current_main_option_id( $booking_id ) {
        global $wpdb;
        return absint( yatoon_db_get_var( $wpdb->prepare(
            "SELECT o.id
             FROM {$wpdb->prefix}yatoon_booking_options bo
             INNER JOIN {$wpdb->prefix}yatoon_service_options o ON o.id=bo.option_id
             WHERE bo.booking_id=%d
               AND (o.group_name IS NULL OR o.group_name='' OR o.group_name!='Add-on')
             ORDER BY bo.id ASC LIMIT 1",
            absint( $booking_id )
        ) ) );
    }

    /**
     * Resolve a service, its main variation and (optionally) its add-ons.
     *
     * Price and duration follow the booking page: the main variation replaces the service's
     * own length and adds its price difference; every add-on adds its own price and minutes.
     * Pass $addon_ids = null to resolve the main variation only. Add-ons that do not belong to
     * the service, are not add-ons, or are not offered online make the whole choice invalid.
     */
    public static function resolve( $service_id, $option_id = 0, $addon_ids = null ) {
        global $wpdb;
        $service = yatoon_db_get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_services WHERE id=%d AND is_active=1 AND is_addon_only=0 LIMIT 1",
            absint( $service_id )
        ) );
        if ( ! $service || ! $option_id ) {
            return null;
        }
        $service->selected_option_id = 0;
        $option = yatoon_db_get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_service_options
             WHERE id=%d AND service_id=%d
               AND (group_name IS NULL OR group_name='' OR group_name!='Add-on') LIMIT 1",
            absint( $option_id ),
            absint( $service_id )
        ) );
        if ( ! $option ) {
            return null;
        }
        $addons = array();
        $addon_ids = null === $addon_ids ? array() : array_values( array_unique( array_filter( array_map( 'absint', (array) $addon_ids ) ) ) );
        if ( $addon_ids ) {
            $marks = implode( ',', array_fill( 0, count( $addon_ids ), '%d' ) );
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $marks is a list of %d placeholders.
            $addons = (array) yatoon_db_get_results( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}yatoon_service_options
                 WHERE service_id=%d AND group_name='Add-on' AND id IN ({$marks})
                 ORDER BY sort_order ASC, id ASC",
                array_merge( array( absint( $service_id ) ), $addon_ids )
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( count( $addons ) !== count( $addon_ids ) ) {
                return null;
            }
        }
        $base_price = (float) $service->price;
        $main_duration = self::main_duration( $service, $option );
        $addon_price = 0.0;
        $addon_minutes = 0;
        $addon_names = array();
        $sorted_ids = array();
        foreach ( $addons as $addon ) {
            $addon_price += (float) $addon->price_modifier;
            $addon_minutes += max( 0, (int) $addon->duration_minutes );
            $addon_names[] = (string) $addon->name;
            $sorted_ids[] = absint( $addon->id );
        }
        sort( $sorted_ids, SORT_NUMERIC );

        $service->selected_option_id      = absint( $option->id );
        $service->selected_option_name    = (string) $option->name;
        $service->selected_option_square_id = (string) $option->square_id;
        $service->selected_option_square_version = absint( $option->square_version );
        $service->selected_addon_ids      = $sorted_ids;
        $service->selected_addons         = $addons;
        $service->selected_addon_names    = $addon_names;
        $service->base_price              = $base_price;
        $service->option_extra_price      = (float) $option->price_modifier + $addon_price;
        $service->main_duration_minutes   = $main_duration;
        $service->addon_minutes           = $addon_minutes;
        $service->duration_minutes        = max( 1, $main_duration + $addon_minutes );
        $service->price                   = $base_price + (float) $option->price_modifier + $addon_price;
        return $service;
    }

    /**
     * Check a changed selection against the service's option rules (required groups, limits,
     * single-choice groups) and against what is offered online. Returns true or a WP_Error.
     */
    public static function validate_selection( $service_id, $option_id, array $addon_ids ) {
        foreach ( $addon_ids as $addon_id ) {
            $row = self::option_row( $addon_id );
            if ( ! $row || absint( $row->service_id ) !== absint( $service_id ) || ! self::addon_offered( $row ) ) {
                return new WP_Error( 'addon_unavailable', __( 'One of the selected add-ons is no longer available online. Please remove it or contact the salon.', 'yatoon-booking-system' ) );
            }
        }
        if ( ! function_exists( 'yatoon_validate_service_options' ) ) {
            return true;
        }
        $ids = array_merge( array( absint( $option_id ) ), array_map( 'absint', $addon_ids ) );
        $result = yatoon_validate_service_options( absint( $service_id ), array_map( 'strval', $ids ) );
        return is_wp_error( $result ) ? $result : true;
    }

    /** "Gel Manicure - Fill-in + Simple Nail Art" style label for emails and summaries. */
    public static function selection_label( $service_name, $option_name = '', array $addon_names = array() ) {
        $label = (string) $service_name;
        $option_name = (string) $option_name;
        if ( '' !== $option_name && ( ! function_exists( 'yatoon_is_generic_option_name' ) || ! yatoon_is_generic_option_name( $option_name ) )
            && 0 !== strcasecmp( trim( $option_name ), trim( $label ) ) ) {
            $label .= ' - ' . $option_name;
        }
        $addon_names = array_values( array_filter( array_map( 'trim', array_map( 'strval', $addon_names ) ), 'strlen' ) );
        if ( $addon_names ) {
            $label .= ' + ' . implode( ' + ', $addon_names );
        }
        return $label;
    }

    /** Names of the add-ons saved on a booking, in menu order. */
    public static function current_addon_names( $booking_id ) {
        global $wpdb;
        return array_map( 'strval', (array) yatoon_db_get_col( $wpdb->prepare(
            "SELECT o.name FROM {$wpdb->prefix}yatoon_booking_options bo
             INNER JOIN {$wpdb->prefix}yatoon_service_options o ON o.id=bo.option_id
             WHERE bo.booking_id=%d AND o.group_name='Add-on'
             ORDER BY o.sort_order ASC, o.id ASC",
            absint( $booking_id )
        ) ) );
    }

    /** Add-on id => name for a booking, so a page can show add-ons that are no longer offered online. */
    public static function current_addon_labels( $booking_id ) {
        global $wpdb;
        $rows = yatoon_db_get_results( $wpdb->prepare(
            "SELECT o.id, o.name FROM {$wpdb->prefix}yatoon_booking_options bo
             INNER JOIN {$wpdb->prefix}yatoon_service_options o ON o.id=bo.option_id
             WHERE bo.booking_id=%d AND o.group_name='Add-on'
             ORDER BY o.sort_order ASC, o.id ASC",
            absint( $booking_id )
        ) );
        $labels = array();
        foreach ( (array) $rows as $row ) {
            $labels[ (string) absint( $row->id ) ] = (string) $row->name;
        }
        // Add-ons recorded from Square are not carried over; the change dialog lists them separately.
        foreach ( array_keys( self::square_modifier_addons( $booking_id ) ) as $square_option_id ) {
            unset( $labels[ (string) $square_option_id ] );
        }
        return $labels;
    }

    /** Save the main variation and its add-ons for a booking, replacing what it had. */
    public static function replace_booking_options( $booking_id, $option_id, array $addon_ids = array() ) {
        global $wpdb;
        $booking_id = absint( $booking_id );
        $option_id  = absint( $option_id );
        if ( ! $booking_id ) {
            return false;
        }
        if ( false === yatoon_db_delete( $wpdb->prefix . 'yatoon_booking_options', array( 'booking_id' => $booking_id ), array( '%d' ) ) ) {
            return false;
        }
        $ids = array_merge( $option_id ? array( $option_id ) : array(), array_map( 'absint', $addon_ids ) );
        foreach ( array_values( array_unique( array_filter( $ids ) ) ) as $id ) {
            if ( false === yatoon_db_insert(
                $wpdb->prefix . 'yatoon_booking_options',
                array( 'booking_id' => $booking_id, 'option_id' => $id ),
                array( '%d', '%d' )
            ) ) {
                return false;
            }
        }
        return true;
    }

    /** An add-on is offered online when the booking page would offer it and it is not an imported Square modifier. */
    private static function addon_offered( $row ) {
        if ( 'Add-on' !== (string) ( $row->group_name ?? '' ) ) {
            return false;
        }
        if ( function_exists( 'yatoon_square_modifier_binding' ) && null !== yatoon_square_modifier_binding( $row ) ) {
            return false;
        }
        // In Square, an add-on that takes time or costs money must be its own Square service.
        if ( 'square' === (string) get_option( 'yatoon_active_platform', 'local' ) && '' === (string) ( $row->square_id ?? '' )
            && ( 0.0 !== (float) ( $row->price_modifier ?? 0 ) || 0 !== (int) ( $row->duration_minutes ?? 0 ) ) ) {
            return false;
        }
        return ! function_exists( 'yatoon_option_available' ) || yatoon_option_available( $row );
    }

    private static function option_row( $option_id ) {
        global $wpdb;
        return yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE id=%d LIMIT 1", absint( $option_id ) ) );
    }

    /** Same rule as the booking page: an explicit Price type wins, then the name, then a $0 price. */
    private static function addon_price_varies( $row, $mode ) {
        if ( 'fixed' === $mode ) {
            return false;
        }
        if ( 'varies' === $mode || 1 === preg_match( '/price\s*varies/i', (string) $row->name ) ) {
            return true;
        }
        return (float) $row->price_modifier <= 0;
    }

    private static function main_duration( $service, $option ) {
        $minutes = (int) ( $option->duration_minutes ?? 0 );
        return max( 1, $minutes > 0 ? $minutes : (int) ( $service->duration_minutes ?? 0 ) );
    }

    private static function money( $amount ) {
        return class_exists( 'YATOON_Tax' ) ? YATOON_Tax::format_money( $amount ) : '$' . number_format( (float) $amount, 2 );
    }
}
