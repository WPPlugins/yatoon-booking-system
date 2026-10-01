<?php
// The request is authenticated in YATOON_Booking_Creator::handle(), which runs
// check_ajax_referer( 'yatoon_frontend_nonce', 'nonce' ) as its first statement
// and only then routes into this branch. The nonce check is therefore no longer
// in the same file as these $_POST reads, which is all the sniff can see.
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
/**
 * Vagaro-platform booking creation.
 *
 * Extracted from class-yatoon-booking-creator.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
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
     * Split out of handle() in the 2026-09 maintainability pass; the moved
     * lines are unchanged. Terminal: every path answers the request, so
     * control does not come back once Vagaro is the active platform.
     *
     * @param array $ctx              handle()'s scope at the branch point (get_defined_vars()).
     * @param float $gift_card_amount By reference -- shared with the gift-card closures
     *                                handle() created with `use (&$gift_card_amount)`.
     * @return void
     */
    private function create_vagaro_booking( array $ctx, &$gift_card_amount ) {
        global $wpdb;

        // State inherited from handle(). Copied name by name, and only when
        // handle() actually holds it, so anything undefined at the call site
        // stays undefined here and isset()/empty()/compact() below behave
        // exactly as they did before this branch was moved out.
        if ( array_key_exists( 'booking_error', $ctx ) ) { $booking_error = $ctx['booking_error']; }
        if ( array_key_exists( 'client_reference_fields', $ctx ) ) { $client_reference_fields = $ctx['client_reference_fields']; }
        if ( array_key_exists( 'consent_booking_fields', $ctx ) ) { $consent_booking_fields = $ctx['consent_booking_fields']; }
        if ( array_key_exists( 'customer_email', $ctx ) ) { $customer_email = $ctx['customer_email']; }
        if ( array_key_exists( 'customer_name', $ctx ) ) { $customer_name = $ctx['customer_name']; }
        if ( array_key_exists( 'customer_phone', $ctx ) ) { $customer_phone = $ctx['customer_phone']; }
        if ( array_key_exists( 'design_reference_fields', $ctx ) ) { $design_reference_fields = $ctx['design_reference_fields']; }
        if ( array_key_exists( 'gift_card_code', $ctx ) ) { $gift_card_code = $ctx['gift_card_code']; }
        if ( array_key_exists( 'gift_remote_begin', $ctx ) ) { $gift_remote_begin = $ctx['gift_remote_begin']; }
        if ( array_key_exists( 'gift_remote_finish', $ctx ) ) { $gift_remote_finish = $ctx['gift_remote_finish']; }
        if ( array_key_exists( 'gift_remote_prepare', $ctx ) ) { $gift_remote_prepare = $ctx['gift_remote_prepare']; }
        if ( array_key_exists( 'initial_status', $ctx ) ) { $initial_status = $ctx['initial_status']; }
        if ( array_key_exists( 'notes', $ctx ) ) { $notes = $ctx['notes']; }
        if ( array_key_exists( 'platform', $ctx ) ) { $platform = $ctx['platform']; }
        if ( array_key_exists( 'selected_options', $ctx ) ) { $selected_options = $ctx['selected_options']; }
        if ( array_key_exists( 'service_id', $ctx ) ) { $service_id = $ctx['service_id']; }
        if ( array_key_exists( 'staff', $ctx ) ) { $staff = $ctx['staff']; }
        if ( array_key_exists( 'staff_id', $ctx ) ) { $staff_id = $ctx['staff_id']; }
        if ( array_key_exists( 'start_at', $ctx ) ) { $start_at = $ctx['start_at']; }
        if ( array_key_exists( 'tip_amount', $ctx ) ) { $tip_amount = $ctx['tip_amount']; }
        if ( array_key_exists( 'total_price', $ctx ) ) { $total_price = $ctx['total_price']; }

        if ( $platform === 'vagaro' ) {
            if ( ! class_exists( 'YATOON_Vagaro_API' ) ) {
                require_once SBS_PLUGIN_DIR . 'includes/class-yatoon-vagaro-api.php';
            }
            $vagaro = new YATOON_Vagaro_API();
            global $wpdb;

            $customer_name  = sanitize_text_field( wp_unslash( $_POST['customer_name']  ?? '' ) );
            $customer_email = sanitize_email(       wp_unslash( $_POST['customer_email'] ?? '' ) );
            $customer_phone = sanitize_text_field( wp_unslash( $_POST['customer_phone'] ?? '' ) );
            $service_id     = absint( $_POST['service_id'] ?? 0 );
            $staff_id       = absint( $_POST['staff_id']   ?? 0 );
            $start_at       = sanitize_text_field( wp_unslash( $_POST['start_at'] ?? '' ) );
            $notes          = sanitize_textarea_field( wp_unslash( $_POST['notes'] ?? '' ) );

            $svc   = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_services WHERE id = %d", $service_id ) ); // phpcs:ignore
            $staff = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_staff WHERE id = %d", $staff_id ) );     // phpcs:ignore

            if ( ! $svc ) {
                wp_send_json_error( array( 'message' => __( 'Service not found.', 'yatoon-booking-system' ) ) );
            }

            $vagaro_service_id  = $svc->square_id ?? '';
            $vagaro_employee_id = $staff ? ( $staff->square_id ?? '' ) : '';

            if ( empty( $vagaro_service_id ) ) {
                wp_send_json_error( array( 'message' => __( 'This service is not linked to Vagaro. Please contact us.', 'yatoon-booking-system' ) ) );
            }

            // Parse start time
            $start_dt = new DateTime( $start_at, yatoon_timezone( $booking_location_id ?: null ) );
            $end_dt   = clone $start_dt;
            $end_dt->modify( '+' . intval( $svc->duration_minutes ) . ' minutes' );

            // Build Vagaro appointment payload
            $vagaro_payload = array(
                'serviceId'   => $vagaro_service_id,
                'startTime'   => $start_dt->format( 'Y-m-d\TH:i:s' ),
                'endTime'     => $end_dt->format( 'Y-m-d\TH:i:s' ),
                'clientName'  => $customer_name,
                'clientEmail' => $customer_email,
                'clientPhone' => $customer_phone,
                'notes'       => $notes,
            );
            if ( $vagaro_employee_id ) {
                $vagaro_payload['employeeId'] = $vagaro_employee_id;
            }

            $gift_remote_begin();
            $vagaro_resp = $vagaro->create_booking( $vagaro_payload );

            if ( is_wp_error( $vagaro_resp ) ) {
                wp_send_json_error( array( 'message' => $vagaro_resp->get_error_message() ) );
            }

            $vagaro_booking_id = $vagaro_resp['id'] ?? $vagaro_resp['appointmentId'] ?? '';

            // Save to local DB
            $vagaro_net     = max(0, round((float) $total_price, 2));
            $vagaro_payable = YATOON_Tax::payable_total( $vagaro_net, $service_id ) + $tip_amount;
            $gift_card_amount = yatoon_gift_card_available_amount($gift_card_code, $vagaro_payable);
            $local_saved = YATOON_Change_Service_Safety::insert_booking_selection( array_merge( array(
                'square_booking_id' => $vagaro_booking_id,
                'customer_name'     => $customer_name,
                'customer_email'    => $customer_email,
                'customer_phone'    => $customer_phone,
                'service_id'        => $service_id,
                'staff_id'          => $staff_id,
                'start_time'        => $start_dt->format( 'Y-m-d H:i:s' ),
                'end_time'          => $end_dt->format( 'Y-m-d H:i:s' ),
                'status'            => $initial_status,
                'notes'             => $notes,
                'total_price'       => $vagaro_payable,
                'tip_amount'        => $tip_amount,
                'square_synced'     => 1,
            ), $client_reference_fields, $consent_booking_fields, YATOON_Tax::booking_fields( $vagaro_net, $service_id ) ), $selected_options, static function ( $id ) use ( $gift_remote_prepare ) { return $gift_remote_prepare( array( $id ) ); } );
            if ( false === $local_saved ) {
                $booking_error( __( 'Vagaro accepted the appointment, but WordPress could not save it. Please contact the salon before trying again.', 'yatoon-booking-system' ), 'vagaro_local_save_failed', 'contact_salon', array( 'outcome_uncertain' => true ) );
            }
            $local_booking_id = $local_saved;
            $gift_remote_finish();

            // Generate manage token
            $manage_token = '';
            if ( class_exists( 'Yatoon_Manage_Booking' ) && $local_booking_id ) {
                $manage_token = Yatoon_Manage_Booking::create_token( $local_booking_id );
            }

            $booking_data = array(
                'booking_id'    => $local_booking_id,
                'customer_name' => $customer_name, 'customer_email' => $customer_email,
                'customer_phone'=> $customer_phone, 'service_name'   => $svc->name,
                'staff_name'    => $staff ? $staff->name : '', 'start_time' => $start_dt->format('Y-m-d H:i:s'),
                'end_time'      => $end_dt->format('Y-m-d H:i:s'), 'total_price' => $vagaro_payable, 'gift_card_amount' => $gift_card_amount, 'amount_due' => max(0, round($vagaro_payable - $gift_card_amount, 2)),
                'notes'         => $notes, 'manage_token'  => $manage_token,
                'selected_options' => array_values( array_map( 'absint', (array) $selected_options ) ),
            ) + $consent_booking_fields;
            if ( get_option( 'yatoon_send_confirmation_email', '1' ) === '1' && $customer_email ) {
                $this->invoke('send_confirmation_email',  $booking_data, $svc, $staff );
            }
            do_action( 'yatoon_booking_created', $booking_data );

            wp_send_json_success( array(
                'booking_id'    => $local_booking_id,
                'vagaro_id'     => $vagaro_booking_id,
                'manage_token'  => $manage_token,
                'manage_url'    => $manage_token ? Yatoon_Manage_Booking::get_manage_url( $manage_token ) : '',
                'service_name'  => $svc->name ?? '',
                'woocommerce_checkout_url' => class_exists('YATOON_WooCommerce') ? YATOON_WooCommerce::checkout_url($local_booking_id) : '',
                'design_attachment_id' => $design_reference_fields['design_attachment_id'] ?? 0,
                'design_image_url' => $design_reference_fields['design_image_url'] ?? '',
                'design_upload_token' => $design_reference_fields['design_upload_token'] ?? '',
                'message'       => __( 'Booking confirmed!', 'yatoon-booking-system' ),
            ) );
        }
    }
}
