<?php
// Shared read-only detail trigger; actions retain the existing nonce/capability checks.
if ( ! defined( 'ABSPATH' ) ) { exit; }
$yatoon_detail_tz = yatoon_timezone( absint( $yatoon_detail_booking->location_id ?? 0 ) ?: null );
try {
    if ( ! empty( $yatoon_detail_booking->booking_timezone ) ) { $yatoon_detail_tz = new DateTimeZone( $yatoon_detail_booking->booking_timezone ); }
    $yatoon_detail_start = new DateTimeImmutable( $yatoon_detail_booking->start_time, $yatoon_detail_tz );
    $yatoon_detail_end = new DateTimeImmutable( $yatoon_detail_booking->end_time, $yatoon_detail_tz );
} catch ( Exception $yatoon_detail_error ) { $yatoon_detail_start = null; $yatoon_detail_end = null; }
$yatoon_detail_client_url = YATOON_Access::can_view_page( 'yatoon-clients' ) ? add_query_arg( array( 'page' => 'yatoon-clients', 's' => $yatoon_detail_booking->customer_phone ?: $yatoon_detail_booking->customer_email ), admin_url( 'admin.php' ) ) : '';
$yatoon_detail_rows = ! empty( $yatoon_detail_booking->_calendar_rows ) ? $yatoon_detail_booking->_calendar_rows : array( $yatoon_detail_booking );
$yatoon_detail_price_review = $yatoon_price_review ?? YATOON_Service_Pricing::square_price_review( $yatoon_detail_rows );
$yatoon_detail_money = YATOON_Service_Pricing::booking_price_label( $yatoon_detail_rows, $yatoon_detail_price_review );
?>
<button type="button" class="button button-small sbs-view-booking"
    data-id="<?php echo esc_attr( $yatoon_detail_booking->id ); ?>"
    data-display-group="<?php echo !empty($yatoon_detail_booking->_calendar_rows) ? '1' : '0'; ?>"
    data-customer="<?php echo esc_attr( $yatoon_detail_booking->customer_name ); ?>"
    data-email="<?php echo esc_attr( $yatoon_detail_booking->customer_email ); ?>"
    data-phone="<?php echo esc_attr( $yatoon_detail_booking->customer_phone ); ?>"
    data-service="<?php echo esc_attr( $yatoon_detail_booking->service_name ?? '' ); ?>"
    data-staff="<?php echo esc_attr( $yatoon_detail_booking->staff_name ?? '' ); ?>"
    data-staff-id="<?php echo esc_attr( $yatoon_detail_booking->staff_id ); ?>"
    data-group="<?php echo esc_attr( $yatoon_detail_booking->group_booking_id ?? '' ); ?>"
    data-date="<?php echo esc_attr( $yatoon_detail_start ? $yatoon_detail_start->format( 'M j, Y' ) : '' ); ?>"
    data-date-iso="<?php echo esc_attr( $yatoon_detail_start ? $yatoon_detail_start->format( 'Y-m-d' ) : '' ); ?>"
    data-time="<?php echo esc_attr( $yatoon_detail_start && $yatoon_detail_end ? $yatoon_detail_start->format( 'g:i A' ) . ' – ' . $yatoon_detail_end->format( 'g:i A' ) : '' ); ?>"
    data-status="<?php echo esc_attr( $yatoon_detail_booking->status ); ?>"
    data-payment="<?php echo esc_attr( $yatoon_detail_booking->payment_status ?? 'unpaid' ); ?>"
    data-total="<?php echo esc_attr( $yatoon_detail_money ); ?>"
    data-client-url="<?php echo esc_url( $yatoon_detail_client_url ); ?>"
    data-design-url="<?php echo esc_url( $yatoon_detail_booking->design_image_url ?? '' ); ?>"
    data-note="<?php echo esc_attr( $yatoon_detail_booking->payment_note ?? '' ); ?>"
    data-notes="<?php echo esc_attr( $yatoon_detail_booking->notes ?? '' ); ?>"
    data-booked-at="<?php echo esc_attr( $yatoon_detail_booking->created_at ?? '' ); ?>"><?php esc_html_e( 'Details', 'yatoon-booking-system' ); ?></button>
