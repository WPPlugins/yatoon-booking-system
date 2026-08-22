<?php
/**
 * Zero-dependency release contracts. Run: php tests/run-release-contracts.php
 */
$root = dirname( __DIR__ );
$failures = array();
$checks = 0;

function yatoon_contract( $condition, $message ) {
    global $checks, $failures;
    ++$checks;
    if ( ! $condition ) {
        $failures[] = $message;
        fwrite( STDERR, "FAIL: {$message}\n" );
    } else {
        echo "PASS: {$message}\n";
    }
}

function yatoon_source( $root, $relative ) {
    $path = $root . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $relative );
    if ( ! is_file( $path ) ) {
        return '';
    }
    $contents = file_get_contents( $path );
    return false === $contents ? '' : $contents;
}

$main = yatoon_source( $root, 'yatoon-booking-system.php' );
$readme = yatoon_source( $root, 'readme.txt' );
$changelog = yatoon_source( $root, 'changelog.txt' );
$sw = yatoon_source( $root, 'assets/js/sw-booking.js' );

yatoon_contract( 1 === preg_match( '/^ \* Version:\s+4\.6\.0$/m', $main ), 'plugin header is 4.6.0' );
yatoon_contract( 1 === preg_match( '/^ \* Plugin Name:\s+Yatoon Salon Booking & Appointments$/m', $main ), 'Free plugin header uses the WordPress.org directory name' );
yatoon_contract( 0 === preg_match( '/^ \* Update URI:/m', $main ), 'Free WordPress.org build does not override the directory update channel' );
yatoon_contract( false !== strpos( $main, "define( 'YATOON_VERSION', '4.6.0' )" ), 'runtime version is 4.6.0' );
yatoon_contract( false !== strpos( $main, "define( 'YATOON_DB_VERSION', '4.6.0' )" ), 'database version is 4.6.0' );
yatoon_contract( 1 === preg_match( '/^Stable tag:\s*4\.6\.0$/m', $readme ), 'readme stable tag is 4.6.0' );
yatoon_contract( false === strpos( $changelog, '42-handler' ), 'changelog has no obsolete fixed handler count' );
yatoon_contract( false !== strpos( $sw, "CACHE_NAME = 'yatoon-booking-v4'" ), 'booking cache generation was bumped' );
yatoon_contract( false !== strpos( $sw, "event.request.mode === 'navigate'" ), 'navigation requests are network-only' );
yatoon_contract( false !== strpos( $sw, "Cache-Control': 'no-store'" ), 'offline document response is non-cacheable' );
yatoon_contract( false === strpos( $sw, '// HTML pages - Network-first, fall back to cache' ), 'booking HTML is never persisted' );
$frontend = yatoon_source( $root, 'includes/class-yatoon-frontend.php' );
$portal = yatoon_source( $root, 'includes/class-yatoon-customer-portal.php' );
yatoon_contract( false !== strpos( $frontend, 'DONOTCACHEPAGE' ) && false !== strpos( $frontend, 'CDN-Cache-Control: no-store' ), 'personalized booking and portal pages bypass full-page and CDN caches' );
yatoon_contract( false !== strpos( $portal, "'path'     => '/'" ) && false !== strpos( $portal, 'bootstrap_session' ), 'customer identity session spans account and booking pages' );
yatoon_contract( false !== strpos( $portal, "const AUTH_COOKIE  = 'yatoon_customer_auth'" ) && false !== strpos( $portal, 'hash_hmac' ) && false !== strpos( $portal, 'set_transient( self::AUTH_PREFIX' ) && false !== strpos( $portal, 'get_transient( self::AUTH_PREFIX' ), 'customer identity survives OAuth redirects and PHP session loss with an opaque signed token' );
yatoon_contract( false !== strpos( $portal, '$this->clear_customer_auth();' ) && false !== strpos( $portal, 'delete_transient( self::AUTH_PREFIX' ), 'sign-out revokes both browser and server-side customer credentials' );
yatoon_contract( false === strpos( $portal, "\$pay_url = Yatoon_Manage_Booking::get_manage_url" ), 'Pay Now never points to a non-payment manage page' );

$schema = yatoon_source( $root, 'includes/class-yatoon-schema-verifier.php' );
yatoon_contract( false !== strpos( $schema, 'SHOW TABLES LIKE %s' ), 'schema verifier checks migration postconditions' );
foreach ( array( 'class-yatoon-job-queue.php', 'class-yatoon-resources.php', 'class-yatoon-staff-locations.php', 'class-yatoon-performance.php', 'class-yatoon-commerce.php', 'class-yatoon-salon-operations.php', 'class-yatoon-group-appointments.php', 'class-yatoon-insights.php' ) as $file ) {
    yatoon_contract( false !== strpos( yatoon_source( $root, 'includes/' . $file ), 'YATOON_Schema_Verifier::tables_exist' ), $file . ' verifies tables before marking migration complete' );
}

foreach ( array( 'includes/class-yatoon-business-hours.php', 'includes/class-yatoon-deactivator.php' ) as $file ) {
    yatoon_contract( false !== strpos( yatoon_source( $root, $file ), "defined( 'ABSPATH' )" ), $file . ' blocks direct access' );
}

