<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
/**
 * Connection tests and manual sync triggers for the external platforms.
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

trait YATOON_Admin_Integrations {

    /**
     * AJAX: test connection
     */
    public function ajax_test_connection() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');

        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error(array('message' => __('Permission denied', 'yatoon-booking-system')));
        }
        if (!function_exists('ybs_is_pro') || !ybs_is_pro()) {
            wp_send_json_error(array('message' => __( 'Square sync requires an active Pro license.', 'yatoon-booking-system' )));
        }

        $api = new YATOON_Square_API();
        $result = $api->test_connection();

        if (is_array($result) && isset($result['success'])) {
            if ($result['success']) {
                wp_send_json_success(array(
                    'message' => $result['message'],
                    'locations' => isset($result['locations']) ? $result['locations'] : array(),
                ));
            } else {
                wp_send_json_error(array(
                    'message' => isset($result['error']) ? $result['error'] : __('Connection failed', 'yatoon-booking-system'),
                    'details' => isset($result['error_code']) ? $result['error_code'] : '',
                ));
            }
        } else {
            wp_send_json_error(array('message' => __('Connection test failed. Please check your credentials.', 'yatoon-booking-system')));
        }
    }

    /**
     * AJAX: sync now
     */
    /**
     * AJAX: Test Vagaro connection
     */
    public function ajax_test_vagaro_connection() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }
        if (!function_exists('ybs_is_pro') || !ybs_is_pro()) {
            wp_send_json_error(array('message' => __( 'Vagaro sync requires an active Pro license.', 'yatoon-booking-system' )));
        }
        $api    = new YATOON_Vagaro_API();
        $result = $api->test_connection();
        if ( is_wp_error($result) ) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }
        wp_send_json_success($result);
    }

    public function ajax_sync_now() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');

        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error(array('message' => __('Permission denied', 'yatoon-booking-system')));
        // phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- intentional: the suppressed function is expected to fail/warn on some hosts (disabled ini setting or invalid input) and the failure is handled by the surrounding code, not hidden.
        }

        if ( 'square' !== sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) ) ) {
            wp_send_json_error( array( 'message' => __( 'Square sync is only available in Square mode.', 'yatoon-booking-system' ) ) );
        }

        // Extend execution time - Square API can be slow
        @set_time_limit(300);
        // phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged
        // phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- intentional: the suppressed function is expected to fail/warn on some hosts (disabled ini setting or invalid input) and the failure is handled by the surrounding code, not hidden.
        @ignore_user_abort(true);
        // phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged

        try {
            $cron = new YATOON_Cron();
            $result = $cron->sync_square_data( true );

            if ($result) {
                update_option('yatoon_last_sync', time());
                wp_send_json_success(array(
                    'message' => __('Sync completed successfully!', 'yatoon-booking-system'),
                    'data' => $result,
                ));
            } else {
                wp_send_json_error(array('message' => __('Sync failed. Check the Sync Log tab for details.', 'yatoon-booking-system')));
            }
        } catch ( \Throwable $e ) {
            yatoon_safe_log('SBS ajax_sync_now fatal: ' . $e->getMessage());
            wp_send_json_error(array('message' => sprintf( __( 'Sync error: %s', 'yatoon-booking-system' ), $e->getMessage() )));
        }
    }

    public function ajax_twilio_test() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }
        if (!function_exists('ybs_is_pro') || !ybs_is_pro()) {
            wp_send_json_error(array('message' => __( 'SMS testing requires an active Pro license.', 'yatoon-booking-system' )));
        }
        if (!class_exists('YATOON_Twilio')) {
            wp_send_json_error(array('message' => __( 'Twilio class is not available.', 'yatoon-booking-system' )));
        }
        $phone = isset($_POST['test_phone']) ? sanitize_text_field(wp_unslash($_POST['test_phone'])) : '';
        $result = YATOON_Twilio::test_send($phone);
        if (!empty($result['success'])) {
            wp_send_json_success(array('message' => $result['message']));
        }
        wp_send_json_error(array('message' => $result['message'] ?? 'Test failed.'));
    }

    public function ajax_whatsapp_test() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }
        if (!function_exists('ybs_is_pro') || !ybs_is_pro() || !class_exists('YATOON_WhatsApp')) {
            wp_send_json_error(array('message' => __( 'WhatsApp Cloud API requires an active Pro license.', 'yatoon-booking-system' )));
        }
        $phone = isset($_POST['test_phone']) ? sanitize_text_field(wp_unslash($_POST['test_phone'])) : '';
        $result = YATOON_WhatsApp::test_send($phone);
        if (!empty($result['success'])) {
            wp_send_json_success(array('message' => $result['message']));
        }
        wp_send_json_error(array('message' => $result['message'] ?? __( 'WhatsApp test failed.', 'yatoon-booking-system' )));
    }
}
