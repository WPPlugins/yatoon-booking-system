<?php
/** The customer can open directions to the configured public business address. */
if ( ! defined( 'ABSPATH' ) ) exit;
$yatoon_map_address = trim( (string) get_option( 'yatoon_business_address', '' ) );
if ( $yatoon_map_address ) :
    $yatoon_directions = 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode( $yatoon_map_address );
?>
<div class="sbs-location-card">
    <a class="sbs-location-map-link" href="<?php echo esc_url( $yatoon_directions ); ?>" target="_blank" rel="noopener noreferrer" aria-label="<?php echo esc_attr( YATOON_Customer_Language::customer_text( 'Get directions' ) ) . ': ' . esc_attr( $yatoon_map_address ); ?>">
        <span class="sbs-location-map-footer"><span><?php echo esc_html( $yatoon_map_address ); ?></span><strong><?php echo esc_html( YATOON_Customer_Language::customer_text( 'Get directions' ) ); ?> <span aria-hidden="true">↗</span></strong></span>
    </a>
</div>
<?php endif; ?>
