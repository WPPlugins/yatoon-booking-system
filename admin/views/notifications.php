<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

if ( ! class_exists( 'YATOON_Notifications' ) && class_exists( 'YATOON_Feature_Modules' ) ) {
	YATOON_Feature_Modules::ensure_loaded( 'notifications' );
}
if ( ! class_exists( 'YATOON_Notifications' ) ) {
	echo '<div class="wrap"><h1>' . esc_html__( 'Notifications', 'yatoon-booking-system' ) . '</h1><div class="notice notice-warning"><p>'
		. esc_html__( 'The Notifications module is switched off for this site, so these settings are not available. Turn it back on under Yatoon > Feature Modules.', 'yatoon-booking-system' )
		. '</p></div></div>';
	return;
}

$notif = new YATOON_Notifications();

$reminder_enabled      = get_option( 'yatoon_reminder_enabled', '1' );
$reminder_hours_before = get_option( 'yatoon_reminder_hours_before', 24 );
$reminder_subject      = get_option( 'yatoon_reminder_subject', 'Reminder: Your appointment at {business_name} on {date} at {time}' );
$reminder_template     = get_option( 'yatoon_reminder_template', $notif->default_reminder_template() );

$review_enabled        = get_option( 'yatoon_review_enabled', '1' );
$review_hours_after    = get_option( 'yatoon_review_hours_after', 2 );
$review_subject        = get_option( 'yatoon_review_subject', __( 'How was your visit to {business_name}?', 'yatoon-booking-system' ) );
$review_template       = $notif->get_review_template();
$review_google_link    = get_option( 'yatoon_review_google_link', '' );

$no_show_enabled       = get_option( 'yatoon_no_show_followup_enabled', '1' );
$no_show_hours_after   = get_option( 'yatoon_no_show_followup_hours_after', 1 );
$no_show_subject       = get_option( 'yatoon_no_show_followup_subject', 'We missed you at {business_name}' );
$no_show_template      = get_option( 'yatoon_no_show_followup_template', $notif->default_no_show_followup_template() );

$nonce = wp_create_nonce( 'yatoon_notifications_nonce' );
$delivery_status = isset( $_GET['delivery_status'] ) ? sanitize_key( wp_unslash( $_GET['delivery_status'] ) ) : 'all';
if ( ! in_array( $delivery_status, array( 'all', 'sent', 'failed' ), true ) ) {
    $delivery_status = 'all';
}
$delivery_page_size = isset( $_GET['delivery_per_page'] ) ? absint( wp_unslash( $_GET['delivery_per_page'] ) ) : 25;
if ( ! in_array( $delivery_page_size, array( 25, 50, 100 ), true ) ) {
    $delivery_page_size = 25;
}
$delivery_page = isset( $_GET['delivery_page'] ) ? max( 1, absint( wp_unslash( $_GET['delivery_page'] ) ) ) : 1;
$delivery_counts      = array(
    'all'    => YATOON_Notifications::delivery_log_count( 'all' ),
    'sent'   => YATOON_Notifications::delivery_log_count( 'sent' ),
    'failed' => YATOON_Notifications::delivery_log_count( 'failed' ),
);
$delivery_total = $delivery_counts[ $delivery_status ];
$delivery_pages = max( 1, (int) ceil( $delivery_total / $delivery_page_size ) );
$delivery_page  = min( $delivery_page, $delivery_pages );
$delivery_logs  = YATOON_Notifications::delivery_log_page( $delivery_page_size, $delivery_page, $delivery_status );
$delivery_base_url = admin_url( 'admin.php?page=sbs-notifications' );
$notification_notice = isset( $_GET['yatoon_notification_notice'] ) ? sanitize_key( wp_unslash( $_GET['yatoon_notification_notice'] ) ) : '';
$notification_failed_jobs = array();
if ( class_exists( 'YATOON_Schema_Verifier' ) && YATOON_Schema_Verifier::tables_exist( array( 'yatoon_jobs' ) ) ) {
    global $wpdb;
    $notification_failed_jobs = yatoon_db_get_results(
        $wpdb->prepare(
            "SELECT id, status, attempts, available_at, last_error
             FROM {$wpdb->prefix}yatoon_jobs
             WHERE job_type = %s AND status IN ('retry','failed')
             ORDER BY id DESC LIMIT 10",
            'booking_notifications'
        )
    );
}
?>
<div class="wrap" id="yatoon-notif-wrap">
<h1 style="display:flex;align-items:center;gap:10px;">
    <span style="font-size:24px;">🔔</span> <?php esc_html_e( 'Email Notifications', 'yatoon-booking-system' ); ?>
</h1>
<p style="color:#666;margin-top:0;"><?php esc_html_e( 'Configure appointment reminders and post-visit review request emails. Both are sent via your WordPress mail (wp_mail) - no paid SMS required.', 'yatoon-booking-system' ); ?></p>

<?php if ( class_exists( 'YATOON_Web_Push' ) ) { YATOON_Web_Push::render_admin_card(); } ?>

<?php $queue_status = YATOON_Job_Queue::notification_status(); ?>
<div class="notice notice-<?php echo $queue_status['delayed'] || $queue_status['read_error'] ? 'warning' : 'info'; ?>" role="status">
    <p><?php echo esc_html( $queue_status['read_error'] ? __( 'Notification queue could not be read. Open System Diagnostics to check the database.', 'yatoon-booking-system' ) : sprintf( /* translators: 1: waiting, 2: running, 3: failed */ __( 'Notification tasks: %1$d waiting · %2$d processing · %3$d failed.', 'yatoon-booking-system' ), $queue_status['waiting'], $queue_status['running'], $queue_status['failed'] ) ); ?></p>
    <?php if ( $queue_status['delayed'] ) : ?><p><?php esc_html_e( 'Some notifications have waited over five minutes beyond their scheduled time. Check the background task runner in System Diagnostics.', 'yatoon-booking-system' ); ?></p><?php endif; ?>
    <?php if ( $queue_status['wp_cron_disabled'] ) : ?><p><?php esc_html_e( 'Traffic-triggered WP-Cron is disabled. Scheduled notifications require your existing server cron runner.', 'yatoon-booking-system' ); ?></p><?php endif; ?>
    <p><?php echo esc_html( ybs_is_pro() ? __( 'A completed background task is not proof of delivery. Check mail and SMS delivery records for provider results.', 'yatoon-booking-system' ) : __( 'A completed background task is not proof of delivery. Check your email provider delivery records for the final result.', 'yatoon-booking-system' ) ); ?></p>
