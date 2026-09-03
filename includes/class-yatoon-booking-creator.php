<?php
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Booking-creation application service.
 *
 * The AJAX controller owns HTTP hook registration and its private utility
 * methods; this service owns the booking use case. Small bridge callbacks keep
 * the extraction behavior-compatible while allowing subsequent platform and
 * validation stages to evolve independently of the controller.
 *
 * @since 4.6.3
 */
final class YATOON_Booking_Creator {
    private $square_api;
    private $callbacks;

    public function __construct( $square_api, array $callbacks ) {
        $this->square_api = $square_api;
        $this->callbacks  = $callbacks;
    }

    private function invoke( $name, ...$arguments ) {
        if ( empty( $this->callbacks[ $name ] ) || ! is_callable( $this->callbacks[ $name ] ) ) {
            throw new LogicException( 'Missing booking creator dependency: ' . $name );
        }
        return call_user_func_array( $this->callbacks[ $name ], $arguments );
    }

    /** Public because PHP invokes registered shutdown callbacks externally. */
    public function release_booking_locks( $lock_key ) {
        return $this->invoke( 'release_booking_locks', $lock_key );
    }

    public function handle() {
        check_ajax_referer('yatoon_frontend_nonce', 'nonce');

        // 4.5.4: a privacy-safe reference lets the customer and salon match a
        // visible failure to the corresponding log entry without exposing a
        // name, email, phone, token, or payment identifier.
        $client_reference = isset($_POST['client_reference'])
            ? preg_replace('/[^A-Z0-9-]/', '', strtoupper(sanitize_text_field(wp_unslash($_POST['client_reference']))))
            : '';
        if (strlen($client_reference) < 8 || strlen($client_reference) > 64) {
            $client_reference = 'YB-' . strtoupper(wp_generate_password(12, false, false));
        }
        $booking_error = static function ($message, $code, $recovery = 'contact_salon', $extra = array()) use ($client_reference) {
            $data = array_merge(array(
                'message'   => $message,
                'error_code'=> sanitize_key($code),
                'recovery'  => sanitize_key($recovery),
                'reference' => $client_reference,
                'retry_safe'=> false,
            ), is_array($extra) ? $extra : array());
            yatoon_safe_log(sprintf('Booking failure [%s] %s', $client_reference, sanitize_key($code)));
            wp_send_json_error($data);
        };

        // -- Layer 0: Bot traps (silent, zero friction for real visitors) ----
        // Honeypot: a field hidden off-screen that only non-visual bots fill in.
        if (!empty($_POST['website'])) {
            wp_send_json_error(array('message' => __('Unable to complete this booking. Please call us directly.', 'yatoon-booking-system')));
        }
        // Timing trap: real visitors take at least a couple seconds to read
        // the form and pick a service/staff/time before typing their details.
        // Scripts that fetch the page and POST immediately get caught here.
        $rendered_at = isset($_POST['form_rendered_at']) ? intval($_POST['form_rendered_at']) : 0;
        if ($rendered_at > 0) {
            $elapsed = time() - $rendered_at;
            $min_seconds = intval(get_option('yatoon_min_submit_seconds', 3));
            if ($elapsed >= 0 && $elapsed < $min_seconds) {
                wp_send_json_error(array('message' => __('Unable to complete this booking. Please call us directly.', 'yatoon-booking-system')));
            }
        }

        // Cloudflare Turnstile (optional - only enforced if configured in Settings > Protection)
        // Token is fetched fresh at submit time (execute mode). If the widget
        // never returned a token (script blocked, network hiccup, ad blocker),
        // we fail OPEN rather than block a real customer's booking - the
        // other layers (honeypot, timing, blacklist) still apply either way.
        // We only ever REJECT here when a token was actually returned and
        // Cloudflare says it's invalid.
        if (get_option('yatoon_turnstile_enabled', '0') === '1' && !empty(YATOON_Crypto::get_option('yatoon_turnstile_secret_key', ''))) {
            $ts_token = isset($_POST['cf_turnstile_response']) ? sanitize_text_field(wp_unslash($_POST['cf_turnstile_response'])) : '';
            $turnstile_fail_closed = get_option('yatoon_turnstile_fail_closed', '0') === '1';
            if (empty($ts_token) && $turnstile_fail_closed) {
                wp_send_json_error(array('message' => __('We could not verify this request. Please refresh the page and try again.', 'yatoon-booking-system')));
            }
            if (!empty($ts_token) && !$this->invoke('verify_turnstile', $ts_token)) {
                wp_send_json_error(array('message' => __('We could not verify this request. Please refresh the page and try again.', 'yatoon-booking-system')));
            }
        }

        // Extend execution time: Square API calls (search_availability x staff + create_booking)
        // can take 10-25 seconds total. Default PHP limit (30s) causes silent timeouts.
        @set_time_limit(120);
        global $wpdb;

        // Determine initial booking status based on Auto-Confirm setting
        $initial_status = get_option('yatoon_auto_confirm_bookings', '1') === '1' ? 'confirmed' : 'pending';
        $is_test_booking = get_option('yatoon_test_booking_mode', '0') === '1'
            && current_user_can('manage_options')
            && !empty($_POST['yatoon_test_booking']);
        if ($is_test_booking) {
            $initial_status = 'pending';
        }
        if ( class_exists( 'YATOON_WooCommerce' ) && YATOON_WooCommerce::is_enabled() ) {
            $initial_status = 'pending';
        }

        // Common input
	        $service_id      = isset($_POST['service_id'])      ? intval($_POST['service_id'])              : 0;
	        $staff_id        = isset($_POST['staff_id'])        ? intval($_POST['staff_id'])                : 0;
	        $requested_staff_id = $staff_id;
	        $start_at        = isset($_POST['start_at'])        ? sanitize_text_field( wp_unslash( $_POST['start_at'] ) )   : '';
        $customer_name   = isset($_POST['customer_name'])   ? sanitize_text_field( wp_unslash( $_POST['customer_name'] ) ) : '';
        $customer_email  = isset($_POST['customer_email'])  ? sanitize_email( wp_unslash( $_POST['customer_email'] ) )  : '';
        $customer_phone  = isset($_POST['customer_phone'])  ? sanitize_text_field( wp_unslash( $_POST['customer_phone'] ) ) : '';

        // 4.6.1: create_booking is the most expensive public write in the
        // plugin -- it holds a day lock, calls Square, sends mail/SMS and can
        // occupy calendar time -- yet it was the ONLY public endpoint in this
        // file with no rate limit at all (contact 5/10min, design upload
        // 8/10min, waitlist 5/10min, available times 60/1min all had one).
        // The honeypot field and 3-second timing trap it relied on are trivial
        // for a script to satisfy, and Turnstile is off by default and
        // fails open when its verification endpoint is unreachable.
        // Two dimensions: per-IP catches a single flooding host, per-contact
        // catches a distributed flood aimed at one salon's inbox/SMS budget.
        // Staff creating bookings on a customer's behalf through the public
        // form are not the traffic shape this guards against, so anyone who
        // can already manage bookings in wp-admin is exempt.
        $yatoon_booking_is_privileged = is_user_logged_in()
            && ( current_user_can( 'yatoon_manage_bookings' ) || current_user_can( 'manage_options' ) );

        // Customer requests may only select services exposed by the standalone
        // booking catalogue. Validate this before locks, payment checks or any
        // other side effects; staff/admin tools may still use an Add-on source
        // service when handling an appointment manually.
        $table_services = $wpdb->prefix . 'yatoon_services';
        $service = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$table_services} WHERE id = %d", $service_id ) );
        if ( ! $service || ( ! $yatoon_booking_is_privileged && ( empty( $service->is_active ) || ! empty( $service->is_addon_only ) ) ) ) {
            wp_send_json_error( array( 'message' => __( 'Invalid service selection', 'yatoon-booking-system' ) ) );
        }

