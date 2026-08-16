<?php
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
/**
 * Yatoon Customer Portal
 *
 * Phone-based OTP login -> view / cancel / reschedule appointments + spending history.
 * Verification codes are sent via Twilio (already configured in plugin settings).
 * All booking data is fetched live from Square Customers + Bookings API.
 *
 * Shortcode: [yatoon_customer_portal]
 */

if (!defined('ABSPATH')) { exit;
}

class YATOON_Customer_Portal {
    private static $instance;

    /* Session key prefix */
    const SESSION_KEY  = 'yatoon_portal_customer';
    /* OTP transient prefix (stored in WP options via transients) */
    const OTP_PREFIX   = 'yatoon_otp_';
    /* OTP expiry in seconds */
    const OTP_TTL      = 600; // 10 minutes
    /* How far back to show bookings */
    const HISTORY_DAYS = 180;
    /* How far forward to show upcoming bookings */
    const FUTURE_DAYS  = 30;

    private YATOON_Square_API $square_api;

    public function __construct() {
        self::$instance = $this;
        $this->square_api = new YATOON_Square_API();

        // Shortcode
        add_shortcode('yatoon_customer_portal', array($this, 'render_shortcode'));

        // Enqueue assets only on pages that use the shortcode
        add_action('wp_enqueue_scripts', array($this, 'maybe_enqueue_assets'));

        // AJAX handlers (both logged-in and guest)
        $actions = array(
            'yatoon_portal_send_otp',
            'yatoon_portal_verify_otp',
            'yatoon_portal_logout',
            'yatoon_portal_get_bookings',
            'yatoon_portal_update_profile',
            'yatoon_portal_redeem_reward',
            'yatoon_portal_cancel_booking',
            'yatoon_portal_get_reschedule_slots',
            'yatoon_portal_reschedule_booking',
        );
        foreach ($actions as $action) {
            add_action('wp_ajax_' . $action, array($this, str_replace('yatoon_portal_', 'handle_', $action)));
            add_action('wp_ajax_nopriv_' . $action, array($this, str_replace('yatoon_portal_', 'handle_', $action)));
        }
    }

    public static function get_instance() {
        return self::$instance;
    }

    /* ═══════════════════════════════════════════════════════════════
       SESSION HELPERS
    ═══════════════════════════════════════════════════════════════ */

    private function start_session() {
        if (!session_id() && !headers_sent()) {
            if ( function_exists( 'ini_set' ) ) {
                // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- intentional session-hardening; PHP has no non-ini_set way to set these two directives, and removing them would weaken session security (fixation/cookie-theft protection) rather than just silence a linter warning.
                ini_set( 'session.use_strict_mode', '1' );
                // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- see above.
                ini_set( 'session.use_only_cookies', '1' );
            }
            session_set_cookie_params(array(
                'lifetime' => 0,
                'path'     => COOKIEPATH ? COOKIEPATH : '/',
                'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
                'secure'   => is_ssl(),
                'httponly' => true,
                'samesite' => 'Lax',
            ));
            session_start(); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.session_session_start -- only called within portal-specific methods, not on every page load
        }
    }

    private function set_customer_session( array $customer ) {
        $this->start_session();
        $_SESSION[ self::SESSION_KEY ] = $customer;
    }

