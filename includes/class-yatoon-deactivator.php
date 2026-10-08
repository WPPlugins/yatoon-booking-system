<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Deactivator {

    public static function deactivate() {
        // Published asset copies are a cache, not data. Leaving them in uploads
        // after the plugin is switched off would be litter the site owner never
        // asked for and would have no way to know about.
        if ( class_exists( 'YATOON_Asset_Fingerprint' ) ) {
            YATOON_Asset_Fingerprint::flush();
        }

        // Clear every argument variant, including booking-specific one-shot jobs.
        // Only plugin-owned hooks are removed; queued business records remain intact.
        $hooks = array(
            'yatoon_checkout_reconcile',
            'yatoon_sync_square_data',
            'yatoon_sync_square_bookings_only',
            'yatoon_check_waitlist_availability',
            'yatoon_send_reminders',
            'yatoon_send_review_requests',
            'yatoon_send_reminder',
            'yatoon_send_review_request',
            'yatoon_send_rating_request',
            'yatoon_send_no_show_followup',
            'yatoon_process_jobs',
            'yatoon_process_jobs_now',
            'yatoon_woocommerce_cleanup',
            'yatoon_woocommerce_legacy_option_cleanup',
            'yatoon_prune_funnel_events',
            'yatoon_design_cleanup_batch',
            'yatoon_cleanup_design_uploads',
            'yatoon_schema_maintenance',
            'yatoon_flush_conversion_events',
            'yatoon_apply_data_retention',
            'yatoon_daily_health_snapshot',
            'yatoon_cleanup_performance',
            'yatoon_private_design_migrate_batch',
            'yatoon_prune_backup_snapshots',
            'yatoon_create_scheduled_backup',
            'yatoon_continue_schedule_migration_463',
            'yatoon_customer_cancel_notice_fallback',
            'yatoon_google_meet_fetch',
            'yatoon_loyalty_square_poll',
            'yatoon_square_oauth_refresh',
            'yatoon_cleanup_stripe_events',
            'yatoon_retry_square_webhook_sync',
            'yatoon_deliver_webhook',
        );
        foreach ( $hooks as $hook ) {
            wp_unschedule_hook( $hook );
        }

        delete_transient( 'yatoon_woocommerce_cleanup_schedule_checked' );
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( 'yatoon_woocommerce_cleanup', array(), 'yatoon' );
            as_unschedule_all_actions( 'yatoon_woocommerce_legacy_option_cleanup', array(), 'yatoon' );
        }

        // Flush rewrite rules
        flush_rewrite_rules();
    }
}
