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

/** Import provenance is independent of editable display-group settings. */
function yatoon_square_modifier_binding( $option ) {
    $row = (array) $option;
    $state = get_option( 'yatoon_square_modifier_bindings_' . absint( $row['service_id'] ?? 0 ), array() );
    return $state['options'][ absint( $row['id'] ?? 0 ) ] ?? null;
}

function yatoon_request_has_variable_square_addon( $request ) {
    $rows = json_decode( wp_unslash( $request['services_json'] ?? '' ), true );
    if ( ! is_array( $rows ) ) { $rows = array(); }
    $rows[] = array( 'service_id' => $request['service_id'] ?? 0, 'option_ids' => $request['selected_options'] ?? array() );
    foreach ( $rows as $row ) {
        if ( ! is_array( $row ) ) { continue; }
        $ids = $row['option_ids'] ?? array();
        if ( is_string( $ids ) ) { $ids = json_decode( wp_unslash( $ids ), true ); }
        $state = get_option( 'yatoon_square_modifier_bindings_' . absint( $row['service_id'] ?? 0 ), array() );
        foreach ( (array) $ids as $id ) { if ( is_scalar( $id ) && ! empty( $state['options'][ absint( $id ) ]['price_varies'] ) ) { return true; } }
    }
    return false;
}

/** Square modifiers are offered as website add-ons only when the owner turns this on. */
function yatoon_square_modifier_addons_enabled() {
    return '1' === (string) get_option( 'yatoon_square_modifier_addons', '' );
}

/** Imported Square data is only offered for a current, verified connection. */
function yatoon_square_modifier_binding_available( $binding ) {
    $location_id = (string) get_option( 'yatoon_square_location_id', '' );
    return ! empty( $binding['available'] ) && $location_id !== ''
        && $location_id === (string) ( $binding['location_id'] ?? '' )
        && strtoupper( (string) get_option( 'yatoon_currency', 'USD' ) ) === ( $binding['currency'] ?? '' )
        && (int) ( $binding['verified_at'] ?? 0 ) > time() - 2 * DAY_IN_SECONDS;
}

function yatoon_option_available( $option ) {
    $row = (array) $option;
    $binding = yatoon_square_modifier_binding( $row );
    $platform = (string) get_option( 'yatoon_active_platform', 'local' );
    if ( 'vagaro' === $platform ) {
        // Only informational choices can be sent in an appointment note. Use a linked
        // Vagaro service for any combination that changes the duration or price.
        $config = yatoon_option_group_config( $row['service_id'] ?? 0 );
        return null === $binding && 'Add-on' === ( $row['group_name'] ?? '' )
            && empty( $row['square_id'] ) && 0 === (int) ( $row['duration_minutes'] ?? 0 )
            && 0.0 === (float) ( $row['price_modifier'] ?? 0 )
            && 'varies' !== ( $config['options'][ $row['id'] ?? 0 ]['price_mode'] ?? '' );
    }
    if ( null === $binding ) { return true; }
    return 'square' === $platform && yatoon_square_modifier_addons_enabled()
        && yatoon_square_modifier_binding_available( $binding )
        && 'Add-on' === ( $row['group_name'] ?? '' ) && empty( $row['square_id'] )
        && (int) ( $row['duration_minutes'] ?? -1 ) === (int) ( $binding['duration_minutes'] ?? -2 )
        && abs( (float) ( $row['price_modifier'] ?? -1 ) - (float) ( $binding['price'] ?? -2 ) ) < 0.000001;
}

function yatoon_available_options( $rows ) {
    return array_values( array_filter( (array) $rows, 'yatoon_option_available' ) );
}

/** Option-group settings sent to the booking page: drop Square add-on groups that have nothing selectable. */
function yatoon_public_option_groups( $service_id ) {
    $groups = yatoon_option_group_config( $service_id )['groups'];
    $state = 'square' === get_option( 'yatoon_active_platform', 'local' ) && yatoon_square_modifier_addons_enabled() ? get_option( 'yatoon_square_modifier_bindings_' . absint( $service_id ), array() ) : array();
    $live = array();
    foreach ( (array) ( $state['options'] ?? array() ) as $binding ) {
        if ( yatoon_square_modifier_binding_available( $binding ) && ! empty( $binding['list_id'] ) ) { $live[ 'sqmod_' . substr( hash( 'sha256', (string) $binding['list_id'] ), 0, 20 ) ] = true; }
    }
    foreach ( array_keys( (array) $groups ) as $key ) {
        if ( 0 === strpos( (string) $key, 'sqmod_' ) && ! isset( $live[ $key ] ) ) { unset( $groups[ $key ] ); }
    }
    return $groups;
}

/** Square sets this service variation's price at checkout ("Variable price" in Square). */
function yatoon_square_variable_price( $square_id ) {
    return 'variable' === yatoon_square_variation_pricing( $square_id );
}

