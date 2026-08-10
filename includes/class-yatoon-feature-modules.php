<?php
/** Central feature registry. Disabled modules do not register hooks or menus. */
if ( ! defined( 'ABSPATH' ) ) exit;

class YATOON_Feature_Modules {
    public static function registry() {
        return array(
            'commerce' => array( 'label' => __( 'Orders, invoices and refunds', 'yatoon-booking-system' ), 'description' => __( 'Orders, tax invoices, payment ledger and provider refunds.', 'yatoon-booking-system' ) ),
            'resources' => array( 'label' => __( 'Shared resources', 'yatoon-booking-system' ), 'description' => __( 'Rooms, chairs, equipment and capacity checks.', 'yatoon-booking-system' ) ),
            'staff_locations' => array( 'label' => __( 'Staff × Location rules', 'yatoon-booking-system' ), 'description' => __( 'Location assignments, services, hours and price overrides.', 'yatoon-booking-system' ) ),
            'group_appointments' => array( 'label' => __( 'Group sessions', 'yatoon-booking-system' ), 'description' => __( 'Independent customers reserving capacity in Local mode.', 'yatoon-booking-system' ) ),
            'rest_api' => array( 'label' => __( 'Business REST API', 'yatoon-booking-system' ), 'description' => __( 'Authenticated API for bookings and directory data.', 'yatoon-booking-system' ) ),
            'operations' => array( 'label' => __( 'Operations and workflows', 'yatoon-booking-system' ), 'description' => __( 'Ledger, workflow jobs, operational dashboards and audit tools.', 'yatoon-booking-system' ) ),
            'insights' => array( 'label' => __( 'Insights and performance', 'yatoon-booking-system' ), 'description' => __( 'Reporting events, performance measurements and salon operations.', 'yatoon-booking-system' ) ),
            'customer_portal' => array( 'label' => __( 'Customer portal', 'yatoon-booking-system' ), 'description' => __( 'Customer self-service booking history and management.', 'yatoon-booking-system' ) ),
            'notifications' => array( 'label' => __( 'Notifications', 'yatoon-booking-system' ), 'description' => __( 'Booking confirmation, reminder and review messages.', 'yatoon-booking-system' ) ),
            'ai' => array( 'label' => __( 'AI assistant', 'yatoon-booking-system' ), 'description' => __( 'Optional AI-powered customer and admin assistance.', 'yatoon-booking-system' ) ),
            'pwa' => array( 'label' => __( 'PWA and push', 'yatoon-booking-system' ), 'description' => __( 'Installable web app and push subscriptions.', 'yatoon-booking-system' ) ),
            'data_tools' => array( 'label' => __( 'Import, export and backups', 'yatoon-booking-system' ), 'description' => __( 'Data portability, upgrade snapshots and recovery tools.', 'yatoon-booking-system' ) ),
        );
    }

    public static function enabled( $module ) {
        $module = sanitize_key( $module );
        if ( ! isset( self::registry()[ $module ] ) ) return false;
        if ( 'pwa' === $module && get_option( 'yatoon_pwa_enabled', '0' ) !== '1' ) return false;
        return get_option( 'yatoon_module_' . $module, '1' ) !== '0';
    }

    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 99 );
        add_action( 'admin_post_yatoon_save_feature_modules', array( __CLASS__, 'save' ) );
    }

    public static function add_menu() {
        add_submenu_page( 'yatoon-booking-system', __( 'Feature Modules', 'yatoon-booking-system' ), __( 'Feature Modules', 'yatoon-booking-system' ), 'yatoon_manage_settings', 'yatoon-feature-modules', array( __CLASS__, 'render' ) );
    }

    public static function save() {
        if ( ! current_user_can( 'yatoon_manage_settings' ) && ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'You do not have permission to change modules.', 'yatoon-booking-system' ) );
        check_admin_referer( 'yatoon_save_feature_modules' );
        $selected = array_map( 'sanitize_key', (array) wp_unslash( $_POST['modules'] ?? array() ) );
        foreach ( self::registry() as $key => $module ) update_option( 'yatoon_module_' . $key, in_array( $key, $selected, true ) ? '1' : '0', false );
        wp_safe_redirect( add_query_arg( array( 'page' => 'yatoon-feature-modules', 'updated' => 1 ), admin_url( 'admin.php' ) ) ); exit;
    }

    public static function render() {
        if ( ! current_user_can( 'yatoon_manage_settings' ) && ! current_user_can( 'manage_options' ) ) wp_die( esc_html__( 'You do not have permission to manage modules.', 'yatoon-booking-system' ) ); ?>
        <div class="wrap yfm-wrap"><h1><?php esc_html_e( 'Feature Modules', 'yatoon-booking-system' ); ?></h1><p><?php esc_html_e( 'Turn off features a smaller salon does not use. Existing data is preserved and becomes available again when the module is enabled.', 'yatoon-booking-system' ); ?></p><?php if ( ! empty( filter_input( INPUT_GET, 'updated', FILTER_VALIDATE_BOOLEAN ) ) ) : ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Modules saved. Reloaded pages will use the new configuration.', 'yatoon-booking-system' ); ?></p></div><?php endif; ?><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'yatoon_save_feature_modules' ); ?><input type="hidden" name="action" value="yatoon_save_feature_modules"><div class="yfm-grid"><?php foreach ( self::registry() as $key => $module ) : ?><label class="yfm-card"><input type="checkbox" name="modules[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( self::enabled( $key ) ); ?>><span><strong><?php echo esc_html( $module['label'] ); ?></strong><small><?php echo esc_html( $module['description'] ); ?></small></span></label><?php endforeach; ?></div><p><button class="button button-primary"><?php esc_html_e( 'Save modules', 'yatoon-booking-system' ); ?></button></p></form><style>.yfm-wrap{max-width:1000px}.yfm-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.yfm-card{display:flex;gap:12px;background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px}.yfm-card input{margin-top:3px}.yfm-card strong,.yfm-card small{display:block}.yfm-card small{margin-top:5px;color:#646970}@media(max-width:700px){.yfm-grid{grid-template-columns:1fr}}</style></div><?php
    }
}
