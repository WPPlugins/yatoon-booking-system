<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

$staff_title_config = YATOON_Staff_Terminology::config();
$staff_title_heading = sprintf(
    'an' === $staff_title_config['article'] ? YATOON_Customer_Language::customer_text( 'Select an %s' ) : YATOON_Customer_Language::customer_text( 'Select a %s' ),
    $staff_title_config['singular']
);
// -- Location context --------------------------------------------------------
if ( ! isset( $yatoon_location ) ) { $yatoon_location = null;
}
if ( $yatoon_location && ! empty( $yatoon_location->color_accent ) ) {
    // 4.6.2: was esc_attr( $yatoon_location->color_accent ), then interpolated
    // six times into a <style> block.
    //
    // esc_attr() escapes for an HTML *attribute*: it handles & < > " ' and leaves
    // ; { } ( ) : / untouched, because none of those end an attribute value. All
    // of them are meaningful inside a CSS declaration block, so esc_attr() is
    // simply the wrong escaper for this context - a value of
    //   red;}  .sbs-booking-container *{background:url(//evil/x)
    // survives it intact and closes the rule early.
    //
    // Not currently exploitable: class-yatoon-locations.php:114 runs
    // sanitize_hex_color() on the way into the database, so nothing but #rgb /
    // #rrggbb can be stored. That is one guard, on one write path, and it is not
    // this file's guard - a future import, migration, REST write or direct
    // yatoon_db_update() would bypass it silently and this output would not notice.
    // Escape at the point of output, in the escaper that matches the context.
    //
    // sanitize_hex_color() returns null for anything that is not a valid hex
    // colour, and an unusable accent is a reason to emit nothing at all rather
    // than a broken rule: the stylesheet defaults then apply, which is the same
    // thing that happens when a location has no accent set.
    $yatoon_location_accent = sanitize_hex_color( $yatoon_location->color_accent );
    if ( $yatoon_location_accent ) {
        echo '<style>.sbs-booking-container{--primary-color:' . esc_html( $yatoon_location_accent ) . ';--primary-hover:' . esc_html( $yatoon_location_accent ) . ';--sbs-primary:' . esc_html( $yatoon_location_accent ) . ';--sbs-secondary:' . esc_html( $yatoon_location_accent ) . ';--y4-primary:' . esc_html( $yatoon_location_accent ) . ';--y4-primary-strong:' . esc_html( $yatoon_location_accent ) . ';}</style>';
    }
}
// Button labels from admin settings.
//
// FIX (4.4.3): these used get_option( $name, $default ) directly, but that
// default only applies when the option ROW IS ABSENT. Once the settings form
// has been saved with a blank field the option exists as an empty string, and
// get_option() dutifully returns ''. Every affected button then rendered as
// `<button class="sbs-book-btn"></button>` -- a coloured rectangle with no
// text at all, and no accessible name for screen readers. Observed live: the
// service cards' Add button was blank on the booking form.
//
// class-yatoon-frontend.php already guarded the same values with `?:` when
// building btnLabels for JS, so the two paths disagreed. Use the same guard
// here. Falling back on an empty string is always right for a button label:
// an invisible button is never the intent.
$_sbs_lbl_add     = esc_html( YATOON_Customer_Language::customer_button_label( trim( (string) get_option( 'yatoon_add_btn_label',      'Add' ) )                  ?: 'Add' ) );
$_sbs_lbl_back    = esc_html( YATOON_Customer_Language::customer_button_label( trim( (string) get_option( 'yatoon_back_btn_label',     'Back' ) )                 ?: 'Back' ) );
$_sbs_lbl_cont    = esc_html( YATOON_Customer_Language::customer_button_label( trim( (string) get_option( 'yatoon_continue_btn_label', 'Continue' ) )             ?: 'Continue' ) );
$_sbs_lbl_more    = esc_html( YATOON_Customer_Language::customer_button_label( trim( (string) get_option( 'yatoon_addmore_btn_label',  '+ Add More Services' ) )  ?: '+ Add More Services' ) );
$_sbs_lbl_more2   = esc_html( YATOON_Customer_Language::customer_button_label( trim( (string) get_option( 'yatoon_addmore2_btn_label', '+ Add More Services' ) )  ?: '+ Add More Services' ) );
$_sbs_lbl_confirm = esc_html( YATOON_Customer_Language::customer_button_label( trim( (string) get_option( 'yatoon_confirm_btn_label',  'Confirm Booking' ) )      ?: 'Confirm Booking' ) );
// Multi-appointment mode
$_sbs_multi_appt  = get_option('yatoon_multi_appointment', '1') === '1';
$_sbs_consent_enabled = get_option('yatoon_consent_enabled', '0') === '1';
$_sbs_consent_title = get_option('yatoon_consent_title', 'Consent & Release');
$_sbs_consent_text = get_option('yatoon_consent_text', 'I understand the nature of the selected service(s), have disclosed any relevant allergies, sensitivities, medical conditions, or concerns, and agree to receive the service(s).');
$_sbs_consent_signature_label = get_option('yatoon_consent_signature_label', 'Type your full name as your signature');
$_sbs_policy_enabled = get_option('yatoon_policy_enabled', '0') === '1';
$_sbs_policy_require_ack = get_option('yatoon_policy_require_ack', '1') === '1';
$_sbs_policy_title = get_option('yatoon_policy_title', 'Cancellation & No-Show Policy');
$_sbs_policy_text = get_option('yatoon_policy_text', 'Please let us know as soon as possible if you need to cancel or reschedule. This helps us offer the time to another customer. At this time, we do not charge cancellation or no-show fees.');
$_sbs_policy_ack_label = get_option('yatoon_policy_ack_label', 'I have read and understand the cancellation and no-show policy.');
$_sbs_show_success_next = get_option('yatoon_show_success_next', '1') === '1';
$_sbs_success_next_title = get_option('yatoon_success_next_title', __( 'What happens next', 'yatoon-booking-system' ));
$_sbs_success_pay_later_text = get_option('yatoon_success_pay_later_text', YATOON_Customer_Language::customer_text( 'Please pay at the salon after your service is completed.' ));
$_sbs_success_deposit_text = get_option('yatoon_success_deposit_text', YATOON_Customer_Language::customer_text( 'Your deposit is recorded and applied to your visit.' ));
$_sbs_success_followup_text = get_option('yatoon_success_followup_text', YATOON_Customer_Language::customer_text( 'You can add this visit to your calendar, manage the booking, or book again below.' ));
$_sbs_show_availability_source_note = get_option('yatoon_show_availability_source_note', '1') === '1';
$_sbs_popular_label = get_option('yatoon_service_popular_label', 'Popular');
$_sbs_any_service_policy = false;
$_sbs_any_service_consent = false;
foreach ((array) $services as $_sbs_service_rule) {
    if (!empty($_sbs_service_rule->require_policy)) {
        $_sbs_any_service_policy = true;
    }
    if (!empty($_sbs_service_rule->require_consent)) {
        $_sbs_any_service_consent = true;
    }
}
$_sbs_render_policy = $_sbs_policy_enabled || $_sbs_any_service_policy;
$_sbs_render_consent = $_sbs_consent_enabled || $_sbs_any_service_consent;

