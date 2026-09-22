<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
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
 *   yatoon_staff_update_booking_status - update arrived/no_show/completed
 */

if ( ! defined( 'ABSPATH' ) ) { exit;
}

// Method groups extracted for readability (identical behaviour -- PHP traits
// are compile-time composition, not runtime indirection).
require_once __DIR__ . '/staff-portal/trait-yatoon-staff-bootstrap.php';
require_once __DIR__ . '/staff-portal/trait-yatoon-staff-session.php';
require_once __DIR__ . '/staff-portal/trait-yatoon-staff-schedule.php';
require_once __DIR__ . '/staff-portal/trait-yatoon-staff-clients.php';
require_once __DIR__ . '/staff-portal/trait-yatoon-staff-bookings.php';

class YATOON_Staff_Portal {

    // Domain-grouped method sets. See includes/staff-portal/ -- behaviour is identical
    // to having these methods written out here; the split is for readability.
    use YATOON_Staff_Bootstrap, YATOON_Staff_Session, YATOON_Staff_Schedule, YATOON_Staff_Clients, YATOON_Staff_Bookings;

    public static function init() {
        add_shortcode( 'yatoon_staff_portal', array( __CLASS__, 'render_shortcode' ) );

        // Public AJAX (staff are not WP users)
        add_action( 'wp_ajax_nopriv_yatoon_staff_portal_login',          array( __CLASS__, 'ajax_login' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_identity_handoff',      array( __CLASS__, 'ajax_identity_handoff' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_portal_logout',         array( __CLASS__, 'ajax_logout' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_get_schedule',          array( __CLASS__, 'ajax_get_schedule' ) );
        add_action( 'wp_ajax_nopriv_yatoon_staff_update_booking_status', array( __CLASS__, 'ajax_update_status' ) );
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

        // Also allow logged-in WP users (admins testing)
        add_action( 'wp_ajax_yatoon_staff_portal_login',          array( __CLASS__, 'ajax_login' ) );
        add_action( 'wp_ajax_yatoon_staff_identity_handoff',      array( __CLASS__, 'ajax_identity_handoff' ) );
        add_action( 'wp_ajax_yatoon_staff_portal_logout',         array( __CLASS__, 'ajax_logout' ) );
        add_action( 'wp_ajax_yatoon_staff_get_schedule',          array( __CLASS__, 'ajax_get_schedule' ) );
        add_action( 'wp_ajax_yatoon_staff_update_booking_status', array( __CLASS__, 'ajax_update_status' ) );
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

        // PWA: manifest + SW rewrite rules
        add_action( 'init',              array( __CLASS__, 'add_rewrite_rules' ) );
        add_filter( 'query_vars',        array( __CLASS__, 'add_query_vars' ) );
        add_filter( 'redirect_canonical', array( __CLASS__, 'prevent_canonical_redirect' ) );
        add_action( 'template_redirect', array( __CLASS__, 'serve_pwa_files' ) );

        // Enqueue assets on portal page
        add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );

        // PWA: inject manifest link + meta tags + SW registration on the portal page itself.
        // Without this, the page has no manifest of its own, so "Add to Home Screen"
        // can fall back to whatever site-wide manifest another plugin injects (e.g. pointing
        // at the homepage) instead of this staff-specific one.
        add_action( 'wp_head',            array( __CLASS__, 'portal_pwa_meta' ), 1 );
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

}
