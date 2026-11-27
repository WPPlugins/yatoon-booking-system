<?php
/**
 * Setup wizard, onboarding notices and first-run helpers.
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

trait YATOON_Admin_Onboarding {

    /** Return the short-lived proof that the selected external provider exposed a real slot. */
    private function external_availability_is_verified( $platform ) {
        return 'ready' === get_transient( 'yatoon_external_availability_verified_' . sanitize_key( $platform ) );
    }

    /**
     * Ask the selected provider for at least one real future slot.
     *
     * This runs only when the owner presses the check button in onboarding. The
     * result is cached briefly so dashboard rendering never makes a remote API
     * request and no second availability model is created.
     */
    private function verify_external_availability( $platform ) {
        global $wpdb;

        if ( ! function_exists( 'yatoon_is_pro' ) || ! yatoon_is_pro() ) {
            return new WP_Error( 'platform_pro' );
        }

        $platform = sanitize_key( $platform );
        if ( 'square' === $platform ) {
            $pairs = yatoon_db_get_results(
                "SELECT DISTINCT st.square_id AS staff_external_id, so.square_id AS service_external_id
                 FROM {$wpdb->prefix}yatoon_staff_services ss
                 INNER JOIN {$wpdb->prefix}yatoon_staff st ON st.id=ss.staff_id AND st.is_active=1 AND st.is_bookable=1
                 INNER JOIN {$wpdb->prefix}yatoon_services sv ON sv.id=ss.service_id AND sv.is_active=1
                 INNER JOIN {$wpdb->prefix}yatoon_service_options so ON so.service_id=sv.id
                 WHERE st.square_id<>'' AND so.square_id<>''
                   AND st.square_id NOT LIKE 'local-%' AND st.square_id NOT LIKE 'manual_%' LIMIT 3"
            );
            if ( ! $pairs ) {
                return new WP_Error( 'external_sync' );
            }

            $start = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
            $end   = $start->modify( '+14 days' );
            $api   = new YATOON_Square_API();
            foreach ( $pairs as $pair ) {
                try {
                    $response = $api->search_availability( $pair->service_external_id, $start->format( DATE_ATOM ), $end->format( DATE_ATOM ), $pair->staff_external_id );
                } catch ( Throwable $error ) {
                    return new WP_Error( 'external_availability' );
                }
                if ( ! is_wp_error( $response ) && ! empty( $response['availabilities'] ) ) {
                    set_transient( 'yatoon_external_availability_verified_square', 'ready', 12 * HOUR_IN_SECONDS );
                    return true;
                }
            }
            return new WP_Error( 'external_availability' );
        }

        if ( 'vagaro' === $platform ) {
            $pairs = yatoon_db_get_results(
                "SELECT DISTINCT st.square_id AS staff_external_id, sv.square_id AS service_external_id
                 FROM {$wpdb->prefix}yatoon_staff_services ss
                 INNER JOIN {$wpdb->prefix}yatoon_staff st ON st.id=ss.staff_id AND st.is_active=1 AND st.is_bookable=1
                 INNER JOIN {$wpdb->prefix}yatoon_services sv ON sv.id=ss.service_id AND sv.is_active=1
                 WHERE st.square_id<>'' AND sv.square_id<>''
                   AND st.square_id NOT LIKE 'local-%' AND st.square_id NOT LIKE 'manual_%'
                   AND sv.square_id NOT LIKE 'local-%' AND sv.square_id NOT LIKE 'manual_%' LIMIT 3"
            );
            if ( ! $pairs ) {
                return new WP_Error( 'external_sync' );
            }

            $timezone = function_exists( 'yatoon_timezone' ) ? yatoon_timezone( null, 'vagaro' ) : wp_timezone();
            $today    = new DateTimeImmutable( 'today', $timezone );
            $api      = new YATOON_Vagaro_API();
            foreach ( $pairs as $pair ) {
                for ( $offset = 0; $offset < 14; $offset++ ) {
                    try {
                        $response = $api->get_availability( $pair->service_external_id, $pair->staff_external_id, $today->modify( "+{$offset} days" )->format( 'Y-m-d' ) );
                    } catch ( Throwable $error ) {
                        return new WP_Error( 'external_availability' );
                    }
                    if ( is_wp_error( $response ) ) {
                        return new WP_Error( 'external_availability' );
                    }
                    if ( ! empty( $response['slots'] ) ) {
                        set_transient( 'yatoon_external_availability_verified_vagaro', 'ready', 12 * HOUR_IN_SECONDS );
                        return true;
                    }
                }
            }
            return new WP_Error( 'external_availability' );
        }

        return new WP_Error( 'external_platform' );
    }

    /** Return the real configuration state used by onboarding and the dashboard. */
    private function get_onboarding_state() {
        global $wpdb;
        $platform = sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) );
        if ( ! in_array( $platform, array( 'local', 'square', 'vagaro' ), true ) ) {
            $platform = 'local';
        }
        $service_count = (int) yatoon_db_get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_services WHERE is_active=1" );
        $staff_count   = (int) yatoon_db_get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_staff WHERE is_active=1 AND is_bookable=1" );
        $assigned_count = (int) yatoon_db_get_var(
            "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_staff_services ss
             INNER JOIN {$wpdb->prefix}yatoon_staff st ON st.id=ss.staff_id AND st.is_active=1 AND st.is_bookable=1
             INNER JOIN {$wpdb->prefix}yatoon_services sv ON sv.id=ss.service_id AND sv.is_active=1"
        );
        if ( 'local' !== $platform ) {
            $service_count = (int) yatoon_db_get_var(
                "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_services
                 WHERE is_active=1 AND square_id<>'' AND square_id NOT LIKE 'local-%' AND square_id NOT LIKE 'manual_%'"
            );
            $staff_count = (int) yatoon_db_get_var(
                "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_staff
                 WHERE is_active=1 AND is_bookable=1 AND square_id<>'' AND square_id NOT LIKE 'local-%' AND square_id NOT LIKE 'manual_%'"
            );
            $assigned_count = (int) yatoon_db_get_var(
                "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_staff_services ss
                 INNER JOIN {$wpdb->prefix}yatoon_staff st ON st.id=ss.staff_id AND st.is_active=1 AND st.is_bookable=1
                 INNER JOIN {$wpdb->prefix}yatoon_services sv ON sv.id=ss.service_id AND sv.is_active=1
                 WHERE st.square_id<>'' AND sv.square_id<>''
                   AND st.square_id NOT LIKE 'local-%' AND st.square_id NOT LIKE 'manual_%'
                   AND sv.square_id NOT LIKE 'local-%' AND sv.square_id NOT LIKE 'manual_%'"
            );
        }
        $availability_ready   = false;
        $availability_checked = false;
        $platform_ready     = true;
        if ( 'local' === $platform ) {
            $availability_ready = (bool) yatoon_db_get_var( $wpdb->prepare(
                "SELECT s.id FROM {$wpdb->prefix}yatoon_schedules s
                 INNER JOIN {$wpdb->prefix}yatoon_staff st ON st.id=s.owner_id AND st.is_active=1 AND st.is_bookable=1
                 INNER JOIN {$wpdb->prefix}yatoon_staff_services ss ON ss.staff_id=st.id
                 INNER JOIN {$wpdb->prefix}yatoon_services sv ON sv.id=ss.service_id AND sv.is_active=1
                 WHERE s.owner_type=%s AND s.schedule_type=%s AND s.is_available=1
                   AND s.start_time IS NOT NULL AND s.end_time IS NOT NULL LIMIT 1",
                YATOON_Schedule_Repository::OWNER_STAFF,
                YATOON_Schedule_Repository::TYPE_WEEKLY
            ) );
        } elseif ( 'square' === $platform ) {
            $platform_ready = function_exists( 'yatoon_is_pro' ) && yatoon_is_pro()
                && '' !== trim( (string) YATOON_Crypto::get_option( 'yatoon_square_access_token', '' ) )
                && '' !== trim( (string) get_option( 'yatoon_square_location_id', '' ) );
            $availability_checked = $this->external_availability_is_verified( 'square' );
            $availability_ready   = $platform_ready && $assigned_count > 0 && $availability_checked;
        } else {
            $platform_ready = function_exists( 'yatoon_is_pro' ) && yatoon_is_pro()
                && class_exists( 'YATOON_Vagaro_API' ) && YATOON_Vagaro_API::is_configured();
            $availability_checked = $this->external_availability_is_verified( 'vagaro' );
            $availability_ready   = $platform_ready && $assigned_count > 0 && $availability_checked;
        }
        $page_id    = absint( get_option( 'yatoon_booking_page_id', 0 ) );
        $page_ready = $page_id && 'page' === get_post_type( $page_id ) && 'publish' === get_post_status( $page_id ) && has_shortcode( (string) get_post_field( 'post_content', $page_id ), 'yatoon_booking' );
        $configured = $service_count > 0 && $staff_count > 0 && $assigned_count > 0 && $availability_ready && $page_ready && $platform_ready;
        $milestones = (array) get_option( 'yatoon_onboarding_milestones', array() );
        $booking_tested = ! empty( $milestones['first_test_booking'] ) || ! empty( $milestones['first_real_booking'] );
        $notification_test = (array) get_option( 'yatoon_onboarding_notification_test', array() );
        $notification_user = get_userdata( absint( $notification_test['user_id'] ?? 0 ) );
        $notification_ready = ! empty( $notification_test['confirmed_at'] ) && $notification_user
            && $notification_user->user_email === ( $notification_test['email'] ?? '' )
            && '1' === get_option( 'yatoon_send_confirmation_email', '1' );
        $ready = $configured && $booking_tested && $notification_ready;
        return compact( 'platform', 'service_count', 'staff_count', 'assigned_count', 'availability_ready', 'availability_checked', 'platform_ready', 'page_id', 'page_ready', 'configured', 'booking_tested', 'notification_ready', 'ready' );
    }

    /** Navigation reflects saved configuration, never just visited or skipped steps. */
    private function get_onboarding_progress( $state ) {
        $complete = array(
            1 => '' !== trim( (string) get_option( 'yatoon_business_name', '' ) ),
            2 => $state['staff_count'] > 0,
            3 => $state['service_count'] > 0 && $state['assigned_count'] > 0,
            4 => (bool) $state['availability_ready'],
            5 => (bool) $state['page_ready'],
            6 => (bool) $state['ready'],
        );
        $next = 6;
        foreach ( $complete as $step => $done ) {
            if ( ! $done ) {
                $next = $step;
                break;
            }
        }
        return array( 'complete' => $complete, 'count' => count( array_filter( $complete ) ), 'next' => $next );
    }

    /** Send a test only to the signed-in owner; delivery requires their confirmation. */
    public function handle_notification_test() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_die( esc_html__( 'You are not allowed to manage booking settings.', 'yatoon-booking-system' ) );
        }
        check_admin_referer( 'yatoon_notification_test' );
        $user = wp_get_current_user();
        $test = (array) get_option( 'yatoon_onboarding_notification_test', array() );
        $confirm = isset( $_POST['confirm_received'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['confirm_received'] ) );
        if ( $confirm && ! empty( $test['sent_at'] ) && (int) ( $test['user_id'] ?? 0 ) === (int) $user->ID && ( $test['email'] ?? '' ) === $user->user_email ) {
            $test['confirmed_at'] = time();
            update_option( 'yatoon_onboarding_notification_test', $test, false );
        } elseif ( ! $confirm && is_email( $user->user_email ) ) {
            if ( ! class_exists( 'YATOON_Notifications' ) && class_exists( 'YATOON_Feature_Modules' ) ) {
                YATOON_Feature_Modules::ensure_loaded( 'notifications' );
            }
            if ( ! class_exists( 'YATOON_Notifications' ) ) {
                wp_die( esc_html__( 'Enable notifications before sending a test.', 'yatoon-booking-system' ) );
            }
            $subject = __( 'Yatoon booking notification test', 'yatoon-booking-system' );
            $body = '<p>' . esc_html__( 'Your booking notification test has arrived. Return to Yatoon setup and confirm receipt before sharing your booking page.', 'yatoon-booking-system' ) . '</p>';
            $sent = YATOON_Notifications::send_tracked_mail( $user->user_email, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8' ), array(), '', array( 'template_type' => 'onboarding_test' ) );
            update_option( 'yatoon_onboarding_notification_test', array( 'user_id' => (int) $user->ID, 'email' => $user->user_email, 'sent_at' => $sent ? time() : 0, 'confirmed_at' => 0 ), false );
        }
        wp_safe_redirect( $this->wizard_url( 6 ) );
        exit;
    }

    public function maybe_render_setup_notice() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            return;
        }

        if ( ! class_exists( 'YATOON_App_Shell' ) || ! YATOON_App_Shell::is_booking_admin_page() ) {
            return;
        }

        // 4.9.1: an effective UTC clock is almost never a salon's real time
        // zone; it is the WordPress default nobody changed.
        if ( current_user_can( 'manage_options' ) && 'yatoon-setup-wizard' !== sanitize_key( (string) wp_unslash( $_GET['page'] ?? '' ) ) && function_exists( 'yatoon_timezone' ) && in_array( yatoon_timezone()->getName(), array( 'UTC', '+00:00' ), true ) && '' === (string) get_option( 'timezone_string', '' ) ) {
            echo '<div class="notice notice-warning yatoon-keep-notice"><p><strong>' . esc_html__( 'Set your time zone', 'yatoon-booking-system' ) . '</strong> ' . esc_html__( 'This site is using UTC. Choose your city so customers see the right times today, and reminders and calendar invites arrive at the right hour.', 'yatoon-booking-system' ) . '</p><p><a class="button button-primary" href="' . esc_url( admin_url( 'options-general.php#timezone_string' ) ) . '">' . esc_html__( 'Choose time zone', 'yatoon-booking-system' ) . '</a></p></div>';
        }

        $state = $this->get_onboarding_state();
        if ( '1' === get_option( 'yatoon_wizard_done', '0' ) || $state['ready'] ) {
            return;
        }

        echo '<div class="notice notice-info yatoon-keep-notice"><p><strong>' . esc_html__( 'Complete your booking setup', 'yatoon-booking-system' ) . '</strong> ' . esc_html__( 'Finish the essentials customers need to book a real appointment.', 'yatoon-booking-system' ) . '</p><p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=yatoon-setup-wizard' ) ) . '">' . esc_html__( 'Continue setup', 'yatoon-booking-system' ) . '</a></p></div>';
    }

    /**
     * Toggle one of the small set of boolean "Included Add-ons" switches
     * on the Add-ons page (v3.5.0). Whitelisted on purpose — this endpoint
     * must never be able to write an arbitrary option name.
     */
    public function ajax_toggle_addon_setting() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');

        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $allowed = array(
            'yatoon_auto_sync_enabled',
            'yatoon_pwa_enabled',
        );

        $option = isset($_POST['option']) ? sanitize_key( wp_unslash( $_POST['option'] ) ) : '';
        $value  = isset($_POST['value']) && $_POST['value'] === '1' ? '1' : '0';

        if (!in_array($option, $allowed, true)) {
            wp_send_json_error(__( 'Unknown option', 'yatoon-booking-system' ));
        }

        update_option($option, $value);
        wp_send_json_success(array('option' => $option, 'value' => $value));
    }

    private function ensure_shortcode_page( $option_key, $title, $shortcode, $selected_page_id = 0 ) {
        $page_id = absint( $selected_page_id );
        if ( !$page_id ) {
            $saved_page_id = absint( get_option( $option_key, 0 ) );
            if ( $saved_page_id && 'page' === get_post_type( $saved_page_id ) ) {
                $page_id = $saved_page_id;
            }
        }
        if ( !$page_id ) {
            // Look for any existing page that already carries this shortcode
            // before creating a new one. Without this, running the wizard's
            // "create pages" step -- "Also create customer self-service
            // pages" is checked by default -- on a site that already has one
            // (e.g. the customer portal page YATOON_Activator::
            // ensure_customer_portal_page() creates unconditionally on every
            // activation, before anyone even opens the wizard) silently
            // creates a duplicate "My Appointments" page and re-points every
            // customer-facing portal link at the new one via yatoon_portal_url,
            // orphaning the original. Mirrors the same DB search
            // ensure_customer_portal_page() already does for the same reason.
            global $wpdb;
            $bare = trim( $shortcode, '[]' );
            $like = '%' . $wpdb->esc_like( '[' . $bare ) . '%';
            $found_id = absint( yatoon_db_get_var( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type='page' AND post_status NOT IN ('trash','auto-draft') AND post_content LIKE %s ORDER BY ID ASC LIMIT 1",
                $like
            ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            if ( $found_id ) {
                $page_id = $found_id;
            }
        }
        if ( $page_id ) {
            $page = get_post( $page_id );
            if ( !$page || 'page' !== $page->post_type ) {
                $page_id = 0;
            } elseif ( !has_shortcode( $page->post_content, trim( $shortcode, '[]' ) ) ) {
                wp_update_post( array( 'ID' => $page_id, 'post_content' => rtrim( $page->post_content ) . "\n\n" . $shortcode ) );
            }
        }
        if ( !$page_id ) {
            $page_id = wp_insert_post( array( 'post_title' => $title, 'post_content' => $shortcode, 'post_status' => 'publish', 'post_type' => 'page' ), true );
            if ( is_wp_error( $page_id ) ) {
                return 0;
            }
        }
        update_option( $option_key, absint( $page_id ) );
        return absint( $page_id );
    }

    private function record_onboarding_milestone_step( $milestone ) {
        yatoon_record_onboarding_milestone( $milestone );
    }

    public function show_wizard_notice() {
        if ( '1' === get_option( 'yatoon_wizard_dismissed', '0' ) || '1' === get_option( 'yatoon_wizard_done', '0' ) ) {
            return;
        }
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            return;
        }
        if ( $this->get_onboarding_state()['ready'] ) {
            return;
        }
        if ( class_exists( 'YATOON_App_Shell' ) && YATOON_App_Shell::is_booking_admin_page() ) {
            return;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || ! in_array( (string) $screen->id, array( 'dashboard', 'plugins', 'plugins-network' ), true ) ) {
            return;
        }
        echo '<div class="notice notice-info" style="border-left-color:#7c3aed;padding:12px 16px;display:flex;align-items:center;gap:14px;">';
        echo '<div><strong>' . esc_html__( 'Welcome to Yatoon Booking', 'yatoon-booking-system' ) . '</strong><br><span>' . esc_html__( 'Let’s get your online booking ready in just a few steps.', 'yatoon-booking-system' ) . '</span></div>';
        echo '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=yatoon-setup-wizard' ) ) . '">' . esc_html__( 'Start setup', 'yatoon-booking-system' ) . '</a>';
        echo '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=yatoon_dismiss_wizard' ), 'yatoon_dismiss_wizard' ) ) . '" style="margin-left:auto;color:#64748b;text-decoration:none;font-size:20px;" aria-label="' . esc_attr__( 'Dismiss setup notice', 'yatoon-booking-system' ) . '">&times;</a></div>';
    }

    private function wizard_url( $step, $staff_id = 0, $error = '' ) {
        $args = array( 'page' => 'yatoon-setup-wizard', 'wizard_step' => max( 1, min( 6, absint( $step ) ) ) );
        if ( $staff_id ) {
            $args['wizard_staff'] = absint( $staff_id );
        }
        if ( $error ) {
            $args['setup_error'] = sanitize_key( $error );
        }
        return add_query_arg( $args, admin_url( 'admin.php' ) );
    }

    private function create_onboarding_services() {
        global $wpdb;
        $names     = isset( $_POST['yatoon_service_name'] ) && is_array( $_POST['yatoon_service_name'] ) ? wp_unslash( $_POST['yatoon_service_name'] ) : array();
        $prices    = isset( $_POST['yatoon_service_price'] ) && is_array( $_POST['yatoon_service_price'] ) ? wp_unslash( $_POST['yatoon_service_price'] ) : array();
        $durations = isset( $_POST['yatoon_service_duration'] ) && is_array( $_POST['yatoon_service_duration'] ) ? wp_unslash( $_POST['yatoon_service_duration'] ) : array();
        $rows      = array();
        foreach ( array_slice( $names, 0, 3, true ) as $index => $raw_name ) {
            if ( ! is_scalar( $raw_name ) ) {
                continue;
            }
            $raw_duration = isset( $durations[ $index ] ) && is_scalar( $durations[ $index ] ) ? $durations[ $index ] : 45;
            $raw_price    = isset( $prices[ $index ] ) && is_scalar( $prices[ $index ] ) ? $prices[ $index ] : '0';
            $name = sanitize_text_field( (string) $raw_name );
            if ( '' === $name ) {
                continue;
            }
            $duration = max( 5, min( 480, absint( $raw_duration ) ) );
            $price    = max( 0, min( 99999999.99, (float) str_replace( ',', '.', sanitize_text_field( (string) $raw_price ) ) ) );
            $rows[]   = array( 'name' => $name, 'duration' => $duration, 'price' => $price );
        }
        if ( ! $rows ) {
            return new WP_Error( 'service_required' );
        }

        $table       = $wpdb->prefix . 'yatoon_services';
        $max_order   = (int) yatoon_db_get_var( "SELECT MAX(sort_order) FROM {$table}" );
        $service_ids = array();
        $created_ids = array();
        foreach ( $rows as $offset => $row ) {
            // 4.9.1: going Back and pressing Continue again, or double-clicking,
            // used to create the same service twice. Reuse an active service that
            // already has this name, length and price.
            $same = (int) yatoon_db_get_var( $wpdb->prepare(
                "SELECT id FROM {$table} WHERE is_active=1 AND LOWER(name)=LOWER(%s) AND duration_minutes=%d AND price=%f ORDER BY id ASC LIMIT 1",
                $row['name'],
                $row['duration'],
                $row['price']
            ) );
            if ( $same ) {
                if ( ! in_array( $same, $service_ids, true ) ) {
                    $service_ids[] = $same;
                }
                continue;
            }
            $inserted = yatoon_db_insert(
                $table,
                array(
                    'square_id'         => 'local-onboarding-' . str_replace( '-', '', wp_generate_uuid4() ),
                    'name'              => $row['name'],
                    'description'       => '',
                    'duration_minutes'  => $row['duration'],
                    'price'             => $row['price'],
                    'category'          => '',
                    'is_active'         => 1,
                    'allow_staff_select'=> 1,
                    'sort_order'        => $max_order + $offset + 1,
                    'created_at'        => current_time( 'mysql' ),
                    'updated_at'        => current_time( 'mysql' ),
                ),
                array( '%s', '%s', '%s', '%d', '%f', '%s', '%d', '%d', '%d', '%s', '%s' )
            );
            if ( false === $inserted ) {
                foreach ( $created_ids as $service_id ) {
                    yatoon_db_delete( $table, array( 'id' => $service_id ), array( '%d' ) );
                }
                return new WP_Error( 'service_save_failed' );
            }
            $service_ids[] = (int) $wpdb->insert_id;
            $created_ids[] = (int) $wpdb->insert_id;
        }
        return $service_ids;
    }

    private function assign_onboarding_services( $staff_id, $service_ids ) {
        global $wpdb;
        foreach ( array_filter( $service_ids ) as $service_id ) {
            $exists = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_staff_services WHERE staff_id = %d AND service_id = %d LIMIT 1", $staff_id, $service_id ) );
            if ( ! $exists ) {
                $linked = yatoon_db_insert( $wpdb->prefix . 'yatoon_staff_services', array( 'staff_id' => $staff_id, 'service_id' => $service_id ), array( '%d', '%d' ) );
                if ( false === $linked ) {
                    return false;
                }
            }
        }
        return true;
    }

    public function handle_wizard_save() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_die( esc_html__( 'You are not allowed to manage booking settings.', 'yatoon-booking-system' ) );
        }
        check_admin_referer( 'yatoon_wizard_save', 'yatoon_wizard_nonce' );
        $raw_step = isset( $_POST['wizard_step'] ) && is_scalar( $_POST['wizard_step'] ) ? wp_unslash( $_POST['wizard_step'] ) : 1;
        $step = max( 1, min( 6, absint( $raw_step ) ) );
        $raw_staff_id = isset( $_POST['wizard_staff'] ) && is_scalar( $_POST['wizard_staff'] ) ? wp_unslash( $_POST['wizard_staff'] ) : 0;
        $staff_id = absint( $raw_staff_id );
        $skip = !empty( $_POST['skip_step'] );
        if ( $skip ) {
            if ( $step >= 5 ) {
                update_option( 'yatoon_wizard_done', '1' );
            }
            wp_safe_redirect( $this->wizard_url( min( 6, $step + 1 ), $staff_id ) );
            exit;
        }
        if ( 1 === $step ) {
            $raw_business_name = isset( $_POST['yatoon_business_name'] ) && is_scalar( $_POST['yatoon_business_name'] ) ? wp_unslash( $_POST['yatoon_business_name'] ) : '';
            $business_name = sanitize_text_field( (string) $raw_business_name );
            if ( '' === $business_name ) {
                wp_safe_redirect( admin_url( 'admin.php?page=yatoon-setup-wizard&wizard_step=1&setup_error=business_name' ) );
                exit;
            }
            $platform = sanitize_key( (string) wp_unslash( $_POST['yatoon_active_platform'] ?? 'local' ) );
            if ( ! in_array( $platform, array( 'local', 'square', 'vagaro' ), true ) ) {
                $platform = 'local';
            }
            if ( 'local' !== $platform && ( ! function_exists( 'yatoon_is_pro' ) || ! yatoon_is_pro() ) ) {
                wp_safe_redirect( $this->wizard_url( 1, 0, 'platform_pro' ) );
                exit;
            }
            if ( YATOON_Access::owner() && isset( $_POST['yatoon_site_timezone'] ) && is_scalar( $_POST['yatoon_site_timezone'] ) ) {
                // 4.9.1: WordPress installs default to UTC and the wizard never
                // asked, so a salon in Chicago offered "today" by London's clock
                // and calendar invites landed hours off. Same rules as
                // Settings > General.
                $site_timezone = sanitize_text_field( (string) wp_unslash( $_POST['yatoon_site_timezone'] ) );
                if ( in_array( $site_timezone, timezone_identifiers_list(), true ) ) {
                    // Like Settings > General: a city leaves gmt_offset alone;
                    // WordPress derives the offset from the city.
                    update_option( 'timezone_string', $site_timezone );
                } elseif ( preg_match( '/^UTC([+-]\d{1,2}(?:\.\d+)?)?$/', $site_timezone, $offset_match ) ) {
                    update_option( 'timezone_string', '' );
                    update_option( 'gmt_offset', isset( $offset_match[1] ) ? (float) $offset_match[1] : 0 );
                }
            }
            if ( class_exists( 'YATOON_Admin_Language' ) && isset( $_POST['yatoon_admin_locale'] ) && is_scalar( $_POST['yatoon_admin_locale'] ) ) {
                YATOON_Admin_Language::set_for_user( get_current_user_id(), sanitize_text_field( (string) wp_unslash( $_POST['yatoon_admin_locale'] ) ) );
            }
            $previous_platform = sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) );
            update_option( 'yatoon_business_name', $business_name );
            update_option( 'yatoon_active_platform', $platform );
            update_option( 'yatoon_platform', $platform );
            if ( $previous_platform !== $platform ) {
                delete_transient( 'yatoon_external_availability_verified_square' );
                delete_transient( 'yatoon_external_availability_verified_vagaro' );
            }
            update_option( 'yatoon_wizard_dismissed', '0' );
            $this->record_onboarding_milestone_step( 'business_saved' );
            wp_safe_redirect( $this->wizard_url( 2 ) );
            exit;
        }

        global $wpdb;
        $platform = sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) );
        if ( 'local' === $platform && in_array( $step, array( 3, 4 ), true ) ) {
            if ( $staff_id ) {
                $staff_id = (int) yatoon_db_get_var( $wpdb->prepare(
                    "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE id=%d AND is_active=1 AND is_bookable=1 LIMIT 1",
                    $staff_id
                ) );
                if ( ! $staff_id ) {
                    wp_safe_redirect( $this->wizard_url( 2, 0, 'booking_data' ) );
                    exit;
                }
            } else {
                $staff_id = (int) yatoon_db_get_var( "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order,id LIMIT 1" );
                if ( ! $staff_id ) {
                    wp_safe_redirect( $this->wizard_url( 2, 0, 'booking_data' ) );
                    exit;
                }
            }
        }
        if ( 2 === $step ) {
            if ( 'local' !== $platform ) {
                wp_safe_redirect( $this->wizard_url( 3 ) );
                exit;
            }
            $staff_id = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE id=%d AND is_active=1 AND is_bookable=1", $staff_id ) );
            if ( ! $staff_id ) {
                $mode = sanitize_key( (string) wp_unslash( $_POST['team_choice'] ?? 'just_me' ) );
                $name = 'just_me' === $mode ? sanitize_text_field( wp_get_current_user()->display_name ) : sanitize_text_field( (string) wp_unslash( $_POST['staff_name'] ?? '' ) );
                if ( '' === $name ) {
                    $name = sanitize_text_field( (string) get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ) );
                }
                $created = yatoon_db_insert( $wpdb->prefix . 'yatoon_staff', array(
                    'square_id' => 'local-onboarding-' . str_replace( '-', '', wp_generate_uuid4() ),
                    'name' => $name, 'email' => sanitize_email( get_option( 'admin_email', '' ) ), 'calendar_color' => '#7c3aed',
                    'is_bookable' => 1, 'is_active' => 1, 'sort_order' => 1,
                ), array( '%s', '%s', '%s', '%s', '%d', '%d', '%d' ) );
                if ( false === $created ) {
                    wp_safe_redirect( $this->wizard_url( 2, 0, 'team_save' ) );
                    exit;
                }
                $staff_id = (int) $wpdb->insert_id;
            }
            $this->record_onboarding_milestone_step( 'team_saved' );
            wp_safe_redirect( $this->wizard_url( 3, $staff_id ) );
            exit;
        }

        if ( 3 === $step ) {
            if ( 'local' !== $platform ) {
                wp_safe_redirect( $this->wizard_url( 4 ) );
                exit;
            }
            $new_service_ids = array();
            $submitted_names = array();
            foreach ( (array) wp_unslash( $_POST['yatoon_service_name'] ?? array() ) as $submitted_name ) {
                if ( is_scalar( $submitted_name ) && '' !== trim( (string) $submitted_name ) ) {
                    $submitted_names[] = trim( (string) $submitted_name );
                }
            }
            if ( $submitted_names ) {
                $new_service_ids = $this->create_onboarding_services();
                if ( is_wp_error( $new_service_ids ) ) {
                    wp_safe_redirect( $this->wizard_url( 3, $staff_id, $new_service_ids->get_error_code() ) );
                    exit;
                }
            }
            $active_service_ids = array_map( 'absint', (array) yatoon_db_get_col( "SELECT id FROM {$wpdb->prefix}yatoon_services WHERE is_active=1" ) );
            $selected_service_ids = array();
            foreach ( (array) wp_unslash( $_POST['existing_service_ids'] ?? array() ) as $raw_service_id ) {
                if ( is_scalar( $raw_service_id ) ) {
                    $selected_service_ids[] = absint( $raw_service_id );
                }
            }
            $selected_service_ids = array_values( array_intersect( array_unique( $selected_service_ids ), $active_service_ids ) );
            $service_ids = array_values( array_unique( array_merge( $selected_service_ids, (array) $new_service_ids ) ) );
            if ( ! $service_ids || ! $staff_id || ! $this->assign_onboarding_services( $staff_id, $service_ids ) ) {
                wp_safe_redirect( $this->wizard_url( 3, $staff_id, 'booking_data' ) );
                exit;
            }
            $this->record_onboarding_milestone_step( 'services_saved' );
            wp_safe_redirect( $this->wizard_url( 4, $staff_id ) );
            exit;
        }

        if ( 4 === $step ) {
            if ( 'local' !== $platform ) {
                delete_transient( 'yatoon_external_availability_verified_' . $platform );
                $verified = $this->verify_external_availability( $platform );
                if ( is_wp_error( $verified ) ) {
                    wp_safe_redirect( $this->wizard_url( 4, 0, $verified->get_error_code() ) );
                    exit;
                }
                $this->record_onboarding_milestone_step( 'availability_verified' );
                wp_safe_redirect( $this->wizard_url( 5 ) );
                exit;
            }
            $days  = array();
            foreach ( (array) wp_unslash( $_POST['available_days'] ?? array() ) as $raw_day ) {
                if ( is_scalar( $raw_day ) ) {
                    $days[] = sanitize_key( (string) $raw_day );
                }
            }
            $days = array_values( array_intersect( array_unique( $days ), array( 'mon','tue','wed','thu','fri','sat','sun' ) ) );
            $start = sanitize_text_field( (string) wp_unslash( $_POST['availability_start'] ?? '' ) );
            $end   = sanitize_text_field( (string) wp_unslash( $_POST['availability_end'] ?? '' ) );
            if ( ! $staff_id || ! $days || ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $start ) || ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $end ) || $start >= $end ) {
                wp_safe_redirect( $this->wizard_url( 4, $staff_id, 'availability' ) );
                exit;
            }
            $hours = array();
            foreach ( array( 'mon','tue','wed','thu','fri','sat','sun' ) as $day ) {
                $hours[ $day ] = array( 'open' => in_array( $day, $days, true ), 'start' => $start, 'end' => $end );
            }
            if ( ! YATOON_Business_Hours::save_staff_hours( $staff_id, $hours ) ) {
                wp_safe_redirect( $this->wizard_url( 4, $staff_id, 'availability_save' ) );
                exit;
            }
            $this->widen_business_hours_for_staff( $days, $start, $end );
            $this->record_onboarding_milestone_step( 'availability_saved' );
            wp_safe_redirect( $this->wizard_url( 5, $staff_id ) );
            exit;
        }

        if ( 5 === $step ) {
            $booking_page_id = $this->ensure_shortcode_page( 'yatoon_booking_page_id', __( 'Book an Appointment', 'yatoon-booking-system' ), '[yatoon_booking]', absint( $_POST['booking_page_id'] ?? 0 ) );
            if ( ! $booking_page_id ) {
                wp_safe_redirect( $this->wizard_url( 5, $staff_id, 'booking_page' ) );
                exit;
            }
            update_option( 'yatoon_wizard_done', '1' );
            update_option( 'yatoon_wizard_dismissed', '0' );
            $this->record_onboarding_milestone_step( 'booking_page_ready' );
            $this->record_onboarding_milestone_step( 'wizard_completed' );
            update_option( 'yatoon_onboarding_booking_page_url', get_permalink( $booking_page_id ) );
            wp_safe_redirect( $this->wizard_url( 6, $staff_id ) );
            exit;
        }

        update_option( 'yatoon_wizard_done', '1' );
        wp_safe_redirect( admin_url( 'admin.php?page=yatoon-dashboard' ) );
        exit;
    }

    /**
     * Make sure the salon's opening hours include the hours just given for a
     * team member in the setup wizard.
     *
     * 4.9.1: customers can only book inside BOTH the business hours and the
     * employee's hours. The wizard only saved the employee side, so an owner
     * who said "I also work Sundays, until 8 PM" still got no Sunday and no
     * evening times (the default business hours close Sunday and at 6 PM), with
     * nothing on screen explaining why. Hours are only ever widened here;
     * nothing the salon already set is shortened or closed.
     *
     * @param string[] $days  Day keys (mon..sun) the employee works.
     * @param string   $start 'H:i'.
     * @param string   $end   'H:i'.
     */
    private function widen_business_hours_for_staff( array $days, $start, $end ) {
        $business = YATOON_Business_Hours::get_hours();
        $changed  = false;
        foreach ( $days as $day ) {
            if ( ! isset( $business[ $day ] ) || ! is_array( $business[ $day ] ) ) {
                continue;
            }
            $hours = $business[ $day ];
            if ( empty( $hours['open'] ) ) {
                $business[ $day ] = array(
                    'open'        => true,
                    'start'       => $start,
                    'end'         => $end,
                    'break_start' => '',
                    'break_end'   => '',
                    'segments'    => array( array( 'start' => $start, 'end' => $end ) ),
                );
                $changed = true;
                continue;
            }
            $segments = ! empty( $hours['segments'] ) && is_array( $hours['segments'] ) ? array_values( $hours['segments'] ) : array();
            if ( $start < (string) $hours['start'] ) {
                $hours['start'] = $start;
                if ( $segments ) { $segments[0]['start'] = $start; }
                $changed = true;
            }
            if ( $end > (string) $hours['end'] ) {
                $hours['end'] = $end;
                if ( $segments ) { $segments[ count( $segments ) - 1 ]['end'] = $end; }
                $changed = true;
            }
            if ( $segments ) {
                $hours['segments'] = $segments;
            }
            $business[ $day ] = $hours;
        }
        if ( ! $changed ) {
            return;
        }
        if ( YATOON_Schedule_Repository::save_business_hours( $business ) ) {
            delete_option( 'yatoon_business_hours' );
            delete_option( YATOON_Schedule_Repository::BUSINESS_FALLBACK_OPTION );
            return;
        }
        YATOON_Business_Hours::save_hours( $business );
    }

    public function handle_wizard_dismiss() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_die( esc_html__( 'You are not allowed to manage booking settings.', 'yatoon-booking-system' ) );
        }
        check_admin_referer( 'yatoon_dismiss_wizard' );
        update_option( 'yatoon_wizard_dismissed', '1' );
        wp_safe_redirect( admin_url( 'admin.php?page=yatoon-dashboard' ) );
        exit;
    }

    /** 4.11.0: sync the Square team and services without leaving the setup wizard. */
    public function handle_wizard_square_sync() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_die( esc_html__( 'You are not allowed to sync Square.', 'yatoon-booking-system' ) );
        }
        check_admin_referer( 'yatoon_wizard_square_sync' );
        $outcome = 'failed';
        if ( 'square' === sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) ) && class_exists( 'YATOON_Cron' ) && method_exists( 'YATOON_Cron', 'sync_square_data' ) ) {
            // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- A first catalog sync can be slow; the function may be disabled on some hosts.
            @set_time_limit( 300 );
            try {
                $cron   = new YATOON_Cron();
                $result = $cron->sync_square_data( true );
                if ( $result ) {
                    update_option( 'yatoon_last_sync', time() );
                    $outcome = 'ok';
                }
            } catch ( \Throwable $e ) {
                $outcome = 'failed';
            }
        }
        wp_safe_redirect( add_query_arg( 'square_sync', $outcome, $this->wizard_url( 2 ) ) );
        exit;
    }

    public function handle_start_test_booking() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_die( esc_html__( 'You are not allowed to start a test booking.', 'yatoon-booking-system' ) );
        }
        check_admin_referer( 'yatoon_start_test_booking' );
        $page_id = absint( get_option( 'yatoon_booking_page_id', 0 ) );
        $url = $page_id ? get_permalink( $page_id ) : '';
        if ( !$url ) {
            wp_safe_redirect( $this->wizard_url( 5 ) );
            exit;
        }
        if ( 'local' === sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) ) ) {
            update_option( 'yatoon_test_booking_mode', '1' );
            $url = add_query_arg( 'yatoon_test_booking', '1', $url );
        }
        wp_safe_redirect( $url );
        exit;
    }

    /**
     * AJAX: Save general settings - bypasses options.php redirect issues
     */
    public function ajax_create_staff_portal_page() {
        check_ajax_referer( 'yatoon_create_staff_portal_page', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_send_json_error( array( 'message' => __( 'Permission denied', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $like = '%' . $wpdb->esc_like( '[yatoon_staff_portal' ) . '%';
        $existing_id = (int) yatoon_db_get_var( $wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status IN ('publish','draft','private') AND post_content LIKE %s ORDER BY ID DESC LIMIT 1",
            $like
        ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

        if ( $existing_id > 0 ) {
            update_option( 'yatoon_staff_portal_page_id', $existing_id );
            wp_send_json_success( array(
                'message'  => __( 'Staff Portal page already exists.', 'yatoon-booking-system' ),
                'page_id'  => $existing_id,
                'view_url' => get_permalink( $existing_id ),
                'edit_url' => get_edit_post_link( $existing_id, '' ),
            ) );
        }

        $page_id = wp_insert_post( array(
            'post_title'   => 'Staff Portal',
            'post_name'    => 'staff-portal',
            'post_status'  => 'publish',
            'post_type'    => 'page',
            'post_content' => "[yatoon_staff_portal]\n\n<!-- Staff sign in page for Yatoon Booking. Share this page with staff after setting their PIN and permissions. -->",
        ), true );

        if ( is_wp_error( $page_id ) || ! $page_id ) {
            wp_send_json_error( array( 'message' => is_wp_error( $page_id ) ? $page_id->get_error_message() : __( 'Could not create Staff Portal page.', 'yatoon-booking-system' ) ) );
        }

        update_option( 'yatoon_staff_portal_page_id', (int) $page_id );

        wp_send_json_success( array(
            'message'  => __( 'Staff Portal page created.', 'yatoon-booking-system' ),
            'page_id'  => (int) $page_id,
            'view_url' => get_permalink( $page_id ),
            'edit_url' => get_edit_post_link( $page_id, '' ),
        ) );
    }

    /** Local help remains available even when external documentation is offline. */
    public function display_help_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            return;
        }
        $page_id = absint( get_option( 'yatoon_booking_page_id', 0 ) );
        $booking_url = $page_id && 'publish' === get_post_status( $page_id ) && has_shortcode( (string) get_post_field( 'post_content', $page_id ), 'yatoon_booking' ) ? get_permalink( $page_id ) : '';
        include SBS_PLUGIN_DIR . 'admin/views/help.php';
    }

    /** One quiet invitation on Today, after real use; no customer-rating gating. */
    public function maybe_render_plugin_review_invitation() {
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check.
        if ( 'yatoon-dashboard' !== $page || ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            return;
        }
        // Keep site-wide opt-outs and snoozes from the retired global notice.
        // Updating must not ask again after a manager already declined.
        $legacy_preference = (array) get_option( 'yatoon_review_prompt_state', array() );
        if ( ! empty( $legacy_preference['never'] ) || (int) ( $legacy_preference['next_at'] ?? 0 ) > time() ) {
            return;
        }
        $preference = yatoon_get_user_setting( get_current_user_id(), 'yatoon_plugin_review_preference' );
        if ( is_array( $preference ) && ( ! empty( $preference['dismissed'] ) || (int) ( $preference['after'] ?? 0 ) > time() ) ) {
            return;
        }
        $milestones = (array) get_option( 'yatoon_onboarding_milestones', array() );
        if ( empty( $milestones['first_real_booking'] ) ) {
            return;
        }
        try {
            $first_real = new DateTimeImmutable( $milestones['first_real_booking'], new DateTimeZone( yatoon_timezone_string() ) );
        } catch ( Exception $error ) {
            return;
        }
        if ( $first_real->getTimestamp() > time() - 14 * DAY_IN_SECONDS ) {
            return;
        }
        $cache_key = 'yatoon_plugin_review_usage_480';
        $used = get_transient( $cache_key );
        if ( false === $used ) {
            global $wpdb;
            $units = yatoon_appointment_unit_sql();
            $now = ( new DateTimeImmutable( 'now', new DateTimeZone( yatoon_timezone_string() ) ) )->format( 'Y-m-d H:i:s' );
            // Only fully finished appointment units qualify; split services do
            // not inflate the count, and pending siblings cannot qualify a visit.
            $query = "SELECT {$units} FROM {$wpdb->prefix}yatoon_bookings b GROUP BY {$units}
                HAVING SUM(CASE WHEN LOWER(b.status) = 'completed' THEN 1 ELSE 0 END) > 0
                AND SUM(CASE WHEN LOWER(b.status) IN ('completed','cancelled','canceled','cancelled_by_customer','cancelled_by_seller','declined') THEN 0 ELSE 1 END) = 0
                AND MAX(b.end_time) <= %s AND MAX(b.end_time) >= %s LIMIT 5";
            $finished = yatoon_db_get_col( $wpdb->prepare( $query, $now, $first_real->format( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- The internal appointment-key expression is trusted; both date values use placeholders here.
            $used = count( (array) $finished ) >= 5 ? 'yes' : 'no';
            set_transient( $cache_key, $used, DAY_IN_SECONDS );
        }
        if ( 'yes' !== $used ) {
            return;
        }
        ?>
        <div class="notice yat-plugin-feedback">
            <p><strong><?php esc_html_e( 'Share your experience with Yatoon', 'yatoon-booking-system' ); ?></strong></p>
            <p><?php esc_html_e( 'You have had time to use Yatoon for appointments. An honest WordPress.org review helps other businesses decide whether it fits their needs.', 'yatoon-booking-system' ); ?></p>
            <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" class="yat-help-actions">
                <input type="hidden" name="action" value="yatoon_plugin_review_preference">
                <?php wp_nonce_field( 'yatoon_plugin_review_preference' ); ?>
                <button class="button" name="preference" value="review"><?php esc_html_e( 'Leave an honest review', 'yatoon-booking-system' ); ?></button>
                <button class="button button-link" name="preference" value="later"><?php esc_html_e( 'Remind me in 30 days', 'yatoon-booking-system' ); ?></button>
                <button class="button button-link" name="preference" value="dismiss"><?php esc_html_e( 'Do not ask again', 'yatoon-booking-system' ); ?></button>
            </form>
        </div>
        <?php
    }

    /** Preferences belong to the signed-in manager, not every site user. */
    public function handle_plugin_review_preference() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            wp_die( esc_html__( 'You do not have permission to change this setting.', 'yatoon-booking-system' ) );
        }
        check_admin_referer( 'yatoon_plugin_review_preference' );
        $preference = isset( $_POST['preference'] ) ? sanitize_key( wp_unslash( $_POST['preference'] ) ) : '';
        if ( in_array( $preference, array( 'review', 'later', 'dismiss' ), true ) ) {
            yatoon_update_user_setting( get_current_user_id(), 'yatoon_plugin_review_preference', array(
                'dismissed' => 'later' !== $preference,
                'after' => 'later' === $preference ? time() + 30 * DAY_IN_SECONDS : 0,
            ) );
        }
        if ( 'review' === $preference ) {
            // Static WordPress.org destination; never redirect to request input.
            wp_redirect( 'https://wordpress.org/support/plugin/yatoon-booking-system/reviews/#new-post' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed external WordPress.org destination.
            exit;
        }
        wp_safe_redirect( admin_url( 'admin.php?page=yatoon-dashboard' ) );
        exit;
    }
}
