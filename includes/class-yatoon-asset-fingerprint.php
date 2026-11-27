<?php
/**
 * Content-addressed frontend assets.
 *
 * WordPress busts caches with `?ver=`. A meaningful share of real salon hosting
 * strips it: LiteSpeed Cache ships a "Remove Query Strings" option, several
 * "speed up your site" plugins do the same, and a few CDN configurations drop
 * query strings on static files to raise their hit rate. On any of those sites
 * an updated stylesheet is simply never fetched, because as far as the browser
 * and the edge cache are concerned the URL did not change.
 *
 * That has been answered so far by renaming files by hand -- the category bar
 * shipped as `-423-path16`, then `-4721`; the theme overrides gained a second,
 * self-sufficient `yatoon-theme-armor-4723.css` that repeats rules it cannot
 * assume arrived. Both work, and neither scales: every future frontend fix
 * needs someone to remember to invent a new filename, and forgetting means the
 * fix silently does not reach exactly the sites that are hardest to debug.
 *
 * This resolves each asset to a copy whose filename contains a hash of its
 * contents, published under uploads/. The URL then changes if and only if the
 * bytes change, no query string is involved, and there is nothing left for an
 * optimiser to strip. Renaming files by hand stops being necessary.
 *
 * Failure is always downgrade-to-current-behaviour, never breakage: if uploads
 * is not writable, the copy cannot be made, or anything else goes wrong, the
 * caller gets the plugin-directory URL it would have used anyway and keeps its
 * `?ver=`. Sites that strip query strings are then exactly where they are today.
 *
 * @since 4.7.2 build 4750
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Asset_Fingerprint {

    const MAP_OPTION  = 'yatoon_asset_fingerprints';
    const SUBDIR      = 'yatoon-assets';
    const HASH_LENGTH = 12;

    /** @var array<string,array>|null Lazily loaded map, kept for the request. */
    private static $map = null;

    /** @var bool|null Cached writability probe. */
    private static $available = null;

    /**
     * Public URL for a plugin-relative asset.
     *
     * @param string $relative_path e.g. 'assets/css/frontend.min.css'
     * @return string Fingerprinted uploads URL, or the plugin URL unchanged.
     */
    public static function url( $relative_path ) {
        $relative_path = ltrim( (string) $relative_path, '/' );
        $fallback      = YATOON_PLUGIN_URL . $relative_path;

        if ( ! self::is_enabled() ) {
            return $fallback;
        }

        // Only ever publish stylesheets and scripts. Nothing else belongs in a
        // world-readable directory just to win a caching argument.
        $extension = strtolower( (string) pathinfo( $relative_path, PATHINFO_EXTENSION ) );
        if ( ! in_array( $extension, array( 'css', 'js' ), true ) ) {
            return $fallback;
        }
        if ( false !== strpos( $relative_path, '..' ) ) {
            return $fallback;
        }

        $source = YATOON_PLUGIN_DIR . $relative_path;
        if ( ! is_readable( $source ) ) {
            return $fallback;
        }

        $published = self::publish( $relative_path, $source );
        return $published ? $published : $fallback;
    }

    /**
     * Enqueue a stylesheet at its fingerprinted URL where possible.
     *
     * A fingerprinted URL carries no `?ver=`: the hash already identifies the
     * bytes, and leaving a version on would make the URL churn whenever a mtime
     * changed without the contents changing - re-downloading a file the browser
     * already had. When the fingerprint is unavailable the call degrades to a
     * plain wp_enqueue_style() with the version the caller supplied.
     *
     * @param string          $handle        Stylesheet handle.
     * @param string          $relative_path Plugin-relative path.
     * @param array           $deps          Dependencies.
     * @param string|bool     $fallback_ver  Version used only when not fingerprinted.
     */
    public static function enqueue_style( $handle, $relative_path, $deps = array(), $fallback_ver = false ) {
        $relative_path = ltrim( (string) $relative_path, '/' );
        $url           = self::url( $relative_path );
        $fingerprinted = ( $url !== YATOON_PLUGIN_URL . $relative_path );
        wp_enqueue_style( $handle, $url, $deps, $fingerprinted ? null : $fallback_ver );
    }

    /**
     * Script counterpart of enqueue_style().
     *
     * @param string      $handle        Script handle.
     * @param string      $relative_path Plugin-relative path.
     * @param array       $deps          Dependencies.
     * @param string|bool $fallback_ver  Version used only when not fingerprinted.
     * @param bool        $in_footer     Whether to print in the footer.
     */
    public static function enqueue_script( $handle, $relative_path, $deps = array(), $fallback_ver = false, $in_footer = true ) {
        $relative_path = ltrim( (string) $relative_path, '/' );
        $url           = self::url( $relative_path );
        $fingerprinted = ( $url !== YATOON_PLUGIN_URL . $relative_path );
        wp_enqueue_script( $handle, $url, $deps, $fingerprinted ? null : $fallback_ver, $in_footer );
    }

    /**
     * Whether a fingerprinted copy is worth attempting at all.
     *
     * Cached per request. `yatoon_use_fingerprinted_assets` turns the whole
     * mechanism off for a site that would rather serve straight from the plugin
     * directory - the fallback is the previous behaviour exactly.
     */
    public static function is_enabled() {
        if ( null !== self::$available ) {
            return self::$available;
        }
        if ( ! apply_filters( 'yatoon_use_fingerprinted_assets', true ) ) {
            self::$available = false;
            return false;
        }
        $uploads = wp_upload_dir();
        self::$available = empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) && ! empty( $uploads['baseurl'] );
        return self::$available;
    }

    /**
     * Return the published URL for one asset, creating the copy if needed.
     *
     * @return string Empty string when the caller should fall back.
     */
    private static function publish( $relative_path, $source ) {
        $mtime = (int) filemtime( $source );
        $size  = (int) filesize( $source );
        $map   = self::map();

        // The happy path is a pure option read: no hashing, no filesystem work
        // beyond the stat above, on the overwhelming majority of page loads.
        if ( isset( $map[ $relative_path ] ) ) {
            $entry = $map[ $relative_path ];
            if ( (int) ( $entry['mtime'] ?? 0 ) === $mtime
                && (int) ( $entry['size'] ?? -1 ) === $size
                && ! empty( $entry['file'] ) ) {
                $published = self::base_dir() . '/' . $entry['file'];
                if ( file_exists( $published ) ) {
                    return self::base_url() . '/' . $entry['file'];
                }
            }
        }

        $hash = md5_file( $source );
        if ( ! $hash ) {
            return '';
        }
        $hash = substr( $hash, 0, self::HASH_LENGTH );

        // frontend.min.css -> frontend.<hash>.min.css, so the extension and any
        // ".min" convention survive for anything inspecting the name.
        $basename  = basename( $relative_path );
        $extension = pathinfo( $basename, PATHINFO_EXTENSION );
        $stem      = substr( $basename, 0, strlen( $basename ) - strlen( $extension ) - 1 );
        $is_min    = ( '.min' === substr( $stem, -4 ) );
        if ( $is_min ) {
            $stem = substr( $stem, 0, -4 );
        }
        $published_name = $stem . '.' . $hash . ( $is_min ? '.min' : '' ) . '.' . $extension;
        $published_path = self::base_dir() . '/' . $published_name;

        if ( ! file_exists( $published_path ) && ! self::copy_asset( $source, $published_path ) ) {
            return '';
        }

        self::remember( $relative_path, array(
            'file'  => $published_name,
            'hash'  => $hash,
            'mtime' => $mtime,
            'size'  => $size,
            'stem'  => $stem,
        ) );

        return self::base_url() . '/' . $published_name;
    }

    /**
     * Copy through WP_Filesystem, creating the directory on first use.
     *
     * WP_Filesystem rather than copy() because the free package is checked by
     * WordPress.org's Plugin Check, which rejects direct filesystem calls, and
     * because a host using an FTP or SSH transport should still work.
     */
    private static function copy_asset( $source, $destination ) {
        global $wp_filesystem;

        $directory = self::base_dir();
        if ( ! wp_mkdir_p( $directory ) ) {
            return false;
        }

        if ( ! function_exists( 'WP_Filesystem' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if ( ! $wp_filesystem ) {
            WP_Filesystem();
        }
        if ( ! $wp_filesystem ) {
            return false;
        }

        $contents = $wp_filesystem->get_contents( $source );
        if ( false === $contents ) {
            return false;
        }

        // Write beside the target and move into place, so a request that arrives
        // mid-write never links a half-written stylesheet. Two requests racing
        // here both produce identical bytes, because the name is the hash.
        $temporary = $destination . '.' . wp_generate_password( 6, false, false ) . '.tmp';
        if ( ! $wp_filesystem->put_contents( $temporary, $contents, FS_CHMOD_FILE ) ) {
            return false;
        }
        if ( ! $wp_filesystem->move( $temporary, $destination, true ) ) {
            $wp_filesystem->delete( $temporary );
            return file_exists( $destination );
        }
        return true;
    }

    /** Record the mapping and retire superseded copies of the same asset. */
    private static function remember( $relative_path, array $entry ) {
        $map = self::map();
        $previous = $map[ $relative_path ]['file'] ?? '';
        $map[ $relative_path ] = $entry;
        self::$map = $map;
        update_option( self::MAP_OPTION, $map, false );

        if ( $previous && $previous !== $entry['file'] ) {
            self::delete_published( $previous );
        }
    }

    private static function delete_published( $file_name ) {
        global $wp_filesystem;
        $path = self::base_dir() . '/' . $file_name;
        if ( ! file_exists( $path ) ) {
            return;
        }
        if ( ! function_exists( 'WP_Filesystem' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if ( ! $wp_filesystem ) {
            WP_Filesystem();
        }
        if ( $wp_filesystem ) {
            $wp_filesystem->delete( $path );
        }
    }

    private static function map() {
        if ( null === self::$map ) {
            $stored    = get_option( self::MAP_OPTION, array() );
            self::$map = is_array( $stored ) ? $stored : array();
        }
        return self::$map;
    }

    private static function base_dir() {
        $uploads = wp_upload_dir();
        return trailingslashit( $uploads['basedir'] ) . self::SUBDIR;
    }

    private static function base_url() {
        $uploads = wp_upload_dir();
        // Match the scheme of the current request so an https page never pulls a
        // stylesheet over http and loses it to mixed-content blocking.
        return set_url_scheme( trailingslashit( $uploads['baseurl'] ) . self::SUBDIR );
    }

    /**
     * Drop every published copy and the map.
     *
     * Runs on deactivation and whenever the build identifier changes, and is
     * safe to call at any time: these files are a cache, and a missing one is
     * simply republished on the next page view.
     *
     * The directory is emptied rather than only the files the map names. The
     * map and the directory can disagree - a restored database backup, a site
     * cloned to staging with uploads copied across, an option flushed by a
     * migration tool - and in every one of those cases the map-only version of
     * this method left copies on disk that nothing would ever remove again.
     * The directory is exclusively ours, so its contents are the truth.
     */
    public static function flush( $keep_recent = false ) {
        global $wp_filesystem;

        $directory = self::base_dir();

        if ( ! function_exists( 'WP_Filesystem' ) ) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        if ( ! $wp_filesystem ) {
            WP_Filesystem();
        }

        if ( $wp_filesystem && is_dir( $directory ) ) {
            $entries = $wp_filesystem->dirlist( $directory );
            if ( is_array( $entries ) ) {
                foreach ( $entries as $name => $details ) {
                    // Only ever remove what this class publishes, so a file that
                    // somehow ended up here by other means is left for a human.
                    if ( preg_match( '/\.(css|js|tmp)$/i', (string) $name ) ) {
                        // After an update, pages that are already open (or still
                        // in a page cache) keep requesting the previous copies,
                        // including files they load on demand. Keep those for a
                        // week so the open page keeps working; hashed names
                        // never collide with the new build's copies.
                        $modified = isset( $details['lastmodunix'] ) ? (int) $details['lastmodunix'] : 0;
                        if ( $keep_recent && $modified && $modified > time() - WEEK_IN_SECONDS ) {
                            continue;
                        }
                        $wp_filesystem->delete( $directory . '/' . $name );
                    }
                }
            }
        }

        self::$map = array();
        delete_option( self::MAP_OPTION );
    }
}
