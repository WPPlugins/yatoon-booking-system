<?php
/**
 * Staff record endpoints: save/delete/fetch an employee, assignment strategy, portal permissions.
 *
 * Moved out of class-yatoon-ajax.php in the 2026-09 maintainability pass. The code is
 * unchanged and still loads at exactly the same point in the request, because
 * the original file require_once's this one from where the code used to sit.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// -------------------------------------------------------------
// Additional AJAX handlers (hooked via add_action in admin class)
// -------------------------------------------------------------

/**
 * AJAX: Google Calendar OAuth callback
 */
add_action('wp_ajax_yatoon_google_cal_callback', function () {
    if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
        wp_die( esc_html__( 'Permission denied', 'yatoon-booking-system' ) );
    }
    if ( ! class_exists( 'YATOON_License' ) || ! YATOON_License::is_pro() ) {
        wp_die( esc_html__( 'Google Calendar sync requires an active Pro license.', 'yatoon-booking-system' ) );
    }
    $state = sanitize_text_field($_GET['state'] ?? '');
    if ( empty($state) || !YATOON_Google_Calendar::verify_oauth_state($state) ) {
        wp_die( esc_html__( 'Invalid OAuth state.', 'yatoon-booking-system' ) );
    }

    $code = sanitize_text_field($_GET['code'] ?? '');
    if (empty($code)) {
        wp_die( esc_html__( 'No authorization code received from Google.', 'yatoon-booking-system' ) );
    }

    $result = YATOON_Google_Calendar::exchange_code($code);
    if ($result) {
        wp_safe_redirect(admin_url('admin.php?page=yatoon-booking-system&tab=integrations&google_connected=1'));
    } else {
        wp_safe_redirect(admin_url('admin.php?page=yatoon-booking-system&tab=integrations&google_error=1'));
    }
    exit;
});

/**
 * AJAX: Create / update a staff member (manual CRUD)
 */
/**
 * Keep the per-employee sign-in allow lists in step with the Staff editor.
 *
 * Google and email/SMS code sign-in were previously only reachable from the
 * separate "Identity & Sign-in" screen, so nobody editing an employee could
 * tell whether that employee could actually sign in. The Staff editor now
 * owns the same two options; this keeps both screens writing one source of
 * truth instead of drifting apart.
 *
 * @param int  $staff_id Employee row ID.
 * @param bool $google   Allow Google sign-in for this employee.
 * @param bool $otp      Allow email/SMS code sign-in for this employee.
 */
function yatoon_sync_staff_login_authorization( $staff_id, $google, $otp ) {
    $staff_id = absint( $staff_id );
    if ( ! $staff_id ) {
        return;
    }
    foreach ( array(
        'yatoon_staff_google_login_ids' => (bool) $google,
        'yatoon_staff_otp_login_ids'    => (bool) $otp,
    ) as $option => $allowed ) {
        $ids = array_values( array_unique( array_filter( array_map( 'absint', (array) get_option( $option, array() ) ) ) ) );
        $has = in_array( $staff_id, $ids, true );
        if ( $allowed === $has ) {
            continue;
        }
        if ( $allowed ) {
            $ids[] = $staff_id;
        } else {
            $ids = array_values( array_diff( $ids, array( $staff_id ) ) );
        }
        update_option( $option, $ids, false );
    }
}