$lock = yatoon_source( $root, 'includes/class-yatoon-booking-lock.php' );
$rest = yatoon_source( $root, 'includes/class-yatoon-rest-api.php' );
$staff = yatoon_source( $root, 'includes/pro/class-yatoon-staff-portal.php' );
yatoon_contract( false !== strpos( $main, 'class-yatoon-booking-lock.php' ) && false !== strpos( $lock, 'class YATOON_Booking_Lock' ), 'shared booking lock is bootstrapped' );
yatoon_contract( false !== strpos( $rest, 'YATOON_Booking_Lock::acquire' ), 'REST booking writes use shared locking' );
if ( is_file( $root . '/includes/pro/class-yatoon-staff-portal.php' ) ) {
    yatoon_contract( false !== strpos( $staff, 'YATOON_Booking_Lock::acquire' ), 'staff portal booking writes use shared locking' );
}

$square = yatoon_source( $root, 'includes/pro/class-yatoon-square-webhook.php' );
if ( '' !== $square ) {
    yatoon_contract( false !== strpos( $square, 'claim_event( $event_id )' ), 'Square webhook atomically claims event IDs' );
    yatoon_contract( false !== strpos( $square, 'add_option( $name' ), 'Square event claim uses the unique options index' );
    yatoon_contract( false !== strpos( $square, 'release_event_claim( $event_id )' ), 'Square failures release claims for safe retries' );
    yatoon_contract( false !== strpos( $square, '15 * MINUTE_IN_SECONDS' ), 'Square claims expire after a short crash-recovery lease' );
    yatoon_contract( false !== strpos( yatoon_source( $root, 'includes/pro/class-yatoon-square-api.php' ), "defined( 'ABSPATH' )" ), 'Square API blocks direct access' );
}

