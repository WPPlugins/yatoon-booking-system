<?php
/** Customer-facing titles for bookable staff. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class YATOON_Staff_Terminology {
    const TITLE_OPTION  = 'yatoon_staff_title';
    const CUSTOM_OPTION = 'yatoon_staff_title_custom';

    public static function choices() {
        return array(
            'professional'   => __( 'Professional', 'yatoon-booking-system' ),
            'nail_technician'=> __( 'Nail Technician', 'yatoon-booking-system' ),
            'stylist'        => __( 'Stylist', 'yatoon-booking-system' ),
            'barber'         => __( 'Barber', 'yatoon-booking-system' ),
            'therapist'      => __( 'Therapist', 'yatoon-booking-system' ),
            'esthetician'    => __( 'Esthetician', 'yatoon-booking-system' ),
            'custom'         => __( 'Custom', 'yatoon-booking-system' ),
        );
    }

    public static function config() {
        $key = sanitize_key( (string) get_option( self::TITLE_OPTION, 'professional' ) );
        if ( 'custom' === $key ) {
            $custom = (array) get_option( self::CUSTOM_OPTION, array() );
            $singular = self::clean_custom( $custom['singular'] ?? '' );
            $plural   = self::clean_custom( $custom['plural'] ?? '' );
            $article  = in_array( $custom['article'] ?? '', array( 'a', 'an' ), true ) ? $custom['article'] : 'a';
            if ( '' !== $singular && '' !== $plural ) {
                // Optional per-language names: a visitor viewing the booking page in another language gets
                // that language's title instead of the English one inserted into a translated sentence.
                $locale = class_exists( 'YATOON_Customer_Language' ) ? YATOON_Customer_Language::language() : '';
                $local  = ( $locale && isset( $custom['i18n'][ $locale ] ) && is_array( $custom['i18n'][ $locale ] ) ) ? $custom['i18n'][ $locale ] : array();
                $local_singular = self::clean_custom( $local['singular'] ?? '' );
                $local_plural   = self::clean_custom( $local['plural'] ?? '' );
                if ( '' !== $local_singular ) {
                    $singular = $local_singular;
                    $plural   = '' !== $local_plural ? $local_plural : $local_singular;
                }
                return array( 'key' => 'custom', 'singular' => self::sentence_case( $singular ), 'plural' => self::sentence_case( $plural ), 'article' => $article );
            }
            $key = 'professional';
        }

        $presets = array(
            'professional'    => array( YATOON_Customer_Language::customer_text( 'professional' ), YATOON_Customer_Language::customer_text( 'professionals' ), 'a' ),
            'nail_technician' => array( YATOON_Customer_Language::customer_text( 'nail technician' ), YATOON_Customer_Language::customer_text( 'nail technicians' ), 'a' ),
            'stylist'         => array( YATOON_Customer_Language::customer_text( 'stylist' ), YATOON_Customer_Language::customer_text( 'stylists' ), 'a' ),
            'barber'          => array( YATOON_Customer_Language::customer_text( 'barber' ), YATOON_Customer_Language::customer_text( 'barbers' ), 'a' ),
            'therapist'       => array( YATOON_Customer_Language::customer_text( 'therapist' ), YATOON_Customer_Language::customer_text( 'therapists' ), 'a' ),
            'esthetician'     => array( YATOON_Customer_Language::customer_text( 'esthetician' ), YATOON_Customer_Language::customer_text( 'estheticians' ), 'an' ),
        );
        $preset = $presets[ $key ] ?? $presets['professional'];
        return array( 'key' => isset( $presets[ $key ] ) ? $key : 'professional', 'singular' => $preset[0], 'plural' => $preset[1], 'article' => $preset[2] );
    }

    public static function save( array $data ) {
        $choices = self::choices();
        $raw_key = $data['yatoon_staff_title'] ?? 'professional';
        $key = is_scalar( $raw_key ) ? sanitize_key( wp_unslash( (string) $raw_key ) ) : 'professional';
        if ( ! isset( $choices[ $key ] ) ) { $key = 'professional'; }
        update_option( self::TITLE_OPTION, $key, false );
        if ( 'custom' === $key ) {
            $raw_article = $data['yatoon_staff_title_article'] ?? '';
            $raw_article = is_scalar( $raw_article ) ? sanitize_key( wp_unslash( (string) $raw_article ) ) : '';
            $i18n = array();
            $posted = isset( $data['yatoon_staff_title_i18n'] ) && is_array( $data['yatoon_staff_title_i18n'] ) ? $data['yatoon_staff_title_i18n'] : array();
            foreach ( self::translation_locales() as $locale => $label ) {
                $row = isset( $posted[ $locale ] ) && is_array( $posted[ $locale ] ) ? $posted[ $locale ] : array();
                $singular = self::clean_custom( $row['singular'] ?? '' );
                $plural   = self::clean_custom( $row['plural'] ?? '' );
                if ( '' !== $singular ) { $i18n[ $locale ] = array( 'singular' => $singular, 'plural' => $plural ); }
            }
            update_option( self::CUSTOM_OPTION, array(
                'singular' => self::clean_custom( $data['yatoon_staff_title_singular'] ?? '' ),
                'plural'   => self::clean_custom( $data['yatoon_staff_title_plural'] ?? '' ),
                'article'  => in_array( $raw_article, array( 'a', 'an' ), true ) ? $raw_article : 'a',
                'i18n'     => $i18n,
            ), false );
        }
    }

    /** Installed customer languages other than English, for the per-language Custom title fields. */
    public static function translation_locales() {
        if ( ! class_exists( 'YATOON_Customer_Language' ) ) { return array(); }
        $locales = YATOON_Customer_Language::installed_languages();
        unset( $locales['en_US'] );
        return $locales;
    }

    /**
     * The staff title in the admin's own language.
     *
     * config() follows the customer's booking language; back-office screens
     * follow the signed-in user's language instead.
     *
     * @param bool $mid_sentence Lower-case it for use inside a sentence.
     */
    public static function admin_title( $mid_sentence = false ) {
        $config = self::config();
        if ( 'custom' === $config['key'] ) {
            $title = (string) $config['singular'];
        } else {
            $choices = self::choices();
            $title   = (string) ( $choices[ $config['key'] ] ?? $config['singular'] );
        }
        if ( $mid_sentence ) {
            $title = function_exists( 'mb_strtolower' ) ? mb_strtolower( $title, 'UTF-8' ) : strtolower( $title );
        } elseif ( function_exists( 'mb_strtoupper' ) && '' !== $title ) {
            $title = mb_strtoupper( mb_substr( $title, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $title, 1, null, 'UTF-8' );
        }
        return $title;
    }

    public static function title_case( $value = null ) {
        $value = null === $value ? self::config()['singular'] : (string) $value;
        return function_exists( 'mb_convert_case' ) ? mb_convert_case( $value, MB_CASE_TITLE, 'UTF-8' ) : ucwords( $value );
    }

    private static function clean_custom( $value ) {
        if ( ! is_scalar( $value ) ) { return ''; }
        return trim( sanitize_text_field( wp_unslash( (string) $value ) ) );
    }

    private static function sentence_case( $value ) {
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
    }
}
