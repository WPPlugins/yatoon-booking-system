<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$front_desk_statuses             = isset( $front_desk_statuses ) && is_array( $front_desk_statuses ) ? $front_desk_statuses : array();
$front_desk_payment_statuses     = isset( $front_desk_payment_statuses ) && is_array( $front_desk_payment_statuses ) ? $front_desk_payment_statuses : array();
$front_desk_can_manage_commerce  = ! empty( $front_desk_can_manage_commerce );
$front_desk_row_offset           = isset( $front_desk_row_offset ) ? absint( $front_desk_row_offset ) : 0;

$yatoon_price_review = YATOON_Service_Pricing::square_price_review( $today_bookings ?? array() );

foreach ( (array) ( $today_bookings ?? array() ) as $front_desk_index => $front_desk_booking ) :
	$front_desk_status = 'ACCEPTED' === $front_desk_booking->status ? 'confirmed' : $front_desk_booking->status;
	$front_desk_status = isset( $front_desk_statuses[ $front_desk_status ] ) ? $front_desk_status : 'pending';
	?>
	<tr class="yd-front-desk-booking-row" data-booking-id="<?php echo esc_attr( $front_desk_booking->id ); ?>" data-row-index="<?php echo esc_attr( $front_desk_row_offset + (int) $front_desk_index ); ?>">
		<td><strong><?php echo esc_html( yatoon_format_local( 'g:i A', $front_desk_booking->start_time ) ); ?></strong></td>
		<td>
			<?php echo esc_html( $front_desk_booking->customer_name ?: __( 'Guest', 'yatoon-booking-system' ) ); ?>
			<div class="yd-sub"><?php echo esc_html( $front_desk_booking->customer_phone ?: $front_desk_booking->customer_email ?: '' ); ?></div>
		</td>
		<td>
			<?php echo esc_html( $front_desk_booking->service_name ?: __( 'Service', 'yatoon-booking-system' ) ); ?>
			<div class="yd-sub"><?php echo esc_html( $front_desk_booking->staff_name ?: __( 'Any', 'yatoon-booking-system' ) ); ?><?php if ( ! empty( $front_desk_booking->location_name ) ) : ?> · <?php echo esc_html( $front_desk_booking->location_name ); ?><?php endif; ?></div>
			<?php if ( isset( $yatoon_price_review[ (int) $front_desk_booking->id ] ) ) : ?><div class="yd-sub"><?php echo esc_html( YATOON_Service_Pricing::booking_price_label( array( $front_desk_booking ), $yatoon_price_review ) ); ?></div><?php endif; ?>
		</td>
		<td>
			<select class="sbs-booking-status-select" data-id="<?php echo esc_attr( $front_desk_booking->id ); ?>">
				<?php foreach ( $front_desk_statuses as $front_desk_status_value => $front_desk_status_label ) : ?>
					<option value="<?php echo esc_attr( $front_desk_status_value ); ?>" <?php selected( $front_desk_status, $front_desk_status_value ); ?>><?php echo esc_html( $front_desk_status_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</td>
		<?php if ( $front_desk_can_manage_commerce ) : ?>
			<?php $front_desk_payment_status = $front_desk_booking->payment_status ?: 'unpaid'; ?>
			<td>
				<select class="sbs-payment-status-select" data-id="<?php echo esc_attr( $front_desk_booking->id ); ?>" data-note="<?php echo esc_attr( $front_desk_booking->payment_note ?? '' ); ?>">
					<?php foreach ( $front_desk_payment_statuses as $front_desk_payment_value => $front_desk_payment_label ) : ?>
						<option value="<?php echo esc_attr( $front_desk_payment_value ); ?>" <?php selected( $front_desk_payment_status, $front_desk_payment_value ); ?>><?php echo esc_html( $front_desk_payment_label ); ?></option>
					<?php endforeach; ?>
				</select>
			</td>
		<?php endif; ?>
		<td>
			<?php $yatoon_detail_booking = $front_desk_booking; include SBS_PLUGIN_DIR . 'admin/views/partials/booking-detail-button.php'; ?>
            <?php if (class_exists('YATOON_Booking_Tools') && YATOON_Booking_Tools::can_view_client()): ?><button type="button" class="button button-small yatoon-visit-context" data-booking="<?php echo absint($front_desk_booking->id); ?>"><?php esc_html_e( 'Customer & visit', 'yatoon-booking-system' ); ?></button><?php endif; ?>
		</td>
	</tr>
<?php endforeach; ?>
