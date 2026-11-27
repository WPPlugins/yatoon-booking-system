<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$nonce       = wp_create_nonce( 'yatoon_admin_nonce' );
$yc_money = static function ( $amount ) { return class_exists( 'YATOON_Tax' ) ? YATOON_Tax::format_money( $amount ) : strtoupper( sanitize_key( get_option( 'yatoon_currency', 'USD' ) ) ) . ' ' . number_format_i18n( $amount, 2 ); };
$yatoon_calendar_price_rows = array();
foreach ( $bookings as $calendar_booking ) {
    foreach ( $calendar_booking->_calendar_rows ?? array( $calendar_booking ) as $calendar_row ) {
        $yatoon_calendar_price_rows[] = $calendar_row;
    }
}
$yatoon_price_review = YATOON_Service_Pricing::square_price_review( $yatoon_calendar_price_rows );
$yc_booking_price = static function ( $booking ) use ( $yatoon_price_review ) {
    return YATOON_Service_Pricing::booking_price_label( $booking->_calendar_rows ?? array( $booking ), $yatoon_price_review );
};
$date_ts     = strtotime( $date . ' 12:00:00' );
$prev_date   = gmdate( 'Y-m-d', strtotime( '-1 day', $date_ts ) );
$next_date   = gmdate( 'Y-m-d', strtotime( '+1 day', $date_ts ) );
$today_date  = isset( $calendar_today ) ? $calendar_today : current_time( 'Y-m-d' );
$_yc_tz      = isset( $tz_obj ) && $tz_obj instanceof DateTimeZone ? $tz_obj : yatoon_timezone();
$_yc_tz_name = isset( $calendar_timezone_name ) ? $calendar_timezone_name : $_yc_tz->getName();
$yc_location_query = ! empty( $calendar_location_id ) ? '&location_id=' . absint( $calendar_location_id ) : '';
$_yc_day     = new DateTimeImmutable( $date . ' 00:00:00', $_yc_tz );
$_yc_day_end = $_yc_day->modify( '+1 day' );
$yc_day_duration = (int) round( ( $_yc_day_end->getTimestamp() - $_yc_day->getTimestamp() ) / 60 );

/** Time the walk-in line is holding for each team member on this day (faint blocks, not appointments). */
$yc_walkin_holds = array();
if ( class_exists( 'YATOON_Walkins' ) && method_exists( 'YATOON_Walkins', 'staff_holds' ) ) {
	foreach ( (array) ( YATOON_Walkins::staff_holds( 0 )[ $date ] ?? array() ) as $yc_hold_row ) {
		$yc_walkin_holds[ (int) $yc_hold_row['staff_id'] ][] = array(
			'from' => ( new DateTimeImmutable( '@' . intdiv( (int) $yc_hold_row['start_time'], 1000 ) ) )->setTimezone( $_yc_tz ),
			'to'   => ( new DateTimeImmutable( '@' . intdiv( (int) $yc_hold_row['end_time'], 1000 ) ) )->setTimezone( $_yc_tz ),
			'name' => (string) $yc_hold_row['name'],
		);
	}
}

/** Format a stored local booking time without applying the server timezone. */
$yc_format_time = static function ( $db_time ) use ( $_yc_tz, $yc_day_duration ) {
	if ( empty( $db_time ) ) {
		return '';
	}
	try {
		return ( new DateTimeImmutable( $db_time, $_yc_tz ) )->format( 1440 === $yc_day_duration ? 'g:i A' : 'g:i A T' );
	} catch ( Exception $exception ) {
		return '';
	}
};

/** Convert an instant to elapsed minutes on the selected local calendar day. */
$yc_day_minutes = static function ( DateTimeInterface $instant ) use ( $_yc_day, $_yc_day_end, $yc_day_duration ) {
	if ( $instant <= $_yc_day ) {
		return 0;
	}
	if ( $instant >= $_yc_day_end ) {
		return $yc_day_duration;
	}
	return (int) round( ( $instant->getTimestamp() - $_yc_day->getTimestamp() ) / 60 );
};

/** Map an existing HH:MM schedule value onto the DST-aware elapsed axis. */
$yc_hm_minutes = static function ( $value, $fallback ) use ( $date, $_yc_tz, $_yc_day ) {
	if ( ! is_string( $value ) || ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $value ) ) {
		return $fallback;
	}
	try {
		$instant = new DateTimeImmutable( $date . ' ' . $value . ':00', $_yc_tz );
		return (int) round( ( $instant->getTimestamp() - $_yc_day->getTimestamp() ) / 60 );
	} catch ( Exception $exception ) {
		return $fallback;
	}
};

/** Format the instant at an elapsed-minute coordinate, including DST folds. */
$yc_axis_label = static function ( $minutes ) use ( $_yc_day, $_yc_tz, $yc_day_duration ) {
	$format = get_option( 'time_format', 'g:i a' );
	if ( 1440 !== $yc_day_duration ) {
		$format .= ' T';
	}
	return wp_date( $format, $_yc_day->getTimestamp() + ( $minutes * 60 ), $_yc_tz );
};

global $wpdb;
$_yc_all_staff  = yatoon_db_get_results( "SELECT id, name FROM {$wpdb->prefix}yatoon_staff WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$_yc_hidden_raw = get_option( 'yatoon_calendar_hidden_staff', '' );
$_yc_hidden_ids = array_filter( array_map( 'intval', explode( ',', $_yc_hidden_raw ) ) );

$status_options = array(
	'pending'   => __( 'Pending', 'yatoon-booking-system' ),
	'confirmed' => __( 'Confirmed', 'yatoon-booking-system' ),
	'arrived'   => __( 'Checked in', 'yatoon-booking-system' ),
    'in_progress' => __( 'In service', 'yatoon-booking-system' ),
	'completed' => __( 'Completed', 'yatoon-booking-system' ),
	'no_show'   => __( 'No Show', 'yatoon-booking-system' ),
	'cancelled' => __( 'Cancelled', 'yatoon-booking-system' ),
);
$payment_options = array(
	'unpaid'               => __( 'Unpaid', 'yatoon-booking-system' ),
	'paid_square_pos'      => __( 'Paid in Square POS', 'yatoon-booking-system' ),
	'deposit_paid'         => __( 'Deposit Paid', 'yatoon-booking-system' ),
	'payment_processing'   => __( 'Bank payment processing', 'yatoon-booking-system' ),
	'payment_failed'       => __( 'Payment failed', 'yatoon-booking-system' ),
	'no_show_fee_charged'  => __( 'No-show Fee Charged', 'yatoon-booking-system' ),
	'no_show_fee_waived'   => __( 'No-show Fee Waived', 'yatoon-booking-system' ),
	'partially_refunded'   => __( 'Partially refunded', 'yatoon-booking-system' ),
	'refunded'             => __( 'Refunded', 'yatoon-booking-system' ),
	'waived'               => __( 'Waived', 'yatoon-booking-system' ),
);

$_yc_platform           = sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) );
$_yc_can_reschedule     = 'local' === $_yc_platform;
$can_manage_staff       = YATOON_Access::can( 'yatoon_manage_staff' );
$is_square_mode         = 'square' === $_yc_platform;
$square_no_show_enabled = '1' === get_option( 'yatoon_square_no_show_fee_enabled', '' );
$square_app_url         = get_option( 'yatoon_square_app_url', '' );
$square_checkout_url    = get_option( 'yatoon_square_checkout_url', '' );
$square_no_show_amount  = (float) get_option( 'yatoon_square_no_show_fee_amount', 25 );

