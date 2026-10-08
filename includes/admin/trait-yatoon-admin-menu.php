<?php
/**
 * Admin menu registration and the page renderers behind each menu entry.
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

trait YATOON_Admin_Menu {

    /**
     * Add admin menu
     * PRO menu items - show Pro: in Free version
     */
    public function add_admin_menu() {
        $is_pro = function_exists('ybs_is_pro') ? ybs_is_pro() : false;
        $lock = $is_pro ? '' : ' Pro:';
        $show_advanced_menu = get_option('yatoon_show_advanced_menu', '0') === '1';
        $advanced_parent = $show_advanced_menu ? 'yatoon-booking-system' : null;
        $notification_menu_label = 'Notifications';
        if ( class_exists( 'YATOON_Notifications' ) && YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            $failed_delivery_count = YATOON_Notifications::failed_delivery_count();
            if ( $failed_delivery_count ) {
                $notification_menu_label .= sprintf(
                    ' <span class="awaiting-mod count-%1$d"><span class="pending-count">%1$d</span></span>',
                    absint( $failed_delivery_count )
                );
            }
        }

        add_menu_page(
            'Yatoon Booking',
            'Yatoon Booking',
            'yatoon_access_admin',
            'yatoon-booking-system',
            array($this, 'display_settings_page'),
            'dashicons-calendar-alt',
            30
        );

        // WordPress uses the first visible child as the top-level menu target.
        // Keep Settings first and register this parent at priority 5, before
        // tool modules register children. Their callback hook names depend on
        // the parent already existing. The App Shell renders its own nav order.
        // phpcs:disable WordPress.WP.Capabilities.Unknown -- Yatoon owns and provisions these custom capabilities.
        add_submenu_page( 'yatoon-booking-system', 'Settings', 'Settings', 'yatoon_access_admin', 'yatoon-booking-system', array($this, 'display_settings_page') );

        // -- Daily operations first, then setup, growth, and advanced tools.
        add_submenu_page( 'yatoon-booking-system', __( 'Today', 'yatoon-booking-system' ), __( 'Today', 'yatoon-booking-system' ), 'yatoon_manage_bookings', 'yatoon-dashboard', array($this, 'display_dashboard_page') );
        add_submenu_page( 'yatoon-booking-system', 'Bookings', 'Bookings', 'yatoon_manage_bookings', 'sbs-bookings', array($this, 'display_bookings_page') );
        add_submenu_page( 'yatoon-booking-system', 'Calendar', 'Calendar', 'yatoon_manage_bookings', 'yatoon-calendar', array($this, 'display_calendar_page') );
        add_submenu_page( 'yatoon-booking-system', 'Clients', 'Clients', 'yatoon_manage_clients', 'yatoon-clients', array($this, 'display_clients_page') );
        add_submenu_page( 'yatoon-booking-system', 'Services', 'Services', 'yatoon_manage_services', 'sbs-services', array($this, 'display_services_page') );
        add_submenu_page( 'yatoon-booking-system', 'Staff', 'Staff', 'yatoon_manage_staff', 'sbs-staff', array($this, 'display_staff_page') );
        // Keep Reports registered even when the optional Insights module is
        // switched off. The App Shell and dashboard both retain a Reports
        // destination, and the callback loads the report classes on demand.
        // Conditional registration otherwise leaves a visible/direct URL
        // pointing at an unregistered page, which WordPress renders as a
        // generic "Sorry, you are not allowed to access this page" error.
        add_submenu_page( 'yatoon-booking-system', 'Reports', 'Reports', 'yatoon_view_reports', 'yatoon-reports', array($this, 'display_reports_page') );
        if ( ! class_exists( 'YATOON_Feature_Modules' ) || YATOON_Feature_Modules::enabled( 'ai' ) ) { add_submenu_page( 'yatoon-booking-system', 'AI Assistant', 'AI Assistant', 'yatoon_manage_settings', 'yatoon-ai-assistant', array($this, 'display_ai_assistant_page') ); }
        add_submenu_page( 'yatoon-booking-system', 'Add-ons', 'Add-ons', 'yatoon_manage_settings', 'yatoon-addons', array($this, 'display_addons_page') );
        add_submenu_page( 'yatoon-booking-system', 'Brand & Colors', 'Brand & Colors' . $lock, 'yatoon_manage_settings', 'sbs-brand', array($this, 'display_brand_page') );
        add_submenu_page( 'yatoon-booking-system', 'Booking Channels', 'Booking Channels', 'yatoon_manage_settings', 'yatoon-booking-channels', array($this, 'display_booking_channels_page') );

        // -- Advanced/growth tools can be shown from Settings when needed.
        add_submenu_page( $advanced_parent, 'Messages', 'Messages', 'yatoon_manage_clients', 'sbs-messages', array($this, 'display_messages_page') );
        add_submenu_page( $advanced_parent, 'Waitlist', 'Waitlist', 'yatoon_manage_bookings', 'sbs-waitlist', array($this, 'display_waitlist_page') );
        add_submenu_page( $advanced_parent, 'Catalog & Gallery', 'Catalog & Gallery', 'yatoon_manage_services', 'yatoon-catalog-settings', array($this, 'display_catalog_settings_page') );
        add_submenu_page( $advanced_parent, 'Service Menu', 'Service Menu', 'yatoon_manage_services', 'yatoon-service-menu', array($this, 'display_service_menu_page') );
        add_submenu_page( $advanced_parent, 'Gift Cards', 'Gift Cards', 'yatoon_manage_commerce', 'yatoon-gift-cards', array($this, 'display_gift_cards_page') );
        add_submenu_page( $advanced_parent, 'Service Packages', 'Packages' . $lock, 'yatoon_manage_commerce', 'yatoon-packages', array($this, 'display_packages_page') );
        add_submenu_page( $advanced_parent, 'Reviews', 'Reviews *', 'yatoon_manage_marketing', 'yatoon-reviews', array($this, 'display_reviews_page') );
        add_submenu_page( $advanced_parent, 'Recurring', 'Recurring', 'yatoon_manage_bookings', 'yatoon-recurring', array($this, 'display_recurring_page') );
        add_submenu_page( $advanced_parent, 'Closed Dates', 'Closed Dates', 'yatoon_manage_bookings', 'yatoon-closed-dates', array($this, 'display_closed_dates_page') );
        add_submenu_page( $advanced_parent, 'Form Fields', 'Form Fields', 'yatoon_manage_settings', 'yatoon-form-fields', array($this, 'display_form_fields_page') );
        add_submenu_page( $advanced_parent, __( 'Help & demo', 'yatoon-booking-system' ), __( 'Help & demo', 'yatoon-booking-system' ), 'yatoon_manage_settings', 'yatoon-help', array( $this, 'display_help_page' ) );
        add_submenu_page( $advanced_parent, 'Setup Wizard', 'Setup Wizard', 'yatoon_manage_settings', 'yatoon-setup-wizard', array($this, 'display_wizard_page') );
        add_submenu_page( $advanced_parent, 'Notifications', $notification_menu_label, 'yatoon_manage_settings', 'sbs-notifications', array($this, 'display_notifications_page') );
        add_submenu_page( $advanced_parent, 'Sync Log', 'Sync Log', 'yatoon_manage_settings', 'sbs-sync-log', array($this, 'display_sync_log_page') );
        add_submenu_page( $advanced_parent, 'Blacklist', 'Blacklist', 'yatoon_manage_settings', 'sbs-blacklist', array($this, 'display_blacklist_page') );

        // -- PRO menu (shown with Pro: in Free) -------------
        add_submenu_page( $advanced_parent, 'SMS Notifications',   'SMS Notifications' . $lock, 'yatoon_manage_settings', 'sbs-sms-pro',     array($this, 'display_sms_pro_page') );
        add_submenu_page( $advanced_parent, 'Google Calendar',     'Google Calendar' . $lock, 'yatoon_manage_settings', 'sbs-gcal-pro',    array($this, 'display_gcal_pro_page') );
        add_submenu_page( $advanced_parent, 'Deposit & Prepay',    'Deposit & Prepay' . $lock, 'yatoon_manage_settings', 'yatoon-deposit-pro',   array($this, 'display_deposit_pro_page') );
        add_submenu_page( $advanced_parent, 'No-show Tracking',   'No-show Tracking' . $lock, 'yatoon_manage_bookings', 'yatoon-noshow-pro',    array($this, 'display_noshow_pro_page') );
        add_submenu_page( $advanced_parent, 'Waitlist Auto-notify','Waitlist Auto-notify' . $lock, 'yatoon_manage_bookings', 'yatoon-waitlist-pro',  array($this, 'display_waitlist_pro_page') );
        // phpcs:enable WordPress.WP.Capabilities.Unknown
    }

    public function display_wizard_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { return;
        }
        include SBS_PLUGIN_DIR . 'admin/views/setup-wizard.php';
    }

    public function display_addons_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { return;
        }
        include SBS_PLUGIN_DIR . 'admin/views/addons.php';
    }

    public function display_dashboard_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            return;
        }

        global $wpdb;
        $bookings_table = esc_sql( $wpdb->prefix . 'yatoon_bookings' );
        $services_table = esc_sql( $wpdb->prefix . 'yatoon_services' );
        $staff_table    = esc_sql( $wpdb->prefix . 'yatoon_staff' );
        $clients_table  = esc_sql( $wpdb->prefix . 'yatoon_clients' );
        $locations_table = esc_sql( $wpdb->prefix . 'yatoon_locations' );
        $front_desk_view = YATOON_Access::is_front_desk();
        $front_desk_filters = $front_desk_view ? $this->front_desk_filters_from_request( $_GET ) : array( 'status' => '', 'staff_id' => 0, 'location_id' => 0, 'search' => '' );
        $front_desk_location_id = absint( $front_desk_filters['location_id'] ?? 0 );
        if ( $front_desk_location_id && ( ! class_exists( 'YATOON_Locations' ) || ! YATOON_Locations::resolve( $front_desk_location_id ) ) ) {
            $front_desk_location_id = 0;
            $front_desk_filters['location_id'] = 0;
        }
        $front_desk_tz = yatoon_timezone( $front_desk_location_id ?: null );
        $today          = ( new DateTimeImmutable( 'now', $front_desk_tz ) )->format( 'Y-m-d' );
        $today_start    = $today . ' 00:00:00';
        $today_end      = ( new DateTimeImmutable( $today, $front_desk_tz ) )->modify( '+1 day' )->format( 'Y-m-d' ) . ' 00:00:00';
        $now_mysql      = current_time('mysql');
        $week_mysql     = gmdate('Y-m-d H:i:s', strtotime('+7 days', current_time('timestamp'))); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- display-only relative/label time, consistently paired with values stored via the same current_time()/current_time('mysql') site-local convention elsewhere in this codebase; not a stored or cross-system-compared booking time.
        $risk_cutoff    = gmdate('Y-m-d H:i:s', strtotime('-60 days', current_time('timestamp'))); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- display-only relative/label time, consistently paired with values stored via the same current_time()/current_time('mysql') site-local convention elsewhere in this codebase; not a stored or cross-system-compared booking time.
        $month_start    = gmdate('Y-m-01', current_time('timestamp')); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- display-only relative/label time, consistently paired with values stored via the same current_time()/current_time('mysql') site-local convention elsewhere in this codebase; not a stored or cross-system-compared booking time.
        $last_month_start = gmdate('Y-m-01', strtotime('-1 month', current_time('timestamp'))); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- display-only relative/label time, consistently paired with values stored via the same current_time()/current_time('mysql') site-local convention elsewhere in this codebase; not a stored or cross-system-compared booking time.
        $last_month_end   = gmdate('Y-m-t', strtotime('-1 month', current_time('timestamp'))); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- display-only relative/label time, consistently paired with values stored via the same current_time()/current_time('mysql') site-local convention elsewhere in this codebase; not a stored or cross-system-compared booking time.

        $service_count = (int) yatoon_db_get_var('SELECT COUNT(*) FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $services_table . ' WHERE is_active = 1');
        $staff_count   = (int) yatoon_db_get_var('SELECT COUNT(*) FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $staff_table . ' WHERE is_active = 1 AND is_bookable = 1');
        $onboarding_state = $this->get_onboarding_state();
        $booking_page_id = (int) get_option('yatoon_booking_page_id', 0);
        $booking_page_ok = $booking_page_id > 0 && get_post_status($booking_page_id) === 'publish';
        $booking_preview_url = $booking_page_ok ? get_permalink($booking_page_id) : '';
        if (!$booking_preview_url) {
            $booking_preview_page = get_page_by_path('booking');
            $booking_preview_url = $booking_preview_page ? get_permalink($booking_preview_page->ID) : '';
        }
        $platform = sanitize_key((string) get_option('yatoon_active_platform', 'local'));
        $platform_ready = true;
        $platform_label = 'Local mode';
        if ($platform === 'square') {
            $platform_label = 'Square sync';
            $platform_ready = YATOON_Crypto::get_option('yatoon_square_access_token', '') !== '' && get_option('yatoon_square_location_id', '') !== '';
        } elseif ($platform === 'vagaro') {
            $platform_label = 'Vagaro sync';
            $platform_ready = YATOON_Vagaro_API::is_configured();
        }
        $notifications_ready = get_option('yatoon_send_confirmation_email', '1') === '1'
            || get_option('yatoon_twilio_enabled', '0') === '1'
            || get_option('yatoon_whatsapp_cloud_enabled', '0') === '1';
        $payments_ready = get_option('yatoon_square_payments_enabled', '0') === '1'
            || get_option('yatoon_deposit_enabled', '0') === '1';
        /* translators: %d: number of active services. */
        $service_count_label = sprintf(_n('%d service', '%d services', $service_count, 'yatoon-booking-system'), $service_count);
        /* translators: %d: number of bookable staff members. */
        $staff_count_label = sprintf(_n('%d staff member', '%d staff members', $staff_count, 'yatoon-booking-system'), $staff_count);
        $setup_checklist = array(
            array(
                'label' => __('Team', 'yatoon-booking-system'),
                'ok'    => $staff_count > 0 && $onboarding_state['assigned_count'] > 0,
                'meta'  => $staff_count_label,
                'url'   => admin_url('admin.php?page=yatoon-setup-wizard&wizard_step=2'),
            ),
            array(
                'label' => __('Services', 'yatoon-booking-system'),
                'ok'    => $service_count > 0,
                'meta'  => $service_count_label,
                'url'   => admin_url('admin.php?page=yatoon-setup-wizard&wizard_step=3'),
            ),
            array(
                'label' => __('Availability', 'yatoon-booking-system'),
                'ok'    => $onboarding_state['availability_ready'],
                'meta'  => 'local' === $platform ? __('Staff bookable hours', 'yatoon-booking-system') : $platform_label,
                'url'   => admin_url('admin.php?page=yatoon-setup-wizard&wizard_step=4'),
            ),
            array(
                'label' => __('Booking page', 'yatoon-booking-system'),
                'ok'    => $booking_page_ok,
                'meta'  => $booking_page_ok ? __('Published', 'yatoon-booking-system') : __('Create or select a page', 'yatoon-booking-system'),
                'url'   => admin_url('admin.php?page=yatoon-setup-wizard&wizard_step=5'),
            ),
            array(
                'label' => __('Customer notifications', 'yatoon-booking-system'),
                'ok'    => $notifications_ready,
                'meta'  => $notifications_ready ? __('Enabled', 'yatoon-booking-system') : __('Email, SMS, and WhatsApp are off', 'yatoon-booking-system'),
                'url'   => admin_url('admin.php?page=sbs-notifications'),
            ),
            array(
                'label' => __('Payments', 'yatoon-booking-system'),
                'ok'    => $payments_ready,
                'meta'  => $payments_ready ? __('Enabled', 'yatoon-booking-system') : __('Optional', 'yatoon-booking-system'),
                'url'   => admin_url('admin.php?page=yatoon-booking-system&tab=payments'),
            ),
        );
        $setup_ready_count = count(array_filter($setup_checklist, function ( $item ) {
            return !empty($item['ok']);
        }));

        $dashboard_location_sql = $front_desk_view && $front_desk_location_id ? ' AND location_id = %d' : '';
        $dashboard_summary_args = array( $today_start, $today_end );
        if ( $dashboard_location_sql ) {
            $dashboard_summary_args[] = $front_desk_location_id;
        }
        $dashboard_summary = yatoon_db_get_row($wpdb->prepare(
            "SELECT COUNT(id) AS today_bookings,
                    SUM(CASE WHEN status = 'arrived' THEN 1 ELSE 0 END) AS today_checked_in,
                    SUM(CASE WHEN status IN ('pending','confirmed','arrived','in_progress','ACCEPTED') THEN 1 ELSE 0 END) AS today_active,
                    SUM(CASE WHEN (payment_status IS NULL OR payment_status = 'unpaid')
                                  AND status NOT LIKE 'cancelled%%'
                                  AND status NOT LIKE 'CANCELLED%%'
                                  AND status != 'DECLINED' THEN 1 ELSE 0 END) AS today_unpaid,
                    SUM(CASE WHEN status NOT LIKE 'cancelled%%' AND status NOT LIKE 'CANCELLED%%' AND status != 'DECLINED' THEN total_price ELSE 0 END) AS today_revenue
             FROM " . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . '
             WHERE start_time >= %s AND start_time < %s' . $dashboard_location_sql,
            $dashboard_summary_args
        ));

        // Month-to-date stats
        $mtd_summary = yatoon_db_get_row($wpdb->prepare(
            "SELECT COUNT(id) AS total_bookings,
                    SUM(CASE WHEN status = 'no_show' THEN 1 ELSE 0 END) AS no_show_count,
                    SUM(CASE WHEN status NOT LIKE 'cancelled%%' AND status NOT LIKE 'CANCELLED%%' AND status != 'DECLINED' AND status != 'no_show' THEN total_price ELSE 0 END) AS revenue
             FROM " . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . '
             WHERE start_time >= %s AND start_time < %s',
            $month_start . ' 00:00:00',
            $now_mysql
        ));

        // Last month revenue for comparison
        $last_month_revenue = yatoon_db_get_var($wpdb->prepare(
            'SELECT SUM(total_price) FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . "
             WHERE start_time >= %s AND start_time <= %s
               AND status NOT LIKE 'cancelled%%' AND status NOT LIKE 'CANCELLED%%' AND status != 'DECLINED' AND status != 'no_show'",
            $last_month_start . ' 00:00:00',
            $last_month_end . ' 23:59:59'
        ));

        // 7-day daily trend
        $weekly_trend = yatoon_db_get_results($wpdb->prepare(
            "SELECT DATE(start_time) AS day,
                    COUNT(id) AS bookings,
                    SUM(CASE WHEN status NOT LIKE 'cancelled%%' AND status NOT LIKE 'CANCELLED%%' AND status != 'DECLINED' AND status != 'no_show' THEN total_price ELSE 0 END) AS revenue
             FROM " . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . '
             WHERE start_time >= DATE_SUB(%s, INTERVAL 6 DAY) AND start_time < DATE_ADD(%s, INTERVAL 1 DAY)
             GROUP BY DATE(start_time)
             ORDER BY day ASC',
            $today,
            $today
        ));

        // No-show risk clients (3+ no-shows)
        $noshow_risk_clients = yatoon_db_get_var(
            'SELECT COUNT(DISTINCT customer_email) FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . "
             WHERE status = 'no_show' AND customer_email != ''
             GROUP BY customer_email HAVING COUNT(*) >= 3"
        );

        $front_desk_filter_sql     = '';
        $front_desk_filter_args    = array();
        $front_desk_staff_options  = array();
        $front_desk_location_options = class_exists( 'YATOON_Locations' ) && '1' === get_option( 'yatoon_multi_location_enabled', '0' ) ? YATOON_Locations::get_all( true ) : array();
        $front_desk_total_bookings = (int) ( $dashboard_summary->today_bookings ?? 0 );

        if ( $front_desk_view ) {
            $front_desk_filter_data = $this->front_desk_filter_sql( $front_desk_filters );
            $front_desk_filter_sql  = $front_desk_filter_data['sql'];
            $front_desk_filter_args = $front_desk_filter_data['args'];
            $front_desk_staff_options = yatoon_db_get_results( $wpdb->prepare(
                'SELECT DISTINCT b.staff_id, st.name
                 FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . ' b
                 INNER JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $staff_table . ' st ON b.staff_id = st.id
                 WHERE b.start_time >= %s AND b.start_time < %s AND b.staff_id > 0' . ( $front_desk_location_id ? ' AND b.location_id = %d' : '' ) . '
                 ORDER BY st.name ASC',
                array_values( array_filter( array( $today_start, $today_end, $front_desk_location_id ?: null ), static function ( $value ) { return null !== $value; } ) )
            ) );
            $front_desk_total_query =
                'SELECT COUNT(b.id) FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . ' b
                 LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $services_table . ' s ON b.service_id = s.id
                 WHERE b.start_time >= %s AND b.start_time < %s' . $front_desk_filter_sql;
            $front_desk_total_bookings = (int) yatoon_db_get_var( $wpdb->prepare( $front_desk_total_query, array_merge( array( $today_start, $today_end ), $front_desk_filter_args ) ) );
        }

        $today_bookings_query =
            'SELECT b.*, s.name AS service_name, s.is_addon_only AS service_is_addon, st.name AS staff_name, l.name AS location_name
             FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . ' b
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $services_table . ' s ON b.service_id = s.id
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $staff_table . ' st ON b.staff_id = st.id
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $locations_table . ' l ON b.location_id = l.id
             WHERE b.start_time >= %s AND b.start_time < %s' . ( $front_desk_view ? $front_desk_filter_sql : '' ) . '
             ORDER BY b.start_time ASC' . ( $front_desk_view ? ' LIMIT 20' : '' );
        $today_bookings_args = array( $today_start, $today_end );
        if ( $front_desk_view ) {
            $today_bookings_args = array_merge( $today_bookings_args, $front_desk_filter_args );
        }
        $today_bookings = yatoon_db_get_results( $wpdb->prepare( $today_bookings_query, $today_bookings_args ) );
        // The Front Desk retains its scoped service workflow. The owner's Today
        // list counts whole visits and keeps original rows for service actions.
        $today_booking_components = $today_bookings;
        if ( ! $front_desk_view ) {
            $today_bookings = yatoon_group_daily_appointments( $today_bookings );
            if ( $dashboard_summary ) {
                $dashboard_summary->today_bookings = count( $today_bookings );
                $dashboard_summary->today_checked_in = count( array_filter( $today_bookings, static fn( $row ) => $row->_has_arrived ) );
                $dashboard_summary->today_active = count( array_filter( $today_bookings, static fn( $row ) => $row->_has_active ) );
                $dashboard_summary->today_unpaid = count( array_filter( $today_bookings, static fn( $row ) => $row->_has_unpaid ) );
            }
        }


        $todo_unpaid = yatoon_db_get_results(
            'SELECT b.id, b.customer_name, b.customer_email, b.customer_phone, b.start_time, b.total_price, s.name AS service_name
             FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . ' b
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $services_table . " s ON b.service_id = s.id
             WHERE (b.payment_status IS NULL OR b.payment_status = 'unpaid')
               AND b.status NOT LIKE 'cancelled%'
               AND b.status NOT LIKE 'CANCELLED%'
               AND b.status != 'DECLINED'
             ORDER BY b.start_time DESC
             LIMIT 8"
        );

        $todo_recall = yatoon_db_get_results($wpdb->prepare(
            'SELECT c.customer_name, c.customer_email, c.customer_phone, MAX(b.start_time) AS last_visit, COUNT(b.id) AS visit_count
             FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $clients_table . ' c
             INNER JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . " b ON (b.customer_phone = c.customer_phone OR b.customer_email = c.customer_email)
             WHERE b.status NOT LIKE 'cancelled%%'
               AND b.status NOT LIKE 'CANCELLED%%'
               AND b.status != 'DECLINED'
             GROUP BY c.id
             HAVING last_visit < %s
                AND SUM(CASE WHEN b.start_time >= %s AND b.start_time < %s AND b.status IN ('pending','confirmed','ACCEPTED') THEN 1 ELSE 0 END) = 0
             ORDER BY last_visit ASC
             LIMIT 8",
            $risk_cutoff,
            $now_mysql,
            $week_mysql
        ));

        $failed_notification_count = 0;
        if ( YATOON_Access::can( 'yatoon_manage_settings' ) && class_exists( 'YATOON_Notifications' ) ) {
            $failed_notification_count = YATOON_Notifications::failed_delivery_count();
        }

        $recorded_receipts = array();
        $recorded_receipts_available = false;
        if ( YATOON_Access::can( 'yatoon_manage_commerce' ) ) {
            $payments_table = esc_sql( $wpdb->prefix . 'yatoon_payments' );
            $orders_table = esc_sql( $wpdb->prefix . 'yatoon_orders' );
            if ( yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $payments_table ) ) )
                && yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders_table ) ) ) ) {
                $recorded_receipts = yatoon_db_get_results( $wpdb->prepare(
                    "SELECT o.currency, SUM(CASE WHEN p.payment_type = 'refund' THEN -ABS(p.amount) ELSE p.amount END) AS collected
                     FROM {$payments_table} p INNER JOIN {$orders_table} o ON o.id = p.order_id
                     WHERE p.created_at >= %s AND p.created_at < %s
                     AND p.payment_type IN ('payment','refund')
                     AND COALESCE(p.provider_status,'') IN ('','succeeded','completed','approved')
                     GROUP BY o.currency",
                    $today_start, $today_end
                ) );
                $recorded_receipts_available = is_array( $recorded_receipts );
            }
        }

        if ( YATOON_Access::is_front_desk() ) {
            include SBS_PLUGIN_DIR . 'admin/views/dashboard-front-desk.php';
            return;
        }

        include SBS_PLUGIN_DIR . 'admin/views/dashboard.php';
    }

    /**
     * Display settings page
     */
    public function display_settings_page() {
        if ( ! YATOON_Access::can( 'yatoon_access_admin' ) ) {
            return;
        }

        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            if ( YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
                $this->display_dashboard_page();
                return;
            }
            $landing_pages = array(
                'yatoon_manage_services' => 'sbs-services',
                'yatoon_manage_staff'    => 'sbs-staff',
                'yatoon_manage_clients'  => 'yatoon-clients',
                'yatoon_view_reports'    => 'yatoon-reports',
            );
            foreach ( $landing_pages as $capability => $page_slug ) {
                if ( YATOON_Access::can( $capability ) ) {
                    wp_safe_redirect( admin_url( 'admin.php?page=' . $page_slug ) );
                    exit;
                }
            }
            return;
        }

        include SBS_PLUGIN_DIR . 'admin/views/settings.php';
    }

    public function display_ai_assistant_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            return;
        }

        include SBS_PLUGIN_DIR . 'admin/views/ai-assistant.php';
    }

    /**
     * Display services page
     */
    public function display_services_page() {
        if ( ! $this->can_manage_services() ) {
            return;
        }

        global $wpdb;
        $table_name = esc_sql( $wpdb->prefix . 'yatoon_services' );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $services = yatoon_db_get_results('SELECT * FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_name . ' ORDER BY sort_order ASC, name ASC');

        include SBS_PLUGIN_DIR . 'admin/views/services.php';
    }

    /**
     * Display staff page
     */
    public function display_staff_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
            return;
        }

        global $wpdb;
        $table_name = esc_sql( $wpdb->prefix . 'yatoon_staff' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $staff = yatoon_db_get_results('SELECT * FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_name . ' ORDER BY sort_order ASC, name ASC');

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
        $yatoon_staff_is_pro    = class_exists( 'YATOON_License' ) && YATOON_License::is_pro();
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
        $yatoon_staff_limit     = class_exists( 'YATOON_License' ) ? YATOON_License::free_limit( 'staff' ) : 2;
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
        $yatoon_staff_at_limit  = ! $yatoon_staff_is_pro && count( $staff ) >= $yatoon_staff_limit;

        include SBS_PLUGIN_DIR . 'admin/views/staff.php';
    }

    /**
     * Display bookings page
     */
    public function display_bookings_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            return;
        }

        // Keep the Bookings list consistent with the calendar and staff
        // portal, both of which reconcile Square-backed times before display.
        // The shared method is rate-limited and only runs for connected Square
        // mode when booking sync is enabled.
        if ( class_exists( 'YATOON_Staff_Portal' ) && method_exists( 'YATOON_Staff_Portal', 'maybe_auto_sync_bookings' ) ) {
            YATOON_Staff_Portal::maybe_auto_sync_bookings();
        }

        global $wpdb;
        $table_bookings = esc_sql( $wpdb->prefix . 'yatoon_bookings' );
        $table_services = esc_sql( $wpdb->prefix . 'yatoon_services' );
        $table_staff = esc_sql( $wpdb->prefix . 'yatoon_staff' );
        $table_clients = esc_sql( $wpdb->prefix . 'yatoon_clients' );
        $table_locations = esc_sql( $wpdb->prefix . 'yatoon_locations' );

        $booking_search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin list filter.
        $booking_status = isset( $_GET['booking_status'] ) ? sanitize_key( wp_unslash( $_GET['booking_status'] ) ) : 'active'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin list filter.
        $booking_design = isset( $_GET['booking_design'] ) ? sanitize_key( wp_unslash( $_GET['booking_design'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin list filter.
        $booking_location = absint( $_GET['booking_location'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin list filter.
        $booking_locations = class_exists( 'YATOON_Locations' ) && '1' === get_option( 'yatoon_multi_location_enabled', '0' ) ? YATOON_Locations::get_all( true ) : array();
        if ( $booking_location && ( ! class_exists( 'YATOON_Locations' ) || ! YATOON_Locations::resolve( $booking_location ) ) ) {
            $booking_location = 0;
        }
        $booking_page   = max( 1, absint( $_GET['booking_paged'] ?? 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin list page.
        $booking_per_page = 100;

        $allowed_statuses = array( '', 'active', 'pending', 'confirmed', 'arrived', 'in_progress', 'completed', 'no_show', 'cancelled' );
        if ( ! in_array( $booking_status, $allowed_statuses, true ) ) {
            $booking_status = 'active';
        }
        if ( ! in_array( $booking_design, array( '0', '1' ), true ) ) {
            $booking_design = '';
        }

        $where = array( '1=1' );
        $args  = array();
        if ( $booking_search !== '' ) {
            $like = '%' . $wpdb->esc_like( $booking_search ) . '%';
            $where[] = "(b.customer_name LIKE %s OR b.customer_email LIKE %s OR b.customer_phone LIKE %s OR b.group_booking_id LIKE %s OR CAST(b.id AS CHAR) LIKE %s OR s.name LIKE %s OR st.name LIKE %s OR l.name LIKE %s OR b.status LIKE %s OR b.payment_status LIKE %s)";
            $args = array_merge( $args, array_fill( 0, 10, $like ) );
        }
        $cancelled_sql = "('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','declined')";
        if ( 'active' === $booking_status ) {
            $where[] = "LOWER(b.status) NOT IN {$cancelled_sql}";
        } elseif ( 'cancelled' === $booking_status ) {
            $where[] = "LOWER(b.status) IN {$cancelled_sql}";
        } elseif ( $booking_status !== '' ) {
            $where[] = 'LOWER(b.status) = %s';
            $args[]  = $booking_status;
        }
        if ( $booking_design === '1' ) {
            $where[] = "(b.design_image_url IS NOT NULL AND b.design_image_url <> '')";
        } elseif ( $booking_design === '0' ) {
            $where[] = "(b.design_image_url IS NULL OR b.design_image_url = '')";
        }
        if ( $booking_location ) {
            $where[] = 'b.location_id = %d';
            $args[]  = $booking_location;
        }

        $base_query = ' FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_bookings . ' b
            LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_services . ' s ON b.service_id = s.id
            LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_staff . ' st ON b.staff_id = st.id
            LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_locations . ' l ON b.location_id = l.id';
        $where_query = implode( ' AND ', $where );
        // A grouped booking is one list unit.  Page it as a unit first, then
        // load every member below so a multi-service appointment is never
        // separated across pages.
        $unit_expression = yatoon_appointment_unit_sql();

        $count_query = "SELECT COUNT(DISTINCT {$unit_expression}) {$base_query} WHERE {$where_query}";
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $booking_total = (int) yatoon_db_get_var( $args ? $wpdb->prepare( $count_query, $args ) : $count_query );
        $booking_pages = max( 1, (int) ceil( $booking_total / $booking_per_page ) );
        $booking_page  = min( $booking_page, $booking_pages );
        $offset        = ( $booking_page - 1 ) * $booking_per_page;

        $units_query = "SELECT {$unit_expression} AS unit_key, MIN(b.start_time) AS unit_start {$base_query} WHERE {$where_query} GROUP BY {$unit_expression} ORDER BY unit_start DESC, unit_key DESC LIMIT %d OFFSET %d";
        $unit_args    = array_merge( $args, array( $booking_per_page, $offset ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $units = yatoon_db_get_results( $wpdb->prepare( $units_query, $unit_args ) );

        $group_ids = array();
        $square_ids = array();
        $solo_ids  = array();
        foreach ( (array) $units as $unit ) {
            $key = (string) $unit->unit_key;
            if ( strpos( $key, 'group:' ) === 0 ) {
                $group_ids[] = substr( $key, 6 );
            } elseif ( strpos( $key, 'square:' ) === 0 ) {
                $square_ids[] = substr( $key, 7 );
            } elseif ( strpos( $key, 'booking:' ) === 0 ) {
                $solo_ids[] = absint( substr( $key, 8 ) );
            }
        }

        $bookings = array();
        if ( $group_ids || $square_ids || $solo_ids ) {
            $detail_where = array();
            $detail_args  = array();
            if ( $group_ids ) {
                $detail_where[] = 'b.group_booking_id IN (' . implode( ',', array_fill( 0, count( $group_ids ), '%s' ) ) . ')';
                $detail_args    = array_merge( $detail_args, $group_ids );
            }
            if ( $square_ids ) {
                $detail_where[] = "((b.group_booking_id IS NULL OR b.group_booking_id = '') AND b.square_booking_id IN (" . implode( ',', array_fill( 0, count( $square_ids ), '%s' ) ) . '))';
                $detail_args = array_merge( $detail_args, $square_ids );
            }
            if ( $solo_ids ) {
                $detail_where[] = 'b.id IN (' . implode( ',', array_fill( 0, count( $solo_ids ), '%d' ) ) . ')';
                $detail_args    = array_merge( $detail_args, $solo_ids );
            }
            $detail_query = 'SELECT b.*, s.name AS service_name, s.is_addon_only AS service_is_addon, st.name AS staff_name, l.name AS location_name, c.id AS client_id
                FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_bookings . ' b
                LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_services . ' s ON b.service_id = s.id
                LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_staff . ' st ON b.staff_id = st.id
                LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_locations . ' l ON b.location_id = l.id
                LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_clients . ' c ON c.id = (
                    SELECT c2.id FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table_clients . " c2
                    WHERE (c2.customer_email != '' AND c2.customer_email = b.customer_email)
                       OR (c2.customer_phone != '' AND c2.customer_phone = b.customer_phone)
                    ORDER BY c2.updated_at DESC LIMIT 1
                )
                WHERE (" . implode( ' OR ', $detail_where ) . ")
                ORDER BY b.start_time DESC, b.id DESC";
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $bookings = yatoon_db_get_results( $wpdb->prepare( $detail_query, $detail_args ) );
        }

        include SBS_PLUGIN_DIR . 'admin/views/bookings.php';
    }

    /**
     * Display staff calendar page
     */
    public function display_calendar_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            return;
        }

        if ( class_exists( 'YATOON_Staff_Portal' ) && method_exists( 'YATOON_Staff_Portal', 'maybe_auto_sync_bookings' ) ) {
            YATOON_Staff_Portal::maybe_auto_sync_bookings();
        }

        global $wpdb;
        $calendar_locations  = array();
        $calendar_location   = null;
        $calendar_location_id = 0;
        if ( class_exists( 'YATOON_Locations' ) && '1' === get_option( 'yatoon_multi_location_enabled', '0' ) ) {
            $calendar_locations = YATOON_Locations::get_all( true );
            $requested_location = absint( $_GET['location_id'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only calendar filter.
            $calendar_location  = $requested_location ? YATOON_Locations::resolve( $requested_location ) : YATOON_Locations::resolve();
            if ( ! $calendar_location ) {
                $calendar_location = YATOON_Locations::resolve();
            }
            $calendar_location_id = absint( $calendar_location->id ?? 0 );
        }
        $tz_obj = yatoon_timezone( $calendar_location_id ?: null );
        $calendar_timezone_name = $tz_obj->getName();
        $calendar_today = ( new DateTimeImmutable( 'now', $tz_obj ) )->format( 'Y-m-d' );
        $date = isset($_GET['date']) ? sanitize_text_field(wp_unslash($_GET['date'])) : $calendar_today;
        if ( ! yatoon_is_valid_date( $date ) ) {
            $date = $calendar_today;
        }

        $staff = yatoon_db_get_results("SELECT * FROM {$wpdb->prefix}yatoon_staff WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

        // Filter out staff hidden from calendar view
        $hidden_staff_raw = get_option( 'yatoon_calendar_hidden_staff', '' );
        $hidden_staff_ids = array_filter( array_map( 'intval', explode( ',', $hidden_staff_raw ) ) );
        if ( ! empty( $hidden_staff_ids ) ) {
            $staff = array_values( array_filter( $staff, function ( $s ) use ( $hidden_staff_ids ) {
                return ! in_array( intval( $s->id ), $hidden_staff_ids, true );
            } ) );
        }
        if ( $calendar_location_id && class_exists( 'YATOON_Staff_Locations' ) ) {
            $staff = array_values( array_filter( $staff, static function ( $person ) use ( $calendar_location_id ) {
                return YATOON_Staff_Locations::works_at_location( $person->id, $calendar_location_id );
            } ) );
        }

        // Use the exact same time-range approach the Staff Portal uses (a
        // precise start/end timestamp bound in the site's timezone) instead
        // of comparing with MySQL's DATE() function, so this page can never
        // show a different set of bookings for the same day than the Staff
        // Portal does for the same staff member.
        $range_start = new DateTime( $date . ' 00:00:00', $tz_obj );
        $range_end   = clone $range_start;
        $range_end->modify( '+1 day' );
        $start_dt    = $range_start->format( 'Y-m-d H:i:s' );
        $end_dt      = $range_end->format( 'Y-m-d H:i:s' );

        $location_where = $calendar_location_id ? ' AND b.location_id = %d' : '';
        // Rows keep their wall-clock value in booking_timezone. Read a wide
        // enough candidate range, then normalize each row to the calendar's
        // timezone below; comparing local strings from different zones can
        // otherwise move a visit by several hours (or across midnight).
        $booking_query_start = ( clone $range_start )->modify( '-2 days' )->format( 'Y-m-d H:i:s' );
        $booking_query_end   = ( clone $range_end )->modify( '+2 days' )->format( 'Y-m-d H:i:s' );
        $booking_args   = array( $booking_query_end, $booking_query_start );
        if ( $calendar_location_id ) {
            $booking_args[] = $calendar_location_id;
        }
        $bookings = yatoon_db_get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT b.*, s.name AS service_name, st.name AS staff_name, l.name AS location_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON b.service_id = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st ON b.staff_id = st.id
             LEFT JOIN {$wpdb->prefix}yatoon_locations l ON b.location_id = l.id
             WHERE b.start_time < %s
             AND b.end_time > %s
             {$location_where}
             AND LOWER(b.status) NOT IN ('cancelled','canceled','cancelled_by_customer','canceled_by_customer','cancelled_by_seller','canceled_by_seller','declined')
             ORDER BY b.start_time ASC",
            $booking_args
        ));

        // Stored appointment wall times belong to their own booking timezone.
        // Normalize before laying cards onto this location's calendar axis.
        $calendar_bookings = array();
        foreach ( (array) $bookings as $booking ) {
            try {
                $booking_tz = ! empty( $booking->booking_timezone )
                    ? new DateTimeZone( $booking->booking_timezone )
                    : $tz_obj;
                $booking_start = ( new DateTimeImmutable( $booking->start_time, $booking_tz ) )->setTimezone( $tz_obj );
                $booking_end   = ( new DateTimeImmutable( $booking->end_time, $booking_tz ) )->setTimezone( $tz_obj );
                if ( $booking_end <= $range_start || $booking_start >= $range_end ) {
                    continue;
                }
                $booking->start_time = $booking_start->format( 'Y-m-d H:i:s' );
                $booking->end_time = $booking_end->format( 'Y-m-d H:i:s' );
                $booking->booking_timezone = $tz_obj->getName();
                $calendar_bookings[] = $booking;
            } catch ( Exception $exception ) {
                continue;
            }
        }
        $bookings = $calendar_bookings;

        // One batch enriches calendar cards with selected variations/add-ons.
        if ($bookings) {
            $booking_ids = array_map('absint', wp_list_pluck($bookings, 'id'));
            $placeholders = implode(',', array_fill(0, count($booking_ids), '%d'));
            $selected_options = yatoon_db_get_results($wpdb->prepare(
                "SELECT bo.booking_id, so.name FROM {$wpdb->prefix}yatoon_booking_options bo
                 JOIN {$wpdb->prefix}yatoon_service_options so ON so.id = bo.option_id
                 WHERE bo.booking_id IN ($placeholders) ORDER BY so.sort_order ASC, so.id ASC",
                $booking_ids
            ));
            $option_labels = array();
            foreach ((array) $selected_options as $selection) { $option_labels[(int) $selection->booking_id][] = $selection->name; }
            foreach ($bookings as $booking) {
                $booking->option_names = implode(', ', array_unique($option_labels[(int) $booking->id] ?? array()));
            }
        }
        $bookings = yatoon_calendar_group_staff_bookings($bookings);

        // The time grid paints the existing business-hours model as neutral
        // working time and everything outside it as unavailable. Blank grid
        // space is deliberately not labelled "Available" because service,
        // employee, location and shared-resource validation remains the
        // responsibility of the existing availability engine.
        $calendar_day_hours = YATOON_Business_Hours::get_day_hours( $date, $tz_obj );

        $calendar_time_off = array();
        foreach ( (array) $staff as $person ) {
            $staff_id = (int) $person->id;
            foreach ( YATOON_Business_Hours::get_staff_time_off_blocks( $staff_id, $tz_obj ) as $block ) {
                if ( $block['start'] >= $range_end || $block['end'] <= $range_start ) {
                    continue;
                }
                $rule = $block['is_all_day']
                    ? $block['start']->format( 'Y-m-d' ) . '|all_day'
                    : $block['start']->format( 'Y-m-d H:i' ) . '|' . $block['end']->format( 'Y-m-d H:i' );
                if ( '' !== $block['reason'] ) {
                    $rule .= '|' . $block['reason'];
                }
                $block['key'] = YATOON_Business_Hours::time_off_rule_key( $rule );
                $calendar_time_off[ $staff_id ][] = $block;
            }
        }

        $calendar_resource_usage = array();
        if ( class_exists( 'YATOON_Resources' ) && ( ! class_exists( 'YATOON_Feature_Modules' ) || YATOON_Feature_Modules::enabled( 'resources' ) ) ) {
            $calendar_resource_usage = YATOON_Resources::calendar_usage( $range_start, $range_end );
        }

        include SBS_PLUGIN_DIR . 'admin/views/calendar.php';
    }

    /**
     * Display reports page
     */
    public function display_reports_page() {
        if ( ! YATOON_Access::can( 'yatoon_view_reports' ) ) {
            return;
        }

        // Reports remains a valid admin destination regardless of the runtime
        // profile. Load its optional query/export classes only when needed so
        // disabling Insights never produces a missing-class or empty route.
        if ( class_exists( 'YATOON_Feature_Modules' ) && ! class_exists( 'YATOON_Reporting' ) ) {
            YATOON_Feature_Modules::ensure_loaded( 'insights' );
        }

        global $wpdb;
        $date_from = isset($_GET['date_from']) ? sanitize_text_field(wp_unslash($_GET['date_from'])) : gmdate('Y-m-d', strtotime('-29 days', current_time('timestamp'))); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- display-only relative/label time, consistently paired with values stored via the same current_time()/current_time('mysql') site-local convention elsewhere in this codebase; not a stored or cross-system-compared booking time.
        $date_to = isset($_GET['date_to']) ? sanitize_text_field(wp_unslash($_GET['date_to'])) : current_time('Y-m-d');

        if ( ! yatoon_is_valid_date( $date_from ) ) {
            $date_from = gmdate('Y-m-d', strtotime('-29 days', current_time('timestamp'))); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- display-only relative/label time, consistently paired with values stored via the same current_time()/current_time('mysql') site-local convention elsewhere in this codebase; not a stored or cross-system-compared booking time.
        }
        if ( ! yatoon_is_valid_date( $date_to ) ) {
            $date_to = current_time('Y-m-d');
        }
        if ($date_from > $date_to) {
            $tmp = $date_from;
            $date_from = $date_to;
            $date_to = $tmp;
        }

        $bookings_table = esc_sql( $wpdb->prefix . 'yatoon_bookings' );
        $services_table = esc_sql( $wpdb->prefix . 'yatoon_services' );
        $staff_table = esc_sql( $wpdb->prefix . 'yatoon_staff' );
        $like_cancelled_lower = 'cancelled%';
        $like_cancelled_upper = 'CANCELLED%';
        $range_start_mysql = $date_from . ' 00:00:00';
        $range_end_mysql = ( new DateTimeImmutable( $date_to, yatoon_timezone() ) )->modify( '+1 day' )->format( 'Y-m-d' ) . ' 00:00:00';

        $summary = yatoon_db_get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT
                COUNT(id) AS total_bookings,
                SUM(CASE WHEN status IN ('completed','COMPLETED') THEN 1 ELSE 0 END) AS completed_count,
                SUM(CASE WHEN status IN ('pending','confirmed','ACCEPTED') THEN 1 ELSE 0 END) AS upcoming_count,
                SUM(CASE WHEN status IN ('no_show','NO_SHOW') THEN 1 ELSE 0 END) AS no_show_count,
                SUM(CASE WHEN status LIKE 'cancelled%%' OR status LIKE 'CANCELLED%%' OR status = 'DECLINED' THEN 1 ELSE 0 END) AS cancelled_count,
                SUM(CASE WHEN payment_status IS NULL OR payment_status = 'unpaid' THEN 1 ELSE 0 END) AS unpaid_count,
                SUM(CASE WHEN payment_status = 'paid_square_pos' THEN total_price ELSE 0 END) AS paid_square_pos_total,
                SUM(CASE WHEN status NOT LIKE 'cancelled%%' AND status NOT LIKE 'CANCELLED%%' AND status != 'DECLINED' THEN total_price ELSE 0 END) AS scheduled_revenue
             FROM " . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . '
             WHERE start_time >= %s AND start_time < %s',
            $range_start_mysql, $range_end_mysql
        ));

        $today = current_time('Y-m-d');
        $today_start = $today . ' 00:00:00';
        $today_end = ( new DateTimeImmutable( $today, yatoon_timezone() ) )->modify( '+1 day' )->format( 'Y-m-d' ) . ' 00:00:00';
        $today_summary = yatoon_db_get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT
                COUNT(id) AS booking_count,
                SUM(CASE WHEN status IN ('pending','confirmed','ACCEPTED') THEN 1 ELSE 0 END) AS active_count,
                SUM(CASE WHEN status IN ('no_show','NO_SHOW') THEN 1 ELSE 0 END) AS no_show_count,
                SUM(CASE WHEN payment_status IS NULL OR payment_status = 'unpaid' THEN 1 ELSE 0 END) AS unpaid_count,
                SUM(CASE WHEN status NOT LIKE 'cancelled%%' AND status NOT LIKE 'CANCELLED%%' AND status != 'DECLINED' THEN total_price ELSE 0 END) AS scheduled_revenue
             FROM " . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . '
             WHERE start_time >= %s AND start_time < %s',
            $today_start,
            $today_end
        ));

        $top_services = yatoon_db_get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT s.name,
                    COUNT(b.id) AS booking_count,
                    SUM(CASE WHEN b.status IN ('completed','COMPLETED') THEN 1 ELSE 0 END) AS completed_count,
                    SUM(b.total_price) AS total_revenue
             FROM " . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . ' b
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $services_table . ' s ON b.service_id = s.id
             WHERE b.start_time >= %s AND b.start_time < %s
             GROUP BY b.service_id, s.name
             ORDER BY booking_count DESC, total_revenue DESC
             LIMIT 10',
            $range_start_mysql, $range_end_mysql
        ));

        $staff_performance = yatoon_db_get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT st.name,
                    COUNT(b.id) AS booking_count,
                    SUM(CASE WHEN b.status IN ('completed','COMPLETED') THEN 1 ELSE 0 END) AS completed_count,
                    SUM(CASE WHEN b.status IN ('no_show','NO_SHOW') THEN 1 ELSE 0 END) AS no_show_count,
                    SUM(b.total_price) AS total_revenue
             FROM " . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . ' b
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $staff_table . ' st ON b.staff_id = st.id
             WHERE b.start_time >= %s AND b.start_time < %s
             GROUP BY b.staff_id, st.name
             ORDER BY booking_count DESC, total_revenue DESC
             LIMIT 10',
            $range_start_mysql, $range_end_mysql
        ));

        $range_days = max(1, (int) ( ( strtotime($date_to) - strtotime($date_from) ) / DAY_IN_SECONDS ) + 1);
        $staff_capacity_minutes = $range_days * 8 * 60;
        $staff_utilization = yatoon_db_get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT st.name,
                    COUNT(b.id) AS booking_count,
                    SUM(CASE
                        WHEN b.status NOT LIKE 'cancelled%%' AND b.status NOT LIKE 'CANCELLED%%' AND b.status != 'DECLINED'
                        THEN TIMESTAMPDIFF(MINUTE, b.start_time, b.end_time)
                        ELSE 0
                    END) AS booked_minutes,
                    SUM(CASE WHEN b.status IN ('no_show','NO_SHOW') THEN 1 ELSE 0 END) AS no_show_count,
                    SUM(b.total_price) AS total_revenue
             FROM " . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $staff_table . ' st
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . ' b ON b.staff_id = st.id AND b.start_time >= %s AND b.start_time < %s
             WHERE st.is_active = 1
             GROUP BY st.id, st.name
             ORDER BY booked_minutes DESC, booking_count DESC
             LIMIT 12',
            $range_start_mysql,
            $range_end_mysql
        ));

        $daily_breakdown = yatoon_db_get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            "SELECT DATE(start_time) AS booking_date,
                    COUNT(id) AS booking_count,
                    SUM(CASE WHEN status IN ('completed','COMPLETED') THEN 1 ELSE 0 END) AS completed_count,
                    SUM(CASE WHEN status IN ('no_show','NO_SHOW') THEN 1 ELSE 0 END) AS no_show_count,
                    SUM(total_price) AS total_revenue
             FROM " . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . '
             WHERE start_time >= %s AND start_time < %s
             GROUP BY DATE(start_time)
             ORDER BY booking_date DESC
            LIMIT 31',
            $range_start_mysql, $range_end_mysql
        ));

        $repeat_clients = (int) yatoon_db_get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM (
                SELECT COALESCE(NULLIF(customer_phone, ''), NULLIF(customer_email, ''), CONCAT('booking-', id)) AS client_key,
                       COUNT(id) AS booking_count
                FROM " . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . "
                WHERE start_time >= %s AND start_time < %s
                  AND status NOT LIKE %s
                  AND status NOT LIKE %s
                  AND status != 'DECLINED'
                GROUP BY client_key
                HAVING booking_count > 1
             ) repeat_rows",
            $range_start_mysql,
            $range_end_mysql,
            $like_cancelled_lower,
            $like_cancelled_upper
        ) );

        $now_mysql       = current_time( 'mysql' );
        $next_week_mysql = gmdate( 'Y-m-d H:i:s', strtotime( '+7 days', current_time( 'timestamp' ) ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- display-only relative/label time, consistently paired with values stored via the same current_time()/current_time('mysql') site-local convention elsewhere in this codebase; not a stored or cross-system-compared booking time.
        $risk_cutoff     = gmdate( 'Y-m-d H:i:s', strtotime( '-60 days', current_time( 'timestamp' ) ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- display-only relative/label time, consistently paired with values stored via the same current_time()/current_time('mysql') site-local convention elsewhere in this codebase; not a stored or cross-system-compared booking time.

        $upcoming_7_days = (int) yatoon_db_get_var( $wpdb->prepare(
            'SELECT COUNT(id)
             FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . "
             WHERE start_time >= %s
               AND start_time < %s
               AND status IN ('pending','confirmed','ACCEPTED')",
            $now_mysql,
            $next_week_mysql
        ) );

        $unpaid_followups = yatoon_db_get_results(
            'SELECT b.id, b.customer_name, b.customer_phone, b.customer_email, b.start_time, b.total_price, b.payment_status,
                    s.name AS service_name
             FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . ' b
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $services_table . " s ON b.service_id = s.id
             WHERE (b.payment_status IS NULL OR b.payment_status = 'unpaid')
               AND b.status NOT LIKE 'cancelled%'
               AND b.status NOT LIKE 'CANCELLED%'
               AND b.status != 'DECLINED'
             ORDER BY b.start_time DESC
             LIMIT 12"
        );

        $upcoming_bookings = yatoon_db_get_results( $wpdb->prepare(
            'SELECT b.id, b.customer_name, b.customer_phone, b.customer_email, b.start_time, b.total_price,
                    s.name AS service_name, st.name AS staff_name
             FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . ' b
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $services_table . ' s ON b.service_id = s.id
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $staff_table . " st ON b.staff_id = st.id
             WHERE b.start_time >= %s
               AND b.start_time < %s
               AND b.status IN ('pending','confirmed','ACCEPTED')
             ORDER BY b.start_time ASC
             LIMIT 12",
            $now_mysql,
            $next_week_mysql
        ) );

        $clients_table = esc_sql( $wpdb->prefix . 'yatoon_clients' );
        $at_risk_clients = yatoon_db_get_results( $wpdb->prepare(
            'SELECT c.customer_name, c.customer_email, c.customer_phone,
                    MAX(b.start_time) AS last_visit,
                    COUNT(b.id) AS visit_count,
                    SUM(b.total_price) AS lifetime_value
             FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $clients_table . ' c
             INNER JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . " b
                ON (b.customer_phone = c.customer_phone OR b.customer_email = c.customer_email)
             WHERE b.status NOT LIKE %s
               AND b.status NOT LIKE %s
               AND b.status != 'DECLINED'
             GROUP BY c.id
             HAVING last_visit < %s
                AND SUM(CASE WHEN b.start_time >= %s AND b.status IN ('pending','confirmed','ACCEPTED') THEN 1 ELSE 0 END) = 0
             ORDER BY last_visit ASC
             LIMIT 12",
            $like_cancelled_lower,
            $like_cancelled_upper,
            $risk_cutoff,
            $now_mysql
        ) );

        $advanced_metrics = class_exists( 'YATOON_Reporting' ) ? YATOON_Reporting::collect( $date_from, $date_to ) : array();

        include SBS_PLUGIN_DIR . 'admin/views/reports.php';
    }

    /**
     * Display sync log page
     */
    public function display_sync_log_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            return;
        }

        $logs = get_option('yatoon_sync_logs', array());
        $logs = array_slice(array_reverse($logs), 0, 50);

        include SBS_PLUGIN_DIR . 'admin/views/sync-log.php';
    }

    /**
     * Display contact messages page
     */
    public function display_messages_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_clients' ) ) {
            return;
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_contact_messages' );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $messages = yatoon_db_get_results('SELECT * FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . ' ORDER BY created_at DESC LIMIT 100');

        include SBS_PLUGIN_DIR . 'admin/views/messages.php';
    }

    public function display_notifications_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { return;
        }
        // The Notifications screen is always registered, but
        // class-yatoon-notifications.php only loads when the "notifications"
        // module is enabled. Load it on demand so opening the settings screen
        // with the module switched off cannot fatal.
        if ( ! class_exists( 'YATOON_Notifications' ) ) {
            YATOON_Feature_Modules::ensure_loaded( 'notifications' );
        }
        require_once YATOON_PLUGIN_DIR . 'admin/views/notifications.php';
    }

    public function display_clients_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_clients' ) ) { return;
        }
        require_once YATOON_PLUGIN_DIR . 'admin/views/clients.php';
    }

    public function display_waitlist_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            return;
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_waitlist' );
        $waitlist_locations = class_exists('YATOON_Locations') ? YATOON_Locations::get_all(false) : array();
        $waitlist_location_id = isset($_GET['waitlist_location']) ? absint(wp_unslash($_GET['waitlist_location'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin filter.
        $waitlist_location_ids = array_map('absint', wp_list_pluck($waitlist_locations, 'id'));
        if ($waitlist_location_id && !in_array($waitlist_location_id, $waitlist_location_ids, true)) {
            $waitlist_location_id = 0;
        }
        $waitlist_where = "WHERE w.status = 'active'";
        if ($waitlist_location_id) {
            $waitlist_where .= $wpdb->prepare(' AND w.location_id = %d', $waitlist_location_id);
        }
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $waitlist = yatoon_db_get_results('
            SELECT w.*, s.name as service_name, st.name as staff_name, l.name as location_name, l.is_active as location_is_active
            FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . " w
            LEFT JOIN {$wpdb->prefix}yatoon_services s ON w.service_id = s.id
            LEFT JOIN {$wpdb->prefix}yatoon_staff st ON w.staff_id = st.id
            LEFT JOIN {$wpdb->prefix}yatoon_locations l ON w.location_id = l.id
            {$waitlist_where}
            ORDER BY w.created_at DESC
        ");

        include SBS_PLUGIN_DIR . 'admin/views/waitlist.php';
    }

    public function display_gift_cards_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_commerce' ) ) { return;
        }
        global $wpdb;
        include SBS_PLUGIN_DIR . 'admin/views/gift-cards.php';
    }

    public function display_form_fields_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { return;
        }
        global $wpdb;
        $fields = yatoon_db_get_results("SELECT * FROM {$wpdb->prefix}yatoon_form_fields ORDER BY sort_order ASC, id ASC");
        include SBS_PLUGIN_DIR . 'admin/views/form-fields.php';
    }

    public function display_packages_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_commerce' ) ) { return;
        }
        $is_pro = class_exists('YATOON_License') && YATOON_License::is_pro();
        if (!$is_pro) {
        self::render_pro_gate( __( 'Service Packages', 'yatoon-booking-system' ), __( 'Sell pre-paid session bundles (e.g. Buy 5 manicures, get 1 free). Clients redeem sessions at booking. Requires an active Pro license.', 'yatoon-booking-system' ) );
            return;
        }
        global $wpdb;
        $packages  = yatoon_db_get_results("SELECT p.*, s.name AS service_name FROM {$wpdb->prefix}yatoon_packages p LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = p.service_id ORDER BY p.created_at DESC");
        $services  = yatoon_db_get_results("SELECT id, name FROM {$wpdb->prefix}yatoon_services WHERE is_active = 1 ORDER BY sort_order ASC");
        include SBS_PLUGIN_DIR . 'admin/views/packages.php';
    }

    public function display_catalog_settings_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_services' ) ) { return;
        }
        if (isset($_POST['yatoon_catalog_save']) && check_admin_referer('yatoon_catalog_settings')) {
            update_option('yatoon_catalog_cols',          sanitize_text_field($_POST['catalog_cols'] ?? '3'));
            update_option('yatoon_catalog_show_price',    isset($_POST['show_price']) ? '1' : '0');
            update_option('yatoon_catalog_show_duration', isset($_POST['show_duration']) ? '1' : '0');
            update_option('yatoon_catalog_show_desc',     isset($_POST['show_desc']) ? '1' : '0');
            update_option('yatoon_catalog_show_tabs',     isset($_POST['show_tabs']) ? '1' : '0');
            update_option('yatoon_catalog_book_label',    sanitize_text_field($_POST['book_label'] ?? 'Book Now'));
            update_option('yatoon_catalog_popup',         isset($_POST['catalog_popup']) ? '1' : '0');
            // Gallery settings
            update_option('yatoon_gallery_mode',       sanitize_text_field($_POST['gallery_mode'] ?? 'grid'));
            update_option('yatoon_gallery_cols',       max(2, min(8, intval($_POST['gallery_cols'] ?? 5))));
            update_option('yatoon_gallery_gap',        max(0, min(24, intval($_POST['gallery_gap'] ?? 6))));
            update_option('yatoon_gallery_ratio',      sanitize_text_field($_POST['gallery_ratio'] ?? '1/1'));
            update_option('yatoon_gallery_lightbox',   isset($_POST['gallery_lightbox']) ? '1' : '0');
            update_option('yatoon_gallery_height',     sanitize_text_field($_POST['gallery_height'] ?? '460px'));
            update_option('yatoon_gallery_autoplay',   isset($_POST['gallery_autoplay']) ? '1' : '0');
            update_option('yatoon_gallery_interval',   max(1000, intval($_POST['gallery_interval'] ?? 3500)));
            update_option('yatoon_gallery_captions',   isset($_POST['gallery_captions']) ? '1' : '0');
            update_option('yatoon_gallery_book_label', sanitize_text_field($_POST['gallery_book_label'] ?? 'Book Now'));
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Saved!', 'yatoon-booking-system' ) . '</p></div>';
        }
        include SBS_PLUGIN_DIR . 'admin/views/catalog-settings.php';
    }

    public function display_reviews_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_marketing' ) ) { return;
        }
        include SBS_PLUGIN_DIR . 'admin/views/reviews.php';
    }

    public function display_recurring_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) { return;
        }
        include SBS_PLUGIN_DIR . 'admin/views/recurring.php';
    }

    public function display_closed_dates_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) { return;
        }

        $saved_msg = '';
        if (isset($_POST['yatoon_closed_dates_save']) && check_admin_referer('yatoon_closed_dates_save')) {
            $raw_dates = isset($_POST['yatoon_closed_dates']) ? sanitize_textarea_field(wp_unslash($_POST['yatoon_closed_dates'])) : '';
            $label     = isset($_POST['yatoon_closed_label']) ? sanitize_text_field(wp_unslash($_POST['yatoon_closed_label'])) : '';
            update_option('yatoon_closed_dates', $raw_dates);
            update_option('yatoon_closed_label', $label);
            $saved_msg = 'Saved!';
        }

        $closed_dates = get_option('yatoon_closed_dates', '');
        $closed_label = get_option('yatoon_closed_label', __( 'We are closed on this date.', 'yatoon-booking-system' ));
        include SBS_PLUGIN_DIR . 'admin/views/closed-dates.php';
    }

    public function display_blacklist_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { return;
        }

        $proxy_errors = array();

        // Save if form submitted
        if (isset($_POST['yatoon_blacklist_save']) && check_admin_referer('yatoon_blacklist_save')) {
            update_option('yatoon_blacklist_phones', sanitize_textarea_field($_POST['yatoon_blacklist_phones'] ?? ''));
            update_option('yatoon_blacklist_emails', sanitize_textarea_field($_POST['yatoon_blacklist_emails'] ?? ''));
            update_option('yatoon_blacklist_ips',    sanitize_textarea_field($_POST['yatoon_blacklist_ips']    ?? ''));
            update_option('yatoon_max_future_bookings_per_phone', max(0, intval($_POST['yatoon_max_future_bookings'] ?? 0)));
            update_option('yatoon_rate_limit_per_ip',             max(1, intval($_POST['yatoon_rate_limit_per_ip']    ?? 10)));
            update_option('yatoon_rate_limit_minutes',            max(1, intval($_POST['yatoon_rate_limit_minutes']   ?? 10)));
            update_option('yatoon_min_submit_seconds',            max(0, intval($_POST['yatoon_min_submit_seconds']   ?? 3)));
            update_option('yatoon_turnstile_enabled', isset($_POST['yatoon_turnstile_enabled']) ? '1' : '0');
            update_option('yatoon_turnstile_fail_closed', isset($_POST['yatoon_turnstile_fail_closed']) ? '1' : '0');
            update_option('yatoon_turnstile_site_key', sanitize_text_field($_POST['yatoon_turnstile_site_key'] ?? ''));
            $new_proxy_enabled = isset($_POST['yatoon_trusted_proxy_enabled']);
            $new_proxy_header = sanitize_key(wp_unslash($_POST['yatoon_trusted_proxy_header'] ?? 'x_forwarded_for'));
            $new_proxy_ranges = sanitize_textarea_field(wp_unslash($_POST['yatoon_trusted_proxy_ranges'] ?? ''));
            $proxy_validation = YATOON_Request_Guard::validate_proxy_ranges($new_proxy_ranges);
            if (!in_array($new_proxy_header, array('auto', 'cf_connecting_ip', 'x_forwarded_for', 'x_real_ip'), true)) {
                $proxy_errors[] = $new_proxy_header;
            }
            if ($new_proxy_enabled && empty($proxy_validation['valid'])) {
                $proxy_errors[] = __('At least one valid trusted proxy IP or CIDR is required when trusted proxy mode is enabled.', 'yatoon-booking-system');
            }
            $proxy_errors = array_values(array_unique(array_merge($proxy_errors, $proxy_validation['invalid'])));
            if (empty($proxy_errors)) {
                update_option('yatoon_trusted_proxy_enabled', $new_proxy_enabled ? '1' : '0');
                update_option('yatoon_trusted_proxy_header', $new_proxy_header);
                update_option('yatoon_trusted_proxy_ranges', implode("\n", $proxy_validation['valid']));
            }
            update_option('yatoon_delete_data_on_uninstall', isset($_POST['yatoon_delete_data_on_uninstall']) ? '1' : '0');
            if (!empty($_POST['yatoon_turnstile_secret_key'])) {
                YATOON_Crypto::update_option('yatoon_turnstile_secret_key', sanitize_text_field(wp_unslash($_POST['yatoon_turnstile_secret_key'])));
            }
            update_option('yatoon_phone_lookup_enabled', isset($_POST['yatoon_phone_lookup_enabled']) ? '1' : '0');
            update_option('yatoon_phone_lookup_block_voip', isset($_POST['yatoon_phone_lookup_block_voip']) ? '1' : '0');
            if ($proxy_errors) {
                echo '<div class="notice notice-error"><p>' . esc_html(sprintf(__('Other protection settings were saved, but trusted proxy settings were not changed. Invalid entries: %s', 'yatoon-booking-system'), implode(', ', $proxy_errors))) . '</p></div>';
            } else {
                echo '<div class="notice notice-success"><p>' . esc_html__('Blacklist and protection settings saved.', 'yatoon-booking-system') . '</p></div>';
            }
        }

        $phones     = get_option('yatoon_blacklist_phones', '');
        $emails     = get_option('yatoon_blacklist_emails', '');
        $ips        = get_option('yatoon_blacklist_ips', '');
        $max_future    = intval(get_option('yatoon_max_future_bookings_per_phone', 0));
        $rate_limit    = intval(get_option('yatoon_rate_limit_per_ip',             10));
        $rate_minutes  = intval(get_option('yatoon_rate_limit_minutes',            10));
        $min_submit_seconds  = intval(get_option('yatoon_min_submit_seconds', 3));
        $turnstile_enabled   = get_option('yatoon_turnstile_enabled', '0') === '1';
        $turnstile_fail_closed = get_option('yatoon_turnstile_fail_closed', '0') === '1';
        $turnstile_site_key  = get_option('yatoon_turnstile_site_key', '');
        $trusted_proxy_enabled = get_option('yatoon_trusted_proxy_enabled', '0') === '1';
        $trusted_proxy_header  = sanitize_key(get_option('yatoon_trusted_proxy_header', 'x_forwarded_for'));
        $trusted_proxy_ranges  = get_option('yatoon_trusted_proxy_ranges', '');
        $recognized_client_ip  = YATOON_Request_Guard::client_ip();
        $remote_peer_ip        = isset($_SERVER['REMOTE_ADDR']) && filter_var(wp_unslash($_SERVER['REMOTE_ADDR']), FILTER_VALIDATE_IP) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
        $delete_data_on_uninstall = get_option('yatoon_delete_data_on_uninstall', '0') === '1';
        $phone_lookup_enabled    = get_option('yatoon_phone_lookup_enabled', '0') === '1';
        $phone_lookup_block_voip = get_option('yatoon_phone_lookup_block_voip', '0') === '1';
        $twilio_ready = !empty(get_option('yatoon_twilio_account_sid')) && !empty(YATOON_Crypto::get_option('yatoon_twilio_auth_token'));
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'Booking Protection & Blacklist', 'yatoon-booking-system' ); ?></h1>
            <p style="color:#555;max-width:700px;"><?php esc_html_e( 'Block abusive customers and limit excessive bookings. All checks run silently - blocked visitors see a generic "please call us" message.', 'yatoon-booking-system' ); ?></p>

            <form method="post">
                <?php wp_nonce_field('yatoon_blacklist_save'); ?>
                <input type="hidden" name="yatoon_blacklist_save" value="1">

                <table class="form-table" style="max-width:800px;">
                    <tr>
                        <th scope="row" style="width:220px;">
                            <label><?php esc_html_e( 'Max upcoming bookings', 'yatoon-booking-system' ); ?><br><small style="font-weight:normal;color:#777;"><?php esc_html_e( 'per phone number', 'yatoon-booking-system' ); ?></small></label>
                        </th>
                        <td>
                            <input type="number" name="yatoon_max_future_bookings" value="<?php echo esc_attr($max_future); ?>" min="0" max="50" style="width:80px;">
                            <p class="description"><?php echo wp_kses_post( __( 'Set to <strong>0 to disable</strong> this check (recommended - Square cancellations may not sync instantly). Set to a number (e.g. 5) to block a phone number from having more than that many upcoming appointments.', 'yatoon-booking-system' ) ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label><?php esc_html_e( 'IP rate limit', 'yatoon-booking-system' ); ?><br><small style="font-weight:normal;color:#777;"><?php esc_html_e( 'max attempts per window', 'yatoon-booking-system' ); ?></small></label>
                        </th>
                        <td>
                            <input type="number" name="yatoon_rate_limit_per_ip" value="<?php echo esc_attr($rate_limit); ?>" min="1" max="50" style="width:80px;">
                            <span style="margin-left:10px;color:#555;"><?php esc_html_e( 'attempts within', 'yatoon-booking-system' ); ?></span>
                            <input type="number" name="yatoon_rate_limit_minutes" value="<?php echo esc_attr($rate_minutes); ?>" min="1" max="60" style="width:70px;margin-left:8px;">
                            <span style="margin-left:6px;color:#555;"><?php esc_html_e( 'minutes', 'yatoon-booking-system' ); ?></span>
                            <p class="description"><?php echo wp_kses_post( __( 'Block the same IP after this many submissions in the time window. Default: <strong>10 attempts / 10 minutes</strong>. Prevents bots without inconveniencing real customers.', 'yatoon-booking-system' ) ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label><?php esc_html_e( 'Blocked phone numbers', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <textarea name="yatoon_blacklist_phones" rows="6" style="width:400px;font-family:monospace;"><?php echo esc_textarea($phones); ?></textarea>
                            <p class="description"><?php echo wp_kses_post( __( 'One number per line. Any format: <code>3105550000</code>, <code>(310) 555-0000</code>, <code>+1-310-555-0000</code>', 'yatoon-booking-system' ) ); ?></p>
                            <p class="description"><?php esc_html_e( 'For international numbers, include the full country code. Existing entries with only a local number need updating.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label><?php esc_html_e( 'Blocked email addresses', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <textarea name="yatoon_blacklist_emails" rows="6" style="width:400px;font-family:monospace;"><?php echo esc_textarea($emails); ?></textarea>
                            <p class="description"><?php esc_html_e( 'One email per line. Case-insensitive.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label><?php esc_html_e( 'Blocked IP addresses', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <textarea name="yatoon_blacklist_ips" rows="4" style="width:400px;font-family:monospace;"><?php echo esc_textarea($ips); ?></textarea>
                            <p class="description"><?php esc_html_e( 'One IP per line (IPv4). Use sparingly - IPs can change. Best for repeated bot attacks.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label><?php esc_html_e( 'Minimum time to submit', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <input type="number" name="yatoon_min_submit_seconds" value="<?php echo esc_attr($min_submit_seconds); ?>" min="0" max="30" style="width:70px;"> <?php esc_html_e( 'seconds', 'yatoon-booking-system' ); ?>
                            <p class="description"><?php echo wp_kses_post( __( 'Silently rejects submissions that arrive faster than a real person could fill the form - scripts that fetch the page and POST immediately get caught here. Default: <strong>3 seconds</strong>. Set to 0 to disable.', 'yatoon-booking-system' ) ); ?></p>
                        </td>
                    </tr>
                </table>

                <h2 style="margin-top:28px;"><?php esc_html_e('Trusted proxy', 'yatoon-booking-system'); ?></h2>
                <p class="description"><?php esc_html_e('Only enable this when WordPress is behind a proxy you control. Forwarded IP headers are ignored by default.', 'yatoon-booking-system'); ?></p>
                <p><strong><?php esc_html_e('Current recognized visitor IP:', 'yatoon-booking-system'); ?></strong> <code><?php echo esc_html($recognized_client_ip ?: __('Unavailable', 'yatoon-booking-system')); ?></code><?php if ($remote_peer_ip && $remote_peer_ip !== $recognized_client_ip) : ?> <span class="description"><?php echo esc_html(sprintf(__('Direct connection peer: %s', 'yatoon-booking-system'), $remote_peer_ip)); ?></span><?php endif; ?></p>
                <table class="form-table" style="max-width:800px;">
                    <tr><th scope="row"><?php esc_html_e('Enable', 'yatoon-booking-system'); ?></th><td><label><input type="checkbox" name="yatoon_trusted_proxy_enabled" value="1" <?php checked($trusted_proxy_enabled, true); ?>> <?php esc_html_e('Use forwarded client IPs only from the trusted proxy ranges below', 'yatoon-booking-system'); ?></label></td></tr>
                    <tr><th scope="row"><label for="yatoon_trusted_proxy_header"><?php esc_html_e('Client IP header', 'yatoon-booking-system'); ?></label></th><td><select id="yatoon_trusted_proxy_header" name="yatoon_trusted_proxy_header"><option value="auto" <?php selected($trusted_proxy_header, 'auto'); ?>><?php esc_html_e('Automatic', 'yatoon-booking-system'); ?></option><option value="cf_connecting_ip" <?php selected($trusted_proxy_header, 'cf_connecting_ip'); ?>>CF-Connecting-IP</option><option value="x_forwarded_for" <?php selected($trusted_proxy_header, 'x_forwarded_for'); ?>>X-Forwarded-For</option><option value="x_real_ip" <?php selected($trusted_proxy_header, 'x_real_ip'); ?>>X-Real-IP</option></select></td></tr>
                    <tr><th scope="row"><label for="yatoon_trusted_proxy_ranges"><?php esc_html_e('Trusted proxy IPs/CIDRs', 'yatoon-booking-system'); ?></label></th><td><textarea id="yatoon_trusted_proxy_ranges" name="yatoon_trusted_proxy_ranges" rows="4" class="large-text code"><?php echo esc_textarea($trusted_proxy_ranges); ?></textarea><p class="description"><?php esc_html_e('One IPv4, IPv6, or CIDR range per line. Never enter a public catch-all range.', 'yatoon-booking-system'); ?></p></td></tr>
                </table>

                <h2 style="margin-top:28px;"><?php esc_html_e('Uninstall data policy', 'yatoon-booking-system'); ?></h2>
                <p><label><input type="checkbox" name="yatoon_delete_data_on_uninstall" value="1" <?php checked($delete_data_on_uninstall, true); ?>> <strong><?php esc_html_e('Permanently delete all Yatoon business data when the plugin is uninstalled', 'yatoon-booking-system'); ?></strong></label></p>
                <p class="description"><?php esc_html_e('Off by default. Leave this unchecked to preserve appointments, customers, staff, services, settings, and integration data.', 'yatoon-booking-system'); ?></p>

                <h2 style="margin-top:28px;"><?php esc_html_e( 'Invisible bot check (Cloudflare Turnstile)', 'yatoon-booking-system' ); ?></h2>
                <?php // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- Administrator setup link; no plugin asset is offloaded. ?>
                <p style="color:#555;max-width:700px;"><?php esc_html_e( 'Adds no extra step for real customers - it runs in the background while they fill out the form. Free, and separate from the Twilio/OTP settings above.', 'yatoon-booking-system' ); ?> <a href="https://dash.cloudflare.com/?to=/:account/turnstile" target="_blank"><?php esc_html_e( 'Get free keys from Cloudflare', 'yatoon-booking-system' ); ?></a>.</p>
                <table class="form-table" style="max-width:800px;">
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Enable', 'yatoon-booking-system' ); ?></th>
                        <td><label><input type="checkbox" name="yatoon_turnstile_enabled" value="1" <?php checked($turnstile_enabled, true); ?>> <?php esc_html_e( 'Require an invisible Turnstile check before a booking is accepted', 'yatoon-booking-system' ); ?></label></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Strict mode', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label><input type="checkbox" name="yatoon_turnstile_fail_closed" value="1" <?php checked($turnstile_fail_closed, true); ?>> <?php esc_html_e( 'Block bookings when Turnstile cannot return or verify a token', 'yatoon-booking-system' ); ?></label>
                            <p class="description"><?php esc_html_e( 'Default is off so real customers are not blocked by browser extensions, script blockers, or a temporary Cloudflare/network issue. Turn this on during active bot attacks.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="yatoon_turnstile_site_key"><?php esc_html_e( 'Site Key', 'yatoon-booking-system' ); ?></label></th>
                        <td><input type="text" id="yatoon_turnstile_site_key" name="yatoon_turnstile_site_key" value="<?php echo esc_attr($turnstile_site_key); ?>" class="regular-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="yatoon_turnstile_secret_key"><?php esc_html_e( 'Secret Key', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <input type="password" name="yatoon_turnstile_secret_key" id="yatoon_turnstile_secret_key" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( yatoon_secret_placeholder( 'yatoon_turnstile_secret_key' ) ); ?>">
                            <p class="description"><?php echo esc_html( yatoon_secret_saved_note( 'yatoon_turnstile_secret_key' ) ); ?></p>
                        </td>
                    </tr>
                </table>

                <h2 style="margin-top:28px;"><?php esc_html_e( 'Automatic phone number verification', 'yatoon-booking-system' ); ?></h2>
                <p style="color:#555;max-width:700px;">
                    <?php esc_html_e( 'Checks that the phone number is real and dialable the moment a customer submits - no code to type, no extra step.', 'yatoon-booking-system' ); ?>
                    <?php if ($twilio_ready): ?>
                        <?php echo wp_kses_post( __( 'Uses the Twilio credentials already configured in the <strong>SMS</strong> tab.', 'yatoon-booking-system' ) ); ?>
                    <?php else: ?>
                        <?php echo wp_kses_post( __( '<strong>Requires Twilio Account SID + Auth Token to be set in the SMS tab first</strong> (this reuses those credentials via Twilio\'s Lookup API).', 'yatoon-booking-system' ) ); ?>
                    <?php endif; ?>
                </p>
                <table class="form-table" style="max-width:800px;">
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Enable', 'yatoon-booking-system' ); ?></th>
                        <td><label><input type="checkbox" name="yatoon_phone_lookup_enabled" value="1" <?php checked($phone_lookup_enabled, true);
disabled(!$twilio_ready); ?>> <?php esc_html_e( 'Reject bookings with an invalid or non-existent phone number', 'yatoon-booking-system' ); ?></label></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e( 'Block VOIP numbers', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label><input type="checkbox" name="yatoon_phone_lookup_block_voip" value="1" <?php checked($phone_lookup_block_voip, true);
disabled(!$twilio_ready); ?>> <?php esc_html_e( 'Also reject burner/VOIP numbers (e.g. Google Voice, TextNow)', 'yatoon-booking-system' ); ?></label>
                            <p class="description"><?php esc_html_e( 'Optional - this line-type check carries a small per-lookup fee from Twilio (a fraction of a cent). Leave off if you just want basic validity checking, which is free.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                </table>


                <p style="margin-top:20px;">
                    <button type="submit" class="button button-primary button-large"><?php esc_html_e( 'Save Protection Settings', 'yatoon-booking-system' ); ?></button>
                </p>
            </form>

            <hr style="margin:40px 0 24px;">
            <h2 style="font-size:15px;"><?php esc_html_e( 'How each layer works', 'yatoon-booking-system' ); ?></h2>
            <table style="border-collapse:collapse;max-width:680px;font-size:13px;">
                <tr style="background:#f6f7f7;">
                    <td style="padding:10px 14px;border:1px solid #ddd;font-weight:600;white-space:nowrap;"><?php esc_html_e( 'Phone format', 'yatoon-booking-system' ); ?></td>
                    <td style="padding:10px 14px;border:1px solid #ddd;"><?php esc_html_e( 'US mode accepts valid 10-digit numbers. International mode requires the country code, starting with +.', 'yatoon-booking-system' ); ?></td>
                </tr>
                <tr>
                    <td style="padding:10px 14px;border:1px solid #ddd;font-weight:600;white-space:nowrap;"><?php esc_html_e( 'Blacklist', 'yatoon-booking-system' ); ?></td>
                    <td style="padding:10px 14px;border:1px solid #ddd;"><?php esc_html_e( 'Phone, email, and IP are checked against your lists before any booking is created.', 'yatoon-booking-system' ); ?></td>
                </tr>
                <tr style="background:#f6f7f7;">
                    <td style="padding:10px 14px;border:1px solid #ddd;font-weight:600;white-space:nowrap;"><?php esc_html_e( 'IP rate limit', 'yatoon-booking-system' ); ?></td>
                    <td style="padding:10px 14px;border:1px solid #ddd;"><?php esc_html_e( 'Blocks rapid-fire submissions from the same connection. Auto-resets after 30 minutes.', 'yatoon-booking-system' ); ?></td>
                </tr>
                <tr>
                    <td style="padding:10px 14px;border:1px solid #ddd;font-weight:600;white-space:nowrap;"><?php esc_html_e( 'Future booking cap', 'yatoon-booking-system' ); ?></td>
                    <td style="padding:10px 14px;border:1px solid #ddd;"><?php esc_html_e( 'One phone number cannot hold more than your set limit of upcoming appointments at the same time.', 'yatoon-booking-system' ); ?></td>
                </tr>
            </table>
        </div>
        <?php
    }

    public function display_deposit_pro_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { return;
        }
        if (function_exists('ybs_is_pro') && ybs_is_pro()) {
            $_GET['tab'] = 'general';
            $_GET['section'] = 'deposit';
            include SBS_PLUGIN_DIR . 'admin/views/settings.php';
            return;
        }
        self::render_pro_gate(
            'Deposit & Prepay',
            __( 'Require customers to pay a deposit or full prepayment at booking time. Powered by Stripe. Requires an active Pro license.', 'yatoon-booking-system' )
        );
    }

    public function display_noshow_pro_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) { return;
        }
        if (function_exists('ybs_is_pro') && ybs_is_pro()) {
            include SBS_PLUGIN_DIR . 'admin/views/settings.php';
            return;
        }
        self::render_pro_gate(
            'No-show Tracking & Auto-deposit',
            __( 'Automatically flag clients with 3+ no-shows and require a deposit on future bookings. Requires an active Pro license.', 'yatoon-booking-system' )
        );
    }

    public function display_waitlist_pro_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) { return;
        }
        if (function_exists('ybs_is_pro') && ybs_is_pro()) {
            include SBS_PLUGIN_DIR . 'admin/views/waitlist.php';
            return;
        }
        self::render_pro_gate(
            'Waitlist Auto-notify',
            __( 'When a cancellation opens up, the plugin automatically emails the next person on the waitlist - no manual work. Requires an active Pro license.', 'yatoon-booking-system' )
        );
    }

    public function display_brand_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { return;
        }
        // Free includes one named Custom theme; Pro raises that library limit
        // to five. The page must therefore be reachable in both editions.
        include SBS_PLUGIN_DIR . 'admin/views/brand-settings.php';
    }

    public function display_sms_pro_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { return;
        }
        if (!function_exists('ybs_is_pro') || !ybs_is_pro()) {
            self::render_pro_gate('SMS Notifications', 'SMS reminders and Twilio delivery require an active Pro license.');
            return;
        }

        // PRO: show SMS settings tab directly
        $_GET['tab'] = 'sms'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- internal tab override
        include SBS_PLUGIN_DIR . 'admin/views/settings.php';
    }

    public function display_gcal_pro_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { return;
        }
        if (!function_exists('ybs_is_pro') || !ybs_is_pro()) {
        self::render_pro_gate( __( 'Google Calendar', 'yatoon-booking-system' ), __( 'Google Calendar sync requires an active Pro license.', 'yatoon-booking-system' ) );
            return;
        }

        $_GET['tab'] = 'calendar'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- internal tab override
        include SBS_PLUGIN_DIR . 'admin/views/settings.php';
    }

    public function display_staff_crud_pro_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) { return;
        }
        if (!function_exists('ybs_is_pro') || !ybs_is_pro()) {
        self::render_pro_gate( __( 'Manual Staff Management', 'yatoon-booking-system' ), __( 'Advanced staff controls require an active Pro license.', 'yatoon-booking-system' ) );
            return;
        }

        $_GET['tab'] = 'staff_crud'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- internal tab override
        include SBS_PLUGIN_DIR . 'admin/views/settings.php';
    }

    public function display_license_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        wp_safe_redirect( YBS_UPGRADE_URL );
        exit;
    }

    /**
     * Render PRO upgrade gate page - professional upsell wall
     */
    public static function render_pro_gate( $feature_name, $feature_desc = '' ) {
        $upgrade_url = defined( 'YBS_UPGRADE_URL' ) ? YBS_UPGRADE_URL : 'https://checkout.freemius.com/plugin/24668/plan/40958/';
        ?>
        <div class="wrap">
            <div style="max-width:620px; margin:60px auto; text-align:center; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;">

                <div style="display:inline-flex;align-items:center;justify-content:center;min-height:32px;padding:6px 14px;margin:0 auto 22px;border-radius:999px;background:#111827;color:#fff;font-size:12px;font-weight:800;letter-spacing:.08em;text-transform:uppercase;">
                    Yatoon Pro
                </div>

                <!-- Title -->
                <h1 style="font-size:26px;font-weight:800;color:#111;margin:0 0 12px;">
                    <?php echo esc_html( sprintf( __( '%s helps growing salons run fewer disconnected tools', 'yatoon-booking-system' ), $feature_name ) ); ?>
                </h1>

                <?php if ($feature_desc) : ?>
                <p style="font-size:16px;color:#6b7280;line-height:1.6;margin:0 0 32px;">
                    <?php echo esc_html($feature_desc); ?>
                </p>
                <?php endif; ?>

                <!-- Feature comparison -->
                <div style="background:#f9fafb;border:1px solid #e5e7eb;border-radius:16px;padding:28px;text-align:left;margin-bottom:32px;">
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:0;border-radius:8px;overflow:hidden;border:1px solid #e5e7eb;">
                        <div style="background:#fff;padding:16px;border-right:1px solid #e5e7eb;">
                            <p style="margin:0 0 12px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#9ca3af;">FREE</p>
                            <?php
                            $free_items = array(
                                __( '✓ Local WordPress booking', 'yatoon-booking-system' ),
                                __( '✓ Customer booking page', 'yatoon-booking-system' ),
                                __( '✓ Email confirmations', 'yatoon-booking-system' ),
                                __( '✓ Services, staff, and hours', 'yatoon-booking-system' ),
                                __( '✓ Client records and notes', 'yatoon-booking-system' ),
                                __( '✓ Staff portal schedule view', 'yatoon-booking-system' ),
                                __( '— Square sync', 'yatoon-booking-system' ),
                                __( '— Square online payments', 'yatoon-booking-system' ),
                                __( '— SMS reminders', 'yatoon-booking-system' ),
                                __( '— Deposits and no-show automation', 'yatoon-booking-system' ),
                            );
                            foreach ($free_items as $item) {
                                $color = strpos($item, '✓') === 0 ? '#374151' : '#9ca3af';
                                echo '<p style="margin:0 0 6px;font-size:13px;color:' . $color . ';">' . esc_html($item) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                            }
                            ?>
                        </div>
                        <div style="background:linear-gradient(160deg,#fdf2f8,#f5f3ff);padding:16px;">
                            <p style="margin:0 0 12px;font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#ec4899;">PRO *</p>
                            <?php
                            $pro_items = array(
                                __( '✓ Everything in Free', 'yatoon-booking-system' ),
                                __( '✓ Square Appointments sync', 'yatoon-booking-system' ),
                                __( '✓ Square online payments', 'yatoon-booking-system' ),
                                __( '✓ Deposits and prepay', 'yatoon-booking-system' ),
                                __( '✓ SMS via Twilio', 'yatoon-booking-system' ),
                                __( '✓ Google Calendar sync', 'yatoon-booking-system' ),
                                __( '✓ Packages and memberships', 'yatoon-booking-system' ),
                                __( '✓ No-show workflows', 'yatoon-booking-system' ),
                                __( '✓ Advanced brand controls', 'yatoon-booking-system' ),
                                __( '✓ Priority support', 'yatoon-booking-system' ),
                            );
                            foreach ($pro_items as $item) {
                                echo '<p style="margin:0 0 6px;font-size:13px;color:#374151;font-weight:500;">' . esc_html($item) . '</p>';
                            }
                            ?>
                        </div>
                    </div>
                </div>

                <!-- CTA -->
                <a href="<?php echo esc_url($upgrade_url); ?>"
                   target="_blank"
                   rel="noopener noreferrer"
                   style="display:inline-block;padding:14px 40px;background:linear-gradient(135deg,#ec4899,#a855f7);color:#fff;font-size:16px;font-weight:700;border-radius:50px;text-decoration:none;box-shadow:0 4px 16px rgba(236,72,153,.4);transition:all .2s;">
                    See Pro Pricing
                </a>
                <p style="margin:16px 0 0;font-size:13px;color:#9ca3af;">
                    Use Free for local booking. Upgrade when Square, payments, automation, and staff growth tools matter.
                </p>

            </div>
        </div>
        <?php
    }

    /** Copy-ready, trackable booking links for business and social profiles. */
    public function display_booking_channels_page() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) return;
        $booking_url = esc_url_raw( (string) get_option( 'yatoon_book_new_url', '' ) );
        if ( ! $booking_url ) {
            $page_id = absint( get_option( 'yatoon_booking_page_id', 0 ) );
            $booking_url = $page_id ? get_permalink( $page_id ) : '';
        }
        if ( ! $booking_url ) {
            $page = get_page_by_path( 'booking' );
            $booking_url = $page ? get_permalink( $page->ID ) : home_url( '/booking/' );
        }
        $channels = array(
            'google'    => array( 'Google Business Profile', 'https://business.google.com/' ),
            'instagram' => array( 'Instagram', 'https://www.instagram.com/accounts/edit/' ),
            'facebook'  => array( 'Facebook Page', 'https://business.facebook.com/' ),
        );
        ?>
        <div class="wrap sbs-admin-page"><h1><?php esc_html_e( 'Booking Channels', 'yatoon-booking-system' ); ?></h1>
        <p class="description"><?php esc_html_e( 'Use these trackable links for each profile’s Book Now button. They all open the same live Yatoon booking flow; UTM parameters keep channel reporting separate.', 'yatoon-booking-system' ); ?></p>
        <div style="display:grid;gap:14px;max-width:900px;margin-top:20px;">
        <?php foreach ( $channels as $channel => $channel_data ) :
            $link = add_query_arg( array( 'utm_source' => $channel, 'utm_medium' => 'social', 'utm_campaign' => 'online_booking', 'yatoon_channel' => $channel ), $booking_url ); ?>
            <section style="padding:18px;border:1px solid #dcdcde;border-radius:12px;background:#fff;">
                <h2 style="margin:0 0 10px;"><?php echo esc_html( $channel_data[0] ); ?></h2>
                <div style="display:flex;gap:8px;align-items:center;"><input class="regular-text yatoon-channel-link" style="flex:1;max-width:none;" readonly value="<?php echo esc_attr( $link ); ?>"><button type="button" class="button button-primary yatoon-copy-channel-link"><?php esc_html_e( 'Copy booking link', 'yatoon-booking-system' ); ?></button><a class="button" href="<?php echo esc_url( $channel_data[1] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open profile settings', 'yatoon-booking-system' ); ?> ↗</a></div>
            </section>
        <?php endforeach; ?>
        </div>
        <div class="notice notice-info inline" style="margin-top:18px;max-width:860px;"><p><strong><?php esc_html_e( 'Google Reserve note:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'A direct Book Now link works immediately. Native “Reserve with Google” inventory integration requires Google/partner approval and cannot be enabled by a WordPress plugin alone.', 'yatoon-booking-system' ); ?></p></div>
        <script>document.addEventListener('click',function(e){var b=e.target.closest('.yatoon-copy-channel-link');if(!b)return;var i=b.parentNode.querySelector('.yatoon-channel-link');i.select();if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(i.value);}else{document.execCommand('copy');}var old=b.textContent;b.textContent='Copied';setTimeout(function(){b.textContent=old;},1200);});</script>
        </div><?php
    }

    /**
     * Display service menu admin page
     */
    public function display_service_menu_page() {
        if ( ! $this->can_manage_services() ) { return;
        }
        include YATOON_PLUGIN_DIR . 'admin/views/service-menu.php';
    }
}