YATOON_Service_Pricing::preload( $services );
if ( ! function_exists( 'yatoon_service_option_summary' ) ) {
    function yatoon_service_option_summary( $service ) {
        return YATOON_Service_Pricing::summary( $service );
    }
}
?>
<?php
$yatoon_booking_template = sanitize_key((string) get_option('yatoon_booking_template', 'beauty'));
if (!in_array($yatoon_booking_template, array('custom', 'clean', 'beauty', 'luxury', 'modern', 'festive-red', 'halloween', 'emerald'), true)) {
    $yatoon_booking_template = 'beauty';
}
$yatoon_booking_color_scheme = sanitize_key((string) get_option('yatoon_booking_color_scheme', 'follow-system'));
if (!in_array($yatoon_booking_color_scheme, array('follow-system', 'light', 'dark'), true)) {
    $yatoon_booking_color_scheme = 'follow-system';
}
$yatoon_test_mode_active = get_option('yatoon_test_booking_mode', '0') === '1'
    && YATOON_Access::owner()
    && !empty($_GET['yatoon_test_booking']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display toggle already gated by manage_options + an explicit admin-enabled option; no state change.
$yatoon_snowfall_enabled = get_option('yatoon_booking_snowfall_enabled', '0') === '1';
$yatoon_bats_enabled = get_option('yatoon_booking_bats_enabled', '0') === '1';
$yatoon_pumpkins_enabled = get_option('yatoon_booking_pumpkins_enabled', '0') === '1';
$yatoon_emerald_effect_enabled = get_option('yatoon_booking_emerald_effect_enabled', '0') === '1';
$yatoon_leaves_enabled = get_option('yatoon_booking_leaves_enabled', '0') === '1';
?>
<div class="sbs-booking-container yatoon-template-<?php echo esc_attr($yatoon_booking_template); ?> yatoon-booking-mode-<?php echo esc_attr( $atts['mode'] ?? 'standard' ); ?><?php echo $yatoon_test_mode_active ? ' yatoon-test-mode' : ''; ?><?php echo $yatoon_snowfall_enabled && 'festive-red' === $yatoon_booking_template ? ' yatoon-festive-snowfall' : ''; ?><?php echo $yatoon_bats_enabled && 'halloween' === $yatoon_booking_template ? ' yatoon-halloween-bats' : ''; ?><?php echo $yatoon_pumpkins_enabled && 'halloween' === $yatoon_booking_template ? ' yatoon-halloween-pumpkins' : ''; ?><?php echo $yatoon_emerald_effect_enabled && 'emerald' === $yatoon_booking_template ? ' yatoon-emerald-sparkles' : ''; ?><?php echo $yatoon_leaves_enabled && 'emerald' === $yatoon_booking_template ? ' yatoon-emerald-leaves' : ''; ?>" data-yatoon-color-scheme="<?php echo esc_attr( $yatoon_booking_color_scheme ); ?>" data-preselect-service="<?php echo esc_attr( absint( $atts['service_id'] ?? 0 ) ); ?>" data-preselect-staff="<?php echo esc_attr( absint( $atts['staff_id'] ?? 0 ) ); ?>" data-preselect-category="<?php echo esc_attr( sanitize_text_field( $atts['category'] ?? '' ) ); ?>">
    <?php if ($yatoon_snowfall_enabled && 'festive-red' === $yatoon_booking_template) : ?>
    <div class="yatoon-snowfall-layer" aria-hidden="true">
        <span class="yatoon-snowflake">❄</span><span class="yatoon-snowflake">❅</span><span class="yatoon-snowflake">❄</span><span class="yatoon-snowflake">❆</span><span class="yatoon-snowflake">❅</span><span class="yatoon-snowflake">❄</span><span class="yatoon-snowflake">❆</span>
    </div>
    <?php endif; ?>
    <?php if ($yatoon_bats_enabled && 'halloween' === $yatoon_booking_template) : ?>
    <div class="yatoon-bat-layer" aria-hidden="true">
        <span class="yatoon-bat"></span><span class="yatoon-bat"></span><span class="yatoon-bat"></span><span class="yatoon-bat"></span><span class="yatoon-bat"></span>
    </div>
    <?php endif; ?>
    <?php if ($yatoon_pumpkins_enabled && 'halloween' === $yatoon_booking_template) : ?>
    <div class="yatoon-pumpkin-layer" aria-hidden="true">
        <span class="yatoon-pumpkin-emoji">🎃</span><span class="yatoon-pumpkin-emoji">🎃</span><span class="yatoon-pumpkin-emoji">🎃</span><span class="yatoon-pumpkin-emoji">🎃</span>
    </div>
    <?php endif; ?>
    <?php if ($yatoon_emerald_effect_enabled && 'emerald' === $yatoon_booking_template) : ?>
    <div class="yatoon-sparkle-layer" aria-hidden="true">
        <span class="yatoon-sparkle">✦</span><span class="yatoon-sparkle">·</span><span class="yatoon-sparkle">✦</span><span class="yatoon-sparkle">·</span><span class="yatoon-sparkle">✦</span><span class="yatoon-sparkle">·</span><span class="yatoon-sparkle">✦</span>
    </div>
    <?php endif; ?>
    <?php if ($yatoon_leaves_enabled && 'emerald' === $yatoon_booking_template) : ?>
    <div class="yatoon-leaf-layer" aria-hidden="true">
        <span class="yatoon-leaf">🍂</span><span class="yatoon-leaf">🍁</span><span class="yatoon-leaf">🍂</span><span class="yatoon-leaf">🍁</span><span class="yatoon-leaf">🍂</span><span class="yatoon-leaf">🍁</span><span class="yatoon-leaf">🍂</span>
    </div>
    <?php endif; ?>
    <?php if ($yatoon_test_mode_active) : ?>
        <div class="yatoon-test-ribbon"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Test booking mode' ) ); ?></div>
    <?php endif; ?>
    <!--
      4.5.0 accessibility: this wizard swaps its whole visible panel on every
      step change and reports validation failures by injecting a .sbs-error
      div. A sighted user sees both instantly; a screen reader user previously
      got no announcement for either, because neither the panel nor the error
      lives in a live region. One polite region here, updated by the step
      router and the error path in frontend.js, covers both without the
      chattiness of marking every panel aria-live.
    -->
    <div id="sbs-a11y-status" class="screen-reader-text" role="status" aria-live="polite" aria-atomic="true"></div>
    <div id="sbs-a11y-alert" class="screen-reader-text" role="alert" aria-live="assertive" aria-atomic="true"></div>
    <div class="sbs-booking-layout">
        <!-- Left main content -->
        <div class="sbs-booking-main">

            <!-- Progress bar (hidden on step 1, visible step 2+, clickable to go back) -->
            <div id="sbs-progress-bar" class="sbs-progress-bar sbs-progress-bar-reserved" style="display:none;" role="navigation" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Booking steps' ) ); ?>">
                <button type="button" class="sbs-prog-step" data-go="1" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Go to service step' ) ); ?>">
                    <span class="sbs-prog-dot">1</span>
                    <span class="sbs-prog-label"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Service' ) ); ?></span>
                </button>
                <div class="sbs-prog-line"></div>
                <button type="button" class="sbs-prog-step" data-go="2" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Go to options step' ) ); ?>">
                    <span class="sbs-prog-dot">2</span>
                    <span class="sbs-prog-label"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Options' ) ); ?></span>
                </button>
                <div class="sbs-prog-line"></div>
                <button type="button" class="sbs-prog-step" data-go="3" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Go to staff step' ) ); ?>">
                    <span class="sbs-prog-dot">3</span>
                    <span class="sbs-prog-label"><?php echo esc_html( ucfirst( $staff_title_config['singular'] ) ); ?></span>
                </button>
                <div class="sbs-prog-line"></div>
                <button type="button" class="sbs-prog-step" data-go="4" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Go to date and time step' ) ); ?>">
                    <span class="sbs-prog-dot">4</span>
                    <span class="sbs-prog-label"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Date & Time' ) ); ?></span>
                </button>
                <div class="sbs-prog-line"></div>
                <button type="button" class="sbs-prog-step" data-go="5" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Go to details step' ) ); ?>">
                    <span class="sbs-prog-dot">5</span>
                    <span class="sbs-prog-label"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Confirm' ) ); ?></span>
                </button>
            </div>

            <!-- My Appointments top banner -->
            <?php
            $portal_banner_enabled = '1' === (string) get_option('yatoon_show_portal_banner', '1');
            $portal_url            = class_exists( 'YATOON_Customer_Portal' ) ? YATOON_Customer_Portal::portal_url() : get_option('yatoon_portal_url', '');
            $portal_label          = get_option('yatoon_portal_label', 'My Appointments');
            $portal_prompt         = class_exists( 'YATOON_Apple_Identity' ) ? YATOON_Apple_Identity::customer_banner_prompt() : YATOON_Customer_Language::customer_text( 'Your appointments' );
            $portal_new_tab        = get_option('yatoon_portal_new_tab', '0');
            $portal_customer       = class_exists( 'YATOON_Customer_Portal' ) && YATOON_Customer_Portal::get_instance() ? (array) YATOON_Customer_Portal::get_instance()->current_customer() : array();
            $portal_return_url     = ( is_ssl() ? 'https://' : 'http://' ) . sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ) ) . sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '/' ) );
            $portal_signin_menu    = class_exists( 'YATOON_Apple_Identity' ) && empty( $portal_customer ) ? YATOON_Apple_Identity::customer_menu_html( $portal_return_url, $portal_url ) : '';
            YATOON_Booking_Header::render( $portal_return_url, $portal_url, $portal_customer );
            $portal_banner_visible = ! YATOON_Booking_Header::enabled() && $portal_banner_enabled && ( $portal_signin_menu || ( $portal_url && $portal_customer ) );
            if ($portal_banner_visible) : ?>
            <div class="sbs-portal-banner">
                <div class="sbs-portal-banner-copy">
                    <strong class="sbs-portal-banner-text"><?php echo esc_html( $portal_customer ? sprintf( /* translators: %s is the customer's display name. */ YATOON_Customer_Language::customer_text( 'Welcome back, %s' ), ! empty( $portal_customer['name'] ) ? $portal_customer['name'] : YATOON_Customer_Language::customer_text( 'there' ) ) : $portal_prompt ); ?></strong>
                    <span class="sbs-portal-banner-subtext"><?php echo esc_html( $portal_customer ? YATOON_Customer_Language::customer_text( 'View and manage your appointments.' ) : YATOON_Apple_Identity::customer_banner_subtext( $portal_url ) ); ?></span>
                </div>
                <?php if ( $portal_signin_menu ) : ?>
                    <?php echo $portal_signin_menu; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by helper. ?>
                <?php else : ?>
                    <div class="sbs-portal-banner-actions">
                        <a href="<?php echo esc_url($portal_url); ?>" class="sbs-portal-banner-link sbs-portal-manage-link">&#128100; <?php echo esc_html( $portal_label ); ?> &rarr;</a>
                        <form class="sbs-portal-banner-signout-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <input type="hidden" name="action" value="yatoon_portal_logout_return">
                            <input type="hidden" name="return_url" value="<?php echo esc_url( $portal_return_url ); ?>">
                            <?php wp_nonce_field( 'yatoon_portal_logout_return' ); ?>
                            <button type="submit" class="sbs-portal-banner-signout" title="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Sign out and use a different customer account' ) ); ?>"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Sign out' ) ); ?></button>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <?php
            // Fresha-style customer-facing venue header.
            $yatoon_show_venue   = get_option('yatoon_show_venue_hero', '1') === '1';
            $yatoon_venue_kicker = get_option('yatoon_venue_kicker', 'Book online');
            $yatoon_venue_name    = get_option('yatoon_business_name', get_bloginfo('name'));
            $yatoon_venue_address = get_option('yatoon_business_address', get_option('sbs_business_address', ''));
            $yatoon_venue_phone   = get_option('yatoon_business_phone', get_option('yatoon_contact_phone', ''));
            $yatoon_venue_rating  = get_option('yatoon_public_rating_label', 'Trusted local salon');
            $yatoon_pay_later     = get_option('yatoon_venue_pay_later_label', 'Book now, pay later');
            $yatoon_deposit_label = get_option('yatoon_venue_deposit_label', 'Secure deposit available');
            $yatoon_payment_gateways = YATOON_Frontend::payment_gateways();
            $yatoon_deposit_on       = get_option( 'yatoon_deposit_enabled', '0' ) === '1'
                && in_array( true, $yatoon_payment_gateways, true );
            $yatoon_service_count = is_array($services) ? count($services) : 0;
            $yatoon_price_values  = array();
            foreach ((array) $services as $yatoon_price_service) {
                $yatoon_minimum = YATOON_Service_Pricing::summary( $yatoon_price_service )['minimum_price'];
                if ( null !== $yatoon_minimum ) {
                    $yatoon_price_values[] = $yatoon_minimum;
                }
            }
            $yatoon_from_price = !empty($yatoon_price_values) ? min($yatoon_price_values) : 0;
            ?>
            <?php if ($yatoon_show_venue) : ?>
            <section class="sbs-venue-hero" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Booking venue' ) ); ?>">
                <div class="sbs-venue-hero-main">
                    <span class="sbs-venue-kicker"><?php echo esc_html($yatoon_venue_kicker); ?></span>
                    <h2><?php echo esc_html($yatoon_venue_name ? $yatoon_venue_name : YATOON_Customer_Language::customer_text( 'Book your visit' )); ?></h2>
                    <div class="sbs-venue-meta">
                        <?php if ($yatoon_venue_address) : ?>
                            <span><?php echo esc_html($yatoon_venue_address); ?></span>
                        <?php endif; ?>
                        <?php if ($yatoon_venue_phone) : ?>
                            <span><?php echo esc_html($yatoon_venue_phone); ?></span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="sbs-venue-proof">
                    <span><?php echo esc_html($yatoon_venue_rating); ?></span>
                    <span><?php echo esc_html( sprintf( /* translators: %d: number of bookable services. */ _n( '%d service', '%d services', (int) $yatoon_service_count, 'yatoon-booking-system' ), (int) $yatoon_service_count ) ); ?></span>
                    <?php if ($yatoon_from_price > 0) : ?>
                        <span><?php echo esc_html( sprintf( YATOON_Customer_Language::customer_text( 'from %s' ), yatoon_money( $yatoon_from_price, floor( $yatoon_from_price ) === (float) $yatoon_from_price ? 0 : null ) ) ); ?></span>
                    <?php endif; ?>
                    <span><?php echo esc_html($yatoon_deposit_on ? $yatoon_deposit_label : $yatoon_pay_later); ?></span>
                </div>
            </section>
            <div class="sbs-venue-trust-strip" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Booking highlights' ) ); ?>">
                <div>
                    <strong><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Fast booking' ) ); ?></strong>
                    <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Choose service, staff, and time in minutes' ) ); ?></span>
                </div>
                <div>
                    <strong><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Clear pricing' ) ); ?></strong>
                    <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Review your total before confirming' ) ); ?></span>
                </div>
                <div>
                    <strong><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Easy changes' ) ); ?></strong>
                    <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Manage appointment details after booking' ) ); ?></span>
                </div>
            </div>
            <?php endif; ?>

            <!-- Title -->
            <?php if ( '1' === (string) get_option( 'yatoon_show_booking_title', '1' ) ) : ?>
                <?php $yatoon_booking_title = trim( (string) get_option( 'yatoon_booking_title', '' ) ); ?>
                <h1 id="sbs-main-title" class="sbs-page-title"><?php echo esc_html( '' !== $yatoon_booking_title ? $yatoon_booking_title : YATOON_Customer_Language::customer_text( 'Book your visit' ) ); ?></h1>
            <?php endif; ?>

            <?php if ( $yatoon_location && ( ! empty( $yatoon_location->description ) || ! empty( $yatoon_location->address ) ) ) : ?>
            <div class="sbs-location-banner">
                <span class="sbs-location-pin" aria-hidden="true">&#128205;</span>
                <div>
                    <strong class="sbs-location-title"><?php echo esc_html( $yatoon_location->name ); ?></strong>
                    <?php if ( ! empty( $yatoon_location->description ) ) : ?>
                    <p class="sbs-location-desc"><?php echo esc_html( $yatoon_location->description ); ?></p>
                    <?php endif; ?>
                    <?php if ( ! empty( $yatoon_location->address ) ) : ?>
                    <p class="sbs-location-address"><?php echo esc_html( $yatoon_location->address ); ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Step 1: Select Service -->
            <div class="sbs-form-step sbs-step-1 active" role="group" aria-labelledby="sbs-step-1-label" aria-hidden="false"><span id="sbs-step-1-label" class="screen-reader-text"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Choose service' ) ); ?></span>
                <?php
                // All storefronts share the Services category manager settings.
                $cat_label_map = array();
                // Collect categories that actually exist in the database
                $existing_cats = array();
                foreach ($services as $service) {
                    if ($service->category && !in_array($service->category, $existing_cats)) {
                        $existing_cats[] = $service->category;
                    }
                }

                $categories = class_exists( 'YATOON_Service_Categories' )
                    ? YATOON_Service_Categories::ordered( $existing_cats ) : $existing_cats;
                foreach ( $categories as $cat ) {
                    $cat_label_map[ $cat ] = class_exists( 'YATOON_Service_Categories' )
                        ? YATOON_Service_Categories::label( $cat ) : $cat;
                }

                // Re-sort $services in category order
                $sorted_services = array();
                foreach ($categories as $cat) {
                    foreach ($services as $service) {
                        if (strcasecmp(trim($service->category), trim($cat)) === 0) {
                            $sorted_services[] = $service;
                        }
                    }
                }
                foreach ($services as $service) {
                    if (empty($service->category)) {
                        $sorted_services[] = $service;
                    }
                }
                $services = $sorted_services;
                // Read max guests directly to avoid scope issues
                $_sbs_max_guests = yatoon_effective_max_guests();
                ?>
                <!-- Appointment type selector: shown ABOVE category tabs -->
                <?php
                $yatoon_appt_type_layout = get_option( 'yatoon_appt_type_layout', 'stacked' );
                $yatoon_appt_type_layout = in_array( $yatoon_appt_type_layout, array( 'stacked', 'side-by-side' ), true ) ? $yatoon_appt_type_layout : 'stacked';
                $yatoon_appt_type_size = get_option( 'yatoon_appt_type_size', 'compact' );
                $yatoon_appt_type_size = in_array( $yatoon_appt_type_size, array( 'compact', 'standard', 'large' ), true ) ? $yatoon_appt_type_size : 'compact';
                $yatoon_appt_type_title_size = max( 12, min( 24, absint( get_option( 'yatoon_appt_type_title_size', 18 ) ) ) );
                ?>
                <div class="sbs-appt-type-wrap sbs-appt-type-layout-<?php echo esc_attr( $yatoon_appt_type_layout ); ?> sbs-appt-type-size-<?php echo esc_attr( $yatoon_appt_type_size ); ?>" id="sbs-appt-type-wrap" data-max-guests="<?php echo esc_attr( $_sbs_max_guests ); ?>" style="--sbs-appt-type-title-size:<?php echo esc_attr( $yatoon_appt_type_title_size ); ?>px;"><?php if ( $_sbs_max_guests <= 0 ) : ?><style>#sbs-appt-type-wrap{display:none!important}</style><?php endif; ?>
                    <div class="sbs-appt-type-label"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Appointment type' ) ); ?></div>
                    <div class="sbs-appt-type-cards">
                        <button type="button" class="sbs-appt-type-card active" data-type="solo" id="sbs-appt-solo" aria-pressed="true">
                            <span class="sbs-appt-type-icon" aria-hidden="true">&#128100;</span>
                            <span class="sbs-appt-type-text">
                                <span class="sbs-appt-type-title"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Just me' ) ); ?></span>
                                <span class="sbs-appt-type-sub"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Book services for yourself' ) ); ?></span>
                            </span>
                            <span class="sbs-appt-type-check" aria-hidden="true"></span>
                        </button>
                        <button type="button" class="sbs-appt-type-card" data-type="group" id="sbs-appt-group" aria-pressed="false">
                            <span class="sbs-appt-type-icon" aria-hidden="true">&#128101;</span>
                            <span class="sbs-appt-type-text">
                                <span class="sbs-appt-type-title"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Group appointment' ) ); ?></span>
                                <span class="sbs-appt-type-sub" id="sbs-appt-group-sub">
                                    <?php
                                    // Fallback text rendered server-side; JS will overwrite with correct value from yatoonData
                                    $guest_word = $_sbs_max_guests === 1
                                        ? esc_html( YATOON_Customer_Language::customer_text( '1 guest' ) )
                                        : sprintf(
                                            /* translators: %d: Maximum number of guests. */
                                            esc_html( YATOON_Customer_Language::customer_text( 'up to %d guests' ) ),
                                            $_sbs_max_guests
                                        );
                                    /* translators: %s: Guest-count description, such as "up to 2 guests". */
                                    printf( esc_html( YATOON_Customer_Language::customer_text( 'Add %s; everyone starts together' ) ), esc_html( $guest_word ) );
                                    ?>
                                </span>
                            </span>
                            <span class="sbs-appt-type-check" aria-hidden="true"></span>
                        </button>
                    </div>
                    <div class="sbs-appt-type-hint" id="sbs-appt-group-hint" style="display:none;">
                        <?php echo esc_html( YATOON_Customer_Language::customer_text( 'Choose your own service first, then add your guests.' ) ); ?>
                    </div>
                </div>

                <?php if (get_option('yatoon_ai_service_helper_enabled', '0') === '1') : ?>
                    <?php
                    $yatoon_ai_available = class_exists('YATOON_AI') && YATOON_AI::is_text_available();
                    $yatoon_ai_status    = class_exists('YATOON_AI') ? YATOON_AI::status_message() : YATOON_Customer_Language::customer_text( 'AI requires WordPress 7.0 or newer.' );
                $yatoon_ai_display_mode = get_option('yatoon_ai_display_mode', 'collapsed');
                $yatoon_ai_frontend_title = trim((string) get_option('yatoon_ai_frontend_title', YATOON_Customer_Language::customer_text( 'Not sure what to book?' )));
                // Exact historical option values; comparison keys are intentionally not translated.
                if (in_array($yatoon_ai_frontend_title, array('AI Style Assistant', 'Need help choosing?', 'Need Help Booking? Let AI Help'), true)) { $yatoon_ai_frontend_title = YATOON_Customer_Language::customer_text( 'Not sure what to book?' ); }
                if ($yatoon_ai_frontend_title === '') { $yatoon_ai_frontend_title = YATOON_Customer_Language::customer_text( 'Not sure what to book?' ); }
                $yatoon_ai_font_size = min(24, max(11, absint(get_option('yatoon_ai_frontend_font_size', 14))));
                $yatoon_ai_text_color = sanitize_hex_color(get_option('yatoon_ai_frontend_text_color', '#111827')) ?: '#111827';
                $yatoon_ai_bg_color = sanitize_hex_color(get_option('yatoon_ai_frontend_bg_color', '#f8fafc')) ?: '#f8fafc';
                $yatoon_ai_privacy_note = trim((string) get_option('yatoon_ai_privacy_note', YATOON_Customer_Language::customer_text( 'Please do not include medical, payment, or other sensitive information.' )));
                if (in_array($yatoon_ai_privacy_note, array('Privacy note: Please avoid sensitive, medical, or payment details.', 'For your privacy, please avoid sharing sensitive or payment information.'), true)) { $yatoon_ai_privacy_note = YATOON_Customer_Language::customer_text( 'Please do not include medical, payment, or other sensitive information.' ); }
                $yatoon_ai_style_attr = sprintf('--yatoon-ai-title-size:%dpx;--yatoon-ai-title-color:%s;--yatoon-ai-toggle-bg:%s;', $yatoon_ai_font_size, $yatoon_ai_text_color, $yatoon_ai_bg_color);
                    ?>
                    <div class="yatoon-ai-helper yatoon-ai-collapsible <?php echo $yatoon_ai_display_mode === 'collapsed' ? 'is-collapsed' : 'is-expanded'; ?>" id="yatoon-ai-service-helper" style="<?php echo esc_attr($yatoon_ai_style_attr); ?>">
                        <div class="yatoon-ai-helper-header">
                            <strong><?php echo esc_html($yatoon_ai_frontend_title); ?></strong>
                        <button type="button" class="yatoon-ai-collapse" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Collapse AI Assistant' ) ); ?>"><?php echo esc_html( YATOON_Customer_Language::customer_text( '&times;' ) ); ?></button>
                            <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Describe the look you want, your occasion, length, budget, or concerns. We will match you with services from this menu.' ) ); ?></span>
                        </div>
                    <?php if ($yatoon_ai_display_mode === 'collapsed') : ?>
                    <button type="button" class="yatoon-ai-toggle" aria-expanded="false"><?php echo esc_html($yatoon_ai_frontend_title); ?></button>
                    <?php endif; ?>
                    <div class="yatoon-ai-helper-body">
                        <?php if (!$yatoon_ai_available) : ?>
                            <p class="yatoon-ai-notice"><?php echo esc_html($yatoon_ai_status); ?></p>
                        <?php endif; ?>
                        <textarea id="yatoon-ai-service-need" rows="2" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Describe the look you want' ) ); ?>" placeholder="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Example: soft pink almond nails for a wedding, medium length, with simple nail art' ) ); ?>" <?php disabled(!$yatoon_ai_available); ?>></textarea>
                        <?php if ($yatoon_ai_privacy_note !== '') : ?>
                            <p class="yatoon-ai-privacy-note"><?php echo esc_html($yatoon_ai_privacy_note); ?></p>
                    <?php endif; ?>
                    <p class="yatoon-ai-provider-consent"><label><input type="checkbox" id="yatoon-ai-provider-consent" value="1"> <?php echo esc_html( YATOON_Customer_Language::customer_text( 'I agree that this request may be sent to the AI provider configured by this site. I have not included medical, payment, or account details.' ) ); ?></label></p>
                <div class="yatoon-ai-helper-actions">
                            <button type="button" class="sbs-btn" id="yatoon-ai-service-submit" <?php disabled(!$yatoon_ai_available); ?>><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Find My Best Match' ) ); ?></button>
                            <span id="yatoon-ai-service-status" aria-live="polite"></span>
                        </div>
                        <div class="yatoon-ai-result" id="yatoon-ai-service-result" style="display:none;"></div>
                                        </div>
                </div>
                <?php endif; ?>

                <?php
                // Customer-friendly popular picks rail. Uses featured services first, then fills with the first visible services.
                $yatoon_show_popular_picks = (int) get_option('yatoon_show_popular_picks', 1) === 1;
                $yatoon_popular_mobile_count = (int) get_option('yatoon_popular_picks_mobile_count', 4);
                $yatoon_popular_desktop_count = (int) get_option('yatoon_popular_picks_desktop_count', 6);
                $yatoon_popular_mobile_count = max(1, min(12, $yatoon_popular_mobile_count));
                $yatoon_popular_desktop_count = max(1, min(12, $yatoon_popular_desktop_count));
                $yatoon_popular_limit = max($yatoon_popular_mobile_count, $yatoon_popular_desktop_count);
                $yatoon_popular_selected_raw = get_option('yatoon_popular_pick_service_ids', array());
                if (!is_array($yatoon_popular_selected_raw)) {
                    $yatoon_popular_selected_raw = explode(',', (string) $yatoon_popular_selected_raw);
                }
                $yatoon_popular_selected_ids = array_values(array_filter(array_map('absint', $yatoon_popular_selected_raw)));
                $yatoon_services_by_id = array();
                foreach ((array) $services as $pick_service) {
                    $yatoon_services_by_id[ (int) $pick_service->id ] = $pick_service;
                }
                $yatoon_popular_picks = array();
                if ($yatoon_show_popular_picks) {
                    if (!empty($yatoon_popular_selected_ids)) {
                        foreach ($yatoon_popular_selected_ids as $selected_service_id) {
                            if (isset($yatoon_services_by_id[ $selected_service_id ])) {
                                $yatoon_popular_picks[] = $yatoon_services_by_id[ $selected_service_id ];
                            }
                            if (count($yatoon_popular_picks) >= $yatoon_popular_limit) {
                                break;
                            }
                        }
                    } else {
                        foreach ((array) $services as $pick_service) {
                            if (!empty($pick_service->is_featured)) {
                                $yatoon_popular_picks[] = $pick_service;
                            }
                            if (count($yatoon_popular_picks) >= $yatoon_popular_limit) {
                                break;
                            }
                        }
                        // 4.9.1: only pad the rail with ordinary services when the
                        // menu is long enough to need a shortcut. On a small menu the
                        // rail just repeated the same cards right above the full list.
                        if (count($yatoon_popular_picks) < 3 && count((array) $services) >= 6) {
                            foreach ((array) $services as $pick_service) {
                                $already_added = false;
                                foreach ($yatoon_popular_picks as $existing_pick) {
                                    if ((int) $existing_pick->id === (int) $pick_service->id) {
                                        $already_added = true;
                                        break;
                                    }
                                }
                                if (!$already_added) {
                                    $yatoon_popular_picks[] = $pick_service;
                                }
                                if (count($yatoon_popular_picks) >= $yatoon_popular_limit) {
                                    break;
                                }
                            }
                        }
                    }
                }
                ?>
                <?php if (!empty($yatoon_popular_picks)) : ?>
                <section class="sbs-popular-picks sbs-popular-mobile-<?php echo esc_attr($yatoon_popular_mobile_count); ?> sbs-popular-desktop-<?php echo esc_attr($yatoon_popular_desktop_count); ?>" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Popular services' ) ); ?>">
                    <div class="sbs-popular-picks-head">
                        <div>
                            <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Popular picks' ) ); ?></span>
                            <strong><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Start with a customer favorite' ) ); ?></strong>
                        </div>
                    </div>
                    <div class="sbs-popular-picks-rail">
                        <?php foreach ($yatoon_popular_picks as $pick_index => $pick_service) :
                            $pick_summary = yatoon_service_option_summary($pick_service);
                            $pick_position = $pick_index + 1;
                            $pick_classes = array('sbs-popular-pick');
                            if ($pick_position > $yatoon_popular_desktop_count) {
                                $pick_classes[] = 'sbs-popular-pick-desktop-hidden';
                            }
                            if ($pick_position > $yatoon_popular_mobile_count) {
                                $pick_classes[] = 'sbs-popular-pick-mobile-hidden';
                            }
                            ?>
                            <button type="button" class="<?php echo esc_attr(implode(' ', $pick_classes)); ?>" data-scroll-service="<?php echo esc_attr($pick_service->id); ?>">
                                <span class="sbs-popular-pick-name"><?php echo esc_html($pick_service->name); ?></span>
                                <span class="sbs-popular-pick-meta"><?php echo esc_html($pick_summary['duration_label']); ?> &bull; <?php echo esc_html($pick_summary['price_label']); ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </section>
                <?php endif; ?>

                <?php if (!empty($categories)) :
                $visible_limit = 4;
                ?>
                <!-- Category sticky tabs (below appointment type) -->
                <div class="sbs-category-tabs-wrap">
                    <div class="sbs-category-tabs">
                        <?php foreach ($categories as $i => $cat) : ?>
                            <button type="button"
                                    class="sbs-cat-tab <?php echo esc_html( $i === 0 ? 'active' : '' ); ?> <?php echo esc_html( $i >= $visible_limit ? 'sbs-cat-overflow' : '' ); ?>"
                                    data-cat="<?php echo esc_attr(sanitize_title($cat)); ?>">
                                <?php echo esc_html(isset($cat_label_map[ $cat ]) ? $cat_label_map[ $cat ] : $cat); ?>
                            </button>
                        <?php endforeach; ?>
                        <?php if (count($categories) > 1) : ?>
                        <!-- More button: sits inside tab row, dropdown rendered outside -->
                        <button type="button" class="sbs-cat-tab sbs-cat-more-btn" id="sbs-cat-more-btn" aria-expanded="false" aria-controls="sbs-cat-more-dropdown">
                            <?php echo esc_html( YATOON_Customer_Language::customer_text( 'More ⌄' ) ); ?>
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ( '1' === get_option( 'yatoon_show_service_search', '1' ) ) : ?>
                <div class="sbs-service-search-wrap">
                    <svg class="sbs-service-search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="2"/>
                        <line x1="21" y1="21" x2="16.65" y2="16.65" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                    </svg>
                    <input type="text" id="sbs-service-search" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Search services' ) ); ?>" class="sbs-service-search-input"
                           placeholder="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Search services...' ) ); ?>"
                           autocomplete="off">
                    <button type="button" id="sbs-service-search-clear" class="sbs-service-search-clear" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Clear search' ) ); ?>" style="display:none;"><?php echo esc_html( YATOON_Customer_Language::customer_text( '&times;' ) ); ?></button>
                </div>
                <p id="sbs-service-search-empty" class="sbs-service-search-empty" style="display:none;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'No services match your search.' ) ); ?> <button type="button" id="sbs-service-search-reset" class="sbs-service-search-reset"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Clear search' ) ); ?></button></p>
                <?php endif; ?>
                <?php if (count($categories) > 1) : ?>
                <!-- Dropdown rendered outside overflow container to avoid clipping -->
                <div id="sbs-cat-more-dropdown" class="sbs-cat-more-dropdown">
                                        <?php foreach ($categories as $i => $cat) : if ($i < $visible_limit) { continue;} ?>
                    <button type="button"
                            class="sbs-cat-dropdown-item"
                            data-cat="<?php echo esc_attr(sanitize_title($cat)); ?>">
                        <?php echo esc_html(isset($cat_label_map[ $cat ]) ? $cat_label_map[ $cat ] : $cat); ?>
                    </button>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php endif; ?>

                <div class="sbs-services-list">
                    <?php if (!empty($services)) :
                        // -- Bulk-fetch service ratings (one query for all services) --
                        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                        global $wpdb;
                        $ybs_ratings_table_sq = $wpdb->prefix . 'yatoon_reviews';
                        $ybs_show_ratings_sq  = get_option('yatoon_show_ratings_on_cards', '1') === '1';
                        $ybs_show_next_op_sq  = get_option('yatoon_show_next_opening', '1') === '1';
                        $ybs_ratings_map_sq   = array();
                        if ($ybs_show_ratings_sq) {
                            $ybs_rating_rows_sq = yatoon_db_get_results(
                                "SELECT service_name, AVG(rating) AS avg_rating, COUNT(*) AS rating_count
                                 FROM {$ybs_ratings_table_sq}
                                 WHERE status = 'approved' AND rating > 0
                                 GROUP BY service_name"
                            );
                            if (is_array($ybs_rating_rows_sq)) {
                                foreach ($ybs_rating_rows_sq as $rr) {
                                    $ybs_ratings_map_sq[ $rr->service_name ] = array(
                                        'avg'   => round((float) $rr->avg_rating, 1),
                                        'count' => (int) $rr->rating_count,
                                    );
                                }
                            }
                        }
                        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    ?>
                        <?php
                        $current_category = '';

                        // 4.6.2: LCP. Every service-card image shipped loading="lazy",
                        // including the two or three that are inside the first viewport on
                        // step 1. A lazy image above the fold is strictly worse than an
                        // eager one: the browser must finish layout before it will even
                        // start the request, which pushes the largest contentful paint out
                        // by a full round trip. The first cards are marked eager +
                        // (4.13.2: no fetchpriority="high" - the LCP element is the service
                        // text, and high-priority thumbnails held back the stylesheets it
                        // waits for); everything past the fold stays lazy.
                        $yatoon_eager_cards = 3;
                        $yatoon_card_index  = 0;

                        // 4.6.2: srcset. The markup declared width="640" and no srcset, so
                        // every device downloaded the full-size file for a thumbnail that
                        // never renders wider than ~112 CSS px. Whether we can fix that
                        // depends on where the URL came from, and services.image_url holds
                        // both kinds:
                        //   - Square catalogue sync (class-yatoon-cron.php ~line 610) stores
                        //     the raw Square CDN URL. That file is not in this site's media
                        //     library, WordPress has no resized variants of it, and no
                        //     srcset can be generated for it. Those cards get the
                        //     eager/fetchpriority treatment only.
                        //   - The admin media picker (class-yatoon-admin.php ~line 4597)
                        //     stores a local uploads URL. Those DO have generated sizes, so
                        //     a real srcset is available.
                        // The uploads base URL is read once here rather than per card, and
                        // the prefix test below keeps attachment_url_to_postid() - which is
                        // an uncached DB query - off every Square URL. Local URLs still cost
                        // one query each on a cold object cache; that is paid once per
                        // distinct image and buys back a full-size download per card on
                        // mobile, which is the far larger number.
                        $yatoon_uploads_base = '';
                        if ( function_exists( 'wp_get_upload_dir' ) ) {
                            $yatoon_upload_dir   = wp_get_upload_dir();
                            $yatoon_uploads_base = $yatoon_upload_dir['baseurl'] ?? '';
                        }
                        $yatoon_srcset_cache = array();

                        foreach ($services as $service) :
                            $service_summary = yatoon_service_option_summary($service);
                            $svc_rating_sq = $ybs_ratings_map_sq[ $service->name ] ?? null;
                            $yatoon_service_image_url = yatoon_full_size_image_url( $service->image_url ?? '' );
                            $yatoon_service_image_style = yatoon_service_image_style( $service->id );
                            if ($service->category != $current_category) {
                                $current_category = $service->category;
                        ?>
                            <h2 id="cat-<?php echo esc_attr(sanitize_title($current_category)); ?>"
                                class="sbs-category-title">
                                <?php echo esc_html(isset($cat_label_map[ $current_category ]) ? $cat_label_map[ $current_category ] : $current_category); ?>
                            </h2>
                        <?php } ?>
                            <div class="sbs-service-item <?php echo empty($yatoon_service_image_url) ? 'yatoon-service-no-image' : 'yatoon-service-has-image'; ?>"
                                 data-service-id="<?php echo esc_attr($service->id); ?>"
                                 data-service-name="<?php echo esc_attr($service->name); ?>"
                                 data-service-price="<?php echo esc_attr($service->price); ?>"
                                 data-service-tax-rate="<?php echo esc_attr( null === $service->tax_rate ? '' : $service->tax_rate ); ?>"
                                 data-service-duration="<?php echo esc_attr($service->duration_minutes); ?>"
                                 data-service-desc="<?php echo esc_attr( wp_strip_all_tags( $service->description ?? '' ) ); ?>"
                                 data-service-image="<?php echo esc_url( $yatoon_service_image_url ); ?>"
                                 data-square-id="<?php echo esc_attr($service->square_id ?? ''); ?>"
                                 data-require-policy="<?php echo esc_html( !empty($service->require_policy) ? '1' : '0' ); ?>"
                                 data-require-consent="<?php echo esc_html( !empty($service->require_consent) ? '1' : '0' ); ?>"
                                 data-allow-staff-select="<?php echo esc_html( isset($service->allow_staff_select) ? intval($service->allow_staff_select) : 1 ); ?>"
                                 data-allow-design-upload="<?php echo esc_attr( !empty($service->allow_design_upload) ? '1' : '0' ); ?>"
                                 data-category="<?php echo esc_attr($service->category ?: 'uncategorized'); ?>">
                                <div class="sbs-service-content">
                                    <div class="sbs-service-header">
                                        <div style="flex:1; min-width:0;">
                                            <h4 class="sbs-service-name"><?php echo esc_html($service->name); ?></h4>
                                            <div class="sbs-service-details">
                                                <span class="sbs-service-duration">
                                                    <?php echo esc_html($service_summary['duration_label']); ?>
                                                </span>
                                                <?php if ($svc_rating_sq && $svc_rating_sq['count'] > 0) : ?>
                                                    <span class="ybs-inline-rating">&starf; <?php echo esc_html($svc_rating_sq['avg']); ?> <span class="ybs-pill-count">(<?php echo esc_html($svc_rating_sq['count']); ?>)</span></span>
                                                <?php endif; ?>
                                            </div>
                                            <?php if ($service->description) : ?>
                                                <?php
                                                $clean_desc = wp_strip_all_tags($service->description);
                                                $char_limit = 58;
                                                $need_more  = mb_strlen($clean_desc) > $char_limit;
                                                $short_desc = $need_more ? mb_substr($clean_desc, 0, $char_limit) . '...' : $clean_desc;
                                                ?>
                                                <div class="sbs-service-desc-wrap">
                                                    <span class="sbs-desc-short"><?php echo esc_html($short_desc); ?></span>
                                                    <?php if ($need_more) : ?>
                                                        <span class="sbs-desc-full" id="sbs-desc-<?php echo esc_attr( $service->id ); ?>" hidden><?php echo esc_html($clean_desc); ?></span>
                                                        <a href="#"
                                                                class="sbs-read-more"
                                                                aria-expanded="false"
                                                                aria-controls="sbs-desc-<?php echo esc_attr( $service->id ); ?>"
                                                                data-read-more="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Read more' ) ); ?>"
                                                                data-show-less="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Show less' ) ); ?>"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Read more' ) ); ?></a>
                                                    <?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                            <div class="sbs-service-price-row">
                                                <span class="sbs-service-price"><?php echo esc_html($service_summary['price_label']); ?></span>
                                            </div>
                                            <?php if ($ybs_show_next_op_sq): ?>
                                            <div class="ybs-next-opening" data-svc-id="<?php echo esc_attr($service->id); ?>" aria-live="polite">
                                                <span class="ybs-next-opening-dot"></span>
                                                <span class="ybs-next-opening-text"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Checking availability...' ) ); ?></span>
                                            </div>
                                            <?php endif; ?>
                                            <div class="sbs-service-badges">
                                                <?php if (!empty($service->require_policy)) : ?>
                                                    <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Policy applies' ) ); ?></span>
                                                <?php endif; ?>
                                                <?php if (!empty($service->require_consent)) : ?>
                                                    <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Consent required' ) ); ?></span>
                                                <?php endif; ?>
                                                <?php if ($yatoon_deposit_on) : ?>
                                                    <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Deposit ready' ) ); ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <!-- Right side: image + Add button -->
                                        <div class="sbs-service-right-col">
                                            <div class="sbs-service-img-wrap<?php echo !empty($yatoon_service_image_url) ? ' has-image' : ''; ?>"<?php if ( ! empty( $yatoon_service_image_url ) ) : ?> style="<?php echo esc_attr( '--yatoon-service-image: url(\'' . esc_url( $yatoon_service_image_url ) . '\');' . $yatoon_service_image_style ); ?>"<?php endif; ?>>
                                                <?php if (!empty($yatoon_service_image_url)) : ?>
                                                    <?php
                                                    $yatoon_card_index++;
                                                    $yatoon_img_eager = ( $yatoon_card_index <= $yatoon_eager_cards );

                                                    // Only local uploads can have a srcset - see the note above the loop.
                                                    // The card URL is the 'large' copy, which
                                                    // attachment_url_to_postid() cannot match, so the
                                                    // srcset was always empty and phones loaded the
                                                    // 1024px file for a ~100px thumbnail. Look the
                                                    // attachment up from the stored URL instead and
                                                    // start from the 'medium' copy.
                                                    $yatoon_img_srcset = '';
                                                    $yatoon_img_src    = $yatoon_service_image_url;
                                                    $yatoon_img_source = (string) ( $service->image_url ?? '' );
                                                    if ( $yatoon_uploads_base && 0 === strpos( $yatoon_img_source, $yatoon_uploads_base ) ) {
                                                        if ( ! array_key_exists( $yatoon_img_source, $yatoon_srcset_cache ) ) {
                                                            $yatoon_att_id = yatoon_image_attachment_id( $yatoon_img_source );
                                                            $yatoon_att_srcset = $yatoon_att_id ? (string) wp_get_attachment_image_srcset( $yatoon_att_id, 'large' ) : '';
                                                            $yatoon_att_medium = $yatoon_att_srcset ? wp_get_attachment_image_url( $yatoon_att_id, 'medium' ) : '';
                                                            $yatoon_srcset_cache[ $yatoon_img_source ] = array( $yatoon_att_srcset, $yatoon_att_medium ? $yatoon_att_medium : '' );
                                                        }
                                                        list( $yatoon_img_srcset, $yatoon_att_medium ) = $yatoon_srcset_cache[ $yatoon_img_source ];
                                                        if ( $yatoon_img_srcset && $yatoon_att_medium ) {
                                                            $yatoon_img_src = $yatoon_att_medium;
                                                        }
                                                    }
                                                    // Widest card frame is 104px on phones and 132px
                                                    // above 640px, enlarged by the focal-point zoom.
                                                    $yatoon_img_zoom  = function_exists( 'yatoon_service_image_crop' ) ? (float) ( yatoon_service_image_crop( $service->id )['zoom'] ?? 1 ) : 1;
                                                    $yatoon_img_zoom  = max( 1, min( 2, $yatoon_img_zoom ) );
                                                    $yatoon_img_sizes = sprintf( '(max-width: 640px) %dpx, %dpx', (int) ceil( 104 * $yatoon_img_zoom ), (int) ceil( 132 * $yatoon_img_zoom ) );
                                                    // Keep the rendered slot small while giving srcset enough
                                                    // room for high-DPI screens. The image remains a thumbnail,
                                                    // but should not become soft because the browser selected a
                                                    // rendition close to the CSS width.
                                                    ?>
                                                    <img src="<?php echo esc_url($yatoon_img_src); ?>"
                                                         alt="<?php echo esc_attr($service->name); ?>"
                                                         decoding="async"
                                                         <?php if ( $yatoon_img_srcset ) : ?>srcset="<?php echo esc_attr( $yatoon_img_srcset ); ?>" sizes="<?php echo esc_attr( $yatoon_img_sizes ); ?>"
                                                         <?php endif; ?>loading="<?php echo $yatoon_img_eager ? 'eager' : 'lazy'; ?>">
                                                <?php else : ?>
                                                    <div class="sbs-service-image-fallback" aria-hidden="true">
                                                        <span><?php echo esc_html( mb_substr( trim( (string) $service->name ), 0, 1 ) ); ?></span>
                                                    </div>
                                                <?php endif; ?>
                                                <?php if (!empty($service->is_featured)) : ?>
                                                    <span class="sbs-service-popular-label"><?php echo esc_html($_sbs_popular_label); ?></span>
                                                <?php endif; ?>
                                            </div>
                                            <button type="button" class="sbs-book-btn"><?php echo esc_html( $_sbs_lbl_add ); ?></button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else : ?>
                        <p class="sbs-no-services"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'No services available at this time.' ) ); ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Step 2: Select Options -->
            <div class="sbs-form-step sbs-step-2" role="group" aria-labelledby="sbs-step-2-label" aria-hidden="true"><span id="sbs-step-2-label" class="screen-reader-text"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Choose options' ) ); ?></span>
                <h2 class="sbs-step-section-title"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Choose an option' ) ); ?></h2>
                <div class="sbs-options-container">
                    <div class="sbs-loading"><span class="spinner"></span> <?php echo esc_html( YATOON_Customer_Language::customer_text( 'Loading options...' ) ); ?></div>
                </div>
                <?php if (get_option('yatoon_allow_design_upload', '1') === '1') : ?>
                <div class="yatoon-design-upload-group yatoon-design-upload-card">
                    <div class="yatoon-design-upload-copy">
                        <strong><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Upload a reference photo' ) ); ?></strong>
                        <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Optional - choose a photo that shows the color, shape, or nail art you want. JPG, PNG, GIF, or WebP, up to 10 MB.' ) ); ?></span>
                    </div>
                    <label class="yatoon-design-file-button" for="sbs-design-reference"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Choose reference photo' ) ); ?></label>
                    <input type="file" id="sbs-design-reference" name="design_reference" accept="image/jpeg,image/png,image/gif,image/webp">
                    <div id="sbs-design-preview" class="yatoon-design-preview" style="display:none;"></div>
                </div>
                <?php endif; ?>
                <div class="sbs-navigation-buttons">
                    <button type="button" class="sbs-btn sbs-btn-back"><?php echo esc_html( $_sbs_lbl_back ); ?></button>
                    <button type="button" class="sbs-btn sbs-btn-next"><?php echo esc_html( $_sbs_lbl_cont ); ?></button>
                </div>
            </div>

            <!-- Step 3: Select Staff -->
            <div class="sbs-form-step sbs-step-3" role="group" aria-labelledby="sbs-step-3-label" aria-hidden="true"><span id="sbs-step-3-label" class="screen-reader-text"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Choose staff' ) ); ?></span>
                <h2><?php echo esc_html( $staff_title_heading ); ?></h2>
                <div class="sbs-staff-grid">
                    <div class="sbs-loading"><span class="spinner"></span> <?php echo esc_html( YATOON_Customer_Language::customer_text( 'Loading staff...' ) ); ?></div>
                </div>
                <div class="sbs-navigation-buttons">
                    <button type="button" class="sbs-btn sbs-btn-back"><?php echo esc_html( $_sbs_lbl_back ); ?></button>
                    <button type="button" class="sbs-btn sbs-btn-next sbs-staff-continue"><?php echo esc_html( $_sbs_lbl_cont ); ?></button>
                </div>
            </div>

            <!-- Step 4: Date & Time -->
            <div class="sbs-form-step sbs-step-4" role="group" aria-labelledby="sbs-step-4-label" aria-hidden="true"><span id="sbs-step-4-label" class="screen-reader-text"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Choose date and time' ) ); ?></span>
                <h2><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Select Date &amp; Time' ) ); ?></h2>
                <?php if ($_sbs_show_availability_source_note) : ?>
                <p class="sbs-step-helper">
                    <?php
                    $active_platform = get_option('yatoon_active_platform', 'local');
                    if ($active_platform === 'square'):
                        echo esc_html__( 'Times shown are in real-time from your Square calendar', 'yatoon-booking-system' );
                    elseif ($active_platform === 'vagaro'):
                        echo esc_html__( 'Times shown are in real-time from your Vagaro calendar', 'yatoon-booking-system' );
                    else:
                        echo esc_html__( 'Available times are based on our business hours', 'yatoon-booking-system' );
                    endif;
                    ?>
                </p>
                <?php endif; ?>
                <div class="sbs-datetime-container">
                    <div class="sbs-date-shortcuts" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Quick date choices' ) ); ?>">
                        <button type="button" class="sbs-date-shortcut" data-offset="0"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Today' ) ); ?></button>
                        <button type="button" class="sbs-date-shortcut" data-offset="1"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Tomorrow' ) ); ?></button>
                        <button type="button" class="sbs-date-shortcut" data-offset="3"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'This week' ) ); ?></button>
                    </div>
                    <div class="sbs-calendar-container">
                        <div class="sbs-calendar-header">
                            <button type="button" class="sbs-view-toggle active" data-view="week" aria-pressed="true"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Week' ) ); ?></button>
                            <button type="button" class="sbs-view-toggle" data-view="month" aria-pressed="false"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Month' ) ); ?></button>
                        </div>
                        <div class="sbs-week-view active">
                            <div class="sbs-week-navigation">
                                <button type="button" class="sbs-week-prev" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Previous week' ) ); ?>">&lt;</button>
                                <span class="sbs-week-range"></span>
                                <button type="button" class="sbs-week-next" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Next week' ) ); ?>">&gt;</button>
                            </div>
                            <div class="sbs-week-days"></div>
                        </div>
                        <div class="sbs-month-view">
                            <!-- Month calendar rendered by JS -->
                        </div>
                    </div>
                    <div id="sbs-next-openings" class="sbs-next-openings" style="display:none;"></div>
                    <div class="sbs-time-slots">
                        <p class="sbs-times-hint"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Select a date above to see available times' ) ); ?></p>
                    </div>
                    <div id="sbs-times-status" class="screen-reader-text" role="status" aria-live="polite" aria-atomic="true"></div>
                </div>
                <div class="sbs-navigation-buttons sbs-navigation-buttons-wrap">
                    <button type="button" class="sbs-btn sbs-btn-back"><?php echo esc_html( $_sbs_lbl_back ); ?></button>
                    <button type="button" class="sbs-btn sbs-btn-manage-services-calendar sbs-review-services-btn"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Edit Services' ) ); ?></button>
                </div>
            </div>

            <!-- Step 5: Customer Details -->
            <div class="sbs-form-step sbs-step-5" role="group" aria-labelledby="sbs-step-5-label" aria-hidden="true"><span id="sbs-step-5-label" class="screen-reader-text"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Review and confirm' ) ); ?></span>
                <h2><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Review your booking' ) ); ?></h2>
                <div class="sbs-checkout-trust-strip" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Booking confidence' ) ); ?>">
                    <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Review details before confirming' ) ); ?></span>
                </div>
                
                <!-- Cart list -->
                <div class="sbs-appointments-review">
                    <div class="sbs-step-header-row">
                        <h3><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Appointment details' ) ); ?></h3>
                        <?php if ($_sbs_multi_appt) : ?>
                        <button type="button" class="sbs-btn sbs-btn-add-more sbs-add-more-service sbs-compact-action" id="sbs-add-another-appt-btn"><?php echo esc_html( $_sbs_lbl_more ); ?></button>
                        <?php endif; ?>
                    </div>
                    <div id="sbs-booking-cart-list"></div>
                </div>
                
                <!-- Customer info form -->
                <h3 class="sbs-step-section-title"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Review and confirm' ) ); ?></h3>
                <form id="sbs-customer-form" class="sbs-customer-form">
                    <div class="sbs-form-group">
                        <?php $yatoon_identity_customer = class_exists( 'YATOON_Customer_Portal' ) && YATOON_Customer_Portal::get_instance() ? (array) YATOON_Customer_Portal::get_instance()->current_customer() : array(); ?>
                        <?php if ( empty( $yatoon_identity_customer ) && class_exists( 'YATOON_Apple_Identity' ) ) { echo YATOON_Apple_Identity::customer_menu_html( $portal_return_url, $portal_url, true ); } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by helper. ?>
                        <?php if ( class_exists( 'YATOON_Growth_Modules' ) && ( YATOON_Growth_Modules::is_enabled( 'packages' ) || YATOON_Growth_Modules::is_enabled( 'memberships' ) ) ) : ?>
                        <p class="sbs-field-help"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Sign in or verify your contact details to use package visits or membership discounts.' ) ); ?></p>
                        <?php endif; ?>
                        <label for="sbs-customer-name"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Your Name *' ) ); ?></label>
                        <input type="text" id="sbs-customer-name" name="customer_name" value="<?php echo esc_attr( $yatoon_identity_customer['name'] ?? '' ); ?>" required>
                    </div>
                    <div class="sbs-form-group">
                        <label for="sbs-customer-email"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Email *' ) ); ?></label>
                        <input type="email" id="sbs-customer-email" name="customer_email" value="<?php echo esc_attr( $yatoon_identity_customer['email'] ?? '' ); ?>" required>
                    </div>
                    <div class="sbs-form-group">
                        <?php
                        $ybs_phone_mode_sq     = get_option('yatoon_phone_mode','us_only');
                        $ybs_phone_country_sq  = get_option('yatoon_phone_preset_country','us');
                        ?>
                        <?php require __DIR__ . '/phone-field.php'; ?>
                        <?php
                        // 4.9.0: the live form had no code box at all, so turning verification on made every booking fail.
                        // The box exists only when a code is required (Local mode); a signed-in customer's already-proved
                        // phone/email is passed so the browser can skip the code. The server re-checks this itself.
                        $ybs_otp_channel = class_exists( 'YATOON_Phone' ) ? YATOON_Phone::booking_otp_channel() : '';
                        if ( '' !== $ybs_otp_channel ) :
                            $ybs_portal_sq   = class_exists( 'YATOON_Customer_Portal' ) ? YATOON_Customer_Portal::get_instance() : null;
                            $ybs_proved_sq   = $ybs_portal_sq ? (array) $ybs_portal_sq->current_verified_identity() : array();
                        ?>
                        <div id="sbs-otp-section" style="display:none;margin-top:10px;"
                             data-verified-phone="<?php echo esc_attr( $ybs_proved_sq['phone'] ?? '' ); ?>"
                             data-verified-email="<?php echo esc_attr( $ybs_proved_sq['email'] ?? '' ); ?>">
                            <div id="sbs-otp-prompt" style="font-size:13px;color:var(--sbs-ink-2);margin-bottom:6px;"></div>
                            <div style="display:flex;gap:8px;align-items:center;">
                                <input type="text" id="sbs-otp-input" maxlength="6" inputmode="numeric" autocomplete="one-time-code" placeholder="<?php echo esc_attr( YATOON_Customer_Language::customer_text( '6-digit code' ) ); ?>"
                                       style="width:130px;padding:8px 10px;border:1px solid var(--sbs-line-strong);border-radius:6px;font-size:14px;letter-spacing:2px;">
                                <button type="button" id="sbs-otp-verify-btn" class="sbs-btn" style="padding:8px 16px;font-size:13px;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Verify' ) ); ?></button>
                                <button type="button" id="sbs-otp-resend-btn" class="sbs-btn" style="padding:8px 14px;font-size:13px;display:none;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Resend' ) ); ?></button>
                            </div>
                            <div id="sbs-otp-msg" style="font-size:12px;margin-top:5px;"></div>
                            <?php if ( YATOON_Phone::device_remember_enabled() ) : ?>
                            <label style="display:flex;gap:8px;align-items:flex-start;font-size:12px;margin-top:8px;color:var(--sbs-ink-2);">
                                <input type="checkbox" id="sbs-otp-remember" <?php checked( YATOON_Phone::device_remember_default_checked() ); ?> <?php echo 'auto' === get_option( 'yatoon_otp_device_default', 'auto' ) ? 'data-region-auto="1"' : ''; ?> style="margin-top:2px;">
                                <span><?php
                                /* translators: %d: number of days. */
                                echo esc_html( sprintf( _n( 'Remember this browser for %d day so I am not asked for a code again (uses a cookie).', 'Remember this browser for %d days so I am not asked for a code again (uses a cookie).', YATOON_Phone::device_days(), 'yatoon-booking-system' ), YATOON_Phone::device_days() ) );
                                ?></span>
                            </label>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <details class="sbs-form-group sbs-optional-field"><summary><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Add comments or requests (optional)' ) ); ?></summary>
                        <label for="sbs-customer-notes"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Comments or Requests' ) ); ?></label>
                        <textarea id="sbs-customer-notes" name="notes" rows="3" placeholder="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Any special requests, notes, or preferences?' ) ); ?>"></textarea>
                    </details>
                    <?php if ( class_exists( 'YATOON_Marketing_Prefs' ) ) { YATOON_Marketing_Prefs::render_optin_fields(); } ?>

                    <?php
                    // -- Custom form fields ----------------------------------
                    global $wpdb;
                    $custom_fields = yatoon_db_get_results(
                        "SELECT * FROM {$wpdb->prefix}yatoon_form_fields WHERE is_active = 1 ORDER BY sort_order ASC, id ASC"
                    );
                    foreach ((array) $custom_fields as $cf):
                        $fid = 'sbs-cf-' . esc_attr($cf->field_key);
                        $opts = array_filter(array_map('trim', explode("\n", $cf->options ?? '')));
                    ?>
                    <div class="sbs-form-group">
                        <label for="<?php echo esc_attr($fid); ?>"><?php echo esc_html($cf->label); ?><?php echo $cf->required ? ' *' : ''; ?></label>
                        <?php if ($cf->type === 'textarea'): ?>
                            <textarea id="<?php echo esc_attr($fid); ?>" name="cf[<?php echo esc_attr($cf->field_key); ?>]" rows="3" placeholder="<?php echo esc_attr($cf->placeholder); ?>"<?php echo $cf->required ? ' required' : ''; ?>></textarea>
                        <?php elseif ($cf->type === 'select'): ?>
                            <select id="<?php echo esc_attr($fid); ?>" name="cf[<?php echo esc_attr($cf->field_key); ?>]"<?php echo $cf->required ? ' required' : ''; ?>>
                                <option value=""><?php echo esc_html( YATOON_Customer_Language::customer_text( '- Select -' ) ); ?></option>
                                <?php foreach ($opts as $opt): ?>
                                <option value="<?php echo esc_attr($opt); ?>"><?php echo esc_html($opt); ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($cf->type === 'checkbox'): ?>
                            <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                                <input type="checkbox" id="<?php echo esc_attr($fid); ?>" name="cf[<?php echo esc_attr($cf->field_key); ?>]" value="Yes"<?php echo $cf->required ? ' required' : ''; ?>>
                                <?php echo esc_html($cf->placeholder ?: $cf->label); ?>
                            </label>
                        <?php elseif ($cf->type === 'radio'): ?>
                            <div style="display:flex;flex-direction:column;gap:6px;margin-top:4px;">
                            <?php foreach ($opts as $opt): ?>
                                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                                    <input type="radio" name="cf[<?php echo esc_attr($cf->field_key); ?>]" value="<?php echo esc_attr($opt); ?>"<?php echo $cf->required ? ' required' : ''; ?>>
                                    <?php echo esc_html($opt); ?>
                                </label>
                            <?php endforeach; ?>
                            </div>
                        <?php else: // text or url ?>
                            <input type="<?php echo $cf->type === 'url' ? 'url' : 'text'; ?>" id="<?php echo esc_attr($fid); ?>" name="cf[<?php echo esc_attr($cf->field_key); ?>]" placeholder="<?php echo esc_attr($cf->placeholder); ?>"<?php echo $cf->required ? ' required' : ''; ?>>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>

                    <?php
                    // -- Tip / Gratuity --------------------------------------
                    if (get_option('yatoon_tip_enabled', '1') === '1'):
                        $tip_presets = array_filter(array_map('trim', explode(',', get_option('yatoon_tip_presets', '15,18,20'))));
                        $tip_label   = get_option('yatoon_tip_label', sprintf( YATOON_Customer_Language::customer_text( 'Add a tip for your %s' ), $staff_title_config['singular'] ));
                        if ( 'Add a tip for your technician' === $tip_label ) { $tip_label = sprintf( YATOON_Customer_Language::customer_text( 'Add a tip for your %s' ), $staff_title_config['singular'] ); }
                    ?>
                    <div class="sbs-form-group sbs-tip-group" id="sbs-tip-group">
                        <label><?php echo esc_html($tip_label); ?></label>
                        <div class="sbs-tip-presets">
                            <?php foreach ($tip_presets as $pct): ?>
                            <button type="button" class="sbs-tip-btn" data-pct="<?php echo esc_attr($pct); ?>"><?php echo esc_html($pct); ?>%</button>
                            <?php endforeach; ?>
                            <button type="button" class="sbs-tip-btn" data-pct="custom"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Custom' ) ); ?></button>
                            <button type="button" class="sbs-tip-btn" data-pct="0"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'No tip' ) ); ?></button>
                        </div>
                        <div id="sbs-tip-custom-wrap" style="display:none;margin-top:8px;">
                            <div style="display:flex;align-items:center;gap:6px;">
                                <span style="font-size:15px;font-weight:600;"><?php echo esc_html( YATOON_Tax::currency_symbol( get_option( 'yatoon_currency', 'USD' ) ) ); ?></span>
                                <input type="number" id="sbs-tip-custom-amount" min="0" step="0.50" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Custom tip amount' ) ); ?>" placeholder="0.00" style="width:100px;padding:7px 10px;border:1px solid var(--sbs-line-strong);border-radius:6px;font-size:14px;">
                            </div>
                        </div>
                        <input type="hidden" id="sbs-tip-amount" name="tip_amount" value="0">
                        <div id="sbs-tip-display" style="display:none;margin-top:6px;font-size:13px;color:var(--sbs-muted);"></div>
                    </div>
                    <?php endif; ?>


                    <div id="sbs-guest-contact-fields" class="sbs-guest-contact-fields" style="display:none;"></div>
                    <?php
                    // 4.6.2: the policy and consent boxes below used to carry their palette
                    // inline: #fde68a / #fffbeb / #92400e / #78350f on the policy box and
                    // #e5e7eb / #f9fafb / #374151 on the consent box. Inline styles sit above
                    // every stylesheet in the cascade, so nothing a merchant configured could
                    // reach them - set the brand accent to blue and the cancellation notice
                    // was still yellow. They now read --sbs-warn-* / --sbs-* tokens declared
                    // in assets/css/frontend.css.
                    // The warning palette deliberately has its OWN tokens rather than being
                    // derived from --primary-color: a warning that repaints itself in the
                    // merchant's brand colour stops reading as a warning. Values are unchanged,
                    // so this moves ownership without moving a pixel.
                    ?>
                    <?php if ($_sbs_render_policy) : ?>
                    <div class="sbs-form-group sbs-policy-box" data-global-policy="<?php echo esc_html( $_sbs_policy_enabled ? '1' : '0' ); ?>" data-global-policy-ack="<?php echo esc_html( $_sbs_policy_require_ack ? '1' : '0' ); ?>" style="border:1px solid var(--sbs-warn-line);border-radius:8px;padding:14px;background:var(--sbs-warn-bg);display:none;">
                        <h3 style="font-size:16px;margin:0 0 8px;color:var(--sbs-warn-ink);"><?php echo esc_html($_sbs_policy_title); ?></h3>
                        <div style="font-size:13px;line-height:1.6;color:var(--sbs-warn-ink-2);background:var(--sbs-surface);border:1px solid var(--sbs-warn-line);border-radius:6px;padding:12px;">
                            <?php echo wp_kses_post( nl2br( esc_html( $_sbs_policy_text ) ) ); ?>
                        </div>
                        <label style="display:flex;gap:8px;align-items:flex-start;margin-top:12px;font-size:13px;color:var(--sbs-ink);">
                            <input type="checkbox" id="sbs-policy-acknowledged" name="policy_acknowledged" value="1" style="margin-top:3px;">
                            <span><?php echo esc_html($_sbs_policy_ack_label); ?></span>
                        </label>
                    </div>
                    <?php endif; ?>
                    <?php if ($_sbs_render_consent) : ?>
                    <div class="sbs-form-group sbs-consent-box" data-global-consent="<?php echo esc_html( $_sbs_consent_enabled ? '1' : '0' ); ?>" style="border:1px solid var(--sbs-line);border-radius:8px;padding:14px;background:var(--sbs-surface-alt);display:none;">
                        <h3 style="font-size:16px;margin:0 0 8px;"><?php echo esc_html($_sbs_consent_title); ?></h3>
                        <div style="font-size:13px;line-height:1.6;color:var(--sbs-ink-2);background:var(--sbs-surface);border:1px solid var(--sbs-line);border-radius:6px;padding:12px;max-height:180px;overflow:auto;">
                            <?php echo wp_kses_post( nl2br( esc_html( $_sbs_consent_text ) ) ); ?>
                        </div>
                        <label style="display:flex;gap:8px;align-items:flex-start;margin-top:12px;font-size:13px;color:var(--sbs-ink);">
                            <input type="checkbox" id="sbs-consent-accepted" name="consent_accepted" value="1" style="margin-top:3px;">
                            <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'I have read and agree to the consent terms above.' ) ); ?></span>
                        </label>
                        <div style="margin-top:12px;">
                            <label for="sbs-consent-signature"><?php echo esc_html($_sbs_consent_signature_label); ?> *</label>
                            <input type="text" id="sbs-consent-signature" name="consent_signature" autocomplete="name">
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php
                    // -- 4.6.1 Card on file ---------------------------------
                    // Shown only when the salon has switched it on and Stripe
                    // is configured. The card is collected by Stripe Elements
                    // in an iframe, so no card data touches this page or this
                    // server -- what comes back is a token we can charge later.
                    $yatoon_cof_on = class_exists( 'YATOON_Card_On_File' ) && YATOON_Card_On_File::is_enabled();
                    if ( $yatoon_cof_on ) :
                        $yatoon_cof_required = 'required' === YATOON_Card_On_File::capture_mode();
                        // 4.11.0: a card is only saved by a signed-in customer (or one who
                        // has just verified a code), so guests see a sign-in prompt first.
                        $yatoon_cof_signed_in = ! empty( $yatoon_identity_customer );
                        ?>
                        <div class="sbs-form-group yatoon-cof-box" id="yatoon-cof-box"
                             data-required="<?php echo esc_attr( $yatoon_cof_required ? '1' : '0' ); ?>">
                            <h3 class="yatoon-cof-title"><?php echo $yatoon_cof_required
                                ? esc_html( YATOON_Customer_Language::customer_text( 'Card to hold your appointment' ) )
                                : esc_html( YATOON_Customer_Language::customer_text( 'Save a card (optional)' ) ); ?></h3>
                            <p class="yatoon-cof-policy"><?php echo esc_html( YATOON_Card_On_File::policy_text() ); ?></p>
                            <div id="yatoon-cof-gate" class="yatoon-cof-gate"<?php echo $yatoon_cof_signed_in ? ' style="display:none"' : ''; ?>>
                                <p class="yatoon-cof-policy"><?php echo $yatoon_cof_required
                                    ? esc_html( YATOON_Customer_Language::customer_text( 'A card is needed to book. Sign in or create an account to add one.' ) )
                                    : esc_html( YATOON_Customer_Language::customer_text( 'To save a card, sign in or create an account first. You can also skip this and book as a guest.' ) ); ?></p>
                                <p class="yatoon-cof-gate-links">
                                    <a href="#" class="yatoon-cof-auth" data-cof-auth="signin"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Sign in' ) ); ?></a>
                                    &nbsp;&middot;&nbsp;
                                    <a href="#" class="yatoon-cof-auth" data-cof-auth="register"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Create account' ) ); ?></a>
                                </p>
                            </div>
                            <div id="yatoon-cof-fields"<?php echo $yatoon_cof_signed_in ? '' : ' style="display:none"'; ?>>
                            <div id="yatoon-cof-existing" class="yatoon-cof-existing" style="display:none"></div>
                            <div id="yatoon-cof-element" class="yatoon-cof-element"></div>
                            <label class="yatoon-cof-consent">
                                <input type="checkbox" id="yatoon-cof-consent" name="cof_consent" value="1">
                                <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'I agree to the cancellation policy above and authorise this card to be charged under it.' ) ); ?></span>
                            </label>
                            <button type="button" class="sbs-btn yatoon-cof-save" id="yatoon-cof-save"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Save card' ) ); ?></button>
                            </div>
                            <p class="yatoon-cof-status" id="yatoon-cof-status" role="status" aria-live="polite"></p>
                            <input type="hidden" name="cof_saved" id="yatoon-cof-saved" value="0">
                            <input type="hidden" name="cof_receipt" id="yatoon-cof-receipt" value="">
                        </div>
                    <?php endif; ?>
                    <div class="sbs-navigation-buttons">
                        <button type="button" class="sbs-btn sbs-btn-back"><?php echo esc_html( $_sbs_lbl_back ); ?></button>
                        <button type="submit" class="sbs-btn sbs-btn-submit"><?php echo esc_html( $_sbs_lbl_confirm ); ?></button>
                    </div>
                </form>
            </div>

            <!-- Success -->
            <div class="sbs-form-step sbs-step-success" style="display:none;">
                <div class="sbs-success-message">
                    <?php $_sbs_logo = get_option('yatoon_business_logo'); ?>
                    <?php if ($_sbs_logo) : ?>
                    <div style="margin:0 auto 16px;width:72px;height:72px;">
                        <img src="<?php echo esc_url($_sbs_logo); ?>"
                             alt="<?php echo esc_attr(get_option('yatoon_business_name', get_bloginfo('name'))); ?>"
                             width="72" height="72" decoding="async" loading="lazy"
                             style="width:72px;height:72px;object-fit:contain;border-radius:16px;display:block;">
                    </div>
                    <?php else : ?>
                    <div class="sbs-success-icon">&#10003;</div>
                    <?php endif; ?>
                    <h3><span id="sbs-success-count">1</span> <span id="sbs-success-booking-word"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Booking' ) ); ?></span> <?php echo esc_html( YATOON_Customer_Language::customer_text( 'Confirmed!' ) ); ?></h3>
                    <p><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Your booking is confirmed. Save these details or use the links below to manage your visit.' ) ); ?></p>
                    <div id="sbs-success-booking-summary" class="sbs-success-booking-summary" style="display:none;"></div>
                    <?php if ($_sbs_show_success_next) : ?>
                    <div class="sbs-success-next-card">
                        <strong><?php echo esc_html($_sbs_success_next_title); ?></strong>
                        <span><?php echo esc_html($yatoon_deposit_on ? $_sbs_success_deposit_text : $_sbs_success_pay_later_text); ?></span>
                        <span><?php echo esc_html($_sbs_success_followup_text); ?></span>
                    </div>
                    <?php endif; ?>
                    <p style="margin-top: 16px; color: var(--sbs-muted); font-size: 14px;">
                        <?php
                        $biz_name    = get_option('yatoon_business_name', '');
                        $biz_address = get_option('yatoon_business_address', '');
                        $biz_phone   = get_option('yatoon_business_phone', get_option('yatoon_contact_phone', ''));
                        $biz_website = get_option('yatoon_business_website', '');
                        if ($biz_name): ?>
                            <strong><?php echo esc_html($biz_name); ?></strong><br>
                        <?php endif;
                        if ($biz_address): ?>
                            <?php echo esc_html($biz_address); ?><br>
                        <?php endif;
                        if ($biz_phone): ?>
                            <?php echo esc_html($biz_phone); ?><br>
                        <?php endif;
                        if ($biz_website): ?>
                            <?php
                            // 4.6.2: was style="color:#ec4899" - the plugin's default pink, hard-coded
                            // into the success screen, so this link stayed pink no matter what accent
                            // the merchant picked. --primary-color is the same variable the location
                            // accent block at the top of this file writes into.
                            ?>
                            <a href="<?php echo esc_url($biz_website); ?>" target="_blank" style="color: var(--primary-color);"><?php echo esc_html(preg_replace('#^https?://#', '', $biz_website)); ?></a>
                        <?php endif; ?>
                    </p>
                    <?php include __DIR__ . '/booking-location.php'; ?>
                    <div id="sbs-success-actions" class="sbs-success-actions" style="display:none;"></div>
                    <div class="sbs-success-cal-row" id="sbs-success-cal-row" style="display:none;">
                        <p class="sbs-success-cal-label"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Add to your calendar' ) ); ?></p>
                        <div class="sbs-success-cal-btns">
                            <a id="sbs-cal-google" href="#" target="_blank" rel="noopener" class="sbs-cal-btn sbs-cal-google">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none"><rect x="3" y="4" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M3 9h18" stroke="currentColor" stroke-width="1.8"/><path d="M8 2v4M16 2v4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                                <?php echo esc_html( YATOON_Customer_Language::customer_text( 'Google Calendar' ) ); ?>
                            </a>
                            <a id="sbs-cal-ics" href="#" class="sbs-cal-btn sbs-cal-apple">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none"><rect x="3" y="4" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.8"/><path d="M3 9h18" stroke="currentColor" stroke-width="1.8"/><path d="M8 2v4M16 2v4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                                <?php echo esc_html( YATOON_Customer_Language::customer_text( 'Apple / Outlook (.ics)' ) ); ?>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Right sidebar summary -->
        <div class="sbs-booking-sidebar">
            <div id="sbs-step-accordion" class="sbs-step-accordion" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Booking steps' ) ); ?>"></div>

            <div class="sbs-sidebar-header">
                <h3 class="sbs-sidebar-title"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Appointment summary' ) ); ?></h3>
                <button type="button" id="sbs-sidebar-edit-cart" class="sbs-sidebar-edit-cart-btn" style="display:none;">
                    <?php echo esc_html( YATOON_Customer_Language::customer_text( 'Edit Cart' ) ); ?>
                </button>
            </div>

            <!-- Empty guide shown before any service is added -->
            <div id="sbs-sidebar-empty-guide" class="sbs-sidebar-empty-guide" style="display:none;">
                <svg width="40" height="40" viewBox="0 0 40 40" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <rect x="4" y="6" width="32" height="28" rx="4" fill="#f3f4f6" stroke="#e5e7eb" stroke-width="1.5"/>
                    <rect x="10" y="13" width="14" height="2.5" rx="1.25" fill="#d1d5db"/>
                    <rect x="10" y="18" width="10" height="2.5" rx="1.25" fill="#e5e7eb"/>
                    <circle cx="30" cy="28" r="6" fill="color-mix(in srgb, var(--primary-color, #ec4899) 15%, #fff)" stroke="var(--primary-color, #ec4899)" stroke-width="1.5"/>
                    <path d="M27.5 28h5M30 25.5v5" stroke="var(--primary-color, #ec4899)" stroke-width="1.5" stroke-linecap="round"/>
                </svg>
                <p class="sbs-sidebar-empty-title"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'No services yet' ) ); ?></p>
                <p class="sbs-sidebar-empty-sub"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Select a service from the list to see your booking summary here.' ) ); ?></p>
            </div>

            <div class="sbs-booking-summary" id="sbs-booking-summary-panel" style="display:block;">
                <!-- Service row -->
                <div class="sbs-summary-item sbs-empty-booking-state" id="sbs-summary-row-service">
                    <div class="sbs-summary-copy">
                        <div class="sbs-summary-label"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Service' ) ); ?></div>
                        <span id="sbs-summary-service" class="sbs-summary-muted"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'No services added yet' ) ); ?></span>
                    </div>
                    <div class="sbs-summary-actions">
                        <button type="button" class="sbs-summary-edit-btn" data-goto="1"
                                id="sbs-edit-service-btn" hidden disabled aria-disabled="true" title="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Change service' ) ); ?>" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Change service' ) ); ?>">&#9998;</button>
                    </div>
                </div>

                <!-- Options row -->
                <div class="sbs-summary-item" id="sbs-summary-options-container" style="display:none;">
                    <div class="sbs-summary-copy">
                        <div class="sbs-summary-label"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Options' ) ); ?></div>
                        <span id="sbs-summary-options">-</span>
                    </div>
                    <div class="sbs-summary-actions">
                        <button type="button" class="sbs-summary-edit-btn" data-goto="2"
                                id="sbs-edit-options-btn" hidden disabled aria-disabled="true" title="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Change options' ) ); ?>" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Change options' ) ); ?>">&#9998;</button>
                    </div>
                </div>

                <!-- Staff row -->
                <div class="sbs-summary-item" id="sbs-summary-row-staff">
                    <div class="sbs-summary-copy">
                        <div class="sbs-summary-label"><?php echo esc_html( ucfirst( $staff_title_config['singular'] ) ); ?></div>
                        <span id="sbs-summary-staff" class="sbs-summary-muted"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Not selected' ) ); ?></span>
                    </div>
                    <div class="sbs-summary-actions">
                        <button type="button" class="sbs-summary-edit-btn" data-goto="3"
                                id="sbs-edit-staff-btn" hidden disabled aria-disabled="true" title="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Change staff' ) ); ?>" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Change staff' ) ); ?>">&#9998;</button>
                    </div>
                </div>

                <!-- Date & Time row -->
                <div class="sbs-summary-item" id="sbs-summary-row-datetime">
                    <div class="sbs-summary-copy">
                        <div class="sbs-summary-label"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Date &amp; Time' ) ); ?></div>
                        <span id="sbs-summary-datetime" class="sbs-summary-muted"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Not selected' ) ); ?></span>
                    </div>
                    <div class="sbs-summary-actions">
                        <button type="button" class="sbs-summary-edit-btn" data-goto="4"
                                id="sbs-edit-datetime-btn" hidden disabled aria-disabled="true" title="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Change date/time' ) ); ?>" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Change date and time' ) ); ?>">&#9998;</button>
                    </div>
                </div>

                <!-- Duration -->
                <div class="sbs-summary-item" id="sbs-summary-row-duration">
                    <div class="sbs-summary-copy">
                        <div class="sbs-summary-label"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Appointment Length' ) ); ?></div>
                        <span id="sbs-summary-duration">-</span>
                    </div>
                </div>

                <!-- Total -->
                <div class="sbs-summary-item sbs-summary-total" id="sbs-summary-row-total">
                    <strong><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Total' ) ); ?></strong>
                    <span id="sbs-summary-total"><?php echo esc_html( yatoon_money( 0 ) ); ?></span>
                </div>
            </div>
            <button type="button" id="sbs-sidebar-next-btn" class="sbs-btn sbs-btn-next"
                    style="width:100%;margin-top:20px;display:none;"><?php echo esc_html( $_sbs_lbl_cont ); ?></button>
            <p style="margin-top:20px;font-size:12px;color:var(--text-secondary);text-align:center;">
                <span id="sbs-sync-status" style="display:none;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Times synced in real time with Square' ) ); ?></span>
            </p>
        </div>
    </div>

    <!-- Hidden inputs -->
    <input type="hidden" id="sbs-selected-service-id" value="">
    <input type="hidden" id="sbs-selected-staff-id" value="">
    <?php if ( $yatoon_location ) : ?>
    <input type="hidden" id="sbs-location-id" name="yatoon_location_id" value="<?php echo esc_attr( $yatoon_location->id ); ?>">
    <?php endif; ?>
    <input type="hidden" id="sbs-selected-start-at" value="">
    <input type="hidden" id="sbs-selected-options" value="">
