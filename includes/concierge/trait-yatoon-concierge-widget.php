<?php
/**
 * Where and how the concierge widget renders, plus its front-end strings.
 *
 * Shared by the Free and Pro packages. Extracted from
 * class-yatoon-ai-concierge.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Concierge_Widget {

    /**
     * One floating button in the corner, not two.
     *
     * The chat window does everything Text Us did and more, so when it is on it
     * takes the corner slot and Text Us stands down - including the inline
     * "Text us" link on the no-availability card, which reads the same option
     * through yatoonData.textUsEnabled.
     *
     * This filters the value at read time rather than writing to the database:
     * the owner's own setting is untouched, so turning the chat back off
     * restores Text Us exactly as they left it. Admin screens see the real
     * value, otherwise the settings page would show the box unticked.
     *
     * Leaving a message for a human is not lost - it moves inside the chat and
     * posts to the same yatoon_send_contact_message endpoint, so those messages
     * still land on the Messages page with their AI reply drafts.
     */
    public function suppress_text_us( $value ) {
        if ( is_admin() ) {
            return $value;
        }
        if ( '1' !== (string) get_option( self::OPT_REPLACE, '1' ) ) {
            return $value;
        }
        return self::is_enabled() && self::should_render_on_current_page() ? '0' : $value;
    }

    /* ---------------------------------------------------------------------
     * Availability of the feature itself
     * ------------------------------------------------------------------ */

    public static function is_enabled() {
        // Customer-facing text chat is available in both Free and Pro. Owners
        // still opt in explicitly from AI Assistant settings, and a connected
        // text provider is required before the widget renders.
        if ( '1' !== (string) get_option( self::OPT_ENABLED, '0' ) ) {
            return false;
        }
        if ( ! class_exists( 'YATOON_AI' ) || ! YATOON_AI::is_text_available() ) {
            return false;
        }
        return true;
    }

    /** Reschedule and cancel ride on the customer portal's OTP session. */
    public static function manage_available() {
        if ( '1' !== (string) get_option( self::OPT_MANAGE, '1' ) ) {
            return false;
        }
        if ( ! class_exists( 'YATOON_Feature_Modules' ) ) {
            return false;
        }
        return (bool) YATOON_Feature_Modules::enabled( 'customer_portal' );
    }

    public static function waitlist_available() {
        return '1' === (string) get_option( self::OPT_WAITLIST, '1' )
            && '1' === (string) get_option( 'yatoon_waitlist_enabled', '1' );
    }

    /**
     * Decide whether the floating chat belongs on the current public page.
     *
     * The concierge is deliberately a footer widget rather than a shortcode,
     * but a site-wide widget should still have a page-level escape hatch. This
     * keeps it out of staff/PWA screens and lets an owner limit it to a small
     * set of customer-facing pages without adding code to the theme.
     */
    public static function should_render_on_current_page() {
        if ( is_admin() || wp_doing_ajax() ) {
            return false;
        }

        if ( '1' === (string) get_option( self::OPT_EXCLUDE_STAFF, '1' ) ) {
            $staff_page_id = absint( get_option( 'yatoon_staff_portal_page_id', 0 ) );
            if ( $staff_page_id && is_page( $staff_page_id ) ) {
                return false;
            }

            // Fall back to the shortcode check for older installs that have
            // not yet stored the Staff Portal page id.
            global $post;
            if ( $post instanceof WP_Post
                && ( has_shortcode( (string) $post->post_content, 'yatoon_staff_portal' )
                    || ( function_exists( 'has_block' ) && has_block( 'yatoon/staff-portal', $post ) ) ) ) {
                return false;
            }
        }

        $scope = sanitize_key( (string) get_option( self::OPT_DISPLAY_SCOPE, 'sitewide' ) );
        if ( 'pages' !== $scope ) {
            return true;
        }

        if ( ! is_page() ) {
            return false;
        }

        return self::page_is_in_scope( absint( get_queried_object_id() ) );
    }

    /**
     * Is one specific page id inside the owner's chosen display scope?
     *
     * Split out of should_render_on_current_page() so the same rule can be
     * applied where there is no main query to inspect - in particular inside
     * admin-ajax, where is_page() is always false and get_queried_object_id()
     * returns 0. Everything that depends on the current template stays in the
     * caller; this answers only the "is this page allowed" half.
     *
     * @since 4.7.2
     * @param int $page_id Page to test.
     * @return bool
     */
    public static function page_is_in_scope( $page_id ) {
        $page_id = absint( $page_id );

        if ( '1' === (string) get_option( self::OPT_EXCLUDE_STAFF, '1' ) ) {
            $staff_page_id = absint( get_option( 'yatoon_staff_portal_page_id', 0 ) );
            if ( $staff_page_id && $page_id === $staff_page_id ) {
                return false;
            }
        }

        $scope = sanitize_key( (string) get_option( self::OPT_DISPLAY_SCOPE, 'sitewide' ) );
        if ( 'pages' !== $scope ) {
            return true;
        }

        if ( ! $page_id ) {
            return false;
        }

        return in_array( $page_id, self::scoped_page_ids(), true );
    }

    /**
     * The owner's selected page ids, normalised to a list of integers.
     *
     * The option has been stored both as an array and as a comma separated
     * string across releases, so both shapes are accepted here rather than in
     * three separate call sites.
     *
     * @since 4.7.2
     * @return int[]
     */
    public static function scoped_page_ids() {
        $page_ids = get_option( self::OPT_DISPLAY_PAGES, array() );
        if ( ! is_array( $page_ids ) ) {
            $page_ids = explode( ',', (string) $page_ids );
        }
        return array_values( array_filter( array_map( 'absint', $page_ids ) ) );
    }

    /**
     * Build a nonce action tied to both the rendered page and current scope.
     *
     * Including the scope state invalidates a token left inside a full-page or
     * CDN cache as soon as the owner changes the selected-page allow-list.
     *
     * @since 4.7.2
     * @param int $page_id Rendered WordPress page id.
     * @return string
     */
    protected static function page_scope_nonce_action( $page_id ) {
        $page_ids = self::scoped_page_ids();
        sort( $page_ids, SORT_NUMERIC );
        $scope_state = wp_json_encode( array(
            sanitize_key( (string) get_option( self::OPT_DISPLAY_SCOPE, 'sitewide' ) ),
            $page_ids,
            (string) get_option( self::OPT_EXCLUDE_STAFF, '1' ),
            absint( get_option( 'yatoon_staff_portal_page_id', 0 ) ),
        ) );

        return 'yatoon_concierge_page_scope_' . absint( $page_id ) . '_' . hash( 'sha256', (string) $scope_state );
    }

    /**
     * Is the page this AJAX request came from inside the display scope?
     *
     * The page scope is a display rule, not a permission boundary - the answers
     * the chat gives are the same public catalogue the booking form already
     * shows, and a caller can always claim a different referer. It is enforced
     * here anyway for the case that actually happens in production: a page
     * cached by LiteSpeed, a host page cache or a CDN keeps serving widget HTML
     * from before the owner narrowed the scope. Without this check that stale
     * HTML keeps working indefinitely; with it, the widget answers once with
     * "not available on this page" and stops, which is also the signal the
     * owner needs to go and purge the cache.
     *
     * Current builds send the queried page id plus a nonce tied to the current
     * allow-list. The id alone is not trusted because request fields are under
     * the caller's control. The referer remains a compatibility fallback only
     * in site-wide mode; selected-pages mode always fails closed without the
     * matching page token.
     *
     * @since 4.7.2
     * @return bool
     */
    protected static function request_page_in_scope() {
        $scope = sanitize_key( (string) get_option( self::OPT_DISPLAY_SCOPE, 'sitewide' ) );
        $exclude_staff = '1' === (string) get_option( self::OPT_EXCLUDE_STAFF, '1' );
        if ( 'pages' !== $scope && ! $exclude_staff ) {
            return true;
        }

        $posted_page_id = isset( $_POST['page_id'] ) ? absint( wp_unslash( $_POST['page_id'] ) ) : 0;
        if ( $posted_page_id ) {
            if ( 'pages' === $scope ) {
                $page_token = isset( $_POST['page_token'] )
                    ? sanitize_text_field( wp_unslash( $_POST['page_token'] ) )
                    : '';
                if ( ! $page_token || ! wp_verify_nonce( $page_token, self::page_scope_nonce_action( $posted_page_id ) ) ) {
                    return false;
                }
            }
            return self::page_is_in_scope( $posted_page_id );
        }

        if ( 'pages' === $scope ) {
            return false;
        }

        $referer = wp_get_referer();
        if ( ! $referer ) {
            $referer = isset( $_SERVER['HTTP_REFERER'] )
                ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) )
                : '';
        }
        if ( ! $referer ) {
            return 'pages' !== $scope;
        }

        // Only judge same-site referers. A cross-site one cannot be resolved to
        // a page id, and treating "unknown" as "out of scope" would block the
        // widget rather than scope it.
        $home_host    = wp_parse_url( home_url(), PHP_URL_HOST );
        $referer_host = wp_parse_url( $referer, PHP_URL_HOST );
        if ( $home_host && $referer_host && strtolower( $home_host ) !== strtolower( $referer_host ) ) {
            return 'pages' !== $scope;
        }

        $page_id = (int) url_to_postid( $referer );

        // The front page resolves to 0 through url_to_postid() on a site whose
        // home is the posts index; ask the setting instead before giving up.
        if ( ! $page_id ) {
            $path = trim( (string) wp_parse_url( $referer, PHP_URL_PATH ), '/' );
            if ( '' === $path ) {
                $page_id = absint( get_option( 'page_on_front', 0 ) );
            }
        }

        if ( ! $page_id ) {
            // A post, an archive or a search result. Those are inside scope
            // only when the owner did not restrict to a page list.
            return 'pages' !== $scope;
        }

        return self::page_is_in_scope( $page_id );
    }

    /* ---------------------------------------------------------------------
     * Front-end assets and markup
     * ------------------------------------------------------------------ */

    public function enqueue() {
        if ( ! self::is_enabled() || ! self::should_render_on_current_page() ) {
            return;
        }

        $suffix  = defined( 'YATOON_ASSET_SUFFIX' ) ? YATOON_ASSET_SUFFIX : '';
        $css     = YATOON_PLUGIN_DIR . 'assets/css/yatoon-concierge-4757' . $suffix . '.css';
        // The script ships under a build-stamped file name. Optimisers such as
        // LiteSpeed's "Remove Query Strings" strip ?ver= from asset URLs, which
        // leaves a CDN unable to tell one release of the same file from the
        // next; a new name is the one cache-buster it cannot remove.
        $js = YATOON_PLUGIN_DIR . 'assets/js/yatoon-concierge-4766' . $suffix . '.js';
        if ( ! file_exists( $css ) ) {
            $css    = YATOON_PLUGIN_DIR . 'assets/css/yatoon-concierge-4757.css';
            $suffix = '';
        }
        if ( ! file_exists( $css ) ) {
            $css = YATOON_PLUGIN_DIR . 'assets/css/yatoon-concierge.css';
        }
        if ( ! file_exists( $js ) ) {
            $js = YATOON_PLUGIN_DIR . 'assets/js/yatoon-concierge-4766.js';
        }
        if ( ! file_exists( $js ) ) {
            $js = YATOON_PLUGIN_DIR . 'assets/js/yatoon-concierge.js';
        }
        if ( ! file_exists( $css ) || ! file_exists( $js ) ) {
            return;
        }

        wp_enqueue_style(
            'yatoon-concierge',
            YATOON_PLUGIN_URL . 'assets/css/' . basename( $css ),
            array(),
            YATOON_VERSION . '.' . filemtime( $css )
        );
        wp_enqueue_script(
            'yatoon-concierge',
            YATOON_PLUGIN_URL . 'assets/js/' . basename( $js ),
            array( 'jquery' ),
            YATOON_VERSION . '.' . filemtime( $js ),
            true
        );

        // The booking page already localizes yatoonData, but the widget is
        // site-wide, so it carries its own copy of everything it needs. The
        // portal nonce is minted here as well: nonces are not page-scoped, and
        // reschedule/cancel run against the portal endpoints.
        wp_localize_script(
            'yatoon-concierge',
            'yatoonConcierge',
            array(
                'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
                'nonce'        => wp_create_nonce( 'yatoon_frontend_nonce' ),
                'portalNonce'  => wp_create_nonce( 'yatoon_portal_nonce' ),
                'pageId'       => absint( get_queried_object_id() ),
                'pageToken'    => wp_create_nonce( self::page_scope_nonce_action( get_queried_object_id() ) ),
                'title'        => $this->title(),
                'greeting'     => $this->greeting(),
                'language'     => class_exists( 'YATOON_Customer_Language' ) ? (string) YATOON_Customer_Language::language() : '',
                'consentText'  => class_exists( 'YATOON_AI' ) ? YATOON_AI::consent_text() : '',
                'accent'       => $this->accent(),
                'canManage'    => self::manage_available(),
                'canWaitlist'  => self::waitlist_available(),
                'canMessage'   => true,
                'ownsCorner'   => '1' === (string) get_option( self::OPT_REPLACE, '1' ),
                'bookingUrl'   => $this->booking_page_url(),
                'business'     => get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ),
                'logo'         => (string) get_option( 'yatoon_business_logo', '' ),
                'phoneMode'    => (string) get_option( 'yatoon_phone_mode', 'us_only' ),
                'currency'     => (string) get_option( 'yatoon_currency', 'USD' ),
                'i18n'         => $this->i18n_strings(),
            )
        );
        // Deliberately absent from this list: anything about who is signed in.
        // wp_localize_script writes into the page HTML, and a full-page cache
        // that does not know about the customer cookie would happily serve one
        // visitor's name and phone number to the next. Identity is resolved
        // over AJAX instead, which is never cached.
    }

    public function render_widget() {
        if ( ! self::is_enabled() || ! self::should_render_on_current_page() ) {
            return;
        }
        $accent = $this->accent();
        ?>
        <?php
        // With Text Us stood down the chat takes its corner slot (bottom:80px);
        // when the owner keeps both, the chat sits above it.
        $slot = '1' === (string) get_option( self::OPT_REPLACE, '1' ) ? '80px' : '138px';
        ?>
        <button type="button" id="yatoon-concierge-launcher"
                style="--ycc-accent: <?php echo esc_attr( $accent ); ?>; --ycc-slot: <?php echo esc_attr( $slot ); ?>;"
                data-follow-theme="<?php echo '1' === (string) get_option( 'yatoon_concierge_accent_follow', '1' ) ? '1' : '0'; ?>"
                aria-label="<?php echo esc_attr( $this->title() ); ?>"
                aria-expanded="false" aria-controls="yatoon-concierge-panel">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M21 11.5a8.38 8.38 0 0 1-.9 3.8 8.5 8.5 0 0 1-7.6 4.7 8.38 8.38 0 0 1-3.8-.9L3 21l1.9-5.7a8.38 8.38 0 0 1-.9-3.8 8.5 8.5 0 0 1 4.7-7.6 8.38 8.38 0 0 1 3.8-.9h.5a8.48 8.48 0 0 1 8 8v.5z"></path>
            </svg>
            <span><?php echo esc_html( $this->title() ); ?></span>
        </button>

        <div id="yatoon-concierge-panel" class="ycc-panel" role="dialog" aria-modal="false"
             aria-labelledby="yatoon-concierge-heading" hidden
             style="--ycc-accent: <?php echo esc_attr( $accent ); ?>;">
            <div class="ycc-head">
                <div class="ycc-head-id">
                    <?php
                    $logo = (string) get_option( 'yatoon_business_logo', '' );
                    $name = (string) get_option( 'yatoon_business_name', get_bloginfo( 'name' ) );
                    if ( $logo ) :
                        ?>
                        <img class="ycc-avatar" src="<?php echo esc_url( $logo ); ?>" alt="" width="72" height="72" decoding="async" loading="lazy">
                    <?php else : ?>
                        <span class="ycc-avatar ycc-avatar-letter" aria-hidden="true"><?php echo esc_html( mb_substr( $name, 0, 1 ) ); ?></span>
                    <?php endif; ?>
                    <div>
                        <strong id="yatoon-concierge-heading"><?php echo esc_html( $name ); ?></strong>
                        <span class="ycc-sub"><?php echo esc_html( $this->title() ); ?></span>
                    </div>
                </div>
                <div class="ycc-head-actions">
                    <button type="button" class="ycc-restart" aria-label="<?php echo esc_attr__( 'Start a new conversation', 'yatoon-booking-system' ); ?>" title="<?php echo esc_attr__( 'Start a new conversation', 'yatoon-booking-system' ); ?>">&#8635;</button>
                    <button type="button" class="ycc-minimize" aria-label="<?php echo esc_attr__( 'Minimize chat', 'yatoon-booking-system' ); ?>" title="<?php echo esc_attr__( 'Minimize chat', 'yatoon-booking-system' ); ?>">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                    </button>
                    <button type="button" class="ycc-close" aria-label="<?php echo esc_attr__( 'Hide chat for this visit', 'yatoon-booking-system' ); ?>" title="<?php echo esc_attr__( 'Hide chat for this visit', 'yatoon-booking-system' ); ?>">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><line x1="6" y1="6" x2="18" y2="18"></line><line x1="18" y1="6" x2="6" y2="18"></line></svg>
                    </button>
                </div>
            </div>

            <div class="ycc-log" id="yatoon-concierge-log" role="log" aria-live="polite" aria-atomic="false"></div>

            <div class="ycc-consent" id="yatoon-concierge-consent">
                <label>
                    <input type="checkbox" id="yatoon-concierge-consent-box" value="1">
                    <span><?php echo esc_html( class_exists( 'YATOON_AI' ) ? YATOON_AI::consent_text() : '' ); ?></span>
                </label>
                <p class="ycc-consent-error" hidden></p>
            </div>

            <form class="ycc-compose" id="yatoon-concierge-form">
                <label class="screen-reader-text" for="yatoon-concierge-input"><?php esc_html_e( 'Your message', 'yatoon-booking-system' ); ?></label>
                <textarea id="yatoon-concierge-input" rows="1" maxlength="600"
                          placeholder="<?php echo esc_attr__( 'Tell us what you would like booked…', 'yatoon-booking-system' ); ?>"></textarea>
                <button type="submit" class="ycc-send" aria-label="<?php echo esc_attr__( 'Send', 'yatoon-booking-system' ); ?>">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <line x1="22" y1="2" x2="11" y2="13"></line><polygon points="22 2 15 22 11 13 2 9 22 2"></polygon>
                    </svg>
                </button>
            </form>
            <p class="ycc-foot">
                <span class="ycc-foot-hint"><?php esc_html_e( 'You can also just type what you would like — the buttons above are quick shortcuts, not the only options.', 'yatoon-booking-system' ); ?></span>
                <span><?php esc_html_e( 'Please do not send payment, password, or medical details.', 'yatoon-booking-system' ); ?></span>
            </p>
        </div>
        <div id="yatoon-concierge-hide-dialog" class="ycc-hide-dialog" role="dialog" aria-modal="true"
             aria-labelledby="yatoon-concierge-hide-title" aria-describedby="yatoon-concierge-hide-description" hidden
             style="--ycc-accent: <?php echo esc_attr( $accent ); ?>;">
            <div class="ycc-hide-dialog-card">
                <div class="ycc-hide-dialog-icon" aria-hidden="true">?</div>
                <h2 id="yatoon-concierge-hide-title"><?php esc_html_e( 'Hide chat?', 'yatoon-booking-system' ); ?></h2>
                <p id="yatoon-concierge-hide-description">
                    <?php esc_html_e( 'The chat widget will be hidden for this page and will appear again after you refresh.', 'yatoon-booking-system' ); ?>
                </p>
                <div class="ycc-hide-dialog-actions">
                    <button type="button" class="ycc-hide-dismiss"><?php esc_html_e( 'Dismiss', 'yatoon-booking-system' ); ?></button>
                    <button type="button" class="ycc-hide-confirm"><?php esc_html_e( 'Hide chat', 'yatoon-booking-system' ); ?></button>
                </div>
            </div>
        </div>
        <?php
    }

    private function title() {
        $title = trim( (string) get_option( self::OPT_TITLE, '' ) );
        return '' !== $title ? $title : __( 'AI Assistant', 'yatoon-booking-system' );
    }

    private function greeting() {
        $greeting = trim( (string) get_option( self::OPT_GREETING, '' ) );
        if ( '' !== $greeting ) {
            return $greeting;
        }
        return __( "Hi! Tell me what you'd like done and roughly when, and I'll get you booked. You can also ask me to move or cancel an existing appointment.", 'yatoon-booking-system' );
    }

    private function accent() {
        $accent = sanitize_hex_color( (string) get_option( self::OPT_ACCENT, '' ) );
        if ( $accent ) {
            return $accent;
        }
        $primary = sanitize_hex_color( (string) get_option( 'yatoon_primary_color', '' ) );
        return $primary ? $primary : '#111827';
    }

    private function booking_page_url() {
        $page_id = (int) get_option( 'yatoon_booking_page_id', 0 );
        if ( $page_id > 0 ) {
            $url = get_permalink( $page_id );
            if ( $url ) {
                return $url;
            }
        }
        return home_url( '/' );
    }

    private function i18n_strings() {
        return array(
            'thinking'      => __( 'Checking…', 'yatoon-booking-system' ),
            'consentNeeded' => __( 'Please tick the box above so I can send your message to the AI provider this site uses.', 'yatoon-booking-system' ),
            'networkError'  => __( 'I could not reach the salon just now. Please try again in a moment.', 'yatoon-booking-system' ),
            'pickService'   => __( 'Which one would you like?', 'yatoon-booking-system' ),
            'typeHint'      => __( 'You can also type what you would like, such as “Pedicure” or “Gel X”.', 'yatoon-booking-system' ),
            'dateHint'      => __( 'You can also type a date that works for you.', 'yatoon-booking-system' ),
            'tryAnotherDay' => __( 'Try one of these days:', 'yatoon-booking-system' ),
            'pickOption'    => __( 'Choose what fits your visit:', 'yatoon-booking-system' ),
            'selectedOptions' => __( 'Selected options — tap one to change it:', 'yatoon-booking-system' ),
            'shapeOptions'  => __( 'Choose a nail shape:', 'yatoon-booking-system' ),
            'nailArtOptions' => __( 'Choose a nail art level:', 'yatoon-booking-system' ),
            // 4756: one visit can hold several services, and several people.
            'visitSoFar'    => __( 'This visit so far — tap anything to remove it:', 'yatoon-booking-system' ),
            'visitRecap'    => __( 'Your visit so far:', 'yatoon-booking-system' ),
            'anythingElse'  => __( 'Would you like to add anything else?', 'yatoon-booking-system' ),
            'addService'    => __( 'Add another service', 'yatoon-booking-system' ),
            'skipAdditional' => __( 'Actually, nothing else', 'yatoon-booking-system' ),
            'addGuest'      => __( 'Add for someone else', 'yatoon-booking-system' ),
            'thatsAll'      => __( "That's everything", 'yatoon-booking-system' ),
            'removed'       => __( 'Remove that', 'yatoon-booking-system' ),
            'whoFor'        => __( 'Who is this one for?', 'yatoon-booking-system' ),
            'guestMe'       => __( 'You', 'yatoon-booking-system' ),
            /* translators: %s is a number, e.g. "Guest 2". */
            'guestN'        => __( 'Guest %s', 'yatoon-booking-system' ),
            'guestNamePlaceholder' => __( 'Their name', 'yatoon-booking-system' ),
            'someoneElse'   => __( 'Someone else', 'yatoon-booking-system' ),
            'everyone'      => __( 'Everyone', 'yatoon-booking-system' ),
            'sharedStaffNote' => __( 'Since this one is for more than one person, each of you will be matched with an available professional.', 'yatoon-booking-system' ),
            'pickStaff'     => __( 'Who would you like?', 'yatoon-booking-system' ),
            'anyStaff'      => __( 'Any available professional', 'yatoon-booking-system' ),
            'pickDate'      => __( 'Pick a day:', 'yatoon-booking-system' ),
            'pickTime'      => __( 'Here is what is open:', 'yatoon-booking-system' ),
            'noTimes'       => __( 'Nothing is open that day. Try another date, or I can add you to the waitlist.', 'yatoon-booking-system' ),
            'today'         => __( 'Today', 'yatoon-booking-system' ),
            'tomorrow'      => __( 'Tomorrow', 'yatoon-booking-system' ),
            'contactTitle'  => __( 'Last thing - who is this for?', 'yatoon-booking-system' ),
            'name'          => __( 'Name', 'yatoon-booking-system' ),
            'phone'         => __( 'Phone', 'yatoon-booking-system' ),
            'phoneInvalid'  => __( 'Please enter a valid phone number, including the area code.', 'yatoon-booking-system' ),
            'email'         => __( 'Email', 'yatoon-booking-system' ),
            'continueBtn'   => __( 'Continue', 'yatoon-booking-system' ),
            'contactUpdated' => __( 'Thanks - I have updated your contact details.', 'yatoon-booking-system' ),
            'resumeBooking' => __( 'Continue booking', 'yatoon-booking-system' ),
            'reviewTitle'   => __( 'Please check this before I book it', 'yatoon-booking-system' ),
            'service'       => __( 'Service', 'yatoon-booking-system' ),
            'options'       => __( 'Options', 'yatoon-booking-system' ),
            'professional'  => __( 'Professional', 'yatoon-booking-system' ),
            'when'          => __( 'When', 'yatoon-booking-system' ),
            'contact'       => __( 'Contact', 'yatoon-booking-system' ),
            'total'         => __( 'Total', 'yatoon-booking-system' ),
            'confirmBtn'    => __( 'Confirm booking', 'yatoon-booking-system' ),
            'editBtn'       => __( 'Change something', 'yatoon-booking-system' ),
            'changeWhat'    => __( 'What would you like to change?', 'yatoon-booking-system' ),
            'keepBooking'   => __( 'Keep everything as is', 'yatoon-booking-system' ),
            'changeService' => __( 'Service', 'yatoon-booking-system' ),
            'changeOptions' => __( 'Add-ons', 'yatoon-booking-system' ),
            'changeStaff'   => __( 'Professional', 'yatoon-booking-system' ),
            'changeDate'    => __( 'Date', 'yatoon-booking-system' ),
            'changeTime'    => __( 'Time', 'yatoon-booking-system' ),
            'changeContact' => __( 'Contact details', 'yatoon-booking-system' ),
            'editContact'   => __( 'Edit contact details', 'yatoon-booking-system' ),
            'booking'       => __( 'Booking it…', 'yatoon-booking-system' ),
            'booked'        => __( 'Done! Your appointment is confirmed and a confirmation has been sent to you.', 'yatoon-booking-system' ),
            'bookFailed'    => __( 'That did not go through:', 'yatoon-booking-system' ),
            'openBooking'   => __( 'Open the full booking page', 'yatoon-booking-system' ),
            'identify'      => __( 'What email or mobile number is the appointment under?', 'yatoon-booking-system' ),
            /* translators: %s: masked email address or mobile number that received the code. */
            'codeSent'      => __( 'I sent a 6-digit code to %s. Enter it here:', 'yatoon-booking-system' ),
            'codeLabel'     => __( '6-digit code', 'yatoon-booking-system' ),
            'verifyBtn'     => __( 'Verify', 'yatoon-booking-system' ),
            'yourBookings'  => __( 'Here is what I found:', 'yatoon-booking-system' ),
            'noBookings'    => __( 'I do not see any upcoming appointments under that contact.', 'yatoon-booking-system' ),
            'cancelBtn'     => __( 'Cancel this', 'yatoon-booking-system' ),
            'moveBtn'       => __( 'Move this', 'yatoon-booking-system' ),
            'cancelSure'    => __( 'Cancel this appointment for good?', 'yatoon-booking-system' ),
            'yes'           => __( 'Yes, cancel it', 'yatoon-booking-system' ),
            'no'            => __( 'Keep it', 'yatoon-booking-system' ),
            'waitlistBtn'   => __( 'Join the waitlist', 'yatoon-booking-system' ),
            'waitlistDone'  => __( "You're on the waitlist. We'll text you the moment something opens up.", 'yatoon-booking-system' ),
            'priceFrom'     => __( 'from', 'yatoon-booking-system' ),
            'priceVaries'   => __( 'Price varies', 'yatoon-booking-system' ),
            'minutes'       => __( 'min', 'yatoon-booking-system' ),
            'startBook'     => __( 'Book an appointment', 'yatoon-booking-system' ),
            'startManage'   => __( 'Reschedule or cancel', 'yatoon-booking-system' ),
            'startMessage'  => __( 'Message the salon', 'yatoon-booking-system' ),
            'messageTitle'  => __( 'Leave a message and we will get back to you.', 'yatoon-booking-system' ),
            'messageLabel'  => __( 'Message', 'yatoon-booking-system' ),
            'messageSend'   => __( 'Send message', 'yatoon-booking-system' ),
            'messageDone'   => __( 'Message sent. We will get back to you soon.', 'yatoon-booking-system' ),
            'sending'       => __( 'Sending…', 'yatoon-booking-system' ),
            'minimize'      => __( 'Minimize chat', 'yatoon-booking-system' ),
            'hideConfirm'   => __( 'Hide the chat widget for now? It will appear again when this page is refreshed.', 'yatoon-booking-system' ),
            'restart'       => __( 'Start a new conversation', 'yatoon-booking-system' ),
            'restartConfirm' => __( 'Start a new conversation? This will clear the current chat and booking draft.', 'yatoon-booking-system' ),
            'pickPeriod'    => __( 'When suits you best?', 'yatoon-booking-system' ),
            'morning'       => __( 'Morning', 'yatoon-booking-system' ),
            'afternoon'     => __( 'Afternoon', 'yatoon-booking-system' ),
            'evening'       => __( 'Evening', 'yatoon-booking-system' ),
            'optionalAddons' => __( 'Would you like any add-ons?', 'yatoon-booking-system' ),
            'doneAddons'    => __( "That's all the add-ons", 'yatoon-booking-system' ),
            'noAddons'      => __( 'No add-ons, thanks', 'yatoon-booking-system' ),
        );
    }
}