</div>

<div id="yatoon-notif-msg" style="display:none;margin:10px 0;"></div>

<?php if ( 'retry_queued' === $notification_notice ) : ?>
    <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Notification retry queued. Its previous failure reason remains visible until a new result is recorded.', 'yatoon-booking-system' ); ?></p></div>
<?php elseif ( 'retry_sent' === $notification_notice ) : ?>
    <div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Notification accepted by the mail service. Delivery activity shows the attempt.', 'yatoon-booking-system' ); ?></p></div>
<?php elseif ( 'retry_failed' === $notification_notice ) : ?>
    <div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The notification retry failed. Delivery activity has the latest failure reason.', 'yatoon-booking-system' ); ?></p></div>
<?php elseif ( 'retry_expired' === $notification_notice ) : ?>
    <div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'The safe retry payload has expired. Send a new notification from the relevant booking instead.', 'yatoon-booking-system' ); ?></p></div>
<?php elseif ( 'retry_busy' === $notification_notice ) : ?>
    <div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'A retry is already in progress for this notification. Refresh to see the latest delivery result.', 'yatoon-booking-system' ); ?></p></div>
<?php elseif ( 'retry_unavailable' === $notification_notice ) : ?>
    <div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'This notification job is no longer waiting or failed. Refresh the page to see its latest status.', 'yatoon-booking-system' ); ?></p></div>
<?php elseif ( 'retry_missing' === $notification_notice ) : ?>
    <div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The notification job could not be found.', 'yatoon-booking-system' ); ?></p></div>
<?php endif; ?>

<style>
#yatoon-notif-wrap .yn-card{background:#fff;border:1px solid #ddd;border-radius:8px;padding:24px 28px;margin-bottom:24px;max-width:820px;}
#yatoon-notif-wrap .yn-card h2{margin-top:0;font-size:17px;display:flex;align-items:center;gap:8px;}
#yatoon-notif-wrap .yn-row{display:flex;gap:16px;align-items:flex-start;margin-bottom:14px;flex-wrap:wrap;}
#yatoon-notif-wrap .yn-row label{font-weight:600;min-width:180px;padding-top:6px;}
#yatoon-notif-wrap .yn-row input[type=text],
#yatoon-notif-wrap .yn-row input[type=number],
#yatoon-notif-wrap .yn-row input[type=url]{width:100%;max-width:460px;padding:7px 10px;border:1px solid #ccc;border-radius:5px;font-size:14px;}
#yatoon-notif-wrap .yn-row textarea{width:100%;max-width:460px;padding:8px 10px;border:1px solid #ccc;border-radius:5px;font-family:monospace;font-size:13px;line-height:1.6;resize:vertical;}
#yatoon-notif-wrap .yn-toggle{display:flex;align-items:center;gap:10px;margin-bottom:18px;}
#yatoon-notif-wrap .yn-toggle input{width:18px;height:18px;cursor:pointer;}
#yatoon-notif-wrap .yn-vars{background:#f9f9f9;border:1px solid #e5e5e5;border-radius:5px;padding:10px 14px;font-size:12px;color:#555;max-width:460px;line-height:1.8;}
#yatoon-notif-wrap .yn-vars code{background:#efefef;padding:1px 5px;border-radius:3px;font-size:11px;}
#yatoon-notif-wrap .yn-actions{display:flex;gap:10px;align-items:center;margin-top:8px;}
#yatoon-notif-wrap .btn-test{background:#f0f0f0;border:1px solid #ccc;border-radius:5px;padding:6px 14px;cursor:pointer;font-size:13px;}
#yatoon-notif-wrap .btn-test:hover{background:#e0e0e0;}
#yatoon-notif-wrap .yn-divider{border:none;border-top:1px solid #f0f0f0;margin:18px 0;}
#yatoon-notif-wrap .section-disabled{opacity:0.45;pointer-events:none;}
#yatoon-notif-wrap .yn-delivery-filters{display:flex;gap:8px;flex-wrap:wrap;margin:14px 0;}
#yatoon-notif-wrap .yn-delivery-filters .button[aria-current="page"]{background:#2271b1;border-color:#2271b1;color:#fff;}
#yatoon-notif-wrap .yn-retry-form{display:inline;}
</style>

<form id="yatoon-notif-form">
<input type="hidden" name="nonce" value="<?php echo esc_attr( $nonce ); ?>">

<!-- ═══════════════════════════════════════════════════════════════════════ -->
<!-- CARD 1: Appointment Reminder                                           -->
<!-- ═══════════════════════════════════════════════════════════════════════ -->
<div class="yn-card">
    <h2><?php esc_html_e( '📅 Appointment Reminder Email', 'yatoon-booking-system' ); ?></h2>
    <p style="color:#666;font-size:13px;margin-top:-8px;"><?php esc_html_e( 'Automatically email the customer before their appointment to reduce no-shows.', 'yatoon-booking-system' ); ?></p>

    <div class="yn-toggle">
        <input type="checkbox" id="reminder_enabled" name="yatoon_reminder_enabled" value="1" <?php checked( $reminder_enabled, '1' ); ?>>
        <label for="reminder_enabled" style="font-weight:600;cursor:pointer;"><?php esc_html_e( 'Enable Appointment Reminder', 'yatoon-booking-system' ); ?></label>
    </div>

    <div id="reminder-fields" class="<?php echo $reminder_enabled !== '1' ? 'section-disabled' : ''; ?>">
        <div class="yn-row">
            <label><?php esc_html_e( 'Send how many hours before?', 'yatoon-booking-system' ); ?></label>
            <div>
                <input type="number" name="yatoon_reminder_hours_before" value="<?php echo esc_attr( $reminder_hours_before ); ?>" min="1" max="168" style="width:100px;">
                <span style="margin-left:8px;color:#666;font-size:13px;"><?php esc_html_e( 'hours before appointment', 'yatoon-booking-system' ); ?></span>
                <div style="color:#888;font-size:12px;margin-top:4px;"><?php esc_html_e( 'e.g. 24 = send 1 day before, 2 = send 2 hours before', 'yatoon-booking-system' ); ?></div>
            </div>
        </div>

        <hr class="yn-divider">

        <div class="yn-row">
            <label><?php esc_html_e( 'Email Subject', 'yatoon-booking-system' ); ?></label>
            <input type="text" name="yatoon_reminder_subject" value="<?php echo esc_attr( $reminder_subject ); ?>">
        </div>

        <div class="yn-row">
            <label><?php esc_html_e( 'Email Body', 'yatoon-booking-system' ); ?></label>
            <div style="flex:1;">
                <textarea name="yatoon_reminder_template" rows="12"><?php echo esc_textarea( $reminder_template ); ?></textarea>
                <div class="yn-vars" style="margin-top:8px;">
                    <strong><?php esc_html_e( 'Available variables:', 'yatoon-booking-system' ); ?></strong><br>
                    <code>{customer_name}</code> <code>{customer_first_name}</code> <code>{customer_email}</code> <code>{customer_phone}</code><br>
                    <code>{service_name}</code> <code>{staff_name}</code> <code>{date}</code> <code>{time}</code> <code>{end_time}</code><br>
                    <code>{total_price}</code> <code>{notes}</code> <code>{business_name}</code> <code>{business_phone}</code> <code>{business_email}</code><br>
                    <code>{policy}</code> <span style="color:#6b7280;font-size:11px;"><?php esc_html_e( 'your cancellation / no-show policy, when the policy is turned on', 'yatoon-booking-system' ); ?></span>
                </div>
            </div>
        </div>

        <div class="yn-actions">
            <button type="button" class="btn-test" id="test-reminder"><?php esc_html_e( '📧 Send Test Reminder to Admin', 'yatoon-booking-system' ); ?></button>
            <span id="test-reminder-msg" style="font-size:13px;color:#555;"></span>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════ -->