        if ( ! $yatoon_booking_is_privileged && ! empty( $_POST['services_json'] ) ) {
            $submitted_services = json_decode( wp_unslash( $_POST['services_json'] ), true );
            if ( ! is_array( $submitted_services ) ) {
                wp_send_json_error( array( 'message' => __( 'Invalid service selection', 'yatoon-booking-system' ) ) );
            }

            $submitted_service_ids = array( $service_id );
            foreach ( $submitted_services as $submitted_service ) {
                $submitted_id = absint( $submitted_service['service_id'] ?? 0 );
                if ( ! $submitted_id ) {
                    wp_send_json_error( array( 'message' => __( 'Invalid service selection', 'yatoon-booking-system' ) ) );
                }
                $submitted_service_ids[] = $submitted_id;
            }
            $submitted_service_ids = array_values( array_unique( $submitted_service_ids ) );
            $service_placeholders  = implode( ',', array_fill( 0, count( $submitted_service_ids ), '%d' ) );
            $allowed_service_count = (int) yatoon_db_get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$table_services} WHERE id IN ({$service_placeholders}) AND is_active=1 AND is_addon_only=0",
                    $submitted_service_ids
                )
            );
            if ( count( $submitted_service_ids ) !== $allowed_service_count ) {
                wp_send_json_error( array( 'message' => __( 'Invalid service selection', 'yatoon-booking-system' ) ) );
            }
        }

        if ( ! $yatoon_booking_is_privileged ) {
            $this->invoke('enforce_public_rate_limit',  'create_booking', 8, 10 );
            $booking_contact_key = $customer_email !== ''
                ? strtolower( $customer_email )
                : YATOON_Request_Guard::normalize_phone_digits( $customer_phone );
            if ( '' !== $booking_contact_key ) {
                YATOON_Request_Guard::enforce( 'create_booking_contact', 6, 60, $booking_contact_key );
            }
        }

        $otp_channel     = isset($_POST['otp_channel'])     ? sanitize_key( wp_unslash( $_POST['otp_channel'] ) ) : '';
        $otp_verified_key = isset($_POST['otp_verified_key']) ? sanitize_text_field( wp_unslash( $_POST['otp_verified_key'] ) ) : '';
        $notes           = isset($_POST['notes'])           ? sanitize_textarea_field( wp_unslash( $_POST['notes'] ) )  : '';
        if ($is_test_booking) {
            $notes = trim("[Yatoon test booking]\n" . $notes);
        }
        $tip_amount      = isset($_POST['tip_amount'])      ? max(0, floatval($_POST['tip_amount'])) : 0;
        $gift_card_code  = isset($_POST['gift_card_code'])  ? strtoupper(sanitize_text_field(wp_unslash($_POST['gift_card_code']))) : '';
        $gift_card_amount = 0;
        $gift_requested = isset( $_POST['gift_card_amount'] ) ? round( (float) $_POST['gift_card_amount'], 2 ) : null;
        if ( null !== $gift_requested && ( ! is_finite( $gift_requested ) || $gift_requested <= 0 ) && '' !== $gift_card_code ) {
            $booking_error( __( 'Invalid gift card amount.', 'yatoon-booking-system' ), 'gift_card_invalid_amount' );
        }
        $gift_card = null;
        if ( '' !== $gift_card_code ) {
            $gift_card = YATOON_Gift_Cards::card( $gift_card_code );
            // Used cards remain eligible for the completed-attempt retry below.
            if ( ! YATOON_Gift_Cards::entitled() ) {
                $booking_error( $gift_card->get_error_message(), 'gift_card_pro_required' );
            }
        }

        // The usable amount is calculated from the final server-side total and
        // atomically redeemed only after a booking row exists.

        $custom_fields_raw = isset($_POST['custom_fields']) ? sanitize_textarea_field(wp_unslash($_POST['custom_fields'])) : '{}';
        $custom_fields_decoded = json_decode($custom_fields_raw, true);
        $custom_field_values = is_array($custom_fields_decoded) ? wp_json_encode($custom_fields_decoded) : null;
        $guest_label     = isset($_POST['guest_label'])     ? sanitize_text_field( wp_unslash( $_POST['guest_label'] ) ) : '';
        $guest_name      = isset($_POST['guest_name'])      ? sanitize_text_field( wp_unslash( $_POST['guest_name'] ) ) : '';
        $guest_phone     = isset($_POST['guest_phone'])     ? sanitize_text_field( wp_unslash( $_POST['guest_phone'] ) ) : '';
        $booking_group_id = isset($_POST['booking_group_id']) ? substr( sanitize_key( wp_unslash( $_POST['booking_group_id'] ) ), 0, 36 ) : '';
        $coupon_code     = isset($_POST['coupon_code'])     ? strtoupper(sanitize_text_field( wp_unslash( $_POST['coupon_code'] ) )) : '';
        $selected_options = isset($_POST['selected_options']) ? array_map('intval', (array) $_POST['selected_options']) : array();

        // Check authoritative catalog groups before locks, payments or booking writes.
        $option_group_check = yatoon_validate_request_option_groups( $_POST );
        if ( is_wp_error( $option_group_check ) ) {
            wp_send_json_error( array( 'message' => $option_group_check->get_error_message(), 'error_code' => $option_group_check->get_error_code(), 'recovery' => 'review_options' ) );
        }

        // Serialize repeated submissions of the same visible booking attempt.
        // This covers the dangerous case where Square accepted the first call
        // but the browser lost the response and submits the same cart again.
        $attempt_lock_key = 'yatoon_attempt_' . md5( home_url() . '|' . $client_reference );
        $attempt_lock_result = yatoon_db_get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $attempt_lock_key, 8 ) );
        if ( '0' === (string) $attempt_lock_result || ( '' !== $gift_card_code && '1' !== (string) $attempt_lock_result ) ) {
            $booking_error(
                __( 'This booking is still being confirmed. Please wait a moment before trying again.', 'yatoon-booking-system' ),
                'booking_attempt_busy',
                'retry',
                array( 'retry_safe' => true )
            );
        }
        if ( '1' === (string) $attempt_lock_result ) {
            register_shutdown_function( array( $this, 'release_booking_locks' ), $attempt_lock_key );
        } elseif ( function_exists( 'yatoon_safe_log' ) ) {
            // Some managed database services disable advisory locks. Square's
            // stable idempotency key and the persisted reference still protect
            // retries, so degrade gracefully instead of blocking every booking.
                yatoon_safe_log( __( 'Booking attempt advisory lock is unavailable; continuing with idempotency protection.', 'yatoon-booking-system' ) );
        }

        // The versioned migration verifies both the column and its lookup index.
        // Reading the autoloaded marker avoids a SHOW COLUMNS round-trip on every
        // public booking request. If a host blocked the migration, bookings keep
        // working without the new persistence field instead of failing closed.
        // 4.6.2: this was an exact equality against revision '4'. The manifest
        // revision has since moved to 5, 6 and now 7, so the test has been
        // silently false on every up-to-date site - which quietly disabled the
        // duplicate-safe booking retry path (client_reference was never written
        // and never looked up) on exactly the installs that had the column.
        // A ">= the revision that introduced the column" test is what was meant
        // and it survives future bumps. Revision 4 is when
        // yatoon_booking_attempt_reference_migration joined the manifest, and
        // the marker is only published once that column AND its index verify,
        // so any revision at or above 4 guarantees both exist.
        $reference_column_exists  = 4 <= (int) get_option( 'yatoon_schema_manifest_revision', 0 );
        $client_reference_fields = $reference_column_exists ? array( 'client_reference' => $client_reference ) : array();
        if ( $reference_column_exists ) {
            $existing_attempt = yatoon_db_get_row(
                $wpdb->prepare(
                    "SELECT b.*, s.name AS service_name
                       FROM {$wpdb->prefix}yatoon_bookings b
                       LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = b.service_id
                      WHERE b.client_reference = %s
                      ORDER BY b.id ASC LIMIT 1",
                    $client_reference
                )
            );
            if ( $existing_attempt ) {
                $same_email = '' !== $customer_email && hash_equals( strtolower( (string) $existing_attempt->customer_email ), strtolower( $customer_email ) );
                $stored_phone = preg_replace( '/\D+/', '', (string) $existing_attempt->customer_phone );
                $given_phone  = preg_replace( '/\D+/', '', (string) $customer_phone );
                $same_phone = '' !== $given_phone && hash_equals( $stored_phone, $given_phone );
                if ( ! $same_email && ! $same_phone ) {
                    $booking_error( __( 'This booking reference does not match the supplied customer details.', 'yatoon-booking-system' ), 'booking_reference_mismatch' );
                }
                $gift_state = get_option( YATOON_Gift_Cards::attempt_key( $client_reference ), false );
                if ( $gift_state ) {
                    $recovered = YATOON_Gift_Cards::resume_remote( $client_reference, $gift_card_code );
                    if ( is_wp_error( $recovered ) ) {
                        $booking_error( $recovered->get_error_message(), $recovered->get_error_code(), 'retry', array( 'retry_safe' => true, 'payment_pending' => true ) );
                    }
                    do_action( 'yatoon_booking_created', array( 'booking_id' => (int) $existing_attempt->id ) );
                }
                $existing_token = class_exists( 'Yatoon_Manage_Booking' ) ? Yatoon_Manage_Booking::create_token( (int) $existing_attempt->id ) : '';
                wp_send_json_success( array(
                    'message'      => __( 'This booking was already confirmed.', 'yatoon-booking-system' ),
                    'booking_id'   => (int) $existing_attempt->id,
                    'manage_url'   => $existing_token ? Yatoon_Manage_Booking::get_manage_url( $existing_token ) : '',
                    'calendar_url' => class_exists( 'YATOON_Calendar_Links' ) ? YATOON_Calendar_Links::get_calendar_url( (int) $existing_attempt->id, $existing_token ) : '',
                    'service_name' => (string) ( $existing_attempt->service_name ?? '' ),
                    'square_synced'=> ! empty( $existing_attempt->square_synced ),
                    'mode'         => sanitize_key( get_option( 'yatoon_active_platform', 'local' ) ),
                    'deduplicated' => true,
                    'reference'    => $client_reference,
                    'woocommerce_checkout_url' => class_exists( 'YATOON_WooCommerce' ) ? YATOON_WooCommerce::checkout_url( (int) $existing_attempt->id ) : '',
                ) );
            }
        }
        if ( '' !== $gift_card_code && ( ! $reference_column_exists || is_wp_error( $gift_card ) ) ) {
            $booking_error( __( 'The gift card or booking storage is unavailable. Please review your payment.', 'yatoon-booking-system' ), 'gift_card_unavailable' );
        }
        if ( '' !== $gift_card_code && get_option( YATOON_Gift_Cards::attempt_key( $client_reference ), false ) ) {
            $booking_error( __( 'An external booking attempt needs reconciliation. Please contact the salon with this reference before starting another booking.', 'yatoon-booking-system' ), 'gift_card_remote_outcome_uncertain', 'contact_salon', array( 'outcome_uncertain' => true ) );
        }
        // Freeze the intended tender. A concurrent balance change must fail,
        // never silently increase the amount the customer still owes.
        $gift_settle = static function ( $ids, $own_transaction = false ) use ( $gift_card_code, $gift_card, $gift_requested, &$gift_card_amount ) {
            global $wpdb;
            if ( '' === $gift_card_code ) { return true; }
            $list = implode( ',', array_map( 'absint', $ids ) );
            $gross = (float) $wpdb->get_var( "SELECT SUM(total_price) FROM {$wpdb->prefix}yatoon_bookings WHERE id IN ({$list})" );
            $gift_card_amount = min( round( (float) $gift_card->balance, 2 ), round( $gross, 2 ) );
            if ( null !== $gift_requested ) {
                if ( $gift_requested > $gift_card_amount ) { return false; }
                $gift_card_amount = $gift_requested;
            }
            if ( $gift_card_amount <= 0 ) { return false; }
            $result = YATOON_Gift_Cards::settle( $gift_card_code, $gift_card_amount, $ids, $own_transaction );
            return ! is_wp_error( $result );
        };
        $gift_remote_begin = static function () use ( $gift_card_code, $client_reference, $booking_error ) {
            if ( '' === $gift_card_code ) { return; }
            $result = YATOON_Gift_Cards::begin_remote( $client_reference, $gift_card_code );
            if ( is_wp_error( $result ) ) { $booking_error( $result->get_error_message(), $result->get_error_code() ); }
        };
        $gift_remote_prepare = static function ( $ids ) use ( $gift_card_code, $gift_card, $gift_requested, $client_reference, $booking_error, &$gift_card_amount ) {
            global $wpdb;
            if ( '' === $gift_card_code ) { return true; }
            $list = implode( ',', array_map( 'absint', $ids ) );
            $gross = (float) $wpdb->get_var( "SELECT SUM(total_price) FROM {$wpdb->prefix}yatoon_bookings WHERE id IN ({$list})" );
            $gift_card_amount = min( round( (float) $gift_card->balance, 2 ), round( $gross, 2 ) );
            if ( null !== $gift_requested ) {
                if ( $gift_requested > $gift_card_amount ) { return false; }
                $gift_card_amount = $gift_requested;
            }
            return ! is_wp_error( YATOON_Gift_Cards::prepare_remote( $client_reference, $gift_card_code, $gift_card_amount, $ids ) );
        };
        $gift_remote_finish = static function () use ( $gift_card_code, $client_reference, $booking_error, &$gift_card_amount ) {
            if ( '' === $gift_card_code ) { return; }
            $result = YATOON_Gift_Cards::resume_remote( $client_reference, $gift_card_code );
            if ( is_wp_error( $result ) ) {
                $booking_error( __( 'The external appointment is reserved, but gift card payment is pending. Retry this same reference to complete payment; do not create a new booking.', 'yatoon-booking-system' ), $result->get_error_code(), 'retry', array( 'retry_safe' => true, 'payment_pending' => true ) );
            }
            $gift_card_amount = $result;
        };
        // The coupon is atomically claimed AFTER all validation passes, so a
        // failed-validation submission cannot increment the usage counter. See
        // claim_coupon() block further down (just before the platform branch).
        $claimed_coupon = null;
        $consent_enabled   = get_option('yatoon_consent_enabled', '0') === '1';
        $consent_accepted  = !empty($_POST['consent_accepted']) ? 1 : 0;
        $consent_signature = isset($_POST['consent_signature']) ? sanitize_text_field( wp_unslash( $_POST['consent_signature'] ) ) : '';
        $policy_enabled    = get_option('yatoon_policy_enabled', '0') === '1';
        $policy_require_ack = get_option('yatoon_policy_require_ack', '1') === '1';
        $policy_acknowledged = !empty($_POST['policy_acknowledged']) ? 1 : 0;

        // -- Online deposit verification (Pro only) ----------------------------
        $deposit_intent_id = isset($_POST['deposit_intent_id']) ? sanitize_text_field( wp_unslash( $_POST['deposit_intent_id'] ) ) : '';
        $square_payment_id = isset($_POST['square_payment_id']) ? sanitize_text_field( wp_unslash( $_POST['square_payment_id'] ) ) : '';
        $paypal_order_id   = isset($_POST['paypal_order_id']) ? strtoupper(sanitize_text_field( wp_unslash( $_POST['paypal_order_id'] ) )) : '';
        $deposit_fields    = array();
        $square_payments_enabled = class_exists('Yatoon_Square_Payments') && Yatoon_Square_Payments::is_enabled();
        $deposit_gateway = sanitize_key( get_option( 'yatoon_deposit_gateway', 'stripe' ) );
        $deposit_enabled_opt = !$square_payments_enabled
                               && get_option('yatoon_deposit_enabled', '0') === '1'
                               && 'stripe' === $deposit_gateway
                               && !empty(YATOON_Crypto::get_option('yatoon_deposit_stripe_secret', ''));
        $paypal_enabled_opt = !$square_payments_enabled
                              && 'paypal' === $deposit_gateway
                              && class_exists( 'Yatoon_PayPal' )
                              && Yatoon_PayPal::is_enabled();

        // 4.6.2: split "is a deposit required for THIS booking" (policy) from
        // "is a deposit gateway usable at all" (credentials), so per-customer
        // deposit rules - e.g. auto-requiring a deposit from a client with a
        // no-show history - have a supported extension point.
        //
        // Default behaviour is unchanged. $deposit_required starts as the exact
        // OR of the two flags computed above, and each branch below is still
        // additionally gated on its own gateway-readiness test, so with no
        // filter attached every combination evaluates identically to 4.6.1:
        //   - deposits off            -> $deposit_required false  -> both off
        //   - stripe deposits on      -> required true, stripe ready  -> on
        //   - paypal deposits on      -> required true, paypal ready  -> on
        //   - stripe on but no secret -> required false             -> off
        $deposit_stripe_ready = !$square_payments_enabled
                                && 'stripe' === $deposit_gateway
                                && !empty(YATOON_Crypto::get_option('yatoon_deposit_stripe_secret', ''));
        $deposit_paypal_ready = $paypal_enabled_opt;
        $deposit_required     = ( $deposit_enabled_opt || $paypal_enabled_opt );

        // The context payload is only assembled when something is listening, so
        // an unfiltered site pays no extra query for the client lookup.
        if ( has_filter( 'yatoon_require_deposit' ) ) {
            $deposit_client_id = 0;
            if ( '' !== $customer_email || '' !== $customer_phone ) {
                $deposit_client_id = (int) yatoon_db_get_var( $wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}yatoon_clients
                      WHERE ( %s <> '' AND customer_email = %s )
                         OR ( %s <> '' AND customer_phone = %s )
                      ORDER BY id ASC LIMIT 1",
                    $customer_email,
                    $customer_email,
                    $customer_phone,
                    $customer_phone
                ) );
            }

            $total_amount = 0;
            if ( class_exists( 'Yatoon_Stripe' ) ) {
                $maybe_total  = Yatoon_Stripe::calculate_total_from_request( $_POST );
                $total_amount = is_wp_error( $maybe_total ) ? 0 : (float) $maybe_total;
            }

            /**
             * Filter whether this booking requires a deposit.
             *
             * @since 4.6.2
             * @param bool  $deposit_required Current decision from site settings.
             * @param array $context          client_id, email, phone, service_id, amount.
             */
            $deposit_required = (bool) apply_filters( 'yatoon_require_deposit', $deposit_required, array(
                'client_id'  => $deposit_client_id,
                'email'      => $customer_email,
                'phone'      => $customer_phone,
                'service_id' => $service_id,
                'amount'     => $total_amount,
            ) );
        }

        $deposit_enabled_opt = ( $deposit_required && $deposit_stripe_ready );
        $paypal_enabled_opt  = ( $deposit_required && $deposit_paypal_ready );

        if ( $square_payments_enabled ) {
            $booking_total = Yatoon_Square_Payments::calculate_total_from_request( $_POST );
            if ( is_wp_error( $booking_total ) ) {
                wp_send_json_error( array( 'message' => $booking_total->get_error_message() ) );
            }
            if ( $booking_total > 0 ) {
                if ( empty( $square_payment_id ) ) {
                    wp_send_json_error( array( 'message' => __('A Square payment is required to complete this booking.', 'yatoon-booking-system') ) );
                }
                $square_reference = 'square:' . $square_payment_id;
                $existing_square_payment_booking = yatoon_db_get_var(
                    $wpdb->prepare(
                        "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE deposit_intent_id = %s LIMIT 1",
                        $square_reference
                    )
                );
                if ( $existing_square_payment_booking ) {
                    wp_send_json_error( array( 'message' => __('This Square payment has already been used for a booking.', 'yatoon-booking-system') ) );
                }
                $expected_cents = Yatoon_Square_Payments::calculate_payment_cents( $booking_total );
                $verify = Yatoon_Square_Payments::verify_payment( $square_payment_id, $expected_cents );
                if ( is_wp_error( $verify ) ) {
                    wp_send_json_error( array( 'message' => $verify->get_error_message() ) );
                }
                $deposit_amount = class_exists( 'Yatoon_Stripe' )
                    ? Yatoon_Stripe::from_stripe_amount( $verify['amount'] ?? 0 )
                    : round( ( $verify['amount'] ?? 0 ) / 100, 2 ); // Free build ships no Stripe class.
                $deposit_fields = array(
                    'deposit_paid'      => 1,
                    'deposit_intent_id' => $square_reference,
                    'deposit_amount'    => $deposit_amount,
                    'payment_status'    => 'deposit_paid',
                );
            }
        }
        if ( $deposit_enabled_opt ) {
            // calculate_total_from_request() now factors in active package /
            // membership / coupon discounts, so $booking_total reflects the
            // actual amount due at the salon. If discounts cover the whole
            // booking, skip the deposit step entirely.
            $booking_total = Yatoon_Stripe::calculate_total_from_request( $_POST );
            if ( is_wp_error( $booking_total ) ) {
                wp_send_json_error( array( 'message' => $booking_total->get_error_message() ) );
            }
            if ( $booking_total > 0 ) {
                if ( empty( $deposit_intent_id ) ) {
                    wp_send_json_error( array( 'message' => __('A deposit payment is required to complete this booking.', 'yatoon-booking-system') ) );
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $existing_deposit_booking = yatoon_db_get_var(
                    $wpdb->prepare(
                        "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE deposit_intent_id = %s LIMIT 1",
                        $deposit_intent_id
                    )
                );
                if ( $existing_deposit_booking ) {
                    wp_send_json_error( array( 'message' => __('This deposit payment has already been used for a booking.', 'yatoon-booking-system') ) );
                }
                $verify = Yatoon_Stripe::verify_payment( $deposit_intent_id, Yatoon_Stripe::calculate_deposit_cents( $booking_total ) );
                if ( is_wp_error( $verify ) ) {
                    wp_send_json_error( array( 'message' => $verify->get_error_message() ) );
                }
                $deposit_amount = class_exists( 'Yatoon_Stripe' )
                    ? Yatoon_Stripe::from_stripe_amount( $verify['amount'] ?? 0 )
                    : round( ( $verify['amount'] ?? 0 ) / 100, 2 ); // Free build ships no Stripe class.
                $deposit_fields = array(
                    'deposit_paid'      => 1,
                    'deposit_intent_id' => $deposit_intent_id,
                    'deposit_amount'    => $deposit_amount,
                    'payment_status'    => 'deposit_paid',
                );
            }
        }
        if ( $paypal_enabled_opt ) {
            $booking_total = Yatoon_Stripe::calculate_total_from_request( $_POST );
            if ( is_wp_error( $booking_total ) ) {
                wp_send_json_error( array( 'message' => $booking_total->get_error_message() ) );
            }
            if ( $booking_total > 0 ) {
                if ( empty( $paypal_order_id ) ) {
                    wp_send_json_error( array( 'message' => __('A PayPal payment is required to complete this booking.', 'yatoon-booking-system') ) );
                }
                $paypal_reference = 'paypal:' . $paypal_order_id;
                $existing_paypal_booking = yatoon_db_get_var(
                    $wpdb->prepare(
                        "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE deposit_intent_id LIKE %s LIMIT 1",
                        $wpdb->esc_like( $paypal_reference ) . '%'
                    )
                );
                if ( $existing_paypal_booking ) {
                    wp_send_json_error( array( 'message' => __('This PayPal payment has already been used for a booking.', 'yatoon-booking-system') ) );
                }
                $verify = Yatoon_PayPal::verify_payment( $paypal_order_id, Yatoon_Stripe::calculate_deposit_cents( $booking_total ) );
                if ( is_wp_error( $verify ) ) {
                    wp_send_json_error( array( 'message' => $verify->get_error_message() ) );
                }
                $deposit_fields = array(
                    'deposit_paid'      => 1,
                    'deposit_intent_id' => $paypal_reference . ':' . sanitize_text_field( $verify['capture_id'] ?? '' ),
                    'deposit_amount'    => (float) ( $verify['amount'] ?? 0 ),
                    'payment_status'    => 'deposit_paid',
                );
            }
        }

        $booking_service_ids = array();
        if (!empty($_POST['services_json'])) {
            $posted_services = json_decode(wp_unslash($_POST['services_json']), true);
            if (is_array($posted_services)) {
                foreach ($posted_services as $posted_service) {
                    if (!empty($posted_service['service_id'])) {
                        $booking_service_ids[] = intval($posted_service['service_id']);
                    }
                }
            }
        }
        if (empty($booking_service_ids) && $service_id) {
            $booking_service_ids[] = $service_id;
        }
        $booking_service_ids = array_values(array_unique(array_filter($booking_service_ids)));

        $service_requires_policy = false;
        $service_requires_consent = false;
        if (!empty($booking_service_ids)) {
            $placeholders = implode(',', array_fill(0, count($booking_service_ids), '%d'));
            $service_rules = yatoon_db_get_results($wpdb->prepare(
                "SELECT id, require_policy, require_consent FROM {$wpdb->prefix}yatoon_services WHERE id IN ($placeholders)",
                $booking_service_ids
            ));
            foreach ((array) $service_rules as $service_rule) {
                if (!empty($service_rule->require_policy)) {
                    $service_requires_policy = true;
                }
                if (!empty($service_rule->require_consent)) {
                    $service_requires_consent = true;
                }
            }
        }
        $policy_ack_required = ( $policy_enabled && $policy_require_ack ) || $service_requires_policy;
        $policy_should_save = $policy_enabled || $service_requires_policy;
        $consent_required = $consent_enabled || $service_requires_consent;

        if (!$service_id || !$start_at || !$customer_name || !$customer_email || !$customer_phone) {
            wp_send_json_error(array('message' => __('Please fill in all required fields (including phone number)', 'yatoon-booking-system')));
        }
        $requires_email_otp = get_option('yatoon_verify_email_otp', '0') === '1';
        $requires_sms_otp   = get_option('yatoon_verify_sms_otp', '0') === '1';
        if ($requires_email_otp || $requires_sms_otp) {
            $required_channel = $requires_sms_otp ? 'sms' : 'email';
            $otp_channel = in_array($otp_channel, array('email', 'sms'), true) ? $otp_channel : $required_channel;
            if ($otp_channel !== $required_channel) {
                wp_send_json_error(array('message' => __('Please complete booking verification before confirming.', 'yatoon-booking-system')));
            }
            // 4.4.3: validate the random receipt token instead of a hash the
            // caller could compute for themselves. See
            // yatoon_otp_receipt_is_valid().
            if (!yatoon_otp_receipt_is_valid($otp_verified_key, $required_channel, $customer_email, $customer_phone)) {
                wp_send_json_error(array('message' => __('Please complete booking verification before confirming.', 'yatoon-booking-system')));
            }
        }
        if ($policy_ack_required && !$policy_acknowledged) {
            wp_send_json_error(array('message' => __('Please review and acknowledge the cancellation / no-show policy before booking.', 'yatoon-booking-system')));
        }
        if ($consent_required && ( !$consent_accepted || $consent_signature === '' )) {
            wp_send_json_error(array('message' => __('Please read and sign the consent form before booking.', 'yatoon-booking-system')));
        }

        $design_reference_fields = array(
            'design_attachment_id' => null,
            'design_image_url'     => null,
            'design_upload_token'  => '',
        );

        $consent_booking_fields = array_merge( array(
            'consent_accepted'      => $consent_required ? $consent_accepted : 0,
            'consent_signature'     => $consent_required ? $consent_signature : null,
            'consent_signed_at'     => ( $consent_required && $consent_accepted ) ? current_time('mysql', true) : null,
            'consent_text_snapshot' => $consent_required ? wp_strip_all_tags(get_option('yatoon_consent_text', '')) : null,
            'policy_acknowledged'   => $policy_should_save ? $policy_acknowledged : 0,
            'policy_acknowledged_at'=> ( $policy_should_save && $policy_acknowledged ) ? current_time('mysql', true) : null,
            'policy_text_snapshot'  => $policy_should_save ? wp_strip_all_tags(get_option('yatoon_policy_text', '')) : null,
            'booking_timezone'      => yatoon_timezone_string(),
            'client_timezone'       => ( static function () {
                $timezone = sanitize_text_field( wp_unslash( $_POST['client_timezone'] ?? '' ) );
                return in_array( $timezone, timezone_identifiers_list(), true ) ? $timezone : null;
            } )(),
            'location_id'           => absint( $_POST['yatoon_location_id'] ?? 0 ) ?: null,
        ), $deposit_fields, $design_reference_fields );

        // ------------------------------------------------------------
        // ANTI-ABUSE PROTECTION LAYER
        // ------------------------------------------------------------

        // -- Layer 1: Phone number format validation -----------------------
        $ybs_phone_required = get_option('yatoon_phone_required','1') === '1';
        $ybs_phone_mode     = get_option('yatoon_phone_mode','us_only');
        $phone_digits = preg_replace('/\D/', '', $customer_phone);

        if ($ybs_phone_mode === 'us_only') {
            // US-only: accept 10-digit or 11-digit starting with 1
            if (strlen($phone_digits) === 11 && substr($phone_digits, 0, 1) === '1') {
                $phone_digits = substr($phone_digits, 1);
            }
            if ($ybs_phone_required && strlen($phone_digits) !== 10) {
                wp_send_json_error(array('message' => __('Please enter a valid 10-digit US phone number.', 'yatoon-booking-system')));
            }
            // -- US number quality checks ----------------------------------
            if ( strlen($phone_digits) === 10 ) {
                $area_code = substr($phone_digits, 0, 3);
                $exchange  = substr($phone_digits, 3, 3);
                // Area code cannot start with 0 or 1
                if ( in_array($area_code[0], array('0','1'), true) ) {
                    wp_send_json_error(array('message' => __('Please enter a valid US phone number.', 'yatoon-booking-system')));
                }
                // Exchange cannot start with 0 or 1
                if ( in_array($exchange[0], array('0','1'), true) ) {
                    wp_send_json_error(array('message' => __('Please enter a valid US phone number.', 'yatoon-booking-system')));
                }
                // Reject all-same digits (e.g. 1111111111, 0000000000)
                if ( strlen(count_chars($phone_digits, 3)) === 1 ) {
                    wp_send_json_error(array('message' => __('Please enter a valid US phone number.', 'yatoon-booking-system')));
                }
                // Reject known fake/sequential numbers
                $fake_numbers = array('1234567890','0123456789','9876543210','5555555555','1231231234','0000000000','1111111111','2222222222','3333333333','4444444444','6666666666','7777777777','8888888888','9999999999');
                if ( in_array($phone_digits, $fake_numbers, true) ) {
                    wp_send_json_error(array('message' => __('Please enter a valid US phone number.', 'yatoon-booking-system')));
                }
            }
            $customer_phone_normalized = $phone_digits;
        } else {
            // International mode: accept E.164 (+countrycode + digits) or any digit string >= 6 digits
            // If submitted as E.164 (starts with +), keep as-is; otherwise accept raw digits
            if (strlen($customer_phone) > 0 && $customer_phone[0] === '+') {
                // E.164 format from intl-tel-input - store full value, normalize last 10 digits for blacklist checks
                if ($ybs_phone_required && strlen($phone_digits) < 6) {
                    wp_send_json_error(array('message' => __('Please enter a valid phone number.', 'yatoon-booking-system')));
                }
                $customer_phone_normalized = strlen($phone_digits) >= 10 ? substr($phone_digits, -10) : $phone_digits;
            } else {
                if ($ybs_phone_required && strlen($phone_digits) < 6) {
                    wp_send_json_error(array('message' => __('Please enter a valid phone number.', 'yatoon-booking-system')));
                }
                $customer_phone_normalized = strlen($phone_digits) >= 10 ? substr($phone_digits, -10) : $phone_digits;
            }
        }

        // -- Layer 1.5: Phone authenticity check (Twilio Lookup, optional) --
        // Confirms the number is a real, dialable number (and optionally that
        // it's a mobile line that can receive SMS) - no extra step for the
        // customer, this runs silently in the background of their submit.
        if (get_option('yatoon_phone_lookup_enabled', '0') === '1' && !empty($customer_phone) && class_exists('YATOON_Twilio')) {
            $lookup = YATOON_Twilio::lookup_validate($customer_phone);
            if ($lookup['checked'] && !$lookup['valid']) {
                wp_send_json_error(array('message' => __('Please enter a valid, active phone number.', 'yatoon-booking-system')));
            }
            if ($lookup['checked'] && get_option('yatoon_phone_lookup_block_voip', '0') === '1' && $lookup['line_type'] === 'nonFixedVoip') {
                wp_send_json_error(array('message' => __('Please enter a mobile or landline phone number (not a VOIP number).', 'yatoon-booking-system')));
            }
        }

        // -- Layer 2: Blacklist check (phone, email, IP) --------------------
        $client_ip        = $this->invoke('get_client_ip');
        $blacklist_phones = array_filter(array_map('trim', explode("\n", get_option('yatoon_blacklist_phones', ''))));
        $blacklist_emails = array_filter(array_map('trim', explode("\n", get_option('yatoon_blacklist_emails', ''))));
        $blacklist_ips    = array_filter(array_map('trim', explode("\n", get_option('yatoon_blacklist_ips', ''))));

        if (in_array($customer_phone_normalized, array_map(fn( $p ) => preg_replace('/\D/', '', $p), $blacklist_phones), true)) {
            wp_send_json_error(array('message' => __('Unable to complete this booking. Please call us directly.', 'yatoon-booking-system')));
        }
        if (in_array(strtolower($customer_email), array_map('strtolower', $blacklist_emails), true)) {
            wp_send_json_error(array('message' => __('Unable to complete this booking. Please call us directly.', 'yatoon-booking-system')));
        }
        if (!empty($client_ip) && in_array($client_ip, $blacklist_ips, true)) {
            wp_send_json_error(array('message' => __('Unable to complete this booking. Please call us directly.', 'yatoon-booking-system')));
        }

        // -- Layer 3: IP rate limiting -------------------------------------
        if (!empty($client_ip)) {
            $rate_key     = 'yatoon_rate_' . md5($client_ip);
            $rate_data    = get_transient($rate_key);
            $rate_count   = $rate_data ? intval($rate_data) : 0;
            $rate_limit   = intval(get_option('yatoon_rate_limit_per_ip', 10));
            $rate_minutes = intval(get_option('yatoon_rate_limit_minutes', 10));
            if ($rate_count >= $rate_limit) {
                wp_send_json_error(array('message' => sprintf(
                    /* translators: %d: Number of minutes before another booking attempt is allowed. */
                    __('Too many booking attempts. Please wait %d minutes and try again, or call us directly.', 'yatoon-booking-system'),
                    $rate_minutes
                ),));
            }
            set_transient($rate_key, $rate_count + 1, $rate_minutes * MINUTE_IN_SECONDS);
        }

        // -- Layer 4: Per-phone future booking limit ------------------------
        // A phone number may not have more than N upcoming bookings.
        // Set to 0 in Protection settings to disable this check entirely.
        {
            global $wpdb;
            $tbl_bk_chk  = $wpdb->prefix . 'yatoon_bookings';
            $max_future  = intval(get_option('yatoon_max_future_bookings_per_phone', 0));

            if ($max_future > 0) {
                // DB stores start_time in UTC - compare against UTC now
                $now_str_chk = gmdate('Y-m-d H:i:s');

                // Auto-sync: mark past appointments as completed so they never block new bookings
                yatoon_db_query($wpdb->prepare(
                    "UPDATE $tbl_bk_chk
                        SET status = 'completed'
                      WHERE end_time < %s
                        AND status NOT IN ('cancelled','no_show','completed')",
                    $now_str_chk
                ));

                // Count future confirmed/pending bookings for this phone.
                // BUG FIX (v4.4.3): the previous query used REGEXP_REPLACE (only
                // available on MySQL 8+ / MariaDB 10.0.5+) and LIKE %digits%
                // which falsely matched any phone whose last digits happened to
                // contain the same substring. We now strip the common formatting
                // chars in pure SQL and compare the last 10 digits exactly.
                $future_count = yatoon_db_get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM $tbl_bk_chk
                      WHERE RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(customer_phone,'-',''),' ',''),'(',''),')',''),'+',''),'.',''),'\t',''), 10) = %s
                        AND start_time > %s
                        AND status NOT IN ('cancelled','no_show','completed')",
                    $customer_phone_normalized,
                    $now_str_chk
                ));
                if (intval($future_count) >= $max_future) {
                    wp_send_json_error(array('message' => sprintf(
                        /* translators: %d: Number of the customer's upcoming appointments. */
                        __('You already have %d upcoming appointments. Please cancel an existing appointment before booking a new one, or call us.', 'yatoon-booking-system'),
                        intval($future_count)
                    ),));
                }
            }
        }
        // ------------------------------------------------------------
        // END ANTI-ABUSE PROTECTION
        // ------------------------------------------------------------

        global $wpdb;
        $design_upload_service_ids = array();
        $design_upload_option_ids = $selected_options;
        $design_upload_services = array();
        $design_reference_by_service = array();
        if (!empty($_POST['services_json'])) {
            $design_upload_services = json_decode(wp_unslash($_POST['services_json']), true);
            if (is_array($design_upload_services)) {
                foreach ($design_upload_services as $design_upload_service) {
                    if (!empty($design_upload_service['service_id'])) {
                        $design_upload_service_ids[] = absint($design_upload_service['service_id']);
                    }
                    if (!empty($design_upload_service['option_ids']) && is_array($design_upload_service['option_ids'])) {
                        $design_upload_option_ids = array_merge(
                            $design_upload_option_ids,
                            array_map('absint', $design_upload_service['option_ids'])
                        );
                    }
                }
            }
        }
        if (empty($design_upload_service_ids) && $service_id) {
            $design_upload_service_ids[] = absint($service_id);
        }
        $design_upload_service_ids = array_values(array_unique(array_filter($design_upload_service_ids)));
        $design_upload_option_ids = array_values(array_unique(array_filter($design_upload_option_ids)));
        $design_upload_allowed = false;
        if (!empty($design_upload_service_ids)) {
            $design_placeholders = implode(',', array_fill(0, count($design_upload_service_ids), '%d'));
            $design_upload_allowed = (bool) yatoon_db_get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_services
                 WHERE id IN ($design_placeholders) AND allow_design_upload = 1",
                $design_upload_service_ids
            ));
        }
        if (!$design_upload_allowed && !empty($design_upload_option_ids)) {
            $design_option_placeholders = implode(',', array_fill(0, count($design_upload_option_ids), '%d'));
            $design_option_query_args = $design_upload_option_ids;
            $design_option_query_args[] = '%nail art%';
            $design_option_query_args[] = '%custom design%';
            $design_upload_allowed = (bool) yatoon_db_get_var($wpdb->prepare(
                "SELECT COUNT(*)
                 FROM {$wpdb->prefix}yatoon_service_options option_row
                 LEFT JOIN {$wpdb->prefix}yatoon_services linked_service
                    ON linked_service.square_id = option_row.square_id
                 LEFT JOIN {$wpdb->prefix}yatoon_service_options source_option
                    ON source_option.square_id = option_row.square_id
                   AND source_option.id != option_row.id
                 LEFT JOIN {$wpdb->prefix}yatoon_services source_service
                    ON source_service.id = source_option.service_id
                 WHERE option_row.id IN ($design_option_placeholders)
                   AND (
                        linked_service.allow_design_upload = 1
                        OR source_service.allow_design_upload = 1
                        OR LOWER(option_row.name) LIKE %s
                        OR LOWER(option_row.name) LIKE %s
                   )",
                $design_option_query_args
            ));
        }
        if (get_option('yatoon_allow_design_upload', '1') === '1' && is_array($design_upload_services)) {
            foreach ($design_upload_services as $design_index => $design_upload_service) {
                $attachment_id = absint($design_upload_service['design_attachment_id'] ?? 0);
                if (!$attachment_id) {
                    continue;
                }
                $posted_service_id = absint($design_upload_service['service_id'] ?? 0);
                $posted_option_ids = array_map('absint', (array) ( $design_upload_service['option_ids'] ?? array() ));
                if (!$this->invoke('service_allows_design_reference', $posted_service_id, $posted_option_ids)) {
                    wp_send_json_error(array('message' => __('A reference photo was attached to a service that does not allow design uploads.', 'yatoon-booking-system')));
                }
                $design_reference_by_service[ $design_index ] = $this->invoke('resolve_design_reference_attachment',
                    $attachment_id,
                    sanitize_text_field((string) ( $design_upload_service['design_upload_token'] ?? '' ))
                );
            }
        }
        if (get_option('yatoon_allow_design_upload', '1') === '1' && $design_upload_allowed) {
            if ($design_reference_by_service && count($design_upload_services) <= 1) {
                $design_reference_fields = reset($design_reference_by_service);
                $consent_booking_fields  = array_merge($consent_booking_fields, $design_reference_fields);
            } elseif (!$design_reference_by_service) {
                $design_reference_fields = $this->invoke('resolve_design_reference_upload');
                $consent_booking_fields  = array_merge($consent_booking_fields, $design_reference_fields);
            }
        }

        $table_staff           = $wpdb->prefix . 'yatoon_staff';
        $table_bookings        = $wpdb->prefix . 'yatoon_bookings';
        $table_booking_options = $wpdb->prefix . 'yatoon_booking_options';

        // Staff: local mode must stay inside WordPress. Square availability checks
        // only run when the active platform is Square.
        $platform = sanitize_key((string) get_option('yatoon_active_platform', 'local'));
        if (!in_array($platform, array('local', 'square', 'vagaro'), true)) {
            $platform = 'local';
        }
        $staff = null;
        if ($platform !== 'square') {
            if ($staff_id > 0) {
                $staff = yatoon_db_get_row($wpdb->prepare(
                    "SELECT * FROM $table_staff WHERE id = %d AND is_active = 1 AND is_bookable = 1",
                    $staff_id
                ));
            }

            if (!$staff) {
                $table_ss_local = $wpdb->prefix . 'yatoon_staff_services';
                $eligible_local = yatoon_db_get_results($wpdb->prepare(
                    "SELECT s.* FROM $table_staff s
                     INNER JOIN $table_ss_local ss ON s.id = ss.staff_id
                     WHERE ss.service_id = %d AND s.is_active = 1 AND s.is_bookable = 1
                     ORDER BY s.sort_order ASC, s.name ASC",
                    $service_id
                ));

                if (empty($eligible_local)) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
                    $eligible_local = yatoon_db_get_results(
                        "SELECT * FROM $table_staff WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC"
                    );
                }

                if (!empty($eligible_local)) {
                    $staff = $eligible_local[0];
                    $staff_id = intval($staff->id);
                }
            }
        }
        if ($platform === 'square' && $staff_id === 0) {
            $staff_map_json_req = isset($_POST['staff_map_json']) ? wp_unslash($_POST['staff_map_json']) : '';
            $staff_map_req = $staff_map_json_req ? json_decode($staff_map_json_req, true) : null;
            if (is_array($staff_map_req) && !empty($staff_map_req[0])) {
                $mapped_square_staff_id = sanitize_text_field($staff_map_req[0]);
                $table_staff_services_map = $wpdb->prefix . 'yatoon_staff_services';
                $mapped_staff = yatoon_db_get_row($wpdb->prepare(
                    "SELECT s.* FROM $table_staff s
                     INNER JOIN $table_staff_services_map ss ON s.id = ss.staff_id
                     WHERE s.square_id = %s AND ss.service_id = %d
                       AND s.is_active = 1 AND s.is_bookable = 1 LIMIT 1",
                    $mapped_square_staff_id,
                    $service_id
                ));
                if ($mapped_staff) {
                    $staff = $mapped_staff;
                    $staff_id = intval($mapped_staff->id);
                }
            }
        }
        if ($platform === 'square' && $staff_id > 0) {
            $staff = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_staff WHERE id = %d", $staff_id));
            // For named staff, verify with Square they are actually available (catches blocked/off days)
            if ($staff) {
                $ns_var_id = null;
                $table_opts_ns = $wpdb->prefix . 'yatoon_service_options';
                if (!empty($selected_options)) {
                    $ids_ns = implode(',', array_map('intval', $selected_options));
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $ns_var = yatoon_db_get_row("SELECT square_id FROM $table_opts_ns WHERE id IN ($ids_ns) AND square_id != '' ORDER BY CASE WHEN group_name = 'Add-on' THEN 1 ELSE 0 END, sort_order ASC, id ASC LIMIT 1");
                    if ($ns_var) { $ns_var_id = $ns_var->square_id;
                    }
                }
                if (!$ns_var_id) {
                    $ns_var = yatoon_db_get_row($wpdb->prepare(
                        "SELECT square_id FROM $table_opts_ns WHERE service_id=%d AND square_id != '' LIMIT 1",
                        $service_id
                    ));
                    if ($ns_var) { $ns_var_id = $ns_var->square_id;
                    }
                }
                if ($ns_var_id) {
                    $ns_start_dt = new DateTime($start_at);
                    $ns_start_ts = $ns_start_dt->getTimestamp();
                    $ns_dur      = intval($service->duration_minutes ?: 60);
                    $ns_win_s    = clone $ns_start_dt;
$ns_win_s->setTimezone(new DateTimeZone('UTC'));
                    $ns_win_e    = clone $ns_start_dt;
$ns_win_e->modify('+' . ( $ns_dur + 61 ) . ' minutes')->setTimezone(new DateTimeZone('UTC'));
                    $ns_s_iso    = $ns_win_s->format('Y-m-d\TH:i:s\Z');
                    $ns_e_iso    = $ns_win_e->format('Y-m-d\TH:i:s\Z');

                    // Resolve add-on variation IDs for multi-segment verification
                    $ns_addon_var_ids = array();
                    if (!empty($selected_options)) {
                        $table_opts_ns2 = $wpdb->prefix . 'yatoon_service_options';
                        $ns_opt_ids_str = implode(',', array_map('intval', $selected_options));
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        $ns_addon_rows = yatoon_db_get_results(
                            "SELECT square_id FROM $table_opts_ns2
                             WHERE id IN ($ns_opt_ids_str) AND square_id != ''
                               AND group_name = 'Add-on'"
                        );
                        foreach ((array) $ns_addon_rows as $ns_ar) {
                            $ns_addon_var_ids[] = $ns_ar->square_id;
                        }
                    }

                    if (!empty($ns_addon_var_ids)) {
                        // Multi-segment: main + add-ons for this specific staff
                        $ns_segs = array(array('variation_id' => $ns_var_id, 'team_member_id' => $staff->square_id));
                        foreach ($ns_addon_var_ids as $ns_av_id) {
                            $ns_segs[] = array('variation_id' => $ns_av_id, 'team_member_id' => $staff->square_id);
                        }
                        $ns_resp = $this->square_api->search_availability_multi_segment($ns_segs, $ns_s_iso, $ns_e_iso);
                    } else {
                        $ns_resp = $this->square_api->search_availability($ns_var_id, $ns_s_iso, $ns_e_iso, $staff->square_id);
                    }
                    $ns_ok = false;
                    if (!is_wp_error($ns_resp) && !empty($ns_resp['availabilities'])) {
                        foreach ($ns_resp['availabilities'] as $ns_av) {
                            if (empty($ns_av['start_at'])) { continue;
                            }
                            if ( yatoon_square_availability_matches_requested_start( $ns_av['start_at'], $ns_start_ts ) ) {
                                $ns_ok = true;
break;
                            }
                        }
                    }
                    if (!$ns_ok) {
                        $booking_error(
                            __('Sorry, the selected staff member is not available at this time. Please choose a different time or staff.', 'yatoon-booking-system'),
                            'staff_unavailable',
                            'edit_appointment',
                            array('no_staff' => true)
                        );
                        return;
                    }
                }
            }
        }
        if ($platform === 'square' && !$staff) {
            // Any-staff: ask Square directly who is available at this time.
            // Square knows working hours, personal events (Busy blocks), and existing bookings.
            // We trust Square's answer completely - same principle as Pass2.
            $table_ss_sg = $wpdb->prefix . 'yatoon_staff_services';
            $eligible_sg = yatoon_db_get_results($wpdb->prepare(
                "SELECT s.* FROM $table_staff s
                 INNER JOIN $table_ss_sg ss ON s.id = ss.staff_id
                 WHERE ss.service_id = %d AND s.is_active=1 AND s.is_bookable=1
                 ORDER BY s.sort_order ASC, s.name ASC",
                $service_id
            ));
            if (empty($eligible_sg)) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $eligible_sg = yatoon_db_get_results(
                    "SELECT * FROM $table_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order ASC, name ASC"
                );
            }

            // Get variation ID for this service (needed for search_availability)
            // The column is 'square_id' in yatoon_service_options (not 'square_variation_id')
            $sg_var_id = null;
            $table_opts_sg = $wpdb->prefix . 'yatoon_service_options';
            if (!empty($selected_options)) {
                $ids_sg = implode(',', array_map('intval', $selected_options));
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $sg_var = yatoon_db_get_row("SELECT square_id FROM $table_opts_sg WHERE id IN ($ids_sg) AND square_id != '' ORDER BY CASE WHEN group_name = 'Add-on' THEN 1 ELSE 0 END, sort_order ASC, id ASC LIMIT 1");
                if ($sg_var) { $sg_var_id = $sg_var->square_id;
                }
            }
            if (!$sg_var_id) {
                $sg_var = yatoon_db_get_row($wpdb->prepare(
                    "SELECT square_id FROM $table_opts_sg WHERE service_id=%d AND square_id != '' LIMIT 1",
                    $service_id
                ));
                if ($sg_var) { $sg_var_id = $sg_var->square_id;
                }
            }

            // Build query window: [start_at, start_at + dur + 61min] in UTC ISO format
            $sg_svc_dur = YATOON_Business_Hours::get_staff_service_duration( $service_id, 0, intval($service->duration_minutes ?: 60), $selected_options );
            $sg_start_dt = new DateTime($start_at);
            $sg_start_ts = $sg_start_dt->getTimestamp();
            $sg_win_s = clone $sg_start_dt;
