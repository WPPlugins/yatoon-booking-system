<?php
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

if ( ! function_exists( 'yatoon_sanitize_setting' ) ) {
    function yatoon_sanitize_setting( $value ) {
        if (is_array($value)) {
            return array_map('yatoon_sanitize_setting', $value);
        }

        if (is_bool($value) || is_numeric($value)) {
            return $value;
        }

        return sanitize_textarea_field(wp_unslash($value));
    }
}

if ( ! function_exists( 'yatoon_square_availability_matches_requested_start' ) ) {
    /**
     * Square can return later openings inside the requested search window.
     * A later opening must never be treated as availability for the time the
     * customer selected (for example, 5:00 PM cannot satisfy 4:45 PM).
     */
    function yatoon_square_availability_matches_requested_start( $availability_start, $requested_start_timestamp ) {
        if ( empty( $availability_start ) ) {
            return false;
        }

        try {
            $availability_timestamp = ( new DateTimeImmutable( $availability_start ) )->getTimestamp();
        } catch ( Exception $e ) {
            return false;
        }

        return $availability_timestamp === (int) $requested_start_timestamp;
    }
}

// Method groups extracted for readability (identical behaviour -- PHP traits
// are compile-time composition, not runtime indirection).
require_once __DIR__ . '/ajax/trait-yatoon-ajax-availability.php';
require_once __DIR__ . '/ajax/trait-yatoon-ajax-booking.php';
require_once __DIR__ . '/ajax/trait-yatoon-ajax-notifications.php';
require_once __DIR__ . '/ajax/trait-yatoon-ajax-waitlist.php';
require_once __DIR__ . '/ajax/trait-yatoon-ajax-catalog.php';
require_once __DIR__ . '/ajax/trait-yatoon-ajax-operations.php';
require_once __DIR__ . '/ajax/trait-yatoon-ajax-diagnostics.php';
require_once __DIR__ . '/ajax/trait-yatoon-ajax-support.php';

class YATOON_Ajax {

    // Domain-grouped method sets. See includes/ajax/ -- behaviour is identical
    // to having these methods written out here; the split is for readability.
    use YATOON_Ajax_Availability, YATOON_Ajax_Booking, YATOON_Ajax_Notifications, YATOON_Ajax_Waitlist, YATOON_Ajax_Catalog, YATOON_Ajax_Operations, YATOON_Ajax_Diagnostics, YATOON_Ajax_Support;

    private $square_api;

    public function __construct() {
        // -- Per-location Square API init ---------------------------------------
        // When multi-location mode is on, resolve the Square Location ID from
        // the location passed in the request (availability checks, bookings).
        // Falls back to the global setting automatically via the constructor.
        $sq_location_id = '';
        if ( get_option( 'yatoon_multi_location_enabled', '0' ) === '1' ) {
            $raw_loc = isset( $_REQUEST['yatoon_location_id'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['yatoon_location_id'] ) ) : '';
            if ( $raw_loc !== '' ) {
                $sq_location_id = YATOON_Square_API::get_square_location_id_for( $raw_loc );
            }
        }
        $this->square_api = new YATOON_Square_API( $sq_location_id );

        // Frontend AJAX
        add_action('wp_ajax_yatoon_get_service_options', array($this, 'get_service_options'));
        add_action('wp_ajax_nopriv_yatoon_get_service_options', array($this, 'get_service_options'));

        add_action('wp_ajax_yatoon_get_available_staff', array($this, 'get_available_staff'));
        add_action('wp_ajax_nopriv_yatoon_get_available_staff', array($this, 'get_available_staff'));

        // Admin diagnostic
        add_action('wp_ajax_yatoon_diagnose_service', array($this, 'diagnose_service'));
        add_action('wp_ajax_yatoon_fix_variation_ids', array($this, 'fix_variation_ids'));

        add_action('wp_ajax_yatoon_get_available_times', array($this, 'get_available_times'));
        add_action('wp_ajax_nopriv_yatoon_get_available_times', array($this, 'get_available_times'));

        add_action('wp_ajax_yatoon_get_next_available', array($this, 'get_next_available'));
        add_action('wp_ajax_nopriv_yatoon_get_next_available', array($this, 'get_next_available'));

        add_action('wp_ajax_yatoon_create_booking', array($this, 'create_booking'));
        add_action('wp_ajax_nopriv_yatoon_create_booking', array($this, 'create_booking'));
        add_action('wp_ajax_yatoon_upload_design_reference', array($this, 'upload_design_reference'));
        add_action('wp_ajax_nopriv_yatoon_upload_design_reference', array($this, 'upload_design_reference'));
        add_action('yatoon_booking_created', array($this, 'finalize_design_reference'), 90, 1);
        add_action('yatoon_cleanup_design_uploads', array($this, 'cleanup_design_uploads'));
        if (!wp_next_scheduled('yatoon_cleanup_design_uploads')) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', 'yatoon_cleanup_design_uploads');
        }