<!-- CARD 2: Review Request                                                 -->
<!-- ═══════════════════════════════════════════════════════════════════════ -->
<div class="yn-card">
    <h2><?php esc_html_e( 'Review Request Email', 'yatoon-booking-system' ); ?></h2>
    <p style="color:#666;font-size:13px;margin-top:-8px;"><?php esc_html_e( 'Invite clients to share their honest feedback on Google after their visit.', 'yatoon-booking-system' ); ?></p>

    <div class="yn-toggle">
        <input type="checkbox" id="review_enabled" name="yatoon_review_enabled" value="1" <?php checked( $review_enabled, '1' ); ?>>
        <label for="review_enabled" style="font-weight:600;cursor:pointer;"><?php esc_html_e( 'Enable Review Request', 'yatoon-booking-system' ); ?></label>
    </div>

    <div id="review-fields" class="<?php echo $review_enabled !== '1' ? 'section-disabled' : ''; ?>">
        <div class="yn-row">
            <label><?php esc_html_e( 'Send how many hours after?', 'yatoon-booking-system' ); ?></label>
            <div>
                <input type="number" name="yatoon_review_hours_after" value="<?php echo esc_attr( $review_hours_after ); ?>" min="0" max="168" style="width:100px;">
                <span style="margin-left:8px;color:#666;font-size:13px;"><?php esc_html_e( 'hours after appointment ends', 'yatoon-booking-system' ); ?></span>
                <div style="color:#888;font-size:12px;margin-top:4px;"><?php esc_html_e( 'e.g. 2 = send 2 hours after, 24 = send next day', 'yatoon-booking-system' ); ?></div>
            </div>
        </div>

        <div class="yn-row">
            <label><?php esc_html_e( 'Google Review Link', 'yatoon-booking-system' ); ?></label>
            <div style="flex:1;">
                <input type="url" name="yatoon_review_google_link" value="<?php echo esc_attr( $review_google_link ); ?>" placeholder="https://g.page/r/YOUR_ID/review">
                <div style="color:#888;font-size:12px;margin-top:4px;">
                    <?php esc_html_e( 'Find your link: Google Maps -> your business -> "Get more reviews" ->', 'yatoon-booking-system' ); ?> <?php esc_html_e( 'copy the link.', 'yatoon-booking-system' ); ?><br>
                    <?php esc_html_e( 'A feedback button will appear in the email linking here. Leave blank to omit the button.', 'yatoon-booking-system' ); ?>
                    <?php esc_html_e( 'Send the same optional invitation to every client; do not filter invitations by a customer rating.', 'yatoon-booking-system' ); ?>
                </div>
            </div>
        </div>

        <hr class="yn-divider">

        <div class="yn-row">
            <label><?php esc_html_e( 'Email Subject', 'yatoon-booking-system' ); ?></label>
            <input type="text" name="yatoon_review_subject" value="<?php echo esc_attr( $review_subject ); ?>">
        </div>

        <div class="yn-row">
            <label><?php esc_html_e( 'Email Body', 'yatoon-booking-system' ); ?></label>
            <div style="flex:1;">
                <textarea name="yatoon_review_template" rows="12"><?php echo esc_textarea( $review_template ); ?></textarea>
                <div class="yn-vars" style="margin-top:8px;">
                    <strong><?php esc_html_e( 'Available variables:', 'yatoon-booking-system' ); ?></strong><br>
                    <code>{customer_name}</code> <code>{customer_first_name}</code> <code>{service_name}</code> <code>{staff_name}</code><br>
                    <code>{date}</code> <code>{time}</code> <code>{business_name}</code> <code>{business_phone}</code> <code>{business_email}</code><br>
                    <code>{review_link}</code> <?php esc_html_e( '- the Google review URL (also shown as a button)', 'yatoon-booking-system' ); ?>
                </div>
            </div>
        </div>

        <div class="yn-actions">
            <button type="button" class="btn-test" id="test-review"><?php esc_html_e( '📧 Send Test Review Request to Admin', 'yatoon-booking-system' ); ?></button>
            <span id="test-review-msg" style="font-size:13px;color:#555;"></span>
        </div>
        <div class="yn-row" style="align-items:flex-start;">
            <label for="review-customer-search"><?php esc_html_e( 'Search customer to send', 'yatoon-booking-system' ); ?></label>
            <div style="flex:1;">
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <input type="search" id="review-customer-search" placeholder="<?php echo esc_attr__( 'Search name, email, or phone', 'yatoon-booking-system' ); ?>" autocomplete="off" style="min-width:260px;">
                    <select id="review-preview-booking" disabled>
                        <option value=""><?php esc_html_e( 'Search for a customer first', 'yatoon-booking-system' ); ?></option>
                    </select>
                </div>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-top:8px;">
                    <input type="email" id="review-send-email" placeholder="<?php echo esc_attr__( 'Customer email', 'yatoon-booking-system' ); ?>" autocomplete="email" style="min-width:240px;">
                    <button type="button" class="button" id="preview-review-email"><?php esc_html_e( 'Preview email', 'yatoon-booking-system' ); ?></button>
                    <button type="button" class="button button-primary" id="send-review-to-booking"><?php esc_html_e( 'Send review request now', 'yatoon-booking-system' ); ?></button>
                </div>
                <p class="description"><?php esc_html_e( 'Search all booking history by name, email, or phone. Each customer appears once; cancelled bookings are excluded. Choose a result, check the email, then preview or send.', 'yatoon-booking-system' ); ?></p>
                <p id="review-search-msg" role="status" aria-live="polite" style="display:none;font-size:13px;"></p>
                <p id="send-review-booking-msg" role="status" aria-live="polite" style="display:none;font-size:13px;"></p>
                <div id="review-preview-result" style="display:none;border:1px solid #dcdcde;border-radius:6px;padding:16px;background:#fff;max-width:620px;"></div>
            </div>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════ -->
