<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
/**
 * Gift card issuing, voiding, history and validation.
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

trait YATOON_Admin_Giftcards {

    public function ajax_create_gift_card() {
        check_ajax_referer('yatoon_gift_cards', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_commerce' ) ) { wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }
        if (!class_exists('YATOON_License') || !YATOON_License::is_pro()) { wp_send_json_error(array('message' => __( 'Gift Cards', 'yatoon-booking-system' )));
        }

        global $wpdb;
        $table_gc = esc_sql( $wpdb->prefix . 'yatoon_gift_cards' );
        $table_tx = esc_sql( $wpdb->prefix . 'yatoon_gift_card_transactions' );

        $amount = round(floatval($_POST['amount'] ?? 0), 2);
        if (!is_finite($amount) || $amount <= 0 || $amount > 99999999.99) { wp_send_json_error(array('message' => __( 'Invalid amount', 'yatoon-booking-system' )));
        }

        // Generate or validate code
        $custom_code = strtoupper(sanitize_text_field(wp_unslash($_POST['custom_code'] ?? '')));
        if ($custom_code !== '' && !preg_match('/^[A-Z0-9-]{1,32}$/D', $custom_code)) { wp_send_json_error(array('message' => __('Use 1–32 letters, digits or hyphens for the card code.', 'yatoon-booking-system'))); }
        if ($custom_code) {
            $exists = yatoon_db_get_var($wpdb->prepare('SELECT id FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_gc . ' WHERE code = %s', $custom_code));
            if ($exists) { wp_send_json_error(array('message' => __( 'This code is already in use. Please choose another.', 'yatoon-booking-system' )));
            }
            $code = $custom_code;
        } else {
            do {
                $code = strtoupper(substr(md5(uniqid(wp_rand(), true)), 0, 4))
                      . '-' . strtoupper(substr(md5(uniqid(wp_rand(), true)), 0, 4))
                      . '-' . strtoupper(substr(md5(uniqid(wp_rand(), true)), 0, 4));
            } while (yatoon_db_get_var($wpdb->prepare('SELECT id FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_gc . ' WHERE code = %s', $code)));
        }

        $expires   = sanitize_text_field(wp_unslash($_POST['expires'] ?? ''));
        if ($expires !== '') {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $expires, wp_timezone());
            if (!$date || $date->format('Y-m-d') !== $expires) { wp_send_json_error(array('message' => __('Invalid expiration date.', 'yatoon-booking-system'))); }
        }
        $rec_name  = sanitize_text_field(wp_unslash($_POST['recipient_name'] ?? ''));
        $rec_email = sanitize_email(wp_unslash($_POST['recipient_email'] ?? ''));
        $buyer     = sanitize_text_field(wp_unslash($_POST['purchased_by'] ?? ''));
        $message   = sanitize_textarea_field(wp_unslash($_POST['message'] ?? ''));

        $gc_id = YATOON_Gift_Cards::issue(array(
            'code'            => $code,
            'initial_amount'  => $amount,
            'balance'         => $amount,
            'purchased_by'    => $buyer,
            'purchased_email' => '',
            'recipient_name'  => $rec_name,
            'recipient_email' => $rec_email,
            'message'         => $message,
            'status'          => 'active',
            'expires_at'      => $expires ?: null,
        ));

        if (is_wp_error($gc_id)) { wp_send_json_error(array('message' => __('Gift card creation failed. No card was issued.', 'yatoon-booking-system'), 'error_code' => $gc_id->get_error_code())); }

        // Send email to recipient
        if ($rec_email) {
            $this->send_gift_card_email($code, $amount, $rec_name, $rec_email, $message, $expires);
        }

        wp_send_json_success(array('code' => $code, 'id' => $gc_id));
    }

    private function send_gift_card_email( $code, $amount, $rec_name, $rec_email, $message, $expires ) {
        $business  = get_option('yatoon_business_name', get_bloginfo('name'));
        $primary   = get_option('yatoon_primary_color', '#C2185B');
        $first     = $rec_name ? explode(' ', $rec_name)[0] : __( 'there', 'yatoon-booking-system' );
        $exp_line  = $expires ? '<p style="font-size:13px;color:#6b7280;">' . esc_html__( 'Expires:', 'yatoon-booking-system' ) . ' ' . esc_html( gmdate('F j, Y', strtotime($expires)) ) . '</p>' : '';
        $msg_line  = $message ? '<p style="font-size:14px;color:#374151;font-style:italic;">"' . esc_html($message) . '"</p>' : '';

        $html = '
<div style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;max-width:520px;margin:0 auto;padding:32px 24px;color:#111827;">
    <h2 style="font-size:22px;font-weight:700;margin:0 0 8px;">' . esc_html__( 'You received a gift card!', 'yatoon-booking-system' ) . '</h2>
    <p style="font-size:15px;color:#374151;margin:0 0 24px;">' . sprintf( esc_html__( 'Hi %1$s, you have received a gift card for %2$s!', 'yatoon-booking-system' ), esc_html($first), esc_html($business) ) . '</p>
    ' . $msg_line . '
    <div style="background:#f9fafb;border:2px dashed #e5e7eb;border-radius:12px;padding:24px;text-align:center;margin:20px 0;">
        <div style="font-size:13px;color:#9ca3af;margin-bottom:8px;">' . esc_html__( 'YOUR GIFT CARD CODE', 'yatoon-booking-system' ) . '</div>
        <div style="font-family:monospace;font-size:28px;font-weight:700;letter-spacing:.1em;color:#111827;">' . esc_html($code) . '</div>
        <div style="font-size:22px;font-weight:700;color:' . esc_attr($primary) . ';margin-top:8px;">$' . number_format($amount, 2) . '</div>
        ' . $exp_line . '
    </div>
    <p style="font-size:14px;color:#6b7280;">' . esc_html__( 'Enter this code at checkout when booking your appointment online.', 'yatoon-booking-system' ) . '</p>
    <p style="font-size:12px;color:#9ca3af;border-top:1px solid #f3f4f6;padding-top:16px;margin-top:24px;">' . sprintf( esc_html__( 'This gift card was issued by %s.', 'yatoon-booking-system' ), esc_html($business) ) . '</p>
</div>';

        wp_mail($rec_email, sprintf( __( 'You have a gift card for %s', 'yatoon-booking-system' ), $business ), $html, array('Content-Type: text/html; charset=UTF-8'));
    }

    public function ajax_void_gift_card() {
        check_ajax_referer('yatoon_gift_cards', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_commerce' ) ) { wp_send_json_error();
        }
        if (!class_exists('YATOON_License') || !YATOON_License::is_pro()) { wp_send_json_error(array('message' => __( 'Gift Cards', 'yatoon-booking-system' )));
        }
        global $wpdb;
        $id = absint($_POST['id'] ?? 0);
        $exists = yatoon_db_get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}yatoon_gift_cards WHERE id=%d", $id));
        if (!$exists || false === yatoon_db_update($wpdb->prefix . 'yatoon_gift_cards', array('status' => 'void'), array('id' => $id))) { wp_send_json_error(array('message' => __('Gift card could not be voided.', 'yatoon-booking-system'))); }
        wp_send_json_success();
    }

    public function ajax_get_gift_card_history() {
        check_ajax_referer('yatoon_gift_cards', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_commerce' ) ) { wp_send_json_error();
        }
        if (!class_exists('YATOON_License') || !YATOON_License::is_pro()) { wp_send_json_error(array('message' => __( 'Gift Cards', 'yatoon-booking-system' )));
        }
        global $wpdb;
        $id  = absint($_POST['id'] ?? 0);
        $txs = yatoon_db_get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_gift_card_transactions WHERE gift_card_id = %d ORDER BY created_at DESC",
            $id
        ));
        wp_send_json_success(array('transactions' => $txs));
    }

    public function ajax_validate_gift_card() {
        check_ajax_referer('yatoon_frontend_nonce', 'nonce');
        if ( function_exists( 'yatoon_public_rate_limit' ) ) {
            yatoon_public_rate_limit( 'gift_card_validate', 8, 10 );
        }
        if (!class_exists('YATOON_License') || !YATOON_License::is_pro()) { wp_send_json_error(array('message' => __( 'Gift Cards', 'yatoon-booking-system' )));
        }
        global $wpdb;
        $code  = strtoupper(sanitize_text_field(wp_unslash($_POST['code'] ?? '')));
        $table = esc_sql( $wpdb->prefix . 'yatoon_gift_cards' );
        $gc    = yatoon_db_get_row($wpdb->prepare('SELECT * FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . ' WHERE code = %s LIMIT 1', $code));

        // Keep invalid-card responses indistinguishable so this endpoint cannot be used as a card-number oracle.
        if ( ! $gc || 'active' !== $gc->status || YATOON_Gift_Cards::expired( $gc->expires_at ) || floatval( $gc->balance ) <= 0 ) {
            wp_send_json_error( array( 'message' => __( 'This gift card could not be applied. Check the code or contact the business.', 'yatoon-booking-system' ) ) );
        }

        wp_send_json_success(array(
            'balance' => floatval($gc->balance),
            'code'    => $gc->code,
            'message' => sprintf(
                /* translators: %s: remaining gift card balance, already formatted. */
                __('Gift card valid! Balance: %s', 'yatoon-booking-system'),
                '$' . number_format($gc->balance, 2)
            ),
        ));
    }
}
