<?php
/**
 * Safe data migration tools for Yatoon Booking.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YATOON_Data_Portability {
	const MAX_FILE_BYTES = 5242880;
	const MAX_ROWS       = 20000;
	const EXPORT_BATCH   = 2000;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_page' ), 40 );
		add_action( 'admin_post_yatoon_run_import', array( __CLASS__, 'handle_import' ) );
		add_action( 'admin_post_yatoon_export_portable_data', array( __CLASS__, 'handle_export' ) );
	}

	public static function register_page() {
		add_submenu_page(
			'yatoon-booking-system',
			__( 'Import & Migration', 'yatoon-booking-system' ),
			__( 'Import & Migration', 'yatoon-booking-system' ),
			YATOON_Access::OWNER_CAP,
			'yatoon-import',
			array( __CLASS__, 'render_page' )
		);
	}

	private static function table_exists( $table ) {
		global $wpdb;
		return (string) yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}

	private static function detected_sources() {
		global $wpdb;
		return array(
			'bookly' => self::table_exists( $wpdb->prefix . 'bookly_services' ),
			'amelia' => self::table_exists( $wpdb->prefix . 'amelia_services' ) || self::table_exists( $wpdb->prefix . 'amelia_users' ),
			'latepoint' => self::table_exists( $wpdb->prefix . 'os_services' ) || self::table_exists( $wpdb->prefix . 'os_agents' ),
		);
	}

	public static function render_page() {
		if ( ! YATOON_Access::owner() ) {
			return;
		}
		$detected = self::detected_sources();
		$result   = get_transient( 'yatoon_import_result_' . get_current_user_id() );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only value (pagination/sort/display preselection) or an externally-authenticated webhook/token endpoint where WP nonces do not apply; the corresponding state-changing action is separately gated by check_admin_referer()/capability checks. Verified in the 2026-09 security audit.
		$from_wizard = 'wizard' === sanitize_key( wp_unslash( $_GET['from'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$export_types = array(
			'all'      => __( 'Complete portable ZIP', 'yatoon-booking-system' ),
			'services' => __( 'Services CSV', 'yatoon-booking-system' ),
			'staff'    => __( 'Staff CSV', 'yatoon-booking-system' ),
			'clients'  => __( 'Clients CSV', 'yatoon-booking-system' ),
			'bookings' => __( 'Appointments CSV', 'yatoon-booking-system' ),
		);
		delete_transient( 'yatoon_import_result_' . get_current_user_id() );
		?>
		<div class="wrap yatoon-import-wrap">
			<h1><?php esc_html_e( 'Import & Migration', 'yatoon-booking-system' ); ?></h1>
			<p><?php esc_html_e( 'Move services, staff, and clients into Yatoon without retyping them. Run a preview first; existing matching records are updated instead of duplicated.', 'yatoon-booking-system' ); ?></p>
			<?php if ( $from_wizard ) : ?>
				<div class="notice notice-info inline"><p><strong><?php esc_html_e( 'Setup wizard: import your data now, or continue setup without importing.', 'yatoon-booking-system' ); ?></strong> <a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-setup-wizard&wizard_step=3' ) ); ?>"><?php esc_html_e( 'Continue setup wizard', 'yatoon-booking-system' ); ?></a></p></div>
			<?php endif; ?>
			<?php if ( is_array( $result ) ) : ?>
				<div class="notice <?php echo ! empty( $result['error'] ) ? 'notice-error' : 'notice-success'; ?> is-dismissible"><p>
					<?php echo esc_html( $result['message'] ); ?>
				</p></div>
			<?php endif; ?>
			<style>
			.yatoon-import-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:16px;max-width:1120px;margin-top:18px}.yatoon-import-card{background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:20px}.yatoon-import-card h2{margin-top:0}.yatoon-import-card label{display:block;font-weight:600;margin:14px 0 5px}.yatoon-import-card select,.yatoon-import-card input[type=file]{width:100%;max-width:100%}.yatoon-import-actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:18px}.yatoon-import-status{display:inline-flex;border-radius:999px;padding:3px 9px;font-size:12px;font-weight:700;background:#f3f4f6}.yatoon-import-status.is-ready{background:#dcfce7;color:#166534}.yatoon-import-help{color:#646970;font-size:13px}.yatoon-import-checklist{line-height:1.8}.yatoon-export-card,.yatoon-full-backup-card,.yatoon-target-export-card{max-width:1080px}.yatoon-export-card,.yatoon-full-backup-card{border-color:#a7d7b8;background:linear-gradient(135deg,#fff 0%,#f4fbf6 100%)}.yatoon-export-layout,.yatoon-backup-columns{display:grid;grid-template-columns:minmax(0,1fr) minmax(260px,1fr);gap:24px}.yatoon-export-layout{align-items:end}.yatoon-full-backup-card,.yatoon-target-export-card{margin-top:18px}.yatoon-backup-columns>form{border:1px solid #dcdcde;border-radius:10px;padding:16px;background:#fff}.yatoon-backup-columns h3{margin-top:0}.yatoon-restore-confirm{color:#8a2424}.yatoon-export-note{margin:14px 0 0;padding:10px 12px;border-left:4px solid #dba617;background:#fff8e5}.yatoon-import-report{max-width:1080px;margin:16px 0;border-left:4px solid #dba617}.yatoon-import-report.is-clear{border-left-color:#22a06b}.yatoon-import-report-cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px;margin:14px 0}.yatoon-import-report-card{padding:12px;border:1px solid #dcdcde;border-radius:8px;background:#f9fafb}.yatoon-import-report-card strong{display:block;font-size:22px}.yatoon-import-report-table{overflow:auto}.yatoon-import-report-table table{min-width:680px}.yatoon-import-report-table td{vertical-align:top}@media(max-width:782px){.yatoon-export-layout,.yatoon-backup-columns{grid-template-columns:1fr}}
			</style>
			<?php if ( is_array( $result ) && ! empty( $result['report'] ) ) { self::render_conflict_report( $result['report'], ! empty( $result['preview'] ) ); } ?>
			<?php
			// 4.6.1: both files happen to sit behind the same "data_tools"
			// switch today, which is the only reason this static call has not
			// fataled yet. Load on demand instead of relying on that coupling.
			if ( ! class_exists( 'YATOON_Backup_Migration' ) && class_exists( 'YATOON_Feature_Modules' ) ) {
				YATOON_Feature_Modules::ensure_loaded( 'data_tools' );
			}
			if ( current_user_can( 'manage_options' ) && class_exists( 'YATOON_Backup_Migration' ) ) {
				YATOON_Backup_Migration::render_controls();
			}
			?>
			<section class="yatoon-import-card yatoon-export-card">
				<div class="yatoon-export-layout">
					<div>
						<h2><?php esc_html_e( 'Portable CSV exports', 'yatoon-booking-system' ); ?></h2>
						<p><?php esc_html_e( 'Download selected UTF-8 CSV files for spreadsheets and manual data transfer. These are convenient data exports, not a complete restorable backup.', 'yatoon-booking-system' ); ?></p>
					</div>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'yatoon_export_portable_data' ); ?>
						<input type="hidden" name="action" value="yatoon_export_portable_data">
						<label for="yatoon-export-type"><?php esc_html_e( 'Export file', 'yatoon-booking-system' ); ?></label>
						<select id="yatoon-export-type" name="export_type"><?php foreach ( $export_types as $export_key => $export_label ) : ?><option value="<?php echo esc_attr( $export_key ); ?>"><?php echo esc_html( $export_label ); ?></option><?php endforeach; ?></select>
						<div class="yatoon-import-actions"><button class="button button-primary" type="submit"><?php esc_html_e( 'Download export', 'yatoon-booking-system' ); ?></button></div>
					</form>
				</div>
				<p class="yatoon-export-note"><strong><?php esc_html_e( 'Privacy notice:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Client and appointment exports contain personal information. Store them securely. Use Complete Yatoon backup above when you need an exact cross-site restore.', 'yatoon-booking-system' ); ?></p>
			</section>
			<h2 style="margin:26px 0 0"><?php esc_html_e( 'Import into Yatoon', 'yatoon-booking-system' ); ?></h2>
			<div class="yatoon-import-grid">
				<section class="yatoon-import-card">
					<h2><?php esc_html_e( 'Generic CSV', 'yatoon-booking-system' ); ?></h2>
					<p class="yatoon-import-help"><?php esc_html_e( 'Works with exports from most booking systems. UTF-8 CSV, up to 5 MB and 20,000 rows per run.', 'yatoon-booking-system' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data">
						<?php wp_nonce_field( 'yatoon_run_import' ); ?>
						<input type="hidden" name="action" value="yatoon_run_import">
						<input type="hidden" name="source" value="csv">
						<?php if ( $from_wizard ) : ?><input type="hidden" name="from_wizard" value="1"><?php endif; ?>
						<label for="yatoon-import-entity"><?php esc_html_e( 'Data type', 'yatoon-booking-system' ); ?></label>
						<select id="yatoon-import-entity" name="entity"><option value="services"><?php esc_html_e( 'Services', 'yatoon-booking-system' ); ?></option><option value="staff"><?php esc_html_e( 'Staff', 'yatoon-booking-system' ); ?></option><option value="clients"><?php esc_html_e( 'Clients', 'yatoon-booking-system' ); ?></option></select>
						<label for="yatoon-import-file"><?php esc_html_e( 'CSV file', 'yatoon-booking-system' ); ?></label>
						<input id="yatoon-import-file" name="import_file" type="file" accept=".csv,text/csv" required>
						<label><input type="checkbox" name="dry_run" value="1" checked> <?php esc_html_e( 'Preview only (recommended first)', 'yatoon-booking-system' ); ?></label>
						<div class="yatoon-import-actions"><button class="button button-primary" type="submit"><?php esc_html_e( 'Check CSV', 'yatoon-booking-system' ); ?></button></div>
					</form>
				</section>

				<?php if ( class_exists( 'YATOON_SaaS_Import' ) ) : ?>
					<?php foreach ( array_intersect_key( YATOON_SaaS_Import::sources(), array_flip( array( 'fresha', 'booksy', 'vagaro' ) ) ) as $source => $label ) : ?>
						<section class="yatoon-import-card yatoon-saas-import-card">
							<h2><?php echo esc_html( $label ); ?></h2>
							<p class="yatoon-import-help"><?php esc_html_e( 'Import customers, appointment history, remaining package visits, and gift card balances from a CSV export. You can preview column matching before anything is saved and undo a completed import.', 'yatoon-booking-system' ); ?></p>
							<div class="yatoon-import-actions"><a class="button button-primary" href="<?php echo esc_url( add_query_arg( array( 'page' => 'yatoon-migrate', 'source' => $source ), admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'Open importer', 'yatoon-booking-system' ); ?></a></div>
						</section>
					<?php endforeach; ?>
				<?php endif; ?>

				<?php foreach ( array( 'bookly' => 'Bookly', 'amelia' => 'Amelia', 'latepoint' => 'LatePoint' ) as $source => $label ) : ?>
					<section class="yatoon-import-card">
						<h2><?php echo esc_html( $label ); ?></h2>
						<p><span class="yatoon-import-status <?php echo $detected[ $source ] ? 'is-ready' : ''; ?>"><?php echo esc_html( $detected[ $source ] ? __( 'Detected', 'yatoon-booking-system' ) : __( 'Not detected', 'yatoon-booking-system' ) ); ?></span></p>
						<p class="yatoon-import-help"><?php esc_html_e( 'Imports directly from the existing WordPress tables. The source plugin data is never changed or deleted.', 'yatoon-booking-system' ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<?php wp_nonce_field( 'yatoon_run_import' ); ?>
							<input type="hidden" name="action" value="yatoon_run_import"><input type="hidden" name="source" value="<?php echo esc_attr( $source ); ?>">
							<?php if ( $from_wizard ) : ?><input type="hidden" name="from_wizard" value="1"><?php endif; ?>
							<label><input type="checkbox" name="entities[]" value="services" checked> <?php esc_html_e( 'Services', 'yatoon-booking-system' ); ?></label>
							<label><input type="checkbox" name="entities[]" value="staff" checked> <?php esc_html_e( 'Staff', 'yatoon-booking-system' ); ?></label>
							<label><input type="checkbox" name="entities[]" value="clients" checked> <?php esc_html_e( 'Clients', 'yatoon-booking-system' ); ?></label>
							<label><input type="checkbox" name="dry_run" value="1" checked> <?php esc_html_e( 'Preview only (recommended first)', 'yatoon-booking-system' ); ?></label>
							<div class="yatoon-import-actions"><button class="button button-primary" type="submit" <?php disabled( ! $detected[ $source ] ); ?>><?php esc_html_e( 'Preview migration', 'yatoon-booking-system' ); ?></button></div>
						</form>
					</section>
				<?php endforeach; ?>

				<section class="yatoon-import-card">
					<h2><?php esc_html_e( 'Square', 'yatoon-booking-system' ); ?></h2>
					<p class="yatoon-import-help"><?php esc_html_e( 'Square is imported through Yatoon\'s version-aware catalog sync so service variation IDs, staff eligibility, bookings, and future updates stay connected.', 'yatoon-booking-system' ); ?></p>
					<div class="yatoon-import-actions"><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=yatoon-booking-system&section=platform' ) ); ?>"><?php esc_html_e( 'Open Square setup', 'yatoon-booking-system' ); ?></a><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=sbs-services' ) ); ?>"><?php esc_html_e( 'Open service sync', 'yatoon-booking-system' ); ?></a></div>
				</section>
			</div>
			<div class="yatoon-import-card" style="max-width:1080px;margin-top:16px"><h2><?php esc_html_e( 'Before you import', 'yatoon-booking-system' ); ?></h2><ol class="yatoon-import-checklist"><li><?php esc_html_e( 'Create a database backup from Tools > Operations.', 'yatoon-booking-system' ); ?></li><li><?php esc_html_e( 'Preview and review the detected row counts.', 'yatoon-booking-system' ); ?></li><li><?php esc_html_e( 'Uncheck Preview only and run again to save.', 'yatoon-booking-system' ); ?></li><li><?php esc_html_e( 'Review staff-to-service assignments after migration.', 'yatoon-booking-system' ); ?></li></ol></div>
		</div>
		<?php
	}

	private static function export_datasets() {
		return array(
			'services'        => array( 'yatoon_services', 'services.csv', array( 'id', 'square_id', 'name', 'description', 'duration_minutes', 'price', 'estimated_cost', 'category', 'image_url', 'is_active', 'is_addon_only', 'require_policy', 'require_consent', 'allow_staff_select', 'allow_design_upload', 'buffer_before_min', 'processing_time_min', 'cleanup_time_min', 'buffer_after_min', 'min_lead_time_min', 'sort_order', 'is_featured', 'created_at', 'updated_at' ) ),
			'service_options' => array( 'yatoon_service_options', 'service-options.csv', array( 'id', 'service_id', 'square_id', 'square_version', 'name', 'description', 'duration_minutes', 'price_modifier', 'is_required', 'group_name', 'badge_label', 'sort_order', 'created_at', 'updated_at' ) ),
			'staff'           => array( 'yatoon_staff', 'staff.csv', array( 'id', 'square_id', 'name', 'email', 'phone', 'bio', 'image_url', 'calendar_color', 'is_bookable', 'is_active', 'sort_order', 'portal_role', 'created_at', 'updated_at' ) ),
			'staff_services'  => array( 'yatoon_staff_services', 'staff-service-assignments.csv', array( 'id', 'staff_id', 'service_id', 'duration_minutes', 'price_override', 'option_duration_overrides', 'created_at' ) ),
			'clients'         => array( 'yatoon_clients', 'clients.csv', array( 'id', 'customer_name', 'customer_email', 'customer_phone', 'notes', 'allergies', 'preferences', 'preferred_staff', 'tags', 'created_at', 'updated_at' ) ),
			'bookings'        => array( 'yatoon_bookings', 'appointments.csv', array( 'id', 'square_booking_id', 'customer_name', 'customer_email', 'customer_phone', 'client_timezone', 'booking_timezone', 'location_id', 'service_id', 'staff_id', 'start_time', 'end_time', 'status', 'notes', 'design_attachment_id', 'design_image_url', 'total_price', 'net_amount', 'tax_rate', 'tax_amount', 'tax_inclusive', 'tip_amount', 'square_synced', 'is_any_staff', 'google_event_id', 'consent_accepted', 'consent_signed_at', 'policy_acknowledged', 'policy_acknowledged_at', 'payment_status', 'payment_updated_at', 'deposit_amount', 'deposit_paid', 'created_at', 'created_at_gmt', 'updated_at' ) ),
			'booking_options' => array( 'yatoon_booking_options', 'appointment-options.csv', array( 'id', 'booking_id', 'option_id', 'created_at' ) ),
			'locations'       => array( 'yatoon_locations', 'locations.csv', array( 'id', 'square_id', 'name', 'address', 'phone', 'timezone', 'is_active', 'created_at', 'updated_at' ) ),
		);
	}

	public static function handle_export() {
		if ( ! YATOON_Access::owner() ) {
			wp_die( esc_html__( 'You do not have permission to export data.', 'yatoon-booking-system' ) );
		}
		check_admin_referer( 'yatoon_export_portable_data' );
		$type     = sanitize_key( wp_unslash( $_POST['export_type'] ?? '' ) );
		$datasets = self::export_datasets();
		if ( 'all' === $type ) {
			self::download_complete_export( $datasets );
		}
		if ( ! isset( $datasets[ $type ] ) || in_array( $type, array( 'service_options', 'staff_services', 'booking_options', 'locations' ), true ) ) {
			wp_die( esc_html__( 'Choose a valid export file.', 'yatoon-booking-system' ) );
		}
		self::send_download_headers( 'yatoon-' . $datasets[ $type ][1], 'text/csv; charset=UTF-8' );
		$handle = fopen( 'php://output', 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			wp_die( esc_html__( 'The export file could not be created.', 'yatoon-booking-system' ) );
		}
		fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		self::write_dataset_csv( $handle, $datasets[ $type ] );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	private static function download_complete_export( $datasets ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			wp_die( esc_html__( 'ZIP export is unavailable on this server. Download the individual CSV files instead.', 'yatoon-booking-system' ) );
		}
		$zip_path = wp_tempnam( 'yatoon-portable-export.zip' );
		$zip      = new ZipArchive();
		if ( ! $zip_path || true !== $zip->open( $zip_path, ZipArchive::OVERWRITE ) ) {
			wp_die( esc_html__( 'The export ZIP could not be opened.', 'yatoon-booking-system' ) );
		}
		$temp_csvs = array();
		foreach ( $datasets as $dataset ) {
			$csv_path = wp_tempnam( $dataset[1] );
			$handle   = $csv_path ? fopen( $csv_path, 'wb' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( ! $handle ) {
				$zip->close();
				foreach ( $temp_csvs as $temp_csv ) { wp_delete_file( $temp_csv ); }
				wp_delete_file( $zip_path );
				wp_die( esc_html__( 'One of the export CSV files could not be created.', 'yatoon-booking-system' ) );
			}
			fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			self::write_dataset_csv( $handle, $dataset );
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$temp_csvs[] = $csv_path;
			$zip->addFile( $csv_path, $dataset[1] );
		}
		$zip->addFromString( 'README.txt', "Yatoon Booking portable export\r\nCreated: " . gmdate( 'Y-m-d H:i:s' ) . " UTC\r\n\r\nUTF-8 CSV files are included for services, options, staff, assignments, clients, appointments, appointment options, and locations.\r\nSecurity-sensitive tokens, credentials, payment-provider IDs, signatures, and webhook data are excluded.\r\nThis archive contains personal information; store it securely. For a full restorable snapshot use Tools > Operations.\r\n" );
		$zip->close();
		foreach ( $temp_csvs as $temp_csv ) { wp_delete_file( $temp_csv ); }
		self::send_download_headers( 'yatoon-booking-portable-' . gmdate( 'Y-m-d-His' ) . '.zip', 'application/zip', filesize( $zip_path ) );
		readfile( $zip_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		wp_delete_file( $zip_path );
		exit;
	}

	private static function write_dataset_csv( $handle, $dataset ) {
		global $wpdb;
		$table = $wpdb->prefix . $dataset[0];
		if ( ! self::table_exists( $table ) ) {
			fputcsv( $handle, $dataset[2] );
			return;
		}
		$available = yatoon_db_get_col( "SHOW COLUMNS FROM `{$table}`", 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$columns   = array_values( array_intersect( $dataset[2], $available ) );
		if ( empty( $columns ) || ! in_array( 'id', $columns, true ) ) {
			fputcsv( $handle, $dataset[2] );
			return;
		}
		fputcsv( $handle, $columns );
		$column_sql = '`' . implode( '`,`', $columns ) . '`';
		$last_id    = 0;
		do {
			$query = $wpdb->prepare( "SELECT {$column_sql} FROM `{$table}` WHERE `id` > %d ORDER BY `id` ASC LIMIT %d", $last_id, self::EXPORT_BATCH ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows  = yatoon_db_get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
			foreach ( $rows as $row ) {
				$last_id = (int) $row['id'];
				fputcsv( $handle, array_map( array( __CLASS__, 'protect_csv_cell' ), array_values( $row ) ) );
			}
		} while ( count( $rows ) === self::EXPORT_BATCH );
	}

	private static function protect_csv_cell( $value ) {
		$value = null === $value ? '' : (string) $value;
		return preg_match( '/^[=+\-@\t\r]/u', $value ) ? "'" . $value : $value;
	}

	private static function send_download_headers( $filename, $mime, $length = null ) {
		while ( ob_get_level() ) { ob_end_clean(); }
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $filename ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		if ( null !== $length ) { header( 'Content-Length: ' . (string) (int) $length ); }
	}

	public static function handle_import() {
		if ( ! YATOON_Access::owner() ) {
			wp_die( esc_html__( 'You do not have permission to import data.', 'yatoon-booking-system' ) );
		}
		check_admin_referer( 'yatoon_run_import' );
		$source  = sanitize_key( wp_unslash( $_POST['source'] ?? '' ) );
		$dry_run = ! empty( $_POST['dry_run'] );
		try {
			if ( 'csv' === $source ) {
				$entity = sanitize_key( wp_unslash( $_POST['entity'] ?? '' ) );
				$rows   = self::read_csv_upload();
				$result = self::import_rows( $source, $entity, $rows, $dry_run );
			} elseif ( in_array( $source, array( 'bookly', 'amelia', 'latepoint' ), true ) ) {
				$entities = array_intersect( array_map( 'sanitize_key', (array) wp_unslash( $_POST['entities'] ?? array() ) ), array( 'services', 'staff', 'clients' ) );
				$result   = self::import_native_source( $source, $entities, $dry_run );
			} else {
				throw new RuntimeException( __( 'Unknown import source.', 'yatoon-booking-system' ) );
			}
			$message = sprintf(
				/* translators: 1: mode, 2: rows checked, 3: new rows, 4: updated rows, 5: skipped rows. */
				__( '%1$s complete: %2$d checked, %3$d new, %4$d updated, %5$d skipped.', 'yatoon-booking-system' ),
				$dry_run ? __( 'Preview', 'yatoon-booking-system' ) : __( 'Import', 'yatoon-booking-system' ),
				$result['checked'],
				$result['created'],
				$result['updated'],
				$result['skipped']
			);
			set_transient( 'yatoon_import_result_' . get_current_user_id(), array(
				'message' => $message,
				'report'  => $result['report'] ?? array(),
				'preview' => $dry_run,
			), MINUTE_IN_SECONDS );
		} catch ( Throwable $error ) {
			set_transient( 'yatoon_import_result_' . get_current_user_id(), array( 'error' => true, 'message' => $error->getMessage() ), MINUTE_IN_SECONDS );
		}
		$redirect_url = admin_url( 'admin.php?page=yatoon-import' );
		if ( ! empty( $_POST['from_wizard'] ) ) {
			$redirect_url = add_query_arg( 'from', 'wizard', $redirect_url );
		}
		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Render the bounded conflict detail collected during preview/import.
	 *
	 * The report lives in the existing short-lived result transient, so it adds
	 * no durable storage and never exposes uploaded CSV contents after expiry.
	 */
	private static function render_conflict_report( $report, $preview ) {
		$review_count = (int) ( $report['ambiguous'] ?? 0 ) + (int) ( $report['file_duplicates'] ?? 0 );
		$clear_class  = 0 === $review_count && 0 === (int) ( $report['invalid'] ?? 0 ) ? ' is-clear' : '';
		?>
		<section class="yatoon-import-card yatoon-import-report<?php echo esc_attr( $clear_class ); ?>">
			<h2><?php esc_html_e( 'Import conflict report', 'yatoon-booking-system' ); ?></h2>
			<p class="yatoon-import-help">
				<?php echo esc_html( $preview
					? __( 'Preview only: no records were changed. Review matches and warnings before running the import.', 'yatoon-booking-system' )
					: __( 'Import result: matched records were updated, invalid or ambiguous rows were skipped.', 'yatoon-booking-system' ) ); ?>
			</p>
			<div class="yatoon-import-report-cards">
				<div class="yatoon-import-report-card"><strong><?php echo esc_html( (int) ( $report['matched_updates'] ?? 0 ) ); ?></strong><span><?php esc_html_e( 'Matched updates', 'yatoon-booking-system' ); ?></span></div>
				<div class="yatoon-import-report-card"><strong><?php echo esc_html( (int) ( $report['invalid'] ?? 0 ) ); ?></strong><span><?php esc_html_e( 'Invalid / incomplete', 'yatoon-booking-system' ); ?></span></div>
				<div class="yatoon-import-report-card"><strong><?php echo esc_html( (int) ( $report['ambiguous'] ?? 0 ) ); ?></strong><span><?php esc_html_e( 'Ambiguous matches', 'yatoon-booking-system' ); ?></span></div>
				<div class="yatoon-import-report-card"><strong><?php echo esc_html( (int) ( $report['file_duplicates'] ?? 0 ) ); ?></strong><span><?php esc_html_e( 'Repeated in file', 'yatoon-booking-system' ); ?></span></div>
			</div>
			<?php if ( ! empty( $report['samples'] ) ) : ?>
				<div class="yatoon-import-report-table">
					<table class="widefat striped">
						<thead><tr><th><?php esc_html_e( 'Row', 'yatoon-booking-system' ); ?></th><th><?php esc_html_e( 'Record', 'yatoon-booking-system' ); ?></th><th><?php esc_html_e( 'Finding', 'yatoon-booking-system' ); ?></th><th><?php esc_html_e( 'Result', 'yatoon-booking-system' ); ?></th></tr></thead>
						<tbody>
						<?php foreach ( (array) $report['samples'] as $sample ) : ?>
							<tr>
								<td><?php echo esc_html( (int) ( $sample['row'] ?? 0 ) ); ?></td>
								<td><strong><?php echo esc_html( (string) ( $sample['label'] ?? '' ) ); ?></strong></td>
								<td><?php echo esc_html( (string) ( $sample['message'] ?? '' ) ); ?></td>
								<td><?php echo esc_html( (string) ( $sample['result'] ?? '' ) ); ?></td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<p class="yatoon-import-help"><?php esc_html_e( 'The table shows a limited sample; the counters cover the complete file.', 'yatoon-booking-system' ); ?></p>
			<?php else : ?>
				<p><strong><?php esc_html_e( 'No conflicts or incomplete rows were found.', 'yatoon-booking-system' ); ?></strong></p>
			<?php endif; ?>
		</section>
		<?php
	}

	private static function read_csv_upload() {
		// Upload paths cannot be text-sanitized; the authenticated caller and the structural, size, MIME, and CSV checks below validate this array.
		$file = isset( $_FILES['import_file'] ) ? $_FILES['import_file'] : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			throw new RuntimeException( __( 'Choose a CSV file to continue.', 'yatoon-booking-system' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception; the message is escaped wherever it is displayed.
		}
		if ( UPLOAD_ERR_OK !== (int) $file['error'] || (int) $file['size'] > self::MAX_FILE_BYTES ) {
			throw new RuntimeException( __( 'The CSV could not be read or is larger than 5 MB.', 'yatoon-booking-system' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception; the message is escaped wherever it is displayed.
		}
		if ( 'csv' !== strtolower( pathinfo( sanitize_file_name( $file['name'] ), PATHINFO_EXTENSION ) ) ) {
			throw new RuntimeException( __( 'Only .csv files are accepted.', 'yatoon-booking-system' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception; the message is escaped wherever it is displayed.
		}
		$checked = wp_check_filetype_and_ext( $file['tmp_name'], sanitize_file_name( $file['name'] ), array( 'csv' => 'text/csv' ) );
		if ( ! empty( $checked['ext'] ) && 'csv' !== $checked['ext'] ) {
			throw new RuntimeException( __( 'The uploaded file is not a valid CSV.', 'yatoon-booking-system' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception; the message is escaped wherever it is displayed.
		}
		$handle = fopen( $file['tmp_name'], 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $handle ) {
			throw new RuntimeException( __( 'The CSV file could not be opened.', 'yatoon-booking-system' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception; the message is escaped wherever it is displayed.
		}
		$headers = fgetcsv( $handle );
		if ( ! is_array( $headers ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			throw new RuntimeException( __( 'The CSV has no header row.', 'yatoon-booking-system' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception; the message is escaped wherever it is displayed.
		}
		$headers = array_map( array( __CLASS__, 'normalize_header' ), $headers );
		$rows    = array();
		while ( ( $values = fgetcsv( $handle ) ) !== false && count( $rows ) < self::MAX_ROWS ) {
			$values = array_pad( $values, count( $headers ), '' );
			$rows[] = array_combine( $headers, array_slice( $values, 0, count( $headers ) ) );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $rows;
	}

	private static function normalize_header( $header ) {
		$header = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header );
		return sanitize_key( str_replace( array( ' ', '-' ), '_', strtolower( trim( $header ) ) ) );
	}

	private static function value( $row, $aliases, $default = '' ) {
		foreach ( $aliases as $alias ) {
			$key = self::normalize_header( $alias );
			if ( isset( $row[ $key ] ) && '' !== trim( (string) $row[ $key ] ) ) {
				return trim( (string) $row[ $key ] );
			}
		}
		return $default;
	}

	private static function import_native_source( $source, $entities, $dry_run ) {
		global $wpdb;
		$rows_by_entity = array();
		if ( 'bookly' === $source ) {
			if ( in_array( 'services', $entities, true ) && self::table_exists( $wpdb->prefix . 'bookly_services' ) ) {
				$rows_by_entity['services'] = yatoon_db_get_results( "SELECT id,title AS name,CEIL(duration/60) AS duration_minutes,price,category_id FROM {$wpdb->prefix}bookly_services", ARRAY_A );
			}
			if ( in_array( 'staff', $entities, true ) && self::table_exists( $wpdb->prefix . 'bookly_staff' ) ) {
				$rows_by_entity['staff'] = yatoon_db_get_results( "SELECT id,full_name AS name,email,phone,visibility FROM {$wpdb->prefix}bookly_staff", ARRAY_A );
			}
			if ( in_array( 'clients', $entities, true ) && self::table_exists( $wpdb->prefix . 'bookly_customers' ) ) {
				$rows_by_entity['clients'] = yatoon_db_get_results( "SELECT id,full_name AS name,first_name,last_name,email,phone,notes FROM {$wpdb->prefix}bookly_customers", ARRAY_A );
			}
		} elseif ( 'amelia' === $source ) {
			if ( in_array( 'services', $entities, true ) && self::table_exists( $wpdb->prefix . 'amelia_services' ) ) {
				$rows_by_entity['services'] = yatoon_db_get_results( "SELECT id,name,CEIL(duration/60) AS duration_minutes,price,status,categoryId AS category_id FROM {$wpdb->prefix}amelia_services", ARRAY_A );
			}
			if ( self::table_exists( $wpdb->prefix . 'amelia_users' ) ) {
				if ( in_array( 'staff', $entities, true ) ) {
					$rows_by_entity['staff'] = yatoon_db_get_results( "SELECT id,CONCAT(firstName,' ',lastName) AS name,email,phone,status FROM {$wpdb->prefix}amelia_users WHERE type IN ('provider','employee')", ARRAY_A );
				}
				if ( in_array( 'clients', $entities, true ) ) {
					$rows_by_entity['clients'] = yatoon_db_get_results( "SELECT id,CONCAT(firstName,' ',lastName) AS name,firstName AS first_name,lastName AS last_name,email,phone,note AS notes FROM {$wpdb->prefix}amelia_users WHERE type='customer'", ARRAY_A );
				}
			}
		} else {
			if ( in_array( 'services', $entities, true ) && self::table_exists( $wpdb->prefix . 'os_services' ) ) {
				$rows_by_entity['services'] = yatoon_db_get_results( "SELECT id,name,description,duration,charge_amount AS price FROM {$wpdb->prefix}os_services", ARRAY_A );
			}
			if ( in_array( 'staff', $entities, true ) && self::table_exists( $wpdb->prefix . 'os_agents' ) ) {
				$rows_by_entity['staff'] = yatoon_db_get_results( "SELECT id,CONCAT(first_name,' ',last_name) AS name,email,phone AS phone_number FROM {$wpdb->prefix}os_agents", ARRAY_A );
			}
			if ( in_array( 'clients', $entities, true ) && self::table_exists( $wpdb->prefix . 'os_customers' ) ) {
				$rows_by_entity['clients'] = yatoon_db_get_results( "SELECT id,first_name,last_name,email,phone AS phone_number,notes FROM {$wpdb->prefix}os_customers", ARRAY_A );
			}
		}
		$total = array(
			'checked' => 0,
			'created' => 0,
			'updated' => 0,
			'skipped' => 0,
			'report'  => array( 'matched_updates' => 0, 'invalid' => 0, 'ambiguous' => 0, 'file_duplicates' => 0, 'samples' => array() ),
		);
		foreach ( $rows_by_entity as $entity => $rows ) {
			$part = self::import_rows( $source, $entity, $rows, $dry_run );
			foreach ( array( 'checked', 'created', 'updated', 'skipped' ) as $key ) {
				$total[ $key ] += $part[ $key ];
			}
			foreach ( array( 'matched_updates', 'invalid', 'ambiguous', 'file_duplicates' ) as $key ) {
				$total['report'][ $key ] += (int) ( $part['report'][ $key ] ?? 0 );
			}
			$total['report']['samples'] = array_slice(
				array_merge( $total['report']['samples'], (array) ( $part['report']['samples'] ?? array() ) ),
				0,
				30
			);
		}
		return $total;
	}

	private static function import_rows( $source, $entity, $rows, $dry_run ) {
		if ( ! in_array( $entity, array( 'services', 'staff', 'clients' ), true ) ) {
			throw new RuntimeException( __( 'Choose services, staff, or clients.', 'yatoon-booking-system' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal exception; the message is escaped wherever it is displayed.
		}
		$result = array(
			'checked' => 0,
			'created' => 0,
			'updated' => 0,
			'skipped' => 0,
			'report'  => array(
				'matched_updates' => 0,
				'invalid'          => 0,
				'ambiguous'        => 0,
				'file_duplicates'  => 0,
				'samples'          => array(),
			),
		);
		$seen = array();
		foreach ( array_slice( (array) $rows, 0, self::MAX_ROWS ) as $index => $row ) {
			++$result['checked'];
			$detail  = array();
			$outcome = self::upsert_row( $source, $entity, (array) $row, $dry_run, $detail );
			++$result[ $outcome ];

			$type = (string) ( $detail['type'] ?? '' );
			if ( 'update' === $type ) {
				++$result['report']['matched_updates'];
			} elseif ( 'invalid' === $type ) {
				++$result['report']['invalid'];
			} elseif ( 'ambiguous' === $type ) {
				++$result['report']['ambiguous'];
			}

			$file_duplicate = false;
			foreach ( (array) ( $detail['identities'] ?? array() ) as $identity ) {
				if ( isset( $seen[ $identity ] ) ) {
					$file_duplicate = true;
				} else {
					$seen[ $identity ] = $index + 2;
				}
			}
			if ( $file_duplicate ) {
				++$result['report']['file_duplicates'];
			}

			// Keep the transient small while still giving the owner actionable
			// row numbers. Conflicts and invalid rows take priority over ordinary
			// matched updates, which are already represented by their counter.
			if ( ( in_array( $type, array( 'invalid', 'ambiguous' ), true ) || $file_duplicate ) && count( $result['report']['samples'] ) < 30 ) {
				$result['report']['samples'][] = array(
					'row'     => $index + 2,
					'label'   => (string) ( $detail['label'] ?? __( 'Unnamed record', 'yatoon-booking-system' ) ),
					'message' => $file_duplicate && ! in_array( $type, array( 'invalid', 'ambiguous' ), true )
						? __( 'The same identity appears more than once in this file.', 'yatoon-booking-system' )
						: (string) ( $detail['message'] ?? '' ),
					'result'  => in_array( $type, array( 'invalid', 'ambiguous' ), true )
						? __( 'Skipped', 'yatoon-booking-system' )
						: __( 'Review duplicate', 'yatoon-booking-system' ),
				);
			}
		}
		return $result;
	}

	private static function upsert_row( $source, $entity, $row, $dry_run, &$detail = null ) {
		global $wpdb;
		$detail = array();
		if ( 'services' === $entity ) {
			$name = sanitize_text_field( self::value( $row, array( 'name', 'title', 'service_name' ) ) );
			if ( '' === $name ) {
				$detail = array( 'type' => 'invalid', 'label' => __( 'Unnamed service', 'yatoon-booking-system' ), 'message' => __( 'A service name is required.', 'yatoon-booking-system' ) );
				return 'skipped';
			}
			$external = sanitize_text_field( self::value( $row, array( 'square_id', 'external_id', 'id' ), md5( $name ) ) );
			$key      = substr( 'import:' . $source . ':' . $external, 0, 255 );
			$matches  = (array) yatoon_db_get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_services WHERE square_id=%s OR name=%s LIMIT 2", $key, $name ) );
			$matches  = array_values( array_unique( array_map( 'intval', $matches ) ) );
			$detail['identities'] = array( 'service-key:' . strtolower( $key ), 'service-name:' . strtolower( $name ) );
			$detail['label']      = $name;
			if ( count( $matches ) > 1 ) {
				$detail['type']    = 'ambiguous';
				$detail['message'] = __( 'The source ID and service name match different existing services.', 'yatoon-booking-system' );
				return 'skipped';
			}
			$existing = (int) ( $matches[0] ?? 0 );
			$data = array( 'square_id' => $key, 'name' => $name, 'description' => sanitize_textarea_field( self::value( $row, array( 'description', 'info' ) ) ), 'duration_minutes' => max( 1, (int) self::value( $row, array( 'duration_minutes', 'duration', 'length' ), 30 ) ), 'price' => max( 0, (float) self::value( $row, array( 'price', 'cost' ), 0 ) ), 'category' => sanitize_text_field( self::value( $row, array( 'category', 'category_name', 'category_id' ) ) ), 'is_active' => in_array( strtolower( self::value( $row, array( 'status', 'active', 'is_active' ), 'active' ) ), array( '0', 'inactive', 'disabled', 'hidden' ), true ) ? 0 : 1 );
			if ( ! $dry_run ) { $existing ? yatoon_db_update( $wpdb->prefix . 'yatoon_services', $data, array( 'id' => $existing ) ) : yatoon_db_insert( $wpdb->prefix . 'yatoon_services', $data ); }
			$detail['type']    = $existing ? 'update' : 'create';
			$detail['message'] = $existing ? __( 'Matched an existing service by source ID or name.', 'yatoon-booking-system' ) : '';
			return $existing ? 'updated' : 'created';
		}
		if ( 'staff' === $entity ) {
			$name = sanitize_text_field( self::value( $row, array( 'name', 'full_name', 'display_name' ) ) );
			if ( '' === $name ) {
				$detail = array( 'type' => 'invalid', 'label' => __( 'Unnamed staff member', 'yatoon-booking-system' ), 'message' => __( 'A staff name is required.', 'yatoon-booking-system' ) );
				return 'skipped';
			}
			$email    = sanitize_email( self::value( $row, array( 'email', 'email_address' ) ) );
			$external = sanitize_text_field( self::value( $row, array( 'square_id', 'external_id', 'id' ), md5( $email . $name ) ) );
			$key      = substr( 'import:' . $source . ':' . $external, 0, 255 );
			$matches  = (array) yatoon_db_get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_staff WHERE square_id=%s OR (email<>'' AND email=%s) LIMIT 2", $key, $email ) );
			$matches  = array_values( array_unique( array_map( 'intval', $matches ) ) );
			$detail['identities'] = array_filter( array( 'staff-key:' . strtolower( $key ), $email ? 'staff-email:' . strtolower( $email ) : '' ) );
			$detail['label']      = $name;
			if ( count( $matches ) > 1 ) {
				$detail['type']    = 'ambiguous';
				$detail['message'] = __( 'The source ID and email match different existing staff members.', 'yatoon-booking-system' );
				return 'skipped';
			}
			$existing = (int) ( $matches[0] ?? 0 );
			$data = array( 'square_id' => $key, 'name' => $name, 'email' => $email, 'phone' => sanitize_text_field( self::value( $row, array( 'phone', 'phone_number' ) ) ), 'is_active' => in_array( strtolower( self::value( $row, array( 'status', 'active', 'is_active' ), 'active' ) ), array( '0', 'inactive', 'disabled' ), true ) ? 0 : 1, 'is_bookable' => in_array( strtolower( self::value( $row, array( 'visibility', 'bookable', 'is_bookable' ), 'public' ) ), array( '0', 'private', 'disabled', 'hidden' ), true ) ? 0 : 1 );

			// The Free plan's active-staff cap is a server-side business rule,
			// not a disabled button on the Staff screen. The admin and REST
			// paths both ask YATOON_License::can_create_staff() before writing;
			// a CSV import must ask too, or the cap is one upload away from
			// being irrelevant. Nothing is deleted and no row is refused: the
			// person is imported as inactive, which costs no seat, and the
			// report row says so. Activating them later goes through the Staff
			// screen, where the same rule applies.
			$seat_limited = false;
			if ( class_exists( 'YATOON_License' ) && ! empty( $data['is_active'] )
				&& ! YATOON_License::can_create_staff( 1, $existing ) ) {
				$data['is_active']   = 0;
				$data['is_bookable'] = 0;
				$seat_limited        = true;
			}

			if ( ! $dry_run ) { $existing ? yatoon_db_update( $wpdb->prefix . 'yatoon_staff', $data, array( 'id' => $existing ) ) : yatoon_db_insert( $wpdb->prefix . 'yatoon_staff', $data ); }
			$detail['type']    = $existing ? 'update' : 'create';
			$detail['message'] = $existing ? __( 'Matched an existing staff member by source ID or email.', 'yatoon-booking-system' ) : '';
			if ( $seat_limited ) {
				$detail['message'] = trim( $detail['message'] . ' ' . __( 'Imported as inactive: the Free plan active-staff limit is already reached. Upgrade to Pro, or deactivate another staff member, then activate this one on the Staff screen.', 'yatoon-booking-system' ) );
			}
			return $existing ? 'updated' : 'created';
		}
		$name = sanitize_text_field( self::value( $row, array( 'name', 'full_name', 'customer_name' ) ) );
		if ( '' === $name ) {
			$name = trim( sanitize_text_field( self::value( $row, array( 'first_name', 'firstname' ) ) ) . ' ' . sanitize_text_field( self::value( $row, array( 'last_name', 'lastname' ) ) ) );
		}
		$email = sanitize_email( self::value( $row, array( 'email', 'customer_email', 'email_address' ) ) );
		$phone = sanitize_text_field( self::value( $row, array( 'phone', 'customer_phone', 'phone_number' ) ) );
		$phone_digits = preg_replace( '/\D/', '', $phone );
		$detail['label'] = $name ?: __( 'Unnamed client', 'yatoon-booking-system' );
		$detail['identities'] = array_filter( array(
			$email ? 'client-email:' . strtolower( $email ) : '',
			$phone_digits ? 'client-phone:' . $phone_digits : '',
		) );
		if ( '' === $name || ( '' === $email && '' === $phone ) ) {
			$detail['type']    = 'invalid';
			$detail['message'] = __( 'A client name and either an email or phone number are required.', 'yatoon-booking-system' );
			return 'skipped';
		}
		if ( '' !== $phone && '' !== $email ) {
			$matches = (array) yatoon_db_get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_clients WHERE customer_phone=%s OR customer_email=%s LIMIT 2", $phone, $email ) );
		} elseif ( '' !== $phone ) {
			$matches = (array) yatoon_db_get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_clients WHERE customer_phone=%s LIMIT 2", $phone ) );
		} else {
			$matches = (array) yatoon_db_get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}yatoon_clients WHERE customer_email=%s LIMIT 2", $email ) );
		}
		$matches = array_values( array_unique( array_map( 'intval', $matches ) ) );
		if ( count( $matches ) > 1 ) {
			$detail['type']    = 'ambiguous';
			$detail['message'] = __( 'This row matches more than one existing client (a shared phone number, or an email and phone belonging to different records). Import it with a unique email address, or merge the clients first.', 'yatoon-booking-system' );
			return 'skipped';
		}
		$existing = (int) ( $matches[0] ?? 0 );
		$data = array( 'customer_name' => $name, 'customer_email' => $email, 'customer_phone' => $phone, 'notes' => sanitize_textarea_field( self::value( $row, array( 'notes', 'note', 'description' ) ) ) );
		if ( ! $dry_run ) { $existing ? yatoon_db_update( $wpdb->prefix . 'yatoon_clients', $data, array( 'id' => $existing ) ) : yatoon_db_insert( $wpdb->prefix . 'yatoon_clients', $data ); }
		$detail['type']    = $existing ? 'update' : 'create';
		$detail['message'] = $existing ? __( 'Matched an existing client by email or phone.', 'yatoon-booking-system' ) : '';
		return $existing ? 'updated' : 'created';
	}
}
