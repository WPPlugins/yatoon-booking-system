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
    'completed' => __( 'Completed', 'yatoon-booking-system' ),
    'no_show'   => __( 'No-show', 'yatoon-booking-system' ),
    'cancelled' => __( 'Cancelled', 'yatoon-booking-system' ),
);
$front_desk_payment_statuses = array(
    'unpaid'                => __( 'Unpaid', 'yatoon-booking-system' ),
    'paid'                  => __( 'Paid', 'yatoon-booking-system' ),
    'paid_square_pos'       => __( 'Paid in Square POS', 'yatoon-booking-system' ),
    'deposit_paid'          => __( 'Deposit paid', 'yatoon-booking-system' ),
    'no_show_fee_charged'   => __( 'No-show fee charged', 'yatoon-booking-system' ),
    'no_show_fee_waived'    => __( 'No-show fee waived', 'yatoon-booking-system' ),
    'partially_refunded'    => __( 'Partially refunded', 'yatoon-booking-system' ),
    'refunded'              => __( 'Refunded', 'yatoon-booking-system' ),
    'waived'                => __( 'Waived', 'yatoon-booking-system' ),
);
$front_desk_checked_in           = (int) ( $dashboard_summary->today_checked_in ?? 0 );
$front_desk_can_manage_commerce = YATOON_Access::can( 'yatoon_manage_commerce' );
$front_desk_total_bookings       = (int) ( $dashboard_summary->today_bookings ?? 0 );
$front_desk_initial_visible      = 20;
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
                    <tr><td colspan="<?php echo $front_desk_can_manage_commerce ? '6' : '5'; ?>" class="yd-sub yd-table-empty"><?php esc_html_e( 'No appointments today.', 'yatoon-booking-system' ); ?></td></tr>
                <?php else : ?>
                    <?php include SBS_PLUGIN_DIR . 'admin/views/partials/front-desk-booking-rows.php'; ?>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
        <?php if ( $front_desk_total_bookings > $front_desk_initial_visible ) : ?>
            <div class="yd-front-desk-load-more" style="display:flex;align-items:center;justify-content:space-between;gap:12px;margin-top:14px;">
                <span class="yd-sub" id="yd-front-desk-load-more-status" data-template="<?php echo esc_attr__( 'Showing %1$d of %2$d appointments', 'yatoon-booking-system' ); ?>">
                    <?php
                    printf(
                        /* translators: 1: visible appointment count, 2: total appointment count. */
                        esc_html__( 'Showing %1$d of %2$d appointments', 'yatoon-booking-system' ),
                        min( $front_desk_initial_visible, $front_desk_total_bookings ),
                        $front_desk_total_bookings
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
                        limit: step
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
