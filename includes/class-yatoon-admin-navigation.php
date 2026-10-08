<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Compact WordPress shortcuts; keep every registered callback and capability intact. */
final class YATOON_Admin_Navigation {
    private static $entries = array();
    private static $initialized = false;

    public static function init() {
        if ( self::$initialized ) { return; }
        self::$initialized = true;
        add_action( 'admin_menu', array( __CLASS__, 'register' ), 6 );
        add_action( 'admin_menu', array( __CLASS__, 'compact' ), PHP_INT_MAX );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
        add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
        add_action( 'admin_notices', array( __CLASS__, 'render_context' ), 1 );
    }

    public static function body_class( $classes ) {
        $page = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        return in_array( $page, array( 'yatoon-tools', 'yatoon-website', 'yatoon-settings' ), true ) && YATOON_Access::can( 'yatoon_access_admin' ) ? $classes . ' yatoon-tools-screen' : $classes;
    }

    public static function register() {
        add_submenu_page( 'yatoon-booking-system', __( 'Website & growth', 'yatoon-booking-system' ), __( 'Website & growth', 'yatoon-booking-system' ), 'yatoon_access_admin', 'yatoon-website', array( __CLASS__, 'render_workspace' ) );
        add_submenu_page( 'yatoon-booking-system', __( 'Settings home', 'yatoon-booking-system' ), __( 'Settings home', 'yatoon-booking-system' ), 'yatoon_manage_settings', 'yatoon-settings', array( __CLASS__, 'render_workspace' ) );
        add_submenu_page( 'yatoon-booking-system', __( 'All tools', 'yatoon-booking-system' ), __( 'All tools', 'yatoon-booking-system' ), 'yatoon_access_admin', 'yatoon-tools', array( __CLASS__, 'render' ) );
    }

    /** Snapshot before hiding menu rows: other modules and hidden pages remain discoverable. */
    public static function compact() {
        global $submenu;
        self::$entries = array();
        foreach ( (array) $submenu as $parent => $entries ) {
            foreach ( (array) $entries as $entry ) {
                $slug = (string) ( $entry[2] ?? '' );
                if ( ( 'yatoon-booking-system' === $parent || '' === (string) $parent )
                    && preg_match( '/^(?:yatoon-|sbs-)[a-z0-9-]+$/', $slug ) ) {
                    self::$entries[ $slug ] = $entry;
                }
            }
        }
        if ( ! isset( $submenu['yatoon-booking-system'] ) ) { return; }
        // Settings stays first: WordPress uses this child as the parent's destination.
        $shortcuts = array( 'yatoon-booking-system', 'yatoon-dashboard', 'yatoon-calendar', 'yatoon-clients', 'sbs-services', 'yatoon-website', 'yatoon-tools' );
        $visible = array();
        foreach ( $shortcuts as $slug ) {
            if ( isset( self::$entries[ $slug ] ) && current_user_can( self::$entries[ $slug ][1] ) ) {
                $visible[] = self::$entries[ $slug ];
            }
        }
        // Core resolves parent-specific page hooks from the current menu row.
        // Retain the requested secondary page while inside Yatoon, where the
        // app shell replaces the WordPress rail. Do not re-register callbacks.
        $current = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        if ( ! in_array( $current, $shortcuts, true ) ) {
            foreach ( $submenu['yatoon-booking-system'] as $entry ) {
                if ( $current === $entry[2] && current_user_can( $entry[1] ) ) { $visible[] = $entry; break; }
            }
        }
        $submenu['yatoon-booking-system'] = $visible;
    }

    public static function get_registered_entries() {
        return self::$entries;
    }

