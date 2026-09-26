<?php
/** Bootstrap the standard WordPress plugin PHPUnit test library. */
$wp_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $wp_tests_dir ) {
    $wp_tests_dir = '/tmp/wordpress-tests-lib';
}
if ( ! file_exists( $wp_tests_dir . '/includes/bootstrap.php' ) ) {
    die( 'Set WP_TESTS_DIR to the WordPress PHPUnit test library path.' );
}

tests_add_filter( 'muplugins_loaded', function () {
    require_once dirname( __DIR__ ) . '/yatoon-booking-system.php';
} );
require_once $wp_tests_dir . '/includes/bootstrap.php';