$by_staff = array();
foreach ( (array) $staff as $person ) {
	$by_staff[ (int) $person->id ] = array(
		'staff'    => $person,
		'bookings' => array(),
	);
}
foreach ( (array) $bookings as $booking ) {
	$staff_id = (int) ( $booking->staff_id ?? 0 );
	if ( $staff_id && in_array( $staff_id, $_yc_hidden_ids, true ) ) {
		continue;
	}
	if ( ! isset( $by_staff[ $staff_id ] ) ) {
		$by_staff[ $staff_id ] = array(
			'staff'    => (object) array(
				'id'   => $staff_id,
				'name' => $staff_id ? ( $booking->staff_name ?: __( 'Inactive Staff', 'yatoon-booking-system' ) ) : __( 'Any / Unassigned', 'yatoon-booking-system' ),
			),
			'bookings' => array(),
		);
	}
	$by_staff[ $staff_id ]['bookings'][] = $booking;
}

// Reuse the server-side staff/service/location validator for each distinct
// move scope so the picker never advertises an invalid destination employee.
$_yc_reschedule_staff_by_scope = array();
if ( $_yc_can_reschedule ) {
	foreach ( (array) $bookings as $booking ) {
		$scope_key = absint( $booking->service_id ) . ':' . absint( $booking->location_id ?? 0 );
		if ( isset( $_yc_reschedule_staff_by_scope[ $scope_key ] ) ) {
			continue;
		}
		$_yc_reschedule_staff_by_scope[ $scope_key ] = array_values( array_filter( $_yc_all_staff, static function ( $candidate ) use ( $booking ) {
			return YATOON_Business_Hours::staff_can_perform_service( $booking->service_id, $candidate->id, null, null, absint( $booking->location_id ?? 0 ) );
		} ) );
	}
}

// Build one shared wall-clock axis for every employee. It starts from the
// configured day hours and expands only when an appointment or block needs it.
$axis_min = $yc_hm_minutes( '08:00', 8 * 60 );
$axis_max = $yc_hm_minutes( '18:00', 18 * 60 );
$day_open = is_array( $calendar_day_hours ) && ! empty( $calendar_day_hours['open'] );
$calendar_day_segments = YATOON_Business_Hours::get_day_segments( $date, $_yc_tz );
$open_min  = $day_open ? $yc_hm_minutes( $calendar_day_hours['start'] ?? '', $axis_min ) : $axis_min;
$close_min = $day_open ? $yc_hm_minutes( $calendar_day_hours['end'] ?? '', $axis_max ) : $axis_max;
foreach ( $calendar_day_segments as $segment ) {
	$open_min  = min( $open_min, $yc_day_minutes( $segment['start'] ) );
	$close_min = max( $close_min, $yc_day_minutes( $segment['end'] ) );
}
if ( $day_open && $close_min > $open_min ) {
	$axis_min = max( 0, $open_min - 60 );
	$axis_max = min( $yc_day_duration, $close_min + 60 );
}
foreach ( $by_staff as $visible_group ) {
	foreach ( $visible_group['bookings'] as $booking ) {
		try {
			$item_start = new DateTimeImmutable( $booking->start_time, $_yc_tz );
			$item_end   = new DateTimeImmutable( $booking->end_time, $_yc_tz );
			$axis_min   = min( $axis_min, max( 0, $yc_day_minutes( $item_start ) - 30 ) );
			$axis_max   = max( $axis_max, min( $yc_day_duration, $yc_day_minutes( $item_end ) + 30 ) );
		} catch ( Exception $exception ) {
			continue;
		}
	}
}
foreach ( (array) $calendar_time_off as $staff_blocks ) {
	foreach ( (array) $staff_blocks as $block ) {
		if ( ! empty( $block['is_all_day'] ) ) {
			continue;
		}
		$axis_min = min( $axis_min, max( 0, $yc_day_minutes( $block['start'] ) - 30 ) );
		$axis_max = max( $axis_max, min( $yc_day_duration, $yc_day_minutes( $block['end'] ) + 30 ) );
	}
}
$axis_min = max( 0, (int) floor( $axis_min / 60 ) * 60 );
$axis_max = min( $yc_day_duration, (int) ceil( $axis_max / 60 ) * 60 );
if ( $axis_max - $axis_min < 360 ) {
	$axis_max = min( $yc_day_duration, $axis_min + 360 );
	$axis_min = max( 0, $axis_max - 360 );
}
$pixels_per_minute = 1.4;
$grid_height       = ( $axis_max - $axis_min ) * $pixels_per_minute;

/** Partition overlapping bookings into reusable lanes within each group. */
$yc_layout_bookings = static function ( $staff_bookings ) use ( $_yc_tz, $_yc_day, $_yc_day_end, $yc_day_duration, $yc_day_minutes, $axis_min, $axis_max ) {
	$items = array();
	foreach ( (array) $staff_bookings as $booking ) {
		try {
			$start = new DateTimeImmutable( $booking->start_time, $_yc_tz );
			$end   = new DateTimeImmutable( $booking->end_time, $_yc_tz );
		} catch ( Exception $exception ) {
			continue;
		}
		if ( $end <= $_yc_day || $start >= $_yc_day_end || $end <= $start ) {
			continue;
		}
		$start_min = $start < $_yc_day ? 0 : max( 0, min( $yc_day_duration, $yc_day_minutes( $start ) ) );
		$end_min   = $end >= $_yc_day_end ? $yc_day_duration : max( 0, min( $yc_day_duration, $yc_day_minutes( $end ) ) );
		$visible_start = max( $axis_min, $start_min );
		$visible_end   = min( $axis_max, $end_min );
		if ( $visible_end <= $visible_start ) {
			continue;
		}
		$items[] = array(
			'booking'       => $booking,
			'start_minute'  => $start_min,
			'end_minute'    => $end_min,
			'visible_start' => $visible_start,
			'visible_end'   => $visible_end,
			'lane'          => 0,
			'lane_count'    => 1,
		);
	}
	usort( $items, static function ( $a, $b ) {
		return $a['start_minute'] === $b['start_minute'] ? $a['end_minute'] <=> $b['end_minute'] : $a['start_minute'] <=> $b['start_minute'];
	} );
	$active       = array();
	$group        = array();
	$group_max    = 1;
	$finish_group = static function () use ( &$items, &$group, &$group_max ) {
		foreach ( $group as $item_index ) {
			$items[ $item_index ]['lane_count'] = $group_max;
		}
		$group     = array();
		$group_max = 1;
	};
	foreach ( array_keys( $items ) as $index ) {
		$active = array_values( array_filter( $active, static function ( $active_index ) use ( &$items, $index ) {
			return $items[ $active_index ]['end_minute'] > $items[ $index ]['start_minute'];
		} ) );
		if ( empty( $active ) && ! empty( $group ) ) {
			$finish_group();
		}
		$used = array();
		foreach ( $active as $active_index ) {
			$used[ $items[ $active_index ]['lane'] ] = true;
		}
		$lane = 0;
		while ( isset( $used[ $lane ] ) ) {
			++$lane;
		}
		$items[ $index ]['lane'] = $lane;
		$active[]                 = $index;
		$group[]                  = $index;
		$group_max                = max( $group_max, count( $active ) );
	}
	if ( ! empty( $group ) ) {
		$finish_group();
	}
	return $items;
};

