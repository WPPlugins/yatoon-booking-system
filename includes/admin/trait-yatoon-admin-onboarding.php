<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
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

    public function maybe_render_setup_notice() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            return;
        }

        if ( ! class_exists( 'YATOON_App_Shell' ) || ! YATOON_App_Shell::is_booking_admin_page() ) {
            return;
        }

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $service_count = (int) yatoon_db_get_var("SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_services");
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $staff_count = (int) yatoon_db_get_var("SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_staff");
        $page_id = (int) get_option('yatoon_manage_booking_page_id', 0);
        $book_url = '';
        $booking_page = get_page_by_path('booking');
        if ($booking_page) {
            $book_url = get_permalink($booking_page->ID);
        } else {
            $booking_query = new WP_Query( array(
                'post_type'              => 'page',
                'title'                  => 'Booking',
                'post_status'            => 'publish',
                'posts_per_page'         => 1,
                'no_found_rows'          => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            ) );
            if ( $booking_query->have_posts() ) {
                $book_url = get_permalink( $booking_query->posts[0]->ID );
            }
            wp_reset_postdata();
        }

        if ($service_count === 0 || $staff_count === 0) {
            echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Yatoon Booking is almost ready.', 'yatoon-booking-system' ) . '</strong> ' . esc_html__( 'Add at least one service and one staff member to start accepting bookings.', 'yatoon-booking-system' ) . '</p><p><a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=sbs-services')) . '">' . esc_html__( 'Set up services', 'yatoon-booking-system' ) . '</a> <a class="button" href="' . esc_url(admin_url('admin.php?page=sbs-staff')) . '">' . esc_html__( 'Set up staff', 'yatoon-booking-system' ) . '</a></p></div>';
            return;
        }

        if (get_option('yatoon_starter_data_seeded', '') === '1') {
            echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html__( 'Starter booking data is live.', 'yatoon-booking-system' ) . '</strong> ' . esc_html__( 'We added a demo team and services so you can test the flow immediately.', 'yatoon-booking-system' ) . '</p><p>';
            if ($book_url) {
                echo '<a class="button button-primary" href="' . esc_url($book_url) . '" target="_blank" rel="noreferrer">' . esc_html__( 'Open booking page', 'yatoon-booking-system' ) . '</a> ';
            }
            echo '<a class="button" href="' . esc_url(admin_url('admin.php?page=sbs-services')) . '">' . esc_html__( 'Edit services', 'yatoon-booking-system' ) . '</a>';
            if ($page_id > 0) {
                echo ' <a class="button" href="' . esc_url(get_permalink($page_id)) . '" target="_blank" rel="noreferrer">' . esc_html__( 'Open manage booking page', 'yatoon-booking-system' ) . '</a>';
            }
            echo '</p></div>';
            update_option('yatoon_starter_data_seeded', 'dismissed');
        }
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
            'yatoon_ai_reply_drafts_enabled',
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
        if ( '1' === get_option( 'yatoon_wizard_dismissed', '0' ) || '1' === get_option( 'yatoon_wizard_done', '0' ) ) { return;
        }
        if ( class_exists( 'YATOON_App_Shell' ) && YATOON_App_Shell::is_booking_admin_page() ) { return;
        }
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || 'dashboard' !== (string) $screen->id ) { return;
        }
        echo '<div class="notice notice-info" style="border-left-color:#2563eb;padding:12px 16px;display:flex;align-items:center;gap:14px;">';
        echo '<div><strong>' . esc_html__( 'Finish setting up Yatoon Booking', 'yatoon-booking-system' ) . '</strong><br><span>' . esc_html__( 'Create your booking pages and test the customer flow in a few minutes.', 'yatoon-booking-system' ) . '</span></div>';
        echo '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=yatoon-setup-wizard' ) ) . '">' . esc_html__( 'Open setup wizard', 'yatoon-booking-system' ) . '</a>';
        echo '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=yatoon_dismiss_wizard' ), 'yatoon_dismiss_wizard' ) ) . '" style="margin-left:auto;color:#64748b;text-decoration:none;font-size:20px;" aria-label="' . esc_attr__( 'Dismiss setup notice', 'yatoon-booking-system' ) . '">&times;</a></div>';
    }

    public function handle_wizard_save() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_die( esc_html__( 'You are not allowed to manage booking settings.', 'yatoon-booking-system' ) );
        }
        check_admin_referer( 'yatoon_wizard_save', 'yatoon_wizard_nonce' );
        $step = max( 1, min( 4, absint( $_POST['wizard_step'] ?? 1 ) ) );
        $skip = !empty( $_POST['skip_step'] );
        $open_import = false;
        if ( !$skip && 1 === $step ) {
            $phone = sanitize_text_field( wp_unslash( $_POST['yatoon_business_phone'] ?? '' ) );
            update_option( 'yatoon_business_name', sanitize_text_field( wp_unslash( $_POST['yatoon_business_name'] ?? '' ) ) );
            update_option( 'yatoon_business_phone', $phone );
update_option( 'sbs_business_phone', $phone );
            update_option( 'yatoon_contact_email', sanitize_email( wp_unslash( $_POST['yatoon_contact_email'] ?? '' ) ) );
            update_option( 'yatoon_business_address', sanitize_text_field( wp_unslash( $_POST['yatoon_business_address'] ?? '' ) ) );
            update_option( 'yatoon_business_website', esc_url_raw( wp_unslash( $_POST['yatoon_business_website'] ?? '' ) ) );
            $this->record_onboarding_milestone_step( 'business_saved' );
        } elseif ( !$skip && 2 === $step ) {
            $import_choice = sanitize_key( wp_unslash( $_POST['yatoon_import_choice'] ?? 'fresh' ) );
            $import_choice = in_array( $import_choice, array( 'fresh', 'import' ), true ) ? $import_choice : 'fresh';
            update_option( 'yatoon_onboarding_import_choice', $import_choice );
            $open_import = 'import' === $import_choice;
            $platform = sanitize_key( wp_unslash( $_POST['yatoon_active_platform'] ?? 'local' ) );
            if ( !in_array( $platform, array( 'local','square','vagaro' ), true ) ) { $platform = 'local';
            }
            update_option( 'yatoon_active_platform', $platform );
update_option( 'yatoon_platform', $platform );
            // Fresh installs start lean. When the wizard selects Square,
            // advance the untouched Local profile to the tested Square
            // single-store profile. Upgraded/custom sites are never changed.
            if ( class_exists( 'YATOON_Feature_Modules' )
                && 'square' === $platform
                && 'local' === YATOON_Feature_Modules::current_profile()
                && YATOON_VERSION === (string) get_option( YATOON_Feature_Modules::PROFILE_VERSION_OPTION, '' )
            ) {
                YATOON_Feature_Modules::apply_profile( 'square_single', true );
            }
            if ( 'square' === $platform ) {
                if ( !empty( $_POST['yatoon_square_access_token'] ) ) { YATOON_Crypto::update_option( 'yatoon_square_access_token', sanitize_text_field( wp_unslash( $_POST['yatoon_square_access_token'] ) ) );
                }
                update_option( 'yatoon_square_location_id', sanitize_text_field( wp_unslash( $_POST['yatoon_square_location_id'] ?? '' ) ) );
            } elseif ( 'vagaro' === $platform ) {
                if ( !empty( $_POST['yatoon_vagaro_api_key'] ) ) { YATOON_Crypto::update_option( 'yatoon_vagaro_api_key', sanitize_text_field( wp_unslash( $_POST['yatoon_vagaro_api_key'] ) ) );
                }
                if ( !empty( $_POST['yatoon_vagaro_client_secret'] ) ) { YATOON_Crypto::update_option( 'yatoon_vagaro_client_secret', sanitize_text_field( wp_unslash( $_POST['yatoon_vagaro_client_secret'] ) ) );
                }
                update_option( 'yatoon_vagaro_region', strtolower( sanitize_key( wp_unslash( $_POST['yatoon_vagaro_region'] ?? '' ) ) ) );
                update_option( 'yatoon_vagaro_business_id', sanitize_text_field( wp_unslash( $_POST['yatoon_vagaro_business_id'] ?? '' ) ) );
            }
            if ( !$open_import && 'demo' === sanitize_key( wp_unslash( $_POST['yatoon_starter_mode'] ?? 'blank' ) ) ) {
                YATOON_Activator::seed_starter_data( sanitize_key( wp_unslash( $_POST['yatoon_starter_industry'] ?? 'nail' ) ) );
update_option( 'yatoon_starter_data_seeded', 'selected' );
            } else { update_option( 'yatoon_starter_data_seeded', 'skipped' ); }
            $this->record_onboarding_milestone_step( 'mode_selected' );
        } elseif ( !$skip && 3 === $step ) {
            foreach ( array( 'monday','tuesday','wednesday','thursday','friday','saturday','sunday' ) as $day ) {
                update_option( "yatoon_hours_{$day}", isset( $_POST[ "yatoon_closed_{$day}" ] ) ? 'closed' : sanitize_text_field( wp_unslash( $_POST[ "yatoon_hours_{$day}" ] ?? '' ) ) );
            }
            update_option( 'yatoon_send_confirmation_email', isset( $_POST['yatoon_send_confirmation_email'] ) ? '1' : '0' );
            update_option( 'yatoon_reminder_enabled', isset( $_POST['yatoon_reminder_enabled'] ) ? '1' : '0' );
            update_option( 'yatoon_email_notify_admin', isset( $_POST['yatoon_email_notify_admin'] ) ? '1' : '0' );
            update_option( 'yatoon_reminder_hours_before', max( 1, min( 72, absint( $_POST['yatoon_reminder_hours_before'] ?? 24 ) ) ) );
            $this->record_onboarding_milestone_step( 'hours_saved' );
        } elseif ( !$skip && 4 === $step ) {
            $booking_page_id = $this->ensure_shortcode_page( 'yatoon_booking_page_id', __( 'Book an Appointment', 'yatoon-booking-system' ), '[yatoon_booking]', absint( $_POST['yatoon_booking_page_id'] ?? 0 ) );
            if ( !empty( $_POST['yatoon_create_support_pages'] ) ) {
                $this->ensure_shortcode_page( 'yatoon_manage_booking_page_id', __( 'Manage Your Appointment', 'yatoon-booking-system' ), '[yatoon_manage_booking]' );
                $portal_page_id = $this->ensure_shortcode_page( 'yatoon_customer_portal_page_id', __( 'My Appointments', 'yatoon-booking-system' ), '[yatoon_customer_portal]' );
                if ( $portal_page_id ) { update_option( 'yatoon_portal_url', get_permalink( $portal_page_id ) );
                }
            }
            $color = sanitize_hex_color( wp_unslash( $_POST['yatoon_primary_color'] ?? '' ) );
            update_option( 'yatoon_primary_color', $color ? $color : '#ec4899' );
            update_option( 'yatoon_min_advance_hours', max( 0, min( 72, absint( $_POST['yatoon_min_advance_hours'] ?? 2 ) ) ) );
            update_option( 'yatoon_wizard_done', '1' );
            $this->record_onboarding_milestone_step( 'booking_page_ready' );
            $this->record_onboarding_milestone_step( 'wizard_completed' );
            if ( $booking_page_id ) { update_option( 'yatoon_onboarding_booking_page_url', get_permalink( $booking_page_id ) );
            }
        }
        if ( $open_import ) {
            wp_safe_redirect( admin_url( 'admin.php?page=yatoon-import&from=wizard' ) );
            exit;
        }
        wp_safe_redirect( admin_url( 'admin.php?page=yatoon-setup-wizard&wizard_step=' . ( 4 === $step ? 5 : $step + 1 ) ) );
exit;
    }

    public function handle_wizard_dismiss() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_die( esc_html__( 'You are not allowed to manage booking settings.', 'yatoon-booking-system' ) );
        }
        check_admin_referer( 'yatoon_dismiss_wizard' );
update_option( 'yatoon_wizard_dismissed', '1' );
        wp_safe_redirect( admin_url( 'admin.php?page=yatoon-booking-system' ) );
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
            wp_safe_redirect( admin_url( 'admin.php?page=yatoon-setup-wizard&wizard_step=4' ) );
            exit;
        }
        update_option( 'yatoon_test_booking_mode', '1' );
        wp_safe_redirect( add_query_arg( 'yatoon_test_booking', '1', $url ) );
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
}
