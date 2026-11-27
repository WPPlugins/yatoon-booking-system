<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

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
    const DELIVERY_LOG_LIMIT  = 1000;
    const DELIVERY_LOG_SCHEMA = '1';
    const DELIVERY_RETRY_TTL  = 3 * DAY_IN_SECONDS;
    const DELIVERY_RETRY_MAX_MESSAGE_BYTES = 65536;
    private static $mail_hooks_registered = false;
    private static $tracked_mail_context  = array();
    private static $tracked_mail_outcomes = array();

    public function __construct() {
        self::maybe_create_delivery_log_table();
        // Register the two custom cron hooks
        add_action( 'yatoon_send_reminder',       array( $this, 'handle_scheduled_reminder' ), 10, 1 );
        // 4.9.1: a moved visit needs a reminder for its new time.
        add_action( 'yatoon_booking_rescheduled',             array( __CLASS__, 'reset_reminder_after_reschedule' ), 5, 1 );
        add_action( 'yatoon_booking_rescheduled_by_customer', array( __CLASS__, 'reset_reminder_after_reschedule' ), 5, 1 );
        add_action( 'yatoon_booking_rescheduled', array( $this, 'reschedule_for_booking' ), 10, 1 );
        add_action( 'yatoon_booking_rescheduled_by_customer', array( $this, 'reschedule_for_booking' ), 10, 1 );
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
        add_action( 'wp_ajax_yatoon_preview_review_request_email', array( $this, 'ajax_preview_review' ) );
        add_action( 'wp_ajax_yatoon_search_review_customers', array( $this, 'ajax_search_review_customers' ) );
        add_action( 'wp_ajax_yatoon_update_booking_email_and_resend_review', array( $this, 'ajax_update_booking_email_and_resend_review' ) );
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
     * Older installations keep the records already retained; entries that were
     * never logged before this feature was enabled cannot be reconstructed.
     */
    public static function recent_delivery_logs( $limit = 50 ) {
        return self::delivery_log_page( $limit );
    }

    /**
     * Return one delivery-log page. Database-backed logs retain their full
     * history; legacy option logs remain available during upgrade fallback.
     */
    public static function delivery_log_page( $limit = 25, $page = 1, $status = 'all' ) {
        $limit  = max( 1, absint( $limit ) );
        $page   = max( 1, absint( $page ) );
        $status = in_array( $status, array( 'sent', 'failed' ), true ) ? $status : 'all';
        if ( self::delivery_log_table_ready() ) {
            global $wpdb;
            $where = '';
            $args  = array();
            if ( 'all' !== $status ) {
                $where  = 'WHERE status = %s';
                $args[] = $status;
            }
            $args[] = $limit;
            $args[] = ( $page - 1 ) * $limit;
            $rows  = yatoon_db_get_results( $wpdb->prepare(
                "SELECT delivery_id AS id, created_at AS time, last_attempt_at, channel, status, recipient, subject, reason, booking_id, service_id, template_type, variables_missing, retryable, retry_count, last_retry_at, tracked
                 FROM {$wpdb->prefix}yatoon_delivery_log
                 {$where}
                 ORDER BY created_at DESC, delivery_id DESC LIMIT %d OFFSET %d",
                $args
            ), ARRAY_A );
            foreach ( $rows as &$row ) {
                $row['to'] = $row['recipient'] ?? '';
                unset( $row['recipient'] );
            }
            unset( $row );
            return $rows;
        }
        $rows = get_option( self::DELIVERY_LOG_OPTION, array() );
        if ( ! is_array( $rows ) ) {
            return array();
        }
        if ( 'all' !== $status ) {
            $rows = array_values( array_filter( $rows, static function ( $row ) use ( $status ) {
                return $status === ( $row['status'] ?? '' );
            } ) );
        }
        return array_slice( $rows, ( $page - 1 ) * $limit, $limit );
    }

    /**
     * Count delivery activity without loading every retained row.
     */
    public static function delivery_log_count( $status = 'all' ) {
        $status = in_array( $status, array( 'sent', 'failed' ), true ) ? $status : 'all';
        if ( self::delivery_log_table_ready() ) {
            global $wpdb;
            if ( 'all' === $status ) {
                return absint( yatoon_db_get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_delivery_log" ) );
            }
            return absint( yatoon_db_get_var( $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_delivery_log WHERE status = %s",
                $status
            ) ) );
        }
        $rows = get_option( self::DELIVERY_LOG_OPTION, array() );
        if ( ! is_array( $rows ) ) {
            return 0;
        }
        if ( 'all' === $status ) {
            return count( $rows );
        }
        return count( array_filter( $rows, static function ( $row ) use ( $status ) {
            return $status === ( $row['status'] ?? '' );
        } ) );
    }

    /**
     * Return actionable failed delivery attempts recorded by this plugin.
     * Historical, pre-4.7.5 rows are deliberately excluded because they lack
     * a safe, short-lived retry payload.
     */
    public static function failed_delivery_count() {
        if ( self::delivery_log_table_ready() ) {
            global $wpdb;
            return absint( yatoon_db_get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_delivery_log WHERE status = 'failed' AND tracked = 1" ) );
        }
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
    public static function send_tracked_mail( $to, $subject, $message, $headers = array(), $attachments = array(), $retry_of = '', $context = array() ) {
        self::register_mail_hooks();

        $delivery_id = wp_generate_uuid4();
        $headers     = self::strip_delivery_headers( $headers );
        $headers[]   = 'X-Yatoon-Delivery: ' . self::delivery_header_value( $delivery_id );
        self::$tracked_mail_context[ $delivery_id ] = array(
            'retry_of'          => self::is_delivery_id( $retry_of ) ? $retry_of : '',
            'booking_id'        => absint( $context['booking_id'] ?? 0 ),
            'service_id'        => absint( $context['service_id'] ?? 0 ),
            'template_type'     => sanitize_key( $context['template_type'] ?? '' ),
            'variables_missing' => is_array( $context['variables_missing'] ?? null ) ? array_values( array_map( 'sanitize_key', $context['variables_missing'] ) ) : array(),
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
                self::persist_delivery_row( $row );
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
        $row = array_merge( $row, self::delivery_row_context( $context ) );
        if ( 'failed' === $status && $retryable ) {
            set_transient( self::retry_transient_key( $delivery_id ), $payload, self::DELIVERY_RETRY_TTL );
        }
        array_unshift( $rows, $row );
        self::save_delivery_rows( $rows );
        self::persist_delivery_row( $row );
        unset( self::$tracked_mail_context[ $delivery_id ] );
    }

    private static function delivery_rows() {
        $rows = get_option( self::DELIVERY_LOG_OPTION, array() );
        return is_array( $rows ) ? $rows : array();
    }

    private static function save_delivery_rows( array $rows ) {
        update_option( self::DELIVERY_LOG_OPTION, array_slice( $rows, 0, self::DELIVERY_LOG_LIMIT ), false );
    }

    /**
     * Create a durable, queryable delivery ledger and migrate the bounded
     * option history once. The option remains for short-lived retry payload
     * state and for a safe rollback path on existing installations.
     */
    public static function maybe_create_delivery_log_table() {
        if ( self::delivery_log_table_ready() || ! defined( 'ABSPATH' ) ) {
            return;
        }

        global $wpdb;
        if ( ! isset( $wpdb ) || empty( $wpdb->prefix ) ) {
            return;
        }

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table           = $wpdb->prefix . 'yatoon_delivery_log';
        $charset_collate = $wpdb->get_charset_collate();
        $sql             = "CREATE TABLE {$table} (
            delivery_id char(36) NOT NULL,
            created_at datetime NOT NULL,
            last_attempt_at datetime DEFAULT NULL,
            channel varchar(20) NOT NULL DEFAULT 'email',
            status varchar(20) NOT NULL DEFAULT 'sent',
            recipient varchar(320) NOT NULL DEFAULT '',
            subject varchar(255) NOT NULL DEFAULT '',
            reason text DEFAULT NULL,
            booking_id bigint(20) DEFAULT NULL,
            service_id bigint(20) DEFAULT NULL,
            template_type varchar(50) NOT NULL DEFAULT '',
            variables_missing text DEFAULT NULL,
            tracked tinyint(1) NOT NULL DEFAULT 1,
            retryable tinyint(1) NOT NULL DEFAULT 0,
            retry_count int(11) NOT NULL DEFAULT 0,
            last_retry_at datetime DEFAULT NULL,
            PRIMARY KEY  (delivery_id),
            KEY created_at (created_at),
            KEY status_created (status, created_at),
            KEY booking_id (booking_id)
        ) {$charset_collate};";
        dbDelta( $sql );

        $exists = yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
        if ( ! $exists ) {
            return;
        }

        $legacy_rows = get_option( self::DELIVERY_LOG_OPTION, array() );
        if ( is_array( $legacy_rows ) ) {
            foreach ( $legacy_rows as $legacy_row ) {
                self::persist_delivery_row( $legacy_row, true );
            }
        }
        update_option( 'yatoon_delivery_log_schema', self::DELIVERY_LOG_SCHEMA, false );
    }

    private static function delivery_log_table_ready() {
        return self::DELIVERY_LOG_SCHEMA === (string) get_option( 'yatoon_delivery_log_schema', '' );
    }

    private static function delivery_row_context( array $context ) {
        return array(
            'booking_id'        => absint( $context['booking_id'] ?? 0 ),
            'service_id'        => absint( $context['service_id'] ?? 0 ),
            'template_type'     => sanitize_key( $context['template_type'] ?? '' ),
            'variables_missing' => implode( ',', is_array( $context['variables_missing'] ?? null ) ? array_map( 'sanitize_key', $context['variables_missing'] ) : array() ),
        );
    }

    private static function persist_delivery_row( array $row, $allow_before_schema = false ) {
        if ( ! $allow_before_schema && ! self::delivery_log_table_ready() ) {
            return;
        }
        global $wpdb;
        if ( ! isset( $wpdb ) || empty( $wpdb->prefix ) ) {
            return;
        }

        $delivery_id = sanitize_text_field( $row['id'] ?? '' );
        if ( ! self::is_delivery_id( $delivery_id ) ) {
            return;
        }
        yatoon_db_replace( $wpdb->prefix . 'yatoon_delivery_log', array(
            'delivery_id'       => $delivery_id,
            'created_at'        => sanitize_text_field( $row['time'] ?? current_time( 'mysql' ) ),
            'last_attempt_at'   => sanitize_text_field( $row['last_attempt_at'] ?? $row['time'] ?? current_time( 'mysql' ) ),
            'channel'           => sanitize_key( $row['channel'] ?? 'email' ),
            'status'            => sanitize_key( $row['status'] ?? 'sent' ),
            'recipient'         => sanitize_text_field( $row['to'] ?? '' ),
            'subject'           => sanitize_text_field( $row['subject'] ?? '' ),
            'reason'            => sanitize_textarea_field( $row['reason'] ?? '' ),
            'booking_id'        => absint( $row['booking_id'] ?? 0 ) ?: null,
            'service_id'        => absint( $row['service_id'] ?? 0 ) ?: null,
            'template_type'     => sanitize_key( $row['template_type'] ?? '' ),
            'variables_missing' => sanitize_text_field( $row['variables_missing'] ?? '' ),
            'tracked'           => ! empty( $row['tracked'] ) ? 1 : 0,
            'retryable'         => ! empty( $row['retryable'] ) ? 1 : 0,
            'retry_count'       => absint( $row['retry_count'] ?? 0 ),
            'last_retry_at'     => sanitize_text_field( $row['last_retry_at'] ?? '' ) ?: null,
        ) );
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
    public function reschedule_for_booking( $booking ) {
        $data = (array) $booking;
        $id = absint( $data['id'] ?? ( $data['booking_id'] ?? 0 ) );
        if ( ! $id ) { return; }
        $current = self::get_booking( $id );
        if ( ! $current ) { return; }
        wp_clear_scheduled_hook( 'yatoon_send_reminder', array( $id ) );
        wp_clear_scheduled_hook( 'yatoon_send_review_request', array( $id ) );
        if ( ! yatoon_status_occupies_slot( $current->status ) || in_array( strtolower( (string) $current->status ), array( 'completed', 'no_show' ), true ) ) { return; }
        $this->schedule_for_booking( array_merge( (array) $current, array( 'booking_id' => $id ) ) );
    }

    public function schedule_for_booking( $booking ) {
        if ( empty( $booking['customer_email'] ) || empty( $booking['start_time'] ) ) {
            return;
        }

        $booking_id = $booking['booking_id'] ?? '';
        if ( empty( $booking_id ) ) {
            return;
        }

        // -- 1. Reminder -------------------------------------------------------
        if ( get_option( 'yatoon_reminder_enabled', '1' ) === '1' ) {
            $hours_before = intval( get_option( 'yatoon_reminder_hours_before', 24 ) );
            if ( $hours_before > 0 ) {
                $start_ts      = yatoon_local_datetime_timestamp( $booking['start_time'] );
                if ( false === $start_ts ) {
                    return;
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
                if ( false === $end_ts ) {
                    return;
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
        $table         = $wpdb->prefix . 'yatoon_bookings';
        $services_table = $wpdb->prefix . 'yatoon_services';
        $staff_table    = $wpdb->prefix . 'yatoon_staff';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ( is_numeric( $booking_id ) ) {
            return yatoon_db_get_row( $wpdb->prepare(
                "SELECT b.*,
                        CASE WHEN COALESCE(b.group_booking_id, '') <> '' THEN
                            (SELECT GROUP_CONCAT(DISTINCT grouped_service.name ORDER BY grouped_service.name SEPARATOR ', ')
                             FROM $table grouped_booking
                             LEFT JOIN $services_table grouped_service ON grouped_service.id = grouped_booking.service_id
                             WHERE grouped_booking.group_booking_id = b.group_booking_id)
                        ELSE s.name END AS service_name,
                        st.name AS staff_name
                 FROM $table b
                 LEFT JOIN $services_table s ON s.id = b.service_id
                 LEFT JOIN $staff_table st ON st.id = b.staff_id
                 WHERE b.id = %d LIMIT 1",
                absint( $booking_id )
            ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }

        return yatoon_db_get_row( $wpdb->prepare(
            "SELECT b.*, s.name AS service_name, st.name AS staff_name
             FROM $table b
             LEFT JOIN $services_table s ON s.id = b.service_id
             LEFT JOIN $staff_table st ON st.id = b.staff_id
             WHERE b.square_booking_id = %s LIMIT 1",
            sanitize_text_field( $booking_id )
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    // -------------------------------------------------------------------------
    // Shared: replace template variables
    // -------------------------------------------------------------------------

    /**
     * 4.11.0: the cancellation / no-show policy as plain text for emails.
     * Empty when the policy is switched off, so no email changes unless the
     * owner turned the policy on.
     */
    public static function policy_block() {
        if ( '1' !== (string) get_option( 'yatoon_policy_enabled', '0' ) ) {
            return '';
        }
        $text = trim( wp_strip_all_tags( (string) get_option( 'yatoon_policy_text', 'Please let us know as soon as possible if you need to cancel or reschedule. This helps us offer the time to another customer. At this time, we do not charge cancellation or no-show fees.' ) ) );
        if ( '' === $text ) {
            return '';
        }
        $title = trim( wp_strip_all_tags( (string) get_option( 'yatoon_policy_title', 'Cancellation & No-Show Policy' ) ) );
        return ( '' !== $title ? $title . "\n" : '' ) . $text;
    }

    /**
     * Put the policy into a confirmation or reminder email. A template with
     * {policy} places it itself; an older saved template without it gets the
     * policy added at the end, so turning the policy on is enough.
     */
    private static function apply_policy( $template, $body ) {
        $policy = self::policy_block();
        if ( '' === $policy ) {
            return false !== strpos( (string) $template, '{policy}' ) ? preg_replace( "/\n{3,}/", "\n\n", (string) $body ) : $body;
        }
        if ( false !== strpos( (string) $template, '{policy}' ) ) {
            return $body;
        }
        return rtrim( (string) $body ) . "\n\n" . $policy;
    }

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
            '{policy}'              => self::policy_block(),
            '{business_name}'       => get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ),
            '{business_phone}'      => get_option( 'yatoon_business_phone', get_option( 'yatoon_contact_phone', '' ) ) ?: '-',
            '{business_email}'      => get_option( 'yatoon_contact_email', get_option( 'admin_email' ) ),
            '{review_link}'         => get_option( 'yatoon_review_google_link', '' ),
            '{manage_link}'         => self::get_manage_link_for_booking( $booking ),
            '{booking_link}'        => class_exists( 'YATOON_Email_Layout' ) ? YATOON_Email_Layout::booking_url( absint( $booking_data['service_id'] ?? 0 ) ) : home_url( '/' ),
            '{rebook_link}'         => class_exists( 'YATOON_Intake' ) ? YATOON_Intake::rebook_url( $booking_data ) : home_url( '/' ),
            '{intake_link}'         => class_exists( 'YATOON_Intake' ) ? YATOON_Intake::email_url( (string) ( $booking_data['manage_token'] ?? '' ) ) : '',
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

    /** Render customer notifications with the configured email style and brand. */
    private function render_notification_email( $body, $heading, $force_branded = false ) {
        $style = get_option( 'yatoon_email_template_style', 'modern' );
        if ( $force_branded && 'plain' === $style ) {
            $style = 'modern';
        }
        $business_name = get_option( 'yatoon_business_name', get_bloginfo( 'name' ) );
        $primary_color = get_option( 'yatoon_primary_color', '#ec4899' );
        return YATOON_Email_Layout::render( $body, $style, $primary_color, $business_name, $heading );
    }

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
        if ( empty( $to ) ) {
            return;
        }

        if ( get_option( 'yatoon_send_confirmation_email', '1' ) !== '1' ) {
            return;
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
        if ( empty( $biz_website ) ) {
            $biz_website = home_url( '/' );
        }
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

        $intake_link = class_exists( 'YATOON_Intake' ) ? YATOON_Intake::email_url( (string) ( $booking_data['manage_token'] ?? '' ) ) : '';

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
            '{policy}'              => self::policy_block(),
            '{business_name}'       => $biz_name,
            '{business_phone}'      => $biz_phone,
            '{business_address}'    => $biz_address,
            '{business_website}'    => $biz_website,
            '{business_email}'      => get_option( 'yatoon_contact_email', get_option( 'admin_email' ) ),
            '{manage_link}'         => $manage_link,
            '{calendar_link}'       => $calendar_link,
            '{invoice_link}'        => $invoice_link,
            '{tax_summary}'         => $tax_summary,
            '{intake_link}'         => $intake_link,
            '{rebook_link}'         => class_exists( 'YATOON_Intake' ) ? YATOON_Intake::rebook_url( array( 'service_id' => $service ? $service->id : ( $booking_data['service_id'] ?? 0 ), 'staff_id' => $staff ? $staff->id : ( $booking_data['staff_id'] ?? 0 ), 'is_any_staff' => $booking_data['is_any_staff'] ?? 0 ) ) : '',
        );

        $subject = str_replace( array_keys( $vars ), array_values( $vars ), $subject );
        $body    = str_replace( array_keys( $vars ), array_values( $vars ), $template );
        $body    = self::apply_policy( $template, $body );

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
        if ( $intake_link && strpos( $template, '{intake_link}' ) === false ) {
            $supplemental[] = 'Complete your pre-visit form: ' . $intake_link;
        }
        if ( $supplemental ) {
            $body .= "\n\nSalon and appointment links:\n" . implode( "\n", $supplemental );
        }

        $style = get_option( 'yatoon_email_template_style', 'modern' );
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
        return YATOON_Email_Layout::confirmation( $body_text, $style, $primary_color, $business_name );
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

{policy}

We look forward to seeing you!
{business_name}
{business_address}
{business_phone}
{business_website}';
    }

    /**
     * Single event scheduled when the booking was created.
     *
     * 4.9.1: routed through the shared reminder sender so it cannot double up
     * with the catch-up scan, skips cancelled visits, and does nothing when a
     * reschedule moved the visit away from the time this event was set for.
     */
    public function handle_scheduled_reminder( $booking_id ) {
        if ( class_exists( 'YATOON_Cron' ) && method_exists( 'YATOON_Cron', 'send_reminder_for_booking' ) ) {
            YATOON_Cron::send_reminder_for_booking( absint( $booking_id ) );
            return;
        }
        $this->send_reminder_email( $booking_id );
    }

    /** Clear the "reminded" flag of a visit that moved, so its new time is reminded. */
    public static function reset_reminder_after_reschedule( $booking ) {
        global $wpdb;
        $booking_id = 0;
        if ( is_object( $booking ) ) {
            $booking_id = absint( $booking->id ?? ( $booking->booking_id ?? 0 ) );
        } elseif ( is_array( $booking ) ) {
            $booking_id = absint( $booking['id'] ?? ( $booking['booking_id'] ?? 0 ) );
        } else {
            $booking_id = absint( $booking );
        }
        if ( ! $booking_id ) {
            return;
        }
        $table = $wpdb->prefix . 'yatoon_bookings';
        $group = (string) yatoon_db_get_var( $wpdb->prepare( "SELECT group_booking_id FROM {$table} WHERE id = %d", $booking_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
        if ( '' !== $group ) {
            yatoon_db_query( $wpdb->prepare( "UPDATE {$table} SET reminder_sent = 0 WHERE group_booking_id = %s", $group ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
            return;
        }
        yatoon_db_update( $table, array( 'reminder_sent' => 0 ), array( 'id' => $booking_id ), array( '%d' ), array( '%d' ) );
    }

    public function send_reminder_email( $booking_id ) {
        if ( get_option( 'yatoon_reminder_enabled', '1' ) !== '1' ) {
            return false;
        }

        if ( is_array( $booking_id ) || is_object( $booking_id ) ) {
            $booking_id = absint( ( (array) $booking_id )['id'] ?? 0 );
        }
        $booking = $this->get_booking( $booking_id );
        if ( ! $booking || empty( $booking->customer_email ) ) {
            return false;
        }

        // Skip if already cancelled (any spelling the plugin or Square writes).
        if ( in_array( strtolower( (string) ( $booking->status ?? '' ) ), array( 'cancelled', 'canceled', 'cancelled_by_customer', 'cancelled_by_seller', 'canceled_by_customer', 'canceled_by_seller', 'declined', 'no_show', 'completed' ), true ) ) {
            return false;
        }

        $subject  = $this->replace_vars( get_option( 'yatoon_reminder_subject', 'Reminder: Your appointment at {business_name} on {date} at {time}' ), $booking );
        $template = get_option( 'yatoon_reminder_template', $this->default_reminder_template() );
        $body     = $this->replace_vars( $template, $booking );
        $body     = self::apply_policy( $template, $body );
        $body     = $this->render_notification_email( $body, __( 'Appointment reminder', 'yatoon-booking-system' ) );
        $headers  = array( 'Content-Type: text/html; charset=UTF-8' );

        return self::send_tracked_mail( $booking->customer_email, $subject, $body, $headers );
    }

    // -------------------------------------------------------------------------
    // Send review request email
    // -------------------------------------------------------------------------

    public function send_review_request_email( $booking_id, $manual = false ) {
        if ( ! $manual && get_option( 'yatoon_review_enabled', '1' ) !== '1' ) {
            return false;
        }

        $booking = $this->get_booking( $booking_id );
        if ( ! $booking || empty( $booking->customer_email ) ) {
            return false;
        }

        // 4.9.1: the scheduled event and the hourly scan both trigger this, and
        // neither checked what happened to the visit. A customer who cancelled,
        // or did not show up, was thanked for visiting and asked for a review,
        // and multi-service or group visits got one request per service row.
        global $wpdb;
        $review_rows = array( $booking );
        if ( ! empty( $booking->group_booking_id ) ) {
            $review_rows = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT id, status, review_requested FROM {$wpdb->prefix}yatoon_bookings WHERE group_booking_id = %s", (string) $booking->group_booking_id ) );
        }
        if ( ! $manual ) {
            $skip_statuses = array( 'cancelled', 'canceled', 'cancelled_by_customer', 'cancelled_by_seller', 'canceled_by_customer', 'canceled_by_seller', 'declined', 'no_show' );
            if ( in_array( strtolower( (string) ( $booking->status ?? '' ) ), $skip_statuses, true ) ) {
                return false;
            }
            foreach ( $review_rows as $review_row ) {
                if ( ! empty( $review_row->review_requested ) ) {
                    return false;
                }
            }
            // An event queued for the original time of a visit that was later
            // moved must not ask "how was it?" before the visit happens.
            try {
                $review_zone = ! empty( $booking->booking_timezone ) ? new DateTimeZone( (string) $booking->booking_timezone ) : yatoon_timezone();
                if ( ! empty( $booking->end_time ) && ( new DateTimeImmutable( (string) $booking->end_time, $review_zone ) )->getTimestamp() > time() ) {
                    return false;
                }
            } catch ( Exception $exception ) {
                unset( $exception );
            }
        }
        $review_ids = array_values( array_filter( array_map( 'absint', wp_list_pluck( $review_rows, 'id' ) ) ) );
        if ( $review_ids ) {
            $review_placeholders = implode( ',', array_fill( 0, count( $review_ids ), '%d' ) );
            yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_bookings SET review_requested = 1 WHERE id IN ({$review_placeholders})", ...$review_ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name and placeholder list.
        }

        $payload = $this->review_email_payload( $booking );

        $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        return self::send_tracked_mail(
            $booking->customer_email,
            $payload['subject'],
            $payload['html'],
            $headers,
            array(),
            '',
            array(
                'booking_id'        => absint( $booking->id ?? 0 ),
                'service_id'        => absint( $booking->service_id ?? 0 ),
                'template_type'     => 'review_request',
                'variables_missing' => $payload['missing_variables'],
            )
        );
    }

    /**
     * Save a corrected address for one booking and optionally send its review request.
     * The address change is retained even if the mail transport reports a failure.
     */
    public function ajax_update_booking_email_and_resend_review() {
        $nonce = sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) );
        if ( ! wp_verify_nonce( $nonce, 'yatoon_admin_nonce' ) && ! wp_verify_nonce( $nonce, 'yatoon_notifications_nonce' ) ) {
            wp_send_json_error( array( 'message' => __( 'Security check failed. Refresh the page and try again.', 'yatoon-booking-system' ) ), 403 );
        }
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) && ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ), 403 );
        }

        $booking_id = absint( $_POST['booking_id'] ?? 0 );
        $email      = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
        $send       = ! empty( $_POST['send_review'] );
        if ( ! $booking_id || ! is_email( $email ) ) {
            wp_send_json_error( array( 'message' => __( 'Enter a valid email address.', 'yatoon-booking-system' ) ), 400 );
        }

        $booking = self::get_booking( $booking_id );
        if ( ! $booking ) {
            wp_send_json_error( array( 'message' => __( 'Booking not found.', 'yatoon-booking-system' ) ), 404 );
        }

        global $wpdb;
        $where        = ! empty( $booking->group_booking_id )
            ? array( 'group_booking_id' => sanitize_text_field( $booking->group_booking_id ) )
            : array( 'id' => $booking_id );
        $where_format = ! empty( $booking->group_booking_id ) ? array( '%s' ) : array( '%d' );
        $updated      = yatoon_db_update(
            $wpdb->prefix . 'yatoon_bookings',
            array( 'customer_email' => $email ),
            $where,
            array( '%s' ),
            $where_format
        );
        if ( false === $updated ) {
            wp_send_json_error( array( 'message' => __( 'Could not save the email address.', 'yatoon-booking-system' ) ), 500 );
        }

        if ( ! $send ) {
            wp_send_json_success( array( 'message' => __( 'Booking email updated.', 'yatoon-booking-system' ) ) );
        }

        $sent = $this->send_review_request_email( $booking_id, true );
        if ( ! $sent ) {
            wp_send_json_error( array( 'message' => __( 'Email address saved, but the review invitation could not be sent. Check Delivery activity for details.', 'yatoon-booking-system' ) ) );
        }

        wp_send_json_success( array( 'message' => sprintf( /* translators: %s: email. */ __( 'Review invitation sent to %s.', 'yatoon-booking-system' ), $email ) ) );
    }

    /**
     * Build one review email for sending and for the administrator preview.
     *
     * A missing service is shown as a safe fallback rather than leaving a
     * broken sentence in a customer email. The preview exposes that condition
     * to the administrator before a template is sent.
     *
     * @param object|array $booking Booking row, including joined names.
     * @return array{subject:string,body:string,html:string,warnings:array,missing_variables:array}
     */
    public function review_email_payload( $booking ) {
        $booking_data = is_object( $booking ) ? get_object_vars( $booking ) : (array) $booking;
        $warnings     = array();
        $missing_variables = array();
        if ( empty( $booking_data['service_name'] ) ) {
            $booking_data['service_name'] = __( 'your appointment', 'yatoon-booking-system' );
            $missing_variables[] = 'service_name';
            $warnings[] = __( 'This booking has no linked service name. The email uses “your appointment” instead.', 'yatoon-booking-system' );
        }
        if ( empty( $booking_data['customer_first_name'] ) && empty( $booking_data['customer_name'] ) ) {
            $warnings[] = __( 'This booking has no customer name.', 'yatoon-booking-system' );
        }

        $subject  = $this->replace_vars( get_option( 'yatoon_review_subject', __( 'How was your visit to {business_name}?', 'yatoon-booking-system' ) ), $booking_data );
        $template = $this->get_review_template();
        $body     = $this->replace_vars( $template, $booking_data );
        if ( preg_match_all( '/\{[a-z_]+\}/i', $subject . "\n" . $body, $matches ) ) {
            $missing_variables = array_merge( $missing_variables, array_map( static function ( $variable ) {
                return trim( $variable, '{}' );
            }, $matches[0] ) );
            $warnings[] = sprintf(
                /* translators: %s: unresolved placeholder list. */
                __( 'Unresolved template variable(s): %s.', 'yatoon-booking-system' ),
                implode( ', ', array_unique( $matches[0] ) )
            );
        }

        $review_link = get_option( 'yatoon_review_google_link', '' );
        if ( $review_link && false === strpos( $template, '{review_link}' ) ) {
            $body .= "\n\nShare your feedback on Google: {$review_link}";
        } elseif ( ! $review_link ) {
            $warnings[] = __( 'No Google review link is configured, so the email has no feedback button.', 'yatoon-booking-system' );
        }
        if ( false === strpos( $template, '{booking_link}' ) && false === strpos( $template, '{rebook_link}' ) ) {
            // 4.9.0: the same service with the same professional, ready to book.
            $booking_link = class_exists( 'YATOON_Intake' ) ? YATOON_Intake::rebook_url( $booking_data ) : YATOON_Email_Layout::booking_url( absint( $booking_data['service_id'] ?? 0 ) );
            if ( $booking_link && false === strpos( $body, $booking_link ) ) {
                $body .= "\n\nBook your next visit: {$booking_link}";
            }
        }

        return array(
            'subject'  => $subject,
            'body'     => $body,
            'html'     => $this->render_notification_email( $body, __( 'How was your visit?', 'yatoon-booking-system' ), true ),
            'warnings' => $warnings,
            'missing_variables' => array_values( array_unique( $missing_variables ) ),
        );
    }

    /**
     * Return recent bookings with service and staff names for template checks.
     *
     * @return array
     */
    public static function review_preview_bookings( $limit = 30 ) {
        global $wpdb;
        $limit = min( 100, max( 1, absint( $limit ) ) );
        return yatoon_db_get_results( $wpdb->prepare(
            "SELECT b.id, b.customer_name, b.start_time, s.name AS service_name, st.name AS staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = b.service_id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st ON st.id = b.staff_id
             ORDER BY b.id DESC LIMIT %d",
            $limit
        ) );
    }

    /** Search all non-cancelled bookings and return one representative booking per customer. */
    public function ajax_search_review_customers() {
        check_ajax_referer( 'yatoon_notifications_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ), 403 );
        }

        $query = isset( $_POST['query'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['query'] ) ) ) : '';
        $query = substr( $query, 0, 100 );
        if ( strlen( $query ) < 2 ) {
            wp_send_json_success( array( 'customers' => array() ) );
        }

        global $wpdb;
        $like      = '%' . $wpdb->esc_like( $query ) . '%';
        $customers = array();
        $seen      = array();
        $offset    = 0;
        do {
            $rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT b.id AS booking_id, b.customer_name, b.customer_email, b.customer_phone,
                        b.start_time
                 FROM {$wpdb->prefix}yatoon_bookings b
                 WHERE LEFT(LOWER(b.status),6) <> 'cancel'
                   AND (b.customer_name LIKE %s OR b.customer_email LIKE %s OR b.customer_phone LIKE %s)
                 ORDER BY b.start_time DESC, b.id DESC
                 LIMIT %d OFFSET %d",
                $like,
                $like,
                $like,
                500,
                $offset
            ) );

            foreach ( (array) $rows as $row ) {
                $name         = trim( (string) ( $row->customer_name ?? '' ) );
                $email        = sanitize_email( $row->customer_email ?? '' );
                $phone        = trim( (string) ( $row->customer_phone ?? '' ) );
                $phone_digits = preg_replace( '/\D+/', '', $phone );
                $identity     = $phone_digits ? 'phone:' . $phone_digits . '|name:' . strtolower( $name ) : ( $email ? 'email:' . strtolower( $email ) : 'name:' . strtolower( $name ) );
                if ( isset( $seen[ $identity ] ) ) {
                    continue;
                }
                $seen[ $identity ] = true;
                $customers[] = array(
                    'booking_id' => absint( $row->booking_id ),
                    'name'       => $name,
                    'email'      => $email,
                    'phone'      => $phone,
                    'start_time' => sanitize_text_field( $row->start_time ?? '' ),
                );
                if ( count( $customers ) >= 30 ) {
                    break 2;
                }
            }
            $offset += 500;
        } while ( count( (array) $rows ) === 500 && $offset < 10000 );

        wp_send_json_success( array( 'customers' => $customers ) );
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
Manage appointment: {manage_link}

{policy}

We look forward to seeing you!

- {business_name}';
    }

    public function default_review_template() {
        return 'Hi {customer_first_name},

Thank you for visiting {business_name}!

We hope you enjoyed your {service_name} on {date}. If you have a moment, we would appreciate your honest feedback. It helps us improve and helps other clients know what to expect.

If you would like to share your experience on Google, you can use the button below.

Thank you for your time.

- {business_name}';
    }

    /**
     * Return the review template without replacing a store's custom wording.
     * Sites that still have the previous built-in default get the calmer copy.
     */
    public function get_review_template() {
        $saved = get_option( 'yatoon_review_template', null );
        if ( null === $saved || $saved === $this->legacy_review_template() ) {
            return $this->default_review_template();
        }

        return $saved;
    }

    private function legacy_review_template() {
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
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error();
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
            'yatoon_rating_enabled'        => 'sanitize_text_field',
            'yatoon_rating_hours_after'    => 'absint',
            'yatoon_rating_auto_approve'   => 'sanitize_text_field',
            'yatoon_rating_alert'          => 'sanitize_text_field',
            'yatoon_rating_subject'        => 'sanitize_text_field',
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
                if ( in_array( $key, array( 'yatoon_reminder_enabled', 'yatoon_review_enabled', 'yatoon_rating_enabled', 'yatoon_rating_auto_approve', 'yatoon_rating_alert', 'yatoon_no_show_followup_enabled' ), true ) ) {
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
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error();
        }

        $fake = $this->fake_booking();
        $subject  = $this->replace_vars( get_option( 'yatoon_reminder_subject', 'Reminder: Your appointment at {business_name} on {date} at {time}' ), $fake );
        $template = get_option( 'yatoon_reminder_template', $this->default_reminder_template() );
        $body     = $this->replace_vars( $template, $fake );
        $body     = self::apply_policy( $template, $body );
        $body     = $this->render_notification_email( $body, __( 'Appointment reminder', 'yatoon-booking-system' ) );
        $headers  = array( 'Content-Type: text/html; charset=UTF-8' );
        $to       = get_option( 'admin_email' );

        $sent = self::send_tracked_mail( $to, '[TEST] ' . $subject, $body, $headers );
        if ( $sent ) {
            wp_send_json_success( array( 'message' => sprintf( /* translators: %s is the recipient email address. */ __( 'Test reminder sent to %s', 'yatoon-booking-system' ), $to ) ) );
        } else {
            wp_send_json_error( array( 'message' => __( 'Failed to send. Check your WordPress mail settings.', 'yatoon-booking-system' ) ) );
        }
    }

    public function ajax_test_review() {
        check_ajax_referer( 'yatoon_notifications_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error();
        }

        $fake = $this->fake_booking();
        $payload = $this->review_email_payload( $fake );
        $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        $to      = get_option( 'admin_email' );

        $sent = self::send_tracked_mail( $to, '[TEST] ' . $payload['subject'], $payload['html'], $headers );
        if ( $sent ) {
            wp_send_json_success( array( 'message' => sprintf( /* translators: %s is the recipient email address. */ __( 'Test review request sent to %s', 'yatoon-booking-system' ), $to ) ) );
        } else {
            wp_send_json_error( array( 'message' => __( 'Failed to send. Check your WordPress mail settings.', 'yatoon-booking-system' ) ) );
        }
    }

    /**
     * Render the configured review email with a real, recent booking.
     */
    public function ajax_preview_review() {
        check_ajax_referer( 'yatoon_notifications_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ), 403 );
        }

        $booking_id = absint( $_POST['booking_id'] ?? 0 );
        $booking    = $booking_id ? self::get_booking( $booking_id ) : null;
        if ( ! $booking ) {
            wp_send_json_error( array( 'message' => __( 'Choose a valid booking to preview this email.', 'yatoon-booking-system' ) ), 404 );
        }

        $payload = $this->review_email_payload( $booking );
        wp_send_json_success( array(
            'subject'  => $payload['subject'],
            'html'     => $payload['html'],
            'warnings' => $payload['warnings'],
        ) );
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

    /** Restore a Square contact independently of notification preferences. */
    public static function sync_square_client_profile( $booking, $country_code = '1' ) {
        global $wpdb;
        $booking = (array) $booking;
        $phone = YATOON_Phone::match_key( $booking['customer_phone'] ?? '', $country_code );
        if ( ! $phone ) {
            return 'review';
        }
        $email = strtolower( sanitize_email( $booking['customer_email'] ?? '' ) );
        $name = sanitize_text_field( $booking['customer_name'] ?? '' );
        $privacy_lock = YATOON_Reliability::lock( 'backup-privacy' );
        if ( is_wp_error( $privacy_lock ) ) {
            return $privacy_lock;
        }
        $lock = YATOON_Reliability::lock( 'loyalty-balances' );
        if ( is_wp_error( $lock ) ) {
            YATOON_Reliability::unlock( $privacy_lock );
            return $lock;
        }
        try {
            $customer_id = (string) ( $booking['square_customer_id'] ?? '' );
            $erased = (array) get_option( 'yatoon_loyalty_erased_customers', array() );
            if ( $customer_id && isset( $erased[ hash_hmac( 'sha256', $customer_id, wp_salt( 'auth' ) ) ] ) ) {
                return 'review';
            }
            $table = $wpdb->prefix . 'yatoon_clients';
            $clients = YATOON_Client_Merge::find_clients( array( 'customer_name', 'customer_email', 'customer_phone' ), static function () { return true; }, 0, 1000,
                array( 'phones' => array( $phone ), 'emails' => array( $email ), 'country' => $country_code ) );
            if ( null === $clients ) {
                return new WP_Error( 'client_read', __( 'Customer profiles could not be checked.', 'yatoon-booking-system' ) );
            }
            $phones = array();
            $emails = array();
            foreach ( $clients as $client ) {
                if ( YATOON_Phone::match_key( $client['customer_phone'], $country_code ) === $phone ) {
                    $phones[] = $client;
                }
                if ( $email && strtolower( trim( (string) $client['customer_email'] ) ) === $email ) {
                    $emails[] = $client;
                }
            }
            if ( count( $phones ) > 1 || count( $emails ) > 1 || ( $phones && $emails && (int) $phones[0]['id'] !== (int) $emails[0]['id'] ) ) {
                return 'review';
            }
            $existing = $phones[0] ?? ( $emails[0] ?? null );
            if ( $existing ) {
                // A unique email may fill a missing phone, but cannot reassign another phone.
                if ( ! $phones && trim( (string) $existing['customer_phone'] ) !== '' ) {
                    return 'review';
                }
                if ( $email && trim( (string) $existing['customer_email'] ) !== '' && strtolower( trim( (string) $existing['customer_email'] ) ) !== $email ) {
                    return 'review';
                }
                $data = array();
                if ( '' === trim( (string) $existing['customer_phone'] ) ) {
                    $data['customer_phone'] = $phone;
                }
                if ( $name && '' === trim( (string) $existing['customer_name'] ) ) {
                    $data['customer_name'] = $name;
                }
                if ( $email && '' === trim( (string) $existing['customer_email'] ) ) {
                    $data['customer_email'] = $email;
                }
                if ( ! $data ) {
                    return 'unchanged';
                }
                if ( false === yatoon_db_update( $table, $data, array( 'id' => (int) $existing['id'] ) ) ) {
                    return new WP_Error( 'client_update', __( 'A customer profile could not be updated.', 'yatoon-booking-system' ) );
                }
                return 'updated';
            }
            if ( ! yatoon_db_insert( $table, array( 'customer_name' => $name ?: __( 'Square customer', 'yatoon-booking-system' ), 'customer_email' => $email, 'customer_phone' => $phone ) ) ) {
                return new WP_Error( 'client_insert', __( 'A customer profile could not be restored.', 'yatoon-booking-system' ) );
            }
            return 'created';
        } finally {
            YATOON_Reliability::unlock( $lock );
            YATOON_Reliability::unlock( $privacy_lock );
        }
    }

    public function upsert_client( $booking ) {
        global $wpdb;

        $phone = is_object($booking) ? ( $booking->customer_phone ?? '' ) : ( $booking['customer_phone'] ?? '' );
        $email = is_object($booking) ? ( $booking->customer_email ?? '' ) : ( $booking['customer_email'] ?? '' );
        $name  = is_object($booking) ? ( $booking->customer_name  ?? '' ) : ( $booking['customer_name']  ?? '' );

        if ( empty($phone) && empty($email) ) {
            return;
        }

        $table = $wpdb->prefix . 'yatoon_clients';

        $existing_id = yatoon_resolve_client_id( $email, $phone );
        $existing = $existing_id ? yatoon_db_get_row( $wpdb->prepare( "SELECT id,customer_name,customer_phone,customer_email FROM {$table} WHERE id=%d", $existing_id ) ) : null;
        if ( $existing ) {
            $update = array();
            if ( $name  && empty($existing->customer_name) ) {
                $update['customer_name']  = $name;
            }
            if ( $phone && empty($existing->customer_phone) ) {
                $update['customer_phone'] = $phone;
            }
            if ( $email && empty($existing->customer_email) ) {
                $update['customer_email'] = $email;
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
        if ( empty( $email ) ) {
            return false;
        }

        $subject  = $this->replace_vars( get_option( 'yatoon_cancel_subject', 'Your appointment at {business_name} has been cancelled' ), $booking );
        $template = get_option( 'yatoon_cancel_template', $this->default_cancel_template() );
        $body     = $this->replace_vars( $template, $booking );
        if ( false === strpos( $template, '{booking_link}' ) ) {
            $booking_data = is_object( $booking ) ? get_object_vars( $booking ) : (array) $booking;
            $booking_url = YATOON_Email_Layout::booking_url( absint( $booking_data['service_id'] ?? 0 ) );
            $body .= "\n\nBook an appointment: {$booking_url}";
        }
        $body = $this->render_notification_email( $body, __( 'Your appointment has been cancelled', 'yatoon-booking-system' ) );
        $headers  = array( 'Content-Type: text/html; charset=UTF-8' );
        return self::send_tracked_mail( $email, $subject, $body, $headers );
    }

    // -------------------------------------------------------------------------
    // Send reschedule notification email
    // -------------------------------------------------------------------------

    public function send_reschedule_email( $booking ) {
        $email = is_object($booking) ? ( $booking->customer_email ?? '' ) : ( $booking['customer_email'] ?? '' );
        if ( empty( $email ) ) {
            return false;
        }

        $subject  = $this->replace_vars( get_option( 'yatoon_reschedule_subject', 'Your appointment at {business_name} has been rescheduled' ), $booking );
        $template = get_option( 'yatoon_reschedule_template', $this->default_reschedule_template() );
        $body     = $this->replace_vars( $template, $booking );
        $body = $this->render_notification_email( $body, __( 'Your appointment has been rescheduled', 'yatoon-booking-system' ) );
        $headers  = array( 'Content-Type: text/html; charset=UTF-8' );
        return self::send_tracked_mail( $email, $subject, $body, $headers );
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

Would you like to book another visit?
{booking_link}

If you have any questions, please contact us:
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
        if ( get_option( 'yatoon_no_show_followup_enabled', '1' ) !== '1' ) {
            return;
        }

        $hours_after = max( 0, intval( get_option( 'yatoon_no_show_followup_hours_after', 1 ) ) );
        $send_ts = time() + ( $hours_after * HOUR_IN_SECONDS );

        if ( ! wp_next_scheduled( 'yatoon_send_no_show_followup', array( $booking_id ) ) ) {
            wp_schedule_single_event( $send_ts, 'yatoon_send_no_show_followup', array( $booking_id ) );
        }
    }

    public function send_no_show_followup_email( $booking_id ) {
        if ( get_option( 'yatoon_no_show_followup_enabled', '1' ) !== '1' ) {
            return false;
        }

        $booking = $this->get_booking( $booking_id );
        if ( ! $booking || empty( $booking->customer_email ) ) {
            return false;
        }
        if ( ! in_array( $booking->status ?? '', array( 'no_show', 'NO_SHOW' ), true ) ) {
            return false;
        }

        $subject  = $this->replace_vars( get_option( 'yatoon_no_show_followup_subject', 'We missed you at {business_name}' ), $booking );
        $template = get_option( 'yatoon_no_show_followup_template', $this->default_no_show_followup_template() );
        $body     = $this->replace_vars( $template, $booking );
        $body = $this->render_notification_email( $body, __( 'We missed you', 'yatoon-booking-system' ) );
        $headers  = array( 'Content-Type: text/html; charset=UTF-8' );
        return self::send_tracked_mail( $booking->customer_email, $subject, $body, $headers );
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
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error();
        }
        $fake = $this->fake_booking();
        $sent = $this->send_cancel_email( $fake );
        $to   = get_option( 'admin_email' );
        if ( $sent ) {
            wp_send_json_success( array( 'message' => sprintf( /* translators: %s is the recipient email address. */ __( 'Test cancel email sent to %s', 'yatoon-booking-system' ), $to ) ) );
        } else {
            wp_send_json_error(   array( 'message' => __( 'Failed to send. Check WordPress mail settings.', 'yatoon-booking-system' ) ) );
        }
    }

    public function ajax_test_reschedule_email() {
        check_ajax_referer( 'yatoon_notifications_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error();
        }
        $fake = $this->fake_booking();
        $sent = $this->send_reschedule_email( $fake );
        $to   = get_option( 'admin_email' );
        if ( $sent ) {
            wp_send_json_success( array( 'message' => sprintf( /* translators: %s is the recipient email address. */ __( 'Test reschedule email sent to %s', 'yatoon-booking-system' ), $to ) ) );
        } else {
            wp_send_json_error(   array( 'message' => __( 'Failed to send. Check WordPress mail settings.', 'yatoon-booking-system' ) ) );
        }
    }

    public function ajax_test_no_show_email() {
        check_ajax_referer( 'yatoon_notifications_nonce', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error();
        }
        $fake = $this->fake_booking();
        $fake->status = 'no_show';
        $subject  = $this->replace_vars( get_option( 'yatoon_no_show_followup_subject', 'We missed you at {business_name}' ), $fake );
        $template = get_option( 'yatoon_no_show_followup_template', $this->default_no_show_followup_template() );
        $body     = $this->replace_vars( $template, $fake );
        $body     = $this->render_notification_email( $body, __( 'We missed you', 'yatoon-booking-system' ) );
        $to       = get_option( 'admin_email' );
        $sent     = self::send_tracked_mail( $to, '[TEST] ' . $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ) );
        if ( $sent ) {
            wp_send_json_success( array( 'message' => sprintf( /* translators: %s is the recipient email address. */ __( 'Test no-show follow-up sent to %s', 'yatoon-booking-system' ), $to ) ) );
        } else {
            wp_send_json_error(   array( 'message' => __( 'Failed to send. Check WordPress mail settings.', 'yatoon-booking-system' ) ) );
        }
    }
}
