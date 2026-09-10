<?php
/**
 * Catalogue and site-content the assistant is allowed to talk about, and its caching.
 *
 * Extracted from class-yatoon-ai-concierge.php in the 2026-09 maintainability pass. Traits are
 * compile-time composition, so every method below behaves exactly as it did
 * inside the class: same visibility, same $this, same access to private
 * members. Only the file it lives in changed.
 *
 * Shared customer-facing AI runtime for Free and Pro.
 *
 * @package Yatoon_Booking_System
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

trait YATOON_Concierge_Catalog {

    /**
     * Refresh public-site knowledge after content or theme settings change.
     *
     * @param int $post_id Post that triggered the flush, when there is one.
     */
    public function flush_catalog_cache( $post_id = 0 ) {
        // save_post also fires for autosaves and revisions, which would drop the
        // index roughly every minute while someone edits a page - and every drop
        // makes the next customer's message pay for a full re-index.
        // customize_save_after passes an object here, so only act on a real id.
        if ( is_numeric( $post_id ) && absint( $post_id ) ) {
            if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( absint( $post_id ) ) ) {
                return;
            }
        }
        self::purge_catalog_cache();
    }

    /**
     * Retire every cached catalog variant.
     *
     * Static so callers elsewhere in the plugin can invalidate the snapshot
     * without constructing the class, which would re-register all its hooks.
     */
    public static function purge_catalog_cache() {
        // The key is scoped per audience and locale, so there is more than one
        // live entry. Bumping the generation retires every variant at once;
        // the orphans age out on their own within the cache lifetime.
        update_option( self::CATALOG_GEN_OPTION, time(), false );
        delete_transient( self::CATALOG_CACHE_KEY );
        delete_transient( 'yatoon_concierge_catalog' );
    }

    /**
     * Cache key for the catalog, scoped to who and what built it.
     *
     * The website index is now read through normal query filters, so a
     * membership plugin shows a signed-in member pages a visitor cannot see, and
     * a translation plugin returns a different language. With one shared key,
     * whoever happened to warm the cache would decide what every other
     * visitor's assistant knew for the next five minutes.
     *
     * @return string
     */
    private function catalog_cache_key() {
        $scope = is_user_logged_in() ? 'auth' : 'anon';
        if ( function_exists( 'determine_locale' ) ) {
            $scope .= '|' . determine_locale();
        }
        $scope .= '|' . (string) get_option( self::CATALOG_GEN_OPTION, '0' );

        return self::CATALOG_CACHE_KEY . '_' . substr( md5( $scope ), 0, 12 );
    }

    /**
     * Put this feature's own words in the admin search box.
     *
     * Registering from here rather than from the app shell's static list means
     * the terms ship with the feature and disappear with it: no entry pointing
     * at a switch that is not installed, and no switch that cannot be found.
     */
    public function register_search_terms( $index ) {
        $index[] = array(
            'label'    => __( 'Chat Concierge', 'yatoon-booking-system' ),
            'url'      => admin_url( 'admin.php?page=yatoon-ai-assistant' ),
            'icon'     => 'dashicons-format-chat',
            'keywords' => 'chat concierge ai chat chat window chat widget chatbot bot live chat self service booking assistant conversation messenger bubble floating button text us replace 聊天 聊天窗口 对话 客服 机器人 智能客服 自助 自助预约 在线咨询 悬浮按钮 气泡',
        );
        return $index;
    }

    /**
     * Return service choices without sending anything to the AI provider.
     *
     * The first booking tap must visibly advance even when the customer has
     * not consented to an AI turn yet. It also lets the "add another service"
     * action deliberately avoid the category already in the cart.
     */
    public function ajax_service_choices() {
        check_ajax_referer( 'yatoon_frontend_nonce', 'nonce' );

        if ( ! self::is_enabled() || ! self::request_page_in_scope() ) {
            wp_send_json_error( array( 'message' => __( 'The chat assistant is not available on this page.', 'yatoon-booking-system' ) ) );
        }

        YATOON_Request_Guard::enforce( 'concierge_service_choices', 20, 1 );
        $catalog = $this->catalog();
        if ( empty( $catalog['services'] ) ) {
            wp_send_json_error( array( 'message' => __( 'No bookable services are set up yet.', 'yatoon-booking-system' ) ) );
        }

        $cart = $this->read_json_post( 'cart' );
        $used_ids = array();
        $used_categories = array();
        foreach ( (array) $cart as $line ) {
            $service_id = is_array( $line ) ? absint( $line['service_id'] ?? 0 ) : absint( $line );
            if ( ! $service_id || ! isset( $catalog['services'][ $service_id ] ) ) {
                continue;
            }
            $used_ids[] = $service_id;
            $category = sanitize_title( (string) $catalog['services'][ $service_id ]['category'] );
            if ( '' !== $category ) {
                $used_categories[] = $category;
            }
        }

        $prefer_other = ! empty( $_POST['prefer_other'] );
        $query = isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '';
        wp_send_json_success(
            array(
                'services' => $this->service_choices( $catalog, $used_ids, $prefer_other ? $used_categories : array(), $query ),
            )
        );
    }

    /**
     * Build a small, deterministic public service list for tap-driven starts.
     *
     * @param array $catalog Catalog snapshot.
     * @param array $used_ids Services already selected.
     * @param array $used_categories Categories to avoid when alternatives exist.
     * @return array
     */
    private function service_choices( $catalog, $used_ids = array(), $used_categories = array(), $query = '' ) {
        $used_ids        = array_map( 'absint', (array) $used_ids );
        $used_categories = array_filter( array_map( 'sanitize_title', (array) $used_categories ) );
        $preferred       = array();
        $fallback        = array();

        $matched_ids = $this->relevant_service_ids( $query, $catalog );
        if ( $matched_ids ) {
            $preferred = array_values( array_filter( $matched_ids, function ( $id ) use ( $catalog ) {
                return isset( $catalog['services'][ $id ] );
            } ) );
        }

        foreach ( $catalog['services'] as $id => $service ) {
            if ( $matched_ids ) {
                continue;
            }
            if ( in_array( (int) $id, $used_ids, true ) ) {
                continue;
            }
            $category = sanitize_title( (string) $service['category'] );
            if ( $used_categories && in_array( $category, $used_categories, true ) ) {
                $fallback[] = $id;
            } else {
                $preferred[] = $id;
            }
        }
        $ids = $preferred ? $preferred : $fallback;
        $out = array();
        foreach ( array_slice( $ids, 0, 6 ) as $id ) {
            $out[] = array(
                'id'       => (int) $id,
                'name'     => $catalog['services'][ $id ]['name'],
                'price'    => $catalog['services'][ $id ]['price'],
                'duration' => $catalog['services'][ $id ]['duration'],
            );
        }
        return $out;
    }

    /* ---------------------------------------------------------------------
     * Catalog: the only facts the model is allowed to speak from
     * ------------------------------------------------------------------ */

    private function catalog() {
        $cache_key = $this->catalog_cache_key();
        $cached    = get_transient( $cache_key );
        if ( is_array( $cached ) && isset( $cached['services'], $cached['site_content'] ) ) {
            return $cached;
        }

        global $wpdb;
        $business_hours = $this->business_hours_data();
        $catalog = array(
            'services' => array(),
            'options'  => array(),
            'staff'    => array(),
            'hours'    => $this->hours_summary( $business_hours ),
            'hours_data' => $business_hours,
            'business' => array(
                'name'    => (string) get_option( 'yatoon_business_name', get_bloginfo( 'name' ) ),
                'phone'   => (string) get_option( 'yatoon_business_phone', get_option( 'yatoon_contact_phone', get_option( 'sbs_business_phone', '' ) ) ),
                'address' => (string) get_option( 'yatoon_business_address', get_option( 'sbs_business_address', '' ) ),
                'tz'      => (string) wp_timezone_string(),
            ),
            'facts'        => mb_substr( wp_strip_all_tags( (string) get_option( self::OPT_FACTS, '' ) ), 0, 1500 ),
            // Only published, public site content is eligible. This is built
            // from the current WordPress install, so another customer's site
            // can never contribute to this catalog.
            'site_content' => '1' === (string) get_option( self::OPT_SITE_KNOWLEDGE, '1' )
                ? $this->site_content_catalog()
                : array(),
        );

        $services_table = $wpdb->prefix . 'yatoon_services';
        if ( $services_table !== yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $services_table ) ) ) {
            set_transient( $cache_key, $catalog, self::CATALOG_TTL );
            return $catalog;
        }

        $rows = yatoon_db_get_results(
            "SELECT id, name, category, description, price, duration_minutes
             FROM {$services_table}
             WHERE is_active = 1 AND is_addon_only = 0
             ORDER BY sort_order ASC, name ASC
             LIMIT 80"
        );
        foreach ( (array) $rows as $row ) {
            $catalog['services'][ (int) $row->id ] = array(
                'id'       => (int) $row->id,
                'name'     => sanitize_text_field( $row->name ),
                'category' => sanitize_text_field( (string) $row->category ),
                // Recommendation quality depends on the practical differences
                // the owner wrote here (look, length, wear, maintenance and
                // who it suits). 140 characters cut those distinctions off.
                'blurb'    => mb_substr( wp_strip_all_tags( (string) $row->description ), 0, 360 ),
                'price'    => (float) $row->price,
                'duration' => (int) $row->duration_minutes,
            );
        }

        if ( ! empty( $catalog['services'] ) ) {
            $ids          = implode( ',', array_map( 'absint', array_keys( $catalog['services'] ) ) );
            $options_table = $wpdb->prefix . 'yatoon_service_options';
            $option_rows  = yatoon_db_get_results(
                "SELECT id, service_id, name, price_modifier, duration_minutes, is_required, group_name
                 FROM {$options_table}
                 WHERE service_id IN ({$ids})
                 ORDER BY service_id ASC, sort_order ASC, id ASC
                 LIMIT 400"
            );
            foreach ( (array) $option_rows as $row ) {
                // Option groups are the current source of truth for required
                // selection. Older rows may still carry is_required=0 while
                // the group configuration marks the main group as required.
                // Read the same metadata used by the booking form so the
                // concierge cannot skip a required choice and fail only at
                // the final booking request.
                $group_meta = function_exists( 'yatoon_option_group_meta' )
                    ? yatoon_option_group_meta( $row )
                    : array();
                $group_id = isset( $group_meta['option_group_id'] )
                    ? sanitize_key( (string) $group_meta['option_group_id'] )
                    : '';
                $group_label = isset( $group_meta['option_group_label'] )
                    ? sanitize_text_field( (string) $group_meta['option_group_label'] )
                    : sanitize_text_field( (string) $row->group_name );
                $catalog['options'][ (int) $row->id ] = array(
                    'id'         => (int) $row->id,
                    'service_id' => (int) $row->service_id,
                    'name'       => sanitize_text_field( $row->name ),
                    'price_mod'  => (float) $row->price_modifier,
                    'duration'   => (int) $row->duration_minutes,
                    'required'   => ! empty( $row->is_required ) || ! empty( $group_meta['group_required'] ),
                    // An add-on sits ON TOP of the service; every other option
                    // IS the service in one of its forms ("Full Set", "Fill-in")
                    // and carries that form's own duration. The booking form
                    // derives this the same way, from the literal group name -
                    // there is no is_addon column - and the chat must agree with
                    // it or the two quote different lengths for one basket.
                    'is_addon'   => ( 'Add-on' === trim( (string) $row->group_name ) ),
                    'group'      => $group_id ?: sanitize_key( (string) $row->group_name ),
                    'group_label' => $group_label,
                    'selection_mode' => isset( $group_meta['selection_mode'] )
                        ? sanitize_key( (string) $group_meta['selection_mode'] )
                        : 'single',
                );
            }
        }

        $staff_table = $wpdb->prefix . 'yatoon_staff';
        if ( $staff_table === yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $staff_table ) ) ) {
            $staff_rows = yatoon_db_get_results(
                "SELECT id, name FROM {$staff_table}
                 WHERE is_active = 1 AND is_bookable = 1
                 ORDER BY sort_order ASC, name ASC LIMIT 40"
            );
            foreach ( (array) $staff_rows as $row ) {
                $catalog['staff'][ (int) $row->id ] = array(
                    'id'          => (int) $row->id,
                    'name'        => sanitize_text_field( $row->name ),
                    'service_ids' => array(),
                );
            }

            $assign_table = $wpdb->prefix . 'yatoon_staff_services';
            if ( ! empty( $catalog['staff'] )
                && $assign_table === yatoon_db_get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $assign_table ) ) ) {
                $assignment_rows = yatoon_db_get_results(
                    "SELECT staff_id, service_id FROM {$assign_table} ORDER BY staff_id ASC, service_id ASC LIMIT 1200"
                );
                foreach ( (array) $assignment_rows as $assignment ) {
                    $staff_id   = absint( $assignment->staff_id ?? 0 );
                    $service_id = absint( $assignment->service_id ?? 0 );
                    if ( isset( $catalog['staff'][ $staff_id ], $catalog['services'][ $service_id ] ) ) {
                        $catalog['staff'][ $staff_id ]['service_ids'][] = $service_id;
                    }
                }
            }
        }

        set_transient( $cache_key, $catalog, self::CATALOG_TTL );
        return $catalog;
    }

    /**
     * Return a bounded, plain-text index of this site's public content.
     *
     * This is deliberately an index rather than a full-page scrape: admin
     * screens, drafts, customer records, attachments and private post types
     * never enter it. The prompt later selects only the most relevant entries
     * for the customer's question, keeping provider requests small.
     */
    private function site_content_catalog() {
        if ( ! function_exists( 'get_posts' ) ) {
            return array();
        }

        $types = array( 'page', 'post' );
        $public_types = get_post_types( array( 'public' => true, 'exclude_from_search' => false ), 'names' );
        foreach ( (array) $public_types as $type ) {
            if ( ! in_array( $type, array( 'attachment', 'revision', 'nav_menu_item', 'page', 'post' ), true ) ) {
                $types[] = $type;
            }
        }
        $types = apply_filters( 'yatoon_concierge_site_post_types', $types );
        $types = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $types ) ) ) );
        $posts = get_posts( array(
            'post_type'              => $types,
            'post_status'            => 'publish',
            'posts_per_page'         => 80,
            'orderby'                => 'modified',
            'order'                  => 'DESC',
            'ignore_sticky_posts'    => true,
            'no_found_rows'          => true,
            // Membership and paywall plugins hide restricted posts through query
            // filters, not through post_status. Suppressing filters here would
            // walk straight past them and feed members-only pages to the AI
            // provider and to anonymous visitors, so they stay on.
            'suppress_filters'       => false,
            'has_password'           => false,
        ) );

        $items         = array();
        $previous_post = $GLOBALS['post'] ?? null;
        $front_page_id = absint( get_option( 'page_on_front', 0 ) );
        foreach ( (array) $posts as $post ) {
            if ( ! empty( $post->post_password ) ) {
                continue;
            }
            // Second line of defence: anything a restriction plugin marks as
            // not publicly readable never reaches the index.
            if ( ! $this->is_publicly_readable( $post ) ) {
                continue;
            }
            $title   = sanitize_text_field( get_the_title( $post ) );
            $excerpt = (string) ( $post->post_excerpt ?? '' );
            $text    = $this->plain_site_text( $excerpt . ' ' . (string) $post->post_content );
            // Gutenberg/classic content is already readable in post_content.
            // When a page builder stores only a marker there, let its normal
            // front-end content filter provide the rendered public wording.
            if ( mb_strlen( $text ) < 80 ) {
                $GLOBALS['post'] = $post;
                if ( function_exists( 'setup_postdata' ) ) {
                    setup_postdata( $post );
                }
                $rendered = $this->rendered_site_content( $post );
                $text     = $this->plain_site_text( $excerpt . ' ' . $rendered );
            }
            if ( '' === $title && '' === $text ) {
                continue;
            }
            $text = mb_substr( $text, 0, 2200 );
            $url  = get_permalink( $post );
            $items[] = array(
                'id'    => absint( $post->ID ),
                'title' => $title ?: __( 'Website page', 'yatoon-booking-system' ),
                'url'   => $url ? esc_url_raw( $url ) : '',
                'text'  => $text,
                'front' => $front_page_id && $front_page_id === absint( $post->ID ),
            );
            if ( count( $items ) >= 60 ) {
                break;
            }
        }
        if ( function_exists( 'wp_reset_postdata' ) ) {
            wp_reset_postdata();
        }
        $GLOBALS['post'] = $previous_post;
        if ( $previous_post && function_exists( 'setup_postdata' ) ) {
            setup_postdata( $previous_post );
        }
        return $items;
    }

    /** Get visitor-visible content from common builders, then WordPress. */
    private function rendered_site_content( $post ) {
        $post_id = absint( $post->ID ?? 0 );
        if ( ! $post_id ) {
            return '';
        }

        // Brizy documents that compiled HTML, rather than post_content, is
        // the authoritative public rendering for builder-created pages.
        if ( class_exists( 'Brizy_Editor_Post' ) && class_exists( 'Brizy_Editor_CompiledHtml' ) ) {
            try {
                $brizy_post = Brizy_Editor_Post::get( $post_id );
                if ( $brizy_post && method_exists( $brizy_post, 'get_compiled_html' ) ) {
                    $compiled = new Brizy_Editor_CompiledHtml( $brizy_post->get_compiled_html() );
                    $body     = method_exists( $compiled, 'get_body' ) ? $compiled->get_body() : '';
                    if ( '' !== (string) $body
                        && class_exists( 'Brizy_Editor_Project' )
                        && method_exists( 'Brizy_Editor_Project', 'get' )
                        && method_exists( $brizy_post, 'getWpPost' ) ) {
                        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Brizy's content rendering hook.
                        $body = apply_filters( 'brizy_content', $body, Brizy_Editor_Project::get(), $brizy_post->getWpPost() );
                    }
                    if ( '' !== trim( (string) $body ) ) {
                        return (string) $body;
                    }
                }
            } catch ( Throwable $error ) {
                // Fall through to the generic WordPress rendering below.
            }
        }

        if ( class_exists( '\\Elementor\\Plugin' ) ) {
            try {
                $elementor = \Elementor\Plugin::$instance;
                if ( $elementor && isset( $elementor->frontend )
                    && method_exists( $elementor->frontend, 'get_builder_content_for_display' ) ) {
                    $content = $elementor->frontend->get_builder_content_for_display( $post_id, false );
                    if ( '' !== trim( (string) $content ) ) {
                        return (string) $content;
                    }
                }
            } catch ( Throwable $error ) {
                // Fall through to the generic WordPress rendering below.
            }
        }

        // Every other plugin on the site hangs off the_content: mailers, popups,
        // related-post widgets, more page builders. One fatal in any of them
        // would take the chat endpoint down with it, so this runs guarded too.
        try {
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core content rendering hook.
            return (string) apply_filters( 'the_content', (string) ( $post->post_content ?? '' ) );
        } catch ( Throwable $error ) {
            return (string) ( $post->post_content ?? '' );
        }
    }

    /**
     * Skip anything a membership or restriction plugin does not consider
     * publicly readable. Published is not the same as public.
     *
     * @param WP_Post $post Post being considered for the index.
     * @return bool
     */
    private function is_publicly_readable( $post ) {
        $public = empty( $post->post_password )
            && 'publish' === get_post_status( $post )
            && ! post_password_required( $post );

        /**
         * Allow restriction plugins (and site owners) to keep a page out of the
         * assistant's knowledge index.
         *
         * @param bool    $public Whether the page may be indexed.
         * @param WP_Post $post   The post being indexed.
         */
        return (bool) apply_filters( 'yatoon_concierge_index_post', $public, $post );
    }

    /** Remove executable/form markup while keeping the visitor-visible words. */
    private function plain_site_text( $html ) {
        // Decode first so entity-encoded markup cannot reappear after the tag
        // removal pass and enter the provider prompt or an offline reply.
        $html  = $this->decode_entities_for_plain_text( $html );
        $clean = preg_replace( '#<(script|style|noscript|svg|form)\\b[^>]*>.*?</\\1>#is', ' ', $html );
        // A very long page can blow the PCRE backtrack limit, which returns null
        // and used to index the page as blank. Fall back to the raw markup.
        if ( null === $clean ) {
            $clean = $html;
        }
        $clean = strip_shortcodes( $clean );
        $text  = wp_strip_all_tags( $clean );
        $text  = preg_replace( '/\\s+/u', ' ', trim( (string) $text ) );
        return null === $text ? '' : $text;
    }

    /**
     * Select only the public pages that are useful for this question.
     * This lightweight retrieval step keeps each request site-local and avoids
     * sending an entire website to the provider on every chat turn.
     */
    private function relevant_site_content( $message, $items, $limit = 6, $use_core_fallback = true ) {
        $message = mb_strtolower( trim( (string) $message ) );
        if ( '' === $message || empty( $items ) ) {
            return array();
        }

        static $stopwords = array(
            'what', 'when', 'where', 'which', 'who', 'how', 'does', 'have', 'your', 'you', 'can', 'could', 'would',
            'about', 'please', 'tell', 'with', 'this', 'that', 'there', 'from', 'site', 'website',
        );
        $tokens = array_diff( $this->relevance_tokens( $message ), $stopwords );
        $alias_groups = array(
            array( 'gift', 'gifts', 'giftcard', 'voucher', 'certificate' ),
            array( 'policy', 'policies', 'cancel', 'cancellation', 'refund', 'late', 'no-show', 'noshow' ),
            array( 'parking', 'park', 'directions', 'location', 'address' ),
            array( 'service', 'services', 'menu', 'treatment', 'treatments' ),
            array( 'gallery', 'photo', 'photos', 'picture', 'pictures', 'design', 'designs', 'portfolio' ),
            array( 'contact', 'phone', 'call', 'email' ),
            array( 'hours', 'open', 'opening', 'close', 'closing' ),
            array( 'membership', 'memberships', 'package', 'packages', 'loyalty', 'reward', 'rewards' ),
        );
        foreach ( $alias_groups as $group ) {
            foreach ( $group as $alias ) {
                if ( false !== mb_strpos( $message, $alias ) ) {
                    $tokens = array_merge( $tokens, $group );
                    break;
                }
            }
        }
        $tokens = array_values( array_unique( array_filter( $tokens ) ) );

        $scored = array();
        foreach ( (array) $items as $index => $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $title = mb_strtolower( (string) ( $item['title'] ?? '' ) );
            $url   = mb_strtolower( (string) ( $item['url'] ?? '' ) );
            $text  = mb_strtolower( (string) ( $item['text'] ?? '' ) );
            $score = 0;
            foreach ( $tokens as $token ) {
                if ( false !== mb_strpos( $title, $token ) ) {
                    $score += 6;
                }
                if ( false !== mb_strpos( $url, $token ) ) {
                    $score += 3;
                }
                if ( false !== mb_strpos( $text, $token ) ) {
                    ++$score;
                }
            }
            if ( $score > 0 ) {
                $scored[ $index ] = $score;
            }
        }
        arsort( $scored );

        // A broad or synonym-heavy question may not share literal words with
        // the page. Include the front page and a couple of core pages as a
        // bounded fallback so the assistant still has the site's own context.
        if ( empty( $scored ) && $use_core_fallback ) {
            foreach ( (array) $items as $index => $item ) {
                $title = mb_strtolower( (string) ( $item['title'] ?? '' ) );
                if ( ! empty( $item['front'] ) || preg_match( '/home|about|faq|contact|service|policy/u', $title ) ) {
                    $scored[ $index ] = ! empty( $item['front'] ) ? 2 : 1;
                }
                if ( count( $scored ) >= 3 ) {
                    break;
                }
            }
            if ( empty( $scored ) ) {
                foreach ( array_slice( array_keys( (array) $items ), 0, 2 ) as $index ) {
                    $scored[ $index ] = 1;
                }
            }
        }

        $selected = array();
        $chars    = 0;
        foreach ( array_slice( array_keys( $scored ), 0, max( 1, absint( $limit ) ) ) as $index ) {
            $item = $items[ $index ];
            $text = mb_substr( trim( (string) ( $item['text'] ?? '' ) ), 0, 1600 );
            if ( '' === $text ) {
                continue;
            }
            if ( $chars + mb_strlen( $text ) > 7600 ) {
                $text = mb_substr( $text, 0, max( 0, 7600 - $chars ) );
            }
            if ( '' === $text ) {
                break;
            }
            $selected[] = array(
                'title' => sanitize_text_field( (string) ( $item['title'] ?? '' ) ),
                'url'   => esc_url_raw( (string) ( $item['url'] ?? '' ) ),
                'text'  => $text,
            );
            $chars += mb_strlen( $text );
            if ( $chars >= 7600 ) {
                break;
            }
        }
        return $selected;
    }

    /**
     * The service chips shown when nothing is picked yet. The model may suggest
     * an order; the ids are still filtered against the catalog.
     */
    /**
     * The service chips to offer when the customer is choosing the NEXT service
     * of a visit that already holds one.
     *
     * shortlist() answers "what should we start with"; this answers "what else",
     * so it honours what the customer typed, drops what is already in the visit,
     * and steps away from a category they have already booked.
     */
    private function next_service_list( $draft, $parsed, $catalog, $message ) {
        $cart = isset( $draft['cart'] ) && is_array( $draft['cart'] ) ? $draft['cart'] : array();
        if ( empty( $cart ) ) {
            return $this->shortlist( $draft, $parsed, $catalog, $message );
        }
        // Only the lines belonging to the person this next service is for.
        // "What else for Lily" must not be steered away from a category just
        // because somebody else in the visit already booked from it.
        $guest = $this->clean_guest_label( $draft['guest_label'] ?? '' );
        $guest = '' === $guest ? 'Me' : $guest;

        $used_ids        = array();
        $used_categories = array();
        foreach ( $cart as $line ) {
            $service_id = absint( $line['service_id'] ?? 0 );
            if ( ! $service_id || ! isset( $catalog['services'][ $service_id ] ) ) {
                continue;
            }
            $line_guest = $this->clean_guest_label( $line['guest_label'] ?? '' );
            if ( ( '' === $line_guest ? 'Me' : $line_guest ) !== $guest ) {
                continue;
            }
            $used_ids[] = $service_id;
            $category = sanitize_title( (string) $catalog['services'][ $service_id ]['category'] );
            if ( '' !== $category ) {
                $used_categories[] = $category;
            }
        }
        // What the customer typed comes first, because it is their own words.
        // Then what the model pointed at - it read the whole sentence, and
        // dropping it is why "i need to add pedicrues for both of us" answered
        // with Builder Gel and Dipping Powder while the reply above the chips
        // was busy listing the four pedicures by name.
        $wanted = $this->relevant_service_ids( (string) $message, $catalog );
        foreach ( array( 'suggest_service_ids', 'service_ids' ) as $key ) {
            if ( empty( $parsed[ $key ] ) || ! is_array( $parsed[ $key ] ) ) {
                continue;
            }
            foreach ( $parsed[ $key ] as $id ) {
                $id = absint( $id );
                if ( $id && isset( $catalog['services'][ $id ] ) && ! in_array( $id, $wanted, true ) ) {
                    $wanted[] = $id;
                }
            }
        }
        // Something already in the visit is not an answer to "what else?", but
        // it is still better than an unrelated service, so it only drops out
        // while something else is on offer.
        $fresh = array_values( array_diff( $wanted, $used_ids ) );
        $wanted = $fresh ? $fresh : $wanted;

        if ( $wanted ) {
            $out = array();
            foreach ( array_slice( $wanted, 0, 6 ) as $id ) {
                $out[] = array(
                    'id'       => (int) $id,
                    'name'     => $catalog['services'][ $id ]['name'],
                    'price'    => $catalog['services'][ $id ]['price'],
                    'duration' => $catalog['services'][ $id ]['duration'],
                );
            }
            return $out;
        }

        $list = $this->service_choices( $catalog, $used_ids, $used_categories, '' );
        return $list ? $list : $this->shortlist( $draft, $parsed, $catalog, $message );
    }

    private function shortlist( $draft, $parsed, $catalog, $message = '' ) {
        $ids = array();
        foreach ( array( 'suggest_service_ids', 'service_ids' ) as $key ) {
            if ( ! empty( $parsed[ $key ] ) && is_array( $parsed[ $key ] ) ) {
                foreach ( $parsed[ $key ] as $id ) {
                    $id = absint( $id );
                    if ( $id && isset( $catalog['services'][ $id ] ) ) {
                        $ids[] = $id;
                    }
                }
            }
        }
        if ( empty( $ids ) ) {
            $ids = $this->relevant_service_ids( $message, $catalog );
        }
        if ( empty( $ids ) ) {
            $ids = array_slice( array_keys( $catalog['services'] ), 0, 6 );
        }
        $out = array();
        foreach ( array_slice( array_values( array_unique( $ids ) ), 0, 6 ) as $id ) {
            $out[] = array(
                'id'       => $id,
                'name'     => $catalog['services'][ $id ]['name'],
                'price'    => $catalog['services'][ $id ]['price'],
                'duration' => $catalog['services'][ $id ]['duration'],
            );
        }
        return $out;
    }

    /**
     * Safety-net relevance match used whenever the model did not return a
     * usable suggest_service_ids list (older/smaller models, a parse miss,
     * or the offline fallback). Scores each catalog service - and any add-on
     * option that hangs off it, so a request for something only sold as an
     * add-on still surfaces the right base service - against the words in
     * the customer's own message.
     */
    private function relevant_service_ids( $message, $catalog ) {
        $message = trim( (string) $message );
        if ( '' === $message ) {
            return array();
        }
        static $stopwords = array(
            'the', 'and', 'for', 'with', 'want', 'like', 'need', 'have', 'some', 'this',
            'that', 'from', 'your', 'you', 'are', 'can', 'get', 'would', 'could', 'please',
            'book', 'appointment', 'make', 'new', 'set', 'one', 'about', 'today', 'tomorrow',
        );
        $tokens = array_diff( $this->relevance_tokens( $message ), $stopwords );
        if ( empty( $tokens ) ) {
            return array();
        }

        // The whole request, when it is short enough to be a service name itself.
        $phrase = trim( preg_replace( '/\s+/u', ' ', mb_strtolower( $message ) ) );
        if ( mb_strlen( $phrase ) > 24 ) {
            $phrase = '';
        }

        $scores = array();
        foreach ( $catalog['services'] as $id => $service ) {
            $haystack = mb_strtolower( $service['name'] . ' ' . $service['category'] . ' ' . $service['blurb'] );
            foreach ( $catalog['options'] as $option ) {
                if ( (int) $option['service_id'] === (int) $id ) {
                    $haystack .= ' ' . mb_strtolower( $option['name'] );
                }
            }
            // A word in the service's own NAME is a stronger signal than the
            // same word buried in its category or blurb, so "gel x" leads with
            // Gel X rather than whatever else happens to mention gel.
            $name = mb_strtolower( $service['name'] );
            $score = 0;
            // A short message that IS a service name ("gel x") should lead with
            // that service, not with whatever else shares one of its words.
            if ( '' !== $phrase && false !== mb_strpos( $name, $phrase ) ) {
                $score += 5;
            }
            foreach ( $tokens as $token ) {
                if ( $this->token_matches( $token, $name ) ) {
                    $score += 3;
                } elseif ( $this->token_matches( $token, $haystack ) ) {
                    ++$score;
                }
            }
            if ( $score > 0 ) {
                $scores[ $id ] = $score;
            }
        }
        if ( empty( $scores ) ) {
            return array();
        }
        arsort( $scores );
        return array_slice( array_keys( $scores ), 0, 6 );
    }

    /**
     * Does one word out of the customer's message point at this service?
     *
     * A plain substring test is right for most of it, but it fails on the two
     * things people type most: a plural ("pedicures") and a typo
     * ("pedicrues"). Both used to fall through to an unrelated list of
     * services, which reads as the assistant ignoring what was asked. A short
     * edit distance is only allowed on longer words, where a near-miss is
     * almost certainly the same word, and never on CJK, where one character's
     * difference is a different word entirely.
     */
    private function token_matches( $token, $haystack ) {
        if ( '' === $token || false !== mb_strpos( $haystack, $token ) ) {
            return '' !== $token;
        }
        // Plural, or a trailing possessive-ish "s". Cheapest fix, tried first.
        if ( mb_strlen( $token ) >= 5 && 's' === mb_substr( $token, -1 ) ) {
            $singular = mb_substr( $token, 0, -1 );
            if ( false !== mb_strpos( $haystack, $singular ) ) {
                return true;
            }
            $token = $singular;
        }
        if ( mb_strlen( $token ) < 6 || preg_match( '/[^a-z0-9]/', $token ) ) {
            return false;
        }
        $allowed = mb_strlen( $token ) >= 8 ? 2 : 1;
        foreach ( preg_split( '/[^a-z0-9]+/', $haystack ) as $word ) {
            if ( '' === $word || abs( strlen( $word ) - strlen( $token ) ) > $allowed ) {
                continue;
            }
            if ( levenshtein( $token, $word ) <= $allowed ) {
                return true;
            }
        }
        return false;
    }

    /** Match both whitespace-delimited words and unspaced CJK requests. */
    private function relevance_tokens( $message ) {
        $message = mb_strtolower( (string) $message );
        preg_match_all( '/[\p{L}\p{N}]+/u', $message, $matches );
        $tokens = array();
        foreach ( (array) ( $matches[0] ?? array() ) as $term ) {
            if ( preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $term ) ) {
                $length = mb_strlen( $term );
                for ( $size = 2; $size <= min( 4, $length ); ++$size ) {
                    for ( $offset = 0; $offset <= $length - $size; ++$offset ) {
                        $tokens[] = mb_substr( $term, $offset, $size );
                        if ( count( $tokens ) >= 120 ) {
                            break 3;
                        }
                    }
                }
            } elseif ( mb_strlen( $term ) >= 3 ) {
                $tokens[] = $term;
            }
        }
        return array_values( array_unique( $tokens ) );
    }
}
