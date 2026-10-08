<?php
/**
 * Compatibility for review preferences saved by releases before 4.8.0.
 *
 * Today owns the single active invitation. Keep the old preference endpoint
 * for links in already-open admin pages, and respect its state on Today.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class YATOON_Release_Polish {
    const FIRST_SEEN_OPTION = 'yatoon_first_seen_at';
    const REVIEW_STATE_OPTION = 'yatoon_review_prompt_state';

    public static function init() {
        if ( ! get_option( self::FIRST_SEEN_OPTION, 0 ) ) {
            add_option( self::FIRST_SEEN_OPTION, time(), '', false );
        }
        add_action( 'admin_post_yatoon_review_prompt', array( __CLASS__, 'handle_review_prompt' ) );
    }

    public static function handle_review_prompt() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to change this preference.', 'yatoon-booking-system' ) );
        }
        check_admin_referer( 'yatoon_review_prompt' );
        $choice = sanitize_key( wp_unslash( $_GET['choice'] ?? 'later' ) );
        update_option( self::REVIEW_STATE_OPTION, 'never' === $choice ? array( 'never' => 1 ) : array( 'next_at' => time() + 90 * DAY_IN_SECONDS ), false );
        wp_safe_redirect( wp_get_referer() ?: admin_url( 'admin.php?page=yatoon-booking-system' ) );
        exit;
    }
}
