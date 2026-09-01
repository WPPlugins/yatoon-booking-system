<?php
/** Beaver Builder frontend template. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
echo YATOON_Builder_Integrations::render_surface( $settings->surface ?? 'booking', (array) $settings ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted shortcode output.