$identity = yatoon_source( $root, 'includes/class-yatoon-google-identity.php' );
$apple_identity = yatoon_source( $root, 'includes/class-yatoon-apple-identity.php' );
yatoon_contract( false !== strpos( $main, 'class-yatoon-google-identity.php' ) && false !== strpos( $main, 'YATOON_Google_Identity::init()' ), 'shared identity service is bootstrapped' );
yatoon_contract( false !== strpos( $identity, 'yatoon_identity_links' ) && false !== strpos( $identity, 'provider_identity' ), 'identity table has a unique provider subject' );
yatoon_contract( false !== strpos( $identity, "'state' => \$state" ) && false !== strpos( $identity, "'nonce' => \$nonce" ), 'Google OIDC uses one-time state and nonce' );
yatoon_contract( false !== strpos( $identity, "setcookie( 'yatoon_oidc_state'" ) && false !== strpos( $identity, 'hash_hmac' ), 'Google OIDC state is bound to an HttpOnly browser cookie' );
yatoon_contract( false !== strpos( $identity, "payload['sub']" ) && false !== strpos( $identity, "payload['email_verified']" ), 'Google identity uses sub and requires verified email' );
yatoon_contract( false !== strpos( $identity, "'aud'" ) || false !== strpos( $identity, "payload['aud']" ), 'Google ID token audience is checked' );
yatoon_contract( false !== strpos( $identity, 'yatoon_staff_google_login_ids' ), 'staff Google login requires explicit administrator authorization' );
yatoon_contract( false !== strpos( yatoon_source( $root, 'includes/class-yatoon-customer-portal.php' ), 'login_from_google' ), 'customer portal accepts validated Google identity' );
yatoon_contract( false !== strpos( $identity, 'create_login_handoff( $customer )' ) && false !== strpos( $apple_identity, 'create_login_handoff( $customer )' ) && false !== strpos( $portal, 'consume_login_handoff' ) && false !== strpos( $portal, 'delete_transient( $key )' ), 'OAuth login uses a single-use destination-page customer handoff' );
yatoon_contract( false !== strpos( $main, 'class-yatoon-apple-identity.php' ) && false !== strpos( $main, 'YATOON_Apple_Identity::init()' ), 'Apple identity service is bootstrapped' );
$facebook = yatoon_source( $root, 'includes/class-yatoon-facebook-identity.php' );
yatoon_contract( false !== strpos( $facebook, 'create_login_handoff( $customer )' ), 'Facebook login uses the destination-page customer handoff' );
yatoon_contract( false !== strpos( $main, 'class-yatoon-facebook-identity.php' ) && false !== strpos( $main, 'YATOON_Facebook_Identity::init()' ), 'Facebook identity service is bootstrapped' );
yatoon_contract( false !== strpos( $facebook, "provider='facebook'" ) && false !== strpos( $facebook, 'yatoon_facebook_state' ), 'Facebook Login uses stable provider subjects and browser-bound state' );
yatoon_contract( false !== strpos( $facebook, "YATOON_Crypto::update_option( 'yatoon_facebook_app_secret'" ), 'Facebook App Secret is stored through encrypted settings' );
yatoon_contract( false !== strpos( $apple_identity, "setcookie( 'yatoon_apple_state'" ) && false !== strpos( $apple_identity, 'hash_hmac' ) && false !== strpos( $apple_identity, "'nonce'" ), 'Apple authorization binds state and nonce to the browser' );
yatoon_contract( false !== strpos( $apple_identity, 'https://appleid.apple.com/auth/token' ) && false !== strpos( $apple_identity, 'hash_equals( $posted_token' ), 'Apple authorization requires matching front- and back-channel identity tokens' );
yatoon_contract( false !== strpos( $apple_identity, 'https://appleid.apple.com/auth/keys' ) && false !== strpos( $apple_identity, 'openssl_verify' ) && false !== strpos( $apple_identity, "'https://appleid.apple.com' !==" ), 'Apple identity verifies the signed token issuer and key' );
yatoon_contract( false !== strpos( $apple_identity, "empty( \$payload['sub'] )" ) && false !== strpos( $apple_identity, "'provider' => 'apple'" ), 'Apple identity uses the stable Apple subject even when email is hidden' );
yatoon_contract( false !== strpos( yatoon_source( $root, 'includes/class-yatoon-crypto.php' ), "'yatoon_apple_private_key'" ), 'Apple private key is stored through encrypted settings' );
yatoon_contract( false !== strpos( $apple_identity, 'customer_menu_html' ) && false !== strpos( $apple_identity, '<button type="button" class="sbs-signin-trigger"' ) && false === strpos( $apple_identity, '<details class="sbs-signin-menu' ), 'booking page uses a deterministic button-driven sign-in dropdown without a native details marker' );
yatoon_contract( false !== strpos( $apple_identity, 'Continue with Apple' ) && false !== strpos( $apple_identity, 'Continue with Google' ) && false !== strpos( $apple_identity, 'email_signin_label' ) && false !== strpos( $apple_identity, 'sms_signin_label' ), 'booking sign-in dropdown exposes all configured identity methods' );
yatoon_contract( false !== strpos( $apple_identity, "'yatoon_return' => rawurlencode( \$return_url )" ), 'email and text-code sign-in retain the booking return URL' );
$ajax = yatoon_source( $root, 'includes/class-yatoon-ajax.php' );
$core = yatoon_source( $root, 'includes/class-yatoon-core.php' );
$notifications = yatoon_source( $root, 'includes/class-yatoon-notifications.php' );
$frontend = yatoon_source( $root, 'assets/js/frontend.js' );
$portal = yatoon_source( $root, 'includes/class-yatoon-customer-portal.php' );
$activator = yatoon_source( $root, 'includes/class-yatoon-activator.php' );
yatoon_contract( false !== strpos( $ajax, 'array_diff( $addon_option_ids, $selected_option_ids )' ), 'availability removes duplicate primary/add-on Square segments' );
yatoon_contract( false !== strpos( $frontend, 'promotedMainIds' ), 'frontend never submits a promoted primary option as an add-on too' );
yatoon_contract( false !== strpos( $portal, 'public static function portal_url()' ), 'customer portal exposes a canonical account URL' );
yatoon_contract( false !== strpos( $activator, 'ensure_customer_portal_page' ), 'activation provisions the My Appointments page' );
$booking_square = yatoon_source( $root, 'public/views/booking-form-square.php' );
yatoon_contract( false !== strpos( $booking_square, 'customer_menu_html( $portal_return_url' ) && false !== strpos( $booking_square, 'sbs-portal-manage-link' ), 'booking header exposes one clean appointment-management dropdown' );
yatoon_contract( false === strpos( $booking_square, 'Continue with Google' ), 'booking template delegates sign-in choices to the shared dropdown' );
yatoon_contract( false !== strpos( $booking_square, 'customer_menu_html( $portal_return_url' ) && false === strpos( $booking_square, '$portal_new_tab ===' ), 'booking account entry stays in the same tab and returns to the form' );
$admin = yatoon_source( $root, 'includes/class-yatoon-admin.php' );
yatoon_contract( false !== strpos( $admin, '.yatoon-settings-page input[type="checkbox"]:checked' ), 'settings checkboxes use repaint-safe checked-state rendering' );
$ai_settings_view = yatoon_source( $root, 'admin/views/ai-assistant.php' );
yatoon_contract( false !== strpos( $ai_settings_view, 'yatoon-settings-page yatoon-ai-admin-page' ), 'AI feature switches use the repaint-safe settings checkbox renderer' );
yatoon_contract( false !== strpos( $admin, 'array_key_exists( $opt, $_POST )' ), 'partial settings saves do not clear omitted checkboxes' );
$square_form = yatoon_source( $root, 'public/views/booking-form-square.php' );
$local_form = yatoon_source( $root, 'public/views/booking-form.php' );
$hybrid_form = yatoon_source( $root, 'public/views/booking-form-hybrid.php' );
yatoon_contract( false !== strpos( $square_form, '$portal_banner_visible' ) && false !== strpos( $square_form, 'if ( $portal_signin_menu )' ) && false !== strpos( $square_form, 'esc_html( $portal_label )' ), 'booking banner switches from sign-in dropdown to My Appointments after login' );
yatoon_contract( false !== strpos( $identity, "'1' === (string) get_option( 'yatoon_google_identity_enabled'" ), 'Google identity accepts normalized persisted checkbox values' );
$ui_css = yatoon_source( $root, 'assets/css/yatoon-ui-polish.css' );
$frontend_php = yatoon_source( $root, 'includes/class-yatoon-frontend.php' );
yatoon_contract( false !== strpos( $ui_css, '.sbs-portal-banner-copy {' ) && false !== strpos( $ui_css, 'flex: 0 0 auto;' ) && false !== strpos( $frontend_php, 'flex:0 0 auto!important;width:100%!important' ), 'mobile account banner stays compact in the complete first-paint cascade' );
yatoon_contract( false !== strpos( $frontend_php, 'margin:0 0 18px!important' ) && false !== strpos( $frontend_php, 'overflow:visible!important' ), 'mobile account banner remains fully visible in the initial cascade' );
yatoon_contract( false !== strpos( $frontend_php, "\$final_style_handle = 'sbs-frontend-css'" ) && false !== strpos( $frontend_php, 'justify-content:center!important;gap:9px!important' ) && false !== strpos( $frontend_php, 'position:static!important' ), 'every provider icon and label stay centered as one group in the final bundled stylesheet' );
yatoon_contract( false !== strpos( $frontend_php, 'yatoon-booking-bundle.min' ) && false === strpos( $frontend_php, "'enhancementCssUrl'") && false === strpos( $frontend, 'primeBookingEnhancements' ), 'booking layout CSS loads before first paint instead of after visitor interaction' );
yatoon_contract( false !== strpos( $frontend_php, '@media(min-width:1600px)' ) && false !== strpos( $frontend_php, 'width:min(1660px,calc(100% - 48px))' ) && false !== strpos( $frontend_php, 'minmax(330px,360px)' ), 'wide desktop booking layout uses the expanded responsive canvas from first paint' );
yatoon_contract( false !== strpos( $frontend_php, 'font-size:26px!important' ) && false !== strpos( $frontend_php, '.sbs-service-name,.sbs-appt-type-title' ) && false !== strpos( $frontend_php, 'font-size:clamp(14px,var(--yatoon-ai-title-size,14px),22px)' ), 'wide desktop typography scales headings, booking details, controls, and AI copy with the expanded canvas' );
yatoon_contract( false !== strpos( $frontend_php, '.yatoon-ai-helper-actions{display:grid!important' ) && false !== strpos( $frontend_php, '#yatoon-ai-service-status:not(:empty){display:block!important' ), 'frontend AI errors render as a contained full-width notice below the action instead of squeezing beside the button' );
yatoon_contract( false !== strpos( $frontend_php, 'padding-top:14px!important' ) && false !== strpos( $frontend_php, 'padding:17px 18px 20px!important' ), 'mobile booking banner balances outer and inner top spacing' );
yatoon_contract( false !== strpos( $apple_identity, 'customer_banner_subtext' ) && false !== strpos( $apple_identity, "YATOON_Google_Identity::google_enabled( 'customer' )" ) && false !== strpos( $apple_identity, 'YATOON_Facebook_Identity::enabled()' ) && false !== strpos( $apple_identity, 'YATOON_Twilio::is_enabled()' ), 'booking banner describes only sign-in methods that are actually available' );
yatoon_contract( false !== strpos( $local_form, 'customer_banner_subtext( $yatoon_portal_url )' ) && false !== strpos( $square_form, 'customer_banner_subtext( $portal_url )' ), 'Local and Square booking banners use the dynamic sign-in description' );
yatoon_contract( false === strpos( $local_form, 'Sign in securely with Apple, Google, email, or phone' ) && false === strpos( $square_form, 'Sign in securely with Apple, Google, email, or phone' ), 'booking templates contain no inaccurate hardcoded provider list' );
yatoon_contract( false !== strpos( $local_form, 'sbs-portal-banner-signout' ) && false !== strpos( $square_form, 'sbs-portal-banner-signout' ) && false !== strpos( $portal, 'function handle_logout_return' ), 'signed-in customers can sign out directly from Local and Square booking homepages' );
yatoon_contract( false !== strpos( $portal, 'admin_post_nopriv_yatoon_portal_logout_return' ) && false !== strpos( $portal, "check_admin_referer( 'yatoon_portal_logout_return' )" ) && false !== strpos( $portal, "wp_safe_redirect( add_query_arg( 'yatoon_signed_out'" ), 'booking-homepage sign-out is CSRF-protected and returns to the same site' );
yatoon_contract( false !== strpos( $frontend_php, '.sbs-portal-banner-actions{' ) && false !== strpos( $frontend_php, '.sbs-portal-banner-signout{' ), 'booking-homepage appointment and sign-out actions have responsive final-cascade styles' );
yatoon_contract( false !== strpos( $frontend_php, '.sbs-portal-banner .sbs-signin-menu>.sbs-signin-options{position:absolute!important' ) && false !== strpos( $frontend_php, 'z-index:10001!important' ) && false !== strpos( $frontend_php, '.sbs-signin-menu:not(.is-open)>.sbs-signin-options{display:none!important' ), 'desktop sign-in choices open as a compact overlay without stretching the booking banner' );
yatoon_contract( false !== strpos( $frontend_php, '.sbs-signin-options>a:not(.sbs-apple-signin){width:100%!important' ), 'Google, Facebook, and email booking sign-in choices render as equal full-width boxed actions' );
yatoon_contract( false !== strpos( $frontend_php, '.sbs-customer-form .sbs-form-group:first-child>.sbs-signin-menu-wide{margin:0 0 22px!important' ) && false !== strpos( $frontend_php, 'margin-bottom:26px!important' ), 'Step 5 leaves a clear mobile gap between account sign-in and the customer name field' );
yatoon_contract( false !== strpos( $frontend, ".prop('hidden', step !== 1)" ) && false !== strpos( $frontend_php, '.sbs-portal-banner[hidden]{display:none!important}' ), 'large account banner appears only on the first booking step' );
yatoon_contract( false !== strpos( $apple_identity, 'Optional: sign in with %s to manage appointments later. You can book without an account.' ) && false !== strpos( $apple_identity, 'Optional — continue below to book without signing in.' ) && false !== strpos( $frontend_php, '.sbs-signin-optional-note{' ), 'landing and Step 5 sign-in copy clearly says guest booking is allowed' );
yatoon_contract( false !== strpos( $frontend, '_topObstructionHeight()' ) && false !== strpos( $frontend, 'document.elementsFromPoint' ) && false !== strpos( $frontend, 'mobileExtraGap = window.innerWidth <= 768 ? 28' ), 'mobile step scrolling detects theme header overlays and keeps the progress rail visible' );
yatoon_contract( false !== strpos( $frontend, 'allOptionIdsPerStaff = self.pendingServices.map(s => s.options.map(o => o.id))' ) && false !== strpos( $frontend, 'pending.map(s => s.options.map(o => o.id))' ), 'multi-service slot and next-opening searches include selected add-on variations' );
yatoon_contract( false !== strpos( $ajax, 'isset($all_durations_arr[ $s_idx ])' ) && false !== strpos( $ajax, "foreach (\$pos['variations'] as \$variation_id)" ), 'Square multi-service availability uses the full cart duration and every selected variation before showing a slot' );
yatoon_contract( false !== strpos( $core, 'function yatoon_effective_booking_duration_minutes' ) && false !== strpos( $core, "\$end->getTimestamp() - \$start->getTimestamp()" ), 'notification duration derives from the actual persisted appointment boundary' );
yatoon_contract( false !== strpos( $ajax, 'Duration:  {$duration} min' ) && false !== strpos( $ajax, "\$booking_data_multi['duration_minutes'] = yatoon_effective_booking_duration_minutes" ) && false !== strpos( $notifications, 'yatoon_effective_booking_duration_minutes( $booking_data, $service )' ), 'admin, customer, grouped, and synchronized email notifications use effective total duration' );
yatoon_contract( substr_count( $ajax, "'option_ids' => array_values( array_map( 'intval'" ) >= 2 && false !== strpos( $ajax, 'notification_service_details' ) && false !== strpos( $ajax, "implode( ' + '," ), 'multi-service notification summaries retain variations and add-ons for Local and Square bookings' );
yatoon_contract( false !== strpos( $ajax, "'Services: ' . \$service_details['service_name']" ) && false !== strpos( $ajax, '$body .= "Services:\\n"' ), 'owner notifications list the complete service and add-on composition' );
yatoon_contract( false !== strpos( $ajax, "'{business_address}'" ) && false !== strpos( $ajax, "'{business_website}'" ) && false !== strpos( $ajax, 'Manage, reschedule, or cancel:' ) && false !== strpos( $notifications, 'Salon and appointment links:' ), 'customer confirmations include salon contact details and self-service links even with legacy saved templates' );