    /** Build from real registrations, avoiding links to disabled/unregistered modules. */
    public static function get_tool_groups() {
        $definitions = self::workspace_definitions();
        $groups = array(); $slug_groups = array(); $nav_items = array();
        foreach ( YATOON_App_Shell::get_nav_groups( true ) as $group ) {
            foreach ( $group['items'] as $item ) { $nav_items[ $item['slug'] ] = $item; }
        }
        foreach ( $definitions as $key => $definition ) {
            $groups[ $key ] = array( 'key' => $key, 'label' => $definition['label'], 'description' => $definition['description'], 'icon' => $definition['icon'], 'keywords' => $definition['keywords'], 'items' => array() );
            foreach ( $definition['slugs'] as $slug ) { $slug_groups[ $slug ] = $key; }
        }
        foreach ( self::$entries as $slug => $entry ) {
            if ( in_array( $slug, array( 'yatoon-tools', 'yatoon-website', 'yatoon-settings' ), true ) || ! current_user_can( $entry[1] ) ) { continue; }
            if ( 'yatoon-booking-system' === $slug && ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { continue; }
            $group = $slug_groups[ $slug ] ?? 'advanced';
            // Use the original menu label for Pro badges/counts; render as escaped text.
            $label = trim( html_entity_decode( wp_strip_all_tags( (string) $entry[0] ), ENT_QUOTES, 'UTF-8' ) );
            $locked = (bool) preg_match( '/\s+Pro:$/', $label ) && 'sbs-brand' !== $slug;
            $label = preg_replace( '/\s+Pro:$/', '', $label );
            if ( 'sbs-sms-pro' === $slug ) { $label = __( 'SMS & WhatsApp', 'yatoon-booking-system' ); }
            if ( 'yatoon-addons' === $slug ) { $label = __( 'Plans & features', 'yatoon-booking-system' ); }
            $groups[ $group ]['items'][] = array( 'slug' => $slug, 'label' => $label, 'locked' => $locked, 'icon' => $nav_items[ $slug ]['icon'] ?? $groups[ $group ]['icon'], 'url' => admin_url( 'admin.php?page=' . $slug ) );
        }
        foreach ( $groups as $key => &$group ) {
            $order = array_flip( $definitions[ $key ]['slugs'] );
            usort( $group['items'], static function( $a, $b ) use ( $order ) { return ( $order[ $a['slug'] ] ?? 999 ) <=> ( $order[ $b['slug'] ] ?? 999 ); } );
        }
        unset( $group );
        return array_values( array_filter( $groups, static function( $group ) { return ! empty( $group['items'] ); } ) );
    }

    /** Shared information architecture for the rail, workspace pages and tool catalog. */
    public static function workspace_definitions() {
        return array(
            'appointments' => array( 'label' => __( 'Appointments', 'yatoon-booking-system' ), 'icon' => 'dashicons-calendar-alt', 'description' => __( 'Manage bookings, availability and appointment rules.', 'yatoon-booking-system' ), 'primary' => 'yatoon-calendar', 'keywords' => '预约 日历 候补 排班', 'slugs' => array( 'yatoon-calendar', 'sbs-bookings', 'sbs-waitlist', 'yatoon-recurring', 'yatoon-closed-dates', 'yatoon-group-sessions', 'yatoon-noshow-pro', 'yatoon-waitlist-pro', 'yatoon-dashboard' ) ),
            'customers' => array( 'label' => __( 'Customers', 'yatoon-booking-system' ), 'icon' => 'dashicons-groups', 'description' => __( 'Customer profiles, conversations and visit history.', 'yatoon-booking-system' ), 'primary' => 'yatoon-clients', 'keywords' => '客户 顾客 消息 评价 积分', 'slugs' => array( 'yatoon-clients', 'sbs-messages', 'yatoon-reviews', 'yatoon-loyalty', 'yatoon-loyalty-migration', 'yatoon-loyalty-transfer', 'sbs-blacklist', 'yatoon-cards' ) ),
            'services' => array( 'label' => __( 'Services & team', 'yatoon-booking-system' ), 'icon' => 'dashicons-tag', 'description' => __( 'Services, staff, locations and shared resources.', 'yatoon-booking-system' ), 'primary' => 'sbs-services', 'keywords' => '服务 加项 员工 技师 门店 资源', 'slugs' => array( 'sbs-services', 'sbs-staff', 'yatoon-resources', 'yatoon-staff-locations', 'yatoon-locations', 'yatoon-service-stages' ) ),
            'website' => array( 'label' => __( 'Website & growth', 'yatoon-booking-system' ), 'icon' => 'dashicons-admin-site-alt3', 'description' => __( 'Shape the booking experience, grow repeat visits and track results.', 'yatoon-booking-system' ), 'primary' => 'yatoon-website', 'keywords' => '网站 前端 表单 品牌 颜色 营销 报表 礼品卡 套餐', 'slugs' => array( 'yatoon-booking-channels', 'sbs-brand', 'yatoon-form-fields', 'yatoon-service-menu', 'yatoon-catalog-settings', 'yatoon-gift-cards', 'yatoon-packages', 'yatoon-growth-modules', 'yatoon-automations', 'yatoon-broadcasts', 'yatoon-orders', 'yatoon-dynamic-pricing', 'yatoon-cancellation-fees', 'yatoon-reports', 'yatoon-insights', 'yatoon-salon-operations' ) ),
            'settings' => array( 'label' => __( 'Settings', 'yatoon-booking-system' ), 'icon' => 'dashicons-admin-settings', 'description' => __( 'Business hours, booking rules, notifications and connections.', 'yatoon-booking-system' ), 'primary' => 'yatoon-settings', 'keywords' => '设置 营业时间 预约规则 通知 支付 集成', 'slugs' => array( 'yatoon-booking-system', 'sbs-notifications', 'sbs-sms-pro', 'sbs-gcal-pro', 'yatoon-microsoft-graph', 'yatoon-deposit-pro', 'yatoon-identity', 'yatoon-ai-assistant', 'yatoon-feature-modules', 'yatoon-setup-wizard', 'yatoon-help', 'yatoon-addons' ) ),
            'advanced' => array( 'label' => __( 'Advanced tools', 'yatoon-booking-system' ), 'icon' => 'dashicons-admin-tools', 'description' => __( 'Diagnostics, synchronization and data maintenance.', 'yatoon-booking-system' ), 'primary' => 'yatoon-tools', 'keywords' => '工具 同步 诊断 导入 日志 性能', 'slugs' => array( 'yatoon-checkout-recovery', 'yatoon-availability-diagnosis', 'yatoon-import', 'yatoon-migrate', 'yatoon-operations', 'yatoon-performance', 'sbs-sync-log' ) ),
        );
    }

    private static function current_page() {
        return isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
    }

    public static function current_workspace() {
        $page = self::current_page();
        if ( 'yatoon-booking-system' === $page ) {
            $tab = isset( $_GET['tab'] ) && is_scalar( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
            if ( 'colors' === $tab ) { return 'website'; }
            if ( 'staff_crud' === $tab ) { return 'services'; }
        }
        foreach ( self::workspace_definitions() as $key => $workspace ) {
            if ( $page === $workspace['primary'] || in_array( $page, $workspace['slugs'], true ) ) { return $key; }
        }
        return isset( self::$entries[ $page ] ) && ! in_array( $page, array( 'yatoon-dashboard', 'yatoon-tools' ), true ) ? 'advanced' : '';
    }

    /** A flat rail; secondary screens highlight their owning workspace. */
    public static function get_primary_navigation() {
        $items = array();
        $workspace_key = self::current_workspace();
        $today = self::$entries['yatoon-dashboard'] ?? null;
        if ( $today && current_user_can( $today[1] ) ) {
            $items[] = array( 'slug' => 'yatoon-dashboard', 'label' => __( 'Today', 'yatoon-booking-system' ), 'icon' => 'dashicons-admin-home' );
        }
        $groups = self::get_tool_groups();
        if ( YATOON_Access::is_front_desk() ) {
            foreach ( array( 'yatoon-calendar' => 'Calendar', 'sbs-bookings' => 'Appointments', 'yatoon-clients' => 'Customers', 'yatoon-orders' => 'Orders & Payments', 'sbs-messages' => 'Messages' ) as $slug => $label ) {
                if ( isset( self::$entries[ $slug ] ) && current_user_can( self::$entries[ $slug ][1] ) ) {
                    $items[] = array( 'slug' => $slug, 'label' => __( $label, 'yatoon-booking-system' ), 'icon' => 'dashicons-calendar-alt' );
                }
            }
            return array( array( 'label' => '', 'items' => $items ) );
        }
        $definitions = self::workspace_definitions();
        foreach ( $groups as $group ) {
            $key = $group['key'];
            if ( 'advanced' === $key ) { continue; }
            $workspace = $definitions[ $key ];
            $slug = $workspace['primary'];
            if ( ! isset( self::$entries[ $slug ] ) || ! current_user_can( self::$entries[ $slug ][1] ) ) {
                $slug = $group['items'][0]['slug'];
            }
            $items[] = array( 'slug' => $slug, 'label' => $workspace['label'], 'icon' => $workspace['icon'], 'active' => $workspace_key === $key && ! in_array( self::current_page(), array( 'yatoon-dashboard', 'yatoon-tools' ), true ) );
        }
        return array(
            array( 'label' => '', 'items' => $items ),
            array( 'label' => '', 'utility' => true, 'items' => array( array( 'slug' => 'yatoon-tools', 'label' => __( 'All tools', 'yatoon-booking-system' ), 'icon' => 'dashicons-screenoptions', 'active' => 'advanced' === $workspace_key ) ) ),
        );
    }

    /** Context links replace long lists of secondary pages in the sidebar. */
    public static function render_context() {
        if ( ! YATOON_App_Shell::is_booking_admin_page() || ! YATOON_Access::can( 'yatoon_access_admin' ) || YATOON_Access::is_front_desk() ) { return; }
        $key = self::current_workspace();
        if ( ! $key || in_array( self::current_page(), array( 'yatoon-dashboard', 'yatoon-tools', 'yatoon-website', 'yatoon-settings' ), true ) ) { return; }
        foreach ( self::get_tool_groups() as $group ) {
            if ( $group['key'] !== $key ) { continue; }
            $items = $group['items'];
            $shown = array_slice( $items, 0, 4 );
            $current = self::current_page();
            if ( 'yatoon-booking-system' === $current && in_array( $key, array( 'website', 'services' ), true ) ) {
                $current = 'website' === $key ? 'sbs-brand' : 'sbs-staff';
            }
            if ( ! in_array( $current, array_column( $shown, 'slug' ), true ) ) {
                foreach ( $items as $item ) {
                    if ( $item['slug'] === $current ) { array_pop( $shown ); $shown[] = $item; break; }
                }
            }
            $remaining = array_values( array_filter( $items, static function( $item ) use ( $shown ) { return ! in_array( $item['slug'], array_column( $shown, 'slug' ), true ); } ) );
            echo '<nav class="yat-context" aria-label="' . esc_attr( $group['label'] ) . '"><span class="yat-context-label">' . esc_html( $group['label'] ) . '</span><div class="yat-context-links">';
            foreach ( $shown as $item ) { self::render_context_link( $item, $current ); }
            if ( $remaining ) {
                echo '<details class="yat-context-more"><summary>' . esc_html__( 'More', 'yatoon-booking-system' ) . '</summary><div class="yat-context-menu">';
                foreach ( $remaining as $item ) { self::render_context_link( $item, $current ); }
                echo '</div></details>';
            }
            echo '</div></nav>';
            break;
        }
    }

    private static function render_context_link( $item, $current ) {
        echo '<a href="' . esc_url( $item['url'] ) . '"' . ( $item['slug'] === $current ? ' aria-current="page"' : '' ) . '>' . esc_html( $item['label'] ) . ( ! empty( $item['locked'] ) ? '<span class="yat-pro-badge">Pro</span>' : '' ) . '</a>';
    }

    /** Workspace pages use existing registrations, preserving access checks and URLs. */
    public static function render_workspace() {
        if ( ! YATOON_Access::can( 'yatoon_access_admin' ) ) { return; }
        $key = 'yatoon-settings' === self::current_page() ? 'settings' : 'website';
        $workspace = self::workspace_definitions()[ $key ];
        $sections = array();
        foreach ( self::get_tool_groups() as $group ) {
            if ( $key !== $group['key'] ) { continue; }
            if ( 'website' === $key ) {
                $experience_slugs = array( 'yatoon-booking-channels', 'sbs-brand', 'yatoon-form-fields', 'yatoon-service-menu', 'yatoon-catalog-settings' );
                $sections = array(
                    array( 'label' => __( 'Booking experience', 'yatoon-booking-system' ), 'description' => __( 'Booking pages, service displays and your brand.', 'yatoon-booking-system' ), 'keywords' => '网站 前端 表单 品牌 颜色', 'icon' => 'dashicons-admin-customizer', 'items' => array() ),
                    array( 'label' => __( 'Sales & repeat visits', 'yatoon-booking-system' ), 'description' => __( 'Gift cards, packages, follow-ups and customer campaigns.', 'yatoon-booking-system' ), 'keywords' => '营销 礼品卡 套餐 自动化 订单', 'icon' => 'dashicons-tickets-alt', 'items' => array() ),
                    array( 'label' => __( 'Reports & insights', 'yatoon-booking-system' ), 'description' => __( 'See booking results and business performance.', 'yatoon-booking-system' ), 'keywords' => '报表 洞察 佣金 库存', 'icon' => 'dashicons-chart-bar', 'items' => array() ),
                );
                foreach ( $group['items'] as $item ) {
                    $index = in_array( $item['slug'], $experience_slugs, true ) ? 0 : ( in_array( $item['slug'], array( 'yatoon-reports', 'yatoon-insights', 'yatoon-salon-operations' ), true ) ? 2 : 1 );
                    $sections[ $index ]['items'][] = $item;
                }
            } else {
                $sections = self::settings_sections( $group['items'] );
            }
        }
        $sections = array_values( array_filter( $sections, static function( $section ) { return ! empty( $section['items'] ); } ) );
        echo '<div class="wrap yat-tools yat-workspace" id="yatoon-tools"><header class="yat-tools-header"><div><h1>' . esc_html( $workspace['label'] ) . '</h1><p>' . esc_html( $workspace['description'] ) . '</p></div><a class="button" href="' . esc_url( admin_url( 'admin.php?page=yatoon-tools' ) ) . '">' . esc_html__( 'All tools', 'yatoon-booking-system' ) . '</a></header>';
        echo '<label class="yat-tools-search" for="yat-tools-search"><span class="dashicons dashicons-search" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Search this workspace', 'yatoon-booking-system' ) . '</span><input id="yat-tools-search" type="search" placeholder="' . esc_attr__( 'Search settings and tools…', 'yatoon-booking-system' ) . '" autocomplete="off" aria-controls="yat-tools-grid"><kbd>/</kbd></label><div class="yat-tools-grid" id="yat-tools-grid">';
        foreach ( $sections as $index => $section ) {
            echo '<section class="yat-tools-group" data-tools-group="' . absint( $index ) . '" data-tools-keywords="' . esc_attr( $section['label'] . ' ' . $section['keywords'] ) . '"><h2><span class="dashicons ' . esc_attr( $section['icon'] ) . '" aria-hidden="true"></span>' . esc_html( $section['label'] ) . '</h2><p>' . esc_html( $section['description'] ) . '</p><div class="yat-tools-links">';
            foreach ( $section['items'] as $item ) {
                echo '<a href="' . esc_url( $item['url'] ) . '" data-tools-keywords="' . esc_attr( $item['label'] . ' ' . $item['slug'] . ' ' . ( $item['keywords'] ?? '' ) ) . '"><span>' . esc_html( $item['label'] ) . ( ! empty( $item['locked'] ) ? '<small class="yat-pro-badge">Pro</small>' : '' ) . '</span><span aria-hidden="true">→</span></a>';
            }
            echo '</div></section>';
        }
        echo '</div><p class="yat-tools-empty" hidden>' . esc_html__( 'No tools match. Try another search.', 'yatoon-booking-system' ) . '</p><p class="screen-reader-text" id="yat-tools-status" role="status" aria-live="polite"></p></div>';
    }

    private static function settings_sections( $items ) {
        $sections = array(
            array( 'label' => __( 'Business & booking', 'yatoon-booking-system' ), 'description' => __( 'Set your shop details, hours and appointment policies.', 'yatoon-booking-system' ), 'keywords' => '商家 营业时间 预约规则', 'icon' => 'dashicons-calendar-alt', 'items' => array() ),
            array( 'label' => __( 'Communications', 'yatoon-booking-system' ), 'description' => __( 'Confirmations, reminders and review invitations.', 'yatoon-booking-system' ), 'keywords' => '通知 邮件 短信 提醒 评价', 'icon' => 'dashicons-bell', 'items' => array() ),
            array( 'label' => __( 'Payments & connections', 'yatoon-booking-system' ), 'description' => __( 'Connect booking platforms, payments and calendars.', 'yatoon-booking-system' ), 'keywords' => '支付 押金 集成 日历 平台', 'icon' => 'dashicons-admin-links', 'items' => array() ),
            array( 'label' => __( 'Features & setup', 'yatoon-booking-system' ), 'description' => __( 'Choose optional features and revisit setup guidance.', 'yatoon-booking-system' ), 'keywords' => '功能模块 向导 AI 助手 登录', 'icon' => 'dashicons-admin-settings', 'items' => array() ),
        );
        foreach ( $items as $item ) {
            // The canonical payment shortcut includes this alias's settings.
            if ( 'yatoon-deposit-pro' === $item['slug'] ) { continue; }
            if ( 'yatoon-booking-system' === $item['slug'] && YATOON_Access::can( 'yatoon_manage_settings' ) ) {
                $shortcuts = array(
                    array( 0, __( 'Business details', 'yatoon-booking-system' ), 'general&section=overview', 'general shop business currency timezone 商家 时区 货币' ),
                    array( 0, __( 'Business hours', 'yatoon-booking-system' ), 'hours', 'hours schedule breaks 营业时间 排班 休息' ),
                    array( 0, __( 'Booking rules & policies', 'yatoon-booking-system' ), 'general&section=rules', 'rules policy consent 预约规则 政策 同意' ),
                    array( 0, __( 'Customer self-service', 'yatoon-booking-system' ), 'customer_self_service', 'reschedule cancellation customer portal 改期 取消 客户门户' ),
                    array( 1, __( 'Email settings', 'yatoon-booking-system' ), 'email', 'email 邮件 发件人' ),
                    array( 2, __( 'Booking platforms', 'yatoon-booking-system' ), 'general&section=platform', 'local square vagaro platform 平台' ),
                    array( 2, __( 'Payment methods & deposits', 'yatoon-booking-system' ), 'general&section=deposit', 'payments stripe paypal deposit 支付 押金 预付' ),
                    array( 2, __( 'Integrations', 'yatoon-booking-system' ), 'integrations', 'webhooks zoom google meet woocommerce 集成 自动化' ),
                );
                foreach ( $shortcuts as $shortcut ) {
                    $sections[ $shortcut[0] ]['items'][] = array( 'slug' => 'yatoon-booking-system', 'label' => $shortcut[1], 'locked' => ! ( function_exists( 'ybs_is_pro' ) && ybs_is_pro() ) && in_array( $shortcut[2], array( 'general&section=deposit', 'integrations' ), true ), 'url' => admin_url( 'admin.php?page=yatoon-booking-system&tab=' . $shortcut[2] ), 'keywords' => $shortcut[3] );
                }
                continue;
            }
            $index = in_array( $item['slug'], array( 'sbs-notifications', 'sbs-sms-pro' ), true ) ? 1 : ( in_array( $item['slug'], array( 'sbs-gcal-pro', 'yatoon-microsoft-graph', 'yatoon-deposit-pro' ), true ) ? 2 : 3 );
            $sections[ $index ]['items'][] = $item;
        }
        if ( YATOON_Access::can( 'yatoon_manage_settings' ) ) {
            $sections[3]['items'][] = array( 'slug' => 'yatoon-tools', 'label' => __( 'Advanced tools & maintenance', 'yatoon-booking-system' ), 'url' => admin_url( 'admin.php?page=yatoon-tools' ) . '#advanced', 'keywords' => 'import export diagnostics backup restore sync logs 导入 导出 诊断 备份 恢复 同步 日志' );
        }
        return $sections;
    }


    public static function enqueue() {
        $page = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // Read-only screen selection.
        if ( ! YATOON_App_Shell::is_booking_admin_page() || ! YATOON_Access::can( 'yatoon_access_admin' ) ) { return; }
        wp_enqueue_style( 'yatoon-admin-tools', SBS_PLUGIN_URL . 'assets/css/admin-tools.css', array( 'yatoon-admin-mobile' ), YATOON_INTERNAL_BUILD );
        wp_enqueue_script( 'yatoon-admin-tools', SBS_PLUGIN_URL . 'assets/js/admin-tools.js', array(), YATOON_INTERNAL_BUILD, true );
    }

    public static function render() {
        if ( ! YATOON_Access::can( 'yatoon_access_admin' ) ) { return; }
        $groups = self::get_tool_groups();
        echo '<div class="wrap yat-tools" id="yatoon-tools"><header class="yat-tools-header"><div><h1>' . esc_html__( 'All tools', 'yatoon-booking-system' ) . '</h1><p>' . esc_html__( 'Find the right place to manage your salon.', 'yatoon-booking-system' ) . '</p></div></header>';
        echo '<label class="yat-tools-search" for="yat-tools-search"><span class="dashicons dashicons-search" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Search tools', 'yatoon-booking-system' ) . '</span><input id="yat-tools-search" type="search" placeholder="' . esc_attr__( 'Search tools or a category…', 'yatoon-booking-system' ) . '" autocomplete="off" aria-controls="yat-tools-grid"><kbd>/</kbd></label>';
        echo '<nav class="yat-tools-tabs" aria-label="' . esc_attr__( 'Tool categories', 'yatoon-booking-system' ) . '"><button type="button" data-tools-filter="all" aria-pressed="true">' . esc_html__( 'All', 'yatoon-booking-system' ) . '</button>';
        foreach ( $groups as $index => $group ) { echo '<button type="button" data-tools-filter="' . absint( $index ) . '" aria-pressed="false">' . esc_html( $group['label'] ) . '</button>'; }
        echo '</nav><div class="yat-tools-grid" id="yat-tools-grid">';
        foreach ( $groups as $index => $group ) {
            echo '<section id="' . esc_attr( $group['key'] ) . '" class="yat-tools-group" data-tools-group="' . absint( $index ) . '" data-tools-keywords="' . esc_attr( $group['label'] . ' ' . $group['keywords'] ) . '"><h2><span class="dashicons ' . esc_attr( $group['icon'] ) . '" aria-hidden="true"></span>' . esc_html( $group['label'] ) . '</h2><p>' . esc_html( $group['description'] ) . '</p><div class="yat-tools-links">';
            foreach ( $group['items'] as $item ) {
                echo '<a href="' . esc_url( $item['url'] ) . '" data-tools-keywords="' . esc_attr( $item['label'] . ' ' . $item['slug'] ) . '"><span>' . esc_html( $item['label'] ) . ( ! empty( $item['locked'] ) ? '<small class="yat-pro-badge">Pro</small>' : '' ) . '</span><span aria-hidden="true">↗</span></a>';
            }
            echo '</div></section>';
        }
        echo '</div><p class="yat-tools-empty" hidden>' . esc_html__( 'No tools match. Try another search or category.', 'yatoon-booking-system' ) . '</p><p class="screen-reader-text" id="yat-tools-status" role="status" aria-live="polite"></p></div>';
    }
}
