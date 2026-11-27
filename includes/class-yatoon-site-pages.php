<?php
/**
 * Website pages: one list of every page the plugin can put on the site, with a
 * one-click button to create each page (or the three essential ones together).
 *
 * The same card is shown on Settings and on Booking Channels. A page counts as
 * "created" when the saved page id is still there, or when any page already
 * carries the shortcode, so nothing is ever created twice.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YATOON_Site_Pages {

	const NONCE      = 'yatoon_site_pages';
	const IDS_OPTION = 'yatoon_site_page_ids';

	/** Registers the AJAX handler. */
	public static function init() {
		add_action( 'wp_ajax_yatoon_site_page', array( __CLASS__, 'ajax' ) );
	}

	/**
	 * Every page, in the order shown.
	 *
	 * group: customers|salon. option: the setting that already stores this page.
	 * status: what a new page starts as. essential: part of the one-click set.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function registry() {
		$pro = class_exists( 'YATOON_License' ) && YATOON_License::is_pro();
		$all = array(
			'booking'      => array(
				'group'     => 'customers',
				'title'     => __( 'Book an Appointment', 'yatoon-booking-system' ),
				'tag'       => 'yatoon_booking',
				'desc'      => __( 'Where customers book online.', 'yatoon-booking-system' ),
				'option'    => 'yatoon_booking_page_id',
				'essential' => true,
			),
			'manage'       => array(
				'group'     => 'customers',
				'title'     => __( 'Manage Booking', 'yatoon-booking-system' ),
				'slug'      => 'manage-booking',
				'tag'       => 'yatoon_manage_booking',
				'desc'      => __( 'The Reschedule or cancel link in every confirmation and reminder.', 'yatoon-booking-system' ),
				'option'    => 'yatoon_manage_booking_page_id',
				'essential' => true,
			),
			'portal'       => array(
				'group'     => 'customers',
				'title'     => __( 'My Appointments', 'yatoon-booking-system' ),
				'slug'      => 'my-appointments',
				'tag'       => 'yatoon_customer_portal',
				'desc'      => __( 'Customers look up and manage their own appointments.', 'yatoon-booking-system' ),
				'option'    => 'yatoon_portal_page_id',
				'essential' => true,
			),
			'service_menu' => array(
				'group' => 'customers',
				'title' => __( 'Service Menu', 'yatoon-booking-system' ),
				'tag'   => 'yatoon_service_menu',
				'desc'  => __( 'Your price list.', 'yatoon-booking-system' ),
			),
			'catalog'      => array(
				'group' => 'customers',
				'title' => __( 'Our Services', 'yatoon-booking-system' ),
				'tag'   => 'yatoon_catalog',
				'desc'  => __( 'Service cards with photos.', 'yatoon-booking-system' ),
			),
			'gallery'      => array(
				'group' => 'customers',
				'title' => __( 'Gallery', 'yatoon-booking-system' ),
				'tag'   => 'yatoon_gallery',
				'desc'  => __( 'A photo gallery of your work.', 'yatoon-booking-system' ),
			),
			'reviews'      => array(
				'group' => 'customers',
				'title' => __( 'Customer Reviews', 'yatoon-booking-system' ),
				'tag'   => 'yatoon_reviews',
				'desc'  => __( 'Shows your best customer reviews.', 'yatoon-booking-system' ),
				'pro'   => true,
			),
			'group'        => array(
				'group' => 'customers',
				'title' => __( 'Group Sessions', 'yatoon-booking-system' ),
				'tag'   => 'yatoon_group_appointments',
				'desc'  => __( 'Classes and group sessions (Local booking mode).', 'yatoon-booking-system' ),
			),
			'growth'       => array(
				'group' => 'customers',
				'title' => __( 'Packages & Memberships', 'yatoon-booking-system' ),
				'tag'   => 'yatoon_growth_storefront',
				'desc'  => __( 'Customers buy packages and memberships online.', 'yatoon-booking-system' ),
				'pro'   => true,
			),
			'discovery'    => array(
				'group'  => 'customers',
				'title'  => __( 'Discover Our Salon', 'yatoon-booking-system' ),
				'slug'   => 'salon-discovery',
				'tag'    => 'yatoon_discovery',
				'desc'   => __( 'Venue details, portfolio, services and reviews. Starts as a draft so you can review it first.', 'yatoon-booking-system' ),
				'option' => 'yatoon_discovery_page_id',
				'status' => 'draft',
			),
			'link_in_bio'  => array(
				'group'  => 'customers',
				'title'  => __( 'Book with us', 'yatoon-booking-system' ),
				'slug'   => 'book-with-us',
				'tag'    => 'yatoon_link_in_bio',
				'desc'   => __( 'A page of Book buttons for your Instagram, Facebook and TikTok bios.', 'yatoon-booking-system' ),
				'option' => 'yatoon_link_page_id',
			),
			'staff'        => array(
				'group'  => 'salon',
				'title'  => __( 'Staff Portal', 'yatoon-booking-system' ),
				'slug'   => 'staff-portal',
				'tag'    => 'yatoon_staff_portal',
				'desc'   => __( 'The staff app for phones. Set each staff PIN and permissions afterwards.', 'yatoon-booking-system' ),
				'option' => 'yatoon_staff_portal_page_id',
			),
			'walkin'       => array(
				'group'  => 'salon',
				'title'  => __( 'Walk-in check-in', 'yatoon-booking-system' ),
				'tag'    => 'yatoon_walkin_checkin',
				'desc'   => __( 'Guests add themselves to the walk-in queue. Open it on a tablet in kiosk view.', 'yatoon-booking-system' ),
				'option' => 'yatoon_walkin_checkin_page',
			),
		);
		foreach ( $all as $key => $def ) {
			if ( ! empty( $def['pro'] ) && ! $pro ) {
				unset( $all[ $key ] );
			}
		}
		return $all;
	}

	/** The page id for a registry key, or 0 when there is no usable page yet. */
	public static function find( $key ) {
		$all = self::registry();
		if ( empty( $all[ $key ] ) ) {
			return 0;
		}
		$def = $all[ $key ];

		$candidates = array();
		if ( ! empty( $def['option'] ) ) {
			$candidates[] = absint( get_option( $def['option'], 0 ) );
		}
		$ids = get_option( self::IDS_OPTION, array() );
		if ( is_array( $ids ) && ! empty( $ids[ $key ] ) ) {
			$candidates[] = absint( $ids[ $key ] );
		}
		foreach ( $candidates as $id ) {
			if ( $id && 'page' === get_post_type( $id ) && ! in_array( get_post_status( $id ), array( 'trash', 'auto-draft' ), true ) ) {
				return $id;
			}
		}

		global $wpdb;
		$found = (int) yatoon_db_get_var( $wpdb->prepare(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status IN ('publish','private','draft','pending') AND post_content LIKE %s ORDER BY (post_status = 'publish') DESC, ID ASC LIMIT 1",
			'%' . $wpdb->esc_like( '[' . $def['tag'] ) . '%'
		) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $found ) {
			self::remember( $key, $found );
		}
		return $found;
	}

	/** Stores the page id where the rest of the plugin looks for it. */
	private static function remember( $key, $id ) {
		$all = self::registry();
		$def = isset( $all[ $key ] ) ? $all[ $key ] : array();
		if ( ! empty( $def['option'] ) ) {
			update_option( $def['option'], (int) $id, false );
		}
		if ( 'portal' === $key ) {
			update_option( 'yatoon_portal_url', get_permalink( $id ), false );
		}
		$ids = get_option( self::IDS_OPTION, array() );
		$ids = is_array( $ids ) ? $ids : array();
		$ids[ $key ] = (int) $id;
		update_option( self::IDS_OPTION, $ids, false );
	}

	/** Creates the page when it does not exist. Returns the page id or a WP_Error. */
	public static function create( $key ) {
		$all = self::registry();
		if ( empty( $all[ $key ] ) ) {
			return new WP_Error( 'unknown', __( 'Unknown page.', 'yatoon-booking-system' ) );
		}
		$existing = self::find( $key );
		if ( $existing ) {
			return $existing;
		}
		// Page titles belong to the public site, so use the site language, not the
		// language this admin user picked for the dashboard.
		$switched = function_exists( 'switch_to_locale' ) && get_user_locale() !== get_locale() ? switch_to_locale( get_locale() ) : false;
		$all      = self::registry();
		$def      = $all[ $key ];
		if ( $switched ) {
			restore_previous_locale();
		}
		$args = array(
			'post_type'    => 'page',
			'post_status'  => ! empty( $def['status'] ) ? $def['status'] : 'publish',
			'post_title'   => $def['title'],
			'post_content' => '<!-- wp:shortcode -->[' . $def['tag'] . ']<!-- /wp:shortcode -->',
		);
		if ( ! empty( $def['slug'] ) ) {
			$args['post_name'] = $def['slug'];
		}
		$id = wp_insert_post( $args, true );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		self::remember( $key, (int) $id );
		return (int) $id;
	}

	/** Missing essential pages. */
	public static function missing_essentials() {
		$missing = array();
		foreach ( self::registry() as $key => $def ) {
			if ( ! empty( $def['essential'] ) && ! self::find( $key ) ) {
				$missing[] = $key;
			}
		}
		return $missing;
	}

	/** AJAX: create one page, publish a draft, or create the essential pages. */
	public static function ajax() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'yatoon-booking-system' ) ), 403 );
		}
		$do   = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$key  = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		$keys = array();
		$msg  = '';

		if ( 'essentials' === $do ) {
			$keys = self::missing_essentials();
			foreach ( $keys as $k ) {
				$made = self::create( $k );
				if ( is_wp_error( $made ) ) {
					wp_send_json_error( array( 'message' => $made->get_error_message() ) );
				}
			}
			/* translators: %d: number of pages created. */
			$msg = sprintf( __( 'Pages created: %d', 'yatoon-booking-system' ), count( $keys ) );
		} elseif ( 'create' === $do ) {
			$made = self::create( $key );
			if ( is_wp_error( $made ) ) {
				wp_send_json_error( array( 'message' => $made->get_error_message() ) );
			}
			$keys = array( $key );
			$msg  = __( 'Page created.', 'yatoon-booking-system' );
		} elseif ( 'publish' === $do ) {
			$id = self::find( $key );
			if ( ! $id ) {
				wp_send_json_error( array( 'message' => __( 'Page not found.', 'yatoon-booking-system' ) ) );
			}
			$done = wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ), true );
			if ( is_wp_error( $done ) ) {
				wp_send_json_error( array( 'message' => $done->get_error_message() ) );
			}
			$keys = array( $key );
			$msg  = __( 'Page published.', 'yatoon-booking-system' );
		} else {
			wp_send_json_error( array( 'message' => __( 'Unknown action.', 'yatoon-booking-system' ) ) );
		}

		$rows = array();
		foreach ( $keys as $k ) {
			$rows[ $k ] = self::row( $k );
		}
		wp_send_json_success( array(
			'message'    => $msg,
			'rows'       => $rows,
			'essentials' => count( self::missing_essentials() ),
		) );
	}

	/** One table row. */
	public static function row( $key ) {
		$all = self::registry();
		if ( empty( $all[ $key ] ) ) {
			return '';
		}
		$def    = $all[ $key ];
		$id     = self::find( $key );
		$status = $id ? get_post_status( $id ) : '';
		$labels = array(
			''        => array( __( 'Not created', 'yatoon-booking-system' ), '#6b7280', '#f3f4f6' ),
			'publish' => array( __( 'Published', 'yatoon-booking-system' ), '#166534', '#dcfce7' ),
			'private' => array( __( 'Private', 'yatoon-booking-system' ), '#1e40af', '#dbeafe' ),
			'draft'   => array( __( 'Draft', 'yatoon-booking-system' ), '#92400e', '#fef3c7' ),
			'pending' => array( __( 'Draft', 'yatoon-booking-system' ), '#92400e', '#fef3c7' ),
		);
		$badge = isset( $labels[ $status ] ) ? $labels[ $status ] : $labels[''];

		ob_start();
		?>
		<tr class="ysp-row" data-key="<?php echo esc_attr( $key ); ?>" data-status="<?php echo esc_attr( $status ? $status : 'none' ); ?>">
			<td class="ysp-name">
				<strong><?php echo esc_html( $def['title'] ); ?></strong>
				<?php if ( ! empty( $def['essential'] ) ) : ?>
					<span class="ysp-tag"><?php esc_html_e( 'Recommended', 'yatoon-booking-system' ); ?></span>
				<?php endif; ?>
				<div class="ysp-desc"><?php echo esc_html( $def['desc'] ); ?></div>
				<code>[<?php echo esc_html( $def['tag'] ); ?>]</code>
			</td>
			<td class="ysp-status"><span class="ysp-badge" style="color:<?php echo esc_attr( $badge[1] ); ?>;background:<?php echo esc_attr( $badge[2] ); ?>;"><?php echo esc_html( $badge[0] ); ?></span></td>
			<td class="ysp-actions">
				<?php if ( ! $id ) : ?>
					<button type="button" class="button button-primary" data-ysp="create" data-key="<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Create page', 'yatoon-booking-system' ); ?></button>
				<?php else : ?>
					<?php if ( in_array( $status, array( 'draft', 'pending' ), true ) ) : ?>
						<button type="button" class="button button-primary" data-ysp="publish" data-key="<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Publish', 'yatoon-booking-system' ); ?></button>
					<?php else : ?>
						<a class="button" href="<?php echo esc_url( get_permalink( $id ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View', 'yatoon-booking-system' ); ?></a>
					<?php endif; ?>
					<?php $edit = get_edit_post_link( $id, '' ); ?>
					<?php if ( $edit ) : ?>
						<a class="button" href="<?php echo esc_url( $edit ); ?>"><?php esc_html_e( 'Edit', 'yatoon-booking-system' ); ?></a>
					<?php endif; ?>
					<?php
					if ( 'walkin' === $key && 'publish' === $status && class_exists( 'YATOON_Walkins' ) ) {
						$kiosk = YATOON_Walkins::kiosk_url();
						if ( $kiosk ) {
							?>
							<a class="button" href="<?php echo esc_url( $kiosk ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Kiosk view', 'yatoon-booking-system' ); ?></a>
							<button type="button" class="button" data-ysp-copy="<?php echo esc_attr( $kiosk ); ?>"><?php esc_html_e( 'Copy kiosk link', 'yatoon-booking-system' ); ?></button>
							<?php
						}
					}
					?>
				<?php endif; ?>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/** The whole card. Safe to print on more than one admin page. */
	public static function render_card() {
		if ( ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
			return;
		}
		$suffix = defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ? '' : '.min';
		$js     = 'assets/js/admin-site-pages' . $suffix . '.js';
		$file   = YATOON_PLUGIN_DIR . $js;
		wp_enqueue_script( 'yatoon-site-pages', YATOON_PLUGIN_URL . $js, array(), YATOON_VERSION . ( is_readable( $file ) ? '.' . filemtime( $file ) : '' ), true );
		wp_localize_script( 'yatoon-site-pages', 'yatoonSitePages', array(
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'working' => __( 'Working...', 'yatoon-booking-system' ),
			'failed'  => __( 'That did not work. Please try again.', 'yatoon-booking-system' ),
			'copied'  => __( 'Link copied.', 'yatoon-booking-system' ),
		) );

		$groups = array(
			'customers' => __( 'For your customers', 'yatoon-booking-system' ),
			'salon'     => __( 'In the salon', 'yatoon-booking-system' ),
		);
		$all    = self::registry();
		$missing = count( self::missing_essentials() );
		?>
		<div class="ysp" id="yatoon-site-pages">
			<style>
			.ysp{background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:16px 18px;margin:16px 0;max-width:960px}
			.ysp h2{margin:0 0 4px;font-size:15px}
			.ysp-intro{margin:0 0 12px;color:#6b7280;font-size:13px}
			.ysp-top{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:8px}
			.ysp [hidden]{display:none!important}
			.ysp table{border-collapse:collapse;width:100%}
			.ysp td{padding:10px 8px;border-top:1px solid #eef0f2;vertical-align:top;font-size:13px}
			.ysp .ysp-group td{border-top:0;padding:14px 8px 4px;font-weight:600;color:#374151;text-transform:uppercase;font-size:11px;letter-spacing:.04em}
			.ysp .ysp-desc{color:#6b7280;margin:2px 0 4px}
			.ysp code{background:#f3f4f6;padding:2px 6px;border-radius:4px;font-size:12px}
			.ysp .ysp-tag{margin-inline-start:6px;background:#eef2ff;color:#3730a3;font-size:10px;font-weight:600;padding:1px 7px;border-radius:20px;vertical-align:middle}
			.ysp .ysp-badge{display:inline-block;font-size:11px;font-weight:600;padding:2px 9px;border-radius:20px;white-space:nowrap}
			.ysp .ysp-status{white-space:nowrap;width:1%}
			.ysp .ysp-actions{text-align:end;width:46%}
			.ysp .ysp-actions .button{margin-inline-start:4px;margin-bottom:3px}
			.ysp .ysp-msg{font-size:13px;color:#166534}
			.ysp .ysp-msg.is-error{color:#b91c1c}
			.ysp .ysp-more{margin:12px 0 0;color:#6b7280;font-size:12px}
			</style>
			<h2><?php esc_html_e( 'Website pages', 'yatoon-booking-system' ); ?></h2>
			<p class="ysp-intro"><?php esc_html_e( 'Each page below holds one Yatoon shortcode. Click Create page and it is added to your site. Pages you already have are found automatically.', 'yatoon-booking-system' ); ?></p>
			<div class="ysp-top">
				<button type="button" class="button button-primary" data-ysp="essentials"<?php echo $missing ? '' : ' hidden'; ?>><?php esc_html_e( 'Create the 3 recommended pages', 'yatoon-booking-system' ); ?></button>
				<span class="ysp-msg" role="status" aria-live="polite"></span>
			</div>
			<table>
				<?php foreach ( $groups as $group => $label ) : ?>
					<tr class="ysp-group"><td colspan="3"><?php echo esc_html( $label ); ?></td></tr>
					<?php
					foreach ( $all as $key => $def ) {
						if ( $def['group'] === $group ) {
							echo self::row( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- row() escapes every value.
						}
					}
					?>
				<?php endforeach; ?>
			</table>
			<p class="ysp-more">
				<?php esc_html_e( 'More options you can paste onto any page:', 'yatoon-booking-system' ); ?>
				<code>[yatoon_gallery service_id="5"]</code>
				<code>[yatoon_gallery category="Custom Design"]</code>
				<code>[yatoon_catalog cols="4" category="Manicures"]</code>
			</p>
		</div>
		<?php
	}
}

YATOON_Site_Pages::init();