add_action('wp_ajax_yatoon_save_staff', function () {
    if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
        wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
    }
    check_ajax_referer('yatoon_admin_nonce', 'nonce');

    global $wpdb;
    $table = $wpdb->prefix . 'yatoon_staff';
    static $staff_columns = null;

    $id        = intval($_POST['staff_id'] ?? 0);
    $name      = sanitize_text_field($_POST['name'] ?? '');
    $email     = sanitize_email($_POST['email'] ?? '');
    $bio       = sanitize_textarea_field($_POST['bio'] ?? '');
    $sort_order = isset($_POST['sort_order']) && '' !== trim((string) wp_unslash($_POST['sort_order']))
        ? min(9999, max(0, intval($_POST['sort_order'])))
        : null;
    $image_url = isset($_POST['image_url']) ? esc_url_raw(wp_unslash($_POST['image_url'])) : '';
    $calendar_color = isset($_POST['calendar_color']) ? sanitize_hex_color(wp_unslash($_POST['calendar_color'])) : '';
    if (!$calendar_color) {
        $calendar_color = '';
    }
    $is_active = intval($_POST['is_active'] ?? 1);
    $is_bookable = intval($_POST['is_bookable'] ?? 1);
    $time_off_rules = isset($_POST['time_off_rules']) ? wp_unslash($_POST['time_off_rules']) : '';
    $weekly_hours_raw = isset($_POST['weekly_hours']) ? wp_unslash($_POST['weekly_hours']) : null;
    $weekly_hours = is_string($weekly_hours_raw) ? json_decode($weekly_hours_raw, true) : null;
    $schedule_managed = isset($_POST['schedule_mode']);
    $schedule_mode = $schedule_managed ? sanitize_key(wp_unslash($_POST['schedule_mode'])) : 'custom';
    $date_overrides = isset($_POST['date_overrides']) ? json_decode(wp_unslash($_POST['date_overrides']),true) : null;
    if ($schedule_managed || null !== $weekly_hours_raw) {
        if (!is_array($weekly_hours) || (isset($_POST['date_overrides']) && !is_array($date_overrides))) {
            wp_send_json_error(array('message'=>__('Employee hours could not be read. Refresh the editor and try again.', 'yatoon-booking-system')));
        }
        $schedule_check=YATOON_Schedule_Repository::validate_staff_booking_schedule($schedule_mode,$weekly_hours,$date_overrides);
        if (is_wp_error($schedule_check)) {
            wp_send_json_error(array('message'=>$schedule_check->get_error_message()));
        }
    }

    $portal_role = isset($_POST['portal_role']) ? sanitize_key(wp_unslash($_POST['portal_role'])) : 'staff';
    $portal_permissions_raw = isset($_POST['portal_permissions']) ? sanitize_text_field(wp_unslash($_POST['portal_permissions'])) : 'view_schedule';
    $portal_permissions = function_exists('yatoon_normalize_staff_portal_permissions')
        ? yatoon_normalize_staff_portal_permissions($portal_permissions_raw)
        : 'view_schedule';
    // A preset name is kept only while the ticked permissions still match it.
    $portal_role = yatoon_staff_portal_resolve_role($portal_role, $portal_permissions);

    // Portal sign-in methods, edited inline on the Staff screen. Absent keys
    // mean "this form did not manage the field" so older callers stay safe.
    $manages_login = isset($_POST['manages_login_methods']) && '1' === (string) $_POST['manages_login_methods'];
    $allow_google  = ! empty($_POST['allow_google_login']);
    $allow_otp     = ! empty($_POST['allow_otp_login']);

    if (empty($name)) {
        wp_send_json_error(array('message' => __( 'Staff name is required.', 'yatoon-booking-system' )));
    }

    if ($staff_columns === null) {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $columns = yatoon_db_get_col("DESC $table", 0);
        $staff_columns = is_array($columns) ? $columns : array();
    }

    $gender = isset($_POST['gender']) ? wp_unslash($_POST['gender']) : null;
    if (null !== $gender && !in_array($gender, array('unspecified', 'female', 'male'), true)) {
        wp_send_json_error(array('message' => __('Please select a valid employee gender.', 'yatoon-booking-system')));
    }
    $data = array(
        'name'        => $name,
        'email'       => $email,
        'bio'         => $bio,
        'is_active'   => $is_active,
        'is_bookable' => $is_bookable,
    );

    $formats = array('%s','%s','%s','%d','%d');
    if (null !== $gender) {
        if (!in_array('gender', $staff_columns, true)) { wp_send_json_error(array('message' => __('Please complete the plugin database update before saving employee gender.', 'yatoon-booking-system'))); }
        $data['gender'] = $gender; $formats[] = '%s';
    }
    if (in_array('image_url', $staff_columns, true)) {
        $data['image_url'] = $image_url;
        $formats[] = '%s';
    }

    if (in_array('calendar_color', $staff_columns, true)) {
        $data['calendar_color'] = $calendar_color;
        $formats[] = '%s';
    }

    if (in_array('sort_order', $staff_columns, true)) {
        if (null === $sort_order && $id <= 0) {
            $sort_order = 1 + intval(yatoon_db_get_var("SELECT MAX(sort_order) FROM $table"));
        }
        if (null !== $sort_order) {
            $data['sort_order'] = $sort_order;
            $formats[] = '%d';
        }
    }

    if (in_array('portal_permissions', $staff_columns, true)) {
        $data['portal_permissions'] = $portal_permissions;
        $formats[] = '%s';
    }
    if (in_array('portal_role', $staff_columns, true)) {
        $data['portal_role'] = $portal_role;
        $formats[] = '%s';
    }

    if ( class_exists( 'YATOON_License' ) && ! YATOON_License::can_create_staff( $is_active, $id ) ) {
        wp_send_json_error( array(
            'message' => __( 'Unlimited staff requires an active Pro license.', 'yatoon-booking-system' ),
        ) );
    }

    if ($id > 0) {
        $result = yatoon_db_update($table, $data, array('id' => $id), $formats, array('%d'));
        if (false===$result) {
            wp_send_json_error(array('message'=>__('Employee details could not be saved.', 'yatoon-booking-system')));
        }
        if (class_exists('YATOON_Business_Hours')) {
            YATOON_Business_Hours::save_staff_time_off_rules( $id, $time_off_rules );
            if ( is_array( $weekly_hours ) ) {
                $hours_saved=YATOON_Schedule_Repository::save_staff_booking_schedule($id,$schedule_mode,$weekly_hours,$date_overrides);
                if (is_wp_error($hours_saved)) {
                    wp_send_json_error(array('message'=>__('Staff details were saved, but the schedule was not changed. ', 'yatoon-booking-system').$hours_saved->get_error_message()));
                }
            }
        }
        if ($manages_login) {
            yatoon_sync_staff_login_authorization($id, $allow_google, $allow_otp);
        }
        if (null !== $gender) { YATOON_Gender_Preference::clear_caches(); }
        wp_send_json_success(array('message' => __( 'Staff updated.', 'yatoon-booking-system' ), 'id' => $id));
    } else {
        // New staff member
        $manual_external_id = 'manual_' . wp_generate_password(12, false, false);

        if (in_array('square_id', $staff_columns, true)) {
            $data['square_id'] = $manual_external_id;
        }

        if (in_array('square_staff_id', $staff_columns, true)) {
            $data['square_staff_id'] = $manual_external_id;
        }

        $result = yatoon_db_insert($table, $data);
        if ($result === false) {
            wp_send_json_error(array('message' => sprintf( /* translators: %s: last error. */ __( 'Database error: %s', 'yatoon-booking-system' ), $wpdb->last_error )));
        }
        // Schedule inserts change wpdb::insert_id; retain the employee identity.
        $new_staff_id = absint($wpdb->insert_id);
        if (class_exists('YATOON_Business_Hours')) {
            YATOON_Business_Hours::save_staff_time_off_rules( $new_staff_id, $time_off_rules );
            if ( is_array( $weekly_hours ) ) {
                $hours_saved=YATOON_Schedule_Repository::save_staff_booking_schedule($new_staff_id,$schedule_mode,$weekly_hours,$date_overrides);
                if (is_wp_error($hours_saved)) {
                    wp_send_json_error(array('message'=>__('Employee was added, but the schedule could not be saved. ', 'yatoon-booking-system').$hours_saved->get_error_message()));
                }
            }
        }
        if ($manages_login) {
            yatoon_sync_staff_login_authorization($new_staff_id, $allow_google, $allow_otp);
        }
        if (null !== $gender) { YATOON_Gender_Preference::clear_caches(); }
        wp_send_json_success(array('message' => __( 'Staff member added.', 'yatoon-booking-system' ), 'id' => $new_staff_id));
    }
});