</div>

<!-- Mobile bottom floating cart -->
<div id="sbs-drawer-backdrop" data-yatoon-color-scheme="<?php echo esc_attr( $yatoon_booking_color_scheme ); ?>"></div>

<div id="sbs-mobile-drawer" data-yatoon-color-scheme="<?php echo esc_attr( $yatoon_booking_color_scheme ); ?>" role="region" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'View booking summary' ) ); ?>" inert style="display:none">
    <div class="sbs-drawer-handle"></div>
    <div class="sbs-drawer-toolbar"><button type="button" id="sbs-drawer-close-btn"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Close' ) ); ?></button></div>
    <div class="sbs-booking-summary">
        <!-- Content rendered dynamically by JS _renderDrawer() -->
    </div>
</div>

<div id="sbs-mobile-cart-bar" data-yatoon-color-scheme="<?php echo esc_attr( $yatoon_booking_color_scheme ); ?>" style="display:none">
    <button type="button" id="sbs-cart-info" aria-controls="sbs-mobile-drawer" aria-expanded="false" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'View selected services' ) ); ?>">
        <span id="sbs-cart-avatar" aria-hidden="true"><span class="sbs-cart-icon"></span><span class="sbs-cart-count">0</span></span>
        <span id="sbs-cart-name"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Selected services' ) ); ?></span>
        <span id="sbs-cart-meta"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Tap to view cart' ) ); ?></span>
    </button>
    <button type="button" id="sbs-cart-expand-btn" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'View booking summary' ) ); ?>">&#8964;</button>
    <button type="button" id="sbs-cart-next-btn" data-theme-skin="keep" data-checkout-action="0" style="display:none;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Next' ) ); ?></button>
