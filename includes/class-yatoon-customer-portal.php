<?php
/**
 * Yatoon Customer Portal
 *
 * Phone-based OTP login -> view / cancel / reschedule appointments + spending history.
 * Verification codes are sent via Twilio (already configured in plugin settings).
 * All booking data is fetched live from Square Customers + Bookings API.
 *
 * Shortcode: [yatoon_customer_portal]
 */

if (!defined('ABSPATH')) {
    exit;
}

// Method groups extracted for readability (identical behaviour -- PHP traits
// are compile-time composition, not runtime indirection).
require_once __DIR__ . '/customer-portal/trait-yatoon-portal-session.php';
require_once __DIR__ . '/customer-portal/trait-yatoon-portal-verification.php';
require_once __DIR__ . '/customer-portal/trait-yatoon-portal-identity.php';
require_once __DIR__ . '/customer-portal/trait-yatoon-portal-render.php';
require_once __DIR__ . '/customer-portal/trait-yatoon-portal-bookings.php';
require_once __DIR__ . '/customer-portal/trait-yatoon-portal-selfservice.php';
require_once __DIR__ . '/customer-portal/trait-yatoon-portal-wallet.php';
require_once __DIR__ . '/customer-portal/trait-yatoon-portal-assistant.php';
require_once __DIR__ . '/customer-portal/trait-yatoon-portal-passkeys.php';

class YATOON_Customer_Portal {

    // Domain-grouped method sets. See includes/customer-portal/ -- behaviour is identical
    // to having these methods written out here; the split is for readability.
    use YATOON_Portal_Session, YATOON_Portal_Verification, YATOON_Portal_Identity, YATOON_Portal_Render, YATOON_Portal_Bookings, YATOON_Portal_Selfservice, YATOON_Portal_Wallet, YATOON_Portal_Assistant, YATOON_Portal_Passkeys;
    private static $instance;

    /* Session key prefix. 4.6.2: nothing reads it any more -- the identity
       moved out of $_SESSION into the signed cookie below -- but it stays a
       public constant so an existing reference to it cannot fatal. */
    const SESSION_KEY  = 'yatoon_portal_customer';
    /* Durable first-party customer session (PHP sessions are not shared reliably on every host). */
    const AUTH_COOKIE  = 'yatoon_customer_auth';
    const AUTH_PREFIX  = 'yatoon_customer_auth_';
    const AUTH_TTL     = 43200; // 12 hours.
    /*
     * 4.6.2: browser handle for state that exists BEFORE the customer is
     * signed in -- the half-finished OTP login. The signed auth cookie above
     * cannot carry it, because at that point there is nothing authenticated to
     * sign. Same HMAC-signed opaque-token shape as AUTH_COOKIE, and like it
     * the value is meaningless on its own: the data lives in a transient.
     * Only ever issued from admin-ajax responses, so portal pages themselves
     * stay cacheable -- which is the entire point of dropping PHP sessions.
     */
    const SID_COOKIE     = 'yatoon_portal_sid';
    const PENDING_PREFIX = 'yatoon_portal_pending_';
    const PENDING_TTL    = 900; // 15 minutes -- an OTP login is finished or abandoned well inside this.
    /* One-time OAuth handoff, consumed by the final customer page. */
    const HANDOFF_PREFIX = 'yatoon_customer_handoff_';
    const HANDOFF_TTL    = 120; // 2 minutes.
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

        // OAuth callbacks can run through a different proxy/worker than the
        // public booking page. Consume a one-time handoff on the destination
        // request so the customer session is established on the final page.
        add_action('template_redirect', array($this, 'consume_login_handoff'), -20);

        // AJAX handlers (both logged-in and guest)
        $actions = array(
            'yatoon_portal_send_otp',
            'yatoon_portal_verify_otp',
            'yatoon_portal_complete_profile',
            'yatoon_portal_logout',
            'yatoon_portal_get_bookings',
            'yatoon_portal_update_profile',
            'yatoon_portal_redeem_reward',
            'yatoon_portal_cancel_booking',
            'yatoon_portal_get_reschedule_slots',
            'yatoon_portal_reschedule_booking',
            'yatoon_portal_get_change_service_options',
            'yatoon_portal_get_change_service_slots',
            'yatoon_portal_change_booking_service',
            'yatoon_portal_ai_assistant_message',
        );
        foreach ($actions as $action) {
            add_action('wp_ajax_' . $action, array($this, str_replace('yatoon_portal_', 'handle_', $action)));
            add_action('wp_ajax_nopriv_' . $action, array($this, str_replace('yatoon_portal_', 'handle_', $action)));
        }

        // The booking-page banner uses a regular POST so signing out still
        // works when JavaScript is blocked or an optimization plugin delays it.
        // This clears only Yatoon's customer identity, never the WordPress user.
        add_action( 'admin_post_yatoon_portal_logout_return', array( $this, 'handle_logout_return' ) );
        add_action( 'admin_post_nopriv_yatoon_portal_logout_return', array( $this, 'handle_logout_return' ) );

        // Passkey sign-in (Face ID, Touch ID, Windows Hello or the phone's screen lock).
        $this->register_passkey_hooks();
    }

    /* ═══════════════════════════════════════════════════════════════
       SESSION HELPERS
    ═══════════════════════════════════════════════════════════════ */

    /*
     * 4.6.2: PHP's native session is gone from this file.
     *
     * start_session() used to run on every portal render, which stamped a
     * PHPSESSID cookie on the page and made it uncacheable for every visitor
     * -- and a native session_start() on the front end is a hard failure in
     * the WP.org Plugin Check. It was also redundant: the signed opaque
     * cookie plus transient below was already the cross-request source of
     * truth (the session only ever mirrored it for the length of one
     * request), which is why removing it does not sign anyone out. The three
     * jobs the session was doing are now:
     *
     *   - the signed-in identity  -> AUTH_COOKIE + transient (already existed)
     *   - within-one-request reuse -> $customer_cache below
     *   - the half-finished login  -> SID_COOKIE + a pending transient
     */

    /** Request-scoped copy of the signed-in customer; replaces $_SESSION[ SESSION_KEY ]. */
    private $customer_cache = array();

    private $_variation_cache = array();

    private $_staff_cache = array();

}
