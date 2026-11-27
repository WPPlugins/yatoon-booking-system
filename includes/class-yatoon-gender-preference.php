<?php
/** Optional customer preference. A restricted choice is always a hard constraint. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class YATOON_Gender_Preference {
    /**
     * Writes that mirror a change already made in the external calendar.
     *
     * The salon reassigning a visit in Square is the business's own decision
     * and has already happened there. Refusing to copy it left the local
     * calendar showing the old team member (and the new one looking free for
     * online booking at that time). The guard stays in force for every change
     * made in Yatoon itself.
     */
    private static $external_sync = 0;

    public static function begin_external_sync() { ++self::$external_sync; }

    public static function end_external_sync() { self::$external_sync = max( 0, self::$external_sync - 1 ); }

    public static function clear_caches() {
        if (function_exists('yatoon_bump_availability_cache_version')) { yatoon_bump_availability_cache_version(); }
        if (function_exists('yatoon_purge_frontend_caches')) { yatoon_purge_frontend_caches(); }
    }

    /** Validation message that follows the business's staff title (for example "nail technician"). */
    public static function review_message( $plural = false ) {
        $title = YATOON_Staff_Terminology::config()['singular'];
        return $plural
            /* translators: %s: singular staff title, for example nail technician. */
            ? sprintf( __( 'Please review your %s preferences.', 'yatoon-booking-system' ), $title )
            /* translators: %s: singular staff title, for example nail technician. */
            : sprintf( __( 'Please review your %s preference.', 'yatoon-booking-system' ), $title );
    }

    public static function enabled() {
        return '1' === (string) get_option( 'yatoon_gender_preference_enabled', '0' );
    }

    /** Reject unknown input; never turn an invalid restriction into "any". */
    public static function normalize( $value ) {
        if ( ! is_string( $value ) ) { return null; }
        return in_array( $value, array( 'any', 'female', 'male' ), true ) ? $value : null;
    }

    /** A customer's saved choice, read from their client profile. Anything unknown means "any". */
    public static function client_value( $value ) {
        $preference = self::normalize( is_string( $value ) ? $value : 'any' );
        return null === $preference ? 'any' : $preference;
    }

    public static function row( $row ) {
        $row = (array) $row;
        return self::normalize( $row['gender_preference'] ?? 'any' );
    }

    public static function request( $key = 'gender_preference' ) {
        $value = isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : 'any';
        $preference = self::normalize( $value );
        if ( null === $preference ) {
            wp_send_json_error( array( 'message' => self::review_message(), 'code' => 'invalid_gender_preference' ) );
        }
        return $preference;
    }

    public static function request_list( $count ) {
        if ( ! isset( $_POST['all_gender_preferences'] ) || '' === $_POST['all_gender_preferences'] ) { return array_fill( 0, $count, self::request() ); }
        $raw = wp_unslash( $_POST['all_gender_preferences'] );
        $list = is_string( $raw ) ? json_decode( $raw, true ) : null;
        if ( ! is_array( $list ) || count( $list ) !== $count || array_keys( $list ) !== range( 0, $count - 1 ) ) {
            wp_send_json_error( array( 'message' => self::review_message( true ) ) );
        }
        if (isset($_POST['gender_preference']) && $list[0] !== self::request()) { wp_send_json_error(array('message'=>self::review_message( true ))); }
        foreach ( $list as $value ) {
            if ( null === self::normalize( $value ) ) { wp_send_json_error( array( 'message' => self::review_message( true ) ) ); }
        }
        return $list;
    }

    /** Unspecified/undisclosed staff never match a restricted preference. */
    public static function matches( $staff_id, $preference ) {
        if ( 'any' === $preference ) { return true; }
        if ( null === self::normalize( $preference ) || ! absint( $staff_id ) ) { return false; }
        global $wpdb;
        $gender = yatoon_db_get_var( $wpdb->prepare( "SELECT gender FROM {$wpdb->prefix}yatoon_staff WHERE id=%d", absint( $staff_id ) ) );
        return $gender === $preference;
    }

    public static function filter_ids( array $ids, $preference ) {
        return array_values( array_filter( $ids, static function ( $id ) use ( $preference ) { return self::matches( $id, $preference ); } ) );
    }

    public static function filter_staff( array $staff, $preference ) {
        if ( 'any' === $preference ) { return $staff; }
        return array_values( array_filter( $staff, static function ( $member ) use ( $preference ) {
            $member = (object) $member;
            return ! empty( $member->id ) && self::matches( $member->id, $preference );
        } ) );
    }

    public static function message() {
        return __( 'No appointments match your technician preference. Please choose another date or change your preference.', 'yatoon-booking-system' );
    }

    public static function note() {
        $default = YATOON_Customer_Language::customer_text( 'Have a preference? Select a technician.' );
        $value = trim( (string) get_option( 'yatoon_any_staff_note', $default ) );
        // Earlier releases stored the full static sentence in this field. Keep
        // any useful trailing guidance, while removing the now-contradictory
        // gender-neutral lead sentence so the card can provide a dynamic one.
        $value = preg_replace( '/^we[’\']ll match you with any available technician(?:,\s*(?:male or female|female or male))?[.!]?\s*/iu', '', $value );
        if ( 'Choose a specific technician or let us match you.' === $value || 'Have a preference? Select a technician.' === $value ) { return $default; }
        return '' !== $value ? $value : $default;
    }

    /** Final database guard for admin, portal, REST and customer reassignment. */
    public static function guard_write( $method, array $args ) {
        global $wpdb;
        if ( self::$external_sync > 0 ) { return true; }
        if ( ! in_array( $method, array( 'insert', 'replace', 'update' ), true ) || ( $args[0] ?? '' ) !== $wpdb->prefix . 'yatoon_bookings' ) { return true; }
        $data = (array) ( $args[1] ?? array() );
        if ( 'update' === $method ) {
            if ( ! array_key_exists( 'staff_id', $data ) && ! array_key_exists( 'gender_preference', $data ) ) { return true; }
            $where = (array) ( $args[2] ?? array() );
            // Use wpdb directly: this guard is called by the database wrapper.
            $clauses = array(); $values = array();
            foreach ( $where as $key => $value ) {
                if ( ! preg_match( '/^[a-zA-Z0-9_]+$/D', $key ) ) { return false; }
                if ( null === $value ) { $clauses[] = '`' . $key . '` IS NULL'; }
                else { $clauses[] = '`' . $key . '`=%s'; $values[] = $value; }
            }
            if ( ! $clauses ) { return false; }
            // The leading %d=%d keeps at least one placeholder when every clause is IS NULL.
            $sql = "SELECT id,staff_id,gender_preference FROM {$wpdb->prefix}yatoon_bookings WHERE %d=%d AND " . implode( ' AND ', $clauses );
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Column names are allowlisted by the regex above and every value is a %s placeholder.
            $rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( 1, 1 ), $values ) ) );
            if ( $wpdb->last_error ) { return false; }
            foreach ( (array) $rows as $row ) {
                // A value already in the database that we do not recognise (an
                // empty string on a row written before the column had its
                // default) is not a restriction. Treating it as one refused
                // every later staff change on that appointment - including the
                // ones the Square sync makes when a visit is moved to another
                // team member - and the refusal was invisible.
                $old = self::row( $row );
                if ( null === $old ) { $old = 'any'; }
                // Changing an employee or editing services cannot erase consent.
                if ( 'any' !== $old && isset( $data['gender_preference'] ) && $data['gender_preference'] !== $old ) { return false; }
                $preference = 'any' !== $old ? $old : self::row( $data );
                if ( ! self::matches( $data['staff_id'] ?? $row->staff_id, $preference ) ) { return false; }
            }
            return true;
        }
        if ('replace' === $method) {
            $existing=null;
            if (!empty($data['id'])) { $existing=$wpdb->get_row($wpdb->prepare("SELECT gender_preference FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d",absint($data['id']))); }
            if ($existing && 'any'!==self::row($existing) && self::row($existing)!==self::row($data)) { return false; }
        }
        return self::matches( $data['staff_id'] ?? 0, self::row( $data ) );
    }
}

add_action('update_option_yatoon_gender_preference_enabled',array('YATOON_Gender_Preference','clear_caches'));
add_action('update_option_yatoon_any_staff_note',array('YATOON_Gender_Preference','clear_caches'));
