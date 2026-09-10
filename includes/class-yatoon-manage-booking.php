<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
/**
 * Yatoon Booking - Customer Self-Service (Cancel / Reschedule)
 *
 * Flow:
 *  1. After booking, confirmation email includes a "Manage My Booking" link
 *     with a secure token: /manage-booking/?yatoon_token=XXXX
 *  2. Token is valid for N days (configurable, default 7).
 *  3. Page renders: booking details + Cancel button + Reschedule button.
 *  4. Cancel: marks the full appointment group cancelled, fires notification.
 *  5. Reschedule: shows available slots for same service/staff, lets
 *     customer pick a new time, saves it, fires notification.
 *
 * Shortcode: [yatoon_manage_booking]
 * Add this shortcode to any page (e.g. "Manage Booking").
 * Set the page URL in Settings -> Email -> Manage Booking Page.
 */

if ( ! defined( 'ABSPATH' ) ) { exit;
}

// Method groups extracted for readability (identical behaviour -- PHP traits
// are compile-time composition, not runtime indirection).
require_once __DIR__ . '/manage-booking/trait-yatoon-manage-tokens.php';
require_once __DIR__ . '/manage-booking/trait-yatoon-manage-lookup.php';
require_once __DIR__ . '/manage-booking/trait-yatoon-manage-render.php';
require_once __DIR__ . '/manage-booking/trait-yatoon-manage-services.php';
require_once __DIR__ . '/manage-booking/trait-yatoon-manage-square.php';
require_once __DIR__ . '/manage-booking/trait-yatoon-manage-lifecycle.php';

class Yatoon_Manage_Booking {

    // Domain-grouped method sets. See includes/manage-booking/ -- behaviour is identical
    // to having these methods written out here; the split is for readability.
    use Yatoon_Manage_Tokens, Yatoon_Manage_Lookup, Yatoon_Manage_Render, Yatoon_Manage_Services, Yatoon_Manage_Square, Yatoon_Manage_Lifecycle;

    // --- Singleton -----------------------------------------------------------

    private static $instance = null;

    private function __construct() {
        add_shortcode( 'yatoon_manage_booking', array( $this, 'render_shortcode' ) );

        add_action( 'yatoon_run_job_customer_cancel_notice', array( $this, 'run_cancel_notice' ) );
        add_action( 'yatoon_customer_cancel_notice_fallback', array( $this, 'run_cancel_notice' ) );

        // AJAX handlers (nopriv = unauthenticated customers)
        add_action( 'wp_ajax_nopriv_yatoon_customer_cancel',     array( $this, 'ajax_cancel' ) );
        add_action( 'wp_ajax_yatoon_customer_cancel',            array( $this, 'ajax_cancel' ) );
        add_action( 'wp_ajax_nopriv_yatoon_customer_reschedule', array( $this, 'ajax_reschedule' ) );
        add_action( 'wp_ajax_yatoon_customer_reschedule',        array( $this, 'ajax_reschedule' ) );
        add_action( 'wp_ajax_nopriv_yatoon_get_reschedule_slots', array( $this, 'ajax_get_reschedule_slots' ) );
        add_action( 'wp_ajax_yatoon_get_reschedule_slots',        array( $this, 'ajax_get_reschedule_slots' ) );
        add_action( 'wp_ajax_nopriv_yatoon_get_manage_services',   array( $this, 'ajax_get_manage_services' ) );
        add_action( 'wp_ajax_yatoon_get_manage_services',          array( $this, 'ajax_get_manage_services' ) );
        add_action( 'wp_ajax_nopriv_yatoon_get_manage_service_staff', array( $this, 'ajax_get_manage_service_staff' ) );
        add_action( 'wp_ajax_yatoon_get_manage_service_staff',        array( $this, 'ajax_get_manage_service_staff' ) );
        add_action( 'wp_ajax_nopriv_yatoon_customer_change_services', array( $this, 'ajax_change_services' ) );
        add_action( 'wp_ajax_yatoon_customer_change_services',        array( $this, 'ajax_change_services' ) );

        // Add manage_token column on activation (handled in activator, but safe to ensure here too)
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'template_redirect', array( $this, 'maybe_redirect_token_to_manage_page' ), 1 );
    }

}

Yatoon_Manage_Booking::get_instance();
