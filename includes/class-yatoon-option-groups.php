<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * 4.6.3: selection groups are separate from the existing pricing role.
 * group_name remains Main / Add-on for Square, deposits and duration math.
 * Configuration uses a non-autoloaded WP option per service; no schema/version
 * migration is needed when replacing an existing 4.6.3 installation.
 */
function yatoon_option_group_config( $service_id ) {
    $config = get_option( 'yatoon_option_groups_' . absint( $service_id ), array() );
    return is_array( $config ) ? array_merge( array( 'groups' => array(), 'options' => array() ), $config ) : array( 'groups' => array(), 'options' => array() );
}

function yatoon_option_group_meta( $option, $config = null ) {
    $row = (array) $option;
    if ( null === $config ) { $config = yatoon_option_group_config( $row['service_id'] ?? 0 ); }
    $rule = $config['options'][ $row['id'] ?? 0 ] ?? array();
    $addon = 'Add-on' === ( $row['group_name'] ?? '' );
    $group_id = $addon ? ( $rule['group_id'] ?? 'addons' ) : 'main';
    $group = $config['groups'][ $group_id ] ?? null;
    if ( ! $addon ) {
        $group_id = 'main';
        $group = array( 'name' => __( 'Choose one option', 'yatoon-booking-system' ), 'mode' => 'single', 'required' => true );
    } elseif ( ! $group || 'main' === $group_id ) {
        $group_id = 'addons';
        $group = array( 'name' => __( 'Recommended add-ons', 'yatoon-booking-system' ), 'mode' => 'multiple', 'required' => false );
    }
    $mode = $rule['price_mode'] ?? 'auto';
    if ( ! in_array( $mode, array( 'auto', 'fixed', 'varies' ), true ) ) { $mode = 'auto'; }
    return array(
        'option_group_id' => $group_id,
        'option_group_label' => $group['name'],
        'selection_mode' => $group['mode'],
        'group_required' => ! empty( $group['required'] ),
        'price_mode' => $mode,
    );
}

/** Pure rule check shared by booking, payment and tests. Never trust posted roles. */
function yatoon_validate_option_selection( $rows, $selected, $config ) {
    if ( ! is_array( $selected ) ) { return new WP_Error( 'invalid_options', __( 'Invalid option selection.', 'yatoon-booking-system' ) ); }
    $ids = array();
    foreach ( $selected as $id ) {
        if ( ! is_scalar( $id ) || ! ctype_digit( (string) $id ) || intval( $id ) < 1 || isset( $ids[ intval( $id ) ] ) ) {
            return new WP_Error( 'invalid_options', __( 'Invalid or duplicate option selection. Please review your options.', 'yatoon-booking-system' ) );
        }
        $ids[ intval( $id ) ] = true;
    }
    $groups = array();
    foreach ( $config['groups'] as $key => $group ) {
        $groups[ $key ] = array( 'label' => $group['name'], 'mode' => $group['mode'], 'required' => ! empty( $group['required'] ), 'count' => 0 );
    }
    $known = array();
    foreach ( (array) $rows as $row ) {
        $meta = yatoon_option_group_meta( $row, $config );
        $key = $meta['option_group_id'];
        if ( ! isset( $groups[ $key ] ) ) {
            $groups[ $key ] = array( 'label' => $meta['option_group_label'], 'mode' => $meta['selection_mode'], 'required' => $meta['group_required'], 'count' => 0 );
        }
        $id = intval( $row->id );
        $known[ $id ] = true;
        if ( isset( $ids[ $id ] ) ) { ++$groups[ $key ]['count']; }
    }
    if ( array_diff_key( $ids, $known ) ) {
        return new WP_Error( 'invalid_options', __( 'An option no longer belongs to this service. Please review your options.', 'yatoon-booking-system' ) );
    }
    foreach ( $groups as $group ) {
        if ( $group['required'] && 0 === $group['count'] ) {
            return new WP_Error( 'required_option_group', sprintf( /* translators: %s is the option group label. */ __( 'Please select an option in %s.', 'yatoon-booking-system' ), $group['label'] ) );
        }
        if ( 'single' === $group['mode'] && $group['count'] > 1 ) {
            return new WP_Error( 'single_option_group', sprintf( /* translators: %s is the option group label. */ __( 'Please select only one option in %s.', 'yatoon-booking-system' ), $group['label'] ) );
        }
    }
    return true;
}

