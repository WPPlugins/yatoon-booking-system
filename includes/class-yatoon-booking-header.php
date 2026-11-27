<?php
/** Optional storefront header. Branding and customer tools have independent switches. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class YATOON_Booking_Header {
    public static function boot() {
        add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_assets' ) );
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'assets' ), 110 );
    }

    public static function admin_assets( $hook = '' ) {
        if ( ! isset( $_GET['page'] ) || ! is_string( $_GET['page'] ) || 'sbs-brand' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) { return; }
        $js = 'assets/js/yatoon-language-order.js';
        wp_enqueue_script( 'yatoon-language-order', YATOON_PLUGIN_URL . $js, array(), YATOON_VERSION . '.' . filemtime( YATOON_PLUGIN_DIR . $js ), true );
        wp_register_style( 'yatoon-header-preview', false, array(), YATOON_VERSION );
        wp_enqueue_style( 'yatoon-header-preview' );
        wp_add_inline_style( 'yatoon-header-preview', self::preview_css() );
        wp_add_inline_script( 'yatoon-language-order', self::preview_js() );
    }

    private static function preview_css() {
        return '.yatoon-hp{max-width:640px;margin:0 0 14px;padding:12px 14px 14px;border:1px solid #dcdcde;border-radius:10px;background:#f6f7f7}'
            . '.yatoon-hp-title{margin:0 0 8px;font-size:12px;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:#50575e}'
            . '.yatoon-hp-card{background:#fff;border:1px solid #e0e3e7;border-radius:10px;padding:14px 16px;display:flex;flex-direction:column;gap:10px}'
            . '.yatoon-hp-row{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}'
            . '.yatoon-hp-brand{display:flex;align-items:center;gap:10px;min-width:0}'
            . '.yatoon-hp-brand img{max-height:40px;max-width:120px;width:auto;display:block}'
            . '.yatoon-hp-name{font-weight:700;font-size:16px;color:#1d2327}'
            . '.yatoon-hp-tools{display:flex;align-items:center;gap:8px;margin-left:auto}'
            . '.yatoon-hp-lang{border:1px solid #c3c4c7;border-radius:999px;padding:5px 12px;font-size:13px;color:#1d2327;background:#fff}'
            . '.yatoon-hp-acct{display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;border:1px solid #c3c4c7;border-radius:50%;color:#1d2327;background:#fff}'
            . '.yatoon-hp-acct svg{width:20px;height:20px}'
            . '.yatoon-hp-signin{border:1px solid #1d2327;border-radius:999px;padding:5px 14px;font-size:13px;font-weight:600;color:#1d2327;background:#fff}'
            . '.yatoon-hp-status{display:inline-flex;align-items:center;gap:6px;font-size:13px;color:#0a6b3d}'
            . '.yatoon-hp-status:before{content:"";width:8px;height:8px;border-radius:50%;background:#18a058}'
            . '.yatoon-hp-empty{margin:0;font-size:13px;color:#50575e}'
            . '.yatoon-hp-note{margin:8px 0 0;font-size:12px;color:#646970}'
            . '.yatoon-hp [hidden]{display:none!important}';
    }

    private static function preview_js() {
        return '(function(){var box=document.querySelector("[data-yatoon-header-preview]");if(!box){return;}'
            . 'var q=function(n){return document.querySelector("input[type=checkbox][name="+n+"]");};'
            . 'var on=function(n){var e=q(n);return !!(e&&e.checked);};'
            . 'var set=function(sel,show){var e=box.querySelector(sel);if(e){e.hidden=!show;}};'
            . 'function render(){'
            . 'var header=on("yatoon_booking_header_enabled"),logo=on("yatoon_booking_header_logo")&&box.getAttribute("data-has-logo")==="1",name=on("yatoon_booking_header_name"),'
            . 'lang=on("yatoon_booking_header_language"),login=on("yatoon_booking_header_login"),status=on("yatoon_booking_header_status");'
            . 'var style=(document.querySelector("input[name=yatoon_booking_header_login_style]:checked")||{}).value||"icon";'
            . 'var first=document.querySelector(".yatoon-language-order-item:not(.is-available) label");'
            . 'var lb=box.querySelector(".yatoon-hp-lang span");if(lb&&first){lb.textContent=first.textContent.trim();}'
            . 'var custom=document.getElementById("yatoon_booking_open_now_message");var st=box.querySelector(".yatoon-hp-status");'
            . 'if(st){var t=(custom&&custom.value.trim())||box.getAttribute("data-status");st.textContent=t.replace("{hours}",box.getAttribute("data-hours"));}'
            . 'set(".yatoon-hp-logo",logo);set(".yatoon-hp-name",name);set(".yatoon-hp-lang",lang);'
            . 'set(".yatoon-hp-acct",login&&style==="icon");set(".yatoon-hp-signin",login&&style==="banner");set(".yatoon-hp-status",status);'
            . 'var any=logo||name||lang||login||status;'
            . 'set(".yatoon-hp-card",header&&any);set(".yatoon-hp-empty",header&&!any);set(".yatoon-hp-off",!header);'
            . 'set(".yatoon-hp-brandwrap",logo||name);}'
            . 'document.addEventListener("change",render);document.addEventListener("input",render);'
            . 'var l=document.querySelector(".yatoon-language-order");if(l&&window.MutationObserver){new MutationObserver(render).observe(l,{childList:true,subtree:true});}'
            . 'render();})();';
    }

    public static function switches() {
        return array(
            'yatoon_booking_header_enabled' => __( 'Show booking header', 'yatoon-booking-system' ),
            'yatoon_booking_header_status' => __( 'Show opening-hours status', 'yatoon-booking-system' ),
            'yatoon_booking_header_logo' => __( 'Show logo', 'yatoon-booking-system' ),
            'yatoon_booking_header_name' => __( 'Show business name', 'yatoon-booking-system' ),
            'yatoon_booking_header_language' => __( 'Show language selector', 'yatoon-booking-system' ),
            'yatoon_booking_header_login' => __( 'Show sign-in / account access', 'yatoon-booking-system' ),
            'yatoon_show_portal_banner' => __( 'Show the “Already booked?” appointment shortcut (only when Booking Header is off)', 'yatoon-booking-system' ),
        );
    }

    public static function sanitize_switch( $value ) { return is_scalar( $value ) && '1' === (string) $value ? '1' : '0'; }
    public static function enabled() { return '1' === (string) get_option( 'yatoon_booking_header_enabled', '1' ); }
    public static function sanitize_login_style( $value ) { return is_string( $value ) && 'banner' === $value ? 'banner' : 'icon'; }
    public static function login_style() { return self::sanitize_login_style( get_option( 'yatoon_booking_header_login_style', 'icon' ) ); }

    public static function register_settings() {
        foreach ( array_keys( self::switches() ) as $key ) {
            register_setting( 'yatoon_brand_settings', $key, array( 'sanitize_callback' => array( __CLASS__, 'sanitize_switch' ), 'default' => '1' ) );
        }
        register_setting( 'yatoon_brand_settings', 'yatoon_booking_header_login_style', array( 'sanitize_callback' => array( __CLASS__, 'sanitize_login_style' ), 'default' => 'icon' ) );
        register_setting( 'yatoon_brand_settings', 'yatoon_booking_visible_languages', array( 'sanitize_callback' => array( 'YATOON_Customer_Language', 'sanitize_visible_languages' ), 'default' => YATOON_Customer_Language::default_visible_languages() ) );
        foreach ( array( 'open_now', 'closed_today', 'closed_now' ) as $state ) {
            register_setting( 'yatoon_brand_settings', 'yatoon_booking_' . $state . '_message', array( 'sanitize_callback' => 'sanitize_text_field', 'default' => '' ) );
        }
    }

    /** Category theme repair always loads, even when the header is hidden. */
    public static function assets() {
        if ( ! wp_script_is( 'sbs-frontend-js', 'enqueued' ) ) { return; }
        $css = 'assets/css/yatoon-booking-header.css';
        $js = 'assets/js/yatoon-booking-header.js';
        YATOON_Asset_Fingerprint::enqueue_style( 'yatoon-booking-header', $css, array( 'sbs-frontend-css' ), YATOON_VERSION . '.' . filemtime( YATOON_PLUGIN_DIR . $css ) );
        YATOON_Asset_Fingerprint::enqueue_script( 'yatoon-booking-header', $js, array( 'jquery', 'sbs-frontend-js' ), YATOON_VERSION . '.' . filemtime( YATOON_PLUGIN_DIR . $js ), true );
        wp_localize_script( 'yatoon-booking-header', 'yatoonBookingHeader', array(
            'language' => YATOON_Customer_Language::language(),
            'restartMessage' => YATOON_Customer_Language::customer_text( 'Changing language will keep your selected services. Continue?' ),
            'cancelLabel' => YATOON_Customer_Language::customer_text( 'Cancel' ),
            'continueLabel' => YATOON_Customer_Language::customer_text( 'Continue' ),
        ) );
    }

    /** A small illustration of the header that follows the checkboxes below it. */
    private static function preview_html() {
        $logo = (string) get_option( 'yatoon_business_logo', '' );
        if ( ! $logo ) { $logo = (string) wp_get_attachment_image_url( absint( get_option( 'yatoon_business_logo_id', 0 ) ), 'full' ); }
        $name = trim( (string) get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ) );
        $visible = YATOON_Customer_Language::sanitize_visible_languages( get_option( 'yatoon_booking_visible_languages', YATOON_Customer_Language::default_visible_languages() ) );
        $installed = YATOON_Customer_Language::installed_languages();
        $first = $visible ? ( $installed[ $visible[0] ] ?? $visible[0] ) : 'English';
        $status = self::status_messages( 'en_US' );
        echo '<div class="yatoon-hp" data-yatoon-header-preview data-has-logo="' . ( $logo ? '1' : '0' ) . '" data-status="' . esc_attr( $status[0] ?? 'Open Now · {hours}' ) . '" data-hours="' . esc_attr__( '9 AM – 7 PM', 'yatoon-booking-system' ) . '">';
        echo '<p class="yatoon-hp-title">' . esc_html__( 'Preview', 'yatoon-booking-system' ) . '</p>';
        echo '<div class="yatoon-hp-card"><div class="yatoon-hp-row"><div class="yatoon-hp-brand yatoon-hp-brandwrap">';
        if ( $logo ) { echo '<img class="yatoon-hp-logo" src="' . esc_url( $logo ) . '" alt="">'; }
        echo '<span class="yatoon-hp-name">' . esc_html( $name ? $name : __( 'Your business', 'yatoon-booking-system' ) ) . '</span></div>';
        echo '<div class="yatoon-hp-tools"><span class="yatoon-hp-lang"><span>' . esc_html( $first ) . '</span> ▾</span>';
        echo '<span class="yatoon-hp-acct" title="' . esc_attr__( 'Account icon', 'yatoon-booking-system' ) . '">' . self::account_icon() . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static trusted SVG.
        echo '<span class="yatoon-hp-signin">' . esc_html__( 'Sign In', 'yatoon-booking-system' ) . '</span></div></div>';
        echo '<div class="yatoon-hp-status"></div></div>';
        echo '<p class="yatoon-hp-empty" hidden>' . esc_html__( 'Nothing is selected, so the header will not appear.', 'yatoon-booking-system' ) . '</p>';
        echo '<p class="yatoon-hp-off" hidden>' . esc_html__( 'The booking header is off. Customers see the booking form without a top bar.', 'yatoon-booking-system' ) . '</p>';
        echo '<p class="yatoon-hp-note">' . esc_html__( 'Illustration only. On your booking page the header uses your theme colours and fonts, and customers see the real opening hours.', 'yatoon-booking-system' ) . '</p></div>';
    }

    public static function settings_rows() {
        echo '<tr><th>' . esc_html__( 'Booking header', 'yatoon-booking-system' ) . '</th><td>';
        self::preview_html();
        foreach ( self::switches() as $key => $label ) {
            echo '<label style="display:block;margin-bottom:10px"><input type="hidden" name="' . esc_attr( $key ) . '" value="0"><input type="checkbox" name="' . esc_attr( $key ) . '" value="1" ' . checked( get_option( $key, '1' ), '1', false ) . '> ' . esc_html( $label ) . '</label>';
            if ( 'yatoon_booking_header_login' === $key ) {
                echo '<fieldset style="margin:0 0 16px 24px"><legend>' . esc_html__( 'Sign-in / account style', 'yatoon-booking-system' ) . '</legend>';
                foreach ( array( 'icon' => __( 'Account icon', 'yatoon-booking-system' ), 'banner' => __( 'Sign-in button with text', 'yatoon-booking-system' ) ) as $style => $style_label ) {
                    echo '<label style="display:block;margin:6px 0"><input type="radio" name="yatoon_booking_header_login_style" value="' . esc_attr( $style ) . '" ' . checked( self::login_style(), $style, false ) . '> ' . esc_html( $style_label ) . '</label>';
                }
                echo '<p class="description">' . esc_html__( 'Choose one member sign-in style for the top-right position. The text button opens your configured sign-in methods; after sign-in, it becomes the account menu.', 'yatoon-booking-system' ) . '</p></fieldset>';
            }
        }
        echo '<p class="description">' . esc_html__( 'Booking Header uses the selected booking theme’s colours, typography, borders and corners. Custom themes also save the header display options and sign-in style.', 'yatoon-booking-system' ) . '</p>';
        echo '<p class="description">' . esc_html__( 'With Booking Header on, the selected member sign-in style above is used and the standalone shortcut is hidden. With Booking Header off, the standalone shortcut checkbox applies. Sign-in methods are configured under Customer Portal.', 'yatoon-booking-system' ) . '</p>';
        $visible_languages = get_option( 'yatoon_booking_visible_languages', YATOON_Customer_Language::default_visible_languages() );
        $visible_languages = YATOON_Customer_Language::sanitize_visible_languages( $visible_languages );
        $installed_languages = YATOON_Customer_Language::installed_languages();
        $selected_language_map = array_fill_keys( $visible_languages, true );
        $available_languages = array_diff_key( $installed_languages, $selected_language_map );
        echo '<fieldset style="margin:12px 0 16px;padding:10px 12px;border:1px solid #dcdcde;border-radius:6px"><legend>' . esc_html__( 'Languages shown to customers', 'yatoon-booking-system' ) . '</legend>';
        YATOON_Customer_Language::admin_language_editor( 'yatoon_booking_visible_languages', $visible_languages );
        echo '</fieldset>';
        echo '<p class="description">' . esc_html__( 'Only installed language packs are listed. Simplified Chinese and Traditional Chinese (Taiwan) are enabled by default; regional variants can be enabled here when needed.', 'yatoon-booking-system' ) . '</p>';
        echo '<p class="description">' . esc_html__( 'Logo, business name, language, sign-in and opening-hours status can be shown independently. Hiding the logo and name keeps the language and account controls available.', 'yatoon-booking-system' ) . '</p>';
        echo '</td></tr>';
        foreach ( array( 'open_now' => __( 'Currently open', 'yatoon-booking-system' ), 'closed_today' => __( 'Closed all day', 'yatoon-booking-system' ), 'closed_now' => __( 'Outside opening hours', 'yatoon-booking-system' ) ) as $state => $title ) {
            $key = 'yatoon_booking_' . $state . '_message';
            echo '<tr><th><label for="' . esc_attr( $key ) . '">' . esc_html( $title ) . '</label></th><td>';
            echo '<input type="text" class="regular-text" id="' . esc_attr( $key ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( get_option( $key, '' ) ) . '" placeholder="' . esc_attr( self::status_messages( 'en_US' )[ $state ] ) . '">';
            echo '<p class="description">' . esc_html__( 'Leave blank for the customer-language default. Use {hours} to insert today’s opening hours. Custom text is shown in all languages.', 'yatoon-booking-system' ) . '</p></td></tr>';
        }
    }

    /** Render one selectable language row; selected rows are submitted in list order. */
    private static function language_order_item( $locale, $label, $selected ) {
        echo '<li class="yatoon-language-order-item' . ( $selected ? '' : ' is-available' ) . '" data-locale="' . esc_attr( $locale ) . '">';
        echo '<label><input type="checkbox" name="yatoon_booking_visible_languages[]" value="' . esc_attr( $locale ) . '" ' . checked( $selected, true, false ) . '> ' . esc_html( $label ) . '</label>';
        echo '<span class="yatoon-language-order-controls">';
        echo '<button type="button" class="button button-small" data-yatoon-language-move="up" aria-label="' . esc_attr( sprintf( /* translators: %s: language name. */ __( 'Move %s up', 'yatoon-booking-system' ), $label ) ) . '">↑</button> ';
        echo '<button type="button" class="button button-small" data-yatoon-language-move="down" aria-label="' . esc_attr( sprintf( /* translators: %s: language name. */ __( 'Move %s down', 'yatoon-booking-system' ), $label ) ) . '">↓</button>';
        echo '</span></li>';
    }

    public static function account_icon() {
        return '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" aria-hidden="true" focusable="false"><circle cx="12" cy="7.5" r="3.25" stroke="currentColor" stroke-width="1.8"/><path d="M4.5 20a7.5 7.5 0 0 1 15 0h-15Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>';
    }

    /** Localized defaults; blank merchant settings follow the visitor's language. */
    public static function status_messages( $locale ) {
        $messages = array(
            'en_US' => array( 'Open Now · {hours}', 'Closed Today · Book Now for a Future Date', 'Closed Now · Book Now for a Future Date' ),
            'zh_CN' => array( '营业中 · {hours}', '今日休息 · 现在可预约未来日期', '现已休息 · 现在可预约未来日期' ),
            'zh_TW' => array( '營業中 · {hours}', '今日公休 · 現在可預約未來日期', '現已休息 · 現在可預約未來日期' ),
            'es_ES' => array( 'Abierto ahora · {hours}', 'Cerrado hoy · Reserva ahora para una fecha futura', 'Cerrado ahora · Reserva ahora para una fecha futura' ),
            'vi' => array( 'Đang mở cửa · {hours}', 'Hôm nay nghỉ · Đặt ngay cho ngày khác', 'Hiện đang đóng cửa · Đặt ngay cho ngày khác' ),
            'de_DE' => array( 'Jetzt geöffnet · {hours}', 'Heute geschlossen · Jetzt für ein späteres Datum buchen', 'Derzeit geschlossen · Jetzt für ein späteres Datum buchen' ),
            'fr_FR' => array( 'Ouvert maintenant · {hours}', 'Fermé aujourd’hui · Réservez dès maintenant pour une date ultérieure', 'Fermé actuellement · Réservez dès maintenant pour une date ultérieure' ),
        );
        $aliases = array( 'en_GB' => 'en_US', 'zh_SG' => 'zh_CN', 'zh_HK' => 'zh_TW', 'es_MX' => 'es_ES', 'vi_VN' => 'vi', 'de_DE_formal' => 'de_DE', 'de_AT' => 'de_DE', 'de_CH' => 'de_DE', 'fr_CA' => 'fr_FR', 'fr_BE' => 'fr_FR', 'fr_CH' => 'fr_FR' );
        $values = $messages[ $aliases[ $locale ] ?? $locale ] ?? $messages['en_US'];
        return array_combine( array( 'open_now', 'closed_today', 'closed_now' ), $values );
    }

    /** Opening hours describe the venue, independently of bookable appointment slots. */
    public static function hours_status( $now = null ) {
        if ( ! class_exists( 'YATOON_Business_Hours' ) ) { return ''; }
        $timezone = function_exists( 'yatoon_timezone' ) ? yatoon_timezone() : wp_timezone();
        $now = $now instanceof DateTimeImmutable ? $now->setTimezone( $timezone ) : new DateTimeImmutable( 'now', $timezone );
        $day = YATOON_Business_Hours::get_day_hours( $now->format( 'Y-m-d' ), $timezone );
        $locale = class_exists( 'YATOON_Customer_Language' ) ? YATOON_Customer_Language::language() : '';
        $messages = self::status_messages( $locale );
        $state = 'closed_today';
        $hours = '';
        $timed_label = '';
        $opening_time = '';
        $valid_time = static function ( $time ) { return is_scalar( $time ) && 1 === preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', (string) $time ); };
        if ( $day && $valid_time( $day['start'] ?? '' ) && $valid_time( $day['end'] ?? '' ) && $day['end'] > $day['start'] ) {
            $start = new DateTimeImmutable( $now->format( 'Y-m-d' ) . ' ' . $day['start'], $timezone );
            $end = new DateTimeImmutable( $now->format( 'Y-m-d' ) . ' ' . $day['end'], $timezone );
            $is_open = $now >= $start && $now < $end;
            if ( $is_open && $valid_time( $day['break_start'] ?? '' ) && $valid_time( $day['break_end'] ?? '' ) ) {
                $break_start = new DateTimeImmutable( $now->format( 'Y-m-d' ) . ' ' . $day['break_start'], $timezone );
                $break_end = new DateTimeImmutable( $now->format( 'Y-m-d' ) . ' ' . $day['break_end'], $timezone );
                $is_open = ! ( $now >= $break_start && $now < $break_end );
            }
            $hours = self::format_time( $start ) . ' – ' . self::format_time( $end );
            $state = $is_open ? 'open_now' : 'closed_now';
            $next_open = $now < $start ? $start : null;
            $on_break = isset( $break_end ) && $now >= $break_start && $now < $break_end;
            if ( $on_break ) { $next_open = $break_end; }
            $aliases = array( 'zh_SG' => 'zh_CN', 'zh_HK' => 'zh_TW', 'es_MX' => 'es_ES', 'vi_VN' => 'vi', 'de_DE_formal' => 'de_DE', 'de_AT' => 'de_DE', 'de_CH' => 'de_DE', 'fr_CA' => 'fr_FR', 'fr_BE' => 'fr_FR', 'fr_CH' => 'fr_FR' );
            $timed_messages = array(
                'en_US' => array( 'Closed now · Opens today at %s', 'Opening soon · Opens at %s', 'On a break · Reopens at %s', 'Closed for today · Book your next visit' ),
                'zh_CN' => array( '暂未营业 · 今天 %s 开门', '即将营业 · %s 开门', '暂时休息 · %s 恢复营业', '今日已打烊 · 可预约下次到访' ),
                'zh_TW' => array( '尚未營業 · 今天 %s 開門', '即將營業 · %s 開門', '暫時休息 · %s 恢復營業', '今日已打烊 · 可預約下次到訪' ),
                'es_ES' => array( 'Cerrado ahora · Hoy abrimos a las %s', 'Abrimos pronto · A las %s', 'En descanso · Reabrimos a las %s', 'Cerrado por hoy · Reserva tu próxima visita' ),
                'vi' => array( 'Chưa mở cửa · Hôm nay mở lúc %s', 'Sắp mở cửa · Mở lúc %s', 'Đang nghỉ · Mở lại lúc %s', 'Đã đóng cửa hôm nay · Đặt lịch cho lần sau' ),
                'de_DE' => array( 'Derzeit geschlossen · Öffnet heute um %s', 'Öffnet bald · Ab %s', 'In der Pause · Öffnet wieder um %s', 'Für heute geschlossen · Buchen Sie Ihren nächsten Besuch' ),
                'fr_FR' => array( 'Fermé actuellement · Ouvre aujourd’hui à %s', 'Ouverture imminente · À partir de %s', 'En pause · Réouverture à %s', 'Fermé pour aujourd’hui · Réservez votre prochaine visite' ),
            );
            $timed = $timed_messages[ $aliases[ $locale ] ?? $locale ] ?? $timed_messages['en_US'];
            if ( $next_open ) {
                $opening_time = self::format_time( $next_open );
                $soon = $next_open->getTimestamp() - $now->getTimestamp() <= 30 * MINUTE_IN_SECONDS;
                $timed_label = sprintf( $timed[ $on_break ? 2 : ( $soon ? 1 : 0 ) ], $opening_time );
            } elseif ( $now >= $end ) { $timed_label = $timed[3]; }

        }
        $custom = get_option( 'yatoon_booking_' . $state . '_message', '' );
        $custom = is_scalar( $custom ) ? trim( (string) $custom ) : '';
        $label = strtr( '' !== $custom ? $custom : ( $timed_label ?: $messages[ $state ] ), array( '{hours}' => $hours ) );
        $parts = array_map( 'trim', explode( '·', $label, 2 ) );
        $detail = isset( $parts[1] ) && '' !== $parts[1] ? '<span class="sbs-header-status-detail"> · ' . esc_html( $parts[1] ) . '</span>' : '';
        return sprintf( '<div class="sbs-header-hours-status%s" data-status="%s" aria-label="%s"><span class="sbs-header-status-badge"><span class="sbs-header-hours-dot" aria-hidden="true"></span><span>%s</span></span>%s</div>', 'open_now' === $state ? ' is-open' : ' is-closed', esc_attr( $state ), esc_attr( $label ), esc_html( $parts[0] ), $detail );
    }

    private static function format_time( DateTimeImmutable $at ) {
        $format = (string) get_option( 'time_format', 'g:i A' );
        if ( '00' === $at->format( 'i' ) && in_array( $format, array( 'g:i A', 'g:i a', 'h:i A', 'h:i a' ), true ) ) { $format = str_replace( ':i', '', $format ); }
        return wp_date( $format, $at->getTimestamp(), $at->getTimezone() );
    }

    public static function render( $return_url, $portal_url, $customer ) {
        if ( ! self::enabled() ) { return; }
        $logo = '';
        if ( '1' === (string) get_option( 'yatoon_booking_header_logo', '1' ) ) {
            $logo = (string) get_option( 'yatoon_business_logo', '' );
            if ( ! $logo ) { $logo = (string) wp_get_attachment_image_url( absint( get_option( 'yatoon_business_logo_id', 0 ) ), 'full' ); }
        }
        $name = '1' === (string) get_option( 'yatoon_booking_header_name', '1' ) ? trim( (string) get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ) ) : '';
        $language = '1' === (string) get_option( 'yatoon_booking_header_language', '1' );
        $login = '1' === (string) get_option( 'yatoon_booking_header_login', '1' );
        $hours_status = '1' === (string) get_option( 'yatoon_booking_header_status', '1' ) ? self::hours_status() : '';
        $icon_login = $login && 'icon' === self::login_style();
        $text_login = $login && 'banner' === self::login_style();
        $signin_label = $text_login ? __( 'Sign In', 'yatoon-booking-system' ) : '';
        $signin = $login && ! $customer && class_exists( 'YATOON_Apple_Identity' )
            ? YATOON_Apple_Identity::customer_menu_html( $return_url, $portal_url, false, $icon_login, $signin_label, $text_login )
            : '';
        $account = $login && $customer && $portal_url;
        if ( ! $logo && ! $name && ! $language && ! $signin && ! $account && ! $hours_status ) { return; }
        ?>
        <div class="sbs-storefront-header<?php echo ! $logo && ! $name ? ' sbs-storefront-header-tools-only' : ''; ?>" role="group" aria-label="<?php esc_attr_e( 'Booking header', 'yatoon-booking-system' ); ?>">
            <?php if ( $logo ) : ?><div class="sbs-header-logo"><img src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ) ); ?>" width="144" height="72" decoding="async"></div><?php endif; ?>
            <?php if ( $name ) : ?><div class="sbs-header-name"><?php echo esc_html( $name ); ?></div><?php endif; ?>
            <?php if ( $language || $signin || $account ) : ?>
            <div class="sbs-header-tools">
                <?php if ( $language ) : ?><div class="sbs-header-subrow">
                    <?php if ( $language ) { YATOON_Customer_Language::selector(); } ?>
                </div><?php endif; ?>
                <?php echo $signin; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by customer_menu_html(). ?>
                <?php if ( $account ) : ?>
                <button type="button" class="sbs-header-account-trigger<?php echo $text_login ? ' sbs-header-account-trigger-text' : ''; ?>" data-yatoon-account-open aria-haspopup="dialog" aria-controls="sbs-booking-account-dialog" aria-label="<?php echo esc_attr( __( 'My Appointments', 'yatoon-booking-system' ) ); ?>" title="<?php echo esc_attr( __( 'My Appointments', 'yatoon-booking-system' ) ); ?>"><?php echo self::account_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><?php if ( $text_login ) : ?><span class="sbs-header-account-label"><?php esc_html_e( 'Account', 'yatoon-booking-system' ); ?></span><?php else : ?><span class="sbs-header-account-dot" aria-hidden="true"></span><?php endif; ?></button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <?php echo $hours_status; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by hours_status(). ?>
        </div>
        <?php if ( $account && shortcode_exists( 'yatoon_customer_portal' ) ) : ?>
        <dialog id="sbs-booking-account-dialog" class="sbs-booking-account-dialog" aria-label="<?php esc_attr_e( 'My Appointments', 'yatoon-booking-system' ); ?>">
            <button type="button" class="sbs-booking-account-close" data-yatoon-account-close aria-label="<?php esc_attr_e( 'Close account panel', 'yatoon-booking-system' ); ?>">&times;</button>
            <div class="sbs-booking-account-content"><?php echo do_shortcode( '[yatoon_customer_portal]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted plugin shortcode output. ?></div>
        </dialog>
        <?php endif; ?>
        <?php
    }
}
YATOON_Booking_Header::boot();
