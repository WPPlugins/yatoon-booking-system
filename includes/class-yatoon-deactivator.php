<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Deactivator {

    public static function deactivate( $network_wide = false ) {
        // Network deactivation must clean up every site, not only the one the
        // network admin happens to be on.
        if ( $network_wide && is_multisite() ) {
            delete_site_option( 'yatoon_network_setup_pending' );
            $site_ids = get_sites( array( 'network_id' => get_current_network_id(), 'fields' => 'ids', 'number' => 0 ) );
            foreach ( $site_ids as $site_id ) {
                switch_to_blog( (int) $site_id );
                try {
                    $site_plugins = (array) get_option( 'active_plugins', array() );
                    if ( ! in_array( plugin_basename( YATOON_PLUGIN_FILE ), $site_plugins, true ) ) {
                        self::deactivate( false );
                    }
                } finally {
                    restore_current_blog();
                }
            }
            return;
        }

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
            'yatoon_checkout_reconcile_soon',
            'yatoon_checkout_queue_tick',
            'yatoon_square_refund_check',
            'yatoon_broadcast_continue',
            'yatoon_sync_square_data',
            'yatoon_sync_square_bookings_only',
            'yatoon_square_modifier_refresh',
            'yatoon_vagaro_reconcile',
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
            'yatoon_design_sweep_batch',
            'yatoon_cleanup_design_uploads',
            'yatoon_schema_maintenance',
            'yatoon_flush_conversion_events',
            'yatoon_apply_data_retention',
            'yatoon_daily_health_snapshot',
            'yatoon_cleanup_performance',
            'yatoon_private_design_migrate_batch',
            'yatoon_design_rename_batch',
            'yatoon_prune_backup_snapshots',
            'yatoon_create_scheduled_backup',
            'yatoon_continue_schedule_migration_463',
            'yatoon_walkins_cleanup',
            'yatoon_customer_cancel_notice_fallback',
            'yatoon_google_meet_fetch',
            'yatoon_loyalty_square_poll',
            'yatoon_square_oauth_refresh',
            'yatoon_cleanup_stripe_events',
            'yatoon_retry_square_webhook_sync',
            'yatoon_deliver_webhook',
            'yatoon_network_setup_batch',
        );
        foreach ( $hooks as $hook ) {
            wp_unschedule_hook( $hook );
        }

        delete_transient( 'yatoon_woocommerce_cleanup_schedule_checked' );
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( 'yatoon_woocommerce_cleanup', array(), 'yatoon' );
            as_unschedule_all_actions( 'yatoon_woocommerce_legacy_option_cleanup', array(), 'yatoon' );
        }

        // Inside switch_to_blog() the global rewrite object still belongs to the
        // original site, so flushing would save that site's rules here. Clear
        // them instead; WordPress rebuilds this site's rules on its next request.
        if ( function_exists( 'ms_is_switched' ) && ms_is_switched() ) {
            delete_option( 'rewrite_rules' );
        } else {
            flush_rewrite_rules();
        }
    }
}
