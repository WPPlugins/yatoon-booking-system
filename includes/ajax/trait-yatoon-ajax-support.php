<?php
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
/**
 * Shared request plumbing: contact form, rate limiting, bot checks, mail.
 *
 * Extracted from class-yatoon-ajax.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Ajax_Support {

    /**
     * Send contact message (Text Us form)
     */
    public function send_contact_message() {
        check_ajax_referer('yatoon_frontend_nonce', 'nonce');

        $this->enforce_public_rate_limit('contact', 5, 10);

        $name    = isset($_POST['name']) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
        $phone   = isset($_POST['phone']) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
        $message = isset($_POST['message']) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';

        if (empty($name) || empty($phone) || empty($message)) {
            wp_send_json_error(array('message' => __( 'All fields required', 'yatoon-booking-system' )));
        }

        $client_ip = $this->get_client_ip();

        // Save to database. An in-place upgrade can encounter a legacy site
        // whose contact table was never created; repair the idempotent schema
        // once and retry instead of returning a blank/HTML response that the
        // chat cannot explain to the visitor.
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_contact_messages';
        $contact_data = array(
            'name'       => $name,
            'phone'      => $phone,
            'message'    => $message,
            'ip_address' => $client_ip,
            'created_at' => current_time('mysql'),
        );
        $saved = yatoon_db_insert($table, $contact_data);
        if ( false === $saved && $this->repair_missing_table( $table ) ) {
            $saved = yatoon_db_insert($table, $contact_data);
        }
        if ( false === $saved ) {
            wp_send_json_error(array('message' => __( 'The message could not be saved. Please try again in a moment.', 'yatoon-booking-system' )));
        }

        // Send email notification
        $to      = get_option('yatoon_contact_email', '');
        $business_name = get_option('yatoon_business_name', 'Your Business');
        $subject = '[' . $business_name . '] New contact message from ' . $name;
        $body    = "Name: {$name}\n";
        $body   .= "Phone: {$phone}\n";
        $body   .= "Message:\n{$message}\n\n";
        $body   .= "---\n";
        $body   .= 'Sent from: ' . home_url() . "\n";
        $body   .= 'IP: ' . $client_ip;

        // The message is already saved, so the visitor is done. Handing the mail
        // to shutdown means a slow or misconfigured SMTP host cannot hold the
        // chat window on "Sending..." - which is exactly what it used to do.
        $this->send_mail_after_response( $to, $subject, $body );

        wp_send_json_success(array('message' => __( 'Message sent', 'yatoon-booking-system' )));
    }

    /**
     * Recreate the schema only when a table is genuinely absent, at most once an
     * hour for the whole site.
     *
     * This path is reachable by anonymous visitors, and install_schema() runs a
     * dozen dbDelta() calls, so it must never be the generic answer to "the
     * insert returned false" - a deadlock or an over-long field would otherwise
     * let a visitor trigger a full schema rebuild on demand.
     *
     * @param string $table Fully prefixed table name.
     * @return bool True when a repair actually ran.
     */
    private function repair_missing_table( $table ) {
        global $wpdb;

        if ( ! class_exists( 'YATOON_Activator' ) || ! method_exists( 'YATOON_Activator', 'install_schema' ) ) {
            return false;
        }
        // Only a missing table justifies the rebuild.
        if ( $table === yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
            return false;
        }
        if ( get_transient( 'yatoon_schema_repair_lock' ) ) {
            return false;
        }
        set_transient( 'yatoon_schema_repair_lock', 1, HOUR_IN_SECONDS );

        YATOON_Activator::install_schema();
        return true;
    }

    /**
     * Queue an email to go out once the response has already been returned.
     *
     * @param string $to      Recipient.
     * @param string $subject Subject line.
     * @param string $body    Message body.
     */
    private function send_mail_after_response( $to, $subject, $body ) {
        if ( ! is_email( $to ) ) {
            return;
        }

        // Belt and braces for servers without PHP-FPM: never let PHPMailer sit
        // on a dead SMTP socket for the default 300 seconds.
        add_action(
            'phpmailer_init',
            static function ( $phpmailer ) {
                $phpmailer->Timeout = 15;
            }
        );

        add_action(
            'shutdown',
            static function () use ( $to, $subject, $body ) {
                // Flush the JSON we already wrote and close the connection, so
                // the browser is free while the mail is handed to the MTA.
                if ( function_exists( 'fastcgi_finish_request' ) ) {
                    fastcgi_finish_request();
                }
                wp_mail( $to, $subject, $body );
            },
            0
        );
    }

    private function get_client_ip() {
        return YATOON_Request_Guard::client_ip();
    }

    /**
     * Verify a Cloudflare Turnstile token server-side.
     * Invisible to real visitors - only blocks requests that never solved
     * the challenge a real browser runs automatically in the background.
     */
    private function verify_turnstile( $token ) {
        $secret = YATOON_Crypto::get_option('yatoon_turnstile_secret_key', '');
        if (empty($secret) || empty($token)) {
            return false;
        }
        // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Explicitly configured Turnstile verification API, not static asset offloading.
        $response = wp_remote_post('https://challenges.cloudflare.com/turnstile/v0/siteverify', array(
            'body'    => array(
                'secret'   => $secret,
                'response' => $token,
                'remoteip' => $this->get_client_ip(),
            ),
            'timeout' => 10,
        ));
        if (is_wp_error($response)) {
            // Fail open on network errors - don't block real customers because
            // Cloudflare's endpoint had a hiccup.
            return get_option('yatoon_turnstile_fail_closed', '0') !== '1';
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        return !empty($body['success']);
    }

    private function normalize_phone_digits( $phone ) {
        return YATOON_Request_Guard::normalize_phone_digits( $phone );
    }

    private function enforce_public_rate_limit( $scope, $limit = 5, $minutes = 10 ) {
        YATOON_Request_Guard::enforce( $scope, $limit, $minutes );
    }
}
