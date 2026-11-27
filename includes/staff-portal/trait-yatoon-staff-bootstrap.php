<?php
/**
 * Portal page, assets, PWA files and rewrite rules.
 *
 * Extracted from class-yatoon-staff-portal.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Staff_Bootstrap {

    // -- Shortcode ---------------------------------------------------------

    public static function render_shortcode( $atts ) {
        self::remember_portal_page();
        self::render_portal_assets();
        $installed_staff_languages = YATOON_Customer_Language::installed_languages();
        $staff_language_order = get_option( 'yatoon_staff_visible_languages', null );
        if ( ! is_array( $staff_language_order ) ) { $staff_language_order = array( 'en_US' ); }
        $staff_languages = array();
        foreach ( $staff_language_order as $code ) { if ( is_string( $code ) && isset( $installed_staff_languages[ $code ] ) ) { $staff_languages[ $code ] = $installed_staff_languages[ $code ]; } }
        if ( ! $staff_languages ) { $staff_languages = array( 'en_US' => $installed_staff_languages['en_US'] ); }
        $language_enabled = '1' === (string) get_option( 'yatoon_staff_language_switch', '0' );
        $saved_locale = isset( $_COOKIE['yatoon_staff_language'] ) && is_string( $_COOKIE['yatoon_staff_language'] ) ? sanitize_text_field( wp_unslash( $_COOKIE['yatoon_staff_language'] ) ) : '';
        $site_locale = get_locale();
        $staff_locale = $language_enabled && isset( $staff_languages[$saved_locale] ) ? $saved_locale : (string) key( $staff_languages );
        if ( $staff_locale ) { YATOON_Customer_Language::set_staff_locale( $staff_locale ); }
        $locale_file = YATOON_PLUGIN_DIR . 'languages/yatoon-staff-ui-' . $staff_locale . '.json';
        $locale_data = $staff_locale && is_readable( $locale_file ) ? json_decode( file_get_contents( $locale_file ), true ) : null;
        if ( $staff_locale ) {
            $messages = is_array( $locale_data['locale_data']['messages'] ?? null ) ? $locale_data['locale_data']['messages'] : array( '' => array( 'domain' => 'yatoon-booking-system', 'lang' => 'en_US' ) );
            wp_add_inline_script( 'yatoon-staff-portal-js', 'window.yspLocale=' . wp_json_encode( str_replace( '_', '-', $staff_locale ) ) . ';if(window.wp&&wp.i18n){wp.i18n.resetLocaleData(' . wp_json_encode( $messages ) . ',"yatoon-booking-system");}', 'before' );
        }
        ob_start();
        $portal_data = array();
        include YATOON_PLUGIN_DIR . 'public/views/staff-portal.php';
        $result = ob_get_clean();
        if ( $staff_locale ) { YATOON_Customer_Language::set_staff_locale( null ); }
        return $result;
    }

    // -- Lean shell --------------------------------------------------------

    /**
     * Remember the page that renders the staff app. Page builders (Brizy, Elementor) keep the
     * shortcode out of post_content, so the next request can only recognise the page this way.
     */
    private static function remember_portal_page() {
        if ( ! is_singular() || ! get_the_ID() ) {
            return;
        }
        $ids = array_filter( array_map( 'absint', (array) get_option( 'yatoon_staff_portal_seen_pages', array() ) ) );
        $id  = (int) get_the_ID();
        if ( ! in_array( $id, $ids, true ) ) {
            $ids[] = $id;
            update_option( 'yatoon_staff_portal_seen_pages', array_slice( array_values( $ids ), -5 ), true );
        }
    }

    /** True when the current request is the staff app page. */
    private static function is_portal_page() {
        global $post;
        if ( ! $post ) {
            return false;
        }
        if ( has_shortcode( $post->post_content, 'yatoon_staff_portal' )
            || ( function_exists( 'has_block' ) && has_block( 'yatoon/staff-portal', $post ) ) ) {
            return true;
        }
        $id = (int) $post->ID;
        if ( $id && $id === (int) get_option( 'yatoon_staff_portal_page_id', 0 ) ) {
            return true;
        }
        return in_array( $id, array_map( 'absint', (array) get_option( 'yatoon_staff_portal_seen_pages', array() ) ), true );
    }

    public static function lean_shell_enabled() {
        return (bool) apply_filters( 'yatoon_staff_lean_shell', '1' === (string) get_option( 'yatoon_staff_lean_shell', '1' ) );
    }

    /**
     * Serve the staff app without the site theme, and keep other plugins' scripts and
     * styles off the page. Pages whose builder hides the shortcode keep the normal template.
     */
    public static function maybe_lean_template( $template ) {
        if ( ! is_singular() || ! self::lean_shell_enabled() || ! self::is_portal_page() ) {
            return $template;
        }
        $shell = YATOON_PLUGIN_DIR . 'public/views/staff-portal-shell.php';
        if ( ! file_exists( $shell ) ) {
            return $template;
        }
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'prune_other_assets' ), 9999 );
        add_action( 'wp_print_footer_scripts', array( __CLASS__, 'prune_other_assets' ), 0 );
        add_action( 'wp_footer', array( __CLASS__, 'strip_foreign_footer_output' ), 0 );
        add_filter( 'show_admin_bar', '__return_false' );
        return $shell;
    }

    /**
     * Drop footer markup added by other plugins (chat bubbles, popups, trackers' noscript tags).
     * Their styles are not loaded on this page, so their markup would show up unstyled.
     */
    public static function strip_foreign_footer_output() {
        global $wp_filter;
        if ( empty( $wp_filter['wp_footer'] ) || ! is_object( $wp_filter['wp_footer'] ) ) {
            return;
        }
        $core = array( 'wp_print_footer_scripts', 'wp_enqueue_global_styles', 'wp_enqueue_stored_styles' );
        foreach ( $wp_filter['wp_footer']->callbacks as $priority => $callbacks ) {
            foreach ( $callbacks as $callback ) {
                $fn    = $callback['function'];
                $owner = '';
                if ( is_string( $fn ) ) {
                    $owner = $fn;
                } elseif ( is_array( $fn ) ) {
                    $owner = is_object( $fn[0] ) ? get_class( $fn[0] ) : (string) $fn[0];
                }
                if ( '' !== $owner && ( 0 === stripos( $owner, 'yatoon' ) || 0 === stripos( $owner, 'ysp' ) || in_array( $owner, $core, true ) ) ) {
                    continue;
                }
                remove_action( 'wp_footer', $fn, $priority );
            }
        }
    }

    /** Remove queued scripts and styles that do not belong to Yatoon (dependencies are kept automatically). */
    public static function prune_other_assets() {
        $keep = static function ( $handle ) {
            return 0 === strpos( $handle, 'yatoon' ) || 0 === strpos( $handle, 'ysp' ) || 0 === strpos( $handle, 'sbs-' )
                || in_array( $handle, array( 'jquery', 'jquery-core', 'jquery-migrate', 'wp-i18n', 'wp-hooks' ), true );
        };
        foreach ( array( wp_scripts(), wp_styles() ) as $assets ) {
            foreach ( (array) $assets->queue as $handle ) {
                if ( $keep( $handle ) ) {
                    continue;
                }
                if ( $assets instanceof WP_Scripts ) {
                    wp_dequeue_script( $handle );
                } else {
                    wp_dequeue_style( $handle );
                }
            }
        }
    }

    // -- Enqueue -----------------------------------------------------------

    public static function enqueue_assets() {
        global $post;
        $should_load = $post && (
            has_shortcode( $post->post_content, 'yatoon_staff_portal' )
            || ( function_exists( 'has_block' ) && has_block( 'yatoon/staff-portal', $post ) )
        );
        if ( ! $should_load ) {
            return;
        }
        self::render_portal_assets();
    }

    /**
     * The actual asset-loading work, split out so it can also be called
     * directly from render_shortcode() -- has_shortcode()/has_block() above
     * can't detect an Elementor widget (Elementor stores its content
     * separately, not as text in post_content), so calling this at the
     * point the shortcode itself renders guarantees the CSS/JS still load
     * for that case. Idempotent.
     */
    public static function render_portal_assets() {
        static $already_rendered = false;
        if ( $already_rendered ) {
            return;
        }
        $already_rendered = true;

        $min = ( ! defined( 'SCRIPT_DEBUG' ) || ! SCRIPT_DEBUG ) && file_exists( YATOON_PLUGIN_DIR . 'assets/css/staff-portal.min.css' ) ? '.min' : '';
        $portal_asset_version = YATOON_VERSION . '-' . YATOON_INTERNAL_BUILD . '-staff-editor-mobile-20261101';
        wp_enqueue_script( 'yatoon-client-merge-ui', YATOON_PLUGIN_URL . 'assets/js/client-merge-ui.js', array(), YATOON_INTERNAL_BUILD, true );
        wp_enqueue_style( 'yatoon-client-merge-ui', YATOON_PLUGIN_URL . 'assets/css/client-merge-ui.css', array(), YATOON_INTERNAL_BUILD );
        wp_enqueue_style( 'yatoon-staff-portal-css', YATOON_PLUGIN_URL . 'assets/css/staff-portal' . $min . '.css', array(), $portal_asset_version );
        wp_enqueue_style( 'yatoon-design-system', YATOON_PLUGIN_URL . 'assets/css/yatoon-design-system' . YATOON_ASSET_SUFFIX . '.css', array( 'yatoon-staff-portal-css' ), YATOON_VERSION );
        wp_enqueue_style( 'yatoon-color-schemes', YATOON_PLUGIN_URL . 'assets/css/yatoon-color-schemes' . YATOON_ASSET_SUFFIX . '.css', array( 'yatoon-design-system' ), YATOON_VERSION );
        wp_enqueue_style( 'yatoon-staff-portal-polish', YATOON_PLUGIN_URL . 'assets/css/staff-portal-polish.css', array( 'yatoon-color-schemes' ), YATOON_VERSION . '.8-' . YATOON_INTERNAL_BUILD );

        $min_js = ( ! defined( 'SCRIPT_DEBUG' ) || ! SCRIPT_DEBUG ) && file_exists( YATOON_PLUGIN_DIR . 'assets/js/staff-portal.min.js' ) ? '.min' : '';
        wp_enqueue_script( 'yatoon-staff-portal-js', YATOON_PLUGIN_URL . 'assets/js/staff-portal' . $min_js . '.js', array( 'jquery', 'wp-i18n', 'yatoon-client-merge-ui' ), $portal_asset_version . '-bgsync-2', true );
        wp_enqueue_script( 'yatoon-ux', YATOON_PLUGIN_URL . 'assets/js/yatoon-ux' . YATOON_ASSET_SUFFIX . '.js', array( 'yatoon-staff-portal-js' ), YATOON_VERSION, true );
        yatoon_set_script_i18n( 'yatoon-staff-portal-js' );
    }

    /**
     * Output <link rel="manifest"> + iOS meta tags on the staff portal page only,
     * so "Add to Home Screen" picks up this page's own name/icon/start_url instead
     * of a site-wide manifest from another plugin.
     */
    public static function portal_pwa_meta() {
        global $post;
        $should_output = $post && self::is_portal_page();
        if ( ! $should_output ) {
            return;
        }

        $name     = esc_attr( sprintf( /* translators: %s: site name. */ __( '%s Staff', 'yatoon-booking-system' ), get_bloginfo( 'name' ) ) );
        $palette  = self::theme_palette();
        $color    = esc_attr( ! empty( $palette['accent'] ) ? $palette['accent'] : get_option( 'yatoon_primary_color', '#ec4899' ) );
        $manifest = esc_url( self::pwa_file_url( 'manifest' ) );
        $icon_192 = esc_url( YATOON_PWA::get_app_icon_url( 192 ) );
        ?>
        <!-- Yatoon PWA: Staff Portal -->
        <link rel="manifest" href="<?php echo esc_url( $manifest ); ?>">
        <meta name="theme-color" content="<?php echo esc_attr( $color ); ?>">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <meta name="apple-mobile-web-app-title" content="<?php echo esc_attr( $name ); ?>">
        <link rel="apple-touch-icon" href="<?php echo esc_url( $icon_192 ); ?>">
        <?php
    }

    /**
     * Staff app colours that follow the booking page theme.
     *
     * Returns accent, hover, soft (tint) and an optional light canvas, or an
     * empty array when the staff app should keep its default blue.
     *
     * @return array<string,string>
     */
    public static function theme_palette() {
        if ( '1' !== (string) get_option( 'yatoon_staff_follow_theme', '1' ) ) {
            return array();
        }
        $template = sanitize_key( (string) get_option( 'yatoon_booking_template', 'beauty' ) );
        $map      = array(
            'beauty'      => array( '#db2777', '#be185d', '#fce7f3', '' ),
            'clean'       => array( '#2563eb', '#1d4ed8', '#eff6ff', '' ),
            'luxury'      => array( '#92722a', '#78591e', '#fdf8ee', '' ),
            'modern'      => array( '#0f766e', '#115e59', '#ccfbf1', '#f4f7fb' ),
            'festive-red' => array( '#b4232f', '#8f1d28', '#fbe4e2', '#fffaf5' ),
            'halloween'   => array( '#c45a16', '#9a3f0d', '#ffedd5', '#fffbf5' ),
            'emerald'     => array( '#167a5a', '#0f5f46', '#e4f3eb', '#fbf8ef' ),
        );
        if ( isset( $map[ $template ] ) ) {
            list( $accent, $hover, $soft, $canvas ) = $map[ $template ];
        } else {
            $accent = sanitize_hex_color( (string) get_option( 'yatoon_primary_color', '#ec4899' ) );
            if ( ! $accent ) {
                return array();
            }
            $rgb = sscanf( strlen( $accent ) === 4 ? '#' . $accent[1] . $accent[1] . $accent[2] . $accent[2] . $accent[3] . $accent[3] : $accent, '#%02x%02x%02x' );
            if ( ! is_array( $rgb ) || 3 !== count( $rgb ) ) {
                return array();
            }
            $hover  = sprintf( '#%02x%02x%02x', (int) ( $rgb[0] * .82 ), (int) ( $rgb[1] * .82 ), (int) ( $rgb[2] * .82 ) );
            $soft   = sprintf( '#%02x%02x%02x', (int) ( 255 - ( 255 - $rgb[0] ) * .12 ), (int) ( 255 - ( 255 - $rgb[1] ) * .12 ), (int) ( 255 - ( 255 - $rgb[2] ) * .12 ) );
            $canvas = '';
        }
        return array(
            'accent' => $accent,
            'hover'  => $hover,
            'soft'   => $soft,
            'canvas' => $canvas,
        );
    }

    /**
     * Inline style attribute value for the staff app wrapper.
     *
     * @param string $scheme light|dark.
     * @return string
     */
    public static function mix_hex( $hex, $base, $ratio ) {
        $a = sscanf( $hex, '#%02x%02x%02x' );
        $b = sscanf( $base, '#%02x%02x%02x' );
        if ( ! is_array( $a ) || ! is_array( $b ) || 3 !== count( $a ) || 3 !== count( $b ) ) {
            return $hex;
        }
        return sprintf( '#%02x%02x%02x', (int) round( $b[0] + ( $a[0] - $b[0] ) * $ratio ), (int) round( $b[1] + ( $a[1] - $b[1] ) * $ratio ), (int) round( $b[2] + ( $a[2] - $b[2] ) * $ratio ) );
    }

    /** WCAG relative luminance of a #rrggbb color. */
    private static function luminance( $hex ) {
        $rgb = sscanf( (string) $hex, '#%02x%02x%02x' );
        if ( ! is_array( $rgb ) || 3 !== count( $rgb ) ) {
            return 0.0;
        }
        $lum = 0.0;
        foreach ( array( 0.2126, 0.7152, 0.0722 ) as $i => $weight ) {
            $c    = $rgb[ $i ] / 255;
            $lum += $weight * ( $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 ) );
        }
        return $lum;
    }

    /** WCAG contrast ratio between two #rrggbb colors (1 to 21). */
    public static function contrast_ratio( $a, $b ) {
        $la = self::luminance( $a );
        $lb = self::luminance( $b );
        return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
    }

    /**
     * Colors for the Install button on the banner's fixed dark surface: the
     * salon's accent when it stands out from the banner and its label can be
     * read on it, otherwise a plain white button.
     */
    public static function install_button_style( $accent ) {
        $banner = '#111827';
        $white  = self::contrast_ratio( $accent, '#ffffff' );
        $dark   = self::contrast_ratio( $accent, $banner );
        $label  = $white >= $dark ? '#ffffff' : $banner;
        if ( ! preg_match( '/^#[0-9a-f]{6}$/i', (string) $accent ) || $dark < 3 || max( $white, $dark ) < 4.5 ) {
            return '--ysp-install-bg:#ffffff;--ysp-install-fg:' . $banner . ';';
        }
        return '--ysp-install-bg:' . $accent . ';--ysp-install-fg:' . $label . ';';
    }

    /** Lightens $hex toward white until it reads on $bg at the given contrast ratio. */
    public static function lighten_to_contrast( $hex, $bg, $min = 4.5 ) {
        if ( ! preg_match( '/^#[0-9a-f]{6}$/i', (string) $hex ) ) {
            return '#ffffff';
        }
        $out = $hex;
        for ( $step = 0; $step <= 20 && self::contrast_ratio( $out, $bg ) < $min; $step++ ) {
            $out = self::mix_hex( $hex, '#ffffff', 1 - $step * 0.05 );
        }
        return $out;
    }

    /** Darkens $hex toward black until it reads on $bg at the given contrast ratio. */
    public static function darken_to_contrast( $hex, $bg, $min = 4.5 ) {
        if ( ! preg_match( '/^#[0-9a-f]{6}$/i', (string) $hex ) ) {
            return '#111827';
        }
        $out = $hex;
        for ( $step = 0; $step <= 20 && self::contrast_ratio( $out, $bg ) < $min; $step++ ) {
            $out = self::mix_hex( $hex, '#000000', 1 - $step * 0.05 );
        }
        return $out;
    }

    public static function theme_style( $scheme ) {
        $p = self::theme_palette();
        if ( empty( $p ) ) {
            return '';
        }
        $css = '--ysp-accent:' . $p['accent'] . ';--ysp-accent-hover:' . $p['hover'] . ';--ysp-accent-soft:' . $p['soft'] . ';--ysp-wash:' . self::mix_hex( $p['accent'], '#ffffff', .05 ) . ';--sp-pink:' . $p['accent'] . ';--sp-pink-dark:' . $p['hover'] . ';--primary-color:' . $p['accent'] . ';--primary-hover:' . $p['hover'] . ';--y4-primary:' . $p['accent'] . ';--y4-primary-strong:' . $p['hover'] . ';--y4-primary-soft:' . $p['soft'] . ';';
        if ( 'dark' === $scheme ) {
            $css = '--ysp-accent:' . $p['accent'] . ';--ysp-accent-hover:' . $p['hover'] . ';--ysp-accent-soft:' . self::mix_hex( $p['accent'], '#1c1c1e', .22 ) . ';--ysp-wash:' . self::mix_hex( $p['accent'], '#1c1c1e', .1 ) . ';--sp-pink:' . $p['accent'] . ';--sp-pink-dark:' . $p['hover'] . ';--primary-color:' . $p['accent'] . ';--primary-hover:' . $p['hover'] . ';--y4-primary:' . $p['accent'] . ';--y4-primary-strong:' . $p['hover'] . ';--y4-primary-soft:' . $p['soft'] . ';';
        } elseif ( '' !== $p['canvas'] ) {
            $css .= '--ysp-canvas:' . $p['canvas'] . ';';
        }
        if ( 'dark' !== $scheme ) {
            $css .= '--ysp-accent-on-light:' . self::darken_to_contrast( $p['accent'], '#fce7f3', 4.6 ) . ';';
        }
        if ( 'dark' === $scheme ) {
            // Accent used as small text on the dark surfaces needs to be lighter than the button color.
            $css .= '--ysp-accent-on-dark:' . self::lighten_to_contrast( $p['accent'], self::mix_hex( $p['accent'], '#1c1c1e', .22 ), 4.8 ) . ';';
        }
        return $css . self::install_button_style( $p['accent'] );
    }

    // -- PWA: manifest + SW ------------------------------------------------

    public static function add_rewrite_rules() {
        add_rewrite_rule( '^yatoon-staff-manifest\.json$', 'index.php?yatoon_staff_pwa=manifest', 'top' );
        add_rewrite_rule( '^yatoon-staff-sw\.js$',         'index.php?yatoon_staff_pwa=sw',       'top' );
    }

    public static function add_query_vars( $vars ) {
        $vars[] = 'yatoon_staff_pwa';
        return $vars;
    }

    /**
     * Same trailing-slash guard the booking PWA needs, for the staff routes.
     *
     * redirect_canonical() treats the rewritten /yatoon-staff-sw.js as a page
     * and 301s it to /yatoon-staff-sw.js/; a Service Worker behind a redirect
     * is refused by the browser, so the staff app never installs offline.
     * Only requests our own rewrite matched are affected.
     */
    public static function prevent_canonical_redirect( $redirect_url ) {
        return get_query_var( 'yatoon_staff_pwa' ) ? false : $redirect_url;
    }

    public static function serve_pwa_files() {
        $type = get_query_var( 'yatoon_staff_pwa' );
        if ( ! $type ) {
            return;
        }
        $portal_url   = get_permalink( self::get_portal_page_id() ) ?: home_url( '/' );
        $portal_path  = wp_parse_url( $portal_url, PHP_URL_PATH );
        $portal_scope = trailingslashit( $portal_path ? $portal_path : '/' );

        if ( $type === 'manifest' ) {
            header( 'Content-Type: application/manifest+json; charset=utf-8' );
            $name  = sprintf( /* translators: %s: business name. */ __( '%s Staff', 'yatoon-booking-system' ), html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) );
            $color = get_option( 'yatoon_primary_color', '#ec4899' );
            echo wp_json_encode( array(
                'name'             => $name,
                'short_name'       => __( 'Staff', 'yatoon-booking-system' ),
                'description'      => __( 'View your appointments and manage bookings.', 'yatoon-booking-system' ),
                'start_url'        => $portal_url,
                'scope'            => $portal_scope,
                'display'          => 'standalone',
                'orientation'      => 'portrait',
                'background_color' => '#ffffff',
                'theme_color'      => $color,
                'lang'             => get_bloginfo( 'language' ),
                'icons'            => YATOON_PWA::get_manifest_icons(),
            ), JSON_UNESCAPED_SLASHES );
            exit;
        }

        if ( $type === 'sw' ) {
            header( 'Content-Type: application/javascript; charset=utf-8' );
            header( 'Cache-Control: no-cache, no-store, must-revalidate' );
            header( 'Service-Worker-Allowed: ' . $portal_scope );
            $sw_file = YATOON_PLUGIN_DIR . 'assets/js/sw-staff.js';
            if ( file_exists( $sw_file ) ) {
                global $wp_filesystem;
                if ( ! function_exists( 'WP_Filesystem' ) ) {
                    require_once ABSPATH . 'wp-admin/includes/file.php';
                }
                WP_Filesystem();
                if ( $wp_filesystem ) {
                    echo $wp_filesystem->get_contents( $sw_file ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Outputs trusted plugin service worker JavaScript.
                }
            }
            exit;
        }
    }

    /** Short id of this plugin build. The staff app compares it with the one it was loaded with. */
    public static function build_id() {
        return substr( md5( YATOON_VERSION . '|' . YATOON_INTERNAL_BUILD ), 0, 12 );
    }

    /** Lets an installed staff app ask whether a newer version of the plugin is live. */
    public static function ajax_build() {
        nocache_headers();
        wp_send_json_success( array( 'build' => self::build_id() ) );
    }

    /**
     * The staff app page must never come from a page cache or the browser's cache,
     * or an installed app keeps loading the old page and its old file links.
     */
    public static function no_cache_portal_page() {
        if ( ! is_singular() || ! self::is_portal_page() ) {
            return;
        }
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );
        }
        nocache_headers();
        header( 'X-LiteSpeed-Cache-Control: no-cache', true );
    }

    /** Public URL of the staff app page (home page when none exists). */
    public static function portal_url() {
        $page_id = self::get_portal_page_id();
        return $page_id ? (string) get_permalink( $page_id ) : home_url( '/' );
    }

    /**
     * Staff manifest / service worker URL. Pretty URLs need rewrite rules,
     * which sites on plain permalinks do not have, so those use the query
     * variable the rewrite rules map to.
     */
    public static function pwa_file_url( $type ) {
        $type = 'sw' === $type ? 'sw' : 'manifest';
        if ( get_option( 'permalink_structure' ) ) {
            return home_url( 'sw' === $type ? '/yatoon-staff-sw.js' : '/yatoon-staff-manifest.json' );
        }
        return add_query_arg( 'yatoon_staff_pwa', $type, home_url( '/' ) );
    }

    private static function get_portal_page_id() {
        global $wpdb;
        $candidates = array_merge( array( absint( get_option( 'yatoon_staff_portal_page_id', 0 ) ) ), array_reverse( (array) get_option( 'yatoon_staff_portal_seen_pages', array() ) ) );
        foreach ( array_unique( array_filter( array_map( 'absint', $candidates ) ) ) as $candidate ) {
            if ( 'publish' === get_post_status( $candidate ) ) { return $candidate; }
        }
        $ids = yatoon_db_get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT ID FROM {$wpdb->posts} WHERE post_status='publish' AND (post_content LIKE '%[yatoon_staff_portal%' OR post_content LIKE '%<!-- wp:yatoon/staff-portal%') ORDER BY ID ASC LIMIT 1"
        );
        return $ids[0] ?? 0;
    }
}