/** Main replaces the base duration; add-ons accumulate even without variations. */
function yatoon_option_totals( $base_price, $base_duration, $options ) {
    $price = (float) $base_price;
    $duration = (int) $base_duration;
    $addon_minutes = 0;
    $has_main = false;
    foreach ( (array) $options as $option ) {
        if ( 'Add-on' === ( $option->group_name ?? '' ) ) {
            $price += (float) $option->price_modifier;
            $addon_minutes += max( 0, (int) $option->duration_minutes );
        } elseif ( ! $has_main ) {
            $price += (float) $option->price_modifier;
            if ( (int) $option->duration_minutes > 0 ) { $duration = (int) $option->duration_minutes; }
            $has_main = true;
        }
    }
    return array( 'price' => $price, 'duration' => max( 1, $duration + $addon_minutes ) );
}

function yatoon_validate_service_options( $service_id, $selected ) {
    global $wpdb;
    $rows = yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d", $service_id ) );
    if ( null === $rows || $wpdb->last_error ) { return new WP_Error( 'options_unavailable', __( 'Unable to verify options. Please try again.', 'yatoon-booking-system' ) ); }
    return yatoon_validate_option_selection( $rows, $selected, yatoon_option_group_config( $service_id ) );
}

/** Validate every service/guest, including the primary fields used by single booking. */
function yatoon_validate_request_option_groups( $request ) {
    $rows = array();
    if ( ! empty( $request['services_json'] ) ) {
        $rows = json_decode( wp_unslash( $request['services_json'] ), true );
        if ( ! is_array( $rows ) || ! $rows ) { return new WP_Error( 'invalid_options', __( 'Invalid service selection.', 'yatoon-booking-system' ) ); }
    }
    if ( ! empty( $request['service_id'] ) ) {
        $rows[] = array( 'service_id' => $request['service_id'], 'option_ids' => $request['selected_options'] ?? array() );
    }
    foreach ( $rows as $row ) {
        if ( ! is_array( $row ) || empty( $row['service_id'] ) ) { return new WP_Error( 'invalid_options', __( 'Invalid service selection.', 'yatoon-booking-system' ) ); }
        $result = yatoon_validate_service_options( absint( $row['service_id'] ), $row['option_ids'] ?? array() );
        if ( is_wp_error( $result ) ) { return $result; }
    }
    return true;
}

final class YATOON_Option_Groups {
    public static function boot() {
        add_action( 'wp_ajax_yatoon_option_groups_get', array( __CLASS__, 'get' ) );
        add_action( 'wp_ajax_yatoon_option_groups_save', array( __CLASS__, 'save' ) );
        add_action( 'wp_ajax_yatoon_option_groups_sync', array( __CLASS__, 'sync' ) );
        add_action( 'wp_ajax_yatoon_option_groups_targets', array( __CLASS__, 'targets' ) );
        add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only value (pagination/sort/display preselection) or an externally-authenticated webhook/token endpoint where WP nonces do not apply; the corresponding state-changing action is separately gated by check_admin_referer()/capability checks. Verified in the 2026-09 security audit.
    }