<!-- CARD 2b: Star Rating Collection                                        -->
<!-- ═══════════════════════════════════════════════════════════════════════ -->
<div class="yn-card">
    <h2><?php esc_html_e( 'Star Rating Collection', 'yatoon-booking-system' ); ?></h2>
    <p class="yn-desc"><?php esc_html_e( 'Collect a private 1–5 star rating after each appointment. Ratings are stored in', 'yatoon-booking-system' ); ?> <a href="admin.php?page=yatoon-reviews"><?php esc_html_e( 'Reviews', 'yatoon-booking-system' ); ?></a>. <?php esc_html_e( 'Approved reviews can be displayed on your site with', 'yatoon-booking-system' ); ?> <code><?php esc_html_e( '[yatoon_reviews]', 'yatoon-booking-system' ); ?></code> <?php esc_html_e( '(Pro). Choose this or the Google Review Request above—not both—so each client receives one follow-up.', 'yatoon-booking-system' ); ?></p>
    <div class="yn-row">
        <input type="checkbox" id="rating_enabled" name="yatoon_rating_enabled" value="1" <?php checked(get_option('yatoon_rating_enabled','0'),'1'); ?>>
        <label for="rating_enabled" style="font-weight:600;cursor:pointer;"><?php esc_html_e( 'Enable Star Rating Emails', 'yatoon-booking-system' ); ?></label>
    </div>
    <div style="margin-top:14px;display:grid;grid-template-columns:1fr 1fr;gap:12px;">
        <div class="yn-row" style="flex-direction:column;align-items:flex-start;">
            <label style="font-weight:600;font-size:13px;margin-bottom:4px;"><?php esc_html_e( 'Hours after appointment', 'yatoon-booking-system' ); ?></label>
            <input type="number" name="yatoon_rating_hours_after" value="<?php echo esc_attr(get_option('yatoon_rating_hours_after','3')); ?>" min="1" max="72" style="width:100px;padding:6px 8px;border:1px solid #ddd;border-radius:5px;">
            <span style="font-size:12px;color:#888;margin-top:3px;"><?php esc_html_e( 'Email sent X hours after end time', 'yatoon-booking-system' ); ?></span>
        </div>
        <div class="yn-row" style="flex-direction:column;align-items:flex-start;">
            <label style="font-weight:600;font-size:13px;margin-bottom:4px;"><?php esc_html_e( 'Auto-approve ratings?', 'yatoon-booking-system' ); ?></label>
            <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
                <input type="checkbox" name="yatoon_rating_auto_approve" value="1" <?php checked(get_option('yatoon_rating_auto_approve','1'),'1'); ?>>
                <span style="font-size:13px;"><?php esc_html_e( 'Approve all submitted ratings automatically', 'yatoon-booking-system' ); ?></span>
            </label>
        </div>
    </div>
    <div class="yn-row" style="margin-top:12px;">
        <input type="checkbox" id="rating_alert" name="yatoon_rating_alert" value="1" <?php checked( get_option( 'yatoon_rating_alert', '1' ), '1' ); ?>>
        <label for="rating_alert" style="cursor:pointer;"><?php esc_html_e( 'Alert me right away when a rating is 3 stars or lower, and list it on Today until someone follows up', 'yatoon-booking-system' ); ?></label>
    </div>
    <p class="description" style="margin:6px 0 0;"><?php esc_html_e( 'Every customer sees the same thank-you page and Google link, whatever they rate. Asking only happy customers for public reviews breaks Google’s review policy.', 'yatoon-booking-system' ); ?></p>
    <div class="yn-row" style="flex-direction:column;align-items:flex-start;margin-top:12px;">
        <label style="font-weight:600;font-size:13px;margin-bottom:4px;"><?php esc_html_e( 'Email subject', 'yatoon-booking-system' ); ?></label>
        <input type="text" name="yatoon_rating_subject" value="<?php echo esc_attr(get_option('yatoon_rating_subject','How was your visit to {business_name}?')); ?>" style="width:100%;padding:6px 10px;border:1px solid #ddd;border-radius:5px;">
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════ -->
<!-- CARD 3: No-show Follow-up                                              -->
<!-- ═══════════════════════════════════════════════════════════════════════ -->
<div class="yn-card">
    <h2><?php esc_html_e( '↩️ No-show Follow-up Email', 'yatoon-booking-system' ); ?></h2>
    <p style="color:#666;font-size:13px;margin-top:-8px;"><?php esc_html_e( 'Automatically follow up after an appointment is marked as no-show, so the client can rebook or contact the salon.', 'yatoon-booking-system' ); ?></p>

    <div class="yn-toggle">
        <input type="checkbox" id="no_show_enabled" name="yatoon_no_show_followup_enabled" value="1" <?php checked( $no_show_enabled, '1' ); ?>>
        <label for="no_show_enabled" style="font-weight:600;cursor:pointer;"><?php esc_html_e( 'Enable No-show Follow-up', 'yatoon-booking-system' ); ?></label>
    </div>

    <div id="no-show-fields" class="<?php echo $no_show_enabled !== '1' ? 'section-disabled' : ''; ?>">
        <div class="yn-row">
            <label><?php esc_html_e( 'Send how many hours after?', 'yatoon-booking-system' ); ?></label>
            <div>
                <input type="number" name="yatoon_no_show_followup_hours_after" value="<?php echo esc_attr( $no_show_hours_after ); ?>" min="0" max="168" style="width:100px;">
                <span style="margin-left:8px;color:#666;font-size:13px;"><?php esc_html_e( 'hours after marking no-show', 'yatoon-booking-system' ); ?></span>
            </div>
        </div>

        <hr class="yn-divider">

        <div class="yn-row">
            <label><?php esc_html_e( 'Email Subject', 'yatoon-booking-system' ); ?></label>
            <input type="text" name="yatoon_no_show_followup_subject" value="<?php echo esc_attr( $no_show_subject ); ?>">
        </div>

        <div class="yn-row">
            <label><?php esc_html_e( 'Email Body', 'yatoon-booking-system' ); ?></label>
            <div style="flex:1;">
                <textarea name="yatoon_no_show_followup_template" rows="10"><?php echo esc_textarea( $no_show_template ); ?></textarea>
                <div class="yn-vars" style="margin-top:8px;">
                    <strong><?php esc_html_e( 'Available variables:', 'yatoon-booking-system' ); ?></strong><br>
                    <code>{customer_name}</code> <code>{customer_first_name}</code> <code>{service_name}</code> <code>{staff_name}</code><br>
                    <code>{date}</code> <code>{time}</code> <code>{business_name}</code> <code>{business_phone}</code> <code>{business_email}</code>
                </div>
            </div>
        </div>

        <div class="yn-actions">
            <button type="button" class="btn-test" id="test-no-show"><?php esc_html_e( '📧 Send Test No-show Email to Admin', 'yatoon-booking-system' ); ?></button>
            <span id="test-no-show-msg" style="font-size:13px;color:#555;"></span>
        </div>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════ -->
