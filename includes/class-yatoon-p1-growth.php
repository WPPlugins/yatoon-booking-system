<?php
/**
 * P1 activation helpers: starter service templates, CSV catalog import, and
 * share tools that help a new site reach its first booking quickly.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YATOON_P1_Growth {

	public static function init() {
		add_action( 'admin_post_yatoon_import_csv', array( __CLASS__, 'handle_csv_import' ) );
		add_action( 'admin_post_yatoon_download_csv_sample', array( __CLASS__, 'download_csv_sample' ) );
		add_action( 'wp_ajax_yatoon_apply_service_template', array( __CLASS__, 'ajax_apply_service_template' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_action( 'ybs_fs_loaded', array( __CLASS__, 'configure_deactivation_survey' ), 20 );
		self::configure_deactivation_survey();
	}

	public static function configure_deactivation_survey() {
		static $configured = false;
		if ( $configured || ! function_exists( 'ybs_fs' ) ) { return; }
		$freemius = ybs_fs();
		if ( is_object( $freemius ) && method_exists( $freemius, 'add_filter' ) ) {
			$freemius->add_filter( 'uninstall_reasons', array( __CLASS__, 'deactivation_reasons' ) );
			$configured = true;
		}
	}

	public static function deactivation_reasons( $reason_groups ) {
		$reasons = array(
			array( 'id' => 10, 'text' => __( 'Setup took too long or was confusing', 'yatoon-booking-system' ), 'input_type' => 'textarea', 'input_placeholder' => __( 'Where did you get stuck?', 'yatoon-booking-system' ) ),
			array( 'id' => 14, 'text' => __( 'I could not complete a test booking', 'yatoon-booking-system' ), 'input_type' => 'textarea', 'input_placeholder' => __( 'What happened when you tried?', 'yatoon-booking-system' ) ),
			array( 'id' => 2, 'text' => __( 'I chose another booking plugin', 'yatoon-booking-system' ), 'input_type' => 'textfield', 'input_placeholder' => __( 'Which plugin worked better for you?', 'yatoon-booking-system' ) ),
			array( 'id' => 13, 'text' => __( 'A feature I need is missing', 'yatoon-booking-system' ), 'input_type' => 'textarea', 'input_placeholder' => __( 'Which feature do you need?', 'yatoon-booking-system' ) ),
			array( 'id' => 15, 'text' => __( 'Temporary deactivation while troubleshooting', 'yatoon-booking-system' ), 'input_type' => '', 'input_placeholder' => '' ),
			array( 'id' => 7, 'text' => __( 'Other', 'yatoon-booking-system' ), 'input_type' => 'textarea', 'input_placeholder' => __( 'What should we improve?', 'yatoon-booking-system' ) ),
		);
		foreach ( array_keys( (array) $reason_groups ) as $group ) { $reason_groups[ $group ] = $reasons; }
		return $reason_groups;
	}

	public static function service_templates() {
		return array(
			'salon_basics' => array(
				'label' => __( 'Salon basics', 'yatoon-booking-system' ),
				'description' => __( 'A small manicure starter catalog you can edit in seconds.', 'yatoon-booking-system' ),
				'items' => array(
					array( 'name' => __( 'Classic Manicure', 'yatoon-booking-system' ), 'duration_minutes' => 45, 'price' => 35, 'category' => __( 'Manicure', 'yatoon-booking-system' ) ),
					array( 'name' => __( 'Gel Manicure', 'yatoon-booking-system' ), 'duration_minutes' => 60, 'price' => 50, 'category' => __( 'Manicure', 'yatoon-booking-system' ) ),
					array( 'name' => __( 'Gel Removal', 'yatoon-booking-system' ), 'duration_minutes' => 30, 'price' => 20, 'category' => __( 'Add-ons', 'yatoon-booking-system' ) ),
				),
			),
			'hair_studio' => array(
				'label' => __( 'Hair studio', 'yatoon-booking-system' ),
				'description' => __( 'A simple haircut and styling starter catalog.', 'yatoon-booking-system' ),
				'items' => array(
					array( 'name' => __( 'Women’s Haircut', 'yatoon-booking-system' ), 'duration_minutes' => 60, 'price' => 65, 'category' => __( 'Hair', 'yatoon-booking-system' ) ),
					array( 'name' => __( 'Blowout', 'yatoon-booking-system' ), 'duration_minutes' => 45, 'price' => 45, 'category' => __( 'Hair', 'yatoon-booking-system' ) ),
					array( 'name' => __( 'Single-process Color', 'yatoon-booking-system' ), 'duration_minutes' => 90, 'price' => 95, 'category' => __( 'Color', 'yatoon-booking-system' ) ),
				),
			),
			'spa_starter' => array(
				'label' => __( 'Spa starter', 'yatoon-booking-system' ),
				'description' => __( 'A calm three-service menu for a new spa site.', 'yatoon-booking-system' ),
				'items' => array(
					array( 'name' => __( 'Signature Facial', 'yatoon-booking-system' ), 'duration_minutes' => 60, 'price' => 75, 'category' => __( 'Facials', 'yatoon-booking-system' ) ),
					array( 'name' => __( 'Relaxation Massage', 'yatoon-booking-system' ), 'duration_minutes' => 60, 'price' => 85, 'category' => __( 'Massage', 'yatoon-booking-system' ) ),
					array( 'name' => __( 'Brow Shaping', 'yatoon-booking-system' ), 'duration_minutes' => 20, 'price' => 25, 'category' => __( 'Brows', 'yatoon-booking-system' ) ),
				),
			),
		);
	}

	public static function enqueue_admin_assets( $hook ) {
		$page = sanitize_key( wp_unslash( $_GET['page'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only admin page routing.
		if ( ! in_array( $page, array( 'sbs-services', 'sbs-staff', 'yatoon-dashboard' ), true ) ) {
			return;
		}
		$qr = YATOON_PLUGIN_DIR . 'assets/vendor/qrcode-generator/qrcode.js';
		if ( file_exists( $qr ) ) {
			wp_enqueue_script( 'yatoon-p1-qrcode', YATOON_PLUGIN_URL . 'assets/vendor/qrcode-generator/qrcode.js', array(), YATOON_VERSION, true );
		}
	}

	public static function render_services_tools() {
		if ( ! YATOON_Access::can( 'yatoon_manage_services' ) ) {
			return;
		}
		$templates = self::service_templates();
		$sample_url = wp_nonce_url( admin_url( 'admin-post.php?action=yatoon_download_csv_sample&type=services' ), 'yatoon_download_csv_sample_services' );
		?>
		<section class="yatoon-p1-tools" style="margin:16px 0;padding:18px 20px;background:#fff;border:1px solid #dcdcde;border-radius:12px;max-width:1100px;">
			<div style="display:flex;gap:16px;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;">
				<div><h2 style="margin:0 0 5px;font-size:17px;"><?php esc_html_e( 'Start with a service template', 'yatoon-booking-system' ); ?></h2><p class="description" style="margin:0;"><?php esc_html_e( 'Add a useful starter menu, then adjust prices and durations. Existing service names are never duplicated.', 'yatoon-booking-system' ); ?></p></div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
					<input type="hidden" name="action" value="yatoon_import_csv"><input type="hidden" name="type" value="services"><?php wp_nonce_field( 'yatoon_import_csv_services' ); ?>
					<label class="button"><?php esc_html_e( 'Choose CSV', 'yatoon-booking-system' ); ?><input type="file" name="yatoon_csv" accept=".csv,text/csv" required style="position:absolute;left:-9999px;"></label>
					<button type="submit" class="button"><?php esc_html_e( 'Import services', 'yatoon-booking-system' ); ?></button>
					<a href="<?php echo esc_url( $sample_url ); ?>" class="button-link"><?php esc_html_e( 'Download sample CSV', 'yatoon-booking-system' ); ?></a>
				</form>
			</div>
			<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px;margin-top:14px;">
				<?php foreach ( $templates as $key => $template ) : ?>
					<div style="border:1px solid #e2e8f0;border-radius:10px;padding:12px;background:#f8fafc;"><strong><?php echo esc_html( $template['label'] ); ?></strong><p style="font-size:12px;color:#64748b;min-height:32px;margin:5px 0 10px;"><?php echo esc_html( $template['description'] ); ?></p><button type="button" class="button yatoon-apply-service-template" data-template="<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Add template', 'yatoon-booking-system' ); ?></button></div>
				<?php endforeach; ?>
			</div>
			<p id="yatoon-p1-services-message" role="status" style="margin:12px 0 0;display:none;"></p>
		</section>
		<script>
		jQuery(function($){ $('.yatoon-apply-service-template').on('click',function(){ var b=$(this), key=b.data('template'), msg=$('#yatoon-p1-services-message'); b.prop('disabled',true); msg.hide(); $.post(ajaxurl,{action:'yatoon_apply_service_template',template:key,nonce:'<?php echo esc_js( wp_create_nonce( 'yatoon_admin_nonce' ) ); ?>'}).done(function(r){ msg.css('color',r.success?'#166534':'#b91c1c').text(r.data&&r.data.message?r.data.message:'').show(); if(r.success){ setTimeout(function(){location.reload();},500); } }).fail(function(){ msg.css('color','#b91c1c').text('<?php echo esc_js( __( 'The template could not be added. Please try again.', 'yatoon-booking-system' ) ); ?>').show(); }).always(function(){b.prop('disabled',false);}); }); });
		</script>
		<?php
	}

	public static function render_staff_tools() {
		if ( ! YATOON_Access::can( 'yatoon_manage_staff' ) ) {
			return;
		}
		$sample_url = wp_nonce_url( admin_url( 'admin-post.php?action=yatoon_download_csv_sample&type=staff' ), 'yatoon_download_csv_sample_staff' );
		?>
		<section class="yatoon-p1-tools" style="margin:16px 0;padding:16px 20px;background:#fff;border:1px solid #dcdcde;border-radius:12px;max-width:1100px;">
			<div style="display:flex;gap:16px;justify-content:space-between;align-items:center;flex-wrap:wrap;"><div><h2 style="margin:0 0 4px;font-size:17px;"><?php esc_html_e( 'Import your team in one step', 'yatoon-booking-system' ); ?></h2><p class="description" style="margin:0;"><?php esc_html_e( 'Use a CSV with name, email, bio, active, bookable, and sort_order columns. Matching email addresses are updated instead of duplicated.', 'yatoon-booking-system' ); ?></p></div><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;"><input type="hidden" name="action" value="yatoon_import_csv"><input type="hidden" name="type" value="staff"><?php wp_nonce_field( 'yatoon_import_csv_staff' ); ?><label class="button"><?php esc_html_e( 'Choose CSV', 'yatoon-booking-system' ); ?><input type="file" name="yatoon_csv" accept=".csv,text/csv" required style="position:absolute;left:-9999px;"></label><button type="submit" class="button"><?php esc_html_e( 'Import staff', 'yatoon-booking-system' ); ?></button><a href="<?php echo esc_url( $sample_url ); ?>" class="button-link"><?php esc_html_e( 'Download sample CSV', 'yatoon-booking-system' ); ?></a></form></div>
		</section>
		<?php
	}

	public static function render_booking_share_tools( $booking_url = '' ) {
		if ( ! YATOON_Access::can( 'yatoon_manage_bookings' ) ) {
			return;
		}
		$url = $booking_url ?: ( class_exists( 'YATOON_Share_Booking' ) ? YATOON_Share_Booking::booking_url() : home_url( '/booking/' ) );
		$encoded = rawurlencode( $url );
		?>
		<section class="yatoon-p1-share" style="margin:16px 0;padding:18px 20px;background:#fff;border:1px solid #dcdcde;border-radius:12px;max-width:1100px;display:flex;gap:20px;align-items:center;flex-wrap:wrap;">
			<div style="flex:1 1 360px;"><div style="font-size:11px;text-transform:uppercase;letter-spacing:.08em;color:#64748b;font-weight:700;"><?php esc_html_e( 'Bring in your first clients', 'yatoon-booking-system' ); ?></div><h2 style="margin:4px 0 6px;font-size:18px;"><?php esc_html_e( 'Share your booking link', 'yatoon-booking-system' ); ?></h2><p class="description" style="margin:0 0 10px;"><?php esc_html_e( 'Copy it to Instagram, Facebook, WhatsApp, or print the QR code at the front desk.', 'yatoon-booking-system' ); ?></p><div style="display:flex;gap:7px;flex-wrap:wrap;"><input id="yatoon-p1-booking-link" type="url" readonly value="<?php echo esc_attr( $url ); ?>" style="min-width:280px;max-width:100%;flex:1;padding:7px 9px;"><button type="button" class="button button-primary" id="yatoon-p1-copy-link"><?php esc_html_e( 'Copy link', 'yatoon-booking-system' ); ?></button><button type="button" class="button" id="yatoon-p1-show-qr"><?php esc_html_e( 'Generate QR', 'yatoon-booking-system' ); ?></button></div><div style="display:flex;gap:10px;margin-top:10px;flex-wrap:wrap;font-size:12px;"><a target="_blank" rel="noopener noreferrer" href="https://www.facebook.com/sharer/sharer.php?u=<?php echo esc_attr( $encoded ); ?>">Facebook</a><a target="_blank" rel="noopener noreferrer" href="https://api.whatsapp.com/send?text=<?php echo esc_attr( rawurlencode( __( 'Book an appointment: ', 'yatoon-booking-system' ) . $url ) ); ?>">WhatsApp</a><a target="_blank" rel="noopener noreferrer" href="https://twitter.com/intent/tweet?url=<?php echo esc_attr( $encoded ); ?>&text=<?php echo esc_attr( rawurlencode( __( 'Book with us online', 'yatoon-booking-system' ) ) ); ?>">X</a><span style="color:#64748b;"><?php esc_html_e( 'Instagram: copy the link into your bio or story.', 'yatoon-booking-system' ); ?></span></div></div>
			<div id="yatoon-p1-qr-wrap" style="display:none;min-width:150px;text-align:center;"><div id="yatoon-p1-qr"></div><button type="button" class="button" id="yatoon-p1-download-qr" style="margin-top:8px;"><?php esc_html_e( 'Download QR', 'yatoon-booking-system' ); ?></button></div>
		</section>
		<script>
		(function(){var link=document.getElementById('yatoon-p1-booking-link'),copy=document.getElementById('yatoon-p1-copy-link'),show=document.getElementById('yatoon-p1-show-qr'),wrap=document.getElementById('yatoon-p1-qr-wrap'),qr=document.getElementById('yatoon-p1-qr'),download=document.getElementById('yatoon-p1-download-qr'); if(!link)return; copy&&copy.addEventListener('click',function(){if(navigator.clipboard){navigator.clipboard.writeText(link.value);}copy.textContent='<?php echo esc_js( __( 'Copied', 'yatoon-booking-system' ) ); ?>';setTimeout(function(){copy.textContent='<?php echo esc_js( __( 'Copy link', 'yatoon-booking-system' ) ); ?>';},1600);}); show&&show.addEventListener('click',function(){wrap.style.display='block';qr.innerHTML='';if(typeof qrcode==='function'){var code=qrcode(0,'M');code.addData(link.value);code.make();qr.innerHTML=code.createImgTag(4,8);}else{qr.textContent=link.value;} }); download&&download.addEventListener('click',function(){var img=qr.querySelector('img');if(!img)return;var a=document.createElement('a');a.href=img.src;a.download='yatoon-booking-qr.png';a.click();});})();
		</script>
		<?php
	}

	public static function ajax_apply_service_template() {
		check_ajax_referer( 'yatoon_admin_nonce', 'nonce' );
		if ( ! YATOON_Access::can( 'yatoon_manage_services' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ) );
		}
		$key = sanitize_key( wp_unslash( $_POST['template'] ?? '' ) );
		$templates = self::service_templates();
		if ( empty( $templates[ $key ] ) ) {
			wp_send_json_error( array( 'message' => __( 'That service template is not available.', 'yatoon-booking-system' ) ) );
		}
		global $wpdb;
		$table = $wpdb->prefix . 'yatoon_services';
		$staff_table = $wpdb->prefix . 'yatoon_staff';
		$staff_services = $wpdb->prefix . 'yatoon_staff_services';
		$added = 0;
		foreach ( $templates[ $key ]['items'] as $item ) {
			$exists = yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE LOWER(name)=LOWER(%s) LIMIT 1", $item['name'] ) );
			$service_id = absint( $exists );
			if ( ! $service_id ) {
				$inserted = yatoon_db_insert( $table, array( 'square_id' => 'manual_' . wp_generate_uuid4(), 'name' => $item['name'], 'description' => '', 'duration_minutes' => absint( $item['duration_minutes'] ), 'price' => (float) $item['price'], 'estimated_cost' => 0, 'category' => $item['category'], 'is_active' => 1, 'allow_staff_select' => 1, 'sort_order' => $added ), array( '%s', '%s', '%s', '%d', '%f', '%f', '%s', '%d', '%d', '%d' ) );
				$service_id = $inserted ? absint( $wpdb->insert_id ) : 0;
				if ( $service_id ) { ++$added; }
			}
			if ( $service_id ) {
				$staff_ids = yatoon_db_get_col( "SELECT id FROM {$staff_table} WHERE is_active=1 AND is_bookable=1" );
				foreach ( (array) $staff_ids as $staff_id ) {
					$linked = yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$staff_services} WHERE staff_id=%d AND service_id=%d LIMIT 1", absint( $staff_id ), $service_id ) );
					if ( ! $linked ) { yatoon_db_insert( $staff_services, array( 'staff_id' => absint( $staff_id ), 'service_id' => $service_id ) ); }
				}
			}
		}
		wp_send_json_success( array( 'message' => sprintf( /* translators: %d: services added. */ _n( '%d service added. Existing names were kept.', '%d services added. Existing names were kept.', $added, 'yatoon-booking-system' ), $added ) ) );
	}

	public static function handle_csv_import() {
		$type = sanitize_key( wp_unslash( $_POST['type'] ?? '' ) );
		$cap = 'services' === $type ? 'yatoon_manage_services' : ( 'staff' === $type ? 'yatoon_manage_staff' : '' );
		if ( ! $cap || ! YATOON_Access::can( $cap ) ) { wp_die( esc_html__( 'Permission denied.', 'yatoon-booking-system' ) ); }
		check_admin_referer( 'yatoon_import_csv_' . $type );
		$page = 'services' === $type ? 'sbs-services' : 'sbs-staff';
		$file = $_FILES['yatoon_csv'] ?? array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_handle_upload is not required; this handler reads a bounded uploaded CSV and validates the file error/extension.
		if ( empty( $file['tmp_name'] ) || ! empty( $file['error'] ) || ( ! empty( $file['size'] ) && $file['size'] > 2 * MB_IN_BYTES ) ) { self::redirect_notice( $page, __( 'Please upload a CSV file smaller than 2 MB.', 'yatoon-booking-system' ), 'error' ); }
		if ( 'csv' !== strtolower( pathinfo( sanitize_file_name( $file['name'] ?? '' ), PATHINFO_EXTENSION ) ) || ! is_uploaded_file( $file['tmp_name'] ) ) { self::redirect_notice( $page, __( 'The selected upload is not a valid CSV file.', 'yatoon-booking-system' ), 'error' ); }
		$rows = self::read_csv( $file['tmp_name'] );
		if ( is_wp_error( $rows ) ) { self::redirect_notice( $page, $rows->get_error_message(), 'error' ); }
		$created = 0; $updated = 0; $skipped = 0;
		foreach ( array_slice( $rows, 0, 1000 ) as $row ) {
			$result = 'services' === $type ? self::import_service_row( $row ) : self::import_staff_row( $row );
			if ( 'created' === $result ) { ++$created; } elseif ( 'updated' === $result ) { ++$updated; } else { ++$skipped; }
		}
		$message = sprintf( /* translators: 1: created, 2: updated, 3: skipped. */ __( 'CSV import complete: %1$d added, %2$d updated, %3$d skipped.', 'yatoon-booking-system' ), $created, $updated, $skipped );
		self::redirect_notice( $page, $message, 'success' );
	}

	private static function read_csv( $path ) {
		$handle = fopen( $path, 'rb' );
		if ( ! $handle ) { return new WP_Error( 'csv_open', __( 'The CSV file could not be read.', 'yatoon-booking-system' ) ); }
		$headers = fgetcsv( $handle );
		if ( ! is_array( $headers ) ) { fclose( $handle ); return new WP_Error( 'csv_header', __( 'The CSV file needs a header row.', 'yatoon-booking-system' ) ); }
		$headers[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $headers[0] );
		$headers = array_map( array( __CLASS__, 'normalise_header' ), $headers );
		$rows = array();
		while ( ( $values = fgetcsv( $handle ) ) !== false ) {
			if ( count( array_filter( $values, static function( $value ) { return trim( (string) $value ) !== ''; } ) ) < 1 ) { continue; }
			$row = array();
			foreach ( $headers as $i => $header ) { if ( $header ) { $row[ $header ] = isset( $values[ $i ] ) ? trim( (string) $values[ $i ] ) : ''; } }
			$rows[] = $row;
		}
		fclose( $handle );
		return $rows;
	}

	private static function normalise_header( $header ) {
		$header = strtolower( trim( (string) $header ) );
		$header = preg_replace( '/[^a-z0-9]+/', '_', $header );
		return trim( $header, '_' );
	}

	private static function import_service_row( $row ) {
		$name = sanitize_text_field( $row['name'] ?? $row['service'] ?? '' );
		if ( ! $name ) { return 'skipped'; }
		global $wpdb;
		$table = $wpdb->prefix . 'yatoon_services';
		$id = absint( yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE LOWER(name)=LOWER(%s) LIMIT 1", $name ) ) );
		$data = array( 'name' => $name, 'description' => sanitize_textarea_field( $row['description'] ?? '' ), 'duration_minutes' => max( 5, absint( $row['duration_minutes'] ?? $row['duration'] ?? 30 ) ), 'price' => max( 0, (float) ( $row['price'] ?? 0 ) ), 'category' => sanitize_text_field( $row['category'] ?? '' ), 'is_active' => self::csv_bool( $row['is_active'] ?? $row['active'] ?? '1' ), 'updated_at' => current_time( 'mysql' ) );
		if ( $id ) { yatoon_db_update( $table, $data, array( 'id' => $id ) ); return 'updated'; }
		$data['square_id'] = 'manual_' . wp_generate_uuid4();
		return yatoon_db_insert( $table, $data ) ? 'created' : 'skipped';
	}

	private static function import_staff_row( $row ) {
		$name = sanitize_text_field( $row['name'] ?? $row['staff'] ?? '' );
		if ( ! $name ) { return 'skipped'; }
		global $wpdb;
		$table = $wpdb->prefix . 'yatoon_staff';
		$email = sanitize_email( $row['email'] ?? '' );
		$id = $email ? absint( yatoon_db_get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE email=%s LIMIT 1", $email ) ) ) : 0;
		$data = array( 'name' => $name, 'email' => $email, 'bio' => sanitize_textarea_field( $row['bio'] ?? '' ), 'is_active' => self::csv_bool( $row['is_active'] ?? $row['active'] ?? '1' ), 'is_bookable' => self::csv_bool( $row['is_bookable'] ?? $row['bookable'] ?? '1' ), 'sort_order' => max( 0, absint( $row['sort_order'] ?? $row['priority'] ?? 0 ) ), 'updated_at' => current_time( 'mysql' ) );
		if ( ! empty( $data['is_active'] ) && class_exists( 'YATOON_License' ) && ! YATOON_License::can_create_staff( 1, $id ) ) { $data['is_active'] = 0; }
		if ( $id ) { yatoon_db_update( $table, $data, array( 'id' => $id ) ); return 'updated'; }
		$data['square_id'] = 'manual_' . wp_generate_uuid4();
		return yatoon_db_insert( $table, $data ) ? 'created' : 'skipped';
	}

	private static function csv_bool( $value ) { return in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'true', 'on', 'active', 'bookable' ), true ) ? 1 : 0; }

	public static function download_csv_sample() {
		$type = sanitize_key( wp_unslash( $_GET['type'] ?? '' ) );
		if ( ! in_array( $type, array( 'services', 'staff' ), true ) || ! YATOON_Access::can( 'services' === $type ? 'yatoon_manage_services' : 'yatoon_manage_staff' ) ) { wp_die( esc_html__( 'Permission denied.', 'yatoon-booking-system' ) ); }
		check_admin_referer( 'yatoon_download_csv_sample_' . $type );
		$rows = 'services' === $type ? array( array( 'name', 'duration_minutes', 'price', 'category', 'description', 'active' ), array( 'Gel Manicure', '60', '50', 'Manicure', 'A durable gel finish', '1' ) ) : array( array( 'name', 'email', 'bio', 'active', 'bookable', 'sort_order' ), array( 'Alex Smith', 'alex@example.com', 'Nail artist', '1', '1', '1' ) );
		header( 'Content-Type: text/csv; charset=utf-8' ); header( 'Content-Disposition: attachment; filename=yatoon-' . $type . '-sample.csv' );
		$out = fopen( 'php://output', 'w' ); foreach ( $rows as $row ) { fputcsv( $out, $row ); } fclose( $out ); exit;
	}

	private static function redirect_notice( $page, $message, $type = 'success' ) {
		$url = add_query_arg( array( 'page' => $page, 'yatoon_p1_notice' => $message, 'yatoon_p1_notice_type' => sanitize_key( $type ) ), admin_url( 'admin.php' ) );
		wp_safe_redirect( $url ); exit;
	}

	public static function admin_notice() {
		if ( empty( $_GET['yatoon_p1_notice'] ) ) { return; } // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- one-request admin redirect notice.
		$message = sanitize_text_field( wp_unslash( $_GET['yatoon_p1_notice'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$type = 'error' === sanitize_key( wp_unslash( $_GET['yatoon_p1_notice_type'] ?? '' ) ) ? 'notice-error' : 'notice-success'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<div class="notice ' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
	}
}
