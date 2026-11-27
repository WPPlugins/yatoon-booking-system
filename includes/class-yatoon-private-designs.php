<?php
/** Reference photos are private files, served only with a bearer upload token. */
if ( ! defined( 'ABSPATH' ) ) { exit; }
final class YATOON_Private_Designs {
    private const LEGACY_SOURCE = '_yatoon_design_legacy_source';
    private const RENAME_SOURCE = '_yatoon_design_rename_source';
    private const PUBLIC_FILES = '_yatoon_design_public_files';
    private const MISSING = '_yatoon_design_file_missing';
    private const REVIEW = 'yatoon_design_review_files';
    private const KEPT = 'yatoon_design_review_kept';
    // v5: every site checks once for public copies left by backups or older moves, proven by content.
    private const MIGRATION = 'yatoon_private_design_migration_v5';
    private const NAMES = 'yatoon_design_names_v4';
    private const SWEEP_CURSOR = 'yatoon_design_sweep_cursor';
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
            if ( $real === $root || self::within( $real, $root ) ) { return new WP_Error( 'private_storage', __( 'Reference-photo storage must be outside the public website.', 'yatoon-booking-system' ) ); }
        }
        if ( $create && ! defined( 'YATOON_PRIVATE_UPLOAD_DIR' ) ) { chmod( $real, 0700 ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restricts a private local directory; WP_Filesystem may request FTP credentials during front-end and AJAX requests.
        return $real;
    }

    /**
     * Multisite: delete the current site's reference-photo folder when the site
     * is removed. Only the folder this plugin created for this blog id is
     * touched, and symlinks are unlinked, never followed.
     */
    public static function purge_site_storage() {
        $directory = self::owned_directory( false );
        if ( is_wp_error( $directory ) || ! is_string( $directory ) || is_link( $directory ) || 0 !== strpos( basename( $directory ), '.yatoon-designs-' ) ) { return false; }
        $items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $items as $item ) {
            $path = $item->getPathname();
            if ( $item->isLink() || ! $item->isDir() ) { @unlink( $path ); } else { @rmdir( $path ); } // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
        }
        return @rmdir( $directory ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
    }

    /**
     * Delete the reference photo a customer attached to a booking. The booking
     * itself is kept; every booking row that points at the same photo (one
     * visit with several services) is cleared too.
     *
     * @return true|WP_Error
     */
    public static function delete_booking_photo( $booking_id ) {
        global $wpdb;
        $table = $wpdb->prefix . 'yatoon_bookings';
        $row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, design_attachment_id, design_image_url FROM {$table} WHERE id = %d", absint( $booking_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( ! $row ) {
            return new WP_Error( 'photo_booking', __( 'Booking not found.', 'yatoon-booking-system' ) );
        }
        $attachment_id = absint( $row->design_attachment_id );
        if ( ! $attachment_id && '' === (string) $row->design_image_url ) {
            return true; // Nothing left to delete.
        }
        $attachment = $attachment_id ? get_post( $attachment_id ) : null;
        if ( $attachment && 'attachment' === $attachment->post_type
            && ( get_post_meta( $attachment_id, '_yatoon_design_upload_token', true ) || get_post_meta( $attachment_id, '_yatoon_design_private', true ) )
            && ! wp_delete_attachment( $attachment_id, true ) ) {
            return new WP_Error( 'photo_delete', __( 'The photo could not be deleted. Check file permissions and try again.', 'yatoon-booking-system' ) );
        }
        $sql   = $attachment_id
            ? $wpdb->prepare( "UPDATE {$table} SET design_attachment_id = NULL, design_image_url = NULL, design_upload_token = NULL WHERE id = %d OR design_attachment_id = %d", absint( $row->id ), $attachment_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            : $wpdb->prepare( "UPDATE {$table} SET design_attachment_id = NULL, design_image_url = NULL, design_upload_token = NULL WHERE id = %d", absint( $row->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        if ( false === $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
            return new WP_Error( 'photo_update', __( 'The photo was deleted but the booking could not be updated. Please try again.', 'yatoon-booking-system' ) );
        }
        do_action( 'yatoon_booking_photo_deleted', absint( $row->id ), $attachment_id );
        return true;
    }

    public static function delete_booking_photo_request() {
        $booking_id = isset( $_POST['booking_id'] ) ? absint( $_POST['booking_id'] ) : 0;
        if ( ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
            wp_die( esc_html__( 'You are not allowed to do that.', 'yatoon-booking-system' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'yatoon_delete_booking_photo_' . $booking_id );
        $result = self::delete_booking_photo( $booking_id );
        $back   = wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=sbs-bookings' );
        wp_safe_redirect( add_query_arg( 'yatoon_photo', is_wp_error( $result ) ? 'failed' : 'deleted', remove_query_arg( 'yatoon_photo', $back ) ) );
        exit;
    }

    public static function booking_photo_notice() {
        $state = isset( $_GET['yatoon_photo'] ) ? sanitize_key( wp_unslash( $_GET['yatoon_photo'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
        if ( 'deleted' === $state ) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The customer photo was deleted.', 'yatoon-booking-system' ) . '</p></div>';
        } elseif ( 'failed' === $state ) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'The customer photo could not be deleted. Please try again.', 'yatoon-booking-system' ) . '</p></div>';
        }
    }

    /** New files and bulk cleanup use a per-site directory inside a configured base. */
    public static function owned_directory( $create = true ) {
        $base = self::directory( $create );
        if ( is_wp_error( $base ) || ! defined( 'YATOON_PRIVATE_UPLOAD_DIR' ) ) { return $base; }
        $site = realpath( get_home_path() );
        $directory = $base . '/.yatoon-designs-' . substr( hash( 'sha256', $site . '|' . get_current_blog_id() ), 0, 16 );
        if ( ! is_link( $directory ) && ( is_dir( $directory ) || ( $create && wp_mkdir_p( $directory ) ) ) ) {
            $real = realpath( $directory );
            if ( $real && wp_normalize_path( $real ) === wp_normalize_path( $directory ) && ! is_link( $directory ) ) {
                $marker = $real . '/.yatoon-owned';
                if ( $create && ! file_exists( $marker ) && ! is_link( $marker ) ) {
                    $entries = scandir( $real );
                    if ( is_array( $entries ) && ! array_diff( $entries, array( '.', '..' ) ) ) {
                        file_put_contents( $marker, 'Yatoon reference photo storage', LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
                    }
                }
                if ( is_link( $marker ) || ! is_file( $marker ) || 'Yatoon reference photo storage' !== file_get_contents( $marker ) ) {
                    return new WP_Error( 'private_storage', __( 'The reference-photo directory could not be verified as Yatoon storage.', 'yatoon-booking-system' ) );
                }
                if ( $create ) { chmod( $real, 0700 ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod
                return $real;
            }
        }
        return new WP_Error( 'private_storage', __( 'Secure reference-photo storage is unavailable.', 'yatoon-booking-system' ) );
    }

    public static function upload_dir( $uploads ) {
        $directory = self::owned_directory();
        if ( is_wp_error( $directory ) ) { $uploads['error'] = $directory->get_error_message(); return $uploads; }
        $uploads['path'] = $directory; $uploads['basedir'] = $directory; $uploads['subdir'] = '';
        $uploads['url'] = ''; $uploads['baseurl'] = ''; $uploads['error'] = false;
        return $uploads;
    }

    public static function attachment_url( $url, $id ) {
        $token = get_post_meta( $id, '_yatoon_design_upload_token', true );
        if ( $token && get_post_meta( $id, self::MISSING, true ) ) {
            return '';
        }
        if ( $token && get_post_meta( $id, '_yatoon_design_private', true ) ) {
            return add_query_arg( array( 'action' => 'yatoon_design_image', 'attachment_id' => absint( $id ), 'token' => $token ), admin_url( 'admin-ajax.php' ) );
        }
        return $url;
    }

    public static function serve() {
        $id = absint( $_GET['attachment_id'] ?? 0 );
        $token = sanitize_text_field( wp_unslash( $_GET['token'] ?? '' ) );
        $stored = (string) get_post_meta( $id, '_yatoon_design_upload_token', true );
        $base = self::directory( false ); $path = realpath( get_attached_file( $id, true ) ?: '' );
        if ( ! $stored || ! $token || ! hash_equals( $stored, $token ) || ! get_post_meta( $id, '_yatoon_design_private', true ) || ! $path || ! self::private_file_directory( $path, $base ) ) { status_header( 404 ); exit; }
        $pending = (int) get_post_meta( $id, '_yatoon_design_pending_at', true );
        if ( $pending && $pending < time() - 2 * DAY_IN_SECONDS ) { status_header( 410 ); exit; }
        $mime = get_post_mime_type( $id );
        if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true ) ) { status_header( 404 ); exit; }
        nocache_headers(); header( 'Cache-Control: private, no-store, max-age=0', true );
        header( 'Content-Type: ' . $mime ); header( 'X-Content-Type-Options: nosniff' ); header( 'Referrer-Policy: no-referrer' );
        header( 'Content-Length: ' . filesize( $path ) );
        readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streams a private image to an authorised request; WP_Filesystem has no streaming equivalent.
        exit;
    }

    /** The configured base also contains older photos stored directly in it. */
    private static function private_file_directory( $path, $base ) {
        if ( ! $path || is_wp_error( $base ) || ! self::within( $path, $base ) || is_link( $path ) ) {
            return false;
        }
        if ( ! is_multisite() || ! defined( 'YATOON_PRIVATE_UPLOAD_DIR' ) ) {
            return $base;
        }
        $parent = realpath( dirname( $path ) );
        if ( $parent === $base ) {
            return $base; // Flat legacy files are referenced by this site's attachment records.
        }
        $owned = self::owned_directory( false );
        return ! is_wp_error( $owned ) && $parent === $owned ? $owned : false;
    }

    private static function within( $path, $directory ) {
        $path = wp_normalize_path( $path );
        $directory = rtrim( wp_normalize_path( $directory ), '/' ) . '/';
        return '/' !== DIRECTORY_SEPARATOR
            ? 0 === stripos( $path, $directory )
            : 0 === strpos( $path, $directory );
    }

    /** Verify an absent entry even when a direct stat fails because a parent is inaccessible. */
    private static function file_is_missing( $path ) {
        clearstatcache( true, $path );
        if ( file_exists( $path ) || is_link( $path ) ) {
            return false;
        }
        $parent = dirname( $path );
        while ( $parent !== $path && ! is_dir( $parent ) && ! is_link( $parent ) && ! file_exists( $parent ) ) {
            $path = $parent;
            $parent = dirname( $path );
        }
        if ( $parent === $path || ! is_dir( $parent ) || ! is_readable( $parent ) ) {
            return false;
        }
        $entries = @scandir( $parent, SCANDIR_SORT_NONE ); // A directory can become inaccessible after the readability check.
        if ( false === $entries ) {
            return false;
        }
        $name = basename( $path );
        if ( '/' !== DIRECTORY_SEPARATOR ) {
            $entries = array_map( 'strtolower', $entries );
            $name = strtolower( $name );
        }
        return ! in_array( $name, $entries, true );
    }

    /** On older supported WordPress releases wp_delete_file() has no return value. */
    private static function remove_file( $path, $directory ) {
        $parent = realpath( dirname( $path ) );
        if ( ! $parent ) {
            return self::within( $path, $directory ) && self::file_is_missing( $path );
        }
        if ( ! self::within( $parent . '/' . basename( $path ), $directory ) || ! is_readable( $parent ) || is_link( $path ) ) {
            return false;
        }
        if ( is_file( $path ) ) {
            wp_delete_file( $path );
        }
        return self::file_is_missing( $path );
    }

    private static function legacy_metadata_path( $id ) {
        $metadata = wp_get_attachment_metadata( $id, true );
        $relative = wp_normalize_path( (string) ( $metadata['file'] ?? '' ) );
        if ( '' === $relative || 0 === strpos( $relative, '/' ) || false !== strpos( $relative, ':' ) || 0 !== validate_file( $relative ) ) {
            return '';
        }
        $uploads = wp_get_upload_dir();
        return trailingslashit( $uploads['basedir'] ) . $relative;
    }

    /*
     * Public copies of a reference photo are removed by one rule only:
     * 1. a file that any other media item uses is never touched;
     * 2. a file is removed only when it is proven to be this photo: it sits at a path this photo
     *    used and has exactly the same content, or it is a size variant (thumbnail) of such a proven
     *    original, or a size variant this photo itself recorded while its original is gone;
     * 3. anything that looks related but cannot be proven is listed for an administrator.
     */

    /** Uploads folder as configured and resolved (it may be reached through a symlink). */
    private static function uploads_roots() {
        $uploads = wp_get_upload_dir();
        $configured = (string) ( $uploads['basedir'] ?? '' );
        return array( $configured, $configured ? realpath( $configured ) : false );
    }

    /** Path relative to the uploads folder ('2026/11/photo.jpg'), or '' when the path is not a public upload. */
    private static function upload_relative( $path ) {
        list( $configured, $real ) = self::uploads_roots();
        if ( ! $path || ! $real ) {
            return '';
        }
        $folder = realpath( dirname( $path ) );
        $full = wp_normalize_path( $folder ? $folder . '/' . basename( $path ) : $path );
        foreach ( array( $real, $configured ) as $root ) {
            $root = rtrim( wp_normalize_path( (string) $root ), '/' );
            if ( '' !== $root && self::within( $full, $root ) ) {
                $relative = ltrim( substr( $full, strlen( $root ) ), '/' );
                // The main site's uploads root can contain the other sites' uploads.
                if ( is_multisite() && preg_match( '#^sites/\d+(?:/|$)#i', $relative ) ) {
                    return '';
                }
                return ( '' !== $relative && 0 === validate_file( $relative ) ) ? $relative : '';
            }
        }
        return '';
    }

    private static function folder_of( $relative ) {
        $folder = dirname( $relative );
        return '.' === $folder ? '' : $folder;
    }

    /** Where WordPress first stored this upload (older public photos only), from its permanent upload address. */
    private static function guid_path( $id ) {
        $guid = (string) get_post_field( 'guid', $id, 'raw' );
        $uploads = wp_get_upload_dir();
        $guid_path = (string) wp_parse_url( $guid, PHP_URL_PATH );
        $base_path = rtrim( (string) wp_parse_url( (string) ( $uploads['baseurl'] ?? '' ), PHP_URL_PATH ), '/' ) . '/';
        if ( '' === $guid_path || '/' === $base_path || 0 !== strpos( $guid_path, $base_path ) ) {
            return '';
        }
        $relative = rawurldecode( substr( $guid_path, strlen( $base_path ) ) );
        if ( '' === $relative || 0 !== validate_file( $relative ) || ! preg_match( '/\.(?:jpe?g|png|gif|webp)$/iD', $relative ) ) {
            return '';
        }
        return trailingslashit( $uploads['basedir'] ) . $relative;
    }

    /** Monthly upload folder of an older public photo, searched by content only. */
    private static function month_folder( $id ) {
        if ( ! get_option( 'uploads_use_yearmonth_folders' ) ) {
            return '';
        }
        $date = (string) get_post_field( 'post_date', $id, 'raw' );
        return preg_match( '/^(\d{4})-(\d{2})-/', $date, $m ) ? $m[1] . '/' . $m[2] : '';
    }

    private static function history( $id ) {
        $history = get_post_meta( $id, self::PUBLIC_FILES, true );
        $history = is_array( $history ) ? $history : array();
        return $history + array( 'source' => '', 'names' => array(), 'sha1' => '', 'size' => 0 );
    }

    private static function save_history( $id, array $history ) {
        $history['names'] = array_values( array_unique( array_filter( array_map( 'strval', (array) $history['names'] ) ) ) );
        return $history === get_post_meta( $id, self::PUBLIC_FILES, true ) || (bool) update_post_meta( $id, self::PUBLIC_FILES, wp_slash( $history ) );
    }

    /** Thumbnail and edit names WordPress recorded for this photo (current data and saved history). */
    private static function recorded_names( $id, array $history ) {
        $meta = wp_get_attachment_metadata( $id, true );
        $meta = is_array( $meta ) ? $meta : array();
        $sizes = array_merge( (array) ( $meta['sizes'] ?? array() ), (array) get_post_meta( $id, '_wp_attachment_backup_sizes', true ) );
        $names = array_merge( (array) $history['names'], array_column( $sizes, 'file' ), array( $meta['original_image'] ?? '' ) );
        return array_values( array_unique( array_filter( array_map( 'strval', $names ), static function ( $name ) { return wp_basename( $name ) === $name; } ) ) );
    }

    /** Content fingerprint of this photo, kept in its history so it survives losing the file. */
    private static function fingerprint( $id, $file, array &$history ) {
        if ( $history['sha1'] && $history['size'] ) {
            return true;
        }
        if ( ! $file || ! is_file( $file ) || is_link( $file ) ) {
            return true; // Nothing to read: proofs fall back to recorded names only.
        }
        $sha1 = sha1_file( $file );
        $size = filesize( $file );
        if ( ! $sha1 || ! $size ) {
            return false;
        }
        $history['sha1'] = $sha1;
        $history['size'] = (int) $size;
        return self::save_history( $id, $history );
    }

    /** Basenames in one uploads folder and the media items that use them; false when the lookup failed. */
    private static function used_names( $folder ) {
        global $wpdb;
        static $cache = array();
        $cache_key = get_current_blog_id() . ':' . $folder;
        if ( isset( $cache[ $cache_key ] ) ) {
            return $cache[ $cache_key ];
        }
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ownership check before deleting files.
        if ( '' === $folder ) {
            $rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value NOT LIKE '%/%' AND meta_value NOT LIKE '%\\\\\\\\%'" );
        } else {
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND ( meta_value LIKE %s OR REPLACE(meta_value, CHAR(92), '/') LIKE %s )",
                $wpdb->esc_like( $folder . '/' ) . '%',
                '%' . $wpdb->esc_like( '/' . $folder . '/' ) . '%'
            ) );
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        if ( $wpdb->last_error || ! is_array( $rows ) ) {
            return false; // Never delete on a failed lookup.
        }
        $used = array();
        foreach ( $rows as $row ) {
            $file = wp_normalize_path( (string) $row->meta_value );
            $dir = self::folder_of( $file );
            if ( $dir !== $folder && ( '' === $folder || substr( $dir, - strlen( '/' . $folder ) ) !== '/' . $folder ) ) {
                continue;
            }
            $owner = (int) $row->post_id;
            $used[ wp_basename( $file ) ][] = $owner;
            $meta = get_post_meta( $owner, '_wp_attachment_metadata', true );
            $meta = is_array( $meta ) ? $meta : array();
            foreach ( array_merge( (array) ( $meta['sizes'] ?? array() ), (array) get_post_meta( $owner, '_wp_attachment_backup_sizes', true ) ) as $size ) {
                if ( is_array( $size ) && ! empty( $size['file'] ) ) {
                    $used[ wp_basename( (string) $size['file'] ) ][] = $owner;
                }
            }
            if ( ! empty( $meta['original_image'] ) ) {
                $used[ wp_basename( (string) $meta['original_image'] ) ][] = $owner;
            }
        }
        return $cache[ $cache_key ] = $used;
    }

    /** Image files directly inside an uploads folder: name => size. */
    private static function folder_files( $directory ) {
        // Listed once per request; files removed later are re-checked before use.
        static $listed = array();
        if ( isset( $listed[ $directory ] ) ) {
            return $listed[ $directory ];
        }
        $files = array();
        foreach ( (array) glob( $directory . '/*' ) as $path ) {
            $name = basename( $path );
            if ( ! is_link( $path ) && is_file( $path ) && preg_match( '/\.(?:jpe?g|png|gif|webp|avif)$/iD', $name ) ) {
                $files[ $name ] = (int) filesize( $path );
            }
        }
        return $listed[ $directory ] = $files;
    }

    /** Name without the suffixes WordPress adds to one upload: photo-scaled.jpg, photo-rotated.jpg, photo-e1700000000.jpg -> photo. */
    private static function upload_root( $name ) {
        return preg_replace( '/(?:-scaled|-rotated|-e\d{10,13})+$/', '', pathinfo( $name, PATHINFO_FILENAME ) );
    }

    /** Another file of the same upload: the pre-scaling original, a thumbnail (photo-150x150.jpg) or an edit. */
    private static function is_variant_of( $name, $original ) {
        $root = preg_quote( self::upload_root( $original ), '/' );
        return $name !== $original && '' !== $root
            && 1 === preg_match( '/^' . $root . '(?:-scaled|-rotated|-e\d{10,13})*(?:-\d+x\d+)?\.(?:jpe?g|png|gif|webp|avif)$/iD', $name );
    }

    private static function is_variant_of_any( $name, array $originals ) {
        foreach ( $originals as $original ) {
            if ( self::is_variant_of( $name, $original ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Remove public copies of photo $id. $sources are paths this photo used, $names the size variants it
     * recorded, $folders extra upload folders searched by content only. Returns false only when a proven
     * copy could not be removed or ownership could not be checked; the caller retries later.
     */
    private static function clean_public_copies( $id, array $sources, array $names, array $history, array $folders = array(), $review_only = false ) {
        list( $configured, $root ) = self::uploads_roots();
        if ( ! $root ) {
            return '' !== $configured && self::file_is_missing( $configured );
        }
        $plan = array();
        foreach ( array_filter( $sources ) as $source ) {
            $relative = self::upload_relative( $source );
            if ( '' !== $relative ) {
                $plan[ self::folder_of( $relative ) ][ basename( $relative ) ] = true;
            }
        }
        foreach ( array_filter( $folders, 'strlen' ) as $folder ) {
            if ( 0 === validate_file( $folder ) && ! isset( $plan[ $folder ] ) ) {
                $plan[ $folder ] = array();
            }
        }
        $ok = true;
        foreach ( $plan as $folder => $known ) {
            $directory = '' === $folder ? $root : $root . '/' . $folder;
            if ( ! is_dir( $directory ) || '' === self::upload_relative( $directory . '/photo.jpg' ) ) {
                continue;
            }
            $used = self::used_names( $folder );
            if ( false === $used ) {
                $ok = false;
                continue;
            }
            $other = static function ( $name ) use ( $used, $id ) {
                foreach ( (array) ( $used[ $name ] ?? array() ) as $owner ) {
                    if ( (int) $owner !== (int) $id ) {
                        return true;
                    }
                }
                return false;
            };
            $files = self::folder_files( $directory );
            $remove = static function ( $name ) use ( $directory, $root, $folder, &$ok ) {
                if ( self::remove_file( $directory . '/' . $name, $root ) ) {
                    self::unflag( $folder, $name );
                    return true;
                }
                $ok = false;
                return false;
            };
            // 1. Originals: a file no other media item uses with exactly this photo's content is this photo.
            $proven = array();
            foreach ( $files as $name => $bytes ) {
                if ( ! $review_only && ! $other( $name ) && $history['sha1'] && (int) $history['size'] === $bytes
                    && hash_equals( (string) $history['sha1'], (string) sha1_file( $directory . '/' . $name ) ) && $remove( $name ) ) {
                    $proven[] = $name;
                }
            }
            $known_names = array_keys( $known );
            $known_absent = $known_names && ! array_intersect( $known_names, array_keys( $files ) );
            $known_proven = (bool) array_intersect( $known_names, $proven );
            // 2. The rest of the same upload (pre-scaling original, thumbnails, edits).
            foreach ( $files as $name => $bytes ) {
                if ( in_array( $name, $proven, true ) || $other( $name ) || ! is_file( $directory . '/' . $name ) ) {
                    continue;
                }
                $recorded = $known_names && in_array( $name, $names, true );
                if ( ! $review_only && ( self::is_variant_of_any( $name, $proven ) || ( $recorded && ( $known_proven || $known_absent ) ) ) ) {
                    $remove( $name );
                } elseif ( $recorded || isset( $known[ $name ] ) || self::is_variant_of_any( $name, $known_names ) ) {
                    // Looks like this photo, but nothing proves it: an administrator decides.
                    self::flag_for_review( $folder, $name, $id );
                }
            }
        }
        return $ok;
    }

    /** True when another media item uses this public path. */
    private static function used_by_other( $id, $path ) {
        $relative = self::upload_relative( $path );
        if ( '' === $relative ) {
            return false;
        }
        $used = self::used_names( self::folder_of( $relative ) );
        if ( false === $used ) {
            return true; // Unknown: treat as not ours.
        }
        foreach ( (array) ( $used[ basename( $relative ) ] ?? array() ) as $owner ) {
            if ( (int) $owner !== (int) $id ) {
                return true;
            }
        }
        return false;
    }

    /** Same content as the fingerprint this photo kept. */
    private static function same_content( $path, array $history ) {
        return $history['sha1'] && is_file( $path ) && (int) filesize( $path ) === (int) $history['size']
            && hash_equals( (string) $history['sha1'], (string) sha1_file( $path ) );
    }

    private static function review_list() {
        $list = get_option( self::REVIEW, array() );
        return is_array( $list ) ? $list : array();
    }

    private static function flag_for_review( $folder, $name, $id ) {
        $key = ( '' === $folder ? '' : $folder . '/' ) . $name;
        $kept = get_option( self::KEPT, array() );
        if ( is_array( $kept ) && isset( $kept[ $key ] ) ) {
            list( , $root ) = self::uploads_roots();
            if ( $root && hash_equals( (string) $kept[ $key ], (string) sha1_file( $root . '/' . $key ) ) ) {
                return; // The administrator already chose to keep this exact file.
            }
        }
        $list = self::review_list();
        if ( ! isset( $list[ $key ] ) ) {
            $list[ $key ] = array( 'photo' => (int) $id, 'at' => time() );
            update_option( self::REVIEW, $list, false );
        }
    }

    private static function unflag( $folder, $name ) {
        $key = ( '' === $folder ? '' : $folder . '/' ) . $name;
        $list = self::review_list();
        if ( isset( $list[ $key ] ) ) {
            unset( $list[ $key ] );
            update_option( self::REVIEW, $list, false );
        }
    }

    private static function public_sources( $id, array $history, array $extra = array() ) {
        return array_values( array_unique( array_filter( array_merge( $extra, array( $history['source'], self::guid_path( $id ) ) ) ) ) );
    }

    private static function close_missing_attachment( $id, $source, $checkpoint, array $history ) {
        global $wpdb;
        if ( ! self::clean_public_copies( $id, self::public_sources( $id, $history, array( $source ) ), self::recorded_names( $id, $history ), $history, array( self::month_folder( $id ) ) ) ) {
            return false;
        }
        if ( false === yatoon_db_update(
            $wpdb->prefix . 'yatoon_bookings',
            array( 'design_image_url' => null, 'design_upload_token' => null ),
            array( 'design_attachment_id' => $id )
        ) ) {
            return false;
        }
        $missing = array( 'source' => (string) $source );
        if ( $missing !== get_post_meta( $id, self::MISSING, true ) && ! update_post_meta( $id, self::MISSING, wp_slash( $missing ) ) ) {
            return false;
        }
        return self::mark_private( $id ) && ( ! $checkpoint || (bool) delete_post_meta( $id, self::LEGACY_SOURCE ) );
    }

    private static function migrate_attachment( $id, $base ) {
        global $wpdb;
        $attached = get_attached_file( $id, true ) ?: self::legacy_metadata_path( $id );
        $old = (string) get_post_meta( $id, self::LEGACY_SOURCE, true );
        $missing = get_post_meta( $id, self::MISSING, true );
        $missing_source = is_array( $missing ) ? (string) ( $missing['source'] ?? '' ) : '';
        $history = self::history( $id );
        $private_flag = '1' === (string) get_post_meta( $id, '_yatoon_design_private', true );
        $in_private = (bool) self::private_file_directory( $attached, $base );
        $in_uploads = $attached && '' !== self::upload_relative( $attached );
        $attached_missing = ! $attached || self::file_is_missing( $attached );

        if ( ! $old && $in_private && $private_flag && ! $attached_missing ) {
            if ( $missing ) {
                if ( ! $history['source'] && '' !== self::upload_relative( $missing_source ) ) {
                    $history['source'] = $missing_source;
                    if ( ! self::save_history( $id, $history ) ) {
                        return false;
                    }
                }
                // The private file is back (for example from a backup): show the photo again.
                $url = delete_post_meta( $id, self::MISSING ) ? self::attachment_url( '', $id ) : '';
                if ( ! $url || false === yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', array( 'design_image_url' => $url ), array( 'design_attachment_id' => $id ) ) ) {
                    return false;
                }
            }
            // Finished photo: only look for public copies, for example after a backup restore.
            return self::fingerprint( $id, $attached, $history )
                && self::clean_public_copies( $id, self::public_sources( $id, $history ), self::recorded_names( $id, $history ), $history, array( self::month_folder( $id ) ) );
        }
        if ( ! $old && ! $missing && $in_private && $private_flag ) {
            // The private copy is gone: rebuild it only from a public original proven to be this photo.
            foreach ( self::public_sources( $id, $history ) as $candidate ) {
                if ( self::same_content( $candidate, $history ) && ! self::used_by_other( $id, $candidate ) ) {
                    $old = $candidate;
                    break;
                }
            }
            if ( ! $old ) {
                // Older migrations may have removed the fingerprint and thumbnail metadata.
                // List the known original and any matching variants without deleting them, then close
                // the photo as missing so no broken link stays in a booking. If the private file
                // returns later (for example from a backup), the photo is shown again.
                return self::clean_public_copies( $id, self::public_sources( $id, $history ), self::recorded_names( $id, $history ), $history, array(), true )
                    && self::close_missing_attachment( $id, '', false, $history );
            }
            if ( ! update_post_meta( $id, self::LEGACY_SOURCE, wp_slash( $old ) ) ) {
                return false;
            }
        }

        if ( ! $old && $missing && $attached_missing && $missing_source ) {
            // Closed as missing, and a file is back at its old public path (for example from a backup).
            if ( self::used_by_other( $id, $missing_source ) || ! self::same_content( $missing_source, $history ) ) {
                return self::clean_public_copies(
                    $id,
                    self::public_sources( $id, $history, array( $missing_source ) ),
                    self::recorded_names( $id, $history ),
                    $history,
                    array(),
                    true
                );
            }
            if ( ! update_post_meta( $id, self::LEGACY_SOURCE, wp_slash( $missing_source ) ) ) {
                return false;
            }
            $old = $missing_source;
        }

        if ( $attached_missing ) {
            // Only close photos whose file was in private storage or the uploads folder; anything else
            // (for example a site moved to another path) is left for a later retry.
            if ( $attached && ! $in_private && ! $in_uploads ) {
                return false;
            }
            $source = $old ?: ( $missing_source ?: ( $in_uploads ? $attached : '' ) );
            if ( ! $source || self::file_is_missing( $source ) || self::used_by_other( $id, $source )
                || ( $history['sha1'] && ! self::same_content( $source, $history ) ) ) {
                return self::close_missing_attachment( $id, $source, (bool) $old, $history );
            }
        }

        if ( ! $old ) {
            if ( ! $in_uploads ) {
                return $in_private && $private_flag; // Already private and not a public upload: nothing to move.
            }
            $old = $attached;
            if ( is_link( $old ) || ! update_post_meta( $id, self::LEGACY_SOURCE, wp_slash( $old ) ) ) {
                return false;
            }
        }

        // Copy into private storage when the move has not happened yet, or when the private copy
        // was lost while the original (proven above) is still public.
        if ( $attached_missing || wp_normalize_path( $attached ) === wp_normalize_path( $old ) ) {
            $extension = strtolower( pathinfo( $old, PATHINFO_EXTENSION ) );
            $real_old = realpath( $old );
            if ( ! $real_old || '' === self::upload_relative( $old ) || is_link( $old ) || ! is_file( $real_old )
                || ! in_array( $extension, array( 'jpg', 'jpeg', 'png', 'gif', 'webp' ), true ) ) {
                return false;
            }
            $target = self::owned_directory();
            if ( is_wp_error( $target ) ) { return false; }
            $destination = $target . '/' . wp_generate_uuid4() . '.' . $extension;
            if ( ! copy( $real_old, $destination ) ) {
                return false;
            }
            chmod( $destination, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restricts a local private file.
            if ( ! update_attached_file( $id, wp_slash( $destination ) ) ) {
                wp_delete_file( $destination );
                return false;
            }
            $attached = $destination;
        }

        $real = realpath( $attached );
        if ( ! $real || ! self::private_file_directory( $real, $base ) || ! is_file( $real ) || is_link( $attached ) ) {
            return false;
        }
        // Keep where the public copy was, its thumbnails and its fingerprint before WordPress image data is removed.
        $history['source'] = $old;
        $history['names'] = self::recorded_names( $id, $history );
        if ( ! self::save_history( $id, $history ) || ! self::fingerprint( $id, $real, $history ) ) {
            return false;
        }
        if ( ! self::mark_private( $id )
            || ( get_post_meta( $id, self::MISSING, true ) && ! delete_post_meta( $id, self::MISSING ) ) ) {
            return false;
        }
        $url = self::attachment_url( '', $id );
        if ( ! $url || false === yatoon_db_update( $wpdb->prefix . 'yatoon_bookings', array( 'design_image_url' => $url ), array( 'design_attachment_id' => $id ) )
            || ! self::clean_public_copies( $id, self::public_sources( $id, $history, array( $old ) ), $history['names'], $history ) ) {
            return false;
        }
        delete_post_meta( $id, '_wp_attachment_metadata' );
        delete_post_meta( $id, '_wp_attachment_backup_sizes' );
        return (bool) delete_post_meta( $id, self::LEGACY_SOURCE );
    }

    private static function mark_private( $id ) {
        if ( 'private' !== get_post_status( $id ) && ! self::update_attachment( array( 'ID' => $id, 'post_status' => 'private' ) ) ) {
            return false;
        }
        return '1' === (string) get_post_meta( $id, '_yatoon_design_private', true ) || (bool) update_post_meta( $id, '_yatoon_design_private', '1' );
    }

    private static function update_attachment( array $fields ) {
        $saved = wp_update_post( $fields, true );
        return ! is_wp_error( $saved ) && (int) $saved === (int) $fields['ID'];
    }

    private static function schedule_batch( $hook, $delay = 60 ) {
        if ( ! wp_next_scheduled( $hook ) ) {
            wp_schedule_single_event( time() + $delay, $hook );
        }
    }

    private static function batch_state( $option ) {
        return (array) get_option( $option, array() ) + array( 'cursor' => 0, 'retry' => false, 'done' => false, 'passes' => 0, 'retry_after' => 0 );
    }

    /**
     * Finish the pass before retrying failed rows so one inaccessible photo
     * cannot block later photos. A failed pass never gets the completion marker.
     */
    private static function save_batch( $option, $hook, array $state, $count, $wait = 0 ) {
        if ( $count < 50 ) {
            $passes = $state['retry'] ? min( 6, (int) $state['passes'] + 1 ) : 0;
            // After six failed passes, retry daily so a later permissions fix can take effect.
            $delay = max( $wait, $passes >= 6 ? DAY_IN_SECONDS : HOUR_IN_SECONDS );
            $done = ! $state['retry'] && ! $wait;
            $state = array( 'cursor' => 0, 'retry' => false, 'done' => $done, 'passes' => $passes, 'retry_after' => $done ? 0 : time() + $delay );
            update_option( $option, $state, false );
            if ( ! $done ) {
                self::schedule_batch( $hook, $delay );
            }
        } else {
            $state['retry_after'] = 0;
            update_option( $option, $state, false );
            self::schedule_batch( $hook );
        }
        return $state['done'];
    }

    public static function migrate() {
        $state = self::batch_state( self::MIGRATION );
        if ( $state['done'] || YATOON_Reliability::maintenance_busy() ) {
            return;
        }
        $lock = YATOON_Reliability::lock( 'backup-privacy', 0 );
        if ( is_wp_error( $lock ) ) {
            return;
        }
        try {
            global $wpdb;
            $state = self::batch_state( self::MIGRATION );
            $hook = 'yatoon_private_design_migrate_batch';
            $ids = (array) yatoon_db_get_col( $wpdb->prepare(
                "SELECT p.ID FROM {$wpdb->posts} p
                 WHERE p.ID > %d AND p.post_type = 'attachment' AND p.post_status IN ('inherit','private')
                 AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} t WHERE t.post_id = p.ID AND t.meta_key = '_yatoon_design_upload_token')
                 ORDER BY p.ID LIMIT 50",
                $state['cursor']
            ) );
            if ( $wpdb->last_error ) {
                self::schedule_batch( $hook, HOUR_IN_SECONDS );
                return;
            }
            if ( $ids ) {
                $base = self::directory();
                if ( is_wp_error( $base ) ) {
                    update_option( 'yatoon_private_design_error', $base->get_error_message(), false );
                    self::schedule_batch( $hook, HOUR_IN_SECONDS );
                    return;
                }
                foreach ( $ids as $id ) {
                    $id = (int) $id;
                    $photo_lock = YATOON_Reliability::lock( 'design-photo-' . $id, 0 );
                    if ( is_wp_error( $photo_lock ) ) {
                        $state['retry'] = true;
                    } else {
                        try {
                            if ( get_post_status( $id ) && ! self::migrate_attachment( $id, $base ) ) {
                                $state['retry'] = true;
                            }
                        } finally {
                            YATOON_Reliability::unlock( $photo_lock );
                        }
                    }
                    $state['cursor'] = $id;
                }
            }
            if ( $state['retry'] ) {
                update_option( 'yatoon_private_design_error', __( 'Some reference photos could not be moved to private storage or removed from their old location. Check file permissions. Yatoon will retry.', 'yatoon-booking-system' ), false );
            }
            if ( self::save_batch( self::MIGRATION, $hook, $state, count( $ids ) ) && ! $state['retry'] ) {
                delete_option( 'yatoon_private_design_error' );
            }
        } finally {
            YATOON_Reliability::unlock( $lock );
        }
    }

    /** Readable stored name: yd_<appointment date>_<time>_b<booking id>.ext. No personal data; the customer's own file name is never kept. */
    public static function readable_name( $booking_id, $start, $extension ) {
        $when = preg_match( '/(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/', (string) $start, $m ) ? $m[1] . '-' . $m[2] . '-' . $m[3] . '_' . $m[4] . $m[5] : current_time( 'Y-m-d_Hi' );
        $ref = absint( $booking_id ) ? 'b' . absint( $booking_id ) : 'p' . substr( wp_generate_password( 6, false, false ), 0, 4 );
        return 'yd_' . $when . '_' . $ref . '.' . strtolower( $extension );
    }

    /** Already in the current format (an earlier build used customer names; those are renamed again). */
    public static function is_final_name( $basename ) {
        return 1 === preg_match( '/^yd_\d{4}-\d{2}-\d{2}_\d{4}_(?:b\d+|p[A-Za-z0-9]{4})(?:-\d+)?\.(?:jpg|jpeg|png|gif|webp)$/iD', (string) $basename );
    }

    /** Keep the current file until the attachment points to its replacement. */
    public static function rename_attachment( $id, $booking_id, $start ) {
        $id = absint( $id );
        $lock = YATOON_Reliability::lock( 'design-photo-' . $id, 0 );
        if ( is_wp_error( $lock ) ) {
            return false;
        }
        try {
            $base = self::directory( false );
            $attached = get_attached_file( $id, true );
            $old = $attached ? realpath( $attached ) : false;
            if ( ! $old || ! self::private_file_directory( $old, $base ) || ! is_file( $old )
                || is_link( $attached ) || ! get_post_meta( $id, '_yatoon_design_private', true ) ) {
                return false;
            }
            $name = basename( $old );
            $previous = (string) get_post_meta( $id, self::RENAME_SOURCE, true );
            if ( ! self::is_final_name( $name ) ) {
                $extension = strtolower( pathinfo( $old, PATHINFO_EXTENSION ) );
                if ( ! in_array( $extension, array( 'jpg', 'jpeg', 'png', 'gif', 'webp' ), true ) ) {
                    return false;
                }
                $target = self::owned_directory();
                if ( is_wp_error( $target ) ) { return false; }
                $name = wp_unique_filename( $target, self::readable_name( $booking_id, $start, $extension ) );
                $new = $target . DIRECTORY_SEPARATOR . $name;
                if ( ! $previous ) {
                    if ( ! update_post_meta( $id, self::RENAME_SOURCE, wp_slash( $old ) ) ) {
                        return false;
                    }
                    $previous = $old;
                }
                if ( ! copy( $old, $new ) ) {
                    return false;
                }
                chmod( $new, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restricts a local private file.
                if ( ! update_attached_file( $id, wp_slash( $new ) ) ) {
                    wp_delete_file( $new );
                    return false;
                }
            }
            if ( $previous ) {
                $previous_root = self::private_file_directory( $previous, $base );
                if ( ! $previous_root || ! self::remove_file( $previous, $previous_root ) || ! delete_post_meta( $id, self::RENAME_SOURCE ) ) {
                    return false;
                }
            }
            $title = pathinfo( $name, PATHINFO_FILENAME );
            return $title === get_post_field( 'post_title', $id, 'raw' ) || self::update_attachment( array( 'ID' => $id, 'post_title' => $title ) );
        } finally {
            YATOON_Reliability::unlock( $lock );
        }
    }

    public static function rename_existing() {
        if ( self::batch_state( self::NAMES )['done'] || YATOON_Reliability::maintenance_busy() ) {
            return;
        }
        $lock = YATOON_Reliability::lock( 'backup-privacy', 0 );
        if ( is_wp_error( $lock ) ) {
            return;
        }
        try {
            global $wpdb;
            $state = self::batch_state( self::NAMES );
            $hook = 'yatoon_design_rename_batch';
            $rows = (array) yatoon_db_get_results( $wpdb->prepare(
                "SELECT b.id, b.start_time, b.design_attachment_id FROM {$wpdb->prefix}yatoon_bookings b
                 INNER JOIN {$wpdb->posts} p ON p.ID = b.design_attachment_id AND p.post_type = 'attachment'
                 WHERE b.id > %d AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} f WHERE f.post_id = p.ID AND f.meta_key = '_yatoon_design_private' AND f.meta_value = '1')
                 ORDER BY b.id LIMIT 50",
                $state['cursor']
            ) );
            if ( $wpdb->last_error ) {
                self::schedule_batch( $hook, HOUR_IN_SECONDS );
                return;
            }
            foreach ( $rows as $row ) {
                $id = (int) $row->design_attachment_id;
                $file = get_attached_file( $id, true );
                if ( get_post_meta( $id, self::MISSING, true )
                    || ( $file && self::file_is_missing( $file ) && ! get_post_meta( $id, self::RENAME_SOURCE, true ) ) ) {
                    $state['cursor'] = (int) $row->id;
                    continue;
                }
                if ( ! self::rename_attachment( $id, (int) $row->id, $row->start_time ) ) {
                    $state['retry'] = true;
                }
                $state['cursor'] = (int) $row->id;
            }
            $migration = self::batch_state( self::MIGRATION );
            $wait = $migration['done'] ? 0 : max( HOUR_IN_SECONDS, (int) $migration['retry_after'] - time() );
            self::save_batch( self::NAMES, $hook, $state, count( $rows ), $wait );
        } finally {
            YATOON_Reliability::unlock( $lock );
        }
    }

    /** Keep the attachment and booking references available when removing a photo fails. */
    public static function before_delete_attachment( $delete, $post ) {
        if ( null !== $delete ) {
            return $delete;
        }
        $id = (int) $post->ID;
        $private = get_post_meta( $id, '_yatoon_design_private', true );
        if ( ! $private && ! get_post_meta( $id, '_yatoon_design_upload_token', true ) ) {
            return $delete;
        }
        $lock = YATOON_Reliability::lock( 'design-photo-' . $id, 0 );
        if ( is_wp_error( $lock ) ) {
            return false;
        }
        try {
            $path = get_attached_file( $id, true );
            $history = self::history( $id );
            $missing = get_post_meta( $id, self::MISSING, true );
            $sources = array(
                (string) get_post_meta( $id, self::LEGACY_SOURCE, true ),
                is_array( $missing ) ? (string) ( $missing['source'] ?? '' ) : '',
            );
            $in_uploads = $path && '' !== self::upload_relative( $path );
            if ( $in_uploads ) {
                $sources[] = $path; // A photo not moved yet: its own public file.
            }
            $base = self::directory( false );
            $private_root = self::private_file_directory( $path, $base );
            if ( $path && ! $in_uploads && ! $private_root ) {
                return false;
            }
            // Read the fingerprint from the file before anything is removed.
            if ( ! self::fingerprint( $id, $path, $history ) ) {
                return false;
            }
            if ( ! self::clean_public_copies( $id, self::public_sources( $id, $history, $sources ), self::recorded_names( $id, $history ), $history, array( self::month_folder( $id ) ) ) ) {
                return false;
            }
            if ( ! $path || $in_uploads ) {
                return $delete; // WordPress removes anything left in the uploads folder itself.
            }
            $previous = (string) get_post_meta( $id, self::RENAME_SOURCE, true );
            if ( $previous ) {
                $previous_root = self::private_file_directory( $previous, $base );
                if ( ! $previous_root || ! self::remove_file( $previous, $previous_root ) ) {
                    return false;
                }
            }
            return self::remove_file( $path, $private_root ) ? $delete : false;
        } finally {
            YATOON_Reliability::unlock( $lock );
        }
    }

    /** Sweep eligible files in filename order, resuming after the last checked name. */
    public static function sweep_unreferenced() {
        if ( YATOON_Reliability::maintenance_busy() ) {
            return;
        }
        $directory = self::owned_directory( false );
        if ( is_wp_error( $directory ) ) {
            return;
        }
        $lock = YATOON_Reliability::lock( 'backup-privacy', 0 );
        if ( is_wp_error( $lock ) ) {
            return;
        }
        try {
            global $wpdb;
            $cursor = (string) get_option( self::SWEEP_CURSOR, '' );
            $paths = glob( $directory . '/*' );
            if ( false === $paths ) {
                return;
            }
            sort( $paths, SORT_STRING );
            $checked = 0;
            $cutoff = time() - 3 * DAY_IN_SECONDS;
            foreach ( $paths as $path ) {
                $name = basename( $path );
                if ( strcmp( $name, $cursor ) <= 0 || is_link( $path ) || ! is_file( $path )
                    || ! preg_match( '/^(?:[a-f0-9-]{36}|yd_.+)\.(?:jpg|jpeg|png|gif|webp)$/iDu', $name ) ) {
                    continue;
                }
                $modified = filemtime( $path );
                if ( false === $modified || $modified > $cutoff ) {
                    continue;
                }
                if ( $checked >= 500 ) {
                    update_option( self::SWEEP_CURSOR, $cursor, false );
                    self::schedule_batch( 'yatoon_design_sweep_batch' );
                    return;
                }
                $normalized = wp_normalize_path( $path );
                $relative = wp_normalize_path( _wp_relative_upload_path( $normalized ) );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- check attachment ownership before deletion.
                $used = $wpdb->get_var( $wpdb->prepare(
                    "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND REPLACE(meta_value, CHAR(92), '/') IN (%s, %s) LIMIT 1",
                    $normalized, $relative
                ) );
                if ( $wpdb->last_error ) {
                    update_option( self::SWEEP_CURSOR, $cursor, false );
                    self::schedule_batch( 'yatoon_design_sweep_batch', HOUR_IN_SECONDS );
                    return;
                }
                if ( ! $used ) {
                    self::remove_file( $path, $directory );
                }
                $cursor = $name;
                ++$checked;
            }
            delete_option( self::SWEEP_CURSOR );
        } finally {
            YATOON_Reliability::unlock( $lock );
        }
    }

    public static function schedule_migrations() {
        $migration = self::batch_state( self::MIGRATION );
        if ( ! $migration['done'] ) {
            self::schedule_batch( 'yatoon_private_design_migrate_batch', max( 60, (int) $migration['retry_after'] - time() ) );
        }
        $names = self::batch_state( self::NAMES );
        if ( ! $names['done'] ) {
            self::schedule_batch( 'yatoon_design_rename_batch', max( 120, (int) $names['retry_after'] - time() ) );
        }
    }

    /** Reopen completed passes under the same lock used by migration and restore. */
    public static function recheck() {
        if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_die( esc_html__( 'You are not allowed to perform this action.', 'yatoon-booking-system' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'yatoon_recheck_design_photos' );
        if ( YATOON_Reliability::maintenance_busy() ) {
            wp_die( esc_html__( 'Photo maintenance is busy. Please try again after the current operation finishes.', 'yatoon-booking-system' ), '', array( 'response' => 409 ) );
        }
        $lock = YATOON_Reliability::lock( 'backup-privacy', 0 );
        if ( is_wp_error( $lock ) ) {
            wp_die( esc_html__( 'Photo maintenance is busy. Please try again after the current operation finishes.', 'yatoon-booking-system' ), '', array( 'response' => 409 ) );
        }
        try {
            $state = array( 'cursor' => 0, 'retry' => false, 'done' => false, 'passes' => 0, 'retry_after' => 0 );
            foreach ( array( self::MIGRATION, self::NAMES ) as $option ) {
                update_option( $option, $state, false );
                if ( get_option( $option ) !== $state ) {
                    wp_die( esc_html__( 'The photo check could not be started. Please try again.', 'yatoon-booking-system' ), '', array( 'response' => 500 ) );
                }
            }
            // Clear backoff from an earlier failed pass, then schedule crash-safe continuations.
            wp_clear_scheduled_hook( 'yatoon_private_design_migrate_batch' );
            wp_clear_scheduled_hook( 'yatoon_design_rename_batch' );
            self::schedule_migrations();
        } finally {
            YATOON_Reliability::unlock( $lock );
        }
        // Run the first bounded batch now; larger libraries continue through WP-Cron.
        self::migrate();
        self::rename_existing();
        wp_safe_redirect( admin_url( 'tools.php?page=yatoon-photo-privacy#yatoon-photo-check' ) );
        exit;
    }

    /** Always available, including Free/local profiles without Operations Center. */
    public static function add_recheck_page() {
        add_management_page(
            __( 'Reference photo privacy', 'yatoon-booking-system' ),
            'Yatoon — ' . __( 'Reference photo privacy', 'yatoon-booking-system' ),
            'manage_options',
            'yatoon-photo-privacy',
            array( __CLASS__, 'render_recheck_page' )
        );
    }

    public static function render_recheck_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You are not allowed to perform this action.', 'yatoon-booking-system' ), '', array( 'response' => 403 ) );
        }
        echo '<div class="wrap"><h1>' . esc_html__( 'Yatoon Booking', 'yatoon-booking-system' ) . '</h1>';
        self::render_recheck();
        echo '</div>';
    }

    public static function render_recheck() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $migration = self::batch_state( self::MIGRATION );
        $names = self::batch_state( self::NAMES );
        $error = get_option( 'yatoon_private_design_error' );
        ?>
        <section class="yatoon-ops-panel" id="yatoon-photo-check">
            <h2><?php esc_html_e( 'Reference photo privacy', 'yatoon-booking-system' ); ?></h2>
            <p><?php esc_html_e( 'After restoring photo backups, recheck reference photos to move recovered originals into private storage and remove known public copies and thumbnails. You can run this again even after an earlier check completed.', 'yatoon-booking-system' ); ?></p>
            <p role="status"><?php
                if ( $error ) {
                    echo esc_html( $error );
                } elseif ( $migration['done'] && $names['done'] ) {
                    if ( ! self::review_list() ) {
                        esc_html_e( 'The last photo check completed. Recheck after restoring a backup.', 'yatoon-booking-system' );
                    }
                } else {
                    esc_html_e( 'Photo checks are pending or running. Larger libraries continue in scheduled batches. Refresh this page to see the result.', 'yatoon-booking-system' );
                }
            ?></p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'yatoon_recheck_design_photos' ); ?>
                <input type="hidden" name="action" value="yatoon_recheck_design_photos">
                <button type="submit" class="button button-secondary"><?php esc_html_e( 'Recheck reference photos', 'yatoon-booking-system' ); ?></button>
            </form>
            <?php self::render_review_list(); ?>
        </section>
        <?php
    }


    /** Files that look like copies of a reference photo but could not be proven: listed for an administrator. */
    private static function render_review_list() {
        list( , $root ) = self::uploads_roots();
        $list = self::review_list();
        $changed = false;
        foreach ( array_keys( $list ) as $key ) {
            if ( $root && ( '' === self::upload_relative( $root . '/' . $key ) || self::file_is_missing( $root . '/' . $key ) ) ) {
                unset( $list[ $key ] ); // Already gone.
                $changed = true;
            }
        }
        if ( $changed ) {
            update_option( self::REVIEW, $list, false );
        }
        if ( ! $list ) {
            return;
        }
        $uploads = wp_get_upload_dir();
        echo '<h3>' . esc_html__( 'Files to check', 'yatoon-booking-system' ) . '</h3>';
        echo '<p>' . esc_html__( 'These public files look like copies of customer reference photos, but Yatoon could not prove it, so it did not delete them. Open each one. Delete it if it is a customer photo, or keep it if it belongs to your website. Files used by your media library are never listed or deleted.', 'yatoon-booking-system' ) . '</p>';
        echo '<table class="widefat striped"><tbody>';
        foreach ( $list as $key => $item ) {
            $url = trailingslashit( (string) $uploads['baseurl'] ) . implode( '/', array_map( 'rawurlencode', explode( '/', $key ) ) );
            echo '<tr><td><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $key ) . '</a></td><td style="white-space:nowrap">';
            foreach ( array( 'delete' => __( 'Delete file', 'yatoon-booking-system' ), 'keep' => __( 'Keep file', 'yatoon-booking-system' ) ) as $choice => $label ) {
                echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline;margin-left:6px">';
                wp_nonce_field( 'yatoon_design_review_' . md5( $key ) );
                echo '<input type="hidden" name="action" value="yatoon_design_review"><input type="hidden" name="file" value="' . esc_attr( $key ) . '"><input type="hidden" name="choice" value="' . esc_attr( $choice ) . '">';
                echo '<button type="submit" class="button' . ( 'delete' === $choice ? ' button-link-delete' : '' ) . '">' . esc_html( $label ) . '</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    public static function review_action() {
        if ( ! current_user_can( 'manage_options' ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
            wp_die( esc_html__( 'You are not allowed to perform this action.', 'yatoon-booking-system' ), '', array( 'response' => 403 ) );
        }
        $key = sanitize_text_field( wp_unslash( $_POST['file'] ?? '' ) );
        check_admin_referer( 'yatoon_design_review_' . md5( $key ) );
        $lock = YATOON_Reliability::lock( 'backup-privacy', 0 );
        if ( is_wp_error( $lock ) ) {
            wp_die( esc_html__( 'Photo maintenance is busy. Please try again after the current operation finishes.', 'yatoon-booking-system' ), '', array( 'response' => 409, 'back_link' => true ) );
        }
        $failed = false;
        try {
            $list = self::review_list();
            // Only act on files listed for review. A failed operation leaves its entry available.
            if ( isset( $list[ $key ] ) ) {
                list( , $root ) = self::uploads_roots();
                $choice = $_POST['choice'] ?? '';
                $folder = self::folder_of( $key );
                $name = basename( $key );
                $path = $root . '/' . $key;
                if ( ! $root || 0 !== validate_file( $key ) || '' === self::upload_relative( $path ) ) {
                    $failed = true;
                } elseif ( 'delete' === $choice ) {
                    $used = self::used_names( $folder );
                    $failed = false === $used || ! empty( $used[ $name ] ) || ! self::remove_file( $path, $root );
                } elseif ( 'keep' === $choice ) {
                    if ( self::file_is_missing( $path ) ) {
                        $fingerprint = ''; // Already gone: there is nothing to keep, just clear the entry.
                    } else {
                        $fingerprint = is_file( $path ) && ! is_link( $path ) ? @sha1_file( $path ) : false;
                        $failed = ! $fingerprint;
                    }
                    $kept = (array) get_option( self::KEPT, array() );
                    if ( ! $failed && '' !== $fingerprint && ( $kept[ $key ] ?? '' ) !== $fingerprint ) {
                        $kept[ $key ] = $fingerprint;
                        $failed = ! update_option( self::KEPT, $kept, false );
                    }
                } else {
                    $failed = true;
                }
                if ( ! $failed ) {
                    self::unflag( $folder, $name );
                }
            }
        } finally {
            YATOON_Reliability::unlock( $lock );
        }
        if ( $failed ) {
            $message = 'delete' === $choice
                ? __( 'A reference photo could not be deleted. Check file permissions and retry.', 'yatoon-booking-system' )
                : __( 'Your choice for this reference photo could not be saved. Please try again.', 'yatoon-booking-system' );
            wp_die( esc_html( $message ), '', array( 'response' => 409, 'back_link' => true ) );
        }
        wp_safe_redirect( admin_url( 'tools.php?page=yatoon-photo-privacy#yatoon-photo-check' ) );
        exit;
    }

    public static function cleanup_orphans() {
        // The configured parent may contain unrelated files. Only sweep the per-site directory.
        $directory = self::owned_directory( false );
        if ( is_wp_error( $directory ) ) { return; }
        foreach ( (array) glob( $directory . '/*' ) as $path ) {
            if ( ! is_link( $path ) && is_file( $path ) && preg_match( '/^(?:[a-f0-9-]{36}|yd_.+)\.(?:jpg|jpeg|png|gif|webp)$/iDu', basename( $path ) ) ) { wp_delete_file( $path ); }
        }
        if ( ! defined( 'YATOON_PRIVATE_UPLOAD_DIR' ) && ! (array) glob( $directory . '/*' ) ) { rmdir( $directory ); } // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Removes an empty plugin-owned directory; WP_Filesystem may request FTP credentials.
    }
    public static function notice() {
        if ( current_user_can( 'manage_options' ) && get_option( 'yatoon_private_design_error' ) ) {
            echo '<div class="notice notice-error"><p>' . esc_html( get_option( 'yatoon_private_design_error' ) ) . '</p></div>';
        }
        if ( current_user_can( 'manage_options' ) && self::review_list() && 'tools_page_yatoon-photo-privacy' !== ( function_exists( 'get_current_screen' ) && get_current_screen() ? get_current_screen()->id : '' ) ) {
            echo '<div class="notice notice-warning"><p>' . esc_html__( 'Some public files may be copies of customer reference photos. Please check them.', 'yatoon-booking-system' ) . ' <a href="' . esc_url( admin_url( 'tools.php?page=yatoon-photo-privacy#yatoon-photo-check' ) ) . '">' . esc_html__( 'Check files', 'yatoon-booking-system' ) . '</a></p></div>';
        }
    }
    public static function policy() {
        if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
            wp_add_privacy_policy_content( __( 'Yatoon Booking', 'yatoon-booking-system' ), '<p>' . esc_html__( 'Appointment reference photos are stored outside the public website and displayed through private access links. Unused uploads expire after two days. Approved privacy erasure and configured retention remove the photos and invalidate historical booking snapshots. Unresolved payments may be retained until reconciliation. The business is responsible for its own external backups and copies held by connected providers.', 'yatoon-booking-system' ) . '</p>' );
        }
    }
}
add_action( 'admin_post_yatoon_delete_booking_photo', array( 'YATOON_Private_Designs', 'delete_booking_photo_request' ) );
add_action( 'admin_notices', array( 'YATOON_Private_Designs', 'booking_photo_notice' ) );
add_action( 'wp_ajax_yatoon_design_image', array( 'YATOON_Private_Designs', 'serve' ) );
add_action( 'wp_ajax_nopriv_yatoon_design_image', array( 'YATOON_Private_Designs', 'serve' ) );
add_filter( 'wp_get_attachment_url', array( 'YATOON_Private_Designs', 'attachment_url' ), 10, 2 );
add_action( 'yatoon_private_design_migrate_batch', array( 'YATOON_Private_Designs', 'migrate' ) );
add_action( 'admin_notices', array( 'YATOON_Private_Designs', 'notice' ) );
add_action( 'admin_init', array( 'YATOON_Private_Designs', 'policy' ) );
add_action( 'yatoon_design_rename_batch', array( 'YATOON_Private_Designs', 'rename_existing' ) );
add_filter( 'pre_delete_attachment', array( 'YATOON_Private_Designs', 'before_delete_attachment' ), PHP_INT_MAX, 2 );
add_action( 'yatoon_cleanup_design_uploads', array( 'YATOON_Private_Designs', 'sweep_unreferenced' ), 20 );
add_action( 'yatoon_design_sweep_batch', array( 'YATOON_Private_Designs', 'sweep_unreferenced' ) );
add_action( 'init', array( 'YATOON_Private_Designs', 'schedule_migrations' ) );

add_action( 'admin_post_yatoon_recheck_design_photos', array( 'YATOON_Private_Designs', 'recheck' ) );
add_action( 'admin_post_yatoon_design_review', array( 'YATOON_Private_Designs', 'review_action' ) );

add_action( 'admin_menu', array( 'YATOON_Private_Designs', 'add_recheck_page' ) );