$builders = yatoon_source( $root, 'includes/class-yatoon-builder-integrations.php' );
$brizy_config = yatoon_source( $root, 'assets/brizy/config.json' );
$brizy_editor = yatoon_source( $root, 'assets/brizy/index.editor.js' );
yatoon_contract( false !== strpos( $builders, "add_filter( 'brizy_extensions'" ) && false !== strpos( $builders, 'Brizy_Editor_ThirdParty_Extension' ), 'Brizy extension is registered through the native third-party API' );
yatoon_contract( false !== strpos( $brizy_config, 'index.editor.js' ) && false !== strpos( $brizy_config, 'Yatoon.Brizy' ), 'Brizy extension manifest loads the compiled editor bundle' );
yatoon_contract( false !== strpos( $brizy_editor, 'Yatoon.Booking' ) && false !== strpos( $brizy_editor, 'Yatoon.CustomerPortal' ) && false !== strpos( $brizy_editor, 'Yatoon.ServiceMenu' ), 'Brizy bundle exposes native Yatoon booking elements' );
$portal_js = yatoon_source( $root, 'assets/js/customer-portal.js' );
$hours = yatoon_source( $root, 'includes/class-yatoon-business-hours.php' );
yatoon_contract( false !== strpos( $identity, '4.6.0-identity-v2' ) && false !== strpos( $identity, 'external_account_id' ), 'Google identity stores verified Square Customer links' );
yatoon_contract( false !== strpos( $portal, "'email' === \$channel" ) && false !== strpos( $portal, 'YATOON_Twilio::send' ), 'customer portal supports email and SMS verification channels' );
if ( is_file( $root . '/includes/pro/class-yatoon-square-api.php' ) ) {
    yatoon_contract( false !== strpos( $portal, 'square_booking_belongs_to_customer' ), 'Square appointment mutations require verified ownership' );
    yatoon_contract( false !== strpos( $portal, 'handle_change_booking_service' ) && false !== strpos( $portal, 'search_availability( $choice' ), 'Square service changes revalidate availability before update' );
}
yatoon_contract( false !== strpos( $portal, 'login_from_apple' ) && false !== strpos( $portal, "'appleUrl'" ), 'customer portal accepts validated Apple identity' );
yatoon_contract( false !== strpos( $portal_js, 'Continue with Apple' ) && false !== strpos( $portal_js, 'Continue with Google' ) && false !== strpos( $portal_js, 'Email me a code' ) && false !== strpos( $portal_js, 'Text me a code' ), 'portal UI exposes Apple, Google, email, and SMS sign-in methods' );
yatoon_contract( false !== strpos( $portal, 'Treat the identifier as the source of truth' ) && false !== strpos( $portal, "is_email( \$identifier )" ), 'OTP endpoint corrects stale email/SMS channel mismatches server-side' );
yatoon_contract( false !== strpos( $portal_js, 'looksLikeEmail' ) && false !== strpos( $portal_js, 'looksLikePhone' ) && false !== strpos( $portal_js, 'activeChannel' ), 'portal infers the correct verification channel from the entered identifier' );
yatoon_contract( false !== strpos( $portal, 'filemtime( $file )' ) && false !== strpos( $portal, '$portal_js_file' ), 'portal assets use content-sensitive cache versions' );
yatoon_contract( false !== strpos( $portal_js, 'sbs-social-icon-btn' ) && false !== strpos( $portal_js, 'screen-reader-text' ), 'portal uses compact accessible Apple and Google icon buttons' );
yatoon_contract( strpos( $portal_js, 'cfg.googleUrl ? `<a' ) < strpos( $portal_js, 'cfg.appleUrl ? `<a' ), 'portal presents Google before Apple in the provider icon row' );
yatoon_contract( false !== strpos( $portal_js, 'sbs-portal-login-back' ) && false !== strpos( $portal_js, "__('Back to booking')" ), 'passwordless login offers a direct return to the booking page' );
yatoon_contract( false !== strpos( $apple_identity, 'yatoonSigninMenuReady' ) && false !== strpos( $apple_identity, 'setOpen(menu,open)' ) && false !== strpos( $apple_identity, '(hover: hover) and (pointer: fine)' ) && false !== strpos( $apple_identity, "event.key==='Escape'" ), 'booking sign-in menu supports desktop hover, deterministic click, outside click, and Escape behavior' );
yatoon_contract( false !== strpos( $apple_identity, 'yatoon_portal_signin_label' ) && false !== strpos( $apple_identity, '--sbs-signin-trigger-bg' ) && false !== strpos( $apple_identity, 'yatoon_portal_email_signin_label' ) && false !== strpos( $apple_identity, 'yatoon_portal_sms_signin_label' ), 'booking sign-in shortcut text and colors are configurable' );
yatoon_contract( false !== strpos( $portal, "'returnUrl'" ) && false !== strpos( $portal_js, 'window.location.assign(cfg.returnUrl)' ), 'passwordless sign-in returns customers to the booking page' );
yatoon_contract( false !== strpos( $portal_js, 'max-width:18px!important' ) && false !== strpos( $identity, 'max-width:18px!important' ), 'Google icon size is protected from theme overrides' );
yatoon_contract( false !== strpos( $frontend, "sessionStorage.setItem('yatoon_booking_state'" ) && false !== strpos( $frontend, '_restoreSession()' ), 'booking choices survive identity-provider round trips' );
yatoon_contract( false !== strpos( $portal_js, 'sbs-portal-switch-account-btn' ) && false !== strpos( $portal_js, 'sbs-portal-logout-btn' ), 'signed-in portal clearly exposes switch-account and sign-out actions' );
yatoon_contract( false !== strpos( $portal_js, 'change-service' ), 'portal UI exposes appointment service changes' );
yatoon_contract( false !== strpos( $hours, 'duration_override' ) && false !== strpos( $hours, 'has_external_busy_conflict' ) && false !== strpos( $hours, 'YATOON_Resources::is_available' ), 'service changes honor duration, external calendars, and resources' );
$seo_compat = yatoon_source( $root, 'includes/class-yatoon-seo-compatibility.php' );
yatoon_contract( false !== strpos( $main, 'class-yatoon-seo-compatibility.php' ) && false !== strpos( $seo_compat, "add_filter( 'rank_math/json_ld'" ) && false !== strpos( $seo_compat, "['name'] = self::breadcrumb_label" ), 'Rank Math breadcrumbs receive Google-required names' );

