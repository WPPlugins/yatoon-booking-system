<?php
/** Reference photos are private files, served only with a bearer upload token. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class YATOON_Private_Designs {
    public static function directory( $create = true ) {
        if ( ! function_exists( 'get_home_path' ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; }
        $public = realpath( get_home_path() );
        if ( ! $public ) { return new WP_Error( 'private_storage', __( 'The website storage path could not be verified.', 'yatoon-booking-system' ) ); }
        $directory = defined( 'YATOON_PRIVATE_UPLOAD_DIR' ) ? YATOON_PRIVATE_UPLOAD_DIR : dirname( $public ) . '/.yatoon-designs-' . substr( hash( 'sha256', $public . '|' . get_current_blog_id() ), 0, 16 );
        if ( ! is_string( $directory ) || is_link( $directory ) || ( $create && ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) ) { return new WP_Error( 'private_storage', __( 'Secure reference-photo storage is unavailable. Ask the host for a writable directory outside the public website.', 'yatoon-booking-system' ) ); }
        $real = realpath( $directory );
        if ( ! $real ) { return new WP_Error( 'private_storage', __( 'Secure reference-photo storage is unavailable.', 'yatoon-booking-system' ) ); }
        $document_root = ! empty( $_SERVER['DOCUMENT_ROOT'] ) ? realpath( $_SERVER['DOCUMENT_ROOT'] ) : false;
        $roots = array_filter( array( $public, $document_root ) );
        foreach ( $roots as $root ) {
            if ( $real === $root || 0 === strpos( $real . '/', rtrim( $root, '/' ) . '/' ) ) { return new WP_Error( 'private_storage', __( 'Reference-photo storage must be outside the public website.', 'yatoon-booking-system' ) ); }
        }
        if ( $create ) { chmod( $real, 0700 ); }
        return $real;
    }

    public static function upload_dir( $uploads ) {
        $directory = self::directory();
        if ( is_wp_error( $directory ) ) { $uploads['error'] = $directory->get_error_message(); return $uploads; }
        $uploads['path'] = $directory; $uploads['basedir'] = $directory; $uploads['subdir'] = '';
        $uploads['url'] = ''; $uploads['baseurl'] = ''; $uploads['error'] = false;
        return $uploads;
    }

    public static function attachment_url( $url, $id ) {
        $token = get_post_meta( $id, '_yatoon_design_upload_token', true );
        if ( $token && get_post_meta( $id, '_yatoon_design_private', true ) ) {
            return add_query_arg( array( 'action' => 'yatoon_design_image', 'attachment_id' => absint( $id ), 'token' => $token ), admin_url( 'admin-ajax.php' ) );
        }
        return $url;
    }

    public static function serve() {
        $id = absint( $_GET['attachment_id'] ?? 0 );
        $token = sanitize_text_field( wp_unslash( $_GET['token'] ?? '' ) );
        $stored = (string) get_post_meta( $id, '_yatoon_design_upload_token', true );
        $base = self::directory( false ); $path = realpath( get_attached_file( $id ) ?: '' );
        if ( ! $stored || ! $token || ! hash_equals( $stored, $token ) || ! get_post_meta( $id, '_yatoon_design_private', true ) || is_wp_error( $base ) || ! $path || 0 !== strpos( $path, $base . DIRECTORY_SEPARATOR ) ) { status_header( 404 ); exit; }
        $pending = (int) get_post_meta( $id, '_yatoon_design_pending_at', true );
        if ( $pending && $pending < time() - 2 * DAY_IN_SECONDS ) { status_header( 410 ); exit; }
        $mime = get_post_mime_type( $id );
        if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true ) ) { status_header( 404 ); exit; }
        nocache_headers(); header( 'Cache-Control: private, no-store, max-age=0', true );
        header( 'Content-Type: ' . $mime ); header( 'X-Content-Type-Options: nosniff' ); header( 'Referrer-Policy: no-referrer' );
        header( 'Content-Length: ' . filesize( $path ) );
        $stream = fopen( $path, 'rb' );
        if ( $stream ) { while ( ! feof( $stream ) ) { echo fread( $stream, 65536 ); } fclose( $stream ); }
        exit;
    }

    public static function migrate() {
        if ( YATOON_Reliability::maintenance_busy() ) { return; }
        $lock = YATOON_Reliability::lock( 'backup-privacy', 0 ); if ( is_wp_error( $lock ) ) { return; }
        try {
            $ids = get_posts( array( 'post_type' => 'attachment', 'post_status' => array( 'inherit', 'private' ), 'fields' => 'ids', 'posts_per_page' => 50, 'meta_query' => array( array( 'key' => '_yatoon_design_upload_token', 'compare' => 'EXISTS' ), array( 'key' => '_yatoon_design_private', 'compare' => 'NOT EXISTS' ) ) ) );
            if ( ! $ids ) { update_option( 'yatoon_private_design_migration_complete', '1', false ); delete_option( 'yatoon_private_design_error' ); return; }
        $base = self::directory(); if ( is_wp_error( $base ) ) { update_option( 'yatoon_private_design_error', $base->get_error_message(), false ); return; }
            foreach ( $ids as $id ) {
                $old = get_attached_file( $id ); if ( ! $old || ! is_file( $old ) ) { continue; }
                $extension = strtolower( pathinfo( $old, PATHINFO_EXTENSION ) );
                if ( ! in_array( $extension, array( 'jpg', 'jpeg', 'png', 'gif', 'webp' ), true ) ) { continue; }
                $destination = $base . '/' . wp_generate_uuid4() . '.' . $extension;
                if ( ! copy( $old, $destination ) ) { continue; }
                chmod( $destination, 0600 );
                $meta = wp_get_attachment_metadata( $id );
                if ( ! update_attached_file( $id, $destination ) ) { wp_delete_file( $destination ); continue; }
                wp_update_post( array( 'ID' => $id, 'post_status' => 'private' ) );
                update_post_meta( $id, '_yatoon_design_private', '1' );
                $url = self::attachment_url( '', $id );
                global $wpdb;
                yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', array( 'design_image_url' => $url ), array( 'design_attachment_id' => $id ) );
                foreach ( (array) ( $meta['sizes'] ?? array() ) as $size ) {
                    if ( ! empty( $size['file'] ) && basename( $size['file'] ) === $size['file'] ) { wp_delete_file( dirname( $old ) . '/' . $size['file'] ); }
                }
                if ( ! empty( $meta['original_image'] ) && basename( $meta['original_image'] ) === $meta['original_image'] ) { wp_delete_file( dirname( $old ) . '/' . $meta['original_image'] ); }
                wp_delete_file( $old ); delete_post_meta( $id, '_wp_attachment_metadata' );
            }
            if ( ! wp_next_scheduled( 'yatoon_private_design_migrate_batch' ) ) { wp_schedule_single_event( time() + 60, 'yatoon_private_design_migrate_batch' ); }
            delete_option( 'yatoon_private_design_error' );
        } finally { YATOON_Reliability::unlock( $lock ); }
    }

    public static function cleanup_orphans() {
        // Only remove UUID files created by this plugin, including failed uploads.
        $directory = self::directory( false );
        if ( is_wp_error( $directory ) ) { return; }
        foreach ( (array) glob( $directory . '/*' ) as $path ) {
            if ( ! is_link( $path ) && is_file( $path ) && preg_match( '/^[a-f0-9-]{36}\.(?:jpg|jpeg|png|gif|webp)$/iD', basename( $path ) ) ) { wp_delete_file( $path ); }
        }
        if ( ! defined( 'YATOON_PRIVATE_UPLOAD_DIR' ) && ! (array) glob( $directory . '/*' ) ) { rmdir( $directory ); }
    }
    public static function notice() {
        if ( current_user_can( 'manage_options' ) && get_option( 'yatoon_private_design_error' ) ) {
            echo '<div class="notice notice-error"><p>' . esc_html( get_option( 'yatoon_private_design_error' ) ) . '</p></div>';
        }
    }
    public static function policy() {
        if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
            wp_add_privacy_policy_content( __( 'Yatoon Booking', 'yatoon-booking-system' ), '<p>' . esc_html__( 'Appointment reference photos are stored outside the public website and displayed through private access links. Unused uploads expire after two days. Approved privacy erasure and configured retention remove the photos and invalidate historical booking snapshots. Unresolved payments may be retained until reconciliation. The business is responsible for its own external backups and copies held by connected providers.', 'yatoon-booking-system' ) . '</p>' );
        }
    }
}
add_action( 'wp_ajax_yatoon_design_image', array( 'YATOON_Private_Designs', 'serve' ) );
add_action( 'wp_ajax_nopriv_yatoon_design_image', array( 'YATOON_Private_Designs', 'serve' ) );
add_filter( 'wp_get_attachment_url', array( 'YATOON_Private_Designs', 'attachment_url' ), 10, 2 );
add_action( 'yatoon_private_design_migrate_batch', array( 'YATOON_Private_Designs', 'migrate' ) );
add_action( 'admin_notices', array( 'YATOON_Private_Designs', 'notice' ) );
add_action( 'admin_init', array( 'YATOON_Private_Designs', 'policy' ) );
add_action( 'init', static function() { if ( '1' !== get_option( 'yatoon_private_design_migration_complete', '' ) && ! wp_next_scheduled( 'yatoon_private_design_migrate_batch' ) ) { wp_schedule_single_event( time() + 60, 'yatoon_private_design_migrate_batch' ); } } );
