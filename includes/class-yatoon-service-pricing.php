<?php
/** Shared customer-facing service price and duration previews. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class YATOON_Service_Pricing {
    /** @var array<int,array> */
    private static $options = array();

    /** Load option rows once for a list of service cards. */
    public static function preload( $services ) {
        global $wpdb;
        $missing = array();
        foreach ( (array) $services as $service ) {
            $id = absint( $service->id ?? 0 );
            if ( $id && ! array_key_exists( $id, self::$options ) ) {
                $missing[ $id ] = $id;
            }
        }
        foreach ( array_chunk( array_values( $missing ), 200 ) as $ids ) {
            foreach ( $ids as $id ) { self::$options[ $id ] = array(); }
            $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT service_id, price_modifier, duration_minutes, group_name, is_required
                 FROM {$wpdb->prefix}yatoon_service_options
                 WHERE service_id IN ({$placeholders})
                 ORDER BY sort_order ASC, id ASC",
                ...$ids
            ) );
            foreach ( (array) $rows as $row ) {
                self::$options[ (int) $row->service_id ][] = $row;
            }
        }
    }

    /** Match the booking card: compare primary options, excluding optional add-ons. */
    public static function summary( $service ) {
        $id = absint( $service->id ?? 0 );
        if ( $id && ! array_key_exists( $id, self::$options ) ) {
            self::preload( array( $service ) );
        }
        $base_price = (float) ( $service->price ?? 0 );
        $base_duration = (int) ( $service->duration_minutes ?? 0 );
        $prices = array();
        $durations = array();
        foreach ( self::$options[ $id ] ?? array() as $option ) {
            $group_name = strtolower( trim( (string) ( $option->group_name ?? '' ) ) );
            $is_addon = false !== strpos( $group_name, 'add' ) || false !== strpos( $group_name, 'extra' );
            if ( $is_addon && empty( $option->is_required ) ) { continue; }
            $price = $base_price + (float) ( $option->price_modifier ?? 0 );
            if ( $price > 0 ) { $prices[] = $price; }
            $duration = (int) ( $option->duration_minutes ?? 0 );
            if ( $duration > 0 ) { $durations[] = $duration; }
        }
        if ( ! $prices && $base_price > 0 ) { $prices[] = $base_price; }
        if ( ! $durations && $base_duration > 0 ) { $durations[] = $base_duration; }

        $duration_label = $base_duration > 0 ? $base_duration . ' min+' : '';
        if ( $durations ) {
            $min_duration = min( $durations );
            $max_duration = max( $durations );
            $duration_label = $min_duration === $max_duration
                ? $min_duration . ' min'
                : $min_duration . '-' . $max_duration . ' min';
        }

        $minimum_price = $prices ? min( $prices ) : null;
        $maximum_price = $prices ? max( $prices ) : null;
        $price_label = __( 'Price varies', 'yatoon-booking-system' );
        if ( null !== $minimum_price ) {
            $price_label = $minimum_price === $maximum_price
                ? '$' . number_format( $minimum_price, 0 )
                : 'from $' . number_format( $minimum_price, 0 );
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
            return __( 'Price varies', 'yatoon-booking-system' );
        }
        return sprintf(
            /* translators: %s is the lowest service option price. */
            __( 'From %s', 'yatoon-booking-system' ),
            '$' . number_format( $minimum, 2 )
        );
    }
}
