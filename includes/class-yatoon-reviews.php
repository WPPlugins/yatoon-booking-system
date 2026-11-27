<?php
if (!defined('ABSPATH')) { exit; }

/**
 * YATOON_Reviews
 *
 * Handles:
 *  1. Creating a review record (with unique token) when a booking is confirmed
 *  2. Sending the star-rating email X hours after appointment ends
 *  4. Admin management page
 *  5. AJAX: submit rating + text, approve/reject, feature
 */
class YATOON_Reviews {

    public function __construct() {
        // Hook into booking created to schedule review request
        add_action('yatoon_booking_created', array($this, 'schedule_rating_request'), 30, 1);

        // Cron action
        add_action('yatoon_send_rating_request', array($this, 'send_rating_email'), 10, 1);

        // Public: handle rating submission (tokenised URL)
        add_action('init', array($this, 'handle_rating_submission'));


        // AJAX: admin actions
        add_action('wp_ajax_yatoon_review_action', array($this, 'ajax_review_action'));
        add_action( 'admin_post_yatoon_rating_followed_up', array( $this, 'handle_rating_followed_up' ) );
    }

    /** Labels under the five stars (shared by the email and the rating page). */
    public static function star_labels() {
        return array(
            1 => __( 'Poor', 'yatoon-booking-system' ),
            2 => __( 'Fair', 'yatoon-booking-system' ),
            3 => __( 'Good', 'yatoon-booking-system' ),
            4 => __( 'Great', 'yatoon-booking-system' ),
            5 => __( 'Amazing!', 'yatoon-booking-system' ),
        );
    }

    /** Ratings at or below this number alert the team. 0 turns the alert off. */
    public static function alert_threshold() {
        return '1' === (string) get_option( 'yatoon_rating_alert', '1' ) ? 3 : 0;
    }

