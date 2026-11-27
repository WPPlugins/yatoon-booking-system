<?php
/**
 * Dashboard language for each team member.
 *
 * A salon's website and customers are usually in English while the owner and
 * front desk would rather work in Chinese, Vietnamese, Spanish, German or French. WordPress
 * already supports a per-user language; this puts that choice where salon
 * staff will find it (the setup wizard and the Yatoon top bar) and limits it
 * to the languages Yatoon ships. The website keeps its own language.
 *
 * @package Yatoon_Booking_System
 * @since 4.13.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class YATOON_Admin_Language {

	public static function init() {
		add_action( 'admin_post_yatoon_set_admin_language', array( __CLASS__, 'handle' ) );
	}

	/** @return array<string,string> locale => native name; '' = same as the website. */
	public static function choices() {
		$choices = array( '' => __( 'Same as the website', 'yatoon-booking-system' ) );
		$installed = class_exists( 'YATOON_Customer_Language' ) ? YATOON_Customer_Language::installed_languages() : array( 'en_US' => 'English (US)' );
		return $choices + $installed;
	}

	/** The current user's own choice ('' when following the website). */
	public static function current() {
		$saved = (string) get_user_meta( get_current_user_id(), 'locale', true );
		return array_key_exists( $saved, self::choices() ) ? $saved : '';
	}

	/**
	 * Save a user's dashboard language. Returns false for an unknown locale.
	 *
	 * Also tries to download the WordPress core language pack, so the
	 * WordPress screens around Yatoon switch too. Yatoon's own screens are
	 * translated either way.
	 */
	public static function set_for_user( $user_id, $locale ) {
		$locale = sanitize_text_field( (string) $locale );
		if ( ! array_key_exists( $locale, self::choices() ) ) {
			return false;
		}
		if ( '' === $locale ) {
			delete_user_meta( $user_id, 'locale' );
			return true;
		}
		update_user_meta( $user_id, 'locale', $locale );
		if ( 'en_US' !== $locale && current_user_can( 'install_languages' ) ) {
			require_once ABSPATH . 'wp-admin/includes/translation-install.php';
			if ( function_exists( 'wp_can_install_language_pack' ) && wp_can_install_language_pack() && ! in_array( $locale, get_available_languages(), true ) ) {
				wp_download_language_pack( $locale );
			}
		}
		return true;
	}

	public static function handle() {
		if ( ! class_exists( 'YATOON_Access' ) || ! YATOON_Access::can( 'yatoon_access_admin' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'yatoon-booking-system' ), 403 );
		}
		check_admin_referer( 'yatoon_set_admin_language' );
		self::set_for_user( get_current_user_id(), sanitize_text_field( wp_unslash( $_POST['yatoon_admin_locale'] ?? '' ) ) );
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=yatoon-dashboard' ) );
		exit;
	}

	/** <option> list for the current user. */
	public static function options_html() {
		$current = self::current();
		$html    = '';
		foreach ( self::choices() as $locale => $label ) {
			$html .= '<option value="' . esc_attr( $locale ) . '"' . selected( $current, $locale, false ) . ' lang="' . esc_attr( '' === $locale ? '' : str_replace( '_', '-', $locale ) ) . '">' . esc_html( $label ) . '</option>';
		}
		return $html;
	}

	/** Compact switcher for the Yatoon top bar. */
	public static function render_switcher() {
		if ( count( self::choices() ) < 3 ) {
			return;
		}
		echo '<form class="yatoon-app-language" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'yatoon_set_admin_language' );
		echo '<input type="hidden" name="action" value="yatoon_set_admin_language">';
		echo '<label><span class="dashicons dashicons-translation" aria-hidden="true"></span><span class="yatoon-app-action-label">' . esc_html__( 'My dashboard language', 'yatoon-booking-system' ) . '</span> ';
		echo '<select name="yatoon_admin_locale" onchange="this.form.submit()" aria-label="' . esc_attr__( 'My dashboard language', 'yatoon-booking-system' ) . '">' . self::options_html() . '</select></label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- options_html() escapes every value.
		echo '<noscript><button class="button button-small">' . esc_html__( 'Save', 'yatoon-booking-system' ) . '</button></noscript>';
		echo '</form>';
	}
}
