<?php
/**
 * Staff app: clock in and out, and the signed-in employee's own hours.
 *
 * @package Yatoon_Booking_System
 * @since 4.13.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait YATOON_Staff_Time_Clock {

	public static function time_clock_enabled() {
		return class_exists( 'YATOON_Attendance' ) && YATOON_Attendance::app_enabled();
	}

	public static function ajax_time_clock() {
		check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
		$staff_id = self::send_staff_auth_error();
		if ( ! self::time_clock_enabled() ) {
			wp_send_json_error( array( 'message' => __( 'Clocking in from the staff app is turned off. Ask the front desk to clock you in.', 'yatoon-booking-system' ) ) );
		}
		wp_send_json_success( YATOON_Attendance::staff_status( $staff_id ) );
	}

	public static function ajax_clock() {
		check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
		$staff_id = self::send_staff_auth_error();
		if ( ! self::time_clock_enabled() || ! class_exists( 'YATOON_Walkins' ) ) {
			wp_send_json_error( array( 'message' => __( 'Clocking in from the staff app is turned off. Ask the front desk to clock you in.', 'yatoon-booking-system' ) ) );
		}
		$op      = sanitize_key( wp_unslash( $_POST['op'] ?? '' ) );
		$current = YATOON_Attendance::current_punch( $staff_id );
		if ( 'in' === $op && $current ) {
			wp_send_json_success( array_merge( YATOON_Attendance::staff_status( $staff_id ), array( 'message' => __( 'You are already clocked in.', 'yatoon-booking-system' ) ) ) );
		}
		if ( 'out' === $op && ! $current ) {
			wp_send_json_success( array_merge( YATOON_Attendance::staff_status( $staff_id ), array( 'message' => __( 'You are not clocked in.', 'yatoon-booking-system' ) ) ) );
		}
		if ( ! in_array( $op, array( 'in', 'out' ), true ) || ! YATOON_Walkins::clock_staff( $staff_id, $op, YATOON_Walkins::home_location( $staff_id ), 'app' ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not save. Please try again.', 'yatoon-booking-system' ) ) );
		}
		$status = YATOON_Attendance::staff_status( $staff_id );
		/* translators: %s: time of day. */
		$status['message'] = 'in' === $op ? sprintf( __( 'Clocked in at %s.', 'yatoon-booking-system' ), $status['since'] ) : __( 'Clocked out.', 'yatoon-booking-system' );
		wp_send_json_success( $status );
	}

	/** Staff app: assign a waiting walk-in or take them off the list. */
	public static function ajax_walkin_action() {
		check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
		$staff_id = self::send_staff_auth_error();
		if ( ! class_exists( 'YATOON_Walkins' ) || ! method_exists( 'YATOON_Walkins', 'portal_manage' ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not save. Please try again.', 'yatoon-booking-system' ) ) );
		}
		$manage = self::staff_has_permission( $staff_id, 'view_all_schedules' ) || self::staff_has_permission( $staff_id, 'create_booking' );
		if ( ! $manage && ! self::staff_has_permission( $staff_id, 'update_status' ) ) {
			wp_send_json_error( array( 'message' => __( 'You do not have permission to perform this action.', 'yatoon-booking-system' ) ) );
		}
		$result = YATOON_Walkins::portal_manage(
			$staff_id,
			$manage,
			absint( wp_unslash( $_POST['walkin_id'] ?? 0 ) ),
			sanitize_key( wp_unslash( $_POST['op'] ?? '' ) ),
			absint( wp_unslash( $_POST['target_staff_id'] ?? 0 ) )
		);
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => $result ) );
	}
}
