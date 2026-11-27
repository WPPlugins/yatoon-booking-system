<?php
/**
 * WordPress privacy exporter and eraser integration.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Privacy {
    /** Shared by approved erasure, retention, and recovered remote bookings. */
    public static function booking_personal_fields() {
        return array(
            'customer_name' => __( 'Removed customer', 'yatoon-booking-system' ),
            'customer_email' => '', 'customer_phone' => '', 'guest_label' => '',
            'notes' => '', 'custom_field_values' => null, 'payment_note' => null,
            'consent_signature' => null, 'consent_text_snapshot' => null,
            'policy_text_snapshot' => null, 'design_attachment_id' => null,
            'design_image_url' => null, 'design_upload_token' => null,
            'manage_token' => null, 'manage_token_expires' => null,
            'virtual_meeting_url' => null,
        );
    }

    /** Do not retire the contact used for retries until photo deletion succeeded. */
    public static function erase_booking_row( $row ) {
        global $wpdb;
        $attachment_id = absint( $row->design_attachment_id ?? 0 );
        if ( $attachment_id && get_post( $attachment_id ) && ! wp_delete_attachment( $attachment_id, true ) ) {
            return new WP_Error( 'privacy_photo_failed', __( 'A reference photo could not be deleted. Check file permissions and retry.', 'yatoon-booking-system' ) );
        }
        $fields = self::booking_personal_fields();
        $columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_bookings" );
        if ( $wpdb->last_error || ! $columns ) {
            return new WP_Error( 'privacy_schema_failed', __( 'Personal data could not be checked. Please retry.', 'yatoon-booking-system' ) );
        }
        $fields = array_intersect_key( $fields, array_fill_keys( $columns, true ) );
        $where = array( 'id' => absint( $row->id ) );
        foreach ( array( 'customer_email','end_time','status' ) as $key ) { if ( isset( $row->{$key} ) ) { $where[ $key ] = $row->{$key}; } }
        if ( false === yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', $fields, $where ) ) {
            return new WP_Error( 'privacy_write_failed', __( 'Personal data could not be removed. Please retry.', 'yatoon-booking-system' ) );
        }
        $saved = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE id=%d", absint( $row->id ) ), ARRAY_A );
        if ( $wpdb->last_error ) { return new WP_Error( 'privacy_read_failed', __( 'Personal data could not be checked. Please retry.', 'yatoon-booking-system' ) ); }
        if ( $saved ) {
            foreach ( $fields as $key => $value ) {
                if ( $saved[ $key ] !== $value ) { return new WP_Error( 'privacy_changed', __( 'The appointment changed during erasure. Please retry.', 'yatoon-booking-system' ) ); }
            }
        }
        return true;
    }

    /** Include legacy partially erased rows and phone-only bookings in retention. */
    public static function personal_data_predicate() {
        global $wpdb;
        $parts = array( $wpdb->prepare( "customer_name NOT IN ('', %s, %s)", __( 'Removed customer', 'yatoon-booking-system' ), 'Removed customer' ) );
        foreach ( array_keys( self::booking_personal_fields() ) as $field ) {
            if ( 'customer_name' === $field ) { continue; }
            $parts[] = "COALESCE(`{$field}`, '') <> ''";
        }
        return '(' . implode( ' OR ', $parts ) . ')';
    }
    public static function init() {
        add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
        add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
        add_action( 'yatoon_repair_legacy_erasure', array( __CLASS__, 'repair_legacy_erasure' ) );
        if ( '1' !== get_option( 'yatoon_privacy_repair_4103', '' ) && ! wp_next_scheduled( 'yatoon_repair_legacy_erasure' ) ) {
            wp_schedule_single_event( time() + 60, 'yatoon_repair_legacy_erasure' );
        }
    }

    /** Finish identifiers omitted by older approved erasures, without requiring a lost email. */
    public static function repair_legacy_erasure() {
        global $wpdb;
        $predicate = self::personal_data_predicate();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The predicate is built from fixed column names; values are bound.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE customer_email='' AND customer_name IN (%s,%s) AND {$predicate} ORDER BY id LIMIT 100", 'Removed customer', __( 'Removed customer', 'yatoon-booking-system' ) ) );
        $error = (bool) $wpdb->last_error;
        if ( ! $error && ! $rows ) { update_option( 'yatoon_privacy_repair_4103', '1', false ); return; }
        $lock = YATOON_Release_Safety::begin_privacy_change();
        if ( is_wp_error( $lock ) ) { $error = true; }
        else {
            try {
                foreach ( (array) $rows as $row ) { if ( is_wp_error( self::erase_booking_row( $row ) ) ) { $error = true; break; } }
            } finally { YATOON_Reliability::unlock( $lock ); }
        }
        if ( ! wp_next_scheduled( 'yatoon_repair_legacy_erasure' ) ) { wp_schedule_single_event( time() + ( $error ? 300 : 60 ), 'yatoon_repair_legacy_erasure' ); }
    }

    public static function register_exporter( $exporters ) {
        $exporters['yatoon-booking-system'] = array(
            'exporter_friendly_name' => __( 'Yatoon Booking data', 'yatoon-booking-system' ),
            'callback'               => array( __CLASS__, 'export_personal_data' ),
        );
        return $exporters;
    }

    public static function register_eraser( $erasers ) {
        $erasers['yatoon-booking-system'] = array(
            'eraser_friendly_name' => __( 'Yatoon Booking data', 'yatoon-booking-system' ),
            'callback'             => array( __CLASS__, 'erase_personal_data' ),
        );
        return $erasers;
    }

    public static function export_personal_data( $email_address, $page = 1 ) {
        global $wpdb;
        $email    = sanitize_email( $email_address );
        $page     = max( 1, absint( $page ) );
        $per_page = 100;
        $offset   = ( $page - 1 ) * $per_page;
        $data     = array();
        if ( ! $email ) {
            return array( 'data' => array(), 'done' => true );
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- GDPR export runs once per manually-approved request and must always read live data; caching personal data by e-mail here would be a privacy anti-pattern.
        $bookings = yatoon_db_get_results( $wpdb->prepare(
            "SELECT id, customer_name, customer_email, customer_phone, guest_label, start_time, end_time, status, total_price, payment_status, notes, custom_field_values, consent_signature, consent_text_snapshot, policy_text_snapshot, payment_note, design_image_url, created_at
             FROM {$wpdb->prefix}yatoon_bookings
             WHERE customer_email = %s
             ORDER BY id ASC
             LIMIT %d OFFSET %d",
            $email,
            $per_page,
            $offset
        ), ARRAY_A );

        foreach ( (array) $bookings as $booking ) {
            $item_data = array();
            foreach ( $booking as $key => $value ) {
                $item_data[] = array(
                    'name'  => ucwords( str_replace( '_', ' ', $key ) ),
                    'value' => (string) $value,
                );
            }
            $data[] = array(
                'group_id'    => 'yatoon-bookings',
                'group_label' => __( 'Yatoon bookings', 'yatoon-booking-system' ),
                'item_id'     => 'booking-' . absint( $booking['id'] ),
                'data'        => $item_data,
            );
        }

        if ( 1 === $page ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Same as above: GDPR export must reflect live data, not a cached copy.
            $client = yatoon_db_get_row( $wpdb->prepare(
                "SELECT id, customer_name, customer_email, customer_phone, allergies, preferences, gender_preference, notes, tags, created_at, updated_at
                 FROM {$wpdb->prefix}yatoon_clients
                 WHERE customer_email = %s
                 ORDER BY updated_at DESC
                 LIMIT 1",
                $email
            ), ARRAY_A );
            if ( $client ) {
                $client_data = array();
                foreach ( $client as $key => $value ) {
                    $client_data[] = array(
                        'name'  => ucwords( str_replace( '_', ' ', $key ) ),
                        'value' => (string) $value,
                    );
                }
                $data[] = array(
                    'group_id'    => 'yatoon-client-profile',
                    'group_label' => __( 'Yatoon client profile', 'yatoon-booking-system' ),
                    'item_id'     => 'client-' . absint( $client['id'] ),
                    'data'        => $client_data,
                );
            }
        }

        return array(
            'data' => $data,
            'done' => count( $bookings ) < $per_page,
        );
    }


    /** Scrub directly email-linked copies without changing amounts or entitlements. */
    public static function erase_related_records( $email ) {
        global $wpdb;
        $removed = 0;
        $rules = array(
            'yatoon_customer_packages' => array( 'customer_name' => '', 'customer_email' => '', 'customer_phone' => '', 'notes' => '' ),
            'yatoon_customer_memberships' => array( 'customer_name' => '', 'customer_email' => '', 'customer_phone' => '', 'notes' => '' ),
            'yatoon_package_redemptions' => array( 'customer_name' => '', 'customer_email' => '', 'customer_phone' => '' ),
            'yatoon_orders' => array( 'customer_name' => '', 'customer_email' => '', 'customer_phone' => '' ),
            'yatoon_recurring' => array( 'customer_name' => '', 'customer_email' => '', 'customer_phone' => '' ),
            'yatoon_group_attendees' => array( 'customer_name' => '', 'customer_email' => '', 'customer_phone' => '', 'notes' => '', 'manage_token' => null ),
            'yatoon_walkins' => array( 'customer_name' => '', 'customer_email' => '', 'customer_phone' => '', 'note' => '', 'public_token' => '' ),
            'yatoon_waitlist' => array( 'customer_name' => '', 'customer_email' => '', 'customer_phone' => '', 'notes' => '', 'claim_token' => null ),
            'yatoon_reviews' => array( 'customer_name' => '', 'customer_email' => '', 'review_text' => '', 'token' => null ),
            'yatoon_change_requests' => array( 'customer_name' => '', 'customer_email' => '', 'customer_phone' => '', 'old_data' => null, 'requested_data' => null, 'error_message' => null ),
            'yatoon_loyalty_ledger' => array( 'customer_name' => '', 'customer_email' => '', 'customer_phone' => '', 'note' => '' ),
            'yatoon_broadcast_log' => array( 'customer_name' => '', 'customer_email' => '', 'customer_phone' => '' ),
            // Gift cards keep their code and balance; purchaser and recipient identities are removed.
            'yatoon_gift_cards|purchased_email' => array( 'purchased_by' => '', 'purchased_email' => '', 'message' => null ),
            'yatoon_gift_cards|recipient_email' => array( 'recipient_name' => '', 'recipient_email' => '', 'customer_phone' => '', 'customer_phone_e164' => null, 'client_id' => 0, 'message' => null ),
        );
        foreach ( $rules as $rule => $changes ) {
            $parts = explode( '|', $rule );
            $suffix = $parts[0];
            $match = $parts[1] ?? 'customer_email';
            $table = $wpdb->prefix . $suffix;
            $exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
            if ( $wpdb->last_error ) { return new WP_Error( 'privacy_read_failed', __( 'Related personal data could not be checked. Please retry.', 'yatoon-booking-system' ) ); }
            if ( $exists !== $table ) { continue; }
            $schema = $wpdb->get_results( "SHOW COLUMNS FROM {$table}", OBJECT_K );
            if ( $wpdb->last_error || ! $schema ) { return new WP_Error( 'privacy_read_failed', __( 'Related personal data could not be checked. Please retry.', 'yatoon-booking-system' ) ); }
            if ( ! isset( $schema[ $match ] ) ) { continue; }
            $changes = array_intersect_key( $changes, $schema );
            foreach ( $changes as $field => $value ) {
                if ( null === $value && 'NO' === $schema[ $field ]->Null ) {
                    // Some legacy schemas require a unique, non-null review token. Revoke it.
                    if ( false !== strpos( $field, 'token' ) ) {
                        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE `{$match}`=%s", $email ) );
                        if ( $wpdb->last_error ) { return new WP_Error('privacy_read_failed', __( 'Related personal data could not be checked. Please retry.', 'yatoon-booking-system' )); }
                        foreach ( (array) $ids as $id ) {
                            if ( false === yatoon_db_update($table,array($field=>bin2hex(random_bytes(32))),array('id'=>$id,$match=>$email)) ) { return new WP_Error('privacy_related_failed', __( 'Related personal data could not be removed. Please retry.', 'yatoon-booking-system' )); }
                        }
                        unset($changes[$field]);
                    } else { $changes[ $field ] = ''; }
                }
            }
            $changed = yatoon_db_update( $table, $changes, array( $match => $email ) );
            if ( false === $changed ) {
                return new WP_Error( 'privacy_related_failed', __( 'Related personal data could not be removed. Please retry.', 'yatoon-booking-system' ) );
            }
            $removed += (int) $changed;
        }
        // Look history (staff notes and photo links) belongs to the client profile removed below.
        $looks = $wpdb->prefix . 'yatoon_client_looks';
        if ( $looks === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $looks ) ) ) ) {
            $client_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_clients WHERE customer_email=%s", $email ) );
            if ( $wpdb->last_error ) { return new WP_Error( 'privacy_read_failed', __( 'Related personal data could not be checked. Please retry.', 'yatoon-booking-system' ) ); }
            foreach ( (array) $client_ids as $client_id ) {
                $deleted = yatoon_db_delete( $looks, array( 'client_id' => absint( $client_id ) ), array( '%d' ) );
                if ( false === $deleted ) { return new WP_Error( 'privacy_related_failed', __( 'Related personal data could not be removed. Please retry.', 'yatoon-booking-system' ) ); }
                $removed += (int) $deleted;
            }
        } elseif ( $wpdb->last_error ) {
            return new WP_Error( 'privacy_read_failed', __( 'Related personal data could not be checked. Please retry.', 'yatoon-booking-system' ) );
        }
        return $removed;
    }

    /**
     * 4.11.0: tell listeners a client profile is about to be erased, while the
     * row still exists. Card on file listens here to remove the stored card at
     * Stripe or Square; before this, the hook it listened to was never fired,
     * so an erased customer's card stayed chargeable at the processor.
     */
    private static function announce_client_erasure( $email ) {
        global $wpdb;
        $client_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_clients WHERE customer_email=%s", $email ) );
        $notes = array();
        foreach ( (array) $client_ids as $client_id ) {
            do_action( 'yatoon_client_erased', absint( $client_id ) );
            // 4.11.0-r17: a stored card has to be removed at the payment
            // processor. A WP_Error means it could not even be recorded for
            // removal, so the erasure must wait; a string is a note for the
            // person who asked (the removal is queued and retried).
            $outcome = apply_filters( 'yatoon_client_erasure_outcome', null, absint( $client_id ) );
            if ( is_wp_error( $outcome ) ) { return $outcome; }
            if ( is_string( $outcome ) && '' !== $outcome ) { $notes[] = $outcome; }
        }
        return $notes;
    }

    public static function erase_personal_data( $email_address, $page = 1 ) {
        static $expanding_merges = false;
        if ( ! $expanding_merges && class_exists('YATOON_Client_Merge') ) {
            $emails = YATOON_Client_Merge::related_emails( sanitize_email($email_address) );
            if ( count($emails) > 1 ) {
                $expanding_merges = true;
                $result = array('items_removed'=>false,'items_retained'=>false,'messages'=>array(),'done'=>true);
                try {
                    foreach ($emails as $merge_email) {
                        $item=self::erase_personal_data($merge_email,$page);
                        $result['items_removed']=$result['items_removed']||$item['items_removed'];
                        $result['items_retained']=$result['items_retained']||$item['items_retained'];
                        $result['messages']=array_merge($result['messages'],$item['messages']);
                        $result['done']=$result['done']&&$item['done'];
                    }
                } finally {
                    $expanding_merges=false;
                }
                // Keep the alias graph and target profile until every alias has finished.
                // Otherwise a failed second alias would be unreachable on the next privacy page.
                if ( $result['done'] ) {
                    global $wpdb;
                    $lock = YATOON_Release_Safety::begin_privacy_change();
                    if ( is_wp_error( $lock ) ) { $result['done']=false; $result['items_retained']=true; $result['messages'][]=$lock->get_error_message(); }
                    else {
                        try {
                            $transaction = false !== $wpdb->query('START TRANSACTION');
                            if ( ! $transaction ) { $result['done']=false; $result['items_retained']=true; }
                            foreach ( $transaction ? $emails : array() as $merge_email ) {
                                $erased=YATOON_Client_Merge::erase_email($merge_email);
                                if ( ! is_wp_error($erased) ) {
                                    $announced = self::announce_client_erasure( $merge_email );
                                    if ( is_wp_error( $announced ) ) { $erased = $announced; }
                                    else { $result['messages'] = array_merge( $result['messages'], $announced ); }
                                }
                                if ( is_wp_error($erased) || false === yatoon_db_delete($wpdb->prefix.'yatoon_clients',array('customer_email'=>$merge_email)) ) {
                                    $result['done']=false; $result['items_retained']=true;
                                    $result['messages'][]=is_wp_error($erased)?$erased->get_error_message():__( 'The customer profile could not be removed. Please retry.', 'yatoon-booking-system' );
                                    break;
                                }
                            }
                            if ( $transaction ) {
                                if ( ! $result['done'] || false === $wpdb->query('COMMIT') ) { $wpdb->query('ROLLBACK'); $result['done']=false; $result['items_retained']=true; }
                            }
                        } finally { YATOON_Reliability::unlock($lock); }
                    }
                }
                return $result;
            }
        }

        global $wpdb;
        $email = sanitize_email( $email_address );
        if ( ! $email ) {
            return array(
                'items_removed'  => false,
                'items_retained' => false,
                'messages'       => array( __( 'A valid email address is required.', 'yatoon-booking-system' ) ),
                'done'           => true,
            );
        }

        $privacy_lock = YATOON_Release_Safety::begin_privacy_change();
        if ( is_wp_error( $privacy_lock ) ) {
            return array( 'items_removed' => false, 'items_retained' => true, 'messages' => array( $privacy_lock->get_error_message() ), 'done' => false );
        }
        $remote_retained = YATOON_Remote_Bookings::erase_local_identity( $email );
        if ( is_wp_error( $remote_retained ) ) {
            YATOON_Reliability::unlock( $privacy_lock );
            return array( 'items_removed' => false, 'items_retained' => true, 'messages' => array( $remote_retained->get_error_message() ), 'done' => false );
        }
        if ( class_exists( 'YATOON_Loyalty_Square' ) ) {
            $loyalty_erased = YATOON_Loyalty_Square::erase( $email, true );
            if ( is_wp_error( $loyalty_erased ) ) {
                YATOON_Reliability::unlock( $privacy_lock );
                return array( 'items_removed' => false, 'items_retained' => true, 'messages' => array( $loyalty_erased->get_error_message() ), 'done' => false );
            }
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}yatoon_bookings WHERE customer_email=%s ORDER BY id LIMIT 100", $email
        ) );
        $failed = $wpdb->last_error ? new WP_Error( 'privacy_read_failed', __( 'Personal data could not be read. Please retry.', 'yatoon-booking-system' ) ) : null;
        $updated = 0;
        $related_removed = 0;
        foreach ( (array) $rows as $row ) {
            if ( $failed ) { break; }
            $result = self::erase_booking_row( $row );
            if ( is_wp_error( $result ) ) { $failed = $result; break; }
            ++$updated;
        }
        if ( ! $failed ) {
            $related = self::erase_related_records( $email );
            if ( is_wp_error( $related ) ) { $failed = $related; }
            else { $related_removed = (int) $related; }
        }
        $remaining = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_bookings WHERE customer_email=%s", $email ) );
        if ( $wpdb->last_error ) { $failed = new WP_Error( 'privacy_read_failed', __( 'Personal data could not be checked. Please retry.', 'yatoon-booking-system' ) ); }
        $deleted = 0;
        $card_notes = array();
        if ( ! $failed && ! $remaining && ! $expanding_merges ) {
            $merge_erased = YATOON_Client_Merge::erase_email($email);
            if ( is_wp_error($merge_erased) ) { $failed=$merge_erased; }
            else {
                $announced = self::announce_client_erasure( $email );
                if ( is_wp_error( $announced ) ) { $failed = $announced; }
                else {
                    $card_notes = $announced;
                    $deleted = yatoon_db_delete( $wpdb->prefix . 'yatoon_clients', array( 'customer_email' => $email ), array( '%s' ) );
                    if ( false === $deleted ) { $failed = new WP_Error( 'privacy_write_failed', __( 'The customer profile could not be removed. Please retry.', 'yatoon-booking-system' ) ); }
                }
            }
        }
        if ( $failed ) {
            YATOON_Reliability::unlock( $privacy_lock );
            return array( 'items_removed' => (bool) $updated, 'items_retained' => true, 'messages' => array( $failed->get_error_message() ), 'done' => false );
        }

        YATOON_Reliability::unlock( $privacy_lock );
        return array(
            'items_removed'  => (bool) ( $updated || $deleted || $related_removed ),
            'items_retained' => (bool) ( $updated || $remote_retained || $related_removed || $card_notes ),
            'messages'       => array_merge( $remote_retained
                ? array( __( 'Local identifiers were removed. A pending Square operation retains its original provider request until reconciliation; recovered local records remain anonymized.', 'yatoon-booking-system' ) )
                : ($updated || $related_removed
                ? array( __( 'Contact details, signatures, guest labels, form responses and private links were removed. Appointment and financial records remain for business reporting; connected providers and external backups must be handled separately.', 'yatoon-booking-system' ) )
                : array()), $card_notes ),
            'done'           => ! $remaining,
        );
    }
}
