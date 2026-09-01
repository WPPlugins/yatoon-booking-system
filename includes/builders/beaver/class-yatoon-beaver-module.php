<?php
/** Beaver Builder module class. */
if ( ! defined( 'ABSPATH' ) || ! class_exists( 'FLBuilderModule' ) ) {
	return;
}
class YATOON_Beaver_Module extends FLBuilderModule {
	public function __construct() {
		parent::__construct(
			array(
				'name'        => __( 'Yatoon Booking', 'yatoon-booking-system' ),
				'description' => __( 'Add a Yatoon booking surface.', 'yatoon-booking-system' ),
				'category'    => __( 'Yatoon Booking', 'yatoon-booking-system' ),
				'dir'         => YATOON_PLUGIN_DIR . 'includes/builders/beaver/',
				'url'         => YATOON_PLUGIN_URL . 'includes/builders/beaver/',
				'enabled'     => true,
			)
		);
	}
}