$sg_win_s->setTimezone(new DateTimeZone('UTC'));
            $sg_win_e = clone $sg_start_dt;
$sg_win_e->modify('+' . ( $sg_svc_dur + 61 ) . ' minutes')->setTimezone(new DateTimeZone('UTC'));
            $sg_s_iso = $sg_win_s->format('Y-m-d\TH:i:s\Z');
            $sg_e_iso = $sg_win_e->format('Y-m-d\TH:i:s\Z');

            if ($sg_var_id) {
                // Resolve add-on variation IDs for multi-segment check (if any add-ons selected)
                $sg_addon_var_ids = array();
                if (!empty($selected_options)) {
                    $table_opts_sg2 = $wpdb->prefix . 'yatoon_service_options';
                    $sg_opt_ids_str = implode(',', array_map('intval', $selected_options));
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $sg_addon_rows = yatoon_db_get_results(
                        "SELECT square_id, duration_minutes FROM $table_opts_sg2
                         WHERE id IN ($sg_opt_ids_str) AND square_id != ''
                           AND group_name = 'Add-on'"
                    );
                    foreach ((array) $sg_addon_rows as $sg_addon_row) {
                        $sg_addon_var_ids[] = $sg_addon_row->square_id;
                    }
                }

                // Step 1: Query Square without specifying a team member to get the whitelist
                // of truly available staff (respects working hours + All-Day Personal Events).
                // If add-ons are present, use multi-segment so Square validates the full window.
                if (!empty($sg_addon_var_ids)) {
                    $sg_any_segs = array(array('variation_id' => $sg_var_id));
                    foreach ($sg_addon_var_ids as $addon_vid) {
                        $sg_any_segs[] = array('variation_id' => $addon_vid);
                    }
                    $sg_any_resp = $this->square_api->search_availability_multi_segment($sg_any_segs, $sg_s_iso, $sg_e_iso);
                } else {
                    $sg_any_resp = $this->square_api->search_availability($sg_var_id, $sg_s_iso, $sg_e_iso);
                }
                $sq_available_ids = array();
                if (!is_wp_error($sg_any_resp) && !empty($sg_any_resp['availabilities'])) {
                    foreach ($sg_any_resp['availabilities'] as $sg_av) {
                        if (empty($sg_av['start_at'])) { continue;
                        }
                        if ( yatoon_square_availability_matches_requested_start( $sg_av['start_at'], $sg_start_ts ) ) {
                            foreach ($sg_av['appointment_segments'] ?? array() as $seg) {
                                $tid = $seg['team_member_id'] ?? '';
                                if ($tid) { $sq_available_ids[ $tid ] = true;
                                }
                            }
                        }
                    }
                }
                yatoon_safe_log('SBS single-svc: Square available team IDs' . ( !empty($sg_addon_var_ids) ? ' (multi-seg)' : '' ) . ': ' . implode(', ', array_keys($sq_available_ids)));

                // Step 2: Ask Square directly for each eligible staff, skip if not in whitelist
                foreach ($eligible_sg as $cand_sg) {
                    if (empty($cand_sg->square_id)) { continue;
                    }

                    // Must be in the whitelist - filters out All-Day Blocked staff
                    if (!empty($sq_available_ids) && !isset($sq_available_ids[ $cand_sg->square_id ])) {
                        yatoon_safe_log("SBS single-svc: {$cand_sg->name} - blocked (not in Square available list)");
                        continue;
                    }

                    // If add-ons present, verify with multi-segment query per staff
                    if (!empty($sg_addon_var_ids)) {
                        $sg_cand_segs = array(array('variation_id' => $sg_var_id, 'team_member_id' => $cand_sg->square_id));
                        foreach ($sg_addon_var_ids as $addon_vid) {
                            $sg_cand_segs[] = array('variation_id' => $addon_vid, 'team_member_id' => $cand_sg->square_id);
                        }
                        $sg_resp = $this->square_api->search_availability_multi_segment($sg_cand_segs, $sg_s_iso, $sg_e_iso);
                    } else {
                        $sg_resp = $this->square_api->search_availability($sg_var_id, $sg_s_iso, $sg_e_iso, $cand_sg->square_id);
                    }
                    if (is_wp_error($sg_resp) || empty($sg_resp['availabilities'])) {
                        yatoon_safe_log("SBS single-svc: {$cand_sg->name} - Square says not available");
                        continue;
                    }
                    foreach ($sg_resp['availabilities'] as $sg_av) {
                        if (empty($sg_av['start_at'])) { continue;
                        }
                        if ( yatoon_square_availability_matches_requested_start( $sg_av['start_at'], $sg_start_ts ) ) {
                            $staff = $cand_sg;
                            yatoon_safe_log("SBS single-svc: {$cand_sg->name} - Square confirmed available");
                            break 2;
                        }
                    }
                    yatoon_safe_log("SBS single-svc: {$cand_sg->name} - no slot near requested time");
                }
            } else {
                // No variation ID - fallback to first eligible (Square will reject if unavailable)
                $staff = !empty($eligible_sg) ? $eligible_sg[0] : null;
                if ($staff) { yatoon_safe_log("SBS single-svc: no variation ID, fallback to {$staff->name}");
                }
            }
        }
        if (!$staff) {
            $booking_error(
                __('No staff available for this service. Please choose another time or staff.', 'yatoon-booking-system'),
                'no_qualified_staff',
                'edit_appointment',
                array('no_staff' => true)
            );
        }

        // Service option price/duration
        $booking_location_id = absint( $_POST['yatoon_location_id'] ?? 0 );
        $price_staff_id = $requested_staff_id > 0 ? $staff->id : 0;
        $total_price    = YATOON_Business_Hours::get_staff_service_price( $service_id, $price_staff_id, $service->price, $booking_location_id );
        $total_duration = intval($service->duration_minutes);

        if (!empty($selected_options)) {
            $table_options = $wpdb->prefix . 'yatoon_service_options';
            $ids_str = implode(',', array_map('intval', $selected_options));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $options = yatoon_db_get_results("SELECT * FROM $table_options WHERE id IN ($ids_str) ORDER BY sort_order ASC, id ASC");
            if (!empty($options)) {
                $option_totals = yatoon_option_totals( $total_price, $total_duration, $options );
                $total_price = $option_totals['price'];
                $total_duration = $option_totals['duration'];
            }
        }

        $total_duration = YATOON_Business_Hours::get_staff_service_duration( $service_id, $staff->id, $total_duration, $selected_options );

        $site_tz = yatoon_timezone();
        $start_time = new DateTime($start_at, $site_tz);
        $start_time->setTimezone($site_tz);
        $end_time   = clone $start_time;
        $end_time->modify("+{$total_duration} minutes");

        // Dynamic pricing is calculated from trusted database prices and the
        // validated appointment context. The same calculator is also used by
        // payment-intent creation, so the charged and stored totals cannot
        // diverge when peak/off-peak rules are active.
        if ( class_exists( 'YATOON_Dynamic_Pricing' ) ) {
            $dynamic_quote = YATOON_Dynamic_Pricing::quote(
                $total_price,
                array(
                    'service_id'  => $service_id,
                    'staff_id'    => $staff->id,
                    'location_id' => $booking_location_id,
                    'start_at'    => $start_time->format( 'Y-m-d H:i:s' ),
                )
            );
            $total_price = (float) $dynamic_quote['total'];
        }

        $rule_platform = sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) );
        $staff_location_allowed = ! class_exists( 'YATOON_Staff_Locations' )
            || ( 'local' === $rule_platform
                ? YATOON_Staff_Locations::allows( $staff->id, $service_id, $booking_location_id, $start_time, $end_time )
                : YATOON_Staff_Locations::is_assigned( $staff->id, $service_id, $booking_location_id ) );
        if ( ! $staff_location_allowed ) {
            wp_send_json_error( array( 'message' => __( 'The selected staff member is not available for this service at this location.', 'yatoon-booking-system' ) ) );
        }
        if ( 'local' === $rule_platform && class_exists( 'YATOON_Group_Appointments' ) && YATOON_Group_Appointments::staff_has_session_conflict( $staff->id, $start_time, $end_time ) ) {
            wp_send_json_error( array( 'message' => __( 'The selected staff member is leading a group session at this time.', 'yatoon-booking-system' ) ) );
        }
        if ( class_exists( 'YATOON_Microsoft_Graph' ) && YATOON_Microsoft_Graph::is_busy( $start_time, $end_time, $staff->id ) ) {
            wp_send_json_error( array( 'message' => __( 'That time is busy in Outlook Calendar. Please choose another time.', 'yatoon-booking-system' ) ) );
        }

        $platform = sanitize_key((string) get_option('yatoon_active_platform', 'local'));
        if (!in_array($platform, array('local', 'square', 'vagaro'), true)) {
            $platform = 'local';
        }
        if ($is_test_booking && $platform !== 'local') {
            wp_send_json_error(array(
                'message' => __('Test booking mode creates local WordPress bookings only. Switch Booking Platform to Local Only before running a test booking.', 'yatoon-booking-system'),
            ));
        }
        if ( in_array( $platform, array( 'local', 'square' ), true ) && ! YATOON_Change_Service_Safety::booking_storage_is_transactional() ) {
            $booking_error( __( 'The booking database cannot save appointments safely. Please contact the salon.', 'yatoon-booking-system' ), 'booking_storage_unavailable' );
        }

        // -- Serialize local booking creation on the calendar day(s) touched.
        //
        // 4.4.3: this used to key the lock on start-minute + service-ID set,
        // which failed to serialize the cases that actually double-book (same
        // staff, overlapping window, different service or different start).
        // See acquire_booking_day_locks() for the full explanation.
        //
        // The lock is taken here -- before staff assignment -- so that the
        // whole "pick a staff member, confirm they're free, insert the row"
        // sequence runs as one critical section. Taking it later would leave
        // the check-then-insert gap open, which is the bug we are closing.
        //
        // 4.7.0: Vagaro joins local here. Square can stay unlocked because
        // Square owns the calendar and rejects a conflicting booking itself,
        // but the Vagaro integration is a one-way push -- Vagaro never turns a
        // booking down -- so an unlocked Vagaro site had neither a local lock
        // nor a remote arbiter, and two simultaneous customers could both be
        // written and both be pushed.
        $local_booking_lock_key = false;
        if ( in_array( $platform, array( 'local', 'vagaro' ), true ) ) {
            $local_booking_lock_key = YATOON_Booking_Lock::acquire( $start_time, $end_time );
            if (!$local_booking_lock_key) {
                // 4.7.0: tell the two failures apart. A busy calendar clears in
                // seconds and "try again" is the right advice; a database that
                // cannot grant advisory locks never clears, and telling the
                // customer to retry would loop them forever while the operator
                // sees nothing. Site Health explains the second case.
                if ( 'unsupported' === YATOON_Booking_Lock::last_failure() ) {
                    yatoon_safe_log( 'Yatoon: booking refused because this database does not grant advisory locks (GET_LOCK returned NULL). See Tools > Site Health.' );
                    wp_send_json_error(array(
                        'message' => __('Online booking is temporarily unavailable. Please contact the salon to book this appointment.', 'yatoon-booking-system'),
                        'error_code' => 'booking_locks_unavailable',
                    ));
                }
                wp_send_json_error(array(
                    'message' => __('That time is being booked right now. Please wait a few seconds and try again.', 'yatoon-booking-system'),
                ));
            }
            // GET_LOCK is released when the connection closes, but persistent
            // connections (and long-running FPM workers) can keep it alive, so
            // release explicitly on every exit path including wp_send_json_*.
            register_shutdown_function(array($this, 'release_booking_locks'), $local_booking_lock_key);
        }

        // -- Atomically claim the coupon now that all validation has passed.
        //    Concurrent bookings cannot blow past usage_limit because
        //    claim_coupon() does the limit check + increment in one SQL.
        //    On any failure path BELOW this point that exits without inserting
        //    a booking row, release_coupon() must be called (see insert error
        //    branches and the wrapper at the end of create_booking).
        if ( $coupon_code !== '' && class_exists( 'YATOON_Growth_Modules' ) ) {
            $claimed_coupon = YATOON_Growth_Modules::claim_coupon( $coupon_code );
            if ( ! $claimed_coupon ) {
                wp_send_json_error( array(
                    'message' => __( 'This coupon is no longer available (expired or usage limit reached). Please remove it and try again.', 'yatoon-booking-system' ),
                ) );
            }
        }

        // -- Staff overlap check (single-service) ------------------------------
        //
        // 4.4.3: this block used to carry the comment "Prevents double-bookings
        // when two customers submit simultaneously" while the body did nothing
        // but write a log line and fall through. It prevented nothing, and the
        // comment actively misled anyone auditing this path.
        //
        // The behaviour now depends on who owns the calendar:
        //
        //   local  -> our database IS the source of truth. A conflict here is
        //             real and MUST block, otherwise we knowingly write a
        //             double booking. We are inside the day lock at this
        //             point, so this read cannot race an unseen insert.
        //   square -> Square owns the calendar and our mirror can legitimately
        //             be stale (e.g. cancelled in Square, not yet synced).
        //             Log and let the Square API reject it if it disagrees.
        if (!empty($staff->id)) {
            $ov_s = $start_time->format('Y-m-d H:i:s');
            $ov_e = $end_time->format('Y-m-d H:i:s');
            // 4.7.0: buffer-aware. The plain overlap query this replaced
            // ignored buffer_before_min / buffer_after_min, so a slot the
            // picker correctly hid was still accepted on submit.
            $ov_conflict = YATOON_Business_Hours::staff_has_buffered_conflict(
                intval($staff->id),
                intval($service_id ?? 0),
                $start_time,
                $end_time
            );
            if ($ov_conflict) {
                if ($platform === 'local' || $platform === 'vagaro') {
                    if ($claimed_coupon && class_exists('YATOON_Growth_Modules')) {
                        YATOON_Growth_Modules::release_coupon($coupon_code);
                    }
                    yatoon_safe_log("Yatoon overlap: blocked double booking for staff {$staff->name} at {$ov_s}-{$ov_e} (conflicts with booking {$ov_conflict}).");
                    wp_send_json_error(array(
                        'message' => __('Sorry, that time slot was just taken. Please choose another time.', 'yatoon-booking-system'),
                    ));
                }
                // Square mode: our mirror may be stale; Square is the arbiter.
                yatoon_safe_log("Yatoon overlap: DB conflict for staff {$staff->name} at {$ov_s}-{$ov_e}, proceeding - Square is the final arbiter.");
            }
        }
        // end single-service overlap check

        // Local / Vagaro: validate slot -> store locally -> send email
        // -- VAGARO MODE ------------------------------------------------------
        if ( $platform === 'vagaro' ) {
            if ( ! class_exists( 'YATOON_Vagaro_API' ) ) {
                require_once SBS_PLUGIN_DIR . 'includes/class-yatoon-vagaro-api.php';
            }
            $vagaro = new YATOON_Vagaro_API();
            global $wpdb;

            $customer_name  = sanitize_text_field( wp_unslash( $_POST['customer_name']  ?? '' ) );
            $customer_email = sanitize_email(       wp_unslash( $_POST['customer_email'] ?? '' ) );
            $customer_phone = sanitize_text_field( wp_unslash( $_POST['customer_phone'] ?? '' ) );
            $service_id     = absint( $_POST['service_id'] ?? 0 );
            $staff_id       = absint( $_POST['staff_id']   ?? 0 );
            $start_at       = sanitize_text_field( wp_unslash( $_POST['start_at'] ?? '' ) );
            $notes          = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) );

            $svc   = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_services WHERE id = %d", $service_id ) ); // phpcs:ignore
            $staff = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_staff WHERE id = %d", $staff_id ) );     // phpcs:ignore

            if ( ! $svc ) {
                wp_send_json_error( array( 'message' => __( 'Service not found.', 'yatoon-booking-system' ) ) );
            }

            $vagaro_service_id  = $svc->square_id ?? '';
            $vagaro_employee_id = $staff ? ( $staff->square_id ?? '' ) : '';

            if ( empty( $vagaro_service_id ) ) {
                wp_send_json_error( array( 'message' => __( 'This service is not linked to Vagaro. Please contact us.', 'yatoon-booking-system' ) ) );
            }

            // Parse start time
            $start_dt = new DateTime( $start_at, yatoon_timezone() );
            $start_dt->setTimezone( yatoon_timezone() );
            $end_dt   = clone $start_dt;
            $end_dt->modify( '+' . intval( $svc->duration_minutes ) . ' minutes' );

            // Build Vagaro appointment payload
            $vagaro_payload = array(
                'serviceId'   => $vagaro_service_id,
                'startTime'   => $start_dt->format( 'Y-m-d\TH:i:s' ),
                'endTime'     => $end_dt->format( 'Y-m-d\TH:i:s' ),
                'clientName'  => $customer_name,
                'clientEmail' => $customer_email,
                'clientPhone' => $customer_phone,
                'notes'       => $notes,
            );
            if ( $vagaro_employee_id ) {
                $vagaro_payload['employeeId'] = $vagaro_employee_id;
            }

            $gift_remote_begin();
            $vagaro_resp = $vagaro->create_booking( $vagaro_payload );

            if ( is_wp_error( $vagaro_resp ) ) {
                wp_send_json_error( array( 'message' => $vagaro_resp->get_error_message() ) );
            }

            $vagaro_booking_id = $vagaro_resp['id'] ?? $vagaro_resp['appointmentId'] ?? '';

            // Save to local DB
            $vagaro_net     = max(0, round((float) $total_price, 2));
            $vagaro_payable = YATOON_Tax::payable_total( $vagaro_net, $service_id ) + $tip_amount;
            $gift_card_amount = yatoon_gift_card_available_amount($gift_card_code, $vagaro_payable);
            $local_saved = YATOON_Change_Service_Safety::insert_booking_selection( array_merge( array(
                'square_booking_id' => $vagaro_booking_id,
                'customer_name'     => $customer_name,
                'customer_email'    => $customer_email,
                'customer_phone'    => $customer_phone,
                'service_id'        => $service_id,
                'staff_id'          => $staff_id,
                'start_time'        => $start_dt->format( 'Y-m-d H:i:s' ),
                'end_time'          => $end_dt->format( 'Y-m-d H:i:s' ),
                'status'            => $initial_status,
                'notes'             => $notes,
                'total_price'       => $vagaro_payable,
                'tip_amount'        => $tip_amount,
                'square_synced'     => 1,
            ), $client_reference_fields, $consent_booking_fields, YATOON_Tax::booking_fields( $vagaro_net, $service_id ) ), $selected_options, static function ( $id ) use ( $gift_remote_prepare ) { return $gift_remote_prepare( array( $id ) ); } );
            if ( false === $local_saved ) {
                $booking_error( __( 'Vagaro accepted the appointment, but WordPress could not save it. Please contact the salon before trying again.', 'yatoon-booking-system' ), 'vagaro_local_save_failed', 'contact_salon', array( 'outcome_uncertain' => true ) );
            }
            $local_booking_id = $local_saved;
            $gift_remote_finish();

            // Generate manage token
            $manage_token = '';
            if ( class_exists( 'Yatoon_Manage_Booking' ) && $local_booking_id ) {
                $manage_token = Yatoon_Manage_Booking::create_token( $local_booking_id );
            }

            $booking_data = array(
                'booking_id'    => $local_booking_id,
                'customer_name' => $customer_name, 'customer_email' => $customer_email,
                'customer_phone'=> $customer_phone, 'service_name'   => $svc->name,
                'staff_name'    => $staff ? $staff->name : '', 'start_time' => $start_dt->format('Y-m-d H:i:s'),
                'end_time'      => $end_dt->format('Y-m-d H:i:s'), 'total_price' => $vagaro_payable, 'gift_card_amount' => $gift_card_amount, 'amount_due' => max(0, round($vagaro_payable - $gift_card_amount, 2)),
                'notes'         => $notes, 'manage_token'  => $manage_token, 'selected_options' => array(),
            ) + $consent_booking_fields;
            if ( get_option( 'yatoon_send_confirmation_email', '1' ) === '1' && $customer_email ) {
                $this->invoke('send_confirmation_email',  $booking_data, $svc, $staff );
            }
            do_action( 'yatoon_booking_created', $booking_data );

            wp_send_json_success( array(
                'booking_id'    => $local_booking_id,
                'vagaro_id'     => $vagaro_booking_id,
                'manage_token'  => $manage_token,
                'manage_url'    => $manage_token ? Yatoon_Manage_Booking::get_manage_url( $manage_token ) : '',
                'service_name'  => $svc->name ?? '',
                'woocommerce_checkout_url' => class_exists('YATOON_WooCommerce') ? YATOON_WooCommerce::checkout_url($local_booking_id) : '',
                'design_attachment_id' => $design_reference_fields['design_attachment_id'] ?? 0,
                'design_image_url' => $design_reference_fields['design_image_url'] ?? '',
                'design_upload_token' => $design_reference_fields['design_upload_token'] ?? '',
                'message'       => __( 'Booking confirmed!', 'yatoon-booking-system' ),
            ) );
        }

        if ($platform !== 'square') {
            // Local mode booking flow - mirrors Square flow but uses local DB
            // ------------------------------------------------------------
            $timezone_local  = yatoon_timezone_string();
            $tz_obj_local    = new DateTimeZone($timezone_local);
            $start_time_obj  = new DateTime($start_at, $tz_obj_local);

            $table_options_local = $wpdb->prefix . 'yatoon_service_options';
            $table_ss_local      = $wpdb->prefix . 'yatoon_staff_services';

            // Helper: get eligible staff for a service
            $get_eligible_local = function ( $svc_id ) use ( $wpdb, $table_staff, $table_ss_local, $start_at, $booking_location_id ) {
                $assigned = yatoon_db_get_results($wpdb->prepare(
                    "SELECT s.* FROM $table_staff s
                     INNER JOIN $table_ss_local ss ON s.id = ss.staff_id
                     WHERE ss.service_id = %d AND s.is_active=1 AND s.is_bookable=1
                     ORDER BY s.sort_order ASC, s.name ASC",
                    $svc_id
                ));
                if (empty($assigned)) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
                    $assigned = yatoon_db_get_results("SELECT * FROM $table_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order ASC, name ASC");
                }
                if ( class_exists( 'YATOON_Staff_Locations' ) ) {
                    $assigned = YATOON_Staff_Locations::filter_staff( (array) $assigned, $svc_id, $booking_location_id );
                }
                return class_exists('YATOON_Salon_Operations') ? YATOON_Salon_Operations::rank_staff((array) $assigned, $svc_id, $start_at) : $assigned;
            };

            $services_json_local  = isset($_POST['services_json']) ? wp_unslash($_POST['services_json']) : '';
            $multi_services_local = $services_json_local ? json_decode($services_json_local, true) : null;

            // ===== MULTI-SERVICE LOCAL BOOKING ===============================
            if ($multi_services_local && is_array($multi_services_local) && count($multi_services_local) > 1) {

                // -- Staff assignment -----------------------------------------
                $assigned_local       = array();
                // Track staff usage per guest_label so different guests can share
                // the same staff member (they start at the same time, not sequentially).
                $used_staff_per_guest = array(); // guest_label => [staff_id, ...]

                // Pass 1: named staff
                foreach ($multi_services_local as $idx => $svc_data) {
                    $svc_stf     = intval($svc_data['staff_id'] ?? 0);
                    $guest_label = isset($svc_data['guest_label']) && $svc_data['guest_label'] !== '' ? $svc_data['guest_label'] : 'Me';
                    if ($svc_stf > 0) {
                        $stf_row = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_staff WHERE id = %d AND is_active=1 AND is_bookable=1", $svc_stf));
                        if ($stf_row) {
                            $assigned_local[ $idx ] = $stf_row;
                            $used_staff_per_guest[ $guest_label ][] = intval($stf_row->id);
                        }
                    }
                }

                // Pass 2: any staff - prefer unused staff, but never assign a staff
                // to two services whose time windows overlap (across any guest).
                // Pre-compute offset+duration per index so we can check overlaps.
	                {
	                    $pos_dur_local = array();
	                    $guest_off_tmp = array();
                    foreach ($multi_services_local as $idx => $svc_data) {
                        $gl  = isset($svc_data['guest_label']) && $svc_data['guest_label'] !== '' ? $svc_data['guest_label'] : 'Me';
                        $sid = intval($svc_data['service_id'] ?? 0);
                        $opts = array_map('intval', (array) ( $svc_data['option_ids'] ?? array() ));
	                        $dur = intval(yatoon_db_get_var($wpdb->prepare("SELECT duration_minutes FROM $table_services WHERE id = %d", $sid)) ?: 60);
	                        if (!empty($opts)) {
	                            $ids_pl = implode(',', array_map('intval', $opts));
	                            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	                            $opt_rows = yatoon_db_get_results("SELECT * FROM $table_options_local WHERE id IN ($ids_pl) ORDER BY sort_order ASC, id ASC");
	                            $dur = yatoon_option_totals( 0, $dur, $opt_rows )['duration'];
	                        }
	                        $requested_staff_for_duration = intval( $svc_data['staff_id'] ?? 0 );
	                        $dur = YATOON_Business_Hours::get_staff_service_duration( $sid, $requested_staff_for_duration, max(1, $dur), $opts );
                        $off = $guest_off_tmp[ $gl ] ?? 0;
                        $pos_dur_local[ $idx ] = array('offset' => $off, 'duration' => $dur, 'guest_label' => $gl);
	                        $guest_off_tmp[ $gl ] = $off + $dur;
	                    }
	                }

                $local_candidate_available_for_window = function ( $candidate_staff_id, $offset_min, $duration_min, $resource_service_id = 0 ) use ( $wpdb, $table_bookings, $start_time_obj, $tz_obj_local, $booking_location_id ) {
	                    $candidate_staff_id = intval($candidate_staff_id);
	                    if ($candidate_staff_id <= 0) { return false;
                        }

	                    $svc_start_check = clone $start_time_obj;
	                    if (intval($offset_min) > 0) { $svc_start_check->modify('+' . intval($offset_min) . ' minutes');
                        }
                    $svc_end_check = clone $svc_start_check;
                    $svc_end_check->modify('+' . max(1, intval($duration_min)) . ' minutes');

                    if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::allows( $candidate_staff_id, $resource_service_id, $booking_location_id, $svc_start_check, $svc_end_check ) ) { return false;
                    }

	                    $slot_date = $svc_start_check->format('Y-m-d');
	                    $day_hours = YATOON_Business_Hours::get_day_hours($slot_date);
	                    if (!$day_hours) { return false;
                        }
                        if ( ! YATOON_Business_Hours::window_fits_day_hours( $day_hours, $svc_start_check, $svc_end_check ) ) { return false;
                        }

	                    // 4.7.0: buffer-aware, and the notice window is enforced
	                    // here too rather than only being hidden in the picker.
	                    if ( YATOON_Business_Hours::violates_booking_cutoff( $svc_start_check, $resource_service_id, $tz_obj_local )
	                        || YATOON_Business_Hours::violates_booking_horizon( $svc_start_check, $tz_obj_local ) ) { return false;
                        }
	                    $conflict = YATOON_Business_Hours::staff_has_buffered_conflict(
	                        $candidate_staff_id,
	                        $resource_service_id,
	                        $svc_start_check,
	                        $svc_end_check
	                    );
	                    if ($conflict) { return false;
                        }
	                    if ($resource_service_id && class_exists('YATOON_Resources') && !YATOON_Resources::is_available($resource_service_id, $svc_start_check, $svc_end_check)) { return false;
                        }

	                    // 4.4.3: external calendar busy time (two-way Google sync).
	                    if (YATOON_Business_Hours::has_external_busy_conflict($candidate_staff_id, $svc_start_check, $svc_end_check)) { return false;
                        }

	                    return !YATOON_Business_Hours::has_staff_time_off_conflict($candidate_staff_id, $svc_start_check, $svc_end_check, $tz_obj_local);
	                };

	                $candidate_sets_local = array();
	                foreach ($multi_services_local as $idx => $svc_data) {
	                    $svc_id  = intval($svc_data['service_id'] ?? 0);
	                    $svc_stf = intval($svc_data['staff_id'] ?? 0);
	                    $candidates = array();
	                    if ($svc_stf > 0) {
	                        if (isset($assigned_local[ $idx ])) {
	                            $candidates[] = $assigned_local[ $idx ];
	                        }
	                    } else {
	                        $candidates = $get_eligible_local($svc_id);
	                    }
	                    $candidate_sets_local[ $idx ] = $candidates;
	                }

	                $assignment_is_available = function ( $candidate, $idx, $current_assignment ) use ( $pos_dur_local, $local_candidate_available_for_window, $multi_services_local ) {
	                    $cid = intval($candidate->id);
	                    $cur_off = $pos_dur_local[ $idx ]['offset'] ?? 0;
	                    $cur_dur = $pos_dur_local[ $idx ]['duration'] ?? 60;
	                    $cur_end = $cur_off + $cur_dur;
	                    $resource_service_id = intval($multi_services_local[ $idx ]['service_id'] ?? 0);
	                    if (!$local_candidate_available_for_window($cid, $cur_off, $cur_dur, $resource_service_id)) {
	                        return false;
	                    }
	                    foreach ($current_assignment as $prev_idx => $prev_stf) {
	                        if (!$prev_stf || intval($prev_stf->id) !== $cid) {
	                            continue;
	                        }
	                        $prev_off = $pos_dur_local[ $prev_idx ]['offset'] ?? 0;
	                        $prev_end = $prev_off + ( $pos_dur_local[ $prev_idx ]['duration'] ?? 60 );
	                        if ($prev_off < $cur_end && $prev_end > $cur_off) {
	                            return false;
	                        }
	                    }
	                    return true;
	                };

	                $assigned_local = array();
	                $assign_indexes_local = array_keys($multi_services_local);
	                usort($assign_indexes_local, function ( $a, $b ) use ( $candidate_sets_local ) {
	                    return count($candidate_sets_local[ $a ] ?? array()) <=> count($candidate_sets_local[ $b ] ?? array());
	                });
	                $try_assign_local = function ( $pos, $current_assignment ) use ( &$try_assign_local, $assign_indexes_local, $candidate_sets_local, $assignment_is_available ) {
	                    if ($pos >= count($assign_indexes_local)) {
	                        return $current_assignment;
	                    }
	                    $idx = $assign_indexes_local[ $pos ];
	                    foreach (( $candidate_sets_local[ $idx ] ?? array() ) as $candidate) {
	                        if (!$assignment_is_available($candidate, $idx, $current_assignment)) {
	                            continue;
	                        }
	                        $next_assignment = $current_assignment;
	                        $next_assignment[ $idx ] = $candidate;
	                        $result = $try_assign_local($pos + 1, $next_assignment);
	                        if ($result !== false) {
	                            return $result;
	                        }
	                    }
	                    return false;
	                };
	                $assignment_result_local = $try_assign_local(0, array());
	                if ($assignment_result_local === false) {
	                    wp_send_json_error(array('message' => __('Sorry, that time slot is no longer available. Please choose another time.', 'yatoon-booking-system')));
	                }
	                $assigned_local = $assignment_result_local;

                // ===== Phase 1: Calculate timing + validate ALL slots before saving ===
                // Track time used per guest_label (guests run in parallel, services within
                // a guest run sequentially on their assigned staff).
                $guest_time_used_local    = array(); // guest_label => minutes offset from start
                $cumulative_min_local     = 0;
                $growth_reserved_packages = array();
                $prepared_bookings        = array();

                foreach ($multi_services_local as $idx => $svc_data) {
                    $svc_id   = intval($svc_data['service_id'] ?? 0);
                    $svc_opts = array_map('intval', (array) ( $svc_data['option_ids'] ?? array() ));

                    $svc_row = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_services WHERE id = %d", $svc_id));
                    if (!$svc_row) { continue;
                    }

                    $stf_row = $assigned_local[ $idx ] ?? null;
                    if (!$stf_row) {
                        $fallback = $get_eligible_local($svc_id);
                        $stf_row  = !empty($fallback) ? $fallback[0] : null;
                    }
                    if (!$stf_row) { continue;
                    }

                    // Duration from options
                    $svc_dur   = intval($svc_row->duration_minutes);
                    $price_staff_id = ! empty( $svc_data['staff_id'] ) ? $stf_row->id : 0;
                    $svc_price = YATOON_Business_Hours::get_staff_service_price( $svc_id, $price_staff_id, $svc_row->price, $booking_location_id );
                    if (!empty($svc_opts)) {
                        $ids_pl = implode(',', array_map('intval', $svc_opts));
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                        $all_opts = yatoon_db_get_results("SELECT * FROM $table_options_local WHERE id IN ($ids_pl) ORDER BY sort_order ASC, id ASC");
                        $option_totals = yatoon_option_totals( $svc_price, $svc_dur, $all_opts );
                        $svc_price = $option_totals['price'];
                        $svc_dur = $option_totals['duration'];
                    }
                    $svc_dur = YATOON_Business_Hours::get_staff_service_duration( $svc_id, $stf_row->id, $svc_dur, $svc_opts );

                    // Timing: services within the same guest run sequentially;
                    // services for different guests run in parallel from the same start time.
                    $guest_label  = isset($svc_data['guest_label']) && $svc_data['guest_label'] !== '' ? $svc_data['guest_label'] : 'Me';
                    $guest_offset = $guest_time_used_local[ $guest_label ] ?? 0;
                    $svc_start    = clone $start_time_obj;
                    if ($guest_offset > 0) { $svc_start->modify("+{$guest_offset} minutes");
                    }
                    $svc_end = clone $svc_start;
                    $svc_end->modify("+{$svc_dur} minutes");

                    if ( class_exists( 'YATOON_Dynamic_Pricing' ) ) {
                        $quote = YATOON_Dynamic_Pricing::quote( $svc_price, array( 'service_id' => $svc_id, 'staff_id' => $stf_row->id, 'location_id' => $booking_location_id, 'start_at' => $svc_start->format( 'Y-m-d H:i:s' ) ) );
                        $svc_price = (float) $quote['total'];
                    }

                    if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::allows( $stf_row->id, $svc_id, $booking_location_id, $svc_start, $svc_end ) ) {
                        /* translators: %s: service name. */
                        wp_send_json_error( array( 'message' => sprintf( __( '%s is not offered by the selected staff member at this location and time.', 'yatoon-booking-system' ), $svc_row->name ) ) );
                    }
                    if ( class_exists( 'YATOON_Microsoft_Graph' ) && YATOON_Microsoft_Graph::is_busy( $svc_start, $svc_end, $stf_row->id ) ) {
                        wp_send_json_error( array( 'message' => __( 'That time is busy in Outlook Calendar. Please choose another time.', 'yatoon-booking-system' ) ) );
                    }

                    // Validate slot: check business hours + existing DB bookings,
                    // but also check in-memory prepared_bookings (same staff, overlapping time)
                    // so that within-group bookings don't block each other.
                    $date_for_slot = $svc_start->format('Y-m-d');
                    $day_hours     = YATOON_Business_Hours::get_day_hours($date_for_slot);
                    if (!$day_hours) {
                        wp_send_json_error(array('message' => sprintf(
                            /* translators: %s: Service name. */
                            __('Sorry, %s is not available on that date. Please choose another time.', 'yatoon-booking-system'),
                            $svc_row->name
                        ),));
                    }
                    if ( ! YATOON_Business_Hours::window_fits_day_hours( $day_hours, $svc_start, $svc_end ) ) {
                        wp_send_json_error(array('message' => sprintf(
                            /* translators: %s: Service name. */
                            __('Sorry, %s is outside the available business hours. Please choose another time.', 'yatoon-booking-system'),
                            $svc_row->name
                        ),));
                    }
                    // Check existing DB conflicts for this staff
                    $db_booked  = YATOON_Business_Hours::get_booked_slots_public($date_for_slot, intval($stf_row->id));
                    $db_conflict = false;
                    foreach ($db_booked as $b) {
                        $bs = new DateTime($b->start_time, $tz_obj_local);
                        $be = new DateTime($b->end_time,   $tz_obj_local);
                        if ($svc_start < $be && $svc_end > $bs) { $db_conflict = true;
break; }
                    }
                    // Check in-memory conflicts (other bookings in this same group for the same staff)
                    $mem_conflict = false;
                    foreach ($prepared_bookings as $pb_check) {
                        if (intval($pb_check['stf_row']->id) !== intval($stf_row->id)) { continue;
                        }
                        if ($svc_start < $pb_check['svc_end'] && $svc_end > $pb_check['svc_start']) {
                            $mem_conflict = true;
break;
                        }
                    }
                    if ($db_conflict || $mem_conflict) {
                        wp_send_json_error(array('message' => sprintf(
                            /* translators: %s: Service name. */
                            __('Sorry, the time slot for %s is no longer available. Please choose another time.', 'yatoon-booking-system'),
                            $svc_row->name
                        ),));
                    }

                    $guest_time_used_local[ $guest_label ] = $guest_offset + $svc_dur;
                    $cumulative_min_local = max($cumulative_min_local, $guest_time_used_local[ $guest_label ]);

                    $design_fields = $design_reference_by_service[ $idx ] ?? array(
                        'design_attachment_id' => null,
                        'design_image_url'     => null,
                        'design_upload_token'  => '',
                    );
                    $prepared_bookings[] = compact('svc_row', 'stf_row', 'svc_id', 'svc_opts', 'svc_dur', 'svc_price', 'svc_start', 'svc_end', 'design_fields');
                }

                if (empty($prepared_bookings)) {
                    wp_send_json_error(array('message' => __('Failed to create booking. Please try again.', 'yatoon-booking-system')));
                }

                // -- Phase 2: All slots valid - save all bookings.
                $first_booking_id       = null;
                $all_services_info      = array();
                $group_booking_id_local = $booking_group_id ? $booking_group_id : wp_generate_uuid4();
                $service_order_local    = 0;

                if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
                    $booking_error( __( 'The booking database could not start a safe transaction. Please try again.', 'yatoon-booking-system' ), 'booking_transaction_unavailable', 'retry', array( 'retry_safe' => true ) );
                }

                foreach ($prepared_bookings as $pb) {
                    $svc_row   = $pb['svc_row'];
                    $stf_row   = $pb['stf_row'];
                    $svc_id    = $pb['svc_id'];
                    $svc_opts  = $pb['svc_opts'];
                    $svc_price = $pb['svc_price'];
                    $svc_start = $pb['svc_start'];
                    $svc_end   = $pb['svc_end'];
                    // A checkout tip belongs to the group, not to every service
                    // row. Store it on the primary row only so reports/orders do
                    // not multiply it by the number of booked services.
                    $row_tip_amount = 0 === $service_order_local ? $tip_amount : 0.0;

                    $booking_notes   = $notes;
                    $booking_benefit = array();
                    if (class_exists('YATOON_Growth_Modules')) {
                        $booking_benefit = YATOON_Growth_Modules::apply_customer_benefits_to_total($svc_price, $customer_email, $customer_phone, $growth_reserved_packages);
                        if (!empty($booking_benefit['type'])) {
                            $svc_price     = floatval($booking_benefit['total']);
                            $booking_notes = trim($booking_notes . "\n" . $booking_benefit['note']);
                        }
                    }
                    if ($claimed_coupon && $svc_price > 0) {
                        $is_fixed_coupon = ( $claimed_coupon->discount_type === 'fixed' );
                        if (!$is_fixed_coupon || $service_order_local === 0) {
                            $coupon_discount = YATOON_Growth_Modules::compute_coupon_discount_for($claimed_coupon, $svc_price);
                            if ($coupon_discount > 0) {
                                $svc_price     = max(0, round($svc_price - $coupon_discount, 2));
                                $booking_notes = trim($booking_notes . "\n" . sprintf('Coupon %s applied: -$%s', $coupon_code, number_format($coupon_discount, 2)));
                            }
                        }
                    }

                    $booking_fields_for_row = $consent_booking_fields;
                    if ($service_order_local > 0) {
                        unset($booking_fields_for_row['deposit_paid'], $booking_fields_for_row['deposit_intent_id'], $booking_fields_for_row['deposit_amount']);
                        $booking_fields_for_row['payment_status'] = 'unpaid';
                    }
                    $insert_result = yatoon_db_insert($table_bookings, array_merge(array(
                        'square_booking_id'  => null,
                        'customer_name'      => $customer_name,
                        'customer_email'     => $customer_email,
                        'customer_phone'     => $customer_phone,
                        'service_id'         => $svc_id,
                        'staff_id'           => $stf_row->id,
                        'start_time'         => $svc_start->format('Y-m-d H:i:s'),
                        'end_time'           => $svc_end->format('Y-m-d H:i:s'),
                        'status'             => $initial_status,
                        'notes'              => $booking_notes,
                        'tip_amount'         => $row_tip_amount,
                        'custom_field_values'=> $custom_field_values,
                        'total_price'        => YATOON_Tax::payable_total($svc_price, $svc_id) + $row_tip_amount,
                        'square_synced'      => 0,
                        'payment_status'     => 'unpaid',
                        'group_booking_id'   => $group_booking_id_local,
                        'service_order'      => $service_order_local,
                        'is_any_staff'       => 0,
                        // NOTE: slot_guard is a STORED GENERATED column -- MySQL
                        // derives it from staff_id/start_time/status/square_booking_id
                        // on every write, so it must NOT be assigned here.
                    ), $client_reference_fields, $booking_fields_for_row, $pb['design_fields'], YATOON_Tax::booking_fields($svc_price, $svc_id)));

                    if ($insert_result === false) {
                        $wpdb->query( 'ROLLBACK' );
                        if (class_exists('YATOON_Growth_Modules')) {
                            if ($claimed_coupon) { YATOON_Growth_Modules::release_coupon($coupon_code);
                            }
                        }
                        // A slot_guard collision means another request won the
                        // race for this staff member and start time. Say so,
                        // rather than reporting a generic failure.
                        if (yatoon_last_error_is_duplicate_key()) {
                            wp_send_json_error(array('message' => __('Sorry, that time slot was just taken. Please choose another time.', 'yatoon-booking-system')));
                        }
                        wp_send_json_error(array('message' => __('Failed to create booking. Please try again.', 'yatoon-booking-system')));
                    }

                    $local_booking_id = $wpdb->insert_id;
                    if (class_exists('YATOON_Growth_Modules') && !empty($booking_benefit['type'])) {
                        YATOON_Growth_Modules::record_booking_benefit($booking_benefit, $local_booking_id);
                    }
                    if ($first_booking_id === null) { $first_booking_id = $local_booking_id;
                    }
                    ++$service_order_local;

                    if (!empty($svc_opts)) {
                        foreach ($svc_opts as $opt_id) {
                            if ( false === yatoon_db_insert($table_booking_options, array('booking_id' => $local_booking_id, 'option_id' => $opt_id)) ) {
                                $wpdb->query( 'ROLLBACK' );
                                if ( class_exists( 'YATOON_Growth_Modules' ) && $claimed_coupon ) {
                                    YATOON_Growth_Modules::release_coupon( $coupon_code );
                                }
                                $booking_error( __( 'The booking options could not be saved. Nothing was booked; please try again.', 'yatoon-booking-system' ), 'local_booking_options_failed', 'retry', array( 'retry_safe' => true ) );
                            }
                        }
                    }

                    $all_services_info[] = array(
                        'booking_id' => $local_booking_id,
                        'service'    => $svc_row,
                        'staff'      => $stf_row,
                        'start_time' => $svc_start->format('Y-m-d H:i:s'),
                        'end_time'   => $svc_end->format('Y-m-d H:i:s'),
                        'price'      => $svc_price,
                        'option_ids' => array_values( array_map( 'intval', (array) $svc_opts ) ),
                    );
                }

	                if (empty($all_services_info)) {
	                    $wpdb->query( 'ROLLBACK' );
	                    wp_send_json_error(array('message' => __('Failed to create booking. Please try again.', 'yatoon-booking-system')));
	                }

	                if ($initial_status === 'confirmed') {
	                    yatoon_db_update(
	                        $table_bookings,
	                        array('status' => 'confirmed'),
	                        array('group_booking_id' => $group_booking_id_local),
	                        array('%s'),
	                        array('%s')
	                    );
	                }

                if ( ! $gift_settle( array_column( $all_services_info, 'booking_id' ) ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    if ( $claimed_coupon && class_exists( 'YATOON_Growth_Modules' ) ) { YATOON_Growth_Modules::release_coupon( $coupon_code ); }
                    $booking_error( __( 'Gift card payment failed; no appointments were created. Please retry the same reference.', 'yatoon-booking-system' ), 'gift_card_payment_failed', 'retry', array( 'retry_safe' => true ) );
                }
	                if ( false === $wpdb->query( 'COMMIT' ) ) {
	                    $wpdb->query( 'ROLLBACK' );
	                    $booking_error( __( 'WordPress could not confirm whether the booking was saved. Check Bookings before trying again.', 'yatoon-booking-system' ), 'local_booking_commit_unknown', 'check_booking', array( 'outcome_uncertain' => true ) );
	                }

	                if ($coupon_code && class_exists('YATOON_Growth_Modules')) {
                    YATOON_Growth_Modules::mark_coupon_used($coupon_code);
                }

                $group_total = (float) yatoon_db_get_var($wpdb->prepare(
                    "SELECT COALESCE(SUM(total_price),0) FROM {$table_bookings} WHERE group_booking_id = %s",
                    $group_booking_id_local
                ));
                $multi_gift_card_amount = $gift_card_amount;


                // Manage token for first booking
                $manage_token = Yatoon_Manage_Booking::create_token($first_booking_id);
                $manage_url   = $manage_token ? Yatoon_Manage_Booking::get_manage_url($manage_token) : '';
                $calendar_url = YATOON_Calendar_Links::get_calendar_url($first_booking_id, $manage_token ?? '');

                // Build combined service name for email
                $combined_svc_names = array_map(function ( $si ) {
 return $si['service']->name;
}, $all_services_info);
                $combined_svc_obj   = clone $all_services_info[0]['service'];
                $combined_svc_obj->name = implode(', ', $combined_svc_names);

                $booking_data_multi = array(
                    'customer_name'      => $customer_name,
                    'customer_email'     => $customer_email,
                    'customer_phone'     => $customer_phone,
                    'start_time'         => $all_services_info[0]['start_time'],
                    'end_time'           => end($all_services_info)['end_time'],
                    'total_price'        => $group_total,
                    'gift_card_amount' => $gift_card_amount,
                    'amount_due' => max(0, round($group_total - $gift_card_amount, 2)),
                    'tip_amount'         => $tip_amount,
                    'custom_field_values'=> $custom_field_values,
                    'notes'              => $notes,
                    'services_info'      => $all_services_info,
                    'manage_token'       => $manage_token,
                    'booking_id'         => $first_booking_id,
                    'manage_url'         => $manage_url,
                    'calendar_url'       => $calendar_url,
                ) + $consent_booking_fields;
                $booking_data_multi['duration_minutes'] = yatoon_effective_booking_duration_minutes( $booking_data_multi, $combined_svc_obj );
                $combined_svc_obj->duration_minutes = $booking_data_multi['duration_minutes'];
                $booking_data_multi['design_references'] = array_values($design_reference_by_service);

                if (get_option('yatoon_send_confirmation_email', '1') === '1') {
                    $this->invoke('send_confirmation_email', $booking_data_multi, $combined_svc_obj, $all_services_info[0]['staff']);
                }
                $this->invoke('notify_admin_new_booking', $booking_data_multi, $combined_svc_obj, $all_services_info[0]['staff']);
                YATOON_Twilio::send_customer_confirmation($booking_data_multi, $combined_svc_obj, $all_services_info[0]['staff']);
                YATOON_Twilio::send_admin_alert($booking_data_multi, $combined_svc_obj, $all_services_info[0]['staff']);
                if ( class_exists( 'YATOON_WhatsApp' ) ) {
                    YATOON_WhatsApp::send_customer_confirmation($booking_data_multi, $combined_svc_obj, $all_services_info[0]['staff']);
                    YATOON_WhatsApp::send_admin_alert($booking_data_multi, $combined_svc_obj, $all_services_info[0]['staff']);
                }

                do_action('yatoon_booking_created', $booking_data_multi);

                if ( class_exists( 'YATOON_PWA' ) ) { YATOON_PWA::send_push_to_admins(array(
                    'title'      => 'New Booking',
                    'body'       => $customer_name . ' - ' . $all_services_info[0]['service']->name . ' at ' . yatoon_format_local('g:i A', $all_services_info[0]['start_time']),
                    'url'        => admin_url('admin.php?page=yatoon-booking-system'),
                    'booking_id' => $first_booking_id,
                )); }

                wp_send_json_success(array(
                    'message'      => __('Booking created successfully!', 'yatoon-booking-system'),
                    'booking_id'   => $first_booking_id,
                    'manage_url'   => $manage_url,
                    'service_name' => $combined_svc_obj->name ?? '',
                    'calendar_url' => $calendar_url,
                    'square_synced'=> false,
                    'mode'         => 'local',
                    'woocommerce_checkout_url' => class_exists('YATOON_WooCommerce') ? YATOON_WooCommerce::checkout_url($first_booking_id) : '',
                    'design_attachment_id' => $design_reference_fields['design_attachment_id'] ?? 0,
                    'design_image_url' => $design_reference_fields['design_image_url'] ?? '',
                    'design_upload_token' => $design_reference_fields['design_upload_token'] ?? '',
                ));
            }

	            // ===== SINGLE-SERVICE LOCAL BOOKING ==============================
	            // Validate the final service window using the actual selected option/add-on duration.
	            $local_slot_is_available = function ( $candidate_staff_id ) use ( $wpdb, $table_bookings, $start_time, $end_time, $tz_obj_local, $service_id ) {
	                $candidate_staff_id = intval($candidate_staff_id);
	                if ($candidate_staff_id <= 0) { return false;
                    }

	                $slot_date = $start_time->format('Y-m-d');
	                $day_hours = YATOON_Business_Hours::get_day_hours($slot_date);
	                if (!$day_hours) { return false;
                    }
                    if ( ! YATOON_Business_Hours::window_fits_day_hours( $day_hours, $start_time, $end_time ) ) { return false;
                    }

	                // 4.7.0: buffer-aware, and the notice window is enforced on
	                // the write path rather than only hidden in the picker.
	                if ( YATOON_Business_Hours::violates_booking_cutoff( $start_time, $service_id, $tz_obj_local )
	                    || YATOON_Business_Hours::violates_booking_horizon( $start_time, $tz_obj_local ) ) { return false;
                    }
	                $conflict = YATOON_Business_Hours::staff_has_buffered_conflict(
	                    $candidate_staff_id,
	                    $service_id,
	                    $start_time,
	                    $end_time
	                );
	                if ($conflict) { return false;
                    }
	                if (class_exists('YATOON_Resources') && !YATOON_Resources::is_available($service_id, $start_time, $end_time)) { return false;
                    }

	                // 4.4.3: the staff member's own external calendar (two-way
	                // Google sync). Without this the slot would be hidden in the
	                // picker but still accepted on submit.
	                if (YATOON_Business_Hours::has_external_busy_conflict($candidate_staff_id, $start_time, $end_time)) { return false;
                    }

	                return !YATOON_Business_Hours::has_staff_time_off_conflict($candidate_staff_id, $start_time, $end_time, $tz_obj_local);
	            };

	            if (intval($requested_staff_id) === 0) {
	                $eligible_for_slot = yatoon_db_get_results($wpdb->prepare(
	                    "SELECT s.* FROM $table_staff s
	                     INNER JOIN $table_ss_local ss ON s.id = ss.staff_id
	                     WHERE ss.service_id = %d AND s.is_active = 1 AND s.is_bookable = 1
	                     ORDER BY s.sort_order ASC, s.name ASC",
	                    $service_id
	                ));
                    if (empty($eligible_for_slot)) {
                        $eligible_for_slot = yatoon_db_get_results(
                            "SELECT * FROM $table_staff WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC"
                        );
                    }
                    if (class_exists('YATOON_Salon_Operations')) {
                        $eligible_for_slot = YATOON_Salon_Operations::rank_staff((array) $eligible_for_slot, $service_id, $start_at);
                    }

	                $staff = null;
	                foreach ((array) $eligible_for_slot as $candidate_staff) {
	                    if ($local_slot_is_available(intval($candidate_staff->id))) {
	                        $staff = $candidate_staff;
	                        $staff_id = intval($candidate_staff->id);
	                        break;
	                    }
	                }
	            }

	            $slot_staff_id = !empty($staff->id) ? intval($staff->id) : $staff_id;
	            if (!$local_slot_is_available($slot_staff_id)) {
	                wp_send_json_error(array('message' => __('Sorry, that time slot is no longer available. Please choose another time.', 'yatoon-booking-system')));
	            }

            $booking_notes   = $notes;
            $booking_benefit = array();
            if (class_exists('YATOON_Growth_Modules')) {
                $booking_benefit = YATOON_Growth_Modules::apply_customer_benefits_to_total($total_price, $customer_email, $customer_phone);
                if (!empty($booking_benefit['type'])) {
                    $total_price   = floatval($booking_benefit['total']);
                    $booking_notes = trim($booking_notes . "\n" . $booking_benefit['note']);
                }
            }
            if ($claimed_coupon && $total_price > 0) {
                $coupon_discount = YATOON_Growth_Modules::compute_coupon_discount_for($claimed_coupon, $total_price);
                if ($coupon_discount > 0) {
                    $total_price   = max(0, round($total_price - $coupon_discount, 2));
                    $booking_notes = trim($booking_notes . "\n" . sprintf('Coupon %s applied: -$%s', $coupon_code, number_format($coupon_discount, 2)));
                }
            }

            $booking_payable  = YATOON_Tax::payable_total($total_price, $service_id) + $tip_amount;
            $gift_card_amount = yatoon_gift_card_available_amount($gift_card_code, $booking_payable);
            $result = YATOON_Change_Service_Safety::insert_booking_selection(array_merge(array(
                'square_booking_id'  => null,
                'customer_name'      => $customer_name,
                'customer_email'     => $customer_email,
                'customer_phone'     => $customer_phone,
                'service_id'         => $service_id,
                'staff_id'           => $staff->id,
                'start_time'         => $start_time->format('Y-m-d H:i:s'),
                'end_time'           => $end_time->format('Y-m-d H:i:s'),
                'status'             => $initial_status,
                'notes'              => $booking_notes,
                'tip_amount'         => $tip_amount,
                'custom_field_values'=> $custom_field_values,
                'total_price'        => $booking_payable,
                'square_synced'      => 0,
                'payment_status'     => 'unpaid',
                // Preserve what the customer selected. The runtime assignment
                // above replaces staff_id=0 with the qualified employee who
                // will perform the service, but that must not erase Any Staff.
                'is_any_staff'       => ( (int) $requested_staff_id === 0 ) ? 1 : 0,
                'group_booking_id'   => $booking_group_id ? $booking_group_id : null,
                // NOTE: slot_guard is a STORED GENERATED column -- MySQL derives
                // it from staff_id/start_time/status/square_booking_id on every
                // write, so it must NOT be assigned here.
            ), $client_reference_fields, $consent_booking_fields, YATOON_Tax::booking_fields($total_price, $service_id)), $selected_options, static function ( $id ) use ( $gift_settle ) { return $gift_settle( array( $id ) ); });

            if ($result === false) {
                if (class_exists('YATOON_Growth_Modules')) {
                    if (!empty($booking_benefit['type'])) { YATOON_Growth_Modules::release_customer_benefit($booking_benefit);
                    }
                    if ($claimed_coupon) { YATOON_Growth_Modules::release_coupon($coupon_code);
                    }
                }
                // A slot_guard collision means another request won the race for
                // this staff member and start time. Say so, rather than
                // reporting a generic failure.
                if (yatoon_last_error_is_duplicate_key()) {
                    wp_send_json_error(array('message' => __('Sorry, that time slot was just taken. Please choose another time.', 'yatoon-booking-system')));
                }
                if ($gift_card_code !== '') {
                    $booking_error(
                        __('Gift card payment failed; no appointment was created. Please retry the same booking reference.', 'yatoon-booking-system'),
                        'gift_card_payment_failed',
                        'retry',
                        array('retry_safe' => true)
                    );
                }
                wp_send_json_error(array('message' => __('Failed to create booking. Please try again.', 'yatoon-booking-system')));
            }

            $booking_id = $result;
            if ($gift_card_amount > 0) {
                $booking_notes = trim($booking_notes . "\n" . sprintf('Gift card %s applied: -%s', $gift_card_code, YATOON_Tax::format_money($gift_card_amount)));
                yatoon_db_update($table_bookings, array('notes' => $booking_notes), array('id' => $booking_id));
            }
            if (class_exists('YATOON_Growth_Modules') && !empty($booking_benefit['type'])) {
                YATOON_Growth_Modules::record_booking_benefit($booking_benefit, $booking_id);
            }

            $manage_token = Yatoon_Manage_Booking::create_token($booking_id);
            $booking_data = array_merge(array(
                'customer_name'  => $customer_name,
                'customer_email' => $customer_email,
                'customer_phone' => $customer_phone,
                'start_time'     => $start_time->format('Y-m-d H:i:s'),
                'end_time'       => $end_time->format('Y-m-d H:i:s'),
                'total_price'    => $booking_payable,
                'gift_card_amount' => $gift_card_amount,
                'amount_due' => max(0, round($booking_payable - $gift_card_amount, 2)),
                'notes'          => $booking_notes,
                'manage_token'   => $manage_token,
                'booking_id'     => $booking_id,
                'manage_url'     => $manage_token ? Yatoon_Manage_Booking::get_manage_url($manage_token) : '',
                'calendar_url'   => YATOON_Calendar_Links::get_calendar_url($booking_id, $manage_token ?? ''),
            ), $consent_booking_fields);

            if ($coupon_code && class_exists('YATOON_Growth_Modules')) {
                YATOON_Growth_Modules::mark_coupon_used($coupon_code);
            }

            if (get_option('yatoon_send_confirmation_email', '1') === '1') {
                $this->invoke('send_confirmation_email', $booking_data, $service, $staff);
            }

            $this->invoke('notify_admin_new_booking', $booking_data, $service, $staff);
            YATOON_Twilio::send_customer_confirmation($booking_data, $service, $staff);
            YATOON_Twilio::send_admin_alert($booking_data, $service, $staff);
            if ( class_exists( 'YATOON_WhatsApp' ) ) {
                YATOON_WhatsApp::send_customer_confirmation($booking_data, $service, $staff);
                YATOON_WhatsApp::send_admin_alert($booking_data, $service, $staff);
            }

            if (YATOON_Google_Calendar::is_enabled()) {
                $google_event_id = YATOON_Google_Calendar::add_event($booking_data, $service, $staff);
                if ($google_event_id) {
                    yatoon_db_update($table_bookings, array('google_event_id' => $google_event_id), array('id' => $booking_id));
                }
            }

            do_action('yatoon_booking_created', array_merge($booking_data, array('booking_id' => $booking_id)));

            if ( class_exists( 'YATOON_PWA' ) ) { YATOON_PWA::send_push_to_admins(array(
                'title'      => 'New Booking',
                'body'       => $customer_name . ' - ' . $service->name . ' at ' . yatoon_format_local('g:i A', $booking_data['start_time']),
                'url'        => admin_url('admin.php?page=yatoon-booking-system'),
                'booking_id' => $booking_id,
            )); }

            wp_send_json_success(array(
                'message'      => __('Booking created successfully!', 'yatoon-booking-system'),
                'booking_id'   => $booking_id,
                'manage_url'   => $booking_data['manage_url'],
                'calendar_url' => $booking_data['calendar_url'],
                'service_name' => $service->name ?? '',
                'square_synced'=> false,
                'mode'         => 'local',
                'woocommerce_checkout_url' => class_exists('YATOON_WooCommerce') ? YATOON_WooCommerce::checkout_url($booking_id) : '',
                'design_attachment_id' => $design_reference_fields['design_attachment_id'] ?? 0,
                'design_image_url' => $design_reference_fields['design_image_url'] ?? '',
                'design_upload_token' => $design_reference_fields['design_upload_token'] ?? '',
            ));
        }

        // Full Square API booking flow
        if ($platform !== 'square') {
            wp_send_json_error(array('message' => __('Booking could not be completed. Please refresh and try again.', 'yatoon-booking-system')));
        }
        if (!$this->square_api || !is_object($this->square_api)) {
            wp_send_json_error(array('message' => __('Square is not connected. Please switch to Local mode or reconnect Square.', 'yatoon-booking-system')));
        }
        // ------------------------------------------------------------
        // Get variation ID - use MAIN (non-addon) option for Square variation.
        // Add-on options (e.g. Custom Design) are NOT Square variations;
        // they are sent as separate appointment_segments with their own duration.
        $selected_variation_id       = null;
        $selected_variation_version  = null;
        $selected_variation_duration = intval($service->duration_minutes); // main service duration ONLY (no addons)
        $addon_names_for_note        = array(); // collect add-on names for seller_note

        if (!empty($selected_options)) {
            $table_options_sq  = $wpdb->prefix . 'yatoon_service_options';
            $sq_ids_str        = implode(',', array_map('intval', $selected_options));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $sq_all_opts       = yatoon_db_get_results(
                "SELECT * FROM $table_options_sq WHERE id IN ($sq_ids_str) ORDER BY CASE WHEN group_name = 'Add-on' THEN 1 ELSE 0 END, sort_order ASC, id ASC"
            );
            foreach ($sq_all_opts as $sq_opt) {
                $is_addon_sq = ( isset($sq_opt->group_name) && $sq_opt->group_name === 'Add-on' );
                if (!$is_addon_sq && $selected_variation_id === null) {
                    $selected_variation_id      = $sq_opt->square_id;
                    $selected_variation_version = $sq_opt->square_version ?? null;
                    // Use main option's own duration if set
                    if (intval($sq_opt->duration_minutes) > 0) {
                        $selected_variation_duration = intval($sq_opt->duration_minutes);
                    }
                } elseif ($is_addon_sq) {
                    $addon_names_for_note[] = $sq_opt->name;
                }
            }
        }
        if (!$selected_variation_id) {
            $selected_variation_id      = $service->square_id;
            $selected_variation_version = isset($service->square_version) ? $service->square_version : null;
        }

        // Square customer
        $customer_id     = null;
        $customer_search = $customer_email ? $this->square_api->search_customers($customer_email) : null;
        if (!is_wp_error($customer_search) && isset($customer_search['customers'][0])) {
            $customer_id = $customer_search['customers'][0]['id'];
        } else {
            $phone_search = $customer_phone ? $this->square_api->search_customers(null, $customer_phone) : null;
            if (!is_wp_error($phone_search) && isset($phone_search['customers'][0])) {
                $customer_id = $phone_search['customers'][0]['id'];
            }
        }
        if (!$customer_id) {
            $name_parts     = explode(' ', $customer_name, 2);
            $phone_digits   = preg_replace('/[^0-9]/', '', $customer_phone);
            $formatted_phone = strlen($phone_digits) === 10 ? '+1' . $phone_digits : '+' . $phone_digits;
            $customer_resp  = $this->square_api->create_customer(array(
                'given_name'  => $name_parts[0],
                'family_name' => $name_parts[1] ?? '',
                'email'       => $customer_email,
                'phone'       => $formatted_phone,
            ));
            if (!is_wp_error($customer_resp) && isset($customer_resp['customer']['id'])) {
                $customer_id = $customer_resp['customer']['id'];
            }
        }

        if (!$customer_id) {
            wp_send_json_error(array('message' => __('Failed to create customer in Square', 'yatoon-booking-system')));
        }

        // Get version (if missing)
        if (empty($selected_variation_version)) {
            $cat = $this->square_api->get_catalog_object($selected_variation_id);
            if (!is_wp_error($cat) && isset($cat['object']['version'])) {
                $selected_variation_version = $cat['object']['version'];
            }
        }

        $timezone        = yatoon_timezone_string();
        $start_time_obj  = new DateTime($start_at);
        $start_time_obj->setTimezone(new DateTimeZone($timezone));
        $formatted_start = $start_time_obj->format('c');

        // -- Square multi-service booking: create one booking per service ----------
        // NOTE: Square Bookings API does NOT support start_at_minutes_offset.
        // The correct approach is to create a separate booking for each service,
        // each with its own correctly-computed start_at time.
        // --------------------------------------------------------------------------

        $services_json  = isset($_POST['services_json']) ? wp_unslash( $_POST['services_json'] ) : '';
        $multi_services = $services_json ? json_decode( $services_json, true ) : null;

        if ($multi_services && is_array($multi_services) && count($multi_services) > 1) {
            // -- Build eligible-staff helper --------------------------------------
            $table_options_tb = $wpdb->prefix . 'yatoon_service_options';
            $table_ss         = $wpdb->prefix . 'yatoon_staff_services';

            $get_eligible_for_service = function ( $svc_id ) use ( $wpdb, $table_staff, $table_ss, $booking_location_id, $start_at ) {
                $assigned = yatoon_db_get_results($wpdb->prepare(
                    "SELECT s.* FROM $table_staff s
                     INNER JOIN $table_ss ss ON s.id = ss.staff_id
                     WHERE ss.service_id = %d AND s.is_active = 1 AND s.is_bookable = 1
                     ORDER BY s.sort_order ASC, s.name ASC",
                    $svc_id
                ));
                $had_service_assignments = ! empty( $assigned );
                if ( class_exists( 'YATOON_Staff_Locations' ) ) {
                    $assigned = YATOON_Staff_Locations::filter_staff( (array) $assigned, $svc_id, $booking_location_id );
                }
                if ( $had_service_assignments ) {
                    return class_exists( 'YATOON_Salon_Operations' ) ? YATOON_Salon_Operations::rank_staff( (array) $assigned, $svc_id, $start_at ) : $assigned;
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                $fallback_staff = yatoon_db_get_results(
                    "SELECT * FROM $table_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order ASC, name ASC"
                );
                $fallback_staff = class_exists( 'YATOON_Staff_Locations' ) ? YATOON_Staff_Locations::filter_staff( (array) $fallback_staff, $svc_id, $booking_location_id ) : $fallback_staff;
                return class_exists( 'YATOON_Salon_Operations' ) ? YATOON_Salon_Operations::rank_staff( (array) $fallback_staff, $svc_id, $start_at ) : $fallback_staff;
            };

            // -- Assign staff to each service -------------------------------------
            $assigned_staff_ids = array();
            $used_staff_sq_ids  = array();
            $is_any_staff_idx   = array(); // tracks which indices are "any staff" (staff_id = 0)

            // Pass 1: named staff
            $staff_map_json_initial = isset($_POST['staff_map_json']) ? wp_unslash($_POST['staff_map_json']) : '';
            $staff_map_initial = $staff_map_json_initial ? json_decode($staff_map_json_initial, true) : null;
            foreach ($multi_services as $idx => $svc_data) {
                $svc_stf = intval($svc_data['staff_id'] ?? 0);
                if ($svc_stf > 0) {
                    $stf_row = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_staff WHERE id = %d", $svc_stf));
                    if ($stf_row) {
                        $assigned_staff_ids[ $idx ] = $stf_row;
                        $used_staff_sq_ids[]      = $stf_row->square_id;
                    }
                } elseif (is_array($staff_map_initial) && !empty($staff_map_initial[ $idx ])) {
                    $mapped_square_staff_id = sanitize_text_field($staff_map_initial[ $idx ]);
                    $stf_row = yatoon_db_get_row($wpdb->prepare(
                        "SELECT * FROM $table_staff WHERE square_id = %s AND is_active = 1 AND is_bookable = 1 LIMIT 1",
                        $mapped_square_staff_id
                    ));
                    if ($stf_row) {
                        $assigned_staff_ids[ $idx ] = $stf_row;
                        $is_any_staff_idx[ $idx ]   = true;
                        $used_staff_sq_ids[]      = $stf_row->square_id;
                    }
                }
            }
            // Pass 2: "Any staff" - assign staff using Square real-time availability API.
            //
            // Strategy: for each any-staff position, query Square's search_availability
            // with the EXACT time window for that service (accounting for sequential offsets).
            // Square has real-time data - no DB end_time stale issue.
            //
            // Window trick: Square requires >=61min window, so we query
            // [svc_start - 1min, svc_start + 61min] and check if svc_start appears.
            {
                $staff_map_json    = isset($_POST['staff_map_json']) ? $_POST['staff_map_json'] : '';
                $staff_map_from_sq = $staff_map_json ? json_decode($staff_map_json, true) : null;
                $timezone_p2       = yatoon_timezone_string();
                $tz_obj_p2         = new DateTimeZone($timezone_p2);

                // Pre-compute cumulative offsets per person. In Square group bookings,
                // different guests must start together; only one person's own
                // services are sequential.
                $pos_durations_p2  = array();
                $guest_offsets_p2   = array();
                foreach ($multi_services as $idx => $svc_data) {
                    $p_guest_label = isset($svc_data['guest_label']) && $svc_data['guest_label'] !== ''
                        ? sanitize_text_field($svc_data['guest_label'])
                        : 'Me';
                    $p_svc_id = intval($svc_data['service_id'] ?? 0);
                    $p_opts   = array_map('intval', (array) ( $svc_data['option_ids'] ?? array() ));
                    $p_dur    = 0;
                    $p_main_dur = 0;
                    $p_addon_dur = 0;
                    if (!empty($p_opts)) {
                        $p_ids = implode(',', array_map('intval', $p_opts));
                        $p_rows = yatoon_db_get_results(
                            "SELECT duration_minutes, group_name FROM {$table_options_tb} WHERE id IN ($p_ids)"
                        );
                        foreach ($p_rows as $p_row) {
                            if ((string) $p_row->group_name === 'Add-on') {
                                $p_addon_dur += max(0, intval($p_row->duration_minutes));
                            } elseif ($p_main_dur === 0 && intval($p_row->duration_minutes) > 0) {
                                $p_main_dur = intval($p_row->duration_minutes);
                            }
                        }
                        $p_dur = $p_main_dur + $p_addon_dur;
                    }
                    if (!$p_dur && $p_svc_id) {
                        $d = yatoon_db_get_var($wpdb->prepare(
                            "SELECT duration_minutes FROM $table_services WHERE id = %d", $p_svc_id
                        ));
                        if ($d) { $p_dur = intval($d);
                        }
                    }
                    $p_requested_staff = intval( $svc_data['staff_id'] ?? 0 );
                    $p_dur = YATOON_Business_Hours::get_staff_service_duration( $p_svc_id, $p_requested_staff, $p_dur ?: 60, $p_opts );
                    if (!isset($guest_offsets_p2[ $p_guest_label ])) {
                        $guest_offsets_p2[ $p_guest_label ] = 0;
                    }
                    $pos_durations_p2[ $idx ] = array(
                        'duration'    => $p_dur ?: 60,
                        'offset'      => $guest_offsets_p2[ $p_guest_label ],
                        'guest_label' => $p_guest_label,
                    );
                    $guest_offsets_p2[ $p_guest_label ] += ( $p_dur ?: 60 );
                }

                foreach ($multi_services as $idx => $svc_data) {
                    if (isset($assigned_staff_ids[ $idx ])) { continue; // already named
                    }

                    $svc_id   = intval($svc_data['service_id'] ?? 0);
                    $svc_opts = array_map('intval', (array) ( $svc_data['option_ids'] ?? array() ));
                    $offset   = $pos_durations_p2[ $idx ]['offset'] ?? 0;
                    $dur      = $pos_durations_p2[ $idx ]['duration'] ?? 60;

                    // Compute exact start time for this service
                    $svc_start = clone $start_time_obj;
                    if ($offset > 0) { $svc_start->modify("+{$offset} minutes");
                    }

                    // Square requires >=61min window.
                    // Start window exactly at svc_start so Square checks if staff can BEGIN
                    // a service of $dur minutes at this time (respects their next appointment).
                    // End = svc_start + dur + 61min (satisfies Square minimum window).
                    $sq_win_s = clone $svc_start;
                    $sq_win_e = clone $svc_start;
                    $sq_win_e->modify('+' . ( $dur + 61 ) . ' minutes');
                    $sq_win_s->setTimezone(new DateTimeZone('UTC'));
                    $sq_win_e->setTimezone(new DateTimeZone('UTC'));
                    $sq_s_iso = $sq_win_s->format('Y-m-d\TH:i:s\Z');
                    $sq_e_iso = $sq_win_e->format('Y-m-d\TH:i:s\Z');

                    // Resolve variation ID for this service
                    $var_id = null;
                    if (!empty($svc_opts)) {
                        $v = yatoon_db_get_var($wpdb->prepare(
                            "SELECT square_id FROM {$table_options_tb} WHERE id = %d AND square_id != '' LIMIT 1",
                            $svc_opts[0]
                        ));
                        if ($v) { $var_id = $v;
                        }
                    }
                    if (!$var_id && $svc_id) {
                        $v = yatoon_db_get_var($wpdb->prepare(
                            "SELECT square_id FROM {$table_options_tb} WHERE service_id = %d AND square_id != '' LIMIT 1",
                            $svc_id
                        ));
                        if ($v) { $var_id = $v;
                        }
                    }

                    $target_time_key = $svc_start->setTimezone($tz_obj_p2)->format('H:i');
                    $chosen = null;

                    // Get eligible staff for this service
                    $eligible = $get_eligible_for_service($svc_id);

                    // Build candidate list: prefer unused staff first, then already-used
                    $not_used     = array();
                    $already_used = array();
                    // Also exclude staff already assigned in THIS booking at overlapping times
                    foreach ($eligible as $cand) {
                        $skip = false;
                        foreach ($assigned_staff_ids as $prev_idx => $prev_stf) {
                            if (!$prev_stf || $prev_stf->id != $cand->id) { continue;
                            }
                            // Check if time windows overlap
                            $prev_off = $pos_durations_p2[ $prev_idx ]['offset'] ?? 0;
                            $prev_dur = $pos_durations_p2[ $prev_idx ]['duration'] ?? 60;
                            $prev_end_off = $prev_off + $prev_dur;
                            $cur_end_off  = $offset + $dur;
                            if ($prev_off < $cur_end_off && $prev_end_off > $offset) {
                                $skip = true;
break; // overlapping window - can't use same staff
                            }
                        }
                        if ($skip) { continue;
                        }
                        if (in_array($cand->square_id, $used_staff_sq_ids, true)) {
                            $already_used[] = $cand;
                        } else {
                            $not_used[] = $cand;
                        }
                    }

                    // Step 1: Query Square without specifying a team member.
                    // Square returns ALL truly available staff for this time, respecting
                    // working hours AND personal events (Busy / All-Day blocks).
                    // This gives us a whitelist - only staff on this list can be assigned.
                    $svc_start_ts = $svc_start->getTimestamp();
                    $p2_any_resp  = $var_id ? $this->square_api->search_availability($var_id, $sq_s_iso, $sq_e_iso) : null;
                    $p2_available_ids = array();
                    if ($p2_any_resp && !is_wp_error($p2_any_resp) && !empty($p2_any_resp['availabilities'])) {
                        foreach ($p2_any_resp['availabilities'] as $p2_av) {
                            if (empty($p2_av['start_at'])) { continue;
                            }
                            if ( yatoon_square_availability_matches_requested_start( $p2_av['start_at'], $svc_start_ts ) ) {
                                foreach ($p2_av['appointment_segments'] ?? array() as $p2_seg) {
                                    $tid = $p2_seg['team_member_id'] ?? '';
                                    if ($tid) { $p2_available_ids[ $tid ] = true;
                                    }
                                }
                            }
                        }
                    }
                    // Log raw availabilities to see actual Square response structure
                    if (!empty($p2_any_resp['availabilities'])) {
                        foreach (array_slice($p2_any_resp['availabilities'], 0, 3) as $dbg_av) {
                            yatoon_safe_log('SBS Pass2 RAW av: start=' . ( $dbg_av['start_at'] ?? '?' ) . ' segments=' . json_encode($dbg_av['appointment_segments'] ?? 'MISSING'));
                        }
                    }
                    yatoon_safe_log("SBS Pass2: idx=$idx Square available IDs at {$target_time_key}: " . implode(', ', array_keys($p2_available_ids)));

                    // Step 2: Prefer a qualified staff member who is not already used
                    // in this booking, then reuse staff only for non-overlapping work.
                    // whether they are available - AND confirm they appear in the whitelist above.
                    // The whitelist check filters out All-Day Blocked staff that Square's
                    // per-staff query may incorrectly return as available.
                    foreach (array_merge($not_used, $already_used) as $candidate) {
                        if (empty($candidate->square_id) || !$var_id) { continue;
                        }

                        // Must be in the whitelist (Square any-staff query)
                        if (!empty($p2_available_ids) && !isset($p2_available_ids[ $candidate->square_id ])) {
                            yatoon_safe_log("SBS Pass2: idx=$idx {$candidate->name} - blocked (not in Square available list)");
                            continue;
                        }

                        // Ask Square directly for this staff member
                        $resp = $this->square_api->search_availability($var_id, $sq_s_iso, $sq_e_iso, $candidate->square_id);
                        if (is_wp_error($resp) || empty($resp['availabilities'])) {
                            yatoon_safe_log("SBS Pass2: idx=$idx {$candidate->name} - Square says not available");
                            continue;
                        }
                        foreach ($resp['availabilities'] as $av) {
                            if (empty($av['start_at'])) { continue;
                            }
                            if ( yatoon_square_availability_matches_requested_start( $av['start_at'], $svc_start_ts ) ) {
                                $chosen = $candidate;
                                yatoon_safe_log("SBS Pass2: idx=$idx -> {$chosen->name} (Square confirmed at {$target_time_key})");
                                break 2;
                            }
                        }
                        yatoon_safe_log("SBS Pass2: idx=$idx {$candidate->name} - no exact slot at {$target_time_key}");
                    }

                    if (!$chosen) {
                        wp_send_json_error(array(
                            'message'  => __('No staff available for one of the services. Please choose a different time.', 'yatoon-booking-system'),
                            'no_staff' => true,
                        ));
                        return;
                    }

                    $assigned_staff_ids[ $idx ] = $chosen;
                    $is_any_staff_idx[ $idx ]   = true;
                    if (!in_array($chosen->square_id, $used_staff_sq_ids, true)) {
                        $used_staff_sq_ids[] = $chosen->square_id;
                    }
                }
            }

            // Phase 1: Collect all segments + local metadata (no API calls yet)
            $segments_to_create = array(); // each entry: [seg, svc_row, stf_row, svc_start, svc_end, svc_price, svc_opts, svc_id, is_any_staff]
            $guest_cumulative_min = array();
            $growth_reserved_packages = array();

            foreach ($multi_services as $idx => $svc_data) {
                $guest_label = isset($svc_data['guest_label']) && $svc_data['guest_label'] !== ''
                    ? sanitize_text_field($svc_data['guest_label'])
                    : 'Me';
                $svc_id   = intval($svc_data['service_id'] ?? 0);
                $svc_opts = array_map('intval', (array) ( $svc_data['option_ids'] ?? array() ));

                $svc_row = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_services WHERE id = %d", $svc_id));
                if (!$svc_row) { continue;
                }

                $stf_row = $assigned_staff_ids[ $idx ] ?? null;
                if (!$stf_row) {
                    $fallback = $get_eligible_for_service($svc_id);
                    $stf_row  = !empty($fallback) ? $fallback[0] : null;
                }
                if (!$stf_row) { continue;
                }

                // Resolve variation ID and duration
                // Separate Main option (has Square variation, single-select) from
                // Add-on options (multi-select, duration added on top of main).
                $var_id      = null;
                $var_dur     = intval($svc_row->duration_minutes);
                $var_ver     = null;
                $addon_extra = 0; // total extra minutes from Add-on options
                $addon_segments = array();

                if (!empty($svc_opts)) {
                    $ids_pl = implode(',', array_map('intval', $svc_opts));
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $all_opts = yatoon_db_get_results(
                        "SELECT * FROM $table_options_tb WHERE id IN ($ids_pl) ORDER BY CASE WHEN group_name = 'Add-on' THEN 1 ELSE 0 END, sort_order ASC, id ASC"
                    );
                    // Main option = group_name IS NULL or '' (single-select)
                    // Add-on option = group_name = 'Add-on'
                    $main_opt = null;
                    foreach ($all_opts as $o) {
                        $is_addon = ( isset($o->group_name) && $o->group_name === 'Add-on' );
                        if (!$is_addon && !$main_opt) {
                            $main_opt = $o; // first non-addon = main
                        }
                        if ($is_addon) {
                            $addon_extra += intval($o->duration_minutes); // add addon duration
                            // Multi-service bookings used to omit add-ons entirely from
                            // Square. Preserve each catalog-backed add-on as its own segment,
                            // just like the single-service booking path does.
                            if (!empty($o->square_id) && intval($o->duration_minutes) > 0) {
                                $addon_ver = !empty($o->square_version) ? intval($o->square_version) : null;
                                if (!$addon_ver) {
                                    $addon_cat = $this->square_api->get_catalog_object($o->square_id);
                                    if (!is_wp_error($addon_cat) && isset($addon_cat['object']['version'])) {
                                        $addon_ver = intval($addon_cat['object']['version']);
                                        yatoon_db_update($table_options_tb, array('square_version' => $addon_ver), array('id' => $o->id));
                                    }
                                }
                                if ($addon_ver) {
                                    $addon_segments[] = array(
                                        'duration_minutes'          => max(1, intval($o->duration_minutes)),
                                        'service_variation_id'      => $o->square_id,
                                        'service_variation_version' => $addon_ver,
                                        'team_member_id'            => $stf_row->square_id,
                                    );
                                } else {
                                    yatoon_safe_log("Yatoon: Add-on {$o->id} ({$o->name}) has no Square catalog version; it cannot be sent as a segment.");
                                }
                            }
                        }
                    }
                    if ($main_opt) {
                        $var_id  = $main_opt->square_id;
                        $var_ver = $main_opt->square_version ?? null;
                        if (intval($main_opt->duration_minutes) > 0) {
                            $var_dur = intval($main_opt->duration_minutes);
                        }
                    }
                }
                // Local/custom add-ons without a Square segment still reserve time.
                $catalog_total = $var_dur + $addon_extra;
                $var_dur = YATOON_Business_Hours::get_staff_service_duration( $svc_id, $stf_row->id, $catalog_total, $svc_opts );
                $staff_duration_delta = $var_dur - $catalog_total;
                $var_dur_sq = $catalog_total - array_sum( array_column( $addon_segments, 'duration_minutes' ) ) + $staff_duration_delta;
                if (!$var_id) {
                    $opt = yatoon_db_get_row($wpdb->prepare(
                        "SELECT square_id, square_version FROM $table_options_tb WHERE service_id=%d AND square_id!='' LIMIT 1", $svc_id
                    ));
                    if ($opt) { $var_id = $opt->square_id;
$var_ver = $opt->square_version ?? null; }
                }
                if (!$var_id && !empty($svc_row->square_id)) {
                    $var_id  = $svc_row->square_id;
                    $var_ver = $svc_row->square_version ?? null;
                }
                if (!$var_id) {
                    yatoon_safe_log("Yatoon: No Square variation ID for service {$svc_id} ({$svc_row->name})");
                    if (!isset($guest_cumulative_min[ $guest_label ])) {
                        $guest_cumulative_min[ $guest_label ] = 0;
                    }
                    $guest_cumulative_min[ $guest_label ] += $var_dur;
                    continue;
                }

                // Get version if missing
                if (empty($var_ver)) {
                    $cat = $this->square_api->get_catalog_object($var_id);
                    if (!is_wp_error($cat) && isset($cat['object']['version'])) {
                        $var_ver = intval($cat['object']['version']);
                    }
                }

                // Calculate this service's start/end time
                if (!isset($guest_cumulative_min[ $guest_label ])) {
                    $guest_cumulative_min[ $guest_label ] = 0;
                }
                $svc_start = clone $start_time_obj;
                if ($guest_cumulative_min[ $guest_label ] > 0) {
                    $svc_start->modify("+{$guest_cumulative_min[$guest_label]} minutes");
                }
                $svc_end = clone $svc_start;
                $svc_end->modify("+{$var_dur} minutes"); // includes addon time

                if ( class_exists( 'YATOON_Staff_Locations' ) && ! YATOON_Staff_Locations::is_assigned( $stf_row->id, $svc_id, $booking_location_id ) ) {
                    /* translators: %s: service name. */
                    wp_send_json_error( array( 'message' => sprintf( __( '%s is not offered by the selected staff member at this location.', 'yatoon-booking-system' ), $svc_row->name ) ) );
                }

                // Build segment - Square uses the variation's own duration (no addon padding)
                $seg = array(
                    'duration_minutes'     => $var_dur_sq,
                    'service_variation_id' => $var_id,
                    'team_member_id'       => $stf_row->square_id,
                );
                if ($var_ver) { $seg['service_variation_version'] = intval($var_ver);
                }
                $square_segments = array_merge(array($seg), $addon_segments);

                // Resolve price: sum main option modifier + all addon modifiers
                $price_staff_id = ! empty( $svc_data['staff_id'] ) ? $stf_row->id : 0;
                $svc_price = YATOON_Business_Hours::get_staff_service_price( $svc_id, $price_staff_id, $svc_row->price, $booking_location_id );
                if (!empty($svc_opts)) {
                    $ids_pl = implode(',', array_map('intval', $svc_opts));
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $price_opts = yatoon_db_get_results(
                        "SELECT id, group_name, price_modifier, duration_minutes FROM $table_options_tb WHERE id IN ($ids_pl) ORDER BY sort_order ASC, id ASC"
                    );
                    $price_totals = yatoon_option_totals( $svc_price, $svc_row->duration_minutes, $price_opts );
                    $svc_price = $price_totals['price'];
                }

                if ( class_exists( 'YATOON_Dynamic_Pricing' ) ) {
                    $quote = YATOON_Dynamic_Pricing::quote( $svc_price, array( 'service_id' => $svc_id, 'staff_id' => $stf_row->id, 'location_id' => $booking_location_id, 'start_at' => $svc_start->format( 'Y-m-d H:i:s' ) ) );
                    $svc_price = (float) $quote['total'];
                }
                if ( class_exists( 'YATOON_Microsoft_Graph' ) && YATOON_Microsoft_Graph::is_busy( $svc_start, $svc_end, $stf_row->id ) ) {
                    wp_send_json_error( array( 'message' => __( 'That time is busy in Outlook Calendar. Please choose another time.', 'yatoon-booking-system' ) ) );
                }

                $booking_notes = $notes;
                $booking_benefit = array();
                if (class_exists('YATOON_Growth_Modules')) {
                    $booking_benefit = YATOON_Growth_Modules::apply_customer_benefits_to_total($svc_price, $customer_email, $customer_phone, $growth_reserved_packages);
                    if (!empty($booking_benefit['type'])) {
                        $svc_price = floatval($booking_benefit['total']);
                        $booking_notes = trim($booking_notes . "\n" . $booking_benefit['note']);
                    }
                }
                if ($claimed_coupon && $svc_price > 0) {
                    $is_fixed_coupon = ( $claimed_coupon->discount_type === 'fixed' );
                    if (!$is_fixed_coupon || intval($idx) === 0) {
                        $coupon_discount = YATOON_Growth_Modules::compute_coupon_discount_for($claimed_coupon, $svc_price);
                        if ($coupon_discount > 0) {
                            $svc_price = max(0, round($svc_price - $coupon_discount, 2));
                            $booking_notes = trim($booking_notes . "\n" . sprintf('Coupon %s applied: -$%s', $coupon_code, number_format($coupon_discount, 2)));
                        }
                    }
                }
                $is_any_staff = isset($is_any_staff_idx[ $idx ]) ? true : false;
                $design_fields = $design_reference_by_service[ $idx ] ?? array(
                    'design_attachment_id' => null,
                    'design_image_url'     => null,
                    'design_upload_token'  => '',
                );
                $segments_to_create[] = compact('seg', 'square_segments', 'svc_row', 'stf_row', 'svc_start', 'svc_end', 'svc_price', 'svc_opts', 'svc_id', 'is_any_staff', 'booking_notes', 'booking_benefit', 'guest_label', 'design_fields');
                $guest_cumulative_min[ $guest_label ] += $var_dur;
            }

            if (empty($segments_to_create)) {
                wp_send_json_error(array('message' => __('Failed to resolve services. Please ensure services are synced with Square.', 'yatoon-booking-system')));
            }

            // -- Advisory overlap check for all assigned staff (Square mode) --
            //
            // Runs AFTER staff assignment (incl. any-staff) and BEFORE the
            // Square API call. This is DIAGNOSTIC ONLY -- it logs, it does not
            // block, because in Square mode Square owns the calendar and is
            // the authority on whether a slot is free.
            //
            // 4.4.3: the previous comment claimed this "prevents two
            // concurrent bookings from landing on the same staff member". It
            // never did. Real enforcement for locally-owned calendars now
            // lives in the local branch, inside the day lock.
            {
                $table_bk_ov = $wpdb->prefix . 'yatoon_bookings';
                foreach ($segments_to_create as $entry_ov) {
                    $ov_staff_id = isset($entry_ov['stf_row']->id) ? intval($entry_ov['stf_row']->id) : 0;
                    if (!$ov_staff_id) { continue;
                    }
                    $ov_start = $entry_ov['svc_start']->format('Y-m-d H:i:s');
                    $ov_end   = $entry_ov['svc_end']->format('Y-m-d H:i:s');
                    $conflict_id = yatoon_db_get_var($wpdb->prepare(
                        "SELECT id FROM $table_bk_ov
                         WHERE staff_id = %d
	                           AND status NOT IN ('cancelled','cancelled_by_customer','CANCELLED_BY_CUSTOMER','CANCELLED_BY_SELLER','DECLINED','no_show')
                           AND start_time < %s
                           AND end_time   > %s
                         LIMIT 1",
                        $ov_staff_id, $ov_end, $ov_start
                    ));
                    if ($conflict_id) {
                        // Square owns this calendar, so our mirror can be
                        // legitimately stale (e.g. cancelled in Square but not
                        // yet synced here). Record it and let the Square API
                        // reject the booking if it actually disagrees.
                        $stf_nm = $entry_ov['stf_row']->name ?? 'A staff member';
                        yatoon_safe_log("Yatoon overlap: DB conflict for staff {$stf_nm} at {$ov_start}-{$ov_end} (booking id={$conflict_id}), proceeding - Square is the final arbiter.");
                    }
                }
            }
            // end overlap check

            // Phase 2: Create one Square booking per person. Square does not support
            // start_at offsets, and Me/Guest appointments must remain separate so
            // they can begin at the same time with different staff.
            $segments_by_guest = array();
            foreach ($segments_to_create as $entry) {
                $entry_guest_label = isset($entry['guest_label']) && $entry['guest_label'] !== '' ? $entry['guest_label'] : 'Me';
                if (!isset($segments_by_guest[ $entry_guest_label ])) {
                    $segments_by_guest[ $entry_guest_label ] = array();
                }
                $segments_by_guest[ $entry_guest_label ][] = $entry;
            }

            $created_square_booking_ids = array();
            $gift_remote_started = false;
            $group_booking_id = $booking_group_id ? $booking_group_id : wp_generate_uuid4();
            foreach ($segments_by_guest as $booking_guest_label => $guest_entries) {
                $all_segs = array();
                foreach ($guest_entries as $guest_entry) {
                    $entry_segments = !empty($guest_entry['square_segments']) ? $guest_entry['square_segments'] : array($guest_entry['seg']);
                    $all_segs = array_merge($all_segs, $entry_segments);
                }
                $sq_payload = array(
                    'location_id'          => $this->square_api->get_location_id(),
                    'customer_id'          => $customer_id,
                    'start_at'             => $guest_entries[0]['svc_start']->format('c'),
                    'appointment_segments' => $all_segs,
                );
                if ($notes) { $sq_payload['customer_note'] = $notes;
                }
                // Build seller note - include guest and "any available" info.
                $any_staff_service_names = array();
                foreach ($guest_entries as $entry) {
                    if (!empty($entry['is_any_staff'])) {
                        $any_staff_service_names[] = $entry['svc_row']->name;
                    }
                }
                $seller_note = 'Online booking by ' . $customer_name;
                if ($booking_guest_label !== 'Me') {
                    $seller_note .= '. Guest: ' . $booking_guest_label;
                }
                if (!empty($any_staff_service_names)) {
                    $seller_note .= '. Booked with any available staff: ' . implode(', ', $any_staff_service_names);
                }
                $sq_payload['seller_note'] = $seller_note;

                // Final live safety lock: the complete appointment must still be
                // available for this exact start before anything is written.
                // Square may return a later opening in the search window; that
                // later opening must never satisfy the customer's chosen time.
                if ( ! $this->invoke('square_segments_available_at',  $all_segs, $sq_payload['start_at'] ) ) {
                    $wpdb->query( 'ROLLBACK' );
                    foreach ( $created_square_booking_ids as $created_square_booking_id ) {
                        $this->square_api->cancel_booking( $created_square_booking_id );
                    }
                    if ( class_exists( 'YATOON_Growth_Modules' ) ) {
                        foreach ( $segments_to_create as $rb_entry ) {
                            if ( ! empty( $rb_entry['booking_benefit']['type'] ) ) {
                                YATOON_Growth_Modules::release_customer_benefit( $rb_entry['booking_benefit'] );
                            }
                        }
                        if ( $claimed_coupon ) {
                            YATOON_Growth_Modules::release_coupon( $coupon_code );
                        }
                    }
                    wp_send_json_error( array( 'message' => __( 'No staff available for one of the services. Please choose a different time.', 'yatoon-booking-system' ) ) );
                }

                $guest_idempotency_key = 'yatoon-booking-' . substr(
                    hash( 'sha256', $client_reference . '|' . $booking_guest_label . '|' . wp_json_encode( $sq_payload ) ),
                    0,
                    48
                );
                if ( ! $gift_remote_started ) {
                    $gift_remote_begin();
                    $gift_remote_started = true;
                    if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
                        $booking_error( __( 'The booking database could not start a safe transaction. Please try again.', 'yatoon-booking-system' ), 'booking_transaction_unavailable' );
                    }
                }
                $sq_resp = $this->square_api->create_booking( $sq_payload, $guest_idempotency_key );
                if (is_wp_error($sq_resp) || !isset($sq_resp['booking']['id'])) {
                    $wpdb->query( 'ROLLBACK' );
                    foreach ($created_square_booking_ids as $created_square_booking_id) {
                        $this->square_api->cancel_booking($created_square_booking_id);
                    }
                    // Roll back EVERY package visit / coupon claim we reserved
                    // earlier in this multi-service loop, otherwise the customer
                    // permanently loses balance for a booking that never existed.
                    if (class_exists('YATOON_Growth_Modules')) {
                        foreach ($segments_to_create as $rb_entry) {
                            if (!empty($rb_entry['booking_benefit']['type'])) {
                                YATOON_Growth_Modules::release_customer_benefit($rb_entry['booking_benefit']);
                            }
                        }
                        if ($claimed_coupon) { YATOON_Growth_Modules::release_coupon($coupon_code);
                        }
                    }
                    if (is_wp_error($sq_resp)) {
                        $booking_error(
                            __('Square did not return a final booking result. Check My Appointments or Square before trying again.', 'yatoon-booking-system'),
                            'square_result_unknown',
                            'check_booking',
                            array('outcome_uncertain' => true)
                        );
                    }
                    $sq_err = isset($sq_resp['errors']) ? implode(' ', array_column($sq_resp['errors'], 'detail')) : '';
                    $booking_error(
                        __('Booking not confirmed by Square. ', 'yatoon-booking-system') . $sq_err,
                        'square_rejected_booking',
                        'edit_appointment'
                    );
                }
            $sq_booking_id    = $sq_resp['booking']['id'];
                $created_square_booking_ids[] = $sq_booking_id;

                // Phase 3: Save each service segment to local DB. Segments for the
                // same person share a Square booking ID; other guests get their own.
                foreach ($guest_entries as $entry) {
                $booking_fields_for_row = $consent_booking_fields;
                if ($service_order_idx > 0) {
                    unset($booking_fields_for_row['deposit_paid'], $booking_fields_for_row['deposit_intent_id'], $booking_fields_for_row['deposit_amount']);
                    $booking_fields_for_row['payment_status'] = 'unpaid';
                }
                $row = array_merge( array(
                    'square_booking_id' => $sq_booking_id,
                    'customer_name'     => $customer_name,
                    'customer_email'    => $customer_email,
                    'customer_phone'    => $customer_phone,
                    'service_id'        => $entry['svc_id'],
                    'staff_id'          => $entry['stf_row']->id,
                    'start_time'        => $entry['svc_start']->format('Y-m-d H:i:s'),
                    'end_time'          => $entry['svc_end']->format('Y-m-d H:i:s'),
                    'status'            => $initial_status,
                    'notes'             => $entry['booking_notes'] ?? $notes,
                    'total_price'       => YATOON_Tax::payable_total( $entry['svc_price'], $entry['svc_id'] ) + ( 0 === $service_order_idx ? $tip_amount : 0 ),
                    'tip_amount'        => 0 === $service_order_idx ? $tip_amount : 0,
                    'square_synced'     => 1,
                    'payment_status'    => 'unpaid',
                    'is_any_staff'      => isset($entry['is_any_staff']) ? 1 : 0,
                    'group_booking_id'  => $group_booking_id,
                    'service_order'     => $service_order_idx,
                ), $client_reference_fields, $booking_fields_for_row, $entry['design_fields'], YATOON_Tax::booking_fields( $entry['svc_price'], $entry['svc_id'] ) );
                $row_inserted = yatoon_db_insert($table_bookings, $row);
                if ( false === $row_inserted ) {
                    $wpdb->query( 'ROLLBACK' );
                    foreach ( $created_square_booking_ids as $created_square_booking_id ) {
                        $this->square_api->cancel_booking( $created_square_booking_id );
                    }
                    if ( class_exists( 'YATOON_Growth_Modules' ) ) {
                        foreach ( $segments_to_create as $rb_entry ) {
                            if ( ! empty( $rb_entry['booking_benefit']['type'] ) ) {
                                YATOON_Growth_Modules::release_customer_benefit( $rb_entry['booking_benefit'] );
                            }
                        }
                        if ( $claimed_coupon ) {
                            YATOON_Growth_Modules::release_coupon( $coupon_code );
                        }
                    }
                    $booking_error(
                        __( 'Square accepted the appointment, but the local booking record could not be saved. Automatic cancellation was requested; check Square before trying again.', 'yatoon-booking-system' ),
                        'local_booking_insert_failed',
                        'check_booking',
                        array( 'outcome_uncertain' => true )
                    );
                }
                $local_id = $wpdb->insert_id;
                if (class_exists('YATOON_Growth_Modules') && !empty($entry['booking_benefit']['type'])) {
                    YATOON_Growth_Modules::record_booking_benefit($entry['booking_benefit'], $local_id);
                }
                if ($first_booking_id === null) { $first_booking_id = $local_id;
                }
                ++$service_order_idx;

                if (!empty($entry['svc_opts'])) {
                    foreach ($entry['svc_opts'] as $opt_id) {
                        if ( false === yatoon_db_insert($table_booking_options, array('booking_id' => $local_id, 'option_id' => $opt_id)) ) {
                            $wpdb->query( 'ROLLBACK' );
                            foreach ( $created_square_booking_ids as $created_square_booking_id ) {
                                $this->square_api->cancel_booking( $created_square_booking_id );
                            }
                            if ( class_exists( 'YATOON_Growth_Modules' ) ) {
                                foreach ( $segments_to_create as $rb_entry ) {
                                    if ( ! empty( $rb_entry['booking_benefit']['type'] ) ) {
                                        YATOON_Growth_Modules::release_customer_benefit( $rb_entry['booking_benefit'] );
                                    }
                                }
                                if ( $claimed_coupon ) {
                                    YATOON_Growth_Modules::release_coupon( $coupon_code );
                                }
                            }
                            $booking_error(
                                __( 'Square accepted the appointment, but its service options could not be saved. Automatic cancellation was requested; check Square before trying again.', 'yatoon-booking-system' ),
                                'local_booking_options_failed',
                                'check_booking',
                                array( 'outcome_uncertain' => true )
                            );
                        }
                    }
                }

                $all_services_info[] = array(
                    'booking_id' => $local_id,
                    'service'    => $entry['svc_row'],
                    'staff'      => $entry['stf_row'],
                    'start_time' => $entry['svc_start']->format('Y-m-d H:i:s'),
                    'end_time'   => $entry['svc_end']->format('Y-m-d H:i:s'),
                    'price'      => (float) $row['total_price'],
                    'option_ids' => array_values( array_map( 'intval', (array) $entry['svc_opts'] ) ),
                );
                }
                // Square can normalize catalog durations. Re-read the returned
                // segment sequence immediately so local rows match Square from
                // the moment the booking is created, not only after cron runs.
                if (!empty($sq_resp['booking'])) {
                    yatoon_reconcile_square_booking_segments($sq_resp['booking']);
                }
            }

            if (empty($all_services_info)) {
                $wpdb->query( 'ROLLBACK' );
                wp_send_json_error(array('message' => __('Failed to create any bookings. Please ensure services are synced with Square.', 'yatoon-booking-system')));
            }

            if ( ! $gift_remote_prepare( array_column( $all_services_info, 'booking_id' ) ) ) {
                $wpdb->query( 'ROLLBACK' );
                $booking_error( __( 'External booking recovery could not be saved. Contact the salon before retrying.', 'yatoon-booking-system' ), 'gift_card_remote_outcome_uncertain' );
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) {
                $wpdb->query( 'ROLLBACK' );
                $booking_error(
                    __( 'Square accepted the appointment, but WordPress could not confirm the local save. Check Square and Bookings before trying again.', 'yatoon-booking-system' ),
                    'local_booking_commit_unknown',
                    'check_booking',
                    array( 'outcome_uncertain' => true )
                );
            }

            $square_group_total = array_sum(array_column($all_services_info, 'price'));
            $gift_remote_finish();
            $square_group_gift = $gift_card_amount;


            // Send confirmation email for multi-service
            $booking_data_multi = array(
                'customer_name'  => $customer_name,
                'customer_email' => $customer_email,
                'customer_phone' => $customer_phone,
                'start_time'     => $all_services_info[0]['start_time'],
                'end_time'       => end($all_services_info)['end_time'],
                'total_price'    => $square_group_total,
                'gift_card_amount' => $gift_card_amount,
                'amount_due' => max(0, round($square_group_total - $gift_card_amount, 2)),
                'notes'          => $notes,
                'services_info'  => $all_services_info,
                'manage_token'   => $first_booking_id ? Yatoon_Manage_Booking::create_token( $first_booking_id ) : '',
                'booking_id'     => $first_booking_id,
            ) + $consent_booking_fields;
            $booking_data_multi['manage_url'] = ! empty( $booking_data_multi['manage_token'] )
                ? Yatoon_Manage_Booking::get_manage_url( $booking_data_multi['manage_token'] )
                : '';
            $booking_data_multi['design_references'] = array_values($design_reference_by_service);
            $booking_data_multi['calendar_url'] = YATOON_Calendar_Links::get_calendar_url( $first_booking_id, $booking_data_multi['manage_token'] ?? '' );
            if ($coupon_code && class_exists('YATOON_Growth_Modules')) {
                YATOON_Growth_Modules::mark_coupon_used($coupon_code);
            }
            // Build combined service name for multi-service email
            $combined_service_names_sq = array_map(function ( $si ) {
 return $si['service']->name;
}, $all_services_info);
            $combined_service_obj_sq = clone $all_services_info[0]['service'];
            $combined_service_obj_sq->name = implode(', ', $combined_service_names_sq);
            $booking_data_multi['duration_minutes'] = yatoon_effective_booking_duration_minutes( $booking_data_multi, $combined_service_obj_sq );
            $combined_service_obj_sq->duration_minutes = $booking_data_multi['duration_minutes'];

            if (get_option('yatoon_send_confirmation_email', '1') === '1') {
                $this->invoke('send_confirmation_email', $booking_data_multi, $combined_service_obj_sq, $all_services_info[0]['staff']);
            }
            $this->invoke('notify_admin_new_booking', $booking_data_multi, $combined_service_obj_sq, $all_services_info[0]['staff']);
            YATOON_Twilio::send_customer_confirmation($booking_data_multi, $combined_service_obj_sq, $all_services_info[0]['staff']);
            YATOON_Twilio::send_admin_alert($booking_data_multi, $combined_service_obj_sq, $all_services_info[0]['staff']);
            if ( class_exists( 'YATOON_WhatsApp' ) ) {
                YATOON_WhatsApp::send_customer_confirmation($booking_data_multi, $combined_service_obj_sq, $all_services_info[0]['staff']);
                YATOON_WhatsApp::send_admin_alert($booking_data_multi, $combined_service_obj_sq, $all_services_info[0]['staff']);
            }

            // Schedule reminder + review request emails
            do_action( 'yatoon_booking_created', array_merge( $booking_data_multi, array( 'booking_id' => $first_booking_id ) ) );

            wp_send_json_success(array(
                'message'       => __('Booking created successfully!', 'yatoon-booking-system'),
                'booking_id'    => $first_booking_id,
                'manage_url'    => $booking_data_multi['manage_url'],
                'calendar_url'  => $booking_data_multi['calendar_url'],
                'service_name'  => $combined_service_obj_sq->name ?? '',
                'square_synced' => true,
                'mode'          => 'square',
                'woocommerce_checkout_url' => class_exists('YATOON_WooCommerce') ? YATOON_WooCommerce::checkout_url($first_booking_id) : '',
                'design_attachment_id' => $design_reference_fields['design_attachment_id'] ?? 0,
                'design_image_url' => $design_reference_fields['design_image_url'] ?? '',
                'design_upload_token' => $design_reference_fields['design_upload_token'] ?? '',
            ));
        }

        // -- Single-service Square booking (original logic) -----------------------
        // Main service segment
        $seg = array(
            'duration_minutes'     => intval($selected_variation_duration),
            'service_variation_id' => $selected_variation_id,
            'team_member_id'       => $staff->square_id,
        );
        if ($selected_variation_version) {
            $seg['service_variation_version'] = intval($selected_variation_version);
        }

        // Build all appointment segments: main + any Add-on options that have a Square variation ID
        $all_single_segs = array($seg);
        if (!empty($selected_options)) {
            $table_options_addon = $wpdb->prefix . 'yatoon_service_options';
            $addon_ids_str = implode(',', array_map('intval', $selected_options));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $addon_opts = yatoon_db_get_results(
                "SELECT * FROM $table_options_addon WHERE id IN ($addon_ids_str) ORDER BY sort_order ASC, id ASC"
            );
            foreach ($addon_opts as $addon_opt) {
                $is_addon_seg = ( isset($addon_opt->group_name) && $addon_opt->group_name === 'Add-on' );
                if ($is_addon_seg && !empty($addon_opt->square_id) && intval($addon_opt->duration_minutes) > 0) {
                    // Get version - required by Square API
                    $addon_ver = !empty($addon_opt->square_version) ? intval($addon_opt->square_version) : null;
                    if (empty($addon_ver)) {
                        $cat = $this->square_api->get_catalog_object($addon_opt->square_id);
                        if (!is_wp_error($cat) && isset($cat['object']['version'])) {
                            $addon_ver = intval($cat['object']['version']);
                            // Cache it back to DB so we don't need to fetch next time
                            yatoon_db_update(
                                $wpdb->prefix . 'yatoon_service_options',
                                array('square_version' => $addon_ver),
                                array('id' => $addon_opt->id)
                            );
                        }
                    }
                    if (empty($addon_ver)) {
                        yatoon_safe_log("Yatoon: Could not get square_version for Add-on option {$addon_opt->id} ({$addon_opt->name}), skipping segment.");
                        continue;
                    }
                    // Add-on has a Square variation - add as a separate segment with same staff
                    $addon_seg = array(
                        'duration_minutes'          => intval($addon_opt->duration_minutes) ?: 15,
                        'service_variation_id'      => $addon_opt->square_id,
                        'service_variation_version' => $addon_ver,
                        'team_member_id'            => $staff->square_id,
                    );
                    $all_single_segs[] = $addon_seg;
                }
            }
        }

        $all_single_segs[0]['duration_minutes'] = max( 1, $total_duration - array_sum( array_column( array_slice( $all_single_segs, 1 ), 'duration_minutes' ) ) );

        $booking_payload = array(
            'location_id'          => $this->square_api->get_location_id(),
            'customer_id'          => $customer_id,
            'start_at'             => $formatted_start,
            'appointment_segments' => $all_single_segs,
        );
        if ($notes) { $booking_payload['customer_note'] = $notes;
        }
        // Add seller_note - flag if staff was auto-assigned (any available)
        $single_seller_note = 'Online booking by ' . $customer_name;
        if (!empty($addon_names_for_note)) {
            $single_seller_note .= '. Add-ons: ' . implode(', ', $addon_names_for_note);
        }
        // staff_id now contains the concrete Square team member selected from
        // the live availability response. Use the original request to retain
        // the customer's Any Staff choice in Square's merchant-facing note.
        if ((int) $requested_staff_id === 0) {
            $single_seller_note .= '. Booked with any available staff: ' . $service->name;
        }
        $booking_payload['seller_note'] = $single_seller_note;

        // Recheck the complete service + add-on duration at the exact requested
        // start immediately before creation. This closes the race where a later
        // Square opening (for example 5:00 PM) was accepted for 4:45 PM.
        if ( ! $this->invoke('square_segments_available_at',  $all_single_segs, $formatted_start ) ) {
            if ( class_exists( 'YATOON_Growth_Modules' ) && $claimed_coupon ) {
                YATOON_Growth_Modules::release_coupon( $coupon_code );
            }
            wp_send_json_error( array( 'message' => __( 'Sorry, the selected staff member is not available at this time. Please choose a different time or staff.', 'yatoon-booking-system' ) ) );
        }

        $booking_idempotency_key = 'yatoon-booking-' . substr(
            hash( 'sha256', $client_reference . '|single|' . wp_json_encode( $booking_payload ) ),
            0,
            48
        );
        $gift_remote_begin();
        $square_response   = $this->square_api->create_booking( $booking_payload, $booking_idempotency_key );
        $square_booking_id = null;

        if (is_wp_error($square_response)) {
            wp_send_json_error(array('message' => __('Failed to create booking in Square: ', 'yatoon-booking-system') . $square_response->get_error_message()));
        }
        if (isset($square_response['booking']['id'])) {
            $square_booking_id = $square_response['booking']['id'];
        } else {
            $sq_err = '';
            if (isset($square_response['errors'])) {
                $sq_err = ' ' . implode(' ', array_column($square_response['errors'], 'detail'));
            }
            wp_send_json_error(array('message' => __('Booking created but no confirmation ID returned', 'yatoon-booking-system') . $sq_err));
        }

        $booking_notes = $notes;
        $booking_benefit = array();
        if (class_exists('YATOON_Growth_Modules')) {
            $booking_benefit = YATOON_Growth_Modules::apply_customer_benefits_to_total($total_price, $customer_email, $customer_phone);
            if (!empty($booking_benefit['type'])) {
                $total_price = floatval($booking_benefit['total']);
                $booking_notes = trim($booking_notes . "\n" . $booking_benefit['note']);
            }
        }
        if ($claimed_coupon && $total_price > 0) {
            $coupon_result = array(
                'valid'    => true,
                'discount' => YATOON_Growth_Modules::compute_coupon_discount_for($claimed_coupon, $total_price),
            );
            if ($coupon_result['discount'] > 0) {
                $total_price = max(0, round($total_price - floatval($coupon_result['discount']), 2));
                $booking_notes = trim($booking_notes . "\n" . sprintf('Coupon %s applied: -$%s', $coupon_code, number_format($coupon_result['discount'], 2)));
            }
        }

        // Save the full payable amount. Gift credit and the booking balance are
        // changed together under row locks only after the booking has an ID.
        $square_booking_payable = YATOON_Tax::payable_total( max(0, round((float) $total_price, 2)), $service_id ) + $tip_amount;
        $gift_card_amount       = yatoon_gift_card_available_amount($gift_card_code, $square_booking_payable);
        $booking_data = array_merge( array(
            'square_booking_id' => $square_booking_id,
            'customer_name'     => $customer_name,
            'customer_email'    => $customer_email,
            'customer_phone'    => $customer_phone,
            'service_id'        => $service_id,
            'staff_id'          => $staff->id,
            'start_time'        => $start_time->format('Y-m-d H:i:s'),
            'end_time'          => $end_time->format('Y-m-d H:i:s'),
            'status'            => $initial_status,
            'notes'             => $booking_notes,
            'total_price'       => $square_booking_payable,
            'tip_amount'        => $tip_amount,
            'square_synced'     => 1,
            'payment_status'    => 'unpaid',
            'is_any_staff'      => ( (int) $requested_staff_id === 0 ) ? 1 : 0,
            'group_booking_id'  => $booking_group_id ? $booking_group_id : null,
        ), $client_reference_fields, $consent_booking_fields, YATOON_Tax::booking_fields( $total_price, $service_id ) );
        $result = YATOON_Change_Service_Safety::insert_booking_selection($booking_data, $selected_options, static function ( $id ) use ( $gift_remote_prepare ) { return $gift_remote_prepare( array( $id ) ); });
        if ($result === false) {
            // Log the real MySQL error so this can actually be diagnosed next
            // time, instead of just "Failed to save booking" with no trace.
            if (function_exists('yatoon_safe_log')) {
                yatoon_safe_log( 'Booking insert failed: ' . $wpdb->last_error . ' | fields: ' . implode( ',', array_keys( $booking_data ) ) );
            }
            // Square booking already created but local insert failed: roll back
            // the local benefit + coupon reservations so the customer balance
            // is not silently consumed. (The Square booking remains and admin
            // will see it on next sync; this is the lesser of two evils.)
            if (class_exists('YATOON_Growth_Modules')) {
                if (!empty($booking_benefit['type'])) { YATOON_Growth_Modules::release_customer_benefit($booking_benefit);
                }
                if ($claimed_coupon) { YATOON_Growth_Modules::release_coupon($coupon_code);
                }
            }
            $booking_error(
                __( 'Square confirmed the appointment, but WordPress could not save it locally. Contact the salon with this reference before starting another booking.', 'yatoon-booking-system' ),
                'local_booking_insert_failed',
                'contact_salon',
                array( 'outcome_uncertain' => true )
            );
        }
        $booking_id = $result;
        $gift_remote_finish();
        if ($gift_card_amount > 0) {
            $booking_data['gift_card_amount'] = $gift_card_amount;
            $booking_data['amount_due'] = max(0, round($square_booking_payable - $gift_card_amount, 2));
            $booking_data['notes'] = trim($booking_notes . "\n" . sprintf('Gift card %s applied: -%s', $gift_card_code, YATOON_Tax::format_money($gift_card_amount)));
            yatoon_db_update($table_bookings, array(
                'notes'       => $booking_data['notes'],
            ), array('id' => $booking_id));
        }
        if (class_exists('YATOON_Growth_Modules') && !empty($booking_benefit['type'])) {
            YATOON_Growth_Modules::record_booking_benefit($booking_benefit, $booking_id);
        }
        if ($coupon_code && class_exists('YATOON_Growth_Modules')) {
            YATOON_Growth_Modules::mark_coupon_used($coupon_code);
        }

        // Generate manage token for customer self-service
        $booking_data['manage_token'] = Yatoon_Manage_Booking::create_token( $booking_id );
        $booking_data['booking_id'] = $booking_id;
        $booking_data['manage_url'] = ! empty( $booking_data['manage_token'] )
            ? Yatoon_Manage_Booking::get_manage_url( $booking_data['manage_token'] )
            : '';
        $booking_data['calendar_url'] = YATOON_Calendar_Links::get_calendar_url( $booking_id, $booking_data['manage_token'] ?? '' );

        if (get_option('yatoon_send_confirmation_email', '1') === '1') {
            $this->invoke('send_confirmation_email', $booking_data, $service, $staff);
        }

        YATOON_Twilio::send_customer_confirmation($booking_data, $service, $staff);
        YATOON_Twilio::send_admin_alert($booking_data, $service, $staff);
        if ( class_exists( 'YATOON_WhatsApp' ) ) {
            YATOON_WhatsApp::send_customer_confirmation($booking_data, $service, $staff);
            YATOON_WhatsApp::send_admin_alert($booking_data, $service, $staff);
        }

        if (YATOON_Google_Calendar::is_enabled()) {
            $google_event_id = YATOON_Google_Calendar::add_event($booking_data, $service, $staff);
            if ($google_event_id) {
                yatoon_db_update($table_bookings, array('google_event_id'=>$google_event_id), array('id'=>$booking_id), array('%s'), array('%d'));
            }
        }

        // Schedule reminder + review request emails
        do_action( 'yatoon_booking_created', array_merge( $booking_data, array( 'booking_id' => $booking_id ) ) );

        wp_send_json_success(array(
            'message'      => __('Booking created successfully!', 'yatoon-booking-system'),
            'booking_id'   => $booking_id,
            'manage_url'   => $booking_data['manage_url'],
            'calendar_url' => $booking_data['calendar_url'],
            'service_name' => $service->name ?? '',
            'square_synced'=> true,
            'mode'         => 'square',
            'woocommerce_checkout_url' => class_exists('YATOON_WooCommerce') ? YATOON_WooCommerce::checkout_url($booking_id) : '',
            'design_attachment_id' => $design_reference_fields['design_attachment_id'] ?? 0,
            'design_image_url' => $design_reference_fields['design_image_url'] ?? '',
            'design_upload_token' => $design_reference_fields['design_upload_token'] ?? '',
        ));
    }
}
