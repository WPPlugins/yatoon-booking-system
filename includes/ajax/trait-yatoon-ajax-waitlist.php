<?php
/**
 * Waitlist sign-ups and their notifications.
 *
 * Extracted from class-yatoon-ajax.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Ajax_Waitlist {

    /**
     * Join waitlist
     */
    public function join_waitlist() {
        check_ajax_referer('yatoon_frontend_nonce', 'nonce');

        if ( '1' !== (string) get_option( 'yatoon_waitlist_enabled', '1' ) ) {
            wp_send_json_error( array( 'message' => __( 'The waitlist is not available right now.', 'yatoon-booking-system' ) ) );
        }

        $this->enforce_public_rate_limit('waitlist', 5, 10);

        $name           = isset($_POST['name']) ? sanitize_text_field(wp_unslash($_POST['name'])) : '';
        $email          = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';
        $phone          = isset($_POST['phone']) ? sanitize_text_field(wp_unslash($_POST['phone'])) : '';
        $preferred_date = isset($_POST['preferred_date']) ? sanitize_text_field(wp_unslash($_POST['preferred_date'])) : '';
        $preferred_time = isset($_POST['preferred_time']) ? sanitize_key(wp_unslash($_POST['preferred_time'])) : 'any';
        $flexible_dates = isset($_POST['flexible_dates']) ? 1 : 0;
        $flexible_times = isset($_POST['flexible_times']) ? 1 : 0;
        $notes          = isset($_POST['notes']) ? sanitize_textarea_field(wp_unslash($_POST['notes'])) : '';
        $location_id    = isset($_POST['yatoon_location_id']) ? absint(wp_unslash($_POST['yatoon_location_id'])) : 0;
        $location       = $location_id && class_exists('YATOON_Locations') ? YATOON_Locations::resolve($location_id) : null;

        if ($location_id && !$location) {
            wp_send_json_error(array('message' => __('The selected location is no longer available. Please refresh and choose a location again.', 'yatoon-booking-system')));
        }
        $location_name = $location ? (string) $location->name : '';

        // Multi-select services - sanitize array
        $service_ids = array();
        if (!empty($_POST['service_ids']) && is_array($_POST['service_ids'])) {
            $submitted_service_ids = array_filter( wp_unslash( $_POST['service_ids'] ), 'is_scalar' );
            $service_ids = array_values( array_unique( array_filter( array_map( 'absint', $submitted_service_ids ) ) ) );
        }
        // Fallback: legacy single service_id field
        if (empty($service_ids) && !empty($_POST['service_id'])) {
            $service_ids = array( absint( wp_unslash( $_POST['service_id'] ) ) );
        }

        // Validation
        $errors = array();
        if (empty($name)) {           $errors[] = 'name is required';
        }
        if (!is_email($email)) {      $errors[] = 'a valid email is required';
        }
        if (empty($phone)) {          $errors[] = 'phone is required';
        }
        if (empty($service_ids)) {    $errors[] = 'please select at least one service';
        }
        if (empty($preferred_date)) { $errors[] = 'preferred date is required';
        }

        if (!empty($errors)) {
            wp_send_json_error(array('message' => ucfirst(implode(', ', $errors)) . '.'));
        }

        if ( count( $service_ids ) > 20 || ! in_array( $preferred_time, array( 'any', 'morning', 'afternoon', 'late_afternoon' ), true ) ) {
            wp_send_json_error( array( 'message' => __( 'Please choose valid services and a time preference.', 'yatoon-booking-system' ) ) );
        }
        $timezone = yatoon_timezone( $location_id ?: null );
        $date = DateTimeImmutable::createFromFormat( '!Y-m-d', $preferred_date, $timezone );
        if ( ! $date || $date->format( 'Y-m-d' ) !== $preferred_date || $date < new DateTimeImmutable( 'today', $timezone ) ) {
            wp_send_json_error( array( 'message' => __( 'Please choose today or a future date.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_waitlist';

        $phone_digits = $this->normalize_phone_digits($phone);
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $duplicate = false;
        foreach ( $service_ids as $service_id ) {
            $duplicate = yatoon_db_get_var($wpdb->prepare(
                "SELECT id FROM $table
                 WHERE service_id = %d
                   AND location_id = %d
                   AND preferred_date = %s
                   AND status = 'active'
                   AND (LOWER(customer_email) = LOWER(%s)
                        OR RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(customer_phone,'-',''),' ',''),'(',''),')',''),'+',''),'.',''),'\t',''), 10) = %s)
                 LIMIT 1",
                $service_id,
                $location_id,
                $preferred_date,
                $email,
                $phone_digits
            ));
            if ( $duplicate ) {
                break;
            }
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ($duplicate) {
            wp_send_json_error(array('message' => __('You are already on the waitlist for this date and service.', 'yatoon-booking-system')));
        }

        // Look up service names for email/notes
        $placeholders  = implode(',', array_fill(0, count($service_ids), '%d'));
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- 
        $service_rows  = yatoon_db_get_results(
            $wpdb->prepare("SELECT id, name FROM {$wpdb->prefix}yatoon_services WHERE is_active=1 AND is_addon_only=0 AND id IN ($placeholders)", ...$service_ids)
        );
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        $service_names_by_id = array();
        foreach ( (array) $service_rows as $service_row ) {
            $service_names_by_id[ absint( $service_row->id ) ] = (string) $service_row->name;
        }
        if ( count( $service_names_by_id ) !== count( $service_ids ) ) {
            wp_send_json_error( array( 'message' => __( 'One of the selected services is no longer available. Please refresh and try again.', 'yatoon-booking-system' ) ) );
        }

        // Keep the employee preference for each service, including multi-service visits.
        if ( isset( $_POST['staff_ids'] ) && ! is_array( $_POST['staff_ids'] ) ) {
            wp_send_json_error( array( 'message' => __( 'Please choose a valid staff preference.', 'yatoon-booking-system' ) ) );
        }
        $submitted_staff = isset( $_POST['staff_ids'] ) && is_array( $_POST['staff_ids'] ) ? wp_unslash( $_POST['staff_ids'] ) : array();
        $staff_ids_by_service = array();
        $staff_labels = array();
        foreach ( $service_ids as $service_id ) {
            $raw_staff_id = $submitted_staff[ $service_id ] ?? ( $_POST['staff_id'] ?? 0 );
            if ( ! is_scalar( $raw_staff_id ) || ! preg_match( '/^\d+$/', (string) $raw_staff_id ) ) {
                wp_send_json_error( array( 'message' => __( 'Please choose a valid staff preference.', 'yatoon-booking-system' ) ) );
            }
            $staff_id = absint( $raw_staff_id );
            $staff_name = __( 'Any available staff', 'yatoon-booking-system' );
            if ( $staff_id ) {
                $member = yatoon_db_get_row( $wpdb->prepare( "SELECT id, name FROM {$wpdb->prefix}yatoon_staff WHERE id=%d AND is_active=1 AND is_bookable=1", $staff_id ) );
                if ( ! $member || ! YATOON_Business_Hours::staff_can_perform_service( $service_id, $staff_id, null, null, $location_id ) ) {
                    wp_send_json_error( array( 'message' => __( 'The selected staff member cannot perform one of these services at this location. Please choose another staff member.', 'yatoon-booking-system' ) ) );
                }
                $staff_name = (string) $member->name;
            }
            $staff_ids_by_service[ $service_id ] = $staff_id;
            $staff_labels[] = $service_names_by_id[ $service_id ] . ': ' . $staff_name;
        }

        $option_map = ! empty( $_POST['selected_options_json'] ) ? json_decode( wp_unslash( $_POST['selected_options_json'] ), true ) : array();
        if ( ! is_array( $option_map ) ) { wp_send_json_error( array( 'message' => __( 'Please review your waitlist options.', 'yatoon-booking-system' ) ) ); }
        $option_ids_by_service = array();
        foreach ( $service_ids as $service_id ) {
            if ( ! array_key_exists( $service_id, $option_map ) ) { continue; }
            $selected = $option_map[ $service_id ];
            if ( ! is_array( $selected ) || is_wp_error( yatoon_validate_service_options( $service_id, $selected ) ) ) {
                wp_send_json_error( array( 'message' => __( 'Please review the options for your waitlist services.', 'yatoon-booking-system' ) ) );
            }
            $option_ids_by_service[ $service_id ] = array_map( 'absint', $selected );
        }

        // A request for multiple services needs a row for each service so the
        // availability checker can actually find openings for every choice.
        $result = true;
        $waitlist_ids = array();
        if ( false === yatoon_db_query( 'START TRANSACTION' ) ) {
            wp_send_json_error( array( 'message' => __( 'The waitlist could not be saved right now. Please try again.', 'yatoon-booking-system' ) ) );
        }
        foreach ( $service_ids as $service_id ) {
            $inserted = yatoon_db_insert($table, array(
                'customer_name'  => $name,
                'customer_email' => $email,
                'customer_phone' => $phone,
                'service_id'     => $service_id,
                'staff_id'       => $staff_ids_by_service[ $service_id ] ?: null,
                'location_id'    => $location_id,
                'preferred_date' => $preferred_date,
                'preferred_time' => $preferred_time,
                'flexible_dates' => $flexible_dates,
                'flexible_times' => $flexible_times,
                'notes'          => $notes,
                'status'         => 'active',
            ));
            if ( false === $inserted ) {
                $result = false;
                break;
            }
            $waitlist_ids[] = (int) $wpdb->insert_id;
        }
        // Existing rows remain separate for the admin list, but new multi-service
        // requests are checked as one complete visit, without a schema change.
        if ( $result && $waitlist_ids ) {
            $primary_id = $waitlist_ids[0];
            foreach ( $waitlist_ids as $waitlist_id ) {
                $value = $waitlist_id === $primary_id ? array( 'service_ids' => $service_ids, 'row_ids' => $waitlist_ids, 'staff_ids' => $staff_ids_by_service, 'option_ids' => $option_ids_by_service ) : $primary_id;
                if ( ! add_option( 'yatoon_waitlist_visit_' . $waitlist_id, $value, '', false ) ) { $result = false; break; }
            }
        }
        if ( $result && false === yatoon_db_query( 'COMMIT' ) ) {
            $result = false;
        }
        if ( ! $result ) {
            yatoon_db_query( 'ROLLBACK' );
            foreach ( $waitlist_ids as $waitlist_id ) { delete_option( 'yatoon_waitlist_visit_' . $waitlist_id ); }
        }

        if ($result) {
            // Customer confirmation email
            $service_names = array_map( static function ( $id ) use ( $service_names_by_id ) { return $service_names_by_id[ $id ]; }, $service_ids );
            $request_details = array( 'phone' => $phone, 'staff' => $staff_labels, 'notes' => $notes, 'flexible_dates' => (bool) $flexible_dates, 'flexible_times' => (bool) $flexible_times );
            $this->send_waitlist_confirmation_v2($name, $email, $service_names, $preferred_date, $preferred_time, $location_name, $request_details);
            // Admin notification
            $this->notify_admin_waitlist_v2($name, $email, $phone, $service_names, $preferred_date, $preferred_time, $notes, $location_name, $request_details);

            wp_send_json_success(array('message' => __( 'Successfully joined waitlist', 'yatoon-booking-system' )));
        } else {
            wp_send_json_error(array('message' => __( 'Database error. Please try again.', 'yatoon-booking-system' )));
        }
    }

    /**
     * Enhanced waitlist customer confirmation (multi-service)
     */
    private function send_waitlist_confirmation_v2( $name, $email, $service_names, $date, $time_pref, $location_name = '', $request_details = array() ) {
        $business_name  = get_option('yatoon_business_name', 'Your Business');
        $business_email = get_option('yatoon_contact_email', '');
        $subject        = sprintf( /* translators: %s: business name. */ __( "You're on our waitlist - %s", 'yatoon-booking-system' ), $business_name );

        $time_labels = array(
            'morning'       => __( 'Morning (10am - 12pm)', 'yatoon-booking-system' ),
            'afternoon'     => __( 'Afternoon (12pm - 4pm)', 'yatoon-booking-system' ),
            'late_afternoon'=> __( 'Late Afternoon (4pm - 7pm)', 'yatoon-booking-system' ),
            'any'           => __( 'Any time', 'yatoon-booking-system' ),
        );
        $time_label = $time_labels[ $time_pref ] ?? __( 'Any time', 'yatoon-booking-system' );
        $services_str = implode(', ', $service_names);
        $date_fmt = yatoon_format_local('F j, Y', $date);

        $message  = sprintf( /* translators: %s: name. */ __( 'Hi %s,', 'yatoon-booking-system' ), $name ) . PHP_EOL . PHP_EOL;
        $message .= __( 'Thank you for joining our waitlist!', 'yatoon-booking-system' ) . PHP_EOL . PHP_EOL;
        $message .= "---------------------\n";
        $message .= __( 'Services:', 'yatoon-booking-system' ) . ' ' . $services_str . PHP_EOL;
        if ( ! empty( $request_details['phone'] ) ) {
            $message .= __( 'Phone:', 'yatoon-booking-system' ) . ' ' . $request_details['phone'] . "\n";
        }
        if ($location_name) {
            $message .= __( 'Location:', 'yatoon-booking-system' ) . ' ' . $location_name . PHP_EOL;
        }
        $message .= __( 'Preferred Date:', 'yatoon-booking-system' ) . ' ' . $date_fmt . PHP_EOL;
        $message .= __( 'Preferred Time:', 'yatoon-booking-system' ) . ' ' . $time_label . PHP_EOL;
        $message .= $this->waitlist_preference_details( $request_details );
        $message .= "---------------------\n\n";
        $message .= __( "We'll contact you as soon as a spot opens up.", 'yatoon-booking-system' ) . PHP_EOL . PHP_EOL;
        $message .= __( 'Best regards,', 'yatoon-booking-system' ) . PHP_EOL . $business_name;

        $headers = array( 'Content-Type: text/plain; charset=UTF-8' );
        if ($business_email) {
            $headers[] = 'From: ' . $business_name . ' <' . $business_email . '>';
        }
        YATOON_Notifications::send_tracked_mail( $email, $subject, $message, $headers, array(), '', array( 'template_type' => 'waitlist_confirmation' ) );
    }

    /**
     * Enhanced waitlist admin notification (multi-service)
     */
    private function notify_admin_waitlist_v2( $name, $email, $phone, $service_names, $date, $time_pref, $notes, $location_name = '', $request_details = array() ) {
        $business_name  = get_option('yatoon_business_name', 'Your Business');
        $admin_email    = yatoon_owner_alert_email();
        if (empty($admin_email)) { return;
        }

        $time_labels = array(
            'morning'       => 'Morning (10am - 12pm)',
            'afternoon'     => 'Afternoon (12pm - 4pm)',
            'late_afternoon'=> 'Late Afternoon (4pm - 7pm)',
            'any'           => 'Any time',
        );
        $time_label   = $time_labels[ $time_pref ] ?? 'Any time';
        $services_str = implode(', ', $service_names);
        $date_fmt     = yatoon_format_local('F j, Y', $date);

        $subject  = "New Waitlist Request - $name ($business_name)";
        $message  = "New waitlist request received:\n\n";
        $message .= "Customer:      $name\n";
        $message .= "Email:         $email\n";
        $message .= "Phone:         $phone\n";
        $message .= "Service(s):    $services_str\n";
        if ($location_name) {
            $message .= "Location:      $location_name\n";
        }
        $message .= "Preferred Date: $date_fmt\n";
        $message .= "Preferred Time: $time_label\n";
        $request_details['notes'] = $notes;
        $message .= $this->waitlist_preference_details( $request_details );
        $message .= "\n" . __( 'Check your admin panel for details.', 'yatoon-booking-system' );

        wp_mail($admin_email, $subject, $message, array( 'Content-Type: text/plain; charset=UTF-8' ));
    }

    /** Shared request details for the customer receipt and salon notification. */
    private function waitlist_preference_details( $details ) {
        $message = '';
        if ( ! empty( $details['staff'] ) ) {
            $message .= __( 'Preferred Staff:', 'yatoon-booking-system' ) . "\n" . implode( "\n", $details['staff'] ) . "\n";
        }
        if ( array_key_exists( 'flexible_dates', $details ) ) {
            $message .= __( 'Flexible Dates:', 'yatoon-booking-system' ) . ' ' . ( $details['flexible_dates'] ? __( 'Yes (within 7 days)', 'yatoon-booking-system' ) : __( 'No', 'yatoon-booking-system' ) ) . "\n";
        }
        if ( array_key_exists( 'flexible_times', $details ) ) {
            $message .= __( 'Flexible Times:', 'yatoon-booking-system' ) . ' ' . ( $details['flexible_times'] ? __( 'Yes', 'yatoon-booking-system' ) : __( 'No', 'yatoon-booking-system' ) ) . "\n";
        }
        if ( isset( $details['notes'] ) && '' !== (string) $details['notes'] ) {
            $message .= "\n" . __( 'Notes:', 'yatoon-booking-system' ) . "\n" . $details['notes'] . "\n";
        }
        return $message;
    }

    /**
     * Send waitlist confirmation email to customer
     */
    private function send_waitlist_confirmation( $name, $email, $service_id, $date ) {
        global $wpdb;
        $service = yatoon_db_get_row($wpdb->prepare(
            "SELECT name FROM {$wpdb->prefix}yatoon_services WHERE id = %d",
            $service_id
        ));

        $this->send_waitlist_confirmation_v2( $name, $email, array( $service ? $service->name : '' ), $date, 'any' );
    }

    /**
     * Notify admin of a new waitlist request
     */
    private function notify_admin_waitlist( $name, $email, $phone, $service_id, $date, $notes = '' ) {
        global $wpdb;
        $service = yatoon_db_get_row($wpdb->prepare(
            "SELECT name FROM {$wpdb->prefix}yatoon_services WHERE id = %d",
            $service_id
        ));

        $admin_email = yatoon_owner_alert_email();
        $business_name = get_option('yatoon_business_name', 'Your Business');
        $subject = 'New Waitlist Request - ' . $business_name;

        // Build email content with full notes
        $message = __( 'New waitlist request:', 'yatoon-booking-system' ) . "\n\n";
        $message .= __( 'Customer:', 'yatoon-booking-system' ) . ' ' . $name . "\n";
        $message .= __( 'Email:', 'yatoon-booking-system' ) . ' ' . $email . "\n";
        $message .= __( 'Phone:', 'yatoon-booking-system' ) . ' ' . $phone . "\n";
        $message .= __( 'Service:', 'yatoon-booking-system' ) . ' ' . ( $service->name ?? '' ) . "\n";
        $message .= __( 'Preferred Date:', 'yatoon-booking-system' ) . ' ' . yatoon_format_local('F j, Y', $date) . "\n\n";

        if (!empty($notes)) {
            $message .= __( 'Customer Notes:', 'yatoon-booking-system' ) . "\n";
            $message .= "-------------------\n";
            $message .= $notes . "\n";
            $message .= "-------------------\n\n";
        }

        $message .= __( 'Check your admin panel for details.', 'yatoon-booking-system' );

        wp_mail($admin_email, $subject, $message);
    }
}
