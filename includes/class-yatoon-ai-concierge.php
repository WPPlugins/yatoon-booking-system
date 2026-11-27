<?php
/**
 * Yatoon AI Concierge - the self-service chat window.
 *
 * WHAT THIS CLASS DOES, AND WHAT IT DELIBERATELY DOES NOT DO
 *
 * It answers from this WordPress site's published public content and turns a
 * customer's booking request into a validated booking draft. It never indexes
 * drafts, private/password-protected content, admin screens or customer data.
 * It also never writes a booking, cancels one, reads availability directly, or
 * sends a notification.
 *
 * Every side effect goes through the endpoints the booking form already uses -
 * yatoon_create_booking, yatoon_portal_*, yatoon_join_waitlist - called from the
 * browser exactly the way the wizard calls them. That is not laziness; it is the
 * only way the chat window inherits, for free and without drift:
 *
 *   - real availability and conflict checking
 *   - the client_reference dedupe and the MySQL advisory lock
 *   - deposit / coupon / gift-card / consent / OTP rules
 *   - the confirmation email, SMS and WhatsApp that fire inline inside
 *     YATOON_Booking_Creator, plus the reminder cron scheduled off
 *     do_action('yatoon_booking_created')
 *
 * A model that could write to the bookings table would eventually invent a
 * service, a price, or a 3am appointment. This one cannot: every id it returns
 * has been looked up in the database first, and anything unrecognised is
 * dropped rather than passed along.
 *
 * Customer-facing chat is shared by Free and Pro. Premium staff reply drafts
 * remain separately gated in YATOON_AI and are not unlocked by this class.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Method groups extracted for readability (identical behaviour -- PHP traits
// are compile-time composition, not runtime indirection).
require_once __DIR__ . '/concierge/trait-yatoon-concierge-widget.php';
require_once __DIR__ . '/concierge/trait-yatoon-concierge-catalog.php';
require_once __DIR__ . '/concierge/trait-yatoon-concierge-prompt.php';
require_once __DIR__ . '/concierge/trait-yatoon-concierge-draft.php';
require_once __DIR__ . '/concierge/trait-yatoon-concierge-offline.php';
require_once __DIR__ . '/concierge/trait-yatoon-concierge-turn.php';

class YATOON_AI_Concierge {

    // Domain-grouped method sets. See includes/concierge/ -- behaviour is identical
    // to having these methods written out here; the split is for readability.
    use YATOON_Concierge_Widget, YATOON_Concierge_Catalog, YATOON_Concierge_Prompt, YATOON_Concierge_Draft, YATOON_Concierge_Offline, YATOON_Concierge_Turn;

    const OPT_ENABLED      = 'yatoon_concierge_enabled';
    const OPT_TITLE        = 'yatoon_concierge_title';
    const OPT_GREETING     = 'yatoon_concierge_greeting';
    const OPT_FACTS        = 'yatoon_concierge_facts';
    const OPT_SITE_KNOWLEDGE = 'yatoon_concierge_site_knowledge';
    const OPT_MANAGE       = 'yatoon_concierge_manage_enabled';
    const OPT_WAITLIST     = 'yatoon_concierge_waitlist_enabled';
    const OPT_ACCENT       = 'yatoon_concierge_accent_color';
    const OPT_REPLACE      = 'yatoon_concierge_replace_textus';
    const OPT_DISPLAY_SCOPE = 'yatoon_concierge_display_scope';
    const OPT_DISPLAY_PAGES = 'yatoon_concierge_display_pages';
    const OPT_EXCLUDE_STAFF = 'yatoon_concierge_exclude_staff_portal';

    /** Catalog snapshot lifetime. Short enough that a price edit shows up fast. */
    const CATALOG_TTL = 300;
    const CATALOG_CACHE_KEY = 'yatoon_concierge_catalog_v3';

    /** Bumped to retire every scoped catalog cache entry at once. */
    const CATALOG_GEN_OPTION = 'yatoon_concierge_catalog_gen';

    /** How far ahead a date the model proposes may sit, in days. */
    const DATE_HORIZON_DAYS = 120;

    /** Maximum encoded size of either client-supplied JSON field. */
    const JSON_POST_MAX_BYTES = 20480;

    public function __construct() {
        add_action( 'wp_ajax_yatoon_ai_concierge', array( $this, 'ajax_turn' ) );
        add_action( 'wp_ajax_nopriv_yatoon_ai_concierge', array( $this, 'ajax_turn' ) );
        add_action( 'wp_ajax_yatoon_concierge_service_choices', array( $this, 'ajax_service_choices' ) );
        add_action( 'wp_ajax_nopriv_yatoon_concierge_service_choices', array( $this, 'ajax_service_choices' ) );
        add_action( 'wp_ajax_yatoon_concierge_tokens', array( $this, 'ajax_tokens' ) );
        add_action( 'wp_ajax_nopriv_yatoon_concierge_tokens', array( $this, 'ajax_tokens' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20 );
        add_action( 'wp_footer', array( $this, 'render_widget' ), 20 );
        add_action( 'save_post', array( $this, 'flush_catalog_cache' ) );
        add_action( 'deleted_post', array( $this, 'flush_catalog_cache' ) );
        add_action( 'trashed_post', array( $this, 'flush_catalog_cache' ) );
        add_action( 'untrashed_post', array( $this, 'flush_catalog_cache' ) );
        add_action( 'customize_save_after', array( $this, 'flush_catalog_cache' ) );
        add_filter( 'option_yatoon_text_us_enabled', array( $this, 'suppress_text_us' ) );
        add_filter( 'yatoon_admin_search_index', array( $this, 'register_search_terms' ) );
    }

    /**
     * Fresh request tokens for the chat widget.
     *
     * The widget's tokens are printed into the page, and ordinary pages that
     * only carry the widget may be served from a full-page cache for days,
     * long after WordPress nonces expire. When a request is refused with the
     * standard "-1" nonce failure, the widget calls this once and retries.
     * Nothing here identifies the visitor.
     *
     * @since 4.13.2
     */
    public function ajax_tokens() {
        nocache_headers();
        header( 'Cache-Control: no-store, private, max-age=0', true );
        if ( class_exists( 'YATOON_Request_Guard' ) ) {
            YATOON_Request_Guard::enforce( 'nonce_refresh', 60, 10 );
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- This endpoint issues the nonces.
        $page_id = isset( $_POST['page_id'] ) ? absint( wp_unslash( $_POST['page_id'] ) ) : 0;
        $tokens  = array(
            'nonce'       => wp_create_nonce( 'yatoon_frontend_nonce' ),
            'portalNonce' => wp_create_nonce( 'yatoon_portal_nonce' ),
        );
        if ( $page_id && self::page_is_in_scope( $page_id ) ) {
            $tokens['pageToken'] = wp_create_nonce( self::page_scope_nonce_action( $page_id ) );
        }
        wp_send_json_success( $tokens );
    }

    /**
     * Drop anything the database does not recognise.
     *
     * This is the guard rail the whole design rests on: after this method a
     * service_id is a real active service, an option belongs to that service,
     * a staff member exists, and a date is inside the booking horizon.
     */
    /**
     * How many services one chat booking may hold, across every guest.
     *
     * The chat builds a real cart now, and a cart is a place where a confused
     * model - or a customer tapping "add another" repeatedly - can otherwise
     * grow the payload without limit.
     */
    const CART_MAX_ITEMS = 10;

    /** Longest guest label kept. Labels are display text, not identities. */
    const GUEST_LABEL_MAX = 40;

}
