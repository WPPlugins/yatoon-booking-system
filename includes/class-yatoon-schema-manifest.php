<?php
/**
 * The single description of the database this plugin expects.
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * Until 4.7.1 the same column was described in up to four places: the
 * CREATE TABLE inside YATOON_Activator::install_schema(), a repair map a few
 * hundred lines below it, another repair map in yatoon_run_migrations(), and
 * the required-column list the completion check compared against. Nothing kept
 * those four copies in step, and each individual repair step also stored a
 * one-shot "already done" marker in wp_options. The moment a release added a
 * column to a table whose repair step had already finished, the step refused to
 * run and the completion check refused to pass -- a state no site could get out
 * of, which surfaced to the owner as "database updates could not be completed"
 * and (wrongly) blamed database privileges.
 *
 * So: one manifest, used for both halves of the job.
 *
 *   reconcile() adds whatever is missing.
 *   audit()     reports whatever is still missing, from the same data.
 *
 * Neither half has a marker, a version gate or an early return, so a column
 * that goes missing for any reason -- a restore from an older dump, a staging
 * clone, a release that shipped an incomplete migration -- is repaired on the
 * next run instead of becoming permanent.
 *
 * WHAT THIS FILE DOES NOT DO
 * --------------------------
 * It never drops or narrows anything. It creates no tables either: table
 * creation stays with install_schema() and the create_* steps, which are
 * already idempotent. Data migrations (moving values between columns, back
 * filling, de-duplicating) stay in their own steps, because their success or
 * failure says nothing about whether the schema is correct.
 *
 * @since 4.7.1
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class YATOON_Schema_Manifest {

    /**
     * Bump when this manifest changes. Deliberately independent of the plugin
     * version so an unreleased build can correct the schema without forcing a
     * public version number.
     */
    const REVISION = '26'; // Recheck the price-state column on existing installations.

    /** Tables that must exist. Suffixes, without the WordPress prefix. */
    public static function tables() {
        return array(
            'yatoon_services',
            'yatoon_service_options',
            'yatoon_staff',
            'yatoon_staff_services',
            'yatoon_staff_time_off_requests',
            'yatoon_bookings',
            'yatoon_booking_options',
            'yatoon_locations',
            'yatoon_clients',
            'yatoon_contact_messages',
            'yatoon_waitlist',
            'yatoon_customer_favorites',
            'yatoon_reviews',
            'yatoon_recurring',
            'yatoon_service_images',
            'yatoon_form_fields',
            'yatoon_packages',
            'yatoon_package_redemptions',
            'yatoon_gift_cards',
            'yatoon_gift_card_transactions',
            'yatoon_change_requests',
            'yatoon_calendar_event_map',
            'yatoon_schedules',
            'yatoon_staff_sessions',
        );
    }

    /**
     * Columns every install must have, beyond the original base tables.
     *
     * The value is the tail of an ADD COLUMN statement. An `AFTER x` clause is
     * a preference, not a requirement: add_column() retries without it when the
     * anchor column does not exist, because column order never affects
     * behaviour and a failed ALTER used to leave the site permanently broken.
     *
     * The bookings entries come from yatoon_booking_required_column_definitions()
     * so that manifest stays the one place those 26 columns are described.
     *
     * @return array<string,array<string,string>> table suffix => column => definition
     */
    public static function columns() {
        $bookings = array();
        if ( function_exists( 'yatoon_booking_required_column_definitions' ) ) {
            $bookings = yatoon_booking_required_column_definitions();
        }

        $bookings = array_merge(
            $bookings,
            array(
                // Square / Google linkage and multi-service grouping.
                'google_event_id'       => 'varchar(255) DEFAULT NULL',
                'group_booking_id'      => 'varchar(36) DEFAULT NULL',
                'square_price_pending'  => 'tinyint(1) DEFAULT NULL',
                'varies_deposit'        => 'decimal(10,2) DEFAULT NULL',
                'service_order'         => 'tinyint(3) DEFAULT 0',
                'is_any_staff'          => 'tinyint(1) DEFAULT 0',
                'gender_preference'     => "varchar(12) NOT NULL DEFAULT 'any'",
                // Tax and invoicing (4.4.3). Nullable so historic rows keep
                // whatever they were actually charged.
                'tax_rate'              => 'decimal(6,3) DEFAULT NULL',
                'tax_amount'            => 'decimal(12,2) DEFAULT NULL',
                'net_amount'            => 'decimal(12,2) DEFAULT NULL',
                'tax_inclusive'         => 'tinyint(1) DEFAULT 0',
                'invoice_number'        => 'varchar(40) DEFAULT NULL',
                'invoice_issued_at'     => 'datetime DEFAULT NULL',
                // Tips, custom fields, package redemption.
                'tip_amount'            => "decimal(10,2) NOT NULL DEFAULT 0.00 AFTER total_price",
                'custom_field_values'   => 'longtext DEFAULT NULL AFTER notes',
                'package_redemption_id' => 'bigint(20) unsigned DEFAULT NULL AFTER custom_field_values',
                // 4.9.0: when the customer completed the pre-visit form.
                'intake_completed_at'   => 'datetime DEFAULT NULL',
                // 4.9.0: where an online booking came from (Instagram, Google...).
                'booking_source'        => "varchar(40) NOT NULL DEFAULT ''",
            )
        );

        return array(
            'yatoon_bookings' => $bookings,
            'yatoon_services' => array(
                'is_addon_only'       => 'tinyint(1) NOT NULL DEFAULT 0 AFTER is_active',
                'require_policy'      => 'tinyint(1) DEFAULT 0 AFTER is_active',
                'require_consent'     => 'tinyint(1) DEFAULT 0 AFTER require_policy',
                'allow_staff_select'  => 'tinyint(1) DEFAULT 1 AFTER require_consent',
                'allow_design_upload' => 'tinyint(1) DEFAULT 0 AFTER allow_staff_select',
                'buffer_before_min'   => 'int(11) DEFAULT 0 AFTER allow_design_upload',
                'buffer_after_min'    => 'int(11) DEFAULT 0 AFTER buffer_before_min',
                'processing_time_min' => 'int(11) DEFAULT 0 AFTER buffer_after_min',
                'cleanup_time_min'    => 'int(11) DEFAULT 0 AFTER processing_time_min',
                'min_lead_time_min'   => 'int(11) DEFAULT 0 AFTER cleanup_time_min',
                'image_url'           => "varchar(500) DEFAULT '' AFTER min_lead_time_min",
                'estimated_cost'      => 'decimal(10,2) NOT NULL DEFAULT 0 AFTER price',
                'is_featured'         => 'tinyint(1) NOT NULL DEFAULT 0',
                // 4.9.0: optional colour for calendar cards ('' = none).
                'calendar_color'      => "varchar(7) DEFAULT ''",
                // NULL means "use the shop default rate". A stored 0 means the
                // service is deliberately zero-rated.
                'tax_rate'            => 'decimal(6,3) DEFAULT NULL',
            ),
            'yatoon_service_options' => array(
                'group_name'  => 'varchar(100) DEFAULT NULL AFTER is_required',
                'badge_label' => "varchar(50) DEFAULT '' AFTER group_name",
            ),
            'yatoon_staff' => array(
                'gender'             => "varchar(12) NOT NULL DEFAULT 'unspecified'",
                'calendar_color'     => "varchar(20) DEFAULT '' AFTER image_url",
                'portal_pin'         => "varchar(255) DEFAULT '' AFTER sort_order",
                'portal_pin_lookup'  => "varchar(64) DEFAULT '' AFTER portal_pin",
                'portal_role'        => "varchar(20) DEFAULT 'staff' AFTER sort_order",
                'portal_permissions' => "varchar(255) DEFAULT 'view_schedule,update_status,view_clients,send_messages,request_time_off' AFTER sort_order",
            ),
            'yatoon_staff_services' => array(
                'duration_minutes'          => 'int(11) DEFAULT NULL AFTER service_id',
                'option_duration_overrides' => 'longtext DEFAULT NULL AFTER duration_minutes',
                'price_override'            => 'decimal(10,2) DEFAULT NULL AFTER duration_minutes',
            ),
            'yatoon_clients' => array(
                'preferences'    => 'text DEFAULT NULL AFTER allergies',
                'loyalty_points' => 'int(11) NOT NULL DEFAULT 0',
                'vip_override'   => "varchar(12) NOT NULL DEFAULT 'auto' AFTER tags",
                'gender_preference' => "varchar(10) NOT NULL DEFAULT 'any' AFTER preferences", // 22: saved technician gender preference (4.11.0)
            ),
            'yatoon_waitlist' => array(
                'location_id'      => 'bigint(20) NOT NULL DEFAULT 0 AFTER staff_id',
                'notified_at'      => 'datetime DEFAULT NULL AFTER notified',
                'matched_date'     => 'date DEFAULT NULL AFTER notified_at',
                'matched_time'     => 'varchar(50) DEFAULT NULL AFTER matched_date',
                'matched_start_at' => 'varchar(100) DEFAULT NULL AFTER matched_time',
                'claim_token'      => 'varchar(64) DEFAULT NULL AFTER matched_start_at',
                'claim_expires_at' => 'datetime DEFAULT NULL AFTER claim_token',
                'claim_status'     => 'varchar(20) DEFAULT NULL AFTER claim_expires_at',
            ),
            'yatoon_locations' => array(
                'slug'         => "varchar(255) NOT NULL DEFAULT ''",
                'email'        => "varchar(255) NOT NULL DEFAULT ''",
                'description'  => 'text',
                'color_accent' => "varchar(20) NOT NULL DEFAULT ''",
                'is_default'   => 'tinyint(1) NOT NULL DEFAULT 0',
            ),
        );
    }

    /**
     * Indexes the runtime depends on for correctness or for not table-scanning.
     *
     * `unique` is honoured only when the index does not already exist; an index
     * is never rebuilt, because a UNIQUE index cannot be added to a table that
     * already contains duplicates and silently dropping customer rows to make a
     * schema change fit is never acceptable. The duplicate-resolution work
     * stays in yatoon_payment_reference_unique_migration() and
     * yatoon_booking_slot_guard_migration(), which check first and report.
     *
     * @return array<string,array<string,array{columns:string,unique:bool}>>
     */
    public static function indexes() {
        return array(
            'yatoon_bookings' => array(
                'staff_schedule'    => array( 'columns' => '(staff_id, start_time, status)', 'unique' => false ),
                'location_schedule' => array( 'columns' => '(location_id, start_time, status)', 'unique' => false ),
                'status_start'      => array( 'columns' => '(status, start_time)', 'unique' => false ),
                'reminder_due'      => array( 'columns' => '(reminder_sent, start_time, status)', 'unique' => false ),
                'customer_email'    => array( 'columns' => '(customer_email)', 'unique' => false ),
                'customer_phone'    => array( 'columns' => '(customer_phone)', 'unique' => false ),
                'client_reference'  => array( 'columns' => '(client_reference)', 'unique' => false ),
                'review_requested'  => array( 'columns' => '(review_requested)', 'unique' => false ),
                'group_booking_id'  => array( 'columns' => '(group_booking_id)', 'unique' => false ),
                'wc_hold_due'       => array( 'columns' => '(payment_status, status, created_at_gmt)', 'unique' => false ),
            ),
            'yatoon_staff' => array(
                'portal_pin_lookup' => array( 'columns' => '(portal_pin_lookup)', 'unique' => false ),
            ),
            'yatoon_clients' => array(
                'customer_phone' => array( 'columns' => '(customer_phone)', 'unique' => false ),
            ),
            'yatoon_waitlist' => array(
                'claim_expiry'    => array( 'columns' => '(claim_status, claim_expires_at)', 'unique' => false ),
                'location_request'=> array( 'columns' => '(location_id, service_id, preferred_date, status)', 'unique' => false ),
            ),
        );
    }

    // -- reconcile ----------------------------------------------------------

    /**
     * Bring the database up to the manifest. Never drops anything.
     *
     * @since 4.7.1
     * @return array{added:string[],failed:string[]}
     */
    public static function reconcile() {
        $added  = array();
        $failed = array();

        foreach ( self::columns() as $table => $columns ) {
            $full = self::full( $table );
            if ( ! self::table_exists( $full ) ) {
                continue; // creating tables is install_schema()'s job.
            }
            foreach ( $columns as $column => $definition ) {
                if ( self::column_exists( $full, $column ) ) {
                    continue;
                }
                if ( self::add_column( $full, $column, $definition ) ) {
                    $added[] = 'column: ' . $full . '.' . $column;
                } else {
                    $failed[] = 'column: ' . $full . '.' . $column;
                }
            }
        }

        foreach ( self::indexes() as $table => $indexes ) {
            $full = self::full( $table );
            if ( ! self::table_exists( $full ) ) {
                continue;
            }
            foreach ( $indexes as $name => $spec ) {
                if ( self::index_exists( $full, $name ) ) {
                    continue;
                }
                if ( ! self::index_columns_exist( $full, $spec['columns'] ) ) {
                    $failed[] = 'index: ' . $full . '.' . $name;
                    continue;
                }
                if ( self::add_index( $full, $name, $spec ) ) {
                    $added[] = 'index: ' . $full . '.' . $name;
                } else {
                    $failed[] = 'index: ' . $full . '.' . $name;
                }
            }
        }

        if ( $added && function_exists( 'yatoon_safe_log' ) ) {
            yatoon_safe_log( 'Yatoon schema reconcile added: ' . implode( ', ', $added ) );
        }

        return array( 'added' => $added, 'failed' => $failed );
    }

    /**
     * Read-only check. Same data as reconcile(), so the two can never disagree.
     *
     * @since 4.7.1
     * @return array{tables:string[],columns:string[],indexes:string[]}
     */
    public static function audit() {
        $missing = array( 'tables' => array(), 'columns' => array(), 'indexes' => array() );

        foreach ( self::tables() as $table ) {
            $full = self::full( $table );
            if ( ! self::table_exists( $full ) ) {
                $missing['tables'][] = $full;
            }
        }

        foreach ( self::columns() as $table => $columns ) {
            $full = self::full( $table );
            if ( ! self::table_exists( $full ) ) {
                continue; // already reported as a missing table.
            }
            foreach ( array_keys( $columns ) as $column ) {
                if ( ! self::column_exists( $full, $column ) ) {
                    $missing['columns'][] = $full . '.' . $column;
                }
            }
        }

        foreach ( self::indexes() as $table => $indexes ) {
            $full = self::full( $table );
            if ( ! self::table_exists( $full ) ) {
                continue;
            }
            foreach ( array_keys( $indexes ) as $name ) {
                if ( ! self::index_exists( $full, $name ) ) {
                    $missing['indexes'][] = $full . '.' . $name;
                }
            }
        }

        global $wpdb;
        foreach ( array( 'slot_guard', 'deposit_intent_id' ) as $name ) {
            $table = self::full( 'yatoon_bookings' );
            if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM `{$table}` WHERE Key_name=%s AND Non_unique=0", $name ) ) ) {
                $missing['indexes'][] = $table . '.' . $name;
            }
        }
        return $missing;
    }

    /**
     * Flatten audit() into the labelled list the notice and the diagnostics
     * screen both print.
     *
     * @since 4.7.1
     * @param array|null $audit
     * @return string[]
     */
    public static function flatten( $audit = null ) {
        $audit = is_array( $audit ) ? $audit : self::audit();
        $out   = array();
        foreach ( (array) $audit['tables'] as $item ) {
            $out[] = 'table: ' . $item;
        }
        foreach ( (array) $audit['columns'] as $item ) {
            $out[] = 'column: ' . $item;
        }
        foreach ( (array) $audit['indexes'] as $item ) {
            $out[] = 'index: ' . $item;
        }
        return $out;
    }

    // -- primitives ---------------------------------------------------------

    /** @return string */
    public static function full( $suffix ) {
        global $wpdb;
        return $wpdb->prefix . preg_replace( '/[^a-z0-9_]/i', '', (string) $suffix );
    }

    /** @return bool */
    public static function table_exists( $full ) {
        global $wpdb;
        return $full === yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $full ) );
    }

    /** @return bool */
    public static function column_exists( $full, $column ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier is built from the fixed manifest above.
        return (bool) yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$full}` LIKE %s", $column ) );
    }

    /** @return bool */
    public static function index_exists( $full, $key_name ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifier is built from the fixed manifest above.
        return (bool) yatoon_db_get_var( $wpdb->prepare( "SHOW INDEX FROM `{$full}` WHERE Key_name = %s", $key_name ) );
    }

    /**
     * An index over a column that does not exist yet cannot be created; say so
     * instead of issuing an ALTER that is guaranteed to fail.
     *
     * @return bool
     */
    private static function index_columns_exist( $full, $columns ) {
        foreach ( explode( ',', trim( (string) $columns, "() \t" ) ) as $column ) {
            $column = trim( $column );
            if ( '' !== $column && ! self::column_exists( $full, $column ) ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Add one column, falling back to "at the end of the table" when the
     * requested anchor is missing.
     *
     * Column order is cosmetic; a site that lost the anchor column used to get
     * a failed ALTER and a permanent error notice out of it.
     *
     * @return bool
     */
    public static function add_column( $full, $column, $definition ) {
        global $wpdb;
        $definition = trim( (string) $definition );

        $anchor = '';
        if ( preg_match( '/\s+AFTER\s+`?([A-Za-z0-9_]+)`?\s*$/i', $definition, $match ) ) {
            $anchor = $match[1];
        }
        if ( $anchor && ! self::column_exists( $full, $anchor ) ) {
            $definition = preg_replace( '/\s+AFTER\s+`?[A-Za-z0-9_]+`?\s*$/i', '', $definition );
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- identifiers and definitions come from the fixed manifest above.
        if ( false !== yatoon_db_query( "ALTER TABLE `{$full}` ADD COLUMN `{$column}` {$definition}" ) ) {
            return true;
        }

        // Some hosts reject the anchor for reasons of their own (a column that
        // exists but is hidden behind a view, a generated column). Retry plain.
        if ( $anchor ) {
            $plain = preg_replace( '/\s+AFTER\s+`?[A-Za-z0-9_]+`?\s*$/i', '', $definition );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- see above.
            if ( false !== yatoon_db_query( "ALTER TABLE `{$full}` ADD COLUMN `{$column}` {$plain}" ) ) {
                return true;
            }
        }

        if ( function_exists( 'yatoon_safe_log' ) ) {
            yatoon_safe_log( 'Yatoon schema: could not add ' . $full . '.' . $column . ': ' . $wpdb->last_error );
        }
        return self::column_exists( $full, $column );
    }

    /** @return bool */
    private static function add_index( $full, $name, $spec ) {
        global $wpdb;
        $unique = ! empty( $spec['unique'] ) ? 'UNIQUE ' : '';
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- identifiers come from the fixed manifest above.
        if ( false !== yatoon_db_query( "ALTER TABLE `{$full}` ADD {$unique}INDEX `{$name}` {$spec['columns']}" ) ) {
            return true;
        }
        if ( function_exists( 'yatoon_safe_log' ) ) {
            yatoon_safe_log( 'Yatoon schema: could not add index ' . $full . '.' . $name . ': ' . $wpdb->last_error );
        }
        return self::index_exists( $full, $name );
    }
}