/**
 * AJAX: Delete a staff member
 */
add_action('wp_ajax_yatoon_delete_staff', function () {
    if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
        wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
    }
    check_ajax_referer('yatoon_admin_nonce', 'nonce');

    global $wpdb;
    $staff_ids = array();
    if (isset($_POST['staff_ids']) && is_array($_POST['staff_ids'])) {
        $staff_ids = array_map('intval', wp_unslash($_POST['staff_ids']));
    } elseif (isset($_POST['staff_id'])) {
        $staff_ids = array(intval($_POST['staff_id']));
    }

    $staff_ids = array_values(array_unique(array_filter($staff_ids)));
    if (empty($staff_ids)) {
        wp_send_json_error(array('message' => __( 'Invalid staff ID', 'yatoon-booking-system' )));
    }

    $deleted = 0;
    foreach ($staff_ids as $id) {
        yatoon_db_delete($wpdb->prefix . 'yatoon_staff_services', array('staff_id' => $id), array('%d'));
        yatoon_db_delete($wpdb->prefix . 'yatoon_staff_time_off_requests', array('staff_id' => $id), array('%d'));
        $result = yatoon_db_delete($wpdb->prefix . 'yatoon_staff', array('id' => $id), array('%d'));
        if (class_exists('YATOON_Business_Hours')) {
            delete_option(YATOON_Business_Hours::get_staff_time_off_option_key($id));
            YATOON_Schedule_Repository::delete_staff_schedule( $id );
        }
        if ($result) {
            $deleted++;
        }
    }

    if ($deleted > 0) {
        wp_send_json_success(array(
            'message' => sprintf(
                /* translators: %d: number of deleted staff members */
                _n('%d staff member deleted.', '%d staff members deleted.', $deleted, 'yatoon-booking-system'),
                $deleted
            ),
            'deleted' => $deleted,
        ));
    }

    wp_send_json_error(array('message' => __( 'No staff members were deleted.', 'yatoon-booking-system' )));
});

