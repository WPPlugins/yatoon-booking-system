<?php
/**
 * Admin asset enqueueing and the cron reschedule hooks.
 *
 * Extracted from class-yatoon-admin.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Admin_Assets {

    /**
     * Reschedule cron job when interval changes
     */
    public function reschedule_cron( $old_value, $new_value ) {
        // Only reschedule if auto sync is actually enabled
        if ( ! get_option('yatoon_auto_sync_enabled', '1') ) {
            return;
        }
        $valid = array('5min','15min','hourly','daily','weekly','monthly');
        if ( ! in_array($new_value, $valid, true) ) {
            return;
        }
        $timestamp = wp_next_scheduled('yatoon_sync_square_data');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'yatoon_sync_square_data');
        }
        wp_schedule_event(time(), $new_value, 'yatoon_sync_square_data');
    }

    /**
     * Schedule or unschedule cron when auto sync toggle changes
     */
    public function reschedule_cron_on_toggle( $old_value, $new_value ) {
        $timestamp = wp_next_scheduled('yatoon_sync_square_data');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'yatoon_sync_square_data');
        }
        if ($new_value === '1') {
            $interval = get_option('yatoon_sync_interval', 'hourly');
            wp_schedule_event(time(), $interval, 'yatoon_sync_square_data');
        }
    }

    /**
     * Enqueue admin scripts
     */
    public function enqueue_admin_scripts( $hook ) {
        $page_slug = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $is_booking_page = class_exists('YATOON_App_Shell') ? YATOON_App_Shell::is_booking_admin_page() : ( strpos($page_slug, 'sbs-') === 0 || $page_slug === 'yatoon-booking-system' );
        if (!$is_booking_page) {
            return;
        }

        $min_admin = ( ! defined('SCRIPT_DEBUG') || ! SCRIPT_DEBUG ) && file_exists( SBS_PLUGIN_DIR . 'assets/css/admin.min.css' ) ? '.min' : '';
        $shell_asset_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-app-shell' . YATOON_ASSET_SUFFIX . '.css';
        $ux_asset_file    = SBS_PLUGIN_DIR . 'assets/js/yatoon-ux' . YATOON_ASSET_SUFFIX . '.js';
        $admin_js_file    = SBS_PLUGIN_DIR . 'assets/js/admin' . YATOON_ASSET_SUFFIX . '.js';
        $admin_asset_version = SBS_VERSION . '-' . YATOON_INTERNAL_BUILD . ( file_exists( $shell_asset_file ) ? '.' . filemtime( $shell_asset_file ) : '' );
        $ux_asset_version    = file_exists($ux_asset_file) ? SBS_VERSION . '.' . filemtime($ux_asset_file) : SBS_VERSION;
        $admin_js_version    = file_exists($admin_js_file) ? SBS_VERSION . '.' . filemtime($admin_js_file) : SBS_VERSION;
        wp_enqueue_style('sbs-admin-css', SBS_PLUGIN_URL . 'assets/css/admin' . $min_admin . '.css', array(), $admin_asset_version);
        wp_enqueue_style('yatoon-apple-polish', SBS_PLUGIN_URL . 'assets/css/apple-polish' . YATOON_ASSET_SUFFIX . '.css', array('sbs-admin-css'), $admin_asset_version);
        wp_enqueue_style('yatoon-ui-polish', SBS_PLUGIN_URL . 'assets/css/yatoon-ui-polish' . YATOON_ASSET_SUFFIX . '.css', array('yatoon-apple-polish'), $admin_asset_version);
        wp_add_inline_style('yatoon-apple-polish', yatoon_apple_polish_inline_css());
        wp_enqueue_script('sbs-admin-js', SBS_PLUGIN_URL . 'assets/js/admin' . YATOON_ASSET_SUFFIX . '.js', array('jquery'), $admin_js_version, true);
        wp_enqueue_script('yatoon-admin-ui-js', SBS_PLUGIN_URL . 'assets/js/admin-ui' . YATOON_ASSET_SUFFIX . '.js', array('jquery', 'sbs-admin-js'), $admin_asset_version, true);

        // v3.5.0 app shell (independent left nav + top bar)
        wp_enqueue_style('yatoon-app-shell-css', SBS_PLUGIN_URL . 'assets/css/yatoon-app-shell' . YATOON_ASSET_SUFFIX . '.css', array('sbs-admin-css'), $admin_asset_version);
        wp_enqueue_style('yatoon-design-system', SBS_PLUGIN_URL . 'assets/css/yatoon-design-system' . YATOON_ASSET_SUFFIX . '.css', array('yatoon-ui-polish', 'yatoon-app-shell-css'), $admin_asset_version);
        wp_enqueue_style('yatoon-color-schemes', SBS_PLUGIN_URL . 'assets/css/yatoon-color-schemes' . YATOON_ASSET_SUFFIX . '.css', array('yatoon-design-system'), $admin_asset_version);
        wp_enqueue_style('yatoon-theme-preview', SBS_PLUGIN_URL . 'assets/css/yatoon-theme-preview' . YATOON_ASSET_SUFFIX . '.css', array('yatoon-color-schemes'), $admin_asset_version);
        wp_enqueue_style('yatoon-admin-polish', SBS_PLUGIN_URL . 'assets/css/admin-polish.css', array('yatoon-theme-preview'), $admin_asset_version);
        $settings_checkbox_css = <<<'CSS'
.yatoon-settings-page input[type="checkbox"]{-webkit-appearance:none!important;appearance:none!important;display:inline-grid!important;place-items:center!important;width:16px!important;height:16px!important;min-width:16px!important;margin:0!important;margin-inline-end:7px!important;padding:0!important;vertical-align:-3px!important;border:1px solid #8c8f94!important;border-radius:3px!important;background:#fff!important;box-shadow:none!important;transition:none!important;cursor:pointer}
.yatoon-settings-page input[type="checkbox"]:checked{border-color:#3858e9!important;background:#3858e9!important}
.yatoon-settings-page input[type="checkbox"]:checked::before{content:""!important;display:block!important;width:4px!important;height:8px!important;margin:-1px 0 0!important;border:solid #fff!important;border-width:0 2px 2px 0!important;transform:rotate(45deg)!important}
.yatoon-settings-page input[type="checkbox"]:focus-visible{outline:2px solid #3858e9!important;outline-offset:2px!important}
.yatoon-settings-page input[type="checkbox"]:disabled{opacity:.5!important;cursor:not-allowed}

CSS;
        wp_add_inline_style('yatoon-design-system', $settings_checkbox_css);
        wp_enqueue_script( 'yatoon-navigation-search', SBS_PLUGIN_URL . 'assets/js/yatoon-navigation-search.js', array(), $admin_asset_version, true );
        wp_enqueue_script('yatoon-app-shell-js', SBS_PLUGIN_URL . 'assets/js/yatoon-app-shell' . YATOON_ASSET_SUFFIX . '.js', array('jquery', 'yatoon-navigation-search'), $admin_asset_version, true);
        wp_enqueue_script('yatoon-ux', SBS_PLUGIN_URL . 'assets/js/yatoon-ux' . YATOON_ASSET_SUFFIX . '.js', array('yatoon-app-shell-js'), $ux_asset_version, true);
        wp_enqueue_script('yatoon-state-persist-js', SBS_PLUGIN_URL . 'assets/js/yatoon-state-persist' . YATOON_ASSET_SUFFIX . '.js', array('jquery'), $admin_asset_version, true);

        // 4.6.1 V4: per-screen admin stylesheets.
        //
        // These used to be <style> blocks printed inside the view templates,
        // so a salon opening the Services screen re-downloaded 15 KB of CSS
        // every single time. As files they are cached, minified, RTL-flipped
        // and checked by the asset gate like every other stylesheet.
        $screen_styles = array(
            'sbs-services'       => 'services',
            'yatoon-calendar'    => 'calendar',
            'yatoon-dashboard'   => 'dashboard',
            'yatoon-clients'     => 'clients',
            'yatoon-setup-wizard'=> 'setup-wizard',
            'sbs-staff'          => 'staff',
            'yatoon-booking-system' => 'settings',
            'sbs-sms-pro'           => 'settings',
            'sbs-gcal-pro'          => 'settings',
            'yatoon-deposit-pro'    => 'settings',
        );
        if ( isset( $screen_styles[ $page_slug ] ) ) {
            $screen_css = $screen_styles[ $page_slug ];
            $css_rtl    = is_rtl() ? '-rtl' : '';
            $css_rel    = 'assets/css/admin-' . $screen_css . YATOON_ASSET_SUFFIX . $css_rtl . '.css';
            if ( ! file_exists( SBS_PLUGIN_DIR . $css_rel ) ) {
                $css_rel = 'assets/css/admin-' . $screen_css . '.css';
            }
            if ( file_exists( SBS_PLUGIN_DIR . $css_rel ) ) {
                wp_enqueue_style(
                    'yatoon-admin-' . $screen_css,
                    SBS_PLUGIN_URL . $css_rel,
                    // After the design system, so these screen rules keep
                    // winning the cascade fights they won when they were the
                    // last thing on the page.
                    array( 'yatoon-design-system' ),
                    SBS_VERSION . '.' . filemtime( SBS_PLUGIN_DIR . $css_rel )
                );
                if ( 'services' === $screen_css ) {
                    wp_add_inline_style(
                        'yatoon-admin-services',
                        '#sbs-category-list{display:grid;gap:8px}.sbs-category-add-row{flex-wrap:wrap}.sbs-category-add-row input{flex:1 1 260px;min-width:0;width:auto!important}.sbs-category-manager-row{display:flex;align-items:center;gap:8px;flex-wrap:wrap;min-width:0;padding:9px;border:1px solid #dcdcde;border-radius:6px;background:#fff}.sbs-category-drag-handle{cursor:grab!important;color:#646970;text-decoration:none;flex:0 0 auto}.sbs-category-order{width:58px!important;min-width:58px;height:32px;text-align:center;font-variant-numeric:tabular-nums;flex:0 0 auto}.sbs-category-fields{display:flex;gap:8px;flex:1 1 300px;flex-wrap:wrap}.sbs-category-fields label{display:grid;gap:4px;flex:1 1 150px;font-size:11px;color:#646970}.sbs-category-fields .sbs-category-name-input,.sbs-category-fields .sbs-category-label-input{width:100%!important;min-width:0!important}.sbs-category-name-input{flex:1 1 260px!important;min-width:180px!important;width:auto!important}.sbs-category-count{flex:0 0 auto;min-width:74px}.sbs-category-manager-row .button{flex:0 0 auto}.sbs-category-manager-row.ui-sortable-helper{box-shadow:0 8px 20px rgba(0,0,0,.16)}.sbs-category-manager-row.ui-sortable-placeholder{visibility:visible!important;border:1px dashed #2271b1;background:#f0f6fc}'
                    );
                }
            }
        }

        // 4.10: one shared layout layer (chrome, tabs, cards, buttons, forms, tables) after each
        // screen's own rules and before the responsive layer.
        $v2_dependencies = array( 'yatoon-theme-preview' );
        if ( isset( $screen_styles[ $page_slug ] ) ) {
            $v2_dependencies[] = 'yatoon-admin-' . $screen_styles[ $page_slug ];
        }
        $v2_rel = 'assets/css/yatoon-admin-v2' . YATOON_ASSET_SUFFIX . ( is_rtl() ? '-rtl' : '' ) . '.css';
        if ( ! file_exists( SBS_PLUGIN_DIR . $v2_rel ) ) {
            $v2_rel = 'assets/css/yatoon-admin-v2.css';
        }
        wp_enqueue_style( 'yatoon-admin-v2', SBS_PLUGIN_URL . $v2_rel, $v2_dependencies, SBS_VERSION . '.' . filemtime( SBS_PLUGIN_DIR . $v2_rel ) );

        // Load the shared responsive layer after each screen's rules.
        $mobile_style_dependencies = array( 'yatoon-admin-v2' );
        $mobile_css_rel = 'assets/css/admin-mobile' . YATOON_ASSET_SUFFIX . '.css';
        wp_enqueue_style( 'yatoon-admin-mobile', SBS_PLUGIN_URL . $mobile_css_rel, $mobile_style_dependencies, SBS_VERSION . '.' . filemtime( SBS_PLUGIN_DIR . $mobile_css_rel ) );
        $mobile_js_rel = 'assets/js/admin-mobile' . YATOON_ASSET_SUFFIX . '.js';
        wp_enqueue_script( 'yatoon-admin-mobile', SBS_PLUGIN_URL . $mobile_js_rel, array( 'jquery', 'yatoon-app-shell-js', 'yatoon-admin-ui-js' ), SBS_VERSION . '.' . filemtime( SBS_PLUGIN_DIR . $mobile_js_rel ), true );
        wp_localize_script( 'yatoon-admin-mobile', 'yatoonMobileAdmin', array(
            'mobileSearchPlaceholder' => __( 'Search pages and settings…', 'yatoon-booking-system' ),
            'selectAll' => __( 'Select all', 'yatoon-booking-system' ),
            'selectItem' => __( 'Select item', 'yatoon-booking-system' ),
            'tableRegion' => __( 'Table', 'yatoon-booking-system' ),
        ) );

        // 4.6.1 V2: per-screen admin scripts.
        //
        // These three files used to be ~2,100 lines of inline <script> inside
        // admin/views/{services,bookings,settings}.php. Inline admin JS is
        // never cached, never minified, and invisible to linting -- and it is
        // why an audit could count 74 wp_ajax actions with "no JavaScript
        // caller" when the callers existed all along, buried in PHP.
        //
        // Nonces move across through wp_localize_script rather than being
        // interpolated into the script body.
        $screen_scripts = array(
            'sbs-services'          => 'services',
            'sbs-bookings'          => 'bookings',
            'sbs-staff'             => 'staff',
            'yatoon-calendar'       => 'calendar',
            'yatoon-clients'        => 'clients',
            // admin/views/settings.php is rendered by six different menu
            // pages, not one: the Pro sub-pages include it with $_GET['tab']
            // forced. Listing only the main slug here is exactly how the
            // settings script would silently fail to load on five screens
            // whose markup still expects it.
            'yatoon-booking-system' => 'settings',
            'sbs-sms-pro'           => 'settings',
            'sbs-gcal-pro'          => 'settings',
            'yatoon-deposit-pro'    => 'settings',
        );
        if ( 'yatoon-dashboard' === $page_slug ) {
            $screen_scripts[ $page_slug ] = 'bookings';
        }
        // Calendar and Clients appear in the map but get no wp_localize_script
        // here: their data is only known once the view has run its queries, so
        // they localize from inside the view. The script is in the footer, so
        // that still lands before it executes -- the same pattern Reports uses.
        if ( isset( $screen_scripts[ $page_slug ] ) ) {
            $screen  = $screen_scripts[ $page_slug ];
            // The category manager is edited as readable source in this build;
            // use that file on Services so its drag/drop behaviour is never
            // hidden behind a stale pre-minified asset.
            $rel     = 'assets/js/admin-' . $screen . ( 'services' === $screen ? '' : YATOON_ASSET_SUFFIX ) . '.js';
            if ( ! file_exists( SBS_PLUGIN_DIR . $rel ) ) {
                $rel = 'assets/js/admin-' . $screen . '.js';
            }
            $handle  = 'yatoon-admin-' . $screen;
            $script_dependencies = array( 'jquery', 'sbs-admin-js', 'wp-i18n' );
            if ( 'services' === $screen ) {
                $script_dependencies[] = 'jquery-ui-sortable';
            }
            if ( 'staff' === $screen ) {
                wp_enqueue_script('yatoon-staff-hours-editor',SBS_PLUGIN_URL.'assets/js/staff-hours-editor.js',array(),YATOON_INTERNAL_BUILD,true);
                wp_enqueue_style('yatoon-staff-hours-editor',SBS_PLUGIN_URL.'assets/css/staff-hours-editor.css',array(),YATOON_INTERNAL_BUILD);
                $script_dependencies[]='yatoon-staff-hours-editor';
            }

            wp_enqueue_script(
                $handle,
                SBS_PLUGIN_URL . $rel,
                $script_dependencies,
                SBS_VERSION . '.' . ( file_exists( SBS_PLUGIN_DIR . $rel ) ? filemtime( SBS_PLUGIN_DIR . $rel ) : '0' ),
                true
            );

            // 4.6.2: none of the admin screen scripts were ever registered for
            // script translations, so every wp.i18n __() call in them returned
            // the English source no matter how complete the .po catalogues were
            // -- the strings were correctly wrapped and completely inert. One
            // call here covers every screen that goes through this enqueue.
            wp_set_script_translations( $handle, 'yatoon-booking-system', SBS_PLUGIN_DIR . 'languages' );

            if ( 'services' === $screen ) {
                $categories = class_exists( 'YATOON_Service_Categories' ) ? YATOON_Service_Categories::all() : array();
                wp_localize_script( $handle, 'yatoonServicesData', array(
                    'categories'    => array_values( array_map( 'strval', (array) $categories ) ),
                    'categoryLabels' => class_exists( 'YATOON_Service_Categories' ) ? YATOON_Service_Categories::display_labels() : array(),
                    'categoryNonce' => wp_create_nonce( 'yatoon_service_category' ),
                    'serviceNonce'  => wp_create_nonce( 'yatoon_service' ),
                    'optionNonce'   => wp_create_nonce( 'yatoon_option' ),
                    'orderNonce'    => wp_create_nonce( 'yatoon_service_order' ),
                    'adminNonce'    => wp_create_nonce( 'yatoon_admin_nonce' ),
                    'aiDescNonce'   => wp_create_nonce( 'yatoon_ai_service_description' ),
                ) );
            } elseif ( 'staff' === $screen ) {
                wp_localize_script( $handle, 'yatoonStaffData', array(
                    'adminNonce'          => wp_create_nonce( 'yatoon_admin_nonce' ),
                    'staffServicesNonce'  => wp_create_nonce( 'yatoon_staff_services' ),
                    'platform' => get_option('yatoon_active_platform','local'),
                    'businessHours' => YATOON_Business_Hours::get_hours(),
                    'businessToday' => (new DateTimeImmutable('now',yatoon_timezone()))->format('Y-m-d'),
                    'toggleNonce'         => wp_create_nonce( 'yatoon_toggle_staff' ),
                    'pinNonce'            => wp_create_nonce( 'yatoon_set_staff_pin' ),
                    'permissionPresets'   => function_exists( 'yatoon_staff_portal_presets_payload' ) ? yatoon_staff_portal_presets_payload() : array(),
                    'explicitPermissions' => function_exists( 'yatoon_staff_portal_explicit_permissions' ) ? yatoon_staff_portal_explicit_permissions() : array(),
                    'presetI18n'          => array(
                        'custom'        => __( 'Your own mix of permissions.', 'yatoon-booking-system' ),
                        /* translators: %s: preset name. */
                        'update'        => __( 'Update "%s" with these permissions', 'yatoon-booking-system' ),
                        /* translators: %s: preset name. */
                        'confirmDelete' => __( 'Delete the preset "%s"? Employees who use it keep their permissions and are listed as Custom.', 'yatoon-booking-system' ),
                        /* translators: %s: preset name. */
                        'confirmUpdate' => __( 'Update "%s"? Every employee who uses this preset gets these permissions (their loyalty and merge choices stay as they are).', 'yatoon-booking-system' ),
                        'builtIn'       => __( 'Presets', 'yatoon-booking-system' ),
                        'savedPreset'   => __( 'Your presets', 'yatoon-booking-system' ),
                        'error'         => __( 'Could not save. Try again.', 'yatoon-booking-system' ),
                    ),
                    'pinLength'           => in_array( (int) get_option( 'yatoon_staff_pin_length', 6 ), array( 4, 6 ), true )
                        ? (int) get_option( 'yatoon_staff_pin_length', 6 )
                        : 6,
                ) );
            } elseif ( 'bookings' === $screen ) {
                wp_localize_script( $handle, 'yatoonBookingsData', array(
                    'platform' => sanitize_key( get_option( 'yatoon_active_platform', 'local' ) ),
                    'canManagePayments' => YATOON_Access::can( 'yatoon_manage_commerce' ),
                    'canViewClients' => YATOON_Access::can_view_page( 'yatoon-clients' ),
                    'canManageBookings' => YATOON_Access::can( 'yatoon_manage_bookings' ),
                    'adminNonce'  => wp_create_nonce( 'yatoon_admin_nonce' ),
                    'deleteNonce' => wp_create_nonce( 'yatoon_delete_bookings' ),
                    'exportNonce' => wp_create_nonce( 'yatoon_export_bookings' ),
                    'cancelNonce' => wp_create_nonce( 'yatoon_cancel_booking' ),
                ) );
            } elseif ( 'settings' === $screen ) {
                wp_localize_script( $handle, 'yatoonSettingsData', array(
                    'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
                    'adminNonce'   => wp_create_nonce( 'yatoon_admin_nonce' ),
                    'squareNonce'  => wp_create_nonce( 'yatoon_save_square_api' ),
                    'restoreNonce' => wp_create_nonce( 'yatoon_restore_defaults' ),
                ) );
            }
        }
        if ( 'yatoon-calendar' === $page_slug ) {
            $detail_asset = 'assets/js/admin-bookings' . YATOON_ASSET_SUFFIX . '.js';
            wp_enqueue_script( 'yatoon-calendar-booking-details', SBS_PLUGIN_URL . $detail_asset, array( 'jquery', 'wp-i18n', 'yatoon-admin-calendar' ), SBS_VERSION . '.' . filemtime( SBS_PLUGIN_DIR . $detail_asset ), true );
            wp_set_script_translations( 'yatoon-calendar-booking-details', 'yatoon-booking-system', SBS_PLUGIN_DIR . 'languages' );
            wp_localize_script( 'yatoon-calendar-booking-details', 'yatoonBookingsData', array(
                'platform' => sanitize_key( get_option( 'yatoon_active_platform', 'local' ) ),
                'canManagePayments' => YATOON_Access::can( 'yatoon_manage_commerce' ),
                'canViewClients' => YATOON_Access::can_view_page( 'yatoon-clients' ),
                'canManageBookings' => YATOON_Access::can( 'yatoon_manage_bookings' ),
                'adminNonce' => wp_create_nonce( 'yatoon_admin_nonce' ),
                'deleteNonce' => wp_create_nonce( 'yatoon_delete_bookings' ),
                'exportNonce' => wp_create_nonce( 'yatoon_export_bookings' ),
                'cancelNonce' => wp_create_nonce( 'yatoon_cancel_booking' ),
            ) );
        }
        if ( class_exists( 'YATOON_App_Shell' ) ) {
            wp_localize_script('yatoon-app-shell-js', 'yatoonAppShell', array(
                'searchIndex'   => YATOON_App_Shell::get_search_index(),
                'settingsSearch' => YATOON_Access::can( 'yatoon_manage_settings' ) ? array( 'url' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'yatoon_settings_search' ), 'cacheKey' => 'yatoonSettingsIndex:' . YATOON_VERSION . ':' . determine_locale() . ':' . get_current_user_id() ) : array(),
                'searchHeading' => __( 'Find a feature', 'yatoon-booking-system' ),
                'closeSearch' => __( 'Close search', 'yatoon-booking-system' ),
                'noResultsText' => __( 'No matching tools. Try a feature name or another keyword.', 'yatoon-booking-system' ),
                'suggestionsText' => __( 'Common searches', 'yatoon-booking-system' ),
                'resultsText' => /* translators: %d: number of results. */ __( '%d results · Use ↑ ↓ to choose, Enter to open', 'yatoon-booking-system' ),
                'moreResultsText' => /* translators: 1: number of results shown, 2: total number of results. */ __( 'Showing %d of %d results. Add a keyword to narrow your search.', 'yatoon-booking-system' ), // phpcs:ignore WordPress.WP.I18n.UnorderedPlaceholdersText -- The admin script fills the values in order.
                'suggestions' => array( __( 'Business Hours', 'yatoon-booking-system' ), __( 'Deposits', 'yatoon-booking-system' ), __( 'Staff Priority', 'yatoon-booking-system' ), __( 'SMS', 'yatoon-booking-system' ), __( 'Backup', 'yatoon-booking-system' ) ),
            ));
        }

        // Load WordPress media library (needed for logo upload)
        wp_enqueue_media();

        // Services and Brand pages require jQuery UI Sortable
        if (strpos($hook, 'sbs-services') !== false || strpos($hook, 'sbs-brand') !== false || strpos($hook, 'yatoon-automations') !== false) {
            wp_enqueue_script('jquery-ui-sortable');
        }

        // Reports page: vendored Chart.js (no CDN) for the revenue trend and
        // revenue-by-service/staff charts. The actual chart data is localized
        // from admin/views/reports.php once it computes the report numbers.
        if ( 'yatoon-reports' === $page_slug ) {
            wp_enqueue_script( 'yatoon-chartjs', SBS_PLUGIN_URL . 'assets/js/vendor/chart.umd.min.js', array(), '4.5.1', true );
            wp_enqueue_script( 'yatoon-reports-charts', SBS_PLUGIN_URL . 'assets/js/yatoon-reports-charts' . YATOON_ASSET_SUFFIX . '.js', array( 'yatoon-chartjs' ), $admin_asset_version, true );
        }

        wp_localize_script('sbs-admin-js', 'sbsAdmin', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('yatoon_admin_nonce'),
            'sms_enabled' => class_exists('YATOON_Twilio') && YATOON_Twilio::is_enabled(),
            'whatsapp_enabled' => class_exists('YATOON_WhatsApp') && YATOON_WhatsApp::is_enabled(),
            'strings' => array(
                'confirm_delete' => __('Are you sure you want to delete this item?', 'yatoon-booking-system'),
                'sync_success' => __('Sync completed successfully!', 'yatoon-booking-system'),
                'sync_error' => __('Sync failed. Please check your settings.', 'yatoon-booking-system'),
            ),
        ));
    }
}
