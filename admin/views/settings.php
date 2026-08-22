<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Show saved notice - handled inline in the template below to avoid duplicate notices.

global $wpdb;

$active_tab = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
$is_pro = function_exists('ybs_is_pro') ? ybs_is_pro() : false;

$tabs = array(
    'general'    => 'General',
    'hours'      => 'Business Hours',
    'email'      => 'Email',
    'sms'        => 'SMS & WhatsApp',
    'calendar'   => 'Google Calendar',
    'integrations' => 'Integrations',
    'colors'     => 'Brand & Colors',
    'staff_crud' => 'Staff',
);
if (!$is_pro) {
    $tabs['sms'] = 'SMS & WhatsApp';
    $tabs['calendar'] = 'Google Calendar';
    $tabs['integrations'] = 'Integrations';
    $tabs['colors'] = 'Brand & Colors';
    $tabs['staff_crud'] = 'Staff';
}

$yatoon_find_shortcode_page = static function ( $shortcode ) use ( $wpdb ) {
    $like = '%' . $wpdb->esc_like( '[' . $shortcode ) . '%';
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    return absint( $wpdb->get_var( $wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_content LIKE %s ORDER BY ID DESC LIMIT 1",
        $like
    ) ) );
};

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
$yatoon_setup_service_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_services WHERE is_active = 1" );
$yatoon_setup_staff_count   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_staff WHERE is_active = 1 AND is_bookable = 1" );
$yatoon_setup_booking_page_id = $yatoon_find_shortcode_page( 'yatoon_booking' );
$yatoon_setup_manage_page_id  = absint( get_option( 'yatoon_manage_booking_page_id', 0 ) );
$yatoon_setup_portal_page_id  = $yatoon_find_shortcode_page( 'yatoon_customer_portal' );
$yatoon_setup_staff_portal_page_id = $yatoon_find_shortcode_page( 'yatoon_staff_portal' );
$yatoon_setup_items = array(
    array(
        'done'   => $yatoon_setup_service_count > 0,
        'label'  => 'Active services',
        'detail' => $yatoon_setup_service_count > 0 ? $yatoon_setup_service_count . ' active service(s)' : 'Add at least one visible service.',
        'url'    => admin_url( 'admin.php?page=sbs-services' ),
    ),
    array(
        'done'   => $yatoon_setup_staff_count > 0,
        'label'  => 'Bookable staff',
        'detail' => $yatoon_setup_staff_count > 0 ? $yatoon_setup_staff_count . ' bookable staff member(s)' : 'Add at least one active, bookable staff member.',
        'url'    => admin_url( 'admin.php?page=sbs-staff' ),
    ),
    array(
        'done'   => $yatoon_setup_booking_page_id > 0,
        'label'  => 'Booking page',
        'detail' => $yatoon_setup_booking_page_id ? 'Page found: ' . get_the_title( $yatoon_setup_booking_page_id ) : 'Create a public page with [yatoon_booking].',
        'url'    => $yatoon_setup_booking_page_id ? get_permalink( $yatoon_setup_booking_page_id ) : admin_url( 'post-new.php?post_type=page' ),
    ),
    array(
        'done'   => $yatoon_setup_manage_page_id > 0,
        'label'  => 'Manage Booking page',
        'detail' => $yatoon_setup_manage_page_id ? 'Selected: ' . get_the_title( $yatoon_setup_manage_page_id ) : 'Create/select a page with [yatoon_manage_booking].',
        'url'    => admin_url( 'admin.php?page=yatoon-booking-system&tab=email' ),
    ),
    array(
        'done'   => $yatoon_setup_portal_page_id > 0 || get_option( 'yatoon_portal_url', '' ),
        'label'  => 'Customer Portal',
        'detail' => ( $yatoon_setup_portal_page_id || get_option( 'yatoon_portal_url', '' ) ) ? 'Customer lookup portal is configured.' : 'Create a page with [yatoon_customer_portal].',
        'url'    => admin_url( 'admin.php?page=yatoon-booking-system&tab=general' ),
    ),
    array(
        'done'   => $yatoon_setup_staff_portal_page_id > 0,
        'label'  => 'Staff Portal',
        'detail' => $yatoon_setup_staff_portal_page_id ? 'Page found: ' . get_the_title( $yatoon_setup_staff_portal_page_id ) : 'Create a staff app page with [yatoon_staff_portal].',
        'url'    => $yatoon_setup_staff_portal_page_id ? get_permalink( $yatoon_setup_staff_portal_page_id ) : admin_url( 'admin.php?page=yatoon-booking-system&tab=general' ),
    ),
    array(
        'done'   => get_option( 'yatoon_send_confirmation_email', '1' ) === '1',
        'label'  => 'Confirmation email',
        'detail' => get_option( 'yatoon_send_confirmation_email', '1' ) === '1' ? 'Enabled after booking.' : 'Turn on customer confirmation emails.',
        'url'    => admin_url( 'admin.php?page=yatoon-booking-system&tab=email' ),
    ),
    array(
        'done'   => get_option( 'yatoon_reminder_enabled', '1' ) === '1',
        'label'  => 'Reminder emails',
        'detail' => get_option( 'yatoon_reminder_enabled', '1' ) === '1' ? 'Appointment reminders are enabled.' : 'Enable reminders to reduce no-shows.',
        'url'    => admin_url( 'admin.php?page=sbs-notifications' ),
    ),
    array(
        'done'   => get_option( 'yatoon_review_enabled', '1' ) === '1' && get_option( 'yatoon_review_google_link', '' ),
        'label'  => 'Review request',
        'detail' => get_option( 'yatoon_review_google_link', '' ) ? 'Google review link is set.' : 'Add your Google review link.',
        'url'    => admin_url( 'admin.php?page=sbs-notifications' ),
    ),
);
$yatoon_setup_done = count( array_filter( $yatoon_setup_items, static function ( $item ) {
    return ! empty( $item['done'] );
} ) );
?>
<div class="wrap yatoon-settings-page">
    <h1 style="margin-bottom:0;"><?php esc_html_e( 'Yatoon Booking Settings', 'yatoon-booking-system' ); ?></h1>
    <?php if ($is_pro): ?><p style="color:#6b7280;margin-top:4px;"><?php esc_html_e( 'Pro version active', 'yatoon-booking-system' ); ?></p><?php else: ?><p style="color:#6b7280;margin-top:4px;"><?php esc_html_e( 'Free version', 'yatoon-booking-system' ); ?></p><?php endif; ?>
    <?php settings_errors(); ?>
    <?php if (isset($_GET['settings-updated']) && $_GET['settings-updated'] === 'true') : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved successfully!', 'yatoon-booking-system' ); ?></p></div>
    <?php endif; ?>
    <?php if (isset($_GET['saved']) && $_GET['saved'] === '1') : ?>
        <div class="notice notice-success is-dismissible"><p><strong><?php esc_html_e( 'Settings saved successfully!', 'yatoon-booking-system' ); ?></strong></p></div>
    <?php elseif (isset($_GET['saved'])) : ?>
        <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Business hours saved successfully!', 'yatoon-booking-system' ); ?></p></div>
    <?php endif; ?>
    <?php if (isset($_GET['google_connected'])) : ?>
        <div class="notice notice-success"><p><?php esc_html_e( 'Google Calendar connected!', 'yatoon-booking-system' ); ?></p></div>
    <?php elseif (isset($_GET['google_error'])) : ?>
        <div class="notice notice-error"><p><?php esc_html_e( 'Google Calendar connection failed.', 'yatoon-booking-system' ); ?></p></div>
    <?php endif; ?>

    <nav class="nav-tab-wrapper" style="margin-bottom:20px;">
        <?php foreach ($tabs as $slug => $label) : ?>
            <a href="<?php echo esc_url( admin_url('admin.php?page=yatoon-booking-system&tab=' . $slug) ); ?>"
               class="nav-tab <?php echo $active_tab === $slug ? 'nav-tab-active' : ''; ?>">
                <?php echo esc_html( $label ); ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <?php if ( $is_pro && in_array( $active_tab, array( 'general', 'sms', 'calendar', 'integrations' ), true ) ) : ?>
        <div class="notice notice-warning inline" style="margin:0 0 18px;">
            <p><strong><?php esc_html_e( 'Encrypted credential recovery:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Yatoon encrypts saved API secrets using the WordPress security salts in', 'yatoon-booking-system' ); ?> <code>wp-config.php</code>. <?php esc_html_e( 'If those salts are rotated, re-enter and test all Yatoon integration credentials afterward.', 'yatoon-booking-system' ); ?></p>
        </div>
    <?php endif; ?>

<?php if (!$is_pro && in_array($active_tab, array('sms', 'calendar', 'integrations', 'colors', 'staff_crud'), true)) : ?>
    <?php YATOON_Admin::render_pro_gate('Premium Settings', 'This settings area requires an active Pro license.'); ?>
    </div>
    <?php return; ?>
