<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Frontend reads custom plugin tables and registers local assets with the plugin version when available.
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Frontend {
    private static $instance;

    public function __construct() {
        self::$instance = $this;
        add_shortcode('yatoon_booking', array($this, 'booking_shortcode'));
        // Backward-compatible alias used by early Yatoon/Square installs.
        add_shortcode('square_booking', array($this, 'booking_shortcode'));
        add_shortcode('yatoon_catalog', array($this, 'catalog_shortcode'));
        add_shortcode('yatoon_gallery', array($this, 'gallery_shortcode'));
        add_action('template_redirect', array($this, 'protect_personalized_customer_pages'), 0);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_frontend_scripts'));
    }

    public static function get_instance() {
        return self::$instance;
    }

    /** Keep verified customer HTML private and start its session before output. */
    public function protect_personalized_customer_pages() {
        if ( is_admin() || wp_doing_ajax() || is_feed() || ! is_singular() ) {
            return;
        }
        $page_id = get_queried_object_id();
        $post = get_post( $page_id );
        $content = $post ? (string) $post->post_content : '';
        $saved_ids = array_filter( array_map( 'absint', array( get_option( 'yatoon_booking_page_id', 0 ), get_option( 'yatoon_portal_page_id', 0 ) ) ) );
        $is_customer_page = in_array( $page_id, $saved_ids, true )
            || has_shortcode( $content, 'yatoon_booking' )
            || has_shortcode( $content, 'square_booking' )
            || has_shortcode( $content, 'yatoon_customer_portal' );
        if ( ! $is_customer_page ) {
            $current_path = untrailingslashit( (string) wp_parse_url( get_permalink( $page_id ), PHP_URL_PATH ) );
            foreach ( array( get_option( 'yatoon_book_new_url', '' ), get_option( 'yatoon_portal_url', '' ) ) as $configured_url ) {
                $configured_path = untrailingslashit( (string) wp_parse_url( $configured_url, PHP_URL_PATH ) );
                if ( $configured_path !== '' && $configured_path === $current_path ) {
                    $is_customer_page = true;
                    break;
                }
            }
        }
        if ( ! $is_customer_page ) {
            return;
        }
        $this->mark_customer_page_dynamic();
        if ( class_exists( 'YATOON_Customer_Portal' ) && YATOON_Customer_Portal::get_instance() ) {
            YATOON_Customer_Portal::get_instance()->bootstrap_session();
        }
    }

    /** Mark a personalized response private for WordPress, LiteSpeed and CDNs. */
    public function mark_customer_page_dynamic() {
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            define( 'DONOTCACHEPAGE', true );
        }
        add_filter( 'litespeed_control_set_nocache', '__return_true' );
        if ( ! headers_sent() ) {
            nocache_headers();
            header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
            header( 'CDN-Cache-Control: no-store', true );
            header( 'Cloudflare-CDN-Cache-Control: no-store', true );
            header( 'X-LiteSpeed-Cache-Control: no-cache', true );
        }
    }

    /**
     * Preload service options so returning from Add More / Add Guest does not
     * depend on a fresh admin-ajax request before the customer can continue.
     */
    private function get_preloaded_service_options() {
        global $wpdb;

        $services_table = $wpdb->prefix . 'yatoon_services';
        $options_table  = $wpdb->prefix . 'yatoon_service_options';
        $preloaded      = array();

        $options_table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $options_table ) );
        $services_table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $services_table ) );
        if ( $options_table_exists !== $options_table || $services_table_exists !== $services_table ) {
            return $preloaded;
        }

        $services = $wpdb->get_results( "SELECT id, price, square_id, allow_design_upload FROM {$services_table}" );
        $base_prices = array();
        $square_to_service = array();
        $service_uploads = array();
        foreach ( (array) $services as $service ) {
            $service_id = intval( $service->id );
            $base_prices[ $service_id ] = floatval( $service->price );
            $service_uploads[ $service_id ] = ! empty( $service->allow_design_upload ) ? 1 : 0;
            $preloaded[ $service_id ] = array(
                'options'                     => array(),
                'base_price'                  => $base_prices[ $service_id ],
                'service_allow_design_upload' => $service_uploads[ $service_id ],
            );
            if ( ! empty( $service->square_id ) ) {
                $square_to_service[ (string) $service->square_id ] = $service_id;
            }
        }

        $options = $wpdb->get_results( "SELECT * FROM {$options_table} ORDER BY service_id ASC, sort_order ASC, id ASC" );
        foreach ( (array) $options as $option ) {
            $service_id  = intval( $option->service_id );
            $base_price  = isset( $base_prices[ $service_id ] ) ? $base_prices[ $service_id ] : 0;
            $linked_id   = null;
            $square_id   = isset( $option->square_id ) ? (string) $option->square_id : '';

            if ( $square_id !== '' && isset( $square_to_service[ $square_id ] ) ) {
                $linked_id = intval( $square_to_service[ $square_id ] );
            }

            if ( ! isset( $preloaded[ $service_id ] ) ) {
                $preloaded[ $service_id ] = array(
                    'options'                     => array(),
                    'base_price'                  => $base_price,
                    'service_allow_design_upload' => ! empty( $service_uploads[ $service_id ] ) ? 1 : 0,
                );
            }

            $option_allows_upload = ! empty( $service_uploads[ $service_id ] );
            if ( $linked_id && ! empty( $service_uploads[ $linked_id ] ) ) {
                $option_allows_upload = true;
            }

            $preloaded[ $service_id ]['options'][] = array(
                'id'               => intval( $option->id ),
                'service_id'       => $service_id,
                'square_id'        => $square_id,
                'square_version'   => isset( $option->square_version ) ? $option->square_version : null,
                'name'             => (string) $option->name,
                'description'      => isset( $option->description ) ? (string) $option->description : '',
                'duration_minutes' => intval( $option->duration_minutes ),
                'price_modifier'   => floatval( $option->price_modifier ),
                'is_required'      => intval( $option->is_required ),
                'group_name'       => isset( $option->group_name ) ? $option->group_name : '',
                'badge_label'      => isset( $option->badge_label ) ? (string) $option->badge_label : '',
                'sort_order'       => intval( $option->sort_order ),
                'absolute_price'   => ( isset( $option->group_name ) && $option->group_name === 'Add-on' ) ? floatval( $option->price_modifier ) : ( $base_price + floatval( $option->price_modifier ) ),
                'linked_service_id'=> $linked_id,
                'allow_design_upload' => $option_allows_upload ? 1 : 0,
            );
        }

        return $preloaded;
    }

    /**
     * Preload eligible staff from local tables. Time-slot availability still
     * stays real-time, but the staff chooser should not wait on a network call.
     */
    private function get_preloaded_service_staff() {
        global $wpdb;

        $services_table       = $wpdb->prefix . 'yatoon_services';
        $staff_table          = $wpdb->prefix . 'yatoon_staff';
        $staff_services_table = $wpdb->prefix . 'yatoon_staff_services';
        $preloaded            = array();

        $services_table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $services_table ) );
        $staff_table_exists    = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $staff_table ) );
        if ( $services_table_exists !== $services_table || $staff_table_exists !== $staff_table ) {
            return $preloaded;
        }

        $staff_rows = $wpdb->get_results( "SELECT * FROM {$staff_table} WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC" );
        $all_staff = array();
        $staff_by_id = array();
        foreach ( (array) $staff_rows as $staff ) {
            $row = array(
                'id'          => intval( $staff->id ),
                'name'        => (string) $staff->name,
                'bio'         => isset( $staff->bio ) ? (string) $staff->bio : '',
                'image_url'   => isset( $staff->image_url ) ? (string) $staff->image_url : '',
                'square_id'   => isset( $staff->square_id ) ? (string) $staff->square_id : '',
                'is_active'   => 1,
                'is_bookable' => 1,
            );
            $all_staff[] = $row;
            $staff_by_id[ intval( $staff->id ) ] = $row;
        }

        $assignments_by_service = array();
        $staff_services_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $staff_services_table ) );
        if ( $staff_services_exists === $staff_services_table ) {
            $assignments = $wpdb->get_results( "SELECT staff_id, service_id FROM {$staff_services_table}" );
            foreach ( (array) $assignments as $assignment ) {
                $service_id = intval( $assignment->service_id );
                $staff_id   = intval( $assignment->staff_id );
                if ( ! isset( $assignments_by_service[ $service_id ] ) ) {
                    $assignments_by_service[ $service_id ] = array();
                }
                if ( isset( $staff_by_id[ $staff_id ] ) ) {
                    $assignments_by_service[ $service_id ][] = $staff_by_id[ $staff_id ];
                }
            }
        }

        $service_ids = $wpdb->get_col( "SELECT id FROM {$services_table}" );
        foreach ( (array) $service_ids as $service_id_raw ) {
            $service_id = intval( $service_id_raw );
            $staff_list = ! empty( $assignments_by_service[ $service_id ] )
                ? array_values( $assignments_by_service[ $service_id ] )
                : $all_staff;

            if ( count( $staff_list ) >= 2 ) {
                array_unshift( $staff_list, array(
                    'id'           => 0,
                    'name'         => 'Any staff',
                    'bio'          => '',
                    'image_url'    => '',
                    'square_id'    => '',
                    'is_any_staff' => true,
                    'is_active'    => 1,
                    'is_bookable'  => 1,
                ) );
            }

            $preloaded[ $service_id ] = array( 'staff' => $staff_list );
        }

        return $preloaded;
    }

    /**
     * Enqueue frontend scripts
     */
    public function enqueue_frontend_scripts() {
        if (!is_singular() && !is_page()) {
            return;
        }

        global $post;
        if ( ! $post ) {
            return;
        }
        $surfaces_in_content = has_shortcode( $post->post_content, 'yatoon_booking' )
            || has_shortcode( $post->post_content, 'sbs_customer_portal' )
            || has_shortcode( $post->post_content, 'yatoon_customer_portal' )
            || ( function_exists( 'has_block' ) && (
                has_block( 'yatoon/booking', $post )
                || has_block( 'yatoon/customer-portal', $post )
            ) );
        if ( ! $surfaces_in_content ) {
            return;
        }

        $this->render_frontend_assets();
    }

    /**
     * Loads the booking form's CSS/JS. Split out from enqueue_frontend_scripts()
     * so it can also be called directly from booking_shortcode() and from the
     * customer portal's shortcode -- has_shortcode()/has_block() above can only
     * detect the literal shortcode text or a Gutenberg block comment in
     * post_content, but this same output can also come from an Elementor
     * widget (stored separately, not in post_content at all) or from
     * do_shortcode() called from a template. Calling this at the point the
     * shortcode actually renders guarantees the assets load regardless of how
     * it got there. Idempotent, so calling it more than once is harmless.
     */
    public function render_frontend_assets() {
        static $already_rendered = false;
        if ( $already_rendered ) {
            return;
        }
        $already_rendered = true;

        // Keep component files readable under SCRIPT_DEBUG. Production uses a
        // single cascade-preserving CSS bundle and a single interaction bundle.
        $is_debug = defined('SCRIPT_DEBUG') && SCRIPT_DEBUG;
        $min = $is_debug ? '' : '.min';
        $min_css = file_exists( SBS_PLUGIN_DIR . 'assets/css/frontend.min.css' ) ? $min : '';
        $min_js  = file_exists( SBS_PLUGIN_DIR . 'assets/js/frontend.min.js' ) ? $min : '';
        $category_min_js  = file_exists( SBS_PLUGIN_DIR . 'assets/js/yatoon-category-bar-423-path16.min.js' ) ? $min : '';
        $category_min_css = file_exists( SBS_PLUGIN_DIR . 'assets/css/yatoon-category-bar-423-path16.min.css' ) ? $min : '';

        $frontend_css_file = SBS_PLUGIN_DIR . 'assets/css/frontend' . $min_css . '.css';
        $frontend_js_file  = SBS_PLUGIN_DIR . 'assets/js/frontend' . $min_js . '.js';
        $bundle_css_suffix = is_rtl() ? '-rtl' : '';
        $bundle_css_file   = SBS_PLUGIN_DIR . 'assets/css/yatoon-booking-bundle.min' . $bundle_css_suffix . '.css';
        $category_bar_js_file  = SBS_PLUGIN_DIR . 'assets/js/yatoon-category-bar-423-path16' . $category_min_js . '.js';
        $category_bar_css_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-category-bar-423-path16' . $category_min_css . '.css';
        $apple_polish_file = SBS_PLUGIN_DIR . 'assets/css/apple-polish' . YATOON_ASSET_SUFFIX . '.css';
        $ui_polish_file    = SBS_PLUGIN_DIR . 'assets/css/yatoon-ui-polish' . YATOON_ASSET_SUFFIX . '.css';
        $frontend_css_ver  = file_exists($frontend_css_file) ? SBS_VERSION . '.' . filemtime($frontend_css_file) : SBS_VERSION;
        $bundle_css_ver    = file_exists($bundle_css_file) ? SBS_VERSION . '.' . filemtime($bundle_css_file) : SBS_VERSION;
        $frontend_js_ver   = file_exists($frontend_js_file) ? SBS_VERSION . '.' . filemtime($frontend_js_file) : SBS_VERSION;
        $category_bar_js_ver  = file_exists($category_bar_js_file) ? SBS_VERSION . '.423.' . filemtime($category_bar_js_file) : SBS_VERSION . '.423';
        $category_bar_css_ver = file_exists($category_bar_css_file) ? SBS_VERSION . '.423.' . filemtime($category_bar_css_file) : SBS_VERSION . '.423';
        $apple_polish_ver  = file_exists($apple_polish_file) ? SBS_VERSION . '.' . filemtime($apple_polish_file) : SBS_VERSION;
        $ui_polish_ver     = file_exists($ui_polish_file) ? SBS_VERSION . '.' . filemtime($ui_polish_file) : SBS_VERSION;

        $final_style_handle = 'yatoon-motion-polish';
        if ( ! $is_debug && file_exists( $bundle_css_file ) ) {
            // Every layout-affecting stylesheet must be present before first
            // paint. Loading visual "enhancements" after pointer intent caused
            // the booking form to render wide, then visibly shrink seconds later.
            wp_enqueue_style( 'sbs-frontend-css', SBS_PLUGIN_URL . 'assets/css/yatoon-booking-bundle.min' . $bundle_css_suffix . '.css', array(), $bundle_css_ver );
            $final_style_handle = 'sbs-frontend-css';
        } else {
            wp_enqueue_style('sbs-frontend-css', SBS_PLUGIN_URL . 'assets/css/frontend' . $min_css . '.css', array(), $frontend_css_ver);
            wp_enqueue_style('yatoon-apple-polish', SBS_PLUGIN_URL . 'assets/css/apple-polish' . YATOON_ASSET_SUFFIX . '.css', array('sbs-frontend-css'), $apple_polish_ver);
            wp_enqueue_style('yatoon-ui-polish', SBS_PLUGIN_URL . 'assets/css/yatoon-ui-polish' . YATOON_ASSET_SUFFIX . '.css', array('yatoon-apple-polish'), $ui_polish_ver);
            wp_enqueue_style('yatoon-design-system', SBS_PLUGIN_URL . 'assets/css/yatoon-design-system' . YATOON_ASSET_SUFFIX . '.css', array('yatoon-ui-polish'), SBS_VERSION);
            $motion_polish_ver = ( file_exists( SBS_PLUGIN_DIR . 'assets/css/yatoon-motion-polish' . $min . '.css' ) ) ? filemtime( SBS_PLUGIN_DIR . 'assets/css/yatoon-motion-polish' . $min . '.css' ) : YATOON_VERSION;
            wp_enqueue_style('yatoon-motion-polish', SBS_PLUGIN_URL . 'assets/css/yatoon-motion-polish' . $min . '.css', array('yatoon-design-system'), $motion_polish_ver);
            wp_enqueue_style('yatoon-category-bar-423', SBS_PLUGIN_URL . 'assets/css/yatoon-category-bar-423-path16' . $category_min_css . '.css', array('yatoon-motion-polish'), $category_bar_css_ver);
        }
        // Attach runtime fixes to the actual final stylesheet in each path so
        // no later component can undo them.
        wp_add_inline_style( $final_style_handle, yatoon_apple_polish_inline_css() );
        // Keep the Google control compact even when a theme/page builder applies
        // broad SVG rules. This is attached to the stylesheet that is actually
        // enqueued in both bundled production and SCRIPT_DEBUG modes.
        wp_add_inline_style( $final_style_handle, '
            @media(min-width:1600px){
                .sbs-booking-container{width:min(1660px,calc(100% - 48px))!important;max-width:min(1660px,calc(100vw - 48px))!important;font-size:16px!important}
                .sbs-booking-layout{grid-template-columns:minmax(0,1fr) minmax(330px,360px)!important;gap:32px!important}
                .sbs-booking-container :is(#sbs-main-title,.sbs-form-step>h3){font-size:26px!important;line-height:1.18!important}
                .sbs-booking-container :is(.sbs-service-name,.sbs-appt-type-title){font-size:16px!important;line-height:1.35!important}
                .sbs-booking-container :is(.sbs-service-details,.sbs-service-brief,.sbs-service-desc-wrap,.sbs-appt-type-sub,.sbs-summary-item span,.yatoon-ai-helper p,.yatoon-ai-privacy-note){font-size:14px!important;line-height:1.5!important}
                .sbs-booking-container :is(.sbs-appt-type-label,.sbs-summary-label){font-size:12px!important;line-height:1.35!important}
                .sbs-booking-container :is(.sbs-cat-tab,#sbs-cat-more-btn,.sbs-book-btn,.sbs-portal-manage-link,.sbs-portal-banner-signout){font-size:13px!important}
                .sbs-booking-container .yatoon-ai-helper-header strong{font-size:clamp(14px,var(--yatoon-ai-title-size,14px),22px)!important}
                .sbs-booking-container .yatoon-ai-helper textarea{font-size:15px!important;line-height:1.5!important}
                .sbs-booking-container .sbs-booking-sidebar>h3{font-size:20px!important;line-height:1.3!important}
            }
            .sbs-booking-container .sbs-portal-banner{display:flex!important;align-items:center!important;justify-content:space-between!important;flex-wrap:wrap!important;gap:18px!important;height:auto!important;min-height:0!important;max-height:none!important;margin:0 0 18px!important;padding:22px 20px!important;overflow:visible!important;box-sizing:border-box!important;border:1px solid #e3e7ee!important;border-radius:16px!important;background:#f8fafc!important;background:linear-gradient(135deg,#f8fafc,#fff)!important;box-shadow:0 8px 24px rgba(15,23,42,.05)!important}
            .sbs-booking-container .sbs-portal-banner[hidden]{display:none!important}
            .sbs-booking-container .sbs-portal-banner-copy{display:grid!important;flex:1 1 280px!important;min-height:0!important;gap:3px!important}
            .sbs-booking-container .sbs-portal-banner-text{color:#18202d!important;font-size:14px!important;font-weight:800!important;line-height:1.3!important}
            .sbs-booking-container .sbs-portal-banner-subtext{display:block!important;color:#667085!important;font-size:12px!important;line-height:1.45!important}
            .sbs-booking-container .sbs-google-signin{display:inline-flex!important;align-items:center!important;justify-content:center!important;gap:9px!important;min-height:40px!important;padding:5px 14px 5px 6px!important;border:1px solid #d9dde5!important;border-radius:10px!important;background:#fff!important;color:#3c4043!important;box-shadow:0 1px 2px rgba(15,23,42,.08)!important;font-size:14px!important;font-weight:650!important;line-height:1.2!important;text-decoration:none!important;white-space:nowrap!important}
            .sbs-booking-container .sbs-google-signin:hover{border-color:#c6cbd4!important;background:#fff!important;box-shadow:0 4px 12px rgba(15,23,42,.10)!important;color:#202124!important;transform:translateY(-1px)}
            .sbs-booking-container .sbs-portal-manage-link{display:inline-flex!important;align-items:center!important;justify-content:center!important;min-height:42px!important;padding:9px 16px!important;box-sizing:border-box!important;border:1px solid #f0b8d1!important;border-radius:11px!important;background:#fff5fa!important;color:#9d174d!important;box-shadow:0 3px 10px rgba(157,23,77,.08)!important;font-size:13px!important;font-weight:800!important;line-height:1.2!important;text-decoration:none!important;white-space:nowrap!important}
            .sbs-booking-container .sbs-portal-manage-link:hover{border-color:#e889b3!important;background:#fce7f3!important;color:#831843!important;box-shadow:0 6px 16px rgba(157,23,77,.13)!important;transform:translateY(-1px)}
            .sbs-booking-container .sbs-portal-banner-actions{display:flex!important;align-items:center!important;justify-content:flex-end!important;flex:0 1 auto!important;gap:10px!important;min-width:0!important}
            .sbs-booking-container .sbs-portal-banner-signout-form{display:block!important;flex:0 0 auto!important;margin:0!important;padding:0!important;background:none!important;border:0!important;box-shadow:none!important}
            .sbs-booking-container .sbs-portal-banner-signout-form input[type=hidden]{display:none!important}
            .sbs-booking-container .sbs-portal-banner-signout{display:inline-flex!important;align-items:center!important;justify-content:center!important;min-height:42px!important;margin:0!important;padding:9px 13px!important;box-sizing:border-box!important;border:1px solid #d8dee8!important;border-radius:11px!important;background:#fff!important;color:#475569!important;box-shadow:none!important;font:inherit!important;font-size:12px!important;font-weight:750!important;line-height:1.2!important;text-decoration:none!important;white-space:nowrap!important;cursor:pointer!important}
            .sbs-booking-container .sbs-portal-banner-signout:hover,.sbs-booking-container .sbs-portal-banner-signout:focus-visible{border-color:#94a3b8!important;background:#f8fafc!important;color:#0f172a!important;box-shadow:0 0 0 3px rgba(148,163,184,.18)!important;outline:0!important}
            .sbs-booking-container .sbs-google-signin-mark{display:grid!important;place-items:center!important;overflow:hidden!important;flex:0 0 26px!important;width:26px!important;height:26px!important;min-width:26px!important;max-width:26px!important;min-height:26px!important;max-height:26px!important;background:#fff!important}
            .sbs-booking-container .sbs-google-signin-mark svg{display:block!important;flex:none!important;width:16px!important;height:16px!important;min-width:16px!important;max-width:16px!important;min-height:16px!important;max-height:16px!important;inline-size:16px!important;block-size:16px!important}
            .sbs-booking-container .sbs-signin-options>a{display:flex!important;align-items:center!important;justify-content:center!important;gap:9px!important;text-align:center!important}
            .sbs-booking-container .sbs-signin-options>a:not(.sbs-apple-signin){width:100%!important;min-height:40px!important;margin:0!important;padding:7px 12px!important;box-sizing:border-box!important;border:1px solid #d7dee8!important;border-radius:10px!important;background:#fff!important;color:#374151!important;box-shadow:0 1px 2px rgba(15,23,42,.06)!important;font:inherit!important;font-size:13px!important;font-weight:700!important;line-height:1.2!important;text-decoration:none!important}
            .sbs-booking-container .sbs-signin-options>a:not(.sbs-apple-signin):hover,.sbs-booking-container .sbs-signin-options>a:not(.sbs-apple-signin):focus-visible{border-color:#f472b6!important;background:#fff7fb!important;color:#111827!important;box-shadow:0 0 0 3px rgba(244,114,182,.12)!important;outline:0!important}
            .sbs-booking-container .sbs-signin-options>a>.sbs-google-signin-mark,.sbs-booking-container .sbs-signin-options>a>.sbs-apple-signin-mark,.sbs-booking-container .sbs-signin-options>a>.sbs-facebook-signin-mark,.sbs-booking-container .sbs-signin-options>a>.sbs-code-signin-icon{position:static!important;inset:auto!important;margin:0!important}
            .sbs-booking-container .sbs-signin-options>a.sbs-code-signin{padding:7px 12px!important}
            .sbs-booking-container .sbs-signin-options>a.sbs-code-signin>span:last-child{display:inline!important;width:auto!important;margin:0!important;text-align:center!important}
            .sbs-booking-container .sbs-signin-menu>.sbs-signin-trigger{display:flex!important;align-items:center!important;justify-content:flex-start!important;gap:9px!important;width:100%!important;min-height:44px!important;margin:0!important;padding:7px 11px!important;box-sizing:border-box!important;border:1px solid #d7dee8!important;border-radius:11px!important;background:var(--sbs-signin-trigger-bg,#f8fafc)!important;color:var(--sbs-signin-trigger-text,#1f2937)!important;box-shadow:0 4px 12px rgba(15,23,42,.06)!important;font:inherit!important;font-size:13px!important;font-weight:750!important;line-height:1.2!important;text-align:left!important;text-transform:none!important;letter-spacing:normal!important;cursor:pointer!important;-webkit-appearance:none!important;appearance:none!important}
            .sbs-booking-container .sbs-signin-menu>.sbs-signin-trigger:hover,.sbs-booking-container .sbs-signin-menu>.sbs-signin-trigger:focus-visible,.sbs-booking-container .sbs-signin-menu.is-open>.sbs-signin-trigger{border-color:#f472b6!important;background:var(--sbs-signin-trigger-bg,#f8fafc)!important;color:var(--sbs-signin-trigger-text,#1f2937)!important;box-shadow:0 0 0 3px rgba(244,114,182,.14)!important;outline:0!important}
            .sbs-booking-container .sbs-signin-trigger-icon{display:grid!important;place-items:center!important;flex:0 0 30px!important;width:30px!important;height:30px!important;border-radius:9px!important;background:rgba(236,72,153,.1)!important;color:#db2777!important}
            .sbs-booking-container .sbs-signin-trigger-icon svg{display:block!important;width:20px!important;height:20px!important}
            .sbs-booking-container .sbs-signin-trigger-label{min-width:0!important;overflow:hidden!important;text-overflow:ellipsis!important;white-space:nowrap!important}
            .sbs-booking-container .sbs-signin-chevron{display:grid!important;place-items:center!important;flex:0 0 18px!important;margin-inline-start:auto!important;transition:transform .16s ease!important}
            .sbs-booking-container .sbs-signin-menu.is-open .sbs-signin-chevron{transform:rotate(180deg)!important}
            .sbs-booking-container .sbs-portal-banner .sbs-signin-menu{position:relative!important;z-index:10000!important;align-self:center!important;min-width:252px!important;overflow:visible!important}
            .sbs-booking-container .sbs-portal-banner .sbs-signin-menu>.sbs-signin-options{position:absolute!important;z-index:10001!important;top:calc(100% + 10px)!important;right:0!important;left:auto!important;display:grid!important;gap:8px!important;width:min(320px,calc(100vw - 36px))!important;margin:0!important;padding:12px!important;box-sizing:border-box!important;border:1px solid #dce2ea!important;border-radius:14px!important;background:var(--sbs-signin-panel-bg,#fff)!important;box-shadow:0 18px 48px rgba(15,23,42,.2)!important;color:#172033!important}
            .sbs-booking-container .sbs-signin-menu:not(.is-open)>.sbs-signin-options{display:none!important}
            .sbs-booking-container .sbs-signin-menu.is-open>.sbs-signin-options{display:grid!important}
            .sbs-booking-container .sbs-signin-optional-note{margin:9px 2px 0!important;color:#64748b!important;font-size:12px!important;font-weight:600!important;line-height:1.45!important;text-align:left!important}
            .sbs-booking-container .sbs-customer-form .sbs-form-group:first-child>.sbs-signin-menu-wide{margin:0 0 22px!important}
            .sbs-booking-container .yatoon-ai-helper-actions{display:grid!important;grid-template-columns:minmax(0,1fr)!important;align-items:stretch!important;gap:9px!important}
            .sbs-booking-container .yatoon-ai-helper-actions .sbs-btn{width:100%!important;max-width:none!important;white-space:normal!important}
            .sbs-booking-container #yatoon-ai-service-status{display:none!important;width:100%!important;box-sizing:border-box!important;margin:0!important;padding:9px 11px!important;border:1px solid #fed7aa!important;border-radius:9px!important;background:#fff7ed!important;color:#9a3412!important;font-size:13px!important;font-weight:650!important;line-height:1.4!important}
            .sbs-booking-container #yatoon-ai-service-status:not(:empty){display:block!important}
            @media(max-width:640px){.sbs-booking-container{padding-top:14px!important}.sbs-booking-container #sbs-progress-bar{scroll-margin-top:150px!important}.sbs-booking-container .sbs-customer-form .sbs-form-group:first-child>.sbs-signin-menu-wide{margin-bottom:26px!important}.sbs-booking-container .sbs-portal-banner{align-items:stretch!important;flex-direction:column!important;flex-wrap:nowrap!important;gap:18px!important;padding:17px 18px 20px!important}.sbs-booking-container .sbs-portal-banner-copy{flex:0 0 auto!important;width:100%!important;min-height:0!important}.sbs-booking-container .sbs-google-signin{flex:0 0 auto!important;width:100%!important;box-sizing:border-box!important}.sbs-booking-container .sbs-portal-banner-actions{display:grid!important;grid-template-columns:minmax(0,1fr) auto!important;width:100%!important}.sbs-booking-container .sbs-portal-manage-link{width:100%!important}.sbs-booking-container .sbs-portal-banner-signout{min-width:78px!important}.sbs-booking-container .sbs-portal-banner .sbs-signin-menu{width:100%!important;min-width:0!important}.sbs-booking-container .sbs-portal-banner .sbs-signin-menu>.sbs-signin-options{position:static!important;width:100%!important;margin-top:8px!important;box-shadow:0 8px 24px rgba(15,23,42,.12)!important}}
        ' );

        if ( ! $is_debug && file_exists( SBS_PLUGIN_DIR . 'assets/js/yatoon-booking-bundle.min.js' ) ) {
            $script_bundle = SBS_PLUGIN_DIR . 'assets/js/yatoon-booking-bundle.min.js';
            wp_enqueue_script( 'sbs-frontend-js', SBS_PLUGIN_URL . 'assets/js/yatoon-booking-bundle.min.js', array('jquery'), SBS_VERSION . '.' . filemtime( $script_bundle ), true );
        } else {
            wp_enqueue_script('yatoon-category-bar-423', SBS_PLUGIN_URL . 'assets/js/yatoon-category-bar-423-path16' . $category_min_js . '.js', array('jquery'), $category_bar_js_ver, true);
            wp_enqueue_script('sbs-frontend-js', SBS_PLUGIN_URL . 'assets/js/frontend' . $min_js . '.js', array('jquery', 'yatoon-category-bar-423'), $frontend_js_ver, true);
        }
        // Same handle in both branches, so one call covers the bundled and the
        // SCRIPT_DEBUG split path. Without this the booking flow -- which draws
        // essentially all of its copy from JS -- stayed English in every locale.
        yatoon_set_script_i18n( 'sbs-frontend-js' );
        // Cloudflare Turnstile's remote script is not enqueued in the free
        // WordPress.org-safe package; remote offloaded scripts fail plugin checks.

        // External phone assets are intentionally not loaded in this build.
        // Inject brand CSS variables
        $primary        = get_option('yatoon_primary_color',      '#ec4899');
        $price_color    = get_option('yatoon_price_color',        '#ec4899');
        $banner_bg      = get_option('yatoon_banner_bg_color',    '#fdf2f8');
        $banner_text    = get_option('yatoon_banner_text_color',  '#9d174d');
        $banner_btn     = get_option('yatoon_banner_btn_color',   '#ec4899');
        $textus_bg      = get_option('yatoon_textus_bg_color',    '#ec4899');
        $textus_text    = get_option('yatoon_textus_text_color',  '#ffffff');
        $secondary      = get_option('yatoon_secondary_color',    '#f9a8d4');
        $text           = get_option('yatoon_text_color',         '#1a1a1a');
        $accent         = get_option('yatoon_accent_color',       '#000000');
        $plugin_bg      = sanitize_hex_color(get_option('yatoon_plugin_page_bg_color', '#f5f5f7')) ?: '#f5f5f7';
        $plugin_card_bg = sanitize_hex_color(get_option('yatoon_plugin_card_bg_color', '#ffffff')) ?: '#ffffff';
        $readmore_color = get_option('sbs_readmore_color', get_option('yatoon_readmore_color', '#16a34a'));
        // NOTE: the Shape & Typography admin UI (settings.php) saves these
        // under sbs_button_radius/sbs_card_radius/sbs_font_family - the
        // yatoon_* names were legacy/unused option names nothing wrote to,
        // same class of mismatch already worked around below for
        // sbs_main_title_size.
        $btn_r          = intval(get_option('sbs_button_radius', get_option('yatoon_button_radius', 8)));
        $card_r         = intval(get_option('sbs_card_radius',   get_option('yatoon_card_radius',   12)));
        $font           = get_option('sbs_font_family', get_option('yatoon_font_family', 'system'));
        $heading_font   = get_option('sbs_heading_font', get_option('yatoon_heading_font', 'bebas'));
        $heading_color  = get_option('sbs_heading_color', get_option('yatoon_heading_color', '#ec4899'));
        $heading_size   = intval(get_option('sbs_heading_size', get_option('yatoon_heading_size', 32)));
        $main_title_sz  = intval(get_option('sbs_main_title_size', get_option('yatoon_main_title_size', 34)));
        $cat_tab_sz     = (float) get_option('sbs_cat_tab_size', get_option('yatoon_cat_tab_size', 15));
        $cat_tab_sz     = max(8, min(28, $cat_tab_sz));
        $cat_tab_mobile_sz = max(8, min(12, $cat_tab_sz));
        $booking_template = sanitize_key((string) get_option('yatoon_booking_template', 'beauty'));
        $template_palettes = array(
            'beauty' => array('#db2777', '#be185d', '#fce7f3', '#1a1a1a', '#db2777', '#db2777'),
            'clean'  => array('#2563eb', '#1d4ed8', '#eff6ff', '#111827', '#2563eb', '#111827'),
            'luxury' => array('#92722a', '#78591e', '#fdf8ee', '#1a1109', '#92722a', '#92722a'),
        );
        if (isset($template_palettes[ $booking_template ])) {
            list($primary, $secondary, $banner_bg, $text, $price_color, $heading_color) = $template_palettes[ $booking_template ];
            $banner_text    = $booking_template === 'luxury' ? '#5c4414' : ( $booking_template === 'clean' ? '#1e40af' : '#9d174d' );
            $banner_btn     = $primary;
            $textus_bg      = $primary;
            $readmore_color = get_option('sbs_readmore_color', get_option('yatoon_readmore_color', $primary));
            $heading_color  = get_option('sbs_heading_color', get_option('yatoon_heading_color', $heading_color));
        }

        // -- Button fonts (per-button, falls back to shared sbs_btn_font) --------
        $btn_font_key        = get_option('yatoon_btn_font',          'system');
        $add_btn_font_key    = get_option('yatoon_add_btn_font',      $btn_font_key);
        $back_btn_font_key   = get_option('yatoon_back_btn_font',     $btn_font_key);
        $cont_btn_font_key   = get_option('sbs_continue_btn_font', $btn_font_key);
        $more_btn_font_key   = get_option('sbs_addmore_btn_font',  $btn_font_key);
        $more2_btn_font_key  = get_option('sbs_addmore2_btn_font', $btn_font_key);
        $more3_btn_font_key  = get_option('sbs_addmore3_btn_font', $btn_font_key);
        $conf_btn_font_key   = get_option('sbs_confirm_btn_font',  $btn_font_key);

        // -- Per-button settings ----------------------------------------------
        $add_btn_label    = get_option('yatoon_add_btn_label',          'Add');
        $add_btn_size     = intval(get_option('yatoon_add_btn_size',    14));
        $add_btn_color    = get_option('yatoon_add_btn_text_color',     '#ffffff');
        $add_btn_bg       = get_option('yatoon_add_btn_bg_color',       '#ec4899');

        $back_btn_label   = get_option('yatoon_back_btn_label',         'Back');
        $back_btn_size    = intval(get_option('yatoon_back_btn_size',   14));
        $back_btn_color   = get_option('yatoon_back_btn_text_color',    '#374151');
        $back_btn_bg      = get_option('yatoon_back_btn_bg_color',      '#f3f4f6');

        $cont_btn_label   = get_option('sbs_continue_btn_label',     'Continue');
        $cont_btn_size    = intval(get_option('sbs_continue_btn_size', 15));
        $cont_btn_color   = get_option('sbs_continue_btn_text_color', '#ffffff');
        $cont_btn_bg      = get_option('sbs_continue_btn_bg_color',   '#008a00');

        $more_btn_label   = get_option('sbs_addmore_btn_label',      'Add Another Appointment');
        $more_btn_size    = intval(get_option('sbs_addmore_btn_size', 14));
        $more_btn_color   = get_option('sbs_addmore_btn_text_color',  '#ffffff');
        $more_btn_bg      = get_option('sbs_addmore_btn_bg_color',    '#ec4899');

        $more2_btn_label  = get_option('sbs_addmore2_btn_label',      '+ Add More Services');
        $more2_btn_size   = intval(get_option('sbs_addmore2_btn_size', 16));
        $more2_btn_color  = get_option('sbs_addmore2_btn_text_color',  '#ffffff');
        $more2_btn_bg     = get_option('sbs_addmore2_btn_bg_color',    '#e00000');

        $more3_btn_label  = get_option('sbs_addmore3_btn_label',      '+ Add More Services');
        $more3_btn_size   = intval(get_option('sbs_addmore3_btn_size', 13));
        $more3_btn_color  = get_option('sbs_addmore3_btn_text_color',  '#ffffff');
        $more3_btn_bg     = get_option('sbs_addmore3_btn_bg_color',    '#e00000');

        $add_for_person_btn_label  = get_option('sbs_add_for_person_btn_label',      '+ Add Service for');
        if (trim($add_for_person_btn_label) === '+ Add Service for') {
            $add_for_person_btn_label = 'Add service for';
        }
        $add_for_person_btn_size   = intval(get_option('sbs_add_for_person_btn_size', 12));
        $add_for_person_btn_color  = get_option('sbs_add_for_person_btn_text_color',  '#ffffff');
        $add_for_person_btn_bg     = get_option('sbs_add_for_person_btn_bg_color',    '#16a34a');
        $add_for_person_btn_radius = intval(get_option('sbs_add_for_person_btn_radius', 20));

        $add_guest_btn_label  = get_option('sbs_add_guest_btn_label',      '+ Add Guest Together');
        if (in_array(trim($add_guest_btn_label), array('+ Add Guest', '+ Add Guest Together'), true)) {
            $add_guest_btn_label = 'Add guest together';
        }
        $add_guest_btn_size   = intval(get_option('sbs_add_guest_btn_size', 12));
        $add_guest_btn_color  = get_option('sbs_add_guest_btn_text_color',  '#16a34a');
        $add_guest_btn_bg     = get_option('sbs_add_guest_btn_bg_color',    '#f0fdf4');
        $add_guest_btn_radius = intval(get_option('sbs_add_guest_btn_radius', 20));
        $max_guests_together  = max(0, min(10, intval(get_option('yatoon_max_guests_together', 2))));

        $conf_btn_label   = get_option('sbs_confirm_btn_label',      'Confirm All Bookings');
        $conf_btn_size    = intval(get_option('sbs_confirm_btn_size', 15));
        $conf_btn_color   = get_option('sbs_confirm_btn_text_color',  '#ffffff');
        $conf_btn_bg      = get_option('sbs_confirm_btn_bg_color',    '#16a34a');

        $conf_single_btn_label = get_option('sbs_confirm_single_btn_label', 'Confirm Booking');
        $conf_single_btn_size  = intval(get_option('sbs_confirm_single_btn_size', 15));
        $conf_single_btn_color = get_option('sbs_confirm_single_btn_text_color',  '#ffffff');
        $conf_single_btn_bg    = get_option('sbs_confirm_single_btn_bg_color',    '#16a34a');

        // Per-button border radius
        $add_btn_radius          = intval(get_option('yatoon_add_btn_radius',          20));
        $back_btn_radius         = intval(get_option('yatoon_back_btn_radius',         20));
        $cont_btn_radius         = intval(get_option('sbs_continue_btn_radius',     20));
        $more_btn_radius         = intval(get_option('sbs_addmore_btn_radius',      20));
        $more2_btn_radius        = intval(get_option('sbs_addmore2_btn_radius',     20));
        $more3_btn_radius        = intval(get_option('sbs_addmore3_btn_radius',     20));
        $conf_btn_radius         = intval(get_option('sbs_confirm_btn_radius',      20));
        $conf_single_btn_radius  = intval(get_option('sbs_confirm_single_btn_radius', 20));

        // -- Google Fonts map (body + heading + button) -----------------------
        $all_gfonts = array(
            'system'       => array(null,                null),
            'inter'        => array('Inter',             'Inter:wght@400;500;600;700'),
            'poppins'      => array('Poppins',           'Poppins:wght@400;500;600;700'),
            'roboto'       => array('Roboto',            'Roboto:wght@400;500;700'),
            'montserrat'   => array('Montserrat',        'Montserrat:wght@400;500;600;700'),
            'lato'         => array('Lato',              'Lato:wght@400;700'),
            'playfair'     => array('Playfair Display',  'Playfair+Display:wght@400;700'),
            'bebas'        => array('Bebas Neue',        'Bebas+Neue'),
            'anton'        => array('Anton',             'Anton'),
            'black_han'    => array('Black Han Sans',    'Black+Han+Sans'),
            'boogaloo'     => array('Boogaloo',          'Boogaloo'),
            'archivo_black'=> array('Archivo Black',     'Archivo+Black'),
            'oswald'       => array('Oswald',            'Oswald:wght@400;600;700'),
            'exo'          => array('Exo 2',             'Exo+2:wght@400;700;900'),
            'playfair_h'   => array('Playfair Display',  'Playfair+Display:wght@700;900'),
            'nunito'       => array('Nunito',            'Nunito:wght@400;600;700'),
            'raleway'      => array('Raleway',           'Raleway:wght@400;600;700'),
            'ubuntu'       => array('Ubuntu',            'Ubuntu:wght@400;500;700'),
        );

        // Body font
        $font_stack  = 'system-ui, -apple-system, sans-serif';
        $font_import = '';
        $load_google_fonts = get_option('yatoon_load_google_fonts', '1') === '1';
        if ($load_google_fonts && isset($all_gfonts[ $font ]) && $all_gfonts[ $font ][0]) {
            $font_stack  = "'" . $all_gfonts[ $font ][0] . "', sans-serif";
            $font_import = "@import url('https://fonts.googleapis.com/css2?family=" . $all_gfonts[ $font ][1] . "&display=swap');";
        }

        // Heading font
        $hfont_stack  = "'Bebas Neue', sans-serif";
        $hfont_import = $load_google_fonts ? "@import url('https://fonts.googleapis.com/css2?family=Bebas+Neue&display=swap');" : '';
        if (isset($all_gfonts[ $heading_font ])) {
            if ($load_google_fonts && $all_gfonts[ $heading_font ][0]) {
                $hfont_stack  = "'" . $all_gfonts[ $heading_font ][0] . "', sans-serif";
                $hfont_import = "@import url('https://fonts.googleapis.com/css2?family=" . $all_gfonts[ $heading_font ][1] . "&display=swap');";
            } else {
                $hfont_stack  = 'system-ui, -apple-system, sans-serif';
                $hfont_import = '';
            }
        }

        // -- Resolve font stack for each button separately -------------------
        function yatoon_resolve_font( $key, &$all_gfonts, $load_google_fonts = true ) {
            if ($load_google_fonts && isset($all_gfonts[ $key ]) && $all_gfonts[ $key ][0]) {
                return array(
                    "'" . $all_gfonts[ $key ][0] . "', sans-serif",
                    "@import url('https://fonts.googleapis.com/css2?family=" . $all_gfonts[ $key ][1] . "&display=swap');",
                );
            }
            return array('inherit', '');
        }
        list($add_btn_font_stack,  $add_btn_font_import)  = yatoon_resolve_font($add_btn_font_key,  $all_gfonts, $load_google_fonts);
        list($back_btn_font_stack, $back_btn_font_import) = yatoon_resolve_font($back_btn_font_key, $all_gfonts, $load_google_fonts);
        list($cont_btn_font_stack, $cont_btn_font_import) = yatoon_resolve_font($cont_btn_font_key, $all_gfonts, $load_google_fonts);
        list($more_btn_font_stack, $more_btn_font_import) = yatoon_resolve_font($more_btn_font_key, $all_gfonts, $load_google_fonts);
        list($more2_btn_font_stack, $more2_btn_font_import) = yatoon_resolve_font($more2_btn_font_key, $all_gfonts, $load_google_fonts);
        list($more3_btn_font_stack, $more3_btn_font_import) = yatoon_resolve_font($more3_btn_font_key, $all_gfonts, $load_google_fonts);
        list($conf_btn_font_stack, $conf_btn_font_import) = yatoon_resolve_font($conf_btn_font_key, $all_gfonts, $load_google_fonts);

        // Collect the unique Google Fonts families actually needed across body,
        // heading, and all per-button font pickers, then load them as ONE
        // combined stylesheet via wp_enqueue_style instead of up to 9 separate
        // CSS @import statements. @import is sequential and render-blocking -
        // the browser has to fetch and parse the stylesheet containing it
        // before it can even start the next font fetch. A single <link> lets
        // the browser discover and fetch fonts in parallel, much earlier.
        $font_keys_needed = array_unique(array_filter(array(
            $font, $heading_font,
            $add_btn_font_key, $back_btn_font_key, $cont_btn_font_key,
            $more_btn_font_key, $more2_btn_font_key, $more3_btn_font_key, $conf_btn_font_key,
        )));
        $font_families_needed = array();
        if ( $load_google_fonts ) {
            foreach ( $font_keys_needed as $fk ) {
                if ( isset( $all_gfonts[ $fk ] ) && $all_gfonts[ $fk ][1] ) {
                    $font_families_needed[] = $all_gfonts[ $fk ][1];
                }
            }
            $font_families_needed = array_unique( $font_families_needed );
        }
        if ( ! empty( $font_families_needed ) ) {
            // Google Fonts CSS2 API accepts repeated family= params in one
            // request, e.g. ?family=Inter:wght@400;700&family=Bebas+Neue
            $gfonts_url = 'https://fonts.googleapis.com/css2?' . implode( '&', array_map(
                function ( $fam ) {
 return 'family=' . str_replace( '%2B', '+', rawurlencode( $fam ) ); },
                $font_families_needed
            ) ) . '&display=swap';
            wp_enqueue_style( 'yatoon-google-fonts', $gfonts_url, array(), null );
            add_filter( 'wp_resource_hints', function ( $urls, $relation_type ) {
                if ( 'preconnect' === $relation_type ) {
                    $urls[] = array( 'href' => 'https://fonts.googleapis.com', 'crossorigin' => 'anonymous' );
                    $urls[] = array( 'href' => 'https://fonts.gstatic.com', 'crossorigin' => 'anonymous' );
                }
                return $urls;
            }, 10, 2 );
        }

        // These now stay empty - fonts load via the single stylesheet above,
        // not via @import inside $custom_css. Kept as variables (rather than
        // removed outright) so the rest of this method below doesn't need to
        // change at all.
        $all_imports = '';

        $custom_css = "
        {$all_imports}
        :root {
            /* --primary-* mirrors --sbs-primary/secondary/light below so the
               base .sbs-booking-container styles (and anything not wrapped
               in a .yatoon-template-beauty/clean/luxury class) always follow
               the merchant's actual configured color instead of the static
               CSS default. The .yatoon-template-* classes further down still
               set their own --primary-* too (higher specificity, so they
               keep winning for the three named templates) - this line is
               what makes the *base* value correct for everything else. The
               structural --apple-ink/--apple-surface neutrals are untouched
               and stay black/white as designed. */
            --primary-color:       {$primary};
            --primary-hover:       {$secondary};
            --primary-light:       {$banner_bg};
            --primary-bg:          color-mix(in srgb, {$primary} 4%, transparent);
            --sbs-primary:          {$primary};
            --sbs-secondary:        {$secondary};
            --sbs-text:             {$text};
            --sbs-accent:           {$accent};
            --sbs-plugin-bg:        {$plugin_bg};
            --sbs-plugin-card-bg:   {$plugin_card_bg};
            --sbs-readmore:         {$readmore_color};
            --sbs-btn-radius:       {$btn_r}px;
            --sbs-card-radius:      {$card_r}px;
            --sbs-font:             {$font_stack};
            --sbs-hfont:            {$hfont_stack};
            --sbs-heading-color:    {$heading_color};
            --sbs-heading-size:     {$heading_size}px;
            --sbs-main-title-sz:    {$main_title_sz}px;
            --sbs-cat-tab-sz:       clamp(8px, calc(-7.35px + 4.5vw), {$cat_tab_sz}px);
            --sbs-price-color:      {$price_color};
            --sbs-banner-bg:        {$banner_bg};
            --sbs-banner-text:      {$banner_text};
            --sbs-banner-btn:       {$banner_btn};
            --sbs-textus-bg:        {$textus_bg};
            --sbs-textus-text:      {$textus_text};
        }
        .sbs-booking-container { font-family: var(--sbs-font); color: var(--sbs-text); }
        /* Price color */
        .sbs-service-price, .sbs-option-price { color: var(--sbs-price-color) !important; }
        /* Text Us button */
        #sbs-text-us-btn { background: var(--sbs-textus-bg) !important; color: var(--sbs-textus-text) !important; box-shadow: 0 4px 16px color-mix(in srgb, var(--sbs-textus-bg) 40%, transparent) !important; }
        .sbs-service-item.selected, .sbs-option-item.selected { border-color: var(--sbs-primary); }
        .sbs-prog-step.active { background: var(--sbs-primary); }
        .sbs-cart-bar { border-top: 3px solid var(--sbs-primary); }

        /* Category section titles */
        .sbs-category-title {
            font-family: var(--sbs-hfont) !important;
            color: var(--sbs-heading-color) !important;
            font-size: var(--sbs-heading-size) !important;
            font-weight: 900 !important;
            letter-spacing: .03em;
            text-shadow: 2px 2px 0px rgba(0,0,0,.12), 3px 3px 6px rgba(0,0,0,.10);
        }
        /* Book Your Appointment main title */
        .sbs-page-title, #sbs-main-title, #sbs-add-more-title {
            font-size: var(--sbs-main-title-sz) !important;
            font-weight: 800 !important;
        }
        /* Category tabs */
        .sbs-cat-tab {
            font-size: var(--sbs-cat-tab-sz);
            font-weight: 600 !important;
        }
        @media (max-width: 782px) {
            .sbs-category-tabs-wrap,
            body.sbs-booking-immersive .sbs-category-tabs-wrap {
                position: static !important;
                top: auto !important;
                z-index: auto !important;
                margin: 0 0 4px !important;
                padding: 0 0 4px !important;
                overflow: visible !important;
                background: transparent !important;
                backdrop-filter: none !important;
            }
            .sbs-category-tabs,
            body.sbs-booking-immersive .sbs-category-tabs {
                display: flex !important;
                gap: 7px !important;
                max-width: 100% !important;
                padding: 0 2px 4px !important;
                overflow-x: auto !important;
                overflow-y: hidden !important;
                scroll-padding-left: 2px !important;
                -webkit-overflow-scrolling: touch;
            }
            .sbs-cat-tab,
            .sbs-category-tab,
            body.sbs-booking-immersive .sbs-cat-tab {
                flex: 0 0 auto !important;
                min-height: 36px !important;
                max-width: 142px !important;
                padding: 8px 10px !important;
                font-size: {$cat_tab_mobile_sz}px !important;
                line-height: 1.05 !important;
                letter-spacing: 0 !important;
                white-space: nowrap !important;
                overflow: hidden !important;
                text-overflow: ellipsis !important;
            }
            .sbs-cat-tab.active,
            .sbs-category-tab.active,
            body.sbs-booking-immersive .sbs-cat-tab.active {
                max-width: 156px !important;
            }
            .sbs-cat-more-btn,
            #sbs-cat-more-btn,
            body.sbs-booking-immersive #sbs-cat-more-btn {
                max-width: 94px !important;
            }
        }
        ";

        // Per-button dedicated overrides (Button Labels, Fonts & Colours admin
        // panel) - split out from $custom_css on purpose. Several later-loaded
        // stylesheets (apple-polish.css, yatoon-ui-polish.css) each carry their
        // own global "button skin" rules with !important on background/color/
        // border-radius for these same classes, tied to the separate "Primary
        // Action Buttons" setting or older skin variables. Because $custom_css
        // is attached to 'sbs-frontend-css' (loads before those files), the
        // dedicated per-button settings below were always losing to whichever
        // global skin rule happened to load last - not a caching issue, a
        // real specificity/order conflict. Attaching this block to the
        // last-loaded stylesheet instead ('yatoon-motion-polish') makes these
        // dedicated settings the true final word, without having to hunt down
        // and edit every competing rule in those other files.
        $btn_overrides_css = "
        /* ADD / service button */
        .sbs-book-btn {
            background: {$add_btn_bg} !important;
            color: {$add_btn_color} !important;
            font-size: {$add_btn_size}px !important;
            font-family: {$add_btn_font_stack} !important;
            border-radius: {$add_btn_radius}px !important;
        }
        /* Back button */
        .sbs-btn-back {
            background: {$back_btn_bg} !important;
            color: {$back_btn_color} !important;
            font-size: {$back_btn_size}px !important;
            font-family: {$back_btn_font_stack} !important;
            border-radius: {$back_btn_radius}px !important;
        }
        /* Continue button */
        .sbs-btn-next {
            background: {$cont_btn_bg} !important;
            color: {$cont_btn_color} !important;
            font-size: {$cont_btn_size}px !important;
            font-family: {$cont_btn_font_stack} !important;
            border-radius: {$cont_btn_radius}px !important;
        }
        /* Add More Services button (Step 5 Review page) */
        .sbs-btn-add-more {
            background: {$more_btn_bg} !important;
            color: {$more_btn_color} !important;
            font-size: {$more_btn_size}px !important;
            font-family: {$more_btn_font_stack} !important;
            border-radius: {$more_btn_radius}px !important;
            flex: 0 0 auto !important;
        }
        /* Add More Services - calendar bottom nav bar (next to Back)*/
        .sbs-navigation-buttons .sbs-btn-add-more-calendar {
            background: {$more2_btn_bg} !important;
            color: {$more2_btn_color} !important;
            font-size: {$more2_btn_size}px !important;
            font-family: {$more2_btn_font_stack} !important;
            border-radius: {$more2_btn_radius}px !important;
            flex: 1 !important;
        }
        /* Add More Services - calendar top green banner right button */
        #sbs-pending-services-banner .sbs-btn-add-more-banner {
            background: {$more3_btn_bg} !important;
            color: {$more3_btn_color} !important;
            font-size: {$more3_btn_size}px !important;
            font-family: {$more3_btn_font_stack} !important;
            border-radius: {$more3_btn_radius}px !important;
            flex: 0 0 auto !important;
            padding: 6px 14px !important;
        }
        /* Add Service for Person buttons */
        #sbs-pending-services-banner .sbs-add-service-for-person {
            background: {$add_for_person_btn_bg} !important;
            color: {$add_for_person_btn_color} !important;
            font-size: {$add_for_person_btn_size}px !important;
            border-radius: {$add_for_person_btn_radius}px !important;
            flex: 0 0 auto !important;
            padding: 6px 12px !important;
        }
        /* Add Guest button */
        #sbs-banner-add-guest {
            background: {$add_guest_btn_bg} !important;
            color: {$add_guest_btn_color} !important;
            font-size: {$add_guest_btn_size}px !important;
            border: 1.5px solid {$add_guest_btn_color} !important;
            border-radius: {$add_guest_btn_radius}px !important;
            flex: 0 0 auto !important;
            padding: 6px 12px !important;
        }
        /* Confirm / Submit button */
        .sbs-btn-submit {
            background: {$conf_btn_bg} !important;
            color: {$conf_btn_color} !important;
            font-size: {$conf_btn_size}px !important;
            font-family: {$conf_btn_font_stack} !important;
            border-radius: {$conf_btn_radius}px !important;
        }
        .sbs-btn-submit.sbs-btn-single {
            background: {$conf_single_btn_bg} !important;
            color: {$conf_single_btn_color} !important;
            font-size: {$conf_single_btn_size}px !important;
            border-radius: {$conf_single_btn_radius}px !important;
        }
        .sbs-btn-back:hover, .sbs-btn-next:hover, .sbs-btn-add-more:hover,
        .sbs-btn-add-more-calendar:hover, .sbs-btn-add-more-banner:hover,
        .sbs-btn-submit:hover, .sbs-book-btn:hover { filter: brightness(0.92); }
        ";

        wp_add_inline_style('sbs-frontend-css', $custom_css);
        wp_add_inline_style( $final_style_handle, $btn_overrides_css );

        // Button labels for JS rendering
        $btn_labels = array(
            'add'            => sanitize_text_field($add_btn_label)  ?: 'Add',
            'back'           => sanitize_text_field($back_btn_label) ?: 'Back',
            'cont'           => sanitize_text_field($cont_btn_label) ?: 'Continue',
            'more'           => sanitize_text_field($more_btn_label) ?: '+ Add More Services',
            'more2'          => sanitize_text_field($more2_btn_label) ?: '+ Add More Services',
            'more3'          => sanitize_text_field($more3_btn_label) ?: '+ Add More Services',
            'add_for_person' => sanitize_text_field($add_for_person_btn_label) ?: 'Add service for',
            'add_guest'      => sanitize_text_field($add_guest_btn_label) ?: 'Add guest together',
            'confirm'        => sanitize_text_field($conf_btn_label) ?: 'Confirm All Bookings',
            'confirm_single' => sanitize_text_field($conf_single_btn_label) ?: 'Confirm Booking',
        );

        // Get logged-in user's display name/initial for the guest review screen
        $current_user      = wp_get_current_user();
        $client_name       = $current_user && $current_user->ID ? $current_user->display_name : '';
        $client_initial    = $client_name ? strtoupper( substr( $client_name, 0, 1 ) ) : 'Y';

        $booking_timezone = yatoon_timezone();
        $deposit_active = yatoon_is_pro()
                          && get_option('yatoon_deposit_enabled', '0') === '1'
                          && get_option('yatoon_deposit_gateway', 'stripe') === 'stripe'
                          && !( class_exists( 'Yatoon_Square_Payments' ) && Yatoon_Square_Payments::is_enabled() )
                          && !empty(get_option('yatoon_deposit_stripe_key', ''))
                          && !empty(YATOON_Crypto::get_option('yatoon_deposit_stripe_secret', ''));
        $paypal_active = yatoon_is_pro()
                         && class_exists('Yatoon_PayPal')
                         && !( class_exists('Yatoon_Square_Payments') && Yatoon_Square_Payments::is_enabled() )
                         && Yatoon_PayPal::is_enabled();
        $square_payments_active = yatoon_is_pro()
                                  && class_exists('Yatoon_Square_Payments')
                                  && Yatoon_Square_Payments::is_enabled();
        $paypal_sdk = $paypal_active ? add_query_arg(array(
            'client-id'  => get_option('yatoon_paypal_client_id', ''),
            'currency'   => strtoupper(sanitize_key(get_option('yatoon_currency', 'USD'))),
            'components' => 'buttons',
            'intent'     => 'capture',
        ), 'https://www.paypal.com/sdk/js') : '';
        $square_sdk = $square_payments_active
            ? ( get_option('yatoon_square_environment', 'production') === 'sandbox'
                ? 'https://sandbox.web.squarecdn.com/v1/square.js'
                : 'https://web.squarecdn.com/v1/square.js' )
            : '';
        wp_localize_script('sbs-frontend-js', 'yatoonData', array(
            'ajax_url'          => admin_url('admin-ajax.php'),
            'nonce'             => wp_create_nonce('yatoon_frontend_nonce'),
            'turnstileEnabled'  => get_option('yatoon_turnstile_enabled', '0') === '1' && !empty(get_option('yatoon_turnstile_site_key')),
            'turnstileSiteKey'  => get_option('yatoon_turnstile_site_key', ''),
            'siteTimezone'      => $booking_timezone->getName(),
            // 4.4.3: tax so the summary can show what the customer will
            // actually be charged. Without this the panel showed the net price
            // while the server stored the gross one -- on a tax-exclusive shop
            // the customer confirmed $25.00 and was billed $27.50, directly
            // under a "Review your total before confirming" promise.
            'tax'               => array(
                'enabled'   => class_exists( 'YATOON_Tax' ) && YATOON_Tax::is_enabled(),
                'rate'      => class_exists( 'YATOON_Tax' ) ? YATOON_Tax::default_rate() : 0,
                'inclusive' => class_exists( 'YATOON_Tax' ) && YATOON_Tax::prices_include_tax(),
                'label'     => class_exists( 'YATOON_Tax' ) ? YATOON_Tax::label() : __( 'Tax', 'yatoon-booking-system' ),
            ),
            // 4.4.3: minutes east of UTC for the SALON's timezone, right now.
            //
            // The date picker used to derive "today" from the visitor's own
            // clock, so a customer in a different timezone from the salon saw
            // the wrong day pre-selected -- and on a UTC+8 salon viewed from
            // the US, the landing state was an immediate "this date has
            // already passed". The calendar being sold belongs to the salon,
            // so the salon's clock decides what "today" is.
            //
            // Sent as an offset rather than relying on siteTimezone because a
            // site configured with a raw UTC offset has no Olson name for the
            // browser to resolve. Computed server-side so DST is already
            // applied for the current moment.
            'siteUtcOffsetMin'  => (int) round( $booking_timezone->getOffset( new DateTime( 'now', new DateTimeZone( 'UTC' ) ) ) / 60 ),
            'locationId'        => '',
            'clientName'        => sanitize_text_field( $client_name ),
            'clientInitial'     => sanitize_text_field( $client_initial ),
            'btnLabels'         => $btn_labels,
            'portalUrl'         => esc_url_raw(get_option('yatoon_portal_url', '')),
            'portalLabel'       => sanitize_text_field(get_option('yatoon_portal_label', 'My Appointments')),
            'bookNewUrl'        => esc_url_raw(get_option('yatoon_book_new_url', '')),
            'headerOffset'      => intval(get_option('yatoon_header_offset', 0)),
            'multiApptEnabled'  => get_option('yatoon_multi_appointment', '1') === '1',
            'maxGuestsTogether' => $max_guests_together,
            'immersiveMode'     => get_option('yatoon_booking_immersive_mode', '1') === '1',
            'serviceOptions'     => $this->get_preloaded_service_options(),
            'serviceStaff'       => $this->get_preloaded_service_staff(),
            'bookingLabels'       => array(
                'servicePopular'    => sanitize_text_field(get_option('yatoon_service_popular_label', 'Popular')),
                'customizeKicker'   => sanitize_text_field(get_option('yatoon_option_customize_kicker', 'Customize your service')),
                'relatedEyebrow'    => sanitize_text_field(get_option('yatoon_option_related_eyebrow', 'Related choices')),
                'relatedTitle'      => sanitize_text_field(get_option('yatoon_option_related_title', 'Choose what fits your visit')),
                'relatedHint'       => sanitize_text_field(get_option('yatoon_option_related_hint', 'Tap to select')),
                'mainGroupLabel'    => sanitize_text_field(get_option('yatoon_option_main_group_label', 'Choose one option')),
                'mainGroupHelp'     => sanitize_text_field(get_option('yatoon_option_main_group_help', 'Pick the main style or variation for this service.')),
                'addonGroupLabel'   => sanitize_text_field(get_option('yatoon_option_addon_group_label', 'Recommended add-ons')),
                'addonGroupHelp'    => sanitize_text_field(get_option('yatoon_option_addon_group_help', 'Optional extras you can add to this appointment.')),
                'recommendedBadge'  => sanitize_text_field(get_option('yatoon_option_recommended_badge_label', 'Recommended')),
                'popularBadge'      => sanitize_text_field(get_option('yatoon_option_popular_badge_label', 'Popular')),
                'addonBadge'        => sanitize_text_field(get_option('yatoon_option_addon_badge_label', 'Add-on')),
            ),
            'policyEnabled'     => get_option('yatoon_policy_enabled', '0') === '1',
            'policyRequireAck'  => get_option('yatoon_policy_require_ack', '1') === '1',
            'consentEnabled'    => get_option('yatoon_consent_enabled', '0') === '1',
            'couponsEnabled'    => yatoon_is_pro() && get_option('yatoon_enable_coupons', '0') === '1',
            'dynamicPricingEnabled' => yatoon_is_pro() && class_exists( 'YATOON_Dynamic_Pricing' ) && get_option( 'yatoon_dynamic_pricing_enabled', '0' ) === '1',
            'depositEnabled'    => $deposit_active,
            'stripePublishableKey' => sanitize_text_field(get_option('yatoon_deposit_stripe_key', '')),
            'stripeSdkUrl'      => $deposit_active ? 'https://js.stripe.com/v3/' : '',
            'paypalPaymentsEnabled' => $paypal_active,
            'paypalSdkUrl'      => esc_url_raw( $paypal_sdk ),
            'squarePaymentsEnabled' => $square_payments_active,
            'squareSdkUrl'      => esc_url_raw( $square_sdk ),
            'squarePaymentMode'  => class_exists('Yatoon_Square_Payments') ? Yatoon_Square_Payments::payment_mode() : 'deposit',
            'squarePaymentMethods' => class_exists('Yatoon_Square_Payments') ? Yatoon_Square_Payments::enabled_methods() : array('card'),
            'squareApplicationId'=> sanitize_text_field(get_option('yatoon_square_application_id', '')),
            'squareLocationId'   => sanitize_text_field( yatoon_external_location_id() ),
            'squareEnvironment'  => sanitize_key(get_option('yatoon_square_environment', 'production')),
            'squareCountryCode'  => strtoupper(sanitize_text_field(get_option('yatoon_square_country_code', 'US'))),
            'currency'           => strtoupper(sanitize_text_field(get_option('yatoon_currency', 'USD'))),
            'waitlistEnabled'   => get_option('yatoon_waitlist_enabled', '1') === '1',
            'ajaxUrl'           => admin_url('admin-ajax.php'),
            'verifyEmailOtp'    => get_option('yatoon_verify_email_otp', '0'),
            'verifySmsOtp'      => get_option('yatoon_verify_sms_otp', '0'),
            'phoneMode'         => get_option('yatoon_phone_mode', 'us_only'),
            'useIpGeo'          => get_option('yatoon_use_ip_geo_phone_detect', '0') === '1',
            'textUsEnabled'     => get_option('yatoon_text_us_enabled', '1') === '1',
            'whatsappEnabled'   => get_option('yatoon_whatsapp_enabled', '0') === '1',
            'whatsappNumber'    => preg_replace('/[^0-9]/', '', get_option('yatoon_whatsapp_number', get_option('yatoon_business_phone', ''))),
            'whatsappLabel'     => sanitize_text_field(get_option('yatoon_whatsapp_label', 'Message us on WhatsApp')),
            'successNote'       => sanitize_text_field(get_option('yatoon_success_action_note', 'Your booking is confirmed. You can add it to your calendar, manage changes, or book another visit.')),
            'isPro'             => yatoon_is_pro(),
            'rebookingNudgeText'=> sanitize_text_field(get_option('yatoon_rebooking_nudge_text', 'Most clients rebook every 2-3 weeks. Want us to remind you?')),
            'rebookingNudgeBtn' => sanitize_text_field(get_option('yatoon_rebooking_nudge_btn', 'Book next visit')),
            'availabilityHelp'  => sanitize_text_field(get_option('yatoon_availability_help_text', 'Try another date, choose another staff member, or text us and we can help.')),
            'ai'                => array(
                'serviceHelperEnabled' => get_option('yatoon_ai_service_helper_enabled', '1') === '1',
                'available'             => class_exists('YATOON_AI') && YATOON_AI::is_text_available(),
                'status'                => class_exists('YATOON_AI') ? YATOON_AI::status_message() : __('AI requires WordPress 7.0 or newer.', 'yatoon-booking-system'),
                'isPro'                 => yatoon_is_pro(),
            ),
            'strings'    => array(
                'select_service'   => __('Select a service', 'yatoon-booking-system'),
                'select_options'   => __('Select options', 'yatoon-booking-system'),
                'select_staff'     => __('Select staff member', 'yatoon-booking-system'),
                'select_date_time' => __('Select date & time', 'yatoon-booking-system'),
                'your_information' => __('Your information', 'yatoon-booking-system'),
                'confirm_booking'  => __('Confirm booking', 'yatoon-booking-system'),
                'booking_success'  => __('Booking confirmed!', 'yatoon-booking-system'),
                'booking_error'    => __('Booking failed. Please try again.', 'yatoon-booking-system'),
                'read_more'        => __('Read more', 'yatoon-booking-system'),
                'show_less'        => __('Show less', 'yatoon-booking-system'),
                'rating'           => __('Rating', 'yatoon-booking-system'),
                'checking_availability' => __('Checking availability...', 'yatoon-booking-system'),
            ),
        ));

        // Payment SDKs are deliberately not enqueued on page load. The booking
        // client loads only the configured provider when checkout actually needs it.
    }

    /**
     * Booking shortcode
     */
    public function booking_shortcode( $atts ) {
        $this->mark_customer_page_dynamic();
        if ( class_exists( 'YATOON_Customer_Portal' ) && YATOON_Customer_Portal::get_instance() ) {
            YATOON_Customer_Portal::get_instance()->bootstrap_session();
        }
        yatoon_record_onboarding_milestone( 'booking_page_opened' );
        $atts = shortcode_atts(array(
            'location'    => '', // Documented public attribute; kept alongside legacy location_id.
            'location_id' => '',
            'service_id'  => '',
            'staff_id'    => '',
            'category'    => '',
            'mode'        => 'standard',
        ), $atts);
        $atts['service_id'] = absint( $atts['service_id'] );
        $atts['staff_id']   = absint( $atts['staff_id'] );
        $atts['category']   = sanitize_text_field( $atts['category'] );
        $atts['mode']       = in_array( $atts['mode'], array( 'standard', 'landing' ), true ) ? $atts['mode'] : 'standard';

        $location_key = '' !== (string) $atts['location_id'] ? $atts['location_id'] : $atts['location'];
        $yatoon_location = null;
        if ( get_option( 'yatoon_multi_location_enabled', '0' ) === '1' && class_exists( 'YATOON_Locations' ) ) {
            $yatoon_location = YATOON_Locations::resolve( $location_key );
        }
        $this->render_frontend_assets();
        $this->localize_booking_context( $yatoon_location );

        ob_start();
        $this->render_booking_form($atts, $yatoon_location);
        return ob_get_clean();
    }

    public function catalog_shortcode( $atts ) {
        $atts = shortcode_atts(array(
            'category' => '',
            'limit'    => 50,
            'cols'     => get_option('yatoon_catalog_cols', 3),
        ), $atts);
        ob_start();
        include SBS_PLUGIN_DIR . 'public/views/catalog.php';
        return ob_get_clean();
    }

    public function gallery_shortcode( $atts ) {
        $atts = shortcode_atts(array(
            'service_id' => 0,
            'category'   => '',
            'limit'      => 50,
            'mode'       => get_option('yatoon_gallery_mode', 'grid'),
            'cols'       => get_option('yatoon_gallery_cols', 5),
            'gap'        => get_option('yatoon_gallery_gap', 6),
            'ratio'      => get_option('yatoon_gallery_ratio', '1/1'),
            'lightbox'   => get_option('yatoon_gallery_lightbox', '1'),
            'autoplay'   => get_option('yatoon_gallery_autoplay', '1'),
            'interval'   => get_option('yatoon_gallery_interval', 3500),
            'captions'   => get_option('yatoon_gallery_captions', '0'),
            'dots'       => '1',
            'arrows'     => '1',
            'height'     => get_option('yatoon_gallery_height', '460px'),
            'mobile_height' => '',
            'book_label' => get_option('yatoon_gallery_book_label', get_option('yatoon_catalog_book_label', 'Book Now')),
        ), $atts);
        ob_start();
        include SBS_PLUGIN_DIR . 'public/views/gallery.php';
        return ob_get_clean();
    }

    /**
     * Render booking form
     */
    private function localize_booking_context( $location ) {
        $location_id = $location ? (string) $location->id : '';
        $timezone    = yatoon_timezone( $location_id ?: null );
        $payload     = array(
            'locationId'       => $location_id,
            'siteTimezone'     => $timezone->getName(),
            'siteUtcOffsetMin' => (int) round( $timezone->getOffset( new DateTime( 'now', new DateTimeZone( 'UTC' ) ) ) / 60 ),
            'squareLocationId' => sanitize_text_field( yatoon_external_location_id( $location_id ?: null ) ),
        );
        wp_add_inline_script(
            'sbs-frontend-js',
            'window.yatoonData=Object.assign(window.yatoonData||{},' . wp_json_encode( $payload ) . ');',
            'before'
        );
    }

    private function render_booking_form( $atts, $resolved_location = null ) {
        global $wpdb;

        // -- Resolve location --------------------------------------------------
        $yatoon_location = $resolved_location;

        // Get service list
        $table_services = $wpdb->prefix . 'yatoon_services';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $services = $wpdb->get_results("
            SELECT * FROM $table_services
            WHERE is_active = 1
            ORDER BY sort_order ASC, name ASC
        ");

        // Use Square-style form
        include SBS_PLUGIN_DIR . 'public/views/booking-form-square.php';
    }
}
