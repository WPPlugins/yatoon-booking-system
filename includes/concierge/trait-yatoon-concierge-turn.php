<?php
/**
 * The chat turn endpoint and its response sanitising.
 *
 * Extracted from class-yatoon-ai-concierge.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * Shared customer-facing AI runtime for Free and Pro.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Concierge_Turn {

    /**
     * What the widget may assume about an already-identified customer.
     *
     * The plugin already has a verified customer session - established by a
     * one-time code, Google, or Apple on the booking page - carried by a signed
     * HttpOnly cookie. When one is present, asking the same person in the same
     * browser to prove who they are again before showing their own appointment
     * is a hoop with nothing behind it, and retyping a name and phone number
     * that are already on file is the same. Only that customer's own details
     * are exposed here, exactly as the account page already shows them.
     *
     * @return array
     */
    private function signed_in_context() {
        $customer = null;
        if ( class_exists( 'YATOON_Customer_Portal' ) && method_exists( 'YATOON_Customer_Portal', 'get_instance' ) ) {
            $portal = YATOON_Customer_Portal::get_instance();
            if ( $portal && method_exists( $portal, 'current_customer' ) ) {
                $customer = $portal->current_customer();
            }
        }
        if ( ! is_array( $customer ) || empty( $customer ) ) {
            return null;
        }

        $name  = sanitize_text_field( (string) ( $customer['name'] ?? '' ) );
        $email = sanitize_email( (string) ( $customer['email'] ?? '' ) );
        $phone = sanitize_text_field( (string) ( $customer['phone'] ?? '' ) );

        // The portal writes this placeholder when a provider gave no name; it is
        // not something to greet somebody by.
        if ( 'Valued Customer' === $name ) {
            $name = '';
        }
        $parts = preg_split( '/\s+/u', trim( $name ) );

        return array(
            'name'      => $name,
            'firstName' => is_array( $parts ) && ! empty( $parts[0] ) ? $parts[0] : '',
            'email'     => is_email( $email ) ? $email : '',
            'phone'     => $phone,
        );
    }

    /* ---------------------------------------------------------------------
     * The conversation turn
     * ------------------------------------------------------------------ */

    public function ajax_turn() {
        check_ajax_referer( 'yatoon_frontend_nonce', 'nonce' );

        if ( ! self::is_enabled() ) {
            wp_send_json_error( array( 'message' => __( 'The chat assistant is not available right now.', 'yatoon-booking-system' ) ) );
        }

        // 4.7.2: the page scope is applied to the turn as well, not only to the
        // markup. A cached copy of a page the owner has since removed from the
        // scope would otherwise keep a fully working chat window alive on it.
        if ( ! self::request_page_in_scope() ) {
            wp_send_json_error( array(
                'code'    => 'out_of_scope',
                'message' => __( 'The chat assistant is not available on this page.', 'yatoon-booking-system' ),
            ) );
        }

        // Same shape as the service helper: burst, sustained, then the global cap.
        YATOON_Request_Guard::enforce( 'concierge_burst', 12, 1 );
        YATOON_Request_Guard::enforce( 'concierge_window', 45, 10 );

        $ai = YATOON_AI::instance();

        $receipt = isset( $_POST['ai_consent_receipt'] ) ? sanitize_text_field( wp_unslash( $_POST['ai_consent_receipt'] ) ) : '';
        if ( ! $ai->consume_consent_receipt( $receipt ) ) {
            wp_send_json_error( array( 'message' => YATOON_AI::consent_text() ) );
        }

        $message = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
        $message = mb_substr( trim( $message ), 0, 600 );
        if ( '' === $message ) {
            wp_send_json_error( array( 'message' => __( 'Tell me what you would like booked.', 'yatoon-booking-system' ) ) );
        }

        $state   = $this->read_json_post( 'state' );
        $history = $this->read_json_post( 'history' );

        // The catalog has to exist before the screener block below, because the
        // "everything was redacted" early return answers with a service list.
        $catalog = $this->catalog();
        if ( empty( $catalog['services'] ) ) {
            wp_send_json_error( array( 'message' => __( 'No bookable services are set up yet.', 'yatoon-booking-system' ) ) );
        }
        $draft = $this->validate_draft( isset( $state['draft'] ) && is_array( $state['draft'] ) ? $state['draft'] : array(), $catalog );

        // The screener redacts health sentences and hard-blocks card / password
        // / account patterns before a single byte leaves the site.
        $screened = $ai->screen_ai_input( $message );
        if ( ! empty( $screened['blocked'] ) ) {
            wp_send_json_error(
                array(
                    'message' => __( 'For your privacy I cannot pass on payment-card, password, or account details. Please rewrite that without them.', 'yatoon-booking-system' ),
                )
            );
        }
        // Do not silently remove a health concern and then recommend a cosmetic
        // service from what remains. That can sound like a safety judgment the
        // assistant is not qualified to make. Keep the health text on-site,
        // stop the AI turn, and offer a human handoff instead.
        $safe_message = isset( $screened['safe_text'] ) ? (string) $screened['safe_text'] : '';
        if ( ! empty( $screened['redacted'] ) || '' === trim( $safe_message ) ) {
            $is_cjk = (bool) preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $message );
            wp_send_json_success(
                array(
                    'reply'         => $this->clean_reply_for_client(
                        $is_cjk
                            ? __( '为了安全，我不能根据疼痛、肿胀、感染、过敏或其他健康情况推荐美甲项目。请先联系店员；如情况严重或持续，请咨询合适的医疗专业人员。', 'yatoon-booking-system' )
                            : __( 'For safety, I cannot recommend a nail service based on pain, swelling, infection, allergies, or another health concern. Please contact the salon first, and seek appropriate medical advice if it is severe or ongoing.', 'yatoon-booking-system' )
                    ),
                    'intent'        => 'faq',
                    'draft'         => $draft,
                    'need'          => 'none',
                    'services'      => array(),
                    'quick_replies' => array(),
                    'summary'       => $this->summarize( $draft, $catalog ),
                    'customer'      => $this->signed_in_context(),
                    'handoff'       => true,
                    'resume_booking' => ! empty( $draft['service_id'] ) || ! empty( $draft['cart'] ),
                    'local_answer'  => true,
                )
            );
        }

        // A negative quick reply such as "Not right now" is a conversation
        // stop, not a website question. Handle it locally so it cannot fall
        // through to the site-content fallback and paste a Home page into the
        // chat as though that were an answer.
        if ( $this->is_decline_message( $safe_message ) ) {
            $is_cjk = (bool) preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $safe_message );
            wp_send_json_success(
                array(
                    'reply'         => $this->clean_reply_for_client(
                        $is_cjk
                            ? __( '好的，准备好后随时回来。', 'yatoon-booking-system' )
                            : __( 'No problem. Come back whenever you are ready.', 'yatoon-booking-system' )
                    ),
                    'intent'        => 'faq',
                    'draft'         => $draft,
                    'need'          => 'none',
                    'services'      => array(),
                    'quick_replies' => array(),
                    'summary'       => $this->summarize( $draft, $catalog ),
                    'customer'      => $this->signed_in_context(),
                    'local_answer'  => true,
                )
            );
        }

        // Greetings and thanks do not need an external model. Keeping these
        // tiny social turns local makes the widget feel immediate and prevents
        // a provider outage from turning "thanks" into an unrelated fallback.
        if ( $this->is_gratitude_message( $safe_message ) ) {
            $is_cjk = (bool) preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $safe_message );
            wp_send_json_success(
                array(
                    'reply'         => $this->clean_reply_for_client(
                        $is_cjk
                            ? __( '不客气。需要选服务、预约、改期或取消时，随时告诉我。', 'yatoon-booking-system' )
                            : __( "You're welcome. I am here whenever you need help choosing a service or managing an appointment.", 'yatoon-booking-system' )
                    ),
                    'intent'        => 'faq',
                    'draft'         => $draft,
                    'need'          => 'none',
                    'services'      => array(),
                    'quick_replies' => array(),
                    'summary'       => $this->summarize( $draft, $catalog ),
                    'customer'      => $this->signed_in_context(),
                    'local_answer'  => true,
                )
            );
        }

        if ( $this->is_greeting_message( $safe_message ) ) {
            $is_cjk = (bool) preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $safe_message );
            wp_send_json_success(
                array(
                    'reply'         => $this->clean_reply_for_client(
                        $is_cjk
                            ? __( '你好！告诉我你想要的效果、长度、场合或大概时间，我可以帮你选服务并预约。', 'yatoon-booking-system' )
                            : __( 'Hi! Tell me the look, length, occasion, or timing you have in mind, and I can help you choose and book.', 'yatoon-booking-system' )
                    ),
                    'intent'        => 'book',
                    'draft'         => $draft,
                    'need'          => empty( $draft['service_id'] ) ? 'service' : $this->decide_need( $draft, $catalog ),
                    'services'      => empty( $draft['service_id'] ) ? $this->shortlist( $draft, array(), $catalog ) : array(),
                    'quick_replies' => array(),
                    'summary'       => $this->summarize( $draft, $catalog ),
                    'customer'      => $this->signed_in_context(),
                    'local_answer'  => true,
                )
            );
        }

        if ( $this->is_human_request( $safe_message ) ) {
            $is_cjk = (bool) preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $safe_message );
            wp_send_json_success(
                array(
                    'reply'         => $this->clean_reply_for_client(
                        $is_cjk
                            ? __( '可以。请给店里留言，工作人员会接着帮助你。', 'yatoon-booking-system' )
                            : __( 'Of course. Leave the salon a message and a team member will take it from here.', 'yatoon-booking-system' )
                    ),
                    'intent'        => 'faq',
                    'draft'         => $draft,
                    'need'          => 'none',
                    'services'      => array(),
                    'quick_replies' => array(),
                    'summary'       => $this->summarize( $draft, $catalog ),
                    'customer'      => $this->signed_in_context(),
                    'handoff'       => true,
                    'resume_booking' => ! empty( $draft['service_id'] ) || ! empty( $draft['cart'] ),
                    'local_answer'  => true,
                )
            );
        }

        // A typed request to reschedule or cancel is deterministic. Enter the
        // verified customer-portal flow directly instead of asking a model to
        // classify a security-sensitive action.
        $intent_hint = $this->infer_intent( $safe_message, $draft, $catalog );
        if ( 'manage' === $intent_hint && self::manage_available() ) {
            wp_send_json_success(
                array(
                    'reply'         => $this->clean_reply_for_client( __( 'I can help you securely find the appointment you want to reschedule or cancel.', 'yatoon-booking-system' ) ),
                    'intent'        => 'manage',
                    'draft'         => $draft,
                    'need'          => 'none',
                    'services'      => array(),
                    'quick_replies' => array(),
                    'summary'       => $this->summarize( $draft, $catalog ),
                    'customer'      => $this->signed_in_context(),
                    'local_answer'  => true,
                )
            );
        }

        // Once a service is known, joining its waitlist also needs no model.
        if ( 'waitlist' === $intent_hint && self::waitlist_available() && ! empty( $draft['service_id'] ) ) {
            wp_send_json_success(
                array(
                    'reply'         => $this->clean_reply_for_client( __( 'I can help you join the waitlist for that service.', 'yatoon-booking-system' ) ),
                    'intent'        => 'waitlist',
                    'draft'         => $draft,
                    'need'          => 'none',
                    'services'      => array(),
                    'quick_replies' => array(),
                    'summary'       => $this->summarize( $draft, $catalog ),
                    'customer'      => $this->signed_in_context(),
                    'local_answer'  => true,
                )
            );
        }

        // The browser adds the current customer message to its visible history
        // before posting the turn. Screen every historical line again on the
        // server, then remove that duplicate current line. Without this pass a
        // redacted health sentence could still reach the provider through the
        // history copy, and the model would see every new message twice.
        $history = $this->sanitize_history_for_ai( $history, $safe_message, $ai );

        // Hours, address and phone are structured local facts, so the exact
        // wording of those is computed here rather than left to the model.
        // It is handed to the model as authoritative text instead of replacing
        // the whole turn: answering "can I book Saturday, and where are you?"
        // with only an address - and wiping a half-finished booking off the
        // screen to do it - is worse than spending the request.
        $local_fact = $this->local_fact_turn( $safe_message, $draft, $catalog );
        $local_text = is_array( $local_fact ) && ! empty( $local_fact['reply'] ) ? $local_fact['reply'] : '';

        // The cap ends the request outright when it fires. If this turn already
        // has an answer computed from our own database, serve that instead of
        // telling a customer asking for opening hours that the AI is busy -
        // and do not spend a cap slot on a question that needs no provider.
        if ( method_exists( $ai, 'enforce_global_ai_cap' ) ) {
            if ( '' !== $local_text && $this->provider_cap_reached() ) {
                wp_send_json_success( $this->offline_turn( $safe_message, $draft, $catalog, $local_text ) );
            }
            $ai->enforce_global_ai_cap();
        }

        $prompt = $this->build_prompt( $safe_message, $draft, $state, $history, $catalog, $local_text );
        $system = $this->system_instruction( $catalog );
        $raw = $ai->quick_generate_text( $prompt, $system );

        if ( is_wp_error( $raw ) ) {
            // A provider outage must not dead-end the customer. Fall back to the
            // locally verified fact if we have one, otherwise a keyword match
            // over the same catalog, and keep the flow moving either way.
            wp_send_json_success( $this->offline_turn( $safe_message, $draft, $catalog, $local_text ) );
        }

        $parsed = $this->parse_model_json( $raw );
        if ( empty( $parsed ) ) {
            wp_send_json_success( $this->offline_turn( $safe_message, $draft, $catalog, $local_text ) );
        }

        $model_draft = isset( $parsed['draft'] ) && is_array( $parsed['draft'] ) ? $parsed['draft'] : array();
        $merged      = $this->validate_draft( $this->merge_model_draft( $draft, $model_draft ), $catalog );

        // "Actually, can I see other times?" - the model asks for a step to be
        // reopened and the server clears exactly that step and everything that
        // depends on it. Without this the customer is stuck with the first slot
        // they tapped, because start_at is deliberately never model-writable.
        $reopen = isset( $parsed['reopen'] ) ? sanitize_key( $parsed['reopen'] ) : '';
        $reopen = in_array( $reopen, array( 'service', 'options', 'staff', 'extras', 'date', 'times' ), true ) ? $reopen : '';
        if ( '' !== $reopen ) {
            $merged = $this->reopen_step( $merged, $reopen );
        }

        $intent = isset( $parsed['intent'] ) ? sanitize_key( $parsed['intent'] ) : '';
        if ( '' !== $reopen && in_array( $intent, array( '', 'faq' ), true ) ) {
            // Reopening a step IS the booking flow. Without this, clearing the
            // service to reopen it made the "no service yet" default below pick
            // faq, so the customer who asked to change service got a sentence
            // and no picker.
            $intent = 'book';
        }
        if ( ! in_array( $intent, array( 'book', 'manage', 'faq', 'waitlist' ), true ) ) {
            // The model omitted or mangled intent. Defaulting this to "book"
            // used to make an unrelated question (e.g. "what are your hours")
            // surface a service picker out of nowhere. Only keep booking mode
            // when a booking is actually already under way; otherwise treat
            // it as a plain answer with no booking UI attached.
            $intent  = ( empty( $merged['service_id'] ) && empty( $merged['cart'] ) ) ? 'faq' : 'book';
            // Only consult the keyword guesser when the model gave us nothing.
            // It matches plain substrings, so "book" fires inside "facebook" and
            // it used to overrule a model that had read the whole sentence.
            if ( '' !== $intent_hint ) {
                $intent = $intent_hint;
            }
        }
        if ( 'manage' === $intent && ! self::manage_available() ) {
            $intent = 'faq';
        }
        if ( 'waitlist' === $intent && ! self::waitlist_available() ) {
            $intent = 'book';
        }

        // The model proposes; the server decides. `need` is derived from what is
        // actually missing in the validated draft, never from the model's own
        // idea of where the conversation is.
        $need = 'book' === $intent ? $this->decide_need( $merged, $catalog ) : 'none';
        // If a customer names a second service while a cart already exists,
        // keep the service picker visible even when the model only produced a
        // natural-language question and omitted the service id.
        //
        // This used to fire only while $need was already 'extras', which is the
        // one case that did not need it. Once the extras question had been asked
        // the ladder returned 'date', so typing "pedicure" mid-visit answered
        // with a calendar instead of the salon's pedicure services.
        if ( 'book' === $intent
            && empty( $merged['service_id'] )
            && ! empty( $merged['cart'] )
            && empty( $merged['cart_done'] )
            && in_array( $need, array( 'extras', 'date', 'times', 'contact', 'confirm' ), true )
            && ( ! empty( $merged['awaiting_service'] )
                || $this->relevant_service_ids( $safe_message, $catalog )
                || ! empty( $parsed['suggest_service_ids'] ) ) ) {
            $need = 'service';
            $merged['awaiting_service'] = true;
        }
        if ( 'service' === $need && ! empty( $merged['service_id'] ) ) {
            $merged['awaiting_service'] = false;
        }
        // Putting the question counts as having asked it. Without this the same
        // "anything else?" came back after every service the customer added.
        if ( 'extras' === $need ) {
            $merged['extras_asked'] = true;
        }

        $reply   = isset( $parsed['reply'] ) ? $this->clean_reply_for_client( $parsed['reply'] ) : '';
        $handoff = ! empty( $parsed['handoff'] ) && 'faq' === $intent;
        if ( '' === $reply || $this->reply_exposes_internal_details( $reply ) ) {
            $reply   = $this->clean_reply_for_client( $this->fallback_reply( $intent, $need ) );
            $handoff = 'faq' === $intent;
        }
        // The window must never say one thing while showing another.
        $reply = $this->clean_reply_for_client( $this->align_reply_to_need( $reply, $need, $intent, $merged, $catalog ) );

        $service_list = $this->next_service_list( $merged, $parsed, $catalog, $safe_message );

        wp_send_json_success(
            array(
                'reply'         => $reply,
                'intent'        => $intent,
                'draft'         => $merged,
                'need'          => $need,
                'services'      => 'service' === $need ? $service_list : array(),
                'service_choices' => $service_list,
                'quick_replies' => $this->clean_quick_replies( $parsed ),
                'reopen'        => $reopen,
                'handoff'       => $handoff,
                'resume_booking' => 'faq' === $intent && ( ! empty( $merged['service_id'] ) || ! empty( $merged['cart'] ) ),
                'summary'       => $this->summarize( $merged, $catalog ),
                // Sent here rather than in the page HTML: an AJAX response is
                // never held by a page cache, so one visitor's details can
                // never be served to the next.
                'customer'      => $this->signed_in_context(),
            )
        );
    }

    /** Keep every browser-facing reply on one plain-text, bounded contract. */
    private function clean_reply_for_client( $reply ) {
        $reply = $this->decode_entities_for_plain_text( $reply );
        $reply = wp_strip_all_tags( $reply );
        return mb_substr( trim( $reply ), 0, 700 );
    }

    /** Reject accidental prompt/JSON leakage before it reaches a customer. */
    private function reply_exposes_internal_details( $reply ) {
        return (bool) preg_match(
            '/\b(?:service_id|option_ids?|staff_id|suggest_service_ids|system_instruction|system prompt|json object|draft so far|customer just said)\b/i',
            (string) $reply
        );
    }

    /** Decode a bounded number of nested entity layers before removing tags. */
    private function decode_entities_for_plain_text( $text ) {
        $text = (string) $text;
        for ( $pass = 0; $pass < 3; $pass++ ) {
            $decoded = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
            if ( $decoded === $text ) {
                break;
            }
            $text = $decoded;
        }
        return $text;
    }

    /* ---------------------------------------------------------------------
     * Small helpers
     * ------------------------------------------------------------------ */

    private function read_json_post( $key ) {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- This parser does not mutate state; its AJAX action validates the request nonce before calling it.
        if ( empty( $_POST[ $key ] ) ) {
            return array();
        }
        $raw = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        if ( ! is_string( $raw ) || strlen( $raw ) > self::JSON_POST_MAX_BYTES ) {
            wp_send_json_error(
                array( 'message' => __( 'The chat request was too large. Please start a new conversation and try again.', 'yatoon-booking-system' ) ),
                400
            );
        }
        $decoded = json_decode( $raw, true );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        return is_array( $decoded ) ? $decoded : array();
    }

    private function money( $amount ) {
        $amount = (float) $amount;
        if ( $amount <= 0 ) {
            return __( 'price varies', 'yatoon-booking-system' );
        }
        $currency = (string) get_option( 'yatoon_currency', 'USD' );
        $symbol   = 'USD' === $currency ? '$' : $currency . ' ';
        return $symbol . number_format( $amount, 2 );
    }
}