</div>

<?php if (get_option('yatoon_text_us_enabled', '1') === '1') : ?>
<?php
// 4.6.2: the Text-Us and waitlist modals below were the densest cluster of inline
// hex in this template (greys, the #ef4444 required-field asterisks, the #10B981
// confirmation disc). All swapped for --sbs-* tokens. These modals render OUTSIDE
// .sbs-booking-container, which is why the tokens are declared on :root in
// frontend.css rather than scoped to the container.
// Two literals are kept on purpose:
//   - `color:#fff` on the green confirmation disc: white here is the contrast
//     partner of the disc's own background, not a brand colour. Tokenising it
//     invites someone to "theme" it and break the pairing.
//   - `accent-color:var(--primary-color,#ec4899)` on the checkboxes/radios: those
//     already resolve through the brand variable; the hex is only a fallback.
?>
<?php if ( '1' === (string) get_option( 'yatoon_text_us_floating', '1' ) ) : ?>
<!-- Text Us floating button (desktop + mobile) -->
<button type="button" id="sbs-text-us-btn" data-yatoon-color-scheme="<?php echo esc_attr( $yatoon_booking_color_scheme ); ?>" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Text us' ) ); ?>">
    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>
    </svg>
    <span><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Text us' ) ); ?></span>
</button>
<?php endif; ?>