        // Admin: toggle staff online booking status
        add_action('wp_ajax_yatoon_toggle_staff_bookable', array($this, 'toggle_staff_bookable'));

        // Admin: save service order
        add_action('wp_ajax_yatoon_update_service_order', array($this, 'update_service_order'));
        add_action('wp_ajax_yatoon_rebuild_staff_services', array($this, 'rebuild_staff_services'));

        // Admin: reorder services within a multi-service booking group
        add_action('wp_ajax_yatoon_reorder_booking_group', array($this, 'reorder_booking_group'));

        // Frontend: send contact message
        add_action('wp_ajax_yatoon_send_contact_message', array($this, 'send_contact_message'));
        add_action('wp_ajax_nopriv_yatoon_send_contact_message', array($this, 'send_contact_message'));

        // Frontend: join waitlist
        add_action('wp_ajax_yatoon_join_waitlist', array($this, 'join_waitlist'));
        add_action('wp_ajax_nopriv_yatoon_join_waitlist', array($this, 'join_waitlist'));
        // Admin: debug bookings for a specific date
        add_action('wp_ajax_yatoon_debug_date_bookings', array($this, 'debug_date_bookings'));
        // Admin: query Square API directly for a date+service
        add_action('wp_ajax_yatoon_debug_square_availability', array($this, 'debug_square_availability'));
        // Admin: cancel a booking (update local DB + cancel in Square)
        add_action('wp_ajax_yatoon_cancel_booking', array($this, 'cancel_booking_admin'));
        // Admin: permanently delete a single booking from local DB
        add_action('wp_ajax_yatoon_delete_single_booking', array($this, 'delete_single_booking'));
        // Admin: sync bookings from Square (pull status updates)
        add_action('wp_ajax_yatoon_sync_bookings_from_square', array($this, 'sync_bookings_from_square'));

        // 4.6.2: per-day open-slot counts for the week/month calendar density
        // bars. Public read endpoint - nonce checked and rate limited inside
        // the handler, same as the other nopriv availability endpoints.
        add_action('wp_ajax_yatoon_get_availability_density', array($this, 'get_availability_density'));
        add_action('wp_ajax_nopriv_yatoon_get_availability_density', array($this, 'get_availability_density'));
    }

}

/**
 * 4.6.2: version counter used to invalidate cached availability answers.
 *
 * The density transients key on this, so a booking write invalidates every
 * cached range at once instead of waiting out the TTL. The bump is hooked to
 * the booking lifecycle actions below, which covers the write paths in other
 * files too; the few-minute TTL stays as a backstop for any write path that
 * does not fire one of them (a direct SQL edit, an admin status change made
 * without the action).
 *
 * @return int
 */
function yatoon_availability_cache_version() {
    return (int) get_option( 'yatoon_availability_version', 1 );
}

/**
 * 4.6.2: invalidate every cached availability answer.
 *
 * @return void
 */
function yatoon_bump_availability_cache_version() {
    update_option( 'yatoon_availability_version', yatoon_availability_cache_version() + 1, false );
}

// 4.6.2: hook the bump onto the existing booking lifecycle actions rather than
// onto create_booking() alone - those actions already fire from the customer
// portal, the REST API, recurring bookings and the Square sync cron, so the
// density cache invalidates no matter which path wrote the booking.
add_action( 'yatoon_booking_created',     'yatoon_bump_availability_cache_version', 5 );
add_action( 'yatoon_booking_cancelled',   'yatoon_bump_availability_cache_version', 5 );
add_action( 'yatoon_booking_rescheduled', 'yatoon_bump_availability_cache_version', 5 );

// Endpoint groups moved into their own files for readability. They are
// required from exactly the position they used to occupy, so hook
// registration order is unchanged.
require_once __DIR__ . '/ajax/yatoon-ajax-staff-endpoints.php';
require_once __DIR__ . '/ajax/yatoon-ajax-public-endpoints.php';
require_once __DIR__ . '/ajax/yatoon-ajax-settings-endpoints.php';
