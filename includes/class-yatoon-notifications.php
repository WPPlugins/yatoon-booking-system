<?php
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * YATOON_Notifications
 *
 * Handles:
 *  1. Appointment Reminder emails  - sent X hours before appointment
 *  2. Review Request emails        - sent X hours after appointment ends
 *
 * Both features are free, email-based, fully configurable from the admin page.
 */
class YATOON_Notifications {

    const DELIVERY_LOG_OPTION = 'yatoon_notification_delivery_log_v1';
    const DELIVERY_LOG_LIMIT  = 200;
    const DELIVERY_RETRY_TTL  = 3 * DAY_IN_SECONDS;
    const DELIVERY_RETRY_MAX_MESSAGE_BYTES = 65536;
    private static $mail_hooks_registered = false;
    private static $tracked_mail_context  = array();
    private static $tracked_mail_outcomes = array();

    public function __construct() {
        // Register the two custom cron hooks
        add_action( 'yatoon_send_reminder',       array( $this, 'send_reminder_email' ),      10, 1 );
        add_action( 'yatoon_send_review_request', array( $this, 'send_review_request_email' ), 10, 1 );
        add_action( 'yatoon_send_no_show_followup', array( $this, 'send_no_show_followup_email' ), 10, 1 );
        add_action( 'yatoon_booking_marked_no_show', array( $this, 'schedule_no_show_followup' ), 10, 1 );

        // Schedule cron jobs whenever a booking is saved to DB
        add_action( 'yatoon_booking_created', array( $this, 'schedule_for_booking' ), 10, 1 );

        // Auto-upsert client record on every new booking
        add_action( 'yatoon_booking_created', array( $this, 'upsert_client' ), 20, 1 );

        // Admin AJAX: send test emails
        add_action( 'wp_ajax_yatoon_test_reminder_email',       array( $this, 'ajax_test_reminder' ) );
        add_action( 'wp_ajax_yatoon_test_review_request_email', array( $this, 'ajax_test_review' ) );
        add_action( 'wp_ajax_yatoon_test_cancel_email',         array( $this, 'ajax_test_cancel_email' ) );
        add_action( 'wp_ajax_yatoon_test_reschedule_email',     array( $this, 'ajax_test_reschedule_email' ) );
        add_action( 'wp_ajax_yatoon_test_no_show_email',        array( $this, 'ajax_test_no_show_email' ) );

        // Admin AJAX: save notification settings
        add_action( 'wp_ajax_yatoon_save_notifications', array( $this, 'ajax_save_settings' ) );

        self::register_mail_hooks();
    }

    /**
     * Register the WordPress mail outcome hooks once per request.
     *
     * Outcomes are recorded only for mail sent through send_tracked_mail().
     * This prevents the Yatoon delivery screen (and a Yatoon Manager) from
     * retaining or replaying unrelated WordPress/plugin messages.
     */
    private static function register_mail_hooks() {
        if ( self::$mail_hooks_registered ) {
            return;
        }
        add_action( 'wp_mail_succeeded', array( __CLASS__, 'record_mail_success' ), 10, 1 );
        add_action( 'wp_mail_failed', array( __CLASS__, 'record_mail_failure' ), 10, 1 );
        self::$mail_hooks_registered = true;
    }

    /**
     * Return recent delivery attempts captured from wp_mail outcomes.
     *
     * The log is intentionally stored as a bounded option so this feature does
     * not require a schema change or retain message bodies/customer notes.
     */
    public static function recent_delivery_logs( $limit = 50 ) {
        $rows = get_option( self::DELIVERY_LOG_OPTION, array() );
        return is_array( $rows ) ? array_slice( $rows, 0, max( 1, absint( $limit ) ) ) : array();
    }