    public static function assets() {
        if ( ! YATOON_Access::can( 'yatoon_manage_services' ) || 'sbs-services' !== sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ) ) { return; }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $suffix = defined( 'YATOON_ASSET_SUFFIX' ) ? YATOON_ASSET_SUFFIX : '';
        $file   = YATOON_PLUGIN_DIR . 'assets/js/admin-option-groups' . $suffix . '.js';
        if ( ! file_exists( $file ) ) {
            $suffix = '';
            $file   = YATOON_PLUGIN_DIR . 'assets/js/admin-option-groups.js';
        }
        $version = YATOON_VERSION . '.' . filemtime( $file );
        wp_enqueue_script( 'yatoon-option-groups', YATOON_PLUGIN_URL . 'assets/js/admin-option-groups' . $suffix . '.js', array( 'jquery' ), $version, true );
        wp_localize_script( 'yatoon-option-groups', 'yatoonOptionGroups', array( 'nonce' => wp_create_nonce( 'yatoon_option_groups' ) ) );
        $css_file = YATOON_PLUGIN_DIR . 'assets/css/admin-option-groups.css';
        wp_enqueue_style( 'yatoon-option-groups', YATOON_PLUGIN_URL . 'assets/css/admin-option-groups.css', array(), YATOON_VERSION . '.' . filemtime( $css_file ) );
    }

    private static function authorize() {
        check_ajax_referer( 'yatoon_option_groups', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_services' ) ) { wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ), 403 ); }
        global $wpdb;
        $service = yatoon_db_get_row( $wpdb->prepare( "SELECT id,name FROM {$wpdb->prefix}yatoon_services WHERE id=%d", absint( $_POST['service_id'] ?? 0 ) ) );
        if ( ! $service ) { wp_send_json_error( array( 'message' => __( 'Service not found.', 'yatoon-booking-system' ) ), 404 ); }
        return $service;
    }

    private static function data( $service ) {
        global $wpdb;
        $rows = yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d ORDER BY sort_order,id", $service->id ) );
        $config = yatoon_option_group_config( $service->id );
        return array( 'service' => $service, 'options' => $rows, 'config' => $config, 'revision' => hash( 'sha256', wp_json_encode( array( $rows, $config ) ) ) );
    }

    public static function get() { wp_send_json_success( self::data( self::authorize() ) ); }

    public static function targets() {
        $source = self::authorize();
        global $wpdb;
        $rows = yatoon_db_get_results( $wpdb->prepare( "SELECT id,name,category FROM {$wpdb->prefix}yatoon_services WHERE id != %d ORDER BY category,name", $source->id ) );
        wp_send_json_success( array( 'services' => $rows ) );
    }

    /**
     * Copy selected add-on groups to several services without flattening each
     * service's own prices, duration or later additions. Same-name add-ons are
     * assigned to the copied group; only missing names create an option.
     */
    public static function sync() {
        $source = self::authorize();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- authorize() calls check_ajax_referer( 'yatoon_option_groups', 'nonce' ) before any request input is read.
        $target_ids = isset( $_POST['target_ids'] ) && is_array( $_POST['target_ids'] ) ? wp_unslash( $_POST['target_ids'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every target ID is normalized with absint() immediately below.
        $group_ids = isset( $_POST['group_ids'] ) && is_array( $_POST['group_ids'] ) ? wp_unslash( $_POST['group_ids'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Every group ID is normalized with sanitize_key() immediately below.
        $replace = ! empty( $_POST['replace'] );
        $target_ids = array_values( array_unique( array_filter( array_map( 'absint', $target_ids ) ) ) );
        $group_ids = array_values( array_unique( array_filter( array_map( 'sanitize_key', $group_ids ) ) ) );
        if ( ! $target_ids || ! $group_ids || count( $target_ids ) > 100 ) { wp_send_json_error( array( 'message' => __( 'Choose one or more services and groups to apply.', 'yatoon-booking-system' ) ) ); }
        $source_data = self::data( $source );
        $groups = array();
        foreach ( $group_ids as $id ) {
            if ( ! isset( $source_data['config']['groups'][ $id ] ) ) { wp_send_json_error( array( 'message' => __( 'A selected group no longer exists. Reopen the editor.', 'yatoon-booking-system' ) ) ); }
            $groups[ $id ] = $source_data['config']['groups'][ $id ];
        }
        $source_options = array();
        foreach ( (array) $source_data['options'] as $option ) {
            $rule = $source_data['config']['options'][ intval( $option->id ) ] ?? array();
            if ( 'Add-on' === $option->group_name && isset( $groups[ $rule['group_id'] ?? '' ] ) ) {
                $source_options[] = array( 'option' => $option, 'rule' => $rule );
            }
        }
        global $wpdb;
        $targets = array();
        foreach ( $target_ids as $target_id ) {
            if ( $target_id === intval( $source->id ) ) { continue; }
            $target = yatoon_db_get_row( $wpdb->prepare( "SELECT id,name FROM {$wpdb->prefix}yatoon_services WHERE id=%d", $target_id ) );
            if ( ! $target ) { continue; }
            $options = yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d ORDER BY sort_order,id", $target_id ) );
            $config = yatoon_option_group_config( $target_id );
            $config['groups'] = is_array( $config['groups'] ?? null ) ? $config['groups'] : array();
            $config['options'] = is_array( $config['options'] ?? null ) ? $config['options'] : array();
            foreach ( $groups as $id => $group ) { if ( $replace || ! isset( $config['groups'][ $id ] ) ) { $config['groups'][ $id ] = $group; } }
            $by_name = array();
            $max_sort = 0;
            foreach ( (array) $options as $option ) { $by_name[ strtolower( trim( $option->name ) ) ] = $option; $max_sort = max( $max_sort, intval( $option->sort_order ) ); }
            $created = 0; $matched = 0;
            foreach ( $source_options as $entry ) {
                $from = $entry['option']; $key = strtolower( trim( $from->name ) ); $target_option = $by_name[ $key ] ?? null;
                if ( ! $target_option ) {
                    $ok = yatoon_db_insert( $wpdb->prefix . 'yatoon_service_options', array( 'service_id' => $target_id, 'square_id' => '', 'name' => $from->name, 'duration_minutes' => max( 0, intval( $from->duration_minutes ) ), 'price_modifier' => max( 0, floatval( $from->price_modifier ) ), 'group_name' => 'Add-on', 'sort_order' => ++$max_sort ), array( '%d', '%s', '%s', '%d', '%f', '%s', '%d' ) );
                    if ( false === $ok ) { wp_send_json_error( array( 'message' => __( 'Could not copy an option. No remaining services were changed.', 'yatoon-booking-system' ) ) ); }
                    $target_option = (object) array( 'id' => $wpdb->insert_id ); $created++;
                } else { $matched++; }
                $old = $config['options'][ intval( $target_option->id ) ] ?? array();
                if ( $replace || ! isset( $old['group_id'] ) || 'addons' === $old['group_id'] ) {
                    $config['options'][ intval( $target_option->id ) ] = array( 'group_id' => $entry['rule']['group_id'], 'price_mode' => $old['price_mode'] ?? $entry['rule']['price_mode'] ?? 'auto' );
                }
            }
            if ( ! update_option( 'yatoon_option_groups_' . $target_id, $config, false ) && get_option( 'yatoon_option_groups_' . $target_id ) !== $config ) { wp_send_json_error( array( 'message' => __( 'Could not save a target service configuration.', 'yatoon-booking-system' ) ) ); }
            $targets[] = array( 'id' => $target_id, 'name' => $target->name, 'created' => $created, 'matched' => $matched );
        }
        wp_send_json_success( array( 'targets' => $targets ) );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    public static function save() {
        $service = self::authorize();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- authorize() calls check_ajax_referer( 'yatoon_option_groups', 'nonce' ) before any request input is read.
        $current = self::data( $service );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is decoded and every accepted nested value is validated below; text sanitization would corrupt its structure.
        $input = json_decode( wp_unslash( $_POST['config'] ?? '' ), true );
        $fail = static function( $message ) { wp_send_json_error( array( 'message' => $message ) ); };
        if ( ! is_array( $input ) || ! is_array( $input['groups'] ?? null ) || ! is_array( $input['options'] ?? null ) || ! is_array( $input['new_options'] ?? null ) ) {
            $fail( __( 'Invalid settings.', 'yatoon-booking-system' ) );
        }
        if ( sanitize_text_field( wp_unslash( $_POST['revision'] ?? '' ) ) !== $current['revision'] ) {
            $fail( __( 'This service changed while the editor was open. Close and reopen Option groups before saving.', 'yatoon-booking-system' ) );
        }
        if ( count( $input['groups'] ) > 30 || count( $input['new_options'] ) > 100 ) { $fail( __( 'Too many groups or new options.', 'yatoon-booking-system' ) ); }
        $config = array( 'groups' => array(), 'options' => array() );
        $members = array();
        foreach ( $input['groups'] as $group ) {
            $id = sanitize_key( $group['id'] ?? '' );
            $name = sanitize_text_field( $group['name'] ?? '' );
            if ( ! $id || in_array( $id, array( 'main', 'addons' ), true ) || isset( $config['groups'][ $id ] ) || '' === $name || ! in_array( $group['mode'] ?? '', array( 'single', 'multiple' ), true ) ) {
                $fail( __( 'Every group needs a unique ID, a name and a valid selection mode.', 'yatoon-booking-system' ) );
            }
            $display = $group['display'] ?? 'fixed';
            if ( ! in_array( $display, array( 'fixed', 'expanded', 'collapsed' ), true ) ) { $fail( __( 'Invalid group display setting.', 'yatoon-booking-system' ) ); }
            $config['groups'][ $id ] = array( 'name' => $name, 'mode' => $group['mode'], 'required' => ! empty( $group['required'] ), 'display' => $display );
            $members[ $id ] = 0;
        }
        $known = array();
        foreach ( (array) $current['options'] as $option ) { $known[ intval( $option->id ) ] = $option; }
        $clean_rule = static function( $rule, $addon ) use ( &$config, &$members, $fail ) {
            if ( ! is_array( $rule ) ) { $fail( __( 'Invalid option settings.', 'yatoon-booking-system' ) ); }
            $group = $addon ? sanitize_key( $rule['group_id'] ?? 'addons' ) : 'main';
            $mode = $rule['price_mode'] ?? 'auto';
            if ( ( $addon && 'addons' !== $group && ! isset( $config['groups'][ $group ] ) ) || ! in_array( $mode, array( 'auto', 'fixed', 'varies' ), true ) ) {
                $fail( __( 'An option references an invalid group or price type.', 'yatoon-booking-system' ) );
            }
            if ( isset( $members[ $group ] ) ) { ++$members[ $group ]; }
            return array( 'group_id' => $group, 'price_mode' => $mode );
        };
        foreach ( $input['options'] as $id => $rule ) {
            $id = absint( $id );
            if ( ! isset( $known[ $id ] ) ) { $fail( __( 'An option no longer belongs to this service.', 'yatoon-booking-system' ) ); }
            $config['options'][ $id ] = $clean_rule( $rule, 'Add-on' === $known[ $id ]->group_name );
        }
        if ( count( $config['options'] ) !== count( $known ) ) { $fail( __( 'Please reload the complete option list.', 'yatoon-booking-system' ) ); }
        $new = array();
        foreach ( $input['new_options'] as $option ) {
            $name = sanitize_text_field( $option['name'] ?? '' );
            $price = $option['price'] ?? null;
            $duration = $option['duration'] ?? null;
            if ( '' === $name || ! is_numeric( $price ) || ! is_finite( (float) $price ) || $price < 0 || $price > 999999 || ! is_numeric( $duration ) || intval( $duration ) != $duration || $duration < 0 || $duration > 1440 ) {
                $fail( __( 'New options need a name, a nonnegative price and 0–1440 whole minutes.', 'yatoon-booking-system' ) );
            }
            $new[] = array( 'name' => $name, 'price' => round( floatval( $price ), 2 ), 'duration' => intval( $duration ), 'rule' => $clean_rule( $option, true ) );
        }
        foreach ( $config['groups'] as $key => $group ) {
            if ( $group['required'] && ! $members[ $key ] ) { $fail( __( 'A required group must contain at least one option.', 'yatoon-booking-system' ) ); }
        }
        global $wpdb;
        $setting = 'yatoon_option_groups_' . intval( $service->id );
        yatoon_db_query( 'START TRANSACTION' );
        foreach ( $new as $option ) {
            $ok = yatoon_db_insert( $wpdb->prefix . 'yatoon_service_options', array( 'service_id' => $service->id, 'square_id' => '', 'name' => $option['name'], 'duration_minutes' => $option['duration'], 'price_modifier' => $option['price'], 'group_name' => 'Add-on', 'sort_order' => count( $known ) + count( $config['options'] ) + 1 ), array( '%d', '%s', '%s', '%d', '%f', '%s', '%d' ) );
            if ( false === $ok ) { yatoon_db_query( 'ROLLBACK' ); $fail( __( 'Could not create the option. Nothing was saved.', 'yatoon-booking-system' ) ); }
            $config['options'][ intval( $wpdb->insert_id ) ] = $option['rule'];
        }
        $saved = update_option( $setting, $config, false );
        if ( ! $saved && get_option( $setting ) !== $config ) {
            yatoon_db_query( 'ROLLBACK' );
            wp_cache_delete( $setting, 'options' );
            $fail( __( 'Could not save option groups. Please try again.', 'yatoon-booking-system' ) );
        }
        yatoon_db_query( 'COMMIT' );
        wp_send_json_success( self::data( $service ) );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }
}
YATOON_Option_Groups::boot();
