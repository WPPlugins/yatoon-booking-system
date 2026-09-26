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
// Method groups extracted for readability (identical behaviour -- PHP traits
// are compile-time composition, not runtime indirection).
require_once __DIR__ . '/booking/trait-yatoon-booking-local.php';
require_once __DIR__ . '/booking/trait-yatoon-booking-square.php';
require_once __DIR__ . '/booking/trait-yatoon-booking-vagaro.php';

final class YATOON_Booking_Creator {

    // Domain-grouped method sets. See includes/booking/ -- behaviour is identical
    // to having these methods written out here; the split is for readability.
    use YATOON_Booking_Local, YATOON_Booking_Square, YATOON_Booking_Vagaro;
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
            // phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- intentional: the suppressed function is expected to fail/warn on some hosts (disabled ini setting or invalid input) and the failure is handled by the surrounding code, not hidden.
            }
        }

        // Extend execution time: Square API calls (search_availability x staff + create_booking)
        // can take 10-25 seconds total. Default PHP limit (30s) causes silent timeouts.
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- This public booking can make several bounded remote API calls before returning.
        @set_time_limit(120);
            // phpcs:enable WordPress.PHP.NoSilencedErrors.Discouraged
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
        $services_json_input = isset( $_POST['services_json'] ) ? sanitize_textarea_field( wp_unslash( $_POST['services_json'] ) ) : '';
        $booking_location_id = isset( $_POST['yatoon_location_id'] ) ? absint( wp_unslash( $_POST['yatoon_location_id'] ) ) : 0;
        $client_timezone_input = isset( $_POST['client_timezone'] ) ? sanitize_text_field( wp_unslash( $_POST['client_timezone'] ) ) : '';

        // A location is scheduling context, not display-only metadata. Reject
        // a stale/inactive branch instead of silently using the site timezone.
        if ( $booking_location_id && class_exists( 'YATOON_Locations' ) && ! YATOON_Locations::resolve( $booking_location_id ) ) {
            wp_send_json_error( array( 'message' => __( 'The selected location is no longer available. Please choose a location again.', 'yatoon-booking-system' ) ) );
        }
        $booking_timezone = yatoon_timezone( $booking_location_id ?: null );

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
        // phpcs:disable WordPress.WP.Capabilities.Unknown -- custom plugin capability (yatoon_*), always OR'd with current_user_can('manage_options') as a fallback; WPCS only recognizes WordPress core capabilities.
        $yatoon_booking_is_privileged = is_user_logged_in()
            && ( current_user_can( 'yatoon_manage_bookings' ) || current_user_can( 'manage_options' ) );
        // phpcs:enable WordPress.WP.Capabilities.Unknown

        // Customer requests may only select services exposed by the standalone
        // booking catalogue. Validate this before locks, payment checks or any
        // other side effects; staff/admin tools may still use an Add-on source
        // service when handling an appointment manually.
        $table_services = $wpdb->prefix . 'yatoon_services';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $service = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$table_services} WHERE id = %d", $service_id ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( ! $service || ( ! $yatoon_booking_is_privileged && ( empty( $service->is_active ) || ! empty( $service->is_addon_only ) ) ) ) {
            wp_send_json_error( array( 'message' => __( 'Invalid service selection', 'yatoon-booking-system' ) ) );
        }

        if ( ! $yatoon_booking_is_privileged && '' !== $services_json_input ) {
            $submitted_services = json_decode( $services_json_input, true );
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
            $allowed_service_count = 0;
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            foreach ( $submitted_service_ids as $submitted_service_id ) {
                $allowed_service_count += (int) yatoon_db_get_var(
                    $wpdb->prepare(
                        "SELECT COUNT(*) FROM {$table_services} WHERE id = %d AND is_active=1 AND is_addon_only=0",
                        $submitted_service_id
                    )
                );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            }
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
        // Same shape of guard for guest_label, which joined the manifest at
        // revision 15. Writing a column an un-migrated install does not have
        // would fail the INSERT and lose the whole booking.
        $guest_label_column_exists = 15 <= (int) get_option( 'yatoon_schema_manifest_revision', 0 );
        $guest_label_field = function ( $label ) use ( $guest_label_column_exists ) {
            $label = sanitize_text_field( (string) $label );
            if ( '' === $label || 'Me' === $label ) {
                $label = '';
            }
            return $guest_label_column_exists ? array( 'guest_label' => mb_substr( $label, 0, 60 ) ) : array();
        };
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
            $gross = (float) yatoon_db_get_var( "SELECT SUM(total_price) FROM {$wpdb->prefix}yatoon_bookings WHERE id IN ({$list})" );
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
            $gross = (float) yatoon_db_get_var( "SELECT SUM(total_price) FROM {$wpdb->prefix}yatoon_bookings WHERE id IN ({$list})" );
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
        // 4.7.2: the Stripe deposit branch below calls Yatoon_Stripe:: directly, and
        // the Free build ships no Stripe class. Without this class_exists() a site
        // that downgrades from Pro to Free (expired trial, or swapping in the
        // WordPress.org build) keeps yatoon_deposit_enabled + the stored secret in
        // the database, and the next booking submission fatals on a missing class --
        // silently, in the money path.
        $deposit_enabled_opt = !$square_payments_enabled
                               && class_exists( 'Yatoon_Stripe' )
                               && get_option('yatoon_deposit_enabled', '0') === '1'
                               && 'stripe' === $deposit_gateway
                               && !empty(YATOON_Crypto::get_option('yatoon_deposit_stripe_secret', ''));
        // The PayPal branch borrows Yatoon_Stripe::calculate_deposit_cents(), so it
        // needs both classes present, not just Yatoon_PayPal.
        $paypal_enabled_opt = !$square_payments_enabled
                              && 'paypal' === $deposit_gateway
                              && class_exists( 'Yatoon_PayPal' )
                              && class_exists( 'Yatoon_Stripe' )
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
                                && class_exists( 'Yatoon_Stripe' )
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
        if ( '' !== $services_json_input ) {
            $posted_services = json_decode( $services_json_input, true );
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
            foreach ( $booking_service_ids as $booking_service_id ) {
                $service_rule = yatoon_db_get_row(
                    $wpdb->prepare(
                        "SELECT id, require_policy, require_consent FROM {$wpdb->prefix}yatoon_services WHERE id = %d",
                        $booking_service_id
                    )
                );
                if ( ! $service_rule ) {
                    continue;
                }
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

        $phone_required = get_option( 'yatoon_phone_required', '1' ) === '1';
        if (!$service_id || !$start_at || !$customer_name || !$customer_email || ( $phone_required && !$customer_phone )) {
            $required_fields_message = $phone_required
                ? __( 'Please fill in all required fields (including phone number)', 'yatoon-booking-system' )
                : __( 'Please fill in all required fields.', 'yatoon-booking-system' );
            wp_send_json_error(array('message' => $required_fields_message));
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
            'booking_timezone'      => $booking_timezone->getName(),
            'client_timezone'       => ( static function () use ( $client_timezone_input ) {
                $timezone = $client_timezone_input;
                return in_array( $timezone, timezone_identifiers_list(), true ) ? $timezone : null;
            } )(),
            'location_id'           => $booking_location_id ?: null,
        ), $deposit_fields, $design_reference_fields );

        // ------------------------------------------------------------
        // ANTI-ABUSE PROTECTION LAYER
        // ------------------------------------------------------------

        // -- Layer 1: Phone number format validation -----------------------
        $ybs_phone_required = get_option('yatoon_phone_required','1') === '1';
        $ybs_phone_mode     = get_option('yatoon_phone_mode','us_only');
        $phone_error = YATOON_Phone::error( $customer_phone, $ybs_phone_mode, $ybs_phone_required );
        if ( $phone_error ) {
            wp_send_json_error( array( 'message' => $phone_error ) );
        }
        $customer_phone = YATOON_Phone::normalize( $customer_phone, $ybs_phone_mode );
        $customer_phone_normalized = preg_replace( '/\D/', '', $customer_phone );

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

        if (YATOON_Phone::is_blocked( $customer_phone, $blacklist_phones, $ybs_phone_mode )) {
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

            if ($max_future > 0 && '' !== $customer_phone_normalized) {
                // DB stores start_time in UTC - compare against UTC now
                $now_str_chk = gmdate('Y-m-d H:i:s');

                // Auto-sync: mark past appointments as completed so they never block new bookings
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                yatoon_db_query($wpdb->prepare(
                    "UPDATE $tbl_bk_chk
                        SET status = 'completed'
                      WHERE end_time < %s
                        AND status NOT IN ('cancelled','no_show','completed')",
                    $now_str_chk
                ));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

                // Keep country codes in international mode; US legacy rows may
                // contain either ten digits or an explicit +1 prefix.
                $phone_sql_digits = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(customer_phone,'-',''),' ',''),'(',''),')',''),'+',''),'.',''),'\t','')";
                $phone_match_sql = 'us_only' === $ybs_phone_mode
                    ? "RIGHT($phone_sql_digits, 10)"
                    : "CASE WHEN LEFT($phone_sql_digits, 2) = '00' THEN SUBSTRING($phone_sql_digits, 3) ELSE $phone_sql_digits END";
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                $future_count = yatoon_db_get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM $tbl_bk_chk
                      WHERE {$phone_match_sql} = %s
                        AND start_time > %s
                        AND status NOT IN ('cancelled','no_show','completed')",
                    $customer_phone_normalized,
                    $now_str_chk
                ));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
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
        if ( '' !== $services_json_input ) {
            $design_upload_services = json_decode( $services_json_input, true );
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
            foreach ( $design_upload_service_ids as $design_upload_service_id ) {
                $design_upload_allowed = (bool) yatoon_db_get_var(
                    $wpdb->prepare(
                        "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_services WHERE id = %d AND allow_design_upload = 1",
                        $design_upload_service_id
                    )
                );
                if ( $design_upload_allowed ) {
                    break;
                }
            }
        }
        if (!$design_upload_allowed && !empty($design_upload_option_ids)) {
            foreach ( $design_upload_option_ids as $design_upload_option_id ) {
                $design_upload_allowed = (bool) yatoon_db_get_var(
                    $wpdb->prepare(
                        "SELECT COUNT(*)
                         FROM {$wpdb->prefix}yatoon_service_options option_row
                         LEFT JOIN {$wpdb->prefix}yatoon_services linked_service
                            ON linked_service.square_id = option_row.square_id
                         LEFT JOIN {$wpdb->prefix}yatoon_service_options source_option
                            ON source_option.square_id = option_row.square_id
                           AND source_option.id != option_row.id
                         LEFT JOIN {$wpdb->prefix}yatoon_services source_service
                            ON source_service.id = source_option.service_id
                         WHERE option_row.id = %d
                           AND (
                                linked_service.allow_design_upload = 1
                                OR source_service.allow_design_upload = 1
                                OR LOWER(option_row.name) LIKE %s
                                OR LOWER(option_row.name) LIKE %s
                           )",
                        $design_upload_option_id,
                        '%nail art%',
                        '%custom design%'
                    )
                );
                if ( $design_upload_allowed ) {
                    break;
                }
            }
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
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ($platform !== 'square') {
            if ($staff_id > 0) {
                $staff = yatoon_db_get_row($wpdb->prepare(
                    "SELECT * FROM $table_staff WHERE id = %d AND is_active = 1 AND is_bookable = 1",
                    $staff_id
                ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            }

            if (!$staff) {
                $table_ss_local = $wpdb->prefix . 'yatoon_staff_services';
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                $eligible_local = yatoon_db_get_results($wpdb->prepare(
                    "SELECT s.* FROM $table_staff s
                     INNER JOIN $table_ss_local ss ON s.id = ss.staff_id
                     WHERE ss.service_id = %d AND s.is_active = 1 AND s.is_bookable = 1
                     ORDER BY s.sort_order ASC, s.name ASC",
                    $service_id
                ));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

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
            $staff_map_json_req = isset($_POST['staff_map_json']) ? wp_unslash($_POST['staff_map_json']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is decoded and staff IDs are normalized before use.
            $staff_map_req = $staff_map_json_req ? json_decode($staff_map_json_req, true) : null;
            if (is_array($staff_map_req) && !empty($staff_map_req[0])) {
                $mapped_square_staff_id = sanitize_text_field($staff_map_req[0]);
                $table_staff_services_map = $wpdb->prefix . 'yatoon_staff_services';
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                $mapped_staff = yatoon_db_get_row($wpdb->prepare(
                    "SELECT s.* FROM $table_staff s
                     INNER JOIN $table_staff_services_map ss ON s.id = ss.staff_id
                     WHERE s.square_id = %s AND ss.service_id = %d
                       AND s.is_active = 1 AND s.is_bookable = 1 LIMIT 1",
                    $mapped_square_staff_id,
                    $service_id
                ));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if ($mapped_staff) {
                    $staff = $mapped_staff;
                    $staff_id = intval($mapped_staff->id);
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                }
            }
        }
        if ($platform === 'square' && $staff_id > 0) {
            $staff = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table_staff WHERE id = %d", $staff_id));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            // For named staff, verify with Square they are actually available (catches blocked/off days)
            if ($staff) {
                $ns_var_id = null;
                $table_opts_ns = $wpdb->prefix . 'yatoon_service_options';
                if (!empty($selected_options)) {
                    $ids_ns = implode(',', array_map('intval', $selected_options));
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    $ns_var = yatoon_db_get_row("SELECT square_id FROM $table_opts_ns WHERE id IN ($ids_ns) AND square_id != '' ORDER BY CASE WHEN group_name = 'Add-on' THEN 1 ELSE 0 END, sort_order ASC, id ASC LIMIT 1");
                    if ($ns_var) { $ns_var_id = $ns_var->square_id;
                    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                    }
                }
                if (!$ns_var_id) {
                    $ns_var = yatoon_db_get_row($wpdb->prepare(
                        "SELECT square_id FROM $table_opts_ns WHERE service_id=%d AND square_id != '' LIMIT 1",
                        $service_id
                    ));
                    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                    if ($ns_var) { $ns_var_id = $ns_var->square_id;
                    }
                }
                if ($ns_var_id) {
                    $ns_start_dt = new DateTime( $start_at, $booking_timezone );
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
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $eligible_sg = yatoon_db_get_results($wpdb->prepare(
                "SELECT s.* FROM $table_staff s
                 INNER JOIN $table_ss_sg ss ON s.id = ss.staff_id
                 WHERE ss.service_id = %d AND s.is_active=1 AND s.is_bookable=1
                 ORDER BY s.sort_order ASC, s.name ASC",
                $service_id
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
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
                // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
                }
            }
            if (!$sg_var_id) {
                $sg_var = yatoon_db_get_row($wpdb->prepare(
                    "SELECT square_id FROM $table_opts_sg WHERE service_id=%d AND square_id != '' LIMIT 1",
                    $service_id
                ));
                // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                if ($sg_var) { $sg_var_id = $sg_var->square_id;
                }
            }

            // Build query window: [start_at, start_at + dur + 61min] in UTC ISO format
            $sg_svc_dur = YATOON_Business_Hours::get_staff_service_duration( $service_id, 0, intval($service->duration_minutes ?: 60), $selected_options );
            $sg_start_dt = new DateTime( $start_at, $booking_timezone );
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
                if ( is_wp_error( $sg_any_resp ) || ! is_array( $sg_any_resp ) || ! empty( $sg_any_resp['errors'] ) ) {
                    $booking_error(
                        __( 'Square could not confirm staff availability right now. Please try again in a moment.', 'yatoon-booking-system' ),
                        'square_availability_check_failed',
                        'edit_appointment',
                        array( 'no_staff' => true )
                    );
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
                if ( empty( $sq_available_ids ) ) {
                    $booking_error(
                        __( 'No staff available for this service. Please choose another time or staff.', 'yatoon-booking-system' ),
                        'no_qualified_staff',
                        'edit_appointment',
                        array( 'no_staff' => true )
                    );
                }
                yatoon_safe_log('SBS single-svc: Square available team IDs' . ( !empty($sg_addon_var_ids) ? ' (multi-seg)' : '' ) . ': ' . implode(', ', array_keys($sq_available_ids)));

                // Step 2: Ask Square directly for each eligible staff, skip if not in whitelist
                foreach ($eligible_sg as $cand_sg) {
                    if (empty($cand_sg->square_id)) { continue;
                    }

                    // Must be in the whitelist - filters out All-Day Blocked staff
                    if ( ! isset( $sq_available_ids[ $cand_sg->square_id ] ) ) {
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
                $booking_error(
                    __( 'Square could not verify this service because its variation is not synced. Please contact the business.', 'yatoon-booking-system' ),
                    'square_variation_missing',
                    'edit_appointment'
                );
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

        $site_tz = $booking_timezone;
        $start_time = new DateTime($start_at, $site_tz);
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
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_get_defined_vars -- handing this branch the scope it was extracted from, so the moved code needs no edits; the names it consumes are listed at the top of the method.
        $this->create_vagaro_booking( get_defined_vars(), $gift_card_amount );

        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_get_defined_vars -- handing this branch the scope it was extracted from, so the moved code needs no edits; the names it consumes are listed at the top of the method.
        $this->create_local_booking( get_defined_vars(), $gift_card_amount );

        // Full Square API booking flow
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_get_defined_vars -- handing this branch the scope it was extracted from, so the moved code needs no edits; the names it consumes are listed at the top of the method.
        $this->create_square_booking( get_defined_vars(), $gift_card_amount );
    }

}
