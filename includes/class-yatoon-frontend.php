<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Frontend {

    /**
     * URL for a stylesheet or script the booking form loads on demand.
     * Uses the content-hashed copy (like enqueued assets) so sites that strip
     * "?ver=" from URLs still receive the updated file after an upgrade; falls
     * back to the plugin URL with a version parameter.
     */
    private static function lazy_asset_url( $relative_path, $version ) {
        $url = YATOON_Asset_Fingerprint::url( $relative_path );
        if ( $url === SBS_PLUGIN_URL . $relative_path ) {
            $file = SBS_PLUGIN_DIR . $relative_path;
            $url .= '?ver=' . rawurlencode( $version . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' ) );
        }
        return esc_url_raw( $url );
    }
    private static $instance;

    public function __construct() {
        self::$instance = $this;
        add_shortcode('yatoon_booking', array($this, 'booking_shortcode'));
        // Backward-compatible alias used by early Yatoon/Square installs.
        add_shortcode('square_booking', array($this, 'booking_shortcode'));
        add_shortcode('yatoon_catalog', array($this, 'catalog_shortcode'));
        add_shortcode('yatoon_gallery', array($this, 'gallery_shortcode'));
        add_action('template_redirect', array($this, 'protect_personalized_customer_pages'), 0);
        add_action('wp_enqueue_scripts', array($this, 'enqueue_frontend_scripts'));
    }

    public static function get_instance() {
        return self::$instance;
    }

    /** Payment UI requires both entitlement and the gateway code in this package. */
    public static function payment_gateways() {
        $gateways = array( 'stripe' => false, 'paypal' => false, 'square' => false );
        if ( ! yatoon_is_pro() ) {
            return $gateways;
        }

        $gateways['square'] = class_exists( 'Yatoon_Square_Payments' ) && Yatoon_Square_Payments::is_enabled();
        $stripe_available  = class_exists( 'Yatoon_Stripe' );
        $gateways['stripe'] = ! $gateways['square'] && $stripe_available
            && '1' === get_option( 'yatoon_deposit_enabled', '0' )
            && 'stripe' === get_option( 'yatoon_deposit_gateway', 'stripe' )
            && ! empty( get_option( 'yatoon_deposit_stripe_key', '' ) )
            && ! empty( YATOON_Crypto::get_option( 'yatoon_deposit_stripe_secret', '' ) );
        // PayPal uses Stripe's shared amount calculation helpers on submission.
        $gateways['paypal'] = ! $gateways['square'] && $stripe_available
            && class_exists( 'Yatoon_PayPal' ) && Yatoon_PayPal::is_enabled();

        return $gateways;
    }

    /** Keep verified customer HTML private and start its session before output. */
    public function protect_personalized_customer_pages() {
        if ( is_admin() || wp_doing_ajax() || is_feed() || ! is_singular() ) {
            return;
        }
        $page_id = get_queried_object_id();
        $post = get_post( $page_id );
        $content = $post ? (string) $post->post_content : '';
        $saved_ids = array_filter( array_map( 'absint', array( get_option( 'yatoon_booking_page_id', 0 ), get_option( 'yatoon_portal_page_id', 0 ) ) ) );
        $is_customer_page = in_array( $page_id, $saved_ids, true )
            || has_shortcode( $content, 'yatoon_booking' )
            || has_shortcode( $content, 'square_booking' )
            || has_shortcode( $content, 'yatoon_customer_portal' );
        if ( ! $is_customer_page ) {
            $current_path = untrailingslashit( (string) wp_parse_url( get_permalink( $page_id ), PHP_URL_PATH ) );
            foreach ( array( get_option( 'yatoon_book_new_url', '' ), get_option( 'yatoon_portal_url', '' ) ) as $configured_url ) {
                $configured_path = untrailingslashit( (string) wp_parse_url( $configured_url, PHP_URL_PATH ) );
                if ( $configured_path !== '' && $configured_path === $current_path ) {
                    $is_customer_page = true;
                    break;
                }
            }
        }
        if ( ! $is_customer_page ) {
            return;
        }
        $this->mark_customer_page_dynamic();
        if ( class_exists( 'YATOON_Customer_Portal' ) && YATOON_Customer_Portal::get_instance() ) {
            YATOON_Customer_Portal::get_instance()->bootstrap_session();
        }
    }

    /** Mark a personalized response private for WordPress, LiteSpeed and CDNs. */
    public function mark_customer_page_dynamic() {
        if ( ! defined( 'DONOTCACHEPAGE' ) ) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin interoperability constant.
            define( 'DONOTCACHEPAGE', true );
        }
        // These exclusions apply only after this response is identified as a
        // customer page. Keep script/config ordering and dynamic CSS intact.
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's documented interoperability hook.
        do_action( 'litespeed_control_set_nocache', 'Yatoon customer page' );
        add_filter( 'litespeed_can_optm', '__return_false' );
        add_filter( 'autoptimize_filter_noptimize', '__return_true' );
        add_filter( 'script_loader_tag', array( $this, 'protect_booking_script_tag' ), 20, 2 );
        add_filter( 'wp_inline_script_attributes', array( $this, 'protect_booking_inline_script' ) );
        // Page optimizers are switched off above, so do their one safe font job here.
        add_filter( 'style_loader_tag', array( $this, 'async_font_stylesheet' ), 999, 4 );
        if ( ! headers_sent() ) {
            nocache_headers();
            header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
            header( 'CDN-Cache-Control: no-store', true );
            header( 'Cloudflare-CDN-Cache-Control: no-store', true );
            header( 'X-LiteSpeed-Cache-Control: no-cache', true );
        }
    }

    /** Preserve booking dependencies when a page optimizer delays scripts. */
    public function protect_booking_inline_script( $attributes ) {
        $id = $attributes['id'] ?? '';
        if ( 0 === strpos( $id, 'sbs-' ) || 0 === strpos( $id, 'yatoon-' ) ) {
            $attributes['nowprocket'] = true;
            $attributes['data-cfasync'] = 'false';
            $attributes['data-no-optimize'] = '1';
        }
        return $attributes;
    }

    /**
     * Web-font stylesheets from a font service (the theme's or page builder's
     * Google / Bunny Fonts) block the first paint while the browser opens a
     * connection to another site. Their fonts already use font-display:swap,
     * so text can show in a system font first: load these stylesheets without
     * blocking, with a <noscript> copy. Customer pages only (see above).
     * Filter 'yatoon_async_font_stylesheets' returning false turns this off.
     */
    public function async_font_stylesheet( $tag, $handle, $href = '', $media = '' ) {
        $host = strtolower( (string) wp_parse_url( (string) $href, PHP_URL_HOST ) );
        $font_hosts = array( 'fonts.googleapis.com', 'fonts.bunny.net' );
        if ( ! in_array( $host, $font_hosts, true ) || ! apply_filters( 'yatoon_async_font_stylesheets', true, $handle, $href ) ) {
            return $tag;
        }
        if ( false !== stripos( $tag, 'onload=' ) || ! preg_match( '/rel=([\'"])stylesheet\1/i', $tag ) || ( $media && 'all' !== $media && 'screen' !== $media ) ) {
            return $tag;
        }
        $async = preg_replace( '/\smedia=([\'"])[^\'"]*\1/i', '', trim( $tag ), 1 );
        $async = preg_replace( '/\s*\/?>\s*$/', ' media="print" onload="this.onload=null;this.media=\'all\'" />', $async, 1 );
        if ( ! is_string( $async ) || false === strpos( $async, 'media="print"' ) ) {
            return $tag;
        }
        return $async . "\n<noscript>" . trim( $tag ) . "</noscript>\n";
    }

    /** Preserve booking dependencies when a page optimizer delays scripts. */
    public function protect_booking_script_tag( $tag, $handle ) {
        if ( strpos( $handle, 'sbs-' ) !== 0 && strpos( $handle, 'yatoon-' ) !== 0
            && ! in_array( $handle, array( 'jquery-core', 'jquery-migrate', 'wp-i18n', 'wp-hooks' ), true ) ) {
            return $tag;
        }
        if ( false === strpos( $tag, 'nowprocket' ) ) {
            $tag = preg_replace( '/<script\b/', '<script nowprocket data-cfasync="false" data-no-optimize="1"', $tag, 1 );
        }
        return $tag;
    }

    /**
     * Preload service options so returning from Add More / Add Guest does not
     * depend on a fresh admin-ajax request before the customer can continue.
     */
    private function get_preloaded_service_options() {
        global $wpdb;

        $services_table = $wpdb->prefix . 'yatoon_services';
        $options_table  = $wpdb->prefix . 'yatoon_service_options';
        $preloaded      = array();

        $options_table_exists = yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $options_table ) );
        $services_table_exists = yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $services_table ) );
        if ( $options_table_exists !== $options_table || $services_table_exists !== $services_table ) {
            return $preloaded;
        }

        $services = yatoon_db_get_results( "SELECT id, price, square_id, allow_design_upload FROM {$services_table}" );

        // 4.7.0: option-group configuration lives in one wp_option row per
        // service (yatoon_option_groups_<id>), stored with autoload = false.
        // The loop below asks for one per service, so a salon with 200
        // services issued 200 separate uncached queries on every render of
        // the booking page. Fetch them all in one read first; the
        // get_option() calls below then come straight from cache.
        $group_option_names = array();
        foreach ( (array) $services as $service ) {
            $group_option_names[] = 'yatoon_option_groups_' . absint( $service->id );
        }
        if ( $group_option_names ) {
            if ( function_exists( 'wp_prime_option_caches' ) ) {
                wp_prime_option_caches( $group_option_names );
            } else {
                $placeholders = implode( ',', array_fill( 0, count( $group_option_names ), '%s' ) );
                $group_rows = yatoon_db_get_results( $wpdb->prepare(
                    "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are generated from normalized service IDs; values are bound below.
                    ...$group_option_names
                ) );
                $group_found = array();
                foreach ( (array) $group_rows as $group_row ) {
                    wp_cache_set( $group_row->option_name, $group_row->option_value, 'options' );
                    $group_found[ $group_row->option_name ] = true;
                }
                $group_notoptions = wp_cache_get( 'notoptions', 'options' );
                if ( ! is_array( $group_notoptions ) ) {
                    $group_notoptions = array();
                }
                foreach ( $group_option_names as $group_option_name ) {
                    if ( ! isset( $group_found[ $group_option_name ] ) ) {
                        $group_notoptions[ $group_option_name ] = true;
                    }
                }
                wp_cache_set( 'notoptions', $group_notoptions, 'options' );
            }
        }

        $base_prices = array();
        $square_to_service = array();
        $service_uploads = array();
        foreach ( (array) $services as $service ) {
            $service_id = intval( $service->id );
            $base_prices[ $service_id ] = floatval( $service->price );
            $service_uploads[ $service_id ] = ! empty( $service->allow_design_upload ) ? 1 : 0;
            $preloaded[ $service_id ] = array(
                'group_settings'              => yatoon_public_option_groups( $service_id ),
                'options'                     => array(),
                'base_price'                  => $base_prices[ $service_id ],
                'service_allow_design_upload' => $service_uploads[ $service_id ],
            );
            if ( ! empty( $service->square_id ) ) {
                $square_to_service[ (string) $service->square_id ] = $service_id;
            }
        }

        $options = yatoon_db_get_results( "SELECT * FROM {$options_table} ORDER BY service_id ASC, sort_order ASC, id ASC" );
        foreach ( yatoon_available_options( $options ) as $option ) {
            $service_id  = intval( $option->service_id );
            $base_price  = isset( $base_prices[ $service_id ] ) ? $base_prices[ $service_id ] : 0;
            $linked_id   = null;
            $square_id   = isset( $option->square_id ) ? (string) $option->square_id : '';

            if ( $square_id !== '' && isset( $square_to_service[ $square_id ] ) ) {
                $linked_id = intval( $square_to_service[ $square_id ] );
            }

            if ( ! isset( $preloaded[ $service_id ] ) ) {
                $preloaded[ $service_id ] = array(
                    'options'                     => array(),
                    'base_price'                  => $base_price,
                    'service_allow_design_upload' => ! empty( $service_uploads[ $service_id ] ) ? 1 : 0,
                );
            }

            $option_allows_upload = ! empty( $service_uploads[ $service_id ] );
            if ( $linked_id && ! empty( $service_uploads[ $linked_id ] ) ) {
                $option_allows_upload = true;
            }

            $preloaded[ $service_id ]['options'][] = array_merge( array(
                'id'               => intval( $option->id ),
                'service_id'       => $service_id,
                'square_id'        => $square_id,
                'square_version'   => isset( $option->square_version ) ? $option->square_version : null,
                'name'             => (string) $option->name,
                'description'      => isset( $option->description ) ? (string) $option->description : '',
                'duration_minutes' => intval( $option->duration_minutes ),
                'price_modifier'   => floatval( $option->price_modifier ),
                'is_required'      => intval( $option->is_required ),
                'group_name'       => isset( $option->group_name ) ? $option->group_name : '',
                'badge_label'      => isset( $option->badge_label ) ? (string) $option->badge_label : '',
                'sort_order'       => intval( $option->sort_order ),
                'absolute_price'   => ( isset( $option->group_name ) && $option->group_name === 'Add-on' ) ? floatval( $option->price_modifier ) : ( $base_price + floatval( $option->price_modifier ) ),
                'linked_service_id'=> $linked_id,
                'allow_design_upload' => $option_allows_upload ? 1 : 0,
            ), yatoon_option_group_meta( $option ) );
        }

        return $preloaded;
    }

    /**
     * Preload eligible staff from local tables. Time-slot availability still
     * stays real-time, but the staff chooser should not wait on a network call.
     */
    /**
     * The signed-in customer's saved gender preference, used as the starting
     * choice on the technician step. Always "any" for visitors.
     */
    private function signed_in_gender_preference() {
        if ( ! YATOON_Gender_Preference::enabled() || ! class_exists( 'YATOON_Customer_Portal' ) ) { return 'any'; }
        $portal = YATOON_Customer_Portal::get_instance();
        if ( ! $portal || ! method_exists( $portal, 'current_gender_preference' ) ) { return 'any'; }
        $preference = $portal->current_gender_preference();
        if ( 'any' !== $preference && ! defined( 'DONOTCACHEPAGE' ) ) {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin interoperability constant.
            define( 'DONOTCACHEPAGE', true );
        }
        return $preference;
    }

    private function get_preloaded_service_staff() {
        global $wpdb;

        $services_table       = $wpdb->prefix . 'yatoon_services';
        $staff_table          = $wpdb->prefix . 'yatoon_staff';
        $staff_services_table = $wpdb->prefix . 'yatoon_staff_services';
        $preloaded            = array();
        $locations = class_exists( 'YATOON_Locations' ) ? YATOON_Locations::get_all( true ) : array();
        $staff_location_rules_available = class_exists( 'YATOON_Staff_Locations' );

        $services_table_exists = yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $services_table ) );
        $staff_table_exists    = yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $staff_table ) );
        if ( $services_table_exists !== $services_table || $staff_table_exists !== $staff_table ) {
            return $preloaded;
        }

        $staff_rows = yatoon_db_get_results( "SELECT * FROM {$staff_table} WHERE is_active = 1 AND is_bookable = 1 ORDER BY sort_order ASC, name ASC" );
        $all_staff = array();
        $staff_by_id = array();
        foreach ( (array) $staff_rows as $staff ) {
            $row = array(
                'id'          => intval( $staff->id ),
                'name'        => (string) $staff->name,
                'bio'         => isset( $staff->bio ) ? (string) $staff->bio : '',
                'gender'      => (string) ( $staff->gender ?? 'unspecified' ),
                'image_url'   => isset( $staff->image_url ) ? (string) $staff->image_url : '',
                'square_id'   => isset( $staff->square_id ) ? (string) $staff->square_id : '',
                'is_active'   => 1,
                'is_bookable' => 1,
            );
            $all_staff[] = $row;
            $staff_by_id[ intval( $staff->id ) ] = $row;
        }

        $assignments_by_service = array();
        $staff_services_exists = yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $staff_services_table ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ( $staff_services_exists === $staff_services_table ) {
            $has_duration = (bool) yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$staff_services_table}` LIKE %s", 'duration_minutes' ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $has_option_overrides = (bool) yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$staff_services_table}` LIKE %s", 'option_duration_overrides' ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
            $has_price_override = (bool) yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$staff_services_table}` LIKE %s", 'price_override' ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $assignment_columns = ( $has_duration ? 'staff_id, service_id, duration_minutes' : 'staff_id, service_id, NULL AS duration_minutes' )
                . ( $has_price_override ? ', price_override' : ', NULL AS price_override' )
                . ( $has_option_overrides ? ', option_duration_overrides' : ', NULL AS option_duration_overrides' );
            $assignments = yatoon_db_get_results( "SELECT {$assignment_columns} FROM {$staff_services_table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column list is one of two fixed literals.
            foreach ( (array) $assignments as $assignment ) {
                $service_id = intval( $assignment->service_id );
                $staff_id   = intval( $assignment->staff_id );
                if ( ! isset( $assignments_by_service[ $service_id ] ) ) {
                    $assignments_by_service[ $service_id ] = array();
                }
                if ( isset( $staff_by_id[ $staff_id ] ) ) {
                    $staff_row = $staff_by_id[ $staff_id ];
                    $staff_row['staff_duration_override'] = null !== $assignment->duration_minutes ? absint( $assignment->duration_minutes ) : null;
                    $staff_row['price_override'] = null !== $assignment->price_override ? (float) $assignment->price_override : null;
                    $decoded_option_durations = json_decode( (string) $assignment->option_duration_overrides, true );
                    $staff_row['option_durations'] = is_array( $decoded_option_durations ) ? $decoded_option_durations : array();
                    $assignments_by_service[ $service_id ][] = $staff_row;
                }
            }
        }

        $option_defaults_by_service = array();
        $options_table = $wpdb->prefix . 'yatoon_service_options';
        if ( yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $options_table ) ) === $options_table ) {
            foreach ( (array) yatoon_db_get_results( "SELECT id, service_id, duration_minutes, group_name FROM {$options_table}" ) as $option_row ) {
                $option_defaults_by_service[ intval( $option_row->service_id ) ][ (string) intval( $option_row->id ) ] = array(
                    'duration' => max( 0, intval( $option_row->duration_minutes ) ),
                    'is_addon' => 'add-on' === strtolower( trim( (string) $option_row->group_name ) ),
                );
            }
        }

        $service_rows = yatoon_db_get_results( "SELECT id, duration_minutes FROM {$services_table}" );
        foreach ( (array) $service_rows as $service_row ) {
            $service_id = intval( $service_row->id );
            $default_duration = max( 1, intval( $service_row->duration_minutes ?: 60 ) );
            $staff_list = ! empty( $assignments_by_service[ $service_id ] )
                ? array_values( $assignments_by_service[ $service_id ] )
                : $all_staff;

            $longest_duration = 0;
            $any_option_durations = array();
            foreach ( $staff_list as &$staff_item ) {
                $custom_duration = isset( $staff_item['staff_duration_override'] ) ? absint( $staff_item['staff_duration_override'] ) : 0;
                $staff_item['default_duration_minutes'] = $default_duration;
                $staff_item['duration_minutes'] = $custom_duration > 0 ? $custom_duration : $default_duration;
                $longest_duration = max( $longest_duration, $staff_item['duration_minutes'] );
                foreach ( (array) ( $option_defaults_by_service[ $service_id ] ?? array() ) as $option_id => $option_meta ) {
                    $specific = absint( $staff_item['option_durations'][ $option_id ] ?? 0 );
                    $effective = $specific ?: ( $option_meta['is_addon']
                        ? $option_meta['duration']
                        : max( 1, $option_meta['duration'] + $staff_item['duration_minutes'] - $default_duration ) );
                    $any_option_durations[ $option_id ] = max( absint( $any_option_durations[ $option_id ] ?? 0 ), $effective );
                }
                unset( $staff_item['staff_duration_override'] );
            }
            unset( $staff_item );
            $longest_duration = $longest_duration ?: $default_duration;

            if ( count( $staff_list ) >= 2 ) {
                array_unshift( $staff_list, array(
                    'id'           => 0,
                    'name'         => 'Any staff',
                    'bio'          => '',
                    'image_url'    => '',
                    'square_id'    => '',
                    'is_any_staff' => true,
                    'is_active'    => 1,
                    'is_bookable'  => 1,
                    'default_duration_minutes' => $default_duration,
                    'duration_minutes' => $longest_duration,
                    'option_durations' => $any_option_durations,
                ) );
            }

            $location_lists = array();
            foreach ( (array) $locations as $preload_location ) {
                $preload_location_id = absint( is_object( $preload_location ) ? $preload_location->id : $preload_location['id'] );
                // Location rows can remain on a site whose lean feature profile
                // does not load the optional staff-location rules class. In
                // that case preserve legacy eligibility instead of calling a
                // missing class while rendering the public booking page.
                if ( ! $staff_location_rules_available ) {
                    $location_lists[ $preload_location_id ] = array( 'staff' => $staff_list );
                    continue;
                }
                $named = array_values( array_filter( $staff_list, static function ( $candidate ) use ( $service_id, $preload_location_id ) {
                    return ! empty( $candidate['id'] ) && YATOON_Staff_Locations::is_assigned( $candidate['id'], $service_id, $preload_location_id );
                } ) );
                if ( count( $named ) > 1 ) {
                    array_unshift( $named, array( 'id' => 0, 'name' => 'Any staff', 'is_any_staff' => true, 'default_duration_minutes' => $default_duration, 'duration_minutes' => $default_duration, 'option_durations' => array() ) );
                }
                $location_lists[ $preload_location_id ] = array( 'staff' => $named );
            }
            $preloaded[ $service_id ] = array( 'staff' => $staff_list, 'locations' => $location_lists );
        }

        return $preloaded;
    }

    /**
     * Enqueue frontend scripts
     */
    public function enqueue_frontend_scripts() {
        if (!is_singular() && !is_page()) {
            return;
        }

        global $post;
        if ( ! $post ) {
            return;
        }
        $surfaces_in_content = has_shortcode( $post->post_content, 'yatoon_booking' )
            || has_shortcode( $post->post_content, 'sbs_customer_portal' )
            || has_shortcode( $post->post_content, 'yatoon_customer_portal' )
            || ( function_exists( 'has_block' ) && (
                has_block( 'yatoon/booking', $post )
                || has_block( 'yatoon/customer-portal', $post )
            ) );
        if ( ! $surfaces_in_content ) {
            return;
        }

        $this->render_frontend_assets();
    }

    /**
     * Loads the booking form's CSS/JS. Split out from enqueue_frontend_scripts()
     * so it can also be called directly from booking_shortcode() and from the
     * customer portal's shortcode -- has_shortcode()/has_block() above can only
     * detect the literal shortcode text or a Gutenberg block comment in
     * post_content, but this same output can also come from an Elementor
     * widget (stored separately, not in post_content at all) or from
     * do_shortcode() called from a template. Calling this at the point the
     * shortcode actually renders guarantees the assets load regardless of how
     * it got there. Idempotent, so calling it more than once is harmless.
     */
    public function render_frontend_assets() {
        static $already_rendered = false;
        if ( $already_rendered ) {
            return;
        }
        $already_rendered = true;

        // Keep component files readable under SCRIPT_DEBUG. Production ships a
        // first-step core stylesheet; later booking-flow styles load only when
        // the customer advances past service selection.
        $is_debug = defined('SCRIPT_DEBUG') && SCRIPT_DEBUG;
        $min = $is_debug ? '' : '.min';
        $min_css = file_exists( SBS_PLUGIN_DIR . 'assets/css/frontend.min.css' ) ? $min : '';
        $min_js  = file_exists( SBS_PLUGIN_DIR . 'assets/js/frontend.min.js' ) ? $min : '';
        if ( '1' === get_option('yatoon_booking_glass_reveal_enabled','0') ) {
            wp_enqueue_style('yatoon-glass',SBS_PLUGIN_URL.'assets/css/frontend-glass.css',array(),(string)filemtime(SBS_PLUGIN_DIR.'assets/css/frontend-glass.css'));
            wp_enqueue_script('yatoon-glass',SBS_PLUGIN_URL.'assets/js/frontend-glass.js',array('jquery'),(string)filemtime(SBS_PLUGIN_DIR.'assets/js/frontend-glass.js'),true);
        }
        $payment_min_js = file_exists( SBS_PLUGIN_DIR . 'assets/js/frontend-payments.min.js' ) ? $min : '';
        // 4.7.2 build 4721: the category bar ships under a new file name. Hosts
        // running LiteSpeed Cache with "Remove Query Strings" enabled strip the
        // ?ver= buster from every asset URL, so a browser that cached the
        // previous -423-path16 file kept the old fitting logic after an update.
        // A new name is the only buster such a site cannot remove.
        $category_slug    = file_exists( SBS_PLUGIN_DIR . 'assets/js/yatoon-category-bar-4721.js' )
            ? 'yatoon-category-bar-4721'
            : 'yatoon-category-bar-423-path16';
        $category_min_js  = file_exists( SBS_PLUGIN_DIR . 'assets/js/' . $category_slug . '.min.js' ) ? $min : '';
        $category_min_css = file_exists( SBS_PLUGIN_DIR . 'assets/css/yatoon-category-bar-423-path16.min.css' ) ? $min : '';

        $frontend_css_file = SBS_PLUGIN_DIR . 'assets/css/frontend' . $min_css . '.css';
        $frontend_js_file  = SBS_PLUGIN_DIR . 'assets/js/frontend' . $min_js . '.js';
        $payment_js_file   = SBS_PLUGIN_DIR . 'assets/js/frontend-payments' . $payment_min_js . '.js';
        $availability_js_file = SBS_PLUGIN_DIR . 'assets/js/frontend-availability.min.js';
        $core_css_suffix = is_rtl() ? '-rtl' : '';
        $core_css_file   = SBS_PLUGIN_DIR . 'assets/css/yatoon-booking-core.min' . $core_css_suffix . '.css';
        $category_bar_js_file  = SBS_PLUGIN_DIR . 'assets/js/' . $category_slug . $category_min_js . '.js';
        $category_bar_css_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-category-bar-423-path16' . $category_min_css . '.css';
        $apple_polish_file = SBS_PLUGIN_DIR . 'assets/css/apple-polish' . YATOON_ASSET_SUFFIX . '.css';
        $ui_polish_file    = SBS_PLUGIN_DIR . 'assets/css/yatoon-ui-polish' . YATOON_ASSET_SUFFIX . '.css';
        // A build identifier is intentionally separate from the public plugin
        // version. Some ZIP installers preserve file mtimes, which previously
        // let mobile Chrome reuse incompatible 4.7.1 CSS/JS after an update.
        $asset_build       = SBS_VERSION . '.booking-translation-repair-2';
        $frontend_css_ver  = file_exists($frontend_css_file) ? $asset_build . '.' . filemtime($frontend_css_file) : $asset_build;
        $core_css_ver      = file_exists($core_css_file) ? $asset_build . '.' . filemtime($core_css_file) : $asset_build;
        $frontend_js_ver   = file_exists($frontend_js_file) ? $asset_build . '.' . filemtime($frontend_js_file) : $asset_build;
        $payment_js_ver    = file_exists($payment_js_file) ? SBS_VERSION . '.' . filemtime($payment_js_file) : SBS_VERSION;
        $availability_js_ver = file_exists($availability_js_file) ? SBS_VERSION . '.' . filemtime($availability_js_file) : SBS_VERSION;
        $category_bar_js_ver  = file_exists($category_bar_js_file) ? SBS_VERSION . '.423.' . filemtime($category_bar_js_file) : SBS_VERSION . '.423';
        $category_bar_css_ver = file_exists($category_bar_css_file) ? SBS_VERSION . '.423.' . filemtime($category_bar_css_file) : SBS_VERSION . '.423';
        $apple_polish_ver  = file_exists($apple_polish_file) ? SBS_VERSION . '.' . filemtime($apple_polish_file) : SBS_VERSION;
        $ui_polish_ver     = file_exists($ui_polish_file) ? SBS_VERSION . '.' . filemtime($ui_polish_file) : SBS_VERSION;

        // 4.7.2 build 4750: every frontend asset below now resolves through
        // YATOON_Asset_Fingerprint, which publishes a copy whose filename
        // contains a hash of its contents. That is what finally makes an update
        // reach a site running "Remove Query Strings" - the URL changes because
        // the bytes changed, with no `?ver=` for anything to strip. The version
        // arguments are kept as the fallback for a site where publishing is not
        // possible, where behaviour is exactly what it was before.
        // 4.7.2 build 4750: theme isolation, loaded FIRST so everything Yatoon
        // declares afterwards outranks it by ordinary source order. It states
        // one rule - a booking-surface button carrying no class of its own is a
        // Yatoon layout element that no theme may paint - which is what removes
        // the class of bug that produced a repair file in 4721, another in 4722
        // and a third for the drawer. It resets paint only; layout stays with
        // the component stylesheets.
        // 4.8.3: production pages load pre-concatenated bundles of the
        // stylesheets that always arrive back-to-back (same order, same
        // inline-style positions), cutting the booking page from ten
        // stylesheet requests to six. SCRIPT_DEBUG keeps the separate files.
        $core_bundle_rel   = 'assets/css/yatoon-booking-core.bundle.min' . $core_css_suffix . '.css';
        $layers_bundle_rel = 'assets/css/yatoon-booking-layers.bundle.min' . $core_css_suffix . '.css';
        $extras_bundle_rel = 'assets/css/yatoon-booking-extras.bundle.min.css';
        $use_css_bundles   = ! $is_debug && file_exists( $core_css_file )
            && file_exists( SBS_PLUGIN_DIR . $core_bundle_rel )
            && file_exists( SBS_PLUGIN_DIR . $layers_bundle_rel )
            && file_exists( SBS_PLUGIN_DIR . $extras_bundle_rel );

        $isolation_css_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-theme-isolation.css';
        $isolation_dep      = array();
        if ( ! $use_css_bundles && file_exists( $isolation_css_file ) ) {
            YATOON_Asset_Fingerprint::enqueue_style(
                'yatoon-theme-isolation',
                'assets/css/yatoon-theme-isolation.css',
                array(),
                SBS_VERSION . '.' . filemtime( $isolation_css_file )
            );
            // Declared as a dependency as well as enqueued first, so nothing
            // that reorders the queue can put a component stylesheet ahead of
            // the layer it is supposed to outrank.
            $isolation_dep = array( 'yatoon-theme-isolation' );
        }

        wp_register_style( 'yatoon-translation-layout', false, array(), YATOON_VERSION );
        wp_enqueue_style( 'yatoon-translation-layout' );
        wp_add_inline_style( 'yatoon-translation-layout', '.sbs-booking-container .sbs-step-2 .sbs-btn-back,.sbs-booking-container .sbs-step-2 .sbs-btn-next{white-space:nowrap!important;min-width:80px!important;flex-shrink:0!important}.sbs-booking-container .sbs-view-toggle{white-space:nowrap!important;min-width:52px!important;writing-mode:horizontal-tb!important;word-break:normal!important}' );
        $final_style_handle = 'yatoon-motion-polish';
        if ( ! $is_debug && file_exists( $core_css_file ) ) {
            // Keep every service-picker layout rule in the first-paint core.
            // Styles for later steps are isolated in the lazy flow chunk.
            if ( $use_css_bundles ) {
                // Theme isolation + core, in that order.
                YATOON_Asset_Fingerprint::enqueue_style( 'sbs-frontend-css', $core_bundle_rel, array(), $core_css_ver . '.' . filemtime( SBS_PLUGIN_DIR . $core_bundle_rel ) );
            } else {
                YATOON_Asset_Fingerprint::enqueue_style( 'sbs-frontend-css', 'assets/css/yatoon-booking-core.min' . $core_css_suffix . '.css', $isolation_dep, $core_css_ver );
            }
            $final_style_handle = 'sbs-frontend-css';
        } else {
            YATOON_Asset_Fingerprint::enqueue_style( 'sbs-frontend-css', 'assets/css/frontend' . $min_css . '.css', $isolation_dep, $frontend_css_ver );
            YATOON_Asset_Fingerprint::enqueue_style( 'yatoon-apple-polish', 'assets/css/apple-polish' . YATOON_ASSET_SUFFIX . '.css', array( 'sbs-frontend-css' ), $apple_polish_ver );
            YATOON_Asset_Fingerprint::enqueue_style( 'yatoon-ui-polish', 'assets/css/yatoon-ui-polish' . YATOON_ASSET_SUFFIX . '.css', array( 'yatoon-apple-polish' ), $ui_polish_ver );
            YATOON_Asset_Fingerprint::enqueue_style( 'yatoon-design-system', 'assets/css/yatoon-design-system' . YATOON_ASSET_SUFFIX . '.css', array( 'yatoon-ui-polish' ), SBS_VERSION );
            $motion_polish_ver = ( file_exists( SBS_PLUGIN_DIR . 'assets/css/yatoon-motion-polish' . $min . '.css' ) ) ? filemtime( SBS_PLUGIN_DIR . 'assets/css/yatoon-motion-polish' . $min . '.css' ) : YATOON_VERSION;
            YATOON_Asset_Fingerprint::enqueue_style( 'yatoon-motion-polish', 'assets/css/yatoon-motion-polish' . $min . '.css', array( 'yatoon-design-system' ), $motion_polish_ver );
            YATOON_Asset_Fingerprint::enqueue_style( 'yatoon-category-bar-423', 'assets/css/yatoon-category-bar-423-path16' . $category_min_css . '.css', array( 'yatoon-motion-polish' ), $category_bar_css_ver );
        }
        // Attach runtime fixes to the actual final stylesheet in each path so
        // no later component can undo them.
        wp_add_inline_style( $final_style_handle, yatoon_apple_polish_inline_css() );
        // Keep the Google control compact even when a theme/page builder applies
        // broad SVG rules. This is attached to the stylesheet that is actually
        // enqueued in both bundled production and SCRIPT_DEBUG modes.
        // 4.6.1 V2: the static override layer moved out of this file and into
        // assets/css/yatoon-booking-final.css so browsers can cache it. It is
        // enqueued last, and depends on the final stylesheet handle, so it still
        // wins every cascade fight it was written to win.
        // Same RTL convention the generated chunks use: "<name>.min-rtl.css".
        $final_css_rtl  = is_rtl() ? '-rtl' : '';
        $final_css_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-booking-final' . YATOON_ASSET_SUFFIX . $final_css_rtl . '.css';
        if ( ! file_exists( $final_css_file ) ) {
            $final_css_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-booking-final' . $final_css_rtl . '.css';
        }
        if ( ! file_exists( $final_css_file ) ) {
            $final_css_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-booking-final.css';
        }
        $final_css_rel  = str_replace( SBS_PLUGIN_DIR, '', $final_css_file );
        YATOON_Asset_Fingerprint::enqueue_style(
            'yatoon-booking-final',
            $final_css_rel,
            array( $final_style_handle ),
            SBS_VERSION . '.' . ( file_exists( $final_css_file ) ? filemtime( $final_css_file ) : '0' )
        );
        $final_style_handle = 'yatoon-booking-final';

        // Merchant controls for the booking title and appointment-type cards.
        $appt_type_layout = get_option( 'yatoon_appt_type_layout', 'stacked' );
        $appt_type_layout = in_array( $appt_type_layout, array( 'stacked', 'side-by-side' ), true ) ? $appt_type_layout : 'stacked';
        $appt_type_size = get_option( 'yatoon_appt_type_size', 'compact' );
        $appt_type_size = in_array( $appt_type_size, array( 'compact', 'standard', 'large' ), true ) ? $appt_type_size : 'compact';
        $appt_type_title_size = max( 12, min( 24, absint( get_option( 'yatoon_appt_type_title_size', 18 ) ) ) );
        $appt_type_layout_css = 'side-by-side' === $appt_type_layout
            ? '.sbs-booking-container .sbs-appt-type-layout-side-by-side .sbs-appt-type-cards{display:grid!important;grid-template-columns:repeat(2,minmax(0,1fr))!important}'
            : '.sbs-booking-container .sbs-appt-type-layout-stacked .sbs-appt-type-cards{display:flex!important;flex-direction:column!important}';
        $appt_type_sizes_css = array(
            'compact'  => '.sbs-booking-container .sbs-appt-type-size-compact .sbs-appt-type-card{min-height:56px!important;padding:8px 10px!important}.sbs-booking-container .sbs-appt-type-size-compact .sbs-appt-type-icon{width:28px!important;height:28px!important;font-size:18px!important}',
            'standard' => '.sbs-booking-container .sbs-appt-type-size-standard .sbs-appt-type-card{min-height:64px!important;padding:10px 12px!important}.sbs-booking-container .sbs-appt-type-size-standard .sbs-appt-type-icon{width:32px!important;height:32px!important;font-size:20px!important}',
            'large'    => '.sbs-booking-container .sbs-appt-type-size-large .sbs-appt-type-card{min-height:80px!important;padding:12px 14px!important}.sbs-booking-container .sbs-appt-type-size-large .sbs-appt-type-icon{width:40px!important;height:40px!important;font-size:23px!important}',
        );
        // Keep the card title above its description on every screen width.
        // Reduce empty space, never constrain the height of translated descriptions.
        // Keep geometry here so bundled, unbundled and RTL assets share the settings.
        $appt_type_css = '.sbs-booking-container .sbs-form-step .sbs-appt-type-wrap{padding:12px!important}'
            . '.sbs-booking-container .sbs-appt-type-wrap .sbs-appt-type-label{margin-bottom:8px!important}'
            . '.sbs-booking-container .sbs-appt-type-wrap .sbs-appt-type-cards{gap:8px!important}'
            . '.sbs-booking-container .sbs-appt-type-wrap .sbs-appt-type-card{height:auto!important;gap:10px!important;text-align:start!important;min-width:0!important}'
            . '.sbs-booking-container .sbs-appt-type-wrap .sbs-appt-type-text{display:flex!important;flex:1 1 auto!important;flex-direction:column!important;gap:2px!important;min-width:0!important;white-space:normal!important;overflow-wrap:anywhere}'
            . '.sbs-booking-container .sbs-appt-type-wrap .sbs-appt-type-sub{font-size:12px!important;line-height:1.4!important;white-space:normal!important}'
            . '.sbs-booking-container .sbs-appt-type-wrap .sbs-appt-type-check{width:18px!important;height:18px!important;flex:0 0 18px!important}'
            . $appt_type_layout_css
            . $appt_type_sizes_css[ $appt_type_size ]
            . '.sbs-booking-container .sbs-appt-type-wrap .sbs-appt-type-title{font-size:' . $appt_type_title_size . 'px!important}';
        if ( 'side-by-side' === $appt_type_layout ) {
            $appt_type_css .= '@media(max-width:640px){.sbs-booking-container .sbs-appt-type-layout-side-by-side .sbs-appt-type-cards{grid-template-columns:minmax(0,1fr)!important}}';
        }
        wp_add_inline_style( $final_style_handle, $appt_type_css );

        if ( $use_css_bundles ) {
            // Color schemes + service image frame + theme armor + responsive
            // layout, in that order, as one cached file.
            YATOON_Asset_Fingerprint::enqueue_style(
                'yatoon-booking-responsive',
                $layers_bundle_rel,
                array( $final_style_handle ),
                SBS_VERSION . '.' . filemtime( SBS_PLUGIN_DIR . $layers_bundle_rel )
            );
            $final_style_handle = 'yatoon-booking-responsive';
        } else {
            // 4.7.6: a separate, scoped color-scheme layer keeps Light/Dark
            // concerns out of the three brand templates and their component CSS.
            $color_scheme_css_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-color-schemes' . YATOON_ASSET_SUFFIX . '.css';
            if ( ! file_exists( $color_scheme_css_file ) ) {
                $color_scheme_css_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-color-schemes.css';
            }
            YATOON_Asset_Fingerprint::enqueue_style(
                'yatoon-color-schemes',
                str_replace( SBS_PLUGIN_DIR, '', $color_scheme_css_file ),
                array( $final_style_handle ),
                SBS_VERSION . '.' . ( file_exists( $color_scheme_css_file ) ? filemtime( $color_scheme_css_file ) : '0' )
            );
            $final_style_handle = 'yatoon-color-schemes';

            // 4.7.1: one final, separately cached image layer prevents older
            // theme/builder 16:9 and 4:3 rules from making service artwork look
            // inconsistent. The saved per-service crop point remains respected.
            $service_image_frame_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-service-image-frame.css';
            YATOON_Asset_Fingerprint::enqueue_style(
                'yatoon-service-image-frame',
                'assets/css/yatoon-service-image-frame.css',
                array( $final_style_handle ),
                SBS_VERSION . '.' . ( file_exists( $service_image_frame_file ) ? filemtime( $service_image_frame_file ) : '0' )
            );
            $final_style_handle = 'yatoon-service-image-frame';

            // 4.7.2 build 4721: theme armor. Two problems are answered by one file
            // whose name carries the build number.
            //
            // Themes that skin the bare `button` element globally (Astra and most
            // page builders set background-color, border-radius, padding and
            // text-transform on it) repainted the mobile cart bar's controls,
            // because those are plain buttons the flow deliberately leaves
            // unstyled. Rules that neutralise that already existed in
            // yatoon-booking-final.css -- but on a site that strips ?ver= from
            // asset URLs the browser never fetches the updated file, so they never
            // arrive. This layer is self-sufficient for that reason: it repeats
            // what it needs rather than assuming the other stylesheets on the page
            // are the versions that shipped with this release.
            $armor_css_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-theme-armor-4723' . YATOON_ASSET_SUFFIX . '.css';
            if ( ! file_exists( $armor_css_file ) ) {
                $armor_css_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-theme-armor-4723.css';
            }
            if ( file_exists( $armor_css_file ) ) {
                YATOON_Asset_Fingerprint::enqueue_style(
                    'yatoon-theme-armor',
                    str_replace( SBS_PLUGIN_DIR, '', $armor_css_file ),
                    array( $final_style_handle ),
                    SBS_VERSION . '.' . filemtime( $armor_css_file )
                );
                $final_style_handle = 'yatoon-theme-armor';
            }

            // Tablet layouts need a full-width booking column; ordering the sidebar
            // separately also prevents old rail rules from swapping grid widths.
            $responsive_css_rel = 'assets/css/yatoon-booking-responsive' . YATOON_ASSET_SUFFIX . $final_css_rtl . '.css';
            YATOON_Asset_Fingerprint::enqueue_style(
                'yatoon-booking-responsive',
                $responsive_css_rel,
                array( $final_style_handle ),
                SBS_VERSION . '.' . filemtime( SBS_PLUGIN_DIR . $responsive_css_rel )
            );
            $final_style_handle = 'yatoon-booking-responsive';
        }

        // Keep the AI helper hierarchy and result-card spacing consistent in
        // wide layouts too; this is intentionally inline so minified assets
        // and theme/page-builder styles cannot restore the old flex layout.
        wp_add_inline_style( $final_style_handle, '.sbs-booking-container .yatoon-ai-helper:not(.is-collapsed) .yatoon-ai-helper-header{display:block!important;position:relative!important;padding:0 40px 0 0!important}.sbs-booking-container .yatoon-ai-helper:not(.is-collapsed) .yatoon-ai-helper-header strong{display:block!important;line-height:1.3!important}.sbs-booking-container .yatoon-ai-helper:not(.is-collapsed) .yatoon-ai-helper-header>span{display:block!important;margin-top:6px!important;line-height:1.45!important}.sbs-booking-container .yatoon-ai-helper:not(.is-collapsed) .yatoon-ai-collapse{display:inline-flex!important;align-items:center!important;justify-content:center!important;top:0!important;right:0!important;left:auto!important;width:30px!important;height:30px!important;min-width:30px!important;padding:0!important;border:1px solid #e2e8f0!important;border-radius:10px!important;background:#f8fafc!important;color:#64748b!important;box-shadow:0 2px 6px rgba(15,23,42,.06)!important;font-size:0!important;line-height:1!important}.sbs-booking-container .yatoon-ai-helper:not(.is-collapsed) .yatoon-ai-collapse::before{content:"⌃";font-size:18px!important;font-weight:700!important;line-height:1!important}.sbs-booking-container .yatoon-ai-helper:not(.is-collapsed) .yatoon-ai-collapse:hover{border-color:#cbd5e1!important;background:#eef2f7!important;color:#334155!important}.sbs-booking-container .sbs-services-list{margin-top:14px!important}' );

        // Apply the collapsed state globally as well; the original state rules
        // were scoped to mobile and allowed the blue close button to leak into
        // wide layouts when the helper started collapsed.
        wp_add_inline_style( $final_style_handle, '.sbs-booking-container .yatoon-ai-helper.is-collapsed .yatoon-ai-helper-header,.sbs-booking-container .yatoon-ai-helper.is-collapsed .yatoon-ai-helper-body,.sbs-booking-container .yatoon-ai-helper:not(.is-collapsed) .yatoon-ai-toggle{display:none!important}.sbs-booking-container .yatoon-ai-helper.is-collapsed .yatoon-ai-collapse{display:none!important}.sbs-booking-container .yatoon-ai-helper.is-collapsed .yatoon-ai-toggle{display:flex!important;align-items:center!important;justify-content:space-between!important;width:100%!important;min-height:44px!important;margin:0!important;padding:11px 14px!important;box-sizing:border-box!important;border:1px solid #e2e8f0!important;border-radius:14px!important;background:#f8fafc!important;color:#334155!important;box-shadow:0 2px 8px rgba(15,23,42,.05)!important}.sbs-booking-container .yatoon-ai-helper:not(.is-collapsed) .yatoon-ai-collapse{position:absolute!important}' );

        // 4.6.1 card on file (Stripe), 4.11.0 also Square. The class enqueues
        // its own processor SDK, so this shared file names no payment host.
        if ( class_exists( 'YATOON_Card_On_File' ) && method_exists( 'YATOON_Card_On_File', 'enqueue_assets' ) ) {
            YATOON_Card_On_File::enqueue_assets( $min_js );
        }

        // Keep navigation and booking logic as separate cacheable files. The
        // previous production bundle duplicated the category component inside
        // a 270+ KiB monolith and forced a full redownload when either changed.
        // Payment-provider code is a third, lazy chunk localized below.
        YATOON_Share_Booking::enqueue_assets( $final_style_handle );
        // Loaded after the production core and final theme layers. The fresh filename
        // also bypasses caches that strip query-string version parameters.
        if ( $use_css_bundles ) {
            // Seasonal viewport layer + discovery styles, in that order.
            YATOON_Asset_Fingerprint::enqueue_style(
                'yatoon-seasonal-viewport-4781',
                $extras_bundle_rel,
                array( $final_style_handle ),
                SBS_VERSION . '.' . filemtime( SBS_PLUGIN_DIR . $extras_bundle_rel )
            );
        } else {
            $seasonal_css_file = SBS_PLUGIN_DIR . 'assets/css/yatoon-seasonal-viewport-4781.css';
            YATOON_Asset_Fingerprint::enqueue_style(
                'yatoon-seasonal-viewport-4781',
                'assets/css/yatoon-seasonal-viewport-4781.css',
                array( $final_style_handle ),
                SBS_VERSION . '.' . filemtime( $seasonal_css_file )
            );
            YATOON_Asset_Fingerprint::enqueue_style(
                'yatoon-booking-discovery', 'assets/css/yatoon-booking-discovery.css',
                array( 'yatoon-seasonal-viewport-4781' ), YATOON_INTERNAL_BUILD
            );
        }
        YATOON_Asset_Fingerprint::enqueue_script( 'yatoon-category-bar-423', 'assets/js/' . $category_slug . $category_min_js . '.js', array( 'jquery' ), $category_bar_js_ver, true );
        // 4.8.5: the booking form ships as four ordered files -- the core
        // (frontend.js, which carries yatoonData and translations), two
        // feature files that add methods to the form, and frontend-boot.js,
        // which starts the form only after every part has loaded. Production
        // loads them as one pre-joined file; SCRIPT_DEBUG loads each source.
        $frontend_bundle_rel  = 'assets/js/frontend.bundle.min.js';
        $frontend_bundle_file = SBS_PLUGIN_DIR . $frontend_bundle_rel;
        $use_js_bundle        = ! $is_debug && file_exists( $frontend_bundle_file );
        if ( $use_js_bundle ) {
            YATOON_Asset_Fingerprint::enqueue_script( 'sbs-frontend-js', $frontend_bundle_rel, array( 'jquery', 'yatoon-category-bar-423', 'yatoon-share-booking' ), $asset_build . '.' . filemtime( $frontend_bundle_file ), true );
        } else {
            YATOON_Asset_Fingerprint::enqueue_script( 'sbs-frontend-js', 'assets/js/frontend' . $min_js . '.js', array( 'jquery', 'yatoon-category-bar-423', 'yatoon-share-booking' ), $frontend_js_ver, true );
        }
        YATOON_Asset_Fingerprint::enqueue_style( 'yatoon-gender-preference', 'assets/css/gender-preference.css', array(), YATOON_INTERNAL_BUILD );
        $yatoon_part_dep = 'sbs-frontend-js';
        foreach ( $use_js_bundle ? array() : array( 'flow', 'cart', 'boot' ) as $yatoon_part ) {
            $yatoon_part_rel  = 'assets/js/frontend-' . $yatoon_part . $min_js . '.js';
            $yatoon_part_file = SBS_PLUGIN_DIR . $yatoon_part_rel;
            if ( ! file_exists( $yatoon_part_file ) ) {
                $yatoon_part_rel  = 'assets/js/frontend-' . $yatoon_part . '.js';
                $yatoon_part_file = SBS_PLUGIN_DIR . $yatoon_part_rel;
            }
            YATOON_Asset_Fingerprint::enqueue_script( 'sbs-frontend-' . $yatoon_part, $yatoon_part_rel, array( $yatoon_part_dep ), $asset_build . '.' . ( file_exists( $yatoon_part_file ) ? filemtime( $yatoon_part_file ) : '0' ), true );
            $yatoon_part_dep = 'sbs-frontend-' . $yatoon_part;
        }
        // Seasonal decorations live at the document level so transformed or clipped page-builder wrappers
        // cannot confine them to the booking widget's first viewport.
        wp_add_inline_script( 'sbs-frontend-js', '(function(){function mount(){if(!document.body)return;document.querySelectorAll(".yatoon-snowfall-layer,.yatoon-bat-layer,.yatoon-pumpkin-layer,.yatoon-leaf-layer").forEach(function(layer){if(layer.dataset.yatoonViewportLayer)return;var root=layer.closest(".sbs-booking-container");if(!root)return;var theme=(root.className.match(/yatoon-template-[a-z0-9-]+/)||[])[0]||"";layer.dataset.yatoonTemplate=theme.replace("yatoon-template-","");layer.dataset.yatoonColorScheme=root.getAttribute("data-yatoon-color-scheme")||"follow-system";layer.classList.add("yatoon-effect-viewport-layer");layer.dataset.yatoonViewportLayer="1";document.body.appendChild(layer);});}if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",mount,{once:true});else mount();})();', 'after' );
        // If a browser has a corrupt/stale stylesheet cached, the booking HTML
        // is still present but every step becomes visible as plain checkboxes.
        // Detect that unmistakable state and load a fresh full stylesheet once,
        // without asking the customer to clear Chrome data or use Incognito.
        $recovery_css_url = SBS_PLUGIN_URL . 'assets/css/frontend' . $min_css . '.css?ver=' . rawurlencode( $asset_build ) . '&yatoon_recover=1';
        wp_add_inline_script( 'sbs-frontend-js', '(function(){window.addEventListener("load",function(){setTimeout(function(){var c=document.querySelector(".sbs-booking-container"),inactive=document.querySelector(".sbs-form-step:not(.active)"),option=document.querySelector(".sbs-option-item");if(!c)return;var broken=(inactive&&getComputedStyle(inactive).display!=="none")||(option&&getComputedStyle(option).display!=="flex")||!getComputedStyle(c).getPropertyValue("--apple-ink").trim();if(!broken||document.getElementById("yatoon-css-recovery"))return;var l=document.createElement("link");l.id="yatoon-css-recovery";l.rel="stylesheet";l.href=' . wp_json_encode( $recovery_css_url ) . ';document.head.appendChild(l);},350);});})();', 'after' );
        // Without this the booking flow -- which draws essentially all of its
        // copy from JS -- stays English in every locale.
        yatoon_set_script_i18n( 'sbs-frontend-js' );
        // Cloudflare Turnstile's remote script is not enqueued in the free
        // WordPress.org-safe package; remote offloaded scripts fail plugin checks.

        // External phone assets are intentionally not loaded in this build.
        // Inject brand CSS variables
        $primary        = get_option('yatoon_primary_color',      '#ec4899');
        $price_color    = get_option('yatoon_price_color',        '#ec4899');
        $banner_bg      = get_option('yatoon_banner_bg_color',    '#fdf2f8');
        $banner_text    = get_option('yatoon_banner_text_color',  '#9d174d');
        $banner_btn     = get_option('yatoon_banner_btn_color',   '#ec4899');
        $textus_bg      = get_option('yatoon_textus_bg_color',    '#ec4899');
        $textus_text    = get_option('yatoon_textus_text_color',  '#ffffff');
        $secondary      = get_option('yatoon_secondary_color',    '#f9a8d4');
        $text           = get_option('yatoon_text_color',         '#1a1a1a');
        $accent         = get_option('yatoon_accent_color',       '#000000');
        $plugin_bg      = sanitize_hex_color(get_option('yatoon_plugin_page_bg_color', '#f5f5f7')) ?: '#f5f5f7';
        $plugin_card_bg = sanitize_hex_color(get_option('yatoon_plugin_card_bg_color', '#ffffff')) ?: '#ffffff';
        // An explicitly saved Read more colour remains authoritative. When no
        // colour has ever been saved, omit the custom property below so each
        // template resolves it from its own --primary-color token.
        $readmore_saved = get_option('sbs_readmore_color', null);
        if (null === $readmore_saved) {
            $readmore_saved = get_option('yatoon_readmore_color', null);
        }
        $readmore_color = is_string($readmore_saved) ? sanitize_hex_color($readmore_saved) : null;
        $readmore_css   = $readmore_color ? "--sbs-readmore: {$readmore_color};" : '';
        // NOTE: the Shape & Typography admin UI (settings.php) saves these
        // under sbs_button_radius/sbs_card_radius/sbs_font_family - the
        // yatoon_* names were legacy/unused option names nothing wrote to,
        // same class of mismatch already worked around below for
        // sbs_main_title_size.
        $btn_r          = intval(get_option('sbs_button_radius', get_option('yatoon_button_radius', 8)));
        $card_r         = intval(get_option('sbs_card_radius',   get_option('yatoon_card_radius',   12)));
        $font           = get_option('sbs_font_family', get_option('yatoon_font_family', 'system'));
        $heading_font   = get_option('sbs_heading_font', get_option('yatoon_heading_font', 'bebas'));
        $heading_color  = get_option('sbs_heading_color', get_option('yatoon_heading_color', '#ec4899'));
        $heading_size   = intval(get_option('sbs_heading_size', get_option('yatoon_heading_size', 32)));
        $main_title_sz  = intval(get_option('sbs_main_title_size', get_option('yatoon_main_title_size', 34)));
        $cat_tab_sz     = (float) get_option('sbs_cat_tab_size', get_option('yatoon_cat_tab_size', 15));
        $cat_tab_sz     = max(8, min(28, $cat_tab_sz));
        $cat_tab_mobile_sz = max(8, min(12, $cat_tab_sz));
        $booking_template = sanitize_key((string) get_option('yatoon_booking_template', 'beauty'));
        // Named themes own their complete visual language. Custom is the
        // explicit opt-in for the merchant's saved palette and per-button
        // colours; never infer it merely because legacy default rows exist.
        $is_custom_template = 'custom' === $booking_template;
        $template_palettes = array(
            'beauty' => array('#db2777', '#be185d', '#fce7f3', '#1a1a1a', '#db2777', '#db2777'),
            'clean'  => array('#2563eb', '#1d4ed8', '#eff6ff', '#111827', '#2563eb', '#111827'),
            'luxury' => array('#92722a', '#78591e', '#fdf8ee', '#1a1109', '#92722a', '#92722a'),
        );
        if (isset($template_palettes[ $booking_template ])) {
            list($primary, $secondary, $banner_bg, $text, $price_color, $heading_color) = $template_palettes[ $booking_template ];
            $banner_text    = $booking_template === 'luxury' ? '#5c4414' : ( $booking_template === 'clean' ? '#1e40af' : '#9d174d' );
            $banner_btn     = $primary;
            $textus_bg      = $primary;
            $heading_color  = get_option('sbs_heading_color', get_option('yatoon_heading_color', $heading_color));
        }

        // 4.13.2: the Text Us button follows the booking theme unless the owner picked
        // its own colours. A stored pink/white pair is the old default, not a choice.
        $textus_bg_set   = strtolower( (string) get_option( 'yatoon_textus_bg_color', '' ) );
        $textus_text_set = strtolower( (string) get_option( 'yatoon_textus_text_color', '' ) );
        if ( ! isset( $template_palettes[ $booking_template ] ) && ( '' === $textus_bg_set || '#ec4899' === $textus_bg_set ) ) {
            $textus_bg = $primary;
        }
        if ( '' === $textus_text_set || '#ffffff' === $textus_text_set ) {
            $textus_text = yatoon_readable_text_color( $textus_bg );
        }

        // -- Button fonts (per-button, falls back to shared sbs_btn_font) --------
        $btn_font_key        = get_option('yatoon_btn_font',          'system');
        $add_btn_font_key    = get_option('yatoon_add_btn_font',      $btn_font_key);
        $back_btn_font_key   = get_option('yatoon_back_btn_font',     $btn_font_key);
        $cont_btn_font_key   = get_option('sbs_continue_btn_font', $btn_font_key);
        $more_btn_font_key   = get_option('sbs_addmore_btn_font',  $btn_font_key);
        $more2_btn_font_key  = get_option('sbs_addmore2_btn_font', $btn_font_key);
        $more3_btn_font_key  = get_option('sbs_addmore3_btn_font', $btn_font_key);
        $conf_btn_font_key   = get_option('sbs_confirm_btn_font',  $btn_font_key);

        // -- Per-button settings ----------------------------------------------
        $add_btn_has_custom_color = $is_custom_template;
        $add_btn_label    = get_option('yatoon_add_btn_label',          'Add');
        $add_btn_size     = intval(get_option('yatoon_add_btn_size',    14));
        $add_btn_color    = get_option('yatoon_add_btn_text_color',     '#ffffff');
        $add_btn_bg       = get_option('yatoon_add_btn_bg_color',       '#ec4899');

        $back_btn_has_custom_color = $is_custom_template;
        $back_btn_label   = get_option('yatoon_back_btn_label',         'Back');
        $back_btn_size    = intval(get_option('yatoon_back_btn_size',   14));
        $back_btn_color   = get_option('yatoon_back_btn_text_color',    '#374151');
        $back_btn_bg      = get_option('yatoon_back_btn_bg_color',      '#f3f4f6');

        $cont_btn_has_custom_color = $is_custom_template;
        $cont_btn_label   = get_option('sbs_continue_btn_label',     'Continue');
        $cont_btn_size    = intval(get_option('sbs_continue_btn_size', 15));
        $cont_btn_color   = get_option('sbs_continue_btn_text_color', '#ffffff');
        $cont_btn_bg      = get_option('sbs_continue_btn_bg_color',   '#008a00');

        $more_btn_has_custom_color = $is_custom_template;
        $more_btn_label   = get_option('sbs_addmore_btn_label',      __( 'Add Another Appointment', 'yatoon-booking-system' ));
        $more_btn_size    = intval(get_option('sbs_addmore_btn_size', 14));
        $more_btn_color   = get_option('sbs_addmore_btn_text_color',  '#ffffff');
        $more_btn_bg      = get_option('sbs_addmore_btn_bg_color',    '#ec4899');

        $more2_btn_has_custom_color = $is_custom_template;
        $more2_btn_label  = get_option('sbs_addmore2_btn_label',      '+ Add More Services');
        $more2_btn_size   = intval(get_option('sbs_addmore2_btn_size', 16));
        $more2_btn_color  = get_option('sbs_addmore2_btn_text_color',  '#ffffff');
        $more2_btn_bg     = get_option('sbs_addmore2_btn_bg_color',    '#e00000');

        $more3_btn_has_custom_color = $is_custom_template;
        $more3_btn_label  = get_option('sbs_addmore3_btn_label',      '+ Add More Services');
        $more3_btn_size   = intval(get_option('sbs_addmore3_btn_size', 13));
        $more3_btn_color  = get_option('sbs_addmore3_btn_text_color',  '#ffffff');
        $more3_btn_bg     = get_option('sbs_addmore3_btn_bg_color',    '#e00000');

        $add_for_person_btn_has_custom_color = $is_custom_template;
        $add_for_person_btn_label  = get_option('sbs_add_for_person_btn_label',      '+ Add Service for');
        if (trim($add_for_person_btn_label) === '+ Add Service for') {
            $add_for_person_btn_label = 'Add service for';
        }
        $add_for_person_btn_size   = intval(get_option('sbs_add_for_person_btn_size', 12));
        $add_for_person_btn_color  = get_option('sbs_add_for_person_btn_text_color',  '#ffffff');
        $add_for_person_btn_bg     = get_option('sbs_add_for_person_btn_bg_color',    '#16a34a');
        $add_for_person_btn_radius = intval(get_option('sbs_add_for_person_btn_radius', 20));

        $add_guest_btn_has_custom_color = $is_custom_template;
        $add_guest_btn_label  = get_option('sbs_add_guest_btn_label',      '+ Add Guest Together');
        if (in_array(trim($add_guest_btn_label), array('+ Add Guest', '+ Add Guest Together'), true)) {
            $add_guest_btn_label = __( 'Add guest together', 'yatoon-booking-system' );
        }
        $add_guest_btn_size   = intval(get_option('sbs_add_guest_btn_size', 12));
        $add_guest_btn_color  = get_option('sbs_add_guest_btn_text_color',  '#16a34a');
        $add_guest_btn_bg     = get_option('sbs_add_guest_btn_bg_color',    '#f0fdf4');
        $add_guest_btn_radius = intval(get_option('sbs_add_guest_btn_radius', 20));
        $max_guests_together  = yatoon_effective_max_guests();

        $conf_btn_has_custom_color = $is_custom_template;
        $conf_btn_label   = get_option('sbs_confirm_btn_label',      'Confirm All Bookings');
        $conf_btn_size    = intval(get_option('sbs_confirm_btn_size', 15));
        $conf_btn_color   = get_option('sbs_confirm_btn_text_color',  '#ffffff');
        $conf_btn_bg      = get_option('sbs_confirm_btn_bg_color',    '#16a34a');

        $conf_single_btn_has_custom_color = $is_custom_template;
        $conf_single_btn_label = get_option('sbs_confirm_single_btn_label', 'Confirm Booking');
        $conf_single_btn_size  = intval(get_option('sbs_confirm_single_btn_size', 15));
        $conf_single_btn_color = get_option('sbs_confirm_single_btn_text_color',  '#ffffff');
        $conf_single_btn_bg    = get_option('sbs_confirm_single_btn_bg_color',    '#16a34a');

        // Per-button border radius
        $add_btn_radius          = intval(get_option('yatoon_add_btn_radius',          20));
        $back_btn_radius         = intval(get_option('yatoon_back_btn_radius',         20));
        $cont_btn_radius         = intval(get_option('sbs_continue_btn_radius',     20));
        $more_btn_radius         = intval(get_option('sbs_addmore_btn_radius',      20));
        $more2_btn_radius        = intval(get_option('sbs_addmore2_btn_radius',     20));
        $more3_btn_radius        = intval(get_option('sbs_addmore3_btn_radius',     20));
        $conf_btn_radius         = intval(get_option('sbs_confirm_btn_radius',      20));
        $conf_single_btn_radius  = intval(get_option('sbs_confirm_single_btn_radius', 20));

        // -- Google Fonts map (body + heading + button) -----------------------
        $all_gfonts = array(
            'system'       => array(null,                null),
            'inter'        => array('Inter',             'Inter:wght@400;500;600;700'),
            'poppins'      => array('Poppins',           'Poppins:wght@400;500;600;700'),
            'roboto'       => array('Roboto',            'Roboto:wght@400;500;700'),
            'montserrat'   => array('Montserrat',        'Montserrat:wght@400;500;600;700'),
            'lato'         => array('Lato',              'Lato:wght@400;700'),
            'playfair'     => array('Playfair Display',  'Playfair+Display:wght@400;700'),
            'bebas'        => array('Bebas Neue',        'Bebas+Neue'),
            'anton'        => array('Anton',             'Anton'),
            'black_han'    => array('Black Han Sans',    'Black+Han+Sans'),
            'boogaloo'     => array('Boogaloo',          'Boogaloo'),
            'archivo_black'=> array('Archivo Black',     'Archivo+Black'),
            'oswald'       => array('Oswald',            'Oswald:wght@400;600;700'),
            'exo'          => array('Exo 2',             'Exo+2:wght@400;700;900'),
            'playfair_h'   => array('Playfair Display',  'Playfair+Display:wght@700;900'),
            'nunito'       => array('Nunito',            'Nunito:wght@400;600;700'),
            'raleway'      => array('Raleway',           'Raleway:wght@400;600;700'),
            'ubuntu'       => array('Ubuntu',            'Ubuntu:wght@400;500;700'),
        );

        // Body font. WordPress.org does not permit a plugin to offload static
        // assets to a remote font CDN. Named families remain useful when the
        // active theme (or a site-local stylesheet) already provides them;
        // otherwise the system stack is the deterministic fallback.
        $font_stack  = 'system-ui, -apple-system, sans-serif';
        $font_import = '';
        if (isset($all_gfonts[ $font ]) && $all_gfonts[ $font ][0]) {
            $font_stack = "'" . $all_gfonts[ $font ][0] . "', system-ui, -apple-system, sans-serif";
        }

        // Heading font
        $hfont_stack  = 'system-ui, -apple-system, sans-serif';
        $hfont_import = '';
        if (isset($all_gfonts[ $heading_font ])) {
            if ($all_gfonts[ $heading_font ][0]) {
                $hfont_stack = "'" . $all_gfonts[ $heading_font ][0] . "', system-ui, -apple-system, sans-serif";
            }
        }

        // -- Resolve font stack for each button separately -------------------
        function yatoon_resolve_font( $key, &$all_gfonts ) {
            if (isset($all_gfonts[ $key ]) && $all_gfonts[ $key ][0]) {
                return array(
                    "'" . $all_gfonts[ $key ][0] . "', system-ui, -apple-system, sans-serif",
                    '',
                );
            }
            return array('inherit', '');
        }
        list($add_btn_font_stack,  $add_btn_font_import)  = yatoon_resolve_font($add_btn_font_key,  $all_gfonts);
        list($back_btn_font_stack, $back_btn_font_import) = yatoon_resolve_font($back_btn_font_key, $all_gfonts);
        list($cont_btn_font_stack, $cont_btn_font_import) = yatoon_resolve_font($cont_btn_font_key, $all_gfonts);
        list($more_btn_font_stack, $more_btn_font_import) = yatoon_resolve_font($more_btn_font_key, $all_gfonts);
        list($more2_btn_font_stack, $more2_btn_font_import) = yatoon_resolve_font($more2_btn_font_key, $all_gfonts);
        list($more3_btn_font_stack, $more3_btn_font_import) = yatoon_resolve_font($more3_btn_font_key, $all_gfonts);
        list($conf_btn_font_stack, $conf_btn_font_import) = yatoon_resolve_font($conf_btn_font_key, $all_gfonts);

        // Remote font imports are intentionally unsupported in distributable
        // builds; keep the existing composition variable empty.
        $all_imports = '';

        // A specifically saved Read more colour is independent of the theme
        // choice. All other merchant palette values are Custom-only so named
        // themes cannot be recoloured by legacy default option rows.
        $custom_css = $readmore_css ? ":root { {$readmore_css} }" : '';
        $custom_css .= $is_custom_template ? "
        {$all_imports}
        :root {
            /* --primary-* mirrors --sbs-primary/secondary/light below so the
               base .sbs-booking-container styles (and anything not wrapped
               in a .yatoon-template-beauty/clean/luxury class) always follow
               the merchant's actual configured color instead of the static
               CSS default. The .yatoon-template-* classes further down still
               set their own --primary-* too (higher specificity, so they
               keep winning for the three named templates) - this line is
               what makes the *base* value correct for everything else. The
               structural --apple-ink/--apple-surface neutrals are untouched
               and stay black/white as designed. */
            --primary-color:       {$primary};
            --primary-hover:       {$secondary};
            --primary-light:       {$banner_bg};
            --primary-bg:          color-mix(in srgb, {$primary} 4%, transparent);
            --sbs-primary:          {$primary};
            --sbs-secondary:        {$secondary};
            --sbs-text:             {$text};
            --sbs-accent:           {$accent};
            --sbs-plugin-bg:        {$plugin_bg};
            --sbs-plugin-card-bg:   {$plugin_card_bg};
            --sbs-btn-radius:       {$btn_r}px;
            --sbs-card-radius:      {$card_r}px;
            --sbs-font:             {$font_stack};
            --sbs-hfont:            {$hfont_stack};
            --sbs-heading-color:    {$heading_color};
            --sbs-heading-size:     {$heading_size}px;
            --sbs-main-title-sz:    {$main_title_sz}px;
            --sbs-cat-tab-sz:       clamp(8px, calc(-7.35px + 4.5vw), {$cat_tab_sz}px);
            --sbs-price-color:      {$price_color};
            --sbs-banner-bg:        {$banner_bg};
            --sbs-banner-text:      {$banner_text};
            --sbs-banner-btn:       {$banner_btn};
            --sbs-textus-bg:        {$textus_bg};
            --sbs-textus-text:      {$textus_text};
        }
        .sbs-booking-container { font-family: var(--sbs-font); color: var(--sbs-text); }
        /* Price color */
        .sbs-service-price, .sbs-option-price { color: var(--sbs-price-color) !important; }
        /* Text Us button */
        #sbs-text-us-btn { background: var(--sbs-textus-bg) !important; color: var(--sbs-textus-text) !important; box-shadow: 0 4px 16px color-mix(in srgb, var(--sbs-textus-bg) 40%, transparent) !important; }
        .sbs-service-item.selected, .sbs-option-item.selected { border-color: var(--sbs-primary); }
        .sbs-cart-bar { border-top: 3px solid var(--sbs-primary); }

        /* Category section titles */
        .sbs-category-title {
            font-family: var(--sbs-hfont) !important;
            color: var(--sbs-heading-color) !important;
            font-size: var(--sbs-heading-size) !important;
            font-weight: 900 !important;
            letter-spacing: .03em;
            text-shadow: 2px 2px 0px rgba(0,0,0,.12), 3px 3px 6px rgba(0,0,0,.10);
        }
        /* Book Your Appointment main title */
        .sbs-page-title, #sbs-main-title, #sbs-add-more-title {
            font-size: var(--sbs-main-title-sz) !important;
            font-weight: 800 !important;
        }
        /* Category tabs */
        .sbs-cat-tab {
            font-size: var(--sbs-cat-tab-sz);
            font-weight: 600 !important;
        }
        @media (max-width: 782px) {
            .sbs-category-tabs-wrap,
            body.sbs-booking-immersive .sbs-category-tabs-wrap {
                position: static !important;
                top: auto !important;
                z-index: auto !important;
                margin: 0 0 4px !important;
                padding: 0 0 4px !important;
                overflow: visible !important;
                background: transparent !important;
                backdrop-filter: none !important;
            }
            .sbs-category-tabs,
            body.sbs-booking-immersive .sbs-category-tabs {
                display: flex !important;
                gap: 7px !important;
                max-width: 100% !important;
                padding: 0 2px 4px !important;
                overflow-x: auto !important;
                overflow-y: hidden !important;
                scroll-padding-left: 2px !important;
                -webkit-overflow-scrolling: touch;
            }
            .sbs-cat-tab,
            .sbs-category-tab,
            body.sbs-booking-immersive .sbs-cat-tab {
                flex: 0 0 auto !important;
                min-height: 36px !important;
                max-width: 142px !important;
                padding: 8px 10px !important;
                font-size: {$cat_tab_mobile_sz}px !important;
                line-height: 1.05 !important;
                letter-spacing: 0 !important;
                white-space: nowrap !important;
                overflow: hidden !important;
                text-overflow: ellipsis !important;
            }
            .sbs-cat-tab.active,
            .sbs-category-tab.active,
            body.sbs-booking-immersive .sbs-cat-tab.active {
                max-width: 156px !important;
            }
            .sbs-cat-more-btn,
            #sbs-cat-more-btn,
            body.sbs-booking-immersive #sbs-cat-more-btn {
                max-width: 94px !important;
            }
        }
        " : '';

        // Per-button dedicated overrides (Button Labels, Fonts & Colours admin
        // panel) - split out from $custom_css on purpose. Several later-loaded
        // stylesheets (apple-polish.css, yatoon-ui-polish.css) each carry their
        // own global "button skin" rules with !important on background/color/
        // border-radius for these same classes, tied to the separate "Primary
        // Action Buttons" setting or older skin variables. Because $custom_css
        // is attached to 'sbs-frontend-css' (loads before those files), the
        // dedicated per-button settings below were always losing to whichever
        // global skin rule happened to load last - not a caching issue, a
        // real specificity/order conflict. Attaching this block to the
        // last-loaded stylesheet instead ('yatoon-motion-polish') makes these
        // dedicated settings the true final word, without having to hunt down
        // and edit every competing rule in those other files.
        // 4.6.2: the per-button settings below were losing to the skin
        // stylesheets, and NOT because of load order. The booking container
        // always carries a .yatoon-template-* class (default "beauty"), and the
        // bundle ships rules like
        //     .yatoon-template-beauty .sbs-book-btn { background:...!important }
        // at specificity (0,2,0) -- plus (0,3,0) variants for :hover and
        // (0,3,0)/(0,4,0) for .sbs-btn-next/.sbs-btn-submit through
        // :not(:disabled):not(.is-disabled). The old override was a bare
        // .sbs-book-btn at (0,1,0). Between two !important declarations the
        // higher specificity wins regardless of which stylesheet was enqueued
        // last, so moving this block onto the final handle (4.6.1) could never
        // have fixed it: a merchant could set the ADD colour, see it in the
        // admin live preview, and still get the template's pink gradient on the
        // booking page. yatoon_btn_sel() repeats the class so an explicit
        // merchant setting outranks every skin, template and location rule.
        $add_btn_shadow        = yatoon_btn_glow( $add_btn_bg );
        $cont_btn_shadow       = yatoon_btn_glow( $cont_btn_bg );
        $conf_btn_shadow       = yatoon_btn_glow( $conf_btn_bg );
        $conf_single_btn_shadow = yatoon_btn_glow( $conf_single_btn_bg );

        $sel_add         = yatoon_btn_sel( '.sbs-book-btn' );
        $sel_back        = yatoon_btn_sel( '.sbs-btn-back' );
        // The persistent desktop/mobile CTAs also carry IDs. Include those IDs
        // in the existing override pipeline so the older ID-level skin rule
        // cannot beat either a merchant's explicit colours or the Dark default.
        $sel_next        = implode( ', ', array(
            yatoon_btn_sel( '.sbs-btn-next' ),
            yatoon_btn_sel( '#sbs-sidebar-next-btn' ),
            yatoon_btn_sel( '#sbs-cart-next-btn' ),
        ) );
        $sel_more        = yatoon_btn_sel( '.sbs-btn-add-more' );
        $sel_more2       = yatoon_btn_sel( '.sbs-btn-add-more-calendar', '.sbs-navigation-buttons' );
        $sel_more3       = yatoon_btn_sel( '.sbs-btn-add-more-banner', '#sbs-pending-services-banner' );
        $sel_for_person  = yatoon_btn_sel( '.sbs-add-service-for-person', '#sbs-pending-services-banner' );
        $sel_add_guest   = yatoon_btn_sel( '#sbs-banner-add-guest' );
        $sel_submit      = yatoon_btn_sel( '.sbs-btn-submit' );
        $sel_submit_one  = yatoon_btn_sel( '.sbs-btn-submit.sbs-btn-single' );

        // Per-button colour overrides belong to the Custom theme. Rendering
        // them for every template made a default #ec4899 row outrank a named
        // theme's own Add/CTA skin with !important.
        $btn_overrides_css = $is_custom_template ? "
        /* ADD / service button */
        {$sel_add} {
            background: {$add_btn_bg} !important;
            border-color: {$add_btn_bg} !important;
            {$add_btn_shadow}
            color: {$add_btn_color} !important;
            font-size: {$add_btn_size}px !important;
            font-family: {$add_btn_font_stack} !important;
            border-radius: {$add_btn_radius}px !important;
        }
        {$sel_add}:hover {
            background: {$add_btn_bg} !important;
            border-color: {$add_btn_bg} !important;
            color: {$add_btn_color} !important;
        }
        /* Back button */
        {$sel_back} {
            background: {$back_btn_bg} !important;
            color: {$back_btn_color} !important;
            font-size: {$back_btn_size}px !important;
            font-family: {$back_btn_font_stack} !important;
            border-radius: {$back_btn_radius}px !important;
        }
        {$sel_back}:hover {
            background: {$back_btn_bg} !important;
            color: {$back_btn_color} !important;
        }
        /* Continue button */
        {$sel_next} {
            background: {$cont_btn_bg} !important;
            border-color: {$cont_btn_bg} !important;
            {$cont_btn_shadow}
            color: {$cont_btn_color} !important;
            font-size: {$cont_btn_size}px !important;
            font-family: {$cont_btn_font_stack} !important;
            border-radius: {$cont_btn_radius}px !important;
        }
        {$sel_next}:hover {
            background: {$cont_btn_bg} !important;
            border-color: {$cont_btn_bg} !important;
            color: {$cont_btn_color} !important;
        }
        /* Add More Services button (Step 5 Review page) */
        {$sel_more} {
            background: {$more_btn_bg} !important;
            color: {$more_btn_color} !important;
            font-size: {$more_btn_size}px !important;
            font-family: {$more_btn_font_stack} !important;
            border-radius: {$more_btn_radius}px !important;
            flex: 0 0 auto !important;
        }
        {$sel_more}:hover {
            background: {$more_btn_bg} !important;
            color: {$more_btn_color} !important;
        }
        /* Add More Services - calendar bottom nav bar (next to Back)*/
        {$sel_more2} {
            background: {$more2_btn_bg} !important;
            color: {$more2_btn_color} !important;
            font-size: {$more2_btn_size}px !important;
            font-family: {$more2_btn_font_stack} !important;
            border-radius: {$more2_btn_radius}px !important;
            flex: 1 !important;
        }
        {$sel_more2}:hover {
            background: {$more2_btn_bg} !important;
            color: {$more2_btn_color} !important;
        }
        /* Add More Services - calendar top green banner right button */
        {$sel_more3} {
            background: {$more3_btn_bg} !important;
            color: {$more3_btn_color} !important;
            font-size: {$more3_btn_size}px !important;
            font-family: {$more3_btn_font_stack} !important;
            border-radius: {$more3_btn_radius}px !important;
            flex: 0 0 auto !important;
            padding: 6px 14px !important;
        }
        {$sel_more3}:hover {
            background: {$more3_btn_bg} !important;
            color: {$more3_btn_color} !important;
        }
        /* Add Service for Person buttons */
        {$sel_for_person} {
            background: {$add_for_person_btn_bg} !important;
            color: {$add_for_person_btn_color} !important;
            font-size: {$add_for_person_btn_size}px !important;
            border-radius: {$add_for_person_btn_radius}px !important;
            flex: 0 0 auto !important;
            padding: 6px 12px !important;
        }
        {$sel_for_person}:hover {
            background: {$add_for_person_btn_bg} !important;
            color: {$add_for_person_btn_color} !important;
        }
        /* Add Guest button -- outline style, border follows the text colour */
        {$sel_add_guest} {
            background: {$add_guest_btn_bg} !important;
            color: {$add_guest_btn_color} !important;
            font-size: {$add_guest_btn_size}px !important;
            border: 1.5px solid {$add_guest_btn_color} !important;
            border-radius: {$add_guest_btn_radius}px !important;
            flex: 0 0 auto !important;
            padding: 6px 12px !important;
        }
        {$sel_add_guest}:hover {
            background: {$add_guest_btn_bg} !important;
            color: {$add_guest_btn_color} !important;
        }
        /* Confirm / Submit button */
        {$sel_submit} {
            background: {$conf_btn_bg} !important;
            border-color: {$conf_btn_bg} !important;
            {$conf_btn_shadow}
            color: {$conf_btn_color} !important;
            font-size: {$conf_btn_size}px !important;
            font-family: {$conf_btn_font_stack} !important;
            border-radius: {$conf_btn_radius}px !important;
        }
        {$sel_submit}:hover {
            background: {$conf_btn_bg} !important;
            border-color: {$conf_btn_bg} !important;
            color: {$conf_btn_color} !important;
        }
        {$sel_submit_one} {
            background: {$conf_single_btn_bg} !important;
            border-color: {$conf_single_btn_bg} !important;
            {$conf_single_btn_shadow}
            color: {$conf_single_btn_color} !important;
            font-size: {$conf_single_btn_size}px !important;
            border-radius: {$conf_single_btn_radius}px !important;
        }
        {$sel_submit_one}:hover {
            background: {$conf_single_btn_bg} !important;
            border-color: {$conf_single_btn_bg} !important;
            color: {$conf_single_btn_color} !important;
        }
        /* Darkening on hover is done with a filter so it works for any colour
           the merchant picks, including ones we cannot compute a shade for. */
        {$sel_back}:hover, {$sel_next}:hover, {$sel_more}:hover,
        {$sel_more2}:hover, {$sel_more3}:hover, {$sel_for_person}:hover,
        {$sel_add_guest}:hover, {$sel_submit}:hover, {$sel_add}:hover { filter: brightness(0.92); }
        " : '';

        // The inline button block deliberately wins against host themes. Keep
        // that protection, but make its neutral defaults scheme-aware. A site
        // that has explicitly saved either colour in a pair keeps its exact
        // choices in Light, Dark and Follow System modes.
        if (!$back_btn_has_custom_color) {
            $sel_back_dark   = yatoon_btn_sel('.sbs-btn-back', '.sbs-booking-container[data-yatoon-color-scheme="dark"]');
            $sel_back_follow = yatoon_btn_sel('.sbs-btn-back', '.sbs-booking-container[data-yatoon-color-scheme="follow-system"]');
            $btn_overrides_css .= "
            {$sel_back_dark} {
                background: var(--yatoon-scheme-surface-raised) !important;
                border-color: var(--yatoon-scheme-border) !important;
                color: var(--yatoon-scheme-text) !important;
            }
            @media (prefers-color-scheme: dark) {
                {$sel_back_follow} {
                    background: var(--yatoon-scheme-surface-raised) !important;
                    border-color: var(--yatoon-scheme-border) !important;
                    color: var(--yatoon-scheme-text) !important;
                }
            }
            ";
        }
        if (!$add_guest_btn_has_custom_color) {
            $sel_add_guest_dark   = yatoon_btn_sel('#sbs-banner-add-guest', '.sbs-booking-container[data-yatoon-color-scheme="dark"]');
            $sel_add_guest_follow = yatoon_btn_sel('#sbs-banner-add-guest', '.sbs-booking-container[data-yatoon-color-scheme="follow-system"]');
            $btn_overrides_css .= "
            {$sel_add_guest_dark} {
                background: var(--yatoon-scheme-surface-raised) !important;
                border-color: var(--yatoon-scheme-border-strong) !important;
                color: var(--yatoon-scheme-text) !important;
            }
            @media (prefers-color-scheme: dark) {
                {$sel_add_guest_follow} {
                    background: var(--yatoon-scheme-surface-raised) !important;
                    border-color: var(--yatoon-scheme-border-strong) !important;
                    color: var(--yatoon-scheme-text) !important;
                }
            }
            ";
        }

        // Primary-action defaults follow the active theme in Dark mode, while
        // any explicitly saved text/background pair remains untouched. Keep
        // this in the existing specificity pipeline so host themes cannot
        // override it, and mirror the same declarations for Follow System.
        $dark_default_primary_buttons = array(
            array( $add_btn_has_custom_color, '.sbs-book-btn' ),
            array( $cont_btn_has_custom_color, '.sbs-btn-next' ),
            array( $more_btn_has_custom_color, '.sbs-btn-add-more' ),
            array( $more2_btn_has_custom_color, '.sbs-btn-add-more-calendar' ),
            array( $more3_btn_has_custom_color, '.sbs-btn-add-more-banner' ),
            array( $add_for_person_btn_has_custom_color, '.sbs-add-service-for-person' ),
            array( $conf_btn_has_custom_color, '.sbs-btn-submit:not(.sbs-btn-single)' ),
            array( $conf_single_btn_has_custom_color, '.sbs-btn-submit.sbs-btn-single' ),
        );
        foreach ($dark_default_primary_buttons as $dark_default_button) {
            if ($dark_default_button[0]) {
                continue;
            }
            $dark_target     = $dark_default_button[1];
            $dark_selector   = yatoon_btn_sel($dark_target, '.sbs-booking-container[data-yatoon-color-scheme="dark"]');
            $follow_selector = yatoon_btn_sel($dark_target, '.sbs-booking-container[data-yatoon-color-scheme="follow-system"]');
            if ( '.sbs-btn-next' === $dark_target ) {
                $dark_selector .= ', ' . yatoon_btn_sel( '#sbs-sidebar-next-btn', '.sbs-booking-container[data-yatoon-color-scheme="dark"]' );
                $dark_selector .= ', ' . yatoon_btn_sel( '#sbs-cart-next-btn', '#sbs-mobile-cart-bar[data-yatoon-color-scheme="dark"]' );
                $follow_selector .= ', ' . yatoon_btn_sel( '#sbs-sidebar-next-btn', '.sbs-booking-container[data-yatoon-color-scheme="follow-system"]' );
                $follow_selector .= ', ' . yatoon_btn_sel( '#sbs-cart-next-btn', '#sbs-mobile-cart-bar[data-yatoon-color-scheme="follow-system"]' );
            }
            $btn_overrides_css .= "
            {$dark_selector} {
                background: var(--primary-color) !important;
                border-color: var(--primary-color) !important;
                color: var(--yatoon-scheme-primary-text, #fff) !important;
            }
            @media (prefers-color-scheme: dark) {
                {$follow_selector} {
                    background: var(--primary-color) !important;
                    border-color: var(--primary-color) !important;
                    color: var(--yatoon-scheme-primary-text, #fff) !important;
                }
            }
            ";
        }

        wp_add_inline_style('sbs-frontend-css', $custom_css);
        wp_add_inline_style( $final_style_handle, $btn_overrides_css );

        // Button labels for JS rendering
        $btn_labels = array(
            'add'            => sanitize_text_field($add_btn_label)  ?: 'Add',
            'back'           => sanitize_text_field($back_btn_label) ?: 'Back',
            'cont'           => sanitize_text_field($cont_btn_label) ?: 'Continue',
            'more'           => sanitize_text_field($more_btn_label) ?: '+ Add More Services',
            'more2'          => sanitize_text_field($more2_btn_label) ?: '+ Add More Services',
            'more3'          => sanitize_text_field($more3_btn_label) ?: '+ Add More Services',
            'add_for_person' => sanitize_text_field($add_for_person_btn_label) ?: 'Add service for',
            'add_guest'      => sanitize_text_field($add_guest_btn_label) ?: 'Add guest together',
            'confirm'        => sanitize_text_field($conf_btn_label) ?: 'Confirm All Bookings',
            'confirm_single' => sanitize_text_field($conf_single_btn_label) ?: 'Confirm Booking',
        );
        foreach ( $btn_labels as $btn_key => $btn_label ) {
            if ( 'add_for_person' === $btn_key ) { continue; }
            $btn_labels[ $btn_key ] = YATOON_Customer_Language::customer_button_label( $btn_label );
        }

        // Get logged-in user's display name/initial for the guest review screen
        $current_user      = wp_get_current_user();
        $client_name       = $current_user && $current_user->ID ? $current_user->display_name : '';
        $client_initial    = $client_name ? strtoupper( substr( $client_name, 0, 1 ) ) : 'Y';

        $booking_timezone = yatoon_timezone();
        $payment_gateways = self::payment_gateways();
        $deposit_active   = $payment_gateways['stripe'];
        $paypal_active    = $payment_gateways['paypal'];
        $native_payment_active = $deposit_active || $paypal_active;

        // 4.6.2: Stripe's floor is 50 minor units, which is 0.50 in a decimal
        // currency but a whole 50 in a zero-decimal one (JPY, KRW, VND...).
        // Resolve it here, in major units, so the booking form can show the
        // real deposit without shipping its own currency table. Falls back to
        // the decimal case if the Pro Stripe class is not loaded.
        $yatoon_deposit_minimum = 0.5;
        if ( $native_payment_active && class_exists( 'Yatoon_Stripe' ) ) {
            $yatoon_deposit_currency = Yatoon_Stripe::currency();
            $yatoon_deposit_minimum = Yatoon_Stripe::from_stripe_amount( Yatoon_Stripe::minimum_amount(), $yatoon_deposit_currency );
        }
        $square_payments_active = $payment_gateways['square'];
        $paypal_sdk = $paypal_active ? add_query_arg(array(
            'client-id'  => get_option('yatoon_paypal_client_id', ''),
            'currency'   => strtoupper(sanitize_key(get_option('yatoon_currency', 'USD'))),
            'components' => 'buttons',
            'intent'     => 'capture',
        ), 'https://www.paypal.com/sdk/js') : '';
        $square_sdk = ( $square_payments_active && class_exists( 'Yatoon_Square_Payments' ) && method_exists( 'Yatoon_Square_Payments', 'sdk_url' ) )
            ? Yatoon_Square_Payments::sdk_url()
            : '';
        wp_localize_script('sbs-frontend-js', 'yatoonData', array(
            'ajax_url'          => admin_url('admin-ajax.php'),
            'nonce'             => wp_create_nonce('yatoon_frontend_nonce'),
            'turnstileEnabled'  => get_option('yatoon_turnstile_enabled', '0') === '1' && !empty(get_option('yatoon_turnstile_site_key')),
            'turnstileSiteKey'  => get_option('yatoon_turnstile_site_key', ''),
            'turnstileFailClosed' => get_option('yatoon_turnstile_fail_closed', '0') === '1',
            'siteTimezone'      => $booking_timezone->getName(),
            // 4.4.3: tax so the summary can show what the customer will
            // actually be charged. Without this the panel showed the net price
            // while the server stored the gross one -- on a tax-exclusive shop
            // the customer confirmed $25.00 and was billed $27.50, directly
            // under a "Review your total before confirming" promise.
            'tax'               => array(
                'enabled'   => class_exists( 'YATOON_Tax' ) && YATOON_Tax::is_enabled(),
                'rate'      => class_exists( 'YATOON_Tax' ) ? YATOON_Tax::default_rate() : 0,
                'inclusive' => class_exists( 'YATOON_Tax' ) && YATOON_Tax::prices_include_tax(),
                'label'     => class_exists( 'YATOON_Tax' ) ? YATOON_Tax::label() : __( 'Tax', 'yatoon-booking-system' ),
            ),
            // 4.4.3: minutes east of UTC for the SALON's timezone, right now.
            //
            // The date picker used to derive "today" from the visitor's own
            // clock, so a customer in a different timezone from the salon saw
            // the wrong day pre-selected -- and on a UTC+8 salon viewed from
            // the US, the landing state was an immediate "this date has
            // already passed". The calendar being sold belongs to the salon,
            // so the salon's clock decides what "today" is.
            //
            // Sent as an offset rather than relying on siteTimezone because a
            // site configured with a raw UTC offset has no Olson name for the
            // browser to resolve. Computed server-side so DST is already
            // applied for the current moment.
            'siteUtcOffsetMin'  => (int) round( $booking_timezone->getOffset( new DateTime( 'now', new DateTimeZone( 'UTC' ) ) ) / 60 ),
            'locationId'        => '',
            'clientName'        => sanitize_text_field( $client_name ),
            'clientInitial'     => sanitize_text_field( $client_initial ),
            'btnLabels'         => $btn_labels,
            'portalUrl'         => esc_url_raw(get_option('yatoon_portal_url', '')),
            'portalLabel'       => YATOON_Customer_Language::customer_button_label( sanitize_text_field(get_option('yatoon_portal_label', 'My Appointments')) ),
            'customerLocale' => str_replace( '_', '-', YATOON_Customer_Language::language() ),
            'bookNewUrl'        => esc_url_raw(get_option('yatoon_book_new_url', '')),
            'headerOffset'      => intval(get_option('yatoon_header_offset', 0)),
            'multiApptEnabled'  => get_option('yatoon_multi_appointment', '1') === '1',
            'maxGuestsTogether' => $max_guests_together,
            'maxAdvanceDays'     => max( 1, min( 730, (int) get_option( 'yatoon_max_advance_days', 90 ) ) ),
            'featureChunks'      => array(
                // 4.8.5: steps 2-5 methods (production only; SCRIPT_DEBUG loads them eagerly).
                'steps' => ( ! $is_debug && file_exists( SBS_PLUGIN_DIR . 'assets/js/frontend-steps.min.js' ) )
                    ? self::lazy_asset_url( 'assets/js/frontend-steps.min.js', $asset_build )
                    : '',
                'recovery' => self::lazy_asset_url( 'assets/js/frontend-recovery' . ( $is_debug ? '' : '.min' ) . '.js', $asset_build ),
                'checkout' => self::lazy_asset_url( 'assets/js/frontend-checkout' . ( $is_debug ? '' : '.min' ) . '.js', $asset_build ),
                'payments' => self::lazy_asset_url( 'assets/js/frontend-payments' . $payment_min_js . '.js', $payment_js_ver ),
                'availability' => ( ! $is_debug && file_exists( $availability_js_file ) )
                    ? self::lazy_asset_url( 'assets/js/frontend-availability.min.js', $availability_js_ver )
                    : '',
            ),
            'featureStyles'      => array(
                'bookingFlow' => ( ! $is_debug && file_exists( SBS_PLUGIN_DIR . 'assets/css/yatoon-booking-flow.min' . $core_css_suffix . '.css' ) )
                    ? self::lazy_asset_url( 'assets/css/yatoon-booking-flow.min' . $core_css_suffix . '.css', $asset_build )
                    : '',
            ),
            'virtualServiceIds'  => array_values( array_unique( array_merge(
                array_map( 'absint', (array) get_option( 'yatoon_zoom_service_ids', array() ) ),
                array_map( 'absint', (array) get_option( 'yatoon_google_meet_service_ids', array() ) )
            ) ) ),
            'immersiveMode'     => get_option('yatoon_booking_immersive_mode', '1') === '1',
            'serviceOptions'     => $this->get_preloaded_service_options(),
            'serviceStaff'       => $this->get_preloaded_service_staff(),
            'genderPreferenceEnabled' => YATOON_Gender_Preference::enabled(),
            'customerGenderPreference' => $this->signed_in_gender_preference(),
            'bookingLabels'       => array(
                'staffTitle'        => YATOON_Staff_Terminology::config(),
                'servicePopular'    => YATOON_Customer_Language::customer_default_label( sanitize_text_field(get_option('yatoon_service_popular_label', 'Popular')), 'Popular' ),
                'customizeKicker'   => sanitize_text_field(get_option('yatoon_option_customize_kicker', 'Customize your service')),
                'relatedEyebrow'    => sanitize_text_field(get_option('yatoon_option_related_eyebrow', 'Related choices')),
                'relatedTitle'      => sanitize_text_field(get_option('yatoon_option_related_title', 'Choose what fits your visit')),
                'relatedHint'       => sanitize_text_field(get_option('yatoon_option_related_hint', 'Tap to select')),
                'mainGroupLabel'    => YATOON_Customer_Language::customer_default_label( sanitize_text_field(get_option('yatoon_option_main_group_label', 'Choose one option')), 'Choose one option' ),
            'mainGroupHelp'     => sanitize_text_field(get_option('yatoon_option_main_group_help', __( 'Pick the main style or variation for this service.', 'yatoon-booking-system' ))),
                'addonGroupLabel'   => YATOON_Customer_Language::customer_default_label( sanitize_text_field(get_option('yatoon_option_addon_group_label', 'Recommended add-ons')), 'Recommended add-ons' ),
            'addonGroupHelp'    => sanitize_text_field(get_option('yatoon_option_addon_group_help', __( 'Optional extras you can add to this appointment.', 'yatoon-booking-system' ))),
                'recommendedBadge'  => YATOON_Customer_Language::customer_default_label( sanitize_text_field(get_option('yatoon_option_recommended_badge_label', 'Recommended')), 'Recommended' ),
                'popularBadge'      => YATOON_Customer_Language::customer_default_label( sanitize_text_field(get_option('yatoon_option_popular_badge_label', 'Popular')), 'Popular' ),
                'addonBadge'        => YATOON_Customer_Language::customer_default_label( sanitize_text_field(get_option('yatoon_option_addon_badge_label', 'Add-on')), 'Add-on' ),
                'anyStaffNote'      => sanitize_text_field(YATOON_Gender_Preference::note()),
            ),
            'policyEnabled'     => get_option('yatoon_policy_enabled', '0') === '1',
            'policyRequireAck'  => get_option('yatoon_policy_require_ack', '1') === '1',
            'consentEnabled'    => get_option('yatoon_consent_enabled', '0') === '1',
            'dynamicPricingEnabled' => yatoon_is_pro() && class_exists( 'YATOON_Dynamic_Pricing' ) && get_option( 'yatoon_dynamic_pricing_enabled', '0' ) === '1',
            'depositEnabled'    => $deposit_active,
            'nativePaymentMode' => $native_payment_active && class_exists( 'Yatoon_Stripe' ) ? Yatoon_Stripe::booking_payment_mode() : 'deposit',
            // 4.6.2: the service cards could only say "Secure deposit available"
            // -- the actual figure did not appear until checkout, and burying a
            // cost until the last step is a classic reason people abandon a
            // booking. These three values are everything the client needs to
            // show the same number the server will charge:
            //     deposit = min( total, max( fixed-or-percent deposit, gateway minimum ) )
            // which mirrors Yatoon_Stripe::calculate_deposit_cents(). The
            // minimum is handed over in MAJOR units so the client never has to
            // carry its own list of zero-decimal currencies (50 JPY, but 0.50 USD).
            'depositType'       => $native_payment_active ? sanitize_key( (string) get_option( 'yatoon_deposit_type', 'fixed' ) ) : '',
            'depositAmount'     => $native_payment_active ? (float) get_option( 'yatoon_deposit_amount', 20 ) : 0,
            'depositMinimum'    => $native_payment_active ? $yatoon_deposit_minimum : 0,
            // Added to the amount due now for each "price varies" service (see YATOON_Service_Pricing::request_varies_deposit()).
            'variesDeposit'     => $native_payment_active ? YATOON_Service_Pricing::varies_deposit_amount() : 0,
            'stripePublishableKey' => sanitize_text_field(get_option('yatoon_deposit_stripe_key', '')),
            'paymentStylesUrl'  => ( $deposit_active || $paypal_active || $square_payments_active ) ? self::lazy_asset_url( 'assets/css/yatoon-payments' . ( $is_debug ? '' : '.min' ) . '.css', $asset_build ) : '',
            'stripeTestMode'    => ( $deposit_active && class_exists( 'Yatoon_Stripe' ) && Yatoon_Stripe::is_test_mode() ) ? '1' : '',
            'stripeSdkUrl'      => $deposit_active ? 'https://js.stripe.com/v3/' : '',
            'paypalPaymentsEnabled' => $paypal_active,
            'paypalSdkUrl'      => esc_url_raw( $paypal_sdk ),
            'squarePaymentsEnabled' => $square_payments_active,
            'squareSdkUrl'      => esc_url_raw( $square_sdk ),
            'squarePaymentMode'  => class_exists('Yatoon_Square_Payments') ? Yatoon_Square_Payments::payment_mode() : 'deposit',
            'squarePaymentMethods' => class_exists('Yatoon_Square_Payments') ? Yatoon_Square_Payments::enabled_methods() : array('card'),
            'squareApplicationId'=> sanitize_text_field(get_option('yatoon_square_application_id', '')),
            // Payment location follows the Square payment API, independently of the scheduling platform.
            'squareLocationId'   => sanitize_text_field( get_option( 'yatoon_square_location_id', '' ) ),
            'squareEnvironment'  => sanitize_key(get_option('yatoon_square_environment', 'production')),
            'squareCountryCode'  => strtoupper(sanitize_text_field(get_option('yatoon_square_country_code', 'US'))),
            'currency'           => strtoupper(sanitize_text_field(get_option('yatoon_currency', 'USD'))),
            'waitlistEnabled'   => get_option('yatoon_waitlist_enabled', '1') === '1',
            'ajaxUrl'           => admin_url('admin-ajax.php'),
            'verifyEmailOtp'    => get_option('yatoon_verify_email_otp', '0'),
            'verifySmsOtp'      => YATOON_Phone::sms_otp_required() ? '1' : '0',
            'phoneMode'         => get_option('yatoon_phone_mode', 'us_only'),
            'phoneProfile'      => YATOON_Phone::phone_profile(),
            'useIpGeo'          => get_option('yatoon_use_ip_geo_phone_detect', '0') === '1',
            'textUsEnabled'     => get_option('yatoon_text_us_enabled', '1') === '1',
            'whatsappEnabled'   => get_option('yatoon_whatsapp_enabled', '0') === '1',
            'whatsappNumber'    => preg_replace('/[^0-9]/', '', get_option('yatoon_whatsapp_number', get_option('yatoon_business_phone', ''))),
            'whatsappLabel'     => sanitize_text_field(get_option('yatoon_whatsapp_label', 'Message us on WhatsApp')),
            'successNote'       => YATOON_Customer_Language::customer_default_label( sanitize_text_field(get_option('yatoon_success_action_note', 'Your booking is confirmed. You can add it to your calendar, manage changes, or book another visit.')), 'Your booking is confirmed. You can add it to your calendar, manage changes, or book another visit.' ),
            'isPro'             => yatoon_is_pro(),
            'rebookingNudgeText'=> sanitize_text_field(get_option('yatoon_rebooking_nudge_text', __( 'Most clients rebook every 2-3 weeks. Want us to remind you?', 'yatoon-booking-system' ))),
            'rebookingNudgeBtn' => sanitize_text_field(get_option('yatoon_rebooking_nudge_btn', 'Book next visit')),
            'availabilityHelp'  => sanitize_text_field(get_option('yatoon_availability_help_text', sprintf( /* translators: %s: singular staff title. */ __( 'Try another date or choose a different %s.', 'yatoon-booking-system' ), YATOON_Staff_Terminology::config()['singular'] ))),
            'ai'                => array(
                'serviceHelperEnabled' => ( ! class_exists( 'YATOON_Feature_Modules' ) || YATOON_Feature_Modules::enabled( 'ai' ) ) && get_option('yatoon_ai_service_helper_enabled', '0') === '1',
                'available'             => class_exists('YATOON_AI') && YATOON_AI::is_text_available(),
                'status'                => class_exists('YATOON_AI') ? YATOON_AI::status_message() : __('AI requires WordPress 7.0 or newer.', 'yatoon-booking-system'),
                'isPro'                 => yatoon_is_pro(),
            ),
            'strings'    => array(
                'select_service'   => __('Select a service', 'yatoon-booking-system'),
                'select_options'   => __('Select options', 'yatoon-booking-system'),
                'select_staff'     => __('Select staff member', 'yatoon-booking-system'),
                'select_date_time' => __('Select date & time', 'yatoon-booking-system'),
                'your_information' => __('Your information', 'yatoon-booking-system'),
                'confirm_booking'  => __('Confirm booking', 'yatoon-booking-system'),
                'booking_success'  => __('Booking confirmed!', 'yatoon-booking-system'),
                'booking_error'    => __('Booking failed. Please try again.', 'yatoon-booking-system'),
                'read_more'        => __('Read more', 'yatoon-booking-system'),
                'show_less'        => __('Show less', 'yatoon-booking-system'),
                'rating'           => __('Rating', 'yatoon-booking-system'),
                'checking_availability' => __('Checking availability...', 'yatoon-booking-system'),
            ),
        ));

        // Privacy-safe funnel telemetry. A random per-tab identifier measures
        // where the journey loses customers without storing names, email,
        // phone, IP-derived identifiers, or free-form field values.
        wp_add_inline_script( 'sbs-frontend-js', <<<'YATOON_FUNNEL_JS'
(function(){
    if(window._yatoonFunnelActive)return;
    function read(key){try{return sessionStorage.getItem(key);}catch(e){return null;}}
    function save(key,value){try{sessionStorage.setItem(key,value);}catch(e){}}
    function randomHex(){var bytes=new Uint8Array(24);if(window.crypto&&crypto.getRandomValues){crypto.getRandomValues(bytes);return Array.from(bytes,function(v){return v.toString(16).padStart(2,'0');}).join('');}return(String(Date.now())+Math.random().toString(16).slice(2)).replace(/[^a-f0-9]/g,'').padEnd(32,'0');}
    var sessionKey='yatoon_funnel_session_v1',sentKey='yatoon_funnel_sent_v1';
    var session=read(sessionKey)||randomHex(),sent={},pending={},tries={},completed=false;
    save(sessionKey,session);
    try{var stored=JSON.parse(read(sentKey)||'{}');if(stored&&typeof stored==='object'&&!Array.isArray(stored))sent=stored;}catch(e){}
    function track(event,extra){
        if(!window.yatoonData||!(yatoonData.ajaxUrl||yatoonData.ajax_url)||!yatoonData.nonce)return;
        var marker=event+(extra&&extra.error_code?':'+extra.error_code:'');
        if(sent[marker]||pending[marker]||(tries[marker]||0)>=3)return;
        pending[marker]=true;tries[marker]=(tries[marker]||0)+1;
        var currentSession=session,body=new URLSearchParams({action:'yatoon_track_funnel',nonce:yatoonData.nonce,event:event,session_hash:session});
        try{body.set('client_timezone',Intl.DateTimeFormat().resolvedOptions().timeZone||'');}catch(e){}
        Object.keys(extra||{}).forEach(function(key){if(extra[key])body.set(key,String(extra[key]));});
        fetch(yatoonData.ajaxUrl||yatoonData.ajax_url,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body:body.toString(),keepalive:true})
        .then(function(response){if(!response.ok)throw new Error('event_request_failed');return response.json();})
        .then(function(result){if(!result||!result.success)throw new Error('event_not_saved');if(currentSession!==session)return;sent[marker]=true;save(sentKey,JSON.stringify(sent));})
        .catch(function(){if(currentSession===session&&tries[marker]<3)setTimeout(function(){track(event,extra);},1000*tries[marker]);})
        .finally(function(){if(currentSession===session)delete pending[marker];});
    }
    function visible(selector){return Array.from(document.querySelectorAll(selector)).some(function(el){return !el.hidden&&getComputedStyle(el).visibility!=='hidden'&&getComputedStyle(el).display!=='none'&&el.getClientRects().length;});}
    function scan(){
        var f=window._sbsFormInstance,success=visible('.sbs-step-success');
        if(completed&&!success&&f&&f.currentStep<=2){session=randomHex();sent={};pending={};tries={};completed=false;save(sessionKey,session);save(sentKey,'{}');track('view_services',{});}
        var cart=f&&Array.isArray(f.bookingCart)?f.bookingCart:[],services=f&&Array.isArray(f.pendingServices)?f.pendingServices:[];
        var selected=f&&(f.selectedService||(services[0]&&services[0].service)||(cart[0]&&cart[0].service));
        if(selected)track('select_service',{service_id:selected.id});
        if(f&&(f.selectedDateTime||cart.some(function(item){return !!item.dateTime;})))track('select_time',{});
        if(visible('.sbs-step-5,.sbs-customer-form'))track('enter_details',{});
        if(success){track('booking_success',{});completed=true;}
        var error=Array.from(document.querySelectorAll('.sbs-error:not([hidden]),.sbs-booking-error:not([hidden])')).find(function(el){return el.getClientRects().length&&getComputedStyle(el).visibility!=='hidden'&&el.textContent.trim();});
        if(error)track('booking_error',{error_code:error.getAttribute('data-error-code')||'booking_error'});
    }
    function init(){
        if(!window.yatoonData||!document.querySelector('.sbs-booking-container'))return;
        window._yatoonFunnelActive=true;track('view_services',{});scan();
        document.addEventListener('click',function(e){if(!e.target.closest)return;
            if(e.target.closest('#sbs-square-pay-button,[data-payment-provider]'))track('payment_started',{});
            setTimeout(scan,0);
        },true);
        var scheduled=false;new MutationObserver(function(){if(scheduled)return;scheduled=true;requestAnimationFrame(function(){scheduled=false;scan();});}).observe(document.querySelector('.sbs-booking-container'),{subtree:true,childList:true,attributes:true,attributeFilter:['style','class','hidden']});
        var preset=document.querySelector('.sbs-booking-container[data-preselect-service]');var id=preset&&preset.getAttribute('data-preselect-service');if(id&&/^\d+$/.test(id)){var card=document.querySelector('.sbs-service-item[data-service-id="'+id+'"]');if(card)setTimeout(function(){card.click();},80);}
    }
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init,{once:true});else init();
})();
YATOON_FUNNEL_JS
        );

        // Payment SDKs are deliberately not enqueued on page load. The booking
        // client loads only the configured provider when checkout actually needs it.
    }

    /**
     * Booking shortcode
     */
    public function booking_shortcode( $atts ) {
        $this->mark_customer_page_dynamic();
        if ( class_exists( 'YATOON_Customer_Portal' ) && YATOON_Customer_Portal::get_instance() ) {
            YATOON_Customer_Portal::get_instance()->bootstrap_session();
        }
        yatoon_record_onboarding_milestone( 'booking_page_opened' );
        $atts = shortcode_atts(array(
            'location'    => '', // Documented public attribute; kept alongside legacy location_id.
            'location_id' => '',
            'service_id'  => '',
            'staff_id'    => '',
            'category'    => '',
            'mode'        => 'standard',
        ), $atts);
        // Service-menu, discovery, rebook, and waitlist links all converge on
        // this one safe public parameter. Shortcode attributes still win.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only value (pagination/sort/display preselection) or an externally-authenticated webhook/token endpoint where WP nonces do not apply; the corresponding state-changing action is separately gated by check_admin_referer()/capability checks. Verified in the 2026-09 security audit.
        if ( empty( $atts['service_id'] ) && isset( $_GET['yatoon_service'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preselection.
            $atts['service_id'] = absint( wp_unslash( $_GET['yatoon_service'] ) );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only value (pagination/sort/display preselection) or an externally-authenticated webhook/token endpoint where WP nonces do not apply; the corresponding state-changing action is separately gated by check_admin_referer()/capability checks. Verified in the 2026-09 security audit.
        }
        if ( empty( $atts['location'] ) && empty( $atts['location_id'] ) && isset( $_GET['yatoon_location'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preselection.
            $atts['location'] = sanitize_title( wp_unslash( $_GET['yatoon_location'] ) );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        }
        $atts['service_id'] = absint( $atts['service_id'] );
        $atts['staff_id']   = absint( $atts['staff_id'] );
        $atts['category']   = sanitize_text_field( $atts['category'] );
        $atts['mode']       = in_array( $atts['mode'], array( 'standard', 'landing' ), true ) ? $atts['mode'] : 'standard';

        $location_key = '' !== (string) $atts['location_id'] ? $atts['location_id'] : $atts['location'];
        $yatoon_location = null;
        if ( get_option( 'yatoon_multi_location_enabled', '0' ) === '1' && class_exists( 'YATOON_Locations' ) ) {
            $yatoon_location = YATOON_Locations::resolve( $location_key );
        }
        $this->render_frontend_assets();
        $this->localize_booking_context( $yatoon_location );

        ob_start();
        $this->render_booking_form($atts, $yatoon_location);
        $html = ob_get_clean();
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only value (pagination/sort/display preselection) or an externally-authenticated webhook/token endpoint where WP nonces do not apply; the corresponding state-changing action is separately gated by check_admin_referer()/capability checks. Verified in the 2026-09 security audit.
        if ( ! empty( $_GET['yatoon_waitlist_offer'] ) ) {
            global $wpdb;
            $offer_token = is_scalar( $_GET['yatoon_waitlist_offer'] ) ? sanitize_text_field( wp_unslash( $_GET['yatoon_waitlist_offer'] ) ) : '';
            $offer_row = strlen( $offer_token ) >= 32 ? yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_waitlist WHERE claim_token=%s AND status='active' AND claim_status IN ('offered','clicked') AND claim_expires_at>UTC_TIMESTAMP() LIMIT 1", $offer_token ) ) : null;
            if ( $offer_row ) {
                nocache_headers();
                $label = sprintf( /* translators: 1: matched date, 2: matched time */ __( '%1$s at %2$s. This time is confirmed only when you finish booking.', 'yatoon-booking-system' ), sanitize_text_field( $offer_row->matched_date ), sanitize_text_field( $offer_row->matched_time ) );
                $html = '<div class="sbs-waitlist-offer-context" role="status"><strong>' . esc_html__( 'An opening was found for your request', 'yatoon-booking-system' ) . '</strong><p>' . esc_html( $label ) . '</p></div>' . $html;
                $visit = get_option( 'yatoon_waitlist_visit_' . absint( $offer_row->id ), array() );
                $service_ids = is_array( $visit ) && ! empty( $visit['service_ids'] ) ? $visit['service_ids'] : array( absint( $offer_row->service_id ) );
                $portal = class_exists( 'YATOON_Customer_Portal' ) ? YATOON_Customer_Portal::get_instance() : null;
                if ( $portal ) {
                    wp_add_inline_script( 'sbs-frontend-js', 'window.yatoonWaitlistSelection=' . wp_json_encode( $portal->build_waitlist_selection( $service_ids, (array) ( $visit['matched_services'] ?? array() ) ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
                }
            }
        }
        if ( ! empty( $_GET['yatoon_offer_state'] ) || ( ! empty( $_GET['yatoon_waitlist_offer'] ) && empty( $offer_row ) ) ) {
            $html = '<div class="sbs-waitlist-offer-context" role="status"><p>' . esc_html__( 'The previous opening is no longer available. Choose another time below, or join the waitlist again.', 'yatoon-booking-system' ) . '</p></div>' . $html;
        }
        return $html;
    }

    public function catalog_shortcode( $atts ) {
        $atts = shortcode_atts(array(
            'category' => '',
            'limit'    => 50,
            'cols'     => get_option('yatoon_catalog_cols', 3),
        ), $atts);
        ob_start();
        include SBS_PLUGIN_DIR . 'public/views/catalog.php';
        return ob_get_clean();
    }

    public function gallery_shortcode( $atts ) {
        $atts = shortcode_atts(array(
            'service_id' => 0,
            'category'   => '',
            'limit'      => max( 1, min( 200, (int) get_option( 'yatoon_gallery_limit', 50 ) ) ),
            'mode'       => get_option('yatoon_gallery_mode', 'grid'),
            'cols'       => get_option('yatoon_gallery_cols', 5),
            'gap'        => get_option('yatoon_gallery_gap', 6),
            'ratio'      => get_option('yatoon_gallery_ratio', '1/1'),
            'lightbox'   => get_option('yatoon_gallery_lightbox', '1'),
            'autoplay'   => get_option('yatoon_gallery_autoplay', '1'),
            'interval'   => get_option('yatoon_gallery_interval', 3500),
            'captions'   => get_option('yatoon_gallery_captions', '0'),
            'dots'       => '1',
            'arrows'     => '1',
            'height'     => get_option('yatoon_gallery_height', '460px'),
            'mobile_height' => '',
            'book_label' => get_option('yatoon_gallery_book_label', get_option('yatoon_catalog_book_label', 'Book Now')),
        ), $atts);
        ob_start();
        include SBS_PLUGIN_DIR . 'public/views/gallery.php';
        return ob_get_clean();
    }

    /**
     * Render booking form
     */
    private function localize_booking_context( $location ) {
        $location_id = $location ? (string) $location->id : '';
        $timezone    = yatoon_timezone( $location_id ?: null );
        $payload     = array(
            'locationId'       => $location_id,
            'siteTimezone'     => $timezone->getName(),
            'siteUtcOffsetMin' => (int) round( $timezone->getOffset( new DateTime( 'now', new DateTimeZone( 'UTC' ) ) ) / 60 ),
            'squareLocationId' => sanitize_text_field( get_option( 'yatoon_square_location_id', '' ) ),
        );
        wp_add_inline_script(
            'sbs-frontend-js',
            'window.yatoonData=Object.assign(window.yatoonData||{},' . wp_json_encode( $payload ) . ');',
            'before'
        );
    }

    private function render_booking_form( $atts, $resolved_location = null ) {
        global $wpdb;

        // -- Resolve location --------------------------------------------------
        $yatoon_location = $resolved_location;

        // Get service list
        $table_services = $wpdb->prefix . 'yatoon_services';
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $services = yatoon_db_get_results("
            SELECT * FROM $table_services
            WHERE is_active = 1 AND is_addon_only = 0
            ORDER BY sort_order ASC, name ASC
        ");

        // Use Square-style form
        include SBS_PLUGIN_DIR . 'public/views/booking-form-square.php';
    }
}


// 4.6.2: Specificity escalation for the "Button Labels, Fonts & Colours"
// settings. The skin/template stylesheets style the same buttons with
// !important at (0,2,0) and up; a bare class override at (0,1,0) loses every
// time no matter which stylesheet is enqueued last. Repeating the class raises
// the merchant's explicit choice above them without depending on the page
// markup. The "html body" prefix adds two element steps so we also outrank
// same-specificity rules that a theme prints later in the document.
if ( ! function_exists( 'yatoon_btn_sel' ) ) {
    function yatoon_btn_sel( $target, $ancestor = '' ) {
        $target   = (string) $target;
        $ancestor = (string) $ancestor;
        // Five repeats clears the worst competitor in the bundle today
        // (.sbs-btn-submit:not(:disabled):not(.is-disabled):hover at (0,4,0))
        // with room to spare for future skins.
        $repeated = str_repeat( $target, 5 );
        $prefix   = 'html body';
        if ( '' !== $ancestor ) {
            $prefix .= ' ' . $ancestor;
        }
        return $prefix . ' ' . $repeated;
    }
}

// 4.6.2: Template skins ship a coloured glow (box-shadow) alongside their
// button background. Once a merchant picks their own colour that glow is left
// behind and reads as a mismatched halo, so recolour it from their choice.
// Returns a ready-to-inline declaration, or an empty string when the value is
// not a plain hex colour we can convert - in that case the existing shadow is
// left untouched rather than guessed at.
if ( ! function_exists( 'yatoon_btn_glow' ) ) {
    function yatoon_btn_glow( $hex ) {
        $hex = trim( (string) $hex );
        if ( ! preg_match( '/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $hex ) ) {
            return '';
        }
        $hex = ltrim( $hex, '#' );
        if ( 3 === strlen( $hex ) ) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $r = hexdec( substr( $hex, 0, 2 ) );
        $g = hexdec( substr( $hex, 2, 2 ) );
        $b = hexdec( substr( $hex, 4, 2 ) );
        return "box-shadow: 0 4px 14px rgba({$r},{$g},{$b},.25) !important;";
    }
}

// 4.13.2: white or near-black text, whichever reads better on a hex background.
if ( ! function_exists( 'yatoon_readable_text_color' ) ) {
    /**
     * White or near-black text, whichever is easier to read on the given hex background.
     *
     * @param string $bg Background colour.
     * @return string Hex colour.
     */
    function yatoon_readable_text_color( $bg ) {
        $hex = sanitize_hex_color( $bg );
        if ( ! $hex ) {
            return '#ffffff';
        }
        $hex = ltrim( $hex, '#' );
        if ( 3 === strlen( $hex ) ) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        $lin = static function ( $v ) {
            $v = $v / 255;
            return $v <= 0.03928 ? $v / 12.92 : pow( ( $v + 0.055 ) / 1.055, 2.4 );
        };
        $lum = 0.2126 * $lin( hexdec( substr( $hex, 0, 2 ) ) ) + 0.7152 * $lin( hexdec( substr( $hex, 2, 2 ) ) ) + 0.0722 * $lin( hexdec( substr( $hex, 4, 2 ) ) );
        return $lum > 0.4 ? '#111827' : '#ffffff';
    }
}
