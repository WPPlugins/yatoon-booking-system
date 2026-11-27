<?php
/**
 * Front Desk daily workspace.
 *
 * This view intentionally reuses the dashboard data and booking AJAX handlers
 * assembled by YATOON_Admin_Menu. It is loaded only for the Front Desk role;
 * the owner/manager dashboard remains in dashboard.php.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

$front_desk_statuses = array(
    'pending'   => __( 'Pending', 'yatoon-booking-system' ),
    'confirmed' => __( 'Confirmed', 'yatoon-booking-system' ),
    'arrived'   => __( 'Checked in', 'yatoon-booking-system' ),
    'in_progress' => __( 'In service', 'yatoon-booking-system' ),
    'completed' => __( 'Completed', 'yatoon-booking-system' ),
    'no_show'   => __( 'No-show', 'yatoon-booking-system' ),
    'cancelled' => __( 'Cancelled', 'yatoon-booking-system' ),
);
$front_desk_payment_statuses = array(
    'unpaid'                => __( 'Unpaid', 'yatoon-booking-system' ),
    'paid'                  => __( 'Paid', 'yatoon-booking-system' ),
    'paid_square_pos'       => __( 'Paid in Square POS', 'yatoon-booking-system' ),
    'deposit_paid'          => __( 'Deposit paid', 'yatoon-booking-system' ),
    'payment_processing'    => __( 'Bank payment processing', 'yatoon-booking-system' ),
    'payment_failed'        => __( 'Payment failed', 'yatoon-booking-system' ),
    'no_show_fee_charged'   => __( 'No-show fee charged', 'yatoon-booking-system' ),
    'no_show_fee_waived'    => __( 'No-show fee waived', 'yatoon-booking-system' ),
    'partially_refunded'    => __( 'Partially refunded', 'yatoon-booking-system' ),
    'refunded'              => __( 'Refunded', 'yatoon-booking-system' ),
    'waived'                => __( 'Waived', 'yatoon-booking-system' ),
);
$front_desk_checked_in           = (int) ( $dashboard_summary->today_checked_in ?? 0 );
$front_desk_can_manage_commerce = YATOON_Access::can( 'yatoon_manage_commerce' );
$front_desk_total_bookings       = isset( $front_desk_total_bookings ) ? (int) $front_desk_total_bookings : (int) ( $dashboard_summary->today_bookings ?? 0 );
$front_desk_initial_visible      = 20;
$front_desk_filters              = isset( $front_desk_filters ) && is_array( $front_desk_filters ) ? $front_desk_filters : array();
$front_desk_filter_status        = (string) ( $front_desk_filters['status'] ?? '' );
$front_desk_filter_staff         = absint( $front_desk_filters['staff_id'] ?? 0 );
$front_desk_filter_location      = absint( $front_desk_filters['location_id'] ?? 0 );
$front_desk_filter_search        = (string) ( $front_desk_filters['search'] ?? '' );
$front_desk_staff_options        = isset( $front_desk_staff_options ) && is_array( $front_desk_staff_options ) ? $front_desk_staff_options : array();
$front_desk_location_options     = isset( $front_desk_location_options ) && is_array( $front_desk_location_options ) ? $front_desk_location_options : array();
$front_desk_has_filters          = '' !== $front_desk_filter_status || $front_desk_filter_staff || $front_desk_filter_location || '' !== $front_desk_filter_search;
?>
<div class="wrap yatoon-admin-page" id="yatoon-dashboard-wrap">
    <h1><?php esc_html_e( 'Front Desk', 'yatoon-booking-system' ); ?></h1>
    <p class="yatoon-admin-subtitle"><?php esc_html_e( 'Today\'s appointments and customer tasks.', 'yatoon-booking-system' ); ?></p>

    <section class="yd-command">
        <div>
            <div class="yd-command-kicker"><?php echo esc_html( wp_date( get_option( 'date_format' ), current_time( 'timestamp' ) ) ); ?></div>
            <h2 class="yd-command-title">
                <?php
                printf(
                    /* translators: 1: checked-in appointments, 2: unpaid appointments. */
                    esc_html__( '%1$d checked in, %2$d unpaid', 'yatoon-booking-system' ),
                    intval( $front_desk_checked_in ),
                    intval( $dashboard_summary->today_unpaid ?? 0 )
                );
                ?>
            </h2>
            <div class="yd-command-sub"><?php esc_html_e( 'Appointment → Check in → In service → Complete → Payment → Rebook', 'yatoon-booking-system' ); ?></div>
            <div class="yd-command-sub"><?php esc_html_e( 'Check in clients, keep appointment status current, and handle payments.', 'yatoon-booking-system' ); ?></div>
        </div>
        <div class="yd-command-actions">
            <a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=sbs-bookings' ) ); ?>"><?php esc_html_e( 'Appointments', 'yatoon-booking-system' ); ?></a>
            <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-clients' ) ); ?>"><?php esc_html_e( 'Customers', 'yatoon-booking-system' ); ?></a>
            <?php if ( $front_desk_can_manage_commerce && YATOON_Access::can_view_page( 'yatoon-orders' ) ) : ?>
                <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-orders' ) ); ?>"><?php esc_html_e( 'Orders & Payments', 'yatoon-booking-system' ); ?></a>
            <?php endif; ?>
            <?php if ( YATOON_Access::can_view_page( 'sbs-messages' ) ) : ?>
                <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sbs-messages' ) ); ?>"><?php esc_html_e( 'Messages', 'yatoon-booking-system' ); ?></a>
            <?php endif; ?>
        </div>
    </section>

    <div class="yd-kpi-grid">
        <div class="yd-kpi">
            <div class="yd-kpi-label"><?php esc_html_e( 'Today\'s appointments', 'yatoon-booking-system' ); ?></div>
            <div class="yd-kpi-value"><?php echo intval( $dashboard_summary->today_bookings ?? 0 ); ?></div>
            <div class="yd-kpi-sub"><?php echo intval( $dashboard_summary->today_active ?? 0 ); ?> <?php esc_html_e( 'active', 'yatoon-booking-system' ); ?></div>
        </div>
        <div class="yd-kpi">
            <div class="yd-kpi-label"><?php esc_html_e( 'Checked in', 'yatoon-booking-system' ); ?></div>
            <div class="yd-kpi-value"><?php echo intval( $front_desk_checked_in ); ?></div>
            <div class="yd-kpi-sub"><?php esc_html_e( 'Arrived clients today', 'yatoon-booking-system' ); ?></div>
        </div>
        <div class="yd-kpi">
            <div class="yd-kpi-label"><?php esc_html_e( 'Unpaid', 'yatoon-booking-system' ); ?></div>
            <div class="yd-kpi-value"><?php echo intval( $dashboard_summary->today_unpaid ?? 0 ); ?></div>
            <div class="yd-kpi-sub"><?php esc_html_e( 'Appointments needing payment attention', 'yatoon-booking-system' ); ?></div>
        </div>
    </div>

    <section class="yd-panel yd-panel-spaced">
        <div class="yd-panel-head">
            <h2><?php esc_html_e( 'Today\'s appointments', 'yatoon-booking-system' ); ?></h2>
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=sbs-bookings' ) ); ?>"><?php esc_html_e( 'View all appointments →', 'yatoon-booking-system' ); ?></a>
        </div>
        <form class="yd-front-desk-filters" method="get">
            <input type="hidden" name="page" value="yatoon-dashboard">
            <label class="screen-reader-text" for="yd-front-desk-search"><?php esc_html_e( 'Search today\'s appointments', 'yatoon-booking-system' ); ?></label>
            <input id="yd-front-desk-search" type="search" name="front_desk_search" value="<?php echo esc_attr( $front_desk_filter_search ); ?>" placeholder="<?php esc_attr_e( 'Search customer, phone, or service', 'yatoon-booking-system' ); ?>">
            <label class="screen-reader-text" for="yd-front-desk-status"><?php esc_html_e( 'Filter by appointment status', 'yatoon-booking-system' ); ?></label>
            <select id="yd-front-desk-status" name="front_desk_status">
                <option value=""><?php esc_html_e( 'All statuses', 'yatoon-booking-system' ); ?></option>
                <?php foreach ( $front_desk_statuses as $front_desk_status_value => $front_desk_status_label ) : ?>
                    <option value="<?php echo esc_attr( $front_desk_status_value ); ?>" <?php selected( $front_desk_filter_status, $front_desk_status_value ); ?>><?php echo esc_html( $front_desk_status_label ); ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ( ! empty( $front_desk_staff_options ) ) : ?>
                <label class="screen-reader-text" for="yd-front-desk-staff"><?php esc_html_e( 'Filter by professional', 'yatoon-booking-system' ); ?></label>
                <select id="yd-front-desk-staff" name="front_desk_staff">
                    <option value="0"><?php esc_html_e( 'All professionals', 'yatoon-booking-system' ); ?></option>
                    <?php foreach ( $front_desk_staff_options as $front_desk_staff_option ) : ?>
                        <option value="<?php echo esc_attr( $front_desk_staff_option->staff_id ); ?>" <?php selected( $front_desk_filter_staff, absint( $front_desk_staff_option->staff_id ) ); ?>><?php echo esc_html( $front_desk_staff_option->name ); ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <?php if ( ! empty( $front_desk_location_options ) ) : ?>
                <label class="screen-reader-text" for="yd-front-desk-location"><?php esc_html_e( 'Filter by location', 'yatoon-booking-system' ); ?></label>
                <select id="yd-front-desk-location" name="front_desk_location">
                    <option value="0"><?php esc_html_e( 'All locations', 'yatoon-booking-system' ); ?></option>
                    <?php foreach ( $front_desk_location_options as $location ) : ?>
                        <option value="<?php echo esc_attr( $location->id ); ?>" <?php selected( $front_desk_filter_location, absint( $location->id ) ); ?>><?php echo esc_html( $location->name ); ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <button type="submit" class="button button-primary"><?php esc_html_e( 'Filter', 'yatoon-booking-system' ); ?></button>
            <?php if ( $front_desk_has_filters ) : ?>
                <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-dashboard' ) ); ?>"><?php esc_html_e( 'Clear', 'yatoon-booking-system' ); ?></a>
            <?php endif; ?>
        </form>
        <?php if ( $front_desk_has_filters ) : ?>
            <p class="yd-front-desk-filter-result" role="status">
                <?php
                printf(
                    /* translators: %d: appointments matching the active Front Desk filters. */
                    esc_html__( '%d appointment(s) match the current filters.', 'yatoon-booking-system' ),
                    absint( $front_desk_total_bookings )
                );
                ?>
            </p>
        <?php endif; ?>
        <div class="yd-table-scroll">
        <table>
            <thead>
                <tr>
                    <th><?php esc_html_e( 'Time', 'yatoon-booking-system' ); ?></th>
                    <th><?php esc_html_e( 'Customer', 'yatoon-booking-system' ); ?></th>
                    <th><?php esc_html_e( 'Service / Staff', 'yatoon-booking-system' ); ?></th>
                    <th><?php esc_html_e( 'Appointment status', 'yatoon-booking-system' ); ?></th>
                    <?php if ( $front_desk_can_manage_commerce ) : ?>
                        <th><?php esc_html_e( 'Payment', 'yatoon-booking-system' ); ?></th>
                    <?php endif; ?>
                    <th><?php esc_html_e( 'Actions', 'yatoon-booking-system' ); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php if ( empty( $today_bookings ) ) : ?>
                    <tr><td colspan="<?php echo $front_desk_can_manage_commerce ? '6' : '5'; ?>" class="yd-sub yd-table-empty"><?php echo esc_html( $front_desk_has_filters ? __( 'No appointments match the current filters.', 'yatoon-booking-system' ) : __( 'No appointments today.', 'yatoon-booking-system' ) ); ?></td></tr>
                <?php else : ?>
                    <?php include SBS_PLUGIN_DIR . 'admin/views/partials/front-desk-booking-rows.php'; ?>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
        <?php if ( $front_desk_total_bookings > $front_desk_initial_visible ) : ?>
            <div class="yd-front-desk-load-more" style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:14px;">
                <span class="yd-sub" id="yd-front-desk-load-more-status" data-template="<?php echo /* translators: 1: number of appointments shown, 2: total number of appointments. */ esc_attr__( 'Showing %1$d of %2$d appointments', 'yatoon-booking-system' ); ?>">
                    <?php
                    printf(
                        /* translators: 1: visible appointment count, 2: total appointment count. */
                        esc_html__( 'Showing %1$d of %2$d appointments', 'yatoon-booking-system' ),
                        absint( min( $front_desk_initial_visible, $front_desk_total_bookings ) ),
                        absint( $front_desk_total_bookings )
                    );
                    ?>
                </span>
                <button type="button" class="button" id="yd-front-desk-load-more" data-step="20" data-offset="20">
                    <?php esc_html_e( 'Load more', 'yatoon-booking-system' ); ?>
                </button>
            </div>
            <script>
            (function($){
                var $button = $('#yd-front-desk-load-more');
                var $status = $('#yd-front-desk-load-more-status');
                var step = parseInt($button.data('step'), 10) || 20;
                var offset = parseInt($button.data('offset'), 10) || step;
                var loading = false;
                $button.on('click', function(){
                    if ( loading ) { return; }
                    loading = true;
                    $button.prop('disabled', true).text('<?php echo esc_js( __( 'Loading…', 'yatoon-booking-system' ) ); ?>');
                    $.post(ajaxurl, {
                        action: 'yatoon_front_desk_load_more',
                        nonce: ( window.yatoonBookingsData || {} ).adminNonce || '',
                        offset: offset,
                        limit: step,
                        front_desk_search: $('#yd-front-desk-search').val() || '',
                        front_desk_status: $('#yd-front-desk-status').val() || '',
                        front_desk_staff: $('#yd-front-desk-staff').val() || '0',
                        front_desk_location: $('#yd-front-desk-location').val() || '0'
                    }).done(function(resp){
                        if ( ! resp || ! resp.success || ! resp.data ) {
                            $status.text('<?php echo esc_js( __( 'Could not load more appointments. Please try again.', 'yatoon-booking-system' ) ); ?>');
                            return;
                        }
                        $('#yatoon-dashboard-wrap .yd-front-desk-booking-row').last().after(resp.data.html || '');
                        offset = parseInt(resp.data.next_offset, 10) || ( offset + step );
                        var shown = parseInt(resp.data.shown, 10) || offset;
                        var total = parseInt(resp.data.total, 10) || shown;
                        var template = $status.data('template') || 'Showing %1$d of %2$d appointments';
                        $status.text(template.replace('%1$d', shown).replace('%2$d', total));
                        if ( ! resp.data.has_more ) { $button.hide(); }
                    }).fail(function(){
                        $status.text('<?php echo esc_js( __( 'Could not load more appointments. Please try again.', 'yatoon-booking-system' ) ); ?>');
                    }).always(function(){
                        loading = false;
                        if ( $button.is(':visible') ) {
                            $button.prop('disabled', false).text('<?php echo esc_js( __( 'Load more', 'yatoon-booking-system' ) ); ?>');
                        }
                    });
                });
            })(jQuery);
            </script>
        <?php endif; ?>
    </section>
</div>
