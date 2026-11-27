<?php
/**
 * Client record, loyalty wallet and profile updates.
 *
 * Extracted from class-yatoon-customer-portal.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Portal_Wallet {
    /** Premium classes are optional in Free builds and disabled subscriptions. */
    private function square_controls_loyalty() {
        return class_exists( 'YATOON_Loyalty' ) && 'square' === YATOON_Loyalty::points_source() && 'native' === get_option( 'yatoon_loyalty_square_mode', 'native' );
    }

    /* ═══════════════════════════════════════════════════════════════
       AJAX: GET BOOKINGS + SPENDING
    ═══════════════════════════════════════════════════════════════ */

    private function wallet_table_exists( $table ) {
        global $wpdb;
        return (string) yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === (string) $table;
    }

    private function get_portal_client( array $customer ) {
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_clients';
        if ( ! $this->wallet_table_exists( $table ) ) {
            return null;
        }
        list( $where, $args ) = $this->local_customer_identity_clause( $customer, 'customer_email', 'customer_phone' );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and identity clause use only fixed internal column expressions.
        $rows = yatoon_db_get_results( $this->prepare_local_customer_identity_query( "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC", $args ) );
        foreach ( (array) $rows as $row ) {
            if ( $this->local_customer_row_matches( $row, $customer ) ) {
                return $row;
            }
        }
        return null;
    }

    /** Build the portal wallet only from records belonging to the verified customer. */
    private function get_wallet_payload( array $customer ) {
        global $wpdb;
        $identity = $this->authorized_customer_identity( $customer );
        $email = strtolower( $identity['email'] );
        $phone = $this->normalize_phone( $customer['phone'] ?? '' );
        $matches = function ( $row ) use ( $customer ) {
            return $this->local_customer_row_matches( $row, $customer );
        };

        $wallet = array(
            'gift_cards'      => array( 'enabled' => false, 'balance' => YATOON_Tax::format_money( 0 ), 'count' => 0, 'items' => array() ),
            'packages'        => array( 'enabled' => false, 'remaining' => 0, 'items' => array(), 'history' => array() ),
            'membership'      => array( 'enabled' => false, 'items' => array(), 'history' => array() ),
            'loyalty'         => array( 'enabled' => get_option( 'yatoon_loyalty_enabled', '0' ) === '1', 'points' => 0, 'next_reward' => '', 'rewards' => array() ),
            'profile'         => array( 'name' => sanitize_text_field( $customer['name'] ?? '' ), 'email' => $email, 'phone' => sanitize_text_field( $customer['phone'] ?? '' ), 'preferences' => '' ),
            'balance_due'     => YATOON_Tax::format_money( 0 ),
            'payment_history' => array(),
        );

        $gift_table = $wpdb->prefix . 'yatoon_gift_cards';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ( $email && '1' === get_option( 'yatoon_gift_card_enabled', '1' ) && $this->wallet_table_exists( $gift_table ) ) {
            $cards = yatoon_db_get_results( $wpdb->prepare(
                "SELECT code,balance,status,expires_at FROM {$gift_table} WHERE (LOWER(recipient_email)=%s OR (recipient_email='' AND LOWER(purchased_email)=%s)) AND status='active' ORDER BY created_at DESC LIMIT 20",
                $email,
                $email
            ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $gift_balance = 0.0;
            foreach ( (array) $cards as $card ) {
                if ( ( $card->expires_at && $card->expires_at < current_time( 'Y-m-d' ) ) || (float) $card->balance <= 0 ) {
                    continue;
                }
                $gift_balance += max( 0, (float) $card->balance );
                $wallet['gift_cards']['items'][] = array(
                    'label'   => '•••• ' . substr( preg_replace( '/[^A-Z0-9]/i', '', (string) $card->code ), -4 ),
                    'balance' => YATOON_Tax::format_money( (float) $card->balance ),
                    'expires' => $card->expires_at ? mysql2date( get_option( 'date_format' ), $card->expires_at ) : '',
                );
            }
            $wallet['gift_cards']['enabled'] = ! empty( $wallet['gift_cards']['items'] );
            $wallet['gift_cards']['count']   = count( $wallet['gift_cards']['items'] );
            $wallet['gift_cards']['balance'] = YATOON_Tax::format_money( $gift_balance );
        }

        $package_table = $wpdb->prefix . 'yatoon_customer_packages';
        if ( $this->wallet_table_exists( $package_table ) ) {
            $wallet['packages']['enabled'] = true;
            list( $where, $args ) = $this->local_customer_identity_clause( $customer, 'cp.customer_email', 'cp.customer_phone' );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and identity clause use only fixed internal column expressions.
            $rows = yatoon_db_get_results( $this->prepare_local_customer_identity_query( "SELECT cp.*,p.name AS item_name FROM {$package_table} cp LEFT JOIN {$wpdb->prefix}yatoon_packages p ON p.id=cp.package_id WHERE {$where} ORDER BY cp.id DESC", $args ) );
            foreach ( (array) $rows as $row ) {
                if ( ! $matches( $row ) ) {
                    continue;
                }
                $remaining = max( 0, (int) $row->remaining_visits );
                $item = array( 'name' => $row->item_name ?: __( 'Service package', 'yatoon-booking-system' ), 'remaining' => $remaining, 'total' => max( 0, (int) $row->purchased_visits ), 'status' => sanitize_key( $row->status ), 'purchased' => $row->created_at ? mysql2date( get_option( 'date_format' ), $row->created_at ) : '', 'expires' => $row->expires_at ? mysql2date( get_option( 'date_format' ), $row->expires_at ) : '' );
                $wallet['packages']['history'][] = $item;
                if ( $row->status === 'active' && $remaining > 0 ) {
                    $wallet['packages']['remaining'] += $remaining;
                    $wallet['packages']['items'][] = $item;
                }
            }
        }

        $membership_table = $wpdb->prefix . 'yatoon_customer_memberships';
        if ( $this->wallet_table_exists( $membership_table ) ) {
            $wallet['membership']['enabled'] = true;
            list( $where, $args ) = $this->local_customer_identity_clause( $customer, 'cm.customer_email', 'cm.customer_phone' );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and identity clause use only fixed internal column expressions.
            $rows = yatoon_db_get_results( $this->prepare_local_customer_identity_query( "SELECT cm.*,m.name AS item_name FROM {$membership_table} cm LEFT JOIN {$wpdb->prefix}yatoon_memberships m ON m.id=cm.membership_id WHERE {$where} ORDER BY cm.id DESC", $args ) );
            foreach ( (array) $rows as $row ) {
                if ( ! $matches( $row ) ) {
                    continue;
                }
                $item = array( 'name' => $row->item_name ?: __( 'Membership', 'yatoon-booking-system' ), 'status' => sanitize_key( $row->status ), 'started' => $row->starts_at ? mysql2date( get_option( 'date_format' ), $row->starts_at ) : '', 'expires' => $row->expires_at ? mysql2date( get_option( 'date_format' ), $row->expires_at ) : '' );
                $wallet['membership']['history'][] = $item;
                if ( $row->status === 'active' ) {
                    $wallet['membership']['items'][] = $item;
                }
            }
        }

        $clients_table = $wpdb->prefix . 'yatoon_clients';
        if ( $wallet['loyalty']['enabled'] && $this->wallet_table_exists( $clients_table ) ) {
            list( $where, $args ) = $this->local_customer_identity_clause( $customer, 'customer_email', 'customer_phone' );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and identity clause use only fixed internal column expressions.
            $clients = yatoon_db_get_results( $this->prepare_local_customer_identity_query( "SELECT customer_name,customer_email,customer_phone,preferences,loyalty_points FROM {$clients_table} WHERE {$where} ORDER BY id DESC", $args ) );
            foreach ( (array) $clients as $client ) {
                if ( $matches( $client ) ) {
                    $wallet['loyalty']['points'] = max( 0, (int) $client->loyalty_points );
                    $wallet['profile']['name'] = sanitize_text_field( $client->customer_name ?: $wallet['profile']['name'] );
                    $wallet['profile']['preferences'] = sanitize_textarea_field( $client->preferences ?? '' );
                    break;
                }
            }
            $rewards_table = $wpdb->prefix . 'yatoon_loyalty_rewards';
            if ( $this->wallet_table_exists( $rewards_table ) ) {
                $rewards = yatoon_db_get_results( "SELECT id,name,points_required,discount_type,discount_value FROM {$rewards_table} WHERE is_enabled=1 ORDER BY points_required ASC LIMIT 30" );
                foreach ( (array) $rewards as $reward ) {
                    $eligible = $wallet['loyalty']['points'] >= (int) $reward->points_required;
                    $wallet['loyalty']['rewards'][] = array( 'id' => (int) $reward->id, 'name' => sanitize_text_field( $reward->name ), 'points' => (int) $reward->points_required, 'eligible' => $eligible, 'value' => $reward->discount_type === 'percent' ? rtrim( rtrim( number_format( (float) $reward->discount_value, 2 ), '0' ), '.' ) . '%' : YATOON_Tax::format_money( (float) $reward->discount_value ) );
                    if ( ! $eligible && $wallet['loyalty']['next_reward'] === '' ) {
                        $wallet['loyalty']['next_reward'] = sprintf( /* translators: %1$s is the reward name and %2$d is the points threshold. */ __( '%1$s at %2$d points', 'yatoon-booking-system' ), $reward->name, $reward->points_required );
                    }
                }
            }
        }

        $booking_table = $wpdb->prefix . 'yatoon_bookings';
        if ( $this->wallet_table_exists( $booking_table ) ) {
            list( $where, $args ) = $this->local_customer_identity_clause( $customer, 'customer_email', 'customer_phone' );
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and identity clause use only fixed internal column expressions.
            $rows = yatoon_db_get_results( $this->prepare_local_customer_identity_query( "SELECT * FROM {$booking_table} WHERE {$where} ORDER BY start_time DESC, id DESC", $args ) );
            $due = 0.0;
            foreach ( (array) $rows as $row ) {
                if ( ! $matches( $row ) ) {
                    continue;
                }
                $status = strtolower( (string) $row->status );
                if ( in_array( $status, array( 'cancelled','canceled','cancelled_by_customer','cancelled_by_seller','declined' ), true ) ) {
                    continue;
                }
                $payment = sanitize_key( (string) $row->payment_status );
                $amount = YATOON_Booking_Payment_History::amount_due( $row );
                $is_future = mysql2date( 'U', $row->start_time, false ) >= current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested -- display-only relative/label time, consistently paired with values stored via the same current_time()/current_time('mysql') site-local convention elsewhere in this codebase; not a stored or cross-system-compared booking time.
                if ( $is_future && in_array( $payment, array( '', 'unpaid', 'pending', 'deposit_required', 'deposit_paid', 'gift_pending' ), true ) ) {
                    $due += $amount;
                }
                if ( count( $wallet['payment_history'] ) < 10 && ! in_array( $payment, array( '', 'unpaid', 'pending' ), true ) ) {
                    $wallet['payment_history'][] = array( 'date' => mysql2date( get_option( 'date_format' ), $row->start_time ), 'amount' => YATOON_Tax::format_money( $amount ), 'status' => ucwords( str_replace( '_', ' ', $payment ) ) );
                }
            }
            $wallet['balance_due'] = YATOON_Tax::format_money( $due );
        }

        if ( $this->square_controls_loyalty() ) {
            $wallet['loyalty']['rewards'] = array();
            $wallet['loyalty']['next_reward'] = __( 'Check and redeem current rewards in Square POS. Points shown here are the latest Yatoon copy.', 'yatoon-booking-system' );
        }
        // 4.11.0: the customer's saved technician gender preference, shown on the profile tab.
        if ( YATOON_Gender_Preference::enabled() ) {
            $gp_client = $this->get_portal_client( $customer );
            $wallet['profile']['gender'] = array(
                'value'   => $gp_client ? YATOON_Gender_Preference::client_value( $gp_client->gender_preference ?? 'any' ) : 'any',
                'label'   => sprintf( /* translators: %s: singular staff title, for example nail technician. */ __( 'Preferred %s gender', 'yatoon-booking-system' ), YATOON_Staff_Terminology::config()['singular'] ),
                'help'    => __( 'Used automatically when you book while signed in. You can still change it for any booking.', 'yatoon-booking-system' ),
                'options' => array(
                    'any'    => __( 'No preference', 'yatoon-booking-system' ),
                    'female' => __( 'Female only', 'yatoon-booking-system' ),
                    'male'   => __( 'Male only', 'yatoon-booking-system' ),
                ),
            );
        }
        return $wallet;
    }

    /** The signed-in customer's saved gender preference, or "any" (also when the shop has the option off). */
    public function current_gender_preference() {
        if ( ! YATOON_Gender_Preference::enabled() ) { return 'any'; }
        $customer = $this->get_customer_session();
        if ( ! $customer || ! empty( $customer['needs_profile_completion'] ) ) { return 'any'; }
        $client = $this->get_portal_client( (array) $customer );
        return $client ? YATOON_Gender_Preference::client_value( $client->gender_preference ?? 'any' ) : 'any';
    }

    public function handle_update_profile() {
        check_ajax_referer( 'yatoon_portal_nonce', 'nonce' );
        $customer = $this->get_customer_session();
        if ( ! $customer ) {
            wp_send_json_error( array( 'code' => 'not_logged_in' ) );
        }
        if ( ! empty( $customer['needs_profile_completion'] ) ) { wp_send_json_error( array( 'code' => 'profile_required', 'customer' => $customer ) ); }

        $name = sanitize_text_field( wp_unslash( $_POST['name'] ?? '' ) );
        $preferences = sanitize_textarea_field( wp_unslash( $_POST['preferences'] ?? '' ) );
        if ( $name === '' || strlen( $name ) > 240 ) {
            wp_send_json_error( array( 'message' => __( 'Please enter a valid name.', 'yatoon-booking-system' ) ) );
        }
        if ( strlen( $preferences ) > 2000 ) {
            wp_send_json_error( array( 'message' => __( 'Preferences must be 1,000 characters or fewer.', 'yatoon-booking-system' ) ) );
        }

        $gender = null;
        if ( isset( $_POST['gender_preference'] ) && YATOON_Gender_Preference::enabled() ) {
            $gender = YATOON_Gender_Preference::normalize( wp_unslash( $_POST['gender_preference'] ) );
            if ( null === $gender ) {
                wp_send_json_error( array( 'message' => YATOON_Gender_Preference::review_message() ) );
            }
        }

        global $wpdb;
        $client = $this->get_portal_client( $customer );
        $saved = false;
        if ( $client ) {
            $fields  = array( 'customer_name' => $name, 'preferences' => $preferences );
            $formats = array( '%s', '%s' );
            if ( null !== $gender ) { $fields['gender_preference'] = $gender; $formats[] = '%s'; }
            $saved = yatoon_db_update( $wpdb->prefix . 'yatoon_clients', $fields, array( 'id' => (int) $client->id ), $formats, array( '%d' ) ) !== false;
        } elseif ( $this->wallet_table_exists( $wpdb->prefix . 'yatoon_clients' ) ) {
            $fields  = array( 'customer_name' => $name, 'customer_email' => sanitize_email( $customer['email'] ?? '' ), 'customer_phone' => sanitize_text_field( $customer['phone'] ?? '' ), 'preferences' => $preferences );
            $formats = array( '%s', '%s', '%s', '%s' );
            if ( null !== $gender ) { $fields['gender_preference'] = $gender; $formats[] = '%s'; }
            $saved = (bool) yatoon_db_insert( $wpdb->prefix . 'yatoon_clients', $fields, $formats );
        }
        if ( ! $saved ) {
            wp_send_json_error( array( 'message' => __( 'Profile could not be saved. Please try again.', 'yatoon-booking-system' ) ) );
        }
        $customer['name'] = $name;
        $this->set_customer_session( $customer );
        wp_send_json_success( array( 'message' => __( 'Profile saved.', 'yatoon-booking-system' ), 'customer' => $customer ) );
    }

    public function handle_redeem_reward() {
        check_ajax_referer( 'yatoon_portal_nonce', 'nonce' );
        $customer = $this->get_customer_session();
        if ( ! $customer ) {
            wp_send_json_error( array( 'code' => 'not_logged_in' ) );
        }
        if ( get_option( 'yatoon_loyalty_enabled', '0' ) !== '1' ) {
            wp_send_json_error( array( 'message' => __( 'Rewards are not enabled.', 'yatoon-booking-system' ) ) );
        }
        if ( class_exists( 'YATOON_Loyalty_Outbound' ) ) {
            $privacy = YATOON_Reliability::lock( 'backup-privacy' );
            if ( is_wp_error( $privacy ) ) {
                wp_send_json_error( array( 'message' => $privacy->get_error_message() ) );
            }
            $balances = YATOON_Reliability::lock( 'loyalty-balances' );
            if ( is_wp_error( $balances ) ) {
                YATOON_Reliability::unlock( $privacy );
                wp_send_json_error( array( 'message' => $balances->get_error_message() ) );
            }
            if ( YATOON_Loyalty_Outbound::has_pending() ) {
                wp_send_json_error( array( 'message' => __( 'A Square points update is still being completed. Please wait before redeeming a reward.', 'yatoon-booking-system' ) ) );
            }
        }
        if ( $this->square_controls_loyalty() ) {
            wp_send_json_error( array( 'message' => __( 'Redeem Square Loyalty rewards in Square POS. Local reward deductions are disabled while Square controls the balance.', 'yatoon-booking-system' ) ) );
        }

        $reward_id = absint( $_POST['reward_id'] ?? 0 );
        global $wpdb;
        $client = $this->get_portal_client( $customer );
        $rewards_table = $wpdb->prefix . 'yatoon_loyalty_rewards';
        $ledger_table  = $wpdb->prefix . 'yatoon_loyalty_ledger';
        if ( ! $client || ! $this->wallet_table_exists( $rewards_table ) || ! $this->wallet_table_exists( $ledger_table ) ) {
            wp_send_json_error( array( 'message' => __( 'Reward account not found.', 'yatoon-booking-system' ) ) );
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        }
        $reward = yatoon_db_get_row( $wpdb->prepare( "SELECT * FROM {$rewards_table} WHERE id=%d AND is_enabled=1 LIMIT 1", $reward_id ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( ! $reward ) {
            wp_send_json_error( array( 'message' => __( 'Reward not found.', 'yatoon-booking-system' ) ) );
        }

        // 4.6.2: session_id() -> the client id this redemption debits. The
        // session id was only ever a stand-in for "this customer", and it was
        // a poor one: it changed whenever the session cookie was dropped,
        // which let a determined double-submit slip through. The client id is
        // stable and already resolved above.
        $rate_key = 'yatoon_portal_reward_' . md5( (int) $client->id . '|' . $reward_id );
        if ( get_transient( $rate_key ) ) {
            wp_send_json_error( array( 'message' => __( 'Please wait a moment before trying again.', 'yatoon-booking-system' ) ) );
        }
        set_transient( $rate_key, 1, 5 );

        $points = max( 0, (int) $reward->points_required );
        $updated = yatoon_db_query( $wpdb->prepare(
            "UPDATE {$wpdb->prefix}yatoon_clients SET loyalty_points=loyalty_points-%d WHERE id=%d AND loyalty_points>=%d",
            $points,
            (int) $client->id,
            $points
        ) );
        if ( (int) $updated !== 1 ) {
            wp_send_json_error( array( 'message' => __( 'Not enough points for this reward.', 'yatoon-booking-system' ) ) );
        }

        $claim = 'YR-' . strtoupper( wp_generate_password( 8, false, false ) );
        $inserted = yatoon_db_insert( $ledger_table, array(
            'client_id' => (int) $client->id, 'customer_name' => $client->customer_name, 'customer_email' => $client->customer_email,
            'customer_phone' => $client->customer_phone, 'points_change' => -$points, 'reason' => 'redeemed', 'reward_id' => $reward_id,
            'note' => sprintf( 'Customer portal claim %s: %s', $claim, $reward->name ), 'created_at' => current_time( 'mysql' ),
        ), array( '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s' ) );
        if ( ! $inserted ) {
            yatoon_db_query( $wpdb->prepare( "UPDATE {$wpdb->prefix}yatoon_clients SET loyalty_points=loyalty_points+%d WHERE id=%d", $points, (int) $client->id ) );
            wp_send_json_error( array( 'message' => __( 'The reward could not be redeemed. Your points were restored.', 'yatoon-booking-system' ) ) );
        }

        wp_send_json_success( array( 'message' => __( 'Reward redeemed. Show the claim reference at checkout.', 'yatoon-booking-system' ), 'claim' => $claim, 'new_balance' => max( 0, (int) $client->loyalty_points - $points ) ) );
    }
}
