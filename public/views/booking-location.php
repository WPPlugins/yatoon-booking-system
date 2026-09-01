<?php
/** Compact location preview. Only the configured public business address is sent to Google. */
if ( ! defined( 'ABSPATH' ) ) exit;
$yatoon_map_address = trim( (string) get_option( 'yatoon_business_address', '' ) );
if ( $yatoon_map_address ) :
    $yatoon_directions = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode( $yatoon_map_address );
    $yatoon_map_embed = 'https://www.google.com/maps?q=' . rawurlencode( $yatoon_map_address ) . '&z=15&output=embed';
?>
<div class="sbs-location-card">
    <a class="sbs-location-map-link" href="<?php echo esc_url( $yatoon_directions ); ?>" target="_blank" rel="noopener noreferrer" aria-label="<?php echo esc_attr__( 'Get directions', 'yatoon-booking-system' ) . ': ' . esc_attr( $yatoon_map_address ); ?>">
        <iframe class="sbs-location-map" src="<?php echo esc_url( $yatoon_map_embed ); ?>" title="<?php esc_attr_e( 'Business location on Google Maps', 'yatoon-booking-system' ); ?>" width="600" height="190" loading="lazy" referrerpolicy="no-referrer" tabindex="-1" aria-hidden="true"></iframe>
        <span class="sbs-location-map-footer"><span><?php echo esc_html( $yatoon_map_address ); ?></span><strong><?php esc_html_e( 'Get directions', 'yatoon-booking-system' ); ?> <span aria-hidden="true">↗</span></strong></span>
    </a>
</div>
<?php endif; ?>
