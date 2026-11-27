<?php
/**
 * Central capability policy for Yatoon admin features.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps menu visibility and server-side authorization on the same policy.
 */
final class YATOON_Access {

	/**
	 * Preserve the historical administrator fallback for WordPress menu checks.
	 *
	 * WordPress menu APIs accept one primitive capability, so the fallback must
	 * be reflected in the user's effective capability set as well as can().
	 *
	 * @param array $allcaps Effective capabilities.
	 * @param array $caps    Capabilities being checked.
	 * @return array
	 */
	public static function grant_manage_options_fallback( $allcaps, $caps ) {
		if ( empty( $allcaps['manage_options'] ) ) {
			return $allcaps;
		}

		foreach ( (array) $caps as $capability ) {
			if ( 0 === strpos( (string) $capability, 'yatoon_' ) ) {
				$allcaps[ $capability ] = true;
			}
		}

		return $allcaps;
	}

	/**
	 * Whether the current user has a Yatoon capability.
	 *
	 * Administrators retain their historical manage_options access so existing
	 * role customizations and integrations remain backwards compatible.
	 *
	 * @param string $capability Capability name.
	 * @return bool
	 */
	public static function can( $capability ) {
		return current_user_can( 'manage_options' ) || current_user_can( $capability ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Yatoon owns and provisions these custom capabilities.
	}

	/** Held by a business owner who has no WordPress administrator rights (for example on a hosted site). Administrators have it too. */
	const OWNER_CAP = 'yatoon_booking_owner';

	/**
	 * Administrator, or a business owner without administrator rights. Use it for the business-owner tools that
	 * used to require manage_options; backups, restores and diagnostics keep requiring an administrator.
	 *
	 * @return bool
	 */
	public static function owner() {
		return current_user_can( 'manage_options' ) || current_user_can( self::OWNER_CAP ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Yatoon owns and provisions this custom capability.
	}

	/**
	 * Whether a user should receive the Front Desk workspace.
	 *
	 * This is deliberately role-based rather than capability-based: managers
	 * also manage bookings, clients, and commerce, but retain the full admin
	 * workspace. A user with a Front Desk role plus an elevated role or
	 * capability likewise keeps the full workspace.
	 *
	 * @param WP_User|int|null $user User object or ID. Defaults to the current user.
	 * @return bool
	 */
	public static function is_front_desk( $user = null ) {
		if ( null === $user ) {
			$user = wp_get_current_user();
		} elseif ( ! ( $user instanceof WP_User ) ) {
			$user = is_numeric( $user ) ? get_userdata( $user ) : false;
		}

		if ( ! ( $user instanceof WP_User ) || ! $user->exists() || ! in_array( 'yatoon_receptionist', (array) $user->roles, true ) ) {
			return false;
		}

		$elevated_roles = array( 'administrator', 'yatoon_manager' );
		if ( array_intersect( $elevated_roles, (array) $user->roles ) ) {
			return false;
		}

		$elevated_capabilities = array(
			'manage_options',
			'yatoon_manage_settings',
			'yatoon_manage_services',
			'yatoon_manage_staff',
			'yatoon_manage_marketing',
			'yatoon_view_reports',
		);
		foreach ( $elevated_capabilities as $capability ) {
			if ( user_can( $user, $capability ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Yatoon owns and provisions these custom capabilities.
				return false;
			}
		}

		return true;
	}

	/**
	 * Send a Front Desk user to the daily workspace after a normal login.
	 *
	 * Explicit redirect targets are preserved for bookmarked pages, password
	 * flows, and other plugins that supply their own destination.
	 *
	 * @param string  $redirect_to           Validated redirect destination.
	 * @param string  $requested_redirect_to Requested redirect destination.
	 * @param WP_User $user                  Logged-in user.
	 * @return string
	 */
	public static function front_desk_login_redirect( $redirect_to, $requested_redirect_to, $user ) {
		if ( ! self::is_front_desk( $user ) || ! empty( $requested_redirect_to ) ) {
			return $redirect_to;
		}

		return admin_url( 'admin.php?page=yatoon-dashboard' );
	}

	/**
	 * Return the capability required by a Yatoon admin page.
	 *
	 * @param string $page_slug Admin page slug.
	 * @return string
	 */
	public static function page_capability( $page_slug ) {
		$map = array(
            'yatoon-tools' => 'yatoon_access_admin',
            'yatoon-website' => 'yatoon_access_admin',
            'yatoon-settings' => 'yatoon_manage_settings',
			'yatoon-checkout-recovery'      => 'yatoon_booking_owner',
			'yatoon-purchase-recovery'      => 'yatoon_manage_commerce',
			'yatoon-availability-diagnosis' => 'manage_options',
			'yatoon-service-stages'         => 'yatoon_booking_owner',
			'yatoon-dashboard'        => 'yatoon_manage_bookings',
			'sbs-bookings'            => 'yatoon_manage_bookings',
			'yatoon-calendar'         => 'yatoon_manage_bookings',
			'sbs-waitlist'            => 'yatoon_manage_bookings',
			'yatoon-recurring'        => 'yatoon_manage_bookings',
			'yatoon-closed-dates'     => 'yatoon_manage_bookings',
			'yatoon-operations'       => 'yatoon_manage_bookings',
			'yatoon-group-sessions'   => 'yatoon_manage_bookings',
			'yatoon-clients'          => 'yatoon_manage_clients',
			'sbs-messages'            => 'yatoon_manage_clients',
			'sbs-staff'               => 'yatoon_manage_staff',
			'yatoon-staff-locations'  => 'yatoon_manage_staff',
			'yatoon-locations'        => 'yatoon_manage_staff',
			'sbs-services'            => 'yatoon_manage_services',
			'yatoon-resources'        => 'yatoon_manage_services',
			'yatoon-catalog-settings' => 'yatoon_manage_services',
			'yatoon-gallery'          => 'yatoon_manage_services',
			'yatoon-service-menu'     => 'yatoon_manage_services',
			'yatoon-walkins'          => 'yatoon_manage_bookings',
			'yatoon-daily-close'      => 'yatoon_manage_commerce',
			'yatoon-attendance'       => 'yatoon_manage_staff',
			'yatoon-orders'           => 'yatoon_manage_commerce',
			'yatoon-deposit-pro'      => 'yatoon_manage_settings',
			'yatoon-cancellation-fees'=> 'yatoon_manage_commerce',
			'yatoon-dynamic-pricing'  => 'yatoon_manage_settings',
			'yatoon-reviews'          => 'yatoon_manage_marketing',
			'yatoon-loyalty'          => 'yatoon_manage_marketing',
			'yatoon-automations'      => 'yatoon_manage_marketing',
			'yatoon-broadcasts'       => 'yatoon_manage_marketing',
			'yatoon-reports'          => 'yatoon_view_reports',
			'yatoon-insights'         => 'yatoon_view_reports',
		);

		return isset( $map[ $page_slug ] ) ? $map[ $page_slug ] : 'yatoon_manage_settings';
	}

	/**
	 * Whether the current user may open a Yatoon admin page.
	 *
	 * @param string $page_slug Admin page slug.
	 * @return bool
	 */
	public static function can_view_page( $page_slug ) {
		return self::can( self::page_capability( $page_slug ) );
	}
}

add_filter( 'user_has_cap', array( 'YATOON_Access', 'grant_manage_options_fallback' ), 10, 2 );
add_filter( 'login_redirect', array( 'YATOON_Access', 'front_desk_login_redirect' ), 20, 3 );
