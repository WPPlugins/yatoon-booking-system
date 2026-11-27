<?php
/**
 * Vagaro booking creation after shared checkout validation.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Booking_Vagaro {

    /**
     * Create the booking on the Vagaro platform.
     *
     * Resolve the exact provider under the calendar-day lock, and persist the
     * submission before Vagaro can accept it.
     *
     * @param array $ctx              handle()'s scope at the branch point (get_defined_vars()).
     * @return void
     */
    private function create_vagaro_booking( array $ctx ) {
        if ( 'vagaro' !== $ctx['platform'] ) { return; }
        $booking_error = $ctx['booking_error'];
        if ( ! class_exists( 'YATOON_Vagaro_Attempts' ) || ! method_exists( 'YATOON_Vagaro_API', 'staff_slots' ) ) {
            $booking_error( __( 'Vagaro online booking is unavailable. Please contact the salon.', 'yatoon-booking-system' ), 'vagaro_unavailable' );
        }

        $service = $ctx['service'];
        $service_id = (int) $ctx['service_id'];
        $location_id = (int) $ctx['booking_location_id'];
        $start_dt = $ctx['start_time'];
        $gender_preference = $ctx['gender_preference'];
        $customer_name = $ctx['customer_name'];
        $customer_email = $ctx['customer_email'];
        $customer_phone = $ctx['customer_phone'];
        $notes = $ctx['notes'];
        $selected_options = $ctx['selected_options'];
        $reference = $ctx['client_reference'];
        $tip_amount = $ctx['tip_amount'];
        $consent_booking_fields = $ctx['consent_booking_fields'];
        $design_reference_fields = $ctx['design_reference_fields'] ?? array();
        $vagaro = new YATOON_Vagaro_API();

        if ( empty( $service->square_id ) ) {
            $booking_error( __( 'This service is not linked to Vagaro. Please contact us.', 'yatoon-booking-system' ), 'vagaro_service_unlinked' );
        }
        if ( empty( $ctx['client_reference_fields'] ) ) {
            $booking_error( __( 'The booking reference cannot be saved. Please contact the salon.', 'yatoon-booking-system' ), 'vagaro_reference_unavailable' );
        }
        $guards = YATOON_Vagaro_Attempts::guards( $service->square_id, $start_dt, $customer_email, $ctx['customer_phone_normalized'] ?: $customer_phone );
        $attempt_key = YATOON_Vagaro_Attempts::key( $reference );
        $uncertain = static function ( $message, $code = 'vagaro_outcome_uncertain' ) use ( $booking_error ) {
            $booking_error( $message, $code, 'contact_salon', array( 'outcome_uncertain' => true ) );
        };
        if ( YATOON_Vagaro_Attempts::pending( $attempt_key, $guards ) ) {
            $uncertain( __( 'This Vagaro appointment was already submitted. Please contact the salon before trying again.', 'yatoon-booking-system' ) );
        }

        $candidates = YATOON_Vagaro_API::candidate_staff( $service_id, $ctx['requested_staff_id'], $gender_preference, $location_id );
        $remote_start = DateTimeImmutable::createFromMutable( $start_dt )->setTimezone( YATOON_Vagaro_API::location_timezone() );
        $slots = $vagaro->staff_slots( $service->square_id, $service_id, $candidates, $remote_start->format( 'Y-m-d' ), $location_id, true, $start_dt );
        if ( is_wp_error( $slots ) ) {
            $booking_error( __( 'Vagaro availability could not be verified. Please try again shortly.', 'yatoon-booking-system' ), 'vagaro_availability_unverified', 'retry', array( 'retry_safe' => true ) );
        }
        if ( ! $slots ) {
            $booking_error( __( 'This time is no longer available. Please choose another time.', 'yatoon-booking-system' ), 'slot_unavailable', 'choose_time' );
        }
        $staff = $slots[0]['staff'];
        $end_dt = $slots[0]['end'];
        $staff_id = (int) $staff->id;
        // The creator already holds the start day. Extend the lock if the live interval spans midnight.
        $lock_tz = yatoon_timezone();
        if ( ( clone $start_dt )->setTimezone( $lock_tz )->format( 'Y-m-d' ) !== $end_dt->setTimezone( $lock_tz )->format( 'Y-m-d' ) ) {
            $window_lock = YATOON_Booking_Lock::acquire( $start_dt, $end_dt );
            if ( ! $window_lock ) {
                $booking_error( __( 'This time is being updated. Please try again.', 'yatoon-booking-system' ), 'vagaro_slot_busy', 'retry', array( 'retry_safe' => true ) );
            }
            register_shutdown_function( array( 'YATOON_Booking_Lock', 'release' ), $window_lock );
            if ( YATOON_Business_Hours::staff_has_buffered_conflict( $staff_id, $service_id, $start_dt, $end_dt )
                || YATOON_Business_Hours::has_external_busy_conflict( $staff_id, $start_dt, $end_dt ) ) {
                $booking_error( __( 'This time is no longer available. Please choose another time.', 'yatoon-booking-system' ), 'slot_unavailable', 'choose_time' );
            }
        }

        $vagaro_note = $notes;
        $option_names = array();
        foreach ( (array) ( $ctx['options'] ?? array() ) as $option ) {
            // Recheck the loaded rows before a provider write as well as in public preflight.
            if ( (int) $option->service_id !== $service_id || ! yatoon_option_available( $option ) ) {
                $booking_error( __( 'Choose a linked Vagaro service for add-ons that change the price or duration.', 'yatoon-booking-system' ), 'vagaro_addon_unavailable', 'edit_appointment' );
            }
            $option_names[] = $option->name;
        }
        if ( count( $option_names ) !== count( $selected_options ) ) {
            $booking_error( __( 'The booking options changed. Please review your selection.', 'yatoon-booking-system' ), 'vagaro_options_changed', 'edit_appointment' );
        }
        if ( $option_names ) { $vagaro_note = 'Add-ons: ' . implode( ', ', $option_names ) . "\n" . $vagaro_note; }
        // The reference remains visible in Vagaro even when the original response was lost.
        $vagaro_note = trim( 'Yatoon reference: ' . $reference . "\n" . $vagaro_note );
        if ( mb_strlen( $vagaro_note ) > 500 ) {
            $booking_error( __( 'The appointment note is too long for Vagaro. Please shorten it and try again.', 'yatoon-booking-system' ), 'vagaro_note_limit', 'edit_appointment' );
        }

        $attempt = array(
            'reference' => $reference,
            'guards'    => $guards,
            'service'   => (string) $service->square_id,
            'provider'  => (string) $staff->square_id,
            'start'     => $start_dt->getTimestamp(),
            'end'       => $end_dt->getTimestamp(),
            'gift'      => false,
            'paid'      => ! empty( $consent_booking_fields['deposit_intent_id'] ),
        );
        $vagaro_payload = array(
            'serviceId'   => $service->square_id,
            'employeeId'  => $staff->square_id,
            'startTime'   => $remote_start->format( 'Y-m-d\TH:i:s' ),
            'clientName'  => $customer_name,
            'clientEmail' => $customer_email,
            'clientPhone' => $customer_phone,
            'notes'       => $vagaro_note,
        );
        $begun = false;
        $vagaro_resp = $vagaro->create_booking( $vagaro_payload, static function ( $customer_id ) use ( &$attempt, &$begun ) {
            $attempt['created'] = time();
            $attempt['customer'] = (string) $customer_id;
            if ( ! YATOON_Vagaro_Attempts::begin( $attempt ) ) {
                return new WP_Error( 'vagaro_attempt_storage', __( 'The Vagaro booking reference could not be saved. Please contact the salon.', 'yatoon-booking-system' ) );
            }
            $begun = true;
            return true;
        } );

        if ( is_wp_error( $vagaro_resp ) ) {
            if ( in_array( $vagaro_resp->get_error_code(), array( 'vagaro_outcome_uncertain', 'vagaro_missing_appointment' ), true ) ) {
                $uncertain( __( 'Vagaro did not confirm the result. The appointment may already be booked. Please contact the salon before trying again.', 'yatoon-booking-system' ) );
            }
            if ( $begun ) {
                YATOON_Vagaro_Attempts::clear( $attempt );
            }
            $booking_error( $vagaro_resp->get_error_message(), $vagaro_resp->get_error_code(), 'edit_appointment' );
        }

        $vagaro_booking_id = (string) $vagaro_resp['id'];
        $saved_attempt = YATOON_Vagaro_Attempts::accept( $attempt, $vagaro_booking_id );
        $remote_lock = YATOON_Vagaro_Sync::appointment_lock( $vagaro_booking_id );
        if ( true !== YATOON_Booking_Lock::get_lock( $remote_lock, 5 ) ) {
            $uncertain( __( 'Vagaro accepted the appointment. The salon needs to check the local confirmation.', 'yatoon-booking-system' ), 'vagaro_local_save_failed' );
        }
        try {
            global $wpdb;
            $already_mirrored = yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_bookings WHERE square_booking_id=%s LIMIT 1", $vagaro_booking_id ) );
            $vagaro_net = max( 0, round( (float) $ctx['total_price'], 2 ) );
            $vagaro_payable = YATOON_Tax::payable_total( $vagaro_net, $service_id ) + $tip_amount;
            $local_booking_id = $already_mirrored ? false : YATOON_Change_Service_Safety::insert_booking_selection( array_merge( array(
                'square_booking_id' => $vagaro_booking_id,
                'customer_name'     => $customer_name,
                'customer_email'    => $customer_email,
                'customer_phone'    => $customer_phone,
                'service_id'        => $service_id,
                'staff_id'          => $staff_id,
                'gender_preference' => $gender_preference,
                'is_any_staff'      => empty( $ctx['requested_staff_id'] ) ? 1 : 0,
                'location_id'       => $location_id ?: null,
                'booking_timezone'  => $start_dt->getTimezone()->getName(),
                'start_time'        => $start_dt->format( 'Y-m-d H:i:s' ),
                'end_time'          => $end_dt->format( 'Y-m-d H:i:s' ),
                'status'            => YATOON_Vagaro_Sync::map_status( $vagaro_resp['bookingStatus'] ?? $ctx['initial_status'] ) ?? $ctx['initial_status'],
                'notes'             => $notes,
                'total_price'       => $vagaro_payable,
                'tip_amount'        => $tip_amount,
                'square_synced'     => 1,
            ), $ctx['client_reference_fields'], $consent_booking_fields, YATOON_Tax::booking_fields( $vagaro_net, $service_id ) ), $selected_options );
        } finally {
            YATOON_Booking_Lock::release_lock( $remote_lock );
        }
        if ( ! $local_booking_id && $already_mirrored ) {
            // Sync already stored this Vagaro appointment: it is the customer's booking.
            $local_booking_id = (int) $already_mirrored;
            if ( ! empty( $ctx['client_reference_fields'] ) ) {
                yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', array_merge( $ctx['client_reference_fields'], array(
                    'customer_name'  => $customer_name,
                    'customer_email' => $customer_email,
                    'customer_phone' => $customer_phone,
                ) ), array( 'id' => $local_booking_id ) );
            }
        }
        if ( ! $local_booking_id ) {
            if ( ! $saved_attempt && function_exists( 'yatoon_safe_log' ) ) { yatoon_safe_log( 'Vagaro accepted ' . $reference . ' but its local booking and recovery ID could not be saved.' ); }
            $uncertain( __( 'Vagaro accepted the appointment, but WordPress could not save it. Please contact the salon before trying again.', 'yatoon-booking-system' ), 'vagaro_local_save_failed' );
        }
        YATOON_Vagaro_Sync::remember_customer_id( $attempt['customer'] );
        YATOON_Vagaro_Attempts::clear( $attempt, true );

        // Generate manage token
        $manage_token = '';
        if ( class_exists( 'Yatoon_Manage_Booking' ) && $local_booking_id ) {
            $manage_token = Yatoon_Manage_Booking::create_token( $local_booking_id );
        }

        $booking_data = array(
            'booking_id'    => $local_booking_id,
            'customer_name' => $customer_name, 'customer_email' => $customer_email,
            'customer_phone'=> $customer_phone, 'service_name'   => $service->name,
            'staff_name'    => $staff ? $staff->name : '', 'start_time' => $start_dt->format('Y-m-d H:i:s'),
            'end_time'      => $end_dt->format('Y-m-d H:i:s'), 'total_price' => $vagaro_payable, 'gift_card_amount' => 0.0, 'amount_due' => max(0, round($vagaro_payable, 2)),
            'notes'         => $notes, 'manage_token'  => $manage_token,
            'selected_options' => array_values( array_map( 'absint', (array) $selected_options ) ),
        ) + $consent_booking_fields;
        if ( get_option( 'yatoon_send_confirmation_email', '1' ) === '1' && $customer_email ) {
            $this->invoke('send_confirmation_email',  $booking_data, $service, $staff );
        }
        do_action( 'yatoon_booking_created', $booking_data );

        wp_send_json_success( array(
            'booking_id'    => $local_booking_id,
            'vagaro_id'     => $vagaro_booking_id,
            'manage_token'  => $manage_token,
            'manage_url'    => $manage_token ? Yatoon_Manage_Booking::get_manage_url( $manage_token ) : '',
            'service_name'  => $service->name ?? '',
            'woocommerce_checkout_url' => class_exists('YATOON_WooCommerce') ? YATOON_WooCommerce::checkout_url($local_booking_id) : '',
            'design_attachment_id' => $design_reference_fields['design_attachment_id'] ?? 0,
            'design_image_url' => $design_reference_fields['design_image_url'] ?? '',
            'design_upload_token' => $design_reference_fields['design_upload_token'] ?? '',
            'message'       => __( 'Booking confirmed!', 'yatoon-booking-system' ),
        ) );
    }
}
