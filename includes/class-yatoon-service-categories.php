<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Persistent service-category registry.
 *
 * Service rows remain the source of each service's assignment, while this
 * registry lets an administrator create an empty category before assigning a
 * service to it. Existing sites are migrated lazily by merging distinct values
 * from yatoon_services whenever the list is read.
 */
class YATOON_Service_Categories {

    const OPTION_KEY = 'yatoon_service_categories';
    const ORDER_OPTION_KEY = 'yatoon_category_order';
    const LEGACY_MENU_ORDER_OPTION_KEY = 'yatoon_menu_cat_order';
    const LABELS_OPTION_KEY = 'yatoon_category_display_labels';

    /** Return saved storefront labels, including the legacy label|category format. */
    public static function display_labels() {
        $labels = get_option( self::LABELS_OPTION_KEY, array() );
        $labels = is_array( $labels ) ? $labels : array();
        $legacy = get_option( self::ORDER_OPTION_KEY, array() );
        if ( is_string( $legacy ) ) {
            foreach ( preg_split( '/\r\n|\r|\n/', $legacy ) as $line ) {
                $parts = array_map( 'trim', explode( '|', $line, 2 ) );
                if ( 2 === count( $parts ) && '' !== $parts[0] && '' !== $parts[1] ) {
                    $labels[ $parts[1] ] = $parts[0];
                }
            }
        }
        return $labels;
    }

    /** Return the shared customer-facing label for a category. */
    public static function label( $name ) {
        foreach ( self::display_labels() as $category => $label ) {
            if ( self::key( $category ) === self::key( $name ) && '' !== trim( (string) $label ) ) {
                return (string) $label;
            }
        }
        return $name;
    }

    /** Save a display name without changing service assignments. */
    public static function set_display_label( $name, $label ) {
        $labels = self::display_labels();
        if ( is_string( get_option( self::ORDER_OPTION_KEY, array() ) ) ) {
            self::set_order( self::all() );
        }
        foreach ( array_keys( $labels ) as $category ) {
            if ( self::key( $category ) === self::key( $name ) ) {
                unset( $labels[ $category ] );
            }
        }
        $label = sanitize_text_field( $label );
        $labels[ sanitize_text_field( $name ) ] = '' !== $label ? $label : $name;
        update_option( self::LABELS_OPTION_KEY, $labels, false );
    }

