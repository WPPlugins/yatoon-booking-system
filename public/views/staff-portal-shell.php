<?php
/**
 * Lean shell for the staff app page.
 *
 * Replaces the site theme template on the page that holds [yatoon_staff_portal], so
 * the staff app does not download or run the theme and other plugins' scripts and
 * styles. Used only when "Fast staff app page" is on (default) and the page content
 * really contains the staff app. Turn off in Settings if a plugin you need depends on it.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( sprintf( /* translators: %s: site name. */ __( '%s Staff', 'yatoon-booking-system' ), get_bloginfo( 'name' ) ) ); ?></title>
<?php wp_head(); ?>
</head>
<body <?php body_class( 'yatoon-staff-shell' ); ?>>
<?php
if ( function_exists( 'wp_body_open' ) ) {
	wp_body_open();
}
echo do_shortcode( '[yatoon_staff_portal]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plugin shortcode output.
wp_footer();
?>
</body>
</html>
