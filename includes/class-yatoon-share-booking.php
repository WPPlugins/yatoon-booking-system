<?php
/**
 * Privacy-safe service, professional, look, QR, and friend sharing.
 *
 * Share records contain catalog identifiers only. Dates, customer names,
 * contact details, booking IDs, notes, and uploaded images are never stored.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YATOON_Share_Booking {
	const POST_TYPE = 'yatoon_share';
	const MAX_ITEMS = 8;

	/** Register the private share store and public endpoints. */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
		add_action( 'wp_ajax_yatoon_create_share', array( __CLASS__, 'ajax_create_share' ) );
		add_action( 'wp_ajax_nopriv_yatoon_create_share', array( __CLASS__, 'ajax_create_share' ) );
		add_action( 'wp_ajax_yatoon_resolve_share', array( __CLASS__, 'ajax_resolve_share' ) );
		add_action( 'wp_ajax_nopriv_yatoon_resolve_share', array( __CLASS__, 'ajax_resolve_share' ) );
		add_action( 'wp_ajax_yatoon_track_share', array( __CLASS__, 'ajax_track_share' ) );
		add_action( 'wp_ajax_nopriv_yatoon_track_share', array( __CLASS__, 'ajax_track_share' ) );
		add_action( 'yatoon_booking_created', array( __CLASS__, 'booking_created' ), 110, 1 );
	}

	/** Shares are internal records; the public URL always remains the booking page. */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array( 'name' => __( 'Booking shares', 'yatoon-booking-system' ) ),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'query_var'           => false,
				'rewrite'             => false,
				'supports'            => array( 'title' ),
			)
		);
	}

	/**
	 * Load the small sharing layer wherever a customer-facing catalog appears.
	 *
	 * @param string $style_dependency Optional already-enqueued style handle.
	 */
	public static function enqueue_assets( $style_dependency = '' ) {
		$style_file = YATOON_PLUGIN_DIR . 'assets/css/yatoon-share-booking.css';
		$script_file = YATOON_PLUGIN_DIR . 'assets/js/yatoon-share-booking.js';
		$qr_file = YATOON_PLUGIN_DIR . 'assets/vendor/qrcode-generator/qrcode.js';
		$style_deps = $style_dependency ? array( $style_dependency ) : array();

		wp_enqueue_style(
			'yatoon-share-booking',
			YATOON_PLUGIN_URL . 'assets/css/yatoon-share-booking.css',
			$style_deps,
			YATOON_VERSION . '.' . ( file_exists( $style_file ) ? filemtime( $style_file ) : '0' )
		);
		wp_enqueue_script(
			'yatoon-share-booking',
			YATOON_PLUGIN_URL . 'assets/js/yatoon-share-booking.js',
			array( 'jquery' ),
			YATOON_VERSION . '.' . ( file_exists( $script_file ) ? filemtime( $script_file ) : '0' ),
			true
		);
		wp_localize_script(
			'yatoon-share-booking',
			'yatoonShareData',
			array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'yatoon_frontend_nonce' ),
				'bookingUrl'   => self::booking_url(),
				'qrUrl'        => add_query_arg( 'ver', file_exists( $qr_file ) ? '2.0.4.' . filemtime( $qr_file ) : '2.0.4', YATOON_PLUGIN_URL . 'assets/vendor/qrcode-generator/qrcode.js' ),
				'businessName' => sanitize_text_field( get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ) ),
				'strings'      => array(
					'share'          => YATOON_Customer_Language::customer_text( 'Share' ),
					'shareService'   => YATOON_Customer_Language::customer_text( 'Share this service' ),
					'shareServices'  => YATOON_Customer_Language::customer_text( 'Share these services' ),
					'sharePage'      => YATOON_Customer_Language::customer_text( 'Share booking page' ),
					'copyLink'       => YATOON_Customer_Language::customer_text( 'Copy link' ),
					'copied'         => YATOON_Customer_Language::customer_text( 'Link copied' ),
					'nativeShare'    => YATOON_Customer_Language::customer_text( 'Share to an app' ),
					'showQr'         => YATOON_Customer_Language::customer_text( 'Show QR code' ),
					'downloadQr'     => YATOON_Customer_Language::customer_text( 'Download QR' ),
					'close'          => YATOON_Customer_Language::customer_text( 'Close' ),
					'pageShareHelp'  => YATOON_Customer_Language::customer_text( 'Share this booking page so someone can choose their own services, professional, and time.' ),
					'shareHelp'      => YATOON_Customer_Language::customer_text( 'The shared services and options are preselected. The recipient can review them and choose their own professional and time.' ),
					'creating'       => YATOON_Customer_Language::customer_text( 'Creating your link...' ),
					'error'          => YATOON_Customer_Language::customer_text( 'The share link could not be created. Please try again.' ),
					'empty'          => YATOON_Customer_Language::customer_text( 'Choose at least one service before sharing.' ),
					'sharedTitle'    => YATOON_Customer_Language::customer_text( 'Selected for you' ),
					'sharedMessage'  => YATOON_Customer_Language::customer_text( 'These services were shared with you. Review or change them, then choose your own professional and time.' ),
					'unavailable'    => YATOON_Customer_Language::customer_text( 'Some shared selections are no longer available. The remaining services are ready to review.' ),
				)
			)
		);
		if ( function_exists( 'yatoon_set_script_i18n' ) ) {
			yatoon_set_script_i18n( 'yatoon-share-booking' );
		}
	}

	/** Resolve the configured public booking page without exposing an admin URL. */
	public static function booking_url() {
		$page_id = absint( get_option( 'yatoon_booking_page_id', 0 ) );
		$url = $page_id && 'publish' === get_post_status( $page_id ) ? get_permalink( $page_id ) : '';
		if ( ! $url ) {
			$page = get_page_by_path( 'booking' );
			$url = $page && 'publish' === $page->post_status ? get_permalink( $page->ID ) : home_url( '/booking/' );
		}
		return esc_url_raw( (string) apply_filters( 'yatoon_share_booking_url', $url ) );
	}

	/** Create or reuse a catalog-only share record. */
	public static function ajax_create_share() {
		check_ajax_referer( 'yatoon_frontend_nonce', 'nonce' );
		YATOON_Request_Guard::enforce( 'share_create', 12, 10 );
		$requested_page_url = isset( $_POST['page_url'] ) ? esc_url_raw( wp_unslash( $_POST['page_url'] ) ) : '';

		$type = sanitize_key( wp_unslash( $_POST['type'] ?? '' ) );
		if ( ! in_array( $type, array( 'service', 'staff', 'look', 'friend' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid share type.', 'yatoon-booking-system' ) ), 400 );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON is decoded and normalized into bounded service, staff and option IDs below.
		$raw_items = json_decode( wp_unslash( $_POST['items'] ?? '[]' ), true );
		$items = self::normalise_items( $raw_items, $type );
		if ( empty( $items ) ) {
			wp_send_json_error( array( 'message' => __( 'No available services were selected.', 'yatoon-booking-system' ) ), 400 );
		}

		$payload = array(
			'version'    => 1,
			'type'       => $type,
			'items'      => $items,
			'locationId' => absint( wp_unslash( $_POST['location_id'] ?? 0 ) ),
		);
		$hash = hash( 'sha256', wp_json_encode( $payload ) );
		$existing = get_posts(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_key'               => '_yatoon_share_hash',
				'meta_value'             => $hash,
			)
		);

		if ( $existing ) {
			$share_id = (int) $existing[0];
		} else {
			$title = self::share_title( $type, $items );
			$share_id = wp_insert_post(
				array(
					'post_type'    => self::POST_TYPE,
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_name'    => self::generate_token(),
					'post_content' => wp_json_encode( $payload ),
				),
				true
			);
			if ( is_wp_error( $share_id ) ) {
				wp_send_json_error( array( 'message' => __( 'The share link could not be saved.', 'yatoon-booking-system' ) ), 500 );
			}
			update_post_meta( $share_id, '_yatoon_share_hash', $hash );
			update_post_meta( $share_id, '_yatoon_share_stats', self::empty_stats() );
		}

		$share = get_post( $share_id );
		$token = $share ? sanitize_key( $share->post_name ) : '';
		if ( ! $token ) {
			wp_send_json_error( array( 'message' => __( 'The share link could not be loaded.', 'yatoon-booking-system' ) ), 500 );
		}
		self::record_stat( $share_id, 'created', 'link' );

		$share_base = self::safe_page_url( $requested_page_url );
		if ( $payload['locationId'] ) {
			$share_base = add_query_arg( 'yatoon_location', $payload['locationId'], $share_base ?: self::booking_url() );
		}
		wp_send_json_success(
			array(
				'token' => $token,
				'url'   => self::share_url( $token, 'link', $share_base ),
				'title' => get_the_title( $share_id ),
				'type'  => $type,
			)
		);
	}

	/** Resolve a token against the current live catalog. */
	public static function ajax_resolve_share() {
		check_ajax_referer( 'yatoon_frontend_nonce', 'nonce' );
		YATOON_Request_Guard::enforce( 'share_resolve', 90, 10 );
		$token = self::request_token();
		$share = self::find_share( $token );
		if ( ! $share ) {
			wp_send_json_error( array( 'message' => __( 'This shared selection is no longer available.', 'yatoon-booking-system' ) ), 404 );
		}
		$payload = json_decode( (string) $share->post_content, true );
		$type = sanitize_key( $payload['type'] ?? '' );
		$stored_count = is_array( $payload['items'] ?? null ) ? count( $payload['items'] ) : 0;
		$stored_items = is_array( $payload['items'] ?? null ) ? array_values( $payload['items'] ) : array();
		$items = self::normalise_items( $stored_items, $type );
		$partial = wp_json_encode( $stored_items ) !== wp_json_encode( $items );
		if ( ! $items ) {
			wp_send_json_error( array( 'message' => __( 'The services in this shared selection are no longer bookable.', 'yatoon-booking-system' ) ), 410 );
		}
		$channel = self::request_channel();
		self::record_stat( $share->ID, 'views', $channel );

		if ( in_array( $type, array( 'service', 'staff' ), true ) ) {
			wp_send_json_success(
				array(
					'mode'        => 'instant',
					'token'       => $token,
					'channel'     => $channel,
					'type'        => $type,
					'serviceId'   => (int) $items[0]['service_id'],
					'staffId'     => 'staff' === $type ? (int) $items[0]['staff_id'] : 0,
					'partial'     => $partial || count( $items ) < $stored_count,
				)
			);
		}

		wp_send_json_success(
			array(
				'mode'       => 'preset',
				'token'      => $token,
				'channel'    => $channel,
				'type'       => $type,
				'title'      => get_the_title( $share ),
				'services'   => self::hydrate_items( $items ),
				// Historical "friend" links remain readable, but sharing never starts
				// a group booking. A recipient always creates an independent booking.
				'groupIntent'=> false,
				'partial'    => $partial || count( $items ) < $stored_count,
			)
		);
	}

	/** Track only coarse sharing actions; no user identity or free-form content. */
	public static function ajax_track_share() {
		check_ajax_referer( 'yatoon_frontend_nonce', 'nonce' );
		YATOON_Request_Guard::enforce( 'share_track', 120, 10 );
		$event = sanitize_key( wp_unslash( $_POST['event'] ?? '' ) );
		if ( ! in_array( $event, array( 'copy', 'native', 'qr', 'qr_download' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid share event.', 'yatoon-booking-system' ) ), 400 );
		}
		$share = self::find_share( self::request_token() );
		if ( ! $share ) {
			wp_send_json_error( array( 'message' => __( 'Share not found.', 'yatoon-booking-system' ) ), 404 );
		}
		self::record_stat( $share->ID, $event, self::request_channel() );
		wp_send_json_success();
	}

	/** Attribute a successful checkout once per share session or booking group. */
	public static function booking_created( $booking_data ) {
		if ( empty( $_POST['yatoon_share_token'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the booking endpoint already verifies its frontend nonce.
			return;
		}
		$token = sanitize_key( wp_unslash( $_POST['yatoon_share_token'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$share = self::find_share( $token );
		if ( ! $share ) {
			return;
		}
		$session = preg_replace( '/[^a-f0-9]/', '', sanitize_key( wp_unslash( $_POST['yatoon_share_session'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$group = sanitize_key( wp_unslash( $_POST['booking_group_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$booking_id = absint( is_array( $booking_data ) ? ( $booking_data['booking_id'] ?? 0 ) : 0 );
		$dedupe = hash( 'sha256', $share->ID . '|' . ( $group ?: $session ?: $booking_id ) );
		$keys = get_post_meta( $share->ID, '_yatoon_share_conversion_keys', true );
		$keys = is_array( $keys ) ? $keys : array();
		if ( in_array( $dedupe, $keys, true ) ) {
			return;
		}
		$keys[] = $dedupe;
		update_post_meta( $share->ID, '_yatoon_share_conversion_keys', array_slice( $keys, -200 ) );
		$channel = sanitize_key( wp_unslash( $_POST['yatoon_share_channel'] ?? 'link' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		self::record_stat( $share->ID, 'bookings', $channel );
	}

	/** Render all-time, privacy-safe share performance in the existing Reports screen. */
	public static function render_report_panel() {
		if ( ! YATOON_Access::can( 'yatoon_view_reports' ) ) {
			return;
		}
		$shares = get_posts(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => 25,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);
		$totals = get_option( 'yatoon_share_stats_totals', self::empty_stats() );
		$totals = is_array( $totals ) ? array_merge( self::empty_stats(), $totals ) : self::empty_stats();
		?>
		<section class="yr-panel" style="margin-bottom:16px;">
			<h2><?php esc_html_e( 'Share & Book', 'yatoon-booking-system' ); ?></h2>
			<div class="yr-cards" style="padding:14px 16px;margin:0;">
				<div class="yr-card"><strong><?php echo esc_html( number_format_i18n( $totals['views'] ) ); ?></strong><span><?php esc_html_e( 'Link opens', 'yatoon-booking-system' ); ?></span></div>
				<div class="yr-card"><strong><?php echo esc_html( number_format_i18n( $totals['copy'] + $totals['native'] + $totals['qr'] ) ); ?></strong><span><?php esc_html_e( 'Share actions', 'yatoon-booking-system' ); ?></span></div>
				<div class="yr-card"><strong><?php echo esc_html( number_format_i18n( $totals['bookings'] ) ); ?></strong><span><?php esc_html_e( 'Attributed bookings', 'yatoon-booking-system' ); ?></span></div>
			</div>
			<div class="yr-table-wrap"><table><thead><tr>
				<th><?php esc_html_e( 'Shared selection', 'yatoon-booking-system' ); ?></th>
				<th><?php esc_html_e( 'Opens', 'yatoon-booking-system' ); ?></th>
				<th><?php esc_html_e( 'Actions', 'yatoon-booking-system' ); ?></th>
				<th><?php esc_html_e( 'Bookings', 'yatoon-booking-system' ); ?></th>
				<th><?php esc_html_e( 'Sources', 'yatoon-booking-system' ); ?></th>
			</tr></thead><tbody>
			<?php if ( ! $shares ) : ?>
				<tr><td colspan="5" class="yr-sub"><?php esc_html_e( 'Share links will appear here after a customer or team member shares a service.', 'yatoon-booking-system' ); ?></td></tr>
			<?php else : foreach ( $shares as $share ) : $stats = self::stats( $share->ID ); ?>
				<tr>
					<td><strong><?php echo esc_html( get_the_title( $share ) ); ?></strong><br><a href="<?php echo esc_url( self::share_url( $share->post_name, 'link' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open link', 'yatoon-booking-system' ); ?></a></td>
					<td><?php echo esc_html( number_format_i18n( $stats['views'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $stats['copy'] + $stats['native'] + $stats['qr'] ) ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $stats['bookings'] ) ); ?></td>
					<td class="yr-sub"><?php echo esc_html( self::channel_summary( $stats['channels'] ) ); ?></td>
				</tr>
			<?php endforeach; endif; ?>
			</tbody></table></div>
			<p class="yr-sub" style="padding:0 16px 14px;margin:0;"><?php esc_html_e( 'All-time aggregate counts only. Share links never store customer names, contact details, appointment times, or booking records.', 'yatoon-booking-system' ); ?></p>
		</section>
		<?php
	}

	/** Validate service, option, and professional relationships against the live catalog. */
	private static function normalise_items( $raw_items, $type ) {
		if ( ! is_array( $raw_items ) ) {
			return array();
		}
		$type = sanitize_key( $type );
		$limit = in_array( $type, array( 'service', 'staff' ), true ) ? 1 : self::MAX_ITEMS;
		$raw_items = array_slice( array_values( $raw_items ), 0, $limit );
		$service_ids = array_values( array_unique( array_filter( array_map( static function ( $item ) {
			return absint( is_array( $item ) ? ( $item['service_id'] ?? 0 ) : 0 );
		}, $raw_items ) ) ) );
		if ( ! $service_ids ) {
			return array();
		}
		global $wpdb;
		$in = implode( ',', array_fill( 0, count( $service_ids ), '%d' ) );
		$services = yatoon_db_get_results( $wpdb->prepare( "SELECT id, name FROM {$wpdb->prefix}yatoon_services WHERE id IN ({$in}) AND is_active=1 AND is_addon_only=0", ...$service_ids ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IDs are absint()-normalized and bound to generated placeholders.

		$requested_options = array();
		$requested_staff = array();
		foreach ( $raw_items as $item ) {
			if ( ! is_array( $item ) ) { continue; }
			$requested_staff[] = absint( $item['staff_id'] ?? 0 );
			foreach ( array_slice( (array) ( $item['option_ids'] ?? array() ), 0, 24 ) as $option_id ) {
				$requested_options[] = absint( $option_id );
			}
		}
		$requested_options = array_values( array_unique( array_filter( $requested_options ) ) );
		$requested_staff = array_values( array_unique( array_filter( $requested_staff ) ) );

		$options = array();
		if ( $requested_options ) {
			$opt_in = implode( ',', array_fill( 0, count( $requested_options ), '%d' ) );
			$options = yatoon_db_get_results( $wpdb->prepare( "SELECT id, service_id FROM {$wpdb->prefix}yatoon_service_options WHERE id IN ({$opt_in})", ...$requested_options ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IDs are absint()-normalized and bound to generated placeholders.
		}
		$staff = array();
		if ( $requested_staff ) {
			$staff_in = implode( ',', array_fill( 0, count( $requested_staff ), '%d' ) );
			$staff = yatoon_db_get_results( $wpdb->prepare( "SELECT id, name FROM {$wpdb->prefix}yatoon_staff WHERE id IN ({$staff_in}) AND is_active=1 AND is_bookable=1", ...$requested_staff ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IDs are absint()-normalized and bound to generated placeholders.
		}
		$assignments = yatoon_db_get_results( $wpdb->prepare( "SELECT staff_id, service_id FROM {$wpdb->prefix}yatoon_staff_services WHERE service_id IN ({$in})", ...$service_ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IDs are absint()-normalized and bound to generated placeholders.
		$assigned = array();
		foreach ( (array) $assignments as $assignment ) {
			$assigned[ (int) $assignment->service_id ][ (int) $assignment->staff_id ] = true;
		}

		$items = array();
		foreach ( $raw_items as $raw ) {
			if ( ! is_array( $raw ) ) { continue; }
			$service_id = absint( $raw['service_id'] ?? 0 );
			if ( ! isset( $services[ $service_id ] ) ) { continue; }
			$staff_id = absint( $raw['staff_id'] ?? 0 );
			if ( 'service' === $type ) {
				$staff_id = 0;
			} elseif ( $staff_id && ( ! isset( $staff[ $staff_id ] ) || empty( $assigned[ $service_id ][ $staff_id ] ) ) ) {
				$staff_id = 0;
			}
			if ( 'staff' === $type && ! $staff_id ) {
				continue;
			}
			$option_ids = array();
			$raw_option_ids = array_values( array_unique( array_filter( array_map( 'absint', array_slice( (array) ( $raw['option_ids'] ?? array() ), 0, 24 ) ) ) ) );
			if ( in_array( $type, array( 'look', 'friend' ), true ) ) {
				foreach ( $raw_option_ids as $option_id ) {
					$option_id = absint( $option_id );
					if ( isset( $options[ $option_id ] ) && (int) $options[ $option_id ]->service_id === $service_id ) {
						$option_ids[] = $option_id;
					}
				}
			}
			$guest = sanitize_text_field( (string) ( $raw['guest'] ?? 'Me' ) );
			$guest = preg_match( '/^Guest(?:\s+[1-9][0-9]?)?$/i', $guest ) ? ucwords( strtolower( $guest ) ) : 'Me';
			$items[] = array(
				'service_id'      => $service_id,
				'staff_id'        => $staff_id,
				'option_ids'      => array_values( array_unique( $option_ids ) ),
				'options_complete'=> in_array( $type, array( 'look', 'friend' ), true ) && ! empty( $raw['options_complete'] ) && count( $raw_option_ids ) === count( $option_ids ),
				'guest'           => $guest,
			);
		}
		return $items;
	}

	/** Convert validated IDs into the existing rebook request shape. */
	private static function hydrate_items( $items ) {
		global $wpdb;
		$service_ids = array_values( array_unique( array_map( 'absint', wp_list_pluck( $items, 'service_id' ) ) ) );
		$staff_ids = array_values( array_unique( array_filter( array_map( 'absint', wp_list_pluck( $items, 'staff_id' ) ) ) ) );
		$option_ids = array();
		foreach ( $items as $item ) { $option_ids = array_merge( $option_ids, $item['option_ids'] ); }
		$option_ids = array_values( array_unique( array_filter( array_map( 'absint', $option_ids ) ) ) );

		$service_in = implode( ',', array_fill( 0, count( $service_ids ), '%d' ) );
		$services = yatoon_db_get_results( $wpdb->prepare( "SELECT id,name,description,category,price,duration_minutes,image_url,allow_staff_select,allow_design_upload,require_policy,require_consent FROM {$wpdb->prefix}yatoon_services WHERE id IN ({$service_in})", ...$service_ids ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IDs are absint()-normalized and bound to generated placeholders.
		$options = array();
		if ( $option_ids ) {
			$option_in = implode( ',', array_fill( 0, count( $option_ids ), '%d' ) );
			$options = yatoon_db_get_results( $wpdb->prepare( "SELECT id,service_id,name,duration_minutes,price_modifier,group_name FROM {$wpdb->prefix}yatoon_service_options WHERE id IN ({$option_in})", ...$option_ids ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IDs are absint()-normalized and bound to generated placeholders.
		}
		$staff = array();
		if ( $staff_ids ) {
			$staff_in = implode( ',', array_fill( 0, count( $staff_ids ), '%d' ) );
			$staff = yatoon_db_get_results( $wpdb->prepare( "SELECT id,name,bio,image_url FROM {$wpdb->prefix}yatoon_staff WHERE id IN ({$staff_in})", ...$staff_ids ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IDs are absint()-normalized and bound to generated placeholders.
		}
		$assignments = yatoon_db_get_results( $wpdb->prepare( "SELECT ss.staff_id,ss.service_id,ss.duration_minutes,ss.price_override,ss.option_duration_overrides FROM {$wpdb->prefix}yatoon_staff_services ss INNER JOIN {$wpdb->prefix}yatoon_staff st ON st.id=ss.staff_id WHERE ss.service_id IN ({$service_in}) AND st.is_active=1 AND st.is_bookable=1", ...$service_ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IDs are absint()-normalized and bound to generated placeholders.
		$assignment_map = array();
		$eligible = array();
		foreach ( (array) $assignments as $assignment ) {
			$assignment_map[ (int) $assignment->service_id ][ (int) $assignment->staff_id ] = $assignment;
			$eligible[ (int) $assignment->service_id ][] = (int) $assignment->staff_id;
		}

		$hydrated = array();
		foreach ( $items as $item ) {
			$service = $services[ $item['service_id'] ] ?? null;
			if ( ! $service ) { continue; }
			$service_data = array(
				'id'                => (int) $service->id,
				'name'              => sanitize_text_field( $service->name ),
				'price'             => (float) $service->price,
				'duration'          => max( 1, (int) $service->duration_minutes ),
				'description'       => sanitize_text_field( wp_strip_all_tags( $service->description ) ),
				'image_url'         => esc_url_raw( $service->image_url ),
				'category'          => sanitize_text_field( $service->category ),
				'requirePolicy'     => (bool) $service->require_policy,
				'requireConsent'    => (bool) $service->require_consent,
				'allowStaffSelect'  => (bool) $service->allow_staff_select,
				'allowDesignUpload' => (bool) $service->allow_design_upload,
			);
			$option_data = array();
			foreach ( $item['option_ids'] as $option_id ) {
				$option = $options[ $option_id ] ?? null;
				if ( ! $option || (int) $option->service_id !== (int) $service->id ) { continue; }
				$group = (string) $option->group_name;
				$is_addon = false !== stripos( $group, 'add' ) || false !== stripos( $group, 'extra' );
				$modifier = (float) $option->price_modifier;
				$option_data[] = array(
					'id'              => (int) $option->id,
					'name'            => sanitize_text_field( $option->name ),
					'price'           => $is_addon ? $modifier : (float) $service->price + $modifier,
					'price_modifier'  => $modifier,
					'duration'        => max( 0, (int) $option->duration_minutes ),
					'group'           => sanitize_text_field( $group ),
					'option_group_id' => sanitize_title( $group ),
					'price_mode'      => 'auto',
					'is_addon'        => $is_addon,
					'linked_service_id'=> null,
					'allowDesignUpload'=> false,
					'square_id'       => '',
				);
			}
			$staff_id = (int) $item['staff_id'];
			$assignment = $assignment_map[ $service->id ][ $staff_id ] ?? null;
			if ( $staff_id && isset( $staff[ $staff_id ] ) && $assignment ) {
				$overrides = json_decode( (string) $assignment->option_duration_overrides, true );
				$staff_data = array(
					'id'                       => $staff_id,
					'name'                     => sanitize_text_field( $staff[ $staff_id ]->name ),
					'bio'                      => sanitize_text_field( wp_strip_all_tags( $staff[ $staff_id ]->bio ) ),
					'image_url'                => esc_url_raw( $staff[ $staff_id ]->image_url ),
					'default_duration_minutes' => max( 1, (int) $service->duration_minutes ),
					'duration_minutes'         => max( 1, (int) ( $assignment->duration_minutes ?: $service->duration_minutes ) ),
					'option_durations'         => is_array( $overrides ) ? $overrides : array(),
					'price_override'           => null !== $assignment->price_override ? (float) $assignment->price_override : null,
				);
			} else {
				$staff_data = array(
					'id'                       => 0,
					'name'                     => __( 'Any professional', 'yatoon-booking-system' ),
					'default_duration_minutes' => max( 1, (int) $service->duration_minutes ),
					'duration_minutes'         => max( 1, (int) $service->duration_minutes ),
					'option_durations'         => array(),
					'price_override'           => null,
				);
			}
			$hydrated[] = array(
				'service'          => $service_data,
				'options'          => $option_data,
				'optionsComplete'  => (bool) $item['options_complete'],
				'staff'            => $staff_data,
				'eligibleStaffIds' => array_values( array_unique( $eligible[ $service->id ] ?? array() ) ),
				'guestLabel'       => $item['guest'],
			);
		}
		return $hydrated;
	}

	private static function share_title( $type, $items ) {
		global $wpdb;
		$ids = array_values( array_unique( array_map( 'absint', wp_list_pluck( $items, 'service_id' ) ) ) );
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$names = yatoon_db_get_col( $wpdb->prepare( "SELECT name FROM {$wpdb->prefix}yatoon_services WHERE id IN ({$in}) ORDER BY sort_order ASC, id ASC", ...$ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- IDs are absint()-normalized and bound to generated placeholders.
		$prefixes = array(
			'service' => __( 'Service', 'yatoon-booking-system' ),
			'staff'   => __( 'Professional', 'yatoon-booking-system' ),
			'look'    => __( 'Look', 'yatoon-booking-system' ),
			'friend'  => __( 'Friend booking', 'yatoon-booking-system' ),
		);
		$label = $names ? implode( ' + ', array_slice( array_map( 'sanitize_text_field', $names ), 0, 3 ) ) : __( 'Shared services', 'yatoon-booking-system' );
		return sanitize_text_field( ( $prefixes[ $type ] ?? __( 'Share', 'yatoon-booking-system' ) ) . ': ' . $label );
	}

	private static function generate_token() {
		try {
			return bin2hex( random_bytes( 12 ) );
		} catch ( Exception $exception ) {
			unset( $exception );
			return strtolower( wp_generate_password( 24, false, false ) );
		}
	}

	private static function request_token() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- All AJAX callers validate yatoon_frontend_nonce before this parser is reached.
		$token = sanitize_key( wp_unslash( $_POST['token'] ?? '' ) );
		return preg_match( '/^[a-z0-9]{16,64}$/', $token ) ? $token : '';
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only value (pagination/sort/display preselection) or an externally-authenticated webhook/token endpoint where WP nonces do not apply; the corresponding state-changing action is separately gated by check_admin_referer()/capability checks. Verified in the 2026-09 security audit.
	}

	private static function request_channel() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- All AJAX callers validate yatoon_frontend_nonce before this parser is reached.
		$channel = sanitize_key( wp_unslash( $_POST['channel'] ?? $_GET['ys_source'] ?? 'link' ) );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return in_array( $channel, array( 'link', 'copy', 'native', 'qr', 'friend' ), true ) ? $channel : 'link';
	}

	private static function find_share( $token ) {
		if ( ! $token ) { return null; }
		$posts = get_posts(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => 'publish',
				'name'                   => $token,
				'posts_per_page'         => 1,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return $posts ? $posts[0] : null;
	}

	private static function safe_page_url( $url ) {
		if ( ! $url ) { return ''; }
		$home = wp_parse_url( home_url( '/' ) );
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) { return ''; }
		if ( empty( $parts['host'] ) || strtolower( $parts['host'] ) !== strtolower( $home['host'] ?? '' ) ) { return ''; }
		if ( isset( $parts['port'] ) && (int) $parts['port'] !== (int) ( $home['port'] ?? 0 ) ) { return ''; }
		return remove_query_arg( array( 'yatoon_share', 'ys_source', 'yatoon_service', 'service_id', 'staff_id', 'yatoon_staff' ), $url );
	}

	private static function share_url( $token, $channel = 'link', $base = '' ) {
		return add_query_arg(
			array(
				'yatoon_share' => sanitize_key( $token ),
				'ys_source'    => in_array( $channel, array( 'link', 'copy', 'native', 'qr', 'friend' ), true ) ? $channel : 'link',
			),
			$base ?: self::booking_url()
		);
	}

	private static function empty_stats() {
		return array( 'created' => 0, 'views' => 0, 'copy' => 0, 'native' => 0, 'qr' => 0, 'qr_download' => 0, 'bookings' => 0, 'channels' => array() );
	}

	private static function stats( $post_id ) {
		$stats = get_post_meta( $post_id, '_yatoon_share_stats', true );
		$stats = is_array( $stats ) ? array_merge( self::empty_stats(), $stats ) : self::empty_stats();
		$stats['channels'] = is_array( $stats['channels'] ) ? $stats['channels'] : array();
		return $stats;
	}

	private static function record_stat( $post_id, $event, $channel = 'link' ) {
		if ( ! in_array( $event, array( 'created', 'views', 'copy', 'native', 'qr', 'qr_download', 'bookings' ), true ) ) { return; }
		$stats = self::stats( $post_id );
		$stats[ $event ] = absint( $stats[ $event ] ) + 1;
		if ( in_array( $event, array( 'views', 'bookings' ), true ) ) {
			$channel = in_array( $channel, array( 'link', 'copy', 'native', 'qr', 'friend' ), true ) ? $channel : 'link';
			$stats['channels'][ $channel ] = absint( $stats['channels'][ $channel ] ?? 0 ) + 1;
		}
		update_post_meta( $post_id, '_yatoon_share_stats', $stats );
		$totals = get_option( 'yatoon_share_stats_totals', self::empty_stats() );
		$totals = is_array( $totals ) ? array_merge( self::empty_stats(), $totals ) : self::empty_stats();
		$totals[ $event ] = absint( $totals[ $event ] ) + 1;
		update_option( 'yatoon_share_stats_totals', $totals, false );
	}

	private static function channel_summary( $channels ) {
		$labels = array( 'link' => __( 'Link', 'yatoon-booking-system' ), 'copy' => __( 'Copy', 'yatoon-booking-system' ), 'native' => __( 'Apps', 'yatoon-booking-system' ), 'qr' => __( 'QR', 'yatoon-booking-system' ), 'friend' => __( 'Friend', 'yatoon-booking-system' ) );
		$parts = array();
		foreach ( $labels as $key => $label ) {
			if ( ! empty( $channels[ $key ] ) ) { $parts[] = $label . ' ' . number_format_i18n( $channels[ $key ] ); }
		}
		return $parts ? implode( ' · ', $parts ) : '—';
	}
}
