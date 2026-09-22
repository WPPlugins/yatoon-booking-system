<?php
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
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
    if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_die( esc_html__( 'Permission denied', 'yatoon-booking-system' ) );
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
    if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) { wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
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
    $portal_role = isset($_POST['portal_role']) ? sanitize_key(wp_unslash($_POST['portal_role'])) : 'staff';
    if (!in_array($portal_role, array('staff', 'manager', 'owner'), true)) {
        $portal_role = 'staff';
    }
    $portal_permissions_raw = isset($_POST['portal_permissions']) ? sanitize_text_field(wp_unslash($_POST['portal_permissions'])) : 'view_schedule';
    $portal_permissions = function_exists('yatoon_normalize_staff_portal_permissions')
        ? yatoon_normalize_staff_portal_permissions($portal_permissions_raw)
        : 'view_schedule';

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

    $data = array(
        'name'        => $name,
        'email'       => $email,
        'bio'         => $bio,
        'is_active'   => $is_active,
        'is_bookable' => $is_bookable,
    );

    $formats = array('%s','%s','%s','%d','%d');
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
        if (class_exists('YATOON_Business_Hours')) {
            YATOON_Business_Hours::save_staff_time_off_rules( $id, $time_off_rules );
            if ( is_array( $weekly_hours ) && ! YATOON_Business_Hours::save_staff_hours( $id, $weekly_hours ) ) {
                wp_send_json_error(array('message' => __( 'Staff details were saved, but bookable hours could not be saved.', 'yatoon-booking-system' )));
            }
        }
        if ($manages_login) {
            yatoon_sync_staff_login_authorization($id, $allow_google, $allow_otp);
        }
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
            wp_send_json_error(array('message' => sprintf( __( 'Database error: %s', 'yatoon-booking-system' ), $wpdb->last_error )));
        }
        if (class_exists('YATOON_Business_Hours')) {
            YATOON_Business_Hours::save_staff_time_off_rules( $wpdb->insert_id, $time_off_rules );
            if ( is_array( $weekly_hours ) && ! YATOON_Business_Hours::save_staff_hours( $wpdb->insert_id, $weekly_hours ) ) {
                wp_send_json_error(array('message' => __( 'Staff member was added, but bookable hours could not be saved.', 'yatoon-booking-system' )));
            }
        }
        if ($manages_login) {
            yatoon_sync_staff_login_authorization($wpdb->insert_id, $allow_google, $allow_otp);
        }
        wp_send_json_success(array('message' => __( 'Staff member added.', 'yatoon-booking-system' ), 'id' => $wpdb->insert_id));
    }
});

/** Save the Pro Any Staff strategy from the Staff page. */
add_action('wp_ajax_yatoon_save_staff_assignment_strategy', function () {
    if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) { wp_send_json_error(array('message' => __('Permission denied.', 'yatoon-booking-system')));
    }
    check_ajax_referer('yatoon_admin_nonce', 'nonce');
    if (!function_exists('yatoon_is_pro') || !yatoon_is_pro() || !is_dir(YATOON_PLUGIN_DIR . 'includes/pro')) {
        wp_send_json_error(array('message' => __('This assignment strategy requires Pro.', 'yatoon-booking-system')));
    }
    $strategy = sanitize_key(wp_unslash($_POST['assignment_strategy'] ?? 'service_order'));
    $allowed = array('service_order', 'round_robin', 'least_loaded', 'preferred_staff', 'random');
    if (!in_array($strategy, $allowed, true)) {
        wp_send_json_error(array('message' => __('Invalid assignment strategy.', 'yatoon-booking-system')));
    }
    update_option('yatoon_assignment_strategy', $strategy, false);
    wp_send_json_success(array('message' => __('Assignment strategy saved.', 'yatoon-booking-system')));
});

/**
 * AJAX: Delete a staff member
 */
add_action('wp_ajax_yatoon_delete_staff', function () {
    if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) { wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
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
    if (empty($staff_ids)) { wp_send_json_error(array('message' => __( 'Invalid staff ID', 'yatoon-booking-system' )));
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
    if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) { wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
    }
    check_ajax_referer('yatoon_admin_nonce', 'nonce');

    global $wpdb;
    $id = intval($_GET['staff_id'] ?? 0);
    if (!$id) { wp_send_json_error(__( 'Invalid ID', 'yatoon-booking-system' ));
    }

    $member = yatoon_db_get_row($wpdb->prepare(
        "SELECT * FROM {$wpdb->prefix}yatoon_staff WHERE id = %d",
        $id
    ));

    if (!$member) { wp_send_json_error(__( 'Not found', 'yatoon-booking-system' ));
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
    register_setting('yatoon_settings', 'yatoon_phone_required',       array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_phone_mode',           array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_phone_preset_country', array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_verify_email_otp',     array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_verify_sms_otp',       array('sanitize_callback' => 'yatoon_sanitize_setting'));
    register_setting('yatoon_settings', 'yatoon_otp_expiry_minutes',   array('sanitize_callback' => 'yatoon_sanitize_setting'));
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
        'send_messages',
        'checkout',
        'request_time_off',
        'approve_time_off',
    );
}

function yatoon_staff_portal_role_permissions( $role ) {
    $staff = array(
        'view_schedule',
        'update_status',
        'view_clients',
        'send_messages',
        'request_time_off',
    );
    $manager = array_merge($staff, array(
        'view_all_schedules',
        'create_booking',
        'edit_booking',
        'cancel_booking',
        'manage_clients',
        'checkout',
        'approve_time_off',
    ));

    if ($role === 'owner') {
        return yatoon_staff_portal_permission_keys();
    }
    return $role === 'manager' ? array_values(array_unique($manager)) : $staff;
}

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
