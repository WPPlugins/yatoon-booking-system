<?php
/**
 * Shortcode output and portal styling.
 *
 * Extracted from class-yatoon-customer-portal.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Portal_Render {

    /* ═══════════════════════════════════════════════════════════════
       SHORTCODE RENDER
    ═══════════════════════════════════════════════════════════════ */

    public function render_shortcode( $atts ) {
        if ( class_exists( 'YATOON_Frontend' ) && YATOON_Frontend::get_instance() ) {
            YATOON_Frontend::get_instance()->mark_customer_page_dynamic();
            YATOON_Frontend::get_instance()->render_frontend_assets();
        }
        $this->bootstrap_session();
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
        if (!$post) {
            return;
        }
        $needs_portal = has_shortcode($post->post_content, 'sbs_customer_portal') || has_shortcode($post->post_content, 'yatoon_customer_portal')
                     || has_shortcode($post->post_content, 'square_booking')
                     || ( function_exists( 'has_block' ) && has_block( 'yatoon/customer-portal', $post ) );
        if (!$needs_portal) {
            return;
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
        if ( $already_rendered ) {
            return;
        }
        $already_rendered = true;

        $portal_css_file = SBS_PLUGIN_DIR . 'assets/css/customer-portal' . YATOON_ASSET_SUFFIX . '.css';
        $polish_css_file = SBS_PLUGIN_DIR . 'assets/css/apple-polish' . YATOON_ASSET_SUFFIX . '.css';
        $design_css_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-design-system' . YATOON_ASSET_SUFFIX . '.css';
        $portal_js_file  = SBS_PLUGIN_DIR . 'assets/js/customer-portal' . YATOON_ASSET_SUFFIX . '.js';
        $asset_version = static function ( $file ) {
            return SBS_VERSION . '.' . ( is_file( $file ) ? (string) filemtime( $file ) : '0' );
        };

        wp_enqueue_style(
            'sbs-portal-css',
            SBS_PLUGIN_URL . 'assets/css/customer-portal' . YATOON_ASSET_SUFFIX . '.css',
            array(),
            $asset_version( $portal_css_file )
        );
        wp_enqueue_style(
            'yatoon-apple-polish',
            SBS_PLUGIN_URL . 'assets/css/apple-polish' . YATOON_ASSET_SUFFIX . '.css',
            array('sbs-portal-css'),
            $asset_version( $polish_css_file )
        );
        wp_enqueue_style(
            'yatoon-design-system',
            SBS_PLUGIN_URL . 'assets/css/yatoon-design-system' . YATOON_ASSET_SUFFIX . '.css',
            array('yatoon-apple-polish'),
            $asset_version( $design_css_file )
        );
        wp_add_inline_style('yatoon-apple-polish', yatoon_apple_polish_inline_css());
        wp_enqueue_script(
            'sbs-portal-js',
            SBS_PLUGIN_URL . 'assets/js/customer-portal' . YATOON_ASSET_SUFFIX . '.js',
            array('jquery'),
            $asset_version( $portal_js_file ),
            true
        );
        yatoon_set_script_i18n( 'sbs-portal-js' );
        $this->enqueue_passkey_assets();

        $primary     = get_option('yatoon_portal_primary_color', get_option('yatoon_primary_color', '#ec4899'));
        $banner_bg   = get_option('yatoon_portal_banner_bg',   '#fdf2f8');
        $banner_text = get_option('yatoon_portal_banner_text', '#9d174d');
        $portal_text = static function ( $option, $fallback ) {
            $value = trim( (string) get_option( $option, '' ) );
            return $value !== '' ? $value : $fallback;
        };
        $login_subtitle = $portal_text( 'yatoon_portal_login_subtitle', __( 'Choose a secure sign-in method to view, reschedule, or manage your appointments.', 'yatoon-booking-system' ) );
        // Exact historical option value; this comparison key is intentionally not translated.
        if ( 'Enter your mobile phone number. We will send a code to your email on file.' === $login_subtitle ) {
            $login_subtitle = __( 'Choose a secure sign-in method to view, reschedule, or manage your appointments.', 'yatoon-booking-system' );
        }
        $sms_login_enabled = '1' === (string) get_option( 'yatoon_portal_sms_login_enabled', '1' ) && class_exists( 'YATOON_Twilio' ) && YATOON_Twilio::is_enabled();
        // 4.9.0: registration proves the phone by text only when the SMS verification rule says so (Local mode).
        $sms_register_required = $this->registration_sms_enabled();
        $registration_phone_required = '1' === (string) get_option( 'yatoon_portal_registration_phone_required', '1' ) || $sms_register_required;
        $book_new_url = trim( (string) get_option( 'yatoon_book_new_url', '' ) );
        if ( $book_new_url === '' ) {
            $booking_page_id = absint( get_option( 'yatoon_booking_page_id', 0 ) );
            $book_new_url = $booking_page_id ? get_permalink( $booking_page_id ) : '';
        }
        $identity_return_url = wp_validate_redirect( esc_url_raw( rawurldecode( (string) wp_unslash( $_GET['yatoon_return'] ?? '' ) ) ), '' );
        if ( $identity_return_url && 0 !== strpos( $identity_return_url, home_url() ) ) {
            $identity_return_url = '';
        }
        $identity_destination = $identity_return_url ?: get_permalink();
        wp_localize_script('sbs-portal-js', 'yatoonPortal', array(
            'ajaxurl'      => admin_url('admin-ajax.php'),
            'nonce'        => wp_create_nonce('yatoon_portal_nonce'),
            'primaryColor' => $primary,
            'zeroMoney'    => YATOON_Tax::format_money( 0 ),
            'timezone'     => yatoon_timezone_string(),
            'bannerBg'     => $banner_bg,
            'bannerText'   => $banner_text,
            'bookingPage'  => ( absint( get_option( 'yatoon_booking_page_id', 0 ) ) && get_permalink( absint( get_option( 'yatoon_booking_page_id', 0 ) ) ) ) ? get_permalink( absint( get_option( 'yatoon_booking_page_id', 0 ) ) ) : ( $book_new_url ?: get_permalink() ),
            'bookNewUrl'   => esc_url_raw( $book_new_url ),
            'googleUrl'    => class_exists( 'YATOON_Google_Identity' ) ? YATOON_Google_Identity::start_url( 'customer', $identity_destination ) : '',
            'appleUrl'     => class_exists( 'YATOON_Apple_Identity' ) ? YATOON_Apple_Identity::start_url( $identity_destination ) : '',
            'facebookUrl'  => class_exists( 'YATOON_Facebook_Identity' ) ? YATOON_Facebook_Identity::start_url( $identity_destination ) : '',
            'returnUrl'    => esc_url_raw( $identity_return_url ),
            'initialRegistration' => '1' === sanitize_key( wp_unslash( $_GET['yatoon_register'] ?? '' ) ),
            'initialAuth'  => in_array( sanitize_key( wp_unslash( $_GET['yatoon_auth'] ?? '' ) ), array( 'email', 'sms' ), true ) ? sanitize_key( wp_unslash( $_GET['yatoon_auth'] ) ) : '',
            'emailLoginEnabled' => '1' === (string) get_option( 'yatoon_portal_email_login_enabled', '1' ),
            'smsLoginEnabled' => $sms_login_enabled,
            'smsRegisterRequired' => $sms_register_required,
            'registrationPhoneRequired' => $registration_phone_required,
            'changeServiceEnabled' => '1' === (string) get_option( 'yatoon_portal_change_service_enabled', '1' ),
            'aiRescheduleEnabled' => '1' === (string) get_option( 'yatoon_ai_reschedule_assistant_enabled', '0' ) && class_exists( 'YATOON_AI' ) && YATOON_AI::is_text_available(),
            'aiConsentText' => class_exists( 'YATOON_AI' ) ? wp_strip_all_tags( YATOON_AI::consent_text() ) : '',
            'strings'      => array(
                'sendCode'        => $portal_text( 'yatoon_portal_btn_label', 'Request Sign In Code' ),
                'verifying'       => __('Verifying...', 'yatoon-booking-system'),
                'sending'         => __('Sending...', 'yatoon-booking-system'),
                'codeSent'        => __('Verification code sent:', 'yatoon-booking-system'),
                'emailCodeSent'   => __('Verification code sent to your email:', 'yatoon-booking-system'),
                'smsCodeSent'     => __('Verification code sent by text message:', 'yatoon-booking-system'),
                'loginTitle'      => $portal_text( 'yatoon_portal_login_title', 'My Appointments' ),
                'loginBrand'      => get_option('yatoon_portal_login_brand', ''),
                'loginSubtitle'   => $login_subtitle,
                'registerTitle'   => __( 'Create your account', 'yatoon-booking-system' ),
                'registerSubtitle'=> __( 'Create an account to manage your appointments.', 'yatoon-booking-system' ),
                'registerName'    => __( 'Full name (required)', 'yatoon-booking-system' ),
                'registerPhone'   => $registration_phone_required ? __( 'Phone number (required)', 'yatoon-booking-system' ) : __( 'Phone number (optional)', 'yatoon-booking-system' ),
                'registerEmail'   => __( 'Email address (required)', 'yatoon-booking-system' ),
                'registerSendCode'=> $sms_login_enabled ? __( 'Send code', 'yatoon-booking-system' ) : __( 'Email code', 'yatoon-booking-system' ),
                'phonePlaceholder'=> __('Mobile phone (e.g. 317-555-1234)', 'yatoon-booking-system'),
                'emailPlaceholder'=> __('Appointment email address', 'yatoon-booking-system'),
                'codePlaceholder' => __('6-digit code', 'yatoon-booking-system'),
                'verify'          => __('Verify & Sign In', 'yatoon-booking-system'),
                'logout'          => __('Sign Out', 'yatoon-booking-system'),
                'switchAccount'   => __('Switch account', 'yatoon-booking-system'),
                'upcoming'        => __('Upcoming Appointments', 'yatoon-booking-system'),
                'past'            => __('Past Appointments', 'yatoon-booking-system'),
                'spending'        => __('Spending History', 'yatoon-booking-system'),
                'noUpcoming'      => __('No upcoming appointments.', 'yatoon-booking-system'),
                'noPast'          => __('No past appointments found.', 'yatoon-booking-system'),
                'cancel'          => __('Cancel Appointment', 'yatoon-booking-system'),
                'reschedule'      => __('Reschedule', 'yatoon-booking-system'),
                'changeService'   => __('Change Service', 'yatoon-booking-system'),
                'changeServices'  => __('Change Services', 'yatoon-booking-system'),
                'confirmCancel'   => __('Are you sure you want to cancel this appointment?', 'yatoon-booking-system'),
                'cancelSuccess'   => __('Appointment cancelled successfully.', 'yatoon-booking-system'),
                'rescheduleTitle' => __('Choose a New Time', 'yatoon-booking-system'),
                'bookNew'         => __('Book New Appointment', 'yatoon-booking-system'),
                'rebook'          => __('Book Again', 'yatoon-booking-system'),
                'visits'          => __('Visits', 'yatoon-booking-system'),
                'resendCode'      => __('Resend code', 'yatoon-booking-system'),
                'changePhone'     => __('Change phone number', 'yatoon-booking-system'),
            ),
        ));
    }
}
