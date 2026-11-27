<?php
/**
 * Booking creation entry point, day locks and design-reference uploads.
 *
 * Extracted from class-yatoon-ajax.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Ajax_Booking {

    /**
     * Acquire the named locks that serialize local booking creation.
     *
     * WHY THIS CHANGED IN 4.4.3
     * -------------------------
     * The previous implementation keyed the lock on
     *
     *     start-time-to-the-minute + the set of service IDs
     *
     * which is not the resource being contended. The resource is the STAFF
     * MEMBER's calendar. Because the key included the service set and the
     * exact start minute, two requests only ever collided when they asked for
     * an identical time AND an identical service list -- the rarest case.
     * Every realistic double-booking slipped straight through:
     *
     *   A: service 1 (60m) with Anna at 10:00   -> lock "10:00|1"
     *   B: service 2 (30m) with Anna at 10:30   -> lock "10:30|2"
     *
     * Different keys, so both requests ran their availability check
     * concurrently, neither saw the other's uncommitted row, and both
     * inserted. Anna ended up double-booked.
     *
     * The fix is to serialize on the calendar day being written to. Booking
     * creation is low-throughput (a busy salon does hundreds a day, not
     * thousands a second) and the lock is only held across
     * validate-then-insert -- single-digit milliseconds -- so a per-day lock
     * costs nothing measurable and removes the entire class of bug rather
     * than narrowing it.
     *
     * A booking that straddles midnight touches two days, so both are locked,
     * always in ascending order to make deadlock impossible.
     *
     * CAVEAT: MySQL's GET_LOCK is scoped to a single server. On a multi-writer
     * cluster (Galera, Percona XtraDB, Aurora multi-master) it does NOT
     * serialize across nodes. The slot_guard unique index rejects identical
     * staff/start pairs, but SQL unique indexes cannot express arbitrary
     * interval overlap. Multi-writer installations therefore need database
     * routing that pins booking writes to one writer.
     *
     * @since 4.4.3
     * @param DateTime|string $start_at Booking start (site local time).
     * @param DateTime|string $end_at   Booking end (site local time).
     * @param int             $timeout  Seconds to wait per lock.
     * @return string[]|false Lock keys on success, false if a lock timed out.
     */
    private function acquire_booking_day_locks( $start_at, $end_at = null, $timeout = 8 ) {
        // 4.7.0: this used to be a second, independent implementation of the
        // day lock, and the two had already diverged -- 4.7.0's "lock every
        // calendar day a booking touches, including the days in between" fix
        // landed in YATOON_Booking_Lock only, while the front-end booking
        // path still called this copy and locked nothing but the first and
        // last day. A concurrency primitive gets exactly one implementation;
        // this is now a thin adapter kept for callers that still use the name.
        return YATOON_Booking_Lock::acquire( $start_at, $end_at, $timeout );
    }

    /**
     * Release locks taken by acquire_booking_day_locks().
     *
     * Safe to call twice: RELEASE_LOCK on a lock this connection no longer
     * holds is a no-op, and the guard array is emptied as we go.
     *
     * @since 4.4.3
     * @param string[]|string $lock_keys
     * @return void
     */
    public function release_booking_locks( $lock_keys ) {
        if (empty($lock_keys)) {
            return;
        }

        foreach ((array) $lock_keys as $lock_key) {
            if (!$lock_key) {
                continue;
            }
            YATOON_Booking_Lock::release_lock((string) $lock_key);
        }
    }

    /**
     * BC shim: 4.4.2 and earlier registered this as a shutdown callback.
     *
     * A site that upgrades mid-request could still have the old callback
     * queued, so keep the name resolvable.
     *
     * @deprecated 4.4.3 Use release_booking_locks().
     * @param string $lock_key
     * @return void
     */
    private function release_local_booking_lock( $lock_key ) {
        $this->release_booking_locks($lock_key);
    }

    private function resolve_design_reference_attachment( $attachment_id, $provided_token ) {
        $attachment_id = absint($attachment_id);
        if (!$attachment_id) {
            return array(
                'design_attachment_id' => null,
                'design_image_url'     => null,
                'design_upload_token'  => '',
            );
        }
        $url = wp_get_attachment_url($attachment_id);
        if (!$url || !wp_attachment_is_image($attachment_id)) {
            wp_send_json_error(array('message' => __('The selected design image is no longer available. Please choose it again.', 'yatoon-booking-system')));
        }
        $stored_token = (string) get_post_meta($attachment_id, '_yatoon_design_upload_token', true);
        $provided_token = sanitize_text_field((string) $provided_token);
        if ($stored_token === '' || $provided_token === '' || !hash_equals($stored_token, $provided_token)) {
            wp_send_json_error(array('message' => __('The design image authorization expired. Please choose the image again.', 'yatoon-booking-system')));
        }
        return array(
            'design_attachment_id' => $attachment_id,
            'design_image_url'     => esc_url_raw($url),
            'design_upload_token'  => $stored_token,
        );
    }

    private function service_allows_design_reference( $service_id, $option_ids ) {
        global $wpdb;
        $service_id = absint($service_id);
        if ($service_id && yatoon_db_get_var($wpdb->prepare(
            "SELECT allow_design_upload FROM {$wpdb->prefix}yatoon_services WHERE id = %d",
            $service_id
        ))) {
            return true;
        }
        $option_ids = array_values(array_unique(array_filter(array_map('absint', (array) $option_ids))));
        if (!$option_ids) {
            return false;
        }
        $placeholders = implode(',', array_fill(0, count($option_ids), '%d'));
        $args = $option_ids;
        $args[] = '%nail art%';
        $args[] = '%custom design%';
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table/column name or an internal SQL fragment built from hardcoded strings, never raw request input; wpdb::prepare() cannot parameterize identifiers. Verified safe in the 2026-09 security audit.
        return (bool) yatoon_db_get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->prefix}yatoon_service_options option_row
             LEFT JOIN {$wpdb->prefix}yatoon_services linked_service ON linked_service.square_id = option_row.square_id
             LEFT JOIN {$wpdb->prefix}yatoon_service_options source_option ON source_option.square_id = option_row.square_id AND source_option.id != option_row.id
             LEFT JOIN {$wpdb->prefix}yatoon_services source_service ON source_service.id = source_option.service_id
             WHERE option_row.id IN ($placeholders)
               AND (linked_service.allow_design_upload = 1 OR source_service.allow_design_upload = 1
                    OR LOWER(option_row.name) LIKE %s OR LOWER(option_row.name) LIKE %s)",
            $args
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    private function resolve_design_reference_upload() {
        $attachment_id = isset($_POST['design_attachment_id']) ? absint($_POST['design_attachment_id']) : 0;
        if ($attachment_id > 0) {
            $provided_token = isset($_POST['design_upload_token']) ? sanitize_text_field(wp_unslash($_POST['design_upload_token'])) : '';
            return $this->resolve_design_reference_attachment($attachment_id, $provided_token);
        }

        if (empty($_FILES['design_reference']) || empty($_FILES['design_reference']['tmp_name'])) {
            return array(
                'design_attachment_id' => null,
                'design_image_url'     => null,
                'design_upload_token'  => '',
            );
        }

        // 4.4.3: this endpoint is unauthenticated by design (customers upload a
        // reference photo before they have an account), so the ceiling on what
        // an abuser can write to disk is limit x size x IPs. 10 MB was more
        // headroom than a phone photo needs; 4 MB covers real usage and cuts
        // the worst case by 60%. Filterable for salons that want more.
        $max_bytes = (int) apply_filters('yatoon_design_upload_max_bytes', 4 * 1024 * 1024);
        $file = $_FILES['design_reference'];
        if (!empty($file['size']) && (int) $file['size'] > $max_bytes) {
            wp_send_json_error(array('message' => sprintf(
                /* translators: %s: maximum upload size, e.g. "4 MB". */
                __('Please upload a design image smaller than %s.', 'yatoon-booking-system'),
                size_format($max_bytes)
            ),));
        }

        $allowed_mimes = array(
            'jpg|jpeg|jpe' => 'image/jpeg',
            'png'          => 'image/png',
            'gif'          => 'image/gif',
            'webp'         => 'image/webp',
        );
        $checked = wp_check_filetype_and_ext($file['tmp_name'], $file['name'], $allowed_mimes);
        if (empty($checked['type']) || strpos($checked['type'], 'image/') !== 0) {
            wp_send_json_error(array('message' => __('Please upload a JPG, PNG, GIF, or WebP design image.', 'yatoon-booking-system')));
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $private_directory = YATOON_Private_Designs::owned_directory();
        if ( is_wp_error( $private_directory ) ) { wp_send_json_error( array( 'message' => $private_directory->get_error_message() ) ); }
        $file['name'] = wp_generate_uuid4() . '.' . $checked['ext'];
        add_filter( 'upload_dir', array( 'YATOON_Private_Designs', 'upload_dir' ), 999 );
        $upload = wp_handle_upload($file, array(
            'test_form' => false,
            'mimes'     => $allowed_mimes,
        ));
        remove_filter( 'upload_dir', array( 'YATOON_Private_Designs', 'upload_dir' ), 999 );
        if (!empty($upload['error'])) {
            wp_send_json_error(array('message' => sprintf(
                /* translators: %s: Upload error message. */
                __('Design image upload failed: %s', 'yatoon-booking-system'),
                $upload['error']
            ),));
        }

        // Decode and re-encode before attachment creation. WordPress image
        // editors discard camera metadata (including GPS EXIF).
        $editor = wp_get_image_editor( $upload['file'] );
        $cleaned = is_wp_error( $editor ) ? $editor : $editor->save( $upload['file'] );
        if ( is_wp_error( $cleaned ) ) {
            wp_delete_file( $upload['file'] );
            wp_send_json_error(array('message' => __('The design image could not be safely processed. Please choose another image.', 'yatoon-booking-system')));
        }

        $attachment = array(
            'post_mime_type' => $upload['type'],
            'post_title'     => sanitize_file_name(pathinfo($upload['file'], PATHINFO_FILENAME)),
            'post_content'   => '',
            'post_status'    => 'private',
        );
        $attachment_id = wp_insert_attachment($attachment);
        if (is_wp_error($attachment_id) || !$attachment_id || ! update_attached_file( $attachment_id, wp_slash( $upload['file'] ) )) {
            if ( $attachment_id && ! is_wp_error( $attachment_id ) ) { wp_delete_attachment( $attachment_id, true ); }
            wp_delete_file( $upload['file'] );
            wp_send_json_error(array('message' => __('Design image could not be saved to the media library.', 'yatoon-booking-system')));
        }
        $upload_token = wp_generate_password(32, false, false);
        update_post_meta($attachment_id, '_yatoon_design_upload_token', $upload_token);
        update_post_meta($attachment_id, '_yatoon_design_pending_at', time());
        update_post_meta($attachment_id, '_yatoon_design_private', '1');
        chmod( $upload['file'], 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restricts a private local upload; WP_Filesystem may request FTP credentials during AJAX requests.

        return array(
            'design_attachment_id' => absint($attachment_id),
            'design_image_url'     => esc_url_raw( wp_get_attachment_url( $attachment_id ) ),
            'design_upload_token'  => $upload_token,
        );
    }

    /**
     * Site-wide ceiling on anonymous design uploads per day.
     *
     * The per-IP limit above is the right control for one abusive client, but
     * it is per-IP: a botnet, or anyone behind rotating addresses, multiplies
     * it by however many addresses they have, and every accepted image is a
     * write into wp-content/uploads. This counter is not attacker-controllable
     * -- there is no header to rotate -- so it is the backstop that actually
     * bounds worst-case disk growth. It is set well above any real salon's
     * traffic and is filterable for the rare site that needs more.
     *
     * Deliberately NOT a hard block on legitimate volume: the orphan sweep
     * still reclaims unused images after two days, so this only has to stop
     * runaway abuse, not shave normal usage.
     *
     * @since 4.7.6
     * @return void
     */
    private function enforce_design_upload_site_ceiling() {
        $ceiling = (int) apply_filters( 'yatoon_design_upload_daily_site_limit', 500 );
        if ( $ceiling <= 0 ) {
            return; // Filtered off on purpose.
        }

        $key   = 'yatoon_design_uploads_' . gmdate( 'Ymd' );
        $count = (int) get_transient( $key );
        if ( $count >= $ceiling ) {
            if ( function_exists( 'yatoon_safe_log' ) ) {
                yatoon_safe_log( 'Yatoon: design reference uploads hit the daily site ceiling (' . $ceiling . ').' );
            }
            wp_send_json_error( array(
                'message' => __( 'Reference photo uploads are paused for today. Please contact the salon to send your photo.', 'yatoon-booking-system' ),
                'error_code' => 'design_upload_daily_limit',
            ) );
        }
        // Two days so the window survives a late-night booking crossing UTC midnight.
        set_transient( $key, $count + 1, 2 * DAY_IN_SECONDS );
    }

    public function upload_design_reference() {
        check_ajax_referer('yatoon_frontend_nonce', 'nonce');
        $this->enforce_public_rate_limit('design_upload', 8, 10);
        if (get_option('yatoon_allow_design_upload', '1') !== '1') {
            wp_send_json_error(array('message' => __('Design image uploads are currently disabled.', 'yatoon-booking-system')));
        }
        $this->enforce_design_upload_site_ceiling();

        // 4.6.1: this is an unauthenticated write into the media library. It
        // used to check only the site-wide switch, never the per-service
        // "allow_design_upload" flag -- so any visitor could push 4 MB images
        // into wp-content/uploads and get back a public URL, on a salon that
        // had enabled the feature for one nail-art service. The upload card is
        // only rendered once a service or option that permits it is selected,
        // so a real client always has that context to send; no context means
        // the request did not come from the booking form.
        $design_service_id = isset($_POST['service_id']) ? absint(wp_unslash($_POST['service_id'])) : 0;
        $design_option_ids = isset($_POST['option_ids'])
            ? array_values(array_filter(array_map('absint', (array) wp_unslash($_POST['option_ids']))))
            : array();
        if (!$design_service_id && !$design_option_ids) {
            wp_send_json_error(array('message' => __('Please choose a service before uploading a reference photo.', 'yatoon-booking-system')));
        }
        if (!$this->service_allows_design_reference($design_service_id, $design_option_ids)) {
            wp_send_json_error(array('message' => __('This service does not accept reference photos.', 'yatoon-booking-system')));
        }

        if (empty($_FILES['design_reference']['tmp_name'])) {
            wp_send_json_error(array('message' => __('Please choose an image first.', 'yatoon-booking-system')));
        }
        $result = $this->resolve_design_reference_upload();
        wp_send_json_success(array(
            'design_attachment_id' => absint($result['design_attachment_id'] ?? 0),
            'design_image_url' => esc_url_raw($result['design_image_url'] ?? ''),
            'design_upload_token' => sanitize_text_field($result['design_upload_token'] ?? ''),
            'message' => __('Photo ready.', 'yatoon-booking-system'),
        ));
    }

    public function finalize_design_reference( $booking_data ) {
        global $wpdb;
        $start = (string) ( $booking_data['start_at'] ?? $booking_data['start_time'] ?? '' );
        $booking_id = absint( $booking_data['booking_id'] ?? 0 );
        if ( $booking_id ) {
            $row = yatoon_db_get_row( $wpdb->prepare( "SELECT start_time FROM {$wpdb->prefix}yatoon_bookings WHERE id = %d", $booking_id ) );
            if ( $row && ! empty( $row->start_time ) ) { $start = (string) $row->start_time; }
        }
        $attachment_id = absint($booking_data['design_attachment_id'] ?? 0);
        if ($attachment_id) {
            delete_post_meta($attachment_id, '_yatoon_design_pending_at');
            YATOON_Private_Designs::rename_attachment( $attachment_id, $booking_id, $start );
        }
        foreach ((array) ( $booking_data['design_references'] ?? array() ) as $design_reference) {
            $service_attachment_id = absint($design_reference['design_attachment_id'] ?? 0);
            if ($service_attachment_id) {
                delete_post_meta($service_attachment_id, '_yatoon_design_pending_at');
                YATOON_Private_Designs::rename_attachment( $service_attachment_id, $booking_id, $start );
            }
        }
    }

    public function cleanup_design_uploads() {
        if ( YATOON_Reliability::maintenance_busy() ) {
            return;
        }
        $lock = YATOON_Reliability::lock( 'design-pending-cleanup', 0 );
        if ( is_wp_error( $lock ) ) {
            return;
        }
        try {
            global $wpdb;
            $option = 'yatoon_design_pending_cleanup_cursor';
            $cursor = (int) get_option( $option, 0 );
            $cutoff = time() - 2 * DAY_IN_SECONDS;
            $ids = (array) yatoon_db_get_col( $wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p
                 WHERE p.ID > %d AND p.post_type = 'attachment' AND p.post_status IN ('inherit','private')
                 AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID
                     AND m.meta_key = '_yatoon_design_pending_at' AND CAST(m.meta_value AS SIGNED) < %d)
                 ORDER BY p.ID LIMIT 200",
                $cursor, $cutoff
            ) );
            if ( $wpdb->last_error ) {
                return;
            }
            foreach ( $ids as $id ) {
                $id = (int) $id;
                $used = yatoon_db_get_var( $wpdb->prepare(
                    "SELECT 1 FROM {$wpdb->prefix}yatoon_bookings WHERE design_attachment_id = %d LIMIT 1",
                    $id
                ) );
                if ( $wpdb->last_error ) {
                    update_option( $option, $cursor, false );
                    return;
                }
                if ( $used ) {
                    delete_post_meta( $id, '_yatoon_design_pending_at' );
                } else {
                    wp_delete_attachment( $id, true ); // A failed deletion stays pending for the next daily pass.
                }
                $cursor = $id;
            }
            if ( count( $ids ) < 200 ) {
                delete_option( $option );
                return;
            }
            update_option( $option, $cursor, false );
            if ( ! wp_next_scheduled( 'yatoon_design_cleanup_batch' ) ) {
                wp_schedule_single_event( time() + 60, 'yatoon_design_cleanup_batch' );
            }
        } finally {
            YATOON_Reliability::unlock( $lock );
        }
    }

    /**
     * Create booking
     */
    public static function verify_square_checkout( array $snapshot ) {
        $location = absint( $snapshot['yatoon_location_id'] ?? 0 );
        $square_location = $location ? YATOON_Square_API::get_square_location_id_for( $location ) : '';
        if ( $location && ! $square_location ) { return new WP_Error( 'square_location_missing', __( 'This location is not connected to Square.', 'yatoon-booking-system' ) ); }
        $api = new YATOON_Square_API( $square_location );
        $api->clear_availability_cache();
        $creator = new YATOON_Booking_Creator( $api, array( 'square_segments_available_at' => static function ( ...$args ) use ( $api ) { return YATOON_Ajax::verify_square_segments( $api, ...$args ); } ) );
        return $creator->verify_square_checkout_plan( $snapshot );
    }
    public function create_booking() {
        $creator = new YATOON_Booking_Creator(
            $this->square_api,
            array(
            'verify_turnstile' => function ( ...$arguments ) { return $this->verify_turnstile( ...$arguments ); },
            'enforce_public_rate_limit' => function ( ...$arguments ) { return $this->enforce_public_rate_limit( ...$arguments ); },
            'get_client_ip' => function ( ...$arguments ) { return $this->get_client_ip( ...$arguments ); },
            'resolve_design_reference_attachment' => function ( ...$arguments ) { return $this->resolve_design_reference_attachment( ...$arguments ); },
            'resolve_design_reference_upload' => function ( ...$arguments ) { return $this->resolve_design_reference_upload( ...$arguments ); },
            'service_allows_design_reference' => function ( ...$arguments ) { return $this->service_allows_design_reference( ...$arguments ); },
            'acquire_booking_day_locks' => function ( ...$arguments ) { return $this->acquire_booking_day_locks( ...$arguments ); },
            'release_booking_locks' => function ( ...$arguments ) { return $this->release_booking_locks( ...$arguments ); },
            'square_segments_available_at' => function ( ...$arguments ) { return $this->square_segments_available_at( ...$arguments ); },
            'send_confirmation_email' => function ( ...$arguments ) { return $this->send_confirmation_email( ...$arguments ); },
            'notify_admin_new_booking' => function ( ...$arguments ) { return $this->notify_admin_new_booking( ...$arguments ); },
            )
        );
        return $creator->handle();
    }
}
