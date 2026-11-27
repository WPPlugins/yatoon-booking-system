<?php
/**
 * Small durable queue for non-critical booking work.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Job_Queue {
    public static function init() {
        self::install_schema();
        add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
        add_action( 'yatoon_process_jobs', array( __CLASS__, 'process' ) );
        add_action( 'yatoon_process_jobs_now', array( __CLASS__, 'process' ) );
        add_action( 'admin_post_yatoon_retry_job', array( __CLASS__, 'retry_job' ) );
        add_action( 'admin_post_yatoon_retry_notification_job', array( __CLASS__, 'retry_notification_job' ) );
        if ( 'five-minutes-v1' !== get_option( 'yatoon_job_queue_schedule_revision', '' ) ) {
            wp_clear_scheduled_hook( 'yatoon_process_jobs' );
            update_option( 'yatoon_job_queue_schedule_revision', 'five-minutes-v1', false );
        }
        if ( ! wp_next_scheduled( 'yatoon_process_jobs' ) ) {
            wp_schedule_event( time() + 300, 'yatoon_five_minutes', 'yatoon_process_jobs' );
        }
    }

    public static function cron_schedules( $schedules ) {
        $schedules['yatoon_five_minutes'] = array( 'interval' => 5 * MINUTE_IN_SECONDS, 'display' => ( did_action( 'init' ) ? __( 'Every five minutes', 'yatoon-booking-system' ) : 'Every five minutes' ) );
        return $schedules;
    }

    public static function install_schema() {
        global $wpdb;
        if ( get_option( 'yatoon_job_queue_schema', '' ) === YATOON_DB_VERSION ) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        dbDelta( "CREATE TABLE {$wpdb->prefix}yatoon_jobs (
            id bigint(20) NOT NULL AUTO_INCREMENT,
            job_type varchar(60) NOT NULL,
            payload longtext NOT NULL,
            status varchar(20) DEFAULT 'pending',
            attempts int(11) DEFAULT 0,
            available_at datetime NOT NULL,
            locked_at datetime DEFAULT NULL,
            completed_at datetime DEFAULT NULL,
            last_error text DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            updated_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY status_available (status,available_at),
            KEY job_type (job_type)
        ) {$charset};" );
        if ( YATOON_Schema_Verifier::tables_exist( array( 'yatoon_jobs' ) ) ) {
            update_option( 'yatoon_job_queue_schema', YATOON_DB_VERSION, false );
        }
    }

    /** Read existing queue state without executing or rescheduling work. */
    public static function notification_status() {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) total, MIN(available_at) oldest FROM {$wpdb->prefix}yatoon_jobs WHERE job_type=%s AND status IN ('pending','retry','running','failed') GROUP BY status", 'booking_notifications' ), ARRAY_A );
        $status = array( 'waiting' => 0, 'running' => 0, 'failed' => 0, 'delayed' => false, 'read_error' => (bool) $wpdb->last_error, 'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
        if ( $status['read_error'] ) {
            return $status;
        }
        foreach ( (array) $rows as $row ) {
            if ( in_array( $row['status'], array( 'pending', 'retry' ), true ) ) {
                $status['waiting'] += (int) $row['total'];
                if ( strtotime( $row['oldest'] . ' UTC' ) < time() - 5 * MINUTE_IN_SECONDS ) {
                    $status['delayed'] = true;
                }
            } else {
                $status[ $row['status'] ] += (int) $row['total'];
            }
        }
        return $status;
    }

    public static function enqueue( $job_type, array $payload, $delay_seconds = 0 ) {
        global $wpdb;
        $inserted = yatoon_db_insert(
            $wpdb->prefix . 'yatoon_jobs',
            array(
                'job_type' => sanitize_key( $job_type ),
                'payload' => wp_json_encode( $payload ),
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => gmdate( 'Y-m-d H:i:s', time() + max( 0, absint( $delay_seconds ) ) ),
                'created_at' => current_time( 'mysql', true ),
                'updated_at' => current_time( 'mysql', true ),
            ),
            array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
        );
        if ( $inserted && ! wp_next_scheduled( 'yatoon_process_jobs_now' ) ) {
            wp_schedule_single_event( time() + 5, 'yatoon_process_jobs_now' );
        }
        return $inserted ? (int) $wpdb->insert_id : 0;
    }

    public static function process( $limit = 10 ) {
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_jobs';
        // A worker can stop after a provider accepted a message. Keep this
        // outcome for review instead of automatically sending a second copy.
        yatoon_db_query( $wpdb->prepare(
            "UPDATE {$table} SET status='failed', last_error=%s, updated_at=UTC_TIMESTAMP() WHERE status='running' AND job_type=%s AND locked_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table identifier; all variable values are bound.
            '[delivery_uncertain] ' . __( 'Delivery outcome is unknown because the worker stopped. Check delivery history before choosing to retry in Automation.', 'yatoon-booking-system' ),
            'automation_action'
        ) );
        yatoon_db_query(
            "UPDATE {$table} SET status='retry', available_at=UTC_TIMESTAMP(), last_error='Recovered stale worker lock'
             WHERE status='running' AND locked_at < UTC_TIMESTAMP() - INTERVAL 15 MINUTE"
        );
        yatoon_db_query(
            "DELETE FROM {$table} WHERE status='completed' AND completed_at < UTC_TIMESTAMP() - INTERVAL 30 DAY"
        );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $jobs = yatoon_db_get_results( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE status IN ('pending','retry') AND available_at <= UTC_TIMESTAMP()
             ORDER BY id ASC LIMIT %d",
            max( 1, absint( $limit ) )
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        foreach ( $jobs as $job ) {
            $claimed = yatoon_db_query( $wpdb->prepare(
                "UPDATE {$table} SET status='running', locked_at=UTC_TIMESTAMP(), attempts=attempts+1
                 WHERE id=%d AND status IN ('pending','retry')",
                $job->id
            ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( ! $claimed ) {
                continue;
            }
            try {
                $payload = json_decode( $job->payload, true ) ?: array();
                $outcome = self::dispatch( $job->job_type, $payload );
                if ( is_array( $outcome ) && isset( $outcome['outcome'], $outcome['message'] ) ) {
                    $payload['outcome'] = sanitize_key( $outcome['outcome'] );
                    $payload['outcome_message'] = sanitize_text_field( $outcome['message'] );
                    yatoon_db_update( $table, array( 'payload' => wp_json_encode( $payload ) ), array( 'id' => $job->id ), array( '%s' ), array( '%d' ) );
                }
                yatoon_db_update(
                    $table,
                    array( 'status' => 'completed', 'completed_at' => current_time( 'mysql', true ), 'updated_at' => current_time( 'mysql', true ), 'last_error' => null ),
                    array( 'id' => $job->id ),
                    array( '%s', '%s', '%s', '%s' ),
                    array( '%d' )
                );
            } catch ( Throwable $error ) {
                $attempts = (int) $job->attempts + 1;
                $retry = $attempts < 4;
                yatoon_db_update(
                    $table,
                    array(
                        'status' => $retry ? 'retry' : 'failed',
                        'available_at' => gmdate( 'Y-m-d H:i:s', time() + min( HOUR_IN_SECONDS, 60 * ( 2 ** $attempts ) ) ),
                        'last_error' => sanitize_textarea_field( $error->getMessage() ),
                        'updated_at' => current_time( 'mysql', true ),
                    ),
                    array( 'id' => $job->id ),
                    array( '%s', '%s', '%s', '%s' ),
                    array( '%d' )
                );
            }
        }
    }

    private static function dispatch( $job_type, array $payload ) {
        if ( 'automation_action' === $job_type ) {
            // A downgrade or expired Pro access must preserve pending work;
            // an unregistered action hook would silently complete the job.
            if ( ! class_exists( 'YATOON_Automations' ) ) {
                throw new RuntimeException( __( 'Automation requires Pro access. Restore access before retrying this job.', 'yatoon-booking-system' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Caught by process(), sanitized into last_error and escaped at the admin view.
            }
            return YATOON_Automations::run_queued_action( $payload );
        }
        if ( 'booking_notifications' === $job_type ) {
            self::send_booking_notifications( absint( $payload['booking_id'] ?? 0 ) );
            return;
        }
        if ( 'workflow_action' === $job_type && class_exists( 'YATOON_Operations' ) ) {
            YATOON_Operations::execute_workflow_job( $payload );
            return;
        }
        if ( 'google_calendar_event' === $job_type ) {
            self::create_google_calendar_event( absint( $payload['booking_id'] ?? 0 ) );
            return;
        }
        do_action( 'yatoon_run_job_' . sanitize_key( $job_type ), $payload );
    }

    private static function send_booking_notifications( $booking_id ) {
        if ( is_callable( array( 'YATOON_Ajax', 'send_queued_booking_notifications' ) ) ) {
            YATOON_Ajax::send_queued_booking_notifications( $booking_id );
            return;
        }
        global $wpdb;
        $booking = yatoon_db_get_row( $wpdb->prepare(
            "SELECT b.*, s.name service_name, s.duration_minutes, st.name staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id=b.service_id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st ON st.id=b.staff_id
             WHERE b.id=%d",
            $booking_id
        ) );
        if ( ! $booking ) {
            throw new RuntimeException( __( 'Booking no longer exists.', 'yatoon-booking-system' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This plain-text job error is stored after sanitization and escaped by the Operations UI.
        }
        $business = get_option( 'yatoon_business_name', get_bloginfo( 'name' ) );
        $manage_url = ! empty( $booking->manage_token ) && class_exists( 'Yatoon_Manage_Booking' )
            ? Yatoon_Manage_Booking::get_manage_url( $booking->manage_token )
            : '';
        $subject = sprintf( /* translators: %s: business name. */ __( 'Appointment confirmed - %s', 'yatoon-booking-system' ), $business );
        $message = sprintf(
            /* translators: 1: customer name, 2: service name, 3: staff name, 4: start time, 5: total price, 6: manage url, 7: business */ __( "Hi %1\$s,\n\nYour appointment is confirmed.\n\nService: %2\$s\nStaff: %3\$s\nTime: %4\$s\nTotal: %5\$s\n%6\$s\n\n%7\$s", 'yatoon-booking-system' ),
            $booking->customer_name,
            $booking->service_name ?: __( 'Service', 'yatoon-booking-system' ),
            $booking->staff_name ?: __( 'Any available staff', 'yatoon-booking-system' ),
            yatoon_format_local( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $booking->start_time ),
            YATOON_Tax::format_money( (float) $booking->total_price ),
            $manage_url ? sprintf( /* translators: %s: manage url. */ __( 'Manage appointment: %s', 'yatoon-booking-system' ), $manage_url ) : '',
            $business
        );
        if ( get_option( 'yatoon_send_confirmation_email', '1' ) === '1' && is_email( $booking->customer_email ) ) {
            self::send_tracked_notification_mail( $booking->customer_email, $subject, $message );
        }
        $admin_email = yatoon_owner_alert_email();
        if ( get_option( 'yatoon_email_notify_admin', '1' ) === '1' && is_email( $admin_email ) ) {
            self::send_tracked_notification_mail( $admin_email, 'New booking #' . $booking_id, $message );
        }
        $booking_data = (array) $booking;
        $service = (object) array( 'name' => $booking->service_name, 'duration_minutes' => $booking->duration_minutes );
        $staff = (object) array( 'name' => $booking->staff_name );
        if ( class_exists( 'YATOON_Twilio' ) ) {
            YATOON_Twilio::send_customer_confirmation( $booking_data, $service, $staff );
            YATOON_Twilio::send_admin_alert( $booking_data, $service, $staff );
        }
        if ( class_exists( 'YATOON_WhatsApp' ) ) {
            YATOON_WhatsApp::send_customer_confirmation( $booking_data, $service, $staff );
            YATOON_WhatsApp::send_admin_alert( $booking_data, $service, $staff );
        }
        if ( class_exists( 'YATOON_PWA' ) ) {
            YATOON_PWA::send_push_to_admins( array(
                'title' => 'New Booking',
                'body' => $booking->customer_name . ' - ' . $booking->service_name,
                'url' => admin_url( 'admin.php?page=sbs-bookings' ),
                'booking_id' => $booking_id,
            ) );
        }
    }

    private static function send_tracked_notification_mail( $to, $subject, $message, $headers = array() ) {
        if ( class_exists( 'YATOON_Notifications' ) ) {
            return YATOON_Notifications::send_tracked_mail( $to, $subject, $message, $headers );
        }
        return wp_mail( $to, $subject, $message, $headers );
    }

    private static function create_google_calendar_event( $booking_id ) {
        if ( ! class_exists( 'YATOON_Google_Calendar' ) || ! YATOON_Google_Calendar::is_enabled() ) {
            return;
        }
        if ( ! YATOON_Google_Calendar::ensure_booking_event( $booking_id ) ) {
            throw new RuntimeException( __( 'Google Calendar did not return an event ID.', 'yatoon-booking-system' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This plain-text job error is stored after sanitization and escaped by the Operations UI.
        }
    }

    public static function retry_job() {
        if ( ! YATOON_Access::owner() ) {
            wp_die( esc_html__( 'Permission denied.', 'yatoon-booking-system' ) );
        }
        check_admin_referer( 'yatoon_retry_job' );
        global $wpdb;
        // A stale Retry link must not requeue completed work or steal a live
        // worker's claim. Check and update together, as in notification retries.
        $table = $wpdb->prefix . 'yatoon_jobs';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Internal table identifier.
        yatoon_db_query( $wpdb->prepare(
            "UPDATE {$table}
             SET status='retry', attempts=0, available_at=UTC_TIMESTAMP(),
                 locked_at=NULL, completed_at=NULL, last_error=NULL, updated_at=UTC_TIMESTAMP()
             WHERE id=%d AND status IN ('failed','retry')
               AND (job_type<>'automation_action' OR last_error IS NULL OR last_error NOT LIKE %s)",
            absint( $_GET['job_id'] ?? 0 ),
            $wpdb->esc_like( '[delivery_uncertain]' ) . '%'
        ) );
        $fallback = admin_url( 'admin.php?page=yatoon-operations&tab=reliability&yatoon_notice=ran' );
        $referer  = wp_get_referer();
        wp_safe_redirect( $referer ? $referer : $fallback );
        exit;
    }

    /**
     * Requeue one failed booking-notification job from the Notifications page.
     *
     * This is intentionally separate from the general operations retry endpoint:
     * notification settings managers may recover notification work, but do not
    * gain access to arbitrary background jobs.
     */
    public static function retry_notification_job() {
        $can_manage_notifications = class_exists( 'YATOON_Access' )
            ? YATOON_Access::can( 'yatoon_manage_settings' )
            : current_user_can( 'manage_options' );
        if ( ! $can_manage_notifications ) {
            wp_die( esc_html__( 'Permission denied.', 'yatoon-booking-system' ) );
        }

        check_admin_referer( 'yatoon_retry_notification_job' );

        $delivery_id = isset( $_POST['delivery_id'] ) ? sanitize_text_field( wp_unslash( $_POST['delivery_id'] ) ) : '';
        if ( $delivery_id ) {
            if ( ! class_exists( 'YATOON_Notifications' ) && class_exists( 'YATOON_Feature_Modules' ) ) {
                YATOON_Feature_Modules::ensure_loaded( 'notifications' );
            }
            if ( ! class_exists( 'YATOON_Notifications' ) ) {
                self::redirect_notification_retry( 'retry_unavailable' );
            }
            $result = YATOON_Notifications::retry_delivery( $delivery_id );
            self::redirect_notification_retry( is_wp_error( $result ) ? $result->get_error_code() : 'retry_sent' );
        }

        $job_id = isset( $_POST['job_id'] ) ? absint( wp_unslash( $_POST['job_id'] ) ) : 0;
        if ( ! $job_id ) {
            self::redirect_notification_retry( 'retry_missing' );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_jobs';

        // Only requeue a notification job that is still waiting or failed. The
        // predicate prevents a second click from racing a worker that already
        // claimed the job, which could otherwise send a duplicate notification.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is internal and cannot be parameterized by wpdb::prepare().
        $updated = yatoon_db_query(
            $wpdb->prepare(
                "UPDATE {$table}
                 SET status = 'retry', attempts = 0, available_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
                 WHERE id = %d AND job_type = %s AND status IN ('retry', 'failed')",
                $job_id,
                'booking_notifications'
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        self::redirect_notification_retry( $updated ? 'retry_queued' : 'retry_unavailable' );
    }

    /**
     * Return to the only UI that can invoke the notification-specific retry.
     *
     * @param string $notice Notice key.
     */
    private static function redirect_notification_retry( $notice ) {
        wp_safe_redirect(
            add_query_arg(
                'yatoon_notification_notice',
                sanitize_key( $notice ),
                admin_url( 'admin.php?page=sbs-notifications' )
            )
        );
        exit;
    }
}
