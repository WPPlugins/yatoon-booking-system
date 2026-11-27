<?php
/**
 * Gallery: the photos shown by [yatoon_gallery], managed on their own admin page.
 *
 * Photos live in the service images table. A photo may be linked to a service
 * (its Book button then opens that service) or stand alone (service_id = 0).
 * gallery_pos keeps one order across all photos; 0 means "not ordered yet".
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YATOON_Gallery_Photos {

	const NONCE  = 'yatoon_gallery';
	const SCHEMA = '1';
	const SLUG   = 'yatoon-gallery';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'ensure_schema' ), 20 );
		add_action( 'wp_ajax_yatoon_gallery_save', array( __CLASS__, 'ajax_save' ) );
	}

	private static function table() {
		global $wpdb;
		return $wpdb->prefix . 'yatoon_service_images';
	}

	/** Adds the gallery_pos column once. */
	public static function ensure_schema() {
		if ( self::SCHEMA === get_option( 'yatoon_gallery_schema', '' ) ) {
			return;
		}
		global $wpdb;
		$table = esc_sql( self::table() );
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! $exists ) {
			return;
		}
		$has = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'gallery_pos' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $has ) {
			$wpdb->query( "ALTER TABLE `{$table}` ADD COLUMN gallery_pos int(11) NOT NULL DEFAULT 0" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		$has = $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", 'gallery_pos' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( $has ) {
			update_option( 'yatoon_gallery_schema', self::SCHEMA, true );
		}
	}

	/** True once the ordering column exists (the public gallery checks this before using it). */
	public static function has_order() {
		return self::SCHEMA === get_option( 'yatoon_gallery_schema', '' );
	}

	/** How many photos the gallery shows on the site. */
	public static function limit() {
		return max( 1, min( 200, (int) get_option( 'yatoon_gallery_limit', 50 ) ) );
	}

	/** Photos in display order, for the admin page. */
	public static function photos() {
		global $wpdb;
		$table    = esc_sql( self::table() );
		$services = esc_sql( $wpdb->prefix . 'yatoon_services' );
		$order    = self::has_order() ? '(i.gallery_pos = 0) ASC, i.gallery_pos ASC, ' : '';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are $wpdb->prefix plus fixed suffixes.
		$rows = yatoon_db_get_results(
			"SELECT i.id, i.service_id, i.image_url, i.caption FROM {$table} i LEFT JOIN {$services} s ON s.id = i.service_id ORDER BY {$order}COALESCE(s.is_featured, 0) DESC, COALESCE(s.sort_order, 0) ASC, i.sort_order ASC, i.id ASC"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'      => (int) $row->id,
				'url'     => (string) $row->image_url,
				'thumb'   => self::thumb( (string) $row->image_url ),
				'caption' => (string) $row->caption,
				'service' => (int) $row->service_id,
			);
		}
		return $out;
	}

	private static function thumb( $url ) {
		$att = attachment_url_to_postid( $url );
		if ( $att ) {
			$small = wp_get_attachment_image_url( $att, 'medium' );
			if ( $small ) {
				return $small;
			}
		}
		return $url;
	}

	/** Services for the "link to a service" list. */
	private static function services() {
		global $wpdb;
		$services = esc_sql( $wpdb->prefix . 'yatoon_services' );
		$rows     = yatoon_db_get_results( "SELECT id, name, is_active FROM {$services} ORDER BY sort_order ASC, name ASC" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefix + fixed suffix.
		$out      = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array( 'id' => (int) $row->id, 'name' => (string) $row->name . ( (int) $row->is_active ? '' : ' (' . __( 'inactive', 'yatoon-booking-system' ) . ')' ) );
		}
		return $out;
	}

	/** AJAX: replace the gallery with the submitted list, in order. */
	public static function ajax_save() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( 'yatoon_manage_services' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ), 403 );
		}
		self::ensure_schema();
		$raw   = isset( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : '[]'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded and every field sanitized below.
		$items = json_decode( (string) $raw, true );
		if ( ! is_array( $items ) || count( $items ) > 500 ) {
			wp_send_json_error( array( 'message' => __( 'The photo list could not be read.', 'yatoon-booking-system' ) ) );
		}

		global $wpdb;
		$table    = esc_sql( self::table() );
		$services = esc_sql( $wpdb->prefix . 'yatoon_services' );
		$known    = array_map( 'intval', (array) yatoon_db_get_col( "SELECT id FROM {$services}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefix + fixed suffix.
		$have     = array_map( 'intval', (array) yatoon_db_get_col( "SELECT id FROM {$table}" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- prefix + fixed suffix.

		$keep = array();
		$pos  = 0;
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$url = esc_url_raw( (string) ( $item['url'] ?? '' ) );
			if ( '' === $url ) {
				continue;
			}
			++$pos;
			$id      = absint( $item['id'] ?? 0 );
			$service = absint( $item['service'] ?? 0 );
			$data    = array(
				'image_url'   => $url,
				'caption'     => mb_substr( sanitize_text_field( (string) ( $item['caption'] ?? '' ) ), 0, 255 ),
				'service_id'  => in_array( $service, $known, true ) ? $service : 0,
				'gallery_pos' => $pos,
			);
			if ( $id && in_array( $id, $have, true ) ) {
				yatoon_db_update( $table, $data, array( 'id' => $id ) );
				$keep[] = $id;
			} else {
				$data['sort_order'] = $pos;
				yatoon_db_insert( $table, $data );
				$keep[] = (int) $wpdb->insert_id;
			}
		}
		foreach ( array_diff( $have, $keep ) as $gone ) {
			yatoon_db_delete( $table, array( 'id' => (int) $gone ) );
		}
		if ( isset( $_POST['limit'] ) ) {
			update_option( 'yatoon_gallery_limit', max( 1, min( 200, absint( wp_unslash( $_POST['limit'] ) ) ) ), false );
		}
		foreach ( array( 'title', 'subtitle' ) as $field ) {
			if ( isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ) {
				update_option( 'yatoon_gallery_' . $field, sanitize_text_field( wp_unslash( $_POST[ $field ] ) ), false );
			}
		}
		wp_send_json_success( array(
			'message' => __( 'Gallery saved.', 'yatoon-booking-system' ),
			'photos'  => self::photos(),
			'limit'   => self::limit(),
		) );
	}

	/** The admin page. */
	public static function render_page() {
		if ( ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( 'yatoon_manage_services' ) ) {
			return;
		}
		self::ensure_schema();
		wp_enqueue_media();
		wp_enqueue_script( 'jquery-ui-sortable' );
		$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
		$js     = 'assets/js/admin-gallery' . $suffix . '.js';
		$file   = YATOON_PLUGIN_DIR . $js;
		wp_enqueue_script( 'yatoon-admin-gallery', YATOON_PLUGIN_URL . $js, array( 'jquery', 'jquery-ui-sortable' ), YATOON_VERSION . ( is_readable( $file ) ? '.' . filemtime( $file ) : '' ), true );
		$focus = isset( $_GET['service'] ) ? absint( $_GET['service'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only filter.
		wp_localize_script( 'yatoon-admin-gallery', 'yatoonGallery', array(
			'ajax'     => admin_url( 'admin-ajax.php' ),
			'nonce'    => wp_create_nonce( self::NONCE ),
			'photos'   => self::photos(),
			'services' => self::services(),
			'focus'    => $focus,
			'limit'    => self::limit(),
			'i18n'     => array(
				'chooseTitle' => __( 'Choose gallery photos', 'yatoon-booking-system' ),
				'chooseBtn'   => __( 'Add to gallery', 'yatoon-booking-system' ),
				'caption'     => __( 'Caption (optional)', 'yatoon-booking-system' ),
				'noService'   => __( 'Not linked to a service', 'yatoon-booking-system' ),
				'remove'      => __( 'Remove photo', 'yatoon-booking-system' ),
				'saving'      => __( 'Saving...', 'yatoon-booking-system' ),
				'saved'       => __( 'Gallery saved.', 'yatoon-booking-system' ),
				'failed'      => __( 'That did not work. Please try again.', 'yatoon-booking-system' ),
				'unsaved'     => __( 'You have unsaved changes.', 'yatoon-booking-system' ),
				/* translators: %d: number of photos. */
				'count'       => __( 'Photos: %d', 'yatoon-booking-system' ),
				'dragHint'    => __( 'Drag a photo to move it.', 'yatoon-booking-system' ),
				'hidden'      => __( 'Not shown on the site', 'yatoon-booking-system' ),
			),
		) );

		$page_id  = class_exists( 'YATOON_Site_Pages' ) ? YATOON_Site_Pages::find( 'gallery' ) : 0;
		$page_url = $page_id && 'publish' === get_post_status( $page_id ) ? get_permalink( $page_id ) : '';
		?>
		<div class="wrap" id="yatoon-gallery-wrap">
			<style>
			#yatoon-gallery-wrap .yg-intro{color:#6b7280;max-width:760px;margin:4px 0 14px}
			#yatoon-gallery-wrap .yg-bar{display:flex;flex-wrap:wrap;gap:10px;align-items:center;position:sticky;top:32px;z-index:5;background:#f0f0f1;padding:10px 0}
			#yatoon-gallery-wrap .yg-msg{font-size:13px;color:#166534}
			#yatoon-gallery-wrap .yg-msg.is-error{color:#b91c1c}
			#yatoon-gallery-wrap .yg-msg.is-dirty{color:#92400e}
			#yatoon-gallery-wrap .yg-limit{font-size:13px;color:#374151;display:inline-flex;gap:6px;align-items:center}
			#yatoon-gallery-wrap .yg-limit input{width:70px}
			#yatoon-gallery-wrap .yg-heading-settings{display:grid;gap:12px;max-width:760px;margin:12px 0 18px}
			#yatoon-gallery-wrap .yg-heading-settings label{display:grid;gap:4px;font-weight:600}
			#yatoon-gallery-wrap .yg-heading-settings input{width:100%;max-width:none;font-weight:400}
			#yatoon-gallery-wrap .yg-card.is-off{opacity:.5}
			#yatoon-gallery-wrap .yg-off{position:absolute;inset-inline-start:6px;bottom:6px;background:rgba(0,0,0,.65);color:#fff;font-size:11px;padding:2px 8px;border-radius:20px}
			#yatoon-gallery-wrap .yg-count{font-size:13px;color:#6b7280;margin-inline-start:auto}
			#yatoon-gallery-wrap .yg-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:14px;margin-top:6px}
			#yatoon-gallery-wrap .yg-card{background:#fff;border:1px solid #dcdcde;border-radius:12px;overflow:hidden;display:flex;flex-direction:column}
			#yatoon-gallery-wrap .yg-card.is-dragging{box-shadow:0 8px 24px rgba(0,0,0,.18)}
			#yatoon-gallery-wrap .yg-card.is-focus{outline:2px solid #2563eb}
			#yatoon-gallery-wrap .yg-img{position:relative;aspect-ratio:1;background:#f3f4f6;cursor:grab}
			#yatoon-gallery-wrap .yg-img img{width:100%;height:100%;object-fit:cover;display:block;pointer-events:none}
			#yatoon-gallery-wrap .yg-del{position:absolute;top:6px;inset-inline-end:6px;width:26px;height:26px;border-radius:50%;border:0;background:rgba(0,0,0,.6);color:#fff;font-size:16px;line-height:1;cursor:pointer}
			#yatoon-gallery-wrap .yg-del:hover{background:#dc2626}
			#yatoon-gallery-wrap .yg-fields{padding:8px;display:grid;gap:6px}
			#yatoon-gallery-wrap .yg-fields input,#yatoon-gallery-wrap .yg-fields select{width:100%;max-width:none;font-size:12px}
			#yatoon-gallery-wrap .yg-empty{background:#fff;border:2px dashed #cbd5e1;border-radius:14px;padding:44px 20px;text-align:center;color:#6b7280;margin-top:8px}
			#yatoon-gallery-wrap .yg-empty .button{margin-top:10px}
			#yatoon-gallery-wrap .yg-note{margin-top:16px;color:#6b7280;font-size:12px;max-width:760px}
			</style>
			<h1><?php esc_html_e( 'Gallery', 'yatoon-booking-system' ); ?></h1>
			<p class="yg-intro"><?php esc_html_e( 'The photos shown by the Gallery page on your website. Add photos here, drag to reorder, and add a caption. Link a photo to a service if you want its Book button to open that service.', 'yatoon-booking-system' ); ?></p>
			<div class="yg-bar">
				<button type="button" class="button button-primary" id="yg-add"><?php esc_html_e( 'Add photos', 'yatoon-booking-system' ); ?></button>
				<button type="button" class="button" id="yg-save"><?php esc_html_e( 'Save gallery', 'yatoon-booking-system' ); ?></button>
				<?php if ( $page_url ) : ?>
					<a class="button" href="<?php echo esc_url( $page_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View gallery page', 'yatoon-booking-system' ); ?></a>
				<?php else : ?>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-booking-channels#yatoon-site-pages' ) ); ?>"><?php esc_html_e( 'Create the gallery page', 'yatoon-booking-system' ); ?></a>
				<?php endif; ?>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-catalog-settings' ) ); ?>"><?php esc_html_e( 'Display settings', 'yatoon-booking-system' ); ?></a>
				<label class="yg-limit"><?php esc_html_e( 'Photos shown on the site:', 'yatoon-booking-system' ); ?> <input type="number" id="yg-limit" min="1" max="200" value="<?php echo esc_attr( self::limit() ); ?>"></label>
				<span class="yg-msg" id="yg-msg" role="status" aria-live="polite"></span>
				<span class="yg-count" id="yg-count"></span>
			</div>
			<div class="yg-heading-settings">
				<label for="yg-title"><?php esc_html_e( 'Gallery title (optional)', 'yatoon-booking-system' ); ?>
					<input type="text" id="yg-title" maxlength="255" value="<?php echo esc_attr( get_option( 'yatoon_gallery_title', '' ) ); ?>">
				</label>
				<label for="yg-subtitle"><?php esc_html_e( 'Gallery subtitle (optional)', 'yatoon-booking-system' ); ?>
					<input type="text" id="yg-subtitle" maxlength="255" value="<?php echo esc_attr( get_option( 'yatoon_gallery_subtitle', '' ) ); ?>">
				</label>
			</div>
			<div id="yg-empty" class="yg-empty" hidden>
				<p><strong><?php esc_html_e( 'No photos yet', 'yatoon-booking-system' ); ?></strong></p>
				<p><?php esc_html_e( 'Add photos of your work. Choose several at once from the Media Library.', 'yatoon-booking-system' ); ?></p>
				<button type="button" class="button button-primary" id="yg-add-empty"><?php esc_html_e( 'Add photos', 'yatoon-booking-system' ); ?></button>
			</div>
			<div id="yg-grid" class="yg-grid"></div>
			<p class="yg-note"><?php esc_html_e( 'Photos you added earlier under a service are listed here too. If the Gallery page has no photos, it shows the service cover photos instead.', 'yatoon-booking-system' ); ?></p>
		</div>
		<?php
	}
}

YATOON_Gallery_Photos::init();
