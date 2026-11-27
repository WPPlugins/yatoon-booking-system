<?php
/**
 * Yatoon Staff Portal - PIN-based staff schedule PWA
 *
 * Shortcode: [yatoon_staff_portal]
 * Place this shortcode on any page. Staff open that URL,
 * enter their staff PIN, and see their weekly schedule.
 *
 * Admin: Settings -> Staff tab -> PIN column per staff member.
 *
 * AJAX actions (all require yatoon_staff_portal_nonce):
 *   yatoon_staff_portal_login          - verify PIN, return staff_id + name
 *   yatoon_staff_get_schedule          - return 7-day schedule for staff_id
 *   yatoon_staff_sync_bookings         - start the Square sync in the background (Square mode)
 *   yatoon_staff_update_booking_status - update arrived/no_show/completed
 *   yatoon_staff_get_earnings          - the signed-in employee's own sales, commission and tips
 *   yatoon_staff_time_clock / _clock   - the employee's clock status and hours; clock in or out
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Method groups extracted for readability (identical behaviour -- PHP traits
// are compile-time composition, not runtime indirection).
require_once __DIR__ . '/staff-portal/trait-yatoon-staff-bootstrap.php';
require_once __DIR__ . '/staff-portal/trait-yatoon-staff-session.php';
require_once __DIR__ . '/staff-portal/trait-yatoon-staff-schedule.php';
require_once __DIR__ . '/staff-portal/trait-yatoon-staff-clients.php';
require_once __DIR__ . '/staff-portal/trait-yatoon-staff-bookings.php';
require_once __DIR__ . '/staff-portal/trait-yatoon-staff-earnings.php';
require_once __DIR__ . '/staff-portal/trait-yatoon-staff-time-clock.php';

class YATOON_Staff_Portal {

    // Domain-grouped method sets. See includes/staff-portal/ -- behaviour is identical
    // to having these methods written out here; the split is for readability.
    use YATOON_Staff_Bootstrap, YATOON_Staff_Session, YATOON_Staff_Schedule, YATOON_Staff_Clients, YATOON_Staff_Bookings, YATOON_Staff_Earnings, YATOON_Staff_Time_Clock;

    public static function init() {
        add_shortcode( 'yatoon_staff_portal', array( __CLASS__, 'render_shortcode' ) );

        // Public AJAX (staff are not WP users)
        add_action( 'wp_ajax_nopriv_yatoon_staff_portal_login',          array( __CLASS__, 'ajax_login' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_identity_handoff',      array( __CLASS__, 'ajax_identity_handoff' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_portal_logout',         array( __CLASS__, 'ajax_logout' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_get_schedule',          array( __CLASS__, 'ajax_get_schedule' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_sync_bookings',          array( __CLASS__, 'ajax_sync_bookings' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_update_booking_status', array( __CLASS__, 'ajax_update_status' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_confirm_square_addons', array( __CLASS__, 'ajax_confirm_square_addons' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_get_booking_form_data',  array( __CLASS__, 'ajax_get_booking_form_data' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_search_clients',         array( __CLASS__, 'ajax_search_clients' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_get_clients',            array( __CLASS__, 'ajax_get_clients' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_get_client_history',     array( __CLASS__, 'ajax_get_client_history' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_save_client',            array( __CLASS__, 'ajax_save_client' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_delete_client',          array( __CLASS__, 'ajax_delete_client' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_send_message',           array( __CLASS__, 'ajax_send_message' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_save_booking',           array( __CLASS__, 'ajax_save_booking' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_cancel_booking',         array( __CLASS__, 'ajax_cancel_booking' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_checkout',               array( __CLASS__, 'ajax_checkout' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_get_time_off',            array( __CLASS__, 'ajax_get_time_off' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_request_time_off',        array( __CLASS__, 'ajax_request_time_off' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_review_time_off',         array( __CLASS__, 'ajax_review_time_off' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_get_profile',             array( __CLASS__, 'ajax_get_profile' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_save_profile',            array( __CLASS__, 'ajax_save_profile' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_set_color',               array( __CLASS__, 'ajax_set_staff_color' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_get_earnings',            array( __CLASS__, 'ajax_get_earnings' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_time_clock',              array( __CLASS__, 'ajax_time_clock' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_clock',                   array( __CLASS__, 'ajax_clock' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_walkin_action',           array( __CLASS__, 'ajax_walkin_action' ) );

        // Also allow logged-in WP users (admins testing)
        add_action( 'wp_ajax_yatoon_staff_portal_login',          array( __CLASS__, 'ajax_login' ) );
        add_action( 'wp_ajax_yatoon_staff_identity_handoff',      array( __CLASS__, 'ajax_identity_handoff' ) );
        add_action( 'wp_ajax_yatoon_staff_portal_logout',         array( __CLASS__, 'ajax_logout' ) );
        add_action( 'wp_ajax_yatoon_staff_get_schedule',          array( __CLASS__, 'ajax_get_schedule' ) );
        add_action( 'wp_ajax_yatoon_staff_sync_bookings',          array( __CLASS__, 'ajax_sync_bookings' ) );
        add_action( 'admin_post_yatoon_save_staff_display',        array( __CLASS__, 'save_staff_display' ) );
        add_action( 'admin_post_yatoon_save_staff_terminology',    array( __CLASS__, 'save_staff_terminology' ) );
        add_action( 'wp_ajax_yatoon_staff_update_booking_status', array( __CLASS__, 'ajax_update_status' ) );
        add_action( 'wp_ajax_yatoon_staff_confirm_square_addons', array( __CLASS__, 'ajax_confirm_square_addons' ) );
        add_action( 'wp_ajax_yatoon_staff_get_booking_form_data',  array( __CLASS__, 'ajax_get_booking_form_data' ) );
        add_action( 'wp_ajax_yatoon_staff_search_clients',         array( __CLASS__, 'ajax_search_clients' ) );
        add_action( 'wp_ajax_yatoon_staff_get_clients',            array( __CLASS__, 'ajax_get_clients' ) );
        add_action( 'wp_ajax_yatoon_staff_get_client_history',     array( __CLASS__, 'ajax_get_client_history' ) );
        add_action( 'wp_ajax_yatoon_staff_save_client',            array( __CLASS__, 'ajax_save_client' ) );
        add_action( 'wp_ajax_yatoon_staff_delete_client',          array( __CLASS__, 'ajax_delete_client' ) );
        add_action( 'wp_ajax_yatoon_staff_send_message',           array( __CLASS__, 'ajax_send_message' ) );
        add_action( 'wp_ajax_yatoon_staff_save_booking',           array( __CLASS__, 'ajax_save_booking' ) );
        add_action( 'wp_ajax_yatoon_staff_cancel_booking',         array( __CLASS__, 'ajax_cancel_booking' ) );
        add_action( 'wp_ajax_yatoon_staff_checkout',               array( __CLASS__, 'ajax_checkout' ) );
        add_action( 'wp_ajax_yatoon_staff_get_time_off',            array( __CLASS__, 'ajax_get_time_off' ) );
        add_action( 'wp_ajax_yatoon_staff_request_time_off',        array( __CLASS__, 'ajax_request_time_off' ) );
        add_action( 'wp_ajax_yatoon_staff_review_time_off',         array( __CLASS__, 'ajax_review_time_off' ) );
        add_action( 'wp_ajax_yatoon_staff_get_profile',             array( __CLASS__, 'ajax_get_profile' ) );
        add_action( 'wp_ajax_yatoon_staff_save_profile',            array( __CLASS__, 'ajax_save_profile' ) );
        add_action( 'wp_ajax_yatoon_staff_set_color',               array( __CLASS__, 'ajax_set_staff_color' ) );
        add_action( 'wp_ajax_yatoon_staff_get_earnings',            array( __CLASS__, 'ajax_get_earnings' ) );
        add_action( 'wp_ajax_yatoon_staff_time_clock',              array( __CLASS__, 'ajax_time_clock' ) );
        add_action( 'wp_ajax_yatoon_staff_clock',                   array( __CLASS__, 'ajax_clock' ) );
        add_action( 'wp_ajax_yatoon_staff_walkin_action',           array( __CLASS__, 'ajax_walkin_action' ) );

        // PWA: manifest + SW rewrite rules
        add_action( 'init',              array( __CLASS__, 'add_rewrite_rules' ) );
        add_filter( 'query_vars',        array( __CLASS__, 'add_query_vars' ) );
        add_filter( 'redirect_canonical', array( __CLASS__, 'prevent_canonical_redirect' ) );
        add_action( 'template_redirect', array( __CLASS__, 'serve_pwa_files' ) );
        add_action( 'template_redirect', array( __CLASS__, 'no_cache_portal_page' ), 1 );
        add_action( 'wp_ajax_nopriv_yatoon_staff_build', array( __CLASS__, 'ajax_build' ) );
        add_action( 'wp_ajax_yatoon_staff_build',        array( __CLASS__, 'ajax_build' ) );

        // Enqueue assets on portal page
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

        // PWA: inject manifest link + meta tags + SW registration on the portal page itself.
        // Without this, the page has no manifest of its own, so "Add to Home Screen"
        // can fall back to whatever site-wide manifest another plugin injects (e.g. pointing
        // at the homepage) instead of this staff-specific one.
        add_action( 'wp_head',            array( __CLASS__, 'portal_pwa_meta' ), 1 );
        add_filter( 'template_include',   array( __CLASS__, 'maybe_lean_template' ), PHP_INT_MAX );
    }

    /**
     * Session lifetime. Shortened from 12h in 4.5.0.
     *
     * 12 hours meant a token minted on the shared front-desk tablet at opening
     * was still valid at closing, for whoever picked the tablet up. Sessions
     * now idle out after 2 hours but slide forward on every authenticated
     * request (see validate_staff_session), so an actively-working stylist is
     * never interrupted while an abandoned tablet stops being a key.
     */
    const SESSION_TTL          = 2 * HOUR_IN_SECONDS;
    const SESSION_ABSOLUTE_TTL = 12 * HOUR_IN_SECONDS;

    /** Staff page: "Show staff last names in the staff app" switch. */
    public static function save_staff_display() {
        if ( ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'yatoon-booking-system' ), 403 );
        }
        check_admin_referer( 'yatoon_save_staff_display' );
        $show = '1' === (string) wp_unslash( $_POST['yatoon_staff_show_last_name'] ?? '0' ) ? '1' : '0';
        update_option( 'yatoon_staff_show_last_name', $show );
        $gender_preference = '1' === (string) wp_unslash( $_POST['yatoon_gender_preference_enabled'] ?? '0' ) ? '1' : '0';
        update_option( 'yatoon_gender_preference_enabled', $gender_preference );
        foreach ( array( 'yatoon_staff_language_switch', 'yatoon_staff_follow_theme', 'yatoon_staff_lean_shell', 'yatoon_staff_earnings_enabled', 'yatoon_staff_earnings_commission' ) as $option ) {
            if ( isset( $_POST[$option] ) ) { update_option( $option, '1' === (string) wp_unslash( $_POST[$option] ) ? '1' : '0' ); }
        }
        if ( isset( $_POST['yatoon_staff_languages_present'] ) ) {
            $raw = isset( $_POST['yatoon_staff_visible_languages'] ) && is_array( $_POST['yatoon_staff_visible_languages'] ) ? wp_unslash( $_POST['yatoon_staff_visible_languages'] ) : array();
            $installed = YATOON_Customer_Language::installed_languages();
            $selected = array();
            foreach ( $raw as $locale ) { if ( is_string( $locale ) ) { $locale = sanitize_text_field( $locale ); if ( isset( $installed[ $locale ] ) && ! in_array( $locale, $selected, true ) ) { $selected[] = $locale; } } }
            update_option( 'yatoon_staff_visible_languages', $selected ? $selected : array( 'en_US' ) );
        }
        if ( isset( $_POST['yatoon_staff_portal_color_scheme'] ) ) {
            $color = sanitize_key( wp_unslash( $_POST['yatoon_staff_portal_color_scheme'] ) );
            update_option( 'yatoon_staff_portal_color_scheme', in_array( $color, array( 'light', 'dark' ), true ) ? $color : 'light' );
        }
        wp_safe_redirect( add_query_arg( 'yatoon_display_saved', '1', admin_url( 'admin.php?page=sbs-staff' ) ) );
        exit;
    }

    /** Save the one customer-facing staff title and its Custom inflections. */
    public static function save_staff_terminology() {
        if ( ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
            wp_die( esc_html__( 'You do not have permission to do this.', 'yatoon-booking-system' ), 403 );
        }
        check_admin_referer( 'yatoon_save_staff_terminology' );
        YATOON_Staff_Terminology::save( $_POST );
        wp_safe_redirect( add_query_arg( 'yatoon_terminology_saved', '1', admin_url( 'admin.php?page=sbs-staff' ) ) );
        exit;
    }
}
