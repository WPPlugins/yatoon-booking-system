<?php
/**
 * Staff login, PIN handling, sessions and permission checks.
 *
 * Extracted from class-yatoon-staff-portal.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Staff_Session {

    private static function normalize_permissions( $raw ) {
        if ( function_exists( 'yatoon_normalize_staff_portal_permissions' ) ) {
            return yatoon_normalize_staff_portal_permissions( $raw );
        }

        $allowed = array( 'view_schedule', 'view_all_schedules', 'update_status', 'create_booking', 'edit_booking', 'cancel_booking', 'view_clients', 'manage_clients', 'merge_clients', 'send_messages', 'checkout', 'use_loyalty_rewards', 'adjust_loyalty_points', 'request_time_off', 'approve_time_off', 'override_availability' );
        $parts   = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
        $clean   = array( 'view_schedule' );
        foreach ( $parts as $part ) {
            $key = sanitize_key( trim( (string) $part ) );
            if ( in_array( $key, $allowed, true ) ) {
                $clean[] = $key;
            }
        }
        return implode( ',', array_values( array_unique( $clean ) ) );
    }

    private static function permissions_payload( $raw ) {
        $keys = explode( ',', self::normalize_permissions( $raw ) );
        return array(
            'view_schedule'      => true,
            'view_all_schedules' => in_array( 'view_all_schedules', $keys, true ),
            'update_status'      => in_array( 'update_status', $keys, true ),
            'create_booking'     => in_array( 'create_booking', $keys, true ),
            'edit_booking'       => in_array( 'edit_booking', $keys, true ),
            'cancel_booking'     => in_array( 'cancel_booking', $keys, true ),
            'view_clients'       => in_array( 'view_clients', $keys, true ) || in_array( 'manage_clients', $keys, true ) || in_array( 'send_messages', $keys, true ),
            'manage_clients'     => in_array( 'manage_clients', $keys, true ),
            'merge_clients'      => in_array( 'merge_clients', $keys, true ),
            'send_messages'      => in_array( 'send_messages', $keys, true ),
            'checkout'           => in_array( 'checkout', $keys, true ),
            'use_loyalty_rewards' => in_array( 'use_loyalty_rewards', $keys, true ),
            'adjust_loyalty_points' => in_array( 'adjust_loyalty_points', $keys, true ),
            'request_time_off'   => in_array( 'request_time_off', $keys, true ),
            'approve_time_off'   => in_array( 'approve_time_off', $keys, true ),
            'override_availability' => in_array( 'override_availability', $keys, true ),
        );
    }

    /**
     * Fingerprint the calling client for session binding.
     *
     * Deliberately NOT the raw IP: salon staff move between the shop wifi and
     * mobile data mid-shift, and pinning to an IP would sign them out every
     * time. The user agent is stable across that and still means a stolen
     * token cannot simply be replayed from an attacker's own browser. Hashed
     * with an app salt so nothing identifying is stored.
     *
     * @since 4.5.0
     * @return string
     */
    private static function session_fingerprint() {
        $ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 255 ) : '';
        return hash_hmac( 'sha256', $ua, wp_salt( 'nonce' ) );
    }

    /**
     * Is the durable session table available?
     *
     * @since 4.7.0
     * @return bool
     */
    private static function sessions_table_ready() {
        global $wpdb;
        static $ready = array();
        $site_id = get_current_blog_id();
        if ( isset( $ready[ $site_id ] ) ) {
            return $ready[ $site_id ];
        }
        $table = $wpdb->prefix . 'yatoon_staff_sessions';
        $ready[ $site_id ] = ( $table === yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );
        return $ready[ $site_id ];
    }

    /**
     * Persist one session.
     *
     * 4.7.0: sessions used to live in transients, which a persistent object
     * cache running an LRU eviction policy may drop at any moment. In practice
     * that is a stylist being signed out mid-shift for no visible reason, with
     * nothing in any log and no way to reproduce it on demand. Sessions now go
     * to their own table; transients remain the fallback for a host where the
     * table could not be created.
     *
     * @since 4.7.0
     * @param string $token
     * @param array  $session staff_id / fingerprint / issued_at.
     * @return void
     */
    private static function session_put( $token, array $session ) {
        if ( ! self::sessions_table_ready() ) {
            set_transient( 'ysp_staff_session_' . md5( $token ), $session, self::SESSION_TTL );
            return;
        }
        global $wpdb;
        yatoon_db_replace(
            $wpdb->prefix . 'yatoon_staff_sessions',
            array(
                'token_hash'  => hash( 'sha256', $token ),
                'staff_id'    => (int) $session['staff_id'],
                'fingerprint' => (string) $session['fingerprint'],
                'issued_at'   => (int) $session['issued_at'],
                'expires_at'  => time() + self::SESSION_TTL,
            ),
            array( '%s', '%d', '%s', '%d', '%d' )
        );
    }

    /**
     * Read one session, falling back to a pre-4.7.0 transient.
     *
     * @since 4.7.0
     * @param string $token
     * @return array|int|false Session array, a legacy bare staff id, or false.
     */
    private static function session_get( $token ) {
        if ( self::sessions_table_ready() ) {
            global $wpdb;
            $row = yatoon_db_get_row( $wpdb->prepare(
                "SELECT staff_id, fingerprint, issued_at, expires_at
                 FROM {$wpdb->prefix}yatoon_staff_sessions WHERE token_hash = %s LIMIT 1",
                hash( 'sha256', $token )
            ) );
            if ( $row ) {
                if ( (int) $row->expires_at > 0 && (int) $row->expires_at < time() ) {
                    self::session_delete( $token );
                    return false;
                }
                return array(
                    'staff_id'    => (int) $row->staff_id,
                    'fingerprint' => (string) $row->fingerprint,
                    'issued_at'   => (int) $row->issued_at,
                );
            }
        }
        // Tokens minted before the upgrade stay in flight for up to 12 hours.
        // Signing the whole salon out to install a fix is not a fix.
        return get_transient( 'ysp_staff_session_' . md5( $token ) );
    }

    /**
     * Destroy one session in both stores.
     *
     * @since 4.7.0
     * @param string $token
     * @return void
     */
    private static function session_delete( $token ) {
        if ( self::sessions_table_ready() ) {
            global $wpdb;
            yatoon_db_delete(
                $wpdb->prefix . 'yatoon_staff_sessions',
                array( 'token_hash' => hash( 'sha256', $token ) ),
                array( '%s' )
            );
        }
        delete_transient( 'ysp_staff_session_' . md5( $token ) );
    }

    /**
     * Occasional sweep of expired rows. Not worth a cron entry of its own.
     *
     * @since 4.7.0
     * @return void
     */
    private static function sweep_expired_sessions() {
        if ( ! self::sessions_table_ready() || 1 !== wp_rand( 1, 50 ) ) {
            return;
        }
        global $wpdb;
        yatoon_db_query( $wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}yatoon_staff_sessions WHERE expires_at > 0 AND expires_at < %d",
            time() - DAY_IN_SECONDS
        ) );
    }

    private static function create_staff_session( $staff_id ) {
        $token = wp_generate_password( 32, false, false );
        self::session_put(
            $token,
            array(
                'staff_id'    => (int) $staff_id,
                'fingerprint' => self::session_fingerprint(),
                'issued_at'   => time(),
            )
        );
        self::sweep_expired_sessions();
        return $token;
    }

    /** Build the same session payload for PIN, Google, email, and SMS login. */
    public static function login_payload_for_staff( $staff_id ) {
        global $wpdb;
        $staff = yatoon_db_get_row( $wpdb->prepare(
            "SELECT id,name,portal_role,portal_permissions FROM {$wpdb->prefix}yatoon_staff WHERE id=%d AND is_active=1 LIMIT 1",
            absint( $staff_id )
        ) );
        if ( ! $staff ) {
            return new WP_Error( 'staff_not_available', __( 'This employee account is not available.', 'yatoon-booking-system' ) );
        }
        return array(
            'staff_id' => (int) $staff->id, 'name' => self::staff_display_name( $staff->name ),
            'portal_token' => self::create_staff_session( $staff->id ),
            'role' => $staff->portal_role ?: 'staff',
            'permissions' => self::permissions_payload( $staff->portal_permissions ?? '' ),
        );
    }

    public static function ajax_identity_handoff() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );
        $handoff = sanitize_text_field( wp_unslash( $_POST['handoff'] ?? '' ) );
        $staff_id = class_exists( 'YATOON_Google_Identity' ) ? YATOON_Google_Identity::exchange_staff_handoff( $handoff ) : 0;
        $payload = $staff_id ? self::login_payload_for_staff( $staff_id ) : new WP_Error( 'handoff_expired', __( 'Google sign-in expired. Please try again.', 'yatoon-booking-system' ) );
        if ( is_wp_error( $payload ) ) {
            wp_send_json_error( array( 'message' => $payload->get_error_message(), 'code' => $payload->get_error_code() . ( $staff_id ? '' : ':' . ( class_exists( 'YATOON_Google_Identity' ) && YATOON_Google_Identity::$handoff_failure ? YATOON_Google_Identity::$handoff_failure : 'empty' ) ) ) );
        }
        wp_send_json_success( $payload );
    }

    /**
     * Validate the caller's staff portal session.
     *
     * 4.4.3: this used to compare the token's staff id and stop there, so a
     * token stayed usable for its full 12 hours even after the admin
     * deactivated that staff member. Deactivating someone has to revoke their
     * access immediately -- that is the whole point of the switch. We now
     * confirm the account is still active on every request, and drop the
     * session the moment it is not.
     *
     * @param int $staff_id
     * @return bool
     */
    private static function validate_staff_session( $staff_id ) {
        $token = sanitize_text_field( wp_unslash( $_POST['portal_token'] ?? '' ) );
        if ( ! $token ) {
            return false;
        }

        $session       = self::session_get( $token );
        $staff_id      = (int) $staff_id;

        // 4.5.0 replaced bare-integer sessions with arrays (staff id +
        // fingerprint + issued_at), and kept accepting the old shape so an
        // in-place update would not sign the whole salon out mid-shift.
        //
        // 4.7.6 stops accepting it. A bare-integer session could only come
        // from a 4.4.x transient, and those carry SESSION_TTL (2 hours), so
        // none can still exist several releases later. What the branch did
        // still matter: it rebuilt the session with an empty fingerprint and
        // issued_at = now on every request, which meant such a token had no
        // binding AND no absolute lifetime -- it slid forever. Dead code that
        // weakens the model is worth deleting. A session in the wrong shape is
        // now simply not a session.
        if ( ! is_array( $session ) ) {
            if ( $session ) {
                self::session_delete( $token );
            }
            return false;
        }

        $saved_staff_id = (int) ( $session['staff_id'] ?? 0 );
        $issued_at      = (int) ( $session['issued_at'] ?? 0 );
        $fingerprint    = (string) ( $session['fingerprint'] ?? '' );

        // Absolute cap: sliding renewal must not make a session immortal.
        if ( $issued_at && ( time() - $issued_at ) > self::SESSION_ABSOLUTE_TTL ) {
            self::session_delete( $token );
            return false;
        }
        if ( $fingerprint && ! hash_equals( $fingerprint, self::session_fingerprint() ) ) {
            self::session_delete( $token );
            return false;
        }

        if ( ! $saved_staff_id || $saved_staff_id !== $staff_id ) {
            return false;
        }

        global $wpdb;
        $still_active = (int) yatoon_db_get_var( $wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE id = %d AND is_active = 1 LIMIT 1",
            $staff_id
        ) );
        if ( ! $still_active ) {
            self::session_delete( $token );
            return false;
        }

        // Sliding renewal: an in-use session keeps working, an idle one dies.
        self::session_put( $token, $session );

        return true;
    }

    /**
     * AJAX: end a staff portal session.
     *
     * 4.4.3: there was no logout at all -- a token issued on a shared salon
     * tablet stayed valid for 12 hours no matter what the user did. Signing
     * out now actually destroys the server-side session.
     *
     * @since 4.4.3
     * @return void
     */
    public static function ajax_logout() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $token = sanitize_text_field( wp_unslash( $_POST['portal_token'] ?? '' ) );
        if ( $token ) {
            self::session_delete( $token );
        }

        wp_send_json_success( array( 'message' => __( 'Signed out.', 'yatoon-booking-system' ) ) );
    }

    public static function authorize_staff_request( $permission = '' ) {
        $staff_id = absint( $_POST['staff_id'] ?? 0 );
        if ( ! $staff_id || ! self::validate_staff_session( $staff_id ) ) {
            return new WP_Error( 'yatoon_staff_session_expired', __( 'Your staff session has expired. Please sign in again.', 'yatoon-booking-system' ) );
        }
        if ( $permission && ! self::staff_has_permission( $staff_id, $permission ) ) {
            return new WP_Error( 'yatoon_staff_permission_denied', __( 'You do not have permission to perform this action.', 'yatoon-booking-system' ) );
        }
        return $staff_id;
    }

    /** Public permission boundary for loyalty actions tied to an appointment. */
    public static function authorize_booking_request( $booking_id, $permission = 'checkout' ) {
        $staff = self::authorize_staff_request( $permission );
        if ( is_wp_error( $staff ) ) {
            return $staff;
        }
        if ( ! $booking_id || ! self::staff_can_manage_booking( $staff, $booking_id, $permission ) ) {
            return new WP_Error( 'booking_permission', __( 'You do not have permission to manage this appointment.', 'yatoon-booking-system' ) );
        }
        return $staff;
    }

    private static function send_staff_auth_error( $permission = '' ) {
        $authorized = self::authorize_staff_request( $permission );
        if ( is_wp_error( $authorized ) ) {
            wp_send_json_error( array( 'message' => $authorized->get_error_message() ) );
        }
        return $authorized;
    }

    /** Public check used by other features (e.g. push notifications) for the posted portal_token. */
    public static function session_is_valid( $staff_id ) {
        return (bool) self::validate_staff_session( $staff_id );
    }

    private static function staff_has_permission( $staff_id, $permission ) {
        global $wpdb;
        $raw = yatoon_db_get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "SELECT portal_permissions FROM {$wpdb->prefix}yatoon_staff WHERE id = %d AND is_active = 1 LIMIT 1",
            $staff_id
        ) );
        $payload = self::permissions_payload( $raw );
        return ! empty( $payload[ $permission ] );
    }

    // -- AJAX: login -------------------------------------------------------

    public static function ajax_login() {
        check_ajax_referer( 'yatoon_staff_portal_nonce', 'nonce' );

        $ip              = self::get_ip();
        $device          = isset( $_POST['device_id'] ) ? sanitize_key( wp_unslash( $_POST['device_id'] ) ) : '';
        $device_key      = $device ? 'ysp_pin_device_' . md5( $device ) : '';
        $ip_key          = 'ysp_pin_ip_' . md5( $ip );
        // Site-wide backstop: device_id and IP are both attacker-controllable
        // (a script can mint a new device_id per request and rotate IPs), so a
        // distributed brute force could otherwise dodge the per-IP/per-device
        // locks entirely. This counter is deliberately NOT cleared on a
        // successful login (see below) so it can't be reset by piggybacking on
        // unrelated, legitimate staff logins elsewhere in the salon.
        $global_key      = 'ysp_pin_global_backstop';
        $ip_attempts     = self::login_attempt_payload( $ip_key );
        $dev_attempts    = $device_key ? self::login_attempt_payload( $device_key ) : array( 'count' => 0, 'locked_until' => 0 );
        $global_attempts = self::login_attempt_payload( $global_key );
        $now           = time();
        $locked_until  = max( (int) $ip_attempts['locked_until'], (int) $dev_attempts['locked_until'], (int) $global_attempts['locked_until'] );
        if ( $locked_until > $now ) {
            wp_send_json_error( array(
                'message'      => sprintf( /* translators: %d: number of minutes. */ _n( 'Too many incorrect PIN attempts. Try again in %d minute.', 'Too many incorrect PIN attempts. Try again in %d minutes.', max( 1, (int) ceil( ( $locked_until - $now ) / 60 ) ), 'yatoon-booking-system' ), max( 1, (int) ceil( ( $locked_until - $now ) / 60 ) ) ),
                'locked_until' => $locked_until,
            ) );
        }

        // Identity prompts do not consume a failed-PIN attempt, but every
        // request still has a bounded public budget.
        YATOON_Request_Guard::enforce( 'staff_pin_login', 30, 1 );
        $pin = isset( $_POST['pin'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['pin'] ) ) ) : '';
        $identifier = isset( $_POST['staff_identifier'] ) && is_string( $_POST['staff_identifier'] )
            ? mb_substr( trim( sanitize_text_field( wp_unslash( $_POST['staff_identifier'] ) ) ), 0, 255 ) : '';
        $pin_length = in_array( (int) get_option( 'yatoon_staff_pin_length', 6 ), array( 4, 6 ), true ) ? (int) get_option( 'yatoon_staff_pin_length', 6 ) : 6;
        if ( strlen( $pin ) !== $pin_length ) {
            wp_send_json_error( array( 'message' => __( 'Invalid PIN format.', 'yatoon-booking-system' ) ) );
        }

        global $wpdb;
        $has_lookup = self::ensure_pin_lookup_column();
        $table      = $wpdb->prefix . 'yatoon_staff';
        $lookup     = self::pin_lookup( $pin );
        $candidate  = null;

        // SECURITY (4.4.3): this used to SELECT every active staff row and run
        // wp_check_password() against each one. wp_check_password() is
        // deliberately slow (bcrypt), so a 50-person salon burned 2-5 seconds
        // of CPU per attempt -- on an unauthenticated endpoint. A few dozen
        // concurrent requests were enough to exhaust the PHP worker pool.
        //
        // The indexed keyed-hash lookup below turns that into ONE bcrypt
        // verification regardless of headcount.
        // 4.5.0: guarded on $has_lookup. The column used to be created here on
        // demand; it is now owned by yatoon_staff_pin_lookup_migration(). If a
        // site has not migrated yet the column does not exist and this query
        // would fail on an unknown column, so skip straight to the legacy
        // bounded-scan path below, which needs no new schema.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        if ( $has_lookup ) {
            $identity_where = '';
            $lookup_args = array( $lookup );
            if ( '' !== $identifier ) {
                $identity_where = ' AND (email = %s OR name = %s)';
                $lookup_args[] = $identifier;
                $lookup_args[] = $identifier;
            }
            $candidate = yatoon_db_get_row( $wpdb->prepare(
                "SELECT id, name, portal_pin, portal_role, portal_permissions
                   FROM {$table}
                  WHERE is_active = 1
                    AND portal_pin <> '' AND portal_pin IS NOT NULL
                    AND portal_pin_lookup = %s {$identity_where}
                  LIMIT 1",
                $lookup_args
            ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }

        // Legacy rows: PINs saved before 4.4.3 have no lookup value, and we
        // cannot backfill them because we only store the bcrypt hash. Those
        // staff still need to sign in, so fall back to a bounded scan of just
        // the un-migrated rows and backfill on success -- each staff member
        // pays this cost exactly once, and the slow path disappears as they
        // sign in. Large legacy teams identify themselves before one hash is
        // checked; no employee is excluded by an arbitrary first-25 window.
        if ( ! $candidate ) {
            $legacy_where = $has_lookup
                ? "AND ( portal_pin_lookup = '' OR portal_pin_lookup IS NULL )"
                : '';
            $legacy_args = array();
            $identity_where = '';
            if ( '' !== $identifier ) {
                $identity_where = ' AND (email = %s OR name = %s)';
                $legacy_args = array( $identifier, $identifier );
            }
            // Read one extra row to detect overflow, without an unbounded
            // password-hash scan. An ambiguous identity needs administrator help.
            $legacy_args[] = '' !== $identifier ? 2 : 26;
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- predicates are fixed literals; identity values are prepared.
            $legacy = yatoon_db_get_results( $wpdb->prepare(
                "SELECT id, name, portal_pin, portal_role, portal_permissions
                   FROM {$table}
                  WHERE is_active = 1
                    AND portal_pin <> '' AND portal_pin IS NOT NULL
                    {$legacy_where} {$identity_where}
                  ORDER BY id ASC
                  LIMIT %d",
                $legacy_args
            ) );
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( '' === $identifier && count( (array) $legacy ) > 25 ) {
                wp_send_json_error( array(
                    'message' => __( 'Enter your full staff name or work email, then enter your PIN again.', 'yatoon-booking-system' ),
                    'needs_identity' => true,
                ) );
            }
            if ( '' !== $identifier && 1 !== count( (array) $legacy ) ) {
                $legacy = array();
            }
            foreach ( (array) $legacy as $row ) {
                if ( wp_check_password( $pin, $row->portal_pin ) ) {
                    if ( $has_lookup ) {
                        yatoon_db_update(
                            $table,
                            array( 'portal_pin_lookup' => $lookup ),
                            array( 'id' => (int) $row->id ),
                            array( '%s' ),
                            array( '%d' )
                        );
                    }
                    $candidate = $row;
                    break;
                }
            }
        }

        if ( $candidate && wp_check_password( $pin, $candidate->portal_pin ) ) {
            delete_transient( $ip_key );
            delete_transient( $ip_key . '_lock' );
            YATOON_Request_Guard::reset_counter( $ip_key . '_count' );
            if ( $device_key ) {
                delete_transient( $device_key );
                delete_transient( $device_key . '_lock' );
                YATOON_Request_Guard::reset_counter( $device_key . '_count' );
            }
            // $global_key is intentionally left in place; see comment above.
            wp_send_json_success( self::login_payload_for_staff( $candidate->id ) );
        }

        $ip_attempts     = self::record_failed_login_attempt( $ip_key, $ip_attempts );
        $dev_attempts    = $device_key ? self::record_failed_login_attempt( $device_key, $dev_attempts ) : $dev_attempts;
        $global_attempts = self::record_failed_global_pin_attempt( $global_attempts );
        $count        = max( (int) $ip_attempts['count'], (int) $dev_attempts['count'] );
        $locked_until = max( (int) $ip_attempts['locked_until'], (int) $dev_attempts['locked_until'], (int) $global_attempts['locked_until'] );
        if ( $locked_until > $now ) {
            wp_send_json_error( array(
                'message'      => sprintf( /* translators: %d: number of minutes. */ _n( 'Too many incorrect PIN attempts. Try again in %d minute.', 'Too many incorrect PIN attempts. Try again in %d minutes.', max( 1, (int) ceil( ( $locked_until - $now ) / 60 ) ), 'yatoon-booking-system' ), max( 1, (int) ceil( ( $locked_until - $now ) / 60 ) ) ),
                'locked_until' => $locked_until,
            ) );
        }
        wp_send_json_error( array(
            'message'            => '' !== $identifier
                ? __( 'Incorrect PIN or staff details. Please try again, or ask your manager to check your staff profile.', 'yatoon-booking-system' )
                : __( 'Incorrect PIN. Please try again.', 'yatoon-booking-system' ),
            'remaining_attempts' => max( 0, 6 - $count ),
        ) );
    }

    // -- Helpers -----------------------------------------------------------

    private static function login_attempt_payload( $key ) {
        $legacy = get_transient( $key );
        return array(
            'count'        => max( YATOON_Request_Guard::counter_value( $key . '_count' ), is_array( $legacy ) ? (int) ( $legacy['count'] ?? 0 ) : 0 ),
            'locked_until' => max( (int) get_transient( $key . '_lock' ), is_array( $legacy ) ? (int) ( $legacy['locked_until'] ?? 0 ) : 0 ),
        );
    }

    private static function record_failed_login_attempt( $key, $payload ) {
        $count = YATOON_Request_Guard::consume_counter( $key . '_count', HOUR_IN_SECONDS );
        $lock_minutes = 0;
        if ( $count >= 12 ) {
            $lock_minutes = 60;
        } elseif ( $count >= 9 ) {
            $lock_minutes = 15;
        } elseif ( $count >= 6 ) {
            $lock_minutes = 5;
        }
        $payload = array(
            'count'        => $count,
            'locked_until' => $lock_minutes ? time() + ( $lock_minutes * MINUTE_IN_SECONDS ) : 0,
        );
        if ( $payload['locked_until'] ) {
            set_transient( $key . '_lock', $payload['locked_until'], HOUR_IN_SECONDS );
        }
        return $payload;
    }

    /**
     * Site-wide PIN brute-force backstop. Thresholds are deliberately much
     * higher than the per-IP/per-device ones so ordinary staff mistyping a
     * PIN a few times a day never trips it; it only engages against sustained,
     * distributed guessing across many IPs/devices. See ajax_login().
     */
    private static function record_failed_global_pin_attempt( $payload ) {
        $count = YATOON_Request_Guard::consume_counter( 'ysp_pin_global_backstop_count', HOUR_IN_SECONDS );
        $lock_minutes = 0;
        if ( $count >= 80 ) {
            $lock_minutes = 60;
        } elseif ( $count >= 40 ) {
            $lock_minutes = 15;
        }
        $payload = array(
            'count'        => $count,
            'locked_until' => $lock_minutes ? time() + ( $lock_minutes * MINUTE_IN_SECONDS ) : 0,
        );
        if ( $payload['locked_until'] ) {
            set_transient( 'ysp_pin_global_backstop_lock', $payload['locked_until'], HOUR_IN_SECONDS );
        }
        return $payload;
    }

    /**
     * The client IP, for rate limiting.
     *
     * SECURITY (4.4.3): this used to read HTTP_CF_CONNECTING_IP and
     * HTTP_X_FORWARDED_FOR before falling back to REMOTE_ADDR. Both are just
     * request headers -- on a site that is not actually behind Cloudflare or a
     * reverse proxy, anyone can set them to whatever they like. That made the
     * per-IP PIN lockout worthless: an attacker sends a different
     * X-Forwarded-For on every request and never trips the limit.
     *
     * We now trust only REMOTE_ADDR, which the web server derives from the TCP
     * connection and a client cannot forge. Sites genuinely behind a proxy can
     * opt in per-header via the 'yatoon_trusted_proxy_header' filter, and
     * should ALSO confirm that REMOTE_ADDR is their proxy before doing so --
     * otherwise they are re-opening the same hole.
     *
     * Delegates to YATOON_Request_Guard so the whole plugin agrees on what
     * "the client" means.
     *
     * @return string
     */
    private static function get_ip() {
        if ( class_exists( 'YATOON_Request_Guard' ) ) {
            $ip = YATOON_Request_Guard::client_ip();
            if ( '' !== $ip ) {
                return $ip;
            }
        }

        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
        return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
    }

    /**
     * Deterministic, keyed lookup value for a staff PIN.
     *
     * Lets us find the one candidate row for a submitted PIN with an indexed
     * lookup instead of bcrypt-checking every staff member (see ajax_login()).
     * Keyed with the site's auth salt so the column is not a plain rainbow
     * table of a 4-6 digit space.
     *
     * This is an INDEX, not a credential. wp_check_password() against
     * portal_pin remains the actual authentication step.
     *
     * @since 4.4.3
     * @param string $pin
     * @return string 64-char hex.
     */
    private static function pin_lookup( $pin ) {
        return hash_hmac( 'sha256', (string) $pin, wp_salt( 'auth' ) );
    }

    /**
     * Ensure the portal_pin_lookup column and its index exist.
     *
     * @since 4.4.3
     * @return bool
     */
    public static function ensure_pin_lookup_column() {
        global $wpdb;
        static $checked = null;
        if ( null !== $checked ) {
            return $checked;
        }

        // 4.5.0: this used to issue ALTER TABLE from inside ajax_login(), which
        // is an UNAUTHENTICATED endpoint -- anyone hitting the staff portal
        // login could trigger DDL. The column and its index are now created by
        // yatoon_staff_pin_lookup_migration() on plugins_loaded. What remains
        // is a read-only probe, cached for the request, so that a site whose
        // migration has not yet run falls back to the legacy bcrypt scan path
        // in ajax_login() rather than erroring on an unknown column.
        $table  = $wpdb->prefix . 'yatoon_staff';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        $exists = yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$table} LIKE %s", 'portal_pin_lookup' ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        $checked = (bool) $exists;
        return $checked;
    }
}