<?php elseif ($active_tab === 'general') : ?>

    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('yatoon_save_general_settings'); ?>
        <input type="hidden" name="action" value="yatoon_save_general_settings">
        <input type="hidden" name="yatoon_return_tab" value="<?php echo esc_attr($active_tab); ?>">
        <?php
        $active_platform = get_option('yatoon_active_platform', 'local');
        if ( ! $is_pro ) {
            $active_platform = 'local';
        }
        $yatoon_general_subtabs = array(
            'overview' => 'Overview',
            'platform' => 'Platform & Booking Setup',
            'rules'    => 'Rules & Policies',
            'portal'   => 'Customer Portal & Messaging',
            'deposit'  => 'Payments',
        );
        ?>

        <div class="yatoon-subtab-nav" role="tablist" aria-label="<?php echo esc_attr__( 'Settings sections', 'yatoon-booking-system' ); ?>">
            <?php foreach ( $yatoon_general_subtabs as $yt_slug => $yt_label ) : ?>
                <button type="button" class="yatoon-subtab-btn<?php echo $yt_slug === 'overview' ? ' is-active' : ''; ?>" data-yatoon-subtab="<?php echo esc_attr( $yt_slug ); ?>" role="tab"><?php echo esc_html( $yt_label ); ?></button>
            <?php endforeach; ?>
        </div>
        <div class="yatoon-settings-viewbar" role="group" aria-label="<?php echo esc_attr__( 'Settings detail level', 'yatoon-booking-system' ); ?>">
            <div>
                <strong><?php esc_html_e( 'Recommended view', 'yatoon-booking-system' ); ?></strong>
                <span><?php esc_html_e( 'Common store settings stay visible. Developer credentials and sync internals are tucked away until needed.', 'yatoon-booking-system' ); ?></span>
            </div>
            <button type="button" class="button" id="yatoon-toggle-advanced" aria-pressed="false"><?php esc_html_e( 'Show advanced', 'yatoon-booking-system' ); ?></button>
        </div>
        <style>
            .yatoon-settings-viewbar{display:flex;align-items:center;justify-content:space-between;gap:16px;margin:0 0 16px;padding:12px 14px;background:#f8fafc;border:1px solid #dbe3ee;border-radius:10px}
            .yatoon-settings-viewbar strong{display:block;color:#0f172a}.yatoon-settings-viewbar span{display:block;margin-top:2px;color:#64748b;font-size:12px}
            .yatoon-advanced-setting[hidden]{display:none!important}.yatoon-advanced-setting{border-left:3px solid #cbd5e1}
            @media(max-width:782px){.yatoon-settings-viewbar{align-items:flex-start;flex-direction:column}.yatoon-settings-viewbar .button{width:100%}}
        </style>
        <script>
        (function() {
            var STORAGE_KEY = 'yatoon_settings_general_subtab';
            var ADVANCED_KEY = 'yatoon_settings_show_advanced';
            var advancedPattern = /webhook|signature key|api secret|client secret|access token|location id|business id|sync interval|debug|oauth|cron|environment/i;
            function markAdvancedSettings() {
                document.querySelectorAll('.yatoon-subtab-panel .form-table tr').forEach(function(row) {
                    var heading = row.querySelector('th');
                    if (heading && advancedPattern.test(heading.textContent || '')) {
                        row.classList.add('yatoon-advanced-setting');
                    }
                });
            }
            function setAdvanced(show) {
                document.querySelectorAll('.yatoon-advanced-setting').forEach(function(row) { row.hidden = !show; });
                var toggle = document.getElementById('yatoon-toggle-advanced');
                if (toggle) {
                    toggle.setAttribute('aria-pressed', show ? 'true' : 'false');
                    toggle.textContent = show ? 'Hide advanced' : 'Show advanced';
                }
                try { localStorage.setItem(ADVANCED_KEY, show ? '1' : '0'); } catch (e) {}
            }
            function activate(slug) {
                document.querySelectorAll('[data-yatoon-subtab-panel]').forEach(function(panel) {
                    panel.style.display = (panel.getAttribute('data-yatoon-subtab-panel') === slug) ? '' : 'none';
                });
                document.querySelectorAll('.yatoon-subtab-btn').forEach(function(btn) {
                    btn.classList.toggle('is-active', btn.getAttribute('data-yatoon-subtab') === slug);
                });
                try { localStorage.setItem(STORAGE_KEY, slug); } catch (e) {}
            }
            document.querySelectorAll('.yatoon-subtab-btn').forEach(function(btn) {
                btn.addEventListener('click', function() {
                    activate(btn.getAttribute('data-yatoon-subtab'));
                    btn.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });
                });
            });
            // Restore the last section the user was on (e.g. after clicking Save Settings).
            var requested = null;
            try { requested = new URLSearchParams(window.location.search).get('section'); } catch (e) {}
            var saved = null;
            try { saved = localStorage.getItem(STORAGE_KEY); } catch (e) {}
            if (requested && document.querySelector('[data-yatoon-subtab-panel="' + requested + '"]')) {
                activate(requested);
            } else if (saved && document.querySelector('[data-yatoon-subtab-panel="' + saved + '"]')) {
                activate(saved);
            }
            markAdvancedSettings();
            var showAdvanced = false;
            try { showAdvanced = localStorage.getItem(ADVANCED_KEY) === '1'; } catch (e) {}
            setAdvanced(showAdvanced);
            if (window.location.hash) {
                setTimeout(function() {
                    var target = document.getElementById(window.location.hash.slice(1));
                    if (target) target.scrollIntoView({ block: 'start' });
                }, 0);
            }
            var advancedToggle = document.getElementById('yatoon-toggle-advanced');
            if (advancedToggle) {
                advancedToggle.addEventListener('click', function() {
                    setAdvanced(advancedToggle.getAttribute('aria-pressed') !== 'true');
                });
            }
        })();
        </script>

        <div class="yatoon-subtab-panel" data-yatoon-subtab-panel="overview">
        <div class="sbs-card" style="border:2px solid #dbeafe;background:#f8fbff;">
            <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:12px;">
                <div>
                    <h2 style="margin:0 0 4px;"><?php esc_html_e( 'Ready to go live?', 'yatoon-booking-system' ); ?></h2>
                    <p style="color:#64748b;font-size:13px;margin:0;"><?php esc_html_e( 'Here\'s what\'s left before your clients see a polished booking experience.', 'yatoon-booking-system' ); ?></p>
                </div>
                <div style="background:#111827;color:#fff;border-radius:999px;padding:7px 14px;font-size:13px;font-weight:700;">
                    <?php echo esc_html( $yatoon_setup_done ); ?> / <?php echo esc_html( count( $yatoon_setup_items ) ); ?> ready
                </div>
            </div>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px;">
                <?php foreach ( $yatoon_setup_items as $item ) : ?>
                    <a href="<?php echo esc_url( $item['url'] ); ?>" style="display:block;text-decoration:none;background:#fff;border:1px solid #e5e7eb;border-radius:8px;padding:12px;">
                        <div style="display:flex;align-items:center;gap:8px;font-weight:700;color:#111827;">
                            <span style="display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;border-radius:999px;background:<?php echo $item['done'] ? '#dcfce7' : '#fef3c7'; ?>;color:<?php echo $item['done'] ? '#166534' : '#92400e'; ?>;font-size:12px;">
                                <?php echo esc_html( $item['done'] ? 'OK' : '!' ); ?>
                            </span>
                            <?php echo esc_html( $item['label'] ); ?>
                        </div>
                        <div style="margin:6px 0 0 30px;color:#64748b;font-size:12px;line-height:1.4;">
                            <?php echo esc_html( $item['detail'] ); ?>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        </div><!-- /subtab overview -->

        <div class="yatoon-subtab-panel" data-yatoon-subtab-panel="platform" style="display:none;">
        <!-- Platform selector -->

        <div class="yatoon-jump-nav" role="navigation" aria-label="<?php echo esc_attr__( 'Jump to section', 'yatoon-booking-system' ); ?>">
            <a href="#yt-sec-platform"><?php esc_html_e( 'Platform', 'yatoon-booking-system' ); ?></a>
            <a href="#yt-sec-experience"><?php esc_html_e( 'Booking Experience', 'yatoon-booking-system' ); ?></a>
            <a href="#yt-sec-pwa">PWA</a>
            <a href="#yt-sec-connection"><?php esc_html_e( 'Connection Settings', 'yatoon-booking-system' ); ?></a>
        </div>

        <div class="sbs-card" id="yt-sec-platform" style="border:2px solid #e5e7eb;">
            <h2 style="margin-bottom:4px;"><?php esc_html_e( 'Booking Platform', 'yatoon-booking-system' ); ?></h2>
            <p style="color:#6b7280;font-size:13px;margin:0 0 20px;">
                <?php esc_html_e( 'Select one platform. Only that platform\'s settings will be active. `Square` uses Square API data and sync behavior. `Local Only` keeps services, bookings, availability, and calendar entirely inside WordPress.', 'yatoon-booking-system' ); ?>
            </p>
            <div id="yatoon-database-concurrency" style="margin:0 0 18px;padding:11px 13px;border-left:4px solid #dba617;background:#fcf9e8;color:#4a3200;scroll-margin-top:90px;">
                <strong><?php esc_html_e( 'Database concurrency:', 'yatoon-booking-system' ); ?></strong> Route all booking writes to one primary database writer. The database guard rejects identical employee/start-time duplicates, while arbitrary overlapping intervals also rely on a MySQL application lock that does not coordinate separate writable database nodes.
            </div>

            <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:8px;">

                <!-- Square -->
                <?php if ( $is_pro ) : ?>
                <label style="cursor:pointer;">
                    <input type="radio" name="yatoon_active_platform" value="square" id="plat-square"
                           <?php checked($active_platform,'square'); ?> style="display:none;">
                    <div id="plat-card-square"
                         style="border:2.5px solid <?php echo $active_platform==='square'?'#ec4899':'#e5e7eb';?>;
                                border-radius:12px;padding:16px;text-align:center;transition:all .2s;
                                background:<?php echo $active_platform==='square'?'#fff5f9':'#fafafa';?>;">
                        <div style="font-size:28px;margin-bottom:6px;"><?php esc_html_e( 'Square', 'yatoon-booking-system' ); ?></div>
                        <div style="font-weight:700;font-size:14px;"><?php esc_html_e( 'Square', 'yatoon-booking-system' ); ?></div>
                        <div style="font-size:11px;color:#6b7280;margin-top:2px;"><?php esc_html_e( 'POS + Booking API', 'yatoon-booking-system' ); ?></div>
                        <?php if($active_platform==='square'): ?>
                        <div class="plat-active-badge" style="margin-top:8px;background:#d1fae5;color:#059669;border-radius:20px;font-size:11px;font-weight:700;padding:2px 8px;display:inline-block;">ACTIVE</div>
                        <?php endif; ?>
                    </div>
                </label>
                <?php else : ?>
                <a href="<?php echo esc_url( YATOON_License::get_upgrade_url() ); ?>" target="_blank" rel="noopener noreferrer" style="cursor:pointer;text-decoration:none;color:inherit;">
                    <div style="border:2.5px solid #e5e7eb;border-radius:12px;padding:16px;text-align:center;background:#fafafa;opacity:.78;">
                        <div style="font-size:28px;margin-bottom:6px;"><?php esc_html_e( 'Square', 'yatoon-booking-system' ); ?></div>
                        <div style="font-weight:700;font-size:14px;"><?php esc_html_e( 'Square', 'yatoon-booking-system' ); ?></div>
                        <div style="font-size:11px;color:#6b7280;margin-top:2px;"><?php esc_html_e( 'Requires Pro license', 'yatoon-booking-system' ); ?></div>
                    </div>
                </a>
                <?php endif; ?>

                <!-- Vagaro -->
                <?php if ( $is_pro ) : ?>
                <label style="cursor:pointer;">
                    <input type="radio" name="yatoon_active_platform" value="vagaro" id="plat-vagaro"
                           <?php checked($active_platform,'vagaro'); ?> style="display:none;">
                    <div id="plat-card-vagaro"
                         style="border:2.5px solid <?php echo $active_platform==='vagaro'?'#ec4899':'#e5e7eb';?>;
                                border-radius:12px;padding:16px;text-align:center;transition:all .2s;
                                background:<?php echo $active_platform==='vagaro'?'#fff5f9':'#fafafa';?>;">
                        <div style="font-size:28px;margin-bottom:6px;background:linear-gradient(135deg,#7c3aed,#ec4899);-webkit-background-clip:text;-webkit-text-fill-color:transparent;font-weight:900;">V</div>
                        <div style="font-weight:700;font-size:14px;"><?php esc_html_e( 'Vagaro (Experimental)', 'yatoon-booking-system' ); ?></div>
                        <div style="font-size:11px;color:#6b7280;margin-top:2px;"><?php esc_html_e( 'Salon &amp; Spa', 'yatoon-booking-system' ); ?></div>
                        <?php if($active_platform==='vagaro'): ?>
                        <div class="plat-active-badge" style="margin-top:8px;background:#d1fae5;color:#059669;border-radius:20px;font-size:11px;font-weight:700;padding:2px 8px;display:inline-block;">ACTIVE</div>
                        <?php endif; ?>
                    </div>
                </label>
                <?php else : ?>
                <a href="<?php echo esc_url( YATOON_License::get_upgrade_url() ); ?>" target="_blank" rel="noopener noreferrer" style="cursor:pointer;text-decoration:none;color:inherit;">
                    <div style="border:2.5px solid #e5e7eb;border-radius:12px;padding:16px;text-align:center;background:#fafafa;opacity:.78;">
                        <div style="font-size:28px;margin-bottom:6px;background:linear-gradient(135deg,#7c3aed,#ec4899);-webkit-background-clip:text;-webkit-text-fill-color:transparent;font-weight:900;">V</div>
                        <div style="font-weight:700;font-size:14px;"><?php esc_html_e( 'Vagaro (Experimental)', 'yatoon-booking-system' ); ?></div>
                        <div style="font-size:11px;color:#6b7280;margin-top:2px;"><?php esc_html_e( 'Requires Pro license', 'yatoon-booking-system' ); ?></div>
                    </div>
                </a>
                <?php endif; ?>

                <!-- Local -->
                <label style="cursor:pointer;">
                    <input type="radio" name="yatoon_active_platform" value="local" id="plat-local"
                           <?php checked($active_platform,'local'); ?> style="display:none;">
                    <div id="plat-card-local"
                         style="border:2.5px solid <?php echo $active_platform==='local'?'#ec4899':'#e5e7eb';?>;
                                border-radius:12px;padding:16px;text-align:center;transition:all .2s;
                                background:<?php echo $active_platform==='local'?'#fff5f9':'#fafafa';?>;">
                        <div style="font-size:28px;margin-bottom:6px;"><?php esc_html_e( 'Local', 'yatoon-booking-system' ); ?></div>
                        <div style="font-weight:700;font-size:14px;"><?php esc_html_e( 'Local Only', 'yatoon-booking-system' ); ?></div>
                        <div style="font-size:11px;color:#6b7280;margin-top:2px;"><?php esc_html_e( 'Manual schedule', 'yatoon-booking-system' ); ?></div>
                        <?php if($active_platform==='local'): ?>
                        <div class="plat-active-badge" style="margin-top:8px;background:#d1fae5;color:#059669;border-radius:20px;font-size:11px;font-weight:700;padding:2px 8px;display:inline-block;">ACTIVE</div>
                        <?php endif; ?>
                    </div>
                </label>
            </div>

            <div style="display:flex;align-items:center;justify-content:space-between;margin-top:16px;padding-top:14px;border-top:1px solid #e5e7eb;">
                <span id="sbs-platform-save-msg" style="font-size:13px;"></span>
                <button type="button" id="sbs-save-platform-btn" class="button button-primary" style="padding:0 20px;height:36px;">
                    <?php esc_html_e( 'Save Platform', 'yatoon-booking-system' ); ?>
                </button>
            </div>
        </div>


        <div class="sbs-card" id="yt-sec-experience" style="border:2px solid #e5e7eb;margin-top:16px;">
            <h2 style="margin-bottom:4px;"><?php esc_html_e( 'Booking Experience', 'yatoon-booking-system' ); ?></h2>
            <p style="color:#6b7280;font-size:13px;margin:0 0 16px;"><?php esc_html_e( 'Choose the storefront style and keep launch/testing controls close to the booking page.', 'yatoon-booking-system' ); ?></p>
            <table class="form-table">
                <tr>
                    <th><label for="yatoon_booking_template"><?php esc_html_e( 'Front-end style', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <select name="yatoon_booking_template" id="yatoon_booking_template" class="regular-text">
                            <option value="beauty" <?php selected(get_option('yatoon_booking_template', 'beauty'), 'beauty'); ?>><?php esc_html_e( 'Beauty - soft salon polish', 'yatoon-booking-system' ); ?></option>
                            <option value="clean" <?php selected(get_option('yatoon_booking_template', 'beauty'), 'clean'); ?>><?php esc_html_e( 'Clean - minimal and fast', 'yatoon-booking-system' ); ?></option>
                            <option value="luxury" <?php selected(get_option('yatoon_booking_template', 'beauty'), 'luxury'); ?>><?php esc_html_e( 'Luxury - premium spa feel', 'yatoon-booking-system' ); ?></option>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Admin menu', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_show_advanced_menu" value="1" <?php checked(get_option('yatoon_show_advanced_menu', '0'), '1'); ?>>
                            <?php esc_html_e( 'Show advanced tools in the left menu', 'yatoon-booking-system' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Off keeps the daily menu focused on Launch Center, Settings, Services, Staff, Bookings, Calendar, Clients, and Reports.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Test booking', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_test_booking_mode" value="1" <?php checked(get_option('yatoon_test_booking_mode', '0'), '1'); ?>>
                            <?php esc_html_e( 'Enable admin-only test booking mode', 'yatoon-booking-system' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Logged-in admins can run a local pending test booking with a visible test ribbon. Public customers are not put into test mode.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Preview', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <?php
                        $preview_page_id = (int) get_option('yatoon_booking_page_id', 0);
                        $preview_url = $preview_page_id ? get_permalink($preview_page_id) : '';
                        if (!$preview_url) {
                            $preview_page = get_page_by_path('booking');
                            $preview_url = $preview_page ? get_permalink($preview_page->ID) : '';
                        }
                        ?>
                        <?php if ($preview_url) : ?>
                            <a class="button" href="<?php echo esc_url($preview_url); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open booking page', 'yatoon-booking-system' ); ?></a>
                        <?php else : ?>
                            <span style="color:#6b7280;"><?php esc_html_e( 'Create a page with', 'yatoon-booking-system' ); ?> <code><?php esc_html_e( '[yatoon_booking]', 'yatoon-booking-system' ); ?></code>, <?php esc_html_e( 'then it will appear here.', 'yatoon-booking-system' ); ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
            </table>
        </div>


        <!-- Shortcode quick reference -->
        <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:14px 18px;margin-top:16px;">
            <div style="font-weight:600;font-size:13px;color:#166534;margin-bottom:10px;"><?php esc_html_e( 'Shortcodes: paste these onto any page', 'yatoon-booking-system' ); ?></div>
            <table style="border-collapse:collapse;width:100%;font-size:13px;">
                <tr>
                    <td style="padding:5px 10px 5px 0;color:#555;white-space:nowrap;"><?php esc_html_e( 'Booking form', 'yatoon-booking-system' ); ?></td>
                    <td><code style="background:#dcfce7;padding:3px 8px;border-radius:4px;font-size:13px;"><?php esc_html_e( '[yatoon_booking]', 'yatoon-booking-system' ); ?></code></td>
                </tr>
                <tr>
                    <td style="padding:5px 10px 5px 0;color:#555;white-space:nowrap;"><?php esc_html_e( 'Photo gallery (all services)', 'yatoon-booking-system' ); ?></td>
                    <td><code style="background:#dcfce7;padding:3px 8px;border-radius:4px;font-size:13px;"><?php esc_html_e( '[yatoon_gallery]', 'yatoon-booking-system' ); ?></code></td>
                </tr>
                <tr>
                    <td style="padding:5px 10px 5px 0;color:#555;white-space:nowrap;"><?php esc_html_e( 'Photo gallery (one service)', 'yatoon-booking-system' ); ?></td>
                    <td><code style="background:#dcfce7;padding:3px 8px;border-radius:4px;font-size:13px;"><?php esc_html_e( '[yatoon_gallery service_id="5"]', 'yatoon-booking-system' ); ?></code></td>
                </tr>
                <tr>
                    <td style="padding:5px 10px 5px 0;color:#555;white-space:nowrap;"><?php esc_html_e( 'Photo gallery (one category)', 'yatoon-booking-system' ); ?></td>
                    <td><code style="background:#dcfce7;padding:3px 8px;border-radius:4px;font-size:13px;"><?php esc_html_e( '[yatoon_gallery category="Custom Design"]', 'yatoon-booking-system' ); ?></code></td>
                </tr>
                <tr>
                    <td style="padding:5px 10px 5px 0;color:#555;white-space:nowrap;"><?php esc_html_e( 'Service catalog (image cards)', 'yatoon-booking-system' ); ?></td>
                    <td><code style="background:#dcfce7;padding:3px 8px;border-radius:4px;font-size:13px;"><?php esc_html_e( '[yatoon_catalog]', 'yatoon-booking-system' ); ?></code></td>
                </tr>
                <tr>
                    <td style="padding:5px 10px 5px 0;color:#555;white-space:nowrap;"><?php esc_html_e( 'Service menu / price list', 'yatoon-booking-system' ); ?></td>
                    <td><code style="background:#dcfce7;padding:3px 8px;border-radius:4px;font-size:13px;"><?php esc_html_e( '[yatoon_service_menu]', 'yatoon-booking-system' ); ?></code></td>
                </tr>
                <tr>
                    <td style="padding:5px 10px 5px 0;color:#555;white-space:nowrap;"><?php esc_html_e( 'Customer reviews (Pro)', 'yatoon-booking-system' ); ?></td>
                    <td><code style="background:#dcfce7;padding:3px 8px;border-radius:4px;font-size:13px;"><?php esc_html_e( '[yatoon_reviews]', 'yatoon-booking-system' ); ?></code></td>
                </tr>
                <tr>
                    <td style="padding:5px 10px 5px 0;color:#555;white-space:nowrap;"><?php esc_html_e( 'Customer portal', 'yatoon-booking-system' ); ?></td>
                    <td><code style="background:#dcfce7;padding:3px 8px;border-radius:4px;font-size:13px;"><?php esc_html_e( '[yatoon_customer_portal]', 'yatoon-booking-system' ); ?></code></td>
                </tr>
                <tr>
                    <td style="padding:5px 10px 5px 0;color:#555;white-space:nowrap;"><?php esc_html_e( 'Manage booking', 'yatoon-booking-system' ); ?></td>
                    <td><code style="background:#dcfce7;padding:3px 8px;border-radius:4px;font-size:13px;"><?php esc_html_e( '[yatoon_manage_booking]', 'yatoon-booking-system' ); ?></code></td>
                </tr>
                <tr>
                    <td style="padding:5px 10px 5px 0;color:#555;white-space:nowrap;"><?php esc_html_e( 'Staff portal (PWA app)', 'yatoon-booking-system' ); ?></td>
                    <td><code style="background:#dcfce7;padding:3px 8px;border-radius:4px;font-size:13px;"><?php esc_html_e( '[yatoon_staff_portal]', 'yatoon-booking-system' ); ?></code></td>
                </tr>
            </table>
            <div style="margin-top:14px;padding:14px 16px;border:1px solid #e5e7eb;border-radius:14px;background:#fff;">
                <div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
                    <div>
                        <strong><?php esc_html_e( 'Staff Portal app page', 'yatoon-booking-system' ); ?></strong>
                        <p class="description" style="margin:3px 0 0;"><?php esc_html_e( 'Create a mobile staff login page with', 'yatoon-booking-system' ); ?> <code><?php esc_html_e( '[yatoon_staff_portal]', 'yatoon-booking-system' ); ?></code>, <?php esc_html_e( 'then set each staff member\'s PIN and permissions.', 'yatoon-booking-system' ); ?></p>
                    </div>
                    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                        <?php if ( $yatoon_setup_staff_portal_page_id ) : ?>
                            <a class="button" href="<?php echo esc_url( get_permalink( $yatoon_setup_staff_portal_page_id ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Staff Portal', 'yatoon-booking-system' ); ?></a>
                        <?php endif; ?>
                        <button type="button" class="button button-primary" id="yatoon-create-staff-portal-page" data-nonce="<?php echo esc_attr( wp_create_nonce( 'yatoon_create_staff_portal_page' ) ); ?>">
                            <?php echo $yatoon_setup_staff_portal_page_id ? 'Check Staff Portal Page' : 'Create Staff Portal Page'; ?>
                        </button>
                    </div>
                </div>
                <div id="yatoon-create-staff-portal-msg" style="margin-top:10px;font-size:13px;color:#64748b;"></div>
            </div>
            <script>
            jQuery(function($){
                $('#yatoon-create-staff-portal-page').on('click', function(){
                    const $btn = $(this);
                    const $msg = $('#yatoon-create-staff-portal-msg');
                    $btn.prop('disabled', true);
                    $msg.css('color', '#64748b').text('Creating Staff Portal page...');
                    $.post(ajaxurl, {
                        action: 'yatoon_create_staff_portal_page',
                        nonce: $btn.data('nonce')
                    }).done(function(resp){
                        if (resp && resp.success && resp.data) {
                            const viewUrl = resp.data.view_url || '#';
                            const editUrl = resp.data.edit_url || '#';
                            $msg.css('color', '#166534').html(
                                resp.data.message + ' <a href="' + viewUrl + '" target="_blank" rel="noopener noreferrer">Open</a>' +
                                ' &middot; <a href="' + editUrl + '" target="_blank" rel="noopener noreferrer">Edit</a>'
                            );
                            $btn.text('Check Staff Portal Page');
                        } else {
                            $msg.css('color', '#b91c1c').text((resp && resp.data && resp.data.message) ? resp.data.message : 'Could not create Staff Portal page.');
                        }
                    }).fail(function(){
                        $msg.css('color', '#b91c1c').text('Network error while creating Staff Portal page.');
                    }).always(function(){
                        $btn.prop('disabled', false);
                    });
                });
            });
            </script>
        </div>

        <div class="sbs-card" id="yt-sec-pwa" style="border:2px solid #e5e7eb;margin-top:16px;">
            <h2 style="margin-bottom:4px;"><?php esc_html_e( 'Yatoon PWA', 'yatoon-booking-system' ); ?> <span style="background:#f3f4f6;color:#6b7280;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;vertical-align:middle;"><?php esc_html_e( 'Off by default', 'yatoon-booking-system' ); ?></span></h2>
            <p style="color:#6b7280;font-size:13px;margin:0 0 14px;">
                <?php esc_html_e( 'Keep this off if you use SuperPWA or another site-wide PWA plugin. Turn it on only if you want Yatoon to provide its own booking/admin manifest and service worker.', 'yatoon-booking-system' ); ?>
            </p>
            <label style="display:flex;align-items:flex-start;gap:10px;">
                <input type="checkbox" name="yatoon_pwa_enabled" value="1" <?php checked(get_option('yatoon_pwa_enabled', '0'), '1'); ?> style="margin-top:2px;">
                <span>
                    <strong><?php esc_html_e( 'Enable Yatoon PWA', 'yatoon-booking-system' ); ?></strong><br>
                    <span style="color:#6b7280;font-size:13px;"><?php esc_html_e( 'When enabled, visit', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'Settings &gt; Permalinks', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'and click', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'Save Changes', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'once.', 'yatoon-booking-system' ); ?></span>
                </span>
            </label>
        </div>

        <div class="sbs-card" id="yt-sec-staff-security" style="border:2px solid #e5e7eb;margin-top:16px;">
            <h2 style="margin-bottom:4px;"><?php esc_html_e( 'Staff Portal Security', 'yatoon-booking-system' ); ?></h2>
            <p style="color:#6b7280;font-size:13px;margin:0 0 14px;">
                Staff sign in with a bcrypt-hashed PIN that is never stored in plain text. Repeated wrong guesses are locked out automatically (5 min after 6 tries, 15 min after 9, 60 min after 12) and tracked by device, network, and a site-wide backstop. Use a 6-digit PIN for stronger protection on shared or busy salon devices.
            </p>
            <label for="yatoon_staff_pin_length" style="font-weight:600;display:block;margin-bottom:6px;"><?php esc_html_e( 'PIN length', 'yatoon-booking-system' ); ?></label>
            <select name="yatoon_staff_pin_length" id="yatoon_staff_pin_length" style="height:36px;border-radius:6px;border:1px solid #d1d5db;padding:0 10px;margin-bottom:12px;">
                <?php $pin_length_current = in_array( (int) get_option('yatoon_staff_pin_length', 6), array(4, 6), true ) ? (int) get_option('yatoon_staff_pin_length', 6) : 6; ?>
                <option value="4" <?php selected($pin_length_current, 4); ?>><?php esc_html_e( '4 digits (compatible)', 'yatoon-booking-system' ); ?></option>
                <option value="6" <?php selected($pin_length_current, 6); ?>><?php esc_html_e( '6 digits (recommended)', 'yatoon-booking-system' ); ?></option>
            </select>
            <p class="description" style="margin:0 0 12px;"><?php esc_html_e( 'Switching to 6 digits requires staff PINs to be reset to 6 digits before those staff can log in.', 'yatoon-booking-system' ); ?></p>
            <label for="yatoon_staff_idle_lock_minutes" style="font-weight:600;display:block;margin-bottom:6px;"><?php esc_html_e( 'Auto-lock after inactivity', 'yatoon-booking-system' ); ?></label>
            <select name="yatoon_staff_idle_lock_minutes" id="yatoon_staff_idle_lock_minutes" style="height:36px;border-radius:6px;border:1px solid #d1d5db;padding:0 10px;">
                <?php
                $idle_current = (int) get_option('yatoon_staff_idle_lock_minutes', 5);
                foreach (array(0 => 'Never (not recommended for shared devices)', 2 => '2 minutes', 5 => '5 minutes (recommended)', 10 => '10 minutes', 30 => '30 minutes') as $val => $label) :
                ?>
                    <option value="<?php echo esc_attr($val); ?>" <?php selected($idle_current, $val); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
        </div>

        <!-- SQUARE settings (only shown when Square is selected) -->
        <div id="yt-sec-connection"></div>
        <div id="platform-config-square" <?php if($active_platform!=='square') { echo 'style="display:none;"';} ?>>
            <div class="sbs-card" style="border-left:4px solid #000;">
                <div style="display:flex;align-items:center;gap:10px;margin-bottom:16px;">
                    <span style="font-size:20px;"></span>
                    <h2 style="margin:0;"><?php esc_html_e( 'Square API Configuration', 'yatoon-booking-system' ); ?></h2>
                </div>
                <?php if ( ! YATOON_License::is_pro() ) : ?>
                <div style="background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:16px 18px;margin-bottom:16px;display:flex;align-items:center;gap:12px;">
                    <span style="font-size:22px;"></span>
                    <div>
                        <strong style="color:#c2410c;"><?php esc_html_e( 'Square API requires an active Pro license.', 'yatoon-booking-system' ); ?></strong><br>
                        <span style="font-size:13px;color:#78350f;"><?php esc_html_e( 'Activate your Pro license to configure Square integration, save credentials, and run sync.', 'yatoon-booking-system' ); ?></span>
                    </div>
                </div>
                <div style="pointer-events:none;opacity:0.4;">
                <?php endif; ?>
                <table class="form-table">
                    <tr>
                        <th><label for="sbs_square_environment"><?php esc_html_e( 'Environment', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <select name="sbs_square_environment" class="regular-text">
                                <option value="production" <?php selected(get_option('yatoon_square_environment'),'production'); ?>><?php esc_html_e( 'Production (Live)', 'yatoon-booking-system' ); ?></option>
                                <option value="sandbox"    <?php selected(get_option('yatoon_square_environment'),'sandbox'); ?>><?php esc_html_e( 'Sandbox (Testing)', 'yatoon-booking-system' ); ?></option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="yatoon_square_access_token"><?php esc_html_e( 'Access Token', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <input type="password" name="yatoon_square_access_token" id="yatoon_square_access_token"
                                   value="" class="regular-text" autocomplete="new-password"
                                   placeholder="<?php echo esc_attr( yatoon_secret_placeholder( 'yatoon_square_access_token', 'EAAAlxxxxxxxx...' ) ); ?>">
                            <p class="description"><?php echo esc_html( yatoon_secret_saved_note( 'yatoon_square_access_token' ) ); ?> <a href="https://developer.squareup.com/apps" target="_blank"><?php esc_html_e( 'Get your access token from Square Developer Dashboard', 'yatoon-booking-system' ); ?> </a></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="yatoon_square_location_id"><?php esc_html_e( 'Location ID', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <input type="text" name="yatoon_square_location_id" id="yatoon_square_location_id"
                                   value="<?php echo esc_attr(get_option('yatoon_square_location_id')); ?>" class="regular-text">
                            <p class="description"><?php esc_html_e( 'Found in Square Dashboard Locations', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                </table>
                <p style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                    <button type="button" id="sbs-save-settings-btn-api" class="button button-primary" style="margin:0;"><?php esc_html_e( 'Save Settings', 'yatoon-booking-system' ); ?></button>
                    <button type="button" id="sbs-save-square-api" class="button button-primary"><?php esc_html_e( 'Save Square API', 'yatoon-booking-system' ); ?></button>
                    <button type="button" id="sbs-test-connection" class="button button-secondary"><?php esc_html_e( 'Test Square Connection', 'yatoon-booking-system' ); ?></button>
                    <span id="sbs-connection-status" style="font-size:13px;vertical-align:middle;"></span>
                </p>
                <p style="font-size:12px;color:#888;margin-top:4px;">
                <div style="background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:12px 14px;margin-top:12px;font-size:13px;color:#0369a1;">
                    With Square active, availability and bookings come from Square as the primary source, and your WordPress bookings/calendar act as the synced management view. Business Hours is also the final closing-time safety limit for customer service changes and the fallback if Square cannot return availability.
                </div>

                                <hr style="margin:20px 0;border:none;border-top:1px solid #e5e7eb;">
                <h3 style="margin:0 0 12px;font-size:15px;"><?php esc_html_e( 'Square No-show Fee', 'yatoon-booking-system' ); ?></h3>
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e( 'Enable no-show fee workflow', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="yatoon_square_no_show_fee_enabled" value="1" <?php checked(get_option('yatoon_square_no_show_fee_enabled', ''), '1'); ?>>
                                <?php esc_html_e( 'Show Square no-show fee actions after an appointment is marked No Show.', 'yatoon-booking-system' ); ?>
                            </label>
                            <p class="description"><?php esc_html_e( 'Only appears in Square sync mode. The plugin does not auto-charge; staff decide whether to charge or waive.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="yatoon_square_no_show_fee_amount"><?php esc_html_e( 'Fee amount', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <input type="number" min="0" step="0.01" name="yatoon_square_no_show_fee_amount" id="yatoon_square_no_show_fee_amount" value="<?php echo esc_attr(get_option('yatoon_square_no_show_fee_amount', '25')); ?>" class="small-text">
                            <p class="description"><?php esc_html_e( 'Shown to staff as the recommended Square no-show charge.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="yatoon_square_no_show_fee_note"><?php esc_html_e( 'Staff note', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <input type="text" name="yatoon_square_no_show_fee_note" id="yatoon_square_no_show_fee_note" value="<?php echo esc_attr(get_option('yatoon_square_no_show_fee_note', 'Open Square and charge the approved no-show or late-cancellation fee, then mark it here.')); ?>" class="regular-text">
                            <p class="description"><?php esc_html_e( 'Displayed in Staff Portal and the admin calendar.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                </table>
<hr style="margin:20px 0;border:none;border-top:1px solid #e5e7eb;">
                <h3 style="margin:0 0 12px;font-size:15px;"><?php esc_html_e( 'Sync Settings', 'yatoon-booking-system' ); ?></h3>
                <table class="form-table">
                    <tr>
                        <th><?php esc_html_e( 'Auto Sync (Services &amp; Staff)', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <label><input type="checkbox" name="yatoon_auto_sync_enabled" value="1" <?php checked(get_option('yatoon_auto_sync_enabled'),'1'); ?>> <?php esc_html_e( 'Enable automatic full sync (services, staff, locations)', 'yatoon-booking-system' ); ?></label>
                            <p class="description" style="margin-top:4px;"><?php esc_html_e( 'Services &amp; staff data rarely changes - manual sync is usually all you need.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                <tr>
                    <th><?php esc_html_e( 'Booking Sync Frequency', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_booking_sync_enabled" value="1"
                                <?php checked(get_option('yatoon_booking_sync_enabled','1'),'1'); ?>>
                            <?php esc_html_e( 'Automatically sync bookings from Square', 'yatoon-booking-system' ); ?>
                        </label>
                        <p class="description" style="margin-top:6px;">
                            <?php esc_html_e( 'Keeps appointment status (confirmed, cancelled, reassigned) up to date in Staff Portal and local DB.', 'yatoon-booking-system' ); ?>
                        </p>
                        <div style="margin-top:10px;">
                            <label style="font-weight:600;display:block;margin-bottom:4px;"><?php esc_html_e( 'Sync every:', 'yatoon-booking-system' ); ?></label>
                            <select name="yatoon_booking_sync_interval" style="height:36px;border-radius:6px;border:1px solid #d1d5db;padding:0 10px;">
                                <?php
                                $current_interval = get_option('yatoon_booking_sync_interval','yatoon_15min');
                                $options = array(
                                    'yatoon_5min'  => '5 minutes',
                                    'yatoon_10min' => '10 minutes',
                                    'yatoon_15min' => '15 minutes (recommended)',
                                    'yatoon_30min' => '30 minutes',
                                    'yatoon_60min' => '1 hour',
                                );
                                foreach ($options as $val => $label) {
                                    printf('<option value="%s"%s>%s</option>', esc_attr($val), selected($current_interval, $val, false), esc_html($label));
                                }
                                ?>
                            </select>
                            <p class="description" style="margin-top:6px;">
                                <?php
                                $next = wp_next_scheduled('yatoon_sync_square_bookings_only');
                                if ($next) {
                                    echo 'Next sync: <strong>' . esc_html(human_time_diff($next, time())) . '</strong> from now.';
                                } else {
                                    echo '<span style="color:#dc2626;">Warning: Sync not scheduled. Save settings to activate.</span>';
                                }
                                ?>
                            </p>
                            <p class="description" style="color:#6b7280;margin-top:4px;">
                                <?php esc_html_e( 'If you hit Square API limits, increase this interval. Square allows up to 35 requests/second - even 5 minutes is well within limits.', 'yatoon-booking-system' ); ?>
                            </p>
                        </div>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Real-time Sync (Webhook)', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <p class="description" style="margin-top:0;">
                            Recommended: this makes reschedules and cancellations made directly in Square show up here within a second or two, instead of waiting for the interval above. It works alongside the periodic sync as a live "push" from Square.
                        </p>
                        <label style="font-weight:600;display:block;margin:10px 0 4px;"><?php esc_html_e( '1. Webhook URL - paste this into Square Developer Dashboard &gt; Webhooks &gt; Add Endpoint', 'yatoon-booking-system' ); ?></label>
                        <input type="text" readonly onclick="this.select();" value="<?php echo esc_attr( class_exists( 'Yatoon_Square_Webhook' ) ? Yatoon_Square_Webhook::get_webhook_url() : trailingslashit( home_url() ) . '?yatoon_square_webhook=1' ); ?>" class="regular-text" style="width:100%;max-width:520px;font-family:monospace;background:#f9fafb;">
                        <p class="description" style="margin-top:4px;"><?php esc_html_e( 'Subscribe that endpoint to the', 'yatoon-booking-system' ); ?> <code><?php esc_html_e( 'booking.created', 'yatoon-booking-system' ); ?></code> and <code><?php esc_html_e( 'booking.updated', 'yatoon-booking-system' ); ?></code> <?php esc_html_e( 'events.', 'yatoon-booking-system' ); ?></p>
                        <label style="font-weight:600;display:block;margin:14px 0 4px;"><?php esc_html_e( '2. Webhook Signature Key - copy it from the same Square page and paste it here', 'yatoon-booking-system' ); ?></label>
                            <input type="password" name="yatoon_square_webhook_signature_key" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( yatoon_secret_placeholder( 'yatoon_square_webhook_signature_key', 'Paste Signature Key from Square' ) ); ?>">
                        <p class="description" style="margin-top:4px;">
                            <?php esc_html_e( 'Required so only real Square requests can update your bookings. Webhook calls without a matching signature are rejected automatically.', 'yatoon-booking-system' ); ?>
                        </p>
                    </td>
                </tr>
                    <tr id="sbs-sync-interval-row" <?php if (!get_option('yatoon_auto_sync_enabled','1')) { echo 'style="opacity:.4;pointer-events:none;"';} ?>>
                        <th><?php esc_html_e( 'Sync Interval', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <select name="yatoon_sync_interval" class="regular-text">
                                <?php foreach (array('daily'=>'Once Daily','weekly'=>'Once a Week','monthly'=>'Once a Month') as $v=>$l) : ?>
                                    <option value="<?php echo esc_attr( $v ); ?>" <?php selected(get_option('yatoon_sync_interval','monthly'),$v); ?>><?php echo esc_html( $l ); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description" style="margin-top:4px;"><?php esc_html_e( 'Only applies when Auto Sync is enabled. Appointment availability is always fetched in real-time this only syncs service names, staff, and settings.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><?php esc_html_e( 'Manual Sync', 'yatoon-booking-system' ); ?></th>
                        <td>
                            <button type="button" id="sbs-sync-now" class="button button-primary" style="display:inline-flex;align-items:center;gap:8px;padding:6px 18px;">
                                <span id="sbs-sync-icon"></span>
                                <span id="sbs-sync-label"><?php esc_html_e( 'Sync Now', 'yatoon-booking-system' ); ?></span>
                            </button>
                            <span id="sbs-sync-status" style="margin-left:12px;font-size:13px;"></span>
                            <p class="description" style="margin-top:6px;">
                                <?php esc_html_e( 'Pulls the latest services, staff, and settings from Square. Last synced:', 'yatoon-booking-system' ); ?>
                                <strong><?php
                                    $last_sync = get_option('yatoon_last_sync');
                                    if ($last_sync) {
                                        $tz = yatoon_timezone();
                                        $ts = is_numeric($last_sync) ? intval($last_sync) : strtotime($last_sync);
                                        $dt = new DateTime('@' . $ts);
                                        $dt->setTimezone($tz);
                                        echo esc_html( $dt->format('M j, Y g:i A') . ' (' . ( wp_timezone_string() ?: 'UTC' ) . ')' );
                                    } else {
                                        echo 'Never';
                                    }
                                ?></strong>
                            </p>
                        </td>
                    </tr>
                </table>
                <?php if ( ! YATOON_License::is_pro() ) : ?>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- VAGARO settings (only shown when Vagaro is selected) -->
        <div id="platform-config-vagaro" <?php if($active_platform!=='vagaro') { echo 'style="display:none;"';} ?>>
            <div class="sbs-card" style="border-left:4px solid #7c3aed;">
                <div style="display:flex;align-items:center;gap:10px;margin-bottom:16px;">
                    <span style="font-size:20px;font-weight:900;background:linear-gradient(135deg,#7c3aed,#ec4899);-webkit-background-clip:text;-webkit-text-fill-color:transparent;">V</span>
                    <h2 style="margin:0;"><?php esc_html_e( 'Vagaro Enterprise API V2 (Live credentials required)', 'yatoon-booking-system' ); ?></h2>
                    <p class="description"><?php esc_html_e( 'The connector follows Vagaro\'s official V2 contract. Test it against your Vagaro business before accepting production bookings.', 'yatoon-booking-system' ); ?></p>
                </div>
                <div style="background:#fffbeb;border:1px solid #fcd34d;border-radius:8px;padding:10px 14px;margin-bottom:16px;font-size:13px;color:#92400e;">
                    <?php esc_html_e( 'Get the Region, Client ID and Client Secret from your Vagaro Developer Settings. The credentials must have read and write access.', 'yatoon-booking-system' ); ?>
                </div>
                <table class="form-table">
                    <tr>
                        <th><label for="yatoon_vagaro_region"><?php esc_html_e( 'Region', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <input type="text" name="yatoon_vagaro_region" id="yatoon_vagaro_region"
                                   value="<?php echo esc_attr(get_option('yatoon_vagaro_region', '')); ?>"
                                   class="regular-text" placeholder="us04">
                            <p class="description"><?php esc_html_e( 'The regional code assigned by Vagaro (for example, us04).', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="yatoon_vagaro_api_key"><?php esc_html_e( 'Client ID', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <input type="password" name="yatoon_vagaro_api_key" id="yatoon_vagaro_api_key"
                                   value="" class="regular-text" autocomplete="new-password"
                                   placeholder="<?php echo esc_attr( yatoon_secret_placeholder( 'yatoon_vagaro_api_key', 'Vagaro Client ID' ) ); ?>">
                            <p class="description"><?php echo esc_html( yatoon_secret_saved_note( 'yatoon_vagaro_api_key' ) ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="yatoon_vagaro_client_secret"><?php esc_html_e( 'Client Secret', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <input type="password" name="yatoon_vagaro_client_secret" id="yatoon_vagaro_client_secret"
                                   value="" class="regular-text" autocomplete="new-password"
                                   placeholder="<?php echo esc_attr( yatoon_secret_placeholder( 'yatoon_vagaro_client_secret', 'Vagaro Client Secret' ) ); ?>">
                            <p class="description"><?php echo esc_html( yatoon_secret_saved_note( 'yatoon_vagaro_client_secret' ) ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="yatoon_vagaro_business_id"><?php esc_html_e( 'Business ID', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <input type="text" name="yatoon_vagaro_business_id" id="yatoon_vagaro_business_id"
                                   value="<?php echo esc_attr(get_option('yatoon_vagaro_business_id')); ?>"
                                   class="regular-text" placeholder="<?php echo esc_attr__( 'Vagaro encrypted Business ID', 'yatoon-booking-system' ); ?>">
                            <p class="description"><?php esc_html_e( 'Use the businessId returned by Vagaro\'s Retrieve Business Locations API, not the public URL alias.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="yatoon_vagaro_timezone"><?php esc_html_e( 'Vagaro Location Timezone', 'yatoon-booking-system' ); ?></label></th>
                        <td>
                            <input type="text" name="yatoon_vagaro_timezone" id="yatoon_vagaro_timezone"
                                   value="<?php echo esc_attr(get_option('yatoon_vagaro_timezone', '')); ?>"
                                   class="regular-text" placeholder="<?php echo esc_attr__( 'America/Los_Angeles', 'yatoon-booking-system' ); ?>">
                            <p class="description"><?php esc_html_e( 'IANA timezone for this Vagaro location. Vagaro appointment creation uses the location\'s local wall-clock time.', 'yatoon-booking-system' ); ?></p>
                        </td>
                    </tr>
                </table>
                <p>
                    <button type="button" id="sbs-test-vagaro-connection" class="button button-secondary"><?php esc_html_e( 'Test Vagaro Connection', 'yatoon-booking-system' ); ?></button>
                    <span id="sbs-vagaro-connection-status" style="margin-left:10px;font-size:13px;vertical-align:middle;"></span>
                </p>
            </div>
        </div>

        <!-- LOCAL settings info (only shown when Local is selected) -->
        <div id="platform-config-local" <?php if($active_platform!=='local') { echo 'style="display:none;"';} ?>>
            <div class="sbs-card" style="border-left:4px solid #10b981;">
                <div style="display:flex;align-items:center;gap:10px;margin-bottom:12px;">
                    <span style="font-size:20px;"></span>
                    <h2 style="margin:0;"><?php esc_html_e( 'Local Mode No External API', 'yatoon-booking-system' ); ?></h2>
                </div>
                <p style="color:#374151;margin:0 0 12px;">
                    <?php esc_html_e( 'Bookings are managed entirely within WordPress. No Square or Vagaro connection is used. In this mode, your services, staff, availability, bookings, waitlist, and admin calendar are all local WordPress data.', 'yatoon-booking-system' ); ?>
                </p>
                <div style="background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;padding:12px 14px;margin:0 0 12px;font-size:13px;color:#065f46;">
                    <?php esc_html_e( 'Local mode means no external sync. If you later switch to Square, only then do Square API settings and sync actions matter.', 'yatoon-booking-system' ); ?>
                </div>
                <div style="display:flex;gap:12px;flex-wrap:wrap;">
                    <a href="<?php echo esc_url( admin_url('admin.php?page=yatoon-booking-system&tab=hours') ); ?>" class="button button-primary">
                        <?php esc_html_e( 'Configure Business Hours', 'yatoon-booking-system' ); ?>                     </a>
                    <a href="<?php echo esc_url( admin_url('admin.php?page=sbs-services') ); ?>" class="button button-secondary">
                        <?php esc_html_e( 'Manage Services', 'yatoon-booking-system' ); ?>                     </a>
                    <a href="<?php echo esc_url( admin_url('admin.php?page=yatoon-booking-system&tab=staff_crud') ); ?>" class="button button-secondary">
                        <?php esc_html_e( 'Manage Staff', 'yatoon-booking-system' ); ?>                     </a>
                </div>
            </div>
        </div>
        </div><!-- /subtab platform -->

        <div class="yatoon-subtab-panel" data-yatoon-subtab-panel="rules" style="display:none;">
        <div class="sbs-card" style="border-left:4px solid #3b82f6;">
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
                <span style="font-size:20px;">&#9742;</span>
                <h2 style="margin:0;"><?php esc_html_e( 'Phone Number Settings', 'yatoon-booking-system' ); ?></h2>
            </div>
            <p style="color:#6b7280;font-size:13px;margin:0 0 16px;">
                <?php esc_html_e( 'Control how customers enter their phone number on the booking form.', 'yatoon-booking-system' ); ?>
            </p>
            <table class="form-table">
                <tr>
                    <th><label for="yatoon_phone_required"><?php esc_html_e( 'Require Phone', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <label><input type="checkbox" name="yatoon_phone_required" id="yatoon_phone_required" value="1" <?php checked(get_option('yatoon_phone_required','1'),'1'); ?>>
                        <?php esc_html_e( 'Phone number is required to complete booking', 'yatoon-booking-system' ); ?></label>
                        <p class="description"><?php esc_html_e( 'Uncheck to make phone optional.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_phone_mode"><?php esc_html_e( 'Phone Mode', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <select name="yatoon_phone_mode" id="yatoon_phone_mode">
                            <option value="us_only" <?php selected(get_option('yatoon_phone_mode','us_only'),'us_only'); ?>><?php esc_html_e( 'US Only (+1, 10-digit validation)', 'yatoon-booking-system' ); ?></option>
                            <option value="intl_picker" <?php selected(get_option('yatoon_phone_mode','us_only'),'intl_picker'); ?>><?php esc_html_e( 'International - customer picks country from dropdown', 'yatoon-booking-system' ); ?></option>
                            <option value="intl_preset" <?php selected(get_option('yatoon_phone_mode','us_only'),'intl_preset'); ?>><?php esc_html_e( 'International - preset country (set below)', 'yatoon-booking-system' ); ?></option>
                        </select>
                        <p class="description">
                            <strong><?php esc_html_e( 'US Only:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'validates 10-digit US numbers.', 'yatoon-booking-system' ); ?><br>
                            <strong><?php esc_html_e( 'Intl Picker:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'shows a country flag + dial-code dropdown - customer selects their country.', 'yatoon-booking-system' ); ?><br>
                            <strong><?php esc_html_e( 'Intl Preset:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'shows a fixed country dial code (no dropdown) - useful when most customers share one country.', 'yatoon-booking-system' ); ?>
                        </p>
                    </td>
                </tr>
                <tr id="yatoon_phone_preset_row" style="<?php echo get_option('yatoon_phone_mode','us_only')==='intl_preset'?'':'display:none;'; ?>">
                    <th><label for="yatoon_phone_preset_country"><?php esc_html_e( 'Preset Country', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <?php
                        $countries = array(
                            'us'=>'United States (+1)','ca'=>'Canada (+1)','gb'=>'United Kingdom (+44)',
                            'au'=>'Australia (+61)','cn'=>'China (+86)','in'=>'India (+91)',
                            'mx'=>'Mexico (+52)','jp'=>'Japan (+81)','kr'=>'South Korea (+82)',
                            'br'=>'Brazil (+55)','de'=>'Germany (+49)','fr'=>'France (+33)',
                            'it'=>'Italy (+39)','es'=>'Spain (+34)','nl'=>'Netherlands (+31)',
                            'sg'=>'Singapore (+65)','hk'=>'Hong Kong (+852)','tw'=>'Taiwan (+886)',
                            'vn'=>'Vietnam (+84)','ph'=>'Philippines (+63)','th'=>'Thailand (+66)',
                        );
                        $preset = get_option('yatoon_phone_preset_country','us');
                        ?>
                        <select name="yatoon_phone_preset_country" id="yatoon_phone_preset_country">
                            <?php foreach($countries as $code=>$label): ?>
                            <option value="<?php echo esc_attr($code); ?>" <?php selected($preset,$code); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php esc_html_e( 'The booking form will pre-fill this country\'s dial code and show the flag.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e('External phone assets', 'yatoon-booking-system'); ?></th>
                    <td>
                        <label><input type="checkbox" name="yatoon_load_external_phone_assets" value="1" <?php checked(get_option('yatoon_load_external_phone_assets','1'),'1'); ?>>
                            <?php esc_html_e('Load international phone picker assets from CDN when international mode is enabled', 'yatoon-booking-system'); ?></label>
                        <p class="description"><?php esc_html_e('Turn this off if your site has strict privacy or CSP rules. US-only mode does not need these assets.', 'yatoon-booking-system'); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e('Country auto-detect', 'yatoon-booking-system'); ?></th>
                    <td>
                        <label><input type="checkbox" name="yatoon_use_ip_geo_phone_detect" value="1" <?php checked(get_option('yatoon_use_ip_geo_phone_detect','0'),'1'); ?>>
                            <?php esc_html_e('Use IP lookup to guess the customer country', 'yatoon-booking-system'); ?></label>
                        <p class="description"><?php esc_html_e('When off, the picker defaults to United States unless you choose a preset country.', 'yatoon-booking-system'); ?></p>
                    </td>
                </tr>
            </table>
            <script>
            jQuery(function($){
                $('#yatoon_phone_mode').on('change',function(){
                    $('#yatoon_phone_preset_row').toggle($(this).val()==='intl_preset');
                });
            });
            </script>
        </div>

        <div class="sbs-card" style="border-left:4px solid #ec4899;">
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
                <span style="font-size:20px;">&#10003;</span>
                <h2 style="margin:0;"><?php esc_html_e( 'Service Card Display', 'yatoon-booking-system' ); ?></h2>
            </div>
            <p style="color:#6b7280;font-size:13px;margin:0 0 16px;">
                <?php esc_html_e( 'Control what extra info shows on each service card on your booking page.', 'yatoon-booking-system' ); ?>
            </p>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Show Ratings', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label><input type="checkbox" name="yatoon_show_ratings_on_cards" value="1" <?php checked(get_option('yatoon_show_ratings_on_cards','1'),'1'); ?>>
                        <?php esc_html_e( 'Display average star rating + review count on each service card', 'yatoon-booking-system' ); ?></label>
                        <p class="description"><?php esc_html_e( 'Pulled from approved customer reviews, grouped by service name. Shows nothing if a service has no reviews yet.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Show "Next Available"', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label><input type="checkbox" name="yatoon_show_next_opening" value="1" <?php checked(get_option('yatoon_show_next_opening','1'),'1'); ?>>
                        <?php esc_html_e( 'Show when the next opening is on each service card (e.g. "Today 3:00 pm")', 'yatoon-booking-system' ); ?></label>
                        <p class="description"><?php esc_html_e( 'Searches forward 14 days. Cached 5 min per service. Local mode only - Square/Vagaro return empty for performance reasons.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Design reference upload', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label><input type="checkbox" name="yatoon_allow_design_upload" value="1" <?php checked(get_option('yatoon_allow_design_upload','1'),'1'); ?>>
                        <?php esc_html_e( 'Enable customer image uploads for services that allow them', 'yatoon-booking-system' ); ?></label>
                        <p class="description"><?php esc_html_e( 'This is the master switch. Then use Services &gt; Edit Service &gt; Booking Rules to choose which services show the upload. Images are saved to the WordPress Media Library.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
            </table>
        </div>

        <div class="sbs-card" style="border-left:4px solid #10b981;">
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
                <span style="font-size:20px;">&#10003;</span>
                <h2 style="margin:0;"><?php esc_html_e( 'Booking Verification', 'yatoon-booking-system' ); ?></h2>
            </div>
            <p style="color:#6b7280;font-size:13px;margin:0 0 16px;">
                <?php esc_html_e( 'Optionally require customers to verify their email or phone before a booking is confirmed. If both are enabled, SMS verification is used.', 'yatoon-booking-system' ); ?>
            </p>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Email OTP', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label><input type="checkbox" name="yatoon_verify_email_otp" value="1" <?php checked(get_option('yatoon_verify_email_otp','0'),'1'); ?>>
                        <?php esc_html_e( 'Send a 6-digit code to customer\'s email - they must enter it before booking confirms', 'yatoon-booking-system' ); ?></label>
                        <p class="description"><?php esc_html_e( 'Works without any third-party service (uses WordPress mail).', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'SMS OTP', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label><input type="checkbox" name="yatoon_verify_sms_otp" value="1" <?php checked(get_option('yatoon_verify_sms_otp','0'),'1'); ?>>
                        <?php esc_html_e( 'Send a 6-digit code via SMS - customer must enter it before booking confirms', 'yatoon-booking-system' ); ?></label>
                        <p class="description"><?php esc_html_e( 'Requires Twilio to be configured in the', 'yatoon-booking-system' ); ?> <strong>SMS</strong> <?php esc_html_e( 'tab.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'OTP Expiry', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <select name="yatoon_otp_expiry_minutes">
                            <?php $exp = intval(get_option('yatoon_otp_expiry_minutes',10)); ?>
                            <option value="5" <?php selected($exp,5); ?>><?php esc_html_e( '5 minutes', 'yatoon-booking-system' ); ?></option>
                            <option value="10" <?php selected($exp,10); ?>><?php esc_html_e( '10 minutes', 'yatoon-booking-system' ); ?></option>
                            <option value="15" <?php selected($exp,15); ?>><?php esc_html_e( '15 minutes', 'yatoon-booking-system' ); ?></option>
                            <option value="30" <?php selected($exp,30); ?>><?php esc_html_e( '30 minutes', 'yatoon-booking-system' ); ?></option>
                        </select>
                    </td>
                </tr>
            </table>
        </div>

        <div class="sbs-card" style="border-left:4px solid #f59e0b;">
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
                <span style="font-size:20px;"></span>
                <h2 style="margin:0;"><?php esc_html_e( 'Cancellation / No-Show Policy', 'yatoon-booking-system' ); ?></h2>
            </div>
            <p style="color:#6b7280;font-size:13px;margin:0 0 16px;">
                <?php esc_html_e( 'This is for displaying your policy and optionally requiring customer acknowledgement. It does not charge cancellation or no-show fees.', 'yatoon-booking-system' ); ?>
            </p>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Show Policy', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_policy_enabled" value="1" <?php checked(get_option('yatoon_policy_enabled', '0'), '1'); ?>>
                            <?php esc_html_e( 'Show cancellation / no-show policy on the booking form', 'yatoon-booking-system' ); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Require Acknowledgement', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_policy_require_ack" value="1" <?php checked(get_option('yatoon_policy_require_ack', '1'), '1'); ?>>
                            <?php esc_html_e( 'Customer must check a box before booking', 'yatoon-booking-system' ); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_policy_title"><?php esc_html_e( 'Title', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_policy_title" name="yatoon_policy_title"
                               value="<?php echo esc_attr(get_option('yatoon_policy_title', 'Cancellation & No-Show Policy')); ?>"
                               class="regular-text">
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_policy_text"><?php esc_html_e( 'Policy Text', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <textarea id="yatoon_policy_text" name="yatoon_policy_text" rows="5" class="large-text"><?php echo esc_textarea(get_option('yatoon_policy_text', 'Please let us know as soon as possible if you need to cancel or reschedule. This helps us offer the time to another customer. At this time, we do not charge cancellation or no-show fees.')); ?></textarea>
                        <p class="description"><?php esc_html_e( 'Use this to explain your cancellation window, rescheduling preference, or no-show expectations. No fee is charged by this setting.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_policy_ack_label"><?php esc_html_e( 'Acknowledgement Label', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_policy_ack_label" name="yatoon_policy_ack_label"
                               value="<?php echo esc_attr(get_option('yatoon_policy_ack_label', 'I have read and understand the cancellation and no-show policy.')); ?>"
                               class="large-text">
                    </td>
                </tr>
            </table>
        </div>

        <div class="sbs-card" style="border-left:4px solid #10b981;">
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
                <span style="font-size:20px;"></span>
                <h2 style="margin:0;"><?php esc_html_e( 'Waitlist Automation', 'yatoon-booking-system' ); ?></h2>
            </div>
            <p style="color:#6b7280;font-size:13px;margin:0 0 16px;">
                <?php esc_html_e( 'Automatically checks active waitlist requests and emails customers when a matching opening appears. It does not reserve or create appointments automatically.', 'yatoon-booking-system' ); ?>
            </p>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Auto Notify', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_waitlist_auto_notify" value="1" <?php checked(get_option('yatoon_waitlist_auto_notify', '1'), '1'); ?>>
                            <?php esc_html_e( 'Email customers when a matching opening is found', 'yatoon-booking-system' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Runs through WordPress cron about every 15 minutes. Customers are notified once per waitlist request.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
            </table>
        </div>

        <div class="sbs-card" style="border-left:4px solid #6366f1;">
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:10px;">
                <span style="font-size:20px;"></span>
                <h2 style="margin:0;"><?php esc_html_e( 'Consent / Waiver', 'yatoon-booking-system' ); ?></h2>
            </div>
            <p style="color:#6b7280;font-size:13px;margin:0 0 16px;">
                <?php esc_html_e( 'Optional. Keep this off for nail salons that do not need waivers. Turn it on for skincare, waxing, lash, chemical, or other services where customers should acknowledge terms before booking.', 'yatoon-booking-system' ); ?>
            </p>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Require Consent', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_consent_enabled" value="1" <?php checked(get_option('yatoon_consent_enabled', '0'), '1'); ?>>
                            <?php esc_html_e( 'Show consent text and require a typed signature before booking', 'yatoon-booking-system' ); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_consent_title"><?php esc_html_e( 'Title', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_consent_title" name="yatoon_consent_title"
                               value="<?php echo esc_attr(get_option('yatoon_consent_title', 'Consent & Release')); ?>"
                               class="regular-text">
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_consent_text"><?php esc_html_e( 'Consent Text', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <textarea id="yatoon_consent_text" name="yatoon_consent_text" rows="6" class="large-text"><?php echo esc_textarea(get_option('yatoon_consent_text', 'I understand the nature of the selected service(s), have disclosed any relevant allergies, sensitivities, medical conditions, or concerns, and agree to receive the service(s).')); ?></textarea>
                        <p class="description"><?php esc_html_e( 'This text is saved as a snapshot with each booking when consent is enabled.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_consent_signature_label"><?php esc_html_e( 'Signature Label', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_consent_signature_label" name="yatoon_consent_signature_label"
                               value="<?php echo esc_attr(get_option('yatoon_consent_signature_label', 'Type your full name as your signature')); ?>"
                               class="regular-text">
                    </td>
                </tr>
            </table>
        </div>

        <!-- Platform switcher JS -->
        <script>
        jQuery(function($) {
            const platforms = ['square','vagaro','local'];

            function switchPlatform(p) {
                // Update radio
                $('#plat-' + p).prop('checked', true);
                // Update card visuals
                platforms.forEach(function(pl) {
                    const active = pl === p;
                    $('#plat-card-' + pl).css({
                        'border-color': active ? '#ec4899' : '#e5e7eb',
                        'background':   active ? '#fff5f9' : '#fafafa'
                    });
                    // Show/hide active badge
                    $('#plat-card-' + pl).find('.plat-active-badge').remove();
                    if (active) {
                        $('#plat-card-' + pl).append('<div class="plat-active-badge" style="margin-top:8px;background:#d1fae5;color:#059669;border-radius:20px;font-size:11px;font-weight:700;padding:2px 8px;display:inline-block;">ACTIVE</div>');
                    }
                    // Show/hide config section
                    $('#platform-config-' + pl).toggle(active);
                });
            }

            // Card click
            platforms.forEach(function(p) {
                $('#plat-card-' + p).on('click', function() { switchPlatform(p); });
            });

            // On load: ensure correct state
            const current = $('input[name="yatoon_active_platform"]:checked').val() || 'local';
            switchPlatform(current);

            // Vagaro test
            $('#sbs-test-vagaro-connection').on('click', function() {
                const $btn = $(this).prop('disabled', true).text('Testing...');
                const $st  = $('#sbs-vagaro-connection-status').html('<span style="color:#6b7280;">Connecting...</span>');
                $.post(ajaxUrl, {action:'yatoon_test_vagaro_connection', nonce:nonce}, function(r) {
                    $st.html(r.success
                        ? '<span style="color:#10b981;font-weight:600;">' + (r.data.message||'Connected!') + '</span>'
                        : '<span style="color:#ef4444;">' + ((r.data&&r.data.message)||'Connection failed') + '</span>');
                }).fail(function() {
                    $st.html('<span style="color:#ef4444;">Request failed</span>');
                }).always(function() {
                    $btn.prop('disabled', false).text('Test Vagaro Connection');
                });
            });
        });
        </script>


        </div><!-- /subtab rules -->

        <div class="yatoon-subtab-panel" data-yatoon-subtab-panel="portal" style="display:none;">
        <div class="sbs-card">
            <h2><?php esc_html_e( 'Customer Portal', 'yatoon-booking-system' ); ?></h2>
            <div style="border:1px solid #bbf7d0;background:#f0fdf4;border-radius:8px;padding:12px 14px;margin:10px 0 18px;color:#14532d;">
                <strong><?php esc_html_e( 'Recommended setup:', 'yatoon-booking-system' ); ?></strong>
                <?php esc_html_e( 'create a public page named', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'My Appointments', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'with shortcode', 'yatoon-booking-system' ); ?>
                <code><?php esc_html_e( '[yatoon_customer_portal]', 'yatoon-booking-system' ); ?></code>, <?php esc_html_e( 'then paste that page URL below.
                Customers can sign in with their phone number, view upcoming appointments, and cancel or reschedule when allowed.', 'yatoon-booking-system' ); ?>
            </div>
            <div style="border:1px solid #bfdbfe;background:#eff6ff;border-radius:8px;padding:12px 14px;margin:10px 0 18px;color:#1e3a8a;">
                <strong><?php esc_html_e( 'Google sign-in:', 'yatoon-booking-system' ); ?></strong>
                <?php esc_html_e( 'Configure it under', 'yatoon-booking-system' ); ?>
                <a href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-identity' ) ); ?>"><?php esc_html_e( 'Booking System → Identity & Sign-in', 'yatoon-booking-system' ); ?></a>.
                <?php esc_html_e( 'It stays hidden until enabled with a valid OAuth Client ID and Client Secret.', 'yatoon-booking-system' ); ?>
            </div>

            <h3 style="color:#9d174d;margin-top:0;"><?php esc_html_e( 'Theme Colors', 'yatoon-booking-system' ); ?></h3>
            <table class="form-table">
                <tr>
                    <th><label for="yatoon_portal_primary_color"><?php esc_html_e( 'Primary Color', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="color" id="yatoon_portal_primary_color" name="yatoon_portal_primary_color"
                               value="<?php echo esc_attr(get_option('yatoon_portal_primary_color','#ec4899')); ?>">
                        <p class="description"><?php esc_html_e( 'Buttons, badges, accents (default: pink #ec4899)', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_banner_bg"><?php esc_html_e( 'Banner Background', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="color" id="yatoon_portal_banner_bg" name="yatoon_portal_banner_bg"
                               value="<?php echo esc_attr(get_option('yatoon_portal_banner_bg','#fdf2f8')); ?>">
                        <p class="description"><?php esc_html_e( '"Already booked?" banner background (default: light pink)', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_banner_text"><?php esc_html_e( 'Banner Text Color', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="color" id="yatoon_portal_banner_text" name="yatoon_portal_banner_text"
                               value="<?php echo esc_attr(get_option('yatoon_portal_banner_text','#9d174d')); ?>">
                        <p class="description"><?php esc_html_e( 'Text color in the banner (default: dark pink)', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_signin_bg"><?php esc_html_e( 'Sign-in Shortcut Background', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="color" id="yatoon_portal_signin_bg" name="yatoon_portal_signin_bg" value="<?php echo esc_attr( get_option( 'yatoon_portal_signin_bg', '#f8fafc' ) ); ?>"><p class="description"><?php esc_html_e( 'Background of the booking-page appointment sign-in shortcut.', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_signin_text"><?php esc_html_e( 'Sign-in Shortcut Text', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="color" id="yatoon_portal_signin_text" name="yatoon_portal_signin_text" value="<?php echo esc_attr( get_option( 'yatoon_portal_signin_text', '#1f2937' ) ); ?>"></td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_signin_panel_bg"><?php esc_html_e( 'Sign-in Menu Background', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="color" id="yatoon_portal_signin_panel_bg" name="yatoon_portal_signin_panel_bg" value="<?php echo esc_attr( get_option( 'yatoon_portal_signin_panel_bg', '#ffffff' ) ); ?>"></td>
                </tr>
            </table>

            <h3 style="color:#9d174d;"><?php esc_html_e( 'Login Page Text', 'yatoon-booking-system' ); ?></h3>
            <table class="form-table">
                <tr><th><?php esc_html_e( 'Passwordless Login', 'yatoon-booking-system' ); ?></th><td>
                    <label><input type="checkbox" name="yatoon_portal_email_login_enabled" value="1" <?php checked( get_option( 'yatoon_portal_email_login_enabled', '1' ), '1' ); ?>> <?php esc_html_e( 'Allow sign-in codes by appointment email', 'yatoon-booking-system' ); ?></label><br>
                    <label><input type="checkbox" name="yatoon_portal_sms_login_enabled" value="1" <?php checked( get_option( 'yatoon_portal_sms_login_enabled', '1' ), '1' ); ?>> <?php esc_html_e( 'Allow sign-in and secure Square linking by SMS', 'yatoon-booking-system' ); ?></label>
                    <p class="description"><?php esc_html_e( 'SMS appears only when Twilio is enabled and fully configured. Google sign-in remains controlled under Identity & Sign-in.', 'yatoon-booking-system' ); ?></p>
                </td></tr>
                <tr><th><?php esc_html_e( 'Change Service', 'yatoon-booking-system' ); ?></th><td>
                    <label><input type="checkbox" name="yatoon_portal_change_service_enabled" value="1" <?php checked( get_option( 'yatoon_portal_change_service_enabled', '1' ), '1' ); ?>> <?php esc_html_e( 'Allow customers to change service for eligible unpaid, single-service appointments', 'yatoon-booking-system' ); ?></label>
                    <p class="description"><?php esc_html_e( 'The customer must choose a newly available time. Paid, deposit, and multi-service appointments remain staff-managed.', 'yatoon-booking-system' ); ?></p>
                </td></tr>
                <tr>
                    <th><label for="yatoon_portal_login_title"><?php esc_html_e( 'Login Page Title', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_portal_login_title" name="yatoon_portal_login_title"
                               value="<?php echo esc_attr(get_option('yatoon_portal_login_title','My Appointments')); ?>"
                               class="regular-text" placeholder="<?php echo esc_attr__( 'My Appointments', 'yatoon-booking-system' ); ?>">
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_login_brand"><?php esc_html_e( 'Brand Subtitle', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_portal_login_brand" name="yatoon_portal_login_brand"
                               value="<?php echo esc_attr(get_option('yatoon_portal_login_brand','')); ?>"
                               class="regular-text" placeholder="<?php echo esc_attr__( 'e.g. Sign in with Square Appointments', 'yatoon-booking-system' ); ?>">
                        <p class="description"><?php esc_html_e( 'Shown below the title in smaller text', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_login_subtitle"><?php esc_html_e( 'Instructions Text', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_portal_login_subtitle" name="yatoon_portal_login_subtitle"
                               value="<?php echo esc_attr(get_option('yatoon_portal_login_subtitle','Choose a secure sign-in method to view, reschedule, or manage your appointments.')); ?>"
                               class="large-text" placeholder="<?php echo esc_attr__( 'Choose a secure sign-in method...', 'yatoon-booking-system' ); ?>">
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_btn_label"><?php esc_html_e( 'Sign In Button Text', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_portal_btn_label" name="yatoon_portal_btn_label"
                               value="<?php echo esc_attr(get_option('yatoon_portal_btn_label','Request Sign In Code')); ?>"
                               class="regular-text" placeholder="<?php echo esc_attr__( 'Request Sign In Code', 'yatoon-booking-system' ); ?>">
                    </td>
                </tr>
            </table>

            <h3 style="color:#9d174d;"><?php esc_html_e( 'Links & Navigation', 'yatoon-booking-system' ); ?></h3>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Show on Booking Form', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_show_portal_banner" value="1"
                                   <?php checked(get_option('yatoon_show_portal_banner', '1'), '1'); ?>>
                            <?php esc_html_e( 'Show the "Already booked?" appointment shortcut', 'yatoon-booking-system' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Turn this off for a cleaner, conversion-focused booking page.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_banner_prompt"><?php esc_html_e( 'Banner Prompt', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_portal_banner_prompt" name="yatoon_portal_banner_prompt"
                               value="<?php echo esc_attr( class_exists( 'YATOON_Apple_Identity' ) ? YATOON_Apple_Identity::customer_banner_prompt() : get_option( 'yatoon_portal_banner_prompt', __( 'Your appointments', 'yatoon-booking-system' ) ) ); ?>"
                               class="regular-text" placeholder="<?php echo esc_attr__( 'Your appointments', 'yatoon-booking-system' ); ?>">
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_signin_label"><?php esc_html_e( 'Sign-in Shortcut Label', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" id="yatoon_portal_signin_label" name="yatoon_portal_signin_label" value="<?php echo esc_attr( class_exists( 'YATOON_Apple_Identity' ) ? YATOON_Apple_Identity::customer_signin_label() : __( 'Sign in or create account', 'yatoon-booking-system' ) ); ?>" class="regular-text"><p class="description"><?php esc_html_e( 'Text on the booking-page drop-down button before the customer signs in.', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_email_signin_label"><?php esc_html_e( 'Email Sign-in Option Text', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" id="yatoon_portal_email_signin_label" name="yatoon_portal_email_signin_label" value="<?php echo esc_attr( class_exists( 'YATOON_Apple_Identity' ) ? YATOON_Apple_Identity::email_signin_label() : __( 'Continue with email', 'yatoon-booking-system' ) ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Continue with email', 'yatoon-booking-system' ); ?>"><p class="description"><?php esc_html_e( 'Wording for the email sign-in-code option inside the drop-down. Google/Apple/Facebook keep their required names and are not editable.', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_sms_signin_label"><?php esc_html_e( 'Text Message Sign-in Option Text', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" id="yatoon_portal_sms_signin_label" name="yatoon_portal_sms_signin_label" value="<?php echo esc_attr( class_exists( 'YATOON_Apple_Identity' ) ? YATOON_Apple_Identity::sms_signin_label() : __( 'Continue with text message', 'yatoon-booking-system' ) ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'Continue with text message', 'yatoon-booking-system' ); ?>"><p class="description"><?php esc_html_e( 'Wording for the text-message sign-in-code option. Only shown when text-message sign-in is enabled.', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_url"><?php esc_html_e( 'Portal Page URL', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="url" id="yatoon_portal_url" name="yatoon_portal_url"
                               value="<?php echo esc_attr(get_option('yatoon_portal_url','')); ?>"
                               class="regular-text" placeholder="https://yoursite.com/account">
                        <p class="description"><?php esc_html_e( 'URL of your My Appointments page. The plugin creates or detects this page automatically; use “Show on Booking Form” above to hide the shortcut.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_portal_label"><?php esc_html_e( 'Portal Button Label', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_portal_label" name="yatoon_portal_label"
                               value="<?php echo esc_attr(get_option('yatoon_portal_label','My Appointments')); ?>"
                               class="regular-text" placeholder="<?php echo esc_attr__( 'My Appointments', 'yatoon-booking-system' ); ?>">
                        <p class="description"><?php esc_html_e( 'Text shown on the button. Default: "My Appointments"', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Open in New Tab', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_portal_new_tab" value="1"
                                   <?php checked(get_option('yatoon_portal_new_tab'), '1'); ?>>
                            <?php esc_html_e( 'Open the portal page in a new browser tab', 'yatoon-booking-system' ); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_book_new_url"><?php esc_html_e( '"Book New Appointment" URL', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="url" id="yatoon_book_new_url" name="yatoon_book_new_url"
                               value="<?php echo esc_attr(get_option('yatoon_book_new_url','')); ?>"
                               class="regular-text" placeholder="https://yoursite.com/booking">
                        <p class="description"><?php esc_html_e( 'Link for the Book New Appointment button inside the portal. Leave blank to hide.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
            </table>

            <h3 style="color:#9d174d;"><?php esc_html_e( 'Booking Page Experience', 'yatoon-booking-system' ); ?></h3>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Venue Intro Card', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_show_venue_hero" value="1"
                                   <?php checked(get_option('yatoon_show_venue_hero', '1'), '1'); ?>>
                            <?php esc_html_e( 'Show the "Book online" venue intro card', 'yatoon-booking-system' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Turn this off when your website header already explains the salon clearly.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_venue_kicker"><?php esc_html_e( 'Intro Label', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_venue_kicker" name="yatoon_venue_kicker"
                               value="<?php echo esc_attr(get_option('yatoon_venue_kicker','Book online')); ?>"
                               class="regular-text" placeholder="<?php echo esc_attr__( 'Book online', 'yatoon-booking-system' ); ?>">
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_public_rating_label"><?php esc_html_e( 'Trust Badge Text', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_public_rating_label" name="yatoon_public_rating_label"
                               value="<?php echo esc_attr(get_option('yatoon_public_rating_label','Trusted local salon')); ?>"
                               class="regular-text" placeholder="<?php echo esc_attr__( 'Trusted local salon', 'yatoon-booking-system' ); ?>">
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_venue_pay_later_label"><?php esc_html_e( 'No-Deposit Badge', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_venue_pay_later_label" name="yatoon_venue_pay_later_label"
                               value="<?php echo esc_attr(get_option('yatoon_venue_pay_later_label','Book now, pay later')); ?>"
                               class="regular-text" placeholder="<?php echo esc_attr__( 'Book now, pay later', 'yatoon-booking-system' ); ?>">
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_venue_deposit_label"><?php esc_html_e( 'Deposit Badge', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_venue_deposit_label" name="yatoon_venue_deposit_label"
                               value="<?php echo esc_attr(get_option('yatoon_venue_deposit_label','Secure deposit available')); ?>"
                               class="regular-text" placeholder="<?php echo esc_attr__( 'Secure deposit available', 'yatoon-booking-system' ); ?>">
                    </td>
                </tr>
            </table>

            <h3 style="color:#9d174d;"><?php esc_html_e( 'Booking Recovery & Completion', 'yatoon-booking-system' ); ?></h3>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Show Time Source Note', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_show_availability_source_note" value="1" <?php checked(get_option('yatoon_show_availability_source_note', '1'), '1'); ?>> <?php esc_html_e( 'Show Square/Vagaro/local availability note above time slots', 'yatoon-booking-system' ); ?></label></td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Enable Waitlist Recovery', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_waitlist_enabled" value="1" <?php checked(get_option('yatoon_waitlist_enabled', '1'), '1'); ?>> <?php esc_html_e( 'Show Join Waitlist when no time is available', 'yatoon-booking-system' ); ?></label></td>
                </tr>
                <tr>
                    <th><label for="yatoon_availability_help_text"><?php esc_html_e( 'Availability Help Text', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" id="yatoon_availability_help_text" name="yatoon_availability_help_text" value="<?php echo esc_attr(get_option('yatoon_availability_help_text','Try another date, choose another staff member, or text us and we can help.')); ?>" class="large-text"></td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Show Success Next Steps', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_show_success_next" value="1" <?php checked(get_option('yatoon_show_success_next', '1'), '1'); ?>> <?php esc_html_e( 'Show the short What happens next card after booking', 'yatoon-booking-system' ); ?></label></td>
                </tr>
                <tr>
                    <th><label for="yatoon_success_next_title"><?php esc_html_e( 'Success Card Title', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" id="yatoon_success_next_title" name="yatoon_success_next_title" value="<?php echo esc_attr(get_option('yatoon_success_next_title','What happens next')); ?>" class="regular-text"></td>
                </tr>
                <tr>
                    <th><label for="yatoon_success_pay_later_text"><?php esc_html_e( 'Pay Later Text', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" id="yatoon_success_pay_later_text" name="yatoon_success_pay_later_text" value="<?php echo esc_attr(get_option('yatoon_success_pay_later_text','Please pay at the salon after your service is completed.')); ?>" class="large-text"></td>
                </tr>
                <tr>
                    <th><label for="yatoon_success_deposit_text"><?php esc_html_e( 'Deposit Text', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" id="yatoon_success_deposit_text" name="yatoon_success_deposit_text" value="<?php echo esc_attr(get_option('yatoon_success_deposit_text','Your deposit is recorded and applied to your visit.')); ?>" class="large-text"></td>
                </tr>
                <tr>
                    <th><label for="yatoon_success_followup_text"><?php esc_html_e( 'Follow-up Text', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" id="yatoon_success_followup_text" name="yatoon_success_followup_text" value="<?php echo esc_attr(get_option('yatoon_success_followup_text','You can add this visit to your calendar, manage the booking, or book again below.')); ?>" class="large-text"></td>
                </tr>
                <tr>
                    <th><label for="yatoon_success_action_note"><?php esc_html_e( 'Success Actions Note', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" id="yatoon_success_action_note" name="yatoon_success_action_note" value="<?php echo esc_attr(get_option('yatoon_success_action_note','Your booking is confirmed. You can add it to your calendar, manage changes, or book another visit.')); ?>" class="large-text"></td>
                </tr>
                <tr>
                    <th><label for="yatoon_rebooking_nudge_text"><?php esc_html_e( 'Rebooking Nudge Text', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_rebooking_nudge_text" name="yatoon_rebooking_nudge_text"
                               value="<?php echo esc_attr(get_option('yatoon_rebooking_nudge_text', 'Most clients rebook every 2-3 weeks. Want us to remind you?')); ?>"
                               class="large-text">
                        <p class="description"><?php esc_html_e( 'Shown in the green bar 1.2 sec after booking confirmed. Leave blank to hide it entirely.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_rebooking_nudge_btn"><?php esc_html_e( 'Rebooking Nudge Button', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_rebooking_nudge_btn" name="yatoon_rebooking_nudge_btn"
                               value="<?php echo esc_attr(get_option('yatoon_rebooking_nudge_btn', 'Book next visit')); ?>"
                               class="regular-text">
                        <p class="description"><?php esc_html_e( 'Button text that reopens the booking form.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
            </table>

            <h2><?php esc_html_e( 'WhatsApp', 'yatoon-booking-system' ); ?></h2>
            <table class="form-table">
                <tr>
                    <th><label for="yatoon_whatsapp_enabled"><?php esc_html_e( 'Enable WhatsApp Button', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <label><input type="checkbox" id="yatoon_whatsapp_enabled" name="yatoon_whatsapp_enabled" value="1" <?php checked(get_option('yatoon_whatsapp_enabled','0'),'1'); ?>> <?php esc_html_e( 'Show a WhatsApp button on the booking confirmation page', 'yatoon-booking-system' ); ?></label>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_whatsapp_number"><?php esc_html_e( 'WhatsApp Number', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_whatsapp_number" name="yatoon_whatsapp_number" value="<?php echo esc_attr(get_option('yatoon_whatsapp_number', get_option('yatoon_business_phone',''))); ?>" class="regular-text" placeholder="+13175551234">
                        <p class="description"><?php esc_html_e( 'Include country code, e.g. +1 for USA. No spaces or dashes needed.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_whatsapp_label"><?php esc_html_e( 'Button Text', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" id="yatoon_whatsapp_label" name="yatoon_whatsapp_label" value="<?php echo esc_attr(get_option('yatoon_whatsapp_label','Message us on WhatsApp')); ?>" class="large-text"></td>
                </tr>
                <tr>
                    <th><label for="yatoon_whatsapp_prefill"><?php esc_html_e( 'Pre-filled Message', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_whatsapp_prefill" name="yatoon_whatsapp_prefill" value="<?php echo esc_attr(get_option('yatoon_whatsapp_prefill','Hi! I just booked an appointment.')); ?>" class="large-text">
                        <p class="description"><?php esc_html_e( 'Message auto-filled when customer opens WhatsApp.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
            </table>

            <h2 id="yatoon-ai-settings"><?php esc_html_e( 'AI Assistant', 'yatoon-booking-system' ); ?></h2>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'AI Status', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <p><?php echo esc_html(class_exists('YATOON_AI') ? YATOON_AI::status_message() : __('AI requires WordPress 7.0 or newer.', 'yatoon-booking-system')); ?></p>
                        <p class="description"><?php esc_html_e( 'WordPress 7.0 uses Settings &gt; Connectors for the AI provider/API key. WordPress 6.9 and older keep all booking features working, but AI stays hidden.', 'yatoon-booking-system' ); ?></p>
                        <?php if ( ! class_exists( 'YATOON_Feature_Modules' ) || YATOON_Feature_Modules::enabled( 'ai' ) ) : ?>
                            <p><a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-ai-assistant' ) ); ?>"><?php esc_html_e( 'Open AI Assistant Settings', 'yatoon-booking-system' ); ?></a></p>
                        <?php else : ?>
                            <p><a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-feature-modules' ) ); ?>"><?php esc_html_e( 'Enable AI in Feature Modules', 'yatoon-booking-system' ); ?></a></p>
                            <p class="description"><?php esc_html_e( 'AI is hidden by the current lean runtime profile. Enable the AI assistant module first; your other booking features are unaffected.', 'yatoon-booking-system' ); ?></p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_ai_service_helper_enabled"><?php esc_html_e( 'Service Helper', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <label><input type="checkbox" id="yatoon_ai_service_helper_enabled" name="yatoon_ai_service_helper_enabled" value="1" <?php checked(get_option('yatoon_ai_service_helper_enabled', '1'), '1'); ?>> <?php esc_html_e( 'Let customers ask AI which service fits their needs', 'yatoon-booking-system' ); ?></label>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_ai_reply_drafts_enabled"><?php esc_html_e( 'Reply Drafts', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <label><input type="checkbox" id="yatoon_ai_reply_drafts_enabled" name="yatoon_ai_reply_drafts_enabled" value="1" <?php checked(get_option('yatoon_ai_reply_drafts_enabled', '1'), '1'); ?>> <?php esc_html_e( 'Generate staff-reviewed AI reply drafts for Text Us messages', 'yatoon-booking-system' ); ?></label>
                    </td>
                </tr>
            </table>

            <h2><?php esc_html_e( 'Checkout Options', 'yatoon-booking-system' ); ?></h2>
            <table class="form-table">
                <tr>
                    <th><label for="yatoon_multi_location_enabled"><?php esc_html_e( 'Multi-Location Mode', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <label><input type="checkbox" id="yatoon_multi_location_enabled" name="yatoon_multi_location_enabled" value="1" <?php checked(get_option('yatoon_multi_location_enabled','0'),'1'); ?>> <?php esc_html_e( 'Enable multi-location support', 'yatoon-booking-system' ); ?></label>
                        <p class="description"><?php esc_html_e( 'Shows the', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'Locations', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'menu and enables', 'yatoon-booking-system' ); ?> <code><?php esc_html_e( '[yatoon_booking location="id"]', 'yatoon-booking-system' ); ?></code> <?php esc_html_e( 'shortcode scoping. Leave off if you operate a single location.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_gift_card_enabled"><?php esc_html_e( 'Gift Card Redemption', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <label><input type="checkbox" id="yatoon_gift_card_enabled" name="yatoon_gift_card_enabled" value="1" <?php checked(get_option('yatoon_gift_card_enabled','1'),'1'); ?>> <?php esc_html_e( 'Show gift card input on Step 5 (checkout)', 'yatoon-booking-system' ); ?></label>
                        <p class="description"><?php esc_html_e( 'Customers can redeem gift card codes at checkout. Manage gift cards under', 'yatoon-booking-system' ); ?> <a href="<?php echo esc_url(admin_url('admin.php?page=yatoon-gift-cards')); ?>"><?php esc_html_e( 'Gift Cards', 'yatoon-booking-system' ); ?></a>.</p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_coupon_enabled_checkout"><?php esc_html_e( 'Coupon Code', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <label><input type="checkbox" id="yatoon_coupon_enabled_checkout" name="yatoon_enable_coupons" value="1" <?php checked(get_option('yatoon_enable_coupons','0'),'1'); ?>> <?php esc_html_e( 'Show coupon code input on Step 5 (checkout)', 'yatoon-booking-system' ); ?></label>
                        <p class="description"><?php esc_html_e( 'Customers can apply a discount code at checkout. Manage coupons under', 'yatoon-booking-system' ); ?> <a href="<?php echo esc_url(admin_url('admin.php?page=yatoon-growth-modules')); ?>"><?php esc_html_e( 'Growth Modules', 'yatoon-booking-system' ); ?></a>.</p>
                    </td>
                </tr>
            </table>

            <h2><?php esc_html_e( 'Tip / Gratuity', 'yatoon-booking-system' ); ?></h2>
            <table class="form-table">
                <tr>
                    <th><label for="yatoon_tip_enabled"><?php esc_html_e( 'Enable Tip Option', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <label><input type="checkbox" id="yatoon_tip_enabled" name="yatoon_tip_enabled" value="1" <?php checked(get_option('yatoon_tip_enabled','1'),'1'); ?>> <?php esc_html_e( 'Show tip selection on Step 5 (checkout)', 'yatoon-booking-system' ); ?></label>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_tip_presets"><?php esc_html_e( 'Tip Presets (%)', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" id="yatoon_tip_presets" name="yatoon_tip_presets" value="<?php echo esc_attr(get_option('yatoon_tip_presets','15,18,20')); ?>" class="regular-text" placeholder="15,18,20">
                        <p class="description"><?php esc_html_e( 'Comma-separated percentages shown as quick buttons.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_tip_label"><?php esc_html_e( 'Tip Label', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" id="yatoon_tip_label" name="yatoon_tip_label" value="<?php echo esc_attr(get_option('yatoon_tip_label','Add a tip for your technician')); ?>" class="large-text"></td>
                </tr>
            </table>

            <h2><?php esc_html_e( 'Contact Information', 'yatoon-booking-system' ); ?></h2>
            <table class="form-table">
                <tr>
                    <th><label><?php esc_html_e( 'Business Phone', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" name="yatoon_business_phone" value="<?php echo esc_attr(get_option('yatoon_business_phone', get_option('sbs_business_phone', get_option('yatoon_contact_phone')))); ?>" class="regular-text" placeholder="+1 (555) 000-0000"></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Business Email', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="email" name="yatoon_contact_email" value="<?php echo esc_attr(get_option('yatoon_contact_email')); ?>" class="regular-text"></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Business Address', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" name="yatoon_business_address" value="<?php echo esc_attr(get_option('yatoon_business_address', get_option('sbs_business_address', ''))); ?>" class="regular-text" placeholder="<?php echo esc_attr__( '123 Main St, City, State 00000', 'yatoon-booking-system' ); ?>">
                    <p class="description"><?php esc_html_e( 'Shown on the booking confirmation screen.', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Business Website', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="url" name="yatoon_business_website" value="<?php echo esc_attr(get_option('yatoon_business_website', get_option('sbs_business_website', ''))); ?>" class="regular-text" placeholder="https://yoursite.com">
                    <p class="description"><?php esc_html_e( 'Shown as a link on the booking confirmation screen.', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Enable "Text Us" Button', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_text_us_enabled" value="1" <?php checked(get_option('yatoon_text_us_enabled', '1'),'1'); ?>> <?php esc_html_e( 'Show on booking form', 'yatoon-booking-system' ); ?></label></td>
                </tr>
            </table>

            <h3 style="color:#9d174d;margin-top:24px;"><?php esc_html_e( 'Booking Page Colors', 'yatoon-booking-system' ); ?></h3>
            <table class="form-table">
                <tr>
                    <th><label for="yatoon_price_color"><?php esc_html_e( 'Price Text Color', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="color" id="yatoon_price_color" name="yatoon_price_color"
                               value="<?php echo esc_attr(get_option('yatoon_price_color','#ec4899')); ?>">
                        <p class="description"><?php esc_html_e( 'Color for "Price varies", "from $10", "$45.00" etc.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_banner_bg_color"><?php esc_html_e( '"Already booked?" Banner Background', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="color" id="yatoon_banner_bg_color" name="yatoon_banner_bg_color"
                               value="<?php echo esc_attr(get_option('yatoon_banner_bg_color','#fdf2f8')); ?>">
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_banner_text_color"><?php esc_html_e( '"Already booked?" Text Color', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="color" id="yatoon_banner_text_color" name="yatoon_banner_text_color"
                               value="<?php echo esc_attr(get_option('yatoon_banner_text_color','#9d174d')); ?>">
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_banner_btn_color"><?php esc_html_e( '"View My Appointments" Button Color', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="color" id="yatoon_banner_btn_color" name="yatoon_banner_btn_color"
                               value="<?php echo esc_attr(get_option('yatoon_banner_btn_color','#ec4899')); ?>">
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_textus_bg_color"><?php esc_html_e( '"Text Us" Button Background', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="color" id="yatoon_textus_bg_color" name="yatoon_textus_bg_color"
                               value="<?php echo esc_attr(get_option('yatoon_textus_bg_color','#ec4899')); ?>">
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_textus_text_color"><?php esc_html_e( '"Text Us" Button Text Color', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="color" id="yatoon_textus_text_color" name="yatoon_textus_text_color"
                               value="<?php echo esc_attr(get_option('yatoon_textus_text_color','#ffffff')); ?>">
                    </td>
                </tr>
            </table>
        </div>
        </div><!-- /subtab portal -->

        <div class="yatoon-subtab-panel" data-yatoon-subtab-panel="deposit" style="display:none;">
        <!-- 
             PAYMENTS
        -->
        <div class="sbs-card" style="border:2px solid #e5e7eb;margin-top:20px;">
            <h2 style="margin-bottom:4px;"><?php esc_html_e( 'Payments', 'yatoon-booking-system' ); ?> <span style="background:#f3f4f6;color:#6b7280;font-size:11px;font-weight:600;padding:2px 8px;border-radius:20px;vertical-align:middle;"><?php esc_html_e( 'Pro checkout', 'yatoon-booking-system' ); ?></span></h2>
            <p style="color:#6b7280;font-size:13px;margin:0 0 16px;">
                <?php esc_html_e( 'Manage online checkout, deposits, payment links, and staff POS helpers from one place. Square is recommended for salons already using Square Appointments or Square POS.', 'yatoon-booking-system' ); ?>
            </p>
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;margin:0 0 18px;">
                <div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:12px;padding:12px;">
                    <strong style="display:block;color:#1d4ed8;margin-bottom:4px;"><?php esc_html_e( 'Square Online Payments', 'yatoon-booking-system' ); ?></strong>
                    <span style="color:#475569;font-size:12px;"><?php esc_html_e( 'Card, Apple Pay, Google Pay, Cash App Pay, and Square Gift Card.', 'yatoon-booking-system' ); ?></span>
                </div>
                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:12px;">
                    <strong style="display:block;color:#334155;margin-bottom:4px;"><?php esc_html_e( 'Stripe Deposits', 'yatoon-booking-system' ); ?></strong>
                    <span style="color:#64748b;font-size:12px;"><?php esc_html_e( 'Optional legacy/alternate deposit gateway for non-Square salons.', 'yatoon-booking-system' ); ?></span>
                </div>
                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:12px;">
                    <strong style="display:block;color:#334155;margin-bottom:4px;"><?php esc_html_e( 'Payment Links & POS', 'yatoon-booking-system' ); ?></strong>
                    <span style="color:#64748b;font-size:12px;"><?php esc_html_e( 'Staff Portal checkout links, Square App button, and payment request fallback.', 'yatoon-booking-system' ); ?></span>
                </div>
            </div>
            <table class="form-table">
                <tr>
                    <th colspan="2" style="padding-top:18px;">
                        <h3 style="margin:0;color:#111827;"><?php esc_html_e( 'Square Online Payments', 'yatoon-booking-system' ); ?></h3>
                        <p class="description" style="margin-top:4px;"><?php esc_html_e( 'Best for salons that want website payments, Square appointment sync, and POS operations in the same Square ecosystem.', 'yatoon-booking-system' ); ?></p>
                    </th>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Square Online Payments', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_square_payments_enabled" value="1"
                                   id="yatoon_square_payments_enabled"
                                   <?php checked(get_option('yatoon_square_payments_enabled', '0'), '1'); ?>>
                            <?php esc_html_e( 'Enable Square online checkout', 'yatoon-booking-system' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Requires Square Access Token, Location ID, and Application ID. When enabled, customers can pay through Square before the booking is saved.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr class="yatoon-square-payment-row">
                    <th><label for="yatoon_square_application_id"><?php esc_html_e( 'Square Application ID', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="password" name="yatoon_square_application_id" id="yatoon_square_application_id"
                               value="" class="large-text" autocomplete="new-password"
                               placeholder="<?php echo esc_attr( yatoon_secret_placeholder( 'yatoon_square_application_id', 'sq0idp-...' ) ); ?>">
                        <p class="description"><?php echo esc_html( yatoon_secret_saved_note( 'yatoon_square_application_id' ) ); ?> Find this in Square Developer Dashboard > Application > <?php esc_html_e( 'Credentials. Use the matching Sandbox or Production Application ID.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr class="yatoon-square-payment-row">
                    <th><label for="yatoon_square_payment_mode"><?php esc_html_e( 'Square Payment Mode', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <select name="yatoon_square_payment_mode" id="yatoon_square_payment_mode">
                            <option value="deposit" <?php selected(get_option('yatoon_square_payment_mode','deposit'),'deposit'); ?>><?php esc_html_e( 'Deposit only', 'yatoon-booking-system' ); ?></option>
                            <option value="full" <?php selected(get_option('yatoon_square_payment_mode','deposit'),'full'); ?>><?php esc_html_e( 'Full appointment amount', 'yatoon-booking-system' ); ?></option>
                        </select>
                        <p class="description"><?php esc_html_e( 'Deposit mode uses the Deposit Type and Deposit Amount below. Full mode charges the calculated service total at booking time.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr class="yatoon-square-payment-row">
                    <th colspan="2" style="padding-top:18px;">
                        <h3 style="margin:0;color:#111827;"><?php esc_html_e( 'Square Payment Method Switches', 'yatoon-booking-system' ); ?></h3>
                        <p class="description" style="margin-top:4px;"><?php esc_html_e( 'Turn on the payment buttons you want customers to see. Square and the browser will still hide methods that are not available on the customer device.', 'yatoon-booking-system' ); ?></p>
                    </th>
                </tr>
                <tr class="yatoon-square-payment-row">
                    <th><?php esc_html_e( 'Square Payment Methods', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <?php $sq_methods = get_option('yatoon_square_payment_methods', array('card','apple_pay','google_pay','cash_app_pay','gift_card'));
if (!is_array($sq_methods)) { $sq_methods = array_filter(array_map('sanitize_key', explode(',', (string) $sq_methods))); } ?>
                        <label style="display:block;margin-bottom:6px;"><input type="checkbox" name="yatoon_square_payment_methods[]" value="card" <?php checked(in_array('card', $sq_methods, true)); ?>> <?php esc_html_e( 'Card / credit / debit', 'yatoon-booking-system' ); ?></label>
                        <label style="display:block;margin-bottom:6px;"><input type="checkbox" name="yatoon_square_payment_methods[]" value="apple_pay" <?php checked(in_array('apple_pay', $sq_methods, true)); ?>> <?php esc_html_e( 'Apple Pay', 'yatoon-booking-system' ); ?></label>
                        <label style="display:block;margin-bottom:6px;"><input type="checkbox" name="yatoon_square_payment_methods[]" value="google_pay" <?php checked(in_array('google_pay', $sq_methods, true)); ?>> <?php esc_html_e( 'Google Pay', 'yatoon-booking-system' ); ?></label>
                        <label style="display:block;margin-bottom:6px;"><input type="checkbox" name="yatoon_square_payment_methods[]" value="cash_app_pay" <?php checked(in_array('cash_app_pay', $sq_methods, true)); ?>> <?php esc_html_e( 'Cash App Pay', 'yatoon-booking-system' ); ?></label>
                        <label style="display:block;margin-bottom:6px;"><input type="checkbox" name="yatoon_square_payment_methods[]" value="gift_card" <?php checked(in_array('gift_card', $sq_methods, true)); ?>> <?php esc_html_e( 'Square Gift Card', 'yatoon-booking-system' ); ?></label>
                        <p class="description">Unavailable methods are hidden automatically by Square/browser rules. Apple Pay requires Safari, HTTPS, and Apple Pay domain registration in Square. Cash App Pay is currently US-only. Gift cards must be active Square gift cards for this seller.</p>
                    </td>
                </tr>
                <tr class="yatoon-square-payment-row">
                    <th><label for="yatoon_square_country_code"><?php esc_html_e( 'Square Seller Country', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" name="yatoon_square_country_code" id="yatoon_square_country_code"
                               value="<?php echo esc_attr(get_option('yatoon_square_country_code', 'US')); ?>"
                               maxlength="2" style="width:80px;text-transform:uppercase;" placeholder="US">
                        <p class="description"><?php esc_html_e( 'Two-letter country code for wallet payment requests. Use', 'yatoon-booking-system' ); ?> <code>US</code> <?php esc_html_e( 'for United States sellers.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr class="yatoon-square-payment-row">
                    <th><?php esc_html_e( 'Wallet Setup Notes', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px;max-width:760px;">
                            <p style="margin:0 0 8px;"><strong><?php esc_html_e( 'Apple Pay:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'In Square Developer Dashboard, open your app, choose Apple Pay, and add this website domain for Sandbox and Production as needed. Apple Pay only works on HTTPS Safari with a supported device/card.', 'yatoon-booking-system' ); ?></p>
                            <p style="margin:0 0 8px;"><strong><?php esc_html_e( 'Google Pay:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Uses the same Square Application ID and Location ID. Square/browser availability decides whether the button appears.', 'yatoon-booking-system' ); ?></p>
                            <p style="margin:0 0 8px;"><strong><?php esc_html_e( 'Cash App Pay:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'US sellers only. Customers may scan a QR code on desktop or return from Cash App on mobile.', 'yatoon-booking-system' ); ?></p>
                            <p style="margin:0;"><strong><?php esc_html_e( 'Square Gift Card:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Customers can pay with a Square gift card issued by the same Square seller. If the card balance is insufficient, Square may decline and the customer can choose another method.', 'yatoon-booking-system' ); ?></p>
                        </div>
                    </td>
                </tr>
                <tr>
                    <th colspan="2" style="padding-top:22px;">
                        <h3 style="margin:0;color:#111827;"><?php esc_html_e( 'Tax / VAT', 'yatoon-booking-system' ); ?></h3>
                        <p class="description" style="margin-top:4px;"><?php esc_html_e( 'Tax is calculated once when the booking is created and stored with it, so changing the rate later never alters what past bookings and invoices say was charged.', 'yatoon-booking-system' ); ?></p>
                    </th>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Charge Tax', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_tax_enabled" value="1" <?php checked( get_option( 'yatoon_tax_enabled', '0' ), '1' ); ?>>
                            <?php esc_html_e( 'Apply tax to bookings', 'yatoon-booking-system' ); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Tax Label', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <input type="text" name="yatoon_tax_label" value="<?php echo esc_attr( get_option( 'yatoon_tax_label', '' ) ); ?>" class="regular-text" placeholder="VAT">
                        <p class="description"><?php esc_html_e( 'Shown to customers, e.g. VAT, GST, Sales Tax. Defaults to "Tax".', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Default Rate (%)', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <input type="number" step="0.001" min="0" max="100" name="yatoon_tax_rate" value="<?php echo esc_attr( get_option( 'yatoon_tax_rate', '0' ) ); ?>" class="small-text">
                        <p class="description"><?php esc_html_e( 'Individual services can override this on the Services screen - useful where retail products and services are taxed differently, or a service is zero-rated.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Price Display', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_tax_prices_include" value="1" <?php checked( get_option( 'yatoon_tax_prices_include', '0' ), '1' ); ?>>
                            <?php esc_html_e( 'Service prices already include tax', 'yatoon-booking-system' ); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e( 'On: the price a customer sees is the price they pay, and tax is shown as a portion of it (usual in the EU, UK and Australia).', 'yatoon-booking-system' ); ?><br>
                            <?php esc_html_e( 'Off: tax is added on top at checkout (usual in the US).', 'yatoon-booking-system' ); ?>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Currency', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <input type="text" name="yatoon_currency" value="<?php echo esc_attr( get_option( 'yatoon_currency', 'USD' ) ); ?>" class="small-text" maxlength="3" placeholder="USD" style="text-transform:uppercase;">
                        <p class="description"><?php esc_html_e( 'Three-letter ISO code. Must match your Stripe / Square account currency.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Tax Registration No.', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <input type="text" name="yatoon_tax_registration_id" value="<?php echo esc_attr( get_option( 'yatoon_tax_registration_id', '' ) ); ?>" class="regular-text" placeholder="GB123456789">
                        <p class="description"><?php esc_html_e( 'Printed on invoices. Required on VAT invoices in most of the EU and UK.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Invoices', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_invoice_enabled" value="1" <?php checked( get_option( 'yatoon_invoice_enabled', '0' ), '1' ); ?>>
                            <?php esc_html_e( 'Let customers download a PDF invoice for their booking', 'yatoon-booking-system' ); ?>
                        </label>
                        <p style="margin-top:8px;">
                            <input type="text" name="yatoon_invoice_prefix" value="<?php echo esc_attr( get_option( 'yatoon_invoice_prefix', 'INV' ) ); ?>" class="small-text" placeholder="INV">
                            <span class="description"><?php esc_html_e( 'Number prefix. Invoices are numbered sequentially per year, e.g. INV-2026-00001.', 'yatoon-booking-system' ); ?></span>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th colspan="2" style="padding-top:22px;">
                        <h3 style="margin:0;color:#111827;"><?php esc_html_e( 'Deposit / Prepay Rules', 'yatoon-booking-system' ); ?></h3>
                        <p class="description" style="margin-top:4px;"><?php esc_html_e( 'Use these rules when Square payment mode is set to Deposit only, or when Stripe deposits are enabled.', 'yatoon-booking-system' ); ?></p>
                    </th>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Require Deposit', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_deposit_enabled" value="1"
                                   id="yatoon_deposit_enabled"
                                   <?php checked(get_option('yatoon_deposit_enabled', '0'), '1'); ?>>
                            <?php esc_html_e( 'Require a deposit / prepayment to complete booking', 'yatoon-booking-system' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'Used by Stripe deposits and by Square deposit mode. For Square full-payment mode, this amount is ignored because the full service total is charged.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr class="yatoon-payment-rule-row">
                    <th><label for="yatoon_deposit_type"><?php esc_html_e( 'Deposit Type', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <select name="yatoon_deposit_type" id="yatoon_deposit_type">
                            <option value="fixed"   <?php selected(get_option('yatoon_deposit_type','fixed'),'fixed'); ?>><?php esc_html_e( 'Fixed amount ($)', 'yatoon-booking-system' ); ?></option>
                            <option value="percent" <?php selected(get_option('yatoon_deposit_type','fixed'),'percent'); ?>><?php esc_html_e( 'Percentage of total (%)', 'yatoon-booking-system' ); ?></option>
                        </select>
                    </td>
                </tr>
                <tr class="yatoon-payment-rule-row">
                    <th><label for="yatoon_deposit_amount"><?php esc_html_e( 'Deposit Amount', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="number" name="yatoon_deposit_amount" id="yatoon_deposit_amount"
                               value="<?php echo esc_attr(get_option('yatoon_deposit_amount', '20')); ?>"
                               min="1" max="9999" step="0.01" style="width:100px;">
                        <span id="yatoon-deposit-unit"><?php echo get_option('yatoon_deposit_type','fixed') === 'percent' ? '%' : '$'; ?></span>
                        <p class="description"><?php esc_html_e( 'e.g. $20 fixed, or 30 for 30%', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr class="yatoon-payment-rule-row">
                    <th><label for="yatoon_deposit_gateway"><?php esc_html_e( 'Online Deposit Gateway', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <select name="yatoon_deposit_gateway" id="yatoon_deposit_gateway">
                            <option value="stripe" <?php selected(get_option('yatoon_deposit_gateway','stripe'),'stripe'); ?>><?php esc_html_e( 'Stripe', 'yatoon-booking-system' ); ?></option>
                            <option value="paypal" <?php selected(get_option('yatoon_deposit_gateway','stripe'),'paypal'); ?>><?php esc_html_e( 'PayPal', 'yatoon-booking-system' ); ?></option>
                        </select>
                        <p class="description"><?php esc_html_e( 'Used when Square Online Payments is off. Only the selected gateway is loaded on the booking page.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr class="yatoon-stripe-gateway-row">
                    <th colspan="2" style="padding-top:18px;">
                        <h3 style="margin:0;color:#111827;"><?php esc_html_e( 'Stripe Deposit Gateway', 'yatoon-booking-system' ); ?></h3>
                        <p class="description" style="margin-top:4px;"><?php esc_html_e( 'Optional alternate gateway. Square Online Payments is recommended when the salon already uses Square Appointments or POS.', 'yatoon-booking-system' ); ?></p>
                    </th>
                </tr>
                <tr class="yatoon-stripe-gateway-row">
                    <th><label for="yatoon_deposit_stripe_key"><?php esc_html_e( 'Stripe Publishable Key', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" name="yatoon_deposit_stripe_key" id="yatoon_deposit_stripe_key"
                               value="<?php echo esc_attr(get_option('yatoon_deposit_stripe_key', '')); ?>"
                               class="large-text" placeholder="<?php echo esc_attr__( 'pk_live_...', 'yatoon-booking-system' ); ?>">
                        <p class="description"><?php esc_html_e( 'Get from', 'yatoon-booking-system' ); ?> <a href="https://dashboard.stripe.com/apikeys" target="_blank">Stripe Dashboard > <?php esc_html_e( 'API Keys', 'yatoon-booking-system' ); ?></a></p>
                    </td>
                </tr>
                <tr class="yatoon-paypal-gateway-row">
                    <th colspan="2" style="padding-top:18px;">
                        <h3 style="margin:0;color:#111827;"><?php esc_html_e( 'PayPal Deposit Gateway', 'yatoon-booking-system' ); ?></h3>
                        <p class="description" style="margin-top:4px;"><?php esc_html_e( 'PayPal Checkout using the server-side Orders v2 API. Create a REST app in the PayPal Developer Dashboard.', 'yatoon-booking-system' ); ?></p>
                    </th>
                </tr>
                <tr class="yatoon-paypal-gateway-row">
                    <th><label for="yatoon_paypal_environment"><?php esc_html_e( 'Environment', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <select name="yatoon_paypal_environment" id="yatoon_paypal_environment">
                            <option value="live" <?php selected(get_option('yatoon_paypal_environment','live'),'live'); ?>><?php esc_html_e( 'Live', 'yatoon-booking-system' ); ?></option>
                            <option value="sandbox" <?php selected(get_option('yatoon_paypal_environment','live'),'sandbox'); ?>><?php esc_html_e( 'Sandbox / Test', 'yatoon-booking-system' ); ?></option>
                        </select>
                    </td>
                </tr>
                <tr class="yatoon-paypal-gateway-row">
                    <th><label for="yatoon_paypal_client_id"><?php esc_html_e( 'PayPal Client ID', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" name="yatoon_paypal_client_id" id="yatoon_paypal_client_id"
                               value="<?php echo esc_attr(get_option('yatoon_paypal_client_id', '')); ?>"
                               class="large-text" autocomplete="off">
                    </td>
                </tr>
                <tr class="yatoon-paypal-gateway-row">
                    <th><label for="yatoon_paypal_client_secret"><?php esc_html_e( 'PayPal Client Secret', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="password" name="yatoon_paypal_client_secret" id="yatoon_paypal_client_secret"
                               value="" class="large-text" autocomplete="new-password"
                               placeholder="<?php echo esc_attr( yatoon_secret_placeholder( 'yatoon_paypal_client_secret', 'PayPal secret' ) ); ?>">
                        <p class="description"><?php echo esc_html( yatoon_secret_saved_note( 'yatoon_paypal_client_secret' ) ); ?> The secret is encrypted at rest and is never sent to the browser.</p>
                    </td>
                </tr>
                <tr class="yatoon-stripe-gateway-row">
                    <th><label for="yatoon_deposit_stripe_secret"><?php esc_html_e( 'Stripe Secret Key', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="password" name="yatoon_deposit_stripe_secret" id="yatoon_deposit_stripe_secret"
                               value="" class="large-text" autocomplete="new-password"
                               placeholder="<?php echo esc_attr( yatoon_secret_placeholder( 'yatoon_deposit_stripe_secret', 'sk_live_...' ) ); ?>">
                        <p class="description"><?php echo esc_html( yatoon_secret_saved_note( 'yatoon_deposit_stripe_secret' ) ); ?> Keep this secret. Never share or commit to version control.</p>
                    </td>
                </tr>
                <tr class="yatoon-stripe-gateway-row">
                    <th><label for="yatoon_stripe_webhook_secret"><?php esc_html_e( 'Stripe Webhook Secret', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="password" name="yatoon_stripe_webhook_secret" id="yatoon_stripe_webhook_secret"
                               value="" class="large-text" autocomplete="new-password"
                               placeholder="<?php echo esc_attr( yatoon_secret_placeholder( 'yatoon_stripe_webhook_secret', 'whsec_...' ) ); ?>">
                        <p class="description">
                            <?php esc_html_e( 'Optional but recommended. Register this URL in your', 'yatoon-booking-system' ); ?>
                            <a href="https://dashboard.stripe.com/webhooks" target="_blank"><?php esc_html_e( 'Stripe Webhook Dashboard', 'yatoon-booking-system' ); ?></a>:<br>
                            <code><?php echo esc_url(home_url('/?yatoon_stripe_webhook=1')); ?></code><br>
                            <?php esc_html_e( 'Events to enable:', 'yatoon-booking-system' ); ?> <code><?php esc_html_e( 'payment_intent.succeeded', 'yatoon-booking-system' ); ?></code>, <code><?php esc_html_e( 'charge.refunded', 'yatoon-booking-system' ); ?></code>
                        </p>
                    </td>
                </tr>
                <tr>
                    <th colspan="2" style="padding-top:22px;">
                        <h3 style="margin:0;color:#111827;"><?php esc_html_e( 'Payment Links & Staff POS Helpers', 'yatoon-booking-system' ); ?></h3>
                        <p class="description" style="margin-top:4px;"><?php esc_html_e( 'These links appear in Staff Portal and admin payment-request actions. They do not replace Square online checkout above.', 'yatoon-booking-system' ); ?></p>
                    </th>
                </tr>
                <tr>
                    <th><label for="yatoon_payment_request_url"><?php esc_html_e( 'Payment Request URL', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="url" name="yatoon_payment_request_url" id="yatoon_payment_request_url"
                               value="<?php echo esc_attr(get_option('yatoon_payment_request_url', '')); ?>"
                               class="large-text" placeholder="https://yoursite.com/pay-deposit-or-balance">
                        <p class="description"><?php esc_html_e( 'Required for customer Pay Now and admin Send Payment Request actions. Leave blank to hide Pay Now and prevent payment requests from sending without a real payment destination.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_square_checkout_url"><?php esc_html_e( 'Square Checkout URL', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="url" name="yatoon_square_checkout_url" id="yatoon_square_checkout_url"
                               value="<?php echo esc_attr(get_option('yatoon_square_checkout_url', '')); ?>"
                               class="large-text" placeholder="https://square.link/u/...">
                        <p class="description"><?php esc_html_e( 'Optional. Staff Portal Checkout uses this link before the generic Payment Request URL when staff send or copy a payment link.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_square_app_url"><?php esc_html_e( 'Square App URL', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="url" name="yatoon_square_app_url" id="yatoon_square_app_url"
                               value="<?php echo esc_attr(get_option('yatoon_square_app_url', '')); ?>"
                               class="large-text" placeholder="https://squareup.com/us/en/point-of-sale/download">
                        <p class="description"><?php esc_html_e( 'Optional. Adds an Open Square App button in Staff Portal Checkout. Use your preferred Square App, Square Appointments, or team instruction link.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_square_checkout_note"><?php esc_html_e( 'Square Checkout Note', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" name="yatoon_square_checkout_note" id="yatoon_square_checkout_note"
                               value="<?php echo esc_attr(get_option('yatoon_square_checkout_note', 'Open Square App and use Tap to Pay, then return here and mark the appointment paid.')); ?>"
                               class="large-text">
                        <p class="description"><?php esc_html_e( 'Shown to staff in the Checkout sheet so the in-person payment flow stays clear.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
            </table>
            <script>
            (function(){
                var $enable = document.getElementById('yatoon_deposit_enabled');
                var $squareEnable = document.getElementById('yatoon_square_payments_enabled');
                var $ruleRows = document.querySelectorAll('.yatoon-payment-rule-row');
                var $stripeRows = document.querySelectorAll('.yatoon-stripe-gateway-row');
                var $paypalRows = document.querySelectorAll('.yatoon-paypal-gateway-row');
                var $squareRows = document.querySelectorAll('.yatoon-square-payment-row');
                var $gateway = document.getElementById('yatoon_deposit_gateway');
                var $type   = document.getElementById('yatoon_deposit_type');
                var $unit   = document.getElementById('yatoon-deposit-unit');
                function toggleRows(){
                    var squareOn = $squareEnable && $squareEnable.checked;
                    $ruleRows.forEach(function(r){ r.style.display = ($enable.checked || squareOn) ? '' : 'none'; });
                    var gateway = $gateway ? $gateway.value : 'stripe';
                    $stripeRows.forEach(function(r){ r.style.display = ($enable.checked && !squareOn && gateway === 'stripe') ? '' : 'none'; });
                    $paypalRows.forEach(function(r){ r.style.display = ($enable.checked && !squareOn && gateway === 'paypal') ? '' : 'none'; });
                    $squareRows.forEach(function(r){ r.style.display = squareOn ? '' : 'none'; });
                }
                function updateUnit(){
                    if ($unit) $unit.textContent = ($type && $type.value === 'percent') ? '%' : '$';
                }
                toggleRows();
                $enable.addEventListener('change', toggleRows);
                if ($squareEnable) $squareEnable.addEventListener('change', toggleRows);
                if ($gateway) $gateway.addEventListener('change', toggleRows);
                if ($type) $type.addEventListener('change', updateUnit);
            })();
            </script>
        </div>
        </div><!-- /subtab deposit -->

        <p>
            <button type="button" id="sbs-save-settings-btn" class="button button-primary button-large"><?php esc_html_e( 'Save Settings', 'yatoon-booking-system' ); ?></button>
            <span id="sbs-settings-save-msg" style="margin-left:12px;font-size:13px;"></span>
            <button type="button" id="sbs-restore-defaults-btn" class="button" style="margin-left:8px;color:#9ca3af;">&#8635; Restore Default Templates</button>
        </p>
    </form>

<?php elseif ($active_tab === 'hours') : ?>
    <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>">
        <?php wp_nonce_field('yatoon_save_business_hours'); ?>
        <input type="hidden" name="action" value="yatoon_save_business_hours">

        <div style="max-width:780px;">

            <!-- Mode notice -->

            <!-- Multi-appointment toggle -->
            <?php $multi_appt_enabled = get_option('yatoon_multi_appointment', '1'); ?>
            <div style="background:#fff;border:1.5px solid #e5e7eb;border-radius:12px;padding:20px 24px;margin-bottom:20px;">
                <h3 style="margin:0 0 4px;font-size:15px;font-weight:700;"><?php esc_html_e( 'Multiple Appointments Mode', 'yatoon-booking-system' ); ?></h3>
                <p style="font-size:13px;color:#6b7280;margin:0 0 16px;">
                    Allow customers to book more than one appointment in a single session (e.g. Appointment 1 + Appointment 2).
                    Disable this to restrict bookings to a single appointment per session simpler and less prone to scheduling conflicts.
                </p>
                <label style="display:flex;align-items:center;gap:12px;cursor:pointer;">
                    <div style="position:relative;display:inline-block;">
                        <input type="checkbox" name="yatoon_multi_appointment" value="1"
                            <?php checked($multi_appt_enabled, '1'); ?>
                            id="yatoon_multi_appointment_toggle"
                            style="opacity:0;width:0;height:0;position:absolute;">
                        <span id="sbs-multi-appt-slider" style="
                            display:inline-block;width:48px;height:26px;border-radius:13px;
                            background:<?php echo $multi_appt_enabled === '1' ? '#16a34a' : '#d1d5db'; ?>;
                            position:relative;transition:background .2s;cursor:pointer;vertical-align:middle;">
                            <span style="
                                position:absolute;top:3px;
                                left:<?php echo $multi_appt_enabled === '1' ? '25px' : '3px'; ?>;
                                width:20px;height:20px;border-radius:50%;background:#fff;
                                transition:left .2s;box-shadow:0 1px 3px rgba(0,0,0,.2);"
                                id="sbs-multi-appt-knob"></span>
                        </span>
                    </div>
                    <span style="font-size:14px;font-weight:600;color:#111;" id="sbs-multi-appt-label">
                        <?php echo $multi_appt_enabled === '1' ? 'Multiple appointments enabled' : 'Single appointment only'; ?>
                    </span>
                </label>
                <p style="font-size:12px;color:#9ca3af;margin:10px 0 0;">
                    <strong><?php esc_html_e( 'Enabled:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Customers see "+ Add Another Appointment" and "+ Add More Services" buttons at checkout.', 'yatoon-booking-system' ); ?><br>
                    <strong><?php esc_html_e( 'Disabled:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Only one appointment per session. The extra buttons are hidden.', 'yatoon-booking-system' ); ?>
                </p>
            </div>

            <?php $immersive_mode = get_option('yatoon_booking_immersive_mode', '1'); ?>
            <div style="background:#fff;border:1.5px solid #e5e7eb;border-radius:12px;padding:20px 24px;margin-bottom:20px;">
                <h3 style="margin:0 0 4px;font-size:15px;font-weight:700;"><?php esc_html_e( 'Booking App Mode', 'yatoon-booking-system' ); ?></h3>
                <p style="font-size:13px;color:#6b7280;margin:0 0 16px;">
                    <?php esc_html_e( 'Make the mobile booking flow feel more like a native app by reducing page chrome and hiding common theme footers during booking.', 'yatoon-booking-system' ); ?>
                </p>
                <label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-size:14px;font-weight:600;color:#111;">
                    <input type="checkbox" name="yatoon_booking_immersive_mode" value="1" <?php checked($immersive_mode, '1'); ?>>
                    <?php esc_html_e( 'Enable immersive mobile booking mode', 'yatoon-booking-system' ); ?>
                </label>
                <p style="font-size:12px;color:#9ca3af;margin:10px 0 0;"><?php esc_html_e( 'Recommended for a Fresha-style booking experience. Turn off if your theme layout needs the normal footer visible.', 'yatoon-booking-system' ); ?></p>
            </div>

            <?php $max_guests_together = max(0, min(10, intval(get_option('yatoon_max_guests_together', 2)))); ?>
            <div style="background:#fff;border:1.5px solid #e5e7eb;border-radius:12px;padding:20px 24px;margin-bottom:20px;">
                <h3 style="margin:0 0 4px;font-size:15px;font-weight:700;"><?php esc_html_e( 'Maximum Guests Together', 'yatoon-booking-system' ); ?></h3>
                <p style="font-size:13px;color:#6b7280;margin:0 0 14px;">
                    <?php esc_html_e( 'Limit how many extra guests customers can add with "Add Guest Together" in one visit.', 'yatoon-booking-system' ); ?>
                </p>
                <label style="font-size:14px;color:#374151;">
                    <?php esc_html_e( 'Extra guests allowed:', 'yatoon-booking-system' ); ?>
                    <input type="number" name="yatoon_max_guests_together" min="0" max="10" step="1"
                           value="<?php echo esc_attr($max_guests_together); ?>"
                           style="width:90px;margin-left:10px;padding:6px 10px;border:1.5px solid #e5e7eb;border-radius:6px;">
                </label>
                <p style="font-size:12px;color:#9ca3af;margin:10px 0 0;"><?php esc_html_e( 'Use 0 to disable guest booking. The first added guest is shown as "Guest"; the second is "Guest 2".', 'yatoon-booking-system' ); ?></p>
            </div>
            <script>
            (function(){
                var cb = document.getElementById('yatoon_multi_appointment_toggle');
                var slider = document.getElementById('sbs-multi-appt-slider');
                var knob = document.getElementById('sbs-multi-appt-knob');
                var label = document.getElementById('sbs-multi-appt-label');
                if (!cb) return;
                cb.addEventListener('change', function(){
                    if (cb.checked) {
                        slider.style.background = '#16a34a';
                        knob.style.left = '25px';
                        label.textContent = 'Multiple appointments enabled';
                    } else {
                        slider.style.background = '#d1d5db';
                        knob.style.left = '3px';
                        label.textContent = 'Single appointment only';
                    }
                });
                slider.addEventListener('click', function(){ cb.click(); });
            })();
            </script>

            <!-- Latest end time -->
            <div style="background:#fff;border:1.5px solid #e5e7eb;border-radius:12px;padding:20px 24px;margin-bottom:20px;">
                <h3 style="margin:0 0 16px;font-size:15px;font-weight:700;"><?php esc_html_e( 'Latest Appointment End Time', 'yatoon-booking-system' ); ?></h3>
                <label style="font-size:14px;color:#374151;">
                    <?php esc_html_e( 'No appointment may end later than:', 'yatoon-booking-system' ); ?>
                    <select name="yatoon_latest_end_hour" style="margin-left:10px;padding:6px 12px;border:1.5px solid #e5e7eb;border-radius:6px;font-size:14px;">
                        <?php
                        $cur_end_hour = intval(get_option('yatoon_latest_end_hour', 20));
                        foreach (array(
                            17=>'5:00 PM', 18=>'6:00 PM', 19=>'7:00 PM',
                            20=>'8:00 PM', 21=>'9:00 PM', 22=>'10:00 PM',
                        ) as $val=>$lbl) : ?>
                        <option value="<?php echo esc_attr( $val ); ?>" <?php selected($cur_end_hour, $val); ?>><?php echo esc_html( $lbl ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <p style="font-size:12px;color:#9ca3af;margin:8px 0 0;">
                    Time slots whose appointment duration would push the end time past this cutoff are hidden from customers.
                    For example, if set to 8:00 PM and a service is 140 minutes, the latest start time shown will be 5:40 PM.
                    This is an upper limit only; it does not extend staff working hours or Square availability. Set matching staff hours in Square if appointments may run later than normal closing time.
                </p>
            </div>

            <!-- Slot interval -->
            <div style="background:#fff;border:1.5px solid #e5e7eb;border-radius:12px;padding:20px 24px;margin-bottom:20px;">
                <h3 style="margin:0 0 16px;font-size:15px;font-weight:700;"><?php esc_html_e( 'Booking Slot Interval', 'yatoon-booking-system' ); ?></h3>
                <label style="font-size:14px;color:#374151;">
                    <?php esc_html_e( 'Show available times every:', 'yatoon-booking-system' ); ?>
                    <select name="sbs_slot_interval" style="margin-left:10px;padding:6px 12px;border:1.5px solid #e5e7eb;border-radius:6px;font-size:14px;">
                        <?php
                        $current_interval = get_option('yatoon_slot_interval', 30);
                        foreach (array(15=>'15 minutes',30=>'30 minutes',45=>'45 minutes',60=>'60 minutes (1 hr)') as $val=>$label):
                        ?>
                        <option value="<?php echo esc_attr( $val ); ?>" <?php selected($current_interval, $val); ?>><?php echo esc_html( $label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <p style="font-size:12px;color:#9ca3af;margin:8px 0 0;">
                    <?php esc_html_e( 'Each booking slot duration is determined by the individual service duration, not this interval.
                    This controls how often slots appear (e.g. 9:00, 9:30, 10:00...).', 'yatoon-booking-system' ); ?>
                </p>
            </div>

            <!-- Auto-Confirm Bookings -->
            <div style="background:#fff;border:1.5px solid #e5e7eb;border-radius:12px;padding:20px 24px;margin-bottom:20px;">
                <h3 style="margin:0 0 4px;font-size:15px;font-weight:700;"><?php esc_html_e( 'Auto-Confirm Bookings', 'yatoon-booking-system' ); ?></h3>
                <p style="font-size:12px;color:#9ca3af;margin:0 0 14px;">
                    <?php esc_html_e( 'When enabled, new bookings are immediately set to', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'Confirmed', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'without manual review.
                    When disabled, bookings start as', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'Pending', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'and must be approved in the Bookings list.', 'yatoon-booking-system' ); ?>
                </p>
                <?php $auto_confirm = get_option('yatoon_auto_confirm_bookings', '1'); ?>
                <label style="display:flex;align-items:center;gap:12px;cursor:pointer;user-select:none;">
                    <div style="position:relative;width:44px;height:24px;flex-shrink:0;">
                        <input type="checkbox" name="yatoon_auto_confirm_bookings" value="1"
                               id="yatoon_auto_confirm_toggle"
                               <?php checked($auto_confirm, '1'); ?>
                               style="position:absolute;opacity:0;width:100%;height:100%;margin:0;cursor:pointer;z-index:2;">
                        <div id="yatoon_auto_confirm_track"
                             style="position:absolute;inset:0;border-radius:12px;transition:background .2s;
                                    background:<?php echo $auto_confirm === '1' ? '#ec4899' : '#d1d5db'; ?>;">
                        </div>
                        <div id="yatoon_auto_confirm_thumb"
                             style="position:absolute;top:3px;width:18px;height:18px;border-radius:50%;background:#fff;
                                    box-shadow:0 1px 3px rgba(0,0,0,.25);transition:left .2s;
                                    left:<?php echo $auto_confirm === '1' ? '23px' : '3px'; ?>;">
                        </div>
                    </div>
                    <span id="yatoon_auto_confirm_label" style="font-size:14px;color:#374151;font-weight:600;">
                        <?php echo $auto_confirm === '1' ? 'Auto-Confirm: ON' : 'Auto-Confirm: OFF'; ?>
                    </span>
                </label>
                <script>
                (function(){
                    var cb    = document.getElementById('yatoon_auto_confirm_toggle');
                    var track = document.getElementById('yatoon_auto_confirm_track');
                    var thumb = document.getElementById('yatoon_auto_confirm_thumb');
                    var lbl   = document.getElementById('yatoon_auto_confirm_label');
                    if (!cb) return;
                    cb.addEventListener('change', function(){
                        if (this.checked) {
                            track.style.background = '#ec4899';
                            thumb.style.left = '23px';
                            lbl.textContent = 'Auto-Confirm: ON';
                        } else {
                            track.style.background = '#d1d5db';
                            thumb.style.left = '3px';
                            lbl.textContent = 'Auto-Confirm: OFF';
                        }
                    });
                })();
                </script>
            </div>

            <!-- Header offset -->
            <div style="background:#fff;border:1.5px solid #e5e7eb;border-radius:12px;padding:20px 24px;margin-bottom:20px;">
                <h3 style="margin:0 0 12px;font-size:15px;font-weight:700;"><?php esc_html_e( 'Scroll Offset', 'yatoon-booking-system' ); ?></h3>
                <label style="font-size:14px;color:#374151;display:flex;align-items:center;gap:10px;">
                    <?php esc_html_e( 'Sticky header height:', 'yatoon-booking-system' ); ?>
                    <input type="number" name="sbs_header_offset" value="<?php echo intval(get_option('yatoon_header_offset', 0)); ?>"
                        min="0" max="300" step="1"
                        style="width:80px;padding:6px 10px;border:1.5px solid #e5e7eb;border-radius:6px;font-size:14px;">
                    <span style="color:#6b7280;">px</span>
                </label>
                <p style="font-size:12px;color:#9ca3af;margin:8px 0 0;">
                    <?php esc_html_e( 'When a customer selects a service, the page scrolls to the booking form. If your site has a fixed/sticky navigation bar, enter its height here so the form isn\'t hidden behind it.', 'yatoon-booking-system' ); ?><br>
                    <strong><?php esc_html_e( 'How to measure:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Right-click your navigation bar Inspect check the height in px. Typical values: 600px.', 'yatoon-booking-system' ); ?>
                </p>
            </div>

            <!-- Days grid -->
            <div style="background:#fff;border:1.5px solid #e5e7eb;border-radius:12px;overflow:hidden;">
                <div style="padding:16px 24px;border-bottom:1px solid #e5e7eb;display:flex;align-items:center;justify-content:space-between;">
                    <h3 style="margin:0;font-size:15px;font-weight:700;"><?php esc_html_e( 'Weekly Business Hours', 'yatoon-booking-system' ); ?></h3>
                    <span style="font-size:12px;color:#9ca3af;"><?php esc_html_e( 'Times in WordPress site timezone', 'yatoon-booking-system' ); ?></span>
                </div>

                <?php
                $hours = YATOON_Business_Hours::get_hours();
                $days  = array(
                    'mon' => 'Monday',    'tue' => 'Tuesday', 'wed' => 'Wednesday',
                    'thu' => 'Thursday',  'fri' => 'Friday',  'sat' => 'Saturday', 'sun' => 'Sunday',
                );
                $time_options = array();
                for ($h = 6; $h <= 22; $h++) {
                    foreach (array(0, 30) as $m) {
                        $t = sprintf('%02d:%02d', $h, $m);
                        $time_options[ $t ] = gmdate('g:i A', strtotime('2000-01-01 ' . $t));
                    }
                }
                foreach ($days as $key => $label):
                    $d = $hours[ $key ];
                ?>
                <div class="sbs-hours-row" style="display:flex;align-items:center;gap:16px;padding:14px 24px;border-bottom:1px solid #f3f4f6;flex-wrap:wrap;">
                    <!-- Toggle -->
                    <div style="width:110px;flex-shrink:0;">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                            <input type="checkbox" name="hours[<?php echo esc_attr( $key ); ?>][open]" value="1"
                                   class="sbs-day-toggle" data-day="<?php echo esc_html( $key ); ?>"
                                   <?php checked(!empty($d['open'])); ?>
                                   style="width:16px;height:16px;accent-color:#ec4899;">
                            <strong style="font-size:14px;color:#374151;min-width:70px;"><?php echo esc_html( $label ); ?></strong>
                        </label>
                    </div>

                    <!-- Time fields -->
                    <div class="sbs-day-times-<?php echo esc_attr( $key ); ?>" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;<?php echo empty($d['open']) ? 'opacity:.35;pointer-events:none;' : ''; ?>">
                        <select name="hours[<?php echo esc_attr( $key ); ?>][start]" style="padding:6px 10px;border:1.5px solid #e5e7eb;border-radius:6px;font-size:13px;">
                            <?php foreach ($time_options as $t=>$tl): ?>
                                <option value="<?php echo esc_attr( $t ); ?>" <?php selected($d['start']??'09:00',$t); ?>><?php echo esc_html( $tl ); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span style="font-size:13px;color:#9ca3af;">to</span>
                        <select name="hours[<?php echo esc_attr( $key ); ?>][end]" style="padding:6px 10px;border:1.5px solid #e5e7eb;border-radius:6px;font-size:13px;">
                            <?php foreach ($time_options as $t=>$tl): ?>
                                <option value="<?php echo esc_attr( $t ); ?>" <?php selected($d['end']??'18:00',$t); ?>><?php echo esc_html( $tl ); ?></option>
                            <?php endforeach; ?>
                        </select>

                        <span style="font-size:12px;color:#d1d5db;margin:0 4px;">|</span>

                        <span style="font-size:12px;color:#6b7280;"><?php esc_html_e( 'Break:', 'yatoon-booking-system' ); ?></span>
                        <select name="hours[<?php echo esc_attr( $key ); ?>][break_start]" style="padding:6px 10px;border:1.5px solid #e5e7eb;border-radius:6px;font-size:13px;">
                            <option value=""><?php esc_html_e( 'No break', 'yatoon-booking-system' ); ?></option>
                            <?php foreach ($time_options as $t=>$tl): ?>
                                <option value="<?php echo esc_attr( $t ); ?>" <?php selected($d['break_start']??'',$t); ?>><?php echo esc_html( $tl ); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <span style="font-size:12px;color:#9ca3af;"></span>
                        <select name="hours[<?php echo esc_attr( $key ); ?>][break_end]" style="padding:6px 10px;border:1.5px solid #e5e7eb;border-radius:6px;font-size:13px;">
                            <option value=""></option>
                            <?php foreach ($time_options as $t=>$tl): ?>
                                <option value="<?php echo esc_attr( $t ); ?>" <?php selected($d['break_end']??'',$t); ?>><?php echo esc_html( $tl ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <?php if (empty($d['open'])): ?>
                    <span style="font-size:13px;color:#9ca3af;font-style:italic;"><?php esc_html_e( 'Closed', 'yatoon-booking-system' ); ?></span>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>

            <div style="margin-top:20px;">
                <?php submit_button('Save Business Hours', 'primary', 'submit', false, array('style'=>'height:40px;padding:0 28px;font-size:15px;')); ?>
            </div>
        </div>
    </form>

    <script>
    jQuery(function($) {
        // Toggle day open/closed
        $('.sbs-day-toggle').on('change', function() {
            var day    = $(this).data('day');
            var $times = $('.sbs-day-times-' + day);
            if ($(this).is(':checked')) {
                $times.css({ opacity: '', 'pointer-events': '' });
                $(this).closest('.sbs-hours-row').find('.closed-label').remove();
            } else {
                $times.css({ opacity: '.35', 'pointer-events': 'none' });
            }
        });
    });
    </script>

<?php elseif ($active_tab === 'email') : ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('yatoon_save_email_settings'); ?>
        <input type="hidden" name="action" value="yatoon_save_email_settings">
        <input type="hidden" name="yatoon_return_tab" value="email">
        <div class="sbs-card">
            <h2><?php esc_html_e( 'Email Notifications', 'yatoon-booking-system' ); ?></h2>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Customer Confirmation', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_send_confirmation_email" value="1" <?php checked(get_option('yatoon_send_confirmation_email','1'),'1'); ?>> <?php esc_html_e( 'Send confirmation email to customer after booking', 'yatoon-booking-system' ); ?></label>
                    <p class="description"><?php esc_html_e( 'Square also sends its own confirmation disable to avoid duplicates.', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Admin Notification', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_email_notify_admin" value="1" <?php checked(get_option('yatoon_email_notify_admin','0'),'1'); ?>> <?php esc_html_e( 'Send new-booking alert to business email', 'yatoon-booking-system' ); ?></label></td>
                </tr>
                <tr>
                    <th><label for="yatoon_email_subject"><?php esc_html_e( 'Email Subject', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" name="yatoon_email_subject" id="yatoon_email_subject"
                               value="<?php echo esc_attr(get_option('yatoon_email_subject','Booking Confirmation {service_name}')); ?>" class="large-text">
                        <p class="description"><?php esc_html_e( 'Supports template variables below', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_email_template_style"><?php esc_html_e( 'Email Style', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <select name="yatoon_email_template_style" id="yatoon_email_template_style">
                            <option value="plain"    <?php selected(get_option('yatoon_email_template_style','plain'),'plain'); ?>><?php esc_html_e( 'Plain Text', 'yatoon-booking-system' ); ?></option>
                            <option value="modern"   <?php selected(get_option('yatoon_email_template_style','plain'),'modern'); ?>><?php esc_html_e( 'Modern (Light HTML)', 'yatoon-booking-system' ); ?></option>
                            <option value="minimal"  <?php selected(get_option('yatoon_email_template_style','plain'),'minimal'); ?>><?php esc_html_e( 'Minimal (Elegant)', 'yatoon-booking-system' ); ?></option>
                            <option value="branded"  <?php selected(get_option('yatoon_email_template_style','plain'),'branded'); ?>><?php esc_html_e( 'Branded (Dark)', 'yatoon-booking-system' ); ?></option>
                        </select>
                        <p class="description"><?php esc_html_e( 'Modern/Minimal/Branded use your primary color from Brand Settings', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_email_template"><?php esc_html_e( 'Email Template', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <textarea name="yatoon_email_template" id="yatoon_email_template" rows="18" class="large-text"><?php
                            echo esc_textarea(get_option('yatoon_email_template',
'Dear {customer_name},

Your booking has been confirmed!

Service:    {service_name}
Option:     {option_names}
Staff:      {staff_name}
Date:       {date}
Time:       {time}
Duration:   {duration} minutes
Price:      ${total_price}

PAYMENT: Please pay at the salon after your service. Thank you!

Notes: {notes}

If you need to reschedule or cancel, please contact us:
{business_phone}
 {business_email}

Add this appointment to your calendar:
{calendar_link}

Thank you for choosing {business_name}!

Best regards,
{business_name}'));
                        ?></textarea>
                        <div style="margin-top:12px;padding:14px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:8px;font-size:13px;line-height:2;">
                            <strong><?php esc_html_e( 'Available Variables:', 'yatoon-booking-system' ); ?></strong><br>
                            <code>{customer_name}</code> <code>{customer_first_name}</code> <code>{customer_email}</code> <code>{customer_phone}</code><br>
                            <code>{service_name}</code> <code>{option_names}</code> <code>{staff_name}</code> <code>{staff_first_name}</code><br>
                            <code>{date_time}</code> <code>{date}</code> <code>{time}</code> <code>{end_time}</code><br>
                            <code>{duration}</code> <code>{total_price}</code> <code>{notes}</code><br>
                            <code>{business_name}</code> <code>{business_phone}</code> <code>{business_email}</code><br>
                            <code>{manage_link}</code> <span style="color:#6b7280;font-size:11px;"><?php esc_html_e( 'customer self-service cancel/reschedule URL', 'yatoon-booking-system' ); ?></span><br>
                            <code>{calendar_link}</code> <span style="color:#6b7280;font-size:11px;"><?php esc_html_e( 'downloadable calendar file URL', 'yatoon-booking-system' ); ?></span>
                        </div>
                    </td>
                </tr>
            </table>
        </div>

        <!-- 
             CUSTOMER SELF-SERVICE Cancel & Reschedule
        -->
        <div class="sbs-card" style="border:2px solid #e5e7eb;margin-top:20px;">
            <h2 style="margin-bottom:4px;"><?php esc_html_e( 'Customer Self-Service (Cancel & Reschedule)', 'yatoon-booking-system' ); ?></h2>
            <p style="color:#6b7280;font-size:13px;margin:0 0 16px;">
                <?php esc_html_e( 'A secure link is automatically added to every confirmation email. Customers can cancel or reschedule without calling you.
                Create a WordPress page, add the shortcode', 'yatoon-booking-system' ); ?> <code><?php esc_html_e( '[yatoon_manage_booking]', 'yatoon-booking-system' ); ?></code>, <?php esc_html_e( 'then select it below.
                This page is for one-click email links; the Customer Portal above is for customers who want to look up all appointments.', 'yatoon-booking-system' ); ?>
            </p>
            <table class="form-table">
                <tr>
                    <th><label for="yatoon_manage_booking_page_id"><?php esc_html_e( 'Manage Booking Page', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <?php
                        $selected_page = intval(get_option('yatoon_manage_booking_page_id', 0));
// wp_dropdown_pages() escapes its own output; 'echo' => false + esc is not
                        // possible without re-escaping already-safe markup, so echo the
                        // core-generated <select> as-is via wp_kses to satisfy the sniff
                        // without weakening it.
                        echo wp_kses(
                            wp_dropdown_pages(array(
                                'name'              => 'yatoon_manage_booking_page_id',
                                'id'                => 'yatoon_manage_booking_page_id',
                                'show_option_none'  => esc_html__( 'Select a page', 'yatoon-booking-system' ),
                                'option_none_value' => '0',
                                'selected'          => $selected_page,
                                'class'             => 'regular-text',
                                'echo'              => false,
                            )),
                            array(
                                'select' => array( 'name' => true, 'id' => true, 'class' => true ),
                                'option' => array( 'value' => true, 'selected' => true, 'class' => true ),
                            )
                        );
                        ?>
                        <p class="description"><?php esc_html_e( 'Page must contain the shortcode', 'yatoon-booking-system' ); ?> <code><?php esc_html_e( '[yatoon_manage_booking]', 'yatoon-booking-system' ); ?></code>.</p>
                        <?php if ($selected_page): ?>
                            <p class="description">
                                <a href="<?php echo esc_url(get_permalink($selected_page)); ?>" target="_blank"><?php esc_html_e( 'Preview page', 'yatoon-booking-system' ); ?></a>
                            </p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_manage_token_days"><?php esc_html_e( 'Link Valid For', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="number" name="yatoon_manage_token_days" id="yatoon_manage_token_days"
                               value="<?php $token_days = intval(get_option('yatoon_manage_token_days', 7));
echo esc_attr( ( $token_days >= 1 && $token_days <= 30 ) ? $token_days : 7 ); ?>"
                               min="1" max="30" style="width:70px;"> days
                        <p class="description"><?php esc_html_e( 'After this many days the link expires. Default: 7 days.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label for="yatoon_manage_min_hours_before"><?php esc_html_e( 'Minimum Notice', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="number" name="yatoon_manage_min_hours_before" id="yatoon_manage_min_hours_before"
                               value="<?php echo intval(get_option('yatoon_manage_min_hours_before', 2)); ?>"
                               min="0" max="168" style="width:70px;"> <?php esc_html_e( 'hours before appointment', 'yatoon-booking-system' ); ?>
                        <p class="description"><?php esc_html_e( 'Customers cannot cancel/reschedule within this window. Set to 0 to allow changes up to appointment time.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Allow Reschedule', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_manage_allow_reschedule" value="1"
                                   <?php checked(get_option('yatoon_manage_allow_reschedule', '1'), '1'); ?>>
                            <?php esc_html_e( 'Let customers pick a new date/time themselves', 'yatoon-booking-system' ); ?>
                        </label>
                        <p class="description"><?php esc_html_e( 'When unchecked, only cancellation is available via the link.', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Admin Alerts', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label style="display:block;margin-bottom:6px;">
                            <input type="checkbox" name="yatoon_manage_notify_admin_cancel" value="1"
                                   <?php checked(get_option('yatoon_manage_notify_admin_cancel', '1'), '1'); ?>>
                            <?php esc_html_e( 'Email me when a customer cancels via link', 'yatoon-booking-system' ); ?>
                        </label>
                        <label>
                            <input type="checkbox" name="yatoon_manage_notify_admin_reschedule" value="1"
                                   <?php checked(get_option('yatoon_manage_notify_admin_reschedule', '1'), '1'); ?>>
                            <?php esc_html_e( 'Email me when a customer reschedules via link', 'yatoon-booking-system' ); ?>
                        </label>
                    </td>
                </tr>
            </table>
        </div>

        <?php submit_button('Save Email Settings'); ?>
    </form>

<?php elseif ($active_tab === 'sms') : ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('yatoon_save_sms_settings'); ?>
        <input type="hidden" name="action" value="yatoon_save_sms_settings">
        <input type="hidden" name="yatoon_return_tab" value="sms">
        <div class="sbs-card">
            <h2><?php esc_html_e( 'Twilio Credentials', 'yatoon-booking-system' ); ?></h2>
            <p><?php esc_html_e( 'Send SMS confirmations and reminders via Twilio.', 'yatoon-booking-system' ); ?> <a href="https://www.twilio.com" target="_blank"><?php esc_html_e( 'Get a free account', 'yatoon-booking-system' ); ?> </a></p>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Enable SMS', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_twilio_enabled" value="1" <?php checked(get_option('yatoon_twilio_enabled','0'),'1'); ?>> <?php esc_html_e( 'Enable Twilio SMS notifications', 'yatoon-booking-system' ); ?></label></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Account SID', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" name="yatoon_twilio_account_sid" value="<?php echo esc_attr(get_option('yatoon_twilio_account_sid')); ?>" class="regular-text" placeholder="<?php echo esc_attr__( 'ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx', 'yatoon-booking-system' ); ?>">
                    <p class="description"><?php esc_html_e( 'From', 'yatoon-booking-system' ); ?> <a href="https://console.twilio.com" target="_blank"><?php esc_html_e( 'Twilio Console', 'yatoon-booking-system' ); ?></a></p></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Auth Token', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="password" name="yatoon_twilio_auth_token" value="" class="regular-text" autocomplete="new-password"
                               placeholder="<?php echo esc_attr( yatoon_secret_placeholder( 'yatoon_twilio_auth_token' ) ); ?>">
                        <p class="description"><?php echo esc_html( yatoon_secret_saved_note( 'yatoon_twilio_auth_token' ) ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'From Number', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" name="yatoon_twilio_from_number" value="<?php echo esc_attr(get_option('yatoon_twilio_from_number')); ?>" class="regular-text" placeholder="+15551234567">
                    <p class="description"><?php esc_html_e( 'Your Twilio number (E.164 format)', 'yatoon-booking-system' ); ?></p></td>
                </tr>
            </table>
        </div>
        <div class="sbs-card">
            <h2><?php esc_html_e( 'Customer SMS', 'yatoon-booking-system' ); ?></h2>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Send to Customer', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_twilio_customer_sms" value="1" <?php checked(get_option('yatoon_twilio_customer_sms','1'),'1'); ?>> <?php esc_html_e( 'Send confirmation SMS to customer', 'yatoon-booking-system' ); ?></label></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Customer Template', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <textarea name="yatoon_twilio_customer_template" rows="4" class="large-text"><?php echo esc_textarea(get_option('yatoon_twilio_customer_template','Hi {customer_name}! Your {service_name} appointment with {staff_name} is confirmed for {date_time}. Price: ${total_price}. See you soon! {business_name}')); ?></textarea>
                        <p class="description"><?php esc_html_e( 'Keep under 160 chars. Variables:', 'yatoon-booking-system' ); ?> <code>{customer_name}</code> <code>{service_name}</code> <code>{staff_name}</code> <code>{date_time}</code> <code>{date}</code> <code>{time}</code> <code>{total_price}</code> <code>{business_name}</code> <code>{notes}</code></p>
                    </td>
                </tr>
            </table>
        </div>
        <div class="sbs-card">
            <h2><?php esc_html_e( 'Admin Alert SMS', 'yatoon-booking-system' ); ?></h2>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Send to Admin', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_twilio_admin_sms" value="1" <?php checked(get_option('yatoon_twilio_admin_sms','0'),'1'); ?>> <?php esc_html_e( 'Send new-booking alert to business', 'yatoon-booking-system' ); ?></label></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Admin Phone', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" name="yatoon_twilio_admin_number" value="<?php echo esc_attr(get_option('yatoon_twilio_admin_number')); ?>" class="regular-text" placeholder="+15559876543"></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Admin Template', 'yatoon-booking-system' ); ?></label></th>
                    <td><textarea name="yatoon_twilio_admin_template" rows="3" class="large-text"><?php echo esc_textarea(get_option('yatoon_twilio_admin_template','New Booking! {service_name} with {customer_name} ({customer_phone}) on {date_time}. Staff: {staff_name}.')); ?></textarea></td>
                </tr>
            </table>
        </div>
        <div class="sbs-card">
            <h2><?php esc_html_e( 'Reminder SMS', 'yatoon-booking-system' ); ?></h2>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Send Reminders', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_twilio_reminder_sms" value="1" <?php checked(get_option('yatoon_twilio_reminder_sms','0'),'1'); ?>> <?php esc_html_e( 'Send reminder SMS 24h before appointment', 'yatoon-booking-system' ); ?></label></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Reminder Template', 'yatoon-booking-system' ); ?></label></th>
                    <td><textarea name="yatoon_twilio_reminder_template" rows="3" class="large-text"><?php echo esc_textarea(get_option('yatoon_twilio_reminder_template','Hi {customer_name}! Reminder: {service_name} tomorrow at {time} with {staff_name}. Reply STOP to unsubscribe.')); ?></textarea></td>
                </tr>
            </table>
        </div>
        <div class="sbs-card" id="yatoon-whatsapp-cloud-api">
            <h2><?php esc_html_e( 'WhatsApp Cloud API', 'yatoon-booking-system' ); ?></h2>
            <p><?php esc_html_e( 'Send transactional WhatsApp notifications with approved Meta templates. Create and approve the template names in WhatsApp Manager first, and only message customers who have opted in.', 'yatoon-booking-system' ); ?> <a href="https://developers.facebook.com/docs/whatsapp/cloud-api/get-started" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Meta setup guide', 'yatoon-booking-system' ); ?></a></p>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Enable WhatsApp', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_whatsapp_cloud_enabled" value="1" <?php checked(get_option('yatoon_whatsapp_cloud_enabled','0'),'1'); ?>> <?php esc_html_e( 'Enable Meta WhatsApp Cloud API notifications', 'yatoon-booking-system' ); ?></label></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Phone Number ID', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" name="yatoon_whatsapp_phone_number_id" value="<?php echo esc_attr(get_option('yatoon_whatsapp_phone_number_id')); ?>" class="regular-text" inputmode="numeric" placeholder="123456789012345">
                    <p class="description"><?php esc_html_e( 'The Phone Number ID shown in Meta App Dashboard → WhatsApp → API Setup; this is not the visible phone number.', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Access Token', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="password" name="yatoon_whatsapp_access_token" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( yatoon_secret_placeholder( 'yatoon_whatsapp_access_token' ) ); ?>">
                    <p class="description"><?php echo esc_html( yatoon_secret_saved_note( 'yatoon_whatsapp_access_token' ) ); ?> Use a permanent System User token with <code>whatsapp_business_messaging</code>.</p></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Graph API version', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" name="yatoon_whatsapp_api_version" value="<?php echo esc_attr(get_option('yatoon_whatsapp_api_version','v25.0')); ?>" class="small-text" placeholder="v25.0"></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Template language', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" name="yatoon_whatsapp_language" value="<?php echo esc_attr(get_option('yatoon_whatsapp_language','en_US')); ?>" class="small-text" placeholder="en_US">
                    <p class="description"><?php esc_html_e( 'Must exactly match the approved template language, for example', 'yatoon-booking-system' ); ?> <code>en_US</code>, <code>es</code>, or <code>zh_CN</code>.</p></td>
                </tr>
            </table>
        </div>
        <div class="sbs-card">
            <h2><?php esc_html_e( 'WhatsApp transactional templates', 'yatoon-booking-system' ); ?></h2>
            <p><?php esc_html_e( 'Template variables are positional. Create each Meta template with the body parameters in the order shown below.', 'yatoon-booking-system' ); ?></p>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Booking confirmation', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_whatsapp_customer_confirmation" value="1" <?php checked(get_option('yatoon_whatsapp_customer_confirmation','0'),'1'); ?>> <?php esc_html_e( 'Send after a booking is confirmed', 'yatoon-booking-system' ); ?></label><br>
                    <input type="text" name="yatoon_whatsapp_confirmation_template" value="<?php echo esc_attr(get_option('yatoon_whatsapp_confirmation_template','yatoon_booking_confirmation')); ?>" class="regular-text" placeholder="yatoon_booking_confirmation">
                    <p class="description"><code>{{1}}</code> <?php esc_html_e( 'customer ·', 'yatoon-booking-system' ); ?> <code>{{2}}</code> <?php esc_html_e( 'service ·', 'yatoon-booking-system' ); ?> <code>{{3}}</code> <?php esc_html_e( 'staff ·', 'yatoon-booking-system' ); ?> <code>{{4}}</code> <?php esc_html_e( 'date/time ·', 'yatoon-booking-system' ); ?> <code>{{5}}</code> <?php esc_html_e( 'total ·', 'yatoon-booking-system' ); ?> <code>{{6}}</code> <?php esc_html_e( 'business ·', 'yatoon-booking-system' ); ?> <code>{{7}}</code> <?php esc_html_e( 'manage link', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Admin new-booking alert', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_whatsapp_admin_alert" value="1" <?php checked(get_option('yatoon_whatsapp_admin_alert','0'),'1'); ?>> <?php esc_html_e( 'Send to the business', 'yatoon-booking-system' ); ?></label><br>
                    <input type="text" name="yatoon_whatsapp_admin_number" value="<?php echo esc_attr(get_option('yatoon_whatsapp_admin_number')); ?>" class="regular-text" placeholder="+15559876543">
                    <input type="text" name="yatoon_whatsapp_admin_template" value="<?php echo esc_attr(get_option('yatoon_whatsapp_admin_template','yatoon_admin_new_booking')); ?>" class="regular-text" placeholder="yatoon_admin_new_booking">
                    <p class="description"><code>{{1}}</code> <?php esc_html_e( 'business ·', 'yatoon-booking-system' ); ?> <code>{{2}}</code> <?php esc_html_e( 'customer ·', 'yatoon-booking-system' ); ?> <code>{{3}}</code> <?php esc_html_e( 'customer phone ·', 'yatoon-booking-system' ); ?> <code>{{4}}</code> <?php esc_html_e( 'service ·', 'yatoon-booking-system' ); ?> <code>{{5}}</code> <?php esc_html_e( 'staff ·', 'yatoon-booking-system' ); ?> <code>{{6}}</code> <?php esc_html_e( 'date/time', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Appointment reminder', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_whatsapp_reminder_enabled" value="1" <?php checked(get_option('yatoon_whatsapp_reminder_enabled','0'),'1'); ?>> <?php esc_html_e( 'Send with the scheduled reminder job', 'yatoon-booking-system' ); ?></label><br>
                    <input type="text" name="yatoon_whatsapp_reminder_template" value="<?php echo esc_attr(get_option('yatoon_whatsapp_reminder_template','yatoon_booking_reminder')); ?>" class="regular-text" placeholder="yatoon_booking_reminder">
                    <p class="description"><code>{{1}}</code> <?php esc_html_e( 'customer ·', 'yatoon-booking-system' ); ?> <code>{{2}}</code> <?php esc_html_e( 'service ·', 'yatoon-booking-system' ); ?> <code>{{3}}</code> <?php esc_html_e( 'staff ·', 'yatoon-booking-system' ); ?> <code>{{4}}</code> <?php esc_html_e( 'date/time ·', 'yatoon-booking-system' ); ?> <code>{{5}}</code> <?php esc_html_e( 'business ·', 'yatoon-booking-system' ); ?> <code>{{6}}</code> <?php esc_html_e( 'manage link', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Cancellation and reschedule', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_whatsapp_customer_updates" value="1" <?php checked(get_option('yatoon_whatsapp_customer_updates','0'),'1'); ?>> <?php esc_html_e( 'Send customer booking updates', 'yatoon-booking-system' ); ?></label><br>
                    <input type="text" name="yatoon_whatsapp_cancel_template" value="<?php echo esc_attr(get_option('yatoon_whatsapp_cancel_template','yatoon_booking_cancelled')); ?>" class="regular-text" placeholder="yatoon_booking_cancelled">
                    <p class="description"><?php esc_html_e( 'Cancellation: customer, service, date/time, business.', 'yatoon-booking-system' ); ?></p>
                    <input type="text" name="yatoon_whatsapp_reschedule_template" value="<?php echo esc_attr(get_option('yatoon_whatsapp_reschedule_template','yatoon_booking_rescheduled')); ?>" class="regular-text" placeholder="yatoon_booking_rescheduled">
                    <p class="description"><?php esc_html_e( 'Reschedule: customer, service, staff, new date/time, business.', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Test template', 'yatoon-booking-system' ); ?></th>
                    <td><input type="text" name="yatoon_whatsapp_test_template" value="<?php echo esc_attr(get_option('yatoon_whatsapp_test_template','hello_world')); ?>" class="regular-text" placeholder="hello_world">
                    <p class="description"><?php esc_html_e( 'An approved template with no body variables. Meta test accounts normally include', 'yatoon-booking-system' ); ?> <code>hello_world</code>.</p></td>
                </tr>
            </table>
        </div>
        <?php submit_button('Save Messaging Settings'); ?>
    </form>
    <div class="sbs-card" style="margin-top:20px;">
        <h2><?php esc_html_e( 'Test SMS', 'yatoon-booking-system' ); ?></h2>
        <table class="form-table">
            <tr>
                <th><label><?php esc_html_e( 'Test Phone Number', 'yatoon-booking-system' ); ?></label></th>
                <td>
                    <input type="text" id="sbs-twilio-test-phone" class="regular-text" placeholder="+15551234567">
                    <button type="button" id="sbs-twilio-test-btn" class="button button-secondary" style="margin-left:8px;"><?php esc_html_e( 'Send Test SMS', 'yatoon-booking-system' ); ?></button>
                    <span id="sbs-twilio-test-result" style="margin-left:8px;"></span>
                </td>
            </tr>
        </table>
    </div>
    <div class="sbs-card" style="margin-top:20px;">
        <h2><?php esc_html_e( 'SMS Send Log', 'yatoon-booking-system' ); ?></h2>
        <?php $twilio_logs = get_option('yatoon_twilio_logs', array()); ?>
        <?php if (empty($twilio_logs) || !is_array($twilio_logs)) : ?>
            <p style="color:#6b7280;"><?php esc_html_e( 'No SMS attempts logged yet.', 'yatoon-booking-system' ); ?></p>
        <?php else : ?>
            <table class="widefat striped">
                <thead><tr><th><?php esc_html_e( 'Time', 'yatoon-booking-system' ); ?></th><th>To</th><th><?php esc_html_e( 'Status', 'yatoon-booking-system' ); ?></th><th><?php esc_html_e( 'Message', 'yatoon-booking-system' ); ?></th><th><?php esc_html_e( 'Detail', 'yatoon-booking-system' ); ?></th></tr></thead>
                <tbody>
                    <?php foreach (array_slice($twilio_logs, 0, 10) as $log) : ?>
                        <tr>
                            <td><?php echo esc_html($log['time'] ?? ''); ?></td>
                            <td><?php echo esc_html($log['to'] ?? ''); ?></td>
                            <td><?php echo !empty($log['success']) ? '<span style="color:#15803d;font-weight:700;">Sent</span>' : '<span style="color:#b91c1c;font-weight:700;">Failed</span>'; ?></td>
                            <td><?php echo esc_html($log['message'] ?? ''); ?></td>
                            <td><?php echo esc_html($log['detail'] ?? ''); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
    <div class="sbs-card" style="margin-top:20px;">
        <h2><?php esc_html_e( 'Test WhatsApp', 'yatoon-booking-system' ); ?></h2>
        <p><?php esc_html_e( 'Save the credentials and test-template name above before sending.', 'yatoon-booking-system' ); ?></p>
        <input type="text" id="yatoon-whatsapp-test-phone" class="regular-text" placeholder="+15551234567">
        <button type="button" id="yatoon-whatsapp-test-btn" class="button button-secondary"><?php esc_html_e( 'Send Test WhatsApp', 'yatoon-booking-system' ); ?></button>
        <span id="yatoon-whatsapp-test-result" style="margin-left:8px;"></span>
    </div>
    <div class="sbs-card" style="margin-top:20px;">
        <h2><?php esc_html_e( 'WhatsApp Send Log', 'yatoon-booking-system' ); ?></h2>
        <?php $whatsapp_logs = get_option('yatoon_whatsapp_logs', array()); ?>
        <?php if (empty($whatsapp_logs) || !is_array($whatsapp_logs)) : ?>
            <p style="color:#6b7280;"><?php esc_html_e( 'No WhatsApp attempts logged yet.', 'yatoon-booking-system' ); ?></p>
        <?php else : ?>
            <table class="widefat striped">
                <thead><tr><th><?php esc_html_e( 'Time', 'yatoon-booking-system' ); ?></th><th>To</th><th><?php esc_html_e( 'Status', 'yatoon-booking-system' ); ?></th><th><?php esc_html_e( 'Template', 'yatoon-booking-system' ); ?></th><th><?php esc_html_e( 'Detail', 'yatoon-booking-system' ); ?></th></tr></thead>
                <tbody><?php foreach (array_slice($whatsapp_logs, 0, 10) as $log) : ?><tr>
                    <td><?php echo esc_html($log['time'] ?? ''); ?></td>
                    <td><?php echo esc_html($log['to'] ?? ''); ?></td>
                    <td><?php echo !empty($log['success']) ? '<span style="color:#15803d;font-weight:700;">Accepted</span>' : '<span style="color:#b91c1c;font-weight:700;">Failed</span>'; ?></td>
                    <td><?php echo esc_html($log['template'] ?? ''); ?></td>
                    <td><?php echo esc_html($log['detail'] ?? ''); ?></td>
                </tr><?php endforeach; ?></tbody>
            </table>
        <?php endif; ?>
    </div>

<?php elseif ($active_tab === 'calendar') : ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('yatoon_save_calendar_settings'); ?>
        <input type="hidden" name="action" value="yatoon_save_calendar_settings">
        <input type="hidden" name="yatoon_return_tab" value="calendar">
        <div class="sbs-card">
            <h2><?php esc_html_e( 'Google Calendar Integration', 'yatoon-booking-system' ); ?></h2>
            <p><?php esc_html_e( 'Automatically add bookings to your Google Calendar.', 'yatoon-booking-system' ); ?></p>
            <?php if (YATOON_Google_Calendar::is_enabled()) : ?>
                <div class="notice notice-success inline" style="margin:0 0 16px;"><p style="margin:0;"><?php esc_html_e( 'Google Calendar is', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'connected and active', 'yatoon-booking-system' ); ?></strong>.</p></div>
            <?php endif; ?>
            <table class="form-table">
                <tr>
                    <th><?php esc_html_e( 'Enable', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_google_cal_enabled" value="1" <?php checked(get_option('yatoon_google_cal_enabled','0'),'1'); ?>> <?php esc_html_e( 'Sync bookings to Google Calendar', 'yatoon-booking-system' ); ?></label></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Client ID', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" name="yatoon_google_cal_client_id" value="<?php echo esc_attr(get_option('yatoon_google_cal_client_id')); ?>" class="large-text" placeholder="<?php echo esc_attr__( 'xxxxx.apps.googleusercontent.com', 'yatoon-booking-system' ); ?>">
                        <p class="description"><?php esc_html_e( 'From', 'yatoon-booking-system' ); ?> <a href="https://console.cloud.google.com/apis/credentials" target="_blank"><?php esc_html_e( 'Google Cloud Console Credentials', 'yatoon-booking-system' ); ?></a>. <?php esc_html_e( 'Set redirect URI:', 'yatoon-booking-system' ); ?> <code><?php echo esc_html( admin_url('admin-ajax.php?action=yatoon_google_cal_callback') ); ?></code></p>
                    </td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Client Secret', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="password" name="yatoon_google_cal_client_secret" value="" class="regular-text" autocomplete="new-password"
                               placeholder="<?php echo esc_attr( yatoon_secret_placeholder( 'yatoon_google_cal_client_secret' ) ); ?>">
                        <p class="description"><?php echo esc_html( yatoon_secret_saved_note( 'yatoon_google_cal_client_secret' ) ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Calendar ID', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="text" name="yatoon_google_cal_calendar_id" value="<?php echo esc_attr(get_option('yatoon_google_cal_calendar_id','primary')); ?>" class="regular-text" placeholder="primary">
                        <p class="description"><?php esc_html_e( 'Use', 'yatoon-booking-system' ); ?> <code>primary</code> <?php esc_html_e( 'for default, or paste a specific Calendar ID', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Send Customer Invites', 'yatoon-booking-system' ); ?></th>
                    <td><label><input type="checkbox" name="yatoon_google_cal_send_invites" value="1" <?php checked(get_option('yatoon_google_cal_send_invites','0'),'1'); ?>> <?php esc_html_e( 'Add customer as attendee (they\'ll receive a Google Calendar invite)', 'yatoon-booking-system' ); ?></label></td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Two-Way Sync', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <label>
                            <input type="checkbox" name="yatoon_google_cal_two_way" value="1" <?php checked( get_option( 'yatoon_google_cal_two_way', '0' ), '1' ); ?>>
                            <?php esc_html_e( 'Block booking slots that are already busy in Google Calendar', 'yatoon-booking-system' ); ?>
                        </label>
                        <p class="description">
                            <?php esc_html_e( 'Without this, sync is one-way: Yatoon writes appointments into Google Calendar but cannot see anything else there. A staff member who blocks out personal time in their own calendar would still be offered to customers for that slot.', 'yatoon-booking-system' ); ?>
                            <br>
                            <?php esc_html_e( 'Only busy/free times are read - never the titles or details of private events.', 'yatoon-booking-system' ); ?>
                        </p>
                        <label style="display:block;margin-top:8px;">
                            <input type="checkbox" name="yatoon_google_cal_two_way_shared" value="1" <?php checked( get_option( 'yatoon_google_cal_two_way_shared', '0' ), '1' ); ?>>
                            <?php esc_html_e( 'Staff without their own calendar below fall back to the shop Calendar ID above', 'yatoon-booking-system' ); ?>
                        </label>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Staff Calendars', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <?php
                        global $wpdb;
                        $yatoon_cal_staff = $wpdb->get_results( "SELECT id, name FROM {$wpdb->prefix}yatoon_staff WHERE is_active = 1 ORDER BY sort_order ASC, name ASC" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                        $yatoon_cal_map   = (array) get_option( 'yatoon_google_cal_staff_map', array() );
                        if ( empty( $yatoon_cal_staff ) ) :
                            ?>
                            <p class="description"><?php esc_html_e( 'No active staff yet.', 'yatoon-booking-system' ); ?></p>
                        <?php else : ?>
                            <table class="widefat striped" style="max-width:640px;">
                                <thead><tr>
                                    <th style="width:35%;"><?php esc_html_e( 'Staff', 'yatoon-booking-system' ); ?></th>
                                    <th><?php esc_html_e( 'Google Calendar ID', 'yatoon-booking-system' ); ?></th>
                                </tr></thead>
                                <tbody>
                                <?php foreach ( $yatoon_cal_staff as $yatoon_cal_member ) : ?>
                                    <tr>
                                        <td><?php echo esc_html( $yatoon_cal_member->name ); ?></td>
                                        <td>
                                            <input type="text"
                                                   name="yatoon_google_cal_staff_map[<?php echo esc_attr( $yatoon_cal_member->id ); ?>]"
                                                   value="<?php echo esc_attr( $yatoon_cal_map[ $yatoon_cal_member->id ] ?? '' ); ?>"
                                                   class="regular-text"
                                                   placeholder="<?php echo esc_attr__( 'stylist@example.com', 'yatoon-booking-system' ); ?>">
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <p class="description">
                                <?php esc_html_e( 'Usually the staff member\'s Google account email. They must share their calendar with the connected account (Settings > Share with specific people > See only free/busy is enough).', 'yatoon-booking-system' ); ?>
                                <?php esc_html_e( 'Leave blank to skip external checks for that person.', 'yatoon-booking-system' ); ?>
                            </p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e( 'Auth Status', 'yatoon-booking-system' ); ?></th>
                    <td>
                        <?php if (!empty(YATOON_Crypto::get_option('yatoon_google_cal_refresh_token'))) : ?>
                            <span style="color:#10b981;font-weight:600;"><?php esc_html_e( 'Authorized', 'yatoon-booking-system' ); ?></span>
                            <input type="hidden" name="yatoon_google_cal_refresh_token" value="">
                        <?php else : ?>
                            <span style="color:#dc2626;"><?php esc_html_e( 'Not connected yet save credentials then click "Connect"', 'yatoon-booking-system' ); ?></span>
                            <input type="hidden" name="yatoon_google_cal_refresh_token" value="">
                        <?php endif; ?>
                    </td>
                </tr>
            </table>
            <?php submit_button('Save Calendar Settings'); ?>
        </div>
    </form>
    <?php if (!empty(get_option('yatoon_google_cal_client_id'))) : ?>
    <div class="sbs-card" style="margin-top:20px;">
        <h2><?php esc_html_e( 'Connect / Re-authorize', 'yatoon-booking-system' ); ?></h2>
        <a href="<?php echo esc_url(YATOON_Google_Calendar::get_auth_url()); ?>"
           class="button button-primary" style="font-size:14px;padding:6px 18px;">
            <?php echo empty(YATOON_Crypto::get_option('yatoon_google_cal_refresh_token')) ? 'Connect Google Calendar' : 'Re-authorize'; ?>
        </a>
    </div>
    <?php endif; ?>
    <div class="sbs-card" style="margin-top:20px;background:#fffbeb;border-left:4px solid #f59e0b;">
        <h3 style="color:#92400e;margin-top:0;"><?php esc_html_e( 'Setup Guide', 'yatoon-booking-system' ); ?></h3>
        <ol style="line-height:2;">
            <li><a href="https://console.cloud.google.com" target="_blank"><?php esc_html_e( 'Google Cloud Console', 'yatoon-booking-system' ); ?></a> <?php esc_html_e( 'create a project', 'yatoon-booking-system' ); ?></li>
            <li><?php esc_html_e( 'Enable the', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'Google Calendar API', 'yatoon-booking-system' ); ?></strong></li>
            <li><?php esc_html_e( 'Credentials Create', 'yatoon-booking-system' ); ?> <strong><?php esc_html_e( 'OAuth 2.0 Client ID', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( '(Web application)', 'yatoon-booking-system' ); ?></li>
            <li><?php esc_html_e( 'Authorized Redirect URI:', 'yatoon-booking-system' ); ?> <code><?php echo esc_url( admin_url( 'admin-ajax.php?action=yatoon_google_cal_callback' ) ); ?></code></li>
            <li><?php esc_html_e( 'Paste Client ID &amp; Secret above Save Connect', 'yatoon-booking-system' ); ?></li>
        </ol>
    </div>

<?php elseif ($active_tab === 'integrations') : ?>
    <?php
    $yatoon_virtual_services = $wpdb->get_results("SELECT id, name FROM {$wpdb->prefix}yatoon_services WHERE is_active=1 ORDER BY sort_order ASC, name ASC");
    $yatoon_zoom_services = array_map('absint', (array) get_option('yatoon_zoom_service_ids', array()));
    $yatoon_meet_services = array_map('absint', (array) get_option('yatoon_google_meet_service_ids', array()));
    $yatoon_webhook_events = (array) get_option('yatoon_webhook_events', array('booking.created','booking.cancelled','booking.rescheduled','booking.no_show'));
    ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('yatoon_save_integrations_settings'); ?>
        <input type="hidden" name="action" value="yatoon_save_integrations_settings">
        <input type="hidden" name="yatoon_return_tab" value="integrations">

        <div class="sbs-card">
            <h2><?php esc_html_e( 'WooCommerce Checkout', 'yatoon-booking-system' ); ?></h2>
            <p><?php esc_html_e( 'Optional bridge only. WooCommerce is not bundled and Yatoon keeps using its native gateways unless you select it below.', 'yatoon-booking-system' ); ?></p>
            <?php if (!class_exists('WooCommerce')) : ?><div class="notice notice-info inline"><p><?php esc_html_e( 'WooCommerce is not installed or active. Saving these settings is safe; the bridge will remain dormant.', 'yatoon-booking-system' ); ?></p></div><?php endif; ?>
            <table class="form-table">
                <tr><th><?php esc_html_e( 'Enable bridge', 'yatoon-booking-system' ); ?></th><td><label><input type="checkbox" name="yatoon_woocommerce_enabled" value="1" <?php checked(get_option('yatoon_woocommerce_enabled','0'),'1'); ?>> <?php esc_html_e( 'Allow Yatoon appointments to create payable WooCommerce orders', 'yatoon-booking-system' ); ?></label></td></tr>
                <tr><th><?php esc_html_e( 'Online checkout gateway', 'yatoon-booking-system' ); ?></th><td><select name="yatoon_deposit_gateway">
                    <option value="stripe" <?php selected(get_option('yatoon_deposit_gateway','stripe'),'stripe'); ?>><?php esc_html_e( 'Stripe', 'yatoon-booking-system' ); ?></option>
                    <option value="paypal" <?php selected(get_option('yatoon_deposit_gateway','stripe'),'paypal'); ?>><?php esc_html_e( 'PayPal', 'yatoon-booking-system' ); ?></option>
                    <option value="woocommerce" <?php selected(get_option('yatoon_deposit_gateway','stripe'),'woocommerce'); ?>><?php esc_html_e( 'WooCommerce checkout', 'yatoon-booking-system' ); ?></option>
                </select><p class="description"><strong><?php esc_html_e( 'Choose one:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'WooCommerce checkout is mutually exclusive with Yatoon\'s native Square, Stripe and PayPal checkout for a booking. When selected, the appointment remains Pending until its WooCommerce order is paid.', 'yatoon-booking-system' ); ?></p></td></tr>
                <tr><th><?php esc_html_e( 'Unpaid hold timeout', 'yatoon-booking-system' ); ?></th><td><input type="number" name="yatoon_woocommerce_hold_minutes" value="<?php echo esc_attr(get_option('yatoon_woocommerce_hold_minutes',30)); ?>" min="5" max="120" step="5" style="width:90px;"> minutes<p class="description"><?php esc_html_e( 'Default 30. Unpaid Pending/Failed WooCommerce checkouts are cancelled after this time so abandoned carts release the staff slot. On-hold offline-payment orders are not expired automatically.', 'yatoon-booking-system' ); ?></p></td></tr>
                <tr><th><?php esc_html_e( 'Payment-link email', 'yatoon-booking-system' ); ?></th><td><label><input type="checkbox" name="yatoon_woocommerce_email_payment_link" value="1" <?php checked(get_option('yatoon_woocommerce_email_payment_link','1'),'1'); ?>> <?php esc_html_e( 'Send WooCommerce\'s Customer invoice / order details email with the secure pay-for-order link', 'yatoon-booking-system' ); ?></label><p class="description"><?php esc_html_e( 'Recommended. Customers can resume payment after closing Yatoon\'s confirmation page. The email design and delivery settings come from WooCommerce.', 'yatoon-booking-system' ); ?></p></td></tr>
            </table>
        </div>

        <div class="sbs-card" style="margin-top:20px;">
            <h2><?php esc_html_e( 'Webhook Automation — Zapier, Make, n8n', 'yatoon-booking-system' ); ?></h2>
            <p><?php esc_html_e( 'Send signed JSON events asynchronously. The receiving app can verify', 'yatoon-booking-system' ); ?> <code><?php esc_html_e( 'X-Yatoon-Signature', 'yatoon-booking-system' ); ?></code> <?php esc_html_e( 'using HMAC-SHA256 over', 'yatoon-booking-system' ); ?> <code><?php esc_html_e( 'timestamp.body', 'yatoon-booking-system' ); ?></code>.</p>
            <table class="form-table">
                <tr><th><?php esc_html_e( 'Enable', 'yatoon-booking-system' ); ?></th><td><label><input type="checkbox" name="yatoon_webhooks_enabled" value="1" <?php checked(get_option('yatoon_webhooks_enabled','0'),'1'); ?>> <?php esc_html_e( 'Send outbound webhooks', 'yatoon-booking-system' ); ?></label></td></tr>
                <tr><th><?php esc_html_e( 'HTTPS endpoint', 'yatoon-booking-system' ); ?></th><td><input type="url" name="yatoon_webhook_url" value="<?php echo esc_attr(get_option('yatoon_webhook_url','')); ?>" class="large-text" placeholder="https://hooks.zapier.com/hooks/catch/..."><p class="description"><?php esc_html_e( 'Redirects and private/local network targets are rejected.', 'yatoon-booking-system' ); ?></p></td></tr>
                <tr><th><?php esc_html_e( 'Signing secret', 'yatoon-booking-system' ); ?></th><td><input type="password" name="yatoon_webhook_secret" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr(yatoon_secret_placeholder('yatoon_webhook_secret','Generate a long random secret')); ?>"><p class="description"><?php echo esc_html(yatoon_secret_saved_note('yatoon_webhook_secret')); ?></p></td></tr>
                <tr><th><?php esc_html_e( 'Events', 'yatoon-booking-system' ); ?></th><td><?php foreach (array('booking.created','booking.cancelled','booking.rescheduled','booking.no_show') as $event) : ?><label style="display:block;margin:5px 0;"><input type="checkbox" name="yatoon_webhook_events[]" value="<?php echo esc_attr($event); ?>" <?php checked(in_array($event,$yatoon_webhook_events,true)); ?>> <?php echo esc_html($event); ?></label><?php endforeach; ?></td></tr>
                <tr><th><?php esc_html_e( 'Customer data', 'yatoon-booking-system' ); ?></th><td><label><input type="checkbox" name="yatoon_webhook_include_customer" value="1" <?php checked(get_option('yatoon_webhook_include_customer','0'),'1'); ?>> <?php esc_html_e( 'Include customer name, email and phone', 'yatoon-booking-system' ); ?></label><p class="description"><?php esc_html_e( 'Off by default. Enable only when your destination and privacy notice permit transferring customer data.', 'yatoon-booking-system' ); ?></p></td></tr>
                <tr><th><?php esc_html_e( 'Connection test', 'yatoon-booking-system' ); ?></th><td><button type="button" class="button" id="yatoon-webhook-test"><?php esc_html_e( 'Send test webhook', 'yatoon-booking-system' ); ?></button> <span id="yatoon-webhook-test-status" role="status" aria-live="polite"></span><p class="description"><?php esc_html_e( 'Save and enable the integration first. The test uses the latest booking without changing it.', 'yatoon-booking-system' ); ?></p></td></tr>
            </table>
        </div>

        <div class="sbs-card" style="margin-top:20px;">
            <h2><?php esc_html_e( 'Zoom Meetings', 'yatoon-booking-system' ); ?></h2>
            <p><?php esc_html_e( 'Uses a Zoom Server-to-Server OAuth app. Add the meeting write scope and enter the host user email or Zoom user ID.', 'yatoon-booking-system' ); ?></p>
            <table class="form-table">
                <tr><th><?php esc_html_e( 'Enable', 'yatoon-booking-system' ); ?></th><td><label><input type="checkbox" name="yatoon_zoom_enabled" value="1" <?php checked(get_option('yatoon_zoom_enabled','0'),'1'); ?>> <?php esc_html_e( 'Create Zoom meetings for selected services', 'yatoon-booking-system' ); ?></label></td></tr>
                <tr><th><?php esc_html_e( 'Account ID', 'yatoon-booking-system' ); ?></th><td><input type="text" name="yatoon_zoom_account_id" value="<?php echo esc_attr(get_option('yatoon_zoom_account_id','')); ?>" class="regular-text"></td></tr>
                <tr><th><?php esc_html_e( 'Client ID', 'yatoon-booking-system' ); ?></th><td><input type="text" name="yatoon_zoom_client_id" value="<?php echo esc_attr(get_option('yatoon_zoom_client_id','')); ?>" class="regular-text"></td></tr>
                <tr><th><?php esc_html_e( 'Client Secret', 'yatoon-booking-system' ); ?></th><td><input type="password" name="yatoon_zoom_client_secret" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr(yatoon_secret_placeholder('yatoon_zoom_client_secret')); ?>"><p class="description"><?php echo esc_html(yatoon_secret_saved_note('yatoon_zoom_client_secret')); ?></p></td></tr>
                <tr><th><?php esc_html_e( 'Host user', 'yatoon-booking-system' ); ?></th><td><input type="text" name="yatoon_zoom_host_user" value="<?php echo esc_attr(get_option('yatoon_zoom_host_user','')); ?>" class="regular-text" placeholder="<?php echo esc_attr__( 'host@example.com', 'yatoon-booking-system' ); ?>"></td></tr>
                <tr><th><?php esc_html_e( 'Services', 'yatoon-booking-system' ); ?></th><td><?php foreach ($yatoon_virtual_services as $svc) : ?><label style="display:block;margin:5px 0;"><input type="checkbox" name="yatoon_zoom_service_ids[]" value="<?php echo esc_attr($svc->id); ?>" <?php checked(in_array((int) $svc->id,$yatoon_zoom_services,true)); ?>> <?php echo esc_html($svc->name); ?></label><?php endforeach; ?></td></tr>
                <tr><th><?php esc_html_e( 'Customer email', 'yatoon-booking-system' ); ?></th><td><label><input type="checkbox" name="yatoon_zoom_email_link" value="1" <?php checked(get_option('yatoon_zoom_email_link','1'),'1'); ?>> <?php esc_html_e( 'Email the join link after meeting creation', 'yatoon-booking-system' ); ?></label></td></tr>
            </table>
        </div>

        <div class="sbs-card" style="margin-top:20px;">
            <h2><?php esc_html_e( 'Google Meet', 'yatoon-booking-system' ); ?></h2>
            <p>Reuses the connected Google Calendar account above and creates a unique Meet conference on each selected appointment event. If the same service is selected for both Zoom and Meet, Zoom takes priority so customers receive one meeting link.</p>
            <table class="form-table">
                <tr><th><?php esc_html_e( 'Enable', 'yatoon-booking-system' ); ?></th><td><label><input type="checkbox" name="yatoon_google_meet_enabled" value="1" <?php checked(get_option('yatoon_google_meet_enabled','0'),'1'); ?>> <?php esc_html_e( 'Add Google Meet to selected services', 'yatoon-booking-system' ); ?></label></td></tr>
                <tr><th><?php esc_html_e( 'Services', 'yatoon-booking-system' ); ?></th><td><?php foreach ($yatoon_virtual_services as $svc) : ?><label style="display:block;margin:5px 0;"><input type="checkbox" name="yatoon_google_meet_service_ids[]" value="<?php echo esc_attr($svc->id); ?>" <?php checked(in_array((int) $svc->id,$yatoon_meet_services,true)); ?>> <?php echo esc_html($svc->name); ?></label><?php endforeach; ?></td></tr>
                <tr><th><?php esc_html_e( 'Customer email', 'yatoon-booking-system' ); ?></th><td><label><input type="checkbox" name="yatoon_google_meet_email_link" value="1" <?php checked(get_option('yatoon_google_meet_email_link','1'),'1'); ?>> <?php esc_html_e( 'Email the Meet link when Google finishes creating it', 'yatoon-booking-system' ); ?></label></td></tr>
            </table>
        </div>
        <?php submit_button('Save Integration Settings'); ?>
    </form>

<?php elseif ($active_tab === 'colors') : ?>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('yatoon_save_brand_settings'); ?>
        <input type="hidden" name="action" value="yatoon_save_brand_settings">
        <input type="hidden" name="yatoon_return_tab" value="colors">
        <div class="sbs-card">
            <h2><?php esc_html_e( 'Business Identity', 'yatoon-booking-system' ); ?></h2>
            <table class="form-table">
                <tr>
                    <th><label><?php esc_html_e( 'Business Name', 'yatoon-booking-system' ); ?></label></th>
                    <td><input type="text" name="yatoon_business_name" value="<?php echo esc_attr(get_option('yatoon_business_name')); ?>" class="regular-text">
                    <p class="description"><?php esc_html_e( 'Used in emails and booking form header', 'yatoon-booking-system' ); ?></p></td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Business Logo', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <?php $logo_url = get_option('yatoon_business_logo'); ?>
                        <?php if ($logo_url) : ?><img src="<?php echo esc_url($logo_url); ?>" style="max-height:80px;max-width:200px;display:block;margin-bottom:8px;border:1px solid #ddd;border-radius:4px;"><?php endif; ?>
                        <input type="hidden" name="yatoon_business_logo"    id="sbs_business_logo"    value="<?php echo esc_attr($logo_url); ?>">
                        <input type="hidden" name="yatoon_business_logo_id" id="sbs_business_logo_id" value="<?php echo esc_attr(get_option('yatoon_business_logo_id')); ?>">
                        <button type="button" id="sbs-upload-logo" class="button"><?php echo $logo_url ? 'Change Logo' : 'Upload Logo'; ?></button>
                        <?php if ($logo_url) : ?><button type="button" id="sbs-remove-logo" class="button" style="margin-left:6px;color:#dc2626;"><?php esc_html_e( 'Remove', 'yatoon-booking-system' ); ?></button><?php endif; ?>
                    </td>
                </tr>
            </table>
        </div>
        <div class="sbs-card">
            <h2><?php esc_html_e( 'Color Palette', 'yatoon-booking-system' ); ?></h2>
            <table class="form-table">
                <?php
                $color_fields = array(
                    'yatoon_primary_color'   => array('Primary Color',   '#ec4899', 'Buttons, price highlights, progress bar'),
                    'yatoon_secondary_color' => array('Secondary Color', '#f9a8d4', 'Hover states, selected backgrounds'),
                    'yatoon_text_color'      => array('Text Color',      '#1a1a1a', 'Main body text'),
                    'yatoon_accent_color'    => array('Accent Color',    '#000000', 'Borders, icons, secondary actions'),
                );
                foreach ($color_fields as $key => list($label, $default, $desc)) : ?>
                <tr>
                    <th><label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th>
                    <td>
                        <input type="color" name="<?php echo esc_attr( $key ); ?>" id="<?php echo esc_html( $key ); ?>"
                               value="<?php echo esc_attr(get_option($key, $default)); ?>">
                        <input type="text" class="color-hex-input code" data-target="<?php echo esc_attr( $key ); ?>"
                               value="<?php echo esc_attr(get_option($key, $default)); ?>" style="width:90px;margin-left:8px;">
                        <p class="description"><?php echo esc_html( $desc ); ?></p>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
        </div>
        <div class="sbs-card">
            <h2><?php esc_html_e( 'Shape &amp; Typography', 'yatoon-booking-system' ); ?></h2>
            <table class="form-table">
                <tr>
                    <th><label><?php esc_html_e( 'Button Radius', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="range" name="sbs_button_radius" min="0" max="50"
                               value="<?php echo intval(get_option('yatoon_button_radius', 8)); ?>"
                               oninput="document.getElementById('sbs_btn_rad_val').textContent=this.value+'px'">
                        <span id="sbs_btn_rad_val"><?php echo intval(get_option('yatoon_button_radius', 8)); ?>px</span>
                        <p class="description"><?php esc_html_e( '0 = square, 50 = pill', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Card Radius', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <input type="range" name="sbs_card_radius" min="0" max="32"
                               value="<?php echo intval(get_option('yatoon_card_radius', 12)); ?>"
                               oninput="document.getElementById('sbs_card_rad_val').textContent=this.value+'px'">
                        <span id="sbs_card_rad_val"><?php echo intval(get_option('yatoon_card_radius', 12)); ?>px</span>
                    </td>
                </tr>
                <tr>
                    <th><label><?php esc_html_e( 'Font Family', 'yatoon-booking-system' ); ?></label></th>
                    <td>
                        <select name="sbs_font_family">
                            <?php
                            $fonts = array('system'=>'System UI (default)','inter'=>'Inter','poppins'=>'Poppins','roboto'=>'Roboto','montserrat'=>'Montserrat','lato'=>'Lato','playfair'=>'Playfair Display');
                            $cur = get_option('yatoon_font_family','system');
                            foreach ($fonts as $v=>$l) { echo '<option value="' . $v . '"' . selected($cur,$v,false) . '>' . $l . '</option>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                            }                            ?>
                        </select>
                        <p class="description"><?php esc_html_e( 'Google Fonts loaded automatically (except System UI)', 'yatoon-booking-system' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th><?php esc_html_e('Google Fonts', 'yatoon-booking-system'); ?></th>
                    <td>
                        <label><input type="checkbox" name="yatoon_load_google_fonts" value="1" <?php checked(get_option('yatoon_load_google_fonts','1'),'1'); ?>>
                            <?php esc_html_e('Load selected Google Fonts on booking pages', 'yatoon-booking-system'); ?></label>
                        <p class="description"><?php esc_html_e('Turn this off for stricter privacy/CSP sites. The booking form will use system fonts instead.', 'yatoon-booking-system'); ?></p>
                    </td>
                </tr>
            </table>
            <!-- Live Preview -->
            <div style="margin-top:24px;padding:20px;border:1px solid #e5e7eb;border-radius:12px;background:#f9fafb;">
                <p style="font-size:12px;color:#9ca3af;margin:0 0 12px;text-transform:uppercase;letter-spacing:.05em;"><?php esc_html_e( 'Live Preview', 'yatoon-booking-system' ); ?></p>
                <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;">
                    <button type="button" id="preview-btn-primary" style="padding:10px 24px;border:none;color:#fff;font-weight:600;cursor:default;"><?php esc_html_e( 'Book Now', 'yatoon-booking-system' ); ?></button>
                    <button type="button" id="preview-btn-outline" style="padding:10px 24px;background:transparent;font-weight:600;cursor:default;"><?php esc_html_e( 'Cancel', 'yatoon-booking-system' ); ?></button>
                    <span id="preview-tag" style="padding:4px 14px;border-radius:9999px;font-size:13px;font-weight:700;">$45.00</span>
                    <span id="preview-text"><?php esc_html_e( 'Sample body text', 'yatoon-booking-system' ); ?></span>
                </div>
            </div>
        </div>
        <?php submit_button('Save Brand Settings'); ?>
    </form>

<?php elseif ($active_tab === 'staff_crud') : ?>
    <section class="yatoon-settings-staff">
    <div class="yatoon-settings-staff-header">
        <div>
        <h2><?php esc_html_e( 'Manual Staff Management', 'yatoon-booking-system' ); ?></h2>
        <p><?php esc_html_e( 'Add, edit, or delete staff members manually. They appear in the booking form alongside Square-synced staff.', 'yatoon-booking-system' ); ?></p>
        </div>
        <button type="button" class="button button-primary" id="sbs-add-staff-btn"><?php esc_html_e( '+ Add Staff Member', 'yatoon-booking-system' ); ?></button>
    </div>
    <?php
    global $wpdb;
    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
    $staff_list = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}yatoon_staff ORDER BY name");
    ?>
    <div class="yatoon-settings-staff-table-wrap">
    <table class="wp-list-table widefat striped" id="sbs-settings-staff-table">
        <thead><tr><th style="width:50px;">ID</th><th style="width:55px;"><?php esc_html_e( 'Photo', 'yatoon-booking-system' ); ?></th><th><?php esc_html_e( 'Name', 'yatoon-booking-system' ); ?></th><th><?php esc_html_e( 'Email', 'yatoon-booking-system' ); ?></th><th style="width:70px;"><?php esc_html_e( 'Active', 'yatoon-booking-system' ); ?></th><th style="width:80px;"><?php esc_html_e( 'Bookable', 'yatoon-booking-system' ); ?></th><th style="width:70px;"><?php esc_html_e( 'Source', 'yatoon-booking-system' ); ?></th><th style="width:130px;"><?php esc_html_e( 'Actions', 'yatoon-booking-system' ); ?></th></tr></thead>
        <tbody>
            <?php if (empty($staff_list)) : ?>
            <tr class="yatoon-settings-staff-empty"><td colspan="8"><?php esc_html_e( 'No staff found. Add one or sync from Square.', 'yatoon-booking-system' ); ?></td></tr>
            <?php else : foreach ($staff_list as $m) : ?>
            <?php $is_manual_staff = strpos( (string) ( $m->square_id ?? ( $m->square_staff_id ?? '' ) ), 'manual_' ) === 0; ?>
            <tr id="sbs-staff-row-<?php echo absint( $m->id ); ?>">
                <td data-label="ID"><?php echo absint( $m->id ); ?></td>
                <td data-label="Photo"><?php if ($m->image_url) : ?><img class="yatoon-settings-staff-avatar" src="<?php echo esc_url($m->image_url); ?>" alt=""><?php else : ?><div class="yatoon-settings-staff-avatar is-placeholder"><?php echo esc_html( strtoupper( substr( (string) $m->name, 0, 1 ) ) ); ?></div><?php endif; ?></td>
                <td data-label="Name"><strong><?php echo esc_html($m->name); ?></strong><?php if ($m->bio) : ?><br><small><?php echo esc_html(wp_trim_words($m->bio,8)); ?></small><?php endif; ?></td>
                <td data-label="Email"><?php echo esc_html($m->email ?: '-'); ?></td>
                <td data-label="Active"><span class="yatoon-settings-staff-badge <?php echo $m->is_active ? 'is-active' : 'is-inactive'; ?>"><?php echo $m->is_active ? 'Active' : 'Inactive'; ?></span></td>
                <td data-label="Bookable"><?php echo $m->is_bookable ? 'Yes' : 'No'; ?></td>
                <td data-label="Source"><span class="yatoon-settings-staff-badge <?php echo $is_manual_staff ? 'is-manual' : 'is-square'; ?>"><?php echo $is_manual_staff ? 'Manual' : 'Square'; ?></span></td>
                <td data-label="Actions">
                    <div class="yatoon-settings-staff-actions">
                    <button type="button" class="button button-small sbs-edit-staff-btn"
                            data-id="<?php echo absint( $m->id ); ?>" data-name="<?php echo esc_attr($m->name); ?>"
                            data-email="<?php echo esc_attr($m->email); ?>" data-bio="<?php echo esc_attr($m->bio); ?>"
                            data-active="<?php echo esc_attr( $m->is_active ); ?>"
                            data-bookable="<?php echo esc_attr( $m->is_bookable ); ?>"><?php esc_html_e( 'Edit', 'yatoon-booking-system' ); ?></button>
                    <button type="button" class="button button-small sbs-delete-staff-btn" data-id="<?php echo absint( $m->id ); ?>"><?php esc_html_e( 'Delete', 'yatoon-booking-system' ); ?></button>
                    </div>
                </td>
            </tr>
            <?php endforeach;
endif; ?>
        </tbody>
    </table>
    </div>
    <!-- Staff Modal -->
    <div id="sbs-staff-modal" class="yatoon-settings-staff-modal" style="display:none;">
        <div class="yatoon-settings-staff-modal-dialog">
            <div style="padding:20px;border-bottom:1px solid #e5e7eb;display:flex;justify-content:space-between;align-items:center;">
                <h2 id="sbs-staff-modal-title" style="margin:0;"><?php esc_html_e( 'Add Staff Member', 'yatoon-booking-system' ); ?></h2>
                <button id="sbs-staff-modal-close" style="background:none;border:none;font-size:24px;cursor:pointer;color:#999;" type="button">x</button>
            </div>
            <div style="padding:24px;">
                <input type="hidden" id="sbs-staff-id" value="0">
                <table class="form-table">
                    <tr><th><label><?php esc_html_e( 'Name *', 'yatoon-booking-system' ); ?></label></th><td><input type="text" id="sbs-staff-name" class="regular-text"></td></tr>
                    <tr><th><label><?php esc_html_e( 'Email', 'yatoon-booking-system' ); ?></label></th><td><input type="email" id="sbs-staff-email" class="regular-text"></td></tr>
                    <tr><th><label><?php esc_html_e( 'Bio / Specialty', 'yatoon-booking-system' ); ?></label></th><td><textarea id="sbs-staff-bio" rows="3" class="large-text"></textarea></td></tr>
                    <tr><th><?php esc_html_e( 'Status', 'yatoon-booking-system' ); ?></th><td><label><input type="checkbox" id="sbs-staff-active" checked> <?php esc_html_e( 'Active', 'yatoon-booking-system' ); ?></label> <?php esc_html_e( '&nbsp;', 'yatoon-booking-system' ); ?> <label><input type="checkbox" id="sbs-staff-bookable" checked> <?php esc_html_e( 'Bookable', 'yatoon-booking-system' ); ?></label></td></tr>
                </table>
            </div>
            <div style="padding:20px;border-top:1px solid #e5e7eb;text-align:right;">
                <button type="button" class="button" id="sbs-staff-modal-cancel"><?php esc_html_e( 'Cancel', 'yatoon-booking-system' ); ?></button>
                <button type="button" class="button button-primary" id="sbs-staff-modal-save" style="margin-left:8px;"><?php esc_html_e( 'Save', 'yatoon-booking-system' ); ?></button>
                <span id="sbs-staff-save-status" style="margin-left:10px;"></span>
            </div>
        </div>
    </div>
    </section>


<?php endif; ?>
</div>

<script>
jQuery(function($) {
    const nonce = '<?php echo esc_js( wp_create_nonce('yatoon_admin_nonce') ); ?>';
    const ajaxUrl = '<?php echo esc_url_raw( admin_url('admin-ajax.php') ); ?>';

    // Color picker hex input sync
    $('input[type="color"]').on('input', function() {
        $(this).siblings('.color-hex-input, .code').val($(this).val());
        updatePreview();
    });
    $(document).on('input', '.color-hex-input', function() {
        const hex = $(this).val();
        if (/^#[0-9a-fA-F]{6}$/.test(hex)) {
            $('input[type="color"]#' + $(this).data('target')).val(hex);
            updatePreview();
        }
    });

    function updatePreview() {
        const primary = $('#yatoon_primary_color').val() || '#ec4899';
        const secondary = $('#yatoon_secondary_color').val() || '#f9a8d4';
        const text = $('#yatoon_text_color').val() || '#1a1a1a';
        const radius = $('#sbs_button_radius').val() || 8;
        $('#preview-btn-primary').css({background: primary, 'border-radius': radius + 'px', 'border': 'none'});
        $('#preview-btn-outline').css({'border': '2px solid ' + primary, color: primary, 'border-radius': radius + 'px'});
        $('#preview-tag').css({background: secondary, color: primary});
        $('#preview-text').css('color', text);
    }
    updatePreview();

    $('#yatoon-webhook-test').on('click', function() {
        const $button = $(this);
        const $status = $('#yatoon-webhook-test-status');
        $button.prop('disabled', true).text('Sending...');
        $status.css('color', '#64748b').text('Validating and delivering...');
        $.post(ajaxUrl, { action: 'yatoon_webhook_test', nonce: nonce })
            .done(function(response) {
                const message = response && response.data && response.data.message ? response.data.message : (response.success ? 'Test webhook accepted.' : 'Test webhook failed.');
                $status.css('color', response.success ? '#15803d' : '#b91c1c').text(message);
            })
            .fail(function(xhr) {
                const response = xhr.responseJSON;
                const message = response && response.data && response.data.message ? response.data.message : 'Test request failed.';
                $status.css('color', '#b91c1c').text(message);
            })
            .always(function() {
                $button.prop('disabled', false).text('Send test webhook');
            });
    });

    // Logo uploader
    $('#sbs-upload-logo').on('click', function(e) {
        e.preventDefault();
        if (typeof wp === 'undefined' || !wp.media) return;
        const frame = wp.media({title:'Select Logo', button:{text:'Use this logo'}, multiple:false});
        frame.on('select', function() {
            const att = frame.state().get('selection').first().toJSON();
            $('#sbs_business_logo').val(att.url);
            $('#sbs_business_logo_id').val(att.id);
            const $preview = $('#sbs_business_logo').closest('td').find('img');
            if ($preview.length) {
                $preview.attr('src', att.url);
            } else {
                $('#sbs_business_logo').before('<img src="' + att.url + '" style="max-height:80px;max-width:200px;display:block;margin-bottom:8px;border:1px solid #ddd;border-radius:4px;">');
            }
            $('#sbs-upload-logo').text('Change Logo');
            if ($('#sbs-remove-logo').length === 0) {
                $('#sbs-upload-logo').after(' <button type="button" id="sbs-remove-logo" class="button" style="margin-left:6px;color:#dc2626;">Remove</button>');
            }
        });
        frame.open();
    });
    $('#sbs-remove-logo').on('click', function() {
        $('#sbs_business_logo,#sbs_business_logo_id').val('');
        $(this).closest('td').find('img').remove();
        $(this).remove();
    });

    // Test Connection handled by admin.js (with token validation)
    // Twilio test
    $('#sbs-twilio-test-btn').on('click', function() {
        const phone = $('#sbs-twilio-test-phone').val().trim();
        if (!phone) { alert('Enter a phone number.'); return; }
        const $btn = $(this).prop('disabled', true).text('Sending...');
        const $res = $('#sbs-twilio-test-result');
        $.post(ajaxUrl, {action: 'yatoon_twilio_test', nonce: nonce, test_phone: phone}, function(resp) {
            $btn.prop('disabled', false).text('Send Test SMS');
            if (resp.success) {
                $res.html('<span style="color:#10b981;font-weight:600;">' + resp.data.message + '</span>');
            } else {
                $res.html('<span style="color:#dc2626;">' + (resp.data && resp.data.message ? resp.data.message : 'Error') + '</span>');
            }
        }).fail(function() { $btn.prop('disabled', false).text('Send Test SMS'); $res.html('<span style="color:#dc2626;">Network error</span>'); });
    });

    $('#yatoon-whatsapp-test-btn').on('click', function() {
        const phone = $('#yatoon-whatsapp-test-phone').val().trim();
        if (!phone) { alert('Enter a WhatsApp phone number with country code.'); return; }
        const $btn = $(this).prop('disabled', true).text('Sending...');
        const $res = $('#yatoon-whatsapp-test-result');
        $.post(ajaxUrl, {action: 'yatoon_whatsapp_test', nonce: nonce, test_phone: phone}, function(resp) {
            $btn.prop('disabled', false).text('Send Test WhatsApp');
            if (resp.success) {
                $res.html('<span style="color:#10b981;font-weight:600;"></span>').find('span').text(resp.data.message);
            } else {
                $res.html('<span style="color:#dc2626;"></span>').find('span').text(resp.data && resp.data.message ? resp.data.message : 'Error');
            }
        }).fail(function() { $btn.prop('disabled', false).text('Send Test WhatsApp'); $res.html('<span style="color:#dc2626;">Network error</span>'); });
    });

    // Staff CRUD Modal
    function openModal(id, name, email, bio, active, bookable) {
        $('#sbs-staff-id').val(id || 0);
        $('#sbs-staff-name').val(name || '');
        $('#sbs-staff-email').val(email || '');
        $('#sbs-staff-bio').val(bio || '');
        $('#sbs-staff-active').prop('checked', parseInt(active) !== 0);
        $('#sbs-staff-bookable').prop('checked', parseInt(bookable) !== 0);
        $('#sbs-staff-modal-title').text(id ? 'Edit Staff Member' : 'Add Staff Member');
        $('#sbs-staff-save-status').text('');
        $('#sbs-staff-modal').fadeIn(150);
    }

    $('#sbs-add-staff-btn').on('click', function() { openModal(0); });
    $(document).on('click', '.sbs-edit-staff-btn', function() {
        const d = $(this).data();
        openModal(d.id, d.name, d.email, d.bio, d.active, d.bookable);
    });
    $('#sbs-staff-modal-close,#sbs-staff-modal-cancel').on('click', function() { $('#sbs-staff-modal').fadeOut(150); });
    $('#sbs-staff-modal').on('click', function(e) { if (e.target === this) $(this).fadeOut(150); });

    $('#sbs-staff-modal-save').on('click', function() {
        const $btn = $(this).prop('disabled', true).text('Saving...');
        $.post(ajaxUrl, {
            action:      'yatoon_save_staff',
            nonce:       nonce,
            staff_id:    $('#sbs-staff-id').val(),
            name:        $('#sbs-staff-name').val().trim(),
            email:       $('#sbs-staff-email').val().trim(),
            bio:         $('#sbs-staff-bio').val().trim(),
            is_active:   $('#sbs-staff-active').is(':checked') ? 1 : 0,
            is_bookable: $('#sbs-staff-bookable').is(':checked') ? 1 : 0,
        }, function(resp) {
            $btn.prop('disabled', false).text('Save');
            if (resp.success) {
                $('#sbs-staff-save-status').html('<span style="color:#10b981;font-weight:600;">Saved!</span>');
                setTimeout(function() { location.reload(); }, 800);
            } else {
                $('#sbs-staff-save-status').html('<span style="color:#dc2626;">' + (resp.data && resp.data.message ? resp.data.message : 'Error') + '</span>');
            }
        }).fail(function() { $btn.prop('disabled', false).text('Save'); alert('Network error.'); });
    });

    $(document).on('click', '.sbs-delete-staff-btn', function() {
        if (!confirm('Delete this staff member? This cannot be undone.')) return;
        const id = $(this).data('id');
        $.post(ajaxUrl, {action: 'yatoon_delete_staff', nonce: nonce, staff_id: id}, function(resp) {
            if (resp.success) { $('#sbs-staff-row-' + id).fadeOut(200, function() { $(this).remove(); }); }
            else { alert('Delete failed: ' + (resp.data && resp.data.message ? resp.data.message : 'Error')); }
        });
    });

    // Toggle sync interval row based on auto sync checkbox
    function toggleSyncInterval() {
        const enabled = $('input[name="yatoon_auto_sync_enabled"]').is(':checked');
        $('#sbs-sync-interval-row').css({
            'opacity': enabled ? '1' : '0.4',
            'pointer-events': enabled ? '' : 'none'
        });
    }
    $('input[name="yatoon_auto_sync_enabled"]').on('change', toggleSyncInterval);
    toggleSyncInterval();

    function getSettingsForm($el) {
        var $form = $el.closest('form');
        return $form.length ? $form : $('form[action="options.php"]').first();
    }

    function collectSettingsData($form) {
        var data = { action: 'yatoon_save_general_settings', nonce: nonce };
        $.each($form.serializeArray(), function(i, field) {
            data[field.name] = field.value;
        });
        $form.find('input[type="checkbox"]').each(function() {
            if (!this.checked) {
                data[this.name] = '';
            }
        });
        return data;
    }

    function submitSettingsFallback($form, $msg, detail) {
        $msg.html('<span style="color:#6b7280;">' + (detail || 'Saving with WordPress fallback...') + '</span>');
        if ($form.length && $form[0]) {
            $form[0].submit();
        }
    }

    // AJAX helper 
    function sbsAjaxSave($btn, $msg, extraData, onSuccess) {
        $btn.prop('disabled', true).text('Saving...');
        $msg.html('<span style="color:#6b7280;">Saving...</span>');

        var $form = getSettingsForm($btn);
        var data = collectSettingsData($form);
        $.extend(data, extraData || {});

        $.post(ajaxUrl, data, function(resp) {
            if (resp.success) {
                $msg.html('<span style="color:#10b981;font-weight:600;">Saved!</span>');
                if (onSuccess) onSuccess();
                setTimeout(function() { $msg.html(''); }, 3000);
            } else {
                $msg.html('<span style="color:#ef4444;">' + (resp.data && resp.data.message ? resp.data.message : 'Save failed') + '</span>');
            }
        }).fail(function() {
            submitSettingsFallback($form, $msg, 'Network error. Saving with WordPress fallback...');
        }).always(function() {
            $btn.prop('disabled', false);
        });
    }

    // Save Settings (General tab) - AJAX, same handler as Save Square API area button
    function doSaveGeneralSettings() {
        var $btn = $('#sbs-save-settings-btn, #sbs-save-settings-btn-api').prop('disabled', true).text('Saving...');
        var $msg = $('#sbs-settings-save-msg');
        $msg.html('<span style="color:#6b7280;">Saving...</span>');

        var $form = $('form[action*="admin-post.php"]').first();
        var data = { action: 'yatoon_save_general_settings', nonce: nonce };
        $.each($form.serializeArray(), function(i, field) {
            data[field.name] = field.value;
        });
        // Unchecked checkboxes are not serialized - send empty string explicitly
        $form.find('input[type="checkbox"]').each(function() {
            if (!this.checked) {
                data[this.name] = '';
            }
        });

        $.post(ajaxUrl, data, function(resp) {
            if (resp.success) {
                $msg.html('<span class="yatoon-inline-status"><span aria-hidden="true">&#10003;</span> Saved</span>');
                setTimeout(function() { $msg.html(''); }, 3000);
            } else {
                $msg.html('<span style="color:#ef4444;">' + (resp.data && resp.data.message ? resp.data.message : 'Save failed') + '</span>');
            }
        }).fail(function() {
            $msg.html('<span style="color:#ef4444;">Network error - please try again.</span>');
        }).always(function() {
            $('#sbs-save-settings-btn, #sbs-save-settings-btn-api').prop('disabled', false).text('Save Settings');
        });
    }
    $('#sbs-save-settings-btn, #sbs-save-settings-btn-api').on('click', doSaveGeneralSettings);

    // Save Platform button (AJAX)
    $('#sbs-save-platform-btn').on('click', function() {
        var platform = $('input[name="yatoon_active_platform"]:checked').val();
        var $btn = $(this);
        var $msg = $('#sbs-platform-save-msg');
        if (!platform) {
            $msg.html('<span style="color:#ef4444;">Please select a platform first.</span>');
            return;
        }
        $btn.prop('disabled', true).text('Saving...');
        $msg.html('<span style="color:#6b7280;">Saving...</span>');
        $.post(ajaxUrl, {
            action: 'yatoon_save_general_settings',
            nonce: nonce,
            yatoon_active_platform: platform
        }, function(resp) {
            if (resp.success) {
                $msg.html('<span style="color:#10b981;font-weight:600;">Platform saved!</span>');
                setTimeout(function() { location.reload(); }, 800);
            } else {
                $msg.html('<span style="color:#ef4444;">Save failed</span>');
                $btn.prop('disabled', false).text('Save Platform');
            }
        }).fail(function() {
            $msg.html('<span style="color:#ef4444;">Network error</span>');
            $btn.prop('disabled', false).text('Save Platform');
        });
    });

    // Save Square API settings directly via AJAX (bypass options.php)
    $('#sbs-save-square-api').on('click', function() {
        const $btn = $(this).prop('disabled', true).text('Saving...');
        const token = $('#yatoon_square_access_token').val();
        const locId = $('#yatoon_square_location_id').val();
        const env   = $('select[name="sbs_square_environment"]').val();
        $.post(ajaxurl, {
            action: 'yatoon_save_square_api_settings',
            nonce:  '<?php echo esc_js(wp_create_nonce('yatoon_save_square_api')); ?>',
            access_token: token,
            location_id:  locId,
            environment:  env,
        }, function(resp) {
            $btn.prop('disabled', false).text('Save Square API');
            if (resp.success) {
                $('#sbs-connection-status').html('<span class="yatoon-inline-status"><span aria-hidden="true">&#10003;</span> Saved</span>');
                setTimeout(() => $('#sbs-connection-status').html(''), 3000);
            } else {
                $('#sbs-connection-status').html('<span style="color:#dc2626;">Save failed: ' + (resp.data?.message || 'Unknown error') + '</span>');
            }
        }).fail(function() {
            $btn.prop('disabled', false).text('Save Square API');
            $('#sbs-connection-status').html('<span style="color:#dc2626;">Network error</span>');
        });
    });


    // Restore default templates
    $('#sbs-restore-defaults-btn').on('click', function() {
        if (!confirm('This will restore all email/SMS templates to their defaults. Your customizations will be lost. Continue?')) return;
        var $btn = $(this).prop('disabled', true).text('Restoring...');
        $.post(ajaxurl, {
            action: 'yatoon_restore_default_templates',
            nonce: '<?php echo esc_js(wp_create_nonce('yatoon_restore_defaults')); ?>',
        }, function(resp) {
            $btn.prop('disabled', false).text('\u21BB Restore Default Templates');
            if (resp.success) {
                location.reload();
            }
        });
    });

    // Form submit indicator for hours/email/sms/calendar/colors tabs
    // (general tab Save Settings is handled via AJAX above)
    $('form[action*="admin-post.php"]').on('submit', function() {
        var $btns = $(this).find('[type="submit"]');
        setTimeout(function() {
            $btns.prop('disabled', true).each(function() {
                if ($(this).is('button')) {
                    $(this).text('Saving...');
                } else {
                    $(this).val('Saving...');
                }
            });
        }, 0);
    });

});
</script>