$reports = yatoon_source( $root, 'admin/views/reports.php' );
yatoon_contract( false !== strpos( $reports, 'yr-canvas-trend' ) && false !== strpos( $reports, 'yr-canvas-services' ) && false !== strpos( $reports, 'yr-canvas-staff' ) && false !== strpos( $reports, 'yatoonReportsData' ), 'Reports page renders a revenue trend chart and revenue-by-service/staff breakdowns' );
yatoon_contract( file_exists( $root . '/assets/js/vendor/chart.umd.min.js' ) && false !== strpos( $admin, "'yatoon-chartjs'" ) && false === strpos( $admin, 'cdn.jsdelivr' ) && false === strpos( $admin, 'cdnjs.cloudflare' ), 'Chart.js is vendored locally for the Reports page, not loaded from a CDN' );
yatoon_contract( false !== strpos( $reports, '$daily_breakdown' ) && false !== strpos( $reports, '$top_services' ) && false !== strpos( $reports, '$staff_performance' ), 'Reports charts reuse already-computed data rather than running new queries' );

$ai = yatoon_source( $root, 'includes/class-yatoon-ai.php' );
$ai_view = yatoon_source( $root, 'admin/views/ai-assistant.php' );
$app_shell = yatoon_source( $root, 'includes/class-yatoon-app-shell.php' );
$settings_view = yatoon_source( $root, 'admin/views/settings.php' );
$growth_modules = yatoon_source( $root, 'includes/class-yatoon-growth-modules.php' );
yatoon_contract( false !== strpos( $app_shell, "\$settings_items = array(" ) && false !== strpos( $app_shell, "array( 'slug' => 'yatoon-ai-assistant', 'label' => 'AI Assistant'" ) && false !== strpos( $settings_view, 'Open AI Assistant Settings' ), 'AI configuration is discoverable under Settings and from General settings' );
yatoon_contract( false !== strpos( $settings_view, 'This is an upper limit only; it does not extend staff working hours or Square availability.' ), 'latest appointment end setting explains that it cannot extend real staff or Square hours' );
yatoon_contract( false !== strpos( $app_shell, "'%s — Enable feature'" ) && false !== strpos( $app_shell, "yatoon-feature-modules#yatoon-module-" ) && false !== strpos( $app_shell, "array( 'AI Assistant Setup'" ) && false !== strpos( $settings_view, 'id="yatoon-ai-settings"' ), 'topbar search finds AI and other available modules even while the current runtime profile hides them' );
$feature_modules = yatoon_source( $root, 'includes/class-yatoon-feature-modules.php' );
yatoon_contract( false !== strpos( $feature_modules, 'id="yatoon-module-<?php echo esc_attr( $key ); ?>"' ) && false !== strpos( $feature_modules, '.yfm-card:target' ), 'disabled-module search results focus and highlight the exact switch to enable' );
yatoon_contract( false !== strpos( $growth_modules, 'yatoon-growth-grid' ) && false !== strpos( $growth_modules, 'box-sizing:border-box' ) && false !== strpos( $growth_modules, 'minmax(min(100%,320px),1fr)' ), 'Growth Modules cards and controls cannot overflow their responsive grid' );
yatoon_contract( false !== strpos( $ai_view, 'gemini-3.7-flash' ) && false !== strpos( $ai_view, 'gpt-5.6-luna' ) && false !== strpos( $ai_view, 'claude-sonnet-5' ) && false !== strpos( $admin, 'claude-fable-5' ) && false !== strpos( $ai, 'gpt-5.6-terra' ), 'AI model catalog, save allowlist, and runtime preferences use the August 2026 provider generations' );
yatoon_contract( false !== strpos( $ai, 'get_model_routes' ) && false !== strpos( $ai, "array( 500, 502, 503, 504 )" ) && false !== strpos( $ai, "set_transient( \$cooldown_key" ) && false !== strpos( $ai, 'AI is busy right now.' ), 'runtime AI overloads fail over across models and providers without exposing raw upstream errors to customers' );
yatoon_contract( false !== strpos( $ai, "enforce_rate_limit( 'ai_service_burst', 12, 1 )" ) && false !== strpos( $ai, "check_rate_limit( 'ai_service_success', 20, 10 )" ) && strpos( $ai, "record_rate_limit( 'ai_service_success', 10 )" ) > strpos( $ai, '$clean_text = $this->trim_ai_text( $text )' ), 'AI recommendation limits use a short abuse burst window and count the longer customer quota only after success' );
yatoon_contract( false !== strpos( $ai_view, 'gemini-2.0-flash' ) && false !== strpos( $ai_view, 'gpt-4o-mini' ) && false !== strpos( $ai_view, 'claude-3-5-haiku-20241022' ) && false !== strpos( $admin, "'gemini-1.5-flash'" ) && false !== strpos( $ai, '$fallback_models' ) && false === strpos( $ai, "method_exists( \$builder, 'using_temperature' )" ), 'current and original working compatibility AI models remain selectable and participate in runtime fallback without incompatible temperature parameters' );
yatoon_contract( false !== strpos( $ai, 'get_compatibility_model_preferences' ) && false !== strpos( $ai, "call_user_func_array( array( \$builder, 'using_model_preference' ), \$compatibility_preferences )" ) && false !== strpos( $ai, "'gemini-2.0-flash'" ), 'AI performs a final provider-agnostic compatibility attempt using the original working preference flow' );
yatoon_contract( false !== strpos( $ai, 'request_needs_availability( $need )' ) && false !== strpos( $ai, '? $this->get_availability_snapshot' ), 'frontend AI only computes schedule snapshots for explicit availability questions' );
yatoon_contract( false !== strpos( $ai, "'yatoon_ai_rec_'" ) && false !== strpos( $ai, 'set_transient( $cache_key' ) && false !== strpos( $ai, "'cached'          => true" ), 'identical AI service questions reuse a short-lived answer cache before consuming quota' );
yatoon_contract( false !== strpos( $ai, "'fast' === \$profile ? 2" ) && false !== strpos( $ai, "'fast' === \$profile ? 6" ) && false !== strpos( $ai, "add_filter( 'http_request_timeout'" ), 'fast frontend AI caps route count and provider wait time' );
yatoon_contract( false !== strpos( $ai, 'local_service_fallback' ) && false !== strpos( $ai, "'fallback'        => true" ) && false !== strpos( $ai, "\$skip_providers[ \$route['provider'] ] = true" ), 'provider failures return clickable local service choices and provider-wide quotas fail over immediately' );
yatoon_contract( false !== strpos( $ai_view, 'yatoon_ai_frontend_profile' ) && false !== strpos( $ai_view, 'yatoon_ai_cache_minutes' ) && false !== strpos( $admin, "array( 'fast', 'balanced', 'quality' )" ), 'AI settings expose safe speed and cache controls' );
yatoon_contract( false !== strpos( $frontend, 'Still working — checking the fastest available route' ) && false !== strpos( $frontend, 'timeout: 16000' ), 'frontend AI shows progress and has a bounded customer wait state' );
yatoon_contract( false !== strpos( $frontend, "window.clearTimeout(slowNotice);\n                        \$status.text('');" ), 'successful AI recommendations immediately clear the delayed progress notice' );
yatoon_contract( false !== strpos( $local_form, 'Not sure what to book?' ) && false !== strpos( $square_form, 'Not sure what to book?' ) && false !== strpos( $hybrid_form, 'Not sure what to book?' ), 'all booking modes use a customer-first AI helper title' );
yatoon_contract( false !== strpos( $local_form, 'Find My Best Match' ) && false !== strpos( $square_form, 'Find My Best Match' ) && false !== strpos( $hybrid_form, 'Find My Best Match' ) && false !== strpos( $frontend, "__('Find My Best Match')" ), 'AI recommendation action keeps the benefit-led label before and after requests' );
yatoon_contract( false !== strpos( $local_form, 'Describe the look you want' ) && false !== strpos( $square_form, 'Describe the look you want' ) && false !== strpos( $hybrid_form, 'Describe the look you want' ) && false !== strpos( $ai_view, 'Need Help Booking? Let AI Help' ), 'AI helper explains the customer task and upgrades known legacy default copy without overwriting custom text' );
yatoon_contract( false !== strpos( $ai, 'function quick_generate_text' ), 'AI class exposes a reusable text-generation helper for other features' );
yatoon_contract( false !== strpos( $portal, 'yatoon_portal_ai_assistant_message' ) && false !== strpos( $portal, 'function handle_ai_assistant_message' ), 'customer portal registers the unified AI booking-assistant endpoint' );
yatoon_contract( false !== strpos( $portal, 'function resolve_reschedule_slots' ) && substr_count( $portal, '$this->resolve_reschedule_slots(' ) >= 2, 'manual and AI reschedule flows share one slot-resolution code path' );
yatoon_contract( false !== strpos( $portal, 'function pick_best_reschedule_slot' ) && false !== strpos( $portal, "'morning'   => array( 0, 720 )" ), 'AI reschedule assistant only offers times from the real available-slots list' );
yatoon_contract( false !== strpos( $admin, "yatoon_ai_reschedule_assistant_enabled" ) && false !== strpos( $ai_view, 'yatoon_ai_reschedule_assistant_enabled' ), 'AI reschedule assistant has an admin on/off switch' );
yatoon_contract( false !== strpos( $portal_js, 'yatoon_portal_ai_assistant_message' ) && false !== strpos( $portal_js, 'aiRescheduleEnabled' ) && false !== strpos( $portal_js, 'data-action="ai-assistant"' ), 'AI assistant entry point offers reschedule and cancel only when enabled and configured' );
yatoon_contract( false !== strpos( $portal, 'intent":"reschedule' ) && false !== strpos( $portal, "'intent'" ) && false !== strpos( $portal, "'cancel' === \$intent" ), 'AI assistant classifies reschedule vs cancel intent before touching any booking' );
yatoon_contract( false !== strpos( $portal, 'function describe_booking_time' ) && false !== strpos( $portal_js, "'yatoon_portal_cancel_booking'" ) && false === strpos( $portal, 'function handle_ai_cancel_booking' ), 'AI cancel proposals reuse the existing, unchanged cancel-booking endpoint rather than a new one' );

if ( $failures ) {
    fwrite( STDERR, sprintf( "\n%d/%d release contracts failed.\n", count( $failures ), $checks ) );
    exit( 1 );
}
echo sprintf( "\nAll %d release contracts passed.\n", $checks );