<!-- CARD 4: Cancellation Notification                                      -->
<!-- ═══════════════════════════════════════════════════════════════════════ -->
<div class="yn-card">
    <h2><?php esc_html_e( '❌ Cancellation Notification Email', 'yatoon-booking-system' ); ?></h2>
    <p style="color:#666;font-size:13px;margin-top:-8px;">
        <?php esc_html_e( 'Email sent to the customer when their appointment is cancelled.', 'yatoon-booking-system' ); ?><br>
        <strong><?php esc_html_e( 'Admin cancelling:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'you\'ll see a "Notify customer" checkbox in the Bookings page.', 'yatoon-booking-system' ); ?><br>
        <strong><?php esc_html_e( 'Customer cancelling:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'they\'ll see a "Send me a confirmation email" checkbox in their portal.', 'yatoon-booking-system' ); ?>
    </p>

    <div class="yn-row">
        <label><?php esc_html_e( 'Email Subject', 'yatoon-booking-system' ); ?></label>
        <input type="text" name="yatoon_cancel_subject" value="<?php echo esc_attr( get_option('yatoon_cancel_subject', 'Your appointment at {business_name} has been cancelled') ); ?>">
    </div>

    <div class="yn-row">
        <label><?php esc_html_e( 'Email Body', 'yatoon-booking-system' ); ?></label>
        <div style="flex:1;">
            <textarea name="yatoon_cancel_template" rows="10"><?php echo esc_textarea( get_option('yatoon_cancel_template', $notif->default_cancel_template()) ); ?></textarea>
            <div class="yn-vars" style="margin-top:8px;">
                <strong><?php esc_html_e( 'Available variables:', 'yatoon-booking-system' ); ?></strong><br>
                <code>{customer_name}</code> <code>{customer_first_name}</code> <code>{service_name}</code> <code>{staff_name}</code><br>
                <code>{date}</code> <code>{time}</code> <code>{business_name}</code> <code>{business_phone}</code> <code>{business_email}</code>
            </div>
        </div>
    </div>

    <div class="yn-actions">
        <button type="button" class="btn-test" id="test-cancel"><?php esc_html_e( '📧 Send Test Cancel Email to Admin', 'yatoon-booking-system' ); ?></button>
        <span id="test-cancel-msg" style="font-size:13px;color:#555;"></span>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════ -->
<!-- CARD 5: Reschedule Notification                                        -->
<!-- ═══════════════════════════════════════════════════════════════════════ -->
<div class="yn-card">
    <h2><?php esc_html_e( '🔄 Reschedule Notification Email', 'yatoon-booking-system' ); ?></h2>
    <p style="color:#666;font-size:13px;margin-top:-8px;">
        <?php esc_html_e( 'Email sent to the customer when their appointment is rescheduled.', 'yatoon-booking-system' ); ?><br>
        <strong><?php esc_html_e( 'Customer rescheduling via portal:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'they\'ll see a "Send me a confirmation email" checkbox.', 'yatoon-booking-system' ); ?>
    </p>

    <div class="yn-row">
        <label><?php esc_html_e( 'Email Subject', 'yatoon-booking-system' ); ?></label>
        <input type="text" name="yatoon_reschedule_subject" value="<?php echo esc_attr( get_option('yatoon_reschedule_subject', 'Your appointment at {business_name} has been rescheduled') ); ?>">
    </div>

    <div class="yn-row">
        <label><?php esc_html_e( 'Email Body', 'yatoon-booking-system' ); ?></label>
        <div style="flex:1;">
            <textarea name="yatoon_reschedule_template" rows="10"><?php echo esc_textarea( get_option('yatoon_reschedule_template', $notif->default_reschedule_template()) ); ?></textarea>
            <div class="yn-vars" style="margin-top:8px;">
                <strong><?php esc_html_e( 'Available variables:', 'yatoon-booking-system' ); ?></strong><br>
                <code>{customer_name}</code> <code>{customer_first_name}</code> <code>{service_name}</code> <code>{staff_name}</code><br>
                <code>{date}</code> <code>{time}</code> <code>{end_time}</code> <code>{business_name}</code> <code>{business_phone}</code> <code>{business_email}</code>
            </div>
        </div>
    </div>

    <div class="yn-actions">
        <button type="button" class="btn-test" id="test-reschedule-notif"><?php esc_html_e( '📧 Send Test Reschedule Email to Admin', 'yatoon-booking-system' ); ?></button>
        <span id="test-reschedule-notif-msg" style="font-size:13px;color:#555;"></span>
    </div>
</div>

<!-- ═══════════════════════════════════════════════════════════════════════ -->
<!-- Save Button                                                            -->
<!-- ═══════════════════════════════════════════════════════════════════════ -->
<div style="max-width:820px;">
    <button type="submit" id="yn-save-btn" class="button button-primary" style="font-size:15px;padding:8px 28px;height:auto;">
        <?php esc_html_e( '💾 Save Notification Settings', 'yatoon-booking-system' ); ?>
    </button>
    <span id="yn-save-msg" style="margin-left:14px;font-size:13px;"></span>
