<?php
/**
 * Booking channels: trackable "Book now" links, where bookings come from, and
 * a link-in-bio page.
 *
 * Attribution: the booking page reads the channel from its own URL
 * (yatoon_channel, utm_source, the share link's ys_source) or from the
 * referring site, and keeps it for 30 days in a first-party cookie that holds
 * only the channel name. The booking request already carries the cookie, so
 * the booking row records its channel without any change to the booking form.
 * A visit without a channel keeps the previous channel; a booking with none
 * is reported as "Direct or unknown".
 *
 * Link-in-bio: a small mobile page with the logo, a Book button, the popular
 * services and contact buttons, served standalone (no theme chrome) at a
 * page that contains [yatoon_link_in_bio], or at /?yatoon_links=1.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class YATOON_Booking_Channels {

	const COOKIE    = 'yatoon_src';
	const SHORTCODE = 'yatoon_link_in_bio';

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'add_capture_script' ), 100 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_render_bio_page' ), 2 );
		add_shortcode( self::SHORTCODE, array( __CLASS__, 'shortcode_fallback' ) );
		add_action( 'admin_post_yatoon_save_link_page', array( __CLASS__, 'handle_save_link_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy_text' ) );
	}

	/** Suggested privacy-policy text for the channel cookie. */
	public static function privacy_policy_text() {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				__( 'Yatoon Booking - booking channel', 'yatoon-booking-system' ),
				'<p>' . esc_html__( 'When you open the booking page from a link or another website, a first-party cookie named yatoon_src stores only the name of that channel (for example "instagram") for 30 days, so the business can see which of its links bring bookings. It contains no personal data and is not shared with third parties.', 'yatoon-booking-system' ) . '</p>'
			);
		}
	}

	// ------------------------------------------------------------------
	// Channels and links
	// ------------------------------------------------------------------

	/** Channel => [label, where to paste it]. */
	public static function channels() {
		return array(
			'google'    => array( __( 'Google Business Profile', 'yatoon-booking-system' ), 'https://business.google.com/' ),
			'instagram' => array( __( 'Instagram', 'yatoon-booking-system' ), 'https://www.instagram.com/accounts/edit/' ),
			'facebook'  => array( __( 'Facebook Page', 'yatoon-booking-system' ), 'https://business.facebook.com/' ),
			'tiktok'    => array( __( 'TikTok', 'yatoon-booking-system' ), 'https://www.tiktok.com/setting' ),
			'website'   => array( __( 'Your website or email signature', 'yatoon-booking-system' ), '' ),
			'qr'        => array( __( 'Printed QR code (front desk, cards, mirrors)', 'yatoon-booking-system' ), '' ),
		);
	}

	/** Display name for a stored channel value. */
	public static function label( $source ) {
		$labels = array(
			''         => __( 'Direct or unknown', 'yatoon-booking-system' ),
			'google'   => __( 'Google', 'yatoon-booking-system' ),
			'instagram' => __( 'Instagram', 'yatoon-booking-system' ),
			'facebook' => __( 'Facebook', 'yatoon-booking-system' ),
			'tiktok'   => __( 'TikTok', 'yatoon-booking-system' ),
			'bio'      => __( 'Link-in-bio page', 'yatoon-booking-system' ),
			'website'  => __( 'Website or email signature', 'yatoon-booking-system' ),
			'qr'       => __( 'QR code', 'yatoon-booking-system' ),
			'rebook'   => __( 'Book-again links', 'yatoon-booking-system' ),
			'share'    => __( 'Shared by customers', 'yatoon-booking-system' ),
			'email'    => __( 'Email', 'yatoon-booking-system' ),
			'sms'      => __( 'Text message', 'yatoon-booking-system' ),
			'sms_assistant' => __( 'Booked by text (assistant)', 'yatoon-booking-system' ),
			'search'   => __( 'Other search engines', 'yatoon-booking-system' ),
			'referral' => __( 'Other websites', 'yatoon-booking-system' ),
		);
		return $labels[ $source ] ?? ucfirst( str_replace( array( '-', '_' ), ' ', $source ) );
	}

	/** Normalize a raw channel name to a short stored value ('' when unusable). */
	public static function normalize( $raw ) {
		$raw = strtolower( trim( (string) $raw ) );
		$raw = preg_replace( '/[^a-z0-9._-]/', '', $raw );
		$aliases = array(
			'ig' => 'instagram', 'instagram.com' => 'instagram', 'l.instagram.com' => 'instagram',
			'fb' => 'facebook', 'facebook.com' => 'facebook', 'm.facebook.com' => 'facebook', 'l.facebook.com' => 'facebook', 'lm.facebook.com' => 'facebook',
			'gbp' => 'google', 'google_business' => 'google', 'googlebusiness' => 'google', 'google-business' => 'google', 'gmb' => 'google',
			'tt' => 'tiktok', 'linkinbio' => 'bio', 'link-in-bio' => 'bio', 'newsletter' => 'email', 'text' => 'sms',
		);
		$raw = $aliases[ $raw ] ?? $raw;
		return substr( $raw, 0, 40 );
	}

	/** The channel saved in the visitor's cookie ('' for none). */
	public static function current_source() {
		$raw = isset( $_COOKIE[ self::COOKIE ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) ) : '';
		return self::normalize( $raw );
	}

	/** Extra booking-row fields: the channel, when the column exists. */
	public static function booking_fields() {
		static $has_column = null;
		if ( null === $has_column ) {
			global $wpdb;
			$has_column = (bool) yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_bookings LIKE %s", 'booking_source' ) );
		}
		return $has_column ? array( 'booking_source' => self::current_source() ) : array();
	}

	/** Booking page URL tagged for a channel. */
	public static function link( $channel ) {
		$base = class_exists( 'YATOON_Email_Layout' ) ? YATOON_Email_Layout::booking_url() : home_url( '/' );
		$medium = in_array( $channel, array( 'instagram', 'facebook', 'tiktok', 'bio' ), true ) ? 'social' : ( 'google' === $channel ? 'business_profile' : $channel );
		return esc_url_raw( add_query_arg( array( 'yatoon_channel' => $channel, 'utm_source' => $channel, 'utm_medium' => $medium, 'utm_campaign' => 'online_booking' ), $base ) );
	}

	/** Public URL of the link-in-bio page. */
	public static function bio_url() {
		$page_id = absint( get_option( 'yatoon_link_page_id', 0 ) );
		if ( $page_id && 'publish' === get_post_status( $page_id ) ) {
			return (string) get_permalink( $page_id );
		}
		return add_query_arg( 'yatoon_links', '1', home_url( '/' ) );
	}

	/** Small script for the booking page; see the class comment. */
	public static function add_capture_script() {
		if ( ! wp_script_is( 'sbs-frontend-js', 'enqueued' ) ) {
			return;
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$js   = '(function(){try{var q=new URLSearchParams(location.search),s=q.get("yatoon_channel")||(q.get("ys_source")?"share":"")||q.get("utm_source")||"",r="";'
			. 'if(!s&&document.referrer){var h=new URL(document.referrer).hostname.replace(/^www\./,"");if(h&&h!==' . wp_json_encode( (string) preg_replace( '/^www\./', '', (string) $host ) ) . '){'
			. 'r=/(^|\.)instagram\.com$/.test(h)?"instagram":/(^|\.)(facebook\.com|fb\.com|fb\.me)$/.test(h)?"facebook":/(^|\.)tiktok\.com$/.test(h)?"tiktok":/(^|\.)google\./.test(h)?"google":/(^|\.)(bing\.com|yahoo\.com|duckduckgo\.com|baidu\.com)$/.test(h)?"search":"referral";}}'
			. 's=String(s||r).toLowerCase().replace(/[^a-z0-9._-]/g,"").slice(0,40);'
			. 'if(s){document.cookie=' . wp_json_encode( self::COOKIE . '=' ) . '+encodeURIComponent(s)+";path=/;max-age=2592000;SameSite=Lax"+(location.protocol==="https:"?";Secure":"");}}catch(e){}})();';
		wp_add_inline_script( 'sbs-frontend-js', $js, 'before' );
	}

	// ------------------------------------------------------------------
	// Report
	// ------------------------------------------------------------------

	/**
	 * Visits and value per channel for bookings created in the last $days days.
	 *
	 * @return array<int,array{source:string,visits:int,revenue:float}>
	 */
	public static function report( $days = 30 ) {
		global $wpdb;
		$days = max( 1, min( 730, absint( $days ) ) );
		if ( ! yatoon_db_get_var( $wpdb->prepare( "SHOW COLUMNS FROM {$wpdb->prefix}yatoon_bookings LIKE %s", 'booking_source' ) ) ) {
			return array();
		}
		$since     = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
		$cancelled = YATOON_Client_Badges::CANCELLED;
		$marks     = implode( ',', array_fill( 0, count( $cancelled ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders only.
		$rows = yatoon_db_get_results( $wpdb->prepare(
			"SELECT COALESCE(booking_source, '') AS source,
			        COUNT(DISTINCT CASE WHEN group_booking_id IS NOT NULL AND group_booking_id <> '' THEN CONCAT('g', group_booking_id) ELSE CONCAT('b', id) END) AS visits,
			        SUM(total_price) AS revenue
			 FROM {$wpdb->prefix}yatoon_bookings
			 WHERE COALESCE(created_at_gmt, created_at) >= %s AND LOWER(status) NOT IN ({$marks})
			 GROUP BY COALESCE(booking_source, '')
			 ORDER BY visits DESC",
			array_merge( array( $since ), $cancelled )
		) );
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array( 'source' => (string) $row->source, 'visits' => (int) $row->visits, 'revenue' => (float) $row->revenue );
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Admin page
	// ------------------------------------------------------------------

	public static function render_admin_page() {
		if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only report period.
		$days    = isset( $_GET['days'] ) ? absint( $_GET['days'] ) : 30;
		$days    = in_array( $days, array( 7, 30, 90, 365 ), true ) ? $days : 30;
		$report  = self::report( $days );
		$total   = array_sum( wp_list_pluck( $report, 'visits' ) );
		$money   = static function ( $amount ) {
			return class_exists( 'YATOON_Tax' ) ? YATOON_Tax::format_money( (float) $amount ) : number_format_i18n( (float) $amount, 2 );
		};
		$bio_url = self::bio_url();
		$qr_file = YATOON_PLUGIN_DIR . 'assets/vendor/qrcode-generator/qrcode.js';
		if ( file_exists( $qr_file ) ) {
			wp_enqueue_script( 'yatoon-qrcode', YATOON_PLUGIN_URL . 'assets/vendor/qrcode-generator/qrcode.js', array(), '2.0.4.' . filemtime( $qr_file ), true );
		}
		$saved = isset( $_GET['yatoon_saved'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only notice.
		?>
		<div class="wrap sbs-admin-page yatoon-channels">
		<h1><?php esc_html_e( 'Booking Channels', 'yatoon-booking-system' ); ?></h1>
		<p class="description"><?php esc_html_e( 'Put a Book button everywhere customers find you, and see which places bring bookings.', 'yatoon-booking-system' ); ?></p>
		<?php if ( $saved ) : ?><div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Link-in-bio page saved.', 'yatoon-booking-system' ); ?></p></div><?php endif; ?>
		<style>
		.yatoon-channels .yc-grid{display:grid;gap:14px;max-width:960px;margin-top:16px}
		.yatoon-channels .yc-box{padding:16px 18px;border:1px solid #dcdcde;border-radius:12px;background:#fff}
		.yatoon-channels .yc-box h2{margin:0 0 10px;font-size:15px}
		.yatoon-channels .yc-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
		.yatoon-channels .yc-row input[readonly]{flex:1 1 320px;min-width:0}
		.yatoon-channels table.yc-report{margin-top:10px}
		.yatoon-channels .yc-bar{height:8px;border-radius:99px;background:#ec4899;min-width:2px}
		.yatoon-channels .yc-qr{margin-top:10px}
		.yatoon-channels .yc-qr canvas,.yatoon-channels .yc-qr img{border:1px solid #e5e7eb;border-radius:8px;padding:8px;background:#fff}
		</style>

		<?php YATOON_Site_Pages::render_card(); ?>

		<h2 style="margin-top:24px;"><?php esc_html_e( 'Where bookings came from', 'yatoon-booking-system' ); ?></h2>
		<p>
			<?php foreach ( array( 7, 30, 90, 365 ) as $period ) : ?>
				<a class="button<?php echo $period === $days ? ' button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( array( 'page' => 'yatoon-booking-channels', 'days' => $period ), admin_url( 'admin.php' ) ) ); ?>"><?php
				/* translators: %d: number of days */
				echo esc_html( sprintf( _n( 'Last %d day', 'Last %d days', $period, 'yatoon-booking-system' ), $period ) ); ?></a>
			<?php endforeach; ?>
		</p>
		<?php if ( ! $report ) : ?>
			<p class="description"><?php esc_html_e( 'No online bookings in this period yet. Channels are recorded for bookings made after this update.', 'yatoon-booking-system' ); ?></p>
		<?php else : ?>
		<div style="max-width:960px;overflow-x:auto;"><table class="widefat striped yc-report" style="width:100%;">
			<thead><tr><th><?php esc_html_e( 'Channel', 'yatoon-booking-system' ); ?></th><th><?php esc_html_e( 'Bookings', 'yatoon-booking-system' ); ?></th><th style="width:34%;"></th><th><?php esc_html_e( 'Booked value', 'yatoon-booking-system' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $report as $row ) : $share = $total ? round( 100 * $row['visits'] / $total ) : 0; ?>
				<tr><td><strong><?php echo esc_html( self::label( $row['source'] ) ); ?></strong></td><td><?php echo esc_html( number_format_i18n( $row['visits'] ) ); ?> <span class="description">(<?php echo esc_html( $share ); ?>%)</span></td><td><div class="yc-bar" style="width:<?php echo esc_attr( max( 1, $share ) ); ?>%;"></div></td><td><?php echo esc_html( $money( $row['revenue'] ) ); ?></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table></div>
		<p class="description"><?php esc_html_e( 'A booking counts once even when it has several services. Staff-entered, imported and Square or Vagaro app bookings show as Direct or unknown.', 'yatoon-booking-system' ); ?></p>
		<?php endif; ?>

		<h2 style="margin-top:28px;"><?php esc_html_e( 'Your Book buttons', 'yatoon-booking-system' ); ?></h2>
		<div class="yc-grid">
			<section class="yc-box">
				<h2><?php esc_html_e( 'Link-in-bio page', 'yatoon-booking-system' ); ?></h2>
				<p class="description" style="margin-top:0;"><?php esc_html_e( 'One link for your Instagram or TikTok bio: logo, Book button, popular services, call, text and directions.', 'yatoon-booking-system' ); ?></p>
				<div class="yc-row"><input class="regular-text yatoon-channel-link" readonly value="<?php echo esc_attr( $bio_url ); ?>"><button type="button" class="button button-primary yatoon-copy-channel-link"><?php esc_html_e( 'Copy link', 'yatoon-booking-system' ); ?></button><a class="button" href="<?php echo esc_url( $bio_url ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Preview', 'yatoon-booking-system' ); ?> ↗</a><button type="button" class="button yatoon-channel-qr" data-url="<?php echo esc_attr( $bio_url ); ?>"><?php esc_html_e( 'QR code', 'yatoon-booking-system' ); ?></button></div>
				<div class="yc-qr" hidden></div>
				<details style="margin-top:12px;"><summary style="cursor:pointer;font-weight:600;"><?php esc_html_e( 'Edit link-in-bio page', 'yatoon-booking-system' ); ?></summary>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:10px;">
					<input type="hidden" name="action" value="yatoon_save_link_page">
					<?php wp_nonce_field( 'yatoon_save_link_page' ); ?>
					<table class="form-table" role="presentation">
						<tr><th><label for="yatoon_link_tagline"><?php esc_html_e( 'Tagline', 'yatoon-booking-system' ); ?></label></th><td><input type="text" class="regular-text" id="yatoon_link_tagline" name="yatoon_link_tagline" maxlength="120" value="<?php echo esc_attr( get_option( 'yatoon_link_tagline', '' ) ); ?>" placeholder="<?php esc_attr_e( 'Nails, lashes and brows in Indianapolis', 'yatoon-booking-system' ); ?>"></td></tr>
						<?php foreach ( array( 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok' ) as $network => $network_label ) : ?>
						<tr><th><label for="yatoon_social_<?php echo esc_attr( $network ); ?>"><?php echo esc_html( $network_label ); ?></label></th><td><input type="url" class="regular-text" id="yatoon_social_<?php echo esc_attr( $network ); ?>" name="yatoon_social_<?php echo esc_attr( $network ); ?>" value="<?php echo esc_attr( get_option( 'yatoon_social_' . $network, '' ) ); ?>" placeholder="https://"></td></tr>
						<?php endforeach; ?>
						<tr><th><?php esc_html_e( 'Pretty address', 'yatoon-booking-system' ); ?></th><td><label><input type="checkbox" name="yatoon_link_create_page" value="1" <?php checked( (bool) absint( get_option( 'yatoon_link_page_id', 0 ) ) ); ?>> <?php esc_html_e( 'Use a page at /book-with-us/ instead of /?yatoon_links=1', 'yatoon-booking-system' ); ?></label></td></tr>
					</table>
					<?php submit_button( __( 'Save link-in-bio page', 'yatoon-booking-system' ), 'secondary', 'submit', false ); ?>
				</form></details>
			</section>
			<?php foreach ( self::channels() as $channel => $channel_data ) : $link = self::link( $channel ); ?>
			<section class="yc-box">
				<h2><?php echo esc_html( $channel_data[0] ); ?></h2>
				<div class="yc-row"><input class="regular-text yatoon-channel-link" readonly value="<?php echo esc_attr( $link ); ?>"><button type="button" class="button button-primary yatoon-copy-channel-link"><?php esc_html_e( 'Copy booking link', 'yatoon-booking-system' ); ?></button><button type="button" class="button yatoon-channel-qr" data-url="<?php echo esc_attr( $link ); ?>"><?php esc_html_e( 'QR code', 'yatoon-booking-system' ); ?></button><?php if ( $channel_data[1] ) : ?><a class="button" href="<?php echo esc_url( $channel_data[1] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open profile settings', 'yatoon-booking-system' ); ?> ↗</a><?php endif; ?></div>
				<div class="yc-qr" hidden></div>
			</section>
			<?php endforeach; ?>
		</div>
		<div class="notice notice-info inline" style="margin-top:18px;max-width:930px;"><p><strong><?php esc_html_e( 'Google Reserve note:', 'yatoon-booking-system' ); ?></strong> <?php esc_html_e( 'Paste the Google link into your Business Profile as the "Book" or appointment link; it works immediately. The native "Reserve with Google" button needs Google partner approval and cannot be turned on by a WordPress plugin.', 'yatoon-booking-system' ); ?></p></div>
		<script>
		document.addEventListener('click', function (e) {
			var copy = e.target.closest('.yatoon-copy-channel-link');
			if (copy) {
				var input = copy.parentNode.querySelector('.yatoon-channel-link');
				input.select();
				if (navigator.clipboard && navigator.clipboard.writeText) { navigator.clipboard.writeText(input.value); } else { document.execCommand('copy'); }
				var old = copy.textContent; copy.textContent = <?php echo wp_json_encode( __( 'Copied', 'yatoon-booking-system' ) ); ?>; setTimeout(function () { copy.textContent = old; }, 1200);
				return;
			}
			var qrBtn = e.target.closest('.yatoon-channel-qr');
			if (!qrBtn || typeof window.qrcode !== 'function') { return; }
			var box = qrBtn.closest('.yc-box').querySelector('.yc-qr');
			if (!box.hidden) { box.hidden = true; return; }
			var qr = window.qrcode(0, 'M'); qr.addData(qrBtn.getAttribute('data-url')); qr.make();
			var src = qr.createDataURL(8, 16);
			box.innerHTML = '';
			var img = document.createElement('img'); img.src = src; img.width = 200; img.height = 200; img.alt = <?php echo wp_json_encode( __( 'QR code for this booking link', 'yatoon-booking-system' ) ); ?>;
			var a = document.createElement('a'); a.href = src; a.download = 'booking-qr.gif'; a.className = 'button'; a.style.marginLeft = '10px'; a.textContent = <?php echo wp_json_encode( __( 'Download QR', 'yatoon-booking-system' ) ); ?>;
			box.appendChild(img); box.appendChild(a); box.hidden = false;
		});
		</script>
		</div>
		<?php
	}

	public static function handle_save_link_page() {
		if ( ! YATOON_Access::can( 'yatoon_manage_settings' ) ) {
			wp_die( esc_html__( 'Permission denied', 'yatoon-booking-system' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'yatoon_save_link_page' );
		update_option( 'yatoon_link_tagline', sanitize_text_field( wp_unslash( $_POST['yatoon_link_tagline'] ?? '' ) ), false );
		foreach ( array( 'instagram', 'facebook', 'tiktok' ) as $network ) {
			update_option( 'yatoon_social_' . $network, esc_url_raw( wp_unslash( $_POST[ 'yatoon_social_' . $network ] ?? '' ) ), false );
		}
		$page_id = absint( get_option( 'yatoon_link_page_id', 0 ) );
		if ( ! empty( $_POST['yatoon_link_create_page'] ) ) {
			if ( ! $page_id || ! get_post( $page_id ) ) {
				$page_id = wp_insert_post( array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => __( 'Book with us', 'yatoon-booking-system' ),
					'post_name'    => 'book-with-us',
					'post_content' => '[' . self::SHORTCODE . ']',
				) );
				$page_id = is_wp_error( $page_id ) ? 0 : (int) $page_id;
			} elseif ( 'publish' !== get_post_status( $page_id ) ) {
				wp_update_post( array( 'ID' => $page_id, 'post_status' => 'publish' ) );
			}
			update_option( 'yatoon_link_page_id', $page_id, false );
		} else {
			update_option( 'yatoon_link_page_id', 0, false );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'yatoon-booking-channels', 'yatoon_saved' => '1' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	// ------------------------------------------------------------------
	// Link-in-bio page
	// ------------------------------------------------------------------

	/** Inside a normal theme template (e.g. a page builder preview), show a plain link. */
	public static function shortcode_fallback() {
		return '<p><a href="' . esc_url( self::link( 'bio' ) ) . '">' . esc_html__( 'Book an appointment', 'yatoon-booking-system' ) . '</a></p>';
	}

	public static function maybe_render_bio_page() {
		$render = isset( $_GET['yatoon_links'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only page.
		if ( ! $render && is_singular() ) {
			$post   = get_queried_object();
			$render = $post instanceof WP_Post && has_shortcode( (string) $post->post_content, self::SHORTCODE );
		}
		if ( ! $render ) {
			return;
		}
		self::render_bio_page();
		exit;
	}

	private static function services( $limit = 6 ) {
		global $wpdb;
		$rows = yatoon_db_get_results( $wpdb->prepare( "SELECT id, name, duration_minutes, price FROM {$wpdb->prefix}yatoon_services WHERE is_active = 1 AND is_addon_only = 0 AND is_featured = 1 ORDER BY sort_order ASC, name ASC LIMIT %d", $limit ) );
		if ( count( (array) $rows ) < 3 ) {
			$rows = yatoon_db_get_results( $wpdb->prepare( "SELECT id, name, duration_minutes, price FROM {$wpdb->prefix}yatoon_services WHERE is_active = 1 AND is_addon_only = 0 ORDER BY is_featured DESC, sort_order ASC, name ASC LIMIT %d", $limit ) );
		}
		return (array) $rows;
	}

	private static function render_bio_page() {
		nocache_headers();
		$name    = (string) get_option( 'yatoon_business_name', get_bloginfo( 'name' ) );
		$tagline = (string) get_option( 'yatoon_link_tagline', '' );
		$accent  = sanitize_hex_color( (string) get_option( 'yatoon_primary_color', '#ec4899' ) ) ?: '#ec4899';
		$logo    = trim( (string) get_option( 'yatoon_business_logo', '' ) );
		if ( '' === $logo && absint( get_option( 'yatoon_business_logo_id', 0 ) ) ) {
			$logo = (string) wp_get_attachment_image_url( absint( get_option( 'yatoon_business_logo_id', 0 ) ), 'medium' );
		}
		$phone   = (string) get_option( 'yatoon_business_phone', get_option( 'yatoon_contact_phone', '' ) );
		$tel     = preg_replace( '/[^0-9+]/', '', $phone );
		$address = (string) get_option( 'yatoon_business_address', '' );
		$book    = self::link( 'bio' );
		$money   = static function ( $amount ) {
			return class_exists( 'YATOON_Tax' ) ? YATOON_Tax::format_money( (float) $amount ) : number_format_i18n( (float) $amount, 2 );
		};
		$socials = array();
		foreach ( array( 'instagram' => 'Instagram', 'facebook' => 'Facebook', 'tiktok' => 'TikTok' ) as $network => $label ) {
			$url = (string) get_option( 'yatoon_social_' . $network, '' );
			if ( $url ) {
				$socials[ $label ] = $url;
			}
		}
		?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo esc_html( $name ); ?></title>
<meta name="description" content="<?php echo esc_attr( $tagline ? $tagline : sprintf( /* translators: %s: business name */ __( 'Book an appointment at %s', 'yatoon-booking-system' ), $name ) ); ?>">
<link rel="canonical" href="<?php echo esc_url( self::bio_url() ); ?>">
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;background:linear-gradient(180deg,color-mix(in srgb,<?php echo esc_attr( $accent ); ?> 12%,#fff) 0%,#f7f7f8 45%);color:#111827;padding:36px 16px 28px}
main{max-width:440px;margin:0 auto;text-align:center}
.yl-logo{width:92px;height:92px;border-radius:50%;object-fit:cover;background:#fff;border:3px solid #fff;box-shadow:0 6px 20px rgba(17,24,39,.12)}
.yl-initial{display:inline-flex;align-items:center;justify-content:center;width:92px;height:92px;border-radius:50%;background:<?php echo esc_attr( $accent ); ?>;color:#fff;font-size:38px;font-weight:800}
h1{margin:14px 0 4px;font-size:24px;line-height:1.2}
.yl-tag{margin:0 0 20px;color:#4b5563;font-size:15px}
.yl-btn{display:block;width:100%;margin:0 0 10px;padding:15px 16px;border-radius:14px;background:#fff;color:#111827;font-size:16px;font-weight:650;text-decoration:none;border:1px solid #e5e7eb;box-shadow:0 1px 2px rgba(17,24,39,.05)}
.yl-btn.primary{background:<?php echo esc_attr( $accent ); ?>;border-color:<?php echo esc_attr( $accent ); ?>;color:#fff;font-size:17px;font-weight:750}
.yl-services{margin:22px 0 8px;text-align:left}
.yl-services h2{margin:0 0 8px;font-size:13px;letter-spacing:.06em;text-transform:uppercase;color:#6b7280;text-align:center}
.yl-svc{display:flex;align-items:center;gap:10px;margin:0 0 8px;padding:12px 14px;border-radius:14px;background:#fff;border:1px solid #e5e7eb;text-decoration:none;color:#111827}
.yl-svc span{flex:1;min-width:0}
.yl-svc strong{display:block;font-size:15px}
.yl-svc small{color:#6b7280;font-size:13px}
.yl-svc em{font-style:normal;color:<?php echo esc_attr( $accent ); ?>;font-weight:700;font-size:14px;white-space:nowrap}
.yl-contact{display:grid;grid-template-columns:repeat(auto-fit,minmax(110px,1fr));gap:8px;margin-top:14px}
.yl-contact .yl-btn{margin:0;font-size:14px;padding:12px 8px}
.yl-social{margin-top:18px;display:flex;justify-content:center;gap:14px;flex-wrap:wrap}
.yl-social a{color:#374151;font-size:14px;font-weight:600}
footer{margin-top:26px;color:#9ca3af;font-size:12px}
</style>
</head>
<body>
<main>
	<?php if ( $logo ) : ?>
	<img class="yl-logo" src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $name ); ?>" width="92" height="92">
	<?php else : ?>
	<span class="yl-initial" aria-hidden="true"><?php echo esc_html( mb_strtoupper( mb_substr( $name, 0, 1 ) ) ); ?></span>
	<?php endif; ?>
	<h1><?php echo esc_html( $name ); ?></h1>
	<?php if ( $tagline ) : ?><p class="yl-tag"><?php echo esc_html( $tagline ); ?></p><?php endif; ?>
	<a class="yl-btn primary" href="<?php echo esc_url( $book ); ?>"><?php esc_html_e( 'Book an appointment', 'yatoon-booking-system' ); ?></a>
	<?php $services = self::services(); if ( $services ) : ?>
	<section class="yl-services" aria-label="<?php esc_attr_e( 'Popular services', 'yatoon-booking-system' ); ?>">
		<h2><?php esc_html_e( 'Popular services', 'yatoon-booking-system' ); ?></h2>
		<?php foreach ( $services as $service ) : ?>
		<a class="yl-svc" href="<?php echo esc_url( add_query_arg( 'yatoon_service', (int) $service->id, $book ) ); ?>"><span><strong><?php echo esc_html( $service->name ); ?></strong><small><?php
		/* translators: %d: minutes */
		echo esc_html( sprintf( __( '%d min', 'yatoon-booking-system' ), (int) $service->duration_minutes ) ); ?></small></span><em><?php echo esc_html( $money( $service->price ) ); ?></em></a>
		<?php endforeach; ?>
	</section>
	<?php endif; ?>
	<div class="yl-contact">
		<?php if ( $tel ) : ?>
		<a class="yl-btn" href="<?php echo esc_url( 'tel:' . $tel ); ?>"><?php esc_html_e( 'Call', 'yatoon-booking-system' ); ?></a>
		<a class="yl-btn" href="<?php echo esc_url( 'sms:' . $tel ); ?>"><?php esc_html_e( 'Text', 'yatoon-booking-system' ); ?></a>
		<?php endif; ?>
		<?php if ( $address ) : ?>
		<a class="yl-btn" href="<?php echo esc_url( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $address ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Directions', 'yatoon-booking-system' ); ?></a>
		<?php endif; ?>
	</div>
	<?php if ( $socials ) : ?>
	<nav class="yl-social" aria-label="<?php esc_attr_e( 'Social profiles', 'yatoon-booking-system' ); ?>">
		<?php foreach ( $socials as $label => $url ) : ?><a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener me"><?php echo esc_html( $label ); ?></a><?php endforeach; ?>
	</nav>
	<?php endif; ?>
	<?php if ( $address ) : ?><footer><?php echo esc_html( $address ); ?></footer><?php endif; ?>
</main>
</body>
</html>
		<?php
	}
}

YATOON_Booking_Channels::init();
