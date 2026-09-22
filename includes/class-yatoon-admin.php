<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Method groups extracted for readability (identical behaviour -- PHP traits
// are compile-time composition, not runtime indirection).
require_once __DIR__ . '/admin/trait-yatoon-admin-menu.php';
require_once __DIR__ . '/admin/trait-yatoon-admin-settings.php';
require_once __DIR__ . '/admin/trait-yatoon-admin-onboarding.php';
require_once __DIR__ . '/admin/trait-yatoon-admin-catalog.php';
require_once __DIR__ . '/admin/trait-yatoon-admin-bookings.php';
require_once __DIR__ . '/admin/trait-yatoon-admin-clients.php';
require_once __DIR__ . '/admin/trait-yatoon-admin-exports.php';
require_once __DIR__ . '/admin/trait-yatoon-admin-giftcards.php';
require_once __DIR__ . '/admin/trait-yatoon-admin-forms.php';
require_once __DIR__ . '/admin/trait-yatoon-admin-integrations.php';
require_once __DIR__ . '/admin/trait-yatoon-admin-assets.php';

class YATOON_Admin {

    // Domain-grouped method sets. See includes/admin/ -- behaviour is identical
    // to having these methods written out here; the split is for readability.
    use YATOON_Admin_Menu, YATOON_Admin_Settings, YATOON_Admin_Onboarding, YATOON_Admin_Catalog, YATOON_Admin_Bookings, YATOON_Admin_Clients, YATOON_Admin_Exports, YATOON_Admin_Giftcards, YATOON_Admin_Forms, YATOON_Admin_Integrations, YATOON_Admin_Assets;

    private $square_api;

    public function __construct() {
        $this->square_api = new YATOON_Square_API();

        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_post_yatoon_quick_start_save', array($this, 'handle_quick_start_save'));
        add_action('admin_post_yatoon_wizard_save',    array($this, 'handle_wizard_save'));
        add_action('admin_post_yatoon_dismiss_wizard', array($this, 'handle_wizard_dismiss'));
        add_action('admin_post_yatoon_start_test_booking', array($this, 'handle_start_test_booking'));
        add_action('admin_notices', array($this, 'show_wizard_notice'));
        add_action('admin_init', array($this, 'register_settings'));
        // Brand & Colors uses WordPress' Settings API (options.php), rather
        // than the admin-post handler used by the older Settings tab. Watch
        // those saved visual fields so a real Brand save becomes a pending
        // Custom theme just like a save from the other appearance entry point.
        add_action( 'updated_option', array( $this, 'mark_custom_theme_from_brand_option_update' ), 10, 3 );
        // Redirect back to plugin page after options.php saves yatoon_settings
        add_action('admin_init', array($this, 'redirect_after_settings_save'));
        add_action('admin_notices', array($this, 'maybe_render_setup_notice'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_action('admin_post_yatoon_save_business_hours', array($this, 'handle_save_business_hours'));
        add_action('admin_post_yatoon_save_ai_settings', array($this, 'handle_save_ai_settings'));
        add_action('wp_ajax_yatoon_test_connection', array($this, 'ajax_test_connection'));
        add_action('wp_ajax_yatoon_test_vagaro_connection', array($this, 'ajax_test_vagaro_connection'));
        add_action('wp_ajax_yatoon_sync_now', array($this, 'ajax_sync_now'));
        add_action('wp_ajax_yatoon_delete_service', array($this, 'ajax_delete_service'));
        add_action('wp_ajax_yatoon_get_staff_services', array($this, 'ajax_get_staff_services'));
        add_action('wp_ajax_yatoon_update_staff_services', array($this, 'ajax_update_staff_services'));
        add_action('wp_ajax_yatoon_update_option', array($this, 'ajax_update_option'));
        add_action('wp_ajax_yatoon_save_general_settings', array($this, 'ajax_save_general_settings'));
        add_action('wp_ajax_yatoon_save_custom_theme', array($this, 'ajax_save_custom_theme'));
        add_action('wp_ajax_yatoon_apply_custom_theme', array($this, 'ajax_apply_custom_theme'));
        add_action('wp_ajax_yatoon_rename_custom_theme', array($this, 'ajax_rename_custom_theme'));
        add_action('wp_ajax_yatoon_delete_custom_theme', array($this, 'ajax_delete_custom_theme'));
        add_action('wp_ajax_yatoon_create_staff_portal_page', array($this, 'ajax_create_staff_portal_page'));
        add_action('wp_ajax_yatoon_add_option',    array($this, 'ajax_add_option'));
        add_action('wp_ajax_yatoon_delete_option', array($this, 'ajax_delete_option'));
        add_action('wp_ajax_yatoon_get_service_options', array($this, 'ajax_get_service_options'));
        add_action('wp_ajax_yatoon_reorder_options', array($this, 'ajax_reorder_options'));
        add_action('wp_ajax_yatoon_get_addon_options', array($this, 'ajax_get_addon_options'));
        add_action('wp_ajax_yatoon_delete_bookings', array($this, 'ajax_delete_bookings'));
        add_action('wp_ajax_yatoon_delete_single_booking', array($this, 'ajax_delete_single_booking'));
        add_action('wp_ajax_yatoon_export_bookings', array($this, 'ajax_export_bookings'));
        add_action('wp_ajax_yatoon_delete_waitlist', array($this, 'ajax_delete_waitlist'));
        add_action('wp_ajax_yatoon_export_waitlist', array($this, 'ajax_export_waitlist'));
        add_action('wp_ajax_yatoon_export_reports', array($this, 'ajax_export_reports'));
        add_action('wp_ajax_yatoon_export_reports_pdf', array($this, 'ajax_export_reports_pdf'));
        add_action('wp_ajax_yatoon_check_waitlist_now', array($this, 'ajax_check_waitlist_now'));
        add_action('wp_ajax_yatoon_notify_waitlist_customer', array($this, 'ajax_notify_waitlist_customer'));
        add_action('wp_ajax_yatoon_delete_messages', array($this, 'ajax_delete_messages'));
        add_action('wp_ajax_yatoon_export_messages', array($this, 'ajax_export_messages'));
        add_action('wp_ajax_yatoon_get_service', array($this, 'ajax_get_service'));
        add_action('wp_ajax_yatoon_save_service', array($this, 'ajax_save_service'));
        add_action('wp_ajax_yatoon_add_service_category', array($this, 'ajax_add_service_category'));
        add_action('wp_ajax_yatoon_save_service_category_order', array($this, 'ajax_save_service_category_order'));
        add_action('wp_ajax_yatoon_set_service_category_members', array($this, 'ajax_set_service_category_members'));
        add_action('wp_ajax_yatoon_rename_service_category', array($this, 'ajax_rename_service_category'));
        add_action('wp_ajax_yatoon_delete_service_category', array($this, 'ajax_delete_service_category'));
        add_action('wp_ajax_yatoon_save_service_images', array($this, 'ajax_save_service_images'));
        add_action('wp_ajax_yatoon_get_service_images', array($this, 'ajax_get_service_images'));
        add_action('wp_ajax_yatoon_save_form_field',    array($this, 'ajax_save_form_field'));
        add_action('wp_ajax_yatoon_delete_form_field',  array($this, 'ajax_delete_form_field'));
        add_action('wp_ajax_yatoon_toggle_form_field',  array($this, 'ajax_toggle_form_field'));
        add_action('wp_ajax_yatoon_reorder_form_fields',array($this, 'ajax_reorder_form_fields'));
        add_action('wp_ajax_yatoon_save_package',       array($this, 'ajax_save_package'));
        add_action('wp_ajax_yatoon_delete_package',     array($this, 'ajax_delete_package'));
        add_action('wp_ajax_yatoon_toggle_package',     array($this, 'ajax_toggle_package'));
        add_action('wp_ajax_yatoon_create_gift_card',        array($this, 'ajax_create_gift_card'));
        add_action('wp_ajax_yatoon_void_gift_card',          array($this, 'ajax_void_gift_card'));
        add_action('wp_ajax_yatoon_get_gift_card_history',   array($this, 'ajax_get_gift_card_history'));
        add_action('wp_ajax_yatoon_validate_gift_card',      array($this, 'ajax_validate_gift_card'));
        add_action('wp_ajax_nopriv_yatoon_validate_gift_card', array($this, 'ajax_validate_gift_card'));
        add_action('wp_ajax_yatoon_toggle_service', array($this, 'ajax_toggle_service'));
        add_action('wp_ajax_yatoon_update_booking_status', array($this, 'ajax_update_booking_status'));
        add_action('wp_ajax_yatoon_update_payment_status', array($this, 'ajax_update_payment_status'));
        add_action('wp_ajax_yatoon_front_desk_load_more', array($this, 'ajax_front_desk_load_more'));
        add_action('wp_ajax_yatoon_get_admin_reschedule_slots', array($this, 'ajax_get_admin_reschedule_slots'));
        add_action('wp_ajax_yatoon_admin_reschedule_booking', array($this, 'ajax_admin_reschedule_booking'));
        add_action('wp_ajax_yatoon_add_calendar_break', array($this, 'ajax_add_calendar_break'));
        add_action('wp_ajax_yatoon_delete_calendar_break', array($this, 'ajax_delete_calendar_break'));
        add_action('wp_ajax_yatoon_save_calendar_staff_filter', array($this, 'ajax_save_calendar_staff_filter'));
        add_action('wp_ajax_yatoon_save_calendar_timezone',     array($this, 'ajax_save_calendar_timezone'));
        add_action('wp_ajax_yatoon_send_payment_request', array($this, 'ajax_send_payment_request'));
        add_action('wp_ajax_yatoon_send_recall_email', array($this, 'ajax_send_recall_email'));
        add_action('wp_ajax_yatoon_twilio_test', array($this, 'ajax_twilio_test'));
        add_action('wp_ajax_yatoon_whatsapp_test', array($this, 'ajax_whatsapp_test'));
        add_action('wp_ajax_yatoon_save_client_notes', array($this, 'ajax_save_client_notes'));
        add_action('wp_ajax_yatoon_delete_clients', array($this, 'ajax_delete_clients'));
        add_action('wp_ajax_yatoon_toggle_addon_setting', array($this, 'ajax_toggle_addon_setting'));
        add_action('wp_ajax_yatoon_get_client',        array($this, 'ajax_get_client'));

        // Admin-post.php handlers for each settings tab
        add_action( 'admin_post_yatoon_save_general_settings',  array( $this, 'handle_save_general' ) );
        add_action( 'admin_post_yatoon_save_email_settings',    array( $this, 'handle_save_email' ) );
        add_action( 'admin_post_yatoon_save_sms_settings',      array( $this, 'handle_save_sms' ) );
        add_action( 'admin_post_yatoon_save_calendar_settings', array( $this, 'handle_save_calendar' ) );
        add_action( 'admin_post_yatoon_save_integrations_settings', array( $this, 'handle_save_integrations' ) );
        add_action( 'admin_post_yatoon_save_brand_settings',    array( $this, 'handle_save_brand' ) );

        // Reschedule cron when sync interval changes
        add_action('update_option_yatoon_sync_interval', array($this, 'reschedule_cron'), 10, 2);
        add_action('update_option_yatoon_auto_sync_enabled', array($this, 'reschedule_cron_on_toggle'), 10, 2);

        // Reschedule booking-only sync when its settings change
        add_action('update_option_yatoon_booking_sync_enabled',  array( 'YATOON_Cron', 'maybe_reschedule_booking_sync' ) );
        add_action('update_option_yatoon_booking_sync_interval', array( 'YATOON_Cron', 'maybe_reschedule_booking_sync' ) );
    }

}