<!-- Text Us modal form -->
<div id="sbs-text-us-modal" class="sbs-text-modal" data-yatoon-color-scheme="<?php echo esc_attr( $yatoon_booking_color_scheme ); ?>" role="dialog" aria-modal="true" aria-labelledby="sbs-text-us-title" aria-hidden="true" hidden>
    <div class="sbs-text-modal-content">
        <div class="sbs-text-modal-header">
            <div style="width:48px; height:48px; border-radius:50%; display:flex; align-items:center; justify-content:center; overflow:hidden; background:var(--sbs-surface-mute);">
                <?php
                $logo_url = get_option('yatoon_business_logo');
                $business_name = get_option('yatoon_business_name', 'Your Business');
                if ($logo_url) :                 ?>
                    <img src="<?php echo esc_url($logo_url); ?>" alt="<?php echo esc_attr($business_name); ?>" width="96" height="96" decoding="async" loading="lazy" style="width:100%; height:100%; object-fit:cover;">
                <?php else : ?>
                    <span style="font-size:20px; font-weight:bold; color:var(--sbs-faint);">
                        <?php echo esc_html(substr($business_name, 0, 1)); ?>
                    </span>
                <?php endif; ?>
            </div>
            <div style="flex:1; margin-left:12px;">
                <h3 id="sbs-text-us-title" style="margin:0; font-size:16px; font-weight:700;"><?php echo esc_html($business_name); ?></h3>
                <p style="margin:2px 0 0; font-size:12px; color:var(--sbs-muted);"><?php esc_html_e( 'We\'ll respond as soon as we can', 'yatoon-booking-system' ); ?></p>
            </div>
            <button type="button" class="sbs-text-modal-close" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Close' ) ); ?>"><?php echo esc_html( YATOON_Customer_Language::customer_text( '&times;' ) ); ?></button>
        </div>
        <form id="sbs-text-us-form" class="sbs-text-modal-body">
            <input type="text" name="name" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Your name' ) ); ?>" placeholder="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Name' ) ); ?>" required>
            <input type="tel" name="phone" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Phone number' ) ); ?>" placeholder="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Phone number' ) ); ?>" required>
            <textarea name="message" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Your message' ) ); ?>" placeholder="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Message' ) ); ?>" rows="4" required></textarea>
            <button type="submit" class="sbs-text-submit-btn"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Send message' ) ); ?></button>
        </form>
        <div id="sbs-text-success" class="sbs-text-success" style="display:none;">
            <div style="text-align:center; padding:40px 20px;">
                <div style="width:60px; height:60px; background:var(--sbs-success-solid); border-radius:50%; display:flex; align-items:center; justify-content:center; margin:0 auto 16px; color:#fff; font-size:28px;">&#10003;</div>
                <h3 style="margin:0 0 8px; font-size:18px;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Message sent!' ) ); ?></h3>
                <p style="margin:0; color:var(--sbs-muted); font-size:14px;"><?php esc_html_e( 'We\'ll get back to you soon.', 'yatoon-booking-system' ); ?></p>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Waitlist modal (Enhanced) -->