    /**
     * Return actionable failed delivery attempts recorded by this plugin.
     * Historical, pre-4.7.5 rows are deliberately excluded because they lack
     * a safe, short-lived retry payload.
     */
    public static function failed_delivery_count() {
        $count = 0;
        foreach ( self::recent_delivery_logs( self::DELIVERY_LOG_LIMIT ) as $row ) {
            if ( 'failed' === ( $row['status'] ?? '' ) && ! empty( $row['tracked'] ) ) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * Send a Yatoon email with an authenticated delivery marker.
     *
     * The marker lets the wp_mail outcome hooks retain only this plugin's
     * delivery data. The email body is never added to the activity log. When
     * a send fails, a minimal replay payload is retained in a short-lived
     * transient solely so an authorized administrator can retry it manually.
     *
     * @param string|array $to Recipient(s).
     * @param string       $subject Email subject.
     * @param string       $message Email body.
     * @param string|array $headers Email headers.
     * @param array|string $attachments Attachments.
     * @param string       $retry_of Failed delivery UUID when this is a retry.
     * @return bool
     */
    public static function send_tracked_mail( $to, $subject, $message, $headers = array(), $attachments = array(), $retry_of = '' ) {
        self::register_mail_hooks();

        $delivery_id = wp_generate_uuid4();
        $headers     = self::strip_delivery_headers( $headers );
        $headers[]   = 'X-Yatoon-Delivery: ' . self::delivery_header_value( $delivery_id );
        self::$tracked_mail_context[ $delivery_id ] = array(
            'retry_of' => self::is_delivery_id( $retry_of ) ? $retry_of : '',
        );

        $mail_data = array(
            'to'          => $to,
            'subject'     => $subject,
            'message'     => $message,
            'headers'     => $headers,
            'attachments' => $attachments,
        );
        $sent = wp_mail( $to, $subject, $message, $headers, $attachments );

        // wp_mail normally fires one of the outcome actions synchronously. A
        // defensive fallback keeps the activity record correct with unusual
        // mail integrations that return false without firing wp_mail_failed.
        if ( empty( self::$tracked_mail_outcomes[ $delivery_id ] ) ) {
            self::record_tracked_outcome(
                $mail_data,
                $sent ? 'sent' : 'failed',
                $sent ? '' : __( 'WordPress mailer rejected the message.', 'yatoon-booking-system' ),
                $delivery_id
            );
        }

        return (bool) $sent;
    }

    public static function record_mail_success( $mail_data ) {
        $delivery_id = self::delivery_id_from_mail_data( $mail_data );
        if ( ! $delivery_id ) {
            return;
        }
        self::record_tracked_outcome( $mail_data, 'sent', '', $delivery_id );
    }

    public static function record_mail_failure( $error ) {
        $mail_data = array();
        $reason    = __( 'WordPress mailer rejected the message.', 'yatoon-booking-system' );
        if ( $error instanceof WP_Error ) {
            $data = $error->get_error_data();
            if ( is_array( $data ) ) {
                $mail_data = $data;
            }
            $message = $error->get_error_message();
            if ( $message ) {
                $reason = $message;
            }
        }
        $delivery_id = self::delivery_id_from_mail_data( $mail_data );
        if ( ! $delivery_id ) {
            return;
        }
        self::record_tracked_outcome( $mail_data, 'failed', $reason, $delivery_id );
    }

    /**
     * Retry one failed Yatoon email from its short-lived replay payload.
     *
     * @param string $delivery_id Delivery activity UUID.
     * @return true|WP_Error
     */
    public static function retry_delivery( $delivery_id ) {
        $delivery_id = sanitize_text_field( $delivery_id );
        if ( ! self::is_delivery_id( $delivery_id ) ) {
            return new WP_Error( 'retry_missing', __( 'The notification could not be found.', 'yatoon-booking-system' ) );
        }

        $rows  = self::delivery_rows();
        $index = self::delivery_row_index( $rows, $delivery_id );
        if ( false === $index || 'failed' !== ( $rows[ $index ]['status'] ?? '' ) || empty( $rows[ $index ]['tracked'] ) || empty( $rows[ $index ]['retryable'] ) ) {
            return new WP_Error( 'retry_unavailable', __( 'This notification is no longer available to retry.', 'yatoon-booking-system' ) );
        }

        if ( ! self::acquire_retry_lock( $delivery_id ) ) {
            return new WP_Error( 'retry_busy', __( 'A retry is already in progress for this notification.', 'yatoon-booking-system' ) );
        }

        try {
            // Re-read after acquiring the atomic lock. A second browser request
            // may have read the old Failed row just before the first retry
            // completed; it must never overwrite that newer Sent result.
            $rows  = self::delivery_rows();
            $index = self::delivery_row_index( $rows, $delivery_id );
            if ( false === $index || 'failed' !== ( $rows[ $index ]['status'] ?? '' ) || empty( $rows[ $index ]['tracked'] ) || empty( $rows[ $index ]['retryable'] ) ) {
                return new WP_Error( 'retry_unavailable', __( 'This notification is no longer available to retry.', 'yatoon-booking-system' ) );
            }
            $payload = get_transient( self::retry_transient_key( $delivery_id ) );
            if ( ! is_array( $payload ) || empty( $payload['to'] ) || empty( $payload['subject'] ) || ! array_key_exists( 'message', $payload ) ) {
                $rows[ $index ]['retryable'] = false;
                self::save_delivery_rows( $rows );
                return new WP_Error( 'retry_expired', __( 'The safe retry payload has expired. Send a new notification from the relevant booking instead.', 'yatoon-booking-system' ) );
            }

            $sent = self::send_tracked_mail(
                $payload['to'],
                $payload['subject'],
                $payload['message'],
                $payload['headers'] ?? array(),
                array(),
                $delivery_id
            );
        } finally {
            self::release_retry_lock( $delivery_id );
        }

        if ( ! $sent ) {
            return new WP_Error( 'retry_failed', __( 'The retry failed. The latest reason is shown in Delivery activity.', 'yatoon-booking-system' ) );
        }

        return true;
    }

    private static function record_tracked_outcome( $mail_data, $status, $reason, $delivery_id ) {
        if ( ! is_array( $mail_data ) ) {
            $mail_data = array();
        }
        if ( ! self::is_delivery_id( $delivery_id ) || ! empty( self::$tracked_mail_outcomes[ $delivery_id ] ) ) {
            return;
        }
        self::$tracked_mail_outcomes[ $delivery_id ] = true;

        $rows      = self::delivery_rows();
        $context   = self::$tracked_mail_context[ $delivery_id ] ?? array();
        $retry_of  = self::is_delivery_id( $context['retry_of'] ?? '' ) ? $context['retry_of'] : '';
        $now       = current_time( 'mysql' );
        $payload   = 'failed' === $status ? self::retry_payload_from_mail_data( $mail_data ) : null;
        $retryable = is_array( $payload );

        if ( $retry_of ) {
            $index = self::delivery_row_index( $rows, $retry_of );
            if ( false !== $index ) {
                $row = $rows[ $index ];
                $row['status']         = sanitize_key( $status );
                $row['time']           = $now;
                $row['last_attempt_at'] = $now;
                $row['last_retry_at']  = $now;
                $row['retry_count']    = absint( $row['retry_count'] ?? 0 ) + 1;
                $row['reason']         = 'failed' === $status ? sanitize_textarea_field( $reason ) : '';
                $row['retryable']      = $retryable;
                if ( 'failed' === $status ) {
                    if ( $retryable ) {
                        set_transient( self::retry_transient_key( $retry_of ), $payload, self::DELIVERY_RETRY_TTL );
                    } else {
                        delete_transient( self::retry_transient_key( $retry_of ) );
                    }
                } else {
                    delete_transient( self::retry_transient_key( $retry_of ) );
                }
                $rows[ $index ] = $row;
                self::save_delivery_rows( $rows );
                unset( self::$tracked_mail_context[ $delivery_id ] );
                return;
            }
        }

        $row = array(
            'id'              => $delivery_id,
            'time'            => $now,
            'last_attempt_at' => $now,
            'channel'         => 'email',
            'status'          => sanitize_key( $status ),
            'to'              => implode( ', ', self::mail_recipients( $mail_data['to'] ?? array() ) ),
            'subject'         => sanitize_text_field( $mail_data['subject'] ?? '' ),
            'reason'          => 'failed' === $status ? sanitize_textarea_field( $reason ) : '',
            'tracked'         => true,
            'retryable'       => $retryable,
            'retry_count'     => 0,
            'last_retry_at'   => '',
        );
        if ( 'failed' === $status && $retryable ) {
            set_transient( self::retry_transient_key( $delivery_id ), $payload, self::DELIVERY_RETRY_TTL );
        }
        array_unshift( $rows, $row );
        self::save_delivery_rows( $rows );
        unset( self::$tracked_mail_context[ $delivery_id ] );
    }

    private static function delivery_rows() {
        $rows = get_option( self::DELIVERY_LOG_OPTION, array() );
        return is_array( $rows ) ? $rows : array();
    }

    private static function save_delivery_rows( array $rows ) {
        update_option( self::DELIVERY_LOG_OPTION, array_slice( $rows, 0, self::DELIVERY_LOG_LIMIT ), false );
    }

    private static function delivery_row_index( array $rows, $delivery_id ) {
        foreach ( $rows as $index => $row ) {
            if ( $delivery_id === ( $row['id'] ?? '' ) ) {
                return $index;
            }
        }
        return false;
    }

    private static function mail_recipients( $recipients ) {
        if ( ! is_array( $recipients ) ) {
            $recipients = array( $recipients );
        }
        return array_values( array_filter( array_map( 'sanitize_email', $recipients ) ) );
    }

    private static function retry_payload_from_mail_data( array $mail_data ) {
        $recipients  = self::mail_recipients( $mail_data['to'] ?? array() );
        $subject     = (string) ( $mail_data['subject'] ?? '' );
        $message     = (string) ( $mail_data['message'] ?? '' );
        $attachments = $mail_data['attachments'] ?? array();
        if ( ! empty( $attachments ) || empty( $recipients ) || '' === $subject || strlen( $message ) > self::DELIVERY_RETRY_MAX_MESSAGE_BYTES ) {
            return false;
        }

        return array(
            'to'      => $recipients,
            'subject' => $subject,
            'message' => $message,
            'headers' => self::retry_headers( $mail_data['headers'] ?? array() ),
        );
    }

    private static function retry_headers( $headers ) {
        $allowed = array( 'content-type', 'from', 'reply-to', 'cc', 'bcc' );
        $safe    = array();
        foreach ( self::normalize_headers( $headers ) as $header ) {
            if ( false !== strpos( $header, "\n" ) || false !== strpos( $header, "\r" ) || false === strpos( $header, ':' ) ) {
                continue;
            }
            list( $name ) = explode( ':', $header, 2 );
            if ( in_array( strtolower( trim( $name ) ), $allowed, true ) ) {
                $safe[] = $header;
            }
        }
        return $safe;
    }

    private static function retry_transient_key( $delivery_id ) {
        return 'yatoon_delivery_retry_' . md5( $delivery_id );
    }

    private static function retry_lock_key( $delivery_id ) {
        return 'yatoon_delivery_retry_lock_' . md5( $delivery_id );
    }

    private static function acquire_retry_lock( $delivery_id ) {
        $key      = self::retry_lock_key( $delivery_id );
        $existing = absint( get_option( $key, 0 ) );
        if ( $existing && $existing < ( time() - 2 * MINUTE_IN_SECONDS ) ) {
            delete_option( $key );
        }
        return add_option( $key, time(), '', false );
    }

    private static function release_retry_lock( $delivery_id ) {
        delete_option( self::retry_lock_key( $delivery_id ) );
    }

    private static function delivery_header_value( $delivery_id ) {
        return $delivery_id . '.' . hash_hmac( 'sha256', $delivery_id, wp_salt( 'auth' ) );
    }

    private static function delivery_id_from_mail_data( $mail_data ) {
        if ( ! is_array( $mail_data ) ) {
            return '';
        }
        foreach ( self::normalize_headers( $mail_data['headers'] ?? array() ) as $header ) {
            if ( 1 !== preg_match( '/^x-yatoon-delivery:\s*([a-f0-9-]{36})\.([a-f0-9]{64})$/i', trim( $header ), $matches ) ) {
                continue;
            }
            $delivery_id = strtolower( $matches[1] );
            if ( self::is_delivery_id( $delivery_id ) && hash_equals( self::delivery_header_value( $delivery_id ), $delivery_id . '.' . strtolower( $matches[2] ) ) ) {
                return $delivery_id;
            }
        }
        return '';
    }

    private static function strip_delivery_headers( $headers ) {
        return array_values( array_filter( self::normalize_headers( $headers ), static function ( $header ) {
            return 0 !== stripos( trim( $header ), 'X-Yatoon-Delivery:' );
        } ) );
    }

    private static function normalize_headers( $headers ) {
        if ( is_string( $headers ) ) {
            $headers = preg_split( '/\r?\n/', $headers );
        }
        return is_array( $headers ) ? array_values( array_filter( array_map( 'strval', $headers ), 'strlen' ) ) : array();
    }

    private static function is_delivery_id( $delivery_id ) {
        return is_string( $delivery_id ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $delivery_id );
    }

    // -------------------------------------------------------------------------
    // Schedule cron events when a booking is created
    // -------------------------------------------------------------------------

    /**
     * Called via do_action('yatoon_booking_created', $booking_data) from class-yatoon-ajax.php
     * $booking_data must contain: booking_id, customer_email, customer_name, start_time, end_time,
     *                              service_name, staff_name, total_price, notes
     */
    public function schedule_for_booking( $booking ) {
        if ( empty( $booking['customer_email'] ) || empty( $booking['start_time'] ) ) {
            return;
        }

        $booking_id = $booking['booking_id'] ?? '';
        if ( empty( $booking_id ) ) { return;
        }

        // -- 1. Reminder -------------------------------------------------------
        if ( get_option( 'yatoon_reminder_enabled', '1' ) === '1' ) {
            $hours_before = intval( get_option( 'yatoon_reminder_hours_before', 24 ) );
            if ( $hours_before > 0 ) {
                $start_ts      = yatoon_local_datetime_timestamp( $booking['start_time'] );
if ( false === $start_ts ) { return;
                }
                $reminder_ts   = $start_ts - ( $hours_before * HOUR_IN_SECONDS );
                if ( $reminder_ts > time() ) {
                    // Avoid duplicate schedules
                    if ( ! wp_next_scheduled( 'yatoon_send_reminder', array( $booking_id ) ) ) {
                        wp_schedule_single_event( $reminder_ts, 'yatoon_send_reminder', array( $booking_id ) );
                    }
                }
            }
        }

        // -- 2. Review Request -------------------------------------------------
        if ( get_option( 'yatoon_review_enabled', '1' ) === '1' ) {
            $hours_after = intval( get_option( 'yatoon_review_hours_after', 2 ) );
            if ( $hours_after >= 0 ) {
                $end_ts    = yatoon_local_datetime_timestamp( $booking['end_time'] );
if ( false === $end_ts ) { return;
                }
                $review_ts = $end_ts + ( $hours_after * HOUR_IN_SECONDS );
                if ( $review_ts > time() ) {
                    if ( ! wp_next_scheduled( 'yatoon_send_review_request', array( $booking_id ) ) ) {
                        wp_schedule_single_event( $review_ts, 'yatoon_send_review_request', array( $booking_id ) );
                    }
                }
            }
        }
    }

    // -------------------------------------------------------------------------
    // Fetch booking from DB
    // -------------------------------------------------------------------------

    public static function get_booking( $booking_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_bookings';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ( is_numeric( $booking_id ) ) {
            return yatoon_db_get_row( $wpdb->prepare(
                "SELECT * FROM $table WHERE id = %d LIMIT 1",
                absint( $booking_id )
            ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }

        return yatoon_db_get_row( $wpdb->prepare(
            "SELECT * FROM $table WHERE square_booking_id = %s LIMIT 1",
            sanitize_text_field( $booking_id )
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    // -------------------------------------------------------------------------
    // Shared: replace template variables
    // -------------------------------------------------------------------------

    public static function replace_vars( $text, $booking ) {
        // Database queries return stdClass while some callers pass arrays. Normalize
        // once so optional fields do not attempt array access on an object.
        $booking_data = is_object( $booking ) ? get_object_vars( $booking ) : (array) $booking;
        $start = new DateTime( $booking_data['start_time'] ?? '' );
        $end   = new DateTime( $booking_data['end_time'] ?? '' );

        $name  = $booking_data['customer_name'] ?? '';
        $parts = explode( ' ', $name, 2 );

        $vars = array(
            '{customer_name}'       => $name,
            '{customer_first_name}' => $parts[0],
            '{customer_email}'      => $booking_data['customer_email'] ?? '',
            '{customer_phone}'      => $booking_data['customer_phone'] ?? '',
            '{service_name}'        => $booking_data['service_name'] ?? '',
            '{staff_name}'          => $booking_data['staff_name'] ?? '',
            '{date}'                => $start->format( 'F j, Y' ),
            '{time}'                => $start->format( 'g:i A' ),
            '{end_time}'            => $end->format( 'g:i A' ),
            '{date_time}'           => $start->format( 'F j, Y g:i A' ),
            // 4.6.3: a total that includes a "price varies" option is a
            // starting price. Print it as one, so the email and the booking
            // form cannot tell the customer two different things.
            '{total_price}'         => number_format( (float) ( $booking_data['total_price'] ?? 0 ), 2 )
                                       . ( function_exists( 'yatoon_price_varies_suffix' ) ? yatoon_price_varies_suffix( $booking ) : '' ),
            '{notes}'               => $booking_data['notes'] ?? '-',
            '{business_name}'       => get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ),
            '{business_phone}'      => get_option( 'yatoon_business_phone', get_option( 'yatoon_contact_phone', '' ) ) ?: '-',
            '{business_email}'      => get_option( 'yatoon_contact_email', get_option( 'admin_email' ) ),
            '{review_link}'         => get_option( 'yatoon_review_google_link', '' ),
            '{manage_link}'         => self::get_manage_link_for_booking( $booking ),
        );

        return str_replace( array_keys( $vars ), array_values( $vars ), $text );
    }

    private static function get_manage_link_for_booking( $booking ) {
        $booking_data = is_object( $booking ) ? get_object_vars( $booking ) : (array) $booking;
        $token = $booking_data['manage_token'] ?? '';
        if ( empty( $token ) || ! class_exists( 'Yatoon_Manage_Booking' ) ) {
            return '';
        }

        return Yatoon_Manage_Booking::get_manage_url( $token );
    }

    // -------------------------------------------------------------------------
    // Send reminder email
    // -------------------------------------------------------------------------

    /**
     * Send confirmation email from booking data array.
     * Used by Cron sync when a Square-originated booking is detected.
     * Mirrors send_confirmation_email() in class-yatoon-ajax.php but accepts
     * a pre-built data array instead of POST data.
     *
     * @param array    $booking_data  Keys: customer_name, customer_email, start_time, end_time,
     *                                service_name, staff_name, total_price, notes, manage_token, booking_id
     * @param object   $service       Service DB row (with name, duration_minutes)
     * @param object   $staff         Staff DB row (with name)
     */
    public function send_customer_confirmation_from_data( $booking_data, $service, $staff ) {
        $to = $booking_data['customer_email'] ?? '';
        if ( empty( $to ) ) { return;
        }

        if ( get_option( 'yatoon_send_confirmation_email', '1' ) !== '1' ) { return;
        }

        $subject = get_option( 'yatoon_email_subject', 'Your appointment at {business_name} is confirmed' );
if ( preg_match( '/\sconfirmed\s+Yes$/i', $subject ) ) {
            $subject = preg_replace( '/\sconfirmed\s+Yes$/i', ' is confirmed', $subject );
}
        $template = get_option( 'yatoon_email_template', $this->default_confirmation_template() );

        $start = new DateTime( $booking_data['start_time'] ?? 'now' );
        $end   = new DateTime( $booking_data['end_time']   ?? 'now' );

        $name       = $booking_data['customer_name'] ?? 'Guest';
        $parts      = explode( ' ', $name, 2 );
        $staff_name = $staff ? $staff->name : 'Your technician';
        $svc_name   = $service ? $service->name : ( $booking_data['service_name'] ?? '' );
        $duration   = yatoon_effective_booking_duration_minutes( $booking_data, $service );
        $biz_name   = get_option( 'yatoon_business_name', get_bloginfo( 'name' ) );
        $biz_phone  = get_option( 'yatoon_business_phone', get_option( 'yatoon_contact_phone', '' ) ) ?: '';
        $biz_address = get_option( 'yatoon_business_address', get_option( 'sbs_business_address', '' ) );
        $biz_website = get_option( 'yatoon_business_website', get_option( 'sbs_business_website', home_url( '/' ) ) );
        if ( empty( $biz_website ) ) { $biz_website = home_url( '/' ); }
        $primary    = get_option( 'yatoon_primary_color', '#ec4899' );

        // Manage link
        $manage_link = '';
        if ( ! empty( $booking_data['manage_token'] ) && class_exists( 'Yatoon_Manage_Booking' ) ) {
            $manage_link = Yatoon_Manage_Booking::get_manage_url( $booking_data['manage_token'] );
        }

        // Calendar link
        $calendar_link = '';
        if ( ! empty( $booking_data['booking_id'] ) && ! empty( $booking_data['manage_token'] ) && class_exists( 'YATOON_Calendar_Links' ) ) {
            $calendar_link = YATOON_Calendar_Links::get_calendar_url( $booking_data['booking_id'], $booking_data['manage_token'] );
        }

        // Invoice link (4.4.3). Signed with the same manage token, so the
        // customer needs no account and the link cannot be guessed.
        $invoice_link = '';
        if ( ! empty( $booking_data['booking_id'] ) && ! empty( $booking_data['manage_token'] )
            && class_exists( 'YATOON_Invoice' ) && YATOON_Invoice::is_enabled() ) {
            $invoice_link = YATOON_Invoice::get_download_url( $booking_data['booking_id'], $booking_data['manage_token'] );
        }

        // Tax summary line, e.g. "Includes VAT (20%): 4.17".
        $tax_summary = '';
        if ( class_exists( 'YATOON_Tax' ) && YATOON_Tax::is_enabled() ) {
            $tax_summary = YATOON_Tax::summary_line( array(
                'rate'      => (float) ( $booking_data['tax_rate'] ?? 0 ),
                'tax'       => (float) ( $booking_data['tax_amount'] ?? 0 ),
                'inclusive' => ! empty( $booking_data['tax_inclusive'] ),
            ) );
        }

        $vars = array(
            '{customer_name}'       => $name,
            '{customer_first_name}' => $parts[0],
            '{customer_email}'      => $booking_data['customer_email'] ?? '',
            '{customer_phone}'      => $booking_data['customer_phone'] ?? '',
            '{service_name}'        => $svc_name,
            '{option_names}'        => $booking_data['option_names'] ?? '',
            '{staff_name}'          => $staff_name,
            '{staff_first_name}'    => explode( ' ', $staff_name )[0],
            '{date_time}'           => $start->format( 'F j, Y g:i A' ),
            '{date}'                => $start->format( 'F j, Y' ),
            '{time}'                => $start->format( 'g:i A' ),
            '{end_time}'            => $end->format( 'g:i A' ),
            '{duration}'            => $duration,
            '{total_price}'         => number_format( (float) ( $booking_data['total_price'] ?? 0 ), 2 )
                                       . ( function_exists( 'yatoon_price_varies_suffix' ) ? yatoon_price_varies_suffix( $booking_data ) : '' ),
            '{notes}'               => $booking_data['notes'] ?? '',
            '{business_name}'       => $biz_name,
            '{business_phone}'      => $biz_phone,
            '{business_address}'    => $biz_address,
            '{business_website}'    => $biz_website,
            '{business_email}'      => get_option( 'yatoon_contact_email', get_option( 'admin_email' ) ),
            '{manage_link}'         => $manage_link,
            '{calendar_link}'       => $calendar_link,
            '{invoice_link}'        => $invoice_link,
            '{tax_summary}'         => $tax_summary,
        );

        $subject = str_replace( array_keys( $vars ), array_values( $vars ), $subject );
        $body    = str_replace( array_keys( $vars ), array_values( $vars ), $template );

        // Keep required salon details and self-service links visible for sites
        // that still have an older custom confirmation template saved.
        $supplemental = array();
        if ( $biz_address && strpos( $template, '{business_address}' ) === false ) {
            $supplemental[] = 'Address: ' . $biz_address;
        }
        if ( $biz_phone && strpos( $template, '{business_phone}' ) === false ) {
            $supplemental[] = 'Phone: ' . $biz_phone;
        }
        if ( $biz_website && strpos( $template, '{business_website}' ) === false ) {
            $supplemental[] = 'Website: ' . $biz_website;
        }
        if ( $manage_link && strpos( $template, '{manage_link}' ) === false ) {
            $supplemental[] = 'Manage, reschedule, or cancel: ' . $manage_link;
        }
        if ( $calendar_link && strpos( $template, '{calendar_link}' ) === false ) {
            $supplemental[] = 'Add to calendar: ' . $calendar_link;
        }
        if ( $supplemental ) {
            $body .= "\n\nSalon and appointment links:\n" . implode( "\n", $supplemental );
        }

        $style = get_option( 'yatoon_email_template_style', 'plain' );
        if ( $style !== 'plain' ) {
            $body    = $this->wrap_email_html_simple( $body, $style, $primary, $biz_name );
            $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        } else {
            $headers = array();
        }

        self::send_tracked_mail( $to, $subject, $body, $headers );
    }

    /**
     * Simple HTML wrapper reusing the same logic as ajax class.
     */
    private function wrap_email_html_simple( $body_text, $style, $primary_color, $business_name ) {
        $logo     = get_option( 'yatoon_business_logo', '' );
        $logo_html = $logo
            ? '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $business_name ) . '" style="height:60px;max-width:200px;object-fit:contain;display:block;margin:0 auto 16px;" />'
            : '';
        $html_body = nl2br( esc_html( $body_text ) );

        return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>'
            . '<body style="margin:0;padding:0;background:#f4f4f5;font-family:Arial,sans-serif;">'
            . '<table width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:40px 16px;">'
            . '<tr><td align="center"><table width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 4px 20px rgba(0,0,0,.08);">'
            . '<tr><td style="background:' . esc_attr( $primary_color ) . ';padding:32px 40px;text-align:center;">'
            . $logo_html
            . '<h1 style="color:#fff;margin:0;font-size:24px;font-weight:700;">' . esc_html( $business_name ) . '</h1>'
            . '<p style="color:rgba(255,255,255,.85);margin:8px 0 0;font-size:15px;">Booking confirmed</p>' . '</td></tr>'
            . '<tr><td style="padding:40px;color:#374151;font-size:15px;line-height:1.7;">' . $html_body . '</td></tr>'
            . '<tr><td style="background:#f9fafb;padding:20px 40px;text-align:center;border-top:1px solid #e5e7eb;">'
            . '<p style="margin:0;color:#9ca3af;font-size:12px;">Powered by Yatoon Booking</p>'
            . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    /**
     * Default confirmation template (used when no custom template is saved)
     */
    private function default_confirmation_template() {
        return 'Hi {customer_first_name},

Your appointment has been confirmed at {business_name}!

📅 Date: {date_time}
💅 Service: {service_name} {option_names}
👤 Technician: {staff_first_name}
⏱ Duration: {duration} min
💰 Total: ${total_price}

{notes}

Need to make changes?
Cancel or reschedule here: {manage_link}

Add to your calendar: {calendar_link}

We look forward to seeing you!
{business_name}
{business_address}
{business_phone}
{business_website}';
    }

    public function send_reminder_email( $booking_id ) {
        if ( get_option( 'yatoon_reminder_enabled', '1' ) !== '1' ) { return;
        }

        $booking = $this->get_booking( $booking_id );
        if ( ! $booking || empty( $booking->customer_email ) ) { return;
        }

        // Skip if already cancelled
        if ( in_array( $booking->status ?? '', array( 'CANCELLED_BY_CUSTOMER', 'CANCELLED_BY_SELLER', 'DECLINED' ), true ) ) { return;
        }

        $subject  = $this->replace_vars( get_option( 'yatoon_reminder_subject', 'Reminder: Your appointment at {business_name} is tomorrow' ), $booking );
        $template = get_option( 'yatoon_reminder_template', $this->default_reminder_template() );
        $body     = $this->replace_vars( $template, $booking );
        $headers  = array( 'Content-Type: text/html; charset=UTF-8' );

        self::send_tracked_mail( $booking->customer_email, $subject, nl2br( esc_html( $body ) ), $headers );
    }

    // -------------------------------------------------------------------------
    // Send review request email
    // -------------------------------------------------------------------------

    public function send_review_request_email( $booking_id ) {
        if ( get_option( 'yatoon_review_enabled', '1' ) !== '1' ) { return;
        }

        $booking = $this->get_booking( $booking_id );
        if ( ! $booking || empty( $booking->customer_email ) ) { return;
        }

        $subject  = $this->replace_vars( get_option( 'yatoon_review_subject', __( 'How was your visit to {business_name}?', 'yatoon-booking-system' ) ), $booking );
        $template = get_option( 'yatoon_review_template', $this->default_review_template() );
        $body     = $this->replace_vars( $template, $booking );

        // Render review button if link is set
        $review_link = get_option( 'yatoon_review_google_link', '' );
        $btn_html    = '';
        if ( $review_link ) {
            $btn_color = get_option( 'yatoon_primary_color', '#ec4899' );
            $btn_html  = '<p style="text-align:center;margin:28px 0;">
                <a href="' . esc_url( $review_link ) . '" target="_blank"
                   style="background:' . esc_attr( $btn_color ) . ';color:#fff;padding:12px 28px;
                          border-radius:6px;text-decoration:none;font-weight:600;font-size:15px;
                          display:inline-block;">* Leave a Google Review</a>
            </p>';
        }

        $html = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;padding:20px;color:#333;">'
              . nl2br( esc_html( $body ) )
              . $btn_html
              . '</div>';

        $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        self::send_tracked_mail( $booking->customer_email, $subject, $html, $headers );
    }

    // -------------------------------------------------------------------------
    // Default templates
    // -------------------------------------------------------------------------

    public function default_reminder_template() {
        return 'Hi {customer_first_name},

Just a friendly reminder about your upcoming appointment!

------------------------
Service:  {service_name}
Staff:    {staff_name}
Date:     {date}
Time:     {time}
------------------------

Need to reschedule or cancel? Please contact us at least 24 hours in advance:
📞 {business_phone}
✉️  {business_email}
{manage_link}

We look forward to seeing you!

- {business_name}';
    }

    public function default_review_template() {
        return 'Hi {customer_first_name},

Thank you for visiting {business_name}!

We hope you loved your {service_name} on {date}. Your feedback means the world to us and helps other clients find us.

Could you take 30 seconds to leave us a Google review? It would make our day! 🙏

Thank you so much!

- {business_name}';
    }

    // -------------------------------------------------------------------------
    // AJAX: Save settings
    // -------------------------------------------------------------------------

    public function ajax_save_settings() {
        check_ajax_referer( 'yatoon_notifications_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error();
        }

        $fields = array(
            'yatoon_reminder_enabled'      => 'sanitize_text_field',
            'yatoon_reminder_hours_before' => 'absint',
            'yatoon_reminder_subject'      => 'sanitize_text_field',
            'yatoon_reminder_template'     => 'sanitize_textarea_field',
            'yatoon_review_enabled'        => 'sanitize_text_field',
            'yatoon_review_hours_after'    => 'absint',
            'yatoon_review_subject'        => 'sanitize_text_field',
            'yatoon_review_template'       => 'sanitize_textarea_field',
            'yatoon_review_google_link'    => 'esc_url_raw',
            'yatoon_cancel_subject'        => 'sanitize_text_field',
            'yatoon_cancel_template'       => 'sanitize_textarea_field',
            'yatoon_reschedule_subject'    => 'sanitize_text_field',
            'yatoon_reschedule_template'   => 'sanitize_textarea_field',
            'yatoon_no_show_followup_enabled' => 'sanitize_text_field',
            'yatoon_no_show_followup_hours_after' => 'absint',
            'yatoon_no_show_followup_subject' => 'sanitize_text_field',
            'yatoon_no_show_followup_template' => 'sanitize_textarea_field',
        );

        foreach ( $fields as $key => $fn ) {
            if ( isset( $_POST[ $key ] ) ) {
                update_option( $key, $fn( wp_unslash( $_POST[ $key ] ) ) );
            } else {
                // Unchecked checkboxes won't be in POST
                if ( in_array( $key, array( 'yatoon_reminder_enabled', 'yatoon_review_enabled', 'yatoon_no_show_followup_enabled' ), true ) ) {
                    update_option( $key, '0' );
                }
            }
        }

        wp_send_json_success( array( 'message' => __( 'Settings saved.', 'yatoon-booking-system' ) ) );
    }

    // -------------------------------------------------------------------------
    // AJAX: Test emails (sends to admin email)
    // -------------------------------------------------------------------------

    public function ajax_test_reminder() {
        check_ajax_referer( 'yatoon_notifications_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error();
        }

        $fake = $this->fake_booking();
        $subject  = $this->replace_vars( get_option( 'yatoon_reminder_subject', 'Reminder: Your appointment at {business_name} is tomorrow' ), $fake );
        $template = get_option( 'yatoon_reminder_template', $this->default_reminder_template() );
        $body     = $this->replace_vars( $template, $fake );
        $headers  = array( 'Content-Type: text/html; charset=UTF-8' );
        $to       = get_option( 'admin_email' );

        $sent = self::send_tracked_mail( $to, '[TEST] ' . $subject, nl2br( esc_html( $body ) ), $headers );
        if ( $sent ) {
            wp_send_json_success( array( 'message' => sprintf( /* translators: %s is the recipient email address. */ __( 'Test reminder sent to %s', 'yatoon-booking-system' ), $to ) ) );
        } else {
            wp_send_json_error( array( 'message' => __( 'Failed to send. Check your WordPress mail settings.', 'yatoon-booking-system' ) ) );
        }
    }

    public function ajax_test_review() {
        check_ajax_referer( 'yatoon_notifications_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error();
        }

        $fake = $this->fake_booking();
        $subject  = $this->replace_vars( get_option( 'yatoon_review_subject', 'How was your visit to {business_name}?' ), $fake );
        $template = get_option( 'yatoon_review_template', $this->default_review_template() );
        $body     = $this->replace_vars( $template, $fake );

        $review_link = get_option( 'yatoon_review_google_link', '' );
        $btn_html    = '';
        if ( $review_link ) {
            $btn_color = get_option( 'yatoon_primary_color', '#ec4899' );
            $btn_html  = '<p style="text-align:center;margin:28px 0;">
                <a href="' . esc_url( $review_link ) . '" target="_blank"
                   style="background:' . esc_attr( $btn_color ) . ';color:#fff;padding:12px 28px;
                          border-radius:6px;text-decoration:none;font-weight:600;">* Leave a Google Review</a>
            </p>';
        }

        $html    = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;padding:20px;color:#333;">'
                 . nl2br( esc_html( $body ) ) . $btn_html . '</div>';
        $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        $to      = get_option( 'admin_email' );

        $sent = self::send_tracked_mail( $to, '[TEST] ' . $subject, $html, $headers );
        if ( $sent ) {
            wp_send_json_success( array( 'message' => sprintf( /* translators: %s is the recipient email address. */ __( 'Test review request sent to %s', 'yatoon-booking-system' ), $to ) ) );
        } else {
            wp_send_json_error( array( 'message' => __( 'Failed to send. Check your WordPress mail settings.', 'yatoon-booking-system' ) ) );
        }
    }

    private function fake_booking() {
        $now = new DateTime( 'tomorrow 2pm' );
        $end = clone $now;
        $end->modify( '+60 minutes' );
        return (object) array(
            'booking_id'     => 'TEST-001',
            'customer_name'  => 'Jane Smith',
            'customer_email' => get_option( 'admin_email' ),
            'customer_phone' => '(317) 555-0100',
            'service_name'   => 'Gel Manicure',
            'staff_name'     => 'Lisa',
            'start_time'     => $now->format( 'Y-m-d H:i:s' ),
            'end_time'       => $end->format( 'Y-m-d H:i:s' ),
            'total_price'    => '45.00',
            'notes'          => '',
            'status'         => 'ACCEPTED',
        );
    }

    // -------------------------------------------------------------------------
    // Auto-upsert client record on every new booking
    // -------------------------------------------------------------------------

    public function upsert_client( $booking ) {
        global $wpdb;

        $phone = is_object($booking) ? ( $booking->customer_phone ?? '' ) : ( $booking['customer_phone'] ?? '' );
        $email = is_object($booking) ? ( $booking->customer_email ?? '' ) : ( $booking['customer_email'] ?? '' );
        $name  = is_object($booking) ? ( $booking->customer_name  ?? '' ) : ( $booking['customer_name']  ?? '' );

        if ( empty($phone) && empty($email) ) { return;
        }

        $table = $wpdb->prefix . 'yatoon_clients';

        $existing = null;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ( $phone ) {
            $existing = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                "SELECT id, customer_name FROM $table WHERE customer_phone = %s LIMIT 1",
                $phone
            ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }
        if ( ! $existing && $email ) {
            $existing = yatoon_db_get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                "SELECT id, customer_name FROM $table WHERE customer_email = %s LIMIT 1",
                $email
            ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }

        if ( $existing ) {
            $update = array();
            if ( $name  && empty($existing->customer_name) ) { $update['customer_name']  = $name;
            }
            if ( $phone ) { $update['customer_phone'] = $phone;
            }
            if ( $email ) { $update['customer_email'] = $email;
            }
            if ( $update ) {
                yatoon_db_update( $table, $update, array('id' => $existing->id) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            }
        } else {
            yatoon_db_insert( $table, array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
                'customer_name'  => $name,
                'customer_email' => $email,
                'customer_phone' => $phone,
            ) );
        }
    }

    // -------------------------------------------------------------------------
    // Send cancellation notification email
    // -------------------------------------------------------------------------

    public function send_cancel_email( $booking ) {
        $email = is_object($booking) ? ( $booking->customer_email ?? '' ) : ( $booking['customer_email'] ?? '' );
        if ( empty( $email ) ) { return false;
        }

        $subject  = $this->replace_vars( get_option( 'yatoon_cancel_subject', 'Your appointment at {business_name} has been cancelled' ), $booking );
        $template = get_option( 'yatoon_cancel_template', $this->default_cancel_template() );
        $body     = $this->replace_vars( $template, $booking );
        $headers  = array( 'Content-Type: text/html; charset=UTF-8' );
        return self::send_tracked_mail( $email, $subject, nl2br( esc_html( $body ) ), $headers );
    }

    // -------------------------------------------------------------------------
    // Send reschedule notification email
    // -------------------------------------------------------------------------

    public function send_reschedule_email( $booking ) {
        $email = is_object($booking) ? ( $booking->customer_email ?? '' ) : ( $booking['customer_email'] ?? '' );
        if ( empty( $email ) ) { return false;
        }

        $subject  = $this->replace_vars( get_option( 'yatoon_reschedule_subject', 'Your appointment at {business_name} has been rescheduled' ), $booking );
        $template = get_option( 'yatoon_reschedule_template', $this->default_reschedule_template() );
        $body     = $this->replace_vars( $template, $booking );
        $headers  = array( 'Content-Type: text/html; charset=UTF-8' );
        return self::send_tracked_mail( $email, $subject, nl2br( esc_html( $body ) ), $headers );
    }

    // -------------------------------------------------------------------------
    // Default templates
    // -------------------------------------------------------------------------

    public function default_cancel_template() {
        return 'Hi {customer_first_name},

We wanted to let you know that your appointment has been cancelled.

------------------------
Service:  {service_name}
Staff:    {staff_name}
Date:     {date}
Time:     {time}
------------------------

If you have any questions or would like to rebook, please contact us:
📞 {business_phone}
✉️  {business_email}

We hope to see you again soon!

- {business_name}';
    }

    public function default_reschedule_template() {
        return 'Hi {customer_first_name},

Your appointment has been rescheduled. Here are your updated details:

------------------------
Service:  {service_name}
Staff:    {staff_name}
New Date: {date}
New Time: {time}
------------------------

If this doesn\'t look right or you need to make further changes, please contact us:
📞 {business_phone}
✉️  {business_email}

We look forward to seeing you!

- {business_name}';
    }

    public function schedule_no_show_followup( $booking_id ) {
        if ( get_option( 'yatoon_no_show_followup_enabled', '1' ) !== '1' ) { return;
        }

        $hours_after = max( 0, intval( get_option( 'yatoon_no_show_followup_hours_after', 1 ) ) );
        $send_ts = time() + ( $hours_after * HOUR_IN_SECONDS );

        if ( ! wp_next_scheduled( 'yatoon_send_no_show_followup', array( $booking_id ) ) ) {
            wp_schedule_single_event( $send_ts, 'yatoon_send_no_show_followup', array( $booking_id ) );
        }
    }

    public function send_no_show_followup_email( $booking_id ) {
        if ( get_option( 'yatoon_no_show_followup_enabled', '1' ) !== '1' ) { return false;
        }

        $booking = $this->get_booking( $booking_id );
        if ( ! $booking || empty( $booking->customer_email ) ) { return false;
        }
        if ( ! in_array( $booking->status ?? '', array( 'no_show', 'NO_SHOW' ), true ) ) { return false;
        }

        $subject  = $this->replace_vars( get_option( 'yatoon_no_show_followup_subject', 'We missed you at {business_name}' ), $booking );
        $template = get_option( 'yatoon_no_show_followup_template', $this->default_no_show_followup_template() );
        $body     = $this->replace_vars( $template, $booking );
        $headers  = array( 'Content-Type: text/html; charset=UTF-8' );
        return self::send_tracked_mail( $booking->customer_email, $subject, nl2br( esc_html( $body ) ), $headers );
    }

    public function default_no_show_followup_template() {
        return 'Hi {customer_first_name},

We missed you for your appointment at {business_name}.

------------------------
Service:  {service_name}
Date:     {date}
Time:     {time}
------------------------

If something came up, no worries. You can contact us to rebook:
📞 {business_phone}
✉️  {business_email}

If your appointment required a deposit or had a cancellation policy, our team can help explain the next step.

- {business_name}';
    }

    // -------------------------------------------------------------------------
    // AJAX: Test cancel / reschedule emails
    // -------------------------------------------------------------------------

    public function ajax_test_cancel_email() {
        check_ajax_referer( 'yatoon_notifications_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error();
        }
        $fake = $this->fake_booking();
        $sent = $this->send_cancel_email( $fake );
        $to   = get_option( 'admin_email' );
        if ( $sent ) { wp_send_json_success( array( 'message' => sprintf( /* translators: %s is the recipient email address. */ __( 'Test cancel email sent to %s', 'yatoon-booking-system' ), $to ) ) );
        } else {         wp_send_json_error(   array( 'message' => __( 'Failed to send. Check WordPress mail settings.', 'yatoon-booking-system' ) ) );
        }
    }

    public function ajax_test_reschedule_email() {
        check_ajax_referer( 'yatoon_notifications_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error();
        }
        $fake = $this->fake_booking();
        $sent = $this->send_reschedule_email( $fake );
        $to   = get_option( 'admin_email' );
        if ( $sent ) { wp_send_json_success( array( 'message' => sprintf( /* translators: %s is the recipient email address. */ __( 'Test reschedule email sent to %s', 'yatoon-booking-system' ), $to ) ) );
        } else {         wp_send_json_error(   array( 'message' => __( 'Failed to send. Check WordPress mail settings.', 'yatoon-booking-system' ) ) );
        }
    }

    public function ajax_test_no_show_email() {
        check_ajax_referer( 'yatoon_notifications_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error();
        }
        $fake = $this->fake_booking();
        $fake->status = 'no_show';
        $subject  = $this->replace_vars( get_option( 'yatoon_no_show_followup_subject', 'We missed you at {business_name}' ), $fake );
        $template = get_option( 'yatoon_no_show_followup_template', $this->default_no_show_followup_template() );
        $body     = $this->replace_vars( $template, $fake );
        $to       = get_option( 'admin_email' );
        $sent     = self::send_tracked_mail( $to, '[TEST] ' . $subject, nl2br( esc_html( $body ) ), array( 'Content-Type: text/html; charset=UTF-8' ) );
        if ( $sent ) { wp_send_json_success( array( 'message' => sprintf( /* translators: %s is the recipient email address. */ __( 'Test no-show follow-up sent to %s', 'yatoon-booking-system' ), $to ) ) );
        } else {         wp_send_json_error(   array( 'message' => __( 'Failed to send. Check WordPress mail settings.', 'yatoon-booking-system' ) ) );
        }
    }
}
