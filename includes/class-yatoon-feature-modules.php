<?php
/** Runtime profiles and optional module loading. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

class YATOON_Feature_Modules {
    const PROFILE_OPTION = 'yatoon_runtime_profile';
    const PROFILE_VERSION_OPTION = 'yatoon_runtime_profile_version';

    private static $profile = null;

    public static function registry() {
        return array(
            'commerce'          => array( 'label' => __( 'Orders, invoices and refunds', 'yatoon-booking-system' ), 'description' => __( 'Orders, tax invoices, payment ledger and provider refunds.', 'yatoon-booking-system' ) ),
            'resources'         => array( 'label' => __( 'Shared resources', 'yatoon-booking-system' ), 'description' => __( 'Rooms, chairs, equipment and capacity checks.', 'yatoon-booking-system' ) ),
            'staff_locations'   => array( 'label' => __( 'Staff × Location rules', 'yatoon-booking-system' ), 'description' => __( 'Location assignments, services, hours and price overrides.', 'yatoon-booking-system' ) ),
            'group_appointments'=> array( 'label' => __( 'Group sessions', 'yatoon-booking-system' ), 'description' => __( 'Independent customers reserving capacity in Local mode.', 'yatoon-booking-system' ) ),
            'rest_api'          => array( 'label' => __( 'Business REST API', 'yatoon-booking-system' ), 'description' => __( 'Authenticated API for bookings and directory data.', 'yatoon-booking-system' ) ),
            'operations'        => array( 'label' => __( 'Operations and workflows', 'yatoon-booking-system' ), 'description' => __( 'Ledger, workflow jobs, operational dashboards and audit tools.', 'yatoon-booking-system' ) ),
            'insights'          => array( 'label' => __( 'Insights and performance', 'yatoon-booking-system' ), 'description' => __( 'Reporting events, performance measurements and salon operations.', 'yatoon-booking-system' ) ),
            'customer_portal'   => array( 'label' => __( 'Customer portal', 'yatoon-booking-system' ), 'description' => __( 'Customer self-service booking history and management.', 'yatoon-booking-system' ) ),
            'notifications'     => array( 'label' => __( 'Notifications', 'yatoon-booking-system' ), 'description' => __( 'Booking confirmation, reminder and review messages.', 'yatoon-booking-system' ) ),
            'ai'                => array( 'label' => __( 'AI assistant', 'yatoon-booking-system' ), 'description' => __( 'Optional AI-powered customer and admin assistance.', 'yatoon-booking-system' ) ),
            'pwa'               => array( 'label' => __( 'PWA and push', 'yatoon-booking-system' ), 'description' => __( 'Installable web app and push subscriptions.', 'yatoon-booking-system' ) ),
            'data_tools'        => array( 'label' => __( 'Import, export and backups', 'yatoon-booking-system' ), 'description' => __( 'Data portability, upgrade snapshots and recovery tools.', 'yatoon-booking-system' ) ),
        );
    }

    public static function profiles() {
        $base = array_fill_keys( array_keys( self::registry() ), false );
        return array(
            'square_single' => array( 'label'=>__( 'Square single-store lean', 'yatoon-booking-system' ), 'description'=>__( 'Square booking, payments, staff, customers, portals, notifications, operations and backups without unrelated modules.', 'yatoon-booking-system' ), 'modules'=>array_merge( $base, array( 'commerce'=>true, 'operations'=>true, 'customer_portal'=>true, 'notifications'=>true, 'data_tools'=>true ) ) ),
            'square_multi' => array( 'label'=>__( 'Square multi-store', 'yatoon-booking-system' ), 'description'=>__( 'Square lean mode plus location rules, shared resources and operational insights.', 'yatoon-booking-system' ), 'modules'=>array_merge( $base, array( 'commerce'=>true, 'resources'=>true, 'staff_locations'=>true, 'operations'=>true, 'insights'=>true, 'customer_portal'=>true, 'notifications'=>true, 'data_tools'=>true ) ) ),
            'local' => array( 'label'=>__( 'Local booking lean', 'yatoon-booking-system' ), 'description'=>__( 'Core local scheduling, staff, customers, portals, notifications and backups.', 'yatoon-booking-system' ), 'modules'=>array_merge( $base, array( 'customer_portal'=>true, 'notifications'=>true, 'data_tools'=>true ) ) ),
            'full' => array( 'label'=>__( 'Complete feature set', 'yatoon-booking-system' ), 'description'=>__( 'Loads every optional module. Use when the business actively needs the complete platform.', 'yatoon-booking-system' ), 'modules'=>array_fill_keys( array_keys( self::registry() ), true ) ),
            'legacy' => array( 'label'=>__( 'Preserve upgraded site', 'yatoon-booking-system' ), 'description'=>__( 'Keeps the previous release behavior until an administrator deliberately selects a profile.', 'yatoon-booking-system' ), 'modules'=>array_fill_keys( array_keys( self::registry() ), true ) ),
        );
    }

    public static function bootstrap() {
        $saved = sanitize_key( (string) get_option( self::PROFILE_OPTION, '' ) );
        if ( isset( self::profiles()[ $saved ] ) || 'custom' === $saved ) { self::$profile = $saved; return $saved; }
        $existing = false !== get_option( 'yatoon_schema_version', false ) || false !== get_option( 'yatoon_versioned_schema_manifest', false );
        $profile = $existing ? 'legacy' : ( 'square' === sanitize_key( (string) get_option( 'yatoon_active_platform', 'local' ) ) ? 'square_single' : 'local' );
        if ( $existing ) {
            update_option( self::PROFILE_OPTION, 'legacy', false );
            update_option( self::PROFILE_VERSION_OPTION, YATOON_VERSION, false );
            self::$profile = 'legacy';
        } else {
            self::apply_profile( $profile, false );
        }
        return $profile;
    }

    public static function current_profile() { if ( null === self::$profile ) { self::bootstrap(); } return self::$profile; }

    public static function enabled( $module ) {
        $module = sanitize_key( $module );
        if ( ! isset( self::registry()[ $module ] ) ) { return false; }
        if ( 'pwa' === $module && '1' !== get_option( 'yatoon_pwa_enabled', '0' ) ) { return false; }
        $explicit = get_option( 'yatoon_module_' . $module, null );
        if ( null !== $explicit ) { return '0' !== (string) $explicit; }
        $profile = self::current_profile();
        if ( 'custom' === $profile || 'legacy' === $profile ) { return true; }
        $profiles = self::profiles();
        return ! empty( $profiles[ $profile ]['modules'][ $module ] );
    }

    public static function apply_profile( $profile, $disable_alternate_payments = true ) {
        $profile = sanitize_key( $profile ); $profiles = self::profiles();
        if ( ! isset( $profiles[ $profile ] ) ) { return false; }
        foreach ( $profiles[ $profile ]['modules'] as $module => $enabled ) { update_option( 'yatoon_module_' . $module, $enabled ? '1' : '0', false ); }
        if ( $disable_alternate_payments && in_array( $profile, array( 'square_single', 'square_multi' ), true ) ) {
            update_option( 'yatoon_woocommerce_enabled', '0', false ); update_option( 'yatoon_deposit_enabled', '0', false ); update_option( 'yatoon_dynamic_pricing_enabled', '0', false ); update_option( 'yatoon_pwa_enabled', '0', false );
        }
        update_option( self::PROFILE_OPTION, $profile, false ); update_option( self::PROFILE_VERSION_OPTION, YATOON_VERSION, false ); self::$profile = $profile; return true;
    }

    public static function init() { self::bootstrap(); add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 99 ); add_action( 'admin_post_yatoon_save_feature_modules', array( __CLASS__, 'save' ) ); add_action( 'admin_post_yatoon_apply_runtime_profile', array( __CLASS__, 'apply_profile_request' ) ); }
    public static function add_menu() { add_submenu_page( 'yatoon-booking-system', __( 'Feature Modules', 'yatoon-booking-system' ), __( 'Feature Modules', 'yatoon-booking-system' ), 'yatoon_manage_settings', 'yatoon-feature-modules', array( __CLASS__, 'render' ) ); }
    private static function authorize() { if ( ! current_user_can( 'yatoon_manage_settings' ) && ! current_user_can( 'manage_options' ) ) { wp_die( esc_html__( 'You do not have permission to change modules.', 'yatoon-booking-system' ) ); } }
    public static function apply_profile_request() { self::authorize(); check_admin_referer( 'yatoon_apply_runtime_profile' ); $profile = sanitize_key( (string) wp_unslash( $_POST['profile'] ?? '' ) ); if ( ! self::apply_profile( $profile, true ) ) { wp_die( esc_html__( 'Invalid runtime profile.', 'yatoon-booking-system' ) ); } wp_safe_redirect( add_query_arg( array( 'page'=>'yatoon-feature-modules', 'profile_updated'=>1 ), admin_url( 'admin.php' ) ) ); exit; }
    public static function save() { self::authorize(); check_admin_referer( 'yatoon_save_feature_modules' ); $selected = array_map( 'sanitize_key', (array) wp_unslash( $_POST['modules'] ?? array() ) ); foreach ( self::registry() as $key => $module ) { update_option( 'yatoon_module_' . $key, in_array( $key, $selected, true ) ? '1' : '0', false ); } update_option( self::PROFILE_OPTION, 'custom', false ); update_option( self::PROFILE_VERSION_OPTION, YATOON_VERSION, false ); self::$profile = 'custom'; wp_safe_redirect( add_query_arg( array( 'page'=>'yatoon-feature-modules', 'updated'=>1 ), admin_url( 'admin.php' ) ) ); exit; }

    public static function render() {
        self::authorize(); $current = self::current_profile(); $profiles = self::profiles(); ?>
        <div class="wrap yfm-wrap"><h1><?php esc_html_e( 'Runtime Profile & Feature Modules', 'yatoon-booking-system' ); ?></h1><p><?php esc_html_e( 'Choose a tested profile or customize individual modules. Disabled modules keep their data and skip their runtime hooks.', 'yatoon-booking-system' ); ?></p>
        <?php if ( ! empty( $_GET['updated'] ) || ! empty( $_GET['profile_updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Runtime configuration saved.', 'yatoon-booking-system' ); ?></p></div><?php endif; ?>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="yfm-profile-form"><?php wp_nonce_field( 'yatoon_apply_runtime_profile' ); ?><input type="hidden" name="action" value="yatoon_apply_runtime_profile"><div class="yfm-profile-grid">
        <?php foreach ( array( 'square_single', 'square_multi', 'local', 'full' ) as $key ) : $profile = $profiles[ $key ]; ?><label class="yfm-profile-card"><input type="radio" name="profile" value="<?php echo esc_attr( $key ); ?>" <?php checked( $current, $key ); ?>><span><strong><?php echo esc_html( $profile['label'] ); ?></strong><small><?php echo esc_html( $profile['description'] ); ?></small></span></label><?php endforeach; ?></div>
        <?php if ( 'legacy' === $current ) : ?><p class="description"><?php esc_html_e( 'This upgraded site is preserving all previous module behavior. Select a profile only when you are ready.', 'yatoon-booking-system' ); ?></p><?php endif; ?><p><button class="button button-primary"><?php esc_html_e( 'Apply runtime profile', 'yatoon-booking-system' ); ?></button></p></form><hr><h2><?php esc_html_e( 'Custom modules', 'yatoon-booking-system' ); ?></h2>
        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'yatoon_save_feature_modules' ); ?><input type="hidden" name="action" value="yatoon_save_feature_modules"><div class="yfm-grid"><?php foreach ( self::registry() as $key => $module ) : ?><label class="yfm-card" id="yatoon-module-<?php echo esc_attr( $key ); ?>"><input type="checkbox" name="modules[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( self::enabled( $key ) ); ?>><span><strong><?php echo esc_html( $module['label'] ); ?></strong><small><?php echo esc_html( $module['description'] ); ?></small></span></label><?php endforeach; ?></div><p><button class="button"><?php esc_html_e( 'Save custom modules', 'yatoon-booking-system' ); ?></button></p></form>
        <style>.yfm-wrap{max-width:1100px}.yfm-profile-grid,.yfm-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.yfm-profile-card,.yfm-card{display:flex;gap:12px;background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;scroll-margin-top:90px}.yfm-profile-card:has(input:checked){border-color:#2271b1;box-shadow:0 0 0 1px #2271b1}.yfm-card:target{border-color:#3858e9;box-shadow:0 0 0 2px rgba(56,88,233,.22)}.yfm-profile-card input,.yfm-card input{margin-top:3px}.yfm-profile-card strong,.yfm-profile-card small,.yfm-card strong,.yfm-card small{display:block}.yfm-profile-card small,.yfm-card small{margin-top:5px;color:#646970}.yfm-profile-form{margin:20px 0 28px}@media(max-width:700px){.yfm-profile-grid,.yfm-grid{grid-template-columns:1fr}}</style></div><?php
    }
}
