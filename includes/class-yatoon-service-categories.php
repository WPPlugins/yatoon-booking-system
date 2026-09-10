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
        return self::normalize( array_merge( (array) $assigned, self::registered() ) );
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

        $categories[] = $name;
        update_option( self::OPTION_KEY, self::normalize( $categories ), false );
        return true;
    }

    /**
     * Register multiple category names in one option write.
     *
     * @param array $names Category names.
     * @return void
     */
    public static function register_many( $names ) {
        $categories = self::normalize( array_merge( self::registered(), (array) $names ) );
        update_option( self::OPTION_KEY, $categories, false );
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
        $saved = get_option( 'yatoon_category_order', '' );
        if ( ! is_string( $saved ) || '' === trim( $saved ) ) {
            return;
        }

        $updated = array();
        foreach ( preg_split( '/\r\n|\r|\n/', $saved ) as $line ) {
            $line = trim( $line );
            if ( '' === $line ) {
                continue;
            }
            $parts   = array_map( 'trim', explode( '|', $line, 2 ) );
            $db_name = count( $parts ) > 1 ? $parts[1] : $parts[0];
            if ( 0 !== strcasecmp( $db_name, $old_name ) ) {
                $updated[] = $line;
                continue;
            }
            if ( '' === $new_name ) {
                continue;
            }
            $label     = count( $parts ) > 1 && 0 !== strcasecmp( $parts[0], $old_name ) ? $parts[0] : $new_name;
            $updated[] = count( $parts ) > 1 ? $label . '|' . $new_name : $new_name;
        }

        update_option( 'yatoon_category_order', implode( "\n", $updated ), false );
    }
}

