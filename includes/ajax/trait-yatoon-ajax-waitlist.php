<?php
// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
// phpcs:disable WordPress.DB.SlowDBQuery.slow_db_query_meta_query
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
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

        // A request for multiple services needs a row for each service so the
        // availability checker can actually find openings for every choice.
        $result = true;
        if ( false === yatoon_db_query( 'START TRANSACTION' ) ) {
            wp_send_json_error( array( 'message' => __( 'The waitlist could not be saved right now. Please try again.', 'yatoon-booking-system' ) ) );
        }
        foreach ( $service_ids as $service_id ) {
            $inserted = yatoon_db_insert($table, array(
                'customer_name'  => $name,
                'customer_email' => $email,
                'customer_phone' => $phone,
                'service_id'     => $service_id,
                'staff_id'       => null,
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
        }
        if ( $result && false === yatoon_db_query( 'COMMIT' ) ) {
            $result = false;
        }
        if ( ! $result ) {
            yatoon_db_query( 'ROLLBACK' );
        }

        if ($result) {
            // Customer confirmation email
            $service_names = array_map( static function ( $id ) use ( $service_names_by_id ) { return $service_names_by_id[ $id ]; }, $service_ids );
            $this->send_waitlist_confirmation_v2($name, $email, $service_names, $preferred_date, $preferred_time, $location_name);
            // Admin notification
            $this->notify_admin_waitlist_v2($name, $email, $phone, $service_names, $preferred_date, $preferred_time, $notes, $location_name);

            wp_send_json_success(array('message' => __( 'Successfully joined waitlist', 'yatoon-booking-system' )));
        } else {
            wp_send_json_error(array('message' => __( 'Database error. Please try again.', 'yatoon-booking-system' )));
        }
    }

    /**
     * Enhanced waitlist customer confirmation (multi-service)
     */
    private function send_waitlist_confirmation_v2( $name, $email, $service_names, $date, $time_pref, $location_name = '' ) {
        $business_name  = get_option('yatoon_business_name', 'Your Business');
        $business_email = get_option('yatoon_contact_email', '');
        $subject        = "You're on our waitlist - $business_name";

        $time_labels = array(
            'morning'       => 'Morning (10am - 12pm)',
            'afternoon'     => 'Afternoon (12pm - 4pm)',
            'late_afternoon'=> 'Late Afternoon (4pm - 7pm)',
            'any'           => 'Any time',
        );
        $time_label = $time_labels[ $time_pref ] ?? 'Any time';
        $services_str = implode(', ', $service_names);
        $date_fmt = yatoon_format_local('F j, Y', $date);

        $message  = "Hi $name,\n\n";
        $message .= "Thank you for joining our waitlist!\n\n";
        $message .= "---------------------\n";
        $message .= "Service(s):     $services_str\n";
        if ($location_name) {
            $message .= "Location:       $location_name\n";
        }
        $message .= "Preferred Date: $date_fmt\n";
        $message .= "Preferred Time: $time_label\n";
        $message .= "---------------------\n\n";
        $message .= "We'll contact you as soon as a spot opens up.\n\n";
        $message .= "Best regards,\n$business_name";

        $headers = array();
        if ($business_email) {
            $headers[] = 'From: ' . $business_name . ' <' . $business_email . '>';
        }
        wp_mail($email, $subject, $message, $headers);
    }

    /**
     * Enhanced waitlist admin notification (multi-service)
     */
    private function notify_admin_waitlist_v2( $name, $email, $phone, $service_names, $date, $time_pref, $notes, $location_name = '' ) {
        $business_name  = get_option('yatoon_business_name', 'Your Business');
        $admin_email    = get_option('yatoon_contact_email', '');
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
        if ($notes) {
            $message .= "\nNotes:\n$notes\n";
        }
            $message .= "\n" . __( 'Check your admin panel for details.', 'yatoon-booking-system' );

        wp_mail($admin_email, $subject, $message);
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

        $to = $email;
        $business_name = get_option('yatoon_business_name', 'Your Business');
        $subject = 'You\'re on our waitlist - ' . $business_name;
        $message = sprintf(
            "Hi %s,\n\nThank you for joining our waitlist!\n\nService: %s\nPreferred Date: %s\n\nWe'll contact you as soon as a spot becomes available.\n\nBest regards,\n%s Team",
            $name,
            $service->name,
            yatoon_format_local('F j, Y', $date),
            $business_name
        );

        wp_mail($to, $subject, $message);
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

        $admin_email = get_option('yatoon_contact_email', '');
        $business_name = get_option('yatoon_business_name', 'Your Business');
        $subject = 'New Waitlist Request - ' . $business_name;

        // Build email content with full notes
        $message = "New waitlist request:\n\n";
        $message .= 'Customer: ' . $name . "\n";
        $message .= 'Email: ' . $email . "\n";
        $message .= 'Phone: ' . $phone . "\n";
        $message .= 'Service: ' . $service->name . "\n";
        $message .= 'Preferred Date: ' . yatoon_format_local('F j, Y', $date) . "\n\n";

        if (!empty($notes)) {
            $message .= "Customer Notes:\n";
            $message .= "-------------------\n";
            $message .= $notes . "\n";
            $message .= "-------------------\n\n";
        }

        $message .= 'Check your admin panel for details.';

        wp_mail($admin_email, $subject, $message);
    }
}