<div id="sbs-waitlist-modal" class="sbs-text-modal" data-yatoon-color-scheme="<?php echo esc_attr( $yatoon_booking_color_scheme ); ?>" role="dialog" aria-modal="true" aria-labelledby="sbs-waitlist-title" style="display:none;">
    <div class="sbs-text-modal-content" style="max-width:520px; max-height:90vh; overflow-y:auto;">
        <div class="sbs-text-modal-header">
            <div style="width:48px; height:48px; border-radius:50%; display:flex; align-items:center; justify-content:center; overflow:hidden; background:var(--sbs-surface-mute); flex-shrink:0;">
                <?php
                $logo_url = get_option('yatoon_business_logo');
                $business_name = get_option('yatoon_business_name', 'Your Business');
                if ($logo_url) : ?>
                    <img src="<?php echo esc_url($logo_url); ?>" alt="<?php echo esc_attr($business_name); ?>" width="96" height="96" decoding="async" loading="lazy" style="width:100%; height:100%; object-fit:cover;">
                <?php else : ?>
                    <span style="font-size:20px; font-weight:bold; color:var(--sbs-faint);"><?php echo esc_html(substr($business_name, 0, 1)); ?></span>
                <?php endif; ?>
            </div>
            <div style="flex:1; margin-left:12px;">
                <h3 id="sbs-waitlist-title" style="margin:0; font-size:16px; font-weight:700;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Join the Waitlist' ) ); ?></h3>
                <p style="margin:2px 0 0; font-size:12px; color:var(--sbs-muted);"><?php esc_html_e( 'We\'ll notify you when a spot opens up', 'yatoon-booking-system' ); ?></p>
            </div>
            <button type="button" class="sbs-text-modal-close" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Close' ) ); ?>"><?php echo esc_html( YATOON_Customer_Language::customer_text( '&times;' ) ); ?></button>
        </div>

        <form id="sbs-waitlist-form" class="sbs-text-modal-body">
            <?php wp_nonce_field('yatoon_frontend_nonce', 'waitlist_nonce', false); ?>
            <?php if ( $yatoon_location ) : ?>
                <input type="hidden" name="yatoon_location_id" value="<?php echo esc_attr( $yatoon_location->id ); ?>">
            <?php endif; ?>

            <!-- Contact Info -->
            <div style="margin-bottom:16px;">
                <p style="font-size:12px; font-weight:600; color:var(--sbs-muted); text-transform:uppercase; letter-spacing:.04em; margin:0 0 8px;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Review and confirm' ) ); ?></p>
                <input type="text"  name="name"  aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Full name' ) ); ?>" placeholder="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Full name *' ) ); ?>"    required style="margin-bottom:8px;">
                <input type="email" name="email" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Email address' ) ); ?>" placeholder="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Email address *' ) ); ?>" required style="margin-bottom:8px;">
                <input type="tel"   name="phone" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Phone number' ) ); ?>" placeholder="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Phone number *' ) ); ?>"  required>
            </div>

            <!-- Service Multi-Select -->
            <div style="margin-bottom:16px;">
                <p style="font-size:12px; font-weight:600; color:var(--sbs-muted); text-transform:uppercase; letter-spacing:.04em; margin:0 0 8px;"><?php esc_html_e( 'Services you\'re interested in', 'yatoon-booking-system' ); ?> <span style="color:var(--sbs-danger);">*</span></p>
                <p style="font-size:12px; color:var(--sbs-faint); margin:0 0 10px;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Select services for one complete visit. We will look for enough time for all of them.' ) ); ?></p>
                <div id="waitlist-service-checkboxes" style="display:grid; gap:6px; max-height:200px; overflow-y:auto; padding:2px;">
                    <?php
                    global $wpdb;
                    // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    $wl_services = yatoon_db_get_results("SELECT id, name, category, price FROM {$wpdb->prefix}yatoon_services WHERE is_active = 1 AND is_addon_only = 0 ORDER BY sort_order, name");
                    $wl_staff = yatoon_db_get_results("SELECT id, name FROM {$wpdb->prefix}yatoon_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order, name");
                    YATOON_Service_Pricing::preload( $wl_services );
                    $wl_current_cat = null;
                    foreach ($wl_services as $wl_svc) :
                        if ($wl_svc->category && $wl_svc->category !== $wl_current_cat) :
                            $wl_current_cat = $wl_svc->category;
                    ?>
                        <p style="font-size:11px; font-weight:700; color:var(--sbs-faint); text-transform:uppercase; margin:6px 0 2px; letter-spacing:.05em;"><?php echo esc_html($wl_svc->category); ?></p>
                    <?php endif; ?>
                        <label class="waitlist-service-label" style="display:flex; align-items:center; gap:10px; padding:10px 12px; border:1.5px solid var(--sbs-line); border-radius:8px; cursor:pointer; transition:all .15s; font-size:14px;">
                            <input type="checkbox" name="service_ids[]" value="<?php echo esc_html( $wl_svc->id ); ?>" class="waitlist-svc-chk" style="width:16px;height:16px;accent-color:var(--primary-color,#ec4899);">
                            <span style="flex:1;"><?php echo esc_html($wl_svc->name); ?></span>
                            <?php $wl_minimum = YATOON_Service_Pricing::summary( $wl_svc )['minimum_price']; ?>
                            <?php if ( null !== $wl_minimum ) : ?>
                                <span style="font-size:12px; color:var(--sbs-muted);"><?php echo esc_html( sprintf( YATOON_Customer_Language::customer_text( 'from %s' ), yatoon_money( $wl_minimum, floor( $wl_minimum ) === $wl_minimum ? 0 : null ) ) ); ?></span>
                            <?php endif; ?>
                        </label>
                        <?php
                        $wl_eligible_staff = array_values( array_filter( (array) $wl_staff, static function ( $member ) use ( $wl_svc, $yatoon_location ) {
                            return YATOON_Business_Hours::staff_can_perform_service( $wl_svc->id, $member->id, null, null, $yatoon_location ? absint( $yatoon_location->id ) : 0 );
                        } ) );
                        ?>
                        <div id="waitlist-staff-<?php echo esc_attr( $wl_svc->id ); ?>" class="waitlist-staff-choice" style="display:none;padding:0 12px 10px;">
                            <?php if ( 1 === count( $wl_eligible_staff ) ) : ?>
                                <span style="font-size:12px;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Preferred Staff' ) ); ?>:</span>
                                <strong><?php echo esc_html( $wl_eligible_staff[0]->name ); ?></strong>
                                <input type="hidden" id="waitlist-staff-select-<?php echo esc_attr( $wl_svc->id ); ?>" name="staff_ids[<?php echo esc_attr( $wl_svc->id ); ?>]" value="<?php echo esc_attr( $wl_eligible_staff[0]->id ); ?>" disabled>
                            <?php else : ?>
                                <label for="waitlist-staff-select-<?php echo esc_attr( $wl_svc->id ); ?>" style="display:block;font-size:12px;margin-bottom:6px;">
                                    <?php echo esc_html( YATOON_Customer_Language::customer_text( 'Preferred Staff' ) ); ?>
                                    <span class="screen-reader-text"> — <?php echo esc_html( $wl_svc->name ); ?></span>
                                </label>
                                <select id="waitlist-staff-select-<?php echo esc_attr( $wl_svc->id ); ?>" name="staff_ids[<?php echo esc_attr( $wl_svc->id ); ?>]" disabled style="width:100%;padding:10px;border:1px solid var(--sbs-line);border-radius:8px;background:var(--sbs-surface);color:var(--sbs-ink);font-size:16px;">
                                    <option value="0"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Any available staff' ) ); ?></option>
                                    <?php foreach ( $wl_eligible_staff as $wl_member ) : ?>
                                        <option value="<?php echo esc_attr( $wl_member->id ); ?>"><?php echo esc_html( $wl_member->name ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p style="font-size:12px;color:var(--sbs-muted);margin:8px 0 0;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Automatic openings for multiple services need one common staff member. If your choices differ, the salon will contact you.' ) ); ?></p>
            </div>

            <!-- Date Preference -->
            <div style="margin-bottom:16px;">
                <p style="font-size:12px; font-weight:600; color:var(--sbs-muted); text-transform:uppercase; letter-spacing:.04em; margin:0 0 8px;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Preferred Date' ) ); ?> <span style="color:var(--sbs-danger);">*</span></p>
                <input type="date" name="preferred_date" id="waitlist-date"
                       min="<?php echo esc_attr( wp_date( 'Y-m-d', null, yatoon_timezone( $yatoon_location ? absint( $yatoon_location->id ) : null ) ) ); ?>"
                       required
                       style="width:100%; padding:10px 12px; border:1.5px solid var(--sbs-line); border-radius:8px; font-size:14px; box-sizing:border-box;">
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:13px; margin-top:8px; color:var(--sbs-ink-2);">
                    <input type="checkbox" name="flexible_dates" value="1" checked style="width:16px;height:16px;accent-color:var(--primary-color,#ec4899);">
                    <?php esc_html_e( 'I\'m flexible with dates (7 days)', 'yatoon-booking-system' ); ?>
                </label>
            </div>

            <!-- Time Preference -->
            <div style="margin-bottom:16px;">
                <p style="font-size:12px; font-weight:600; color:var(--sbs-muted); text-transform:uppercase; letter-spacing:.04em; margin:0 0 8px;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Preferred Time of Day' ) ); ?></p>
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
                    <?php
                    $time_slots = array(
                        'morning'   => array('Morning', '10am - 12pm'),
                        'afternoon' => array('Afternoon', '12pm - 4pm'),
                        'late_afternoon' => array('Late Afternoon', '4pm - 7pm'),
                        'any'       => array('Any Time',  'No preference'),
                    );
                    foreach ($time_slots as $val => list($label, $range)) : ?>
                    <label class="waitlist-time-label" style="display:flex; flex-direction:column; align-items:flex-start; gap:2px; padding:10px 12px; border:1.5px solid var(--sbs-line); border-radius:8px; cursor:pointer; transition:all .15s;">
                        <div style="display:flex; align-items:center; gap:8px; width:100%;">
                            <input type="radio" name="preferred_time" value="<?php echo esc_attr( $val ); ?>" <?php echo esc_html( $val === 'any' ? 'checked' : '' ); ?> style="width:15px;height:15px;accent-color:var(--primary-color,#ec4899);">
                            <span style="font-size:13px; font-weight:600;"><?php echo esc_html( $label ); ?></span>
                        </div>
                        <span style="font-size:11px; color:var(--sbs-faint); padding-left:23px;"><?php echo esc_html( $range ); ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
                <label style="display:flex; align-items:center; gap:8px; cursor:pointer; font-size:13px; margin-top:8px; color:var(--sbs-ink-2);">
                    <input type="checkbox" name="flexible_times" value="1" checked style="width:16px;height:16px;accent-color:var(--primary-color,#ec4899);">
                    <?php esc_html_e( 'I\'m flexible with times', 'yatoon-booking-system' ); ?>
                </label>
            </div>

            <!-- Notes -->
            <div style="margin-bottom:16px;">
                <p style="font-size:12px; font-weight:600; color:var(--sbs-muted); text-transform:uppercase; letter-spacing:.04em; margin:0 0 8px;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Additional notes' ) ); ?></p>
                <textarea name="notes" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Notes for the salon' ) ); ?>" placeholder="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Any specific requests or additional info...' ) ); ?>" rows="3" style="width:100%; padding:10px 12px; border:1.5px solid var(--sbs-line); border-radius:8px; font-size:14px; resize:vertical; box-sizing:border-box;"></textarea>
            </div>

            <button type="submit" class="sbs-text-submit-btn" style="width:100%;"><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Join Waitlist &rarr;' ) ); ?></button>
        </form>

        <div id="sbs-waitlist-success" style="display:none;">
            <div style="text-align:center; padding:40px 20px;">
                <div style="width:60px; height:60px; background:var(--sbs-success-solid); border-radius:50%; display:flex; align-items:center; justify-content:center; margin:0 auto 16px; color:#fff; font-size:28px;">&#10003;</div>
                <h3 style="margin:0 0 8px; font-size:18px;"><?php esc_html_e( 'You\'re on the list!', 'yatoon-booking-system' ); ?></h3>
                <p style="margin:0; color:var(--sbs-muted); font-size:14px;"><?php esc_html_e( 'We\'ll contact you as soon as a spot becomes available.', 'yatoon-booking-system' ); ?></p>
            </div>
        </div>
    </div>
</div>
