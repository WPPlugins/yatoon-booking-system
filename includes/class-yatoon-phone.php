<?php
/** Phone format checks shared by public booking requests. */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Phone {
    /**
     * Must a customer prove their phone with a text-message code?
     *
     * 4.9.0: one rule for every caller. Only Local mode checks phones itself;
     * Square and Vagaro own the customer record, so the plugin neither asks for
     * a code nor shows the setting there. A stale "SMS OTP" value saved while on
     * Local mode is ignored on those platforms, and it is ignored when Twilio is
     * not configured (and always in the Free build, which has no Twilio class)
     * rather than leaving every booking unable to complete.
     */
    public static function sms_otp_required() {
        if ( 'local' !== sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) ) ) {
            return false;
        }
        if ( '1' !== (string) get_option( 'yatoon_verify_sms_otp', '0' ) ) {
            return false;
        }
        return class_exists( 'YATOON_Twilio' ) && method_exists( 'YATOON_Twilio', 'is_enabled' ) && YATOON_Twilio::is_enabled();
    }

    /**
     * Basic email shape, same loose rule as the booking form: one @, a dotted
     * domain and a TLD of 2+ letters. Returns a translated error or ''.
     */
    public static function email_error( $raw ) {
        $raw = trim( (string) $raw );
        if ( '' === $raw ) {
            return __( 'Please enter your email address.', 'yatoon-booking-system' );
        }
        if ( ! is_email( $raw ) || ! preg_match( '/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/D', $raw ) ) {
            return __( 'Please enter a valid email address.', 'yatoon-booking-system' );
        }
        $suggestion = self::email_typo_suggestion( $raw );
        if ( '' !== $suggestion ) {
            /* translators: %s: corrected email address. */
            return sprintf( __( 'This email looks misspelled. Did you mean %s?', 'yatoon-booking-system' ), $suggestion );
        }
        return '';
    }

    /**
     * Corrected address when the domain is a well-known typo (gmail.con, gmial.com ...), else ''.
     * Keep in step with ysEmailTypoSuggestion() in assets/js/frontend.js.
     */
    public static function email_typo_suggestion( $raw ) {
        $raw = trim( (string) $raw );
        $at  = strrpos( $raw, '@' );
        if ( false === $at ) {
            return '';
        }
        $local  = substr( $raw, 0, $at );
        $domain = strtolower( substr( $raw, $at + 1 ) );
        $tld_typos = array(
            'con' => 'com',
            'cmo' => 'com',
            'ocm' => 'com',
            'comm' => 'com',
            'vom' => 'com',
            'xom' => 'com',
            'cim' => 'com',
            'coom' => 'com',
            'cpm' => 'com',
            'ney' => 'net',
            'nte' => 'net',
            'ogr' => 'org',
            'rog' => 'org',
        );
        $domain_typos = array(
            'gmial.com' => 'gmail.com',
            'gmai.com' => 'gmail.com',
            'gmal.com' => 'gmail.com',
            'gamil.com' => 'gmail.com',
            'gnail.com' => 'gmail.com',
            'gmaill.com' => 'gmail.com',
            'gmail.co' => 'gmail.com',
            'gmail.cm' => 'gmail.com',
            'gmail.om' => 'gmail.com',
            'gmil.com' => 'gmail.com',
            'gmali.com' => 'gmail.com',
            'gmeil.com' => 'gmail.com',
            'hotmial.com' => 'hotmail.com',
            'hotmal.com' => 'hotmail.com',
            'hotmai.com' => 'hotmail.com',
            'hotmil.com' => 'hotmail.com',
            'hotnail.com' => 'hotmail.com',
            'hotmail.co' => 'hotmail.com',
            'hotmaill.com' => 'hotmail.com',
            'yaho.com' => 'yahoo.com',
            'yahooo.com' => 'yahoo.com',
            'yahho.com' => 'yahoo.com',
            'yahou.com' => 'yahoo.com',
            'yhoo.com' => 'yahoo.com',
            'yahoo.co' => 'yahoo.com',
            'yaoo.com' => 'yahoo.com',
            'outlok.com' => 'outlook.com',
            'outlool.com' => 'outlook.com',
            'outloook.com' => 'outlook.com',
            'outlook.co' => 'outlook.com',
            'outllok.com' => 'outlook.com',
            'iclod.com' => 'icloud.com',
            'icoud.com' => 'icloud.com',
            'icolud.com' => 'icloud.com',
            'icloud.co' => 'icloud.com',
            'iclould.com' => 'icloud.com',
        );
        if ( isset( $domain_typos[ $domain ] ) ) {
            return $local . '@' . $domain_typos[ $domain ];
        }
        $dot = strrpos( $domain, '.' );
        if ( false !== $dot && isset( $tld_typos[ substr( $domain, $dot + 1 ) ] ) ) {
            return $local . '@' . substr( $domain, 0, $dot + 1 ) . $tld_typos[ substr( $domain, $dot + 1 ) ];
        }
        return '';
    }

    /* ------------------------------------------------------------------
     * Verified browser. After a customer enters a correct code, THIS browser
     * is remembered (signed cookie, only when the customer ticks the box and the admin allows it) for that phone/email, so the same
     * person is not asked again. The fact that a number was verified once is
     * never stored on the server as "verified for everyone": that would let
     * anyone type a known number and skip the code (the 4.4.3 hole).
     * ---------------------------------------------------------------- */

    const DEVICE_COOKIE = 'yatoon_verified_contacts';

    /** Admin switch (Settings > Booking Verification). On by default; off ignores any cookie already issued. */
    public static function device_remember_enabled() {
        return '1' === (string) get_option( 'yatoon_otp_remember_device', '1' ) && self::device_days() > 0;
    }

    public static function device_days() {
        $days = (int) get_option( 'yatoon_otp_device_days', 90 );
        $days = max( 1, min( 365, $days ) );
        return max( 0, (int) apply_filters( 'yatoon_otp_device_days', $days ) );
    }

    /** EU/EEA, UK and Switzerland (ISO 3166-1 alpha-2, lowercase). */
    const COOKIE_OPTIN_COUNTRIES = array( 'at', 'be', 'bg', 'hr', 'cy', 'cz', 'dk', 'ee', 'fi', 'fr', 'de', 'gr', 'hu', 'ie', 'it', 'lv', 'lt', 'lu', 'mt', 'nl', 'pl', 'pt', 'ro', 'sk', 'si', 'es', 'se', 'is', 'li', 'no', 'gb', 'uk', 'ch' );

    /**
     * Visitor's country when the host or CDN already says so (Cloudflare and similar send a header).
     * No lookup service is called and nothing about the visitor leaves the server.
     */
    public static function visitor_country() {
        foreach ( array( 'HTTP_CF_IPCOUNTRY', 'HTTP_X_COUNTRY_CODE', 'HTTP_CLOUDFRONT_VIEWER_COUNTRY', 'HTTP_X_VERCEL_IP_COUNTRY' ) as $key ) {
            if ( ! empty( $_SERVER[ $key ] ) ) {
                $code = strtolower( preg_replace( '/[^A-Za-z]/', '', (string) wp_unslash( $_SERVER[ $key ] ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                if ( 2 === strlen( $code ) ) {
                    return $code;
                }
            }
        }
        return '';
    }

    /**
     * Does the site operate where cookie rules expect opt-in (EU/EEA, UK, Switzerland)?
     * Judged from the WordPress site timezone, then the preset phone country.
     * The customer's own location is not looked at.
     */
    public static function site_expects_cookie_optin() {
        $tz = (string) get_option( 'timezone_string', '' );
        if ( '' !== $tz ) {
            if ( 0 === strpos( $tz, 'Europe/' ) ) {
                return ! in_array( $tz, array( 'Europe/Moscow', 'Europe/Minsk', 'Europe/Kaliningrad', 'Europe/Samara', 'Europe/Volgograd', 'Europe/Kirov', 'Europe/Astrakhan', 'Europe/Saratov', 'Europe/Ulyanovsk', 'Europe/Simferopol', 'Europe/Istanbul', 'Europe/Kiev', 'Europe/Kyiv', 'Europe/Uzhgorod', 'Europe/Zaporozhye', 'Europe/Chisinau', 'Europe/Tirane', 'Europe/Skopje', 'Europe/Sarajevo', 'Europe/Belgrade', 'Europe/Podgorica' ), true );
            }
            if ( in_array( $tz, array( 'Atlantic/Reykjavik', 'Atlantic/Madeira', 'Atlantic/Azores', 'Atlantic/Canary' ), true ) ) {
                return true;
            }
            return false;
        }
        if ( 'us_only' !== (string) get_option( 'yatoon_phone_mode', 'us_only' ) ) {
            $country = strtolower( (string) get_option( 'yatoon_phone_preset_country', 'us' ) );
            return in_array( $country, self::COOKIE_OPTIN_COUNTRIES, true );
        }
        return false;
    }

    /** Is "Remember this browser" pre-ticked? Auto: not in opt-in regions, so the customer must tick it themselves there. */
    public static function device_remember_default_checked() {
        $mode = (string) get_option( 'yatoon_otp_device_default', 'auto' );
        if ( 'on' === $mode ) {
            return true;
        }
        if ( 'off' === $mode ) {
            return false;
        }
        // Auto: unticked when either the site or (if the host says so) the visitor is in an opt-in region.
        // The browser also unticks it for visitors whose device timezone is in Europe (see frontend-checkout.js).
        return ! ( self::site_expects_cookie_optin() || in_array( self::visitor_country(), self::COOKIE_OPTIN_COUNTRIES, true ) );
    }

    private static function device_contact_hash( $channel, $value ) {
        $value = 'sms' === $channel ? YATOON_Request_Guard::normalize_phone_digits( $value ) : strtolower( trim( (string) $value ) );
        if ( '' === $value ) {
            return '';
        }
        return substr( hash_hmac( 'sha256', $channel . '|' . $value, wp_salt( 'auth' ) ), 0, 32 );
    }

    private static function device_read() {
        $raw = isset( $_COOKIE[ self::DEVICE_COOKIE ] ) ? (string) wp_unslash( $_COOKIE[ self::DEVICE_COOKIE ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified by HMAC below.
        $parts = explode( '.', $raw );
        if ( 2 !== count( $parts ) || ! hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) {
            return array();
        }
        $list = json_decode( (string) base64_decode( strtr( $parts[0], '-_', '+/' ), true ), true );
        $now  = time();
        $out  = array();
        foreach ( is_array( $list ) ? $list : array() as $row ) {
            if ( is_array( $row ) && ! empty( $row['h'] ) && (int) ( $row['e'] ?? 0 ) > $now ) {
                $out[] = array( 'h' => (string) $row['h'], 'e' => (int) $row['e'] );
            }
        }
        return $out;
    }

    /** Has this browser already completed a code check for exactly this phone/email? */
    public static function device_has_verified( $channel, $value ) {
        $hash = self::device_contact_hash( $channel, $value );
        if ( '' === $hash || ! self::device_remember_enabled() ) {
            return false;
        }
        foreach ( self::device_read() as $row ) {
            if ( hash_equals( $row['h'], $hash ) ) {
                return true;
            }
        }
        return false;
    }

    /** Remember this browser for a contact that just passed a code check. */
    public static function remember_verified_device( $channel, $value ) {
        $days = self::device_days();
        $hash = self::device_contact_hash( $channel, $value );
        if ( ! self::device_remember_enabled() || '' === $hash || headers_sent() ) {
            return;
        }
        $expires = time() + $days * DAY_IN_SECONDS;
        $rows    = array_filter( self::device_read(), static function ( $row ) use ( $hash ) { return ! hash_equals( $row['h'], $hash ); } );
        $rows[]  = array( 'h' => $hash, 'e' => $expires );
        $rows    = array_slice( array_values( $rows ), -6 );
        $body    = rtrim( strtr( base64_encode( wp_json_encode( $rows ) ), '+/', '-_' ), '=' );
        $value   = $body . '.' . hash_hmac( 'sha256', $body, wp_salt( 'auth' ) );
        setcookie( self::DEVICE_COOKIE, $value, array( 'expires' => $expires, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' ) );
        $_COOKIE[ self::DEVICE_COOKIE ] = $value;
    }

    /** Code channel a booking must be verified through: 'sms', 'email' or '' (none). */
    public static function booking_otp_channel() {
        if ( self::sms_otp_required() ) {
            return 'sms';
        }
        return '1' === (string) get_option( 'yatoon_verify_email_otp', '0' ) ? 'email' : '';
    }

    /** Strict key for customer matching; never compare only a local suffix. */
    public static function match_key( $raw, $country_code = '1' ) {
        $raw = trim( (string) $raw );
        $country_code = (string) $country_code;
        if ( ! preg_match( '/^[1-9][0-9]{0,2}$/D', $country_code ) || ! preg_match( '/^\+?[0-9 ().-]+$/D', $raw ) ) {
            return '';
        }
        $digits = preg_replace( '/\D/', '', $raw );
        if ( '+' !== substr( $raw, 0, 1 ) ) {
            if ( '1' === $country_code && 11 === strlen( $digits ) && '1' === $digits[0] ) {
                /* Already country-prefixed. */
            } elseif ( '1' === $country_code && 10 !== strlen( $digits ) ) {
                return '';
            } else {
                $digits = $country_code . $digits;
            }
        }
        return preg_match( '/^[1-9][0-9]{7,14}$/D', $digits ) ? '+' . $digits : '';
    }

    /* ------------------------------------------------------------------
     * Business country. Phone format, dial code and the first-run defaults for
     * currency, Square seller country and loyalty dial code follow the
     * store's country - never the language a page is displayed in.
     * ---------------------------------------------------------------- */

    /** While true, the option filters return stored values untouched (used to read what was really saved). */
    private static $bypass = false;

    /**
     * Countries: ISO code => array( name, dial code, national numbers start with a trunk 0, shortest, longest, currency ).
     * Lengths count the national number without its trunk 0.
     */
    public static function countries() {
        return array(
            'us' => array( 'United States', '1', false, 10, 10, 'USD' ),
            'ca' => array( 'Canada', '1', false, 10, 10, 'CAD' ),
            'gb' => array( 'United Kingdom', '44', true, 9, 10, 'GBP' ),
            'ie' => array( 'Ireland', '353', true, 7, 9, 'EUR' ),
            'au' => array( 'Australia', '61', true, 9, 9, 'AUD' ),
            'nz' => array( 'New Zealand', '64', true, 8, 10, 'NZD' ),
            'de' => array( 'Germany', '49', true, 6, 13, 'EUR' ),
            'fr' => array( 'France', '33', true, 9, 9, 'EUR' ),
            'it' => array( 'Italy', '39', false, 6, 11, 'EUR' ),
            'es' => array( 'Spain', '34', false, 9, 9, 'EUR' ),
            'pt' => array( 'Portugal', '351', false, 9, 9, 'EUR' ),
            'nl' => array( 'Netherlands', '31', true, 9, 9, 'EUR' ),
            'be' => array( 'Belgium', '32', true, 8, 9, 'EUR' ),
            'lu' => array( 'Luxembourg', '352', false, 6, 11, 'EUR' ),
            'at' => array( 'Austria', '43', true, 7, 13, 'EUR' ),
            'ch' => array( 'Switzerland', '41', true, 9, 9, 'CHF' ),
            'se' => array( 'Sweden', '46', true, 7, 10, 'SEK' ),
            'no' => array( 'Norway', '47', false, 8, 8, 'NOK' ),
            'dk' => array( 'Denmark', '45', false, 8, 8, 'DKK' ),
            'fi' => array( 'Finland', '358', true, 5, 11, 'EUR' ),
            'pl' => array( 'Poland', '48', false, 9, 9, 'PLN' ),
            'cz' => array( 'Czechia', '420', false, 9, 9, 'CZK' ),
            'hu' => array( 'Hungary', '36', false, 8, 9, 'HUF' ),
            'gr' => array( 'Greece', '30', false, 10, 10, 'EUR' ),
            'tr' => array( 'Turkey', '90', true, 10, 10, 'TRY' ),
            'il' => array( 'Israel', '972', true, 8, 9, 'ILS' ),
            'ae' => array( 'United Arab Emirates', '971', true, 8, 9, 'AED' ),
            'sa' => array( 'Saudi Arabia', '966', true, 8, 9, 'SAR' ),
            'za' => array( 'South Africa', '27', true, 9, 9, 'ZAR' ),
            'in' => array( 'India', '91', true, 10, 10, 'INR' ),
            'cn' => array( 'China', '86', false, 10, 11, 'CNY' ),
            'hk' => array( 'Hong Kong', '852', false, 8, 8, 'HKD' ),
            'tw' => array( 'Taiwan', '886', true, 8, 9, 'TWD' ),
            'jp' => array( 'Japan', '81', true, 9, 10, 'JPY' ),
            'kr' => array( 'South Korea', '82', true, 8, 10, 'KRW' ),
            'sg' => array( 'Singapore', '65', false, 8, 8, 'SGD' ),
            'my' => array( 'Malaysia', '60', true, 8, 10, 'MYR' ),
            'th' => array( 'Thailand', '66', true, 8, 9, 'THB' ),
            'vn' => array( 'Vietnam', '84', true, 9, 10, 'VND' ),
            'ph' => array( 'Philippines', '63', true, 10, 10, 'PHP' ),
            'id' => array( 'Indonesia', '62', true, 8, 12, 'IDR' ),
            'mx' => array( 'Mexico', '52', false, 10, 10, 'MXN' ),
            'br' => array( 'Brazil', '55', true, 10, 11, 'BRL' ),
            'ar' => array( 'Argentina', '54', true, 10, 11, 'ARS' ),
            'cl' => array( 'Chile', '56', false, 9, 9, 'CLP' ),
            'co' => array( 'Colombia', '57', false, 10, 10, 'COP' ),
        );
    }

    /** Two-letter lowercase country of the business: the saved setting, else detected from the site, else US. */
    public static function country() {
        static $cache = null;
        $saved = strtolower( (string) self::raw_option( 'yatoon_business_country', '' ) );
        if ( preg_match( '/^[a-z]{2}$/D', $saved ) && isset( self::countries()[ $saved ] ) ) {
            return $saved;
        }
        if ( null !== $cache ) {
            return $cache;
        }
        $found = '';
        $woo   = (string) get_option( 'woocommerce_default_country', '' );
        if ( '' !== $woo ) {
            $found = strtolower( substr( $woo, 0, 2 ) );
        }
        $tz = (string) get_option( 'timezone_string', '' );
        if ( '' === $found && '' !== $tz ) {
            try {
                $loc   = ( new DateTimeZone( $tz ) )->getLocation();
                $found = is_array( $loc ) && ! empty( $loc['country_code'] ) && '??' !== $loc['country_code'] ? strtolower( (string) $loc['country_code'] ) : '';
            } catch ( Exception $e ) {
                $found = '';
            }
        }
        if ( '' === $found || ! isset( self::countries()[ $found ] ) ) {
            // Last hint: an English regional locale (en_GB, en_AU ...). Other locales say which language the
            // site is written in, not where the business is, so they are ignored.
            $locale = function_exists( 'get_locale' ) ? (string) get_locale() : '';
            $found  = preg_match( '/^en_([A-Z]{2})/', $locale, $m ) ? strtolower( $m[1] ) : '';
        }
        $found = 'uk' === $found ? 'gb' : $found;
        $cache = isset( self::countries()[ $found ] ) ? $found : 'us';
        return $cache;
    }

    /** Saved value of one of this class's options, ignoring the country-based fallbacks. */
    private static function raw_option( $name, $default = '' ) {
        self::$bypass = true;
        $value        = get_option( $name, $default );
        self::$bypass = false;
        return $value;
    }

    /** What the Phone Mode setting says before 'auto' is resolved: auto, us_only, intl_picker or intl_preset. */
    public static function saved_mode() {
        $mode = (string) self::raw_option( 'yatoon_phone_mode', 'auto' );
        return in_array( $mode, array( 'us_only', 'intl_picker', 'intl_preset' ), true ) ? $mode : 'auto';
    }

    /** Country whose dial code the phone field pre-fills and whose national numbers are accepted. */
    public static function phone_country() {
        $saved = strtolower( (string) self::raw_option( 'yatoon_phone_preset_country', '' ) );
        if ( 'auto' !== self::saved_mode() && 'us_only' !== self::saved_mode() && isset( self::countries()[ $saved ] ) ) {
            return $saved;
        }
        return self::country();
    }

    /** Dial code (digits only) of the phone country. */
    public static function dial_code( $country = '' ) {
        $country = '' === $country ? self::phone_country() : strtolower( (string) $country );
        $all     = self::countries();
        return isset( $all[ $country ] ) ? $all[ $country ][1] : '1';
    }

    /** Phone-field facts for the booking page script. */
    public static function phone_profile() {
        $all = self::countries();
        $c   = self::phone_country();
        $row = $all[ $c ] ?? $all['us'];
        return array( 'country' => $c, 'dial' => $row[1], 'trunk' => (bool) $row[2], 'min' => (int) $row[3], 'max' => (int) $row[4] );
    }

    public static function filter_mode( $value ) {
        if ( self::$bypass || in_array( $value, array( 'us_only', 'intl_picker', 'intl_preset' ), true ) ) {
            return $value;
        }
        return 'us' === self::country() ? 'us_only' : 'intl_preset';
    }

    /** Used when the option was never saved: always resolved from the business country. */
    public static function default_mode( $default = '' ) {
        if ( self::$bypass ) {
            return $default;
        }
        return 'us' === self::country() ? 'us_only' : 'intl_preset';
    }

    public static function filter_preset_country( $value ) {
        if ( self::$bypass ) {
            return $value;
        }
        return self::phone_country();
    }

    // The default_option_* filters receive the fallback the caller passed to get_option() as $default.
    public static function filter_square_country( $default ) {
        return 'US' === $default ? strtoupper( self::country() ) : $default;
    }

    public static function filter_loyalty_dial( $default ) {
        return '1' === (string) $default ? self::dial_code( self::country() ) : $default;
    }

    public static function filter_currency( $default ) {
        if ( 'USD' !== $default ) {
            return $default; // The caller chose its own fallback (for example the WooCommerce currency).
        }
        $row = self::countries()[ self::country() ] ?? null;
        return $row ? $row[5] : $default;
    }

    public static function register_country_defaults() {
        add_filter( 'default_option_yatoon_phone_mode', array( __CLASS__, 'default_mode' ) );
        add_filter( 'option_yatoon_phone_mode', array( __CLASS__, 'filter_mode' ) );
        add_filter( 'default_option_yatoon_phone_preset_country', array( __CLASS__, 'filter_preset_country' ) );
        add_filter( 'option_yatoon_phone_preset_country', array( __CLASS__, 'filter_preset_country' ) );
        add_filter( 'default_option_yatoon_square_country_code', array( __CLASS__, 'filter_square_country' ) );
        add_filter( 'default_option_yatoon_loyalty_phone_country', array( __CLASS__, 'filter_loyalty_dial' ) );
        add_filter( 'default_option_yatoon_currency', array( __CLASS__, 'filter_currency' ) );
    }

    /**
     * Full international number (+ and digits) for what a customer typed.
     * Numbers already starting with + or 00 are kept; others are read as numbers of the phone country:
     * a trunk 0 is dropped and the dial code added.
     */
    private static function international( $raw ) {
        $raw    = trim( (string) $raw );
        if ( 0 === strpos( $raw, '+' ) ) {
            $raw = preg_replace( '/\(\s*0\s*\)/', '', $raw ); // "+44 (0) 20 ..." - the (0) is not dialled from abroad.
        }
        $digits = preg_replace( '/\D/', '', $raw );
        if ( '' === $digits ) {
            return '';
        }
        $c   = self::phone_country();
        $row = self::countries()[ $c ] ?? self::countries()['us'];
        $dial = $row[1];
        if ( 0 === strpos( $raw, '+' ) || 0 === strpos( $digits, '00' ) ) {
            $digits = 0 === strpos( $raw, '+' ) ? $digits : substr( $digits, 2 );
            // "+44 (0) 20 ..." keeps a trunk 0 that must not be dialled from abroad.
            if ( $row[2] && 0 === strpos( $digits, $dial . '0' ) ) {
                $digits = $dial . substr( $digits, strlen( $dial ) + 1 );
            }
            return '+' . $digits;
        }
        if ( $row[2] && '0' === $digits[0] ) {
            return '+' . $dial . substr( $digits, 1 );
        }
        $rest = strlen( $digits ) - strlen( $dial );
        if ( 0 === strpos( $digits, $dial ) && $rest >= $row[3] && $rest <= $row[4] && '0' !== $digits[0] ) {
            return '+' . $digits; // Typed with the country code but without the plus.
        }
        return '+' . $dial . $digits;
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
            if ( ! preg_match( '/^\+[1-9][0-9]{5,14}$/D', $number ) ) {
                return __( 'Include the country code, starting with +, and 6 to 15 digits.', 'yatoon-booking-system' );
            }
            // A number from the business's own country must have a plausible national length.
            $profile = self::phone_profile();
            if ( 0 === strpos( $number, '+' . $profile['dial'] ) ) {
                $national = strlen( $number ) - 1 - strlen( $profile['dial'] );
                if ( $national < $profile['min'] || $national > $profile['max'] ) {
                    return __( 'Please enter a valid phone number.', 'yatoon-booking-system' );
                }
                if ( '1' === $profile['dial'] && ! preg_match( '/^\+1[2-9][0-9]{2}[2-9][0-9]{6}$/D', $number ) ) {
                    return __( 'Please enter a valid phone number.', 'yatoon-booking-system' );
                }
            }
            return '';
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
        if ( 'us_only' === $mode ) {
            $digits = preg_replace( '/\D/', '', $raw );
            return 11 === strlen( $digits ) && '1' === $digits[0] ? substr( $digits, 1 ) : $digits;
        }
        return self::international( $raw );
    }

    public static function to_e164( $raw, $mode ) {
        $number = self::normalize( $raw, $mode );
        if ( '' === $number ) {
            return '';
        }
        return 'us_only' === $mode ? '+1' . $number : $number;
    }

    /** Compare complete country codes; do not conflate matching local suffixes. */
    public static function is_blocked( $raw, $blocked, $mode ) {
        $number = self::normalize( $raw, $mode );
        if ( '' === $number ) {
            return false;
        }
        foreach ( $blocked as $candidate ) {
            if ( ltrim( $number, '+' ) === ltrim( self::normalize( $candidate, $mode ), '+' ) ) {
                return true;
            }
        }
        return false;
    }
}

YATOON_Phone::register_country_defaults();