/** 'variable' or 'fixed' as Square last reported this service variation's price type, '' when unknown. */
function yatoon_square_variation_pricing( $square_id ) {
    $key = (string) $square_id;
    $map = '' !== $key ? get_option( 'yatoon_square_variation_pricing', array() ) : array();
    if ( is_array( $map ) && isset( $map[ $key ] ) ) { return 'variable' === $map[ $key ] ? 'variable' : 'fixed'; }
    // Variable-price variations recorded by the first 4.12.0 test builds, until the next catalog read.
    $legacy = '' !== $key ? get_option( 'yatoon_square_variable_variations', array() ) : array();
    return ( is_array( $legacy ) && isset( $legacy[ $key ] ) ) ? 'variable' : '';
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
    $binding = yatoon_square_modifier_binding( $row );
    if ( $binding ) { $mode = ! empty( $binding['price_varies'] ) ? 'varies' : 'fixed'; }
    // "Legacy / automatic" follows Square's price type; an explicit Fixed or Price varies choice wins.
    elseif ( 'auto' === $mode && '' !== ( $square_pricing = yatoon_square_variation_pricing( $row['square_id'] ?? '' ) ) ) { $mode = 'variable' === $square_pricing ? 'varies' : 'fixed'; }
    if ( ! in_array( $mode, array( 'auto', 'fixed', 'varies' ), true ) ) { $mode = 'auto'; }
    return array(
        'option_group_id' => $group_id,
        'option_group_label' => $group['name'],
        'selection_mode' => $group['mode'],
        'group_required' => ! empty( $group['required'] ),
        'price_mode' => $mode,
        'group_min' => max( ! empty( $group['required'] ) ? 1 : 0, (int) ( $group['min'] ?? 0 ) ),
        'group_max' => (int) ( $group['max'] ?? 0 ),
        'default_selected' => ! empty( $rule['default_selected'] ),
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
        $groups[ $key ] = array( 'label' => $group['name'], 'mode' => $group['mode'], 'required' => ! empty( $group['required'] ), 'min' => max( ! empty( $group['required'] ) ? 1 : 0, (int) ( $group['min'] ?? 0 ) ), 'max' => (int) ( $group['max'] ?? 0 ), 'count' => 0, 'members' => 0, 'imported' => 0 === strpos( (string) $key, 'sqmod_' ) );
    }
    $known = array();
    foreach ( yatoon_available_options( $rows ) as $row ) {
        $meta = yatoon_option_group_meta( $row, $config );
        $key = $meta['option_group_id'];
        if ( ! isset( $groups[ $key ] ) ) {
            $groups[ $key ] = array( 'label' => $meta['option_group_label'], 'mode' => $meta['selection_mode'], 'required' => $meta['group_required'], 'min' => $meta['group_min'], 'max' => $meta['group_max'], 'count' => 0, 'members' => 0, 'imported' => false );
        }
        ++$groups[ $key ]['members'];
        $id = intval( $row->id );
        $known[ $id ] = true;
        if ( isset( $ids[ $id ] ) ) { ++$groups[ $key ]['count']; }
    }
    if ( array_diff_key( $ids, $known ) ) {
        return new WP_Error( 'invalid_options', __( 'An option no longer belongs to this service. Please review your options.', 'yatoon-booking-system' ) );
    }
    $vagaro = 'vagaro' === get_option( 'yatoon_active_platform', 'local' );
    foreach ( $groups as $group ) {
        if ( 0 === $group['members'] && ( $vagaro || ! empty( $group['imported'] ) ) ) { continue; }
        if ( $group['count'] < $group['min'] || ( $group['max'] > 0 && $group['count'] > $group['max'] ) ) {
            return new WP_Error( 'option_group_limit', sprintf( /* translators: %s: option group name. */ __( 'Please review the selection limits for %s.', 'yatoon-booking-system' ), $group['label'] ) );
        }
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
        add_action( 'wp_ajax_yatoon_option_groups_services', array( __CLASS__, 'services' ) );
        add_action( 'wp_ajax_yatoon_option_groups_sources', array( __CLASS__, 'sources' ) );
        add_action( 'wp_ajax_yatoon_option_library_get', array( __CLASS__, 'library_get' ) );
        add_action( 'wp_ajax_yatoon_option_library_save', array( __CLASS__, 'library_save' ) );
        add_action( 'wp_ajax_yatoon_option_library_apply', array( __CLASS__, 'library_apply' ) );
        add_action( 'wp_ajax_yatoon_option_library_import', array( __CLASS__, 'library_import' ) );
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

    /** Imported Square modifiers (rows and groups) that are inactive while the toggle is off. */
    private static function hidden_imports( $service_id ) {
        $hidden = array( 'options' => array(), 'groups' => array() );
        if ( function_exists( 'yatoon_square_modifier_addons_enabled' ) && yatoon_square_modifier_addons_enabled() ) { return $hidden; }
        $state = get_option( 'yatoon_square_modifier_bindings_' . absint( $service_id ), array() );
        if ( ! is_array( $state ) ) { return $hidden; }
        foreach ( (array) ( $state['options'] ?? array() ) as $id => $binding ) { $hidden['options'][ absint( $id ) ] = true; }
        foreach ( (array) ( $state['groups'] ?? array() ) as $key ) { $hidden['groups'][ sanitize_key( $key ) ] = true; }
        return $hidden;
    }

    /** $raw = true returns every row and group, including hidden imports (used to merge on save). */
    private static function data( $service, $raw = false ) {
        global $wpdb;
        $rows = yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_service_options WHERE service_id=%d ORDER BY sort_order,id", $service->id ) );
        $config = yatoon_option_group_config( $service->id );
        $hidden = self::hidden_imports( $service->id );
        $hidden_count = 0;
        if ( ! $raw && ( $hidden['options'] || $hidden['groups'] ) ) {
            $kept = array();
            foreach ( (array) $rows as $row ) {
                if ( isset( $hidden['options'][ intval( $row->id ) ] ) && 'Add-on' === $row->group_name && '' === (string) $row->square_id ) { ++$hidden_count; continue; }
                $kept[] = $row;
            }
            $rows = $kept;
            foreach ( array_keys( $hidden['groups'] ) as $key ) { unset( $config['groups'][ $key ] ); }
            foreach ( array_keys( $config['options'] ) as $id ) { if ( ! in_array( intval( $id ), array_map( static function( $r ) { return intval( $r->id ); }, $rows ), true ) ) { unset( $config['options'][ $id ] ); } }
        }
        $result = array( 'service' => $service, 'options' => $rows, 'config' => $config, 'revision' => hash( 'sha256', wp_json_encode( array( $rows, $config ) ) ) );
        if ( ! $raw ) {
            $used = array();
            $ids = array_values( array_filter( array_map( static function( $r ) { return intval( $r->id ); }, (array) $rows ) ) );
            if ( $ids ) {
                $in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
                foreach ( (array) yatoon_db_get_results( $wpdb->prepare( "SELECT option_id, COUNT(*) AS n FROM {$wpdb->prefix}yatoon_booking_options WHERE option_id IN ($in) GROUP BY option_id", ...$ids ) ) as $u ) { $used[ intval( $u->option_id ) ] = intval( $u->n ); }
            }
            $result['used'] = (object) $used;
            $result['hidden_imports'] = $hidden_count;
            foreach ( (array) $rows as $row ) { $row->square_pricing = yatoon_square_variation_pricing( $row->square_id ?? '' ); }
            $result['platform'] = sanitize_key( (string) get_option( 'yatoon_active_platform', get_option( 'yatoon_booking_platform', 'local' ) ) );
        }
        return $result;
    }

    const LIBRARY = 'yatoon_option_group_library';

    private static function authorize_library() {
        check_ajax_referer( 'yatoon_option_groups', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_services' ) ) { wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ), 403 ); }
    }

    private static function library_templates() {
        $raw = get_option( self::LIBRARY, array() );
        return is_array( $raw ) ? array_values( array_filter( $raw, 'is_array' ) ) : array();
    }

    /** Group library plus where each group is currently in use (read from each service, so it is always current). */
    private static function library_data() {
        global $wpdb;
        $templates = self::library_templates();
        $services = yatoon_db_get_results( "SELECT id,name,category FROM {$wpdb->prefix}yatoon_services ORDER BY category,name" );
        $applied = array();
        foreach ( (array) $services as $service ) {
            $config = yatoon_option_group_config( $service->id );
            foreach ( $templates as $template ) { if ( isset( $config['groups'][ $template['id'] ] ) ) { $applied[ $template['id'] ][] = (int) $service->id; } }
        }
        return array( 'templates' => $templates, 'services' => (array) $services, 'applied' => (object) $applied, 'platform' => sanitize_key( (string) get_option( 'yatoon_active_platform', get_option( 'yatoon_booking_platform', 'local' ) ) ), 'revision' => hash( 'sha256', wp_json_encode( $templates ) ) );
    }

    public static function library_get() { self::authorize_library(); wp_send_json_success( self::library_data() ); }

    public static function library_save() {
        self::authorize_library();
        global $wpdb;
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- authorize_library() verifies the nonce first.
        $input = json_decode( wp_unslash( $_POST['templates'] ?? '' ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded, then every value is validated below.
        $fail = static function( $message ) { wp_send_json_error( array( 'message' => $message ) ); };
        if ( ! is_array( $input ) || count( $input ) > 30 ) { $fail( __( 'Invalid settings.', 'yatoon-booking-system' ) ); }
        if ( sanitize_text_field( wp_unslash( $_POST['revision'] ?? '' ) ) !== self::library_data()['revision'] ) { $fail( __( 'The group library changed while the editor was open. Close and reopen Option groups before saving.', 'yatoon-booking-system' ) ); }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $clean = array(); $seen = array();
        foreach ( $input as $template ) {
            $id = sanitize_key( $template['id'] ?? '' );
            $name = sanitize_text_field( $template['name'] ?? '' );
            if ( ! $id || in_array( $id, array( 'main', 'addons' ), true ) || isset( $seen[ $id ] ) || '' === $name || ! in_array( $template['mode'] ?? '', array( 'single', 'multiple' ), true ) || ! in_array( $template['display'] ?? 'fixed', array( 'fixed', 'expanded', 'collapsed' ), true ) || ! is_array( $template['options'] ?? null ) || count( $template['options'] ) > 60 ) {
                $fail( __( 'Every group needs a unique ID, a name and a valid selection mode.', 'yatoon-booking-system' ) );
            }
            $seen[ $id ] = true;
            $options = array(); $names = array();
            foreach ( $template['options'] as $option ) {
                $option_name = sanitize_text_field( $option['name'] ?? '' );
                $minutes = $option['minutes'] ?? null; $price = $option['price'] ?? null;
                if ( '' === $option_name || ! is_numeric( $price ) || ! is_finite( (float) $price ) || $price < 0 || $price > 999999 || ! is_numeric( $minutes ) || intval( $minutes ) != $minutes || $minutes < 0 || $minutes > 1440 || ! in_array( $option['price_mode'] ?? 'auto', array( 'auto', 'fixed', 'varies' ), true ) ) {
                    $fail( __( 'Options need a name, a nonnegative price and 0–1440 whole minutes.', 'yatoon-booking-system' ) );
                }
                $key = strtolower( $option_name );
                if ( isset( $names[ $key ] ) ) { $fail( __( 'Two options in one group have the same name.', 'yatoon-booking-system' ) ); }
                $names[ $key ] = true;
                // A Square link is kept only when that ID exists in this catalog.
                $square_id = sanitize_text_field( $option['square_id'] ?? '' );
                if ( '' !== $square_id ) {
                    $known = yatoon_db_get_var( $wpdb->prepare( "SELECT (SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_services WHERE square_id=%s) + (SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_service_options WHERE square_id=%s)", $square_id, $square_id ) );
                    if ( ! (int) $known ) { $square_id = ''; }
                }
                $version = $square_id && ! empty( $option['square_version'] ) ? absint( $option['square_version'] ) : null;
                $options[] = array( 'name' => $option_name, 'minutes' => intval( $minutes ), 'price' => round( floatval( $price ), 2 ), 'price_mode' => $option['price_mode'] ?? 'auto', 'square_id' => $square_id, 'square_version' => $version );
            }
            $clean[] = array( 'id' => $id, 'name' => $name, 'mode' => $template['mode'], 'required' => ! empty( $template['required'] ), 'display' => $template['display'] ?? 'fixed', 'options' => $options );
        }
        if ( ! update_option( self::LIBRARY, $clean, false ) && get_option( self::LIBRARY ) !== $clean ) { $fail( __( 'Could not save the group library. Please try again.', 'yatoon-booking-system' ) ); }
        wp_send_json_success( self::library_data() );
    }

    /** Copy groups (with their add-ons) from one service into the library. Existing library IDs are left untouched. */
    public static function library_import() {
        $service = self::authorize();
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- authorize() verifies the nonce first.
        $group_ids = isset( $_POST['group_ids'] ) && is_array( $_POST['group_ids'] ) ? array_values( array_unique( array_filter( array_map( 'sanitize_key', wp_unslash( $_POST['group_ids'] ) ) ) ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_key() is applied to every element.
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $data = self::data( $service );
        $templates = self::library_templates();
        $have = array();
        foreach ( $templates as $template ) { $have[ $template['id'] ] = true; }
        $added = 0; $skipped = 0;
        foreach ( $group_ids as $group_id ) {
            $group = $data['config']['groups'][ $group_id ] ?? null;
            if ( ! $group ) { continue; }
            if ( isset( $have[ $group_id ] ) ) { ++$skipped; continue; }
            $options = array();
            foreach ( (array) $data['options'] as $option ) {
                $rule = $data['config']['options'][ intval( $option->id ) ] ?? array();
                if ( 'Add-on' !== $option->group_name || ( $rule['group_id'] ?? '' ) !== $group_id ) { continue; }
                $options[] = array( 'name' => $option->name, 'minutes' => intval( $option->duration_minutes ), 'price' => round( floatval( $option->price_modifier ), 2 ), 'price_mode' => $rule['price_mode'] ?? 'auto', 'square_id' => (string) $option->square_id, 'square_version' => $option->square_version ? absint( $option->square_version ) : null );
            }
            $templates[] = array( 'id' => $group_id, 'name' => (string) ( $group['name'] ?? $group_id ), 'mode' => 'single' === ( $group['mode'] ?? '' ) ? 'single' : 'multiple', 'required' => ! empty( $group['required'] ), 'display' => in_array( $group['display'] ?? 'fixed', array( 'fixed', 'expanded', 'collapsed' ), true ) ? $group['display'] : 'fixed', 'options' => $options );
            ++$added;
        }
        if ( count( $templates ) > 30 ) { wp_send_json_error( array( 'message' => __( 'Too many groups or new options.', 'yatoon-booking-system' ) ) ); }
        if ( $added && ! update_option( self::LIBRARY, $templates, false ) && get_option( self::LIBRARY ) !== $templates ) { wp_send_json_error( array( 'message' => __( 'Could not save the group library. Please try again.', 'yatoon-booking-system' ) ) ); }
        wp_send_json_success( array_merge( self::library_data(), array( 'added' => $added, 'skipped' => $skipped ) ) );
    }

    /**
     * Apply a saved library group to services (create its add-ons where missing, assign them to the group)
     * or remove it again (add-ons stay as ungrouped add-ons; nothing is deleted).
     */
    public static function library_apply() {
        self::authorize_library();
        global $wpdb;
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- authorize_library() verifies the nonce first.
        $template_id = sanitize_key( wp_unslash( $_POST['template_id'] ?? '' ) );
        $targets = isset( $_POST['target_ids'] ) && is_array( $_POST['target_ids'] ) ? array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['target_ids'] ) ) ) ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- absint() is applied to every element.
        $remove = ! empty( $_POST['remove'] );
        $overwrite = ! empty( $_POST['overwrite'] );
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $fail = static function( $message ) { wp_send_json_error( array( 'message' => $message ) ); };
        if ( ! $template_id || ! $targets || count( $targets ) > 200 ) { $fail( __( 'Choose one or more services and groups to apply.', 'yatoon-booking-system' ) ); }
        $template = null;
        foreach ( self::library_templates() as $candidate ) { if ( $candidate['id'] === $template_id ) { $template = $candidate; break; } }
        if ( ! $template ) { $fail( __( 'Save the group in the library before applying it.', 'yatoon-booking-system' ) ); }
        $table = $wpdb->prefix . 'yatoon_service_options';
        $results = array();
        foreach ( $targets as $service_id ) {
            $service = yatoon_db_get_row( $wpdb->prepare( "SELECT id,name FROM {$wpdb->prefix}yatoon_services WHERE id=%d", $service_id ) );
            if ( ! $service ) { continue; }
            $setting = 'yatoon_option_groups_' . $service_id;
            $rows = (array) yatoon_db_get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE service_id=%d ORDER BY sort_order,id", $service_id ) );
            $config = yatoon_option_group_config( $service_id );
            $config['groups'] = is_array( $config['groups'] ?? null ) ? $config['groups'] : array();
            $config['options'] = is_array( $config['options'] ?? null ) ? $config['options'] : array();
            $created = 0; $matched = 0; $skipped = 0; $removed = 0;
            yatoon_db_query( 'START TRANSACTION' );
            if ( $remove ) {
                foreach ( $config['options'] as $option_id => $rule ) { if ( ( $rule['group_id'] ?? '' ) === $template_id ) { $config['options'][ $option_id ]['group_id'] = 'addons'; ++$removed; } }
                unset( $config['groups'][ $template_id ] );
            } else {
                $hidden = self::hidden_imports( $service_id );
                $by_square = array(); $by_name = array(); $max_sort = 0;
                foreach ( $rows as $row ) {
                    $max_sort = max( $max_sort, intval( $row->sort_order ) );
                    if ( '' !== (string) $row->square_id ) { $by_square[ (string) $row->square_id ] = $row; }
                    if ( 'Add-on' === $row->group_name && ! ( isset( $hidden['options'][ intval( $row->id ) ] ) && '' === (string) $row->square_id ) ) { $by_name[ strtolower( trim( $row->name ) ) ] = $row; }
                }
                $config['groups'][ $template_id ] = array_merge( array_intersect_key( $config['groups'][ $template_id ] ?? array(), array_flip( array( 'min', 'max' ) ) ), array( 'name' => $template['name'], 'mode' => $template['mode'], 'required' => ! empty( $template['required'] ), 'display' => $template['display'] ) );
                foreach ( $template['options'] as $item ) {
                    $match = '' !== $item['square_id'] && isset( $by_square[ $item['square_id'] ] ) ? $by_square[ $item['square_id'] ] : ( $by_name[ strtolower( trim( $item['name'] ) ) ] ?? null );
                    if ( $match && 'Add-on' !== $match->group_name ) { ++$skipped; continue; }
                    if ( ! $match ) {
                        $insert = array( 'service_id' => $service_id, 'square_id' => $item['square_id'], 'name' => $item['name'], 'duration_minutes' => $item['minutes'], 'price_modifier' => $item['price'], 'group_name' => 'Add-on', 'sort_order' => ++$max_sort );
                        $format = array( '%d', '%s', '%s', '%d', '%f', '%s', '%d' );
                        if ( ! empty( $item['square_version'] ) ) { $insert['square_version'] = (int) $item['square_version']; $format[] = '%d'; }
                        if ( false === yatoon_db_insert( $table, $insert, $format ) ) { yatoon_db_query( 'ROLLBACK' ); $fail( sprintf( /* translators: %s: service name. */ __( 'Could not apply the group to %s. Nothing was changed there.', 'yatoon-booking-system' ), $service->name ) ); }
                        $option_id = (int) $wpdb->insert_id; ++$created;
                        $by_name[ strtolower( trim( $item['name'] ) ) ] = (object) array( 'id' => $option_id, 'group_name' => 'Add-on', 'square_id' => $item['square_id'], 'sort_order' => $max_sort, 'name' => $item['name'] );
                    } else {
                        $option_id = (int) $match->id; ++$matched;
                        if ( $overwrite && '' === (string) $match->square_id ) {
                            if ( false === yatoon_db_update( $table, array( 'name' => $item['name'], 'duration_minutes' => $item['minutes'], 'price_modifier' => $item['price'] ), array( 'id' => $option_id, 'service_id' => $service_id ) ) ) { yatoon_db_query( 'ROLLBACK' ); $fail( sprintf( /* translators: %s: service name. */ __( 'Could not apply the group to %s. Nothing was changed there.', 'yatoon-booking-system' ), $service->name ) ); }
                        }
                    }
                    $old = $config['options'][ $option_id ] ?? array();
                    $config['options'][ $option_id ] = array_merge( array_intersect_key( $old, array_flip( array( 'default_selected' ) ) ), array( 'group_id' => $template_id, 'price_mode' => ( $overwrite || ! isset( $old['price_mode'] ) ) ? $item['price_mode'] : $old['price_mode'] ) );
                }
            }
            if ( ! update_option( $setting, $config, false ) && get_option( $setting ) !== $config ) { yatoon_db_query( 'ROLLBACK' ); wp_cache_delete( $setting, 'options' ); $fail( sprintf( /* translators: %s: service name. */ __( 'Could not apply the group to %s. Nothing was changed there.', 'yatoon-booking-system' ), $service->name ) ); }
            yatoon_db_query( 'COMMIT' );
            $results[] = array( 'id' => $service_id, 'name' => $service->name, 'created' => $created, 'matched' => $matched, 'skipped' => $skipped, 'removed' => $removed );
        }
        if ( function_exists( 'yatoon_bump_availability_generation' ) ) { yatoon_bump_availability_generation(); }
        wp_send_json_success( array_merge( self::library_data(), array( 'results' => $results ) ) );
    }

    /** Every service, for the service switcher in the editor. */
    public static function services() {
        check_ajax_referer( 'yatoon_option_groups', 'nonce' );
        if ( ! YATOON_Access::can( 'yatoon_manage_services' ) ) { wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ), 403 ); }
        global $wpdb;
        $rows = yatoon_db_get_results( "SELECT id,name,category FROM {$wpdb->prefix}yatoon_services ORDER BY category,name" );
        wp_send_json_success( array( 'services' => (array) $rows ) );
    }

    /** Existing services and add-on options that can be reused, keeping their Square IDs. */
    public static function sources() {
        if ( ! empty( $_POST['service_id'] ) ) { $exclude = (int) self::authorize()->id; } else { self::authorize_library(); $exclude = 0; } // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorize*() verify the nonce first.
        global $wpdb;
        $services = yatoon_db_get_results( $wpdb->prepare( "SELECT id,name,duration_minutes,price,square_id FROM {$wpdb->prefix}yatoon_services WHERE id<>%d AND is_active=1 ORDER BY name", $exclude ) );
        $options = yatoon_db_get_results( $wpdb->prepare( "SELECT o.id,o.name,o.duration_minutes,o.price_modifier,o.square_id,o.square_version,s.name AS service_name FROM {$wpdb->prefix}yatoon_service_options o JOIN {$wpdb->prefix}yatoon_services s ON s.id=o.service_id WHERE o.service_id<>%d AND s.is_active=1 AND o.group_name='Add-on' AND o.square_id<>'' AND o.square_id NOT LIKE %s ORDER BY s.name,o.sort_order,o.name", $exclude, $wpdb->esc_like( 'local_option_' ) . '%' ) );
        $out_services = array();
        foreach ( (array) $services as $row ) { $out_services[] = array( 'id' => (int) $row->id, 'name' => $row->name, 'minutes' => (int) $row->duration_minutes, 'price' => (float) $row->price, 'square' => '' !== (string) $row->square_id, 'square_id' => (string) $row->square_id, 'square_version' => null ); }
        $out_options = array();
        foreach ( (array) $options as $row ) { $out_options[] = array( 'id' => (int) $row->id, 'name' => $row->name, 'service' => $row->service_name, 'minutes' => (int) $row->duration_minutes, 'price' => (float) $row->price_modifier, 'square' => true, 'square_id' => (string) $row->square_id, 'square_version' => $row->square_version ? (int) $row->square_version : null ); }
        wp_send_json_success( array( 'services' => $out_services, 'options' => $out_options ) );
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
        global $wpdb;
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
            $config['groups'][ $id ] = array_merge( array_intersect_key( $current['config']['groups'][ $id ] ?? array(), array_flip( array( 'min', 'max' ) ) ), array( 'name' => $name, 'mode' => $group['mode'], 'required' => ! empty( $group['required'] ), 'display' => $display ) );
            $members[ $id ] = 0;
        }
        $known = array();
        foreach ( (array) $current['options'] as $option ) { $known[ intval( $option->id ) ] = $option; }
        // Edits, deletions and order. Only add-ons can be changed here; main variations stay in the service editor.
        $deletes = array();
        foreach ( (array) ( $input['deletes'] ?? array() ) as $delete_id ) {
            $delete_id = absint( $delete_id );
            if ( ! $delete_id || ! isset( $known[ $delete_id ] ) || 'Add-on' !== $known[ $delete_id ]->group_name ) { $fail( __( 'Only add-ons of this service can be deleted.', 'yatoon-booking-system' ) ); }
            $deletes[ $delete_id ] = $known[ $delete_id ];
        }
        if ( $deletes ) {
            global $wpdb;
            $in = implode( ',', array_fill( 0, count( $deletes ), '%d' ) );
            $used = yatoon_db_get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_booking_options WHERE option_id IN ($in)", ...array_keys( $deletes ) ) );
            if ( null === $used || false === $used || '' !== $wpdb->last_error ) { $fail( __( 'Could not verify whether these options are used by bookings. Please try again.', 'yatoon-booking-system' ) ); }
            if ( (int) $used > 0 ) { $fail( __( 'An option you are deleting is used by bookings and cannot be deleted. Keep it to preserve booking history.', 'yatoon-booking-system' ) ); }
            foreach ( array_keys( $deletes ) as $delete_id ) { unset( $known[ $delete_id ] ); }
        }
        $updates = array();
        foreach ( (array) ( $input['updates'] ?? array() ) as $update_id => $fields ) {
            $update_id = absint( $update_id );
            if ( isset( $deletes[ $update_id ] ) ) { continue; }
            if ( ! isset( $known[ $update_id ] ) || 'Add-on' !== $known[ $update_id ]->group_name || ! is_array( $fields ) ) { $fail( __( 'Only add-ons of this service can be edited here.', 'yatoon-booking-system' ) ); }
            $name = sanitize_text_field( $fields['name'] ?? '' );
            $price = $fields['price'] ?? null;
            $duration = $fields['duration'] ?? null;
            if ( '' === $name || ! is_numeric( $price ) || ! is_finite( (float) $price ) || $price < 0 || $price > 999999 || ! is_numeric( $duration ) || intval( $duration ) != $duration || $duration < 0 || $duration > 1440 ) {
                $fail( __( 'Options need a name, a nonnegative price and 0–1440 whole minutes.', 'yatoon-booking-system' ) );
            }
            $updates[ $update_id ] = array( 'name' => $name, 'price' => round( floatval( $price ), 2 ), 'duration' => intval( $duration ) );
        }
        $order = array();
        foreach ( (array) ( $input['order'] ?? array() ) as $order_id ) {
            $order_id = absint( $order_id );
            if ( isset( $deletes[ $order_id ] ) ) { continue; }
            if ( ! isset( $known[ $order_id ] ) || 'Add-on' !== $known[ $order_id ]->group_name || in_array( $order_id, $order, true ) ) { $fail( __( 'Invalid option order.', 'yatoon-booking-system' ) ); }
            $order[] = $order_id;
        }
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
            if ( isset( $deletes[ $id ] ) ) { continue; }
            if ( ! isset( $known[ $id ] ) ) { $fail( __( 'An option no longer belongs to this service.', 'yatoon-booking-system' ) ); }
            $config['options'][ $id ] = array_merge( array_intersect_key( $current['config']['options'][ $id ] ?? array(), array_flip( array( 'default_selected' ) ) ), $clean_rule( $rule, 'Add-on' === $known[ $id ]->group_name ) );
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
            // Reusing an existing service or option carries its Square ID, so the add-on can be booked through Square.
            $square_id = ''; $square_version = null;
            $source_service = absint( $option['source_service_id'] ?? 0 );
            $source_option = absint( $option['source_option_id'] ?? 0 );
            if ( $source_service ) {
                $found = yatoon_db_get_row( $wpdb->prepare( "SELECT square_id FROM {$wpdb->prefix}yatoon_services WHERE id=%d", $source_service ) );
                if ( ! $found ) { $fail( __( 'The selected source service no longer exists.', 'yatoon-booking-system' ) ); }
                $square_id = (string) $found->square_id;
            } elseif ( $source_option ) {
                $found = yatoon_db_get_row( $wpdb->prepare( "SELECT square_id,square_version FROM {$wpdb->prefix}yatoon_service_options WHERE id=%d", $source_option ) );
                if ( ! $found ) { $fail( __( 'The selected source option no longer exists.', 'yatoon-booking-system' ) ); }
                $square_id = (string) $found->square_id;
                if ( 0 === strpos( $square_id, 'local_option_' ) ) { $square_id = ''; }
                $square_version = $square_id ? (int) ( $found->square_version ?? 0 ) : null;
            }
            if ( '' !== $square_id ) {
                foreach ( $known as $existing ) { if ( (string) $existing->square_id === $square_id ) { $fail( __( 'This option already exists on this service.', 'yatoon-booking-system' ) ); } }
                foreach ( $new as $earlier ) { if ( $earlier['square_id'] === $square_id ) { $fail( __( 'This option already exists on this service.', 'yatoon-booking-system' ) ); } }
            }
            $new[] = array( 'name' => $name, 'price' => round( floatval( $price ), 2 ), 'duration' => intval( $duration ), 'square_id' => $square_id, 'square_version' => $square_version, 'rule' => $clean_rule( $option, true ) );
        }
        foreach ( $config['groups'] as $key => $group ) {
            if ( $group['required'] && ! $members[ $key ] ) { $fail( __( 'A required group must contain at least one option.', 'yatoon-booking-system' ) ); }
        }
        global $wpdb;
        $setting = 'yatoon_option_groups_' . intval( $service->id );
        yatoon_db_query( 'START TRANSACTION' );
        $table = $wpdb->prefix . 'yatoon_service_options';
        foreach ( array_keys( $deletes ) as $delete_id ) {
            // Re-check in the statement so a booking created meanwhile prevents the delete.
            $gone = yatoon_db_query( $wpdb->prepare( "DELETE FROM {$table} WHERE id = %d AND service_id = %d AND NOT EXISTS (SELECT 1 FROM {$wpdb->prefix}yatoon_booking_options WHERE option_id = %d)", $delete_id, $service->id, $delete_id ) );
            if ( 1 !== (int) $gone ) { yatoon_db_query( 'ROLLBACK' ); $fail( __( 'An option could not be deleted because a booking now uses it. Nothing was saved.', 'yatoon-booking-system' ) ); }
        }
        foreach ( $updates as $update_id => $fields ) {
            $row = $known[ $update_id ];
            if ( $row->name === $fields['name'] && intval( $row->duration_minutes ) === $fields['duration'] && abs( floatval( $row->price_modifier ) - $fields['price'] ) < 0.005 ) { continue; }
            $ok = yatoon_db_update( $table, array( 'name' => $fields['name'], 'duration_minutes' => $fields['duration'], 'price_modifier' => $fields['price'] ), array( 'id' => $update_id, 'service_id' => $service->id ) );
            if ( false === $ok ) { yatoon_db_query( 'ROLLBACK' ); $fail( __( 'Could not update an option. Nothing was saved.', 'yatoon-booking-system' ) ); }
        }
        if ( $order ) {
            // Re-use the same sort values so main variations and hidden imports keep their places.
            $slots = array();
            foreach ( $order as $order_id ) { $slots[] = intval( $known[ $order_id ]->sort_order ); }
            sort( $slots );
            foreach ( $order as $i => $order_id ) {
                if ( intval( $known[ $order_id ]->sort_order ) === $slots[ $i ] ) { continue; }
                $ok = yatoon_db_update( $table, array( 'sort_order' => $slots[ $i ] ), array( 'id' => $order_id, 'service_id' => $service->id ) );
                if ( false === $ok ) { yatoon_db_query( 'ROLLBACK' ); $fail( __( 'Could not reorder options. Nothing was saved.', 'yatoon-booking-system' ) ); }
            }
        }
        foreach ( $new as $option ) {
            $ok = yatoon_db_insert( $wpdb->prefix . 'yatoon_service_options', array_merge( array( 'service_id' => $service->id, 'square_id' => $option['square_id'], 'name' => $option['name'], 'duration_minutes' => $option['duration'], 'price_modifier' => $option['price'], 'group_name' => 'Add-on', 'sort_order' => count( $known ) + count( $config['options'] ) + 1 ), $option['square_version'] ? array( 'square_version' => $option['square_version'] ) : array() ), $option['square_version'] ? array( '%d', '%s', '%s', '%d', '%f', '%s', '%d', '%d' ) : array( '%d', '%s', '%s', '%d', '%f', '%s', '%d' ) );
            if ( false === $ok ) { yatoon_db_query( 'ROLLBACK' ); $fail( __( 'Could not create the option. Nothing was saved.', 'yatoon-booking-system' ) ); }
            $config['options'][ intval( $wpdb->insert_id ) ] = $option['rule'];
        }
        $everything = self::data( $service, true );
        $hidden_state = self::hidden_imports( $service->id );
        foreach ( array_keys( $hidden_state['groups'] ) as $key ) { if ( isset( $everything['config']['groups'][ $key ] ) && ! isset( $config['groups'][ $key ] ) ) { $config['groups'][ $key ] = $everything['config']['groups'][ $key ]; } }
        foreach ( (array) $everything['config']['options'] as $hidden_id => $rule ) { if ( isset( $hidden_state['options'][ intval( $hidden_id ) ] ) && ! isset( $config['options'][ intval( $hidden_id ) ] ) ) { $config['options'][ intval( $hidden_id ) ] = $rule; } }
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

/**
 * Square does not disclose native selections, including price-only add-ons.
 * Preserve the segments of Square-originated and unclassified appointments.
 */
function yatoon_square_booking_has_native_addons( $booking ) {
    if ( ! is_array( $booking ) || empty( $booking['appointment_segments'] ) || 'API' === strtoupper( (string) ( $booking['source'] ?? '' ) ) ) { return false; }
    // Services were changed here after the customer or staff confirmed the Square add-ons would go: now a normal appointment.
    if ( isset( yatoon_square_addons_cleared_ids()[ (string) ( $booking['id'] ?? '' ) ] ) ) { return false; }
    // A service without any Square modifier list cannot carry add-ons. Unknown counts as possible.
    if ( class_exists( 'YATOON_Square_Modifiers' ) && method_exists( 'YATOON_Square_Modifiers', 'service_may_have_addons' ) ) {
        foreach ( (array) $booking['appointment_segments'] as $segment ) {
            if ( YATOON_Square_Modifiers::service_may_have_addons( (string) ( ( (array) $segment )['service_variation_id'] ?? '' ) ) ) { return true; }
        }
        return false;
    }
    return true;
}

/**
 * Square appointments whose Square-chosen add-ons were dropped on purpose. Changing the
 * services here replaces the Square segments, so the appointment is fully described by this
 * site afterwards and later changes follow the normal rules.
 */
function yatoon_square_addons_cleared_ids() {
    $ids = get_option( 'yatoon_square_addons_cleared', array() );
    return is_array( $ids ) ? $ids : array();
}

function yatoon_square_mark_addons_cleared( $square_booking_id ) {
    $id = (string) $square_booking_id;
    if ( '' === $id ) { return; }
    $ids = yatoon_square_addons_cleared_ids();
    if ( isset( $ids[ $id ] ) ) { return; }
    $ids[ $id ] = 1;
    if ( count( $ids ) > 3000 ) { $ids = array_slice( $ids, -3000, null, true ); }
    update_option( 'yatoon_square_addons_cleared', $ids, false );
}

/** Shown before services change on an appointment that may hold add-ons chosen in Square. */
function yatoon_square_addons_confirm_message() {
    return __( 'This appointment was booked in Square and may include add-ons chosen there. Changing the services removes them. You can choose add-ons again for the new service.', 'yatoon-booking-system' );
}

/**
 * What to tell a customer or staff member before they change the services of a Square
 * appointment. Local data only (no Square call): 'possible' is true when add-ons chosen in
 * Square may exist, 'names' lists the ones staff already recorded.
 */
function yatoon_square_native_addon_state( $rows ) {
    $state = array( 'possible' => false, 'names' => array() );
    if ( 'square' !== get_option( 'yatoon_active_platform', 'local' ) ) { return $state; }
    $cleared = yatoon_square_addons_cleared_ids();
    $rows = array_values( array_filter( (array) $rows, static function ( $row ) use ( $cleared ) {
        return is_object( $row ) && '' !== trim( (string) ( $row->square_booking_id ?? '' ) ) && ! isset( $cleared[ (string) $row->square_booking_id ] );
    } ) );
    if ( ! $rows ) { return $state; }
    if ( class_exists( 'YATOON_Manage_Service_Catalog' ) ) {
        foreach ( $rows as $row ) {
            foreach ( YATOON_Manage_Service_Catalog::square_modifier_addon_names( (int) $row->id ) as $name ) {
                $state['possible'] = true;
                $state['names'][] = $name;
            }
        }
    }
    if ( ! $state['possible'] && yatoon_square_addon_map( $rows ) ) { $state['possible'] = true; }
    $state['names'] = array_values( array_unique( $state['names'] ) );
    return $state;
}

/** Same services, staff and minutes in the same order: only the start time changes. */
function yatoon_square_segments_unchanged( $old, $new ) {
    $shape = static function ( $segments ) {
        $out = array();
        foreach ( (array) $segments as $segment ) {
            $segment = (array) $segment;
            $out[] = array( (string) ( $segment['service_variation_id'] ?? '' ), (string) ( $segment['team_member_id'] ?? '' ), (int) ( $segment['duration_minutes'] ?? 0 ) );
        }
        return $out;
    };
    return $shape( $old ) === $shape( $new );
}

/**
 * The same services with the same minutes, only the staff member or the order differs.
 * Such a change keeps every minute Square reserved (add-on time included), so it is
 * allowed on appointments with add-ons chosen in Square; the marker that tells staff to
 * check those add-ons in Square stays, because the extra minutes are still there.
 */
function yatoon_square_segments_same_services( $old, $new ) {
    $shape = static function ( $segments ) {
        $out = array();
        foreach ( (array) $segments as $segment ) {
            $segment = (array) $segment;
            $out[] = (string) ( $segment['service_variation_id'] ?? '' ) . ':' . (int) ( $segment['duration_minutes'] ?? 0 );
        }
        sort( $out, SORT_STRING );
        return $out;
    };
    $a = $shape( $old );
    return $a && $a === $shape( $new );
}

/**
 * Number of services in a Square booking. An add-on booked as its own Square service
 * (an Add-on option mapped to a Square variation) follows its service as a separate
 * segment; it belongs to that service and is not counted. The first segment is always
 * a service.
 */
function yatoon_square_main_segment_count( $segments ) {
    global $wpdb;
    $segments = array_values( (array) $segments );
    $variations = array();
    foreach ( $segments as $segment ) {
        $variation = (string) ( ( (array) $segment )['service_variation_id'] ?? '' );
        if ( '' !== $variation ) { $variations[ $variation ] = true; }
    }
    $addon = array();
    if ( count( $segments ) > 1 && $variations ) {
        $ids = array_keys( $variations );
        $marks = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $marks is a list of %s placeholders, one per id.
        $found = yatoon_db_get_col( $wpdb->prepare( "SELECT DISTINCT square_id FROM {$wpdb->prefix}yatoon_service_options WHERE group_name='Add-on' AND square_id IN ({$marks})", $ids ) );
        $addon = array_fill_keys( array_map( 'strval', (array) $found ), true );
    }
    $count = 0;
    foreach ( $segments as $index => $segment ) {
        $variation = (string) ( ( (array) $segment )['service_variation_id'] ?? '' );
        if ( 0 === $index || ! isset( $addon[ $variation ] ) ) { ++$count; }
    }
    return $count;
}

/**
 * Minutes a Square booking runs longer than what is recorded here (main service plus
 * saved add-ons). Square's API never returns the modifiers a client picks on Square's own
 * booking page, so this extra time is the only trace. Returns booking id => minutes.
 */
function yatoon_square_extra_minutes_map( $bookings ) {
    global $wpdb;
    $rows = array();
    foreach ( (array) $bookings as $booking ) {
        $id = (int) ( $booking->id ?? 0 );
        if ( $id && '' !== trim( (string) ( $booking->square_booking_id ?? '' ) ) && ! empty( $booking->start_time ) && ! empty( $booking->end_time ) && 0 !== strpos( strtolower( (string) ( $booking->status ?? '' ) ), 'cancel' ) && 'declined' !== strtolower( (string) ( $booking->status ?? '' ) ) ) { $rows[ $id ] = $booking; }
    }
    if ( ! $rows ) { return array(); }
    $ids = array_keys( $rows );
    $in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
    $recorded = array();
    $main = array();
    // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names come from the trusted WordPress prefix; ids use placeholders.
    $links = (array) yatoon_db_get_results( $wpdb->prepare(
        "SELECT bo.booking_id, o.duration_minutes, o.group_name FROM {$wpdb->prefix}yatoon_booking_options bo INNER JOIN {$wpdb->prefix}yatoon_service_options o ON o.id=bo.option_id WHERE bo.booking_id IN ($in)", $ids ) );
    $services = array();
    foreach ( array_unique( array_map( static function ( $b ) { return (int) ( $b->service_id ?? 0 ); }, $rows ) ) as $sid ) {
        if ( $sid ) { $services[ $sid ] = (int) yatoon_db_get_var( $wpdb->prepare( "SELECT duration_minutes FROM {$wpdb->prefix}yatoon_services WHERE id=%d", $sid ) ); }
    }
    // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    foreach ( $links as $link ) {
        $bid = (int) $link->booking_id;
        if ( 'Add-on' === (string) $link->group_name ) { $recorded[ $bid ] = ( $recorded[ $bid ] ?? 0 ) + (int) $link->duration_minutes; }
        elseif ( ! isset( $main[ $bid ] ) && (int) $link->duration_minutes > 0 ) { $main[ $bid ] = (int) $link->duration_minutes; }
    }
    $out = array();
    // Add-ons recorded from the paid Square order (or by staff) are exact; no time-based hint.
    $settled = class_exists( 'YATOON_Square_Modifiers' ) && method_exists( 'YATOON_Square_Modifiers', 'needs_review' )
        ? array_filter( YATOON_Square_Modifiers::order_matches()['rows'], static function ( $row ) { return ! YATOON_Square_Modifiers::needs_review( $row ); } ) : array();
    foreach ( $rows as $id => $booking ) {
        if ( isset( $settled[ $id ] ) ) { continue; }
        $base = $main[ $id ] ?? ( $services[ (int) ( $booking->service_id ?? 0 ) ] ?? 0 );
        if ( $base <= 0 ) { continue; }
        try {
            $tz = new DateTimeZone( ! empty( $booking->booking_timezone ) ? (string) $booking->booking_timezone : wp_timezone_string() );
            $length = (int) round( ( ( new DateTimeImmutable( (string) $booking->end_time, $tz ) )->getTimestamp() - ( new DateTimeImmutable( (string) $booking->start_time, $tz ) )->getTimestamp() ) / 60 );
        } catch ( Exception $e ) { continue; }
        $extra = $length - $base - ( $recorded[ $id ] ?? 0 );
        if ( $extra > 0 ) { $out[ $id ] = $extra; }
    }
    return $out;
}