    /**
     * Low ratings from the last week that nobody has marked as followed up.
     *
     * @return array<object>
     */
    public static function low_ratings_to_follow_up( $limit = 5 ) {
        $threshold = self::alert_threshold();
        if ( ! $threshold ) {
            return array();
        }
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_reviews';
        if ( ! yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
            return array();
        }
        $done = array_map( 'absint', (array) get_option( 'yatoon_low_rating_followed_up', array() ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
        $rows = yatoon_db_get_results( $wpdb->prepare(
            "SELECT id, booking_id, customer_name, customer_email, service_name, staff_name, rating, review_text, submitted_at
             FROM {$table}
             WHERE rating > 0 AND rating <= %d AND status IN ('submitted','approved') AND submitted_at >= %s
             ORDER BY submitted_at DESC LIMIT 25",
            $threshold,
            wp_date( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS )
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = array_values( array_filter( (array) $rows, static function ( $row ) use ( $done ) {
            return ! in_array( absint( $row->id ), $done, true );
        } ) );
        return array_slice( $rows, 0, max( 1, (int) $limit ) );
    }

    public function handle_rating_followed_up() {
        check_admin_referer( 'yatoon_rating_followed_up' );
        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_die( esc_html__( 'Forbidden', 'yatoon-booking-system' ) );
        }
        $done   = array_map( 'absint', (array) get_option( 'yatoon_low_rating_followed_up', array() ) );
        $done[] = absint( $_POST['review_id'] ?? 0 );
        update_option( 'yatoon_low_rating_followed_up', array_slice( array_values( array_unique( array_filter( $done ) ) ), -300 ), false );
        wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=yatoon-dashboard' ) );
        exit;
    }

    /** Tell the team right away so they can reach out while the visit is fresh. */
    private function alert_low_rating( $review ) {
        $to = (string) get_option( 'yatoon_contact_email', '' );
        if ( ! is_email( $to ) ) {
            $to = (string) get_option( 'yatoon_business_email', get_option( 'admin_email' ) );
        }
        $name    = $review->customer_name ? $review->customer_name : __( 'A customer', 'yatoon-booking-system' );
        /* translators: 1: customer name, 2: star rating. */
        $subject = sprintf( __( '%1$s left a %2$d-star rating', 'yatoon-booking-system' ), $name, (int) $review->rating );
        $lines   = array(
            /* translators: %s: service and staff names. */
            sprintf( __( 'Visit: %s', 'yatoon-booking-system' ), trim( $review->service_name . ( $review->staff_name ? ' · ' . $review->staff_name : '' ) ) ),
            /* translators: %s: customer email address. */
            sprintf( __( 'Email: %s', 'yatoon-booking-system' ), $review->customer_email ),
            /* translators: %s: comment text. */
            sprintf( __( 'Comment: %s', 'yatoon-booking-system' ), '' !== trim( (string) $review->review_text ) ? $review->review_text : '—' ),
            '',
            __( 'A quick personal reply often turns an unhappy visit around. The customer can still review you anywhere they like; Yatoon never hides the Google review link.', 'yatoon-booking-system' ),
            '',
            admin_url( 'admin.php?page=yatoon-reviews' ),
        );
        wp_mail( $to, $subject, implode( "\n", $lines ) );
        if ( class_exists( 'YATOON_Web_Push' ) ) {
            YATOON_Web_Push::send_to( array( 'all_users' => true ), array(
                'title' => $subject,
                'body'  => wp_html_excerpt( (string) $review->review_text, 90, '…' ),
                'tag'   => 'yatoon-rating-' . absint( $review->id ),
                'url'   => admin_url( 'admin.php?page=yatoon-reviews' ),
            ) );
        }
    }

    // -------------------------------------------------------------------------
    // Schedule rating request after booking created
    // -------------------------------------------------------------------------

    public function schedule_rating_request( $booking ) {
        // Direct Google review requests and internal rating requests are two
        // different feedback journeys. Never send both for one appointment.
        if ( get_option( 'yatoon_rating_enabled', '0' ) !== '1' || get_option( 'yatoon_review_enabled', '1' ) === '1' ) { return;
        }
        if (empty($booking['customer_email']) || empty($booking['end_time'])) { return;
        }

        $booking_id = $booking['booking_id'] ?? '';
        if (empty($booking_id)) { return;
        }

        // Create review record with unique token
        $this->create_review_record($booking);

        $hours_after = max(1, intval(get_option('yatoon_rating_hours_after', 3)));
        $end_ts      = yatoon_local_datetime_timestamp( $booking['end_time'] );
if ( false === $end_ts ) { return;
        }
        $send_ts     = $end_ts + ( $hours_after * HOUR_IN_SECONDS );
        if ($send_ts > time() && !wp_next_scheduled('yatoon_send_rating_request', array($booking_id))) {
            wp_schedule_single_event($send_ts, 'yatoon_send_rating_request', array($booking_id));
        }
    }

    private function create_review_record( $booking ) {
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_reviews';

        $booking_id = absint($booking['booking_id'] ?? 0);
        if (!$booking_id) { return;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }

        // Don't duplicate
        $exists = yatoon_db_get_var($wpdb->prepare("SELECT id FROM $table WHERE booking_id = %d LIMIT 1", $booking_id));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ($exists) { return;
        }

        $token = wp_generate_password(32, false);

        yatoon_db_insert($table, array(
            'booking_id'    => $booking_id,
            'customer_name' => sanitize_text_field($booking['customer_name'] ?? ''),
            'customer_email'=> sanitize_email($booking['customer_email'] ?? ''),
            'service_name'  => sanitize_text_field($booking['service_name'] ?? ''),
            'staff_name'    => sanitize_text_field($booking['staff_name'] ?? ''),
            'token'         => $token,
            'status'        => 'pending',
        ));
    }

    // -------------------------------------------------------------------------
    // Send rating request email
    // -------------------------------------------------------------------------

    public function send_rating_email( $booking_id ) {
        // Respect the current journey choice even when this event was queued
        // before an administrator changed the notification settings.
        if ( get_option( 'yatoon_rating_enabled', '0' ) !== '1' || get_option( 'yatoon_review_enabled', '1' ) === '1' ) { return;
        }

        global $wpdb;
        $bookings_table = $wpdb->prefix . 'yatoon_bookings';
        $reviews_table  = $wpdb->prefix . 'yatoon_reviews';
        $services_table = $wpdb->prefix . 'yatoon_services';
        $staff_table    = $wpdb->prefix . 'yatoon_staff';

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $booking = yatoon_db_get_row($wpdb->prepare(
            "SELECT b.*, s.name AS service_name, st.name AS staff_name
             FROM $bookings_table b
             LEFT JOIN $services_table s ON s.id = b.service_id
             LEFT JOIN $staff_table st ON st.id = b.staff_id
             WHERE b.id = %d
             LIMIT 1",
            absint( $booking_id )
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if (!$booking || empty($booking->customer_email)) { return;
        }

        // Skip cancelled bookings
        // 4.9.1: case-insensitive, and no "how was your visit?" after a no-show.
        if (in_array(strtolower((string) $booking->status), array('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','canceled_by_customer','canceled_by_seller','declined','no_show'), true)) { return;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }

        $review = yatoon_db_get_row($wpdb->prepare(
            "SELECT * FROM $reviews_table WHERE booking_id = %d LIMIT 1", absint($booking_id)
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if (!$review) { return;
        }

        $business_name  = get_option('yatoon_business_name', get_bloginfo('name'));
        $primary_color  = get_option('yatoon_primary_color', '#C2185B');
        $submit_base    = home_url('/');
        $rating_subject = get_option('yatoon_rating_subject', __( 'How was your visit to {business_name}?', 'yatoon-booking-system' ));
        $rating_subject = str_replace('{business_name}', $business_name, $rating_subject);

        $first_name = explode(' ', (string) $booking->customer_name, 2)[0] ?: __( 'there', 'yatoon-booking-system' );

        // Build 5-star row
        $stars_html = '';
        $star_labels = self::star_labels();
        for ($i = 1; $i <= 5; $i++) {
            $url = add_query_arg(array(
                'yatoon_rate' => '1',
                'token'       => $review->token,
                'rating'      => $i,
            ), $submit_base);
            $stars_html .= '<a href="' . esc_url($url) . '" style="text-decoration:none;margin:0 4px;display:inline-block;">'
                . '<div style="width:52px;height:52px;border-radius:50%;border:1px solid ' . esc_attr( $primary_color ) . ';color:' . esc_attr( $primary_color ) . ';display:flex;align-items:center;justify-content:center;font-size:22px;line-height:52px;text-align:center;">'
                . '&#9733;'
                . '</div>'
                . '<div style="font-size:10px;text-align:center;color:#6b7280;margin-top:4px;">' . esc_html( $star_labels[ $i ] ) . '</div>'
                . '</a>';
        }

        $service_line = $booking->service_name ? '<p style="color:#6b7280;font-size:14px;margin:4px 0 0;">' . esc_html($booking->service_name) . ' · ' . esc_html(yatoon_format_local('M j', $booking->start_time)) . '</p>' : '';
        $html = '
<div style="font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',sans-serif;max-width:520px;margin:0 auto;padding:32px 24px;color:#111827;background:#fff;">
    <h2 style="font-size:22px;font-weight:700;margin:0 0 6px;">' . esc_html__( 'How was your visit?', 'yatoon-booking-system' ) . '</h2>
    <p style="font-size:15px;color:#374151;margin:0 0 24px;">' . sprintf( /* translators: 1: customer first name, 2: business name. */ esc_html__( 'Hi %1$s, thank you for visiting %2$s!', 'yatoon-booking-system' ), esc_html( $first_name ), '<strong>' . esc_html( $business_name ) . '</strong>' ) . '</p>
    ' . $service_line . '
    <p style="font-size:14px;color:#6b7280;margin:20px 0 16px;">' . esc_html__( 'Choose a star to share your experience:', 'yatoon-booking-system' ) . '</p>
    <div style="display:flex;justify-content:center;gap:8px;margin:0 0 28px;text-align:center;">' . $stars_html . '</div>
    ' . ( class_exists( 'YATOON_Intake' ) ? '<p style="text-align:center;margin:0 0 24px;"><a href="' . esc_url( YATOON_Intake::rebook_url( $booking ) ) . '" style="display:inline-block;border:1px solid ' . esc_attr( $primary_color ) . ';border-radius:8px;color:' . esc_attr( $primary_color ) . ';font-size:14px;font-weight:700;padding:11px 18px;text-decoration:none;">' . esc_html__( 'Book your next visit', 'yatoon-booking-system' ) . '</a></p>' : '' ) . '
    <p style="font-size:12px;color:#9ca3af;border-top:1px solid #f3f4f6;padding-top:16px;margin:0;">
        ' . sprintf( /* translators: %s: business name. */ esc_html__( 'This rating request was sent by %s. Reply to this email if you have questions.', 'yatoon-booking-system' ), esc_html( $business_name ) ) . '
    </p>
</div>';

        YATOON_Notifications::send_tracked_mail(
            $booking->customer_email,
            $rating_subject,
            $html,
            array( 'Content-Type: text/html; charset=UTF-8' ),
            array(),
            '',
            array(
                'booking_id'    => absint( $booking->id ),
                'service_id'    => absint( $booking->service_id ),
                'template_type' => 'star_rating',
            )
        );
    }

    // -------------------------------------------------------------------------
    // Handle public submission (tokenised URL click)
    // -------------------------------------------------------------------------

    public function handle_rating_submission() {
        if (empty($_GET['yatoon_rate']) || empty($_GET['token'])) { return;
        }

        $token  = sanitize_text_field(wp_unslash($_GET['token']));
        $rating = isset($_GET['rating']) ? min(5, max(1, intval($_GET['rating']))) : 0;

        global $wpdb;
        $table  = $wpdb->prefix . 'yatoon_reviews';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $review = yatoon_db_get_row($wpdb->prepare("SELECT * FROM $table WHERE token = %s LIMIT 1", $token));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        if (!$review) {
            wp_die(esc_html__('This rating link is invalid or has expired.', 'yatoon-booking-system'));
        }

        // GET requests never mutate review state: email security scanners
        // routinely prefetch every link in a message.
        if ($review->status === 'approved' || $review->status === 'submitted') {
            $this->render_thankyou_page($review);
            exit;
        }

        // A star clicked in the email is only a preselection. Persist it after
        // the customer confirms with the POST form below.
        if ( $rating ) { $review->rating = $rating;
        }
        // POST: additional text submitted
        $yatoon_request_method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
        if ( 'POST' === $yatoon_request_method && isset($_POST['yatoon_review_nonce'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified on the next line.
            if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['yatoon_review_nonce'])), 'yatoon_submit_review_' . $token)) {
                wp_die(esc_html__('Security check failed.', 'yatoon-booking-system'));
            }
            $text = sanitize_textarea_field(wp_unslash($_POST['review_text'] ?? ''));
            $new_rating = isset($_POST['rating']) ? min(5, max(1, intval($_POST['rating']))) : $review->rating;
            $auto_approve = get_option('yatoon_rating_auto_approve', '1') === '1';
            yatoon_db_update($table,
                array(
                    'rating'       => $new_rating,
                    'review_text'  => $text,
                    'status'       => $auto_approve ? 'approved' : 'submitted',
                    'submitted_at' => current_time('mysql'),
                ),
                array('token' => $token),
                array('%d', '%s', '%s', '%s'), array('%s')
            );
            $first_submit        = 'pending' === (string) $review->status;
            $review->rating      = $new_rating;
            $review->review_text = $text;
            $review->status      = $auto_approve ? 'approved' : 'submitted';
            $threshold           = self::alert_threshold();
            if ( $first_submit && $threshold && $new_rating <= $threshold ) {
                $this->alert_low_rating( $review );
            }
            $this->render_thankyou_page($review);
            exit;
        }

        $this->render_rating_form($review, $token);
        exit;
    }

    private function render_rating_form( $review, $token ) {
        $business_name = get_option('yatoon_business_name', get_bloginfo('name'));
        $primary_color = get_option('yatoon_primary_color', '#C2185B');
        $stars = self::star_labels();
        $current = intval($review->rating ?? 5);
        ?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php /* translators: %s: business name. */ echo esc_html( sprintf( __( 'Rate your visit - %s', 'yatoon-booking-system' ), $business_name ) ); ?></title>
<style>
*{box-sizing:border-box;margin:0;padding:0;}
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:#f9fafb;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:24px;}
.card{background:#fff;border-radius:16px;padding:36px 32px;max-width:460px;width:100%;box-shadow:0 4px 24px rgba(0,0,0,.08);}
h2{font-size:22px;font-weight:700;color:#111827;margin-bottom:6px;}
.sub{color:#6b7280;font-size:14px;margin-bottom:28px;}
.stars{display:flex;gap:10px;justify-content:center;margin-bottom:24px;}
.star-btn{background:none;border:2px solid #e5e7eb;border-radius:50%;width:52px;height:52px;font-size:22px;cursor:pointer;transition:all .15s;}
.star-btn.active,.star-btn:hover{border-color:<?php echo esc_attr($primary_color); ?>;background:<?php echo esc_attr($primary_color); ?>;color:#fff;}
textarea{width:100%;border:1px solid #e5e7eb;border-radius:8px;padding:12px;font-size:14px;font-family:inherit;min-height:100px;resize:vertical;margin-bottom:16px;color:#111827;}
textarea:focus{outline:none;border-color:<?php echo esc_attr($primary_color); ?>;}
.submit-btn{width:100%;background:<?php echo esc_attr($primary_color); ?>;color:#fff;border:none;border-radius:8px;padding:14px;font-size:16px;font-weight:600;cursor:pointer;}
.submit-btn:hover{opacity:.9;}
.star-label{text-align:center;font-size:13px;color:#6b7280;height:20px;margin-bottom:16px;}
</style>
</head>
<body>
<div class="card">
    <h2><?php esc_html_e( 'How was your visit?', 'yatoon-booking-system' ); ?></h2>
    <p class="sub"><?php /* translators: 1: customer first name, 2: business name. */ echo esc_html( sprintf( __( 'Hi %1$s, thank you for visiting %2$s!', 'yatoon-booking-system' ), explode( ' ', (string) $review->customer_name, 2 )[0] ?: __( 'there', 'yatoon-booking-system' ), $business_name ) ); ?></p>
    <form method="POST">
        <?php wp_nonce_field('yatoon_submit_review_' . $token, 'yatoon_review_nonce'); ?>
        <input type="hidden" name="yatoon_rate" value="1">
        <input type="hidden" name="token" value="<?php echo esc_attr($token); ?>">
        <input type="hidden" name="rating" id="rating-input" value="<?php echo esc_attr($current); ?>">
        <div class="stars">
            <?php for ($i = 1; $i <= 5; $i++): ?>
            <button type="button" class="star-btn<?php echo esc_attr( $i <= $current ? ' active' : '' ); ?>" data-val="<?php echo esc_attr( $i ); ?>">&#9733;</button>
            <?php endfor; ?>
        </div>
        <div class="star-label" id="star-label"><?php echo esc_html($stars[ $current ] ?? ''); ?></div>
        <textarea name="review_text" aria-label="<?php esc_attr_e( 'Your comments', 'yatoon-booking-system' ); ?>" placeholder="<?php esc_attr_e( 'Tell us more about your experience (optional)...', 'yatoon-booking-system' ); ?>"><?php echo esc_textarea($review->review_text ?? ''); ?></textarea>
        <button type="submit" class="submit-btn"><?php esc_html_e( 'Submit review', 'yatoon-booking-system' ); ?></button>
    </form>
</div>
<script>
const labels = <?php echo wp_json_encode( self::star_labels() ); ?>;
document.querySelectorAll('.star-btn').forEach(btn => {
    btn.addEventListener('click', () => {
        const val = parseInt(btn.dataset.val);
        document.getElementById('rating-input').value = val;
        document.getElementById('star-label').textContent = labels[val] || '';
        document.querySelectorAll('.star-btn').forEach((b,i) => {
            b.classList.toggle('active', i < val);
        });
    });
});
</script>
</body>
</html>
        <?php
    }

    private function render_thankyou_page( $review ) {
        $business_name  = get_option('yatoon_business_name', get_bloginfo('name'));
        $google_link    = get_option('yatoon_review_google_link', '');
        $primary_color  = get_option('yatoon_primary_color', '#C2185B');
        $rating         = intval($review->rating ?? 5);
        ?>
<!DOCTYPE html>
<html>
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php /* translators: %s: business name. */ echo esc_html( sprintf( __( 'Thank you - %s', 'yatoon-booking-system' ), $business_name ) ); ?></title>
<style>
body{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;background:#f9fafb;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:24px;}
.card{background:#fff;border-radius:16px;padding:48px 32px;max-width:420px;width:100%;box-shadow:0 4px 24px rgba(0,0,0,.08);text-align:center;}
.icon{font-size:48px;margin-bottom:16px;}
h2{font-size:24px;font-weight:700;color:#111827;margin-bottom:8px;}
p{color:#6b7280;font-size:15px;line-height:1.6;margin-bottom:24px;}
.google-btn{display:inline-block;background:<?php echo esc_attr($primary_color); ?>;color:#fff;padding:12px 28px;border-radius:8px;text-decoration:none;font-weight:600;font-size:15px;}
</style>
</head>
<body>
<div class="card">
    <div class="icon">🙏</div>
    <h2><?php esc_html_e( 'Thank you for your feedback', 'yatoon-booking-system' ); ?></h2>
    <p><?php /* translators: %d: star rating from 1 to 5. */ echo esc_html( sprintf( _n( 'Your %d-star rating has been received. Thank you for taking the time; it helps us improve.', 'Your %d-star rating has been received. Thank you for taking the time; it helps us improve.', $rating, 'yatoon-booking-system' ), $rating ) ); ?></p>
    <?php if ($google_link): ?>
    <p style="font-size:14px;color:#374151;"><?php esc_html_e( 'If you would like to share your experience publicly, you can leave an honest review on Google.', 'yatoon-booking-system' ); ?></p>
    <a href="<?php echo esc_url($google_link); ?>" target="_blank" rel="noopener noreferrer" class="google-btn"><?php esc_html_e( 'Share your feedback on Google', 'yatoon-booking-system' ); ?></a>
    <?php endif; ?>
    <?php
    $yatoon_rebook_booking = yatoon_db_get_row( $GLOBALS['wpdb']->prepare( "SELECT service_id, staff_id, is_any_staff FROM {$GLOBALS['wpdb']->prefix}yatoon_bookings WHERE id = %d", absint( $review->booking_id ?? 0 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
    if ( $yatoon_rebook_booking && class_exists( 'YATOON_Intake' ) ) :
        ?>
    <p style="margin:18px 0 0;"><a href="<?php echo esc_url( YATOON_Intake::rebook_url( $yatoon_rebook_booking ) ); ?>" style="display:inline-block;border:1px solid <?php echo esc_attr( $primary_color ); ?>;color:<?php echo esc_attr( $primary_color ); ?>;padding:11px 24px;border-radius:8px;text-decoration:none;font-weight:600;font-size:15px;"><?php esc_html_e( 'Book your next visit', 'yatoon-booking-system' ); ?></a></p>
    <?php endif; ?>
</div>
</body>
</html>
        <?php
    }

    // -------------------------------------------------------------------------
    // Shortcode [yatoon_reviews] - Pro only for public display
    // -------------------------------------------------------------------------


    // -------------------------------------------------------------------------
    // AJAX: admin review actions (approve / reject / feature / delete)
    // -------------------------------------------------------------------------

    public function ajax_review_action() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');
        if ( ! YATOON_Access::can( 'yatoon_manage_marketing' ) ) { wp_send_json_error();
        }

        global $wpdb;
        $table  = $wpdb->prefix . 'yatoon_reviews';
        $id     = absint($_POST['id'] ?? 0);
        $action = sanitize_key($_POST['review_action'] ?? '');

        if (!$id) { wp_send_json_error(array('message' => __( 'Missing ID', 'yatoon-booking-system' )));
        }

        switch ($action) {
            case 'approve':
                yatoon_db_update($table, array('status' => 'approved'), array('id' => $id));
                break;
            case 'reject':
                yatoon_db_update($table, array('status' => 'rejected'), array('id' => $id));
                break;
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            case 'feature':
                $current = yatoon_db_get_var($wpdb->prepare("SELECT is_featured FROM $table WHERE id = %d", $id));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                yatoon_db_update($table, array('is_featured' => $current ? 0 : 1), array('id' => $id));
                break;
            case 'delete':
                yatoon_db_delete($table, array('id' => $id));
                break;
            default:
                wp_send_json_error(array('message' => __( 'Unknown action', 'yatoon-booking-system' )));
        }

        wp_send_json_success();
    }
}
