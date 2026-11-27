<?php
/**
 * Optional WebP copies of service photos.
 *
 * When a service is saved with a PNG or JPEG from the media library, a 1024px-wide
 * WebP copy (quality 82) is made once and the service uses that copy. The original
 * upload is never changed or removed. Turn it off with the setting
 * "Convert service photos to WebP" or the `yatoon_service_webp_enabled` filter.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YATOON_Image_Optimizer {

	const MAX_WIDTH = 1024;
	const QUALITY   = 82;

	public static function enabled() {
		return (bool) apply_filters( 'yatoon_service_webp_enabled', '1' === (string) get_option( 'yatoon_service_images_webp', '1' ) );
	}

	/**
	 * Return the URL a service should use for this photo: a WebP copy when possible,
	 * otherwise the URL unchanged. Never throws and never returns an empty string
	 * for a non-empty input.
	 */
	public static function service_image_url( $url ) {
		$url = (string) $url;
		if ( '' === $url || ! self::enabled() ) {
			return $url;
		}
		try {
			$uploads = wp_get_upload_dir();
			if ( empty( $uploads['baseurl'] ) || 0 !== strpos( $url, $uploads['baseurl'] ) ) {
				return $url; // Only photos from this site's media library.
			}
			$attachment_id = attachment_url_to_postid( $url );
			if ( ! $attachment_id ) {
				return $url;
			}
			$mime = (string) get_post_mime_type( $attachment_id );
			if ( 'image/webp' === $mime ) {
				return $url;
			}
			if ( ! in_array( $mime, array( 'image/png', 'image/jpeg' ), true ) || ! wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ) ) {
				return $url;
			}

			// Reuse an earlier copy of the same photo.
			$existing_id = (int) get_post_meta( $attachment_id, '_yatoon_webp_copy_id', true );
			if ( $existing_id && wp_attachment_is_image( $existing_id ) ) {
				$existing_url = wp_get_attachment_url( $existing_id );
				if ( $existing_url ) {
					return $existing_url;
				}
			}

			$source = get_attached_file( $attachment_id );
			if ( ! $source || ! file_exists( $source ) ) {
				return $url;
			}
			$editor = wp_get_image_editor( $source );
			if ( is_wp_error( $editor ) ) {
				return $url;
			}
			$size = $editor->get_size();
			if ( ! empty( $size['width'] ) && $size['width'] > self::MAX_WIDTH ) {
				$editor->resize( self::MAX_WIDTH, null, false );
			}
			$editor->set_quality( self::QUALITY );

			$dir      = dirname( $source );
			$base     = pathinfo( $source, PATHINFO_FILENAME ) . '-webp';
			$filename = wp_unique_filename( $dir, $base . '.webp' );
			$saved    = $editor->save( trailingslashit( $dir ) . $filename, 'image/webp' );
			if ( is_wp_error( $saved ) || empty( $saved['path'] ) || ! file_exists( $saved['path'] ) ) {
				return $url;
			}
			// Keep the original if the WebP turned out larger.
			if ( filesize( $saved['path'] ) >= filesize( $source ) ) {
				wp_delete_file( $saved['path'] );
				update_post_meta( $attachment_id, '_yatoon_webp_copy_id', 0 );
				return $url;
			}

			$new_id = wp_insert_attachment(
				array(
					'post_mime_type' => 'image/webp',
					'post_title'     => get_the_title( $attachment_id ),
					'post_status'    => 'inherit',
				),
				$saved['path']
			);
			if ( is_wp_error( $new_id ) || ! $new_id ) {
				wp_delete_file( $saved['path'] );
				return $url;
			}
			require_once ABSPATH . 'wp-admin/includes/image.php';
			wp_update_attachment_metadata( $new_id, wp_generate_attachment_metadata( $new_id, $saved['path'] ) );
			update_post_meta( $attachment_id, '_yatoon_webp_copy_id', $new_id );

			$new_url = wp_get_attachment_url( $new_id );
			return $new_url ? $new_url : $url;
		} catch ( \Throwable $e ) {
			return $url;
		}
	}
}