    private function get_customer_session() {
        $this->start_session();
        return $_SESSION[ self::SESSION_KEY ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- data set by this plugin, not user input
    }

    private function clear_session() {
        $this->start_session();
        $_SESSION = array();
        if ( ini_get( 'session.use_cookies' ) ) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                array(
                    'expires'  => time() - HOUR_IN_SECONDS,
                    'path'     => $params['path'],
                    'domain'   => $params['domain'],
                    'secure'   => $params['secure'],
                    'httponly' => $params['httponly'],
                    'samesite' => 'Lax',
                )
            );
        }
        session_destroy();
    }

    private function get_request_ip() {
        return sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? 'unknown' ) );
    }

    private function get_otp_verify_key( $phone ) {
        return self::OTP_PREFIX . 'verify_' . md5( $phone . '|' . $this->get_request_ip() . '|' . session_id() );
    }

    private function clear_pending_login() {
        unset(
            $_SESSION['yatoon_portal_pending_phone'],
            $_SESSION['yatoon_portal_pending_email'],
            $_SESSION['yatoon_portal_pending_local_customer']
        );
    }

    private function is_local_only_mode() {
        return get_option('yatoon_active_platform', 'local') === 'local';
    }

    private function phones_match( string $phone_a, string $phone_b ) {
        $norm_a = $this->normalize_phone($phone_a);
        $norm_b = $this->normalize_phone($phone_b);
        return $norm_a && $norm_b && $norm_a === $norm_b;
    }

    private function get_local_customer_by_phone( string $phone ) {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results(
            "SELECT customer_name, customer_email, customer_phone
             FROM {$wpdb->prefix}yatoon_bookings
             WHERE customer_phone <> ''
             ORDER BY id DESC
             LIMIT 250"
        );

        foreach ($rows as $row) {
            if (!$this->phones_match($row->customer_phone ?? '', $phone)) {
                continue;
            }
            if (empty($row->customer_email) || !is_email($row->customer_email)) {
                continue;
            }

            return array(
                'phone'        => $this->normalize_phone($row->customer_phone),
                'email'        => sanitize_email($row->customer_email),
                'name'         => sanitize_text_field($row->customer_name ?: 'Valued Customer'),
                'square_id'    => null,
                'all_square_ids' => array(),
                'local_mode'   => true,
            );
        }

        return null;
    }

    private function get_local_booking_row( $booking_id, array $customer ) {
        global $wpdb;

        $booking = $wpdb->get_row($wpdb->prepare(
            "SELECT b.*, s.name AS service_name, s.duration_minutes, st.name AS staff_name
             FROM {$wpdb->prefix}yatoon_bookings b
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON b.service_id = s.id
             LEFT JOIN {$wpdb->prefix}yatoon_staff st ON b.staff_id = st.id
             WHERE b.id = %d
             LIMIT 1",
            intval($booking_id)
        ));

        if (!$booking) {
            return null;
        }

        $phone_match = !empty($customer['phone']) && $this->phones_match($booking->customer_phone ?? '', $customer['phone']);
        $email_match = !empty($customer['email']) && !empty($booking->customer_email) && strtolower($booking->customer_email) === strtolower($customer['email']);

        if (!$phone_match && !$email_match) {
            return null;
        }

        return $booking;
    }

    private function get_local_booking_timezone( $booking ) {
        $snapshot = trim( (string) ( $booking->booking_timezone ?? '' ) );
        if ( $snapshot !== '' ) {
            try {
                return new DateTimeZone( $snapshot );
            } catch ( Exception $e ) {
                // Legacy rows fall back to the current location/platform zone.
            }
        }
        return yatoon_timezone( $booking->location_id ?? null, 'local' );
    }

    private function get_local_booking_group( $booking ) {
        global $wpdb;
        if ( empty( $booking->group_booking_id ) ) {
            return array( $booking );
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_bookings
             WHERE group_booking_id = %s
               AND LOWER(COALESCE(status,'')) NOT IN ('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','declined','no_show')
             ORDER BY service_order ASC, start_time ASC, id ASC",
            $booking->group_booking_id
        ) );
        return $rows ?: array( $booking );
    }

    private function local_staff_window_available( $staff_id, DateTime $start, DateTime $end, array $group_rows ) {
        global $wpdb;
        $ids = array_map( static function ( $row ) {
 return intval( $row->id );
}, $group_rows );
        $exclude = $ids ? ' AND id NOT IN (' . implode( ',', $ids ) . ')' : '';
        $conflict = $wpdb->get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}yatoon_bookings
             WHERE staff_id = %d
               AND LOWER(COALESCE(status,'')) NOT IN ('cancelled','canceled','cancelled_by_customer','cancelled_by_seller','declined','no_show')
               AND start_time < %s AND end_time > %s {$exclude} LIMIT 1",
            intval( $staff_id ), $end->format( 'Y-m-d H:i:s' ), $start->format( 'Y-m-d H:i:s' )
        ) );
        return ! $conflict && ! YATOON_Business_Hours::has_staff_time_off_conflict( $staff_id, $start, $end, $start->getTimezone() );
    }

    private function get_local_group_reschedule_slots( $booking, $date ) {
        $rows = $this->get_local_booking_group( $booking );
        $tz   = $this->get_local_booking_timezone( $booking );
        $base = $rows[0];
        $base_old = new DateTime( $base->start_time, $tz );
        $ids = array_map( static function ( $row ) {
 return intval( $row->id );
}, $rows );
        $slots = YATOON_Business_Hours::get_available_slots_for_date(
            $date, intval( $base->service_id ), intval( $base->staff_id ), $ids, $tz
        );
        if ( count( $rows ) <= 1 ) { return $slots;
        }

        return array_values( array_filter( $slots, function ( $slot ) use ( $rows, $base_old, $tz ) {
            $new_base = new DateTime( $slot['datetime'], $tz );
            foreach ( $rows as $row ) {
                $old_start = new DateTime( $row->start_time, $tz );
                $old_end   = new DateTime( $row->end_time, $tz );
                $new_start = ( clone $new_base )->modify( ( $old_start->getTimestamp() - $base_old->getTimestamp() ) . ' seconds' );
                $new_end   = ( clone $new_start )->modify( ( $old_end->getTimestamp() - $old_start->getTimestamp() ) . ' seconds' );
                if ( ! $this->local_staff_window_available( $row->staff_id, $new_start, $new_end, $rows ) ) { return false;
                }
            }
            return true;
        } ) );
    }

    /* ═══════════════════════════════════════════════════════════════
       SHORTCODE RENDER
    ═══════════════════════════════════════════════════════════════ */

    public function render_shortcode( $atts ) {
        if ( class_exists( 'YATOON_Frontend' ) && YATOON_Frontend::get_instance() ) {
            YATOON_Frontend::get_instance()->render_frontend_assets();
        }
        $this->render_portal_css();
        $atts = shortcode_atts(array('class' => ''), $atts);
        $extra_class = esc_attr($atts['class']);

        ob_start();
        ?>
        <div id="sbs-portal-wrap" class="sbs-portal-wrap <?php echo esc_attr( $extra_class ); ?>">
            <div id="sbs-portal-inner">
                <!-- Content injected by JS after AJAX calls -->
                <div class="sbs-portal-loading" style="display:none;">
                    <span class="sbs-portal-spinner"></span>
                </div>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    public function maybe_enqueue_assets() {
        global $post;
        if (!$post) { return;
        }
        $needs_portal = has_shortcode($post->post_content, 'sbs_customer_portal') || has_shortcode($post->post_content, 'yatoon_customer_portal')
                     || has_shortcode($post->post_content, 'square_booking')
                     || ( function_exists( 'has_block' ) && has_block( 'yatoon/customer-portal', $post ) );
        if (!$needs_portal) { return;
        }
        $this->render_portal_css();
    }

    /**
     * Split out so render_shortcode() can also call it directly -- an
     * Elementor-embedded portal isn't detectable via has_shortcode()/
     * has_block() above (Elementor stores widget content separately, not as
     * text in post_content), so calling this at the point the shortcode
     * actually renders guarantees the CSS still loads for that case too.
     * Idempotent.
     */
    public function render_portal_css() {
        static $already_rendered = false;
        if ( $already_rendered ) { return;
        }
        $already_rendered = true;

        wp_enqueue_style(
            'sbs-portal-css',
            SBS_PLUGIN_URL . 'assets/css/customer-portal' . YATOON_ASSET_SUFFIX . '.css',
            array(),
            SBS_VERSION
        );
        wp_enqueue_style(
            'yatoon-apple-polish',
            SBS_PLUGIN_URL . 'assets/css/apple-polish' . YATOON_ASSET_SUFFIX . '.css',
            array('sbs-portal-css'),
            SBS_VERSION
        );
        wp_enqueue_style(
            'yatoon-design-system',
            SBS_PLUGIN_URL . 'assets/css/yatoon-design-system' . YATOON_ASSET_SUFFIX . '.css',
            array('yatoon-apple-polish'),
            SBS_VERSION
        );
        wp_add_inline_style('yatoon-apple-polish', yatoon_apple_polish_inline_css());
        wp_enqueue_script(
            'sbs-portal-js',
            SBS_PLUGIN_URL . 'assets/js/customer-portal' . YATOON_ASSET_SUFFIX . '.js',
            array('jquery'),
            SBS_VERSION,
            true
        );
        yatoon_set_script_i18n( 'sbs-portal-js' );

        $primary     = get_option('yatoon_portal_primary_color', get_option('yatoon_primary_color', '#ec4899'));
        $banner_bg   = get_option('yatoon_portal_banner_bg',   '#fdf2f8');
        $banner_text = get_option('yatoon_portal_banner_text', '#9d174d');
        $portal_text = static function ( $option, $fallback ) {
            $value = trim( (string) get_option( $option, '' ) );
            return $value !== '' ? $value : $fallback;
        };
        $book_new_url = trim( (string) get_option( 'yatoon_book_new_url', '' ) );
        if ( $book_new_url === '' ) {
            $booking_page_id = absint( get_option( 'yatoon_booking_page_id', 0 ) );
            $book_new_url = $booking_page_id ? get_permalink( $booking_page_id ) : '';
        }
        wp_localize_script('sbs-portal-js', 'yatoonPortal', array(
            'ajaxurl'      => admin_url('admin-ajax.php'),
            'nonce'        => wp_create_nonce('yatoon_portal_nonce'),
            'primaryColor' => $primary,
            'bannerBg'     => $banner_bg,
            'bannerText'   => $banner_text,
            'bookingPage'  => get_permalink(),
            'bookNewUrl'   => esc_url_raw( $book_new_url ),
            'strings'      => array(
                'sendCode'        => $portal_text( 'yatoon_portal_btn_label', 'Request Sign In Code' ),
                'verifying'       => __('Verifying...', 'yatoon-booking-system'),
                'sending'         => __('Sending...', 'yatoon-booking-system'),
                'codeSent'        => __('Verification code sent to your email:', 'yatoon-booking-system'),
                'loginTitle'      => $portal_text( 'yatoon_portal_login_title', 'My Appointments' ),
                'loginBrand'      => get_option('yatoon_portal_login_brand', ''),
                'loginSubtitle'   => $portal_text( 'yatoon_portal_login_subtitle', 'Enter your mobile phone number. We\'ll send a code to your email on file.' ),
                'phonePlaceholder'=> __('Mobile phone (e.g. 317-555-1234)', 'yatoon-booking-system'),
                'codePlaceholder' => __('6-digit code', 'yatoon-booking-system'),
                'verify'          => __('Verify & Sign In', 'yatoon-booking-system'),
                'logout'          => __('Sign Out', 'yatoon-booking-system'),
                'upcoming'        => __('Upcoming Appointments', 'yatoon-booking-system'),
                'past'            => __('Past Appointments', 'yatoon-booking-system'),
                'spending'        => __('Spending History', 'yatoon-booking-system'),
                'noUpcoming'      => __('No upcoming appointments.', 'yatoon-booking-system'),
                'noPast'          => __('No past appointments found.', 'yatoon-booking-system'),
                'cancel'          => __('Cancel Appointment', 'yatoon-booking-system'),
                'reschedule'      => __('Reschedule', 'yatoon-booking-system'),
                'confirmCancel'   => __('Are you sure you want to cancel this appointment?', 'yatoon-booking-system'),
                'cancelSuccess'   => __('Appointment cancelled successfully.', 'yatoon-booking-system'),
                'rescheduleTitle' => __('Choose a New Time', 'yatoon-booking-system'),
                'bookNew'         => __('Book New Appointment', 'yatoon-booking-system'),
                'rebook'          => __('Book Again', 'yatoon-booking-system'),
                'totalSpent'      => __('Total Spent', 'yatoon-booking-system'),
                'visits'          => __('Visits', 'yatoon-booking-system'),
                'resendCode'      => __('Resend code', 'yatoon-booking-system'),
                'changePhone'     => __('Change phone number', 'yatoon-booking-system'),
            ),
        ));
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: SEND OTP
       Flow: customer enters phone -> look up in Square -> send OTP
             to the email address Square has on file for that number.
    ═══════════════════════════════════════════════════════════════ */

    public function handle_send_otp() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');

        $raw_phone = isset($_POST['phone']) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '';
        $phone     = $this->normalize_phone($raw_phone);

        if (!$phone) {
            wp_send_json_error(array('message' => __('Please enter a valid US phone number.', 'yatoon-booking-system')));
        }

        // Rate limit by both account identifier and source IP.
        $rate_key   = self::OTP_PREFIX . 'rate_' . md5($phone);
        $ip_rate_key = self::OTP_PREFIX . 'rate_ip_' . md5( $this->get_request_ip() );
        $rate_count = (int) get_transient($rate_key);
        $ip_rate_count = (int) get_transient( $ip_rate_key );
        if ($rate_count >= 3 || $ip_rate_count >= 12) {
            wp_send_json_error(array('message' => __('Too many attempts. Please wait a few minutes and try again.', 'yatoon-booking-system')));
        }
        set_transient($rate_key, $rate_count + 1, self::OTP_TTL);
        set_transient( $ip_rate_key, $ip_rate_count + 1, self::OTP_TTL );

        $email = '';
        $local_customer = null;

        if ($this->is_local_only_mode()) {
            $local_customer = $this->get_local_customer_by_phone($phone);
            $email = $local_customer['email'] ?? '';
        } else {
            // -- Look up customer in Square by phone --------------------------
            $sq_resp     = $this->square_api->search_customers(null, $phone);
            $customers   = ( !is_wp_error($sq_resp) && !empty($sq_resp['customers']) ) ? $sq_resp['customers'] : array();
            $sq_customer = $customers[0] ?? null;
            $email       = $sq_customer['email_address'] ?? '';

            if (!$email || !is_email($email)) {
                wp_send_json_error(array(
                    'message' => __('We could not find an appointment with that phone number. Please contact us for help.', 'yatoon-booking-system'),
                ));
            }
        }

        if (!$email || !is_email($email)) {
            wp_send_json_error(array(
                'message' => __('We could not find an appointment with that phone number. Please contact us for help.', 'yatoon-booking-system'),
            ));
        }

        // Generate & store OTP keyed to phone.
        $this->start_session();
        $otp     = sprintf('%06d', random_int(100000, 999999));
        $otp_key = self::OTP_PREFIX . md5($phone);
        set_transient($otp_key, wp_hash_password($otp), self::OTP_TTL);
        delete_transient( $this->get_otp_verify_key( $phone ) );

        // Store phone + masked email in session
        $_SESSION['yatoon_portal_pending_phone'] = $phone;
        $_SESSION['yatoon_portal_pending_email'] = $email; // used in verify step
        if ($local_customer) {
            $_SESSION['yatoon_portal_pending_local_customer'] = $local_customer;
        } else {
            unset($_SESSION['yatoon_portal_pending_local_customer']);
        }

        // -- Send verification email via wp_mail --------------------------
        $biz_name  = get_option('blogname', '');
        $biz_email = get_option('admin_email');
        /* translators: %s: business name. */
        $subject   = sprintf(__('[%s] Your verification code', 'yatoon-booking-system'), $biz_name);
        $body      = $this->build_otp_email($biz_name, $otp);

        $mail_content_type_filter = static function () {
 return 'text/html';
};
        add_filter('wp_mail_content_type', $mail_content_type_filter);
        $sent = wp_mail($email, $subject, $body, array(
            'From: ' . $biz_name . ' <' . $biz_email . '>',
            'Reply-To: ' . $biz_email,
        ));
        remove_filter('wp_mail_content_type', $mail_content_type_filter);

        if (!$sent) {
            wp_send_json_error(array('message' => __('Failed to send email. Please try again or contact us.', 'yatoon-booking-system')));
        }

        // Return masked email so front-end can display "Code sent to j***@gmail.com"
        $masked = $this->mask_email($email);
        wp_send_json_success(array(
			/* translators: %s: masked customer email address. */
			'message'      => sprintf(__('Verification code sent to %s', 'yatoon-booking-system'), $masked),
            'masked_email' => $masked,
        ));
    }

    /** Mask email for display: john@gmail.com -> j***@gmail.com */
    private function mask_email( string $email ) {
        [$local, $domain] = explode('@', $email, 2);
        $masked_local = substr($local, 0, 1) . str_repeat('*', max(strlen($local) - 1, 3));
        return $masked_local . '@' . $domain;
    }

    /** Build HTML verification email body */
    private function build_otp_email( string $biz_name, string $otp ) {
        $primary     = get_option('yatoon_portal_primary_color', get_option('yatoon_primary_color', '#ec4899'));
        $banner_bg   = get_option('yatoon_portal_banner_bg',   '#fdf2f8');
        $banner_text = get_option('yatoon_portal_banner_text', '#9d174d');
        return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f9fafb;font-family:-apple-system,BlinkMacSystemFont,Segoe UI,sans-serif;">
<table width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:40px 16px;">
<table width="520" cellpadding="0" cellspacing="0" style="background:#fff;border-radius:16px;overflow:hidden;box-shadow:0 4px 20px rgba(0,0,0,.08);">
  <tr><td style="background:' . esc_attr($primary) . ';padding:28px 32px;text-align:center;">
    <h1 style="margin:0;color:#fff;font-size:22px;font-weight:700;">' . esc_html($biz_name) . '</h1>
  </td></tr>
  <tr><td style="padding:36px 32px;text-align:center;">
    <p style="margin:0 0 8px;font-size:15px;color:#374151;">Your verification code is:</p>
    <div style="display:inline-block;background:#f3f4f6;border-radius:12px;padding:18px 36px;margin:16px 0;">
      <span style="font-size:38px;font-weight:800;letter-spacing:10px;color:' . esc_attr($primary) . ';">' . esc_html($otp) . '</span>
    </div>
    <p style="margin:16px 0 0;font-size:13px;color:#9ca3af;">This code expires in <strong>10 minutes</strong>.<br>If you did not request this, you can ignore this email.</p>
  </td></tr>
  <tr><td style="padding:20px 32px;border-top:1px solid #f0f0f0;text-align:center;">
    <p style="margin:0;font-size:12px;color:#d1d5db;">&copy; ' . gmdate('Y') . ' ' . esc_html($biz_name) . '</p>
  </td></tr>
</table></td></tr></table></body></html>';
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: VERIFY OTP
    ═══════════════════════════════════════════════════════════════ */

    public function handle_verify_otp() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');

        $this->start_session();
        $phone = $_SESSION['yatoon_portal_pending_phone'] ?? '';
        $code  = isset($_POST['code']) ? preg_replace('/\D/', '', $_POST['code']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash

        if (!$phone || !$code) {
            wp_send_json_error(array('message' => __('Session expired. Please request a new code.', 'yatoon-booking-system')));
        }

        $otp_key = self::OTP_PREFIX . md5($phone);
        $stored  = get_transient($otp_key);
        $verify_key = $this->get_otp_verify_key( $phone );
        $failed_attempts = (int) get_transient( $verify_key );

        $valid_code = $stored && (
            wp_check_password( $code, $stored )
            || ( is_string( $stored ) && hash_equals( $stored, $code ) )
        );

        if (!$valid_code) {
            ++$failed_attempts;
            set_transient( $verify_key, $failed_attempts, self::OTP_TTL );
            if ( $failed_attempts >= 6 ) {
                delete_transient( $otp_key );
                delete_transient( $verify_key );
                $this->clear_pending_login();
                wp_send_json_error(array('message' => __('Too many incorrect codes. Please request a new code.', 'yatoon-booking-system')));
            }
            wp_send_json_error(array('message' => __('Invalid or expired code. Please try again.', 'yatoon-booking-system')));
        }

        // Valid - delete OTP
        delete_transient($otp_key);
        delete_transient($verify_key);

        if ($this->is_local_only_mode()) {
            $customer = $_SESSION['yatoon_portal_pending_local_customer'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            if (!$customer) {
                wp_send_json_error(array('message' => __('Session expired. Please request a new code.', 'yatoon-booking-system')));
            }
        } else {
            // Re-fetch Square customer by phone - collect ALL matching IDs
            $sq_resp     = $this->square_api->search_customers(null, $phone);
            $customers   = ( !is_wp_error($sq_resp) && !empty($sq_resp['customers']) ) ? $sq_resp['customers'] : array();
            $sq_customer = !empty($customers) ? $customers[0] : null;
            // Collect all customer IDs associated with this phone
            $all_square_ids = array();
            foreach ($customers as $c) {
                if (!empty($c['id'])) { $all_square_ids[] = $c['id'];
                }
            }

            $customer = array(
                'phone'          => $phone,
                'email'          => isset($sq_customer['email_address']) ? $sq_customer['email_address'] : ( isset($_SESSION['yatoon_portal_pending_email']) ? $_SESSION['yatoon_portal_pending_email'] : '' ),
                'square_id'      => isset($sq_customer['id']) ? $sq_customer['id'] : null,
                'all_square_ids' => $all_square_ids,
                'name'           => trim(( isset($sq_customer['given_name']) ? $sq_customer['given_name'] : '' ) . ' ' . ( isset($sq_customer['family_name']) ? $sq_customer['family_name'] : '' )),
                'local_mode'     => false,
            );
            if (!$customer['name']) { $customer['name'] = 'Valued Customer';
            }
        }

        session_regenerate_id( true );
        $this->set_customer_session($customer);
        $this->clear_pending_login();

        wp_send_json_success(array('customer' => $customer));
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: LOGOUT
    ═══════════════════════════════════════════════════════════════ */

    public function handle_logout() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');
        $this->clear_session();
        wp_send_json_success();
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: GET BOOKINGS + SPENDING
    ═══════════════════════════════════════════════════════════════ */

    private function wallet_table_exists( $table ) {
        global $wpdb;
        return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === (string) $table;
    }

    private function get_portal_client( array $customer ) {
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_clients';
        if ( ! $this->wallet_table_exists( $table ) ) { return null;
        }
        $email = strtolower( sanitize_email( $customer['email'] ?? '' ) );
        $phone = $this->normalize_phone( $customer['phone'] ?? '' );
        $rows  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY id DESC LIMIT 500" );
        foreach ( (array) $rows as $row ) {
            $email_match = $email && ! empty( $row->customer_email ) && strtolower( $row->customer_email ) === $email;
            $phone_match = $phone && ! empty( $row->customer_phone ) && $this->phones_match( $row->customer_phone, $phone );
            if ( $email_match || $phone_match ) { return $row;
            }
        }
        return null;
    }

    private function get_booking_portal_actions( $booking, $is_upcoming ) {
        $payment_status = sanitize_key( (string) ( $booking->payment_status ?? 'unpaid' ) );
        $token          = (string) ( $booking->manage_token ?? '' );
        $booking_id     = absint( $booking->id ?? 0 );
        $unpaid         = in_array( $payment_status, array( '', 'unpaid', 'pending', 'deposit_required', 'deposit_paid' ), true );
        $pay_url        = '';
        $invoice_url    = '';

        if ( $is_upcoming && $unpaid && $booking_id && $token ) {
            $configured = trim( (string) get_option( 'yatoon_payment_request_url', '' ) );
            if ( $configured !== '' ) {
                $pay_url = add_query_arg( array( 'booking' => $booking_id, 'token' => $token ), $configured );
            } elseif ( class_exists( 'Yatoon_Manage_Booking' ) ) {
                $pay_url = Yatoon_Manage_Booking::get_manage_url( $token );
            }
        }
        if ( get_option( 'yatoon_invoice_enabled', '0' ) === '1' && $booking_id && $token && class_exists( 'YATOON_Invoice' ) ) {
            $invoice_url = YATOON_Invoice::get_download_url( $booking_id, $token );
        }

        return array( 'pay_url' => esc_url_raw( $pay_url ), 'invoice_url' => esc_url_raw( $invoice_url ) );
    }

    /** Build the portal wallet only from records belonging to the verified customer. */
    private function get_wallet_payload( array $customer ) {
        global $wpdb;
        $email = strtolower( sanitize_email( $customer['email'] ?? '' ) );
        $phone = $this->normalize_phone( $customer['phone'] ?? '' );
        $matches = function ( $row ) use ( $email, $phone ) {
            $row_email = strtolower( sanitize_email( $row->customer_email ?? $row->recipient_email ?? '' ) );
            $row_phone = (string) ( $row->customer_phone ?? '' );
            return ( $email && $row_email && $email === $row_email ) || ( $phone && $row_phone && $this->phones_match( $row_phone, $phone ) );
        };

        $wallet = array(
            'gift_cards'      => array( 'enabled' => get_option( 'yatoon_gift_card_enabled', '1' ) === '1', 'balance' => '$0.00', 'count' => 0, 'items' => array() ),
            'packages'        => array( 'enabled' => false, 'remaining' => 0, 'items' => array(), 'history' => array() ),
            'membership'      => array( 'enabled' => false, 'items' => array(), 'history' => array() ),
            'loyalty'         => array( 'enabled' => get_option( 'yatoon_loyalty_enabled', '0' ) === '1', 'points' => 0, 'next_reward' => '', 'rewards' => array() ),
            'profile'         => array( 'name' => sanitize_text_field( $customer['name'] ?? '' ), 'email' => $email, 'phone' => sanitize_text_field( $customer['phone'] ?? '' ), 'preferences' => '' ),
            'balance_due'     => '$0.00',
            'payment_history' => array(),
        );

        $gift_table = $wpdb->prefix . 'yatoon_gift_cards';
        if ( $email && $this->wallet_table_exists( $gift_table ) ) {
            $cards = $wpdb->get_results( $wpdb->prepare(
                "SELECT code,balance,status,expires_at FROM {$gift_table} WHERE (LOWER(recipient_email)=%s OR (recipient_email='' AND LOWER(purchased_email)=%s)) AND status='active' ORDER BY created_at DESC LIMIT 20",
                $email,
                $email
            ) );
            $gift_balance = 0.0;
            foreach ( (array) $cards as $card ) {
                $gift_balance += max( 0, (float) $card->balance );
                $wallet['gift_cards']['items'][] = array(
                    'label'   => '•••• ' . substr( preg_replace( '/[^A-Z0-9]/i', '', (string) $card->code ), -4 ),
                    'balance' => '$' . number_format( (float) $card->balance, 2 ),
                    'expires' => $card->expires_at ? mysql2date( get_option( 'date_format' ), $card->expires_at ) : '',
                );
            }
            $wallet['gift_cards']['count']   = count( $wallet['gift_cards']['items'] );
            $wallet['gift_cards']['balance'] = '$' . number_format( $gift_balance, 2 );
        }

        $package_table = $wpdb->prefix . 'yatoon_customer_packages';
        if ( $this->wallet_table_exists( $package_table ) ) {
            $wallet['packages']['enabled'] = true;
            $rows = $wpdb->get_results( "SELECT cp.*,p.name AS item_name FROM {$package_table} cp LEFT JOIN {$wpdb->prefix}yatoon_packages p ON p.id=cp.package_id ORDER BY cp.id DESC LIMIT 250" );
            foreach ( (array) $rows as $row ) {
                if ( ! $matches( $row ) ) { continue;
                }
                $remaining = max( 0, (int) $row->remaining_visits );
                $item = array( 'name' => $row->item_name ?: __( 'Service package', 'yatoon-booking-system' ), 'remaining' => $remaining, 'total' => max( 0, (int) $row->purchased_visits ), 'status' => sanitize_key( $row->status ), 'purchased' => $row->created_at ? mysql2date( get_option( 'date_format' ), $row->created_at ) : '', 'expires' => $row->expires_at ? mysql2date( get_option( 'date_format' ), $row->expires_at ) : '' );
                $wallet['packages']['history'][] = $item;
                if ( $row->status === 'active' && $remaining > 0 ) {
                    $wallet['packages']['remaining'] += $remaining;
                    $wallet['packages']['items'][] = $item;
                }
            }
        }

        $membership_table = $wpdb->prefix . 'yatoon_customer_memberships';
        if ( $this->wallet_table_exists( $membership_table ) ) {
            $wallet['membership']['enabled'] = true;
            $rows = $wpdb->get_results( "SELECT cm.*,m.name AS item_name FROM {$membership_table} cm LEFT JOIN {$wpdb->prefix}yatoon_memberships m ON m.id=cm.membership_id ORDER BY cm.id DESC LIMIT 250" );
            foreach ( (array) $rows as $row ) {
                if ( ! $matches( $row ) ) { continue;
                }
                $item = array( 'name' => $row->item_name ?: __( 'Membership', 'yatoon-booking-system' ), 'status' => sanitize_key( $row->status ), 'started' => $row->starts_at ? mysql2date( get_option( 'date_format' ), $row->starts_at ) : '', 'expires' => $row->expires_at ? mysql2date( get_option( 'date_format' ), $row->expires_at ) : '' );
                $wallet['membership']['history'][] = $item;
                if ( $row->status === 'active' ) { $wallet['membership']['items'][] = $item;
                }
            }
        }

        $clients_table = $wpdb->prefix . 'yatoon_clients';
        if ( $wallet['loyalty']['enabled'] && $this->wallet_table_exists( $clients_table ) ) {
            $clients = $wpdb->get_results( "SELECT customer_name,customer_email,customer_phone,preferences,loyalty_points FROM {$clients_table} ORDER BY id DESC LIMIT 500" );
            foreach ( (array) $clients as $client ) {
                if ( $matches( $client ) ) {
                    $wallet['loyalty']['points'] = max( 0, (int) $client->loyalty_points );
                    $wallet['profile']['name'] = sanitize_text_field( $client->customer_name ?: $wallet['profile']['name'] );
                    $wallet['profile']['preferences'] = sanitize_textarea_field( $client->preferences ?? '' );
                    break;
                }
            }
            $rewards_table = $wpdb->prefix . 'yatoon_loyalty_rewards';
            if ( $this->wallet_table_exists( $rewards_table ) ) {
                $rewards = $wpdb->get_results( "SELECT id,name,points_required,discount_type,discount_value FROM {$rewards_table} WHERE is_enabled=1 ORDER BY points_required ASC LIMIT 30" );
                foreach ( (array) $rewards as $reward ) {
                    $eligible = $wallet['loyalty']['points'] >= (int) $reward->points_required;
                    $wallet['loyalty']['rewards'][] = array( 'id' => (int) $reward->id, 'name' => sanitize_text_field( $reward->name ), 'points' => (int) $reward->points_required, 'eligible' => $eligible, 'value' => $reward->discount_type === 'percent' ? rtrim( rtrim( number_format( (float) $reward->discount_value, 2 ), '0' ), '.' ) . '%' : '$' . number_format( (float) $reward->discount_value, 2 ) );
                    if ( ! $eligible && $wallet['loyalty']['next_reward'] === '' ) { $wallet['loyalty']['next_reward'] = sprintf( __( '%1$s at %2$d points', 'yatoon-booking-system' ), $reward->name, $reward->points_required );
                    }
                }
            }
        }

        $booking_table = $wpdb->prefix . 'yatoon_bookings';
        if ( $this->wallet_table_exists( $booking_table ) ) {
            $rows = $wpdb->get_results( "SELECT id,customer_email,customer_phone,start_time,total_price,tip_amount,payment_status,status FROM {$booking_table} ORDER BY start_time DESC LIMIT 500" );
            $due = 0.0;
            foreach ( (array) $rows as $row ) {
                if ( ! $matches( $row ) ) { continue;
                }
                $status = strtolower( (string) $row->status );
                if ( in_array( $status, array( 'cancelled','canceled','cancelled_by_customer','cancelled_by_seller','declined' ), true ) ) { continue;
                }
                $payment = sanitize_key( (string) $row->payment_status );
                $amount = max( 0, (float) $row->total_price + (float) $row->tip_amount );
                $is_future = mysql2date( 'U', $row->start_time, false ) >= current_time( 'timestamp' );
                if ( $is_future && in_array( $payment, array( '', 'unpaid', 'pending', 'deposit_required' ), true ) ) { $due += $amount;
                }
                if ( count( $wallet['payment_history'] ) < 10 && ! in_array( $payment, array( '', 'unpaid', 'pending' ), true ) ) {
                    $wallet['payment_history'][] = array( 'date' => mysql2date( get_option( 'date_format' ), $row->start_time ), 'amount' => '$' . number_format( $amount, 2 ), 'status' => ucwords( str_replace( '_', ' ', $payment ) ) );
                }
            }
            $wallet['balance_due'] = '$' . number_format( $due, 2 );
        }

        return $wallet;
    }

    public function handle_update_profile() {
        check_ajax_referer( 'yatoon_portal_nonce', 'nonce' );
        $customer = $this->get_customer_session();
        if ( ! $customer ) { wp_send_json_error( array( 'code' => 'not_logged_in' ) );
        }

        $name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
        $preferences = sanitize_textarea_field( wp_unslash( $_POST['preferences'] ?? '' ) );
        if ( $name === '' || strlen( $name ) > 240 ) {
            wp_send_json_error( array( 'message' => __( 'Please enter a valid name.', 'yatoon-booking-system' ) ) );
        }
        if ( strlen( $preferences ) > 2000 ) {
            wp_send_json_error( array( 'message' => __( 'Preferences must be 1,000 characters or fewer.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $client = $this->get_portal_client( $customer );
        $saved = false;
        if ( $client ) {
            $saved = $wpdb->update( $wpdb->prefix . 'yatoon_clients', array( 'customer_name' => $name, 'preferences' => $preferences ), array( 'id' => (int) $client->id ), array( '%s', '%s' ), array( '%d' ) ) !== false;
        } elseif ( $this->wallet_table_exists( $wpdb->prefix . 'yatoon_clients' ) ) {
            $saved = (bool) $wpdb->insert( $wpdb->prefix . 'yatoon_clients', array( 'customer_name' => $name, 'customer_email' => sanitize_email( $customer['email'] ?? '' ), 'customer_phone' => sanitize_text_field( $customer['phone'] ?? '' ), 'preferences' => $preferences ), array( '%s', '%s', '%s', '%s' ) );
        }
        if ( ! $saved ) { wp_send_json_error( array( 'message' => __( 'Profile could not be saved. Please try again.', 'yatoon-booking-system' ) ) );
        }
        $customer['name'] = $name;
        $this->set_customer_session( $customer );
        wp_send_json_success( array( 'message' => __( 'Profile saved.', 'yatoon-booking-system' ), 'customer' => $customer ) );
    }

    public function handle_redeem_reward() {
        check_ajax_referer( 'yatoon_portal_nonce', 'nonce' );
        $customer = $this->get_customer_session();
        if ( ! $customer ) { wp_send_json_error( array( 'code' => 'not_logged_in' ) );
        }
        if ( get_option( 'yatoon_loyalty_enabled', '0' ) !== '1' ) { wp_send_json_error( array( 'message' => __( 'Rewards are not enabled.', 'yatoon-booking-system' ) ) );
        }

        $reward_id = absint( $_POST['reward_id'] ?? 0 );
        global $wpdb;
        $client = $this->get_portal_client( $customer );
        $rewards_table = $wpdb->prefix . 'yatoon_loyalty_rewards';
        $ledger_table  = $wpdb->prefix . 'yatoon_loyalty_ledger';
        if ( ! $client || ! $this->wallet_table_exists( $rewards_table ) || ! $this->wallet_table_exists( $ledger_table ) ) {
            wp_send_json_error( array( 'message' => __( 'Reward account not found.', 'yatoon-booking-system' ) ) );
        }
        $reward = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$rewards_table} WHERE id=%d AND is_enabled=1 LIMIT 1", $reward_id ) );
        if ( ! $reward ) { wp_send_json_error( array( 'message' => __( 'Reward not found.', 'yatoon-booking-system' ) ) );
        }

        $rate_key = 'yatoon_portal_reward_' . md5( session_id() . '|' . $reward_id );
        if ( get_transient( $rate_key ) ) { wp_send_json_error( array( 'message' => __( 'Please wait a moment before trying again.', 'yatoon-booking-system' ) ) );
        }
        set_transient( $rate_key, 1, 5 );

        $points = max( 0, (int) $reward->points_required );
        $updated = $wpdb->query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}yatoon_clients SET loyalty_points=loyalty_points-%d WHERE id=%d AND loyalty_points>=%d",
            $points,
            (int) $client->id,
            $points
        ) );
        if ( (int) $updated !== 1 ) { wp_send_json_error( array( 'message' => __( 'Not enough points for this reward.', 'yatoon-booking-system' ) ) );
        }

        $claim = 'YR-' . strtoupper( wp_generate_password( 8, false, false ) );
        $inserted = $wpdb->insert( $ledger_table, array(
            'client_id' => (int) $client->id, 'customer_name' => $client->customer_name, 'customer_email' => $client->customer_email,
            'customer_phone' => $client->customer_phone, 'points_change' => -$points, 'reason' => 'redeemed', 'reward_id' => $reward_id,
            'note' => sprintf( 'Customer portal claim %s: %s', $claim, $reward->name ), 'created_at' => current_time( 'mysql' ),
        ), array( '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s' ) );
        if ( ! $inserted ) {
            $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_clients SET loyalty_points=loyalty_points+%d WHERE id=%d", $points, (int) $client->id ) );
            wp_send_json_error( array( 'message' => __( 'The reward could not be redeemed. Your points were restored.', 'yatoon-booking-system' ) ) );
        }

        wp_send_json_success( array( 'message' => __( 'Reward redeemed. Show the claim reference at checkout.', 'yatoon-booking-system' ), 'claim' => $claim, 'new_balance' => max( 0, (int) $client->loyalty_points - $points ) ) );
    }

    public function handle_get_bookings() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');

        $customer = $this->get_customer_session();
        if (!$customer) {
            wp_send_json_error(array('code' => 'not_logged_in'));
        }

        $timezone = yatoon_timezone_string();
        $tz       = new DateTimeZone($timezone);
        $now      = new DateTime('now', $tz);

        if ($this->is_local_only_mode()) {
            $local = $this->get_local_bookings_payload($customer, $tz, $now);
            wp_send_json_success($local);
        }

        // Square API max 31 days per request - split into 30-day chunks
        $sq_bookings = array();
        $chunk_days  = 28; // safe under 31-day limit
        $total_past  = self::HISTORY_DAYS;
        $total_future= self::FUTURE_DAYS;

        // Past chunks (oldest to newest)
        for ($offset = $total_past; $offset > 0; $offset -= $chunk_days) {
            $chunk_start = ( clone $now )->modify('-' . $offset . ' days')->setTimezone( new DateTimeZone('UTC') )->format('Y-m-d\TH:i:s\Z');
            $chunk_end   = ( clone $now )->modify('-' . max(0, $offset - $chunk_days) . ' days')->setTimezone( new DateTimeZone('UTC') )->format('Y-m-d\TH:i:s\Z');
            $chunk       = $this->fetch_customer_bookings($customer['square_id'], $chunk_start, $chunk_end, isset($customer['email']) ? $customer['email'] : '');
            $sq_bookings = array_merge($sq_bookings, $chunk);
        }
        // Future chunk
        $future_start = ( clone $now )->setTimezone( new DateTimeZone('UTC') )->format('Y-m-d\TH:i:s\Z');
        $future_end   = ( clone $now )->modify('+' . $total_future . ' days')->setTimezone( new DateTimeZone('UTC') )->format('Y-m-d\TH:i:s\Z');
        $chunk        = $this->fetch_customer_bookings($customer['square_id'], $future_start, $future_end, isset($customer['email']) ? $customer['email'] : '');
        $sq_bookings  = array_merge($sq_bookings, $chunk);

        $upcoming = array();
        $past     = array();
        $total_spent = 0.0;
        $visit_count = 0;

        foreach ($sq_bookings as $sb) {
            $formatted = $this->format_booking($sb, $tz, $now);
            if (!$formatted) { continue;
            }

            if ($formatted['is_upcoming']) {
                $upcoming[] = $formatted;
            } else {
                $past[] = $formatted;
                if ( ! $formatted['is_cancelled'] ) {
                    $total_spent += $formatted['price_raw'];
                    ++$visit_count;
                }
            }
        }

        // Sort: upcoming ASC, past DESC
        usort($upcoming, function ( $a, $b ) {
 return strcmp($a['start_at_raw'], $b['start_at_raw']);
});
        usort($past,     function ( $a, $b ) {
 return strcmp($b['start_at_raw'], $a['start_at_raw']);
});

        wp_send_json_success(array(
            'customer'    => $customer,
            'upcoming'    => $upcoming,
            'past'        => array_slice($past, 0, 50), // cap at 50 past records
            'total_spent' => '$' . number_format($total_spent, 2),
            'visit_count' => $visit_count,
            'wallet'      => $this->get_wallet_payload( $customer ),
        ));
    }

    private function get_local_bookings_payload( array $customer, DateTimeZone $tz, DateTime $now ) {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}yatoon_bookings ORDER BY start_time DESC LIMIT 250");

        $upcoming = array();
        $past = array();
        $total_spent = 0.0;
        $visit_count = 0;

        $groups = array();
        foreach ($rows as $row) {
            $phone_match = !empty($customer['phone']) && $this->phones_match($row->customer_phone ?? '', $customer['phone']);
            $email_match = !empty($customer['email']) && !empty($row->customer_email) && strtolower($row->customer_email) === strtolower($customer['email']);
            if (!$phone_match && !$email_match) {
                continue;
            }

            $group_key = ! empty( $row->group_booking_id ) ? 'group:' . $row->group_booking_id : 'row:' . $row->id;
            $groups[ $group_key ][] = $row;
        }

        foreach ( $groups as $group_rows ) {
            usort( $group_rows, static function ( $a, $b ) {
 return strcmp( $a->start_time, $b->start_time );
} );
            $formatted = $this->format_local_booking( $group_rows, $now );
            if (!$formatted) {
                continue;
            }

            if ($formatted['is_upcoming']) {
                $upcoming[] = $formatted;
            } else {
                $past[] = $formatted;
                if ( ! $formatted['is_cancelled'] ) {
                    $total_spent += $formatted['price_raw'];
                    ++$visit_count;
                }
            }
        }

        usort($upcoming, function ( $a, $b ) {
 return strcmp($a['start_at_raw'], $b['start_at_raw']);
});
        usort($past, function ( $a, $b ) {
 return strcmp($b['start_at_raw'], $a['start_at_raw']);
});

        return array(
            'customer'    => $customer,
            'upcoming'    => $upcoming,
            'past'        => array_slice($past, 0, 50),
            'total_spent' => '$' . number_format($total_spent, 2),
            'visit_count' => $visit_count,
            'wallet'      => $this->get_wallet_payload( $customer ),
        );
    }

    private function format_local_booking( array $bookings, DateTime $now ) {
        if ( empty( $bookings ) ) { return null;
        }
        $booking = $bookings[0];
        $tz = $this->get_local_booking_timezone( $booking );
        try {
            $start = new DateTime($booking->start_time, $tz);
            $end   = clone $start;
            foreach ( $bookings as $group_row ) {
                $row_start = new DateTime( $group_row->start_time, $tz );
                $row_end   = new DateTime( $group_row->end_time, $tz );
                if ( $row_start < $start ) { $start = $row_start;
                }
                if ( $row_end > $end ) { $end = $row_end;
                }
            }
        } catch (Exception $e) {
            return null;
        }

        global $wpdb;
        $service_names = array();
        $staff_names = array();
        $price_raw = 0.0;
        foreach ( $bookings as $group_row ) {
            $service_names[] = $wpdb->get_var($wpdb->prepare(
                "SELECT name FROM {$wpdb->prefix}yatoon_services WHERE id = %d LIMIT 1", intval($group_row->service_id)
            )) ?: __('Appointment', 'yatoon-booking-system');
            $staff_names[] = $wpdb->get_var($wpdb->prepare(
                "SELECT name FROM {$wpdb->prefix}yatoon_staff WHERE id = %d LIMIT 1", intval($group_row->staff_id)
            )) ?: __('Any Staff', 'yatoon-booking-system');
            $price_raw += floatval( $group_row->total_price ?? 0 );
        }
        $service_name = implode( ' + ', array_unique( $service_names ) );
        $staff_name   = implode( ' + ', array_unique( $staff_names ) );

        $status = strtoupper((string) ( $booking->status ?? 'PENDING' ));
        $is_cancelled = in_array($status, array('CANCELLED', 'CANCELLED_BY_CUSTOMER', 'CANCELLED_BY_SELLER', 'DECLINED'), true);
        $is_upcoming = $start > $now && !$is_cancelled;
        $duration_min = max(0, intval(( $end->getTimestamp() - $start->getTimestamp() ) / 60));

        $label_map = array(
            'PENDING' => __('Pending', 'yatoon-booking-system'),
            'CONFIRMED' => __('Confirmed', 'yatoon-booking-system'),
            'CANCELLED' => __('Cancelled', 'yatoon-booking-system'),
            'CANCELLED_BY_CUSTOMER' => __('Cancelled by you', 'yatoon-booking-system'),
            'CANCELLED_BY_SELLER' => __('Cancelled by salon', 'yatoon-booking-system'),
        );
        $payment_label_map = array(
            'unpaid'          => __('Pay at salon', 'yatoon-booking-system'),
            'paid_square_pos' => __('Paid in salon', 'yatoon-booking-system'),
            'deposit_paid'    => __('Deposit paid', 'yatoon-booking-system'),
            'partially_refunded' => __('Partially refunded', 'yatoon-booking-system'),
            'refunded'        => __('Refunded', 'yatoon-booking-system'),
            'waived'          => __('Waived', 'yatoon-booking-system'),
        );
        $payment_status = sanitize_key((string) ( $booking->payment_status ?? 'unpaid' ));
        $portal_actions = $this->get_booking_portal_actions( $booking, $is_upcoming );

        return array(
            'id'            => (string) intval($booking->id),
            'start_at_raw'  => $start->format('Y-m-d H:i:s'),
            'date'          => $start->format('l, F j, Y'),
            'time'          => $start->format('g:i A') . ' - ' . $end->format('g:i A'),
            'services'      => $service_name,
            'staff'         => $staff_name,
            'duration_min'  => $duration_min,
            'status'        => $status,
            'status_label'  => $label_map[ $status ] ?? $status,
            'is_upcoming'   => $is_upcoming,
            'is_cancelled'  => $is_cancelled,
            'price_raw'     => $price_raw,
            'price'         => '$' . number_format($price_raw, 2),
            'payment_status'=> $payment_status,
            'payment_label' => $payment_label_map[ $payment_status ] ?? ucwords(str_replace('_', ' ', $payment_status)),
            'can_cancel'    => $is_upcoming && !$is_cancelled,
            'can_reschedule'=> $is_upcoming && !$is_cancelled,
            'pay_url'       => $portal_actions['pay_url'],
            'invoice_url'   => $portal_actions['invoice_url'],
        );
    }

    private function fetch_customer_bookings( $sq_customer_id, $start_at, $end_at, $email = '' ) {
        $all    = array();

        // Get all customer IDs from session (handles duplicate/merged customers)
        $this->start_session();
        $session_customer = isset($_SESSION[ self::SESSION_KEY ]) ? $_SESSION[ self::SESSION_KEY ] : array();
        $all_ids = isset($session_customer['all_square_ids']) ? $session_customer['all_square_ids'] : array();
        if ($sq_customer_id && !in_array($sq_customer_id, $all_ids)) {
            $all_ids[] = $sq_customer_id;
        }
        if (empty($all_ids)) { return array();
        }

        // Query Square once per customer ID
        foreach ($all_ids as $cid) {
            $cursor = null;
            $safety = 0;
            do {
                $qp = array(
                    'location_id'  => get_option('yatoon_square_location_id', ''),
                    'limit'        => 100,
                    'start_at_min' => $start_at,
                    'start_at_max' => $end_at,
                    'customer_id'  => $cid,
                );
                if ($cursor) { $qp['cursor'] = $cursor;
                }
                $resp = $this->square_api_get('/v2/bookings?' . http_build_query($qp));
                if (is_wp_error($resp)) { break;
                }
                if (!empty($resp['bookings'])) { $all = array_merge($all, $resp['bookings']);
                }
                $cursor = isset($resp['cursor']) ? $resp['cursor'] : null;
                ++$safety;
            } while ($cursor && $safety < 10);
        }

        return $all;
    }

    /** Call Square API GET directly (workaround since make_request is private) */
    private function square_api_get( $path ) {
        $access_token = YATOON_Crypto::get_option('yatoon_square_access_token', '');
        $env          = get_option('yatoon_square_environment', 'production');
        $base_url     = $env === 'sandbox'
            ? 'https://connect.squareupsandbox.com'
            : 'https://connect.squareup.com';

        $resp = wp_remote_get($base_url . $path, array(
            'headers' => array(
                'Square-Version' => '2024-01-17',
                'Authorization'  => 'Bearer ' . $access_token,
                'Content-Type'   => 'application/json',
            ),
            'timeout' => 20,
        ));

        if (is_wp_error($resp)) { return $resp;
        }
        $body = json_decode(wp_remote_retrieve_body($resp), true);
        return $body ?: array();
    }

    private function format_booking( array $sb, DateTimeZone $tz, DateTime $now ) {
        if (empty($sb['start_at'])) { return null;
        }

        $start = new DateTime($sb['start_at']);
        $start->setTimezone($tz);

        $status     = $sb['status'] ?? 'UNKNOWN';
        $cancelled_statuses = array('CANCELLED','CANCELED','CANCELLED_BY_CUSTOMER','CANCELED_BY_CUSTOMER','CANCELLED_BY_SELLER','CANCELED_BY_SELLER','DECLINED');
        $is_cancelled = in_array($status, $cancelled_statuses, true);
        $is_upcoming  = $start > $now && ! $is_cancelled;

        // Build service description from segments
        $services  = array();
        $staff_ids = array();
        $total_min = 0;
        foreach (( $sb['appointment_segments'] ?? array() ) as $seg) {
            $dur  = intval(isset($seg['duration_minutes']) ? $seg['duration_minutes'] : 0);
            $name = $this->lookup_variation_name(isset($seg['service_variation_id']) ? $seg['service_variation_id'] : '');
            $services[] = $name;
            $total_min += $dur;
            // Collect staff - only if explicitly chosen by customer (any_team_member = false or not set)
            if (!empty($seg['team_member_id']) && empty($seg['any_team_member'])) {
                $staff_ids[] = $seg['team_member_id'];
            }
        }
        // Lookup staff names
        $staff_label = 'Any Staff';
        if (!empty($staff_ids)) {
            $staff_names = array();
            foreach (array_unique($staff_ids) as $tid) {
                $sname = $this->lookup_staff_name($tid);
                if ($sname) { $staff_names[] = $sname;
                }
            }
            if (!empty($staff_names)) { $staff_label = implode(', ', $staff_names);
            }
        }

        // Price: try to fetch from Square order/invoice - use 0 if unavailable
        $price_raw = 0.0;
        global $wpdb;
        $local_mirror = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id=%s ORDER BY id ASC LIMIT 1",
            sanitize_text_field( $sb['id'] )
        ) );
        $payment_status = '';
        $portal_actions = array( 'pay_url' => '', 'invoice_url' => '' );
        if ( $local_mirror ) {
            $price_raw = max( 0, (float) $local_mirror->total_price );
            $payment_status = sanitize_key( (string) $local_mirror->payment_status );
            $portal_actions = $this->get_booking_portal_actions( $local_mirror, $is_upcoming );
        }

        $cancelled_label_map = array(
            'CANCELLED_BY_CUSTOMER' => __('Cancelled by you',  'yatoon-booking-system'),
            'CANCELLED_BY_SELLER'   => __('Cancelled by salon', 'yatoon-booking-system'),
            'DECLINED'              => __('Declined', 'yatoon-booking-system'),
            'ACCEPTED'              => __('Confirmed', 'yatoon-booking-system'),
            'PENDING'               => __('Pending', 'yatoon-booking-system'),
            'NO_SHOW'               => __('No-show', 'yatoon-booking-system'),
        );

        // Compute end time
        $end = clone $start;
        $end->modify("+{$total_min} minutes");

        return array(
            'id'           => $sb['id'],
            'start_at_raw' => $sb['start_at'],
            'date'         => $start->format('l, F j, Y'),
            'time'         => $start->format('g:i A') . ' - ' . $end->format('g:i A'),
            'services'     => implode(' + ', $services) ?: 'Appointment',
            'staff'        => $staff_label,
            'duration_min' => $total_min,
            'status'       => $status,
            'status_label' => $cancelled_label_map[ $status ] ?? $status,
            'is_upcoming'  => $is_upcoming,
            'is_cancelled' => $is_cancelled,
            'price_raw'    => $price_raw,
            'price'        => $price_raw > 0 ? '$' . number_format($price_raw, 2) : '-',
            'payment_status'=> $payment_status,
            'payment_label' => $payment_status ? ucwords( str_replace( '_', ' ', $payment_status ) ) : ( get_option('yatoon_deposit_enabled', '0') === '1'
                ? __('Payment handled at booking or salon', 'yatoon-booking-system')
                : __('Pay at salon', 'yatoon-booking-system') ),
            'can_cancel'   => $is_upcoming && !$is_cancelled,
            'can_reschedule'=> $is_upcoming && !$is_cancelled,
            'pay_url'       => $portal_actions['pay_url'],
            'invoice_url'   => $portal_actions['invoice_url'],
        );
    }

    private $_variation_cache = array();
    private function lookup_variation_name( $variation_sq_id ) {
        if (!$variation_sq_id) { return 'Service';
        }
        if (isset($this->_variation_cache[ $variation_sq_id ])) {
            return $this->_variation_cache[ $variation_sq_id ];
        }
        global $wpdb;

        // Try yatoon_service_options first (variation level)
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT so.name as var_name, s.name as svc_name
             FROM {$wpdb->prefix}yatoon_service_options so
             LEFT JOIN {$wpdb->prefix}yatoon_services s ON s.id = so.service_id
             WHERE so.square_id = %s LIMIT 1",
            $variation_sq_id
        ));

        if ($row) {
            $var_name = trim($row->var_name ?: '');
            $svc_name = trim($row->svc_name ?: '');
            // Generic/meaningless variation names to skip
            $generic = array('regular','standard','default','normal','base','option','service','');
            if ($svc_name && in_array(strtolower($var_name), $generic)) {
                // Just show the parent service name
                $name = $svc_name;
            } elseif ($svc_name && $var_name && strtolower($var_name) !== strtolower($svc_name)) {
                $name = $svc_name . ' - ' . $var_name;
            } elseif ($var_name) {
                $name = $var_name;
            } else {
                $name = $svc_name ?: 'Service';
            }
        } else {
            // Fallback: try matching variation ID against yatoon_services.square_id
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $name = $wpdb->get_var($wpdb->prepare(
                "SELECT name FROM {$wpdb->prefix}yatoon_services WHERE square_id = %s LIMIT 1",
                $variation_sq_id
            )) ?: '';

            // Also try square_variation_id column if it exists
            if (!$name) {
                $name = $wpdb->get_var($wpdb->prepare(
                    "SELECT s.name FROM {$wpdb->prefix}yatoon_services s
                     INNER JOIN {$wpdb->prefix}yatoon_service_options so ON so.service_id = s.id
                     WHERE so.square_id = %s LIMIT 1",
                    $variation_sq_id
                )) ?: 'Service';
            }
        }

        $this->_variation_cache[ $variation_sq_id ] = $name;
        return $name;
    }

    private $_staff_cache = array();
    private function lookup_staff_name( $team_member_id ) {
        if (!$team_member_id) { return '';
        }
        if (isset($this->_staff_cache[ $team_member_id ])) {
            return $this->_staff_cache[ $team_member_id ];
        }
        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $name = $wpdb->get_var($wpdb->prepare(
            "SELECT name FROM {$wpdb->prefix}yatoon_staff WHERE square_id = %s LIMIT 1",
            $team_member_id
        ));
        $this->_staff_cache[ $team_member_id ] = $name ?: '';
        return $name ?: '';
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: CANCEL BOOKING
    ═══════════════════════════════════════════════════════════════ */

    public function handle_cancel_booking() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');

        $customer = $this->get_customer_session();
        if (!$customer) { wp_send_json_error(array('code' => 'not_logged_in'));
        }

        $booking_id = isset($_POST['booking_id']) ? sanitize_text_field( wp_unslash( $_POST['booking_id'] ) ) : '';
        if (!$booking_id) { wp_send_json_error(array('message' => __( 'Missing booking ID', 'yatoon-booking-system' )));
        }

        if ($this->is_local_only_mode()) {
            $local = $this->get_local_booking_row($booking_id, $customer);
            if (!$local) {
                wp_send_json_error(array('message' => __('Booking not found.', 'yatoon-booking-system')));
            }

            global $wpdb;
            if ( ! empty( $local->group_booking_id ) ) {
                $wpdb->update(
                    $wpdb->prefix . 'yatoon_bookings',
                    array('status' => 'cancelled'),
                    array('group_booking_id' => $local->group_booking_id),
                    array('%s'),
                    array('%s')
                );
            } else {
                $wpdb->update(
                    $wpdb->prefix . 'yatoon_bookings',
                    array('status' => 'cancelled'),
                    array('id' => intval($local->id)),
                    array('%s'),
                    array('%d')
                );
            }

            $notif = new YATOON_Notifications();
            $notif->send_cancel_email((array) $local);

            wp_send_json_success(array('message' => __('Appointment cancelled successfully.', 'yatoon-booking-system')));
        }

        // Verify this booking belongs to this customer
        $sq_booking = $this->square_api->get_booking($booking_id);
        if (is_wp_error($sq_booking) || empty($sq_booking['booking'])) {
            wp_send_json_error(array('message' => __('Booking not found.', 'yatoon-booking-system')));
        }
        $bk = $sq_booking['booking'];

        // Security check: booking must belong to this customer
        // Allow if booking has no customer_id (manually added by staff) OR matches any of customer's square IDs
        if (!empty($bk['customer_id'])) {
            $all_ids = isset($customer['all_square_ids']) ? $customer['all_square_ids'] : array();
            if (!empty($customer['square_id']) && !in_array($customer['square_id'], $all_ids)) {
                $all_ids[] = $customer['square_id'];
            }
            if (!empty($all_ids) && !in_array($bk['customer_id'], $all_ids)) {
                wp_send_json_error(array('message' => __('You do not have permission to cancel this booking.', 'yatoon-booking-system')));
            }
        }

        $version = intval($bk['version'] ?? 0);
        $result  = $this->square_api->cancel_booking($booking_id, $version);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        // Update local DB too
        global $wpdb;
        $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prefix . 'yatoon_bookings', // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            array('status' => 'cancelled'),
            array('square_booking_id' => $booking_id)
        );

        // Send cancellation notification if customer opted in
        if ( ! empty( $_POST['notify_customer'] ) && intval( $_POST['notify_customer'] ) === 1 ) {
            $local = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id = %s LIMIT 1",
                $booking_id
            ) );
            if ( $local ) {
                $notif = new YATOON_Notifications();
                $notif->send_cancel_email( $local );
            }
        }

        wp_send_json_success(array('message' => __('Appointment cancelled successfully.', 'yatoon-booking-system')));
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: GET RESCHEDULE SLOTS
    ═══════════════════════════════════════════════════════════════ */

    public function handle_get_reschedule_slots() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');

        $customer = $this->get_customer_session();
        if (!$customer) { wp_send_json_error(array('code' => 'not_logged_in'));
        }

        $booking_id = sanitize_text_field($_POST['booking_id'] ?? '');
        $date       = sanitize_text_field($_POST['date'] ?? '');

        if (!$booking_id || !$date) {
            wp_send_json_error(array('message' => __( 'Missing parameters', 'yatoon-booking-system' )));
        }

        if ($this->is_local_only_mode()) {
            $local = $this->get_local_booking_row($booking_id, $customer);
            if (!$local) {
                wp_send_json_error(array('message' => __('Booking not found.', 'yatoon-booking-system')));
            }

            $slots = $this->get_local_group_reschedule_slots( $local, $date );

            if (empty($slots)) {
                wp_send_json_error(array('message' => __('No available times on this date. Please try another day.', 'yatoon-booking-system')));
            }

            $formatted = array();
            foreach ($slots as $slot) {
                $slot_value = is_array($slot) ? ( $slot['datetime'] ?? '' ) : $slot;
                $slot_label = is_array($slot) ? ( $slot['display'] ?? '' ) : '';
                if ( ! $slot_value ) {
                    continue;
                }
                $formatted[] = array(
                    'start_at' => str_replace( ' ', 'T', $slot_value ),
                    'display'  => $slot_label,
                    'staff_ids'=> array((string) intval($local->staff_id)),
                );
            }

            wp_send_json_success(array('slots' => $formatted, 'date' => $date));
        }

        // Fetch original booking to get variation & duration
        $sq_booking = $this->square_api->get_booking($booking_id);
        if (is_wp_error($sq_booking) || empty($sq_booking['booking'])) {
            wp_send_json_error(array('message' => __( 'Booking not found', 'yatoon-booking-system' )));
        }
        $bk  = $sq_booking['booking'];
        $seg = $bk['appointment_segments'][0] ?? null;
        if (!$seg) { wp_send_json_error(array('message' => __( 'No segments', 'yatoon-booking-system' )));
        }

        $variation_id = isset($seg['service_variation_id']) ? $seg['service_variation_id'] : '';
        $staff_id     = isset($seg['team_member_id']) ? $seg['team_member_id'] : null;
        $timezone     = yatoon_timezone_string();
        $tz           = new DateTimeZone($timezone);

        $start = ( new DateTime($date . ' 00:00:00', $tz) )->format('c');
        $end   = ( new DateTime($date . ' 23:59:59', $tz) )->format('c');

        $resp = null;

        // Try with original service_variation_id first
        if ($variation_id) {
            $try = $this->square_api->search_availability($variation_id, $start, $end, $staff_id);
            if (!is_wp_error($try)) {
                // Check if Square returned a "not bookable" error
                $has_not_bookable = false;
                if (!empty($try['errors'])) {
                    foreach ($try['errors'] as $err) {
                        if (isset($err['code']) && strpos($err['code'], 'NOT_BOOKABLE') !== false) {
                            $has_not_bookable = true;
                        }
                        if (isset($err['detail']) && strpos($err['detail'], 'not bookable') !== false) {
                            $has_not_bookable = true;
                        }
                    }
                }
                if (!$has_not_bookable) {
                    $resp = $try;
                }
            }
        }

        // Fallback: find any bookable service variation and use that to get available slots
        if (!$resp || empty($resp['availabilities'])) {
            // Get all services from local DB and try each one until we get slots
            global $wpdb;
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $variations = $wpdb->get_col("SELECT square_id FROM {$wpdb->prefix}yatoon_service_options WHERE square_id != '' LIMIT 10");
            foreach ($variations as $var_id) {
                if ($var_id === $variation_id) { continue; // already tried
                }
                $try = $this->square_api->search_availability($var_id, $start, $end, $staff_id);
                if (!is_wp_error($try) && empty($try['errors']) && !empty($try['availabilities'])) {
                    $resp = $try;
                    break;
                }
            }
            // Last resort: try without staff filter
            if (!$resp || empty($resp['availabilities'])) {
                foreach ($variations as $var_id) {
                    $try = $this->square_api->search_availability($var_id, $start, $end, null);
                    if (!is_wp_error($try) && empty($try['errors']) && !empty($try['availabilities'])) {
                        $resp = $try;
                        break;
                    }
                }
            }
        }

        if (!$resp) {
            wp_send_json_error(array('message' => __( 'Unable to load available times. Please call us to reschedule.', 'yatoon-booking-system' )));
        }

        $slots = array();
        foreach (( $resp['availabilities'] ?? array() ) as $av) {
            if (empty($av['start_at'])) { continue;
            }
            $t = new DateTime($av['start_at']);
            $t->setTimezone($tz);
            $slots[] = array(
                'start_at' => $av['start_at'],
                'display'  => $t->format('g:i A'),
                'staff_ids'=> array_column($av['appointment_segments'] ?? array(), 'team_member_id'),
            );
        }

        wp_send_json_success(array('slots' => $slots, 'date' => $date));
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: RESCHEDULE BOOKING
    ═══════════════════════════════════════════════════════════════ */

    public function handle_reschedule_booking() {
        check_ajax_referer('yatoon_portal_nonce', 'nonce');

        $customer = $this->get_customer_session();
        if (!$customer) { wp_send_json_error(array('code' => 'not_logged_in'));
        }

        $booking_id = sanitize_text_field($_POST['booking_id'] ?? '');
        $new_start  = sanitize_text_field($_POST['new_start_at'] ?? '');
        $staff_id   = sanitize_text_field($_POST['staff_id'] ?? '');

        if (!$booking_id || !$new_start) {
            wp_send_json_error(array('message' => __( 'Missing parameters', 'yatoon-booking-system' )));
        }

        if ($this->is_local_only_mode()) {
            $local = $this->get_local_booking_row($booking_id, $customer);
            if (!$local) {
                wp_send_json_error(array('message' => __('Booking not found.', 'yatoon-booking-system')));
            }

            $tz = $this->get_local_booking_timezone( $local );
            $new_start_dt = new DateTime($new_start, $tz);
            $valid_slots = $this->get_local_group_reschedule_slots( $local, $new_start_dt->format( 'Y-m-d' ) );
            if ( ! in_array( $new_start_dt->format( 'Y-m-d H:i:s' ), array_column( $valid_slots, 'datetime' ), true ) ) {
                wp_send_json_error(array('message' => __('That time slot is no longer available. Please choose another.', 'yatoon-booking-system')));
            }

            global $wpdb;
            $rows = $this->get_local_booking_group( $local );
            $old_base = new DateTime( $rows[0]->start_time, $tz );
            $wpdb->query( 'START TRANSACTION' );
            $ok = true;
            foreach ( $rows as $row ) {
                $old_row_start = new DateTime( $row->start_time, $tz );
                $old_row_end   = new DateTime( $row->end_time, $tz );
                $row_start = ( clone $new_start_dt )->modify( ( $old_row_start->getTimestamp() - $old_base->getTimestamp() ) . ' seconds' );
                $row_end   = ( clone $row_start )->modify( ( $old_row_end->getTimestamp() - $old_row_start->getTimestamp() ) . ' seconds' );
                if ( false === $wpdb->update(
                    $wpdb->prefix . 'yatoon_bookings',
                    array( 'start_time' => $row_start->format('Y-m-d H:i:s'), 'end_time' => $row_end->format('Y-m-d H:i:s'), 'status' => 'pending' ),
                    array( 'id' => intval( $row->id ) ), array('%s', '%s', '%s'), array('%d')
                ) ) {
                    $ok = false;
                    break;
                }
            }
            $wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' );
            if ( ! $ok ) { wp_send_json_error( array( 'message' => __( 'The appointment could not be rescheduled. Nothing was changed.', 'yatoon-booking-system' ) ) );
            }

            $updated = $this->get_local_booking_row($booking_id, $customer);
            if ($updated) {
                $notif = new YATOON_Notifications();
                $notif->send_reschedule_email((array) $updated);
            }

            wp_send_json_success(array(
                'message' => __('Appointment rescheduled successfully!', 'yatoon-booking-system'),
            ));
        }

        // Fetch original
        $sq_booking = $this->square_api->get_booking($booking_id);
        if (is_wp_error($sq_booking) || empty($sq_booking['booking'])) {
            wp_send_json_error(array('message' => __( 'Booking not found', 'yatoon-booking-system' )));
        }
        $bk = $sq_booking['booking'];

        // Security check: allow if no customer_id or matches any of customer's IDs
        if (!empty($bk['customer_id'])) {
            $all_ids = isset($customer['all_square_ids']) ? $customer['all_square_ids'] : array();
            if (!empty($customer['square_id']) && !in_array($customer['square_id'], $all_ids)) {
                $all_ids[] = $customer['square_id'];
            }
            if (!empty($all_ids) && !in_array($bk['customer_id'], $all_ids)) {
                wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
            }
        }

        // Build minimal update payload - only fields Square accepts on PUT /v2/bookings/:id
        $clean_segments = array();
        if (!empty($bk['appointment_segments'])) {
            foreach ($bk['appointment_segments'] as $seg) {
                $clean_seg = array(
                    'service_variation_id'      => isset($seg['service_variation_id']) ? $seg['service_variation_id'] : '',
                    'service_variation_version' => isset($seg['service_variation_version']) ? intval($seg['service_variation_version']) : 0,
                    'team_member_id'            => $staff_id ? $staff_id : ( isset($seg['team_member_id']) ? $seg['team_member_id'] : '' ),
                    'duration_minutes'          => isset($seg['duration_minutes']) ? intval($seg['duration_minutes']) : 60,
                );
                // Only include team_member_id if not empty
                if (empty($clean_seg['team_member_id'])) { unset($clean_seg['team_member_id']);
                }
                $clean_segments[] = $clean_seg;
            }
        }

        $updated_bk = array(
            'version'              => isset($bk['version']) ? intval($bk['version']) : 0,
            'start_at'             => $new_start,
            'location_id'          => isset($bk['location_id']) ? $bk['location_id'] : get_option('yatoon_square_location_id'),
            'appointment_segments' => $clean_segments,
        );
        if (!empty($bk['customer_id'])) {
            $updated_bk['customer_id'] = $bk['customer_id'];
        }

        $result = $this->square_api->update_booking($booking_id, $updated_bk);

        if (is_wp_error($result)) {
            wp_send_json_error(array('message' => $result->get_error_message()));
        }

        // Update local DB
        $timezone = yatoon_timezone_string();
        $tz       = new DateTimeZone($timezone);
        $start_dt = new DateTime($new_start);
        $start_dt->setTimezone($tz);
        $end_dt   = clone $start_dt;
        $total_min = array_sum(array_column($bk['appointment_segments'] ?? array(), 'duration_minutes'));
        $end_dt->modify("+{$total_min} minutes");

        global $wpdb;
        $wpdb->update($wpdb->prefix . 'yatoon_bookings', array( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            'start_time' => $start_dt->format('Y-m-d H:i:s'),
            'end_time'   => $end_dt->format('Y-m-d H:i:s'),
            'status'     => 'confirmed',
        ), array('square_booking_id' => $booking_id));

        // Send reschedule notification if customer opted in
        if ( ! empty( $_POST['notify_customer'] ) && intval( $_POST['notify_customer'] ) === 1 ) {
            $local = $wpdb->get_row( $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id = %s LIMIT 1",
                $booking_id
            ) );
            if ( $local ) {
                $notif = new YATOON_Notifications();
                $notif->send_reschedule_email( $local );
            }
        }

        wp_send_json_success(array(
            'message' => __('Appointment rescheduled successfully!', 'yatoon-booking-system'),
        ));
    }

    /* ═══════════════════════════════════════════════════════════════
       UTILITY
    ═══════════════════════════════════════════════════════════════ */

    private function normalize_phone( string $phone ) {
        $digits = preg_replace('/\D/', '', $phone);
        if (strlen($digits) === 10) { return '+1' . $digits;
        }
        if (strlen($digits) === 11 && $digits[0] === '1') { return '+' . $digits;
        }
        return '';
    }
}
