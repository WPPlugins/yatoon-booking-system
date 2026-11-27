<?php
/** Shared vocabulary and destination paths for admin navigation. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class YATOON_Admin_Search {
    public static function catalog() {
        return array(
            'yatoon-dashboard' => array( 'today home dashboard 首页 今日 工作台 控制台', __( 'Today’s appointments and daily overview.', 'yatoon-booking-system' ) ),
            'yatoon-calendar' => array( 'calendar schedule diary availability 日历 排班 日程 可预约时间', __( 'View appointments and available times.', 'yatoon-booking-system' ) ),
            'sbs-bookings' => array( 'bookings appointments reservation history cancel reschedule check in 预约 预订 预约记录 改期 取消预约 到店 签到', __( 'Find, update and check in appointments.', 'yatoon-booking-system' ) ),
            'sbs-waitlist' => array( 'waitlist queue waiting 候补 等候 排队', __( 'Manage customers waiting for an opening.', 'yatoon-booking-system' ) ),
            'yatoon-recurring' => array( 'recurring repeat series recurring appointments 重复预约 周期预约 每周预约', __( 'Manage repeating appointments.', 'yatoon-booking-system' ) ),
            'yatoon-closed-dates' => array( 'holidays closure vacation closed dates 休息日 节假日 放假 停业 关店', __( 'Block holidays and closed dates.', 'yatoon-booking-system' ) ),
            'yatoon-group-sessions' => array( 'group class attendees capacity 团体预约 课程 团课 容量', __( 'Manage classes and group appointments.', 'yatoon-booking-system' ) ),
            'yatoon-clients' => array( 'customers clients crm contacts visit history 顾客 客户 客人 客户档案 消费记录 到店记录', __( 'Customer profiles and appointment history.', 'yatoon-booking-system' ) ),
            'sbs-messages' => array( 'messages inbox conversations text us 消息 客户消息 留言 收件箱 客户沟通', __( 'Read and manage customer conversations.', 'yatoon-booking-system' ) ),
            'sbs-blacklist' => array( 'blacklist block deny phone email 黑名单 拉黑 屏蔽客户', __( 'Manage blocked customers and contact details.', 'yatoon-booking-system' ) ),
            'yatoon-cards' => array( 'saved card customer cards 已保存银行卡 客户银行卡', __( 'Manage customer cards.', 'yatoon-booking-system' ) ),
            'sbs-services' => array( 'services treatment duration price category addon add on options 服务 项目 服务价格 时长 分类 加项 附加项目 选项组', __( 'Edit services, prices, durations and add-ons.', 'yatoon-booking-system' ) ),
            'sbs-staff' => array( 'staff team employee technician schedule priority order assignment any staff 员工 技师 团队 员工排班 员工排序 员工优先级 自动分配 任意员工', __( 'Manage staff, work schedules and assignment order.', 'yatoon-booking-system' ) ),
            'yatoon-resources' => array( 'resources room chair equipment capacity 资源 房间 座椅 设备 工位', __( 'Manage shared rooms, chairs and equipment.', 'yatoon-booking-system' ) ),
            'yatoon-locations' => array( 'locations store branches multi location 门店 分店 多门店 地址', __( 'Manage business locations.', 'yatoon-booking-system' ) ),
            'yatoon-staff-locations' => array( 'staff locations employee branch 门店员工 员工门店 跨店排班', __( 'Assign staff and services to locations.', 'yatoon-booking-system' ) ),
            'yatoon-service-stages' => array( 'service stages processing waiting hands on 服务阶段 操作时间 等待时间 分段服务', __( 'Set service processing and waiting stages.', 'yatoon-booking-system' ) ),
            'yatoon-booking-channels' => array( 'booking channels website page shortcode embed link 预约入口 预约页面 网站 短代码 嵌入 预约链接', __( 'Find booking pages, links and embed options.', 'yatoon-booking-system' ) ),
            'sbs-brand' => array( 'brand colors colour appearance theme logo font design 品牌 颜色 配色 主题 外观 标志 字体 背景 按钮', __( 'Customize the booking page’s brand and appearance.', 'yatoon-booking-system' ) ),
            'yatoon-form-fields' => array( 'form fields intake custom field required 表单 自定义字段 必填 电话 姓名 备注', __( 'Choose the information customers provide.', 'yatoon-booking-system' ) ),
            'yatoon-service-menu' => array( 'service menu shortcode display price list 服务菜单 价目表 展示菜单', __( 'Build a customer-facing service menu.', 'yatoon-booking-system' ) ),
            'yatoon-gallery' => array( 'gallery photos pictures images work portfolio upload 图库 照片 图片 作品 相册 上传', __( 'Add and arrange the photos on your gallery page.', 'yatoon-booking-system' ) ),
            'yatoon-catalog-settings' => array( 'catalog gallery pictures images categories 目录 图库 照片 图片 作品展示', __( 'Configure the service catalog and gallery.', 'yatoon-booking-system' ) ),
            'yatoon-walkins' => array( 'walk in walk-ins queue turn list rotation clock in check in 顾客 排队 轮牌 轮钟 打卡 签到 上钟', __( 'Add walk-ins and share them out by turns.', 'yatoon-booking-system' ) ),
            'yatoon-orders' => array( 'orders payments invoice receipts commerce 订单 支付记录 发票 收据 交易 收款记录', __( 'Review orders, invoices and payment records.', 'yatoon-booking-system' ) ),
            'yatoon-automations' => array( 'automations workflows triggers follow up 自动化 工作流 自动回访 触发器', __( 'Set up automated follow-ups and workflows.', 'yatoon-booking-system' ) ),
            'yatoon-broadcasts' => array( 'broadcast campaigns bulk email sms marketing 群发 营销 群发短信 群发邮件 活动', __( 'Send customer campaigns.', 'yatoon-booking-system' ) ),
            'yatoon-reviews' => array( 'reviews ratings feedback google 评价 评论 评分 口碑', __( 'Manage customer reviews and feedback.', 'yatoon-booking-system' ) ),
            'yatoon-loyalty' => array( 'loyalty rewards points retention 积分 会员积分 奖励 忠诚度', __( 'Manage customer points and rewards.', 'yatoon-booking-system' ) ),
            'yatoon-loyalty-migration' => array( 'loyalty migration points import 积分迁移 积分导入', __( 'Migrate customer loyalty data.', 'yatoon-booking-system' ) ),
            'yatoon-loyalty-transfer' => array( 'loyalty transfer points 积分转移 积分转账', __( 'Transfer customer loyalty balances.', 'yatoon-booking-system' ) ),
            'yatoon-dynamic-pricing' => array( 'dynamic pricing peak off peak 动态定价 高峰价格 分时价格', __( 'Configure time-based pricing.', 'yatoon-booking-system' ) ),
            'yatoon-cancellation-fees' => array( 'cancellation fees cancel policy 取消费用 取消费 违约金', __( 'Configure cancellation fees.', 'yatoon-booking-system' ) ),
            'yatoon-daily-close' => array( 'daily close end of day cash drawer count till close out z report over short 日结 结账 每日结账 收银 现金 对账 交班 盘点', __( 'Count the cash drawer and see what came in today.', 'yatoon-booking-system' ) ),
            'yatoon-attendance' => array( 'attendance time clock clock in clock out timesheet hours worked payroll missing clock out 考勤 打卡 上班 下班 工时 出勤 签到 签退 补卡', __( 'See clock-in times and hours worked, and fix missed clock-outs.', 'yatoon-booking-system' ) ),
            'yatoon-reports' => array( 'reports analytics revenue sales export 报表 营收 营业额 统计 收入 导出报表', __( 'Review bookings, revenue and business results.', 'yatoon-booking-system' ) ),
            'yatoon-insights' => array( 'insights reliability audit metrics 洞察 审计 可靠性 指标', __( 'Review business insights and reliability.', 'yatoon-booking-system' ) ),
            'sbs-notifications' => array( 'notifications email reminders confirmation templates 通知 提醒 邮件模板 预约确认 预约提醒 评价邀请', __( 'Configure confirmations, reminders and invitations.', 'yatoon-booking-system' ) ),
            'sbs-sms-pro' => array( 'sms whatsapp twilio text message 短信 短信通知 短信模板 WhatsApp通知', __( 'Connect SMS and WhatsApp messaging.', 'yatoon-booking-system' ) ),
            'sbs-gcal-pro' => array( 'google calendar oauth busy sync 谷歌日历 日历同步 双向同步', __( 'Connect and synchronize Google Calendar.', 'yatoon-booking-system' ) ),
            'yatoon-microsoft-graph' => array( 'microsoft outlook calendar graph 微软日历 Outlook同步', __( 'Connect Microsoft calendar services.', 'yatoon-booking-system' ) ),
            'yatoon-deposit-pro' => array( 'deposit prepay stripe paypal square refund payment gateways 押金 定金 订金 预付 预付款 支付网关 退款', __( 'Configure payments, deposits and prepayment.', 'yatoon-booking-system' ) ),
            'yatoon-identity' => array( 'identity login authentication verification 登录 身份验证 验证码', __( 'Configure customer identity and sign-in.', 'yatoon-booking-system' ) ),
            'yatoon-ai-assistant' => array( 'ai assistant artificial intelligence model 人工智能 AI助手 智能助手 模型', __( 'Configure the AI assistant.', 'yatoon-booking-system' ) ),
            'yatoon-feature-modules' => array( 'features modules enable disable 功能模块 功能开关 启用 停用 隐藏功能', __( 'Enable the optional features your business needs.', 'yatoon-booking-system' ) ),
            'yatoon-setup-wizard' => array( 'setup wizard onboarding install 新手 设置向导 安装向导 初始化', __( 'Follow the guided business setup.', 'yatoon-booking-system' ) ),
            'yatoon-help' => array( 'help demo guide documentation 帮助 演示 教程 使用说明', __( 'Find setup guidance and help.', 'yatoon-booking-system' ) ),
            'yatoon-addons' => array( 'plans features upgrade license pro pricing 升级 版本 授权 许可证 订阅', __( 'Compare plans and available features.', 'yatoon-booking-system' ) ),
            'yatoon-import' => array( 'import export backup restore csv migration bookly amelia 导入 导出 备份 恢复 数据迁移 完整备份', __( 'Import, export, back up and restore data.', 'yatoon-booking-system' ) ),
            'yatoon-migrate' => array( 'migrate migration upgrade 迁移 数据迁移', __( 'Migrate existing booking data.', 'yatoon-booking-system' ) ),
            'yatoon-checkout-recovery' => array( 'checkout recovery paid unbooked payment interrupted 支付恢复 结账恢复 已付款未预约 支付未预约', __( 'Investigate interrupted checkout and booking results.', 'yatoon-booking-system' ) ),
            'yatoon-availability-diagnosis' => array( 'availability diagnosis slots unavailable troubleshooting 无法预约 没有时段 可用时间 排班诊断 时段诊断', __( 'Find out why a booking time is unavailable.', 'yatoon-booking-system' ) ),
            'yatoon-performance' => array( 'performance slow speed ajax profiling 性能 速度 卡顿 慢查询', __( 'Inspect booking system performance.', 'yatoon-booking-system' ) ),
            'yatoon-operations' => array( 'operations jobs health recovery webhooks diagnostics 运维 健康检查 任务 故障 恢复', __( 'Inspect system health and background tasks.', 'yatoon-booking-system' ) ),
            'sbs-sync-log' => array( 'sync logs errors square vagaro 同步 日志 同步失败 错误记录', __( 'Review synchronization history and errors.', 'yatoon-booking-system' ) ),
        );
    }

    /**
     * Every individual setting, so a merchant can search for "logo", "tip" or "cancel window"
     * and land on that exact field. The list is generated from the admin screens
     * (tools/gen_search_catalog.py) and shipped with the plugin.
     */
    public static function settings_items() {
        $file = YATOON_PLUGIN_DIR . 'includes/admin-search-settings.php';
        if ( ! is_readable( $file ) || ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { return array(); }
        $rows  = include $file;
        $items = array();
        foreach ( (array) $rows as $row ) {
            list( $label, $page, $query, $field, $group, $keywords ) = $row;
            $url = admin_url( 'admin.php?page=' . $page . ( $query ? '&' . $query : '' ) . '&yfocus=' . rawurlencode( $field ) );
            $items[] = array( 'label' => $label, 'url' => $url, 'icon' => 'dashicons-admin-settings', 'keywords' => strtolower( $label . ' ' . $keywords ), 'group' => $group, 'setting' => true );
        }
        return self::prepare_index( $items );
    }

    public static function ajax_settings_index() {
        check_ajax_referer( 'yatoon_settings_search', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) { wp_send_json_error( null, 403 ); }
        // Admin AJAX never builds the admin menu, and the index checks every target against it.
        if ( ! YATOON_Admin_Navigation::get_registered_entries() ) {
            if ( ! function_exists( 'add_submenu_page' ) ) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; }
            ob_start();
            do_action( 'admin_menu' );
            ob_end_clean();
        }
        wp_send_json_success( self::settings_items() );
    }

    public static function metadata( $slug ) {
        static $catalog = null;
        if ( null === $catalog ) { $catalog = self::catalog(); }
        return $catalog[ $slug ] ?? array( '', '' );
    }

    /** Use the actual target, permissions and workspace for every result. */
    public static function prepare_index( $index ) {
        $registered = YATOON_Admin_Navigation::get_registered_entries();
        $groups = YATOON_Admin_Navigation::workspace_definitions();
        $paths = array();
        foreach ( $groups as $group ) {
            foreach ( array_merge( array( $group['primary'] ), $group['slugs'] ) as $slug ) { $paths[ $slug ] = $group['label']; }
        }
        $clean = array();
        foreach ( $index as $item ) {
            if ( ! is_array( $item ) || empty( $item['label'] ) || empty( $item['url'] ) ) { continue; }
            $target = wp_parse_url( $item['url'] );
            $admin = wp_parse_url( admin_url( 'admin.php' ) );
            if ( ! is_array( $target ) || ( $target['scheme'] ?? '' ) !== ( $admin['scheme'] ?? '' ) || ( $target['host'] ?? '' ) !== ( $admin['host'] ?? '' ) || ( $target['port'] ?? null ) !== ( $admin['port'] ?? null ) || ( $target['path'] ?? '' ) !== ( $admin['path'] ?? '' ) ) { continue; }
            $params = array();
            parse_str( (string) wp_parse_url( $item['url'], PHP_URL_QUERY ), $params );
            $slug = isset( $params['page'] ) && is_string( $params['page'] ) ? $params['page'] : '';
            if ( ! isset( $registered[ $slug ] ) || ! current_user_can( $registered[ $slug ][1] ) || ( 'yatoon-booking-system' === $slug && ! YATOON_Access::can( 'yatoon_manage_settings' ) ) ) { continue; }
            $metadata = self::metadata( $slug );
            if ( YATOON_Access::is_front_desk() && ! in_array( $slug, array( 'yatoon-dashboard', 'sbs-bookings', 'yatoon-calendar', 'yatoon-clients', 'yatoon-orders', 'sbs-messages' ), true ) ) { continue; }
            $item['label'] = YATOON_Admin_Navigation::translate_dynamic( $item['label'] ); // Existing menu translations are shared with search.
            $is_setting = ! empty( $item['setting'] );
            $item['keywords'] = ( $item['keywords'] ?? '' ) . ( $is_setting ? '' : ' ' . $metadata[0] );
            $item['description'] = $is_setting ? '' : $metadata[1];
            $path = $paths[ $slug ] ?? __( 'Advanced tools', 'yatoon-booking-system' );
            $destination = preg_replace( '/\s+Pro:$/', '', trim( wp_strip_all_tags( (string) $registered[ $slug ][0] ) ) );
            $destination = YATOON_Admin_Navigation::translate_dynamic( $destination );
            if ( 'yatoon-booking-system' === $slug ) {
                $tab = isset( $params['tab'] ) && is_string( $params['tab'] ) ? $params['tab'] : 'general';
                if ( 'colors' === $tab || 'appearance' === ( $params['panel'] ?? '' ) ) { $path = $groups['website']['label']; }
                elseif ( 'staff_crud' === $tab ) { $path = $groups['services']['label']; }
                else { $path = $groups['settings']['label']; }
                $tabs = array( 'general' => __( 'General', 'yatoon-booking-system' ), 'hours' => __( 'Business Hours', 'yatoon-booking-system' ), 'customer_self_service' => __( 'Customer self-service', 'yatoon-booking-system' ), 'email' => __( 'Email', 'yatoon-booking-system' ), 'sms' => __( 'SMS & WhatsApp', 'yatoon-booking-system' ), 'calendar' => __( 'Google Calendar', 'yatoon-booking-system' ), 'integrations' => __( 'Integrations', 'yatoon-booking-system' ), 'colors' => __( 'Brand & Colors', 'yatoon-booking-system' ), 'staff_crud' => __( 'Staff', 'yatoon-booking-system' ) );
                $destination = $tabs[ $tab ] ?? $destination;
            }
            $located = YATOON_Admin_Navigation::describe_destination( $slug, $params );
            if ( $located ) { $path = $located[0] . ( $located[1] !== $located[0] ? ' › ' . $located[1] : '' ); $destination = $located[2]; }
            $group_label = $is_setting && ! empty( $item['group'] ) ? ' › ' . $item['group'] : '';
            $item['path'] = $path . ( $destination !== $path && $destination !== $item['label'] ? ' › ' . $destination : '' ) . ( $is_setting ? $group_label : ( $path !== $item['label'] ? ' › ' . $item['label'] : '' ) );
            foreach ( $groups as $group ) {
                if ( $group['primary'] === $slug && ! $item['description'] ) { $item['description'] = $group['description']; }
            }
            $label = trim( wp_strip_all_tags( (string) $registered[ $slug ][0] ) );
            $item['locked'] = (bool) preg_match( '/\s+Pro:$/', $label ) && 'sbs-brand' !== $slug;
            $item['locked'] = $item['locked'] || ( ! ybs_is_pro() && 'yatoon-booking-system' === $slug && in_array( $params['tab'] ?? '', array( 'sms', 'calendar', 'integrations' ), true ) );
            // Merge aliases by destination, so duplicate menu names never fill the list.
            $canonical = $params;
            if ( 'yatoon-booking-system' === $slug && ! isset( $canonical['tab'] ) ) { $canonical['tab'] = 'general'; }
            ksort( $canonical );
            $key = http_build_query( $canonical ) . '#' . ( $target['fragment'] ?? '' );
            if ( isset( $clean[ $key ] ) ) {
                $clean[ $key ]['keywords'] .= ' ' . $item['label'] . ' ' . $item['keywords'];
            } else { $clean[ $key ] = $item; }
        }
        return array_values( $clean );
    }
}
