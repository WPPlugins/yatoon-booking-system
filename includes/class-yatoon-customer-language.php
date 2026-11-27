<?php
/** Visitor language for Yatoon's customer UI, independent of the site/admin locale. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class YATOON_Customer_Language {
    const PARAM = 'yatoon_booking_language';
    const COOKIE = 'yatoon_booking_language';
    private static $catalogs = array();
    private static $staff_locale = null;
    public static function set_staff_locale( $locale ) { self::$staff_locale = $locale; }

    public static function boot() {
        add_action( 'init', array( __CLASS__, 'remember' ), 1 );
        add_action( 'template_redirect', array( __CLASS__, 'prevent_cached_language_leaks' ), 0 );
        add_filter( 'gettext_yatoon-booking-system', array( __CLASS__, 'text' ), 10, 3 );
        add_filter( 'gettext_with_context_yatoon-booking-system', array( __CLASS__, 'context' ), 10, 4 );
        add_filter( 'ngettext_yatoon-booking-system', array( __CLASS__, 'plural' ), 10, 5 );
        add_filter( 'ngettext_with_context_yatoon-booking-system', array( __CLASS__, 'plural_context' ), 10, 6 );
        add_filter( 'pre_load_script_translations', array( __CLASS__, 'script_translations' ), 10, 4 );
        // Visitors who picked a language must not be served the shared default-language cache copy.
        add_filter( 'litespeed_vary_cookies', array( __CLASS__, 'cache_vary_cookie' ) );
        add_filter( 'rocket_cache_reject_cookies', array( __CLASS__, 'cache_vary_cookie' ) );
        add_action( 'wp_footer', array( __CLASS__, 'keep_yatoon_pages_dynamic' ), 1 );
    }

    /**
     * A page that loads Yatoon front-end assets renders language-specific text and nonces, so it
     * must not enter a shared page cache. Pages without Yatoon assets stay cacheable.
     */
    public static function keep_yatoon_pages_dynamic() {
        if ( is_admin() || ! function_exists( 'wp_scripts' ) ) { return; }
        // Identify this plugin's assets by where they are served from, so sibling Yatoon products
        // (Social Feed, Menu) that share the "yatoon-" handle prefix do not disable caching.
        $uses_yatoon = false;
        // The site-wide chat widget prints nothing about the visitor and renews
        // its own tokens (4.13.2), so a page that only carries the widget stays
        // cacheable. Booking and customer pages are kept private separately.
        $cache_safe = (array) apply_filters( 'yatoon_cache_safe_asset_handles', array( 'yatoon-concierge' ) );
        $dependencies = array( wp_scripts() );
        if ( function_exists( 'wp_styles' ) ) { $dependencies[] = wp_styles(); }
        foreach ( $dependencies as $registry ) {
            foreach ( (array) $registry->queue as $handle ) {
                if ( ! is_string( $handle ) || in_array( $handle, $cache_safe, true ) ) { continue; }
                $src = isset( $registry->registered[ $handle ]->src ) ? (string) $registry->registered[ $handle ]->src : '';
                if ( '' !== $src ? ( false !== strpos( $src, '/yatoon-booking-system/' ) || false !== strpos( $src, '/uploads/yatoon-assets/' ) ) : 0 === strpos( $handle, 'sbs-' ) ) { $uses_yatoon = true; break 2; }
            }
        }
        if ( ! $uses_yatoon ) { return; }
        if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented interoperability hook.
        do_action( 'litespeed_control_set_nocache', 'Yatoon front-end page' );
        if ( ! headers_sent() ) {
            nocache_headers();
            header( 'X-LiteSpeed-Cache-Control: no-cache', true );
        }
    }

    /** @param mixed $cookies Cache plugin cookie list. */
    public static function cache_vary_cookie( $cookies ) {
        $cookies = is_array( $cookies ) ? $cookies : array();
        if ( ! in_array( self::COOKIE, $cookies, true ) ) { $cookies[] = self::COOKIE; }
        return $cookies;
    }

    /** The locale WordPress itself renders this request in. */
    private static function site_locale() {
        $locale = function_exists( 'determine_locale' ) ? (string) determine_locale() : (string) get_locale();
        // Regional and formal variants share one bundled catalog.
        $aliases = array( 'de_DE_formal' => 'de_DE', 'de_AT' => 'de_DE', 'de_CH' => 'de_DE', 'de_CH_informal' => 'de_DE', 'fr_BE' => 'fr_FR', 'fr_CH' => 'fr_FR' );
        return $aliases[ $locale ] ?? $locale;
    }

    /** True once the merchant has saved the customer language list. */
    private static function merchant_configured() {
        return is_array( get_option( 'yatoon_booking_visible_languages', null ) );
    }

    /** Language the visitor picked on a public page (URL or cookie); '' when none. */
    public static function explicit_choice() {
        if ( is_admin() || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) { return ''; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public display preference, allowlisted below.
        $value = $_GET[ self::PARAM ] ?? $_COOKIE[ self::COOKIE ] ?? '';
        $value = is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
        return isset( self::languages()[ $value ] ) ? $value : '';
    }

    /**
     * Locale Yatoon translates into itself; '' leaves WordPress's own translation in place.
     * On an unconfigured site whose locale has no bundled catalog (for example fr_FR),
     * the implicit English default must not override the site's translation.
     */
    private static function override_locale() {
        $locale = self::language();
        if ( 'en_US' === $locale && null === self::$staff_locale && ! self::merchant_configured() ) {
            $site = self::site_locale();
            if ( 'en_US' !== $site && ! isset( self::installed_languages()[ $site ] ) ) { return ''; }
        }
        return $locale;
    }

    public static function installed_languages() {
        static $cached = null;
        if ( null !== $cached ) { return $cached; }
        $available = array( 'en_US' => 'English (US)' );
        foreach ( array( 'zh_CN' => '简体中文', 'zh_TW' => '繁體中文（台灣）', 'zh_HK' => '繁體中文（香港）', 'zh_SG' => '简体中文（新加坡）', 'es_ES' => 'Español (España)', 'es_MX' => 'Español (México)', 'vi' => 'Tiếng Việt', 'de_DE' => 'Deutsch', 'fr_FR' => 'Français (France)', 'fr_CA' => 'Français (Canada)' ) as $locale => $label ) {
            if ( is_readable( YATOON_PLUGIN_DIR . 'languages/yatoon-booking-system-' . $locale . '.mo' ) ) {
                $available[ $locale ] = $label;
            }
        }
        return $cached = $available;
    }

    /** Keep the default picker useful without listing duplicate regional catalogs. */
    public static function default_visible_languages() {
        return array_values( array_intersect( array( 'en_US', 'zh_CN', 'zh_TW', 'es_MX', 'vi' ), array_keys( self::installed_languages() ) ) );
    }

    /** Languages enabled by the merchant for the customer-facing selector. */
    public static function languages() {
        $installed = self::installed_languages();
        $visible = get_option( 'yatoon_booking_visible_languages', null );
        if ( ! is_array( $visible ) ) {
            // Until the merchant chooses, the site's own language (when bundled) is the default.
            $visible = self::default_visible_languages();
            $site = self::site_locale();
            if ( isset( $installed[ $site ] ) ) { array_unshift( $visible, $site ); }
        }
        $ordered = array();
        foreach ( $visible as $locale ) {
            if ( ! is_string( $locale ) ) { continue; }
            $locale = sanitize_text_field( $locale );
            if ( isset( $installed[ $locale ] ) && ! isset( $ordered[ $locale ] ) ) {
                $ordered[ $locale ] = $installed[ $locale ];
            }
        }
        return $ordered;
    }

    /** Accept only locale keys that have a packaged translation catalog. */
    public static function sanitize_visible_languages( $value ) {
        if ( ! is_array( $value ) ) { return self::default_visible_languages(); }
        $value = array_filter( $value, 'is_string' );
        $selected = array_values( array_intersect( array_map( 'sanitize_text_field', $value ), array_keys( self::installed_languages() ) ) );
        return $selected ? $selected : self::default_visible_languages();
    }

    /** Full native name shown in the language list. */
    public static function selector_label( $locale ) {
        $labels = array(
            'en_US' => 'English',
            'zh_CN' => '简体中文',
            'zh_TW' => '繁體中文',
            'zh_HK' => '繁體中文（香港）',
            'zh_SG' => '简体中文（新加坡）',
            'es_ES' => 'Español (España)',
            'es_MX' => 'Español',
            'vi'    => 'Tiếng Việt',
            'de_DE' => 'Deutsch',
            'fr_FR' => 'Français',
            'fr_CA' => 'Français (Canada)',
        );
        return $labels[ $locale ] ?? ( self::installed_languages()[ $locale ] ?? (string) $locale );
    }

    /** Short code for the closed selector; the open list shows full names. */
    public static function selector_short_label( $locale ) {
        $labels = array(
            'en_US' => 'EN', 'zh_CN' => '简', 'zh_SG' => '简', 'zh_TW' => '繁', 'zh_HK' => '繁',
            'es_ES' => 'ES', 'es_MX' => 'ES', 'vi' => 'VI', 'de_DE' => 'DE', 'fr_FR' => 'FR', 'fr_CA' => 'FR',
        );
        return $labels[ $locale ] ?? self::selector_label( $locale );
    }

    /** Clock format for appointment-time labels: 24-hour for German and French visitors. */
    public static function slot_time_format() {
        return in_array( substr( (string) self::language(), 0, 2 ), array( 'de', 'fr' ), true ) ? 'H:i' : 'g:i A';
    }

    /** Only public pages and explicitly marked customer AJAX may use the preference. */
    public static function language() {
        if ( null !== self::$staff_locale ) { return self::$staff_locale; }
        if ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) { return ''; }
        $ajax = function_exists( 'wp_doing_ajax' ) && wp_doing_ajax();
        if ( $ajax ) {
            $action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
            $value = 0 === strpos( $action, 'yatoon_' ) ? ( $_POST[ self::PARAM ] ?? $_GET[ self::PARAM ] ?? '' ) : '';
        } elseif ( is_admin() ) {
            return '';
        } else {
            $value = $_GET[ self::PARAM ] ?? $_COOKIE[ self::COOKIE ] ?? '';
        }
        $value = is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
        $languages = self::languages();
        return isset( $languages[ $value ] ) ? $value : ( $ajax ? '' : (string) key( $languages ) );
    }

    public static function remember() {
        $locale = self::language();
        if ( ! $locale || ! isset( $_GET[ self::PARAM ] ) || isset( $_GET['yatoon_walkin_preview'] ) || is_admin() || headers_sent() ) { return; }
        setcookie( self::COOKIE, $locale, array(
            'expires' => time() + YEAR_IN_SECONDS, 'path' => '/',
            'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax',
        ) );
    }

    /** A translated response must not enter a shared page cache under the visitor's URL. */
    public static function prevent_cached_language_leaks() {
        // Only a visitor's non-default choice differs from the shared page. Booking pages are
        // already private (YATOON_Frontend::mark_customer_page_dynamic); other pages stay cacheable.
        $choice = self::explicit_choice();
        if ( '' === $choice || $choice === (string) key( self::languages() ) ) { return; }
        if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
        if ( function_exists( 'nocache_headers' ) ) { nocache_headers(); }
        do_action( 'litespeed_control_set_nocache' );
        do_action( 'wp_rocket_set_nocache' );
    }

    private static function catalog( $locale ) {
        if ( ! array_key_exists( $locale, self::$catalogs ) ) {
            self::$catalogs[ $locale ] = null;
            if ( 'en_US' !== $locale ) {
                if ( ! class_exists( 'MO' ) ) { require_once ABSPATH . WPINC . '/pomo/mo.php'; }
                $mo = new MO();
                if ( $mo->import_from_file( YATOON_PLUGIN_DIR . 'languages/yatoon-booking-system-' . $locale . '.mo' ) ) {
                    self::$catalogs[ $locale ] = $mo;
                }
            }
        }
        return self::$catalogs[ $locale ];
    }

    /** Translate customer-facing PHP labels from the same catalog used by booking scripts. */
    public static function customer_text( $text ) {
        $text = (string) $text;
        $locale = self::override_locale();
        if ( ! $locale ) {
            // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText, WordPress.WP.I18n.LowLevelTranslationFunction -- Built-in English labels passed through the site's own catalog.
            return '' !== self::language() ? translate( $text, 'yatoon-booking-system' ) : $text;
        }
        static $messages = array();
        if ( ! array_key_exists( $locale, $messages ) ) {
            $path = YATOON_PLUGIN_DIR . 'languages/yatoon-booking-ui-' . $locale . '.json';
            $data = is_readable( $path ) ? json_decode( file_get_contents( $path ), true ) : null;
            $messages[ $locale ] = is_array( $data['locale_data']['messages'] ?? null ) ? $data['locale_data']['messages'] : array();
        }
        $entry = $messages[ $locale ][ $text ][0] ?? '';
        if ( is_string( $entry ) && '' !== $entry && $entry !== $text ) { return $entry; }
        $mo = self::catalog( $locale );
        return $mo ? $mo->translate( $text ) : $text;
    }

    /** Translate an unchanged built-in label, preserving custom wording. */
    public static function customer_default_label( $label, $default ) {
        return trim( (string) $label ) === $default ? self::customer_text( $default ) : $label;
    }

    /** Translate built-in button labels stored in older English settings. */
    public static function customer_button_label( $label ) {
        $label = (string) $label;
        $normalized = strtolower( trim( preg_replace( '/\\s+/u', ' ', $label ) ) );
        $built_in = array(
            'my appointments'             => 'My Appointments',
            'view my appointments'        => 'View My Appointments',
            'add'                         => 'Add',
            'back'                        => 'Back',
            'continue'                    => 'Continue',
            'save & continue'             => 'Save & Continue',
            'add more services'           => 'Add More Services',
            '+ add more services'         => 'Add More Services',
            'add another appointment'     => 'Add Another Appointment',
            'add service for'             => 'Add service for',
            '+ add service for'           => 'Add service for',
            'add guest together'          => 'Add guest together',
            '+ add guest together'        => 'Add guest together',
            '+ add guest'                 => 'Add guest together',
            'confirm'                     => 'Confirm',
            'confirm booking'             => 'Confirm Booking',
            'confirm all bookings'        => 'Confirm All Bookings',
            'book now'                    => 'Book Now',
        );
        return isset( $built_in[ $normalized ] ) ? self::customer_text( $built_in[ $normalized ] ) : $label;
    }

    public static function text( $translated, $text, $domain ) {
        $locale = self::override_locale();
        if ( ! $locale ) { return $translated; }
        if ( null !== self::$staff_locale ) {
            static $staff_messages = array();
            if ( ! isset( $staff_messages[ $locale ] ) ) {
                $path = YATOON_PLUGIN_DIR . 'languages/yatoon-staff-ui-' . $locale . '.json';
                $data = is_readable( $path ) ? json_decode( file_get_contents( $path ), true ) : null;
                $staff_messages[ $locale ] = is_array( $data['locale_data']['messages'] ?? null ) ? $data['locale_data']['messages'] : array();
            }
            $entry = $staff_messages[ $locale ][ $text ][0] ?? '';
            if ( is_string( $entry ) && '' !== $entry ) { return $entry; }
        }
        $mo = self::catalog( $locale );
        return $mo ? $mo->translate( $text ) : $text;
    }

    public static function context( $translated, $text, $context, $domain ) {
        $locale = self::override_locale();
        if ( ! $locale ) { return $translated; }
        $mo = self::catalog( $locale );
        return $mo ? $mo->translate( $text, $context ) : $text;
    }

    public static function plural( $translated, $single, $plural, $number, $domain ) {
        return self::plural_context( $translated, $single, $plural, $number, null, $domain );
    }

    public static function plural_context( $translated, $single, $plural, $number, $context, $domain ) {
        $locale = self::override_locale();
        if ( ! $locale ) { return $translated; }
        $mo = self::catalog( $locale );
        return $mo ? $mo->translate_plural( $single, $plural, $number, $context ) : ( 1 == $number ? $single : $plural );
    }

    public static function script_translations( $translations, $file, $handle, $domain ) {
        $locale = 'yatoon-booking-system' === $domain ? self::override_locale() : '';
        if ( ! $locale ) { return $translations; }
        static $json = array();
        if ( ! isset( $json[ $locale ] ) ) {
            $path = YATOON_PLUGIN_DIR . 'languages/yatoon-booking-ui-' . $locale . '.json';
            $json[ $locale ] = is_readable( $path ) ? file_get_contents( $path ) : wp_json_encode( array( 'locale_data' => array( 'messages' => array( '' => array( 'domain' => $domain, 'lang' => 'en_US', 'plural-forms' => 'nplurals=2; plural=(n != 1);' ) ) ) ) );
        }
        return $json[ $locale ];
    }

    /** Static inline flags render consistently without emoji fonts or external requests. */
    /** Ordered language editor shared by booking and staff settings. */
    public static function admin_language_editor( $name, $selected ) {
        $installed = self::installed_languages();
        $selected = array_values( array_intersect( (array) $selected, array_keys( $installed ) ) );
        if ( ! $selected ) { $selected = array( 'en_US' ); }
        ?>
        <div class="yatoon-lang-config" style="max-width:520px;margin:12px 0">
            <p class="description"><?php esc_html_e( 'The first language is the default. Add languages, reorder them, or remove those you do not need.', 'yatoon-booking-system' ); ?></p>
            <input type="hidden" name="<?php echo esc_attr( $name ); ?>[]" value="">
            <ol class="yatoon-lang-selected">
                <?php foreach ( $selected as $code ) : ?><li data-code="<?php echo esc_attr( $code ); ?>"><input type="hidden" name="<?php echo esc_attr( $name ); ?>[]" value="<?php echo esc_attr( $code ); ?>"><span class="yatoon-lang-name"><?php echo esc_html( $installed[$code] ); ?></span><small class="yatoon-lang-default"><?php esc_html_e( 'Default', 'yatoon-booking-system' ); ?></small><span class="yatoon-lang-actions"><button type="button" class="button button-small" data-lang-action="up" aria-label="<?php esc_attr_e( 'Move up', 'yatoon-booking-system' ); ?>">↑</button><button type="button" class="button button-small" data-lang-action="down" aria-label="<?php esc_attr_e( 'Move down', 'yatoon-booking-system' ); ?>">↓</button><button type="button" class="button button-small" data-lang-action="remove"><?php esc_html_e( 'Remove', 'yatoon-booking-system' ); ?></button></span></li><?php endforeach; ?>
            </ol>
            <details class="yatoon-lang-add"><summary><?php esc_html_e( 'Add language', 'yatoon-booking-system' ); ?></summary><div class="yatoon-lang-available"><input type="search" class="yatoon-lang-search" placeholder="<?php esc_attr_e( 'Search languages', 'yatoon-booking-system' ); ?>" aria-label="<?php esc_attr_e( 'Search languages', 'yatoon-booking-system' ); ?>"><?php foreach ( $installed as $code => $label ) : ?><button type="button" class="yatoon-lang-option" data-lang-action="add" data-code="<?php echo esc_attr( $code ); ?>"><?php echo esc_html( $label ); ?></button><?php endforeach; ?><p class="yatoon-lang-empty" hidden><?php esc_html_e( 'No languages available', 'yatoon-booking-system' ); ?></p></div></details>
            <style>.yatoon-lang-selected{list-style:none;margin:10px 0;padding:0;counter-reset:lang}.yatoon-lang-selected li{display:flex;align-items:center;gap:8px;padding:9px 0;border-bottom:1px solid #e2e8f0;counter-increment:lang}.yatoon-lang-selected li:before{content:counter(lang);color:#64748b;min-width:18px}.yatoon-lang-name{flex:1}.yatoon-lang-actions{display:flex;gap:4px}.yatoon-lang-default{display:none;color:#2563eb}.yatoon-lang-selected li:first-child .yatoon-lang-default{display:inline}.yatoon-lang-add>summary{cursor:pointer;font-weight:600;padding:8px 0;color:#2563eb}.yatoon-lang-selected button:disabled{opacity:.35}.yatoon-lang-selected{border:1px solid #e2e8f0;border-radius:10px;padding:0 12px;background:#fff}.yatoon-lang-selected li:last-child{border:0}.yatoon-lang-available{border:1px solid #e2e8f0;border-radius:10px;padding:10px;background:#fff;max-height:280px;overflow:auto}.yatoon-lang-search{width:100%;margin-bottom:8px!important}.yatoon-lang-option{display:block;width:100%;padding:10px;text-align:left;border:0;border-bottom:1px solid #f1f5f9;background:#fff;cursor:pointer}.yatoon-lang-option:hover{background:#eff6ff}.yatoon-lang-option[hidden]{display:none!important}</style>
            <script>(function(root){var list=root.querySelector('ol'),search=root.querySelector('input[type=search]'),template=list.firstElementChild.cloneNode(true),options=Array.from(root.querySelectorAll('.yatoon-lang-option'));function refresh(){var rows=Array.from(list.children),selected=rows.map(function(r){return r.dataset.code}),query=search.value.toLocaleLowerCase(),visible=0;options.forEach(function(o){o.hidden=selected.indexOf(o.dataset.code)!==-1||o.textContent.toLocaleLowerCase().indexOf(query)===-1;if(!o.hidden)visible++});root.querySelector('.yatoon-lang-empty').hidden=visible>0;rows.forEach(function(r,i){r.querySelector('[data-lang-action=up]').disabled=i===0;r.querySelector('[data-lang-action=down]').disabled=i===rows.length-1;r.querySelector('[data-lang-action=remove]').disabled=rows.length===1})}search.addEventListener('input',refresh);root.addEventListener('click',function(e){var b=e.target.closest('[data-lang-action]');if(!b||!root.contains(b))return;var action=b.dataset.langAction,row=b.closest('li');if(action==='add'){if(b.hidden)return;var newRow=template.cloneNode(true);newRow.dataset.code=b.dataset.code;newRow.querySelector('input').value=b.dataset.code;newRow.querySelector('.yatoon-lang-name').textContent=b.textContent;list.appendChild(newRow);root.querySelector('details').open=false;search.value=''}else if(action==='up'&&row.previousElementSibling){list.insertBefore(row,row.previousElementSibling)}else if(action==='down'&&row.nextElementSibling){list.insertBefore(row.nextElementSibling,row)}else if(action==='remove'&&list.children.length>1){row.remove()}refresh()});refresh()})(document.currentScript.parentElement);</script>
        </div>
        <?php
    }

    /** Print the static flag SVG (markup is defined in this class). */
    public static function print_selector_flag( $locale ) {
        echo self::selector_flag( $locale ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG markup defined in this class.
    }

    public static function selector_flag( $locale ) {
        $star = '<path d="m0-5 1.12 3.45h3.63L1.81.59l1.12 3.46L0 1.91l-2.94 2.14 1.13-3.46-2.94-2.14h3.63Z" fill="#ffde00"/>';
        $flags = array(
            'en_US' => '<path fill="#fff" d="M0 0h30v20H0z"/><path stroke="#b22234" stroke-width="1.54" d="M0 .77h30M0 3.85h30M0 6.92h30M0 10h30M0 13.08h30M0 16.15h30M0 19.23h30"/><path fill="#3c3b6e" d="M0 0h14v10.77H0z"/><path stroke="#fff" stroke-width="1" stroke-dasharray="1 2" d="M1.5 2h11M1.5 5h11M1.5 8h11"/>',
            'zh_CN' => '<path fill="#de2910" d="M0 0h30v20H0z"/><g transform="translate(7 6) scale(.65)">' . $star . '</g><g transform="translate(12 2.4) scale(.18)">' . $star . '</g><g transform="translate(14.3 5) scale(.18)">' . $star . '</g><g transform="translate(14.3 8.2) scale(.18)">' . $star . '</g><g transform="translate(12 10.5) scale(.18)">' . $star . '</g>',
            'zh_TW' => '<path fill="#fe0000" d="M0 0h30v20H0z"/><path fill="#000095" d="M0 0h15v10H0z"/><g transform="translate(7.5 5)" fill="#fff"><path d="M0-4 .7-2.5 2-3.46 1.9-1.9 3.46-2 2.5-.7 4 0 2.5.7 3.46 2 1.9 1.9 2 3.46 .7 2.5 0 4-.7 2.5-2 3.46-1.9 1.9-3.46 2-2.5.7-4 0-2.5-.7-3.46-2-1.9-1.9-2-3.46-.7-2.5Z"/><circle r="2" stroke="#000095" stroke-width=".4"/></g>',
            'zh_HK' => '<path fill="#de2910" d="M0 0h30v20H0z"/><g fill="#fff" transform="translate(15 10)"><path d="M0 0C-7-2-3-9 1-7-1-5 3-3 0 0Z"/><path d="M0 0C-7-2-3-9 1-7-1-5 3-3 0 0Z" transform="rotate(72)"/><path d="M0 0C-7-2-3-9 1-7-1-5 3-3 0 0Z" transform="rotate(144)"/><path d="M0 0C-7-2-3-9 1-7-1-5 3-3 0 0Z" transform="rotate(216)"/><path d="M0 0C-7-2-3-9 1-7-1-5 3-3 0 0Z" transform="rotate(288)"/></g>',
            'zh_SG' => '<path fill="#fff" d="M0 0h30v20H0z"/><path fill="#ef3340" d="M0 0h30v10H0z"/><circle cx="7" cy="5" r="3.6" fill="#fff"/><circle cx="8.6" cy="4.5" r="3" fill="#ef3340"/><g fill="#fff"><circle cx="11" cy="2.6" r=".7"/><circle cx="13.3" cy="4.1" r=".7"/><circle cx="12.4" cy="6.7" r=".7"/><circle cx="9.6" cy="6.7" r=".7"/><circle cx="8.7" cy="4.1" r=".7"/></g>',
            'es_ES' => '<path fill="#aa151b" d="M0 0h30v20H0z"/><path fill="#f1bf00" d="M0 5h30v10H0z"/><path fill="#aa151b" d="M8 8h4v4a2 2 0 0 1-4 0z"/><path stroke="#fff" stroke-width=".7" d="M7 8v5m6-5v5"/>',
            'es_MX' => '<path fill="#fff" d="M0 0h30v20H0z"/><path fill="#006847" d="M0 0h10v20H0z"/><path fill="#ce1126" d="M20 0h10v20H20z"/><path fill="#865d35" d="m14 7 3 2-1 2-3-1Z"/><path d="M12 11q3 5 6 0" fill="none" stroke="#006847" stroke-width="1.3"/>',
            'vi' => '<path fill="#da251d" d="M0 0h30v20H0z"/><g transform="translate(15 10) scale(1.2)">' . $star . '</g>',
            'de_DE' => '<path fill="#000" d="M0 0h30v6.67H0z"/><path fill="#d00" d="M0 6.67h30v6.66H0z"/><path fill="#ffce00" d="M0 13.33h30V20H0z"/>',
            'fr_FR' => '<path fill="#fff" d="M0 0h30v20H0z"/><path fill="#0055a4" d="M0 0h10v20H0z"/><path fill="#ef4135" d="M20 0h10v20H20z"/>',
            'fr_CA' => '<path fill="#fff" d="M0 0h30v20H0z"/><path fill="#d52b1e" d="M0 0h7.5v20H0zM22.5 0H30v20h-7.5z"/><path fill="#d52b1e" d="M15 3l1.2 2.6 1.7-.7-.6 3.4 2.3-1.1-.5 1.8 1.9 1.2-3.6 2.2.4 1.3-2.2-.4V17h-1.2v-3.7l-2.2.4.4-1.3L9 10.2l1.9-1.2-.5-1.8 2.3 1.1-.6-3.4 1.7.7Z"/>',
        );
        if ( ! isset( $flags[ $locale ] ) ) { return ''; }
        return '<span class="sbs-language-flag" aria-hidden="true"><svg width="24" height="24" viewBox="5 0 20 20" focusable="false">' . $flags[ $locale ] . '</svg></span>';
    }

    public static function selector() {
        $languages = self::languages();
        if ( ! $languages ) { return; }
        $selected = self::language();
        if ( ! $selected ) { $selected = isset( $languages[ get_locale() ] ) ? get_locale() : (string) key( $languages ); }
        $id = wp_unique_id( 'yatoon-booking-language-' );
        $action = get_permalink() ?: home_url( '/' );
        echo '<form class="sbs-header-language" method="get" action="' . esc_url( $action ) . '">';
        foreach ( $_GET as $key => $value ) { // Public navigation parameters; language is allowlisted above.
            if ( self::PARAM !== $key && is_scalar( $value ) ) {
                echo '<input type="hidden" name="' . esc_attr( sanitize_key( $key ) ) . '" value="' . esc_attr( sanitize_text_field( wp_unslash( $value ) ) ) . '">';
            }
        }
        echo '<details class="sbs-language-picker" data-current-language="' . esc_attr( $selected ) . '">';
        echo '<summary class="sbs-language-trigger" aria-label="' . esc_attr( __( 'Language', 'yatoon-booking-system' ) . ': ' . $languages[ $selected ] ) . '" title="' . esc_attr( $languages[ $selected ] ) . '">';
        echo self::selector_flag( $selected ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG from the locale allowlist.
        echo '<span class="sbs-language-code">' . esc_html( self::selector_short_label( $selected ) ) . '</span><svg class="sbs-language-chevron" width="12" height="12" viewBox="0 0 12 12" fill="none" aria-hidden="true" focusable="false"><path d="m3 4.5 3 3 3-3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg></summary>';
        echo '<div class="sbs-language-panel" id="' . esc_attr( $id ) . '" role="group" aria-label="' . esc_attr__( 'Language', 'yatoon-booking-system' ) . '">';
        foreach ( $languages as $locale => $label ) {
            echo '<button type="submit" class="sbs-language-choice" name="' . esc_attr( self::PARAM ) . '" value="' . esc_attr( $locale ) . '" lang="' . esc_attr( str_replace( '_', '-', $locale ) ) . '"' . ( $selected === $locale ? ' aria-current="true"' : '' ) . '>';
            echo self::selector_flag( $locale ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG from the locale allowlist.
            echo '<span>' . esc_html( $label ) . '</span><span class="sbs-language-check" aria-hidden="true">' . ( $selected === $locale ? '&#10003;' : '' ) . '</span></button>';
        }
        echo '</div></details></form>';
    }
}
YATOON_Customer_Language::boot();
