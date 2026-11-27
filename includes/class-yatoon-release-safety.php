<?php
/**
 * Upgrade snapshots, migration status, rollback, and privacy-safe diagnostics.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Release_Safety {
    const BACKUPS_OPTION = 'yatoon_upgrade_backups_v1';
    const STATUS_OPTION  = 'yatoon_migration_status_v1';
    const AUTO_BACKUP_HOOK = 'yatoon_create_scheduled_backup';

    public static function bootstrap() {
        add_action( 'plugins_loaded', array( __CLASS__, 'prepare_upgrade' ), 4 );
        add_action( 'plugins_loaded', array( __CLASS__, 'mark_upgrade_complete' ), 99 );
        add_action( 'admin_post_yatoon_create_backup', array( __CLASS__, 'handle_create_backup' ) );
        add_action( 'admin_post_yatoon_restore_backup', array( __CLASS__, 'handle_restore_backup' ) );
        add_action( 'admin_post_yatoon_export_diagnostics', array( __CLASS__, 'export_diagnostics' ) );
        add_action( 'admin_post_yatoon_save_backup_schedule', array( __CLASS__, 'handle_save_backup_schedule' ) );
        add_action( self::AUTO_BACKUP_HOOK, array( __CLASS__, 'run_scheduled_backup' ) );
        add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
        add_action( 'init', array( __CLASS__, 'ensure_auto_backup_schedule' ), 20 );
        add_action( 'yatoon_prune_backup_snapshots', array( __CLASS__, 'prune_snapshots' ) );
    }

    public static function cron_schedules( $schedules ) {
        $schedules['yatoon_weekly'] = array(
            'interval' => WEEK_IN_SECONDS,
            'display'  => ( did_action( 'init' ) ? __( 'Once Weekly', 'yatoon-booking-system' ) : 'Once Weekly' ),
        );
        return $schedules;
    }

    public static function ensure_auto_backup_schedule() {
        if ( ! wp_next_scheduled( 'yatoon_prune_backup_snapshots' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'yatoon_prune_backup_snapshots' ); }
        $frequency = sanitize_key( get_option( 'yatoon_auto_backup_frequency', 'off' ) );
        $wanted = 'weekly' === $frequency ? 'yatoon_weekly' : ( 'daily' === $frequency ? 'daily' : '' );
        $next = wp_next_scheduled( self::AUTO_BACKUP_HOOK );
        if ( ! $wanted ) {
            if ( $next ) wp_clear_scheduled_hook( self::AUTO_BACKUP_HOOK );
            return;
        }
        $current = function_exists( 'wp_get_scheduled_event' ) ? wp_get_scheduled_event( self::AUTO_BACKUP_HOOK ) : null;
        if ( $current && $current->schedule === $wanted ) return;
        if ( $next ) wp_clear_scheduled_hook( self::AUTO_BACKUP_HOOK );
        wp_schedule_event( time() + HOUR_IN_SECONDS, $wanted, self::AUTO_BACKUP_HOOK );
    }

    public static function run_scheduled_backup() {
        $result = self::create_backup( 'scheduled' );
        update_option( 'yatoon_auto_backup_last_result', array(
            'created' => current_time( 'mysql' ),
            'success' => ! is_wp_error( $result ),
            'backup'  => is_wp_error( $result ) ? '' : $result,
            'error'   => is_wp_error( $result ) ? $result->get_error_message() : '',
        ), false );
    }

    public static function handle_save_backup_schedule() {
        self::require_admin( 'yatoon_save_backup_schedule' );
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- require_admin() checks both manage_options and yatoon_save_backup_schedule before this value is read.
        $frequency = sanitize_key( wp_unslash( $_POST['frequency'] ?? 'off' ) );
        if ( ! in_array( $frequency, array( 'off', 'daily', 'weekly' ), true ) ) $frequency = 'off';
        update_option( 'yatoon_auto_backup_frequency', $frequency, false );
        wp_clear_scheduled_hook( self::AUTO_BACKUP_HOOK );
        self::ensure_auto_backup_schedule();
        self::redirect( 'backup_schedule_saved' );
    }

    public static function prune_snapshots() {
        $lock = YATOON_Reliability::lock( 'backup-privacy', 0 );
        if ( is_wp_error( $lock ) ) { return; }
        try {
            global $wpdb;
            $backups = (array) get_option( self::BACKUPS_OPTION, array() ); $keep = array();
            foreach ( $backups as $id => $manifest ) {
                $stamp = DateTimeImmutable::createFromFormat( '!Ymd_His', substr( $id, 0, 15 ), new DateTimeZone( 'UTC' ) );
                $created = (int) ( $manifest['created_utc'] ?? ( $stamp ? $stamp->getTimestamp() : 0 ) );
                if ( $created && $created < time() - 30 * DAY_IN_SECONDS ) { self::drop_manifest_tables( $manifest ); unset( $backups[ $id ] ); }
                else { $keep = array_merge( $keep, array_values( (array) ( $manifest['tables'] ?? array() ) ) ); }
            }
            // A crashed CREATE/COPY can leave tables with no manifest. The mutex
            // ensures no active snapshot is discarded as an orphan.
            $tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'ytnbak_' ) . '%' ) );
            foreach ( (array) $tables as $table ) {
                if ( ! in_array( $table, $keep, true ) && preg_match( '/^[A-Za-z0-9_]+$/D', $table ) ) { $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ); }
            }
            update_option( self::BACKUPS_OPTION, $backups, false );
        } finally { YATOON_Reliability::unlock( $lock ); }
    }
    private static function target() {
        return YATOON_DB_VERSION . ':' . YATOON_Schema_Manifest::REVISION;
    }

    public static function prepare_upgrade() {
        $installed = (string) get_option( 'yatoon_schema_version', '' );
        if ( ! $installed || ( $installed === YATOON_DB_VERSION && (string) get_option( 'yatoon_schema_manifest_revision', '' ) === YATOON_Schema_Manifest::REVISION ) ) { return; }
        $status = (array) get_option( self::STATUS_OPTION, array() );
        if ( ( $status['target'] ?? '' ) === self::target() && in_array( $status['status'] ?? '', array( 'backup_ready', 'complete' ), true ) ) { return; }
        // A permanent permission error is shown in the admin; avoid retrying on every request.
        if ( ( $status['target'] ?? '' ) === self::target() && (int) ( $status['retry_after'] ?? 0 ) > time() ) { return; }
        $result = self::create_backup( 'automatic-upgrade' );
        update_option( self::STATUS_OPTION, array(
            'status' => is_wp_error( $result ) ? 'backup_failed' : 'backup_ready',
            'from' => $installed, 'target' => self::target(),
            'backup' => is_wp_error( $result ) ? '' : $result,
            'error' => is_wp_error( $result ) ? $result->get_error_message() : '',
            'started' => current_time( 'mysql' ), 'retry_after' => time() + HOUR_IN_SECONDS,
        ), false );
    }

    public static function mark_upgrade_complete() {
        $status = (array) get_option( self::STATUS_OPTION, array() );
        if ( ( $status['target'] ?? '' ) !== self::target() || 'backup_failed' === ( $status['status'] ?? '' ) ) { return; }
        if ( (string) get_option( 'yatoon_schema_version', '' ) === YATOON_DB_VERSION && (string) get_option( 'yatoon_schema_manifest_revision', '' ) === YATOON_Schema_Manifest::REVISION ) {
            $status['status'] = 'complete'; $status['completed'] = current_time( 'mysql' );
            update_option( self::STATUS_OPTION, $status, false );
        }
    }

    private static function core_tables() {
        global $wpdb;
        $like   = $wpdb->esc_like( $wpdb->prefix . 'yatoon_' ) . '%';
        $tables = (array) yatoon_db_get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );
        $short  = array();
        foreach ( $tables as $table ) {
            if ( 0 !== strpos( $table, $wpdb->prefix ) ) {
                continue;
            }
            $name = substr( $table, strlen( $wpdb->prefix ) );
            if ( 'yatoon_locks' !== $name && preg_match( '/^yatoon_[a-z0-9_]+$/', $name ) ) {
                $short[] = $name;
            }
        }
        sort( $short, SORT_STRING );
        return array_values( array_unique( $short ) );
    }

    public static function create_backup( $reason = 'manual', $owned_lock = '' ) {
        global $wpdb;
        $lock = $owned_lock ?: YATOON_Reliability::lock( 'backup-privacy' );
        if ( is_wp_error( $lock ) ) { return $lock; }
        $stamp = gmdate( 'Ymd_His' ) . '_' . substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 6 );
        $manifest = array( 'id' => $stamp, 'version' => YATOON_VERSION, 'reason' => sanitize_key( $reason ), 'created' => current_time( 'mysql' ), 'created_utc' => time(), 'tables' => array() );
        $locked = false;
        $in_transaction = false;
        $autocommit = (int) $wpdb->get_var( 'SELECT @@autocommit' );
        $success = false;
        try {
            $tables = self::core_tables();
            if ( ! $tables ) { throw new RuntimeException( __( 'No booking tables were found.', 'yatoon-booking-system' ) ); }
            $sources = array_map( static function( $short ) use ( $wpdb ) { return $wpdb->prefix . $short; }, $tables );
            $engines = YATOON_Reliability::transactional( $sources );
            if ( is_wp_error( $engines ) ) { throw new RuntimeException( $engines->get_error_message() ); }
            $clauses = array(); $copy = array();
            foreach ( $tables as $short ) {
                $source = $wpdb->prefix . $short;
                $backup = $wpdb->prefix . 'ytnbak_' . $stamp . '_' . substr( hash( 'sha256', $short ), 0, 10 );
                if ( strlen( $backup ) > 64 || false === $wpdb->query( "CREATE TABLE `{$backup}` LIKE `{$source}`" ) ) { throw new RuntimeException( __( 'The backup tables could not be created.', 'yatoon-booking-system' ) ); }
                $manifest['tables'][ $short ] = $backup;
                $columns = self::writable_columns( $source );
                if ( ! $columns ) { throw new RuntimeException( sprintf( /* translators: %s: database table name. */ __( 'The backup columns could not be checked for table %s.', 'yatoon-booking-system' ), $source ) ); }
                $copy[] = array( $source, $backup, '`' . implode( '`,`', $columns ) . '`' );
                $clauses[] = "`{$source}` READ"; $clauses[] = "`{$backup}` WRITE";
            }
            // Freeze the entire table group, including callers that do not use application locks.
            if ( false === $wpdb->query( 'SET autocommit=0' ) ) { throw new RuntimeException( __( 'The backup transaction could not start.', 'yatoon-booking-system' ) ); }
            if ( false === $wpdb->query( 'LOCK TABLES ' . implode( ',', $clauses ) ) ) { throw new RuntimeException( __( 'The database did not allow a consistent backup. Ask your host to enable LOCK TABLES.', 'yatoon-booking-system' ) ); } // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
            $locked = true; $in_transaction = true;
            foreach ( $copy as $item ) {
                list( $source, $backup, $columns ) = $item;
                if ( false === $wpdb->query( "INSERT INTO `{$backup}` ({$columns}) SELECT {$columns} FROM `{$source}`" ) ) { throw new RuntimeException( __( 'A backup table could not be copied.', 'yatoon-booking-system' ) ); }
                if ( (string) $wpdb->get_var( "SELECT COUNT(*) FROM `{$source}`" ) !== (string) $wpdb->get_var( "SELECT COUNT(*) FROM `{$backup}`" ) ) { throw new RuntimeException( __( 'The backup row counts did not match.', 'yatoon-booking-system' ) ); }
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) { throw new RuntimeException( __( 'The backup could not be committed.', 'yatoon-booking-system' ) ); }
            $in_transaction = false;
            $wpdb->query( 'UNLOCK TABLES' ); $locked = false;
            $wpdb->query( 'SET autocommit=' . $autocommit ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
            $backups = (array) get_option( self::BACKUPS_OPTION, array() );
            $backups[ $stamp ] = $manifest;
            if ( 'before-restore' !== $reason ) {
                while ( count( $backups ) > 3 ) { $old = array_shift( $backups ); self::drop_manifest_tables( (array) $old ); }
            }
            if ( ! update_option( self::BACKUPS_OPTION, $backups, false ) ) { throw new RuntimeException( __( 'The backup manifest could not be saved.', 'yatoon-booking-system' ) ); }
            $success = true;
            return $stamp;
        } catch ( Throwable $exception ) {
            return new WP_Error( 'backup_failed', $exception->getMessage() );
        } finally {
            if ( $in_transaction ) { $wpdb->query( 'ROLLBACK' ); }
            if ( $locked ) { $wpdb->query( 'UNLOCK TABLES' ); }
            $wpdb->query( 'SET autocommit=' . $autocommit ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
            if ( ! $success ) { self::drop_manifest_tables( $manifest ); }
            if ( ! $owned_lock ) { YATOON_Reliability::unlock( $lock ); }
        }
    }

    /** Invalidate snapshots before erasure; hold the same lock until live data is erased. */
    public static function begin_privacy_change() {
        $lock = YATOON_Reliability::lock( 'backup-privacy' );
        if ( is_wp_error( $lock ) ) { return $lock; }
        if ( ! self::purge_snapshots() ) { YATOON_Reliability::unlock( $lock ); return new WP_Error( 'backup_privacy_failed', __( 'Historical backups could not be removed. Retry privacy erasure after checking database permissions.', 'yatoon-booking-system' ) ); }
        global $wpdb;
        $archives = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'yatoon_loyalty_archive_' ) . '%' ) );
        foreach ( (array) $archives as $name ) { delete_option( $name ); }
        return $lock;
    }

    public static function purge_snapshots() {
        global $wpdb;
        $tables = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'ytnbak_' ) . '%' ) );
        foreach ( $tables as $table ) {
            if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $table ) || 0 !== strpos( $table, $wpdb->prefix . 'ytnbak_' ) || false === $wpdb->query( "DROP TABLE IF EXISTS `{$table}`" ) ) { return false; }
        }
        delete_option( self::BACKUPS_OPTION );
        return true;
    }

    /**
     * Return columns that may be supplied in INSERT statements.
     *
     * MySQL rejects explicit values for generated columns, including values
     * copied from an identical table created with CREATE TABLE ... LIKE.
     */
    private static function writable_columns( $table ) {
        global $wpdb;
        if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
            return array();
        }
        $columns = array();
        // Field and Extra are part of SHOW COLUMNS on MySQL/MariaDB. Avoid
        // SHOW FULL COLUMNS here: some managed database proxies suppress its
        // result set even though plain column metadata is available.
        $rows = yatoon_db_get_results( "SHOW COLUMNS FROM `{$table}`" );
        foreach ( (array) $rows as $column ) {
            $name  = sanitize_key( $column->Field ?? '' );
            $extra = strtoupper( (string) ( $column->Extra ?? '' ) );
            if ( $name && false === strpos( $extra, 'GENERATED' ) ) {
                $columns[] = $name;
            }
        }
        return $columns;
    }

    private static function drop_manifest_tables( array $manifest ) {
        global $wpdb;
        foreach ( (array) ( $manifest['tables'] ?? array() ) as $table ) {
            if ( preg_match( '/^[A-Za-z0-9_]+$/', $table ) && strpos( $table, $wpdb->prefix . 'ytnbak_' ) === 0 ) {
                yatoon_db_query( "DROP TABLE IF EXISTS `{$table}`" );
            }
        }
    }

    private static function require_admin( $nonce_action ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to manage backups.', 'yatoon-booking-system' ) );
        }
        check_admin_referer( $nonce_action );
    }

    public static function handle_create_backup() {
        self::require_admin( 'yatoon_create_backup' );
        $result = self::create_backup( 'manual' );
        self::redirect( is_wp_error( $result ) ? 'backup_failed' : 'backup_created' );
    }

    public static function handle_restore_backup() {
        self::require_admin( 'yatoon_restore_backup' );
        $id = sanitize_key( wp_unslash( $_POST['backup_id'] ?? '' ) );
        $result = self::restore_backup( $id );
        if ( is_wp_error( $result ) ) {
            update_option( self::STATUS_OPTION, array( 'status' => 'restore_failed', 'error' => $result->get_error_message() ), false );
        }
        self::redirect( is_wp_error( $result ) ? 'restore_failed' : 'restored' );
    }

    /** Hash rows in bounded batches, using the stable first (primary) column. */
    private static function table_digest( $table, $where = '' ) {
        global $wpdb;
        $columns = self::writable_columns( $table );
        if ( ! $columns ) { throw new RuntimeException( __( 'A backup could not be checked.', 'yatoon-booking-system' ) ); } // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception; the message is escaped wherever it is displayed.
        $hash = hash_init( 'sha256' );
        for ( $offset = 0; ; $offset += 100 ) {
            $rows = $wpdb->get_results( "SELECT * FROM `{$table}` {$where} ORDER BY `{$columns[0]}` LIMIT 100 OFFSET {$offset}", ARRAY_A );
            if ( $wpdb->last_error ) { throw new RuntimeException( __( 'A backup could not be read.', 'yatoon-booking-system' ) ); } // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception; the message is escaped wherever it is displayed.
            foreach ( (array) $rows as $row ) { hash_update( $hash, wp_json_encode( $row ) . "\n" ); }
            if ( count( (array) $rows ) < 100 ) { break; }
        }
        return hash_final( $hash );
    }

    public static function restore_backup( $id ) {
        global $wpdb;
        $lock = YATOON_Reliability::lock( 'backup-privacy' );
        if ( is_wp_error( $lock ) ) { return $lock; }
        $locked = false; $in_transaction = false;
        $autocommit = (int) $wpdb->get_var( 'SELECT @@autocommit' );
        try {
            $backups = (array) get_option( self::BACKUPS_OPTION, array() );
            $manifest = $backups[ $id ] ?? array();
            // Locks are live coordination state, never business data. Older
            // snapshots may contain them; ignore that entry when restoring.
            unset( $manifest['tables']['yatoon_locks'] );
            $tables = self::core_tables();
            $keys = array_keys( (array) ( $manifest['tables'] ?? array() ) ); sort( $keys );
            if ( ! $tables || $keys !== $tables ) { throw new RuntimeException( __( 'This backup does not contain the complete current table group. Restore a full site backup or use the migration tools.', 'yatoon-booking-system' ) ); }
            $copy = array(); $clauses = array(); $engines = array();
            foreach ( $manifest['tables'] as $short => $backup ) {
                $live = $wpdb->prefix . $short;
                if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $backup ) || 0 !== strpos( $backup, $wpdb->prefix . 'ytnbak_' ) ) { throw new RuntimeException( __( 'Invalid backup table.', 'yatoon-booking-system' ) ); }
                $columns = array_values( array_intersect( self::writable_columns( $live ), self::writable_columns( $backup ) ) );
                if ( ! $columns ) { throw new RuntimeException( __( 'The backup schema does not match.', 'yatoon-booking-system' ) ); }
                $copy[] = array( $short, $live, $backup, '`' . implode( '`,`', $columns ) . '`' );
                $clauses[] = "`{$live}` WRITE"; $clauses[] = "`{$backup}` READ";
                $engines[] = $live; $engines[] = $backup;
            }
            $checked = YATOON_Reliability::transactional( $engines );
            if ( is_wp_error( $checked ) ) { throw new RuntimeException( $checked->get_error_message() ); }
            // New requests receive a retryable response; SQL table locks cover existing writers.
            update_option( 'yatoon_restore_maintenance', '1', false );
            YATOON_Reliability::$maintenance_owner = true;
            $safety = self::create_backup( 'before-restore', $lock );
            if ( is_wp_error( $safety ) ) { throw new RuntimeException( $safety->get_error_message() ); }
            if ( false === $wpdb->query( 'SET autocommit=0' ) || false === $wpdb->query( 'LOCK TABLES ' . implode( ',', $clauses ) ) ) { throw new RuntimeException( __( 'The database did not allow an atomic restore. No records were replaced.', 'yatoon-booking-system' ) ); } // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
            $locked = true; $in_transaction = true;
            // Financial journals cannot be rolled back to an older provider history.
            foreach ( $copy as $item ) {
                list( $short, $live, $backup, $columns ) = $item;
                if ( preg_match( '/(?:finance|payment|refund|gift|checkouts|loyalty)/', $short ) ) {
                    if ( self::table_digest( $live ) !== self::table_digest( $backup ) ) { throw new RuntimeException( __( 'Payment records changed after this snapshot. Use a full site recovery with payment reconciliation; this snapshot cannot safely replace them.', 'yatoon-booking-system' ) ); }
                }
                if ( 'yatoon_bookings' === $short ) {
                    $live_columns = self::writable_columns( $live ); $backup_columns = self::writable_columns( $backup );
                    $checks = array();
                    foreach ( array( 'deposit_paid', 'deposit_intent_id', 'square_payment_id', 'paypal_order_id', 'payment_status' ) as $field ) {
                        if ( ! in_array( $field, $live_columns, true ) ) { continue; }
                        if ( ! in_array( $field, $backup_columns, true ) ) { throw new RuntimeException( __( 'The snapshot predates required payment fields.', 'yatoon-booking-system' ) ); }
                        $checks[] = 'deposit_paid' === $field ? "COALESCE(`{$field}`,0)>0" : ( 'payment_status' === $field ? "`{$field}` NOT IN ('unpaid','pending','')" : "COALESCE(`{$field}`,'')<>''" );
                    }
                    $where = $checks ? 'WHERE ' . implode( ' OR ', $checks ) : '';
                    if ( self::table_digest( $live, $where ) !== self::table_digest( $backup, $where ) ) { throw new RuntimeException( __( 'Paid appointments changed after this snapshot. Reconcile payments before restoring the site.', 'yatoon-booking-system' ) ); }
                }
            }
            foreach ( $copy as $item ) {
                list( $short, $live, $backup, $columns ) = $item;
                if ( false === $wpdb->query( "DELETE FROM `{$live}`" ) || false === $wpdb->query( "INSERT INTO `{$live}` ({$columns}) SELECT {$columns} FROM `{$backup}`" ) ) { throw new RuntimeException( __( 'The restore failed. The complete restore transaction was rolled back.', 'yatoon-booking-system' ) ); }
            }
            if ( false === $wpdb->query( 'COMMIT' ) ) { throw new RuntimeException( __( 'The restore could not be committed.', 'yatoon-booking-system' ) ); }
            $in_transaction = false;
            $wpdb->query( 'UNLOCK TABLES' ); $locked = false;
            $wpdb->query( 'SET autocommit=' . $autocommit ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
            update_option( self::STATUS_OPTION, array( 'status' => 'restored', 'backup' => $id, 'safety_backup' => $safety, 'completed' => current_time( 'mysql' ) ), false );
            return true;
        } catch ( Throwable $exception ) { return new WP_Error( 'restore_failed', $exception->getMessage() ); }
        finally {
            if ( $in_transaction ) { $wpdb->query( 'ROLLBACK' ); }
            if ( $locked ) { $wpdb->query( 'UNLOCK TABLES' ); }
            $wpdb->query( 'SET autocommit=' . $autocommit ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Dynamic SQL is assembled only from fixed fragments, internal table names, integer-cast IDs and bound placeholders; no request input is concatenated.
            delete_option( 'yatoon_restore_maintenance' );
            YATOON_Reliability::$maintenance_owner = false;
            YATOON_Reliability::unlock( $lock );
        }
    }

    private static function redirect( $notice ) {
        wp_safe_redirect( add_query_arg( array(
            'page' => 'yatoon-operations', 'tab' => 'reliability', 'yatoon_notice' => sanitize_key( $notice ),
        ), admin_url( 'admin.php' ) ) );
        exit;
    }

    public static function diagnostic_payload() {
        global $wpdb, $wp_version;
        $counts = array();
        foreach ( self::core_tables() as $short ) {
            $table = $wpdb->prefix . $short;
            if ( yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table ) {
                $counts[ $short ] = (int) yatoon_db_get_var( "SELECT COUNT(*) FROM `{$table}`" );
            }
        }
        $theme = wp_get_theme();
        return array(
            'generated_at'     => gmdate( 'c' ),
            'site'             => wp_parse_url( home_url(), PHP_URL_HOST ),
            'wordpress'        => $wp_version,
            'php'              => PHP_VERSION,
            'plugin'           => YATOON_VERSION,
            'package'          => defined( 'YATOON_PACKAGE_TIER' ) ? YATOON_PACKAGE_TIER : 'unknown',
            'database'         => (string) get_option( 'yatoon_schema_version', '' ),
            'platform'         => sanitize_key( get_option( 'yatoon_active_platform', 'local' ) ),
            'timezone'         => yatoon_timezone_string(),
            'theme'            => array( 'name' => $theme->get( 'Name' ), 'version' => $theme->get( 'Version' ) ),
            'health'           => class_exists( 'YATOON_Operations' ) ? YATOON_Operations::health_checks() : array(),
            'migration'        => get_option( self::STATUS_OPTION, array() ),
            'backups'          => array_values( array_map( static function ( $backup ) {
                return array_intersect_key( (array) $backup, array_flip( array( 'id', 'version', 'reason', 'created' ) ) );
            }, (array) get_option( self::BACKUPS_OPTION, array() ) ) ),
            'square_sync'      => get_option( 'yatoon_square_sync_health', array() ),
            'square_webhooks'  => array_slice( (array) get_option( 'yatoon_square_webhook_events', array() ), -25, null, true ),
            'sync_logs'        => array_slice( (array) get_option( 'yatoon_sync_logs', array() ), -25 ),
            'scheduled'        => array(
                'booking_sync' => wp_next_scheduled( 'yatoon_sync_square_bookings_only' ),
                'reminders'    => wp_next_scheduled( 'yatoon_send_reminders' ),
                'waitlist'     => wp_next_scheduled( 'yatoon_check_waitlist_availability' ),
                'auto_backup'  => wp_next_scheduled( self::AUTO_BACKUP_HOOK ),
            ),
            'auto_backup'      => array(
                'frequency' => sanitize_key( get_option( 'yatoon_auto_backup_frequency', 'off' ) ),
                'last'      => get_option( 'yatoon_auto_backup_last_result', array() ),
            ),
            'table_counts'     => $counts,
        );
    }

    public static function export_diagnostics() {
        self::require_admin( 'yatoon_export_diagnostics' );
        nocache_headers();
        header( 'Content-Type: application/json; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="yatoon-diagnostics-' . gmdate( 'Ymd-His' ) . '.json"' );
        echo wp_json_encode( self::diagnostic_payload(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
        exit;
    }
}

YATOON_Release_Safety::bootstrap();