    /**
     * Return all registered and currently assigned category names.
     *
     * @param array|null $assigned Optional category names already read by a caller.
     * @return string[]
     */
    public static function all( $assigned = null ) {
        if ( null === $assigned ) {
            global $wpdb;
            $assigned = yatoon_db_get_col( "SELECT DISTINCT category FROM {$wpdb->prefix}yatoon_services WHERE category IS NOT NULL AND category <> '' ORDER BY category ASC" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
        }

        // Assigned values come first so their exact casing remains canonical
        // when an older registry entry differs only by letter case.
        return self::ordered( self::normalize( array_merge( (array) $assigned, self::registered() ) ) );
    }

    /**
     * Register one category without assigning services to it.
     *
     * @param string $name Category name.
     * @return bool True when a new category was added.
     */
    public static function register( $name ) {
        $name       = sanitize_text_field( $name );
        $categories = self::registered();
        if ( '' === $name || self::contains( $categories, $name ) ) {
            return false;
        }

        $ordered_before = self::all();
        $categories[]   = $name;
        update_option( self::OPTION_KEY, self::normalize( $categories ), false );
        self::set_order( array_merge( $ordered_before, array( $name ) ) );
        return true;
    }

    /**
     * Register multiple category names in one option write.
     *
     * @param array $names Category names.
     * @return void
     */
    public static function register_many( $names ) {
        $ordered_before = self::all();
        $categories     = self::normalize( array_merge( self::registered(), (array) $names ) );
        update_option( self::OPTION_KEY, $categories, false );
        self::set_order( array_merge( $ordered_before, (array) $names ) );
    }

    /**
     * Return category names in the one shared storefront order.
     *
     * Categories not explicitly ordered are kept after the ordered categories
     * and sorted alphabetically, so a newly imported category is predictable.
     *
     * @param array $names Category names.
     * @return string[]
     */
    public static function ordered( $names ) {
        $names = self::normalize( $names );
        $ranks = self::order_map();
        usort( $names, static function ( $left, $right ) use ( $ranks ) {
            $left_key  = self::key( $left );
            $right_key = self::key( $right );
            $left_rank  = isset( $ranks[ $left_key ] ) ? $ranks[ $left_key ] : PHP_INT_MAX;
            $right_rank = isset( $ranks[ $right_key ] ) ? $ranks[ $right_key ] : PHP_INT_MAX;
            if ( $left_rank === $right_rank ) {
                return strcasecmp( $left, $right );
            }
            return $left_rank < $right_rank ? -1 : 1;
        } );
        return $names;
    }

    /**
     * Reorder a category-keyed array while preserving its original keys.
     *
     * @param array $groups Category-keyed values.
     * @return array
     */
    public static function ordered_groups( $groups ) {
        $remaining = is_array( $groups ) ? $groups : array();
        $ordered   = array();
        foreach ( self::ordered( array_keys( $remaining ) ) as $name ) {
            foreach ( array_keys( $remaining ) as $key ) {
                if ( 0 === strcasecmp( (string) $key, $name ) ) {
                    $ordered[ $key ] = $remaining[ $key ];
                    unset( $remaining[ $key ] );
                    break;
                }
            }
        }
        return array_merge( $ordered, $remaining );
    }

    /**
     * Save the canonical category order and mirror the legacy service-menu
     * option so existing installations and extensions remain in sync.
     *
     * @param array $names Requested category names.
     * @return string[] Saved canonical category names.
     */
    public static function set_order( $names ) {
        // Capture legacy display labels before replacing its text order with ranks.
        $labels = self::display_labels();
        $available = self::all();
        $by_key    = array();
        foreach ( $available as $name ) {
            $by_key[ self::key( $name ) ] = $name;
        }

        $ordered = array();
        $seen    = array();
        foreach ( self::normalize( $names ) as $name ) {
            $key = self::key( $name );
            if ( isset( $by_key[ $key ] ) && ! isset( $seen[ $key ] ) ) {
                $ordered[]  = $by_key[ $key ];
                $seen[ $key ] = true;
            }
        }
        foreach ( $available as $name ) {
            $key = self::key( $name );
            if ( ! isset( $seen[ $key ] ) ) {
                $ordered[]  = $name;
                $seen[ $key ] = true;
            }
        }

        $map = array();
        foreach ( $ordered as $index => $name ) {
            $map[ $name ] = $index;
        }
        update_option( self::ORDER_OPTION_KEY, $map, false );
        if ( $labels ) {
            update_option( self::LABELS_OPTION_KEY, $labels, false );
        }
        update_option( self::LEGACY_MENU_ORDER_OPTION_KEY, $ordered, false );
        return $ordered;
    }

    /**
     * Replace a category in the registry and saved booking-form order.
     *
     * @param string $old_name Previous name.
     * @param string $new_name New name.
     * @return void
     */
    public static function rename( $old_name, $new_name ) {
        $old_name   = sanitize_text_field( $old_name );
        $new_name   = sanitize_text_field( $new_name );
        $labels     = self::display_labels();
        foreach ( array_keys( $labels ) as $category ) {
            if ( self::key( $category ) === self::key( $old_name ) ) {
                $label = $labels[ $category ];
                unset( $labels[ $category ] );
                if ( '' !== $new_name ) {
                    $labels[ $new_name ] = self::key( $label ) === self::key( $old_name ) ? $new_name : $label;
                }
            }
        }
        // Persist after the legacy text has been consumed by set_order below.
        $categories = array();
        foreach ( self::registered() as $category ) {
            if ( 0 !== strcasecmp( $category, $old_name ) ) {
                $categories[] = $category;
            }
        }
        if ( '' !== $new_name ) {
            $categories[] = $new_name;
        }
        update_option( self::OPTION_KEY, self::normalize( $categories ), false );
        self::update_saved_order( $old_name, $new_name );
        update_option( self::LABELS_OPTION_KEY, $labels, false );
    }

    /**
     * Remove a category from the registry and saved booking-form order.
     *
     * @param string $name Category name.
     * @return void
     */
    public static function remove( $name ) {
        self::rename( $name, '' );
    }

    /** @return string[] */
    private static function registered() {
        $stored = get_option( self::OPTION_KEY, array() );
        return self::normalize( is_array( $stored ) ? $stored : array() );
    }

    /**
     * Sanitize and case-insensitively deduplicate category names.
     *
     * @param array $names Category names.
     * @return string[]
     */
    private static function normalize( $names ) {
        $normalized = array();
        $seen       = array();
        foreach ( (array) $names as $name ) {
            $name = trim( sanitize_text_field( (string) $name ) );
            if ( '' === $name ) {
                continue;
            }
            $key = function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
            if ( isset( $seen[ $key ] ) ) {
                continue;
            }
            $seen[ $key ] = true;
            $normalized[] = $name;
        }
        return $normalized;
    }

    /**
     * Case-insensitive membership check.
     *
     * @param array  $categories Category names.
     * @param string $name       Candidate name.
     * @return bool
     */
    private static function contains( $categories, $name ) {
        foreach ( (array) $categories as $category ) {
            if ( 0 === strcasecmp( (string) $category, (string) $name ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Keep the optional front-end category order aligned with CRUD changes.
     *
     * @param string $old_name Previous category name.
     * @param string $new_name Replacement, or empty when deleting.
     * @return void
     */
    private static function update_saved_order( $old_name, $new_name ) {
        $current = self::ordered( array_keys( self::order_map() ) );
        $updated = array();
        foreach ( $current as $name ) {
            if ( 0 === strcasecmp( $name, $old_name ) ) {
                if ( '' !== $new_name ) {
                    $updated[] = $new_name;
                }
            } else {
                $updated[] = $name;
            }
        }
        self::set_order( $updated );
    }

    /** @return array<string,int> */
    private static function order_map() {
        $stored = get_option( self::ORDER_OPTION_KEY, array() );
        $map    = array();
        if ( is_array( $stored ) ) {
            foreach ( $stored as $name => $position ) {
                if ( is_int( $name ) && is_string( $position ) && '' !== trim( $position ) ) {
                    $map[ self::key( $position ) ] = $name;
                    continue;
                }
                if ( is_string( $name ) && '' !== trim( $name ) ) {
                    $map[ self::key( $name ) ] = max( 0, intval( $position ) );
                }
            }
        } elseif ( is_string( $stored ) ) {
            foreach ( preg_split( '/\r\n|\r|\n/', $stored ) as $position => $line ) {
                $parts = array_map( 'trim', explode( '|', (string) $line, 2 ) );
                $name  = count( $parts ) > 1 ? $parts[1] : $parts[0];
                if ( '' !== $name ) {
                    $map[ self::key( $name ) ] = $position;
                }
            }
        }
        if ( empty( $map ) ) {
            foreach ( (array) get_option( self::LEGACY_MENU_ORDER_OPTION_KEY, array() ) as $position => $name ) {
                $name = sanitize_text_field( (string) $name );
                if ( '' !== $name ) {
                    $map[ self::key( $name ) ] = $position;
                }
            }
        }
        return $map;
    }

    private static function key( $name ) {
        $name = trim( sanitize_text_field( (string) $name ) );
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
    }
}