/** Shown on a Square appointment that runs longer than recorded. Add-ons are never guessed. */
function yatoon_square_extra_minutes_label( $minutes ) {
    /* translators: %d: minutes */
    return sprintf( __( 'Square +%d min — check add-ons in Square', 'yatoon-booking-system' ), (int) $minutes );
}

/** Note plus record choices for a Square booking that runs longer than recorded. */
function yatoon_square_extra_details( $booking, $minutes ) {
    if ( class_exists( 'YATOON_Square_Modifiers' ) && method_exists( 'YATOON_Square_Modifiers', 'details' ) ) {
        return YATOON_Square_Modifiers::details( $booking, (int) $minutes );
    }
    return array( 'note' => yatoon_square_extra_minutes_label( $minutes ), 'choices' => array() );
}

/**
 * Square add-on note and record choices per booking id. Covers appointments that run
 * longer than recorded and, in Pro, every appointment made in Square whose service has
 * Square modifiers (their add-ons are invisible to us before checkout).
 */
function yatoon_square_addon_map( $bookings ) {
    if ( 'square' !== get_option( 'yatoon_active_platform', 'local' ) ) { return array(); }
    $extra = yatoon_square_extra_minutes_map( $bookings );
    $out = array();
    $pro = class_exists( 'YATOON_Square_Modifiers' ) && method_exists( 'YATOON_Square_Modifiers', 'made_ids' );
    $made = $pro ? YATOON_Square_Modifiers::made_ids() : array();
    $legacy = $pro ? YATOON_Square_Modifiers::order_matches()['rows'] : array();
    $candidates = array();
    foreach ( (array) $bookings as $booking ) {
        $id = (int) ( $booking->id ?? 0 );
        if ( ! $id ) { continue; }
        $is_made = $pro && '' !== trim( (string) ( $booking->square_booking_id ?? '' ) ) && isset( $made[ (string) $booking->square_booking_id ] ) && 0 !== strpos( strtolower( (string) ( $booking->status ?? '' ) ), 'cancel' ) && 'declined' !== strtolower( (string) ( $booking->status ?? '' ) );
        if ( ! empty( $extra[ $id ] ) || $is_made || isset( $legacy[ $id ] ) ) { $candidates[ $id ] = $booking; }
    }
    if ( ! $candidates ) { return array(); }
    $linked = array();
    if ( $pro ) {
        global $wpdb;
        $ids = array_keys( $candidates );
        $in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from the trusted prefix; ids use placeholders.
        foreach ( (array) yatoon_db_get_results( $wpdb->prepare( "SELECT booking_id, option_id FROM {$wpdb->prefix}yatoon_booking_options WHERE booking_id IN ($in)", $ids ) ) as $link ) { $linked[ (int) $link->booking_id ][] = (int) $link->option_id; }
    }
    foreach ( $candidates as $id => $booking ) {
        $details = $pro
            ? YATOON_Square_Modifiers::details( $booking, (int) ( $extra[ $id ] ?? 0 ), $linked[ $id ] ?? array() )
            : yatoon_square_extra_details( $booking, (int) ( $extra[ $id ] ?? 0 ) );
        if ( '' === (string) $details['note'] && empty( $details['choices'] ) ) { continue; }
        $out[ $id ] = array( 'note' => (string) $details['note'], 'choices' => (array) $details['choices'] );
    }
    return $out;
}
