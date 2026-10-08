<?php
/**
 * Focused integration regressions for the 4.8.0 review fixes.
 * Run with WP-CLI on an EMPTY, DISPOSABLE WordPress installation only.
 * No provider credentials, outbound mail, or live business data are needed.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( PHP_SAPI !== 'cli' || ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit; }
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.Security.EscapeOutput, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- CLI-only fixtures and assertions on an explicitly empty disposable database; this file is never loaded by the plugin.
if ( '1' !== getenv( 'YATOON_QA_DISPOSABLE' ) ) {
    WP_CLI::error( 'Set YATOON_QA_DISPOSABLE=1 on an empty disposable site.' );
}
global $wpdb, $wp_actions;
$table = $wpdb->prefix . 'yatoon_bookings';
if ( 0 !== (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ) ) {
    WP_CLI::error( 'This runner requires an empty bookings table.' );
}
$assertions = 0;
$check = function ( $condition, $message ) use ( &$assertions ) {
    if ( ! $condition ) { throw new RuntimeException( $message ); }
    ++$assertions;
};
$keys = array( 'yatoon_business_logo', 'yatoon_business_logo_id', 'yatoon_onboarding_milestones', 'yatoon_review_prompt_state', 'yatoon_google_identity_enabled', 'yatoon_apple_identity_enabled', 'yatoon_facebook_identity_enabled' );
$saved_options = array();
foreach ( $keys as $key ) { $saved_options[ $key ] = get_option( $key, null ); }
$original_user = get_current_user_id();
$original_get = $_GET;
$manager = get_user_by( 'login', 'qa_admin' );
if ( ! $manager ) { WP_CLI::error( 'Create an administrator named qa_admin on the disposable site.' ); }
$manager_id = $manager->ID;
$saved_preference = get_user_meta( $manager_id, 'yatoon_plugin_review_preference', true );
$inserted = array();
$admin = ( new ReflectionClass( 'YATOON_Admin' ) )->newInstanceWithoutConstructor();
$first = ( new DateTimeImmutable( 'now', new DateTimeZone( yatoon_timezone_string() ) ) )->modify( '-30 days' );
$end = $first->modify( '+20 days' );
$fixture = function ( $group, $status = 'completed' ) use ( $wpdb, $table, $end, &$inserted ) {
    $start = $end->modify( '+' . ( 2 * count( $inserted ) ) . ' hours' );
    $finish = $start->modify( '+1 hour' );
    $ok = $wpdb->insert( $table, array(
        'customer_name' => 'QA fixture', 'customer_email' => 'fixture@example.invalid',
        'service_id' => 1, 'staff_id' => 1, 'start_time' => $start->format( 'Y-m-d H:i:s' ),
        'end_time' => $finish->format( 'Y-m-d H:i:s' ), 'total_price' => 1, 'status' => $status, 'group_booking_id' => $group,
    ) );
    if ( ! $ok ) { throw new RuntimeException( 'Fixture insert failed: ' . $wpdb->last_error ); }
    $inserted[] = $wpdb->insert_id;
};
$render = function ( $page = 'yatoon-dashboard', $user_id = null ) use ( $admin, $manager_id ) {
    wp_set_current_user( null === $user_id ? $manager_id : $user_id );
    $_GET['page'] = $page;
    delete_transient( 'yatoon_plugin_review_usage_480' );
    ob_start();
    $admin->maybe_render_plugin_review_invitation();
    return ob_get_clean();
};
try {
    delete_option( 'yatoon_business_logo' ); delete_option( 'yatoon_business_logo_id' );
    $icons = YATOON_PWA::get_manifest_icons();
    $check( 2 === count( $icons ), 'Default manifest needs both bundled icon sizes.' );
    foreach ( array( 192, 512 ) as $index => $size ) {
        $check( false !== strpos( $icons[ $index ]['src'], 'pwa-icon-' . $size . '.png?ver=' ), 'Default icon URL must refresh after replacement.' );
        $image = getimagesize( YATOON_PLUGIN_DIR . 'assets/images/pwa-icon-' . $size . '.png' );
        $check( $size === $image[0] && $size === $image[1], 'Bundled icon dimensions are incorrect.' );
    }
    update_option( 'yatoon_business_logo', 'https://example.invalid/business.jpg' );
    $icons = YATOON_PWA::get_manifest_icons();
    $check( 'https://example.invalid/business.jpg' === YATOON_PWA::get_app_icon_url( 192 ), 'Apple touch icon must prefer the uploaded business logo.' );
    $check( 'https://example.invalid/business.jpg' === $icons[0]['src'] && 'image/jpeg' === $icons[0]['type'], 'Manifest must use the uploaded logo and its MIME type.' );
    $check( ! isset( $icons[0]['sizes'] ), 'An arbitrary uploaded logo must not claim bundled PNG dimensions.' );
    update_option( 'yatoon_business_logo', 'javascript:alert(1)' );
    $check( false !== strpos( YATOON_PWA::get_app_icon_url(), 'pwa-icon-192.png' ), 'Invalid configured logo must use the default.' );
    foreach ( array( 'google', 'apple', 'facebook' ) as $provider ) { delete_option( 'yatoon_' . $provider . '_identity_enabled' ); }
    $check( ! YATOON_Google_Identity::google_enabled() && ! YATOON_Apple_Identity::enabled() && ! YATOON_Facebook_Identity::enabled(), 'Social sign-in must remain opt-in.' );

    // Old global preferences must survive removal of the duplicate notice.
    $check( false === has_action( 'admin_notices', array( 'YATOON_Release_Polish', 'review_notice' ) ), 'Retired global invitation is still registered.' );
    delete_option( 'yatoon_review_prompt_state' ); delete_user_meta( $manager_id, 'yatoon_plugin_review_preference' );
    update_option( 'yatoon_onboarding_milestones', array( 'first_real_booking' => $first->format( 'Y-m-d H:i:s' ) ) );
    $check( '' === $render(), 'An unused site must not be invited.' );
    for ( $i = 0; $i < 5; ++$i ) { $fixture( 'qa-one-visit' ); }
    $check( '' === $render(), 'Five services in one visit must not count as five appointments.' );
    for ( $i = 0; $i < 5; ++$i ) { $fixture( 'qa-cancel-' . $i, 'cancelled' ); }
    $check( '' === $render(), 'Cancelled-only visits must not qualify.' );
    for ( $i = 0; $i < 4; ++$i ) { $fixture( 'qa-unfinished-' . $i ); $fixture( 'qa-unfinished-' . $i, 'pending' ); }
    $check( '' === $render(), 'Visits with pending siblings must not qualify.' );
    for ( $i = 0; $i < 4; ++$i ) { $fixture( 'qa-complete-' . $i ); }
    $check( 1 === substr_count( $render(), 'yat-plugin-feedback' ), 'Five finished visits must produce exactly one invitation.' );
    $check( '' === $render( 'sbs-bookings' ), 'The invitation must be restricted to Today.' );
    $check( '' === $render( 'yatoon-dashboard', 0 ), 'Unauthenticated users must not see the invitation.' );
    update_option( 'yatoon_review_prompt_state', array( 'never' => 1 ) );
    $check( '' === $render(), 'The legacy permanent opt-out must remain effective.' );
    update_option( 'yatoon_review_prompt_state', array( 'next_at' => time() + DAY_IN_SECONDS ) );
    $check( '' === $render(), 'The legacy future snooze must remain effective.' );
    update_option( 'yatoon_review_prompt_state', array( 'next_at' => time() - 1 ) );
    $check( '' !== $render(), 'An expired legacy snooze must allow the invitation.' );
    update_user_meta( $manager_id, 'yatoon_plugin_review_preference', array( 'dismissed' => true ) );
    $check( '' === $render(), 'The current per-manager opt-out must remain effective.' );
    update_user_meta( $manager_id, 'yatoon_plugin_review_preference', array( 'after' => time() + DAY_IN_SECONDS ) );
    $check( '' === $render(), 'The current per-manager snooze must remain effective.' );
    delete_user_meta( $manager_id, 'yatoon_plugin_review_preference' );
    update_option( 'yatoon_onboarding_milestones', array( 'first_real_booking' => $end->format( 'Y-m-d H:i:s' ) ) );
    $check( '' === $render(), 'A site used for fewer than fourteen days must not be invited.' );

    // Scheduling keys work before init without triggering gettext calls.
    $init_count = $wp_actions['init'];
    $translations = 0;
    $gettext = function ( $translated, $text, $domain ) use ( &$translations ) { if ( 'yatoon-booking-system' === $domain ) { ++$translations; } return $translated; };
    add_filter( 'gettext', $gettext, 10, 3 );
    try {
        unset( $wp_actions['init'] );
        $before = YATOON_Release_Safety::cron_schedules( YATOON_Job_Queue::cron_schedules( YATOON_Activator::cron_schedules( array() ) ) );
        $check( 0 === $translations, 'Cron labels must not load translations before init.' );
    } finally { $wp_actions['init'] = $init_count; }
    $after = YATOON_Release_Safety::cron_schedules( YATOON_Job_Queue::cron_schedules( YATOON_Activator::cron_schedules( array() ) ) );
    remove_filter( 'gettext', $gettext, 10 );
    $check( $translations > 0, 'Cron display labels must remain translatable after init.' );
    $check( $before['5min']['interval'] === $after['5min']['interval'] && 300 === $after['yatoon_five_minutes']['interval'], 'Cron intervals changed.' );

    // A second physical connection cannot steal a held calendar lock.
    $check( YATOON_Booking_Lock::is_supported( true ), 'This database does not support the advisory locks needed for this test.' );
    $locks = YATOON_Booking_Lock::acquire( '2030-01-10 09:00:00', '2030-01-10 10:00:00', 1 );
    $check( is_array( $locks ) && 1 === count( $locks ), 'Calendar lock acquisition failed.' );
    $second = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
    try {
        $check( 0 === (int) $second->get_var( $second->prepare( 'SELECT GET_LOCK(%s,0)', $locks[0] ) ), 'Another connection acquired an already-held lock.' );
        YATOON_Booking_Lock::release( $locks );
        $check( 1 === (int) $second->get_var( $second->prepare( 'SELECT GET_LOCK(%s,0)', $locks[0] ) ), 'The released lock could not be acquired by another connection.' );
        $second->get_var( $second->prepare( 'SELECT RELEASE_LOCK(%s)', $locks[0] ) );
    } finally { YATOON_Booking_Lock::release( $locks ); $second->close(); }
    WP_CLI::success( $assertions . ' integration assertions passed (' . YATOON_PACKAGE_TIER . ').' );
} finally {
    foreach ( $inserted as $id ) { $wpdb->delete( $table, array( 'id' => $id ) ); }
    foreach ( $saved_options as $key => $value ) { null === $value ? delete_option( $key ) : update_option( $key, $value ); }
    '' === $saved_preference ? delete_user_meta( $manager_id, 'yatoon_plugin_review_preference' ) : update_user_meta( $manager_id, 'yatoon_plugin_review_preference', $saved_preference );
    delete_transient( 'yatoon_plugin_review_usage_480' );
    wp_set_current_user( $original_user ); $_GET = $original_get;
}
