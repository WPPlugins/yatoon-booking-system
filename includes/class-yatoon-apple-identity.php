<?php
/**
 * Sign in with Apple for customer accounts.
 * Uses Apple's stable subject identifier; email is optional and never the
 * primary identity key because customers may use Private Email Relay.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class YATOON_Apple_Identity {
    const STATE_TTL = 10 * MINUTE_IN_SECONDS;

    public static function init() {
        add_action( 'admin_post_nopriv_yatoon_apple_identity_start', array( __CLASS__, 'start' ) );
        add_action( 'admin_post_yatoon_apple_identity_start', array( __CLASS__, 'start' ) );
        add_action( 'admin_post_nopriv_yatoon_apple_identity_callback', array( __CLASS__, 'callback' ) );
        add_action( 'admin_post_yatoon_apple_identity_callback', array( __CLASS__, 'callback' ) );
        add_action( 'yatoon_booking_created', array( __CLASS__, 'reconcile_customer_link' ), 121 );
    }

    public static function callback_url() {
        return admin_url( 'admin-post.php?action=yatoon_apple_identity_callback' );
    }

    private static function service_id() { return trim( (string) get_option( 'yatoon_apple_service_id', get_option( 'yatoon_apple_client_id', '' ) ) ); }
    private static function team_id() { return trim( (string) get_option( 'yatoon_apple_team_id', '' ) ); }
    private static function key_id() { return trim( (string) get_option( 'yatoon_apple_key_id', '' ) ); }
    private static function private_key() { return class_exists( 'YATOON_Crypto' ) ? trim( (string) YATOON_Crypto::get_option( 'yatoon_apple_private_key', '' ) ) : ''; }

    public static function ready() {
        return is_ssl() && function_exists( 'openssl_sign' ) && self::service_id() && self::team_id() && self::key_id() && self::private_key();
    }

    public static function enabled() {
        return class_exists( 'YATOON_Customer_Portal' ) && '1' === (string) get_option( 'yatoon_apple_identity_enabled', '0' ) && self::ready();
    }

    public static function start_url( $return_url ) {
        if ( ! self::enabled() ) { return ''; }
        return add_query_arg( array(
            'action' => 'yatoon_apple_identity_start',
            'return_url' => rawurlencode( self::safe_return_url( $return_url ) ),
        ), admin_url( 'admin-post.php' ) );
    }

    public static function button_icon() {
        return '<span class="sbs-apple-signin-mark" aria-hidden="true"><svg width="17" height="20" style="display:block;width:17px!important;height:20px!important;max-width:17px!important;max-height:20px!important" viewBox="0 0 17 20" focusable="false"><path fill="currentColor" d="M14.18 10.57c.02-2.19 1.79-3.24 1.87-3.29a4.02 4.02 0 0 0-3.17-1.72c-1.33-.14-2.63.8-3.31.8-.7 0-1.75-.79-2.89-.76a4.2 4.2 0 0 0-3.54 2.16c-1.53 2.64-.39 6.52 1.08 8.65.74 1.04 1.6 2.2 2.74 2.16 1.11-.05 1.53-.7 2.87-.7 1.33 0 1.72.7 2.88.68 1.2-.02 1.95-1.04 2.66-2.09a8.64 8.64 0 0 0 1.22-2.48 3.79 3.79 0 0 1-2.41-3.41ZM12 4.15A3.83 3.83 0 0 0 12.88 1a3.92 3.92 0 0 0-2.54 1.5 3.66 3.66 0 0 0-.9 3.05A3.24 3.24 0 0 0 12 4.15Z"/></svg></span>';
    }

    /** Keep the guest-booking choice clear without repeating the menu options below. */
    public static function customer_banner_subtext( $portal_url = '' ) {
        return __( 'Sign in to manage appointments, or continue as guest.', 'yatoon-booking-system' );
    }

    /** Upgrade the original returning-customer-only copy without replacing merchant custom text. */
    public static function customer_banner_prompt() {
        $prompt = trim( (string) get_option( 'yatoon_portal_banner_prompt', '' ) );
        // Case-insensitive: older releases shipped this default with inconsistent
        // capitalization ("Already booked with Us?"), which a strict === match missed,
        // leaving sites stuck on the old copy forever.
        if ( '' === $prompt || 0 === strcasecmp( $prompt, 'Already booked with us?' ) ) {
            return __( 'Your appointments', 'yatoon-booking-system' );
        }
        return $prompt;
    }

    /** Use an entry label that also makes sense to first-time customers. */
    public static function customer_signin_label() {
        $label = trim( (string) get_option( 'yatoon_portal_signin_label', '' ) );
        if ( '' === $label || 'View or manage appointments' === $label || 'Sign in or create account' === $label ) {
            return YATOON_Customer_Language::customer_text( 'Sign in or create account' );
        }
        return $label;
    }

    /**
     * Editable wording for the generic email-code sign-in link.
     * Google/Apple/Facebook keep their required brand names and stay hardcoded;
     * this one has no brand attached, so merchants can simplify or translate it.
     */
    public static function email_signin_label() {
        $label = trim( (string) get_option( 'yatoon_portal_email_signin_label', '' ) );
        return in_array( $label, array( '', 'Continue with email', 'Connect with email' ), true ) ? YATOON_Customer_Language::customer_text( 'Continue with email' ) : $label;
    }

    /** Editable wording for the generic text-message-code sign-in link. */
    public static function sms_signin_label() {
        $label = trim( (string) get_option( 'yatoon_portal_sms_signin_label', '' ) );
        return '' === $label ? __( 'Continue with text message', 'yatoon-booking-system' ) : $label;
    }

    /** Booking-page dropdown that keeps every sign-in route in one place. */
    public static function customer_menu_html( $return_url, $portal_url = '', $wide = false, $icon_only = false, $trigger_label_override = '', $header_text = false ) {
        $return_url = self::safe_return_url( $return_url );
        $google = class_exists( 'YATOON_Google_Identity' ) ? YATOON_Google_Identity::start_url( 'customer', $return_url ) : '';
        $apple = self::start_url( $return_url );
        $facebook = class_exists( 'YATOON_Facebook_Identity' ) ? YATOON_Facebook_Identity::start_url( $return_url ) : '';
        $email = '1' === (string) get_option( 'yatoon_portal_email_login_enabled', '1' ) && $portal_url;
        $sms = '1' === (string) get_option( 'yatoon_portal_sms_login_enabled', '1' ) && $portal_url && class_exists( 'YATOON_Twilio' ) && YATOON_Twilio::is_enabled();
        if ( ! $google && ! $apple && ! $facebook && ! $email && ! $sms ) { return ''; }
        $trigger_label = is_string( $trigger_label_override ) && '' !== trim( $trigger_label_override )
            ? sanitize_text_field( $trigger_label_override )
            : self::customer_signin_label();
        $trigger_bg = sanitize_hex_color( get_option( 'yatoon_portal_signin_bg', '#f8fafc' ) ) ?: '#f8fafc';
        $trigger_text = sanitize_hex_color( get_option( 'yatoon_portal_signin_text', '#1f2937' ) ) ?: '#1f2937';
        $panel_bg = sanitize_hex_color( get_option( 'yatoon_portal_signin_panel_bg', '#ffffff' ) ) ?: '#ffffff';
        $menu_style = sprintf( '--sbs-signin-trigger-bg:%s;--sbs-signin-trigger-text:%s;--sbs-signin-panel-bg:%s', $trigger_bg, $trigger_text, $panel_bg );
        $portal_args = array( 'yatoon_return' => rawurlencode( $return_url ) );
        $business_name = trim( (string) get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ) );
        if ( '' === $business_name ) { $business_name = get_bloginfo( 'name' ); }
        $auth_config = array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'yatoon_portal_nonce' ),
            'emailEnabled' => (bool) $email,
            'smsEnabled' => (bool) $sms,
            'phoneRequired' => '1' === (string) get_option( 'yatoon_portal_registration_phone_required', '1' ) || (bool) $sms,
            'googleUrl' => $google,
            'appleUrl' => $apple,
            'facebookUrl' => $facebook,
            'businessName' => $business_name,
            'strings' => array(
                'signIn' => YATOON_Customer_Language::customer_text( 'Sign in' ),
                'createAccount' => YATOON_Customer_Language::customer_text( 'Create account' ),
                'welcomeBack' => YATOON_Customer_Language::customer_text( 'Welcome back' ),
                'signInSubtitle' => YATOON_Customer_Language::customer_text( 'Sign in to manage your appointments.' ),
                'registerTitle' => YATOON_Customer_Language::customer_text( 'Create your account' ),
                'registerSubtitle' => YATOON_Customer_Language::customer_text( 'Create an account to manage your appointments.' ),
                'emailCode' => YATOON_Customer_Language::customer_text( 'Email code' ),
                'smsCode' => YATOON_Customer_Language::customer_text( 'Text code' ),
                'emailCodeSent' => YATOON_Customer_Language::customer_text( 'We sent an email code to ' ),
                'textCodeSent' => YATOON_Customer_Language::customer_text( 'We sent a text message code to ' ),
                'verificationMethod' => YATOON_Customer_Language::customer_text( 'Verification method' ),
                'signInMethod' => YATOON_Customer_Language::customer_text( 'Sign-in method' ),
                'name' => YATOON_Customer_Language::customer_text( 'Name (required)' ),
                'namePlaceholder' => YATOON_Customer_Language::customer_text( 'Full name' ),
                'email' => YATOON_Customer_Language::customer_text( 'Email (required)' ),
                'emailPlaceholder' => YATOON_Customer_Language::customer_text( 'Email address' ),
                'phone' => YATOON_Customer_Language::customer_text( 'Phone' ),
                'phoneRequired' => YATOON_Customer_Language::customer_text( 'Phone number (required)' ),
                'phoneOptional' => YATOON_Customer_Language::customer_text( 'Phone number (optional)' ),
                'phonePlaceholder' => YATOON_Customer_Language::customer_text( 'Mobile phone (e.g. 317-555-1234)' ),
                'sendCode' => YATOON_Customer_Language::customer_text( 'Send code' ),
                'sending' => YATOON_Customer_Language::customer_text( 'Sending...' ),
                'resend' => YATOON_Customer_Language::customer_text( 'Resend code' ),
                'checkInbox' => YATOON_Customer_Language::customer_text( 'Check your messages' ),
                'verificationCode' => YATOON_Customer_Language::customer_text( 'Verification code' ),
                'codePlaceholder' => YATOON_Customer_Language::customer_text( '6-digit code' ),
                'verify' => YATOON_Customer_Language::customer_text( 'Verify and continue' ),
                'verifying' => YATOON_Customer_Language::customer_text( 'Verifying...' ),
                'useAnother' => YATOON_Customer_Language::customer_text( 'Use another method' ),
                'close' => YATOON_Customer_Language::customer_text( 'Close' ),
                'or' => YATOON_Customer_Language::customer_text( 'or' ),
                'enterName' => YATOON_Customer_Language::customer_text( 'Please enter your name.' ),
                'invalidEmail' => YATOON_Customer_Language::customer_text( 'Please enter a valid email address.' ),
                'invalidPhone' => YATOON_Customer_Language::customer_text( 'Please enter a valid phone number.' ),
                'enterContact' => YATOON_Customer_Language::customer_text( 'Enter your email or phone number.' ),
                'invalidCode' => YATOON_Customer_Language::customer_text( 'Enter the 6-digit code.' ),
                'tryAgain' => YATOON_Customer_Language::customer_text( 'Please try again.' ),
                'networkError' => YATOON_Customer_Language::customer_text( 'Could not connect. Please try again.' ),
            ),
        );

        static $interaction_added = false;
        if ( ! $interaction_added && wp_script_is( 'sbs-frontend-js', 'enqueued' ) ) {
            $interaction_added = true;
            wp_add_inline_script( 'sbs-frontend-js', <<<'JS'
(function(){
    if(window.yatoonSigninMenuReady){return;} window.yatoonSigninMenuReady=true;
    function menus(){return document.querySelectorAll('.sbs-signin-menu');}
    function setOpen(menu,open){
        if(menu._yatoonCloseTimer){window.clearTimeout(menu._yatoonCloseTimer);menu._yatoonCloseTimer=0;}
        menu.classList.toggle('is-open',open);
        var trigger=menu.querySelector('.sbs-signin-trigger');
        if(trigger){trigger.setAttribute('aria-expanded',open?'true':'false');}
    }
    function closeOthers(keep){menus().forEach(function(menu){if(menu!==keep){setOpen(menu,false);}});}
    document.addEventListener('click',function(event){
        var menu=event.target.closest&&event.target.closest('.sbs-signin-menu');
        var trigger=event.target.closest&&event.target.closest('.sbs-signin-trigger');
        if(trigger&&menu){event.preventDefault();var willOpen=!menu.classList.contains('is-open');closeOthers(menu);setOpen(menu,willOpen);return;}
        if(!menu){closeOthers(null);}
    });
    var fineHover=window.matchMedia&&window.matchMedia('(hover: hover) and (pointer: fine)');
    document.addEventListener('pointerover',function(event){
        if(!fineHover||!fineHover.matches){return;}
        var menu=event.target.closest&&event.target.closest('.sbs-signin-menu');
        if(menu&&menu.classList.contains('sbs-signin-menu-icon')){return;}
        if(!menu||(event.relatedTarget&&menu.contains(event.relatedTarget))){return;}
        closeOthers(menu);setOpen(menu,true);
    });
    document.addEventListener('pointerout',function(event){
        if(!fineHover||!fineHover.matches){return;}
        var menu=event.target.closest&&event.target.closest('.sbs-signin-menu');
        if(menu&&menu.classList.contains('sbs-signin-menu-icon')){return;}
        if(!menu||(event.relatedTarget&&menu.contains(event.relatedTarget))){return;}
        menu._yatoonCloseTimer=window.setTimeout(function(){setOpen(menu,false);},220);
    });
    document.addEventListener('keydown',function(event){if(event.key==='Escape'){menus().forEach(function(menu){if(menu.classList.contains('is-open')){setOpen(menu,false);var trigger=menu.querySelector('.sbs-signin-trigger');if(trigger){trigger.focus();}}});}});
})();
JS
            );
        }
        static $auth_modal_added = false;
        if ( ! $auth_modal_added && wp_script_is( 'sbs-frontend-js', 'enqueued' ) ) {
            $auth_modal_added = true;
            wp_add_inline_script( 'sbs-frontend-js', <<<'JS'
(function(){
    if(window.yatoonCustomerAuthModalReady){return;} window.yatoonCustomerAuthModalReady=true;
    var activeModal=null, authState=null;
    function text(key,fallback){return window.yatoonAuthModalStrings&&window.yatoonAuthModalStrings[key]||fallback;}
    function html(value){var el=document.createElement('span');el.textContent=String(value||'');return el.innerHTML;}
    function ensureAuthStyles(){
        if(document.getElementById('yatoon-customer-auth-style'))return;
        var style=document.createElement('style');style.id='yatoon-customer-auth-style';
        style.textContent=`#sbs-customer-auth-dialog{position:fixed!important;inset:0!important;z-index:999999!important;display:none;place-items:center!important;box-sizing:border-box!important;width:100vw!important;height:100dvh!important;max-width:none!important;max-height:none!important;margin:0!important;padding:16px!important;border:0!important;border-radius:0!important;background:transparent!important;color:var(--sbs-auth-text,#172033)!important;overflow:auto!important;font-family:var(--sbs-auth-font,inherit)!important}
#sbs-customer-auth-dialog[open]{display:grid!important}#sbs-customer-auth-dialog::backdrop{background:rgba(15,23,42,.50)!important;backdrop-filter:blur(7px)!important;-webkit-backdrop-filter:blur(7px)!important}
#sbs-customer-auth-dialog .sbs-customer-auth-card{position:relative!important;display:block!important;box-sizing:border-box!important;width:min(100%,360px)!important;max-width:360px!important;max-height:calc(100dvh - 32px)!important;overflow:auto!important;margin:0 auto!important;padding:23px!important;border:1px solid #e5e7eb!important;border-radius:var(--sbs-auth-card-radius,20px)!important;background:var(--sbs-auth-surface,#fff)!important;color:var(--sbs-auth-text,#172033)!important;box-shadow:0 24px 80px rgba(15,23,42,.24)!important;font-family:var(--sbs-auth-font,inherit)!important}
#sbs-customer-auth-dialog .sbs-auth-close{position:absolute!important;top:12px!important;right:12px!important;z-index:2!important;display:grid!important;place-items:center!important;width:32px!important;height:32px!important;min-width:32px!important;max-width:32px!important;margin:0!important;padding:0!important;border:1px solid #e2e8f0!important;border-radius:50%!important;background:var(--sbs-auth-surface,#fff)!important;color:#475569!important;font-family:inherit!important;font-size:20px!important;font-weight:400!important;line-height:1!important;box-shadow:0 2px 8px rgba(15,23,42,.08)!important;cursor:pointer!important}
#sbs-customer-auth-dialog .sbs-auth-tabs{display:grid!important;grid-template-columns:1fr 1fr!important;gap:4px!important;width:auto!important;margin:0 40px 20px 0!important;padding:4px!important;border:0!important;border-radius:11px!important;background:var(--sbs-auth-soft,#f1f3f5)!important}
#sbs-customer-auth-dialog .sbs-auth-tabs button{display:block!important;width:100%!important;min-width:0!important;min-height:34px!important;margin:0!important;padding:6px 8px!important;border:1px solid transparent!important;border-radius:8px!important;background:transparent!important;color:var(--sbs-auth-muted,#667085)!important;font-family:inherit!important;font-size:12px!important;font-weight:700!important;line-height:1.25!important;box-shadow:none!important;cursor:pointer!important}
#sbs-customer-auth-dialog .sbs-auth-tabs button.is-active{border-color:var(--sbs-auth-primary-soft,#e5e7eb)!important;background:var(--sbs-auth-primary-soft,#fff)!important;color:var(--sbs-auth-primary,#172033)!important;box-shadow:0 1px 3px rgba(15,23,42,.08)!important}
#sbs-customer-auth-dialog .sbs-auth-panel[hidden]{display:none!important}#sbs-customer-auth-dialog .sbs-auth-panel h2{display:block!important;margin:0 0 5px!important;padding:0!important;border:0!important;background:transparent!important;color:var(--sbs-auth-text,#171a20)!important;font-family:inherit!important;font-size:19px!important;font-weight:800!important;line-height:1.25!important}
#sbs-customer-auth-dialog .sbs-auth-subtitle{margin:0 0 16px!important;padding:0!important;background:transparent!important;color:var(--sbs-auth-muted,#737b88)!important;font-family:inherit!important;font-size:12px!important;font-weight:400!important;line-height:1.5!important}
#sbs-customer-auth-dialog .sbs-auth-providers{display:grid!important;gap:7px!important;margin:0!important;padding:0!important}#sbs-customer-auth-dialog .sbs-auth-providers>a{display:flex!important;align-items:center!important;justify-content:center!important;gap:9px!important;width:100%!important;min-height:39px!important;margin:0!important;padding:7px 10px!important;box-sizing:border-box!important;border:1px solid var(--sbs-auth-border,#dfe3e8)!important;border-radius:10px!important;background:var(--sbs-auth-surface,#fff)!important;color:var(--sbs-auth-text,#303846)!important;font-family:inherit!important;font-size:12px!important;font-weight:700!important;line-height:1.3!important;text-decoration:none!important;box-shadow:none!important}
#sbs-customer-auth-dialog .sbs-auth-register-providers{display:flex!important;align-items:center!important;gap:8px!important;margin:-3px 0 13px!important;padding:0!important}
#sbs-customer-auth-dialog .sbs-auth-register-providers>a{display:grid!important;place-items:center!important;width:34px!important;height:34px!important;min-width:34px!important;min-height:34px!important;margin:0!important;padding:0!important;border:1px solid var(--sbs-auth-border,#dfe3e8)!important;border-radius:10px!important;background:var(--sbs-auth-surface,#fff)!important;color:var(--sbs-auth-text,#303846)!important;text-decoration:none!important;box-shadow:0 1px 2px rgba(15,23,42,.04)!important}
#sbs-customer-auth-dialog .sbs-auth-register-providers>a span:not([aria-hidden="true"]){display:none!important}
#sbs-customer-auth-dialog .sbs-auth-register-providers>a svg{display:block!important;width:17px!important;height:17px!important;max-width:17px!important;max-height:17px!important}
#sbs-customer-auth-dialog .sbs-auth-divider{display:flex!important;align-items:center!important;gap:10px!important;margin:15px 0!important;padding:0!important;background:transparent!important;color:var(--sbs-auth-muted,#98a1ae)!important;font-family:inherit!important;font-size:11px!important}
#sbs-customer-auth-dialog .sbs-auth-divider:before,#sbs-customer-auth-dialog .sbs-auth-divider:after{content:''!important;height:1px!important;flex:1!important;background:var(--sbs-auth-border,#edf0f3)!important}
#sbs-customer-auth-dialog .sbs-auth-channel-list{display:flex!important;gap:5px!important;margin:0 0 13px!important;padding:3px!important;border:0!important;border-radius:10px!important;background:var(--sbs-auth-soft,#f3f4f6)!important}
#sbs-customer-auth-dialog .sbs-auth-channel{display:block!important;flex:1 1 0!important;min-width:0!important;min-height:31px!important;margin:0!important;padding:5px 7px!important;border:1px solid transparent!important;border-radius:8px!important;background:transparent!important;color:var(--sbs-auth-muted,#667085)!important;font-family:inherit!important;font-size:11px!important;font-weight:700!important;line-height:1.25!important;box-shadow:none!important;cursor:pointer!important}
#sbs-customer-auth-dialog .sbs-auth-channel.is-active{border-color:var(--sbs-auth-primary-soft,#e2e8f0)!important;background:var(--sbs-auth-primary-soft,#fff)!important;color:var(--sbs-auth-primary,#172033)!important;box-shadow:0 1px 3px rgba(15,23,42,.08)!important}
#sbs-customer-auth-dialog .sbs-auth-field{display:grid!important;gap:5px!important;margin:0 0 11px!important;padding:0!important;background:transparent!important;color:var(--sbs-auth-muted,#535d6c)!important;font-family:inherit!important;font-size:10px!important;font-weight:700!important;line-height:1.3!important}
#sbs-customer-auth-dialog .sbs-auth-field input{display:block!important;width:100%!important;min-width:0!important;min-height:39px!important;margin:0!important;padding:9px 11px!important;box-sizing:border-box!important;border:1px solid var(--sbs-auth-border,#d9dfe7)!important;border-radius:var(--sbs-auth-input-radius,9px)!important;background:var(--sbs-auth-surface,#fff)!important;color:var(--sbs-auth-text,#172033)!important;font-family:inherit!important;font-size:13px!important;font-weight:400!important;line-height:1.3!important;box-shadow:0 1px 2px rgba(15,23,42,.03)!important}
#sbs-customer-auth-dialog .sbs-auth-field input:focus{outline:0!important;border-color:var(--sbs-auth-primary,#9aa7b8)!important;box-shadow:0 0 0 3px var(--sbs-auth-primary-focus,rgba(100,116,139,.14))!important}
#sbs-customer-auth-dialog .sbs-auth-primary{display:flex!important;align-items:center!important;justify-content:center!important;width:100%!important;min-width:0!important;min-height:42px!important;margin:2px 0 0!important;padding:9px 12px!important;border:0!important;border-radius:var(--sbs-auth-button-radius,11px)!important;background:var(--sbs-auth-primary,#171717)!important;color:var(--sbs-auth-primary-contrast,#fff)!important;font-family:inherit!important;font-size:13px!important;font-weight:750!important;line-height:1.3!important;box-shadow:0 5px 13px rgba(15,23,42,.14)!important;cursor:pointer!important}
#sbs-customer-auth-dialog .sbs-auth-primary:hover{filter:brightness(.95)!important}#sbs-customer-auth-dialog .sbs-auth-primary:disabled{opacity:.65!important;cursor:wait!important}
#sbs-customer-auth-dialog .sbs-auth-message{min-height:0!important;margin:8px 0 0!important;padding:0!important;background:transparent!important;color:var(--sbs-auth-muted,#475569)!important;font-family:inherit!important;font-size:11px!important;line-height:1.4!important}#sbs-customer-auth-dialog .sbs-auth-message.is-error{color:#b42318!important}
#sbs-customer-auth-dialog .sbs-auth-text-button{display:block!important;margin:8px auto 0!important;padding:4px 8px!important;border:0!important;background:transparent!important;color:var(--sbs-auth-primary,#4c6f9c)!important;font-family:inherit!important;font-size:11px!important;font-weight:600!important;line-height:1.4!important;box-shadow:none!important;cursor:pointer!important}
#sbs-customer-auth-dialog .sbs-auth-code-panel .sbs-auth-subtitle{overflow-wrap:anywhere!important}@media(max-width:600px){#sbs-customer-auth-dialog{padding:12px!important}#sbs-customer-auth-dialog .sbs-customer-auth-card{width:min(100%,380px)!important;max-width:380px!important;max-height:calc(100dvh - 24px)!important;padding:21px 19px!important;border-radius:18px!important}#sbs-customer-auth-dialog .sbs-auth-tabs{margin-bottom:17px!important}}`;
        document.head.appendChild(style);
    }
    function applyAuthTheme(){
        if(!activeModal)return;
        var root=document.querySelector('.sbs-booking-container'),computed=root?window.getComputedStyle(root):window.getComputedStyle(document.documentElement);
        function value(names,fallback){if(typeof names==='string'){names=[names];}for(var i=0;i<names.length;i++){var found=computed.getPropertyValue(names[i]).trim();if(found){return found;}}return fallback;}
        /* Named presets (including Halloween) use --primary-color and --y4-*;
           merchant custom styling uses the --sbs-* tokens. Resolve both from
           the active booking container before moving the values to this body-level dialog. */
        var primary=value(['--primary-color','--sbs-primary'],'#5b2a86'),surface=value(['--y4-surface','--sbs-plugin-card-bg'],'#ffffff'),ink=value(['--y4-text','--sbs-text'],'#172033'),font=value('--sbs-font','inherit');
        var buttonRadius=value('--sbs-btn-radius','11px'),cardRadius=value('--sbs-card-radius','20px'),border=value(['--y4-border','--sbs-line'],'#e2e8f0'),muted=value(['--y4-muted','--sbs-muted'],'#667085');
        var soft=value(['--yatoon-scheme-soft','--y4-surface-raised','--sbs-soft'],'#f3f4f6');
        activeModal.style.setProperty('--sbs-auth-primary',primary);activeModal.style.setProperty('--sbs-auth-surface',surface);activeModal.style.setProperty('--sbs-auth-soft',soft);activeModal.style.setProperty('--sbs-auth-text',ink);activeModal.style.setProperty('--sbs-auth-muted',muted);activeModal.style.setProperty('--sbs-auth-border',border);activeModal.style.setProperty('--sbs-auth-font',font);activeModal.style.setProperty('--sbs-auth-button-radius',buttonRadius);activeModal.style.setProperty('--sbs-auth-card-radius',cardRadius);activeModal.style.setProperty('--sbs-auth-input-radius',buttonRadius);
        var rgb=null,match=primary.match(/^#([\da-f]{3}|[\da-f]{6})$/i);if(match){var hex=match[1];if(hex.length===3){hex=hex.split('').map(function(part){return part+part;}).join('');}rgb=[parseInt(hex.slice(0,2),16),parseInt(hex.slice(2,4),16),parseInt(hex.slice(4,6),16)];}
        if(rgb){var linear=rgb.map(function(n){n=n/255;return n<=.04045?n/12.92:Math.pow((n+.055)/1.055,2.4);}),luminance=.2126*linear[0]+.7152*linear[1]+.0722*linear[2];activeModal.style.setProperty('--sbs-auth-primary-contrast',(luminance+.05)/.0592>1.05/(luminance+.05)?'#111827':'#ffffff');activeModal.style.setProperty('--sbs-auth-primary-soft','rgba('+rgb.join(',')+',.09)');activeModal.style.setProperty('--sbs-auth-primary-focus','rgba('+rgb.join(',')+',.18)');}
        else{activeModal.style.setProperty('--sbs-auth-primary-contrast','#fff');activeModal.style.setProperty('--sbs-auth-primary-soft','color-mix(in srgb, '+primary+' 9%, white)');activeModal.style.setProperty('--sbs-auth-primary-focus','color-mix(in srgb, '+primary+' 18%, transparent)');}
    }    function modalMarkup(cfg){
        var providers='',registerProviders='';
        [['googleUrl','sbs-google-signin','Google'],['appleUrl','sbs-apple-signin','Apple'],['facebookUrl','sbs-facebook-signin','Facebook']].forEach(function(item){
            if(!cfg[item[0]])return;
            var original=cfg.menu.querySelector('.'+item[1]);
            if(original){providers+=original.outerHTML;var icon=original.cloneNode(true);icon.classList.add('sbs-auth-provider-icon');icon.setAttribute('aria-label',item[2]);icon.setAttribute('title',item[2]);registerProviders+=icon.outerHTML;}
        });
        var channels=cfg.emailEnabled?'<button type="button" class="sbs-auth-channel '+(cfg.smsEnabled?'':'is-active')+'" data-auth-channel="email">'+html(text('emailCode','Email code'))+'</button>':'';
        if(cfg.smsEnabled){channels+='<button type="button" class="sbs-auth-channel '+(cfg.emailEnabled?'':'is-active')+'" data-auth-channel="sms">'+html(text('smsCode','Text code'))+'</button>';}
        var hasCode=!!(cfg.emailEnabled||cfg.smsEnabled);
        var sendButtonLabel=cfg.smsEnabled?text('sendCode','Send code'):text('emailCode','Email code');
        var channelPicker=cfg.emailEnabled&&cfg.smsEnabled?'<div class="sbs-auth-channel-list" role="group" aria-label="'+html(text('signInMethod','Sign-in method'))+'">'+channels+'</div>':'';
        var registerSendButtonLabel=cfg.smsEnabled?text('sendCode','Send code'):text('emailCode','Email code');
        var signInMethods=hasCode?channelPicker+'<label class="sbs-auth-field"><span data-auth-identifier-label>'+html(text('email','Email'))+'</span><input data-auth-identifier type="email" autocomplete="email" placeholder="'+html(text('emailPlaceholder','Email address'))+'"></label><button type="button" class="sbs-auth-primary" data-auth-send>'+html(sendButtonLabel)+'</button><p class="sbs-auth-message" aria-live="polite"></p>':'';
        var registerFields=hasCode?'<label class="sbs-auth-field"><span>'+html(text('name','Name'))+'</span><input data-register-name type="text" autocomplete="name" placeholder="'+html(text('namePlaceholder','Full name'))+'" required></label><label class="sbs-auth-field"><span>'+html(text('email','Email'))+'</span><input data-register-email type="email" autocomplete="email" placeholder="'+html(text('emailPlaceholder','Email address'))+'" required></label><label class="sbs-auth-field"><span>'+html(text(cfg.phoneRequired||cfg.smsEnabled?'phoneRequired':'phoneOptional',cfg.phoneRequired||cfg.smsEnabled?'Phone number (required)':'Phone number (optional)'))+'</span><input data-register-phone type="tel" autocomplete="tel" placeholder="'+html(text('phonePlaceholder','Mobile phone'))+'"'+(cfg.phoneRequired||cfg.smsEnabled?' required':'')+'></label><button type="button" class="sbs-auth-primary" data-auth-register-send>'+html(registerSendButtonLabel)+'</button><p class="sbs-auth-message" aria-live="polite"></p>':'<p class="sbs-auth-subtitle">'+html(text('useSocialToRegister','Use a sign-in provider above to create your account.'))+'</p>';
        return '<dialog id="sbs-customer-auth-dialog" class="sbs-customer-auth-dialog" aria-labelledby="sbs-auth-title">'+
            '<div class="sbs-customer-auth-card"><button type="button" class="sbs-auth-close" aria-label="'+html(text('close','Close'))+'">×</button>'+
            '<div class="sbs-auth-tabs" role="tablist"><button type="button" class="is-active" role="tab" aria-selected="true" data-auth-view="signin">'+html(text('signIn','Sign in'))+'</button><button type="button" role="tab" aria-selected="false" data-auth-view="register">'+html(text('createAccount','Create account'))+'</button></div>'+
            '<section class="sbs-auth-panel" data-auth-panel="signin"><h2 id="sbs-auth-title">'+html(text('welcomeBack','Welcome back'))+'</h2><p class="sbs-auth-subtitle">'+html(text('signInSubtitle','Sign in to manage your appointments.'))+'</p>'+
            (providers?'<div class="sbs-auth-providers">'+providers+'</div><div class="sbs-auth-divider"><span>'+html(text('or','or'))+'</span></div>':'')+
            signInMethods+'</section>'+
            '<section class="sbs-auth-panel" data-auth-panel="register" hidden><h2 id="sbs-auth-register-title">'+html(text('registerTitle','Create your account'))+'</h2><p class="sbs-auth-subtitle">'+html(text('registerSubtitle','Create an account to manage your appointments.'))+'</p>'+(registerProviders?'<div class="sbs-auth-register-providers" aria-label="'+html(text('signInMethod','Sign-in method'))+'">'+registerProviders+'</div><div class="sbs-auth-divider"><span>'+html(text('or','or'))+'</span></div>':'')+
            registerFields+'</section>'+
            '<section class="sbs-auth-panel sbs-auth-code-panel" data-auth-panel="code" hidden><h2 id="sbs-auth-code-title">'+html(text('checkInbox','Check your messages'))+'</h2><p class="sbs-auth-subtitle" data-auth-code-hint></p>'+
            '<label class="sbs-auth-field"><span>'+html(text('verificationCode','Verification code'))+'</span><input data-auth-code type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="'+html(text('codePlaceholder','6-digit code'))+'"></label>'+
            '<button type="button" class="sbs-auth-primary" data-auth-verify>'+html(text('verify','Verify and continue'))+'</button><button type="button" class="sbs-auth-text-button" data-auth-resend>'+html(text('resend','Resend code'))+'</button><p class="sbs-auth-message" aria-live="polite"></p><button type="button" class="sbs-auth-text-button" data-auth-edit>'+html(text('useAnother','Use another method'))+'</button></section></div></dialog>';
    }
    function showMessage(panel,message,isError){var node=panel.querySelector('.sbs-auth-message');if(node){node.textContent=message||'';node.classList.toggle('is-error',!!isError);}}
    function selectedChannel(panel){var active=panel.querySelector('.sbs-auth-channel.is-active');if(active){return active.getAttribute('data-auth-channel');}var cfg=activeModal&&activeModal._yatoonConfig;return cfg&&cfg.smsEnabled&&!cfg.emailEnabled?'sms':'email';}
    function openAuth(menu,view,channel){
        var raw=menu.getAttribute('data-auth-config')||'{}',cfg;
        try{cfg=JSON.parse(raw);}catch(e){return;}
        cfg.menu=menu;
        window.yatoonAuthModalStrings=cfg.strings||{};
        if(!activeModal){ensureAuthStyles();document.body.insertAdjacentHTML('beforeend',modalMarkup(cfg));activeModal=document.querySelector('.sbs-customer-auth-dialog');bindModal(cfg);}
        activeModal._yatoonConfig=cfg;
        applyAuthTheme();
        menu.classList.remove('is-open');var trigger=menu.querySelector('.sbs-signin-trigger');if(trigger){trigger.setAttribute('aria-expanded','false');}
        var tab=view==='register'?'register':'signin';setView(tab);
        if(channel){setChannel(activeModal.querySelector('[data-auth-panel="signin"]'),channel);}
        else{setChannel(activeModal.querySelector('[data-auth-panel="signin"]'),cfg.emailEnabled?'email':'sms');}
        if(typeof activeModal.showModal==='function'&&!activeModal.open){activeModal.showModal();}else{activeModal.setAttribute('open','');}
        var focus=activeModal.querySelector(tab==='register'?'[data-register-name]':'[data-auth-identifier]');if(focus){window.setTimeout(function(){focus.focus();},30);}
    }
    function setView(view){if(!activeModal)return;activeModal.setAttribute('aria-labelledby',view==='register'?'sbs-auth-register-title':(view==='code'?'sbs-auth-code-title':'sbs-auth-title'));activeModal.querySelectorAll('[data-auth-view]').forEach(function(tab){var active=tab.getAttribute('data-auth-view')===view;tab.classList.toggle('is-active',active);tab.setAttribute('aria-selected',active?'true':'false');});activeModal.querySelectorAll('[data-auth-panel]').forEach(function(panel){panel.hidden=panel.getAttribute('data-auth-panel')!==(view==='code'?'code':view);});}
    function setChannel(panel,channel){panel.querySelectorAll('.sbs-auth-channel').forEach(function(button){button.classList.toggle('is-active',button.getAttribute('data-auth-channel')===channel);});var input=panel.querySelector('[data-auth-identifier]'),label=panel.querySelector('[data-auth-identifier-label]');if(input){input.type=channel==='sms'?'tel':'email';input.autocomplete=channel==='sms'?'tel':'email';input.placeholder=channel==='sms'?text('phonePlaceholder','Mobile phone'):text('emailPlaceholder','Email address');}if(label){label.textContent=channel==='sms'?text('phone','Phone number'):text('email','Email');}}
    function request(cfg,action,data,success,error){var payload=Object.assign({action:action,nonce:cfg.nonce},data);return window.jQuery.ajax({url:cfg.ajaxUrl,type:'POST',dataType:'json',timeout:30000,data:payload}).done(function(response){if(response&&response.success){success(response.data||{});}else{error(response&&response.data&&response.data.message||text('tryAgain','Please try again.'));}}).fail(function(){error(text('networkError','Could not connect. Please try again.'));});}
    function sendCode(panel,purpose){var cfg=activeModal._yatoonConfig,channel,identifier,payload={purpose:purpose},sendButtonLabel=cfg.smsEnabled?text('sendCode','Send code'):text('emailCode','Email code');
        if(purpose==='register'){channel=cfg.smsEnabled?'sms':selectedChannel(panel);var name=panel.querySelector('[data-register-name]').value.trim(),email=panel.querySelector('[data-register-email]').value.trim(),phone=panel.querySelector('[data-register-phone]').value.trim();if(name.length<2){showMessage(panel,text('enterName','Please enter your name.'),true);return;}if(!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)){showMessage(panel,text('invalidEmail','Please enter a valid email address.'),true);return;}if((cfg.phoneRequired||cfg.smsEnabled||channel==='sms'||phone)&&phone.replace(/\D/g,'').length<10){showMessage(panel,text('invalidPhone','Please enter a valid phone number.'),true);return;}identifier=channel==='sms'?phone:email;Object.assign(payload,{channel:channel,identifier:identifier,name:name,email:email,phone:phone});}
        else{channel=selectedChannel(panel);identifier=panel.querySelector('[data-auth-identifier]').value.trim();if(!identifier){showMessage(panel,text('enterContact','Enter your email or phone number.'),true);return;}payload.channel=channel;payload.identifier=identifier;}
        var button=panel.querySelector(purpose==='register'?'[data-auth-register-send]':'[data-auth-send]');button.disabled=true;button.textContent=text('sending','Sending...');showMessage(panel,'',false);
        request(cfg,'yatoon_portal_send_otp',payload,function(data){authState={purpose:purpose,channel:channel,identifier:identifier,payload:Object.assign({},payload)};var hint=activeModal.querySelector('[data-auth-code-hint]');hint.textContent=(channel==='sms'?text('textCodeSent','We sent a text message code to '):text('emailCodeSent','We sent an email code to '))+(data.masked_destination||identifier);activeModal.querySelector('[data-auth-code]').value='';setView('code');activeModal.querySelector('[data-auth-code]').focus();},function(message){showMessage(panel,message,true);}).always(function(){if(button.isConnected){button.disabled=false;button.textContent=sendButtonLabel;}});
    }
    function bindModal(initialCfg){
        activeModal.addEventListener('click',function(event){var tab=event.target.closest('[data-auth-view]');if(tab){event.preventDefault();setView(tab.getAttribute('data-auth-view'));return;}var channel=event.target.closest('.sbs-auth-channel');if(channel){var panel=channel.closest('.sbs-auth-panel');panel.querySelectorAll('.sbs-auth-channel').forEach(function(item){item.classList.remove('is-active');});channel.classList.add('is-active');if(panel.getAttribute('data-auth-panel')==='signin'){setChannel(panel,channel.getAttribute('data-auth-channel'));}return;}if(event.target.closest('.sbs-auth-close')){activeModal.close();return;}if(event.target.closest('[data-auth-edit]')){setView(authState&&authState.purpose==='register'?'register':'signin');return;}if(event.target.closest('[data-auth-send]')){sendCode(activeModal.querySelector('[data-auth-panel="signin"]'),'login');return;}if(event.target.closest('[data-auth-register-send]')){sendCode(activeModal.querySelector('[data-auth-panel="register"]'),'register');return;}if(event.target.closest('[data-auth-resend]')){resendCode();return;}if(event.target.closest('[data-auth-verify]')){verifyCode();return;}if(event.target===activeModal){activeModal.close();}});
        activeModal.addEventListener('close',function(){authState=null;});
        activeModal.addEventListener('keydown',function(event){if(event.key==='Escape'){authState=null;}if(event.key==='Enter'&&event.target.matches('[data-auth-identifier]')){event.preventDefault();sendCode(activeModal.querySelector('[data-auth-panel="signin"]'),'login');}if(event.key==='Enter'&&event.target.matches('[data-auth-code]')){event.preventDefault();verifyCode();}});
        setChannel(activeModal.querySelector('[data-auth-panel="signin"]'),initialCfg.emailEnabled?'email':'sms');
    }
    function resendCode(){if(!authState)return;var state=authState,cfg=activeModal._yatoonConfig,panel=activeModal.querySelector('[data-auth-panel="code"]'),button=panel.querySelector('[data-auth-resend]');button.disabled=true;button.textContent=text('sending','Sending...');request(cfg,'yatoon_portal_send_otp',state.payload,function(){if(authState!==state)return;activeModal.querySelector('[data-auth-code]').value='';showMessage(panel,text('checkInbox','Check your messages'),false);},function(message){if(authState===state)showMessage(panel,message,true);}).always(function(){button.disabled=false;button.textContent=text('resend','Resend code');});}
    function verifyCode(){if(!authState)return;var cfg=activeModal._yatoonConfig,code=activeModal.querySelector('[data-auth-code]').value.replace(/\D/g,'');if(code.length!==6){showMessage(activeModal.querySelector('[data-auth-panel="code"]'),text('invalidCode','Enter the 6-digit code.'),true);return;}var panel=activeModal.querySelector('[data-auth-panel="code"]'),button=panel.querySelector('[data-auth-verify]');button.disabled=true;button.textContent=text('verifying','Verifying...');showMessage(panel,'',false);request(cfg,'yatoon_portal_verify_otp',{code:code},function(){authState=null;try{window.sessionStorage.setItem('yatoonOpenAccountAfterLogin','1');}catch(e){}activeModal.close();window.location.reload();},function(message){button.disabled=false;button.textContent=text('verify','Verify and continue');showMessage(panel,message,true);});}
    document.addEventListener('click',function(event){var trigger=event.target.closest&&event.target.closest('.sbs-signin-trigger'),option=event.target.closest&&event.target.closest('[data-yatoon-auth-open]');var menu=trigger?trigger.closest('.sbs-signin-menu'):option&&option.closest('.sbs-signin-menu');if(!menu)return;event.preventDefault();if(trigger){openAuth(menu,'signin');}else{openAuth(menu,option.getAttribute('data-auth-view')||'signin',option.getAttribute('data-auth-channel')||'');}});
})();
JS
            );
        }
        ob_start();
        ?>
        <?php $business_name = trim( (string) get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ) ); if ( '' === $business_name ) { $business_name = get_bloginfo( 'name' ); } ?>
        <div class="sbs-signin-menu<?php echo $wide ? ' sbs-signin-menu-wide' : ''; ?><?php echo $icon_only ? ' sbs-signin-menu-icon' : ''; ?><?php echo $header_text ? ' sbs-signin-menu-header-text' : ''; ?>" style="<?php echo esc_attr( $menu_style ); ?>" data-auth-config="<?php echo esc_attr( wp_json_encode( $auth_config ) ); ?>">
            <button type="button" class="sbs-signin-trigger" aria-expanded="false" aria-label="<?php echo esc_attr( $trigger_label ); ?>" title="<?php echo esc_attr( $trigger_label ); ?>">
                <?php if ( $icon_only ) : ?>
                <?php echo YATOON_Booking_Header::account_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted static SVG. ?>
                <span class="sbs-signin-mobile-icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" focusable="false"><rect x="3" y="5" width="18" height="16" rx="3" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4M17 3v4M3 10h18M8 15l2.2 2.2L16 12" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                <span class="sbs-signin-mobile-label"><?php echo esc_html( $trigger_label ); ?></span>
                <span class="sbs-signin-mobile-label-short"><?php esc_html_e( 'Sign in', 'yatoon-booking-system' ); ?></span>
                <span class="sbs-signin-mobile-chevron" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 20 20" focusable="false"><path d="m6 8 4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                <?php else : ?>
                <?php if ( $header_text && class_exists( 'YATOON_Booking_Header' ) ) : ?><span class="sbs-header-signin-icon" aria-hidden="true"><?php echo YATOON_Booking_Header::account_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Trusted static SVG. ?></span><?php else : ?><span class="sbs-signin-trigger-icon" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" focusable="false"><rect x="3" y="5" width="18" height="16" rx="3" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M7 3v4M17 3v4M3 10h18M8 15l2.2 2.2L16 12" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span><?php endif; ?>
                <span class="sbs-signin-trigger-label"><?php echo esc_html( $trigger_label ); ?></span>
                <span class="sbs-signin-chevron" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 20 20" focusable="false"><path d="m6 8 4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                <?php endif; ?>
            </button>
            <div class="sbs-signin-options">
                <div class="sbs-signin-options-title"><?php echo esc_html( sprintf( /* translators: %s is the business name. */ YATOON_Customer_Language::customer_text( 'Sign in to %s' ), $business_name ) ); ?></div>
                <?php if ( $google ) : ?><a href="<?php echo esc_url( $google ); ?>" class="sbs-google-signin"><?php echo YATOON_Google_Identity::button_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted static SVG. ?><span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Continue with Google' ) ); ?></span></a><?php endif; ?>
                <?php if ( $apple ) : ?><a href="<?php echo esc_url( $apple ); ?>" class="sbs-apple-signin"><?php echo self::button_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted static SVG. ?><span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Continue with Apple' ) ); ?></span></a><?php endif; ?>
                <?php if ( $facebook ) : ?><a href="<?php echo esc_url( $facebook ); ?>" class="sbs-facebook-signin"><?php echo YATOON_Facebook_Identity::button_icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted static SVG. ?><span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Continue with Facebook' ) ); ?></span></a><?php endif; ?>
                <?php if ( $email ) : ?><a href="<?php echo esc_url( add_query_arg( array_merge( $portal_args, array( 'yatoon_auth' => 'email' ) ), $portal_url ) ); ?>" class="sbs-code-signin" data-yatoon-auth-open data-auth-channel="email"><span class="sbs-code-signin-icon" aria-hidden="true">&#9993;</span><span><?php echo esc_html( self::email_signin_label() ); ?></span></a><?php endif; ?>
                <?php if ( $sms ) : ?><a href="<?php echo esc_url( add_query_arg( array_merge( $portal_args, array( 'yatoon_auth' => 'sms' ) ), $portal_url ) ); ?>" class="sbs-code-signin" data-yatoon-auth-open data-auth-channel="sms"><span class="sbs-code-signin-icon" aria-hidden="true">&#9679;</span><span><?php echo esc_html( self::sms_signin_label() ); ?></span></a><?php endif; ?>
                <?php if ( $header_text && $portal_url ) : ?>
                <div class="sbs-signin-register"><span><?php echo esc_html( sprintf( /* translators: %s is the business name. */ __( 'New to %s?', 'yatoon-booking-system' ), $business_name ) ); ?></span> <a href="<?php echo esc_url( add_query_arg( array( 'yatoon_return' => rawurlencode( $return_url ), 'yatoon_register' => '1' ), $portal_url ) ); ?>" data-yatoon-auth-open data-auth-view="register"><?php esc_html_e( 'Create Account', 'yatoon-booking-system' ); ?></a></div>
                <?php endif; ?>
            </div>
            <?php if ( $wide ) : ?><div class="sbs-signin-optional-note"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Optional — continue as guest.' ) ); ?></div><?php endif; ?>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    public static function save_settings_from_request() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- This helper is called only by YATOON_Google_Identity::save_settings(), which verifies yatoon_save_identity_settings before delegation.
        foreach ( array( 'yatoon_apple_identity_enabled' ) as $key ) {
            update_option( $key, isset( $_POST[ $key ] ) ? '1' : '0', false );
        }
        $service_id = sanitize_text_field( wp_unslash( $_POST['yatoon_apple_service_id'] ?? $_POST['yatoon_apple_client_id'] ?? '' ) );
        update_option( 'yatoon_apple_service_id', $service_id, false );
        update_option( 'yatoon_apple_client_id', $service_id, false );
        update_option( 'yatoon_apple_team_id', sanitize_text_field( wp_unslash( $_POST['yatoon_apple_team_id'] ?? '' ) ), false );
        update_option( 'yatoon_apple_key_id', sanitize_text_field( wp_unslash( $_POST['yatoon_apple_key_id'] ?? '' ) ), false );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PEM must retain its multiline contents; it is stored only through the encrypted option helper.
        $private_key = trim( (string) wp_unslash( $_POST['yatoon_apple_private_key'] ?? '' ) );
        if ( $private_key && class_exists( 'YATOON_Crypto' ) ) { YATOON_Crypto::update_option( 'yatoon_apple_private_key', $private_key ); }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    public static function render_settings_rows() {
        $site_domain = (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST );
        ?>
        <tr><th><?php esc_html_e( 'Apple sign-in', 'yatoon-booking-system' ); ?></th><td><label><input type="checkbox" name="yatoon_apple_identity_enabled" value="1" <?php checked( get_option( 'yatoon_apple_identity_enabled', '0' ), '1' ); ?>> <?php esc_html_e( 'Allow customers to sign in with Apple', 'yatoon-booking-system' ); ?></label><p class="description"><?php esc_html_e( 'Apple sign-in appears on My Appointments after all credentials below are saved. HTTPS is required.', 'yatoon-booking-system' ); ?></p>
        <details class="yatoon-identity-guide" <?php echo self::ready() ? '' : 'open'; ?>><summary><?php esc_html_e( 'Apple setup guide — required account, IDs, and private key', 'yatoon-booking-system' ); ?></summary><div class="yatoon-identity-guide-body">
        <p class="yatoon-identity-warning"><strong><?php esc_html_e( 'Before you start:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Sign in with Apple for a website requires Apple Developer Program access and a primary App ID with Sign in with Apple enabled. Apple then associates your website Services ID and private key with that primary App ID.', 'yatoon-booking-system' ); ?></p>
        <div class="yatoon-identity-guide-actions"><a class="button button-primary" href="https://developer.apple.com/account/resources/identifiers/list" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Apple Identifiers', 'yatoon-booking-system' ); ?> ↗</a><a class="button" href="https://developer.apple.com/account/resources/authkeys/list" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Apple Keys', 'yatoon-booking-system' ); ?> ↗</a><a class="button" href="https://developer.apple.com/help/account/capabilities/configure-sign-in-with-apple-for-the-web/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Official Apple instructions', 'yatoon-booking-system' ); ?> ↗</a></div>
        <ol><li><?php esc_html_e( 'In Certificates, Identifiers & Profiles, create or select the primary App ID and enable Sign in with Apple.', 'yatoon-booking-system' ); ?></li><li><?php esc_html_e( 'Create a Services ID for this website. Open it, enable Sign in with Apple, choose Configure, and associate it with the primary App ID.', 'yatoon-booking-system' ); ?></li><li><?php echo esc_html( sprintf( /* translators: %s is the site domain. */ __( 'In Website URLs, enter the domain %s and add the exact HTTPS Return URL shown below.', 'yatoon-booking-system' ), $site_domain ) ); ?></li><li><?php esc_html_e( 'Under Keys, create a key with Sign in with Apple enabled and associate it with the same primary App ID. Download the .p8 file immediately—Apple only permits downloading it once—and record its Key ID.', 'yatoon-booking-system' ); ?></li><li><?php esc_html_e( 'Find your Team ID in Apple Developer membership details. Enter the Services ID, Team ID, Key ID, and complete .p8 private-key contents below, enable Apple sign-in, then save changes.', 'yatoon-booking-system' ); ?></li></ol>
        <p><strong><?php esc_html_e( 'Domain to register:', 'yatoon-booking-system' ); ?></strong></p><div class="yatoon-identity-copy"><input type="text" readonly value="<?php echo esc_attr( $site_domain ); ?>" aria-label="<?php esc_attr_e( 'Apple website domain', 'yatoon-booking-system' ); ?>"><button type="button" class="button yatoon-copy-identity-value"><?php esc_html_e( 'Copy domain', 'yatoon-booking-system' ); ?></button></div>
        <p><strong><?php esc_html_e( 'Return URL to register:', 'yatoon-booking-system' ); ?></strong></p><div class="yatoon-identity-copy"><input type="text" readonly value="<?php echo esc_attr( self::callback_url() ); ?>" aria-label="<?php esc_attr_e( 'Apple return URL', 'yatoon-booking-system' ); ?>"><button type="button" class="button yatoon-copy-identity-value"><?php esc_html_e( 'Copy return URL', 'yatoon-booking-system' ); ?></button></div>
        <p class="yatoon-identity-tip"><?php esc_html_e( 'Use the Services ID—not the App ID—as the Apple client identifier in this plugin. Paste the entire private key, including the BEGIN and END PRIVATE KEY lines.', 'yatoon-booking-system' ); ?></p>
        </div></details></td></tr>
        <tr><th><?php esc_html_e( 'Apple Services ID', 'yatoon-booking-system' ); ?></th><td><input class="regular-text" name="yatoon_apple_service_id" value="<?php echo esc_attr( self::service_id() ); ?>"><p class="description"><?php esc_html_e( 'The Services ID configured for Sign in with Apple on the web.', 'yatoon-booking-system' ); ?></p></td></tr>
        <tr><th><?php esc_html_e( 'Apple Team ID', 'yatoon-booking-system' ); ?></th><td><input class="regular-text" name="yatoon_apple_team_id" value="<?php echo esc_attr( self::team_id() ); ?>"></td></tr>
        <tr><th><?php esc_html_e( 'Apple Key ID', 'yatoon-booking-system' ); ?></th><td><input class="regular-text" name="yatoon_apple_key_id" value="<?php echo esc_attr( self::key_id() ); ?>"></td></tr>
        <tr><th><?php esc_html_e( 'Apple private key', 'yatoon-booking-system' ); ?></th><td><textarea class="large-text code" rows="5" name="yatoon_apple_private_key" autocomplete="new-password" placeholder="-----BEGIN PRIVATE KEY-----"></textarea><p class="description"><?php esc_html_e( 'Paste the .p8 private key. Leave blank to keep the saved encrypted key.', 'yatoon-booking-system' ); ?></p></td></tr>
        <tr><th><?php esc_html_e( 'Apple return URL', 'yatoon-booking-system' ); ?></th><td><code><?php echo esc_html( self::callback_url() ); ?></code><p class="description"><?php esc_html_e( 'Add this exact HTTPS URL to the Return URLs for your Apple Services ID.', 'yatoon-booking-system' ); ?></p></td></tr>
        <?php
    }

    public static function start() {
        if ( ! self::enabled() ) { wp_die( esc_html__( 'Apple sign-in is not configured.', 'yatoon-booking-system' ), 400 ); }
        $state = wp_generate_password( 48, false, false );
        $nonce = wp_generate_password( 48, false, false );
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only value (pagination/sort/display preselection) or an externally-authenticated webhook/token endpoint where WP nonces do not apply; the corresponding state-changing action is separately gated by check_admin_referer()/capability checks. Verified in the 2026-09 security audit.
        $return_url = self::safe_return_url( esc_url_raw( wp_unslash( $_GET['return_url'] ?? home_url( '/' ) ) ) );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        set_transient( 'yatoon_apple_state_' . hash( 'sha256', $state ), array(
            'nonce' => $nonce, 'return_url' => $return_url, 'fingerprint' => self::fingerprint(),
        ), self::STATE_TTL );
        setcookie( 'yatoon_apple_state', hash_hmac( 'sha256', $state, wp_salt( 'nonce' ) ), array(
            'expires' => time() + self::STATE_TTL, 'path' => COOKIEPATH ? COOKIEPATH : '/',
            'domain' => COOKIE_DOMAIN ? COOKIE_DOMAIN : '', 'secure' => true, 'httponly' => true, 'samesite' => 'None',
        ) );
        $url = add_query_arg( array(
            'client_id' => self::service_id(), 'redirect_uri' => self::callback_url(),
            'response_type' => 'code id_token', 'response_mode' => 'form_post',
            'scope' => 'name email', 'state' => $state, 'nonce' => $nonce,
        ), 'https://appleid.apple.com/auth/authorize' );
        wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- fixed Apple endpoint.
        exit;
    }

    public static function callback() {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- OAuth callbacks cannot carry a WordPress nonce; the one-time state transient, signed SameSite cookie, request fingerprint, ID-token signature, audience, issuer and nonce are all verified below.
        $state = sanitize_text_field( wp_unslash( $_POST['state'] ?? '' ) );
        $key = 'yatoon_apple_state_' . hash( 'sha256', $state );
        $pending = $state ? get_transient( $key ) : false;
        delete_transient( $key );
        $cookie = sanitize_text_field( wp_unslash( $_COOKIE['yatoon_apple_state'] ?? '' ) );
        setcookie( 'yatoon_apple_state', '', array( 'expires' => time() - HOUR_IN_SECONDS, 'path' => COOKIEPATH ? COOKIEPATH : '/', 'domain' => COOKIE_DOMAIN ? COOKIE_DOMAIN : '', 'secure' => true, 'httponly' => true, 'samesite' => 'None' ) );
        $expected = $state ? hash_hmac( 'sha256', $state, wp_salt( 'nonce' ) ) : '';
        if ( ! is_array( $pending ) || ! $cookie || ! hash_equals( $expected, $cookie ) || ! hash_equals( (string) ( $pending['fingerprint'] ?? '' ), self::fingerprint() ) ) {
            self::redirect_error( home_url( '/' ), 'invalid_state' );
        }
        $return_url = self::safe_return_url( $pending['return_url'] ?? home_url( '/' ) );
        if ( isset( $_POST['error'] ) ) { self::redirect_error( $return_url, 'access_denied' ); }
        $client_secret = self::client_secret_jwt();
        if ( is_wp_error( $client_secret ) ) { self::redirect_error( $return_url, $client_secret->get_error_code() ); }
        $posted_token = sanitize_text_field( wp_unslash( $_POST['id_token'] ?? '' ) );
        $response = wp_remote_post( 'https://appleid.apple.com/auth/token', array( 'timeout' => 20, 'body' => array(
            'client_id' => self::service_id(), 'client_secret' => $client_secret,
            'code' => sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) ),
            'grant_type' => 'authorization_code', 'redirect_uri' => self::callback_url(),
        ) ) );
        if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) { self::redirect_error( $return_url, 'token_exchange' ); }
        $tokens = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! $posted_token || empty( $tokens['id_token'] ) || ! hash_equals( $posted_token, (string) $tokens['id_token'] ) ) { self::redirect_error( $return_url, 'token_mismatch' ); }
        $claims = self::validated_claims( $tokens['id_token'] ?? '', $pending['nonce'] ?? '' );
        if ( is_wp_error( $claims ) ) { self::redirect_error( $return_url, $claims->get_error_code() ); }
        $first_user_json = isset( $_POST['user'] ) ? sanitize_textarea_field( wp_unslash( $_POST['user'] ) ) : '';
        $first_user = json_decode( $first_user_json, true );
        if ( is_array( $first_user ) ) {
            $first = sanitize_text_field( $first_user['name']['firstName'] ?? '' );
            $last = sanitize_text_field( $first_user['name']['lastName'] ?? '' );
            $claims['name'] = trim( $first . ' ' . $last );
        }
        if ( ! class_exists( 'YATOON_Customer_Portal' ) || ! YATOON_Customer_Portal::get_instance() ) { self::redirect_error( $return_url, 'portal_unavailable' ); }
        $customer = YATOON_Customer_Portal::get_instance()->login_from_apple( $claims );
        if ( is_wp_error( $customer ) ) { self::redirect_error( $return_url, $customer->get_error_code() ); }
        self::remember_link( absint( $customer['local_client_id'] ?? 0 ), $claims, sanitize_text_field( $customer['square_id'] ?? '' ) );
        $handoff = YATOON_Customer_Portal::get_instance()->create_login_handoff( $customer );
        $redirect_args = array( 'yatoon_apple_login' => 'success' );
        if ( $handoff ) { $redirect_args['yatoon_customer_handoff'] = rawurlencode( $handoff ); }
        wp_safe_redirect( add_query_arg( $redirect_args, $return_url ) );
        exit;
    }

    private static function client_secret_jwt() {
        $header = self::base64url_encode( wp_json_encode( array( 'alg' => 'ES256', 'kid' => self::key_id() ) ) );
        $now = time();
        $payload = self::base64url_encode( wp_json_encode( array(
            'iss' => self::team_id(), 'iat' => $now, 'exp' => $now + HOUR_IN_SECONDS,
            'aud' => 'https://appleid.apple.com', 'sub' => self::service_id(),
        ) ) );
        $input = $header . '.' . $payload;
        $key = openssl_pkey_get_private( self::private_key() );
        if ( ! $key || ! openssl_sign( $input, $der, $key, OPENSSL_ALGO_SHA256 ) ) { return new WP_Error( 'apple_private_key' ); }
        $signature = self::der_to_jose( $der );
        return $signature ? $input . '.' . self::base64url_encode( $signature ) : new WP_Error( 'apple_private_key' );
    }

    private static function validated_claims( $jwt, $nonce ) {
        $parts = explode( '.', (string) $jwt );
        if ( 3 !== count( $parts ) ) { return new WP_Error( 'invalid_id_token' ); }
        $header = json_decode( self::base64url_decode( $parts[0] ), true );
        $payload = json_decode( self::base64url_decode( $parts[1] ), true );
        if ( ! is_array( $header ) || ! is_array( $payload ) || 'RS256' !== ( $header['alg'] ?? '' ) || empty( $header['kid'] ) ) { return new WP_Error( 'invalid_id_token' ); }
        $keys = get_transient( 'yatoon_apple_jwks' );
        if ( ! is_array( $keys ) ) {
            $response = wp_remote_get( 'https://appleid.apple.com/auth/keys', array( 'timeout' => 15 ) );
            $keys = ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
            if ( is_array( $keys ) ) { set_transient( 'yatoon_apple_jwks', $keys, 12 * HOUR_IN_SECONDS ); }
        }
        $jwk = null;
        foreach ( (array) ( $keys['keys'] ?? array() ) as $candidate ) { if ( hash_equals( (string) $header['kid'], (string) ( $candidate['kid'] ?? '' ) ) ) { $jwk = $candidate; break; } }
        $pem = is_array( $jwk ) ? self::rsa_jwk_to_pem( $jwk ) : '';
        $verified = $pem && 1 === openssl_verify( $parts[0] . '.' . $parts[1], self::base64url_decode( $parts[2] ), $pem, OPENSSL_ALGO_SHA256 );
        $aud = (array) ( $payload['aud'] ?? array() );
        $email = sanitize_email( $payload['email'] ?? '' );
        if ( ! $verified || 'https://appleid.apple.com' !== ( $payload['iss'] ?? '' ) || ! in_array( self::service_id(), $aud, true )
            || (int) ( $payload['exp'] ?? 0 ) < time() - 30 || (int) ( $payload['iat'] ?? 0 ) > time() + 300
            || ! hash_equals( (string) $nonce, (string) ( $payload['nonce'] ?? '' ) ) || empty( $payload['sub'] )
            || ( $email && ! filter_var( $payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN ) ) ) {
            return new WP_Error( 'invalid_id_claims' );
        }
        return array( 'sub' => sanitize_text_field( $payload['sub'] ), 'email' => $email, 'name' => '', 'is_private_email' => filter_var( $payload['is_private_email'] ?? false, FILTER_VALIDATE_BOOLEAN ) );
    }

    private static function remember_link( $account_id, array $claims, $square_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_identity_links';
        $where = array( 'account_type' => 'customer', 'provider' => 'apple', 'provider_subject' => sanitize_text_field( $claims['sub'] ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $id = yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE account_type='customer' AND provider='apple' AND provider_subject=%s LIMIT 1", $claims['sub'] ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $data = array( 'account_id' => absint( $account_id ), 'verified_email' => sanitize_email( $claims['email'] ?? '' ), 'external_account_id' => sanitize_text_field( $square_id ), 'last_login_at' => current_time( 'mysql', true ) );
        if ( $id ) { yatoon_db_update( $table, $data, array( 'id' => absint( $id ) ), array( '%d', '%s', '%s', '%s' ), array( '%d' ) ); }
        else { yatoon_db_insert( $table, array_merge( $where, $data, array( 'created_at' => current_time( 'mysql', true ) ) ), array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ) ); }
    }

    /** Attach an authenticated Apple identity to a booking created in-session. */
    public static function reconcile_customer_link( $booking ) {
        if ( ! class_exists( 'YATOON_Customer_Portal' ) || ! YATOON_Customer_Portal::get_instance() ) { return; }
        $customer = (array) YATOON_Customer_Portal::get_instance()->current_customer();
        if ( 'apple' !== ( $customer['identity_provider'] ?? '' ) || empty( $customer['identity_sub'] ) ) { return; }
        global $wpdb;
        $email = sanitize_email( $booking['customer_email'] ?? '' );
        $phone = YATOON_Request_Guard::normalize_phone_digits( sanitize_text_field( $booking['customer_phone'] ?? '' ) );
        $identity = YATOON_Customer_Portal::get_instance()->current_verified_identity();
        // Form contacts are not proof of ownership of the profile being linked.
        if ( ! $email || empty( $identity['email'] ) || ! hash_equals( strtolower( $identity['email'] ), strtolower( $email ) ) ) { $email = ''; }
        $verified_phone = YATOON_Request_Guard::normalize_phone_digits( $identity['phone'] ?? '' );
        if ( ! $phone || ! $verified_phone || ! hash_equals( $verified_phone, $phone ) ) { $phone = ''; }
        if ( ! $email && ! $phone ) { return; }
        $client_id = 0;
        if ( $email ) {
            $client_id = absint( yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_clients WHERE LOWER(customer_email)=LOWER(%s) ORDER BY id DESC LIMIT 1", $email ) ) );
        }
        if ( ! $client_id && $phone ) {
            $rows = yatoon_db_get_results( "SELECT id,customer_phone FROM {$wpdb->prefix}yatoon_clients ORDER BY id DESC LIMIT 500" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            foreach ( $rows as $row ) { if ( $phone === YATOON_Request_Guard::normalize_phone_digits( $row->customer_phone ) ) { $client_id = absint( $row->id ); break; } }
        }
        if ( ! $client_id ) { return; }
        $update = array( 'account_id' => $client_id, 'last_login_at' => current_time( 'mysql', true ) );
        $formats = array( '%d', '%s' );
        if ( ! empty( $booking['square_booking_id'] ) && class_exists( 'YATOON_Square_API' ) ) {
            $result = ( new YATOON_Square_API() )->get_booking( sanitize_text_field( $booking['square_booking_id'] ) );
            $square_id = is_array( $result ) ? sanitize_text_field( $result['booking']['customer_id'] ?? '' ) : '';
            $square_customer = $square_id ? ( new YATOON_Square_API() )->get_customer( $square_id ) : null;
            if ( is_array( $square_customer ) && YATOON_Customer_Portal::get_instance()->external_customer_is_verified( $square_customer ) ) { $update['external_account_id'] = $square_id; $formats[] = '%s'; }
        }
        yatoon_db_update( $wpdb->prefix . 'yatoon_identity_links', $update, array( 'account_type' => 'customer', 'provider' => 'apple', 'provider_subject' => sanitize_text_field( $customer['identity_sub'] ) ), $formats, array( '%s', '%s', '%s' ) );
    }

    private static function rsa_jwk_to_pem( array $jwk ) {
        if ( empty( $jwk['n'] ) || empty( $jwk['e'] ) ) { return ''; }
        $modulus = self::asn1_integer( self::base64url_decode( $jwk['n'] ) );
        $exponent = self::asn1_integer( self::base64url_decode( $jwk['e'] ) );
        $rsa = "\x30" . self::asn1_length( strlen( $modulus . $exponent ) ) . $modulus . $exponent;
        $algorithm = hex2bin( '300d06092a864886f70d0101010500' );
        $bitstring = "\x03" . self::asn1_length( strlen( $rsa ) + 1 ) . "\x00" . $rsa;
        $spki = "\x30" . self::asn1_length( strlen( $algorithm . $bitstring ) ) . $algorithm . $bitstring;
        // phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- standard base64 encoding for HTTP Basic Auth headers / HMAC signatures / JWK key material, not code obfuscation.
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $spki ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
        // phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
    }

    private static function asn1_integer( $bytes ) {
        $bytes = ltrim( (string) $bytes, "\x00" );
        if ( '' === $bytes ) { $bytes = "\x00"; }
        if ( ord( $bytes[0] ) & 0x80 ) { $bytes = "\x00" . $bytes; }
        return "\x02" . self::asn1_length( strlen( $bytes ) ) . $bytes;
    }

    private static function asn1_length( $length ) {
        if ( $length < 128 ) { return chr( $length ); }
        $encoded = '';
        while ( $length > 0 ) { $encoded = chr( $length & 0xff ) . $encoded; $length >>= 8; }
        return chr( 0x80 | strlen( $encoded ) ) . $encoded;
    }

    private static function der_to_jose( $der ) {
        $offset = 0;
        if ( ord( $der[ $offset++ ] ?? "\0" ) !== 0x30 ) { return ''; }
        self::der_length( $der, $offset );
        if ( ord( $der[ $offset++ ] ?? "\0" ) !== 0x02 ) { return ''; }
        $rlen = self::der_length( $der, $offset ); $r = substr( $der, $offset, $rlen ); $offset += $rlen;
        if ( ord( $der[ $offset++ ] ?? "\0" ) !== 0x02 ) { return ''; }
        $slen = self::der_length( $der, $offset ); $s = substr( $der, $offset, $slen );
        $r = str_pad( substr( ltrim( $r, "\x00" ), -32 ), 32, "\x00", STR_PAD_LEFT );
        $s = str_pad( substr( ltrim( $s, "\x00" ), -32 ), 32, "\x00", STR_PAD_LEFT );
        return $r . $s;
    }

    private static function der_length( $data, &$offset ) {
        $length = ord( $data[ $offset++ ] ?? "\0" );
        if ( $length < 128 ) { return $length; }
        $bytes = $length & 0x7f; $length = 0;
        while ( $bytes-- > 0 ) { $length = ( $length << 8 ) | ord( $data[ $offset++ ] ?? "\0" ); }
        return $length;
    }

    // phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- standard base64 encoding for an HTTP Basic Auth header / HMAC signature / JWK key material, not code obfuscation.
    private static function base64url_encode( $value ) { return rtrim( strtr( base64_encode( (string) $value ), '+/', '-_' ), '=' ); }
    // phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
    // phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- standard base64 decoding of HTTP/JWT/crypto payloads, not code obfuscation; call site uses the strict-mode 2nd argument or validates the decoded result.
    private static function base64url_decode( $value ) { $value = strtr( (string) $value, '-_', '+/' ); return (string) base64_decode( $value . str_repeat( '=', ( 4 - strlen( $value ) % 4 ) % 4 ), true ); }
    // phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
    private static function fingerprint() { return hash_hmac( 'sha256', substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ), 0, 255 ), wp_salt( 'nonce' ) ); }
    private static function safe_return_url( $url ) { $fallback = self::portal_fallback(); $url = wp_validate_redirect( esc_url_raw( rawurldecode( (string) $url ) ), $fallback ); return 0 === strpos( $url, home_url() ) ? $url : $fallback; }
    private static function portal_fallback() { return class_exists( 'YATOON_Customer_Portal' ) && YATOON_Customer_Portal::portal_url() ? YATOON_Customer_Portal::portal_url() : home_url( '/' ); }
    private static function redirect_error( $return_url, $code ) { wp_safe_redirect( add_query_arg( 'yatoon_identity_error', sanitize_key( $code ), self::safe_return_url( $return_url ) ) ); exit; }
}