</div>
</form>

<div class="yn-card" style="max-width:1100px;">
    <h2><?php esc_html_e( 'Delivery activity', 'yatoon-booking-system' ); ?></h2>
    <p style="color:#666;font-size:13px;margin-top:-8px;">
        <?php esc_html_e( 'Recent Yatoon email outcomes are recorded here without storing message bodies. Failed emails retain a short-lived retry payload for up to three days. “Accepted” means the mail service took the message; it does not guarantee inbox delivery.', 'yatoon-booking-system' ); ?>
        <?php if ( class_exists( 'YATOON_Operations' ) ) : ?>
        <a href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-operations&tab=reliability' ) ); ?>">
            <?php esc_html_e( 'Review background jobs →', 'yatoon-booking-system' ); ?>
        </a>
        <?php endif; ?>
    </p>
    <nav class="yn-delivery-filters" aria-label="<?php esc_attr_e( 'Delivery status filters', 'yatoon-booking-system' ); ?>">
        <?php foreach ( array( 'all' => __( 'All', 'yatoon-booking-system' ), 'sent' => __( 'Accepted', 'yatoon-booking-system' ), 'failed' => __( 'Failed', 'yatoon-booking-system' ) ) as $delivery_filter => $delivery_filter_label ) : ?>
            <a class="button" href="<?php echo esc_url( add_query_arg( 'delivery_status', $delivery_filter, $delivery_base_url ) ); ?>" <?php echo $delivery_status === $delivery_filter ? 'aria-current="page"' : ''; ?>>
                <?php
                printf(
                    /* translators: 1: delivery status label, 2: record count. */
                    esc_html__( '%1$s (%2$d)', 'yatoon-booking-system' ),
                    esc_html( $delivery_filter_label ),
                    absint( $delivery_counts[ $delivery_filter ] )
                );
                ?>
            </a>
        <?php endforeach; ?>
    </nav>
    <form method="get" style="display:flex;align-items:center;gap:8px;margin:12px 0;">
        <input type="hidden" name="page" value="sbs-notifications">
        <input type="hidden" name="delivery_status" value="<?php echo esc_attr( $delivery_status ); ?>">
        <label for="delivery-per-page"><?php esc_html_e( 'Rows per page', 'yatoon-booking-system' ); ?></label>
        <select id="delivery-per-page" name="delivery_per_page" onchange="this.form.submit()">
            <?php foreach ( array( 25, 50, 100 ) as $delivery_page_size_option ) : ?>
                <option value="<?php echo esc_attr( $delivery_page_size_option ); ?>" <?php selected( $delivery_page_size, $delivery_page_size_option ); ?>><?php echo esc_html( $delivery_page_size_option ); ?></option>
            <?php endforeach; ?>
        </select>
        <span class="description">
            <?php
            printf(
                /* translators: 1: first visible record, 2: last visible record, 3: total matching records. */
                esc_html__( 'Showing %1$d–%2$d of %3$d matching records.', 'yatoon-booking-system' ),
                absint( $delivery_total ? ( ( $delivery_page - 1 ) * $delivery_page_size ) + 1 : 0 ),
                absint( min( $delivery_page * $delivery_page_size, $delivery_total ) ),
                absint( $delivery_total )
            );
            ?>
        </span>
    </form>
    <div style="overflow:auto;">
        <table class="widefat striped" style="min-width:860px;">
            <thead><tr>
                <th><?php esc_html_e( 'Time', 'yatoon-booking-system' ); ?></th>
                <th><?php esc_html_e( 'Status', 'yatoon-booking-system' ); ?></th>
                <th><?php esc_html_e( 'Recipient', 'yatoon-booking-system' ); ?></th>
                <th><?php esc_html_e( 'Subject', 'yatoon-booking-system' ); ?></th>
                <th><?php esc_html_e( 'Failure reason', 'yatoon-booking-system' ); ?></th>
                <th><?php esc_html_e( 'Action', 'yatoon-booking-system' ); ?></th>
            </tr></thead>
            <tbody>
                <?php if ( empty( $delivery_logs ) ) : ?>
                    <tr><td colspan="6" style="color:#666;"><?php esc_html_e( 'No delivery records match this filter.', 'yatoon-booking-system' ); ?></td></tr>
                <?php else : ?>
                    <?php foreach ( $delivery_logs as $delivery_log ) : ?>
                        <?php
                        $delivery_status_value = $delivery_log['status'] ?? '';
                        $delivery_retry_count  = absint( $delivery_log['retry_count'] ?? 0 );
                        ?>
                        <tr>
                            <td><?php echo esc_html( $delivery_log['time'] ?? '' ); ?></td>
                            <td><strong style="color:<?php echo 'sent' === $delivery_status_value ? '#2e7d32' : '#c62828'; ?>;">
                                <?php echo esc_html( 'sent' === $delivery_status_value ? __( 'Accepted', 'yatoon-booking-system' ) : __( 'Failed', 'yatoon-booking-system' ) ); ?>
                            </strong><?php if ( $delivery_retry_count ) : ?><div class="description"><?php printf( /* translators: %d: delivery retry count. */ esc_html__( 'Retried %d×', 'yatoon-booking-system' ), absint( $delivery_retry_count ) ); ?></div><?php endif; ?></td>
                            <td><?php echo esc_html( $delivery_log['to'] ?? '' ); ?></td>
                            <td><?php echo esc_html( $delivery_log['subject'] ?? '' ); ?></td>
                            <td><?php echo esc_html( $delivery_log['reason'] ?? '—' ); ?></td>
                            <td>
                                <?php if ( 'failed' === $delivery_status_value && ! empty( $delivery_log['retryable'] ) && ! empty( $delivery_log['id'] ) ) : ?>
                                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="yn-retry-form">
                                        <?php wp_nonce_field( 'yatoon_retry_notification_job' ); ?>
                                        <input type="hidden" name="action" value="yatoon_retry_notification_job">
                                        <input type="hidden" name="delivery_id" value="<?php echo esc_attr( $delivery_log['id'] ); ?>">
                                        <button type="submit" class="button button-small"><?php esc_html_e( 'Retry now', 'yatoon-booking-system' ); ?></button>
                                    </form>
                                <?php elseif ( 'failed' === $delivery_status_value && ! empty( $delivery_log['tracked'] ) ) : ?>
                                    <span class="description"><?php esc_html_e( 'Retry unavailable', 'yatoon-booking-system' ); ?></span>
                                <?php else : ?>
                                    <span aria-hidden="true">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ( $delivery_pages > 1 ) : ?>
        <nav aria-label="<?php esc_attr_e( 'Delivery activity pages', 'yatoon-booking-system' ); ?>" style="display:flex;gap:8px;align-items:center;margin-top:16px;">
            <?php if ( $delivery_page > 1 ) : ?>
                <a class="button" href="<?php echo esc_url( add_query_arg( array( 'delivery_status' => $delivery_status, 'delivery_per_page' => $delivery_page_size, 'delivery_page' => $delivery_page - 1 ), $delivery_base_url ) ); ?>"><?php esc_html_e( 'Previous', 'yatoon-booking-system' ); ?></a>
            <?php endif; ?>
            <span class="description">
                <?php
                printf(
                    /* translators: 1: current page, 2: total pages. */
                    esc_html__( 'Page %1$d of %2$d', 'yatoon-booking-system' ),
                    absint( $delivery_page ),
                    absint( $delivery_pages )
                );
                ?>
            </span>
            <?php if ( $delivery_page < $delivery_pages ) : ?>
                <a class="button" href="<?php echo esc_url( add_query_arg( array( 'delivery_status' => $delivery_status, 'delivery_per_page' => $delivery_page_size, 'delivery_page' => $delivery_page + 1 ), $delivery_base_url ) ); ?>"><?php esc_html_e( 'Next', 'yatoon-booking-system' ); ?></a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
    <?php if ( ! empty( $notification_failed_jobs ) ) : ?>
        <h3 style="margin:24px 0 8px;"><?php esc_html_e( 'Queued notification retries', 'yatoon-booking-system' ); ?></h3>
        <p style="color:#666;font-size:13px;"><?php esc_html_e( 'A manual retry starts a fresh retry cycle for this notification only. Its last failure stays visible until the next result is recorded.', 'yatoon-booking-system' ); ?></p>
        <div style="overflow:auto;">
            <table class="widefat striped" style="min-width:700px;">
                <thead><tr>
                    <th><?php esc_html_e( 'Job', 'yatoon-booking-system' ); ?></th>
                    <th><?php esc_html_e( 'Status', 'yatoon-booking-system' ); ?></th>
                    <th><?php esc_html_e( 'Attempts', 'yatoon-booking-system' ); ?></th>
                    <th><?php esc_html_e( 'Next try', 'yatoon-booking-system' ); ?></th>
                    <th><?php esc_html_e( 'Failure reason', 'yatoon-booking-system' ); ?></th>
                    <th></th>
                </tr></thead>
                <tbody>
                    <?php foreach ( $notification_failed_jobs as $notification_job ) : ?>
                        <tr>
                            <td>#<?php echo absint( $notification_job->id ); ?></td>
                            <td><?php echo esc_html( $notification_job->status ); ?></td>
                            <td><?php echo absint( $notification_job->attempts ); ?></td>
                            <td><?php echo esc_html( $notification_job->available_at ); ?></td>
                            <td><?php echo esc_html( $notification_job->last_error ); ?></td>
                            <td>
                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="yn-retry-form">
                                    <?php wp_nonce_field( 'yatoon_retry_notification_job' ); ?>
                                    <input type="hidden" name="action" value="yatoon_retry_notification_job">
                                    <input type="hidden" name="job_id" value="<?php echo esc_attr( $notification_job->id ); ?>">
                                    <button type="submit" class="button button-small"><?php esc_html_e( 'Retry now', 'yatoon-booking-system' ); ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<script>
