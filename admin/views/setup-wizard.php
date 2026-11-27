<?php
/** Lightweight guided setup backed by Yatoon's real data. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

global $wpdb;
$yatoon_state          = $this->get_onboarding_state();
$yatoon_progress       = $this->get_onboarding_progress( $yatoon_state );
$yatoon_requested_step = filter_input( INPUT_GET, 'wizard_step', FILTER_VALIDATE_INT );
if ( ! $yatoon_requested_step && isset( $_GET['wizard_step'] ) && is_scalar( $_GET['wizard_step'] ) ) {
    $yatoon_requested_step = absint( wp_unslash( $_GET['wizard_step'] ) );
}
$yatoon_wizard_step    = max( 1, min( 6, $yatoon_requested_step ? $yatoon_requested_step : $yatoon_progress['next'] ) );
$yatoon_setup_error    = isset( $_GET['setup_error'] ) ? sanitize_key( (string) wp_unslash( $_GET['setup_error'] ) ) : '';
$yatoon_is_pro         = function_exists( 'yatoon_is_pro' ) && yatoon_is_pro();
$yatoon_platform       = $yatoon_state['platform'];
$yatoon_staff          = yatoon_db_get_results( "SELECT id,name FROM {$wpdb->prefix}yatoon_staff WHERE is_active=1 AND is_bookable=1 ORDER BY sort_order,id" );
$yatoon_staff_id       = absint( $_GET['wizard_staff'] ?? 0 );
if ( ! $yatoon_staff_id && $yatoon_staff ) { $yatoon_staff_id = absint( $yatoon_staff[0]->id ); }
$yatoon_services       = yatoon_db_get_results( "SELECT id,name,duration_minutes,price FROM {$wpdb->prefix}yatoon_services WHERE is_active=1 ORDER BY sort_order,id LIMIT 20" );
$yatoon_assigned_service_ids = $yatoon_staff_id ? array_map( 'absint', (array) yatoon_db_get_col( $wpdb->prepare( "SELECT service_id FROM {$wpdb->prefix}yatoon_staff_services WHERE staff_id=%d", $yatoon_staff_id ) ) ) : array();
$yatoon_business_hours = YATOON_Business_Hours::get_hours();
$yatoon_default_days   = array_keys( array_filter( $yatoon_business_hours, static function ( $day ) { return ! empty( $day['open'] ); } ) );
$yatoon_default_start  = '09:00';
$yatoon_default_end    = '18:00';
foreach ( $yatoon_business_hours as $yatoon_day ) {
    if ( ! empty( $yatoon_day['open'] ) ) { $yatoon_default_start = $yatoon_day['start']; $yatoon_default_end = $yatoon_day['end']; break; }
}
if ( $yatoon_staff_id ) {
    $yatoon_saved_staff_hours = YATOON_Schedule_Repository::get_staff_weekly_hours( $yatoon_staff_id );
    if ( is_array( $yatoon_saved_staff_hours ) ) {
        $yatoon_default_days = array_keys( array_filter( $yatoon_saved_staff_hours, static function ( $day ) { return ! empty( $day['open'] ); } ) );
        foreach ( $yatoon_saved_staff_hours as $yatoon_day ) {
            if ( ! empty( $yatoon_day['open'] ) ) { $yatoon_default_start = $yatoon_day['start']; $yatoon_default_end = $yatoon_day['end']; break; }
        }
    }
}
$yatoon_errors = array(
    'business_name'      => __( 'Enter your business name to continue.', 'yatoon-booking-system' ),
    'platform_pro'       => __( 'Square and Vagaro connections require an active Pro license.', 'yatoon-booking-system' ),
    'team_save'          => __( 'Yatoon could not save that team member. Please try again.', 'yatoon-booking-system' ),
    'service_required'   => __( 'Add at least one service to continue.', 'yatoon-booking-system' ),
    'service_save_failed'=> __( 'Yatoon could not save that service. Please try again.', 'yatoon-booking-system' ),
    'booking_data'       => __( 'Choose a team member so Yatoon can connect the services they provide.', 'yatoon-booking-system' ),
    'availability'       => __( 'Choose at least one day and check the start and end time.', 'yatoon-booking-system' ),
    'availability_save'  => __( 'Yatoon could not save those bookable hours. Please try again.', 'yatoon-booking-system' ),
    'external_sync'      => __( 'Connect and sync at least one service and team member before checking availability.', 'yatoon-booking-system' ),
    'external_availability'=> __( 'Yatoon could not find a bookable time in the next 14 days. Check the provider connection, service assignment, and staff shifts, then try again.', 'yatoon-booking-system' ),
    'external_platform'  => __( 'Choose Square or Vagaro before checking external availability.', 'yatoon-booking-system' ),
    'booking_page'       => __( 'Yatoon could not prepare the booking page. Please try again.', 'yatoon-booking-system' ),
);
$yatoon_step_names = array( 1 => __( 'Business', 'yatoon-booking-system' ), 2 => __( 'Team', 'yatoon-booking-system' ), 3 => __( 'Services', 'yatoon-booking-system' ), 4 => __( 'Availability', 'yatoon-booking-system' ), 5 => __( 'Booking Page', 'yatoon-booking-system' ), 6 => __( 'Ready', 'yatoon-booking-system' ) );
$yatoon_setup_url = static function ( $step, $staff_id = 0 ) {
    $args = array( 'page' => 'yatoon-setup-wizard', 'wizard_step' => $step );
    if ( $staff_id ) { $args['wizard_staff'] = $staff_id; }
    return add_query_arg( $args, admin_url( 'admin.php' ) );
};
$yatoon_connection_url = admin_url( 'admin.php?page=yatoon-booking-system&tab=general&section=platform#yt-sec-connection' );
$yatoon_provider_help_url = 'square' === $yatoon_platform ? 'https://developer.squareup.com/apps' : 'https://docs.vagaro.com/';
?>
<div class="wrap yatoon-setup-wizard-page">
    <div class="yw-launch-head">
        <div><h1><?php esc_html_e( 'Welcome to Yatoon Booking', 'yatoon-booking-system' ); ?></h1><p><?php esc_html_e( 'Set up the essentials now. You can fine-tune everything later.', 'yatoon-booking-system' ); ?></p><span class="yw-launch-step"><?php echo esc_html( sprintf( /* translators: 1: yatoon wizard step, 2: yatoon step names */ __( 'Step %1$d of 6 · %2$s', 'yatoon-booking-system' ), $yatoon_wizard_step, $yatoon_step_names[ $yatoon_wizard_step ] ) ); ?></span></div>
        <span class="yw-launch-tier"><?php echo esc_html( $yatoon_is_pro ? __( 'Pro package', 'yatoon-booking-system' ) : __( 'Free local booking', 'yatoon-booking-system' ) ); ?></span>
    </div>
    <?php if ( $yatoon_state['ready'] ) : ?><div class="yw-launch-resume"><span><?php esc_html_e( 'Setup is complete. Your saved team, services and connection are ready.', 'yatoon-booking-system' ); ?></span><a class="yw-launch-btn yw-launch-btn-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-dashboard' ) ); ?>"><?php esc_html_e( 'Open Today', 'yatoon-booking-system' ); ?></a></div><?php endif; ?>
    <div class="yw-launch-completion">
        <span><?php echo esc_html( sprintf( /* translators: 1: completed steps, 2: total steps. */ __( '%1$d of %2$d steps complete', 'yatoon-booking-system' ), $yatoon_progress['count'], 6 ) ); ?></span>
        <div class="yw-launch-progress" role="progressbar" aria-label="<?php esc_attr_e( 'Setup progress', 'yatoon-booking-system' ); ?>" aria-valuemin="0" aria-valuemax="6" aria-valuenow="<?php echo esc_attr( $yatoon_progress['count'] ); ?>">
            <?php foreach ( $yatoon_progress['complete'] as $yatoon_done ) : ?><span aria-hidden="true" class="<?php echo $yatoon_done ? 'is-done' : ''; ?>"></span><?php endforeach; ?>
        </div>
    </div>
    <nav class="yw-launch-step-nav" aria-label="<?php esc_attr_e( 'Setup steps', 'yatoon-booking-system' ); ?>">
        <?php foreach ( $yatoon_step_names as $i => $yatoon_step_name ) : $yatoon_done = $yatoon_progress['complete'][ $i ]; ?>
            <a class="yw-launch-step-link <?php echo $yatoon_done ? 'is-done' : ''; ?>" href="<?php echo esc_url( $yatoon_setup_url( $i, $yatoon_staff_id ) ); ?>" <?php echo $i === $yatoon_wizard_step ? 'aria-current="step"' : ''; ?>>
                <span class="yw-launch-step-number" aria-hidden="true"><?php echo $yatoon_done ? '&#10003;' : esc_html( $i ); ?></span>
                <span><?php echo esc_html( $yatoon_step_name ); ?><small><?php echo esc_html( $yatoon_done ? __( 'Complete', 'yatoon-booking-system' ) : __( 'Needs setup', 'yatoon-booking-system' ) ); ?></small></span>
            </a>
        <?php endforeach; ?>
    </nav>
    <p class="yw-launch-nav-help"><?php esc_html_e( 'Step links use saved settings. Select Continue to save changes.', 'yatoon-booking-system' ); ?></p>
    <?php if ( $yatoon_wizard_step !== $yatoon_progress['next'] && ! $yatoon_state['ready'] ) : ?>
        <div class="yw-launch-resume"><span><?php echo esc_html( sprintf( /* translators: %s: next setup step name. */ __( 'Next to complete: %s', 'yatoon-booking-system' ), $yatoon_step_names[ $yatoon_progress['next'] ] ) ); ?></span><a class="yw-launch-btn" href="<?php echo esc_url( $yatoon_setup_url( $yatoon_progress['next'], $yatoon_staff_id ) ); ?>"><?php esc_html_e( 'Continue setup', 'yatoon-booking-system' ); ?> &rarr;</a></div>
    <?php endif; ?>
    <?php if ( $yatoon_setup_error && isset( $yatoon_errors[ $yatoon_setup_error ] ) ) : ?><div class="notice notice-error inline"><p><?php echo esc_html( $yatoon_errors[ $yatoon_setup_error ] ); ?></p></div><?php endif; ?>

    <?php if ( 1 === $yatoon_wizard_step ) : ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <?php wp_nonce_field( 'yatoon_wizard_save', 'yatoon_wizard_nonce' ); ?><input type="hidden" name="action" value="yatoon_wizard_save"><input type="hidden" name="wizard_step" value="1">
            <section class="yw-launch-card"><h2><?php esc_html_e( 'Tell us about your business', 'yatoon-booking-system' ); ?></h2><p class="yw-launch-sub"><?php esc_html_e( 'First, choose where appointments and availability are managed.', 'yatoon-booking-system' ); ?></p>
                <div class="yw-launch-field"><label for="yw-business-name"><?php esc_html_e( 'Business name', 'yatoon-booking-system' ); ?></label><input type="text" id="yw-business-name" name="yatoon_business_name" required maxlength="120" value="<?php echo esc_attr( get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ) ); ?>"></div>
                <?php if ( YATOON_Access::owner() ) :
                    $yatoon_tz_current = (string) get_option( 'timezone_string', '' );
                    $yatoon_tz_detect  = '' === $yatoon_tz_current;
                    if ( $yatoon_tz_detect ) {
                        $yatoon_tz_offset  = (float) get_option( 'gmt_offset', 0 );
                        $yatoon_tz_current = 0.0 === $yatoon_tz_offset ? 'UTC' : 'UTC' . ( $yatoon_tz_offset > 0 ? '+' : '' ) . $yatoon_tz_offset;
                    }
                    ?>
                <div class="yw-launch-field"><label for="yw-timezone"><?php esc_html_e( 'Your time zone', 'yatoon-booking-system' ); ?></label><select id="yw-timezone" name="yatoon_site_timezone" data-detect="<?php echo $yatoon_tz_detect ? '1' : '0'; ?>"><?php echo wp_timezone_choice( $yatoon_tz_current, get_user_locale() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core-generated option list. ?></select><p class="description"><?php esc_html_e( 'Booking times, reminders, and calendar invites use this time zone.', 'yatoon-booking-system' ); ?></p></div>
                <?php
                    if ( $yatoon_tz_detect ) {
                        wp_print_inline_script_tag( "(function(){var s=document.getElementById('yw-timezone');if(!s){return;}try{var z=Intl.DateTimeFormat().resolvedOptions().timeZone;if(z){for(var i=0;i<s.options.length;i++){if(s.options[i].value===z){s.value=z;break;}}}}catch(e){}})();" );
                    }
                endif; ?>
                <?php if ( class_exists( 'YATOON_Admin_Language' ) ) : ?>
                <div class="yw-launch-field"><label for="yw-admin-locale"><?php esc_html_e( 'Your dashboard language', 'yatoon-booking-system' ); ?></label><select id="yw-admin-locale" name="yatoon_admin_locale"><?php echo YATOON_Admin_Language::options_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- options_html() escapes every value. ?></select><p class="description"><?php esc_html_e( 'Only for you. Your website and customer messages keep their own language. Each team member can change this later from the top bar.', 'yatoon-booking-system' ); ?></p></div>
                <?php endif; ?>
                <span class="yw-launch-label"><?php esc_html_e( 'Where do you manage appointments?', 'yatoon-booking-system' ); ?></span>
                <div class="yw-launch-choice-grid">
                    <label class="yw-launch-choice"><input type="radio" name="yatoon_active_platform" value="local" <?php checked( $yatoon_platform, 'local' ); ?>><strong><?php esc_html_e( 'In Yatoon', 'yatoon-booking-system' ); ?></strong><span><?php esc_html_e( 'Manage your team, services, and calendar in WordPress.', 'yatoon-booking-system' ); ?></span></label>
                    <label class="yw-launch-choice"><input type="radio" name="yatoon_active_platform" value="square" <?php checked( $yatoon_platform, 'square' ); ?> <?php disabled( ! $yatoon_is_pro ); ?>><strong>Square<?php echo $yatoon_is_pro ? '' : ' · Pro'; ?></strong><span><?php esc_html_e( 'Use Square services, staff, shifts, and live availability.', 'yatoon-booking-system' ); ?></span></label>
                    <label class="yw-launch-choice"><input type="radio" name="yatoon_active_platform" value="vagaro" <?php checked( $yatoon_platform, 'vagaro' ); ?> <?php disabled( ! $yatoon_is_pro ); ?>><strong>Vagaro<?php echo $yatoon_is_pro ? '' : ' · Pro'; ?></strong><span><?php esc_html_e( 'Use your Vagaro business, providers, and live availability.', 'yatoon-booking-system' ); ?></span></label>
                </div>
                <div class="yw-launch-callout"><strong><?php esc_html_e( 'Connecting Square or Vagaro?', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'The next steps will show what to sync and where to find the connection details.', 'yatoon-booking-system' ); ?></div>
            </section>
            <div class="yw-launch-actions"><button class="yw-launch-skip" name="skip_step" value="1" formnovalidate><?php esc_html_e( 'Skip for now', 'yatoon-booking-system' ); ?></button><button class="yw-launch-btn yw-launch-btn-primary"><?php esc_html_e( 'Continue', 'yatoon-booking-system' ); ?> &rarr;</button></div>
        </form>

    <?php elseif ( 2 === $yatoon_wizard_step ) : ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'yatoon_wizard_save', 'yatoon_wizard_nonce' ); ?><input type="hidden" name="action" value="yatoon_wizard_save"><input type="hidden" name="wizard_step" value="2">
            <section class="yw-launch-card"><h2><?php esc_html_e( 'Who takes appointments?', 'yatoon-booking-system' ); ?></h2>
            <?php if ( 'local' !== $yatoon_platform ) : ?>
                <input type="hidden" name="wizard_staff" value="0"><p class="yw-launch-sub"><?php echo esc_html( sprintf( /* translators: %s: booking platform name. */ __( 'Your team comes from %s. Connect and sync it once, then return here.', 'yatoon-booking-system' ), ucfirst( $yatoon_platform ) ) ); ?></p>
                <div class="yw-launch-callout"><strong><?php echo esc_html( $yatoon_state['staff_count'] ? sprintf( /* translators: %d: staff count. */ __( '%d bookable team member(s) found.', 'yatoon-booking-system' ), $yatoon_state['staff_count'] ) : __( 'No synced team found yet.', 'yatoon-booking-system' ) ); ?></strong>
                    <?php if ( 'square' === $yatoon_platform && class_exists( 'YATOON_Square_OAuth' ) ) :
                        $yatoon_sq_ready     = YATOON_Square_OAuth::broker_enabled() || YATOON_Square_OAuth::is_app_configured();
                        $yatoon_sq_connected = YATOON_Square_OAuth::is_connected();
                        $yatoon_sq_oauth     = isset( $_GET['yatoon_square_oauth'] ) ? sanitize_key( (string) wp_unslash( $_GET['yatoon_square_oauth'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status flag.
                        $yatoon_sq_sync      = isset( $_GET['square_sync'] ) ? sanitize_key( (string) wp_unslash( $_GET['square_sync'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status flag.
                        ?>
                        <?php if ( 'error' === $yatoon_sq_oauth ) : ?><div class="notice notice-error inline"><p><?php esc_html_e( 'Square could not be connected. Try again, or use the manual steps below.', 'yatoon-booking-system' ); ?></p></div><?php endif; ?>
                        <?php if ( 'ok' === $yatoon_sq_sync ) : ?><div class="notice notice-success inline"><p><?php esc_html_e( 'Square team and services synced.', 'yatoon-booking-system' ); ?></p></div><?php elseif ( 'failed' === $yatoon_sq_sync ) : ?><div class="notice notice-error inline"><p><?php esc_html_e( 'The Square sync did not finish. Open connection settings to see the details.', 'yatoon-booking-system' ); ?></p></div><?php endif; ?>
                        <?php if ( $yatoon_sq_connected ) : ?>
                            <p><strong>&#10003; <?php esc_html_e( 'Square is connected.', 'yatoon-booking-system' ); ?></strong></p>
                            <p><a class="yw-launch-btn yw-launch-btn-primary" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=yatoon_wizard_square_sync' ), 'yatoon_wizard_square_sync' ) ); ?>"><?php esc_html_e( 'Sync my Square team and services', 'yatoon-booking-system' ); ?></a></p>
                        <?php elseif ( $yatoon_sq_ready ) : ?>
                            <p><a class="yw-launch-btn yw-launch-btn-primary" href="<?php echo esc_url( add_query_arg( 'yatoon_return', 'wizard', YATOON_Square_OAuth::connect_url() ) ); ?>"><?php esc_html_e( 'Sign in with Square', 'yatoon-booking-system' ); ?></a> <span class="yw-launch-sub"><?php esc_html_e( 'You will return here after approving access.', 'yatoon-booking-system' ); ?></span></p>
                        <?php endif; ?>
                    <?php endif; ?>
                    <?php if ( 'square' === $yatoon_platform ) : ?><details><summary><?php esc_html_e( 'Connect manually with an access token instead', 'yatoon-booking-system' ); ?></summary><ol><li><?php esc_html_e( 'Open the Square Developer Console and select or create your application.', 'yatoon-booking-system' ); ?></li><li><?php esc_html_e( 'Choose Production. Copy the Access Token from Credentials and the Location ID from Locations.', 'yatoon-booking-system' ); ?></li><li><?php esc_html_e( 'Paste both values into Yatoon Connection settings, test the connection, then sync.', 'yatoon-booking-system' ); ?></li></ol></details>
                    <?php else : ?><ol><li><?php esc_html_e( 'In Vagaro, open Settings → Developers → APIs & Webhooks. Request Enterprise API V2 access if the API area is unavailable.', 'yatoon-booking-system' ); ?></li><li><?php esc_html_e( 'Copy the Region, Client ID, Client Secret, and Business ID.', 'yatoon-booking-system' ); ?></li><li><?php esc_html_e( 'Paste those values into Yatoon Connection settings, test the connection, then sync.', 'yatoon-booking-system' ); ?></li></ol><?php endif; ?>
                </div>
                <p><a class="yw-launch-btn" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( $yatoon_provider_help_url ); ?>"><?php echo esc_html( 'square' === $yatoon_platform ? __( 'Open Square Developer Console', 'yatoon-booking-system' ) : __( 'Open Vagaro API guide', 'yatoon-booking-system' ) ); ?></a> <a class="yw-launch-btn yw-launch-btn-primary" href="<?php echo esc_url( $yatoon_connection_url ); ?>"><?php esc_html_e( 'Open connection settings', 'yatoon-booking-system' ); ?> &rarr;</a></p>
            <?php elseif ( $yatoon_staff ) : ?>
                <p class="yw-launch-sub"><?php esc_html_e( 'Choose the person whose services and hours you want to set up first.', 'yatoon-booking-system' ); ?></p><div class="yw-launch-field"><label for="yw-staff-existing"><?php esc_html_e( 'Team member', 'yatoon-booking-system' ); ?></label><select id="yw-staff-existing" name="wizard_staff"><?php foreach ( $yatoon_staff as $member ) : ?><option value="<?php echo esc_attr( $member->id ); ?>" <?php selected( $yatoon_staff_id, $member->id ); ?>><?php echo esc_html( $member->name ); ?></option><?php endforeach; ?></select></div>
            <?php else : ?>
                <input type="hidden" name="wizard_staff" value="0"><p class="yw-launch-sub"><?php esc_html_e( 'Add the first person customers can book with.', 'yatoon-booking-system' ); ?></p><div class="yw-launch-choice-grid"><label class="yw-launch-choice"><input type="radio" name="team_choice" value="just_me" checked><strong><?php esc_html_e( 'Just me', 'yatoon-booking-system' ); ?></strong><span><?php echo esc_html( wp_get_current_user()->display_name ); ?></span></label><label class="yw-launch-choice"><input type="radio" name="team_choice" value="employee"><strong><?php esc_html_e( 'Add a team member', 'yatoon-booking-system' ); ?></strong><span><?php esc_html_e( 'Enter their name below.', 'yatoon-booking-system' ); ?></span></label></div><div class="yw-launch-field"><label for="yw-staff-name"><?php esc_html_e( 'Team member name', 'yatoon-booking-system' ); ?></label><input type="text" id="yw-staff-name" name="staff_name" maxlength="255" placeholder="<?php esc_attr_e( 'Alex', 'yatoon-booking-system' ); ?>"></div>
            <?php endif; ?></section>
            <div class="yw-launch-actions"><a class="yw-launch-btn" href="<?php echo esc_url( $yatoon_setup_url( 1 ) ); ?>"><?php esc_html_e( 'Back', 'yatoon-booking-system' ); ?></a><div class="yw-launch-actions-right"><button class="yw-launch-skip" name="skip_step" value="1"><?php esc_html_e( 'Skip for now', 'yatoon-booking-system' ); ?></button><button class="yw-launch-btn yw-launch-btn-primary"><?php esc_html_e( 'Continue', 'yatoon-booking-system' ); ?> &rarr;</button></div></div>
        </form>

    <?php elseif ( 3 === $yatoon_wizard_step ) : ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'yatoon_wizard_save', 'yatoon_wizard_nonce' ); ?><input type="hidden" name="action" value="yatoon_wizard_save"><input type="hidden" name="wizard_step" value="3"><input type="hidden" name="wizard_staff" value="<?php echo esc_attr( $yatoon_staff_id ); ?>">
            <section class="yw-launch-card"><h2><?php esc_html_e( 'What can customers book?', 'yatoon-booking-system' ); ?></h2>
            <?php if ( 'local' !== $yatoon_platform ) : ?><p class="yw-launch-sub"><?php echo esc_html( sprintf( /* translators: %s: booking platform name. */ __( 'Services are synchronized from %s so prices and durations stay consistent.', 'yatoon-booking-system' ), ucfirst( $yatoon_platform ) ) ); ?></p><div class="yw-launch-callout"><strong><?php echo esc_html( sprintf( /* translators: %d: service count. */ __( '%d active service(s) found.', 'yatoon-booking-system' ), $yatoon_state['service_count'] ) ); ?></strong> <?php esc_html_e( 'If this is zero, finish the connection and sync your catalog.', 'yatoon-booking-system' ); ?></div><p><a class="yw-launch-btn" href="<?php echo esc_url( $yatoon_connection_url ); ?>"><?php esc_html_e( 'Open connection settings', 'yatoon-booking-system' ); ?></a></p>
            <?php else : ?><p class="yw-launch-sub"><?php esc_html_e( 'Choose the services this team member provides, or add a real service with its usual time and price.', 'yatoon-booking-system' ); ?></p><?php if ( $yatoon_services ) : ?><div class="yw-launch-callout"><strong><?php echo esc_html( sprintf( /* translators: %d: number of services. */ __( '%d active service(s) already found.', 'yatoon-booking-system' ), count( $yatoon_services ) ) ); ?></strong><div class="yw-launch-service-list"><?php foreach ( $yatoon_services as $service ) : ?><label><input type="checkbox" name="existing_service_ids[]" value="<?php echo esc_attr( $service->id ); ?>" <?php checked( in_array( absint( $service->id ), $yatoon_assigned_service_ids, true ) || ! $yatoon_assigned_service_ids ); ?>> <span><?php echo esc_html( sprintf( '%1$s · %2$d min · %3$s', $service->name, absint( $service->duration_minutes ), number_format_i18n( (float) $service->price, 2 ) ) ); ?></span></label><?php endforeach; ?></div></div><?php endif; ?>
                <?php for ( $row = 1; $row <= 3; $row++ ) : ?><div class="yw-launch-grid"><div class="yw-launch-field"><label><?php echo esc_html( 1 === $row ? __( 'Service name', 'yatoon-booking-system' ) : __( 'Another service (optional)', 'yatoon-booking-system' ) ); ?></label><input type="text" name="yatoon_service_name[]" maxlength="255" <?php echo ( 1 === $row && ! $yatoon_services ) ? 'required' : ''; ?> placeholder="<?php echo 1 === $row ? esc_attr__( 'Gel Manicure', 'yatoon-booking-system' ) : ''; ?>"></div><div class="yw-launch-field"><label><?php esc_html_e( 'Duration', 'yatoon-booking-system' ); ?></label><select name="yatoon_service_duration[]"><option value="30">30 min</option><option value="45" selected>45 min</option><option value="60">60 min</option><option value="90">90 min</option><option value="120">120 min</option></select></div><div class="yw-launch-field"><label><?php esc_html_e( 'Price', 'yatoon-booking-system' ); ?></label><input type="number" min="0" step="0.01" name="yatoon_service_price[]" value="<?php echo 1 === $row ? '40' : ''; ?>"></div></div><?php endfor; ?>
            <?php endif; ?></section>
            <div class="yw-launch-actions"><a class="yw-launch-btn" href="<?php echo esc_url( $yatoon_setup_url( 2, $yatoon_staff_id ) ); ?>"><?php esc_html_e( 'Back', 'yatoon-booking-system' ); ?></a><div class="yw-launch-actions-right"><button class="yw-launch-skip" name="skip_step" value="1" formnovalidate><?php esc_html_e( 'Skip for now', 'yatoon-booking-system' ); ?></button><button class="yw-launch-btn yw-launch-btn-primary"><?php esc_html_e( 'Continue', 'yatoon-booking-system' ); ?> &rarr;</button></div></div>
        </form>

    <?php elseif ( 4 === $yatoon_wizard_step ) : ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'yatoon_wizard_save', 'yatoon_wizard_nonce' ); ?><input type="hidden" name="action" value="yatoon_wizard_save"><input type="hidden" name="wizard_step" value="4"><input type="hidden" name="wizard_staff" value="<?php echo esc_attr( $yatoon_staff_id ); ?>">
            <section class="yw-launch-card"><h2><?php esc_html_e( 'When can customers book?', 'yatoon-booking-system' ); ?></h2>
            <?php if ( 'local' !== $yatoon_platform ) : ?><p class="yw-launch-sub"><?php echo esc_html( sprintf( /* translators: %s: booking platform name. */ __( '%s remains the source for staff shifts and live availability.', 'yatoon-booking-system' ), ucfirst( $yatoon_platform ) ) ); ?></p><div class="yw-launch-callout"><strong><?php echo $yatoon_state['availability_checked'] ? esc_html__( 'A real bookable time was found.', 'yatoon-booking-system' ) : ( $yatoon_state['platform_ready'] ? esc_html__( 'Connection details are saved.', 'yatoon-booking-system' ) : esc_html__( 'Connection details are still needed.', 'yatoon-booking-system' ) ); ?></strong> <?php esc_html_e( 'Set working shifts in the connected platform. Yatoon will now check the next 14 days for a real time customers can book.', 'yatoon-booking-system' ); ?></div><p><a class="yw-launch-btn" href="<?php echo esc_url( $yatoon_connection_url ); ?>"><?php esc_html_e( 'Review connection settings', 'yatoon-booking-system' ); ?></a></p>
            <?php else : ?><p class="yw-launch-sub"><?php esc_html_e( 'We used your business hours as a starting point. These are the real hours customers can book this team member.', 'yatoon-booking-system' ); ?></p><span class="yw-launch-label"><?php esc_html_e( 'Available days', 'yatoon-booking-system' ); ?></span><div class="yw-launch-choice-grid"><?php foreach ( array( 'mon'=>'Mon','tue'=>'Tue','wed'=>'Wed','thu'=>'Thu','fri'=>'Fri','sat'=>'Sat','sun'=>'Sun' ) as $key=>$label ) : ?><label class="yw-launch-choice"><input type="checkbox" name="available_days[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $yatoon_default_days, true ) ); ?>><strong><?php echo esc_html( $label ); ?></strong></label><?php endforeach; ?></div><div class="yw-launch-grid"><div class="yw-launch-field"><label for="yw-available-start"><?php esc_html_e( 'Start time', 'yatoon-booking-system' ); ?></label><input id="yw-available-start" type="time" name="availability_start" required value="<?php echo esc_attr( $yatoon_default_start ); ?>"></div><div class="yw-launch-field"><label for="yw-available-end"><?php esc_html_e( 'End time', 'yatoon-booking-system' ); ?></label><input id="yw-available-end" type="time" name="availability_end" required value="<?php echo esc_attr( $yatoon_default_end ); ?>"></div></div><p class="description"><?php esc_html_e( 'You can add different hours, breaks, and time off later from Staff.', 'yatoon-booking-system' ); ?></p>
            <?php endif; ?></section>
            <div class="yw-launch-actions"><a class="yw-launch-btn" href="<?php echo esc_url( $yatoon_setup_url( 3, $yatoon_staff_id ) ); ?>"><?php esc_html_e( 'Back', 'yatoon-booking-system' ); ?></a><div class="yw-launch-actions-right"><button class="yw-launch-skip" name="skip_step" value="1" formnovalidate><?php esc_html_e( 'Skip for now', 'yatoon-booking-system' ); ?></button><button class="yw-launch-btn yw-launch-btn-primary"><?php echo esc_html( 'local' === $yatoon_platform ? __( 'Continue', 'yatoon-booking-system' ) : __( 'Check live availability and continue', 'yatoon-booking-system' ) ); ?> &rarr;</button></div></div>
        </form>

    <?php elseif ( 5 === $yatoon_wizard_step ) : $yatoon_pages = get_pages( array( 'post_status' => array( 'publish', 'draft' ), 'sort_column' => 'post_title', 'number' => 100 ) ); ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'yatoon_wizard_save', 'yatoon_wizard_nonce' ); ?><input type="hidden" name="action" value="yatoon_wizard_save"><input type="hidden" name="wizard_step" value="5"><input type="hidden" name="wizard_staff" value="<?php echo esc_attr( $yatoon_staff_id ); ?>">
            <section class="yw-launch-card"><h2><?php esc_html_e( 'Where should customers book?', 'yatoon-booking-system' ); ?></h2><p class="yw-launch-sub"><?php esc_html_e( 'Yatoon can create a booking page, or add the booking form to a page you already have.', 'yatoon-booking-system' ); ?></p><div class="yw-launch-field"><label for="yw-booking-page"><?php esc_html_e( 'Booking page', 'yatoon-booking-system' ); ?></label><select id="yw-booking-page" name="booking_page_id"><option value="0"><?php esc_html_e( 'Create a new “Book an Appointment” page', 'yatoon-booking-system' ); ?></option><?php foreach ( $yatoon_pages as $page ) : ?><option value="<?php echo esc_attr( $page->ID ); ?>" <?php selected( $yatoon_state['page_id'], $page->ID ); ?>><?php echo esc_html( $page->post_title ); ?></option><?php endforeach; ?></select></div><?php if ( $yatoon_state['page_ready'] ) : ?><p><a class="yw-launch-btn" target="_blank" rel="noopener" href="<?php echo esc_url( get_permalink( $yatoon_state['page_id'] ) ); ?>"><?php esc_html_e( 'Preview current booking page', 'yatoon-booking-system' ); ?></a></p><?php endif; ?></section>
            <div class="yw-launch-actions"><a class="yw-launch-btn" href="<?php echo esc_url( $yatoon_setup_url( 4, $yatoon_staff_id ) ); ?>"><?php esc_html_e( 'Back', 'yatoon-booking-system' ); ?></a><div class="yw-launch-actions-right"><button class="yw-launch-skip" name="skip_step" value="1"><?php esc_html_e( 'Skip for now', 'yatoon-booking-system' ); ?></button><button class="yw-launch-btn yw-launch-btn-primary"><?php esc_html_e( 'Prepare booking page', 'yatoon-booking-system' ); ?> &rarr;</button></div></div>
        </form>

    <?php else :
        $yatoon_state = $this->get_onboarding_state();
		$yatoon_onboarding_milestones = get_option( 'yatoon_onboarding_milestones', array() );
		$yatoon_onboarding_milestones = is_array( $yatoon_onboarding_milestones ) ? $yatoon_onboarding_milestones : array();
		$yatoon_test_complete = ! empty( $yatoon_onboarding_milestones['first_test_booking'] ) || ! empty( $yatoon_onboarding_milestones['first_real_booking'] );
		$yatoon_test_label = __( 'Place a test booking', 'yatoon-booking-system' );
		$yatoon_test_action = 'local' === $yatoon_platform ? __( 'Start test booking', 'yatoon-booking-system' ) : __( 'Open booking page', 'yatoon-booking-system' );
        $yatoon_items = array(
            array( __( 'Team', 'yatoon-booking-system' ), $yatoon_state['staff_count'] > 0, $yatoon_setup_url( 2 ) ),
            array( __( 'Services', 'yatoon-booking-system' ), $yatoon_state['service_count'] > 0, $yatoon_setup_url( 3, $yatoon_staff_id ) ),
            array( __( 'Service assigned to a team member', 'yatoon-booking-system' ), $yatoon_state['assigned_count'] > 0, $yatoon_setup_url( 3, $yatoon_staff_id ) ),
            array( __( 'Availability', 'yatoon-booking-system' ), $yatoon_state['availability_ready'], $yatoon_setup_url( 4, $yatoon_staff_id ) ),
            array( __( 'Booking page', 'yatoon-booking-system' ), $yatoon_state['page_ready'], $yatoon_setup_url( 5, $yatoon_staff_id ) ),
			array( __( 'Notification receipt confirmed', 'yatoon-booking-system' ), $yatoon_state['notification_ready'], '#yatoon-notification-test', __( 'Verify below', 'yatoon-booking-system' ) ),
			array( $yatoon_test_label, $yatoon_test_complete, wp_nonce_url( admin_url( 'admin-post.php?action=yatoon_start_test_booking' ), 'yatoon_start_test_booking' ), $yatoon_test_action ),
        ); ?>
        <section class="yw-launch-card"><h2><?php echo $yatoon_state['ready'] && $yatoon_test_complete ? esc_html__( 'You’re ready to take bookings!', 'yatoon-booking-system' ) : esc_html__( 'You’re almost ready', 'yatoon-booking-system' ); ?></h2><p class="yw-launch-sub"><?php echo $yatoon_state['ready'] && $yatoon_test_complete ? esc_html__( 'Customers can now choose a real service, team member, and available time.', 'yatoon-booking-system' ) : esc_html__( 'Complete the remaining items and place one test booking before sharing your booking page.', 'yatoon-booking-system' ); ?></p><div class="yw-launch-ready"><?php foreach ( $yatoon_items as $item ) : ?><div class="yw-launch-ready-row"><span class="yw-launch-status <?php echo $item[1] ? '' : 'is-missing'; ?>"><?php echo $item[1] ? '&#10003;' : '&#9675;'; ?></span><strong><?php echo esc_html( $item[0] ); ?></strong><?php if ( ! $item[1] ) : ?><a class="yw-launch-btn" href="<?php echo esc_url( $item[2] ); ?>"><?php echo esc_html( $item[3] ?? __( 'Complete setup', 'yatoon-booking-system' ) ); ?></a><?php endif; ?></div><?php endforeach; ?></div><div class="yw-launch-actions"><a class="yw-launch-btn" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-dashboard' ) ); ?>"><?php esc_html_e( 'Go to Yatoon Dashboard', 'yatoon-booking-system' ); ?></a><div class="yw-launch-actions-right"><a class="yw-launch-btn" href="<?php echo esc_url( $yatoon_state['page_id'] ? get_edit_post_link( $yatoon_state['page_id'], '' ) : $yatoon_setup_url( 5, $yatoon_staff_id ) ); ?>"><?php echo esc_html( $yatoon_state['page_id'] ? __( 'Edit booking page', 'yatoon-booking-system' ) : __( 'Add Booking to My Website', 'yatoon-booking-system' ) ); ?></a><?php if ( $yatoon_state['page_ready'] ) : ?><a class="yw-launch-btn yw-launch-btn-primary" target="_blank" rel="noopener" href="<?php echo esc_url( get_permalink( $yatoon_state['page_id'] ) ); ?>"><?php esc_html_e( 'View Booking Page', 'yatoon-booking-system' ); ?></a><?php endif; ?></div></div></section>
        <?php if ( $yatoon_state['page_ready'] && $yatoon_state['page_id'] ) { $yatoon_share_url = (string) get_permalink( $yatoon_state['page_id'] ); include SBS_PLUGIN_DIR . 'admin/views/partials/share-booking-link.php'; } ?>
        <section id="yatoon-notification-test" class="yw-launch-card"><h2><?php esc_html_e( 'Verify booking notifications', 'yatoon-booking-system' ); ?></h2>
        <p><?php esc_html_e( 'Send a test to your account email, then confirm that it arrived. Mail submission alone does not confirm delivery.', 'yatoon-booking-system' ); ?></p>
        <?php if ( '1' !== get_option( 'yatoon_send_confirmation_email', '1' ) ) : ?><p><a href="<?php echo esc_url( admin_url( 'admin.php?page=sbs-notifications' ) ); ?>"><?php esc_html_e( 'Enable customer confirmation emails', 'yatoon-booking-system' ); ?></a></p><?php endif; ?>
        <?php $yatoon_notification_test = (array) get_option( 'yatoon_onboarding_notification_test', array() ); ?>
        <?php if ( $yatoon_state['notification_ready'] ) : ?><p>&#10003; <?php esc_html_e( 'Test email receipt confirmed.', 'yatoon-booking-system' ); ?></p><?php endif; ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="yatoon_notification_test">
            <?php wp_nonce_field( 'yatoon_notification_test' ); ?>
            <button class="button" type="submit"><?php esc_html_e( 'Send test email', 'yatoon-booking-system' ); ?></button>
            <?php if ( ! empty( $yatoon_notification_test['sent_at'] ) && (int) ( $yatoon_notification_test['user_id'] ?? 0 ) === get_current_user_id() && empty( $yatoon_notification_test['confirmed_at'] ) ) : ?>
            <button class="button button-primary" type="submit" name="confirm_received" value="1"><?php esc_html_e( 'I received the test email', 'yatoon-booking-system' ); ?></button>
            <?php endif; ?>
        </form></section>
        <?php $yatoon_optin_url = function_exists( 'yatoon_fs_optin_url' ) ? yatoon_fs_optin_url() : ''; if ( '' !== $yatoon_optin_url ) : ?>
        <section class="yw-launch-card"><h2><?php esc_html_e( 'Stay in the loop (optional)', 'yatoon-booking-system' ); ?></h2><p class="yw-launch-sub"><?php esc_html_e( 'You skipped connecting your site to Yatoon, so nothing is shared. You can opt in at any time to get product updates, security notices and support.', 'yatoon-booking-system' ); ?></p><p><a class="button" href="<?php echo esc_url( $yatoon_optin_url ); ?>"><?php esc_html_e( 'Opt in now', 'yatoon-booking-system' ); ?></a></p></section>
        <?php endif; ?>
        <section class="yw-launch-card"><h2><?php esc_html_e( 'Keep building when you’re ready', 'yatoon-booking-system' ); ?></h2><p class="yw-launch-sub"><?php esc_html_e( 'From the Yatoon Dashboard you can add more team members, adjust staff schedules, set notifications, and connect payments.', 'yatoon-booking-system' ); ?></p></section>
    <?php endif; ?>
    <?php if ( $yatoon_wizard_step < 6 ) : ?><div class="yw-launch-footer"><a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=yatoon_dismiss_wizard' ), 'yatoon_dismiss_wizard' ) ); ?>"><?php esc_html_e( 'Exit setup and finish later', 'yatoon-booking-system' ); ?></a></div><?php endif; ?>
</div>