/**
 * AJAX: Get single staff member for editing
 */
add_action('wp_ajax_yatoon_get_staff_member', function () {
    if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
        wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
    }
    check_ajax_referer('yatoon_admin_nonce', 'nonce');

    global $wpdb;
    $id = intval($_GET['staff_id'] ?? 0);
    if (!$id) {
        wp_send_json_error(__( 'Invalid ID', 'yatoon-booking-system' ));
    }

    $member = yatoon_db_get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}yatoon_staff WHERE id = %d",
        $id
    ));

    if (!$member) {
        wp_send_json_error(__( 'Not found', 'yatoon-booking-system' ));
    }
    wp_send_json_success(array('staff' => $member));
});

/**
 * AJAX: Register new settings for integrations
 */
add_action('admin_init', function () {
    // Twilio
    register_setting('yatoon_settings', 'yatoon_twilio_enabled', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_twilio_account_sid', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_twilio_auth_token', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_twilio_from_number', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_twilio_admin_number', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_twilio_customer_sms', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_twilio_admin_sms', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_twilio_reminder_sms', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_twilio_customer_template', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_twilio_admin_template', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_twilio_reminder_template', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    // Google Calendar
    register_setting('yatoon_settings', 'yatoon_google_cal_enabled', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_google_cal_client_id', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_google_cal_client_secret', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_google_cal_refresh_token', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_google_cal_calendar_id', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_google_cal_send_invites', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    // Email template
    register_setting('yatoon_settings', 'yatoon_email_template_style', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_email_notify_admin', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    // Extra brand colors
    register_setting('yatoon_brand_settings', 'yatoon_accent_color', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_brand_settings', 'sbs_button_radius', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_brand_settings', 'sbs_card_radius', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_brand_settings', 'sbs_font_family', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_brand_settings', 'sbs_readmore_color', array('sanitize_callback' => 'sanitize_hex_color'));
    register_setting('yatoon_brand_settings', 'sbs_heading_font', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_brand_settings', 'sbs_heading_color', array('sanitize_callback' => 'sanitize_hex_color'));
    register_setting('yatoon_brand_settings', 'sbs_heading_size', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_brand_settings', 'sbs_main_title_size', array('sanitize_callback' => 'yatoon_sanitize_setting'));
}, 20); // priority 20 so it runs after the main admin class

// Phone & Verification settings registration
add_action('admin_init', function () {
    register_setting('yatoon_settings', 'yatoon_phone_mode',           array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_phone_preset_country', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_verify_email_otp',     array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_verify_sms_otp',       array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_otp_expiry_minutes',   array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_otp_remember_device',  array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_otp_device_days',      array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_otp_device_default',   array('sanitize_callback' => 'yatoon_sanitize_setting'));
}, 25);

function yatoon_staff_portal_permission_keys() {
    return array(
        'view_schedule',
        'view_all_schedules',
        'update_status',
        'create_booking',
        'edit_booking',
        'cancel_booking',
        'view_clients',
        'manage_clients',
        'merge_clients',
        'send_messages',
        'checkout',
        'use_loyalty_rewards',
        'adjust_loyalty_points',
        'request_time_off',
        'approve_time_off',
        'override_availability',
    );
}

/** Permissions only the Owner preset grants. For anyone else each one is given on purpose. */
function yatoon_staff_portal_explicit_permissions() {
    return array( 'use_loyalty_rewards', 'adjust_loyalty_points', 'merge_clients' );
}

/** Built-in permission presets, in the order the Staff screen lists them. */
function yatoon_staff_portal_builtin_presets() {
    // Staff see client names only: no contact details, client notes or messages.
    $staff   = array( 'view_schedule', 'update_status', 'request_time_off' );
    $senior  = array_merge( $staff, array( 'view_clients', 'send_messages', 'view_all_schedules', 'create_booking', 'edit_booking', 'checkout' ) );
    $manager = array_merge( $senior, array( 'cancel_booking', 'manage_clients', 'approve_time_off', 'override_availability' ) );
    // Full access covers every permission this edition offers (loyalty is Pro only).
    $full    = yatoon_staff_portal_permission_keys();
    if ( ! function_exists( 'ybs_is_pro' ) || ! ybs_is_pro() ) {
        $full = array_values( array_diff( $full, array( 'use_loyalty_rewards', 'adjust_loyalty_points' ) ) );
    }
    return array(
        'view_only'  => array(
            'label'       => __( 'View only', 'yatoon-booking-system' ),
            'description' => __( 'Sees their own appointments and cannot change anything. Good for trainees.', 'yatoon-booking-system' ),
            'permissions' => array( 'view_schedule' ),
        ),
        'staff'      => array(
            'label'       => __( 'Staff', 'yatoon-booking-system' ),
            'description' => __( 'Own schedule, appointment status and time off requests. Sees client names only, without contact details, client notes or messages.', 'yatoon-booking-system' ),
            'permissions' => $staff,
        ),
        'senior'     => array(
            'label'       => __( 'Senior staff', 'yatoon-booking-system' ),
            'description' => __( 'Staff, plus client profiles and messages, the whole team schedule, adding and editing appointments, and checkout.', 'yatoon-booking-system' ),
            'permissions' => $senior,
        ),
        'front_desk' => array(
            'label'       => __( 'Front desk', 'yatoon-booking-system' ),
            'description' => __( 'Runs the desk: whole team schedule, add, edit and cancel appointments, manage clients, messages and checkout.', 'yatoon-booking-system' ),
            'permissions' => array( 'view_schedule', 'view_all_schedules', 'update_status', 'create_booking', 'edit_booking', 'cancel_booking', 'view_clients', 'manage_clients', 'send_messages', 'checkout', 'request_time_off' ),
        ),
        'manager'    => array(
            'label'       => __( 'Manager', 'yatoon-booking-system' ),
            'description' => __( 'Front desk, plus approving time off and booking outside hours.', 'yatoon-booking-system' ),
            'permissions' => array_values( array_unique( $manager ) ),
        ),
        'owner'      => array(
            'label'       => __( 'Owner', 'yatoon-booking-system' ),
            'description' => __( 'Full access: every Staff Portal permission, including loyalty and merging customer profiles.', 'yatoon-booking-system' ),
            'permissions' => $full,
        ),
    );
}

/** Presets the business saved on the Staff screen, keyed p_1, p_2, ... */
function yatoon_staff_portal_saved_presets() {
    $raw   = get_option( 'yatoon_staff_permission_presets', array() );
    $clean = array();
    foreach ( is_array( $raw ) ? $raw : array() as $id => $preset ) {
        if ( ! is_string( $id ) || ! preg_match( '/^p_\d{1,6}$/', $id ) || ! is_array( $preset ) ) {
            continue;
        }
        $name = isset( $preset['name'] ) ? sanitize_text_field( (string) $preset['name'] ) : '';
        if ( '' === $name ) {
            continue;
        }
        $permissions = array_values( array_diff( explode( ',', yatoon_normalize_staff_portal_permissions( $preset['permissions'] ?? '' ) ), yatoon_staff_portal_explicit_permissions() ) );
        $clean[ $id ] = array( 'name' => $name, 'permissions' => $permissions );
    }
    return $clean;
}

function yatoon_staff_portal_role_permissions( $role ) {
    $builtin = yatoon_staff_portal_builtin_presets();
    if ( isset( $builtin[ $role ] ) ) {
        return $builtin[ $role ]['permissions'];
    }
    $saved = yatoon_staff_portal_saved_presets();
    if ( isset( $saved[ $role ] ) ) {
        return $saved[ $role ]['permissions'];
    }
    return $builtin['staff']['permissions'];
}

/** 4.11.0: the Owner preset now means full access, loyalty and merging included. */
function yatoon_staff_portal_owner_full_access_4105() {
    if ( get_option( 'yatoon_staff_owner_full_4105' ) ) {
        return;
    }
    global $wpdb;
    $table = $wpdb->prefix . 'yatoon_staff';
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table || ! yatoon_db_get_col( "SHOW COLUMNS FROM {$table} LIKE 'portal_role'" ) ) {
        return;
    }
    $owner = yatoon_staff_portal_builtin_presets()['owner']['permissions'];
    foreach ( (array) yatoon_db_get_results( "SELECT id, portal_permissions FROM {$table} WHERE portal_role = 'owner'" ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $have = explode( ',', yatoon_normalize_staff_portal_permissions( $row->portal_permissions ) );
        // Only owners still on the full preset; a hand-trimmed owner stays as set.
        if ( array_diff( array_diff( $owner, yatoon_staff_portal_explicit_permissions() ), $have ) ) {
            continue;
        }
        yatoon_db_update( $table, array( 'portal_permissions' => yatoon_normalize_staff_portal_permissions( array_merge( $have, $owner ) ) ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }
    update_option( 'yatoon_staff_owner_full_4105', '1', false );
}
add_action( 'admin_init', 'yatoon_staff_portal_owner_full_access_4105' );

function yatoon_staff_portal_role_label( $role ) {
    $builtin = yatoon_staff_portal_builtin_presets();
    if ( isset( $builtin[ $role ] ) ) {
        return $builtin[ $role ]['label'];
    }
    $saved = yatoon_staff_portal_saved_presets();
    if ( isset( $saved[ $role ] ) ) {
        return $saved[ $role ]['name'];
    }
    return __( 'Custom', 'yatoon-booking-system' );
}

/**
 * The preset an employee really has: the chosen preset when the ticked
 * permissions still match it (loyalty and merge aside), otherwise "custom".
 */
function yatoon_staff_portal_resolve_role( $role, $permissions ) {
    $role = sanitize_key( (string) $role );
    if ( ! isset( yatoon_staff_portal_builtin_presets()[ $role ] ) && ! isset( yatoon_staff_portal_saved_presets()[ $role ] ) ) {
        return 'custom';
    }
    $all      = explode( ',', yatoon_normalize_staff_portal_permissions( $permissions ) );
    $explicit = yatoon_staff_portal_explicit_permissions();
    $preset   = yatoon_staff_portal_role_permissions( $role );
    // Loyalty and merge may be added to any preset, but one that includes them needs them.
    if ( array_diff( array_intersect( $preset, $explicit ), $all ) ) {
        return 'custom';
    }
    $have = array_values( array_diff( $all, $explicit ) );
    $want = array_values( array_diff( $preset, $explicit ) );
    sort( $have );
    sort( $want );
    return $have === $want ? $role : 'custom';
}

/** Everything the Staff screen needs to draw the preset picker. */
function yatoon_staff_portal_presets_payload() {
    $list = array();
    foreach ( yatoon_staff_portal_builtin_presets() as $id => $preset ) {
        $list[] = array( 'id' => $id, 'label' => $preset['label'], 'description' => $preset['description'], 'permissions' => $preset['permissions'], 'saved' => false );
    }
    foreach ( yatoon_staff_portal_saved_presets() as $id => $preset ) {
        $list[] = array( 'id' => $id, 'label' => $preset['name'], 'description' => '', 'permissions' => $preset['permissions'], 'saved' => true );
    }
    return $list;
}

/** Give every employee on a saved preset its permissions, keeping their own loyalty and merge choices. */
function yatoon_staff_portal_apply_saved_preset( $id ) {
    global $wpdb;
    $table = $wpdb->prefix . 'yatoon_staff';
    $rows  = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT id, portal_permissions FROM {$table} WHERE portal_role = %s", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    $base  = yatoon_staff_portal_role_permissions( $id );
    foreach ( $rows as $row ) {
        $keep = array_intersect( explode( ',', (string) $row->portal_permissions ), yatoon_staff_portal_explicit_permissions() );
        yatoon_db_update( $table, array( 'portal_permissions' => yatoon_normalize_staff_portal_permissions( array_merge( $base, $keep ) ) ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }
    return count( $rows );
}

add_action( 'wp_ajax_yatoon_save_staff_permission_preset', function () {
    if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
        wp_send_json_error( array( 'message' => __( 'Permission denied', 'yatoon-booking-system' ) ) );
    }
    check_ajax_referer( 'yatoon_admin_nonce', 'nonce' );
    $presets = yatoon_staff_portal_saved_presets();
    $id      = isset( $_POST['preset_id'] ) ? sanitize_key( wp_unslash( $_POST['preset_id'] ) ) : '';
    $name    = isset( $_POST['name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['name'] ) ) ) : '';
    $name    = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 60 ) : substr( $name, 0, 60 );
    $raw     = isset( $_POST['permissions'] ) ? sanitize_text_field( wp_unslash( $_POST['permissions'] ) ) : '';
    $permissions = array_values( array_diff( explode( ',', yatoon_normalize_staff_portal_permissions( $raw ) ), yatoon_staff_portal_explicit_permissions() ) );

    if ( '' !== $id ) {
        if ( ! isset( $presets[ $id ] ) ) {
            wp_send_json_error( array( 'message' => __( 'This preset no longer exists. Refresh the page.', 'yatoon-booking-system' ) ) );
        }
        if ( '' === $name ) {
            $name = $presets[ $id ]['name'];
        }
    } else {
        if ( '' === $name ) {
            wp_send_json_error( array( 'message' => __( 'Give the preset a name.', 'yatoon-booking-system' ) ) );
        }
        if ( count( $presets ) >= 20 ) {
            wp_send_json_error( array( 'message' => __( 'You can save up to 20 presets. Delete one first.', 'yatoon-booking-system' ) ) );
        }
        $next = 1;
        foreach ( array_keys( $presets ) as $key ) {
            $next = max( $next, (int) substr( $key, 2 ) + 1 );
        }
        $id = 'p_' . $next;
    }
    $lower = function_exists( 'mb_strtolower' ) ? 'mb_strtolower' : 'strtolower';
    foreach ( yatoon_staff_portal_presets_payload() as $other ) {
        if ( $other['id'] !== $id && $lower( $other['label'] ) === $lower( $name ) ) {
            wp_send_json_error( array( 'message' => __( 'A preset with this name already exists.', 'yatoon-booking-system' ) ) );
        }
    }
    $presets[ $id ] = array( 'name' => $name, 'permissions' => implode( ',', $permissions ) );
    update_option( 'yatoon_staff_permission_presets', $presets, false );
    $updated = yatoon_staff_portal_apply_saved_preset( $id );
    wp_send_json_success( array(
        'id'      => $id,
        'presets' => yatoon_staff_portal_presets_payload(),
        'updated' => $updated,
        /* translators: %d: number of employees. */
        'message' => $updated ? sprintf( _n( 'Preset saved and applied to %d employee.', 'Preset saved and applied to %d employees.', $updated, 'yatoon-booking-system' ), $updated ) : __( 'Preset saved.', 'yatoon-booking-system' ),
    ) );
} );

add_action( 'wp_ajax_yatoon_delete_staff_permission_preset', function () {
    if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
        wp_send_json_error( array( 'message' => __( 'Permission denied', 'yatoon-booking-system' ) ) );
    }
    check_ajax_referer( 'yatoon_admin_nonce', 'nonce' );
    $id      = isset( $_POST['preset_id'] ) ? sanitize_key( wp_unslash( $_POST['preset_id'] ) ) : '';
    $presets = yatoon_staff_portal_saved_presets();
    if ( ! isset( $presets[ $id ] ) ) {
        wp_send_json_error( array( 'message' => __( 'This preset no longer exists. Refresh the page.', 'yatoon-booking-system' ) ) );
    }
    unset( $presets[ $id ] );
    update_option( 'yatoon_staff_permission_presets', $presets, false );
    global $wpdb;
    // Employees keep the permissions they had; they are now listed as Custom.
    yatoon_db_update( $wpdb->prefix . 'yatoon_staff', array( 'portal_role' => 'custom' ), array( 'portal_role' => $id ), array( '%s' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    wp_send_json_success( array(
        'presets' => yatoon_staff_portal_presets_payload(),
        'message' => __( 'Preset deleted. Employees who used it keep their permissions and are now listed as Custom.', 'yatoon-booking-system' ),
    ) );
} );

function yatoon_normalize_staff_portal_permissions( $raw ) {
    $allowed = yatoon_staff_portal_permission_keys();
    $parts   = is_array($raw) ? $raw : explode(',', (string) $raw);
    $clean   = array();

    foreach ($parts as $part) {
        $key = sanitize_key(trim((string) $part));
        if (in_array($key, $allowed, true)) {
            $clean[] = $key;
        }
    }

    $clean[] = 'view_schedule';
    $clean   = array_values(array_unique($clean));

    return implode(',', $clean);
}

function yatoon_staff_portal_permissions_migration() {
    global $wpdb;
    $table = $wpdb->prefix . 'yatoon_staff';

    $exists = yatoon_db_get_var("SHOW TABLES LIKE '{$table}'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    if (!$exists) {
        return;
    }

    $has_permissions = yatoon_db_get_var("SHOW COLUMNS FROM {$table} LIKE 'portal_permissions'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    if (!$has_permissions) {
        yatoon_db_query("ALTER TABLE {$table} ADD COLUMN portal_permissions varchar(255) DEFAULT 'view_schedule,update_status,view_clients,send_messages,request_time_off' AFTER sort_order"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }
    $has_role = yatoon_db_get_var("SHOW COLUMNS FROM {$table} LIKE 'portal_role'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    if (!$has_role) {
        yatoon_db_query("ALTER TABLE {$table} ADD COLUMN portal_role varchar(20) DEFAULT 'staff' AFTER sort_order"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }
    $has_calendar_color = yatoon_db_get_var("SHOW COLUMNS FROM {$table} LIKE 'calendar_color'"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    if (!$has_calendar_color) {
        yatoon_db_query("ALTER TABLE {$table} ADD COLUMN calendar_color varchar(20) DEFAULT '' AFTER image_url"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    }
}

/**
 * 4.9.2: give existing Manager and Owner portal roles the new
 * "override availability" permission once, so managers keep being able to
 * book outside hours after the new Staff Portal checks. Runs one time only;
 * after that the permission is managed per employee in Staff settings.
 */
function yatoon_grant_override_permission_492() {
    if ( get_option( 'yatoon_staff_override_492' ) ) {
        return;
    }
    global $wpdb;
    $table = $wpdb->prefix . 'yatoon_staff';
    if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
        return;
    }
    $has_role = yatoon_db_get_col( "SHOW COLUMNS FROM {$table} LIKE 'portal_role'" );
    if ( empty( $has_role ) ) {
        return;
    }
    $rows = (array) yatoon_db_get_results( "SELECT id, portal_permissions FROM {$table} WHERE portal_role IN ('manager','owner')" );
    foreach ( $rows as $row ) {
        $permissions = explode( ',', yatoon_normalize_staff_portal_permissions( $row->portal_permissions ) );
        if ( in_array( 'override_availability', $permissions, true ) ) {
            continue;
        }
        $permissions[] = 'override_availability';
        yatoon_db_update( $table, array( 'portal_permissions' => implode( ',', $permissions ) ), array( 'id' => (int) $row->id ), array( '%s' ), array( '%d' ) );
    }
    update_option( 'yatoon_staff_override_492', '1', false );
}
add_action( 'admin_init', 'yatoon_grant_override_permission_492' );