$total_revenue = 0;
$unpaid_count  = 0;
foreach ( $by_staff as $group ) {
	foreach ( $group['bookings'] as $booking ) {
		$total_revenue += (float) $booking->total_price;
		if ( empty( $booking->payment_status ) || 'unpaid' === $booking->payment_status ) {
			++$unpaid_count;
		}
	}
}
$staff_count = max( 1, count( $by_staff ) );
$staff_keys  = array_keys( $by_staff );
$first_staff = isset( $staff_keys[0] ) ? (string) $staff_keys[0] : '';
?>

<div class="wrap" id="yatoon-calendar-wrap">
	<h1><?php esc_html_e( 'Staff Calendar', 'yatoon-booking-system' ); ?></h1>
	<div class="yc-settings-bar">
		<div><h3><?php esc_html_e( 'Timezone', 'yatoon-booking-system' ); ?></h3><div class="yc-tz-row"><span><?php echo esc_html( $_yc_tz_name ); ?></span><span class="description"><?php echo esc_html( ! empty( $calendar_location_id ) ? __( 'Uses the selected location timezone.', 'yatoon-booking-system' ) : __( 'Uses the WordPress site timezone.', 'yatoon-booking-system' ) ); ?></span></div></div>
		<div><h3><?php esc_html_e( 'Show Staff Columns', 'yatoon-booking-system' ); ?></h3><div class="yc-staff-filters"><?php foreach ( $_yc_all_staff as $filter_staff ) : ?><label><input type="checkbox" class="yc-staff-toggle" data-staff-id="<?php echo intval( $filter_staff->id ); ?>" <?php checked( ! in_array( (int) $filter_staff->id, $_yc_hidden_ids, true ) ); ?>><?php echo esc_html( $filter_staff->name ); ?></label><?php endforeach; ?></div></div>
	</div>
	<div class="yc-toolbar">
		<div class="yc-date-nav"><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-calendar&date=' . $prev_date . $yc_location_query ) ); ?>"><?php esc_html_e( '&larr; Prev', 'yatoon-booking-system' ); ?></a><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-calendar&date=' . $today_date . $yc_location_query ) ); ?>"><?php esc_html_e( 'Today', 'yatoon-booking-system' ); ?></a><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-calendar&date=' . $next_date . $yc_location_query ) ); ?>"><?php esc_html_e( 'Next &rarr;', 'yatoon-booking-system' ); ?></a><form method="get" class="yc-date-form"><input type="hidden" name="page" value="yatoon-calendar"><?php if ( ! empty( $calendar_locations ) ) : ?><label><span class="screen-reader-text"><?php esc_html_e( 'Location', 'yatoon-booking-system' ); ?></span><select name="location_id" onchange="this.form.submit()"><?php foreach ( $calendar_locations as $location ) : ?><option value="<?php echo esc_attr( $location->id ); ?>" <?php selected( $calendar_location_id, $location->id ); ?>><?php echo esc_html( $location->name ); ?></option><?php endforeach; ?></select></label><?php endif; ?><input type="date" name="date" value="<?php echo esc_attr( $date ); ?>"><button type="submit" class="button"><?php esc_html_e( 'Go', 'yatoon-booking-system' ); ?></button></form></div>
		<div class="yc-date-title"><?php echo esc_html( date_i18n( 'D, M j, Y', $date_ts ) ); ?></div>
		<div class="yc-stats"><div class="yc-stat"><strong><?php echo intval( array_sum( array_map( static function ( $group ) { return count( $group['bookings'] ); }, $by_staff ) ) ); ?></strong><span><?php esc_html_e( 'Bookings', 'yatoon-booking-system' ); ?></span></div><div class="yc-stat"><strong><?php echo esc_html( $yc_money( $total_revenue ) ); ?></strong><span><?php esc_html_e( 'Scheduled', 'yatoon-booking-system' ); ?></span></div><div class="yc-stat"><strong><?php echo intval( $unpaid_count ); ?></strong><span><?php esc_html_e( 'Unpaid', 'yatoon-booking-system' ); ?></span></div></div>
	</div>
	<?php if ( ! $_yc_can_reschedule ) : ?><div class="notice notice-info inline yc-external-mode-notice"><p><?php echo esc_html( sprintf( /* translators: %s:  yc platform. */ __( '%s appointments are read-only here. Move them in the source calendar, then sync.', 'yatoon-booking-system' ), ucfirst( $_yc_platform ) ) ); ?></p></div><?php endif; ?>

	<div class="yc-mobile-staff-tabs" aria-label="<?php echo esc_attr__( 'Choose employee', 'yatoon-booking-system' ); ?>">
		<button type="button" data-yc-view="list"><span><?php esc_html_e( 'All', 'yatoon-booking-system' ); ?></span><b><?php echo intval( array_sum( array_map( static function ( $group ) { return count( $group['bookings'] ); }, $by_staff ) ) ); ?></b></button>
		<?php $mobile_index = 0; foreach ( $by_staff as $group ) : ?><button type="button" data-calendar-staff-target="<?php echo intval( $group['staff']->id ); ?>" class="<?php echo 0 === $mobile_index ? 'is-active' : ''; ?>"><span><?php echo esc_html( $group['staff']->name ); ?></span><b><?php echo count( $group['bookings'] ); ?></b></button><?php ++$mobile_index; endforeach; ?>
	</div>

	<?php
	// 4.11.0: one list of every appointment for the day, grouped by staff or by time.
	$yc_status_labels = array(
		'pending'     => __( 'Pending', 'yatoon-booking-system' ),
		'confirmed'   => __( 'Confirmed', 'yatoon-booking-system' ),
		'arrived'     => __( 'Checked in', 'yatoon-booking-system' ),
		'in_progress' => __( 'In service', 'yatoon-booking-system' ),
		'completed'   => __( 'Completed', 'yatoon-booking-system' ),
		'no_show'     => __( 'No-show', 'yatoon-booking-system' ),
		'cancelled'   => __( 'Cancelled', 'yatoon-booking-system' ),
	);
	$yc_agenda_all = array();
	foreach ( $by_staff as $agenda_group ) {
		foreach ( $agenda_group['bookings'] as $agenda_booking ) {
			$yc_agenda_all[] = array( 'booking' => $agenda_booking, 'staff' => (string) $agenda_group['staff']->name );
		}
	}
	$yc_agenda_total = count( $yc_agenda_all );
	$yc_agenda_sort  = static function ( $a, $b ) { return strcmp( (string) $a->start_time, (string) $b->start_time ) ?: ( (int) $a->id <=> (int) $b->id ); };
	$yc_agenda_row = static function ( $agenda_booking, $staff_name, $show_staff ) use ( $yc_format_time, $yc_booking_price, $yc_status_labels ) {
		$status   = $agenda_booking->status ?: 'pending';
		$services = array();
		foreach ( ( ! empty( $agenda_booking->_calendar_rows ) ? $agenda_booking->_calendar_rows : array( $agenda_booking ) ) as $agenda_row ) {
			$services[] = $agenda_row->service_name ?: __( 'Service', 'yatoon-booking-system' );
		}
		$phone = (string) ( $agenda_booking->customer_phone ?? '' );
		$pay_state = (string) ( $agenda_booking->payment_status ?? 'unpaid' );
		$paid      = 0 === strpos( $pay_state, 'paid' ) || 'deposit_paid' === $pay_state;
		echo '<tr class="yc-agenda-row yc-status-' . esc_attr( $status ) . '">';
		echo '<td class="yc-agenda-time">' . esc_html( $yc_format_time( $agenda_booking->start_time ) . ' – ' . $yc_format_time( $agenda_booking->end_time ) ) . '</td>';
		echo '<td><strong>' . esc_html( $agenda_booking->customer_name ) . '</strong>';
		if ( ! empty( $agenda_booking->is_new_client ) ) { echo ' <span class="yc-badge-new">' . esc_html__( 'New', 'yatoon-booking-system' ) . '</span>'; }
		if ( '' !== $phone ) { echo '<br><a href="tel:' . esc_attr( preg_replace( '/[^0-9+]/', '', $phone ) ) . '">' . esc_html( $phone ) . '</a>'; }
		echo '</td>';
		echo '<td>' . esc_html( implode( ' + ', array_unique( $services ) ) ) . '</td>';
		if ( $show_staff ) { echo '<td>' . esc_html( $staff_name ) . '</td>'; }
		echo '<td><span class="yc-agenda-status">' . esc_html( $yc_status_labels[ $status ] ?? ucfirst( str_replace( '_', ' ', $status ) ) ) . '</span></td>';
		echo '<td class="yc-agenda-pay">' . esc_html( $yc_booking_price( $agenda_booking ) ) . ' · ' . ( $paid ? esc_html__( 'Paid', 'yatoon-booking-system' ) : ( 'refunded' === $pay_state ? esc_html__( 'Refunded', 'yatoon-booking-system' ) : esc_html__( 'Unpaid', 'yatoon-booking-system' ) ) ) . '</td>';
		echo '<td class="yc-agenda-actions no-print">';
		echo '<button type="button" class="button button-small yc-view-details" data-booking-id="' . intval( $agenda_booking->id ) . '">' . esc_html__( 'Details', 'yatoon-booking-system' ) . '</button>';
		echo '</td></tr>';
	};
	$yc_agenda_head = static function ( $show_staff ) {
		echo '<thead><tr><th>' . esc_html__( 'Time', 'yatoon-booking-system' ) . '</th><th>' . esc_html__( 'Client', 'yatoon-booking-system' ) . '</th><th>' . esc_html__( 'Service', 'yatoon-booking-system' ) . '</th>';
		if ( $show_staff ) { echo '<th>' . esc_html__( 'Staff', 'yatoon-booking-system' ) . '</th>'; }
		echo '<th>' . esc_html__( 'Status', 'yatoon-booking-system' ) . '</th><th>' . esc_html__( 'Total', 'yatoon-booking-system' ) . '</th><th class="no-print"></th></tr></thead>';
	};
	?>
	<div class="yc-view-switch no-print" role="group" aria-label="<?php echo esc_attr__( 'Calendar view', 'yatoon-booking-system' ); ?>">
		<button type="button" class="button" data-yc-view="grid" aria-pressed="true"><?php esc_html_e( 'Time grid', 'yatoon-booking-system' ); ?></button>
		<button type="button" class="button" data-yc-view="list" aria-pressed="false"><?php echo esc_html( sprintf( /* translators: %d: number of appointments. */ __( 'All appointments (%d)', 'yatoon-booking-system' ), $yc_agenda_total ) ); ?></button>
		<button type="button" class="button" id="yc-agenda-print" hidden><?php esc_html_e( 'Print list', 'yatoon-booking-system' ); ?></button>
	</div>
	<section id="yc-agenda" class="yc-agenda" hidden aria-label="<?php echo esc_attr__( 'All appointments for the day', 'yatoon-booking-system' ); ?>">
		<h2 class="yc-agenda-title"><?php echo esc_html( date_i18n( 'l, M j, Y', $date_ts ) ); ?></h2>
		<?php if ( 0 === $yc_agenda_total ) : ?>
			<p class="yc-agenda-empty"><?php esc_html_e( 'No appointments on this day.', 'yatoon-booking-system' ); ?></p>
		<?php else : ?>
			<div class="yc-agenda-sort no-print" role="group" aria-label="<?php echo esc_attr__( 'Group list by', 'yatoon-booking-system' ); ?>">
				<button type="button" class="button button-primary" data-yc-agenda-sort="staff"><?php esc_html_e( 'By staff', 'yatoon-booking-system' ); ?></button>
				<button type="button" class="button" data-yc-agenda-sort="time"><?php esc_html_e( 'By time', 'yatoon-booking-system' ); ?></button>
			</div>
			<div data-yc-agenda="staff">
				<?php
				$yc_agenda_idle = array();
				foreach ( $by_staff as $agenda_group ) :
					$agenda_rows = $agenda_group['bookings'];
					if ( ! $agenda_rows ) { $yc_agenda_idle[] = (string) $agenda_group['staff']->name; continue; }
					usort( $agenda_rows, $yc_agenda_sort );
					?>
					<h3 class="yc-agenda-staff"><?php echo esc_html( $agenda_group['staff']->name ); ?> <span><?php echo esc_html( sprintf( /* translators: %d: bookings. */ _n( '%d appt', '%d appts', count( $agenda_rows ), 'yatoon-booking-system' ), count( $agenda_rows ) ) ); ?></span></h3>
					<div class="yc-agenda-scroll"><table class="widefat striped yc-agenda-table"><?php $yc_agenda_head( false ); ?><tbody><?php foreach ( $agenda_rows as $agenda_booking ) { $yc_agenda_row( $agenda_booking, (string) $agenda_group['staff']->name, false ); } ?></tbody></table></div>
				<?php endforeach; ?>
				<?php if ( $yc_agenda_idle ) : ?><p class="yc-agenda-idle"><?php echo esc_html( sprintf( /* translators: %s: staff names. */ __( 'No appointments: %s', 'yatoon-booking-system' ), implode( ', ', $yc_agenda_idle ) ) ); ?></p><?php endif; ?>
			</div>
			<div data-yc-agenda="time" hidden>
				<?php usort( $yc_agenda_all, static function ( $a, $b ) use ( $yc_agenda_sort ) { return $yc_agenda_sort( $a['booking'], $b['booking'] ) ?: strcmp( $a['staff'], $b['staff'] ); } ); ?>
				<div class="yc-agenda-scroll"><table class="widefat striped yc-agenda-table"><?php $yc_agenda_head( true ); ?><tbody><?php foreach ( $yc_agenda_all as $agenda_item ) { $yc_agenda_row( $agenda_item['booking'], $agenda_item['staff'], true ); } ?></tbody></table></div>
			</div>
		<?php endif; ?>
	</section>
	<style>
		.yc-view-switch{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0}
		.yc-view-switch .button[aria-pressed="true"]{background:#1d2327;border-color:#1d2327;color:#fff}
		.yc-agenda{background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:16px;margin:0 0 16px}
		.yc-agenda-title{margin:0 0 10px;font-size:18px}
		.yc-agenda-sort{display:flex;gap:8px;margin:0 0 12px}
		.yc-agenda-staff{display:flex;align-items:baseline;gap:8px;margin:18px 0 6px;font-size:15px}
		.yc-agenda-staff span{font-weight:400;font-size:12px;color:#646970}
		.yc-agenda-scroll{overflow-x:auto}
		.yc-agenda-table td,.yc-agenda-table th{vertical-align:top;text-align:start}
		.yc-agenda-time{white-space:nowrap;font-weight:600}
		.yc-agenda-pay{white-space:nowrap}
		.yc-agenda-row.yc-status-cancelled,.yc-agenda-row.yc-status-no_show{opacity:.55}
		.yc-agenda-idle,.yc-agenda-empty{color:#646970;margin:12px 0 0}
		body.yc-list-view .yc-time-grid,body.yc-list-view .yc-mobile-staff-tabs{display:none!important}
		@media (max-width:782px){.yc-mobile-staff-tabs [data-yc-view="list"]{display:inline-flex}.yc-agenda{padding:10px}}
		@media (min-width:783px){.yc-mobile-staff-tabs [data-yc-view="list"]{display:none}}
		@media print{
			body.yc-list-view #wpadminbar,body.yc-list-view #adminmenumain,body.yc-list-view #wpfooter,body.yc-list-view .yc-settings-bar,body.yc-list-view .yc-toolbar,body.yc-list-view .no-print,body.yc-list-view .notice{display:none!important}
			body.yc-list-view #wpcontent,body.yc-list-view #wpbody-content{margin:0!important;padding:0!important}
			body.yc-list-view .yc-agenda{border:0;padding:0}
			body.yc-list-view .yc-agenda-staff{break-after:avoid}
			body.yc-list-view .yc-agenda-table tr{break-inside:avoid}
		}
	</style>
	<?php
	wp_print_inline_script_tag(
		'(function(){var body=document.body,agenda=document.getElementById("yc-agenda"),KEY="yatoonCalendarListView",SORT="yatoonCalendarListSort";if(!agenda){return;}'
		. 'function store(k,v){try{window.localStorage.setItem(k,v);}catch(e){}}function load(k){try{return window.localStorage.getItem(k);}catch(e){return null;}}'
		. 'function setView(v){var list=v==="list";agenda.hidden=!list;body.classList.toggle("yc-list-view",list);document.querySelectorAll(".yc-view-switch [data-yc-view]").forEach(function(b){b.setAttribute("aria-pressed",b.getAttribute("data-yc-view")===v?"true":"false");});var pb=document.getElementById("yc-agenda-print");if(pb){pb.hidden=!list;}store(KEY,v);}'
		. 'function setSort(m){agenda.querySelectorAll("[data-yc-agenda]").forEach(function(el){el.hidden=el.getAttribute("data-yc-agenda")!==m;});agenda.querySelectorAll("[data-yc-agenda-sort]").forEach(function(b){b.classList.toggle("button-primary",b.getAttribute("data-yc-agenda-sort")===m);});store(SORT,m);}'
		. 'document.addEventListener("click",function(e){var v=e.target.closest("[data-yc-view]");if(v){setView(v.getAttribute("data-yc-view"));return;}var s=e.target.closest("[data-yc-agenda-sort]");if(s){setSort(s.getAttribute("data-yc-agenda-sort"));return;}if(e.target.closest("#yc-agenda-print")){window.print();}});'
		. 'setSort(load(SORT)==="time"?"time":"staff");setView(load(KEY)==="list"?"list":"grid");})();'
	);
	?>

	<div class="yc-time-grid" data-axis-start="<?php echo intval( $axis_min ); ?>" data-axis-end="<?php echo intval( $axis_max ); ?>" data-pixels-per-minute="<?php echo esc_attr( $pixels_per_minute ); ?>" data-mobile-staff="<?php echo esc_attr( $first_staff ); ?>" style="--yc-staff-count:<?php echo intval( $staff_count ); ?>;--yc-grid-height:<?php echo esc_attr( $grid_height ); ?>px;--yc-ppm:<?php echo esc_attr( $pixels_per_minute ); ?>;">
		<div class="yc-time-grid-scroller" tabindex="0" aria-label="<?php echo esc_attr__( 'Daily staff time grid', 'yatoon-booking-system' ); ?>"><div class="yc-time-grid-content">
			<div class="yc-grid-head"><div class="yc-axis-corner"><span><?php esc_html_e( 'Time', 'yatoon-booking-system' ); ?></span></div><div class="yc-staff-head-grid">
				<?php $head_index = 0; foreach ( $by_staff as $group ) : $staff_id = (int) $group['staff']->id; ?>
					<div class="yc-staff-head<?php echo 0 === $head_index ? ' is-mobile-active' : ''; ?>" data-staff-id="<?php echo intval( $staff_id ); ?>">
						<div class="yc-col-head"><div><h2><?php echo esc_html( $group['staff']->name ); ?></h2><span class="yc-count"><?php echo esc_html( sprintf( /* translators: %d: bookings. */ _n( '%d appt', '%d appts', count( $group['bookings'] ), 'yatoon-booking-system' ), count( $group['bookings'] ) ) ); ?></span></div><?php if ( $staff_id > 0 ) : ?><button type="button" class="button button-small yc-break-toggle" aria-expanded="false"><?php esc_html_e( 'Add break', 'yatoon-booking-system' ); ?></button><?php endif; ?></div>
						<?php if ( $staff_id > 0 ) : ?><div class="yc-break-panel" aria-live="polite"><div class="yc-break-fields"><label><?php esc_html_e( 'Start', 'yatoon-booking-system' ); ?><input type="time" class="yc-break-start" value="12:00"></label><label><?php esc_html_e( 'End', 'yatoon-booking-system' ); ?><input type="time" class="yc-break-end" value="12:30"></label><label class="yc-break-reason-label"><?php esc_html_e( 'Reason', 'yatoon-booking-system' ); ?><input type="text" class="yc-break-reason" maxlength="100" placeholder="<?php echo esc_attr__( 'Lunch, errand, meeting…', 'yatoon-booking-system' ); ?>"></label><button type="button" class="button button-primary yc-break-save"><?php esc_html_e( 'Block this time', 'yatoon-booking-system' ); ?></button></div><div class="yc-break-message"></div>
						<?php foreach ( (array) ( $calendar_time_off[ $staff_id ] ?? array() ) as $time_off ) : ?><div class="yc-break-list-item"><span><?php echo esc_html( $time_off['is_all_day'] ? __( 'Unavailable all day', 'yatoon-booking-system' ) : $time_off['start']->format( 'g:i A' ) . ' – ' . $time_off['end']->format( 'g:i A' ) ); ?><?php if ( '' !== $time_off['reason'] ) : ?><small><?php echo esc_html( $time_off['reason'] ); ?></small><?php endif; ?></span><?php if ( $can_manage_staff ) : ?><button type="button" class="button-link-delete yc-break-delete" data-break-key="<?php echo esc_attr( $time_off['key'] ); ?>"><?php esc_html_e( 'Remove', 'yatoon-booking-system' ); ?></button><?php endif; ?></div><?php endforeach; ?></div><?php endif; ?>
					</div>
				<?php ++$head_index; endforeach; ?>
			</div></div>

			<div class="yc-grid-body"><div class="yc-time-axis" style="height:<?php echo esc_attr( $grid_height ); ?>px;">
				<?php for ( $tick = $axis_min; $tick <= $axis_max; $tick += 30 ) : $tick_top = ( $tick - $axis_min ) * $pixels_per_minute; $tick_stamp = $_yc_day->getTimestamp() + ( $tick * 60 ); ?><time class="yc-time-tick<?php echo 0 === $tick % 60 ? ' is-hour' : ''; ?>" style="top:<?php echo esc_attr( $tick_top ); ?>px" datetime="<?php echo esc_attr( wp_date( 'c', $tick_stamp, $_yc_tz ) ); ?>"><?php echo 0 === $tick % 60 ? esc_html( $yc_axis_label( $tick ) ) : ''; ?></time><?php endfor; ?>
			</div><div class="yc-staff-grid" style="height:<?php echo esc_attr( $grid_height ); ?>px;">
				<?php $column_index = 0; foreach ( $by_staff as $group ) : $staff_id = (int) $group['staff']->id; $layout_items = $yc_layout_bookings( $group['bookings'] ); ?>
					<section class="yc-col<?php echo 0 === $column_index ? ' is-mobile-active' : ''; ?>" data-staff-id="<?php echo intval( $staff_id ); ?>" data-staff-name="<?php echo esc_attr( $group['staff']->name ); ?>"><div class="yc-col-body" style="height:<?php echo esc_attr( $grid_height ); ?>px;">
						<?php
						$background_blocks = array();
						if ( ! $day_open || $close_min <= $open_min ) {
							$background_blocks[] = array( $axis_min, $axis_max, __( 'Closed', 'yatoon-booking-system' ), 'yc-closed-block' );
						} else {
							$cursor = $axis_min;
							foreach ( $calendar_day_segments as $segment ) {
								$segment_start = max( $axis_min, $yc_day_minutes( $segment['start'] ) );
								$segment_end   = min( $axis_max, $yc_day_minutes( $segment['end'] ) );
								if ( $segment_start > $cursor ) {
									$background_blocks[] = array( $cursor, $segment_start, __( 'Unavailable', 'yatoon-booking-system' ), 'yc-unavailable-block' );
								}
								$cursor = max( $cursor, $segment_end );
							}
							if ( $cursor < $axis_max ) {
								$background_blocks[] = array( $cursor, $axis_max, __( 'Unavailable', 'yatoon-booking-system' ), 'yc-unavailable-block' );
							}
						}
						foreach ( $background_blocks as $background ) : if ( $background[1] <= $background[0] ) { continue; } $block_top = ( $background[0] - $axis_min ) * $pixels_per_minute; $block_height = ( $background[1] - $background[0] ) * $pixels_per_minute; ?><div class="yc-background-block <?php echo esc_attr( $background[3] ); ?>" style="top:<?php echo esc_attr( $block_top ); ?>px;height:<?php echo esc_attr( $block_height ); ?>px"><span><?php echo esc_html( $background[2] ); ?></span></div><?php endforeach; ?>
						<?php foreach ( (array) ( $calendar_time_off[ $staff_id ] ?? array() ) as $time_off ) : $block_start = ! empty( $time_off['is_all_day'] ) ? $axis_min : max( $axis_min, $yc_day_minutes( $time_off['start'] ) ); $block_end = ! empty( $time_off['is_all_day'] ) ? $axis_max : min( $axis_max, $yc_day_minutes( $time_off['end'] ) ); if ( $block_end <= $block_start ) { continue; } ?><div class="yc-time-off-block" style="top:<?php echo esc_attr( ( $block_start - $axis_min ) * $pixels_per_minute ); ?>px;height:<?php echo esc_attr( ( $block_end - $block_start ) * $pixels_per_minute ); ?>px" title="<?php echo esc_attr( $time_off['reason'] ?: __( 'Staff unavailable', 'yatoon-booking-system' ) ); ?>"><span><?php echo esc_html( ! empty( $time_off['is_all_day'] ) ? __( 'Unavailable all day', 'yatoon-booking-system' ) : ( $time_off['reason'] ?: __( 'Break / unavailable', 'yatoon-booking-system' ) ) ); ?></span></div><?php endforeach; ?>
						<?php foreach ( (array) ( $yc_walkin_holds[ $staff_id ] ?? array() ) as $yc_hold ) : $hold_start = max( $axis_min, $yc_day_minutes( $yc_hold['from'] ) ); $hold_end = min( $axis_max, $yc_day_minutes( $yc_hold['to'] ) ); if ( $hold_end <= $hold_start ) { continue; } ?><div class="yc-walkin-hold-block" style="top:<?php echo esc_attr( ( $hold_start - $axis_min ) * $pixels_per_minute ); ?>px;height:<?php echo esc_attr( ( $hold_end - $hold_start ) * $pixels_per_minute ); ?>px" title="<?php echo esc_attr( sprintf( /* translators: 1: customer name, 2: start time, 3: end time. */ __( 'Time held for %1$s, %2$s to %3$s', 'yatoon-booking-system' ), $yc_hold['name'], $yc_format_time( $yc_hold['from']->format( 'Y-m-d H:i:s' ) ), $yc_format_time( $yc_hold['to']->format( 'Y-m-d H:i:s' ) ) ) ); ?>"><a class="yc-walkin-hold-link" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-walkins' ) ); ?>" title="<?php echo esc_attr__( 'Open Walk-ins & turns to change or remove this hold', 'yatoon-booking-system' ); ?>"><?php esc_html_e( 'Holding for a walk-in', 'yatoon-booking-system' ); ?></a><strong><?php echo esc_html( $yc_hold['name'] ); ?></strong></div><?php endforeach; ?>
						<?php if ( empty( $layout_items ) ) : ?><div class="yc-empty"><?php esc_html_e( 'No bookings', 'yatoon-booking-system' ); ?></div><?php endif; ?>
						<?php foreach ( $layout_items as $item ) : $booking = $item['booking']; $card_height = ( $item['visible_end'] - $item['visible_start'] ) * $pixels_per_minute; $card_top = ( $item['visible_start'] - $axis_min ) * $pixels_per_minute; $card_label = sprintf( '%1$s–%2$s, %3$s, %4$s', $yc_format_time( $booking->start_time ), $yc_format_time( $booking->end_time ), $booking->service_name ?: __( 'Service', 'yatoon-booking-system' ), $booking->customer_name ); $is_grouped_booking = ! empty( $booking->group_booking_id ) || ! empty( $booking->_calendar_rows ); $move_scope_key = absint( $booking->service_id ) . ':' . absint( $booking->location_id ?? 0 ); $reschedule_staff_options = $_yc_reschedule_staff_by_scope[ $move_scope_key ] ?? array(); $can_move_booking = $_yc_can_reschedule && ! $is_grouped_booking && ! empty( $reschedule_staff_options ); ?>
							<article class="yc-card yc-status-<?php echo esc_attr( $booking->status ?: 'pending' ); ?><?php echo ! empty( $booking->design_image_url ) ? ' yc-has-design' : ''; ?><?php echo $card_height < 44 ? ' is-short' : ''; ?><?php echo $card_height < 16 ? ' is-tiny' : ''; ?><?php echo $is_grouped_booking ? ' is-grouped' : ''; ?><?php echo ! empty( $booking->is_new_client ) ? ' yc-new-client' : ''; ?><?php echo ! empty( $booking->service_color ) ? ' yc-has-service-color' : ''; ?>" draggable="<?php echo $can_move_booking ? 'true' : 'false'; ?>" tabindex="0" aria-label="<?php echo esc_attr( $card_label ); ?>" title="<?php echo esc_attr( $card_label ); ?>" data-booking-id="<?php echo intval( $booking->id ); ?>" data-service-id="<?php echo intval( $booking->service_id ); ?>" data-staff-id="<?php echo intval( $booking->staff_id ); ?>" data-start-time="<?php echo esc_attr( $booking->start_time ); ?>" style="--yc-card-top:<?php echo esc_attr( $card_top ); ?>px;--yc-card-height:<?php echo esc_attr( $card_height ); ?>px;--yc-lane:<?php echo intval( $item['lane'] ); ?>;--yc-lanes:<?php echo intval( $item['lane_count'] ); ?>;<?php echo ! empty( $booking->service_color ) ? '--yc-service-color:' . esc_attr( $booking->service_color ) . ';' : ''; ?>">
								<div class="yc-card-summary"><div class="yc-time"><?php echo esc_html( $yc_format_time( $booking->start_time ) . ' – ' . $yc_format_time( $booking->end_time ) ); ?></div><div class="yc-service"><?php echo esc_html( $booking->service_name ?: __( 'Service', 'yatoon-booking-system' ) ); ?></div><div class="yc-client"><strong><?php echo esc_html( $booking->customer_name ); ?></strong><?php if ( ! empty( $booking->is_new_client ) ) : ?> <span class="yc-badge-new" title="<?php echo esc_attr__( 'First visit', 'yatoon-booking-system' ); ?>"><?php esc_html_e( 'New', 'yatoon-booking-system' ); ?></span><?php endif; ?></div></div><button type="button" class="yc-card-menu" aria-expanded="false" aria-label="<?php echo esc_attr__( 'Appointment actions', 'yatoon-booking-system' ); ?>"><span aria-hidden="true">•••</span></button>
								<div class="yc-card-popover"><div class="yc-popover-title"><strong><?php echo esc_html( $booking->service_name ?: __( 'Service', 'yatoon-booking-system' ) ); ?></strong><span><?php echo esc_html( $yc_booking_price( $booking ) ); ?></span></div><div class="yc-popover-client"><?php echo esc_html( $booking->customer_name ); ?> · <?php echo esc_html( $booking->customer_phone ?: $booking->customer_email ); ?><?php if ( ! empty( $booking->is_new_client ) ) : ?> <span class="yc-badge-new"><?php esc_html_e( 'New client', 'yatoon-booking-system' ); ?></span><?php endif; ?></div>
								<div class="yc-popover-time"><?php echo esc_html( $yc_format_time( $booking->start_time ) . ' – ' . $yc_format_time( $booking->end_time ) ); ?></div><div class="yc-preview-details"><?php $yatoon_detail_booking = $booking; include SBS_PLUGIN_DIR . 'admin/views/partials/booking-detail-button.php'; ?></div></div>
								<div class="yc-detail-source" hidden><div class="yc-controls">
                                    <?php foreach (($booking->_calendar_rows ?? array($booking)) as $action_booking) : ?>
                                    <?php if (!empty($booking->_calendar_rows)) : ?><div class="yc-component-actions"><strong><?php echo esc_html($action_booking->service_name); ?></strong><small><?php echo esc_html($yc_format_time($action_booking->start_time) . ' – ' . $yc_format_time($action_booking->end_time)); ?></small><?php endif; ?>
                                    <select class="yc-status-select" data-booking-id="<?php echo intval( $action_booking->id ); ?>" aria-label="<?php echo esc_attr__( 'Appointment status', 'yatoon-booking-system' ); ?>"><?php foreach ( $status_options as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $action_booking->status ?: 'pending', $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select><select class="yc-payment-select" data-booking-id="<?php echo intval( $action_booking->id ); ?>" aria-label="<?php echo esc_attr__( 'Payment status', 'yatoon-booking-system' ); ?>"><?php foreach ( $payment_options as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $action_booking->payment_status ?: 'unpaid', $value ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select>
								<?php if ( ! empty( $calendar_resource_usage[ (int) $action_booking->id ] ) ) : ?><div class="yc-resource-list" aria-label="<?php echo esc_attr__( 'Shared resources', 'yatoon-booking-system' ); ?>"><?php foreach ( $calendar_resource_usage[ (int) $action_booking->id ] as $resource_usage ) : ?><span class="yc-resource-badge<?php echo $resource_usage['over'] ? ' is-over' : ( $resource_usage['full'] ? ' is-full' : '' ); ?>"><?php echo esc_html( sprintf( '%1$s · %2$d/%3$d', $resource_usage['name'], $resource_usage['used'], $resource_usage['capacity'] ) ); ?></span><?php endforeach; ?></div><?php endif; ?>
								<?php if ( $is_square_mode && $square_no_show_enabled ) : ?><div class="yc-no-show-tools"><div class="yc-no-show-note"><?php echo esc_html( sprintf( /* translators: %s: square no show amount. */ __( 'Square no-show fee: %s. Charge in Square, then record the result.', 'yatoon-booking-system' ), yatoon_money( $square_no_show_amount ) ) ); ?></div><?php if ( $square_app_url ) : ?><a class="button" href="<?php echo esc_url( $square_app_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Square App', 'yatoon-booking-system' ); ?></a><?php endif; ?><?php if ( $square_checkout_url ) : ?><a class="button" href="<?php echo esc_url( $square_checkout_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Square Checkout', 'yatoon-booking-system' ); ?></a><?php endif; ?><button type="button" class="button yc-no-show-fee" data-booking-id="<?php echo intval( $action_booking->id ); ?>" data-status="no_show_fee_charged"><?php esc_html_e( 'Mark Fee Charged', 'yatoon-booking-system' ); ?></button><button type="button" class="button yc-no-show-fee" data-booking-id="<?php echo intval( $action_booking->id ); ?>" data-status="no_show_fee_waived"><?php esc_html_e( 'Waive Fee', 'yatoon-booking-system' ); ?></button></div><?php endif; ?>
                                    <?php if (!empty($booking->_calendar_rows)) : ?></div><?php endif; ?>
                                    <?php endforeach; ?>
								<?php if ( $can_move_booking ) : ?><button type="button" class="button yc-reschedule-toggle" aria-expanded="false"><?php esc_html_e( 'Move / Reschedule', 'yatoon-booking-system' ); ?></button><div class="yc-reschedule-panel" aria-live="polite"><div class="yc-reschedule-row"><label><?php esc_html_e( 'Employee', 'yatoon-booking-system' ); ?><select class="yc-reschedule-staff"><?php foreach ( $reschedule_staff_options as $reschedule_staff ) : ?><option value="<?php echo intval( $reschedule_staff->id ); ?>" <?php selected( (int) $booking->staff_id, (int) $reschedule_staff->id ); ?>><?php echo esc_html( $reschedule_staff->name ); ?></option><?php endforeach; ?></select></label><label><?php esc_html_e( 'New date', 'yatoon-booking-system' ); ?><input type="date" class="yc-reschedule-date" value="<?php echo esc_attr( $date ); ?>"></label></div><div class="yc-slot-list"><span class="description"><?php esc_html_e( 'Choose a date to load available times.', 'yatoon-booking-system' ); ?></span></div><div class="yc-reschedule-actions"><span class="description"><?php esc_html_e( 'The server rechecks availability before saving.', 'yatoon-booking-system' ); ?></span><button type="button" class="button button-primary yc-reschedule-save" disabled><?php esc_html_e( 'Save move', 'yatoon-booking-system' ); ?></button></div><div class="yc-reschedule-msg"></div></div><?php elseif ( $is_grouped_booking ) : ?><p class="description yc-grouped-booking-note"><?php esc_html_e( 'Grouped appointments must be moved as one visit.', 'yatoon-booking-system' ); ?></p><?php endif; ?>
</div></div>
							</article>
						<?php endforeach; ?>
					</div></section>
				<?php ++$column_index; endforeach; ?>
				<div class="yc-drop-indicator" aria-hidden="true"><span></span></div><div class="yc-current-time-line" aria-hidden="true"><span><?php esc_html_e( 'Now', 'yatoon-booking-system' ); ?></span></div>
			</div></div>
		</div></div>
	</div>
</div>

<div id="yc-detail-overlay" class="yc-detail-overlay" aria-hidden="true"><div class="yc-detail-modal" role="dialog" aria-modal="true" aria-labelledby="yc-detail-heading"><button type="button" class="yc-detail-close" id="yc-detail-close" aria-label="<?php echo esc_attr__( 'Close', 'yatoon-booking-system' ); ?>"><?php esc_html_e( '&times;', 'yatoon-booking-system' ); ?></button><div id="yc-detail-body" class="yc-detail-body"></div></div></div>

<?php
$_yc_detail_map = array();
foreach ( (array) $bookings as $_yc_booking ) {
	$_yc_detail_map[ (int) $_yc_booking->id ] = array(
		'id'                  => (int) $_yc_booking->id,
		'customer_name'       => $_yc_booking->customer_name,
		'customer_email'      => $_yc_booking->customer_email,
		'customer_phone'      => $_yc_booking->customer_phone,
		'service_name'        => $_yc_booking->service_name ?: __( 'Service', 'yatoon-booking-system' ),
		'staff_name'          => $_yc_booking->staff_name ?: __( 'N/A', 'yatoon-booking-system' ),
		'start_time'          => $yc_format_time( $_yc_booking->start_time ),
		'end_time'            => $yc_format_time( $_yc_booking->end_time ),
		'status'              => $_yc_booking->status ?: 'pending',
		'payment_status'      => $_yc_booking->payment_status ?: 'unpaid',
		'payment_note'        => $_yc_booking->payment_note,
		'price_label'         => $yc_booking_price( $_yc_booking ),
		'notes'               => $_yc_booking->notes,
		'design_image_url'    => $_yc_booking->design_image_url,
		'consent_accepted'    => ! empty( $_yc_booking->consent_accepted ),
		'policy_acknowledged' => ! empty( $_yc_booking->policy_acknowledged ),
	);
}
wp_localize_script( 'yatoon-admin-calendar', 'yatoonCalendarData', array(
	'bookings'      => (object) $_yc_detail_map,
	'nonce'         => $nonce,
	'dateBaseUrl'   => admin_url( 'admin.php?page=yatoon-calendar&date=' ),
	'locationQuery' => $yc_location_query,
	'date'          => $date,
	'timezone'      => $_yc_tz_name,
	'serverNow'     => time(),
	'dayStartEpoch' => $_yc_day->getTimestamp(),
	'dayEndEpoch'   => $_yc_day_end->getTimestamp(),
	'canReschedule' => $_yc_can_reschedule,
	'strings'       => array(
		'savingBreak'  => __( 'Saving break…', 'yatoon-booking-system' ),
		'breakSaved'   => __( 'Temporary break added.', 'yatoon-booking-system' ),
		'removeBreak'  => __( 'Remove this temporary break?', 'yatoon-booking-system' ),
		'networkError' => __( 'Network error. Please try again.', 'yatoon-booking-system' ),
		'loadingTimes' => __( 'Checking available times…', 'yatoon-booking-system' ),
		'noTimes'      => __( 'No available times.', 'yatoon-booking-system' ),
		'moveAtTime'   => /* translators: 1: date, 2: time. */ __( 'Move this booking to %1$s at %2$s?', 'yatoon-booking-system' ),
		'notAvailable' => __( 'That point is not an available start time.', 'yatoon-booking-system' ),
		'notifyTitle'  => __( 'Notify the customer about this move?', 'yatoon-booking-system' ),
		'appointment'  => __( 'Appointment', 'yatoon-booking-system' ),
		'service'      => __( 'Service', 'yatoon-booking-system' ),
		'staff'        => __( 'Staff', 'yatoon-booking-system' ),
		'time'         => __( 'Time', 'yatoon-booking-system' ),
		'status'       => __( 'Status', 'yatoon-booking-system' ),
		'payment'      => __( 'Payment', 'yatoon-booking-system' ),
		'phone'        => __( 'Phone', 'yatoon-booking-system' ),
		'email'        => __( 'Email', 'yatoon-booking-system' ),
		'consent'      => __( 'Consent', 'yatoon-booking-system' ),
		'signed'       => __( 'Signed', 'yatoon-booking-system' ),
		'policy'       => __( 'Policy', 'yatoon-booking-system' ),
		'acknowledged' => __( 'Acknowledged', 'yatoon-booking-system' ),
		'note'         => __( 'Appointment note', 'yatoon-booking-system' ),
		'design'       => __( 'Design reference', 'yatoon-booking-system' ),
		'pending'      => __( 'Pending', 'yatoon-booking-system' ),
		'confirmed'    => __( 'Confirmed', 'yatoon-booking-system' ),
		'arrived'      => __( 'Checked in', 'yatoon-booking-system' ),
        'inProgress' => __( 'In service', 'yatoon-booking-system' ),
		'completed'    => __( 'Completed', 'yatoon-booking-system' ),
		'noShow'       => __( 'No-show', 'yatoon-booking-system' ),
		'cancelled'    => __( 'Cancelled', 'yatoon-booking-system' ),
		'unpaid'       => __( 'Unpaid', 'yatoon-booking-system' ),
		'paid'         => __( 'Paid', 'yatoon-booking-system' ),
		'paidSquare'   => __( 'Paid in Square POS', 'yatoon-booking-system' ),
	),
) );
?>
