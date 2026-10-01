<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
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
        self::render_portal_assets();
        ob_start();
        $portal_data = array(); // future: pass config
        include YATOON_PLUGIN_DIR . 'public/views/staff-portal.php';
        return ob_get_clean();
    }

    // -- Enqueue -----------------------------------------------------------

    public static function enqueue_assets() {
        global $post;
        $should_load = $post && (
            has_shortcode( $post->post_content, 'yatoon_staff_portal' )
            || ( function_exists( 'has_block' ) && has_block( 'yatoon/staff-portal', $post ) )
        );
        if ( ! $should_load ) { return;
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
        if ( $already_rendered ) { return;
        }
        $already_rendered = true;

        $min = ( ! defined( 'SCRIPT_DEBUG' ) || ! SCRIPT_DEBUG ) && file_exists( YATOON_PLUGIN_DIR . 'assets/css/staff-portal.min.css' ) ? '.min' : '';
        $portal_asset_version = YATOON_VERSION . '-staff-editor-2-booked-source-1';
        wp_enqueue_style( 'yatoon-staff-portal-css', YATOON_PLUGIN_URL . 'assets/css/staff-portal' . $min . '.css', array(), $portal_asset_version );
        wp_enqueue_style( 'yatoon-design-system', YATOON_PLUGIN_URL . 'assets/css/yatoon-design-system' . YATOON_ASSET_SUFFIX . '.css', array( 'yatoon-staff-portal-css' ), YATOON_VERSION );
        wp_enqueue_style( 'yatoon-color-schemes', YATOON_PLUGIN_URL . 'assets/css/yatoon-color-schemes' . YATOON_ASSET_SUFFIX . '.css', array( 'yatoon-design-system' ), YATOON_VERSION );

        $min_js = ( ! defined( 'SCRIPT_DEBUG' ) || ! SCRIPT_DEBUG ) && file_exists( YATOON_PLUGIN_DIR . 'assets/js/staff-portal.min.js' ) ? '.min' : '';
        wp_enqueue_script( 'yatoon-staff-portal-js', YATOON_PLUGIN_URL . 'assets/js/staff-portal' . $min_js . '.js', array( 'jquery' ), $portal_asset_version, true );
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
        $should_output = $post && (
            has_shortcode( $post->post_content, 'yatoon_staff_portal' )
            || ( function_exists( 'has_block' ) && has_block( 'yatoon/staff-portal', $post ) )
        );
        if ( ! $should_output ) { return;
        }

        $name     = esc_attr( sprintf( __( '%s Staff', 'yatoon-booking-system' ), get_bloginfo( 'name' ) ) );
        $color    = esc_attr( get_option( 'yatoon_primary_color', '#ec4899' ) );
        $manifest = esc_url( home_url( '/yatoon-staff-manifest.json' ) );
        $icon_192 = esc_url( YATOON_PLUGIN_URL . 'assets/images/pwa-icon-192.png' );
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
        if ( ! $type ) { return;
        }
        $portal_url   = get_permalink( self::get_portal_page_id() ) ?: home_url( '/' );
        $portal_path  = wp_parse_url( $portal_url, PHP_URL_PATH );
        $portal_scope = trailingslashit( $portal_path ? $portal_path : '/' );

        if ( $type === 'manifest' ) {
            header( 'Content-Type: application/manifest+json; charset=utf-8' );
            $name  = sprintf( __( '%s Staff', 'yatoon-booking-system' ), html_entity_decode( get_bloginfo( 'name' ), ENT_QUOTES, 'UTF-8' ) );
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
                'icons'            => array(
                    array( 'src' => YATOON_PLUGIN_URL . 'assets/images/pwa-icon-192.png', 'sizes' => '192x192', 'type' => 'image/png' ),
                    array( 'src' => YATOON_PLUGIN_URL . 'assets/images/pwa-icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable' ),
                ),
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

    private static function get_portal_page_id() {
        global $wpdb;
        $ids = yatoon_db_get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT ID FROM {$wpdb->posts} WHERE post_status='publish' AND post_content LIKE '%[yatoon_staff_portal]%' LIMIT 1"
        );
        return $ids[0] ?? 0;
    }
}
