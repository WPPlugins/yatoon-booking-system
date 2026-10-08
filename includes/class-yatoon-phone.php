<?php
/** Phone format checks shared by public booking requests. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class YATOON_Phone {
    /** Strict key for customer matching; never compare only a local suffix. */
    public static function match_key( $raw, $country_code = '1' ) {
        $raw = trim( (string) $raw );
        $country_code = (string) $country_code;
        if ( ! preg_match( '/^[1-9][0-9]{0,2}$/D', $country_code ) || ! preg_match( '/^\+?[0-9 ().-]+$/D', $raw ) ) { return ''; }
        $digits = preg_replace( '/\D/', '', $raw );
        if ( '+' !== substr( $raw, 0, 1 ) ) {
            if ( '1' === $country_code && 11 === strlen( $digits ) && '1' === $digits[0] ) { /* Already country-prefixed. */ }
            elseif ( '1' === $country_code && 10 !== strlen( $digits ) ) { return ''; }
            else { $digits = $country_code . $digits; }
        }
        return preg_match( '/^[1-9][0-9]{7,14}$/D', $digits ) ? '+' . $digits : '';
    }

    /** Return a translated error, or an empty string for an acceptable format. */
    public static function error( $raw, $mode, $required = false ) {
        $raw = trim( (string) $raw );
        if ( '' === $raw ) {
            return $required ? __( 'Please enter your phone number.', 'yatoon-booking-system' ) : '';
        }
        if ( ! preg_match( '/^\+?[0-9\s().-]+$/D', $raw ) ) {
            return __( 'Please enter a valid phone number.', 'yatoon-booking-system' );
        }
        $number = self::normalize( $raw, $mode );
        if ( 'us_only' !== $mode ) {
            return preg_match( '/^\+[1-9][0-9]{5,14}$/D', $number ) ? '' : __( 'Include the country code, starting with +, and 6 to 15 digits.', 'yatoon-booking-system' );
        }
        if ( '+' === $raw[0] && ! preg_match( '/^1[0-9]{10}$/D', preg_replace( '/\D/', '', $raw ) ) ) {
            return __( 'Please enter a valid 10-digit US phone number.', 'yatoon-booking-system' );
        }
        if ( ! preg_match( '/^[2-9][0-9]{2}[2-9][0-9]{6}$/D', $number ) ) {
            return __( 'Please enter a valid 10-digit US phone number.', 'yatoon-booking-system' );
        }
        if ( 1 === strlen( count_chars( $number, 3 ) ) || in_array( $number, array( '1234567890', '0123456789', '9876543210', '5555555555', '1231231234' ), true ) ) {
            return __( 'Please enter a valid phone number.', 'yatoon-booking-system' );
        }
        return '';
    }

    public static function normalize( $raw, $mode ) {
        $raw = trim( (string) $raw );
        $digits = preg_replace( '/\D/', '', $raw );
        if ( 'us_only' === $mode ) {
            return 11 === strlen( $digits ) && '1' === $digits[0] ? substr( $digits, 1 ) : $digits;
        }
        if ( 0 === strpos( $raw, '+' ) ) { return '+' . $digits; }
        if ( 0 === strpos( $digits, '00' ) ) { return '+' . substr( $digits, 2 ); }
        return $digits;
    }

    public static function to_e164( $raw, $mode ) {
        $number = self::normalize( $raw, $mode );
        if ( '' === $number ) { return ''; }
        return 'us_only' === $mode ? '+1' . $number : $number;
    }

    /** Compare complete country codes; do not conflate matching local suffixes. */
    public static function is_blocked( $raw, $blocked, $mode ) {
        $number = self::normalize( $raw, $mode );
        if ( '' === $number ) { return false; }
        foreach ( $blocked as $candidate ) {
            if ( ltrim( $number, '+' ) === ltrim( self::normalize( $candidate, $mode ), '+' ) ) { return true; }
        }
        return false;
    }
}
