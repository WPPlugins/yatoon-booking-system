<?php
/**
 * Let a site prove its own database is correct.
 *
 * The 4.7.1 schema investigation cost more time than the fix did, for one
 * reason: when the migration failed, nothing on the site could say what was
 * missing. The notice asserted a cause ("CREATE or ALTER privileges") that the
 * code had never checked, the completion loop stopped at the first missing
 * object without recording it, and the only other signal was a debug-log line
 * most hosts do not keep.
 *
 * This screen answers three questions directly: what does Yatoon expect, what
 * does this database actually have, and what can be fixed from here.
 *
 * @since 4.7.1
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Schema_Doctor {

    const PAGE = 'yatoon-schema-doctor';

    public static function init() {
        add_action( 'admin_menu', array( __CLASS__, 'add_menu' ), 90 );
        add_action( 'admin_post_yatoon_schema_repair', array( __CLASS__, 'handle_repair' ) );
        add_filter( 'site_status_tests', array( __CLASS__, 'register_site_health_test' ) );
        add_filter( 'debug_information', array( __CLASS__, 'debug_information' ) );
    }

    public static function add_menu() {
        add_submenu_page(
            'yatoon-booking-system',
            __( 'System Diagnostics', 'yatoon-booking-system' ),
            __( 'System Diagnostics', 'yatoon-booking-system' ),
            'manage_options',
            self::PAGE,
            array( __CLASS__, 'render' )
        );
    }

    // -- data ---------------------------------------------------------------

    /**
     * Everything the screen, the Site Health test and the copyable report read.
     *
     * @return array
     */
    public static function report() {
        global $wpdb;

        $audit   = YATOON_Schema_Manifest::audit();
        $missing = YATOON_Schema_Manifest::flatten( $audit );

        $engines = array();
        $rows    = yatoon_db_get_results( $wpdb->prepare(
            'SELECT TABLE_NAME, ENGINE, TABLE_ROWS FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s',
            $wpdb->esc_like( $wpdb->prefix . 'yatoon_' ) . '%'
        ) );
        foreach ( (array) $rows as $row ) {
            $engines[ $row->TABLE_NAME ] = array(
                'engine' => (string) $row->ENGINE,
                'rows'   => (int) $row->TABLE_ROWS,
            );
        }

        $non_innodb = array();
        foreach ( $engines as $name => $info ) {
            if ( 'INNODB' !== strtoupper( $info['engine'] ) ) {
                $non_innodb[] = $name . ' (' . $info['engine'] . ')';
            }
        }

        return array(
            'missing'        => $missing,
            'audit'          => $audit,
            'engines'        => $engines,
            'non_innodb'     => $non_innodb,
            'manifest'       => YATOON_Schema_Manifest::REVISION,
            'stored_rev'     => (string) get_option( 'yatoon_schema_manifest_revision', '' ),
            'stored_version' => (string) get_option( 'yatoon_versioned_schema_manifest', '' ),
            'failures'       => (int) get_option( 'yatoon_schema_migration_failures', 0 ),
            'blocked'        => (string) get_option( 'yatoon_schema_migration_blocked', '' ),
            'plugin_version' => defined( 'YATOON_VERSION' ) ? YATOON_VERSION : '',
            'db_version'     => defined( 'YATOON_DB_VERSION' ) ? YATOON_DB_VERSION : '',
            'tier'           => defined( 'YATOON_PACKAGE_TIER' ) ? YATOON_PACKAGE_TIER : '',
            'db_server'      => $wpdb->db_version(),
            'prefix'         => $wpdb->prefix,
            'wp'             => get_bloginfo( 'version' ),
            'php'            => PHP_VERSION,
        );
    }

    /**
     * The text a site owner can paste into a support request. Deliberately
     * carries no customer data, no credentials and no site URL.
     *
     * @return string
     */
    public static function support_text( $report = null ) {
        $r     = is_array( $report ) ? $report : self::report();
        $lines = array(
            'Yatoon schema report',
            'plugin      : ' . $r['plugin_version'] . ' (' . $r['tier'] . ')',
            'db target   : ' . $r['db_version'] . '  manifest ' . $r['manifest'] . ' (stored: ' . ( $r['stored_rev'] ?: 'none' ) . ')',
            'wordpress   : ' . $r['wp'] . '   php ' . $r['php'] . '   mysql ' . $r['db_server'],
            'prefix      : ' . $r['prefix'],
            'retry count : ' . $r['failures'] . ( $r['blocked'] ? '  (retries stopped)' : '' ),
            'non-innodb  : ' . ( $r['non_innodb'] ? implode( ', ', $r['non_innodb'] ) : 'none' ),
            'missing     : ' . ( $r['missing'] ? count( $r['missing'] ) . ' object(s)' : 'none' ),
        );
        foreach ( $r['missing'] as $item ) {
            $lines[] = '  - ' . $item;
        }
        return implode( "\n", $lines );
    }

    // -- repair -------------------------------------------------------------

    public static function handle_repair() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to repair the database.', 'yatoon-booking-system' ) );
        }
        check_admin_referer( 'yatoon_schema_repair' );

        delete_option( 'yatoon_schema_migration_failures' );
        delete_option( 'yatoon_schema_migration_failed_version' );
        delete_option( 'yatoon_schema_migration_blocked' );
        delete_option( 'yatoon_schema_migration_lock' );

        $ok = function_exists( 'yatoon_run_versioned_schema_migrations' )
            ? yatoon_run_versioned_schema_migrations( true )
            : false;

        wp_safe_redirect( add_query_arg(
            array( 'page' => self::PAGE, 'yatoon_repair' => $ok ? 'ok' : 'incomplete' ),
            admin_url( 'admin.php' )
        ) );
        exit;
    }

    // -- screen -------------------------------------------------------------

    public static function render() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $report  = self::report();
        $healthy = empty( $report['missing'] );
        $result  = isset( $_GET['yatoon_repair'] ) ? sanitize_key( wp_unslash( $_GET['yatoon_repair'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        echo '<div class="wrap"><h1>' . esc_html__( 'Yatoon System Diagnostics', 'yatoon-booking-system' ) . '</h1>';

        if ( 'ok' === $result ) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Repair finished. Every table, column and index Yatoon requires is present.', 'yatoon-booking-system' ) . '</p></div>';
        } elseif ( 'incomplete' === $result ) {
            echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'Repair ran but some objects are still missing. The list below shows what the database refused to create.', 'yatoon-booking-system' ) . '</p></div>';
        }

        echo $healthy
            ? '<div class="notice notice-success inline"><p><strong>' . esc_html__( 'Database schema is complete.', 'yatoon-booking-system' ) . '</strong></p></div>'
            : '<div class="notice notice-error inline"><p><strong>' . esc_html( sprintf(
                /* translators: %d: number of missing database objects. */
                _n( '%d required database object is missing.', '%d required database objects are missing.', count( $report['missing'] ), 'yatoon-booking-system' ),
                count( $report['missing'] )
            ) ) . '</strong></p></div>';

        // -- environment ---------------------------------------------------
        echo '<h2>' . esc_html__( 'Environment', 'yatoon-booking-system' ) . '</h2><table class="widefat striped" style="max-width:820px"><tbody>';
        foreach ( array(
            __( 'Plugin version', 'yatoon-booking-system' )   => $report['plugin_version'] . ' (' . $report['tier'] . ')',
            __( 'Schema target', 'yatoon-booking-system' )    => $report['db_version'] . ' / manifest ' . $report['manifest'] . ' (' . esc_html( $report['stored_rev'] ?: '—' ) . ' stored)',
            __( 'WordPress / PHP', 'yatoon-booking-system' )  => $report['wp'] . ' / ' . $report['php'],
            __( 'Database server', 'yatoon-booking-system' )  => $report['db_server'],
            __( 'Table prefix', 'yatoon-booking-system' )     => $report['prefix'],
            __( 'Failed attempts', 'yatoon-booking-system' )  => $report['failures'] . ( $report['blocked'] ? ' — ' . __( 'automatic retries stopped', 'yatoon-booking-system' ) : '' ),
        ) as $label => $value ) {
            echo '<tr><td style="width:220px"><strong>' . esc_html( $label ) . '</strong></td><td>' . esc_html( $value ) . '</td></tr>';
        }
        echo '</tbody></table>';

        // -- missing --------------------------------------------------------
        if ( ! $healthy ) {
            echo '<h2>' . esc_html__( 'Missing objects', 'yatoon-booking-system' ) . '</h2><table class="widefat striped" style="max-width:820px"><thead><tr><th>' . esc_html__( 'Kind', 'yatoon-booking-system' ) . '</th><th>' . esc_html__( 'Object', 'yatoon-booking-system' ) . '</th></tr></thead><tbody>';
            foreach ( $report['missing'] as $item ) {
                $parts = explode( ': ', $item, 2 );
                echo '<tr><td>' . esc_html( $parts[0] ) . '</td><td><code>' . esc_html( isset( $parts[1] ) ? $parts[1] : $item ) . '</code></td></tr>';
            }
            echo '</tbody></table>';
        }

        // -- engines --------------------------------------------------------
        if ( ! empty( $report['non_innodb'] ) ) {
            echo '<h2>' . esc_html__( 'Storage engine', 'yatoon-booking-system' ) . '</h2><p>' .
                esc_html__( 'These tables are not using InnoDB. Yatoon still works, but writes to them cannot be rolled back and booking conflict protection is weaker. Ask your host to convert them.', 'yatoon-booking-system' ) .
                '</p><p><code>' . esc_html( implode( ', ', $report['non_innodb'] ) ) . '</code></p>';
        }

        // -- actions --------------------------------------------------------
        echo '<h2>' . esc_html__( 'Actions', 'yatoon-booking-system' ) . '</h2><p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        wp_nonce_field( 'yatoon_schema_repair' );
        echo '<input type="hidden" name="action" value="yatoon_schema_repair" />';
        echo '<button type="submit" class="button button-primary">' . esc_html__( 'Run repair now', 'yatoon-booking-system' ) . '</button> ';
        echo '<span class="description">' . esc_html__( 'Re-runs every schema step and adds anything missing. Safe to run at any time; it never drops or changes existing data.', 'yatoon-booking-system' ) . '</span>';
        echo '</form></p>';

        // -- support text ---------------------------------------------------
        echo '<h2>' . esc_html__( 'Report for support', 'yatoon-booking-system' ) . '</h2><p>' .
            esc_html__( 'Copy this into a support request. It contains no customer data, no credentials and no site address.', 'yatoon-booking-system' ) . '</p>';
        echo '<textarea readonly rows="14" style="width:100%;max-width:820px;font-family:monospace" onclick="this.select()">' . esc_textarea( self::support_text( $report ) ) . '</textarea>';

        echo '</div>';
    }

    // -- Site Health --------------------------------------------------------

    public static function register_site_health_test( $tests ) {
        $tests['direct']['yatoon_schema'] = array(
            'label' => __( 'Yatoon database schema', 'yatoon-booking-system' ),
            'test'  => array( __CLASS__, 'site_health_test' ),
        );
        return $tests;
    }

    public static function site_health_test() {
        $missing = YATOON_Schema_Manifest::flatten();
        $ok      = empty( $missing );

        $description = $ok
            ? '<p>' . esc_html__( 'Every table, column and index Yatoon requires is present.', 'yatoon-booking-system' ) . '</p>'
            : '<p>' . esc_html( sprintf(
                /* translators: %d: number of missing database objects. */
                _n( '%d database object Yatoon requires is missing. Bookings can fail to save or display until it is created.', '%d database objects Yatoon requires are missing. Bookings can fail to save or display until they are created.', count( $missing ), 'yatoon-booking-system' ),
                count( $missing )
            ) ) . '</p><p><code>' . implode( '</code>, <code>', array_map( 'esc_html', array_slice( $missing, 0, 12 ) ) ) . '</code></p>';

        return array(
            'label'       => $ok
                ? __( 'Yatoon database schema is complete', 'yatoon-booking-system' )
                : __( 'Yatoon database schema is incomplete', 'yatoon-booking-system' ),
            'status'      => $ok ? 'good' : 'critical',
            'badge'       => array(
                'label' => __( 'Yatoon Booking', 'yatoon-booking-system' ),
                'color' => $ok ? 'blue' : 'red',
            ),
            'description' => $description,
            'actions'     => sprintf(
                '<p><a href="%s">%s</a></p>',
                esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ),
                esc_html__( 'Open Yatoon System Diagnostics', 'yatoon-booking-system' )
            ),
            'test'        => 'yatoon_schema',
        );
    }

    /**
     * Put the same facts in Site Health → Info, where support usually looks
     * first.
     */
    public static function debug_information( $info ) {
        $report = self::report();
        $info['yatoon-booking-system'] = array(
            'label'  => __( 'Yatoon Booking', 'yatoon-booking-system' ),
            'fields' => array(
                'version'   => array( 'label' => __( 'Version', 'yatoon-booking-system' ), 'value' => $report['plugin_version'] . ' (' . $report['tier'] . ')' ),
                'manifest'  => array( 'label' => __( 'Schema manifest', 'yatoon-booking-system' ), 'value' => $report['manifest'] . ' / stored ' . ( $report['stored_rev'] ?: '—' ) ),
                'missing'   => array( 'label' => __( 'Missing objects', 'yatoon-booking-system' ), 'value' => $report['missing'] ? implode( ', ', $report['missing'] ) : __( 'none', 'yatoon-booking-system' ) ),
                'engines'   => array( 'label' => __( 'Non-InnoDB tables', 'yatoon-booking-system' ), 'value' => $report['non_innodb'] ? implode( ', ', $report['non_innodb'] ) : __( 'none', 'yatoon-booking-system' ) ),
                'attempts'  => array( 'label' => __( 'Failed migration attempts', 'yatoon-booking-system' ), 'value' => (string) $report['failures'] ),
            ),
        );
        return $info;
    }
}
