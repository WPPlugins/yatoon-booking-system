<?php
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
/**
 * The portal's AI reschedule assistant.
 *
 * Extracted from class-yatoon-customer-portal.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Portal_Assistant {

    /* ═══════════════════════════════════════════════════════════════
       AJAX: AI BOOKING ASSISTANT
       Customer types a free-text request in "My Appointments" (e.g. "next
       Thursday afternoon" or "actually just cancel it"). AI only classifies
       the intent and, for reschedule, extracts a date + time-of-day
       preference — it never sees or invents availability. Real data always
       has the final say: resolve_reschedule_slots() (the same code the
       manual date-picker uses) supplies the real open slots for reschedule,
       and cancel proposals read the booking's actual current time before
       ever being shown. Confirming a proposal calls the existing, unchanged
       handle_reschedule_booking() / handle_cancel_booking() — no new
       booking-mutation path is added by this assistant.
    ═══════════════════════════════════════════════════════════════ */

    public function handle_ai_assistant_message() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');
        if (function_exists('yatoon_public_rate_limit')) {
            yatoon_public_rate_limit('portal_ai_reschedule', 8, 10);
        }

        $customer = $this->get_customer_session();
        if (!$customer) { wp_send_json_error(array('code' => 'not_logged_in'));
        }

        if ( get_option( 'yatoon_ai_reschedule_assistant_enabled', '0' ) !== '1' ) {
            wp_send_json_error( array( 'message' => __( 'The AI assistant is turned off.', 'yatoon-booking-system' ) ) );
        }
        if ( ! class_exists( 'YATOON_AI' ) || ! YATOON_AI::is_text_available() ) {
            wp_send_json_error( array(
                'message'      => class_exists( 'YATOON_AI' ) ? YATOON_AI::status_message() : __( 'AI is not available on this site.', 'yatoon-booking-system' ),
                'ai_unavailable' => true,
            ) );
        }

        $booking_id    = sanitize_text_field( wp_unslash( $_POST['booking_id'] ?? '' ) );
        $message       = trim( sanitize_textarea_field( wp_unslash( $_POST['message'] ?? '' ) ) );
        $message_length = function_exists( 'mb_strlen' ) ? mb_strlen( $message ) : strlen( $message );
        if ( ! $booking_id || $message_length < 2 ) {
            wp_send_json_error( array( 'message' => __( "Tell us what you'd like to do with this appointment.", 'yatoon-booking-system' ) ) );
        }
        if ( $message_length > 400 ) {
            wp_send_json_error( array( 'message' => __( 'That message is a bit long — try a shorter description.', 'yatoon-booking-system' ) ) );
        }

        $ai = new YATOON_AI();
        $consent_receipt = sanitize_text_field( wp_unslash( $_POST['ai_consent_receipt'] ?? '' ) );
        if ( ! $ai->consume_consent_receipt( $consent_receipt ) ) {
            wp_send_json_error( array( 'message' => __( 'Please agree before sending your request to the configured third-party AI provider.', 'yatoon-booking-system' ) ) );
        }
        $screened = $ai->screen_ai_input( $message );
        if ( ! empty( $screened['blocked'] ) ) {
            wp_send_json_error( array( 'message' => __( 'For your privacy, remove payment-card, password, or account details before using the AI helper.', 'yatoon-booking-system' ) ) );
        }
        $message = trim( (string) $screened['safe_text'] );
        $privacy_notice = ! empty( $screened['redacted'] )
            ? __( 'A sentence containing health information was kept on this device and was not sent to the AI provider. Contact the salon directly for advice involving allergies, pregnancy, medication, or other health needs.', 'yatoon-booking-system' )
            : '';
        $safe_length = function_exists( 'mb_strlen' ) ? mb_strlen( $message ) : strlen( $message );
        if ( $safe_length < 2 ) {
            wp_send_json_success( array(
                'need_clarification' => true,
                'reply'              => $privacy_notice,
                'privacy_notice'     => $privacy_notice,
                'local_only'         => true,
            ) );
        }

        $today_local = current_time( 'Y-m-d' );
        $tz_name     = yatoon_timezone_string();

        $prompt  = "Today's date is {$today_local} ({$tz_name} timezone). ";
        $prompt .= "A salon customer is managing an existing appointment and wrote this request in their own words:\n\n\"" . $message . "\"\n\n";
        $prompt .= 'First classify their intent as exactly one of "reschedule", "cancel", or "unclear". ';
        $prompt .= 'If the intent is "reschedule", also work out ONE target calendar date (the next sensible upcoming date matching what they described — if they name a weekday with no date, use the next occurrence of that weekday; treat "today"/"tomorrow" literally) and a rough time-of-day preference. ';
        $prompt .= 'Respond with ONLY a compact JSON object, no other text, no markdown fencing, in exactly this shape: {"intent":"reschedule","date":"YYYY-MM-DD","time_pref":"morning","exact_time":null,"clarify":null}. time_pref must be one of "morning","afternoon","evening","any". If the customer gave a specific time, set exact_time to a 24-hour "HH:MM" value and leave time_pref as "any". For "cancel" intent, leave date/time_pref/exact_time null. If you cannot confidently classify the intent or determine a date for a reschedule, set intent to "unclear" and set "clarify" to a short one-sentence follow-up question written in the same language as the customer message, leaving the other fields null.';

        $ai->enforce_global_ai_cap();
        $raw = $ai->quick_generate_text( $prompt, 'You classify a short customer message about an existing salon appointment and, for reschedule requests, extract a structured date/time preference. You never invent appointment availability or perform any action yourself — a separate system checks real data and the customer must confirm before anything changes.' );
        if ( is_wp_error( $raw ) ) {
            wp_send_json_error( array( 'message' => $raw->get_error_message(), 'privacy_notice' => $privacy_notice ) );
        }

        $parsed = $this->parse_ai_json_object( $raw );
        $intent = is_array( $parsed ) ? sanitize_key( $parsed['intent'] ?? 'unclear' ) : 'unclear';

        if ( ! $parsed || 'unclear' === $intent || ! empty( $parsed['clarify'] ) ) {
            wp_send_json_success( array(
                'need_clarification' => true,
                'reply' => ( isset( $parsed['clarify'] ) && '' !== trim( (string) $parsed['clarify'] ) )
                    ? sanitize_text_field( $parsed['clarify'] )
                    : __( "Sorry, I didn't catch that — could you tell me what you'd like to do? For example: \"next Thursday afternoon\" or \"cancel it\".", 'yatoon-booking-system' ),
                'privacy_notice' => $privacy_notice,
            ) );
        }

        if ( 'cancel' === $intent ) {
            $summary = $this->describe_booking_time( $booking_id, $customer );
            if ( null === $summary ) {
                wp_send_json_error( array( 'message' => __( 'Booking not found.', 'yatoon-booking-system' ) ) );
            }
            wp_send_json_success( array(
                'proposal' => array(
                    'type'       => 'cancel',
                    'booking_id' => $booking_id,
                    'summary'    => $summary,
                ),
                'reply' => sprintf(
                    /* translators: %s: existing appointment date/time */
                    __( 'Want me to cancel your %s appointment?', 'yatoon-booking-system' ),
                    $summary
                ),
                'privacy_notice' => $privacy_notice,
            ) );
        }

        // intent === 'reschedule' from here on.
        $date = sanitize_text_field( $parsed['date'] ?? '' );
        if ( ! yatoon_is_valid_date( $date ) || $date < $today_local ) {
            wp_send_json_success( array(
                'need_clarification' => true,
                'reply' => __( 'I couldn\'t work out a valid upcoming date from that — could you name a specific day, like "this Friday" or a calendar date?', 'yatoon-booking-system' ),
                'privacy_notice' => $privacy_notice,
            ) );
        }

        $result = $this->resolve_reschedule_slots( $booking_id, $customer, $date );
        if ( isset( $result['error'] ) ) {
            wp_send_json_success( array(
                'need_clarification' => true,
                'reply' => sprintf(
                    /* translators: 1: requested date, 2: reason there are no slots */
                    __( 'I checked %1$s, but %2$s Want to try a different day?', 'yatoon-booking-system' ),
                    gmdate( 'M j', strtotime( $date ) ),
                    lcfirst( $result['error'] )
                ),
                'privacy_notice' => $privacy_notice,
            ) );
        }

        $slots      = (array) $result['slots'];
        $time_pref  = sanitize_key( $parsed['time_pref'] ?? 'any' );
        $exact_time = sanitize_text_field( $parsed['exact_time'] ?? '' );
        $chosen     = $this->pick_best_reschedule_slot( $slots, $time_pref, $exact_time );

        if ( ! $chosen ) {
            wp_send_json_success( array(
                'need_clarification' => true,
                'reply' => sprintf(
                    /* translators: %s: requested date */
                    __( "I don't see any open times on %s. Want to try a different day?", 'yatoon-booking-system' ),
                    gmdate( 'M j', strtotime( $date ) )
                ),
                'privacy_notice' => $privacy_notice,
            ) );
        }

        wp_send_json_success( array(
            'proposal' => array(
                'type'       => 'reschedule',
                'date'       => $date,
                'date_label' => gmdate( 'l, M j', strtotime( $date ) ),
                'start_at'   => $chosen['start_at'],
                'display'    => $chosen['display'],
                'staff_ids'  => $chosen['staff_ids'] ?? array(),
            ),
            'reply' => sprintf(
                /* translators: 1: weekday + date, 2: proposed time */
                __( 'How about %1$s at %2$s?', 'yatoon-booking-system' ),
                gmdate( 'l, M j', strtotime( $date ) ),
                $chosen['display']
            ),
            'privacy_notice' => $privacy_notice,
        ) );
    }

    /**
     * Parse a JSON object out of raw AI text, tolerating stray prose or code
     * fences the model may add despite instructions.
     */
    private function parse_ai_json_object( $text ) {
        $text = trim( wp_strip_all_tags( (string) $text ) );
        $text = trim( str_replace( array( '```json', '```' ), '', $text ) );
        $start = strpos( $text, '{' );
        $end   = strrpos( $text, '}' );
        if ( false === $start || false === $end || $end < $start ) {
            return null;
        }
        $json    = substr( $text, $start, $end - $start + 1 );
        $decoded = json_decode( $json, true );
        return is_array( $decoded ) ? $decoded : null;
    }
}
