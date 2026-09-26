<?php
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.SafeRedirect.wp_redirect_wp_redirect, WordPress.WP.I18n.MissingTranslatorsComment, WordPress.WP.I18n.UnorderedPlaceholdersText, WordPress.DateTime.RestrictedFunctions.date_date, WordPress.WP.AlternativeFunctions.rand_mt_rand, WordPress.PHP.DevelopmentFunctions.error_log_error_log, Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
/**
 * Service catalogue editing: services, options, add-ons, categories, images, staff assignments.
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

trait YATOON_Admin_Catalog {

    /**
     * Services have a dedicated capability. The centralized policy preserves
     * manage_options as a compatibility fallback for existing administrators.
     */
    private function can_manage_services() {
        return YATOON_Access::can( 'yatoon_manage_services' );
    }

    /**
     * AJAX: delete service
     */
    public function ajax_delete_service() {
        check_ajax_referer('yatoon_admin_nonce', 'nonce');

        if ( ! $this->can_manage_services() ) {
            wp_send_json_error(array('message' => __('Permission denied', 'yatoon-booking-system')));
        }

        $service_ids = array();
        if (isset($_POST['service_ids']) && is_array($_POST['service_ids'])) {
            $service_ids = array_map('intval', wp_unslash($_POST['service_ids']));
        } elseif (isset($_POST['service_id'])) {
            $service_ids = array(intval($_POST['service_id']));
        }

        $service_ids = array_values(array_unique(array_filter($service_ids)));

        if (empty($service_ids)) {
            wp_send_json_error(array('message' => __('Invalid service ID', 'yatoon-booking-system')));
        }

        global $wpdb;
        $services_table       = esc_sql( $wpdb->prefix . 'yatoon_services' );
        $options_table        = esc_sql( $wpdb->prefix . 'yatoon_service_options' );
        $staff_services_table = esc_sql( $wpdb->prefix . 'yatoon_staff_services' );
        $deleted              = 0;

        foreach ($service_ids as $service_id) {
            // Remove related configuration first so deleted services do not leave orphan rows.
            yatoon_db_delete($options_table, array('service_id' => $service_id), array('%d')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            yatoon_db_delete($staff_services_table, array('service_id' => $service_id), array('%d')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

            $result = yatoon_db_delete($services_table, array('id' => $service_id), array('%d')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            if ($result) {
                ++$deleted;
            }
        }

        if ($deleted > 0) {
            wp_send_json_success(array(
                'message' => sprintf(
                    /* translators: %d: number of deleted services */
                    _n('%d service deleted successfully', '%d services deleted successfully', $deleted, 'yatoon-booking-system'),
                    $deleted
                ),
                'deleted' => $deleted,
            ));
        } else {
            wp_send_json_error(array('message' => __('Failed to delete service', 'yatoon-booking-system')));
        }
    }

    /**
     * AJAX: get all options for a given service (for the Edit Service modal)
     *
     * This action name is shared with the public booking widget's own handler,
     * YATOON_Ajax::get_service_options(), which verifies yatoon_frontend_nonce
     * and is registered after this one. WordPress runs every callback on an
     * action in hook order, and wp_ajax_* only fires on admin-ajax.php, where
     * is_admin() is true - so this admin callback runs first on every signed-in
     * request, including ones sent by the booking widget and the AI chat.
     * check_ajax_referer() dies with a 403 by default, which killed those public
     * requests before their own handler ever ran: the chat answered correctly and
     * then printed "I could not reach the salon just now" underneath, because its
     * follow-up options lookup came back 403. Logged-out customers were fine -
     * only the public class registers wp_ajax_nopriv_ - so this only ever showed
     * up for the owner testing the site, or a customer with a WordPress account.
     *
     * So verify without dying and hand the request on when it was not addressed
     * to this screen. A nonce that is not ours is not an attack to reject here;
     * it is someone else's request that has its own handler waiting behind us.
     */
    public function ajax_get_service_options() {
        if ( ! check_ajax_referer( 'yatoon_option', 'nonce', false ) ) {
            return;
        }
        if ( ! $this->can_manage_services() ) { wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' )); }

        $service_id = isset($_POST['service_id']) ? intval($_POST['service_id']) : 0;
        if (!$service_id) { wp_send_json_error(__( 'Invalid service_id', 'yatoon-booking-system' )); }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_service_options' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $options = yatoon_db_get_results($wpdb->prepare(
            'SELECT * FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . ' WHERE service_id = %d ORDER BY sort_order, id',
            $service_id
        ));
        wp_send_json_success(array('options' => $options));
    }

    public function ajax_get_addon_options() {
        check_ajax_referer('yatoon_option', 'nonce');
        if ( ! $this->can_manage_services() ) { wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' )); }
        global $wpdb;
        // Return reusable options from active services. Local-only/manual options may not have a Square ID.
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = yatoon_db_get_results(
            "SELECT s.id as service_id, s.name as service_name,
                    o.id as option_id, o.name as option_name,
                    o.square_id, o.duration_minutes, o.price_modifier, o.group_name,
                    s.price AS base_price
             FROM {$wpdb->prefix}yatoon_services s
             JOIN {$wpdb->prefix}yatoon_service_options o ON o.service_id = s.id
             WHERE s.is_active = 1
             ORDER BY s.name ASC, o.sort_order ASC, o.name ASC"
        );
        $services = yatoon_db_get_results(
            "SELECT id AS service_id, name AS service_name, square_id,
                    duration_minutes, price, allow_design_upload
             FROM {$wpdb->prefix}yatoon_services
             WHERE is_active = 1
             ORDER BY name ASC"
        );

        // Group each service's own options with it so they're immediately
        // discoverable, instead of every service listed first and every
        // option dumped in one long block at the very end of the picker.
        $options_by_service = array();
        foreach ((array) $rows as $option) {
            $options_by_service[ intval( $option->service_id ) ][] = $option;
        }

        $items = array();
        foreach ((array) $services as $service) {
            $service_id = intval( $service->service_id );
            // The service row is a category container, not a bookable choice.
            // Only its real options/variations belong in this picker.
            $group_label = $service->service_name;
            foreach ( isset( $options_by_service[ $service_id ] ) ? $options_by_service[ $service_id ] : array() as $option ) {
                $items[] = array(
                    'key'              => 'option:' . intval($option->option_id),
                    'source_type'      => 'option',
                    'source_id'        => intval($option->option_id),
                    'service_id'       => $service_id,
                    'group_label'      => $group_label,
                    'label'            => '  ' . $option->option_name,
                    'name'             => $option->option_name,
                    'duration_minutes' => intval($option->duration_minutes),
                    'price'            => (float) $option->base_price + (float) $option->price_modifier,
                    'shared_id'        => (string) $option->square_id,
                );
            }
        }
        wp_send_json_success(array('options' => $rows, 'items' => $items));
    }

    /**
     * AJAX: add a new option row to a service (with square_id support)
     */
    public function ajax_add_option() {
        check_ajax_referer('yatoon_option', 'nonce');
        if ( ! $this->can_manage_services() ) { wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' )); }

        $service_id       = isset($_POST['service_id'])       ? intval($_POST['service_id'])                    : 0;
        $name             = isset($_POST['name'])             ? sanitize_text_field( wp_unslash( $_POST['name'] ) )              : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $duration_minutes = isset($_POST['duration_minutes']) ? intval($_POST['duration_minutes'])               : 30;
        $price_modifier   = isset($_POST['price_modifier'])   ? floatval($_POST['price_modifier'])               : 0;
        $group_name       = isset($_POST['group_name'])       ? sanitize_text_field( wp_unslash( $_POST['group_name'] ) )        : 'Add-on'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $square_id        = isset($_POST['square_id'])        ? sanitize_text_field( wp_unslash( $_POST['square_id'] ) )         : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $square_version   = isset($_POST['square_version'])   ? sanitize_text_field( wp_unslash( $_POST['square_version'] ) )    : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $source_service_id = isset($_POST['source_service_id']) ? absint($_POST['source_service_id']) : 0;
        $source_option_id  = isset($_POST['source_option_id']) ? absint($_POST['source_option_id']) : 0;

        if (!$service_id || empty($name)) {
            wp_send_json_error(__( 'Invalid data: service_id and name are required', 'yatoon-booking-system' ));
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_service_options' );

        if ($source_service_id > 0) {
            $source_service = yatoon_db_get_row($wpdb->prepare(
                "SELECT square_id FROM {$wpdb->prefix}yatoon_services WHERE id = %d LIMIT 1",
                $source_service_id
            ));
            if (!$source_service) {
                wp_send_json_error(__( 'The selected source service no longer exists.', 'yatoon-booking-system' ));
            }
            $square_id = (string) $source_service->square_id;
        } elseif ($source_option_id > 0) {
            $source_option = yatoon_db_get_row($wpdb->prepare(
                "SELECT id, square_id FROM {$wpdb->prefix}yatoon_service_options WHERE id = %d LIMIT 1",
                $source_option_id
            ));
            if (!$source_option) {
                wp_send_json_error(__( 'The selected source option no longer exists.', 'yatoon-booking-system' ));
            }
            $square_id = (string) $source_option->square_id;
            if ($square_id === '') {
                $square_id = 'local_option_' . intval($source_option->id);
                yatoon_db_update(
                    $wpdb->prefix . 'yatoon_service_options',
                    array('square_id' => $square_id),
                    array('id' => intval($source_option->id)),
                    array('%s'),
                    array('%d')
                );
            }
        }

        // Check for duplicate square_id within THIS service only
        if ($square_id) {
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
            $exists = yatoon_db_get_var($wpdb->prepare(
                'SELECT id FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . ' WHERE service_id = %d AND square_id = %s LIMIT 1',
                $service_id, $square_id
            ));
            if ($exists) {
                wp_send_json_error(__( 'This option already exists on this service.', 'yatoon-booking-system' ));
                return;
            }
        }

        $insert = array(
            'service_id'       => $service_id,
            'name'             => $name,
            'duration_minutes' => $duration_minutes,
            'price_modifier'   => $price_modifier,
            'group_name'       => $group_name ?: null,
            'square_id'        => $square_id,
            'sort_order'       => 99,
        );
        $format = array('%d','%s','%d','%f','%s','%s','%d');
        if ($square_version) {
            $insert['square_version'] = intval($square_version);
            $format[] = '%d';
        }

        $result = yatoon_db_insert($table, $insert, $format); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        if ($result) {
            wp_send_json_success(array(
                'message'   => __( 'Option added successfully', 'yatoon-booking-system' ),
                'option_id' => $wpdb->insert_id,
                'square_id' => $square_id,
            ));
        } else {
            wp_send_json_error(__( 'Failed to add option: ', 'yatoon-booking-system' ) . $wpdb->last_error);
        }
    }

        /**
     * AJAX: reorder service options by drag-drop
     */
    public function ajax_reorder_options() {
        check_ajax_referer('yatoon_option', 'nonce');
        if ( ! $this->can_manage_services() ) { wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' )); }

        $service_id = intval($_POST['service_id'] ?? 0);
        $order_raw  = $_POST['order'] ?? '[]'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $order      = json_decode($order_raw, true);

        if (!$service_id || !is_array($order)) {
            wp_send_json_error(__( 'Invalid data', 'yatoon-booking-system' ));
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_service_options' );

        foreach ($order as $sort_index => $option_id) {
            yatoon_db_update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                $table,
                array('sort_order' => $sort_index),
                array('id' => intval($option_id), 'service_id' => $service_id),
                array('%d'),
                array('%d', '%d')
            );
        }
        wp_send_json_success(array('message' => __( 'Order saved', 'yatoon-booking-system' )));
    }

    public function ajax_get_staff_services() {
        check_ajax_referer('yatoon_staff_services', 'nonce');

        if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }

        $staff_id = isset($_POST['staff_id']) ? intval($_POST['staff_id']) : 0;
        if (!$staff_id) {
            wp_send_json_error(array('message' => __( 'Invalid staff ID', 'yatoon-booking-system' )));
        }

        global $wpdb;
        $services_table = esc_sql( $wpdb->prefix . 'yatoon_services' );
        $staff_services_table = esc_sql( $wpdb->prefix . 'yatoon_staff_services' );
        $service_options_table = esc_sql( $wpdb->prefix . 'yatoon_service_options' );
        $services_exists = yatoon_db_get_var($wpdb->prepare('SHOW TABLES LIKE %s', $services_table));
        if ($services_exists !== $services_table) {
            wp_send_json_error(array('message' => __( 'Services table is missing. Please reactivate Yatoon once to rebuild tables.', 'yatoon-booking-system' )));
        }

        $service_columns = yatoon_db_get_col('SHOW COLUMNS FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $services_table . '', 0); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $select = array('id', 'name');
        $select[] = in_array('price', $service_columns, true) ? 'price' : '0 AS price';
        $select[] = in_array('duration_minutes', $service_columns, true) ? 'duration_minutes' : '60 AS duration_minutes';
        $where = in_array('is_active', $service_columns, true) ? 'WHERE is_active = 1' : '';
        $order = array();
        if (in_array('category', $service_columns, true)) { $order[] = 'category';
        }
        if (in_array('sort_order', $service_columns, true)) { $order[] = 'sort_order';
        }
        $order[] = 'name';

        $services = yatoon_db_get_results(
            'SELECT ' . implode(', ', $select) . ' FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $services_table . ' ' . $where . ' ORDER BY ' . implode(', ', $order)
        ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        if ($wpdb->last_error) {
            wp_send_json_error(array('message' => sprintf( __( 'Could not load services: %s', 'yatoon-booking-system' ), $wpdb->last_error )));
        }

        $assigned_ids       = array();
        $assigned_durations = array();
        $assigned_prices    = array();
        $option_duration_overrides = array();
        $staff_services_exists = yatoon_db_get_var($wpdb->prepare('SHOW TABLES LIKE %s', $staff_services_table));
        if ($staff_services_exists === $staff_services_table) {
            $assigned_rows = yatoon_db_get_results($wpdb->prepare('
                SELECT service_id, duration_minutes, price_override, option_duration_overrides
                FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $staff_services_table . '
                WHERE staff_id = %d
            ', $staff_id)); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            foreach ( (array) $assigned_rows as $assigned_row ) {
                $assigned_ids[] = (string) $assigned_row->service_id;
                $assigned_durations[ (string) $assigned_row->service_id ] = null !== $assigned_row->duration_minutes
                    ? absint( $assigned_row->duration_minutes )
                    : null;
                $assigned_prices[ (string) $assigned_row->service_id ] = null !== $assigned_row->price_override
                    ? (float) $assigned_row->price_override
                    : null;
                $decoded_overrides = json_decode( (string) ( $assigned_row->option_duration_overrides ?? '' ), true );
                $option_duration_overrides[ (string) $assigned_row->service_id ] = is_array( $decoded_overrides ) ? $decoded_overrides : array();
            }
        }

        $options_by_service = array();
        if ( yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $service_options_table ) ) === $service_options_table ) {
            $option_rows = yatoon_db_get_results(
                'SELECT id, service_id, name, duration_minutes, group_name, sort_order FROM ' . $service_options_table . ' ORDER BY service_id, group_name, sort_order, name'
            ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- fixed prefixed table name.
            foreach ( (array) $option_rows as $option_row ) {
                $sid = (string) absint( $option_row->service_id );
                if ( ! isset( $options_by_service[ $sid ] ) ) {
                    $options_by_service[ $sid ] = array();
                }
                $option_id = (string) absint( $option_row->id );
                $option_row->staff_duration_minutes = isset( $option_duration_overrides[ $sid ][ $option_id ] )
                    ? absint( $option_duration_overrides[ $sid ][ $option_id ] )
                    : null;
                $options_by_service[ $sid ][] = $option_row;
            }
        }

        // Mark assigned services
        foreach ($services as $service) {
            $service->assigned = in_array((string) $service->id, array_map('strval', (array) $assigned_ids), true);
            $service->staff_duration_minutes = $assigned_durations[ (string) $service->id ] ?? null;
            $service->staff_price_override = $assigned_prices[ (string) $service->id ] ?? null;
            $service->options = $options_by_service[ (string) $service->id ] ?? array();
        }

        wp_send_json_success(array('services' => $services));
    }

    /**
     * AJAX: update staff service list
     */
    public function ajax_update_staff_services() {
        check_ajax_referer('yatoon_staff_services', 'nonce');

        if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
            wp_send_json_error(array('message' => __( 'Permission denied', 'yatoon-booking-system' )));
        }

        $staff_id = isset($_POST['staff_id']) ? intval($_POST['staff_id']) : 0;
        $service_ids = isset($_POST['service_ids']) ? array_map('intval', $_POST['service_ids']) : array();
        $duration_input = isset($_POST['service_durations']) && is_array($_POST['service_durations'])
            ? wp_unslash($_POST['service_durations'])
            : array();
        $option_duration_input = isset($_POST['option_durations']) && is_array($_POST['option_durations'])
            ? wp_unslash($_POST['option_durations'])
            : array();
        $price_input = isset($_POST['service_prices']) && is_array($_POST['service_prices'])
            ? wp_unslash($_POST['service_prices'])
            : array();

        if (!$staff_id) {
            wp_send_json_error(array('message' => __( 'Invalid staff ID', 'yatoon-booking-system' )));
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_staff_services' );
        $options_table = esc_sql( $wpdb->prefix . 'yatoon_service_options' );

        $valid_options = array();
        if ( $service_ids ) {
            $service_ids = array_values( array_unique( array_filter( array_map( 'absint', $service_ids ) ) ) );
            $placeholders = implode( ',', array_fill( 0, count( $service_ids ), '%d' ) );
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $option_rows = yatoon_db_get_results( $wpdb->prepare(
                "SELECT id, service_id FROM `{$options_table}` WHERE service_id IN ({$placeholders})",
                ...$service_ids
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            foreach ( (array) $option_rows as $option_row ) {
                $valid_options[ (string) absint( $option_row->id ) ] = absint( $option_row->service_id );
            }
        }

        $overrides_by_service = array();
        foreach ( (array) $option_duration_input as $option_id => $duration ) {
            $option_key = (string) absint( $option_id );
            $custom_duration = absint( $duration );
            if ( ! isset( $valid_options[ $option_key ] ) || $custom_duration < 5 ) {
                continue;
            }
            $sid = (string) $valid_options[ $option_key ];
            $overrides_by_service[ $sid ][ $option_key ] = min( 1440, $custom_duration );
        }

        // Replace atomically: a failed insert must never leave the employee
        // without the service assignments that were saved before this request.
        if ( false === yatoon_db_query( 'START TRANSACTION' ) ) {
            wp_send_json_error( array( 'message' => __( 'Could not start the staff service save. No changes were made.', 'yatoon-booking-system' ) ) );
        }
        if ( false === yatoon_db_delete($table, array('staff_id' => $staff_id)) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            yatoon_db_query( 'ROLLBACK' );
            wp_send_json_error( array( 'message' => __( 'Could not update staff services. Existing settings were kept.', 'yatoon-booking-system' ) ) );
        }

        // Insert new associations
        foreach ($service_ids as $service_id) {
            $row = array(
                'staff_id' => $staff_id,
                'service_id' => $service_id,
            );
            $custom_duration = isset($duration_input[ $service_id ]) ? absint($duration_input[ $service_id ]) : 0;
            if ($custom_duration > 0) {
                $row['duration_minutes'] = min(1440, max(5, $custom_duration));
            }
            if ( isset( $price_input[ $service_id ] ) && '' !== trim( (string) $price_input[ $service_id ] ) ) {
                $row['price_override'] = round( max( 0, (float) $price_input[ $service_id ] ), 2 );
            }
            if ( ! empty( $overrides_by_service[ (string) $service_id ] ) ) {
                $row['option_duration_overrides'] = wp_json_encode( $overrides_by_service[ (string) $service_id ] );
            }
            if ( false === yatoon_db_insert($table, $row) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
                yatoon_db_query( 'ROLLBACK' );
                wp_send_json_error( array( 'message' => __( 'Could not save all staff services. Existing settings were kept.', 'yatoon-booking-system' ) ) );
            }
        }
        if ( false === yatoon_db_query( 'COMMIT' ) ) {
            yatoon_db_query( 'ROLLBACK' );
            wp_send_json_error( array( 'message' => __( 'Could not finish saving staff services. Please check the settings before retrying.', 'yatoon-booking-system' ) ) );
        }

        wp_send_json_success(array(
            'message' => __( 'Services updated successfully', 'yatoon-booking-system' ),
            'count' => count($service_ids),
        ));
    }

    /**
     * AJAX: Get Service
     */
    public function ajax_get_service() {
        check_ajax_referer('yatoon_service', 'nonce');

        if ( ! $this->can_manage_services() ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $service_id = absint( wp_unslash( $_POST['service_id'] ?? 0 ) );

        global $wpdb;
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
        $service = yatoon_db_get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_services WHERE id = %d",
            $service_id
        ));

        if ($service) {
            $service->image_crop = yatoon_service_image_crop( $service_id );
            wp_send_json_success($service);
        } else {
            wp_send_json_error(__( 'Service not found', 'yatoon-booking-system' ));
        }
    }

    /**
     * AJAX: Save Service (Add or Update)
     */
    public function ajax_save_service() {
        check_ajax_referer('yatoon_service', 'nonce');

        if ( ! $this->can_manage_services() ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $id = isset($_POST['id']) ? intval($_POST['id']) : 0;

        global $wpdb;

        $name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
        $description = sanitize_textarea_field( wp_unslash( $_POST['description'] ?? '' ) );
        $duration = absint( wp_unslash( $_POST['duration'] ?? 30 ) );
	        $price = (float) wp_unslash( $_POST['price'] ?? 0 );
	        $tax_rate = isset( $_POST['tax_rate'] ) && '' !== trim( (string) $_POST['tax_rate'] )
	            ? max( 0, min( 100, (float) $_POST['tax_rate'] ) )
	            : null;
	        $estimated_cost = isset( $_POST['estimated_cost'] ) ? max( 0, (float) $_POST['estimated_cost'] ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $category = sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) );
        $image_url = isset($_POST['image_url']) ? esc_url_raw( wp_unslash( $_POST['image_url'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
        $image_crop = array(
            'x'    => isset( $_POST['image_crop_x'] ) ? (float) $_POST['image_crop_x'] : 50, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
            'y'    => isset( $_POST['image_crop_y'] ) ? (float) $_POST['image_crop_y'] : 50, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
            'zoom' => isset( $_POST['image_crop_zoom'] ) ? (float) $_POST['image_crop_zoom'] : 1, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated
        );
        $is_active = absint( wp_unslash( $_POST['is_active'] ?? 0 ) );
        $is_addon_only = isset($_POST['is_addon_only']) ? intval($_POST['is_addon_only']) : 0;
        $require_policy = isset($_POST['require_policy']) ? intval($_POST['require_policy']) : 0;
        $require_consent = isset($_POST['require_consent']) ? intval($_POST['require_consent']) : 0;
        $allow_staff_select = isset($_POST['allow_staff_select']) ? intval($_POST['allow_staff_select']) : 1;
        $allow_design_upload = isset($_POST['allow_design_upload']) ? intval($_POST['allow_design_upload']) : 0;
        $is_featured = isset($_POST['is_featured']) ? intval($_POST['is_featured']) : 0;
        $buffer_before_min = isset($_POST['buffer_before_min']) ? max(0, intval($_POST['buffer_before_min'])) : 0;
        $buffer_after_min = isset($_POST['buffer_after_min']) ? max(0, intval($_POST['buffer_after_min'])) : 0;
        $processing_time_min = isset($_POST['processing_time_min']) ? max(0, intval($_POST['processing_time_min'])) : 0;
        $cleanup_time_min = isset($_POST['cleanup_time_min']) ? max(0, intval($_POST['cleanup_time_min'])) : 0;
        $min_lead_time_min = isset($_POST['min_lead_time_min']) ? max(0, intval($_POST['min_lead_time_min'])) : 0;

        if (empty($name) || $duration <= 0 || $price < 0) {
            wp_send_json_error(__( 'Invalid data: name, duration, and price are required', 'yatoon-booking-system' ));
        }

        $table = esc_sql( $wpdb->prefix . 'yatoon_services' );

        $required_service_columns = array( 'allow_design_upload', 'is_addon_only' );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        foreach ( $required_service_columns as $required_service_column ) {
            if ( ! yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $required_service_column ) ) ) {
                wp_send_json_error( __( 'The database upgrade is incomplete. Open Yatoon Operations and retry migrations.', 'yatoon-booking-system' ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            }
        }
        $data = array(
            'name' => $name,
            'description' => $description,
            'duration_minutes' => $duration,
			'price' => $price,
			'tax_rate' => $tax_rate,
			'estimated_cost' => $estimated_cost,
            'category' => $category,
            'image_url' => $image_url,
            'is_active' => $is_active,
            'is_addon_only' => $is_addon_only ? 1 : 0,
            'require_policy' => $require_policy ? 1 : 0,
            'require_consent' => $require_consent ? 1 : 0,
            'allow_staff_select' => $allow_staff_select ? 1 : 0,
            'allow_design_upload' => $allow_design_upload ? 1 : 0,
            'is_featured' => $is_featured ? 1 : 0,
            'buffer_before_min' => $buffer_before_min,
            'buffer_after_min' => $buffer_after_min,
            'processing_time_min' => $processing_time_min,
            'cleanup_time_min' => $cleanup_time_min,
            'min_lead_time_min' => $min_lead_time_min,
            'updated_at' => current_time('mysql'),
        );

        if ($id > 0) {
            // Update existing service
            $result = yatoon_db_update(
                $table,
                $data,
                array('id' => $id),
	                array('%s', '%s', '%d', '%f', '%f', '%f', '%s', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s'),
                array('%d')
            ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $message = 'Service updated successfully';
        } else {
            // Insert new service
            $data['square_id'] = 'custom_' . time();
            $data['created_at'] = current_time('mysql');

            // Get max sort_order
            // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $max_order = yatoon_db_get_var('SELECT MAX(sort_order) FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . '');
            $data['sort_order'] = ( $max_order ? $max_order : 0 ) + 1;

            $result = yatoon_db_insert($table, $data);
            $message = 'Service created successfully';
        }

        if ($result !== false) {
            $service_id = $id > 0 ? $id : $wpdb->insert_id;
            yatoon_save_service_image_crop( $service_id, $image_crop );
            if ( '' !== $category && class_exists( 'YATOON_Service_Categories' ) ) {
                YATOON_Service_Categories::register( $category );
            }
            wp_send_json_success(array('message' => $message, 'service_id' => $service_id));
        } else {
            $db_error = sanitize_text_field((string) $wpdb->last_error);
            wp_send_json_error($db_error ? 'Failed to save service: ' . $db_error : 'Failed to save service');
        }
    }

    /**
     * AJAX: Create an empty service category for later assignment.
     */
    public function ajax_add_service_category() {
        check_ajax_referer( 'yatoon_service_category', 'nonce' );

        if ( ! $this->can_manage_services() ) {
            wp_send_json_error( __( 'Permission denied', 'yatoon-booking-system' ) );
        }

        $category = isset( $_POST['category'] ) ? sanitize_text_field( wp_unslash( $_POST['category'] ) ) : '';
        if ( '' === $category ) {
            wp_send_json_error( __( 'Category is required', 'yatoon-booking-system' ) );
        }
        if ( ! class_exists( 'YATOON_Service_Categories' ) || ! YATOON_Service_Categories::register( $category ) ) {
            wp_send_json_error( __( 'That category already exists.', 'yatoon-booking-system' ) );
        }

        wp_send_json_success( array( 'category' => $category ) );
    }

    /** AJAX: save the shared booking and service-menu category order. */
    public function ajax_save_service_category_order() {
        check_ajax_referer( 'yatoon_service_category', 'nonce' );

        if ( ! $this->can_manage_services() ) {
            wp_send_json_error( __( 'Permission denied', 'yatoon-booking-system' ) );
        }

        $raw_order = isset( $_POST['categories'] ) && is_array( $_POST['categories'] )
            ? wp_unslash( $_POST['categories'] )
            : array();
        if ( count( $raw_order ) > 1000 ) {
            wp_send_json_error( __( 'Too many categories.', 'yatoon-booking-system' ) );
        }
        if ( ! class_exists( 'YATOON_Service_Categories' ) ) {
            wp_send_json_error( __( 'Category settings are unavailable.', 'yatoon-booking-system' ) );
        }

        $order = array_map( 'sanitize_text_field', $raw_order );
        wp_send_json_success( array( 'categories' => YATOON_Service_Categories::set_order( $order ) ) );
    }

    /**
     * AJAX: Replace the services assigned to a category in one atomic operation.
     *
     * Selected services are moved into the target category. Services currently
     * in the category but omitted from the selection are left uncategorized;
     * service records themselves are never deleted.
     */
    public function ajax_set_service_category_members() {
        check_ajax_referer( 'yatoon_service_category', 'nonce' );

        if ( ! $this->can_manage_services() ) {
            wp_send_json_error( __( 'Permission denied', 'yatoon-booking-system' ) );
        }

        $category        = isset( $_POST['category'] ) ? sanitize_text_field( wp_unslash( $_POST['category'] ) ) : '';
        $category_length = function_exists( 'mb_strlen' ) ? mb_strlen( $category, 'UTF-8' ) : strlen( $category );
        $raw_ids         = isset( $_POST['service_ids'] ) && is_array( $_POST['service_ids'] )
            ? wp_unslash( $_POST['service_ids'] )
            : array();
        $ids             = array_values( array_unique( array_filter( array_map( 'absint', $raw_ids ) ) ) );

        if ( '' === $category || $category_length > 100 ) {
            wp_send_json_error( __( 'A valid category is required.', 'yatoon-booking-system' ) );
        }
        if ( count( $ids ) > 10000 ) {
            wp_send_json_error( __( 'Too many services were selected.', 'yatoon-booking-system' ) );
        }

        $categories = class_exists( 'YATOON_Service_Categories' ) ? YATOON_Service_Categories::all() : array();
        if ( ! in_array( $category, $categories, true ) ) {
            wp_send_json_error( __( 'That category no longer exists. Refresh the page and try again.', 'yatoon-booking-system' ) );
        }

        global $wpdb;
        $table       = esc_sql( $wpdb->prefix . 'yatoon_services' );
        // Identifiers cannot be value-bound before WordPress 6.2. Prepare all
        // values against a fixed table token, then replace only that token with
        // the fixed, escaped plugin table identifier.
        $current_ids = array_map(
            'intval',
            (array) yatoon_db_get_col(
                str_replace(
                    '`yatoon_services`',
                    '`' . $table . '`',
                    $wpdb->prepare( 'SELECT id FROM `yatoon_services` WHERE category = %s', $category )
                )
            )
        );
        $available_ids = array_map(
            'intval',
            (array) yatoon_db_get_col(
                str_replace( '`yatoon_services`', '`' . $table . '`', 'SELECT id FROM `yatoon_services`' )
            )
        );
        $valid_ids = array_values( array_intersect( $ids, $available_ids ) );

        $started = false !== yatoon_db_query( 'START TRANSACTION' );
        $now     = current_time( 'mysql' );
        $cleared = yatoon_db_update(
            $table,
            array( 'category' => '', 'updated_at' => $now ),
            array( 'category' => $category ),
            array( '%s', '%s' ),
            array( '%s' )
        );
        $assigned = 0;

        if ( false !== $cleared && $valid_ids ) {
            foreach ( $valid_ids as $valid_id ) {
                $updated = yatoon_db_update(
                    $table,
                    array( 'category' => $category, 'updated_at' => $now ),
                    array( 'id' => $valid_id ),
                    array( '%s', '%s' ),
                    array( '%d' )
                );
                if ( false === $updated ) {
                    $assigned = false;
                    break;
                }
                $assigned += $updated;
            }
        }

        if ( false === $cleared || false === $assigned ) {
            if ( $started ) {
                yatoon_db_query( 'ROLLBACK' );
            }
            wp_send_json_error( __( 'Failed to update category services.', 'yatoon-booking-system' ) );
        }
        if ( $started && false === yatoon_db_query( 'COMMIT' ) ) {
            yatoon_db_query( 'ROLLBACK' );
            wp_send_json_error( __( 'Failed to save category services.', 'yatoon-booking-system' ) );
        }

        if ( class_exists( 'YATOON_Service_Categories' ) ) {
            YATOON_Service_Categories::register( $category );
        }

        wp_send_json_success(
            array(
                'category' => $category,
                'assigned' => count( $valid_ids ),
                'removed'  => count( array_diff( $current_ids, $valid_ids ) ),
            )
        );
    }

    /**
     * AJAX: Rename all services in a category.
     */
    public function ajax_rename_service_category() {
        check_ajax_referer('yatoon_service_category', 'nonce');

        if ( ! $this->can_manage_services() ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $old_category = isset($_POST['old_category']) ? sanitize_text_field(wp_unslash($_POST['old_category'])) : '';
        $new_category = isset($_POST['new_category']) ? sanitize_text_field(wp_unslash($_POST['new_category'])) : '';

        if ($old_category === '' || $new_category === '') {
            wp_send_json_error(__( 'Category names are required', 'yatoon-booking-system' ));
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_services' );
        $result = yatoon_db_update(
            $table,
            array(
                'category' => $new_category,
                'updated_at' => current_time('mysql'),
            ),
            array('category' => $old_category),
            array('%s', '%s'),
            array('%s')
        );

        if ($result !== false) {
            if ( class_exists( 'YATOON_Service_Categories' ) ) {
                YATOON_Service_Categories::rename( $old_category, $new_category );
            }
            wp_send_json_success(array('updated' => (int) $result));
        }

        wp_send_json_error(__( 'Failed to rename category', 'yatoon-booking-system' ));
    }

    /**
     * AJAX: Delete a category by clearing it from services.
     */
    public function ajax_delete_service_category() {
        check_ajax_referer('yatoon_service_category', 'nonce');

        if ( ! $this->can_manage_services() ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $category = isset($_POST['category']) ? sanitize_text_field(wp_unslash($_POST['category'])) : '';

        if ($category === '') {
            wp_send_json_error(__( 'Category is required', 'yatoon-booking-system' ));
        }

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_services' );
        $result = yatoon_db_update(
            $table,
            array(
                'category' => '',
                'updated_at' => current_time('mysql'),
            ),
            array('category' => $category),
            array('%s', '%s'),
            array('%s')
        );

        if ($result !== false) {
            if ( class_exists( 'YATOON_Service_Categories' ) ) {
                YATOON_Service_Categories::remove( $category );
            }
            wp_send_json_success(array('updated' => (int) $result));
        }

        wp_send_json_error(__( 'Failed to delete category', 'yatoon-booking-system' ));
    }

    public function ajax_save_service_images() {
        check_ajax_referer('yatoon_service', 'nonce');
        if ( ! $this->can_manage_services() ) { wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $service_id = absint($_POST['service_id'] ?? 0);
        if (!$service_id) { wp_send_json_error(__( 'Missing service ID', 'yatoon-booking-system' ));
        }

        $images = isset($_POST['images']) ? (array) $_POST['images'] : array();

        global $wpdb;
        $table = esc_sql( $wpdb->prefix . 'yatoon_service_images' );

        // Replace all images for this service
        yatoon_db_delete($table, array('service_id' => $service_id));

        foreach ($images as $i => $img) {
            $url     = esc_url_raw(wp_unslash($img['url'] ?? ''));
            $caption = sanitize_text_field(wp_unslash($img['caption'] ?? ''));
            if (!$url) { continue;
            }
            yatoon_db_insert($table, array(
                'service_id' => $service_id,
                'image_url'  => $url,
                'caption'    => $caption,
                'sort_order' => intval($i),
            ));
        }

        wp_send_json_success(array('saved' => count($images)));
    }

    public function ajax_get_service_images() {
        check_ajax_referer('yatoon_service', 'nonce');
        if ( ! $this->can_manage_services() ) { wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $service_id = absint($_GET['service_id'] ?? $_POST['service_id'] ?? 0);
        if (!$service_id) { wp_send_json_success(array('images' => array()));
        }

        global $wpdb;
        $table  = esc_sql( $wpdb->prefix . 'yatoon_service_images' );
        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- Table name is derived from the fixed WordPress prefix.
        $images = yatoon_db_get_results($wpdb->prepare(
            'SELECT id, image_url, caption, sort_order FROM ' . /* phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is derived from $wpdb->prefix and a fixed suffix. */ $table . ' WHERE service_id = %d ORDER BY sort_order ASC',
            $service_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

        wp_send_json_success(array('images' => $images));
    }

    /**
     * AJAX: Toggle Service Active Status
     */
    public function ajax_toggle_service() {
        check_ajax_referer('yatoon_service', 'nonce');

        if ( ! $this->can_manage_services() ) {
            wp_send_json_error(__( 'Permission denied', 'yatoon-booking-system' ));
        }

        $service_id = absint( wp_unslash( $_POST['service_id'] ?? 0 ) );
        $is_active = absint( wp_unslash( $_POST['is_active'] ?? 0 ) );

        global $wpdb;
        $result = yatoon_db_update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prefix . 'yatoon_services',
            array('is_active' => $is_active),
            array('id' => $service_id)
        );

        if ($result !== false) {
            wp_send_json_success();
        } else {
            wp_send_json_error(__( 'Failed to update status', 'yatoon-booking-system' ));
        }
    }
}
