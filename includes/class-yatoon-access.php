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

	/**
	 * Return the capability required by a Yatoon admin page.
	 *
	 * @param string $page_slug Admin page slug.
	 * @return string
	 */
	public static function page_capability( $page_slug ) {
		$map = array(
			'yatoon-dashboard'        => 'yatoon_manage_bookings',
			'sbs-bookings'            => 'yatoon_manage_bookings',
			'yatoon-calendar'         => 'yatoon_manage_bookings',
			'sbs-waitlist'            => 'yatoon_manage_bookings',
			'yatoon-recurring'        => 'yatoon_manage_bookings',
			'yatoon-closed-dates'     => 'yatoon_manage_bookings',
			'yatoon-noshow-pro'       => 'yatoon_manage_bookings',
			'yatoon-waitlist-pro'     => 'yatoon_manage_bookings',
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
			'yatoon-service-menu'     => 'yatoon_manage_services',
			'yatoon-gift-cards'       => 'yatoon_manage_commerce',
			'yatoon-packages'         => 'yatoon_manage_commerce',
			'yatoon-orders'           => 'yatoon_manage_commerce',
			'yatoon-deposit-pro'      => 'yatoon_manage_settings',
			'yatoon-cancellation-fees'=> 'yatoon_manage_commerce',
			'yatoon-dynamic-pricing'  => 'yatoon_manage_settings',
			'yatoon-growth-modules'   => 'yatoon_manage_marketing',
			'yatoon-reviews'          => 'yatoon_manage_marketing',
			'yatoon-loyalty'          => 'yatoon_manage_marketing',
			'yatoon-automations'      => 'yatoon_manage_marketing',
			'yatoon-broadcasts'       => 'yatoon_manage_marketing',
			'yatoon-reports'          => 'yatoon_view_reports',
			'yatoon-insights'         => 'yatoon_view_reports',
			'yatoon-salon-operations' => 'yatoon_view_reports',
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