(function($){
    // Toggle section enabled/disabled
    $('#reminder_enabled').on('change', function(){
        $('#reminder-fields').toggleClass('section-disabled', !this.checked);
    });
    $('#review_enabled').on('change', function(){
        $('#review-fields').toggleClass('section-disabled', !this.checked);
    });
    $('#no_show_enabled').on('change', function(){
        $('#no-show-fields').toggleClass('section-disabled', !this.checked);
    });

    // Save settings
    $('#yatoon-notif-form').on('submit', function(e){
        e.preventDefault();
        var $btn = $('#yn-save-btn');
        $btn.text('Saving...').prop('disabled', true);
        var data = $(this).serializeArray();
        data.push({name:'action', value:'yatoon_save_notifications'});
        $.post(ajaxurl, data, function(res){
            if(res && res.success){
                $('#yn-save-msg').text('OK Saved!').css('color','#2e7d32');
            } else {
                $('#yn-save-msg').text('❌ ' + (res.data && res.data.message ? res.data.message : 'Error saving.')).css('color','#c62828');
            }
            setTimeout(function(){ $('#yn-save-msg').text(''); }, 3000);
        }).fail(function(){
            $('#yn-save-msg').text('❌ Network error. Please try again.').css('color','#c62828');
        }).always(function(){
            $btn.text('💾 Save Notification Settings').prop('disabled', false);
        });
    });

    // Test buttons
    function testEmail(action, msgId){
        var $msg = $(msgId);
        var $btn = $msg.closest('.yn-actions').find('.btn-test').first();
        $btn.prop('disabled', true);
        $msg.text('Sending...').css('color','#555');
        $.post(ajaxurl, {
            action: action,
            nonce: $('[name=nonce]').val()
        }, function(res){
            if(res && res.success){
                $msg.text('OK ' + res.data.message).css('color','#2e7d32');
            } else {
                $msg.text('❌ ' + (res.data ? res.data.message : 'Error')).css('color','#c62828');
            }
        }).fail(function(){
            $msg.text('❌ Network error. Please try again.').css('color','#c62828');
        }).always(function(){
            $btn.prop('disabled', false);
        });
    }

    $('#test-reminder').on('click', function(){
        testEmail('yatoon_test_reminder_email', '#test-reminder-msg');
    });
    $('#test-review').on('click', function(){
        testEmail('yatoon_test_review_request_email', '#test-review-msg');
    });
    var reviewSearchTimer = null;
    var reviewSearchRequest = null;
    $('#review-customer-search').on('input', function(){
        var query = $.trim($(this).val() || '');
        var $results = $('#review-preview-booking');
        var $msg = $('#review-search-msg');
        if (reviewSearchTimer) clearTimeout(reviewSearchTimer);
        if (reviewSearchRequest) reviewSearchRequest.abort();
        $('#review-send-email').val('');
        $results.empty().append($('<option>').val('').text('<?php echo esc_js( __( 'Search for a customer first', 'yatoon-booking-system' ) ); ?>')).prop('disabled', true);
        $('#send-review-booking-msg').hide().text('');
        if (query.length < 2) {
            $msg.text('<?php echo esc_js( __( 'Enter at least 2 characters to search all booking history.', 'yatoon-booking-system' ) ); ?>').show();
            return;
        }
        $msg.text('<?php echo esc_js( __( 'Searching booking history…', 'yatoon-booking-system' ) ); ?>').css('color','#555').show();
        reviewSearchTimer = setTimeout(function(){
            reviewSearchRequest = $.post(ajaxurl, {
                action: 'yatoon_search_review_customers',
                nonce: $('[name=nonce]').val(),
                query: query
            }).done(function(res){
                if (!res || !res.success) {
                    $msg.text('❌ ' + (res && res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Search failed. Please try again.', 'yatoon-booking-system' ) ); ?>')).css('color','#c62828');
                    return;
                }
                var customers = res.data && res.data.customers ? res.data.customers : [];
                if (!customers.length) {
                    $msg.text('<?php echo esc_js( __( 'No non-cancelled bookings matched. Try another name, email, or phone.', 'yatoon-booking-system' ) ); ?>').css('color','#555');
                    return;
                }
                $results.empty().append($('<option>').val('').text('<?php echo esc_js( __( 'Choose a customer', 'yatoon-booking-system' ) ); ?>'));
                customers.forEach(function(customer){
                    var label = [customer.name || '<?php echo esc_js( __( 'Guest', 'yatoon-booking-system' ) ); ?>', customer.email, customer.phone, customer.start_time].filter(Boolean).join(' · ');
                    $results.append($('<option>').val(customer.booking_id).attr('data-email', customer.email || '').text(label));
                });
                $results.prop('disabled', false);
                $msg.text(customers.length + ' <?php echo esc_js( __( 'customer result(s). Refine the search if needed.', 'yatoon-booking-system' ) ); ?>').css('color','#555');
            }).fail(function(xhr, reason){
                if (reason !== 'abort') $msg.text('<?php echo esc_js( __( 'Network error while searching. Please try again.', 'yatoon-booking-system' ) ); ?>').css('color','#c62828');
            });
        }, 300);
    });
    $('#review-preview-booking').on('change', function(){
        var selectedEmail = $(this).find('option:selected').data('email') || '';
        $('#review-send-email').val(selectedEmail);
        $('#send-review-booking-msg').hide().text('');
    });
    $('#send-review-to-booking').on('click', function(){
        var bookingId = $('#review-preview-booking').val();
        var email = $('#review-send-email').val();
        var $btn = $(this);
        var $msg = $('#send-review-booking-msg');
        if (!bookingId) {
            $msg.text('<?php echo esc_js( __( 'Choose a customer booking first.', 'yatoon-booking-system' ) ); ?>').css('color','#c62828').show();
            return;
        }
        if (!$('#review-send-email')[0].reportValidity()) return;
        $btn.prop('disabled', true);
        $msg.text('<?php echo esc_js( __( 'Sending review invitation…', 'yatoon-booking-system' ) ); ?>').css('color','#555').show();
        $.post(ajaxurl, {
            action: 'yatoon_update_booking_email_and_resend_review',
            nonce: $('[name=nonce]').val(),
            booking_id: bookingId,
            email: email,
            send_review: 1
        }).done(function(res){
            if (res && res.success) {
                $msg.text(res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Review invitation sent.', 'yatoon-booking-system' ) ); ?>').css('color','#2e7d32');
                $('#review-preview-booking option:selected').data('email', email);
            } else {
                $msg.text('❌ ' + (res && res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Unable to send the review invitation.', 'yatoon-booking-system' ) ); ?>')).css('color','#c62828');
            }
        }).fail(function(xhr){
            var res = xhr.responseJSON;
            $msg.text('❌ ' + (res && res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Network error. Please try again.', 'yatoon-booking-system' ) ); ?>')).css('color','#c62828');
        }).always(function(){
            $btn.prop('disabled', false);
        });
    });
    $('#preview-review-email').on('click', function(){
        var bookingId = $('#review-preview-booking').val();
        var $result = $('#review-preview-result');
        if (!bookingId) {
            $result.text('<?php echo esc_js( __( 'Choose a customer first.', 'yatoon-booking-system' ) ); ?>').show();
            return;
        }
        $(this).prop('disabled', true);
        $result.text('<?php echo esc_js( __( 'Building preview…', 'yatoon-booking-system' ) ); ?>').show();
        $.post(ajaxurl, {
            action: 'yatoon_preview_review_request_email',
            nonce: $('[name=nonce]').val(),
            booking_id: bookingId
        }, function(res){
            if (!res || !res.success) {
                $result.text('❌ ' + (res && res.data && res.data.message ? res.data.message : '<?php echo esc_js( __( 'Unable to build the preview.', 'yatoon-booking-system' ) ); ?>'));
                return;
            }
            var warnings = res.data.warnings || [];
            var warningHtml = warnings.length ? '<div class="notice notice-warning inline" style="margin:0 0 12px;"><p>' + warnings.map(function(w){ return $('<div>').text(w).html(); }).join('<br>') + '</p></div>' : '';
            $result.html(warningHtml + '<p><strong><?php echo esc_js( __( 'Subject:', 'yatoon-booking-system' ) ); ?></strong> ' + $('<div>').text(res.data.subject).html() + '</p>' + res.data.html);
        }).fail(function(){
            $result.text('❌ <?php echo esc_js( __( 'Network error. Please try again.', 'yatoon-booking-system' ) ); ?>');
        }).always(function(){
            $('#preview-review-email').prop('disabled', false);
        });
    });
    $('#test-cancel').on('click', function(){
        testEmail('yatoon_test_cancel_email', '#test-cancel-msg');
    });
    $('#test-reschedule-notif').on('click', function(){
        testEmail('yatoon_test_reschedule_email', '#test-reschedule-notif-msg');
    });
    $('#test-no-show').on('click', function(){
        testEmail('yatoon_test_no_show_email', '#test-no-show-msg');
    });
})(jQuery);
</script>
</div>
