<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
/**
 * CSV/PDF exports and their shared cell-escaping helpers.
 *
 * Extracted from class-yatoon-admin.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Admin_Exports {

    private function csv_cell( $value ) {
        if ($value === null) {
            return '';
        }

        $value = (string) $value;
        $value = str_replace(array("\r\n", "\r"), "\n", $value);
        if ($value !== '' && preg_match('/^[=\+\-@]/', ltrim($value))) {
            $value = "'" . $value;
        }

        return $value;
    }

    private function csv_row( $values ) {
        return array_map(array($this, 'csv_cell'), $values);
    }

    /**
     * AJAX: export bookings as CSV
     */
    public function ajax_export_bookings() {
        check_ajax_referer('yatoon_export_bookings', 'nonce');

        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_die( esc_html__( 'Permission denied', 'yatoon-booking-system' ) );
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_bookings' );
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $bookings = yatoon_db_get_results('SELECT * FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . ' ORDER BY created_at DESC');

        if (empty($bookings)) {
            wp_die( esc_html__( 'No bookings to export', 'yatoon-booking-system' ) );
        }

        // SetCSV headers
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=bookings-' . gmdate('Y-m-d') . '.csv');

        $output = fopen('php://output', 'w');

        // Write BOM for Excel compatibility
        fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

        // Write header row
        fputcsv($output, array(
            'ID', 'Customer Name', 'Email', 'Phone',
            'Service', 'Staff', 'Date', 'Time',
            'Duration', 'Price', 'Status', 'Created At',
        ));

        // Write data rows
        foreach ($bookings as $booking) {
            fputcsv($output, $this->csv_row(array(
                $booking->id,
                $booking->customer_name,
                $booking->customer_email,
                $booking->customer_phone,
                $booking->service_name,
                $booking->staff_name,
                $booking->booking_date,
                $booking->booking_time,
                $booking->duration_minutes,
                $booking->total_price,
                $booking->status,
                $booking->created_at,
            )));
        }

        fclose($output); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }

    /**
     * AJAX: export waitlist
     */
    public function ajax_export_waitlist() {
        check_ajax_referer('yatoon_export_waitlist', 'nonce');

        if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_die( esc_html__( 'Permission denied', 'yatoon-booking-system' ) );
        }

        global $wpdb;
        $location_id = isset($_GET['waitlist_location']) ? absint(wp_unslash($_GET['waitlist_location'])) : 0;
        $where = $location_id ? $wpdb->prepare('WHERE w.location_id = %d', $location_id) : '';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $items = yatoon_db_get_results(
            "SELECT w.*, l.name AS location_name
             FROM {$wpdb->prefix}yatoon_waitlist w
             LEFT JOIN {$wpdb->prefix}yatoon_locations l ON w.location_id = l.id
             {$where}
             ORDER BY w.created_at DESC"
        );

        if (empty($items)) { wp_die( esc_html__( 'No data', 'yatoon-booking-system' ) );
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=waitlist-' . gmdate('Y-m-d') . '.csv');

        $output = fopen('php://output', 'w');
        fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

        fputcsv($output, array('ID', 'Name', 'Email', 'Phone', 'Service', 'Staff', 'Location', 'Date', 'Flexible Dates', 'Flexible Times', 'Notes', 'Created'));

        foreach ($items as $item) {
            fputcsv($output, $this->csv_row(array(
                $item->id,
                $item->customer_name,
                $item->customer_email,
                $item->customer_phone,
                $item->service_id,
                $item->staff_id,
                $item->location_name ?: ($item->location_id ? 'Location #' . absint($item->location_id) : ''),
                $item->preferred_date,
                $item->flexible_dates ? 'Yes' : 'No',
                $item->flexible_times ? 'Yes' : 'No',
                $item->notes,
                $item->created_at,
            )));
        }

        fclose($output); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }

    /**
     * AJAX: export reports dashboard as CSV
     */
    public function ajax_export_reports() {
        check_ajax_referer( 'yatoon_export_reports', 'nonce' );

        if ( ! YATOON_Access::can( 'yatoon_view_reports' ) ) {
            wp_die( esc_html__( 'Permission denied', 'yatoon-booking-system' ) );
        }

        global $wpdb;
        $date_from = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : gmdate( 'Y-m-d', strtotime( '-29 days', current_time( 'timestamp' ) ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- display-only relative/label time, consistently paired with values stored via the same current_time()/current_time('mysql') site-local convention elsewhere in this codebase; not a stored or cross-system-compared booking time.
        $date_to   = isset( $_GET['date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) : current_time( 'Y-m-d' );

        if ( ! yatoon_is_valid_date( $date_from ) ) {
            $date_from = gmdate( 'Y-m-d', strtotime( '-29 days', current_time( 'timestamp' ) ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- display-only relative/label time, consistently paired with values stored via the same current_time()/current_time('mysql') site-local convention elsewhere in this codebase; not a stored or cross-system-compared booking time.
        }
        if ( ! yatoon_is_valid_date( $date_to ) ) {
            $date_to = current_time( 'Y-m-d' );
        }
        if ( $date_from > $date_to ) {
            $tmp       = $date_from;
            $date_from = $date_to;
            $date_to   = $tmp;
        }

        $bookings_table = esc_sql( $wpdb->prefix . 'yatoon_bookings' );
        $services_table = esc_sql( $wpdb->prefix . 'yatoon_services' );
        $staff_table    = esc_sql( $wpdb->prefix . 'yatoon_staff' );
        $range_start_mysql = $date_from . ' 00:00:00';
        $range_end_mysql = ( new DateTimeImmutable( $date_to, yatoon_timezone() ) )->modify( '+1 day' )->format( 'Y-m-d' ) . ' 00:00:00';

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Report table names are derived from the fixed WordPress prefix.
        $summary = yatoon_db_get_row( $wpdb->prepare(
            "SELECT COUNT(id) AS total_bookings,
                    SUM(CASE WHEN status IN ('completed','COMPLETED') THEN 1 ELSE 0 END) AS completed_count,
                    SUM(CASE WHEN status IN ('no_show','NO_SHOW') THEN 1 ELSE 0 END) AS no_show_count,
                    SUM(CASE WHEN status LIKE 'cancelled%%' OR status LIKE 'CANCELLED%%' OR status = 'DECLINED' THEN 1 ELSE 0 END) AS cancelled_count,
                    SUM(CASE WHEN payment_status IS NULL OR payment_status = 'unpaid' THEN 1 ELSE 0 END) AS unpaid_count,
                    SUM(CASE WHEN status NOT LIKE 'cancelled%%' AND status NOT LIKE 'CANCELLED%%' AND status != 'DECLINED' THEN total_price ELSE 0 END) AS scheduled_revenue
             FROM " . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . '
             WHERE start_time >= %s AND start_time < %s',
            $range_start_mysql,
            $range_end_mysql
        ) );

        $top_services = yatoon_db_get_results( $wpdb->prepare(
            'SELECT s.name, COUNT(b.id) AS booking_count, SUM(b.total_price) AS total_revenue
             FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . ' b
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $services_table . ' s ON b.service_id = s.id
             WHERE b.start_time >= %s AND b.start_time < %s
             GROUP BY b.service_id, s.name
             ORDER BY booking_count DESC, total_revenue DESC
             LIMIT 50',
            $range_start_mysql,
            $range_end_mysql
        ) );

	        $staff_performance = yatoon_db_get_results( $wpdb->prepare(
            "SELECT st.name, COUNT(b.id) AS booking_count,
                    SUM(CASE WHEN b.status IN ('no_show','NO_SHOW') THEN 1 ELSE 0 END) AS no_show_count,
                    SUM(b.total_price) AS total_revenue
             FROM " . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $bookings_table . ' b
             LEFT JOIN ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $staff_table . ' st ON b.staff_id = st.id
             WHERE b.start_time >= %s AND b.start_time < %s
             GROUP BY b.staff_id, st.name
             ORDER BY booking_count DESC, total_revenue DESC
             LIMIT 50',
            $range_start_mysql,
            $range_end_mysql
	        ) );
	        $advanced = class_exists( 'YATOON_Reporting' ) ? YATOON_Reporting::collect( $date_from, $date_to ) : array();

        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=reports-' . $date_from . '-to-' . $date_to . '.csv' );

        $output = fopen( 'php://output', 'w' );
        fprintf( $output, chr( 0xEF ) . chr( 0xBB ) . chr( 0xBF ) );

        fputcsv( $output, array( 'Yatoon Reports', $date_from . ' to ' . $date_to ) );
        fputcsv( $output, array() );
        fputcsv( $output, array( 'Summary' ) );
        fputcsv( $output, array( 'Bookings', 'Completed', 'No Shows', 'Cancelled', 'Unpaid', 'Scheduled Revenue' ) );
	        fputcsv( $output, array(
				intval( $summary->total_bookings ?? 0 ),
				intval( $summary->completed_count ?? 0 ),
				intval( $summary->no_show_count ?? 0 ),
				intval( $summary->cancelled_count ?? 0 ),
				intval( $summary->unpaid_count ?? 0 ),
				number_format( (float) ( $summary->scheduled_revenue ?? 0 ), 2, '.', '' ),
	        ) );
	        if ( $advanced ) {
	            fputcsv( $output, array() );
	            fputcsv( $output, array( 'Business Growth & Forecast' ) );
	            fputcsv( $output, array( 'Unique Clients', 'Repeat Client Rate', 'Retention Rate', 'Rebooking Rate', 'Cancellation Rate', 'No-show Rate', 'Completion Rate', 'Average Ticket', 'Revenue per Booked Hour', 'Future 30-day Bookings', 'Future 30-day Revenue', 'Estimated Supply Cost', 'Commission', 'Estimated Contribution' ) );
	            fputcsv( $output, array(
	                (int) $advanced['unique_clients'],
	                $advanced['repeat_rate'] . '%', $advanced['retention_rate'] . '%', $advanced['rebook_rate'] . '%',
	                $advanced['cancellation_rate'] . '%', $advanced['no_show_rate'] . '%',
	                $advanced['completion_rate'] . '%', number_format( (float) $advanced['average_ticket'], 2, '.', '' ),
	                number_format( (float) $advanced['revenue_per_booked_hour'], 2, '.', '' ),
	                (int) $advanced['future_bookings_30'], number_format( (float) $advanced['future_revenue_30'], 2, '.', '' ),
	                number_format( (float) $advanced['supply_cost_total'], 2, '.', '' ), number_format( (float) $advanced['commission_total'], 2, '.', '' ),
	                number_format( (float) $advanced['contribution_after_commission'], 2, '.', '' ),
	            ) );
	        }

        fputcsv( $output, array() );
        fputcsv( $output, array( 'Top Services' ) );
        fputcsv( $output, array( 'Service', 'Bookings', 'Revenue' ) );
        foreach ( $top_services as $row ) {
            fputcsv( $output, $this->csv_row( array( $row->name ?: 'Unknown Service', intval( $row->booking_count ), number_format( (float) $row->total_revenue, 2, '.', '' ) ) ) );
        }

        fputcsv( $output, array() );
        fputcsv( $output, array( 'Staff Performance' ) );
        fputcsv( $output, array( 'Staff', 'Bookings', 'No Shows', 'Revenue' ) );
	        foreach ( $staff_performance as $row ) {
            fputcsv( $output, $this->csv_row( array( $row->name ?: 'Any / Unassigned', intval( $row->booking_count ), intval( $row->no_show_count ), number_format( (float) $row->total_revenue, 2, '.', '' ) ) ) );
	        }
	        if ( $advanced ) {
	            fputcsv( $output, array() );
	            fputcsv( $output, array( 'Staff Utilization' ) );
	            fputcsv( $output, array( 'Staff', 'Booked Hours', 'Capacity Hours', 'Utilization', 'Revenue', 'Revenue per Booked Hour' ) );
	            foreach ( (array) $advanced['staff'] as $row ) {
	                fputcsv( $output, $this->csv_row( array( $row->name, round( $row->booked_minutes / 60, 2 ), round( $row->capacity_minutes / 60, 2 ), $row->utilization . '%', number_format( (float) $row->revenue, 2, '.', '' ), number_format( $row->booked_minutes > 0 ? (float) $row->revenue * 60 / (float) $row->booked_minutes : 0, 2, '.', '' ) ) ) );
	            }
	            fputcsv( $output, array() );
	            fputcsv( $output, array( 'Booking Sources' ) );
	            fputcsv( $output, array( 'Source', 'Bookings', 'Revenue' ) );
	            foreach ( (array) $advanced['sources'] as $row ) {
	                fputcsv( $output, $this->csv_row( array( $row->source, (int) $row->bookings, number_format( (float) $row->revenue, 2, '.', '' ) ) ) );
	            }
	            fputcsv( $output, array() );
	            fputcsv( $output, array( 'Service Revenue & Estimated Profit' ) );
	            fputcsv( $output, array( 'Service', 'Bookings', 'Revenue', 'Estimated Supply Cost', 'Before Commission' ) );
	            foreach ( (array) $advanced['services'] as $row ) {
	                fputcsv( $output, $this->csv_row( array(
	                    $row->name,
	                    (int) $row->bookings,
	                    number_format( (float) $row->revenue, 2, '.', '' ),
	                    number_format( (float) $row->supply_cost, 2, '.', '' ),
	                    number_format( (float) $row->profit_before_commission, 2, '.', '' ),
	                ) ) );
	            }
	        }

        fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }

    /** Export the same report snapshot as a portable PDF. */
    public function ajax_export_reports_pdf() {
        check_ajax_referer( 'yatoon_export_reports', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_view_reports' ) || ! class_exists( 'YATOON_Reporting' ) ) {
            wp_die( esc_html__( 'Permission denied.', 'yatoon-booking-system' ) );
        }
        list( $from, $to ) = YATOON_Reporting::normalize_dates(
            sanitize_text_field( wp_unslash( $_GET['date_from'] ?? '' ) ),
            sanitize_text_field( wp_unslash( $_GET['date_to'] ?? '' ) )
        );
        YATOON_Reporting::pdf_response( YATOON_Reporting::collect( $from, $to ) );
    }

    /**
     * AJAX: export messages
     */
    public function ajax_export_messages() {
        check_ajax_referer('yatoon_export_messages', 'nonce');

        if ( ! YATOON_Access::can( 'yatoon_manage_clients' ) ) {
            wp_die( esc_html__( 'Permission denied', 'yatoon-booking-system' ) );
        }

        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $messages = yatoon_db_get_results("SELECT * FROM {$wpdb->prefix}yatoon_contact_messages ORDER BY created_at DESC");

        if (empty($messages)) { wp_die( esc_html__( 'No messages', 'yatoon-booking-system' ) );
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=messages-' . gmdate('Y-m-d') . '.csv');

        $output = fopen('php://output', 'w');
        fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

        fputcsv($output, array('ID', 'Name', 'Phone', 'Message', 'IP', 'Created'));

        foreach ($messages as $msg) {
            fputcsv($output, $this->csv_row(array(
                $msg->id,
                $msg->name,
                $msg->phone,
                $msg->message,
                $msg->ip_address,
                $msg->created_at,
            )));
        }

        fclose($output); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }
}
