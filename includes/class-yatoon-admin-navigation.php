<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

require_once __DIR__ . '/class-yatoon-admin-search.php';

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
        return in_array( $page, array( 'yatoon-tools', 'yatoon-website', 'yatoon-marketing', 'yatoon-analytics', 'yatoon-integrations', 'yatoon-settings' ), true ) && YATOON_Access::can( 'yatoon_access_admin' ) ? $classes . ' yatoon-tools-screen' : $classes;
    }

    public static function register() {
        add_submenu_page( 'yatoon-booking-system', __( 'Website & appearance', 'yatoon-booking-system' ), __( 'Website & appearance', 'yatoon-booking-system' ), 'yatoon_access_admin', 'yatoon-website', array( __CLASS__, 'render_workspace' ) );
        add_submenu_page( 'yatoon-booking-system', __( 'Marketing & sales', 'yatoon-booking-system' ), __( 'Marketing & sales', 'yatoon-booking-system' ), 'yatoon_manage_marketing', 'yatoon-marketing', array( __CLASS__, 'render_workspace' ) );
        add_submenu_page( 'yatoon-booking-system', __( 'Reports & insights', 'yatoon-booking-system' ), __( 'Reports & insights', 'yatoon-booking-system' ), 'yatoon_view_reports', 'yatoon-analytics', array( __CLASS__, 'render_workspace' ) );
        add_submenu_page( 'yatoon-booking-system', __( 'Integrations', 'yatoon-booking-system' ), __( 'Integrations', 'yatoon-booking-system' ), 'yatoon_manage_settings', 'yatoon-integrations', array( __CLASS__, 'render_workspace' ) );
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
                    && preg_match( '/^(?:yatoon-|sbs-)[a-z0-9-]+$/', $slug )
                    && ! ( '' === (string) $parent && 0 === strpos( $slug, 'yatoon-menu-' ) ) ) {
                    self::$entries[ $slug ] = $entry;
                }
            }
        }
        if ( ! isset( $submenu['yatoon-booking-system'] ) ) { return; }
        // Settings stays first: WordPress uses this child as the parent's destination.
        $shortcuts = array( 'yatoon-booking-system', 'yatoon-dashboard', 'sbs-bookings', 'yatoon-calendar', 'yatoon-clients', 'sbs-staff', 'sbs-services', 'yatoon-analytics', 'yatoon-integrations', 'yatoon-settings', 'yatoon-tools' );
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
            if ( in_array( $slug, array( 'yatoon-tools', 'yatoon-website', 'yatoon-marketing', 'yatoon-analytics', 'yatoon-integrations', 'yatoon-settings' ), true ) || ! current_user_can( $entry[1] ) ) { continue; }
            if ( 'yatoon-booking-system' === $slug && ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { continue; }
            $group = $slug_groups[ $slug ] ?? 'advanced';
            // Use the original menu label for Pro badges/counts; render as escaped text.
            $menu_label = trim( html_entity_decode( wp_strip_all_tags( (string) $entry[0] ), ENT_QUOTES, 'UTF-8' ) );
            $label = trim( html_entity_decode( wp_strip_all_tags( (string) ( $entry[3] ?? $entry[0] ) ), ENT_QUOTES, 'UTF-8' ) );
            $locked = (bool) preg_match( '/\s+Pro:$/', $menu_label ) && 'sbs-brand' !== $slug;
            $label = preg_replace( '/\s+Pro:$/', '', $label );
            if ( 'sbs-sms-pro' === $slug ) { $label = __( 'SMS & WhatsApp', 'yatoon-booking-system' ); }
            if ( 'yatoon-addons' === $slug ) { $label = __( 'Plans & features', 'yatoon-booking-system' ); }
            if ( 'yatoon-growth-modules' === $slug ) { $label = __( 'Coupons & memberships', 'yatoon-booking-system' ); }
            $metadata = YATOON_Admin_Search::metadata( $slug );
            $groups[ $group ]['items'][] = array( 'keywords' => $metadata[0], 'description' => $metadata[1], 'slug' => $slug, 'label' => self::translate_dynamic( $label ), 'locked' => $locked, 'icon' => $nav_items[ $slug ]['icon'] ?? $groups[ $group ]['icon'], 'url' => admin_url( 'admin.php?page=' . $slug ) );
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
            'appointments' => array( 'label' => __( 'Appointments', 'yatoon-booking-system' ), 'icon' => 'dashicons-calendar-alt', 'description' => __( 'Manage bookings, availability and appointment rules.', 'yatoon-booking-system' ), 'primary' => 'yatoon-calendar', 'keywords' => '预约 日历 候补 排班', 'slugs' => array( 'yatoon-calendar', 'sbs-bookings', 'yatoon-walkins', 'sbs-waitlist', 'yatoon-recurring', 'yatoon-group-sessions', 'yatoon-dashboard' ) ),
            'customers' => array( 'label' => __( 'Customers', 'yatoon-booking-system' ), 'icon' => 'dashicons-groups', 'description' => __( 'Customer profiles, conversations and visit history.', 'yatoon-booking-system' ), 'primary' => 'yatoon-clients', 'keywords' => '客户 顾客 消息 档案', 'slugs' => array( 'yatoon-clients', 'sbs-messages', 'sbs-blacklist', 'yatoon-cards' ) ),
            'services' => array( 'label' => __( 'Services & team', 'yatoon-booking-system' ), 'icon' => 'dashicons-tag', 'description' => __( 'Services, staff, locations and shared resources.', 'yatoon-booking-system' ), 'primary' => 'sbs-services', 'keywords' => '服务 加项 员工 技师 门店 资源', 'slugs' => array( 'sbs-services', 'sbs-staff', 'yatoon-resources', 'yatoon-staff-locations', 'yatoon-locations', 'yatoon-service-stages' ) ),
            'website' => array( 'label' => __( 'Themes & appearance', 'yatoon-booking-system' ), 'icon' => 'dashicons-admin-site-alt3', 'description' => __( 'Booking pages, forms, service displays and your brand.', 'yatoon-booking-system' ), 'primary' => 'yatoon-website', 'keywords' => '网站 前端 表单 品牌 颜色 外观', 'slugs' => array( 'yatoon-booking-channels', 'sbs-brand', 'yatoon-form-fields', 'yatoon-service-menu', 'yatoon-gallery', 'yatoon-catalog-settings' ),
                'sections' => array(
                    array( 'key' => 'themes', 'label' => __( 'Themes, colors & custom styles', 'yatoon-booking-system' ), 'description' => __( 'Choose and preview a theme, then customize colors, typography and saved custom themes.', 'yatoon-booking-system' ), 'keywords' => 'theme preview colors custom 主题 预览 颜色 自定义', 'icon' => 'dashicons-art', 'items' => array( '@appearance', 'sbs-brand' ) ),
                    array( 'key' => 'pages', 'label' => __( 'Booking pages & forms', 'yatoon-booking-system' ), 'description' => __( 'Booking links and the details you collect from customers.', 'yatoon-booking-system' ), 'keywords' => '预约页面 表单', 'icon' => 'dashicons-feedback', 'items' => array( 'yatoon-booking-channels', 'yatoon-form-fields' ) ),
                    array( 'key' => 'display', 'label' => __( 'Service display', 'yatoon-booking-system' ), 'description' => __( 'Service menus and the gallery customers see.', 'yatoon-booking-system' ), 'keywords' => '服务菜单 图库', 'icon' => 'dashicons-admin-customizer', 'items' => array( 'yatoon-service-menu', 'yatoon-gallery', 'yatoon-catalog-settings' ) ),
                ) ),
            'marketing' => array( 'label' => __( 'Marketing & sales', 'yatoon-booking-system' ), 'icon' => 'dashicons-megaphone', 'description' => __( 'Orders, promotions and tools that bring customers back.', 'yatoon-booking-system' ), 'primary' => 'yatoon-marketing', 'keywords' => '营销 销售 订单 积分 评价', 'slugs' => array( 'yatoon-orders', 'yatoon-loyalty', 'yatoon-reviews', 'yatoon-automations', 'yatoon-broadcasts', 'yatoon-loyalty-migration', 'yatoon-loyalty-transfer' ),
                'sections' => array(
                    array( 'key' => 'sales', 'label' => __( 'Sales & payments', 'yatoon-booking-system' ), 'description' => __( 'Orders and payments.', 'yatoon-booking-system' ), 'keywords' => '销售 订单 支付', 'icon' => 'dashicons-cart', 'items' => array( 'yatoon-orders' ) ),
                    array( 'key' => 'engagement', 'label' => __( 'Customer engagement', 'yatoon-booking-system' ), 'description' => __( 'Loyalty, reviews and customer campaigns.', 'yatoon-booking-system' ), 'keywords' => '营销 积分 评价', 'icon' => 'dashicons-megaphone', 'items' => array( 'yatoon-loyalty', 'yatoon-reviews', 'yatoon-automations', 'yatoon-broadcasts' ) ),
                ) ),
            'reports' => array( 'label' => __( 'Reports & insights', 'yatoon-booking-system' ), 'icon' => 'dashicons-chart-bar', 'description' => __( 'Booking results and revenue.', 'yatoon-booking-system' ), 'primary' => 'yatoon-analytics', 'keywords' => '报表 营收 统计 佣金 库存 洞察 结账 日结 考勤 工时', 'slugs' => array( 'yatoon-daily-close', 'yatoon-attendance', 'yatoon-reports', 'yatoon-insights' ) ),
            'connections' => array( 'label' => __( 'Integrations', 'yatoon-booking-system' ), 'icon' => 'dashicons-admin-links', 'description' => __( 'Connect booking platforms, calendars and third-party services.', 'yatoon-booking-system' ), 'primary' => 'yatoon-integrations', 'keywords' => 'integrations connection platforms calendars 集成 连接 平台 日历', 'slugs' => array(), 'hidden' => true ),
            'settings' => array( 'label' => __( 'Settings', 'yatoon-booking-system' ), 'icon' => 'dashicons-admin-settings', 'description' => __( 'Business hours, booking rules, notifications and connections.', 'yatoon-booking-system' ), 'primary' => 'yatoon-settings', 'keywords' => '设置 营业时间 预约规则 通知 支付 集成', 'slugs' => array( 'yatoon-booking-system', 'yatoon-closed-dates', 'yatoon-dynamic-pricing', 'yatoon-cancellation-fees', 'sbs-notifications', 'sbs-sms-pro', 'yatoon-deposit-pro', 'sbs-gcal-pro', 'yatoon-microsoft-graph', 'yatoon-identity', 'yatoon-ai-assistant', 'yatoon-feature-modules', 'yatoon-setup-wizard', 'yatoon-help', 'yatoon-addons' ),
                'sections' => array(
                    array( 'key' => 'business', 'label' => __( 'Business & hours', 'yatoon-booking-system' ), 'description' => __( 'Business details, opening hours and closed dates.', 'yatoon-booking-system' ), 'keywords' => 'business hours closed dates logo 商家 营业时间 节假日 休息日', 'icon' => 'dashicons-businessperson', 'items' => array( '@overview', '@hours', 'yatoon-closed-dates' ) ),
                    array( 'key' => 'booking', 'label' => __( 'Booking rules & availability', 'yatoon-booking-system' ), 'description' => __( 'Policies and customer self-service.', 'yatoon-booking-system' ), 'keywords' => 'rules availability 预约规则 可用时间', 'icon' => 'dashicons-calendar-alt', 'items' => array( '@rules', '@self-service' ) ),
                    array( 'key' => 'payments', 'label' => __( 'Payments & pricing', 'yatoon-booking-system' ), 'description' => __( 'Payment methods, deposits, pricing and cancellation fees.', 'yatoon-booking-system' ), 'keywords' => 'payment deposit pricing fees tax tips 支付 押金 预付 价格 取消费用 小费 税', 'icon' => 'dashicons-money-alt', 'items' => array( '@deposit', 'yatoon-dynamic-pricing', 'yatoon-cancellation-fees' ) ),
                    array( 'key' => 'communications', 'label' => __( 'Notifications & customer communication', 'yatoon-booking-system' ), 'description' => __( 'Email, SMS, WhatsApp and customer portal settings.', 'yatoon-booking-system' ), 'keywords' => 'email sms whatsapp portal reminders 通知 邮件 短信 客户门户 提醒', 'icon' => 'dashicons-email-alt', 'items' => array( 'sbs-notifications', 'sbs-sms-pro', '@email', '@portal' ) ),
                    array( 'key' => 'integrations', 'label' => __( 'Platforms & integrations', 'yatoon-booking-system' ), 'description' => __( 'Booking platforms, connected calendars and third-party services.', 'yatoon-booking-system' ), 'keywords' => 'square vagaro local calendars integrations 平台 连接 日历 集成', 'icon' => 'dashicons-admin-links', 'items' => array( '@platform', 'sbs-gcal-pro', 'yatoon-microsoft-graph', '@integrations' ) ),
                    array( 'key' => 'maintenance', 'label' => __( 'Features & maintenance', 'yatoon-booking-system' ), 'description' => __( 'Optional modules, sign-in, setup guidance and system maintenance.', 'yatoon-booking-system' ), 'keywords' => 'features maintenance setup identity 功能 维护 向导 登录', 'icon' => 'dashicons-admin-tools', 'items' => array( 'yatoon-identity', 'yatoon-ai-assistant', 'yatoon-feature-modules', 'yatoon-setup-wizard', 'yatoon-help', 'yatoon-addons' ) ),
                ) ),
            'advanced' => array( 'label' => __( 'Advanced tools', 'yatoon-booking-system' ), 'icon' => 'dashicons-admin-tools', 'description' => __( 'Diagnostics, synchronization and data maintenance.', 'yatoon-booking-system' ), 'primary' => 'yatoon-tools', 'keywords' => '工具 同步 诊断 导入 日志 性能', 'slugs' => array( 'yatoon-checkout-recovery', 'yatoon-availability-diagnosis', 'yatoon-import', 'yatoon-migrate', 'yatoon-operations', 'yatoon-performance', 'yatoon-schema-doctor', 'sbs-sync-log' ) ),
        );
    }

    /** Resolve one id used in workspace sections: "@name" is a setting shortcut, anything else a page slug. */
    private static function resolve_item( $id ) {
        static $index = null;
        if ( null === $index || ! empty( $GLOBALS['yatoon_nav_reset'] ) ) {
            $index = array();
            foreach ( self::get_tool_groups() as $group ) {
                foreach ( $group['items'] as $item ) { $index[ $item['slug'] ] = $item; }
            }
            foreach ( self::setting_shortcuts() as $shortcut ) { $index[ '@' . $shortcut['section'] ] = $shortcut; }
            $GLOBALS['yatoon_nav_reset'] = false;
        }
        return $index[ $id ] ?? null;
    }

    /** Level-2 sections of a workspace with their level-3 items (unregistered or forbidden pages are dropped). */
    public static function sections_for( $key ) {
        $definitions = self::workspace_definitions();
        $definition = $definitions[ $key ] ?? null;
        if ( ! $definition ) { return array(); }
        $sections = array();
        if ( ! empty( $definition['sections'] ) ) {
            foreach ( $definition['sections'] as $section ) {
                $items = array(); $seen = array();
                foreach ( $section['items'] as $id ) {
                    $item = self::resolve_item( $id );
                    if ( $item && ! isset( $seen[ $item['url'] ] ) ) { $item['id'] = $id; $items[] = $item; $seen[ $item['url'] ] = true; }
                }
                if ( $items ) {
                    $section['label'] = '' === $section['label'] ? $definition['label'] : $section['label'];
                    $section['description'] = $section['description'] ?? $definition['description'];
                    $section['keywords'] = $section['keywords'] ?? $definition['keywords'];
                    $section['icon'] = $section['icon'] ?? $definition['icon'];
                    $section['items'] = $items;
                    $sections[] = $section;
                }
            }
            // Pages registered by add-ons that no section mentions stay reachable.
            $known = array();
            foreach ( $sections as $section ) { foreach ( $section['items'] as $item ) { $known[] = $item['slug']; } }
            foreach ( self::get_tool_groups() as $group ) {
                if ( $group['key'] !== $key ) { continue; }
                foreach ( $group['items'] as $item ) {
                    if ( ! in_array( $item['slug'], $known, true ) && ! empty( $sections ) ) { $item['id'] = $item['slug']; $sections[ count( $sections ) - 1 ]['items'][] = $item; }
                }
            }
        } else {
            foreach ( self::get_tool_groups() as $group ) {
                if ( $group['key'] === $key ) {
                    $group['items'] = array_map( static function( $item ) { $item['id'] = $item['slug']; return $item; }, $group['items'] );
                    $group['key'] = $key;
                    $sections[] = $group;
                }
            }
        }
        if ( 'settings' === $key && YATOON_Access::can( 'yatoon_manage_settings' ) && $sections ) {
            $sections[ count( $sections ) - 1 ]['items'][] = array( 'id' => 'yatoon-tools', 'slug' => 'yatoon-tools', 'label' => __( 'Advanced tools & maintenance', 'yatoon-booking-system' ), 'url' => admin_url( 'admin.php?page=yatoon-tools' ) . '#advanced', 'keywords' => 'backup restore diagnostics logs import export sync 备份 恢复 诊断 日志 导入 导出 同步' );
        }
        return $sections;
    }

    /** The settings-page shortcut matching the current tab/section/panel, preferring the most specific one. */
    private static function current_shortcut( $query = null ) {
        if ( null === $query ) {
            if ( 'yatoon-booking-system' !== self::current_page() ) { return null; }
            $query = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen selection.
        }
        $tab = isset( $query['tab'] ) && is_scalar( $query['tab'] ) ? sanitize_key( $query['tab'] ) : 'general';
        $best = null; $best_score = -1;
        foreach ( self::setting_shortcuts() as $shortcut ) {
            $args = array();
            $url_query = wp_parse_url( $shortcut['url'], PHP_URL_QUERY );
            if ( $url_query ) { parse_str( $url_query, $args ); }
            if ( ( $args['tab'] ?? 'general' ) !== $tab ) { continue; }
            $score = 0; $ok = true;
            foreach ( array( 'section', 'panel' ) as $arg ) {
                if ( isset( $args[ $arg ] ) ) {
                    if ( ( $query[ $arg ] ?? '' ) === $args[ $arg ] ) { $score++; } else { $ok = false; }
                }
            }
            if ( $ok && $score > $best_score ) { $best = $shortcut; $best_score = $score; }
        }
        return $best;
    }

    /** Workspace, section and page label for a destination URL's page slug and query, used for search result paths. */
    public static function describe_destination( $slug, $params ) {
        static $map = null;
        if ( null === $map ) {
            $map = array();
            foreach ( self::workspace_definitions() as $key => $definition ) {
                if ( 'connections' === $key ) { continue; }
                foreach ( self::sections_for( $key ) as $section ) {
                    foreach ( $section['items'] as $item ) {
                        $map[ $item['id'] ] = array( $definition['label'], $section['label'], $item['label'] );
                    }
                }
            }
        }
        $id = $slug;
        if ( 'yatoon-booking-system' === $slug ) {
            $tab = isset( $params['tab'] ) && is_string( $params['tab'] ) ? $params['tab'] : 'general';
            $tab_pages = array( 'staff_crud' => 'sbs-staff', 'sms' => 'sbs-sms-pro', 'calendar' => 'sbs-gcal-pro', 'noshow' => 'yatoon-noshow-pro' );
            if ( isset( $tab_pages[ $tab ] ) ) { $id = $tab_pages[ $tab ]; }
            else {
                $shortcut = self::current_shortcut( $params );
                $id = $shortcut ? '@' . $shortcut['section'] : ( 'colors' === $tab ? '@appearance' : '@overview' );
            }
        }
        return $map[ $id ] ?? null;
    }

    /** Id of the item for the current screen, as used in workspace sections. */
    private static function current_item_id() {
        $page = self::current_page();
        if ( 'yatoon-booking-system' === $page ) {
            $tab = isset( $_GET['tab'] ) && is_scalar( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if ( 'staff_crud' === $tab ) { return 'sbs-staff'; }
            $shortcut = self::current_shortcut();
            if ( $shortcut ) { return '@' . $shortcut['section']; }
            return 'colors' === $tab ? '@appearance' : '@overview';
        }
        return $page;
    }

    /** Where the current screen sits: workspace key, section and item. */
    private static function locate() {
        $key = self::current_workspace();
        $id = self::current_item_id();
        if ( 'connections' === $key ) { $key = 'settings'; }
        foreach ( self::sections_for( $key ) as $section ) {
            foreach ( $section['items'] as $item ) {
                if ( $item['id'] === $id || $item['slug'] === $id ) { return array( $key, $section, $item ); }
            }
        }
        return array( $key, null, null );
    }

    /** Pages that are worth a text link from another page, so nothing has to be searched for. */
    private static function related_map() {
        return array(
            '@overview'                   => array( 'sbs-brand', '@hours', 'yatoon-locations' ),
            '@hours'                      => array( 'yatoon-closed-dates', 'sbs-staff', '@rules' ),
            'yatoon-closed-dates'         => array( '@hours', 'sbs-staff', 'yatoon-calendar' ),
            '@rules'                      => array( '@self-service', 'yatoon-cancellation-fees', '@deposit' ),
            '@self-service'               => array( '@rules', 'yatoon-cancellation-fees', '@portal' ),
            '@deposit'                    => array( 'yatoon-cancellation-fees', 'yatoon-orders', '@platform' ),
            'yatoon-dynamic-pricing'      => array( 'sbs-services' ),
            'yatoon-cancellation-fees'    => array( '@rules', '@deposit' ),
            'sbs-notifications'           => array( '@email', 'sbs-sms-pro', 'yatoon-automations' ),
            '@email'                      => array( 'sbs-notifications', 'sbs-brand', 'yatoon-broadcasts' ),
            'sbs-sms-pro'                 => array( 'sbs-notifications', 'yatoon-broadcasts' ),
            '@portal'                     => array( '@self-service', 'sbs-messages', 'yatoon-form-fields' ),
            '@platform'                   => array( 'sbs-gcal-pro', 'yatoon-microsoft-graph', '@integrations' ),
            'sbs-gcal-pro'                => array( '@platform', 'yatoon-microsoft-graph', '@integrations' ),
            'yatoon-microsoft-graph'      => array( '@platform', 'sbs-gcal-pro', '@integrations' ),
            '@integrations'               => array( '@platform', 'sbs-gcal-pro', 'yatoon-microsoft-graph' ),
            'yatoon-identity'             => array( '@portal', 'sbs-staff' ),
            'yatoon-feature-modules'      => array( 'yatoon-addons', 'yatoon-setup-wizard' ),
            'yatoon-addons'               => array( 'yatoon-feature-modules' ),
            'sbs-brand'                   => array( '@appearance', '@overview', 'yatoon-form-fields', '@email' ),
            '@appearance'                 => array( 'sbs-brand', 'yatoon-service-menu', 'yatoon-booking-channels' ),
            'yatoon-booking-channels'     => array( 'yatoon-form-fields', '@platform', '@appearance' ),
            'yatoon-form-fields'          => array( 'yatoon-booking-channels', '@portal', 'sbs-brand' ),
            'yatoon-service-menu'         => array( 'sbs-services', 'yatoon-gallery', 'yatoon-catalog-settings', '@appearance' ),
            'yatoon-catalog-settings'     => array( 'yatoon-gallery', 'yatoon-service-menu', 'sbs-services' ),
            'yatoon-gallery'              => array( 'yatoon-catalog-settings', 'yatoon-service-menu', 'sbs-services' ),
            'sbs-services'                => array( 'yatoon-service-menu', 'yatoon-dynamic-pricing', 'sbs-staff', 'yatoon-resources' ),
            'sbs-staff'                   => array( '@hours', 'yatoon-staff-locations', 'yatoon-attendance' ),
            'yatoon-locations'            => array( '@overview', 'yatoon-staff-locations' ),
            'yatoon-staff-locations'      => array( 'sbs-staff', 'yatoon-locations' ),
            'yatoon-resources'            => array( 'sbs-services', 'yatoon-service-stages' ),
            'yatoon-service-stages'       => array( 'sbs-services', 'yatoon-resources' ),
            'yatoon-orders'               => array( '@deposit', 'yatoon-daily-close', 'yatoon-reports' ),
            'yatoon-loyalty'              => array( 'yatoon-reviews', 'yatoon-automations' ),
            'yatoon-reviews'              => array( 'yatoon-automations', 'sbs-notifications' ),
            'yatoon-automations'          => array( 'sbs-notifications', 'yatoon-broadcasts' ),
            'yatoon-broadcasts'           => array( 'yatoon-automations', 'sbs-sms-pro', '@email' ),
            'yatoon-daily-close'          => array( 'yatoon-orders', 'yatoon-reports' ),
            'yatoon-attendance'           => array( 'sbs-staff' ),
            'yatoon-reports'              => array( 'yatoon-insights', 'yatoon-daily-close' ),
            'yatoon-insights'             => array( 'yatoon-reports' ),
            'sbs-waitlist'                => array( 'yatoon-calendar' ),
            'yatoon-recurring'            => array( 'sbs-bookings', '@rules' ),
            'yatoon-walkins'              => array( 'yatoon-calendar', 'sbs-staff' ),
            'yatoon-calendar'             => array( 'sbs-bookings', '@hours', 'yatoon-closed-dates' ),
            'sbs-bookings'                => array( 'yatoon-calendar', 'sbs-waitlist', 'yatoon-clients' ),
            'yatoon-clients'              => array( 'sbs-messages', 'sbs-blacklist', 'yatoon-cards' ),
            'sbs-messages'                => array( 'yatoon-clients', '@portal', 'sbs-notifications' ),
        );
    }

    /** Related destinations for an item id, as resolved items with their path for the tooltip. */
    public static function related_links( $id ) {
        $map = self::related_map();
        $links = array();
        foreach ( $map[ $id ] ?? array() as $related_id ) {
            $item = self::resolve_item( $related_id );
            if ( ! $item ) { continue; }
            $path = '';
            foreach ( self::workspace_definitions() as $key => $definition ) {
                foreach ( self::sections_for( $key ) as $section ) {
                    foreach ( $section['items'] as $candidate ) {
                        if ( $candidate['id'] === $related_id ) { $path = $definition['label'] . ' › ' . $section['label']; break 3; }
                    }
                }
            }
            $item['path'] = $path;
            $item['id'] = $related_id;
            $links[] = $item;
        }
        return $links;
    }


    private static function current_page() {
        return isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
    }

    public static function current_workspace() {
        $page = self::current_page();
        if ( 'yatoon-booking-system' === $page ) {
            $tab = isset( $_GET['tab'] ) && is_scalar( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
            if ( 'colors' === $tab ) { return 'website'; }
            if ( 'general' === $tab && isset( $_GET['panel'] ) && 'appearance' === $_GET['panel'] ) { return 'website'; }
            if ( 'staff_crud' === $tab ) { return 'services'; }
        }
        foreach ( self::workspace_definitions() as $key => $workspace ) {
            if ( $page === $workspace['primary'] || in_array( $page, $workspace['slugs'], true ) ) { return $key; }
        }
        return isset( self::$entries[ $page ] ) && ! in_array( $page, array( 'yatoon-dashboard', 'yatoon-tools' ), true ) ? 'advanced' : '';
    }

    /** A flat rail; secondary screens highlight their owning workspace. */
    public static function get_primary_navigation() {
        if ( ! YATOON_Access::is_front_desk() ) {
            $entries = self::$entries;
            $current = self::current_page();
            $result = array();
            if ( isset( $entries['yatoon-dashboard'] ) && current_user_can( $entries['yatoon-dashboard'][1] ) ) {
                $result[] = array( 'label' => '', 'items' => array( array( 'slug' => 'yatoon-dashboard', 'label' => __( 'Today', 'yatoon-booking-system' ), 'icon' => 'dashicons-admin-home', 'active' => 'yatoon-dashboard' === $current ) ) );
            }
            list( $here_key, , $here_item ) = self::locate();
            foreach ( self::get_tool_groups() as $group ) {
                $items = array();
                $definition = self::workspace_definitions()[ $group['key'] ];
                $primary = $definition['primary'];
                $is_here = $here_key === $group['key'];
                if ( in_array( $primary, array( 'yatoon-marketing', 'yatoon-analytics', 'yatoon-settings', 'yatoon-tools', 'yatoon-website', 'yatoon-integrations' ), true ) && isset( $entries[ $primary ] ) && current_user_can( $entries[ $primary ][1] ) ) {
                    $items[] = array( 'slug' => $primary, 'label' => 'yatoon-settings' === $primary ? __( 'All settings', 'yatoon-booking-system' ) : __( 'Overview', 'yatoon-booking-system' ), 'icon' => $group['icon'], 'active' => $current === $primary, 'current' => $current === $primary );
                }
                $sections = self::sections_for( $group['key'] );
                if ( ! empty( $definition['sections'] ) && $sections ) {
                    // Three levels: workspace (group) > section (sub-heading) > page.
                    foreach ( $sections as $section ) {
                        $first = true;
                        $open_here = false;
                        foreach ( $section['items'] as $probe ) { if ( $is_here && $here_item && $here_item['id'] === $probe['id'] ) { $open_here = true; } }
                        if ( ! $open_here ) {
                            // Collapsed section: just its heading, which opens the section on the overview page.
                            $items[] = array( 'slug' => '', 'label' => $section['label'], 'icon' => '', 'active' => false, 'current' => false, 'subhead' => $section['label'], 'subhead_url' => admin_url( 'admin.php?page=' . $primary ) . '#' . $section['key'], 'subhead_only' => true );
                            continue;
                        }
                        foreach ( $section['items'] as $item ) {
                            $on = $is_here && $here_item && $here_item['id'] === $item['id'];
                            $row = array( 'slug' => $item['slug'], 'url' => $item['url'], 'label' => $item['label'], 'icon' => $item['icon'] ?? $group['icon'], 'locked' => ! empty( $item['locked'] ), 'active' => $on, 'current' => $on );
                            if ( $first && count( $sections ) > 1 ) { $row['subhead'] = $section['label']; $row['subhead_open'] = true; $row['subhead_url'] = admin_url( 'admin.php?page=' . $primary ) . '#' . $section['key']; }
                            $first = false;
                            $items[] = $row;
                        }
                    }
                } else {
                    foreach ( $group['items'] as $item ) {
                        if ( 'yatoon-dashboard' === $item['slug'] || $primary === $item['slug'] && ! empty( $items ) ) { continue; }
                        $items[] = array( 'slug' => $item['slug'], 'label' => $item['label'], 'icon' => $item['icon'], 'locked' => $item['locked'], 'active' => $current === $item['slug'] );
                    }
                }
                if ( $items ) { $result[] = array( 'label' => $group['label'], 'items' => $items ); }
            }
            return $result;
        }
        $entries = self::$entries;
        $daily = array(); $manage = array(); $utility = array();
        $definitions = array(
            array( 'yatoon-dashboard', __( 'Dashboard', 'yatoon-booking-system' ), 'dashicons-admin-home' ),
            array( 'yatoon-calendar', __( 'Calendar', 'yatoon-booking-system' ), 'dashicons-calendar' ),
            array( 'sbs-bookings', __( 'Bookings', 'yatoon-booking-system' ), 'dashicons-calendar-alt' ),
            array( 'yatoon-clients', __( 'Customers', 'yatoon-booking-system' ), 'dashicons-groups' ),
            array( 'yatoon-walkins', __( 'Walk-ins & turns', 'yatoon-booking-system' ), 'dashicons-groups' ),
        );
        if ( YATOON_Access::is_front_desk() ) {
            $definitions[] = array( 'yatoon-orders', __( 'Orders & Payments', 'yatoon-booking-system' ), 'dashicons-money-alt' );
            $definitions[] = array( 'yatoon-daily-close', __( 'Daily close', 'yatoon-booking-system' ), 'dashicons-vault' );
            $definitions[] = array( 'sbs-messages', __( 'Messages', 'yatoon-booking-system' ), 'dashicons-email' );
        }
        foreach ( $definitions as $definition ) {
            if ( isset( $entries[ $definition[0] ] ) && current_user_can( $entries[ $definition[0] ][1] ) ) {
                $daily[] = array( 'slug' => $definition[0], 'label' => $definition[1], 'icon' => $definition[2], 'active' => self::daily_parent() === $definition[0] );
            }
        }
        if ( ! YATOON_Access::is_front_desk() ) {
            $workspace_key = self::current_workspace();
            $management = array(
                array( 'sbs-services', __( 'Services', 'yatoon-booking-system' ), 'dashicons-tag', 'services' ),
                array( 'sbs-staff', __( 'Staff', 'yatoon-booking-system' ), 'dashicons-businessperson', 'services' ),
                array( 'yatoon-marketing', __( 'Marketing & sales', 'yatoon-booking-system' ), 'dashicons-megaphone', 'marketing' ),
                array( 'yatoon-analytics', __( 'Reports & insights', 'yatoon-booking-system' ), 'dashicons-chart-bar', 'reports' ),
            );
            foreach ( $management as $definition ) {
                $slug = $definition[0];
                if ( ! isset( $entries[ $slug ] ) || ! current_user_can( $entries[ $slug ][1] ) ) { continue; }
                $active = 'services' === $definition[3] ? self::daily_parent() === $slug : $workspace_key === $definition[3];
                $manage[] = array( 'slug' => $slug, 'label' => $definition[1], 'icon' => $definition[2], 'active' => $active );
            }
            foreach ( array( 'yatoon-settings' => array( __( 'Settings', 'yatoon-booking-system' ), 'dashicons-admin-settings' ), 'yatoon-tools' => array( __( 'All tools', 'yatoon-booking-system' ), 'dashicons-screenoptions' ) ) as $slug => $definition ) {
                if ( ! isset( $entries[ $slug ] ) || ! current_user_can( $entries[ $slug ][1] ) ) { continue; }
                $active = 'yatoon-tools' === $slug ? ( 'advanced' === $workspace_key || self::current_page() === $slug ) : in_array( $workspace_key, array( 'settings', 'website', 'connections' ), true );
                $utility[] = array( 'slug' => $slug, 'label' => $definition[0], 'icon' => $definition[1], 'active' => $active );
            }
        }
        return array_filter( array(
            array( 'label' => '', 'caption' => __( 'Daily work', 'yatoon-booking-system' ), 'items' => $daily ),
            array( 'label' => '', 'caption' => __( 'Manage', 'yatoon-booking-system' ), 'items' => $manage ),
            array( 'label' => '', 'caption' => __( 'Workspace', 'yatoon-booking-system' ), 'utility' => true, 'items' => $utility ),
        ), static function( $group ) { return ! empty( $group['items'] ); } );
    }

    /** Siblings in the same section, then text links to related settings elsewhere. */
    public static function render_context() {
        if ( ! YATOON_App_Shell::is_booking_admin_page() || ! YATOON_Access::can( 'yatoon_access_admin' ) ) { return; }
        self::render_breadcrumb();
        if ( YATOON_Access::is_front_desk() ) { return; }
        $page = self::current_page();
        if ( in_array( $page, array( 'yatoon-dashboard', 'yatoon-tools', 'yatoon-settings', 'yatoon-website', 'yatoon-integrations', 'yatoon-marketing', 'yatoon-analytics' ), true ) ) { return; }
        list( $key, $section, $item ) = self::locate();
        if ( ! $section || ! $item ) { return; }
        $label = $section['label'];
        echo '<nav class="yat-context" aria-label="' . esc_attr( $label ) . '"><span class="yat-context-label">' . esc_html( $label ) . '</span><div class="yat-context-links">';
        foreach ( $section['items'] as $sibling ) {
            $sibling['active'] = $sibling['id'] === $item['id'];
            self::render_context_link( $sibling, $page, $label );
        }
        echo '</div>';
        $sibling_slugs = array_column( $section['items'], 'id' );
        $related = array_values( array_filter( self::related_links( $item['id'] ), static function( $link ) use ( $sibling_slugs ) { return ! in_array( $link['id'], $sibling_slugs, true ); } ) );
        if ( $related ) {
            echo '<div class="yat-related"><span class="yat-context-label">' . esc_html__( 'Related', 'yatoon-booking-system' ) . '</span><div class="yat-context-links">';
            foreach ( $related as $link ) {
                echo '<a href="' . esc_url( $link['url'] ) . '"' . ( ! empty( $link['path'] ) ? ' title="' . esc_attr( $link['path'] ) . '"' : '' ) . '>' . esc_html( $link['label'] ) . ( ! empty( $link['locked'] ) ? '<span class="yat-pro-badge">Pro</span>' : '' ) . '<span aria-hidden="true"> ' . ( is_rtl() ? '←' : '→' ) . '</span></a>';
            }
            echo '</div></div>';
        }
        echo '</nav>';
    }

    /** Show the current screen's location: Yatoon Booking › workspace › section › page. */
    private static function render_breadcrumb() {
        $page = self::current_page();
        if ( '' === $page ) { return; }
        $root_url = admin_url( 'admin.php?page=yatoon-dashboard' );
        $nodes = array( array( 'label' => __( 'Yatoon Booking', 'yatoon-booking-system' ), 'url' => $root_url ) );
        list( $key, $section, $item ) = self::locate();
        $workspaces = self::workspace_definitions();
        $workspace = $workspaces[ $key ] ?? null;
        if ( $workspace ) {
            $parent_url = isset( self::$entries[ $workspace['primary'] ] ) ? admin_url( 'admin.php?page=' . $workspace['primary'] ) : $root_url;
            $nodes[] = array( 'label' => $workspace['label'], 'url' => $parent_url );
            if ( $section && $item && ! empty( $workspace['sections'] ) ) {
                $nodes[] = array( 'label' => $section['label'], 'url' => $parent_url . '#' . $section['key'] );
            }
            if ( $item ) {
                $nodes[] = array( 'label' => $item['label'], 'url' => $item['url'] );
            } elseif ( 'yatoon-dashboard' === $page ) {
                $nodes[] = array( 'label' => __( 'Today', 'yatoon-booking-system' ), 'url' => $root_url );
            } elseif ( 'yatoon-integrations' === $page ) {
                $nodes[] = array( 'label' => __( 'Platforms & integrations', 'yatoon-booking-system' ), 'url' => admin_url( 'admin.php?page=yatoon-integrations' ) );
            } elseif ( $page === $workspace['primary'] ) {
                $landing = 'settings' === $key ? __( 'All settings', 'yatoon-booking-system' ) : ( 'advanced' === $key ? __( 'All tools', 'yatoon-booking-system' ) : __( 'Overview', 'yatoon-booking-system' ) );
                $nodes[] = array( 'label' => $landing, 'url' => admin_url( 'admin.php?page=' . $page ) );
            } elseif ( isset( self::$entries[ $page ] ) ) {
                $entry_label = trim( html_entity_decode( wp_strip_all_tags( (string) ( self::$entries[ $page ][3] ?? self::$entries[ $page ][0] ) ), ENT_QUOTES, 'UTF-8' ) );
                $nodes[] = array( 'label' => preg_replace( '/\s+Pro:$/', '', $entry_label ), 'url' => admin_url( 'admin.php?page=' . $page ) );
            }
        } elseif ( isset( self::$entries[ $page ] ) ) {
            $entry_label = trim( html_entity_decode( wp_strip_all_tags( (string) ( self::$entries[ $page ][3] ?? self::$entries[ $page ][0] ) ), ENT_QUOTES, 'UTF-8' ) );
            $nodes[] = array( 'label' => __( 'Advanced tools', 'yatoon-booking-system' ), 'url' => admin_url( 'admin.php?page=yatoon-tools' ) );
            $nodes[] = array( 'label' => preg_replace( '/\s+Pro:$/', '', $entry_label ), 'url' => admin_url( 'admin.php?page=' . $page ) );
        } else {
            return;
        }
        echo '<nav class="yat-breadcrumb" aria-label="' . esc_attr__( 'Menu path', 'yatoon-booking-system' ) . '"><ol>';
        foreach ( $nodes as $index => $node ) {
            if ( $index > 0 ) { echo '<li class="yat-breadcrumb-separator" aria-hidden="true">›</li>'; }
            echo '<li><a href="' . esc_url( $node['url'] ) . '"' . ( $index === count( $nodes ) - 1 ? ' aria-current="page"' : '' ) . '>' . esc_html( $node['label'] ) . '</a></li>';
        }
        echo '</ol></nav>';
    }

    private static function render_context_link( $item, $current, $group_label = '' ) {
        // Avoid "Settings > Settings": the group's own landing page reads "General".
        $label = $item['label'];
        echo '<a href="' . esc_url( $item['url'] ) . '"' . ( ( isset( $item['active'] ) ? $item['active'] : $item['slug'] === $current ) ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . ( ! empty( $item['locked'] ) ? '<span class="yat-pro-badge">Pro</span>' : '' ) . '</a>';
    }

    /** Workspace pages use existing registrations, preserving access checks and URLs. */
    public static function render_workspace() {
        if ( ! YATOON_Access::can( 'yatoon_access_admin' ) ) { return; }
        $workspace_pages = array( 'yatoon-settings' => 'settings', 'yatoon-website' => 'website', 'yatoon-marketing' => 'marketing', 'yatoon-analytics' => 'reports', 'yatoon-integrations' => 'connections' );
        $key = $workspace_pages[ self::current_page() ] ?? 'website';
        if ( ! current_user_can( self::$entries[ self::current_page() ][1] ?? 'yatoon_manage_settings' ) ) { return; }
        $workspace = self::workspace_definitions()[ $key ];
        $sections = self::sections_for( $key );
        if ( 'connections' === $key ) {
            // Integrations is a section of Settings; this page is a direct door into it.
            $workspace = self::workspace_definitions()['settings'];
            $sections = array_values( array_filter( self::sections_for( 'settings' ), static function( $section ) { return 'integrations' === $section['key']; } ) );
            $key = 'settings-integrations';
        }
        $sections = array_values( array_filter( $sections, static function( $section ) { return ! empty( $section['items'] ); } ) );
        echo '<div class="wrap yat-tools yat-workspace" id="yatoon-tools"><header class="yat-tools-header"><div><h1>' . esc_html( $workspace['label'] ) . '</h1><p>' . esc_html( $workspace['description'] ) . '</p></div><a class="button" href="' . esc_url( admin_url( 'admin.php?page=yatoon-tools' ) ) . '">' . esc_html__( 'All tools', 'yatoon-booking-system' ) . '</a></header>';
        if ( 'settings' === $key ) {
            echo '<nav class="yat-settings-quick" aria-label="' . esc_attr__( 'Frequently used settings', 'yatoon-booking-system' ) . '">';
            foreach ( self::setting_shortcuts() as $shortcut ) {
                if ( ! in_array( $shortcut['section'], array( 'hours', 'rules', 'appearance' ), true ) ) { continue; }
                $icon = array( 'hours' => 'dashicons-clock', 'rules' => 'dashicons-calendar-alt', 'appearance' => 'dashicons-art' );
                echo '<a href="' . esc_url( $shortcut['url'] ) . '"><span class="dashicons ' . esc_attr( $icon[ $shortcut['section'] ] ) . '" aria-hidden="true"></span><span>' . esc_html( $shortcut['label'] ) . '</span><span aria-hidden="true">↗</span></a>';
            }
            echo '</nav>';
        }
        echo '<label class="yat-tools-search" for="yat-tools-search"><span class="dashicons dashicons-search" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Search this workspace', 'yatoon-booking-system' ) . '</span><input id="yat-tools-search" type="search" placeholder="' . esc_attr__( 'Search settings and tools…', 'yatoon-booking-system' ) . '" autocomplete="off" aria-controls="yat-tools-grid"><kbd>/</kbd></label><p class="yat-search-help">' . esc_html__( 'Try: business hours, deposits, staff priority, SMS or backup.', 'yatoon-booking-system' ) . '</p>';
        echo '<div class="yat-directory-layout">';
        if ( 'settings' === $key ) {
            echo '<nav class="yat-tools-tabs" aria-label="' . esc_attr__( 'Settings categories', 'yatoon-booking-system' ) . '"><button type="button" data-tools-filter="all" aria-pressed="true">' . esc_html__( 'All settings', 'yatoon-booking-system' ) . '</button>';
            foreach ( $sections as $index => $section ) {
                echo '<button type="button" data-tools-filter="' . esc_attr( $section['key'] ?? (string) $index ) . '" aria-pressed="false">' . esc_html( $section['label'] ) . '</button>';
            }
            echo '</nav>';
        }
        echo '<div class="yat-tools-grid" id="yat-tools-grid">';
        foreach ( $sections as $index => $section ) {
            echo '<section id="' . esc_attr( $section['key'] ?? (string) $index ) . '" class="yat-tools-group" data-tools-group="' . esc_attr( $section['key'] ?? (string) $index ) . '" data-tools-keywords="' . esc_attr( $section['label'] . ' ' . $section['keywords'] ) . '"><h2><span class="dashicons ' . esc_attr( $section['icon'] ) . '" aria-hidden="true"></span>' . esc_html( $section['label'] ) . '</h2><p>' . esc_html( $section['description'] ) . '</p><div class="yat-tools-links">';
            foreach ( $section['items'] as $item ) {
                echo '<a href="' . esc_url( $item['url'] ) . '" data-tools-keywords="' . esc_attr( $item['label'] . ' ' . $item['slug'] . ' ' . ( $item['keywords'] ?? '' ) ) . '"><span>' . esc_html( $item['label'] ) . ( ! empty( $item['locked'] ) ? '<small class="yat-pro-badge">Pro</small>' : '' ) . ( ! empty( $item['description'] ) ? '<small class="yat-tool-description">' . esc_html( $item['description'] ) . '</small>' : '' ) . '</span><span aria-hidden="true">→</span></a>';
            }
            echo '</div></section>';
        }
        echo '</div><div class="yat-tools-empty" hidden><p>' . esc_html__( 'No tools match. Try another search.', 'yatoon-booking-system' ) . '</p><button type="button" class="button" data-tools-reset>' . esc_html__( 'Clear search and filters', 'yatoon-booking-system' ) . '</button></div></div><p class="yat-tools-status" id="yat-tools-status" role="status" aria-live="polite"></p></div>';
    }

    private static function daily_parent() {
        $page = self::current_page();
        $workspace = self::current_workspace();
        if ( 'appointments' === $workspace && ! in_array( $page, array( 'yatoon-dashboard', 'yatoon-calendar', 'sbs-bookings' ), true ) ) { return 'sbs-bookings'; }
        if ( 'customers' === $workspace && 'yatoon-clients' !== $page ) { return 'yatoon-clients'; }
        if ( 'services' === $workspace && ! in_array( $page, array( 'sbs-staff', 'sbs-services' ), true ) ) {
            return in_array( $page, array( 'yatoon-resources', 'yatoon-service-stages' ), true ) ? 'sbs-services' : 'sbs-staff';
        }
        return $page;
    }

    /**
     * Translate a label that was registered as plain English text (menu titles and shortcuts).
     * Each message id also exists as a literal elsewhere in the plugin, so the catalogs already cover it.
     */
    public static function translate_dynamic( $text ) {
        // phpcs:ignore WordPress.WP.I18n.LowLevelTranslationFunction, WordPress.WP.I18n.NonSingularStringLiteralText -- Registered English labels passed through the plugin catalog.
        return translate( (string) $text, 'yatoon-booking-system' );
    }

    public static function setting_shortcuts() {
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { return array(); }
        $definitions = array(
            array( 'Choose theme & preview', 'colors#yatoon-theme-manager-picker', 'appearance', 'theme template preview seasonal halloween custom frontend appearance 主题 换主题 预览 模板 节日 外观' ),
            array( 'Business details', 'general&section=overview', 'overview', 'general business currency timezone shop name 商家 时区 货币 币种' ),
            array( 'Business Hours', 'hours', 'hours', 'business hours opening closing lunch break 营业时间 工作时间 午休 开门 关门' ),
            array( 'Booking rules & policies', 'general&section=rules', 'rules', 'rules policies cancellation lead time 预约规则 提前预约 政策' ),
            array( 'Customer self-service', 'customer_self_service', 'self-service', 'customer self service reschedule cancel 改期 自助取消 客户自助' ),
            array( 'Customer Portal & Messaging', 'general&section=portal', 'portal', 'customer portal messaging text us whatsapp 客户门户 消息' ),
            array( 'Email settings', 'email', 'email', 'email sender 邮件 发件人' ),
            array( 'Booking platforms', 'general&section=platform', 'platform', 'local square vagaro booking platform API 平台 连接' ),
            array( 'Payment methods & deposits', 'general&section=deposit', 'deposit', 'payments deposit prepay stripe paypal square tax tips 押金 定金 订金 预付 支付 退款 小费' ),
            array( 'Integrations', 'integrations', 'integrations', 'webhook zoom google meet woocommerce zapier make n8n integrations 集成 自动化 视频会议' ),
        );
        $items = array();
        foreach ( $definitions as $definition ) {
            if ( 'appearance' === $definition[2] && ! ybs_is_pro() ) { $definition[1] = 'general&section=platform&panel=appearance#yt-sec-experience'; }
            $items[] = array( 'slug' => 'yatoon-booking-system', 'label' => self::translate_dynamic( $definition[0] ), 'url' => admin_url( 'admin.php?page=yatoon-booking-system&tab=' . $definition[1] ), 'keywords' => $definition[3], 'section' => $definition[2], 'icon' => 'dashicons-admin-settings', 'locked' => ! ybs_is_pro() && in_array( $definition[2], array( 'deposit', 'integrations' ), true ) );
        }
        return $items;
    }

    public static function enqueue() {
        $page = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // Read-only screen selection.
        if ( ! YATOON_App_Shell::is_booking_admin_page() || ! YATOON_Access::can( 'yatoon_access_admin' ) ) { return; }
        wp_enqueue_style( 'yatoon-admin-tools', SBS_PLUGIN_URL . 'assets/css/admin-tools.css', array( 'yatoon-admin-mobile' ), YATOON_INTERNAL_BUILD );
        wp_enqueue_style( 'yatoon-admin-clean', SBS_PLUGIN_URL . 'assets/css/admin-clean.css', array( 'yatoon-admin-tools' ), YATOON_INTERNAL_BUILD );
        wp_localize_script( 'yatoon-app-shell-js', 'yatoonToolsStrings', array( 'results' => /* translators: %d: number of tools found. */ __( '%d tools found', 'yatoon-booking-system' ) ) );
        wp_enqueue_script( 'yatoon-admin-tools', SBS_PLUGIN_URL . 'assets/js/admin-tools.js', array( 'yatoon-navigation-search', 'yatoon-app-shell-js' ), YATOON_INTERNAL_BUILD, true );
    }

    public static function render() {
        if ( ! YATOON_Access::can( 'yatoon_access_admin' ) ) { return; }
        $groups = self::get_tool_groups();
        foreach ( $groups as &$group ) {
            if ( 'settings' !== $group['key'] ) { continue; }
            $group['items'] = array();
            foreach ( self::sections_for( 'settings' ) as $section ) {
                $group['items'] = array_merge( $group['items'], $section['items'] );
            }
        }
        unset( $group );
        echo '<div class="wrap yat-tools" id="yatoon-tools"><header class="yat-tools-header"><div><h1>' . esc_html__( 'All tools', 'yatoon-booking-system' ) . '</h1><p>' . esc_html__( 'Find the right place to manage your salon.', 'yatoon-booking-system' ) . '</p></div></header>';
        echo '<label class="yat-tools-search" for="yat-tools-search"><span class="dashicons dashicons-search" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html__( 'Search tools', 'yatoon-booking-system' ) . '</span><input id="yat-tools-search" type="search" placeholder="' . esc_attr__( 'Search tools or a category…', 'yatoon-booking-system' ) . '" autocomplete="off" aria-controls="yat-tools-grid"><kbd>/</kbd></label><p class="yat-search-help">' . esc_html__( 'Try: business hours, deposits, staff priority, SMS or backup.', 'yatoon-booking-system' ) . '</p>';
        echo '<div class="yat-directory-layout"><nav class="yat-tools-tabs" aria-label="' . esc_attr__( 'Tool categories', 'yatoon-booking-system' ) . '"><button type="button" data-tools-filter="all" aria-pressed="true">' . esc_html__( 'All', 'yatoon-booking-system' ) . '</button>';
        foreach ( $groups as $index => $group ) { echo '<button type="button" data-tools-filter="' . esc_attr( $group['key'] ) . '" aria-pressed="false">' . esc_html( $group['label'] ) . '</button>'; }
        echo '</nav><div class="yat-tools-grid" id="yat-tools-grid">';
        foreach ( $groups as $index => $group ) {
            echo '<section id="' . esc_attr( $group['key'] ) . '" class="yat-tools-group" data-tools-group="' . esc_attr( $group['key'] ) . '" data-tools-keywords="' . esc_attr( $group['label'] . ' ' . $group['keywords'] ) . '"><h2><span class="dashicons ' . esc_attr( $group['icon'] ) . '" aria-hidden="true"></span>' . esc_html( $group['label'] ) . '</h2><p>' . esc_html( $group['description'] ) . '</p><div class="yat-tools-links">';
            foreach ( $group['items'] as $item ) {
                echo '<a href="' . esc_url( $item['url'] ) . '" data-tools-keywords="' . esc_attr( $item['label'] . ' ' . $item['slug'] . ' ' . ( $item['keywords'] ?? '' ) ) . '"><span>' . esc_html( $item['label'] ) . ( ! empty( $item['locked'] ) ? '<small class="yat-pro-badge">Pro</small>' : '' ) . ( ! empty( $item['description'] ) ? '<small class="yat-tool-description">' . esc_html( $item['description'] ) . '</small>' : '' ) . '</span><span aria-hidden="true">↗</span></a>';
            }
            echo '</div></section>';
        }
        echo '</div><div class="yat-tools-empty" hidden><p>' . esc_html__( 'No tools match. Try another search or category.', 'yatoon-booking-system' ) . '</p><button type="button" class="button" data-tools-reset>' . esc_html__( 'Clear search and filters', 'yatoon-booking-system' ) . '</button></div></div><p class="yat-tools-status" id="yat-tools-status" role="status" aria-live="polite"></p></div>';
    }
}
